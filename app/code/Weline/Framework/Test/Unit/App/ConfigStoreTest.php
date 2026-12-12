<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\ConfigStore;

/**
 * P11 第十批：ConfigStore 持有 env 文件覆盖与持久/运行时/有效配置。
 */
final class ConfigStoreTest extends TestCase
{
    public function testEnvFileOverrideIsProcessState(): void
    {
        $store = new ConfigStore('/default/env.php');
        self::assertSame('/default/env.php', $store->envFile());
        $store->useEnvFile('/other/env.php');
        self::assertSame('/other/env.php', $store->envFile());
        $store->useEnvFile('  ');
        self::assertSame('/default/env.php', $store->envFile(), 'Blank override falls back to default.');
        $store->useEnvFile('/other/env.php');
        $store->resetEnvFile();
        self::assertSame('/default/env.php', $store->envFile());
    }

    public function testRebuildMergesRuntimeOverPersistent(): void
    {
        $store = new ConfigStore('/env.php', ['default' => true, 'db' => ['type' => 'pgsql']]);
        self::assertSame(
            ['default' => true, 'db' => ['type' => 'pgsql']],
            $store->rebuild(),
            'Empty persistent config uses the default config.'
        );

        $store->setPersistent(['db' => ['type' => 'pgsql', 'host' => 'db']]);
        $store->mergeRuntime(['db' => ['host' => 'runtime']]);
        self::assertSame(['db' => ['type' => 'pgsql', 'host' => 'runtime']], $store->rebuild());
        self::assertSame($store->rebuild(), $store->effective());

        $store->clearRuntime();
        self::assertSame(['db' => ['type' => 'pgsql', 'host' => 'db']], $store->rebuild());
    }

    public function testAssignValueWritesNestedKeys(): void
    {
        $store = new ConfigStore('/env.php');
        $config = [];
        $store->assignValue($config, 'db.master.host', '127.0.0.1');
        $store->assignValue($config, 'flag', true);
        self::assertSame(['db' => ['master' => ['host' => '127.0.0.1']], 'flag' => true], $config);
    }

    public function testRememberedBagKeepsLegacyIssetSemantics(): void
    {
        $store = new ConfigStore('/env.php');
        self::assertNull($store->remembered('cache'));
        $store->clearRemembered();
        self::assertNull($store->remembered('cache'));
    }
}
