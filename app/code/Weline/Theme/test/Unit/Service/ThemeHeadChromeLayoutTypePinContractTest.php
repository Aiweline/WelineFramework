<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-06 收口契约（2026-11-27）：chrome overlay 的 layoutType 解析必须优先消费
 * RequestContext 固化身份钉（theme.current_layout_name），再回落 Template/URI。
 *
 * 背景：Template 数据三键由 ControllerFetchFileBefore 在整页 controller 管线写入；
 * widget/局部渲染链绕开该管线恒为空，URI 推断在 SSR/fragment 上下文不稳——实测
 * PDP/checkout/account 的 layouts.* 叶子恒不命中只发 common（裸奔/转化伤），
 * homepage 侥幸命中。SolidifiedControllerTemplateResolver 早在页面服务入口就把
 * {type}.{option} 钉进 RequestContext，overlay 解析此前却不读它——本契锁定死
 * 这条消费链不得回退。
 */
final class ThemeHeadChromeLayoutTypePinContractTest extends TestCase
{
    private function source(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeHeadChromeCssPack.php'
        );
    }

    public function testPinnedRequestContextConsultedBeforeTemplate(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function resolveLayoutType');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 3800);
        $pinPos = \strpos($body, 'REQUEST_LAYOUT_NAME_KEY');
        $tplPos = \strpos($body, 'ObjectManager::getInstance(Template::class)');
        self::assertNotFalse($pinPos, 'RequestContext pin lookup missing');
        self::assertNotFalse($tplPos, 'Template fallback missing');
        // 钉必须先于 Template：局部渲染链里 Template 恒空，钉是唯一事实源。
        self::assertLessThan($tplPos, $pinPos);
    }

    public function testPinConsumedAsFullTypeOptionString(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function resolveLayoutType');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 3800);
        // 钉值必须整串返回（type.option），不得拆点——overlayLayoutLookupKeys 本就按
        // 精确→点基→路径前缀分解，拆串会丢掉 layouts 里 type.option 精确键的命中档。
        self::assertStringContainsString('return $pinned;', $body);
        self::assertStringNotContainsString("explode('.', \$pinned", $body);
    }

    public function testExplicitOptionStillWinsOverPin(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function resolveLayoutType');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 3800);
        // options['layout_type'] 显式传入必须保持最高优先级（编辑器/预览/测试钉桩依赖）。
        $optPos = \strpos($body, "\$options['layout_type']");
        $pinPos = \strpos($body, 'REQUEST_LAYOUT_NAME_KEY');
        self::assertNotFalse($optPos);
        self::assertNotFalse($pinPos);
        self::assertLessThan($pinPos, $optPos);
    }
}
