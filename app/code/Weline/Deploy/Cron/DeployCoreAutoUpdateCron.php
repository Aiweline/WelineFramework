<?php

declare(strict_types=1);

namespace Weline\Deploy\Cron;

use Weline\Deploy\Service\DeployCoreAutoUpdateService;
use Weline\Framework\Cron\CronTaskInterface;

/**
 * 核心自动更新 Cron：默认关闭时直接 skip；开启后轮询核心仓 Tag，
 * 发现未应用的新 Tag 就调用 core:update -t <tag>（与业务发布共用 release.lock）。
 */
class DeployCoreAutoUpdateCron implements CronTaskInterface
{
    public function name(): string
    {
        return 'DeployCoreAutoUpdate';
    }

    public function execute_name(): string
    {
        return 'deploy_core_auto_update';
    }

    public function tip(): string
    {
        return (string)__('核心自动更新：后台开启后轮询核心仓库 Tag，发现新 Tag 自动执行 core:update');
    }

    public function cron_time(): string
    {
        return '* * * * *';
    }

    public function execute(): string
    {
        /** @var DeployCoreAutoUpdateService $service */
        $service = w_obj(DeployCoreAutoUpdateService::class);
        $result = $service->tick();

        return sprintf(
            'ok skipped=%d reason=%s tag=%s branch=%s success=%d backup_id=%s',
            !empty($result['skipped']) ? 1 : 0,
            (string)($result['reason'] ?? ''),
            (string)($result['tag'] ?? ''),
            (string)($result['branch'] ?? ''),
            !empty($result['success']) ? 1 : 0,
            (string)($result['backup_id'] ?? '')
        );
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return $minute;
    }
}
