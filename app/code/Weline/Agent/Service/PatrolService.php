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
use Weline\Framework\Manager\ObjectManager;

/**
 * 状态巡检引擎（P6）
 *
 * - syncNodePatrols()：扫描启用流程图中 inspect_interval>0 的节点，
 *   upsert scope=node 的巡检行（ref_id = "flow_id:node_key"）。
 * - runDue()：拉取 next_check_at 到期的 enabled 巡检，计算状态 hash：
 *   * hash 变化 → unchanged_count=0，更新 last_state_hash
 *   * hash 不变 → unchanged_count++；达到 3 次且过 expect_by（或无截止）
 *     → 深度巡检：以巡检角色 leader 身份跑一次引擎回合，让其检查项目
 *     智能体工作现场并决定是否重新拉起，结果写轨迹 patrol_deep。
 *   深度巡检后 unchanged_count 清零、next_check_at 顺延一个间隔，防止刷屏。
 */
class PatrolService
{
    private const UNCHANGED_THRESHOLD = 3;
    private const MAX_PATROLS_PER_RUN = 10;
    /** 管理层巡检默认间隔：1 小时无下属动静即进入观察（硬编码口径） */
    private const ROLE_PATROL_INTERVAL = 3600;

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
                    $interval = (int)($node['inspect_interval'] ?? 0);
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
                if ($pid > 0) {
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

    /** Cron 入口：先同步节点/管理层巡检，再执行到期巡检 */
    public function runDue(): array
    {
        $this->syncNodePatrols();
        $this->syncRolePatrols();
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
            $patrol->setData(AgentPatrol::schema_fields_UNCHANGED_COUNT, 0);
            $patrol->save();
            $this->deepPatrol($patrol, $scope, $refId, $now);
            $stats['deep']++;
            return;
        }

        $patrol->save();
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
     */
    private function deepPatrol(AgentPatrol $patrol, string $scope, string $refId, int $now): void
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

        $prompt = match ($scope) {
            'node' => "【定期状态巡检】你负责的流程节点 {$refId} 已连续多次巡检状态无变化。"
              . "请检查该节点对应项目智能体的工作现场（任务/轨迹/运行记录），判断是否需要重新拉起智能体或上报异常。"
              . "给出结论与建议动作。若需重新拉起某角色智能体，输出 <!--RELAUNCH:角色code-->任务描述<!--/RELAUNCH-->；"
              . "若沉淀了可复用巡检做法，输出 <!--SOP:巡检-场景-->做法<!--/SOP-->。" . $reportRule,
            'role' => $this->rolePatrolPrompt($patrolRoleId, $refId) . ' ' . $reportRule,
            default => "【项目巡检】项目 {$refId} 状态已连续多次无变化。请检查项目下智能体任务与轨迹，"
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
                    'output' => mb_substr($content, 0, 2000),
                    'relaunches' => $relaunches,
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

        // ① 团队牵头人 → 用户会话（按 roleId 反查 team 配置，不依赖角色 project 归属，
        //    复用的全局角色做牵头人同样命中）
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

        // ② 有上级 agent 且有项目上下文 → 向上级派单
        $parentId = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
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

        // ③ 兜底：仅轨迹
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
                if ((int)($team['lead_role_id'] ?? 0) === $roleId) {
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
                    'project_id' => $projectId,
                ]
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function flowProjectId(string $refId): int
    {
        $pos = strpos($refId, ':');
        $flowId = $pos === false ? 0 : (int)substr($refId, 0, $pos);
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
