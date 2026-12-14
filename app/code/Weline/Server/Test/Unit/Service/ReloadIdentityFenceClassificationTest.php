<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\Process\Processer;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * Rolling reload freezes the Registry identity and the exact Processer lease
 * before draining a Worker. A Worker that exited and was reaped between its
 * Registry publication and this preflight leaves a valid lease for a PID that
 * no longer exists.
 *
 * The fence must classify that as "exited" so the bounded identity recovery
 * can restart the slot. Reporting "unknown/live_identity_unavailable" makes the
 * whole reload abort (canAwaitReloadWorkerIdentityRecovery rejects unknown/).
 */
final class ReloadIdentityFenceClassificationTest extends TestCase
{
    public function testDeadLeasedWorkerIsClassifiedExitedForRecovery(): void
    {
        if (\defined('IS_WIN') && IS_WIN) {
            self::markTestSkipped('POSIX managed lease fixture; Windows uses CIM identity.');
        }

        // Reaped child PID: gone from the process table, like a Worker Master
        // already reaped, while the lease file still holds the old generation.
        $process = \proc_open([PHP_BINARY, '-r', 'usleep(1000);'], [], $pipes);
        self::assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        \proc_close($process);
        self::assertGreaterThan(0, $pid);
        \usleep(100000);
        self::assertSame(Processer::PROCESS_STATE_EXITED, Processer::probeProcessState($pid, true));

        $name = 'weline-test-fence-dead-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $identity = '--name=' . $name . ' --launch-id=' . $launchId . ' --epoch=7';
        $leasePath = Processer::getPidFile($identity, $pid);
        self::assertNotFalse(\file_put_contents($leasePath, \json_encode([
            'pid' => $pid,
            'time' => \time(),
            'date' => \date('Y-m-d H:i:s'),
            'pname' => $identity,
            'task_name' => $name,
            'record_version' => 2,
            'pname_key' => '--name=' . $name,
            'process_name' => $name,
            'launch_id' => $launchId,
            'epoch' => 7,
        ], JSON_UNESCAPED_SLASHES)));

        $orchestrator = new ServiceOrchestrator();
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 3,
            epoch: 7,
            launchId: $launchId,
            pid: $pid,
            port: 25378,
            state: ServiceInstance::STATE_READY,
        );
        $worker->setMeta('process_name', $name);
        $worker->setMeta(
            'expected_process_identity',
            'weline-wls-worker-http-test-3-25378-g' . \substr(\hash('sha256', $launchId), 0, 12)
        );
        $orchestrator->getRegistry()->addInstance($worker);

