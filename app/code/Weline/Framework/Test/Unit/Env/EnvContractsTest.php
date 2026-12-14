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
            'InstallPhpIniStaticExt::testApplyOmitsLoadLinesWhenSharedObjectMissing' => function () {
            $this->assert_InstallPhpIniStaticExt_testApplyOmitsLoadLinesWhenSharedObjectMissing();
        },
            'InstallPhpExeResolution::testInstallBashNeverTreatsDirectoryAsPhpBinary' => function () {
            $this->assert_InstallPhpExeResolution_testInstallBashNeverTreatsDirectoryAsPhpBinary();
        },
            'InstallPhpSodiumConfigure::testPeclPackageNameMapsSodiumToLibsodium' => function () {
            $this->assert_InstallPhpSodiumConfigure_testPeclPackageNameMapsSodiumToLibsodium();
        },
            'InstallPhpSodiumConfigure::testInstallBashDoesNotTreatExtensionsKeyAsExtension' => function () {
            $this->assert_InstallPhpSodiumConfigure_testInstallBashDoesNotTreatExtensionsKeyAsExtension();
        },
            'InstallPhpIniSourceCompile::testApplyOverwritesStalePhpCliIniBesidePrimary' => function () {
            $this->assert_InstallPhpIniSourceCompile_testApplyOverwritesStalePhpCliIniBesidePrimary();
        },
            'PhpExtensionIniEnablerNoDoubleLoad::testEnableWritesIniOrDropinNotBoth' => function () {
            $this->assert_PhpExtensionIniEnablerNoDoubleLoad_testEnableWritesIniOrDropinNotBoth();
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
    // 模拟 Linux 源码编译的真实扩展目录布局（含共享扩展 .so）
    $extDir = $phpDir . '/lib/php/extensions/no-debug-non-zts-99999999';
    mkdir($extDir, 0777, true);
    touch($extDir . '/brotli.so');
    touch($extDir . '/opcache.so');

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
        if (DIRECTORY_SEPARATOR !== '\\') {
            // Linux 真身布局：extension_dir 必须解析到 lib/php/extensions/<api>，不是 Windows 语义的 <prefix>/ext
            self::assertStringContainsString('extension_dir = "' . $extDir . '"', $content, 'extension_dir must resolve to the real lib/php/extensions dir');
            self::assertStringNotContainsString($phpDir . '/ext"', $content, 'Windows-style <prefix>/ext must not leak into Linux ini');
            // opcache.so 存在（共享编译）→ zend_extension 行必须写
            self::assertMatchesRegularExpression('/^zend_extension\s*=\s*opcache\s*$/mi', $content, 'shared opcache.so present: zend_extension line required');
        }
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

private function assert_InstallPhpIniStaticExt_testApplyOmitsLoadLinesWhenSharedObjectMissing(): void
{
    // 静态编译布局（.so 全不在扩展目录）：写 extension= / zend_extension= 只会给每个进程
    // 制造 "Unable to load dynamic library" / "Failed loading Zend extension" 启动噪音，
    // 加载行必须省略（brotli 等 PECL 扩展后装时由 PhpInstallIniOptimizer 按 .so 存在性补写）。
    require_once '/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php';
    $base = sys_get_temp_dir() . '/weline-cfgini-static-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $phpDir = $base . '/php';
    mkdir($phpDir . '/conf.d', 0777, true);
    mkdir($phpDir . '/lib/php/extensions/no-debug-non-zts-99999999', 0777, true); // 空目录：无任何 .so

    try {
        (new \ConfigurePhpIni($base, $phpDir))->apply(['PHP_FUNCTIONS' => 'exec']);
        $content = (string) file_get_contents($phpDir . '/php.ini');
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::assertDoesNotMatchRegularExpression('/^zend_extension\s*=\s*["\']?(?:.*[\/\\\\])?opcache(?:\.so)?["\']?\s*$/mi', $content, 'no opcache.so: zend_extension load line must be omitted');
            self::assertDoesNotMatchRegularExpression('/^extension\s*=\s*brotli\s*$/mi', $content, 'no brotli.so yet: extension load line must be omitted');
        }
        self::assertStringContainsString('memory_limit = 2048M', $content);
    } finally {
        $this->removeDirTree($base);
    }
}

private function assert_InstallPhpExeResolution_testInstallBashNeverTreatsDirectoryAsPhpBinary(): void
{
    // bash -x 对目录同样为真，而 PHP 源码安装的 prefix 必有 <prefix>/php/（PEAR man 目录）：
    // 可执行位测试必须排除目录，否则 php_exe 解析成目录，php -m 空输出，
    // pdo_mysql 检查恒假阴性 → 每次安装都触发 30 分钟的无谓重编（fcdc 2026-12-14 实证）。
    $bash = (string) file_get_contents('/Users/weline/Project/Official/框架' . '/bin/install.bash');
    self::assertStringNotContainsString('[[ -x "$dest/php" ]] && php_exe="$dest/php"', $bash, 'bare -x on $dest/php is the directory trap');
    self::assertStringNotContainsString('[[ -x "$dest/php.exe" ]] && php_exe="$dest/php.exe"', $bash);
    self::assertStringNotContainsString('[[ -x "$dest/bin/php" ]] && php_exe="$dest/bin/php"', $bash);
    self::assertStringNotContainsString('[[ -x "$dest/bin/php.exe" ]] && php_exe="$dest/bin/php.exe"', $bash);
    self::assertStringContainsString('! -d "$dest/php"', $bash, 'php_exe resolution must exclude directories');
}

