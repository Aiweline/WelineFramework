<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\Process\Processer;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\Contract\ServiceContext;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\Control\ControlPlaneServerInterface;
use Weline\Server\Service\Provider\WorkerProvider;
use Weline\Server\Service\ServiceOrchestrator;
use Weline\Server\Service\Runtime\RuntimeSelection;

/**
 * SSL_CERT_RELOAD laggard fail-stop 槽位回收闭环测试。
 *
 * 生产缺陷链：
 * fail-stop 将实例置为 STOPPING 后仅做 50ms 退出验证；released=false 时 finalize 直接 return，
 * 既不置 FAILED 也不排复活；随后进程退出断连被 handleIpcDisconnect 当作「Master 编排停机」跳过；
 * 自检 isDeadRoleSlotEligibleForImmediateReconciliation 又排除 STOPPING。
 * 结果槽位永久滞留 STOPPING，Worker 池随 15 分钟一轮的证书重放单调缩水直至无可用 Worker。
 */
final class ServiceOrchestratorTlsFailStopRecoveryTest extends TestCase
{
    private ServiceOrchestrator $orchestrator;

    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()->setStdoutEnabled(false)->setFileEnabled(false);

        $this->orchestrator = new ServiceOrchestrator();
        $this->orchestrator->getRegistry()->registerProvider(new WorkerProvider());
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    public function testUnverifiedReplacementFailStopHandsOffToResurrectQueueInsteadOfOrphaningStopping(): void
    {
        $deadPid = $this->findDeadPid();
        $instance = $this->makeFailStopInstance(1, $deadPid, ServiceInstance::STATE_STOPPING);
        $this->orchestrator->getRegistry()->addInstance($instance);

        $outcome = $this->invokeFinalizeFailStop($instance, false, true);

        self::assertFalse((bool)($outcome['released'] ?? true), '进程未证明退出时 released 必须如实为 false');
        self::assertTrue(
            (bool)($outcome['replacement_queued'] ?? false),
            '替换语义的 fail-stop 未当场取得退出证明时，必须把补位责任移交复活队列，不能丢弃成孤儿 STOPPING',
        );

        $key = $instance->getKey();
        $queue = $this->readPrivate($this->orchestrator, 'resurrectQueue');
        self::assertArrayHasKey($key, $queue);
        self::assertTrue((bool)$queue[$key]['delayed'], '复活项必须带 delayed=true，经冻结 lease 退出 fence 后才拉起新进程');
        self::assertSame($deadPid, (int)$queue[$key]['pid'], '复活项必须保存冻结 lease PID，禁止拉起期间误杀新进程');
        self::assertGreaterThanOrEqual(12, (int)$queue[$key]['max_fence_attempts'], '慢退出场景需足够 fence 重试预算');
        self::assertSame(
            ServiceInstance::STATE_FAILED,
            $this->orchestrator->getRegistry()->getInstance('worker', 1)?->state,
            '已移交复活队列的槽位不得继续滞留 STOPPING',
        );
    }

    public function testUnverifiedContainmentFailStopWithoutReplacementStaysFailClosed(): void
    {
        $deadPid = $this->findDeadPid();
        $instance = $this->makeFailStopInstance(2, $deadPid, ServiceInstance::STATE_STOPPING, false);
        $this->orchestrator->getRegistry()->addInstance($instance);

        $outcome = $this->invokeFinalizeFailStop($instance, false, false);

        self::assertFalse((bool)($outcome['released'] ?? true));
        self::assertSame([], $this->readPrivate($this->orchestrator, 'resurrectQueue'), '安全隔离 containment 不得自动拉起替换进程');
    }

    public function testIpcDisconnectOfFailStopStoppingSlotSchedulesReplacementInsteadOfSkipping(): void
    {
        $deadPid = $this->findDeadPid();
        $instance = $this->makeFailStopInstance(1, $deadPid, ServiceInstance::STATE_STOPPING);
        $instance->ipcClientId = 4321;
        $this->orchestrator->getRegistry()->addInstance($instance);

        $server = $this->createMock(ControlPlaneServerInterface::class);
        $this->orchestrator->handleIpcDisconnect(
            4321,
            ['disconnect_reason' => 'eof', 'address' => '127.0.0.1', 'state' => 'registered', 'role' => 'worker'],
            $server,
        );

        $queue = $this->readPrivate($this->orchestrator, 'resurrectQueue');
        self::assertArrayHasKey($instance->getKey(), $queue, 'fail-stop STOPPING 断连不得按普通优雅停机跳过复活');
        self::assertSame(ServiceInstance::STATE_FAILED, $instance->state);
        self::assertNull($instance->ipcClientId);
    }

    public function testIpcDisconnectOfOrdinaryGracefulStoppingSlotStillDoesNotResurrect(): void
    {
        $instance = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 5,
            epoch: 1,
            launchId: 'graceful-launch-5',
            pid: $this->findDeadPid(),
            port: 16314,
            state: ServiceInstance::STATE_STOPPING,
            ipcClientId: 5432,
        );
        $this->orchestrator->getRegistry()->addInstance($instance);

        $server = $this->createMock(ControlPlaneServerInterface::class);
        $this->orchestrator->handleIpcDisconnect(
            5432,
            ['disconnect_reason' => 'eof', 'address' => '127.0.0.1', 'state' => 'ready', 'role' => 'worker'],
            $server,
        );

