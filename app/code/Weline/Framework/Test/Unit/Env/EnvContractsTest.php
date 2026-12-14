<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Env;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Env\Console\Env\Install;
use Weline\Framework\Env\Service\EnvChecker;
use Weline\Framework\Env\Service\ExtensionInstallStrategyMap;

/**
 * Aggregated contract suite (merged from 4 *ContractTest files).
 * Observe one overall pass/fail via testAllEnvContractsPass().
 */
final class EnvContractsTest extends TestCase
{
    public function testAllEnvContractsPass(): void
    {
        $failures = [];
        foreach ($this->contractChecks() as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $failures[] = $name . ": " . $e->getMessage();
            }
        }
        self::assertSame([], $failures, implode("\n", $failures));
    }

    /** @return array<string, callable(): void> */
    private function contractChecks(): array
    {
        return [
            'EnvCheckerDatabaseDriverRequirement::testCheckerResolvesDriverByConfiguredDatabaseType' => function () {
            $this->assert_EnvCheckerDatabaseDriverRequirement_testCheckerResolvesDriverByConfiguredDatabaseType();
        },
            'InstallPhpPcntlConfigure::testRequiredExtensionsAlwaysIncludePcntl' => function () {
            $this->assert_InstallPhpPcntlConfigure_testRequiredExtensionsAlwaysIncludePcntl();
        },
            'InstallPhpSodiumConfigure::testRequiredExtensionsAlwaysIncludeSodium' => function () {
            $this->assert_InstallPhpSodiumConfigure_testRequiredExtensionsAlwaysIncludeSodium();
        },
            'InstallPhpSodiumConfigure::testFrameworkEnvRequirementsDeclareSodium' => function () {
            $this->assert_InstallPhpSodiumConfigure_testFrameworkEnvRequirementsDeclareSodium();
        },
            'InstallPhpSodiumConfigure::testConfigurePhpIniRequiresSodium' => function () {
            $this->assert_InstallPhpSodiumConfigure_testConfigurePhpIniRequiresSodium();
        },
            'InstallPhpIniMemoryFloor::testConfigureRewritesEveryMemoryLimitToCliFloor' => function () {
            $this->assert_InstallPhpIniMemoryFloor_testConfigureRewritesEveryMemoryLimitToCliFloor();
        },
            'InstallPhpIniSourceCompile::testApplyCreatesPhpIniWhenSourceCompileProvidesNone' => function () {
            $this->assert_InstallPhpIniSourceCompile_testApplyCreatesPhpIniWhenSourceCompileProvidesNone();
        },
            'InstallPhpIniSourceCompile::testApplyStillCopiesPhpIniDevelopmentWhenPresent' => function () {
            $this->assert_InstallPhpIniSourceCompile_testApplyStillCopiesPhpIniDevelopmentWhenPresent();
        },
            'InstallPhpSodiumConfigure::testPeclPackageNameMapsSodiumToLibsodium' => function () {
            $this->assert_InstallPhpSodiumConfigure_testPeclPackageNameMapsSodiumToLibsodium();
        },
            'InstallPhpSodiumConfigure::testInstallBashDoesNotTreatExtensionsKeyAsExtension' => function () {
            $this->assert_InstallPhpSodiumConfigure_testInstallBashDoesNotTreatExtensionsKeyAsExtension();
        },
            'InstallRebuildPhpSafety::testEnvInstallSkipsRebuildWhenAptBusy' => function () {
            $this->assert_InstallRebuildPhpSafety_testEnvInstallSkipsRebuildWhenAptBusy();
        },
            'InstallRebuildPhpSafety::testInstallBashRebuildBacksUpBeforeReplace' => function () {
            $this->assert_InstallRebuildPhpSafety_testInstallBashRebuildBacksUpBeforeReplace();
        },
        ];
    }

