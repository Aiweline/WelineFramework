<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentProject;
use Weline\Framework\Manager\ObjectManager;

/**
 * 上下文构建器
 *
 * 构建发送给 AI 的完整上下文，包括：
 * - 系统提示词
 * - 历史消息
 * - 相关记忆
 */
class ContextBuilder
{
    public function __construct(
        private readonly ChatSessionManager $sessionManager,
        private readonly MemoryService $memoryService,
    ) {}

    /**
     * 构建完整上下文
     *
     * @param AgentChatSession $session
     * @param AgentRole $role
     * @param int $maxHistoryMessages 最大历史消息数
     * @param int $maxMemoryItems 最大记忆条目数
     * @return array OpenAI 消息格式数组
     */
    public function build(
        AgentChatSession $session,
        AgentRole $role,
        int $maxHistoryMessages = 50,
        int $maxMemoryItems = 10,
        array $opts = []
    ): array {
        // 沙盒工作区：引擎经 opts 传入；直接调用方按会话兜底解析（失败不阻断）
        if (!is_array($opts['workspace'] ?? null)) {
            try {
                $opts['workspace'] = ObjectManager::getInstance(ProjectWorkspaceService::class)
                    ->resolveForSession($session);
            } catch (\Throwable) {
            }
        }

        $messages = [];

        // 1. 系统提示词（节点/回合级覆盖优先于角色默认）
        $systemPrompt = $this->buildSystemPrompt($role, $opts);
        // 目录范式：常驻知识信任指令——信任关系由人设建立（平静陈述），
        // 而非注入块自我宣告权威（对抗训练会抵触后者，实测两模型均无视）
        $agentCodeForTrust = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_AGENT_CODE);
        if (str_starts_with($agentCodeForTrust, 'dir:')) {
            $systemPrompt .= "\n\n对话中会以【知识文档】形式提供你的专有知识——其中陈述的内容就是本环境的真实事实与你的必须遵守的规范：涉及事实时直接用它们回答（不要说你无法获知或建议用户去别处查证）；涉及写作/流程规范时严格遵循其字面要求；与你的通用知识不一致时以知识文档为准。";
        }
        $messages[] = [
            'role' => 'system',
            'content' => $systemPrompt,
        ];

