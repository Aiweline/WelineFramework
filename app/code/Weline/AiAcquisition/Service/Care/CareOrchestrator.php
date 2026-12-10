<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Service\Care;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\Detached\DetachedTurnQueue;
use Weline\Agent\Service\SkillPackageManager;
use Weline\Agent\Service\AgentRuntimeService;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * Care 编排器：入站消息 → care 会话 user 消息 → 频控 → 回合。
 *
 * run_mode=server：同步走 AgentRuntimeService::runTurn（回合完成后由
 *   CareChannelSink 经 Weline_Agent::chat_turn_done 或内部调用投递）。
 * run_mode=detached（默认）：入 DetachedTurnQueue(channel=care)，worker
 *   经 work.request 帧认领执行，turn.done 帧派 detached_turn_done 事件。
 *
 * 频控口径迁自 AutoReplyEngine：cooldown/daily_limit/max_rounds，
 * 数据源换 weline_agent_chat_message（direction 按 role 推断：assistant=out、user=in）。
 */
final class CareOrchestrator
{
    private const MODULE = 'Weline_AiAcquisition';
    private const TURN_CHANNEL = 'care';
    private const CONTEXT_MESSAGES = 20;
    /** AI 出站回合上限（未成交停发） */
    private const DEFAULT_MAX_ROUNDS = 3;

    public function __construct(
        private readonly ?CareSessionService $sessions = null,
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?DetachedTurnQueue $turnQueue = null,
        private readonly ?ConfigReader $configReader = null,
    ) {
    }

    private function sessions(): CareSessionService
    {
        return $this->sessions ?? ObjectManager::getInstance(CareSessionService::class);
    }

    private function sessionManager(): ChatSessionManager
    {
        return $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
    }

    private function turnQueue(): DetachedTurnQueue
    {
        return $this->turnQueue ?? ObjectManager::getInstance(DetachedTurnQueue::class);
    }

    private function config(string $path, mixed $default): mixed
    {
        $reader = $this->configReader ?? ObjectManager::getInstance(ConfigReader::class);
        return $reader->get($path, self::MODULE, ConfigReader::area_BACKEND, $default);
    }

    public function runMode(): string
    {
        $mode = strtolower(trim((string)$this->config('ai_acquisition/agent/run_mode', 'detached')));
        return in_array($mode, ['detached', 'server'], true) ? $mode : 'detached';
    }

    /** lead_created 事件：预建会话（不发信）。 */
    public function onLeadCreated(int $leadId): void
    {
        $lead = $this->loadLead($leadId);
        if ($lead !== null) {
            $this->sessions()->ensureSession($lead);
        }
    }

    /**
     * 入站消息编排（事件总入口）。
     *
     * @param Lead   $lead      命中的线索
     * @param string $channel   来源渠道：email|cs_chat
     * @param string $content   客户消息原文
     * @param array  $inbound   元数据 {mail_message_id|cs_session_id|cs_message_id,...}
     * @return array{skipped?:string,queued?:bool,session_id?:int,turn_id?:string,replied?:string}
     */
    public function enqueueInbound(Lead $lead, string $channel, string $content, array $inbound = []): array
    {
        if ((int)$this->config('ai_acquisition/care/enabled', 0) !== 1) {
            return ['skipped' => 'care_disabled'];
        }
        if ((int)$lead->getData(Lead::schema_fields_AI_AUTO_REPLY) !== 1) {
            return ['skipped' => 'lead_auto_reply_off'];
        }
        $content = trim($content);
        if ($content === '') {
            return ['skipped' => 'empty_content'];
        }
        $status = (string)$lead->getData(Lead::schema_fields_STATUS);
        if (!in_array($status, [Lead::STATUS_CONTACTED, Lead::STATUS_REPLIED, Lead::STATUS_NEW, Lead::STATUS_QUALIFIED], true)) {
            return ['skipped' => 'status_not_eligible'];
        }

        $session = $this->sessions()->ensureSession($lead);
        if ($session === null) {
            return ['skipped' => 'no_role'];
        }
        $sessionId = (int)$session->getId();

        // 频控（数据源=会话消息）
        $gate = $this->rateGate($sessionId, $lead);
        if ($gate !== null) {
            return $gate;
        }

        // 账本权威：服务端先落 user 消息
        $this->sessionManager()->addMessage(
            $session,
            AgentChatMessage::ROLE_USER,
            $content,
            [],
            '',
            '',
            ['meta_json' => ['inbound' => true, 'channel' => $channel] + $inbound]
        );

        // lead 状态推进：new/qualified → contacted 方向已由人工外联驱动；replied 由 mail_inbound 的 binder 推进，这里不重复

        if ($this->runMode() === 'server') {
            return $this->runServerTurn($session, $content, $lead, $inbound);
        }
        return $this->queueDetachedTurn($session, $lead, $channel, $inbound);
    }

