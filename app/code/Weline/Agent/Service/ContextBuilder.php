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

        // 2. 注入相关记忆
        $memories = $this->memoryService->getRelevantMemories(
            $session->getData(AgentChatSession::schema_fields_CONTEXT_ID),
            $maxMemoryItems
        );

        if (!empty($memories)) {
            $memoryContext = $this->formatMemories($memories);
            $messages[] = [
                'role' => 'system',
                'content' => $memoryContext,
            ];
        }

        // 2.5 项目知识库命中上下文（P4 RAG：先复用已有 SOP/轨迹做法）
        $knowledgeContext = trim((string)($opts['knowledge_context'] ?? ''));
        if ($knowledgeContext !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => $knowledgeContext,
            ];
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
                        $messages[] = [
                            'role' => 'system',
                            'content' => "【知识文档】\n" . $autoRag,
                        ];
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
            $historyMessages[] = $oa;
            $historyIds[] = $mid;
        }

        // 跨角色历史净化
        $historyMessages = $this->sanitizeCrossRoleHistory(array_values($historyMessages), $role);

        foreach ($historyMessages as $msg) {
            $messages[] = $msg;
        }

        // 4. P0.2 自动压缩：触线则摘要化早期历史（失败不阻断——宁可超载一次不丢上下文）
        if (($opts['compact'] ?? true) !== false) {
            try {
                $r = $compaction->maybeCompact(
                    $session,
                    $role,
                    $messages,
                    $historyIds,
                    $systemCount,
                    (string)($opts['model_code'] ?? '')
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
     */
    private function buildSystemPrompt(AgentRole $role, array $opts = []): string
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
            $fullPrompt .= "\n\n【沙盒】你的文件读写与命令执行被限制在工作目录 {$workspace['root']} 内；"
                . "需要访问目录外的资源时，先向用户说明原因并申请授权，不要尝试绕过沙盒";
        }

        if (!empty($skillDescriptions)) {
            $fullPrompt .= implode("\n", $skillDescriptions);
        }

        // 添加安全提示
        $fullPrompt .= "\n\n重要提醒：\n";
        $fullPrompt .= "- 对于危险操作（如删除文件、执行命令），必须先询问用户确认\n";
        $fullPrompt .= "- 不要泄露敏感信息（如 API Key、密码）\n";
        $fullPrompt .= "- 遇到无法完成的任务，请诚实告知用户\n";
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
                $fullPrompt .= "\n\n【组织协作规则】\n"
                    . "- 你的位置：汇报链 {$reportLine}；你的直属下属：" . ($reportNames ? implode('、', $reportNames) : '无') . "\n"
                    . "- 接到任务先判断是否属于你的职责范围：不属于就不要自己硬做，按下面路由：\n"
                    . "  ① 你的下属中有更合适的角色 → org.route action=dispatch 派单（写清任务目标+输入+验收口径）；\n"
                    . "  ② 需要平级/其他角色协作，或组织内没有的能力（如架构师）→ org.route action=escalate 向直属上级反馈，由上级决策（改派/新建角色/自行处理）；\n"
                    . "  ③ 你是顶层且无下属可派 → 直接向用户说明能力缺口，请用户决策。\n"
                    . "- 禁止越级：escalate 只能发给直属上级；禁止绕过上级私自和其他角色协作；禁止把不属于自己的活硬做完再补。\n"
                    . "- 每次 dispatch/escalate/交付物登记都会留下 AgentTask/台账痕迹；回复中必须说明任务去向与 task_id。\n"
                    . "- 你的工作产出物用 org.route action=deliverable_register 登记到项目交付物台账。";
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
