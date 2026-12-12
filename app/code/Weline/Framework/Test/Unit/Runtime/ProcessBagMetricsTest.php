<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\ProcessBagMetrics;

final class ProcessBagMetricsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ProcessBagMetrics::reset();
    }

    protected function tearDown(): void
    {
        ProcessBagMetrics::reset();
        parent::tearDown();
    }

    public function testHitRateAndSnapshotAggregate(): void
    {
        ProcessBagMetrics::hit('bag.a');
        ProcessBagMetrics::hit('bag.a');
        ProcessBagMetrics::hit('bag.a');
        ProcessBagMetrics::miss('bag.a');
        ProcessBagMetrics::evict('bag.a', 2);
        ProcessBagMetrics::setBytes('bag.a', 4096);
        ProcessBagMetrics::setSize('bag.a', 3);

        self::assertSame(0.75, ProcessBagMetrics::hitRate('bag.a'));
        self::assertSame([
            'bag.a' => [
                'hits' => 3,
                'misses' => 1,
                'evictions' => 2,
                'bytes' => 4096,
                'size' => 3,
                'hit_rate' => 0.75,
            ],
        ], ProcessBagMetrics::snapshot());
    }

    public function testEmptyBagHasZeroHitRate(): void
    {
        self::assertSame(0.0, ProcessBagMetrics::hitRate('never.seen'));
        self::assertSame([], ProcessBagMetrics::snapshot());
    }

    public function testResetClearsAllBags(): void
    {
        ProcessBagMetrics::hit('bag.a');
        ProcessBagMetrics::setBytes('bag.a', 10);

        ProcessBagMetrics::reset();

        self::assertSame([], ProcessBagMetrics::snapshot());
    }

    public function testNegativeByteAndSizeValuesAreClamped(): void
    {
        ProcessBagMetrics::setBytes('bag.a', -5);
        ProcessBagMetrics::setSize('bag.a', -2);

        $snapshot = ProcessBagMetrics::snapshot();

        self::assertSame(0, $snapshot['bag.a']['bytes']);
        self::assertSame(0, $snapshot['bag.a']['size']);
    }
}
