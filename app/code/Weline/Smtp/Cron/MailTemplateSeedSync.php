<?php

declare(strict_types=1);

namespace Weline\Smtp\Cron;

use Weline\Framework\Cron\CronTaskInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Smtp\Service\MailTemplateSeeder;
use Weline\SystemConfig\Model\SystemConfig;

/**
 * 邮件模板种子自愈同步（幂等）。
 *
 * 兜底场景：全新安装/升级时播种软失败（表未就绪、provider 未装）、
 * 渠道模块后补接入、种子副本包更新。syncAll 按 seed_hash 去重，
 * 全量一致时仅查询不写库，每小时空跑成本可忽略。
 */
final class MailTemplateSeedSync implements CronTaskInterface
{
    public function name(): string
    {
        return '邮件模板种子同步';
    }

    public function execute_name(): string
    {
        return 'smtp_mail_template_seed_sync';
    }

    public function tip(): string
    {
        return '从各模块渠道声明同步邮件模板种子进库（seed_hash 幂等，不覆盖自定义模板）。';
    }

    public function cron_time(): string
    {
        return '17 * * * *';
    }

    public function execute(): string
    {
        /** @var MailTemplateSeeder $seeder */
        $seeder = ObjectManager::getInstance(MailTemplateSeeder::class);
        $stats = $seeder->syncAll(SystemConfig::SCOPE_GLOBAL);
        return (string)__('邮件模板种子：新增 %{1}，更新 %{2}，跳过 %{3}。', [
            (string)$stats['inserted'],
            (string)$stats['updated'],
            (string)$stats['skipped'],
        ]);
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 20;
    }
}
