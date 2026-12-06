<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentKnowledgeChunk;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Framework\Manager\ObjectManager;

/**
 * 会话级操作：导出 Markdown / rewind 回退 / fork 分叉 / compact 压缩 /
 * 归档 / 用量统计 / @提及候选。供 Api/V1/Chat 与斜杠命令调用。
 */
class SessionOpsService
{
    public function __construct(
        private readonly ChatSessionManager $sessionManager,
    ) {}

    private function session(int $sessionId): ?AgentChatSession
    {
        return $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
    }

    /** 会话导出为 Markdown（角色/时间/工具调用折叠为行） */
    public function exportMarkdown(int $sessionId): ?string
    {
        $session = $this->session($sessionId);
        if (!$session) {
            return null;
        }
        $messages = $this->sessionManager->getMessageHistory($session, 500);
        $roleNames = [
            AgentChatMessage::ROLE_USER => '用户',
            AgentChatMessage::ROLE_ASSISTANT => '助手',
            AgentChatMessage::ROLE_SYSTEM => '系统',
            AgentChatMessage::ROLE_TOOL => '工具',
        ];
        $lines = [
            '# 会话导出 #' . $sessionId,
            '',
            '- 标题：' . (string)($session->getData(AgentChatSession::schema_fields_TITLE) ?: '（无标题）'),
            '- 导出时间：' . date('Y-m-d H:i:s'),
            '',
            '---',
            '',
        ];
        foreach ($messages as $m) {
            $role = (string)$m->getData(AgentChatMessage::schema_fields_ROLE);
            $name = $roleNames[$role] ?? $role;
            $content = trim((string)$m->getData(AgentChatMessage::schema_fields_CONTENT));
            $created = (int)$m->getData(AgentChatMessage::schema_fields_CREATED_AT);
            $time = $created > 0 ? ' · ' . date('m-d H:i', $created) : '';
            if ($role === AgentChatMessage::ROLE_TOOL) {
                $tool = (string)$m->getData(AgentChatMessage::schema_fields_TOOL_NAME);
                $lines[] = "> 🔧 {$tool}{$time}：`" . mb_substr($content, 0, 300) . '`';
                $lines[] = '';
                continue;
            }
            $toolCalls = $m->getToolCalls();
            $callNote = '';
            if (is_array($toolCalls) && $toolCalls !== []) {
                $names = [];
                foreach ($toolCalls as $tc) {
                    $names[] = (string)($tc['function']['name'] ?? $tc['name'] ?? '?');
                }
                $callNote = ' ⚙️' . implode(',', array_unique($names));
            }
            // 图片消息附注
            $images = $m->getMetaJson()['images'] ?? null;
            $imgNote = is_array($images) && $images !== [] ? ' 🖼️×' . count($images) : '';
            $lines[] = "## {$name}{$time}{$callNote}{$imgNote}";
            $lines[] = '';
            $lines[] = $content !== '' ? $content : '_(空)_';
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    /**
     * rewind：删除指定消息之后的全部消息（回到该消息时点）。
     * upto_message_id=0 表示删除最后一轮（最后一条 user 及其后所有消息）。
     * 返回删除条数；会话不存在返回 -1。
     */
    public function rewind(int $sessionId, int $uptoMessageId = 0): int
    {
        $session = $this->session($sessionId);
        if (!$session) {
            return -1;
        }
        $messages = $this->sessionManager->getMessageHistory($session, 1000);
        if ($messages === []) {
            return 0;
        }
        $cutIndex = null;
        if ($uptoMessageId > 0) {
            foreach ($messages as $i => $m) {
                // toModels() 模型未过 __init，getId()=0；主键须走 getData
                if ((int)$m->getData(AgentChatMessage::schema_fields_MESSAGE_ID) === $uptoMessageId) {
                    $cutIndex = $i;
                    break;
                }
            }
            if ($cutIndex === null) {
                return -1;
            }
            // 保留到该消息（含）
            $keepIds = [];
            for ($i = 0; $i <= $cutIndex; $i++) {
                $keepIds[] = (int)$messages[$i]->getData(AgentChatMessage::schema_fields_MESSAGE_ID);
            }
        } else {
            // 默认：回退最后一轮 —— 找最后一条 user 消息，其后全部删除
            $lastUser = null;
            foreach ($messages as $i => $m) {
                if ($m->getData(AgentChatMessage::schema_fields_ROLE) === AgentChatMessage::ROLE_USER) {
                    $lastUser = $i;
                }
            }
            if ($lastUser === null) {
                return 0;
            }
            $keepIds = [];
            for ($i = 0; $i < $lastUser; $i++) {
                $keepIds[] = (int)$messages[$i]->getData(AgentChatMessage::schema_fields_MESSAGE_ID);
            }
        }
        return $this->deleteMessagesExcept($session, $keepIds);
    }

    /** fork：复制会话（可选截断到某消息）为新会话，返回新 session_id */
    public function fork(int $sessionId, int $uptoMessageId = 0): int
    {
        $session = $this->session($sessionId);
        if (!$session) {
            return 0;
        }
        $messages = $this->sessionManager->getMessageHistory($session, 1000);
        if ($uptoMessageId > 0) {
            $cut = null;
            foreach ($messages as $i => $m) {
                if ((int)$m->getData(AgentChatMessage::schema_fields_MESSAGE_ID) === $uptoMessageId) {
                    $cut = $i;
                    break;
                }
            }
            if ($cut !== null) {
                $messages = array_slice($messages, 0, $cut + 1);
            }
        }
        // 创建新会话：继承角色/项目/频道/context 前缀 + 会话配置
        $roleId = (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID);
        $role = null;
        if ($roleId > 0) {
            try {
                $role = clone ObjectManager::getInstance(AgentRole::class);
                $role->load($roleId);
                if (!$role->getId()) {
                    $role = null;
                }
            } catch (\Throwable) {
            }
        }
        if (!$role) {
            try {
                $role = (clone ObjectManager::getInstance(AgentRole::class))
                    ->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                    ->limit(1)->find()->fetch();
            } catch (\Throwable) {
            }
        }
        if (!$role || !$role->getId()) {
            return 0;
        }

        $meta = $session->getMetadata();
        $meta['forked_from'] = $sessionId;
        $meta['forked_at'] = time();
        $newSession = $this->sessionManager->createSession(
            $role,
            (string)$session->getData(AgentChatSession::schema_fields_CHANNEL),
            // context_id 原样继承（2026-11-26 PM 验收断头修复）：此前加 '_fork' 后缀，
            // 而侧栏按浏览器精确 context_id 过滤——分叉会话永不在列表出现、用户不可达。
            // createSession 恒 INSERT 新行无唯一冲突（侧栏 50 会话同 context 共存即证）。
            (string)$session->getData(AgentChatSession::schema_fields_CONTEXT_ID),
            $meta,
            [
                'project_id' => (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0),
                'default_role_id' => $roleId > 0 ? $roleId : (int)$role->getId(),
                'default_model_code' => (string)($session->getData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE) ?? ''),
            ]
        );
        // 复制消息（保留原 meta_json 含图片）
        // BUG-96（2026-11-30）：context_summary 锚点不能直接复制——其 covers_until_id
        // 引用的是源会话的消息 id，而 message_id 全局自增共享同一序列：fork 会话里
        // 新复制的消息 id 必然大于旧锚点值，锚点过滤在新会话里要么随机屏蔽大量
        // 消息（复制 id 落在覆盖区间内）、要么形同虚设，两种都是上下文账本失真。
        // 分叉复制的是全部历史原文，早期明细并未丢失——压缩锚点语义不成立，剥离之
        // （摘要文本若保留会双倍计费上下文且与「未压缩」事实矛盾）。
        foreach ($messages as $m) {
            $metaJson = $m->getMetaJson();
            if (($metaJson['kind'] ?? '') === \Weline\Agent\Service\ContextCompactionService::KIND) {
                continue;
            }
            $meta = [];
            if ($metaJson !== []) {
                $meta['meta_json'] = $metaJson;
            }
            $rid = (int)$m->getData(AgentChatMessage::schema_fields_ROLE_ID);
            if ($rid > 0) {
                $meta['role_id'] = $rid;
            }
            $ac = (string)$m->getData(AgentChatMessage::schema_fields_AGENT_CODE);
            if ($ac !== '') {
                $meta['agent_code'] = $ac;
            }
            $mc = (string)$m->getData(AgentChatMessage::schema_fields_MODEL_CODE);
            if ($mc !== '') {
                $meta['model_code'] = $mc;
            }
            $pid = (int)$m->getData(AgentChatMessage::schema_fields_PROJECT_ID);
            if ($pid > 0) {
                $meta['project_id'] = $pid;
            }
            $toolCalls = $m->getToolCalls();
            $this->sessionManager->addMessage(
                $newSession,
                (string)$m->getData(AgentChatMessage::schema_fields_ROLE),
                (string)$m->getData(AgentChatMessage::schema_fields_CONTENT),
                is_array($toolCalls) ? $toolCalls : [],
                (string)$m->getData(AgentChatMessage::schema_fields_TOOL_NAME),
                (string)$m->getData(AgentChatMessage::schema_fields_TOOL_CALL_ID),
                $meta
            );
        }
        return (int)$newSession->getId();
    }

    /**
     * compact：把历史压缩为「摘要 + 最近 N 条原文」。
     * 摘要模型链（OPS /api/convs/{cid}/compact 对齐）：$modelCode（切换前原模型）
     * 优先，额度/连接类故障时降级 $fallbackModelCode（切换目标小模型）；
     * 每个候选按自身 ctx 收紧送入历史文本。$budgetTokens>0 时对保留尾部做
     * token 预算强制（从最旧保留端逐条丢弃直到 ≤预算，至少留 2 条）。
     * 返回结构化结果：ok/skipped/error/need_big_model/model_code/fallback_used/est_tokens。
     */
    public function compact(
        int $sessionId,
        int $keepRecent = 8,
        int $budgetTokens = 0,
        string $modelCode = '',
        string $fallbackModelCode = ''
    ): array {
        $result = [
            'ok' => false,
            'skipped' => false,
            'error' => '',
            'need_big_model' => false,
            'model_code' => '',
            'fallback_used' => false,
            'est_tokens' => 0,
        ];
        $session = $this->session($sessionId);
        if (!$session) {
            $result['error'] = 'session not found';
            return $result;
        }
        $messages = $this->sessionManager->getMessageHistory($session, 500);
        if (count($messages) <= $keepRecent + 2) {
            $result['skipped'] = true;
            return $result;
        }
        $toSummarize = array_slice($messages, 0, count($messages) - $keepRecent);

        // 摘要生成：原模型 →（额度/连接类故障）→ 目标小模型
        $sum = $this->generateSummaryWithFallback($session, $messages, $toSummarize, $modelCode, $fallbackModelCode);
        $result['model_code'] = (string)($sum['model_code'] ?? '');
        $result['fallback_used'] = (bool)($sum['fallback_used'] ?? false);
        $result['need_big_model'] = (bool)($sum['need_big_model'] ?? false);
        $summary = trim((string)($sum['summary'] ?? ''));
        if ($summary === '') {
            $result['error'] = (string)($sum['error'] ?? 'summary failed');
            if ($result['need_big_model']) {
                $result['error'] .= !empty($sum['fallback_tried'])
                    ? '（原模型与目标小模型均无法完成压缩，建议先切换到大上下文模型再试）'
                    : '（建议先切换到大上下文模型再试）';
            }
            return $result;
        }

        // 重写历史：删旧消息 → 写摘要 system 级 user 消息 + 保留最近 N 条原文
        $keep = array_slice($messages, -$keepRecent);
        if ($budgetTokens > 0) {
            $mc = ObjectManager::getInstance(ModelContextService::class);
            $markerOverhead = $mc->estTokens($summary) + 64;
            while (count($keep) > 2
                && $markerOverhead + $mc->estHistoryTokens($keep) > $budgetTokens) {
                array_shift($keep);
            }
        }
        $this->sessionManager->clearHistory($session);
        $this->sessionManager->addMessage(
            $session,
            AgentChatMessage::ROLE_USER,
            "【会话压缩摘要】以下是此前对话的要点压缩（原始明细已折叠）：\n\n" . $summary,
            [],
            '',
            '',
            ['role_id' => (int)$session->getData(AgentChatSession::schema_fields_DEFAULT_ROLE_ID)]
        );
        foreach ($keep as $m) {
            $metaJson = $m->getMetaJson();
            $meta = $metaJson !== [] ? ['meta_json' => $metaJson] : [];
            $rid = (int)$m->getData(AgentChatMessage::schema_fields_ROLE_ID);
            if ($rid > 0) {
                $meta['role_id'] = $rid;
            }
            $this->sessionManager->addMessage(
                $session,
                (string)$m->getData(AgentChatMessage::schema_fields_ROLE),
                (string)$m->getData(AgentChatMessage::schema_fields_CONTENT),
                is_array($m->getToolCalls()) ? $m->getToolCalls() : [],
                (string)$m->getData(AgentChatMessage::schema_fields_TOOL_NAME),
                (string)$m->getData(AgentChatMessage::schema_fields_TOOL_CALL_ID),
                $meta
            );
        }
        $result['ok'] = true;
        try {
            $mc = ObjectManager::getInstance(ModelContextService::class);
            $result['est_tokens'] = $mc->estHistoryTokens(
                $this->sessionManager->getMessageHistory($session, 500)
            );
        } catch (\Throwable) {
        }
        return $result;
    }

    /**
     * 会话生效模型的上下文窗口 tokens（compact 预算解析用）：
     * 与 sessionEffectiveModelCode 同链（最近消息 model_code > 会话
     * default_model_code > 会话角色 model_id → AiModel > 128k 兜底）。
     */
    public function sessionContextTokens(int $sessionId): int
    {
        $mc = ObjectManager::getInstance(ModelContextService::class);
        $code = $this->sessionEffectiveModelCode($sessionId);
        return $mc->contextTokens($code, $this->modelNameByCode($code));
    }

    /**
     * 会话生效模型 code：最近一条带 model_code 的消息（实际在用）>
     * 会话 default_model_code（用户持久化选择）> 会话角色 model_id → AiModel。
     */
    public function sessionEffectiveModelCode(int $sessionId): string
    {
        $session = $this->session($sessionId);
        if (!$session) {
            return '';
        }
        $messages = $this->sessionManager->getMessageHistory($session, 500);
        return $this->resolveEffectiveModelCode($session, $messages);
    }

    private function resolveEffectiveModelCode(AgentChatSession $session, array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $code = trim((string)$messages[$i]->getData(AgentChatMessage::schema_fields_MODEL_CODE));
            if ($code !== '') {
                return $code;
            }
        }
        $code = trim((string)$session->getData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE));
        if ($code !== '') {
            return $code;
        }
        $roleId = (int)($session->getData(AgentChatSession::schema_fields_DEFAULT_ROLE_ID)
            ?: $session->getData(AgentChatSession::schema_fields_ROLE_ID));
        if ($roleId > 0) {
            try {
                $role = clone ObjectManager::getInstance(AgentRole::class);
                $role->load($roleId);
                $modelId = (int)$role->getData(AgentRole::schema_fields_MODEL_ID);
                if ($modelId > 0) {
                    $m = clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
                    $m->load($modelId);
                    if ($m->getId()) {
                        return trim((string)$m->getData(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE));
                    }
                }
            } catch (\Throwable) {
            }
        }
        return '';
    }

    /** model_code → AiModel.name（供 contextTokens 家族/标注匹配）；查不到返回 '' */
    private function modelNameByCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }
        try {
            $m = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                ->reset()->clearQuery()
                ->where(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE, $code)
                ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                ->limit(1)->find()->fetch();
            return $m && $m->getId()
                ? (string)$m->getData(\Weline\Ai\Model\AiModel::schema_fields_NAME)
                : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 摘要生成降级链：候选 = [原模型（缺省回落会话生效模型）, 目标小模型]。
     * 仅额度/连接类故障（isFailoverEligible）才降级下一候选；每个候选按
     * 自身 ctx 收紧送入历史文本（小模型装不下长历史是预期内的，能压多少算多少）。
     * 全失败时 need_big_model=末错属额度/连接/上下文超限类。
     */
    private function generateSummaryWithFallback(
        AgentChatSession $session,
        array $messages,
        array $toSummarize,
        string $modelCode,
        string $fallbackModelCode
    ): array {
        $out = [
            'summary' => null, 'model_code' => '', 'fallback_used' => false,
            'fallback_tried' => false, 'error' => '', 'need_big_model' => false,
        ];
        try {
            $ai = ObjectManager::getInstance(\Weline\Ai\Service\AiService::class);
            $primary = trim($modelCode);
            if ($primary === '') {
                $primary = $this->resolveEffectiveModelCode($session, $messages);
            }
            $candidates = [];
            if ($primary !== '') {
                $candidates[] = $primary;
            }
            $fb = trim($fallbackModelCode);
            if ($fb !== '' && $fb !== $primary) {
                $candidates[] = $fb;
            }
            if ($candidates === []) {
                $candidates = [''];   // AiService 默认模型兜底
            }

            $mc = ObjectManager::getInstance(ModelContextService::class);
            $lastErr = null;
            $attempts = count($candidates);
            foreach ($candidates as $i => $code) {
                $sCtx = $mc->contextTokens($code, $this->modelNameByCode($code));
                $transcript = $this->buildTranscript($toSummarize, $this->historyCharBudget($sCtx));
                if (trim($transcript) === '') {
                    // 该候选装不下任何历史 → 记上下文超限类错误，继续试下一候选
                    $lastErr = new \RuntimeException('context length exceeded for candidate model');
                    continue;
                }
                if ($i > 0) {
                    $out['fallback_tried'] = true;
                }
                $prompt = "请将以下对话压缩为结构化摘要（不超过800字）：\n"
                    . "保留：用户目标、已确认的事实/决策、未完成事项、关键产出。\n"
                    . "省略：寒暄、重复内容、中间试错过程。\n\n" . $transcript;
                $params = ['messages' => [
                    ['role' => 'user', 'content' => $prompt],
                ]];
                try {
                    $summary = $ai->generate('', $code !== '' ? $code : null, 'agent', null, $params, null, true);
                    $summary = is_string($summary) ? trim($summary) : '';
                    if ($summary !== '') {
                        $out['summary'] = $summary;
                        $out['model_code'] = $code;
                        $out['fallback_used'] = $i > 0;
                        return $out;
                    }
                    $lastErr = new \RuntimeException('模型没有返回摘要');
                } catch (\Throwable $e) {
                    $lastErr = $e;
                    error_log('[SessionOpsService::generateSummary] ' . $e->getMessage());
                }
                if (ModelFailoverClassifier::isFailoverEligible($lastErr) && $i + 1 < $attempts) {
                    continue;   // 额度/连接类故障 → 降级试目标小模型
                }
                break;          // 参数/上下文类错误直接失败，不降级
            }
            if ($lastErr !== null) {
                $out['error'] = $lastErr->getMessage();
                $out['need_big_model'] = ModelFailoverClassifier::isFailoverEligible($lastErr)
                    || ModelFailoverClassifier::isCtxOverflow($lastErr);
            } else {
                $out['error'] = '模型没有返回摘要';
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[SessionOpsService::generateSummary] ' . $e->getMessage());
            $out['error'] = $e->getMessage();
            return $out;
        }
    }

    /**
     * 历史消息 → 压缩用纯文本（OPS _conv_history_text 对齐）：
     * user/assistant 正文逐行「角色：内容≤1500字」，旧→新累计至字符预算跳出。
     */
    private function buildTranscript(array $messages, int $charBudget): string
    {
        $lines = [];
        $used = 0;
        foreach ($messages as $m) {
            $role = (string)$m->getData(AgentChatMessage::schema_fields_ROLE);
            if ($role === AgentChatMessage::ROLE_TOOL) {
                continue;
            }
            $content = trim((string)$m->getData(AgentChatMessage::schema_fields_CONTENT));
            if ($content === '') {
                continue;
            }
            $label = $role === AgentChatMessage::ROLE_USER ? '用户' : '助手';
            $line = $label . '：' . mb_substr($content, 0, 1500);
            $len = mb_strlen($line);
            if ($used + $len > $charBudget) {
                break;
            }
            $lines[] = $line;
            $used += $len;
        }
        return implode("\n", $lines);
    }

    /** 送给摘要模型的历史文本字符上限：随其上下文收紧（OPS _history_char_budget 对齐） */
    private function historyCharBudget(int $ctxTokens): int
    {
        if ($ctxTokens <= 0) {
            return 60000;
        }
        return min(60000, max(8000, (int)($ctxTokens * 0.55)));
    }

    /** 会话用量统计（本会话 usage_record 聚合） */
    public function usageStats(int $sessionId): array
    {
        $stats = ['calls' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cost' => 0.0, 'failed' => 0];
        try {
            $prototype = ObjectManager::getInstance(AgentUsageRecord::class);
            $rows = clone $prototype;
            $rows = $rows->reset()
                ->where(AgentUsageRecord::schema_fields_SESSION_ID, $sessionId)
                ->limit(10000)
                ->select()->fetchArray();
            if (!is_array($rows)) {
                return $stats;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $stats['calls']++;
                $stats['prompt_tokens'] += (int)($row[AgentUsageRecord::schema_fields_PROMPT_TOKENS] ?? 0);
                $stats['completion_tokens'] += (int)($row[AgentUsageRecord::schema_fields_COMPLETION_TOKENS] ?? 0);
                $stats['total_tokens'] += (int)($row[AgentUsageRecord::schema_fields_TOTAL_TOKENS] ?? 0);
                $stats['cost'] += (float)($row[AgentUsageRecord::schema_fields_COST] ?? 0);
                if (($row[AgentUsageRecord::schema_fields_STATUS] ?? '') === AgentUsageRecord::STATUS_FAILED) {
                    $stats['failed']++;
                }
            }
        } catch (\Throwable) {
        }
        return $stats;
    }

    /**
     * 会话列表条目（侧栏分组 + 色点数据源）。
     * dot: running=在工作(绿) / error=异常(黄) / done=工作完成待确认(蓝) / confirmed=已确认(灰) / ''=无活动
     * $runningTaskSessionIds: 实例会话进行中任务集合（array_flip 形态）
     */
    /**
     * 批量取「汇报类」system 消息时间戳：sid => [created_at,...]。
     * 汇报类 = meta_json 含 "kind":"team_report"（巡检汇报）或 "kind":"dispatch_result"（派单回流）。
     * 会话列表一次 GROUP 级查询供 sessionDigest 计算 unread_reports。
     */
    public function reportMessageTimes(array $sessionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($v) => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentChatMessage::class))->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $ids, 'IN')
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_SYSTEM)
                ->limit(5000)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $meta = (string)($row[AgentChatMessage::schema_fields_META_JSON] ?? '');
                if ($meta === ''
                    || (!str_contains($meta, '"kind":"team_report"') && !str_contains($meta, '"kind":"dispatch_result"'))) {
                    continue;
                }
                $sid = (int)($row[AgentChatMessage::schema_fields_SESSION_ID] ?? 0);
                if ($sid > 0) {
                    $out[$sid][] = (int)($row[AgentChatMessage::schema_fields_CREATED_AT] ?? 0);
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    public function sessionDigest(AgentChatSession $session, array $runningTaskSessionIds = [], array $reportTimes = []): array
    {
        // toModels() 行模型 getId() 恒为 0，主键须取 session_id 字段
        $sid = (int)$session->getData(AgentChatSession::schema_fields_SESSION_ID);
        $meta = $session->getMetadata();
        $actStatus = (string)($meta['activity_status'] ?? '');
        $actAt = (int)($meta['activity_at'] ?? 0);
        $confirmedAt = (int)($meta['confirmed_at'] ?? 0);
        $updatedAt = (int)$session->getData(AgentChatSession::schema_fields_UPDATED_AT);
        $baseAt = $actAt > 0 ? $actAt : $updatedAt;
        $isAgent = (string)$session->getData(AgentChatSession::schema_fields_CHANNEL) === AgentChatSession::CHANNEL_AGENT
            || !empty($meta['instance']);
        $hasTask = $isAgent && isset($runningTaskSessionIds[$sid]);

        $now = time();
        if ($hasTask || ($actStatus === 'running' && $actAt > $now - 300)) {
            $dot = 'running';
        } elseif ($confirmedAt > 0 && $confirmedAt >= $baseAt) {
            $dot = 'confirmed';
        } elseif ($actStatus === 'running' || $actStatus === 'failed' || $actStatus === 'cancelled') {
            // running 但 activity_at 超 300s 未续约 = 疑似中断，同样按异常展示
            $dot = 'error';
        } elseif ($baseAt > 0) {
            $dot = 'done';
        } else {
            $dot = '';
        }

        // 未读汇报数：team_report/dispatch_result 消息晚于 last_report_read_at 的条数
        $lastRead = (int)($meta['last_report_read_at'] ?? 0);
        $unreadReports = 0;
        foreach ((array)($reportTimes[$sid] ?? []) as $ts) {
            if ((int)$ts > $lastRead) {
                $unreadReports++;
            }
        }

        return [
            'session_id' => $sid,
            'title' => (string)$session->getData(AgentChatSession::schema_fields_TITLE),
            'role_id' => (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID),
            'project_id' => (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0),
            'channel' => (string)$session->getData(AgentChatSession::schema_fields_CHANNEL),
            'context_id' => (string)$session->getData(AgentChatSession::schema_fields_CONTEXT_ID),
            'status' => (string)$session->getData(AgentChatSession::schema_fields_STATUS),
            'message_count' => (int)$session->getData(AgentChatSession::schema_fields_MESSAGE_COUNT),
            'updated_at' => $updatedAt,
            'is_instance' => $isAgent,
            'agent_code' => (string)($meta['agent_code'] ?? ''),
            'activity_status' => $actStatus,
            'activity_at' => $actAt,
            'confirmed_at' => $confirmedAt,
            'dot' => $dot,
            'unread_reports' => $unreadReports,
        ];
    }

    /**
     * 实例会话进行中任务集合：instance_session_id ∈ ids 且
     * status ∈ queued/running/awaiting_approval（审批等待仍属在途工作）。
     * @return array<int,true>
     */
    public function runningInstanceSessionIds(array $sessionIds): array
    {
        // 顺带收割孤儿 running 任务（worker 死亡遗留），避免「在工作」点永久点亮
        try {
            ObjectManager::getInstance(TeamDispatchService::class)->reapStaleTasks();
        } catch (\Throwable) {
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds), fn($v) => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            foreach (array_chunk($ids, 200) as $chunk) {
                $rows = clone $prototype;
                $rows = $rows->reset()->clearQuery()
                    ->where(AgentTask::schema_fields_INSTANCE_SESSION_ID, $chunk, 'IN')
                    ->where(AgentTask::schema_fields_STATUS, [
                        AgentTask::STATUS_QUEUED,
                        AgentTask::STATUS_RUNNING,
                        AgentTask::STATUS_AWAITING_APPROVAL,
                    ], 'IN')
                    ->select()
                    ->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $v = (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0);
                    if ($v > 0) {
                        $out[$v] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /**
     * 「看过=确认」：打开会话即确认自身，并级联确认角色后代的可见会话。
     * 运营只看顶层汇报：点开上级 → 手下所有会话视为已确认。
     * 可见集 = 同 context 的 web 会话 + 全部 agent 实例会话（跨 context 共享的数字员工上下文）。
     * 返回被确认的会话数（含自身）。
     */
    public function markSessionViewedCascade(AgentChatSession $session): int
    {
        $sid = (int)$session->getData(AgentChatSession::schema_fields_SESSION_ID);
        if ($sid <= 0) {
            return 0;
        }
        $now = time();
        $confirmed = $this->writeSessionConfirmedAt($session, $now) ? 1 : 0;

        $roleId = (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID);
        if ($roleId <= 0) {
            return $confirmed;
        }
        $descendants = $this->descendantRoleIds($roleId);
        if ($descendants === []) {
            return $confirmed;
        }

        $contextId = (string)$session->getData(AgentChatSession::schema_fields_CONTEXT_ID);
        try {
            $rows = (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->where(AgentChatSession::schema_fields_SESSION_ID, $sid, '!=')
                ->where(AgentChatSession::schema_fields_ROLE_ID, $descendants, 'IN')
                ->select()
                ->fetch()->toModels();
        } catch (\Throwable) {
            return $confirmed;
        }

        foreach ($rows as $s) {
            $sChannel = (string)$s->getData(AgentChatSession::schema_fields_CHANNEL);
            $sContext = (string)$s->getData(AgentChatSession::schema_fields_CONTEXT_ID);
            $visible = $sChannel === AgentChatSession::CHANNEL_AGENT
                || ($sChannel === AgentChatSession::CHANNEL_WEB && $contextId !== '' && $sContext === $contextId);
            if (!$visible) {
                continue;
            }
            if ($this->writeSessionConfirmedAt($s, $now)) {
                $confirmed++;
            }
        }
        return $confirmed;
    }

    /** 角色后代集合（含自身）：沿 parent_role_id 逐层下行 */
    private function descendantRoleIds(int $roleId): array
    {
        try {
            $roles = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->select()->fetch()->toModels();
        } catch (\Throwable) {
            return [$roleId];
        }
        $childrenOf = [];
        foreach ($roles as $r) {
            $rid = (int)$r->getData(AgentRole::schema_fields_ROLE_ID);
            $pid = (int)($r->getData(AgentRole::schema_fields_PARENT_ROLE_ID) ?? 0);
            if ($rid > 0 && $pid > 0) {
                $childrenOf[$pid][] = $rid;
            }
        }
        $out = [$roleId => true];
        $queue = [$roleId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($childrenOf[$cur] ?? [] as $child) {
                if (!isset($out[$child])) {
                    $out[$child] = true;
                    $queue[] = $child;
                }
            }
        }
        return array_keys($out);
    }

    /**
     * 写 confirmed_at：走查询级 UPDATE（不触发 save_before 的 updated_at 刷新），
     * 保持会话列表按最近活动排序稳定。
     * 已确认覆盖最新活动（confirmed_at ≥ activity_at/updated_at）则跳过——
     * 级联确认的常态成本≈0，只有出现新活动的会话才重写。
     */
    private function writeSessionConfirmedAt(AgentChatSession $session, int $at): bool
    {
        try {
            $meta = $session->getMetadata();
            $actAt = (int)($meta['activity_at'] ?? 0);
            $baseAt = $actAt > 0 ? $actAt : (int)$session->getData(AgentChatSession::schema_fields_UPDATED_AT);
            if ((int)($meta['confirmed_at'] ?? 0) >= $baseAt) {
                return false;
            }
            $meta['confirmed_at'] = $at;
            $json = json_encode($meta, JSON_UNESCAPED_UNICODE);
            (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_SESSION_ID, (int)$session->getData(AgentChatSession::schema_fields_SESSION_ID))
                ->update([AgentChatSession::schema_fields_METADATA => $json])
                ->fetch();
            // 同步内存态，避免本请求内后续读取旧值
            $session->setData(AgentChatSession::schema_fields_METADATA, $json);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @提及候选：角色 + 项目（作为知识库）+ 项目内知识条目标题。
     * 返回 [{type,id,label,sub}]
     */
    public function mentionCandidates(int $projectId = 0): array
    {
        $out = [];
        // 角色
        try {
            $roles = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(100)
                ->select()->fetch()->toModels();
            foreach ($roles as $r) {
                $out[] = [
                    'type' => 'role',
                    // toModels() 行模型 getId() 恒为 0，主键须取 role_id 字段
                    'id' => (int)$r->getData(AgentRole::schema_fields_ROLE_ID),
                    'label' => (string)$r->getData(AgentRole::schema_fields_NAME),
                    'sub' => (string)$r->getData(AgentRole::schema_fields_CODE),
                ];
            }
        } catch (\Throwable) {
        }
        // 项目（KB 绑定候选）
        try {
            $q = (clone ObjectManager::getInstance(AgentProject::class))
                ->reset()->clearQuery()
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->order(AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(50)
                ->select()->fetch()->toModels();
            foreach ($q as $p) {
                $out[] = [
                    'type' => 'kb',
                    // toModels() 行模型 getId() 恒为 0，主键须取 project_id 字段
                    'id' => (int)$p->getData(AgentProject::schema_fields_PROJECT_ID),
                    'label' => (string)$p->getData(AgentProject::schema_fields_NAME),
                    'sub' => 'project:' . (string)$p->getData(AgentProject::schema_fields_PROJECT_KEY),
                ];
            }
        } catch (\Throwable) {
        }
        // 项目知识条目（file 型候选：知识标题可点名引用）
        if ($projectId > 0) {
            try {
                $chunks = (clone ObjectManager::getInstance(AgentKnowledgeChunk::class))
                    ->reset()->clearQuery()
                    ->where(AgentKnowledgeChunk::schema_fields_PROJECT_ID, $projectId)
                    ->where(AgentKnowledgeChunk::schema_fields_STATUS, 'active')
                    ->order(AgentKnowledgeChunk::schema_fields_UPDATED_AT, 'DESC')
                    ->limit(50)
                    ->select()->fetch()->toModels();
                foreach ($chunks as $c) {
                    $title = (string)($c->getData(AgentKnowledgeChunk::schema_fields_TITLE) ?? '');
                    if ($title === '') {
                        continue;
                    }
                    $out[] = [
                        'type' => 'file',
                        // toModels() 行模型 getId() 恒为 0，主键须取 chunk_id 字段
                        'id' => (int)$c->getData(AgentKnowledgeChunk::schema_fields_CHUNK_ID),
                        'label' => $title,
                        'sub' => (string)$c->getData(AgentKnowledgeChunk::schema_fields_KIND),
                    ];
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /**
     * @提及候选（分组版，mention-grouped-dispatch §5.1）：
     * groups[] = project(KB) / role(含 children 智能体) / knowledge(文件条目)，
     * 每组独立搜索；candidates 为旧平铺结构（向后兼容）。
     */
    public function mentionCandidateGroups(int $projectId = 0): array
    {
        $flat = $this->mentionCandidates($projectId);
        $groups = [
            ['key' => 'project', 'label' => __('项目'), 'items' => []],
            ['key' => 'role', 'label' => __('角色'), 'items' => []],
            ['key' => 'knowledge', 'label' => __('知识条目'), 'items' => []],
        ];
        $roleItems = [];

        foreach ($flat as $item) {
            $type = (string)($item['type'] ?? '');
            if ($type === 'kb') {
                $groups[0]['items'][] = $item;
            } elseif ($type === 'file') {
                $groups[2]['items'][] = $item;
            } elseif ($type === 'role') {
                $roleItems[(int)($item['id'] ?? 0)] = $item;
            }
        }

        // 角色组：children = 角色下智能体实例（leader + 插件声明）
        if ($roleItems !== []) {
            try {
                $resolver = ObjectManager::getInstance(RoleAgentResolver::class);
                $roleModel = ObjectManager::getInstance(AgentRole::class);
                foreach ($roleItems as $roleId => $item) {
                    $children = [];
                    try {
                        $role = clone $roleModel;
                        $role->clearData()->load($roleId);
                        if ($role->getId()) {
                            $item['agent_code'] = $resolver->leaderAgentCode($role);
                            foreach (array_slice($resolver->agentsOfRole($role), 0, 20) as $agent) {
                                $children[] = [
                                    'type' => 'agent',
                                    'code' => (string)$agent['code'],
                                    'label' => (string)$agent['label'],
                                    'sub' => (string)$agent['source'],
                                    'role_id' => (int)$agent['role_id'],
                                    'is_leader' => !empty($agent['is_leader']),
                                ];
                            }
                        }
                    } catch (\Throwable) {
                    }
                    $item['children'] = $children;
                    $groups[1]['items'][] = $item;
                }
            } catch (\Throwable) {
                foreach ($roleItems as $item) {
                    $item['children'] = [];
                    $groups[1]['items'][] = $item;
                }
            }
        }

        return ['groups' => $groups, 'candidates' => $flat];
    }

    /**
     * @提及树（mention-grouped-dispatch §5.1，参照 OPS /api/team/mention-tree）：
     *
     * projects[] → roles[] → instances[]：项目下全部启用角色 × 角色智能体实例
     *   （实例 = (project_id, role_id, agent_code)；status: idle/busy/offline，
     *    offline=尚无实例会话，首次 @ 时按需创建）；
     * orgs[]：角色层级根（parent_role_id=0）→ 子角色树，节点带 instances
     *   （实例归属 $projectId，0=跟随来源会话项目，由派单时解析）；
     * kb[] / files[]：知识库绑定与知识条目候选（沿用 mentionCandidates 口径）。
     */
    public function mentionTree(int $projectId = 0): array
    {
        // 1) 角色全集（启用）+ 模型缓存（agentsOfRole 需要模型实例）
        $roleRows = [];
        $roleModels = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                ->order(AgentRole::schema_fields_PARENT_ROLE_ID, 'ASC')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0);
                if ($rid <= 0) {
                    continue;
                }
                $roleRows[$rid] = $row;
            }
        } catch (\Throwable) {
        }

        // 2) 各角色智能体清单（跨项目复用，按 role_id 缓存）
        $agentsCache = [];
        $agentsOf = function (int $roleId) use (&$agentsCache, &$roleModels, $roleRows): array {
            if (isset($agentsCache[$roleId])) {
                return $agentsCache[$roleId];
            }
            $out = [];
            try {
                if (!isset($roleModels[$roleId])) {
                    $role = clone ObjectManager::getInstance(AgentRole::class);
                    $role->clearData()->load($roleId);
                    $roleModels[$roleId] = $role->getId() ? $role : null;
                }
                $role = $roleModels[$roleId];
                if ($role instanceof AgentRole) {
                    $out = ObjectManager::getInstance(RoleAgentResolver::class)->agentsOfRole($role);
                }
            } catch (\Throwable) {
            }
            return $agentsCache[$roleId] = $out;
        };

        // 3) 实例会话索引：context_id = agent_instance:{pid}:{rid}:{agent}
        //    → {session_id,status}；running 任务 → busy 会话集合
        $instanceSessions = []; // "pid:rid:agent" => ['session_id'=>int,'status'=>string]
        $busySessions = [];     // session_id => true
        try {
            $sessRows = (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_AGENT)
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->limit(1000)
                ->select()->fetchArray();
            foreach ((array)$sessRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ctx = (string)($row[AgentChatSession::schema_fields_CONTEXT_ID] ?? '');
                if (!str_starts_with($ctx, 'agent_instance:')) {
                    continue;
                }
                $parts = explode(':', substr($ctx, strlen('agent_instance:')));
                if (count($parts) !== 3) {
                    continue;
                }
                $key = $parts[0] . ':' . $parts[1] . ':' . $parts[2];
                $instanceSessions[$key] = [
                    'session_id' => (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0),
                    'status' => 'idle',
                ];
            }
        } catch (\Throwable) {
        }
        try {
            ObjectManager::getInstance(TeamDispatchService::class)->reapStaleTasks();
        } catch (\Throwable) {
        }
        try {
            $taskRows = (clone ObjectManager::getInstance(AgentTask::class))
                ->reset()->clearQuery()
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING)
                ->where(AgentTask::schema_fields_INSTANCE_SESSION_ID, 0, '>')
                ->limit(500)
                ->select()->fetchArray();
            foreach ((array)$taskRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $sid = (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0);
                if ($sid > 0) {
                    $busySessions[$sid] = true;
                }
            }
        } catch (\Throwable) {
        }
        foreach ($instanceSessions as $key => &$inst) {
            if (isset($busySessions[$inst['session_id']])) {
                $inst['status'] = 'busy';
            }
        }
        unset($inst);

        // 4) projects → roles → instances
        $projects = [];
        try {
            $q = (clone ObjectManager::getInstance(AgentProject::class))
                ->reset()->clearQuery()
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->order(AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(30)
                ->select()->fetch()->toModels();
            foreach ($q as $p) {
                if (!$p instanceof AgentProject) {
                    continue;
                }
                // toModels() 行模型 getId() 恒为 0，主键须取 project_id 字段
                $pid = (int)$p->getData(AgentProject::schema_fields_PROJECT_ID);
                $roles = [];
                foreach ($roleRows as $rid => $row) {
                    // 项目作用域过滤（2026-11-26 PM 验收）：角色双轨归属——project_id=0 全局角色
                    // 各项目可见；>0 项目私有角色只挂在所属项目下。此前不过滤导致同一
                    // 测试工程师在全部 7 个项目下重复出现，用户无法分辨该派哪只。
                    $rolePid = (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0);
                    if ($rolePid > 0 && $rolePid !== $pid) {
                        continue;
                    }
                    // 项目内嵌实例需要按本项目 pid 索引：临时切换 projectId 语义由 roleNode 内部 key 完成
                    $node = $this->mentionTreeRoleNode($roleRows, $agentsOf, $instanceSessions, $pid, $rid);
                    if ($node !== null) {
                        $roles[] = $node;
                    }
                }
                $projects[] = [
                    'type' => 'project',
                    'id' => $pid,
                    'label' => (string)$p->getData(AgentProject::schema_fields_NAME),
                    'sub' => (string)$p->getData(AgentProject::schema_fields_PROJECT_KEY),
                    'roles' => $roles,
                ];
            }
        } catch (\Throwable) {
        }

        // 5) orgs：parent_role_id=0 为根，递归挂子角色；实例按 $projectId（0=未绑定项目，状态全 offline）
        $orgScopePid = $projectId;
        $buildOrgNode = function (int $roleId) use (&$buildOrgNode, $roleRows, $agentsOf, $instanceSessions, $orgScopePid): ?array {
            $row = $roleRows[$roleId] ?? null;
            if ($row === null) {
                return null;
            }
            $agents = [];
            foreach (array_slice($agentsOf($roleId), 0, 12) as $agent) {
                $code = (string)$agent['code'];
                $sess = $instanceSessions[$orgScopePid . ':' . $roleId . ':' . $code] ?? null;
                $agents[] = [
                    'type' => 'agent',
                    'code' => $code,
                    'label' => (string)$agent['label'],
                    'sub' => (string)$agent['source'],
                    'role_id' => $roleId,
                    'is_leader' => !empty($agent['is_leader']),
                    'status' => $sess === null ? 'offline' : (string)$sess['status'],
                    'session_id' => $sess === null ? 0 : (int)$sess['session_id'],
                ];
            }
            $children = [];
            foreach ($roleRows as $cid => $crow) {
                if ((int)($crow[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0) === $roleId) {
                    $child = $buildOrgNode($cid);
                    if ($child !== null) {
                        $children[] = $child;
                    }
                }
            }
            return [
                'type' => 'role',
                'id' => $roleId,
                'key' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                'label' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
                'is_org_root' => true,
                'instances' => $agents,
                'children' => $children,
            ];
        };
        $orgs = [];
        foreach ($roleRows as $rid => $row) {
            $pid = (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0);
            // 根 = parent=0 或 parent 指向不存在的角色
            if ($pid === 0 || !isset($roleRows[$pid])) {
                $node = $buildOrgNode($rid);
                if ($node !== null) {
                    $orgs[] = $node;
                }
            }
        }
        // 防御：parent 成环导致根集合为空时，以全部角色为兜底平铺
        if ($orgs === [] && $roleRows !== []) {
            foreach (array_keys($roleRows) as $rid) {
                $node = $this->mentionTreeRoleNode($roleRows, $agentsOf, $instanceSessions, $orgScopePid, $rid);
                if ($node !== null) {
                    $orgs[] = $node;
                }
            }
        }

        // 6) kb / files 候选
        $kb = [];
        $files = [];
        try {
            foreach ($projects as $p) {
                $kb[] = [
                    'type' => 'kb',
                    'id' => (int)$p['id'],
                    'label' => (string)$p['label'],
                    'sub' => 'project:' . (string)$p['sub'],
                ];
            }
        } catch (\Throwable) {
        }
        if ($projectId > 0) {
            try {
                $chunks = (clone ObjectManager::getInstance(AgentKnowledgeChunk::class))
                    ->reset()->clearQuery()
                    ->where(AgentKnowledgeChunk::schema_fields_PROJECT_ID, $projectId)
                    ->where(AgentKnowledgeChunk::schema_fields_STATUS, 'active')
                    ->order(AgentKnowledgeChunk::schema_fields_UPDATED_AT, 'DESC')
                    ->limit(50)
                    ->select()->fetch()->toModels();
                foreach ($chunks as $c) {
                    $title = (string)($c->getData(AgentKnowledgeChunk::schema_fields_TITLE) ?? '');
                    if ($title === '') {
                        continue;
                    }
                    $files[] = [
                        'type' => 'file',
                        'id' => (int)$c->getData(AgentKnowledgeChunk::schema_fields_CHUNK_ID),
                        'label' => $title,
                        'sub' => (string)$c->getData(AgentKnowledgeChunk::schema_fields_KIND),
                    ];
                }
            } catch (\Throwable) {
            }
        }

        // 7) 产出物候选（REQ-076：@产出物把内容注入上下文）
        //    项目会话=该项目产出物；个人会话=全项目最近产出物；统一按更新倒序限 50
        $deliverables = [];
        try {
            $q = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->order(AgentDeliverable::schema_fields_UPDATED_TIME, 'DESC')
                ->limit(50);
            if ($projectId > 0) {
                $q->where(AgentDeliverable::schema_fields_PROJECT_ID, $projectId);
            }
            foreach ($q->select()->fetchArray() as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $did = (int)($row[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0);
                $name = (string)($row[AgentDeliverable::schema_fields_NAME] ?? '');
                if ($did <= 0 || $name === '') {
                    continue;
                }
                $deliverables[] = [
                    'type' => 'deliverable',
                    'id' => $did,
                    'label' => $name,
                    'sub' => trim((string)($row[AgentDeliverable::schema_fields_TYPE] ?? '')
                        . ' · ' . (string)($row[AgentDeliverable::schema_fields_STATUS] ?? ''), ' ·'),
                    'project_id' => (int)($row[AgentDeliverable::schema_fields_PROJECT_ID] ?? 0),
                ];
            }
        } catch (\Throwable) {
        }

        return [
            'projects' => $projects,
            'orgs' => $orgs,
            'kb' => $kb,
            'files' => $files,
            'deliverables' => $deliverables,
        ];
    }

    /**
     * mentionTree 内部：单角色节点（项目维度实例状态）。
     *
     * @param array<int,array> $roleRows
     * @param callable(int):array $agentsOf
     * @param array<string,array{session_id:int,status:string}> $instanceSessions
     */
    private function mentionTreeRoleNode(
        array $roleRows,
        callable $agentsOf,
        array $instanceSessions,
        int $scopeProjectId,
        int $roleId
    ): ?array {
        $row = $roleRows[$roleId] ?? null;
        if ($row === null) {
            return null;
        }
        $agents = [];
        foreach (array_slice($agentsOf($roleId), 0, 12) as $agent) {
            $code = (string)$agent['code'];
            $sess = $instanceSessions[$scopeProjectId . ':' . $roleId . ':' . $code] ?? null;
            $agents[] = [
                'type' => 'agent',
                'code' => $code,
                'label' => (string)$agent['label'],
                'sub' => (string)$agent['source'],
                'role_id' => $roleId,
                'is_leader' => !empty($agent['is_leader']),
                'status' => $sess === null ? 'offline' : (string)$sess['status'],
                'session_id' => $sess === null ? 0 : (int)$sess['session_id'],
            ];
        }
        return [
            'type' => 'role',
            'id' => $roleId,
            'key' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
            'label' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
            'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
            'parent_role_id' => (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0),
            'instances' => $agents,
        ];
    }

    /** 文本 @ 词就近解析候选缓存（角色 + 各角色智能体清单） */
    private ?array $mentionNearestCache = null;

    /**
     * 纯文本 @词 → 最近角色/智能体目标（@名称 就近解析）。
     *
     * 候选 = 全部启用角色（type=role）+ 各角色 agentsOfRole 智能体（type=agent）。
     * 评分：exact=100 / 键以查询词为前缀=80 / 查询词以键为前缀=65 / 包含=50；
     * 阈值 50，查询需 ≥2 字符。同分优先 role（leader 调度语义）→ role_id → code。
     *
     * @return array{type:string,role_id:int,code:string,label:string,score:int}|null
     */
    public function resolveMentionNearest(string $query, int $projectId = 0): ?array
    {
        $q = mb_strtolower(trim($query));
        if (mb_strlen($q) < 2) {
            return null;
        }
        $hits = [];
        foreach ($this->mentionNearestCandidates() as $c) {
            $s = $this->mentionMatchScore($q, $c['keys']);
            if ($s >= 50) {
                $hits[] = $c + ['score' => $s];
            }
        }
        if ($hits === []) {
            return null;
        }
        usort($hits, function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            $ta = $a['type'] === 'role' ? 0 : 1;
            $tb = $b['type'] === 'role' ? 0 : 1;
            if ($ta !== $tb) {
                return $ta <=> $tb;
            }
            if ($a['role_id'] !== $b['role_id']) {
                return $a['role_id'] <=> $b['role_id'];
            }
            return strcmp((string)$a['code'], (string)$b['code']);
        });
        $best = $hits[0];
        return [
            'type' => $best['type'],
            'role_id' => $best['role_id'],
            'code' => $best['code'],
            'label' => $best['label'],
            'score' => $best['score'],
        ];
    }

    /**
     * @return list<array{type:string,role_id:int,code:string,label:string,keys:list<string>}>
     */
    private function mentionNearestCandidates(): array
    {
        if ($this->mentionNearestCache !== null) {
            return $this->mentionNearestCache;
        }
        $out = [];
        $roleRows = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_DISABLED, '!=')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0);
                if ($rid > 0) {
                    $roleRows[$rid] = $row;
                }
            }
        } catch (\Throwable) {
        }
        $resolver = null;
        try {
            $resolver = ObjectManager::getInstance(RoleAgentResolver::class);
        } catch (\Throwable) {
        }
        foreach ($roleRows as $rid => $row) {
            $roleCode = (string)($row[AgentRole::schema_fields_CODE] ?? '');
            $roleName = (string)($row[AgentRole::schema_fields_NAME] ?? '');
            $boundAgent = (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? '');
            $out[] = [
                'type' => 'role',
                'role_id' => $rid,
                'code' => $roleCode,
                'label' => $roleName !== '' ? $roleName : $roleCode,
                'keys' => array_values(array_filter([$roleCode, $roleName, $boundAgent])),
            ];
            if ($resolver === null) {
                continue;
            }
            try {
                $role = clone ObjectManager::getInstance(AgentRole::class);
                $role->clearData()->load($rid);
                if (!$role->getId()) {
                    continue;
                }
                foreach (array_slice($resolver->agentsOfRole($role), 0, 12) as $agent) {
                    $ac = trim((string)($agent['code'] ?? ''));
                    if ($ac === '') {
                        continue;
                    }
                    $al = trim((string)($agent['label'] ?? '')) !== ''
                        ? trim((string)$agent['label'])
                        : $ac;
                    $out[] = [
                        'type' => 'agent',
                        'role_id' => $rid,
                        'code' => $ac,
                        'label' => $roleName !== '' ? $roleName . '·' . $al : $al,
                        'keys' => array_values(array_filter([
                            $ac,
                            $al,
                            $roleName !== '' ? $roleName . $al : '',
                            $roleCode !== '' ? $roleCode . $ac : '',
                        ])),
                    ];
                }
            } catch (\Throwable) {
            }
        }
        return $this->mentionNearestCache = $out;
    }

    /** @param list<string> $keys */
    private function mentionMatchScore(string $q, array $keys): int
    {
        $score = 0;
        foreach ($keys as $key) {
            $k = mb_strtolower(trim((string)$key));
            if ($k === '') {
                continue;
            }
            if ($k === $q) {
                $score = max($score, 100);
                continue;
            }
            if (mb_strlen($q) >= 2 && mb_strlen($k) >= 2) {
                if (mb_strpos($k, $q) === 0) {
                    $score = max($score, 80);
                } elseif (mb_strpos($q, $k) === 0) {
                    $score = max($score, 65);
                } elseif (mb_strpos($k, $q) !== false) {
                    $score = max($score, 50);
                }
            }
        }
        return $score;
    }

    /** 列出项目的工作模式（全局+项目私有） */
    public function workModes(int $projectId): array
    {
        try {
            $wm = ObjectManager::getInstance(WorkModeService::class);
            return array_map(
                static fn($m) => $wm->toArray($m),
                $wm->listModes($projectId)
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function deleteMessagesExcept(AgentChatSession $session, array $keepIds): int
    {
        $deleted = 0;
        try {
            // 注意：RowCollection::toModels() 产出的模型未经 ObjectManager __init，
            // _primary_key 为空，$m->delete() 不会命中行。这里改为收集 ID 后走查询删除。
            $prototype = ObjectManager::getInstance(AgentChatMessage::class);
            $all = clone $prototype;
            $all = $all->reset()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $session->getId())
                ->limit(2000)
                ->select()->fetch()->toModels();
            $deleteIds = [];
            foreach ($all as $m) {
                $id = (int)$m->getData(AgentChatMessage::schema_fields_MESSAGE_ID);
                if ($id > 0 && !in_array($id, $keepIds, true)) {
                    $deleteIds[] = $id;
                }
            }
            foreach (array_chunk($deleteIds, 500) as $chunk) {
                (clone ObjectManager::getInstance(AgentChatMessage::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatMessage::schema_fields_MESSAGE_ID, $chunk, 'IN')
                    ->delete();
                $deleted += count($chunk);
            }
            // 修正消息计数
            $session->setData(AgentChatSession::schema_fields_MESSAGE_COUNT, count($keepIds));
            $session->save();
        } catch (\Throwable $e) {
            error_log('[SessionOpsService::deleteMessagesExcept] ' . $e->getMessage());
        }
        return $deleted;
    }
}
