<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentMention;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentToolCall;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Ai\Api\AiRuntimeInterface;
use Weline\Ai\Service\Agent\AgentCatalogService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 通用智能体运行时门面
 *
 * 职责：
 * - 回合解析：session / role / model / project / agent_code 决策表
 * - 项目标记注入与会话创建
 * - 委托 AgentEngine 执行（P0 唯一执行器；task-agent 委托为后续扩展）
 * - 统一事件出口（chunk/tool_call/tool_result/agent_info/done）
 */
final class AgentRuntimeService
{
    private ?int $lastSessionId = null;

    public function __construct(
        private readonly ?AgentEngine $engine = null,
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?EffectiveCapabilityResolver $capabilityResolver = null,
        private readonly ?AgentRole $roleModel = null,
    ) {}

    /** 最近一次 runTurn 解析/创建的会话 ID（供同步调用方回填响应） */
    public function getLastSessionId(): int
    {
        return $this->lastSessionId ?? 0;
    }

    /**
     * 执行一个对话回合
     *
     * @param array $turn 支持键：
     *   - prompt（必填）、session_id、role_id、role_code、model_code、project_id、
     *     agent_code、system_prompt_override、channel、context_id、
     *     flow_scope(array{flow_id,node_key?})、
     *     on_event(callable(type,data))、stream_callback(callable(content))
     * @return \Weline\Ai\Agent\AgentResult
     */
    public function runTurn(array $turn)
    {
        $prompt = trim((string)($turn['prompt'] ?? ''));
        if ($prompt === '') {
            throw new \InvalidArgumentException('prompt is required');
        }

        $role = $this->resolveRole($turn);
        $project = $this->resolveProject($turn);
        // BUG-14 身份错位立法（2026-11-27 实测）：项目私有角色在无项目上下文中
        // 毫无意义——其 system_prompt/技能面/巡检全部假设项目边界，个人会话沿用
        // 会出现主持人自报「我是汉服视频制作师」式身份漂移。个人会话必须落回
        // 默认角色（通用助手）；想用项目角色请在对应项目会话里用。
        if (!$project && (int)$role->getData(AgentRole::schema_fields_PROJECT_ID) > 0) {
            $fallback = $this->findDefaultRole();
            if ($fallback && (int)$fallback->getData(AgentRole::schema_fields_PROJECT_ID) <= 0) {
                $role = $fallback;
            }
        }
        $session = $this->resolveSession($turn, $role, $project);
        $this->lastSessionId = (int)$session->getId();
        $projectId = $project ? (int)$project->getId() : 0;

        // 并发回合护栏（仅交互入口显式开启 guard_concurrent）：
        // ignore_user_abort 下刷新/断线回合仍在服务端跑完，二次发送会产生
        // 两个交错回合。activity_at 300s 内视为活回合（与侧栏色点同口径，
        // 审批等待/长工具循环都有心跳续约）；超时未续约按疑似中断放行自愈。
        if (!empty($turn['guard_concurrent'])) {
            $act = ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->sessionActivity($session);
            if (($act['activity_status'] ?? '') === 'running'
                && (int)($act['activity_at'] ?? 0) > 0
                && (time() - (int)$act['activity_at']) < 300) {
                throw new \RuntimeException('会话正在处理中，请等待当前回合完成后再发送');
            }
        }

        // 会话-角色绑定：session_id 命中既有会话时以会话 role_id 为准，
        // 会话开始后不可切换智能体（切换=打开/新建该角色自己的会话）
        $sessionRole = $session->getRole();
        if ($sessionRole && $sessionRole->getId() && (int)$sessionRole->getId() !== (int)$role->getId()) {
            $role = $sessionRole;
        }
        // 既有会话的漂移绑定修复（BUG-14）：个人会话被钉在项目私有角色上时
        // （历史会话创建时的前端漂移产物），回合角色回退默认角色并一次性
        // 修账会话绑定，避免每条消息都重播身份错位。
        $sessionProjectId = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
        if ($sessionProjectId <= 0 && (int)$role->getData(AgentRole::schema_fields_PROJECT_ID) > 0) {
            $fallback = $this->findDefaultRole();
            if ($fallback && (int)$fallback->getData(AgentRole::schema_fields_PROJECT_ID) <= 0) {
                $role = $fallback;
                try {
                    $session->setData(AgentChatSession::schema_fields_ROLE_ID, (int)$fallback->getId());
                    $session->setData(AgentChatSession::schema_fields_DEFAULT_ROLE_ID, (int)$fallback->getId());
                    $session->save();
                } catch (\Throwable) {
                }
            }
        }

        // 侧栏活动水位：回合开始 → running（结束处回写 done/failed/cancelled）
        $this->markTurnActivity($session, 'running');

        // P-OPS 对齐：工作模式/执行档位/KB绑定/@提及/图片
        $sessionConfig = $this->resolveSessionConfig($turn, $session, $role, $projectId);

        // 流程画布上下文：会话 metadata.flow_scope={flow_id,node_key?} 驱动，
        // 注入画布概览/作用域说明到系统提示（flow.canvas 技具的写权限仍由服务端强制）
        try {
            $fsMeta = $session->getMetadata()['flow_scope'] ?? null;
            if (is_string($fsMeta) && $fsMeta !== '') {
                $fsDecoded = json_decode($fsMeta, true);
                $fsMeta = is_array($fsDecoded) ? $fsDecoded : null;
            }
            $fsFlowId = is_array($fsMeta) ? (int)($fsMeta['flow_id'] ?? 0) : 0;
            if ($fsFlowId > 0) {
                $fsNodeKey = is_array($fsMeta) ? trim((string)($fsMeta['node_key'] ?? '')) : '';
                // flow_mode 由 canvas-session 写入 metadata（build/assist/task），
                // task 模式会话角色是节点角色，不能按节点助手口径注入
                $fsMode = trim((string)($session->getMetadata()['flow_mode'] ?? ''));
                $fcs = ObjectManager::getInstance(FlowCanvasService::class);
                $flowCtx = $fcs->promptContext($fsFlowId, $fsNodeKey, $fsMode);
                if ($flowCtx !== '') {
                    $turn['flow_context'] = $flowCtx;
                }
            }
        } catch (\Throwable) {
        }
        $workModePrompt = $this->resolveWorkModePrompt($turn, $session, $role, $projectId, $sessionConfig);
        $execTier = $this->resolveExecTier($turn, $session, $role, $sessionConfig);
        $kbExtraIds = $this->resolveKbIds($turn, $session, $sessionConfig);
        $mentionNote = $this->resolveMentionNote($turn, $session, $role, $projectId);
        $images = $this->sanitizeImages($turn['images'] ?? null);

        // 团队 @派单：结构化 mentions（菜单点选，含投递模式）与文本
        // @role:code/@agent:code 兜底；派单结果注入上下文。
        // 非项目会话不再早退：mention.project_id 显式项目可派单，
        // 无项目上下文时由被 @ 角色回 needs_context 应答（contextReplies 回合后落库）
        $mentionDepth = max(0, (int)($turn['mention_depth'] ?? 0));
        $contextReplies = [];
        $prompt = $this->resolveTeamDispatches($turn, $prompt, $session, $project, $mentionDepth, $contextReplies);

        $agentCode = $this->resolveAgentCode($turn, $role);
        $modelCode = trim((string)($turn['model_code'] ?? ''));
        if ($modelCode === '') {
            // 角色默认模型兜底：task_agent 委托路径（executeAgent）不读 role.model_id，
            // 需在此解析成 model_code 透传，否则落到全局默认模型
            [$modelCode] = $this->resolveTurnModelIdentity($role, '');
        }

        $projectContext = null;
        if ($project) {
            $projectContext = [
                'key' => (string)$project->getData(AgentProject::schema_fields_PROJECT_KEY),
                'name' => (string)$project->getData(AgentProject::schema_fields_NAME),
            ];
        }

        $messageMeta = [
            'role_id' => (int)$role->getId(),
            'agent_code' => $agentCode,
            'project_id' => $project ? (int)$project->getId() : 0,
        ];
        if ($modelCode !== '') {
            $messageMeta['model_code'] = $modelCode;
        }

        // meta_json 合并：图片 + 结构化 @ 提及（审计可回溯本轮点选了谁/什么模式）
        $metaJson = [];
        if ($images !== []) {
            $metaJson['images'] = $images;
        }
        $turnMentions = $turn['mentions'] ?? null;
        if (is_array($turnMentions) && $turnMentions !== []) {
            $cleanMentions = [];
            foreach (array_slice($turnMentions, 0, 20) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $cleanMentions[] = [
                    'type' => mb_substr((string)($m['type'] ?? ''), 0, 16),
                    'id' => (int)($m['id'] ?? 0),
                    'code' => mb_substr((string)($m['code'] ?? ''), 0, 64),
                    'role_id' => (int)($m['role_id'] ?? 0),
                    'label' => mb_substr((string)($m['label'] ?? ''), 0, 120),
                    'delivery' => mb_substr((string)($m['delivery'] ?? ''), 0, 16),
                ];
            }
            if ($cleanMentions !== []) {
                $metaJson['mentions'] = $cleanMentions;
            }
        }
        // 调用方附加 meta（如 choice_answer 的 answer_ref）原样并入用户消息 meta_json
        $metaExtra = $turn['meta_json_extra'] ?? null;
        if (is_array($metaExtra) && $metaExtra !== []) {
            foreach ($metaExtra as $mk => $mv) {
                if (!array_key_exists($mk, $metaJson)) {
                    $metaJson[$mk] = $mv;
                }
            }
        }
        if ($metaJson !== []) {
            $messageMeta['meta_json'] = $metaJson;
        }

        // R273（2026-12-04 用户需求「反过来也一样：会话@未发布产物要能正确发布」）：
        // 用户 @产出物 + 消息含发布意图 → 确定性短路派单（DeliverablePublishService
        // 同一通道），不走 LLM 猜意图——产物面板按钮与会话@两条入口殊途同归，
        // 发布状态机/平台标签回写完全一致。
        $publishShortcut = $this->maybePublishDeliverableIntent($turn, $session, $role, $projectId, $messageMeta, $prompt);
        if ($publishShortcut !== null) {
            return $publishShortcut;
        }

        $turnOpts = [
            'message_meta' => $messageMeta,
            'model_code' => $modelCode,
            'session_id' => (int)$session->getId(),
            'project_id' => $projectId,
            'exec_tier' => $execTier,
            // 无人值守标记：CHANNEL_AGENT 回合（队列任务/巡检/转述/引导）无用户在场，
            // 供 ContextBuilder 注入「禁止提问等待」硬纪律（2026-11-27 BUG-15 实测：
            // CEO 建团队列任务输出「是否按这个思路开始执行？」无人确认，团队永远建不成）。
            // 调用方也可显式 unattended=true 覆盖（巡检等不改 channel 的场景）
            'unattended' => !empty($turn['unattended']) || ($turn['channel'] ?? '') === AgentChatSession::CHANNEL_AGENT,
        ];
        // 工具迭代上限透传：派单/巡检等异步工作回合可调高（默认引擎侧 5）
        $maxIterations = (int)($turn['max_iterations'] ?? 0);
        if ($maxIterations > 0) {
            $turnOpts['max_iterations'] = $maxIterations;
        }
        // 单次 LLM 调用超时透传（2026-11-27 BUG-15 复测立法）：executeTask 显式
        // 传 llm_timeout=480 但此前 runTurn 不透传进 turnOpts，引擎层显式覆盖
        // 静默落空，组织编排大 prompt 必被模型 config 的 180s 误杀。
        $llmTimeout = (int)($turn['llm_timeout'] ?? 0);
        if ($llmTimeout > 0) {
            $turnOpts['llm_timeout'] = $llmTimeout;
        }
        // 无人值守免审批透传（2026-11-27 伪完成根因立法）：派单/flow 无人值守
        // 回合声明 auto_approve_tools=true 时必须进入引擎 turnOpts，否则危险
        // 工具审批永远 120s 超时、写操作全灭，执行者只能纸面完工。
        if (!empty($turn['auto_approve_tools'])) {
            $turnOpts['auto_approve_tools'] = true;
        }
        // BUG-100 运行层立法（2026-11-30）：无人值守回合审批墙语义无效——审批请求
        // 的对端没有任何人，120s 必超时，工具全灭后执行者只能纸面完工（生产实证
        // 57 timeout vs 2 approved：巡检 deepPatrol 报告三次 filesystem/shell 审批
        // 超时不落盘、派单 relay 转述同病灶）。逐入口立法（派单✓ flow✓ 巡检✗
        // 转述✗）已被实证会漏——收口为运行层单点：unattended 计算结果即自动获得
        // auto_approve_tools，调用方无需也不应再逐个声明。安全边界不变：
        // PermissionValidator 的角色授权 scope（fs.write:<项目工作目录> 等）始终
        // 在执行层独立校验，审批墙从来不是无人值守场景的真实防线。
        if (!empty($turnOpts['unattended'])) {
            $turnOpts['auto_approve_tools'] = true;
        }
        if ($workModePrompt !== '') {
            $turnOpts['work_mode_prompt'] = $workModePrompt;
        }
        $flowContext = trim((string)($turn['flow_context'] ?? ''));
        if ($flowContext !== '') {
            $turnOpts['flow_context'] = $flowContext;
        }
        $systemOverride = trim((string)($turn['system_prompt_override'] ?? ''));
        if ($systemOverride !== '') {
            $turnOpts['system_prompt_override'] = $systemOverride;
        }
        if ($projectContext !== null) {
            $turnOpts['project'] = $projectContext;
        }

        // 项目级沙盒工作区：项目 workdir/sandbox 或个人会话 metadata 一次性解析，
        // 引擎与技能执行共用同一结果（成员会话不可自行切换根目录）
        try {
            $turnOpts['workspace'] = ObjectManager::getInstance(ProjectWorkspaceService::class)
                ->resolve($project, $session);
        } catch (\Throwable) {
        }
        if (array_key_exists('sandbox', $turn)) {
            $turnOpts['sandbox'] = (bool)$turn['sandbox'];
        }

        // 有效技能 = 角色技能 ∪ 插件技能（P0 起注入提示词；工具面在 P3 插件落地后并集）
        $skillCodes = $this->resolveSkillCodes($role);
        if ($skillCodes !== []) {
            $turnOpts['skill_codes'] = $skillCodes;
        }

        // P4 项目知识库：命中 SOP/轨迹注入上下文（项目会话查项目+全局，个人会话查全局；
        // 会话级 KB 绑定 kb_ids 额外纳入对应项目知识）
        try {
            $knowledge = ObjectManager::getInstance(ProjectKnowledgeService::class);
            $knowledgeContext = $knowledge->buildContext($projectId, $prompt, 5, $kbExtraIds);
            if ($mentionNote !== '') {
                $knowledgeContext = trim($knowledgeContext . "\n\n" . $mentionNote);
            }
            if ($knowledgeContext !== '') {
                $turnOpts['knowledge_context'] = $knowledgeContext;
            }
        } catch (\Throwable $e) {
            if ($mentionNote !== '') {
                $turnOpts['knowledge_context'] = $mentionNote;
            }
            // BUG-349（2026-12-03 R222）：检索异常此前空吞——知识库无声全灭形态
            // （embedding 断链/chunk 表损坏等）在数据面零痕迹，注入静默归零无人知晓。
            // 落事件总线（与 BUG-110 context.auto_compact 同 idiom），降级不中断回合。
            try {
                AgentEventBus::dispatch('knowledge.retrieval_failed', [
                    'session_id' => (int)$session->getId(),
                    'project_id' => (int)$projectId,
                    'error' => AgentEventBus::clip($e->getMessage()),
                    'summary' => '知识库检索异常降级：' . mb_substr($e->getMessage(), 0, 100),
                ], ['session_id' => (int)$session->getId()]);
            } catch (\Throwable) {
            }
        }

        $onEvent = $turn['on_event'] ?? null;
        if (is_callable($onEvent)) {
            $emit = static function (string $type, array $data = []) use ($onEvent): void {
                try {
                    $onEvent($type, $data);
                } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
                    throw $e; // BUG-71：停止异常必须穿透，事件静默只限业务回调爆炸
                } catch (\Throwable) {
                }
            };
            $turnOpts['on_event'] = $emit;
            $emit('agent_info', [
                'role_id' => (int)$role->getId(),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'agent_code' => $agentCode,
                'model_code' => $modelCode,
                'session_id' => (int)$session->getId(),
                'project_id' => $project ? (int)$project->getId() : 0,
            ]);
            $emit('chunk', ['content' => '']); // 占位握手，前端建立流
        }

