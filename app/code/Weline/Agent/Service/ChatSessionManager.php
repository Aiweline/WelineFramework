<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentChatMessage;

/**
 * 聊天会话管理器
 *
 * 管理用户与 AI 的对话会话
 */
class ChatSessionManager
{
    public function __construct(
        private readonly AgentChatSession $sessionModel,
        private readonly AgentChatMessage $messageModel,
    ) {}

    /**
     * 创建新会话
     */
    public function createSession(
        AgentRole $role,
        string $channel = AgentChatSession::CHANNEL_WEB,
        string $contextId = '',
        array $metadata = [],
        array $options = []
    ): AgentChatSession {
        // 注入的是共享实例：必须 clone + clearData，否则残留主键会把 INSERT 变 UPDATE，
        // 且返回值与共享实例同体——后续 getSession()/createSession() 会覆盖已返回会话的数据（fork 等路径先 load 过会触发）
        $session = (clone $this->sessionModel)->clearData();
        $session->setData(AgentChatSession::schema_fields_ROLE_ID, $role->getId());
        $session->setData(AgentChatSession::schema_fields_CHANNEL, $channel);
        $session->setData(AgentChatSession::schema_fields_CONTEXT_ID, $contextId ?: $this->generateContextId());
        $session->setData(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE);
        $projectId = (int)($options['project_id'] ?? 0);
        if ($projectId > 0) {
            $session->setData(AgentChatSession::schema_fields_PROJECT_ID, $projectId);
        }
        $defaultRoleId = (int)($options['default_role_id'] ?? 0);
        if ($defaultRoleId > 0) {
            $session->setData(AgentChatSession::schema_fields_DEFAULT_ROLE_ID, $defaultRoleId);
        }
        $defaultModelCode = trim((string)($options['default_model_code'] ?? ''));
        if ($defaultModelCode !== '') {
            $session->setData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE, $defaultModelCode);
        }
        $session->setMetadata($metadata);
        $session->save();

