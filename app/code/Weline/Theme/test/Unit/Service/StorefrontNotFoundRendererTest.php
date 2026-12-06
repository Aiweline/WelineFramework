<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\StorefrontNotFoundRenderer;

/**
 * Storefront 404 theme renderer (render pipeline + dictionary stripping).
 */
final class StorefrontNotFoundRendererTest extends TestCase
{
    public function testStripEmptiesWidgetTranslationsObject(): void
    {
        $html = <<<'HTML'
        <script>
        var customerServiceConfig = {
            storefrontLocale: "el_GR",
            widgetTranslations: {"zh_Hans_CN":{"客服服务":"客服服务"},"en_US":{"客服服务":"Customer Service"},"el_GR":{"客服服务":"Customer Service"}},
            other: true
        };
        </script>
        HTML;
        $stripped = StorefrontNotFoundRenderer::stripClientTranslationDictionaries($html);
        self::assertStringContainsString('widgetTranslations: {}', $stripped);
        self::assertStringNotContainsString('"en_US"', $stripped);
        self::assertStringContainsString('storefrontLocale: "el_GR"', $stripped);
        self::assertStringContainsString('other: true', $stripped);
    }

    public function testStripHandlesEscapedQuotesInsideDictionary(): void
    {
        $html = 'widgetTranslations: {"fr_FR":{"显示模式":"Mode d\u0027affichage","x":"a\"b"}}, done';
        $stripped = StorefrontNotFoundRenderer::stripClientTranslationDictionaries($html);
        self::assertSame('widgetTranslations: {}, done', $stripped);
    }

    public function testStripIsNoopWithoutWidgetTranslations(): void
    {
        $html = '<html><body>404</body></html>';
        self::assertSame($html, StorefrontNotFoundRenderer::stripClientTranslationDictionaries($html));
    }

    public function testRendererSourceKeepsThemeAwareRenderPipeline(): void
    {
        $src = $this->rendererSource();
        // Design-theme inheritance must go through theme-aware fetchHtml, never module force.
        self::assertStringContainsString('fetchHtml(', $src);
        self::assertStringNotContainsString('fetchModuleThemeHtml(', $src);
        self::assertStringContainsString('ThemeApplicationContextProducer', $src);
        self::assertStringContainsString('installWebsiteThemeApplication', $src);
        // Same finalizer + publish-time markers as the retired static generator.
        self::assertStringContainsString('StorefrontFloatLayerHost::ensureInHtml', $src);
        self::assertStringContainsString('StaticErrorPagePublisher::CTX_PUBLISHING', $src);
    }

    /**
     * D-FW-15c（2026-11-28 生产实证）：退化输出永不可进 per-locale FPC。
     * 一次 DB 抖动把 4KB 兜底壳烘成永久叶，就是「翻译/主题正确却全站服务
     * 错壳」的生产形态。契约：渲染失败路径必须返回空串（→ ErrorPageRenderer
     * 服务通用壳且不写缓存），源码任何位置不得再把 fallbackShell 作为渲染
     * 结果返回；no-theme / 空模板两个退化分支必须走异常通道进同一处理。
     */
    public function testDegradedOutputNeverReachesCacheContract(): void
    {
        $src = $this->rendererSource();

        // 失败兜底必须返回空串（观察者据此不写 html → 不 publish）。
        self::assertMatchesRegularExpression(
            '/falling back to uncached generic shell[\s\S]{0,400}?return \'\';/s',
            $src,
        );
        // 两个退化分支必须 throw（进入外层「服务通用壳但不写缓存」通道）。
        self::assertStringContainsString("storefront_not_found_theme_unresolvable", $src);
        self::assertStringContainsString("storefront_not_found_template_empty", $src);
        // fallbackShellHtml 作为渲染产物的旧通道必须整体移除——不允许任何
        // 「渲染出壳并当成功」的回魂路径存在。
        self::assertStringNotContainsString('fallbackShellHtml', $src);
    }

