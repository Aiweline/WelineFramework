<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程统计/产物聚合层
 *
 * 关联链（均无需改表）：
 *  - token：usage(ref_type='node_run', ref_id=node_run_id) → node_run.flow_id
 *  - 产物：deliverable(ref_type='node', ref_id='{flow_run_id}:{node_key}') → flow_run.flow_id
 *  - 牵头人会话：chat_session.context_id='flow_run_{run_id}'
 *
 * 扫描上限与 AgentMonitorService::MAX_SCAN_ROWS 同思路：列表页统计覆盖
 * 「最近窗口」，run_count/产物计数按全量 run 行聚合（flow_run 表量级小）。
 */
class FlowStatsService
{
    /** flow_run 全量扫描上限（统计窗口） */
    private const MAX_SCAN_RUNS = 5000;
    /** usage 近窗扫描上限（token 统计窗口，usage_id DESC 取最新） */
    private const MAX_SCAN_USAGE = 20000;
    /** deliverable 扫描上限 */
    private const MAX_SCAN_DELIVERABLES = 5000;

    /**
     * 批量流程统计：run 计数/进行中数/最近运行/token 合计/产物数
     *
     * @param list<int> $flowIds
     * @return array<int,array{run_count:int,running_count:int,last_run_at:int,last_run_status:string,total_tokens:int,deliverable_count:int}>
     */
    public function statsForFlows(array $flowIds): array
    {
        $flowIds = array_values(array_unique(array_filter(array_map('intval', $flowIds), static fn(int $v): bool => $v > 0)));
        if ($flowIds === []) {
            return [];
        }

        $stats = [];
        foreach ($flowIds as $fid) {
            $stats[$fid] = [
                'run_count' => 0,
                'running_count' => 0,
                'last_run_at' => 0,
                'last_run_status' => '',
                'total_tokens' => 0,
                'deliverable_count' => 0,
                'active_agent_count' => 0,
                'active_agents' => [],
                'total_cost' => 0.0,
                'recent_deliverables' => [],
                // 最近一个「有产物批次」的 run_id 与其批次内产物数（行内「产出：」只展示本批）
                'latest_run_id' => 0,
                'latest_deliverable_count' => 0,
            ];
        }

        // 1) run 聚合 + run_id→flow_id / flow_id→project_id 映射
        //    runOrderInFlow：每个流程按 created_time DESC 的 run 顺序（用于判定「最近一批有产物的 run」）
        $runToFlow = [];
        $runOrderInFlow = [];
        $flowToProject = $this->projectIdsOfFlows($flowIds);
        $projectToFlows = [];
        foreach ($flowToProject as $fid => $pid) {
            $projectToFlows[$pid][] = $fid;
        }
        try {
            foreach (array_chunk($flowIds, 50) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowRun::schema_fields_FLOW_ID, $chunk, 'IN')
                    ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
                    ->limit(self::MAX_SCAN_RUNS)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                    $fid = (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0);
                    if ($rid <= 0 || !isset($stats[$fid])) {
                        continue;
                    }
                    $runToFlow[$rid] = $fid;
                    $runOrderInFlow[$fid][] = $rid; // created_time DESC 顺序
                    $status = (string)($row[AgentFlowRun::schema_fields_STATUS] ?? '');
                    $created = (int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0);
                    $stats[$fid]['run_count']++;
                    if (in_array($status, [
                        AgentFlowRun::STATUS_QUEUED,
                        AgentFlowRun::STATUS_RUNNING,
                        AgentFlowRun::STATUS_AWAITING_APPROVAL,
                    ], true)) {
                        $stats[$fid]['running_count']++;
                    }
                    if ($created >= $stats[$fid]['last_run_at']) {
                        $stats[$fid]['last_run_at'] = $created;
                        $stats[$fid]['last_run_status'] = $status;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // 1.5) 活跃智能体：running 节点按角色去重（无角色快照则按节点去重）
        try {
            foreach (array_chunk($flowIds, 50) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowNodeRun::schema_fields_FLOW_ID, $chunk, 'IN')
                    ->where(AgentFlowNodeRun::schema_fields_STATUS, [
                        AgentFlowNodeRun::STATUS_RUNNING,
                    ], 'IN')
                    ->limit(1000)
                    ->select()->fetchArray();
                $seenAgents = [];
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $fid = (int)($row[AgentFlowNodeRun::schema_fields_FLOW_ID] ?? 0);
                    if (!isset($stats[$fid])) {
                        continue;
                    }
                    $roleId = (int)($row[AgentFlowNodeRun::schema_fields_ROLE_ID] ?? 0);
                    $agentKey = $roleId > 0
                        ? 'role:' . $roleId
                        : 'node:' . (string)($row[AgentFlowNodeRun::schema_fields_RUN_ID] ?? '') . ':' . (string)($row[AgentFlowNodeRun::schema_fields_NODE_KEY] ?? '');
                    if (!isset($seenAgents[$fid][$agentKey])) {
                        $seenAgents[$fid][$agentKey] = true;
                        $stats[$fid]['active_agent_count']++;
                        $stats[$fid]['active_agents'][] = [
                            'role_id' => $roleId,
                            'name' => (string)($row[AgentFlowNodeRun::schema_fields_AGENT_CODE] ?? '') ?: (string)($row[AgentFlowNodeRun::schema_fields_NODE_KEY] ?? ''),
                            'node_key' => (string)($row[AgentFlowNodeRun::schema_fields_NODE_KEY] ?? ''),
                        ];
                    }
                }
            }
        } catch (\Throwable) {
        }

        // 2) token：usage(node_run) 近窗扫描 → node_run→flow_id → 汇总
        $nodeRunToFlow = $this->nodeRunFlowMap();
        $usageByFlow = $this->usageStatsByFlow($nodeRunToFlow, $flowIds);
        foreach ($usageByFlow as $fid => $usage) {
            if (isset($stats[$fid])) {
                $stats[$fid]['total_tokens'] = (int)($usage['tokens'] ?? 0);
                $stats[$fid]['total_cost'] = (float)($usage['cost'] ?? 0);
            }
        }

        // 3) 产物：deliverable(ref_type=node) 按项目扫描，ref_id 前缀解析 run→flow
        $deliverableCounts = $this->deliverableCountsByFlow($projectToFlows, $runToFlow, $runOrderInFlow);
        foreach ($deliverableCounts as $fid => $pack) {
            if (isset($stats[$fid])) {
                $stats[$fid]['deliverable_count'] = (int)($pack['count'] ?? 0);
                $stats[$fid]['recent_deliverables'] = (array)($pack['recent'] ?? []);
                $stats[$fid]['latest_run_id'] = (int)($pack['latest_run_id'] ?? 0);
                $stats[$fid]['latest_deliverable_count'] = (int)($pack['latest_count'] ?? 0);
            }
        }

        return $stats;
    }

