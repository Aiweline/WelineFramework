<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Ai\Agent\AgentResult;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Service\AiService;
use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Agent\Model\AgentToolApproval;
use Weline\Agent\Model\AgentToolCall;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;

class AgentEngine
{
    private const APPROVAL_TIMEOUT_SECONDS = 120;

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
        try {
            if ($session === null) {
                $session = $this->sessionManager->createSession($role);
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

            // P1 事件总线 turn.start（携带 bus ctx 供全回合事件复用）
            $turnOpts['_bus_ctx'] = [
                'session_id' => (int)$session->getId(),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
            ];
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

            $result = $this->requestAgentResponse($role, $messages, $turnOpts);
            // 工具迭代上限：默认 5（交互回合）；异步工作回合（派单/巡检/流程节点）
            // 经 turnOpts.max_iterations 调高——编排类任务一轮只发有限工具调用，
            // 5 轮不足以完成「建角色+编排流程+建定时」等多步搭建
            $maxIterations = max(1, min(50, (int)($turnOpts['max_iterations'] ?? 5)));
            $iterations = 0;

            while (!empty($result->toolCalls) && $iterations < $maxIterations) {
                // 工具迭代边界心跳：interrupt_at 在批处理工具前亦可生效
                $this->beat($turnOpts);
                $this->emitEvent($turnOpts, 'tool_request', [
                    'tool_calls' => $result->toolCalls,
                ]);
                $this->persistAssistantToolRequest($session, $result);

                $toolResults = $this->processToolCalls($result->toolCalls, $role, $session, $turnOpts);
                // REQ-045：工具失败（含权限拒绝/技能缺失/执行异常）不灭回合——
                // 错误作为 tool 结果回喂，模型据此调整或向用户解释（ReAct 语义）；
                // 死循环由 maxIterations 边界天然兜底，无需在此中止
                $result = $this->submitToolResults($toolResults, $role, $session, $turnOpts);
                $iterations++;
            }

            $result->iterations = $iterations;

            if (!empty($result->toolCalls)) {
                // OPS max_steps 对齐：标记最后一条助手消息可续跑，前端渲染「继续」入口；
                // 回合仍按失败返回（自动化链路不可点击续跑，失败语义不变）
                try {
                    $this->sessionManager->markLastAssistantMeta($session, ['finish' => 'max_steps']);
                } catch (\Throwable) {
                }
                return AgentResult::failure(
                    'The AI tool loop exceeded the maximum iteration count. Please simplify the role skills or prompt.',
                    (string)$role->getData(AgentRole::schema_fields_CODE)
                );
            }

            $this->sessionManager->addMessage(
                $session,
                AgentChatMessage::ROLE_ASSISTANT,
                $result->content,
                [],
                '',
                '',
                $messageMeta
            );

            $this->memoryService->extractAndSave($result, $session);

            // 已流式下发过的回合不再补发全量 content（防前端重复渲染）；
            // provider 不支持流式时 contentStreamed=false，末尾整段照常送达
            $contentStreamed = $streamState instanceof \stdClass && $streamState->contentStreamed;
            if ($streamCallback && $result->content !== '' && !$contentStreamed) {
                $streamCallback($result->content);
            }

            AgentEventBus::dispatch('turn.end', [
                'content_len' => mb_strlen((string)$result->content),
                'iterations' => (int)($result->iterations ?? 1),
                'summary' => '回合完成',
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);

            return $result;
        } catch (\Throwable $e) {
            AgentEventBus::dispatch('turn.error', [
                'error' => mb_substr((string)$e->getMessage(), 0, 200),
                'summary' => '回合失败',
            ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
            return AgentResult::failure(
                $this->formatExecutionError($e),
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
        $memories = $this->memoryService->getRelevantMemories($contextId, 5);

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
        foreach (['system_prompt_override', 'project', 'project_id', 'skill_codes', 'knowledge_context', 'work_mode_prompt', 'exec_tier', 'workspace', 'goal_loop', 'flow_node', 'flow_context', 'model_code', 'compact', 'compact_events', 'current_prompt'] as $key) {
            if (array_key_exists($key, $turnOpts)) {
                $opts[$key] = $turnOpts[$key];
            }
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

    /** 统一运行事件出口（on_event 回调），失败静默不阻断主流程 */
    private function emitEvent(array $turnOpts, string $type, array $data = []): void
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
     * 心跳边界（turnOpts.heartbeat）：每次 LLM 调用/工具迭代前触发。
     * 与 on_event 不同——心跳异常（interrupt_at 中止、resumable stop）必须上抛，
     * 由 execute() 统一转为 AgentResult::failure。
     */
    private function beat(array $turnOpts): void
    {
        $heartbeat = $turnOpts['heartbeat'] ?? null;
        if (is_callable($heartbeat)) {
            $heartbeat();
        }
    }

    private function requestAgentResponse(AgentRole $role, array $messages, array $turnOpts = []): AgentResult
    {
        // 心跳边界：每次 LLM 调用前检查 interrupt/租约续约（mention interrupt_at、resumable stop）
        $this->beat($turnOpts);
        $modelCode = $this->resolveModelCode($role, $turnOpts);
        $scenarioCode = $this->resolveScenarioCode($role);
        // 临时探针：dump 实际发送的消息结构（终局定案用，验毕即除）
        if (!empty($turnOpts['_dump_messages'])) {
            $dump = [];
            foreach ($messages as $i => $m) {
                $c = is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '');
                $dump[] = "[$i] " . ($m['role'] ?? '?') . " len=" . mb_strlen((string)$c) . "
" . mb_substr((string)$c, 0, 2000);
            }
            @file_put_contents('/tmp/engine_msgs_dump.txt', implode("\n----\n", $dump));
        }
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

        $usageService = ObjectManager::getInstance(AgentUsageService::class);
        $usageStartedAt = microtime(true);
        // P0.1 韧性内核（对标 Claude Code）：分类重试——429/5xx/网络/超时指数退避+抖动，
        // 尊重 Retry-After；auth/参数错/上下文打满不重试直接抛。重试耗尽再走下方模型级联。
        // max_attempts 可经 turnOpts 覆盖（派单/巡检等无人值守回合建议 4，交互回合 2-3 控延迟）
        $resilience = ObjectManager::getInstance(TurnResilienceService::class);
        $maxAttempts = max(1, min(8, (int)($turnOpts['retry_max_attempts'] ?? 3)));
        $engine = $this;
        try {
            $response = $resilience->execute(
                static function () use ($engine, $modelCode, $scenarioCode, $params) {
                    return $engine->aiService->generateStructured('', $modelCode, $scenarioCode, $params);
                },
                function (int $attempt, string $category, float $sleepSec, \Throwable $re) use ($engine, $turnOpts, $modelCode): void {
                    $engine->emitEvent($turnOpts, 'llm_retry', [
                        'attempt' => $attempt,
                        'category' => $category,
                        'sleep' => round($sleepSec, 1),
                        'model' => $modelCode,
                        'error' => mb_substr((string)$re->getMessage(), 0, 160),
                    ]);
                    AgentEventBus::dispatch('llm.retry', [
                        'attempt' => $attempt, 'category' => $category, 'sleep' => round($sleepSec, 1),
                        'model' => $modelCode, 'error' => mb_substr((string)$re->getMessage(), 0, 160),
                        'summary' => "llm 重试 #{$attempt} ({$category})",
                    ], is_array($turnOpts['_bus_ctx'] ?? null) ? $turnOpts['_bus_ctx'] : []);
                },
                $maxAttempts
            );
        } catch (\Throwable $e) {
            $this->recordUsage($usageService, $role, $messages, '', (string)$modelCode, $turnOpts, $usageStartedAt, false, $e->getMessage());
            // 供应商配额/连接类故障：自动切换一个备选文本模型重试一次，
            // 避免派单/会话直接 failed（实测 Cline usage limit 场景）；
            // 判定与 SessionOpsService 降级同源 ModelFailoverClassifier
            $fallback = ModelFailoverClassifier::isFailoverEligible($e)
                ? $this->resolveFallbackModelCode((string)$modelCode) : null;
            if ($fallback === null) {
                throw $e;
            }
            $fallbackStartedAt = microtime(true);
            try {
                $response = $this->aiService->generateStructured('', $fallback, $scenarioCode, $params);
                $modelCode = $fallback;
                $usageStartedAt = $fallbackStartedAt;
            } catch (\Throwable $e2) {
                $this->recordUsage($usageService, $role, $messages, '', $fallback, $turnOpts, $fallbackStartedAt, false, $e2->getMessage());
                throw $e2;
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
        $result->messages = [
            'assistant_message' => $response['assistant_message'] ?? null,
            'assistant_content' => $response['assistant_content'] ?? null,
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
            $usageDurationMs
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
        ?int $durationMs = null
    ): void {
        try {
            $usageRef = is_array($turnOpts['usage_ref'] ?? null) ? $turnOpts['usage_ref'] : [];
            $messageMeta = is_array($turnOpts['message_meta'] ?? null) ? $turnOpts['message_meta'] : [];
            $usageService->record([
                'project_id' => (int)($turnOpts['project_id'] ?? $messageMeta['project_id'] ?? 0),
                'role_id' => (int)$role->getId(),
                'agent_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'session_id' => (int)($turnOpts['session_id'] ?? 0),
                'ref_type' => (string)($usageRef['type'] ?? AgentUsageRecord::REF_CHAT_TURN),
                'ref_id' => (int)($usageRef['id'] ?? 0),
                'model_code' => $modelCode,
                'prompt_tokens' => $usageService->estimateMessagesTokens($messages),
                'completion_tokens' => $usageService->estimateTokens($responseContent),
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

        $extraCodes = $turnOpts['skill_codes'] ?? [];
        $execTier = strtolower(trim((string)($turnOpts['exec_tier'] ?? 'code')));
        $tools = $this->skillManager->getToolsForRole(
            $role,
            is_array($extraCodes) ? $extraCodes : []
        );
        // 执行档位工具白名单：ask 无工具；plan 排除危险/需确认技能；code 全量
        if ($execTier === 'ask') {
            $tools = [];
        } elseif ($execTier === 'plan' && !empty($tools)) {
            $tools = array_values(array_filter($tools, function (array $tool): bool {
                $skill = $this->skillManager->getSkill((string)($tool['name'] ?? ''));
                if (!$skill) {
                    return true; // 未登记技能不过滤（插件动态工具等）
                }
                return (int)$skill->getData(AgentSkill::schema_fields_IS_DANGEROUS) !== 1
                    && (int)$skill->getData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION) !== 1;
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

    private function persistAssistantToolRequest(AgentChatSession $session, AgentResult $result): void
    {
        $assistantMessage = is_array($result->messages['assistant_message'] ?? null)
            ? $result->messages['assistant_message']
            : null;

        $toolCalls = $assistantMessage['tool_calls'] ?? $result->toolCalls;
        if (!is_array($toolCalls) || empty($toolCalls)) {
            $toolCalls = $result->toolCalls;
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
            return null;
        }

        $modelPrototype = $this->aiModel ?? ObjectManager::getInstance(AiModel::class);
        $model = clone $modelPrototype;
        $model->load($modelId);
        if (!$model->getId()) {
            return null;
        }

        return (string)$model->getData(AiModel::schema_fields_MODEL_CODE);
    }

    /**
     * 备选模型解析：active + text2text、排除当前失败模型，
     * 优先 is_default，再按 id 升序取第一个可用项；无候选返回 null。
     */
    private function resolveFallbackModelCode(string $currentCode): ?string
    {
        try {
            $current = trim($currentCode);
            $models = clone ObjectManager::getInstance(AiModel::class);
            $rows = $models->reset()->clearQuery()
                ->where(AiModel::schema_fields_STATUS, AiModel::STATUS_ACTIVE)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AiModel::schema_fields_ID, 'ASC')
                ->limit(20)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''));
                if ($code !== '' && $code !== $current) {
                    return $code;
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

    private function formatExecutionError(\Throwable $e): string
    {
        $message = trim($e->getMessage());
        if ($message === '') {
            return 'The AI assistant failed to execute. Please try again later.';
        }

        if (str_contains($message, 'QueryProviderInterface') || str_contains($message, 'executeAgent(') || str_contains($message, 'executeAgentStream')) {
            return 'The AI assistant is not fully configured yet. Please configure an AI model and provider account first.';
        }

        return $message;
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

        foreach ($toolCalls as $toolCall) {
            $skillCode = $toolCall['name'] ?? $toolCall['function']['name'] ?? '';
            $arguments = $toolCall['arguments'] ?? $toolCall['function']['arguments'] ?? [];
            $toolCallId = (string)($toolCall['id'] ?? '');

            $this->emitEvent($turnOpts, 'tool_call', [
                'tool_call_id' => $toolCallId,
                'skill_code' => (string)$skillCode,
                'arguments' => is_string($arguments) ? $arguments : json_encode($arguments, JSON_UNESCAPED_UNICODE),
            ]);

            if (is_string($arguments)) {
                $arguments = json_decode($arguments, true) ?? [];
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

            try {
                $skillModel = $this->skillManager->getSkill($skillCode);
                if (!$skillModel) {
                    $callRecord->markFailed('Skill not found: ' . $skillCode);
                    $callRecord->save();
                    $toolResult['error'] = 'Skill not found: ' . $skillCode;
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }

                if (!$this->permissionValidator->validate($skillCode, $arguments, $role)) {
                    $callRecord->markFailed('Permission denied');
                    $callRecord->save();
                    $toolResult['error'] = 'Permission denied';
                    $this->emitToolResultEvent($turnOpts, $toolCallId, $skillCode, $toolResult);
                    $toolResults[] = $toolResult;
                    continue;
                }

                // 工具级审批：requires_confirmation/is_dangerous 技能需人工批准；
                // 会话 metadata.auto_approve_tools 命中（「始终允许」）直接放行
                if ($this->needsToolApproval($skillModel)) {
                    $decision = $this->requestToolApproval((string)$skillCode, $arguments, $session, $turnOpts);
                    if (!in_array($decision, ['approved', 'always'], true)) {
                        $callRecord->markFailed('Tool approval ' . $decision);
                        $callRecord->save();
                        $toolResult['error'] = 'Tool approval ' . $decision;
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
                if (is_array($turnOpts['workspace'] ?? null)) {
                    $skillExtra['workspace'] = $turnOpts['workspace'];
                }
                if (is_array($turnOpts['file_lock'] ?? null)) {
                    $skillExtra['file_lock'] = $turnOpts['file_lock'];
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
        try {
            $approval = clone ObjectManager::getInstance(AgentToolApproval::class);
            $approval->clearData();
            $approval->setData(AgentToolApproval::schema_fields_REQ_ID, $reqId);
            $approval->setData(AgentToolApproval::schema_fields_SESSION_ID, $sessionId);
            $approval->setData(AgentToolApproval::schema_fields_SKILL_CODE, $skillCode);
            $approval->setData(AgentToolApproval::schema_fields_ARGUMENTS, json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $approval->setData(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_PENDING);
            $approval->save();
        } catch (\Throwable $e) {
            return 'error';
        }

        $this->emitEvent($turnOpts, 'approval_request', [
            'req_id' => $reqId,
            'skill_code' => $skillCode,
            'arguments' => $arguments,
            'timeout' => self::APPROVAL_TIMEOUT_SECONDS,
        ]);

        $deadline = microtime(true) + self::APPROVAL_TIMEOUT_SECONDS;
        $status = AgentToolApproval::STATUS_TIMEOUT;
        $heartbeat = $turnOpts['heartbeat'] ?? null;
        $lastHeartbeat = microtime(true);
        while (microtime(true) < $deadline) {
            usleep(400_000);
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
            $this->emitEvent($turnOpts, 'approval_result', ['req_id' => $reqId, 'decision' => 'timeout']);
            return 'timeout';
        }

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

    private function submitToolResults(array $toolResults, AgentRole $role, AgentChatSession $session, array $turnOpts = []): AgentResult
    {
        foreach ($toolResults as $toolResult) {
            $content = $toolResult['success']
                ? json_encode($toolResult['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : json_encode(['error' => $toolResult['error']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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
}
