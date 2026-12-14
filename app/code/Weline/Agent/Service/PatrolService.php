<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentPatrol;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentTrajectory;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;

/**
 * 状态巡检引擎（P6）
 *
 * - syncNodePatrols()：扫描启用流程图中 inspect_interval>0 的节点，
 *   upsert scope=node 的巡检行（ref_id = "flow_id:node_key"）。
 * - runDue()：拉取 next_check_at 到期的 enabled 巡检，计算状态 hash：
 *   * hash 变化 → unchanged_count=0，更新 last_state_hash
 *   * hash 不变 → unchanged_count++；达到 3 次且过 expect_by（或无截止）
 *     → 证据门控（BUG-154）：停滞证据（老化未结任务/卡死运行/失败淤积/
 *     节点失败）存在才深度巡检——「无变化」≠「停滞」，健康静默不该烧
 *     LLM 回合；无证据时 unchanged 停在阈值，证据扫描每轮照跑、证据
 *     出现当轮即触发。
 *   深度巡检后 unchanged_count 清零、next_check_at 顺延一个间隔，防止刷屏。
 */
class PatrolService
{
    private const UNCHANGED_THRESHOLD = 3;
    private const MAX_PATROLS_PER_RUN = 10;
    /** 管理层巡检默认间隔：1 小时无下属动静即进入观察（硬编码口径） */
    private const ROLE_PATROL_INTERVAL = 3600;
    /** 节点巡检自动间隔（inspect_interval 键缺失/null 时）：30 分钟 */
    private const NODE_PATROL_DEFAULT_INTERVAL = 1800;
    /** 流程牵头人巡检间隔：1 小时（证据门控下健康时几乎零 LLM 成本） */
    private const FLOW_PATROL_INTERVAL = 3600;
    /** 失败翻牌延迟（秒）：run 终败后巡检行提前到期的聚合窗 */
    private const EXPEDITE_DELAY_SECONDS = 60;

    public function __construct(
        private readonly ?AgentRuntimeService $runtime = null,
        private readonly ?AgentLedgerService $ledger = null,
    ) {}

    /** 节点巡检同步：流程图 inspect_interval>0 → AgentPatrol(scope=node) */
    public function syncNodePatrols(): int
    {
        $synced = 0;
        try {
            $flowProto = ObjectManager::getInstance(AgentFlow::class);
            $flowRows = clone $flowProto;
            $flowRows = $flowRows->reset()
                ->where(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE)
                ->limit(200)
                ->select()->fetchArray();
            if (!is_array($flowRows)) {
                $flowRows = [];
            }

            $patrolProto = ObjectManager::getInstance(AgentPatrol::class);
            foreach ($flowRows as $flow) {
                if (!is_array($flow)) {
                    continue;
                }
                $flowId = (int)($flow[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                $graph = json_decode((string)($flow[AgentFlow::schema_fields_GRAPH_JSON] ?? ''), true);
                $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
                foreach ($nodes as $node) {
                    // 三态语义（2026-12-05 流程韧性）：键缺失/null=自动（系统默认节奏）、
                    // 显式 0=用户明确不巡检、>0=自定义秒数。旧语义「缺省即 0=不巡检」
                    // 导致巡检体系事实瘫痪——生产线烧穿数小时无人知晓即标本
                    $interval = !isset($node['inspect_interval'])
                        ? self::NODE_PATROL_DEFAULT_INTERVAL
                        : (int)$node['inspect_interval'];
                    if ($interval <= 0) {
                        continue;
                    }
                    $nodeKey = (string)($node['node_key'] ?? '');
                    $roleId = (int)($node['role_id'] ?? 0);
                    if ($flowId <= 0 || $nodeKey === '' || $roleId <= 0) {
                        continue;
                    }
                    $this->upsertPatrol($patrolProto, 'node', $flowId . ':' . $nodeKey, $roleId, $interval);
                    $synced++;
                }
            }
        } catch (\Throwable) {
        }
        return $synced;
    }

    /** 项目巡检 upsert（供项目级调度/后台使用） */
    public function upsertProjectPatrol(int $projectId, int $roleId, int $intervalSeconds, ?int $expectBy = null): void
    {
        if ($projectId <= 0 || $roleId <= 0 || $intervalSeconds <= 0) {
            return;
        }
        $proto = ObjectManager::getInstance(AgentPatrol::class);
        $this->upsertPatrol($proto, 'project', (string)$projectId, $roleId, $intervalSeconds, $expectBy);
    }

    /**
     * 流程牵头人巡检同步（2026-12-05 流程韧性）：
     * 每条 active flow 保证存在 scope=flow 巡检行，执行者 = lead_role_id
     * （缺省回退拓扑末节点角色——验收/总监类角色通常在最后）；lead 缺失或
     * 角色禁用时该行置 disabled（流程还在但无人可巡≠删除，恢复 lead 后自愈）。
     * 牵头人是流程健康的「上级检查」责任人：失败证据深检、FLOW_RESUME 续跑、
     * REPORT 上报全部由它发出。
     */
    public function syncFlowPatrols(): int
    {
        $synced = 0;
        try {
            $flowRows = (clone ObjectManager::getInstance(AgentFlow::class))
                ->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE)
                ->limit(200)
                ->select()->fetchArray();
            $patrolProto = ObjectManager::getInstance(AgentPatrol::class);
            foreach ((array)$flowRows as $flow) {
                if (!is_array($flow)) {
                    continue;
                }
                $flowId = (int)($flow[AgentFlow::schema_fields_FLOW_ID] ?? 0);
                if ($flowId <= 0) {
                    continue;
                }
                $leadRoleId = $this->resolveLeadRoleIdFromRow($flow);
                $existing = $this->findPatrol($patrolProto, AgentPatrol::SCOPE_FLOW, (string)$flowId);
                if ($leadRoleId <= 0 || !$this->roleEnabled($leadRoleId)) {
                    // 无牵头人/牵头人禁用 → 停用该行（保留状态，lead 恢复后下轮自愈）
                    if ($existing && $existing->getId()
                        && $existing->getData(AgentPatrol::schema_fields_ENABLED) === 'enabled') {
                        try {
                            $existing->setData(AgentPatrol::schema_fields_ENABLED, 'disabled');
                            $existing->save();
                        } catch (\Throwable) {
                        }
                    }
                    continue;
                }
                if ($existing && $existing->getId()) {
                    // 已有行：角色漂移时跟换执行者，enable 复活；间隔不动（用户可调）
                    try {
                        $dirty = false;
                        if ((int)$existing->getData(AgentPatrol::schema_fields_ROLE_ID) !== $leadRoleId) {
                            $existing->setData(AgentPatrol::schema_fields_ROLE_ID, $leadRoleId);
                            $dirty = true;
                        }
                        if ($existing->getData(AgentPatrol::schema_fields_ENABLED) !== 'enabled') {
                            $existing->setData(AgentPatrol::schema_fields_ENABLED, 'enabled');
                            $dirty = true;
                        }
                        if ($dirty) {
                            $existing->save();
                        }
                    } catch (\Throwable) {
                    }
                    continue;
                }
                $this->upsertPatrol($patrolProto, AgentPatrol::SCOPE_FLOW, (string)$flowId, $leadRoleId, self::FLOW_PATROL_INTERVAL);
                $synced++;
            }
        } catch (\Throwable) {
        }
        return $synced;
    }

    /**
     * 解析流程牵头角色：lead_role_id>0 取之；否则拓扑末节点（graph 节点数组
     * 顺序即拓扑序——无边时按序补链）最后一个个 role_id>0 的节点角色回退。
     * 验收/总监类节点通常在末尾，回退语义贴合「上级检查」心智。
     */
    public function resolveLeadRoleId(AgentFlow $flow): int
    {
        $lead = (int)$flow->getData(AgentFlow::schema_fields_LEAD_ROLE_ID);
        if ($lead > 0) {
            return $lead;
        }
        $graph = $flow->getGraph();
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $rid = (int)($nodes[$i]['role_id'] ?? 0);
            if ($rid > 0) {
                return $rid;
            }
        }
        return 0;
    }

