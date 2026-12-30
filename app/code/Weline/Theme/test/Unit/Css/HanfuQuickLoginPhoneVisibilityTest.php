<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Css;

use PHPUnit\Framework\TestCase;

/**
 * 店面悬浮层可见性契约（2026-12-25 根治裁决更新）：
 * 已开启的 base 悬浮部件（社媒 / 快捷登录 / App 下载 / 客服 / 音乐 / 分销）在手机与桌面
 * 一律由框架 storefront-float-layer 槽位渲染；空槽由框架按 slotHasDockableContent /
 * :not(:has(*)) 自判空隐藏，用户收起由框架边缘 dock（localStorage 持久化）负责。
 * 主题 CSS 禁止再按视口宽度或 pointer:coarse 用 display:none!important 一刀切 park 槽位或部件。
 * 根因史：多份皮肤文件与 critical addendum 叠加 park（commerce/mobile-viewport/modern-mall/
 * float-anchors/addendum），曾导致社媒、App 下载在手机全灭、桌面部分被藏，客服在手机上连按钮都消失。
 */
final class HanfuQuickLoginPhoneVisibilityTest extends TestCase
{
    private function appPath(string $rel): string
    {
        return \dirname(__DIR__, 6) . '/' . $rel;
    }

    private function readThemeCss(string $file): string
    {
        $css = (string)\file_get_contents(
            $this->appPath('design/Weline/hanfu/frontend/assets/css/' . $file)
        );
        if ($css === '') {
            self::markTestSkipped('本机无 hanfu 设计主题（/app/design 不入 Framework Git）');
        }
        return (string)\preg_replace('#/\*.*?\*/#s', '', $css);
    }

    public function testThemeCssDoesNotParkFloatSlotsOrWidgetsOnPhone(): void
    {
        $commerce = $this->readThemeCss('hanfu-commerce.css');
        self::assertStringNotContainsString(
            ':not(.w-storefront-float-layer__slot--middle-start)',
            $commerce,
            'commerce 不得再按布局一刀切隐藏非社媒浮层槽（会把客服/App/音乐/分销整槽隐藏）'
        );
        self::assertDoesNotMatchRegularExpression(
            '/body\.hanfu-atelier\s*:is\(\s*#w-storefront-float-layer\s+\.w-storefront-float-layer__slot\s*,/',
            $commerce,
            'commerce 不得保留触屏全槽位 display:none 兜底 park'
        );

        $mobile = $this->readThemeCss('hanfu-mobile-viewport.css');
        self::assertDoesNotMatchRegularExpression(
            '/\.w-social-float[^{}]*\{[^}]*display\s*:\s*none\s*!important/s',
            $mobile,
            '窄屏不得用 !important 强杀左侧社媒浮条'
        );

        $mall = $this->readThemeCss('hanfu-modern-mall.css');
        self::assertDoesNotMatchRegularExpression(
            '/(?:\.w-social-float|\.weline-app-download|\.affiliate-float-widget)[^{}]*\{[^}]*display\s*:\s*none/s',
            $mall,
            'modern-mall 不得硬杀社媒/App/分销悬浮部件'
        );
    }

    public function testStartSlotAppDownloadAndMusicAreNotMutuallyHiddenOnPhone(): void
    {
        $anchors = $this->readThemeCss('hanfu-float-anchors.css');
        self::assertStringNotContainsString(
            'hanfu-store-music-phone-exception',
            $anchors,
            'start 槽不再 park，音乐与 App 下载应同槽纵向堆叠正常显示'
        );
        self::assertDoesNotMatchRegularExpression(
            '/data-float-edge-body\s*>\s*:not\([^)]*w-store-music[^)]*\)[^{]*\{[^}]*display\s*:\s*none/s',
            $anchors,
            '不得停靠 start 槽内非音乐子节点导致 App 下载消失'
        );
    }

