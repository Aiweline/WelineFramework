<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc;

/**
 * D-FW-41-B per-URL purge watermark（team-lead 2026-12-07 裁准设计）。
 *
 * 病灶：统一键嵌 fence nonce 不可重算——per-URL purge 写侧精确删键不可能，
 * shared/L1 毒叶永生。水位机制以读侧自医替代写侧删键：
 *   purge 时记录「md5(scheme://host/path) → purged_at」纯追加事实；
 *   命中时比对 payload 发布时间（shared: expires_at - policy_ttl 零格式重建；
 *   盘叶: .ok sidecar v2 嵌戳）——早于水位即作废走自医，后续 MISS 重渲。
 *
 * 存储：单文件 JSON（沿袭 PublishStateStore 最轻模式，LOCK_EX 原子写）。
 * purge 是低频运营动作（日级个位数），全量重写无写放大风险（team-lead 补注入档）。
 *
 * 热路径零IO：进程内静态缓存 + 文件 mtime 变化才重读——每次命中仅一次数组查找。
 * GC：30 天 TTL + 5 万硬顶按龄淘汰 + clearAll() 换代/全量清池整体清空，
 * 挂 FpcGenerationGc cron 顺风车。
 */
final class FpcPurgeWatermark
{
    /** 30 天 TTL——覆盖最长 L1 驻留场景裕度。 */
    private const ENTRY_TTL_SECONDS = 2592000;
    /** 5 万硬顶（单文件 ~2-3MB 上限）。 */
    private const ENTRY_CAP = 50000;

    private static ?string $fileOverride = null;
    /** @var array<string, int>|null null=未加载 */
    private static ?array $entries = null;
    private static int $loadedMtime = 0;

    /** 测试专用：重定向存储文件并重置进程内缓存。null=恢复默认路径。 */
    public static function resetForTest(?string $file): void
    {
        self::$fileOverride = $file;
        self::$entries = null;
        self::$loadedMtime = 0;
    }

    public static function filePath(): string
    {
        if (self::$fileOverride !== null) {
            return self::$fileOverride;
        }

        return BP . 'var/cache/router-fpc-purge-watermarks.json';
    }

    /** 水位键：md5(scheme://host/path)——查询串不入（与 path-index 同规），host 大小写归一。 */
    public static function keyFor(string $url): string
    {
        $normalized = self::normalizeUrl($url);

        return $normalized === '' ? '' : \md5($normalized);
    }

    /**
     * purge 事实落水位（纯追加语义：同键取最新时刻）。
     */
    public static function recordPurge(string $url, ?int $purgedAt = null): void
    {
        $key = self::keyFor($url);
        if ($key === '') {
            return;
        }
        $purgedAt ??= \time();
        $entries = self::load();
        if (($entries[$key] ?? 0) >= $purgedAt) {
            return; // 已有更新或同刻水位——纯追加不回退
        }
        $entries[$key] = $purgedAt;
        self::persist($entries);
        self::$entries = $entries;
    }

    /** @return int 0=无水位 */
    public static function purgedAt(string $url): int
    {
        $key = self::keyFor($url);
        if ($key === '') {
            return 0;
        }

        return self::load()[$key] ?? 0;
    }

    /**
     * 作废判定：payload 发布时间早于水位=作废；publishedAt=0（无戳 v1 旧叶）永不作废；
     * 同刻不作废（purge 后同秒重发布的边界放行——purge 语义是「这时刻之前的内容错误」）。
     */
    public static function isInvalidated(string $url, int|float $publishedAt): bool
    {
        if ($publishedAt <= 0) {
            return false;
        }

        return $publishedAt < self::purgedAt($url);
    }

    /**
     * GC：超 TTL 淘汰 + 超硬顶按龄淘汰。挂 FpcGenerationGc 顺风车。
     */
    public static function gc(int $cap = self::ENTRY_CAP, int $ttlSeconds = self::ENTRY_TTL_SECONDS): void
    {
        $entries = self::load();
        $now = \time();
        foreach ($entries as $key => $ts) {
            if ($now - $ts > $ttlSeconds) {
                unset($entries[$key]);
            }
        }
        if (\count($entries) > $cap) {
            \asort($entries); // 最老的在前
            $excess = \count($entries) - $cap;
            foreach (\array_keys($entries) as $key) {
                if ($excess <= 0) {
                    break;
                }
                unset($entries[$key]);
                --$excess;
            }
        }
        self::persist($entries);
        self::$entries = $entries;
    }

    /** 换代/全量清池整体清空——新代全网重发布，旧水位义务尽毕。 */
    public static function clearAll(): void
    {
        self::persist([]);
        self::$entries = [];
    }

    /** @return array<string, int> */
    private static function load(): array
    {
        $file = self::filePath();
        \clearstatcache(true, $file);
        $mtime = \is_file($file) ? (int)@\filemtime($file) : 0;
        if (self::$entries !== null && $mtime === self::$loadedMtime) {
            return self::$entries; // 热路径：mtime 未变不重读
        }
        $entries = [];
        if ($mtime > 0) {
            $raw = @\file_get_contents($file);
            $decoded = \is_string($raw) ? \json_decode($raw, true) : null;
            if (\is_array($decoded)) {
                foreach ($decoded as $key => $ts) {
                    if (\is_string($key) && \is_numeric($ts)) {
                        $entries[$key] = (int)$ts;
                    }
                }
            }
            // 损坏 JSON 按空水位处理——读侧 fail-open 不误杀，下次 recordPurge 恢复重写
        }
        self::$entries = $entries;
        self::$loadedMtime = $mtime;

        return $entries;
    }

    /** @param array<string, int> $entries */
    private static function persist(array $entries): void
    {
        $file = self::filePath();
        $dir = \dirname($file);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $json = \json_encode($entries, \JSON_UNESCAPED_SLASHES);
        if (!\is_string($json)) {
            return;
        }
        $tmp = $file . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $json, \LOCK_EX) === false) {
            return;
        }
        @\rename($tmp, $file);
        \clearstatcache(true, $file);
        self::$loadedMtime = \is_file($file) ? (int)@\filemtime($file) : 0;
    }

    /** scheme://host/path 归一（查询串剔除，host 小写，默认端口剔除）。 */
    private static function normalizeUrl(string $url): string
    {
        $raw = \trim($url);
        if ($raw === '') {
            return '';
        }
        if (\preg_match('#^https?://#i', $raw) !== 1) {
            // path-only 输入（legacy purge 键）：剥查询串直接归一化路径
            $qPos = \strpos($raw, '?');
            if ($qPos !== false) {
                $raw = \substr($raw, 0, $qPos);
            }
            $path = self::normalizePath($raw);

            return $path === '' ? '' : 'path:' . $path;
        }
        $parts = \parse_url($raw);
        if (!\is_array($parts)) {
            return '';
        }
        $scheme = \strtolower((string)($parts['scheme'] ?? ''));
        $host = \strtolower((string)($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return '';
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : 0;
        if ($port > 0) {
            $defaultPort = $scheme === 'https' ? 443 : 80;
            if ($port !== $defaultPort) {
                $host .= ':' . $port;
            }
        }
        $path = self::normalizePath((string)($parts['path'] ?? '/'));

        return $scheme . '://' . $host . $path;
    }

    private static function normalizePath(string $path): string
    {
        $path = \trim($path);
        if ($path === '') {
            return '/';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        // 去尾部斜杠归一（/x/ 与 /x 同叶），根路径保留单斜杠
        if ($path !== '/' && \str_ends_with($path, '/')) {
            $path = \rtrim($path, '/');
        }

        return $path;
    }
}
