<?php

declare(strict_types=1);

namespace Weline\Product\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Product\Model\Shard\Media;
use Weline\Product\Service\MediaLocaleSelector;

/**
 * C-06 v2 媒体槽位择优：精确 locale 命中弃同槽位 '' 行；未命中回退 ''；
 * 无 en_US 中间回退（zh 请求绝不显示英文图）。
 */
final class MediaLocaleSelectorTest extends TestCase
{
    private static function row(array $over): array
    {
        return $over + [
            Media::schema_fields_ID => 1,
            Media::schema_fields_PRODUCT_ID => 8,
            Media::schema_fields_STORE_ID => 0,
            Media::schema_fields_ROLE => 'main',
            Media::schema_fields_COMBINATION_KEY => '',
            Media::schema_fields_POSITION => 1,
            Media::schema_fields_LOCALE => '',
            Media::schema_fields_PATH => '/media/x.webp',
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function paths(array $rows): array
    {
        return array_values(array_map(
            static fn(array $r): string => (string)($r[Media::schema_fields_PATH] ?? ''),
            $rows,
        ));
    }

    public function testAllSharedRowsPassThrough(): void
    {
        $rows = [
            self::row([Media::schema_fields_ID => 1, Media::schema_fields_PATH => '/a.webp']),
            self::row([Media::schema_fields_ID => 2, Media::schema_fields_PATH => '/b.webp', Media::schema_fields_POSITION => 2]),
        ];
        self::assertSame($rows, MediaLocaleSelector::filter($rows, 'en_US'));
    }

    public function testExactLocaleReplacesSharedSlotRow(): void
    {
        $rows = [
            self::row([Media::schema_fields_ID => 1, Media::schema_fields_PATH => '/base.webp']),
            self::row([Media::schema_fields_ID => 2, Media::schema_fields_PATH => '/en.webp', Media::schema_fields_LOCALE => 'en_US']),
            self::row([Media::schema_fields_ID => 3, Media::schema_fields_PATH => '/b.webp', Media::schema_fields_POSITION => 2]),
        ];
        self::assertSame(['/en.webp', '/b.webp'], self::paths(
            MediaLocaleSelector::filter($rows, 'en_US'),
        ));
    }

    public function testZhNeverSeesEnglishImage(): void
    {
        $rows = [
            self::row([Media::schema_fields_ID => 1, Media::schema_fields_PATH => '/base.webp']),
            self::row([Media::schema_fields_ID => 2, Media::schema_fields_PATH => '/en.webp', Media::schema_fields_LOCALE => 'en_US']),
        ];
        self::assertSame(['/base.webp'], self::paths(
            MediaLocaleSelector::filter($rows, 'zh_Hans_CN'),
        ));
    }

    public function testEnFallsBackToSharedWhenNoEnRow(): void
    {
        $rows = [
            self::row([Media::schema_fields_ID => 1, Media::schema_fields_PATH => '/base.webp']),
            self::row([Media::schema_fields_ID => 2, Media::schema_fields_PATH => '/zh.webp', Media::schema_fields_LOCALE => 'zh_Hans_CN']),
        ];
        // en 请求：无 en_US 行 → '' 行回退；zh 行不可见。
        self::assertSame(['/base.webp'], self::paths(
            MediaLocaleSelector::filter($rows, 'en_US'),
        ));
        // '' 请求（后台/订单）：只看共享行。
        self::assertSame(['/base.webp'], self::paths(
            MediaLocaleSelector::filter($rows, ''),
        ));
    }

    public function testDifferentSlotsKeepBoth(): void
    {
        $rows = [
            self::row([Media::schema_fields_ID => 1, Media::schema_fields_PATH => '/base1.webp']),
            self::row([Media::schema_fields_ID => 2, Media::schema_fields_PATH => '/en1.webp', Media::schema_fields_LOCALE => 'en_US']),
            self::row([Media::schema_fields_ID => 3, Media::schema_fields_PATH => '/base2.webp', Media::schema_fields_POSITION => 2]),
        ];
        // 槽位 1 有 en 行 → '' 行弃；槽位 2 无 en 行 → '' 行保留。
        self::assertSame(['/en1.webp', '/base2.webp'], self::paths(
            MediaLocaleSelector::filter($rows, 'en_US'),
        ));
    }

    public function testNormalize(): void
    {
        self::assertSame('', MediaLocaleSelector::normalize('  '));
        self::assertSame('en_US', MediaLocaleSelector::normalize('en-us'));
        self::assertSame('en_US', MediaLocaleSelector::normalize('EN_US'));
        self::assertSame('zh_Hans_CN', MediaLocaleSelector::normalize('zh-hans-cn'));
        self::assertSame('zh_CN', MediaLocaleSelector::normalize('zh-cn'));
        self::assertSame('fr', MediaLocaleSelector::normalize('FR'));
    }
}