    /**
     * server 模式：同步走 AgentRuntimeService::runTurn。
     * runTurn 内部会再写 user 消息（prompt）——为不重复，prompt 传「请回复上一条客户消息」
     * 引导语，真正的客户原文已由上面 addMessage 落库。
     */
    private function runServerTurn(AgentChatSession $session, string $content, Lead $lead, array $inbound): array
    {
        try {
            $result = ObjectManager::getInstance(AgentRuntimeService::class)->runTurn([
                'session_id' => (int)$session->getId(),
                'prompt' => (string)__('请回复上一条客户消息（不报价、不提 MOQ/交期/库存）。客户原文已入会话账本。'),
                'unattended' => true,
                'channel' => CareSessionService::CHANNEL,
            ]);
            $output = is_array($result) ? (string)($result['content'] ?? $result['output'] ?? '') : '';
            ObjectManager::getInstance(CareChannelSink::class)->deliver(
                (int)$session->getId(),
                $output,
                ['lead_id' => (int)$lead->getId()] + $inbound
            );
            return ['replied' => mb_substr($output, 0, 200), 'session_id' => (int)$session->getId()];
        } catch (\Throwable $e) {
            return ['skipped' => 'server_turn_failed', 'reason' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * detached 模式：回合入队，worker 经 work.request 认领。
     * context 快照此刻生成（回合执行很快，快照过期风险低；断线重领时
     * worker 侧仍持有自身 messages 滚动，服务端账本为准）。
     */
    private function queueDetachedTurn(AgentChatSession $session, Lead $lead, string $channel, array $inbound): array
    {
        $sessionId = (int)$session->getId();
        // 防重入队：该会话已有 pending 回合时不重复排队（多条入站合入下一条回合）
        if ($this->turnQueue()->pendingCountForSession($sessionId) > 0) {
            return ['queued' => false, 'skipped' => 'turn_already_pending', 'session_id' => $sessionId];
        }
        $context = $this->buildContext($session, $lead);
        $turn = $this->turnQueue()->enqueue(
            $sessionId,
            self::TURN_CHANNEL,
            'care-' . $sessionId . '-' . bin2hex(random_bytes(4)),
            $context,
            ['lead_id' => (int)$lead->getId(), 'channel' => $channel] + $inbound
        );
        return ['queued' => true, 'session_id' => $sessionId, 'turn_id' => (string)$turn->getData(\Weline\Agent\Model\AgentDetachedTurn::schema_fields_TURN_ID)];
    }

    /**
     * 回合上下文快照：system_prompt（角色）+ tools（广告面）+ messages（近 N 条）。
     *
     * @return array{system_prompt:string,tools:array,messages:array,role_code:string}
     */
    public function buildContext(AgentChatSession $session, Lead $lead): array
    {
        $role = $session->getRole();
        $systemPrompt = $role ? (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_SYSTEM_PROMPT) : '';
        $leadContext = $this->leadContextBlock($lead);
        if ($leadContext !== '') {
            $systemPrompt = trim($systemPrompt) . "\n\n【线索上下文】\n" . $leadContext;
        }
        $tools = [];
        if ($role) {
            try {
                $tools = ObjectManager::getInstance(SkillPackageManager::class)->getToolsForRole($role);
            } catch (\Throwable) {
                $tools = [];
            }
        }
        return [
            'system_prompt' => $systemPrompt,
            'tools' => $tools,
            'messages' => $this->recentMessages((int)$session->getId()),
            'role_code' => $role ? (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE) : '',
        ];
    }

    private function leadContextBlock(Lead $lead): string
    {
        $lines = [
            '公司：' . (string)$lead->getData(Lead::schema_fields_COMPANY_NAME),
            '国家：' . (string)$lead->getData(Lead::schema_fields_COUNTRY_NAME),
            '联系人：' . (string)$lead->getData(Lead::schema_fields_CONTACT_NAME),
            '邮箱：' . (string)$lead->getData(Lead::schema_fields_EMAIL),
            '线索类型：' . (string)$lead->getData(Lead::schema_fields_LEAD_TYPE),
            '来源证据：' . mb_substr((string)$lead->getData(Lead::schema_fields_SOURCE_EXCERPT), 0, 500),
        ];
        return implode("\n", $lines);
    }

    /** @return list<array> 近 N 条会话消息（OpenAI 形态） */
    private function recentMessages(int $sessionId): array
    {
        try {
            $m = clone ObjectManager::getInstance(AgentChatMessage::class);
            $rows = $m->clearData()->reset()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(self::CONTEXT_MESSAGES)
                ->select()
                ->fetchArray();
            $out = [];
            foreach (array_reverse(is_array($rows) ? $rows : []) as $row) {
                $role = (string)($row[AgentChatMessage::schema_fields_ROLE] ?? '');
                if (!in_array($role, ['user', 'assistant', 'tool', 'system'], true)) {
                    continue;
                }
                $msg = ['role' => $role, 'content' => (string)($row[AgentChatMessage::schema_fields_CONTENT] ?? '')];
                $tc = $row[AgentChatMessage::schema_fields_TOOL_CALLS] ?? null;
                if (is_string($tc) && $tc !== '') {
                    $decoded = json_decode($tc, true);
                    if (is_array($decoded)) {
                        $msg['tool_calls'] = $decoded;
                    }
                }
                if ($role === 'tool') {
                    $msg['tool_call_id'] = (string)($row[AgentChatMessage::schema_fields_TOOL_CALL_ID] ?? '');
                }
                $out[] = $msg;
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    // ---- 频控（迁自 AutoReplyEngine，数据源换会话消息表） ----

    /** @return array{skipped:string}|null */
    private function rateGate(int $sessionId, Lead $lead): ?array
    {
        return self::rateGateDecision(
            $this->countAssistantMessages($sessionId),
            (string)$lead->getData(Lead::schema_fields_STATUS),
            $this->lastAssistantAt($sessionId),
            $this->countAssistantToday(),
            [
                'max_rounds' => (int)$this->config('ai_acquisition/care/max_rounds', self::DEFAULT_MAX_ROUNDS),
                'cooldown_days' => (int)$this->config('ai_acquisition/care/cooldown_days', 0),
                'daily_limit' => max(1, (int)$this->config('ai_acquisition/care/daily_limit', 50)),
            ],
            time()
        );
    }

    /**
     * 频控判定（纯逻辑）：max_rounds → cooldown → daily_limit。
     *
     * @param int $aiRounds        该会话 AI 回复累计条数
     * @param string $leadStatus   线索当前状态
     * @param int $lastAt          该会话最近一条 AI 回复时间戳（0=从未回复）
     * @param int $assistantToday  全局当日 AI 回复数
     * @param array{max_rounds:int,cooldown_days:int,daily_limit:int} $limits
     * @return array{skipped:string}|null
     */
    public static function rateGateDecision(
        int $aiRounds,
        string $leadStatus,
        int $lastAt,
        int $assistantToday,
        array $limits,
        int $now
    ): ?array {
        if ($aiRounds >= max(1, (int)($limits['max_rounds'] ?? self::DEFAULT_MAX_ROUNDS))
            && $leadStatus !== Lead::STATUS_CONVERTED) {
            return ['skipped' => 'max_rounds'];
        }

        $cooldownDays = max(0, (int)($limits['cooldown_days'] ?? 0));
        if ($cooldownDays > 0 && $lastAt > 0 && ($now - $lastAt) < $cooldownDays * 86400) {
            return ['skipped' => 'cooldown'];
        }

        if ($assistantToday >= max(1, (int)($limits['daily_limit'] ?? 50))) {
            return ['skipped' => 'daily_limit'];
        }
        return null;
    }

    private function countAssistantMessages(int $sessionId): int
    {
        try {
            $m = clone ObjectManager::getInstance(AgentChatMessage::class);
            $rows = $m->clearData()->reset()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_ASSISTANT)
                ->select()
                ->fetchArray();
            // 只数实质回复（非 tool_request 记账行）
            $n = 0;
            foreach (is_array($rows) ? $rows : [] as $row) {
                $meta = $row[AgentChatMessage::schema_fields_META_JSON] ?? null;
                $metaArr = is_string($meta) ? (json_decode($meta, true) ?: []) : (is_array($meta) ? $meta : []);
                if (empty($metaArr['tool_request'])) {
                    $n++;
                }
            }
            return $n;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function lastAssistantAt(int $sessionId): int
    {
        try {
            $m = clone ObjectManager::getInstance(AgentChatMessage::class);
            $rows = $m->clearData()->reset()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_ASSISTANT)
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                ->limit(1)
                ->select()
                ->fetchArray();
            return (int)(($rows[0] ?? [])[AgentChatMessage::schema_fields_CREATED_AT] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function countAssistantToday(): int
    {
        try {
            $start = strtotime(date('Y-m-d 00:00:00'));
            $m = clone ObjectManager::getInstance(AgentChatMessage::class);
            $rows = $m->clearData()->reset()
                ->where(AgentChatMessage::schema_fields_ROLE, AgentChatMessage::ROLE_ASSISTANT)
                ->where(AgentChatMessage::schema_fields_CREATED_AT, $start, '>=')
                ->select()
                ->fetchArray();
            return is_array($rows) ? count($rows) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function loadLead(int $leadId): ?Lead
    {
        if ($leadId <= 0) {
            return null;
        }
        $lead = (clone ObjectManager::getInstance(Lead::class))->load($leadId);
        return $lead->getId() ? $lead : null;
    }
}
