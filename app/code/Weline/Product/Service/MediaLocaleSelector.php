<?php

declare(strict_types=1);

namespace Weline\Product\Service;

use Weline\Product\Model\Shard\Media;

/**
 * 媒体多语言槽位选择器（C-06 v2 媒体契约）。
 *
 * media shard 行带 locale 列：'' = 全语种共享默认行；en_US / zh_Hans_CN
 * 等 = 特定语种行。读取规则：按槽位分组择优——
 *   槽位 = store_id + product_id + role + combination_key + position
 *   · 精确 locale 命中 → 该槽位取精确行
 *   · 未命中 → 回退 '' 共享行（「不传就默认现在的」）
 *
 * 与文本 EAV 刻意不同：**没有** en_US 中间回退链——zh 请求绝不能因回退显示
 * 英文图；en 请求缺 en_US 行时显示 '' 原图。locale 规范化只做大小写/连字符
 * 归一（en-us → en_US），不做语言家族折叠。
 *
 * 过滤保持原行序（listByProductIds 已按 product/store/position/id 排序），
 * 不改变既有「首个最小 position 当选主图」的选择语义。
 */
final class MediaLocaleSelector
{
    /**
     * @param list<array<string, mixed>> $rows media shard rows（数组形态）
     * @param string $locale 请求 locale（'' = 只要共享行）
     * @return list<array<string, mixed>>
     */
    public static function filter(array $rows, string $locale): array
    {
        $locale = self::normalize($locale);
        if ($rows === []) {
            return [];
        }
        // 快路径：全部 '' 行（存量数据）原样返回，不做槽位分组。
        $hasLocalized = false;
        foreach ($rows as $row) {
            if (self::normalize((string)($row[Media::schema_fields_LOCALE] ?? '')) !== '') {
                $hasLocalized = true;
                break;
            }
        }
        if (!$hasLocalized) {
            return $rows;
        }

        // 槽位内若有任一精确命中行 → 丢弃同槽位 '' 行；多行同 locale 同槽位全保留。
        $exactSlots = [];
        foreach ($rows as $row) {
            if (self::normalize((string)($row[Media::schema_fields_LOCALE] ?? '')) === $locale
                && $locale !== ''
            ) {
                $exactSlots[self::slotKey($row)] = true;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $rowLocale = self::normalize((string)($row[Media::schema_fields_LOCALE] ?? ''));
            if ($rowLocale !== '' && $rowLocale !== $locale) {
                continue;
            }
            if ($rowLocale === '' && isset($exactSlots[self::slotKey($row)])) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * locale 归一：'-' → '_'；首段语言小写、末段地区大写（en-us→en_US；
     * zh-hans-cn → zh_Hans_CN）。空串原样。
     */
    public static function normalize(string $locale): string
    {
        $locale = trim(str_replace('-', '_', $locale));
        if ($locale === '') {
            return '';
        }
        $parts = explode('_', $locale);
        $parts[0] = strtolower($parts[0]);
        $last = count($parts) - 1;
        if ($last > 0 && strlen($parts[$last]) === 2) {
            $parts[$last] = strtoupper($parts[$last]);
        }
        // 中段 script 保 Title 化（hans→Hans），兼容 zh-Hans-CN 外部输入形态
        for ($i = 1; $i < $last; $i++) {
            $parts[$i] = ucfirst(strtolower($parts[$i]));
        }
        return implode('_', $parts);
    }

    /** 槽位键：store/product/role/combination_key/position 唯一界定一个展示位 */
    private static function slotKey(array $row): string
    {
        return implode("\0", [
            (string)(int)($row[Media::schema_fields_STORE_ID] ?? 0),
            (string)(int)($row[Media::schema_fields_PRODUCT_ID] ?? 0),
            strtolower(trim((string)($row[Media::schema_fields_ROLE] ?? ''))),
            (string)($row[Media::schema_fields_COMBINATION_KEY] ?? ''),
            (string)(int)($row[Media::schema_fields_POSITION] ?? 0),
        ]);
    }
}
