<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\View;

use PHPUnit\Framework\TestCase;

/**
 * 迷你购物车异步挂载契约：
 * 页面 SSR 只出挂载点，抽屉壳由带版本号的片段端点异步取回，并按版本号缓存在浏览器本地。
 */
final class MiniCartAsyncShellContractTest extends TestCase
{
    private function templateSource(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/view/theme/frontend/widgets/header/mini-cart-icon/default.phtml'
        );
    }

    private function jsSource(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/view/statics/js/widgets/mini-cart-icon.js'
        );
    }

    public function testTemplateGatesDrawerBehindShellMode(): void
    {
        $src = $this->templateSource();
        self::assertStringContainsString('$shellMode = (bool)($this->getData(\'shell_mode\') ?? false);', $src);
        self::assertStringContainsString('data-mini-cart-shell-host', $src);
        self::assertStringContainsString('data-mini-cart-shell-version', $src);
        // 抽屉标记必须整体位于 shell_mode 分支内：页面模式不得下发。
        $shellPos = \strpos($src, 'if ($shellMode) {');
        $drawerPos = \strpos($src, 'id="mini-cart-drawer"');
        $returnPos = \strpos($src, 'return;', $shellPos === false ? 0 : $shellPos);
        self::assertNotFalse($shellPos);
        self::assertNotFalse($drawerPos);
        self::assertNotFalse($returnPos);
        self::assertLessThan($drawerPos, $shellPos);
        self::assertLessThan($returnPos, $drawerPos);
    }

    public function testScriptMountsShellByVersionedLocalCache(): void
    {
        $js = $this->jsSource();
        // v3：v1 无语言前缀毒键 + v2 空网站段 scope 退化（与 v1 同形跨站共享）两代污染一次性失效。
        self::assertStringContainsString("var shellCachePrefix = 'weline.mini-cart.shell.v3:';", $js);
        // scope 必须兜底 host：website id 在前台配置三个层级都可能不下发（实测），
        // 退化成空段就会与历史毒化键同形。
        self::assertStringContainsString('window.location && window.location.host', $js);
        self::assertStringContainsString('function mountShell(root)', $js);
        self::assertStringContainsString("var base = '/theme/frontend/widget/shell';", $js);
        self::assertStringContainsString('data-mini-cart-shell-version', $js);
        // 本地命中直接挂载，不再请求空壳。
        self::assertStringContainsString('var cached = readShellCache(key);', $js);
        self::assertStringContainsString('if (cached && applyShellHtml(host, cached)) {', $js);
        // 版本变化清理旧键。
        self::assertStringContainsString('pruneShellCache(scope, key);', $js);
        // 壳未挂载时先取壳再开抽屉。
        self::assertStringContainsString('data-mini-cart-shell-pending', $js);
    }

    /**
     * 语言前缀契约：壳按请求路径语言渲染，无语言前缀的请求一律出默认语言壳。
     * 端点必须由 SSR 经 w_url 下发（与 FragmentRegionProvider::localizedEndpoint 同链），
     * js 首选读挂载点属性；window.Weline.Url.resolve 在前台不存在，不得再依赖它。
     */
    public function testShellEndpointCarriesLocalePrefix(): void
    {
        $src = $this->templateSource();
        self::assertStringContainsString("w_url('/theme/frontend/widget/shell')", $src);
        self::assertStringContainsString('data-mini-cart-shell-endpoint', $src);

        $js = $this->jsSource();
        self::assertStringContainsString("data-mini-cart-shell-endpoint", $js);
        self::assertStringContainsString('function shellEndpointUrl(root, version)', $js);
        self::assertStringContainsString('shellEndpointUrl(root, version)', $js);
        // 前台不存在该 API：禁止回到「调用 Weline.Url.resolve 解析端点」这条死路
        //（注释里可以提及它作为历史教训，但不得再出现调用形态）。
        self::assertStringNotContainsString('window.Weline.Url.resolve(', $js);
    }

    /**
     * 默认部件也必须「点击才水合」：启动阶段只绑徽标/摘要，不得预取抽屉壳，
     * 否则水合后的壳会在首屏参与文档流（2026-11-03 实拍复现）。
     */
    public function testBootDoesNotHydrateShellBeforeInteraction(): void
    {
        $js = $this->jsSource();
        $bootStart = \strpos($js, 'function bootMiniCartRoots(options)');
        self::assertNotFalse($bootStart);
        $bootEnd = \strpos($js, 'function observeMiniCartRoots()', $bootStart);
        self::assertNotFalse($bootEnd);
        $boot = \substr($js, $bootStart, $bootEnd - $bootStart);
        self::assertStringNotContainsString('mountShell(root)', $boot, 'boot 阶段禁止预水合抽屉壳');
        // 声明式展开：任意部件声明 data-mini-cart-open 即可展开。
        self::assertStringContainsString("var openRequestAttr = 'data-mini-cart-open';", $js);
        self::assertStringContainsString('function bindDeclarativeOpen()', $js);
        self::assertStringContainsString('bindDeclarativeOpen();', $js);
        self::assertStringContainsString('flushQueuedDeclarativeOpen();', $js);
        self::assertStringContainsString('function flushQueuedDeclarativeOpen()', $js);
    }

    public function testDefaultWidgetDeclaresDeclarativeOpen(): void
    {
        $src = $this->templateSource();
        self::assertStringContainsString('data-mini-cart-open="toggle"', $src);
        self::assertStringNotContainsString('data-mini-cart-trigger', $src);
        self::assertStringContainsString('mini-cart-open-bridge.phtml', $src);
        $bridge = (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/view/theme/frontend/partials/mini-cart-open-bridge.phtml'
        );
        self::assertStringContainsString('data-weline-mini-cart-open-bridge="1"', $bridge);
        self::assertStringContainsString('__welineMiniCartOpenQueue', $bridge);
        self::assertStringContainsString("data-mini-cart-open-bound", $bridge);
    }

    public function testShellEndpointOnlyServesWhitelistedNeutralWidget(): void
    {
        $src = (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Controller/Frontend/Widget/Shell.php'
        );
        self::assertStringContainsString("'mini-cart-icon' => ['Weline_Theme', 'header']", $src);
        self::assertStringContainsString("'shell_mode' => true", $src);
        // 片段走 JSON（{html: …}）：PC 前台 HTML 文档响应会被 CSP/开发面板等文档级注入装饰。
        self::assertStringContainsString('application/json; charset=utf-8', $src);
        self::assertStringContainsString("['html' => \$html]", $src);
        self::assertStringNotContainsString('cart_summary', $src);
    }
}
