<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\EgoBrowserService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * Chrome → ego 主浏览器数据同步（P7）
 *
 * 每小时把 Chrome 默认 profile 导入 ego lite（ego-browser import）。
 * 关键约束：ego 的增量导入每次都是「新增一个完整 profile」，不复用旧副本——
 * 2026-11-25 每分钟裸导入曾复制出 580+ 死副本（每个约 800MB）撑满整块磁盘。
 * 因此本任务实行「导入即清旧」：先收割同源死副本（从未激活、非当前使用），
 * 再导入新鲜副本，稳态只保留 1 份新鲜镜像 + 被实际使用过的副本。
 * ego 未安装/导入失败只记日志不阻塞；同步结果写运行日志。
 */
class BrowserSyncRunner implements CronTaskInterface
{
    public function name(): string
    {
        return 'Chrome→ego 浏览器同步';
    }

    public function execute_name(): string
    {
        return 'agent_browser_sync_runner';
    }

    public function tip(): string
    {
        return '每小时将 Chrome 主浏览器 profile 同步进 ego lite（导入即清旧：先收割同源死副本再导入，只保留新鲜镜像与被用过的副本）';
    }

    public function cron_time(): string
    {
        return '17 * * * *';
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return $minute;
    }

    public function execute(): string
    {
        $svc = ObjectManager::getInstance(EgoBrowserService::class);
        if (!$svc->isInstalled()) {
            return 'ego-browser not installed, skip';
        }
        // 导入即清旧：新鲜副本落盘后，同源死副本（从未激活、非当前使用）全部收割，
        // 本次新建副本与被使用过的副本保留。稳态最多 1 份未使用镜像 + 在用副本。
        $out = $svc->syncChromeWithReplacement('Default', 90);
        $reap = $out['reap'] ?? null;
        $reapNote = $reap === null
            ? 'reap skipped'
            : sprintf('reaped %d/%d dead copies (protected %d in-use)', $reap['reaped'], $reap['dead'], $reap['protected']);
        if (is_array($reap) && $reap['errors'] !== []) {
            $reapNote .= '; reap errors: ' . implode(' | ', array_slice($reap['errors'], 0, 3));
        }
        if ($out['success']) {
            return $reapNote . '; chrome default profile synced';
        }
        return $reapNote . '; sync failed: ' . trim($out['stderr'] ?: $out['stdout']);
    }
}
