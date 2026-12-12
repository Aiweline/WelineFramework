<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\DbConfig;

/**
 * P11 第九批：DbConfig 只负责 db 配置选择与沙盒覆盖。
 */
final class DbConfigTest extends TestCase
{
    public function testSandboxOverrideSelectsSandboxDb(): void
    {
        if (\defined('SANDBOX') && SANDBOX) {
            self::markTestSkipped('process runs with SANDBOX=true; override state is not isolatable');
        }
        $config = ['db' => ['type' => 'pgsql'], 'sandbox_db' => ['type' => 'sqlite', 'path' => 'sandbox.sqlite']];
        $db = new DbConfig(static fn(): array => $config, ['type' => 'default']);

        self::assertSame(['type' => 'pgsql'], $db->getDbConfig());
        $db->enableSandboxMode();
        self::assertTrue($db->isSandboxMode());
        self::assertSame(['type' => 'sqlite', 'path' => 'sandbox.sqlite'], $db->getDbConfig());
        $db->disableSandboxMode();
        self::assertFalse($db->isSandboxMode());
        self::assertSame(['type' => 'pgsql'], $db->getDbConfig());
    }

    public function testSandboxWithoutConfiguredDbFallsBackToSqlite(): void
    {
        $db = new DbConfig(static fn(): array => [], ['type' => 'default']);
        $db->enableSandboxMode();

        self::assertSame(
            ['type' => 'sqlite', 'path' => \constant('BP') . 'sandbox.db.sqlite'],
            $db->getDbConfig()
        );
    }

    public function testEmptyConfigUsesDefaultDbUnlessProcessSandboxForcesSqlite(): void
    {
        $db = new DbConfig(static fn(): array => [], ['type' => 'default']);

        if (\defined('SANDBOX') && SANDBOX) {
            self::assertSame(
                ['type' => 'sqlite', 'path' => \constant('BP') . 'sandbox.db.sqlite'],
                $db->getDbConfig()
            );

            return;
        }
        self::assertSame(['type' => 'default'], $db->getDbConfig());
    }
}
