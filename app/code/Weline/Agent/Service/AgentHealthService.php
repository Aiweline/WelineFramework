<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentPatrol;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentTrajectory;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体全流程健康巡检（cron 常驻，弥补「只在读路径顺带收割」的缺口）
 *
 * 覆盖四类泄漏：
 *  - 僵尸 flow_run：worker 死亡后 run 永远 running，节点不再推进但状态不收敛
 *  - 孤儿 node_run：所属 run 已终态而节点仍 pending/running
 *  - 僵尸 queued 任务：队列消费者死亡，任务永远 queued
 *  - disabled 流程级联：流程关闭后在途 run 继续跑、节点巡检（AgentPatrol）继续烧 token
 *    ——syncNodePatrols 只增不删，disabled/draft 流程的巡检行必须由这里回收
 *  - token 异常：单流程/全局近 1h 用量超阈值 → monitor_alert 轨迹（只告警不断流）
 *
 * 收割语义与正常失败同路径：run→failed/cancelled + finished_time，
 * node_run→failed/skipped，派生 AgentTask→interrupt_at（running）或直接终态（queued）。
 */
class AgentHealthService
{
    /** queued 流程运行超过该秒数未被消费者拾取 → 收割 */
    private const STALE_QUEUED_RUN_SEC = 1800;
    /** running 流程运行最近一次节点活动超过该秒数 → 视为 worker 失联 */
    private const STALE_NODE_ACTIVITY_SEC = 1800;
    /** queued 任务超过该秒数 → 队列消费者失联 */
    private const STALE_QUEUED_TASK_SEC = 1800;
    /** 单流程近 1h token 用量告警阈值 */
    private const FLOW_TOKEN_ALERT_PER_HOUR = 500000;
    /** 全局近 1h token 用量告警阈值 */
    private const GLOBAL_TOKEN_ALERT_PER_HOUR = 2000000;
    /** 单轮扫描上限，防止历史脏数据拖垮 cron */
    private const SCAN_LIMIT = 200;

    /**
     * cron 入口：全量巡检，返回各项收割计数（写 error_log 摘要由 Runner 负责）
     *
     * @return array<string,int>
     */
    public function sweep(): array
    {
        return [
            'stale_tasks' => $this->reapStaleTasks(),
            'queued_tasks' => $this->reapStaleQueuedTasks(),
            'flow_runs' => $this->reapStaleFlowRuns(),
            'node_runs' => $this->reapOrphanNodeRuns(),
            'disabled_runs' => $this->sweepDisabledFlowRuns(),
            'disabled_patrols' => $this->sweepDisabledFlowPatrols(),
            'token_alerts' => $this->detectTokenAnomalies(),
        ];
    }

