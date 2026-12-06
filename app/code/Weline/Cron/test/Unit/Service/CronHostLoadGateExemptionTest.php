<?php

declare(strict_types=1);

namespace Weline\Cron\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Cron\Service\CronHostLoadGate;

/**
 * 高负载豁免白名单的契约测试。
 *
 * 2026-11-26 长安汉服事故：负载 95-130% 期间 cron 整轮跳过，
 * 证书/健康/攻击/扫描全停。修复后这些哨兵任务必须被识别为豁免。
 */
final class CronHostLoadGateExemptionTest extends TestCase
{
    public function testExemptNamesCoverCertificatesHealthAndSentinels(): void
    {
        $gate = new CronHostLoadGate(null, static fn(): ?array => null);

        $mustBeExempt = [
            'server_certificate_auto_renew',
            'server_attack_signal_monitor',
            'websites_operations_maintenance',
            'websites_pool_certificate_maintenance',
            'websites_certificate_health_daily',
            'bt_server_health_check',
            'wls_error_scanner',
            'process_gc',
            // 2026-12-01 R121：承诺型调度派单器——用户定时承诺被 shed 即违约
            'agent_schedule_runner',
        ];
        foreach ($mustBeExempt as $name) {
            self::assertTrue(
                $gate->isExempt($name),
                sprintf('"%s" must be exempt so high load cannot shed it', $name),
            );
        }
    }

    public function testBatchTasksAreNotExempt(): void
    {
        $gate = new CronHostLoadGate(null, static fn(): ?array => null);

        // 批量/重负载任务不得豁免：高负载时它们正是要被 shed 的对象。
        $mustNotBeExempt = [
            'seo_url_pusher',
            'seo_feed_generator',
            'i18n_ai_translation',
            'cache_cleanup',
            'maintenance_auto_backup',
            'pixel_stats_daily',
            'seo_sitemap_submit',
            'i18n_dictionary_collect',
        ];
        foreach ($mustNotBeExempt as $name) {
            self::assertFalse(
                $gate->isExempt($name),
                sprintf('"%s" must be shed under high load', $name),
            );
        }
    }

    public function testLegacyChineseRegisteredNamesAreExempt(): void
    {
        // 生产 w_weline_cron_task 行的 execute_name 是注册时刻历史快照：
        // changanhanfu 实证攻击监控/错误扫描两行存中文注册名，白名单漏它们
        // 等于这两个哨兵在 shed 模式照死（2026-11-30 team-lead 直查实录）。
        $gate = new CronHostLoadGate(null, static fn(): ?array => null);
        self::assertTrue($gate->isExempt('攻击信号监控'), '中文注册名必须豁免');
        self::assertTrue($gate->isExempt('WLS错误扫描'), '大写 WLS 前缀的中文注册名必须豁免');
        self::assertTrue($gate->isExempt('wls错误扫描'), 'strtolower 后形态同样命中');
    }

    public function testExemptIsCaseInsensitiveAndTrimsWhitespace(): void
    {
        $gate = new CronHostLoadGate(null, static fn(): ?array => null);
        self::assertTrue($gate->isExempt('SERVER_CERTIFICATE_AUTO_RENEW'));
        self::assertTrue($gate->isExempt('  wls_error_scanner  '));
        self::assertFalse($gate->isExempt(''));
    }
}
