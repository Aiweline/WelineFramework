<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Service\Care;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Service\ChatSessionManager;
use Weline\AiAcquisition\Model\Lead;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Api\MailAccountDirectoryInterface;
use Weline\Mail\Api\MailCompositionInterface;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * Care 渠道投递：turn.done 后按 meta.channel 把回复投递到客户渠道。
 *
 * - email   → MailCompositionInterface::send（复用邮局发送链 + mail_message_sent 事件）
 * - cs_chat → CustomerService ChatService::sendMessage（sender_type=agent 写回客服会话）
 *
 * assistant 消息已在 model.done / AgentEngine 落库——sink 只做渠道投递，不重写账本。
 */
final class CareChannelSink
{
    private const MODULE = 'Weline_AiAcquisition';
    private const MAIL_SOURCE = 'ai_acquisition_lead';

    public function __construct(
        private readonly ?ConfigReader $configReader = null,
    ) {
    }

    private function config(string $path, mixed $default): mixed
    {
        $reader = $this->configReader ?? ObjectManager::getInstance(ConfigReader::class);
        return $reader->get($path, self::MODULE, ConfigReader::area_BACKEND, $default);
    }

    /**
     * detached_turn_done / server 回合完成 的统一投递入口。
     *
     * @param array $meta 回合 meta（lead_id/channel/mail_message_id/cs_session_id...）
     * @return array{delivered:bool,channel?:string,reason?:string}
     */
    public function deliver(int $sessionId, string $output, array $meta): array
    {
        $output = trim($output);
        if ($output === '') {
            // 回合无文本产出（可能只有工具调用）：若有显式待发内容走 meta.outbound
            $output = trim((string)($meta['outbound_text'] ?? ''));
        }
        if ($output === '') {
            return ['delivered' => false, 'reason' => 'empty_output'];
        }
        $channel = (string)($meta['channel'] ?? 'email');
        return match ($channel) {
            'cs_chat' => $this->deliverCsChat($meta, $output),
            'email' => $this->deliverEmail($meta, $output),
            default => ['delivered' => false, 'reason' => 'unknown_channel:' . $channel],
        };
    }

    /** detached_turn_done 事件观察者入口（payload 直传）。 */
    public function onTurnDone(array $event): void
    {
        $meta = is_array($event['meta'] ?? null) ? $event['meta'] : [];
        // 只处理 care 通道的回合
        if ((string)($event['channel'] ?? '') !== 'care') {
            return;
        }
        $this->deliver((int)($event['session_id'] ?? 0), (string)($event['output'] ?? ''), $meta);
    }

    // ---- email ----

    private function deliverEmail(array $meta, string $content): array
    {
        $lead = $this->loadLead((int)($meta['lead_id'] ?? 0));
        $to = $lead !== null ? strtolower(trim((string)$lead->getData(Lead::schema_fields_EMAIL))) : trim((string)($meta['to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['delivered' => false, 'reason' => 'invalid_email'];
        }
        $accountId = $this->resolveOutboundAccountId();
        if ($accountId <= 0) {
            return ['delivered' => false, 'reason' => 'no_mail_account'];
        }
        $company = $lead !== null ? (string)$lead->getData(Lead::schema_fields_COMPANY_NAME) : '';
        $subject = (string)__('回复：%{1}', [$company !== '' ? $company : $to]);
        $leadId = $lead !== null ? (int)$lead->getId() : 0;
        try {
            $result = ObjectManager::getInstance(MailCompositionInterface::class)->send(
                $accountId,
                $to,
                $subject,
                $content,
                self::MAIL_SOURCE,
                $leadId
            );
        } catch (\Throwable $e) {
            return ['delivered' => false, 'reason' => 'send_exception:' . mb_substr($e->getMessage(), 0, 200)];
        }
        if (empty($result['success'])) {
            return ['delivered' => false, 'reason' => (string)($result['message'] ?? 'send_failed')];
        }
        return ['delivered' => true, 'channel' => 'email'];
    }

    private function resolveOutboundAccountId(): int
    {
        $configured = (int)$this->config('ai_acquisition/outreach/mail_account_id', 0);
        if ($configured > 0) {
            return $configured;
        }
        $defaultEmail = trim((string)$this->config('ai_acquisition/outreach/default_account_email', ''));
        if ($defaultEmail === '') {
            return 0;
        }
        return ObjectManager::getInstance(MailAccountDirectoryInterface::class)
            ->activeAccountIdByEmail($defaultEmail);
    }

    // ---- cs_chat ----

    private function deliverCsChat(array $meta, string $content): array
    {
        $csSessionId = (int)($meta['cs_session_id'] ?? 0);
        if ($csSessionId <= 0 || !class_exists(\Weline\CustomerService\Service\ChatService::class)) {
            return ['delivered' => false, 'reason' => 'no_cs_session'];
        }
        try {
            $chat = ObjectManager::getInstance(\Weline\CustomerService\Service\ChatService::class);
            $chat->sendMessage($csSessionId, \Weline\CustomerService\Model\ChatMessage::SENDER_TYPE_AGENT, 0, $content);
            return ['delivered' => true, 'channel' => 'cs_chat'];
        } catch (\Throwable $e) {
            return ['delivered' => false, 'reason' => 'cs_send_failed:' . mb_substr($e->getMessage(), 0, 200)];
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
