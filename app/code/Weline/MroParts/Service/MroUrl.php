<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

/**
 * MRO 全站唯一 URL 构造与公网路径解析规则（页面内链、canonical、sitemap 共用同一来源）。
 */
final class MroUrl
{
    public const PUBLIC_ROOTS = [
        'parts',
        'cross-reference',
        'equipment',
        'custom',
        'applications',
        'capabilities',
        'rfq',
    ];

    /** @return list<string> */
    public static function applicationSlugs(): array
    {
        return [
            'hydraulic-pump-seals',
            'hydraulic-steering-seals',
            'lift-hitch-seals',
            'remote-coupler-seals',
        ];
    }

    public static function normalizeOem(string $raw): string
    {
        return strtoupper((string)preg_replace('/\s+/', '', trim($raw)));
    }

    public static function partPath(string $oem): string
    {
        return '/parts/' . rawurlencode(trim($oem));
    }

    public static function crossPath(string $no): string
    {
        return '/cross-reference/' . rawurlencode(trim($no));
    }

    public static function equipmentBrandPath(string $brandSlug): string
    {
        return '/equipment/' . rawurlencode(trim($brandSlug, '/'));
    }

    public static function equipmentModelPath(string $equipSlug): string
    {
        return '/equipment/' . rawurlencode(trim($equipSlug, '/'));
    }

    public static function equipmentSystemPath(string $equipSlug, string $systemSlug): string
    {
        return '/equipment/' . rawurlencode(trim($equipSlug, '/')) . '/' . rawurlencode(trim($systemSlug, '/'));
    }

    /**
     * 剥掉 URL path 首段的货币/语言前缀（最多各剥一次），返回以 '/' 开头的干净公网路径。
     */
    public static function stripLocaleAndCurrencyPrefix(string $path): string
    {
        $path = (string)(parse_url($path, PHP_URL_PATH) ?: $path);
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return '/';
        }
        $segments = explode('/', trim($path, '/'));
        for ($i = 0; $i < 2 && $segments !== []; $i++) {
            $first = $segments[0];
            $isLang = preg_match('/^[a-z]{2}(?:_[A-Za-z]{2,4}){1,2}$/', $first) === 1
                || preg_match('/^[a-z]{2}-[A-Z]{2}$/', $first) === 1;
            $isCurrency = in_array(strtoupper($first), ['USD', 'EUR', 'GBP', 'CNY', 'CAD', 'AUD', 'JPY', 'MXN'], true)
                && ctype_upper($first);
            if ($isLang || $isCurrency) {
                array_shift($segments);
            } else {
                break;
            }
        }
        $clean = implode('/', $segments);

        return $clean === '' ? '/' : '/' . $clean;
    }

    public static function isMroPublicPath(string $path): bool
    {
        $clean = trim(self::stripLocaleAndCurrencyPrefix($path), '/');
        if ($clean === '') {
            return false;
        }
        $first = explode('/', $clean, 2)[0];

        return in_array($first, self::PUBLIC_ROOTS, true);
    }
}
