<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 6), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Weline\Framework\App;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\NoRouterException;
use Weline\Framework\Runtime\RequestContext;

/**
 * 店面 URL 检测（本地化前缀门禁）全情况矩阵（2026-12-14 用户指令：
 * 「我们的逻辑有点复杂，要考虑所有情况都正确工作，直接用例固化」）。
 *
 * 每个用例都走真实的 App::synchronizeParsedLocalization：
 *  - 输入：请求路径、启用货币/语言白名单、挂载前缀（站点/复合范围）、模式、区域、静态文件标志；
 *  - 断言：enforce 下是否 404；放行时的最终 currency/language 与 rejected flag。
 *
 * 覆盖维度：裸路径、单货币、单语言（2/3 段式、连字符）、双前缀（两种顺序、各自非法）、
 * 大小写/长短码形状、区域码前缀、静态文件、observe 灰度、站点挂载、复合范围挂载
 * （店铺/渠道，default 省略或显式写出）、双挂载叠加、后台区域豁免。
 *
 * 认领登记表（Router 声明/重写 slug）在 StorefrontPathClaimRegistryTest 与
 * testWebsiteMountPrefixIsStrippedBeforePrefixGate 中覆盖，这里不重复。
 */
final class StorefrontPrefixGateMatrixTest extends TestCase
{
    private const DEFAULT_LANGUAGE = 'zh_Hans_CN';
    private const DEFAULT_CURRENCY = 'CNY';

    private static function baseContext(string $uri, string $area): Context
    {
        return new Context([
            'meta' => ['type' => 'request', 'mode' => 'wls'],
            'input' => [
                'uri' => $uri,
                'origin_request_uri' => $uri,
                'server' => [
                    'REQUEST_URI' => $uri,
                    'WELINE_ORIGIN_REQUEST_URI' => $uri,
                    'WELINE_WEBSITE_ID' => '0',
                    'WELINE_WEBSITE_CODE' => 'default',
                    'WELINE_WEBSITE_LANGUAGE' => self::DEFAULT_LANGUAGE,
                    'WELINE_WEBSITE_CURRENCY' => self::DEFAULT_CURRENCY,
                ],
            ],
            'route' => [
                'website_id' => 0,
                'website_code' => 'default',
                'language' => self::DEFAULT_LANGUAGE,
                'currency' => self::DEFAULT_CURRENCY,
                'area' => $area,
            ],
        ]);
    }

