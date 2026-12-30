<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Ai\Agent\AgentResult;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Service\AiService;
use Weline\Ai\Service\Provider\AccountService;
use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Model\AgentToolApproval;
use Weline\Agent\Model\AgentToolCall;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\SchedulerSystem;

class AgentEngine
{
    private const APPROVAL_TIMEOUT_SECONDS = 120;
    /**
     * 工具载荷落盘外溢阈值（BUG-143，2026-11-30 立法）：超此字节数的 tool 结果/
     * tool_calls arguments 在「会话消息副本」中只留预览+指针信封，全文落盘
     * workspace artifacts。背景：session 2414 单条 http.request 结果 482KB、
     * 单次 LLM 调用 873k prompt tokens——巨型工具结果在工具循环每一迭代全量
     * 重发，成本随迭代数平方增长；压缩机制（KEEP_RECENT 12 豁免）与历史钳制
     * （最新 2 条豁免）双双管不到回合内新结果。审计无损：AgentToolCall 表
     * 独立存全量 arguments/result（markSuccess/setArguments），会话消息副本
     * 本就只是 wire 重建材料。
     */
    private const SPILL_THRESHOLD_BYTES = 4096;
    /** 预览长度（字节）：模型多数决策只需要头部信息（错误首行/JSON 前几个键） */
    private const SPILL_PREVIEW_BYTES = 2400;

    /**
     * 簿记类工具集（BUG-218，2026-12-01 R108 立法）：纯记账调用（任务清单读写）
     * 不产生任何工作进展，却被 while 循环照章计迭代——flow49 n1 实证 30 迭代
     * 预算中 21 次被 todo.write 纯记账吃掉（模型每轮只发一个工具，todo 与干活
     * 工具交替各烧一轮），真正干活只剩 ~9 次。簿记批次豁免迭代计数，但设连
     * 续豁免上限（BOOKKEEPING_EXEMPT_STREAK_CAP）防纯簿记死循环永不触 cap。
     */
    private const BOOKKEEPING_TOOLS = ['todo.write', 'todo.read'];
    /** 连续簿记豁免上限：第 3 连起照常计数——交替 todo/work 场景 work 会清零
     *  计数器不受影响，纯 todo 循环从第 3 次起烧到 cap 终止（死循环防护） */
    private const BOOKKEEPING_EXEMPT_STREAK_CAP = 2;

    /**
     * 工具迭代上限错误文案（BUG-292，2026-12-02 R176 改写）。
     * 前缀 "maximum iteration count" 是机器分类锚——TurnResilienceService
     * str_contains 判 ERR_ITERATION_CAP 依赖，改动必须保留该子串。
     * 后半中文指引是误诊修复：原「simplify the role skills or prompt」
     * 与真实病灶（任务步数超预算+串行一轮一调放大器）南辕北辙。
     * 公开常量供测试引用——文案演进不再砸 exact-match 断言。
     */
    public const ERR_MSG_ITERATION_CAP = 'The AI tool loop exceeded the maximum iteration count. 工具迭代轮数预算已耗尽：任务实际需要的执行步数超出了单回合预算。出路按序：①相互独立的工具调用同一轮批量发出（一串行调用一轮是主要放大器）；②把任务拆成更小的节点/子任务分批执行；③简化任务范围或所需步骤。';

    /**
     * BUG-148 归一化候选表实例级惰性记忆。
     * 故意不用 static——静态跨 AgentEngine 实例共享「先建者赢」，同进程多实例
     * （单测、多场景注入）会用互相污染的空/满表；且幻觉路径极稀有，省下的
     * 跨实例查询近零，换来测试隔离与实例换代的正确性。
     */
    private ?array $skillCodeFuzzyMap = null;

    /** 审批熔断（回合级，2026-12-11）：本回合第一次审批未获响应后，后续审批门工具
     *  不再重复死等 120 秒。null|timeout|denied|error；每回合开始重置。 */
    private ?string $approvalStall = null;

    public function __construct(
        private readonly AiService $aiService,
        private readonly ChatSessionManager $sessionManager,
        private readonly MemoryService $memoryService,
        private readonly SkillPackageManager $skillManager,
        private readonly PermissionValidator $permissionValidator,
        private readonly ContextBuilder $contextBuilder,
        private readonly AgentToolCall $toolCallModel,
        private readonly ?AiModel $aiModel = null,
    ) {}

