<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Observer;

use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Service\Care\CareOrchestrator;
use Weline\Customer\Model\Customer;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

/**
 * chat_message_created → 客服 AI 席位入站。
 *
 * 闸链：sender_type=customer → customer_service/ai/enabled → 命中线索
 * （guest_email → customer_id 邮箱）→ CareOrchestrator::enqueueInbound('cs_chat')。
 * AI 席位回复由 CareChannelSink 经 detached_turn_done 写回客服会话。
 */
class ChatMessageInboundObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $data = $event->getData();
        if (!is_array($data)) {
            return;
        }
        if ((string)($data['sender_type'] ?? '') !== 'customer') {
            return;
        }
        if ((int)$this->config('customer_service/ai/enabled', 0) !== 1) {
            return;
        }
        $content = trim((string)($data['content'] ?? ''));
        if ($content === '') {
            return;
        }

        try {
            $lead = $this->resolveLead($data);
            if ($lead === null) {
                return;
            }
            ObjectManager::getInstance(CareOrchestrator::class)->enqueueInbound(
                $lead,
                'cs_chat',
                $content,
                [
                    'cs_session_id' => (int)($data['session_id'] ?? 0),
                    'cs_message_id' => (int)($data['message_id'] ?? 0),
                ]
            );
        } catch (\Throwable $e) {
            w_log_error('[AiAcquisition] ChatMessageInboundObserver failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $data
     */
    private function resolveLead(array $data): ?Lead
    {
        $email = strtolower(trim((string)($data['guest_email'] ?? '')));
        if ($email === '') {
            $email = $this->customerEmail((int)($data['customer_id'] ?? 0));
        }
        if ($email === '') {
            return null;
        }
        $lead = clone ObjectManager::getInstance(Lead::class);
        /** @var Lead $lead */
        $lead = $lead->clearData()->reset()
            ->where(Lead::schema_fields_EMAIL, $email)
            ->order(Lead::schema_fields_ID, 'DESC')
            ->find()
            ->fetch();
        return $lead->getId() ? $lead : null;
    }

    private function customerEmail(int $customerId): string
    {
        if ($customerId <= 0 || !class_exists(Customer::class)) {
            return '';
        }
        $customer = clone ObjectManager::getInstance(Customer::class);
        $customer->clearData()->reset()->load($customerId);
        if (!$customer->getId()) {
            return '';
        }
        return strtolower(trim((string)$customer->getData('email')));
    }

    private function config(string $path, mixed $default): mixed
    {
        return ObjectManager::getInstance(ConfigReader::class)
            ->get($path, 'Weline_CustomerService', ConfigReader::area_FRONTEND, $default);
    }
}
