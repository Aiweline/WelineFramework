<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\Contract\AtomicCacheAdapterInterface;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Response;
use Weline\Framework\Router\Core;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;

/**
 * FPC 租约/争用语义：有界等待 + 退避抖动 + 租约接管 + fencing token +
 * 渲染许可（防击穿）+ 指标。与 PublishInFlightMarkerContractTest 互补：
 * 那边钉标记生命周期，这边钉「等待耗尽后绝不无条件 503」。
 */
final class FpcLeaseContentionTest extends TestCase
{
    private array $originalServer = [];
    private array $originalIsolatedServices = [];

    protected function setUp(): void
    {
        $isolatedServices = [
            \Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class
                => $this->createStub(\Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class),
            \Weline\Framework\Event\EventsManager::class
                => $this->createStub(\Weline\Framework\Event\EventsManager::class),
        ];
        foreach ($isolatedServices as $class => $service) {
            $this->originalIsolatedServices[$class] = \Weline\Framework\Manager\ObjectManager::_getInstance($class);
            \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
        }

        $this->originalServer = $_SERVER;
        $_SERVER = [];
        if (Context::hasCurrent()) {
            Context::leave();
        }
        WelineEnv::getInstance()->reset();
        Runtime::setMode(Runtime::WLS);
        FullPageCacheCoordinator::clearProcessCache();
        FullPageCacheCoordinator::resetContentionMetrics();
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-lease-contention-test');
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
        foreach ($this->originalIsolatedServices as $class => $service) {
            if ($service !== null) {
                \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
            } else {
                \Weline\Framework\Manager\ObjectManager::removeInstance($class);
            }
        }
        WelineEnv::getInstance()->reset();
        FullPageCacheCoordinator::clearProcessCache();
        FullPageCacheCoordinator::resetContentionMetrics();
        Runtime::resetModeCache();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testPollDelayBacksOffExponentiallyWithJitter(): void
    {
        $attempt0 = [];
        for ($i = 0; $i < 20; $i++) {
            $attempt0[] = FullPageCacheCoordinator::nextPollDelayMs(0);
        }
        self::assertGreaterThanOrEqual(25, \min($attempt0));
        self::assertLessThanOrEqual(50, \max($attempt0));
        self::assertGreaterThan(1, \count(\array_unique($attempt0)), '无抖动 = 惊群');

        for ($attempt = 4; $attempt <= 8; $attempt++) {
            $delay = FullPageCacheCoordinator::nextPollDelayMs($attempt);
            self::assertGreaterThanOrEqual(250, $delay, '封顶后仍保留半程下界');
            self::assertLessThanOrEqual(500, $delay, '退避必须封顶 500ms');
        }
    }

    public function testBoundedWaitTakesOverExpiredLease(): void
    {
        [$coordinator, $adapter] = $this->makeCoordinator();
        $peer = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($peer, '前提：peer 持有单飞锁');
        self::assertSame('shared', $peer['driver'] ?? '');

        // 模拟租约在等待期间 TTL 到期（真实后端由 TTL 完成同一效果）：
        // 第二次锁获取 CAS 前锁值消失，等待者应 CAS 成功并接管。
        $adapter->autoExpireLockKey = (string)$peer['key'];
        $adapter->autoExpireAfterCasAttempts = 2;

        $decision = $coordinator->pollForPublishedResponseOrBuildLock('GET', 2000, true);
        self::assertSame('takeover', $decision['outcome'], '租约过期后等待者必须能接手');
        self::assertNotNull($decision['lock']);
        $coordinator->releaseBuildLock($decision['lock']);
    }

    public function testBoundedWaitRecordsTimeoutWhileLeaseHeld(): void
    {
        [$coordinator] = $this->makeCoordinator();
        $peer = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($peer);

        $decision = $coordinator->pollForPublishedResponseOrBuildLock('GET', 700, false);
        self::assertSame('wait_timeout', $decision['outcome']);
        self::assertNull($decision['lock']);
        self::assertGreaterThanOrEqual(600, $decision['waited_ms']);
        self::assertLessThan(2500, $decision['waited_ms'], '等待必须有界');

        $snapshot = FullPageCacheCoordinator::contentionMetricsSnapshot();
        self::assertSame(1, $snapshot['counters']['wait_timeout'] ?? null);
        self::assertSame(1, $snapshot['counters']['wait'] ?? null);
        self::assertSame(1, $snapshot['wait_ms']['count']);

        $coordinator->releaseBuildLock($peer);
    }

    public function testFencingTokenRejectsLatePublisher(): void
    {
        [$coordinator] = $this->makeCoordinator();
        $first = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($first);
        $tokenA = (string)$first['token'];
        self::assertTrue($coordinator->markPublishInFlight('GET', $tokenA));
        self::assertTrue($coordinator->isPublishInFlightOwnedBy('GET', $tokenA));

        // worker 死亡：锁与标记都过期，更年轻的构建者接管。
        $coordinator->releaseBuildLock($first);
        $coordinator->clearPublishInFlight('GET', $tokenA);
        $second = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($second);
        $tokenB = (string)$second['token'];
        self::assertNotSame($tokenA, $tokenB);
        self::assertTrue($coordinator->markPublishInFlight('GET', $tokenB));

        // 迟到发布者 A：不得写缓存，也不得清掉 B 的标记。
        $late = Response::html('<html><body>late</body></html>', 200);
        $coordinator->publishResponse($late, 'https://example.test/category/x', [], [], [], 'GET', $tokenA);
        self::assertTrue(
            $coordinator->isPublishInFlightOwnedBy('GET', $tokenB),
            '旧 fence 的发布不得清掉接管者的标记'
        );
        self::assertFalse($coordinator->markPublishInFlight('GET', $tokenA), '旧 fence 不得续租标记');

        $coordinator->clearPublishInFlight('GET', $tokenB);
        $coordinator->releaseBuildLock($second);
    }

    public function testLeaseHeartbeatRenewsOnlyOwnedToken(): void
    {
        [$coordinator, $adapter] = $this->makeCoordinator();
        $lock = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($lock);

        $adapter->casLog = [];
        self::assertTrue($coordinator->refreshBuildLock($lock));
        $renewal = \end($adapter->casLog);
        self::assertSame($lock['key'], $renewal['key']);
        self::assertSame($lock['token'], $renewal['expected']);
        self::assertSame($lock['token'], $renewal['value']);
        self::assertGreaterThan(0, $renewal['ttl']);

        // 租约已被接管：旧 token 不得续租。
        self::assertTrue($adapter->compareAndSet($lock['key'], $lock['token'], 'newer-token', 5));
        self::assertFalse($coordinator->refreshBuildLock($lock));
        $adapter->compareAndSet($lock['key'], 'newer-token', null, 1);
    }

    public function testRenderPermitCapsConcurrentPrivateRendersAcrossFibers(): void
    {
        [$coordinator] = $this->makeCoordinator();
        $limit = 2;
        $active = 0;
        $maxActive = 0;
        $denied = [];

        $fibers = [];
        for ($i = 0; $i < 4; $i++) {
            $fibers[$i] = new \Fiber(function () use ($coordinator, $limit, $i, &$active, &$maxActive, &$denied): void {
                $permit = $coordinator->tryAcquireRenderPermit('GET', $limit);
                if ($permit === null) {
                    $denied[] = $i;
                    \Fiber::suspend('denied');
                    return;
                }
                $active++;
                $maxActive = \max($maxActive, $active);
                \Fiber::suspend('held');
                $active--;
                $coordinator->releaseRenderPermit('GET', $permit);
            });
            $fibers[$i]->start();
        }

        self::assertSame(2, $maxActive, '并发私有渲染不得超过许可上限');
        self::assertCount(2, $denied);

        foreach ($fibers as $fiber) {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
        }

        // 全部释放后许可恢复可用。
        $permit = $coordinator->tryAcquireRenderPermit('GET', $limit);
        self::assertNotNull($permit);
        $coordinator->releaseRenderPermit('GET', $permit);
    }

    public function testContentionMetricsReportCountersAndP99Wait(): void
    {
        [$coordinator] = $this->makeCoordinator();
        FullPageCacheCoordinator::resetContentionMetrics();
        for ($i = 1; $i <= 100; $i++) {
            $coordinator->noteContention('wait', (float)$i);
        }
        $coordinator->noteContention('takeover');

        $snapshot = FullPageCacheCoordinator::contentionMetricsSnapshot();
        self::assertSame(100, $snapshot['counters']['wait']);
        self::assertSame(1, $snapshot['counters']['takeover']);
        self::assertSame(100, $snapshot['wait_ms']['count']);
        self::assertSame(50.0, $snapshot['wait_ms']['p50']);
        self::assertSame(99.0, $snapshot['wait_ms']['p99']);
        self::assertSame(100.0, $snapshot['wait_ms']['max']);
    }

    public function testCoreGraceFallbackRendersUnderPermitOnlyWhenBuilderDead(): void
    {
        [$coordinator] = $this->makeCoordinator();

        $core = (new \ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(Core::class, 'resolveFpcFollowerFallback');
        // 构建者已死亡（无锁无标记）+ 无副本：才允许私有渲染，且必须持有许可。
        $decision = $method->invoke($core, $coordinator, 'GET', false, 10250.0);

        self::assertSame('render_fallback', $decision['outcome']);
        self::assertNotNull($decision['permit']);
        self::assertFalse($decision['circuit_open']);
        self::assertNull($decision['response']);
        $coordinator->releaseRenderPermit('GET', $decision['permit']);
    }

    public function testCoreWaitDoesNotRenderWhileBuilderLeaseIsAlive(): void
    {
        [$coordinator] = $this->makeCoordinator();
        $peer = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($peer);

        try {
            $core = (new \ReflectionClass(Core::class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod(Core::class, 'resolveFpcFollowerFallback');
            $decision = $this->withConfig(
                'wls.performance.fpc_follower_max_wait_ms',
                300,
                static fn(): array => $method->invoke($core, $coordinator, 'GET', true, 10250.0)
            );

            // 构建者存活期间绝不起第二个重渲染（防击穿）；有界等待耗尽才熔断。
            self::assertNull($decision['permit'], '构建者存活时不得回退渲染');
            self::assertTrue($decision['circuit_open']);
            self::assertSame('render_fallback_circuit_open', $decision['outcome']);
            self::assertGreaterThanOrEqual(300.0, $decision['waited_ms']);
        } finally {
            $coordinator->releaseBuildLock($peer);
        }
    }

    public function testCoreFallbackCircuitOpensOnlyWhenPermitsExhausted(): void
    {
        [$coordinator] = $this->makeCoordinator();

        $this->withConfig('wls.performance.fpc_render_fallback_max_concurrency', 1, function () use ($coordinator): void {
            $held = $coordinator->tryAcquireRenderPermit('GET');
            self::assertNotNull($held);
            try {
                $core = (new \ReflectionClass(Core::class))->newInstanceWithoutConstructor();
                $method = new \ReflectionMethod(Core::class, 'resolveFpcFollowerFallback');
                $decision = $this->withConfig(
                    'wls.performance.fpc_render_permit_wait_ms',
                    0,
                    static fn(): array => $method->invoke($core, $coordinator, 'GET', false, 10250.0)
                );

                self::assertTrue($decision['circuit_open'], '构建者死亡但许可耗尽 → 才允许熔断');
                self::assertSame('render_fallback_circuit_open', $decision['outcome']);
                self::assertNull($decision['permit']);
            } finally {
                $coordinator->releaseRenderPermit('GET', $held);
            }
        });
    }

    public function testCoreWaitTimeoutKeeps503OnlyForCircuitBreaker(): void
    {
        $source = (string)\file_get_contents((new \ReflectionClass(Core::class))->getFileName() ?: '');

        self::assertStringContainsString('resolveFpcFollowerFallback', $source);
        self::assertStringContainsString("'render_fallback'", $source);
        self::assertStringContainsString('fpc_wait_ms', $source);
        self::assertSame(
            1,
            \substr_count($source, '$this->buildFpcWaitTimeoutResponse()'),
            '503 只允许保留在熔断分支一处，不得回到等待超时的默认结局'
        );
    }

    private function withConfig(string $key, mixed $value, callable $callback): mixed
    {
        $env = Env::getInstance();
        $previous = $env->getConfig($key);
        $env->setConfig($key, $value);
        try {
            return $callback();
        } finally {
            $env->setConfig($key, $previous);
        }
    }

    /**
     * @return array{0: FullPageCacheCoordinator, 1: FpcLeaseProbeAtomicAdapter}
     */
    private function makeCoordinator(): array
    {
        $adapter = new FpcLeaseProbeAtomicAdapter();
        // 真实 CachePool（非接口 mock）：resolveAtomicCacheAdapter 依赖 getAdapter()。
        $pool = new \Weline\Framework\Cache\Pool\CachePool('router', $adapter, 'unit-test', false, 0, true, 0.0);
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string { return str_repeat('b', 64); }
            public function bump(string $namespace): array { return []; }
            public function bumpMany(array $namespaces): array { return []; }
        };
        $coordinator = new FullPageCacheCoordinator(
            cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()),
        );

        return [$coordinator, $adapter];
    }
}

/**
 * 进程内原子适配器（CAS/get/set/delete 同一存储），记录 CAS 调用供租约心跳断言。
 * TTL 只记录不执行：租约过期由测试用 CAS 显式模拟。
 */
final class FpcLeaseProbeAtomicAdapter implements AtomicCacheAdapterInterface
{
    /** @var array<string, mixed> */
    public array $store = [];

    /** @var list<array{key:string,expected:mixed,value:mixed,ttl:int}> */
    public array $casLog = [];

    /** 模拟租约过期：该锁键第 N 次获取 CAS 前清空锁值。 */
    public ?string $autoExpireLockKey = null;
    public int $autoExpireAfterCasAttempts = 0;
    private int $lockCasAttempts = 0;

    public function compareAndSet(string $key, mixed $expected, mixed $value, int $ttl = 0): bool
    {
        $this->casLog[] = ['key' => $key, 'expected' => $expected, 'value' => $value, 'ttl' => $ttl];
        if ($this->autoExpireLockKey !== null
            && $key === $this->autoExpireLockKey
            && $expected === null
            && $value !== null
        ) {
            $this->lockCasAttempts++;
            if ($this->lockCasAttempts >= $this->autoExpireAfterCasAttempts) {
                unset($this->store[$key]);
            }
        }
        $current = $this->store[$key] ?? null;
        if ($current !== $expected) {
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