    /**
     * @param array $turnOpts 回合级选项：
     *   - model_code：覆盖角色模型
     *   - system_prompt_override：系统提示词覆盖（节点/回合级）
     *   - project：['key','name'] 或 project_id 项目标记
     *   - skill_codes：有效技能码（角色∪插件）
     *   - on_event：callable(string $type, array $data) 运行事件（tool_call/tool_result/chunk）
     *   - message_meta：写入消息行的 role_id/agent_code/model_code/project_id/meta_json
     */
    public function execute(
        string $prompt,
        AgentRole $role,
        ?AgentChatSession $session = null,
        ?callable $streamCallback = null,
        array $turnOpts = []
    ): AgentResult {
        $lockToken = '';
        // 审批熔断按回合重置：跨工具批次延续（3316 的超时分布在同一回合的多次迭代里）
        $this->approvalStall = null;
        try {
            if ($session === null) {
                $session = $this->sessionManager->createSession($role);
            }
            // 会话对象入 turnOpts：广告面（buildProviderParams 无 session 形参）
            // 与执行面共用「按批现取」的会话级授权合并通道（权限审批链立法
            // 2026-12-01：granted_permissions mid-turn 生效）
            $turnOpts['_session'] = $session;
            // BUG-318（2026-12-03 R195）：unattended→auto_approve_tools 联动收口
            // 到引擎单点。BUG-100 的运行层立法只盖住 AgentRuntimeService 一条
            // 入口——直调引擎的入口（ScheduleRunner 调度/cron 巡检链）传了
            // unattended=true 却从未获得免审，机器会话审批墙对端无人，
            // 危险/确认工具 120s 必超时（实证 sess2718/2720：schedule_id=10/13
            // 机器会话 shell.execute 连环超时，生产线工具全灭纸面完工）。
            // 语义同 BUG-100 立法原文：审批墙从来不是无人值守场景的真实防线
            // （PermissionValidator 角色授权 scope 执行层独立校验不变），
            // 逐入口立法必漏，收口到引擎单点后所有入口同口径。
            if (!empty($turnOpts['unattended'])) {
                $turnOpts['auto_approve_tools'] = true;
            }
            $turnOpts = $this->withWorkspace($turnOpts, $session);
            // 文件锁回合生命周期：每回合一个 token，finally 强制释放本回合全部持锁
            $lockToken = FileLockService::beginTurn($turnOpts);
            $turnOpts['file_lock'] = [
                'token' => $lockToken,
                'session_id' => (int)$session->getId(),
                'heartbeat' => $turnOpts['heartbeat'] ?? null,
                'flow_id' => (int)($turnOpts['flow_id'] ?? 0),
                'node_key' => (string)($turnOpts['flow_node']['node_key'] ?? ''),
                'label' => (string)$role->getData(AgentRole::schema_fields_CODE),
            ];

            // LLM 流式事件出口：provider 支持 generateStreamFull 时逐 token
            // 产出 thinking/chunk；_stream_state 跨 requestAgentResponse 共享，
            // 记录「本次调用是否已流式下发」，供末尾全量 flush 去重防重复渲染
            $streamState = new \stdClass();
            $streamState->contentStreamed = false;
            $streamState->reasoningStreamed = false;
            $streamState->lastHeartbeat = 0.0;
            $turnOpts['_stream_state'] = $streamState;
            $turnOpts['stream_callback'] = $streamCallback;
            $turnOpts['stream_events'] = (is_callable($streamCallback) || is_callable($turnOpts['on_event'] ?? null))
                ? $this->buildStreamEvents($turnOpts)
                : null;

            // P1 事件总线 turn.start（携带 bus ctx 供全回合事件复用）；
            // 调用方（FlowRunner 等）可经 bus_ctx_extra 补 node_key/node_run_id 归因键
            $turnOpts['_bus_ctx'] = array_merge([
                'session_id' => (int)$session->getId(),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
            ], is_array($turnOpts['bus_ctx_extra'] ?? null) ? $turnOpts['bus_ctx_extra'] : []);
            AgentEventBus::dispatch('turn.start', [
                'prompt_len' => mb_strlen($prompt),
                'model' => (string)($turnOpts['model_code'] ?? ''),
                'summary' => '回合开始',
            ], $turnOpts['_bus_ctx']);

            $messageMeta = is_array($turnOpts['message_meta'] ?? null) ? $turnOpts['message_meta'] : [];
            $this->sessionManager->addMessage(
                $session,
                AgentChatMessage::ROLE_USER,
                $prompt,
                [],
                '',
                '',
                $messageMeta
            );

            $turnOpts['current_prompt'] = $prompt;
            $adaptedPrompt = $this->adaptPrompt($prompt, $role, $session);
            // P0.2：压缩判定需要模型窗口——先解析模型码经 turnOpts 透传到 ContextBuilder
            $turnOpts['model_code'] = $turnOpts['model_code'] ?? $this->resolveModelCode($role, $turnOpts);
            $messages = $this->withCurrentPrompt(
                $this->contextBuilder->build($session, $role, 50, 10, $this->contextOpts($turnOpts)),
                $adaptedPrompt
            );

            // UX 状态前置（2026-11-27 对标 Claude Code）：首次 LLM 调用前告知「正在思考」,
            // 否则推理模型思考 15~25s 期间用户完全无反馈（首帧延迟根因的体验层修正）
            $this->emitEvent($turnOpts, 'agent_status', ['status' => 'thinking', 'message' => '正在思考…']);
            $result = $this->requestAgentResponse($role, $messages, $turnOpts);
            // 工具迭代上限：默认 5（交互回合）；异步工作回合（派单/巡检/流程节点）
            // 经 turnOpts.max_iterations 调高——编排类任务一轮只发有限工具调用，
            // 5 轮不足以完成「建角色+编排流程+建定时」等多步搭建
            $maxIterations = max(1, min(50, (int)($turnOpts['max_iterations'] ?? 5)));
            $iterations = 0;
            // BUG-218：连续簿记豁免计数——只在簿记批次间累加，work batch 清零
            $bookkeepingStreak = 0;
            // BUG-132（2026-11-30）：max-iteration 部分成果保留——工具循环撞线时
            // 回合判死但中间迭代的 assistant 正文（进度叙述/阶段性产物）并非废物，
            // 记录最长非空正文供失败时回填（实证 node#322 烧 2.2M tokens 后
            // output 真空，下游/审计连「干到哪一步」都无从知晓）。
            $bestPartialContent = '';

            // failover-on-hallucination（BUG-18，2026-11-28 立法）：上游网关
            // 渠道轮换致工具面丢失时模型只能幻觉仿写——与其判失败烧光任务，
            // 不如当场换备用模型重试整回合。安全性：熔断判据要求 iterations===0
            // 且零真实工具执行，重试没有任何已发生的写操作，无叠加副作用。
            // 备用链读模块配置 failover_model_codes（默认 auto/free——裸探
            // 实测该上游 tools 透传稳定）；每回合只 failover 一次防震荡。
            $failoverUsed = false;
            $failoverRetry = false;

            do {
                if ($failoverRetry) {
                    $failoverRetry = false;
                    $this->beat($turnOpts);
                    // 清屏事件：幻觉内容可能已逐 token 流给前端，重试前重置
                    // 气泡，否则新流与幻觉残段拼接
                    $this->emitEvent($turnOpts, 'content_replace', ['content' => '']);
                    $this->emitEvent($turnOpts, 'agent_status', [
                        'status' => 'thinking',
                        'message' => '模型渠道异常，切换备用模型重试…',
                    ]);
                    if ($streamState instanceof \stdClass) {
                        $streamState->contentStreamed = false;
                        $streamState->reasoningStreamed = false;
                    }
                    $messages = $this->withCurrentPrompt(
                        $this->contextBuilder->build($session, $role, 50, 10, $this->contextOpts($turnOpts)),
                        $adaptedPrompt
                    );
                    $result = $this->requestAgentResponse($role, $messages, $turnOpts);
                    $iterations = 0;
                    $bookkeepingStreak = 0;
                }

            // 注：while 体保持原缩进层级——do-while 仅为 failover 重试外壳，
            // 全块重排缩进会产生与下游分支无法对照的巨大 diff
            while (!empty($result->toolCalls) && $iterations < $maxIterations) {
                // 工具迭代边界心跳：interrupt_at 在批处理工具前亦可生效
                $this->beat($turnOpts);
                $this->emitEvent($turnOpts, 'tool_request', [
                    'tool_calls' => $result->toolCalls,
                ]);
                // UX 状态：告知用户接下来要跑哪些工具（取第一个工具名展示,多工具并发时用计数）
                $firstTool = (string)($result->toolCalls[0]['function']['name'] ?? $result->toolCalls[0]['name'] ?? '');
                $toolCnt = count($result->toolCalls);
                $toolLabel = $firstTool !== ''
                    ? ($toolCnt > 1 ? $firstTool . ' 等 ' . $toolCnt . ' 个工具' : $firstTool)
                    : '工具';
                $this->emitEvent($turnOpts, 'agent_status', [
                    'status' => 'tool_use',
                    'message' => '正在调用 ' . $toolLabel . '…',
                ]);
                $this->persistAssistantToolRequest($session, $result, $turnOpts);

                // BUG-132：工具请求轮的伴生叙述（工作计划/阶段汇报）也是部分成果候选
                $preExecContent = trim((string)($result->content ?? ''));
                if (mb_strlen($preExecContent) > mb_strlen($bestPartialContent)
                    && !$this->isHallucinatedToolContent($preExecContent)) {
                    $bestPartialContent = $preExecContent;
                }

                // BUG-218：捕获本轮（将被执行的）批次工具名——submitToolResults 之后
                // $result 会被新一轮响应覆盖，簿记判定必须在覆盖前留证
                $execBatchNames = [];
                foreach ($result->toolCalls as $tc) {
                    $execBatchNames[] = (string)($tc['function']['name'] ?? $tc['name'] ?? '');
                }
                $toolResults = $this->processToolCalls($result->toolCalls, $role, $session, $turnOpts);
                // REQ-045：工具失败（含权限拒绝/技能缺失/执行异常）不灭回合——
                // 错误作为 tool 结果回喂，模型据此调整或向用户解释（ReAct 语义）；
                // 死循环由 maxIterations 边界天然兜底，无需在此中止
                // UX 状态：工具结果回喂后再入 LLM,切回「正在思考」(2026-11-27)
                $this->emitEvent($turnOpts, 'agent_status', ['status' => 'thinking', 'message' => '正在思考…']);
                $result = $this->submitToolResults($toolResults, $role, $session, $turnOpts);
                // BUG-218（2026-12-01 R108）：簿记批次迭代豁免——本批工具全部 ∈
                // BOOKKEEPING_TOOLS（todo.write/todo.read 纯记账）时不计迭代。
                // flow49 n1 实证 30 迭代预算被 todo 维护吃掉 21 次（模型每轮只发
                // 一个工具，记账与干活交替各烧一轮），真正干活只剩 ~9 次——记账
                // 不是工作进展，不该与干活同价计费。豁免纪律：
                // ①混合批次含任何实质工具即 work batch，正常计数并清零连豁免计数；
                // ②连续簿记豁免上限 BOOKKEEPING_EXEMPT_STREAK_CAP（2）——第 3 连
                // 簿记照常计数，纯记账死循环最终仍会烧到 maxIterations 终止。
                // 注：判批次看的是「刚执行完的这一轮请求」的工具面（上方覆盖前捕获
                // 的 execBatchNames），而非 submitToolResults 之后新一轮 toolCalls。
                $batchIsBookkeeping = $execBatchNames !== [];
                foreach ($execBatchNames as $bn) {
                    if (!in_array($bn, self::BOOKKEEPING_TOOLS, true)) {
                        $batchIsBookkeeping = false;
                        break;
                    }
                }
                if ($batchIsBookkeeping) {
                    if ($bookkeepingStreak < self::BOOKKEEPING_EXEMPT_STREAK_CAP) {
                        $bookkeepingStreak++; // 豁免：簿记不消耗迭代预算
                    } else {
                        $iterations++; // 第 3 连起照常计数——纯记账死循环防护
                    }
                } else {
                    $iterations++;
                    $bookkeepingStreak = 0; // work batch 清零连豁免计数
                }
                // BUG-132：捕获本轮正文作为部分成果候选（长正文更可能含阶段产物）
                $roundContent = trim((string)($result->content ?? ''));
                if (mb_strlen($roundContent) > mb_strlen($bestPartialContent)
                    && !$this->isHallucinatedToolContent($roundContent)) {
                    $bestPartialContent = $roundContent;
                }
            }

            $result->iterations = $iterations;

            // 幻觉仿写伪完成熔断（2026-11-28 task#310 实测立法）：上游网关
            // 不总是透传我们注册的工具面（never-stuck 组内不同上游能力不一，
            // 裸探实测 tools 数组在 wire 上但模型只认宿主运行时工具），模型
            // 被迫把「想调的工具」写成 ```json 仿写块——一次真实工具调用都没
            // 发生，若按成功收尾就是「done 零执行」伪完成。判据：终稿含幻觉
            // 仿写特征 + 全程零真实工具调用 → failover 备用模型重试（每回合
            // 一次），仍败才判回合失败。纯文本问答回合不受影响（无仿写特征）。
            if ($result->success && $iterations === 0 && empty($result->toolCalls)
                && $this->isHallucinatedToolContent((string)$result->content, !empty($turnOpts['unattended']))) {
                if (!$failoverUsed) {
                    $failoverUsed = true;
                    $failoverModel = $this->resolveFailoverModelCode((string)($turnOpts['model_code'] ?? ''));
                    if ($failoverModel !== null) {
                        try {
                            $this->sessionManager->markLastAssistantMeta($session, [
                                'finish' => 'hallucinated_tool_text',
                                'failover' => $failoverModel,
                            ]);
                        } catch (\Throwable) {
                        }
                        AgentEventBus::dispatch('turn.model_failover', [
                            'from' => (string)($turnOpts['model_code'] ?? ''),
                            'to' => $failoverModel,
                            'summary' => '幻觉仿写触发模型切换',
                        ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                        $turnOpts['model_code'] = $failoverModel;
                        $failoverRetry = true;
                        continue; // do-while 重跑：换模型重新请求+进工具循环
                    }
                }
                try {
                    $this->sessionManager->markLastAssistantMeta($session, ['finish' => 'hallucinated_tool_text']);
                } catch (\Throwable) {
                }
                $hallucError = 'turn produced only hallucinated tool-call text and zero real tool executions; upstream ignored the registered tool surface';
                $this->persistTurnFailureNote($session, '⚠ 回合失败：' . $hallucError, $messageMeta);
                return AgentResult::failure(
                    $hallucError,
                    (string)$role->getData(AgentRole::schema_fields_CODE)
                );
            }

            // failover 重试外壳闭合：无重试请求时一轮即出
            } while ($failoverRetry);

            // 截断伪完成拒收（run#174-n5 假发布立法，2026-12-09）：无人值守交付回合
            // 末轮 finish_reason=length/max_tokens 时正文是物理截断物——实证 n5 发布
            // 节点末轮烧满 max_tokens 预算后以「Let me re-run…」半句收尾（零发布
            // 动作），却按 success 记 done，下游台账「待发布」真相从未到达。
            // 空响应已有 empty_budget/empty_success 分型，但「非空而截断」此前是
            // 检测盲区。判据收口三条件与 meta_echo 同族：
            //   ①无人值守（交互回合用户可「继续」，不阻断）；
            //   ②末轮零待办工具（有 toolCalls 走 iteration_cap 既有路径）；
            //   ③finish_reason ∈ length/max_tokens（物理截断证据）。
            // 按失败返回且携带 truncation 签名——FlowRunner 续跑判定（iteration_cap
            // 同族断点语义）续跑补齐交付，不换模型：截断是预算几何不是模型病。
            if (!empty($turnOpts['unattended'])
                && empty($result->toolCalls)
                && trim((string)$result->content) !== ''
                && in_array((string)$result->finishReason, ['length', 'max_tokens'], true)) {
                $truncContent = (string)$result->content;
                try {
                    $this->sessionManager->markLastAssistantMeta($session, ['finish' => 'output_truncated']);
                } catch (\Throwable) {
                }
                $truncErr = 'output_truncated iteration_cap: 末轮 finish_reason=' . $result->finishReason
                    . ' 正文物理截断（无人值守交付非自然完成，截断交付物无效）——按断点处理，续跑补齐剩余交付';
                AgentEventBus::dispatch('turn.output_truncated', [
                    'model' => (string)($result->modelCode ?? ''),
                    'content_len' => mb_strlen($truncContent),
                    'summary' => '末轮输出截断伪完成拒收',
                ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                $truncResult = AgentResult::failure(
                    $truncErr,
                    (string)$role->getData(AgentRole::schema_fields_CODE)
                );
                // 截断原文保留进 content——失败路径按 BUG-132 约定落 OUTPUT（干到哪一步可审计）
                $truncResult->content = $truncContent;
                return $truncResult;
            }

            if (!empty($result->toolCalls)) {
                // OPS max_steps 对齐：标记最后一条助手消息可续跑，前端渲染「继续」入口；
                // 回合仍按失败返回（自动化链路不可点击续跑，失败语义不变）
                try {
                    $this->sessionManager->markLastAssistantMeta($session, ['finish' => 'max_steps']);
                } catch (\Throwable) {
                }
                // BUG-132：迭代上限失败保留最佳部分成果——失败语义不变（中断是事实），
                // 但 content 回填循环期最长非幻觉正文：流程节点落 OUTPUT 供审计/下游参考，
                // 2.2M tokens 烧完连「干到哪一步」都不可见的真空账本终结。
                // BUG-292（2026-12-02 R176）：错误文案改写见 ERR_MSG_ITERATION_CAP
                // 常量注释——机器分类前缀与误诊指引修复双约束。
                $partial = new AgentResult('', [], $iterations, [], false,
                    self::ERR_MSG_ITERATION_CAP,
                    (string)$role->getData(AgentRole::schema_fields_CODE));
                $partial->content = $bestPartialContent;
                return $partial;
            }

            // P1 事件总线 turn.before_finish——输出校验回路（重型路径核心）：
            // 订阅者可检查/改写最终输出（格式硬保证、敏感词过滤、落款补全等），
            // 返回 ['payload'=>['content'=>...]] 即生效；与普通监听不同此处消费改写结果
            $preRewriteContent = (string)$result->content;
            $preR = AgentEventBus::dispatch('turn.before_finish', [
                'content' => (string)$result->content,
                'summary' => '输出校验点',
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
            $contentRewritten = false;
            if (isset($preR['payload']['content']) && is_string($preR['payload']['content']) && $preR['payload']['content'] !== '') {
                $result->content = $preR['payload']['content'];
                $contentRewritten = $result->content !== $preRewriteContent;
            }

            // 信标净化（2026-11-30 BUG-146 重裁）：「目标达成」是 goal-loop 终止信标，
            // 机器内部协议——无论 goal/非 goal 回合都不该用户可见（goal 回合内
            // 「信标外露」同样是 UX 污染，probe 实证 chip ON 时逐轮外露）。
            // 展示/落库无条件净化；循环终止检测改走 goalDoneMark 旗标（宽口径
            // str_contains 在净化前取样，信标非独占行时净化可能漏剥但循环仍能终止，
            // 终止安全优先于展示完美），二者解耦。
            if (trim((string)$result->content) !== '') {
                $preStrip = (string)$result->content;
                if (str_contains($preStrip, AgentRuntimeService::GOAL_DONE_MARK)) {
                    $result->goalDoneMark = true;
                }
                $result->content = $this->stripGoalDoneMark($preStrip);
                if ($result->content !== $preStrip) {
                    $contentRewritten = true;
                }
            }

            // 空载不落库（BUG-61）：成功回合但 content 为空是幽灵账本——前台流式
            // 零字节用户本就零感知，落一行空白 assistant 只会让回放/后台详情页
            // 困惑「这里发生了什么」（会话详情页实测标本）。空载留空不等于丢账：
            // turn 轨迹账（ledger track）与 usage 估算照常记录。
            if (trim((string)$result->content) !== '') {
                $this->sessionManager->addMessage(
                    $session,
                    AgentChatMessage::ROLE_ASSISTANT,
                    $result->content,
                    [],
                    '',
                    '',
                    $messageMeta
                );
            }

            // BUG-228 unattended 硬豁免（BUG-226 第三水源补闸）：无人值守回合没有任何
            // 人类说话——输入是机器编排的巡检/调度/流程指令，产出是机器执行报告，
            // 用户事实/偏好数学上不可能在这里产生，提取出来的全是当次运营状态快照
            // （「下属 7 小时无活动」「org.route 不可用」类一提取即过时的机器现场，
            // 甚至固化错误信念 imp=0.8 长期注入全站会话）。BUG-226 的 context_id
            // 前缀豁免管住了 flow_run_/agent_instance: 两条明渠，但巡检/调度/节点
            // 会话走 web 通道+随机 ctx_xxx 全部漏网——active 池实证 33%（83/249）
            // 是巡检会话产出。语义闸比前缀闸更准：看「有没有人在说话」而非「会话从哪来」。
            if (empty($turnOpts['unattended'])) {
                $this->memoryService->extractAndSave($result, $session);
            }

            // 已流式下发过的回合不再补发全量 content（防前端重复渲染）；
            // provider 不支持流式时 contentStreamed=false，末尾整段照常送达
            $contentStreamed = $streamState instanceof \stdClass && $streamState->contentStreamed;
            if ($streamCallback && $result->content !== '' && !$contentStreamed) {
                $streamCallback($result->content);
            }
            // 输出校验回路改写后：原文已逐 token 流给前端——补发终态替换事件，
            // 否则用户实时看到未补全原文、刷新后才见落库补全版（浏览器实测暴露）
            if ($contentRewritten && $contentStreamed) {
                $this->emitEvent($turnOpts, 'content_replace', [
                    'content' => (string)$result->content,
                ]);
            }

            AgentEventBus::dispatch('turn.end', [
                'content_len' => mb_strlen((string)$result->content),
                'iterations' => (int)($result->iterations ?? 1),
                'summary' => '回合完成',
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);

            return $result;
        } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
            // BUG-71：协作停止是控制流不是失败。此前吞成 AgentResult::failure 后，
            // FlowRunner 把节点/run 标 failed、还白烧两轮重试（cancelled 永不成功）。
            // 正确语义：落 aborted 留痕（同 BUG-61 口径）后原样上抛——RuntimeTaskRunner
            // 结算 stopped、FlowRunner/任务处理器结算 CANCELLED，取消与失败分账。
            // 停止类别归因（2026-12-03 R217 立法）：裸「协作停止」零归因——
            // recovery（看门狗/WLS 驱逐换代，基础设施语义）与 cancel（用户/客户端
            // 租约终止，业务语义）在轨迹里不可分，run140 n5 四代连停无法判别
            // 是部署驱逐还是用户刷新。kind 附进事件载荷与落库留痕双通道。
            $stopKind = $e instanceof \Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException
                ? $e->kind
                : 'cancel';
            $stopReason = $e instanceof \Weline\Framework\Runtime\Resumable\TaskStopRequestedException
                ? (string)$e->reason
                : '';
            AgentEventBus::dispatch('turn.error', [
                'error' => AgentEventBus::clip((string)$e->getMessage()),
                'summary' => '回合中断（协作停止·' . $stopKind . '）',
                'stop_kind' => $stopKind,
                'stop_reason' => $stopReason,
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
            $this->persistTurnFailureNote(
                $session instanceof AgentChatSession ? $session : null,
                '⚠ 回合中断（协作停止·' . $stopKind . ($stopReason !== '' ? '：' . $stopReason : '') . '）',
                is_array($messageMeta ?? null) ? $messageMeta : [],
                'aborted'
            );
            throw $e;
        } catch (\Throwable $e) {
            $failureText = $this->formatExecutionError($e);
            AgentEventBus::dispatch('turn.error', [
                'error' => AgentEventBus::clip($failureText),
                'summary' => '回合失败',
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
            // 失败留痕（BUG-61）：交互式回合失败只活在瞬态流式气泡里——用户刷新后
            // 历史只剩 user 提问，回合仿佛从未发生（「幽灵回合」）。落一行错误说明
            // assistant（meta finish=error/aborted）供回放与后台详情页可读；
            // 上下文回放口径一致——后续模型轮知道上一轮失败而非静默缺失。
            $persistNote = '⚠ 回合失败：' . $failureText;
            $this->persistTurnFailureNote(
                $session instanceof AgentChatSession ? $session : null,
                $persistNote,
                is_array($messageMeta ?? null) ? $messageMeta : [],
                'error'
            );
            return AgentResult::failure(
                $failureText,
                (string)$role->getData(AgentRole::schema_fields_CODE)
            );
        } finally {
            // 强制硬编码释放：无论成功/失败/异常，本回合持有的文件锁全部归还
            FileLockService::endTurn($lockToken);
        }
    }

    public function executeStream(
        string $prompt,
        AgentRole $role,
        ?AgentChatSession $session = null,
        ?callable $streamCallback = null,
        array $turnOpts = []
    ): \Generator {
        $result = $this->execute($prompt, $role, $session, $streamCallback, $turnOpts);

        if (!$result->success) {
            $error = '[ERROR] ' . ($result->error ?: 'Unknown error');
            if ($streamCallback) {
                $streamCallback($error);
            }
            yield $error;
            return;
        }

        if ($result->content !== '') {
            if ($streamCallback) {
                $streamCallback($result->content);
            }
            yield $result->content;
        }
    }

    private function adaptPrompt(string $prompt, AgentRole $role, AgentChatSession $session): string
    {
        $adapterCode = (string)$role->getData(AgentRole::schema_fields_SCENARIO_ADAPTER_CODE);
        if ($adapterCode === '') {
            $adapterCode = 'agent';
        }

        $contextId = $session->getData(AgentChatSession::schema_fields_CONTEXT_ID);
        // BUG-224：query 感知检索——用户 prompt 即相关性判据，零重叠不盲注
        $memories = $this->memoryService->getRelevantMemories($contextId, 5, mb_substr(trim($prompt), 0, 500));

        $adapterParams = [
            'role_id' => $role->getId(),
            'role_name' => $role->getData(AgentRole::schema_fields_NAME),
            'skills' => $role->getSkills(),
            'permissions' => $role->getPermissions(),
            'memory' => array_map(static fn($memory) => [
                'type' => $memory->getData('node_type'),
                'value' => $memory->getData('node_value'),
            ], $memories),
        ];

        try {
            $adapter = w_query('ai', 'getAdapter', ['code' => $adapterCode]);
            if ($adapter && isset($adapter['class_name']) && class_exists($adapter['class_name'])) {
                $adapterInstance = new $adapter['class_name']();
                if (method_exists($adapterInstance, 'adaptPrompt')) {
                    return $adapterInstance->adaptPrompt($prompt, $adapterParams);
                }
            }
        } catch (\Throwable) {
        }

        $agentAdapter = new \Weline\Agent\Adapter\AgentAdapter();
        return $agentAdapter->adaptPrompt($prompt, $adapterParams);
    }

    /**
     * 沙盒工作区解析：turnOpts['workspace'] 显式优先；否则按会话解析。
     * turnOpts['sandbox'] 为回合级覆盖：仅个人会话生效（项目会话由项目配置锁定），
     * 并持久化到会话 metadata 供后续回合沿用。
     */
    private function withWorkspace(array $turnOpts, AgentChatSession $session): array
    {
        $workspace = $turnOpts['workspace'] ?? null;
        if (!is_array($workspace)) {
            try {
                $workspace = ObjectManager::getInstance(ProjectWorkspaceService::class)
                    ->resolveForSession($session);
            } catch (\Throwable) {
                return $turnOpts;
            }
        }
        if (!isset($workspace['root']) || !is_string($workspace['root']) || $workspace['root'] === '') {
            return $turnOpts;
        }
        if (!isset($workspace['sandbox'])) {
            $workspace['sandbox'] = true;
        }
        if (!isset($workspace['source'])) {
            $workspace['source'] = 'context';
        }

        if (array_key_exists('sandbox', $turnOpts) && ($workspace['source'] ?? '') !== 'project') {
            $on = $this->toSandboxBool($turnOpts['sandbox']);
            if ($on !== (bool)($workspace['sandbox'] ?? true)) {
                try {
                    $this->sessionManager->setSessionConfig($session, ['sandbox' => $on]);
                } catch (\Throwable) {
                }
            }
            $workspace['sandbox'] = $on;
        }

        $turnOpts['workspace'] = $workspace;
        return $turnOpts;
    }

    private function toSandboxBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'off', 'no'], true);
        }
        return (bool)$value;
    }

    /** 提取传给 ContextBuilder 的选项子集 */
    private function contextOpts(array $turnOpts): array
    {
        $opts = [];
        foreach (['system_prompt_override', 'project', 'project_id', 'skill_codes', 'knowledge_context', 'work_mode_prompt', 'exec_tier', 'workspace', 'goal_loop', 'flow_node', 'flow_context', 'model_code', 'compact', 'compact_events', 'current_prompt', 'disable_rag', 'unattended'] as $key) {
            if (array_key_exists($key, $turnOpts)) {
                $opts[$key] = $turnOpts[$key];
            }
        }
        // BUG-133：compact_events 透传键历史上全代码库无人注入——交互会话自动
        // 压缩（24k 天花触发后体量变现常见）发生时用户零感知：回合突然变「健忘」
        // 无任何解释。默认桥接到回合事件出口（agent_status 状态行，与重试/换模型
        // 同等可见性）；调用方显式传入 false 可关闭（无人值守链路本就无 on_event）。
        if (!array_key_exists('compact_events', $opts) && is_callable($turnOpts['on_event'] ?? null)) {
            $opts['compact_events'] = function (string $type, array $data = []) use ($turnOpts): void {
                if ($type === 'context_compacting') {
                    // 前置：压缩确定发生、summarize 同步 LLM 调用进行中（10-30s 静默期）
                    $this->emitEvent($turnOpts, 'agent_status', [
                        'status' => 'compacting',
                        'message' => '上下文较长，正在压缩早期消息…',
                    ]);
                    return;
                }
                if ($type === 'context_compact') {
                    // 完成：压缩落地
                    $this->emitEvent($turnOpts, 'agent_status', [
                        'status' => 'compacting',
                        'message' => '上下文较长，已压缩 ' . (int)($data['compressed'] ?? 0) . ' 条早期消息…',
                    ]);
                }
            };
        }
        return $opts;
    }

    /**
     * LLM 流式事件出口（provider generateStreamFull 的 on_reasoning/on_content/on_heartbeat 汇聚点）。
     * - thinking → on_event('thinking') 过程事件（前端思考块/节点日志行）
     * - chunk → stream_callback（会话回合）或 on_event('chunk')（流程节点等无 callback 场景）
     * - heartbeat → beat()（resumable 租约续约 + interrupt_at 响应；节流 2s，异常必须上抛）
     */
    private function buildStreamEvents(array $turnOpts): callable
    {
        $state = $turnOpts['_stream_state'] ?? null;
        $streamCallback = $turnOpts['stream_callback'] ?? null;
        return function (string $type, array $data = []) use ($turnOpts, $state, $streamCallback): bool {
            switch ($type) {
                case 'thinking':
                    if ($state instanceof \stdClass) {
                        // 首个 thinking chunk 到达即切换状态（2026-11-27 UX）：
                        // 用户不再面对空白等待——明确告知「模型在深度思考」
                        if (empty($state->reasoningStreamed)) {
                            $this->emitEvent($turnOpts, 'agent_status', ['status' => 'thinking', 'message' => '正在深度思考…']);
                        }
                        $state->reasoningStreamed = true;
                    }
                    $this->emitEvent($turnOpts, 'thinking', $data);
                    break;
                case 'chunk':
                    $content = (string)($data['content'] ?? '');
                    if ($content === '') {
                        return true;
                    }
                    if ($state instanceof \stdClass) {
                        // 首个 content chunk 到达即切换状态：思考结束开始写答案
                        if (empty($state->contentStreamed)) {
                            $this->emitEvent($turnOpts, 'agent_status', ['status' => 'writing', 'message' => '正在写答案…']);
                        }
                        $state->contentStreamed = true;
                    }
                    if (is_callable($streamCallback)) {
                        $streamCallback($content);
                    } else {
                        $this->emitEvent($turnOpts, 'chunk', ['chunk' => $content]);
                    }
                    break;
                case 'heartbeat':
                    // provider 每个 SSE chunk 都回调心跳；节流到 2s 一次，
                    // 既保住 runner 租约（15s）又不至于每 token 一次 DB 写
                    $now = microtime(true);
                    if ($state instanceof \stdClass && $now - (float)$state->lastHeartbeat < 2.0) {
                        return true;
                    }
                    if ($state instanceof \stdClass) {
                        $state->lastHeartbeat = $now;
                    }
                    $this->beat($turnOpts);
                    break;
            }
            return true;
        };
    }

    /**
     * 会话级授权现取（权限审批链 2026-12-01）：按会话 ID 重查数据库读
     * metadata.granted_permissions——不能用内存中的 session 对象，用户点
     * 「本会话授权」时 controller 写的是 DB 行，内存副本全程无感（mid-turn
     * 生效率归零）。取不到/异常一律空集（不影响角色自身授权的原有判定）。
     *
     * @return list<string>
     */
    private function sessionGrants(array $turnOpts): array
    {
        $session = $turnOpts['_session'] ?? null;
        if (!$session instanceof AgentChatSession) {
            return [];
        }
        try {
            $sessionId = (int)$session->getId();
            if ($sessionId <= 0) {
                return [];
            }
            $fresh = $this->sessionManager->getSession($sessionId);
            if (!$fresh) {
                return [];
            }
            $config = $this->sessionManager->getSessionConfig($fresh);
            return array_values(array_filter(array_map('strval', (array)($config['granted_permissions'] ?? []))));
        } catch (\Throwable) {
            return [];
        }
    }

    /** 统一运行事件出口（on_event 回调），失败静默不阻断主流程 */
    private function emitEvent(array $turnOpts, string $type, array $data = []): void
    {
        $onEvent = $turnOpts['on_event'] ?? null;
        if (is_callable($onEvent)) {
            try {
                $onEvent($type, $data);
            } catch (\Weline\Framework\Runtime\Resumable\TaskStopRequestedException|\Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerStopRequestedException $e) {
                // BUG-71：事件出口里的 throwIfStopRequested 被吞=协作停止失效。
                // 事件发射器回调爆炸仍静默（业务事件不影响执行），停止异常必须穿透。
                throw $e;
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 心跳边界（turnOpts.heartbeat）：每次 LLM 调用/工具迭代前触发。
     * 与 on_event 不同——心跳异常（interrupt_at 中止、resumable stop）必须上抛：
     * 协作停止异常由 execute() 落 aborted 留痕后继续上抛（BUG-71），其余异常转 failure。
     */
    private function beat(array $turnOpts): void
    {
        $heartbeat = $turnOpts['heartbeat'] ?? null;
        if (is_callable($heartbeat)) {
            $heartbeat();
        }
    }

    /**
     * 失败留痕（BUG-61）：回合失败/中断时写一行错误说明 assistant 消息，
     * meta.finish 标 error/aborted。写失败静默——回合已经失败，不能再因账本写法
     * 崩掉返回值；session 未建出（首轮即炸）时无从落账直接跳过。
     */
    private function persistTurnFailureNote(?AgentChatSession $session, string $note, array $messageMeta = [], string $finish = 'error'): void
    {
        if (!$session instanceof AgentChatSession || !$session->getId()) {
            return;
        }
        try {
            $meta = is_array($messageMeta) ? $messageMeta : [];
            $metaJson = is_array($meta['meta_json'] ?? null) ? $meta['meta_json'] : [];
            $metaJson['finish'] = $finish;
            $meta['meta_json'] = $metaJson;
            $this->sessionManager->addMessage(
                $session,
                AgentChatMessage::ROLE_ASSISTANT,
                $note,
                [],
                '',
                '',
                $meta
            );
        } catch (\Throwable) {
        }
    }

    private function requestAgentResponse(AgentRole $role, array $messages, array $turnOpts = []): AgentResult
    {
        // 心跳边界：每次 LLM 调用前检查 interrupt/租约续约（mention interrupt_at、resumable stop）
        $this->beat($turnOpts);
        $modelCode = $this->resolveModelCode($role, $turnOpts);
        $scenarioCode = $this->resolveScenarioCode($role);
        $params = $this->buildProviderParams($role, $messages, $turnOpts);
        // provider 流式事件出口：callModelApi 检测到 stream_events 且 provider
        // 支持 generateStreamFull 时逐 token 产出 thinking/chunk/heartbeat；
        // 不支持的 provider 自动回退原 generate 阻塞调用
        $streamEvents = $turnOpts['stream_events'] ?? null;
        $streamState = $turnOpts['_stream_state'] ?? null;
        if (is_callable($streamEvents) && $streamState instanceof \stdClass) {
            $params['stream_events'] = $streamEvents;
            $streamState->contentStreamed = false;
            $streamState->reasoningStreamed = false;
        }

        // BUG-301（2026-12-02 R182 立法）：回合内 failover 税制歼灭——链条推进
        // 成功后结果记忆在共享 streamState，后续迭代直接以记忆目标起步，
        // 不再每迭代重烧「原模型熔断合成错+整条 failover 链」的税（生产实证
        // 7 天 1717 次 failover 事件中 hop1 占 1517——sess2667 单会话 202 次，
        // grok 病位连锁期间每个工具迭代重烧整条链，回合时长成倍膨胀）。
        // 语义边界：
        // ①记忆仅回合内（streamState 生命周期=单次 execute，跨回合自然归零——
        //   熔断器本身已是跨回合记忆，无双重记忆漂移风险）；
        // ②仅当原模型仍熔断时套用——原模型平反（半开探针成功）后自然回归
        //   主路径，故障恢复不留后遗症；
        // ③记忆目标自身熔断则弃用回退正常解析——grok 病位连锁末期目标模型
        //   也进熔断时，不会把回合钉死在记忆上。
        if ($streamState instanceof \stdClass
            && is_string($streamState->failoverMemo ?? null)
            && trim($streamState->failoverMemo) !== '') {
            $memoCode = trim($streamState->failoverMemo);
            $memoBreaker = ObjectManager::getInstance(ModelBreakerService::class);
            if (!$memoBreaker->isBroken($memoCode)
                && $memoBreaker->isBroken((string)$modelCode)
                && $memoCode !== (string)$modelCode) {
                $modelCode = $memoCode;
            }
        }

        $usageService = ObjectManager::getInstance(AgentUsageService::class);
        $usageStartedAt = microtime(true);
        // P0.1 韧性内核（对标 Claude Code）：分类重试——429/5xx/网络/超时指数退避+抖动，
        // 尊重 Retry-After；auth/参数错/上下文打满不重试直接抛。重试耗尽再走下方模型级联。
        // max_attempts 可经 turnOpts 覆盖（派单/巡检等无人值守回合建议 4，交互回合 2-3 控延迟）
        $resilience = ObjectManager::getInstance(TurnResilienceService::class);
        $maxAttempts = max(1, min(8, (int)($turnOpts['retry_max_attempts'] ?? 3)));
        $engine = $this;
        // 空成功熔断（2026-11-28 run#75 立法）：上游 200 但 content 为空且零
        // tool_calls——这不是成功，是渠道假完成（run#75 七节点全部 zombie done、
        // 31 次调用烧 34 万 prompt tokens 产出为零的事故根因）。判定必须包进
        // resilience 闭包内：空响应按 overloaded 类退避重试（渠道轮换有自愈
        // 窗口），耗尽后抛给外层走 ModelFailoverClassifier 换模型级联。
        $assertNonEmptyResponse = static function (array $response, string $code) use ($params): array {
            $content = trim((string)($response['content'] ?? ''));
            $toolCalls = is_array($response['tool_calls'] ?? null) ? $response['tool_calls'] : [];
            if ($content === '' && $toolCalls === []) {
                // BUG-234（2026-12-01 R124 立法）：空响应是两种病理完全不同的混合型
                // 故障，原实现一锅端成 empty_success 按 overloaded 同参重试——
                // ①预算烧干型（empty_budget）：推理模型 CoT+正文共享 max_tokens 预算
                // （生产全模型 4096），复杂回合推理 60-78s 烧干预算后零正文收场
                // （finish_reason=length / reasoning_len>0 双签名）。同参重试对它是
                // 概率彩票且每注 70s+8-10k prompt——sess2667 实证 retry_attempt1/2
                // 各行原样重烧，五家推理模型连环同病灶唯有非推理 glm 独活。
                // 此类不可同参重试（det_err），直接进 failover 级联换模型；
                // ②真·假完成型（empty_success）：秒回零字节零推理（duration 秒级、
                // reasoning_len=0）——渠道假完成维持原 overloaded 退避语义
                // （渠道轮换有自愈窗口）。分型证据链随错误串携带供分类器/监控归因。
                $reasoningLen = mb_strlen(trim((string)($response['reasoning_content'] ?? '')));
                $finishReason = (string)($response['finish_reason'] ?? '');
                $maxTokens = (int)($params['max_tokens'] ?? 0);
                $isBudgetExhausted = $reasoningLen > 0
                    || in_array(strtolower(trim($finishReason)), ['length', 'max_tokens'], true);
                $kind = $isBudgetExhausted ? 'empty_budget' : 'empty_success';
                $ex = new \RuntimeException(
                    $kind . ': provider returned HTTP success with empty content and zero tool calls (model: ' . $code
                    . ', finish=' . ($finishReason !== '' ? $finishReason : '?')
                    . ', reasoning_len=' . $reasoningLen
                    . ', max_tokens=' . $maxTokens . ')'
                );
                // BUG-145 同族（2026-11-30）：empty_success 是「请求已真实发出且 prompt 已烧」
                // 的假成功——200 响应里的真实 usage（含 cached_tokens）随异常携带，
                // 否则 846k/日的失败烧费只能按启发式估算记账，cached 命中经济学永不可见。
                if (is_array($response['usage'] ?? null) && (int)($response['usage']['prompt_tokens'] ?? 0) > 0) {
                    $ex->realUsage = $response['usage'];
                }
                throw $ex;
            }
            return $response;
        };
        // 模型配额熔断预检（2026-11-28 run#80 立法）：grok 免费池 rolling-24h
        // 烧穿期间每个迭代照烧 143s「重试×3+failover」死亡彩票——配额故障是
        // 粘性故障，熔断期内直连主调用零意义，合成 quota 错误直接进级联（零耗时）。
        // 熔断状态跨进程共享（var/agent_model_breaker.json），半开探针自然形成：
        // 到期后第一次真实调用即探针，成功 recordSuccess 平反，失败续期加倍。
        $breaker = ObjectManager::getInstance(ModelBreakerService::class);
        $circuitOpenError = null;
        if ($breaker->isBroken((string)$modelCode)) {
            $remain = $breaker->brokenRemainSeconds((string)$modelCode);
            $circuitOpenError = new \RuntimeException(
                'circuit_open quota: model ' . $modelCode . ' is circuit-broken for ' . $remain . 's more (sticky failure memory, probe skipped)'
            );
        }
        try {
            if ($circuitOpenError !== null) {
                // 记账由下方 catch 统一留痕（circuit_open 错误串可辨识，未实际发请求）
                throw $circuitOpenError;
            }
            // BUG-112（2026-11-30）：resilience 重试的每次失败尝试都是真实烧费的
            // HTTP 调用（empty_success 尤为典型——渠道假完成但 prompt 已烧），此前
            // 只有最终成败记一行——单回合真实消耗是记账的 1-3 倍（maxAttempts×），
            // 失败浪费画像系统性失真（生产 444 次 llm.retry 事件零行对应 usage）。
            // 修复：onRetry 回调（每次可重试失败触发一次）补记 attempt 行——与
            // 最终成败行合起来正好每次真实 HTTP 调用一行账。error 带 retry_attemptN
            // 前缀使监控页可按 attempt 聚合烧费结构。
            $attemptStartedAt = microtime(true);
            $response = $resilience->execute(
                static function () use ($engine, $modelCode, $scenarioCode, $params, $assertNonEmptyResponse, &$attemptStartedAt) {
                    $attemptStartedAt = microtime(true);
                    $resp = $engine->aiService->generateStructured('', $modelCode, $scenarioCode, $params);
                    return $assertNonEmptyResponse(is_array($resp) ? $resp : [], (string)$modelCode);
                },
                function (int $attempt, string $category, float $sleepSec, \Throwable $re) use ($engine, $turnOpts, $modelCode, $usageService, $role, $messages, &$attemptStartedAt): void {
                    $engine->recordUsage($usageService, $role, $messages, '', (string)$modelCode, $turnOpts, $attemptStartedAt, false,
                        'retry_attempt' . $attempt . ' ' . (string)$re->getMessage(), null, [],
                        is_array($re->realUsage ?? null) ? $re->realUsage : null);
                    $engine->emitEvent($turnOpts, 'llm_retry', [
                        'attempt' => $attempt,
                        'category' => $category,
                        'sleep' => round($sleepSec, 1),
                        'model' => $modelCode,
                        'error' => AgentEventBus::clip((string)$re->getMessage()),
                    ]);
                    AgentEventBus::dispatch('llm.retry', [
                        'attempt' => $attempt, 'category' => $category, 'sleep' => round($sleepSec, 1),
                        'model' => $modelCode, 'error' => AgentEventBus::clip((string)$re->getMessage()),
                        'summary' => "llm 重试 #{$attempt} ({$category})",
                    ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                },
                $maxAttempts
            );
            // 主调用成功即平反熔断记录（半开探针通过）
            $breaker->recordSuccess((string)$modelCode);
        } catch (\Throwable $e) {
            $this->recordUsage($usageService, $role, $messages, '', (string)$modelCode, $turnOpts, $usageStartedAt, false, $e->getMessage(), null, [],
                is_array($e->realUsage ?? null) ? $e->realUsage : null);
            // failover-eligible 失败记入熔断器（circuit_open 预检错误本身不重复记——
            // 它是熔断状态的消费而非新证据，重复记账会无限续命）
            if ($circuitOpenError === null && ModelFailoverClassifier::isFailoverEligible($e)) {
                $breaker->recordFailure((string)$modelCode, (string)$e->getMessage());
            }
            // 供应商配额/连接/空成功类故障：沿 failover_model_codes 链多跳级联。
            // BUG-27（2026-11-28 run#79 立法）：单跳 failover 在链式配额风暴下形同虚设——
            // grok 免费池烧穿（602k/600k）+ernie 中文生成 endemic 返空同时发作时，
            // 一跳到 ernie 再空成功即回合死亡，链上 lightning/ultra/auto-free 三个位置
            // 从未被走过。改链式遍历：每跳独立记录/留痕，全部耗尽才抛最后一错。
            if (!ModelFailoverClassifier::isFailoverEligible($e)) {
                throw $e;
            }
            $originalModel = (string)$modelCode;
            $chainTried = [$originalModel => true];
            $lastChainError = $e;
            $lastTried = $originalModel;
            $response = null;
            // 链长度：显式链 + resolveFallbackModelCode 动态兜底各一跳，去重后遍历；
            // 游标跟随 lastTried 前进（失败也要前进——否则 resolveFallback 回同一候选原地打转）
            // run#166（2026-12-08）：上限由写死 5 改动态——现链 9 码时写死 5 使链尾
            // 跨供应商位永不可达；上限 = min(12, 链长+3)（+3 留给 DB 兜底位），
            // 链配置读不到时回退旧常量 5。
            $maxHops = 5;
            try {
                $hopChainCfg = \Weline\Framework\App\Env::module_env('Weline_Agent');
                if (is_array($hopChainCfg) && is_array($hopChainCfg['failover_model_codes'] ?? null)) {
                    $hopChainLen = count($hopChainCfg['failover_model_codes']);
                    if ($hopChainLen > 0) {
                        $maxHops = min(12, $hopChainLen + 3);
                    }
                }
            } catch (\Throwable) {
            }
            for ($hop = 0; $hop < $maxHops; $hop++) {
                $fromCode = $lastTried;
                $fallback = $this->resolveFallbackModelCode($fromCode, array_keys($chainTried));
                if ($fallback === null || isset($chainTried[$fallback])) {
                    break;
                }
                $chainTried[$fallback] = true;
                $lastTried = $fallback;
                $fallbackStartedAt = microtime(true);
                // BUG-364（2026-12-04 R235 实证）：failover 宣告必须在备用模型
                // 生成之前发出——原实现 outcome 事件在 generateStructured 返回后
                // 才发，等于「结果倒填因果」：用户在整个切换死窗（实测 19s+
                // glm 配额死）里只看到「正在思考…」零解释，failover 事件与首个
                // 内容 chunk 同刻到达，状态行从没起到解释延迟的作用。
                // outcome=switching 前端按非 success 分支渲染「正在切换备用通道…」。
                $this->emitEvent($turnOpts, 'llm_failover', [
                    'from' => $fromCode,
                    'to' => $fallback,
                    'hop' => $hop + 1,
                    'outcome' => 'switching',
                    'error' => AgentEventBus::clip((string)$lastChainError->getMessage()),
                ]);
                try {
                    $fallbackResp = $this->aiService->generateStructured('', $fallback, $scenarioCode, $params);
                    // 备用模型同样过空成功熔断——空响应的 failover 等于没 failover
                    $response = $assertNonEmptyResponse(is_array($fallbackResp) ? $fallbackResp : [], (string)$fallback);
                    $breaker->recordSuccess($fallback);
                    $modelCode = $fallback;
                    // BUG-301：链条推进成功的目标写入回合内记忆（streamState 跨迭代共享）——
                    // 后续迭代免烧整条 failover 链直接在记忆目标起步
                    if ($streamState instanceof \stdClass) {
                        $streamState->failoverMemo = (string)$fallback;
                    }
                    $usageStartedAt = $fallbackStartedAt;
                    // BUG-27：failover 跳变必须透上流——否则用户看着「正在思考」死等
                    // 数分钟无说法（2026-11-29 实测 auto/glm-5.3-flash 熔断期交互回合
                    // 60s+ 零字节零解释）。事件进 SSE 由前端状态行消费。
                    $this->emitEvent($turnOpts, 'llm_failover', [
                        'from' => $fromCode,
                        'to' => $fallback,
                        'hop' => $hop + 1,
                        'outcome' => 'success',
                        'error' => AgentEventBus::clip((string)$lastChainError->getMessage()),
                    ]);
                    AgentEventBus::dispatch('llm.failover', [
                        'from' => $fromCode,
                        'to' => $fallback,
                        'hop' => $hop + 1,
                        'error' => AgentEventBus::clip((string)$lastChainError->getMessage()),
                        'outcome' => 'success',
                        'summary' => '配额/连接故障 ' . $fromCode . ' → ' . $fallback,
                    ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                    break;
                } catch (\Throwable $e2) {
                    $this->recordUsage($usageService, $role, $messages, '', $fallback, $turnOpts, $fallbackStartedAt, false, $e2->getMessage(), null, [],
                        is_array($e2->realUsage ?? null) ? $e2->realUsage : null);
                    $this->emitEvent($turnOpts, 'llm_failover', [
                        'from' => $fromCode,
                        'to' => $fallback,
                        'hop' => $hop + 1,
                        'outcome' => 'failed',
                        'error' => AgentEventBus::clip((string)$e2->getMessage()),
                    ]);
                    AgentEventBus::dispatch('llm.failover', [
                        'from' => $fromCode,
                        'to' => $fallback,
                        'hop' => $hop + 1,
                        'error' => AgentEventBus::clip((string)$e2->getMessage()),
                        'outcome' => 'failed',
                        'summary' => '切换模型 ' . $fallback . ' 仍失败',
                    ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                    $lastChainError = $e2;
                    // 链上失败同样记熔断（粘性故障记忆跨迭代/跨进程共享）
                    if (ModelFailoverClassifier::isFailoverEligible($e2)) {
                        $breaker->recordFailure($fallback, (string)$e2->getMessage());
                    }
                    // 不可 failover 类错误（auth/参数错）不继续烧链——后面位置同病灶
                    if (!ModelFailoverClassifier::isFailoverEligible($e2)) {
                        throw $e2;
                    }
                }
            }
            if ($response === null) {
                throw $lastChainError;
            }
        }
        $usageDurationMs = (int)round((microtime(true) - $usageStartedAt) * 1000);

        // 推理兜底：provider 未走流式（无 generateStreamFull 或未产出 reasoning
        // 增量）但返回体携带 reasoning_content 时补发一次 thinking 事件——
        // 思考内容不允许丢；已流式下发过的调用跳过防重复
        $reasoning = trim((string)($response['reasoning_content'] ?? ''));
        $reasoningStreamed = $streamState instanceof \stdClass && $streamState->reasoningStreamed;
        if ($reasoning !== '' && !$reasoningStreamed) {
            $this->emitEvent($turnOpts, 'thinking', ['content' => $reasoning, 'streaming' => false]);
        }

        $result = new AgentResult();
        $result->success = true;
        $result->content = (string)($response['content'] ?? '');
        $result->toolCalls = is_array($response['tool_calls'] ?? null) ? $response['tool_calls'] : [];
        $result->agentCode = (string)$role->getData(AgentRole::schema_fields_CODE);
        $result->modelCode = $modelCode ?? (string)($response['model'] ?? '');
        $result->finishReason = strtolower(trim((string)($response['finish_reason'] ?? '')));
        // BUG-68：MemoryService::buildConversationText 读的是 [{role,content},...] list 形状，
        // 但此前这里只塞 assoc 诊断键——提取提示词对话体恒为空，生产记忆写入恒零。
        // 附 conversation 尾部（最近 user/assistant 各截 1500 字、至多 8 条），
        // 记忆提取拿到真实对话原料；原 assoc 键保留供 persistAssistantToolRequest 诊断消费。
        $conversationTail = [];
        foreach ($messages as $tailMsg) {
            $tailRole = (string)($tailMsg['role'] ?? '');
            if ($tailRole !== 'user' && $tailRole !== 'assistant') {
                continue;
            }
            $tailContent = trim((string)($tailMsg['content'] ?? ''));
            if ($tailContent === '') {
                continue;
            }
            if (mb_strlen($tailContent) > 1500) {
                $tailContent = mb_substr($tailContent, 0, 1500) . '…';
            }
            $conversationTail[] = ['role' => $tailRole, 'content' => $tailContent];
        }
        if (count($conversationTail) > 8) {
            $conversationTail = array_slice($conversationTail, -8);
        }
        $result->messages = [
            'assistant_message' => $response['assistant_message'] ?? null,
            'assistant_content' => $response['assistant_content'] ?? null,
            'conversation' => $conversationTail,
        ];

        $this->recordUsage(
            $usageService,
            $role,
            $messages,
            $result->content,
            (string)($result->modelCode ?? ''),
            $turnOpts,
            $usageStartedAt,
            true,
            '',
            $usageDurationMs,
            $result->toolCalls,
            is_array($response['usage'] ?? null) ? $response['usage'] : null
        );

        return $result;
    }

    /**
     * P7 用量记账：每次模型调用写一条 AgentUsageRecord（成功/失败都记）。
     * 记账内部已兜底，绝不影响主链路。
     */
    private function recordUsage(
        AgentUsageService $usageService,
        AgentRole $role,
        array $messages,
        string $responseContent,
        string $modelCode,
        array $turnOpts,
        float $startedAt,
        bool $success,
        string $error = '',
        ?int $durationMs = null,
        array $toolCalls = [],
        ?array $realUsage = null
    ): void {
        try {
            // BUG-239（2026-12-01 R128 立法）：ENV_TEST 门禁——PHPUnit 进程与生产同库，
            // 引擎单测的失败路径此前直落 usage 账（实证今日 4 行 role_id=7/session None/
            // duration 0-1ms，错误串「QueryProviderInterface mismatch in legacy executeAgent()
            // path」全库唯一出处是 AgentEngineTest 的合成异常——测试自产假信号混入生产
            // 失败聚类挖矿面）。BUG-221（AgentEventBus）同型病灶的记账层镜像：mock 边界
            // 对静态服务定位器不可达，ENV_TEST 是唯一能对齐测试契约的闸门。
            if (defined('ENV_TEST') && ENV_TEST) {
                return;
            }
            $usageRef = is_array($turnOpts['usage_ref'] ?? null) ? $turnOpts['usage_ref'] : [];
            $messageMeta = is_array($turnOpts['message_meta'] ?? null) ? $turnOpts['message_meta'] : [];
            // BUG-103（2026-11-30）：circuit_open 是熔断预检合成错误——请求从未发出
            // （零上游流量、duration≈0），按 messages 全长估算 prompt_tokens 会把熔断
            // 拦截量记成真实消耗。生产实证 24h 301 行 circuit_open 平均 duration_ms=1
            // 却记了 9.9M prompt tokens（占全站消耗 21%），失败浪费画像全失真。
            // 记账口径：未发请求=零 tokens，熔断拦截频次由行数本身表达。
            $noRequestSent = str_starts_with($error, 'circuit_open');
            // BUG-116（2026-11-30）：配置/连接类失败同族——请求从未发出（零上游流量）
            // 却按 messages 全长估算 prompt tokens：「缺少API密钥」10 行记了 72295
            // tokens+38.26 假 cost（usage 2193 单条 33.872 把监控 cost 顶失真）；
            // TCP 连接失败/DNS 解析失败同样零上行。与 circuit_open 的语义差异：
            // circuit_open 是前缀合成错误，这些是供应商/网络层真实错误串的
            // 子串特征（错误经 AI生成失败包装，只能按子串匹配不能按前缀）。
            // 超时/5xx/empty_success 不在此列——请求已发出，prompt 真实烧过。
            if (!$noRequestSent && $error !== '') {
                foreach (['缺少API密钥', 'Failed to connect', 'Could not resolve', 'Connection refused'] as $nrSig) {
                    if (mb_stripos($error, $nrSig) !== false) {
                        $noRequestSent = true;
                        break;
                    }
                }
            }
            // BUG-105（2026-11-30）：tool_calls arguments 是模型生成输出（上游按 completion
            // 计费），只算 content 会把 write 整文/大脚本类主力输出漏光——agentic 循环里
            // 输出大头恰恰在 arguments，输入输出比因此被严重夸大。
            $completionSource = $responseContent;
            foreach ($toolCalls as $tc) {
                if (!is_array($tc)) {
                    continue;
                }
                $args = $tc['arguments'] ?? ($tc['function']['arguments'] ?? '');
                if (is_string($args)) {
                    $completionSource .= $args;
                } elseif (is_array($args)) {
                    $completionSource .= (string)json_encode($args, JSON_UNESCAPED_UNICODE);
                }
            }
            // BUG-113（2026-11-30）：角色未显式绑模型（model_id=0 且无 turn 覆盖）时
            // $modelCode 为 null→强转空串落账，真实物理模型是 AiService 场景默认解析
            // （group/never-stuck 等），监控页模型维度归因出现大片「无名消耗」盲区
            // （生产 849 行空 model_code）。记账前补解析默认模型真实 code 落账。
            if ($modelCode === '') {
                try {
                    // BUG-121 联动（2026-11-30 R52）：场景感知兜底——角色带自定义
                    // scenario_adapter 时解析其 default 而非全局 null 场景（原 BUG-113
                    // 修复用 null 场景，adapter 系角色仍可能归因错键）。
                    $resolved = $this->aiService->resolveModel(null, $this->resolveScenarioCode($role));
                    $modelCode = (string)($resolved['model_code'] ?? $resolved['code'] ?? '');
                } catch (\Throwable) {
                }
            }
            // BUG-145（2026-11-30）：真实 usage 经 generateStructured 透传（成功路径），
            // empty_success 假成功经异常 realUsage 属性携带（请求已发出 prompt 已烧）——
            // 上游诚实计数（含 reasoning_tokens）替代启发式估算，cached_tokens 缓存命中量
            // 落账使 prefix-cache 经济学可观测（裸探实证 nemotron run2 命中 2112/2430=87%）。
            // 其余失败路径（传输层错误/超时无响应体）无真实 usage 可得，维持估算口径。
            $realPrompt = 0;
            $realCompletion = 0;
            $cachedTokens = 0;
            $usageSource = 'est';
            if (is_array($realUsage)) {
                $realPrompt = (int)($realUsage['prompt_tokens'] ?? 0);
                $realCompletion = (int)($realUsage['completion_tokens'] ?? 0);
                $cachedTokens = (int)($realUsage['prompt_tokens_details']['cached_tokens'] ?? 0);
                if ($realPrompt > 0 || $realCompletion > 0) {
                    $usageSource = 'real';
                }
            }
            $estPrompt = $usageService->estimateMessagesTokens($messages);
            $estCompletion = $usageService->estimateTokens($completionSource);
            $usageService->record([
                'project_id' => (int)($turnOpts['project_id'] ?? $messageMeta['project_id'] ?? 0),
                'role_id' => (int)$role->getId(),
                'agent_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'session_id' => (int)($turnOpts['session_id'] ?? 0),
                'ref_type' => (string)($usageRef['type'] ?? AgentUsageRecord::REF_CHAT_TURN),
                'ref_id' => (int)($usageRef['id'] ?? 0),
                'model_code' => $modelCode,
                'prompt_tokens' => $noRequestSent ? 0 : ($usageSource === 'real' ? $realPrompt : $estPrompt),
                'completion_tokens' => $noRequestSent ? 0 : ($usageSource === 'real' ? $realCompletion : $estCompletion),
                'cached_tokens' => $cachedTokens,
                'usage_source' => $usageSource,
                'duration_ms' => $durationMs ?? (int)round((microtime(true) - $startedAt) * 1000),
                'status' => $success ? AgentUsageRecord::STATUS_SUCCESS : AgentUsageRecord::STATUS_FAILED,
                'error' => $error,
            ]);
        } catch (\Throwable) {
        }
    }

    private function buildProviderParams(AgentRole $role, array $messages, array $turnOpts = []): array
    {
        $params = $role->getModelConfig();
        $params['messages'] = $messages;
        $params['is_backend'] = true;

        // 单次 LLM 调用硬超时（秒）——防 900s 默认 × N 次重试造成回合级死锁。
        // turnOpts.llm_timeout 可显式覆盖（派单/巡检等长任务场景）；
        // 未显式禁用（disable_ai_timeout）时强制注入默认 180s。
        // 流式 generateStreamFull 路径同样读到该值（resolveStreamTimeout → resolveRequestTimeout）。
        // BUG-15 复测实测（2026-11-27）：模型 config 自带 timeout=180 时
        // array_key_exists 守卫会让 llm_timeout=480 显式覆盖静默失效——
        // 组织编排大 prompt×多工具 schema 必超 180s。显式 llm_timeout 是
        // 任务级意图，必须胜过模型默认超时。
        // BUG-25（2026-11-28 run#77 立法）：流式路径 resolveStreamTimeout 默认
        // enforce_timeout_in_stream=false → CURLOPT_TIMEOUT=0 无限挂，low_speed
        // 兜底 DEFAULT_STREAM_LOW_SPEED_TIME=900s——上游近死流 trickle 时回合
        // 挂死 15 分钟（实测 grok 915s、glm 567s）。智能体路径一律强制 enforce：
        // 超时掐断归 TurnResilienceService 分类重试 + failover 管，近死流不值得等。
        if (empty($params['disable_ai_timeout'])) {
            $explicit = (int)($turnOpts['llm_timeout'] ?? 0);
            if ($explicit > 0) {
                $params['timeout'] = max(30, min(600, $explicit));
                // BUG-15 复测实测（2026-11-27 run3 任务 #285）：无人值守回合走
                // 非流式 generateStructured，慢速熔断 low_speed_time 按 timeout/4
                // 导出（480→120s）。生产规模 prompt（40k tokens）上游生成 120s+
                // 静音期常态，非流式无任何字节流——low_speed 必误杀，实测
                // 45.9k prompt 126.3s 被掐。显式放宽 llm_timeout 的回合意图就是
                // 「给慢生成留时间」，low_speed 上限必须与 timeout 对齐。
                if (!array_key_exists('low_speed_time', $params)) {
                    $params['low_speed_time'] = $params['timeout'];
                }
            } elseif (!array_key_exists('timeout', $params)) {
                // 默认上限随 max_tokens 伸缩：tool_calls 里大文章/脚本正文也吃输出
                // 预算（16384 tokens 全量生成 ~35tps 需 460s+），一刀切 180s 会误杀
                // 长生成节点（run#77 content_plan 实测单轮 900s+ 无流式熔断的镜像面）。
                $maxTokens = max(0, (int)($params['max_tokens'] ?? 0));
                $params['timeout'] = max(180, min(600, 120 + (int)ceil($maxTokens / 40)));
            }
            if (!array_key_exists('enforce_timeout_in_stream', $params)) {
                $params['enforce_timeout_in_stream'] = true;
            }
        }

        $extraCodes = $turnOpts['skill_codes'] ?? [];
        $extraCodes = is_array($extraCodes) ? array_values(array_filter(array_map(
            static fn($c) => strtolower(trim((string)$c)),
            $extraCodes
        ))) : [];
        $execTier = strtolower(trim((string)($turnOpts['exec_tier'] ?? 'code')));
        // 流程节点 skill_codes：mode=replace 且非空 → 覆盖角色技能清单；否则与角色取并集
        $skillMode = strtolower(trim((string)($turnOpts['skill_codes_mode'] ?? 'union')));
        if ($skillMode === 'replace' && $extraCodes !== []) {
            $tools = $this->skillManager->getToolsForCodes($extraCodes);
        } else {
            $tools = $this->skillManager->getToolsForRole($role, $extraCodes);
        }
        // 执行档位工具白名单：ask 无工具；plan 排除危险/需确认技能；code 全量
        if ($execTier === 'ask') {
            $tools = [];
        } elseif ($execTier === 'plan' && !empty($tools)) {
            // BUG-102 承诺-过滤口径对齐（2026-11-30）：plan 档提示词承诺「禁止任何写入、
            // 删除、执行类工具」，此前引擎只按 is_dangerous/requires_confirmation 过滤——
            // 而写操作语义危险标记只是其子集：team.setup（创建角色/团队）、role.manage
            // （改角色）、schedule.manage（改调度）、flow.run（发起真实执行）、flow.canvas
            // （改编排）这些组织写/执行技能全部漏过过滤器，「只读分析」承诺名存实亡。
            // 豁免口径：org.route 保留（plan 档向上汇报/ask 是其生命线，写动作有
            // require_approval 二级闸）；todo.write 保留（任务清单是分析产出的记账载体，
            // 无组织副作用）。
            $planWriteBlacklist = ['team.setup', 'role.manage', 'schedule.manage', 'flow.run', 'flow.canvas'];
            $tools = array_values(array_filter($tools, function (array $tool) use ($planWriteBlacklist): bool {
                $name = (string)($tool['name'] ?? '');
                if (in_array($name, $planWriteBlacklist, true)) {
                    return false;
                }
                $skill = $this->skillManager->getSkill($name);
                if (!$skill) {
                    return true; // 未登记技能不过滤（插件动态工具等）
                }
                return (int)$skill->getData(AgentSkill::schema_fields_IS_DANGEROUS) !== 1
                    && (int)$skill->getData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION) !== 1;
            }));
        }
        // BUG-124（2026-11-30 生产实证）：广告-执行权限错配歼灭。角色技能清单
        // 与权限授权是两套独立数据——general 角色 skills 含 shell.execute 但
        // permissions 无 shell.execute 授权时，模型看得见工具、一调就 Permission
        // denied，然后开始「换参数再试」死循环（实测单回合 214k prompt 大部分烧在
        // 注定失败的调用上）。type.action 层面无任何授权覆盖的技能直接从广告剔除：
        // 模型不知道有这工具，才会开口向用户说明或选可行替代路径。
        // 授权带 scope（shell.execute:ls*）的保守保留——存在参数使命中，执行期
        // validate() 精确裁决。
        if (!empty($tools)) {
            // 会话级授权合并（权限审批链 2026-12-01）：用户批「本会话授权」后
            // granted_permissions 落会话 metadata——mid-turn 生效要求广告面按批现取，
            // 否则批准当轮后续迭代的工具清单里该工具仍然缺席（批了等于没批）。
            $advertsExtraGrants = $this->sessionGrants($turnOpts);
            $tools = array_values(array_filter($tools, function (array $tool) use ($role, $advertsExtraGrants): bool {
                $name = (string)($tool['name'] ?? '');
                if ($name === '') {
                    return false;
                }
                try {
                    return $this->permissionValidator->canEverUse($name, $role, $advertsExtraGrants);
                } catch (\Throwable) {
                    return true; // 判定异常保守放行（执行期 validate 兜底）
                }
            }));
        }
        if (!empty($tools)) {
            $params['tools'] = $tools;
        }

        return $params;
    }

    private function withCurrentPrompt(array $messages, string $prompt): array
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (($messages[$index]['role'] ?? '') === AgentChatMessage::ROLE_USER) {
                $content = $messages[$index]['content'] ?? null;
                if (is_array($content)) {
                    // 多模态 parts：只替换文本段，保留 image_url 段
                    foreach ($content as $pi => $part) {
                        if (is_array($part) && ($part['type'] ?? '') === 'text') {
                            $content[$pi]['text'] = $prompt;
                            $messages[$index]['content'] = $content;
                            return $messages;
                        }
                    }
                    $content[] = ['type' => 'text', 'text' => $prompt];
                    $messages[$index]['content'] = $content;
                    return $messages;
                }
                $messages[$index]['content'] = $prompt;
                return $messages;
            }
        }

        $messages[] = [
            'role' => AgentChatMessage::ROLE_USER,
            'content' => $prompt,
        ];

        return $messages;
    }

    private function persistAssistantToolRequest(AgentChatSession $session, AgentResult $result, array $turnOpts = []): void
    {
        $assistantMessage = is_array($result->messages['assistant_message'] ?? null)
            ? $result->messages['assistant_message']
            : null;

        $toolCalls = $assistantMessage['tool_calls'] ?? $result->toolCalls;
        if (!is_array($toolCalls) || empty($toolCalls)) {
            $toolCalls = $result->toolCalls;
        }

        // BUG-143 同族：assistant tool_calls arguments 常含 write 整文/大脚本
        // （一次写 16K 文章即永久 +16K 重发债）。arguments 全量审计件在
        // AgentToolCall 行（processToolCalls setArguments 先于执行落库），
        // 会话消息副本外溢无损；信封保持 JSON 字符串形态兼容 wire 重建。
        foreach ($toolCalls as $ti => $tc) {
            if (!is_array($tc)) {
                continue;
            }
            $tcId = (string)($tc['id'] ?? '');
            $tcName = (string)($tc['function']['name'] ?? $tc['name'] ?? '');
            if (isset($tc['function']['arguments'])) {
                $raw = $tc['function']['arguments'];
                $rawStr = is_string($raw) ? $raw : (string)json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $toolCalls[$ti]['function']['arguments'] = $this->spillLargePayload($rawStr, $tcId, $tcName, 'args', $turnOpts);
            } elseif (isset($tc['arguments'])) {
                $raw = $tc['arguments'];
                $rawStr = is_string($raw) ? $raw : (string)json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $toolCalls[$ti]['arguments'] = $this->spillLargePayload($rawStr, $tcId, $tcName, 'args', $turnOpts);
            }
        }

        $content = (string)($assistantMessage['content'] ?? $result->content);
        $this->sessionManager->addMessage(
            $session,
            AgentChatMessage::ROLE_ASSISTANT,
            $content,
            $toolCalls
        );
    }

    private function resolveModelCode(AgentRole $role, array $turnOpts = []): ?string
    {
        $override = trim((string)($turnOpts['model_code'] ?? ''));
        if ($override !== '') {
            return $override;
        }

        $modelId = (int)$role->getData(AgentRole::schema_fields_MODEL_ID);
        if ($modelId <= 0) {
            // BUG-121（2026-11-30 R52）：角色未显式绑模型时返回 null 会使调用链起点
            // modelCode 恒为空串——①熔断预检 isBroken('') 形同虚设（熔断键位以真实
            // 物理模型为键，空键永不命中）；②quota 烧穿后 failover 级联解出的
            // 真实物理模型行记账键位正确，但默认模型本身的失败/重试行全部丢失
            // 模型维度归因（近 48h 空 model_code 行 45 笔 2.4M prompt tokens 全部
            // 100% 失败，正是这条盲道）；③empty_success 重试链的 breaker 记忆
            // 同样记空键，后续回合零拦截效果。场景默认解析（与 generateStructured
            // 内部 selectModel 同口径的 adapter default）把真实物理模型提前到链
            // 起点——熔断预检/级联游标/记账归因三面全部转正。解析失败退回 null
            // 保持原语义（极端：adapter 未配 default 时由 AiService 自身兜底）。
            try {
                $resolved = $this->aiService->resolveModel(null, $this->resolveScenarioCode($role));
                $code = trim((string)($resolved['model_code'] ?? $resolved['code'] ?? ''));
                if ($code !== '') {
                    return $code;
                }
            } catch (\Throwable) {
            }
            return null;
        }

        $modelPrototype = $this->aiModel ?? ObjectManager::getInstance(AiModel::class);
        $model = clone $modelPrototype;
        $model->load($modelId);
        if (!$model->getId()) {
            return null;
        }

        $boundCode = (string)$model->getData(AiModel::schema_fields_MODEL_CODE);
        // 模态护栏（2026-12-16，生产定罪）：角色被绑到 text2image/text2video/embedding
        // 等主营模态非 text2text 的模型时，所有文本回合注定 provider 404/invalid——
        // 生产实证 general/assistant 默认角色被绑 gemini-2.5-flash-image（text2image），
        // 画布全部回合 circuit_open 全灭。绑错不是「用户意志要尊重」，是配置病：
        // 文本引擎拿非文本模型没有任何合法用途。落回场景默认解析（与未绑模型同路
        // 径），并留日志让运维发现配置漂移。
        if (!$model->supportsPrimaryModality(AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)) {
            try {
                \w_log_warning(sprintf(
                    '[Weline_Agent] role(id=%d, code=%s) bound model #%d %s has primary_modality=%s, not text2text; falling back to scenario default resolution',
                    (int)$role->getId(),
                    (string)$role->getData(AgentRole::schema_fields_CODE),
                    $modelId,
                    $boundCode,
                    (string)$model->getPrimaryModality()
                ));
            } catch (\Throwable) {
            }
            try {
                $resolved = $this->aiService->resolveModel(null, $this->resolveScenarioCode($role));
                $code = trim((string)($resolved['model_code'] ?? $resolved['code'] ?? ''));
                if ($code !== '') {
                    return $code;
                }
            } catch (\Throwable) {
            }
            return null;
        }

        return $boundCode;
    }

    /** failover 切换最低上下文窗口（用户要求：小于 256k 的模型不参与切换） */
    private const FAILOVER_MIN_CONTEXT_TOKENS = 256_000;

    /**
     * failover 候选是否满足上下文窗口门槛（>=256k 才允许切换）。
     * 实时按目录/启发式判定；auto/路由组不按单一固定窗口拦死（组内模型实时变化），
     * 交给路由实时选择，但仍受熔断/可用性过滤。
     */
    private function isFailoverContextEligible(string $modelCode, string $modelName = ''): bool
    {
        try {
            $ctx = ObjectManager::getInstance(ModelContextService::class);
            if ($ctx->isAutoContext($modelCode, $modelName)) {
                return true;
            }
            return $ctx->contextTokens($modelCode, $modelName) >= self::FAILOVER_MIN_CONTEXT_TOKENS;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 备选模型解析：active + text2text、排除当前失败模型，
     * 优先 is_default，再按 id 升序取第一个可用项；无候选返回 null。
     *
     * 跨供应商优先（BUG-18，2026-11-28 立法）：故障若是供应商/网关级的
     * （magpie 网关挂、上游渠道层流式中断），同供应商内 failover 必然
     * 同病灶复发——第一遍只取供应商≠当前模型的候选，全同供应商时才
     * 退而求其次。当前模型查不到供应商时保持原顺序语义。
     */
    private function resolveFallbackModelCode(string $currentCode, array $excludeCodes = []): ?string
    {
        try {
            $current = trim($currentCode);
            // run#166（2026-12-08）：本轮已试集合（级联主循环传入）——链段与 DB 段共用，
            // 防 DB 兜底候选游标丢失后回同一模型原地打转。当前模型恒在排除内。
            $excludeSet = [];
            foreach ((array)$excludeCodes as $ec) {
                $et = trim((string)$ec);
                if ($et !== '') {
                    $excludeSet[$et] = true;
                }
            }
            if ($current !== '') {
                $excludeSet[$current] = true;
            }
            // 配额/连接级 failover 同样尊重 failover_model_codes 显式链
            // （2026-11-28 run#76 立法）：随机抓 is_default 常抓回病灶渠道路由
            // （实测 auto/glm-5.3-flash 配额已尽仍被选为 fallback 秒死）——
            // 显式链是运维意志，优先于 is_default 随机性
            $chain = [];
            try {
                $config = \Weline\Framework\App\Env::module_env('Weline_Agent');
                if (is_array($config) && is_array($config['failover_model_codes'] ?? null)) {
                    $chain = array_values(array_filter(array_map('strval', $config['failover_model_codes'])));
                }
            } catch (\Throwable) {
            }
            // 多跳链遍历（BUG-27 修正，2026-11-28）：链上取「当前位置之后」的第一个
            // active 候选——原实现恒返回链首，链式级联第二跳起永远原地打转（ernie
            // 失败后问 ernie 下一个是谁，答案还是 ernie）。当前不在链上时从头取。
            // run#166（2026-12-08）：游标选择收口到 ModelFailoverClassifier::nextChainCandidate
            // 纯函数（已试集 ∪ 熔断集跳过；熔断跳过不挡下游位置，run#80 立法不变）；
            // 门禁不过者加入已试集继续向后，直到链尾。
            $breaker = ObjectManager::getInstance(ModelBreakerService::class);
            $brokenChainCodes = [];
            foreach ($chain as $chainCode) {
                $cc = trim((string)$chainCode);
                if ($cc !== '' && $breaker->isBroken($cc)) {
                    $brokenChainCodes[] = $cc;
                }
            }
            $chainTriedList = array_keys($excludeSet);
            while (true) {
                $candidate = ModelFailoverClassifier::nextChainCandidate($chain, $current, $chainTriedList, $brokenChainCodes);
                if ($candidate === null) {
                    break;
                }
                $probe = clone ObjectManager::getInstance(AiModel::class);
                $hit = $probe->reset()->clearQuery()
                    ->where(AiModel::schema_fields_MODEL_CODE, $candidate)
                    ->where(AiModel::schema_fields_STATUS, AiModel::STATUS_ACTIVE)
                    // BUG-329（2026-12-03）：合取 is_active——toggleStatus/批量停用
                    // 只写 is_active，status 是编辑表单生命周期遗留列；单读 status
                    // 会把用户在 UI 明确停用的模型继续选进 failover 生产路径
                    ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                    ->find()->fetch();
                $hitName = ($hit && (int)$hit->getId() > 0) ? (string)$hit->getData(AiModel::schema_fields_NAME) : '';
                // 上下文门槛：小于 256k 的模型自动切换时不考虑（用户要求）
                if (!$this->isFailoverContextEligible($candidate, $hitName)) {
                    $chainTriedList[] = $candidate;
                    continue;
                }
                // BUG-152：供应商无可用账户的模型跳链——active 但零账户供应商注定秒死
                if ($hit && (int)$hit->getId() > 0 && $this->modelHasViableAccount($hit)) {
                    return $candidate;
                }
                $chainTriedList[] = $candidate;
            }
            $models = clone ObjectManager::getInstance(AiModel::class);
            $rows = $models->reset()->clearQuery()
                ->where(AiModel::schema_fields_STATUS, AiModel::STATUS_ACTIVE)
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AiModel::schema_fields_ID, 'ASC')
                // run#171（2026-12-08）窗口扩容：id ASC 下 LIMIT 20 恰在 id 60 截断，
                // magpie auto 组健康位（id 62-100：auto/deepseek-v4.1-flash、group/never-stuck
                // 等）全在窗外 → 免费池集体熔断时 DB 兜底只剩 google/anthropic/openai
                // 无账户位，级联必死。60 行仍是有界窗口（防全表扫），且 BUG-18 跨供应商
                // 优先逻辑按序取第一个，扩容不改变前序选择顺序。
                ->limit(60)
                ->select()->fetchArray();
            $currentSupplier = '';
            $candidates = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''));
                if ($code === '') {
                    continue;
                }
                if ($code === $current) {
                    $currentSupplier = trim((string)($row[AiModel::schema_fields_SUPPLIER] ?? ''));
                    continue;
                }
                // run#166：本轮已试过的模型不再进 DB 兜底（防游标丢失后回同一候选）
                if (isset($excludeSet[$code])) {
                    continue;
                }
                // 上下文门槛：小于 256k 的模型自动切换时不考虑
                $name = trim((string)($row[AiModel::schema_fields_NAME] ?? ''));
                if (!$this->isFailoverContextEligible($code, $name)) {
                    continue;
                }
                $candidates[] = [
                    'code' => $code,
                    'supplier' => trim((string)($row[AiModel::schema_fields_SUPPLIER] ?? '')),
                    // BUG-152：无可用账户供应商的候选预标记——active 但注定
                    // getAvailableAccount=null 秒死的模型不进 failover 序列
                    'viable' => $this->supplierHasViableAccount(trim((string)($row[AiModel::schema_fields_SUPPLIER] ?? ''))),
                ];
            }
            // 第一遍：跨供应商候选（网关/供应商级故障时唯一有意义的 failover）
            if ($currentSupplier !== '') {
                foreach ($candidates as $c) {
                    if ($c['supplier'] !== '' && $c['supplier'] !== $currentSupplier && !$breaker->isBroken($c['code']) && ($c['viable'] ?? true)) {
                        return $c['code'];
                    }
                }
            }
            // 第二遍：任意候选（保持原语义兜底）
            foreach ($candidates as $c) {
                if (!$breaker->isBroken($c['code']) && ($c['viable'] ?? true)) {
                    return $c['code'];
                }
            }
        } catch (\Throwable) {
        }
        return null;
    }

    private function resolveScenarioCode(AgentRole $role): string
    {
        $scenarioCode = (string)$role->getData(AgentRole::schema_fields_SCENARIO_ADAPTER_CODE);
        return $scenarioCode !== '' ? $scenarioCode : 'agent';
    }

    /**
     * 模型供应商是否存在可用账户（BUG-152，2026-11-30）。
     *
     * failover 链解析此前只查模型行 active——google/anthropic 这类零账户
     * 供应商的模型选进链注定在 executeAgent 的 getAvailableAccount=null
     * 处秒死（ErrorMessageHelper::getMissingAccountMessage），白烧一跳
     * failover 时间+一轮注定失败的请求。链解析与执行期同一可执行性谓词：
     * 账户解析失败（异常/不支持供应商）保守判可用——不要把未知当死亡，
     * 执行期的诚实错误比链解析错杀更有诊断价值。
     */
    private function modelHasViableAccount(AiModel $model): bool
    {
        try {
            $accountService = ObjectManager::getInstance(AccountService::class);
            $providerCode = $accountService->getProviderByModel($model);
            if (!$providerCode) {
                return true; // 供应商不可判定——保守放行，执行期自会诚实报错
            }
            return $this->supplierHasViableAccount($providerCode);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * 供应商是否有可用账户（进程内缓存——failover 解析一轮扫多候选，
     * 账户表进程内不变；执行期同口径 allowZeroBalance=false）
     *
     * BUG-333（2026-12-03 R208，初稿误标 BUG-331 与定价残值案撞号后改正）：
     * connection_status=success 是年代快照谎言
     * （账户表 connection_test_time 全空实证——本地账户种子即 success 从未真测），
     * workbuddy（127.0.0.1:8788）服务死亡后通用助手/failover 链仍每回合先烧一跳
     * connect refused 再降级。追加回环 TCP 活性门：base_url 指向 127.0.0.1/localhost
     * 且端口拒连的供应商判不可行（ProviderLivenessProbe 语义——远端保守放行，
     * magpie 漂移端口跟随 gateway.json）。
     */
    private function supplierHasViableAccount(string $providerCode): bool
    {
        // run#166（2026-12-08）：缓存加 60 秒 TTL——WLS 长驻 worker 中供应商死活
        // 会变（账户失效/恢复、本地网关重启），永不过期缓存会长期跳过已恢复
        // 供应商或长期选中已死供应商。过期重探，判定失败保守放行语义不变。
        static $cache = [];
        $providerCode = strtolower(trim($providerCode));
        if ($providerCode === '') {
            return true;
        }
        $now = time();
        if (isset($cache[$providerCode]) && ($now - (int)($cache[$providerCode]['t'] ?? 0)) < 60) {
            return (bool)$cache[$providerCode]['v'];
        }
        try {
            $accountService = ObjectManager::getInstance(AccountService::class);
            $viable = $accountService->getAvailableAccount($providerCode) !== null;
            if ($viable) {
                $viable = $this->supplierEndpointAlive($providerCode);
            }
        } catch (\Throwable) {
            $viable = true; // 判定失败保守放行
        }
        $cache[$providerCode] = ['v' => $viable, 't' => $now];
        return $viable;
    }

    /**
     * 回环供应商端点活性（BUG-333）：账户 base_url（缺省回落 vendor 元数据）
     * 经 ProviderLivenessProbe 判定；非回环/解析失败一律放行（保守语义）。
     */
    private function supplierEndpointAlive(string $providerCode): bool
    {
        try {
            $baseUrl = '';
            try {
                $accountService = ObjectManager::getInstance(AccountService::class);
                $account = $accountService->getAvailableAccount($providerCode, true);
                if ($account && $account->getId()) {
                    $baseUrl = trim((string)$account->getData('base_url'));
                }
            } catch (\Throwable) {
            }
            if ($baseUrl === '') {
                $vendorBase = \Weline\Ai\Service\Provider\VendorConfigManager::getBaseUrl($providerCode);
                $baseUrl = trim((string)($vendorBase ?? ''));
            }
            if ($baseUrl === '') {
                return true;
            }
            return ObjectManager::getInstance(\Weline\Ai\Service\ProviderLivenessProbe::class)->isAlive($baseUrl, $providerCode);
        } catch (\Throwable) {
            return true; // 探针自身故障绝不锁活口
        }
    }

    /**
     * 幻觉 failover 目标解析（BUG-18）：与 resolveFallbackModelCode（配额/连接
     * 级，is_default 优先）分层——幻觉仿写是「上游丢工具面」语义，is_default
     * 很可能正是病灶渠道路由，故首选模块配置 failover_model_codes 显式链
     * （默认 auto/free：2026-11-28 裸探 3/3 结构化 tool_calls 稳定透传）。
     * 链上候选须在 w_ai_model 存在且 active、且不等于当前模型；链空/全无效
     * 时最后兜底 resolveFallbackModelCode（随机其他模型总比失败强）。
     */
    private function resolveFailoverModelCode(string $currentCode): ?string
    {
        $current = trim($currentCode);
        $chain = ['auto/free'];
        try {
            // 模块配置读取（2026-11-28 修复）：Env 无 getModuleConfig 实例方法，
            // 原调用静默 Error 被 catch 吞掉、配置永不生效——正确姿势是静态
            // module_env（读模块 etc/env.php）
            $config = \Weline\Framework\App\Env::module_env('Weline_Agent');
            if (is_array($config) && is_array($config['failover_model_codes'] ?? null) && $config['failover_model_codes'] !== []) {
                $chain = array_values(array_filter(array_map('strval', $config['failover_model_codes'])));
            }
        } catch (\Throwable) {
        }
        try {
            $breaker = ObjectManager::getInstance(ModelBreakerService::class);
            foreach ($chain as $candidate) {
                $candidate = trim((string)$candidate);
                if ($candidate === '' || $candidate === $current) {
                    continue;
                }
                // 熔断期内的候选跳过（幻觉仿写与配额级联共用粘性故障记忆）
                if ($breaker->isBroken($candidate)) {
                    continue;
                }
                $model = clone ObjectManager::getInstance(AiModel::class);
                $row = $model->reset()->clearQuery()
                    ->where(AiModel::schema_fields_MODEL_CODE, $candidate)
                    ->where(AiModel::schema_fields_STATUS, AiModel::STATUS_ACTIVE)
                    // BUG-329（2026-12-03）：合取 is_active——停用语义在 is_active
                    ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                    ->find()->fetch();
                if ($row && (int)$row->getId() > 0) {
                    // BUG-152：供应商无可用账户的模型跳链（同 resolveFallbackModelCode 口径）
                    if (!$this->modelHasViableAccount($row)) {
                        continue;
                    }
                    return $candidate;
                }
            }
        } catch (\Throwable) {
        }
        return $this->resolveFallbackModelCode($current);
    }

    private function formatExecutionError(\Throwable $e): string
    {
        $message = trim($e->getMessage());
        if ($message === '') {
            return 'The AI assistant failed to execute. Please try again later.';
        }

        if (str_contains($message, 'QueryProviderInterface') || str_contains($message, 'executeAgent(') || str_contains($message, 'executeAgentStream')) {
            return 'The AI assistant is not fully configured yet. Please configure an AI model and provider account first.';
        }

        // BUG-214（2026-12-01 R103）：ErrorMessageHelper::getErrorMessageWithConfigLink
        // 给「缺少API密钥配置」类错误内嵌 <a> 链接——那是后台 toast innerHTML 渲染面
        // 的设计；但同一异常文本穿透 agent 管道（chat 气泡 textContent 直渲/DB 留痕/
        // trajectory 挖矿/上下文回放喂模型）后 HTML 变裸 markup 污染四处
        // （7 天 5 例「缺少API密钥配置 <a href=...」聚类实证）。agent 通道是纯文本
        // 世界：<a> 降级为「文本: URL」可读形态，其余标签剥除，URL 线索保留可挖矿。
        $message = self::normalizeInlineHtml($message);

        return $message;
    }

    /** <a href>降级为「文本: URL」、其余标签剥除的纯文本归一化（BUG-214） */
    private static function normalizeInlineHtml(string $text): string
    {
        if (!str_contains($text, '<')) {
            return $text;
        }
        $text = (string)preg_replace_callback(
            '/<a\s[^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/is',
            static function (array $m): string {
                $label = trim((string)preg_replace('/<[^>]+>/', '', $m[2]));
                $href = trim($m[1]);
                if ($label === '') {
                    return $href;
                }
                return $href !== '' ? ($label . ': ' . $href) : $label;
            },
            $text
        );
        $text = (string)preg_replace('/<\/?(?:br|p|div|span|b|i|em|strong|code|pre)[^>]*>/i', '', $text);
        // 残余未知标签兜底剥除（仅当仍像 markup——JSON 载荷里的 <> 不常见，误伤面趋零）
        if (preg_match('/<[a-z][a-z0-9]*\s[^>]*>/i', $text)) {
            $text = (string)preg_replace('/<[a-z][a-z0-9]*\s[^>]*>/i', '', $text);
            $text = (string)preg_replace('/<\/[a-z][a-z0-9]*>/i', '', $text);
        }
        return trim((string)preg_replace('/[ \t]{2,}/', ' ', $text));
    }

    private function processToolCalls(array $toolCalls, AgentRole $role, AgentChatSession $session, array $turnOpts = []): array
    {
        $toolResults = [];
        // P1 事件总线 ctx（漏斗 emitToolResultEvent 统一消费）
        $turnOpts['_bus_ctx'] = [
            'session_id' => (int)$session->getId(),
            'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
            'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
        ];

        // 审批熔断（2026-12-11，sess3316 实证 3 连审批超时 ×120s 烧迭代预算）：
        // 同一回合第一次审批未获响应（超时/拒绝/通道异常）后，后续需要审批的工具
        // 不再重复死等 120 秒，直接沿用该终局决定并给教学文案。
        // 状态在 $this->approvalStall（回合级属性）：execute() 开始重置，跨工具批次延续。
        foreach ($toolCalls as $toolCall) {
            $skillCode = $toolCall['name'] ?? $toolCall['function']['name'] ?? '';
            $arguments = $toolCall['arguments'] ?? $toolCall['function']['arguments'] ?? [];
            $toolCallId = (string)($toolCall['id'] ?? '');

            $this->emitEvent($turnOpts, 'tool_call', [
                'tool_call_id' => $toolCallId,
                'skill_code' => (string)$skillCode,
                'arguments' => is_string($arguments) ? $arguments : json_encode($arguments, JSON_UNESCAPED_UNICODE),
            ]);

            // BUG-157（2026-11-30）：模型生成残缺/非法 JSON 时 json_decode ?? [] 静默
            // 退化空数组——「输入坏了」被转化成下游莫名其妙的错（「未知 action: 」、
            // fs.write 无 path 的 Permission denied），病灶与症状跨层断裂，模型永远
            // 不知道自己的 JSON 没闭合，下一迭代照犯。非空输入解析失败/非对象形态
            // 必须诚实报错直进失败通道；空串/JSON null 才是合法空调用
            // （schema required 缺失由下游技能如实报错）。
            $argumentsParseError = null;
            if (is_string($arguments)) {
                if (trim($arguments) === '') {
                    $arguments = [];
                } else {
                    $decodedArguments = json_decode($arguments, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $argumentsParseError = '工具参数 JSON 解析失败（' . json_last_error_msg() . '）：'
                            . '模型输出的 arguments 不是合法 JSON，原文片段：' . mb_substr(trim($arguments), 0, 200)
                            . '。请重新调用本工具并输出完整合法的 JSON 对象（检查引号转义与括号闭合）；无参数时请传 {}。';
                        $arguments = [];
                    } elseif ($decodedArguments === null) {
                        $arguments = [];
                    } elseif (!is_array($decodedArguments)) {
                        $argumentsParseError = '工具参数形态非法：arguments 必须是 JSON 对象，'
                            . '收到 ' . gettype($decodedArguments) . ' 标量（' . mb_substr(trim($arguments), 0, 120) . '）。'
                            . '请重新调用并输出 JSON 对象参数（无参数时传 {}）。';
                        $arguments = [];
                    } else {
                        $arguments = $decodedArguments;
                    }
                }
            }

            $callRecord = clone $this->toolCallModel;
            $callRecord->setData(AgentToolCall::schema_fields_SESSION_ID, $session->getId());
            $callRecord->setData(AgentToolCall::schema_fields_SKILL_CODE, $skillCode);
            $callRecord->setData(AgentToolCall::schema_fields_TOOL_CALL_ID, $toolCallId);
            $callRecord->setArguments($arguments);
            $callRecord->save();

            $toolResult = [
                'tool_call_id' => $toolCallId,
                'skill_code' => $skillCode,
                'success' => false,
                'result' => null,
                'error' => null,
            ];

            // BUG-157：参数解析失败者不进执行链——审批/权限校验对着空参数判决
            // 会产生更误导的二次错误（判决级文案劝模型放弃，病灶却被埋）
            if ($argumentsParseError !== null) {
                $callRecord->markFailed($argumentsParseError);
                $callRecord->save();
                $toolResult['error'] = $argumentsParseError;
                $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                $toolResults[] = $toolResult;
                continue;
            }

            try {
                $skillModel = $this->skillManager->getSkill($skillCode);
                if (!$skillModel) {
                    // BUG-148（2026-11-30）：点号技能名（shell.execute/todo.write）违反
                    // OpenAI 工具名约定 ^[a-zA-Z0-9_-]+$，模型/上游 harness 应激把点
                    // 改写成下划线或省略——shell_execute/shell/todo_write 幻觉调用
                    // 参数明明正确却走「Skill not found」死路。按归一化键（去 ._）
                    // 唯一匹配容错映射到真实技能，误差消息告知正确名防再犯。
                    $resolvedCode = $this->resolveSkillCodeFuzzy($skillCode);
                    if ($resolvedCode !== null) {
                        $skillModel = $this->skillManager->getSkill($resolvedCode);
                        if ($skillModel) {
                            // 幻觉原名随结果回执：tool content 里告知模型正确名，
                            // 否则错误名在 wire 里全程无纠正信号，下一迭代照犯
                            $toolResult['name_corrected_from'] = (string)$skillCode;
                            $toolResult['skill_code'] = $resolvedCode;
                            $skillCode = $resolvedCode;
                        }
                    }
                }
                if (!$skillModel) {
                    $callRecord->markFailed('Skill not found: ' . $skillCode);
                    $callRecord->save();
                    $toolResult['error'] = 'Skill not found: ' . $skillCode;
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }

                // BUG-296（2026-12-02 R178）：点号子技能的动作语义从未接线——
                // filesystem.list/delete/exists 工具的 schema 不收 action 参数
                // （BUG-147 收窄立法），模型按 schema 只传 {path}，FilesystemSkill
                // execute 缺省推断「无 content=read」——list/exists/delete 全部被
                // 错误执行为 read：exists 目录撞「Cannot read directory as file」
                // （生产复发实证）、list 永远列不出目录、delete 危险动作变只读。
                // 注入点必须在 fuzzy 纠错（resolveSkillCodeFuzzy）落定之后：
                // 幻觉名 filesystem_exists 与正确名 filesystem.exists 在这里已统一
                // 为终态技能码，单点注入双路同吃；且技能内部门禁连锁消费真动作——
                // isWriteActionAllowedByMaterialWhitelist（素材白名单）与 write/delete
                // 危险动作闸门按真 action 裁决，缺真动作时白名单饿死、危险动作逃逸。
                // 模型显式传了 action 则不覆盖。取证档案（callRecord 在技能解析前
                // 已落库）存的是模型裸输出——真动作由技能码后缀确定性可推，审计信息无损。
                if (
                    !array_key_exists('action', $arguments)
                    && str_starts_with((string)$skillCode, 'filesystem.')
                ) {
                    $suffix = substr((string)$skillCode, strlen('filesystem.'));
                    if (in_array($suffix, ['read', 'write', 'list', 'delete', 'exists'], true)) {
                        $arguments['action'] = $suffix;
                    }
                }

                // BUG-151：工作区根透传校验层——fs scope 匹配需要与执行层
                // 同一 resolve 语义（相对路径=相对工作区根），否则工作区内
                // 相对路径写操作恒被 scope 误杀
                // 权限审批链（2026-12-01）：extraGrants 并入会话级授权——用户
                // 「本会话授权」批准后 validate 直接放行，不再进审批链
                $workspaceRoot = (string)($turnOpts['workspace']['root'] ?? '');
                $execExtraGrants = $this->sessionGrants($turnOpts);
                $permissionDenied = !$this->permissionValidator->validate($skillCode, $arguments, $role, $workspaceRoot, $execExtraGrants);
                if ($permissionDenied) {
                    // 缺失权限最小授权串（审批卡授权范围 + 无人值守修复指引共用）
                    $reqPermList = array_values(array_filter(array_map('strval', (array)$skillModel->getPermissionRequired())));
                    $missingGrants = [];
                    foreach ($reqPermList as $reqPerm) {
                        $missingGrants[] = PermissionValidator::suggestGrant($reqPerm, $arguments, $workspaceRoot);
                    }
                    $missingGrants = array_values(array_unique(array_filter($missingGrants)));
                    $reqPerms = implode(',', $reqPermList);

                    // 在场性分流（2026-12-01 立法「智能体要授权没询问」）：
                    // web 交互回合对端有人——进授权询问链（审批卡现场批准）；
                    // 无人值守（流程节点/定时任务）对端无人，审批只会 120s 死等，
                    // 直接给精确修复指引（替代旧版「找管理员授权」死文案）。
                    $channel = (string)$session->getData(AgentChatSession::schema_fields_CHANNEL);
                    $interactive = $channel === AgentChatSession::CHANNEL_WEB && empty($turnOpts['unattended']);

                    if ($interactive) {
                        // 审批熔断：本回合已有审批未获响应 → 不再重复死等，沿用终局决定
                        $decision = $this->approvalStall ?? $this->requestPermissionApproval((string)$skillCode, $arguments, $missingGrants, $session, $turnOpts);
                        if ($this->approvalStall === null && !in_array($decision, ['approved', 'always'], true)) {
                            $this->approvalStall = in_array($decision, ['timeout', 'denied'], true) ? $decision : 'error';
                        }
                        if (in_array($decision, ['approved', 'always'], true)) {
                            // approved=授权一次（本次直放不留痕）；always=授权串已由
                            // tool-approval 端点写会话 config，后续调用经 extraGrants
                            // 合并自然放行——本回合这次调用仍按批准语义直放
                            $permissionDenied = false;
                        } else {
                            $permLabel = $reqPerms !== '' ? $reqPerms : $skillCode;
                            if ($decision === 'denied') {
                                $denyMsg = 'Permission denied: 角色未被授予 ' . $permLabel
                                    . ' 权限，且用户已在授权询问中拒绝。这是终局性结果，换参数/换写法重试无意义；'
                                    . '请改用其他已可用工具完成，或向用户说明该操作被其拒绝。';
                            } elseif ($decision === 'timeout') {
                                $denyMsg = 'Permission denied: 角色未被授予 ' . $permLabel
                                    . ' 权限，授权询问超时未获响应。这是终局性结果，换参数/换写法重试无意义；'
                                    . '请改用其他已可用工具完成，或向用户说明该操作需要其在场批准授权。';
                            } else {
                                // error=审批基础设施异常（落行失败）——降级为修复指引（同无人值守口径）
                                $grantHint = $missingGrants !== [] ? implode(' / ', $missingGrants) : $permLabel;
                                $denyMsg = 'Permission denied: 角色未被授予 ' . $permLabel
                                    . ' 权限（或调用参数超出授权范围），且授权询问通道异常。这是终局性拒绝，换参数/换写法重试无意义；'
                                    . '修复路径：用 role.manage save 给角色 permissions 补授权（建议授权串：'
                                    . $grantHint . '），或在后台角色管理表单编辑该角色权限后重试。';
                            }
                            $callRecord->markFailed($denyMsg);
                            $callRecord->save();
                            $toolResult['error'] = $denyMsg;
                            $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                            $toolResults[] = $toolResult;
                            continue;
                        }
                    } else {
                        // 无人值守修复指引：缺失权限点名 + 建议授权串 + role.manage 路径——
                        // 让运营者/组织者拿着 tool 回执就能修，不用考古权限体系
                        $permLabel = $reqPerms !== '' ? $reqPerms : $skillCode;
                        $grantHint = $missingGrants !== [] ? implode(' / ', $missingGrants) : $permLabel;
                        $denyMsg = 'Permission denied: 角色未被授予 ' . $permLabel
                            . ' 权限（或调用参数超出授权范围）。这是终局性拒绝，换参数/换写法重试无意义；'
                            . '修复路径：用 role.manage save 给角色 permissions 补授权（建议授权串：'
                            . $grantHint . '），或在后台角色管理表单编辑该角色权限后重试。';
                        $callRecord->markFailed($denyMsg);
                        $callRecord->save();
                        $toolResult['error'] = $denyMsg;
                        $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                        $toolResults[] = $toolResult;
                        continue;
                    }
                }

                // 工具级审批：requires_confirmation/is_dangerous 技能需人工批准；
                // 会话 metadata.auto_approve_tools 命中（「始终允许」）直接放行
                if ($this->needsToolApproval($skillModel)) {
                    // 审批熔断：本回合已有审批未获响应 → 不再重复死等 120 秒
                    $stallReused = $this->approvalStall !== null;
                    $decision = $this->approvalStall ?? $this->requestToolApproval((string)$skillCode, $arguments, $session, $turnOpts);
                    if ($this->approvalStall === null && !in_array($decision, ['approved', 'always'], true)) {
                        $this->approvalStall = in_array($decision, ['timeout', 'denied'], true) ? $decision : 'error';
                    }
                    if (!in_array($decision, ['approved', 'always'], true)) {
                        // BUG-297（2026-12-02 R179）：裸「Tool approval timeout」是
                        // 判决级失语——模型不知道用户可能离开、不知道每次重试要
                        // 再烧 120 秒死等，sess2697/2699 实证超时后换汤不换药照犯
                        // （递归 approval→timeout→approval 死亡螺旋烧迭代）。
                        // 按决定语义分流教学：timeout=在场性存疑（可能离开）+螺旋
                        // 熔断指引；denied=用户明确拒绝终局；error=审批通道异常。
                        $approvalFailMsg = $stallReused
                            ? 'Tool approval skipped: 本回合已有一次审批未获响应（' . $this->approvalStall . '），'
                                . '本次不再重复等待 120 秒（熔断）。正确出路：①改用不需要审批的替代工具/路径；'
                                . '②停止重试，向用户输出当前进展与等待说明；③禁止换参数重发同类命令。'
                            : match ($decision) {
                            'timeout' => 'Tool approval timeout: 用户未在 120 秒内对此操作做出批准决定'
                                . '（可能暂时离开或正在考虑）。这是本回合内的强终局信号——同一/同类需要批准的'
                                . '操作再次发起大概率继续超时，每次将再死等 120 秒烧掉迭代预算。'
                                . '正确出路：①若有不需要批准的替代工具/路径（如 filesystem.read/list 代替 shell cat/ls），'
                                . '改用替代完成；②若无替代，停止重试该操作，直接向用户输出当前进展与等待说明'
                                . '（用户回来后可批准重试）；③禁止换汤不换药改参数重发同类命令。',
                            'denied' => 'Tool approval denied: 用户已明确拒绝批准此操作。这是终局性结果，'
                                . '换参数/换写法重试无意义；请改用其他不需要批准的可用工具完成，'
                                . '或向用户说明该操作被其拒绝、询问后续意图。',
                            default => 'Tool approval ' . $decision . ': 审批通道异常（' . $decision . '）。'
                                . '请改用其他不需要批准的可用工具完成，或向用户说明该操作因审批通道异常未能执行。',
                        };
                        $callRecord->markFailed($approvalFailMsg);
                        $callRecord->save();
                        $toolResult['error'] = $approvalFailMsg;
                        $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                        $toolResults[] = $toolResult;
                        continue;
                    }
                }

                $skillClassName = $skillModel->getData(AgentSkill::schema_fields_CLASS_NAME);
                if (!class_exists($skillClassName)) {
                    $callRecord->markFailed('Skill class not found: ' . $skillClassName);
                    $callRecord->save();
                    $toolResult['error'] = 'Skill class not found';
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }

                /** @var \Weline\Agent\Interface\SkillInterface $skill */
                $skill = new $skillClassName();
                $skillExtra = [];
                // BUG-330（2026-12-03）：一类多码技能的 invoked code 透传——
                // filesystem.exists/list/delete 的 schema 无 action 参数，技能
                // 缺省推断（无 content=read）把 exists 执行成 read（目录报
                // 「Cannot read directory」、文件返回全文而非布尔）。分发点
                // 必须告诉技能「模型调的是哪个码」，动作语义才能对齐 schema 承诺。
                $skillExtra['invoked_skill_code'] = (string)$skillCode;
                if (is_array($turnOpts['workspace'] ?? null)) {
                    $skillExtra['workspace'] = $turnOpts['workspace'];
                }
                if (is_array($turnOpts['file_lock'] ?? null)) {
                    $skillExtra['file_lock'] = $turnOpts['file_lock'];
                }
                if (is_array($turnOpts['flow_node'] ?? null)) {
                    // 流程节点上下文透传技能层：org.route 等组织技能据此禁 dispatch/report/escalate
                    // （2026-11-28 run#77 立法：节点纪律靠 prompt 提示被模型钻字面漏洞——
                    // 禁 dispatch/escalate 但调 report 触发上级汇报链，165k prompt 烧
                    // never-stuck 480s 超时、节点卡 15 分钟。组织性动作必须代码级硬墙）。
                    $skillExtra['flow_node'] = $turnOpts['flow_node'];
                }
                $context = new SkillContext($role, $session, $skillExtra);

                // P1 事件总线 tool.before——可干预：订阅者 block 则拒绝执行（门禁/审计场景）
                $busR = AgentEventBus::dispatch('tool.before', [
                    'skill_code' => (string)$skillCode,
                    'arguments' => $arguments,
                    'summary' => 'tool ' . $skillCode,
                ], [
                    'session_id' => (int)$session->getId(),
                    'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                    'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
                ]);
                if ($busR['blocked']) {
                    $callRecord->markFailed('blocked: ' . $busR['reason']);
                    $callRecord->save();
                    $toolResult['error'] = 'blocked: ' . $busR['reason'];
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }
                // before 事件可改写参数（注入层场景）
                if (isset($busR['payload']['arguments']) && is_array($busR['payload']['arguments'])) {
                    $arguments = $busR['payload']['arguments'];
                }

                $callRecord->markRunning();
                $callRecord->save();

                $result = $skill->execute($arguments, $context);
                $resultData = $result->getData();

                // SkillResult 失败语义必须透传：否则所有技能错误都会退化成 result=null，
                // 模型无法区分「成功但无数据」与「执行失败」（org.route 回执 null 的根因）
                if (!$result->isSuccess()) {
                    $errMsg = (string)($result->error ?: 'skill execution failed');
                    $callRecord->markFailed($errMsg);
                    $callRecord->save();
                    $toolResult['success'] = false;
                    $toolResult['error'] = $errMsg;
                    if ($resultData !== null) {
                        $toolResult['result'] = $resultData;
                    }
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }

                $encodedResult = json_encode($resultData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $callRecord->markSuccess($encodedResult ?: '{}');
                $callRecord->save();

                $toolResult['success'] = true;
                $toolResult['result'] = $resultData;
                $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                $toolResults[] = $toolResult;
            } catch (\Throwable $e) {
                $callRecord->markFailed($e->getMessage());
                $callRecord->save();

                $toolResult['error'] = $e->getMessage();
                $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                $toolResults[] = $toolResult;
            }
        }

        return $toolResults;
    }

    /**
     * 统一的 tool_result 事件载荷：成功带 result，失败带 error。
     * 覆盖全部失败路径（含 skill/permission/class 未命中），保证前端步骤卡有终态。
     */
    private function emitToolResultEvent(array $turnOpts, string $toolCallId, string $skillCode, array $toolResult): void
    {
        // P1 事件总线：工具终态统一在此派发（成功 tool.after / 失败 tool.error）
        $busType = !empty($toolResult['success']) ? 'tool.after' : 'tool.error';
        AgentEventBus::dispatch($busType, [
            'skill_code' => (string)$skillCode,
            'tool_call_id' => $toolCallId,
            'success' => !empty($toolResult['success']),
            'error' => (string)($toolResult['error'] ?? ''),
            'summary' => $skillCode . (!empty($toolResult['success']) ? ' 完成' : ' 失败'),
        ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);

        $payload = [
            'tool_call_id' => $toolCallId,
            'skill_code' => (string)$skillCode,
            'success' => (bool)($toolResult['success'] ?? false),
        ];
        if ($payload['success']) {
            $payload['result'] = $toolResult['result'] ?? null;
        } else {
            $payload['error'] = (string)($toolResult['error'] ?? 'Tool call failed');
        }
        $this->emitEvent($turnOpts, 'tool_result', $payload);
    }

    /* ---------- 工具级审批（OPS 对齐：批准/拒绝/始终允许） ---------- */

    private function needsToolApproval(AgentSkill $skill): bool
    {
        return (int)$skill->getData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION) === 1
            || (int)$skill->getData(AgentSkill::schema_fields_IS_DANGEROUS) === 1;
    }

    /**
     * 发起审批请求并轮询决定。返回 approved/always/denied/timeout/error。
     * 「始终允许」写入会话 metadata.auto_approve_tools，后续同技能免审。
     */
    private function requestToolApproval(string $skillCode, array $arguments, AgentChatSession $session, array $turnOpts): string
    {
        $sessionId = (int)$session->getId();

        // 会话级「始终允许」白名单
        try {
            $sm = ObjectManager::getInstance(ChatSessionManager::class);
            $config = $sm->getSessionConfig($session);
            $autoApprove = array_map('strval', (array)($config['auto_approve_tools'] ?? []));
            if (in_array($skillCode, $autoApprove, true)) {
                return 'always';
            }
        } catch (\Throwable) {
        }

        // 无人值守场景（流程编排等）由上层显式声明免审，避免审批超时拖垮整链
        if (!empty($turnOpts['auto_approve_tools'])) {
            return 'approved';
        }

        $reqId = 'ta_' . bin2hex(random_bytes(8));
        if (!$this->insertApprovalRow($reqId, $sessionId, $skillCode, $arguments, 'tool', [])) {
            return 'error';
        }

        $this->emitEvent($turnOpts, 'approval_request', [
            'req_id' => $reqId,
            'kind' => 'tool',
            'skill_code' => $skillCode,
            'arguments' => $arguments,
            'timeout' => self::APPROVAL_TIMEOUT_SECONDS,
        ]);

        $status = $this->awaitApprovalDecision($reqId, $turnOpts);

        if ($status === AgentToolApproval::STATUS_ALWAYS) {
            try {
                $sm = ObjectManager::getInstance(ChatSessionManager::class);
                $config = $sm->getSessionConfig($session);
                $autoApprove = array_map('strval', (array)($config['auto_approve_tools'] ?? []));
                if (!in_array($skillCode, $autoApprove, true)) {
                    $autoApprove[] = $skillCode;
                    $sm->setSessionConfig($session, ['auto_approve_tools' => $autoApprove]);
                }
            } catch (\Throwable) {
            }
        }

        $this->emitEvent($turnOpts, 'approval_result', ['req_id' => $reqId, 'decision' => $status]);
        return $status;
    }

    /**
     * 权限授权询问（2026-12-01 立法「智能体要授权没询问」）：validate 失败的
     * web 交互回合现场发起审批——与危险工具确认共用审批单表/前端卡/轮询骨架，
     * 以 kind=permission 分流渲染（授权范围=missing_grants 建议授权串清单）。
     *
     * 决定语义：
     * - approved（授权一次）= 本次调用跳过 validate 直接执行，不留痕授权；
     * - always（本会话授权）= 授权串由 tool-approval 端点写会话 config
     *   granted_permissions（服务端写而非引擎写：引擎 120s 超时后批准仍生效，
     *   用户重发即可），后续 validate/canEverUse 经 extraGrants 合并转正；
     * - denied/timeout = 终局失败，文案明示用户已拒绝/超时未响应。
     *
     * @param list<string> $missingGrants 缺失权限的最小授权串清单（suggestGrant 计算）
     */
    private function requestPermissionApproval(string $skillCode, array $arguments, array $missingGrants, AgentChatSession $session, array $turnOpts): string
    {
        $sessionId = (int)$session->getId();

        // 无人值守场景由上层显式声明免审（流程编排不会走这里——unattended 不进
        // 审批链；此闸防交互回合误传 auto_approve_tools 的边界配置）
        if (!empty($turnOpts['auto_approve_tools'])) {
            return 'approved';
        }

        $reqId = 'ta_' . bin2hex(random_bytes(8));
        if (!$this->insertApprovalRow($reqId, $sessionId, $skillCode, $arguments, 'permission', $missingGrants)) {
            return 'error';
        }

        $this->emitEvent($turnOpts, 'approval_request', [
            'req_id' => $reqId,
            'kind' => 'permission',
            'skill_code' => $skillCode,
            'arguments' => $arguments,
            'missing_grants' => array_values($missingGrants),
            'timeout' => self::APPROVAL_TIMEOUT_SECONDS,
        ]);

        $status = $this->awaitApprovalDecision($reqId, $turnOpts);

        // 「本会话授权」写 granted_permissions 由 tool-approval 端点在 decision
        // 落行时同步完成（服务端写）——引擎侧不写：120s 超时后用户补批仍生效，
        // 用户重发消息即走 extraGrants 合并通道转正
        $this->emitEvent($turnOpts, 'approval_result', ['req_id' => $reqId, 'decision' => $status]);
        return $status;
    }

    /**
     * 审批单行持久化（tool/permission 共用）。protected 供单测局部替身——
     * 权限审批链的 DB 落行与 120s 轮询在单测里由替身立即返回决定，
     * 生产行为不变。
     *
     * @param list<string> $missingGrants 权限审批的建议授权串清单（tool 类为空）
     */
    protected function insertApprovalRow(string $reqId, int $sessionId, string $skillCode, array $arguments, string $kind = 'tool', array $missingGrants = []): bool
    {
        try {
            $approval = clone ObjectManager::getInstance(AgentToolApproval::class);
            $approval->clearData();
            $approval->setData(AgentToolApproval::schema_fields_REQ_ID, $reqId);
            $approval->setData(AgentToolApproval::schema_fields_SESSION_ID, $sessionId);
            $approval->setData(AgentToolApproval::schema_fields_SKILL_CODE, $skillCode);
            $approval->setData(AgentToolApproval::schema_fields_ARGUMENTS, json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $approval->setData(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_PENDING);
            $approval->setData(AgentToolApproval::schema_fields_KIND, $kind);
            if ($missingGrants !== []) {
                $approval->setData(AgentToolApproval::schema_fields_MISSING_GRANTS, json_encode(array_values($missingGrants), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            // created_at 必须显式写（BUG-99 复盘）：框架 ORM 无 beforeSave 钩子体系，
            // 模型里定义的 _beforeSave 是永不执行的死代码——生产实证全行 created_at=NULL，
            // 审批行判龄（懒收割/超时甄别）失去时间基准。
            $approval->setData(AgentToolApproval::schema_fields_CREATED_AT, time());
            $approval->save();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 审批决定轮询（tool/permission 共用）：120s 窗口内按 req_id 读行状态，
     * 非 pending 即返回；超时补写 timeout 终态。protected 供单测局部替身。
     * 返回 approved/always/denied/timeout（error 不归这里管——落行失败先于轮询返回）。
     */
    protected function awaitApprovalDecision(string $reqId, array $turnOpts): string
    {
        $deadline = microtime(true) + self::APPROVAL_TIMEOUT_SECONDS;
        $status = AgentToolApproval::STATUS_TIMEOUT;
        $heartbeat = $turnOpts['heartbeat'] ?? null;
        $lastHeartbeat = microtime(true);
        while (microtime(true) < $deadline) {
            SchedulerSystem::usleep(400_000);
            // 审批等待最长 120s，远超 runner 租约 15s：周期性续约并响应停止请求
            if (is_callable($heartbeat) && microtime(true) - $lastHeartbeat >= 5.0) {
                $lastHeartbeat = microtime(true);
                $heartbeat();
            }
            try {
                $row = clone ObjectManager::getInstance(AgentToolApproval::class);
                $row->reset()->clearQuery()
                    ->where(AgentToolApproval::schema_fields_REQ_ID, $reqId)
                    ->find()->fetch();
                $st = (string)$row->getData(AgentToolApproval::schema_fields_STATUS);
                if ($st !== AgentToolApproval::STATUS_PENDING) {
                    $status = $st;
                    break;
                }
            } catch (\Throwable) {
                // 读取失败继续轮询到超时
            }
        }

        if ($status === AgentToolApproval::STATUS_TIMEOUT) {
            try {
                $row = clone ObjectManager::getInstance(AgentToolApproval::class);
                $row->reset()->clearQuery()
                    ->where(AgentToolApproval::schema_fields_REQ_ID, $reqId)
                    ->find()->fetch();
                if ($row->getId() && $row->isPending()) {
                    $row->setData(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_TIMEOUT);
                    $row->setData(AgentToolApproval::schema_fields_RESOLVED_AT, time());
                    $row->save();
                }
            } catch (\Throwable) {
            }
        }

        return $status;
    }

    /**
     * 幻觉仿写工具调用特征检测：```json 围栏或裸行 JSON 内含 tool/mcpServer/action
     * 键组合（与 sanitizeHallucinatedToolText 的同族特征，检测而非净化）。
     * 内容型 JSON（台账数据等）不含这些键组合，不误伤。
     *
     * BUG-129（2026-11-30 立法）：上游 never-stuck 组某通道以 JSON 信封协议应答，
     * 截断/连击信封碎片按原文落库——实证 flow p1 节点输出
     * 「好的"}}{"action":"completion」（26 字符全是垃圾）穿透熔断+净化双防线，
     * 注入下游节点交接链与产物。原判据只认围栏块/行首 JSON，中段碎片全漏。
     * 增补两个高精度模式（协议信封值/连击签名，正文讲解不含这些形态不误伤）：
     * ① 任意位置 {"action":"completion|continue" 信封值碎片（终止与否不论）；
     * ② 「"}}{"」对象连击签名——正文绝不会出现两个 JSON 对象无分隔黏连。
     */
    private function isHallucinatedToolContent(string $content, bool $unattended = false): bool
    {
        if ($content === '') {
            return false;
        }
        if (preg_match('/```json\s*\{[^`]*?"(tool|mcpServer)"\s*:/s', $content) === 1) {
            return true;
        }
        if (preg_match('/^\s*\{[^}]*?"(tool|mcpServer)"\s*:/m', $content) === 1) {
            return true;
        }
        // action+args 双键组合（action 单键会误伤内容型 JSON）
        if (preg_match('/```json\s*\{[^`]*?"action"\s*:[^`]*?"args"\s*:/s', $content) === 1) {
            return true;
        }
        // BUG-129①：协议信封值碎片（completion/continue 是宿主运行时协议动作名，
        // 正文讲解几乎不会以 JSON 信封形态裸写它们）
        if (preg_match('/\{"action"\s*:\s*"(?:completion|continue)"/i', $content) === 1) {
            return true;
        }
        // BUG-129②：对象连击签名 "}}{" ——信封黏连截断的指纹
        if (str_contains($content, '"}}{"')) {
            return true;
        }
        // BUG-373（2026-12-04 R264 生产实证）：叙事型幻觉仿写逃逸——上游 harness
        // 丢掉注册工具面时，模型不写 ```json 仿写块，改用自然语言「汇报」：
        // 「平台返回错误：System 工具 flow.run 不存在」「本回合实际注册的工具集
        // 不包含 org.route / todo.write」——零真实工具调用 + 自称工具不存在，
        // 同样是「上游丢工具面」语义，原判据只认 JSON 信封形态全程漏检：
        // sess2760（sched#13 SEO 博客线触发器）按 success 收尾、调度记假成功、
        // 生产线无声全灭。
        // 误伤面控制：该叙事形态与「合法能力拒绝」文案同构——交互会话里角色
        // 正确地拒绝越权请求也是零迭代+「工具集不包含」措辞。因此叙事型判据
        // 仅在无人值守回合启用（$unattended）：机器回合（流程节点/定时调度）
        // 的指令永远是执行型的，零迭代+能力放弃叙事没有合法形态，必是上游
        // 丢工具面；交互回合维持原判据不误伤正当拒绝。
        if ($unattended) {
            if (preg_match('/System 工具[^。\n]{1,40}不存在/u', $content) === 1) {
                return true;
            }
            if (preg_match('/注册的工具集[^。\n]{0,30}不包含/u', $content) === 1) {
                return true;
            }
            if (str_contains($content, '<!--NEED_CAPABILITY:')) {
                return true;
            }
        }
        return false;
    }

    /**
     * 幻觉工具名归一化容错（BUG-148，2026-11-30）：模型把点号技能名改写成
     * 下划线/省略形态（shell_execute/shell/todo_write）时，按归一化键
     * （小写+去 . 和 _）在启用技能集内唯一匹配真实技能码。
     * 两级命中：①全键精确唯一匹配（shell_execute→shell.execute）；
     * ②前缀唯一匹配（shell→shell.execute——模型省略动作段的缩写形态，
     * 实测占幻觉样本三成）。needle 短于 3 字符不试前缀（单字母噪声面太大）。
     * 多义或零匹配返回 null——宁可诚实 not found 也不错派（歧义错派比失败更糟）。
     * 候选表实例级记忆（不用 static——跨实例先建者赢会污染单测与多注入场景）。
     */
    private function resolveSkillCodeFuzzy(string $skillCode): ?string
    {
        if ($this->skillCodeFuzzyMap === null) {
            $this->skillCodeFuzzyMap = [];
            foreach ($this->skillManager->getAllSkills() as $skill) {
                $code = (string)$skill->getData(AgentSkill::schema_fields_CODE);
                if ($code === '') {
                    continue;
                }
                $key = strtolower(str_replace(['.', '_'], '', $code));
                // 同键多码（如将来的 shell.execute 与 shell-execute 并存）标歧义
                $this->skillCodeFuzzyMap[$key][] = $code;
            }
        }
        $map = $this->skillCodeFuzzyMap;
        $needle = strtolower(str_replace(['.', '_'], '', $skillCode));
        $candidates = $map[$needle] ?? [];
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        // 前缀唯一匹配：needle 是某码归一化键的真前缀且全集唯一（去重防同键多码重复计数）
        if (strlen($needle) >= 3) {
            $prefixHits = [];
            foreach ($map as $key => $codes) {
                if ($key !== $needle && str_starts_with($key, $needle)) {
                    foreach ($codes as $c) {
                        $prefixHits[$c] = true;
                    }
                }
            }
            if (count($prefixHits) === 1) {
                return (string)array_key_first($prefixHits);
            }
        }
        return null;
    }

    /**
     * 剥除「目标达成」信标行（BUG-146，2026-11-30）：非 goal 回合的内部协议外露净化。
     * 只匹配独占一行的信标（防误伤正文里引用该词的合法叙述）；
     * 连同行尾与相邻空行一并收编，避免剥完留秃尾空行。
     */
    private function stripGoalDoneMark(string $content): string
    {
        $stripped = (string)preg_replace('/\n{1,2}[ \t]*目标达成[ \t]*$/u', '', $content);
        if ($stripped === $content) {
            // 信标不在行尾但在独立行（如后随空白行）
            $stripped = (string)preg_replace('/\n[ \t]*目标达成[ \t]*\n/u', "\n", $content);
        }
        // 全文只有信标本身
        if (trim($stripped) === '' || trim($stripped) === '目标达成') {
            return trim($stripped) === '目标达成' ? '' : $stripped;
        }
        return $stripped;
    }

    private function submitToolResults(array $toolResults, AgentRole $role, AgentChatSession $session, array $turnOpts = []): AgentResult
    {
        foreach ($toolResults as $toolResult) {
            $content = $toolResult['success']
                ? json_encode($toolResult['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : json_encode(['error' => $toolResult['error']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            // BUG-148：幻觉名归一化命中的回执必须带纠错信号——上游 wire 里
            // 模型只看到自己编的错误名，若无人告知正确名，下一迭代照犯。
            // 前置注释行（tool content 是自由文本，注释形态无损载荷）。
            if (is_string($toolResult['name_corrected_from'] ?? null)) {
                $content = '[工具名已纠正] 你调用的「' . $toolResult['name_corrected_from'] . '」不是注册工具名，'
                    . '已按「' . (string)$toolResult['skill_code'] . '」执行。后续调用请直接使用注册名「'
                    . (string)$toolResult['skill_code'] . '」（点号是技能名的一部分，不要用下划线替代或省略）。'
                    . "\n" . (string)($content ?: '{}');
            }

            // BUG-311（2026-12-03）：同会话同技能连续相同错误失败时前置升级警告——
            // 裸错误重发会让模型应激性原参数重试形成死亡螺旋（R190 实证：ops
            // 字符串化错误 3+ 连击原样撞墙）。错误里虽有教学信息，但模型在高压
            // 迭代中容易无视——第 2 次起用显式警告帧打断重试反射。
            if (!$toolResult['success'] && is_string($toolResult['error'] ?? null) && $toolResult['error'] !== '') {
                $streak = $this->countSameErrorStreak(
                    (int)$session->getId(),
                    (string)$toolResult['skill_code'],
                    (string)$toolResult['error'],
                    (string)$toolResult['tool_call_id']
                );
                if ($streak >= 1) {
                    $content = '[重复失败警告] 这是本会话第 ' . ($streak + 1) . ' 次以相同错误失败——用相同参数/相同形态重试没有意义。'
                        . '必须改变做法：逐字阅读下方错误中的教学信息并修正调用方式；若确实无法解决，换工具/换路径，'
                        . '或如实告知用户卡点，禁止原地重试。'
                        . "\n" . (string)($content ?: '{}');
                }
            }

            // BUG-143：巨型结果落盘外溢——会话消息只留预览+指针信封，
            // 否则该结果在后续每一迭代全量重发（873k 单次调用实证）。
            // 审计原件在 AgentToolCall 行（markSuccess 全量），无损。
            $content = $this->spillLargePayload(
                (string)($content ?: '{}'),
                (string)$toolResult['tool_call_id'],
                (string)$toolResult['skill_code'],
                'result',
                $turnOpts
            );

            $this->sessionManager->addMessage(
                $session,
                AgentChatMessage::ROLE_TOOL,
                $content ?: '{}',
                [],
                (string)$toolResult['skill_code'],
                (string)$toolResult['tool_call_id']
            );
        }

        return $this->requestAgentResponse($role, $this->contextBuilder->build($session, $role, 50, 10, $this->contextOpts($turnOpts)), $turnOpts);
    }

    /**
     * 数本会话内同一技能连续相同错误失败的次数（不含当前这次——当前行写于本
     * 迭代执行前、结果未定）。按 error 前缀匹配（错误尾部常带变化细节，如
     * 节点 key 列表），遇成功/异错误即断链。BUG-311 辅助。
     */
    private function countSameErrorStreak(int $sessionId, string $skillCode, string $error, string $excludeToolCallId): int
    {
        try {
            $prefix = mb_substr($error, 0, 40);
            $probe = clone $this->toolCallModel;
            $rows = $probe->reset()->clearQuery()
                ->where(AgentToolCall::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentToolCall::schema_fields_SKILL_CODE, $skillCode)
                ->order(AgentToolCall::schema_fields_CALL_ID, 'DESC')
                ->limit(8)
                ->select()->fetchArray();
            $streak = 0;
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string)($row[AgentToolCall::schema_fields_TOOL_CALL_ID] ?? '') === $excludeToolCallId) {
                    continue;
                }
                $status = (string)($row[AgentToolCall::schema_fields_STATUS] ?? '');
                $rowError = (string)($row[AgentToolCall::schema_fields_ERROR] ?? '');
                if ($status !== AgentToolCall::STATUS_FAILED || $rowError === '') {
                    break;
                }
                if (mb_substr($rowError, 0, 40) !== $prefix) {
                    break;
                }
                $streak++;
            }
            return $streak;
        } catch (\Throwable) {
            return 0; // 查询失败不阻塞主链——警告是增益不是依赖
        }
    }

    /**
     * 工具载荷落盘外溢（BUG-143）：超阈值文本 → workspace artifacts/spill/ 全文落盘，
     * 返回 JSON 信封字符串（预览+路径+字节数）；落盘不可用则硬截断。
     * 小载荷原样返回（零开销路径）。
     *
     * 信封刻意保持合法 JSON 字符串：tool content 是自由文本可任意形态，
     * 但上游某些渠道对 tool content 做 JSON 宽容解析，JSON 形态兼容性最好；
     * 与 clampToolPayload 的 __clamped 信封同族（__spilled 标记区分——
     * spilled 有全文落盘可取，clamped 没有）。
     */
    private function spillLargePayload(string $payload, string $toolCallId, string $skillCode, string $kind, array $turnOpts): string
    {
        if (strlen($payload) <= self::SPILL_THRESHOLD_BYTES) {
            return $payload;
        }
        $bytes = strlen($payload);
        $preview = mb_strcut($payload, 0, self::SPILL_PREVIEW_BYTES, 'UTF-8');
        $artifactPath = '';
        try {
            $root = (string)($turnOpts['workspace']['root'] ?? '');
            if ($root !== '' && is_dir($root)) {
                $dir = rtrim($root, '/') . '/artifacts/spill';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                if (is_dir($dir) && is_writable($dir)) {
                    $safeId = preg_replace('/[^A-Za-z0-9_-]/', '_', $toolCallId !== '' ? $toolCallId : uniqid('spill_', false));
                    $safeSkill = preg_replace('/[^A-Za-z0-9_.-]/', '_', $skillCode !== '' ? $skillCode : 'tool');
                    $artifactPath = $dir . '/' . $safeSkill . '-' . $safeId . '-' . $kind . '.txt';
                    if (@file_put_contents($artifactPath, $payload) === false) {
                        $artifactPath = '';
                    }
                }
            }
        } catch (\Throwable) {
            $artifactPath = '';
        }
        $envelope = [
            '__spilled' => true,
            'original_bytes' => $bytes,
            'preview' => $preview,
        ];
        if ($artifactPath !== '') {
            $envelope['artifact'] = $artifactPath;
            // BUG-248：read 已支持 offset/limit 分段——直接指路分段协议（next_offset 接力），
            // 别让模型把全文重读进对话（64KB 截断头段循环是白烧迭代的老坑）
            $envelope['note'] = '完整结果已落盘（' . $bytes . ' 字节）。需要更多内容时用 filesystem.read 带 offset 参数分段读取该文件'
                . '（响应里的 next_offset 即下一段起点），或用 shell 命令（grep/tail/head/jq）按需提取——不要把全文重新读进对话。';
        } else {
            $envelope['note'] = '结果共 ' . $bytes . ' 字节，超出上下文经济上限已截断（无可用工作目录落盘）。'
                . '如需完整数据，请用更小范围/分页参数重新调用工具，或用 shell 命令把输出直接写入文件再分段处理。';
        }
        $encoded = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) && $encoded !== '' ? $encoded : $preview;
    }
}
