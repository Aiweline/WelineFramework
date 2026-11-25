<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 可视化角色流程执行器（v1：拓扑序串行）
 *
 * graph_json.nodes[] = {node_key, role_id, agent_code?, prompt_override?, position}
 * graph_json.edges[] = {from_node_key, to_node_key, label?}
 * 节点输入四段式：最高指示·总背景（不可修改）→ 上游交接链（全部祖先的
 * 交接背景+产出物，承上启下）→ 本节点任务 → 输出契约；节点级
 * prompt_override 作为系统提示词覆盖注入 AgentEngine。
 * 节点输出约定末尾【交接背景】块，供下游节点直接消费。
 */
final class FlowRunner
{
    private const UPSTREAM_SUMMARY_LIMIT = 4000;
    /** 直接上游交接背景上限 */
    private const HANDOFF_LIMIT_DIRECT = 2000;
    /** 间接祖先交接背景上限 */
    private const INDIRECT_HANDOFF_LIMIT = 1200;
    /** 间接祖先产出物上限 */
    private const INDIRECT_OUTPUT_LIMIT = 800;
    /** 上游交接链总字符预算（超出后跳过更早的间接祖先） */
    private const UPSTREAM_TOTAL_LIMIT = 28000;
    /** 子流程嵌套上限：顶层流程 + 最多 3 层子流程，超出/成环即失败 */
    private const MAX_SUBFLOW_DEPTH = 4;

    public function __construct(
        private readonly ?AgentEngine $engine = null,
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?AgentRole $roleModel = null,
    ) {}

    /**
     * 执行一个流程运行
     *
     * @param callable(string,array):void|null $onEvent 事件出口（node_start/node_chunk/node_done/node_error）
     * @param list<int> $flowStack 子流程递归栈（含当前 flow_id），防循环引用
     */
    public function run(AgentFlowRun $run, AgentFlow $flow, ?callable $onEvent = null, array $flowStack = [], ?callable $heartbeat = null): AgentFlowRun
    {
        $emit = static function (string $type, array $data = []) use ($onEvent): void {
            if (is_callable($onEvent)) {
                try {
                    $onEvent($type, $data);
                } catch (\Throwable) {
                }
            }
        };

        $flowStack[] = (int)$flow->getId();
        $graph = $flow->getGraph();
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $inputText = (string)$run->getData(AgentFlowRun::schema_fields_INPUT_TEXT);

        $order = $this->topoSort($nodes, $edges);
        $outputs = []; // node_key => output text（result_json 兼容，含交接背景块）
        $packages = []; // node_key => {deliverable,handoff,role_name,label}
        $nodeRunIds = [];

        $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_RUNNING);
        $run->setData(AgentFlowRun::schema_fields_STARTED_TIME, time());
        $run->save();

        // 总背景资料（每个节点共享，不可修改）：流程名/描述 + 项目名
        $flowName = trim((string)$flow->getData(AgentFlow::schema_fields_NAME));
        $flowDesc = trim((string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION));
        $projectName = $this->resolveProjectName((int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID));
        $totalNodes = count($order);

        // 流程运行绑定一个项目会话（project 隔离由 session.project_id 承载）
        $session = $this->resolveRunSession($run, $nodes);

