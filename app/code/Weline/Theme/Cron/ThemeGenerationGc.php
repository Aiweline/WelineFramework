<?php

declare(strict_types=1);

namespace Weline\Theme\Cron;

use Weline\Cron\CronTaskHostLoadExemptInterface;
use Weline\Framework\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;

/**
 * 主题代次 GC：每天回收一次旧代次（全部主题/范围，只保留当前代次与回滚目标）。
 *
 * - 删除逻辑复用 ThemeUpdateBatchService::gcAllScopes()，永不删当前代次与回滚目标。
 * - 实现 CronTaskHostLoadExemptInterface：高负载 shed 模式下仍执行，
 *   因为旧代次只会越堆越多，清理任务被饿死会拖垮磁盘。
 */
class ThemeGenerationGc implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    public function name(): string
    {
        return 'Weline_Theme::generation_gc';
    }

    public function execute_name(): string
    {
        return self::class . '::execute';
    }

    public function tip(): string
    {
        return '回收旧主题代次（全部主题/范围；只保留上一个版本与本次版本）';
    }

    public function cron_time(): string
    {
        return '0 4 * * *';
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 60;
    }

    public function isHostLoadExempt(): bool
    {
        return true;
    }

    public function execute(): string
    {
        /** @var ThemeUpdateBatchService $service */
        $service = ObjectManager::getInstance(ThemeUpdateBatchService::class);
        // 自动 GC 只删代次目录与行：产物引用扫描很重（遍历 generated/complicate + var/cache），
        // 按 ThemeUpdateBatchService::gc() 的既定口径由手动 `theme:update gc --purge-artifacts` 负责。
        $results = $service->gcAllScopes(purgeArtifacts: false);

        $scopes = 0;
        $skipped = 0;
        $removed = 0;
        $ids = [];
        foreach ($results as $result) {
            if ((string)($result['skipped'] ?? '') !== '') {
                $skipped++;
                continue;
            }
            $scopes++;
            foreach ($result['deleted'] as $batchId) {
                $removed++;
                $ids[] = $batchId;
            }
        }

        return 'theme gc scopes=' . $scopes . ' skipped=' . $skipped . ' removed ' . $removed
            . ($ids !== [] ? ': ' . implode(', ', $ids) : '');
    }
}
