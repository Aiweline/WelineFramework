<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Log;

use Weline\Framework\App\Env;

/**
 * 应用日志目录 GC：对超限活日志 copytruncate，并 prune 轮转归档 / cron history。
 *
 * 与框架 Logger 写路径轮转互补：覆盖 php_error.log、var/cron.log 等绕过 Handler 的文件，
 * 以及 WLS 长驻进程已打开 FD 的 inode（copytruncate 截断原路径）。
 */
final class LogDirectoryGcService
{
    public const DEFAULT_MAX_SIZE = 52428800; // 50 MiB
    public const DEFAULT_MAX_FILES = 7;
    public const DEFAULT_HISTORY_RETENTION_DAYS = 7;

    /**
     * @return array{
     *   scanned:int,
     *   rotated:int,
     *   pruned_archives:int,
     *   pruned_history:int,
     *   bytes_before:int,
     *   errors:list<string>
     * }
     */
    public function run(?string $logDir = null, ?string $cronLogFile = null, ?int $maxSize = null, ?int $maxFiles = null, ?int $historyRetentionDays = null): array
    {
        $logDir = $this->resolveLogDir($logDir);
        $cronLogFile = $this->resolveCronLogFile($cronLogFile);
        $maxSize = $maxSize ?? $this->resolveMaxSize();
        $maxFiles = $maxFiles ?? $this->resolveMaxFiles();
        $historyRetentionDays = $historyRetentionDays ?? self::DEFAULT_HISTORY_RETENTION_DAYS;

        $stats = [
            'scanned' => 0,
            'rotated' => 0,
            'pruned_archives' => 0,
            'pruned_history' => 0,
            'bytes_before' => 0,
            'errors' => [],
        ];

        if ($maxSize <= 0) {
            $stats['errors'][] = 'max_size_disabled';
            return $stats;
        }

        $liveFiles = [];
        $datedArchiveFiles = [];
        if (is_dir($logDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($logDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $fileInfo) {
                try {
                    if (!$fileInfo instanceof \SplFileInfo || !$fileInfo->isFile()) {
                        continue;
                    }
                } catch (\RuntimeException) {
                    continue;
                }
                $path = $fileInfo->getPathname();
                if (!str_ends_with(strtolower($path), '.log')) {
                    continue;
                }
                // cron/history 托管快照走独立年龄清理，不参与 copytruncate
                if ($this->isUnderCronHistory($logDir, $path)) {
                    continue;
                }
                $stats['scanned']++;
                $size = (int)@$fileInfo->getSize();
                $stats['bytes_before'] += $size;
                if ($this->isRotatedArchiveName(basename($path))) {
                    // WLS 直接按天写 error-YYYY-MM-DD.log / crash-YYYY-MM-DD.log，
                    // 目录中可能没有对应的 error.log / crash.log 基准文件。先收集起来，
                    // 后面统一把没有基准文件的孤儿日期日志家族也纳入保留期/个数/字节清理。
                    $datedArchiveFiles[] = $path;
                    continue;
                }
                $liveFiles[] = $path;
                if ($size >= $maxSize) {
                    try {
                        $this->copyTruncate($path);
                        $stats['rotated']++;
                    } catch (\Throwable $e) {
                        $stats['errors'][] = $path . ': ' . $e->getMessage();
                    }
                }
            }
        }

        if (is_file($cronLogFile)) {
            $stats['scanned']++;
            $size = (int)@filesize($cronLogFile);
            $stats['bytes_before'] += max(0, $size);
            $liveFiles[] = $cronLogFile;
            if ($size >= $maxSize) {
                try {
                    $this->copyTruncate($cronLogFile);
                    $stats['rotated']++;
                } catch (\Throwable $e) {
                    $stats['errors'][] = $cronLogFile . ': ' . $e->getMessage();
                }
            }
        }

        $handledArchiveKeys = [];
        foreach (array_unique($liveFiles) as $livePath) {
            $stats['pruned_archives'] += $this->pruneArchivesForLive(
                $livePath,
                $maxFiles,
                $maxSize,
                $historyRetentionDays,
            );
            $dir = \dirname($livePath);
            $base = (string)(\pathinfo($livePath, \PATHINFO_FILENAME) ?? '');
            $handledArchiveKeys[$dir . "\0" . $base] = true;
        }

        if ($datedArchiveFiles !== []) {
            $orphanGroups = [];
            foreach ($datedArchiveFiles as $archivePath) {
                $dir = \dirname($archivePath);
                $derivedBase = (string)\preg_replace(
                    '/-\d{4}-\d{2}-\d{2}(?:_\d{2}-\d{2}-\d{2})?(?:-\d+)?\.log$/i',
                    '',
                    \basename($archivePath),
                );
                $key = $dir . "\0" . $derivedBase;
                if ($derivedBase === '' || isset($handledArchiveKeys[$key])) {
                    // 有同名基准文件的家族已经由 pruneArchivesForLive 处理，避免重复计数。
                    continue;
                }
                $orphanGroups[$key][] = $archivePath;
            }
            foreach ($orphanGroups as $groupFiles) {
                $stats['pruned_archives'] += $this->pruneArchiveFileList(
                    $groupFiles,
                    $maxFiles,
                    $maxSize,
                    $historyRetentionDays,
                );
            }
        }

        if (is_dir($logDir)) {
            $stats['pruned_history'] += $this->pruneCronHistory($logDir, $historyRetentionDays);
        }

        return $stats;
    }

    private function resolveLogDir(?string $logDir): string
    {
        if ($logDir !== null && $logDir !== '') {
            return rtrim($logDir, "/\\");
        }
        if (defined('BP')) {
            return rtrim(BP, "/\\") . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log';
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline_log';
    }

    private function resolveCronLogFile(?string $cronLogFile): string
    {
        if ($cronLogFile !== null && $cronLogFile !== '') {
            return $cronLogFile;
        }
        if (defined('BP')) {
            return rtrim(BP, "/\\") . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'cron.log';
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline_cron.log';
    }

    private function resolveMaxSize(): int
    {
        try {
            $configured = Env::getInstance()->getConfig('log.rotate.max_size', self::DEFAULT_MAX_SIZE);
            if (is_numeric($configured)) {
                return (int)$configured;
            }
        } catch (\Throwable) {
        }
        return self::DEFAULT_MAX_SIZE;
    }

    private function resolveMaxFiles(): int
    {
        try {
            $configured = Env::getInstance()->getConfig('log.rotate.max_files', self::DEFAULT_MAX_FILES);
            if (is_numeric($configured)) {
                return max(1, (int)$configured);
            }
        } catch (\Throwable) {
        }
        return self::DEFAULT_MAX_FILES;
    }

    private function isUnderCronHistory(string $logDir, string $path): bool
    {
        $historyRoot = $logDir . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'history';
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = str_replace('\\', '/', $historyRoot);
        return str_starts_with($normalizedPath, rtrim($normalizedRoot, '/') . '/');
    }

    /**
     * 轮转归档名：{base}-{Y-m-d}.log / {base}-{Y-m-d_H-i-s}.log / 同秒冲突后缀 -N
     */
    public function isRotatedArchiveName(string $basename): bool
    {
        return (bool)preg_match(
            '/^.+-\d{4}-\d{2}-\d{2}(?:_\d{2}-\d{2}-\d{2})?(?:-\d+)?\.log$/i',
            $basename
        );
    }

    /**
     * @throws \RuntimeException
     */
    public function copyTruncate(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        $dir = dirname($path);
        $info = pathinfo($path);
        $base = $info['filename'] ?? 'log';
        $ext = $info['extension'] ?? 'log';
        $suffix = date('Y-m-d_H-i-s');
        $archive = $dir . DIRECTORY_SEPARATOR . $base . '-' . $suffix . '.' . $ext;
        $n = 0;
        while (is_file($archive)) {
            $n++;
            $archive = $dir . DIRECTORY_SEPARATOR . $base . '-' . $suffix . '-' . $n . '.' . $ext;
        }

        if (!@copy($path, $archive)) {
            throw new \RuntimeException('copy_failed');
        }

        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            @unlink($archive);
            throw new \RuntimeException('open_failed');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('lock_failed');
            }
            if (!ftruncate($handle, 0)) {
                throw new \RuntimeException('truncate_failed');
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } catch (\Throwable $e) {
            @unlink($archive);
            throw $e;
        } finally {
            fclose($handle);
        }
    }

    private function pruneArchivesForLive(
        string $livePath,
        int $maxFiles,
        int $maxSize,
        int $historyRetentionDays = self::DEFAULT_HISTORY_RETENTION_DAYS
    ): int {
        $dir = dirname($livePath);
        $info = pathinfo($livePath);
        $base = $info['filename'] ?? '';
        $ext = $info['extension'] ?? 'log';
        if ($base === '') {
            return 0;
        }
        $pattern = $dir . DIRECTORY_SEPARATOR . $base . '-*.' . $ext;
        $files = glob($pattern) ?: [];
        $archives = array_values(array_filter(
            $files,
            fn(string $f): bool => $this->isRotatedArchiveName(basename($f))
        ));
        return $this->pruneArchiveFileList($archives, $maxFiles, $maxSize, $historyRetentionDays);
    }

    /**
     * @param list<string> $archives
     */
    private function pruneArchiveFileList(
        array $archives,
        int $maxFiles,
        int $maxSize,
        int $historyRetentionDays
    ): int {
        if ($archives === []) {
            return 0;
        }
        $removed = 0;
        usort($archives, static fn(string $a, string $b): int => (filemtime($a) ?: 0) <=> (filemtime($b) ?: 0));
        // 除了个数上限，再加两条硬上界，防止像 timing-*.log 单个归档就近 1GB、4 个归档 1.5GB 永不清理：
        // 1) 超期归档（默认与 history 同为 7 天，60s 边界容差）直接删除；
        // 2) 同一日志家族归档总字节数设上限（最低 64MB，最高 512MB）。
        $cutoff = time() - max(1, $historyRetentionDays) * 86400 + 60;
        $byteBudget = max(67108864, min($maxSize * max(1, $maxFiles), 536870912));
        $keep = [];
        $keptBytes = 0;
        for ($i = \count($archives) - 1; $i >= 0; $i--) {
            $archive = $archives[$i];
            $mtime = (int)(@filemtime($archive) ?: 0);
            $size = (int)(@filesize($archive) ?: 0);
            $tooOld = $mtime > 0 && $mtime < $cutoff;
            $overBudget = \count($keep) >= $maxFiles || ($keptBytes + $size) > $byteBudget;
            if ($tooOld || $overBudget) {
                if (@unlink($archive)) {
                    $removed++;
                }
                continue;
            }
            $keep[] = $archive;
            $keptBytes += $size;
        }
        return $removed;
    }

    private function pruneCronHistory(string $logDir, int $retentionDays): int
    {
        $historyRoot = $logDir . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'history';
        if (!is_dir($historyRoot) || $retentionDays < 1) {
            return 0;
        }
        $cutoff = time() - ($retentionDays * 86400);
        $removed = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($historyRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iterator as $fileInfo) {
            try {
                if (!$fileInfo instanceof \SplFileInfo || !$fileInfo->isFile()) {
                    continue;
                }
                $mtime = (int)$fileInfo->getMTime();
                if ($mtime > 0 && $mtime < $cutoff) {
                    if (@unlink($fileInfo->getPathname())) {
                        $removed++;
                    }
                }
            } catch (\RuntimeException) {
                continue;
            }
        }
        return $removed;
    }
}
