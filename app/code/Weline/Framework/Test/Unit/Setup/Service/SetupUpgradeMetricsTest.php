<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Setup\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Setup\Service\SetupUpgradeMetrics;

final class SetupUpgradeMetricsTest extends TestCase
{
    public function testMeasureAccumulatesPhases(): void
    {
        $metrics = new SetupUpgradeMetrics(null);
        $metrics->start('op-test');
        $metrics->measure('phase.a', static function (): void {
            \usleep(20_000);
        });
        $metrics->measure('phase.b', static function (): void {
            \usleep(10_000);
        });

        $phases = $metrics->getPhases();
        self::assertArrayHasKey('phase.a', $phases);
        self::assertArrayHasKey('phase.b', $phases);
        self::assertGreaterThan(0.01, $phases['phase.a']);
        self::assertGreaterThan(0.005, $phases['phase.b']);

        $top = $metrics->topPhases(2);
        self::assertCount(2, $top);
        self::assertSame('phase.a', $top[0]['name']);
    }

    public function testContractSourceContainsOverviewKeys(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 4) . '/Setup/Service/SetupUpgradeMetrics.php'
        );
        self::assertStringContainsString('系统更新耗时概览', $src);
        self::assertStringContainsString('内存峰值', $src);
        self::assertStringContainsString('观测峰值', $src);
        self::assertStringContainsString('getrusage', $src);
        self::assertStringContainsString('阶段 Top', $src);
    }

    public function testSnapshotReportsMillisecondsWithoutClosingOpenPhase(): void
    {
        $metrics = new SetupUpgradeMetrics(null);
        $metrics->start('op-snapshot');
        $metrics->measure('phase.a', static function (): void {
            \usleep(15_000);
        });
        $metrics->begin('phase.open');
        \usleep(5_000);

        $snapshot = $metrics->snapshot();
        self::assertSame('op-snapshot', $snapshot['operation_id']);
        self::assertGreaterThan(10.0, $snapshot['phases_ms']['phase.a']);
        self::assertArrayHasKey('phase.open', $snapshot['phases_ms']);
        self::assertGreaterThanOrEqual(0.0, $snapshot['phases_ms']['phase.open']);
        self::assertGreaterThan(0.0, $snapshot['total_ms']);
        self::assertArrayHasKey('memory_peak_mb', $snapshot);
        self::assertArrayHasKey('cpu_user_seconds', $snapshot);
        self::assertFalse($snapshot['interrupted']);

        // snapshot() 不得结束 open phase：仍可正常 end 并累计
        $metrics->end('phase.open');
        self::assertArrayHasKey('phase.open', $metrics->getPhases());
        self::assertGreaterThan(0.0, $metrics->getPhases()['phase.open']);
    }

    public function testSnapshotIsEmptyBeforeStart(): void
    {
        self::assertSame([], (new SetupUpgradeMetrics(null))->snapshot());
    }

    public function testUpgradeWiresMetricsOverview(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 4) . '/Setup/Console/Setup/Upgrade.php'
        );
        self::assertStringContainsString('SetupUpgradeMetrics', $src);
        self::assertStringContainsString('printOverview', $src);
    }
}
