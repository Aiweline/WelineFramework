<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Ui;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 7) . '/app/bootstrap.php';

/**
 * 基础视觉与激活/对比度契约（规范：doc/设计系统/基础视觉规范.md）。
 *
 * 锁死 2026-12-25 线上病灶回归：outline 按钮 hover 只改背景不改文字 → 深紫底紫字不可见。
 */
final class ControlContrastContractTest extends TestCase
{
    private static function css(string $relative): string
    {
        return (string)file_get_contents(
            BP . 'app/code/Weline/Theme/view/ui/css/' . ltrim($relative, '/')
        );
    }

    public function testFrameworkWTokensAreBridgedInAppleTokens(): void
    {
        $tokens = self::css('tokens/apple.css');
        foreach ([
            '--w-color-primary:',
            '--w-color-danger:',
            '--w-color-danger-emphasis:',
            '--w-color-on-primary:',
            '--w-color-on-dark:',
            '--w-active-bg:',
            '--w-active-fg:',
            '--w-active-border:',
            '--w-active-solid-bg:',
            '--w-contrast-threshold:',
            '--w-control-height:',
            '--w-control-height-sm:',
        ] as $needle) {
            self::assertStringContainsString($needle, $tokens, "tokens/apple.css missing {$needle}");
        }
        self::assertStringContainsString('var(--weline-theme-primary)', $tokens);
        self::assertStringContainsString('[data-w-area="backend"]', $tokens);
    }

    public function testButtonBaseHoverActiveAlwaysPairBackgroundAndColor(): void
    {
        $css = self::css('components/button.css');
        foreach (['.w-button {', '.w-button:hover {', '.w-button:active {'] as $selector) {
            self::assertStringContainsString($selector, $css);
        }
        self::assertMatchesRegularExpression(
            '/\.w-button\s*\{[^}]*background-color:\s*var\(--w-btn-bg\)[^}]*\}/s',
            $css
        );
        // 简写声明顺序：background-color 与 color 同块成对
        foreach (['.w-button' => '--w-btn-bg', '.w-button:hover' => '--w-btn-hover-bg', '.w-button:active' => '--w-btn-active-bg'] as $rule => $bgVar) {
            if (preg_match('/' . preg_quote($rule, '/') . '\s*\{([^}]*)\}/s', self::css('components/button.css'), $m)) {
                $body = $m[1];
                self::assertStringContainsString('background-color: var(' . $bgVar . ')', $body, "{$rule} must set its paired background-color.");
                self::assertMatchesRegularExpression('/color:\s*var\(--w-btn-[a-z-]*fg/', $body, "{$rule} must set its paired foreground color.");
            } else {
                self::fail("Missing rule {$rule}");
            }
        }

        // hover 文字槽位必须用 --w-btn-hover-fg（缺省回退按 hover 底色自动对比），绝不能直接复用普通态 --w-btn-fg
        self::assertStringNotContainsString('color: var(--w-btn-fg);', substr($css, strpos($css, '.w-button:hover {'), 400));
    }

    public function testButtonClassModifiersAndDataAttributesBothSupported(): void
    {
        $css = self::css('components/button.css');
        foreach ([
            '.w-button--outline', '.w-button--soft', '.w-button--ghost', '.w-button--link',
            '.w-button--primary', '.w-button--secondary', '.w-button--danger', '.w-button--success',
            '.w-button--warning', '.w-button--info', '.w-button--neutral',
            '.w-button--sm', '.w-button--md', '.w-button--lg', '.w-button--xs',
        ] as $classNeedle) {
            self::assertStringContainsString($classNeedle, $css, "Missing class modifier {$classNeedle}");
        }
        self::assertStringContainsString('[data-surface="inverse"]', $css);
        self::assertStringContainsString('--w-color-on-dark', $css);
        self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|\brgba?\(|\bhsla?\(/', $css);
        self::assertStringNotContainsString('!important', $css);
    }

    public function testFoundationLegacyButtonRulesNeverLeaveUnpairedHoverBackground(): void
    {
        $foundation = self::css('foundation.css');
        preg_match_all('/\.w-button[^{]*:hover\s*\{([^}]*)\}/', $foundation, $matches, PREG_SET_ORDER);
        self::assertNotEmpty($matches);
        foreach ($matches as $m) {
            if (str_contains($m[1], 'background')) {
                self::assertMatchesRegularExpression('/(^|;)\s*color\s*:/', $m[1], "Unpaired hover background in foundation.css: {$m[0]}");
            }
        }
    }

    public function testBadgeUsesEmphasisTextAndClassModifiers(): void
    {
        $feedback = self::css('components/feedback.css');
        self::assertStringContainsString('.w-badge--success', $feedback);
        self::assertStringContainsString('color: var(--w-color-success-emphasis)', $feedback);
        self::assertStringNotContainsString('!important', $feedback);
    }

    public function testWTextFollowsSurfaceForegroundTokensInUtilitiesLayer(): void
    {
        $critical = self::css('critical-utilities.css');
        self::assertStringContainsString('.w-text { color: var(--w-surface-fg, var(--weline-theme-text)); }', $critical);
        self::assertStringContainsString('var(--w-surface-fg-muted, var(--weline-theme-text-muted))', $critical);
    }

    public function testBuilderButtonComponentHasNoParallelButtonSkin(): void
    {
        $component = (string)file_get_contents(
            BP . 'app/code/Weline/Theme/view/theme/frontend/components/button.phtml'
        );
        self::assertStringContainsString("'w-button w-builder-button'", $component);
        self::assertStringNotContainsString('--wc-button-bg', $component);
        self::assertStringNotContainsString("'w-btn", $component);
        // 通用组件内嵌 style 只放外层布局，不得自定义按钮 :hover 皮肤
        self::assertDoesNotMatchRegularExpression('/\.w-btn\b|:hover\s*\{[^}]*background/s', $component);

        $themeCss = (string)file_get_contents(BP . 'app/code/Weline/Theme/view/theme/frontend/assets/css/theme.css');
        self::assertStringNotContainsString("\n.w-btn,", $themeCss);
        self::assertStringNotContainsString("\n.w-button:hover,", $themeCss);
    }

    public function testCompiledFoundationCarriesNewContrastTokens(): void
    {
        $compiled = (string)file_get_contents(BP . 'app/code/Weline/Theme/view/statics/ui/weline-foundation.css');
        self::assertStringContainsString('--w-contrast-threshold:', $compiled, 'Run resource:compile welineUi before testing.');
        self::assertStringContainsString('--w-btn-hover-bg', $compiled);
        self::assertStringContainsString('.w-button--outline', $compiled);
    }
}
