<?php
declare(strict_types=1);
namespace Weline\Theme\Test\Unit\LayoutEntity;
use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\LayoutEntity\WidgetAssetHtmlPlacement;
use Weline\Theme\Service\LayoutEntity\WidgetAssetOptimizer;
use Weline\Theme\Service\LayoutEntity\WidgetAssetArtifactPublisher;
final class WidgetAssetOptimizationTest extends TestCase
{
    public function testEarlySourceMergesBlockingAndLateSourceMergesDeferredBoundary(): void
    {
        $publisher = new class extends WidgetAssetArtifactPublisher {
            public array $batches = [];
            public function canMerge(array $asset): bool { return true; }
            public function publish(array $assets, bool $minify, $theme = null): ?string {
                $this->batches[] = array_column($assets, 'url');
                return '/static/bundle-' . count($this->batches) . '.js';
            }
        };
        $optimizer = new WidgetAssetOptimizer($publisher);
        $tag = static fn(string $name): string => '<script defer src="/' . $name . '.js" data-weline-widget-asset="source"></script>';
        $begin = '<!--weline-widget:start-->';
        $end = '<!--weline-widget:end-->';
        // Widgets 1..6 early (shared@1 + w6@6); widget 7 late (w7).
        $html = '<html><head></head><body>' . $begin . $tag('shared') . $begin . $end . $end;
        for ($i = 3; $i <= 7; $i++) { $html .= $begin . ($i >= 6 ? $tag('shared') . $tag('w' . $i) : '') . $end; }
        $html .= '</body></html>';
        $result = (new WidgetAssetHtmlPlacement($optimizer))->inject($html, '', ['js_merge' => true, 'js_merge_start_widget' => 6]);
        self::assertSame([['/shared.js', '/w6.js'], ['/w7.js']], $publisher->batches);
        self::assertStringContainsString('/static/bundle-1.js', $result);
        self::assertStringContainsString('/static/bundle-2.js', $result);
        self::assertStringNotContainsString('weline-widget:start', $result);
        self::assertLessThan(\strpos($result, 'bundle-2.js'), \strpos($result, 'bundle-1.js') !== false ? \strpos($result, 'bundle-1.js') : \PHP_INT_MAX);
        self::assertNotContains('/shared.js', $publisher->batches[1]);
        self::assertNotContains('/w6.js', $publisher->batches[1]);
    }
    public function testMixedCssJsStreamsKeepJsOrderAndLayoutIndependent(): void
    {
        $publisher = new class extends WidgetAssetArtifactPublisher {
            public array $batches = [];
            public function canMerge(array $asset): bool { return !str_contains($asset['url'], 'boundary'); }
            public function publish(array $assets, bool $minify, $theme = null): ?string {
                $this->batches[] = array_column($assets, 'url');
                return '/static/bundle-' . count($this->batches) . '.' . $assets[0]['type'];
            }
        };
        $make = static fn(string $url, string $type = 'js', string $kind = 'source'): array => [
            'url' => $url, 'tag' => $type === 'js' ? '<script defer src="' . $url . '"></script>' : '<link href="' . $url . '">',
            'position' => 'head', 'kind' => $kind, 'first_widget_index' => 6,
        ];
        $result = (new WidgetAssetOptimizer($publisher))->transform([
            $make('/layout.js', 'js', 'layout'), $make('/a.js'), $make('/a.css', 'css'),
            $make('/b.js'), $make('/b.css', 'css'), $make('/boundary.js'), $make('/c.js'),
        ], [
            'js_merge' => true,
            'css_merge' => true,
            'js_merge_start_widget' => 6,
            'css_merge_start_widget' => 6,
        ]);
        // Merge path always publishes (incl. singletons); layout/boundary/c stay independent of source merges.
        self::assertSame([
            ['/layout.js'],
            ['/a.js', '/b.js'],
            ['/boundary.js'],
            ['/c.js'],
            ['/a.css', '/b.css'],
        ], $publisher->batches);
        self::assertSame([
            '/static/bundle-1.js',
            '/static/bundle-2.js',
            '/static/bundle-5.css',
            '/static/bundle-3.js',
            '/static/bundle-4.js',
        ], \array_column($result, 'url'));
    }

