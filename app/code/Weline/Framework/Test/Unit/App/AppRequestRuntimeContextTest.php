<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Weline\Framework\App;
use Weline\Framework\App\Env as AppEnv;
use Weline\Framework\App\Localization\LocalizationProviderInterface;
use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\App\State;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;

require_once APP_CODE_PATH . 'Weline/Framework/Common/functions.php';

final class AppRequestRuntimeContextTest extends TestCase
{
    private array $originalServer = [];
    private array $originalGet = [];
    private array $originalPost = [];
    private array $originalCookie = [];
    private array $originalFiles = [];
    private ?object $localizationRegistryBackup = null;
    private string $localizationRegistryFile = '';

    protected function setUp(): void
    {
        // The live language provider comes from site data and leaks between
        // tests; pin a deterministic catalogue for this file's assertions.
        $this->installDeterministicLocalizationCatalog();
        $this->originalServer = $_SERVER;
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        $this->originalCookie = $_COOKIE;
        $this->originalFiles = $_FILES;

        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];

        RequestContext::cleanup();
        HeaderCollector::reset();
        WelineEnv::getInstance()->reset();
        AppEnv::getInstance()->reload();
        Context::leave();
    }

    protected function tearDown(): void
    {
        RequestContext::cleanup();
        HeaderCollector::reset();
        WelineEnv::getInstance()->reset();
        AppEnv::getInstance()->reload();
        Context::leave();

        $_SERVER = $this->originalServer;
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        $_COOKIE = $this->originalCookie;
        $_FILES = $this->originalFiles;
        $this->restoreLocalizationRegistry();
    }

    private function installDeterministicLocalizationCatalog(): void
    {
        $this->localizationRegistryBackup = ObjectManager::_getInstance(LocalizationProviderRegistry::class);
        $this->localizationRegistryFile = \sys_get_temp_dir()
            . '/weline-app-request-localization-' . \bin2hex(\random_bytes(6)) . '.php';
        \file_put_contents($this->localizationRegistryFile, '<?php return ' . \var_export([
            'format' => 1,
            'order' => ['Module_AppRequestTestLocalization'],
            'modules' => [
                'Module_AppRequestTestLocalization' => [
                    'provides' => [
                        'localization_provider.app_request_test' => AppRequestLocalizationProvider::class,
                    ],
                ],
            ],
        ], true) . ';');
        $registry = new LocalizationProviderRegistry(
            new ServiceProviderRegistry($this->localizationRegistryFile),
        );
        ObjectManager::setInstance(LocalizationProviderRegistry::class, $registry);
    }

    private function restoreLocalizationRegistry(): void
    {
        ObjectManager::removeInstance(LocalizationProviderRegistry::class);
        if ($this->localizationRegistryBackup !== null) {
            $backup = $this->localizationRegistryBackup;
            ObjectManager::setInstance(LocalizationProviderRegistry::class, $backup);
            $this->localizationRegistryBackup = null;
        }
        if ($this->localizationRegistryFile !== '' && \is_file($this->localizationRegistryFile)) {
            \unlink($this->localizationRegistryFile);
        }
        $this->localizationRegistryFile = '';
    }

    public function testInitKeepsRequestUriFactsForCliRequestContext(): void
    {
        $server = [
            'REQUEST_URI' => '/pagebuilder/backend/ai-site-agent/index?legacy=1',
            'REQUEST_SCHEME' => 'https',
            'HTTP_HOST' => 'p11005ce4.test.weline.com',
            'SERVER_PORT' => '443',
        ];
        $_SERVER = $server;

        Context::enter(new Context([
            'meta' => [
                'type' => 'request',
                'mode' => 'wls',
            ],
            'input' => [
                'uri' => '/pagebuilder/backend/ai-site-agent/index?legacy=1',
                'origin_request_uri' => '/pagebuilder/backend/ai-site-agent/index?legacy=1',
                'scheme' => 'https',
                'host' => 'p11005ce4.test.weline.com',
                // The transport snapshot lives in Context (as Context::fromGlobals
                // builds it); App::init must not reconstruct the public authority
                // from input.host / SERVER_NAME / SERVER_PORT.
                'server' => $server,
            ],
        ]));

        App::init();

        self::assertSame(
            '/pagebuilder/backend/ai-site-agent/index?legacy=1',
            Context::current()?->get('input.server.WELINE_ORIGIN_REQUEST_URI')
        );
        self::assertSame(
            'https://p11005ce4.test.weline.com/pagebuilder/backend/ai-site-agent/index?legacy=1',
            Context::current()?->get('input.server.WELINE_FULL_REQUEST_URI')
        );
    }

    public function testConfiguredBenchmarkPathSkipsEagerSessionStart(): void
    {
        $app = $this->createAppForRequest('/__bench/framework?iteration=1');

        AppEnv::getInstance()->applyRuntimeConfig([
            'session' => [
                'eager_start_excluded_paths' => [
                    '/__bench/framework',
                ],
            ],
        ]);

        self::assertFalse($this->shouldEagerStartSession($app));
    }

    public function testNonExcludedPathKeepsDefaultEagerSessionStart(): void
    {
        $app = $this->createAppForRequest('/unit/path?id=1');

        AppEnv::getInstance()->applyRuntimeConfig([
            'session' => [
                'eager_start_excluded_paths' => [
                    '/__bench/framework',
                ],
            ],
        ]);

        self::assertTrue($this->shouldEagerStartSession($app));
    }

    public function testConfiguredBenchmarkPathSuppressesRouteStateCookies(): void
    {
        $app = $this->createAppForRequest('/__bench/framework?iteration=1', [
            'WELINE_USER_LANG' => 'zh_Hans_CN',
            'WELINE_USER_CURRENCY' => 'CNY',
            'WELINE_WEBSITE_ID' => '1',
            'WELINE_WEBSITE_CODE' => 'default',
            'WELINE_WEBSITE_URL' => 'http://127.0.0.1:21399',
        ]);

        AppEnv::getInstance()->applyRuntimeConfig([
            'cookie' => [
                'suppress_response_paths' => [
                    '/__bench/framework',
                ],
            ],
        ]);

        $method = new ReflectionMethod($app, 'syncCookieRouteStateFromServer');
        $method->setAccessible(true);
        $method->invoke($app);

        self::assertSame([], HeaderCollector::getInstance()->getCookies());
    }

    public function testAnonymousFrontendGetDefersRouteStateCookiesForFpc(): void
    {
        $app = $this->createAppForRequest('/en_US/products', [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'p05113ef3.test.weline.com',
            'WELINE_WEBSITE_ID' => '0',
            'WELINE_WEBSITE_CODE' => 'default',
            'WELINE_WEBSITE_URL' => 'https://p05113ef3.test.weline.com/',
        ]);
        WelineEnv::set('area', 'frontend', 'unit test');
        WelineEnv::set('is_backend', false, 'unit test');

        $method = new ReflectionMethod($app, 'syncCookieRouteStateFromServer');
        $method->setAccessible(true);
        $method->invoke($app);

        self::assertSame([], HeaderCollector::getInstance()->getCookies());
    }

    public function testLocalizedHomepageSynchronizesUnifiedCacheDimensionsFromEitherPrefixOrder(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            foreach ([
                ['/USD/', '', 'zh_Hans_CN', 'USD'],
                ['/en_US/', '', 'en_US', 'CNY'],
                ['/USD/en_US/', '', 'en_US', 'USD'],
                ['/en_US/USD/', '', 'en_US', 'USD'],
                ['/site/en_US/USD/', 'https://example.test/site', 'en_US', 'USD'],
                ['/site/USD/en_US/catalog', 'https://example.test/site', 'en_US', 'USD'],
                // After normalize_visitor_uri peel, live-preview routing looks like
                // formal /~site/…/EUR (path currency is route identity even when
                // the Website selector only advertises CNY).
                [
                    '/~site/grocery/EUR/en_US/products',
                    'https://example.test/~site/grocery',
                    'en_US',
                    'EUR',
                ],
            ] as [$uri, $websiteUrl, $expectedLanguage, $expectedCurrency]) {
                RequestContext::cleanup();
                Context::leave();
                Context::enter(new Context([
                    'meta' => ['type' => 'request', 'mode' => 'wls'],
                    'input' => [
                        'uri' => '/',
                        'origin_request_uri' => $uri,
                        'server' => [
                            'REQUEST_URI' => '/',
                            'WELINE_ORIGIN_REQUEST_URI' => $uri,
                            'WELINE_WEBSITE_ID' => '0',
                            'WELINE_WEBSITE_CODE' => 'default',
                        ],
                    ],
                    'route' => [
                        'website_id' => 0,
                        'website_code' => 'default',
                        'language' => 'zh_Hans_CN',
                        'currency' => 'CNY',
                    ],
                ]));
                RequestContext::init();

                $scope = $this->currentWebsiteScopeKey();
                // Prefix ORDER matrix: every path currency it visits must be a
                // supported code. Allow-list rejection (unsupported path currency
                // stays on the URL, prices use the website default) is covered by
                // testUnsupportedPathCurrencyUsesWebsiteDefaultAndKeepsFlag.
                $this->seedAllowedCurrencyMap($scope, ['CNY' => true, 'USD' => true, 'EUR' => true]);
                $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);

                $parse = [
                    'currency' => 'CNY',
                    'language' => 'zh_Hans_CN',
                    'server' => [
                        'WELINE_USER_CURRENCY' => 'CNY',
                        'WELINE_USER_LANG' => 'zh_Hans_CN',
                        'WELINE_WEBSITE_URL' => $websiteUrl,
                    ],
                ];
                $method->invokeArgs(new App(), [&$parse, $uri]);

                self::assertSame($expectedCurrency, RequestContext::getWelineUserCurrency(), $uri);
                self::assertSame($expectedLanguage, RequestContext::getWelineUserLang(), $uri);
                self::assertSame($expectedCurrency, $parse['currency'], $uri);
                self::assertSame($expectedLanguage, $parse['language'], $uri);
                self::assertSame($expectedCurrency, $parse['server']['WELINE_USER_CURRENCY'], $uri);
                self::assertSame($expectedLanguage, $parse['server']['WELINE_USER_LANG'], $uri);
            }
        } finally {
            $currencyMaps->setValue(null, $originalCurrency);
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    public function testCanonicalizeStorefrontPathKeepsEnabledLanguageStripsDefaultCurrency(): void
    {
        $scope = $this->currentWebsiteScopeKey();
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalLanguage = $languageMaps->getValue(null);
        try {
            $this->seedAllowedLanguageMap($scope, [
                'zh_hans_cn' => true,
                'en_us' => true,
                'fr_fr' => true,
            ]);

            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/zh_Hans_CN/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/CNY/zh_Hans_CN/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/USD/zh_Hans_CN/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/CNY/en_US/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/en_US/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/zh_Hans_CN/', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/USD/USD', 'zh_Hans_CN', 'USD')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/USD/USD/product/x', 'zh_Hans_CN', 'USD')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/en_US/en_US', 'en_US', 'USD')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/en_US/en_US/product/x', 'en_US', 'USD')
            );
        } finally {
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    public function testCanonicalizeStorefrontPathStripsUnenabledLanguageKeepsEnabledNonDefault(): void
    {
        $scope = $this->currentWebsiteScopeKey();
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalLanguage = $languageMaps->getValue(null);
        try {
            // Default site has fr/de-style allow-list but no ja_JP/ko_KR.
            $this->seedAllowedLanguageMap($scope, [
                'zh_hans_cn' => true,
                'en_us' => true,
                'fr_fr' => true,
                'de_de' => true,
            ]);

            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/ja_JP/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/USD/ko_KR/about', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/ja_JP/', 'zh_Hans_CN', 'CNY')
            );
            // Enabled non-default stays.
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/fr_FR/product/x', 'zh_Hans_CN', 'CNY')
            );
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/en_US/product/x', 'zh_Hans_CN', 'CNY')
            );
            // Enabled default language stays on the path.
            self::assertNull(
                State::canonicalizeStorefrontLocalizationPath('/zh_Hans_CN/product/x', 'zh_Hans_CN', 'CNY')
            );
            // Area-first backend path: canonicalize refuses (App also skips redirect on backend).
            $backendPrefix = (string)(\Weline\Framework\App\Env::getAreaRoutePrefix('backend') ?? '');
            if ($backendPrefix !== '') {
                self::assertNull(
                    State::canonicalizeStorefrontLocalizationPath(
                        '/' . $backendPrefix . '/ja_JP/dashboard',
                        'zh_Hans_CN',
                        'CNY'
                    )
                );
            }
        } finally {
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    public function testSynchronizeParsedLocalizationClearsPathLangWhenLanguageRejected(): void
    {
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $originalLanguage = $languageMaps->getValue(null);
        $originalCurrency = $currencyMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/ja_JP/about',
                    'origin_request_uri' => '/ja_JP/about',
                    'server' => [
                        'REQUEST_URI' => '/ja_JP/about',
                        'WELINE_ORIGIN_REQUEST_URI' => '/ja_JP/about',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                        'WELINE_URL_PATH_LANG' => 'ja_JP',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);

            WelineEnv::set('website.language', 'zh_Hans_CN', 'unit test');
            WelineEnv::setServer('WELINE_URL_PATH_LANG', 'ja_JP', 'unit test');
            // 2026-12-14 架构裁决：非法前缀 enforce 模式 404。本测试覆盖 observe
            // 灰度契约（静默回退 + 保留 flag）；enforce 的 404 见
            // testEnforceModeRejectsUnsupportedPrefixWith404。（必须在
            // RequestContext::init 之后设置：Context::leave/enter 会清空 WelineEnv 袋。）
            WelineEnv::set('storefront_route_gate', 'observe', 'unit test');

            $parse = [
                'currency' => 'CNY',
                'language' => 'ja_JP',
                'area' => 'frontend',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'CNY',
                    'WELINE_USER_LANG' => 'ja_JP',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    'WELINE_URL_PATH_LANG' => 'ja_JP',
                ],
            ];
            $method->invokeArgs(new App(), [&$parse, '/ja_JP/about']);

            self::assertSame('zh_Hans_CN', $parse['language']);
            self::assertSame('ja_JP', (string) RequestContext::get('route.rejected_path_language', ''));
            self::assertArrayNotHasKey('WELINE_URL_PATH_LANG', $parse['server']);
            self::assertSame('', (string)WelineEnv::server('WELINE_URL_PATH_LANG', ''));
        } finally {
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test cleanup');
            try {
                WelineEnv::removeServer('WELINE_URL_PATH_LANG');
            } catch (\Throwable) {
            }
            $languageMaps->setValue(null, $originalLanguage);
            $currencyMaps->setValue(null, $originalCurrency);
        }
    }

    public function testUnsupportedPathCurrencyUsesWebsiteDefaultAndKeepsFlag(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);
            // observe 灰度契约：非法货币静默回退默认货币并保留 flag。
            WelineEnv::set('storefront_route_gate', 'observe', 'unit test');

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/JPY/about',
                    'origin_request_uri' => '/JPY/about',
                    'server' => [
                        'REQUEST_URI' => '/JPY/about',
                        'WELINE_ORIGIN_REQUEST_URI' => '/JPY/about',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                        'WELINE_WEBSITE_CURRENCY' => 'CNY',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);
            WelineEnv::set('website.language', 'zh_Hans_CN', 'unit test');
            WelineEnv::set('website.currency', 'CNY', 'unit test');

            $parse = [
                'currency' => 'JPY',
                'language' => 'zh_Hans_CN',
                'area' => 'frontend',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'JPY',
                    'WELINE_USER_LANG' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_CURRENCY' => 'CNY',
                ],
            ];
            // observe 灰度契约：非法货币静默回退默认货币并保留 flag（enforce 见
            // testEnforceModeRejectsUnsupportedPrefixWith404）。
            WelineEnv::set('storefront_route_gate', 'observe', 'unit test');
            $method->invokeArgs(new App(), [&$parse, '/JPY/about']);

            self::assertSame('CNY', $parse['currency']);
            self::assertSame('JPY', (string) RequestContext::get('route.rejected_path_currency', ''));
            self::assertSame('', (string) RequestContext::get('route.rejected_path_language', ''));
        } finally {
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test cleanup');
            $languageMaps->setValue(null, $originalLanguage);
            $currencyMaps->setValue(null, $originalCurrency);
        }
    }

    public function testEnforceModeRejectsUnsupportedPrefixWith404(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);
            // enforce（默认）：白名单外的形似前缀 → 立即 404，不进渲染管线。
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test');

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/JPY/about',
                    'origin_request_uri' => '/JPY/about',
                    'server' => [
                        'REQUEST_URI' => '/JPY/about',
                        'WELINE_ORIGIN_REQUEST_URI' => '/JPY/about',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                        'WELINE_WEBSITE_CURRENCY' => 'CNY',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);
            WelineEnv::set('website.language', 'zh_Hans_CN', 'unit test');
            WelineEnv::set('website.currency', 'CNY', 'unit test');

            $parse = [
                'currency' => 'JPY',
                'language' => 'zh_Hans_CN',
                'area' => 'frontend',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'JPY',
                    'WELINE_USER_LANG' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_CURRENCY' => 'CNY',
                ],
            ];

            $this->expectException(\Weline\Framework\Http\NoRouterException::class);
            $method->invokeArgs(new App(), [&$parse, '/JPY/about']);
        } finally {
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test cleanup');
            $languageMaps->setValue(null, $originalLanguage);
            $currencyMaps->setValue(null, $originalCurrency);
        }
    }

    public function testWebsiteMountPrefixIsStrippedBeforePrefixGate(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test');

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/ABC/blog/x',
                    'origin_request_uri' => '/ABC/blog/x',
                    'server' => [
                        'REQUEST_URI' => '/ABC/blog/x',
                        'WELINE_ORIGIN_REQUEST_URI' => '/ABC/blog/x',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                        'WELINE_WEBSITE_CURRENCY' => 'CNY',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true]);
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);
            WelineEnv::set('website.language', 'zh_Hans_CN', 'unit test');
            WelineEnv::set('website.currency', 'CNY', 'unit test');

            $parse = [
                'currency' => 'CNY',
                'language' => 'zh_Hans_CN',
                'area' => 'frontend',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'CNY',
                    'WELINE_USER_LANG' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_CURRENCY' => 'CNY',
                ],
            ];

            // 站点探测已发布子路径挂载前缀 /ABC：挂载段不是非法货币前缀，不得 404。
            RequestContext::set('route.website_path_prefix', '/ABC');
            $method->invokeArgs(new App(), [&$parse, '/ABC/blog/x']);
            self::assertSame('CNY', $parse['currency'], '挂载前缀存在时请求正常继续');

            // 前缀未知：恢复严格判定（同一路径立即 404）。
            RequestContext::set('route.website_path_prefix', '');
            $this->expectException(\Weline\Framework\Http\NoRouterException::class);
            $method->invokeArgs(new App(), [&$parse, '/ABC/blog/x']);
        } finally {
            RequestContext::set('route.website_path_prefix', '');
            WelineEnv::set('storefront_route_gate', 'enforce', 'unit test cleanup');
            $languageMaps->setValue(null, $originalLanguage);
            $currencyMaps->setValue(null, $originalCurrency);
        }
    }

    public function testUnprefixedPathUsesWebsiteDefaultLanguageNotCookie(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/USD/faq',
                    'origin_request_uri' => '/USD/faq',
                    'server' => [
                        'REQUEST_URI' => '/USD/faq',
                        'WELINE_ORIGIN_REQUEST_URI' => '/USD/faq',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true, 'USD' => true]);
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);

            WelineEnv::set('website.language', 'zh_Hans_CN', 'unit test website default');
            WelineEnv::set('user.lang', 'en_US', 'unit test stale worker locale');
            $_COOKIE['WELINE_USER_LANG'] = 'en_US';
            $_COOKIE['WELINE_USER_LANG_w0'] = 'en_US';
            WelineEnv::set('cookie.WELINE_USER_LANG', 'en_US', 'unit test');
            WelineEnv::set('cookie.WELINE_USER_LANG_w0', 'en_US', 'unit test');

            $parse = [
                'currency' => 'USD',
                'language' => 'en_US',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'USD',
                    'WELINE_USER_LANG' => 'en_US',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                ],
            ];
            $method->invokeArgs(new App(), [&$parse, '/USD/faq']);

            self::assertSame('zh_Hans_CN', $parse['language']);
            self::assertSame('zh_Hans_CN', $parse['server']['WELINE_USER_LANG']);
            self::assertSame('zh_Hans_CN', RequestContext::getWelineUserLang());
        } finally {
            unset($_COOKIE['WELINE_USER_LANG'], $_COOKIE['WELINE_USER_LANG_w0']);
            WelineEnv::set('cookie.WELINE_USER_LANG', null, 'unit test cleanup');
            WelineEnv::set('cookie.WELINE_USER_LANG_w0', null, 'unit test cleanup');
            $currencyMaps->setValue(null, $originalCurrency);
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    public function testUnprefixedPathOverwritesLeftoverRequestLanguageWithWebsiteDefault(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $websiteDefaults = new \ReflectionProperty(State::class, 'websiteDefaultLanguageByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);
        $originalDefaults = $websiteDefaults->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/journal',
                    'origin_request_uri' => '/journal',
                    'server' => [
                        'REQUEST_URI' => '/journal',
                        'WELINE_ORIGIN_REQUEST_URI' => '/journal',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'en_US',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    // Leftover from the previous Fiber/request on this Worker.
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);
            $websiteDefaults->setValue(null, [$scope => 'en_US'] + (array)$websiteDefaults->getValue(null));

            WelineEnv::set('website.language', 'en_US', 'unit test website default');
            WelineEnv::set('user.lang', 'zh_Hans_CN', 'unit test leftover worker locale');

            $parse = [
                'currency' => 'CNY',
                'language' => 'zh_Hans_CN',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'CNY',
                    'WELINE_USER_LANG' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_LANGUAGE' => 'en_US',
                ],
            ];
            $method->invokeArgs(new App(), [&$parse, '/journal']);

            self::assertSame('en_US', $parse['language']);
            self::assertSame('en_US', $parse['server']['WELINE_USER_LANG']);
            self::assertSame('en_US', RequestContext::getWelineUserLang());
            self::assertSame('en_US', WelineEnv::getLang());
        } finally {
            $currencyMaps->setValue(null, $originalCurrency);
            $languageMaps->setValue(null, $originalLanguage);
            $websiteDefaults->setValue(null, $originalDefaults);
        }
    }

    public function testVisitorUriPathLanguageWinsWhenOriginAlreadyPeeled(): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            RequestContext::cleanup();
            Context::leave();
            Context::enter(new Context([
                'meta' => ['type' => 'request', 'mode' => 'wls'],
                'input' => [
                    'uri' => '/journal',
                    'origin_request_uri' => '/journal',
                    'server' => [
                        'REQUEST_URI' => '/journal',
                        'WELINE_ORIGIN_REQUEST_URI' => '/journal',
                        'WELINE_VISITOR_REQUEST_URI' => '/en_US/journal',
                        'WELINE_WEBSITE_ID' => '0',
                        'WELINE_WEBSITE_CODE' => 'default',
                        'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                    ],
                ],
                'route' => [
                    'website_id' => 0,
                    'website_code' => 'default',
                    'language' => 'zh_Hans_CN',
                    'currency' => 'CNY',
                ],
            ]));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedAllowedCurrencyMap($scope, ['CNY' => true]);
            $this->seedAllowedLanguageMap($scope, ['zh_hans_cn' => true, 'en_us' => true]);

            $parse = [
                'currency' => 'CNY',
                'language' => 'zh_Hans_CN',
                'server' => [
                    'WELINE_USER_CURRENCY' => 'CNY',
                    'WELINE_USER_LANG' => 'zh_Hans_CN',
                    'WELINE_WEBSITE_LANGUAGE' => 'zh_Hans_CN',
                ],
            ];
            // Caller must pass the visitor pretty path (App::applyParsedUrl prefers VISITOR).
            $method->invokeArgs(new App(), [&$parse, '/en_US/journal']);

            self::assertSame('en_US', $parse['language']);
            self::assertSame('en_US', RequestContext::getWelineUserLang());
        } finally {
            $currencyMaps->setValue(null, $originalCurrency);
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    /** @param array<string, true> $map */
    private function seedAllowedLanguageMap(string $scope, array $map): void
    {
        $property = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $maps = $property->getValue(null);
        if (!\is_array($maps)) {
            $maps = [];
        }
        $maps[$scope] = $map;
        $property->setValue(null, $maps);
    }

    /** @param array<string, true> $map */
    private function seedAllowedCurrencyMap(string $scope, array $map): void
    {
        $property = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $maps = $property->getValue(null);
        if (!\is_array($maps)) {
            $maps = [];
        }
        $maps[$scope] = $map;
        $property->setValue(null, $maps);
    }

    private function currentWebsiteScopeKey(): string
    {
        $method = new ReflectionMethod(State::class, 'currentWebsiteScopeKey');
        $method->setAccessible(true);

        return (string)$method->invoke(null);
    }

    private function createAppForRequest(string $uri, array $server = []): App
    {
        $server = ['REQUEST_URI' => $uri] + $server;
        Context::enter(new Context([
            'meta' => [
                'type' => 'request',
                'mode' => 'unit',
            ],
            'input' => [
                'uri' => $uri,
                'server' => $server,
            ],
        ]));
        WelineEnv::set('request.uri', $uri, 'unit test');
        WelineEnv::set('is_static_file', false, 'unit test');

        return new App();
    }

    private function shouldEagerStartSession(App $app): bool
    {
        $method = new ReflectionMethod($app, 'shouldEagerStartSessionForCurrentRequest');
        $method->setAccessible(true);

        return (bool)$method->invoke($app);
    }
}

