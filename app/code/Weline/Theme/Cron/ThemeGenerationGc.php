<?php

declare(strict_types=1);

namespace Weline\Theme\Cron;

use Weline\Cron\CronTaskHostLoadExemptInterface;
use Weline\Framework\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;

/**
 * 主题代次 GC：每天回收一次旧代次（保留最近 2 个）。
 *
 * - 删除逻辑复用 ThemeUpdateBatchService::gc()，永不删当前代次与回滚目标。
 * - 实现 CronTaskHostLoadExemptInterface：高负载 shed 模式下仍执行，
 *   因为旧代次只会越堆越多，清理任务被饿死会拖垮磁盘。
 */
class ThemeGenerationGc implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    private const KEEP = 2;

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
        return '回收旧主题代次（保留最近 ' . self::KEEP . ' 个，跳过当前与回滚目标）';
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
        $themeModel = ObjectManager::getInstance(WelineTheme::class);
        $theme = $themeModel->reset()
            ->where(WelineTheme::schema_fields_NAME, 'motor')
            ->find()
            ->fetch();
        $themeId = (int)$theme->getId();
        if ($themeId <= 0) {
            return 'theme gc skipped: motor theme not found';
        }

        /** @var ThemeUpdateBatchService $service */
        $service = ObjectManager::getInstance(ThemeUpdateBatchService::class);
        $deleted = $service->gc($themeId, 0, ThemeUpdateBatchService::AREA_FRONTEND, self::KEEP);

        return 'theme gc removed ' . count($deleted) . ($deleted !== [] ? ': ' . implode(', ', $deleted) : '');
    }
}