    public function testLayoutCssMergesIntoSingleBlockingPackIgnoringStart(): void
    {
        $publisher = new class extends WidgetAssetArtifactPublisher {
            public array $batches = [];
            public function canMerge(array $asset): bool { return true; }
            public function publish(array $assets, bool $minify, $theme = null): ?string {
                $this->batches[] = array_column($assets, 'url');
                return '/static/layout-pack.css';
            }
        };
        $make = static fn(string $url, int $index = 1): array => [
            'url' => $url,
            'tag' => '<link rel="stylesheet" href="' . $url . '">',
            'position' => 'head',
            'kind' => 'layout',
            'first_widget_index' => $index,
        ];
        $result = (new WidgetAssetOptimizer($publisher))->transform([
            $make('/layout-a.css', 1),
            $make('/layout-b.css', 2),
            $make('/layout-c.css', 40),
        ], ['css_merge' => true, 'css_merge_start_widget' => 25]);
        self::assertSame([['/layout-a.css', '/layout-b.css', '/layout-c.css']], $publisher->batches);
        self::assertCount(1, $result);
        self::assertStringContainsString('data-weline-layout-pack="1"', $result[0]['tag']);
        self::assertStringContainsString('data-weline-merged-css="layout-a.css layout-b.css layout-c.css"', $result[0]['tag']);
        self::assertStringNotContainsString('media="print"', $result[0]['tag']);
    }

    public function testLateSourceCssGetsDeferredMediaAndNoscript(): void
    {
        $publisher = new class extends WidgetAssetArtifactPublisher {
            public function canMerge(array $asset): bool { return true; }
            public function publish(array $assets, bool $minify, $theme = null): ?string {
                return '/static/merged-' . count($assets) . '.css';
            }
        };
        // N=25 → index 25 is still early; index 26 is late deferred. The first CSS pack of
        // the stream is always treated as first-screen (critical, inlined), so a late pack
        // is only deferrable once an earlier CSS pack exists.
        $result = (new WidgetAssetOptimizer($publisher))->transform([
            [
                'url' => '/early.css',
                'tag' => '<link rel="stylesheet" href="/early.css">',
                'position' => 'head',
                'kind' => 'source',
                'first_widget_index' => 1,
            ],
            [
                'url' => '/late.css',
                'tag' => '<link rel="stylesheet" href="/late.css">',
                'position' => 'head',
                'kind' => 'source',
                'first_widget_index' => 26,
            ],
        ], ['css_merge' => true, 'css_merge_start_widget' => 25]);
        self::assertCount(2, $result);
        self::assertStringContainsString('media="print"', $result[1]['tag']);
        self::assertStringContainsString("onload=\"this.media='all'\"", $result[1]['tag']);
        self::assertStringContainsString('<noscript>', $result[1]['tag']);
    }

    public function testEarlySourceCssMergesBlockingWithoutPrintDefer(): void
    {
        $publisher = new class extends WidgetAssetArtifactPublisher {
            public array $batches = [];
            public function canMerge(array $asset): bool { return true; }
            public function publish(array $assets, bool $minify, $theme = null): ?string {
                $this->batches[] = array_column($assets, 'url');
                return '/static/early-source.css';
            }
        };
        $make = static fn(string $url, int $index): array => [
            'url' => $url,
            'tag' => '<link rel="stylesheet" href="' . $url . '" data-weline-widget-asset="source">',
            'position' => 'head',
            'kind' => 'source',
            'first_widget_index' => $index,
        ];
        $result = (new WidgetAssetOptimizer($publisher))->transform([
            $make('/a.css', 1),
            $make('/b.css', 3),
            $make('/c.css', 6),
            $make('/d.css', 7),
            $make('/e.css', 9),
        ], ['css_merge' => true, 'css_merge_start_widget' => 6]);
        self::assertSame([['/a.css', '/b.css', '/c.css'], ['/d.css', '/e.css']], $publisher->batches);
        self::assertCount(2, $result);
        self::assertStringNotContainsString('media="print"', $result[0]['tag']);
        self::assertStringContainsString('media="print"', $result[1]['tag']);
        self::assertStringContainsString('<noscript>', $result[1]['tag']);
    }

    public function testUnwrappedTopLevelDeclarationsKeepTheirFileBoundary(): void
    {
        self::assertFalse(WidgetAssetArtifactPublisher::isIsolatedJavaScript('globalThis.before = typeof later;'));
        self::assertFalse(WidgetAssetArtifactPublisher::isIsolatedJavaScript('function later(){}'));
        self::assertTrue(WidgetAssetArtifactPublisher::isIsolatedJavaScript('(function () { const value = "x"; window.x = value; })();'));
        self::assertTrue(WidgetAssetArtifactPublisher::isIsolatedJavaScript("window.WelineWidgetAssets.register('x', function (anchor) { anchor.hidden = true; });"));
        self::assertFalse(WidgetAssetArtifactPublisher::isIsolatedJavaScript('(function () {})(); function later(){}'));
    }

