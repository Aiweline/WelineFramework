<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Test\Unit\Outreach;

use PHPUnit\Framework\TestCase;
use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Service\Outreach\OutreachService;

/**
 * 首次触达闸门与本地模拟识别纯逻辑测试（不依赖数据库）。
 */
final class OutreachServiceTest extends TestCase
{
    private function ctx(array $override = []): array
    {
        return array_merge([
            'automatic' => true,
            'auto_enabled' => true,
            'ai_auto_reply' => true,
            'outreach_target' => true,
            'status' => Lead::STATUS_NEW,
            'email_valid' => true,
            'already_touched' => false,
            'sent_today' => 0,
            'daily_limit' => 50,
        ], $override);
    }

    public function testPassesWhenAllGatesOpen(): void
    {
        self::assertNull(OutreachService::decide($this->ctx()));
    }

    public function testAutomaticBlockedWhenDisabledExplicitAllowed(): void
    {
        self::assertSame('auto_disabled', OutreachService::decide($this->ctx(['auto_enabled' => false])));
        self::assertNull(OutreachService::decide($this->ctx(['automatic' => false, 'auto_enabled' => false])));
    }

    public function testLeadFlagsBlock(): void
    {
        self::assertSame('lead_auto_reply_off', OutreachService::decide($this->ctx(['ai_auto_reply' => false])));
        self::assertSame('outreach_target_off', OutreachService::decide($this->ctx(['outreach_target' => false])));
    }

    public function testStatusEmailAndIdempotenceBlock(): void
    {
        self::assertSame('status_not_eligible', OutreachService::decide($this->ctx(['status' => Lead::STATUS_CONTACTED])));
        self::assertSame('invalid_email', OutreachService::decide($this->ctx(['email_valid' => false])));
        self::assertSame('already_touched', OutreachService::decide($this->ctx(['already_touched' => true])));
    }

    public function testDailyLimitBlocks(): void
    {
        self::assertSame('daily_limit', OutreachService::decide($this->ctx(['sent_today' => 50, 'daily_limit' => 50])));
        self::assertNull(OutreachService::decide($this->ctx(['sent_today' => 49, 'daily_limit' => 50])));
    }

    public function testSimulatedDomains(): void
    {
        self::assertTrue(OutreachService::isSimulatedDomain('quote-test.invalid'));
        self::assertTrue(OutreachService::isSimulatedDomain('mail.weline.local'));
        self::assertTrue(OutreachService::isSimulatedDomain('p05113ef3.test.weline.com'));
        self::assertTrue(OutreachService::isSimulatedDomain('anything.example.com', true));
        self::assertTrue(OutreachService::isSimulatedDomain('localhost'));
        self::assertFalse(OutreachService::isSimulatedDomain('changanhanfu.com'));
        self::assertFalse(OutreachService::isSimulatedDomain('example.com'));
    }
}
