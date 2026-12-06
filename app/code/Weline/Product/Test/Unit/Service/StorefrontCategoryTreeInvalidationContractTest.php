<?php

declare(strict_types=1);

namespace Weline\Product\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Product\Service\StorefrontCatalogCacheCoordinator;

/**
 * D-FW-10（2026-11-28 生产实证）失效链契约：
 *
 * `StorefrontCategoryTreeIndex::invalidate()` 必须同时清
 * `product.category_presentation.{website}.{sha256(locale)}` 本地化键——
 * 2026-11-28 生产事故里分类名字/描述直改后 presentation 缓存驻留
 * （fresh 1h / stale 24h，stale 条目还触发 queueRefresh 自我续期），
 * 手工逐 locale forgetPolicy 才掉。sha256(locale) 后缀使前缀扫描不可行，
 * 失效必须枚举 locale。
 */
final class StorefrontCategoryTreeInvalidationContractTest extends TestCase
{
    public function testPresentationLogicalKeyMatchesReaderComposition(): void
    {
        $locale = 'en_US';
        // 必须与 StorefrontCategoryTreeIndex::forWebsite() 的 rememberPolicy 键逐字节一致。
        $expected = 'product.category_presentation.3.' . hash('sha256', $locale);
        self::assertSame(
            $expected,
            StorefrontCatalogCacheCoordinator::categoryPresentationLogicalKey(3, $locale),
        );
    }

    public function testInvalidateEnumeratesPresentationKeysForAllLocales(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/Service/StorefrontCategoryTreeIndex.php');
        self::assertStringContainsString(
            'catalogPresentationLocales()',
            $source,
            'invalidate() 必须枚举 locale 清 presentation 键',
        );
        self::assertStringContainsString(
            'categoryLocalizedPresentationPolicy()',
            $source,
        );
        self::assertStringContainsString(
            'categoryPresentationLogicalKey(',
            $source,
        );
    }

    public function testPresentationLocaleUniverseCoversStorefrontLocales(): void
    {
        $locales = StorefrontCatalogCacheCoordinator::catalogPresentationLocales();
        foreach (['zh_Hans_CN', 'en_US', 'ar_SA', 'bn_BD', 'es_ES', 'fr_FR', 'hi_IN', 'id_ID', 'pt_BR', 'ur_PK'] as $canonical) {
            self::assertContains($canonical, $locales);
        }
        self::assertSame($locales, array_values(array_unique($locales)), 'locale 列表不得重复');
    }

    public function testCentralInvalidationStillFlowsThroughTreeIndexInvalidate(): void
    {
        $coordinator = (string)file_get_contents(dirname(__DIR__, 3) . '/Service/StorefrontCatalogCacheCoordinator.php');
        self::assertStringContainsString(
            '$this->categoryTree->invalidate($websiteId);',
            $coordinator,
            'notifyCatalogChanged 必须经 tree invalidate（presentation 键随清）',
        );
    }
}
