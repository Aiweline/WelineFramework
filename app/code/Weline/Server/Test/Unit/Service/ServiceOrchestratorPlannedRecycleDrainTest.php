<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\Contract\ServiceContext;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\Control\ControlPlaneServerInterface;
use Weline\Server\Service\Provider\WorkerProvider;
use Weline\Server\Service\Runtime\RuntimeSelection;
use Weline\Server\Service\ServiceOrchestrator;

final class ServiceOrchestratorPlannedRecycleDrainTest extends TestCase
{
    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()->setStdoutEnabled(false)->setFileEnabled(false);
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    public function testOnlineWorkerCanFinishAcceptedRequestsBeforePlannedRecycleResurrection(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'planned-drain-generation',
            pid: 98765432,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 271,
        );
        $worker->setMeta('slot_id', 'worker#1');
        $worker->setMeta('lease_id', 'planned-drain-generation');
        $worker->setMeta('generation', 1);
        $orchestrator->getRegistry()->addInstance($worker);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );

        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
            $orchestrator,
            ['reason' => 'max_requests_recycle:worker=1,requests=100031,limit=100000', 'code' => 0],
            271,
        );

        self::assertSame(ServiceInstance::STATE_READY, $worker->state);
        self::assertTrue($worker->getMeta('autonomous_exit_pending'));
        self::assertTrue($worker->getMeta('autonomous_exit_planned_recycle'));
        self::assertSame([], (new \ReflectionProperty(ServiceOrchestrator::class, 'resurrectQueue'))->getValue($orchestrator));

        $report = ControlMessage::drainCompletionReport(
            outcome: ControlMessage::DRAIN_OUTCOME_NATURAL,
            elapsedSeconds: 18.0,
            softDeadlineSeconds: 119.0,
            hardDeadlineSeconds: 120.0,
            observed: [
                'connections' => 0,
                'active_requests' => 0,
                'long_lived_connections' => 0,
                'sse_connections' => 0,
                'websocket_connections' => 0,
                'http2_connections' => 0,
            ],
        );
        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleDrainingComplete'))->invoke(
            $orchestrator,
            ['reason' => 'drain_or_reload:worker=1', 'drain' => $report],
            271,
        );

        self::assertTrue($worker->getMeta('autonomous_exit_planned_recycle'));
        self::assertSame(ServiceInstance::STATE_FAILED, $worker->state);
        self::assertArrayHasKey(
            'worker:1',
            (new \ReflectionProperty(ServiceOrchestrator::class, 'resurrectQueue'))->getValue($orchestrator),
        );
    }

    public function testAbnormalExitCodeDoesNotHoldAutonomousRecovery(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'abnormal-generation',
            pid: 98765432,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 272,
        );
        $worker->setMeta('slot_id', 'worker#1');
        $worker->setMeta('lease_id', 'abnormal-generation');
        $worker->setMeta('generation', 1);
        $orchestrator->getRegistry()->addInstance($worker);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );

        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
            $orchestrator,
            ['reason' => 'max_requests_recycle:worker=1,requests=100031,limit=100000', 'code' => 7],
            272,
        );

        self::assertSame(ServiceInstance::STATE_FAILED, $worker->state);
        self::assertArrayHasKey(
            'worker:1',
            (new \ReflectionProperty(ServiceOrchestrator::class, 'resurrectQueue'))->getValue($orchestrator),
        );
    }

    /**
     * @dataProvider plannedRecycleReasonProvider
     */
    public function testPlannedRecycleReasonsHoldOnlineWithoutImmediateResurrection(string $reason): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'planned-reason-generation',
            pid: 98765432,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 281,
        );
        $worker->setMeta('slot_id', 'worker#1');
        $worker->setMeta('lease_id', 'planned-reason-generation');
        $worker->setMeta('generation', 1);
        $orchestrator->getRegistry()->addInstance($worker);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );

        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
            $orchestrator,
            ['reason' => $reason, 'code' => 0],
            281,
        );

        self::assertSame(ServiceInstance::STATE_READY, $worker->state);
        self::assertTrue($worker->getMeta('autonomous_exit_planned_recycle'));
        self::assertSame([], (new \ReflectionProperty(ServiceOrchestrator::class, 'resurrectQueue'))->getValue($orchestrator));
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function plannedRecycleReasonProvider(): array
    {
        return [
            'max_requests' => ['max_requests_recycle:worker=1,requests=100000,limit=100000'],
            'memory_pressure' => ['memory_pressure_drain:worker=1,memory=200MB'],
            'memory_pressure_restart' => ['memory_pressure_restart:worker=1,memory=240MB'],
            'zend_mm_ratchet' => ['zend_mm_ratchet:worker=1,used=90MB,real=120MB'],
            // D-FW-27b 阶段二：overflow 转 planned 族后 master 必须同步认定，
            // 否则造不出 surge 替身、await-master 12s 后 self-drain 无替班。
            'fiber_output_buffer_overflow' => ['fiber_output_buffer_overflow:worker=1,used=950MB,real=1010MB'],
        ];
    }

    public function testDrainFirstGrantDoesNotEmitDrainBeforeControlPlaneReady(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $sent = [];
        $control = $this->createMock(ControlPlaneServerInterface::class);
        $control->method('sendTo')->willReturnCallback(
            static function (int $clientId, string $message) use (&$sent): bool {
                $sent[] = [$clientId, \json_decode($message, true)];
                return true;
            }
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'controlServer'))->setValue($orchestrator, $control);
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'drain-first-generation',
            pid: 98765432,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 291,
        );
        $orchestrator->getRegistry()->addInstance($worker);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );

        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
            $orchestrator,
            ['reason' => 'memory_pressure_drain:worker=1,memory=200MB', 'code' => 0],
            291,
        );

        // Without Direct new-first context, grant falls back to drain-first and emits TYPE_DRAIN.
        self::assertCount(1, $sent);
        self::assertSame(ControlMessage::TYPE_DRAIN, $sent[0][1]['type'] ?? null);
        self::assertSame(ServiceInstance::STATE_READY, $worker->state);
        self::assertSame([], (new \ReflectionProperty(ServiceOrchestrator::class, 'resurrectQueue'))->getValue($orchestrator));
    }

    public function testReconcileDesiredStateRetainsPlannedRecycleSurge(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $canonical = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'canonical-gen',
            pid: 111,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 1,
        );
        $surge = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 100,
            epoch: 1,
            launchId: 'surge-gen',
            pid: 222,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 2,
        );
        $surge->setMeta('planned_recycle_surge', true);
        $surge->setMeta('planned_recycle_surge_retain', true);
        $surge->setMeta('planned_recycle_retiring_id', 1);
        $orchestrator->getRegistry()->addInstance($canonical);
        $orchestrator->getRegistry()->addInstance($surge);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );
        $ctx = new ServiceContext(
            instanceName: 'planned-recycle-test',
            epoch: 1,
            controlPort: 26999,
            masterPid: 1,
            host: '127.0.0.1',
            mainPort: 8080,
            sslEnabled: false,
            sslCert: '',
            sslKey: '',
            runtimeSelection: RuntimeSelection::fromArray([
                'requested_topology' => 'direct',
                'effective_topology' => 'direct',
                'topology_source' => 'unit-test',
                'os_family' => PHP_OS_FAMILY,
                'event_loop_driver' => 'select',
                'ssl_engine' => 'stream',
                'listener_mode' => 'shared_fd',
                'policy_compatible' => true,
                'reason_codes' => ['unit_test'],
                'reason' => 'planned recycle retain unit test',
            ]),
            daemon: false,
            debug: false,
            windowMode: false,
            envConfig: [
                'wls' => [
                    'edge' => ['adapter' => 'wls'],
                    'public_origin' => 'http://127.0.0.1:8080',
                ],
            ],
            httpRedirectPort: 0,
            workerCount: 1,
            workerBasePort: 19986,
            workerPort: 19986,
            publicHost: '127.0.0.1',
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'context'))->setValue($orchestrator, $ctx);

        (new \ReflectionMethod(ServiceOrchestrator::class, 'reconcileDesiredState'))->invoke($orchestrator);

        self::assertNotNull(
            $orchestrator->getRegistry()->getInstance(ControlMessage::ROLE_WORKER, 100),
            'planned recycle surge with retain must survive desired-state excess reclaim',
        );
    }

    public function testSimultaneousRequestCountRecyclesDrainOnlyOneWorker(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $sent = [];
        $control = $this->createMock(ControlPlaneServerInterface::class);
        $control->method('sendTo')->willReturnCallback(
            static function (int $clientId, string $message) use (&$sent): bool {
                $sent[] = [$clientId, \json_decode($message, true)];
                return true;
            }
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'controlServer'))->setValue($orchestrator, $control);
        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            $orchestrator->getRegistry()->addInstance(new ServiceInstance(
                role: ControlMessage::ROLE_WORKER,
                instanceId: $id,
                epoch: 1,
                launchId: 'recycle-generation-' . $id,
                pid: 98765430 + $id,
                port: 19986,
                state: ServiceInstance::STATE_READY,
                ipcClientId: $clientId,
            ));
        }
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 2],
        );

        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
                $orchestrator,
                ['reason' => "max_requests_recycle:worker={$id},requests=100000,limit=100000", 'code' => 0],
                $clientId,
            );
        }

        self::assertCount(1, $sent);
        self::assertSame(271, $sent[0][0]);
        self::assertSame(ControlMessage::TYPE_DRAIN, $sent[0][1]['type'] ?? null);

        $replacement = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'recycle-replacement-1',
            pid: 98765531,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 273,
        );
        $orchestrator->getRegistry()->addInstance($replacement);
        (new \ReflectionMethod(ServiceOrchestrator::class, 'advancePlannedWorkerRecycleAfterReady'))
            ->invoke($orchestrator, $replacement);

        self::assertCount(2, $sent);
        self::assertSame(272, $sent[1][0]);
        self::assertSame(ControlMessage::TYPE_DRAIN, $sent[1][1]['type'] ?? null);
    }

    public function testNewFirstPlannedRecycleDrainsOnlyAfterSurgeReady(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $sent = [];
        $control = $this->createMock(ControlPlaneServerInterface::class);
        $control->method('sendTo')->willReturnCallback(
            static function (int $clientId, string $message) use (&$sent): bool {
                $sent[] = [$clientId, \json_decode($message, true)];
                return true;
            }
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'controlServer'))->setValue($orchestrator, $control);

        $retiring = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'ready-before-drain-retiring',
            pid: 98765001,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 401,
        );
        $surge = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 100,
            epoch: 1,
            launchId: 'ready-before-drain-surge',
            pid: 98765002,
            port: 19986,
            state: ServiceInstance::STATE_STARTING,
            ipcClientId: 402,
        );
        $surge->setMeta('planned_recycle_surge', true);
        $surge->setMeta('planned_recycle_surge_retain', true);
        $surge->setMeta('planned_recycle_retiring_id', 1);
        $orchestrator->getRegistry()->addInstance($retiring);
        $orchestrator->getRegistry()->addInstance($surge);
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 1],
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'activePlannedWorkerRecycle'))->setValue(
            $orchestrator,
            [
                'instance_id' => 1,
                'pid' => 98765001,
                'phase' => 'waiting_surge',
                'surge_id' => 100,
                'started_at' => \microtime(true),
            ],
        );

        // READY-before-DRAIN: while surge is not READY, no TYPE_DRAIN.
        self::assertSame([], $sent);

        $surge->state = ServiceInstance::STATE_READY;
        $orchestrator->getRegistry()->updateInstance($surge);
        (new \ReflectionMethod(ServiceOrchestrator::class, 'advancePlannedWorkerRecycleAfterReady'))
            ->invoke($orchestrator, $surge);

        self::assertCount(1, $sent);
        self::assertSame(401, $sent[0][0]);
        self::assertSame(ControlMessage::TYPE_DRAIN, $sent[0][1]['type'] ?? null);
        $active = (new \ReflectionProperty(ServiceOrchestrator::class, 'activePlannedWorkerRecycle'))
            ->getValue($orchestrator);
        self::assertSame('draining', $active['phase'] ?? null);
        self::assertSame(100, (int)($active['surge_id'] ?? 0));
    }

    public function testReplacementReadyDoesNotReleaseSlotWhileRetiringPidAlive(): void
    {
        // wls-rolling-drain 2026-12-08 core semantic regression guard:
        // replacement READY alone must NOT release the drain slot; only exit
        // confirmation (draining_complete / client_exited / PID death) may.
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $sent = [];
        $control = $this->createMock(ControlPlaneServerInterface::class);
        $control->method('sendTo')->willReturnCallback(
            static function (int $clientId, string $message) use (&$sent): bool {
                $sent[] = [$clientId, \json_decode($message, true)];
                return true;
            }
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'controlServer'))->setValue($orchestrator, $control);
        // Live pid: this very test process is guaranteed alive.
        $liveRetiringPid = \getmypid();
        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            $orchestrator->getRegistry()->addInstance(new ServiceInstance(
                role: ControlMessage::ROLE_WORKER,
                instanceId: $id,
                epoch: 1,
                launchId: 'rolling-generation-' . $id,
                pid: $id === 1 ? $liveRetiringPid : 98765430 + $id,
                port: 19986,
                state: ServiceInstance::STATE_READY,
                ipcClientId: $clientId,
            ));
        }
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 2],
        );

        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
                $orchestrator,
                ['reason' => "max_requests_recycle:worker={$id},requests=100000,limit=100000", 'code' => 0],
                $clientId,
            );
        }
        self::assertCount(1, $sent, 'only one concurrent drain');
        self::assertSame(271, $sent[0][0]);

        // Replacement takes over the canonical identity while the retiring pid
        // is STILL ALIVE — old behavior released the slot here (齐排 root cause).
        $replacement = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'rolling-replacement-1',
            pid: 98765531,
            port: 19986,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 273,
        );
        $orchestrator->getRegistry()->addInstance($replacement);
        (new \ReflectionMethod(ServiceOrchestrator::class, 'advancePlannedWorkerRecycleAfterReady'))
            ->invoke($orchestrator, $replacement);

        self::assertCount(1, $sent, 'slot must be held while retiring pid alive — no second drain');
        $active = (new \ReflectionProperty(ServiceOrchestrator::class, 'activePlannedWorkerRecycle'))
            ->getValue($orchestrator);
        self::assertNotNull($active, 'active drain slot must survive replacement READY');
    }

    public function testDrainingCompleteReleasesSlotAndGrantsNext(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $sent = [];
        $control = $this->createMock(ControlPlaneServerInterface::class);
        $control->method('sendTo')->willReturnCallback(
            static function (int $clientId, string $message) use (&$sent): bool {
                $sent[] = [$clientId, \json_decode($message, true)];
                return true;
            }
        );
        (new \ReflectionProperty(ServiceOrchestrator::class, 'controlServer'))->setValue($orchestrator, $control);
        $liveRetiringPid = \getmypid();
        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            $worker = new ServiceInstance(
                role: ControlMessage::ROLE_WORKER,
                instanceId: $id,
                epoch: 1,
                launchId: 'release-generation-' . $id,
                pid: $id === 1 ? $liveRetiringPid : 98765430 + $id,
                port: 19986,
                state: ServiceInstance::STATE_READY,
                ipcClientId: $clientId,
            );
            $worker->setMeta('slot_id', 'worker#' . $id);
            $worker->setMeta('lease_id', 'release-generation-' . $id);
            $worker->setMeta('generation', 1);
            $orchestrator->getRegistry()->addInstance($worker);
        }
        (new \ReflectionProperty(ServiceOrchestrator::class, 'desiredState'))->setValue(
            $orchestrator,
            [ControlMessage::ROLE_WORKER => 2],
        );

        foreach ([1 => 271, 2 => 272] as $id => $clientId) {
            (new \ReflectionMethod(ServiceOrchestrator::class, 'handleExitReason'))->invoke(
                $orchestrator,
                ['reason' => "max_requests_recycle:worker={$id},requests=100000,limit=100000", 'code' => 0],
                $clientId,
            );
        }
        self::assertCount(1, $sent);

        // Exit confirmation via draining_complete for worker#1 releases the
        // slot and grants worker#2 — the frozen lifecycle-serial contract.
        $report = ControlMessage::drainCompletionReport(
            outcome: ControlMessage::DRAIN_OUTCOME_NATURAL,
            elapsedSeconds: 20.0,
            softDeadlineSeconds: 119.0,
            hardDeadlineSeconds: 120.0,
            observed: [
                'connections' => 0,
                'active_requests' => 0,
                'long_lived_connections' => 0,
                'sse_connections' => 0,
                'websocket_connections' => 0,
                'http2_connections' => 0,
            ],
        );
        (new \ReflectionMethod(ServiceOrchestrator::class, 'handleDrainingComplete'))->invoke(
            $orchestrator,
            ['reason' => 'drain_or_reload:worker=1', 'drain' => $report],
            271,
        );

        self::assertCount(2, $sent, 'exit confirmation must grant the next queued drain');
        self::assertSame(272, $sent[1][0]);
        self::assertSame(ControlMessage::TYPE_DRAIN, $sent[1][1]['type'] ?? null);
    }

    public function testNewFirstGrantSourceOrdersWaitingSurgeBeforeDrain(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Service/ServiceOrchestrator.php',
        );
        self::assertStringContainsString("phase' => 'waiting_surge'", $source);
        self::assertStringContainsString("sendDrainForActivePlannedRecycle('surge_ready')", $source);
        self::assertStringContainsString('old_admission=unchanged', $source);
        self::assertStringContainsString('explicit drain-first degradation', $source);
        self::assertStringContainsString('phase=drain_first_grant', $source);
        // Pressure shrink fence must not silently become the only path: new-first
        // grant must park on waiting_surge before any drain_first fallback.
        $waitingPos = \strpos($source, "phase' => 'waiting_surge'");
        $drainFirstPos = \strpos($source, "sendDrainForActivePlannedRecycle('drain_first')");
        self::assertNotFalse($waitingPos);
        self::assertNotFalse($drainFirstPos);
        self::assertLessThan($drainFirstPos, $waitingPos);
    }
}
