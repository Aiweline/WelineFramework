<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\App\test;

use Weline\Framework\App\Env;
use Weline\Framework\App\Localization\LocalizationProviderInterface;
use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\App\State;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Context;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;

class StateTest extends TestCore
{
    private array $currencyMapBackup = [];
    private array $languageMapBackup = [];
    private ?object $localizationRegistryBackup = null;
    private string $localizationRegistryFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        // 语言目录同样是进程袋：别的用例可能替换 LocalizationProviderRegistry
        // （甚至装入一个指向临时编译文件的 registry 后把文件删掉）。
        // 本文件装一份自带的确定目录，不读全局进程袋；tearDown 原样还原。
        $this->installDeterministicLocalizationCatalog();
        // 允许表是进程袋：全套件里恰好被别的用例种过，单独跑就是空的。
        // 本文件自己种、自己还原，才能不依赖执行顺序。
        $this->currencyMapBackup = (array)(new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->getValue();
        $this->languageMapBackup = (array)(new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->getValue();
        $currencyMap = $this->currencyMapBackup;
        $languageMap = $this->languageMapBackup;
        foreach (['none', 'id:0', 'website:0', 'global'] as $scope) {
            $currencyMap[$scope] = ['CNY' => true];
            $languageMap[$scope] = ['zh_hans_cn' => true];
        }
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->setValue(null, $currencyMap);
        (new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->setValue(null, $languageMap);
        State::resetLangLocalCache();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope'))->setValue(null, $this->currencyMapBackup);
        (new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope'))->setValue(null, $this->languageMapBackup);
        State::resetLangLocalCache();
        $this->restoreLocalizationRegistry();
        parent::tearDown();
    }

    public function testResolvedScopeLocalizationIsReusedAfterRouting(): void
    {
        $previous = Context::getCurrent();
        Context::enter(new Context());
        try {
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/products',
                'HTTP_HOST' => 'example.test',
            ]);
            // Readers only trust RequestContext — frozen cache-key context is not an authority.
            $context = Context::current();
            $context->set('route.language', 'en_US');
            $context->set('route.currency', 'USD');
            WelineEnv::set('user.lang', 'en_US', 'StateTest resolved RC');
            WelineEnv::set('user.currency', 'USD', 'StateTest resolved RC');
            StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
                ScopeIdentity::channel(0, 'default', 'default', 'default', ScopeIdentity::MODE_NORMAL),
                'ja_JP', 'JPY', str_repeat('a', 64), str_repeat('b', 64), true,
            ));

            self::assertSame('en_US', WelineEnv::getLang());
            self::assertSame('USD', WelineEnv::getCurrency());
            self::assertSame('en_US', WelineEnv::getLangLocal());

            State::setRequestLanguageOverride('ja_JP');
            self::assertSame('ja_JP', WelineEnv::getLangLocal());
            State::setRequestLanguageOverride('');
            self::assertSame('en_US', WelineEnv::getLangLocal());
        } finally {
            State::resetLangLocalCache();
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
        }
    }

    public function testGetLangAndCurrencyReuseParsedRouteWithoutPathLocale(): void
    {
        $previous = Context::getCurrent();
        Context::enter(new Context());
        try {
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/product/view',
                'HTTP_HOST' => 'example.test',
            ]);
            $context = Context::current();
            $context->set('route.url_parsed', true);
            $context->set('route.language', 'en_US');
            $context->set('route.currency', 'USD');
            WelineEnv::set('url_parsed', true, 'StateTest parsed route');
            WelineEnv::set('user.lang', 'en_US', 'StateTest parsed route');
            WelineEnv::set('user.currency', 'USD', 'StateTest parsed route');

            self::assertSame('en_US', WelineEnv::getLang());
            self::assertSame('USD', WelineEnv::getCurrency());
        } finally {
            State::resetLangLocalCache();
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
        }
    }

    public function testAllowedLanguageMapsStayIsolatedPerWebsiteScope(): void
    {
        State::clearProcessLocalizationCaches();
        $mapsProperty = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $mapsProperty->setValue(null, [
            'id:1' => ['en_us' => true],
            'id:2' => ['zh_hans_cn' => true, 'ja_jp' => true],
        ]);

        $maps = $mapsProperty->getValue(null);
        self::assertIsArray($maps);
        self::assertTrue(isset($maps['id:1']['en_us']));
        self::assertTrue(isset($maps['id:2']['ja_jp']));
        self::assertFalse(isset($maps['id:1']['ja_jp']));

        State::clearProcessLocalizationCaches();
        self::assertSame([], $mapsProperty->getValue(null));
    }

    public function testGetStateCode()
    {
        /**@var $ob State */
        $ob = ObjectManager::getInstance(State::class);
        self::assertIsObject($ob);
    }

    public function testLangAndCurrencyPreferUrlSegmentsOverDefaultContext(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previous = Context::getCurrent();
        Context::enter(new Context());

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home',
                'HTTP_HOST' => 'example.test',
            ]);
            State::writeLocalizationHintsFromUri('/CNY/zh_Hans_CN/catalog/category/home');

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testRequestLanguageOverrideBeatsCookieWithoutWritingPreference(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previousCookie = $_COOKIE['WELINE_USER_LANG'] ?? null;

        try {
            State::resetRequestPathLocalizationCache();
            $_COOKIE['WELINE_USER_LANG'] = 'ja_JP';
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/category/home',
                'HTTP_HOST' => 'example.test',
            ]);

            // Preference cookies must not drive language.
            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            State::setRequestLanguageOverride('en_US');
            self::assertSame('en_US', WelineEnv::getLang());
            self::assertSame('ja_JP', $_COOKIE['WELINE_USER_LANG']);
            State::setRequestLanguageOverride('');
            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
        } finally {
            State::setRequestLanguageOverride('');
            State::resetRequestPathLocalizationCache();
            if ($previousCookie === null) {
                unset($_COOKIE['WELINE_USER_LANG']);
            } else {
                $_COOKIE['WELINE_USER_LANG'] = $previousCookie;
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testRequestLanguageOverridePersistsWhenNoPriorContext(): void
    {
        // CLI static-404 publish path: set override must not silently no-op.
        Context::leave();
        self::assertNull(Context::getCurrent());

        try {
            State::setRequestLanguageOverride('hi_IN');
            self::assertNotNull(Context::getCurrent());
            self::assertSame('hi_IN', State::getRequestLanguageOverride());
        } finally {
            State::setRequestLanguageOverride('');
            Context::leave();
        }
    }

    public function testLangAndCurrencyFallBackToQueryWhenPathMissing(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previous = Context::getCurrent();
        Context::enter(new Context());

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], ['lang' => 'en_US', 'currency' => 'USD'], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/category/home?lang=en_US&currency=USD',
                'QUERY_STRING' => 'lang=en_US&currency=USD',
                'HTTP_HOST' => 'example.test',
            ]);
            self::seedAllowedLanguageCodes(['en_US', 'zh_Hans_CN', 'ja_JP']);
            self::seedAllowedCurrencyCodes(['USD', 'CNY']);
            // Query is absorbed by App URL parse writers into RequestContext — not re-read here.
            \Weline\Framework\Runtime\RequestContext::setWelineUserLang('en_US');
            \Weline\Framework\Runtime\RequestContext::setWelineUserCurrency('USD');

            self::assertSame('en_US', WelineEnv::getLang());
            self::assertSame('USD', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testPathLanguageAndCurrencyBeatQuery(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previous = Context::getCurrent();
        Context::enter(new Context());

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], ['lang' => 'ja_JP', 'currency' => 'EUR'], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home?lang=ja_JP&currency=EUR',
                'QUERY_STRING' => 'lang=ja_JP&currency=EUR',
                'HTTP_HOST' => 'example.test',
            ]);
            self::seedAllowedLanguageCodes(['en_US', 'zh_Hans_CN', 'ja_JP']);
            self::seedAllowedCurrencyCodes(['CNY', 'EUR', 'USD']);
            // Writer absorbs path (not query) into RC — same as App synchronize path-first policy.
            State::writeLocalizationHintsFromUri('/CNY/zh_Hans_CN/catalog/category/home');

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testIsAllowedLanguageCodeRejectsNonLocaleSegments(): void
    {
        self::assertFalse(State::isAllowedLanguageCode('api'));
        self::assertFalse(State::isAllowedLanguageCode('catalog'));
        self::assertFalse(State::isAllowedLanguageCode('CNY'));
    }

    public function testCurrencySkipsRestApiPathSegmentBeforeRealCurrencyCode(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previous = Context::getCurrent();
        Context::enter(new Context());

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/product/demo',
                'WELINE_ORIGIN_REQUEST_URI' => '/api/CNY/zh_Hans_CN/catalog/product/demo',
                'HTTP_HOST' => 'example.test',
            ]);
            State::writeLocalizationHintsFromUri('/api/CNY/zh_Hans_CN/catalog/product/demo');

            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testCurrencyRejectsStaleRouteCurrencyAndUsesAllowedWebsiteDefault(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/products/',
                'HTTP_HOST' => 'example.test',
                'WELINE_WEBSITE_ID' => 9514,
                'WELINE_USER_CURRENCY' => 'CNY',
                'WELINE_WEBSITE_CURRENCY' => 'USD',
            ]);
            State::resetRequestPathLocalizationCache();
            self::seedAllowedCurrencyCodes(['USD']);

            self::assertSame('USD', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testLangAndCurrencyPreferOriginUriWhenRouterUriIsStripped(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();
        $previous = Context::getCurrent();
        Context::enter(new Context());

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/category/home/furniture/sofas',
                'WELINE_ORIGIN_REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home/furniture/sofas',
                'HTTP_HOST' => 'example.test',
            ]);
            // App::prime writes from ORIGIN URI into RequestContext; readers do not re-scan.
            State::writeLocalizationHintsFromUri('/CNY/zh_Hans_CN/catalog/category/home/furniture/sofas');

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetRequestPathLocalizationCache();
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testPathCurrencyBeatsFrozenStorefrontCacheKeyContext(): void
    {
        $previous = Context::getCurrent();
        Context::enter(new Context());
        $snapshot = WelineEnv::getInstance()->capture();
        try {
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/CNY/zh_Hans_CN/catalog/category/home',
                'HTTP_HOST' => 'example.test',
            ]);
            self::seedAllowedLanguageCodes(['zh_Hans_CN', 'en_US']);
            self::seedAllowedCurrencyCodes(['CNY', 'USD']);
            State::writeLocalizationHintsFromUri('/CNY/zh_Hans_CN/catalog/category/home');
            StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
                ScopeIdentity::channel(0, 'default', 'default', 'default', ScopeIdentity::MODE_NORMAL),
                'en_US',
                'USD',
                str_repeat('a', 64),
                str_repeat('b', 64),
                true,
            ));

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetLangLocalCache();
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->restore($snapshot);
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
        }
    }

    public function testParsedRequestContextLangAndCurrencyBeatFrozenCacheKeyContext(): void
    {
        $previous = Context::getCurrent();
        Context::enter(new Context());
        $snapshot = WelineEnv::getInstance()->capture();
        try {
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/catalog/category/home',
                'HTTP_HOST' => 'example.test',
            ]);
            self::seedAllowedLanguageCodes(['zh_Hans_CN', 'en_US']);
            self::seedAllowedCurrencyCodes(['CNY', 'USD']);
            $context = Context::current();
            $context->set('route.url_parsed', true);
            $context->set('route.language', 'zh_Hans_CN');
            $context->set('route.currency', 'CNY');
            WelineEnv::set('url_parsed', true, 'StateTest parsed RC authority');
            WelineEnv::set('user.lang', 'zh_Hans_CN', 'StateTest parsed RC authority');
            WelineEnv::set('user.currency', 'CNY', 'StateTest parsed RC authority');
            StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
                ScopeIdentity::channel(0, 'default', 'default', 'default', ScopeIdentity::MODE_NORMAL),
                'en_US',
                'USD',
                str_repeat('c', 64),
                str_repeat('d', 64),
                true,
            ));

            self::assertSame('zh_Hans_CN', WelineEnv::getLang());
            self::assertSame('CNY', WelineEnv::getCurrency());
        } finally {
            State::resetLangLocalCache();
            State::resetRequestPathLocalizationCache();
            State::clearProcessLocalizationCaches();
            WelineEnv::getInstance()->restore($snapshot);
            Context::leave();
            if ($previous !== null) {
                Context::enter($previous);
            }
        }
    }

    public function testResolveLocalizationSkipsEmptyAndBusinessOnlyPaths(): void
    {
        self::assertSame(
            [
                'currency' => '',
                'language' => '',
                'language_url_segment' => '',
                'area_offset' => 0,
                'consumed' => 0,
                'remaining' => [],
                'canonical' => [],
            ],
            State::resolveLocalizationFromPathSegments([])
        );
        self::assertSame(
            [
                'currency' => '',
                'language' => '',
                'language_url_segment' => '',
                'area_offset' => 0,
                'consumed' => 0,
                'remaining' => ['catalog'],
                'canonical' => ['catalog'],
            ],
            State::resolveLocalizationFromPathSegments(['catalog'])
        );
    }

    public function testResolveLocalizationCanSkipAreaPrefixForRestModuleRouter(): void
    {
        $restFrontend = (string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api');
        self::assertSame(
            [
                'currency' => '',
                'language' => '',
                'language_url_segment' => '',
                'area_offset' => 0,
                'consumed' => 0,
                'remaining' => [$restFrontend, 'rest', 'v1', 'backend', 'auth', 'login'],
                'canonical' => [$restFrontend, 'rest', 'v1', 'backend', 'auth', 'login'],
            ],
            State::resolveLocalizationFromPathSegments(
                [$restFrontend, 'rest', 'v1', 'backend', 'auth', 'login'],
                false
            )
        );
        $withArea = State::resolveLocalizationFromPathSegments(
            [$restFrontend, 'rest', 'v1', 'backend', 'auth', 'login'],
            true
        );
        self::assertSame(1, (int)$withArea['area_offset']);
        self::assertSame(['rest', 'v1', 'backend', 'auth', 'login'], $withArea['remaining']);
    }

    public function testResolveLocalizationSupportsSingleAndEitherDoublePrefixOrder(): void
    {
        $hadContext = Context::getCurrent() !== null;
        $snapshot = WelineEnv::getInstance()->capture();

        try {
            State::resetRequestPathLocalizationCache();
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/',
                'HTTP_HOST' => 'example.test',
            ]);

            $cases = [
                [['USD', 'catalog'], 'USD', '', 0, 1, ['catalog'], ['USD', 'catalog']],
                [['en_US', 'catalog'], '', 'en_US', 0, 1, ['catalog'], ['en_US', 'catalog']],
                [['USD', 'en_US', 'catalog'], 'USD', 'en_US', 0, 2, ['catalog'], ['USD', 'en_US', 'catalog']],
                [['en_US', 'USD', 'catalog'], 'USD', 'en_US', 0, 2, ['catalog'], ['USD', 'en_US', 'catalog']],
                [['api', 'en_US', 'USD', 'catalog'], 'USD', 'en_US', 1, 2, ['catalog'], ['api', 'USD', 'en_US', 'catalog']],
            ];

            foreach ($cases as [$segments, $currency, $language, $areaOffset, $consumed, $remaining, $canonical]) {
                $languageUrlSegment = $language === '' ? '' : (string)($segments[array_search($language, $segments, true)] ?? $language);
                self::assertSame(
                    [
                        'currency' => $currency,
                        'language' => $language,
                        'language_url_segment' => $languageUrlSegment,
                        'area_offset' => $areaOffset,
                        'consumed' => $consumed,
                        'remaining' => $remaining,
                        'canonical' => $canonical,
                    ],
                    State::resolveLocalizationFromPathSegments($segments)
                );
            }
        } finally {
            State::resetRequestPathLocalizationCache();
            if ($hadContext) {
                WelineEnv::getInstance()->restore($snapshot);
            } else {
                WelineEnv::getInstance()->reset();
            }
        }
    }

    public function testResolveLocalizationDoesNotConsumeDuplicateTypes(): void
    {
        $duplicateCurrency = State::resolveLocalizationFromPathSegments(['CNY', 'USD', 'catalog']);
        self::assertSame('CNY', $duplicateCurrency['currency']);
        self::assertSame('', $duplicateCurrency['language']);
        self::assertSame(1, $duplicateCurrency['consumed']);
        self::assertSame(['USD', 'catalog'], $duplicateCurrency['remaining']);

        $duplicateLanguage = State::resolveLocalizationFromPathSegments(['en_US', 'zh_Hans_CN', 'catalog']);
        self::assertSame('', $duplicateLanguage['currency']);
        self::assertSame('en_US', $duplicateLanguage['language']);
        self::assertSame(1, $duplicateLanguage['consumed']);
        self::assertSame(['zh_Hans_CN', 'catalog'], $duplicateLanguage['remaining']);
    }

    public function testResolveLocalizationPreservesExactRuntimeBackendKeyFirst(): void
    {
        $backendPrefix = (string)(Env::getAreaRoutePrefix('backend') ?? '');
        self::assertNotSame('', $backendPrefix);

        $resolved = State::resolveLocalizationFromPathSegments([
            $backendPrefix,
            'en_US',
            'USD',
            'admin',
            'login',
        ]);
        self::assertSame(1, $resolved['area_offset']);
        self::assertSame(['admin', 'login'], $resolved['remaining']);
        self::assertSame([$backendPrefix, 'USD', 'en_US', 'admin', 'login'], $resolved['canonical']);

        $wrongCase = strtolower($backendPrefix);
        if ($wrongCase !== $backendPrefix) {
            $notArea = State::resolveLocalizationFromPathSegments([$wrongCase, 'USD', 'en_US', 'admin', 'login']);
            self::assertSame(0, $notArea['area_offset']);
            self::assertSame(0, $notArea['consumed']);
            self::assertSame([$wrongCase, 'USD', 'en_US', 'admin', 'login'], $notArea['remaining']);
        }
    }

    public function testLanguageShapeRejectsModuleRoutersLikeBtCenter(): void
    {
        $ref = new \ReflectionMethod(State::class, 'isLanguageSegmentCandidate');
        $ref->setAccessible(true);

        self::assertTrue($ref->invoke(null, 'en_US'));
        self::assertTrue($ref->invoke(null, 'ja_JP'));
        self::assertTrue($ref->invoke(null, 'zh_Hans'));
        self::assertTrue($ref->invoke(null, 'zh_Hans_CN'));
        self::assertFalse($ref->invoke(null, 'bt_center'), 'Module backend_router must not look like a locale');
        self::assertFalse($ref->invoke(null, 'my_module'));

        $kept = State::resolveLocalizationFromPathSegments(['bt_center', 'backend', 'bt-server'], false);
        self::assertSame('', $kept['language']);
        self::assertSame(0, $kept['consumed']);
        self::assertSame(['bt_center', 'backend', 'bt-server'], $kept['remaining']);
    }

    public function testApiModuleRouterSurvivesWhenAreaPrefixDetectionDisabled(): void
    {
        $stripped = State::resolveLocalizationFromPathSegments(['api', 'backend', 'user'], false);
        self::assertSame(0, $stripped['area_offset']);
        self::assertSame(['api', 'backend', 'user'], $stripped['remaining']);

        $asArea = State::resolveLocalizationFromPathSegments(['api', 'backend', 'user'], true);
        self::assertSame(1, $asArea['area_offset']);
        self::assertSame(['backend', 'user'], $asArea['remaining']);
    }

    /**
     * ENG-LOCALE-1 回归钉：中文地区变体（zh_CN/zh_TW/zh_HK）未直接安装时，
     * 必须别名到站点已安装的中文 script-locale，而不是停留在 zh_CN 让内容层
     * 回退英文（changanhanfu 2026-12-03 实证：/zh_CN/blog/<slug> 渲染 en_US 正文
     * 且 canonical 错乱，zh/en 互相蚕食）。
     *
     * 本仓激活语言集含 zh_Hans_CN + zh_Hant_TW（LocalhostLocalizationProvider），
     * 故 zh_CN→简体、zh_TW/zh_HK→繁体；en_US/fr_FR 等非 zh locale 不受影响。
     */
    public function testChineseRegionLocaleAliasesToInstalledScriptLocale(): void
    {
        $zhInstalledAll = array_values(array_filter(
            array_map(static fn($c) => str_replace('-', '_', (string)$c),
                ObjectManager::getInstance(\Weline\Framework\App\Localization\LocalizationProviderRegistry::class)->availableLanguageCodes()),
            static fn($c) => str_starts_with(strtolower($c), 'zh_')
        ));
        $simplifiedInstalled = array_values(array_filter($zhInstalledAll, static fn($c) => !str_contains(strtolower($c), 'hant')));
        $expectedSimplified = $simplifiedInstalled[0] ?? ($zhInstalledAll[0] ?? null);
        self::assertNotNull($expectedSimplified, 'test catalog must contain at least one zh locale');

        $zhCn = State::resolveLocalizationFromPathSegments(['zh_CN', 'blog', 'x']);
        self::assertSame($expectedSimplified, $zhCn['language'], 'zh_CN must alias to installed simplified-script locale');
        self::assertSame('zh_CN', $zhCn['canonical'][0] ?? '', 'URL segment must stay as-visited for canonical');
        self::assertNotSame('zh_CN', $zhCn['language'], 'zh_CN must never survive un-aliased (ENG-LOCALE-1 root cause)');

        $zhSg = State::resolveLocalizationFromPathSegments(['zh_SG', 'blog', 'x']);
        self::assertSame($expectedSimplified, $zhSg['language'], 'zh_SG must alias to simplified-script locale');

        // 环境自适应断言：优先同脚本（Hant），站点未装繁体中文时退到任何已安装中文
        // （跨脚本兜底设计：给简体也好过回退英文）。zh_TW/zh_HK 都不得停留在原地区码。
        $codes = ObjectManager::getInstance(\Weline\Framework\App\Localization\LocalizationProviderRegistry::class)->availableLanguageCodes();
        $zhInstalled = array_values(array_filter(
            array_map(static fn($c) => str_replace('-', '_', (string)$c), $codes),
            static fn($c) => str_starts_with(strtolower($c), 'zh_')
        ));
        $traditionalInstalled = array_values(array_filter($zhInstalled, static fn($c) => str_contains(strtolower($c), 'hant')));
        $expectedTraditional = $traditionalInstalled[0] ?? ($zhInstalled[0] ?? null);
        self::assertNotNull($expectedTraditional, 'test catalog must contain at least one zh locale');

        $zhTw = State::resolveLocalizationFromPathSegments(['zh_TW', 'blog', 'x']);
        self::assertSame($expectedTraditional, $zhTw['language'], 'zh_TW must alias to installed traditional-script locale (or any zh when absent)');
        self::assertNotSame('zh_TW', $zhTw['language'], 'zh_TW must never survive un-aliased (ENG-LOCALE-1 root cause)');

        $zhHk = State::resolveLocalizationFromPathSegments(['zh_HK', 'blog', 'x']);
        self::assertSame($expectedTraditional, $zhHk['language'], 'zh_HK must alias to traditional-script locale (or any zh when absent)');

        // 已精确安装的 locale 不得被别名改写
        $exact = State::resolveLocalizationFromPathSegments(['zh_Hans_CN', 'blog', 'x']);
        self::assertSame('zh_Hans_CN', $exact['language']);

        // 非中文 locale 完全不受影响
        $en = State::resolveLocalizationFromPathSegments(['en_US', 'blog', 'x']);
        self::assertSame('en_US', $en['language']);
        $fr = State::resolveLocalizationFromPathSegments(['fr_FR', 'blog', 'x']);
        self::assertSame('fr_FR', $fr['language']);
    }

    /**
     * 装入确定的语言/货币目录（不查库、不读全局进程袋），并记住原 registry 以便还原。
     */
    private function installDeterministicLocalizationCatalog(): void
    {
        // _getInstance 只读不建；registry 是 ProcessSharedInterface，Fiber 内也读 worker 袋。
        $this->localizationRegistryBackup = ObjectManager::_getInstance(LocalizationProviderRegistry::class);
        $this->localizationRegistryFile = sys_get_temp_dir()
            . '/weline-state-test-localization-' . bin2hex(random_bytes(6)) . '.php';
        $compiled = [
            'format' => 1,
            'order' => ['Module_StateTestLocalization'],
            'modules' => [
                'Module_StateTestLocalization' => [
                    'provides' => [
                        'localization_provider.state_test' => StateTestLocalizationProvider::class,
                    ],
                ],
            ],
        ];
        file_put_contents($this->localizationRegistryFile, '<?php return ' . var_export($compiled, true) . ';');
        $registry = new LocalizationProviderRegistry(new ServiceProviderRegistry($this->localizationRegistryFile));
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
        if ($this->localizationRegistryFile !== '' && is_file($this->localizationRegistryFile)) {
            unlink($this->localizationRegistryFile);
        }
        $this->localizationRegistryFile = '';
    }

    /** @param list<string> $codes */
    private static function seedAllowedLanguageCodes(array $codes): void
    {
        $map = [];
        foreach ($codes as $code) {
            $map[strtolower($code)] = true;
        }

        $scope = self::currentWebsiteScopeKeyForTest();
        $mapsProperty = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $maps = $mapsProperty->getValue(null);
        if (!\is_array($maps)) {
            $maps = [];
        }
        $maps[$scope] = $map;
        $mapsProperty->setValue(null, $maps);
    }

    /** @param list<string> $codes */
    private static function seedAllowedCurrencyCodes(array $codes): void
    {
        $map = [];
        foreach ($codes as $code) {
            $map[strtoupper($code)] = true;
        }

        $scope = self::currentWebsiteScopeKeyForTest();
        $mapsProperty = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $maps = $mapsProperty->getValue(null);
        if (!\is_array($maps)) {
            $maps = [];
        }
        $maps[$scope] = $map;
        $mapsProperty->setValue(null, $maps);
    }

    private static function currentWebsiteScopeKeyForTest(): string
    {
        $method = new \ReflectionMethod(State::class, 'currentWebsiteScopeKey');

        return (string)$method->invoke(null);
    }
}

/**
 * StateTest 自带的确定语言目录：覆盖简体/繁体中文、英文、日文、法文与常用货币。
 * 与真实站点目录无关，只为让本文件的断言不依赖进程袋里恰好装了什么。
 *
 * @internal
 */
final class StateTestLocalizationProvider implements LocalizationProviderInterface
{
    public const LANGUAGE_CODES = ['zh_Hans_CN', 'zh_Hant_TW', 'en_US', 'ja_JP', 'fr_FR'];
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
        $code = str_replace('-', '_', trim($code));
        foreach (self::LANGUAGE_CODES as $known) {
            if (strcasecmp($known, $code) === 0) {
                return true;
            }
        }

        return null;
    }

    public function supportsCurrency(string $code): ?bool
    {
        $code = strtoupper(trim($code));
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