        // 心跳透传：resumable 上下文提供时，长耗时无事件区间（工具审批轮询等）
        // 由引擎周期性调用以续约 runner 租约并响应停止请求
        $heartbeat = $turn['heartbeat'] ?? null;
        if (is_callable($heartbeat)) {
            // 顺带刷新会话 activity_at：长回合期间侧栏「在工作」点保持新鲜
            $turnOpts['heartbeat'] = function () use ($heartbeat, $session): void {
                $heartbeat();
                $this->touchTurnActivity($session);
            };
        }

        $streamCallback = $turn['stream_callback'] ?? null;
        $engine = $this->engine ?? ObjectManager::getInstance(AgentEngine::class);

        // P-OPS 对齐（modelctx）：模型感知自动压缩——估算历史 tokens 超 ctx×AUTO_COMPACT_RATIO
        // 时先走 SessionOpsService::compact 摘要化，再进引擎；失败照常走原历史
        $this->maybeAutoCompact($turn, $session, $role, (string)$modelCode, $prompt);

        // BUG-209 配套：解析后的有效档位写回 turn 副本——runTaskAgentTurn 的
        // 透传白名单读的是 $turn，而 resolveExecTier 的回落链（会话绑定/角色默认）
        // 结果只在 turnOpts；不回写则角色默认档对 task agent 永远丢失。
        $turn['exec_tier'] = $execTier;
        // BUG-210 配套：同理回写 system 注入链三大件——work_mode_prompt 是
        // resolveWorkModePrompt 的回落链产物、knowledge_context 是知识库检索产物、
        // flow_context 是画布节点上下文，原始 turn 里根本没有这些键。
        if ($workModePrompt !== '') {
            $turn['work_mode_prompt'] = $workModePrompt;
        }
        if (isset($turnOpts['knowledge_context']) && !isset($turn['knowledge_context'])) {
            $turn['knowledge_context'] = (string)$turnOpts['knowledge_context'];
        }
        if ($flowContext !== '' && !isset($turn['flow_context'])) {
            $turn['flow_context'] = $flowContext;
        }

        // 目标循环（OPS goal_loop 对齐）：多轮「干活→反思→推进」直到「目标达成」/轮数上限
        $goalLoop = !empty($turn['goal_loop']);
        $goalMaxRounds = $goalLoop ? $this->goalMaxRounds($turn) : 0;
        if ($goalLoop) {
            $turnOpts['goal_loop'] = true;
        }

        // P3 工时+轨迹：turn 级 begin/finish，project_id=0 也记录（个人会话全局复盘）
        $projectId = $project ? (int)$project->getId() : 0;
        $ledger = ObjectManager::getInstance(AgentLedgerService::class);
        $worklogId = $ledger->beginWork([
            'project_id' => $projectId,
            'ref_type' => AgentLedgerService::REF_TURN,
            'role_id' => (int)$role->getId(),
            'agent_code' => $agentCode,
            'expected_minutes' => $turn['expected_minutes'] ?? null,
        ]);
        $ledger->track('turn_start', [
            'project_id' => $projectId,
            'ref_type' => AgentLedgerService::REF_TURN,
            'actor_role_id' => (int)$role->getId(),
            'actor_agent_code' => $agentCode,
            'summary' => '会话回合开始：' . mb_substr($prompt, 0, 120),
            'payload' => ['session_id' => (int)$session->getId(), 'worklog_id' => $worklogId],
        ]);

        $turnStarted = microtime(true);
        // 用量/消息水位：回合结束聚合本回合 AgentUsageRecord，回写末条助手消息 token 列
        $usageMarkId = $this->peekUsageId((int)$session->getId());
        $msgMarkId = ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
            ->latestMessageId($session);
        $executorKind = $this->resolveExecutorKind($turn, $agentCode);
        try {
            if ($executorKind === 'task_agent' && $goalLoop) {
                // BUG-206（2026-12-01 立法）：执行器分派顺序曾是 task_agent 优先于
                // goal_loop——用户芯片开着「目标循环」，选定任务型智能体后却被静默
                // 单轮执行（芯片亮着行为死=谎言式 UX）。修复：goal loop 是第一执行
                // 维度，task_agent 仅改变单轮执行器——多轮终止/聚合与引擎路径同口径。
                $result = $this->runGoalLoopTaskAgent(
                    $turn,
                    $prompt,
                    $role,
                    $session,
                    $streamCallback,
                    $turnOpts,
                    $goalMaxRounds,
                    $projectId,
                    $messageMeta,
                    $agentCode,
                    $modelCode
                );
            } elseif ($executorKind === 'task_agent') {
                // 显式指定的 Weline_Ai 任务型 Agent：委托 AiRuntimeInterface::executeAgent，
                // 会话/消息/工时仍走本运行时（与 engine 路径同一落库口径）
                $result = $this->runTaskAgentTurn(
                    $turn,
                    $prompt,
                    $role,
                    $session,
                    $projectId,
                    $messageMeta,
                    $agentCode,
                    $modelCode
                );
            } elseif ($goalLoop) {
                $result = $this->runGoalLoop($engine, $prompt, $role, $session, $streamCallback, $turnOpts, $goalMaxRounds);
            } else {
                $result = $engine->execute(
                    $prompt,
                    $role,
                    $session,
                    is_callable($streamCallback) ? $streamCallback : null,
                    $turnOpts
                );
            }
        } catch (\Throwable $e) {
            $isStop = $e instanceof \Weline\Framework\Runtime\Resumable\TaskStopRequestedException
                || $e instanceof \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException;
            $this->markTurnActivity(
                $session,
                $isStop ? 'cancelled' : 'failed'
            );
            $ledger->finishWork($worklogId, null, 'failed', '执行异常：' . $e->getMessage());
            $ledger->track('turn_failed', [
                'project_id' => $projectId,
                'ref_type' => AgentLedgerService::REF_TURN,
                'actor_role_id' => (int)$role->getId(),
                'actor_agent_code' => $agentCode,
                'summary' => '会话回合失败：' . mb_substr($e->getMessage(), 0, 160),
                'payload' => ['session_id' => (int)$session->getId(), 'worklog_id' => $worklogId],
            ]);
            throw $e;
        } finally {
            // 组织外 @ 应答：确定性回复不依赖主回合成败——无论执行器
            // 成功/异常都补写（回合结束后以被 @ 角色身份落库 + mention_reply 事件）
            $this->flushMentionContextReplies($session, $contextReplies, $turn);
        }

        $ok = (bool)($result->success ?? false);

        // 角色自优化：工具受控失败也是运行时踩坑；按方法抽象沉淀，成功/失败回合都收割。
        $this->harvestToolFailureLessons((int)$role->getId(), (int)$session->getId(), (int)floor($turnStarted));

        // P5 反思闭环：解析模型输出的 <!--SOP:key--> / <!--REFLECT:摘要--> 标记，
        // 沉淀为项目知识（SOP 去重复用）与轨迹事件
        if ($ok) {
            $this->harvestReflection($projectId, (string)($result->content ?? ''), [
                'role_id' => (int)$role->getId(),
                'agent_code' => $agentCode,
                'session_id' => (int)$session->getId(),
                'prompt' => $prompt,
            ]);
            // 相互通知（mention-grouped-dispatch §5.2/T3）：智能体输出中的
            // @role:code/@agent:code 反向派单，深度+1 防环（默认 queue 不打断）
            $this->maybeAgentReverseNotify($turn, $session, $project, $role, $agentCode, $result, $mentionDepth);
        }

        $actualMinutes = max(1, (int)ceil((microtime(true) - $turnStarted) / 60));
        // BUG-213（2026-12-01 R101）：非异常失败路径（iteration-cap/幻觉/空成功
        // 判死等 AgentResult::failure 返回）的 error 字段从未进账本——finishWork
        // 恒写「回合未成功」、trajectory payload 零 error 键，7 天 222 例
        // turn_failed 空错误串（占全聚类首位）= 失败原因完全不可挖矿不可问诊。
        // 异常路径（catch 分支）本就带 error，这里补齐非异常路径同口径。
        $resultError = $ok ? '' : trim((string)($result->error ?? ''));
        $failureDetail = $ok ? null : ('回合未成功' . ($resultError !== '' ? '：' . mb_substr($resultError, 0, 200) : ''));
        $ledger->finishWork($worklogId, $actualMinutes, $ok ? 'done' : 'failed', $failureDetail);
        $payload = [
            'session_id' => (int)$session->getId(),
            'worklog_id' => $worklogId,
            'actual_minutes' => $actualMinutes,
        ];
        if (!$ok && $resultError !== '') {
            $payload['error'] = AgentEventBus::clip($resultError);
        }
        if (!$ok && (int)($result->iterations ?? 0) > 0) {
            $payload['iterations'] = (int)$result->iterations;
        }
        $ledger->track($ok ? 'turn_done' : 'turn_failed', [
            'project_id' => $projectId,
            'ref_type' => AgentLedgerService::REF_TURN,
            'actor_role_id' => (int)$role->getId(),
            'actor_agent_code' => $agentCode,
            'summary' => ($ok ? '会话回合完成：' : '会话回合失败：') . mb_substr($prompt, 0, 100),
            'payload' => $payload,
        ]);

        // 侧栏活动水位：回合结束 → done/failed（供「工作完成/异常」色点判定）
        $this->markTurnActivity($session, $ok ? 'done' : 'failed');

        // token 用量回显（OPS usage 对齐）：本回合模型调用估算聚合 → 末条助手消息
        if ($ok) {
            $this->stampTurnTokenUsage($session, $usageMarkId, $msgMarkId, (string)($result->modelCode ?? $modelCode));
        }

