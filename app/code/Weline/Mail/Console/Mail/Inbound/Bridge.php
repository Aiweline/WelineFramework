<?php

declare(strict_types=1);

namespace Weline\Mail\Console\Mail\Inbound;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Service\Mailbox\MailResendInboundBridgeService;

/**
 * mail:inbound:bridge — 手动跑一轮 resend→stalwart 收信桥（排障/验收用）。
 */
class Bridge extends CommandAbstract
{
    public function execute(array $args = [], array $data = []): void
    {
        /** @var MailResendInboundBridgeService $bridge */
        $bridge = ObjectManager::getInstance(MailResendInboundBridgeService::class);
        $stats = $bridge->pullOnce(true);

        $this->printer->note(__('========== resend 收信桥接 =========='));
        $this->printer->success(__('列出 %{1} 封，导入 %{2} 封，跳过 %{3} 封。', [
            (string)$stats['listed'],
            (string)$stats['imported'],
            (string)$stats['skipped'],
        ]));
        foreach ($stats['errors'] as $error) {
            $this->printer->warning('✖ ' . $error);
        }
    }

    public function tip(): string
    {
        return __('拉取 resend receiving 来信注入 stalwart 本地邮箱');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'mail:inbound:bridge',
            __('云主机封 25 口拓扑：域 MX 指 resend receiving，本命令轮询 resend 收件 API 下载 raw MIME，经 stalwart 25 口本地投递注入对应企业邮箱，随后由 mail:inbound:pull 的 JMAP 管道落台账并派发 mail_inbound 事件。凭据复用 active 的 smtp.resend.com 外投共享服务密码（即 resend API key）。'),
            [],
            [],
            ['手动拉一轮' => 'php bin/w mail:inbound:bridge']
        );
    }
}