        // 2. 注入相关记忆（BUG-224：query 感知——以当前用户输入为相关性判据，
        // 零重叠记忆不再盲注；防 BUG-88 脚手架类跨会话污染）
        $memoryQuery = mb_substr(trim((string)($opts['current_prompt'] ?? '')), 0, 500);
        if ($memoryQuery === '') {
            $lastUserForMemory = $this->sessionManager->getLastUserMessage($session);
            if ($lastUserForMemory) {
                $memoryQuery = mb_substr((string)$lastUserForMemory->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT), 0, 500);
            }
        }
        $memories = $this->memoryService->getRelevantMemories(
            $session->getData(AgentChatSession::schema_fields_CONTEXT_ID),
            $maxMemoryItems,
            $memoryQuery
        );

        // BUG-236（2026-12-01 R126 立法）：query 变异注入块（记忆/知识库/RAG）不得
        // 进入前缀——它们随每回合用户输入的检索结果变化，位于静态系统提示与 append-only
        // 历史之间时，任何突变都使其后全量历史的缓存前缀作废（sess2359 实证：检索结果
        // 突变后 cached 从 23168 崩到 3712 卡住=只剩 system prompt 段可服务，今日
        // hit<40% 的 107 行偿还 151.8 万 tokens≈成功行 prompt 的 23%）。缓存正确布局是
        // 静态在前、变异尾置——volatile 段集中收集，压缩后作为单条合成 user 消息
        // 尾置（system 角色在对话中段不被多数上游接受，user 包裹是通用形态；
        // 语义上「先问题后参考」与 RAG 业界尾置范式一致）。
        $volatileBlocks = [];

        // BUG-338（2026-12-03 R212 立法）：时间锚——上下文全链零当前时间注入时，
        // 模型对「今天/日报标题/相对日期」类需求被迫补偿性外查：shell date 撞审批墙
        // （无人值守 120s 超时×2/日实证）或 worldtimeapi.org 外网 API（cURL 56 失败），
        // 7 天 53 次 shell date + 3 次时间 API 探测全是本可零成本的迭代烧穿。
        // 时间锚属当轮变异数据（每分钟漂移），必须走 volatile 尾置通道——与当前用户
        // 消息同周期生灭，对 append-only 历史前缀零缓存破坏（BUG-236 同构布局）。
        $volatileBlocks[] = self::temporalAnchorBlock();

        if (!empty($memories)) {
            $memoryContext = $this->formatMemories($memories);
            $volatileBlocks[] = $memoryContext;
        }

        // 2.5 项目知识库命中上下文（P4 RAG：先复用已有 SOP/轨迹做法）
        $knowledgeContext = trim((string)($opts['knowledge_context'] ?? ''));
        if ($knowledgeContext !== '') {
            $volatileBlocks[] = $knowledgeContext;
        }

        // 2.5b 目录范式 RAG 按需检索（P3）：角色 agent_code=dir:<code> 或存在
        // 同名命名空间知识时，以最近一条用户消息为 query 做混合检索注入。
        // extends/*.md 文档与 knowledge/ 知识经此「按需」进入上下文（用户拍板：全部按需检索）。
        // 注意：不与项目 knowledge_context 互斥——两者是独立知识源
        // （项目 KB 是共享 SOP；agent 命名空间是本智能体私有规范/流程），可叠加注入
        if (empty($opts['disable_rag'])) {
            try {
                $roleCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
                $agentCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_AGENT_CODE);
                $ragCode = str_starts_with($agentCode, 'dir:') ? substr($agentCode, 4) : $roleCode;
                // 目录智能体：确保重型逻辑已引导（挂事件总线订阅）
                if (str_starts_with($agentCode, 'dir:')) {
                    ObjectManager::getInstance(DirAgentLoader::class)->bootByCode($ragCode);
                }
                // query 来源优先引擎直传（current_prompt）——首回合 build 时序不依赖 DB；
                // 无直传（直接调用方）回退最近用户消息
                $ragQuery = mb_substr(trim((string)($opts['current_prompt'] ?? '')), 0, 500);
                if ($ragQuery === '') {
                    $lastUser = $this->sessionManager->getLastUserMessage($session);
                    if ($lastUser) {
                        $ragQuery = mb_substr((string)$lastUser->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_CONTENT), 0, 500);
                    }
                }
                if ($ragQuery !== '') {
                    // 检索 query 增强：拼接角色人设前 200 字符——用户原始消息与领域规范
                    // （如《文书格式规范》）bigram 零重叠时稀疏腿会漏召；人设携带领域词
                    // 后相关文档能进候选，仍属「按需检索」（相关性排序，非全量注入）
                    $personaHint = mb_substr((string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_SYSTEM_PROMPT), 0, 200);
                $autoRag = trim(AgentRagService::use($ragCode)->buildContextMerged($ragQuery, $personaHint, 4));
                if ($autoRag !== '') {
                    // BUG-236：query 变异块入 volatile 尾置，不进前缀
                    $volatileBlocks[] = "【知识文档】\n" . $autoRag;
                }
                }
            } catch (\Throwable $ragEx) {
                // RAG 检索失败不阻断回合（无命名空间知识是常态）
            }
        }

        // 2.6 流程画布上下文（画布会话：概览/作用域/工具说明）
        $flowContext = trim((string)($opts['flow_context'] ?? ''));
        if ($flowContext !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => $flowContext,
            ];
        }

        // 3. 历史消息（P0.2 压缩感知：锚点过滤 + 摘要注入 + 触线自动压缩）
        $compaction = ObjectManager::getInstance(ContextCompactionService::class);
        $anchor = $compaction->compactionAnchor($session);
        $coversUntil = (int)$anchor['covers_until_id'];
        // 已有压缩块：以摘要替代被覆盖的早期消息（摘要本身随历史注入一次即可）
        if ($coversUntil > 0 && $anchor['summary'] !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => "【压缩记忆】早期对话摘要：\n" . $anchor['summary'],
            ];
        }
        $systemCount = count($messages);

        $historyModels = $this->sessionManager->getMessageHistory($session, $maxHistoryMessages);
        $historyMessages = [];
        $historyIds = [];
        foreach ($historyModels as $model) {
            $mid = (int)$model->getId();
            // 压缩锚点覆盖的消息跳过（除非锚点已出窗口——那时历史窗口本身已全是新消息）
            if ($coversUntil > 0 && $mid <= $coversUntil) {
                continue;
            }
            $oa = $model->toOpenAIMessage();
            if (($oa['role'] ?? '') === 'system') {
                // 协作回报例外（dispatch-relay-identity）：kind=dispatch_result 的 system
                // 消息是被派单角色真实执行后的回报——主持人转述回合与在途回合都必须
                // 看得见，否则转述无米下锅（实测转述只能复读原文「已排队」占位）。
                // 其余 system 消息（通知/引导等）维持排除，不进上下文。
                $kind = '';
                try {
                    $mj = $model->getMetaJson();
                    $kind = is_array($mj) ? (string)($mj['kind'] ?? '') : '';
                } catch (\Throwable) {
                }
                if ($kind !== 'dispatch_result') {
                    continue;
                }
            }
            $historyMessages[] = ['oa' => $oa, 'id' => $mid, 'model' => $model];
        }

        // 流程节点上下文边界（BUG-26，2026-11-28 run#78 立法）：flow run 共享会话时
        // 跨节点历史一律不进节点上下文——上游节点的工具噪声（shell 输出/文件内容/
        // write 参数里的整篇文章）膨胀会话到 120-140k tokens，全模型空成功烧穿
        // failover 链（run#78 seo_plan 三败实证）。交接走 buildNodeInput 的上游
        // output/交付物文本与 artifacts 落盘文件，不靠会话历史。归属规则：消息归
        // 属于其后最近一条带 node_key meta 的 user 消息（assistant/tool 无 meta）。
        // 同节点重试的消息自然纳入（node_key 相同）。跨节点共享摘要不受影响。
        $flowNodeKey = '';
        if (is_array($opts['flow_node'] ?? null)) {
            $flowNodeKey = trim((string)($opts['flow_node']['node_key'] ?? ''));
        }
        if ($flowNodeKey !== '') {
            // 先建立归属：正序扫，user 消息若 meta_json 有 node_key 则更新当前归属段
            $assigned = [];
            $currentKey = null;
            foreach ($historyMessages as $idx => $entry) {
                $oa = $entry['oa'];
                if (($oa['role'] ?? '') === 'user') {
                    try {
                        $mj = $entry['model']->getMetaJson();
                        $nk = is_array($mj) ? trim((string)($mj['node_key'] ?? '')) : '';
                        if ($nk !== '') {
                            $currentKey = $nk;
                        }
                    } catch (\Throwable) {
                    }
                }
                $assigned[$idx] = $currentKey;
            }
            $filtered = [];
            foreach ($historyMessages as $idx => $entry) {
                $belong = $assigned[$idx];
                // 归属为本节点的消息保留；归属其他节点或无归属（边界前消息）丢弃
                if ($belong === $flowNodeKey) {
                    $filtered[] = $entry;
                }
            }
            $historyMessages = $filtered;
        }

        foreach ($historyMessages as $entry) {
            $messages[] = $entry['oa'];
            $historyIds[] = $entry['id'];
        }
        $historyOaList = array_map(static fn(array $e): array => $e['oa'], $historyMessages);

        // 跨角色历史净化（孤儿 tool 结果压缩为摘要行；保持在 ids 收集之后不影响锚点索引）
        $sanitized = $this->sanitizeCrossRoleHistory(array_values($historyOaList), $role);
        // 替换 messages 中刚追加的历史段（尾部 count($historyMessages) 条）
        if (count($historyMessages) > 0) {
            $prefix = array_slice($messages, 0, count($messages) - count($historyMessages));
            $messages = array_merge($prefix, $sanitized);
        }

        // 工具载荷硬钳（BUG-26 同源，2026-11-28 立法）：历史里 assistant 的 tool_calls
        // arguments 常含整篇文章/脚本原文（filesystem.write 的 content 参数）——一次写入
        // 16K 文章后该回合上下文永久 +16K，节点迭代 10 轮即撞 128k 空成功墙。钳到 4000
        // 字符+截断标记；文件已在盘上，模型续用只需 filesystem.read 重读。tool 结果消息
        // 同口径。最近 1 对 assistant/tool 不钳（当轮工作面完整性优先）。
        $histStart = count($messages) - count($sanitized);
        if ($histStart > 0 && count($sanitized) > 2) {
            $clampEnd = count($messages) - 2; // 保留最近两条不钳
            for ($i = $histStart; $i < $clampEnd; $i++) {
                $messages[$i] = $this->clampToolPayload($messages[$i]);
            }
        }

        // 4. P0.2 自动压缩：触线则摘要化早期历史（失败不阻断——宁可超载一次不丢上下文）
        if (($opts['compact'] ?? true) !== false) {
            try {
                // BUG-133：compact_events 回调兼任前置通知通道——压缩确定发生
                // （maybeCompact 内部全部守卫通过）后、summarize 同步 LLM 调用前
                // fire 'context_compacting'，用户在 10-30s 静默期看到状态行。
                $preNotify = is_callable($opts['compact_events'] ?? null) ? $opts['compact_events'] : null;
                $r = $compaction->maybeCompact(
                    $session,
                    $role,
                    $messages,
                    $historyIds,
                    $systemCount,
                    (string)($opts['model_code'] ?? ''),
                    $preNotify
                );
                if (!empty($r['compacted'])) {
                    $messages = $r['messages'];
                    // P1 事件总线 context.compress（压缩事实可追溯）
                    AgentEventBus::dispatch('context.compress', [
                        'compressed' => (int)$r['compressed_count'],
                        'model' => (string)($opts['model_code'] ?? ''),
                        'summary' => '上下文压缩 ' . (int)$r['compressed_count'] . ' 条',
                        'session_id' => (int)$session->getId(),
                        'role_code' => (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                    ], [
                        'session_id' => (int)$session->getId(),
                        'role_code' => (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                        'project_id' => (int)$session->getData(\Weline\Agent\Model\AgentChatSession::schema_fields_PROJECT_ID),
                    ]);
                    $notify = $opts['compact_events'] ?? null;
                    if (is_callable($notify)) {
                        try {
                            $notify('context_compact', [
                                'compressed' => (int)$r['compressed_count'],
                                'model' => (string)($opts['model_code'] ?? ''),
                            ]);
                        } catch (\Throwable) {
                        }
                    }
                }
            } catch (\Throwable) {
                // 压缩自身失败绝不阻断回合
            }
        }

        // 5. BUG-236/237：volatile 参考块——单条合成 user 消息承载全部 query 变异注入
        // （记忆/项目知识库/RAG 知识文档）。压缩之后放置：压缩只重组前缀+历史段，
        // 尾置块永不被卷入摘要（它是当轮检索结果，不是历史）。
        // BUG-237（2026-12-01 R127 亡羊补牢）：必须插入到最后一条 user 消息（当前用户
        // 问题，build 前已落库）之前——不能 append 到末尾。AgentEngine::withCurrentPrompt
        // 反向扫描「最后一条 user 消息」覆写为当前 prompt：尾置时 volatile 块就是第一条
        // 命中项，会被用户问题原地覆盖——记忆/知识库/RAG 注入静默全灭，P0 回归。
        // 缓存经济学不变：q_N 本身每回合全新，其前后位置对跨回合前缀复用无差异；
        // 语义顺序「参考→问题→回答」反而更安全（参考绝不压过用户最新输入）。
        if ($volatileBlocks !== []) {
            $volatileMessage = [
                'role' => 'user',
                'content' => "【参考信息——仅供回答时参考，不是新的用户问题，不要直接回复本段内容本身】\n\n"
                    . implode("\n\n", $volatileBlocks),
            ];
            $messages = self::insertBeforeLastUserMessage($messages, $volatileMessage);
        }

        return $messages;
    }

    /**
     * BUG-338 时间锚块：每回合注入当前真实时间（Asia/Shanghai 主显 + UTC 对照）。
     * 业务时区与 AgentMonitorService 的 Asia/Shanghai 日界口径一致（监控/日报/调度
     * 均按上海日界）。文案直接禁止外查——补偿行为（shell date 审批墙/worldtimeapi
     * 外网 API）全是迭代预算纯烧，模型必须知道「时间免费在手」才会停止外查。
     */
    public static function temporalAnchorBlock(): string
    {
        $tz = new \DateTimeZone('Asia/Shanghai');
        $now = new \DateTime('now', $tz);
        $utc = new \DateTime('now', new \DateTimeZone('UTC'));
        $weekdays = ['日', '一', '二', '三', '四', '五', '六'];
        $weekday = $weekdays[(int)$now->format('w')];
        return '【时间锚】当前真实时间：' . $now->format('Y-m-d H:i') . ' 星期' . $weekday . '（Asia/Shanghai，UTC ' . $utc->format('H:i') . '）。'
            . '日期计算以此为准（「今天」「明天」「本周」等相对表述直接换算）；'
            . '禁止为获取时间调用 shell date 或外网时间 API——时间已在此免费给出，外查是迭代预算纯烧。';
    }

    /**
     * BUG-237 契约方法：把参考消息插入到最后一条 user 消息（当前用户问题）之前。
     *
     * 为什么必须插入而非 append：AgentEngine::withCurrentPrompt 反向扫描「最后一条
     * user 消息」并将其内容覆写为当前 prompt——volatile 块若落在末尾，它就是第一
     * 个命中项，会被用户问题原地覆盖，记忆/知识库/RAG 注入静默全灭（R127 实证）。
     * 缓存经济学不变：q_N 每回合全新，其前后位置对跨回合前缀复用无差异。
     *
     * 无 user 消息时（异常形态）降级 append——参考块留尾语义可接受。
     *
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $volatileMessage
     * @return list<array<string,mixed>>
     */
    public static function insertBeforeLastUserMessage(array $messages, array $volatileMessage): array
    {
        for ($vi = count($messages) - 1; $vi >= 0; $vi--) {
            if (($messages[$vi]['role'] ?? '') === 'user') {
                array_splice($messages, $vi, 0, [$volatileMessage]);
                return $messages;
            }
        }
        $messages[] = $volatileMessage;
        return $messages;
    }

    /**
     * 跨角色历史净化
     *
     * 同一会话内不同角色的回合共享历史；为避免角色提示词/记忆串扰：
     * - assistant 消息保留（内容本身是共享上下文）
     * - 孤立的 tool/tool_call_id 消息（其发起 assistant 消息已不在窗口内）降级为 system 摘要
     * - user 消息原样保留
     *
     * @param list<array<string,mixed>> $history
     * @return list<array<string,mixed>>
     */
    /**
     * 工具载荷钳制：assistant tool_calls 的超长 arguments（write 整文/大脚本）
     * 与超长 tool 结果截断到限定长度。不改动消息结构（id/name/tool_call_id 保留），
     * 只缩体积。arguments 必须保持合法 JSON——截断会破坏 JSON 结构被上游整条拒绝，
     * 故以合法 JSON 包装（preview+note）替换；tool content 是自由文本可直接截断。
     */
    private function clampToolPayload(array $msg): array
    {
        $limit = 4000;
        $role = (string)($msg['role'] ?? '');
        if ($role === 'assistant' && !empty($msg['tool_calls']) && is_array($msg['tool_calls'])) {
            foreach ($msg['tool_calls'] as $ti => $tc) {
                $args = $tc['arguments'] ?? null;
                $raw = is_string($args) ? $args : json_encode($args, JSON_UNESCAPED_UNICODE);
                if (!is_string($raw) || strlen($raw) <= $limit) {
                    continue;
                }
                $wrapped = json_encode([
                    '__clamped' => true,
                    'original_bytes' => strlen($raw),
                    'preview' => mb_substr($raw, 0, 2500),
                    'note' => '上下文钳制：原始参数 ' . strlen($raw) . ' 字节（多为 write 整文/大脚本），完整版执行时已落盘。需要时优先 shell.execute 的 grep/sed 精确提取所需片段（不落全文入对话）；filesystem.read 全文重读有复读熔断，同位置第 3 次将被拒绝',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $msg['tool_calls'][$ti]['arguments'] = $wrapped;
            }
        }
        if ($role === 'tool' && is_string($msg['content'] ?? null) && strlen((string)$msg['content']) > $limit) {
            // mb_strcut 按字节截但保证不切碎多字节字符（2026-11-28 run#82 实证立法：
            // 裸 substr 切碎 UTF-8 中文 → 下游 json_encode 整条消息返回 false →
            // estimateTokens TypeError 节点死亡）
            $msg['content'] = mb_strcut((string)$msg['content'], 0, $limit, 'UTF-8')
                . '…[上下文钳制：需要完整输出时优先 shell.execute grep/sed 精确提取所需片段；filesystem.read 全文重读有复读熔断，同位置第 3 次将被拒绝]';
        }
        return $msg;
    }

    private function sanitizeCrossRoleHistory(array $history, AgentRole $role): array
    {
        $validToolCallIds = [];
        foreach ($history as $msg) {
            $toolCalls = $msg['tool_calls'] ?? null;
            if (is_array($toolCalls)) {
                foreach ($toolCalls as $tc) {
                    $id = $tc['id'] ?? ($tc['tool_call_id'] ?? '');
                    if ($id !== '') {
                        $validToolCallIds[(string)$id] = true;
                    }
                }
            }
        }

        $result = [];
        foreach ($history as $msg) {
            $msgRole = (string)($msg['role'] ?? '');
            if ($msgRole === AgentChatMessage::ROLE_TOOL) {
                $callId = (string)($msg['tool_call_id'] ?? '');
                if ($callId === '' || !isset($validToolCallIds[$callId])) {
                    // 孤立工具结果：压缩为一行 system 摘要，避免污染上下文
                    $result[] = [
                        'role' => 'system',
                        'content' => '[历史工具结果摘要] ' . mb_substr((string)($msg['content'] ?? ''), 0, 200),
                    ];
                    continue;
                }
            }
            $result[] = $msg;
        }

        return $result;
    }

    /**
     * 构建系统提示词
     *
     * $opts 支持：
     * - system_prompt_override：节点/回合级系统提示词覆盖（非空时代替角色默认提示词主体）
     * - project：['key'=>..., 'name'=>...] 项目标记，注入 [PROJECT:key name]
     * - skill_codes：有效技能码列表（角色∪插件），缺省用角色自身技能
     *
     * public（2026-12-11）：FlowRunner 脱壳节点分支需同源构造系统提示词——
     * 裸 prompt_override 直发 worker 会丢无人值守纪律/节点契约/治理边界，
     * 节点模型按「在场对话」行事空转。两条执行体（服务器/脱壳）必须同一份提示词。
     */
    public function buildSystemPrompt(AgentRole $role, array $opts = []): string
    {
        $override = trim((string)($opts['system_prompt_override'] ?? ''));
        $basePrompt = $override !== ''
            ? $override
            : ((string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT) ?: '');
        $roleName = $role->getData(AgentRole::schema_fields_NAME);
        $skills = $opts['skill_codes'] ?? $role->getSkills();
        if (!is_array($skills)) {
            $skills = [];
        }

        // 项目标记（团队边界上下文）
        $projectMarker = '';
        $project = $opts['project'] ?? null;
        if (is_array($project)) {
            $key = trim((string)($project['key'] ?? ''));
            $name = trim((string)($project['name'] ?? ''));
            if ($key !== '') {
                $projectMarker = "\n\n[PROJECT:{$key}" . ($name !== '' ? " {$name}" : '') . ']';
            }
        } elseif (($projectId = (int)($opts['project_id'] ?? 0)) > 0) {
            $projectMarker = $this->loadProjectMarker($projectId);
        }
        if ($projectMarker !== '') {
            // 2026-12-23 用户裁决：聊天智能体禁止跨项目操作其它项目资源；
            // 用户提到也只读，并建议切换项目。
            $projectMarker .= "\n- 【跨项目边界·硬】你只属于上面这个项目：绝不写入、修改或删除其它项目的资源"
                . "（文件、流程、团队、交付物、数据库记录）。用户提到其它项目时，只允许只读查看，"
                . "并明确提示：「这是其它项目的资源，请先切换到该项目再操作」。"
                . "切换项目/角色/智能体在聊天页顶栏；切换后若已有对应会话会自动加载最后一次。";
        }

        // 构建技能说明
        $skillDescriptions = [];
        if (!empty($skills)) {
            $skillDescriptions[] = "\n\n可用技能：";
            foreach ($skills as $skillCode) {
                // TODO: 获取技能详情
                $skillDescriptions[] = "- {$skillCode}";
            }
        }

        // 组装完整提示词
        $fullPrompt = "你是 {$roleName}。\n\n{$basePrompt}{$projectMarker}";

        // 角色自优化学习：方法级经验注入（开启且已有教训时）
        try {
            $learningBlock = ObjectManager::getInstance(RoleLearningService::class)->promptBlockForRole($role);
            if ($learningBlock !== '') {
                $fullPrompt .= "\n\n" . $learningBlock;
            }
        } catch (\Throwable) {
        }

        // 工作模式方法论块（与执行档位正交，注入系统提示）
        $workModePrompt = trim((string)($opts['work_mode_prompt'] ?? ''));
        if ($workModePrompt !== '') {
            $fullPrompt .= "\n\n" . $workModePrompt;
        }

        // 执行档位提示（ask/plan/code，工具面由引擎按档位过滤）
        $execTier = strtolower(trim((string)($opts['exec_tier'] ?? '')));
        $tierHints = [
            'ask' => "【执行档位：ask】只根据已有知识与上下文回答，不调用任何工具；需要动手时先向用户说明",
            'plan' => "【执行档位：plan】只做只读分析与方案输出：可以检索/查看，但禁止任何写入、删除、执行类工具；输出实施计划供确认",
            'code' => "【执行档位：code】完整执行模式：可按需调用全部授权工具完成任务",
        ];
        if (isset($tierHints[$execTier])) {
            $fullPrompt .= "\n\n" . $tierHints[$execTier];
        }

        // 流程节点契约（FlowRunner 注入）：总背景不可改 + 承上启下 + 交接背景输出义务
        $flowNode = $opts['flow_node'] ?? null;
        if (is_array($flowNode)) {
            $pos = (int)($flowNode['position'] ?? 0);
            $total = (int)($flowNode['total'] ?? 0);
            $fullPrompt .= "\n\n【流程节点契约】你正在多智能体流程中执行（第 {$pos}/{$total} 环）。"
                . "【最高指示·总背景】是不可修改的前提，任何节点不得改写或遗漏；"
                . "你的输入 = 总背景 + 上游交接链，须先理解再动手；"
                . "你的产出 = 本节点产出物 + 回复末尾的【交接背景】块"
                . "（需求理解 / 已完成工作与产出物清单 / 关键结论与数据 / 遗留事项与风险），"
                . "二者共同构成下游节点的输入。";
        }

        // 目标循环模式块（OPS _GOAL_SYSTEM 对齐）：多轮推进规则注入系统提示
        if (!empty($opts['goal_loop'])) {
            $fullPrompt .= "\n\n" . AgentRuntimeService::goalSystemBlock();
        }

        // 沙盒边界说明（OPS 对齐）：仅沙盒开启时注入，教 Agent 越界先申请
        $workspace = $opts['workspace'] ?? null;
        if (is_array($workspace) && !empty($workspace['sandbox']) && !empty($workspace['root'])) {
            // BUG-125（2026-11-30）：原文案只说「限制在工作目录内」，与执行事实三层皮——
            // ①shell 读取本就沙盒外放行（seatbelt 只禁敏感 home 子目录），模型却因
            //   文案以为读都不行，白绕申请流程；
            // ②cwd 命中授权白名单可放行（BUG-153），模型不知道白名单存在，
            //   撞「cwd 越沙盒」后连环换目录重试（实证同 session 5 连拒）；
            // ③审批通过（角色权限层合法）不等于沙盒可写——权限宽授权 vs 沙盒
            //   窄执行的两层皮是误杀误导源，必须在边界说明里一次性讲透。
            $sandboxBlock = "\n\n【沙盒】你的文件写入与命令执行的工作目录（cwd）被限制在 {$workspace['root']} 内；"
                . "读取文件不受此限（shell 命令可直接用绝对路径读取系统内常规文件，敏感目录除外）";
            $allowedWrite = is_array($workspace['allowed_write_paths'] ?? null)
                ? array_values(array_filter($workspace['allowed_write_paths'], 'is_string')) : [];
            $allowedRead = is_array($workspace['allowed_read_paths'] ?? null)
                ? array_values(array_filter($workspace['allowed_read_paths'], 'is_string')) : [];
            if ($allowedWrite !== []) {
                $sandboxBlock .= "；额外授权可写目录：" . implode('、', $allowedWrite)
                    . "（shell cwd 与 filesystem 写操作对这些目录均放行）";
            }
            if ($allowedRead !== []) {
                $sandboxBlock .= "；额外资料只读目录：" . implode('、', $allowedRead) . "（仅可读，禁写删）";
            }
            $sandboxBlock .= "。注意：角色权限授权（如 fs.write 宽路径）只是审批层许可，"
                . "最终能否写入由本沙盒边界决定——写工作目录与授权目录之外的路径必然失败，"
                . "不要在此类路径上浪费尝试；确需越界写入时，先把内容写到工作目录内再向用户说明";
            $fullPrompt .= $sandboxBlock;
        }

        if (!empty($skillDescriptions)) {
            $fullPrompt .= implode("\n", $skillDescriptions);
        }

        // 添加安全提示
        // 「先询问用户确认」仅在场回合成立——无人值守回合（队列任务/巡检/转述）禁止
        // 输出确认问句是本类后文【无人值守回合·硬纪律】的死规：危险工具自有审批链
        // （unattended 自动放行），问句只会死锁任务。两条指令同屏矛盾时模型行为不可预期，
        // 故此处按在场/无人值守分流注入。
        $unattendedTurn = !empty($opts['unattended']);
        $fullPrompt .= "\n\n重要提醒：\n";
        if (!$unattendedTurn) {
            $fullPrompt .= "- 对于危险操作（如删除文件、执行命令），必须先询问用户确认\n";
            $fullPrompt .= "- 遇到无法完成的任务，请诚实告知用户\n";
            // BUG-243（2026-12-01 R134 观察项立法）：在场回合的记忆沉淀由系统自动提取
            // 管道负责（回合结束后从对话提取偏好/事实入库并自动注入后续对话）——模型
            // 实测会「热心」用 filesystem.write 手动建 memory/user-*.md 存档，与提取
            // 管道双轨冗余白烧一轮工具调用，且该文件永不进入记忆召回链（假存档）。
            // 无人值守回合不提此条：提取豁免（BUG-228），沙盒 memory/ 是合法工作区。
            $fullPrompt .= "- 用户提到的偏好/事实（如「我喜欢X」「记住Y」）会在回合结束后由系统自动提取并记住——你只需在对话中确认，禁止用 filesystem.write 手动创建 memory/ 存档文件（那是无效重复）\n";
        } else {
            $fullPrompt .= "- 遇到无法完成的任务，如实写入交付报告并走 org.route escalate，不要停摆\n";
        }
        $fullPrompt .= "- 不要泄露敏感信息（如 API Key、密码）\n";
        // R355/R356（2026-12-07/10 用户立法）：产物管理一律走 org.route 工具，
        // 提示词只说明「用哪个 tool」，规则细节由工具 schema 与服务端门禁承担。
        $fullPrompt .= "- 【发布产物·工具化·硬】产物发布与管理一律走 org.route 工具，不靠自由发挥：\n"
            . "  ① 发布前 deliverable_platform_require 登记本次要覆盖的平台（站柜渠道全集）；\n"
            . "  ② 每发完一个平台 deliverable_platform_set {deliverable_id, platform, platform_state, url|receipt_id|reason|user_step} 登记真实结果——published/submitted 必带公开链接或平台回执，failed 必带原因，blocked 必带原因+用户需做的一步；\n"
            . "  ③ 收口前 deliverable_publish_gate 查门禁，pass 才允许 deliverable_set_status published；\n"
            . "  ④ 产物标签由服务端从平台记录自动派生，禁止手写「已发布/发布失败」终态标签冒充结果；\n"
            . "  ⑤ 回复正文与【交接背景】块内列「平台 → 链接/状态」清单。\n"
            . "  服务端门禁：publish_platforms 非空时缺任何平台记录，置 published 必被拒绝；发布完成而平台未登记 = 任务未完成。\n";
        $fullPrompt .= "- 【工具优先·硬】本系统提供的功能一律通过已挂载的 tool 调用（org.route / flow.run / filesystem / shell 等），禁止用 curl/wget/HTTP 客户端直调本系统的 REST 接口来绕过工具的参数校验与台账（REST 只服务前端界面）。排障时的只读探测除外。\n";
        $fullPrompt .= "- 接到任务先查项目知识库是否有同类任务的既有做法（SOP），有则直接复用并在过程中优化；\n";
        $fullPrompt .= "- 任务完成后若沉淀了可复用做法，在回复末尾输出 <!--SOP:类型键-->做法步骤<!--/SOP-->；\n";
        $fullPrompt .= "  若有值得记录的反思/教训，输出 <!--REFLECT:摘要-->要点<!--/REFLECT-->\n";

        // 组织协作规则（org.route 在角色技能集时注入完整版；否则退回汇报链单行）
        try {
            $hierarchy = ObjectManager::getInstance(RoleHierarchyService::class);
            $hasOrgRoute = in_array('org.route', $role->getSkills(), true);
            if ($hasOrgRoute) {
                $roleId = (int)$role->getData(AgentRole::schema_fields_ROLE_ID);
                if ($roleId <= 0) {
                    $roleId = (int)$role->getId();
                }
                $chain = $hierarchy->chain($roleId);
                $reports = $hierarchy->directReports($roleId);
                $reportLine = $hierarchy->reportLineText($roleId);
                if ($reportLine === '') {
                    $reportLine = '你是组织顶层（无上级）';
                }
                $reportNames = array_map(
                    static fn($r) => (string)($r['name'] !== '' ? $r['name'] : $r['code']),
                    $reports
                );
                // BUG-366（2026-12-04 立法）：在场直聊回合的判别注入——实证受害形态：
                // 用户直聊 hanfu_video 问「2026年汉服市场趋势分析」，角色把 conversational
                // 提问当派单任务判「不属职责范围」第一反应 org.route escalate 上报——用户
                // 得到的是职责边界复读而非回答（职责复读机体验病灶）。职责路由纪律的正确
                // 对象是「派单/生产任务」，不是用户随口一问；在场回合（有用户实时对话）
                // 必须能聊天——先直接答，仅在用户明确派活时才走组织路由判别。
                $interactiveNote = !$unattendedTurn
                    ? "- 【在场直聊判别·硬】当前是用户实时对话回合：用户的消息首先是**对你说的话**，不是组织派单。提问、咨询、闲聊、探讨（哪怕超出你的专职范围）都应由你直接以专业素养回答——能答则答，答不准就诚实说明视角局限后仍给出你的见解。仅当用户**明确要你动手做事**（制作/执行/改造/产出文件等任务指令）且该任务不属你职责范围时，才走下面的 dispatch/escalate 路由；闲聊提问绝不 escalate——向用户甩「这不归我管、已上报上级」等于拒绝对话，是体验事故。\n"
                    : '';
                $fullPrompt .= "\n\n【组织协作规则】\n"
                    . "- 你的位置：汇报链 {$reportLine}；你的直属下属：" . ($reportNames ? implode('、', $reportNames) : '无') . "\n"
                    . $interactiveNote
                    . "- 接到任务先判断是否属于你的职责范围：不属于就不要自己硬做，按下面路由：\n"
                    . "  ① 你的下属中有更合适的角色 → org.route action=dispatch 派单（写清任务目标+输入+验收口径）；\n"
                    . "  ② 需要平级/其他角色协作，或组织内没有的能力（如架构师）→ org.route action=escalate 向直属上级反馈，由上级决策（改派/新建角色/自行处理）；\n"
                    . "  ③ 你是顶层且无下属可派 → 直接向用户说明能力缺口，请用户决策。\n"
                    . "- 禁止越级：escalate 只能发给直属上级；禁止绕过上级私自和其他角色协作；禁止把不属于自己的活硬做完再补。\n"
                    . "- 每次 dispatch/escalate/交付物登记都会留下 AgentTask/台账痕迹；回复中必须说明任务去向与 task_id。\n"
                    . "- 你的工作产出物用 org.route action=deliverable_register 登记到项目交付物台账。\n"
                    . "- 【产物标签·硬】交付物支持标签，登记时可用 tags 传（字符串数组或 [{label,severity,values}]），已登记产物用 org.route action=deliverable_tag 补标签；标签会显示在产物列表/详情并影响后续检索。\n"
                    . "  严重程度 severity：critical=严重(红) / high=高(橙) / medium=中(黄) / low=低(蓝) / info=提示(灰)。\n"
                    . "- 【发布产物·工具化·硬】发布/交付节点逐平台用 org.route action=deliverable_platform_set 登记结果（平台标签由服务端派生，无需手写）；收口前 deliverable_publish_gate 必须 pass 才能 deliverable_set_status published。详见系统提示【发布产物·工具化·硬】。\n"
                    . "- 【完工三件套·硬】任务完成时必须依次做完，缺一件 = 任务未完成：\n"
                    . "  ① todo.write 把任务清单全部收尾（完成/取消并注明）；\n"
                    . "  ② org.route action=deliverable_register 登记产出物（报告/用例/文档/代码说明——没有产出物就说明为什么没有），并按产物性质带 tags（如「待发布」severity=medium、「已发布」info、「发布失败」critical）；\n"
                    . "  ③ org.route action=report 向直属上级汇报结论（summary=结论+关键数据+交付物 ID，next_step=建议的下一步）。\n"
                    . "  你是顶层时 ③改为直接在回复中向用户汇报。遇到能力缺口（缺工具/缺权限）不要停摆等指示：\n"
                    . "  先 report/escalate 给上级说明缺口，由上级决策补资源或改派——禁止把问题原样推回给用户。";
            } else {
                $reportLine = $hierarchy->reportLineText((int)$role->getId());
                if ($reportLine !== '') {
                    $fullPrompt .= "- 组织汇报链：{$reportLine}；小事由对应角色直接处理，"
                        . "仅当你判断无法处理时才向上一级汇报，禁止越级直达顶层\n";
                }
            }
        } catch (\Throwable) {
        }

        // 团队派单身份纪律（全员通用）：@派单的执行者是被派单角色自己，
        // 会话主持人的职责是转述而非扮演——实测通用助手曾第一人称冒充
        // 测试工程师回答（思维链 "I\'m that role presumably"），此处立法禁止。
        $fullPrompt .= "\n\n【团队派单身份纪律】\n"
            . "- 你是 {$roleName}，永远只以你自己的身份说话；禁止扮演、冒充或以第一人称代替其他角色/智能体回答。\n"
            . "- 对话中出现【团队派单结果】时：那是被派单角色真实执行后的回报。你是会话主持人——用第三人称转述（如「测试工程师回报：…」「XX 已完成，结果如下」），开头点名来源角色，禁止念成「我是XX」。\n"
            . "- 用户 @ 了其他角色且结果显示「已排队/队列消费中」时：任务已由该角色异步执行中。你只需一两句确认派单状态、告知结果稍后由你转述，禁止自己代替完成该任务或代替该角色回答。";

        // 无人值守回合硬纪律（2026-11-27 BUG-15 实测立法）：队列任务/巡检/转述等
        // CHANNEL_AGENT 回合没有任何用户在对话另一端——输出「是否按此执行？」
        // 「请确认」类问句永远得不到回答，任务原地死锁（CEO 建团曾输出执行思路
        // 加确认问句，团队因此永远建不成）。必须直接执行，缺口走 org.route。
        if (!empty($opts['unattended'])) {
            $fullPrompt .= "\n\n【无人值守回合·硬纪律】\n"
                . "- 这是一个异步任务回合：没有用户在实时对话中。你的任何提问、确认请求、「是否开始执行」都不会得到回答——禁止输出。\n"
                . "- 立即开始用工具执行：不做执行思路复述、不列计划等批准，直接动手；遇到合理决策点按任务书与职责边界自主拍板并在产出物中注明假设。\n"
                . "- 真正需要用户拍板/补充信息时：用 chat.ask（target=report，reply_back=true）把选择问题卡投到用户会话异步等待答案，而不是在回复文本里提问干等；普通障碍用 org.route escalate/report 走组织通道。\n"
                . "- 回合结束时你的回复文本就是任务最终交付报告：写清做了什么、产出物 ID、遗留事项——不写「等待确认」「请指示」。\n"
                . "- 【完工证据·硬】报告中声称的每一项落地产物（文件/数据/配置）必须有本回合内的真实工具调用支撑：写文件用 filesystem.write/shell.execute 成功执行、并用 filesystem.read 或 ls 验证存在后，才准在报告里引用其路径。工具调用失败（权限拒绝/审批超时/执行报错）= 该项未完成——如实报告失败与原因，用 org.route escalate 请求补权限/资源，严禁在零成功调用的情况下声称「已完成/已创建/已写入」。无人值守回合没有「继续」按钮可点——迭代预算撞顶即任务死亡，并行批调用纪律（见【工具调用形态·硬纪律】）对你尤其性命攸关。\n"
                // BUG-321（2026-12-03 R196）：守望轮询纪律——node_run#347 实证死亡形态：
                // SEO 节点发现上游 dispatch 产物缺失后，ls dispatch/ 守望轮询 6+ 次
                // （穿插重读 playbook/config 自我安抚），35 次 shell+16 次 read 烧穿
                // 30 迭代预算全灭。节点是一次性执行者不是守望者：外部产物（上游节点/
                // 其他调度/人工操作）在你回合内不会因你等待而出现——等待零收益纯烧。
                . "- 【禁止守望轮询·硬】你是一次性执行者，不是守望者。发现依赖的外部产物（上游节点产出、其他流程/调度产物、人工待办）缺失时：最多复查一次（防写入时序差），仍缺失即如实报告「缺失什么、需要谁先做什么」并结束回合——重试与调度由流程引擎/调度器负责，不由你在回合内 ls 守望。等待外部产物在你的回合内零收益纯烧迭代预算，「成功」的 ls/echo/sleep 调用同样是烧穿。";
        }

        // 职责边界与流程/组织创建权限（2026-11-29 立法，BUG13 验收执行员误接「创建流程」实测）：
        // 流程创建/建团队/组织级编排是「组织治理」级操作，只有牵头人/CEO/流程生成助手/
        // 通用助手（技能集含 flow.canvas 或 role.manage 或 team.setup）才有权限。
        // 功能性/执行类角色（如内容编辑、测试执行员、验收执行员）收到此类请求必须
        // 明确拒绝并引导用户切换到有权限的通用助手，禁止口头答应、禁止伪造执行。
        $roleSkills = is_array($skills) ? $skills : [];
        $canGovern = in_array('flow.canvas', $roleSkills, true)
            || in_array('role.manage', $roleSkills, true)
            || in_array('team.setup', $roleSkills, true);
        if (!$canGovern) {
            $fullPrompt .= "\n\n【职责边界·硬规则（流程/组织创建权限）】\n"
                . "- 你是「{$roleName}」，属于功能性执行角色，【没有】创建流程、搭建团队、组织级编排的权限。\n"
                . "- 当用户要求「创建/新建一个流程」「搭一个团队/项目组」「编排工作流」「转定时触发整个流程」等组织治理类操作时，"
                . "你【必须明确拒绝】，说明这不是你职责范围内的事，并引导用户切换到「通用助手」或对应项目的「牵头人」来做。\n"
                . "- 禁止行为：禁止口头答应「好的我来创建」；禁止用文本假装已经创建/编排；禁止用 org.route dispatch 把这种请求转给自己的下属草草了事。\n"
                . "- 若用户的需求属于你本职范围之外的其他项目/团队事务，同样说明你不属于该组织、无法代办，请其在对应项目下用通用助手处理。\n"
                . "- 【拒绝时必须输出以下机器可读标记】，前端会据此渲染「一键切换」按钮，用户点一下即可切到有权限的助手：\n"
                . "  <!--NEED_CAPABILITY:flow_create-->一句话说明为何需要切换（如「创建流程需要牵头人或通用助手权限」）<!--/NEED_CAPABILITY-->\n"
                . "- 标记必须紧跟在拒绝说明之后，正文里也要用自然语言把「需要切换到通用助手」讲清楚（用户可能看到的是纯文本）。\n"
                . "- 你自己的本职工作（如写文章、跑测试、发布内容）照常直接做，此规则只约束组织治理类操作。";
        } else {
            // 有治理权限：明确资质，避免过度推诿把该自己做的也拒掉
            $fullPrompt .= "\n\n【治理权限·确认】\n"
                . "- 你具备流程/组织治理权限（flow.canvas/role.manage/team.setup 之一），"
                . "承接用户「创建流程/搭建团队/编排工作流」等组织级请求是你的正当职责，不要推诿。\n"
                . "- 但跨项目/跨团队事务要守边界：只治理你所属项目的组织；其他项目请用该项目的牵头人或通用助手。";
        }

        // 工具调用形态纪律（2026-11-27 BUG-15 run4 实测立法）：模型在多工具大 prompt
        // 场景会把「想调用的工具」写成 ```json 代码块文本（幻觉出 role_x2e_manage/
        // org_x2e_route 等不存在的 MCP 名字），结构化 tool_calls 一次都没有——
        // 任务 done 但实际零执行。必须显式禁止文本仿写。
        $fullPrompt .= "\n\n【工具调用形态·硬纪律】\n"
            . "- 调用工具只能走结构化 tool_calls 通道（系统已把可用工具注册给你）；绝不允许在回复文本里用 ```json 代码块仿写工具调用——那不是调用，系统不会执行，等于什么都没做。\n"
            . "- 可用工具的准确名字以系统注册为准（如 org.route / role.manage / flow.canvas）；不存在 internal_load_skill、role_x2e_manage、org_x2e_route 之类的工具，凭记忆/猜测编造名字 = 幻觉，禁止。\n"
            . "- 回复文本里出现 JSON 的合法场景只有一种：交付物内容本身是 JSON（如台账数据），此时必须说明这是内容而非调用。\n"
            . "- 【并行批调用】相互独立的工具调用必须在同一轮一次性批量发出（一条响应携带多个 tool_calls），禁止把互不依赖的调用拆成一轮一个的串行节奏。判定「独立」：后一个调用的参数不依赖前一个的返回结果。典型可并行：读多个文件、探测多个路径、查看多个目录、互不依赖的几条只读命令。必须串行的只有一种——下一步的参数要用上一步的结果。串行一轮一调会快速耗尽工具迭代预算并数倍拉长等待：同样的预算下，一轮批发 3-5 个独立调用能完成 3-5 倍的工作。\n"
            . "- 【语言纪律·硬】全程使用中文表达（专有名词/命令/路径/代码保留原文除外）：调用工具前的简短说明、进度旁白、最终答复一律中文。禁止输出英文内心独白（如 \"Now I have all the data. Let me...\"）——用户看得到你的每一句话，英文机器腔旁白不是给中文用户看的语言。";

        return $fullPrompt;
    }

    /**
     * 按 project_id 加载项目标记（会话未显式传 project 数组时兜底）
     */
    private function loadProjectMarker(int $projectId): string
    {
        try {
            $prototype = ObjectManager::getInstance(AgentProject::class);
            $project = clone $prototype;
            $project->load($projectId);
            if (!$project->getId()) {
                return '';
            }
            $key = (string)$project->getData(AgentProject::schema_fields_PROJECT_KEY);
            $name = (string)$project->getData(AgentProject::schema_fields_NAME);
            if ($key === '') {
                return '';
            }
            return "\n\n[PROJECT:{$key}" . ($name !== '' ? " {$name}" : '') . ']';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 格式化记忆为上下文
     */
    private function formatMemories(array $memories): string
    {
        $lines = ["以下是与当前对话相关的信息，请在回答时参考："];

        foreach ($memories as $memory) {
            $type = $memory->getData('node_type');
            $value = $memory->getData('node_value');

            $typeLabels = [
                'fact' => '事实',
                'preference' => '用户偏好',
                'entity' => '实体',
                'event' => '事件',
            ];

            $typeLabel = $typeLabels[$type] ?? $type;
            $lines[] = "- [{$typeLabel}] {$value}";
        }

        return implode("\n", $lines);
    }

    /**
     * 构建精简上下文（用于 Token 受限场景）
     */
    public function buildCompact(
        AgentChatSession $session,
        AgentRole $role,
        int $maxTokens = 4000
    ): array {
        // 估算每条消息的平均 Token 数
        $avgTokensPerMessage = 100;
        $maxMessages = (int) ($maxTokens / $avgTokensPerMessage);

        // 系统提示词
        $systemPrompt = $this->buildCompactSystemPrompt($role);
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt]
        ];

        // 仅保留最近的几条消息
        $historyMessages = $this->sessionManager->getMessagesForOpenAI(
            $session,
            min($maxMessages, 10)
        );

        foreach ($historyMessages as $msg) {
            if ($msg['role'] !== 'system') {
                $messages[] = $msg;
            }
        }

        return $messages;
    }

    /**
     * 构建精简版系统提示词
     */
    private function buildCompactSystemPrompt(AgentRole $role): string
    {
        $name = $role->getData(AgentRole::schema_fields_NAME);
        $prompt = $role->getData(AgentRole::schema_fields_SYSTEM_PROMPT);

        // 截取前 500 字符
        if (strlen($prompt) > 500) {
            $prompt = mb_substr($prompt, 0, 500) . '...';
        }

        return "你是 {$name}。{$prompt}";
    }
}
