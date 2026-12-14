<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * 钉住 POSIX 启动确认基线的核心数分层（specpartssupply 2026-12-15 定罪）：
 *
 * fcdc 2 核 VPS 上 worker 冷启动 READY 实测 11-27s，30s 基线 + worker 尾差 4s
 * = 34s 上限在高负载窗口直接整代灭门（连续两代）。分层后 2 核基线 60s、
 * 4 核 45s、8 核及以上维持 30s（开发机 10s 内 READY 无压力）。
 */
final class ServiceOrchestratorStartupTimeoutTest extends TestCase
{
    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()
            ->setStdoutEnabled(false)
            ->setFileEnabled(false);
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    private function orchestratorWithCores(int $cores): ServiceOrchestrator
    {
        return new class($cores) extends ServiceOrchestrator {
            public function __construct(private readonly int $fakeCores)
            {
            }

            protected function detectCpuCoreCount(): int
            {
                return $this->fakeCores;
            }

            public function exposePosixBase(): float
            {
                return $this->posixStartupBaseTimeoutSec();
            }
        };
    }

    public function testTwoCoreHostGetsSixtySecondBaseline(): void
    {
        self::assertSame(60.0, $this->orchestratorWithCores(2)->exposePosixBase());
        self::assertSame(60.0, $this->orchestratorWithCores(1)->exposePosixBase());
    }

    public function testFourCoreHostGetsFortyFiveSecondBaseline(): void
    {
        self::assertSame(45.0, $this->orchestratorWithCores(3)->exposePosixBase());
        self::assertSame(45.0, $this->orchestratorWithCores(4)->exposePosixBase());
    }

    public function testEightCoreHostKeepsThirtySecondBaseline(): void
    {
        self::assertSame(30.0, $this->orchestratorWithCores(8)->exposePosixBase());
        self::assertSame(30.0, $this->orchestratorWithCores(16)->exposePosixBase());
    }

    public function testCoreProbeReturnsPositiveOnRealHost(): void
    {
        $orchestrator = new class extends ServiceOrchestrator {
            public function exposeCores(): int
            {
                return $this->detectCpuCoreCount();
            }
        };
        self::assertGreaterThanOrEqual(1, $orchestrator->exposeCores());
    }
}
