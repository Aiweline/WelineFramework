<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\TeamDispatchService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * 派单转述补投（BUG-12）
 *
 * 每分钟扫最近的 dispatch_result 回报：同会话缺 dispatch_relay 转述即补投。
 * triggerRelayTurn 排水失败/并发护栏命中会永久丢失转述（实测 task#254 完成
 * 恰逢 interrupt 回合在途，relay 静默放弃），本任务提供持久化兜底——
 * 用户承诺的「第一时间转述」从一次性尝试变为必然到达（忙则下轮再试）。
 */
class RelaySweepRunner implements CronTaskInterface
{
    public function name(): string
    {
        return '派单转述补投';
    }

    public function execute_name(): string
    {
        return 'agent_relay_sweep_runner';
    }

    public function tip(): string
    {
        return '扫缺转述的派单回报补投转述回合（排水失败兜底，防永久丢失）';
    }

    public function cron_time(): string
    {
        return '* * * * *';
    }

    public function unlock_timeout(int $minute = 10): int
    {
        return $minute;
    }

    public function execute(): string
    {
        $stats = ObjectManager::getInstance(TeamDispatchService::class)->sweepPendingRelays();
        return sprintf(
            'relay sweep scanned=%d relayed=%d skipped=%d',
            $stats['scanned'] ?? 0,
            $stats['relayed'] ?? 0,
            $stats['skipped'] ?? 0
        );
    }
}
