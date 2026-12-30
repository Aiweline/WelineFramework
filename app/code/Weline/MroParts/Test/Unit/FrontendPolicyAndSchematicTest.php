<?php

declare(strict_types=1);

namespace Weline\MroParts\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\MroParts\Service\GlobalRegionPolicy;
use Weline\MroParts\Service\SealSchematicSvg;

final class FrontendPolicyAndSchematicTest extends TestCase
{
    public function testGlobalRegionPolicyMergesOnlyRequestedItems(): void
    {
        $base = [
            'enabled' => true,
            'regions' => ['body_end' => true],
            'items' => [
                'base.body_end.consent.01-banner' => true,
                'base.body_end.ops.04-store-music' => true,
            ],
            'config' => ['base.body_end.consent.01-banner' => ['foo' => 'bar']],
        ];
        $merged = GlobalRegionPolicy::mergeDisabledItems($base, [
            'base.body_end.ops.04-store-music',
            'base.body_end.ops.04-store-music',
            ' bad id with spaces ',
            123,
        ]);

        self::assertFalse($merged['items']['base.body_end.ops.04-store-music']);
        self::assertTrue($merged['items']['base.body_end.consent.01-banner']);
        self::assertTrue($merged['enabled']);
        self::assertSame(['foo' => 'bar'], $merged['config']['base.body_end.consent.01-banner']);
        self::assertSame($base, GlobalRegionPolicy::mergeDisabledItems($base, []));
        self::assertSame(
            ['a.b', 'c.d'],
            GlobalRegionPolicy::normalizeIds("a.b, c.d\na.b")
        );
    }

    public function testSchematicKindMappingAndSvgValidity(): void
    {
        self::assertSame('o_ring', SealSchematicSvg::normalizeKind('o_ring', ''));
        self::assertSame('Shaft Lip Seal', SealSchematicSvg::kindLabel('oil_seal'));
        self::assertSame('Seal Kit', SealSchematicSvg::kindLabel('seal_kit'));
        self::assertSame('O-Ring', SealSchematicSvg::kindLabel('', 'Hydraulic O-Ring Seal'));
        self::assertSame('238-6137', SealSchematicSvg::fileBaseForOem('238-6137'));
        self::assertSame('69352c1', SealSchematicSvg::fileBaseForOem('69352C1'));

        foreach (['o_ring', 'oil_seal', 'backup_ring', 'piston_ring', 'packing', 'foam_gasket', 'gasket', 'gasket_set', 'seal_kit', 'custom_service'] as $kind) {
            $svg = SealSchematicSvg::render($kind, 'Test ' . $kind);
            $doc = new \DOMDocument('1.0', 'UTF-8');
            $ok = @$doc->loadXML($svg);
            self::assertTrue($ok, "kind {$kind} 必须生成合法 XML/SVG");
            self::assertStringContainsString('Not to scale', $svg, '示意图必须标注非等比示意');
            self::assertDoesNotMatchRegularExpression('/\d+(\.\d+)?\s*(mm|cm|in)\b/', strip_tags($svg), '示意图不得编造毫米/英寸尺寸');
        }
    }

    public function testAllSchematicAssetsAndBrandLogoExistAndServeValidSvg(): void
    {
        $root = dirname(__DIR__, 2);
        $brand = $root . '/view/statics/images/brand/specparts-supply-logo.svg';
        self::assertFileExists($brand);
        $brandDoc = new \DOMDocument();
        self::assertTrue(@$brandDoc->loadXML((string)file_get_contents($brand)));

        $dir = $root . '/view/statics/images/parts';
        $files = glob($dir . '/*.svg') ?: [];
        self::assertGreaterThanOrEqual(21, count($files), '20 个公开件号 + 1 个兜底询价类型示意图齐备');
        foreach (['re29107', 're28790', '238-6137', '69352c1', '379571r1', 'r79779'] as $slug) {
            self::assertFileExists($dir . '/' . $slug . '.svg');
        }
    }

    public function testViewerJsAndTemplatesCarryTunedContracts(): void
    {
        $root = dirname(__DIR__, 2);
        $js = (string)file_get_contents($root . '/view/statics/js/mro-exploded-3d.js');
        self::assertStringContainsString('tuneModelMaterials', $js);
        self::assertStringContainsString('formatKindLabel', $js);
        self::assertStringContainsString('u.role === \'sub\'', $js);
        self::assertStringContainsString('Part Type: ', $js);
        self::assertStringNotContainsString("'Position: ' + escapeHtml(pos)", $js, '无位置号时不得输出 Position: —');
        self::assertStringContainsString('0xe8eef6', $js, '3D 场景使用浅色工程背景');

        foreach (['equipment-system.phtml', 'part-view.phtml', 'equipment-model.phtml'] as $tpl) {
            $mod = (string)file_get_contents($root . '/view/templates/frontend/' . $tpl);
            $theme = (string)file_get_contents(
                dirname($root, 4) . '/design/Weline/mro/Weline_MroParts/templates/frontend/' . $tpl
            );
            self::assertStringNotContainsString('/media/mro-parts/', $mod, "{$tpl} 不得再引用不存在的 /media/mro-parts");
            self::assertStringNotContainsString('/media/mro-parts/', $theme);
        }
    }
}
