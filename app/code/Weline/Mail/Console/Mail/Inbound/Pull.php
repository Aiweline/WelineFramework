<?php

declare(strict_types=1);

namespace Weline\Mail\Console\Mail\Inbound;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Manager\ObjectManager;
use Weline\Mail\Service\Mailbox\MailInboundPullService;

/**
 * mail:inbound:pull — 拉取各启用邮箱的未读来信，落台账并派发
 * Weline_Mail::mail_inbound 事件（业务回绑由订阅方处理）。
 */
class Pull extends CommandAbstract
{
    public function execute(array $args = [], array $data = []): void
    {
        $accountId = (int)($args[1] ?? $args['account'] ?? 0);

        /** @var MailInboundPullService $puller */
        $puller = ObjectManager::getInstance(MailInboundPullService::class);
        $stats = $puller->pullAll($accountId, true);

        $this->printer->note(__('========== 邮箱收信拉取 =========='));
        $this->printer->success(__('账号 %{1} 个，处理来信 %{2} 封，派发 %{3} 封。', [
            (string)$stats['accounts'],
            (string)$stats['messages'],
            (string)$stats['dispatched'],
        ]));
        foreach ($stats['errors'] as $error) {
            $this->printer->warning('✖ ' . $error);
        }
    }

    public function tip(): string
    {
        return __('拉取启用邮箱的未读来信并派发 mail_inbound 事件');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'mail:inbound:pull',
            __('扫描 active 邮箱账号收件箱未读来信，fake 引擎直接读表、Stalwart 引擎走 JMAP 拉取并落 MailMessage 台账，逐封派发 Weline_Mail::mail_inbound。'),
            [],
            ['account' => __('只拉取指定账号 ID（可选）')],
            ['拉取全部账号' => 'php bin/w mail:inbound:pull', '拉取指定账号' => 'php bin/w mail:inbound:pull 3']
        );
    }
}
