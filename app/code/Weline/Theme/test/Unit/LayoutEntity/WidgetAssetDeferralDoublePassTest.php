<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\LayoutEntity\WidgetAssetHtmlPlacement;

/**
 * 2026-11-25 prod regression: late-source widget CSS arrives at placement already
 * deferred by WidgetAssetOptimizer (media="print" + onload + own noscript fallback,
 * one compound string). deferStylesheetTag re-deferred it: rel became preload, the
 * end-anchored onload injection landed on the enclosing </noscript> bracket and
 * media="print" stuck — the merged bundle never applied, PDP you-may-like cards
 * rendered unstyled full-width.
 */
final class WidgetAssetDeferralDoublePassTest extends TestCase
{
    private function defer(string $tag): string
    {
        $placement = new WidgetAssetHtmlPlacement();
        $m = new \ReflectionMethod(WidgetAssetHtmlPlacement::class, 'deferStylesheetTag');
        $m->setAccessible(true);

        return (string)$m->invoke($placement, $tag);
    }

    public function testOptimizerDeferredCompoundStringPassesThroughUnchanged(): void
    {
        $deferred = '<link media="print" onload="this.media=\'all\'" data-weline-merged-css="a.css" '
            . 'data-weline-product-card-css="1" rel="stylesheet" href="/static/x/merged.css" '
            . 'data-weline-widget-asset="source" data-weline-source-position="head">'
            . '<noscript><link rel="stylesheet" href="/static/x/merged.css"/></noscript>';
        $out = $this->defer($deferred);
        self::assertSame($deferred, $out);
        self::assertStringNotContainsString('</noscript onload', $out);
        self::assertStringNotContainsString('rel="preload"', $out);
    }

    public function testPlainWidgetStylesheetStillGetsPreloadDeferral(): void
    {
        $plain = '<link rel="stylesheet" href="/static/x/plain.css" data-weline-widget-asset="source">';
        $out = $this->defer($plain);
        self::assertStringContainsString('rel="preload"', $out);
        self::assertStringContainsString('as="style"', $out);
        self::assertStringContainsString('onload="this.onload=null;this.rel=\'stylesheet\'"', $out);
        self::assertStringContainsString('<noscript>' . $plain . '</noscript>', $out);
        self::assertStringNotContainsString('</noscript onload', $out);
    }

    public function testNonWidgetStylesheetIsUntouched(): void
    {
        $other = '<link rel="stylesheet" href="/static/x/other.css">';
        self::assertSame($other, $this->defer($other));
    }
}
