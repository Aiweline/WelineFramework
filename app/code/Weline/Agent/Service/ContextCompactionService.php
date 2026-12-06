<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Ai\Model\AiModel;
use Weline\Ai\Service\AiService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 上下文压缩服务（P0.2 · 对标 Claude Code auto-compact）
 *
 * 触发：会话估算 tokens 超 ctx×AUTO_COMPACT_RATIO（0.6）且消息数 ≥12。
 * 动作：较早批次消息→当前回合同模型摘要（已拍板决策），落 system 消息
 *       meta kind=context_summary + covers_until_id（幂等锚点）；
 *       后续回合历史查询跳过已覆盖消息、改注摘要块。
 * 硬边界：最近 KEEP_RECENT 条 + 未闭环 tool_call 链永不压缩；
 *         切点只落在 user 或无工具调用 assistant 边界，防工具链断裂。
 */
class ContextCompactionService
{
    public const KIND = 'context_summary';
    /** 最近 N 条永不压缩（与 Claude Code 保留近期工作区同形） */
    public const KEEP_RECENT = 12;

    public function __construct(
        private ?AiService $aiService = null,
        private ?ModelContextService $modelCtx = null,
    ) {
    }

    private function mc(): ModelContextService
    {
        return $this->modelCtx ??= ObjectManager::getInstance(ModelContextService::class);
    }