        return $result;
    }

    /**
     * R273：@产出物+发布意图 确定性短路。
     *
     * 触发条件（全部满足，宁缺毋滥）：
     *  1. 非派单内部回合（skip_mentions 空）——派单 worker 回合里的产物引用绝不能递归触发；
     *  2. mentions 含 type=deliverable 条目；
     *  3. 同一批 mentions 无 role/agent 条目——@角色 本身是显式派单语义，交给正常派单链；
     *  4. 消息文本含发布意图词（发布/上架/上线/publish），且不是纯讨论语境（含「讨论/聊聊/分析/为什么/怎么样」时仅当无发布词命中才算非意图——有发布词即意图优先）。
     *
     * 行为：逐产物调用 DeliverablePublishService::publish（平台词从文本解析，如「发到小红书」），
     * 用户消息+助手确认消息落库（与正常回合同口径），内容经 stream_callback/chunk 流给前端，
     * 返回成功 AgentResult 短路 LLM 回合。未命中条件返回 null 走正常流程。
     */
    private function maybePublishDeliverableIntent(
        array $turn,
        AgentChatSession $session,
        AgentRole $role,
        int $projectId,
        array $messageMeta,
        string $prompt
    ): ?\Weline\Ai\Agent\AgentResult {
        if (!empty($turn['skip_mentions']) || !empty($turn['goal_loop'])) {
            return null;
        }
        $mentions = $turn['mentions'] ?? null;
        if (!is_array($mentions) || $mentions === []) {
            return null;
        }
        $deliverableIds = [];
        foreach ($mentions as $m) {
            if (!is_array($m)) {
                continue;
            }
            $type = strtolower(trim((string)($m['type'] ?? '')));
            if ($type === 'role' || $type === 'agent') {
                return null; // 显式派单语义优先，不截胡
            }
            if ($type === 'deliverable') {
                $id = (int)($m['id'] ?? 0);
                if ($id > 0) {
                    $deliverableIds[$id] = $id;
                }
            }
        }
        if ($deliverableIds === []) {
            return null;
        }
        // 发布意图判定：发布/上架/上线/publish 命中即意图（弱讨论词不否决——用户同时说
        // 「分析下然后发布」仍是发布意图；纯讨论无发布词根本不命中）
        $intentPattern = '/发布|上架|上线|publish/iu';
        if (preg_match($intentPattern, $prompt) !== 1) {
            return null;
        }
        // 平台词解析（可选）：发到/发布到/发在 + 平台名（2-12字符，中英文数字）
        $platform = '';
        if (preg_match('/(?:发布到|发到|发在|上架到|发布在)\s*([A-Za-z0-9一-龥]{1,12})/u', $prompt, $pm) === 1) {
            $candidate = trim((string)$pm[1]);
            // 截到「平台/上/吧/去」等语气尾巴之前的干净词
            $candidate = (string)preg_replace('/(?:平台|上|吧|去|里|中)+$/u', '', $candidate);
            if ($candidate !== '' && mb_strlen($candidate) <= 12) {
                $platform = $candidate;
            }
        }

        $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
        $publishService = ObjectManager::getInstance(DeliverablePublishService::class);
        $deliverableService = ObjectManager::getInstance(DeliverableService::class);

        // 用户消息落库（与正常回合同一口径——历史完整性）
        try {
            $sm->addMessage($session, AgentChatMessage::ROLE_USER, $prompt, [], '', '', $messageMeta);
        } catch (\Throwable) {
        }

        $lines = [];
        $anyDispatched = false;
        foreach ($deliverableIds as $dlvId) {
            $item = null;
            try {
                $item = $deliverableService->getById($dlvId);
            } catch (\Throwable) {
            }
            if ($item === null) {
                $lines[] = '❌ 产物 #' . $dlvId . ' 不存在或已删除，无法发布';
                continue;
            }
            $name = (string)($item['name'] ?? ('#' . $dlvId));
            $status = (string)($item['status'] ?? '');
            if ($status === AgentDeliverable::STATUS_PUBLISHED) {
                $lines[] = 'ℹ️ 产物「' . $name . '」已是已发布状态，无需重复发布';
                continue;
            }
            if ($status === AgentDeliverable::STATUS_ARCHIVED) {
                $lines[] = '⚠️ 产物「' . $name . '」已归档，请先在产物面板取消归档再发布';
                continue;
            }
            $instruction = $platform !== '' ? '把产物发布到「' . $platform . '」平台' : '';
            try {
                $res = $publishService->publish($dlvId, $projectId, $instruction, $platform);
            } catch (\Throwable $e) {
                $lines[] = '❌ 产物「' . $name . '」发布派单异常：' . mb_substr($e->getMessage(), 0, 120);
                continue;
            }
            if (!($res['success'] ?? false)) {
                $lines[] = '❌ 产物「' . $name . '」发布派单失败：' . (string)($res['msg'] ?? '未知原因');
                continue;
            }
            $anyDispatched = true;
            $lines[] = '🚀 已派单给「' . $this->publishRoleNameOf($res) . '」发布产物「' . $name . '」'
                . ($platform !== '' ? '到平台「' . $platform . '」' : '')
                . '（任务 #' . (int)($res['task_id'] ?? 0) . '）。'
                . '发布进度可在产物面板实时查看：派单中→发布中→已发布/失败，完成后产物状态与平台标签自动更新。';
        }
        if ($lines === []) {
            return null; // 理论上到不了——防御：无产物可处理时回退正常回合
        }
        $content = implode("\n", $lines);

        // 助手确认消息落库 + 流式直出（短路与正常回合 UX 一致）
        try {
            $sm->addMessage(
                $session,
                AgentChatMessage::ROLE_ASSISTANT,
                $content,
                [],
                '',
                '',
                array_merge($messageMeta, ['kind' => 'deliverable_publish_dispatch'])
            );
        } catch (\Throwable) {
        }
        $streamCallback = $turn['stream_callback'] ?? null;
        if (is_callable($streamCallback)) {
            try {
                $streamCallback($content);
            } catch (\Throwable) {
            }
        } else {
            $onEvent = $turn['on_event'] ?? null;
            if (is_callable($onEvent)) {
                try {
                    $onEvent('chunk', ['content' => $content]);
                } catch (\Throwable) {
                }
            }
        }
        $this->markTurnActivity($session, 'done');

        return new \Weline\Ai\Agent\AgentResult(
            content: $content,
            success: true,
            agentCode: (string)($messageMeta['agent_code'] ?? ''),
            modelCode: (string)($messageMeta['model_code'] ?? '')
        );
    }

    /** @param array{role_code?:string} $res 派单结果（role_name 需按 code 另查，失败时回退 code/空） */
    private function publishRoleNameOf(array $res): string
    {
        $code = trim((string)($res['role_code'] ?? ''));
        if ($code === '') {
            return '发布者';
        }
        try {
            $row = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, $code)
                ->limit(1)
                ->select()->fetchArray();
            $first = is_array($row) ? ($row[0] ?? null) : null;
            if (is_array($first)) {
                $name = trim((string)($first[AgentRole::schema_fields_NAME] ?? ''));
                if ($name !== '') {
                    return $name;
                }
            }
        } catch (\Throwable) {
        }
        return $code;
    }

    /** 会话当前最大 usage_id（回合前水位；无记录=0） */
    private function peekUsageId(int $sessionId): int
    {
        if ($sessionId <= 0) {
            return 0;
        }
        try {
            $rows = ObjectManager::getInstance(AgentUsageRecord::class)
                ->reset()->clearQuery()
                ->where(AgentUsageRecord::schema_fields_SESSION_ID, $sessionId)
                ->order(AgentUsageRecord::schema_fields_USAGE_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            return (int)($rows[0][AgentUsageRecord::schema_fields_USAGE_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 聚合水位之后本会话的用量记录，写回水位之后最后一条助手消息。
     * 失败/空记录静默跳过——用量展示是观测性增强，不影响回合结果。
     */
    private function stampTurnTokenUsage(AgentChatSession $session, int $usageMarkId, int $msgMarkId, string $modelCode): void
    {
        $sessionId = (int)$session->getId();
        if ($sessionId <= 0) {
            return;
        }
        try {
            $rows = ObjectManager::getInstance(AgentUsageRecord::class)
                ->reset()->clearQuery()
                ->where(AgentUsageRecord::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentUsageRecord::schema_fields_USAGE_ID, $usageMarkId, '>')
                ->select()->fetchArray();
            if (!is_array($rows) || $rows === []) {
                return;
            }
            $inputTokens = 0;
            $outputTokens = 0;
            foreach ($rows as $row) {
                // 失败调用同样消耗了输入 tokens，一并计入（诚实口径）
                $inputTokens += (int)($row[AgentUsageRecord::schema_fields_PROMPT_TOKENS] ?? 0);
                $outputTokens += (int)($row[AgentUsageRecord::schema_fields_COMPLETION_TOKENS] ?? 0);
            }
            if ($inputTokens + $outputTokens <= 0) {
                return;
            }
            ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->stampTurnUsage($session, $msgMarkId, $inputTokens, $outputTokens, $modelCode);
        } catch (\Throwable) {
        }
    }

    /** 侧栏活动水位写入（失败静默——观测性数据不阻塞回合） */
    private function markTurnActivity(AgentChatSession $session, string $status): void
    {
        try {
            ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->markSessionActivity($session, $status);
        } catch (\Throwable) {
        }
    }

    /** 心跳续约：刷新 running 会话 activity_at（60s/会话节流在 manager 内） */
    private function touchTurnActivity(AgentChatSession $session): void
    {
        try {
            ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->touchSessionActivity($session);
        } catch (\Throwable) {
        }
    }

    /**
     * 执行器决策（universal-agent-platform §决策表落地）
     *
     * 仅当回合「显式」指定 agent_code（turn.agent_code，前端智能体选择器）
     * 且命中 Weline_Ai 任务型 Agent 目录（active+present）时委托 executeAgent。
     * role.agent_code / 约定 role_<code> 不触发委托——general 等默认角色
     * 绑定的 chat_agent 只是元数据，继续走 AgentEngine 以保留技能/工具面。
     */
    private function resolveExecutorKind(array $turn, string $agentCode): string
    {
        $explicit = trim((string)($turn['agent_code'] ?? ''));
        if ($explicit === '' || $explicit !== $agentCode) {
            return 'engine';
        }
        try {
            $catalog = ObjectManager::getInstance(AgentCatalogService::class);
            $item = $catalog->findByCode($agentCode);
        } catch (\Throwable) {
            return 'engine';
        }
        if (is_array($item) && !empty($item['is_active']) && !empty($item['is_present'])) {
            return 'task_agent';
        }
        return 'engine';
    }

    /**
     * task_agent 委托执行：Weline_Ai AgentInterface::executeAgent
     *
     * 与 engine 路径对齐的契约：
     * - user/assistant 消息落 weline_agent_chat_message（engine 内部自理，
     *   委托路径在此显式落库）；
     * - 文本增量经 turn.stream_callback 透传（chunk 事件 + 响应累计）；
     * - tool_call/tool_result/agent_status 等事件经 turn.on_event 透传；
     * - 返回 \Weline\Ai\Agent\AgentResult 供 runTurn 统一后处理。
     */
    private function runTaskAgentTurn(
        array $turn,
        string $prompt,
        AgentRole $role,
        AgentChatSession $session,
        int $projectId,
        array $messageMeta,
        string $agentCode,
        string $modelCode
    ): \Weline\Ai\Agent\AgentResult {
        $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);

        // 历史先取（不含本条 prompt），再落库 user 消息
        $history = [];
        try {
            foreach ($sm->getMessagesForOpenAI($session, 40) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $r = (string)($m['role'] ?? '');
                $c = (string)($m['content'] ?? '');
                if (($r === 'user' || $r === 'assistant') && $c !== '') {
                    $history[] = ['role' => $r, 'content' => $c];
                }
            }
            $history = array_slice($history, -20);
        } catch (\Throwable) {
            $history = [];
        }

        // 幻觉仿写历史清洗（2026-11-27/28 BUG-15 run4/6 实测立法）：
        // 实例会话跨任务共享，早期模型把工具调用写成 ```json 代码块文本的
        // 幻觉产出（role_x2e_manage/"action":"ask" 等）持久化进历史后成为
        // 回声范例——后续任务模型照抄格式，结构化 tool_calls 永不发出。
        // 纪律 prompt 压不住范例权重，必须在进引擎前把幻觉伪影从 assistant
        // 历史消息中剥除（DB 原文保留，仅净化喂给模型的副本）。
        $history = $this->sanitizeHallucinatedToolText($history);

        $sm->addMessage(
            $session,
            AgentChatMessage::ROLE_USER,
            $prompt,
            [],
            '',
            '',
            $messageMeta
        );

        $params = [
            'role_id' => (int)$role->getId(),
            'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
            'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
            'session_id' => (int)$session->getId(),
            'project_id' => $projectId,
            'context_id' => (string)($session->getData(AgentChatSession::schema_fields_CONTEXT_ID) ?? ''),
            'agent_code' => $agentCode,
            'history_messages' => $history,
        ];
        // 业务上下文透传白名单（建站智能体消费 website_id/mode/account_id 等）
        // BUG-209 配套：exec_tier 必须透传——引擎路径 ask/plan 档滤工具面，
        // task agent 路径此前零消费，档位语义对任务型智能体静默失效。
        foreach (['website_id', 'mode', 'account_id', 'demo_mode', 'max_iterations',
                  'temperature', 'max_tokens', 'timeout', 'allow_zero_balance_provider',
                  'exec_tier'] as $key) {
            if (array_key_exists($key, $turn)) {
                $params[$key] = $turn[$key];
            }
        }
        // 会话绑定网站兜底：turn 未显式给 website_id 时读 session.metadata.website_id
        if (empty($params['website_id'])) {
            $meta = $session->getMetadata();
            $boundWebsite = (int)($meta['website_id'] ?? 0);
            if ($boundWebsite > 0) {
                $params['website_id'] = $boundWebsite;
            }
        }
        // BUG-210（2026-12-01 立法）：system 注入链必须在 task agent 路径重建——
        // work_mode_prompt/knowledge_context/flow_context 此前只进引擎 ContextBuilder，
        // 任务型智能体路径全部静默丢弃：用户选工作模式芯片（专家科学/创意写作等）、
        // 绑定知识库、画布节点上下文，对 chat_agent/coding_agent 全是死开关。
        // 合并语义与 CodingAgent::getSystemPrompt 对齐：override 为最高纪律在前，
        // 工作模式与上下文块按序追加。
        $systemParts = [];
        $systemOverride = trim((string)($turn['system_prompt_override'] ?? ''));
        if ($systemOverride !== '') {
            $systemParts[] = $systemOverride;
        }
        foreach (['work_mode_prompt', 'flow_context', 'knowledge_context'] as $ctxKey) {
            $ctxVal = trim((string)($turn[$ctxKey] ?? ''));
            if ($ctxVal !== '') {
                $systemParts[] = $ctxVal;
            }
        }
        if ($systemParts !== []) {
            $mergedSystem = implode("\n\n", $systemParts);
            $params['system_prompt_override'] = $mergedSystem;
            // Weline_Ai Agent 侧通用约定键（ChatAgent::getSystemPrompt 等消费 system_prompt）
            $params['system_prompt'] = $mergedSystem;
        }

        $onEvent = $turn['on_event'] ?? null;
        $emit = is_callable($onEvent)
            ? static function (string $type, array $data = []) use ($onEvent): void {
                try {
                    $onEvent($type, $data);
                } catch (\Throwable) {
                }
            }
            : null;
        $streamCallback = $turn['stream_callback'] ?? null;
        $heartbeat = $turn['heartbeat'] ?? null;

        // 事件适配：Weline_Ai agent 事件制 → 运行时统一协议
        // - ai_response/chunk 文本增量 → stream_callback（chunk 事件 + 响应累计）
        // - tool_call/tool_result/agent_status 等 → on_event 透传
        // - heartbeat → turn.heartbeat 续约
        $sawStreamedContent = false;
        $aiCallback = static function (string $eventType, array $data = []) use (
            &$sawStreamedContent,
            $streamCallback,
            $emit,
            $heartbeat
        ): bool {
            try {
                switch ($eventType) {
                    case 'ai_response':
                    case 'chunk':
                        $content = (string)($data['content'] ?? '');
                        if ($content === '') {
                            return true;
                        }
                        if ($eventType === 'ai_response') {
                            $sawStreamedContent = true;
                        } elseif ($eventType === 'chunk' && $sawStreamedContent) {
                            // 已流式输出过的 agent 末尾 'chunk' 全量事件跳过，防前端重复渲染
                            return true;
                        }
                        if (is_callable($streamCallback)) {
                            $streamCallback($content);
                        } elseif ($emit !== null) {
                            $emit('chunk', ['chunk' => $content]);
                        }
                        return true;
                    case 'heartbeat':
                        if (is_callable($heartbeat)) {
                            $heartbeat();
                        }
                        return true;
                    case 'tool_call':
                        if ($emit !== null) {
                            $emit('tool_call', [
                                'tool_call_id' => (string)($data['id'] ?? ''),
                                'skill_code' => (string)($data['name'] ?? $data['tool_name'] ?? ''),
                                'arguments' => is_string($data['arguments'] ?? null)
                                    ? $data['arguments']
                                    : json_encode($data['arguments'] ?? [], JSON_UNESCAPED_UNICODE),
                            ]);
                        }
                        return true;
                    case 'tool_result':
                        if ($emit !== null) {
                            $emit('tool_result', [
                                'tool_call_id' => (string)($data['id'] ?? ''),
                                'skill_code' => (string)($data['name'] ?? $data['tool_name'] ?? ''),
                                'success' => !isset($data['error']),
                                'result' => $data['result'] ?? null,
                                'error' => $data['error'] ?? null,
                            ]);
                        }
                        return true;
                    default:
                        if ($emit !== null) {
                            $emit($eventType, $data);
                        }
                        return true;
                }
            } catch (\Throwable) {
                return true;
            }
        };

        $runtime = ObjectManager::getInstance(AiRuntimeInterface::class);
        $apiResult = $runtime->executeAgent(
            $agentCode,
            $prompt,
            $modelCode !== '' ? $modelCode : null,
            $params,
            $aiCallback
        );

        // Api\AgentResult → Agent\AgentResult（runTurn 返回契约）
        $result = new \Weline\Ai\Agent\AgentResult(
            (string)($apiResult->content ?? ''),
            is_array($apiResult->toolCalls ?? null) ? $apiResult->toolCalls : [],
            (int)($apiResult->iterations ?? 0),
            is_array($apiResult->messages ?? null) ? $apiResult->messages : [],
            (bool)($apiResult->success ?? true),
            $apiResult->error ?? null,
            $agentCode,
            (string)($apiResult->modelCode ?? $modelCode)
        );

        // BUG-206 配套（信标立法与 BUG-146 引擎路径同口径）：「目标达成」是 goal-loop
        // 终止信标、机器内部协议——goalDoneMark 旗标在净化前取样（宽口径 str_contains），
        // 落库/回放的 content 无条件剥除信标，用户可见面零机器协议外露。
        if (trim((string)$result->content) !== '') {
            $preStrip = (string)$result->content;
            if (str_contains($preStrip, self::GOAL_DONE_MARK)) {
                $result->goalDoneMark = true;
            }
            $result->content = $this->stripGoalDoneMarkText($preStrip);
        }

        // 落库语义（BUG-61）：
        // - 失败回合：错误说明行（meta finish=error）——与 engine 路径同口径，
        //   回合不蒸发、回放/详情页可读；部分产出的 content 附在说明后。
        // - 成功但真空（零 content 零 toolCalls）：不落——幽灵账本行只会污染回放。
        // - 工具载体行（content 空+toolCalls 非空）：照常落（OpenAI 回放必需结构）。
        $taskContent = (string)$result->content;
        $taskToolCalls = is_array($result->toolCalls) ? $result->toolCalls : [];
        if (!$result->success) {
            $note = '⚠ 回合失败：' . (string)($result->error ?: '未知错误');
            if (trim($taskContent) !== '') {
                $note .= "\n\n（失败前的部分输出）\n" . $taskContent;
            }
            $failMeta = is_array($messageMeta) ? $messageMeta : [];
            $failMetaJson = is_array($failMeta['meta_json'] ?? null) ? $failMeta['meta_json'] : [];
            $failMetaJson['finish'] = 'error';
            $failMeta['meta_json'] = $failMetaJson;
            try {
                $sm->addMessage(
                    $session,
                    AgentChatMessage::ROLE_ASSISTANT,
                    $note,
                    $taskToolCalls,
                    '',
                    '',
                    $failMeta
                );
            } catch (\Throwable) {
            }
        } elseif (trim($taskContent) !== '' || $taskToolCalls !== []) {
            $sm->addMessage(
                $session,
                AgentChatMessage::ROLE_ASSISTANT,
                $taskContent,
                $taskToolCalls,
                '',
                '',
                $messageMeta
            );
        }

        return $result;
    }

    /** 角色解析：role_id > role_code > 会话默认 > is_default > 首个启用角色 */
    public function resolveRole(array $turn): AgentRole
    {
        $roleId = (int)($turn['role_id'] ?? 0);
        $roleCode = trim((string)($turn['role_code'] ?? ''));

        if ($roleId > 0) {
            $role = $this->loadRole($roleId);
            if ($role) {
                return $role;
            }
        }
        if ($roleCode !== '') {
            $role = $this->findRoleByCode($roleCode);
            if ($role) {
                return $role;
            }
        }

        // 会话默认角色
        $sessionId = (int)($turn['session_id'] ?? 0);
        if ($sessionId > 0) {
            try {
                $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
                $session = $sm->getSession($sessionId);
                if ($session) {
                    $defaultRoleId = (int)$session->getData(AgentChatSession::schema_fields_DEFAULT_ROLE_ID);
                    if ($defaultRoleId <= 0) {
                        $defaultRoleId = (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID);
                    }
                    if ($defaultRoleId > 0) {
                        $role = $this->loadRole($defaultRoleId);
                        if ($role) {
                            return $role;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        // 默认角色
        $role = $this->findDefaultRole();
        if ($role === null) {
            throw new \RuntimeException('No active agent role found');
        }
        return $role;
    }

    /** 项目解析：project_id > project_key；0/缺省 = 个人会话（无项目边界） */
    public function resolveProject(array $turn): ?AgentProject
    {
        $projectId = (int)($turn['project_id'] ?? 0);
        $projectKey = trim((string)($turn['project_key'] ?? ''));
        if ($projectId <= 0 && $projectKey === '') {
            return null;
        }

        try {
            $prototype = ObjectManager::getInstance(AgentProject::class);
        } catch (\Throwable) {
            return null;
        }

        $project = clone $prototype;
        if ($projectId > 0) {
            $project->load($projectId);
        } else {
            $project->reset()->clearQuery()
                ->where(AgentProject::schema_fields_PROJECT_KEY, $projectKey)
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->find()->fetch();
        }
        if (!$project->getId() || $project->getData(AgentProject::schema_fields_STATUS) !== AgentProject::STATUS_ACTIVE) {
            return null;
        }
        return $project;
    }

    /** 会话解析：session_id 校验归属；否则按 channel/context/project 创建 */
    public function resolveSession(array $turn, AgentRole $role, ?AgentProject $project): AgentChatSession
    {
        $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
        $sessionId = (int)($turn['session_id'] ?? 0);

        if ($sessionId > 0) {
            $session = $sm->getSession($sessionId);
            if (!$session) {
                throw new \RuntimeException("Session {$sessionId} not found");
            }
            // 项目边界校验：会话已绑定项目时，请求必须同项目
            $sessionProjectId = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
            $requestProjectId = $project ? (int)$project->getId() : 0;
            if ($sessionProjectId > 0 && $requestProjectId > 0 && $sessionProjectId !== $requestProjectId) {
                throw new \RuntimeException('Session belongs to a different project');
            }
            // BUG-290：前端归档行明示「发送消息将自动恢复」但后端从未实现——
            // 归档会话继续发消息仍归档态，承诺是空头支票。用户主动发消息=明确的
            // 继续使用意图，复活归档归位（语义对：归档是收纳不是冻结，冻结用删除）。
            // 本方法覆盖全部用户驱动回合入口（postSend/postStream 均经 runTurn）；
            // 机器路径（ScheduleRunner 回合结束后归档）不受影响——下一周期新建会话。
            if ((string)$session->getData(AgentChatSession::schema_fields_STATUS) === AgentChatSession::STATUS_ARCHIVED) {
                $sm->unarchiveSession($session);
            }
            return $session;
        }

        $channel = (string)($turn['channel'] ?? AgentChatSession::CHANNEL_WEB);
        $contextId = trim((string)($turn['context_id'] ?? ''));
        $options = [];
        if ($project) {
            $options['project_id'] = (int)$project->getId();
        }
        $modelCode = trim((string)($turn['model_code'] ?? ''));
        if ($modelCode !== '') {
            $options['default_model_code'] = $modelCode;
        }
        $options['default_role_id'] = (int)$role->getId();

        return $sm->createSession($role, $channel, $contextId, [], $options);
    }

    /** 智能体代码解析：显式 > role.agent_code > 约定 role_<code>；仅作元数据与后续 task-agent 委托依据 */
    public function resolveAgentCode(array $turn, AgentRole $role): string
    {
        $explicit = trim((string)($turn['agent_code'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $bound = trim((string)$role->getData(AgentRole::schema_fields_AGENT_CODE));
        if ($bound !== '') {
            return $bound;
        }
        return 'role_' . (string)$role->getData(AgentRole::schema_fields_CODE);
    }

    /** @return list<string> */
    public function resolveSkillCodes(AgentRole $role): array
    {
        try {
            $resolver = $this->capabilityResolver ?? ObjectManager::getInstance(EffectiveCapabilityResolver::class);
            return $resolver->resolveSkillCodes($role);
        } catch (\Throwable) {
            return $role->getSkills();
        }
    }

    /**
     * 团队 @派单前置处理（P4 + mention-grouped-dispatch）
     *
     * 结构化 mentions（菜单点选，含 delivery 模式）与文本 @role:code/@agent:code
     * 兜底统一走 TeamDispatchService::dispatchMention，全部 @ 操作落
     * weline_agent_mention 审计；同步档结果文本以「团队派单结果」追加到 prompt
     * 供当前角色汇总。skip_mentions 防止派单回合递归派单。
     *
     * 项目裁决下沉到 dispatchMention：mention.project_id 显式优先（@菜单「项目」
     * 分组点选），否则来源会话/本回合项目；均无 → 组织外 needs_context 应答，
     * context_reply 经 $contextReplies 带出，由 runTurn 回合结束后落库。
     *
     * @param list<array<string,mixed>> $contextReplies 出参：组织外 @ 应答负载
     */
    private function resolveTeamDispatches(array $turn, string $prompt, AgentChatSession $session, ?AgentProject $project, int $mentionDepth = 0, array &$contextReplies = []): string
    {
        if (!empty($turn['skip_mentions'])) {
            return $prompt;
        }
        $sessionProjectId = (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
        $turnProjectId = $project ? (int)$project->getId() : 0;
        // mention.project_id 归一兜底：显式 > 会话 > 本回合项目；0 = 无项目上下文
        $mentionBaseProjectId = $sessionProjectId > 0 ? $sessionProjectId : $turnProjectId;

        try {
            $dispatcher = ObjectManager::getInstance(TeamDispatchService::class);
        } catch (\Throwable) {
            return $prompt;
        }

        $sessionId = (int)$session->getId();
        $createdBy = 'session_' . $sessionId;
        $results = [];
        $covered = []; // "roleId:agentCode" 结构化已派单目标 → 文本兜底去重
        $coveredLabels = []; // 结构化 mention 的展示 label → 纯文本 @词扫描豁免（防双派）

        // 派单内容：菜单点选时 prompt 保留 @label 原文（实例侧看得见点了谁）；
        // 文本兜底剥掉 @role:code/@agent:code 语法
        $textDispatchPrompt = trim((string)preg_replace('/@(role|agent):[A-Za-z0-9_-]+\s*/', '', $prompt));
        if ($textDispatchPrompt === '') {
            $textDispatchPrompt = '请处理以下请求：' . $prompt;
        }
        $emitFn = $turn['on_event'] ?? null;

        // 1) 结构化 mentions（菜单点选 = 一等派单输入）
        $structured = $turn['mentions'] ?? null;
        if (is_array($structured)) {
            foreach (array_slice($structured, 0, 20) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $type = strtolower(trim((string)($m['type'] ?? '')));
                if (!in_array($type, ['role', 'agent', 'kb', 'file', 'project'], true)) {
                    continue;
                }
                $mention = [
                    'type' => $type,
                    'id' => (int)($m['id'] ?? 0),
                    'code' => (string)($m['code'] ?? ''),
                    'role_id' => (int)($m['role_id'] ?? 0),
                    'project_id' => (int)($m['project_id'] ?? 0),
                    'label' => (string)($m['label'] ?? ''),
                ];
                if (array_key_exists('wake', $m)) {
                    $mention['wake'] = $m['wake'];
                }
                $lbl = trim((string)($mention['label'] ?? ''));
                if ($lbl !== '') {
                    $coveredLabels[] = $lbl;
                }
                if ((int)$mention['project_id'] <= 0) {
                    $mention['project_id'] = $mentionBaseProjectId;
                }
                $delivery = in_array($type, ['kb', 'file', 'project'], true)
                    ? ''
                    : strtolower(trim((string)($m['delivery'] ?? $m['mode'] ?? '')));
                $res = $dispatcher->dispatchMention(
                    $sessionId,
                    $mention,
                    $prompt,
                    $delivery,
                    'user',
                    $createdBy,
                    $mentionDepth
                );
                if (!empty($res['context_reply']) && is_array($res['context_reply'])) {
                    $contextReplies[] = $res['context_reply'];
                }
                $coverageKey = $this->mentionCoverageKey($mention);
                if ($coverageKey !== '') {
                    $covered[$coverageKey] = true;
                }
                $results[] = $this->formatMentionDispatchResult($mention, $res);
                $this->emitSyncDispatchResult($emitFn, $mention, $res);
            }
        }

        // 2) 文本 @role:code / @agent:code 兜底（sync 立即执行，同样落审计）
        try {
            $textMentions = $dispatcher->parseMentions($prompt);
        } catch (\Throwable) {
            $textMentions = [];
        }
        foreach ($textMentions as $tm) {
            $mention = $this->textMentionToStructured($tm);
            if ($mention === null) {
                $results[] = "@{$tm['kind']}:{$tm['code']} —— 无法解析目标角色，已跳过";
                continue;
            }
            $mention['project_id'] = $mentionBaseProjectId;
            // 与结构化提及去重：同一 (role,agent) 目标已点选则跳过文本重复派单
            $coverageKey = $this->mentionCoverageKey($mention);
            if ($coverageKey !== '' && isset($covered[$coverageKey])) {
                continue;
            }
            $res = $dispatcher->dispatchMention(
                $sessionId,
                $mention,
                $textDispatchPrompt,
                TeamDispatchService::DELIVERY_SYNC,
                'user',
                $createdBy,
                $mentionDepth
            );
            if (!empty($res['context_reply']) && is_array($res['context_reply'])) {
                $contextReplies[] = $res['context_reply'];
            }
            $results[] = $this->formatMentionDispatchResult($mention, $res);
            $this->emitSyncDispatchResult($emitFn, $mention, $res);
        }

        // 3) 纯文本 @词 就近解析（@名称 → 树中最近角色/智能体；
        //    @role:/@agent: 结构化语法与菜单已点选 label 已豁免，coverageKey 防双派）
        try {
            $nearestOps = ObjectManager::getInstance(SessionOpsService::class);
        } catch (\Throwable) {
            $nearestOps = null;
        }
        if ($nearestOps !== null) {
            foreach ($this->plainMentionTokens($prompt, $coveredLabels) as $tok) {
                $nm = null;
                try {
                    $nm = $nearestOps->resolveMentionNearest($tok, $mentionBaseProjectId);
                } catch (\Throwable) {
                }
                if ($nm === null) {
                    $results[] = "@{$tok} —— 未找到匹配的角色/智能体，已跳过";
                    continue;
                }
                $mention = [
                    'type' => (string)$nm['type'],
                    'id' => (int)$nm['role_id'],
                    'role_id' => (int)$nm['role_id'],
                    'code' => (string)($nm['code'] ?? ''),
                    'label' => (string)($nm['label'] ?? ''),
                    'project_id' => $mentionBaseProjectId,
                ];
                $coverageKey = $this->mentionCoverageKey($mention);
                if ($coverageKey !== '' && isset($covered[$coverageKey])) {
                    continue;
                }
                $res = $dispatcher->dispatchMention(
                    $sessionId,
                    $mention,
                    $textDispatchPrompt,
                    TeamDispatchService::DELIVERY_SYNC,
                    'user',
                    $createdBy,
                    $mentionDepth
                );
                if (!empty($res['context_reply']) && is_array($res['context_reply'])) {
                    $contextReplies[] = $res['context_reply'];
                }
                $results[] = $this->formatMentionDispatchResult($mention, $res);
                $this->emitSyncDispatchResult($emitFn, $mention, $res);
            }
        }

        if ($results === []) {
            return $prompt;
        }
        $emit = $turn['on_event'] ?? null;
        if (is_callable($emit)) {
            foreach ($results as $line) {
                try {
                    $emit('team_dispatch', ['line' => $line]);
                } catch (\Throwable) {
                }
            }
        }

        // 决策点就近引导（dispatch-relay-identity）：系统提示里的身份纪律离决策点
        // 太远，弱模型实测仍扮演被派单角色；在结果块尾部直接立法——本回合只确认
        // 派单，执行回报稍后由转述回合呈现。
        $hasQueued = false;
        foreach ($results as $line) {
            if (str_contains((string)$line, '已排队') || str_contains((string)$line, '队列消费中')) {
                $hasQueued = true;
                break;
            }
        }
        $tail = $hasQueued
            ? "\n（主持人守则：以上任务正在由被 @ 角色本人异步执行。你只需用一两句向用户确认派单已发出、结果稍后由你转述；禁止代替该角色回答任务内容，禁止以第一人称扮演它。）"
            : "\n（主持人守则：以上是被 @ 角色的真实执行回报。请用第三人称向用户转述要点并点名来源角色；禁止以第一人称扮演它。）";
        return $prompt . "\n\n【团队派单结果】\n" . implode("\n", $results) . $tail;
    }

    /**
     * 组织外 @ 应答落库：以被 @ 目标角色/智能体身份写 assistant 消息
     * （回合结束后补写，保证会话顺序为 user → assistant → 该角色应答），
     * 并向 on_event 推送 mention_reply 供前端即时渲染。
     *
     * @param list<array<string,mixed>> $replies dispatchMention 返回的 context_reply 集合
     */
    private function flushMentionContextReplies(AgentChatSession $session, array $replies, array $turn): void
    {
        if ($replies === []) {
            return;
        }
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
        } catch (\Throwable) {
            return;
        }
        $onEvent = $turn['on_event'] ?? null;
        foreach ($replies as $reply) {
            if (!is_array($reply)) {
                continue;
            }
            $text = trim((string)($reply['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            try {
                $sm->addMessage(
                    $session,
                    AgentChatMessage::ROLE_ASSISTANT,
                    $text,
                    [],
                    '',
                    '',
                    [
                        'role_id' => (int)($reply['role_id'] ?? 0),
                        'agent_code' => (string)($reply['agent_code'] ?? ''),
                        'meta_json' => [
                            'kind' => 'mention_context_reply',
                            'mention_id' => (int)($reply['mention_id'] ?? 0),
                        ],
                    ]
                );
            } catch (\Throwable) {
                continue;
            }
            if (is_callable($onEvent)) {
                try {
                    $onEvent('mention_reply', [
                        'role_name' => (string)($reply['role_name'] ?? ''),
                        'role_code' => (string)($reply['role_code'] ?? ''),
                        'agent_code' => (string)($reply['agent_code'] ?? ''),
                        'text' => $text,
                        'mention_id' => (int)($reply['mention_id'] ?? 0),
                    ]);
                } catch (\Throwable) {
                }
            }
        }
    }

    /** 文本 @role:code/@agent:code → dispatchMention 结构（role_id + agent code） */
    private function textMentionToStructured(array $tm): ?array
    {
        $kind = (string)($tm['kind'] ?? '');
        $code = (string)($tm['code'] ?? '');
        if ($kind === 'agent') {
            $roleCode = $this->resolveRoleCodeByAgent($code);
            if ($roleCode === '') {
                return null;
            }
            $role = $this->findRoleByCode($roleCode);
            if (!$role) {
                return null;
            }
            return [
                'type' => 'agent',
                'code' => $code,
                'role_id' => (int)$role->getId(),
                'label' => $code,
            ];
        }
        $role = $this->findRoleByCode($code);
        if (!$role) {
            return null;
        }
        return [
            'type' => 'role',
            'role_id' => (int)$role->getId(),
            'label' => $code,
        ];
    }

    /**
     * 提示词中的纯文本 @词（@名称 就近解析输入）。
     *
     * 豁免：@role:/@agent:/@kb:/@file: 结构化语法、菜单已点选的 @label 原文、
     * 单词内 @（邮箱/账号，@ 前为字母数字下划线或 CJK 字时不触发）、<2 字符词。
     *
     * @param list<string> $skipLabels 结构化 mention 的展示 label
     * @return list<string>
     */
    private function plainMentionTokens(string $prompt, array $skipLabels = []): array
    {
        $scan = (string)preg_replace('/@(role|agent|kb|file):[A-Za-z0-9_-]+/i', ' ', $prompt);
        foreach ($skipLabels as $lb) {
            $lb = trim((string)$lb);
            if ($lb !== '') {
                // @label 后不得再接词字符，避免「@总监」label 误掩码「@总监助」
                $scan = (string)preg_replace('/@' . preg_quote($lb, '/') . '(?![\p{L}\p{N}_])/u', ' ', $scan);
            }
        }
        if (!preg_match_all('/(?<![\p{L}\p{N}_])@([\p{L}\p{N}_][\p{L}\p{N}_\-]*)/u', $scan, $m)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($m[1] as $tok) {
            $tok = trim((string)$tok);
            if (mb_strlen($tok) < 2 || isset($seen[$tok])) {
                continue;
            }
            $seen[$tok] = true;
            $out[] = $tok;
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    /** dispatchMention 结果 → 「团队派单结果」上下文行 */
    private function formatMentionDispatchResult(array $mention, array $res): string
    {
        $label = trim((string)($mention['label'] ?? ''));
        if ($label === '') {
            $label = '@' . (string)($mention['type'] ?? '');
        }
        if (empty($res['success'])) {
            return "{$label} ⇒ 派单失败：" . (string)($res['error'] ?? 'unknown');
        }
        if (($res['status'] ?? '') === AgentMention::STATUS_NEEDS_CONTEXT) {
            return "{$label} ⇒ 组织外缺项目上下文，已回复缺失信息清单";
        }
        if (empty($res['dispatched'])) {
            return "{$label} ⇒ 已记录（非派单目标）";
        }
        $status = (string)($res['status'] ?? '');
        $taskId = (int)($res['task_id'] ?? 0);
        return match ($status) {
            AgentTask::STATUS_QUEUED => "{$label} ⇒ 已排队（任务 #{$taskId}，队列消费中）",
            'guided' => "{$label} ⇒ 已引导（写入实例会话上下文）",
            AgentTask::STATUS_CANCELLED => "{$label} ⇒ 已被打断",
            AgentTask::STATUS_DONE => "{$label} ⇒ " . mb_substr((string)($res['result'] ?? ''), 0, 2000),
            default => "{$label} ⇒ " . ($status !== '' ? "状态 {$status}：" : '')
                . mb_substr((string)($res['result'] ?? $res['error'] ?? ''), 0, 2000),
        };
    }

    /**
     * sync/interrupt 档派单结果实时回流：dispatchMention 同步执行完即返回，
     * 这里把结果以 dispatch_result 事件推给前端即时渲染「协作气泡」。
     * queue/guide/needs_context 不在此发——queue 由 writebackResult 落 system
     * 消息 + 前端轮询呈现，guide 无执行结果，needs_context 已有 mention_reply。
     */
    private function emitSyncDispatchResult(mixed $emit, array $mention, array $res): void
    {
        if (!is_callable($emit) || empty($res['dispatched'])) {
            return;
        }
        $status = (string)($res['status'] ?? '');
        if (in_array($status, [AgentTask::STATUS_QUEUED, 'guided', AgentMention::STATUS_NEEDS_CONTEXT], true)) {
            return;
        }
        $label = trim((string)($mention['label'] ?? ''));
        if ($label === '') {
            $label = '@' . (string)($mention['type'] ?? '');
        }
        $taskId = (int)($res['task_id'] ?? 0);
        $statusText = match ($status) {
            AgentTask::STATUS_DONE => '完成',
            AgentTask::STATUS_CANCELLED => '已被打断',
            default => '失败：' . mb_substr((string)($res['error'] ?? 'unknown'), 0, 200),
        };
        $excerpt = $status === AgentTask::STATUS_DONE
            ? mb_substr(trim((string)($res['result'] ?? '')), 0, 1500)
            : '';
        $text = "【团队派单结果】{$label}（任务 #{$taskId}，{$statusText}）" . ($excerpt !== '' ? "\n" . $excerpt : '');
        try {
            $emit('dispatch_result', [
                'text' => $text,
                'task_id' => $taskId,
                'status' => $status,
                'label' => $label,
            ]);
        } catch (\Throwable) {
        }
    }

    /** 结构化 mention → 覆盖键 "roleId:agentCode"（role 型按 leader 落点；去重用） */
    private function mentionCoverageKey(array $m): string
    {
        $type = strtolower(trim((string)($m['type'] ?? '')));
        $roleId = (int)($m['role_id'] ?? $m['id'] ?? 0);
        if ($roleId <= 0 || !in_array($type, ['role', 'agent'], true)) {
            return '';
        }
        try {
            $role = $this->loadRole($roleId);
            if (!$role) {
                return '';
            }
            if ($type === 'agent') {
                return $roleId . ':' . trim((string)($m['code'] ?? ''));
            }
            $resolver = ObjectManager::getInstance(RoleAgentResolver::class);
            $target = $resolver->resolveLeaderTarget($role);
            return $roleId . ':' . (string)$target['agent_code'];
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 相互通知（T3）：智能体输出中的 @role:code/@agent:code 反向派单。
     * 仅项目会话生效；深度上限 MAX_MENTION_DEPTH；默认 queue（不打断目标实例）；
     * 自通知（目标=本角色）跳过防自环。
     */
    private function maybeAgentReverseNotify(
        array $turn,
        AgentChatSession $session,
        ?AgentProject $project,
        AgentRole $role,
        string $agentCode,
        \Weline\Ai\Agent\AgentResult $result,
        int $mentionDepth
    ): void {
        if ($mentionDepth >= TeamDispatchService::MAX_MENTION_DEPTH) {
            return;
        }
        $projectId = $project ? (int)$project->getId() : (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID);
        if ($projectId <= 0) {
            return;
        }
        $content = trim((string)($result->content ?? ''));
        if ($content === '' || !str_contains($content, '@')) {
            return;
        }
        // 剔除代码块再解析，避免示例文本误触发派单
        $scanText = (string)preg_replace('/```.*?```/su', '', $content);
        try {
            $dispatcher = ObjectManager::getInstance(TeamDispatchService::class);
            $mentions = $dispatcher->parseMentions($scanText);
        } catch (\Throwable) {
            return;
        }
        if ($mentions === []) {
            return;
        }

        $actorLabel = (string)$role->getData(AgentRole::schema_fields_NAME) ?: $agentCode;
        $excerpt = mb_substr($content, 0, 2000);
        $selfRoleId = (int)$role->getId();
        foreach (array_slice($mentions, 0, 5) as $mention) {
            $kind = (string)$mention['kind'];
            $code = (string)$mention['code'];
            $targetCode = $kind === 'agent' ? $this->resolveRoleCodeByAgent($code) : $code;
            if ($targetCode === '') {
                continue;
            }
            try {
                $targetRole = $this->findRoleByCode($targetCode);
            } catch (\Throwable) {
                $targetRole = null;
            }
            if (!$targetRole || (int)$targetRole->getId() === $selfRoleId) {
                continue;
            }
            try {
                $dispatcher->dispatchMention(
                    (int)$session->getId(),
                    ['type' => $kind, 'code' => $code, 'role_id' => (int)$targetRole->getId()],
                    "【智能体互通】{$actorLabel}（{$agentCode}）在会话 #" . (int)$session->getId() . " 的输出中 @ 了你，请处理：\n" . $excerpt,
                    TeamDispatchService::DELIVERY_QUEUE,
                    'agent',
                    $agentCode,
                    $mentionDepth + 1
                );
            } catch (\Throwable) {
            }
        }
    }

    /** @agent:code → role_code 反查（agent_code 绑定在角色上） */
    private function resolveRoleCodeByAgent(string $agentCode): string
    {
        try {
            $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_AGENT_CODE, $agentCode)
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                ->limit(1)
                ->find()->fetch();
            return $role->getId() ? (string)$role->getData(AgentRole::schema_fields_CODE) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /* ---------- P-OPS 对齐：会话配置 / 工作模式 / 执行档位 / KB / 提及 / 图片 ---------- */

    /**
     * 会话运行配置：turn 显式值写回会话 metadata（持久化），返回生效配置。
     * 键：work_mode / exec_tier / kb_ids
     */
    private function resolveSessionConfig(array $turn, AgentChatSession $session, AgentRole $role, int $projectId): array
    {
        $config = [];
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $config = $sm->getSessionConfig($session);
        } catch (\Throwable) {
        }

        $patch = [];
        $turnWorkMode = trim((string)($turn['work_mode'] ?? ''));
        if ($turnWorkMode !== '') {
            // 校验可见范围内可解析才持久化
            try {
                $wm = ObjectManager::getInstance(WorkModeService::class);
                $mode = $wm->resolveMode([$turnWorkMode], $projectId);
                if ($mode !== null) {
                    $patch['work_mode'] = (string)$mode->getData(\Weline\Agent\Model\AgentWorkMode::schema_fields_WORK_MODE_ID);
                }
            } catch (\Throwable) {
            }
        }
        $turnTier = strtolower(trim((string)($turn['exec_tier'] ?? '')));
        if (in_array($turnTier, ['ask', 'plan', 'code'], true)) {
            $patch['exec_tier'] = $turnTier;
        }
        $turnKb = $turn['kb_ids'] ?? null;
        if (is_array($turnKb)) {
            $ids = [];
            foreach ($turnKb as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $patch['kb_ids'] = array_values(array_unique($ids));
        }

        // 流程画布 scope：{flow_id, node_key?} 持久化到会话 metadata，
        // 供 flow.canvas 技能做写权限隔离（节点助手只能动当前节点及下游）
        $turnScope = $turn['flow_scope'] ?? null;
        if (is_string($turnScope) && $turnScope !== '') {
            $decoded = json_decode($turnScope, true);
            $turnScope = is_array($decoded) ? $decoded : null;
        }
        if (is_array($turnScope)) {
            $fsFlowId = (int)($turnScope['flow_id'] ?? 0);
            if ($fsFlowId > 0) {
                $patch['flow_scope'] = [
                    'flow_id' => $fsFlowId,
                    'node_key' => trim((string)($turnScope['node_key'] ?? '')),
                ];
            }
        }

        if ($patch !== []) {
            try {
                $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
                $sm->setSessionConfig($session, $patch);
                $config = array_merge($config, $patch);
            } catch (\Throwable) {
            }
        }
        return $config;
    }

    /**
     * 工作模式解析链：turn 显式 > 会话绑定 > 角色默认 > 项目默认 > 内置默认（专家科学模式）
     */
    private function resolveWorkModePrompt(array $turn, AgentChatSession $session, AgentRole $role, int $projectId, array $sessionConfig): string
    {
        try {
            $wm = ObjectManager::getInstance(WorkModeService::class);
            $refs = [
                trim((string)($turn['work_mode'] ?? '')),
                (string)($sessionConfig['work_mode'] ?? ''),
                (string)$role->getData(AgentRole::schema_fields_WORK_MODE),
                $wm->projectDefaultRef($projectId),
            ];
            $mode = $wm->resolveMode($refs, $projectId);
            return $wm->promptBlock($mode);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 执行档位解析：turn 显式 > 会话绑定 > 角色默认 > code
     */
    private function resolveExecTier(array $turn, AgentChatSession $session, AgentRole $role, array $sessionConfig): string
    {
        $tier = strtolower(trim((string)($turn['exec_tier'] ?? '')));
        if (!in_array($tier, ['ask', 'plan', 'code'], true)) {
            $tier = strtolower(trim((string)($sessionConfig['exec_tier'] ?? '')));
        }
        if (!in_array($tier, ['ask', 'plan', 'code'], true)) {
            // BUG-111（2026-11-30）：角色默认档是无人值守通道（巡检/派单/调度——
            // turn/会话均无显式档位）的唯一决定因子，角色 exec_tier 被改成 plan/ask
            // 即生产力静默腰斩（工具面被滤，模型幻觉干活——生产实测 10 角色被批
            // 改 plan 档零告警）。落角色默认且非 code 时必须可观测：事件账本可反查
            // 「哪个角色、哪条通道在吃角色默认档」。
            $roleTier = strtolower(trim((string)$role->getData(AgentRole::schema_fields_EXEC_TIER)));
            if (in_array($roleTier, ['ask', 'plan'], true)) {
                try {
                    AgentEventBus::dispatch('turn.tier_role_default', [
                        'summary' => '无人值守/未显式档回合落角色默认档 ' . $roleTier,
                        'tier' => $roleTier,
                        'unattended' => !empty($turn['unattended']) || ($turn['channel'] ?? '') === AgentChatSession::CHANNEL_AGENT,
                        'channel' => (string)($turn['channel'] ?? ''),
                    ], [
                        'session_id' => (int)$session->getId(),
                        'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                        'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
                    ]);
                } catch (\Throwable) {
                }
                $tier = $roleTier;
            }
        }
        return in_array($tier, ['ask', 'plan', 'code'], true) ? $tier : 'code';
    }

    /**
     * KB 绑定：turn 显式 > 会话绑定；返回额外纳入检索的项目 id 列表
     */
    private function resolveKbIds(array $turn, AgentChatSession $session, array $sessionConfig): array
    {
        $ids = [];
        $raw = $turn['kb_ids'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        if ($ids === []) {
            foreach ((array)($sessionConfig['kb_ids'] ?? []) as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        // @提及 kb 型候选 = 本轮临时纳入该项目知识检索（不写会话绑定）
        $mentions = $turn['mentions'] ?? null;
        if (is_array($mentions)) {
            foreach ($mentions as $m) {
                if (!is_array($m) || strtolower(trim((string)($m['type'] ?? ''))) !== 'kb') {
                    continue;
                }
                $id = (int)($m['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @提及上下文注记：turn.mentions = [{type: role|kb|file, id, label}]
     * role → 注入角色职责摘要；kb → 记录绑定（kb_ids 已在 resolveKbIds 处理）；
     * file → 项目内文件路径提示。输出注入系统上下文的文本块。
     */
    private function resolveMentionNote(array $turn, AgentChatSession $session, AgentRole $role, int $projectId): string
    {
        $mentions = $turn['mentions'] ?? null;
        if (!is_array($mentions) || $mentions === []) {
            return '';
        }
        $lines = ['【本轮 @ 提及】'];
        foreach (array_slice($mentions, 0, 20) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $type = strtolower(trim((string)($m['type'] ?? '')));
            $label = trim((string)($m['label'] ?? ''));
            $id = (int)($m['id'] ?? 0);
            if ($type === 'role' && $id > 0) {
                try {
                    $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
                    $target = clone $prototype;
                    $target->load($id);
                    if ($target->getId()) {
                        $tName = (string)$target->getData(AgentRole::schema_fields_NAME);
                        $tPrompt = mb_substr(trim((string)$target->getData(AgentRole::schema_fields_SYSTEM_PROMPT)), 0, 400);
                        $lines[] = "- 角色 @{$tName}" . ($label !== '' && $label !== $tName ? "（{$label}）" : '')
                            . "：{$tPrompt}";
                        continue;
                    }
                } catch (\Throwable) {
                }
            }
            if ($type === 'kb' && $id > 0) {
                $lines[] = "- 知识库绑定 project#{$id}" . ($label !== '' ? "（{$label}）" : '') . '：本轮检索已纳入该项目知识';
                continue;
            }
            if ($type === 'file') {
                $path = $label !== '' ? $label : trim((string)($m['path'] ?? ''));
                if ($path !== '') {
                    $lines[] = "- 文件 @{$path}：用户点名参考该文件，请据此检索/读取相关内容";
                    continue;
                }
            }
            // REQ-076：@产出物——把产出物正文注入上下文（截断 1500 字符防爆上下文）
            if ($type === 'deliverable' && $id > 0) {
                try {
                    $dlv = clone ObjectManager::getInstance(AgentDeliverable::class);
                    $dlv->clearData()->load($id);
                    if ($dlv->getId()) {
                        $dName = (string)$dlv->getData(AgentDeliverable::schema_fields_NAME);
                        $dType = (string)$dlv->getData(AgentDeliverable::schema_fields_TYPE);
                        $dContent = trim((string)$dlv->getData(AgentDeliverable::schema_fields_CONTENT));
                        $head = "- 产出物 @{$dName}" . ($dType !== '' ? "（{$dType}）" : '') . '：用户点名参考该产出物';
                        if ($dContent !== '') {
                            $truncated = mb_strlen($dContent) > 1500;
                            $lines[] = $head . '，正文如下' . ($truncated ? '（截断1500字符）' : '') . "：\n"
                                . mb_substr($dContent, 0, 1500);
                        } else {
                            $lines[] = $head . '（无正文内容，可按名称/类型理解用途）';
                        }
                        continue;
                    }
                } catch (\Throwable) {
                }
            }
            if ($label !== '') {
                $lines[] = "- @{$type} {$label}";
            }
        }
        return count($lines) > 1 ? implode("\n", $lines) : '';
    }

    /**
     * 图片白名单清洗：仅放行 data:image/*;base64 与 https?:// 图片 URL，
     * 单图 ≤4MB（dataURL 编码后约 5.6MB 字符内），最多 4 张
     */
    private function sanitizeImages(mixed $images): array
    {
        if (!is_array($images)) {
            return [];
        }
        $clean = [];
        foreach ($images as $img) {
            if (count($clean) >= 4) {
                break;
            }
            if (!is_array($img)) {
                continue;
            }
            $url = trim((string)($img['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $isData = str_starts_with($url, 'data:image/') && str_contains($url, ';base64,');
            $isHttp = preg_match('#^https?://#i', $url) === 1;
            if (!$isData && !$isHttp) {
                continue;
            }
            if ($isData && strlen($url) > 5_500_000) {
                continue;
            }
            $clean[] = [
                'name' => mb_substr(trim((string)($img['name'] ?? 'image')), 0, 120),
                'url' => $url,
            ];
        }
        return $clean;
    }

    /* ---------- 目标循环（OPS goal_loop 对齐） ---------- */

    private const GOAL_DEFAULT_ROUNDS = 8;
    private const GOAL_MAX_ROUNDS = 20;
    // public：跨层协议信标——AgentEngine 净化前置检测（goalDoneMark 旗标）引用同一事实源
    public const GOAL_DONE_MARK = '目标达成';

    private const GOAL_SYSTEM = "【目标循环模式】本条消息是一个需要多轮推进的目标。你每轮结束后，系统会自动\n"
        . "发来「目标循环 · 第 N 轮」继续指令。规则：\n"
        . "- 每轮聚焦一个可验证的小步，证据落盘（文件/命令输出/指标），不空转；\n"
        . "- 收到继续指令时先反思（上轮进展/证据/距离目标的差距），再谨慎推进下一步\n"
        . "（单变量、不跳关卡）；\n"
        . "- 若目标其实一轮之内即可完成（琐碎问答/单步任务）：直接完成它，不要凑轮数，\n"
        . "完成后在结尾单独一行写「" . self::GOAL_DONE_MARK . "」立即结题；\n"
        . "- 目标验收标准全部满足时：输出结题报告（结论/证据/复现/局限/遗留），\n"
        . "最后单独一行写「" . self::GOAL_DONE_MARK . "」——这是循环终止信号；\n"
        . "- 目标已达成而循环仍在继续时：直接输出结题与「" . self::GOAL_DONE_MARK . "」，\n"
        . "禁止表演式查知识库/列目录/翻组织等填充动作；\n"
        . "- 未达成前不要写「" . self::GOAL_DONE_MARK . "」；不要为凑轮数重复已完成的工作。";

    private function goalContinuePrompt(int $nextRound): string
    {
        return "【目标循环 · 第 {$nextRound} 轮】上一轮已结束。现在：\n"
            . "1) 先简短反思：上轮做到了什么、证据是什么、距离目标还差什么；\n"
            . "2) 仔细推进下一步可验证的工作；\n"
            . "3) 若目标验收标准已全部满足：输出结题报告（结论/证据/复现/局限/遗留），\n"
            . "最后单独一行写「" . self::GOAL_DONE_MARK . "」。\n"
            . "未达成就继续干活，不要重复输出「" . self::GOAL_DONE_MARK . "」。";
    }

    private function goalMaxRounds(array $turn): int
    {
        $n = (int)($turn['goal_max_rounds'] ?? 0);
        if ($n <= 0) {
            $n = self::GOAL_DEFAULT_ROUNDS;
        }
        return max(1, min($n, self::GOAL_MAX_ROUNDS));
    }

    /** 目标循环系统块（注入系统提示；与 OPS _GOAL_SYSTEM 同文） */
    public static function goalSystemBlock(): string
    {
        return self::GOAL_SYSTEM;
    }

    /** 一轮即完成短路阈值（字符数）：首轮无工具且回答不长于此值即判琐碎完成 */
    private const GOAL_TRIVIAL_CHARS = 400;

    /**
     * 目标循环执行器（OPS _goal_loop 对齐）：每轮 engine->execute 一次，
     * 轮间追加 [assistant 回复(已由引擎落库), 继续指令] 让模型带着自身进展迭代。
     * 终止：内容含「目标达成」/ 空回复 / 轮数上限 / 一轮即完成短路。
     * 返回聚合 AgentResult（content 按轮拼接，goal 元信息挂 ->goal）。
     *
     * BUG-128（2026-11-30 立法）：goal_loop 终止语义三处缺陷——
     * ① 琐碎任务（一字答案）首轮即已完成，但模型不输出「目标达成」则循环继续，
     *    无活可干的模型开始幻觉性查知识库/列目录填充轮次，烧穿 prompt 预算；
     *    对策：首轮零工具+短回答 → 判一轮即完成直接终止（terminate=trivial_done）。
     * ③ 末轮失败时 return failure 直接丢弃前面所有成功轮的内容——用户看到
     *    正确答案一闪而过，最终呈现却是失败。对策：末轮失败且已有成果时，
     *    聚合保留已成功轮内容，失败信息降级为尾注/goal 元数据（terminate=tail_error）。
     *
     * （不设「连续零工具熔断」：长文生成类目标循环以纯文本逐轮推进是合法
     * 用例——首轮起草/后续润色全程零工具，任何按轮数/连续性的硬熔断都会
     * 误杀主干场景；纯文本漫游的上限成本由 max_rounds 天然封顶。）
     */
    private function runGoalLoop(
        AgentEngine $engine,
        string $prompt,
        AgentRole $role,
        AgentChatSession $session,
        mixed $streamCallback,
        array $turnOpts,
        int $maxRounds
    ): \Weline\Ai\Agent\AgentResult {
        $cb = is_callable($streamCallback) ? $streamCallback : null;
        $curPrompt = $prompt;
        $contents = [];
        $last = null;
        $done = false;
        $terminate = '';
        $tailError = '';
        for ($round = 1; $round <= $maxRounds; $round++) {
            if ($round > 1) {
                $this->emitTurnEvent($turnOpts, 'goal_round', ['round' => $round, 'max' => $maxRounds]);
                $curPrompt = $this->goalContinuePrompt($round);
            }
            // 第 2 轮起给流式内容加可视分隔：流式下分隔符只前缀本轮首个
            // chunk（逐 token 回调时不能每片都带），整段回调时行为同旧版
            $roundCb = $cb;
            if ($cb !== null && $round > 1) {
                $roundPrefixed = false;
                $roundCb = static function (string $content) use ($cb, $round, &$roundPrefixed): void {
                    if ($roundPrefixed) {
                        $cb($content);
                        return;
                    }
                    $roundPrefixed = true;
                    $cb("\n\n---\n\n**▸ 目标循环 · 第 {$round} 轮**\n\n" . $content);
                };
            }
            $result = $engine->execute($curPrompt, $role, $session, $roundCb, $turnOpts);
            if (!$result->success) {
                // BUG-128③：末轮失败不吞前功——已有成功轮内容时聚合保留，
                // 失败降级为尾注与 goal 元数据，回合整体仍按成功交付
                if ($contents !== [] && $last !== null) {
                    $tailError = (string)($result->error ?: '未知错误');
                    $terminate = 'tail_error';
                    break;
                }
                return $result;
            }
            $last = $result;
            $content = (string)$result->content;
            $contents[] = $content;
            $usedTools = (int)$result->iterations > 0;
            // BUG-146 重裁（2026-11-30）：content 已无条件净化（机器协议不外露），
            // 终止检测改读引擎净化前置样的 goalDoneMark 旗标（宽口径 str_contains）；
            // done_mark 优先于 empty——纯信标轮净化后 content 为空但属达成而非空转
            if (!empty($result->goalDoneMark)) {
                $done = true;
                $terminate = 'done_mark';
                break;
            }
            if (trim($content) === '') {
                $done = false;
                $terminate = 'empty';
                break;
            }
            // BUG-128①：首轮零工具+短回答 = 琐碎任务一轮即完成，
            // 继续循环只会逼模型幻觉填充（实证：一字答案后 4 轮幻觉烧 240k prompt）
            if ($round === 1 && !$usedTools && mb_strlen(trim($content)) <= self::GOAL_TRIVIAL_CHARS) {
                $done = true;
                $terminate = 'trivial_done';
                break;
            }
        }
        // 聚合：各轮内容按「▸ 目标循环 · 第 N 轮」分隔拼接（与 live 分隔一致）
        if ($last !== null && count($contents) > 1) {
            $parts = [];
            foreach ($contents as $i => $c) {
                $seg = (string)$c;
                if ($i > 0) {
                    $seg = "\n\n---\n\n**▸ 目标循环 · 第 " . ($i + 1) . " 轮**\n\n" . $seg;
                }
                $parts[] = $seg;
            }
            $last->content = implode('', $parts);
        }
        if ($last !== null) {
            if ($tailError !== '') {
                $last->content .= "\n\n---\n\n⚠ 末轮执行失败：" . $tailError
                    . "（以上为先前各轮已完成的成果）";
            }
            $last->goal = [
                'rounds' => count($contents),
                'done' => $done,
                'max' => $maxRounds,
                'terminate' => $terminate !== '' ? $terminate : 'max_rounds',
            ];
            if ($tailError !== '') {
                $last->goal['tail_error'] = $tailError;
            }
        }
        return $last ?? \Weline\Ai\Agent\AgentResult::failure('目标循环未产生结果');
    }

    /**
     * 目标循环 × 任务型智能体执行器（BUG-206）：多轮编排与 runGoalLoop 同口径
     * （终止检测/琐碎短路/末轮失败不吞前功/轮分隔流式前缀），单轮执行器换成
     * runTaskAgentTurn。轮间上下文 = 会话落库历史（execute 内部重读），与引擎
     * 路径同构；差异仅在 continue 指令作为真实 user 消息落库（引擎路径由引擎
     * execute 落库，语义一致）。
     *
     * 系统提示注入：goal loop 系统块经 system_prompt_override 追加（执行器消费
     * 链：runTaskAgentTurn → system_prompt/system_prompt_override 双键 → agent
     * getSystemPrompt），与 ContextBuilder 引擎路径的「override 后追加」同序。
     */
    private function runGoalLoopTaskAgent(
        array $turn,
        string $prompt,
        AgentRole $role,
        AgentChatSession $session,
        mixed $streamCallback,
        array $turnOpts,
        int $maxRounds,
        int $projectId,
        array $messageMeta,
        string $agentCode,
        string $modelCode
    ): \Weline\Ai\Agent\AgentResult {
        // goal 系统块注入（一次性并入本轮 turn 的 system_prompt_override 链）
        $goalSystem = self::goalSystemBlock();
        $override = trim((string)($turn['system_prompt_override'] ?? ''));
        $turn['system_prompt_override'] = $override !== '' ? $override . "\n\n" . $goalSystem : $goalSystem;

        $cb = is_callable($streamCallback) ? $streamCallback : null;
        $curPrompt = $prompt;
        $contents = [];
        $last = null;
        $done = false;
        $terminate = '';
        $tailError = '';
        for ($round = 1; $round <= $maxRounds; $round++) {
            if ($round > 1) {
                $this->emitTurnEvent($turnOpts, 'goal_round', ['round' => $round, 'max' => $maxRounds]);
                $curPrompt = $this->goalContinuePrompt($round);
            }
            // 与 runGoalLoop 同款轮分隔流式前缀：本轮首个 chunk 前置轮标
            if ($cb !== null && $round > 1) {
                $roundPrefixed = false;
                $turn['stream_callback'] = static function (string $content) use ($cb, $round, &$roundPrefixed): void {
                    if ($roundPrefixed) {
                        $cb($content);
                        return;
                    }
                    $roundPrefixed = true;
                    $cb("\n\n---\n\n**▸ 目标循环 · 第 {$round} 轮**\n\n" . $content);
                };
            } elseif ($cb !== null) {
                $turn['stream_callback'] = $cb;
            }
            $result = $this->runTaskAgentTurn(
                $turn,
                $curPrompt,
                $role,
                $session,
                $projectId,
                $messageMeta,
                $agentCode,
                $modelCode
            );
            if (!$result->success) {
                // BUG-128③ 同口径：末轮失败不吞前功
                if ($contents !== [] && $last !== null) {
                    $tailError = (string)($result->error ?: '未知错误');
                    $terminate = 'tail_error';
                    break;
                }
                return $result;
            }
            $last = $result;
            $content = (string)$result->content;
            $contents[] = $content;
            // 任务型智能体的 iterations 语义与引擎不同——ChatAgent 单调用也报 1，
            // 「是否用过工具」必须看 toolCalls 实体而非 iterations。
            $usedTools = is_array($result->toolCalls) && $result->toolCalls !== [];
            if (!empty($result->goalDoneMark)) {
                $done = true;
                $terminate = 'done_mark';
                break;
            }
            if (trim($content) === '') {
                $done = false;
                $terminate = 'empty';
                break;
            }
            // BUG-128① 同口径：首轮零工具+短回答 = 琐碎任务一轮即完成
            if ($round === 1 && !$usedTools && mb_strlen(trim($content)) <= self::GOAL_TRIVIAL_CHARS) {
                $done = true;
                $terminate = 'trivial_done';
                break;
            }
        }
        // 聚合（与 runGoalLoop 同形状：goal 元信息挂 ->goal；content 不重拼——
        // task agent 路径各轮 assistant 已逐轮落库/流式，重拼会造成回放双份）
        if ($last !== null) {
            if ($tailError !== '') {
                $last->content .= "\n\n---\n\n⚠ 末轮执行失败：" . $tailError
                    . "（以上为先前各轮已完成的成果）";
            }
            $last->goal = [
                'rounds' => count($contents),
                'done' => $done,
                'max' => $maxRounds,
                'terminate' => $terminate !== '' ? $terminate : 'max_rounds',
            ];
            if ($tailError !== '') {
                $last->goal['tail_error'] = $tailError;
            }
        }
        return $last ?? \Weline\Ai\Agent\AgentResult::failure('目标循环未产生结果');
    }

    private function emitTurnEvent(array $turnOpts, string $type, array $data): void
    {
        $onEvent = $turnOpts['on_event'] ?? null;
        if (is_callable($onEvent)) {
            try {
                $onEvent($type, $data);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 「目标达成」信标剥除（与 AgentEngine::stripGoalDoneMark 同文镜像——
     * 跨模块私有方法不可互访，机器协议净化规则变更时两处必须同步）。
     */
    private function stripGoalDoneMarkText(string $content): string
    {
        $stripped = (string)preg_replace('/\n{1,2}[ \t]*目标达成[ \t]*$/u', '', $content);
        if ($stripped === $content) {
            $stripped = (string)preg_replace('/\n[ \t]*目标达成[ \t]*\n/u', "\n", $content);
        }
        if (trim($stripped) === '' || trim($stripped) === '目标达成') {
            return trim($stripped) === '目标达成' ? '' : $stripped;
        }
        return $stripped;
    }

    /**
     * 模型感知自动压缩（OPS /api/chat 内联压缩对齐）：
     * 会话消息数 > AUTO_COMPACT_MIN_MESSAGES 且 估算 tokens（历史+本轮 prompt）
     * > ctx×AUTO_COMPACT_RATIO 时调用 SessionOpsService::compact 重写历史。
     * ctx 解析链：模型名标注 > 家族表 > 128k 兜底（ModelContextService）。
     *
     * BUG-107（2026-11-30 立法）：本路径的 compact 是**破坏性重写**——clearHistory
     * 硬删除全部消息后只留摘要+最近 8 条。在场交互回合绝不允许自动执行：用户
     * 滚屏历史无同意不可销毁，且在场会话的上下文瘦身已由 ContextBuilder 的
     * 锚点压缩（context_summary 摘要注入+锚点过滤，非破坏）覆盖。仅 unattended
     * 回合（无人看滚屏，上下文质量优先于滚屏保真）允许走本路径。
     */
    private function maybeAutoCompact(array $turn, AgentChatSession $session, AgentRole $role, string $turnModelCode, string $prompt): void
    {
        // BUG-107：在场回合跳过破坏性自动重写（上下文质量走 ContextBuilder 锚点压缩）
        if (empty($turn['unattended']) && ($turn['channel'] ?? '') !== AgentChatSession::CHANNEL_AGENT) {
            return;
        }
        try {
            // BUG-171（2026-11-30 R83 实证）：$this->sessionManager 是可空构造注入
            // （默认 null，靠各调用点 ?? ObjectManager 回退），本路径漏了回退——
            // 生产实证 48h 全部 53 次自动压缩触发零成功全灭于
            // 「getMessageHistory() on null」，压缩机制上线即全瘫零真实压缩。
            $history = ($this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class))
                ->getMessageHistory($session, 500);
            if (count($history) <= ModelContextService::AUTO_COMPACT_MIN_MESSAGES) {
                return;
            }
            $mc = ObjectManager::getInstance(ModelContextService::class);
            [$modelCode, $modelName] = $this->resolveTurnModelIdentity($role, $turnModelCode);
            $ctx = $mc->contextTokens($modelCode, $modelName);
            $est = $mc->estHistoryTokens($history) + $mc->estTokens($prompt);
            // BUG-131：触发线=比例线与绝对天花取紧——实例会话成本随年龄二次增长，
            // 纯比例线对组模型（DEFAULT 128k）永不触发（实证 2192 零压缩烧 47k-100k/调用）
            $line = min((int)($ctx * ModelContextService::AUTO_COMPACT_RATIO), ModelContextService::AUTO_COMPACT_TOKEN_CEILING);
            if ($est <= $line) {
                return;
            }
            // compact 内含一次 LLM 摘要调用，先续约 runner 租约并响应停止请求
            $heartbeat = $turn['heartbeat'] ?? null;
            if (is_callable($heartbeat)) {
                $heartbeat();
            }
            // 压缩预算 = ctx×CTX_WORK_RESERVE（OPS 对齐：历史最多占一半上下文）
            $compactResult = ObjectManager::getInstance(SessionOpsService::class)->compact(
                (int)$session->getId(),
                8,
                (int)($ctx * ModelContextService::CTX_WORK_RESERVE)
            );
            // BUG-110（2026-11-30）：压缩结果必须可观测——此前静默成功/静默失败
            // 均无账，机制死了无人知晓（生产实证 2332 越线数月零重写零痕迹）。
            AgentEventBus::dispatch('context.auto_compact', [
                'session_id' => (int)$session->getId(),
                'est_tokens' => $est,
                'ok' => (bool)($compactResult['ok'] ?? false),
                'error' => (string)($compactResult['error'] ?? ''),
                'model_code' => (string)($compactResult['model_code'] ?? ''),
                'summary' => !empty($compactResult['ok'])
                    ? '无人值守回合历史压缩：' . count($history) . ' 条重写'
                    : '无人值守回合历史压缩失败：' . mb_substr((string)($compactResult['error'] ?? 'unknown'), 0, 120),
            ], [
                'session_id' => (int)$session->getId(),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'project_id' => (int)($turn['project_id'] ?? 0),
            ]);
        } catch (\Throwable $e) {
            // 压缩失败照常走原历史；BUG-110：失败落事件总线不再静默
            try {
                AgentEventBus::dispatch('context.auto_compact', [
                    'session_id' => (int)$session->getId(),
                    'ok' => false,
                    'error' => AgentEventBus::clip($e->getMessage()),
                    'summary' => '无人值守回合历史压缩异常：' . mb_substr($e->getMessage(), 0, 100),
                ], ['session_id' => (int)$session->getId()]);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 本轮生效模型的 [code, name]：turn.model_code 覆盖 > 角色 model_id → AiModel。
     * 覆盖值只回 code（name 留空，家族表按 code 匹配已够）。
     */
    private function resolveTurnModelIdentity(AgentRole $role, string $turnModelCode): array
    {
        $turnModelCode = trim($turnModelCode);
        if ($turnModelCode !== '') {
            return [$turnModelCode, ''];
        }
        $modelId = (int)$role->getData(AgentRole::schema_fields_MODEL_ID);
        if ($modelId <= 0) {
            return ['', ''];
        }
        try {
            $model = clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
            $model->load($modelId);
            if (!$model->getId()) {
                return ['', ''];
            }
            return [
                (string)$model->getData(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE),
                (string)$model->getData(\Weline\Ai\Model\AiModel::schema_fields_NAME),
            ];
        } catch (\Throwable) {
            return ['', ''];
        }
    }

    /**
     * 净化 assistant 历史中的幻觉工具仿写文本：
     * - ```json ...``` 包裹的伪工具调用块（含 tool/mcpServer/action 等键）整块剥除；
     * - 行尾裸 JSON 伪调用（{"thinking"/"action" 开头）剥除；
     * - 剥除后剩余文本为空或只剩标点的消息整体剔除。
     * DB 原文不动，仅净化喂给模型的上下文副本。
     *
     * @param array<int,array{role:string,content:string}> $history
     * @return array<int,array{role:string,content:string}>
     */
    private function sanitizeHallucinatedToolText(array $history): array
    {
        $out = [];
        foreach ($history as $entry) {
            if (($entry['role'] ?? '') !== 'assistant') {
                $out[] = $entry;
                continue;
            }
            $content = (string)($entry['content'] ?? '');
            $cleaned = $content;
            // 1) ```json 围栏块：内容是伪工具调用（含 "tool"/"mcpServer"/"action"）时整块剥除
            $cleaned = (string)preg_replace_callback(
                '/```json\s*(\{.*?\})\s*```/s',
                static function (array $m): string {
                    $body = $m[1];
                    $decoded = json_decode($body, true);
                    if (is_array($decoded)
                        && (isset($decoded['tool']) || isset($decoded['mcpServer'])
                            || isset($decoded['action']) || isset($decoded['args']))) {
                        return '';
                    }
                    return $m[0];
                },
                $cleaned
            );
            // 2) 裸行级伪调用 JSON（无围栏）：{"thinking": 或 {"action": 开头的行
            $cleaned = (string)preg_replace('/^\s*\{\s*"(?:thinking|action|tool)"\s*:[^\n]*$/m', '', $cleaned);
            // 3) 收敛多余空行
            $cleaned = (string)preg_replace("/\n{3,}/", "\n\n", (string)$cleaned);
            $cleaned = trim($cleaned);
            // 剥完只剩标点/空白的消息整体剔除（纯幻觉消息不该占历史位）
            if ($cleaned === '' || preg_match('/^[\s\p{P}\p{S}]+$/u', $cleaned)) {
                continue;
            }
            $out[] = ['role' => 'assistant', 'content' => $cleaned];
        }
        return $out;
    }

    private function loadRole(int $roleId): ?AgentRole
    {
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

    private function findRoleByCode(string $code): ?AgentRole
    {
        try {
            $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, $code)
                ->find()->fetch();
            if (!$role->getId() || $role->getData(AgentRole::schema_fields_STATUS) === AgentRole::STATUS_DISABLED) {
                return null;
            }
            return $role;
        } catch (\Throwable) {
            return null;
        }
    }

    private function findDefaultRole(): ?AgentRole
    {
        try {
            $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_IS_DEFAULT, 1)
                ->find()->fetch();
            if ($role->getId()) {
                return $role;
            }
            $role = clone $prototype;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                ->limit(1)
                ->find()->fetch();
            return $role->getId() ? $role : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 收割本回合工具受控失败为角色方法级经验；未知/一次性错误不硬学。 */
    private function harvestToolFailureLessons(int $roleId, int $sessionId, int $turnStartedTs): void
    {
        if ($roleId <= 0 || $sessionId <= 0) {
            return;
        }
        try {
            $rows = ObjectManager::getInstance(AgentToolCall::class)->reset()
                ->where(AgentToolCall::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentToolCall::schema_fields_STATUS, AgentToolCall::STATUS_FAILED)
                ->where(AgentToolCall::schema_fields_CREATED_AT, max(0, $turnStartedTs - 2), '>=')
                ->order(AgentToolCall::schema_fields_CALL_ID, 'DESC')
                ->limit(8)
                ->select()->fetchArray();
            $learning = ObjectManager::getInstance(RoleLearningService::class);
            $seen = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $skill = (string)($row[AgentToolCall::schema_fields_SKILL_CODE] ?? '');
                $error = (string)($row[AgentToolCall::schema_fields_ERROR] ?? '');
                $lesson = RoleLearningService::lessonFromToolFailure($skill, $error);
                if ($lesson === '' || isset($seen[$lesson])) {
                    continue;
                }
                $seen[$lesson] = true;
                $learning->learnFromToolFailure($roleId, $skill, $error, 'session/' . $sessionId);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * P5 反思收割：从回合输出解析 <!--SOP:key-->…<!--/SOP--> 与
     * <!--REFLECT:摘要-->…<!--/REFLECT-->，写入项目知识库/轨迹。
     * 标记为模型自愿输出；解析失败静默（不阻断回合）。
     */
    private function harvestReflection(int $projectId, string $content, array $meta): void
    {
        if ($content === '' || (!str_contains($content, '<!--SOP:') && !str_contains($content, '<!--REFLECT:'))) {
            return;
        }
        try {
            $knowledge = ObjectManager::getInstance(ProjectKnowledgeService::class);
            $ledger = ObjectManager::getInstance(AgentLedgerService::class);

            if (preg_match_all('/<!--SOP:([^>\-]+)-->(.*?)<!--\/SOP-->/su', $content, $mSop, PREG_SET_ORDER)) {
                foreach ($mSop as $m) {
                    $sopKey = trim($m[1]);
                    $sopBody = trim($m[2]);
                    if ($sopKey === '' || $sopBody === '') {
                        continue;
                    }
                    $chunkId = $knowledge->index(
                        $projectId,
                        'sop',
                        'SOP:' . $sopKey,
                        $sopBody . "\n\n来源任务：" . mb_substr((string)($meta['prompt'] ?? ''), 0, 300),
                        'turn/' . ((int)($meta['session_id'] ?? 0)),
                        $sopKey
                    );
                    $ledger->track('sop_recorded', [
                        'project_id' => $projectId,
                        'ref_type' => AgentLedgerService::REF_TURN,
                        'actor_role_id' => (int)($meta['role_id'] ?? 0),
                        'actor_agent_code' => (string)($meta['agent_code'] ?? ''),
                        'summary' => '沉淀 SOP：' . $sopKey,
                        'payload' => ['chunk_id' => $chunkId, 'sop_key' => $sopKey],
                    ]);
                    // 角色自优化：仅沉淀可泛化的方法级经验；具体操作由 RoleLearningService 拒绝
                    ObjectManager::getInstance(RoleLearningService::class)->learnFromReflection(
                        (int)($meta['role_id'] ?? 0),
                        'sop',
                        $sopBody,
                        'turn/' . ((int)($meta['session_id'] ?? 0))
                    );
                }
            }

            if (preg_match_all('/<!--REFLECT:([^>\-]+)-->(.*?)<!--\/REFLECT-->/su', $content, $mRef, PREG_SET_ORDER)) {
                foreach ($mRef as $m) {
                    $summary = trim($m[1] . ' ' . $m[2]);
                    if ($summary === '') {
                        continue;
                    }
                    $ledger->track('reflection', [
                        'project_id' => $projectId,
                        'ref_type' => AgentLedgerService::REF_TURN,
                        'actor_role_id' => (int)($meta['role_id'] ?? 0),
                        'actor_agent_code' => (string)($meta['agent_code'] ?? ''),
                        'summary' => '任务反思：' . mb_substr($summary, 0, 200),
                        'payload' => ['session_id' => (int)($meta['session_id'] ?? 0)],
                    ]);
                    ObjectManager::getInstance(RoleLearningService::class)->learnFromReflection(
                        (int)($meta['role_id'] ?? 0),
                        'reflection',
                        $summary,
                        'turn/' . ((int)($meta['session_id'] ?? 0))
                    );
                }
            }
        } catch (\Throwable) {
        }
    }
}