    public function testCssUrlTokensDoNotRewriteStringsAndSupportQuotedParentheses(): void
    {
        $publisher = new WidgetAssetArtifactPublisher();
        $css = '.x{background:url("images/icon(2).png")} .x::after{content:"url(icon.png)"}/* url(ignore.png) */';
        $output = $publisher->rewriteCssUrls($css, 'https://shop.test/static/theme/css/widget.css', '');
        self::assertStringContainsString('url("https://shop.test/static/theme/css/images/icon(2).png")', $output);
        self::assertStringContainsString('content:"url(icon.png)"', $output);
        self::assertStringContainsString('/* url(ignore.png) */', $output);
    }

    public function testCssRelativeUrlsPreserveOriginalBase(): void
    {
        $publisher = new WidgetAssetArtifactPublisher();
        $css = 'a{background:url(../img/a.png)}b{src:url("/fixed.woff")}c{background:url(data:image/png;base64,xyz)}';
        $rewritten = $publisher->rewriteCssUrls($css, 'https://cdn.example.test/pkg/css/a.css?v=1', '');
        self::assertStringContainsString('https://cdn.example.test/pkg/img/a.png', $rewritten);
        self::assertStringContainsString('url("/fixed.woff")', $rewritten);
        self::assertStringContainsString('url(data:image/png;base64,xyz)', $rewritten);
    }

    public function testCssImageUrlsFromThemeModuleBasePreferDesignAreaPath(): void
    {
        $publisher = new WidgetAssetArtifactPublisher();
        $css = '.x{background:url("../images/component-kit/backgrounds/header-mountains.webp")}';
        $base = 'https://shop.test/static/Weline/hanfu/Weline/Theme/view/theme/frontend/assets/css/hanfu-ink.css';
        $rewritten = $publisher->rewriteCssUrls($css, $base, '');
        self::assertStringContainsString(
            'url("https://shop.test/static/Weline/hanfu/frontend/assets/images/component-kit/backgrounds/header-mountains.webp")',
            $rewritten,
        );
        self::assertStringNotContainsString(
            '/Weline/Theme/view/theme/frontend/assets/images/component-kit/backgrounds/header-mountains.webp',
            $rewritten,
        );
    }

    public function testCssUrlTargetsCarryBuildGeneration(): void
    {
        // 路径段世代是 flat 契约（dev.static_flat_urls）关闭时的回滚形态；本用例验证该分支。
        \Weline\Framework\Deploy\StaticBuildId::setFlatUrlsOverride(false);
        try {
            $publisher = new WidgetAssetArtifactPublisher();
            $css = '.x{background:url("../images/ink/shanshui-paper.webp")}';
            $base = 'https://shop.test/static/Weline/hanfu/Weline/Theme/view/theme/frontend/assets/css/hanfu-ink.css';
            $rewritten = $publisher->rewriteCssUrls($css, $base, 'abc123def456');
            self::assertStringContainsString(
                'url("https://shop.test/static/abc123def456/Weline/hanfu/frontend/assets/images/ink/shanshui-paper.webp")',
                $rewritten,
            );
        } finally {
            \Weline\Framework\Deploy\StaticBuildId::setFlatUrlsOverride(null);
        }
    }

    public function testCssAbsoluteModuleThemeImageUrlsRemapToDesignArea(): void
    {
        $publisher = new WidgetAssetArtifactPublisher();
        $css = '.x{background:url("/Weline/Theme/view/theme/frontend/assets/images/ink/ox-cloth-caravan.webp?v=20260921-ox1")}';
        $base = 'https://shop.test/static/Weline/hanfu/Weline/Theme/view/theme/frontend/assets/css/hanfu-account.css';
        $rewritten = $publisher->rewriteCssUrls($css, $base, '');
        self::assertStringContainsString(
            'url("https://shop.test/static/Weline/hanfu/frontend/assets/images/ink/ox-cloth-caravan.webp?v=20260921-ox1")',
            $rewritten,
        );
        self::assertStringNotContainsString('/Weline/Theme/view/theme/frontend/assets/images/ink/', $rewritten);
    }
}