    /**
     * 单流程产物列表：节点产物 + 角色会话实体产物，实体产物优先、时间倒序。
     *
     * @return list<array<string,mixed>>
     */
    public function deliverablesForFlow(int $flowId, int $limit = 100): array
    {
        if ($flowId <= 0) {
            return [];
        }
        $runIds = $this->runIdsOfFlow($flowId);
        $projectId = $this->projectIdOfFlow($flowId);
        if ($projectId <= 0 || $runIds === []) {
            return [];
        }
        $items = $this->aggregateDeliverableItems(array_fill_keys($runIds, $projectId));
        return array_slice($items, 0, max(1, $limit));
    }

    /**
     * 流程批次列表（按 run 分组，时间倒序）：每批含 run 时间/状态/产物数，
     * 供产物抽屉「批次」选择器切换查看该流程各批次产物。
     *
     * @return list<array{run_id:int,status:string,created_time:int,deliverable_count:int}>
     */
    public function batchesForFlow(int $flowId, int $limit = 50): array
    {
        if ($flowId <= 0) {
            return [];
        }
        $projectId = $this->projectIdOfFlow($flowId);
        if ($projectId <= 0) {
            return [];
        }
        $runs = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
                ->limit(max(1, $limit))
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                if ($rid <= 0) {
                    continue;
                }
                $runs[] = [
                    'run_id' => $rid,
                    'status' => (string)($row[AgentFlowRun::schema_fields_STATUS] ?? ''),
                    'created_time' => (int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0),
                    'deliverable_count' => 0,
                ];
            }
        } catch (\Throwable) {
            return [];
        }
        if ($runs === []) {
            return [];
        }
        // 产物数：一次聚合全流程产物后按 run 计数（实体产物优先口径与抽屉一致）
        try {
            $runIds = array_map(static fn(array $r): int => (int)$r['run_id'], $runs);
            $items = $this->aggregateDeliverableItems(array_fill_keys($runIds, $projectId));
            $countByRun = [];
            foreach ($items as $it) {
                $rid = (int)($it['run_id'] ?? 0);
                if ($rid > 0) {
                    $countByRun[$rid] = ($countByRun[$rid] ?? 0) + 1;
                }
            }
            foreach ($runs as &$r) {
                $r['deliverable_count'] = (int)($countByRun[(int)$r['run_id']] ?? 0);
            }
            unset($r);
        } catch (\Throwable) {
        }
        return $runs;
    }

    /**
     * 聚合流程/运行的可展示产物（node 节点产物 + 角色 session 产物），
     * 按 (run_id,name) 去重、实体产物优先排序。
     *
     * - node 产物：ref_type='node'，ref_id='{run_id}:{node_key}'，直接归并 run。
     * - session 产物：ref_type='session'，ref_id=session_id；经
     *   chat_session.context_id='flow_run_{run_id}' 反查 run 再对齐本批 run 集合。
     *   （视频/报告等实际文件由角色经 deliverable_register 登记为 session 产物，
     *    旧实现只扫 node 产物 → 「视频产出找不到」；2026-11-29 修复）
     *
     * @param array<int,int> $runToProject run_id => project_id（非正项忽略）
     * @return list<array<string,mixed>> 已排序（实体产物→artifact→时间倒序），未截断
     */
    private function aggregateDeliverableItems(array $runToProject): array
    {
        $runsByProject = [];
        foreach ($runToProject as $rid => $pid) {
            $rid = (int)$rid;
            $pid = (int)$pid;
            if ($rid > 0 && $pid > 0) {
                $runsByProject[$pid][] = $rid;
            }
        }
        if ($runsByProject === []) {
            return [];
        }

        $items = [];
        $seenKey = [];
        // 同 run 同名 node/session 双份：保留带实体文件的一方（视频/报告优先于文档摘要）
        $add = static function (array $item) use (&$items, &$seenKey): void {
            $key = (int)$item['run_id'] . '|' . (string)$item['name'];
            if (!isset($seenKey[$key])) {
                $seenKey[$key] = count($items);
                $items[] = $item;
                return;
            }
            $idx = $seenKey[$key];
            $oldSolid = (string)$items[$idx]['path'] !== '' || (string)$items[$idx]['url'] !== '';
            $newSolid = (string)$item['path'] !== '' || (string)$item['url'] !== '';
            if ($newSolid && !$oldSolid) {
                if ((string)$item['node_key'] === '' && (string)$items[$idx]['node_key'] !== '') {
                    $item['node_key'] = $items[$idx]['node_key'];
                }
                $items[$idx] = $item;
            }
        };

        foreach ($runsByProject as $pid => $runIds) {
            $runSet = array_fill_keys($runIds, true);

            // A) node 产物
            try {
                $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                    ->reset()->clearQuery()
                    ->where(AgentDeliverable::schema_fields_PROJECT_ID, $pid)
                    ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                    ->order(AgentDeliverable::schema_fields_CREATED_TIME, 'DESC')
                    ->limit(self::MAX_SCAN_DELIVERABLES)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $refId = (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? '');
                    $runId = (int)strstr($refId . ':', ':', true);
                    if ($runId <= 0 || !isset($runSet[$runId])) {
                        continue;
                    }
                    $add($this->deliverableRowToItem($row, $pid, $runId, substr($refId, strlen((string)$runId) + 1)));
                }
            } catch (\Throwable) {
            }

            // B) session 产物（视频/报告等实体产出）
            $sessionRun = $this->sessionRunMapForRuns($runIds);
            if ($sessionRun === []) {
                continue;
            }
            foreach (array_chunk(array_keys($sessionRun), 100) as $chunk) {
                try {
                    $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                        ->reset()->clearQuery()
                        ->where(AgentDeliverable::schema_fields_PROJECT_ID, $pid)
                        ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_SESSION)
                        ->where(AgentDeliverable::schema_fields_REF_ID, array_map('strval', $chunk), 'IN')
                        ->order(AgentDeliverable::schema_fields_CREATED_TIME, 'DESC')
                        ->limit(self::MAX_SCAN_DELIVERABLES)
                        ->select()->fetchArray();
                    foreach ((array)$rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $sid = (int)($row[AgentDeliverable::schema_fields_REF_ID] ?? 0);
                        $runId = $sessionRun[$sid] ?? 0;
                        if ($runId <= 0) {
                            continue;
                        }
                        $add($this->deliverableRowToItem($row, $pid, $runId, ''));
                    }
                } catch (\Throwable) {
                }
            }
        }

        // 实体产物（有 path/url）在前 → artifact 类型优先 → 时间倒序
        usort($items, static function (array $a, array $b): int {
            $aSolid = ((string)$a['path'] !== '' || (string)$a['url'] !== '') ? 0 : 1;
            $bSolid = ((string)$b['path'] !== '' || (string)$b['url'] !== '') ? 0 : 1;
            if ($aSolid !== $bSolid) {
                return $aSolid <=> $bSolid;
            }
            $aArt = ($a['type'] ?? '') === 'artifact' ? 0 : 1;
            $bArt = ($b['type'] ?? '') === 'artifact' ? 0 : 1;
            if ($aArt !== $bArt) {
                return $aArt <=> $bArt;
            }
            return (int)($b['created_time'] ?? 0) <=> (int)($a['created_time'] ?? 0);
        });

        return $items;
    }

    /** deliverable 行 → 统一产物条目 */
    private function deliverableRowToItem(array $row, int $projectId, int $runId, string $nodeKey): array
    {
        return [
            'deliverable_id' => (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0),
            'project_id' => $projectId,
            'name' => (string)($row[AgentDeliverable::schema_fields_NAME] ?? ''),
            'type' => (string)($row[AgentDeliverable::schema_fields_TYPE] ?? ''),
            'status' => (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''),
            'ref_type' => (string)($row[AgentDeliverable::schema_fields_REF_TYPE] ?? ''),
            'version' => (string)($row[AgentDeliverable::schema_fields_VERSION] ?? ''),
            'url' => (string)($row[AgentDeliverable::schema_fields_URL] ?? ''),
            'path' => (string)($row[AgentDeliverable::schema_fields_PATH] ?? ''),
            'content' => mb_substr((string)($row[AgentDeliverable::schema_fields_CONTENT] ?? ''), 0, 4000),
            'tags' => DeliverableTagCodec::decode($row[AgentDeliverable::schema_fields_TAGS] ?? ''),
            'run_id' => $runId,
            'node_key' => $nodeKey,
            'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
            'origin_type' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_TYPE] ?? ''),
            'origin_label' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_LABEL] ?? ''),
            'origin_deleted_at' => (int)($row[AgentDeliverable::schema_fields_ORIGIN_DELETED_AT] ?? 0),
        ];
    }

    /** 批量 session→run：context_id='flow_run_{rid}' 的会话全部归到对应 run（含同 run 多会话） */
    private function sessionRunMapForRuns(array $runIds): array
    {
        $out = [];
        if ($runIds === []) {
            return $out;
        }
        try {
            $contextIds = array_map(static fn(int $rid): string => 'flow_run_' . $rid, $runIds);
            foreach (array_chunk($contextIds, 50) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, $chunk, 'IN')
                    ->limit(2000)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $ctx = (string)($row[AgentChatSession::schema_fields_CONTEXT_ID] ?? '');
                    $rid = (int)substr($ctx, strlen('flow_run_'));
                    $sid = (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                    if ($rid > 0 && $sid > 0) {
                        $out[$sid] = $rid;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** 批量 run→session：context_id='flow_run_{rid}' IN 查询（同 context_id 取最新 session） */
    private function sessionIdsForRuns(array $runIds): array
    {
        $out = [];
        if ($runIds === []) {
            return $out;
        }
        try {
            $contextIds = array_map(static fn(int $rid): string => 'flow_run_' . $rid, $runIds);
            foreach (array_chunk($contextIds, 50) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, $chunk, 'IN')
                    ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                    ->limit(500)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $ctx = (string)($row[AgentChatSession::schema_fields_CONTEXT_ID] ?? '');
                    $rid = (int)substr($ctx, strlen('flow_run_'));
                    $sid = (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                    // DESC 顺序：每个 context_id 首个命中即最新
                    if ($rid > 0 && $sid > 0 && !isset($out[$rid])) {
                        $out[$rid] = $sid;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** run 牵头人会话：chat_session.context_id='flow_run_{run_id}'（确定性生成） */
    public function sessionIdForRun(int $runId): int
    {
        if ($runId <= 0) {
            return 0;
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_CONTEXT_ID, 'flow_run_' . $runId)
                ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $row = is_array($rows[0] ?? null) ? $rows[0] : [];
            return (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 单 run token 合计：其 node_run_ids 对应 usage 求和 */
    public function tokensForRun(int $runId): int
    {
        $nodeRunIds = $this->nodeRunIdsOfRun($runId);
        if ($nodeRunIds === []) {
            return 0;
        }
        return $this->sumUsageTokens($nodeRunIds);
    }

    /** 单 run 产物数（deliverable ref_id 前缀 '{run_id}:' 计数） */
    public function deliverableCountForRun(int $runId, int $projectId): int
    {
        if ($runId <= 0 || $projectId <= 0) {
            return 0;
        }
        $prefix = $runId . ':';
        $count = 0;
        try {
            $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                ->limit(self::MAX_SCAN_DELIVERABLES)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (is_array($row)
                    && str_starts_with((string)($row[AgentDeliverable::schema_fields_REF_ID] ?? ''), $prefix)) {
                    $count++;
                }
            }
        } catch (\Throwable) {
        }
        return $count;
    }

    /**
     * 批量 run 统计（getRuns 列表用）：tokens + 产物数 + session_id
     *
     * @param list<array{run_id:int,flow_id:int,project_id:int}> $runs
     * @return array<int,array{tokens:int,deliverable_count:int,session_id:int}>
     */
    public function statsForRuns(array $runs): array
    {
        $out = [];
        if ($runs === []) {
            return $out;
        }
        // run_id → node_run_ids
        $runIds = array_values(array_unique(array_map(static fn(array $r): int => (int)($r['run_id'] ?? 0), $runs)));
        $nodeRunIdsByRun = [];
        $allNodeRunIds = [];
        try {
            foreach (array_chunk($runIds, 50) as $chunk) {
                $nrs = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $chunk, 'IN')
                    ->limit(2000)
                    ->select()->fetchArray();
                foreach ((array)$nrs as $nr) {
                    if (!is_array($nr)) {
                        continue;
                    }
                    $rid = (int)($nr[AgentFlowNodeRun::schema_fields_RUN_ID] ?? 0);
                    $nid = (int)($nr[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0);
                    if ($rid > 0 && $nid > 0) {
                        $nodeRunIdsByRun[$rid][] = $nid;
                        $allNodeRunIds[$nid] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // tokens：usage ref_id IN allNodeRunIds 分块求和 → 按 node_run 归属 run
        $tokensByNodeRun = $this->usageTokensByNodeRun(array_keys($allNodeRunIds));
        // session：context_id='flow_run_{rid}' 批量 IN 查询（避免逐 run 查询）
        $sessionByRun = $this->sessionIdsForRuns($runIds);
        foreach ($runs as $r) {
            $rid = (int)($r['run_id'] ?? 0);
            $tokens = 0;
            foreach ($nodeRunIdsByRun[$rid] ?? [] as $nid) {
                $tokens += $tokensByNodeRun[$nid] ?? 0;
            }
            $out[$rid] = [
                'tokens' => $tokens,
                'deliverable_count' => 0, // 下面按项目批量补
                'session_id' => $sessionByRun[$rid] ?? 0,
            ];
        }

        // 产物数：deliverable 按项目扫描，ref_id 前缀 '{run_id}:'
        $runsByProject = [];
        foreach ($runs as $r) {
            $pid = (int)($r['project_id'] ?? 0);
            if ($pid > 0) {
                $runsByProject[$pid][] = (int)$r['run_id'];
            }
        }
        try {
            foreach ($runsByProject as $pid => $rids) {
                $prefixSet = [];
                foreach ($rids as $rid) {
                    $prefixSet[$rid . ':'] = $rid;
                }
                $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                    ->reset()->clearQuery()
                    ->where(AgentDeliverable::schema_fields_PROJECT_ID, $pid)
                    ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                    ->limit(self::MAX_SCAN_DELIVERABLES)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $refId = (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? '');
                    foreach ($prefixSet as $prefix => $rid) {
                        if (str_starts_with($refId, $prefix) && isset($out[$rid])) {
                            $out[$rid]['deliverable_count']++;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** flow_id → project_id 映射 */
    private function projectIdsOfFlows(array $flowIds): array
    {
        $map = [];
        try {
            foreach (array_chunk($flowIds, 50) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentFlow::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlow::schema_fields_FLOW_ID, $chunk, 'IN')
                    ->limit(200)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (is_array($row)) {
                        $map[(int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0)]
                            = (int)($row[AgentFlow::schema_fields_PROJECT_ID] ?? 0);
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $map;
    }

    private function projectIdOfFlow(int $flowId): int
    {
        return $this->projectIdsOfFlows([$flowId])[$flowId] ?? 0;
    }

    /** @return list<int> */
    private function runIdsOfFlow(int $flowId): array
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
                ->limit(self::MAX_SCAN_RUNS)
                ->select()->fetchArray();
            $ids = [];
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
                    if ($rid > 0) {
                        $ids[] = $rid;
                    }
                }
            }
            return $ids;
        } catch (\Throwable) {
            return [];
        }
    }

    /** 全部 node_run → flow_id 映射（token 归因用；量可控，node_run 表按 run 线性增长） */
    private function nodeRunFlowMap(): array
    {
        $map = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->order(AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                ->limit(20000)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $map[(int)($row[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0)]
                        = (int)($row[AgentFlowNodeRun::schema_fields_FLOW_ID] ?? 0);
                }
            }
        } catch (\Throwable) {
        }
        return $map;
    }

    /** @return array<int,array{tokens:int,cost:float}> flow_id → tokens/成本（近窗 usage 扫描） */
    private function usageStatsByFlow(array $nodeRunToFlow, array $flowIds): array
    {
        $wanted = array_fill_keys($flowIds, true);
        $out = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentUsageRecord::class))
                ->reset()->clearQuery()
                ->where(AgentUsageRecord::schema_fields_REF_TYPE, AgentUsageRecord::REF_NODE_RUN)
                ->order(AgentUsageRecord::schema_fields_USAGE_ID, 'DESC')
                ->limit(self::MAX_SCAN_USAGE)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        foreach ((array)$rows as $u) {
            if (!is_array($u)) {
                continue;
            }
            $fid = $nodeRunToFlow[(int)($u[AgentUsageRecord::schema_fields_REF_ID] ?? 0)] ?? 0;
            if ($fid > 0 && isset($wanted[$fid])) {
                if (!isset($out[$fid])) {
                    $out[$fid] = ['tokens' => 0, 'cost' => 0.0];
                }
                $out[$fid]['tokens'] += (int)($u[AgentUsageRecord::schema_fields_TOTAL_TOKENS] ?? 0);
                $out[$fid]['cost'] += (float)($u[AgentUsageRecord::schema_fields_COST] ?? 0);
            }
        }
        return $out;
    }

    /** @param list<int> $nodeRunIds @return array<int,int> node_run_id → tokens */
    private function usageTokensByNodeRun(array $nodeRunIds): array
    {
        $out = [];
        if ($nodeRunIds === []) {
            return $out;
        }
        try {
            foreach (array_chunk($nodeRunIds, 200) as $chunk) {
                $rows = (clone ObjectManager::getInstance(AgentUsageRecord::class))
                    ->reset()->clearQuery()
                    ->where(AgentUsageRecord::schema_fields_REF_TYPE, AgentUsageRecord::REF_NODE_RUN)
                    ->where(AgentUsageRecord::schema_fields_REF_ID, $chunk, 'IN')
                    ->limit(5000)
                    ->select()->fetchArray();
                foreach ((array)$rows as $u) {
                    if (is_array($u)) {
                        $nid = (int)($u[AgentUsageRecord::schema_fields_REF_ID] ?? 0);
                        $out[$nid] = ($out[$nid] ?? 0) + (int)($u[AgentUsageRecord::schema_fields_TOTAL_TOKENS] ?? 0);
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    private function sumUsageTokens(array $nodeRunIds): int
    {
        return array_sum($this->usageTokensByNodeRun($nodeRunIds));
    }

    /**
     * deliverable 计数按 flow 聚合（node 节点产物 + session 角色实体产物）。
     * projectToFlows: project_id → flow_ids；runToFlow: run_id → flow_id；
     * runOrderInFlow: flow_id → [run_id,...]（created_time DESC，供判定最近一批）
     *
     * - count/recent：最近一个「有产物的批次(run)」的产物数与条目（行内「产出：」只展示本批，
     *   不再把历史批次混进来 → 用户看到的就是刚跑完这批的产物）。
     * - total_count：全流程累计产物数（需看全部时用）。
     *
     * @param array<int,list<int>> $runOrderInFlow
     * @return array<int,array{count:int,total_count:int,recent:list<array<string,mixed>>,latest_run_id:int,latest_count:int}>
     */
    private function deliverableCountsByFlow(array $projectToFlows, array $runToFlow, array $runOrderInFlow = []): array
    {
        $out = [];
        if ($projectToFlows === []) {
            return $out;
        }
        $allRunIds = array_keys($runToFlow);
        // session→run（仅本批 run），供 session 产物归并
        $sessionRun = $this->sessionRunMapForRuns($allRunIds);
        // flow_id → run_id → [recentItem,...]：先按 run 分桶，最后再挑「最近一批有产物的 run」
        $itemsByRun = [];
        // (flow_id|run_id|name) 去重，实体产物优先
        $seen = [];
        $add = static function (int $fid, int $rid, array $row) use (&$itemsByRun, &$seen): void {
            if ($fid <= 0 || $rid <= 0) {
                return;
            }
            $name = (string)($row[AgentDeliverable::schema_fields_NAME] ?? '');
            $key = $fid . '|' . $rid . '|' . $name;
            $solid = (string)($row[AgentDeliverable::schema_fields_PATH] ?? '') !== ''
                || (string)($row[AgentDeliverable::schema_fields_URL] ?? '') !== '';
            if (isset($seen[$key])) {
                if (!$solid) {
                    return;
                }
                $prev = $seen[$key];
                $prevSolid = (string)($prev['path'] ?? '') !== '' || (string)($prev['url'] ?? '') !== '';
                if ($prevSolid) {
                    return;
                }
                // 实体产物替换摘要：同桶就地替换
                $itemsByRun[$fid][$rid] = array_map(
                    static fn(array $r): array => $r['_key'] === $key ? self::recentFromRow($row) + ['_key' => $key] : $r,
                    $itemsByRun[$fid][$rid]
                );
                $seen[$key] = self::recentFromRow($row);
                return;
            }
            $seen[$key] = self::recentFromRow($row);
            $itemsByRun[$fid][$rid][] = self::recentFromRow($row) + ['_key' => $key];
        };

        // A) node 产物
        try {
            $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
                ->limit(self::MAX_SCAN_DELIVERABLES)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[AgentDeliverable::schema_fields_PROJECT_ID] ?? 0);
                $fids = $projectToFlows[$pid] ?? null;
                if ($fids === null) {
                    continue;
                }
                $refId = (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? '');
                $rid = (int)strstr($refId . ':', ':', true);
                $fid = $runToFlow[$rid] ?? 0;
                if ($fid > 0 && in_array($fid, $fids, true)) {
                    $add($fid, $rid, $row);
                }
            }
        } catch (\Throwable) {
        }

        // B) session 产物
        if ($sessionRun !== []) {
            foreach (array_chunk(array_keys($sessionRun), 100) as $chunk) {
                try {
                    $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                        ->reset()->clearQuery()
                        ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_SESSION)
                        ->where(AgentDeliverable::schema_fields_REF_ID, array_map('strval', $chunk), 'IN')
                        ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
                        ->limit(self::MAX_SCAN_DELIVERABLES)
                        ->select()->fetchArray();
                    foreach ((array)$rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $sid = (int)($row[AgentDeliverable::schema_fields_REF_ID] ?? 0);
                        $rid = $sessionRun[$sid] ?? 0;
                        $fid = $runToFlow[$rid] ?? 0;
                        if ($fid > 0) {
                            $add($fid, $rid, $row);
                        }
                    }
                } catch (\Throwable) {
                }
            }
        }

        // 选「最近一批有产物的 run」：按 runOrderInFlow(created_time DESC) 找首个有产物的 run；
        // 若调用方未给 runOrderInFlow，则退回按 run_id 最大（通常等于最近）。
        foreach ($itemsByRun as $fid => $byRun) {
            $order = $runOrderInFlow[$fid] ?? [];
            if ($order === []) {
                $order = array_keys($byRun);
                rsort($order);
            }
            $latestRun = 0;
            foreach ($order as $rid) {
                if (!empty($byRun[$rid])) {
                    $latestRun = (int)$rid;
                    break;
                }
            }
            if ($latestRun <= 0) {
                continue;
            }
            $latest = $byRun[$latestRun];
            // 实体产物优先→时间倒序，取前 3（列表行「产出：」直达实体文件）
            usort($latest, static function (array $a, array $b): int {
                $aSolid = ((string)($a['path'] ?? '') !== '' || (string)($a['url'] ?? '') !== '') ? 0 : 1;
                $bSolid = ((string)($b['path'] ?? '') !== '' || (string)($b['url'] ?? '') !== '') ? 0 : 1;
                if ($aSolid !== $bSolid) {
                    return $aSolid <=> $bSolid;
                }
                return (int)($b['created_time'] ?? 0) <=> (int)($a['created_time'] ?? 0);
            });
            $latestCount = count($latest);
            $totalCount = 0;
            foreach ($byRun as $rid => $list) {
                $totalCount += count($list);
            }
            $out[$fid] = [
                // count = 全流程累计产物数（流程 chip「N 产物」口径不变）
                'count' => $totalCount,
                'total_count' => $totalCount,
                'latest_run_id' => $latestRun,
                // latest_count = 最近一批产物数（行内「产出：」更多按钮口径）
                'latest_count' => $latestCount,
                'recent' => array_slice(array_map(
                    static function (array $r): array {
                        unset($r['_key']);
                        return $r;
                    },
                    $latest
                ), 0, 3),
            ];
        }
        return $out;
    }

    /** @return array{deliverable_id:int,name:string,type:string,status:string,path:string,url:string,created_time:int} */
    private static function recentFromRow(array $row): array
    {
        return [
            'deliverable_id' => (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0),
            'name' => (string)($row[AgentDeliverable::schema_fields_NAME] ?? ''),
            'type' => (string)($row[AgentDeliverable::schema_fields_TYPE] ?? ''),
            'status' => (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''),
            'path' => (string)($row[AgentDeliverable::schema_fields_PATH] ?? ''),
            'url' => (string)($row[AgentDeliverable::schema_fields_URL] ?? ''),
            'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
        ];
    }

    private function nodeRunIdsOfRun(int $runId): array
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->limit(200)
                ->select()->fetchArray();
            $ids = [];
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $nid = (int)($row[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0);
                    if ($nid > 0) {
                        $ids[] = $nid;
                    }
                }
            }
            return $ids;
        } catch (\Throwable) {
            return [];
        }
    }
}
