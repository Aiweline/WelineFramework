<?php

declare(strict_types=1);

namespace Weline\Product\Api\Runtime;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ProcessCacheResetContext;
use Weline\Framework\Runtime\ProcessCacheResetterInterface;
use Weline\Product\Service\ProductSearchProjectionService;
use Weline\Product\Service\StorefrontEavLabelResolver;
use Weline\Product\Service\StorefrontProductDetailProjector;
use Weline\Product\Service\StorefrontProductMediaUrlResolver;

/**
 * Product process-cache reset + MemDiag counters (no Framework FQCN soft-pull).
 */
final class ProcessCacheResetter implements ProcessCacheResetterInterface
{
    public function resetProcessCaches(ProcessCacheResetContext $context): int
    {
        if ($context->isSoftContent()) {
            StorefrontProductMediaUrlResolver::clearProcessReferenceCache();

            return 1;
        }

        if (!$context->allowsRegistryClear() && !$context->isExplicitCacheClear()) {
            return 0;
        }

        $cleared = 0;
        ProductSearchProjectionService::clearProcessSnapshotCache();
        $cleared++;
        StorefrontProductMediaUrlResolver::clearProcessReferenceCache();
        $cleared++;

        // 显式 cache_clear 时连带清掉 product 共享 L2（StorefrontScopeHotCache 的
        // catalog_offers 等条目）。写入方若是 CLI 进程，pool('product')->clear()
        // 落在 FileAdapter 上，够不到 WLS 共享内存——worker 侧必须自己清，
        // 否则新发布商品/改价要等 fresh TTL（300s）+ stale（1800s）才上架。
        // 仅限显式 cache_clear：memory_pressure 软复位不动共享池，避免抖动。
        if ($context->isExplicitCacheClear()) {
            try {
                ObjectManager::getInstance(\Weline\Framework\Cache\CacheManager::class)
                    ->pool('product')->clear();
                $cleared++;
            } catch (\Throwable) {
            }
        }

        try {
            $projector = ObjectManager::getInstance(StorefrontProductDetailProjector::class);
            if ($projector instanceof StorefrontProductDetailProjector) {
                $projector->clearProcessDiagCaches();
                $cleared++;
            }
        } catch (\Throwable) {
        }

        try {
            $eav = ObjectManager::getInstance(StorefrontEavLabelResolver::class);
            if ($eav instanceof StorefrontEavLabelResolver) {
                $eav->clearProcessDiagCaches();
                $cleared++;
            }
        } catch (\Throwable) {
        }

        return $cleared;
    }

    public function diagCounts(): array
    {
        $out = [
            'projection_snapshot_keys' => ProductSearchProjectionService::processSnapshotCacheCount(),
            'media_ref_cache' => StorefrontProductMediaUrlResolver::processReferenceCacheCount(),
        ];

        try {
            $projector = ObjectManager::getInstance(StorefrontProductDetailProjector::class);
            if ($projector instanceof StorefrontProductDetailProjector) {
                $out += $projector->diagProcessCacheCounts();
            }
        } catch (\Throwable) {
        }

        try {
            $eav = ObjectManager::getInstance(StorefrontEavLabelResolver::class);
            if ($eav instanceof StorefrontEavLabelResolver) {
                $out += $eav->diagProcessCacheCounts();
            }
        } catch (\Throwable) {
        }

        return $out;
    }
}
