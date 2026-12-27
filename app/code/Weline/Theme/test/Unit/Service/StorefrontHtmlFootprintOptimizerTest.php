<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\StorefrontHtmlFootprintOptimizer;

final class StorefrontHtmlFootprintOptimizerTest extends TestCase
{
    public function testRelocatesCanonicalPixelScriptToEndOfBodyAndDropsFallback(): void
    {
        $canonicalBody = "(function () {\n  var visitorTrackingConfig = {\"big\":123};\n  window.__WelinePixelLazyScheduled = true;\n})();";
        $fallbackBody = "(function () {\n    'use strict';\n\n    if (window.__WelinePixelLazyScheduled || window.__WelinePixelLoaded) {\n        return;\n    }\n    var visitorTrackingConfig = {\"big\":123};\n})();";
        $canonicalTag = '<script data-weline-pixel-bootstrap="1" data-weline-pixel-eager="true">' . $canonicalBody . '</script>';
        $fallbackTag = '<script>' . $fallbackBody . '</script>';

        $html = '<html><head><style data-weline-layout-critical>.a{color:red}</style>' . $canonicalTag
            . '</head><body><section>hero</section><script defer src="/x.js"></script>' . $fallbackTag . '</body></html>';

        $out = StorefrontHtmlFootprintOptimizer::apply($html);

        self::assertSame(1, substr_count($out, 'data-weline-pixel-bootstrap='));
        self::assertStringNotContainsString('if (window.__WelinePixelLazyScheduled', $out);
        self::assertStringNotContainsString('data-weline-pixel-bootstrap', substr($out, 0, (int)stripos($out, '</head>')));
        $posPixel = strpos($out, 'data-weline-pixel-bootstrap=');
        $posBodyClose = strrpos($out, '</body>');
        self::assertIsInt($posPixel);
        self::assertIsInt($posBodyClose);
        self::assertLessThan($posBodyClose, $posPixel);
        self::assertStringContainsString('<section>hero</section>', $out);

        // Idempotent.
        self::assertSame($out, StorefrontHtmlFootprintOptimizer::apply($out));
    }

    public function testCollapsesDuplicateStylesButNeverCriticalStyles(): void
    {
        $style = '<style>.consent-box{display:none}</style>';
        $crit = '<style data-weline-layout-critical>.crit{height:10px}</style>';
        $html = '<html><head>' . $crit . '</head><body>' . $style . '<div>mid</div>' . $style . $crit . '</body></html>';

        $out = StorefrontHtmlFootprintOptimizer::apply($html);

        self::assertSame(1, substr_count($out, '.consent-box'));
        self::assertSame(2, substr_count($out, 'data-weline-layout-critical'));
        self::assertStringContainsString('<div>mid</div>', $out);
    }

    public function testFragmentsUntouched(): void
    {
        $frag = '<section><script data-weline-pixel-bootstrap="1">window.__WelinePixelLazyScheduled=true;</script></section>';
        self::assertSame($frag, StorefrontHtmlFootprintOptimizer::apply($frag));
    }
}
