<?php

declare(strict_types=1);

namespace Weline\Mail\Cron;

use Weline\Framework\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Service\Mailbox\MailInboundPullService;

/**
 * 周期性收信拉取：mail:inbound:pull 的 cron 形态。
 */
final class MailInboundPull implements CronTaskInterface
{
    public function name(): string
    {
        return '邮箱收信拉取';
    }

    public function execute_name(): string
    {
        return 'mail_inbound_pull';
    }

    public function tip(): string
    {
        return '拉取启用邮箱的未读来信，落台账并派发 mail_inbound 事件。';
    }

    public function cron_time(): string
    {
        return '*/5 * * * *';
    }

    public function execute(): string
    {
        /** @var MailInboundPullService $puller */
        $puller = ObjectManager::getInstance(MailInboundPullService::class);
        $stats = $puller->pullAll();
        $summary = (string)__('账号 %{1} 个，处理来信 %{2} 封，派发 %{3} 封。', [
            (string)$stats['accounts'],
            (string)$stats['messages'],
            (string)$stats['dispatched'],
        ]);
        if ($stats['errors'] !== []) {
            $summary .= ' ' . (string)__('错误 %{1} 条：', [(string)count($stats['errors'])])
                . implode(' | ', array_slice($stats['errors'], 0, 5));
        }
        return $summary;
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 10;
    }
}
