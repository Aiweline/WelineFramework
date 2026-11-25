<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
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

    /** 是否需要压缩：消息估算超阈值且条数够 */
    public function needsCompaction(array $messages, string $modelCode): bool
    {
        if (count($messages) < ModelContextService::AUTO_COMPACT_MIN_MESSAGES) {
            return false;
        }
        $ctx = $this->mc()->contextTokens($modelCode);
        $est = $this->mc()->estMessagesTokens($messages);
        return $est > (int)($ctx * ModelContextService::AUTO_COMPACT_RATIO);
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
     *
     * @param list<array<string,mixed>> $oldBatch 待压缩消息（OpenAI 格式升序）
     * @return array{summary:string,covers_until_id:int}|null
     */
    public function summarize(AgentChatSession $session, array $oldBatch, string $modelCode, int $coversUntilId): ?array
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
            . "必须丢弃：寒暄、重复确认、已被后续覆盖的中间态、冗余客套。\n"
            . "输出格式：【需求与目标】/【已完成与决策】/【关键事实】/【未完成事项】四段，总长度控制在 1200 字内。\n\n"
            . "对话历史：\n" . $text;
        try {
            $ai = $this->aiService ?? ObjectManager::getInstance(AiService::class);
            $resp = $ai->generateStructured('', $modelCode, 'agent_compaction', [
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);
            $summary = trim((string)($resp['content'] ?? ''));
            if ($summary === '') {
                return null;
            }
            return ['summary' => $summary, 'covers_until_id' => $coversUntilId];
        } catch (\Throwable) {
            return null;
        }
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
     * @return array{messages:array,compacted:bool,compressed_count:int}
     */
    public function maybeCompact(
        AgentChatSession $session,
        AgentRole $role,
        array $messages,
        array $historyIds,
        int $systemCount,
        string $modelCode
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
        $r = $this->summarize($session, $oldBatch, $modelCode, $coversUntilId);
        if ($r === null) {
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