    /** fetchArray 行形态同上（数组访问版，免模型装载开销） */
    private function resolveLeadRoleIdFromRow(array $flowRow): int
    {
        $lead = (int)($flowRow[AgentFlow::schema_fields_LEAD_ROLE_ID] ?? 0);
        if ($lead > 0) {
            return $lead;
        }
        $graph = json_decode((string)($flowRow[AgentFlow::schema_fields_GRAPH_JSON] ?? ''), true);
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $rid = (int)($nodes[$i]['role_id'] ?? 0);
            if ($rid > 0) {
                return $rid;
            }
        }
        return 0;
    }

    private function roleEnabled(int $roleId): bool
    {
        if ($roleId <= 0) {
            return false;
        }
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                ->find()->fetch();
            return $role->getId() && $role->isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 失败翻牌（2026-12-05 流程韧性）：run 终败时调用——该流程的 scope=flow
     * 巡检行提前到期（60s 聚合窗）且 unchanged 强制置阈值，下一轮 cron 必进
     * 证据扫描（failed_run 本身就是证据，深检必触发）。不立即触发巡检回合：
     * 失败风暴（渠道级故障多流程连坐）时立即触发会叠加烧费且互相争抢。
     */
    public function expediteFlowPatrol(int $flowId): void
    {
        if ($flowId <= 0) {
            return;
        }
        try {
            $proto = ObjectManager::getInstance(AgentPatrol::class);
            $patrol = $this->findPatrol($proto, AgentPatrol::SCOPE_FLOW, (string)$flowId);
            if (!$patrol || !$patrol->getId()
                || $patrol->getData(AgentPatrol::schema_fields_ENABLED) !== 'enabled') {
                return;
            }
            $patrol->setData(AgentPatrol::schema_fields_NEXT_CHECK_AT, time() + self::EXPEDITE_DELAY_SECONDS);
            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, self::UNCHANGED_THRESHOLD);
            // 失败本身已改变状态 hash：不先对齐 last_state_hash，下一轮 check 会把它判成
            // 「有变化」而把 unchanged 归零，翻牌当场作废（2026-12-09 run#174 实证：
            // 19:04 终败后巡检从未深检）。对齐后下一轮必进证据扫描。
            $patrol->setData(AgentPatrol::schema_fields_LAST_STATE_HASH, $this->flowStateHash((string)$flowId));
            $patrol->save();
        } catch (\Throwable) {
        }
    }

    /**
     * 管理层巡检同步（硬编码机制，所有管理层通用）：
     * enabled 且有 ≥1 个 enabled 直属下属的角色 → 保证存在 scope=role 巡检行；
     * 已无下属或角色停用 → 巡检置 disabled。已有巡检行不动 interval/enabled
     * （不复用 upsertPatrol：它每次同步会覆盖间隔并强制 enabled）。
     */
    public function syncRolePatrols(): int
    {
        $synced = 0;
        try {
            $roleProto = ObjectManager::getInstance(AgentRole::class);
            // 有下属的角色集合：enabled 且 parent_role_id>0 的下属按父 id 聚合
            $childRows = (clone $roleProto)->reset()->clearQuery()
                ->where(AgentRole::schema_fields_PARENT_ROLE_ID, 0, '>')
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->limit(2000)
                ->select()->fetchArray();
            $managers = [];
            foreach ((array)$childRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0);
                $childId = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? $row['role_id'] ?? 0);
                // 自指行不算下属（BUG-98）：否则自指顶层角色会凭空获得 role 巡检
                // （下属只有自己），巡检汇报路由又向上级=自己派单——自派单闭环。
                if ($pid > 0 && $pid !== $childId) {
                    $managers[$pid] = true;
                }
            }

            $patrolProto = ObjectManager::getInstance(AgentPatrol::class);
            $patrolRows = (clone $patrolProto)->reset()->clearQuery()
                ->where(AgentPatrol::schema_fields_SCOPE, 'role')
                ->limit(2000)
                ->select()->fetchArray();
            $existing = [];
            foreach ((array)$patrolRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = (int)($row[AgentPatrol::schema_fields_REF_ID] ?? 0);
                if ($rid > 0) {
                    $existing[$rid] = $row;
                }
            }

            // 有下属的候选管理者 → 过滤角色本身 enabled，得「有效管理者」集合
            $activeManagers = [];
            foreach (array_keys($managers) as $managerId) {
                $role = clone $roleProto;
                $role->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_ROLE_ID, $managerId)
                    ->find()->fetch();
                if ($role->getId() && $role->isEnabled()) {
                    $activeManagers[$managerId] = true;
                }
            }

            foreach (array_keys($activeManagers) as $managerId) {
                if (isset($existing[$managerId])) {
                    continue; // 已存在：不动 interval/enabled/状态
                }
                $this->createRolePatrol($patrolProto, $managerId);
                $synced++;
            }

            // 孤儿巡检：角色已无下属或已停用 → disabled（保留行便于恢复）
            foreach ($existing as $rid => $row) {
                if (isset($activeManagers[$rid])) {
                    continue;
                }
                $patrolId = (int)($row[AgentPatrol::schema_fields_PATROL_ID] ?? 0);
                if ($patrolId <= 0) {
                    continue;
                }
                try {
                    $patrol = clone $patrolProto;
                    $patrol->reset()->clearQuery()
                        ->where(AgentPatrol::schema_fields_PATROL_ID, $patrolId)
                        ->find()->fetch();
                    if ($patrol->getId()
                        && $patrol->getData(AgentPatrol::schema_fields_ENABLED) === 'enabled') {
                        $patrol->setData(AgentPatrol::schema_fields_ENABLED, 'disabled');
                        $patrol->save();
                    }
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
        return $synced;
    }

    private function createRolePatrol(object $patrolProto, int $roleId): void
    {
        try {
            $patrol = clone $patrolProto;
            $patrol->reset()->clearQuery();
            $patrol->setData(AgentPatrol::schema_fields_SCOPE, 'role');
            $patrol->setData(AgentPatrol::schema_fields_REF_ID, (string)$roleId);
            $patrol->setData(AgentPatrol::schema_fields_ROLE_ID, $roleId);
            $patrol->setData(AgentPatrol::schema_fields_INTERVAL_SECONDS, self::ROLE_PATROL_INTERVAL);
            $patrol->setData(AgentPatrol::schema_fields_ENABLED, 'enabled');
            $patrol->setData(AgentPatrol::schema_fields_EXPECT_BY, 0);
            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, 0);
            $patrol->setData(AgentPatrol::schema_fields_NEXT_CHECK_AT, time());
            $patrol->save();
        } catch (\Throwable) {
        }
    }

    private function upsertPatrol(object $proto, string $scope, string $refId, int $roleId, int $intervalSeconds, ?int $expectBy = null): void
    {
        try {
            $existing = $this->findPatrol($proto, $scope, $refId);
            if ($existing && $existing->getId()) {
                // 间隔/角色变化时更新，保留巡检状态
                $existing->setData(AgentPatrol::schema_fields_ROLE_ID, $roleId);
                $existing->setData(AgentPatrol::schema_fields_INTERVAL_SECONDS, $intervalSeconds);
                $existing->setData(AgentPatrol::schema_fields_EXPECT_BY, $expectBy);
                $existing->setData(AgentPatrol::schema_fields_ENABLED, 'enabled');
                $existing->save();
                return;
            }
            $patrol = clone $proto;
            $patrol->setData(AgentPatrol::schema_fields_SCOPE, $scope);
            $patrol->setData(AgentPatrol::schema_fields_REF_ID, $refId);
            $patrol->setData(AgentPatrol::schema_fields_ROLE_ID, $roleId);
            $patrol->setData(AgentPatrol::schema_fields_INTERVAL_SECONDS, $intervalSeconds);
            $patrol->setData(AgentPatrol::schema_fields_ENABLED, 'enabled');
            $patrol->setData(AgentPatrol::schema_fields_EXPECT_BY, $expectBy);
            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, 0);
            $patrol->setData(AgentPatrol::schema_fields_NEXT_CHECK_AT, time());
            $patrol->save();
        } catch (\Throwable) {
        }
    }

    private function findPatrol(object $proto, string $scope, string $refId): ?AgentPatrol
    {
        try {
            $query = clone $proto;
            $found = $query->reset()->clearQuery()
                ->where(AgentPatrol::schema_fields_SCOPE, $scope)
                ->where(AgentPatrol::schema_fields_REF_ID, $refId)
                ->limit(1)
                ->find()->fetch();
            return $found instanceof AgentPatrol && $found->getId() ? $found : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Cron 入口：先同步节点/管理层/流程牵头人巡检，再执行到期巡检 */
    public function runDue(): array
    {
        $this->syncNodePatrols();
        $this->syncRolePatrols();
        $this->syncFlowPatrols();
        $now = time();
        $stats = ['checked' => 0, 'changed' => 0, 'deep' => 0, 'errors' => 0];

        try {
            $proto = ObjectManager::getInstance(AgentPatrol::class);
            $rows = clone $proto;
            $rows = $rows->reset()
                ->where(AgentPatrol::schema_fields_ENABLED, 'enabled')
                ->where(AgentPatrol::schema_fields_NEXT_CHECK_AT, $now, '<=')
                ->limit(self::MAX_PATROLS_PER_RUN)
                ->select()->fetchArray();
            if (!is_array($rows)) {
                $rows = [];
            }

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $patrolId = (int)($row[AgentPatrol::schema_fields_PATROL_ID] ?? 0);
                if ($patrolId <= 0) {
                    continue;
                }
                $stats['checked']++;
                try {
                    $this->checkOne($patrolId, $now, $stats);
                } catch (\Throwable) {
                    $stats['errors']++;
                }
            }
        } catch (\Throwable) {
            $stats['errors']++;
        }
        return $stats;
    }

    private function checkOne(int $patrolId, int $now, array &$stats): void
    {
        $proto = ObjectManager::getInstance(AgentPatrol::class);
        $patrol = clone $proto;
        $patrol->load($patrolId);
        if (!$patrol->getId() || $patrol->getData(AgentPatrol::schema_fields_ENABLED) !== 'enabled') {
            return;
        }

        $scope = (string)$patrol->getData(AgentPatrol::schema_fields_SCOPE);
        $refId = (string)$patrol->getData(AgentPatrol::schema_fields_REF_ID);
        $interval = max(60, (int)$patrol->getData(AgentPatrol::schema_fields_INTERVAL_SECONDS));
        $expectBy = (int)($patrol->getData(AgentPatrol::schema_fields_EXPECT_BY) ?? 0);
        $unchanged = (int)($patrol->getData(AgentPatrol::schema_fields_UNCHANGED_COUNT) ?? 0);

        $hash = match ($scope) {
            'node' => $this->nodeStateHash($refId),
            'role' => $this->roleStateHash($refId),
            'flow' => $this->flowStateHash($refId),
            default => $this->projectStateHash($refId),
        };
        $lastHash = (string)($patrol->getData(AgentPatrol::schema_fields_LAST_STATE_HASH) ?? '');

        if ($lastHash !== '' && $hash !== '' && $hash === $lastHash) {
            $unchanged++;
        } else {
            $unchanged = 0;
            $stats['changed']++;
        }

        $patrol->setData(AgentPatrol::schema_fields_LAST_STATE_HASH, $hash);
        $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, $unchanged);
        $patrol->setData(AgentPatrol::schema_fields_LAST_CHECK_AT, $now);
        $patrol->setData(AgentPatrol::schema_fields_NEXT_CHECK_AT, $now + $interval);

        // 连续无变化达到阈值且（无截止或已过截止）→ 深度巡检
        $dueForDeep = $unchanged >= self::UNCHANGED_THRESHOLD && ($expectBy <= 0 || $now > $expectBy);
        if ($dueForDeep) {
            // BUG-154（2026-11-30）：证据门控——「状态无变化」本身不是停滞，
            // 健康组织周末/假期全部静默时 hash 同样不变，旧逻辑每 interval×3
            // 必烧一次完整 LLM 回合（7 天 249 次深转/0 次真实 RELAUNCH/98 次
            // 「正常静默零派单」/81 次空 output，纯设计性空转）。深转必须有
            // 停滞证据（老化未结任务/卡死运行/近期失败淤积）才有动作空间；
            // 无证据时 unchanged 停在阈值——证据扫描每轮照跑（廉价 SQL），
            // 证据一旦出现当轮即触发，hash 变化时 unchanged 走正常路径归零。
            $evidence = $this->collectStallEvidence($scope, $refId, $now, $interval);
            if ($evidence === []) {
                $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, self::UNCHANGED_THRESHOLD);
                $patrol->save();
                $stats['deep_gated'] = ($stats['deep_gated'] ?? 0) + 1;
                return;
            }
            // 失败运行先确定性续跑（2026-12-09 用户要求：巡检到失败要让失败节点再次工作）：
            // 不等 LLM 决策；限额统一由 FlowResumeService 执行（1 次/run、2 次/流程/24h）。
            // 续跑启动即本拍收口（下一拍 hash 变化自然归零）；被限额/并发拒绝才进 LLM 深检做诊断与上报。
            if ($scope === 'flow') {
                $failedRunId = 0;
                foreach ($evidence as $ev) {
                    if (($ev['kind'] ?? '') === 'failed_run') {
                        $failedRunId = (int)($ev['run_id'] ?? 0);
                        break;
                    }
                }
                if ($failedRunId > 0) {
                    // 无可用模型时不续跑也不深检（两者都要模型调用）：保留阈值等下一拍，
                    // 模型恢复后自动接上（2026-12-10 用户口径：除非确实没有可用模型）。
                    if (!$this->hasUsableModel()) {
                        $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, self::UNCHANGED_THRESHOLD);
                        $patrol->save();
                        $stats['deep_gated_no_model'] = ($stats['deep_gated_no_model'] ?? 0) + 1;
                        return;
                    }
                    try {
                        $rr = ObjectManager::getInstance(FlowResumeService::class)->resume($failedRunId, 'patrol');
                        if (!empty($rr['success'])) {
                            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, 0);
                            $patrol->save();
                            $stats['auto_resumed'] = ($stats['auto_resumed'] ?? 0) + 1;
                            return;
                        }
                    } catch (\Throwable) {
                        // 续跑基础设施异常 → 落到 LLM 深检诊断，不吞失败现场
                    }
                }
            }
            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, 0);
            $patrol->save();
            $this->deepPatrol($patrol, $scope, $refId, $now, $evidence);
            $stats['deep']++;
            return;
        }

        $patrol->save();
    }

    /**
     * 是否存在可用模型：目录里 active text2text 模型至少一个未被熔断，
     * 且最近 20 次调用不是全失败（熔断只覆盖可重试失败，TLS 断流等不一定入表）。
     * 查询异常按「可用」处理（宁可用不可用的模型，也不用错误判定锁死全链）。
     */
    private function hasUsableModel(): bool
    {
        try {
            $breaker = ObjectManager::getInstance(ModelBreakerService::class);
            $rows = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                ->reset()->clearQuery()
                ->where('is_active', 1)
                ->where('primary_modality', 'text2text')
                ->limit(50)
                ->select()->fetchArray();
            $anyUnbroken = false;
            foreach ((array)$rows as $r) {
                $code = trim((string)($r['model_code'] ?? ''));
                if ($code !== '' && !$breaker->isBroken($code)) {
                    $anyUnbroken = true;
                    break;
                }
            }
            if (!$anyUnbroken) {
                return false;
            }
            $usage = (clone ObjectManager::getInstance(AgentUsageRecord::class))
                ->reset()->clearQuery()
                ->order(AgentUsageRecord::schema_primary_key, 'DESC')
                ->limit(20)
                ->select()->fetchArray();
            if (is_array($usage) && $usage !== []) {
                foreach ($usage as $u) {
                    if ((string)($u['status'] ?? '') === 'success') {
                        return true;
                    }
                }
                return false;
            }
            return true;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * 停滞证据扫描（BUG-154）：深转触发的前置证据门。
     *
     * 「有工作但不前进」才算停滞，纯静默（无工作）不算——
     * 无证据的深转没有动作空间（实证 0/249 真实 RELAUNCH），
     * LLM 只能产出「正常静默」式废话或空 output 白烧。
     *
     * 证据类型：
     * - open_task_aging：未结任务（queued/running/awaiting_approval）年龄超阈值
     * - task_failures_24h：24h 内失败任务淤积（≥2）
     * - flow_run_stuck：流程运行卡 running/queued 超阈值
     * - node_run_failed：最近运行中该节点失败收尾
     *
     * @return array<int, array<string, mixed>> 证据列表（空=无停滞，不得深转）
     */
    private function collectStallEvidence(string $scope, string $refId, int $now, int $interval): array
    {
        $evidence = [];
        // 老化阈值：2h 兜底且不小于 2 倍巡检间隔——长间隔巡检（86400 节点）
        // 不应把「半个间隔内的正常在途」误判为老化
        $agingFloor = max(7200, $interval * 2);
        try {
            if ($scope === 'role') {
                $rid = (int)$refId;
                $reports = [];
                try {
                    $reports = $this->hierarchy()->directReports($rid) ?: [];
                } catch (\Throwable) {
                }
                foreach ($reports as $rep) {
                    $childId = (int)($rep['role_id'] ?? 0);
                    if ($childId <= 0) {
                        continue;
                    }
                    $evidence = array_merge($evidence, $this->taskEvidenceForRole($childId, $now, $agingFloor));
                }
            } elseif ($scope === 'project') {
                $pid = (int)$refId;
                if ($pid > 0) {
                    $evidence = array_merge($evidence, $this->taskEvidenceForProject($pid, $now, $agingFloor));
                    $evidence = array_merge($evidence, $this->flowRunEvidenceForProject($pid, $now, $agingFloor));
                }
            } elseif ($scope === 'flow') {
                // flow：ref_id = flow_id——牵头人视角的流程级证据
                $evidence = array_merge($evidence, $this->flowEvidence((int)$refId, $now, $agingFloor));
            } else {
                // node：ref_id = flow_id:node_key——该流程最近运行卡死/节点失败
                $evidence = array_merge($evidence, $this->nodeEvidence($refId, $now, $agingFloor));
            }
        } catch (\Throwable) {
            // 扫描失败按无证据处理（宁缺勿滥——误报深转是烧费，漏报仅延迟一档间隔）
            return [];
        }
        return $evidence;
    }

    /** 角色任务侧停滞证据：老化未结 + 24h 失败淤积 */
    private function taskEvidenceForRole(int $roleId, int $now, int $agingFloor): array
    {
        $evidence = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))->reset()->clearQuery()
                ->where(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $roleId)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            $failCount = 0;
            foreach ((array)$rows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $st = (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                $created = (int)($t[AgentTask::schema_fields_CREATED_TIME] ?? 0);
                $finished = (int)($t[AgentTask::schema_fields_FINISHED_TIME] ?? 0);
                if (in_array($st, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_RUNNING, AgentTask::STATUS_AWAITING_APPROVAL], true)
                    && $created > 0 && ($now - $created) > $agingFloor) {
                    $evidence[] = [
                        'kind' => 'open_task_aging',
                        'role_id' => $roleId,
                        'task_id' => (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0),
                        'status' => $st,
                        'age_seconds' => $now - $created,
                    ];
                }
                if ($st === AgentTask::STATUS_FAILED && $finished > 0 && ($now - $finished) < 86400) {
                    $failCount++;
                }
            }
            if ($failCount >= 2) {
                $evidence[] = [
                    'kind' => 'task_failures_24h',
                    'role_id' => $roleId,
                    'count' => $failCount,
                ];
            }
        } catch (\Throwable) {
        }
        return $evidence;
    }

    /** 项目任务侧停滞证据（跨角色聚合） */
    private function taskEvidenceForProject(int $projectId, int $now, int $agingFloor): array
    {
        $evidence = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))->reset()->clearQuery()
                ->where(AgentTask::schema_fields_PROJECT_ID, $projectId)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(100)
                ->select()->fetchArray();
            $failCount = 0;
            foreach ((array)$rows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $st = (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                $created = (int)($t[AgentTask::schema_fields_CREATED_TIME] ?? 0);
                $finished = (int)($t[AgentTask::schema_fields_FINISHED_TIME] ?? 0);
                if (in_array($st, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_RUNNING, AgentTask::STATUS_AWAITING_APPROVAL], true)
                    && $created > 0 && ($now - $created) > $agingFloor) {
                    $evidence[] = [
                        'kind' => 'open_task_aging',
                        'role_id' => (int)($t[AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0),
                        'task_id' => (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0),
                        'status' => $st,
                        'age_seconds' => $now - $created,
                    ];
                }
                if ($st === AgentTask::STATUS_FAILED && $finished > 0 && ($now - $finished) < 86400) {
                    $failCount++;
                }
            }
            if ($failCount >= 2) {
                $evidence[] = [
                    'kind' => 'task_failures_24h',
                    'count' => $failCount,
                ];
            }
        } catch (\Throwable) {
        }
        return $evidence;
    }

    /** 项目流程运行侧停滞证据：运行卡死超龄 */
    private function flowRunEvidenceForProject(int $projectId, int $now, int $agingFloor): array
    {
        $evidence = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentFlowRun::schema_fields_STATUS, 'in', [AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING])
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(20)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $started = (int)($r[AgentFlowRun::schema_fields_STARTED_TIME] ?? 0);
                $created = (int)($r[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0);
                $ageBase = $started > 0 ? $started : $created;
                if ($ageBase > 0 && ($now - $ageBase) > $agingFloor) {
                    $evidence[] = [
                        'kind' => 'flow_run_stuck',
                        'run_id' => (int)($r[AgentFlowRun::schema_fields_RUN_ID] ?? 0),
                        'status' => (string)($r[AgentFlowRun::schema_fields_STATUS] ?? ''),
                        'age_seconds' => $now - $ageBase,
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return $evidence;
    }

    /** 节点巡检停滞证据：最近运行卡死 / 该节点失败收尾 */
    private function nodeEvidence(string $refId, int $now, int $agingFloor): array
    {
        $evidence = [];
        $pos = strpos($refId, ':');
        if ($pos === false) {
            return [];
        }
        $flowId = (int)substr($refId, 0, $pos);
        $nodeKey = substr($refId, $pos + 1);
        if ($flowId <= 0 || $nodeKey === '') {
            return [];
        }
        try {
            $runs = (clone ObjectManager::getInstance(AgentFlowRun::class))->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            foreach ((array)$runs as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $runId = (int)($r[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                $runStatus = (string)($r[AgentFlowRun::schema_fields_STATUS] ?? '');
                $started = (int)($r[AgentFlowRun::schema_fields_STARTED_TIME] ?? 0);
                $created = (int)($r[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0);
                $ageBase = $started > 0 ? $started : $created;
                if (in_array($runStatus, [AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING], true)
                    && $ageBase > 0 && ($now - $ageBase) > $agingFloor) {
                    $evidence[] = [
                        'kind' => 'flow_run_stuck',
                        'run_id' => $runId,
                        'status' => $runStatus,
                        'age_seconds' => $now - $ageBase,
                    ];
                }
                if ($runId > 0) {
                    $nrs = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))->reset()->clearQuery()
                        ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                        ->where(AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                        ->limit(1)
                        ->select()->fetchArray();
                    foreach ((array)$nrs as $nr) {
                        if (!is_array($nr)) {
                            continue;
                        }
                        if ((string)($nr[AgentFlowNodeRun::schema_fields_STATUS] ?? '') === AgentFlowNodeRun::STATUS_FAILED) {
                            $evidence[] = [
                                'kind' => 'node_run_failed',
                                'run_id' => $runId,
                                'node_key' => $nodeKey,
                            ];
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $evidence;
    }

    /**
     * 流程状态 hash（scope=flow，ref_id=flow_id）：最近 5 个 run 的
     * run_id:status:finished_time 指纹——新 run 起跑/终态翻转/新失败全变 hash。
     * 无任何 run 时以 flow updated_time 作弱状态（与 nodeStateHash 同口径）。
     */
    private function flowStateHash(string $refId): string
    {
        $flowId = (int)$refId;
        if ($flowId <= 0) {
            return '';
        }
        try {
            $runs = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(5)
                ->select()->fetchArray();
            $parts = [];
            foreach ((array)$runs as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $parts[] = (int)($r[AgentFlowRun::schema_fields_RUN_ID] ?? 0)
                    . ':' . (string)($r[AgentFlowRun::schema_fields_STATUS] ?? '')
                    . ':' . (int)($r[AgentFlowRun::schema_fields_FINISHED_TIME] ?? 0);
            }
            if ($parts === []) {
                $flow = clone ObjectManager::getInstance(AgentFlow::class);
                $flow->load($flowId);
                return $flow->getId() ? 'flow:' . $flowId . ':' . (int)$flow->getData(AgentFlow::schema_fields_UPDATED_TIME) : '';
            }
            return md5(implode('|', $parts));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 流程级停滞证据（牵头人视角）：
     * - failed_run：终败且未被成功续跑修复的 run（最新 run 即 failed，
     *   或 failed 后无后续 run）——附失败节点与错误摘要供深检直接处置；
     * - node_loss_streak：同一 node_key 跨最近 run 连败 ≥2——病灶信号
     *   （配置病/产物依赖断裂），单点重试已无意义，需牵头人判断续跑或上报；
     * - flow_run_stuck：卡 running/queued 超龄（与 node 级同口径）。
     */
    private function flowEvidence(int $flowId, int $now, int $agingFloor): array
    {
        $evidence = [];
        if ($flowId <= 0) {
            return [];
        }
        try {
            $runs = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(5)
                ->select()->fetchArray();
            if (!is_array($runs) || $runs === []) {
                return [];
            }
            $latest = is_array($runs[0] ?? null) ? $runs[0] : [];
            $latestRunId = (int)($latest[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
            $latestStatus = (string)($latest[AgentFlowRun::schema_fields_STATUS] ?? '');

            // 卡死证据：最新 run 在途但超龄
            $started = (int)($latest[AgentFlowRun::schema_fields_STARTED_TIME] ?? 0);
            $created = (int)($latest[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0);
            $ageBase = $started > 0 ? $started : $created;
            if (in_array($latestStatus, [AgentFlowRun::STATUS_QUEUED, AgentFlowRun::STATUS_RUNNING], true)
                && $ageBase > 0 && ($now - $ageBase) > $agingFloor) {
                $evidence[] = [
                    'kind' => 'flow_run_stuck',
                    'run_id' => $latestRunId,
                    'status' => $latestStatus,
                    'age_seconds' => $now - $ageBase,
                ];
            }

            // 终败证据：最新 run failed（其后无新 run 覆盖——新 run 起跑 hash 必变，
            // 无变化的 failed 残局正是「死了没人管」标本）
            $failedNodeKey = '';
            if ($latestStatus === AgentFlowRun::STATUS_FAILED && $latestRunId > 0) {
                $errorDigest = '';
                try {
                    $nrs = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                        ->reset()->clearQuery()
                        ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $latestRunId)
                        ->where(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED)
                        ->order(AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                        ->limit(1)
                        ->select()->fetchArray();
                    foreach ((array)$nrs as $nr) {
                        if (!is_array($nr)) {
                            continue;
                        }
                        $failedNodeKey = (string)($nr[AgentFlowNodeRun::schema_fields_NODE_KEY] ?? '');
                        $errorDigest = mb_substr((string)($nr[AgentFlowNodeRun::schema_fields_ERROR] ?? ''), 0, 200);
                    }
                } catch (\Throwable) {
                }
                $evidence[] = [
                    'kind' => 'failed_run',
                    'run_id' => $latestRunId,
                    'node_key' => $failedNodeKey,
                    'error' => $errorDigest,
                ];
            }

            // 连败证据：同一 node_key 在最近多次 run 中连续 failed（跨 run 病灶）
            $streakMap = [];
            foreach (array_slice($runs, 0, 3) as $idx => $r) {
                if (!is_array($r)) {
                    continue;
                }
                $rid = (int)($r[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                if ($rid <= 0) {
                    continue;
                }
                try {
                    $nrs = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                        ->reset()->clearQuery()
                        ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $rid)
                        ->where(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED)
                        ->limit(10)
                        ->select()->fetchArray();
                    foreach ((array)$nrs as $nr) {
                        if (!is_array($nr)) {
                            continue;
                        }
                        $nk = (string)($nr[AgentFlowNodeRun::schema_fields_NODE_KEY] ?? '');
                        if ($nk === '') {
                            continue;
                        }
                        $streakMap[$nk] = ($streakMap[$nk] ?? 0) + 1;
                    }
                } catch (\Throwable) {
                }
            }
            foreach ($streakMap as $nk => $count) {
                if ($count >= 2) {
                    $evidence[] = [
                        'kind' => 'node_loss_streak',
                        'node_key' => $nk,
                        'streak' => $count,
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return $evidence;
    }

    /** 节点状态 hash：最近一次该节点 node_run 的 状态+完成时间+输出指纹 */
    private function nodeStateHash(string $refId): string
    {
        // ref_id = "flow_id:node_key"
        $pos = strpos($refId, ':');
        if ($pos === false) {
            return '';
        }
        $flowId = (int)substr($refId, 0, $pos);
        $nodeKey = substr($refId, $pos + 1);
        if ($flowId <= 0 || $nodeKey === '') {
            return '';
        }
        try {
            // 该流程最近一次 run 的该节点 node_run
            $runProto = ObjectManager::getInstance(AgentFlowRun::class);
            $runs = clone $runProto;
            $runs = $runs->reset()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            if (!is_array($runs)) {
                $runs = [];
            }
            $runId = 0;
            foreach ($runs as $r) {
                if (is_array($r)) {
                    $runId = (int)($r[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                    break;
                }
            }
            if ($runId <= 0) {
                // 流程从未运行：以 flow updated_time 作为弱状态
                $flowProto = ObjectManager::getInstance(AgentFlow::class);
                $flow = clone $flowProto;
                $flow->load($flowId);
                return $flow->getId() ? 'flow:' . $flowId . ':' . (int)$flow->getData(AgentFlow::schema_fields_UPDATED_TIME) : '';
            }
            $nrProto = ObjectManager::getInstance(AgentFlowNodeRun::class);
            $nrs = clone $nrProto;
            $nrs = $nrs->reset()
                ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->where(AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                ->limit(1)
                ->select()->fetchArray();
            if (!is_array($nrs)) {
                $nrs = [];
            }
            foreach ($nrs as $nr) {
                if (!is_array($nr)) {
                    continue;
                }
                return 'nr:' . (int)($nr[AgentFlowNodeRun::schema_fields_STATUS] ?? 0)
                    . ':' . (int)($nr[AgentFlowNodeRun::schema_fields_FINISHED_TIME] ?? 0)
                    . ':' . md5((string)($nr[AgentFlowNodeRun::schema_fields_OUTPUT] ?? ''));
            }
            return 'run:' . $runId . ':pending';
        } catch (\Throwable) {
            return '';
        }
    }

    /** 项目状态 hash：未完成任务状态集合 + 最近轨迹指纹 */
    /**
     * 管理层巡检 hash（scope=role，ref_id=管理者 role_id）：
     * 聚合每个直属下属的「最近任务终结时间 + 未结任务数 + 最近轨迹」指纹。
     * 下属有任何动静（完成任务/产生轨迹/新派单）hash 即变 → 不触发深检；
     * 全部静默 → unchanged 累计，3 次后深检（管理者检查下属并向下询问/向上汇报）。
     */
    private function roleStateHash(string $roleId): string
    {
        $rid = (int)$roleId;
        if ($rid <= 0) {
            return '';
        }
        try {
            $reports = $this->hierarchy()->directReports($rid);
        } catch (\Throwable) {
            return '';
        }
        if (!is_array($reports) || $reports === []) {
            return '';
        }
        $parts = [];
        foreach ($reports as $rep) {
            $childId = (int)($rep['role_id'] ?? 0);
            if ($childId <= 0) {
                continue;
            }
            $parts[] = $childId . ':' . $this->reportActivityFingerprint($childId);
        }
        if ($parts === []) {
            return '';
        }
        sort($parts);
        return md5(implode('|', $parts));
    }

    /** 单个下属角色的活动指纹：f=最近任务终结时间 o=未结任务数 t=最近轨迹ID */
    private function reportActivityFingerprint(int $roleId): string
    {
        $lastDone = 0;
        $openCount = 0;
        $lastTraj = 0;
        try {
            $taskProto = ObjectManager::getInstance(AgentTask::class);
            $rows = (clone $taskProto)->reset()->clearQuery()
                ->where(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $roleId)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$rows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $st = (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                if (in_array($st, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_RUNNING, AgentTask::STATUS_AWAITING_APPROVAL], true)) {
                    $openCount++;
                }
                $ft = (int)($t[AgentTask::schema_fields_FINISHED_TIME] ?? 0);
                if ($ft > $lastDone) {
                    $lastDone = $ft;
                }
            }
        } catch (\Throwable) {
        }
        try {
            $trRows = (clone ObjectManager::getInstance(AgentTrajectory::class))->reset()->clearQuery()
                ->where(AgentTrajectory::schema_fields_ACTOR_ROLE_ID, $roleId)
                ->order(AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            foreach ((array)$trRows as $tr) {
                if (is_array($tr)) {
                    $lastTraj = (int)($tr[AgentTrajectory::schema_fields_TRAJECTORY_ID] ?? 0);
                    break;
                }
            }
        } catch (\Throwable) {
        }
        return 'f' . $lastDone . ':o' . $openCount . ':t' . $lastTraj;
    }

    /**
     * 管理层深检简报：直属下属名册 + 每人最近活动/未结任务/最近轨迹，
     * 供 deepPatrol(role) 提示词注入（让管理者知道该查谁）。
     */
    private function rolePatrolBrief(int $roleId): string
    {
        try {
            $reports = $this->hierarchy()->directReports($roleId);
        } catch (\Throwable) {
            return '';
        }
        if (!is_array($reports) || $reports === []) {
            return '';
        }
        $now = time();
        $lines = [];
        foreach (array_slice($reports, 0, 12) as $rep) {
            $childId = (int)($rep['role_id'] ?? 0);
            if ($childId <= 0) {
                continue;
            }
            $code = (string)($rep['code'] ?? '');
            $name = (string)($rep['name'] ?? $code);
            $openTasks = [];
            $lastDone = 0;
            try {
                $rows = (clone ObjectManager::getInstance(AgentTask::class))->reset()->clearQuery()
                    ->where(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $childId)
                    ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                    ->limit(30)
                    ->select()->fetchArray();
                foreach ((array)$rows as $t) {
                    if (!is_array($t)) {
                        continue;
                    }
                    $st = (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                    if (in_array($st, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_RUNNING, AgentTask::STATUS_AWAITING_APPROVAL], true)) {
                        $openTasks[] = '#' . (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0)
                            . ' ' . $st . ' "' . mb_substr((string)($t[AgentTask::schema_fields_PROMPT] ?? ''), 0, 60) . '"';
                    }
                    $ft = (int)($t[AgentTask::schema_fields_FINISHED_TIME] ?? 0);
                    if ($ft > $lastDone) {
                        $lastDone = $ft;
                    }
                }
            } catch (\Throwable) {
            }
            $lastTrajSummary = '';
            try {
                $trs = (clone ObjectManager::getInstance(AgentTrajectory::class))->reset()->clearQuery()
                    ->where(AgentTrajectory::schema_fields_ACTOR_ROLE_ID, $childId)
                    ->order(AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')
                    ->limit(1)
                    ->select()->fetchArray();
                foreach ((array)$trs as $tr) {
                    if (is_array($tr)) {
                        $lastTrajSummary = mb_substr((string)($tr[AgentTrajectory::schema_fields_SUMMARY] ?? ''), 0, 80);
                        break;
                    }
                }
            } catch (\Throwable) {
            }
            $ago = $lastDone > 0 ? $this->humanizeAgo($now - $lastDone) : '从未有任务终结';
            $openText = $openTasks === [] ? '无未结任务' : '未结任务 ' . count($openTasks) . '：' . implode('；', array_slice($openTasks, 0, 3));
            $lines[] = '- ' . $code . '（' . $name . '）：最近活动 ' . $ago . '；' . $openText
                . ($lastTrajSummary !== '' ? '；最近轨迹：' . $lastTrajSummary : '');
        }
        return implode("\n", $lines);
    }

    private function humanizeAgo(int $seconds): string
    {
        if ($seconds < 0) {
            $seconds = 0;
        }
        if ($seconds < 60) {
            return $seconds . ' 秒前';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' 分钟前';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' 小时前';
        }
        return intdiv($seconds, 86400) . ' 天前';
    }

    private function hierarchy(): RoleHierarchyService
    {
        return ObjectManager::getInstance(RoleHierarchyService::class);
    }

    private function projectStateHash(string $projectId): string
    {
        $pid = (int)$projectId;
        if ($pid <= 0) {
            return '';
        }
        try {
            $taskProto = ObjectManager::getInstance(AgentTask::class);
            $tasks = clone $taskProto;
            $tasks = $tasks->reset()
                ->where(AgentTask::schema_fields_PROJECT_ID, $pid)
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_DONE, '!=')
                ->limit(500)
                ->select()->fetchArray();
            if (!is_array($tasks)) {
                $tasks = [];
            }
            $parts = [];
            foreach ($tasks as $t) {
                if (is_array($t)) {
                    $parts[] = (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0) . ':' . (string)($t[AgentTask::schema_fields_STATUS] ?? '');
                }
            }
            sort($parts);
            $trProto = ObjectManager::getInstance(AgentTrajectory::class);
            $trs = clone $trProto;
            $trs = $trs->reset()
                ->where(AgentTrajectory::schema_fields_PROJECT_ID, $pid)
                ->order(AgentTrajectory::schema_fields_TRAJECTORY_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            if (!is_array($trs)) {
                $trs = [];
            }
            $lastTr = 0;
            foreach ($trs as $tr) {
                if (is_array($tr)) {
                    $lastTr = (int)($tr[AgentTrajectory::schema_fields_TRAJECTORY_ID] ?? 0);
                    break;
                }
            }
            return md5(implode('|', $parts) . '#tr' . $lastTr);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 深度巡检：让巡检角色检查工作现场。节点巡检 → 检查该节点所属流程的
     * 项目智能体状态；项目巡检 → 检查项目任务/轨迹。结果写轨迹。
     *
     * @param array $evidence BUG-154 停滞证据（证据门控后才允许深转）——
     *   注入 prompt 让巡检角色直奔证据核实，不再从零下现场全量翻找
     */
    private function deepPatrol(AgentPatrol $patrol, string $scope, string $refId, int $now, array $evidence = []): void
    {
        $ledger = $this->ledger ?? ObjectManager::getInstance(AgentLedgerService::class);
        $patrolRoleId = (int)$patrol->getData(AgentPatrol::schema_fields_ROLE_ID);
        $projectId = match ($scope) {
            'project' => (int)$refId,
            'role' => $this->roleProjectId($patrolRoleId),
            default => $this->flowProjectId($refId),
        };
        $worklogId = $ledger->beginWork([
            'project_id' => $projectId,
            'ref_type' => AgentLedgerService::REF_PATROL,
            'ref_id' => (int)$patrol->getId(),
            'role_id' => $patrolRoleId,
        ]);

        $reportRule = '若结论中有值得上级/用户知道的事（异常、风险、需决策、重要进展），'
            . '用 <!--REPORT-->结论内容<!--/REPORT--> 包裹输出；'
            . '没有值得汇报的事不要输出该标记（禁止无意义汇报）。';

        // BUG-154：证据注入——深转只在有停滞证据时触发（证据门控），
        // 巡检角色应直奔证据核实处置，不从零下现场全量翻找
        $evidenceDigest = '';
        if ($evidence !== []) {
            $lines = [];
            foreach (array_slice($evidence, 0, 8) as $ev) {
                $kind = (string)($ev['kind'] ?? '');
                $lines[] = match ($kind) {
                    'open_task_aging' => '- 未结任务 #' . (int)($ev['task_id'] ?? 0)
                        . '（角色 ' . (int)($ev['role_id'] ?? 0) . '，状态 ' . (string)($ev['status'] ?? '?')
                        . '）已停滞 ' . round(((int)($ev['age_seconds'] ?? 0)) / 3600, 1) . ' 小时',
                    'task_failures_24h' => '- 24 小时内失败任务 ' . (int)($ev['count'] ?? 0) . ' 例'
                        . (isset($ev['role_id']) ? '（角色 ' . (int)$ev['role_id'] . '）' : ''),
                    'flow_run_stuck' => '- 流程运行 #' . (int)($ev['run_id'] ?? 0)
                        . ' 卡于 ' . (string)($ev['status'] ?? '?') . ' 已 ' . round(((int)($ev['age_seconds'] ?? 0)) / 3600, 1) . ' 小时',
                    'node_run_failed' => '- 节点 ' . (string)($ev['node_key'] ?? '?')
                        . ' 在最近运行 #' . (int)($ev['run_id'] ?? 0) . ' 中失败收尾',
                    'failed_run' => '- 流程运行 #' . (int)($ev['run_id'] ?? 0) . ' 已终败'
                        . (($ev['node_key'] ?? '') !== '' ? '（失败节点 ' . (string)$ev['node_key'] . '）' : '')
                        . (($ev['error'] ?? '') !== '' ? '：' . (string)$ev['error'] : ''),
                    'node_loss_streak' => '- 节点 ' . (string)($ev['node_key'] ?? '?')
                        . ' 跨最近运行连续失败 ' . (int)($ev['streak'] ?? 0) . ' 次（病灶信号，单点重试已无意义）',
                    default => '- ' . json_encode($ev, JSON_UNESCAPED_UNICODE),
                };
            }
            $evidenceDigest = "【停滞证据·已查实】\n" . implode("\n", $lines)
                . "\n请逐条核实上述证据的真因（卡死/失败/等待审批），给出处置动作；"
                . "若证据实为误报（任务已在推进/失败已重试成功），说明后收尾，禁止强行派单。\n";
        }

        $prompt = match ($scope) {
            'flow' => "【流程巡检·牵头人】你是流程 #{$refId} 的牵头人，流程健康是你的责任。"
              . "连续多次巡检状态无变化，且查实存在停滞/失败证据。"
              . $evidenceDigest
              . "请逐条核实证据真因后选择处置动作（可多选，也可判断误报后收尾）：\n"
              . "① 失败运行值得续跑（done 节点成果保留、仅失败及下游重跑，成本有界）"
              . "→ 输出 <!--FLOW_RESUME:run_id-->，同一 run 你只有 1 次自动续跑额度，"
              . "续跑再败必须走上报而非再试；\n"
              . "② 失败是配置/依赖病灶（连败节点尤甚），续跑也必败，需要派角色修复"
              . "→ 输出 <!--RELAUNCH:角色code-->任务描述<!--/RELAUNCH-->；\n"
              . "③ 需要用户/上级决策或连续失败超出你的处置能力 → 用汇报规则上报。\n"
              . "禁止无动作空转：每条证据必须对应一个动作或一段误报说明。"
              . "若沉淀了可复用巡检做法，输出 <!--SOP:巡检-场景-->做法<!--/SOP-->。" . $reportRule,
            'node' => "【定期状态巡检】你负责的流程节点 {$refId} 已连续多次巡检状态无变化，且查实存在停滞证据。"
              . $evidenceDigest
              . "请检查该节点对应项目智能体的工作现场（任务/轨迹/运行记录），判断是否需要重新拉起智能体或上报异常。"
              . "给出结论与建议动作。若需重新拉起某角色智能体，输出 <!--RELAUNCH:角色code-->任务描述<!--/RELAUNCH-->；"
              . "若沉淀了可复用巡检做法，输出 <!--SOP:巡检-场景-->做法<!--/SOP-->。" . $reportRule,
            'role' => $evidenceDigest . $this->rolePatrolPrompt($patrolRoleId, $refId) . ' ' . $reportRule,
            default => "【项目巡检】项目 {$refId} 状态已连续多次无变化，且查实存在停滞证据。"
              . $evidenceDigest
              . "请检查项目下智能体任务与轨迹，"
              . "判断是否有任务卡死、智能体掉线需要重新拉起，或需要向上汇报。给出结论与建议动作。"
              . "若需重新拉起某角色智能体，输出 <!--RELAUNCH:角色code-->任务描述<!--/RELAUNCH-->；"
              . "若沉淀了可复用巡检做法，输出 <!--SOP:巡检-场景-->做法<!--/SOP-->。" . $reportRule,
        };

        try {
            $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
            $result = $runtime->runTurn([
                'prompt' => $prompt,
                'role_id' => (int)$patrol->getData(AgentPatrol::schema_fields_ROLE_ID),
                'project_id' => $projectId,
                // 巡检深检无用户在场——显式无人值守标记触发硬纪律
                // （禁止输出问句等确认，缺口走 org.route/chat.ask 异步通道）；
                // 不动 channel：避免改变既有会话归属/复用口径
                'unattended' => true,
                'skip_mentions' => true,
                // 巡检深检可能触发 org.route 询问/派单等多步工具调用
                'max_iterations' => 15,
            ]);
            $ok = (bool)($result->success ?? false);
            $content = (string)($result->content ?? '');
            $ledger->finishWork($worklogId, null, $ok ? 'done' : 'failed');

            // RELAUNCH 标记 → 项目级派单（require_approval：重拉智能体需人工确认）
            $relaunches = [];
            if ($ok && $projectId > 0 && preg_match_all('/<!--RELAUNCH:([A-Za-z0-9_-]+)-->(.*?)<!--\/RELAUNCH-->/su', $content, $mRl, PREG_SET_ORDER)) {
                $dispatch = ObjectManager::getInstance(TeamDispatchService::class);
                foreach ($mRl as $m) {
                    $roleCode = trim($m[1]);
                    $taskPrompt = trim($m[2]);
                    if ($roleCode === '' || $taskPrompt === '') {
                        continue;
                    }
                    $dr = $dispatch->dispatchForProject($projectId, $roleCode, $taskPrompt, true, 'patrol', (string)$patrol->getId());
                    $relaunches[] = [
                        'role_code' => $roleCode,
                        'task_id' => (int)($dr['task_id'] ?? 0),
                        'status' => (string)($dr['status'] ?? ($dr['success'] ?? false ? 'done' : 'failed')),
                        'error' => $dr['error'] ?? null,
                    ];
                }
            }

            // FLOW_RESUME 标记 → 失败 run 自动续跑（2026-12-05 流程韧性）：
            // 免审批但限额——resume 是「继续已付费的工作」而非新起炉灶（对比 RELAUNCH），
            // 烧费有界（剩余节点）；限额双闸（单 run 1 次/流程 24h 2 次）在
            // FlowResumeService 收口，超限时返回 limited=true 转上报让人来。
            $flowResumes = [];
            if ($ok && $scope === 'flow' && preg_match_all('/<!--FLOW_RESUME:(\d+)-->/su', $content, $mFr, PREG_SET_ORDER)) {
                $resumeSvc = ObjectManager::getInstance(FlowResumeService::class);
                foreach ($mFr as $m) {
                    $resumeRunId = (int)$m[1];
                    if ($resumeRunId <= 0) {
                        continue;
                    }
                    try {
                        $rr = $resumeSvc->resume($resumeRunId, 'patrol');
                        $flowResumes[] = [
                            'run_id' => $resumeRunId,
                            'success' => !empty($rr['success']),
                            'limited' => !empty($rr['limited']),
                            'msg' => (string)($rr['msg'] ?? ''),
                        ];
                        // 限额触顶：把服务端的拒因补进汇报链——牵头人的「续跑」
                        // 动作落空必须升级为人审，不能静默吞掉（死了没人管的复发口）
                        if (!empty($rr['limited'])) {
                            $this->routePatrolReport($patrol, $scope, $refId,
                                '自动续跑 run#' . $resumeRunId . ' 被限额拦截：' . (string)($rr['msg'] ?? '')
                                . '。连败病灶需人工诊断（配置/依赖/输入），请介入。',
                                $projectId);
                        }
                    } catch (\Throwable $e) {
                        $flowResumes[] = ['run_id' => $resumeRunId, 'success' => false, 'msg' => mb_substr($e->getMessage(), 0, 200)];
                    }
                }
            }

            // REPORT 标记 → 向上汇报路由（牵头人→用户会话；管理层→上级 agent；无上级→仅轨迹）
            $reportRoute = null;
            if ($ok && preg_match('/<!--REPORT-->(.*?)<!--\/REPORT-->/su', $content, $mReport)) {
                $reportRoute = $this->routePatrolReport($patrol, $scope, $refId, trim((string)$mReport[1]), $projectId);
            }

            $ledger->track('patrol_deep', [
                'project_id' => $projectId,
                'ref_type' => AgentLedgerService::REF_PATROL,
                'ref_id' => (int)$patrol->getId(),
                'actor_role_id' => $patrolRoleId,
                'summary' => '深度巡检（' . $scope . ' ' . $refId . '）：' . ($ok ? '已检查' : '检查失败'),
                'payload' => [
                    'scope' => $scope,
                    'ref_id' => $refId,
                    'evidence' => $evidence,
                    'output' => mb_substr($content, 0, 2000),
                    'relaunches' => $relaunches,
                    'flow_resumes' => $flowResumes ?? [],
                    'report_route' => $reportRoute,
                ],
            ]);
        } catch (\Throwable $e) {
            $ledger->finishWork($worklogId, null, 'failed', $e->getMessage());
            $ledger->track('patrol_deep_failed', [
                'project_id' => $projectId,
                'ref_type' => AgentLedgerService::REF_PATROL,
                'ref_id' => (int)$patrol->getId(),
                'actor_role_id' => (int)$patrol->getData(AgentPatrol::schema_fields_ROLE_ID),
                'summary' => '深度巡检异常：' . mb_substr($e->getMessage(), 0, 160),
            ]);
        }
    }

    /** 角色归属项目（0=全局角色） */
    private function roleProjectId(int $roleId): int
    {
        if ($roleId <= 0) {
            return 0;
        }
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                ->find()->fetch();
            return $role->getId() ? (int)$role->getData(AgentRole::schema_fields_PROJECT_ID) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 管理层深检提示词：注入下属简报，驱动向下询问（org.route 仅直属下属） */
    private function rolePatrolPrompt(int $roleId, string $refId): string
    {
        $roleName = 'role#' . $refId;
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                ->find()->fetch();
            if ($role->getId()) {
                $roleName = (string)($role->getData(AgentRole::schema_fields_NAME) ?: $roleName);
            }
        } catch (\Throwable) {
        }
        $brief = $this->rolePatrolBrief($roleId);
        $briefText = $brief !== '' ? "\n直属下属近况：\n" . $brief . "\n" : '';
        return "【团队巡检·{$roleName}】你是「{$roleName}」。你的下属活动信号已连续多次巡检无变化，"
            . "可能存在失联、任务卡死或无响应的派单。{$briefText}"
            . "请逐个判断下属近况："
            . "1) 对失联/无响应/异常的下属，用 org.route dispatch 向其派单询问现状"
            . "（只能派你的直属下属，越权会被服务端拒绝）；"
            . "2) 对需要上级决策的事准备好结论；"
            . "3) 给出巡检结论与建议动作。";
    }

    /**
     * 巡检汇报路由（硬编码）：
     * ① 角色是某项目 config.team.lead_role_id 且配有 report_session_id
     *    → system 消息投用户会话（kind=team_report，前端未读角标）；
     * ② 角色有 parent_role_id 且项目上下文 >0 → dispatchForProject 向上级派单；
     * ③ 否则仅写轨迹 patrol_report。
     *
     * @return array{channel:string,detail:string}
     */
    private function routePatrolReport(AgentPatrol $patrol, string $scope, string $refId, string $report, int $projectId): array
    {
        $patrolRoleId = (int)$patrol->getData(AgentPatrol::schema_fields_ROLE_ID);
        if ($report === '' || $patrolRoleId <= 0) {
            return ['channel' => 'none', 'detail' => 'empty'];
        }

        $role = null;
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_ROLE_ID, $patrolRoleId)
                ->find()->fetch();
        } catch (\Throwable) {
        }
        if (!$role || !$role->getId()) {
            return ['channel' => 'none', 'detail' => 'role missing'];
        }
        $roleName = (string)($role->getData(AgentRole::schema_fields_NAME) ?: ('role#' . $patrolRoleId));
        $roleCode = (string)$role->getData(AgentRole::schema_fields_CODE);
        // 项目上下文：role 巡检取角色项目；project 巡检取 refId；node 巡检取所属流程项目
        if ($projectId <= 0) {
            $projectId = $this->roleProjectId($patrolRoleId);
        }

        // ① 团队牵头人（CEO 体制兼容）→ 用户会话（按 roleId 反查 team 配置，
        //    不依赖角色 project 归属，复用的全局角色做牵头人同样命中）
        $teamCtx = $this->teamContextForRole($patrolRoleId);
        if ($teamCtx !== null) {
            if ((int)$teamCtx['project_id'] > 0) {
                $projectId = (int)$teamCtx['project_id'];
            }
            $sessionId = (int)$teamCtx['report_session_id'];
            if ($sessionId > 0) {
                $ok = $this->postTeamReport($sessionId, $projectId, $patrolRoleId, $roleName, $scope, $refId, $report);
                return ['channel' => $ok ? 'user_session' : 'user_session_failed', 'detail' => 'session:' . $sessionId];
            }
        }

        // ①b 流程牵头人 → 用户会话（2026-12-05 流程韧性）：flow 巡检的失败汇报
        // 必须到得了人——patrol 角色是某 active flow 的 lead（含末节点回退解析）
        // 且该流程项目配了 report_session_id 时直接投递，绕开 team 配置的恒 0 漏洞
        if ($scope === 'flow') {
            $flowLeadCtx = $this->flowLeadContextForRole($patrolRoleId, (int)$refId);
            if ($flowLeadCtx !== null) {
                if ((int)$flowLeadCtx['project_id'] > 0) {
                    $projectId = (int)$flowLeadCtx['project_id'];
                }
                $sessionId = (int)$flowLeadCtx['report_session_id'];
                if ($sessionId > 0) {
                    $ok = $this->postTeamReport($sessionId, $projectId, $patrolRoleId, $roleName, $scope, $refId, $report);
                    return ['channel' => $ok ? 'user_session' : 'user_session_failed', 'detail' => 'flow-lead session:' . $sessionId];
                }
            }
        }

        // ② 有上级 agent 且有项目上下文 → 向上级派单
        // 自指行（parent==role）不算上级（BUG-98）：否则巡检汇报给自己派单，
        // 派单完成的活动指纹又压住深检触发——每小时空转烧 token 且永远无人审阅。
        $parentId = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
        if ($parentId === $patrolRoleId) {
            $parentId = 0;
        }
        if ($parentId > 0 && $projectId > 0) {
            $parentCode = '';
            try {
                $parent = clone ObjectManager::getInstance(AgentRole::class);
                $parent->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_ROLE_ID, $parentId)
                    ->find()->fetch();
                if ($parent->getId() && $parent->isEnabled()) {
                    $parentCode = (string)$parent->getData(AgentRole::schema_fields_CODE);
                }
            } catch (\Throwable) {
            }
            if ($parentCode !== '') {
                $body = "【巡检汇报·{$roleName}】（{$scope} {$refId}）\n" . $report;
                $dr = ObjectManager::getInstance(TeamDispatchService::class)
                    ->dispatchForProject($projectId, $parentCode, $body, false, 'patrol', (string)$patrol->getId());
                return [
                    'channel' => !empty($dr['success']) ? 'parent_dispatch' : 'parent_dispatch_failed',
                    'detail' => 'parent:' . $parentCode . ' task:' . (int)($dr['task_id'] ?? 0),
                ];
            }
        }

        // ③ 兜底放宽（2026-12-05 流程韧性）：无上级可派时，只要巡检角色归属项目
        // 配了 report_session_id 就直接投用户会话——牵头人/上级身份是路由精化，
        // 不是「让用户知道」的必要条件；宁多报一条可忽略的汇报，不漏一条流程死讯
        if ($projectId > 0) {
            $fallbackSessionId = $this->projectReportSessionId($projectId);
            if ($fallbackSessionId > 0) {
                $ok = $this->postTeamReport($fallbackSessionId, $projectId, $patrolRoleId, $roleName, $scope, $refId, $report);
                if ($ok) {
                    return ['channel' => 'user_session', 'detail' => 'fallback session:' . $fallbackSessionId];
                }
            }
        }

        // ④ 最终兜底：仅轨迹
        try {
            ObjectManager::getInstance(AgentLedgerService::class)->track('patrol_report', [
                'project_id' => $projectId,
                'ref_type' => AgentLedgerService::REF_PATROL,
                'ref_id' => (int)$patrol->getId(),
                'actor_role_id' => $patrolRoleId,
                'actor_agent_code' => $roleCode,
                'summary' => '巡检汇报（无上级落点，仅轨迹）：' . mb_substr($report, 0, 120),
                'payload' => ['scope' => $scope, 'ref_id' => $refId, 'report' => mb_substr($report, 0, 2000)],
            ]);
        } catch (\Throwable) {
        }
        return ['channel' => 'trajectory', 'detail' => 'no parent/session'];
    }

    /**
     * 按 roleId 反查「该角色是某项目团队牵头人」的 team 配置：
     * 返回 [project_id, report_session_id] 或 null。
     * 扫描项目 config.team.lead_role_id（项目规模小、汇报低频，可接受）。
     * 2026-12-05 修复：兼容 ceo_role_id——TeamSetupSkill 初始化 lead_role_id=0 且
     * 全仓无代码回写，现行 CEO 体制下旧匹配几乎从不命中（用户会话通道事实瘫痪）。
     */
    private function teamContextForRole(int $roleId): ?array
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentProject::class))->reset()->clearQuery()
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->limit(300)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $cfgRaw = $row[AgentProject::schema_fields_CONFIG_JSON] ?? '';
                $cfg = is_string($cfgRaw) ? (json_decode($cfgRaw, true) ?: []) : (is_array($cfgRaw) ? $cfgRaw : []);
                $team = is_array($cfg['team'] ?? null) ? $cfg['team'] : [];
                // CEO 体制优先（lead_role_id 恒 0 的历史债务），lead 兼容匹配
                if ((int)($team['ceo_role_id'] ?? 0) === $roleId || (int)($team['lead_role_id'] ?? 0) === $roleId) {
                    return [
                        'project_id' => $pid,
                        'report_session_id' => (int)($team['report_session_id'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return null;
    }

    /**
     * 流程牵头人命中检测（2026-12-05 流程韧性）：roleId 是否为 flowId 的牵头角色
     * （显式 lead_role_id 或拓扑末节点回退），命中时返回该流程项目的汇报落点。
     *
     * @return array{project_id:int, report_session_id:int}|null
     */
    private function flowLeadContextForRole(int $roleId, int $flowId): ?array
    {
        if ($roleId <= 0 || $flowId <= 0) {
            return null;
        }
        try {
            $flow = clone ObjectManager::getInstance(AgentFlow::class);
            $flow->clearData()->load($flowId);
            if (!$flow->getId()) {
                return null;
            }
            if ($this->resolveLeadRoleId($flow) !== $roleId) {
                return null;
            }
            $projectId = (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
            if ($projectId <= 0) {
                return null;
            }
            $sessionId = $this->projectReportSessionId($projectId);
            return ['project_id' => $projectId, 'report_session_id' => $sessionId];
        } catch (\Throwable) {
            return null;
        }
    }

    /** 项目 config.team.report_session_id 读取（0=未配置） */
    private function projectReportSessionId(int $projectId): int
    {
        if ($projectId <= 0) {
            return 0;
        }
        try {
            $proj = clone ObjectManager::getInstance(AgentProject::class);
            $proj->reset()->clearQuery()
                ->where(AgentProject::schema_fields_PROJECT_ID, $projectId)
                ->find()->fetch();
            if (!$proj->getId()) {
                return 0;
            }
            $cfgRaw = $proj->getData(AgentProject::schema_fields_CONFIG_JSON);
            $cfg = is_string($cfgRaw) ? (json_decode($cfgRaw, true) ?: []) : (is_array($cfgRaw) ? $cfgRaw : []);
            $team = is_array($cfg['team'] ?? null) ? $cfg['team'] : [];
            return (int)($team['report_session_id'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 巡检汇报投用户会话：system 消息 kind=team_report（前端按未读角标展示） */
    private function postTeamReport(int $sessionId, int $projectId, int $roleId, string $roleName, string $scope, string $refId, string $report): bool
    {
        try {
            $sm = ObjectManager::getInstance(ChatSessionManager::class);
            $session = $sm->getSession($sessionId);
            if (!$session) {
                return false;
            }
            $sm->addMessage(
                $session,
                AgentChatMessage::ROLE_SYSTEM,
                "【团队巡检汇报·{$roleName}】（{$scope} {$refId}）\n" . $report,
                [],
                '',
                '',
                [
                    'kind' => 'team_report',
                    'patrol_scope' => $scope,
                    'patrol_ref' => $refId,
                    'role_id' => $roleId,
                    // 角色名入 meta（2026-12-05 报告卡）：卡片头不再从正文前缀反解
                    'role_name' => $roleName,
                    'project_id' => $projectId,
                    // 卡片深链（2026-12-05）：flow 巡检附 flow_id，前端「查看流程」按钮用
                    'flow_id' => $scope === 'flow' ? (int)$refId : 0,
                ]
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function flowProjectId(string $refId): int
    {
        // node 巡检 refId 形态 "flow_id:node_key"；scope=flow 时是裸 flow_id——
        // 无冒号时整串即 flowId（2026-12-05 流程韧性补兼容）
        $pos = strpos($refId, ':');
        $flowId = $pos === false ? (int)$refId : (int)substr($refId, 0, $pos);
        if ($flowId <= 0) {
            return 0;
        }
        try {
            $proto = ObjectManager::getInstance(AgentFlow::class);
            $flow = clone $proto;
            $flow->load($flowId);
            return $flow->getId() ? (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
