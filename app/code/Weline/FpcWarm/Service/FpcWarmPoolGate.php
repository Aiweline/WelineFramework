<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 线上预热池暂停/恢复（账本 assist_pause 标志）。
 *
 * 契约（用户裁决）：暂停不自动过期——只有任务完成或人工中断/恢复才解除。
 * runSlice() 入口检测到 assist_pause 即返回，不推进 cursor、不占容量。
 */
final class FpcWarmPoolGate
{
    public const PAUSE_KEY = 'assist_pause';

    public function __construct(private readonly ?string $bp = null)
    {
    }

    public function pause(string $websiteCode, string $deployId): bool
    {
        $path = $this->ledgerPath($websiteCode);
        if ($path === null) {
            return false;
        }
        $state = $this->read($path);
        $state[self::PAUSE_KEY] = [
            'deploy_id' => $deployId,
            'started_at' => \date('c'),
        ];

        return $this->write($path, $state);
    }

    public function resume(string $websiteCode): bool
    {
        $path = $this->ledgerPath($websiteCode);
        if ($path === null) {
            return false;
        }
        $state = $this->read($path);
        if (!isset($state[self::PAUSE_KEY])) {
            return true;
        }
        unset($state[self::PAUSE_KEY]);

        return $this->write($path, $state);
    }

    /** 是否处于协助预热暂停态。 */
    public function isPaused(string $websiteCode): bool
    {
        $path = $this->ledgerPath($websiteCode);
        if ($path === null) {
            return false;
        }
        $state = $this->read($path);

        return isset($state[self::PAUSE_KEY]);
    }

    /** @return array<string,mixed>|null 暂停信息（未暂停返回 null）。 */
    public function pauseInfo(string $websiteCode): ?array
    {
        $path = $this->ledgerPath($websiteCode);
        if ($path === null) {
            return null;
        }
        $state = $this->read($path);
        $info = $state[self::PAUSE_KEY] ?? null;

        return \is_array($info) ? $info : null;
    }

    private function ledgerPath(string $websiteCode): ?string
    {
        $code = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode));
        if ($code === null || $code === '') {
            return null;
        }
        $base = \rtrim($this->bp ?? (string)\BP, '\\/') . \DIRECTORY_SEPARATOR . 'var'
            . \DIRECTORY_SEPARATOR . 'cache';
        // 与 StorefrontWarmupProgressLedger 的路径约定一致：默认站用无后缀账本文件。
        $relative = $code === 'default'
            ? 'storefront_warmup_progress.json'
            : 'storefront_warmup_progress.' . $code . '.json';

        return $base . \DIRECTORY_SEPARATOR . $relative;
    }

    /** @return array<string,mixed> */
    private function read(string $path): array
    {
        if (!\is_file($path)) {
            return [];
        }
        $raw = (string)@\file_get_contents($path);
        $decoded = \json_decode($raw, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /** @param array<string,mixed> $state */
    private function write(string $path, array $state): bool
    {
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            return false;
        }
        $tmp = $path . '.tmp.' . \getmypid();
        $json = \json_encode($state, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if ($json === false || @\file_put_contents($tmp, $json, \LOCK_EX) === false) {
            return false;
        }
        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);

            return false;
        }

        return true;
    }
}
