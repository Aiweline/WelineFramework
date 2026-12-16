<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Observer;

use Weline\AiAcquisition\Service\Care\CareOrchestrator;
use Weline\AiAcquisition\Service\Outreach\OutreachService;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * lead_created → Care 编排器预建 care 会话；自动触达开关开启时
 * OutreachService 再经网站内置邮箱发出首次触达（闸门/幂等/频控全走服务层，默认关）。
 */
class LeadCreatedObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $data = $event->getData();
        $leadId = (int)(is_array($data) ? ($data['lead_id'] ?? 0) : 0);
        if ($leadId <= 0) {
            return;
        }
        try {
            ObjectManager::getInstance(CareOrchestrator::class)->onLeadCreated($leadId);
        } catch (\Throwable $e) {
            w_log_error('[AiAcquisition] LeadCreatedObserver failed: ' . $e->getMessage());
        }
        try {
            $lead = (clone ObjectManager::getInstance(\Weline\AiAcquisition\Model\Lead::class))->load($leadId);
            if ($lead->getId()) {
                ObjectManager::getInstance(OutreachService::class)->touchLead($lead, true);
            }
        } catch (\Throwable $e) {
            w_log_error('[AiAcquisition] LeadCreatedObserver outreach failed: ' . $e->getMessage());
        }
    }
}
