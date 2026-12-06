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

    /**
     * BUG-280：数据腿查询失败 ledger——每腿 catch 记录简短错误，
     * traces() 随结果透出，模板可渲染可见降级告示，消除「假健康信号」。
     * @var array<string,string>
     */
    private array $legErrors = [];

    /**
     * BUG-197 立法执法：catch 空吞零留证禁止——统一留证入口。
     */
    private function logLegError(string $leg, \Throwable $e): void
    {
        $msg = substr($e->getMessage(), 0, 200);
        $this->legErrors[$leg] = $msg;
        error_log('[AgentMonitorService] leg=' . $leg . ' failed: ' . $msg);
    }

    /**
     * traces() 附带腿失败 ledger（有腿失败才出现此键）。
     * @return array<string,string>
     */
    public function legErrors(): array
    {
        return $this->legErrors;
    }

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
        } catch (\Throwable $e) {
            $this->logLegError('reap_stale_tasks', $e);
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
                // BUG-369（2026-12-04）：已删除角色的 usage 化石行服务端直吐 '#rid'
                // 占位——前端 nameFn fallback（role_name 非空即采信）永不触发，tombstone
                // 文案漏网。源头立法：缺名即「已删除角色」，用户不再把历史遗迹当渲染故障。
                'role_name' => (string)($names[$rid]['name'] ?? __('已删除角色 %{1}', [$rid])),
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
                'calls' => 0, 'failed' => 0, 'circuit_skips' => 0, 'real_calls' => 0, 'prompt_tokens' => 0,
                'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0, 'duration_ms' => 0,
            ];
            $b = &$buckets[$key];
            $b['calls']++;
            if ($this->isCircuitSkipRow($row)) {
                $b['circuit_skips']++;
            } else {
                $b['real_calls']++;
                if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                    $b['failed']++;
                }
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
            $b['failure_rate'] = $b['real_calls'] > 0 ? round($b['failed'] * 100 / $b['real_calls'], 1) : 0.0;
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
            $buckets[$day] = $buckets[$day] ?? ['date' => $day, 'calls' => 0, 'failed' => 0, 'circuit_skips' => 0, 'total_tokens' => 0, 'cost' => 0.0];
            $buckets[$day]['calls']++;
            if ($this->isCircuitSkipRow($row)) {
                $buckets[$day]['circuit_skips']++;
            } elseif (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $buckets[$day]['failed']++;
            }
            $buckets[$day]['total_tokens'] += (int)$row['total_tokens'];
            $buckets[$day]['cost'] += (float)$row['cost'];
        }
        ksort($buckets);
        return array_values($buckets);
    }

    /**
     * 调用轨迹流：合并 usage / trajectory / tool_call 最近记录
     *
     * BUG-282：过滤 SQL 下沉——旧实现合并最近窗口后内存过滤，过滤结果只是
     * 「最近 N 条里恰好命中」的采样残影（语义误导：筛选后稀疏甚至全空不代表
     * 该对象真无轨迹）。下沉后每腿 SQL 侧先过滤再取最近 limit，语义=「符合条件
     * 的最近 N 条」。kind 过滤语义：llm_call/trajectory/tool_call 为腿类聚合词，
     * 其余值匹配 trajectory.kind 或 tool_call.skill_code（与原内存过滤同义）。
     * tool_call 表无 project/role 列——项目/角色过滤激活时该腿结构性不可满足，
     * 与原内存过滤（project_id=0/role_id=0 必不匹配）同义地直接跳过。
     */
    public function traces(array $filters = [], int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $items = [];

        $projectId = (int)($filters['project_id'] ?? 0);
        $roleId = (int)($filters['role_id'] ?? 0);
        $kind = trim((string)($filters['kind'] ?? ''));
        $legKinds = ['llm_call', 'trajectory', 'tool_call'];
        $matchUsage = $kind === '' || $kind === 'llm_call';
        $matchTrajectory = $kind === '' || $kind === 'trajectory' || !in_array($kind, $legKinds, true);
        $matchToolCall = $kind === '' || $kind === 'tool_call' || !in_array($kind, $legKinds, true);

        // usage 记录（每次 LLM 调用）
        if ($matchUsage) {
            try {
                $prototype = ObjectManager::getInstance(AgentUsageRecord::class);
                $query = clone $prototype;
                $query->reset();
                if ($projectId > 0) {
                    $query->where(AgentUsageRecord::schema_fields_PROJECT_ID, $projectId);
                }
                if ($roleId > 0) {
                    $query->where(AgentUsageRecord::schema_fields_ROLE_ID, $roleId);
                }
                $rows = $query->order(AgentUsageRecord::schema_fields_USAGE_ID, 'DESC')
                    ->limit($limit * 2)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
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
            } catch (\Throwable $e) {
                $this->logLegError('usage_rows', $e);
            }
        }

        // 轨迹事件
        if ($matchTrajectory) {
            try {
                $prototype = ObjectManager::getInstance(AgentTrajectory::class);
                $query = clone $prototype;
                $query->reset();
                if ($projectId > 0) {
                    $query->where(AgentTrajectory::schema_fields_PROJECT_ID, $projectId);
                }
                if ($roleId > 0) {
                    $query->where(AgentTrajectory::schema_fields_ACTOR_ROLE_ID, $roleId);
                }
                if ($kind !== '' && !in_array($kind, $legKinds, true)) {
                    $query->where(AgentTrajectory::schema_fields_KIND, $kind);
                }
                $query->order(AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')->limit($limit);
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
            } catch (\Throwable $e) {
                $this->logLegError('trajectory_rows', $e);
            }
        }

        // 工具调用（表无 project/role 列——项目/角色过滤激活时结构性不可满足，直接跳过）
        if ($matchToolCall && $projectId === 0 && $roleId === 0) {
            try {
                $prototype = ObjectManager::getInstance(AgentToolCall::class);
                $query = clone $prototype;
                $query->reset();
                if ($kind !== '' && !in_array($kind, $legKinds, true)) {
                    $query->where(AgentToolCall::schema_fields_SKILL_CODE, $kind);
                }
                $query->order(AgentToolCall::schema_fields_CALL_ID, 'DESC')->limit($limit);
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
            } catch (\Throwable $e) {
                $this->logLegError('tool_call_rows', $e);
            }
        }

        usort($items, static fn($a, $b) => $b['at'] <=> $a['at']);
        return array_slice($items, 0, $limit);
    }

    /**
     * BUG-282：traces 筛选控件数据源——项目/角色可选集（id=>名称）。
     * @return array<int,string>
     */
    public function projectOptions(): array
    {
        $out = [];
        foreach ($this->projectNames() as $id => $meta) {
            $name = (string)($meta['name'] ?? '');
            $out[$id] = $name !== '' ? $name : ('#' . $id);
        }
        return $out;
    }

    /**
     * @return array<int,string>
     */
    public function roleOptions(): array
    {
        $out = [];
        foreach ($this->roleNames() as $id => $meta) {
            $name = (string)($meta['name'] ?? '');
            $out[$id] = $name !== '' ? $name : ('#' . $id);
        }
        return $out;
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
        // BUG-320（2026-12-03 R196）：分母口径断裂——BUG-314 把 failure_rate 改为
        // failed/real_calls（排除熔断预拒绝），但触发门槛与括号展示仍用 calls
        // 总口径（含 circuit skips）：文本自证断裂「31.4%（2032/6480）」
        // 2032/6480=31.3% 是旧口径残影，新口径下数字对不上括号，告警可读性
        // 二次失真。统一 real_calls：门槛与展示同口径，熔断量以附注呈现。
        $circuitNote = $weekSummary['circuit_skips'] > 0 ? sprintf('，另熔断预拒绝 %d 次不计入', $weekSummary['circuit_skips']) : '';
        // BUG-336（2026-12-03 R210）：归因+迟滞双立法——
        // ①零归因病灶：告警只有全局比率数字，没说谁失败、哪类错误、上游环境
        //   还是框架链路，读者必须自行挖 6480 行 usage 才能处置——注意力税。
        //   附 top 失败模型归因（模型×失败率×real_calls 样本量+错误签名首类）。
        // ②静态重复噪音：7 天滚动窗口下根因未消期间比率每日自然超阈，
        //   「同项目同类型当天一次」日级去重反而保证每日一发——同一个静态事实
        //   每天烧一条告警注意力（实证 12-01~12-03 三连 25.6%→29.1%→31.4%
        //   全因 grok-4.7/deepseek 上游环境死亡，R205 已裁决非框架病）。
        //   迟滞门立法：状态化 refire 仅三种情形——a) 阈下→超阈新激活；
        //   b) 已激活但比率较上次告警恶化 ≥3 个点；c) 归因主犯换血（新晋
        //   dominant failing model 上次没出现过）。同态重复 suppress（轨迹
        //   不落账，告警面仍实时可见——压制的是重复叙事不是实时事实）。
        $dominant = $this->dominantFailingModels($weekUsage);
        $attribution = '';
        if ($dominant !== []) {
            $parts = [];
            foreach (array_slice($dominant, 0, 3) as $dm) {
                $parts[] = sprintf('%s %.0f%%（%d 败/%d 调）', $dm['model'], $dm['rate'], $dm['failed'], $dm['real_calls']);
            }
            $attribution = '，主犯：' . implode('、', $parts);
        }
        if ($weekSummary['real_calls'] >= 10 && $weekSummary['failure_rate'] > self::FAILURE_RATE_ALERT) {
            $gate = $this->failureRateAlertGate($weekSummary['failure_rate'], array_column($dominant, 'model'));
            $summary = sprintf('近7天调用失败率 %.1f%% 超阈值 %.1f%%（%d/%d）%s%s%s', $weekSummary['failure_rate'], self::FAILURE_RATE_ALERT, $weekSummary['failed'], $weekSummary['real_calls'], $circuitNote, $attribution, $gate['note']);
            if ($gate['fire']) {
                $alerts[] = $this->makeAlert('failure_rate', 0, $summary, [
                    'failure_rate' => $weekSummary['failure_rate'], 'calls' => $weekSummary['real_calls'], 'failed' => $weekSummary['failed'],
                    'circuit_skips' => $weekSummary['circuit_skips'],
                    'dominant_models' => $dominant,
                    'escalation' => $gate['reason'],
                ]);
            } else {
                // 同态重复压制：不落账但实时事实仍在告警面可见（带 suppressed 标记，
                // 总控日报读者一眼分辨「静态持续」与「新增恶化」——压制的是重复叙事
                // 不是事实本身，监控页/日报维持知情权零损失）
                $alerts[] = [
                    'type' => 'failure_rate',
                    'project_id' => 0,
                    'summary' => $summary . '（同态持续，非新增恶化，已压制重复落账）',
                    'payload' => [
                        'failure_rate' => $weekSummary['failure_rate'], 'calls' => $weekSummary['real_calls'], 'failed' => $weekSummary['failed'],
                        'dominant_models' => $dominant,
                    ],
                    'recorded' => false,
                    'suppressed' => true,
                    'at' => time(),
                ];
            }
        } else {
            // 回落阈下：状态复位（下一次超阈重新视为新激活）。
            // 仅当此前处于 active 才写——监控页每视图都过这里，无条件写是纯 IO 税。
            $prev = $this->readAlertHysteresis('failure_rate');
            if (!empty($prev['active'])) {
                $this->writeAlertHysteresis('failure_rate', ['active' => false, 'rate' => $weekSummary['failure_rate'], 'at' => time()]);
            }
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

    /**
     * BUG-314：circuit_open 短路行判定——熔断器保护性预拒绝，请求从未触达
     * 供应商（零上游流量），既非供应商失败也非成功，不得计入失败率分子分母。
     * 生产实证（2026-12-03）：grok-4.7 7 天 1465 行 failed 中 1264 行（86%）是
     * circuit_open 回声——真实 empty_success/api_fail 失败后 sticky 熔断窗内
     * 每次 failover hop 试探都被短路计数，把该模型失败率虚增到 90%（真实口径
     * ~55%），「90% 失败率」告警放大失真、模型横向对比全部错位。
     */
    private function isCircuitSkipRow(array $row): bool
    {
        return str_starts_with((string)($row['error'] ?? ''), 'circuit_open');
    }

    private function summarizeUsage(array $rows): array
    {
        $s = ['calls' => 0, 'failed' => 0, 'circuit_skips' => 0, 'real_calls' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0, 'duration_ms' => 0];
        foreach ($rows as $row) {
            $s['calls']++;
            $isCircuit = $this->isCircuitSkipRow($row);
            if ($isCircuit) {
                $s['circuit_skips']++;
            } else {
                $s['real_calls']++;
                if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                    $s['failed']++;
                }
            }
            $s['prompt_tokens'] += (int)($row['prompt_tokens'] ?? 0);
            $s['completion_tokens'] += (int)($row['completion_tokens'] ?? 0);
            $s['total_tokens'] += (int)($row['total_tokens'] ?? 0);
            $s['cost'] += (float)($row['cost'] ?? 0);
            $s['duration_ms'] += (int)($row['duration_ms'] ?? 0);
        }
        $s['cost'] = round($s['cost'], 6);
        $s['avg_duration_ms'] = $s['calls'] > 0 ? (int)round($s['duration_ms'] / $s['calls']) : 0;
        $s['failure_rate'] = $s['real_calls'] > 0 ? round($s['failed'] * 100 / $s['real_calls'], 1) : 0.0;
        unset($s['duration_ms']);
        return $s;
    }

    private function accumulateUsage(array &$b, array $row): void
    {
        $b['calls']++;
        if ($this->isCircuitSkipRow($row)) {
            $b['circuit_skips']++;
        } else {
            $b['real_calls']++;
            if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $b['failed']++;
            }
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
            'calls' => 0, 'failed' => 0, 'circuit_skips' => 0, 'real_calls' => 0, 'prompt_tokens' => 0,
            'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0,
            'duration_ms' => 0, 'worklog_count' => 0, 'actual_minutes' => 0,
            'overtime_minutes' => 0, 'trajectory_events' => 0,
        ];
    }

    private function finalizeBucket(array $b): array
    {
        $b['cost'] = round($b['cost'], 6);
        $b['failure_rate'] = $b['real_calls'] > 0 ? round($b['failed'] * 100 / $b['real_calls'], 1) : 0.0;
        $b['avg_duration_ms'] = $b['calls'] > 0 ? (int)round($b['duration_ms'] / $b['calls']) : 0;
        unset($b['duration_ms']);
        return $b;
    }

    /**
     * BUG-336：失败主犯归因——7 天窗口内按 model_code+supplier 分桶（排除熔断
     * 预拒绝），筛 real_calls≥5 且失败率≥50% 的模型，按失败量降序取 top。
     * 每条附 error 首类签名（connect/timeout/quota/empty_success/其他），
     * 告警读者一眼分辨「上游环境死亡」vs「框架链路病灶」。
     *
     * @param array<int,array<string,mixed>> $weekUsage
     * @return array<int,array{model:string,rate:float,failed:int,real_calls:int,error_class:string}>
     */
    private function dominantFailingModels(array $weekUsage): array
    {
        $buckets = [];
        foreach ($weekUsage as $row) {
            if ($this->isCircuitSkipRow($row)) {
                continue;
            }
            $code = trim((string)($row['model_code'] ?? ''));
            if ($code === '') {
                $code = '(未解析模型)';
            }
            $key = $code . '|' . (string)($row['supplier'] ?? '');
            $buckets[$key] = $buckets[$key] ?? ['model' => $code, 'real_calls' => 0, 'failed' => 0, 'errors' => []];
            $buckets[$key]['real_calls']++;
            if (($row['status'] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                $buckets[$key]['failed']++;
                $err = (string)($row['error'] ?? '');
                $class = match (true) {
                    str_contains($err, 'Failed to connect'), str_contains($err, 'connect') => 'connect',
                    str_contains($err, '超时'), str_contains($err, 'timeout') => 'timeout',
                    str_contains($err, 'empty_success') => 'empty_success',
                    str_contains($err, 'quota'), str_contains($err, '配额') => 'quota',
                    default => 'other',
                };
                $buckets[$key]['errors'][$class] = ($buckets[$key]['errors'][$class] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($buckets as $b) {
            if ($b['real_calls'] < 5 || $b['failed'] === 0) {
                continue;
            }
            $rate = round($b['failed'] * 100 / $b['real_calls'], 1);
            if ($rate < 50.0) {
                continue;
            }
            arsort($b['errors']);
            $out[] = [
                'model' => $b['model'],
                'rate' => $rate,
                'failed' => $b['failed'],
                'real_calls' => $b['real_calls'],
                'error_class' => (string)array_key_first($b['errors']),
            ];
        }
        usort($out, static fn($a, $b) => $b['failed'] <=> $a['failed']);
        return array_slice($out, 0, 5);
    }

    /**
     * BUG-336：失败率告警迟滞门——三种 refire 情形（新激活/恶化≥3点/主犯换血），
     * 同态重复压制不落账。状态存 var/agent_alert_hysteresis.json（与
     * ModelBreakerService 同型文件共享，读失败/损坏一律视为无状态=可 fire，
     * 宁可多发一条不可漏报真恶化）。
     *
     * @param array<int,string> $dominantModels
     * @return array{fire:bool,reason:string,note:string}
     */
    private function failureRateAlertGate(float $rate, array $dominantModels): array
    {
        $prev = $this->readAlertHysteresis('failure_rate');
        sort($dominantModels);
        if (empty($prev['active'])) {
            $this->writeAlertHysteresis('failure_rate', ['active' => true, 'rate' => $rate, 'models' => $dominantModels, 'at' => time()]);
            return ['fire' => true, 'reason' => 'activation', 'note' => ''];
        }
        $prevRate = (float)($prev['rate'] ?? 0.0);
        $prevModels = (array)($prev['models'] ?? []);
        sort($prevModels);
        if ($rate >= $prevRate + 3.0) {
            $this->writeAlertHysteresis('failure_rate', ['active' => true, 'rate' => $rate, 'models' => $dominantModels, 'at' => time()]);
            return ['fire' => true, 'reason' => 'worsened', 'note' => sprintf('（较上次告警 %.1f%% 恶化 %.1f 点）', $prevRate, $rate - $prevRate)];
        }
        if ($dominantModels !== $prevModels) {
            $new = array_diff($dominantModels, $prevModels);
            $this->writeAlertHysteresis('failure_rate', ['active' => true, 'rate' => $rate, 'models' => $dominantModels, 'at' => time()]);
            return ['fire' => true, 'reason' => 'dominant_shift', 'note' => sprintf('（主犯换血：新晋 %s）', implode('、', $new) ?: '构成变化')];
        }
        return ['fire' => false, 'reason' => 'static_duplicate', 'note' => ''];
    }

    /** 迟滞状态文件路径——protected 供单测局部替身指向 tmp（生产行为不变） */
    protected function alertHysteresisFile(): string
    {
        return BP . 'var/agent_alert_hysteresis.json';
    }

    /** @return array<string,mixed> */
    private function readAlertHysteresis(string $type): array
    {
        try {
            $file = $this->alertHysteresisFile();
            if (!is_file($file)) {
                return [];
            }
            $data = json_decode((string)file_get_contents($file), true);
            $entry = is_array($data) ? ($data[$type] ?? null) : null;
            return is_array($entry) ? $entry : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string,mixed> $entry */
    private function writeAlertHysteresis(string $type, array $entry): void
    {
        try {
            $file = $this->alertHysteresisFile();
            $data = [];
            if (is_file($file)) {
                $decoded = json_decode((string)file_get_contents($file), true);
                $data = is_array($decoded) ? $decoded : [];
            }
            $data[$type] = $entry;
            $tmp = $file . '.tmp';
            if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
                rename($tmp, $file);
            }
        } catch (\Throwable) {
        }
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
            } catch (\Throwable $e) {
                $this->logLegError('monitor_alert_track', $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('has_alert_today', $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('count_rows:' . substr((string)strrchr($modelClass, '\\'), 1), $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('count_rows_since:' . substr((string)strrchr($modelClass, '\\'), 1), $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('count_trajectory_since:' . $kind, $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('project_names', $e);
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
        } catch (\Throwable $e) {
            $this->logLegError('role_names', $e);
        }
        return $out;
    }
}