private function assert_InstallPhpIniSourceCompile_testApplyOverwritesStalePhpCliIniBesidePrimary(): void
{
    // PHP CLI 优先读 php-cli.ini。首装（bug 修复前）落下的毒 php-cli.ini——错误
    // extension_dir + 39 条静态扩展加载行——会让重装的全新 php.ini 全部失效：
    // php -m 永远找不到 brotli，安装死循环（fcdc round-4 实证）。
    // 主对（php.ini 兄弟）php-cli.ini 必须被完全覆盖，不得只补 memory_limit。
    require_once '/Users/weline/Project/Official/框架' . '/setup/server_installer/ConfigurePhpIni.php';
    $base = sys_get_temp_dir() . '/weline-cfgini-clistale-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $phpDir = $base . '/php';
    mkdir($phpDir . '/conf.d', 0777, true);
    $extDir = $phpDir . '/lib/php/extensions/no-debug-non-zts-99999999';
    mkdir($extDir, 0777, true);
    touch($extDir . '/opcache.so');
    // 毒 php-cli.ini：首装错误 extension_dir + 静态扩展加载行噪音
    file_put_contents($phpDir . '/php-cli.ini', "[PHP]\nextension_dir = \"" . $phpDir . "/ext\"\nextension=xmlreader\nextension=xsl\nzend_extension=opcache\nmemory_limit = 128M\n");

    try {
        (new \ConfigurePhpIni($base, $phpDir))->apply(['PHP_FUNCTIONS' => 'exec']);
        $cli = (string) file_get_contents($phpDir . '/php-cli.ini');
        self::assertStringNotContainsString($phpDir . '/ext"', $cli, 'stale php-cli.ini wrong extension_dir must be overwritten');
        self::assertStringContainsString('memory_limit = 2048M', $cli);
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::assertStringContainsString('extension_dir = "' . $extDir . '"', $cli, 'php-cli.ini must carry the resolved real extension dir');
            self::assertDoesNotMatchRegularExpression('/^extension\s*=\s*xmlreader\s*$/mi', $cli, 'static ext load line noise must be purged from php-cli.ini');
            self::assertDoesNotMatchRegularExpression('/^extension\s*=\s*xsl\s*$/mi', $cli);
        }
    } finally {
        $this->removeDirTree($base);
    }
}

private function assert_PhpExtensionIniEnablerNoDoubleLoad_testEnableWritesIniOrDropinNotBoth(): void
{
    // fcdc round-5 实证：php.ini 与 conf.d/weline-brotli.ini 同时落下 extension=brotli，
    // PHP 两个渠道都加载 → 每个进程启动 "Module already loaded" 噪音。
    // ini-files 渠道成功时 drop-in 必须不再携带加载行（重复加载源），
    // 历史遗留的自动生成 drop-in 加载行也必须清掉。
    $base = sys_get_temp_dir() . '/weline-inienabler-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $iniDir = $base . '/ini';
    $scanDir = $base . '/conf.d';
    mkdir($iniDir, 0777, true);
    mkdir($scanDir, 0777, true);
    $phpIni = $iniDir . '/php.ini';
    file_put_contents($phpIni, "[PHP]\n");
    // 历史遗留 drop-in：上一轮已写过加载行
    file_put_contents($scanDir . '/weline-testext.ini', "; generated by Weline PhpExtensionIniEnabler\nextension=testext\n");

    try {
        $enabler = new \Weline\Framework\Env\Service\PhpExtensionIniEnabler();
        $result = $enabler->enable(
            'testext',
            static fn(): bool => true, // probe 已通过：只断言文件层行为
            [],
            ['ini_files' => [$phpIni], 'scan_dir' => $scanDir]
        );
        self::assertTrue($result['success'], $result['message']);
        $iniContent = (string) file_get_contents($phpIni);
        self::assertMatchesRegularExpression('/^extension=testext\s*$/mi', $iniContent, 'php.ini must carry the load line');
        $dropin = $scanDir . '/weline-testext.ini';
        if (is_file($dropin)) {
            $dropinContent = (string) file_get_contents($dropin);
            self::assertDoesNotMatchRegularExpression('/^extension=testext\s*$/mi', $dropinContent, 'drop-in must not duplicate the load line once ini-files channel owns it');
        }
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
