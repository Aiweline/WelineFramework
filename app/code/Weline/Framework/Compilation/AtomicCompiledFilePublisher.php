<?php

declare(strict_types=1);

namespace Weline\Framework\Compilation;

use Weline\Framework\Http\Fpc\StaticAssetBrotliSidecar;

/**
 * Publishes immutable control-plane artifacts without exposing partial files.
 *
 * The directory lock is retained for one complete FrameworkCompiler session,
 * then explicitly released from its finally block. Shutdown release remains a
 * fatal-error safety net, so two compilers cannot interleave generations and
 * no lock descriptor is intentionally inherited by a later Master/Worker.
 */
final class AtomicCompiledFilePublisher
{
    /** Request / accidental publish paths: fail fast under contention. */
    public const DEFAULT_LOCK_TIMEOUT_MILLISECONDS = 10_000;

    /**
     * Control-plane CLI (setup:upgrade, framework:compile, server:start):
     * wait long enough to cover one concurrent full compile session.
     */
    public const CLI_LOCK_TIMEOUT_MILLISECONDS = 180_000;

    private const LOCK_FILE = '.framework-compile.lock';

    /**
     * @var array<string, array{pid:int, handle:resource, mode:int}>
     */
    private static array $directoryLocks = [];

    private static bool $shutdownRegistered = false;

    public function __construct(
        private readonly int $lockTimeoutMilliseconds = self::DEFAULT_LOCK_TIMEOUT_MILLISECONDS,
    ) {
        if ($this->lockTimeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('Compiled artifact lock timeout must be at least 1ms.');
        }
    }

    /**
     * Publisher for Setup / framework:compile / server:start control-plane work.
     */
    public static function forCli(): self
    {
        return new self(self::CLI_LOCK_TIMEOUT_MILLISECONDS);
    }

    public function getLockTimeoutMilliseconds(): int
    {
        return $this->lockTimeoutMilliseconds;
    }

    /**
     * Best-effort snapshot of who last wrote the lock file metadata.
     * Does not acquire the flock; alive reflects OS process table only.
     *
     * @return array{pid:int, acquired_at:string, alive:bool, cmdline:?string}|null
     */
    public static function describeLockHolder(string $directory): ?array
    {
        if (\trim($directory) === '') {
            return null;
        }

        $resolvedDirectory = \realpath($directory) ?: $directory;
        $lockFile = $resolvedDirectory . \DIRECTORY_SEPARATOR . self::LOCK_FILE;
        if (!\is_file($lockFile)) {
            return null;
        }

        $raw = @\file_get_contents($lockFile);
        if ($raw === false || $raw === '') {
            return null;
        }

        $pid = 0;
        $acquiredAt = '';
        if (\preg_match('/^pid=(\d+)\s*$/m', $raw, $pidMatch) === 1) {
            $pid = (int)$pidMatch[1];
        }
        if (\preg_match('/^acquired_at=(.+)\s*$/m', $raw, $atMatch) === 1) {
            $acquiredAt = \trim($atMatch[1]);
        }
        if ($pid < 1 && $acquiredAt === '') {
            return null;
        }

        $alive = $pid > 0 && self::isProcessAlive($pid);
        $cmdline = ($pid > 0 && $alive) ? self::readProcessCommandLine($pid) : null;

        return [
            'pid' => $pid,
            'acquired_at' => $acquiredAt,
            'alive' => $alive,
            'cmdline' => $cmdline,
        ];
    }

    /**
     * Human-readable holder fragment for timeout / ops messages.
     */
    public static function formatLockHolder(string $directory): string
    {
        $holder = self::describeLockHolder($directory);
        if ($holder === null) {
            return 'holder=unknown';
        }

        $aliveLabel = $holder['alive'] ? 'alive' : 'dead';
        $parts = [
            'holder_pid=' . $holder['pid'],
            'acquired_at=' . ($holder['acquired_at'] !== '' ? $holder['acquired_at'] : 'unknown'),
            'holder_status=' . $aliveLabel,
        ];
        if (\is_string($holder['cmdline']) && $holder['cmdline'] !== '') {
            $parts[] = 'holder_cmd=' . $holder['cmdline'];
        }

        return \implode(' ', $parts);
    }

