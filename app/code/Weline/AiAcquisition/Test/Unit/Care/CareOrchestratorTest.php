<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Test\Unit\Care;

use PHPUnit\Framework\TestCase;
use Weline\AiAcquisition\Model\Lead;
use Weline\AiAcquisition\Service\Care\CareOrchestrator;

/**
 * Care 编排器频控判定纯逻辑测试（rateGateDecision 不依赖数据库）。
 */
final class CareOrchestratorTest extends TestCase
{
    private const LIMITS = ['max_rounds' => 3, 'cooldown_days' => 7, 'daily_limit' => 50];

    public function testMaxRoundsBlocksWhenReached(): void
    {
        $gate = CareOrchestrator::rateGateDecision(3, Lead::STATUS_CONTACTED, 0, 0, self::LIMITS, time());
        self::assertSame('max_rounds', $gate['skipped'] ?? null);
    }

    public function testMaxRoundsExemptsConverted(): void
    {
        $gate = CareOrchestrator::rateGateDecision(9, Lead::STATUS_CONVERTED, 0, 0, self::LIMITS, time());
        self::assertNull($gate);
    }

    public function testCooldownBlocksRecentReply(): void
    {
        $now = time();
        $gate = CareOrchestrator::rateGateDecision(1, Lead::STATUS_REPLIED, $now - 3600, 0, self::LIMITS, $now);
        self::assertSame('cooldown', $gate['skipped'] ?? null);
    }

    public function testCooldownPassesAfterWindow(): void
    {
        $now = time();
        $gate = CareOrchestrator::rateGateDecision(1, Lead::STATUS_REPLIED, $now - 8 * 86400, 0, self::LIMITS, $now);
        self::assertNull($gate);
    }

    public function testCooldownZeroDisablesWindow(): void
    {
        $limits = self::LIMITS + ['cooldown_days' => 0];
        $limits['cooldown_days'] = 0;
        $gate = CareOrchestrator::rateGateDecision(1, Lead::STATUS_REPLIED, time() - 60, 0, $limits, time());
        self::assertNull($gate);
    }

    public function testDailyLimitBlocks(): void
    {
        $gate = CareOrchestrator::rateGateDecision(1, Lead::STATUS_REPLIED, 0, 50, self::LIMITS, time());
        self::assertSame('daily_limit', $gate['skipped'] ?? null);
    }

    public function testAllOpenPassesThrough(): void
    {
        $gate = CareOrchestrator::rateGateDecision(0, Lead::STATUS_CONTACTED, 0, 3, self::LIMITS, time());
        self::assertNull($gate);
    }

    public function testMaxRoundsEvaluatedBeforeCooldown(): void
    {
        $now = time();
        $gate = CareOrchestrator::rateGateDecision(3, Lead::STATUS_CONTACTED, $now - 10, 0, self::LIMITS, $now);
        self::assertSame('max_rounds', $gate['skipped'] ?? null);
    }

    public function testRunModeReturnsValidDomain(): void
    {
        $mode = (new CareOrchestrator())->runMode();
        self::assertContains($mode, ['detached', 'server'], 'run_mode 必须归一化到合法域');
    }
}
