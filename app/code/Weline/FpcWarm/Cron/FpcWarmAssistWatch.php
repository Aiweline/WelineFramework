<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Cron;

use Weline\Cron\CronTaskHostLoadExemptInterface;
use Weline\Cron\CronTaskInterface;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\Framework\Manager\ObjectManager;

/**
 * FPC 协助预热巡检：每分钟判定各协助关系是否需要续跑 warm/push，
 * 需要时以 detached 子进程拉起既有 `fpc:warm` CLI；目标机实测繁忙自动跳过。
 * 纳管协助（ssh+本地 mysql 副本）先过主从健康门禁：从库断流/落后超阈值
 * 本轮不渲染，按需拉起 replication setup 修复。详见 {@see FpcWarmAssistWatchService}。
 *
 * 高负载 shed 必须放行：巡检本身只做身份/盘点/拉起，重活在 detached CLI。
 * 若被 shed，主题换代、新 URL、TTL 过期页都会停在未预热，店面持续 MISS。
 */
class FpcWarmAssistWatch implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    public function name(): string
    {
        return 'FPC 协助预热巡检';
    }

    public function execute_name(): string
    {
        return 'fpc_warm_assist_watch';
    }

    public function tip(): string
    {
        return '每分钟巡检协助预热：主从健康门禁→有待传页/待激活拉起 push，排空且有缺失页拉起 warm；目标机 TTFB 超阈值繁忙时跳过。';
    }

    public function cron_time(): string
    {
        return '* * * * *';
    }

    public function execute(): string
    {
        $startTime = \microtime(true);
        try {
            /** @var FpcWarmAssistWatchService $svc */
            $svc = ObjectManager::getInstance(FpcWarmAssistWatchService::class);
            $report = $svc->tick();
        } catch (\Throwable $throwable) {
            return 'FPC 协助巡检异常: ' . $throwable->getMessage();
        }
        if (empty($report['enabled'])) {
            return 'FPC 协助巡检已停用（wls.fpc_warm.assist_watch_enabled=false）';
        }

        $parts = [];
        foreach ((array)($report['assists'] ?? []) as $row) {
            $site = (string)($row['target_website'] ?? '?');
            $action = (string)($row['action'] ?? 'none');
            $reason = (string)($row['reason'] ?? '');
            $mark = !empty($row['spawned']) ? '→' : '·';
            $parts[] = $mark . $site . '=' . $action . ($reason !== '' ? '(' . $reason . ')' : '');
        }
        $duration = \round(\microtime(true) - $startTime, 1);

        return 'FPC 协助巡检: ' . ($parts === [] ? '无协助关系' : \implode(' ', $parts))
            . '，spawned=' . (int)($report['spawned'] ?? 0)
            . '，耗时 ' . $duration . 's';
    }

    public function isHostLoadExempt(): bool
    {
        return true;
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 10;
    }
}
