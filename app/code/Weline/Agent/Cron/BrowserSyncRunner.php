<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\EgoBrowserService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * Chrome → ego 主浏览器数据同步（P7）
 *
 * 每分钟把 Chrome 默认 profile 导入 ego lite（ego-browser import）。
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
        return '每分钟将 Chrome 主浏览器 profile 同步进 ego lite（会话/登录态）';
    }

    public function cron_time(): string
    {
        return '* * * * *';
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
        $out = $svc->syncChrome('Default', 90);
        if ($out['success']) {
            return 'chrome default profile synced';
        }
        return 'sync failed: ' . trim($out['stderr'] ?: $out['stdout']);
    }
}
