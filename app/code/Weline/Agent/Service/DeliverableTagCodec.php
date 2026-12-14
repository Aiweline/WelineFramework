<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 交付物标签编解码（纯函数，无 DB）。
 *
 * 存储形态：JSON 数组 [{"label":"已发布","severity":"info"}, ...]
 * 兼容输入：字符串（逗号/顿号/换行分隔）、字符串数组、对象数组、单个对象。
 *
 * 严重程度（由高到低）：critical / high / medium / low / info。
 * 颜色只由严重程度决定，前端按 severity 上色；「已发布」等完成态由前端特殊着色。
 */
final class DeliverableTagCodec
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];
    public const DEFAULT_SEVERITY = 'info';
    public const MAX_TAGS = 12;
    public const MAX_LABEL_LENGTH = 32;
    /** 每个标签最多挂多少个值（链接/引用等） */
    public const MAX_VALUES = 8;
    /** 单个值长度上限（URL 级别） */
    public const MAX_VALUE_LENGTH = 512;
    /** 允许作为标签值回填的链接协议（防把 javascript: 之类存进可点击字段） */
    private const VALUE_URL_SCHEMES = ['http', 'https', 'ftp'];

    public const SEVERITY_LABELS = [
        'critical' => '严重',
        'high' => '高',
        'medium' => '中',
        'low' => '低',
        'info' => '提示',
    ];

    /**
     * 互斥标签组：同一组内只保留最后写入的一个，避免「待发布」与「已发布」
     * 同时挂在产物上误导阅读。渠道级标签（如 发布失败:TikTok）不在组内。
     */
    public const EXCLUSIVE_GROUPS = [
        ['待发布', '已发布', '发布部分', '发布失败', '发布阻塞'],
    ];

    // 2026-12-04 R272（用户 /goal：发布平台标签可点击定向加发）：
    // 平台级发布标签 canonical 形态「平台名·状态」，如「小红书·已发布」「X·发布失败」。
    // 同一平台在产物生命周期内只会经历 发布中→已发布/发布失败 单线演进，
    // merge 时按平台维度互斥替换（同平台只留最新状态标签），不同平台并存。
    public const PLATFORM_TAG_SEP = '·';
    public const PLATFORM_STATES = ['发布中', '已发布', '审核中', '发布失败'];
    public const PLATFORM_STATE_SEVERITY = [
        '发布中' => 'low',
        '已发布' => 'info',
        '审核中' => 'low',
        '发布失败' => 'high',
    ];

    /** 判定标签是否为平台发布标签，命中返回 [平台名, 状态]，否则 null。 */
    public static function parsePlatformTag(string $label): ?array
    {
        $label = trim($label);
        if ($label === '' || !str_contains($label, self::PLATFORM_TAG_SEP)) {
            return null;
        }
        $pos = mb_strrpos($label, self::PLATFORM_TAG_SEP);
        $platform = mb_substr($label, 0, $pos);
        $state = mb_substr($label, $pos + 1);
        if ($platform === '' || !in_array($state, self::PLATFORM_STATES, true)) {
            return null;
        }
        return [$platform, $state];
    }

    /** 构造平台标签 canonical label。 */
    public static function platformTagLabel(string $platform, string $state): string
    {
        return trim($platform) . self::PLATFORM_TAG_SEP . $state;
    }

    /** 与前端 .dlv-tag-<severity> 保持同一套色值，供 API/文档使用 */
    public const SEVERITY_COLORS = [
        'critical' => '#d93025',
        'high' => '#e8710a',
        'medium' => '#b06000',
        'low' => '#1a73e8',
        'info' => '#5f6368',
    ];

    /** @return list<string> */
    public static function severities(): array
    {
        return self::SEVERITIES;
    }

    /**
     * 归一化任意标签输入为 [{label,severity,values}]，去重、限量、裁剪长度。
     *
     * @return list<array{label:string,severity:string,values:list<array{value:string,kind:string}>}>
     */
    public static function normalize(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $text = trim($raw);
            if ($text === '') {
                return [];
            }
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } elseif ($text[0] === '{' || $text[0] === '[') {
                // 形似 JSON 但解析失败：按脏数据拒绝，不要把半截 JSON 当标签存进去
                return [];
            } else {
                $raw = preg_split('/[,，、;；\n]+/u', $text) ?: [];
            }
        }
        if (!is_array($raw)) {
            return [];
        }
        // 单个标签对象：{label,severity}
        if (isset($raw['label']) || isset($raw['name']) || isset($raw['tag'])) {
            $raw = [$raw];
        }

        $out = [];
        $index = [];
        foreach ($raw as $item) {
            $tag = self::normalizeItem($item);
            if ($tag === null) {
                continue;
            }
            $key = mb_strtolower($tag['label']);
            if (isset($index[$key])) {
                // 同标签后写覆盖前写（调用方显式补标签时以最后一次为准）；
                // values 并集（旧值保留，新值去重追加）——补链接不丢链接
                $existing = $out[$index[$key]];
                $mergedValues = $existing['values'];
                foreach ($tag['values'] as $v) {
                    $vKey = mb_strtolower($v['value']);
                    if (!in_array($vKey, array_map(static fn($x) => mb_strtolower($x['value']), $mergedValues), true)) {
                        $mergedValues[] = $v;
                        if (count($mergedValues) >= self::MAX_VALUES) {
                            break;
                        }
                    }
                }
                $out[$index[$key]] = [
                    'label' => $tag['label'],
                    'severity' => $tag['severity'],
                    'values' => array_slice($mergedValues, 0, self::MAX_VALUES),
                ];
                continue;
            }
            if (count($out) >= self::MAX_TAGS) {
                break;
            }
            $index[$key] = count($out);
            $out[] = $tag;
        }
        return array_values($out);
    }

    /**
     * 合并标签：保留既有顺序，同标签按新输入覆盖严重程度并并集 values，新标签追加。
     *
     * @param mixed $existing
     * @param mixed $incoming
     * @return list<array{label:string,severity:string,values:list<array{value:string,kind:string}>}>
     */
    public static function merge(mixed $existing, mixed $incoming): array
    {
        $merged = self::normalize($existing);
        $index = [];
        foreach ($merged as $i => $tag) {
            $index[mb_strtolower($tag['label'])] = $i;
        }
        foreach (self::normalize($incoming) as $tag) {
            $key = mb_strtolower($tag['label']);
            if (isset($index[$key])) {
                // severity 取新值；values 并集去重（旧链接不丢，新链接追加）
                $values = $merged[$index[$key]]['values'];
                foreach ($tag['values'] as $v) {
                    $vKey = mb_strtolower($v['value']);
                    if (!in_array($vKey, array_map(static fn($x) => mb_strtolower($x['value']), $values), true)) {
                        $values[] = $v;
                    }
                }
                $merged[$index[$key]] = [
                    'label' => $tag['label'],
                    'severity' => $tag['severity'],
                    'values' => array_slice($values, 0, self::MAX_VALUES),
                ];
                continue;
            }
            if (count($merged) >= self::MAX_TAGS) {
                break;
            }
            $index[$key] = count($merged);
            $merged[] = $tag;
        }
        return self::pruneExclusive(array_values($merged));
    }

    /**
     * 互斥标签组裁剪：同组多个标签时只保留数组中最后出现的一个
     * （merge 追加顺序 = 最后写入优先；显式补标后不会同时留下「待发布」与「已发布」）。
     *
     * @param list<array{label:string,severity:string}> $tags
     * @return list<array{label:string,severity:string}>
     */
    public static function pruneExclusive(array $tags): array
    {
        if ($tags === [] || self::EXCLUSIVE_GROUPS === []) {
            return array_values($tags);
        }
        $keepIndex = [];
        foreach ($tags as $i => $tag) {
            foreach (self::EXCLUSIVE_GROUPS as $g => $group) {
                if (in_array($tag['label'], $group, true)) {
                    $keepIndex[$g] = $i;
                }
            }
        }
        if ($keepIndex === []) {
            return array_values(self::prunePlatformStates($tags));
        }
        $out = [];
        foreach ($tags as $i => $tag) {
            $drop = false;
            foreach (self::EXCLUSIVE_GROUPS as $g => $group) {
                if (isset($keepIndex[$g]) && $keepIndex[$g] !== $i && in_array($tag['label'], $group, true)) {
                    $drop = true;
                    break;
                }
            }
            if (!$drop) {
                $out[] = $tag;
            }
        }
        return self::prunePlatformStates($out);
    }

    /**
     * 平台级发布标签互斥（R272）：「平台·状态」标签按平台维度只留数组中最后出现
     * 的一个（最后写入优先）——「小红书·发布中」被「小红书·已发布」顶掉，
     * 而「X·已发布」与「小红书·已发布」并存（多平台各自独立）。
     *
     * @param list<array{label:string,severity:string}> $tags
     * @return list<array{label:string,severity:string}>
     */
    public static function prunePlatformStates(array $tags): array
    {
        $keepIndex = [];
        foreach ($tags as $i => $tag) {
            $parsed = self::parsePlatformTag((string)($tag['label'] ?? ''));
            if ($parsed !== null) {
                $keepIndex[$parsed[0]] = $i;
            }
        }
        if ($keepIndex === []) {
            return array_values($tags);
        }
        $out = [];
        foreach ($tags as $i => $tag) {
            $parsed = self::parsePlatformTag((string)($tag['label'] ?? ''));
            if ($parsed !== null && $keepIndex[$parsed[0]] !== $i) {
                continue;
            }
            $out[] = $tag;
        }
        return $out;
    }

    /** @param list<array{label:string,severity:string}>|mixed $tags */
    public static function encode(mixed $tags): string
    {
        $normalized = self::pruneExclusive(self::normalize($tags));
        if ($normalized === []) {
            return '';
        }
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '' : $json;
    }

    /** @return list<array{label:string,severity:string}> */
    public static function decode(mixed $raw): array
    {
        return self::normalize($raw);
    }

    public static function hasLabel(array $tags, string $label): bool
    {
        $needle = mb_strtolower(trim($label));
        if ($needle === '') {
            return false;
        }
        foreach (self::normalize($tags) as $tag) {
            if (mb_strtolower($tag['label']) === $needle) {
                return true;
            }
        }
        return false;
    }

    public static function severityLabel(string $severity): string
    {
        return self::SEVERITY_LABELS[$severity] ?? self::SEVERITY_LABELS[self::DEFAULT_SEVERITY];
    }

    public static function severityColor(string $severity): string
    {
        return self::SEVERITY_COLORS[$severity] ?? self::SEVERITY_COLORS[self::DEFAULT_SEVERITY];
    }

    /**
     * 归一化标签值数组（values）：字符串或 {value,kind} 对象皆可；
     * URL 值必须是 http(s)/ftp 且长度受限，非 URL 文本值（kind≠url）原样保留。
     *
     * @return list<array{value:string,kind:string}>
     */
    public static function normalizeValues(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [$raw];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            $value = '';
            $kind = 'text';
            if (is_string($item) || is_numeric($item)) {
                $value = trim((string)$item);
            } elseif (is_array($item)) {
                $value = trim((string)($item['value'] ?? $item['url'] ?? $item['href'] ?? $item['link'] ?? ''));
                $kind = mb_strtolower(trim((string)($item['kind'] ?? '')));
                if ($kind === '') {
                    $kind = 'url';
                }
            }
            if ($value === '') {
                continue;
            }
            // URL 判定：形如 scheme:// 且协议在白名单
            $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
            if ($scheme !== '') {
                if (!in_array($scheme, self::VALUE_URL_SCHEMES, true)) {
                    continue;
                }
                $kind = 'url';
            } elseif ($kind === 'url') {
                // 声明是 url 但不带白名单协议：拒绝（防 javascript: 变体）
                continue;
            }
            $value = mb_substr($value, 0, self::MAX_VALUE_LENGTH);
            $key = mb_strtolower($value);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['value' => $value, 'kind' => $kind === 'url' ? 'url' : 'text'];
            if (count($out) >= self::MAX_VALUES) {
                break;
            }
        }
        return $out;
    }

    /** @return list<array{label:string,severity:string,values:list<array{value:string,kind:string}>}>|null */
    private static function normalizeItem(mixed $item): ?array
    {
        if (is_string($item)) {
            $label = trim($item);
            if ($label === '') {
                return null;
            }
            return [
                'label' => mb_substr($label, 0, self::MAX_LABEL_LENGTH),
                'severity' => self::DEFAULT_SEVERITY,
                'values' => [],
            ];
        }
        if (!is_array($item)) {
            return null;
        }
        $label = trim((string)($item['label'] ?? $item['name'] ?? $item['tag'] ?? ''));
        if ($label === '') {
            return null;
        }
        $severity = mb_strtolower(trim((string)($item['severity'] ?? $item['level'] ?? '')));
        if (!in_array($severity, self::SEVERITIES, true)) {
            $severity = self::DEFAULT_SEVERITY;
        }
        return [
            'label' => mb_substr($label, 0, self::MAX_LABEL_LENGTH),
            'severity' => $severity,
            'values' => self::normalizeValues($item['values'] ?? $item['links'] ?? null),
        ];
    }
}
