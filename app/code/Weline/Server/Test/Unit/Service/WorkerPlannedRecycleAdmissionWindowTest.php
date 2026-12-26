<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\WorkerResponseMemoryGuard;

require_once \dirname(__DIR__, 3) . '/bin/worker_runtime_common.php';

/**
 * 计划回收「等待 Master new-first 接班」窗口不得拒新；正式排水必须毫秒级快速返回且不误报 memory_pressure。
 */
final class WorkerPlannedRecycleAdmissionWindowTest extends TestCase
{
    protected function setUp(): void
    {
        WorkerResponseMemoryGuard::resetRetirementIntentForTests();
        WorkerResponseMemoryGuard::resetThresholdCache();
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(4 * 1024 * 1024 * 1024);
        // 充足余量模拟生产中 headroom=417MB > threshold=65MB 的误诊场景
        WorkerResponseMemoryGuard::setAdmissionMemoryHeadroomBytes(32 * 1024 * 1024);
        WorkerResponseMemoryGuard::setAdmissionMemoryHardFloorBytes(16 * 1024 * 1024);
    }

    protected function tearDown(): void
    {
        WorkerResponseMemoryGuard::resetRetirementIntentForTests();
        WorkerResponseMemoryGuard::resetThresholdCache();
    }

    public function testIntentOnlyStillAdmitsTrafficWhileAwaitingMaster(): void
    {
        WorkerResponseMemoryGuard::noteRetirementIntent();
        self::assertTrue(WorkerResponseMemoryGuard::retirementIntentNoted());
        self::assertFalse(WorkerResponseMemoryGuard::retirementDrainEnforced());

        $gate = WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate(false, 0);
        self::assertTrue($gate['admit'], 'await_master 等待接班期间必须继续正常接客');
        self::assertNull($gate['reason']);
    }

    public function testEnforcedDrainFailsFastWithoutMemoryMisreportOrQueueTimeout(): void
    {
        WorkerResponseMemoryGuard::noteRetirementDrainEnforced();

        $gate = WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate(true, 0);
        self::assertFalse($gate['admit']);
        self::assertFalse($gate['critical']);
        self::assertSame('retirement_draining', $gate['reason']);
        self::assertFalse($gate['compacted'], '已判排水的 worker 不为拒收做 STW compaction');

        $active = ['k' => ['is_sse_protocol' => false]];
        $waiters = [];
        $rejectReason = null;
        $t0 = \microtime(true);
        $admitted = wlsAwaitFiberAdmissionSlot($active, $waiters, 'k', 4, 5000, 25, null, 5000, $rejectReason);
        $elapsedMs = (\microtime(true) - $t0) * 1000;
        self::assertFalse($admitted);
        self::assertSame('retirement_draining', $rejectReason, '排水拒单不得被错误归类成 memory_pressure');
        self::assertLessThan(100.0, $elapsedMs, '排水态不得白等 5000ms 队列超时');

        $t1 = \microtime(true);
        $waitGate = wlsFiberAdmissionWaitForMemoryOrReject(5000, 25);
        $waitMs = (\microtime(true) - $t1) * 1000;
        self::assertFalse($waitGate['admit']);
        self::assertSame('retirement_draining', $waitGate['reason']);
        self::assertLessThan(100.0, $waitMs, 'unlimited maxActive 内存等待同样须立即放行退出');

        $resp = wlsFiberAdmissionUnavailableResponse('retirement_draining');
        self::assertStringContainsString('X-WLS-Admission: retirement_draining', $resp);
        self::assertStringContainsString('Retry-After: 0', $resp);

        // 未调用 noteAdmissionMemoryReject，准入内存拒绝计数保持 0（不污染 capacity scalars）
        self::assertSame(0, WorkerResponseMemoryGuard::capacityStatusScalars()['admission_memory_rejects']);
    }

    public function testWorkersSyncDrainEnforcementInMainLoopAndHandleDrainReason(): void
    {
        foreach (['worker.php', 'worker_ssl.php'] as $file) {
            $src = (string) \file_get_contents(\dirname(__DIR__, 3) . '/bin/' . $file);
            self::assertStringContainsString('WorkerResponseMemoryGuard::noteRetirementDrainEnforced();', $src);
            self::assertStringContainsString("'retirement_draining'", $src);
            self::assertStringContainsString("wlsFiberAdmissionUnavailableResponse('memory_pressure')", $src);
        }
    }
}
