<?php

declare(strict_types=1);

/**
 * 文件缓存适配器
 * 
 * 使用文件系统存储缓存数据。
 * 
 * @author Aiweline
 * @email aiweline@qq.com
 */

namespace Weline\Framework\Cache\Adapter;

use Weline\Framework\App\DirectoryList;
use Weline\Framework\Cache\Contract\CacheAdapterInterface;

class FileAdapter implements CacheAdapterInterface
{
    private string $cachePath;
    private string $identity;

    public function __construct(string $identity, array $config = [])
    {
        $this->identity = $identity;
        $configured = (string)($config['path'] ?? 'var/cache/');
        // 改用其它 env 档案（另一套库）时，相对 var/ 的缓存根随档案隔离：库内 ID 互不对应，共用即串数据。
        $relative = \ltrim(\str_replace('\\', '/', \trim($configured)), '/');
        $basePath = \Weline\Framework\App\Env::stateScope() !== '' && \str_starts_with(\strtolower($relative), 'var/')
            ? \Weline\Framework\App\Env::scopedVarPath(\substr($relative, 4))
            : DirectoryList::resolveConfiguredDataPathStatic($configured);
        // DS 是 App::init / app/autoload.php 定义的引导常量；Pest/裸 CLI 场景可能尚未定义，
        // 不能假设它存在（否则 "Undefined constant DS" 直接炸掉 ObjectManager 缓存初始化）。
        $ds = \defined('DS') ? \DS : \DIRECTORY_SEPARATOR;
        $basePath = rtrim(str_replace(['/', '\\'], $ds, $basePath), $ds) . $ds;

        $this->cachePath = $basePath . $identity . $ds;

        if (!is_dir($this->cachePath)) {
            $parentDir = dirname($this->cachePath);
            if (!is_dir($parentDir)) {
                @mkdir($parentDir, 0775, true);
            }
            @mkdir($this->cachePath, 0775, true);
        }
    }

    /** Absolute refuse: never load blobs this large via whole-file IO. */
    private const NEAR_LIMIT_REFUSE_FILE_BYTES = 8 * 1024 * 1024;
    /** Soft headroom kept after a cache get (write path / peer Fibers). */
    private const NEAR_LIMIT_HEADROOM_BYTES = 48 * 1024 * 1024;
    /** Floor reserved beyond payload size before file_get_contents (unserialize spike). */
    private const NEAR_LIMIT_PAYLOAD_FLOOR_BYTES = 16 * 1024 * 1024;

    private function memoryLimitBytes(): int
    {
        $limit = \ini_get('memory_limit');
        if (!\is_string($limit) || $limit === '' || $limit === '-1') {
            return 0;
        }
        $unit = \strtolower(\substr($limit, -1));
        $value = (float)$limit;

        return match ($unit) {
            'g' => (int)($value * 1024 * 1024 * 1024),
            'm' => (int)($value * 1024 * 1024),
            'k' => (int)($value * 1024),
            default => (int)$value,
        };
    }

    /** Remaining bytes before memory_limit (0 = unknown / unlimited). */
    private function memoryHeadroomBytes(): int
    {
        $limitBytes = $this->memoryLimitBytes();
        if ($limitBytes <= 0) {
            return PHP_INT_MAX;
        }

        return \max(0, $limitBytes - \memory_get_usage(true));
    }

