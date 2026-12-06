<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

/**
 * D-FW-C：locale FPC purge 去抖状态（持久 JSON + flock，跨进程互斥）。
 *
 * 为什么是「冷却 + 静默期尾随冲刷」而不是简单冷却：
 * 批量翻译战役中 publishLocale 每批一次（几十次/locale）。纯冷却只压住中间批，
 * 战役的**最后一次**发布会落在冷却窗内被跳过——而它是内容最全的一次，恰恰必须
 * 生效。所以：
 * - 冷却窗外（如后台人工编辑的单次发布）→ 立即 purge（交互语义）；
 * - 冷却窗内（战役突发）→ 记 pending，由 cron 在该 locale 安静满 COOLDOWN 后
 *   冲刷一次（trailing edge），突发全程最多一次 purge；
 * - 静默期冲刷绝不丢 trailing 发布：markPurged 只冲刷「purge 启动时点之前」的
 *   pending 标记，purge 进行中到达的新 publish 保留 pending 等下一轮。
 *
 * 所有时间均为 epoch 秒（gmtime 语义，与时区无关）。
 */
final class LocaleFpcPurgeStateStore
{
    public const RELATIVE_PATH = 'var/cache/i18n_locale_fpc_purge_state.json';

    /** 冷却/静默期（秒）：同一 locale 两次 purge 的最小间隔，兼作 pending 冲刷静默阈值。 */
    public const COOLDOWN_SECONDS = 300;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        if ($path !== null && trim($path) !== '') {
            $this->path = $path;
        } else {
            $root = defined('BP') ? (string)BP : (getcwd() ?: '.');
            $this->path = rtrim($root, '/\\') . '/' . self::RELATIVE_PATH;
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * 记录一次 locale 发布并按冷却语义裁决。
     *
     * @return array{
     *   action:string,          purged_now|deferred|error
     *   locale:string,
     *   now:int,
     *   last_purge_at:int,
     *   pending_since:int,      0 = 无 pending
     *   cooldown_remaining:int  距冷却结束的剩余秒（0 = 冷却已过）
     * }
     */
    public function recordPublishAndDecide(string $locale, int $now, int $cooldown = self::COOLDOWN_SECONDS): array
    {
        $locale = self::normalizeLocale($locale);
        $cooldown = max(1, $cooldown);
        $result = [
            'action' => 'error',
            'locale' => $locale,
            'now' => $now,
            'last_purge_at' => 0,
            'pending_since' => 0,
            'cooldown_remaining' => 0,
        ];
        if ($locale === '') {
            return $result;
        }

        $fh = $this->openLocked();
        if ($fh === null) {
            return $result;
        }
        try {
            $state = $this->readLocked($fh);
            $row = $this->row($state, $locale);
            $lastPurgeAt = (int)($row['last_purge_at'] ?? 0);
            $cooldownRemaining = max(0, $cooldown - ($now - $lastPurgeAt));
            $row['last_publish_at'] = $now;

            // pending 即「未确认冲刷」的 claim 标记：两种裁决都置位。
            // - purged_now：调用方随后 purge 并以 markPurged 收尾（清 pending、推进
            //   last_purge_at）；若 purge 异常/进程死亡，pending 残留，cron 静默期
            //   尾随冲刷兜底——失败永不丢。
            // - deferred：战役突发，等尾随冲刷。
            if (!isset($row['pending_since'])) {
                $row['pending_since'] = $now;
            }
            $result['action'] = $now - $lastPurgeAt >= $cooldown ? 'purged_now' : 'deferred';

            $state['locales'][$locale] = $row;
            $state['updated_at'] = $now;
            $this->writeLocked($fh, $state);

            $result['last_purge_at'] = (int)($row['last_purge_at'] ?? 0);
            $result['pending_since'] = (int)($row['pending_since'] ?? 0);
            $result['cooldown_remaining'] = $cooldownRemaining;
            return $result;
        } finally {
            $this->closeLocked($fh);
        }
    }

    /**
     * 取静默期满、可以尾随冲刷的 locale 列表（不修改状态——claim 由 markPurged 收尾）。
     *
     * 冲刷条件：pending 存在 且 距末次 publish ≥ cooldown 且 距末次 purge ≥ cooldown。
     *
     * @return list<array{locale:string,last_publish_at:int,last_purge_at:int,pending_since:int}>
     */
    public function claimFlushable(int $now, int $cooldown = self::COOLDOWN_SECONDS): array
    {
        $out = [];
        $state = $this->snapshot();
        foreach ((array)($state['locales'] ?? []) as $locale => $row) {
            if (!is_array($row)) {
                continue;
            }
            $pendingSince = (int)($row['pending_since'] ?? 0);
            if ($pendingSince <= 0) {
                continue;
            }
            $lastPublishAt = (int)($row['last_publish_at'] ?? 0);
            $lastPurgeAt = (int)($row['last_purge_at'] ?? 0);
            if ($now - $lastPublishAt < $cooldown) {
                continue;
            }
            if ($now - $lastPurgeAt < $cooldown) {
                continue;
            }
            $out[] = [
                'locale' => (string)$locale,
                'last_publish_at' => $lastPublishAt,
                'last_purge_at' => $lastPurgeAt,
                'pending_since' => $pendingSince,
            ];
        }

        return $out;
    }

    /**
     * 冲刷收尾：只清「purge 启动时点之前」的 pending——purge 进行中到达的新 publish
     * （last_publish_at > $purgeStartedAt）保留 pending，下轮再冲。
     */
    public function markPurged(string $locale, int $purgeStartedAt, int $purgeFinishedAt): void
    {
        $locale = self::normalizeLocale($locale);
        if ($locale === '') {
            return;
        }
        $fh = $this->openLocked();
        if ($fh === null) {
            return;
        }
        try {
            $state = $this->readLocked($fh);
            $row = $this->row($state, $locale);
            $lastPublishAt = (int)($row['last_publish_at'] ?? 0);
            if ($lastPublishAt <= $purgeStartedAt) {
                unset($row['pending_since']);
            }
            // 冷却节律按 purge 启动时点计：purge 执行时长不侵蚀下一次冷却窗。
            $row['last_purge_at'] = max((int)($row['last_purge_at'] ?? 0), $purgeStartedAt);
            $state['locales'][$locale] = $row;
            $state['updated_at'] = $purgeFinishedAt;
            $this->writeLocked($fh, $state);
        } finally {
            $this->closeLocked($fh);
        }
    }

    /**
     * 立即冲刷语境（后台运维命令等）：直接重置冷却并记 pending 清除。
     */
    public function markPurgedImmediately(string $locale, int $now): void
    {
        $this->markPurged($locale, $now, $now);
    }

    /**
     * @return array{version:int,locales:array<string,array<string,int>>,updated_at:int}
     */
    public function snapshot(): array
    {
        $fh = $this->openLocked();
        if ($fh === null) {
            return ['version' => 1, 'locales' => [], 'updated_at' => 0];
        }
        try {
            return $this->readLocked($fh);
        } finally {
            $this->closeLocked($fh);
        }
    }

    public static function normalizeLocale(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        return preg_match('/^[a-z]{2}(_[A-Za-z0-9]+)+$/D', $locale) === 1 ? $locale : '';
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function row(array $state, string $locale): array
    {
        $row = $state['locales'][$locale] ?? null;
        return is_array($row) ? $row : [];
    }

    /** @return resource|null */
    private function openLocked()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($this->path, 'c+');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return null;
        }

        return $fh;
    }

    /** @param resource $fh */
    private function closeLocked($fh): void
    {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    /**
     * @param resource $fh
     * @return array{version:int,locales:array<string,array<string,int>>,updated_at:int}
     */
    private function readLocked($fh): array
    {
        rewind($fh);
        $raw = stream_get_contents($fh);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return ['version' => 1, 'locales' => [], 'updated_at' => 0];
        }
        $locales = [];
        foreach ((array)($decoded['locales'] ?? []) as $locale => $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = [];
            foreach (['last_publish_at', 'last_purge_at', 'pending_since'] as $key) {
                if (isset($row[$key])) {
                    $clean[$key] = (int)$row[$key];
                }
            }
            $locales[(string)$locale] = $clean;
        }

        return [
            'version' => 1,
            'locales' => $locales,
            'updated_at' => (int)($decoded['updated_at'] ?? 0),
        ];
    }

    /**
     * @param resource $fh
     * @param array<string,mixed> $state
     */
    private function writeLocked($fh, array $state): void
    {
        $state['version'] = 1;
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $json);
        fflush($fh);
    }
}
