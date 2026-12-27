<?php

declare(strict_types=1);

namespace Weline\Cron\test\Unit\Console\Cron\Task;

use Cron\CronExpression;
use PHPUnit\Framework\TestCase;

final class CronTickTimePinningTest extends TestCase
{
    public function testRunPinsTickTimeBeforeLoopAndUsesItForAllDueChecks(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 5) . '/Console/Cron/Task/Run.php',
        );
        self::assertNotSame('', $source);

        $pinPos = \strpos($source, '$taskRunTickAt = \time();');
        $loopPos = \strpos($source, 'foreach ($tasks as $key => $taskModel)');
        self::assertIsInt($pinPos, '必须在循环前钉住本轮调度 tick 时间戳');
        self::assertIsInt($loopPos);
        self::assertLessThan($loopPos, $pinPos, '钉住 tick 时间必须发生在任务遍历循环之前');

        self::assertStringContainsString('$task_run_date = date(\'Y-m-d H:i:s\', $taskRunTickAt);', $source);
        self::assertStringNotContainsString('$task_run_date = date(\'Y-m-d H:i:s\');', $source, '禁止在循环里按实时时间重算 task_run_date');
        self::assertStringContainsString('getNextRunDate($task_run_date)', $source);
        self::assertStringContainsString('getPreviousRunDate($task_run_date)', $source);
    }

    public function testPinnedTickKeepsHalfHourTaskDueEvenWhenLoopReachesItAtMinuteOne(): void
    {
        $cron = new CronExpression('*/30 * * * *');
        // 模拟 19:00 整半点窗口：cron 脚本 sleep 21s 后 19:00:21 进入循环。
        $tickTime = \strtotime('2026-12-27 19:00:21');
        self::assertNotFalse($tickTime);

        // 前面大量 */5 子任务 spawn 耗了 74 秒，轮到该任务时墙钟已是 19:01:35。
        $wallClockWhenReached = \strtotime('2026-12-27 19:01:35');
        self::assertNotFalse($wallClockWhenReached);

        // 旧逻辑按循环实时时间判：误跳过，且 getPreviousRunDate 变成 19:00:00（线上实测指纹）。
        $wallClockStr = \date('Y-m-d H:i:s', $wallClockWhenReached);
        self::assertFalse($cron->isDue($wallClockStr));
        self::assertSame('2026-12-27 19:00:00', $cron->getPreviousRunDate($wallClockStr)->format('Y-m-d H:i:s'));

        // 新逻辑固定用本轮 tick 基准判：仍视为 19:00 本轮到期。
        $pinnedRunDate = \date('Y-m-d H:i:s', $tickTime);
        self::assertTrue($cron->isDue($pinnedRunDate));
        self::assertSame('2026-12-27 18:30:00', $cron->getPreviousRunDate($pinnedRunDate)->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-27 19:30:00', $cron->getNextRunDate($pinnedRunDate)->format('Y-m-d H:i:s'));
    }
}
