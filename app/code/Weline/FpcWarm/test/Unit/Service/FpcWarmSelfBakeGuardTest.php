<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmEnvProfile;

/**
 * 自烘焙门禁：烘焙档案指向本机库时，线上不得把站点当烘焙执行端。
 *
 * 契约（用户裁决）：烘焙由协助方完成；线上不再重复烘焙，
 * 只有确实没有协助方时才显式开 fpc_warm.self_bake_enabled=1 由站点兜底。
 */
final class FpcWarmSelfBakeGuardTest extends TestCase
{
    public function testSameDatabaseOnSameHostIsSelfBake(): void
    {
        self::assertTrue(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'weline_changanhanfu_com'],
            ['hostname' => '127.0.0.1', 'hostport' => '3306', 'database' => 'weline_changanhanfu_com']
        ));
    }

    public function testSameDatabaseReachedThroughLoopbackIsSelfBake(): void
    {
        // 协助方用隧道时目标库也会写成回环地址；同库名即同一套数据，按自烘焙处理。
        self::assertTrue(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => 'localhost', 'name' => 'weline_changanhanfu_com'],
            ['hostname' => '10.0.0.8', 'database' => 'weline_changanhanfu_com']
        ));
    }

    public function testSameDatabaseNameOnAnotherHostIsNotSelfBake(): void
    {
        // 协助方：本机库是克隆库，与线上库同名但不同主机 —— 必须放行。
        self::assertTrue(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '10.0.0.8', 'name' => 'site_clone'],
            ['hostname' => '127.0.0.1', 'database' => 'site_clone']
        ));
        self::assertFalse(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '10.0.0.8', 'name' => 'site_clone'],
            ['hostname' => '10.0.0.9', 'database' => 'site_clone']
        ));
    }

    public function testSameNameAndLoopbackHostButDifferentEngineIsNotSelfBake(): void
    {
        // 协助方走隧道：目标库 127.0.0.1:3306/mysql，本机 127.0.0.1:5432/pgsql。
        self::assertFalse(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'shared_name', 'type' => 'mysql'],
            ['hostname' => '127.0.0.1', 'hostport' => '5432', 'database' => 'shared_name', 'type' => 'pgsql']
        ));
    }

    public function testDifferentDatabaseNameIsNeverSelfBake(): void
    {
        self::assertFalse(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '127.0.0.1', 'name' => 'weline_changanhanfu_com'],
            ['hostname' => '127.0.0.1', 'database' => 'mig_clone_productcurrent']
        ));
    }

    public function testIncompleteDatabaseIdentityIsNotSelfBake(): void
    {
        self::assertFalse(FpcWarmEnvProfile::matchesOwnDatabase([], []));
        self::assertFalse(FpcWarmEnvProfile::matchesOwnDatabase(
            ['host' => '127.0.0.1', 'name' => ''],
            ['hostname' => '127.0.0.1', 'database' => 'site']
        ));
    }

    public function testSelfBakeSwitchDefaultsOff(): void
    {
        self::assertFalse(FpcWarmEnvProfile::selfBakeEnabled());
    }
}