    public static function urlMatrix(): array
    {
        $backendPrefix = (string)(Env::getAreaRoutePrefix('backend') ?? '');
        $backendPath = ($backendPrefix === '' ? '' : '/' . \trim($backendPrefix, '/')) . '/ABC/blog/x';

        // 公共默认：货币白名单 CNY，语言白名单 zh_Hans_CN / en_US / fr_FR / zh_Hant_TW
        $allLanguages = ['zh_hans_cn', 'en_us', 'fr_fr', 'zh_hant_tw'];
        $base = [
            'currencies' => ['CNY'],
            'languages' => $allLanguages,
            'mount' => '',
            'scopeMount' => '',
            'mode' => 'enforce',
            'area' => 'frontend',
            'staticFile' => false,
            'expect404' => false,
            'expectCurrency' => self::DEFAULT_CURRENCY,
            'expectLanguage' => self::DEFAULT_LANGUAGE,
            'expectRejectedCurrency' => '',
            'expectRejectedLanguage' => '',
        ];

        $cases = [
            // ---- 裸路径 ----
            '根路径' => ['path' => '/'],
            '普通路径' => ['path' => '/blog/hanfu-guide'],
            '空路径' => ['path' => ''],

            // ---- 单货币 ----
            '合法货币前缀' => ['path' => '/CNY/blog/x', 'expectCurrency' => 'CNY'],
            '非法货币前缀 enforce' => ['path' => '/ABC/blog/x', 'expect404' => true],
            '非法货币前缀 observe' => [
                'path' => '/ABC/blog/x',
                'mode' => 'observe',
                'expectRejectedCurrency' => 'ABC',
            ],
            '小写三字母不是货币形状' => ['path' => '/abc/blog/x'],
            '四字母不是货币形状' => ['path' => '/ABCD/blog/x'],
            '含数字三字符不是货币形状' => ['path' => '/A1C/blog/x'],
            '仅有合法货币段' => ['path' => '/CNY/', 'expectCurrency' => 'CNY'],
            '仅有非法货币段 enforce' => ['path' => '/ABC/', 'expect404' => true],

            // ---- 单语言 ----
            '合法语言前缀两段式' => ['path' => '/fr_FR/blog/x', 'expectLanguage' => 'fr_FR'],
            // 三段式 locale 会被中文别名映射到站点已装的中文 script-locale（环境相关）：
            // 只断言不变式（不 404、无 rejected flag），不锁具体映射目标。
            '合法语言前缀三段式' => ['path' => '/zh_Hant_TW/blog/x', 'expectLanguage' => null],
            '连字符语言段' => ['path' => '/fr-FR/blog/x', 'expectLanguage' => 'fr_FR'],
            '非法语言前缀 enforce' => ['path' => '/xx_YY/blog/x', 'expect404' => true],
            '非法语言前缀 observe' => [
                'path' => '/xx_YY/blog/x',
                'mode' => 'observe',
                'expectRejectedLanguage' => 'xx_YY',
            ],
            // ISO 短码会映射到站点已激活的完整 locale（环境相关）：只断言不拒绝。
            'ISO639-1 短码不是语言形状' => ['path' => '/en/blog/x', 'expectLanguage' => null],

            // ---- 双前缀（两种顺序）----
            '货币+语言合法' => ['path' => '/CNY/fr_FR/blog/x', 'expectCurrency' => 'CNY', 'expectLanguage' => 'fr_FR'],
            '语言+货币合法（反序）' => ['path' => '/fr_FR/CNY/blog/x', 'expectCurrency' => 'CNY', 'expectLanguage' => 'fr_FR'],
            '货币合法+语言非法 enforce' => ['path' => '/CNY/xx_YY/blog/x', 'expect404' => true],
            '货币非法+语言合法 enforce' => ['path' => '/ABC/fr_FR/blog/x', 'expect404' => true],
            '双前缀皆非法 enforce' => ['path' => '/ABC/xx_YY/blog/x', 'expect404' => true],
            '双前缀皆非法反序 enforce' => ['path' => '/xx_YY/ABC/blog/x', 'expect404' => true],
            '货币合法+三段式语言' => ['path' => '/CNY/zh_Hant_TW/blog/x', 'expectCurrency' => 'CNY', 'expectLanguage' => null],

            // ---- 静态文件 ----
            // 静态文件跳过 404 门禁，但 rejected flag 在判定阶段已记录（既有语义）。
            '静态文件不判定' => ['path' => '/ABC/blog/x', 'staticFile' => true, 'expectRejectedCurrency' => 'ABC'],

            // ---- 后台区域豁免 ----
            // 后台不做本地化白名单校验：路径货币原样进入 effective（既有行为，不在本矩阵锁定范围）。
            '后台区域不判定' => ['path' => $backendPath, 'area' => 'backend', 'expectCurrency' => null],

            // ---- 站点挂载（子路径安装）----
            '挂载+裸路径' => ['path' => '/shop/blog/x', 'mount' => '/shop'],
            '挂载+合法货币' => ['path' => '/shop/CNY/blog/x', 'mount' => '/shop', 'expectCurrency' => 'CNY'],
            '挂载+非法货币 enforce' => ['path' => '/shop/ABC/blog/x', 'mount' => '/shop', 'expect404' => true],
            '货币形状挂载段不得误杀' => ['path' => '/ABC/blog/x', 'mount' => '/ABC'],

            // ---- 复合范围挂载（网站+店铺+渠道组合）----
            '复合挂载 default 省略' => ['path' => '/shop/CNY/blog/x', 'scopeMount' => '/shop', 'expectCurrency' => 'CNY'],
            '复合挂载 default 显式写出' => [
                'path' => '/shop/default/default/CNY/blog/x',
                'scopeMount' => '/shop/default/default',
                'expectCurrency' => 'CNY',
            ],
            '复合挂载店铺渠道非默认' => [
                'path' => '/shop/retail/web/CNY/blog/x',
                'scopeMount' => '/shop/retail/web',
                'expectCurrency' => 'CNY',
            ],
            '复合挂载+非法货币 enforce' => [
                'path' => '/shop/retail/web/ABC/blog/x',
                'scopeMount' => '/shop/retail/web',
                'expect404' => true,
            ],
            '双挂载叠加（站点+复合）' => [
                'path' => '/shop/us/CNY/blog/x',
                'mount' => '/shop',
                'scopeMount' => '/shop/us',
                'expectCurrency' => 'CNY',
            ],
        ];

        $matrix = [];
        foreach ($cases as $label => $case) {
            $path = (string)($case['path'] ?? '/');
            $matrix[$label] = [$path, \array_replace($base, $case)];
        }

        return $matrix;
    }

