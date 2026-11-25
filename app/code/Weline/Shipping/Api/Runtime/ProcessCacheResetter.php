<?php

declare(strict_types=1);

namespace Weline\Shipping\Api\Runtime;

use Weline\Framework\Runtime\ProcessCacheResetContext;
use Weline\Framework\Runtime\ProcessCacheResetterInterface;
use Weline\Shipping\Service\CarrierCoverageMatchService;
use Weline\Shipping\Service\DestinationService;
use Weline\Shipping\Service\EmbargoService;
use Weline\Shipping\Service\RegionLocalNameResolver;
use Weline\Shipping\Service\WarehouseShippingOriginService;

final class ProcessCacheResetter implements ProcessCacheResetterInterface
{
    public function resetProcessCaches(ProcessCacheResetContext $context): int
    {
        EmbargoService::clearProcessCache();
        DestinationService::clearProcessCache();
        CarrierCoverageMatchService::clearProcessCache();
        WarehouseShippingOriginService::clearProcessCache();
        RegionLocalNameResolver::clearProcessCache();

        // 显式 cache_clear 时连带清掉 shipping 共享 L2（ScopeSharedMemo 的
        // StorefrontScopeHotCache 条目）。写入方若是 CLI 进程，
        // EmbargoService::invalidateSharedCache() 的 pool('shipping')->clear()
        // 落在 FileAdapter 上，够不到 WLS 共享内存——worker 侧必须自己清，
        // 否则新承运商/白名单要等 fresh TTL（600s）才可见。
        // 仅限显式 cache_clear：memory_pressure 软复位不动共享池，避免抖动。
        $cleared = 5;
        if ($context->isExplicitCacheClear()) {
            try {
                \Weline\Framework\Manager\ObjectManager::getInstance(
                    \Weline\Framework\Cache\CacheManager::class
                )->pool('shipping')->clear();
                $cleared++;
            } catch (\Throwable) {
            }
        }

        return $cleared;
    }
    public function diagCounts(): array
    {
        return [];
    }

}
