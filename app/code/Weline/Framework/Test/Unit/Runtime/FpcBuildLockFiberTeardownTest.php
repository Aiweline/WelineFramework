<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\AtomicCacheAdapterInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Runtime\ScopeIdentity;

/**
 * FPC 构建锁必须在 Fiber 被取消/拆除时立刻释放，不能拖到 TTL。
 */
final class FpcBuildLockFiberTeardownTest extends TestCase
{
    private array $originalServer = [];

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $_SERVER = [];
        if (Context::hasCurrent()) {
            Context::leave();
        }
        WelineEnv::getInstance()->reset();
        Runtime::setMode(Runtime::WLS);
        FullPageCacheCoordinator::clearProcessCache();
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-build-lock-fiber-teardown');
        Context::current()->set('input.server.HTTP_HOST', 'example.test');
        Context::current()->set('input.server.SERVER_PORT', 443);
        Context::current()->set('input.host', 'example.test');
        RequestContext::installScopeIdentity(ScopeIdentity::channel(
            0,
            'default',
            'default',
            'default',
            ScopeIdentity::MODE_NORMAL,
        ));
        RequestContext::setWelineUserLang('zh_Hans_CN');
        RequestContext::setWelineUserCurrency('CNY');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            RequestContext::scopeIdentity(),
            'zh_Hans_CN',
            'CNY',
            str_repeat('b', 64),
            str_repeat('b', 64),
            true,
        ));
        WelineEnv::set('full_request_uri', 'https://example.test/category/x', 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', 'https://example.test/category/x', 'unit-test');
        WelineEnv::set('request.uri', '/category/x', 'unit-test');
        WelineEnv::set('request.method', 'GET', 'unit-test');
        WelineEnv::set('is_backend', false, 'unit-test');
        WelineEnv::set('is_static_file', false, 'unit-test');
        WelineEnv::set('response.from_cache', false, 'unit-test');
        Context::current()->set('input.server.REQUEST_URI', '/category/x');
    }

    protected function tearDown(): void
    {
        WelineEnv::getInstance()->reset();
        FullPageCacheCoordinator::clearProcessCache();
        Runtime::resetModeCache();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testTerminatedBuilderFiberReleasesSharedLockOnTeardown(): void
    {
        $coordinator = $this->makeCoordinator();
        $lock = null;
        $fiber = new \Fiber(static function () use ($coordinator, &$lock): void {
            $lock = $coordinator->acquireBuildLock('GET');
        });
        $fiber->start();
        self::assertTrue($fiber->isTerminated());
        self::assertNotNull($lock, 'builder fiber must acquire the single-flight lock');
        self::assertTrue(FullPageCacheCoordinator::fiberHoldsActiveBuildLock($fiber));
        self::assertTrue($coordinator->isBuildLockBusy('GET'));

        FiberTeardown::release($fiber);

        self::assertFalse(FullPageCacheCoordinator::fiberHoldsActiveBuildLock($fiber));
        self::assertFalse(
            $coordinator->isBuildLockBusy('GET'),
            'teardown must release the shared build lock instead of waiting for TTL'
        );
        $next = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($next, 'the next builder must acquire immediately after teardown');
        $coordinator->releaseBuildLock($next);
    }

    public function testMustCompleteFiberDoesNotThrowOnCooperativeWait(): void
    {
        SchedulerSystem::enableScheduler();
        SchedulerSystem::setWaitDispatcher(static function (): void {
        });
        $caught = 0;
        $fiber = new \Fiber(static function () use (&$caught): void {
            try {
                SchedulerSystem::usleep(1000);
            } catch (\Weline\Framework\Runtime\RequestExitException) {
                ++$caught;
            }
        });
        SchedulerSystem::markFiberMustComplete($fiber);
        SchedulerSystem::markFiberCancelling($fiber, 1);
        try {
            $fiber->start();
            self::assertSame(0, $caught, 'FPC lock holder must keep building after visitor abort');
            self::assertTrue($fiber->isSuspended());
        } finally {
            SchedulerSystem::unmarkFiberCancelling($fiber);
            SchedulerSystem::unmarkFiberMustComplete($fiber);
            SchedulerSystem::disableScheduler();
        }
    }

    private function makeCoordinator(): FullPageCacheCoordinator
    {
        $adapter = new FpcBuildLockTeardownAtomicAdapter();
        $pool = new \Weline\Framework\Cache\Pool\CachePool('router', $adapter, 'unit-test', false, 0, true, 0.0);
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string { return str_repeat('b', 64); }
            public function bump(string $namespace): array { return []; }
            public function bumpMany(array $namespaces): array { return []; }
        };

        return new FullPageCacheCoordinator(
            cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()),
        );
    }
}

final class FpcBuildLockTeardownAtomicAdapter implements AtomicCacheAdapterInterface
{
    /** @var array<string, mixed> */
    public array $store = [];

    public function compareAndSet(string $key, mixed $expected, mixed $value, int $ttl = 0): bool
    {
        $current = $this->store[$key] ?? null;
        if ($expected === null) {
            if ($current !== null && $current !== false && $current !== '') {
                return false;
            }
        } elseif ($current !== $expected) {
            return false;
        }
        if ($value === null) {
            unset($this->store[$key]);
        } else {
            $this->store[$key] = $value;
        }

        return true;
    }

    public function get(string $key): mixed
    {
        return $this->store[$key] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->store[$key] = $value;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->store = [];

        return true;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->store);
    }
}
