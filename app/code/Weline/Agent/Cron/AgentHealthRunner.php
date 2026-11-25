<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\AgentHealthService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体全流程健康巡检（常驻 cron）
 *
 * 每 5 分钟：收割僵尸 running/queued 任务与流程运行、孤儿节点运行，
 * 回收 disabled 流程的在途运行与节点巡检（级联收敛防 token 泄漏），
 * 并对单流程/全局 token 用量异常写 monitor_alert 告警。
 * 原 reapStaleTasks 仅在监控/会话读路径顺带触发，此处转为常驻。
 */
class AgentHealthRunner implements CronTaskInterface
{
    public function name(): string
    {
        return '智能体健康巡检';
    }

    public function execute_name(): string
    {
        return 'agent_health_runner';
    }

    public function tip(): string
    {
        return '收割僵尸任务/流程运行，disabled 流程级联取消+停巡检，token 异常告警';
    }

    public function cron_time(): string
    {
        return '*/5 * * * *';
    }

    public function unlock_timeout(int $minute = 10): int
    {
        return $minute;
    }

    public function execute(): string
    {
        $stats = ObjectManager::getInstance(AgentHealthService::class)->sweep();
        $line = 'health ' . json_encode($stats, JSON_UNESCAPED_UNICODE);
        $reaped = array_sum(array_map('intval', $stats));
        if ($reaped > 0) {
            error_log('[Weline_Agent] AgentHealthRunner ' . $line);
        }
        return $line;
    }
}
