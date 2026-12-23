<?php

declare(strict_types=1);

namespace Weline\Mail\Cron;

use Weline\Cron\CronTaskHostLoadExemptInterface;
use Weline\Framework\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Service\Mailbox\MailResendInboundBridgeService;

/**
 * 周期性 resend 收信桥：mail:inbound:bridge 的 cron 形态。
 * 云主机封 25 口的拓扑下，MX 指 resend receiving，本任务把来信
 * 桥进 stalwart 本地邮箱，再由 MailInboundPull 的 JMAP 管道落台账。
 *
 * 负载豁免：单轮只做几次 HTTPS GET 与偶发 SMTP 注入，极轻；邮箱收信
 * 是「不跑站邮箱就死」的哨兵链路——注册确认信、买家回复都经此桥，
 * 高负载 shed 掉它等同静默丢信（2026-12-18 specpartssupply 实证：
 * fcdc 负载常态 500%+，本任务注册后 run_times 恒 0，确认信堆积无人桥）。
 */
final class MailResendInboundBridge implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    public function isHostLoadExempt(): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'resend 收信桥接';
    }

    public function execute_name(): string
    {
        return 'mail_resend_inbound_bridge';
    }

    public function tip(): string
    {
        return '轮询 resend receiving 拉来信，注入 stalwart 本地邮箱。';
    }

    public function cron_time(): string
    {
        return '*/2 * * * *';
    }

    public function execute(): string
    {
        /** @var MailResendInboundBridgeService $bridge */
        $bridge = ObjectManager::getInstance(MailResendInboundBridgeService::class);
        $stats = $bridge->pullOnce();
        $summary = (string)__('列出 %{1} 封，导入 %{2} 封，跳过 %{3} 封。', [
            (string)$stats['listed'],
            (string)$stats['imported'],
            (string)$stats['skipped'],
        ]);
        if ($stats['errors'] !== []) {
            $summary .= ' ' . (string)__('错误 %{1} 条：', [(string)count($stats['errors'])])
                . implode(' | ', array_slice($stats['errors'], 0, 5));
        }
        return $summary;
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 5;
    }
}
