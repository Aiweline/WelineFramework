<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\State;
use Weline\Framework\Cache\Contract\AtomicCacheAdapterInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Response;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;

/**
 * D-FW-21：publish-in-flight 标记行为契约。
 *
 * 结构性背景：build lock 在 route() return 前的 finally 即释放，publish 经
 * PostResponseTaskQueue 异步 drain 在锁释放**之后**才执行——「已发布且锁仍占用」
 * 的 grace 命中窗口逻辑上不存在（生产 8 天 161MB 日志 wait_hit 零行实证）。
 * 本套件钉死修复后的行为面：
 *
 * 1. 标记 presence-only 生命周期：写则在、清则无；
 * 2. busy 语义合并：标记在 → isBuildLockBusy true 且 acquireBuildLock 拒绝
 *   （发布在途与锁占用同义——锁释放 → 发布完成的窗口内 follower 不得成为
 *    重复重建者，Path D 根因）；
 * 3. 死亡判别：标记在但无锁无发布 → 宽限陪跑到死线（发布在途，等是对的）；
 *    标记无 → 立即退出（无人构建无人发布，接管重建）；
 * 4. publishResponse finally 清标记：无论发布成败，标记不得残留——失败发布
 *    毒害 follower 宽限比无标记更糟。
 *
 * 适配器采用进程内内存实现——同一 pool/adapter 通路覆盖 mark/clear/isBusy/
 * acquire，与生产 shared CAS 池同一接口语义（AtomicCacheAdapterInterface）。
 */
