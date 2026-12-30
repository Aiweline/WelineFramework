<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 烘焙渲染跟随同站 301/302。sitemap 仍列出商品 ID 路径时，线上会跳到 slug 规范地址；
 * 把 terminate 当失败会留下永久失败台账。
 */
final class FpcWarmRenderRedirect
{
    public const MAX_HOPS = 5;

    /**
     * @param array<string,string|array<int,string>> $headers
     */
    public static function nextPath(int $status, array $headers, string $currentPath, string $bakeHost): ?string
    {
        if (!\in_array($status, [301, 302, 303, 307, 308], true)) {
            return null;
        }
        $location = self::headerValue($headers, 'Location');
        if ($location === '') {
            return null;
        }
        $parts = \parse_url($location);
        if ($parts === false) {
            return null;
        }
        $targetHost = \strtolower((string)($parts['host'] ?? ''));
        $bakeHost = \strtolower(\trim($bakeHost));
        if ($targetHost !== '' && !self::sameSiteHost($targetHost, $bakeHost)) {
            return null;
        }
        $path = (string)($parts['path'] ?? '');
        if ($path === '') {
            $path = '/';
        }
        if ($path[0] !== '/') {
            return null;
        }
        $query = (string)($parts['query'] ?? '');
        $next = $query !== '' ? ($path . '?' . $query) : $path;
        if ($next === $currentPath) {
            return null;
        }

        return $next;
    }

    public static function sameSiteHost(string $targetHost, string $bakeHost): bool
    {
        $targetHost = \strtolower(\trim($targetHost));
        $bakeHost = \strtolower(\trim($bakeHost));
        if ($targetHost === '' || $bakeHost === '') {
            return false;
        }
        if ($targetHost === $bakeHost) {
            return true;
        }
        $strip = static fn (string $host): string => \str_starts_with($host, 'www.') ? \substr($host, 4) : $host;

        return $strip($targetHost) === $strip($bakeHost);
    }

    /**
     * @param array<string,string|array<int,string>> $headers
     */
    private static function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (\strcasecmp((string)$key, $name) !== 0) {
                continue;
            }
            if (\is_array($value)) {
                return \trim((string)($value[0] ?? ''));
            }

            return \trim((string)$value);
        }

        return '';
    }
}