/**
 * Deterministic localization catalogue for AppRequestRuntimeContextTest:
 * no DB site data, fixed default language/currency.
 *
 * @internal
 */
final class AppRequestLocalizationProvider implements LocalizationProviderInterface
{
    public const LANGUAGE_CODES = ['zh_Hans_CN', 'en_US', 'ja_JP', 'fr_FR'];
    public const CURRENCY_CODES = ['CNY', 'USD', 'EUR', 'JPY'];

    public function priority(): int
    {
        return 100;
    }

    public function languageCodes(): array
    {
        return self::LANGUAGE_CODES;
    }

    public function currencyCodes(): array
    {
        return self::CURRENCY_CODES;
    }

    public function defaultLanguage(): ?string
    {
        return 'zh_Hans_CN';
    }

    public function defaultCurrency(): ?string
    {
        return 'CNY';
    }

    public function supportsLanguage(string $code): ?bool
    {
        $code = \str_replace('-', '_', \trim($code));
        foreach (self::LANGUAGE_CODES as $known) {
            if (\strcasecmp($known, $code) === 0) {
                return true;
            }
        }

        return null;
    }

    public function supportsCurrency(string $code): ?bool
    {
        $code = \strtoupper(\trim($code));
        foreach (self::CURRENCY_CODES as $known) {
            if ($known === $code) {
                return true;
            }
        }

        return null;
    }

    public function installedLanguageCodes(): ?array
    {
        return self::LANGUAGE_CODES;
    }
}
