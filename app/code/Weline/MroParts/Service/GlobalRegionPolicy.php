<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

/**
 * 站点级全局区（GlobalRegion）开关合并策略（纯逻辑，便于单测）。
 *
 * 只覆盖显式列出的片段 items 开关，不改动其它片段、分组、config 或 enabled 总开关；
 * 空禁用列表原样返回，不干预框架默认开关树。
 */
final class GlobalRegionPolicy
{
    /**
     * @param array<string, mixed> $baseConfig env 中的 theme/base_contributions 配置树
     * @param mixed $disabledIds 禁用的全局区片段 id 列表（支持数组或逗号/换行分隔字符串）
     * @return array<string, mixed>
     */
    public static function mergeDisabledItems(array $baseConfig, mixed $disabledIds): array
    {
        $ids = self::normalizeIds($disabledIds);
        if ($ids === []) {
            return $baseConfig;
        }

        $items = is_array($baseConfig['items'] ?? null) ? $baseConfig['items'] : [];
        foreach ($ids as $id) {
            $items[$id] = false;
        }
        $baseConfig['items'] = $items;

        return $baseConfig;
    }

    /**
     * @return list<string>
     */
    public static function normalizeIds(mixed $value): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
            if (is_string($value)) {
                $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
        }
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $id = trim($item);
            // 片段 id 契约：base.<region>.<group>.<name>（字母数字与点/中划线/下划线）
            if ($id !== '' && preg_match('/^[A-Za-z0-9_.-]+$/D', $id) === 1) {
                $out[$id] = true;
            }
        }

        return array_keys($out);
    }
}
