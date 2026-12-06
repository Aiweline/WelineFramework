<?php

declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\ChoiceTimeoutService;
use Weline\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;

/**
 * 限时询问超时处理器（R274）
 *
 * 每分钟扫描 meta.expire_at 已到期的 pending 选择问题，按问题卡 operation
 * 的最优解 fallback 自动执行（合并/拆解流程等），问题卡转 timeout_resolved。
 */
class ChoiceTimeoutRunner implements CronTaskInterface
{
    public function name(): string
    {
        return '限时询问超时处理';
    }

    public function execute_name(): string
    {
        return 'agent_choice_timeout_runner';
    }

    public function tip(): string
    {
        return '选择问题卡超时按最优解自动处理';
    }

    public function cron_time(): string
    {
        return '* * * * *';
    }

    public function unlock_timeout(int $minute = 10): int
    {
        return $minute;
    }

    public function execute(): string
    {
        $stats = ObjectManager::getInstance(ChoiceTimeoutService::class)->runDue();
        return sprintf('choice_timeout resolved=%d errors=%d', $stats['resolved'], $stats['errors']);
    }
}
