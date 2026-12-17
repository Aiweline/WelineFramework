<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Weline\Framework\App\Env;
use Weline\Framework\App\Env\ConfigStore;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;

final class UrlPrefixNormalizationTest extends TestCase
{
    private array $serverBackup = [];
    private array $envSnapshot = [];
    private array $currencyMapBackup = [];
    private array $languageMapBackup = [];
    private array $defaultCurrencyBackup = [];
    private array $defaultLanguageBackup = [];
    private array $knownCurrencyBackup = [];
    private array $knownLanguageBackup = [];
    private array $parserCurrenciesBackup = [];
    private array $parserLanguagesBackup = [];
    private array $runtimeConfigBackup = [];
    private bool $metadataLoadedBackup = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;
        $this->envSnapshot = WelineEnv::getInstance()->capture();
        $runtimeConfigProp = (new \ReflectionClass(ConfigStore::class))->getProperty('runtime');
        $this->runtimeConfigBackup = (array)$runtimeConfigProp->getValue($this->configStore());
        // SEO decode 会按「去掉本地化前缀后的 lookup path」跨 URL 复用结果，
        // 与本文件要断言的原始前缀归一化无关；关掉以保证每个路径独立解析。
        Env::getInstance()->applyRuntimeConfig(['seo' => false]);
        $this->currencyMapBackup = $this->readStaticLocalizationMaps('allowedCurrencyCodeMapsByScope');
        $this->languageMapBackup = $this->readStaticLocalizationMaps('allowedLanguageCodeMapsByScope');
        $this->defaultCurrencyBackup = $this->readStaticLocalizationMaps('websiteDefaultCurrencyByScope');
        $this->defaultLanguageBackup = $this->readStaticLocalizationMaps('websiteDefaultLanguageByScope');
        $this->knownCurrencyBackup = (array)$this->readStaticProperty(Url::class, 'knownParserCurrencyCodes');
        $this->knownLanguageBackup = (array)$this->readStaticProperty(Url::class, 'knownParserLanguageCodes');
        $this->parserCurrenciesBackup = (array)Url::$parserCurrencies;
        $this->parserLanguagesBackup = (array)Url::$parserLanguages;
        $this->metadataLoadedBackup = (bool)$this->readStaticProperty(Url::class, 'parserValidationMetadataLoaded');
        $this->seedLocalizationAllowList();
        $this->resetParserState();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        WelineEnv::getInstance()->restore($this->envSnapshot);
        $this->resetParserState();
        $this->writeStaticLocalizationMaps('allowedCurrencyCodeMapsByScope', $this->currencyMapBackup);
        $this->writeStaticLocalizationMaps('allowedLanguageCodeMapsByScope', $this->languageMapBackup);
        $this->writeStaticLocalizationMaps('websiteDefaultCurrencyByScope', $this->defaultCurrencyBackup);
        $this->writeStaticLocalizationMaps('websiteDefaultLanguageByScope', $this->defaultLanguageBackup);
        $this->writeStaticProperty(Url::class, 'knownParserCurrencyCodes', $this->knownCurrencyBackup);
        $this->writeStaticProperty(Url::class, 'knownParserLanguageCodes', $this->knownLanguageBackup);
        $this->writeStaticProperty(Url::class, 'parserValidationMetadataLoaded', $this->metadataLoadedBackup);
        Url::$parserCurrencies = $this->parserCurrenciesBackup;
        Url::$parserLanguages = $this->parserLanguagesBackup;
        $runtimeConfigProp = (new \ReflectionClass(ConfigStore::class))->getProperty('runtime');
        $runtimeConfigProp->setValue($this->configStore(), $this->runtimeConfigBackup);
        (new \ReflectionClass(Env::class))->getMethod('rebuildEffectiveConfig')->invoke(Env::getInstance());
        parent::tearDown();
    }

    public function testWithoutStorefrontLocalizationPrefixStripsCurrencyAndLanguage(): void
    {
        self::assertSame(
            'https://shop.test/customer/account/social-login/callback',
            Url::withoutStorefrontLocalizationPrefix(
                'https://shop.test/USD/en_US/customer/account/social-login/callback'
            )
        );
        self::assertSame(
            'http://127.0.0.1:9555/customer/account/social-login/callback',
            Url::withoutStorefrontLocalizationPrefix(
                'http://127.0.0.1:9555/zh_Hans_CN/customer/account/social-login/callback'
            )
        );
        self::assertSame(
            'https://shop.test/customer/account/social-login/callback',
            Url::withoutStorefrontLocalizationPrefix(
                'https://shop.test/customer/account/social-login/callback'
            )
        );
    }

    public function testGetFrontendUrlDoesNotDoubleExistingLocalePrefix(): void
    {
        $runtimeProp = (new ReflectionClass(ConfigStore::class))->getProperty('runtime');
        $runtimeBackup = $runtimeProp->getValue($this->configStore());
        $instances = ObjectManager::getInstances();
        $previousContext = Context::getCurrent();
        Context::enter(new Context());

        try {
            $_SERVER = [
                'HTTP_HOST' => 'fixture.test',
                'REQUEST_SCHEME' => 'https',
                'REQUEST_URI' => '/bg_BG/customer/account/login',
                'WELINE_WEBSITE_URL' => 'https://fixture.test',
                'WELINE_USER_LANG' => 'bg_BG',
                'WELINE_USER_CURRENCY' => 'CNY',
            ];
            WelineEnv::getInstance()->initFromSnapshot([], [], [], [], $_SERVER);
            WelineEnv::set('website_url', 'https://fixture.test', 'locale prefix contract');
            WelineEnv::set('website.currency', 'CNY', 'locale prefix contract');
            WelineEnv::set('website.language', 'zh_Hans_CN', 'locale prefix contract');
            WelineEnv::set('user.lang', 'bg_BG', 'locale prefix contract');
            WelineEnv::set('user.currency', 'CNY', 'locale prefix contract');
            // dev_auto_pierce 是本机 env 开关：测试必须与环境无关，显式钉死关闭。
            Env::getInstance()->applyRuntimeConfig(['seo' => false, 'currency' => 'CNY', 'locale' => 'zh_Hans_CN', 'wls' => ['fpc' => ['dev_auto_pierce_enabled' => false]]]);

            $request = $this->createMock(Request::class);
            $request->method('getBaseHost')->willReturn('https://fixture.test');
            $request->method('getBaseUrl')->willReturn('https://fixture.test/bg_BG/customer/account/login');
            $request->method('getRouterData')->with('router')->willReturn('');
            ObjectManager::setInstance(Request::class, $request);

            $url = new Url($request);

            self::assertSame('/bg_BG', Url::getPrefix());
            self::assertSame(
                'https://fixture.test/bg_BG/?w_auth=1',
                $url->getFrontendUrl('/bg_BG/?w_auth=1')
            );
            self::assertSame(
                'https://fixture.test/bg_BG/customer/account?w_auth=1',
                $url->getFrontendUrl('/bg_BG/customer/account?w_auth=1')
            );
            self::assertSame(
                'https://fixture.test/bg_BG/customer/account',
                $url->getFrontendUrl('/customer/account')
            );
            self::assertStringNotContainsString('/bg_BG/bg_BG', $url->getFrontendUrl('/bg_BG/?w_auth=1'));
        } finally {
            (new ReflectionClass(ObjectManager::class))->getMethod('setScopedInstances')->invoke(null, $instances);
            Context::leave();
            if ($previousContext !== null) {
                Context::enter($previousContext);
            }
            $runtimeProp->setValue($this->configStore(), $runtimeBackup);
            (new ReflectionClass(Env::class))->getMethod('rebuildEffectiveConfig')->invoke(Env::getInstance());
        }
    }

    public function testPrefixMemoIsIsolatedAcrossInterleavedRequestFibers(): void
    {
        $previousContext = Context::getCurrent();
        $prefixes = [];

        $makeFiber = static function (string $tag, string $currency, string $language) use (&$prefixes): \Fiber {
            return new \Fiber(static function () use ($tag, $currency, $language, &$prefixes): void {
                Context::enter(new Context());
                WelineEnv::set('website.currency', 'CNY', 'fiber memo test');
                WelineEnv::set('website.language', 'zh_Hans_CN', 'fiber memo test');
                WelineEnv::set('user.currency', $currency, 'fiber memo test');
                WelineEnv::set('user.lang', $language, 'fiber memo test');
                // Let the other request Fiber write its own localization facts first.
                \Fiber::suspend();
                $prefixes[$tag] = Url::getPrefix();
            });
        };

        try {
            $first = $makeFiber('first', 'USD', 'en_US');
            $second = $makeFiber('second', 'CNY', 'zh_Hans_CN');

            $first->start();
            $second->start();
            // Second Fiber wrote WelineEnv last; first must still render its own prefix.
            $first->resume();
            $second->resume();

            self::assertSame('/USD/en_US', $prefixes['first'] ?? null);
            self::assertSame('', $prefixes['second'] ?? null);
        } finally {
            Context::leave();
            if ($previousContext !== null) {
                Context::enter($previousContext);
            }
        }
    }

    public function testPrefixDoesNotAppendApiAreaSegmentAsCurrency(): void
    {
        if (Env::getAreaRoutePrefix('rest_frontend') === null) {
            self::markTestSkipped('REST frontend route prefix is not configured.');
        }

        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/backend/affiliate',
            'HTTP_HOST' => '127.0.0.1:9502',
            'SERVER_NAME' => '127.0.0.1',
            'SERVER_PORT' => '9502',
            'REQUEST_SCHEME' => 'http',
            'WELINE_AREA' => 'backend',
            'WELINE_USER_CURRENCY' => 'API',
            'WELINE_USER_LANG' => 'en_US',
        ];

        WelineEnv::getInstance()->initFromSnapshot([], [], [], [], $_SERVER);

        self::assertStringNotContainsString('/API', Url::getPrefix());
    }

    public function testDetectCurrencyRejectsApiAreaSegment(): void
    {
        if (Env::getAreaRoutePrefix('rest_frontend') === null) {
            self::markTestSkipped('REST frontend route prefix is not configured.');
        }

        $uri = '/API/en_US/affiliate/backend/affiliate';

        self::assertFalse(Url::detectCurrency($uri, 'API'));
        self::assertSame('/API/en_US/affiliate/backend/affiliate', $uri);
    }

    public function testParserStripsSingleAndEitherDoublePrefixOrder(): void
    {
        $cases = [
            ['/CNY/catalog', 'frontend'],
            ['/zh_Hans_CN/catalog', 'frontend'],
            ['/CNY/zh_Hans_CN/catalog', 'frontend'],
            ['/zh_Hans_CN/CNY/catalog', 'frontend'],
            ['/api/zh_Hans_CN/CNY/catalog', 'rest_frontend'],
        ];

        foreach ($cases as [$path, $area]) {
            $parsed = $this->parsePath($path);
            self::assertSame($area, $parsed['area'] ?? null, $path);
            self::assertSame('catalog', $parsed['uri'] ?? null, $path);
            self::assertSame('/catalog', $parsed['server']['REQUEST_URI'] ?? null, $path);
        }
    }

    public function testCanonicalWriterUsesCurrencyThenLocaleForEitherCompatibleOrderAndOmissions(): void
    {
        $currencyMap = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $previousMap = $currencyMap->getValue();

        try {
            foreach (['/USD/en_US/catalog', '/en_US/USD/catalog'] as $path) {
                $parsed = $this->parsePath($path);
                WelineEnv::getInstance()->initFromSnapshot([], [], [], [], $parsed['server']);
                WelineEnv::set('website.currency', 'CNY', 'canonical writer test');
                WelineEnv::set('website.language', 'zh_Hans_CN', 'canonical writer test');
                $this->setRouteLocalization('USD', 'en_US');
                State::resetLangLocalCache();
                $this->allowCurrencies('USD');

                self::assertSame('USD', WelineEnv::get('user.currency'), $path);
                self::assertSame('en_US', WelineEnv::get('user.lang'), $path);
                self::assertSame('/USD/en_US', Url::getPrefix(), $path);
            }

            WelineEnv::set('user.currency', 'CNY', 'canonical writer omission test');
            WelineEnv::set('user.lang', 'zh_Hans_CN', 'canonical writer omission test');
            $this->setRouteLocalization('CNY', 'zh_Hans_CN');
            $this->allowCurrencies('CNY', 'USD');
            self::assertSame('', Url::getPrefix());

            WelineEnv::set('user.currency', 'USD', 'canonical writer omission test');
            $this->setRouteLocalization('USD', 'zh_Hans_CN');
            $this->allowCurrencies('USD');
            self::assertSame('/USD', Url::getPrefix());

            WelineEnv::set('user.currency', 'CNY', 'canonical writer omission test');
            WelineEnv::set('user.lang', 'en_US', 'canonical writer omission test');
            $this->setRouteLocalization('CNY', 'en_US');
            $this->allowCurrencies('CNY', 'USD');
            self::assertSame('/en_US', Url::getPrefix());
        } finally {
            $currencyMap->setValue(null, $previousMap);
        }
    }

    public function testMixedCurrencyLanguagePermutationsProduceIdenticalOutput(): void
    {
        $pairs = [
            ['USD', 'en_US'],
            ['CNY', 'zh_Hans_CN'],
            ['USD', 'zh_Hans_CN'],
            ['CNY', 'en_US'],
        ];

        foreach ($pairs as [$currency, $language]) {
            $forward = $this->parsePath('/' . $currency . '/' . $language . '/catalog/product/1');
            $reverse = $this->parsePath('/' . $language . '/' . $currency . '/catalog/product/1');

            foreach (['uri', 'area', 'currency', 'language'] as $key) {
                self::assertSame(
                    $forward[$key] ?? null,
                    $reverse[$key] ?? null,
                    $currency . '/' . $language . ' 顺序互换后 ' . $key . ' 必须一致'
                );
            }
            self::assertSame(
                $forward['server']['REQUEST_URI'] ?? null,
                $reverse['server']['REQUEST_URI'] ?? null,
                $currency . '/' . $language . ' 顺序互换后 REQUEST_URI 必须一致'
            );
            self::assertSame('catalog/product/1', $forward['uri'] ?? null, $currency . '/' . $language);
        }
    }

    public function testParserDoesNotConsumeDuplicateLocalizationTypes(): void
    {
        $duplicateCurrency = $this->parsePath('/CNY/USD/catalog');
        self::assertSame('USD/catalog', $duplicateCurrency['uri'] ?? null);
        self::assertSame('/USD/catalog', $duplicateCurrency['server']['REQUEST_URI'] ?? null);

        $duplicateLanguage = $this->parsePath('/en_US/zh_Hans_CN/catalog');
        self::assertSame('zh_Hans_CN/catalog', $duplicateLanguage['uri'] ?? null);
        self::assertSame('/zh_Hans_CN/catalog', $duplicateLanguage['server']['REQUEST_URI'] ?? null);
    }

    public function testParserRequiresExactRuntimeBackendKeyAndSupportsEitherOrderAfterIt(): void
    {
        $backendPrefix = (string)(Env::getAreaRoutePrefix('backend') ?? '');
        self::assertNotSame('', $backendPrefix);

        foreach ([
            '/' . $backendPrefix . '/CNY/zh_Hans_CN/admin/login',
            '/' . $backendPrefix . '/zh_Hans_CN/CNY/admin/login',
        ] as $path) {
            $parsed = $this->parsePath($path);
            self::assertSame('backend', $parsed['area'] ?? null, $path);
            self::assertSame('admin/login', $parsed['uri'] ?? null, $path);
            self::assertSame('/admin/login', $parsed['server']['REQUEST_URI'] ?? null, $path);
        }

        $wrongCase = strtolower($backendPrefix);
        if ($wrongCase !== $backendPrefix) {
            $parsed = $this->parsePath('/' . $wrongCase . '/CNY/zh_Hans_CN/admin/login');
            self::assertSame('frontend', $parsed['area'] ?? null);
            self::assertSame($wrongCase . '/CNY/zh_Hans_CN/admin/login', $parsed['uri'] ?? null);
        }
    }

    /** @return array<string, mixed> */
    private function parsePath(string $path): array
    {
        $this->resetParserState();
        $parsed = Url::parser('http://localhost' . $path);
        self::assertIsArray($parsed);

        return $parsed;
    }

    private function resetParserState(): void
    {
        Url::$parserServer = [];
        Url::resetWebsiteParserSites();
        Url::resetParserRequestCaches();
        State::resetRequestPathLocalizationCache();
        $this->applyParserValidationMetadataSeed();
    }

    /**
     * 真实请求由 App::primeRequestRouteHints 把路径语言/币种写进 route.*；
     * 单测直接改 user.* 不会覆盖已存在的 route.*，这里显式同步。
     */
    private function setRouteLocalization(string $currency, string $language): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }
        $context->set('route.currency', $currency);
        $context->set('route.language', $language);
    }

    /** @param string ...$codes */
    private function allowCurrencies(string ...$codes): void
    {
        $scope = $this->currentWebsiteScopeKey();
        $map = $this->readStaticLocalizationMaps('allowedCurrencyCodeMapsByScope');
        $map[$scope] = \array_fill_keys($codes, true);
        $this->writeStaticLocalizationMaps('allowedCurrencyCodeMapsByScope', $map);
        // 币种允许表变了，站点默认币种的进程袋必须失效，否则读到上一轮的 USD。
        $this->writeStaticLocalizationMaps('websiteDefaultCurrencyByScope', []);
        State::resetLangLocalCache();
    }

    /**
     * Parser 的币种/语言校验以 Url 的权威元数据静态表优先，命中即短路
     * 事件查询。resetWebsiteParserSites() 会清空该表，故每次重置后重种。
     */
    private function applyParserValidationMetadataSeed(): void
    {
        $this->writeStaticProperty(
            Url::class,
            'knownParserCurrencyCodes',
            $this->knownCurrencyBackup + ['CNY' => true, 'USD' => true]
        );
        $this->writeStaticProperty(
            Url::class,
            'knownParserLanguageCodes',
            $this->knownLanguageBackup + ['en_us' => true, 'zh_hans_cn' => true, 'bg_bg' => true]
        );
        $this->writeStaticProperty(Url::class, 'parserValidationMetadataLoaded', true);

        // detectCurrency() 在权威元数据命中后仍会查 currency 缓存/事件/DB；
        // 合成币种不在库中会落到 false。显式种 parserCurrencies 走第一道静态门。
        // 作用域：reset 后为 global；parser() 写入空 WELINE_WEBSITE_ID 后为 website:0。
        foreach (['global', 'website:0'] as $scope) {
            foreach (['CNY', 'USD'] as $code) {
                Url::$parserCurrencies['currency:' . $scope . ':' . strtolower($code)] = $code;
            }
            foreach (['en_US', 'zh_Hans_CN', 'bg_BG'] as $code) {
                Url::$parserLanguages['language:' . $scope . ':' . strtolower($code)] = $code;
            }
        }
    }

    /**
     * State 的允许表按 website scope 分袋；测试用合成站点没有供数，
     * 必须把本用例需要的币种/语言种进当前 scope，否则会被真实供数表拒绝。
     */
    private function seedLocalizationAllowList(): void
    {
        // parser() 会把空 WELINE_WEBSITE_ID 写进上下文，State 的 scope 会在解析中
        // 从 none 切到 id:0；两套 scope 都种，避免解析途中断供。
        $scopes = array_unique([
            $this->currentWebsiteScopeKey(),
            'none',
            'id:0',
            'website:0',
            'global',
        ]);

        $currencyMap = $this->readStaticLocalizationMaps('allowedCurrencyCodeMapsByScope');
        $languageMap = $this->readStaticLocalizationMaps('allowedLanguageCodeMapsByScope');
        foreach ($scopes as $scope) {
            $currencyMap[$scope] = ['CNY' => true, 'USD' => true];
            $languageMap[$scope] = [
                'en_us' => true,
                'zh_hans_cn' => true,
                'bg_bg' => true,
            ];
        }
        $this->writeStaticLocalizationMaps('allowedCurrencyCodeMapsByScope', $currencyMap);
        $this->writeStaticLocalizationMaps('allowedLanguageCodeMapsByScope', $languageMap);
    }

    private function currentWebsiteScopeKey(): string
    {
        $websiteId = \trim((string)\w_env('website_id', ''));
        if ($websiteId === '') {
            $websiteId = \trim((string)WelineEnv::server('WELINE_WEBSITE_ID', ''));
        }
        if ($websiteId !== '') {
            return 'id:' . $websiteId;
        }

        $code = \trim((string)\w_env('website.code', ''));
        if ($code === '') {
            $code = \trim((string)WelineEnv::server('WELINE_WEBSITE_CODE', ''));
        }
        if ($code !== '') {
            return 'code:' . $code;
        }

        return 'none';
    }

    /** @return array<string, mixed> */
    private function readStaticLocalizationMaps(string $property): array
    {
        return (array)(new \ReflectionProperty(State::class, $property))->getValue();
    }

    /** @param array<string, mixed> $value */
    private function writeStaticLocalizationMaps(string $property, array $value): void
    {
        (new \ReflectionProperty(State::class, $property))->setValue(null, $value);
    }

    private function configStore(): ConfigStore
    {
        return (new \ReflectionProperty(Env::class, 'configStore'))->getValue();
    }

    private function readStaticProperty(string $class, string $property): mixed
    {
        return (new \ReflectionProperty($class, $property))->getValue();
    }

    private function writeStaticProperty(string $class, string $property, mixed $value): void
    {
        (new \ReflectionProperty($class, $property))->setValue(null, $value);
    }
}