        self::assertSame([], $this->readPrivate($this->orchestrator, 'resurrectQueue'), '普通优雅停机 STOPPING 必须保持原跳过语义，防双实例');
        self::assertSame(ServiceInstance::STATE_STOPPING, $instance->state);
    }

    public function testReconcileRoleSlotGapsReclaimsDeadFailStopStoppingSlotButNeverTouchesLiveProcess(): void
    {
        $this->writePrivate($this->orchestrator, 'context', $this->createContext());
        $this->writePrivate($this->orchestrator, 'running', true);
        $this->writePrivate($this->orchestrator, 'desiredState', [ControlMessage::ROLE_WORKER => 2]);

        $deadPid = $this->findDeadPid();
        $deadInstance = $this->makeFailStopInstance(1, $deadPid, ServiceInstance::STATE_STOPPING);
        $deadInstance->setMeta('tls_reload_fail_stop_monotonic', self::monotonicSeconds() - 30.0);
        $this->orchestrator->getRegistry()->addInstance($deadInstance);

        // 活进程槽位：即使年龄大也绝不能按死槽回收（防双实例与误杀）。
        $liveInstance = $this->makeFailStopInstance(2, (int)\getmypid(), ServiceInstance::STATE_STOPPING);
        $liveInstance->setMeta('tls_reload_fail_stop_monotonic', self::monotonicSeconds() - 30.0);
        $this->orchestrator->getRegistry()->addInstance($liveInstance);

        $reconcile = new \ReflectionMethod(ServiceOrchestrator::class, 'reconcileRoleSlotGaps');
        $reconcile->invoke($this->orchestrator, ControlMessage::ROLE_WORKER);

        $queue = $this->readPrivate($this->orchestrator, 'resurrectQueue');
        self::assertArrayHasKey($deadInstance->getKey(), $queue, '自检必须回收进程已确认退出的 fail-stop STOPPING 槽位并补位');
        self::assertArrayNotHasKey($liveInstance->getKey(), $queue, '进程仍存活的 fail-stop 槽位绝不得自动补位制造双实例');
        self::assertSame(ServiceInstance::STATE_STOPPING, $liveInstance->state);
    }

    private function makeFailStopInstance(int $slot, int $pid, string $state, bool $replacement = true): ServiceInstance
    {
        $instance = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: $slot,
            epoch: 1,
            launchId: 'tls-failstop-launch-' . $slot,
            pid: $pid,
            port: 16314,
            state: $state,
            ipcClientId: null,
        );
        $instance->setMeta('slot_id', 'worker#' . $slot);
        $instance->setMeta('lease_id', 'tls-failstop-lease-' . $slot);
        $instance->setMeta('generation', 1);
        $instance->setMeta('tls_reload_fail_stop', true);
        $instance->setMeta('tls_reload_queue_replacement', $replacement);
        return $instance;
    }

    private function invokeFinalizeFailStop(ServiceInstance $instance, bool $released, bool $queueReplacement): array
    {
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'finalizeFailStoppedSslCertReloadTarget');
        $identity = [
            'slot_id' => $instance->getMeta('slot_id'),
            'lease_id' => $instance->getMeta('lease_id'),
            'generation' => 1,
            'instance_id' => $instance->instanceId,
            'role' => 'worker',
        ];
        $lease = [
            'pid' => (int)$instance->pid,
            'process_name' => 'weline-test-worker',
            'launch_id' => $instance->launchId,
            'expected_pname' => '--name=weline-test-worker',
            'expected_identity' => 'weline-test-worker',
            'validated' => true,
        ];
        return (array)$method->invoke(
            $this->orchestrator,
            $instance,
            $identity,
            $lease,
            $instance->ipcClientId,
            [
                'state' => Processer::PROCESS_STATE_RUNNING,
                'reason' => 'termination_failed_process_running',
                'terminated' => true,
            ],
            $released,
            $queueReplacement,
        );
    }

    private function createContext(): ServiceContext
    {
        return new ServiceContext(
            instanceName: 'failstop-test',
            epoch: 1,
            controlPort: 19982,
            masterPid: 1234,
            host: '127.0.0.1',
            mainPort: 8080,
            sslEnabled: false,
            sslCert: '',
            sslKey: '',
            runtimeSelection: RuntimeSelection::fromArray([
                'requested_topology' => 'auto',
                'effective_topology' => 'dispatcher',
                'topology_source' => 'unit-test',
                'os_family' => PHP_OS_FAMILY,
                'event_loop_driver' => 'select',
                'ssl_engine' => 'stream',
                'listener_mode' => 'single',
                'policy_compatible' => true,
                'reason_codes' => ['unit_test'],
                'reason' => 'unit test runtime selection',
            ]),
            daemon: true,
            debug: false,
            windowMode: false,
            envConfig: [
                'wls' => [
                    'edge' => ['adapter' => 'wls'],
                ],
            ],
            workerCount: 2,
            workerBasePort: 16314,
            workerPort: 16314,
        );
    }

    private function findDeadPid(): int
    {
        $proc = \proc_open('true', [], $pipes);
        if (\is_resource($proc)) {
            $pid = (int)\proc_get_status($proc)['pid'];
            \proc_close($proc);
            \usleep(50_000);
            if ($pid > 0 && Processer::probeProcessState($pid, true) === Processer::PROCESS_STATE_EXITED) {
                return $pid;
            }
        }
        for ($candidate = 4000000; $candidate < 4000200; $candidate++) {
            if (Processer::probeProcessState($candidate, true) === Processer::PROCESS_STATE_EXITED) {
                return $candidate;
            }
        }
        self::fail('无法取得确认已退出的测试 PID');
    }

    private static function monotonicSeconds(): float
    {
        return (float)\hrtime(true) / 1_000_000_000;
    }

    private function readPrivate(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }

    private function writePrivate(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
