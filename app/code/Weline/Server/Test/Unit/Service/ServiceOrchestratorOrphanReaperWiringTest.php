<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\Provider\WorkerProvider;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * Master 侧孤儿 worker 收割接线测试（行为级）。
 *
 * 缺陷：Master 的 drain 链 / liveness 审计 / 滚动看门狗全部按注册表驱动，
 * 从未注册的进程（出生即 ipc_connect_failed 或 Master 重启前的旧代 worker）
 * 无人收割——生产实证 pid=550022 空转 4h43m+。
 *
 * 验收：
 * - reapOrphanedWorkerProcesses 存在，可注入进程快照；
 * - 未注册+超龄+实例匹配的 fake pid 连续两轮后进入 signaled 名单；
 * - 注册表内 pid、跨实例进程、年轻进程永不被 signal。
 * 注：测试用不存在的高 pid（posix_kill 对其返回 false 无副作用）。
 */
final class ServiceOrchestratorOrphanReaperWiringTest extends TestCase
{
    private const FAKE_PID = 49999990;
    private const FAKE_PID2 = 49999991;

    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()->setStdoutEnabled(false)->setFileEnabled(false);
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    private function orphanProc(int $pid, int $age = 16000, string $instance = 'default'): array
    {
        return [
            'pid' => $pid,
            'ppid' => 1,
            'age_seconds' => $age,
            'cmdline' => 'php /path/worker_ssl.php weline-wls-worker-ssl-default-' . $instance . ' --port=16314',
        ];
    }

    public function testReaperMethodExistsAndAcceptsInjectedSnapshot(): void
    {
        $orchestrator = new ServiceOrchestrator();
        self::assertTrue(
            \method_exists($orchestrator, 'reapOrphanedWorkerProcesses'),
            'ServiceOrchestrator 必须暴露 reapOrphanedWorkerProcesses（Master 侧孤儿收割兜底）'
        );
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'reapOrphanedWorkerProcesses');
        $result = $method->invoke($orchestrator, [], 'default');
        self::assertIsArray($result);
        self::assertArrayHasKey('signaled', $result);
        self::assertSame([], $result['signaled'], '空快照不得 signal 任何进程');
    }

    public function testOrphanSignaledOnlyAfterTwoConsecutiveSightings(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'reapOrphanedWorkerProcesses');

        $snapshot = [$this->orphanProc(self::FAKE_PID)];
        // 第一轮：只目击不杀
        $round1 = $method->invoke($orchestrator, $snapshot, 'default');
        self::assertSame([], $round1['signaled'], '第一轮目击不得收割');
        // 第二轮：仍在 → 进入 signaled
        $round2 = $method->invoke($orchestrator, $snapshot, 'default');
        self::assertContains(self::FAKE_PID, $round2['signaled'], '两轮连续候选必须 signal');
    }

    public function testRegisteredPidIsNeverSignaled(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $worker = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 1,
            epoch: 1,
            launchId: 'liveness-test',
            pid: self::FAKE_PID2,
            port: 16314,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 77,
        );
        $orchestrator->getRegistry()->addInstance($worker);

        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'reapOrphanedWorkerProcesses');
        $snapshot = [$this->orphanProc(self::FAKE_PID2)];
        $method->invoke($orchestrator, $snapshot, 'default');
        $round2 = $method->invoke($orchestrator, $snapshot, 'default');
        self::assertNotContains(self::FAKE_PID2, $round2['signaled'], '注册表内 pid 永不收割');
    }

    public function testForeignInstanceAndYoungProcessAreSafe(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'reapOrphanedWorkerProcesses');
        $snapshot = [
            $this->orphanProc(self::FAKE_PID, 16000, 'amayum'),  // 跨实例
            $this->orphanProc(self::FAKE_PID2, 60),              // 年轻（60s < 宽限）
        ];
        $method->invoke($orchestrator, $snapshot, 'default');
        $round2 = $method->invoke($orchestrator, $snapshot, 'default');
        self::assertSame([], $round2['signaled'], '跨实例与年轻进程永不收割');
    }
}
