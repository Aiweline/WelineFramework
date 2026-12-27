<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeHeadChromeCssPack;

final class ThemeHeadOverlayExcludeTest extends TestCase
{
    public function testExcludeRemovesLeafOnlyForMatchingLayout(): void
    {
        $manifest = [
            'common' => ['a.css', 'b.css'],
            'layouts' => ['homepage' => ['h.css']],
            'exclude' => ['homepage' => ['b.css']],
        ];

        self::assertSame(['a.css', 'h.css'], ThemeHeadChromeCssPack::selectOverlayLeaves($manifest, 'homepage'));
        self::assertSame(['a.css', 'b.css'], ThemeHeadChromeCssPack::selectOverlayLeaves($manifest, 'checkout'));
        self::assertSame(['a.css', 'b.css'], ThemeHeadChromeCssPack::selectOverlayLeaves($manifest, ''));
    }

    public function testHanfuManifestExcludesContentOnlyFromHomepage(): void
    {
        $path = rtrim(BP, '/\\') . '/app/design/Weline/hanfu/frontend/partials/head/theme-head-css-overlay.php';
        $manifest = include $path;
        $leaf = 'theme/frontend/assets/css/hanfu-content.css';

        self::assertNotContains($leaf, ThemeHeadChromeCssPack::selectOverlayLeaves($manifest, 'homepage'));
        self::assertContains($leaf, ThemeHeadChromeCssPack::selectOverlayLeaves($manifest, 'checkout'));
        self::assertContains($leaf, $manifest['common']);
    }
}
