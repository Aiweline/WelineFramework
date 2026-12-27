<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Compilation;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Compilation\GenerationRepairService;

final class GenerationRepairServiceTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/gen-repair-test-' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function testValidGenerationDoesNotLockOrCompile(): void
    {
        $compileCalls = 0;
        $lockCalls = 0;
        $svc = new GenerationRepairService(
            static fn (): bool => true,
            static function () use (&$compileCalls): void { $compileCalls++; },
            static function () use (&$lockCalls): bool { $lockCalls++; return true; },
        );
        $r = $svc->ensure('/tmp/m', $this->tmpDir . '/framework');
        self::assertSame('valid', $r['reason']);
        self::assertFalse($r['repaired']);
        self::assertSame(0, $compileCalls);
        self::assertSame(0, $lockCalls);
    }

    public function testBusyLockCoalescesImmediatelyWithoutCompile(): void
    {
        $compileCalls = 0;
        $releaseCalls = 0;
        $svc = new GenerationRepairService(
            static fn (): bool => false,
            static function () use (&$compileCalls): void { $compileCalls++; },
            static fn (): bool => false, // lock held by another process
            static function () use (&$releaseCalls): void { $releaseCalls++; },
        );
        $r = $svc->ensure('/tmp/m', $this->tmpDir . '/framework');
        self::assertSame('in_progress', $r['reason']);
        self::assertFalse($r['repaired']);
        self::assertSame(0, $compileCalls, '锁被占用时必须立即合并返回，绝不排队重编');
        self::assertSame(0, $releaseCalls, '未拿到锁不得释放别人的锁');
    }

    public function testRepairSuccessEntersCooldownWindow(): void
    {
        $valid = false;
        $now = 1_000_000;
        $compileCalls = 0;
        $released = 0;
        $svc = new GenerationRepairService(
            static function () use (&$valid): bool { return $valid; },
            static function () use (&$valid, &$compileCalls): void { $compileCalls++; $valid = true; },
            static fn (): bool => true,
            static function () use (&$released): void { $released++; },
            $this->tmpDir . '/state.json',
            static function () use (&$now): int { return $now; },
        );
        $out = $this->tmpDir . '/framework';
        $r1 = $svc->ensure('/tmp/m', $out);
        self::assertSame('repaired', $r1['reason']);
        self::assertTrue($r1['repaired']);
        self::assertSame(1, $released);

        // 刚修完源码又被 touch（valid 再次变 false）：冷却窗口内第二次调用必须合并不重编
        $valid = false;
        $r2 = $svc->ensure('/tmp/m', $out);
        self::assertSame('cooldown', $r2['reason']);
        self::assertSame(1, $compileCalls, '冷却窗口内不得重复触发编译');
    }

    public function testCompileExceptionReleasesLockAndAppliesExponentialBackoff(): void
    {
        $now = 2_000_000;
        $compileCalls = 0;
        $released = 0;
        $svc = new GenerationRepairService(
            static fn (): bool => false,
            static function () use (&$compileCalls): void { $compileCalls++; throw new \RuntimeException('bad source'); },
            static fn (): bool => true,
            static function () use (&$released): void { $released++; },
            $this->tmpDir . '/state.json',
            static function () use (&$now): int { return $now; },
        );
        $out = $this->tmpDir . '/framework';
        $r1 = $svc->ensure('/tmp/m', $out);
        self::assertSame('compile_failed', $r1['reason']);
        self::assertSame('bad source', $r1['error']);
        self::assertSame(1, $released, '编译抛异常也必须释放单飞锁');

        $r2 = $svc->ensure('/tmp/m', $out);
        self::assertSame('cooldown', $r2['reason']);
        self::assertSame(1, $compileCalls, '退避窗口内不得重试风暴');

        // 时间前进到 61s（越过 60s 退避）后允许重试一次
        $now += 61;
        $svc->ensure('/tmp/m', $out);
        self::assertSame(2, $compileCalls);
        $state = json_decode((string)file_get_contents($this->tmpDir . '/state.json'), true);
        self::assertSame(2, $state['consecutive_failures']);
        self::assertSame($now + 120, $state['next_allowed_at'], '第二次连续失败退避应翻倍到 120s');
    }

    public function testLockIsReleasedOnPostCheckFailure(): void
    {
        $released = 0;
        $svc = new GenerationRepairService(
            static fn (): bool => false,
            static fn () => null,
            static fn (): bool => true,
            static function () use (&$released): void { $released++; },
            $this->tmpDir . '/state.json',
        );
        $r = $svc->ensure('/tmp/m', $this->tmpDir . '/framework');
        self::assertSame('post_check_failed', $r['reason']);
        self::assertSame(1, $released);
    }
}
