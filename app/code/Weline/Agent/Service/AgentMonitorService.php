<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentPatrol;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentToolCall;
use Weline\Agent\Model\AgentTrajectory;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Agent\Model\AgentWorklog;
use Weline\Framework\Manager\ObjectManager;

/**
 * 智能体监控聚合服务（只读）
 *
 * 数据源全部真实表：w_weline_agent_usage_record（LLM 调用消耗）、
 * worklog（工时/超时）、trajectory（项目事件）、node_run/tool_call（调用轨迹）、
 * patrol（巡检）、task/flow_run/session/project/role（活跃度）。
 * 聚合在 PHP 侧分桶，避免裸 SQL 方言差异；窗口内行数设上限防内存膨胀。
 */
class AgentMonitorService
{
    public const MAX_SCAN_ROWS = 50000;

    /** 日消耗告警阈值（元）：超过则 alerts() 产出 monitor_alert */
    public const DAILY_COST_ALERT = 50.0;
    /** 失败率告警阈值（%） */
    public const FAILURE_RATE_ALERT = 20.0;
    /** 单项目超时工时告警阈值（分钟/天） */
    public const PROJECT_OVERTIME_ALERT_MINUTES = 120;

    /**
     * 总览：活跃度 + 今日消耗 + 告警计数
     */
    public function overview(): array
    {
        // 顺带收割孤儿 running 任务，保证监控「在跑任务数」不被死任务污染
        try {
            ObjectManager::getInstance(TeamDispatchService::class)->reapStaleTasks();
        } catch (\Throwable) {
        }
        $todayStart = strtotime('today');
        $usageToday = $this->scanUsage($todayStart);

        return [
            'agents' => [
                'roles_total' => $this->countRows(AgentRole::class),
                'roles_enabled' => $this->countRows(AgentRole::class, AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED),
                'projects_active' => $this->countRows(AgentProject::class, AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE),
                'sessions_total' => $this->countRows(AgentChatSession::class),
                'sessions_today' => $this->countRowsSince(AgentChatSession::class, AgentChatSession::schema_fields_CREATED_AT, $todayStart),
                'flows_total' => $this->countRows(AgentFlow::class),
                'flows_active' => $this->countRows(AgentFlow::class, AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE),
            ],
            'running' => [
                'flow_runs' => $this->countRows(AgentFlowRun::class, AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_RUNNING),
                'tasks' => $this->countRows(AgentTask::class, AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING),
                'tasks_awaiting_approval' => $this->countRows(AgentTask::class, AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL),
            ],
            'patrol' => [
                'enabled' => $this->countRows(AgentPatrol::class, AgentPatrol::schema_fields_ENABLED, 'enabled'),
                'deep_alerts' => $this->countTrajectorySince('patrol_deep', $todayStart),
            ],
            'usage_today' => $this->summarizeUsage($usageToday),
            'usage_7d' => $this->summarizeUsage($this->scanUsage(time() - 7 * 86400)),
            'alerts' => $this->alerts(),
            'generated_at' => time(),
        ];
    }

    /**
     * 按项目聚合（默认 30 天）
     */
    public function byProject(int $days = 30): array
    {
        $since = time() - max(1, $days) * 86400;
        $usage = $this->scanUsage($since);
        $worklogs = $this->scanWorklogs($since);
        $trajectories = $this->scanTrajectories($since);

        $names = $this->projectNames();
        $buckets = [];
        foreach ($usage as $row) {
            $pid = (int)$row['project_id'];
            $buckets[$pid] = $this->initBucket($buckets[$pid] ?? null);
            $this->accumulateUsage($buckets[$pid], $row);
        }
        foreach ($worklogs as $row) {
            $pid = (int)$row['project_id'];
            $buckets[$pid] = $this->initBucket($buckets[$pid] ?? null);
            $this->accumulateWorklog($buckets[$pid], $row);
        }
        foreach ($trajectories as $row) {
            $pid = (int)$row['project_id'];
            $buckets[$pid] = $this->initBucket($buckets[$pid] ?? null);
            $buckets[$pid]['trajectory_events']++;
        }

        $out = [];
        foreach ($buckets as $pid => $b) {
            $out[] = [
                'project_id' => $pid,
                'project_key' => (string)($names[$pid]['key'] ?? ''),
                'project_name' => (string)($names[$pid]['name'] ?? ('#' . $pid)),
            ] + $this->finalizeBucket($b);
        }
        usort($out, static fn($a, $b) => $b['cost'] <=> $a['cost'] ?: $b['calls'] <=> $a['calls']);
        return $out;
    }

