<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\SlotRendererService;

/**
 * D-FW-B 快速路径等价契约（2026-11-28）：recoverUnavailableWidgetsFastPath 的字符串级
 * 提取必须与 DOMDocument 祖先遍历在紧耦合结构上产生同一组记录；非紧耦合结构必须
 * 落回 needsDomScan=true（慢路径兜底），不得静默丢诊断。
 *
 * 背景：旧实现对含 widget-unavailable-tip 的页面做整页 DOMDocument 解析
 * （700KB 页面 30~80ms，风暴期每 processSlots pass 重复支付）。快速路径只读
 * tip 前 2KB 窗口。本测试用反射调私有方法做数组级等价对照——比行为级 harness
 * （pass()/ObjectManager 依赖）更贴近风险面。
 */
final class RecoverUnavailableWidgetsFastPathEquivalenceTest extends TestCase
{
    private static function invokeFastPath(string $html): array
    {
        $ref = new \ReflectionClass(SlotRendererService::class);
        $instance = $ref->newInstanceWithoutConstructor();
        $method = $ref->getMethod('recoverUnavailableWidgetsFastPath');
        $method->setAccessible(true);

        return $method->invoke($instance, $html);
    }

    /** Reference implementation: the pre-change DOMDocument extraction, verbatim logic. */
    private static function domReference(string $html): array
    {
        $rows = [];
        $document = new \DOMDocument();
        $prev = \libxml_use_internal_errors(true);
        try {
            if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return [];
            }
            $xpath = new \DOMXPath($document);
            $tips = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " widget-unavailable-tip ")]');
            foreach ($tips ?: [] as $tip) {
                $wrapper = $tip->parentNode;
                while ($wrapper instanceof \DOMElement
                    && !\in_array('widget-wrapper', \preg_split('/\s+/', $wrapper->getAttribute('class')) ?: [], true)
                ) {
                    $wrapper = $wrapper->parentNode;
                }
                if (!$wrapper instanceof \DOMElement || $wrapper->getAttribute('data-unavailable') !== '1') {
                    continue;
                }
                $reason = \trim($tip->getAttribute('data-unavailable-reason'));
                $rows[] = [
                    'node_uid' => $wrapper->getAttribute('data-node-uid'),
                    'layout_id' => (int)$wrapper->getAttribute('data-layout-id'),
                    'slot_id' => $wrapper->getAttribute('data-slot-id'),
                    'widget_code' => $wrapper->getAttribute('data-widget-code'),
                    'widget_module' => $wrapper->getAttribute('data-widget-module'),
                    'reason' => $reason !== '' ? $reason : 'missing_template',
                ];
            }
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($prev);
        }

        return $rows;
    }

    private static function tightFixture(): string
    {
        return '<html><body>'
            . '<div class="page">' . \str_repeat('<p>filler</p>', 30)
            . '<div class="widget-wrapper" data-node-uid="abcdef0123456789abcdef0123456789" data-layout-id="7"'
            . ' data-slot-id="design-product-main" data-widget-code="product-info" data-widget-module="Weline_Product"'
            . ' data-widget-name="商品主信息" data-unavailable="1" data-editor-interactive="1">'
            . '<div class="widget-unavailable-tip" data-unavailable-reason="missing_template">部件 「商品主信息」 已不可用（定义/模板缺失）</div>'
            . '</div>'
            . '<div class="widget-wrapper" data-node-uid="0123456789abcdef0123456789abcdef" data-layout-id="7"'
            . ' data-slot-id="product-purchase-actions" data-widget-code="product-buy-now" data-widget-module="Weline_Checkout"'
            . ' data-widget-name="" data-unavailable="1">'
            . '<div class="widget-unavailable-tip" data-unavailable-reason="missing_module">模块缺失</div>'
            . '</div>'
            . \str_repeat('<div>tail</div>', 20)
            . '</div></body></html>';
    }

    public function testTightStructureMatchesDomExtractionExactly(): void
    {
        $html = self::tightFixture();
        [$recovered, $needsDomScan] = self::invokeFastPath($html);

        self::assertFalse($needsDomScan, 'tight structure must not fall back to DOM scan');
        self::assertCount(2, $recovered);

        $reference = self::domReference($html);
        self::assertCount(2, $reference);

        foreach ([0, 1] as $i) {
            [$widget, $reason] = $recovered[$i];
            self::assertSame($reference[$i]['node_uid'], (string)$widget['node_uid'], "row $i node_uid");
            self::assertSame($reference[$i]['layout_id'], (int)$widget['layout_id'], "row $i layout_id");
            self::assertSame($reference[$i]['slot_id'], (string)$widget['slot_id'], "row $i slot_id");
            self::assertSame($reference[$i]['widget_code'], (string)$widget['widget_code'], "row $i widget_code");
            self::assertSame($reference[$i]['widget_module'], (string)$widget['widget_module'], "row $i widget_module");
            self::assertSame($reference[$i]['reason'], $reason, "row $i reason");
        }
    }

    public function testNestedNonTightStructureFallsBackToDomScan(): void
    {
        // Intervening closed div between wrapper open and tip: fast path must refuse
        // and hand the tip to the DOM fallback instead of mis-attributing ancestry.
        $html = '<div class="widget-wrapper" data-node-uid="abcdef0123456789abcdef0123456789" data-unavailable="1"'
            . ' data-widget-code="product-info" data-widget-module="Weline_Product" data-slot-id="s" data-layout-id="1">'
            . '<div class="intermediate"><span>x</span></div>'
            . '<div class="widget-unavailable-tip" data-unavailable-reason="missing_template">tip</div>'
            . '</div>';
        [$recovered, $needsDomScan] = self::invokeFastPath($html);

        self::assertTrue($needsDomScan, 'non-tight structure must request the DOM fallback');
        self::assertSame([], $recovered, 'fast path must not half-extract non-tight structures');
    }

    public function testUnmarkedWrapperIsNotRecorded(): void
    {
        // wrapper without data-unavailable="1": DOM reference ignores it; fast path must too.
        $html = '<div class="widget-wrapper" data-node-uid="abcdef0123456789abcdef0123456789"'
            . ' data-widget-code="x" data-widget-module="M" data-slot-id="s" data-layout-id="1">'
            . '<div class="widget-unavailable-tip" data-unavailable-reason="missing_template">tip</div>'
            . '</div>';
        [$recovered, $needsDomScan] = self::invokeFastPath($html);

        self::assertSame([], self::domReference($html), 'fixture premise: DOM reference also ignores it');
        self::assertSame([], $recovered);
        self::assertTrue($needsDomScan, 'unmarked wrapper still triggers DOM scan for safety');
    }

    public function testTipTextIsExtractedBoundedAndReadable(): void
    {
        $html = self::tightFixture();
        [$recovered] = self::invokeFastPath($html);

        self::assertStringContainsString('已不可用', (string)$recovered[0][2]);
        self::assertStringNotContainsString('<', (string)$recovered[0][2], 'tip text must be tags-stripped');
        self::assertSame('模块缺失', (string)$recovered[1][2]);
    }
}
