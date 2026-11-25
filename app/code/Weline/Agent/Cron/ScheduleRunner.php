<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Cron\CronTaskInterface;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Model\AgentScheduleLog;
use Weline\Agent\Service\AgentEngine;
use Weline\Agent\Service\AgentLedgerService;
use Weline\Agent\Service\AgentMonitorService;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 调度任务执行器
 *
 * 定时检查并执行到期的 智能体调度任务
 */
class ScheduleRunner implements CronTaskInterface
{
    public function __construct(
        private readonly AgentSchedule $scheduleModel,
        private readonly AgentScheduleLog $logModel,
        private readonly AgentRole $roleModel,
        private readonly AgentEngine $agentEngine,
    ) {}

    public function name(): string
    {
        return '智能体调度任务执行器';
    }

    public function execute_name(): string
    {
        return 'agent_schedule_runner';
    }

    public function tip(): string
    {
        return '检查并执行到期的 智能体调度任务';
    }

    public function cron_time(): string
    {
        return '*/5 * * * *'; // 5 分钟检查一次，避免每分钟付一次框架冷启动
    }

    public function execute(): string
    {
        $this->reapStaleLogs();

        $now = time();
        $executed = 0;
        $failed = 0;

        // 查找到期的任务
        // 逐条调用 getId()/getContext()，必须对象化。
        $schedules = $this->scheduleModel->reset()
            ->where(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED)
            ->where(AgentSchedule::schema_fields_NEXT_RUN_AT, $now, '<=')
            ->limit(10) // 每次最多执行 10 个任务
            ->select()
            ->fetch()
            ->toModels();

        foreach ($schedules as $schedule) {
            $logId = null;

            try {
                // 创建执行日志
                $log = $this->logModel;
                $log->setData(AgentScheduleLog::schema_fields_SCHEDULE_ID, $schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID));
                $log->setData(AgentScheduleLog::schema_fields_STATUS, AgentScheduleLog::STATUS_RUNNING);
                $log->setData(AgentScheduleLog::schema_fields_STARTED_AT, time());
                $log->setContextSnapshot($schedule->getContext());
                $log->save();
                $logId = $log->getId();

                // 获取角色
                $role = $this->roleModel->load($schedule->getData(AgentSchedule::schema_fields_ROLE_ID));
                if (!$role->getId()) {
                    throw new \RuntimeException('角色不存在');
                }

                $context = $schedule->getContext();
                $prompt = (string)$schedule->getData(AgentSchedule::schema_fields_PROMPT);

                // 监控类调度：注入 AgentMonitorService 真实统计摘要（总控日报素材）
                $monitorDigest = null;
                if (!empty($context['monitor_digest'])) {
                    try {
                        $monitorDigest = ObjectManager::getInstance(AgentMonitorService::class)->dailyDigest();
                        $prompt .= "\n\n【监控数据（真实统计，直接引用）】\n"
                            . json_encode($monitorDigest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    } catch (\Throwable) {
                    }
                }

                // 执行任务（schedule/monitor 归属记账）
                $result = $this->agentEngine->execute(
                    $prompt,
                    $role,
                    null,
                    null,
                    [
                        'usage_ref' => ['type' => 'schedule', 'id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID)],
                    ]
                );

                // 引擎返回失败结果（AgentResult::failure）时按失败记账，错误原因落日志
                if (empty($result->success)) {
                    throw new \RuntimeException('智能体执行失败：' . (string)($result->error ?: '未知错误'));
                }

                // 监控类调度：产出落 monitor_report 轨迹 + <!--ALERT:...--> 收割为 monitor_alert
                if ($monitorDigest !== null) {
                    try {
                        $ledger = ObjectManager::getInstance(AgentLedgerService::class);
                        $ledger->track('monitor_report', [
                            'project_id' => 0,
                            'ref_type' => 'schedule',
                            'ref_id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID),
                            'actor_role_id' => (int)$role->getId(),
                            'actor_agent_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                            'summary' => '总控日报：' . (string)$schedule->getData(AgentSchedule::schema_fields_NAME),
                            'payload' => [
                                'schedule_id' => (int)$schedule->getData(AgentSchedule::schema_fields_SCHEDULE_ID),
                                'content' => mb_substr((string)$result->content, 0, 4000),
                            ],
                        ]);
                        $this->harvestMonitorAlerts((string)$result->content, $ledger);
                    } catch (\Throwable) {
                    }
                }

                // 更新日志
                $log->markSuccess($result->content);
                $log->save();

                // 更新任务状态
                $schedule->recordRun(true);
                $schedule->save();

                $executed++;

            } catch (\Throwable $e) {
                $failed++;

                // 更新日志
                if ($logId) {
                    $log = $this->logModel->load($logId);
                    $log->markFailed($e->getMessage());
                    $log->save();
                }

                // 更新任务失败计数
                $schedule->recordRun(false);
                $schedule->save();
            }
        }

        return "执行完成: {$executed} 成功, {$failed} 失败";
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 30;
    }

    /**
     * 收割孤儿执行日志：进程在 markSuccess/markFailed 前死亡（fatal/超时杀）
     * 会留下永久 running 行。started_at 超过 2 小时视为僵死（单次执行含
     * LLM 调用远短于此），归一为 failed，与正常失败同路径。
     */
    private function reapStaleLogs(): void
    {
        try {
            $staleBefore = time() - 7200;
            $rows = $this->logModel->reset()
                ->where(AgentScheduleLog::schema_fields_STATUS, AgentScheduleLog::STATUS_RUNNING)
                ->where(AgentScheduleLog::schema_fields_STARTED_AT, $staleBefore, '<')
                ->limit(200)
                ->select()
                ->fetch()
                ->toArray();
            foreach ((array)$rows as $row) {
                $logId = (int)($row[AgentScheduleLog::schema_fields_LOG_ID] ?? 0);
                if ($logId <= 0) {
                    continue;
                }
                $log = $this->logModel->load($logId);
                if (!$log->getId() || $log->getData(AgentScheduleLog::schema_fields_STATUS) !== AgentScheduleLog::STATUS_RUNNING) {
                    continue;
                }
                $log->markFailed('stale schedule run reaped: worker lost');
                $log->save();
            }
        } catch (\Throwable $e) {
            error_log('[ScheduleRunner::reapStaleLogs] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    /**
     * 收割 <!--ALERT:类型-->|告警摘要<!--/ALERT--> 标记为 monitor_alert 轨迹
     */
    private function harvestMonitorAlerts(string $content, AgentLedgerService $ledger): void
    {
        if (!preg_match_all('/<!--ALERT:([^>\-]+)-->(.*?)<!--\/ALERT-->/s', $content, $matches, PREG_SET_ORDER)) {
            return;
        }
        foreach ($matches as $m) {
            $type = trim((string)$m[1]);
            $summary = trim((string)$m[2]);
            if ($type === '' || $summary === '') {
                continue;
            }
            $ledger->track('monitor_alert', [
                'project_id' => 0,
                'ref_type' => 'monitor',
                'actor_role_id' => 0,
                'actor_agent_code' => 'ops_controller',
                'summary' => '[总控告警] ' . mb_substr($summary, 0, 300),
                'payload' => ['alert_type' => 'controller_' . $type, 'source' => 'schedule_output'],
            ]);
        }
    }
}
