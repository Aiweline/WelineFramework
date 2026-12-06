<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\LayoutEntity;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-B 二轮修复契约（2026-11-28）：fallback 缓存 key 必须带请求路径维度。
 *
 * 事故形状：key = identity + node_uid + theme + env-hash，无 category/路径段。
 * category-filters.phtml 的输出按路径分化（`#(?:^|/)category/(.+)$#` 提类目 →
 * resolveListingOffers 按类目拉 offers → buildPanel 部门高亮/属性面/价格桶全类目相关）。
 * 无路径段时 /category/tang 先填的叶会在 300s TTL 内串给 /category/song 的 fallback。
 *
 * 本测试断言源码契约：
 *   1. identity 构造含 $pathSeg；
 *   2. requestPathSegment() 存在且与模板同一来源链（WELINE_ORIGIN_REQUEST_URI →
 *      REQUEST_URI → getUri → parse_url path → 小写 trim）；
 *   3. memoKey 同样并入路径段（否则同进程内跨类目 memo 复用错 key）。
 */
final class RequiredFilterSlotFallbackCacheKeyContractTest extends TestCase
{
    private static function src(): string
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }
        $src = (string)\file_get_contents(
            (string)\BP . 'app/code/Weline/Theme/Service/LayoutEntity/RequiredFilterSlotFallbackInjector.php'
        );
        self::assertNotSame('', $src);

        return $src;
    }

    public function testIdentityCarriesPathSegment(): void
    {
        $src = self::src();
        self::assertMatchesRegularExpression(
            "/'identity'\s*=>\s*'category-filters\|'\s*\.\s*\\\$slotId\s*\.\s*'\|'\s*\.\s*\\\$pathSeg/",
            $src,
            'identity must embed $pathSeg — without it one leaf serves every category',
        );
    }

    public function testMemoKeyCarriesPathSegment(): void
    {
        $src = self::src();
        self::assertMatchesRegularExpression(
            '/\$memoKey\s*=\s*\$slotId\s*\.\s*\'\|\'\s*\.\s*\$themeId\s*\.\s*\'\|\'\s*\.\s*\$pathSeg/',
            $src,
            'memoKey must embed $pathSeg — same-process cross-category memo reuse otherwise',
        );
    }

    public function testPathSegmentResolutionMirrorsTemplateChain(): void
    {
        $src = self::src();
        $pos = \strpos($src, 'function requestPathSegment(');
        self::assertNotFalse($pos, 'requestPathSegment() must exist');
        $body = \substr($src, (int)$pos, 2200);
        // Same source chain as category-filters.phtml lines 41-47.
        self::assertStringContainsString('WELINE_ORIGIN_REQUEST_URI', $body);
        self::assertStringContainsString('REQUEST_URI', $body);
        self::assertStringContainsString('parse_url', $body);
        self::assertStringContainsString('PHP_URL_PATH', $body);
        self::assertMatchesRegularExpression('/strtolower\(\s*\\\\?trim\(/', $body);
    }
}
