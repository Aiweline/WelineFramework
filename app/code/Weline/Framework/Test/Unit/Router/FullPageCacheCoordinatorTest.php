<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\State;
use Weline\Server\Cache\Adapter\WlsMemoryAdapter;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Fpc\FpcPurgeWatermark;
use Weline\Framework\Http\Response;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Session\SessionCookieNameResolver;

final class FullPageCacheCoordinatorTest extends TestCase
{
    private array $originalServer = [];
    private ?array $originalAllowedCurrencyCodeMap = null;
    private ?string $originalAllowedCurrencyCodeScope = null;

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
        RequestContext::cleanup();
        WelineEnv::getInstance()->reset();
        Runtime::setMode(Runtime::WLS);
        FullPageCacheCoordinator::clearProcessCache();
        // The FPC policy snapshot and its resolve/match results are process
        // statics keyed by a revision string that other test files reuse.
        FullPageCacheCoordinator::clearProcessCaches();
        \Weline\Framework\Controller\Extra\FpcPolicySnapshot::clearProcessCaches();
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-coordinator-test');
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
        WelineEnv::set('full_request_uri', 'https://example.test/', 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', 'https://example.test/', 'unit-test');
        WelineEnv::set('request.uri', '/', 'unit-test');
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
        \Weline\Framework\Http\CookieScope::setPolicyResolverOverride(null);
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
        // Runtime was forced to WLS; Response::setBody() region capture installs
        // the process output handler that a real worker keeps for its lifetime.
        \Weline\Framework\Runtime\FiberOutputBuffer::uninstall();
        Runtime::resetModeCache();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        $_SERVER = $this->originalServer;
    }

    public function testBrowserStylesheetCannotEnterHtmlCacheThroughWildcardAccept(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $this->setCurrentFpcUri('https://example.test/theme/frontend/disk/override?theme_id=3', '/theme/frontend/disk/override?theme_id=3');
        WelineEnv::setServer('HTTP_ACCEPT', 'text/css,*/*;q=0.1', 'unit-test');
        WelineEnv::set('server.http_accept', 'text/css,*/*;q=0.1', 'unit-test');

        self::assertFalse($coordinator->canServeCachedResponse());
        self::assertFalse($coordinator->canBuildCachedResponse());
    }

    public function testBrowserDocumentAndGenericRequestsContinueToUseHtmlCache(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        foreach (['text/html,application/xhtml+xml,*/*;q=0.8', '*/*', ''] as $accept) {
            WelineEnv::setServer('HTTP_ACCEPT', $accept, 'unit-test');
            WelineEnv::set('server.http_accept', $accept, 'unit-test');
            self::assertTrue($coordinator->canServeCachedResponse(), $accept);
        }
    }

