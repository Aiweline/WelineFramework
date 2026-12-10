<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Observer;

use Weline\AiAcquisition\Service\Care\CareChannelSink;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * detached_turn_done → CareChannelSink（只处理 channel=care 的回合）。
 */
class DetachedTurnDoneObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $data = $event->getData();
        if (!is_array($data)) {
            return;
        }
        try {
            ObjectManager::getInstance(CareChannelSink::class)->onTurnDone($data);
        } catch (\Throwable $e) {
            w_log_error('[AiAcquisition] DetachedTurnDoneObserver failed: ' . $e->getMessage());
        }
    }
}
