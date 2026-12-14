<?php

declare(strict_types=1);

namespace Weline\Theme\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Warmup\WarmupTaskRegistry;
use Weline\Theme\Service\ThemeHeadChromeCssPack;
use Weline\Theme\Service\Warmup\HeadCssPackWarmupTask;

/**
 * 把主题的启动预热任务注册进 Warmup 总线。
 */
final class WarmupRegisterTasks implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        try {
            $pack = ObjectManager::getInstance(ThemeHeadChromeCssPack::class);
            WarmupTaskRegistry::add(new HeadCssPackWarmupTask($pack, 'frontend'));
            WarmupTaskRegistry::add(new HeadCssPackWarmupTask($pack, 'backend'));
            $jsPack = ObjectManager::getInstance(\Weline\Theme\Service\ThemeHeadChromeJsPack::class);
            WarmupTaskRegistry::add(new \Weline\Theme\Service\Warmup\HeadJsPackWarmupTask($jsPack, 'frontend'));
            WarmupTaskRegistry::add(new \Weline\Theme\Service\Warmup\HeadJsPackWarmupTask($jsPack, 'backend'));
        } catch (\Throwable) {
            // 注册失败不影响预热命令本身
        }
    }
}
