<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Observer;

use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Service\Care\CareOrchestrator;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Model\MailMessage;

/**
 * mail_inbound → 回绑线索 + 入站编排。
 *
 * - from_email 精确匹配 lead.email 命中才继续；
 * - lead.status contacted → replied（converted/rejected 不覆盖，对齐原 binder 口径）；
 * - 来信 MailMessage 行 source 落 ai_acquisition_lead（台账溯源）；
 * - CareOrchestrator::enqueueInbound(lead, 'email', body, {mail_message_id,remote_id})。
 */
class MailInboundObserver implements ObserverInterface
{
    private const MAIL_SOURCE = 'ai_acquisition_lead';

    public function execute(Event &$event): void
    {
        // 扁平数组载荷：getData() 无参返回整个载荷袋（getData('data') 只在嵌套 'data' 键时有值）。
        $data = $event->getData();
        if (!is_array($data)) {
            return;
        }
        $fromEmail = strtolower(trim((string)($data['from_email'] ?? '')));
        $body = trim((string)($data['body'] ?? ''));
        if ($fromEmail === '' || $body === '') {
            return;
        }

        try {
            $lead = $this->findLeadByEmail($fromEmail);
            if ($lead === null) {
                return;
            }

            // 台账溯源：来信行 source 落业务标识
            $messageId = (int)($data['message_id'] ?? 0);
            if ($messageId > 0) {
                $this->tagMessageSource($messageId);
            }

            // 状态推进：contacted → replied
            if ((string)$lead->getData(Lead::schema_fields_STATUS) === Lead::STATUS_CONTACTED) {
                $lead->setData(Lead::schema_fields_STATUS, Lead::STATUS_REPLIED)->save();
            }

            ObjectManager::getInstance(CareOrchestrator::class)->enqueueInbound(
                $lead,
                'email',
                $body,
                [
                    'mail_message_id' => $messageId,
                    'remote_id' => (string)($data['remote_id'] ?? ''),
                    'subject' => (string)($data['subject'] ?? ''),
                    'mail_account_id' => (int)($data['account_id'] ?? 0),
                ]
            );
        } catch (\Throwable $e) {
            w_log_error('[AiAcquisition] MailInboundObserver failed: ' . $e->getMessage());
        }
    }

    private function findLeadByEmail(string $email): ?Lead
    {
        $lead = clone ObjectManager::getInstance(Lead::class);
        /** @var Lead $lead */
        $lead = $lead->clearData()->reset()
            ->where(Lead::schema_fields_EMAIL, $email)
            ->order(Lead::schema_fields_ID, 'DESC')
            ->find()
            ->fetch();
        return $lead->getId() ? $lead : null;
    }

    private function tagMessageSource(int $messageId): void
    {
        $msg = clone ObjectManager::getInstance(MailMessage::class);
        $msg->clearData()->reset()->load($messageId);
        if (!$msg->getId()) {
            return;
        }
        if ((string)$msg->getData(MailMessage::schema_fields_SOURCE) === self::MAIL_SOURCE) {
            return;
        }
        $msg->setData(MailMessage::schema_fields_SOURCE, self::MAIL_SOURCE)->save();
    }
}
