<?php

declare(strict_types=1);

namespace Weline\Cron\test\Unit\Console\Cron\Task;

use PHPUnit\Framework\TestCase;
use Weline\Cron\Console\Cron\Task\Run;
use Weline\Framework\Setup\Lock\SetupDatabaseAccessLock;

final class CronPipelinedHandshakeTest extends TestCase
{
    public function testReadSharedHandoffPidNonBlockingProbe(): void
    {
        $token = \bin2hex(\random_bytes(16));
        $rp = new \ReflectionMethod(SetupDatabaseAccessLock::class, 'handoffPath');
        $path = (string)$rp->invoke(null, $token);

        SetupDatabaseAccessLock::cleanupSharedHandoff($token);
        try {
            self::assertSame(0, SetupDatabaseAccessLock::readSharedHandoffPid($token), '标记不存在时应非阻塞返回 0');

            \file_put_contents($path, 'pid=12345' . PHP_EOL);
            self::assertSame(12345, SetupDatabaseAccessLock::readSharedHandoffPid($token));

            \file_put_contents($path, 'garbage');
            self::assertSame(0, SetupDatabaseAccessLock::readSharedHandoffPid($token), '内容不完整时不误读 PID');
        } finally {
            SetupDatabaseAccessLock::cleanupSharedHandoff($token);
        }
    }

    public function testNonFinalSweepDoesNotBlockOnUnreadyChildren(): void
    {
        $token = \bin2hex(\random_bytes(16));
        SetupDatabaseAccessLock::cleanupSharedHandoff($token);
        $run = (new \ReflectionClass(Run::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(Run::class, 'advancePendingManagedLaunches');

        $pending = [[
            'task_id' => 999999999,
            'execute_name' => 'unit_test_nonblock_probe',
            'run_start' => sprintf('%.6F', microtime(true)),
            'handoff_token' => $token,
            'pid' => 999999,
            'spawned_mono' => microtime(true),
        ]];

        try {
            $t0 = microtime(true);
            $m->invokeArgs($run, [&$pending, false]);
            $elapsedMs = (microtime(true) - $t0) * 1000;

            self::assertLessThan(50.0, $elapsedMs, '非收尾扫描对未就绪子进程必须立即返回，不得原地死等');
            self::assertCount(1, $pending, '未超时且未就绪的子任务应保留在待处理队列中');
        } finally {
            SetupDatabaseAccessLock::cleanupSharedHandoff($token);
        }
    }

    public function testPipelinedDispatchKeepsPidCasBeforeGoDecisionFence(): void
    {
        $src = (string)\file_get_contents(\dirname(__DIR__, 5) . '/Console/Cron/Task/Run.php');
        self::assertStringContainsString('advancePendingManagedLaunches($pendingLaunches, false);', $src);
        self::assertStringContainsString('advancePendingManagedLaunches($pendingLaunches, true);', $src);
        self::assertStringContainsString('if (!$serializeManagedChildren && !$manualSse) {', $src);

        // 在 advancePendingManagedLaunches 方法体内，PID CAS（updateTaskIf）必须先于发 GO。
        $start = \strpos($src, 'private function advancePendingManagedLaunches(');
        self::assertIsInt($start);
        $body = \substr($src, $start);
        $casPos = \strpos($body, '$pidStored = $this->updateTaskIf([');
        $goPos = \strpos($body, 'SetupDatabaseAccessLock::publishSharedHandoffDecision($token, true)');
        self::assertIsInt($casPos);
        self::assertIsInt($goPos);
        self::assertLessThan($goPos, $casPos, '必须先写 PID 到数据库围栏成功，再发布 GO 给子进程');
    }
}
