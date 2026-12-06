<?php

declare(strict_types=1);

namespace Weline\Widget\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Widget\Cache\WidgetOutputCache;

/**
 * cache_vary 机制契约（2026-11-28 D-FW-B）：
 *
 * `@widget.cache_vary {path}` 为输出按请求路径分化的部件（category-filters 从 URI
 * 提类目建 panel）提供路径维度 key 段。机制契约：
 *   1. normalizeCacheVary 只放行已知 token（path），未知 token 静默丢弃——
 *      未知维度意味着 key 没覆盖输入，宁可不缓存也不缓存错；
 *   2. requestPathSegment 与模板自身解析链同源（WELINE_ORIGIN_REQUEST_URI →
 *      REQUEST_URI → getUri → parse path → 小写 trim），离线/CLI 退化 'nouri'；
 *   3. ThemeComponentRenderer::buildWidgetOutputCacheKey 在 vary 含 path 时把
 *      路径段并入 identity；
 *   4. category-filters.phtml 必须同时声明 cache + cache_vary{path}——单声明 cache
 *      会把 /category/tang 的叶串给 /category/song（与 fallback injector 同族事故）。
 */
final class WidgetOutputCacheVaryContractTest extends TestCase
{
    public function testNormalizeCacheVaryWhitelist(): void
    {
        self::assertSame(['path'], WidgetOutputCache::normalizeCacheVary('path'));
        self::assertSame(['path'], WidgetOutputCache::normalizeCacheVary(' path , PATH '));
        self::assertSame(['path'], WidgetOutputCache::normalizeCacheVary(['path', 'session', 'user']));
        self::assertSame([], WidgetOutputCache::normalizeCacheVary('session'));
        self::assertSame([], WidgetOutputCache::normalizeCacheVary(''));
        self::assertSame([], WidgetOutputCache::normalizeCacheVary(null));
        self::assertSame([], WidgetOutputCache::normalizeCacheVary(0));
    }

    public function testRequestPathSegmentShape(): void
    {
        $seg = WidgetOutputCache::requestPathSegment();
        // CLI 上下文退化 nouri；若碰巧有请求上下文也必须是 p+12hex。
        self::assertMatchesRegularExpression('/^(nouri|p[0-9a-f]{12})$/', $seg);
    }

    public function testKeyBuilderFoldsPathSegmentIntoIdentity(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $src = (string)\file_get_contents(
            (string)\BP . 'app/code/Weline/Theme/Service/ThemeComponentRenderer.php'
        );
        $pos = \strpos($src, 'function buildWidgetOutputCacheKey(');
        self::assertNotFalse($pos);
        $body = \substr($src, (int)$pos, 4200);
        self::assertStringContainsString('normalizeCacheVary', $body);
        self::assertStringContainsString('requestPathSegment', $body);
        self::assertMatchesRegularExpression(
            '/\$identity\s*\.=\s*\'\|vary-path:\'/',
            $body,
            'path vary must fold into identity — buildKey signature stays stable',
        );
    }

    public function testCategoryFiltersDeclaresCacheWithPathVary(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $head = \substr((string)\file_get_contents(
            (string)\BP . 'app/code/Weline/Filters/view/templates/frontend/widgets/category-filters.phtml'
        ), 0, 4000);
        self::assertMatchesRegularExpression('/@widget\.cache \{(\d+)\}/', $head, 'category-filters must declare cache TTL');
        self::assertStringContainsString(
            '@widget.cache_vary {path}',
            $head,
            'category-filters output varies by request path — cache without path vary cross-contaminates categories',
        );
    }
}
