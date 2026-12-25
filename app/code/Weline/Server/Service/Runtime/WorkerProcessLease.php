<?php

namespace Weline\Server\Service\Runtime;

use Weline\Framework\System\Process\Processer;

/**
 * Owns the exact Processer lease for one Worker generation.
 *
 * Worker launch commands carry private control-plane credentials, so only the
 * redacted stable identity is persisted. Registration happens in the child;
 * getmypid() is therefore the real PHP Worker PID on every platform, never a
 * POSIX launcher, PowerShell helper, cmd.exe, or other intermediate process.
 */
final class WorkerProcessLease
{
    private static int $pid = 0;
    private static string $processName = '';
    private static string $launchId = '';

    public static function register(string $processName, string $launchId, int $epoch): void
    {
        $processName = \trim($processName);
        $launchId = \trim($launchId);
        if ($processName === ''
            || \preg_match('/^[a-zA-Z0-9_.:@-]+$/D', $processName) !== 1
            || $launchId === ''
            || $epoch <= 0) {
            throw new \RuntimeException('Worker managed-process identity is incomplete or invalid.');
        }

        $pid = \getmypid();
        if (!\is_int($pid) || $pid <= 0) {
            throw new \RuntimeException('Worker managed-process PID is unavailable.');
        }

        $identity = '--name=' . $processName
            . ' --launch-id=' . \rawurlencode($launchId)
            . ' --epoch=' . $epoch;
        Processer::setPid($identity, $pid);
        self::$pid = $pid;
        self::$processName = $processName;
        self::$launchId = $launchId;
        // NOTE: The lease is deliberately NOT released from a shutdown function.
        // PHP runs shutdown handlers while the process is still alive; removing
        // the lease there breaks the invariant "a live managed process owns its
        // lease" and makes the Master's resurrection/reload identity fence see
        // RUNNING + missing lease -> managed_lease_record_missing_or_conflicting
        // -> stale_process_not_released (3 attempts) -> whole-batch turnover.
        // Master cleanup (cleanupInstancePidFile) after exit proof and the
        // periodic Processer::cleanupStalePidFiles() GC own lease removal once
        // the process is actually gone.
    }

    /**
     * Explicit lease release for callers that already hold exit proof.
     * Never call this while the current process is still running.
     */
    public static function release(): void
    {
        $pid = self::$pid;
        $processName = self::$processName;
        $launchId = self::$launchId;
        self::$pid = 0;
        self::$processName = '';
        self::$launchId = '';
        if ($pid <= 0 || $processName === '' || $launchId === '') {
            return;
        }

        try {
            Processer::removeManagedProcessLeaseRecord($pid, $processName, $launchId);
        } catch (\Throwable $throwable) {
            \error_log('[WorkerProcessLease] release failed: ' . $throwable->getMessage());
        }
    }
}
