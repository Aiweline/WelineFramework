<?php

declare(strict_types=1);

namespace Weline\Shipping\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Shipping\Service\EmbargoService;

/**
 * 配送配置写后失效：承运商/覆盖/白名单/航线/费率/档案等模型 save/delete
 * 都会让 ScopeSharedMemo 的 shipping L1+L2 读模型过期（最长 600s fresh TTL）。
 * 本进程先走 EmbargoService::invalidateSharedCache()，再向全部 WLS worker
 * 广播 cache_clear —— 各 worker 的模块 statics（DestinationService 等）
 * 只能由 ModuleProcessCacheResetterRegistry 复位，L2 clear 够不到它们。
 * 广播按进程去重：一次保存/导入写多行只广播一次。
 */
final class ShippingConfigCacheObserver implements ObserverInterface
{
    private static bool $broadcastSent = false;

    /**
     * @param array<string, mixed>|Event $event
     */
    public function execute(Event &$event): void
    {
        EmbargoService::invalidateSharedCache();
        $this->broadcastWorkersOnce();
    }

    private function broadcastWorkersOnce(): void
    {
        if (self::$broadcastSent) {
            return;
        }
        self::$broadcastSent = true;
        try {
            $broadcaster = ObjectManager::getInstance(RuntimeProviderResolver::class)
                ->resolve(RuntimeControlBroadcasterInterface::class);
            if ($broadcaster instanceof RuntimeControlBroadcasterInterface) {
                $broadcaster->cacheClear();
            }
        } catch (\Throwable) {
        }
    }
}