    /**
     * 按角色聚合（默认 30 天）
     */
    public function byRole(int $days = 30): array
    {
        $since = time() - max(1, $days) * 86400;
        $usage = $this->scanUsage($since);
        $worklogs = $this->scanWorklogs($since);

        $names = $this->roleNames();
        $buckets = [];
        foreach ($usage as $row) {
            $rid = (int)$row['role_id'];
            $buckets[$rid] = $this->initBucket($buckets[$rid] ?? null);
            $this->accumulateUsage($buckets[$rid], $row);
        }
        foreach ($worklogs as $row) {
            $rid = (int)$row['role_id'];
            if ($rid <= 0) {
                continue;
            }
            $buckets[$rid] = $this->initBucket($buckets[$rid] ?? null);
            $this->accumulateWorklog($buckets[$rid], $row);
        }

        $out = [];
        foreach ($buckets as $rid => $b) {
            $out[] = [
                'role_id' => $rid,
                'role_code' => (string)($names[$rid]['code'] ?? ''),
                'role_name' => (string)($names[$rid]['name'] ?? ('#' . $rid)),
            ] + $this->finalizeBucket($b);
        }
        usort($out, static fn($a, $b) => $b['cost'] <=> $a['cost'] ?: $b['calls'] <=> $a['calls']);
        return $out;
    }

    /**
     * 按模型聚合（默认 30 天）
     */
    public function byModel(int $days = 30): array
    {
        $since = time() - max(1, $days) * 86400;
        $usage = $this->scanUsage($since);

        $buckets = [];
        foreach ($usage as $row) {
            $code = (string)$row['model_code'];
            if ($code === '') {
                continue;
            }
            $key = $code . '|' . (string)$row['supplier'];
            $buckets[$key] = $buckets[$key] ?? [
                'model_code' => $code,
                'supplier' => (string)$row['supplier'],
                'calls' => 0, 'failed' => 0, 'prompt_tokens' => 0,
                'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0, 'duration_ms' => 0,
            ];
            $b = &$buckets[$key];
            $b['calls']++;
            if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $b['failed']++;
            }
            $b['prompt_tokens'] += (int)$row['prompt_tokens'];
            $b['completion_tokens'] += (int)$row['completion_tokens'];
            $b['total_tokens'] += (int)$row['total_tokens'];
            $b['cost'] += (float)$row['cost'];
            $b['duration_ms'] += (int)$row['duration_ms'];
            unset($b);
        }