    public function testCriticalAddendumDoesNotHideFloatSlotsOrBlockChatWindowOpen(): void
    {
        $addendum = (string)\file_get_contents(
            $this->appPath('design/Weline/hanfu/frontend/assets/css/layout-critical-addendum.css')
        );
        if ($addendum === '') {
            self::markTestSkipped('本机无 hanfu 设计主题');
        }
        self::assertDoesNotMatchRegularExpression(
            '/\.w-storefront-float-layer__slot[^{}]*\{[^}]*display\s*:\s*none/s',
            $addendum,
            'critical 不得隐藏任何浮层槽（曾把手机上包括客服在内的所有槽位隐藏）'
        );
        self::assertDoesNotMatchRegularExpression(
            '/\.cs-float-hidden\s*\{\s*display\s*:\s*none\s*!important/s',
            $addendum,
            'cs-float-hidden 禁止加 !important：客服打开聊天窗靠内联 style.display=flex，会被 !important 永久压住'
        );
        self::assertStringNotContainsString(
            '2147482900',
            $addendum,
            '浮层层级必须使用框架契约 z-index:1000，不得抬到模态与同意条之上'
        );
    }

    public function testCriticalSkinConflictGateStillClean(): void
    {
        $doc = \dirname(__DIR__, 6);
        $s13 = (new \Weline\Theme\Service\Spec\ThemeCriticalSkinConflict())->collect(
            $doc . '/app/design/Weline/hanfu',
            'frontend'
        );
        self::assertCount(0, $s13, 'S13 critical/skin 冲突门禁必须为 0');
    }

    /**
     * 2026-12-28 回归：hanfu-modern-mall.css 曾以「去掉双关闭小 ×」为由写两条 dismiss{display:none(!important)}，
     * 直接切断槽位贴边收起 × → is-edge-collapsed → recall 唤出整条闭环。用户收起是 12-25 既定契约，必须锁死。
     * Marker: storefront-float-edge-chrome-skin-no-kill-v1
     */
    public function testHanfuSkinKeepsEdgeDismissRecallAndDockLoadContract(): void
    {
        foreach (['hanfu-modern-mall.css', 'hanfu-float-anchors.css', 'layout-critical-addendum.css'] as $file) {
            $css = $this->readThemeCss($file);
            \preg_match_all('/([^{}]+)\{([^{}]*)\}/s', $css, $blocks, \PREG_SET_ORDER);
            foreach ($blocks as $block) {
                $selector = (string)\preg_replace('/\s+/', ' ', \trim($block[1]));
                $body = $block[2];
                if (!\preg_match('/w-storefront-float-edge__(?:dismiss|recall)\b|data-float-edge-(?:dismiss|recall)\b/', $selector)) {
                    continue;
                }
                if (!\str_contains($selector, '[hidden]')) {
                    self::assertDoesNotMatchRegularExpression(
                        '/display\s*:\s*none\b/',
                        $body,
                        $file . ' 选择器 ' . $selector . ' 不得 display:none 强藏边缘 chrome'
                    );
                }
                if (!\str_contains($selector, 'is-edge-collapsed')) {
                    self::assertDoesNotMatchRegularExpression(
                        '/visibility\s*:\s*hidden\b/',
                        $body,
                        $file . ' 选择器 ' . $selector . ' 不得 visibility:hidden 强藏边缘 chrome'
                    );
                }
            }
        }

        $footer = (string)\file_get_contents(
            $this->appPath('design/Weline/hanfu/frontend/partials/footer/default.phtml')
        );
        self::assertMatchesRegularExpression(
            '/id="w-storefront-float-layer"[^>]*data-weline-load="storefrontFloatLayer"/s',
            $footer,
            'hanfu 浮层宿主必须挂 storefrontFloatLayer 模块加载声明'
        );
        foreach (['start' => 'left', 'end' => 'right', 'side' => 'right', 'middle-start' => 'left'] as $slot => $dock) {
            self::assertMatchesRegularExpression(
                '/id="storefront-float-' . $slot . '"[^>]*data-float-dock="' . $dock . '"/',
                $footer,
                '关键浮层槽 ' . $slot . ' 必须保留贴边方向 data-float-dock=' . $dock
            );
        }

        $contract = (string)\file_get_contents(
            $this->appPath('code/Weline/Theme/doc/店面浮动层贴边收起契约.md')
        );
        self::assertStringContainsString('storefront-float-edge-chrome-skin-no-kill-v1', $contract);
        self::assertStringContainsString('theme_edit_preserve_existing_functionality', $contract);
    }
}
