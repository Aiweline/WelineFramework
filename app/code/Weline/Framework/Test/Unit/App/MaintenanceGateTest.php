<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\MaintenanceGate;

/**
 * P11 第六批：MaintenanceGate 只负责维护模式读/写/缓存。
 */
final class MaintenanceGateTest extends TestCase
{
    protected function setUp(): void
    {
        MaintenanceGate::refresh();
    }

    protected function tearDown(): void
    {
        MaintenanceGate::refresh();
    }

    public function testConfigValueIsCachedUntilRefresh(): void
    {
        $config = ['system' => ['maintenance' => true]];
        $gate = new MaintenanceGate(
            function () use (&$config): array { return $config; },
            static function (): void {},
        );

        self::assertTrue($gate->isMaintenance());
        $config['system']['maintenance'] = false;
        self::assertTrue($gate->isMaintenance(), 'Within the interval the cached value is returned.');
        MaintenanceGate::refresh();
        self::assertFalse($gate->isMaintenance());
    }

    public function testOverrideWinsAndNotifiesWhenExpired(): void
    {
        $expired = 0;
        $gate = new MaintenanceGate(
            static fn(): array => ['wls' => ['maintenance_check_interval' => 0], 'system' => ['maintenance' => false]],
            function () use (&$expired): void { $expired++; },
        );

        $gate->setOverride(true);
        self::assertTrue($gate->isMaintenance());
        (new \ReflectionProperty($gate, 'overrideUntil'))->setValue($gate, 1.0);
        self::assertFalse($gate->isMaintenance());
        self::assertSame(1, $expired);
    }

    public function testClearOverrideReturnsToConfig(): void
    {
        $gate = new MaintenanceGate(
            static fn(): array => ['wls' => ['maintenance_check_interval' => 0], 'system' => ['maintenance' => false]],
            static function (): void {},
        );

        $gate->setOverride(true);
        $gate->clearOverride();
        self::assertFalse($gate->isMaintenance());
    }
}