        return $session;
    }

    /**
     * 获取或创建会话
     */
    public function getOrCreateSession(
        AgentRole $role,
        string $channel,
        string $contextId
    ): AgentChatSession {
        // 尝试查找现有活跃会话
        $existingSession = $this->sessionModel->reset()->clearQuery()
            ->where(AgentChatSession::schema_fields_ROLE_ID, $role->getId())
            ->where(AgentChatSession::schema_fields_CHANNEL, $channel)
            ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->find()
            ->fetch();

        if ($existingSession->getId()) {
            return $existingSession;
        }

        return $this->createSession($role, $channel, $contextId);
    }

    /**
     * 获取或创建「智能体实例会话」：每 (project_id, role_id, agent_code) 唯一的
     * worker 会话（channel=agent，context_id 确定性 → 天然幂等复用）。
     * 队列/打断任务与引导语共用此会话，实例跨任务保有连续上下文。
     */
    public function getOrCreateInstanceSession(
        int $projectId,
        AgentRole $role,
        string $agentCode
    ): AgentChatSession {
        $agentCode = trim($agentCode);
        $contextId = 'agent_instance:' . $projectId . ':' . (int)$role->getId() . ':' . ($agentCode !== '' ? $agentCode : 'default');

        $existing = $this->sessionModel->reset()->clearQuery()
            ->where(AgentChatSession::schema_fields_ROLE_ID, $role->getId())
            ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_AGENT)
            ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->find()
            ->fetch();
        if ($existing->getId()
            && (int)$existing->getData(AgentChatSession::schema_fields_PROJECT_ID) === $projectId) {
            return $existing;
        }

        return $this->createSession(
            $role,
            AgentChatSession::CHANNEL_AGENT,
            $contextId,
            ['instance' => true, 'agent_code' => $agentCode],
            ['project_id' => $projectId]
        );
    }

    /**
     * 获取会话
     */
    public function getSession(int $sessionId): ?AgentChatSession
    {
        // sessionModel 是注入的共享实例：必须 clone，否则两次 getSession 返回同一对象互相覆盖
        $session = (clone $this->sessionModel)->clearData()->load($sessionId);
        return $session->getId() ? $session : null;
    }

    /**
     * 添加消息到会话
     */
    public function addMessage(
        AgentChatSession $session,
        string $role,
        string $content,
        array $toolCalls = [],
        string $toolName = '',
        string $toolCallId = '',
        array $meta = []
    ): AgentChatMessage {
        // 同 createSession：共享实例必须 clone + clearData，防止残留主键把 INSERT 变 UPDATE，
        // 且返回值与共享实例同体会被后续查询覆盖
        $message = (clone $this->messageModel)->clearData();
        $message->setData(AgentChatMessage::schema_fields_SESSION_ID, $session->getId());
        $message->setData(AgentChatMessage::schema_fields_ROLE, $role);
        $message->setData(AgentChatMessage::schema_fields_CONTENT, $content);

        $roleId = (int)($meta['role_id'] ?? 0);
        if ($roleId > 0) {
            $message->setData(AgentChatMessage::schema_fields_ROLE_ID, $roleId);
        }
        $agentCode = trim((string)($meta['agent_code'] ?? ''));
        if ($agentCode !== '') {
            $message->setData(AgentChatMessage::schema_fields_AGENT_CODE, $agentCode);
        }
        $modelCode = trim((string)($meta['model_code'] ?? ''));
        if ($modelCode !== '') {
            $message->setData(AgentChatMessage::schema_fields_MODEL_CODE, $modelCode);
        }
        $projectId = (int)($meta['project_id'] ?? $session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0);
        if ($projectId > 0) {
            $message->setData(AgentChatMessage::schema_fields_PROJECT_ID, $projectId);
        }
        // meta_json 落库：显式 meta_json 优先；其余非保留键（kind/task_id/status 等）
        // 自动并入，避免调用方传的上下文键被静默丢弃
        $metaJson = $meta['meta_json'] ?? null;
        $metaJsonRaw = null;
        if (is_string($metaJson)) {
            $decoded = json_decode($metaJson, true);
            if (is_array($decoded)) {
                $metaJson = $decoded;
            } else {
                // 非 JSON 字符串原样保留为 raw，不参与键合并
                $metaJsonRaw = $metaJson;
                $metaJson = [];
            }
        }
        if (!is_array($metaJson)) {
            $metaJson = [];
        }
        foreach ($meta as $mk => $mv) {
            if (in_array($mk, ['role_id', 'agent_code', 'model_code', 'project_id', 'meta_json'], true)) {
                continue;
            }
            if (!array_key_exists($mk, $metaJson)) {
                $metaJson[$mk] = $mv;
            }
        }
        if ($metaJson !== []) {
            $message->setData(AgentChatMessage::schema_fields_META_JSON, json_encode($metaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } elseif ($metaJsonRaw !== null && $metaJsonRaw !== '') {
            $message->setData(AgentChatMessage::schema_fields_META_JSON, $metaJsonRaw);
        }

        if (!empty($toolCalls)) {
            $message->setToolCalls($toolCalls);
        }

        if ($role === AgentChatMessage::ROLE_TOOL) {
            if (!empty($toolName)) {
                $message->setData(AgentChatMessage::schema_fields_TOOL_NAME, $toolName);
            }
            if (!empty($toolCallId)) {
                $message->setData(AgentChatMessage::schema_fields_TOOL_CALL_ID, $toolCallId);
            }
        }

        $message->save();

        // OPS webdb 对齐：首条用户消息自动派生会话标题（空标题才写，手动重命名不被覆盖）
        if ($role === AgentChatMessage::ROLE_USER
            && trim((string)$session->getData(AgentChatSession::schema_fields_TITLE)) === '') {
            $derived = $this->deriveSessionTitle($content);
            if ($derived !== '') {
                $session->setData(AgentChatSession::schema_fields_TITLE, $derived);
            }
        }

        // 更新会话统计
        $session->incrementMessageCount();
        // 并发覆盖防御（2026-12-01 权限审批链验收实证）：metadata 是会话的外部可变面——
        // 审批端点 mid-turn 写 granted_permissions、组织层写 activity_status 等。
        // 而 DataObject._changed 脏跟踪终生不清：createSession 初始化写的 metadata 永久
        // 挂在脏标记上，本对象之后每次 save() 都会用回合开始时的冻结内存值整列回写，
        // 把 mid-turn 外部授权冲掉（实证：用户点完「本会话授权」，下一轮工具调用 metadata
        // 已空，又被问一遍直至超时）。所有 metadata 写路径都是 write-through（写完即落库），
        // DB 恒领先内存——落库前直读最新值覆盖内存，严格正确无损。
        try {
            $sid = (int)$session->getId();
            if ($sid > 0) {
                $pdo = $this->sessionModel->getConnection()->query('SELECT 1')->getLink();
                if ($pdo instanceof \PDO) {
                    $stmt = $pdo->query(
                        'SELECT metadata FROM ' . $this->sessionModel->getTable() . ' WHERE session_id = ' . $sid
                    );
                    $freshMeta = $stmt !== false ? $stmt->fetchColumn() : false;
                    if (is_string($freshMeta) && $freshMeta !== '') {
                        $session->setData(AgentChatSession::schema_fields_METADATA, $freshMeta);
                    }
                }
            }
        } catch (\Throwable) {
            // 直读失败不阻断消息落库——退化为内存快照写（旧行为）
        }
        $session->save();

        return $message;
    }

    /**
     * 从首条用户消息派生会话标题：剥离图片/链接标记与系统注入段（【团队派单结果】等），
     * 跳过行首【...】标签行，折叠空白，截断 30 字
     */
    private function deriveSessionTitle(string $content): string
    {
        $text = preg_replace('/!\[[^\]]*\]\([^)]+\)/u', ' ', $content) ?? $content;
        $text = preg_replace('/\[([^\]]*)\]\([^)]+\)/u', '$1', $text) ?? $text;
        // 截断追加的系统结果块（换行+【 开头的段落整体丢弃）
        $cut = mb_strpos($text, "\n【");
        if ($cut !== false) {
            $text = mb_substr($text, 0, $cut);
        }
        $parts = [];
        foreach (preg_split('/\r\n|\r|\n/u', $text) ?: [] as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            $line = trim((string)preg_replace('/^(?:【[^】]*】\s*)+/u', '', $line));
            $line = trim((string)preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') {
                $parts[] = $line;
            }
        }
        $title = implode(' ', $parts);
        if ($title === '') {
            return '';
        }
        return mb_strlen($title) > 30 ? mb_substr($title, 0, 30) . '…' : $title;
    }

    /**
     * 会话内最新消息 ID（回合前水位，用于聚合本回合新增消息）
     */
    public function latestMessageId(AgentChatSession $session): int
    {
        try {
            $rows = $this->messageModel->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            return (int)($rows[0][AgentChatMessage::schema_fields_MESSAGE_ID] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 回合用量回写：把本回合模型调用聚合的 token 估算写到水位之后
     * 最后一条非 mention 应答的 assistant 消息（input/output_tokens 列）。
     * 失败静默——观测性数据不阻塞主链路。
     */
    public function stampTurnUsage(
        AgentChatSession $session,
        int $afterMessageId,
        int $inputTokens,
        int $outputTokens,
        string $modelCode = ''
    ): bool {
        try {
            $candidates = $this->messageModel->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_ASSISTANT)
                ->where(AgentChatMessage::schema_fields_MESSAGE_ID, $afterMessageId, '>')
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(10)
                ->select()->fetch()->toModels();
            foreach ($candidates as $message) {
                // 组织外 @ 应答是附属消息，不背本回合用量
                if (($message->getMetaJson()['kind'] ?? '') === 'mention_context_reply') {
                    continue;
                }
                $message->setData(AgentChatMessage::schema_fields_INPUT_TOKENS, $inputTokens);
                $message->setData(AgentChatMessage::schema_fields_OUTPUT_TOKENS, $outputTokens);
                if ($modelCode !== '') {
                    $message->setData(AgentChatMessage::schema_fields_MODEL_CODE, $modelCode);
                }
                $message->save();
                return true;
            }
        } catch (\Throwable) {
        }
        return false;
    }

    /**
     * 给会话最后一条非 mention 应答的助手消息打 meta_json 标记
     * （如 finish=max_steps：单回合工具轮数上限，前端据此渲染「继续」入口）。
     */
    public function markLastAssistantMeta(AgentChatSession $session, array $patch): bool
    {
        try {
            $candidates = $this->messageModel->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_ASSISTANT)
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(10)
                ->select()->fetch()->toModels();
            foreach ($candidates as $message) {
                $meta = $message->getMetaJson();
                if (($meta['kind'] ?? '') === 'mention_context_reply') {
                    continue;
                }
                foreach ($patch as $k => $v) {
                    $meta[$k] = $v;
                }
                $message->setData(
                    AgentChatMessage::schema_fields_META_JSON,
                    json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
                $message->save();
                return true;
            }
        } catch (\Throwable) {
        }
        return false;
    }

    /**
     * 获取会话消息历史
     *
     * @param AgentChatSession $session
     * @param int $limit 最大消息数
     * @return array
     */
    /** 最近一条用户消息（RAG 检索 query 等用途）；无则 null */
    public function getLastUserMessage(AgentChatSession $session): ?AgentChatMessage
    {
        try {
            $rows = $this->messageModel->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, (int)$session->getId())
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_USER)
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $row = is_array($rows) ? ($rows[0] ?? null) : null;
            if (!is_array($row) || empty($row[AgentChatMessage::schema_fields_MESSAGE_ID])) {
                return null;
            }
            $model = (clone $this->messageModel)->clearData();
            foreach ($row as $k => $v) {
                $model->setData($k, $v);
            }
            return $model;
        } catch (\Throwable) {
            return null;
        }
    }

    public function getMessageHistory(AgentChatSession $session, int $limit = 50): array
    {
        // messageModel 是注入的共享实例：reset() 不清查询状态，必须 clearQuery()
        // （否则同进程多次调用会残留上一次的 where/limit，队列 cron 连跑多任务时会串会话）
        $messages = $this->messageModel->reset()->clearQuery()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
            ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
            ->limit($limit)
            ->select()
            ->fetch();

        // 反转顺序，使最早的消息在前；下游调用 toOpenAIMessage()，保留对象。
        $items = $messages->toModels();
        return array_reverse($items);
    }

    /**
     * 增量拉取：message_id > $afterId 的消息（升序，供前端轮询协作回流）
     */
    public function getMessageHistorySince(AgentChatSession $session, int $afterId, int $limit = 50): array
    {
        $q = $this->messageModel->reset()->clearQuery()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
            ->where(AgentChatMessage::schema_fields_MESSAGE_ID, $afterId, '>')
            ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'ASC')
            ->limit(min(200, max(1, $limit)));
        return $q->select()->fetch()->toModels();
    }

    /**
     * 获取会话消息（OpenAI 格式）
     */
    public function getMessagesForOpenAI(AgentChatSession $session, int $limit = 50): array
    {
        $history = $this->getMessageHistory($session, $limit);
        $messages = [];

        foreach ($history as $message) {
            $messages[] = $message->toOpenAIMessage();
        }

        return $messages;
    }

    /**
     * 清除会话历史
     */
    public function clearHistory(AgentChatSession $session): void
    {
        // 删除所有消息
        $this->messageModel->reset()->clearQuery()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
            ->delete();

        // 重置消息计数
        $session->setData(AgentChatSession::schema_fields_MESSAGE_COUNT, 0);
        $session->setData(AgentChatSession::schema_fields_TOTAL_TOKENS, 0);
        $session->save();
    }

    /**
     * 归档会话
     */
    public function archiveSession(AgentChatSession $session): void
    {
        $session->setData(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ARCHIVED);
        $session->save();
    }

    /** 恢复已归档会话（归档↔恢复闭环，前端「已归档」视图的出口） */
    public function unarchiveSession(AgentChatSession $session): void
    {
        $session->setData(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE);
        $session->save();
    }

    /**
     * 删除会话
     */
    public function deleteSession(AgentChatSession $session): void
    {
        // 软删除
        $session->setData(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_DELETED);
        $session->save();
    }

    /**
     * 获取用户的活跃会话列表
     */
    public function getActiveSessions(
        string $channel,
        string $contextId,
        int $limit = 20
    ): array {
        $sessions = $this->sessionModel->reset()->clearQuery()
            ->where(AgentChatSession::schema_fields_CHANNEL, $channel)
            ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
            ->limit($limit)
            ->select()
            ->fetch();

        // 返回给调用方，保持对象口径与 getMessageHistory() 一致。
        return $sessions->toModels();
    }

    /**
     * 会话级运行配置（metadata JSON）：work_mode / exec_tier / kb_ids / auto_approve_tools / granted_permissions
     * @return array{work_mode?:string,exec_tier?:string,kb_ids?:list<int>,auto_approve_tools?:list<string>,granted_permissions?:list<string>}
     */
    public function getSessionConfig(AgentChatSession $session): array
    {
        $meta = $session->getMetadata();
        $config = [];
        foreach (['work_mode', 'exec_tier'] as $key) {
            $value = trim((string)($meta[$key] ?? ''));
            if ($value !== '') {
                $config[$key] = $value;
            }
        }
        // granted_permissions（2026-12-01 权限审批链立法）：「本会话授权」决定由
        // tool-approval 端点写会话 metadata，引擎按批现取合并进 validate/canEverUse
        // ——会话级收窄（非角色级永久放权），永久修复走 role.manage/后台表单。
        foreach (['kb_ids', 'auto_approve_tools', 'granted_permissions'] as $key) {
            $value = $meta[$key] ?? [];
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : [];
            }
            if (is_array($value) && $value !== []) {
                $config[$key] = array_values($value);
            }
        }
        // 沙盒开关（bool；仅个人会话生效，项目会话以项目配置为准）
        if (array_key_exists('sandbox', $meta)) {
            $config['sandbox'] = $this->metaToBool($meta['sandbox']);
        }
        return $config;
    }

    /**
     * 更新会话级运行配置（键级合并；null 值删除该键）
     */
    public function setSessionConfig(AgentChatSession $session, array $patch): void
    {
        $meta = $session->getMetadata();
        foreach ($patch as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                unset($meta[$key]);
                continue;
            }
            $meta[$key] = $value;
        }
        $session->setMetadata($meta);
        $session->save();
    }

    /**
     * 会话活动水位（metadata）：侧栏色点数据源。
     * activity_status ∈ running|done|failed|cancelled；activity_at/confirmed_at 为 unix 秒。
     * @return array{activity_status:string,activity_at:int,confirmed_at:int}
     */
    public function sessionActivity(AgentChatSession $session): array
    {
        $meta = $session->getMetadata();
        return [
            'activity_status' => (string)($meta['activity_status'] ?? ''),
            'activity_at' => (int)($meta['activity_at'] ?? 0),
            'confirmed_at' => (int)($meta['confirmed_at'] ?? 0),
        ];
    }

    /** 回合开始/结束写活动状态（随 save 刷新 updated_at——回合本就有消息写入） */
    public function markSessionActivity(AgentChatSession $session, string $status): void
    {
        $meta = $session->getMetadata();
        $meta['activity_status'] = $status;
        $now = time();
        $meta['activity_at'] = $now;
        // BUG-260（2026-12-02 R150 立法）：交互式 web 会话的终态自动确认——
        // failed/cancelled/done 的成败信号当场以聊天气泡内联呈现（红错误泡/
        // 停止态/正文），用户打开会话那一刻就已目击；侧栏色点是为「不在场
        // 时的未读信号」设计的（agent 实例会话派单在后台跑，必须经上级点开
        // 审阅才消点）。原实现对 web/agent 一视同仁：web 会话在窗口内目睹
        // 失败仍必须多点一次会话才能消黄点——生产实测 103 个未确认 failed
        // 会话堆成黄点海洋，告警疲劳后真异常也被淹没。确认语义边界：
        // ①仅终态（failed/cancelled/done）写 confirmed_at，running 不写
        // ——running 是进行态非目击对象，僵尸 running（300s 未续约）仍亮黄点；
        // ②仅 web 渠道：agent/实例渠道回合在后台执行用户不在场，保持待确认。
        if (in_array($status, ['failed', 'cancelled', 'done'], true)
            && (string)$session->getData(AgentChatSession::schema_fields_CHANNEL) === AgentChatSession::CHANNEL_WEB
        ) {
            $meta['confirmed_at'] = $now;
        }
        $session->setMetadata($meta);
        $session->save();
    }

    /** 心跳续约：仅 running 会话刷新 activity_at（活性信号），60s/会话节流防写放大 */
    private array $activityTouchCache = [];

    public function touchSessionActivity(AgentChatSession $session): void
    {
        $sid = (int)$session->getData(AgentChatSession::schema_fields_SESSION_ID);
        if ($sid <= 0) {
            return;
        }
        $now = time();
        if ($now - (int)($this->activityTouchCache[$sid] ?? 0) < 60) {
            return;
        }
        $meta = $session->getMetadata();
        if (($meta['activity_status'] ?? '') !== 'running') {
            return;
        }
        $meta['activity_at'] = $now;
        $session->setMetadata($meta);
        $session->save();
        $this->activityTouchCache[$sid] = $now;
    }

    private function metaToBool(mixed $value): bool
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

    /**
     * 生成上下文 ID
     */
    private function generateContextId(): string
    {
        return uniqid('ctx_', true);
    }
}
