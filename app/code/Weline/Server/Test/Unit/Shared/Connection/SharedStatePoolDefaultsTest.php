<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Shared\Connection;

use PHPUnit\Framework\TestCase;
use Weline\Server\Shared\Connection\SharedStatePoolDefaults;

final class SharedStatePoolDefaultsTest extends TestCase
{
    public function testWlsMemoryClientOptionsSizedForHighConcurrencyContention(): void
    {
        $options = SharedStatePoolDefaults::memoryClientOptions(true);

        self::assertSame(64, SharedStatePoolDefaults::MEMORY_POOL_SIZE);
        self::assertSame(4, SharedStatePoolDefaults::MEMORY_MIN_IDLE);
        self::assertSame(0.3, $options['connect_timeout']);
        self::assertSame(1.0, $options['timeout']);
        self::assertSame(64, $options['pool_size']);
        self::assertSame(4, $options['pool_min_idle']);
        self::assertSame(0.5, $options['acquire_timeout']);
        self::assertTrue($options['fail_fast_on_cooldown']);
    }

    public function testMemoryPrewarmOptionsHonorExplicitRuntimePolicyBudgets(): void
    {
        $defaults = SharedStatePoolDefaults::memoryPrewarmOptions();
        self::assertSame(0.3, $defaults['connect_timeout']);
        self::assertSame(1.0, $defaults['timeout']);
        self::assertSame(0.5, $defaults['acquire_timeout']);

        $widened = SharedStatePoolDefaults::memoryPrewarmOptions([
            'connect_timeout' => 1.0,
            'timeout' => 3.0,
            'acquire_timeout' => 1.5,
        ]);
        self::assertSame(1.0, $widened['connect_timeout']);
        self::assertSame(3.0, $widened['timeout']);
        self::assertSame(1.5, $widened['acquire_timeout']);

        // Explicit policy may also tighten budgets instead of being ignored.
        $tightened = SharedStatePoolDefaults::memoryPrewarmOptions([
            'connect_timeout' => 0.05,
            'timeout' => 0.12,
            'acquire_timeout' => 0.02,
        ]);
        self::assertSame(0.05, $tightened['connect_timeout']);
        self::assertSame(0.12, $tightened['timeout']);
        self::assertSame(0.02, $tightened['acquire_timeout']);
    }
}