private function assert_EnvCheckerDatabaseDriverRequirement_testCheckerResolvesDriverByConfiguredDatabaseType(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Env/Service/EnvChecker.php');
    self::assertStringContainsString('resolveDatabaseDriverExtensions', $src);
    self::assertStringContainsString('resolveConfiguredDatabaseType', $src);
    self::assertStringContainsString('当前库类型不需要，已降为推荐', $src);
    self::assertStringContainsString("'pgsql'", $src);
    self::assertStringContainsString("'mysql'", $src);
    self::assertTrue(class_exists(EnvChecker::class));
}

private function assert_InstallPhpPcntlConfigure_testRequiredExtensionsAlwaysIncludePcntl(): void
{
    $bash = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/bin/install.bash');
    self::assertStringContainsString('exts="$exts pcntl opcache sodium"', $bash);
    self::assertStringContainsString('pcntl)      echo "--enable-pcntl"', $bash);
    self::assertStringContainsString('WLS/多进程', $bash);
}

private function assert_InstallPhpSodiumConfigure_testRequiredExtensionsAlwaysIncludeSodium(): void
{
    $bash = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/bin/install.bash');
    self::assertStringContainsString('exts="$exts pcntl opcache sodium"', $bash);
    self::assertStringContainsString('sodium)     echo "--with-sodium"', $bash);
    self::assertStringContainsString('libsodium-dev', $bash);
    self::assertStringContainsString('--with-sodium=$brew_prefix/opt/libsodium', $bash);
}

private function assert_InstallPhpSodiumConfigure_testFrameworkEnvRequirementsDeclareSodium(): void
{
    $req = require '/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Env/env/requirements.php';
    self::assertIsArray($req);
    self::assertContains('sodium', $req['extensions'] ?? []);
}

private function assert_InstallPhpSodiumConfigure_testConfigurePhpIniRequiresSodium(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php');
    self::assertMatchesRegularExpression("/getFrameworkRequiredExtensions\\(\\)[\\s\\S]*?'sodium'/", $src);
}

private function assert_InstallPhpIniMemoryFloor_testConfigureRewritesEveryMemoryLimitToCliFloor(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php');
    self::assertStringContainsString('INSTALLED_MEMORY_LIMIT', $src);
    self::assertStringContainsString("'2048M'", $src);
    self::assertStringContainsString('function applyInstalledMemoryLimit', $src);
    self::assertStringContainsString('function ensurePhpAndCliIniPair', $src);
    self::assertStringContainsString('function writeCliIniBeside', $src);
    self::assertStringContainsString('php-cli.ini', $src);
    self::assertStringNotContainsString('PhpCliRuntimePreflight', $src);
    self::assertStringNotContainsString('memory_limit = 512M', $src);
}

private function assert_InstallPhpIniSourceCompile_testApplyCreatesPhpIniWhenSourceCompileProvidesNone(): void
{
    // Linux 源码编译 PHP 的 make install 不会把 php.ini-development 拷进 prefix：
    // prefix 下 php.ini / php.ini-development 都不存在。apply() 必须自建最小 php.ini，
    // 否则 memory_limit=2048M 静默不落地，CLI 停在编译默认 128M（gzdecode 种子快照必爆）。
    require_once '/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php';
    $base = sys_get_temp_dir() . '/weline-cfgini-src-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $phpDir = $base . '/php';
    mkdir($phpDir . '/conf.d', 0777, true);

    $apply = function () use ($base, $phpDir): void {
        (new \ConfigurePhpIni($base, $phpDir))->apply(['PHP_FUNCTIONS' => 'exec']);
    };

    try {
        $apply();
        $iniPath = $phpDir . '/php.ini';
        self::assertFileExists($iniPath, 'apply() must create php.ini even when source compile ships no ini template');
        $content = (string) file_get_contents($iniPath);
        self::assertStringContainsString('memory_limit = 2048M', $content);
        $cli = (string) file_get_contents($phpDir . '/php-cli.ini');
        self::assertStringContainsString('memory_limit = 2048M', $cli, 'php-cli.ini sibling must carry the same memory floor');
    } finally {
        $this->removeDirTree($base);
    }
}

