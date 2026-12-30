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
use Weline\Framework\Runtime\SchedulerSystem;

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
    /**
     * 迭代耗尽自动续跑上限（2026-12-05 流程韧性立法）：iteration_cap 不是失败而是
     * 断点——同会话历史保留全部已完成工作，续跑追加一份新预算窗口（等效 ×3）。
     * 续跑耗尽后不再整节点重试：同参重跑数学上必再耗尽，纯白烧（BUG-216 立法精神延续）。
     */
    private const NODE_CONTINUE_MAX = 2;

    public function __construct(
        private readonly ?AgentEngine $engine = null,
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?AgentRole $roleModel = null,
    ) {}

    /**
     * 失败翻牌钩子（2026-12-05 流程韧性）：run 终败落库后调用——牵头人流程巡检行
     * 提前到期+unchanged 置阈值，下一轮 cron（≤5min）必带证据深检。失败即时汇报
     * 不依赖「3×间隔无变化」的慢速累积。异常静默：巡检信号是增强链路，绝不阻断终态落库。
     */
    private function expeditePatrolOnFailure(AgentFlowRun $run): void
    {
        try {
            $flowId = (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID);
            if ($flowId > 0) {
                ObjectManager::getInstance(PatrolService::class)->expediteFlowPatrol($flowId);
            }
        } catch (\Throwable) {
        }
    }

    /** 运行级执行模式覆盖（2026-12-11）：流程页 UI 的模式徽标随启动请求传入
     *  「server|detached」，优先于进程环境变量——否则页面开关只是显示、不生效。
     *  空=不覆盖，沿用 AGENT_DETACHED_NODE 语义。 */
    private ?string $execModeOverride = null;

    /** @param string|'' $mode 'server' 强制服务器执行；'detached' 强制脱壳；'' 清除覆盖 */
    public function setExecModeOverride(string $mode): void
    {
        $mode = strtolower(trim($mode));
        $this->execModeOverride = in_array($mode, ['server', 'detached'], true) ? $mode : null;
    }

    /** 脱壳节点执行开关（2026-12-11 起默认脱壳，用户指定）：显式 AGENT_DETACHED_NODE=0
     *  关闭；=1 或 var/detached-node.enabled 文件存在时强制开启；未配置时默认开启。
     *  默认开启是安全的：无 worker 认领时 DetachedNodeExecutor 宽限期后回退服务器执行。 */
    private function detachedNodeEnabled(): bool
    {
        // UI 传参优先：流程页「⚡脱壳 / ☁服务器」徽标必须真正决定本次运行的执行位置
        if ($this->execModeOverride !== null) {
            return $this->execModeOverride === 'detached';
        }
        $raw = strtolower(trim((string)getenv('AGENT_DETACHED_NODE')));
        if (in_array($raw, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }
        // 默认脱壳（2026-12-11 用户指定）：无 worker 认领时由 DetachedNodeExecutor 宽限期后回退服务器执行。
        return true;
    }

    /** 脱壳回合渠道前缀（默认空）：并行会话/多运行同机验收时用唯一前缀隔离回合，
     *  避免不同运行的消费者在同一个 flow-node-* 渠道上互相认领/互相收口。
     *  运行器可能被重启/续跑成不带环境变量的新进程，故支持 var/detached-channel-prefix 落盘。 */
    private function detachedChannelPrefix(): string
    {
        $env = trim((string)getenv('AGENT_DETACHED_CHANNEL_PREFIX'));
        if ($env !== '') {
            return $env;
        }
        $file = (defined('BP') ? rtrim((string)BP, '/') . '/' : '') . 'var/detached-channel-prefix';
        return is_file($file) ? trim((string)file_get_contents($file)) : '';
    }

    /**
     * BUG-289 机器会话生命周期闭环：run 终态（done/failed/cancelled）后归档运行会话。
     * 归档≠丢弃——流程会话抽屉/inspect 面板的读路径（node-sessions 按消息 meta_json
     * 关联）不看会话 status，归档视图亦可查；用户在会话里继续发消息经 resolveSession
     * 自动复活（BUG-290 立法）。active 池保持「活物」语义，归档 90 天后 GC 物理清理。
     * 归档失败不阻断 run 返回。
     */
    private function archiveRunSession(?AgentChatSession $session): void
    {
        if ($session === null || !(int)$session->getId()) {
            return;
        }
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $fresh = $sm->getSession((int)$session->getId());
            if ($fresh !== null
                && (string)$fresh->getData(AgentChatSession::schema_fields_STATUS) === AgentChatSession::STATUS_ACTIVE) {
                $sm->archiveSession($fresh);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 执行一个流程运行
     *
     * @param callable(string,array):void|null $onEvent 事件出口（node_start/node_chunk/node_done/node_error）
     * @param list<int> $flowStack 子流程递归栈（含当前 flow_id），防循环引用
     * @param array<string,AgentFlowNodeRun> $resumeNodeRuns BUG-81 复活重试 resume-in-place：
     *        node_key => 历史 node_run 行。done 节点跳过执行直接复用输出（零重复计费），
     *        running/pending 行重置后原行重跑（不重建行，工时/轨迹引用一致）。
     */
    public function run(AgentFlowRun $run, AgentFlow $flow, ?callable $onEvent = null, array $flowStack = [], ?callable $heartbeat = null, array $resumeNodeRuns = []): AgentFlowRun
    {
        $emit = static function (string $type, array $data = []) use ($onEvent): void {
            if (is_callable($onEvent)) {
                try {
                    $onEvent($type, $data);
                } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
                    // BUG-71：协作停止必须穿透——吞掉=取消失灵且节点/run 被误记 failed
                    throw $e;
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

        // BUG-81 resume-in-place：done 节点的输出/交接包预载为下游上下文，
        // 循环内跳过执行——复活重试不再重复燃烧已成交节点的 LLM 成本
        $resumeDoneKeys = [];
        foreach ($resumeNodeRuns as $key => $nr) {
            if (!$nr instanceof AgentFlowNodeRun || !$nr->getId()) {
                continue;
            }
            $nodeRunIds[$key] = (int)$nr->getId();
            if ((string)$nr->getData(AgentFlowNodeRun::schema_fields_STATUS) !== AgentFlowNodeRun::STATUS_DONE) {
                continue;
            }
            $out = (string)$nr->getData(AgentFlowNodeRun::schema_fields_OUTPUT);
            if ($out === '') {
                continue;
            }
            $outputs[$key] = $out;
            $packages[$key] = $this->splitNodeOutput($out) + ['role_name' => '', 'label' => ''];
            $resumeDoneKeys[$key] = true;
        }

        $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_RUNNING);
        if (!(int)$run->getData(AgentFlowRun::schema_fields_STARTED_TIME)) {
            $run->setData(AgentFlowRun::schema_fields_STARTED_TIME, time());
        }
        $run->save();

        // 总背景资料（每个节点共享，不可修改）：流程名/描述 + 项目名
        $flowName = trim((string)$flow->getData(AgentFlow::schema_fields_NAME));
        $flowDesc = trim((string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION));
        $projectName = $this->resolveProjectName((int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID));
        $totalNodes = count($order);

        // 流程运行绑定一个项目会话（project 隔离由 session.project_id 承载）
        $session = $this->resolveRunSession($run, $nodes);

        // BUG-71：协作停止清算。引擎内任一心跳/事件边界抛出停止异常时，
        // 节点级 catch 只关工时账本——run 与悬空节点行的终态化统一在这里做：
        // 取消语义记 CANCELLED（不记 FAILED），清算完毕原样上抛给
        // RuntimeTaskRunner 结算 stopped。取消≠失败，监控失败率才能真实。
        try {
        foreach ($order as $nodeKey) {
            $node = $this->findNode($nodes, $nodeKey);
            if ($node === null) {
                continue;
            }

            // BUG-81 resume：done 节点零成本跳过——输出已在预载包内，下游上下文无缝衔接
            if (isset($resumeDoneKeys[$nodeKey])) {
                $emit('node_done', [
                    'node_key' => $nodeKey,
                    'node_run_id' => (int)($resumeNodeRuns[$nodeKey]->getId() ?: 0),
                    'output' => mb_substr((string)($outputs[$nodeKey] ?? ''), 0, 2000),
                    'recovered' => true,
                ]);
                continue;
            }

            $nodeRun = $this->createNodeRun($run, $flow, $node, $nodeKey, $resumeNodeRuns[$nodeKey] ?? null);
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
                    // 子流程终态路径（失败/取消）全部在此收口归档——内部多出口不再逐点接入
                    $this->archiveRunSession($session);
                    return $subResult; // 子流程失败 → 整个 run 终止（与角色节点失败同语义）
                }
                continue;
            }

            $role = $this->resolveNodeRole($node);
            if ($role === null) {
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, 'role not found or disabled');
                $nodeRun->save();
                $emit('node_error', ['node_key' => $nodeKey, 'error' => 'role not found or disabled']);
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                $run->save();
                $this->expeditePatrolOnFailure($run);
                $this->archiveRunSession($session);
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

            // 节点 @资料 引用：解析为只读资料块，并把 file 资料路径加入本节点只读白名单
            $flowProjectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            $materialRefsText = implode("\n", array_filter([
                (string)($node['prompt_override'] ?? ''),
                (string)($node['output_contract'] ?? ''),
                implode(' ', array_map('strval', is_array($node['material_refs'] ?? null) ? $node['material_refs'] : [])),
            ]));
            $materialContext = '';
            $materialReadPaths = [];
            if ($materialRefsText !== '') {
                try {
                    $materialService = ObjectManager::getInstance(MaterialService::class);
                    $materialContext = $materialService->buildMentionContext($flowProjectId, $materialRefsText);
                    $materialReadPaths = $materialService->externalReadPathsFromText($flowProjectId, $materialRefsText);
                    if ($materialContext !== '') {
                        $node['material_context'] = $materialContext;
                    }
                } catch (\Throwable) {
                }
            }

            $chain = $this->upstreamChain($edges, $nodeKey, $order, $outputs);
            $nodeInput = $this->buildNodeInput($inputText, $chain, $outputs, $packages, $node, $runCtx);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_INPUT_SUMMARY, mb_substr($nodeInput, 0, 2000));
            $nodeRun->save();

            // 脱壳节点执行（2026-12-10，默认关）：节点交给客户端 worker，
            // 服务端只等待并回写；AGENT_DETACHED_NODE=1 才启用（服务器模式行为不变）。
            // 节点级 pin_server=1 强制服务器路径（run211 实证：worker 回合缺 cap 续跑/
            // 引擎级 failover/【节点阻塞】语义，叙述收尾+迭代耗尽后交付物假 done）。
            if ($this->detachedNodeEnabled() && empty($node['pin_server'])) {
                $exec = ObjectManager::getInstance(\Weline\Agent\Service\Detached\DetachedNodeExecutor::class);
                // 工具广告面与服务器模式同源：角色技能清单 → 权限过滤（canEverUse），
                // 否则 worker 里的模型不知道本角色能调 shell/http 等工具，节点必然空转。
                $detachedTools = [];
                try {
                    $skillManager = ObjectManager::getInstance(SkillPackageManager::class);
                    $permissionValidator = ObjectManager::getInstance(PermissionValidator::class);
                    $nodeSkillCodes = self::normalizeNodeSkillCodes($node);
                    if ($nodeSkillCodes !== []) {
                        $detachedTools = $skillManager->getToolsForCodes($nodeSkillCodes);
                    } else {
                        $detachedTools = $skillManager->getToolsForRole($role, []);
                    }
                    $detachedTools = array_values(array_filter(
                        $detachedTools,
                        static fn(array $t): bool => $permissionValidator->canEverUse((string)($t['name'] ?? ''), $role)
                    ));
                } catch (\Throwable) {
                    $detachedTools = [['name' => 'org.route']];
                }
                // 回合预算与工作区：与服务器模式同口径（节点 max_iterations、站柜/资料只读授权），
                // 否则 worker 侧要么迭代饿死，要么读不到站柜与 @资料 空转。
                $nodeMaxIterations = (int)($node['max_iterations'] ?? 0);
                // 系统提示词与服务器路径同源（2026-12-11 定罪修复）：裸 prompt_override 直发 worker
                // 会丢「无人值守·硬纪律/流程节点契约/职责边界/工具形态纪律」——模型按在场对话行事，
                // 输出执行思路等确认、自造脚本打转（run205-n1 实证）。override 本就会顶掉角色
                // system_prompt（节点纪律须写进节点 prompt_override 自身，不能只写角色层）。
                $detachedSystemPrompt = (string)($node['prompt_override'] ?? '');
                try {
                    $detachedPromptOpts = [
                        'system_prompt_override' => (string)($node['prompt_override'] ?? ''),
                        'flow_node' => [
                            'position' => $position,
                            'total' => $totalNodes,
                            'node_key' => $nodeKey,
                        ],
                        'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                        'unattended' => true,
                    ];
                    // 与工具面同源：节点非空 skill_codes=replace，空则 ContextBuilder 回退角色技能广告
                    if ($nodeSkillCodes !== []) {
                        $detachedPromptOpts['skill_codes'] = $nodeSkillCodes;
                    }
                    $detachedSystemPrompt = ObjectManager::getInstance(ContextBuilder::class)->buildSystemPrompt($role, $detachedPromptOpts);
                } catch (\Throwable) {
                }
                $detachedContext = [
                    'system_prompt' => $detachedSystemPrompt,
                    'messages' => [['role' => 'user', 'content' => $nodeInput]],
                    'tools' => $detachedTools,
                    'limits' => [
                        'max_steps' => $nodeMaxIterations > 0 ? max(1, min(50, $nodeMaxIterations)) : 30,
                        // 工具调用参数常含整份文件正文（spec.json/脚本），2000 会截断成非法 JSON；
                        // 推理模型思考链先烧预算——4096 时 tool_call 段被截断成纯叙述旁白
                        // （run209/210 双实证：节点 done 输出全是「我将做X」零执行），8192 起步。
                        'max_tokens' => max(256, (int)($node['max_tokens'] ?? 0) ?: 8192),
                    ],
                ];
                $detachedWorkspace = $this->resolveNodeWorkspace(
                    (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                    $session,
                    $materialReadPaths
                );
                if ($detachedWorkspace !== null) {
                    $detachedContext['workspace'] = $detachedWorkspace;
                }
                $enq = $exec->enqueue($nodeRun, $this->detachedChannelPrefix() . 'flow-node-' . $nodeKey, $detachedContext, ['session_id' => (int)$session->getId(), 'role_id' => (int)$role->getId()]);
                $emit('node_detached', ['node_key' => $nodeKey, 'turn_id' => $enq['turn_id'], 'tools' => count($detachedTools)]);
                // 节点回合上限可配：视频渲染/社媒发布是长回合，默认 30 分钟可能误杀；
                // runner 心跳在等待期持续保活，不会因等待被判死。
                $detachedTimeout = (int)(getenv('AGENT_DETACHED_NODE_TIMEOUT') ?: 0) ?: 7200;
                $det = $exec->awaitAndWriteback($nodeRun, $enq['turn_id'], $detachedTimeout, is_callable($heartbeat) ? $heartbeat : null);
                if ($det['status'] === 'done') {
                    $detOutput = (string)$det['output'];
                    $workResult = $this->parseWorkResult($detOutput);
                    $workResultMissing = $workResult === null;
                    if ($workResultMissing) {
                        $workResult = $this->inferBlockedWorkResult($detOutput);
                    }
                    if ($workResult !== null && ($workResult['status'] ?? '') !== 'done') {
                        $wrStatus = (string)($workResult['status'] ?? 'missing');
                        $wrReason = trim((string)($workResult['reason'] ?? ''));
                        if ($wrReason === '') {
                            $wrReason = $workResultMissing ? '缺少 [[WORK_RESULT]] 完成标记' : '未提供原因';
                        }
                        $wrMsg = '工作未完成(' . $wrStatus . '): ' . $wrReason;
                        $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $detOutput);
                        $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                        $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, mb_substr($wrMsg, 0, 2000));
                        $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
                        $nodeRun->save();
                        $emit('node_error', ['node_key' => $nodeKey, 'error' => $wrMsg, 'work_result' => $workResult]);
                        $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                        $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                        $run->save();
                        $this->expeditePatrolOnFailure($run);
                        $this->archiveRunSession($session);
                        return $run;
                    }
                    $outputs[$nodeKey] = $detOutput;
                    $emit('node_done', ['node_key' => $nodeKey, 'node_run_id' => (int)$nodeRun->getId(), 'output' => mb_substr($detOutput, 0, 2000)]);
                    continue;
                }
                if ($det['status'] === 'no_worker') {
                    // 宽限期内无 worker 认领：回合已作废，节点回退服务器执行（默认脱壳的安全网）。
                    $emit('node_detached_fallback', ['node_key' => $nodeKey, 'turn_id' => $enq['turn_id']]);
                } else {
                    $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                    $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                    $run->save();
                    $this->expeditePatrolOnFailure($run);
                    $this->archiveRunSession($session);
                    return $run;
                }
            }

            // BUG-293（2026-12-02 R176 副发现立案）：tool_calls_json 死列接线——
            // 列 schema/json_encode helper 存在但写入方从未实现，339 个历史 node_run
            // 全 NULL，失败节点「30 轮迭代究竟干了什么」的取证只能靠会话消息层考古
            // （R176 sess2698 解剖实证之痛）。经 on_event 包装器采集 tool_call（参数）
            // 与 tool_result（成败+结果预览）配对成取证账本：条目瘦身（args/result
            // 各钳 400 字符），总账 64KB 熔断截断——定位打转/空转/重复失败足够，
            // 全文仍在会话消息层可深挖。跨节点重试共用同一账本（重试语义=同节点继续干活）。
            $forensicLog = [];
            $forensicBytes = 0;
            $FORENSIC_CAP_BYTES = 65536;
            $forensicArgsByCallId = [];
            $turnOpts = [
                'session_id' => (int)$session->getId(),
                'usage_ref' => ['type' => 'node_run', 'id' => (int)$nodeRun->getId()],
                'message_meta' => [
                    'role_id' => (int)$role->getId(),
                    'agent_code' => (string)($node['agent_code'] ?? ''),
                    'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
                    'meta_json' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey],
                ],
                'on_event' => static function (string $type, array $data = []) use ($emit, $nodeKey, &$forensicLog, &$forensicBytes, &$forensicArgsByCallId, $FORENSIC_CAP_BYTES): void {
                    $emit('node_' . $type, ['node_key' => $nodeKey] + $data);
                    if ($type === 'tool_call') {
                        $cid = (string)($data['tool_call_id'] ?? '');
                        $args = (string)($data['arguments'] ?? '');
                        $forensicArgsByCallId[$cid !== '' ? $cid : ('n' . count($forensicArgsByCallId))] = [
                            'skill' => (string)($data['skill_code'] ?? ''),
                            'args' => mb_substr($args, 0, 400),
                        ];
                        return;
                    }
                    if ($type === 'tool_result') {
                        if ($forensicBytes >= $FORENSIC_CAP_BYTES) {
                            return; // 熔断截断——账本只为定位形态，全文在会话消息层
                        }
                        $cid = (string)($data['tool_call_id'] ?? '');
                        $known = $forensicArgsByCallId[$cid] ?? null;
                        $resultPreview = '';
                        if (!empty($data['success'])) {
                            $raw = $data['result'] ?? '';
                            $resultPreview = mb_substr(is_string($raw) ? $raw : (string)json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 400);
                        }
                        $entry = [
                            'tool' => (string)($data['skill_code'] ?? ($known['skill'] ?? '')),
                            'args' => (string)($known['args'] ?? ''),
                            'ok' => !empty($data['success']),
                        ];
                        if (!empty($data['success'])) {
                            $entry['result'] = $resultPreview;
                        } else {
                            $entry['error'] = mb_substr((string)($data['error'] ?? ''), 0, 400);
                        }
                        $forensicLog[] = $entry;
                        $forensicBytes += strlen((string)json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    }
                },
                // 流程节点契约：系统提示词注入「最高指示不可改/交接背景输出」工作准则
                'flow_node' => [
                    'position' => $position,
                    'total' => $totalNodes,
                    'node_key' => $nodeKey,
                ],
                // 文件锁/心跳：节点归属（flow_id+node_key）与 runner 租约续约透传给引擎
                'flow_id' => (int)$flow->getId(),
                // 事件总线归因扩展：llm.retry/llm.failover 等轨迹可按 node_key 反查到本节点
                'bus_ctx_extra' => [
                    'node_key' => $nodeKey,
                    'node_run_id' => (int)$nodeRun->getId(),
                    'flow_run_id' => (int)$run->getId(),
                ],
            ];
            if (is_callable($heartbeat)) {
                $turnOpts['heartbeat'] = $heartbeat;
            }
            $nodeModel = trim((string)($node['model_code'] ?? ''));
            if ($nodeModel !== '') {
                $turnOpts['model_code'] = $nodeModel;
            }
            $nodeSkillCodes = self::normalizeNodeSkillCodes($node);
            if ($nodeSkillCodes !== []) {
                // 节点显式配置技能 = 覆盖角色默认清单（流程内给角色配技能）
                $turnOpts['skill_codes'] = $nodeSkillCodes;
                $turnOpts['skill_codes_mode'] = 'replace';
            }
            $override = trim((string)($node['prompt_override'] ?? ''));
            if ($override !== '') {
                $turnOpts['system_prompt_override'] = $override;
            }
            $projectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            if ($projectId > 0) {
                $turnOpts['project_id'] = $projectId;
            }
            // 站点柜只读授权 + 工作区（与脱壳分支共享同一份构造，两条执行体语义一致）。
            $workspace = $this->resolveNodeWorkspace($projectId, $session, $materialReadPaths);
            if ($workspace !== null) {
                $turnOpts['workspace'] = $workspace;
            }
            // 流程运行无人值守：免工具审批，避免 requires_confirmation 技能空等超时；
            // 节点工作回合工具迭代放宽（承上启下契约下多步取证/产出常态化）
            $turnOpts['auto_approve_tools'] = true;
            // 无人值守硬纪律：流程节点没有任何用户在对话另一端——模型若输出
            // 「是否按这个思路开始执行？」等确认问句，永远得不到回答，节点原地
            // 停滞（run90 n5/n6 实测：只产执行思路就 done，草稿/日报未落盘）。
            // 注入 unattended → ContextBuilder 附「无人值守回合·硬纪律」，强制直接执行。
            $turnOpts['unattended'] = true;
            // 生产型节点（ffmpeg 多片段合成等）探测+执行+验证刚需 20+ 迭代——
            // RUN#59 实测 15 上限致视频岗反复饿死（字体探测 6 次+合成 6 次+验证即爆）
            // 节点级可覆盖（graph 节点 max_iterations）：发布节点渠道多、需批量取证，
            // 统一 30 会饿死；上限仍由 AgentEngine 收敛（≤50）。
            $nodeMaxIterations = (int)($node['max_iterations'] ?? 0);
            $turnOpts['max_iterations'] = $nodeMaxIterations > 0
                ? max(1, min(50, $nodeMaxIterations))
                : 30;

            $engine = $this->engine ?? ObjectManager::getInstance(AgentEngine::class);
            $startedAt = microtime(true);
            // 节点级自我重试（对标 Claude Code 重试内核）：LLM 内部已有 TurnResilienceService
            // 分类重试 3 次，但整个节点回合失败（工具异常/迭代耗尽/渠道中断等上层错误）
            // 此前直接标 failed 终止整条流程。此处对「非永久性错误」最多 3 次尝试（含首试），
            // 间隔 2s→4s ±25% 抖动；永久性错误（auth/invalid/上下文溢出）立即失败不浪费重试。
            $maxNodeAttempts = 3;
            $result = null;
            $lastError = '';
            $resilience = null;
            try {
                $resilience = ObjectManager::getInstance(TurnResilienceService::class);
            } catch (\Throwable) {
            }
            $emptyStreak = 0;
            for ($nodeAttempt = 1; $nodeAttempt <= $maxNodeAttempts; $nodeAttempt++) {
                // 续跑计数随每次整节点尝试归零（cap 续跑属于本回合的预算窗口延续）
                $continueCount = 0;
                try {
                    $result = $engine->execute($nodeInput, $role, $session, null, $turnOpts);
                } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $nodeEx) {
                    // BUG-71：协作停止立即穿透——绝不进重试（cancelled 永不成功，白烧两轮 LLM），
                    // 节点/run 结算统一交给外层 stop 清算块置 CANCELLED。
                    // 停止类别归因（2026-12-03 R217）：kind 附进工作日志结算留痕，
                    // recovery（驱逐换代）与 cancel（用户/租约）可下钻判别。
                    $nodeStopKind = $nodeEx instanceof \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException
                        ? $nodeEx->kind
                        : 'cancel';
                    $ledger->finishWork($nodeWorklogId, null, 'cancelled', 'cooperative stop (' . $nodeStopKind . ')');
                    throw $nodeEx;
                } catch (\Throwable $nodeEx) {
                    // 引擎自身抛异常（理论上 execute 内部兜底返回 failure，这里是双保险）
                    $result = \Weline\Ai\Agent\AgentResult::failure('node exception: ' . $nodeEx->getMessage(), (string)($node['agent_code'] ?? ''));
                }
                // 迭代耗尽自动续跑（2026-12-05 流程韧性）：iteration_cap 本质是「单回合
                // 预算窗口烧完」而非任务失败——会话历史完整保留已做工作（BUG-132 部分成果
                // 实证视频岗 2.2M tokens 烧在产出途中），整节点重跑=同参白烧且大概率再耗尽
                // （BUG-216）。此处沿同一会话追加续跑回合：新预算窗口+断点续作指令，
                // 最多 NODE_CONTINUE_MAX 次。续跑中失败类别变为非 cap（渠道故障等）→
                // 立即出循环走下方既有分类重试；续跑全耗尽 → 终败，不进整节点重试。
                $isIterationCap = static function (string $err) use ($resilience): bool {
                    if ($err === '') {
                        return false;
                    }
                    // output_truncated 与 iteration_cap 同族断点语义（run#174-n5 立法）：
                    // 末轮输出预算烧干截断=预算几何问题而非任务失败，续跑追加预算窗口
                    // 与迭代耗尽同一处理面；签名直检先于 resilience 分类（classify 只认
                    // iteration cap 锚串，截断签名里嵌的 iteration_cap 字样只是搭车）
                    if (str_contains(strtolower($err), 'output_truncated')) {
                        return true;
                    }
                    if ($resilience !== null) {
                        try {
                            return $resilience->classify(new \RuntimeException($err)) === TurnResilienceService::ERR_ITERATION_CAP;
                        } catch (\Throwable) {
                        }
                    }
                    return str_contains(strtolower($err), 'maximum iteration') || str_contains(strtolower($err), 'iteration_cap');
                };
                while (!$result->success
                    && $continueCount < self::NODE_CONTINUE_MAX
                    && $session !== null
                    && $isIterationCap((string)$result->error)) {
                    $continueCount++;
                    $emit('node_continue', [
                        'node_key' => $nodeKey,
                        'seq' => $continueCount,
                        'max' => self::NODE_CONTINUE_MAX,
                        'budget' => (int)($turnOpts['max_iterations'] ?? 30),
                    ]);
                    $ledger->track('flow_node_continue', [
                        'project_id' => $flowProjectId,
                        'ref_type' => AgentLedgerService::REF_NODE_RUN,
                        'ref_id' => (int)$nodeRun->getId(),
                        'actor_role_id' => (int)$role->getId(),
                        'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                        'summary' => '节点迭代耗尽自动续跑 第' . $continueCount . '/' . self::NODE_CONTINUE_MAX . ' 次：' . $nodeKey,
                        'payload' => [
                            'flow_run_id' => (int)$run->getId(),
                            'node_key' => $nodeKey,
                            'node_run_id' => (int)$nodeRun->getId(),
                            'seq' => $continueCount,
                            'budget' => (int)($turnOpts['max_iterations'] ?? 30),
                        ],
                    ]);
                    // R347 漂移修复（run152-n5 假发布实证）：原续跑指令只说「继续」，
                    // 不重申任务——长会话/复读熔断噪音下模型漂移成「收到参考信息，
                    // 请告诉我任务」的离题回信，被 success 捕获 = 节点假完成。
                    // 续跑指令必须重述本节点任务与输出契约（任务身份不依赖会话考古）。
                    $contractHint = trim((string)($node['output_contract'] ?? '')) !== ''
                        ? trim((string)$node['output_contract'])
                        : FlowLintService::DEFAULT_OUTPUT_CONTRACT;
                    $continuePrompt = "【系统指令·断点续跑】上一回合工具迭代预算已耗尽，但你的工作并未失败——"
                        . "会话历史中完整保留了你已完成的全部工作与中间产物。"
                        . "请从上回合中断处继续推进：已完成的步骤禁止重做、已写入的产物文件禁止重写覆盖"
                        . "（可用只读方式核对现状），只补齐剩余步骤，然后按原输出契约交付。"
                        . "不要复述过程、不要重新规划，直接继续执行。\n\n"
                        . "【你的任务·重申】\n" . mb_substr($nodeInput, 0, 3000) . "\n\n"
                        . "【输出契约·重申】\n" . $contractHint . "\n\n"
                        . "【防漂移·硬】你的最终回复必须是上述任务的交付物本身（成果/链接/状态逐条列出），"
                        . "禁止以「收到参考信息/请告诉我任务/需要澄清」等元对话收尾——"
                        . "任务在本消息里完整给出，不存在「没有指令」的情况；"
                        . "确实无法完成时输出【节点阻塞】+原因，禁止用寒暄冒充交付。";
                    try {
                        $result = $engine->execute($continuePrompt, $role, $session, null, $turnOpts);
                    } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $contStopEx) {
                        // 协作停止穿透语义与首跑一致：绝不进续跑/重试
                        $ledger->finishWork($nodeWorklogId, null, 'cancelled', 'cooperative stop during continuation');
                        throw $contStopEx;
                    } catch (\Throwable $contEx) {
                        $result = \Weline\Ai\Agent\AgentResult::failure('node continuation exception: ' . $contEx->getMessage(), (string)($node['agent_code'] ?? ''));
                        break;
                    }
                }
                if ($result->success) {
                    // R347 离题回声拒收（run152-n5 假发布实证）：无人值守回合里模型
                    // 漂移成「收到参考信息/请告诉我任务/需要澄清」的元对话回声——
                    // 它 ①不是交付物 ②永远等不到回答（无人值守）。当 iteration cap
                    // 续跑后以这种回声「成功」收尾时，节点被记 done=假完成。
                    // 识别三特征（全无交付物结构）：无交接块、无文件路径/链接、
                    // 含反问/索指令句式——命中即转失败【不 break】，落下方重试分类
                    // 走整节点新回合重试，不污染下游与交付物台账。
                    if ($this->isMetaEchoOutput((string)$result->content)) {
                        $echoContent = (string)$result->content;
                        $result = \Weline\Ai\Agent\AgentResult::failure(
                            'meta_echo_rejected: 节点最终回复是幻觉交付（离题元对话/伪system标签/工具调用JSON转储），非任务交付物——按失败处理防假完成 | ' . mb_substr(trim($echoContent), 0, 300),
                            (string)($result->agentCode ?? ($node['agent_code'] ?? ''))
                        );
                        $result->content = $echoContent;
                    } else {
                        // BUG-230 阻塞诚实通道：节点自宣【节点阻塞】按失败处理且不重试——
                        // 阻塞语义是「环境/依赖根本性问题，重跑同样阻塞」，重试只白烧 LLM；
                        // 没有这条通道时节点无路可退，只能拿旧产物谎报 done（run130 n3 实证：
                        // ffmpeg 不可达→拿不存在的 20261126 交付文本冒充 20261201 交付）。
                        if (preg_match('/\A[^\S\r\n]*(?:[#>\-–—*\s]+)?【节点阻塞】/u', (string)$result->content) === 1) {
                            $blockedContent = (string)$result->content;
                            $blockedAgentCode = (string)($result->agentCode ?? ($node['agent_code'] ?? ''));
                            $result = \Weline\Ai\Agent\AgentResult::failure(
                                '节点自宣阻塞：' . mb_substr(trim($blockedContent), 0, 500),
                                $blockedAgentCode
                            );
                            // 阻塞原文保留进 content——失败路径按 BUG-132 约定落 OUTPUT（干到哪一步可审计）
                            $result->content = $blockedContent;
                        }
                        // 非回声：无论原样成功还是阻塞转化，都按既有终局语义 break——
                        // 阻塞不重试；只有回声拒收才落入下方重试分类换新回合。
                        break;
                    }
                }
                $lastError = (string)$result->error;
                // 分类：永久性错误不重试；已达上限不再等
                $retryable = true;
                $category = 'unknown';
                if ($resilience !== null && $lastError !== '') {
                    try {
                        $category = $resilience->classify(new \RuntimeException($lastError));
                        $retryable = $resilience->isRetryable($category);
                        // unknown 类（渠道杂错/包装异常）按可重试对待——重试成本远低于整条流程失败
                        if ($category === TurnResilienceService::ERR_UNKNOWN) {
                            $retryable = true;
                        }
                    } catch (\Throwable) {
                    }
                }
                // 节点级 empty 连败熔断（BUG-254，2026-12-01 R147）：empty_success 已退出
                // 回合内同参重试（概率彩票，汉服 run130-n1 实证 117 次连环空烧 1.08M），
                // 但节点级一次「换回合重跑全链」对渠道级短时降级仍有信息量——failover
                // 级联 6 跳全空多为分钟级风暴，2-4s 后重跑一回合值得。连败 2 次即熔断：
                // 12 注（2 回合×6 跳）全空可判「prompt 触发病灶/长降级」而非渠道概率，
                // 第三回合是死捐。非空失败清零连败计数（混合失败按原类别语义走）
                if ($category === TurnResilienceService::ERR_EMPTY_SUCCESS) {
                    $emptyStreak++;
                    if ($emptyStreak < 2) {
                        $retryable = true;
                    } else {
                        $emptyCircuitTripped = true;
                        $result->error = 'empty_success_circuit: 节点连续 2 回合 failover 级联全空终败（12 注全空可判 prompt 触发病灶而非渠道概率），熔断免死捐 | ' . $lastError;
                        $lastError = (string)$result->error;
                        $retryable = false;
                    }
                } else {
                    $emptyStreak = 0;
                }
                if (!$retryable || $nodeAttempt >= $maxNodeAttempts) {
                    break;
                }
                // 指数退避 2s→4s ±25% 抖动（节点级错误恢复窗口应比 LLM 内部重试更长）
                $base = min(10.0, 2.0 * (2 ** ($nodeAttempt - 1)));
                $sleepSec = max(0.5, $base + $base * 0.25 * (mt_rand(-100, 100) / 100));
                $emit('node_retry', [
                    'node_key' => $nodeKey,
                    'attempt' => $nodeAttempt + 1,
                    'max_attempts' => $maxNodeAttempts,
                    'category' => $category,
                    'sleep' => round($sleepSec, 1),
                    'error' => AgentEventBus::clip($lastError),
                ]);
                // 落库持久化：node_retry 不再只是 SSE 烟花——异常时间线可历史下钻
                $ledger->track('flow_node_retry', [
                    'project_id' => $flowProjectId,
                    'ref_type' => AgentLedgerService::REF_NODE_RUN,
                    'ref_id' => (int)$nodeRun->getId(),
                    'actor_role_id' => (int)$role->getId(),
                    'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                    'summary' => '节点重试 第' . ($nodeAttempt + 1) . '/' . $maxNodeAttempts . ' 次 · ' . $category . ' · 等' . round($sleepSec, 1) . 's',
                    'payload' => [
                        'flow_run_id' => (int)$run->getId(),
                        'node_key' => $nodeKey,
                        'node_run_id' => (int)$nodeRun->getId(),
                        'attempt' => $nodeAttempt + 1,
                        'max_attempts' => $maxNodeAttempts,
                        'category' => $category,
                        'sleep' => round($sleepSec, 1),
                        'error' => AgentEventBus::clip($lastError, 500),
                    ],
                ]);
                // 退避期间保活 runner 租约（长间隔不丢任务所有权）；
                // BUG-71：退避点是停止请求的高发响应窗——停止异常必须穿透，否则取消白等一个退避期
                if (is_callable($heartbeat)) {
                    try {
                        $heartbeat();
                    } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $hbEx) {
                        throw $hbEx;
                    } catch (\Throwable) {
                    }
                }
                SchedulerSystem::usleep((int)round($sleepSec * 1_000_000));
            }
            $durationMs = (int)round((microtime(true) - $startedAt) * 1000);

            if (!$result->success) {
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, mb_substr((string)$result->error, 0, 2000));
                // BUG-132：max-iteration 等失败携带的部分成果（引擎 BUG-132 回填）落 OUTPUT——
                // 审计/排障可见「干到哪一步」，不再 output 真空
                $partialOutput = trim((string)($result->content ?? ''));
                if ($partialOutput !== '') {
                    $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, mb_substr($partialOutput, 0, 8000));
                }
                // BUG-293：取证账本落列——失败节点「迭代干了什么」的第一现场
                if ($forensicLog !== []) {
                    $nodeRun->setData(AgentFlowNodeRun::schema_fields_TOOL_CALLS_JSON, $forensicLog);
                }
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_RETRY_COUNT, max(0, $nodeAttempt - 1));
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_CONTINUE_COUNT, $continueCount ?? 0);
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
                $this->expeditePatrolOnFailure($run);
                $this->archiveRunSession($session);
                return $run;
            }

            $output = (string)$result->content;
            $outputs[$nodeKey] = $output;
            $packages[$nodeKey] = $this->splitNodeOutput($output) + [
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'label' => trim((string)($node['label'] ?? '')),
            ];

            // 工作完成判定：WORK_RESULT 优先；缺失标记时用阻塞信号兜底，避免“未发布却判done”。
            $workResult = $this->parseWorkResult($output);
            $workResultMissing = $workResult === null;
            if ($workResultMissing) {
                $workResult = $this->inferBlockedWorkResult($output);
            }
            if ($workResult !== null && ($workResult['status'] ?? '') !== 'done') {
                $wrStatus = (string)($workResult['status'] ?? 'missing');
                $wrReason = trim((string)($workResult['reason'] ?? ''));
                if ($wrReason === '') {
                    $wrReason = $workResultMissing ? '缺少 [[WORK_RESULT]] 完成标记' : '未提供原因';
                }
                $wrMsg = '工作未完成(' . $wrStatus . '): ' . $wrReason;
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $output);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_MODEL_CODE, (string)($result->modelCode ?? ''));
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, mb_substr($wrMsg, 0, 2000));
                if ($forensicLog !== []) {
                    $nodeRun->setData(AgentFlowNodeRun::schema_fields_TOOL_CALLS_JSON, $forensicLog);
                }
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_RETRY_COUNT, max(0, $nodeAttempt - 1));
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_CONTINUE_COUNT, $continueCount ?? 0);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_DURATION_MS, $durationMs);
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
                $nodeRun->save();
                $ledger->finishWork($nodeWorklogId, (int)ceil($durationMs / 60000), 'failed', $wrMsg);
                $ledger->track('flow_node_failed', [
                    'project_id' => $flowProjectId,
                    'ref_type' => AgentLedgerService::REF_NODE_RUN,
                    'ref_id' => (int)$nodeRun->getId(),
                    'actor_role_id' => (int)$role->getId(),
                    'actor_agent_code' => (string)($node['agent_code'] ?? ''),
                    'summary' => '流程节点未完成：' . $nodeKey . ' — ' . mb_substr($wrMsg, 0, 120),
                    'payload' => ['flow_run_id' => (int)$run->getId(), 'node_key' => $nodeKey, 'work_result' => $workResult, 'marker_missing' => $workResultMissing],
                ]);
                $emit('node_error', ['node_key' => $nodeKey, 'error' => $wrMsg, 'work_result' => $workResult]);
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
                $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
                $run->save();
                $this->expeditePatrolOnFailure($run);
                $this->archiveRunSession($session);
                return $run;
            }

            $nodeRun->setData(AgentFlowNodeRun::schema_fields_OUTPUT, $output);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_MODEL_CODE, (string)($result->modelCode ?? ''));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_DONE);
            // BUG-293：取证账本落列——成功节点同录，批宽度/串行节奏画像不再只能靠消息层考古
            if ($forensicLog !== []) {
                $nodeRun->setData(AgentFlowNodeRun::schema_fields_TOOL_CALLS_JSON, $forensicLog);
            }
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_RETRY_COUNT, max(0, $nodeAttempt - 1));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_CONTINUE_COUNT, $continueCount ?? 0);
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
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $stopEx) {
            // BUG-81/82 语义分账：watchdog/WLS 复活驱逐（kind=recovery）不是用户取消——
            // 新一轮 generation 会 resume 同一个 run，run/节点行必须原样保留 running，
            // 记账 cancelled 等于把基础设施事件谎报成用户意图（历史标本 run#111）。
            // 复活后 resume-in-place 会接管悬空节点行；此刻原样上抛即可。
            $stopKind = $stopEx instanceof \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException
                ? $stopEx->kind
                : 'cancel';
            if ($stopKind === 'recovery') {
                throw $stopEx;
            }
            // BUG-71 协作停止清算：run → cancelled；本 run 下悬空 pending/running 节点 → cancelled
            // （error 列写一句人话留痕，历史下钻不再看到裸空行）。清算失败不吞原异常——停止语义最高优先。
            try {
                $now = time();
                $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_CANCELLED);
                $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, $now);
                $run->save();
                $dangling = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                    ->reset()->clearQuery()
                    ->where(AgentFlowNodeRun::schema_fields_RUN_ID, (int)$run->getId())
                    ->where(AgentFlowNodeRun::schema_fields_STATUS, [
                        AgentFlowNodeRun::STATUS_PENDING,
                        AgentFlowNodeRun::STATUS_RUNNING,
                    ], 'IN')
                    ->limit(200)
                    ->select()->fetchArray();
                foreach ((array)$dangling as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $nid = (int)($row[AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0);
                    if ($nid <= 0) {
                        continue;
                    }
                    try {
                        $nr = clone ObjectManager::getInstance(AgentFlowNodeRun::class);
                        $nr->clearData()->load($nid);
                        if (!$nr->getId()) {
                            continue;
                        }
                        $nr->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_CANCELLED);
                        $nr->setData(AgentFlowNodeRun::schema_fields_ERROR, '协作停止（用户取消或系统收割），非执行失败');
                        $nr->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, $now);
                        $nr->save();
                    } catch (\Throwable) {
                    }
                }
                $emit('flow_cancelled', ['run_id' => (int)$run->getId()]);
                $this->archiveRunSession($session);
            } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException) {
                // emit 内的二次停止探测——静默即可，原异常继续上抛
            } catch (\Throwable $settleEx) {
                error_log('[Weline_Agent] flow run cancel settlement failed: ' . $settleEx->getMessage());
            }
            throw $stopEx;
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
        // resume 计数保全（2026-12-05 流程韧性）：FlowResumeService 记账的
        // manual/auto_resume_count 存在 result_json 内，此处覆盖写必须先读出合并，
        // 否则一次成功跑完即抹掉续跑台账（限额门禁失忆=自动续跑死循环风险）
        $resumeLedger = [];
        try {
            $prevResult = json_decode((string)$run->getData(AgentFlowRun::schema_fields_RESULT_JSON), true);
            if (is_array($prevResult)) {
                foreach (['manual_resume_count', 'auto_resume_count'] as $rk) {
                    if (isset($prevResult[$rk]) && is_numeric($prevResult[$rk])) {
                        $resumeLedger[$rk] = (int)$prevResult[$rk];
                    }
                }
            }
        } catch (\Throwable) {
        }
        $run->setData(AgentFlowRun::schema_fields_RESULT_JSON, json_encode([
            'output' => $finalOutput,
            'node_outputs' => $outputs,
            'node_run_ids' => $nodeRunIds,
        ] + $resumeLedger, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
        $run->save();

        $emit('flow_done', ['run_id' => (int)$run->getId()]);
        $this->archiveRunSession($session);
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
        $fail = function (string $error) use ($run, $nodeRun, $nodeKey, $emit, $ledger, $flowProjectId, $supervisorRoleId): AgentFlowRun {
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_FAILED);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, mb_substr($error, 0, 2000));
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
            $nodeRun->save();
            $emit('node_error', ['node_key' => $nodeKey, 'error' => $error]);
            $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_FAILED);
            $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
            $run->save();
            $this->expeditePatrolOnFailure($run);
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

        // 子运行记录：独立 AgentFlowRun，便于在运行历史里追溯。
        // BUG-88 resume-in-place（BUG-81 在子流程维度的残余病灶）：复活重试时
        // 本节点原行被复用重跑，此处若无条件新建 child run，每次复活都会留下
        // 孤儿行+子流程全链节点重新执行重复燃烧 LLM token。顺序执行的不变式保证
        // 同一 (sub_flow_id, task_id) 至多一行非终态 child run（兄弟节点引同一
        // 子流程时：前者没跑完后者不会开始，前者跑完即终态），DESC 取最新行即正确。
        $childResumeNodeRuns = [];
        $childRun = null;
        $reuseTerminalChild = false;
        $taskId = (string)$run->getData(AgentFlowRun::schema_fields_TASK_ID);
        try {
            $childRows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $subFlowId)
                ->where(AgentFlowRun::schema_fields_TASK_ID, $taskId)
                ->order(AgentFlowRun::schema_fields_RUN_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $childRow = is_array($childRows[0] ?? null) ? $childRows[0] : null;
            if ($childRow !== null) {
                $candidate = clone ObjectManager::getInstance(AgentFlowRun::class);
                $candidate->clearData()->load((int)$childRow[AgentFlowRun::schema_fields_RUN_ID]);
                if ($candidate->getId()) {
                    $childStatusExisting = (string)$candidate->getData(AgentFlowRun::schema_fields_STATUS);
                    if (in_array($childStatusExisting, [
                        AgentFlowRun::STATUS_QUEUED,
                        AgentFlowRun::STATUS_RUNNING,
                        AgentFlowRun::STATUS_AWAITING_APPROVAL,
                    ], true)) {
                        $childRun = $candidate;
                        // 回收子流程历史节点行进 resume 映射（与 Handler 顶层同构）：
                        // done 节点零成本跳过，running/pending 行重置复用
                        try {
                            $nrRows = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                                ->reset()->clearQuery()
                                ->where(AgentFlowNodeRun::schema_fields_RUN_ID, (int)$candidate->getId())
                                ->limit(200)
                                ->select()->fetchArray();
                            foreach ((array)$nrRows as $nrRow) {
                                if (!is_array($nrRow)) {
                                    continue;
                                }
                                $nrModel = clone ObjectManager::getInstance(AgentFlowNodeRun::class);
                                $nrModel->clearData()->load((int)$nrRow[AgentFlowNodeRun::schema_fields_NODE_RUN_ID]);
                                if ($nrModel->getId()) {
                                    $childResumeNodeRuns[(string)$nrRow[AgentFlowNodeRun::schema_fields_NODE_KEY]] = $nrModel;
                                }
                            }
                        } catch (\Throwable) {
                        }
                    } elseif ($childStatusExisting === AgentFlowRun::STATUS_DONE) {
                        // 复活窗口极端边界：child run 已落 done 但父节点行未来得及记账
                        // （child 完成→父节点收割账本写入之间的 kill）。直接复用终态行
                        // 收割输出，子流程节点零成本成交——绝不能为已成交的子流程重新计费。
                        $childRun = $candidate;
                        $reuseTerminalChild = true;
                    }
                    // failed/cancelled 终态行不可达（父 run 已随子流程终态终止，不存在 resume）
                }
            }
        } catch (\Throwable) {
        }
        if ($childRun === null) {
            $childRun = clone ObjectManager::getInstance(AgentFlowRun::class);
            $childRun->clearData();
            $childRun->setData(AgentFlowRun::schema_fields_FLOW_ID, $subFlowId);
            $childRun->setData(AgentFlowRun::schema_fields_FLOW_VERSION, (int)$subFlow->getData(AgentFlow::schema_fields_VERSION));
            $childRun->setData(AgentFlowRun::schema_fields_PROJECT_ID, $flowProjectId);
            // BUG-88：task_id 是 'task-<hex>' 字符串——(int) 强转会落成 '0'，
            // resume 找回链永远失配（实证：child run#119 task_id='0'）
            $childRun->setData(AgentFlowRun::schema_fields_TASK_ID, $taskId);
            $childRun->setData(AgentFlowRun::schema_fields_INPUT_TEXT, $nodeInput);
            $childRun->save();
        }

        // 子流程事件统一归并到父节点名下（node_key=父节点），类型加 sub_ 前缀
        $childEmit = static function (string $type, array $data = []) use ($emit, $nodeKey): void {
            $emit('sub_' . $type, ['node_key' => $nodeKey] + $data);
        };

        $startedAt = microtime(true);
        if (!$reuseTerminalChild) {
            // BUG-88：复活 resume 的子流程回收其历史节点行——done 节点预载跳过
            // （零重复计费），running/pending 行重置复用，与顶层 resume 同语义
            $childRun = $this->run($childRun, $subFlow, $childEmit, $flowStack, $heartbeat, $childResumeNodeRuns);
        }
        $durationMs = (int)round((microtime(true) - $startedAt) * 1000);

        $childStatus = (string)$childRun->getData(AgentFlowRun::schema_fields_STATUS);
        // BUG-71：子流程以取消终态（disable 级联收割）归来时，父 run 语义是取消而非失败
        if ($childStatus === AgentFlowRun::STATUS_CANCELLED) {
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_CANCELLED);
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_ERROR, '子流程协作停止（取消/收割），非执行失败');
            $nodeRun->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, time());
            $nodeRun->save();
            $ledger->finishWork($nodeWorklogId, null, 'cancelled', 'subflow cancelled');
            $emit('flow_cancelled', ['run_id' => (int)$run->getId(), 'node_key' => $nodeKey]);
            $run->setData(AgentFlowRun::schema_fields_STATUS, AgentFlowRun::STATUS_CANCELLED);
            $run->setData(AgentFlowRun::schema_fields_FINISHED_TIME, time());
            $run->save();
            return $run;
        }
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

    private function createNodeRun(AgentFlowRun $run, AgentFlow $flow, array $node, string $nodeKey, ?AgentFlowNodeRun $resumeRow = null): AgentFlowNodeRun
    {
        // BUG-81 resume：崩溃/驱逐时被中断的行（running/pending）原行重置重跑——
        // 不重建行：工时账本 ref_id、异常时间线、UI 详情链接全部保持一致
        if ($resumeRow !== null && $resumeRow->getId()) {
            $resumeRow->setData(AgentFlowNodeRun::schema_fields_STATUS, AgentFlowNodeRun::STATUS_PENDING);
            $resumeRow->setData(AgentFlowNodeRun::schema_fields_ERROR, '');
            $resumeRow->setData(AgentFlowNodeRun::schema_fields_OUTPUT, '');
            $resumeRow->setData(AgentFlowNodeRun::schema_fields_STARTED_TIME, null);
            $resumeRow->setData(AgentFlowNodeRun::schema_fields_FINISHED_TIME, null);
            $resumeRow->save();
            return $resumeRow;
        }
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

    /** 流程运行绑定一个会话（复用项目/默认角色语义；resume 时找回既有会话不重建） */
    private function resolveRunSession(AgentFlowRun $run, array $nodes): ?AgentChatSession
    {
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $projectId = (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID);
            $title = 'flow_run_' . (int)$run->getId();
            // BUG-81 resume-in-place：会话标题按 run 唯一——复活重试找回原会话，
            // 节点工作消息连续沉淀同一会话，UI 不再出现每次重试一条孤儿会话
            try {
                $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_TITLE, $title)
                    ->order(AgentChatSession::schema_fields_SESSION_ID, 'DESC')
                    ->limit(1)
                    ->select()->fetchArray();
                $row = is_array($rows[0] ?? null) ? $rows[0] : null;
                if ($row !== null) {
                    $existing = clone ObjectManager::getInstance(AgentChatSession::class);
                    $existing->clearData()->load((int)$row[AgentChatSession::schema_fields_SESSION_ID]);
                    if ($existing->getId()) {
                        // BUG-289：run 终态后会话已归档，resume/复活续跑=明确的
                        // 继续使用意图——复活归位，避免往归档会话灌新一轮运行内容
                        if ((string)$existing->getData(AgentChatSession::schema_fields_STATUS) === AgentChatSession::STATUS_ARCHIVED) {
                            $sm->unarchiveSession($existing);
                        }
                        return $existing;
                    }
                }
            } catch (\Throwable) {
            }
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
                $title,
                ['flow_run_id' => (int)$run->getId(), 'machine' => true],
                $options
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 节点工作区 + 只读授权（服务器模式与脱壳模式共用）。
     *
     * 站点柜只读授权：运营类流程节点需读站柜（playbook/config/服务器/社媒资料），
     * 而站柜位于框架根 websites/<site>（不在项目 workdir 内），沙盒默认拒读 →
     * run91 实测节点反复 "File not found / 路径越界" 读不到 playbook 空转。
     * 项目 config_json.site_cabinet 指向站柜相对框架根的路径，绝对化后并入只读白名单。
     *
     * 节点技能覆盖清单：空=沿用角色默认；非空=本节点工具面覆盖角色。
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    private static function normalizeNodeSkillCodes(array $node): array
    {
        $raw = $node['skill_codes'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $code) {
            $c = strtolower(trim((string)$code));
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $materialReadPaths @资料 授权的只读路径
     * @return array<string,mixed>|null
     */
    private function resolveNodeWorkspace(int $projectId, ?AgentChatSession $session, array $materialReadPaths): ?array
    {
        $siteCabinetPaths = [];
        if ($projectId > 0) {
            try {
                $proj = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentProject::class))
                    ->clearData()->load($projectId)->fetch();
                if ($proj->getId()) {
                    $cfg = $proj->getConfig();
                    $cab = trim((string)($cfg['site_cabinet'] ?? ''));
                    if ($cab !== '') {
                        $bp = defined('BP') ? rtrim((string)BP, '/') . '/' : '';
                        $abs = str_starts_with($cab, '/') ? $cab : ($bp . $cab);
                        if (is_dir($abs)) {
                            $siteCabinetPaths[] = $abs;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }
        $readPaths = array_values(array_unique(array_merge($materialReadPaths, $siteCabinetPaths)));
        if ($readPaths === [] && $siteCabinetPaths === []) {
            return null;
        }
        try {
            $workspace = ObjectManager::getInstance(ProjectWorkspaceService::class)->resolve(null, $session);
            $workspace['allowed_read_paths'] = $readPaths;
            // 站柜可写：运营流程需在站柜 dispatch/ 落草稿与日报（simulate 也只写站柜，不动生产）
            if ($siteCabinetPaths !== []) {
                $workspace['allowed_write_paths'] = $siteCabinetPaths;
            }
            return $workspace;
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

        // 2.5 节点资料（@资料引用展开；资料对消费节点只读）
        $materialContext = trim((string)($node['material_context'] ?? ''));
        if ($materialContext !== '') {
            $parts[] = "【节点资料·只读引用】以下资料由节点显式 @资料 指定。资料位置已直白给出；可读不可改，禁止直接修改被引用资料：\n" . $materialContext;
        }

        // 3. 本节点任务（承上启下工作准则 + BUG-230 阻塞诚实通道 + 工作完成判定标记）
        $parts[] = "【本节点任务】你是流程第 {$position}/{$total} 环（{$nodeKey}）。"
            . "请先理解【最高指示·总背景】与上游交接链，再结合你的角色职责与技能完成本环工作：\n"
            . "1. 需求分析：明确本节点在总背景中的位置与要交付的产出；\n"
            . "2. 承上启下：严格基于上游产出物工作，【最高指示·总背景】不可修改、不可遗漏；\n"
            . "3. 交接输出：在回复末尾输出【交接背景】块供下游节点直接消费，固定四段——需求理解 / 已完成工作与产出物清单 / 关键结论与数据 / 遗留事项与风险。\n"
            . "4. 完成判定（硬要求）：回复最后一行必须输出机器可读标记 `[[WORK_RESULT]] {\"status\":\"done|blocked|failed\",\"reason\":\"一句话原因\",\"evidence\":[\"关键产出/链接/文件路径或阻塞点\"]}`。"
            . "status=done 表示本节点任务目标已实际完成且有证据（如发布任务必须有公开链接/审核回执/平台返回ID，不能只写‘待发布/待用户操作’）；"
            . "status=blocked 表示因外部条件无法完成（缺凭据/缺登录/环境阻塞），必须写明原因与用户下一步；"
            . "status=failed 表示执行失败未完成。"
            . "发布/提交类任务：能自审发布的直接自审发布，不要等待人工审核；若平台强制审核则提交后以审核回执作为证据并据实标记。"
            . "未输出该标记、或 status!=done，节点将被判定为未完成（不会记为 done）。\n"
            . "4. 诚实交付铁律：交付物必须是本节点本次执行实际产出的——严禁复用/引用其他日期目录或历史运行的旧产物冒充本次交付；"
            . "若环境或依赖根本无法满足要求（关键工具缺失、上游产物不存在、权限不足等不可自愈阻塞），"
            . "回复开头第一行单独写【节点阻塞】并如实说明原因——这是受鼓励的正确行为，"
            . "谎报完成会被核查追责，诚实阻塞会让系统正确失败并被人修复。";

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
    /**
     * 解析节点完成判定标记（工作是否实际完成）。
     *
     * 约定：回复末尾输出一行
     *   [[WORK_RESULT]] {"status":"done|blocked|failed","reason":"...","evidence":["..."]}
     * status=done 才视为节点工作完成；blocked/failed 视为未完成；缺失标记返回 null（兼容旧流程）。
     *
     * @return array{status:string,reason:string,evidence:array<mixed>}|null
     */
    private function parseWorkResult(string $output): ?array
    {
        $text = trim($output);
        if ($text === '') {
            return null;
        }
        $m = [];
        // 标准格式：[[WORK_RESULT]] {...}
        if (preg_match('/\[\[WORK_RESULT\]\]\s*(\{.*\})\s*$/us', $text, $m) !== 1) {
            // 兼容：标记不在最后一行，取最后一个匹配
            if (preg_match_all('/\[\[WORK_RESULT\]\]\s*(\{[^\n\r]*\})/us', $text, $all) >= 1) {
                $m[1] = (string)end($all[1]);
            } else {
                // 兼容：WORK_RESULT: {...} / WORK_STATUS: {...}
                if (preg_match_all('/(?:WORK_RESULT|WORK_STATUS)\s*[:：]\s*(\{[^\n\r]*\})/us', $text, $all2) >= 1) {
                    $m[1] = (string)end($all2[1]);
                } else {
                    // 兼容：末尾 JSON 行含 status=done/blocked/failed
                    if (preg_match('/(\{[^\n\r]*"status"\s*:\s*"(?:done|blocked|failed)"[^\n\r]*\})\s*$/us', $text, $m2) === 1) {
                        $m[1] = (string)$m2[1];
                    } else {
                        return null;
                    }
                }
            }
        }
        $json = json_decode((string)($m[1] ?? ''), true);
        if (!is_array($json)) {
            return null;
        }
        $status = strtolower(trim((string)($json['status'] ?? '')));
        if (!in_array($status, ['done', 'blocked', 'failed'], true)) {
            return null;
        }
        $reason = trim((string)($json['reason'] ?? ''));
        $evidence = $json['evidence'] ?? [];
        if (!is_array($evidence)) {
            $evidence = $evidence !== '' ? [(string)$evidence] : [];
        }
        $evidence = array_values(array_filter(array_map(static fn($v): string => trim((string)$v), $evidence), static fn(string $v): bool => $v !== ''));
        return ['status' => $status, 'reason' => $reason, 'evidence' => $evidence];
    }

    /**
     * 无 WORK_RESULT 标记时的兜底判定：识别明显“未完成/未发布/待用户操作”类输出，避免误判为 done。
     * @return array{status:string,reason:string,evidence:array<mixed>}|null
     */
    private function inferBlockedWorkResult(string $output): ?array
    {
        $text = trim($output);
        if ($text === '') {
            return ['status' => 'blocked', 'reason' => '输出为空', 'evidence' => []];
        }
        $blockedPatterns = [
            '/(未发布|没有公开链接|发布阻塞|待用户操作|未能发布|发布失败|未完成发布|工作未完成)/u',
            '/(全部|所有).{0,20}(渠道|平台).{0,30}(未|失败|阻塞)/u',
        ];
        foreach ($blockedPatterns as $p) {
            if (preg_match($p, $text) === 1) {
                return ['status' => 'blocked', 'reason' => '输出显示任务未完成/存在阻塞（缺少WORK_RESULT标记）', 'evidence' => []];
            }
        }
        return null;
    }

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

    /**
     * R347 元对话回声判定（run152-n5 假发布实证标本）：
     * 无人值守节点回合里，模型在 iteration cap 续跑/复读熔断噪音下漂移，
     * 最终回复变成「收到参考信息/请告诉我任务/当前未检测到具体执行指令」式的
     * 离题元对话——它不是任何交付物，只是模型向（不存在的）用户索指令。
     *
     * 判定 = 三特征同时成立（保守不误杀真实交付物/真实失败）：
     *   1. 无任何交付物证据：无 URL、无文件路径、无【交接背景】块、无 markdown 表格；
     *   2. 含索指令/澄清句式（中文或英文形态）；
     *   3. 输出较短（真实交付物通常附成果清单，普遍 >1k；阈值内）或元对话开场白命中。
     */
    private function isMetaEchoOutput(string $content): bool
    {
        $s = trim($content);
        if ($s === '') {
            return false;
        }
        // 特征1.5：工具调用 JSON 转储（run#174-n5 假完成第三标本，2026-12-09）——
        // 弱模型把「打算调用什么工具」以文本吐进 content（{"action":...,"tool":{...}}），
        // 引擎零待办工具视为自然完成。转储本身内含文件路径会骗过特征1 放行闸，
        // 必须先于证据检查定罪：非空行里工具转储行占比过半 = 零执行证据的幻觉交付。
        $lines = preg_split('/\r?\n/', $s) ?: [];
        $nonEmpty = 0;
        $dumpLines = 0;
        foreach ($lines as $ln) {
            if (trim($ln) === '') {
                continue;
            }
            $nonEmpty++;
            if (preg_match('/^\s*\{?\s*"(?:action|tool|name|args)"/', $ln) === 1
                // run213/214/215 标本：整块 {"tool_calls":[{"name":"shell.execute",...}]}
                // 转储——首行以 "tool_calls" 键开场，原特征正则漏捕全部放行。
                || preg_match('/^\s*\{?\s*"tool_calls"\s*:/', $ln) === 1) {
                $dumpLines++;
            }
        }
        if ($nonEmpty > 0 && $dumpLines >= 1 && $dumpLines * 2 >= $nonEmpty) {
            // 单行整块转储同罪（run234-n5 第四标本：{"action":"review","tool":{...}}
            // 一行到底，非空行=转储行=1，dumpLines≥2 的门槛把它放行记了 done）。
            // 放行闸仍在特征1——真交付物里正文行占比过半就不会触发本条。
            return true;
        }
        // 块级判据（run213/215 标本）：整份输出主体是一个 {"tool_calls":[...]} JSON 块
        //（单行或少数几行包裹的整块转储）——逐行统计要求 dumpLines≥2 对单行块失效。
        if (preg_match('/^\s*\{?\s*"tool_calls"\s*:\s*\[/', $s) === 1
            && preg_match('/【交接背景】/', $s) !== 1) {
            return true;
        }
        // 特征1：有任一交付物证据即放行（宁可漏判不可误杀真实交付）
        if (str_contains($s, '【交接背景】')
            || preg_match('#https?://#i', $s) === 1
            || preg_match('#(?:^|[\s"`\'（(])(?:/[\w.\-]+){2,}#m', $s) === 1   // 绝对路径 /a/b
            || preg_match('/\.ego[\/\\\\][\w.\-]+\.js/i', $s) === 1            // 相对脚本形态 .ego/publish-x.js
            || preg_match('/\|[\s—\-]+\|/', $s) === 1                          // markdown 表格分隔行
        ) {
            return false;
        }
        // 特征2：索指令/澄清句式，或幻觉元独白签名（run#174-n5 假发布标本，2026-12-09）：
        // 续跑复读熔断噪音下模型漂移出两类新变种——
        //   a. 伪 system 标签注入：输出里出现 <system>工具执行已完成…</system>，
        //      真实系统从不让模型产出该标签，出现即上游污染/幻觉铁证；
        //   b. 工具可见性困惑元独白：「Tool results are not visible…/transcript…/
        //      simulation where my calls」式仿真思考残留——模型在跟不存在的观察者
        //      讨论工具回执可见性，而非交付任务成果。
        $askHit = preg_match('/请(?:告诉我|提供|告知|明确)|当前未检测到具体执行指令|未检测到具体任务|需要(?:我|您|你).{0,20}(?:吗|么？)|请确认(?:是否|任务)|等待(?:您的|你的)?(?:进一步)?指令|请给出(?:具体)?(?:任务|指令)|awaiting (?:your )?(?:instructions?|task)|let me know (?:your|what)|please (?:tell me|provide|clarify)/iu', $s) === 1;
        $illusionHit = str_contains($s, '<system>')
            || preg_match('/tool results? (?:are|is) not visible|not visible in (?:the )?transcript|工具执行已完成，以下是执行结果|simulation where my calls/iu', $s) === 1;
        // 特征2.5：未来动作叙述收尾（run234-n5 假完成新标本，2026-12-13）——
        // 输出不含任何交付物证据（特征1 未放行），主体是「我先做X/接下来我将/
        // Let me start by…」式行动序章：节点把开场白当成交付物收口，真实工作
        // 零发生。收口契约（节点 prompt 明文）本就把未来动作句列为禁区——
        // 这里把「整份输出就是未来动作叙述」纳入拒收判据；有真交付证据时特征1已放行。
        $futureHit = preg_match('/我先|接下来我|我(?:将|会|准备|打算)|让我先|再按流程|按流程推进|开始执行|开始进行|let me (?:start|first|check|review|look)|i(?:\'ll| will) (?:start|first|now)/iu', $s) === 1;
        if (!$askHit && !$illusionHit && !$futureHit) {
            return false;
        }
        // 未来动作叙述不看长度直接定罪：收口契约明文禁止未来动作句结尾——
        // 无交付物证据的长篇序章与短篇开场白同为零执行伪完成（run234-n5 实证
        // 26 字开场白被记 done，下游吃空气整条链空转）。
        if ($futureHit) {
            return true;
        }
        // 特征3：短输出直接定罪；较长输出须带元对话开场白（避免长交付物末尾一句礼貌澄清被误杀）
        if (mb_strlen($s) < 1200) {
            return true;
        }
        return preg_match('/收到[^\n]{0,80}(?:参考信息|背景|说明|资料)|已阅读并记录|(?:好的，?)?我(?:已经)?(?:了解|明白)了?[^\n]{0,60}$/m', $s) === 1;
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
