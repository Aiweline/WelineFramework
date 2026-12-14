<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\WorkerResponseMemoryGuard;

/**
 * 小内存上限比例护栏（128M 极限实测 2026-12-13）：固定 50/45/10MiB 储备在
 * 128M limit 上占 51%，Worker 启动后 real≈96MiB 只剩 32MiB 余量 → 准入永远关死、
 * 全站 503。储备必须随 limit 收缩，同时保持 admission ≥ drain + margin 不变式。
 */
final class WorkerResponseMemoryGuardSmallLimitTest extends TestCase
{
    private const MIB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        WorkerResponseMemoryGuard::resetThresholdCache();
    }

    protected function tearDown(): void
    {
        WorkerResponseMemoryGuard::resetThresholdCache();
        parent::tearDown();
    }

    public function test128MiBLimitKeepsAdmissionBelowBootBaselineHeadroom(): void
    {
        $limit = 128 * self::MIB;
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes($limit);
        // 实测 128M 下 Worker 启动后 real=96MiB → headroom=32MiB。
        $headroom = 32 * self::MIB;

        self::assertLessThan(
            $headroom,
            WorkerResponseMemoryGuard::adaptiveAdmissionHeadroomBytesForLimit($limit, 0.0),
            '128M 下准入阈必须低于启动基线余量，否则永久 503'
        );
        self::assertLessThan(
            WorkerResponseMemoryGuard::adaptiveAdmissionHeadroomBytesForLimit($limit, 0.0),
            WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit($limit, 0.0),
            'drain 带必须低于 admission 阈（admission 先关）'
        );
    }

    public function test128MiBBandsAreProportional(): void
    {
        $limit = 128 * self::MIB;
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes($limit);

        self::assertSame((int) \floor($limit * 0.10), WorkerResponseMemoryGuard::memoryDrainHeadroomBytesForLimit());
        self::assertSame((int) \floor($limit * 0.05), WorkerResponseMemoryGuard::workerRestartHeadroomBytesForLimit());
        self::assertSame((int) \floor($limit * 0.20), WorkerResponseMemoryGuard::admissionMemoryHeadroomThresholdBytes());
        self::assertSame(
            (int) \floor($limit * 0.20),
            WorkerResponseMemoryGuard::adaptiveAdmissionHeadroomBytesForLimit($limit, 0.0)
        );
    }

    public function test512MiBLimitKeepsHistoricalBands(): void
    {
        $limit = 512 * self::MIB;
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes($limit);

        self::assertSame(50 * self::MIB, WorkerResponseMemoryGuard::admissionMemoryHeadroomThresholdBytes());
        self::assertSame(45 * self::MIB, WorkerResponseMemoryGuard::memoryDrainHeadroomBytesForLimit());
        self::assertSame(10 * self::MIB, WorkerResponseMemoryGuard::workerRestartHeadroomBytesForLimit());
    }

    public function testExplicitOverridesStillWinAtSmallLimit(): void
    {
        $limit = 128 * self::MIB;
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes($limit);
        WorkerResponseMemoryGuard::setAdmissionMemoryHeadroomBytes(24 * self::MIB);
        WorkerResponseMemoryGuard::setMemoryDrainHeadroomBytes(8 * self::MIB);

        self::assertSame(24 * self::MIB, WorkerResponseMemoryGuard::admissionMemoryHeadroomThresholdBytes());
        self::assertSame(8 * self::MIB, WorkerResponseMemoryGuard::memoryDrainHeadroomBytesForLimit());
    }
}
