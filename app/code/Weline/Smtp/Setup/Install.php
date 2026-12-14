<?php

declare(strict_types=1);

namespace Weline\Smtp\Setup;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Setup\Data\Context;
use Weline\Framework\Setup\Data\Setup;
use Weline\Framework\Setup\InstallInterface;
use Weline\Smtp\Service\MailTemplateSeeder;
use Weline\SystemConfig\Model\SystemConfig;

/**
 * 全新安装全量种子邮件模板。
 *
 * 回归钉（2026-12-15 specpartssupply.com 全新安装实测）：本模块历史上只有 Upgrade.php，
 * 而全新安装时模块只带 installing 旗标、不带 upgrading/pending_setup_upgrade，
 * 框架只派发 Install 任务——Upgrade::setup() 从不执行，邮件模板零播种，
 * 全部渠道发信因模板缺失而静默失败（w_weline_smtp_mail_template 0 行）。
 * Install.php 是全新安装唯一必跑的脚本入口，播种逻辑必须与 Upgrade 同步维护。
 */
final class Install implements InstallInterface
{
    public function setup(Setup $setup, Context $context): void
    {
        try {
            // 仅 syncAll：非中文模板由 JSON 种子内联进库，禁止 materialize 写盘
            /** @var MailTemplateSeeder $seeder */
            $seeder = ObjectManager::getInstance(MailTemplateSeeder::class);
            $seeder->syncAll(SystemConfig::SCOPE_GLOBAL);
        } catch (\Throwable $e) {
            // Soft: 表尚未就绪或 provider 依赖未装时不阻断 install
            w_log_warning('Smtp MailTemplateSeeder syncAll(install): ' . $e->getMessage(), [], 'smtp');
        }
        try {
            /** @var \Weline\Smtp\Service\MailShellHanfuDefaultsService $hanfuMail */
            $hanfuMail = ObjectManager::getInstance(\Weline\Smtp\Service\MailShellHanfuDefaultsService::class);
            $hanfuMail->ensure(\Weline\Smtp\Service\MailShellHanfuDefaultsService::SCOPE_DEFAULT, false);
        } catch (\Throwable $e) {
            w_log_warning('Smtp MailShellHanfuDefaultsService(install): ' . $e->getMessage(), [], 'smtp');
        }
    }
}
