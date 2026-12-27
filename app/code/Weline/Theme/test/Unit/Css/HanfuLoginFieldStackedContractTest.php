<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Css;

use PHPUnit\Framework\TestCase;

/**
 * 登录页堆叠标签契约（占位符可见性防回归）：
 * 默认 Theme `field.css` 对未声明 `data-label-layout="stacked"` 的 `.w-field:has(> .w-field__label)`
 * 默认执行浮动标签（空值未聚焦时 opacity:0 隐藏原生 placeholder）。
 * 汉服登录覆盖模板标签渲染在输入框上方，必须显式声明 stacked（与默认模块模板一致），
 * 否则浅底白输入框里的 placeholder 被默认 Theme 浮动规则透明化（用户实测看不见占位符）。
 */
final class HanfuLoginFieldStackedContractTest extends TestCase
{
    public function testLoginOverrideFieldsDeclareStackedLabelLayout(): void
    {
        $path = \dirname(__DIR__, 7)
            . '/app/design/Weline/hanfu/Weline_Customer/templates/frontend/account/login.phtml';
        self::assertFileExists($path);
        $src = (string)\file_get_contents($path);

        foreach (['username', 'password'] as $id) {
            self::assertMatchesRegularExpression(
                '/<div class="w-field[^"]*" data-label-layout="stacked">\s*<label class="w-field__label" for="' . $id . '">/',
                $src,
                '登录字段 ' . $id . ' 必须声明 data-label-layout="stacked" 以保留原生 placeholder'
            );
        }
        // 字段色对比契约：浅底深字与 placeholder 在 stack 模式下使用默认 Theme 的 --weline-theme-text-subtle（≥4.5:1）
    }
}