    public function publish(string $target, string $content): void
    {
        if (\trim($target) === '') {
            throw new \InvalidArgumentException('Compiled artifact target must not be empty.');
        }
        if ($content === '') {
            throw new \InvalidArgumentException("Compiled artifact content must not be empty: {$target}.");
        }

        $directory = \dirname($target);
        $this->ensureDirectory($directory);
        // true = this call newly acquired the lock; false = already held by this PID
        // (e.g. inside FrameworkCompiler session). Must release only when acquired here,
        // otherwise a leaked EX lock blocks later framework:compile subprocesses.
        $acquiredHere = $this->acquireCompileLock($directory, \LOCK_EX);

        if ($this->isWindows()) {
            $this->recoverInterruptedWindowsPublish($target);
        }

        $temporary = $this->writeCompleteTemporaryFile($target, $content);
        try {
            if ($this->isWindows()) {
                $this->publishOnWindows($temporary, $target);
            } elseif (!@\rename($temporary, $target)) {
                throw new \RuntimeException("Unable to atomically publish compiled artifact: {$target}.");
            }
        } finally {
            if ($this->pathExists($temporary)) {
                @\unlink($temporary);
            }
            if ($acquiredHere) {
                self::releaseDirectoryLock($directory);
            }
        }

        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($target, true);
        }
        \clearstatcache(true, $target);
        // Compressible pub/static (and other) leaves: br sidecar for nginx disk HIT.
        StaticAssetBrotliSidecar::publish($target);
    }

    /**
     * Hold the same directory lock used by publish() across a caller-owned
     * multi-file promotion. The caller must release it with
     * releaseDirectoryLock() from a finally block only when this call returns
     * true. False means the current PID already owned a compatible lock.
     */
    public function acquireDirectoryLock(string $directory, int $mode = \LOCK_EX): bool
    {
        if (\trim($directory) === '') {
            throw new \InvalidArgumentException('Compiled artifact lock directory must not be empty.');
        }
        if ($mode !== \LOCK_SH && $mode !== \LOCK_EX) {
            throw new \InvalidArgumentException('Compiled artifact lock mode must be LOCK_SH or LOCK_EX.');
        }

        $this->ensureDirectory($directory);
        return $this->acquireCompileLock($directory, $mode);
    }

    /**
     * 单次非阻塞目录锁尝试（与 FrameworkCompiler 共用同一 .framework-compile.lock）。
     *
     * 返回 true 仅表示本次调用新拿到了锁；若当前 PID 已持有兼容锁返回 false
     * （与 acquireDirectoryLock 的重入语义一致，调用方只对 true 负责释放）。
     * 与阻塞版不同：拿不到锁立即返回 false，绝不进入锁等待队列——用于单飞合并路径。
     */
    public function tryAcquireDirectoryLockNowait(string $directory, int $mode = \LOCK_EX): bool
    {
        if (\trim($directory) === '') {
            throw new \InvalidArgumentException('Compiled artifact lock directory must not be empty.');
        }
        if ($mode !== \LOCK_SH && $mode !== \LOCK_EX) {
            throw new \InvalidArgumentException('Compiled artifact lock mode must be LOCK_SH or LOCK_EX.');
        }

        $this->ensureDirectory($directory);
        $resolvedDirectory = \realpath($directory) ?: $directory;
        $key = self::directoryLockKey($resolvedDirectory);
        $pid = (int)(\getmypid() ?: 0);
        $existing = self::$directoryLocks[$key] ?? null;
        if ($existing !== null) {
            return false;
        }

        $lockFile = $resolvedDirectory . \DIRECTORY_SEPARATOR . self::LOCK_FILE;
        $handle = @\fopen($lockFile, 'c+be');
        if (!\is_resource($handle)) {
            $handle = @\fopen($lockFile, 'c+b');
        }
        if (!\is_resource($handle)) {
            throw new \RuntimeException("Unable to open framework compile lock: {$lockFile}.");
        }

        if (!@\flock($handle, $mode | \LOCK_NB)) {
            @\fclose($handle);
            return false;
        }

        self::$directoryLocks[$key] = ['pid' => $pid, 'handle' => $handle, 'mode' => $mode];
        $this->registerShutdownRelease();
        if ($mode === \LOCK_EX) {
            @\ftruncate($handle, 0);
            @\rewind($handle);
            @\fwrite($handle, "pid={$pid}\nacquired_at=" . \date(\DATE_ATOM) . "\n");
            @\fflush($handle);
        }

        return true;
    }

    /**
     * Release one directory lock owned by the current PID without disturbing
     * caller-owned locks for another compilation directory.
     */
    public static function releaseDirectoryLock(string $directory): void
    {
        if (\trim($directory) === '') {
            return;
        }

        $key = self::directoryLockKey($directory);
        $lock = self::$directoryLocks[$key] ?? null;
        if ($lock === null) {
            return;
        }

        $handle = $lock['handle'];
        if (\is_resource($handle)) {
            $pid = (int)(\getmypid() ?: 0);
            if ($lock['pid'] === $pid) {
                @\flock($handle, \LOCK_UN);
            }
            @\fclose($handle);
        }
        unset(self::$directoryLocks[$key]);
    }

    /**
     * Release locks owned by the current PID.
     *
     * A forked child receives a copy of the static registry and file
     * descriptors. It must close that duplicate without LOCK_UN, because an
     * explicit unlock could release the parent process' shared open-file lock.
     */
    public static function releaseProcessLocks(): void
    {
        $pid = (int)(\getmypid() ?: 0);
        foreach (self::$directoryLocks as $key => $lock) {
            $handle = $lock['handle'];
            if (!\is_resource($handle)) {
                unset(self::$directoryLocks[$key]);
                continue;
            }

            if ($lock['pid'] === $pid) {
                @\flock($handle, \LOCK_UN);
            }
            @\fclose($handle);
            unset(self::$directoryLocks[$key]);
        }
    }

    public static function releaseAll(): void
    {
        self::releaseProcessLocks();
    }

    private function ensureDirectory(string $directory): void
    {
        if (!\is_dir($directory) && !@\mkdir($directory, 0775, true) && !\is_dir($directory)) {
            throw new \RuntimeException("Unable to create compiled artifact directory: {$directory}.");
        }
    }

    private function acquireCompileLock(string $directory, int $mode): bool
    {
        $resolvedDirectory = \realpath($directory) ?: $directory;
        $key = self::directoryLockKey($resolvedDirectory);
        $pid = (int)(\getmypid() ?: 0);
        $existing = self::$directoryLocks[$key] ?? null;
        if ($existing !== null) {
            if ($existing['pid'] !== $pid || !\is_resource($existing['handle'])) {
                throw new \RuntimeException(
                    "Compiled artifact publisher cannot reuse an inherited or invalid lock: {$resolvedDirectory}.",
                );
            }
            if ($existing['mode'] === \LOCK_EX || $existing['mode'] === $mode) {
                return false;
            }
            throw new \RuntimeException(
                "Compiled artifact publisher cannot upgrade a shared lock in place: {$resolvedDirectory}.",
            );
        }

        $lockFile = $resolvedDirectory . \DIRECTORY_SEPARATOR . self::LOCK_FILE;
        // The POSIX `e` flag applies close-on-exec. Some Windows/filesystem
        // builds do not accept it, so retain a cross-platform fallback.
        $handle = @\fopen($lockFile, 'c+be');
        if (!\is_resource($handle)) {
            $handle = @\fopen($lockFile, 'c+b');
        }
        if (!\is_resource($handle)) {
            throw new \RuntimeException("Unable to open framework compile lock: {$lockFile}.");
        }

        $deadline = \hrtime(true) + ($this->lockTimeoutMilliseconds * 1_000_000);
        do {
            if (@\flock($handle, $mode | \LOCK_NB)) {
                self::$directoryLocks[$key] = ['pid' => $pid, 'handle' => $handle, 'mode' => $mode];
                $this->registerShutdownRelease();
                if ($mode === \LOCK_EX) {
                    @\ftruncate($handle, 0);
                    @\rewind($handle);
                    @\fwrite($handle, "pid={$pid}\nacquired_at=" . \date(\DATE_ATOM) . "\n");
                    @\fflush($handle);
                }
                return true;
            }

            $remainingNanoseconds = $deadline - \hrtime(true);
            if ($remainingNanoseconds <= 0) {
                break;
            }
            @\usleep((int)\min(10_000, \max(1_000, \intdiv($remainingNanoseconds, 1_000))));
        } while (true);

        @\fclose($handle);
        $modeLabel = $mode === \LOCK_SH ? 'shared' : 'exclusive';
        $holder = self::formatLockHolder($resolvedDirectory);
        // 专用异常类型（D-FW-E）：调用方需要把「锁被活着的对等实例持有」与真正的
        // 执行失败区分开——前者应合并为空操作，后者才值得重试。
        throw new CompileLockTimeoutException($lockFile, $this->lockTimeoutMilliseconds, $modeLabel, $holder);
    }

    private static function directoryLockKey(string $directory): string
    {
        $resolvedDirectory = \realpath($directory) ?: $directory;
        return \DIRECTORY_SEPARATOR === '\\' ? \strtolower($resolvedDirectory) : $resolvedDirectory;
    }

    private static function isProcessAlive(int $pid): bool
    {
        if ($pid < 1) {
            return false;
        }
        if (\DIRECTORY_SEPARATOR === '\\') {
            $handle = @\popen('tasklist /FI "PID eq ' . $pid . '" 2>NUL', 'r');
            if (!\is_resource($handle)) {
                return false;
            }
            $output = (string)\stream_get_contents($handle);
            @\pclose($handle);

            return \str_contains($output, (string)$pid);
        }

        if (\function_exists('posix_kill')) {
            return @\posix_kill($pid, 0);
        }

        // Best-effort fallback when POSIX extension is absent.
        return @\is_dir('/proc/' . $pid);
    }

    private static function readProcessCommandLine(int $pid): ?string
    {
        if ($pid < 1 || \DIRECTORY_SEPARATOR === '\\') {
            return null;
        }
        $cmdlinePath = '/proc/' . $pid . '/cmdline';
        if (!\is_readable($cmdlinePath)) {
            return null;
        }
        $raw = @\file_get_contents($cmdlinePath);
        if ($raw === false || $raw === '') {
            return null;
        }
        $normalized = \trim(\str_replace("\0", ' ', $raw));
        if ($normalized === '') {
            return null;
        }
        if (\strlen($normalized) > 240) {
            return \substr($normalized, 0, 237) . '...';
        }

        return $normalized;
    }

    private function registerShutdownRelease(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        \register_shutdown_function(static function (): void {
            self::releaseProcessLocks();
        });
    }

    private function writeCompleteTemporaryFile(string $target, string $content): string
    {
        $temporary = '';
        $handle = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $temporary = $target
                . '.compile-tmp-'
                . (string)(\getmypid() ?: 0)
                . '-'
                . \bin2hex(\random_bytes(6));
            $handle = @\fopen($temporary, 'x+b');
            if (\is_resource($handle)) {
                break;
            }
        }
        if (!\is_resource($handle)) {
            throw new \RuntimeException("Unable to create compiled artifact temporary file: {$target}.");
        }

        try {
            $length = \strlen($content);
            $offset = 0;
            while ($offset < $length) {
                $written = @\fwrite($handle, \substr($content, $offset));
                if ($written === false || $written === 0) {
                    throw new \RuntimeException("Unable to write complete compiled artifact: {$target}.");
                }
                $offset += $written;
            }
            if (!@\fflush($handle)) {
                throw new \RuntimeException("Unable to flush compiled artifact temporary file: {$target}.");
            }
            if (\function_exists('fsync')) {
                @\fsync($handle);
            }
        } catch (\Throwable $throwable) {
            @\fclose($handle);
            @\unlink($temporary);
            throw $throwable;
        }
        @\fclose($handle);

        \clearstatcache(true, $temporary);
        if (!\is_file($temporary) || \filesize($temporary) !== \strlen($content)) {
            @\unlink($temporary);
            throw new \RuntimeException("Compiled artifact temporary file is incomplete: {$target}.");
        }

        $mode = \is_file($target) ? ((int)\fileperms($target) & 0777) : 0664;
        @\chmod($temporary, $mode > 0 ? $mode : 0664);
        return $temporary;
    }

    private function publishOnWindows(string $temporary, string $target): void
    {
        if (!$this->pathExists($target)) {
            if (!@\rename($temporary, $target)) {
                throw new \RuntimeException("Unable to publish compiled artifact on Windows: {$target}.");
            }
            return;
        }
        if (!\is_file($target) && !\is_link($target)) {
            throw new \RuntimeException("Compiled artifact target is not a file: {$target}.");
        }

        $backup = $this->windowsBackupPath($target);
        if (!@\rename($target, $backup)) {
            throw new \RuntimeException("Unable to stage existing compiled artifact on Windows: {$target}.");
        }

        if (!@\rename($temporary, $target)) {
            if (!@\rename($backup, $target)) {
                throw new \RuntimeException(
                    "Unable to publish or restore compiled artifact on Windows; valid backup retained at {$backup}.",
                );
            }
            throw new \RuntimeException("Unable to publish compiled artifact on Windows; previous target restored: {$target}.");
        }

        if (!@\unlink($backup) && $this->pathExists($backup)) {
            throw new \RuntimeException(
                "Compiled artifact was published but its Windows backup could not be removed: {$backup}.",
            );
        }
    }

    private function recoverInterruptedWindowsPublish(string $target): void
    {
        $backup = $this->windowsBackupPath($target);
        if (!$this->pathExists($backup)) {
            return;
        }
        if (!\is_file($backup) && !\is_link($backup)) {
            throw new \RuntimeException("Compiled artifact recovery path is not a file: {$backup}.");
        }

        if (!$this->pathExists($target)) {
            if (!@\rename($backup, $target)) {
                throw new \RuntimeException("Unable to restore interrupted Windows artifact publish: {$target}.");
            }
            return;
        }

        if (!@\unlink($backup) && $this->pathExists($backup)) {
            throw new \RuntimeException("Unable to clean interrupted Windows artifact backup: {$backup}.");
        }
    }

    private function windowsBackupPath(string $target): string
    {
        return $target . '.compile-backup';
    }

    private function pathExists(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
    }

    private function isWindows(): bool
    {
        return \DIRECTORY_SEPARATOR === '\\';
    }
}
