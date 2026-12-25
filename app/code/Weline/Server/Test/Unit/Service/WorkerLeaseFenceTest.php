<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\Process\Processer;
use Weline\Server\Service\Runtime\WorkerProcessLease;

/**
 * Regression tests for the resurrection-fence false positive:
 *
 * A Worker that released its managed lease while the process was still alive
 * (PHP shutdown handler) made the Master fence observe RUNNING + missing lease
 * -> managed_lease_record_missing_or_conflicting -> stale_process_not_released
 * -> whole-batch turnover -> "all workers were unavailable".
 *
 * Fix contract:
 *  1. WorkerProcessLease must not release its lease from a shutdown handler.
 *  2. The identity validator must fall back to the live OS identity when the
 *     lease record is absent instead of failing closed.
 */
final class WorkerLeaseFenceTest extends TestCase
{
    public function testWorkerLeaseSourceDoesNotRegisterShutdownRelease(): void
    {
        $file = (new \ReflectionClass(WorkerProcessLease::class))->getFileName();
        self::assertIsString($file);
        $source = (string)\file_get_contents($file);

        self::assertStringNotContainsString(
            'register_shutdown_function',
            $source,
            'WorkerProcessLease must not drop its lease while the process is still alive'
        );
    }

    public function testRegisterWritesLeaseAndExplicitReleaseRemovesIt(): void
    {
        $processName = 'weline-wls-worker-default-ptest-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $identity = '--name=' . $processName
            . ' --launch-id=' . \rawurlencode($launchId)
            . ' --epoch=1';

        try {
            WorkerProcessLease::register($processName, $launchId, 1);
            $leaseFile = Processer::getPidFile($identity, (int)\getmypid());
            self::assertFileExists($leaseFile, 'register() must publish the managed lease record');

            WorkerProcessLease::release();
            self::assertFileDoesNotExist($leaseFile, 'explicit release() must remove the lease');
        } finally {
            WorkerProcessLease::release();
        }
    }

    public function testValidatorFallsBackToLiveIdentityWhenLeaseRecordMissing(): void
    {
        $method = new \ReflectionMethod(Processer::class, 'validateManagedProcessIdentitySnapshot');
        $method->setAccessible(true);

        $pid = 2_000_000_777; // no lease file exists for this PID
        $processName = 'weline-wls-worker-default-ptest-1 --launch-id='
            . \str_repeat('a', 32) . ' --epoch=1';
        $launchId = \str_repeat('a', 32);
        $expectedPname = '--name=weline-wls-worker-default-ptest-1';

        $matched = $method->invoke(
            null,
            $pid,
            $processName,
            $launchId,
            $expectedPname,
            Processer::PROCESS_STATE_RUNNING,
            $processName
        );
        self::assertSame(Processer::PROCESS_STATE_RUNNING, $matched['state'] ?? null);
        self::assertSame('identity_match', $matched['reason'] ?? null);

        $mismatch = $method->invoke(
            null,
            $pid,
            $processName,
            $launchId,
            $expectedPname,
            Processer::PROCESS_STATE_RUNNING,
            'some-other-process-title'
        );
        self::assertSame(Processer::PROCESS_STATE_IDENTITY_MISMATCH, $mismatch['state'] ?? null);

        $unreadable = $method->invoke(
            null,
            $pid,
            $processName,
            $launchId,
            $expectedPname,
            Processer::PROCESS_STATE_RUNNING,
            ''
        );
        self::assertSame(Processer::PROCESS_STATE_UNKNOWN, $unreadable['state'] ?? null);
        self::assertSame('live_identity_unavailable', $unreadable['reason'] ?? null);
    }
}
