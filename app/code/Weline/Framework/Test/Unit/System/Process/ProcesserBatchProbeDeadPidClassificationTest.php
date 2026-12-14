<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\System\Process;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\Process\Processer;

/**
 * Rolling reload preflight validates the exact managed lease and then asks the
 * OS for a batch command-line snapshot. A Worker can exit and be reaped between
 * those two steps while its lease file and Registry slot are still the previous
 * generation. That state is "process exited", not "identity unknown": the
 * lifecycle fence may prime bounded recovery only for the former.
 *
 * The fixture writes the same committed lease shape a real Worker leaves
 * behind for a PID that has already been reaped, so no process-table race or
 * production index mutation is involved.
 */
final class ProcesserBatchProbeDeadPidClassificationTest extends TestCase
{
    public function testBatchProbeClassifiesReapedLeasedPidAsExited(): void
    {
        if (\defined('IS_WIN') && IS_WIN) {
            self::markTestSkipped('POSIX managed lease fixture; Windows uses CIM identity.');
        }

        // A reaped child PID: proc_open + proc_close guarantees the PID is no
        // longer in the process table, exactly like a Worker reaped by Master.
        $process = \proc_open([PHP_BINARY, '-r', 'usleep(1000);'], [], $pipes);
        self::assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        \proc_close($process);
        self::assertGreaterThan(0, $pid);
        \usleep(100000);
        self::assertSame(
            Processer::PROCESS_STATE_EXITED,
            Processer::probeProcessState($pid, true),
            'fixture PID must be gone before the probe'
        );
        self::assertSame('', Processer::getProcessCommandLine($pid, true));

        $name = 'weline-test-dead-lease-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $identity = '--name=' . $name . ' --launch-id=' . $launchId;
        $leasePath = Processer::getPidFile($identity, $pid);
        $record = [
            'pid' => $pid,
            'time' => \time(),
            'date' => \date('Y-m-d H:i:s'),
            'pname' => $identity,
            'task_name' => $name,
            'record_version' => 2,
            'pname_key' => '--name=' . $name,
            'process_name' => $name,
            'launch_id' => $launchId,
            'epoch' => 1,
        ];
        self::assertNotFalse(
            \file_put_contents(
                $leasePath,
                \json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            )
        );

        try {
            self::assertNotSame([], Processer::getManagedProcessLeaseRecord($pid, $identity));

            $probes = Processer::probeManagedProcessIdentities([
                'worker#3' => [
                    'pid' => $pid,
                    'expected_process_name' => 'weline-wls-worker-http-test-3-9981-gdeadbeef',
                    'expected_launch_id' => $launchId,
                    'expected_pname' => $identity,
                ],
            ], true);

            $probe = $probes['worker#3'] ?? [];
            self::assertSame(Processer::PROCESS_STATE_EXITED, $probe['state'] ?? null);
            self::assertSame('process_exited', $probe['reason'] ?? null);
        } finally {
            @\unlink($leasePath);
        }
    }

    /**
     * A Worker that exited through its shutdown release removes the exact
     * lease record. The batch probe must still classify the reaped PID as
     * exited instead of assuming a live identity just because no lease exists.
     */
    public function testBatchProbeClassifiesReapedPidWithoutLeaseAsExited(): void
    {
        if (\defined('IS_WIN') && IS_WIN) {
            self::markTestSkipped('POSIX process-state fixture; Windows uses CIM identity.');
        }

        $process = \proc_open([PHP_BINARY, '-r', 'usleep(1000);'], [], $pipes);
        self::assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        \proc_close($process);
        self::assertGreaterThan(0, $pid);
        \usleep(100000);
        self::assertSame(
            Processer::PROCESS_STATE_EXITED,
            Processer::probeProcessState($pid, true),
            'fixture PID must be gone before the probe'
        );

        $name = 'weline-test-dead-no-lease-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $identity = '--name=' . $name . ' --launch-id=' . $launchId;

        $probes = Processer::probeManagedProcessIdentities([
            'worker#5' => [
                'pid' => $pid,
                'expected_process_name' => 'weline-wls-worker-http-test-5-9981-gdeadbeef',
                'expected_launch_id' => $launchId,
                'expected_pname' => $identity,
            ],
        ], true);

        $probe = $probes['worker#5'] ?? [];
        self::assertSame(Processer::PROCESS_STATE_EXITED, $probe['state'] ?? null);
        self::assertSame('process_exited', $probe['reason'] ?? null);
    }
}
