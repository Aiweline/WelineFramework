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
}
