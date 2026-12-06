<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * P0 契约（2026-11-28）：widget 输出缓存 key 必须并入 ambient PDP 产品维度。
 *
 * 事故实证：ThemeComponentRenderer::doRender 的 key 是 product-blind 的（与
 * w:widget taglib 路径不一致——taglib 在 Widget.php 早就并入 currentOffer 的
 * product_id/offer_id）。product-layout 部件（product-buy-now/help-pay/quick-pay/
 * express-payment/delivery-mode/selling-mode-switcher，TTL 300~3600s）的输出经
 * StorefrontOfferResolver 按请求解析——即按产品分化。进程内
 * TemplateFragmentOutputCache 复叶时，同 worker 先服务产品A后服务产品B，B 页面
 * 拿到 A 的 data-product-id / offer uuid。测试站实证：交替抓两个 PDP 绕过 FPC，
 * B2 应答 A 的 product id（173 串到 187 的页面）。
 *
 * 种子时序前提：Product Detail 控制器在 fetch() 之前 rememberResolvedOffer()，
 * 因此 key 构造时 currentOffer() 已可用；非 PDP 页面 currentOffer 为空，
 * chrome 部件在非 PDP 页不受任何影响。
 *
 * 本测试断言源码契约：
 *   1. buildWidgetOutputCacheKey 在 dictionary 维度缺失时回落 currentOffer()；
 *   2. 回落只补空位，不覆盖显式 card_product_id / product_id / offer_id；
 *   3. 解析有 class_exists + try/catch 双护栏（Product 模块缺席/CLI 不出错）。
 */
final class WidgetOutputCacheProductDimensionContractTest extends TestCase
{
    private static function keyBuilderBody(): string
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $src = (string)\file_get_contents(
            (string)\BP . 'app/code/Weline/Theme/Service/ThemeComponentRenderer.php'
        );
        self::assertNotSame('', $src);
        $pos = \strpos($src, 'function buildWidgetOutputCacheKey(');
        self::assertNotFalse($pos, 'buildWidgetOutputCacheKey must exist');

        return \substr($src, (int)$pos, 4000);
    }

    public function testAmbientOfferFallbackPresent(): void
    {
        $body = self::keyBuilderBody();
        self::assertStringContainsString(
            'StorefrontOfferResolver::currentOffer()',
            $body,
            'key builder must fall back to the ambient PDP offer when the dictionary carries no product dims',
        );
    }

    public function testFallbackOnlyFillsEmptyDimensions(): void
    {
        $body = self::keyBuilderBody();
        // Explicit dictionary dims must be read first …
        self::assertMatchesRegularExpression(
            '/\$productId\s*=\s*max\(0,\s*\(int\)\(\$dictionary\[\'card_product_id\'\]/',
            $body,
            'explicit card_product_id/product_id must win over ambient',
        );
        // … and ambient only fills when the dimension is empty.
        self::assertMatchesRegularExpression(
            '/if\s*\(\$productId\s*<=\s*0\)\s*\{?\s*\$productId\s*=\s*max\(0,\s*\(int\)\(\$ambientOffer/s',
            $body,
            'ambient product_id must only fill an empty dimension, never override',
        );
        self::assertMatchesRegularExpression(
            '/if\s*\(\$offerId\s*<=\s*0\)\s*\{?\s*\$offerId\s*=\s*max\(0,\s*\(int\)\(\$ambientOffer/s',
            $body,
            'ambient offer_id must only fill an empty dimension, never override',
        );
    }

    public function testResolutionIsGuarded(): void
    {
        $body = self::keyBuilderBody();
        self::assertStringContainsString(
            'class_exists(\Weline\Product\Helper\StorefrontOfferResolver::class)',
            $body,
            'ambient resolution must be guarded by class_exists (Product module optional)',
        );
        self::assertStringContainsString(
            'catch (\Throwable)',
            $body,
            'ambient resolution must degrade softly on any failure',
        );
    }

    /**
     * The runtime safety net builds widget keys independently of doRender; it injects
     * PDP widgets (product-help-pay / quick-pay / express-payment / selection-share /
     * delivery-mode) whose output is offer-specific, so its memo key AND buildKey parts
     * must carry the same ambient product/offer dimension.
     */
    public function testSafetyNetKeyCarriesAmbientDimensions(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $src = (string)\file_get_contents(
            (string)\BP . 'app/code/Weline/Theme/Service/LayoutEntity/RequiredDefaultInjectionRuntimeSafetyNet.php'
        );
        self::assertNotSame('', $src);
        $pos = \strpos($src, 'function renderWidget(');
        self::assertNotFalse($pos, 'renderWidget must exist');
        $body = \substr($src, (int)$pos, 4000);

        self::assertStringContainsString(
            'StorefrontOfferResolver::currentOffer()',
            $body,
            'safety net must resolve the ambient PDP offer for its cache key',
        );
        self::assertMatchesRegularExpression(
            '/\$memoKey\s*=\s*\$module[\s\S]{0,200}?\$ambientProductId\s*\.\s*\'\|\'\s*\.\s*\$ambientOfferId/',
            $body,
            'memoKey must embed ambient product/offer dims — otherwise cross-product memo reuse',
        );
        self::assertMatchesRegularExpression(
            '/\'product_id\'\s*=>\s*\$ambientProductId/',
            $body,
            'buildKey parts must carry product_id',
        );
        self::assertMatchesRegularExpression(
            '/\'offer_id\'\s*=>\s*\$ambientOfferId/',
            $body,
            'buildKey parts must carry offer_id',
        );
    }
}
