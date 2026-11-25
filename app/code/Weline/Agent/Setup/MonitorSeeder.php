<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Framework\Manager\ObjectManager;

/**
 * 监控种子：总控每日 09:00（Asia/Shanghai）生成运行总控日报
 *
 * context.monitor_digest=true → ScheduleRunner 注入 AgentMonitorService::dailyDigest()
 * 真实统计；产出落 trajectory monitor_report，<!--ALERT:...--> 收割为 monitor_alert。
 */
final class MonitorSeeder
{
    private const SCHEDULE_NAME = '总控每日运行日报';
    private const SCHEDULE_CODE_HINT = 'ops_controller_daily_digest';

    private const PROMPT = <<<'PROMPT'
生成今日智能体组织运行总控日报。你已在下方获得真实监控统计数据（消耗/活跃度/告警），请直接引用，不要编造数字。

日报结构：
1. 概览：角色/项目/会话/运行中任务/待审批/巡检状态一句话
2. 消耗：今日与近7天 tokens、成本、调用次数、失败率、平均耗时；按项目/角色/模型 TOP 列表
3. 异常：所有告警逐条评估严重度；若无告警明确写「无告警」
4. 建议：1-3 条可执行的优化建议（如某角色失败率高、某项目超时集中、某模型成本异常）

如发现需要人工决策的严重异常，在日报末尾输出：
<!--ALERT:类型-->一句话说明<!--/ALERT-->
PROMPT;

    public function ensure(): void
    {
        try {
            $role = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        // 解析 ops_controller 角色
        $roleRow = clone $role;
        $roleRow->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, 'ops_controller')
            ->find()->fetch();
        $roleId = (int)$roleRow->getId();
        if ($roleId <= 0) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[MonitorSeeder] ops_controller role missing, skip schedule seed' . "\n");
            }
            return;
        }

        // 幂等：同名调度已存在则跳过
        try {
            $exists = (clone ObjectManager::getInstance(AgentSchedule::class))->reset()
                ->where(AgentSchedule::schema_fields_ROLE_ID, $roleId)
                ->where(AgentSchedule::schema_fields_NAME, self::SCHEDULE_NAME)
                ->count();
            if ($exists > 0) {
                return;
            }
        } catch (\Throwable) {
        }

        try {
            $schedule = ObjectManager::getInstance(AgentSchedule::class)->clearData();
            $schedule->setData(AgentSchedule::schema_fields_ROLE_ID, $roleId);
            $schedule->setData(AgentSchedule::schema_fields_NAME, self::SCHEDULE_NAME);
            $schedule->setData(AgentSchedule::schema_fields_DESCRIPTION, '每日 09:00 总控消费监控日报（digest 注入真实统计）');
            $schedule->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
            $schedule->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, '0 9 * * *');
            $schedule->setData(AgentSchedule::schema_fields_PROMPT, self::PROMPT);
            $schedule->setContext(['monitor_digest' => true, 'seed' => self::SCHEDULE_CODE_HINT]);
            $schedule->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED);
            $schedule->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $schedule->calculateNextRun());
            $schedule->save();
        } catch (\Throwable $e) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[MonitorSeeder] schedule seed failed: ' . $e->getMessage() . "\n");
            }
        }
    }
}