    /**
     * D-FW-15c：静默 catch 是事故放大器。三个关键失败点必须有取证日志：
     * 渲染主 catch、application 重建 catch、隔离上下文重置 catch。
     */
    public function testFailurePathsAreLoggedContract(): void
    {
        $src = $this->rendererSource();

        self::assertStringContainsString('function logRenderWarning(', $src);
        self::assertStringContainsString("'theme_not_found_render'", $src);
        self::assertStringContainsString('themed render failed', $src);
        self::assertStringContainsString('theme application rebuild failed', $src);
        self::assertStringContainsString('isolated context reset partially failed', $src);
        // 日志通道自身绝不能成为故障面：发射本体整体 try/catch。
        self::assertMatchesRegularExpression(
            '/function logRenderWarning\([^)]*\)[^{]*\{[\s\S]{0,200}?try \{/s',
            $src,
        );
    }

    /**
     * D-FW-15c：原 runtime application 必须在键移除前捕获，且重建失败时
     * 经 restoreOriginalApplication 装回（旧回落 current() 恒 null = 没有回落）。
     */
    public function testOriginalApplicationCaptureAndRestoreContract(): void
    {
        $src = $this->rendererSource();

        // 捕获必须发生在三个键移除之前——用位置关系锁定顺序。
        $capturePos = \strpos($src, 'ThemeApplicationContext::current(PreviewContextService::AREA_FRONTEND)');
        $removePos = \strpos($src, "ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.runtime'");
        self::assertNotFalse($capturePos);
        self::assertNotFalse($removePos);
        self::assertLessThan(
            $removePos,
            $capturePos,
            'original application capture must precede the key removal',
        );
        // 捕获结果必须传入渲染页与重建函数。
        self::assertStringContainsString('renderThemedNotFoundPage($websiteId, $websiteCode, $websiteUrl, $originalApplication)', $src);
        self::assertStringContainsString('installWebsiteThemeApplication($identity, $websiteId, $originalApplication)', $src);
        // 恢复通道存在且绕开 install() 的 already_fixed 守卫（直接 RequestContext::set）。
        self::assertStringContainsString('function restoreOriginalApplication(', $src);
        $restoreBody = \substr($src, (int)\strpos($src, 'function restoreOriginalApplication'));
        $restoreBody = \substr($restoreBody, 0, (int)(\strpos($restoreBody, "\n    }\n") ?: 900));
        self::assertStringContainsString('RequestContext::set(', $restoreBody);
        self::assertStringNotContainsString('->install(', $restoreBody);
    }

    /**
     * D-FW-15d（2026-11-29 生产实证）：resetWelineVars 把 route.language 重置
     * 为框架默认 zh、route.currency 重置为 CNY。D-FW-15 只修了显示管线
     * （getLangLocal 认 override），catalog overlay/价格数据管线读的
     * RequestContext::getWelineUserLang()/getWelineUserCurrency() 不认 override——
     * de_DE 404 推荐卡商品名中文、价格 ￥2150 而非 $320。契约：reset 之后、
     * 主题渲染之前必须把目标 lang 与网站默认货币重钉回 RequestContext，
     * 与 peer warmer 族（StorefrontChromeLocaleCacheWarmer）同一 idiom。
     */
    public function testLangCurrencyRepinAfterResetContract(): void
    {
        $src = $this->rendererSource();

        $resetPos = \strpos($src, 'RequestContext::resetWelineVars()');
        $repinPos = \strpos($src, 'RequestContext::setWelineUserLang($lang)');
        $renderPos = \strpos($src, 'renderThemedNotFoundPage($websiteId');
        self::assertNotFalse($resetPos);
        self::assertNotFalse($repinPos);
        self::assertNotFalse($renderPos);
        self::assertLessThan(
            $repinPos,
            $resetPos,
            'lang re-pin must come after resetWelineVars (reset would wipe it)',
        );
        self::assertLessThan(
            $renderPos,
            $repinPos,
            'lang re-pin must land before the themed render builds widget data',
        );
        // 货币同陷：CNY 残留必须以网站默认货币覆盖（与无前缀正常访客同口径）。
        self::assertStringContainsString('resolveWebsiteDefaultCurrency', $src);
        self::assertStringContainsString('RequestContext::setWelineUserCurrency', $src);
    }

    private function rendererSource(): string
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $path = (string)\BP . '/app/code/Weline/Theme/Service/StorefrontNotFoundRenderer.php';
        self::assertFileExists($path);

        return (string)\file_get_contents($path);
    }
}