    #[DataProvider('urlMatrix')]
    public function testUrlDetectionMatrix(string $path, array $case): void
    {
        $currencyMaps = new \ReflectionProperty(State::class, 'allowedCurrencyCodeMapsByScope');
        $languageMaps = new \ReflectionProperty(State::class, 'allowedLanguageCodeMapsByScope');
        $originalCurrency = $currencyMaps->getValue(null);
        $originalLanguage = $languageMaps->getValue(null);

        try {
            $method = new \ReflectionMethod(App::class, 'synchronizeParsedLocalization');
            $method->setAccessible(true);

            RequestContext::cleanup();
            Context::leave();
            Context::enter(self::baseContext($path, (string)$case['area']));
            RequestContext::init();

            $scope = $this->currentWebsiteScopeKey();
            $this->seedMap('allowedCurrencyCodeMapsByScope', $scope, \array_fill_keys((array)$case['currencies'], true));
            $this->seedMap('allowedLanguageCodeMapsByScope', $scope, \array_fill_keys((array)$case['languages'], true));

            WelineEnv::set('website.language', self::DEFAULT_LANGUAGE, 'matrix');
            WelineEnv::set('website.currency', self::DEFAULT_CURRENCY, 'matrix');
            WelineEnv::set('storefront_route_gate', (string)$case['mode'], 'matrix');
            WelineEnv::set('is_static_file', (bool)$case['staticFile'], 'matrix');
            RequestContext::set('route.website_path_prefix', (string)$case['mount']);
            RequestContext::set('route.scope_path_prefix', (string)$case['scopeMount']);

            $parse = [
                'currency' => self::DEFAULT_CURRENCY,
                'language' => self::DEFAULT_LANGUAGE,
                'area' => (string)$case['area'],
                'server' => [
                    'WELINE_USER_CURRENCY' => self::DEFAULT_CURRENCY,
                    'WELINE_USER_LANG' => self::DEFAULT_LANGUAGE,
                    'WELINE_WEBSITE_LANGUAGE' => self::DEFAULT_LANGUAGE,
                    'WELINE_WEBSITE_CURRENCY' => self::DEFAULT_CURRENCY,
                ],
            ];

            $threw = false;
            try {
                $method->invokeArgs(new App(), [&$parse, $path]);
            } catch (NoRouterException) {
                $threw = true;
            }

            self::assertSame(
                (bool)$case['expect404'],
                $threw,
                "路径 {$path} 的 404 期望不符"
            );
            if (!$threw) {
                if ($case['expectCurrency'] !== null) {
                    self::assertSame(
                        (string)$case['expectCurrency'],
                        (string)($parse['currency'] ?? ''),
                        "路径 {$path} 的最终 currency 不符"
                    );
                }
                if ($case['expectLanguage'] !== null) {
                    self::assertSame(
                        (string)$case['expectLanguage'],
                        (string)($parse['language'] ?? ''),
                        "路径 {$path} 的最终 language 不符"
                    );
                }
                self::assertSame(
                    (string)$case['expectRejectedCurrency'],
                    (string)RequestContext::get('route.rejected_path_currency', ''),
                    "路径 {$path} 的 rejected currency flag 不符"
                );
                self::assertSame(
                    (string)$case['expectRejectedLanguage'],
                    (string)RequestContext::get('route.rejected_path_language', ''),
                    "路径 {$path} 的 rejected language flag 不符"
                );
            }
        } finally {
            WelineEnv::set('storefront_route_gate', 'enforce', 'matrix cleanup');
            WelineEnv::set('is_static_file', false, 'matrix cleanup');
            RequestContext::set('route.website_path_prefix', '');
            RequestContext::set('route.scope_path_prefix', '');
            $currencyMaps->setValue(null, $originalCurrency);
            $languageMaps->setValue(null, $originalLanguage);
        }
    }

    private function seedMap(string $property, string $scope, array $map): void
    {
        $prop = new \ReflectionProperty(State::class, $property);
        $maps = $prop->getValue(null);
        if (!\is_array($maps)) {
            $maps = [];
        }
        $maps[$scope] = $map;
        $prop->setValue(null, $maps);
    }

    private function currentWebsiteScopeKey(): string
    {
        $method = new \ReflectionMethod(State::class, 'currentWebsiteScopeKey');
        $method->setAccessible(true);

        return (string)$method->invoke(null);
    }
}