    /** 复用 TeamDispatchService 的实例会话心跳口径收割孤儿 running 任务 */
    private function reapStaleTasks(): int
    {
        try {
            return ObjectManager::getInstance(TeamDispatchService::class)->reapStaleTasks();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * queued 任务收割：队列消费者（Weline.Queue）死亡时任务永远停在 queued。
     * 阈值 30min 远超正常消费延迟；收割走 failed 终态，与执行失败同口径。
     */
    public function reapStaleQueuedTasks(): int
    {
        $reaped = 0;
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))
                ->reset()->clearQuery()
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED)
                ->where(AgentTask::schema_fields_CREATED_TIME, time() - self::STALE_QUEUED_TASK_SEC, '<')
                ->limit(self::SCAN_LIMIT)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return 0;
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $taskId = (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0);
            if ($taskId <= 0) {
                continue;
            }
            try {
                $task = clone ObjectManager::getInstance(AgentTask::class);
                $task->clearData()->load($taskId);
                if (!$task->getId()
                    || (string)$task->getData(AgentTask::schema_fields_STATUS) !== AgentTask::STATUS_QUEUED) {
                    continue;
                }
                $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_FAILED);
                $task->setData(AgentTask::schema_fields_ERROR, 'stale queued task reaped: queue consumer lost');
                $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
                $task->save();
                // BUG-130：收割旁路 finishTask，mention 账/系统回流须显式同步——
                // 否则任务终态而 mention 永驻 queued 假活（mention#71 实测）。
                try {
                    ObjectManager::getInstance(TeamDispatchService::class)
                        ->writebackTerminal($task, $taskId, AgentTask::STATUS_FAILED, 'stale queued task reaped: queue consumer lost');
                } catch (\Throwable) {
                }
                $reaped++;
            } catch (\Throwable) {
            }
        }
        return $reaped;
    }

    /**
     * 僵尸 flow_run 收割：
     *  - queued 超 30min 未被 resumable 消费 → failed
     *  - running/awaiting 但最近节点活动超 30min → failed（worker 失联；
     *    活性水位取 run 自身时间戳与其全部 node_run 时间戳的最大值，
     *    正常长流程节点持续推进不会误伤）
     * awaiting_approval 是显式等待人工的设计态，不收割。
     */
    public function reapStaleFlowRuns(): int
    {
        $reaped = 0;
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_QUEUED)
                ->where(AgentFlowRun::schema_fields_CREATED_TIME, time() - self::STALE_QUEUED_RUN_SEC, '<')
                ->limit(self::SCAN_LIMIT)
                ->select()->fetchArray();
            $running = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_RUNNING)
                ->limit(self::SCAN_LIMIT)
                ->select()->fetchArray();
            $rows = array_merge((array)$rows, (array)$running);
        } catch (\Throwable) {
            return 0;
        }

        $now = time();
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $runId = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
            if ($runId <= 0) {
                continue;
            }
            try {
                $status = (string)($row[AgentFlowRun::schema_fields_STATUS] ?? '');
                $stale = false;
                if ($status === AgentFlowRun::STATUS_QUEUED) {
                    $stale = ((int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0) > 0)
                        && ($now - (int)$row[AgentFlowRun::schema_fields_CREATED_TIME]) > self::STALE_QUEUED_RUN_SEC;
                } elseif ($status === AgentFlowRun::STATUS_RUNNING) {
                    $lastActivity = $this->lastRunActivityAt($runId, $row);
                    $stale = $lastActivity > 0 && ($now - $lastActivity) > self::STALE_NODE_ACTIVITY_SEC;
                }
                if (!$stale) {
                    continue;
                }
                if ($this->failRun($runId, 'stale flow run reaped: worker lost', true)) {
                    $reaped++;
                }
            } catch (\Throwable) {
            }
        }
        return $reaped;
    }

    /**
     * 孤儿 node_run：所属 run 已终态（done/failed/cancelled）或 run 行丢失，
     * 节点仍 pending/running → 置 failed 终态，防止永远「执行中」。
     */
    public function reapOrphanNodeRuns(): int
    {
        $reaped = 0;
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_PENDING)
                ->limit(self::SCAN_LIMIT)
                ->select()->fetchArray();
            $running = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_RUNNING)
                ->limit(self::SCAN_LIMIT)
                ->select()->fetchArray();
            $rows = array_merge((array)$rows, (array)$running);
        } catch (\Throwable) {
            return 0;
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $nodeRunId = (int)($row[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0);
            $runId = (int)($row[AgentFlowNodeRun::schema_fields_RUN_ID] ?? 0);
            if ($nodeRunId <= 0 || $runId <= 0) {
                continue;
            }
            try {
                $run = clone ObjectManager::getInstance(AgentFlowRun::class);
                $run->clearData()->load($runId);
                $runStatus = $run->getId()
                    ? (string)$run->getData(AgentFlowRun::schema_fields_STATUS)
                    : '';
                $terminal = in_array($runStatus, [
                    AgentFlowRun::STATUS_DONE,
                    AgentFlowRun::STATUS_FAILED,
                    AgentFlowRun::STATUS_CANCELLED,
                ], true) || $runStatus === '';
                if (!$terminal) {
                    continue;
                }
                $nodeRun = clone ObjectManager::getInstance(AgentFlowNodeRun::class);
                $nodeRun->clearData()->load($nodeRunId);
                if (!$nodeRun->getId()
                    || !in_array((string)$nodeRun->getData(AgentFlowNodeRun::schema_fields_STATUS), [
                        AgentFlowNodeRun::STATUS_PENDING,
                        AgentFlowNodeRun::STATUS_RUNNING,
                    ], true)) {
                    continue;
                }
                // BUG-71：run 以 cancelled 收尾的悬空节点记 CANCELLED 而非 FAILED；
                // 收割结算必须写 error 说明——30 行裸空 error 的「幽灵失败」就是这么来的
                $cancelledRun = $runStatus === AgentFlowRun::STATUS_CANCELLED;
                $nodeRun->setData(
                    AgentFlowNodeRun::schema_fields_STATUS,
                    $cancelledRun ? AgentFlowNodeRun::STATUS_CANCELLED : AgentFlowNodeRun::STATUS_FAILED
                );
                $nodeRun->setData(
                    AgentFlowNodeRun::schema_fields_ERROR,
                    $cancelledRun ? '协作停止（运行被取消），节点悬空收割' : '执行进程终止（收割器结算），节点未完成'
                );
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
                $nodeRun->save();
                $reaped++;
            } catch (\Throwable) {
            }
        }
        return $reaped;
    }

    /**
     * disabled 流程级联收敛：在途 queued/running run → cancelled，
     * 其下未完成 node_run → skipped，派生任务 interrupt/终态。
     * 传 $flowId 时只扫单个流程（postSave 即时触发用）；否则扫全部 disabled 流程。
     */
    public function sweepDisabledFlowRuns(?int $flowId = null): int
    {
        $flowIds = [];
        if ($flowId !== null && $flowId > 0) {
            $flowIds[] = $flowId;
        } else {
            try {
                $rows = (clone ObjectManager::getInstance(AgentFlow::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DISABLED)
                    ->limit(200)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    $fid = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                    if ($fid > 0) {
                        $flowIds[] = $fid;
                    }
                }
            } catch (\Throwable) {
                return 0;
            }
        }
        if ($flowIds === []) {
            return 0;
        }

        $cancelled = 0;
        foreach ($flowIds as $fid) {
            try {
                $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowRun::schema_fields_FLOW_ID, $fid)
                    ->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_QUEUED)
                    ->limit(self::SCAN_LIMIT)
                    ->select()->fetchArray();
                $running = (clone ObjectManager::getInstance(AgentFlowRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowRun::schema_fields_FLOW_ID, $fid)
                    ->where(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_RUNNING)
                    ->limit(self::SCAN_LIMIT)
                    ->select()->fetchArray();
            } catch (\Throwable) {
                continue;
            }
            foreach (array_merge((array)$rows, (array)$running) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $runId = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                if ($runId <= 0) {
                    continue;
                }
                try {
                    if ($this->cancelRun($runId)) {
                        $cancelled++;
                    }
                } catch (\Throwable) {
                }
            }
        }
        return $cancelled;
    }

    /**
     * disabled/draft 流程的节点巡检回收：AgentPatrol(scope=node, ref_id='{flow_id}:{node_key}')
     * 只由 syncNodePatrols 对 active 流程 upsert，从不清理 → 流程关闭后巡检照跑烧 token。
     * 这里把非 active 流程的巡检置 disabled；流程恢复 active 时既有 upsert 自动复活。
     */
    public function sweepDisabledFlowPatrols(?int $flowId = null): int
    {
        $disabled = 0;
        try {
            // scope=node（ref_id '{flow_id}:{node_key}'）与 scope=flow（ref_id 裸 flow_id，
            // 2026-12-05 流程韧性新增）共用同一回收链——非 active 流程的巡检全部休眠
            $patrolRows = (clone ObjectManager::getInstance(AgentPatrol::class))
                ->reset()->clearQuery()
                ->where(AgentPatrol::schema_fields_SCOPE, [AgentPatrol::SCOPE_NODE, AgentPatrol::SCOPE_FLOW], 'IN')
                ->where(AgentPatrol::schema_fields_ENABLED, 'enabled')
                ->limit(1000)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return 0;
        }
        // ref_id '{flow_id}:{node_key}' 或裸 '{flow_id}' → 收集涉及的 flow_id，批量取状态
        $flowIds = [];
        $pairs = [];
        foreach ((array)$patrolRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $refId = (string)($row[AgentPatrol::schema_fields_REF_ID] ?? '');
            $fid = (int)strstr($refId . ':', ':', true);
            if ($fid <= 0) {
                continue;
            }
            $flowIds[$fid] = true;
            $pairs[] = [
                'patrol_id' => (int)($row[AgentPatrol::schema_fields_PATROL_ID] ?? 0),
                'flow_id' => $fid,
            ];
        }
        if ($pairs === [] || ($flowId !== null && $flowId > 0 && !isset($flowIds[$flowId]))) {
            return 0;
        }

        // 批量取流程状态（IN 查询）
        $statusByFlow = [];
        try {
            $ids = array_keys($flowIds);
            foreach (array_chunk($ids, 100) as $chunk) {
                $flows = (clone ObjectManager::getInstance(AgentFlow::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlow::schema_fields_FLOW_ID, $chunk, 'IN')
                    ->limit(200)
                    ->select()->fetchArray();
                foreach ((array)$flows as $f) {
                    if (is_array($f)) {
                        $statusByFlow[(int)($f[AgentFlow::schema_fields_FLOW_ID] ?? 0)]
                            = (string)($f[AgentFlow::schema_fields_STATUS] ?? '');
                    }
                }
            }
        } catch (\Throwable) {
            return 0;
        }

        foreach ($pairs as $pair) {
            $pid = $pair['patrol_id'];
            $fid = $pair['flow_id'];
            if ($pid <= 0) {
                continue;
            }
            if ($flowId !== null && $flowId > 0 && $fid !== $flowId) {
                continue;
            }
            $status = $statusByFlow[$fid] ?? '';
            // 仅收敛「流程存在且非 active」；流程行丢失（status=''）的孤儿巡检同样回收
            if ($status === AgentFlow::STATUS_ACTIVE) {
                continue;
            }
            try {
                $patrol = clone ObjectManager::getInstance(AgentPatrol::class);
                $patrol->clearData()->load($pid);
                if (!$patrol->getId()
                    || (string)$patrol->getData(AgentPatrol::schema_fields_ENABLED) !== 'enabled') {
                    continue;
                }
                $patrol->setData(AgentPatrol::schema_fields_ENABLED, 'disabled');
                $patrol->save();
                $disabled++;
            } catch (\Throwable) {
            }
        }
        return $disabled;
    }

    /**
     * token 异常检测：近 1h usage 按 node_run→flow_id 聚合，
     * 单流程超阈值或全局超阈值 → monitor_alert 轨迹（当日同类型去重，只告警不断流）。
     */
    public function detectTokenAnomalies(): int
    {
        $alerts = 0;
        $since = time() - 3600;
        try {
            $usageRows = (clone ObjectManager::getInstance(AgentUsageRecord::class))
                ->reset()->clearQuery()
                ->where(AgentUsageRecord::schema_fields_REF_TYPE, AgentUsageRecord::REF_NODE_RUN)
                ->where(AgentUsageRecord::schema_fields_CREATED_TIME, $since, '>=')
                ->limit(5000)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return 0;
        }
        $usageRows = array_values(array_filter((array)$usageRows, 'is_array'));
        if ($usageRows === []) {
            return 0;
        }

        // ref_id(node_run_id) → flow_id 映射（分块 IN）
        $nodeRunIds = [];
        foreach ($usageRows as $u) {
            $nid = (int)($u[AgentUsageRecord::schema_fields_REF_ID] ?? 0);
            if ($nid > 0) {
                $nodeRunIds[$nid] = true;
            }
        }
        $flowByNodeRun = [];
        $projectByFlow = [];
        try {
            foreach (array_chunk(array_keys($nodeRunIds), 200) as $chunk) {
                $nrs = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowNodeRun::schema_fields_NODE_RUN_ID, $chunk, 'IN')
                    ->limit(500)
                    ->select()->fetchArray();
                foreach ((array)$nrs as $nr) {
                    if (is_array($nr)) {
                        $flowByNodeRun[(int)($nr[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0)]
                            = (int)($nr[AgentFlowNodeRun::schema_fields_FLOW_ID] ?? 0);
                    }
                }
            }
        } catch (\Throwable) {
            return 0;
        }

        $tokensByFlow = [];
        $totalTokens = 0;
        foreach ($usageRows as $u) {
            $tokens = (int)($u[AgentUsageRecord::schema_fields_TOTAL_TOKENS] ?? 0);
            $totalTokens += $tokens;
            $fid = $flowByNodeRun[(int)($u[AgentUsageRecord::schema_fields_REF_ID] ?? 0)] ?? 0;
            if ($fid > 0) {
                $tokensByFlow[$fid] = ($tokensByFlow[$fid] ?? 0) + $tokens;
            }
        }

        $ledger = ObjectManager::getInstance(AgentLedgerService::class);
        foreach ($tokensByFlow as $fid => $tokens) {
            if ($tokens < self::FLOW_TOKEN_ALERT_PER_HOUR) {
                continue;
            }
            if (!$this->hasHealthAlertToday('flow_token_spike', $fid)) {
                // BUG-316（2026-12-03 R194）：慢性高耗流程的告警噪声抑制——
                // 生产型流程（flow #49/#69 每日定时跑，1h 消耗稳定在 50-60 万）天天撞
                // 50 万静态阈值，8 天 6 警/5 天 4 警全零行动纯噪声，告警疲劳训练脱敏。
                // 判定升维：该流程近 7 天已告警 ≥3 个自然日（=体量慢性常态）且本次消耗
                // 未超历史告警最大值的 2 倍（=无真实尖峰升级），则静默跳过；
                // 2 倍升级线保证真尖峰（失控循环/异常放大）仍可穿透告警。
                if ($this->isChronicFlowBurn($fid, $tokens)) {
                    continue;
                }
                $projectId = $this->projectIdOfFlow($fid);
                $ledger->track('monitor_alert', [
                    'project_id' => $projectId,
                    'ref_type' => AgentLedgerService::REF_FLOW_RUN,
                    'ref_id' => $fid,
                    'actor_role_id' => 0,
                    'actor_agent_code' => 'ops_controller',
                    'summary' => sprintf('[巡检告警] 流程 #%d 近1h消耗 %s tokens', $fid, number_format($tokens)),
                    'payload' => ['alert_type' => 'flow_token_spike', 'flow_id' => $fid, 'tokens_1h' => $tokens],
                ]);
                $alerts++;
            }
        }
        if ($totalTokens >= self::GLOBAL_TOKEN_ALERT_PER_HOUR
            && !$this->hasHealthAlertToday('global_token_spike', 0)) {
            $ledger->track('monitor_alert', [
                'project_id' => 0,
                'ref_type' => 'monitor',
                'actor_role_id' => 0,
                'actor_agent_code' => 'ops_controller',
                'summary' => sprintf('[巡检告警] 全局近1h消耗 %s tokens', number_format($totalTokens)),
                'payload' => ['alert_type' => 'global_token_spike', 'tokens_1h' => $totalTokens],
            ]);
            $alerts++;
        }
        return $alerts;
    }

    /** run 最近活动时间戳：run 行时间字段与其 node_run 时间戳的最大值 */
    private function lastRunActivityAt(int $runId, array $runRow): int
    {
        $latest = max(
            (int)($runRow[AgentFlowRun::schema_fields_STARTED_TIME] ?? 0),
            (int)($runRow[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0)
        );
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$rows as $nr) {
                if (!is_array($nr)) {
                    continue;
                }
                $latest = max($latest,
                    (int)($nr[AgentFlowNodeRun::schema_fields_CREATED_TIME] ?? 0),
                    (int)($nr[AgentFlowNodeRun::schema_fields_STARTED_TIME] ?? 0),
                    (int)($nr[AgentFlowNodeRun::schema_fields_FINISHED_TIME] ?? 0)
                );
            }
        } catch (\Throwable) {
        }
        // BUG-XXX（2026-12-07 run#157 冤杀实证）：node_run 时间戳只在节点完成时写——
        // 单节点长回合（写作/发布动辄 30-60min）期间一行不更新，收割器只看 node_run
        // 会把正在干活的 run 当 worker 失联冤杀。runner 心跳（weline_runtime_task.
        // heartbeat_at，秒级更新）才是「活着」的直接证据，必须计入。
        try {
            $taskId = trim((string)($runRow[AgentFlowRun::schema_fields_TASK_ID] ?? ''));
            if ($taskId !== '') {
                $rt = clone ObjectManager::getInstance(\Weline\Framework\Model\Runtime\ResumableTask::class);
                $rows2 = $rt->reset()->clearQuery()
                    ->where(\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_TASK_ID, $taskId)
                    ->limit(1)
                    ->select()->fetchArray();
                $row2 = is_array($rows2[0] ?? null) ? $rows2[0] : [];
                $hbRaw = $row2[\Weline\Framework\Model\Runtime\ResumableTask::schema_fields_HEARTBEAT_AT] ?? 0;
                // heartbeat_at 是 timestamp（datetime 字符串）不是 unix int——(int)cast 只得年份 2026 必小于
                // node 时间戳，等同心跳永远无效、冤杀照旧。两种形态都兼容换算。
                $hb = 0;
                if (is_numeric($hbRaw) && (float)$hbRaw > 100000000) {
                    $hb = (int)$hbRaw;
                } elseif (is_string($hbRaw) && $hbRaw !== '') {
                    $hb = (int)strtotime($hbRaw);
                }
                if ($hb > $latest) {
                    $latest = $hb;
                }
            }
        } catch (\Throwable) {
        }
        return $latest;
    }

    /**
     * 收割/取消一个 run：failed（stale）或 cancelled（disabled 级联），
     * 级联 node_run 与派生任务。返回是否实际改动。
     */
    private function failRun(int $runId, string $reason, bool $asFailed): bool
    {
        $run = clone ObjectManager::getInstance(AgentFlowRun::class);
        $run->clearData()->load($runId);
        if (!$run->getId()) {
            return false;
        }
        $status = (string)$run->getData(AgentFlowRun::schema_fields_STATUS);
        if (!in_array($status, [AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING], true)) {
            return false;
        }
        $now = time();
        $run->setData(
            AgentFlowRun::schema_fields_STATUS,
            $asFailed ? AgentFlowRun::STATUS_FAILED : AgentFlowRun::STATUS_CANCELLED
        );
        $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, $now);
        $result = json_decode((string)$run->getData(AgentFlowRun::schema_fields_RESULT_JSON), true);
        $result = is_array($result) ? $result : [];
        $result['reaped'] = true;
        $result['reaped_reason'] = $reason;
        $result['reaped_at'] = $now;
        $run->setData(AgentFlowRun::schema_fields_RESULT_JSON, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $run->save();
        $this->cascadeRunChildren($runId, $asFailed);
        try {
            ObjectManager::getInstance(AgentLedgerService::class)->track('flow_run_reaped', [
                'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                'ref_type' => AgentLedgerService::REF_FLOW_RUN,
                'ref_id' => $runId,
                'actor_role_id' => 0,
                'actor_agent_code' => 'ops_controller',
                'summary' => sprintf('流程运行%s：run #%d — %s', $asFailed ? '收割' : '取消', $runId, $reason),
                'payload' => ['flow_id' => (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID)],
            ]);
        } catch (\Throwable) {
        }
        return true;
    }

    private function cancelRun(int $runId): bool
    {
        return $this->failRun($runId, 'flow disabled: in-flight run cancelled', false);
    }

    /** run 终态后的级联：未完成 node_run 终态化 + 派生任务 interrupt/终态 */
    private function cascadeRunChildren(int $runId, bool $asFailed): void
    {
        try {
            $nodeRows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$nodeRows as $nr) {
                if (!is_array($nr)) {
                    continue;
                }
                $nid = (int)($nr[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0);
                $st = (string)($nr[AgentFlowNodeRun::schema_fields_STATUS] ?? '');
                if ($nid <= 0 || !in_array($st, [AgentFlowNodeRun::STATUS_PENDING, AgentFlowNodeRun::STATUS_RUNNING], true)) {
                    continue;
                }
                try {
                    $nodeRun = clone ObjectManager::getInstance(AgentFlowNodeRun::class);
                    $nodeRun->clearData()->load($nid);
                    if (!$nodeRun->getId()) {
                        continue;
                    }
                    $cur = (string)$nodeRun->getData(AgentFlowNodeRun::schema_fields_STATUS);
                    if (!in_array($cur, [AgentFlowNodeRun::STATUS_PENDING, AgentFlowNodeRun::STATUS_RUNNING], true)) {
                        continue;
                    }
                    // 失败收割→failed；取消级联→skipped（未跑语义更准确）
                    $nodeRun->setData(
                        AgentFlowNodeRun::schema_fields_STATUS,
                        $asFailed ? AgentFlowNodeRun::STATUS_FAILED : AgentFlowNodeRun::STATUS_SKIPPED
                    );
                    $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
                    $nodeRun->save();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }

        // 派生任务（flow_run_id 关联；当前多为 0 行，属前瞻防御）
        try {
            $tasks = (clone ObjectManager::getInstance(AgentTask::class))
                ->reset()->clearQuery()
                ->where(AgentTask::schema_fields_FLOW_RUN_ID, $runId)
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$tasks as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $tid = (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0);
                $st = (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                if ($tid <= 0) {
                    continue;
                }
                try {
                    $task = clone ObjectManager::getInstance(AgentTask::class);
                    $task->clearData()->load($tid);
                    if (!$task->getId()) {
                        continue;
                    }
                    $cur = (string)$task->getData(AgentTask::schema_fields_STATUS);
                    if ($cur === AgentTask::STATUS_RUNNING || $cur === AgentTask::STATUS_AWAITING_APPROVAL) {
                        // 引擎心跳边界中止
                        $task->setData(AgentTask::schema_fields_INTERRUPT_AT, time());
                        $task->save();
                    } elseif (in_array($cur, [AgentTask::STATUS_QUEUED], true)) {
                        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_CANCELLED);
                        $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
                        $task->save();
                        // BUG-130：级联取消旁路 finishTask，mention/回流同步
                        try {
                            ObjectManager::getInstance(TeamDispatchService::class)
                                ->writebackTerminal($task, $tid, AgentTask::STATUS_CANCELLED, 'flow run terminated: queued task cascade cancelled');
                        } catch (\Throwable) {
                        }
                    }
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }

    /** 当日同类型告警去重（与 AgentMonitorService::hasAlertToday 同口径，按 ref_id=flow_id 区分） */
    private function hasHealthAlertToday(string $alertType, int $flowId): bool
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentTrajectory::class))
                ->reset()->clearQuery()
                ->where(AgentTrajectory::schema_fields_KIND, 'monitor_alert')
                ->where(AgentTrajectory::schema_fields_CREATED_TIME, strtotime('today'), '>=')
                ->limit(300)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $payload = $row[AgentTrajectory::schema_fields_PAYLOAD_JSON] ?? '';
                $data = is_string($payload) ? (json_decode($payload, true) ?: []) : (array)$payload;
                if (($data['alert_type'] ?? '') === $alertType
                    && (int)($data['flow_id'] ?? 0) === $flowId) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    /**
     * 慢性高耗流程判定（BUG-316）：近 7 天 flow_token_spike 告警 ≥3 个自然日
     * 且本次 1h 消耗未超「最近 3 次告警 tokens_1h 中位数」的 2 倍 → 视为常态体量噪声，抑制告警。
     * 基线设计两易其稿的实证教训（flow #49 历史双峰：早期 2.1-2.5M 大烧日 vs 近期 500-590k 常态）：
     * ①max 基线被大烧日绑架永久钝化；②全窗中位数在偶数双峰样本下落到上半区（2138k）同样钝化。
     * 「最近 3 次」让基线跟随时代演进（旧大烧日自动滑出窗口），中位耐单点尖峰污染，
     * 真尖峰（≥2 倍近期常态）仍可穿透。
     */
    private function isChronicFlowBurn(int $flowId, int $tokens): bool
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentTrajectory::class))
                ->reset()->clearQuery()
                ->where(AgentTrajectory::schema_fields_KIND, 'monitor_alert')
                ->where(AgentTrajectory::schema_fields_CREATED_TIME, time() - 7 * 86400, '>=')
                ->limit(500)
                ->select()->fetchArray();
            $days = [];
            $samples = []; // [created_time, tokens_1h]
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $payload = $row[AgentTrajectory::schema_fields_PAYLOAD_JSON] ?? '';
                $data = is_string($payload) ? (json_decode($payload, true) ?: []) : (array)$payload;
                if (($data['alert_type'] ?? '') !== 'flow_token_spike'
                    || (int)($data['flow_id'] ?? 0) !== $flowId) {
                    continue;
                }
                $ts = (int)($row[AgentTrajectory::schema_fields_CREATED_TIME] ?? 0);
                $sample = (int)($data['tokens_1h'] ?? 0);
                if ($sample <= 0) {
                    continue;
                }
                $days[date('Y-m-d', $ts)] = true;
                $samples[] = [$ts, $sample];
            }
            if (count($days) >= 3 && count($samples) >= 3) {
                // 最近 3 次告警（时间倒序）取 tokens 中位
                usort($samples, static fn($a, $b) => $b[0] <=> $a[0]);
                $recent = array_slice(array_column($samples, 1), 0, 3);
                sort($recent);
                $median = $recent[1];
                if ($median > 0 && $tokens < $median * 2) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function projectIdOfFlow(int $flowId): int
    {
        try {
            $flow = clone ObjectManager::getInstance(AgentFlow::class);
            $flow->clearData()->load($flowId);
            return $flow->getId() ? (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