final class PublishInFlightMarkerContractTest extends TestCase
{
    private array $originalServer = [];
    private array $originalIsolatedServices = [];
    private ?array $originalAllowedCurrencyCodeMap = null;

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
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('publish-inflight-marker-test');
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
        $this->setCurrentFpcUri('https://example.test/category/x', '/category/x');
        WelineEnv::set('request.method', 'GET', 'unit-test');
        WelineEnv::set('is_backend', false, 'unit-test');
        WelineEnv::set('is_static_file', false, 'unit-test');
        WelineEnv::set('response.from_cache', false, 'unit-test');
        $currencyMap = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $this->originalAllowedCurrencyCodeMap = $currencyMap->getValue();
        $scope = (new \ReflectionMethod(State::class, 'currentWebsiteScopeKey'))->invoke(null);
        $currencyMap->setValue(null, [$scope => ['CNY' => true, 'USD' => true]]);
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
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))
            ->setValue(null, $this->originalAllowedCurrencyCodeMap);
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

    public function testMarkerPresenceLifecycle(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();
        self::assertFalse($coordinator->isPublishInFlight('GET'), '初始不得有标记');

        $coordinator->markPublishInFlight('GET');
        self::assertTrue($coordinator->isPublishInFlight('GET'), '写入后标记必须在');

        $coordinator->clearPublishInFlight('GET');
        self::assertFalse($coordinator->isPublishInFlight('GET'), '清除后标记必须消失');
    }

    public function testMarkerMakesBusyAndBlocksAcquireWithoutAnyLock(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();

        // 无锁无标记：基线——不忙、可获锁。
        self::assertFalse($coordinator->isBuildLockBusy('GET'));
        $baseline = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($baseline, '无锁无标记时必须能获锁');
        $coordinator->releaseBuildLock($baseline);

        // 标记在无锁：busy 语义合并 + acquire 同义拒绝（D-FW-21 核心行为）。
        $coordinator->markPublishInFlight('GET');
        self::assertTrue($coordinator->isBuildLockBusy('GET'),
            '发布在途标记必须并入 busy——锁释放后 follower 才看得到发布在途');
        self::assertNull($coordinator->acquireBuildLock('GET'),
            '发布在途窗口内获锁即 Path D 重复重建——必须拒绝');

        // 清除后立即恢复可获锁（失败发布/发布完成后的自愈语义）。
        $coordinator->clearPublishInFlight('GET');
        $lock = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($lock, '标记清除后必须恢复可获锁');
        $coordinator->releaseBuildLock($lock);
    }

    public function testPollWaitsToDeadlineWhileMarkerPresent(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();

        // 标记在、无锁、无发布 = 发布在途 drain 执行中：宽限必须陪跑到死线
        // （修复前：锁释放即判「peer 死亡」~100ms 退出——grace 结构性死亡的
        //  直接死因；修复后：busy 合并判定覆盖整个发布窗口）。
        $coordinator->markPublishInFlight('GET');
        $started = \microtime(true);
        $response = $coordinator->pollForPublishedResponse('GET', 1500);
        $elapsedMs = (\microtime(true) - $started) * 1000;

        self::assertNull($response, '无发布时宽限最终落空');
        self::assertGreaterThan(1400, $elapsedMs,
            '标记在（发布在途）时不得提前退出——实测 ' . \round($elapsedMs) . 'ms');
        $coordinator->clearPublishInFlight('GET');
    }

    public function testPollExitsImmediatelyWhenNeitherLockNorMarker(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();

        // 无锁无标记 = 无人构建无人发布：立即退出把重建权交还调用方，
        // 绝不陪跑（no-peer-wait 大原则不被 D-FW-21 破坏）。
        $started = \microtime(true);
        $response = $coordinator->pollForPublishedResponse('GET', 1500);
        $elapsedMs = (\microtime(true) - $started) * 1000;

        self::assertNull($response);
        self::assertLessThan(800, $elapsedMs,
            '真死亡（无锁无标记）必须立即退出——实测 ' . \round($elapsedMs) . 'ms');
    }

    public function testPublishResponseClearsMarkerOnCompletion(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();

        // 无论发布最终成败（单测环境发布落池属既有环境性失败族），
        // publishResponse 返回后标记必须已清除——finally 语义钉死。
        $response = Response::html('<html><body>fresh</body></html>', 200)
            ->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, '/', ['id' => 'home'], ['module' => 'Test_Module'], [], 'GET');

        self::assertFalse($coordinator->isPublishInFlight('GET'),
            'publishResponse 返回后标记必须清除（成功失败同口径）');
        self::assertFalse($coordinator->isBuildLockBusy('GET'),
            '发布结束且无锁时 busy 必须归零——follower 可正常接管');
    }

    public function testPublishResponseClearsMarkerEvenWhenPublishRejected(): void
    {
        [$coordinator] = $this->coordinatorWithAtomicPool();

        // 不可发布的响应（500）触发 canPublishResponse 早退路径——
        // 标记生命周期是 wrapper 的 try/finally，早退不得残留标记。
        $response = Response::html('<html><body>err</body></html>', 500);
        $coordinator->publishResponse($response, '/', ['id' => 'home'], ['module' => 'Test_Module'], [], 'GET');

        self::assertFalse($coordinator->isPublishInFlight('GET'),
            'canPublishResponse 早退路径也必须清除标记');
    }

    public function testFileLockDeploymentBusyIsVisibleWhileHeld(): void
    {
        // D-FW-21b 核心回归钉（生产实证缺陷）：无原子适配器时 acquireBuildLock
        // 走文件锁，busy 探测必须同源 flock——旧实现读池里从不存在的锁键副本，
        // busy 恒 false，grace 进入条件永不成立（生产 6 并发探针 follower
        // probe_ms 全 <100ms 实证）。
        [$coordinator] = $this->coordinatorWithPlainPool();

        $lock = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($lock, '文件锁形态首次 acquire 必须成功');
        self::assertSame('file', $lock['driver'] ?? '', '无原子适配器必须落 file driver——否则本测试不在测目标路径');

        self::assertTrue($coordinator->isBuildLockBusy('GET'),
            '文件锁持有期间 busy 必须可见——false 即生产缺陷复发');
        self::assertNull($coordinator->acquireBuildLock('GET'),
            '同键二次 acquire 必须互斥（同进程 flock 语义，生产 ext4 自检实证）');

        $coordinator->releaseBuildLock($lock);
        self::assertFalse($coordinator->isBuildLockBusy('GET'),
            '释放后 busy 必须归零——否则 follower 永卡宽限/503');
    }

    public function testFileLockDeploymentPollExitsImmediatelyWhenFree(): void
    {
        // 文件锁形态死亡判别：无锁无标记 = 真死亡，宽限立即退出交还重建权。
        [$coordinator] = $this->coordinatorWithPlainPool();

        $started = \microtime(true);
        $response = $coordinator->pollForPublishedResponse('GET', 1500);
        $elapsedMs = (\microtime(true) - $started) * 1000;

        self::assertNull($response);
        self::assertLessThan(800, $elapsedMs,
            '文件锁形态真死亡必须立即退出——实测 ' . \round($elapsedMs) . 'ms');
    }

    public function testFileLockDeploymentMarkerBlocksAcquire(): void
    {
        // 文件锁形态下发布在途标记仍走池写读——acquire 拒绝闸两路同语义。
        [$coordinator] = $this->coordinatorWithPlainPool();

        $coordinator->markPublishInFlight('GET');
        self::assertTrue($coordinator->isPublishInFlight('GET'));
        self::assertNull($coordinator->acquireBuildLock('GET'),
            '文件锁形态标记在也必须拒绝 acquire（Path D 闸两路同义）');
        self::assertTrue($coordinator->isBuildLockBusy('GET'));

        $coordinator->clearPublishInFlight('GET');
        $lock = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($lock, '清除后必须恢复可获锁');
        $coordinator->releaseBuildLock($lock);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * 文件锁形态（生产真实形态：single_flight 池 FileAdapter 非原子 →
     * resolveAtomicCacheAdapter 返 null → acquireBuildLock 走 flock fallback）。
     * @return array{0: FullPageCacheCoordinator}
     */
    private function coordinatorWithPlainPool(): array
    {
        $pool = new PublishMarkerInMemoryPool(null);
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string { return str_repeat('b', 64); }
            public function bump(string $namespace): array { return []; }
            public function bumpMany(array $namespaces): array { return []; }
        };
        $coordinator = new FullPageCacheCoordinator(
            cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()),
        );

        return [$coordinator];
    }

    /**
     * @return array{0: FullPageCacheCoordinator, 1: InMemoryAtomicAdapter}
     */
    private function coordinatorWithAtomicPool(): array
    {
        $adapter = new InMemoryAtomicAdapter();
        $pool = new PublishMarkerInMemoryPool($adapter);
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

    private function setCurrentFpcUri(string $fullUri, string $requestUri): void
    {
        WelineEnv::set('full_request_uri', $fullUri, 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', $fullUri, 'unit-test');
        WelineEnv::set('request.uri', $requestUri, 'unit-test');
        Context::current()?->set('input.server.REQUEST_URI', $requestUri);
    }
}

/**
 * 进程内内存原子适配器：CAS/get/set/delete 同一存储——与生产 shared CAS
 * 池同一接口语义，且无环境依赖（shared memory/Redis/文件锁均不碰）。
 */
final class InMemoryAtomicAdapter implements AtomicCacheAdapterInterface
{
    /** @var array<string, mixed> */
    private array $store = [];

    public function compareAndSet(string $key, mixed $expected, mixed $value, int $ttl = 0): bool
    {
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

/**
 * 进程内内存缓存池：转发到注入适配器，getAdapter() 暴露给
 * resolveAtomicCacheAdapter——与生产 CacheManager pool 同一形状。
 */
final class PublishMarkerInMemoryPool implements \Weline\Framework\Cache\Contract\CachePoolInterface
{
    /** @var array<string, mixed> */
    private array $store = [];

    public function __construct(private readonly ?object $adapter = null)
    {
    }

    public function getAdapter(): ?object
    {
        return $this->adapter;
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

    public function getIdentity(): string
    {
        return 'router';
    }

    public function getTip(): string
    {
        return 'unit-test';
    }

    public function isPermanent(): bool
    {
        return false;
    }

    public function getMultiple(array $keys): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    public function setMultiple(array $values, int $ttl = 0): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string)$key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function getStats(): array
    {
        return ['identity' => 'router', 'hits' => 0, 'misses' => 0, 'hit_ratio' => 0.0, 'permanent' => false];
    }

    public function getCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): mixed
    {
        return $this->get($key);
    }

    public function setCustom(string $key, mixed $value, int $ttl = 0, bool $website = false, bool $lang = false, bool $currency = false): bool
    {
        return $this->set($key, $value, $ttl);
    }

    public function deleteCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): bool
    {
        return $this->delete($key);
    }

    public function hasCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): bool
    {
        return $this->has($key);
    }
}
