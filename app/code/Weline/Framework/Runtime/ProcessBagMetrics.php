<?php

declare(strict_types=1);

namespace Weline\Framework\Runtime;

/**
 * 进程袋统一指标汇总（命中率 / 字节 / 容量）。
 *
 * P9：先统一「观测口径」，不动任何淘汰算法。各进程袋在读写点上报，
 * 排内存问题时可用 {@see snapshot()} 一次回答「谁占了多少、命中多少」。
 */
final class ProcessBagMetrics
{
    /**
     * @var array<string, array{hits: int, misses: int, evictions: int, bytes: int, size: int}>
     */
    private static array $bags = [];

    public static function hit(string $bag): void
    {
        self::$bags[$bag]['hits'] = (self::$bags[$bag]['hits'] ?? 0) + 1;
    }

    public static function miss(string $bag): void
    {
        self::$bags[$bag]['misses'] = (self::$bags[$bag]['misses'] ?? 0) + 1;
    }

    public static function evict(string $bag, int $count = 1): void
    {
        self::$bags[$bag]['evictions'] = (self::$bags[$bag]['evictions'] ?? 0) + $count;
    }

    public static function setBytes(string $bag, int $bytes): void
    {
        self::$bags[$bag]['bytes'] = \max(0, $bytes);
    }

    public static function setSize(string $bag, int $size): void
    {
        self::$bags[$bag]['size'] = \max(0, $size);
    }

    public static function hitRate(string $bag): float
    {
        $hits = (int)(self::$bags[$bag]['hits'] ?? 0);
        $misses = (int)(self::$bags[$bag]['misses'] ?? 0);
        $total = $hits + $misses;

        return $total > 0 ? $hits / $total : 0.0;
    }

    /**
     * @return array<string, array{hits: int, misses: int, evictions: int, bytes: int, size: int, hit_rate: float}>
     */
    public static function snapshot(): array
    {
        $snapshot = [];
        foreach (self::$bags as $bag => $metrics) {
            $snapshot[$bag] = [
                'hits' => (int)($metrics['hits'] ?? 0),
                'misses' => (int)($metrics['misses'] ?? 0),
                'evictions' => (int)($metrics['evictions'] ?? 0),
                'bytes' => (int)($metrics['bytes'] ?? 0),
                'size' => (int)($metrics['size'] ?? 0),
                'hit_rate' => self::hitRate($bag),
            ];
        }
        \ksort($snapshot);

        return $snapshot;
    }

    public static function reset(): void
    {
        self::$bags = [];
    }
}