    /** 会话当前压缩锚点（覆盖到的最后一条消息 id；无=0） */
    public function compactionAnchor(AgentChatSession $session): array
    {
        $proto = ObjectManager::getInstance(AgentChatMessage::class);
        $rows = (clone $proto)->reset()->clearQuery()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, (int)$session->getId())
            ->where(AgentChatMessage::schema_fields_META_JSON, '%' . self::KIND . '%', 'LIKE')
            ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
            ->limit(1)->select()->fetchArray();
        foreach ((array)$rows as $r) {
            $meta = json_decode((string)($r['meta_json'] ?? ''), true);
            if (($meta['kind'] ?? '') !== self::KIND) {
                continue;
            }
            return [
                'covers_until_id' => (int)($meta['covers_until_id'] ?? 0),
                'summary' => (string)($r['content'] ?? ''),
                'message_id' => (int)($r['message_id'] ?? 0),
            ];
        }
        return ['covers_until_id' => 0, 'summary' => '', 'message_id' => 0];
    }

    /** 是否需要压缩：消息估算超阈值且条数够（触发线=比例线与绝对天花取紧，BUG-131） */
    public function needsCompaction(array $messages, string $modelCode): bool
    {
        if (count($messages) < ModelContextService::AUTO_COMPACT_MIN_MESSAGES) {
            return false;
        }
        $ctx = $this->mc()->contextTokens($modelCode);
        $est = $this->mc()->estMessagesTokens($messages);
        $line = min((int)($ctx * ModelContextService::AUTO_COMPACT_RATIO), ModelContextService::AUTO_COMPACT_TOKEN_CEILING);
        return $est > $line;
    }

    /**
     * 安全切点：候选位置前后调整，只落在 role=user 或无 tool_calls 的 assistant 边界；
     * tool 消息/带 tool_calls 的 assistant 不切（防链断裂）。返回切点索引（[0,cut) 压缩）。
     *
     * @param list<array<string,mixed>> $history OpenAI 格式历史（按时间升序）
     */
    public function safeCutPoint(array $history, int $candidate): int
    {
        $n = count($history);
        $candidate = max(1, min($candidate, $n - 1));
        for ($i = $candidate; $i < $n; $i++) {
            $m = $history[$i];
            $role = (string)($m['role'] ?? '');
            $hasToolCalls = !empty($m['tool_calls']);
            if ($role === 'user' || ($role === 'assistant' && !$hasToolCalls)) {
                return $i;
            }
        }
        return $n - 1;
    }

    /**
     * 执行压缩（同步一次 LLM 摘要调用）。失败返回 null（不阻断回合——宁可超载一次也不丢上下文）。
     * BUG-347（2026-12-03 R219）：失败病因经 $errorOut 回填——compact_failed 事件
     * payload 必须带 error 键，否则超时/空响应/适配器异常在数据面不可分
     * （sess2734 首例实证：只能去 error_log 考古才知道是 180s 超时）。
     *
     * @param list<array<string,mixed>> $oldBatch 待压缩消息（OpenAI 格式升序）
     * @return array{summary:string,covers_until_id:int}|null
     */
    public function summarize(AgentChatSession $session, array $oldBatch, string $modelCode, int $coversUntilId, ?string &$errorOut = null): ?array
    {
        $text = '';
        foreach ($oldBatch as $m) {
            $role = strtoupper((string)($m['role'] ?? '?'));
            $content = is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '', JSON_UNESCAPED_UNICODE);
            $text .= "[{$role}] " . mb_substr((string)$content, 0, 1500) . "\n\n";
            if (mb_strlen($text) > 48000) {
                $text = mb_substr($text, 0, 48000) . "\n…（批次过长截断）";
                break;
            }
        }
        $prompt = "你是上下文压缩器。把以下对话历史压缩成一份结构化摘要，供后续回合替代原消息使用。\n"
            . "必须保留：①用户原始需求 verbatim（逐字）；②已做决策及原因；③关键事实/数据/文件路径/名称；④未完成事项与下一步；⑤用户偏好与约束。\n"
            // BUG-319（2026-12-03 R196）：分段读取锚点必须随路径保留——原 prompt 只教
            // 保留「文件路径」，压缩后模型丢失了「读到第几字节/是否已读完」的进度
            // 状态，只能 offset=0 从头重读。node_run#347 实证死亡螺旋：config.json
            // 被头部复读 9 次、escalating limit 从不翻页，51 calls/30 迭代撞顶全灭。
            // 锚点语义=路径+已读字节范围+EOF 态，续读从 next_offset 继续而非重读。
            . "⑥分段读取进度锚点（硬）：凡对话中出现 filesystem.read 的分段读取（含 offset/next_offset/eof 信号），必须逐文件保留『路径+已读到的字节位置+是否已到文件尾（eof）』，"
            . "格式如「config.json 已读 0-24000/24000 字节（已读完）」——后续回合据此从 next_offset 续读，绝不允许压缩后从头重读。\n"
            . "必须丢弃：寒暄、重复确认、已被后续覆盖的中间态、冗余客套。\n"
            . "输出格式：【需求与目标】/【已完成与决策】/【关键事实】/【文件读取进度】/【未完成事项】五段，总长度控制在 1400 字内（无分段读取时【文件读取进度】段可省略）。\n\n"
            . "对话历史：\n" . $text;
        // BUG-374（2026-12-04 R267 立法）：压缩摘要不再押注会话原模型一个位置——
        // run#143 n5 实证连锁死局：grok-4.7 免费配额耗尽(429)→压缩摘要 3 连失败
        // →上下文永不压缩→复读死亡螺旋烧穿 iteration-cap→发布节点全灭。
        // 压缩链是回合的生命线，必须与回合 failover 同族韧性：原模型失败后按
        // failover_model_codes 链降级（熔断跳过、active/is_active 校验），
        // failover-eligible 失败记 breaker（粘性故障跨回合记忆，下回合零探测跳过）。
        $ai = $this->aiService ?? ObjectManager::getInstance(AiService::class);
        $errors = [];
        foreach ($this->summaryModelChain($modelCode) as $candidate) {
            try {
                // 场景必须是已登记适配器（实证 2026-11-30：'agent_compaction' 从未登记，
                // generateStructured 恒抛「场景适配器不存在」→ catch 静默 null——锚点压缩
                // 自上线从未成功过一次）。与 SessionOpsService 工作路径同构：generate+scenario='agent'。
                $resp = $ai->generate('', $candidate, 'agent', null, [
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ], null, true);
                $summary = trim(is_string($resp) ? $resp : (string)($resp['content'] ?? ''));
                if ($summary === '') {
                    $errors[] = $candidate . ': empty_summary';
                    continue;
                }
                if ($candidate !== trim($modelCode)) {
                    // 降级成功留痕：压缩链 failover 与回合 failover 同族可挖矿
                    try {
                        AgentEventBus::dispatch('context.compact_model_failover', [
                            'session_id' => (int)$session->getId(),
                            'from' => trim($modelCode),
                            'to' => $candidate,
                            'summary' => '压缩摘要降级 ' . trim($modelCode) . ' → ' . $candidate,
                        ], [
                            'session_id' => (int)$session->getId(),
                        ]);
                    } catch (\Throwable) {
                    }
                }
                return ['summary' => $summary, 'covers_until_id' => $coversUntilId];
            } catch (\Throwable $e) {
                // 失败病因必须留痕——静默 null 曾让「场景未登记」存活数月不可见。
                error_log('[ContextCompactionService::summarize] ' . $candidate . ' ' . $e->getMessage());
                $errors[] = $candidate . ': ' . mb_substr($e->getMessage(), 0, 160);
                if (ModelFailoverClassifier::isFailoverEligible($e)) {
                    try {
                        ObjectManager::getInstance(ModelBreakerService::class)->recordFailure($candidate, $e->getMessage());
                    } catch (\Throwable) {
                    }
                }
            }
        }
        $errorOut = mb_substr(implode(' | ', $errors), 0, 300);
        return null;
    }

    /**
     * 压缩摘要候选链：原模型 + failover_model_codes（熔断跳过、active+is_active 校验）。
     * 与 AgentEngine::resolveFailoverModelCode 同族口径，但逐跳生成而非只给下一跳。
     *
     * @return list<string>
     */
    private function summaryModelChain(string $modelCode): array
    {
        $primary = trim($modelCode);
        $chain = $primary !== '' ? [$primary] : [];
        $codes = [];
        try {
            $config = \Weline\Framework\App\Env::module_env('Weline_Agent');
            if (is_array($config) && is_array($config['failover_model_codes'] ?? null)) {
                $codes = array_values(array_filter(array_map('strval', $config['failover_model_codes'])));
            }
        } catch (\Throwable) {
        }
        if ($codes === []) {
            $codes = ['auto/free'];
        }
        try {
            $breaker = ObjectManager::getInstance(ModelBreakerService::class);
            foreach ($codes as $candidate) {
                $candidate = trim((string)$candidate);
                if ($candidate === '' || in_array($candidate, $chain, true)) {
                    continue;
                }
                if ($breaker->isBroken($candidate)) {
                    continue;
                }
                $hit = (clone ObjectManager::getInstance(AiModel::class))->reset()->clearQuery()
                    ->where(AiModel::schema_fields_MODEL_CODE, $candidate)
                    ->where(AiModel::schema_fields_STATUS, AiModel::STATUS_ACTIVE)
                    ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                    ->find()->fetch();
                if (!$hit || (int)$hit->getId() <= 0) {
                    continue;
                }
                $chain[] = $candidate;
            }
        } catch (\Throwable) {
        }
        return $chain;
    }

    /** 持久化压缩块（system 消息 kind=context_summary） */
    public function persistSummary(AgentChatSession $session, string $summary, int $coversUntilId): void
    {
        $csm = ObjectManager::getInstance(ChatSessionManager::class);
        $csm->addMessage(
            $session,
            AgentChatMessage::ROLE_SYSTEM,
            "【上下文已压缩】以下为早期对话的摘要（原消息已被压缩替代）：\n\n" . $summary,
            [],
            '',
            '',
            ['meta_json' => ['kind' => self::KIND, 'covers_until_id' => $coversUntilId]]
        );
    }

    /**
     * 回合级压缩入口：ContextBuilder 组装后调用。
     *
     * @param array $messages 已组装消息（含 system 前缀+历史）
     * @param list<int> $historyIds 与历史段对应的消息 id（用于锚点；长度=历史段长度）
     * @param int $systemCount 前缀 system 消息数（不参与压缩）
     * @param callable|null $preNotify 压缩确定发生（全部守卫通过）后、summarize
     *        同步 LLM 调用前的前置通知（BUG-133：10-30s 静默期用户须知）
     * @return array{messages:array,compacted:bool,compressed_count:int}
     */
    public function maybeCompact(
        AgentChatSession $session,
        AgentRole $role,
        array $messages,
        array $historyIds,
        int $systemCount,
        string $modelCode,
        ?callable $preNotify = null
    ): array {
        $noop = ['messages' => $messages, 'compacted' => false, 'compressed_count' => 0];
        if (!$this->needsCompaction($messages, $modelCode)) {
            return $noop;
        }
        $history = array_slice($messages, $systemCount);
        $n = count($history);
        if ($n <= self::KEEP_RECENT + 2) {
            return $noop;
        }
        $cut = $this->safeCutPoint($history, $n - self::KEEP_RECENT);
        if ($cut < 2) {
            return $noop;
        }
        $oldBatch = array_slice($history, 0, $cut);
        $coversUntilId = (int)($historyIds[$cut - 1] ?? 0);
        if ($coversUntilId <= 0) {
            return $noop;
        }
        // 幂等：已压缩到该锚点之外才再压
        $anchor = $this->compactionAnchor($session);
        if ($coversUntilId <= (int)$anchor['covers_until_id']) {
            return $noop;
        }
        // BUG-133：压缩摘要是一次同步 LLM 调用（10-30s）——前置事件让用户
        // 在静默期知道「正在压缩早期上下文」而不是以为回合卡死。触发点必须在
        // 全部守卫（条数/切点/锚点幂等）通过之后、summarize 之前——此时压缩
        // 确定会发生，前置通知零误报。
        if ($preNotify !== null) {
            try {
                $preNotify('context_compacting', ['compressed' => $cut]);
            } catch (\Throwable) {
            }
        }
        $sumError = null;
        $r = $this->summarize($session, $oldBatch, $modelCode, $coversUntilId, $sumError);
        if ($r === null) {
            // BUG-110（2026-11-30）：越线但摘要失败的静默 noop 必须可观测——
            // 此前压缩链死了无任何痕迹（监控页/事件总线零信号），
            // 与 context.compress 成功事件互补成完整账本。
            try {
                AgentEventBus::dispatch('context.compact_failed', [
                    'session_id' => (int)$session->getId(),
                    'model' => $modelCode,
                    'covered' => $coversUntilId,
                    'summary' => '上下文压缩越线但摘要生成失败',
                    // BUG-347：失败病因入键——超时/空响应/适配器异常从此数据面直读
                    'error' => (string)($sumError ?? 'unknown'),
                ], [
                    'session_id' => (int)$session->getId(),
                    'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                    'project_id' => (int)$session->getData(AgentChatSession::schema_fields_PROJECT_ID),
                ]);
            } catch (\Throwable) {
            }
            return $noop;
        }
        try {
            $this->persistSummary($session, $r['summary'], $coversUntilId);
        } catch (\Throwable) {
        }
        // 重组：system 前缀 + 摘要 system 行 + 最近段
        $newMessages = array_slice($messages, 0, $systemCount);
        $newMessages[] = [
            'role' => 'system',
            'content' => "【压缩记忆】早期对话摘要：\n" . $r['summary'],
        ];
        foreach (array_slice($history, $cut) as $m) {
            $newMessages[] = $m;
        }
        return ['messages' => $newMessages, 'compacted' => true, 'compressed_count' => $cut];
    }
}
