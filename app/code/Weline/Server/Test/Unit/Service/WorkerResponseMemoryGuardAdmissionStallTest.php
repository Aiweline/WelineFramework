<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\WorkerResponseMemoryGuard;

/**
 * 准入死带自愈：admission 阈 = drain 带 + 20MiB。real 高位不回落时 worker 会停在
 * [drain 带, admission 阈) 无限 503 且永不退役（2026-12-13 生产实测 2/4 worker
 * 卡死、站点约 50% 503）。shouldDrainForAdmissionStall 必须把该状态判为退役。
 */
final class WorkerResponseMemoryGuardAdmissionStallTest extends TestCase
{
    private const MIB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        if (!\defined('BP')) {
            \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);
        }
        WorkerResponseMemoryGuard::resetThresholdCache();
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(1024 * self::MIB);
    }

    protected function tearDown(): void
    {
        WorkerResponseMemoryGuard::resetThresholdCache();
        parent::tearDown();
    }

    public function testNoStallWithoutRecentAdmissionReject(): void
    {
        // 余量 62MiB < admission 阈 65MiB，但本进程从未拒绝过 → 不因余量单独退役。
        self::assertFalse(
            WorkerResponseMemoryGuard::shouldDrainForAdmissionStall(1024 * self::MIB - 62 * self::MIB)
        );
    }

    public function testStallDetectedInsideDeadBand(): void
    {
        WorkerResponseMemoryGuard::noteAdmissionMemoryReject();

        // 死带实测值：limit=1G, real=1008730112 (94%), headroom≈62MiB；
        // admission=max(50MiB, drain 45MiB + 20MiB)=65MiB → 拒绝但未到 drain 带。
        self::assertTrue(
            WorkerResponseMemoryGuard::shouldDrainForAdmissionStall(1024 * self::MIB - 62 * self::MIB)
        );
    }

    public function testNoStallAboveAdmissionThreshold(): void
    {
        WorkerResponseMemoryGuard::noteAdmissionMemoryReject();

        // 余量 256MiB 高于 admission 阈：准入仍可放行，不应退役。
        self::assertFalse(
            WorkerResponseMemoryGuard::shouldDrainForAdmissionStall(1024 * self::MIB - 256 * self::MIB)
        );
    }

    public function testRejectWindowExpires(): void
    {
        WorkerResponseMemoryGuard::noteAdmissionMemoryReject();
        $now = \microtime(true);

        self::assertTrue(WorkerResponseMemoryGuard::admissionRejectWithin(60.0, $now + 59.0));
        self::assertFalse(WorkerResponseMemoryGuard::admissionRejectWithin(60.0, $now + 61.0));
        self::assertFalse(
            WorkerResponseMemoryGuard::shouldDrainForAdmissionStall(
                1024 * self::MIB - 62 * self::MIB,
                $now + 61.0
            )
        );
    }
}