        foreach ($order as $nodeKey) {
            $node = $this->findNode($nodes, $nodeKey);
            if ($node === null) {
                continue;
            }

            $nodeRun = $this->createNodeRun($run, $flow, $node, $nodeKey);
            $nodeRunIds[$nodeKey] = (int)$nodeRun->getId();

            $position = (int)array_search($nodeKey, $order, true) + 1;
            $runCtx = [
                'position' => $position,
                'total' => $totalNodes,
                'flow_name' => $flowName,
                'flow_desc' => $flowDesc,
                'project_name' => $projectName,
                'node_key' => $nodeKey,
            ];

            // 子流程节点：node_type=flow 时把引用的流程当"小流程"整链执行，
            // 其最终输出作为本节点输出供下游使用（顶层角色节点也可被嵌入大流程）
            if (((string)($node['node_type'] ?? 'role') === 'flow') && (int)($node['flow_id'] ?? 0) > 0) {
                $subResult = $this->runSubFlowNode($run, $flow, $nodeRun, $node, $nodeKey, $edges, $outputs, $packages, $inputText, $flowStack, $emit, $runCtx, $order, $heartbeat);
                if ($subResult !== null) {
                    return $subResult; // 子流程失败 → 整个 run 终止（与角色节点失败同语义）
                }
                continue;
            }

            $role = $this->resolveNodeRole($node);
            if ($role === null) {
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                $nodeRun->save();
                $emit('node_error', ['node_key' => $nodeKey, 'error' => 'role not found or disabled']);
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                $run->save();
                return $run;
            }

            $nodeRun->setData(AgentFlowNodeRun::schema_fields_ROLE_ID, (int)$role->getId());
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_AGENT_CODE, (string)($node['agent_code'] ?? ''));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_RUNNING);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STARTED_TIME, time());
            $nodeRun->save();

            $emit('node_start', [
                'node_key' => $nodeKey,
                'node_run_id' => (int)$nodeRun->getId(),
                'role_id' => (int)$role->getId(),
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
            ]);

            // P3 工时+轨迹：节点级 beginWork（ref=node_run），完成/失败时 finishWork+track
            $flowProjectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            $ledger = ObjectManager::getInstance(AgentLedgerService::class);
            $nodeWorklogId = $ledger->beginWork([
                'project_id' => $flowProjectId,
                'ref_type' => AgentLedgerService::REF_NODE_RUN,
                'ref_id' => (int)$nodeRun->getId(),
                'role_id' => (int)$role->getId(),
                'agent_code' => (string)($node['agent_code'] ?? ''),
            ]);
            $ledger->track('flow_node_start', [
                'project_id' => $flowProjectId,
                'ref_type' => AgentLedgerService::REF_NODE_RUN,
                'ref_id' => (int)$nodeRun->getId(),
                'actor_role_id' => (int)$role->getId(),
                'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                'summary' => '流程节点开始：' . $nodeKey,
                'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey],
            ]);

            $chain = $this->upstreamChain($edges, $nodeKey, $order, $outputs);
            $nodeInput = $this->buildNodeInput($inputText, $chain, $outputs, $packages, $node, $runCtx);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_INPUT_SUMMARY, mb_substr($nodeInput, 0, 2000));
            $nodeRun->save();

            $turnOpts = [
                'session_id' => (int)$session->getId(),
                'usage_ref' => ['type' => 'node_run', 'id' => (int)$nodeRun->getId()],
                'message_meta' => [
                    'role_id' => (int)$role->getId(),
                    'agent_code' => (string)($node['agent_code'] ?? ''),
                    'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                    'meta_json' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey],
                ],
                'on_event' => static function (string $type, array $data = []) use ($emit, $nodeKey): void {
                    $emit('node_' . $type, ['node_key' => $nodeKey] + $data);
                },
                // 流程节点契约：系统提示词注入「最高指示不可改/交接背景输出」工作准则
                'flow_node' => [
                    'position' => $position,
                    'total' => $totalNodes,
                    'node_key' => $nodeKey,
                ],
                // 文件锁/心跳：节点归属（flow_id+node_key）与 runner 租约续约透传给引擎
                'flow_id' => (int)$flow->getId(),
            ];
            if (is_callable($heartbeat)) {
                $turnOpts['heartbeat'] = $heartbeat;
            }
            $nodeModel = trim((string)($node['model_code'] ?? ''));
            if ($nodeModel !== '') {
                $turnOpts['model_code'] = $nodeModel;
            }
            $override = trim((string)($node['prompt_override'] ?? ''));
            if ($override !== '') {
                $turnOpts['system_prompt_override'] = $override;
            }
            $projectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            if ($projectId > 0) {
                $turnOpts['project_id'] = $projectId;
            }
            // 流程运行无人值守：免工具审批，避免 requires_confirmation 技能空等超时；
            // 节点工作回合工具迭代放宽（承上启下契约下多步取证/产出常态化）
            $turnOpts['auto_approve_tools'] = true;
            $turnOpts['max_iterations'] = 15;

            $engine = $this->engine ?? ObjectManager::getInstance(AgentEngine::class);
            $startedAt = microtime(true);
            $result = $engine->execute($nodeInput, $role, $session, null, $turnOpts);
            $durationMs = (int)round((microtime(true) - $startedAt) * 1000);

            if (!$result->success) {
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_DURATION_MS, $durationMs);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
                $nodeRun->save();
                $ledger->finishWork($nodeWorklogId, (int)ceil($durationMs / 60000), 'failed', (string)$result->error);
                $ledger->track('flow_node_failed', [
                    'project_id' => $flowProjectId,
                    'ref_type' => AgentLedgerService::REF_NODE_RUN,
                    'ref_id' => (int)$nodeRun->getId(),
                    'actor_role_id' => (int)$role->getId(),
                    'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                    'summary' => '流程节点失败：' . $nodeKey . ' — ' . mb_substr((string)$result->error, 0, 120),
                    'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey],
                ]);
                $emit('node_error', ['node_key' => $nodeKey, 'error' => (string)$result->error]);
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                $run->save();
                return $run;
            }

            $output = (string)$result->content;
            $outputs[$nodeKey] = $output;
            $packages[$nodeKey] = $this->splitNodeOutput($output) + [
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'label' => trim((string)($node['label'] ?? '')),
            ];

            $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $output);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_MODEL_CODE, (string)($result->modelCode ?? ''));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_DONE);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_DURATION_MS, $durationMs);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
            $nodeRun->save();

            $ledger->finishWork($nodeWorklogId, max(1, (int)ceil($durationMs / 60000)), 'done');
            $ledger->track('flow_node_done', [
                'project_id' => $flowProjectId,
                'ref_type' => AgentLedgerService::REF_NODE_RUN,
                'ref_id' => (int)$nodeRun->getId(),
                'actor_role_id' => (int)$role->getId(),
                'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                'summary' => '流程节点完成：' . $nodeKey,
                'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey, 'duration_ms' => $durationMs],
            ]);

            $emit('node_done', [
                'node_key' => $nodeKey,
                'node_run_id' => (int)$nodeRun->getId(),
                'output' => mb_substr($output, 0, 2000),
            ]);

            // 交付物台账：节点产出自动登记（同项目+同节点+同名 → 更新并升版本）；
            // 登记干净产出物（剔除末尾交接背景块，交接信息属流程元数据）
            try {
                $nodeLabel = trim((string)($node['label'] ?? ''));
                $deliverableContent = (string)($packages[$nodeKey]['deliverable'] ?? '');
                ObjectManager::getInstance(DeliverableService::class)->registerFromNode(
                    $flowProjectId,
                    (int)$run->getId(),
                    $nodeKey,
                    $nodeLabel !== '' ? $nodeLabel : $nodeKey,
                    $deliverableContent !== '' ? $deliverableContent : $output
                );
            } catch (\Throwable $e) {
                error_log('[Weline_Agent] deliverable register failed: ' . $e->getMessage());
            }
        }

        // 汇总结果：最后一个有输出的节点 + 全部节点输出映射
        $finalOutput = '';
        foreach (array_reverse($order) as $nodeKey) {
            if (isset($outputs[$nodeKey]) && $outputs[$nodeKey] !== '') {
                $finalOutput = $outputs[$nodeKey];
                break;
            }
        }

        $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_DONE);
        $run->setData(AgentFlowRun::schema_fields_RESULT_JSON, json_encode([
            'output' => $finalOutput,
            'node_outputs' => $outputs,
            'node_run_ids' => $nodeRunIds,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
        $run->save();

        $emit('flow_done', ['run_id' => (int)$run->getId()]);
        return $run;
    }

    /**
     * 执行子流程节点：同步跑完引用流程，输出回写 $outputs[$nodeKey]。
     * 返回非 null 表示整个 run 已置失败并需立即返回；null 表示节点成功。
     *
     * @param array<string,mixed> $node
     * @param array<int,array<string,mixed>> $edges
     * @param array<string,string> $outputs 引用传递，成功时写入节点输出
     * @param list<int> $flowStack
     * @param callable(string,array):void $emit
     */
    private function runSubFlowNode(
        AgentFlowRun $run,
        AgentFlow $flow,
        AgentFlowNodeRun $nodeRun,
        array $node,
        string $nodeKey,
        array $edges,
        array &$outputs,
        array &$packages,
        string $inputText,
        array $flowStack,
        callable $emit,
        array $runCtx = [],
        array $order = [],
        ?callable $heartbeat = null
    ): ?AgentFlowRun {
        $flowProjectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
        $subFlowId = (int)($node['flow_id'] ?? 0);
        $supervisorRoleId = (int)($node['role_id'] ?? 0);
        $ledger = ObjectManager::getInstance(AgentLedgerService::class);
        $fail = static function (string $error) use ($run, $nodeRun, $nodeKey, $emit, $ledger, $flowProjectId, $supervisorRoleId): AgentFlowRun {
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
            $nodeRun->save();
            $emit('node_error', ['node_key' => $nodeKey, 'error' => $error]);
            $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
            $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
            $run->save();
            return $run;
        };

        // 深度/循环护栏
        if (count($flowStack) >= self::MAX_SUBFLOW_DEPTH) {
            return $fail('子流程嵌套过深（上限 ' . (self::MAX_SUBFLOW_DEPTH - 1) . ' 层）');
        }
        if (in_array($subFlowId, $flowStack, true)) {
            return $fail('子流程循环引用：' . $subFlowId);
        }

        $subFlow = clone ObjectManager::getInstance(AgentFlow::class);
        $subFlow->clearData()->load($subFlowId)->fetch();
        if (!$subFlow->getId()) {
            return $fail('子流程不存在：' . $subFlowId);
        }
        if ($subFlow->getData(AgentFlow::schema_fields_STATUS) === AgentFlow::STATUS_DISABLED) {
            return $fail('子流程已停用：' . $subFlowId);
        }
        $subName = (string)$subFlow->getData(AgentFlow::schema_fields_NAME);

        $nodeRun->setData(AgentFlowNodeRun::schema_fields_ROLE_ID, $supervisorRoleId > 0 ? $supervisorRoleId : null);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_AGENT_CODE, '');
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_PROMPT_OVERRIDE, 'subflow:' . $subFlowId);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_RUNNING);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_STARTED_TIME, time());
        $nodeRun->save();

        $emit('node_start', [
            'node_key' => $nodeKey,
            'node_run_id' => (int)$nodeRun->getId(),
            'role_id' => $supervisorRoleId,
            'role_name' => '子流程：' . $subName,
        ]);

        $nodeWorklogId = $ledger->beginWork([
            'project_id' => $flowProjectId,
            'ref_type' => AgentLedgerService::REF_NODE_RUN,
            'ref_id' => (int)$nodeRun->getId(),
            'role_id' => $supervisorRoleId,
            'agent_code' => 'subflow:' . $subFlowId,
        ]);
        $ledger->track('flow_node_start', [
            'project_id' => $flowProjectId,
            'ref_type' => AgentLedgerService::REF_NODE_RUN,
            'ref_id' => (int)$nodeRun->getId(),
            'actor_role_id' => $supervisorRoleId,
            'actor_agent_code' => 'subflow:' . $subFlowId,
            'summary' => '子流程节点开始：' . $nodeKey . ' → ' . $subName,
            'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey, 'sub_flow_id' => $subFlowId],
        ]);

        $chain = $this->upstreamChain($edges, $nodeKey, $order, $outputs);
        $nodeInput = $this->buildNodeInput($inputText, $chain, $outputs, $packages, $node, $runCtx);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_INPUT_SUMMARY, mb_substr($nodeInput, 0, 2000));
        $nodeRun->save();

        // 子运行记录：独立 AgentFlowRun，便于在运行历史里追溯
        $childRun = clone ObjectManager::getInstance(AgentFlowRun::class);
        $childRun->clearData();
        $childRun->setData(AgentFlowRun::schema_fields_FLOW_ID, $subFlowId);
        $childRun->setData(AgentFlowRun::schema_fields_FLOW_VERSION, (int)$subFlow->getData(AgentFlow::schema_fields_VERSION));
        $childRun->setData(AgentFlowRun::schema_fields_PROJECT_ID, $flowProjectId);
        $childRun->setData(AgentFlowRun::schema_fields_TASK_ID, (int)$run->getData(AgentFlowRun::schema_fields_TASK_ID));
        $childRun->setData(AgentFlowRun::schema_fields_INPUT_TEXT, $nodeInput);
        $childRun->save();

        // 子流程事件统一归并到父节点名下（node_key=父节点），类型加 sub_ 前缀
        $childEmit = static function (string $type, array $data = []) use ($emit, $nodeKey): void {
            $emit('sub_' . $type, ['node_key' => $nodeKey] + $data);
        };

        $startedAt = microtime(true);
        $childRun = $this->run($childRun, $subFlow, $childEmit, $flowStack, $heartbeat);
        $durationMs = (int)round((microtime(true) - $startedAt) * 1000);

        $childStatus = (string)$childRun->getData(AgentFlowRun::schema_fields_STATUS);
        if ($childStatus !== AgentFlowRun::STATUS_DONE) {
            $err = '子流程执行失败：' . $subName;
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_DURATION_MS, $durationMs);
            $ledger->finishWork($nodeWorklogId, max(1, (int)ceil($durationMs / 60000)), 'failed', $err);
            $ledger->track('flow_node_failed', [
                'project_id' => $flowProjectId,
                'ref_type' => AgentLedgerService::REF_NODE_RUN,
                'ref_id' => (int)$nodeRun->getId(),
                'actor_role_id' => $supervisorRoleId,
                'actor_agent_code' => 'subflow:' . $subFlowId,
                'summary' => '子流程节点失败：' . $nodeKey . ' → ' . $subName,
                'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey, 'sub_flow_id' => $subFlowId, 'child_run_id' => (int)$childRun->getId()],
            ]);
            return $fail($err);
        }

        $resultJson = json_decode((string)$childRun->getData(AgentFlowRun::schema_fields_RESULT_JSON), true);
        $output = is_array($resultJson) ? (string)($resultJson['output'] ?? '') : '';
        if ($output === '' && is_array($resultJson['node_outputs'] ?? null)) {
            $output = (string)(end($resultJson['node_outputs']) ?: '');
        }
        $outputs[$nodeKey] = $output;
        $packages[$nodeKey] = $this->splitNodeOutput($output) + [
            'role_name' => '子流程：' . $subName,
            'label' => trim((string)($node['label'] ?? '')),
        ];

        $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $output);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_MODEL_CODE, 'subflow:' . $subFlowId);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_DONE);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_DURATION_MS, $durationMs);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
        $nodeRun->save();

        $ledger->finishWork($nodeWorklogId, max(1, (int)ceil($durationMs / 60000)), 'done');
        $ledger->track('flow_node_done', [
            'project_id' => $flowProjectId,
            'ref_type' => AgentLedgerService::REF_NODE_RUN,
            'ref_id' => (int)$nodeRun->getId(),
            'actor_role_id' => $supervisorRoleId,
            'actor_agent_code' => 'subflow:' . $subFlowId,
            'summary' => '子流程节点完成：' . $nodeKey . ' → ' . $subName,
            'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey, 'sub_flow_id' => $subFlowId, 'child_run_id' => (int)$childRun->getId(), 'duration_ms' => $durationMs],
        ]);

        $emit('node_done', [
            'node_key' => $nodeKey,
            'node_run_id' => (int)$nodeRun->getId(),
            'output' => mb_substr($output, 0, 2000),
        ]);
        return null;
    }

    /** Kahn 拓扑排序；环/孤立节点按出现顺序兜底 */
    private function topoSort(array $nodes, array $edges): array
    {
        $keys = [];
        foreach ($nodes as $node) {
            $key = (string)($node['node_key'] ?? '');
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));

        $inDegree = array_fill_keys($keys, 0);
        $adj = [];
        foreach ($edges as $edge) {
            $from = (string)($edge['from_node_key'] ?? '');
            $to = (string)($edge['to_node_key'] ?? '');
            if ($from === '' || $to === '' || !isset($inDegree[$from]) || !isset($inDegree[$to])) {
                continue;
            }
            $adj[$from][] = $to;
            $inDegree[$to]++;
        }

        $queue = array_values(array_filter($keys, static fn(string $k): bool => ($inDegree[$k] ?? 0) === 0));
        $order = [];
        while ($queue !== []) {
            $key = array_shift($queue);
            $order[] = $key;
            foreach ($adj[$key] ?? [] as $next) {
                $inDegree[$next]--;
                if ($inDegree[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }
        // 环兜底：把未排序节点按原顺序追加
        foreach ($keys as $key) {
            if (!in_array($key, $order, true)) {
                $order[] = $key;
            }
        }
        return $order;
    }

    /** @return array<string,mixed>|null */
    private function findNode(array $nodes, string $nodeKey): ?array
    {
        foreach ($nodes as $node) {
            if ((string)($node['node_key'] ?? '') === $nodeKey) {
                return is_array($node) ? $node : null;
            }
        }
        return null;
    }

    private function resolveNodeRole(array $node): ?AgentRole
    {
        $roleId = (int)($node['role_id'] ?? 0);
        if ($roleId <= 0) {
            return null;
        }
        try {
            $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->load($roleId);
            if (!$role->getId() || $role->getData(AgentRole::schema_fields_STATUS) === AgentRole::STATUS_DISABLED) {
                return null;
            }
            return $role;
        } catch (\Throwable) {
            return null;
        }
    }

    private function createNodeRun(AgentFlowRun $run, AgentFlow $flow, array $node, string $nodeKey): AgentFlowNodeRun
    {
        // ObjectManager 返回共享实例：必须 clone + clearData 出独立对象，
        // 否则多节点会携带上一个节点的主键走 checkUpdateOrInsert 互相覆盖
        $nodeRun = clone ObjectManager::getInstance(AgentFlowNodeRun::class);
        $nodeRun->clearData();
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_RUN_ID, (int)$run->getId());
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_FLOW_ID, (int)$flow->getId());
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey);
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_PROMPT_OVERRIDE, (string)($node['prompt_override'] ?? ''));
        $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_PENDING);
        $nodeRun->save();
        return $nodeRun;
    }

    /** 流程运行绑定一个会话（复用项目/默认角色语义） */
    private function resolveRunSession(AgentFlowRun $run, array $nodes): ?AgentChatSession
    {
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $projectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            $firstRoleId = 0;
            foreach ($nodes as $node) {
                $firstRoleId = (int)($node['role_id'] ?? 0);
                if ($firstRoleId > 0) {
                    break;
                }
            }
            if ($firstRoleId <= 0) {
                return null;
            }
            $role = $this->resolveNodeRole(['role_id' => $firstRoleId]);
            if ($role === null) {
                return null;
            }
            $options = ['default_role_id' => (int)$role->getId()];
            if ($projectId > 0) {
                $options['project_id'] = $projectId;
            }
            return $sm->createSession(
                $role,
                AgentChatSession::CHANNEL_WEB,
                'flow_run_' . (int)$run->getId(),
                ['flow_run_id' => (int)$run->getId()],
                $options
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 上游交接链：当前节点的全部祖先（仅统计已有输出者）按拓扑序返回。
     * direct=直接前驱（in-edge 源）；间接祖先在节点输入中只给交接背景，
     * 控制上下文预算；祖先间资料由交接背景块承上启下串联。
     *
     * @param list<array<string,mixed>> $edges
     * @param list<string> $order
     * @param array<string,string> $outputs
     * @return list<array{key:string,direct:bool}>
     */
    private function upstreamChain(array $edges, string $nodeKey, array $order, array $outputs): array
    {
        $parents = [];
        $direct = [];
        foreach ($edges as $edge) {
            $from = (string)($edge['from_node_key'] ?? '');
            $to = (string)($edge['to_node_key'] ?? '');
            if ($from === '' || $to === '') {
                continue;
            }
            $parents[$to][] = $from;
            if ($to === $nodeKey) {
                $direct[$from] = true;
            }
        }

        // 反向 BFS 收集祖先（防环：visited 去重 + 不回溯自身）
        $ancestors = [];
        $stack = $parents[$nodeKey] ?? [];
        while ($stack !== []) {
            $key = (string)array_pop($stack);
            if ($key === '' || $key === $nodeKey || isset($ancestors[$key])) {
                continue;
            }
            $ancestors[$key] = true;
            foreach ($parents[$key] ?? [] as $p) {
                $stack[] = $p;
            }
        }

        // 只保留已有输出的祖先，按拓扑序排列（越靠前 = 越早的工作环）
        $pos = array_flip($order);
        $keys = array_keys($ancestors);
        usort($keys, static fn(string $a, string $b): int => ($pos[$a] ?? PHP_INT_MAX) <=> ($pos[$b] ?? PHP_INT_MAX));

        $chain = [];
        foreach ($keys as $key) {
            if (!isset($outputs[$key])) {
                continue;
            }
            $chain[] = ['key' => $key, 'direct' => isset($direct[$key])];
        }
        return $chain;
    }

    /**
     * 节点输入四段式（承上启下）：
     * 1. 【最高指示·总背景（不可修改）】流程/项目背景 + 原始需求原文；
     * 2. 【上游交接链】全部祖先按拓扑序：交接背景 + 产出物（★=直接上游，额度更高）；
     * 3. 【本节点任务】先理解→承上启下→末尾输出【交接背景】四段块；
     * 4. 【输出契约】节点自定义产出格式。
     *
     * @param list<array{key:string,direct:bool}> $chain
     * @param array<string,string> $outputs
     * @param array<string,array{deliverable?:string,handoff?:string,role_name?:string,label?:string}> $packages
     * @param array<string,mixed> $node
     * @param array<string,mixed> $runCtx
     */
    private function buildNodeInput(string $original, array $chain, array $outputs, array $packages, array $node, array $runCtx): string
    {
        $position = (int)($runCtx['position'] ?? 0);
        $total = (int)($runCtx['total'] ?? 0);
        $nodeKey = (string)($runCtx['node_key'] ?? ($node['node_key'] ?? ''));

        // 1. 最高指示·总背景（不可修改）：任何节点不得改写这段前提
        $bgLines = ['【最高指示·总背景（不可修改）】'];
        $projectName = trim((string)($runCtx['project_name'] ?? ''));
        $flowName = trim((string)($runCtx['flow_name'] ?? ''));
        $flowDesc = trim((string)($runCtx['flow_desc'] ?? ''));
        if ($projectName !== '') {
            $bgLines[] = "项目：{$projectName}";
        }
        if ($flowName !== '') {
            $bgLines[] = '流程：' . $flowName . ($flowDesc !== '' ? ' —— ' . $flowDesc : '');
        }
        $bgLines[] = (string)$original;
        $parts = [implode("\n", $bgLines)];

        // 2. 上游交接链（承上启下）：祖先节点的交接背景+产出物
        if ($chain !== []) {
            $lines = ['【上游交接链】（承上启下 · 共 ' . count($chain) . ' 环，按执行顺序；★=直接上游）'];
            $budget = self::UPSTREAM_TOTAL_LIMIT;
            $skipped = 0;
            foreach ($chain as $item) {
                $key = (string)($item['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $direct = !empty($item['direct']);
                $pkg = $packages[$key] ?? null;
                if (is_array($pkg)) {
                    $handoff = mb_substr((string)($pkg['handoff'] ?? ''), 0, $direct ? self::HANDOFF_LIMIT_DIRECT : self::INDIRECT_HANDOFF_LIMIT);
                    $deliverable = mb_substr((string)($pkg['deliverable'] ?? ''), 0, $direct ? self::UPSTREAM_SUMMARY_LIMIT : self::INDIRECT_OUTPUT_LIMIT);
                } else {
                    // 兼容缺 package 的上游（理论上不会发生）：退回原始输出截断
                    $handoff = '';
                    $deliverable = mb_substr((string)($outputs[$key] ?? ''), 0, $direct ? self::UPSTREAM_SUMMARY_LIMIT : self::INDIRECT_OUTPUT_LIMIT);
                }
                $label = is_array($pkg) ? trim((string)($pkg['label'] ?? '')) : '';
                $roleName = is_array($pkg) ? trim((string)($pkg['role_name'] ?? '')) : '';
                $head = '■ ' . $key . ($direct ? ' ★' : '')
                    . ($label !== '' ? '「' . $label . '」' : '')
                    . ($roleName !== '' ? ' · ' . $roleName : '');
                $cost = mb_strlen($head) + mb_strlen($handoff) + mb_strlen($deliverable) + 60;
                // 预算只约束间接祖先；直接上游是本节点主输入，始终保留
                if (!$direct && $cost > $budget) {
                    $skipped++;
                    continue;
                }
                $budget -= max(0, $cost);
                $lines[] = $head;
                if ($handoff !== '') {
                    $lines[] = '  交接背景：' . $handoff;
                }
                $lines[] = '  产出物：' . ($deliverable !== '' ? $deliverable : '（本节点无文字产出）');
            }
            if ($skipped > 0) {
                $lines[] = '…（更早上游 ' . $skipped . ' 环已按预算省略，完整过程见会话历史）';
            }
            $parts[] = implode("\n", $lines);
        }

        // 3. 本节点任务（承上启下工作准则）
        $parts[] = "【本节点任务】你是流程第 {$position}/{$total} 环（{$nodeKey}）。"
            . "请先理解【最高指示·总背景】与上游交接链，再结合你的角色职责与技能完成本环工作：\n"
            . "1. 需求分析：明确本节点在总背景中的位置与要交付的产出；\n"
            . "2. 承上启下：严格基于上游产出物工作，【最高指示·总背景】不可修改、不可遗漏；\n"
            . "3. 交接输出：在回复末尾输出【交接背景】块供下游节点直接消费，固定四段——需求理解 / 已完成工作与产出物清单 / 关键结论与数据 / 遗留事项与风险。";

        // 4. 输出契约
        $contract = trim((string)($node['output_contract'] ?? ''));
        if ($contract !== '') {
            $parts[] = "【输出契约】\n" . $contract;
        }

        return implode("\n\n", $parts);
    }

    /**
     * 节点输出拆分：约定末尾【交接背景】块（兼容 markdown 标题/加粗/序号写法）为交接信息，
     * 其余为产出物 deliverable；无交接块时 deliverable=全文、handoff=''。
     * 标记必须独立成行（行首允许 markdown 装饰），正文中途提及【交接背景】不误切；
     * 契约要求块在末尾，故取最后一个标记行。
     *
     * @return array{deliverable:string,handoff:string}
     */
    private function splitNodeOutput(string $output): array
    {
        $deliverable = $output;
        $handoff = '';
        $cutPos = null;
        $pos = 0;
        $len = strlen($output);
        while ($pos < $len) {
            $nl = strpos($output, "\n", $pos);
            $lineEnd = $nl === false ? $len : $nl;
            if ($this->isHandoffMarkerLine(substr($output, $pos, $lineEnd - $pos))) {
                $cutPos = $pos;
            }
            $pos = $lineEnd + 1;
        }
        if ($cutPos !== null) {
            $handoff = trim((string)substr($output, $cutPos));
            $deliverable = trim((string)substr($output, 0, $cutPos));
        }
        return ['deliverable' => $deliverable, 'handoff' => $handoff];
    }

    /** 标记行判定：剥掉行首 markdown 装饰（#/引用/列表/加粗/序号）后以交接标记开头 */
    private function isHandoffMarkerLine(string $line): bool
    {
        $s = trim($line);
        $s = (string)preg_replace('/^(?:[#>\-–—*\s]+|[0-9０-９]+[、.．]\s*|[一二三四五六七八九十]+[、.．]\s*)+/u', '', $s);
        $s = ltrim($s);
        return str_starts_with($s, '【交接背景】')
            || preg_match('/^交接背景[\s\*_\]】：:]*$/u', $s) === 1;
    }

    /** 项目名（总背景资料之一；查不到返回 ''） */
    private function resolveProjectName(int $projectId): string
    {
        if ($projectId <= 0) {
            return '';
        }
        try {
            $prototype = ObjectManager::getInstance(AgentProject::class);
            $project = clone $prototype;
            $project->load($projectId);
            return $project->getId() ? trim((string)$project->getData(AgentProject::schema_fields_NAME)) : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