    public function testGetCachedResponseRestoresLegacyHeadersAndStatus(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $pool->set(
            $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET'),
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 201,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html><body>cached</body></html>',
                KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                    'Content-Type: text/html; charset=utf-8',
                    'Cache-Control: public, max-age=60',
                    'Content-Length: 999',
                    'X-Frame-Options: ALLOWALL',
                    'Access-Control-Allow-Origin: https://stale-policy.example',
                ],
            ]
        );

        $response = $coordinator->getCachedResponse('GET');

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('<html><body>cached<!--data-weline-global-region:body_end-->', $response->getBody());
        self::assertSame('text/html; charset=utf-8', $response->getHeader('Content-Type'));
        // FPC HIT re-derives edge/browser freshness from payload TTL
        // (applyFpcHitEdgeCacheHeaders) instead of replaying the origin header;
        // a legacy payload without policy_ttl/expires_at has no provable
        // remaining TTL, so it is not handed to CDN as fresh.
        self::assertSame('private, no-store, max-age=0, must-revalidate', $response->getHeader('Cache-Control'));
        self::assertNull($response->getHeader('Content-Length'));
        self::assertSame('SAMEORIGIN', $response->getHeader('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame('1; mode=block', $response->getHeader('X-XSS-Protection'));
        self::assertNull($response->getHeader('Access-Control-Allow-Origin'));
        self::assertSame('HIT', $response->getHeader('X-Weline-FPC'));
        self::assertTrue((bool)WelineEnv::get('response.from_cache', false));
    }

    public function testExternalizedLargePayloadRemainsEligibleForSharedStale(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $method = new \ReflectionMethod(FullPageCacheCoordinator::class, 'shouldPublishSharedStalePayload');
        $method->setAccessible(true);

        self::assertTrue($method->invoke($coordinator, [
            'fpc_body_file' => [
                'path' => 'var/cache/weline-fpc-body/test',
                'bytes' => 2 * 1024 * 1024,
            ],
        ]));
        self::assertTrue($method->invoke($coordinator, [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => str_repeat('x', 1024),
            'fpc_gzip_b64' => str_repeat('a', 2048),
        ]));
    }

    public function testStaleResponseSurvivesExpiredFreshPayloadDeadline(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $staleKey = (string)(new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'buildStaleCacheKey',
        ))->invoke($coordinator, $freshKey);
        $pool->set($staleKey, [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html><body>stale homepage</body></html>',
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            'fpc_html_urls_validated' => true,
            'fpc_expires_at' => \microtime(true) - 30,
        ], 86400);

        $response = $coordinator->getStaleCachedResponseForRebuild('GET');

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('STALE', $response->getHeader('X-Weline-FPC'));
        self::assertStringContainsString('<html><body>stale homepage<!--data-weline-global-region:body_end-->', $response->getBody());
    }

    public function testProcessStaleCopySurvivesFreshExpiryWithoutSharedMemory(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $staleKey = (string)(new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'buildStaleCacheKey',
        ))->invoke($coordinator, $freshKey);
        $payload = [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html><body>cached homepage</body></html>',
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            'fpc_html_urls_validated' => true,
            'fpc_expires_at' => \microtime(true) + 30,
        ];
        (new \ReflectionMethod(FullPageCacheCoordinator::class, 'setProcessCachedPayload'))
            ->invoke($coordinator, $freshKey, $payload);

        $expiresProperty = new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFpcPayloadExpiresAt');
        $expires = $expiresProperty->getValue();
        self::assertArrayHasKey($staleKey, $expires);
        $expires[$freshKey] = \microtime(true) - 1;
        $expiresProperty->setValue(null, $expires);
        $payloadProperty = new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFpcPayloadCache');
        $cachedPayloads = $payloadProperty->getValue();
        $cachedPayloads[$staleKey]['fpc_expires_at'] = \microtime(true) - 1;
        $payloadProperty->setValue(null, $cachedPayloads);

        self::assertSame(
            'STALE',
            $coordinator->getStaleCachedResponseForRebuild('GET')?->getHeader('X-Weline-FPC'),
        );
    }

    public function testPrivateSessionPayloadDoesNotCreateProcessStaleCopy(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $staleKey = (string)(new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'buildStaleCacheKey',
        ))->invoke($coordinator, $freshKey);
        (new \ReflectionMethod(FullPageCacheCoordinator::class, 'setProcessCachedPayload'))
            ->invoke($coordinator, $freshKey, [
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html>private page</html>',
                'fpc_expires_at' => \microtime(true) + 30,
                'fpc_variant' => ['session' => \sha1('test-session')],
            ]);

        $cached = (new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFpcPayloadCache'))
            ->getValue();
        self::assertArrayHasKey($freshKey, $cached);
        self::assertArrayNotHasKey($staleKey, $cached);
    }

    public function testHotHomepageStaleCopySurvivesOtherProcessCacheInserts(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $staleKey = (string)(new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'buildStaleCacheKey',
        ))->invoke($coordinator, $freshKey);
        $receipts = new \ReflectionProperty(FullPageCacheCoordinator::class, 'processLocalizedHomepageReceipts');
        $receipts->setValue(null, ['homepage' => ['cache_key' => $freshKey]]);
        $set = new \ReflectionMethod(FullPageCacheCoordinator::class, 'setProcessCachedPayload');
        $payload = [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html><body>homepage</body></html>',
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            'fpc_html_urls_validated' => true,
            'fpc_expires_at' => \microtime(true) + 30,
        ];
        $set->invoke($coordinator, $freshKey, $payload);
        for ($index = 0; $index < 24; $index++) {
            $set->invoke($coordinator, 'other-' . $index, $payload);
        }

        $cached = (new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFpcPayloadCache'))
            ->getValue();
        self::assertArrayHasKey($freshKey, $cached);
        self::assertArrayHasKey($staleKey, $cached);
        $cached[$staleKey]['fpc_expires_at'] = \microtime(true) - 1;
        (new \ReflectionProperty(FullPageCacheCoordinator::class, 'processFpcPayloadCache'))
            ->setValue(null, $cached);
        self::assertSame(
            'STALE',
            $coordinator->getStaleCachedResponseForRebuild('GET')?->getHeader('X-Weline-FPC'),
        );
    }

    public function testExpiredFreshReadKeepsStaleResponseAvailable(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $staleKey = (string)(new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'buildStaleCacheKey',
        ))->invoke($coordinator, $freshKey);
        $payload = [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html><body>stale homepage</body></html>',
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            'fpc_html_urls_validated' => true,
            'fpc_expires_at' => \microtime(true) - 0.1,
        ];
        $pool->set($freshKey, $payload, 3600);
        $pool->set($staleKey, $payload, 86400);

        self::assertNull($coordinator->getCachedResponse('GET'));
        self::assertTrue($pool->has($staleKey));
        $stale = $coordinator->getStaleCachedResponseForRebuild('GET');
        self::assertSame('STALE', $stale?->getHeader('X-Weline-FPC'));
        // 过期副本必须打标：Core 据此把它降级为持有态（拿锁就重建），否则 TTL 一到永久 STALE。
        self::assertSame('1', $stale?->getHeader('X-Weline-FPC-Expired'));
    }

    public function testExpiredReadCannotDeleteAConcurrentFreshPublication(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $newPayload = [KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html>new publication</html>'];
        $pool->set($freshKey, $newPayload, 3600);

        $expired = [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => '<html>old publication</html>',
            'fpc_expires_at' => \microtime(true) - 1,
        ];
        $result = (new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'prepareCachedPayloadForHit',
        ))->invoke($coordinator, $freshKey, $expired, '<html>old publication</html>', false, false);

        self::assertNull($result);
        self::assertSame($newPayload, $pool->get($freshKey));
    }

    public function testCooperativeFpcYieldIsAlwaysOnForPersistentRequests(): void
    {
        $method = new \ReflectionMethod(FullPageCacheCoordinator::class, 'cooperativeBuildYield');
        $file = $method->getFileName();

        self::assertIsString($file);
        // 2026-10-30 用户指定：协作让出必须恒开，不再提供 env 开关（源码里不得出现该判断）。
        $lines = \file($file);
        self::assertIsArray($lines);

        $source = \implode('', \array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        self::assertStringNotContainsString('fpc_cooperative_yield_enabled', $source);
        self::assertStringContainsString('SchedulerSystem::yield()', $source);
    }

    public function testBuildLockAllowsSinglePublisherAndFollowersReadPublishedResponse(): void
    {
        $adapter = new class extends WlsMemoryAdapter {
            /**
             * @var array<string, mixed>
             */
            private array $lockStore = [];

            public function __construct()
            {
            }

            public function compareAndSet(string $key, mixed $expected, mixed $value, int $ttl = 0): bool
            {
                $current = $this->lockStore[$key] ?? null;
                if ($current !== $expected) {
                    return false;
                }

                if ($value === null) {
                    unset($this->lockStore[$key]);
                } else {
                    $this->lockStore[$key] = $value;
                }

                return true;
            }
        };

        $pool = new InMemoryCachePool($adapter);
        $coordinator = $this->coordinator($pool);

        $lockA = $coordinator->acquireBuildLock('GET');
        $lockB = $coordinator->acquireBuildLock('GET');

        self::assertNotNull($lockA);
        self::assertNull($lockB);

        // A follower must not be allowed to render while the publisher still
        // owns the shared build lock, even if its first wait interval expires.
        $busy = $coordinator->waitForPublishedResponseOrBuildLock('GET', 1);
        self::assertNull($busy['response']);
        self::assertNull($busy['lock']);

        $pool->getCalls = 0;
        $busy = $coordinator->waitForPublishedResponseOrBuildLock('GET', 1000);
        self::assertNull($busy['response']);
        self::assertNull($busy['lock']);
        self::assertLessThan(20, $pool->getCalls, 'Followers must back off cache probes under a held build lock.');

        $response = Response::html('<html><body>fresh</body></html>', 200)
            ->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, '/', ['id' => 'home'], ['module' => 'Test_Module'], [], 'GET');

        $follower = $coordinator->waitForPublishedResponseOrBuildLock('GET', 1);
        self::assertInstanceOf(Response::class, $follower['response']);
        self::assertNull($follower['lock']);

        $published = $coordinator->waitForPublishedResponse('GET', 1);
        self::assertInstanceOf(Response::class, $published);
        self::assertStringContainsString('<html><body>fresh<!--data-weline-global-region:body_end-->', $published->getBody());
        // Cache-Control is re-derived on every FPC HIT: browser TTL defaults to
        // 60s and is capped by the payload's remaining/policy TTL; the stored
        // origin header is not replayed (cf. FpcPolicyExecutionTest edge tests).
        self::assertMatchesRegularExpression(
            '/^public, max-age=(?:[1-9]|[1-5][0-9]|60), must-revalidate, no-transform$/',
            (string)$published->getHeader('Cache-Control'),
        );
        self::assertSame('HIT', $published->getHeader('X-Weline-FPC'));

        $coordinator->releaseBuildLock($lockA);
        $lockC = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($lockC);
        $coordinator->releaseBuildLock($lockC);

    }

    public function testTimedOutFollowerTakesFreeBuildLockAfterPeerReleaseWithoutPublish(): void
    {
        $adapter = new class extends WlsMemoryAdapter {
            /** @var array<string, mixed> */
            private array $lockStore = [];

            public function __construct()
            {
            }

            public function compareAndSet(string $key, mixed $expected, mixed $value, int $ttl = 0): bool
            {
                $current = $this->lockStore[$key] ?? null;
                if ($current !== $expected) {
                    return false;
                }

                if ($value === null) {
                    unset($this->lockStore[$key]);
                } else {
                    $this->lockStore[$key] = $value;
                }

                return true;
            }
        };

        $pool = new InMemoryCachePool($adapter);
        $coordinator = $this->coordinator($pool);

        $held = $coordinator->acquireBuildLock('GET');
        self::assertNotNull($held);
        $empty = $coordinator->waitForPublishedResponseOrBuildLock('GET', 1);
        self::assertNull($empty['response']);
        self::assertNull($empty['lock']);
        $coordinator->releaseBuildLock($held);

        // Peer released without publishing — follower must take the free lock.
        $takeover = $coordinator->waitForPublishedResponseOrBuildLock('GET', 1);
        self::assertNull($takeover['response']);
        self::assertNotNull($takeover['lock']);
        $coordinator->releaseBuildLock($takeover['lock']);
    }

    public function testPortQualifiedLoggedInSessionStillBuildsPublicFpc(): void
    {
        \Weline\Framework\Http\CookieScope::setPolicyResolverOverride(static fn(): array => [
            'active' => true, 'name_suffix' => '_w0', 'mount_path' => '/',
        ]);
        $sid = str_repeat('a', 32);
        Context::current()->set('input.server.HTTP_HOST', '127.0.0.1:9502');
        Context::current()->set('input.server.SERVER_PORT', 9502);
        Context::current()->set('input.host', '127.0.0.1');
        // CookieScope authority resolves to _{port}_w0; keep port-only alias in the jar too.
        $cookieHeader = 'WELINE_CUSTOMER_SESSID_9502=' . $sid . '; WELINE_CUSTOMER_SESSID_9502_w0=' . $sid;
        Context::current()->set('input.server.HTTP_COOKIE', $cookieHeader);
        WelineEnv::setServer('HTTP_COOKIE', $cookieHeader, 'unit-test');
        $this->setKnownLoggedInSession($sid);

        $coordinator = $this->coordinator(new InMemoryCachePool());
        self::assertSame('WELINE_CUSTOMER_SESSID_9502_w0', SessionCookieNameResolver::resolve());
        self::assertSame($cookieHeader, Context::current()->server('HTTP_COOKIE', ''));
        self::assertTrue($coordinator->hasLoggedInFrontendSessionForCache());
        // Storefront SSR is the anonymous shell. Login may still be observed,
        // but it must not block serve, build, or publish of the public page.
        self::assertTrue($coordinator->canServeCachedResponse('GET'));
        self::assertTrue($coordinator->canBuildCachedResponse('GET'));
        self::assertTrue($coordinator->canPublishResponse(
            Response::html('<html>public</html>')->setHeader('Cache-Control', 'public'),
            'GET',
        ));
    }

    public function testBrowserReloadMaxAgeZeroDoesNotBypassSharedFpcServe(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());

        // Chrome ordinary reload: Cache-Control: max-age=0 (+ legacy Pragma).
        Context::current()->set('input.server.HTTP_CACHE_CONTROL', 'max-age=0');
        Context::current()->set('input.server.HTTP_PRAGMA', 'no-cache');
        WelineEnv::setServer('HTTP_CACHE_CONTROL', 'max-age=0', 'unit-test');
        WelineEnv::setServer('HTTP_PRAGMA', 'no-cache', 'unit-test');
        self::assertFalse($coordinator->shouldBypassCachedResponseForClientCacheControl());

        // Chrome DevTools Disable cache sends Cache-Control: no-cache; that
        // revalidates the browser disk cache, not shared origin FPC.
        Context::current()->set('input.server.HTTP_CACHE_CONTROL', 'no-cache');
        Context::current()->set('input.server.HTTP_PRAGMA', 'no-cache');
        WelineEnv::setServer('HTTP_CACHE_CONTROL', 'no-cache', 'unit-test');
        WelineEnv::setServer('HTTP_PRAGMA', 'no-cache', 'unit-test');
        self::assertFalse(
            $coordinator->shouldBypassCachedResponseForClientCacheControl(),
            'Cache-Control: no-cache must still allow shared FPC HIT',
        );

        Context::current()->set('input.server.HTTP_CACHE_CONTROL', 'no-store');
        Context::current()->set('input.server.HTTP_PRAGMA', '');
        WelineEnv::setServer('HTTP_CACHE_CONTROL', 'no-store', 'unit-test');
        WelineEnv::setServer('HTTP_PRAGMA', '', 'unit-test');
        self::assertTrue(
            $coordinator->shouldBypassCachedResponseForClientCacheControl(),
            'Cache-Control: no-store must still bypass shared FPC',
        );

        // Legacy Pragma-only clients (no Cache-Control) still bypass.
        Context::current()->set('input.server.HTTP_CACHE_CONTROL', '');
        Context::current()->set('input.server.HTTP_PRAGMA', 'no-cache');
        WelineEnv::setServer('HTTP_CACHE_CONTROL', '', 'unit-test');
        WelineEnv::setServer('HTTP_PRAGMA', 'no-cache', 'unit-test');
        self::assertTrue($coordinator->shouldBypassCachedResponseForClientCacheControl());
    }

    public function testCachedHitInjectsGlobalRegionsIntoPlaintextBody(): void
    {
        // Production defect (daocharms 2026-12-17): html-disk/FPC HIT bodies bypass
        // Response::setBody and the socket injector skips compressed responses, so a
        // baked page that missed compile-time region inlining serves visitors without
        // the pixel bootstrap (GA4 never fires on cached pages). The HIT assembly must
        // run the same idempotent injector the live-render path runs.
        $injector = new class implements \Weline\Framework\Runtime\GlobalRegionInjectorInterface {
            public function ensure(string $html, string $area = 'frontend'): string
            {
                return str_replace('</head>', '<!--data-weline-global-region:head--><script data-weline-pixel-bootstrap="1"></script></head>', $html);
            }

            public function render(string $region): string
            {
                return '';
            }

            public function resetRegions(): void
            {
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Framework\Runtime\GlobalRegionInjectorInterface::class,
            $injector
        );

        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $rawHtml = '<html><head><title>t</title></head><body>cached</body></html>';

        // Plain-identity HIT assembly: resolveEncodedHitBody is the single chokepoint
        // every cached-hit branch (html-disk / shared / process) passes through.
        $encodingMethod = new \ReflectionMethod($coordinator, 'resolveEncodedHitBody');
        $encodingMethod->setAccessible(true);
        [$body, $encoding] = $encodingMethod->invoke(
            $coordinator,
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => $rawHtml,
            ],
            '',
            null
        );

        self::assertNull($encoding, 'no Accept-Encoding must stay identity');
        self::assertStringContainsString(
            'data-weline-pixel-bootstrap',
            $body,
            'HIT plaintext body must carry the injected global region markup'
        );
        self::assertNotSame($rawHtml, $body, 'body must not be the raw cache entry');
    }

    public function testCachedHitCompressionRoundTripsInjectedRegions(): void
    {
        $injector = new class implements \Weline\Framework\Runtime\GlobalRegionInjectorInterface {
            public function ensure(string $html, string $area = 'frontend'): string
            {
                return str_replace('</head>', '<!--data-weline-global-region:head--><script data-weline-pixel-bootstrap="1"></script></head>', $html);
            }

            public function render(string $region): string
            {
                return '';
            }

            public function resetRegions(): void
            {
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Framework\Runtime\GlobalRegionInjectorInterface::class,
            $injector
        );

        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $rawHtml = '<html><head><title>t</title></head><body>cached</body></html>';
        $pool->set(
            $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET'),
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => $rawHtml,
                KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            ]
        );

        // Client that only accepts gzip must receive a compressed body that
        // decodes back to the INJECTED plaintext, never the raw cache entry.
        $encodingMethod = new \ReflectionMethod($coordinator, 'resolveEncodedHitBody');
        $encodingMethod->setAccessible(true);
        [$body, $encoding] = $encodingMethod->invoke(
            $coordinator,
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => $rawHtml,
            ],
            'gzip',
            'unit-test-key'
        );

        if ($encoding === 'gzip') {
            $decoded = \Weline\Framework\Http\ContentEncodingNegotiator::decode(
                $body,
                \Weline\Framework\Http\ContentEncodingNegotiator::ENCODING_GZIP
            );
            self::assertIsString($decoded);
            self::assertStringContainsString(
                'data-weline-pixel-bootstrap',
                $decoded,
                'gzip hit body must decode to injected plaintext, not the raw cache entry'
            );
        } else {
            self::assertStringContainsString('data-weline-pixel-bootstrap', $body);
        }
    }

    public function testCachedHitDoesNotDoubleInjectRegionsWhenMarkupAlreadyPresent(): void
    {
        $calls = 0;
        $injector = new class($calls) implements \Weline\Framework\Runtime\GlobalRegionInjectorInterface {
            public function __construct(private int &$calls)
            {
            }

            public function ensure(string $html, string $area = 'frontend'): string
            {
                $this->calls++;
                if (str_contains($html, '<!--data-weline-global-region:')) {
                    return $html;
                }

                return str_replace('</head>', '<!--data-weline-global-region:head--><script data-weline-pixel-bootstrap="1"></script></head>', $html);
            }

            public function render(string $region): string
            {
                return '';
            }

            public function resetRegions(): void
            {
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Framework\Runtime\GlobalRegionInjectorInterface::class,
            $injector
        );

        $alreadyInjected = '<html><head><title>t</title><!--data-weline-global-region:head--><script data-weline-pixel-bootstrap="1"></script></head><body>cached</body></html>';
        $encodingMethod = null;
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $encodingMethod = new \ReflectionMethod($coordinator, 'resolveEncodedHitBody');
        $encodingMethod->setAccessible(true);
        [$body] = $encodingMethod->invoke(
            $coordinator,
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => $alreadyInjected,
            ],
            '',
            null
        );

        self::assertSame(
            1,
            substr_count($body, 'data-weline-pixel-bootstrap'),
            'already-injected hit body must not gain a second region copy'
        );
    }

    public function testCachedHitInjectionSurvivesPollutedGlobalRegionMemo(): void
    {
        // Production defect root cause (daocharms 2026-12-17): GlobalRegion::render()
        // memoizes per region permanently inside the persistent worker. Once any earlier
        // MISS render (or warmup) touches a region, the memo is polluted; hit-time
        // injection without a reset then receives empty regions forever — the wire HIT
        // body lost the pixel bootstrap even though the injector itself was healthy.
        $injector = new class implements \Weline\Framework\Runtime\GlobalRegionInjectorInterface {
            public function ensure(string $html, string $area = 'frontend'): string
            {
                // Mimic the real injector contract: regions render through GlobalRegion,
                // which the memo pollutes; a hit-time assembly that forgets the reset
                // would inject nothing.
                $headMarkup = \Weline\Theme\Region\GlobalRegion::render(\Weline\Theme\Region\GlobalRegionSourceRewriter::REGION_HEAD);
                if ($headMarkup !== '') {
                    $html = \str_replace('</head>', '<!--data-weline-global-region:head-->' . $headMarkup . '</head>', $html);
                }

                return $html;
            }

            public function render(string $region): string
            {
                return '';
            }

            public function resetRegions(): void
            {
            }
        };
        \Weline\Framework\Manager\ObjectManager::setInstance(
            \Weline\Framework\Runtime\GlobalRegionInjectorInterface::class,
            $injector
        );

        // Register a fragment provider that always yields a head contribution, then
        // simulate the polluted memo state by pre-rendering it once (as a MISS would).
        \Weline\Theme\Region\GlobalRegion::reset();
        \Weline\Theme\Region\GlobalRegion::register(new class implements \Weline\Theme\Region\GlobalRegionProviderInterface {
            public function region(): string
            {
                return \Weline\Theme\Region\GlobalRegionSourceRewriter::REGION_HEAD;
            }

            public function render(): string
            {
                return '<script data-weline-pixel-bootstrap="1"></script>';
            }
        });
        try {
            \Weline\Theme\Region\GlobalRegion::render(\Weline\Theme\Region\GlobalRegionSourceRewriter::REGION_HEAD);
        } catch (\Throwable) {
            self::markTestSkipped('GlobalRegion render requires runtime context');
        }

        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $rawHtml = '<html><head><title>t</title></head><body>cached</body></html>';
        $encodingMethod = new \ReflectionMethod($coordinator, 'resolveEncodedHitBody');
        $encodingMethod->setAccessible(true);
        [$body] = $encodingMethod->invoke(
            $coordinator,
            [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_FPC_KEY => $rawHtml,
            ],
            '',
            null
        );

        self::assertStringContainsString(
            'data-weline-pixel-bootstrap',
            $body,
            'hit assembly must reset the polluted GlobalRegion memo before injecting'
        );

        \Weline\Theme\Region\GlobalRegion::reset();
    }

    public function testPreRouterSessionCheckUsesFullUriAuthorityAndFailsClosedForInvalidSid(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $method = new \ReflectionMethod($coordinator, 'cookieHeaderHasLoggedInFrontendSession');
        $method->setAccessible(true);
        $sid = str_repeat('c', 32);
        $this->setKnownLoggedInSession($sid);

        self::assertTrue($method->invoke(
            $coordinator,
            'WELINE_CUSTOMER_SESSID_9502=' . $sid,
            'https://127.0.0.1:9502/',
        ));
        // Unscoped customer name remains a Session reader candidate (cookie-name split).
        self::assertTrue($method->invoke(
            $coordinator,
            'WELINE_CUSTOMER_SESSID=' . $sid,
            'https://127.0.0.1:9502/',
        ));
        self::assertTrue($method->invoke(
            $coordinator,
            'WELINE_CUSTOMER_SESSID_9502=invalid',
            'https://127.0.0.1:9502/',
        ));
    }

    public function testScopedWebsiteSessionCookieAliasDetectsLoggedInSession(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $method = new \ReflectionMethod($coordinator, 'cookieHeaderHasLoggedInFrontendSession');
        $method->setAccessible(true);
        $sid = str_repeat('d', 32);
        $this->setKnownLoggedInSession($sid);

        // Document login often lands on WELINE_CUSTOMER_SESSID_{port}; CookieScope later uses _{port}_w0.
        // Detection still sees aliases. Login must not block public FPC build/publish.
        self::assertTrue($method->invoke(
            $coordinator,
            'WELINE_CUSTOMER_SESSID_9555_w0=' . $sid,
            'https://p05113ef3.test.weline.com:9555/',
        ));
        self::assertTrue($method->invoke(
            $coordinator,
            'WELINE_CUSTOMER_SESSID_9555=' . $sid . '; WELINE_CUSTOMER_SESSID_9555_w0=' . str_repeat('e', 32),
            'https://p05113ef3.test.weline.com:9555/',
        ));
        self::assertFalse($method->invoke(
            $coordinator,
            'weline_cart_item_count_w0=2',
            'https://p05113ef3.test.weline.com:9555/',
        ));
    }

    public function testCanPublishResponseRejectsCookiesPrivateDirectivesAndUnsafeVary(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        // Build the cookie-bearing response before the first publish probe:
        // a publishable anonymous shell arms SharedFpcSetCookieSuppress, after
        // which setCookie is a deliberate no-op (a535cfe4af).
        $managedCookie = Response::html('<html>cookie</html>')->setHeader('Cache-Control', 'public');
        $managedCookie->setCookie('customer', 'secret');
        self::assertNull($managedCookie->getHeader('Set-Cookie'));
        self::assertNotSame([], $managedCookie->getCookies());

        $public = Response::html('<html>public</html>')->setHeader('Cache-Control', 'public, max-age=60');
        self::assertTrue($coordinator->canPublishResponse($public, 'GET'));

        // Shareable anonymous shells never publish Set-Cookie: the gate drops
        // queued cookies instead of rejecting the whole page.
        self::assertTrue($coordinator->canPublishResponse($managedCookie, 'GET'));
        self::assertSame([], $managedCookie->getCookies());

        $missingContentType = new Response(true);
        $missingContentType->setHttpResponseCode(200);
        $missingContentType->setBody('<html>missing type</html>');
        self::assertFalse($coordinator->canPublishResponse($missingContentType, 'GET'));
        self::assertFalse($coordinator->canPublishResponse(Response::text('plain text'), 'GET'));

        foreach (
            [
                ['Cache-Control', 'private'],
                ['Cache-Control', 'no-store'],
                ['Cache-Control', 'no-cache'],
                ['Cache-Control', 'max-age=0'],
                ['Pragma', 'no-cache'],
                ['Set-Cookie', 'customer=secret'],
                ['Vary', '*'],
                ['Vary', 'Authorization'],
            ] as [$header, $value]
        ) {
            $response = Response::html('<html>unsafe</html>')->setHeader('Cache-Control', 'public');
            $response->setHeader($header, $value);
            self::assertFalse(
                $coordinator->canPublishResponse($response, 'GET'),
                $header . ': ' . $value,
            );
        }

    }

    public function testDocumentRequestWithAuthorizationStillBuildsPublicFpc(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $this->setCurrentFpcUri(
            'https://example.test/bg_BG/product/example',
            '/bg_BG/product/example',
        );
        Context::current()->set('input.server.HTTP_AUTHORIZATION', 'Bearer private-token');
        WelineEnv::setServer('HTTP_AUTHORIZATION', 'Bearer private-token', 'unit-test');

        self::assertTrue($coordinator->canServeCachedResponse('GET'));
        self::assertTrue($coordinator->canBuildCachedResponse('GET'));

        $this->setCurrentFpcUri(
            'https://example.test/api/framework/query-bin',
            '/api/framework/query-bin',
        );
        self::assertFalse($coordinator->canServeCachedResponse('GET'));
        self::assertFalse($coordinator->canBuildCachedResponse('GET'));
    }

    public function testNamespaceFailurePausesServeBuildAndPublishWithoutShortKeyFallback(): void
    {
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            RequestContext::scopeIdentity(),
            'zh_Hans_CN',
            'CNY',
            null,
            str_repeat('d', 64),
            false,
            'storefront_namespace_pending',
        ));
        $resolver = new StorefrontCacheKeyContextResolver(
            new FailingNamespaceGenerationAuthority(),
            new NamespacePath(),
        );
        $coordinator = new FullPageCacheCoordinator(
            null,
            new InMemoryCachePool(),
            null,
            null,
            null,
            null,
            $resolver,
        );

        self::assertFalse($coordinator->canServeCachedResponse('GET'));
        self::assertFalse($coordinator->canBuildCachedResponse('GET'));
        self::assertFalse($coordinator->canPublishResponse(
            Response::html('<html>must not publish</html>')->setHeader('Cache-Control', 'public'),
            'GET',
        ));
        $failed = StorefrontCacheKeyContext::current();
        self::assertInstanceOf(StorefrontCacheKeyContext::class, $failed);
        self::assertFalse($failed->cacheable);
        self::assertSame('storefront_namespace_unavailable', $failed->failureCode);
        $fencedKey = KeyBuilder::applyDimensionFlags('fenced', true, false, false, false);
        self::assertStringContainsString('scope_state=request-fence', $fencedKey);
        self::assertStringNotContainsString('cache_version=', $fencedKey);
        self::assertStringNotContainsString($failed->cacheKeyFingerprint, $fencedKey);
    }

    public function testAllFpcKeySurfacesChangeTogetherAcrossFrozenScopes(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $scopeA = $this->fpcSurfaceIdentities($coordinator);

        $this->replaceFrozenScope(
            ScopeIdentity::channel(7, 'shop_a', 'outlet', 'app', ScopeIdentity::MODE_TEST),
            str_repeat('e', 64),
        );
        $scopeB = $this->fpcSurfaceIdentities($coordinator);

        foreach (array_keys($scopeA) as $surface) {
            self::assertNotSame($scopeA[$surface], $scopeB[$surface], $surface);
        }
    }

    public function testLocalizedHomepageReceiptsPreserveEveryRouteFormAndUnifiedVariant(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        // A path currency is a route identity, not a Website selector option.
        // Keep only CNY in the presentation allowlist and prove /USD/... still
        // receives its own USD variant through the central path parser.
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))
            ->setValue(null, [(new \ReflectionMethod(State::class, 'currentWebsiteScopeKey'))->invoke(null) => ['CNY' => true]]);
        $cases = [
            '/USD/' => ['language' => 'zh_Hans_CN', 'currency' => 'USD', 'website_url' => ''],
            '/en_US/' => ['language' => 'en_US', 'currency' => 'CNY', 'website_url' => ''],
            '/USD/en_US/' => ['language' => 'en_US', 'currency' => 'USD', 'website_url' => ''],
            '/en_US/USD/' => ['language' => 'en_US', 'currency' => 'USD', 'website_url' => ''],
            '/site/USD/en_US/' => [
                'language' => 'en_US',
                'currency' => 'USD',
                'website_url' => 'https://example.test/site',
            ],
            '/site/en_US/USD/' => [
                'language' => 'en_US',
                'currency' => 'USD',
                'website_url' => 'https://example.test/site',
            ],
        ];
        $receipts = [];
        $variantTokens = [];

        foreach ($cases as $path => $expected) {
            $fullUri = 'https://example.test' . $path;
            WelineEnv::set('website_url', $expected['website_url'], 'unit-test');
            $this->setFrozenLocaleCurrency($expected['language'], $expected['currency']);
            self::assertSame($expected['language'], StorefrontCacheKeyContext::current()?->lang, $path);
            self::assertSame($expected['currency'], StorefrontCacheKeyContext::current()?->currency, $path);
            $this->setCurrentFpcUri($fullUri, $path);
            $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
            $currentVariant = $variantMethod->invoke($coordinator);
            self::assertSame($expected['language'], $currentVariant['lang'] ?? null, $path);
            self::assertSame($expected['currency'], $currentVariant['currency'] ?? null, $path);
            $variantTokens[$path] = (string)(new \ReflectionMethod(
                $coordinator,
                'variantDebugToken',
            ))->invoke($coordinator, $currentVariant);
            self::assertSame($fullUri, (string)\w_env('full_request_uri', ''), $path);
            $coordinator->publishResponse(
                Response::html('<html><body>localized ' . $path . '</body></html>')
                    ->setHeader('Cache-Control', 'public, max-age=60'),
                $path,
                ['id' => 'home'],
                ['module' => 'Test_Module'],
                [],
                'GET',
            );

            $receipt = $coordinator->resolveLocalizedHomepageProcessReceipt($fullUri);
            self::assertIsArray($receipt, $path);
            self::assertSame($fullUri, $receipt['full_uri'], $path);
            self::assertSame(hash('sha256', $receipt['cache_key']), $receipt['identity_digest'], $path);

            $payloads = (new \ReflectionProperty(
                FullPageCacheCoordinator::class,
                'processFpcPayloadCache',
            ))->getValue();
            self::assertIsArray($payloads);
            $payload = $payloads[$receipt['cache_key']] ?? null;
            self::assertIsArray($payload, $path);
            self::assertSame($expected['language'], $payload['fpc_variant']['lang'] ?? null, $path);
            self::assertSame($expected['currency'], $payload['fpc_variant']['currency'] ?? null, $path);
            $receipts[$path] = $receipt;
        }

        self::assertNotSame(
            $receipts['/USD/en_US/']['cache_key'],
            $receipts['/en_US/USD/']['cache_key'],
            'Equivalent locale dimensions must not merge distinct visitor-facing URI orders.',
        );
        self::assertNotSame(
            $variantTokens['/en_US/'],
            $variantTokens['/USD/en_US/'],
            'A URL currency dimension must survive final cache-key serialization.',
        );
        self::assertSame(
            $variantTokens['/USD/en_US/'],
            $variantTokens['/en_US/USD/'],
            'Equivalent language/currency dimensions must share one semantic variant token.',
        );
        self::assertSame(
            $variantTokens['/site/USD/en_US/'],
            $variantTokens['/site/en_US/USD/'],
            'Website-prefixed routes must preserve the same semantic language/currency dimensions.',
        );

        $catalogFullUri = 'https://example.test/site/USD/en_US/catalog';
        WelineEnv::set('website_url', 'https://example.test/site', 'unit-test');
        $this->setFrozenLocaleCurrency('en_US', 'USD');
        $this->setCurrentFpcUri($catalogFullUri, '/catalog');
        $catalogVariant = $variantMethod->invoke($coordinator);
        self::assertSame('en_US', $catalogVariant['lang'] ?? null);
        self::assertSame('USD', $catalogVariant['currency'] ?? null);
        self::assertFalse(
            $coordinator->isLocalizedHomepageFullUri($catalogFullUri),
            'A localized business route keeps its variant but must not enter the homepage-only receipt path.',
        );
    }

    public function testLocalizedContextUpgradeRetiresFreshAndSchemaNeutralLegacyPayloads(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $fullUri = 'https://example.test/USD/en_US/';
        $this->setFrozenLocaleCurrency('en_US', 'USD');
        $this->setCurrentFpcUri($fullUri, '/USD/en_US/');

        $variant = (new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant'))->invoke($coordinator);
        self::assertIsArray($variant);
        $suffixWithoutSchema = (string)(new \ReflectionMethod(
            $coordinator,
            'variantSuffixWithoutSchema',
        ))->invoke($coordinator, $variant);
        $decorate = new \ReflectionMethod($coordinator, 'decorateFpcLogicalKey');

        $legacyFresh = KeyBuilder::build('router', (string)$decorate->invoke(
            $coordinator,
            'unified-fpc:' . $fullUri . ':' . $suffixWithoutSchema
                . '|schema=20260722-scope-variant-v2:GET',
            $fullUri,
        ));
        $legacyV4Fresh = KeyBuilder::build('router', (string)$decorate->invoke(
            $coordinator,
            'unified-fpc:' . $fullUri . ':' . $suffixWithoutSchema
                . '|schema=20260818-localization-context-v4:GET',
            $fullUri,
        ));
        $currentFresh = (string)(new \ReflectionMethod(
            $coordinator,
            'buildUnifiedFpcCacheKey',
        ))->invoke($coordinator, $fullUri, 'GET', $variant);

        $legacySchemaNeutral = KeyBuilder::build('router', (string)$decorate->invoke(
            $coordinator,
            'unified-fpc-schema-neutral-stale:' . $fullUri . ':' . $suffixWithoutSchema . ':GET',
            $fullUri,
        ));
        $legacyV4SchemaNeutral = KeyBuilder::build('router', (string)$decorate->invoke(
            $coordinator,
            'unified-fpc-schema-neutral-stale:20260818-localization-context-v4:'
                . $fullUri . ':' . $suffixWithoutSchema . ':GET',
            $fullUri,
        ));
        $currentSchemaNeutral = (string)(new \ReflectionMethod(
            $coordinator,
            'buildSchemaNeutralStaleCacheKey',
        ))->invoke($coordinator, $fullUri, 'GET', $variant);

        self::assertNotSame($legacyFresh, $currentFresh);
        self::assertNotSame($legacyV4Fresh, $currentFresh);
        self::assertNotSame($legacySchemaNeutral, $currentSchemaNeutral);
        self::assertNotSame($legacyV4SchemaNeutral, $currentSchemaNeutral);
    }

    public function testLocalizedHomepageReceiptIgnoresPreferenceCookiesAndRejectsEvictedPayload(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $fullUri = 'https://example.test:8443/USD/en_US/';
        $this->setCurrentFpcUri($fullUri, '/USD/en_US/');
        $coordinator->publishResponse(
            Response::html('<html><body>isolated localized homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/USD/en_US/',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );

        $receipt = $coordinator->resolveLocalizedHomepageProcessReceipt($fullUri);
        self::assertIsArray($receipt);
        self::assertNull($coordinator->resolveLocalizedHomepageProcessReceipt(
            'https://example.test/USD/en_US/',
        ));
        // Preference / session cookies must not block guest localized homepage receipt.
        self::assertIsArray($coordinator->resolveLocalizedHomepageProcessReceipt(
            $fullUri,
            'WELINE_USER_CURRENCY=USD; WELINE_SESSID=' . str_repeat('b', 32),
        ));
        self::assertNull($coordinator->resolveLocalizedHomepageProcessReceipt(
            'https://example.test:8443/USD/en_US/catalog',
        ));

        $deletePayload = new \ReflectionMethod($coordinator, 'deleteProcessCachedPayload');
        $deletePayload->invoke($coordinator, $receipt['cache_key']);
        self::assertNull($coordinator->resolveLocalizedHomepageProcessReceipt($fullUri));
    }

    public function testAnonymousRootHomepageNaturalHitRegistersExactProcessReceipt(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $fullUri = 'https://example.test/';
        $this->setCurrentFpcUri($fullUri, '/');
        $coordinator->publishResponse(
            Response::html('<html><body>anonymous root homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );

        $receipt = $coordinator->resolveRootHomepageProcessReceipt($fullUri);
        self::assertIsArray($receipt);
        self::assertSame($fullUri, $receipt['full_uri']);
        self::assertSame(hash('sha256', $receipt['cache_key']), $receipt['identity_digest']);
        self::assertNull(
            $coordinator->resolveLocalizedHomepageProcessReceipt($fullUri),
            'The localized compatibility API must remain localized-only.',
        );

        FullPageCacheCoordinator::clearProcessCache();
        Context::current()->set('input.server.HTTP_COOKIE', 'WELINE_USER_LANG=en_US');
        WelineEnv::setServer('HTTP_COOKIE', 'WELINE_USER_LANG=en_US', 'unit-test');
        $coordinator->publishResponse(
            Response::html('<html><body>cookie root homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );
        self::assertNull($coordinator->resolveRootHomepageProcessReceipt($fullUri));

        FullPageCacheCoordinator::clearProcessCache();
        Context::current()->set('input.server.HTTP_COOKIE', '');
        WelineEnv::setServer('HTTP_COOKIE', '', 'unit-test');
        $queryFullUri = 'https://example.test/?ref=campaign';
        $this->setCurrentFpcUri($queryFullUri, '/?ref=campaign');
        $coordinator->publishResponse(
            Response::html('<html><body>query root homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/?ref=campaign',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );
        // Non-allowlisted query is canonicalized away for cache identity, so the
        // receipt resolves for the same root identity rather than a distinct
        // "query homepage" (canonicalizeFullUriForCacheKey since 8e91822cbb).
        $queryReceipt = $coordinator->resolveRootHomepageProcessReceipt($queryFullUri);
        self::assertIsArray($queryReceipt);
        self::assertSame('https://example.test/', $queryReceipt['full_uri']);
    }

    /**
     * fpc:clear --url 的跨进程语义：CLI 只能落 purge 水位，Worker 进程 L1 回执与
     * 陈旧副本必须在读侧按水位退场（否则清理后仍被 L1 复活）。
     */
    public function testPurgeWatermarkRetiresProcessReceiptsAndStaleCopies(): void
    {
        $watermarkFile = sys_get_temp_dir() . '/wm-receipt-' . bin2hex(random_bytes(4)) . '.json';
        FpcPurgeWatermark::resetForTest($watermarkFile);
        try {
            $coordinator = $this->coordinator(new InMemoryCachePool());
            $fullUri = 'https://example.test/';
            $this->setCurrentFpcUri($fullUri, '/');
            $coordinator->publishResponse(
                Response::html('<html><body>purgeable homepage</body></html>')
                    ->setHeader('Cache-Control', 'public, max-age=60'),
                '/',
                ['id' => 'home'],
                ['module' => 'Test_Module'],
                [],
                'GET',
            );
            self::assertIsArray($coordinator->resolveRootHomepageProcessReceipt($fullUri));
            self::assertInstanceOf(Response::class, $coordinator->getStaleCachedResponseForRebuild('GET'));

            // 模拟另一进程 fpc:clear --url：水位晚于本进程回执/载荷发布时刻。
            FpcPurgeWatermark::recordPurge($fullUri, time() + 5);

            self::assertNull(
                $coordinator->resolveRootHomepageProcessReceipt($fullUri),
                'purge 水位之后的进程 L1 回执不得再喂 READY/soft-serve',
            );
            self::assertNull(
                $coordinator->getStaleCachedResponseForRebuild('GET'),
                '进程 L1 陈旧副本不得越过 purge 水位',
            );
        } finally {
            FpcPurgeWatermark::resetForTest(null);
            @unlink($watermarkFile);
        }
    }

    public function testPreviousGenerationHomepageReceiptSoftServesStaleDuringRebuild(): void    {
        $authority = new MutableNamespaceGenerationAuthority(str_repeat('b', 64));
        $pool = new InMemoryCachePool();
        $coordinator = new FullPageCacheCoordinator(
            cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()),
        );
        $fullUri = 'https://example.test/';
        $this->setCurrentFpcUri($fullUri, '/');
        $coordinator->publishResponse(
            Response::html('<html><body>previous generation homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );

        $receipt = $coordinator->resolveRootHomepageProcessReceipt($fullUri);
        self::assertIsArray($receipt);
        $previousCacheKey = (string)$receipt['cache_key'];
        $previousFingerprint = (string)$receipt['namespace_fingerprint'];
        self::assertSame(str_repeat('b', 64), $previousFingerprint);

        $authority->fingerprint = str_repeat('c', 64);
        $identity = RequestContext::scopeIdentity();
        self::assertInstanceOf(ScopeIdentity::class, $identity);
        // 请求内代次快照是设计（StorefrontCacheKeyContextResolver 按 request id
        // memo 指纹），新一代次只能由后续请求读取：换一份请求上下文再断言。
        $this->replaceFrozenScope($identity, str_repeat('c', 64));
        $this->setCurrentFpcUri($fullUri, '/');

        $freshKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        self::assertNotSame($previousCacheKey, $freshKey);
        self::assertNull($coordinator->getCachedResponse('GET'));
        self::assertNull(
            (new \ReflectionMethod($coordinator, 'internalHomepageReceiptCacheKey'))
                ->invoke($coordinator, $receipt),
            'READY/HIT path must still reject a previous-generation fingerprint.',
        );

        $response = $coordinator->getStaleCachedResponseForRebuild('GET');
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('STALE', $response->getHeader('X-Weline-FPC'));
        self::assertSame('previous-generation-receipt', $response->getHeader('X-Weline-FPC-Source'));
        self::assertStringContainsString(
            '<html><body>previous generation homepage</body></html>',
            $response->getBody(),
        );

        $softReceipt = $coordinator->resolveRootHomepageStaleReceipt($fullUri);
        self::assertNull(
            $softReceipt,
            'Worker-facing stale receipt stays generation-strict after a bump.',
        );
        self::assertSame(
            $previousCacheKey,
            (new \ReflectionMethod($coordinator, 'internalHomepageReceiptSoftServeCacheKey'))
                ->invoke($coordinator, $receipt),
            'Framework rebuild-wait soft-serve may still resolve the previous generation key.',
        );

        $receipt['page_generation'] = 'demo/v1~bbbbbbbbbbbb';
        self::assertNull(
            (new \ReflectionMethod($coordinator, 'internalHomepageReceiptSoftServeCacheKey'))
                ->invoke($coordinator, $receipt),
            'A changed theme page generation must not soft-serve the previous homepage when the new generation has no FPC.',
        );
    }

    public function testHomepageReceiptRetainsItsTranslationSnapshotAcrossOtherRequestLanguages(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $identity = RequestContext::scopeIdentity();
        RequestContext::setWelineUserLang('de_DE');
        RequestContext::setWelineUserCurrency('USD');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            $identity, 'de_DE', 'USD', str_repeat('b', 64), str_repeat('b', 64), true, '',
            'fr_FR', ['de_DE', 'en_US', 'fr_FR'],
        ));
        $fullUri = 'https://example.test/de_DE/';
        $this->setCurrentFpcUri($fullUri, '/de_DE/');
        $coordinator->publishResponse(
            Response::html('<html><body>frozen translated homepage</body></html>')
                ->setHeader('Cache-Control', 'public, max-age=60'),
            '/de_DE/', ['id' => 'home'], ['module' => 'Test_Module'], [], 'GET',
        );
        $receipt = $coordinator->resolveLocalizedHomepageProcessReceipt($fullUri);
        self::assertIsArray($receipt);
        self::assertSame('de_DE', $receipt['lang']);
        self::assertSame('fr_FR', $receipt['default_locale']);
        self::assertSame(['de_DE', 'en_US', 'fr_FR'], $receipt['translation_locales']);

        $runtime = (new \ReflectionClass(\Weline\Server\Runtime\WlsRuntime::class))->newInstanceWithoutConstructor();
        self::assertSame($receipt, (new \ReflectionMethod(
            $runtime, 'normalizeHomepageWarmupReceipt',
        ))->invoke($runtime, $receipt), 'READY/IPC normalization preserves the publication snapshot.');

        RequestContext::setWelineUserLang('ja_JP');
        self::assertSame($receipt['cache_key'], (new \ReflectionMethod(
            $coordinator, 'internalHomepageReceiptCacheKey',
        ))->invoke($coordinator, $receipt), 'Revalidation uses the receipt, not ambient language.');

        $legacy = $receipt;
        unset($legacy['translation_locales']);
        self::assertNull((new \ReflectionMethod(
            $coordinator, 'internalHomepageReceiptCacheKey',
        ))->invoke($coordinator, $legacy));
    }

    public function testPublishStoresBrotliOnlyAndGzipMaterializesOnDemand(): void
    {
        if (!\Weline\Framework\Http\ContentEncodingNegotiator::brotliAvailable()) {
            self::markTestSkipped('brotli extension is not loaded');
        }

        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_materialize_threshold', 3);
        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_window_seconds', 60);
        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_evict_idle_seconds', 30);

        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        // Complete document: publish/admission gates reject bare fragments.
        $plain = '<!doctype html><html><head><title>br authority</title></head><body>'
            . \str_repeat('<section class="storefront-critical">layout</section>', 40)
            . '</body></html>';
        self::assertGreaterThanOrEqual(1024, \strlen($plain));

        $response = Response::html($plain, 200)->setHeader('Cache-Control', 'public, max-age=60');
        $coordinator->publishResponse(
            $response,
            '/',
            ['id' => 'home'],
            ['module' => 'Test_Module'],
            [],
            'GET',
        );
        // Production publication decorates HTML (global regions + CSP meta):
        // the stored body is the response's final body, not the input string.
        $publishedBody = $response->getBody();

        $cacheKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $payload = $pool->get($cacheKey);
        self::assertIsArray($payload);
        // br is authoritative: plaintext is stripped from Shared/L1 payloads.
        self::assertNull($payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null);
        self::assertNotEmpty($payload['fpc_br_b64'] ?? '');
        self::assertSame('', (string)($payload['fpc_gzip_b64'] ?? ''));

        $resolve = new \ReflectionMethod($coordinator, 'resolveEncodedHitBody');
        $resolve->setAccessible(true);
        $processGet = new \ReflectionMethod($coordinator, 'getProcessCachedPayload');
        $processGet->setAccessible(true);

        for ($i = 0; $i < 2; $i++) {
            $cached = $processGet->invoke($coordinator, $cacheKey);
            self::assertIsArray($cached);
            [$body, $encoding] = $resolve->invoke($coordinator, $cached, 'gzip', $cacheKey);
            self::assertSame('gzip', $encoding);
            self::assertStringContainsString('<section class="storefront-critical">layout</section>', \gzdecode($body));
            $after = $processGet->invoke($coordinator, $cacheKey);
            self::assertIsArray($after);
            self::assertSame('', (string)($after['fpc_gzip_b64'] ?? ''), 'below threshold keeps gzip ephemeral');
        }

        $cached = $processGet->invoke($coordinator, $cacheKey);
        self::assertIsArray($cached);
        [$body, $encoding] = $resolve->invoke($coordinator, $cached, 'gzip', $cacheKey);
        self::assertSame('gzip', $encoding);
        self::assertStringContainsString('<section class="storefront-critical">layout</section>', \gzdecode($body));

        $materialized = $processGet->invoke($coordinator, $cacheKey);
        self::assertIsArray($materialized);
        self::assertNotEmpty($materialized['fpc_gzip_b64'] ?? '', 'threshold materializes gzip');

        $demand = new \ReflectionProperty(FullPageCacheCoordinator::class, 'gzipDemandByCacheKey');
        $demand->setAccessible(true);
        /** @var array<string, array{count:int,window_start:float,last_at:float}> $map */
        $map = $demand->getValue();
        $map[$cacheKey]['last_at'] = \microtime(true) - 120.0;
        $demand->setValue(null, $map);

        $prepare = new \ReflectionMethod($coordinator, 'prepareCachedPayloadForHit');
        $prepare->setAccessible(true);
        $prepared = $prepare->invoke(
            $coordinator,
            $cacheKey,
            $materialized,
            $publishedBody,
            false,
            false,
        );
        self::assertIsArray($prepared);
        self::assertSame('', (string)($prepared['fpc_gzip_b64'] ?? ''), 'idle peak drops materialized gzip');
        self::assertNull($prepared[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null, 'prepare must not write plaintext back');

        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_materialize_threshold', 8);
        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_window_seconds', 60);
        \Weline\Framework\App\Env::set('wls.performance.fpc_gzip_demand_evict_idle_seconds', 120);
    }

    public function testResolvePlaintextBodyFromBrotliOnlyPayload(): void
    {
        if (!\Weline\Framework\Http\ContentEncodingNegotiator::brotliAvailable()) {
            self::markTestSkipped('brotli extension is not loaded');
        }

        $coordinator = $this->coordinator(new InMemoryCachePool());
        $plain = \str_repeat('<p>br-authority</p>', 80);
        self::assertGreaterThanOrEqual(1024, \strlen($plain));
        $br = \brotli_compress($plain, \Weline\Framework\Http\ContentEncodingNegotiator::BROTLI_QUALITY);
        self::assertIsString($br);

        $resolve = new \ReflectionMethod($coordinator, 'resolvePlaintextBody');
        $resolve->setAccessible(true);
        self::assertSame($plain, $resolve->invoke($coordinator, [
            'fpc_br_b64' => \base64_encode($br),
        ]));

        $set = new \ReflectionMethod($coordinator, 'setProcessCachedPayload');
        $set->setAccessible(true);
        $get = new \ReflectionMethod($coordinator, 'getProcessCachedPayload');
        $get->setAccessible(true);
        $cacheKey = 'br-only-l1-key';
        $set->invoke($coordinator, $cacheKey, [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            'fpc_br_b64' => \base64_encode($br),
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => ['Content-Type: text/html; charset=utf-8'],
            'fpc_variant' => ['lang' => 'zh_Hans_CN', 'currency' => 'CNY'],
            'fpc_html_urls_validated' => true,
            'fpc_expires_at' => \microtime(true) + 60.0,
        ]);
        $stored = $get->invoke($coordinator, $cacheKey);
        self::assertIsArray($stored);
        self::assertNull($stored[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null);
        self::assertSame($plain, $resolve->invoke($coordinator, $stored));
    }

    public function testExternalizeWritesBrotliFileAndHydrateRestoresAuthority(): void
    {
        if (!\Weline\Framework\Http\ContentEncodingNegotiator::brotliAvailable()) {
            self::markTestSkipped('brotli extension is not loaded');
        }

        \Weline\Framework\App\Env::set('wls.performance.fpc_shared_file_body_min_bytes', 1024);
        $coordinator = $this->coordinator(new InMemoryCachePool());
        // Complete document: html-disk publish refuses fragments.
        $plain = '<html><body>' . \str_repeat('<section>external-br</section>', 80) . '</body></html>';
        self::assertGreaterThanOrEqual(1024, \strlen($plain));
        $br = \brotli_compress($plain, \Weline\Framework\Http\ContentEncodingNegotiator::BROTLI_QUALITY);
        self::assertIsString($br);

        $externalize = new \ReflectionMethod($coordinator, 'externalizeSharedPayload');
        $externalize->setAccessible(true);
        $hydrate = new \ReflectionMethod($coordinator, 'hydrateSharedPayload');
        $hydrate->setAccessible(true);

        $pageUrl = 'https://externalize-br-' . \uniqid('', true) . '.test/';
        $shared = $externalize->invoke($coordinator, 'externalize-br-key', [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => $plain,
            'fpc_br_b64' => \base64_encode($br),
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
        ], $pageUrl);
        self::assertIsArray($shared['fpc_body_file'] ?? null);
        self::assertSame('br', $shared['fpc_body_file']['encoding'] ?? null);
        $bodyPath = (string)($shared['fpc_body_file']['path'] ?? '');
        self::assertStringEndsWith('index.html.br', $bodyPath);
        self::assertStringContainsString(
            'generated' . \DIRECTORY_SEPARATOR . 'html' . \DIRECTORY_SEPARATOR . 'live',
            $bodyPath,
        );
        self::assertStringNotContainsString(
            \DIRECTORY_SEPARATOR . 'generations' . \DIRECTORY_SEPARATOR,
            $bodyPath,
        );
        self::assertStringNotContainsString('router-fpc-payloads', $bodyPath);
        self::assertNull($shared[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null);
        self::assertNull($shared['fpc_br_b64'] ?? null);
        self::assertFileExists($bodyPath);
        $plainSibling = \preg_replace('/\.br$/i', '', $bodyPath);
        self::assertIsString($plainSibling);
        self::assertFileDoesNotExist($plainSibling);

        $hydrated = $hydrate->invoke($coordinator, $shared);
        self::assertIsArray($hydrated);
        self::assertNull($hydrated[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null);
        self::assertNotEmpty($hydrated['fpc_br_b64'] ?? '');
        $resolve = new \ReflectionMethod($coordinator, 'resolvePlaintextBody');
        $resolve->setAccessible(true);
        self::assertSame($plain, $resolve->invoke($coordinator, $hydrated));

        \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::purgeUrls([$pageUrl]);
        \Weline\Framework\App\Env::set('wls.performance.fpc_shared_file_body_min_bytes', 262144);
    }

    public function testPolicyEdgeHeadersBoundFreshnessAndNeverCacheStale(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $apply = new \ReflectionMethod($coordinator, 'applyFpcHitEdgeCacheHeaders');
        $response = Response::fromContent('body');
        $payload = ['fpc_expires_at' => microtime(true) + 12, 'policy_ttl' => 30];
        $apply->invoke($coordinator, $response, false, $payload);
        self::assertMatchesRegularExpression('/^public, max-age=(?:10|11|12)$/', $response->getHeader('CDN-Cache-Control'));
        $apply->invoke($coordinator, $response, true, $payload);
        self::assertSame('no-store', $response->getHeader('CDN-Cache-Control'));
        self::assertSame('no-store', $response->getHeader('Cloudflare-CDN-Cache-Control'));
    }

    public function testFormattedWireFreshnessIsRecomputedBeforeSend(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $http = "HTTP/1.1 200 OK\r\nCDN-Cache-Control: public, max-age=60\r\nCloudflare-CDN-Cache-Control: public, max-age=60\r\nX-Weline-Fpc-Fresh-Until: " . (microtime(true) + 5) . "\r\nConnection: keep-alive\r\n\r\nbody";
        $wire = (new \ReflectionMethod($coordinator, 'withFormattedResponseConnection'))->invoke($coordinator, $http, true);
        self::assertStringNotContainsString('X-Weline-Fpc-Fresh-Until', $wire);
        self::assertMatchesRegularExpression('/CDN-Cache-Control: public, max-age=[0-5]\r\n/', $wire);
    }

    public function testQueryAllowlistCacheKeyUcs(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $filter = new \ReflectionMethod(FullPageCacheCoordinator::class, 'filterQueryStringForCacheKey');
        $filter->setAccessible(true);
        $canonical = new \ReflectionMethod(FullPageCacheCoordinator::class, 'canonicalizeFullUriForCacheKey');
        $canonical->setAccessible(true);
        $allowlistMemo = (new \ReflectionClass(FullPageCacheCoordinator::class))
            ->getConstant('MEMO_QUERY_ALLOWLIST');

        try {
            // UC-allowlist-split + UC-non-allowlisted-dropped
            $this->setCurrentFpcUri('https://example.test/products?price=100-299&utm_source=x', '/products?price=100-299&utm_source=x');
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, ['sig' => '/products', 'map' => ['price' => true]]);
            self::assertSame('price=100-299', $filter->invoke($coordinator, 'utm_source=x&price=100-299&af_other=1'));
            self::assertSame(
                'https://example.test/products?price=100-299',
                $canonical->invoke($coordinator, 'https://example.test/products?utm_source=x&price=100-299'),
            );
            self::assertNotSame(
                $canonical->invoke($coordinator, 'https://example.test/products'),
                $canonical->invoke($coordinator, 'https://example.test/products?price=100-299'),
            );

            // UC-default-path-only (empty allowlist)
            $this->setCurrentFpcUri('https://example.test/about?price=1', '/about?price=1');
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, ['sig' => '/about', 'map' => []]);
            self::assertSame('', $filter->invoke($coordinator, 'price=1&utm_source=x'));
            self::assertSame(
                'https://example.test/about',
                $canonical->invoke($coordinator, 'https://example.test/about?price=1'),
            );

            // UC-order-independent + encoding-normalized allowlisted identity
            $this->setCurrentFpcUri('https://example.test/products', '/products');
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, [
                'sig' => '/products',
                'map' => ['af_hanfu_chao_dai' => true, 'price' => true],
            ]);
            $orderedA = $filter->invoke(
                $coordinator,
                'utm_source=x&af_hanfu_chao_dai=%E6%99%8B%E5%88%B6&price=100-299',
            );
            $orderedB = $filter->invoke(
                $coordinator,
                'price=100-299&af_hanfu_chao_dai=晋制&utm_campaign=y',
            );
            self::assertSame($orderedA, $orderedB);
            self::assertSame(
                'af_hanfu_chao_dai=' . rawurlencode('晋制') . '&price=100-299',
                $orderedA,
            );
            self::assertSame(
                $canonical->invoke(
                    $coordinator,
                    'https://example.test/products?price=100-299&af_hanfu_chao_dai=晋制',
                ),
                $canonical->invoke(
                    $coordinator,
                    'https://example.test/products?af_hanfu_chao_dai=晋制&price=100-299&utm_source=x',
                ),
            );

            // UC-query-variant-~q-html-disk: canonical query ⇒ variant identity
            // (Store maps to ~q/{sha1}; path-only leaf must stay distinct).
            $hasQueryVariant = new \ReflectionMethod(
                FullPageCacheCoordinator::class,
                'canonicalCacheKeyUriHasQueryVariant',
            );
            $hasQueryVariant->setAccessible(true);
            self::assertTrue($hasQueryVariant->invoke(
                $coordinator,
                'https://example.test/products?price=100-299',
            ));
            self::assertFalse($hasQueryVariant->invoke(
                $coordinator,
                'https://example.test/products',
            ));
            $variantDisk = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::htmlPath(
                'https://example.test/products?price=100-299',
            );
            $pathOnlyDisk = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::htmlPath(
                'https://example.test/products',
            );
            self::assertIsString($variantDisk);
            self::assertIsString($pathOnlyDisk);
            self::assertNotSame($pathOnlyDisk, $variantDisk);
            self::assertStringContainsString(
                '/' . \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::QUERY_VARIANT_SEGMENT . '/',
                $variantDisk,
            );

            // Worker-style mismatch: Env raw URI is homepage, call passes /products?price=
            // Allowlist must follow the URI argument (β edge-parity / no path-only disk HIT).
            $this->setCurrentFpcUri('https://example.test/', '/');
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, ['sig' => '/products', 'map' => ['price' => true]]);
            $workerCan = $canonical->invoke(
                $coordinator,
                'https://example.test/products?price=100-299&utm_source=x',
            );
            self::assertSame('https://example.test/products?price=100-299', $workerCan);
            self::assertTrue($hasQueryVariant->invoke($coordinator, $workerCan));
        } finally {
            FullPageCacheCoordinator::clearRequestMemos();
        }
    }

    public function testCacheBuildCanonicalizePreservesRouterInjectedQueryParams(): void
    {
        $coordinator = $this->coordinator(new InMemoryCachePool());
        $canonicalize = new \ReflectionMethod(
            FullPageCacheCoordinator::class,
            'canonicalizeCurrentRequestForCacheBuild',
        );
        $canonicalize->setAccessible(true);
        $allowlistMemo = (new \ReflectionClass(FullPageCacheCoordinator::class))
            ->getConstant('MEMO_QUERY_ALLOWLIST');

        try {
            // A blog detail miss for /blog/{slug}?utm_source=x: the module router
            // injected slug during process_uri_before. Canonicalize must keep it —
            // dropping it turned every query-bearing blog request into a 404.
            $this->setCurrentFpcUri(
                'https://example.test/blog/post-slug?utm_source=x',
                '/blog/post-slug?utm_source=x',
            );
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, ['sig' => '/blog/post-slug', 'map' => []]);
            WelineEnv::replaceGet(['utm_source' => 'x', 'slug' => 'post-slug']);
            $canonicalize->invoke($coordinator);
            self::assertSame(
                ['slug' => 'post-slug'],
                Context::current()?->get('input.query'),
            );
            self::assertSame(
                '/blog/post-slug',
                Context::current()?->get('input.server.REQUEST_URI'),
            );

            // A router-injected value wins over a colliding visitor key.
            $this->setCurrentFpcUri(
                'https://example.test/blog/post-slug?slug=visitor&utm_source=x',
                '/blog/post-slug?slug=visitor&utm_source=x',
            );
            FullPageCacheCoordinator::clearRequestMemos();
            RequestContext::set($allowlistMemo, ['sig' => '/blog/post-slug', 'map' => []]);
            WelineEnv::replaceGet(['slug' => 'post-slug', 'utm_source' => 'x']);
            $canonicalize->invoke($coordinator);
            self::assertSame(
                ['slug' => 'post-slug'],
                Context::current()?->get('input.query'),
            );
        } finally {
            FullPageCacheCoordinator::clearRequestMemos();
        }
    }

    private function coordinator(CachePoolInterface $pool): FullPageCacheCoordinator
    {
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

    private function buildCurrentUnifiedFpcCacheKey(FullPageCacheCoordinator $coordinator, string $method): string
    {
        $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
        $variantMethod->setAccessible(true);
        $variant = $variantMethod->invoke($coordinator);

        self::assertIsArray($variant);

        $keyMethod = new \ReflectionMethod($coordinator, 'buildUnifiedFpcCacheKey');
        $keyMethod->setAccessible(true);

        return (string)$keyMethod->invoke($coordinator, 'https://example.test/', $method, $variant);
    }

    private function setCurrentFpcUri(string $fullUri, string $requestUri): void
    {
        WelineEnv::set('full_request_uri', $fullUri, 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', $fullUri, 'unit-test');
        WelineEnv::set('request.uri', $requestUri, 'unit-test');
        Context::current()?->set('input.server.REQUEST_URI', $requestUri);
        // Real request Context carries the public authority including a
        // non-default port; keep the fixture authority equal to $fullUri.
        $parts = \parse_url($fullUri);
        $port = \is_array($parts) ? (int)($parts['port'] ?? 0) : 0;
        if ($port > 0) {
            Context::current()?->set(
                'input.server.HTTP_HOST',
                (string)($parts['host'] ?? 'example.test') . ':' . $port,
            );
        }
    }

    private function setFrozenLocaleCurrency(string $language, string $currency): void
    {
        $identity = RequestContext::scopeIdentity();
        self::assertInstanceOf(ScopeIdentity::class, $identity);
        RequestContext::setWelineUserLang($language);
        RequestContext::setWelineUserCurrency($currency);
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            $identity,
            $language,
            $currency,
            str_repeat('b', 64),
            str_repeat('b', 64),
            true,
        ));
    }

    private function setKnownLoggedInSession(string $sessionId): void
    {
        $cache = new \ReflectionProperty(FullPageCacheCoordinator::class, 'frontendLoginSessionCache');
        $expires = new \ReflectionProperty(FullPageCacheCoordinator::class, 'frontendLoginSessionCacheExpiresAt');
        $cache->setValue(null, [$sessionId => true]);
        $expires->setValue(null, [$sessionId => microtime(true) + 60.0]);
    }

    /** @return array<string,string> */
    private function fpcSurfaceIdentities(FullPageCacheCoordinator $coordinator): array
    {
        $fullUri = 'https://example.test/';
        $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
        $variant = $variantMethod->invoke($coordinator);
        self::assertIsArray($variant);

        $unifiedMethod = new \ReflectionMethod($coordinator, 'buildUnifiedFpcCacheKey');
        $unified = (string)$unifiedMethod->invoke($coordinator, $fullUri, 'GET', $variant);
        $lockMethod = new \ReflectionMethod($coordinator, 'buildBuildLockKeyForFullUri');
        $lock = (string)$lockMethod->invoke($coordinator, $fullUri, 'GET', $variant);
        $staleMethod = new \ReflectionMethod($coordinator, 'buildStaleCacheKey');
        $stale = (string)$staleMethod->invoke($coordinator, $unified);
        $neutralMethod = new \ReflectionMethod($coordinator, 'buildSchemaNeutralStaleCacheKey');
        $neutral = (string)$neutralMethod->invoke($coordinator, $fullUri, 'GET', $variant);
        $formattedMethod = new \ReflectionMethod($coordinator, 'buildFormattedFastHttpCacheKey');
        $formatted = (string)$formattedMethod->invoke($coordinator, $unified);
        $receiptMethod = new \ReflectionMethod($coordinator, 'buildInternalHomepageWarmupReceipt');
        $receipt = $receiptMethod->invoke($coordinator, $fullUri, $variant, $unified);
        self::assertIsArray($receipt);

        return [
            'variant' => json_encode($variant, JSON_UNESCAPED_SLASHES) ?: '',
            'fresh' => $unified,
            'stale' => $stale,
            'schema_neutral_stale' => $neutral,
            'lock' => $lock,
            'formatted' => $formatted,
            'receipt' => (string)$receipt['identity_digest'],
        ];
    }

    private function replaceFrozenScope(ScopeIdentity $identity, string $fingerprint): void
    {
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-scope-' . bin2hex(random_bytes(4)));
        Context::current()->set('input.server.HTTP_HOST', 'example.test');
        Context::current()->set('input.server.SERVER_PORT', 443);
        Context::current()->set('input.host', 'example.test');
        RequestContext::installScopeIdentity($identity);
        RequestContext::setWelineUserLang('zh_Hans_CN');
        RequestContext::setWelineUserCurrency('CNY');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            $identity,
            'zh_Hans_CN',
            'CNY',
            $fingerprint,
            $fingerprint,
            true,
        ));
    }
}

final class InMemoryCachePool implements CachePoolInterface
{
    public int $getCalls = 0;
    /**
     * @var array<string, mixed>
     */
    private array $store = [];

    public function __construct(private readonly ?object $adapter = null)
    {
    }

    public function get(string $key): mixed
    {
        ++$this->getCalls;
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
        return [
            'identity' => 'router',
            'hits' => 0,
            'misses' => 0,
            'hit_ratio' => 0.0,
            'permanent' => false,
        ];
    }

    public function getAdapter(): ?object
    {
        return $this->adapter;
    }

    public function getCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): mixed {
        return $this->get($key);
    }

    public function setCustom(
        string $key,
        mixed $value,
        int $ttl = 0,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->set($key, $value, $ttl);
    }

    public function deleteCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->delete($key);
    }

    public function hasCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->has($key);
    }
}

final class FailingNamespaceGenerationAuthority implements NamespaceGenerationInterface
{
    public function fingerprint(array $namespaces): string
    {
        throw new \RuntimeException('namespace unavailable');
    }

    public function bumpMany(array $namespaces): array
    {
        throw new \RuntimeException('namespace unavailable');
    }

    public function bump(string $namespace): array
    {
        throw new \RuntimeException('namespace unavailable');
    }
}

final class MutableNamespaceGenerationAuthority implements NamespaceGenerationInterface
{
    public function __construct(public string $fingerprint)
    {
    }

    public function fingerprint(array $namespaces): string
    {
        return $this->fingerprint;
    }

    public function bumpMany(array $namespaces): array
    {
        return [];
    }

    public function bump(string $namespace): array
    {
        return [];
    }
}