private function assert_InstallPhpIniSourceCompile_testApplyStillCopiesPhpIniDevelopmentWhenPresent(): void
{
    // 既有行为回归保护：prefix 自带 php.ini-development 时仍优先拷贝它（保留发行版完整注释）。
    require_once '/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php';
    $base = sys_get_temp_dir() . '/weline-cfgini-dev-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $phpDir = $base . '/php';
    mkdir($phpDir . '/conf.d', 0777, true);
    file_put_contents($phpDir . '/php.ini-development', "[PHP]\n; distro template marker\nmemory_limit = 128M\n");

    try {
        (new \ConfigurePhpIni($base, $phpDir))->apply(['PHP_FUNCTIONS' => 'exec']);
        $content = (string) file_get_contents($phpDir . '/php.ini');
        self::assertStringContainsString('distro template marker', $content, 'php.ini must derive from php.ini-development when present');
        self::assertStringContainsString('memory_limit = 2048M', $content, 'stock 128M must be rewritten');
    } finally {
        $this->removeDirTree($base);
    }
}

private function removeDirTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

private function assert_InstallPhpSodiumConfigure_testPeclPackageNameMapsSodiumToLibsodium(): void
{
    $map = new ExtensionInstallStrategyMap();
    self::assertSame('libsodium', $map->getPeclPackageName('sodium'));
    self::assertSame('event', $map->getPeclPackageName('event'));
}

private function assert_InstallPhpSodiumConfigure_testInstallBashDoesNotTreatExtensionsKeyAsExtension(): void
{
    $bash = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/bin/install.bash');
    self::assertStringContainsString("grep -Ev '^(extensions|recommended_extensions)\$'", $bash);
    // Dry-run collector: key name must not appear in required ext set.
    $tmp = sys_get_temp_dir() . '/weline-sodium-ext-list-' . getmypid() . '.sh';
    $snippet = <<<'SH'
    ROOT=__ROOT__
    eval "$(sed -n '/^get_required_php_extensions()/,/^}/p' "$ROOT/bin/install.bash")"
    get_required_php_extensions | tr '\n' ' '
    SH;
    $snippet = str_replace('__ROOT__', '/Users/weline/Project/Official/框架', $snippet);
    file_put_contents($tmp, $snippet);
    $out = (string) shell_exec('bash ' . escapeshellarg($tmp) . ' 2>/dev/null');
    @unlink($tmp);
    self::assertStringContainsString('sodium', $out);
    self::assertStringNotContainsString(' extensions ', ' ' . $out . ' ');
}

private function assert_InstallRebuildPhpSafety_testEnvInstallSkipsRebuildWhenAptBusy(): void
{
    $src = (string) file_get_contents('/Users/weline/Project/Official/框架/app/code/Weline/Framework' . '/Env/Console/Env/Install.php');
    self::assertStringContainsString('isLinuxPackageManagerBusy', $src);
    self::assertStringContainsString('跳过自动 --rebuild-php', $src);
    self::assertStringContainsString('/var/lib/dpkg/lock-frontend', $src);
    self::assertTrue(method_exists(Install::class, 'tip'));
}

private function assert_InstallRebuildPhpSafety_testInstallBashRebuildBacksUpBeforeReplace(): void
{
    $root = '/Users/weline/Project/Official/框架';
    $bashPath = $root . '/bin/install.bash';
    self::assertFileExists($bashPath);
    $bash = (string) file_get_contents($bashPath);
    self::assertStringContainsString('linux_package_manager_busy', $bash);
    self::assertStringContainsString('restore_php_rebuild_backup', $bash);
    self::assertStringContainsString('Moving existing PHP aside for rebuild', $bash);
    self::assertStringContainsString('Refusing --rebuild-php so the existing PHP', $bash);
    self::assertStringNotContainsString('Removing existing PHP at $dest (--rebuild-php) to recompile', $bash);
}
}