    public function get(string $key): mixed
    {
        $file = $this->getFilePath($key);
        
        if (!file_exists($file)) {
            return null;
        }

        $size = @\filesize($file);
        $sizeBytes = \is_int($size) && $size >= 0 ? $size : 0;
        // Any sized blob: require payload + unserialize floor before whole-file IO.
        // (Do NOT also demand NEAR_LIMIT_HEADROOM_BYTES here — that thrash-misses
        // under mix and recreates more memory pressure than it prevents.)
        $needBytes = $sizeBytes + self::NEAR_LIMIT_PAYLOAD_FLOOR_BYTES;
        if ($sizeBytes > self::NEAR_LIMIT_REFUSE_FILE_BYTES
            || $this->memoryHeadroomBytes() < $needBytes
        ) {
            // Miss → slow rebuild; never process-fatal OOM → Nginx 502.
            return null;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $data = @unserialize($content);
        if ($data === false || !is_array($data)) {
            return null;
        }

        if (isset($data['expires']) && $data['expires'] > 0 && $data['expires'] < time()) {
            $this->delete($key);
            return null;
        }

        return $data['value'] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        // Near ceiling: refuse serialize/write (miss next time) instead of OOM.
        if ($this->memoryHeadroomBytes() < self::NEAR_LIMIT_HEADROOM_BYTES) {
            return false;
        }
        $this->maybeSweepExpired();

        $file = $this->getFilePath($key);
        $dir = dirname($file);

        if (!is_dir($dir)) {
            // 滚动重载窗口多 worker 并发冷写同一缓存目录：is_dir 检查后 mkdir 前
            // 目录已被另一进程建成是标准 TOCTOU 竞态（16:12 reload 窗口 13 连发
            // 实证）。@ 抑噪 + is_dir 复验——竞态败方静默成功，真失败（权限等）
            // 由后续 file_put_contents 的 false 返回正常暴露。
            @mkdir($dir, 0775, true);
        }
        
        // expires/created first so a bounded header read can check expiry
        // without unserializing the whole payload (see maybeSweepExpired).
        $data = [
            'expires' => $ttl > 0 ? time() + $ttl : 0,
            'created' => time(),
            'value' => $value,
        ];

        try {
            $payload = \serialize($data);
        } catch (\Throwable) {
            return false;
        }
        if (!\is_string($payload)) {
            return false;
        }
        if (\strlen($payload) > self::NEAR_LIMIT_REFUSE_FILE_BYTES
            && $this->memoryHeadroomBytes() < (\strlen($payload) + self::NEAR_LIMIT_HEADROOM_BYTES)
        ) {
            return false;
        }

        return file_put_contents($file, $payload, LOCK_EX) !== false;
    }

    public function delete(string $key): bool
    {
        $file = $this->getFilePath($key);
        
        if (file_exists($file)) {
            return @unlink($file);
        }
        
        return true;
    }

    public function clear(): bool
    {
        return $this->deleteDirectory($this->cachePath, false);
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * 获取缓存文件路径
     */
    private function getFilePath(string $key): string
    {
        $hash = $this->hashKey($key);
        $subDir = substr($hash, 0, 2);
        return $this->cachePath . $subDir . \DIRECTORY_SEPARATOR . $hash;
    }

    /**
     * 哈希键名
     */
    private function hashKey(string $key): string
    {
        if (function_exists('hash') && in_array('xxh3', hash_algos(), true)) {
            return hash('xxh3', $key);
        }
        return sprintf('%08x%08x', crc32($key), crc32(strrev($key)));
    }

    /**
     * Probabilistic expired-file sweep. get() deletes expired entries only on
     * read; orphaned files (e.g. entries superseded without another read) would
     * otherwise live on disk forever. ~1% of set() calls scan ONE random hash
     * subdirectory and unlink files whose stored `expires` has passed — bounded
     * cost (one dir, ≤512 header reads of 64B each), amortized full coverage.
     * Entries written before the expires-first envelope can't be parsed from a
     * header and are conservatively kept; expires=0 entries never expire.
     */
    private const SWEEP_TRIGGER_OUT_OF = 100;
    private const SWEEP_HEADER_BYTES = 64;
    private const SWEEP_MAX_FILES = 512;

    private function maybeSweepExpired(): void
    {
        if (\mt_rand(1, self::SWEEP_TRIGGER_OUT_OF) !== 1) {
            return;
        }
        try {
            $subdirs = \glob($this->cachePath . '*', \GLOB_ONLYDIR);
            if (!\is_array($subdirs) || $subdirs === []) {
                return;
            }
            $dir = $subdirs[\array_rand($subdirs)];
            $files = \glob($dir . \DIRECTORY_SEPARATOR . '*');
            if (!\is_array($files)) {
                return;
            }
            $now = \time();
            $checked = 0;
            foreach ($files as $file) {
                if ($checked++ >= self::SWEEP_MAX_FILES) {
                    break;
                }
                if (!\is_file($file)) {
                    continue;
                }
                $head = @\file_get_contents($file, false, null, 0, self::SWEEP_HEADER_BYTES);
                if (!\is_string($head)) {
                    continue;
                }
                // a:3:{s:7:"expires";i:<unix>;s:7:"created";...
                if (\preg_match('/^a:3:\{s:7:"expires";i:(\d+);/', $head, $m) !== 1) {
                    continue;
                }
                $expires = (int)$m[1];
                if ($expires > 0 && $expires < $now) {
                    @\unlink($file);
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 删除目录
     */
    private function deleteDirectory(string $dir, bool $removeSelf = true): bool
    {
        if (!is_dir($dir)) {
            return true;
        }

        $entries = @scandir($dir);
        $files = is_array($entries) ? array_diff($entries, ['.', '..']) : [];
        
        foreach ($files as $file) {
            $path = $dir . \DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $this->deleteDirectory($path, true);
            } else {
                @unlink($path);
            }
        }

        if ($removeSelf) {
            return @rmdir($dir);
        }
        
        return true;
    }

    /**
     * 获取缓存路径
     */
    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    /**
     * 获取标识
     */
    public function getIdentity(): string
    {
        return $this->identity;
    }
}
