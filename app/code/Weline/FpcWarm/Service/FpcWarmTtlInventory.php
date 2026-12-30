<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 盘点 TTL 展示谓词：过期与即将过期互斥，无 TTL / 无预热时间不按时间分类。
 * 纯函数，单测不必打目标站 HTTP。
 */
final class FpcWarmTtlInventory
{
    public const EXPIRING_SOON_PAGE_LIMIT = 200;

    /** 即将过期窗下限（秒）；短 TTL 也至少给 60 秒窗口。 */
    public const SOON_WINDOW_FLOOR_SEC = 60;

    public static function remainingSeconds(int $ttl, int $warmedAt, int $now): int
    {
        return $ttl - ($now - $warmedAt);
    }

    public static function soonWindowSeconds(int $ttl): int
    {
        if ($ttl <= 0) {
            return 0;
        }

        return \max(self::SOON_WINDOW_FLOOR_SEC, (int)\floor($ttl * 0.10));
    }

    /**
     * 既有过期公式：已预热且 ttl>0 且 warmed_at>0 且 (now-warmed_at)>=ttl。
     */
    public static function isExpired(bool $warmed, int $ttl, int $warmedAt, int $now): bool
    {
        return $warmed && $ttl > 0 && $warmedAt > 0 && ($now - $warmedAt) >= $ttl;
    }

    /**
     * 即将过期：已预热、ttl>0、warmed_at>0、remaining>0，
     * 且 remaining <= max(60, floor(ttl*0.10))。已过期页不得同时算 soon。
     */
    public static function isExpiringSoon(bool $warmed, int $ttl, int $warmedAt, int $now): bool
    {
        if (!$warmed || $ttl <= 0 || $warmedAt <= 0) {
            return false;
        }
        $remaining = self::remainingSeconds($ttl, $warmedAt, $now);
        if ($remaining <= 0) {
            return false;
        }

        return $remaining <= self::soonWindowSeconds($ttl);
    }

    /**
     * @param list<array{path:string,category:string,ttl:int,remaining_seconds:int,warmed_at:int,need_requeue:string}> $pages
     * @return list<array{path:string,category:string,ttl:int,remaining_seconds:int,warmed_at:int,need_requeue:string}>
     */
    public static function sortAndLimitPages(array $pages, int $limit = self::EXPIRING_SOON_PAGE_LIMIT): array
    {
        \usort(
            $pages,
            static function (array $a, array $b): int {
                $cmp = ((int)($a['remaining_seconds'] ?? 0)) <=> ((int)($b['remaining_seconds'] ?? 0));
                if ($cmp !== 0) {
                    return $cmp;
                }

                return \strcmp((string)($a['path'] ?? ''), (string)($b['path'] ?? ''));
            }
        );
        if ($limit < 0) {
            $limit = 0;
        }
        if (\count($pages) > $limit) {
            $pages = \array_slice($pages, 0, $limit);
        }

        return \array_values($pages);
    }
}
