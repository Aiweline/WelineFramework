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
            ];
        }

        // 1) run 聚合 + run_id→flow_id / flow_id→project_id 映射
        $runToFlow = [];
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

        // 2) token：usage(node_run) 近窗扫描 → node_run→flow_id → 汇总
        $nodeRunToFlow = $this->nodeRunFlowMap();
        $tokensByFlow = $this->usageTokensByFlow($nodeRunToFlow, $flowIds);
        foreach ($tokensByFlow as $fid => $tokens) {
            if (isset($stats[$fid])) {
                $stats[$fid]['total_tokens'] = $tokens;
            }
        }

        // 3) 产物：deliverable(ref_type=node) 按项目扫描，ref_id 前缀解析 run→flow
        $deliverableCounts = $this->deliverableCountsByFlow($projectToFlows, $runToFlow);
        foreach ($deliverableCounts as $fid => $cnt) {
            if (isset($stats[$fid])) {
                $stats[$fid]['deliverable_count'] = $cnt;
            }
        }

        return $stats;
    }

    /**
     * 单流程产物列表（时间倒序）：join 语义在 PHP 完成
     * ref_id='{run_id}:{node_key}'，经 run→flow 归并过滤。
     *
     * @return list<array<string,mixed>>
     */
    public function deliverablesForFlow(int $flowId, int $limit = 100): array
    {
        if ($flowId <= 0) {
            return [];
        }
        $runIds = $this->runIdsOfFlow($flowId);
        $runSet = array_fill_keys($runIds, true);
        $projectId = $this->projectIdOfFlow($flowId);
        if ($projectId <= 0 || $runSet === []) {
            return [];
        }

        $items = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                ->order(AgentDeliverable::schema_fields_CREATED_TIME, 'DESC')
                ->limit(self::MAX_SCAN_DELIVERABLES)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $refId = (string)($row[AgentDeliverable::schema_fields_REF_ID] ?? '');
            $runId = (int)strstr($refId . ':', ':', true);
            if ($runId <= 0 || !isset($runSet[$runId])) {
                continue;
            }
            $nodeKey = substr($refId, strlen((string)$runId) + 1);
            $items[] = [
                'deliverable_id' => (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0),
                'name' => (string)($row[AgentDeliverable::schema_fields_NAME] ?? ''),
                'type' => (string)($row[AgentDeliverable::schema_fields_TYPE] ?? ''),
                'status' => (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''),
                'version' => (string)($row[AgentDeliverable::schema_fields_VERSION] ?? ''),
                'url' => (string)($row[AgentDeliverable::schema_fields_URL] ?? ''),
                'path' => (string)($row[AgentDeliverable::schema_fields_PATH] ?? ''),
                'content' => mb_substr((string)($row[AgentDeliverable::schema_fields_CONTENT] ?? ''), 0, 4000),
                'run_id' => $runId,
                'node_key' => $nodeKey,
                'created_time' => (int)($row[AgentDeliverable::schema_fields_CREATED_TIME] ?? 0),
                'origin_type' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_TYPE] ?? ''),
                'origin_label' => (string)($row[AgentDeliverable::schema_fields_ORIGIN_LABEL] ?? ''),
                'origin_deleted_at' => (int)($row[AgentDeliverable::schema_fields_ORIGIN_DELETED_AT] ?? 0),
            ];
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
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

    /** @return array<int,int> flow_id → tokens（近窗 usage 扫描） */
    private function usageTokensByFlow(array $nodeRunToFlow, array $flowIds): array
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
                $out[$fid] = ($out[$fid] ?? 0) + (int)($u[AgentUsageRecord::schema_fields_TOTAL_TOKENS] ?? 0);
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
     * deliverable 计数按 flow 聚合。
     * projectToFlows: project_id → flow_ids；runToFlow: run_id → flow_id
     *
     * @return array<int,int>
     */
    private function deliverableCountsByFlow(array $projectToFlows, array $runToFlow): array
    {
        $out = [];
        if ($projectToFlows === []) {
            return $out;
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_REF_TYPE, AgentDeliverable::REF_NODE)
                ->order(AgentDeliverable::schema_fields_DELIVERABLE_ID, 'DESC')
                ->limit(self::MAX_SCAN_DELIVERABLES)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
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
                $out[$fid] = ($out[$fid] ?? 0) + 1;
            }
        }
        return $out;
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
