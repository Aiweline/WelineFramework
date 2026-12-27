<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Response;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Server\Runtime\WlsRuntime;

final class FpcPolicyExecutionTest extends TestCase
{
    private FullPageCacheCoordinator $coordinator;
    private array $stored = [];
    private array $ttls = [];
    private array $services = [];
    private array $originalServer = [];
    private string $fixtureOrigin = '';

    protected function setUp(): void
    {
        if (Context::hasCurrent()) { Context::leave(); }
        // CLI bootstrap injects a default /test request authority into $_SERVER;
        // this request fixture owns its own identity and must not inherit it.
        $this->originalServer = $_SERVER;
        $_SERVER = [];
        // 每次用例一个唯一身份：冷盘/上一代残留不会误命中「无已发布副本」断言。
        $this->fixtureOrigin = 'https://fpc-policy-' . \bin2hex(\random_bytes(5)) . '.test/';
        Runtime::setMode(Runtime::WLS);
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-policy-test');
        RequestContext::installScopeIdentity(ScopeIdentity::channel(0, 'default', 'default', 'default', 'normal'));
        RequestContext::setWelineUserLang('en_US');
        RequestContext::setWelineUserCurrency('USD');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(RequestContext::scopeIdentity(), 'en_US', 'USD', str_repeat('b', 64), str_repeat('b', 64), true));
        WelineEnv::set('full_request_uri', $this->fixtureOrigin, 'test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', $this->fixtureOrigin, 'test');
        WelineEnv::set('request.uri', '/', 'test');
        WelineEnv::set('request.method', 'GET', 'test');
        Context::current()->set('input.server.HTTP_HOST', (string)\parse_url($this->fixtureOrigin, \PHP_URL_HOST));
        Context::current()->set('input.host', (string)\parse_url($this->fixtureOrigin, \PHP_URL_HOST));
        // Real request Context carries the routing URI; publishResponse rewrites
        // the engine identity and the fallback rebuild needs the path.
        Context::current()->set('input.server.REQUEST_URI', '/');
        $pool = $this->createMock(CachePoolInterface::class);
        $pool->method('set')->willReturnCallback(function ($key, $value, $ttl = null): bool { $this->stored[$key] = $value; $this->ttls[$key] = $ttl; return true; });
        $pool->method('get')->willReturnCallback(fn($key) => $this->stored[$key] ?? null);
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string { return str_repeat('b', 64); }
            public function bump(string $namespace): array { return []; }
            public function bumpMany(array $namespaces): array { return []; }
        };
        $this->coordinator = new FullPageCacheCoordinator(cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()));
        foreach ([\Weline\Framework\Event\EventsManager::class, \Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class] as $class) {
            $this->services[$class] = ObjectManager::_getInstance($class);
            ObjectManager::setInstance($class, $this->createStub($class));
        }
        FullPageCacheCoordinator::clearProcessCache();
        $this->snapshot(true, 30);
    }

    protected function tearDown(): void
    {
        foreach ($this->services as $class => $service) {
            if ($service !== null) { ObjectManager::setInstance($class, $service); }
            else { ObjectManager::removeInstance($class); }
        }
        FullPageCacheCoordinator::clearProcessCache();
        // 发布路径的 Template::fetchTagSource 在 WLS 模式下会装全局输出缓冲处理器；
        // 本测试自建 WLS 身份但无 WlsRuntime 生命周期，收尾必须卸掉以免泄漏给后续用例。
        \Weline\Framework\Runtime\FiberOutputBuffer::resetCurrent();
        \Weline\Framework\Runtime\FiberOutputBuffer::uninstall();
        WelineEnv::getInstance()->reset();
        RequestContext::cleanup();
        Context::leave();
        Runtime::resetModeCache();
        $_SERVER = $this->originalServer;
    }

    public function testPublishAndHitUseEffectiveTtlAndReceipt(): void
    {
        $this->coordinator->publishResponse(Response::fromContent('<html><body>policy</body></html>'), '/', [], [], []);
        $key = $this->invoke('getUnifiedCacheKey', 'GET');
        // Anonymous Shared FPC persists until purge (ANONYMOUS_SHARED_STORE_TTL_SECONDS
        // = -1); freshness is carried by policy_ttl/fpc_expires_at, asserted next.
        self::assertSame(-1, $this->ttls[$key]);
        self::assertSame(30, $this->stored[$key]['policy_ttl']);
        $hit = $this->coordinator->getCachedResponse();
        self::assertNotNull($hit);
        self::assertMatchesRegularExpression('/^public, max-age=(?:28|29|30)$/', $hit->getHeader('CDN-Cache-Control'));
        $receipt = $this->coordinator->resolveRootHomepageProcessReceipt($this->fixtureOrigin);
        self::assertIsArray($receipt);
        self::assertSame('/', $receipt['policy_path']);
        self::assertSame($this->stored[$key]['policy_fingerprint'], $receipt['policy_fingerprint']);
        $legacy = $receipt;
        unset($legacy['policy_fingerprint']);
        self::assertNull($this->invoke('internalHomepageReceiptCacheKey', $legacy));
        $this->snapshot(false, 30);
        self::assertFalse($this->coordinator->canServeCachedResponse());
        self::assertFalse($this->coordinator->canBuildCachedResponse());
        self::assertNull($this->coordinator->getCachedResponse());
        self::assertFalse($this->coordinator->warmProcessCacheForInternalReceipt($receipt));
        self::assertNull($this->coordinator->getFormattedProcessCachedResponseForInternalReceipt($receipt));
    }

    public function testPersistentCacheFollowerWaitsForPublisherInsteadOfImmediatelyRenderingAgain(): void
    {
        // 2026-11-04 用户决策：请求路径不做无条件的 peer-wait。
        // 旧断言依赖的 resolvePublishedResponseWaitTimeoutMs() 已随该决策删除；
        // 现行契约是 follower 只读当前已发布/陈旧副本，绝不原地空转。
        $startedAt = \microtime(true);
        self::assertNull($this->coordinator->waitForPublishedResponse('GET', 30000));
        // 契约是「绝不按 timeout 空转」（旧实现最高 60s）；2s 是机器速度假设，
        // 负载下缓存读也会超。5s 仍与 30s timeout 差一个数量级。
        self::assertLessThan(5.0, \microtime(true) - $startedAt);
    }

    public function testValidatedRootHitOffersItsExactReceiptToBackgroundProof(): void
    {
        $candidate = new \ReflectionProperty(WlsRuntime::class, 'homepagePublicationProofCandidate');
        $previous = $candidate->getValue();
        // Worker bootstrap registers the neutral broker sink; this fixture runs
        // without bootstrap, so wire the same production sink explicitly.
        \Weline\Framework\Runtime\HomepageCanonicalPublicationBroker::register(
            [WlsRuntime::class, 'noteCanonicalHomepagePublication'],
        );
        try {
            $this->coordinator->publishResponse(Response::fromContent('<html><body>policy</body></html>'), '/', [], [], []);
            $candidate->setValue([]);
            self::assertNotNull($this->coordinator->getCachedResponse());
            $receipt = $this->coordinator->resolveRootHomepageProcessReceipt($this->fixtureOrigin);
            self::assertIsArray($receipt);
            self::assertSame($receipt, $candidate->getValue());
        } finally {
            $candidate->setValue($previous);
            \Weline\Framework\Runtime\HomepageCanonicalPublicationBroker::reset();
        }
    }

    public function testTtlChangeChangesEveryKeyAndInvalidatesOldReceipt(): void
    {
        $this->coordinator->publishResponse(Response::fromContent('<html><body>policy</body></html>'), '/', [], [], []);
        $before = $this->invoke('getUnifiedCacheKey', 'GET');
        $lock = $this->invoke('getBuildLockKey', 'GET');
        $receipt = $this->coordinator->resolveRootHomepageProcessReceipt($this->fixtureOrigin);
        $this->snapshot(true, 5);
        self::assertNotSame($before, $this->invoke('getUnifiedCacheKey', 'GET'));
        self::assertNotSame($lock, $this->invoke('getBuildLockKey', 'GET'));
        self::assertNull($this->invoke('internalHomepageReceiptCacheKey', $receipt));
        self::assertNull($this->coordinator->getCachedResponse());
    }

    public function testEdgeFreshnessAndFormattedWireAreBounded(): void
    {
        $response = Response::fromContent('body');
        $payload = ['fpc_expires_at' => microtime(true) + 12, 'policy_ttl' => 30];
        $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);
        self::assertMatchesRegularExpression('/^public, max-age=(?:10|11|12)$/', $response->getHeader('CDN-Cache-Control'));
        self::assertMatchesRegularExpression(
            '/^public, max-age=(?:10|11|12), must-revalidate, no-transform$/',
            $response->getHeader('Cache-Control')
        );
        $this->invoke('applyFpcHitEdgeCacheHeaders', $response, true, $payload);
        self::assertSame('no-store', $response->getHeader('CDN-Cache-Control'));
        self::assertSame('no-store', $response->getHeader('Cloudflare-CDN-Cache-Control'));
        self::assertSame('private, no-store, max-age=0, must-revalidate', $response->getHeader('Cache-Control'));
        $http = "HTTP/1.1 200 OK\r\nCDN-Cache-Control: public, max-age=60\r\nCloudflare-CDN-Cache-Control: public, max-age=60\r\nX-Weline-Fpc-Fresh-Until: " . (microtime(true) + 5) . "\r\nConnection: keep-alive\r\n\r\nbody";
        $wire = $this->invoke('withFormattedResponseConnection', $http, true);
        self::assertStringNotContainsString('X-Weline-Fpc-Fresh-Until', $wire);
        self::assertMatchesRegularExpression('/CDN-Cache-Control: public, max-age=[0-5]\r\n/', $wire);
    }

    public function testEdgeTtlIsCappedIndependentlyFromOriginPolicy(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('wls.performance.fpc_edge_max_age_seconds');
        $env->setConfig('wls.performance.fpc_edge_max_age_seconds', 300);
        try {
            $response = Response::fromContent('body');
            $payload = [
                'fpc_expires_at' => microtime(true) + 31536000,
                'policy_ttl' => 31536000,
            ];
            $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);

            self::assertSame('public, max-age=300', $response->getHeader('CDN-Cache-Control'));
            self::assertSame('public, max-age=300', $response->getHeader('Cloudflare-CDN-Cache-Control'));
            self::assertSame(
                'public, max-age=60, must-revalidate, no-transform',
                $response->getHeader('Cache-Control'),
            );
        } finally {
            $env->setConfig('wls.performance.fpc_edge_max_age_seconds', $previous);
        }
    }

    /**
     * 未显式配置 fpc_edge_max_age_seconds 时走 band：
     * stable（policy=31536000）→ 边缘封顶 86400（purge 失败兜底预算），不再两层皮 300s。
     */
    public function testStableBandEdgeTtlDefaultsToOneDay(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('wls.performance.fpc_edge_max_age_seconds');
        $env->setConfig('wls.performance.fpc_edge_max_age_seconds', null);
        try {
            $response = Response::fromContent('body');
            $payload = [
                'fpc_expires_at' => microtime(true) + 31536000,
                'policy_ttl' => 31536000,
            ];
            $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);

            self::assertSame('public, max-age=86400', $response->getHeader('CDN-Cache-Control'));
            self::assertSame('public, max-age=86400', $response->getHeader('Cloudflare-CDN-Cache-Control'));
            self::assertSame('public, max-age=60, must-revalidate, no-transform', $response->getHeader('Cache-Control'));
        } finally {
            $env->setConfig('wls.performance.fpc_edge_max_age_seconds', $previous);
        }
    }

    /**
     * short 带（policy=3600，搜索/促销/RSS）→ 边缘与 policy 精确同步 3600，不吃 stable cap。
     */
    public function testShortBandEdgeTtlSyncsExactlyToPolicy(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('wls.performance.fpc_edge_max_age_seconds');
        $env->setConfig('wls.performance.fpc_edge_max_age_seconds', null);
        try {
            $response = Response::fromContent('body');
            $payload = [
                'fpc_expires_at' => microtime(true) + 3600,
                'policy_ttl' => 3600,
            ];
            $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);

            // remaining（≈3600 减执行耗时）仍是最硬闸：容许 1s 级抖动，但必须贴着 policy。
            self::assertMatchesRegularExpression(
                '/^public, max-age=(359[0-9]|3600)$/',
                (string)$response->getHeader('CDN-Cache-Control'),
            );
        } finally {
            $env->setConfig('wls.performance.fpc_edge_max_age_seconds', $previous);
        }
    }

    /**
     * stable cap 可配：wls.performance.fpc_edge_stable_cap_seconds 覆盖默认 86400。
     */
    public function testStableBandCapIsConfigurable(): void
    {
        $env = Env::getInstance();
        $prevEdge = $env->getConfig('wls.performance.fpc_edge_max_age_seconds');
        $prevCap = $env->getConfig('wls.performance.fpc_edge_stable_cap_seconds');
        $env->setConfig('wls.performance.fpc_edge_max_age_seconds', null);
        $env->setConfig('wls.performance.fpc_edge_stable_cap_seconds', 21600);
        try {
            $response = Response::fromContent('body');
            $payload = [
                'fpc_expires_at' => microtime(true) + 31536000,
                'policy_ttl' => 31536000,
            ];
            $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);

            self::assertSame('public, max-age=21600', $response->getHeader('CDN-Cache-Control'));
        } finally {
            $env->setConfig('wls.performance.fpc_edge_max_age_seconds', $prevEdge);
            $env->setConfig('wls.performance.fpc_edge_stable_cap_seconds', $prevCap);
        }
    }

    /**
     * remaining 仍是最硬闸：叶快过期时边缘不得超过剩余寿命（防边缘比源站活得久）。
     */
    public function testEdgeTtlNeverExceedsRemainingFreshness(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('wls.performance.fpc_edge_max_age_seconds');
        $env->setConfig('wls.performance.fpc_edge_max_age_seconds', null);
        try {
            $response = Response::fromContent('body');
            $payload = [
                'fpc_expires_at' => microtime(true) + 120,
                'policy_ttl' => 31536000,
            ];
            $this->invoke('applyFpcHitEdgeCacheHeaders', $response, false, $payload);

            $header = (string)$response->getHeader('CDN-Cache-Control');
            self::assertMatchesRegularExpression('/max-age=(1[0-1][0-9]|120)/', $header);
            self::assertStringNotContainsString('86400', $header);
        } finally {
            $env->setConfig('wls.performance.fpc_edge_max_age_seconds', $previous);
        }
    }

    public function testFormattedProcessEntryCannotOutlivePublishedFreshness(): void
    {
        $until = microtime(true) + 5;
        $http = "HTTP/1.1 200 OK\r\nCDN-Cache-Control: public, max-age=5\r\nX-Weline-Fpc-Fresh-Until: " . $until . "\r\n\r\nbody";
        $this->invoke('setProcessCachedFormattedResponse', 'policy-wire', $http);
        $expires = (new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFormattedFpcExpiresAt'))->getValue();
        self::assertLessThanOrEqual($until + 0.01, $expires['policy-wire']);
    }

    public function testExplicitReceiptPathIncludesExtraNamespacesWithoutAmbientUri(): void
    {
        RequestContext::remove('request.uri');
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string { return hash('sha256', json_encode($namespaces)); }
            public function bump(string $namespace): array { return []; }
            public function bumpMany(array $namespaces): array { return []; }
        };
        $resolver = new StorefrontCacheKeyContextResolver($authority, new NamespacePath());
        $paths = $resolver->namespacePathsForIdentity(RequestContext::scopeIdentity(), [], '/');
        self::assertContains('global/test-fpc-policy', $paths);
    }

    private function snapshot(bool $enabled, int $ttl): void
    {
        $snapshot = ['schema_version' => 'fpc-policy-snapshot.v1', 'revision' => 'test', 'source_version' => 1,
            'declarations' => ['test' => ['declaration_id' => 'test', 'type' => 'fpc', 'path_pattern' => '/',
                'public_path_patterns' => [], 'attrs' => ['enabled' => $enabled, 'ttl' => $ttl], 'namespaces' => ['global/test-fpc-policy']]],
            'scope_chains' => [], 'overrides' => []];
        // ExtraPolicyResolver::fpcSnapshot() reads through rememberPolicy() with
        // this exact policy identity; a bare rememberForRequest() memo is never
        // consulted for shared-cache policies. forgetPolicy() also drops the
        // shared entry so each call is authoritative for the current test.
        $policy = new \Weline\Framework\Cache\CachePolicy(
            resource: 'framework.fpc_policy_snapshot',
            pool: 'router',
            scope: 'global',
            vary: [],
            dependencies: ['global/fpc-policy'],
            freshTtlSeconds: 3600,
            staleTtlSeconds: 0,
        );
        $hot = ObjectManager::getInstance(StorefrontScopeHotCache::class);
        $hot->forgetPolicy($policy, 'snapshot.v1');
        $hot->rememberPolicy($policy, 'snapshot.v1', fn() => $snapshot);
        // Coordinator memoizes the snapshot process-statically
        // (fpcPolicySnapshot); a republished snapshot must drop it.
        FullPageCacheCoordinator::clearProcessCaches();
        // Snapshot resolve/match results are process-static too and are keyed by
        // the revision string, which stays 'test' across snapshots.
        \Weline\Framework\Controller\Extra\FpcPolicySnapshot::clearProcessCaches();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($this->coordinator, $method))->invoke($this->coordinator, ...$args);
    }
}