        $out = array_values($buckets);
        foreach ($out as &$b) {
            $b['avg_duration_ms'] = $b['calls'] > 0 ? (int)round($b['duration_ms'] / $b['calls']) : 0;
            $b['failure_rate'] = $b['calls'] > 0 ? round($b['failed'] * 100 / $b['calls'], 1) : 0.0;
            unset($b['duration_ms']);
        }
        usort($out, static fn($a, $b) => $b['cost'] <=> $a['cost'] ?: $b['calls'] <=> $a['calls']);
        return $out;
    }

    /**
     * 按日时间序列（默认 30 天，Asia/Shanghai 日界）
     */
    public function timeseries(int $days = 30): array
    {
        $since = time() - max(1, $days) * 86400;
        $usage = $this->scanUsage($since);

        $tz = new \DateTimeZone('Asia/Shanghai');
        $buckets = [];
        foreach ($usage as $row) {
            $day = (new \DateTime('@' . (int)$row['created_time']))->setTimezone($tz)->format('Y-m-d');
            $buckets[$day] = $buckets[$day] ?? ['date' => $day, 'calls' => 0, 'failed' => 0, 'total_tokens' => 0, 'cost' => 0.0];
            $buckets[$day]['calls']++;
            if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $buckets[$day]['failed']++;
            }
            $buckets[$day]['total_tokens'] += (int)$row['total_tokens'];
            $buckets[$day]['cost'] += (float)$row['cost'];
        }
        ksort($buckets);
        return array_values($buckets);
    }

    /**
     * 调用轨迹流：合并 usage / trajectory / tool_call / node_run 最近记录
     */
    public function traces(array $filters = [], int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $items = [];

        // usage 记录（每次 LLM 调用）
        try {
            $rows = $this->usageRows(null, $limit * 2);
            foreach ($rows as $row) {
                $items[] = [
                    'kind' => 'llm_call',
                    'at' => (int)$row['created_time'],
                    'project_id' => (int)$row['project_id'],
                    'role_id' => (int)$row['role_id'],
                    'model_code' => (string)$row['model_code'],
                    'ref_type' => (string)$row['ref_type'],
                    'ref_id' => (int)$row['ref_id'],
                    'total_tokens' => (int)$row['total_tokens'],
                    'cost' => round((float)$row['cost'], 6),
                    'duration_ms' => (int)$row['duration_ms'],
                    'status' => (string)$row['status'],
                    'summary' => sprintf('%s · %s · %d tok · %dms', (string)$row['model_code'], (string)$row['status'], (int)$row['total_tokens'], (int)$row['duration_ms']),
                ];
            }
        } catch (\Throwable) {
        }

        // 轨迹事件
        try {
            $prototype = ObjectManager::getInstance(AgentTrajectory::class);
            $query = clone $prototype;
            $query->reset()->order(AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')->limit($limit);
            foreach ($query->select()->fetchArray() as $row) {
                $items[] = [
                    'kind' => 'trajectory',
                    'at' => (int)($row[AgentTrajectory::schema_fields_CREATED_TIME] ?? time()),
                    'project_id' => (int)($row[AgentTrajectory::schema_fields_PROJECT_ID] ?? 0),
                    'role_id' => (int)($row[AgentTrajectory::schema_fields_ACTOR_ROLE_ID] ?? 0),
                    'model_code' => '',
                    'ref_type' => (string)($row[AgentTrajectory::schema_fields_REF_TYPE] ?? ''),
                    'ref_id' => (int)($row[AgentTrajectory::schema_fields_REF_ID] ?? 0),
                    'event_kind' => (string)($row[AgentTrajectory::schema_fields_KIND] ?? ''),
                    'total_tokens' => 0,
                    'cost' => 0.0,
                    'duration_ms' => 0,
                    'status' => 'done',
                    'summary' => (string)($row[AgentTrajectory::schema_fields_SUMMARY] ?? ''),
                ];
            }
        } catch (\Throwable) {
        }

        // 工具调用
        try {
            $prototype = ObjectManager::getInstance(AgentToolCall::class);
            $query = clone $prototype;
            $query->reset()->order(AgentToolCall::schema_fields_CALL_ID, 'DESC')->limit($limit);
            foreach ($query->select()->fetchArray() as $row) {
                $items[] = [
                    'kind' => 'tool_call',
                    'at' => (int)($row[AgentToolCall::schema_fields_CREATED_AT] ?? time()),
                    'project_id' => 0,
                    'role_id' => 0,
                    'model_code' => '',
                    'ref_type' => 'tool_call',
                    'ref_id' => (int)($row[AgentToolCall::schema_fields_CALL_ID] ?? 0),
                    'event_kind' => (string)($row[AgentToolCall::schema_fields_SKILL_CODE] ?? ''),
                    'total_tokens' => 0,
                    'cost' => 0.0,
                    'duration_ms' => (int)($row[AgentToolCall::schema_fields_DURATION_MS] ?? 0),
                    'status' => (string)($row[AgentToolCall::schema_fields_STATUS] ?? ''),
                    'summary' => sprintf('tool %s · %s', (string)($row[AgentToolCall::schema_fields_SKILL_CODE] ?? ''), (string)($row[AgentToolCall::schema_fields_STATUS] ?? '')),
                ];
            }
        } catch (\Throwable) {
        }

        // 过滤
        $projectId = (int)($filters['project_id'] ?? 0);
        $roleId = (int)($filters['role_id'] ?? 0);
        $kind = trim((string)($filters['kind'] ?? ''));
        if ($projectId > 0 || $roleId > 0 || $kind !== '') {
            $items = array_values(array_filter($items, static function (array $item) use ($projectId, $roleId, $kind): bool {
                if ($projectId > 0 && (int)$item['project_id'] !== $projectId) {
                    return false;
                }
                if ($roleId > 0 && (int)$item['role_id'] !== $roleId) {
                    return false;
                }
                if ($kind !== '' && (string)($item['kind'] ?? '') !== $kind && (string)($item['event_kind'] ?? '') !== $kind) {
                    return false;
                }
                return true;
            }));
        }

        usort($items, static fn($a, $b) => $b['at'] <=> $a['at']);
        return array_slice($items, 0, $limit);
    }

    /**
     * 总控日报素材：概览 + 消耗 TOP + 异常 + 活跃度（纯数据，供 LLM 与页面共用）
     */
    public function dailyDigest(): array
    {
        $overview = $this->overview();
        $byProject = array_slice($this->byProject(1), 0, 5);
        $byRole = array_slice($this->byRole(7), 0, 5);
        $byModel = array_slice($this->byModel(7), 0, 5);
        $alerts = $this->alerts();

        return [
            'date' => date('Y-m-d'),
            'overview' => $overview,
            'top_projects_today' => $byProject,
            'top_roles_7d' => $byRole,
            'top_models_7d' => $byModel,
            'alerts' => $alerts,
        ];
    }

    /**
     * 阈值告警（真实数据判定）：日成本 / 失败率 / 项目超时 / 巡检深转
     * 每次调用对未解除的告警补写 trajectory monitor_alert（去重：同项目同类型当天一次）
     */
    public function alerts(): array
    {
        $alerts = [];
        $todayStart = strtotime('today');

        // 1) 今日总成本超阈值
        $todayUsage = $this->summarizeUsage($this->scanUsage($todayStart));
        if ($todayUsage['cost'] > self::DAILY_COST_ALERT) {
            $alerts[] = $this->makeAlert('daily_cost', 0, sprintf('今日 AI 成本 ¥%.2f 超阈值 ¥%.2f', $todayUsage['cost'], self::DAILY_COST_ALERT), [
                'cost' => $todayUsage['cost'], 'threshold' => self::DAILY_COST_ALERT,
            ]);
        }

        // 2) 近 7 天失败率超阈值
        $weekUsage = $this->scanUsage(time() - 7 * 86400);
        $weekSummary = $this->summarizeUsage($weekUsage);
        if ($weekSummary['calls'] >= 10 && $weekSummary['failure_rate'] > self::FAILURE_RATE_ALERT) {
            $alerts[] = $this->makeAlert('failure_rate', 0, sprintf('近7天调用失败率 %.1f%% 超阈值 %.1f%%（%d/%d）', $weekSummary['failure_rate'], self::FAILURE_RATE_ALERT, $weekSummary['failed'], $weekSummary['calls']), [
                'failure_rate' => $weekSummary['failure_rate'], 'calls' => $weekSummary['calls'], 'failed' => $weekSummary['failed'],
            ]);
        }

        // 3) 项目超时工时（近 7 天）
        foreach ($this->scanWorklogs(time() - 7 * 86400) as $row) {
            $overtime = (int)($row['overtime_minutes'] ?? 0);
            if ($overtime > self::PROJECT_OVERTIME_ALERT_MINUTES) {
                $pid = (int)$row['project_id'];
                $alerts[] = $this->makeAlert('project_overtime', $pid, sprintf('项目 #%d 近7天超时工时 %d 分钟超阈值 %d', $pid, $overtime, self::PROJECT_OVERTIME_ALERT_MINUTES), [
                    'project_id' => $pid, 'overtime_minutes' => $overtime,
                ]);
                break; // 每项目每日一条，首个超阈值项目即可
            }
        }

        // 4) 今日巡检深转
        $deepCount = $this->countTrajectorySince('patrol_deep', $todayStart);
        if ($deepCount > 0) {
            $alerts[] = $this->makeAlert('patrol_deep', 0, sprintf('今日巡检深转 %d 次：存在停滞工作现场需人工/总控关注', $deepCount), [
                'count' => $deepCount,
            ]);
        }

        return $alerts;
    }

    // ------------------------------------------------------------------
    // 内部：数据扫描与聚合
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function scanUsage(?int $since = null, int $limit = self::MAX_SCAN_ROWS): array
    {
        return $this->usageRows($since, $limit);
    }

    /** @return array<int,array<string,mixed>> */
    private function usageRows(?int $since, int $limit): array
    {
        $prototype = ObjectManager::getInstance(AgentUsageRecord::class);
        $query = clone $prototype;
        $query->reset();
        if ($since !== null) {
            $query->where(AgentUsageRecord::schema_fields_CREATED_TIME, $since, '>=');
        }
        $rows = $query->order(AgentUsageRecord::schema_fields_USAGE_ID, 'DESC')
            ->limit($limit)
            ->select()->fetchArray();
        return is_array($rows) ? $rows : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function scanWorklogs(int $since): array
    {
        $prototype = ObjectManager::getInstance(AgentWorklog::class);
        $rows = (clone $prototype)->reset()
            ->where(AgentWorklog::schema_fields_CREATED_TIME, $since, '>=')
            ->where(AgentWorklog::schema_fields_STATUS, AgentWorklog::STATUS_DONE)
            ->limit(self::MAX_SCAN_ROWS)
            ->select()->fetchArray();
        return is_array($rows) ? $rows : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function scanTrajectories(int $since): array
    {
        $prototype = ObjectManager::getInstance(AgentTrajectory::class);
        $rows = (clone $prototype)->reset()
            ->where(AgentTrajectory::schema_fields_CREATED_TIME, $since, '>=')
            ->limit(self::MAX_SCAN_ROWS)
            ->select()->fetchArray();
        return is_array($rows) ? $rows : [];
    }

    private function summarizeUsage(array $rows): array
    {
        $s = ['calls' => 0, 'failed' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0, 'duration_ms' => 0];
        foreach ($rows as $row) {
            $s['calls']++;
            if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $s['failed']++;
            }
            $s['prompt_tokens'] += (int)($row['prompt_tokens'] ?? 0);
            $s['completion_tokens'] += (int)($row['completion_tokens'] ?? 0);
            $s['total_tokens'] += (int)($row['total_tokens'] ?? 0);
            $s['cost'] += (float)($row['cost'] ?? 0);
            $s['duration_ms'] += (int)($row['duration_ms'] ?? 0);
        }
        $s['cost'] = round($s['cost'], 6);
        $s['avg_duration_ms'] = $s['calls'] > 0 ? (int)round($s['duration_ms'] / $s['calls']) : 0;
        $s['failure_rate'] = $s['calls'] > 0 ? round($s['failed'] * 100 / $s['calls'], 1) : 0.0;
        unset($s['duration_ms']);
        return $s;
    }

    private function accumulateUsage(array &$b, array $row): void
    {
        $b['calls']++;
        if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
            $b['failed']++;
        }
        $b['prompt_tokens'] += (int)($row['prompt_tokens'] ?? 0);
        $b['completion_tokens'] += (int)($row['completion_tokens'] ?? 0);
        $b['total_tokens'] += (int)($row['total_tokens'] ?? 0);
        $b['cost'] += (float)($row['cost'] ?? 0);
        $b['duration_ms'] += (int)($row['duration_ms'] ?? 0);
    }

    private function accumulateWorklog(array &$b, array $row): void
    {
        $b['worklog_count']++;
        $b['actual_minutes'] += (int)($row[AgentWorklog::schema_fields_ACTUAL_MINUTES] ?? 0);
        $b['overtime_minutes'] += (int)($row[AgentWorklog::schema_fields_OVERTIME_MINUTES] ?? 0);
    }

    private function initBucket(?array $b): array
    {
        return $b ?? [
            'calls' => 0, 'failed' => 0, 'prompt_tokens' => 0,
            'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0,
            'duration_ms' => 0, 'worklog_count' => 0, 'actual_minutes' => 0,
            'overtime_minutes' => 0, 'trajectory_events' => 0,
        ];
    }

    private function finalizeBucket(array $b): array
    {
        $b['cost'] = round($b['cost'], 6);
        $b['failure_rate'] = $b['calls'] > 0 ? round($b['failed'] * 100 / $b['calls'], 1) : 0.0;
        $b['avg_duration_ms'] = $b['calls'] > 0 ? (int)round($b['duration_ms'] / $b['calls']) : 0;
        unset($b['duration_ms']);
        return $b;
    }

    private function makeAlert(string $type, int $projectId, string $summary, array $payload): array
    {
        // 同类型+同项目当天去重：已存在 monitor_alert 轨迹则不重复补写
        $dedup = $this->hasAlertToday($type, $projectId);
        if (!$dedup) {
            try {
                ObjectManager::getInstance(AgentLedgerService::class)->track('monitor_alert', [
                    'project_id' => $projectId,
                    'ref_type' => 'monitor',
                    'actor_role_id' => 0,
                    'actor_agent_code' => 'ops_controller',
                    'summary' => '[监控告警] ' . $summary,
                    'payload' => ['alert_type' => $type] + $payload,
                ]);
            } catch (\Throwable) {
            }
        }
        return [
            'type' => $type,
            'project_id' => $projectId,
            'summary' => $summary,
            'payload' => $payload,
            'recorded' => !$dedup,
            'at' => time(),
        ];
    }

    private function hasAlertToday(string $type, int $projectId): bool
    {
        try {
            $prototype = ObjectManager::getInstance(AgentTrajectory::class);
            $todayStart = strtotime('today');
            $rows = (clone $prototype)->reset()
                ->where(AgentTrajectory::schema_fields_KIND, 'monitor_alert')
                ->where(AgentTrajectory::schema_fields_CREATED_TIME, $todayStart, '>=')
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                $payload = $row[AgentTrajectory::schema_fields_PAYLOAD_JSON] ?? '';
                $data = is_string($payload) ? (json_decode($payload, true) ?: []) : (array)$payload;
                if (($data['alert_type'] ?? '') === $type && (int)($row[AgentTrajectory::schema_fields_PROJECT_ID] ?? 0) === $projectId) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function countRows(string $modelClass, ?string $field = null, mixed $value = null): int
    {
        try {
            $prototype = ObjectManager::getInstance($modelClass);
            $query = clone $prototype;
            $query->reset();
            if ($field !== null) {
                $query->where($field, $value);
            }
            return (int)$query->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function countRowsSince(string $modelClass, string $field, int $since): int
    {
        try {
            $prototype = ObjectManager::getInstance($modelClass);
            return (int)(clone $prototype)->reset()
                ->where($field, $since, '>=')
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function countTrajectorySince(string $kind, int $since): int
    {
        try {
            $prototype = ObjectManager::getInstance(AgentTrajectory::class);
            return (int)(clone $prototype)->reset()
                ->where(AgentTrajectory::schema_fields_KIND, $kind)
                ->where(AgentTrajectory::schema_fields_CREATED_TIME, $since, '>=')
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<int,array{key:string,name:string}> */
    private function projectNames(): array
    {
        $out = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentProject::class))->reset()
                ->limit(500)->select()->fetchArray();
            foreach ((array)$rows as $row) {
                $id = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
                if ($id > 0) {
                    $out[$id] = [
                        'key' => (string)($row[AgentProject::schema_fields_PROJECT_KEY] ?? ''),
                        'name' => (string)($row[AgentProject::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** @return array<int,array{code:string,name:string}> */
    private function roleNames(): array
    {
        $out = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentRole::class))->reset()
                ->limit(500)->select()->fetchArray();
            foreach ((array)$rows as $row) {
                $id = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0);
                if ($id > 0) {
                    $out[$id] = [
                        'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                        'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }
}
