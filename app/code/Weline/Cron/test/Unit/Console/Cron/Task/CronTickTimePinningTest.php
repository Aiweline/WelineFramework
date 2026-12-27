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

        self::assertStringContainsString("(\$_SERVER['REQUEST_TIME'] ?? 0)", $source, 'tick 基准必须优先用进程启动时间以兼容 .sh 48s 错峰');
        $pinPos = \strpos($source, '$taskRunTickAt = $requestTime > 0 ? $requestTime : \time();');
        $loopPos = \strpos($source, 'foreach ($tasks as $key => $taskModel)');
        self::assertIsInt($pinPos, '必须在循环前钉住本轮调度 tick 时间戳');
        self::assertIsInt($loopPos);
        self::assertLessThan($loopPos, $pinPos, '钉住 tick 时间必须发生在任务遍历循环之前');

        self::assertStringContainsString('$task_run_date = date(\'Y-m-d H:i:s\', $taskRunTickAt);', $source);
        self::assertStringNotContainsString('$task_run_date = date(\'Y-m-d H:i:s\');', $source, '禁止在循环里按实时时间重算 task_run_date');
        self::assertStringContainsString('getNextRunDate($task_run_date)', $source);
        self::assertStringContainsString('getPreviousRunDate($task_run_date)', $source);
        self::assertStringContainsString('if ($forceTask || $misfireDue || $cron->isDue($task_run_date))', $source);
    }

    public function testMisfireCatchUpWindowLogic(): void
    {
        $m = new \ReflectionMethod(
            \Weline\Cron\Console\Cron\Task\Run::class,
            'isMisfireCatchUpDue',
        );
        $tz = \date_default_timezone_get();
        \date_default_timezone_set('Asia/Shanghai');
        try {
            // 场景：20:17 到期（17 */4 * * *），20:17 那分钟被 flock -n 整分钟丢弃；20:18:20 tick 补跑。
            $tickAt = \strtotime('2026-12-27 20:18:20');
            self::assertTrue($m->invoke(null, '2026-12-27 20:17:00', $tickAt, 600), '逾期 1 分多钟在 10 分钟窗口内应补跑');
            self::assertFalse($m->invoke(null, '2026-12-28 00:17:00', $tickAt, 600), 'next_run_date 已推进到未来（已 claim）绝不重复补跑');
            self::assertFalse($m->invoke(null, '2026-12-27 20:17:00', $tickAt, 0), '窗口配置为 0 时关闭补跑');
            // 超过 10 分钟窗口（如 20:28:01 距 20:17 已超 10 分钟）不补跑低频任务
            $lateTick = \strtotime('2026-12-27 20:28:01');
            self::assertFalse($m->invoke(null, '2026-12-27 20:17:00', $lateTick, 600), '超出窗口不补跑，避免低频任务无限拖迟后补跑冲击');
            // 空值/0/非法日期安全返回 false
            self::assertFalse($m->invoke(null, '', $tickAt, 600));
            self::assertFalse($m->invoke(null, '0', $tickAt, 600));
            self::assertFalse($m->invoke(null, 'not-a-date', $tickAt, 600));
            // 恰好到期边界（next_run == tickAt，当 isDue 因秒数或表达式差异未命中时）：不重复补当前整分钟内已到期项由调用方 !$cron->isDue 前置保证，此处验证 nextTs > tickAt 不触发
            self::assertFalse($m->invoke(null, '2026-12-27 20:18:25', $tickAt, 600), '未来时点不提前触发');
        } finally {
            \date_default_timezone_set((string)$tz);
        }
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
