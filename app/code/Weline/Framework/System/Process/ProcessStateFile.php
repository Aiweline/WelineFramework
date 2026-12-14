<?php

declare(strict_types=1);

namespace Weline\Framework\System\Process;

use Weline\Framework\App\Env;

/**
 * Managed-process state file I/O: atomic replacement and cross-process index locks.
 *
 * Extracted from Processer (P12 God-file split, batch 1). Pure static helpers with
 * no Processer state; Processer keeps thin delegates for its call sites.
 */
final class ProcessStateFile
{
    /**
     * Replace a file atomically: write a locked temp file, fsync, then rename.
     *
     * Windows may reject rename-over-existing; in that case the live target is
     * replaced under LOCK_EX so LOCK_SH readers always see a complete version.
     */
    public static function atomicWrite(string $path, string $content): bool
    {
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $writeAll = static function ($stream, string $data): bool {
            $offset = 0;
            $length = \strlen($data);
            while ($offset < $length) {
                $written = @\fwrite($stream, \substr($data, $offset));
                if (!\is_int($written) || $written <= 0) {
                    return false;
                }
                $offset += $written;
            }
            return true;
        };

        $tmpPath = $path . '.' . \getmypid() . '.' . (string)\hrtime(true) . '.tmp';
        $fp = @\fopen($tmpPath, 'xb');
        if (!\is_resource($fp)) {
            return false;
        }
        if (!@\flock($fp, \LOCK_EX)) {
            @\fclose($fp);
            @\unlink($tmpPath);
            return false;
        }

        $tmpReady = $writeAll($fp, $content) && @\fflush($fp);
        if ($tmpReady && \function_exists('fsync')) {
            @\fsync($fp);
        }
        @\flock($fp, \LOCK_UN);
        @\fclose($fp);
        if (!$tmpReady) {
            @\unlink($tmpPath);
            return false;
        }
        if (@\rename($tmpPath, $path)) {
            return true;
        }

        // Windows may reject rename-over-existing. Keep the live target present
        // and replace it under LOCK_EX so LOCK_SH readers see a complete version.
        if (!\is_file($path)) {
            @\unlink($tmpPath);
            return false;
        }
        $target = @\fopen($path, 'r+b');
        if (!\is_resource($target) || !@\flock($target, \LOCK_EX)) {
            if (\is_resource($target)) {
                @\fclose($target);
            }
            @\unlink($tmpPath);
            return false;
        }

        @\rewind($target);
        $previous = \stream_get_contents($target);
        $previous = \is_string($previous) ? $previous : '';
        $replaced = @\rewind($target)
            && @\ftruncate($target, 0)
            && $writeAll($target, $content)
            && @\fflush($target);
        if ($replaced && \function_exists('fsync')) {
            @\fsync($target);
        }
        if (!$replaced) {
            @\rewind($target);
            @\ftruncate($target, 0);
            $writeAll($target, $previous);
            @\fflush($target);
        }

        @\flock($target, \LOCK_UN);
        @\fclose($target);
        @\unlink($tmpPath);
        return $replaced;
    }

    /**
     * Serialize managed PID/name/port index transactions across parent and child
     * registration paths. The callback fallback preserves historical best-effort
     * registration when the lock file cannot be created; security-sensitive CAS
     * removals opt into fail-closed behavior.
     */
    public static function withManagedIndexLock(callable $callback, bool $failClosed = false): mixed
    {
        $dir = Env::varDir() . 'process' . DS . 'pid' . DS;
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0777, true);
        }

        $lock = @\fopen($dir . 'managed_index.lock', 'c+');
        if (!\is_resource($lock)) {
            return $failClosed ? null : $callback();
        }
        if (!@\flock($lock, \LOCK_EX)) {
            @\fclose($lock);
            return $failClosed ? null : $callback();
        }

        try {
            return $callback();
        } finally {
            @\flock($lock, \LOCK_UN);
            @\fclose($lock);
        }
    }
}