        try {
            $capture = new \ReflectionMethod($orchestrator, 'captureReloadWorkerProcessLeases');
            $snapshot = $capture->invoke($orchestrator, [3]);
            self::assertIsArray($snapshot);

            self::assertSame(
                ['worker#3:' . Processer::PROCESS_STATE_EXITED . '/process_exited'],
                $snapshot['errors'] ?? null,
                'A reaped leased Worker must be reported exited, never unknown/live_identity_unavailable.'
            );
            self::assertSame([], $snapshot['leases'] ?? null);
        } finally {
            @\unlink($leasePath);
        }
    }

    /**
     * A Worker that exited through its shutdown release removes its managed
     * lease record, while Registry can still advertise the READY slot until the
     * IPC disconnect callback runs. The capture must classify that definitely
     * dead PID as exited (bounded recovery) instead of treating the missing
     * record as an unresolvable identity conflict.
     */
    public function testReapedWorkerWithoutLeaseRecordIsClassifiedExitedForRecovery(): void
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
        self::assertSame(Processer::PROCESS_STATE_EXITED, Processer::probeProcessState($pid, true));

        $name = 'weline-test-fence-dead-lease-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $orchestrator = new ServiceOrchestrator();
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 5,
            epoch: 7,
            launchId: $launchId,
            pid: $pid,
            port: 25379,
            state: ServiceInstance::STATE_READY,
        );
        $worker->setMeta('process_name', $name);
        $worker->setMeta(
            'expected_process_identity',
            'weline-wls-worker-http-test-5-25379-g' . \substr(\hash('sha256', $launchId), 0, 12)
        );
        $orchestrator->getRegistry()->addInstance($worker);

        $capture = new \ReflectionMethod($orchestrator, 'captureReloadWorkerProcessLeases');
        $snapshot = $capture->invoke($orchestrator, [5]);
        self::assertIsArray($snapshot);

        self::assertSame(
            ['worker#5:' . Processer::PROCESS_STATE_EXITED . '/process_exited'],
            $snapshot['errors'] ?? null,
            'A dead Worker whose lease was already released must be reported exited, not lease-missing.'
        );
        self::assertSame([], $snapshot['leases'] ?? null);
    }

    /**
     * The exited classification is only allowed when the OS says the PID is
     * gone. A live Worker whose lease is missing or belongs to another launch
     * generation must keep the original fail-closed reason: restarting that
     * slot could double-own the listener.
     */
    public function testLiveWorkerWithoutMatchingLeaseRecordStaysFailClosed(): void
    {
        if (\defined('IS_WIN') && IS_WIN) {
            self::markTestSkipped('POSIX managed lease fixture; Windows uses CIM identity.');
        }

        $process = \proc_open([PHP_BINARY, '-r', 'usleep(5000000);'], [], $pipes);
        self::assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        self::assertGreaterThan(0, $pid);

        $name = 'weline-test-fence-live-' . \bin2hex(\random_bytes(4));
        $launchId = \bin2hex(\random_bytes(16));
        $expectedPname = '--name=' . $name;
        $leasePath = Processer::getPidFile($expectedPname, $pid);
        $orchestrator = new ServiceOrchestrator();
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 7,
            epoch: 7,
            launchId: $launchId,
            pid: $pid,
            port: 25381,
            state: ServiceInstance::STATE_READY,
        );
        $worker->setMeta('process_name', $name);
        $worker->setMeta(
            'expected_process_identity',
            'weline-wls-worker-http-test-7-25381-g' . \substr(\hash('sha256', $launchId), 0, 12)
        );
        $orchestrator->getRegistry()->addInstance($worker);
        $capture = new \ReflectionMethod($orchestrator, 'captureReloadWorkerProcessLeases');

        try {
            $snapshot = $capture->invoke($orchestrator, [7]);
            self::assertSame(
                ['worker#7:managed_lease_record_missing_or_conflicting'],
                $snapshot['errors'] ?? null,
                'A live PID with no lease is ambiguous and must not be classified exited.'
            );

            self::assertNotFalse(\file_put_contents($leasePath, \json_encode([
                'pid' => $pid,
                'time' => \time(),
                'date' => \date('Y-m-d H:i:s'),
                'pname' => $expectedPname . ' --launch-id=' . \bin2hex(\random_bytes(16)),
                'task_name' => $name,
                'record_version' => 2,
                'pname_key' => $expectedPname,
                'process_name' => $name,
                'launch_id' => \bin2hex(\random_bytes(16)),
                'epoch' => 7,
            ], JSON_UNESCAPED_SLASHES)));

            $snapshot = $capture->invoke($orchestrator, [7]);
            self::assertSame(
                ['worker#7:identity_mismatch/recorded_launch_id_mismatch'],
                $snapshot['errors'] ?? null,
                'A live PID whose lease belongs to another launch must stay fail-closed.'
            );
        } finally {
            @\unlink($leasePath);
            \proc_terminate($process, 9);
            \proc_close($process);
        }
    }

    /**
     * The identity retry is read-only: a mismatched live identity may be a
     * transient generation transition, but a steady READY slot must stay
     * fail-closed. Retrying never authorizes a signal or a replacement.
     */
    public function testIdentityMismatchRetriesOnlyWhileSlotIsTransitioning(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $canAwait = new \ReflectionMethod($orchestrator, 'canAwaitReloadWorkerIdentityRecovery');
        $errors = ['worker#6:identity_mismatch/live_identity_mismatch'];

        $ready = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 6,
            epoch: 7,
            launchId: \bin2hex(\random_bytes(16)),
            pid: \getmypid(),
            port: 25380,
            state: ServiceInstance::STATE_READY,
        );
        $orchestrator->getRegistry()->addInstance($ready);
        self::assertFalse(
            $canAwait->invoke($orchestrator, $errors),
            'A steady READY identity mismatch must abort the reload instead of looping.'
        );

        $ready->state = ServiceInstance::STATE_STARTING;
        $orchestrator->getRegistry()->updateInstance($ready);
        self::assertTrue(
            $canAwait->invoke($orchestrator, $errors),
            'A transitioning slot may be re-probed for a bounded window; no signal is sent.'
        );
    }
}
