<?php
declare(strict_types=1);

namespace Weline\Ai\Service;

use RuntimeException;

/**
 * AI Agent 桌面 APP 打包器
 *
 * 将「框架 + AI 模块依赖闭包」打包为 macOS / Windows / Linux 三端可下载运行时：
 * - 依赖闭包：从种子模块的 etc/module.php requires 递归解析
 * - 运行时：runtime/php-<os>/ 提供 PHP；缺失时可按平台下载 static-php-cli 运行时
 * - 数据库：生成 sqlite 版 env.php，免外部 DB
 * - 更新：产出 latest.json 更新清单，启动器每次启动检查并提示自更新
 */
class AppPackager
{
    /** 依赖闭包种子：Agent 前端聊天（Weline_Agent）+ AI 能力（Weline_Ai） */
    private const SEED_MODULES = ['Weline_Agent', 'Weline_Ai'];

    /** 基础设施种子：bin/w、bin/server 运行时硬依赖（不属于业务闭包但必须随包） */
    private const INFRA_MODULES = [
        'Weline_Server',
        // Weline_Framework\Controller\Api\{BinQuery,QueryBin,Stream,CspPolicy}
        // 是指向 Weline\Frontend\* 的 deprecated shim，路由扫描反射即 fatal；
        // Weline_Frontend 未被任何模块 requires 声明，但属于框架硬依赖。
        'Weline_Frontend',
    ];

    /** 拷贝模块时排除的目录（运行时不需要） */
    private const EXCLUDE_DIRS = ['test', 'tests', '.git', 'node_modules'];

    /** 整目录拷贝的顶层运行时目录（pub/generated 走定制裁剪，不在此列） */
    private const TOP_DIRS = ['bin', 'vendor'];

    /** 顶层运行时文件 */
    private const TOP_FILES = ['composer.json', 'composer.lock'];

    private string $bp;

    public function __construct(?string $bp = null)
    {
        $this->bp = rtrim($bp ?? (defined('BP') ? BP : dirname(__DIR__, 5)), '/');
    }

    public function basePath(): string
    {
        return $this->bp;
    }

    /**
     * 解析模块依赖闭包
     *
     * @return string[] 模块名列表（如 Weline_Framework）
     */
    public function resolveModuleClosure(array $seeds = self::SEED_MODULES): array
    {
        $closure = [];
        $queue = array_merge($seeds, self::INFRA_MODULES);
        while ($queue) {
            $name = array_shift($queue);
            if (isset($closure[$name])) {
                continue;
            }
            $dir = $this->moduleDir($name);
            if ($dir === null) {
                throw new RuntimeException("模块不存在或无法定位: {$name}");
            }
            $closure[$name] = $dir;
            $requires = $this->moduleRequires($dir);
            foreach ($requires as $dep) {
                if (!isset($closure[$dep])) {
                    $queue[] = $dep;
                }
            }
        }
        return $closure;
    }

    /** 模块名 → app/code 下目录（Weline_Ai → app/code/Weline/Ai；多段名依次尝试 A/B、A_B、A） */
    public function moduleDir(string $module): ?string
    {
        if (!str_starts_with($module, 'Weline_')) {
            return null;
        }
        $rel = substr($module, 7);
        $parts = explode('_', $rel);
        $candidates = [];
        if (count($parts) > 1) {
            $candidates[] = implode('/', $parts);   // A/B
            $candidates[] = implode('_', $parts);   // A_B
            $candidates[] = $parts[0];              // A
        } else {
            $candidates[] = $rel;
        }
        foreach ($candidates as $c) {
            $path = $this->bp . '/app/code/Weline/' . $c;
            if (is_dir($path)) {
                return $path;
            }
        }
        return null;
    }

    private function moduleRequires(string $moduleDir): array
    {
        $file = $moduleDir . '/etc/module.php';
        if (!is_file($file)) {
            return [];
        }
        $conf = include $file;
        $requires = $conf['requires'] ?? [];
        $deps = [];
        foreach ((array)$requires as $k => $v) {
            // 两种写法：'Weline_X' => '*'（键=模块名）或裸值列表
            $deps[] = is_string($k) && str_starts_with($k, 'Weline_') ? $k : (string)$v;
        }
        return array_values(array_filter($deps, fn($d) => str_starts_with($d, 'Weline_')));
    }

    /**
     * 构建全部（或指定）平台包
     *
     * @param array $opts [
     *   'os' => 'mac|win|linux|all',
     *   'version' => 'x.y.z',
     *   'out' => 输出目录（默认 var/app_dist），
     *   'update_url' => 更新清单绝对 URL（默认按站点域名推导，可后续覆盖），
     *   'php_mac'/'php_win'/'php_linux' => PHP runtime 目录（含 bin/php），
     *   'php_download' => bool，runtime 缺失时尝试下载 static-php-cli,
     *   'arch' => 'auto|aarch64|x86_64',
     * ]
     * @return array 构建报告
     */
    public function build(array $opts = []): array
    {
        $osOpt = strtolower((string)($opts['os'] ?? 'all'));
        $oses = $osOpt === 'all' ? ['mac', 'win', 'linux'] : [$osOpt];
        foreach ($oses as $os) {
            if (!in_array($os, ['mac', 'win', 'linux'], true)) {
                throw new RuntimeException("不支持的 os: {$os}");
            }
        }
        $version = (string)($opts['version'] ?? $this->detectVersion());
        $opts['update_url'] = $this->resolveUpdateUrl($opts);
        $outDir = rtrim((string)($opts['out'] ?? $this->bp . '/var/app_dist'), '/');
        if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            throw new RuntimeException("无法创建输出目录: {$outDir}");
        }

        $report = ['version' => $version, 'out' => $outDir, 'packages' => [], 'warnings' => []];
        if ($opts['update_url'] === '') {
            $report['warnings'][] = '未配置 update_url（--update-url 或 WELINE_APP_UPDATE_URL），桌面端自更新检查不可用';
        }
        $manifestEntries = [];

        foreach ($oses as $os) {
            $entry = $this->buildOne($os, $version, $outDir, $opts, $report['warnings']);
            $report['packages'][$os] = $entry;
            $manifestEntries[$os] = $entry['manifest'];
        }

        $this->writeManifest($outDir, $version, $manifestEntries, (string)($opts['notes'] ?? ''));
        $this->pruneOldArtifacts($outDir, $version);
        return $report;
    }

    /**
     * 产物按版本累积（单版本三平台约 700MB+），历史版本归档删除，
     * 防止 var/app_dist 无限增长。保留最新两个版本 + 本次构建版本。
     */
    private function pruneOldArtifacts(string $outDir, string $currentVersion): void
    {
        $versions = [];
        foreach ((array)\glob($outDir . '/WelineAgent-*') ?: [] as $file) {
            if (!\is_file($file)) {
                continue;
            }
            if (\preg_match('/WelineAgent-(\d+\.\d+\.\d+)/', \basename($file), $m) !== 1) {
                continue;
            }
            $versions[$m[1]][] = $file;
        }
        if ($versions === []) {
            return;
        }
        \uksort($versions, 'version_compare');
        $keep = \array_slice(\array_keys($versions), -2);
        if (!\in_array($currentVersion, $keep, true)) {
            $keep[] = $currentVersion;
        }
        $keepMap = \array_fill_keys($keep, true);
        foreach ($versions as $ver => $files) {
            if (isset($keepMap[$ver])) {
                continue;
            }
            foreach ($files as $f) {
                @\unlink($f);
            }
        }
    }

    /**
     * 解析更新清单 URL：--update-url → WELINE_APP_UPDATE_URL 环境变量 →
     * Web 构建上下文按当前 Host 推导（pub/downloads/agent-app/latest.json）。
     */
    private function resolveUpdateUrl(array $opts): string
    {
        $url = trim((string)($opts['update_url'] ?? ''));
        if ($url !== '') {
            return $url;
        }
        $env = getenv('WELINE_APP_UPDATE_URL');
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }
        $host = (string)(\Weline\Framework\Env\WelineEnv::server('HTTP_HOST', '') ?? '');
        if ($host !== '') {
            $httpsFlag = (string)(\Weline\Framework\Env\WelineEnv::server('HTTPS', '') ?? '');
            $https = ($httpsFlag !== '' && $httpsFlag !== 'off')
                || ((\Weline\Framework\Env\WelineEnv::server('HTTP_X_FORWARDED_PROTO', '') ?? '') === 'https');
            return ($https ? 'https' : 'http') . '://' . $host . '/downloads/agent-app/latest.json';
        }
        return '';
    }

    private function detectVersion(): string
    {
        // 优先 AI 模块版本，其次框架根 composer 版本，最后时间戳版本
        foreach (['Weline_Ai', 'Weline_Agent', 'Weline_Framework'] as $m) {
            $dir = $this->moduleDir($m);
            if ($dir) {
                $conf = @include $dir . '/etc/module.php';
                if (!empty($conf['version'])) {
                    return (string)$conf['version'];
                }
            }
        }
        return '1.0.' . date('Ymd');
    }

    private function buildOne(string $os, string $version, string $outDir, array $opts, array &$warnings): array
    {
        $closure = $this->resolveModuleClosure();
        $stage = $outDir . '/.stage-' . $os;
        $this->rrmDir($stage);
        mkdir($stage, 0775, true);

        // 1) 模块闭包
        $codeRoot = $this->bp . '/app/code/Weline/';
        foreach ($closure as $name => $dir) {
            $rel = substr($dir, strlen($codeRoot));
            $this->copyTree($dir, $stage . '/app/code/Weline/' . $rel, self::EXCLUDE_DIRS);
        }
        // app/ 顶层运行时文件（autoload/bootstrap 必需；design 主题稿 400M+ 与 agent 无关，排除）
        foreach (['autoload.php', 'bootstrap.php'] as $f) {
            $src = $this->bp . '/app/' . $f;
            if (is_file($src)) {
                @mkdir($stage . '/app', 0775, true);
                copy($src, $stage . '/app/' . $f);
            }
        }
        // app/i18n 语言包源（体积小，i18n 运行时需要）
        $i18nSrc = $this->bp . '/app/i18n';
        if (is_dir($i18nSrc)) {
            $this->copyTree($i18nSrc, $stage . '/app/i18n', self::EXCLUDE_DIRS);
        }
        // app/etc 必要配置（env.php 由模板生成，env.sample/wls-project 拷贝）
        // modules.php / module_dependencies.php 属于模块注册产物：不随包携带——
        // 携带构建机的已安装状态（status/setup_version）会让首启跳过 Install
        // 数据脚本（默认网站、系统配置等种子），首启 setup:upgrade 会从零注册重建。
        @mkdir($stage . '/app/etc', 0775, true);
        foreach (['env.sample.php', 'wls-project.json'] as $f) {
            $src = $this->bp . '/app/etc/' . $f;
            if (is_file($src)) {
                $this->copyWithPathRewrite($src, $stage . '/app/etc/' . $f);
            }
        }
        $this->writeEnvPhp($stage);

        // 2) 顶层运行时目录与文件（pub/generated 定制裁剪，见下）
        foreach (self::TOP_DIRS as $d) {
            $src = $this->bp . '/' . $d;
            if (is_dir($src)) {
                $this->copyTree($src, $stage . '/' . $d, ['.git', 'node_modules']);
            } else {
                $warnings[] = "顶层目录缺失，已跳过: {$d}";
            }
        }
        foreach (self::TOP_FILES as $f) {
            if (is_file($this->bp . '/' . $f)) {
                copy($this->bp . '/' . $f, $stage . '/' . $f);
            }
        }
        $this->stagePub($stage, $closure, $warnings);
        // 不随包生成 generated/：首启 setup:upgrade 会按包内模块全集从零编译，
        // 避免构建机全量模块注册表（约 130 个模块）带入包内导致路由/命令扫描引用缺席类。

        // var 运行时目录骨架
        foreach (['var/cache', 'var/log', 'var/session', 'var/tmp'] as $vd) {
            mkdir($stage . '/' . $vd, 0775, true);
        }

        // setup/install.lock：app/bootstrap.php 的「已安装」标记。桌面包由启动器
        // setup:upgrade 完成初始化，不暴露 Web 安装向导——只落标记，不携带安装器代码。
        @mkdir($stage . '/setup', 0775, true);
        file_put_contents($stage . '/setup/install.lock', 'desktop-package' . PHP_EOL);

        // 3) PHP runtime
        $phpDir = $this->resolvePhpRuntime($os, $opts, $warnings);
        if ($phpDir !== null) {
            $target = $stage . '/runtime/php';
            mkdir(dirname($target), 0775, true);
            $this->copyTree($phpDir, $target, ['.git']);
            // 确保 php 二进制可执行（copy 不一定保留权限）
            $pb = $this->phpBinaryIn($target, $os);
            if ($pb !== null) {
                chmod($pb, 0755);
            }
            // platform_check 与实际 runtime 对齐（须在 wrapMacApp 移动目录前执行）
            $this->patchPlatformCheck($stage, $target, $os);
        } else {
            $warnings[] = "{$os}: 未提供 PHP runtime（--php-{$os} 或 extend/server/php 实体），包内将不含 runtime/php，启动器回退系统 php";
        }

        // 4) VERSION + 启动器
        file_put_contents($stage . '/VERSION', $version . PHP_EOL);
        $this->writeLauncher($stage, $os, $opts);

        // 5) 打包
        $arch = $this->detectArch($os, (string)($opts['arch'] ?? 'auto'));
        [$fileName, $absPath] = $this->archive($stage, $os, $version, $arch, $outDir);

        // 6) 清理 stage（mac 的 .app 结构在打包内部已处理）
        $this->rrmDir($stage);

        $manifest = [
            'file' => $fileName,
            'url' => 'downloads/agent-app/' . $fileName,
            'sha256' => hash_file('sha256', $absPath),
            'size' => filesize($absPath),
            'arch' => $arch,
        ];
        return ['file' => $absPath, 'name' => $fileName, 'size' => filesize($absPath), 'manifest' => $manifest];
    }

    private function resolvePhpRuntime(string $os, array $opts, array &$warnings): ?string
    {
        // 显式指定优先
        $optKey = 'php_' . $os;
        if (!empty($opts[$optKey]) && is_dir((string)$opts[$optKey])) {
            return (string)$opts[$optKey];
        }
        // --php-download：优先取可独立分发的 static-php-cli 运行时
        if (!empty($opts['php_download'])) {
            $dl = $this->downloadPhpRuntime($os, $opts, $warnings);
            if ($dl !== null) {
                return $dl;
            }
        }
        // extend/server/php 仅当其为项目内实体 runtime（非指向系统 PHP 的链接）才可分发
        $cand = $this->bp . '/extend/server/php';
        if (is_dir($cand)) {
            $bin = $this->phpBinaryIn($cand, $os);
            if ($bin !== null) {
                $real = realpath($bin);
                if ($real !== false && str_starts_with($real, $this->bp)) {
                    return $cand;
                }
                $warnings[] = "{$os}: extend/server/php 指向系统 PHP（{$real}），不可独立分发，已跳过";
            }
        }
        return null;
    }

    private function phpBinaryIn(string $dir, string $os): ?string
    {
        $names = $os === 'win' ? ['php.exe'] : ['php'];
        foreach (['bin', '.'] as $sub) {
            foreach ($names as $n) {
                $p = $dir . '/' . $sub . '/' . $n;
                if (is_file($p)) {
                    return $p;
                }
            }
        }
        return null;
    }

    /** 下载 static-php-cli 运行时到 var/php_runtime/<os> */
    private function downloadPhpRuntime(string $os, array $opts, array &$warnings): ?string
    {
        // Windows：static-php-cli 无 Windows 构建，改用 windows.php.net 官方 NTS zip
        if ($os === 'win') {
            return $this->downloadPhpRuntimeWindows($opts, $warnings);
        }
        $base = rtrim((string)($opts['php_mirror'] ?? 'https://dl.static-php.dev/static-php-cli/common'), '/');
        $ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $arch = $this->detectArch($os, (string)($opts['arch'] ?? 'auto'));
        $platMap = [
            'mac' => ['aarch64' => 'macos-aarch64', 'x86_64' => 'macos-x86_64'],
            'linux' => ['aarch64' => 'linux-aarch64', 'x86_64' => 'linux-x86_64'],
            'win' => ['aarch64' => 'windows-aarch64', 'x86_64' => 'windows-x86_64'],
        ];
        $plat = $platMap[$os][$arch] ?? null;
        if ($plat === null) {
            $warnings[] = "{$os}: 不支持的架构 {$arch}，跳过 runtime 下载";
            return null;
        }
        $file = "php-{$ver}-cli-{$plat}.tar.gz";
        $destDir = $this->bp . '/var/php_runtime/' . $os;
        $tarball = $destDir . '/' . $file;
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        if (!is_file($tarball)) {
            $resolved = $this->fetchPhpTarball($base, $file, $ver, $plat, $warnings);
            if ($resolved === null) {
                return null;
            }
            [$file, $data] = $resolved;
            $tarball = $destDir . '/' . $file;
            file_put_contents($tarball, $data);
        }
        $extract = $destDir . '/x-' . $arch;
        if (!is_dir($extract . '/bin') && !is_dir($extract)) {
            mkdir($extract, 0775, true);
            $ok = false;
            if (function_exists('exec')) {
                exec('tar -xzf ' . escapeshellarg($tarball) . ' -C ' . escapeshellarg($extract) . ' 2>&1', $o, $rc);
                $ok = ($rc === 0);
            }
            if (!$ok && class_exists(\PharData::class)) {
                try {
                    $phar = new \PharData($tarball);
                    $phar->extractTo($extract, null, true);
                    $ok = true;
                } catch (\Throwable) {
                }
            }
            if (!$ok) {
                $warnings[] = "{$os}: PHP runtime 解压失败";
                return null;
            }
        }
        // static-php-cli 解压后结构为 php 或 bin/php
        foreach ([$extract . '/php', $extract . '/bin/php', $extract] as $cand) {
            if ($this->phpBinaryIn(dirname($cand) === $extract ? $extract : dirname($cand), $os) !== null) {
                $root = $this->runtimeRootFor($extract, $os);
                // 记录 runtime 版本，供 platform_check 改写（避免依赖 exec 探测）
                // 版本从 tarball 文件名 php-X.Y.Z-cli-<plat>.tar.gz 解析
                $pickVer = $ver;
                if (preg_match('/php-(\d+\.\d+\.\d+)-cli-/', basename($tarball), $vm)) {
                    $pickVer = $vm[1];
                }
                $parts = explode('.', (string)$pickVer);
                if (count($parts) === 3) {
                    file_put_contents($root . '/.php_version_id', ((int)$parts[0] * 10000 + (int)$parts[1] * 100 + (int)$parts[2]) . PHP_EOL);
                }
                return $root;
            }
        }
        return $extract;
    }

    /**
     * Windows PHP runtime：windows.php.net 官方 NTS zip。
     * php -S 内置服务器无需 TS；event/ffi 属 unix Direct 硬依赖，win 不需要。
     * 解压后平铺 php.exe + ext/，补写 php.ini 启用框架必需扩展。
     */
    private function downloadPhpRuntimeWindows(array $opts, array &$warnings): ?string
    {
        $arch = $this->detectArch('win', (string)($opts['arch'] ?? 'auto'));
        $archTag = $arch === 'aarch64' ? 'arm64' : 'x64';
        $wantMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $base = rtrim((string)($opts['php_mirror_win'] ?? 'https://windows.php.net/downloads/releases'), '/');
        $ctx = stream_context_create(['http' => ['timeout' => 60]]);

        // releases 目录优先；无同 major.minor 候选时再翻 archives
        $cands = [];
        foreach ([$base, $base . '/archives'] as $dir) {
            $list = @file_get_contents($dir . '/', false, $ctx);
            if ($list !== false && preg_match_all(
                '/php-(\d+\.\d+\.\d+)-nts-Win32-vs\d+-' . $archTag . '\.zip/',
                $list, $m)) {
                foreach (array_unique($m[1]) as $v) {
                    if (str_starts_with($v, $wantMinor . '.')) {
                        $cands[$v] = $dir;
                    }
                }
            }
            if ($cands) {
                break;
            }
        }
        if (!$cands) {
            $warnings[] = "windows.php.net 无 {$wantMinor}.x NTS {$archTag} 运行时";
            return null;
        }
        uksort($cands, 'version_compare');
        $pick = (string)array_key_last($cands);
        $zipBase = $cands[$pick];
        $zipName = "php-{$pick}-nts-Win32-vs17-{$archTag}.zip";

        $destDir = $this->bp . '/var/php_runtime/win';
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $zipPath = $destDir . '/' . $zipName;
        if (!is_file($zipPath)) {
            $data = @file_get_contents($zipBase . '/' . $zipName, false, $ctx);
            if ($data === false) {
                $warnings[] = "下载 Windows PHP runtime 失败 {$zipBase}/{$zipName}";
                return null;
            }
            file_put_contents($zipPath, $data);
        }

        $extract = $destDir . '/x-' . $archTag;
        if (!is_file($extract . '/php.exe')) {
            mkdir($extract, 0775, true);
            $ok = false;
            if (class_exists(\ZipArchive::class)) {
                $za = new \ZipArchive();
                if ($za->open($zipPath) === true) {
                    $za->extractTo($extract);
                    $za->close();
                    $ok = is_file($extract . '/php.exe');
                }
            }
            if (!$ok && function_exists('exec')) {
                exec('unzip -oq ' . escapeshellarg($zipPath) . ' -d ' . escapeshellarg($extract) . ' 2>&1', $o, $rc);
                $ok = ($rc === 0 && is_file($extract . '/php.exe'));
            }
            if (!$ok) {
                $warnings[] = 'win: PHP runtime zip 解压失败';
                return null;
            }
        }

        // 框架必需扩展 + 桌面端 sqlite：php.ini-development 不含任何 extension=，
        // 官方 zip 默认不加载扩展，必须显式写 php.ini（只启用 ext/ 下真实存在的 dll）
        $this->writeWindowsPhpIni($extract);

        $parts = explode('.', $pick);
        if (count($parts) === 3) {
            file_put_contents(
                $extract . '/.php_version_id',
                ((int)$parts[0] * 10000 + (int)$parts[1] * 100 + (int)$parts[2]) . PHP_EOL
            );
        }
        return $extract;
    }

    /** 为 windows.php.net runtime 生成 php.ini：extension_dir=ext + 按需启用 dll */
    private function writeWindowsPhpIni(string $runtimeDir): void
    {
        $extDir = $runtimeDir . '/ext';
        $wanted = [
            'php_mbstring.dll', 'php_openssl.dll', 'php_curl.dll', 'php_sockets.dll',
            'php_pdo_sqlite.dll', 'php_sqlite3.dll', 'php_zip.dll', 'php_gd.dll',
            'php_fileinfo.dll', 'php_intl.dll', 'php_bz2.dll', 'php_exif.dll',
        ];
        $lines = [
            'extension_dir = "ext"',
            'memory_limit = 512M',
            'max_execution_time = 0',
            'date.timezone = Asia/Shanghai',
        ];
        foreach ($wanted as $dll) {
            if (is_file($extDir . '/' . $dll)) {
                $lines[] = 'extension = ' . $dll;
            }
        }
        file_put_contents($runtimeDir . '/php.ini', implode("\n", $lines) . "\n");
    }

    /** 拉取 PHP tarball：精确版本优先，缺失时从目录列表挑同 major.minor 最高版本 */
    private function fetchPhpTarball(string $base, string $file, string $ver, string $plat, array &$warnings): ?array
    {
        $ctx = stream_context_create(['http' => ['timeout' => 60]]);
        $data = @file_get_contents($base . '/' . $file, false, $ctx);
        if ($data !== false) {
            return [$file, $data];
        }
        // 列目录找候选版本
        $list = @file_get_contents($base . '/', false, $ctx);
        if ($list === false || !preg_match_all('/php-(\d+\.\d+\.\d+)-cli-' . preg_quote($plat, '/') . '\.tar\.gz/', $list, $m)) {
            $warnings[] = "下载 PHP runtime 失败 {$base}/{$file}（目录列表不可用）";
            return null;
        }
        $wantMinor = implode('.', array_slice(explode('.', $ver), 0, 2));
        $cands = [];
        foreach (array_unique($m[1]) as $v) {
            if (str_starts_with($v, $wantMinor . '.')) {
                $cands[] = $v;
            }
        }
        if (!$cands) {
            $warnings[] = "{$base} 无 {$wantMinor}.x CLI 运行时（{$plat}）";
            return null;
        }
        usort($cands, 'version_compare');
        $pick = end($cands);
        $pfile = "php-{$pick}-cli-{$plat}.tar.gz";
        $data = @file_get_contents($base . '/' . $pfile, false, $ctx);
        if ($data === false) {
            $warnings[] = "下载 PHP runtime 失败 {$base}/{$pfile}";
            return null;
        }
        $warnings[] = "PHP 版本回退：{$ver} → {$pick}（static-php-cli 可用最高 {$wantMinor}.x）";
        return [$pfile, $data];
    }

    private function runtimeRootFor(string $extractDir, string $os): string
    {
        // 若解压根本身即 runtime 根（含 bin/php 或 php）
        if ($this->phpBinaryIn($extractDir, $os) !== null) {
            return $extractDir;
        }
        // 否则找唯一子目录
        $subs = glob($extractDir . '/*', GLOB_ONLYDIR) ?: [];
        foreach ($subs as $s) {
            if ($this->phpBinaryIn($s, $os) !== null) {
                return $s;
            }
        }
        return $extractDir;
    }

    private function detectArch(string $os, string $arch): string
    {
        if ($arch !== 'auto') {
            return $arch;
        }
        // Windows 桌面端绝大多数为 x86_64；static-php-cli 无 windows-aarch64 构建，
        // auto 一律回落 x86_64（ARM Windows 可通过 --arch 显式指定，下载失败时回退系统 php）
        if ($os === 'win') {
            return 'x86_64';
        }
        if (PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'Linux') {
            $out = [];
            @exec('uname -m 2>/dev/null', $out);
            $m = $out[0] ?? '';
            if (str_contains($m, 'arm64') || str_contains($m, 'aarch64')) {
                return 'aarch64';
            }
        }
        if (PHP_OS_FAMILY === 'Windows' || strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $out = [];
            @exec('echo %PROCESSOR_ARCHITECTURE%', $out);
            return (isset($out[0]) && stripos($out[0], 'ARM') === 0) ? 'aarch64' : 'x86_64';
        }
        return 'x86_64';
    }

    /**
     * pub/ 定制裁剪：
     * - 保留入口（index.php / cli-server-router.php / errors/）
     * - static/Weline 仅保留依赖闭包模块 + 前端核心（主题编译产物与站点静态排除）
     * - media/sitemaps/geo-feeds/theme_previews/prototype/source/readme/tmp/downloads 全部排除
     */
    private function stagePub(string $stage, array $closure, array &$warnings): void
    {
        $src = $this->bp . '/pub';
        $dst = $stage . '/pub';
        if (!is_dir($src)) {
            $warnings[] = 'pub 目录缺失，已跳过';
            return;
        }
        // 顶层文件
        foreach (['index.php', 'cli-server-router.php', '.htaccess', 'web.config'] as $f) {
            if (is_file($src . '/' . $f)) {
                @mkdir($dst, 0775, true);
                copy($src . '/' . $f, $dst . '/' . $f);
            }
        }
        // errors 目录
        if (is_dir($src . '/errors')) {
            $this->copyTree($src . '/errors', $dst . '/errors', self::EXCLUDE_DIRS);
        }
        // static/Weline：闭包模块 + 前端/组件核心
        $keepStatics = [];
        foreach ($closure as $name => $dir) {
            $keepStatics[] = $this->moduleRelName($name);
        }
        foreach (['Frontend', 'Component', 'DataTable', 'Ui', 'Icon'] as $core) {
            $keepStatics[] = $core;
        }
        $staticSrc = $src . '/static/Weline';
        if (is_dir($staticSrc)) {
            foreach ($keepStatics as $mod) {
                $mDir = $staticSrc . '/' . $mod;
                if (is_dir($mDir)) {
                    $this->copyTree($mDir, $dst . '/static/Weline/' . $mod, self::EXCLUDE_DIRS);
                }
            }
        } else {
            $warnings[] = 'pub/static/Weline 缺失';
        }
        // 其余 static 子目录（主题编译 hash 等）排除；media 等运行期目录留空骨架
        foreach (['media', 'tmp'] as $vd) {
            @mkdir($dst . '/' . $vd, 0775, true);
        }
    }

    /** 模块名 → static 目录名（Weline_Ai → Ai） */
    private function moduleRelName(string $module): string
    {
        $rel = substr($module, 7);
        $parts = explode('_', $rel);
        // 与实际目录对齐：优先取能在 app/code/Weline 下命中的形式
        foreach ([implode('/', $parts), implode('_', $parts), $parts[0]] as $cand) {
            if (is_dir($this->bp . '/app/code/Weline/' . $cand)) {
                return basename(str_replace('\\', '/', $cand));
            }
        }
        return $parts[0];
    }

    /** 拷贝 generated 文件时顺带做绝对路径改写（仅 .php） */
    private function copyWithPathRewrite(string $src, string $dst): void
    {
        if (!str_ends_with($src, '.php')) {
            copy($src, $dst);
            return;
        }
        $c = file_get_contents($src);
        if ($c === false) {
            return;
        }
        file_put_contents($dst, $this->rewriteBpPaths($c));
    }

    /** 将字符串字面量中的构建机绝对路径改写为 BP 拼接：'<bp>/x' → BP . '/x' */
    private function rewriteBpPaths(string $content): string
    {
        $bp = $this->bp;
        $content = str_replace("'" . $bp . "/", "BP . '/", $content);
        $content = str_replace('"' . $bp . "/", 'BP . "', $content);
        $content = str_replace("'" . $bp . "'", 'BP', $content);
        $content = str_replace('"' . $bp . '"', 'BP', $content);
        return $content;
    }

    /** 生成 sqlite 版 env.php（基于 env.sample.php 覆盖 db 段） */
    private function writeEnvPhp(string $stage): void
    {
        $sample = $this->bp . '/app/etc/env.sample.php';
        $env = <<<'PHP'
<?php
// 桌面 APP 运行时环境：SQLite 主库 + 文件缓存（由 ai:app:build 生成）
$c = [];
if (is_file(__DIR__ . '/env.sample.php')) {
    $c = include __DIR__ . '/env.sample.php';
}
if (!is_array($c)) {
    $c = [];
}
$c['system'] = array_merge(['env' => 'local', 'deploy' => 'local', 'maintenance' => false, 'lang' => 'zh_Hans_CN', 'currency' => 'CNY'], $c['system'] ?? []);
$c['db'] = [
    'default' => 'sqlite',
    'master' => [
        'type' => 'sqlite',
        'path' => 'var/agent_app.sqlite',
        'prefix' => 'w_',
        'charset' => 'utf8mb4',
        'collate' => 'utf8mb4_general_ci',
        // 必须显式置空：Env::default_CONFIG 自带 database='weline'，
        // array_replace_recursive 合并时缺省会继承，导致 sqlite 查询带出 weline. schema 限定符
        'database' => '',
        'hostname' => '',
        'hostport' => '',
        'username' => '',
        'password' => '',
        // WAL 模式：读写并发不互斥，大幅降低「database is locked」瞬态（桌面端单文件库标准做法）
        'pre_sql' => "PRAGMA journal_mode=WAL;\nPRAGMA synchronous=NORMAL;",
    ],
    'slaves' => [],
];
$c['cache'] = array_merge(['default' => 'file', 'drivers' => ['file' => ['path' => 'var/cache/']]], $c['cache'] ?? []);
// 桌面端每台机器登录用户不同：user 必须运行时解析为进程属主（与 Env::user() 同逻辑）
$c['user'] = (static function () {
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $i = @posix_getpwuid((int)posix_geteuid());
        if (is_array($i) && !empty($i['name'])) {
            return $i['name'];
        }
    }
    foreach (['USERNAME', 'USER', 'LOGNAME'] as $k) {
        $v = getenv($k);
        if (is_string($v) && trim($v) !== '') {
            return trim($v);
        }
    }
    return '';
})();
return $c;
PHP;
        file_put_contents($stage . '/app/etc/env.php', $env);
        // sample 一并带上，env.php 依赖它
        if (is_file($sample)) {
            copy($sample, $stage . '/app/etc/env.sample.php');
        }
    }

    /** 写入平台启动器（含自更新检查） */
    private function writeLauncher(string $stage, string $os, array $opts): void
    {
        $updateUrl = (string)($opts['update_url'] ?? '');
        $port = (string)($opts['port'] ?? '18923');
        $agentPath = '/agent/frontend/chat';
        $common = [
            'UPDATE_URL' => $updateUrl,
            'PORT' => $port,
            'AGENT_PATH' => $agentPath,
            'INIT_CMD' => 'setup:upgrade -s -y',
        ];
        if ($os === 'win') {
            file_put_contents($stage . '/WelineAgent.bat', $this->batLauncher($common));
            file_put_contents($stage . '/weline-agent.vbs', $this->vbsLauncher());
        } else {
            $sh = $this->shLauncher($common);
            file_put_contents($stage . '/weline-agent.sh', $sh);
            chmod($stage . '/weline-agent.sh', 0755);
            if ($os === 'mac') {
                $this->wrapMacApp($stage, $common + ['VERSION' => $this->readVersion($stage)]);
            }
        }
    }

    private function readVersion(string $stage): string
    {
        $v = @file_get_contents($stage . '/VERSION');
        return trim((string)$v);
    }

    /** macOS .app 包装：Contents/{MacOS/weline-agent, Resources/<tree>, Info.plist} */
    private function wrapMacApp(string $stage, array $common): void
    {
        $appName = 'Weline Agent.app';
        $appDir = $stage . '/' . $appName;
        $resDir = $appDir . '/Contents/Resources';
        $macosDir = $appDir . '/Contents/MacOS';
        mkdir($resDir, 0775, true);
        mkdir($macosDir, 0775, true);

        // 资源 = stage 全部内容（除 .app 自身）
        foreach (glob($stage . '/*') as $item) {
            $base = basename($item);
            if ($base === $appName) {
                continue;
            }
            $this->renameMove($item, $resDir . '/' . $base);
        }
        // Resources 内启动器改名为可执行入口
        $resSh = $resDir . '/weline-agent.sh';
        if (is_file($resSh)) {
            $launcher = "#!/bin/sh\nROOT=\"$(cd \"$(dirname \"$0\")/..\" && pwd)\"\nexec \"$ROOT/weline-agent.sh\"\n";
            // 入口直接执行 Resources 内脚本；脚本内 ROOT 需指向 Resources
            file_put_contents($resSh, $this->shLauncher($common, true));
            chmod($resSh, 0755);
            file_put_contents($macosDir . '/weline-agent', "#!/bin/sh\nexec \"$(dirname \"$0\")/../Resources/weline-agent.sh\"\n");
            chmod($macosDir . '/weline-agent', 0755);
            @chmod($appDir . '/Contents', 0755);
            $plist = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>CFBundleName</key><string>Weline Agent</string>
    <key>CFBundleDisplayName</key><string>Weline Agent</string>
    <key>CFBundleIdentifier</key><string>com.aiweline.agent</string>
    <key>CFBundleVersion</key><string>VERSION_PLACEHOLDER</string>
    <key>CFBundleShortVersionString</key><string>VERSION_PLACEHOLDER</string>
    <key>CFBundleExecutable</key><string>weline-agent</string>
    <key>CFBundlePackageType</key><string>APPL</string>
    <key>LSMinimumSystemVersion</key><string>11.0</string>
    <key>NSHighResolutionCapable</key><true/>
</dict>
</plist>
XML;
            file_put_contents($appDir . '/Contents/Info.plist', str_replace('VERSION_PLACEHOLDER', $common['VERSION'] ?? '', $plist));
        }
    }

    private function renameMove(string $src, string $dst): void
    {
        if (!rename($src, $dst)) {
            // 跨设备回退：复制
            if (is_dir($src)) {
                $this->copyTree($src, $dst, ['.git']);
                $this->rrmDir($src);
            } else {
                copy($src, $dst);
                unlink($src);
            }
        }
    }

    /** POSIX sh 启动器（mac .app 内 / linux）——含更新检查 + php -S + 浏览器打开 */
    private function shLauncher(array $c, bool $insideApp = false): string
    {
        $rootExpr = $insideApp
            ? 'ROOT="$(cd "$(dirname "$0")" && pwd)"'
            : 'SELF="$0"; [ -L "$SELF" ] && SELF=$(readlink "$SELF"); ROOT="$(cd "$(dirname "$SELF")" && pwd)"';
        $updateUrl = $c['UPDATE_URL'] !== '' ? $c['UPDATE_URL'] : '""';
        return <<<SH
#!/bin/sh
# Weline Agent 桌面启动器（由 ai:app:build 生成）
{$rootExpr}
PORT="\${WELINE_AGENT_PORT:-{$c['PORT']}}"
UPDATE_URL={$updateUrl}
AGENT_PATH="{$c['AGENT_PATH']}"
PHP=""
for c in "\$ROOT/runtime/php/bin/php" "\$ROOT/runtime/php/php" "php"; do
  if [ -x "\$c" ] || command -v "\$c" >/dev/null 2>&1; then PHP="\$c"; break; fi
done
[ -z "\$PHP" ] && { echo "未找到 PHP 运行时"; exit 1; }
chmod +x "\$PHP" 2>/dev/null

# ---------- 自更新检查 ----------
CUR=\$(cat "\$ROOT/VERSION" 2>/dev/null | tr -d '[:space:]')
[ -z "\$CUR" ] && CUR=0
if [ -n "\$UPDATE_URL" ]; then
  TMPM=\$(mktemp 2>/dev/null || echo /tmp/weline_manifest_\$\$)
  if curl -fsSL --max-time 10 "\$UPDATE_URL" -o "\$TMPM" 2>/dev/null; then
    NEW=\$("\$PHP" -r '\$j=json_decode(file_get_contents(\$argv[1]),true); echo \$j["version"]??"";' "\$TMPM" 2>/dev/null | tr -d '[:space:]')
    if [ -n "\$NEW" ] && [ "\$NEW" != "\$CUR" ] && [ "\$("\$PHP" -r 'echo version_compare(\$argv[1],\$argv[2])>=0?1:0;' "\$NEW" "\$CUR")" = "1" ]; then
      echo "发现新版本 \$NEW（当前 \$CUR）"
      if [ "\$(uname -s)" = "Darwin" ]; then
        osascript -e "display dialog \"Weline Agent 有新版本 \$NEW，是否立即更新？\" buttons {\"稍后\",\"立即更新\"} default button \"立即更新\"" >/dev/null 2>&1 && UPD=1 || UPD=0
      else
        printf "是否立即更新到 %s？[Y/n] " "\$NEW"; read -r ANS; [ "\$ANS" = "n" ] || [ "\$ANS" = "N" ] && UPD=0 || UPD=1
      fi
      if [ "\$UPD" = "1" ]; then
        case "\$(uname -s)" in MINGW*|MSYS*|CYGWIN*) K=win;; Darwin) K=mac;; *) K=linux;; esac
        DLO=\$("\$PHP" -r '\$j=json_decode(file_get_contents(\$argv[1]),true); echo (\$j["downloads"][\$argv[2]]["url"]??"");' "\$TMPM" "\$K" 2>/dev/null)
        if [ -n "\$DLO" ]; then
          case "\$DLO" in http*) ;; *) DLO="\$(dirname "\$UPDATE_URL")/\$DLO";; esac
          PKG=\$(mktemp -d)/update.pkg
          if curl -fsSL --max-time 300 "\$DLO" -o "\$PKG"; then
            UDIR="\$(dirname "\$ROOT")/.weline-update-\$\$"
            mkdir -p "\$UDIR" && cd "\$UDIR" && unzip -oq "\$PKG" 2>/dev/null || tar -xzf "\$PKG" 2>/dev/null
            # 定位同步源：mac .app 内嵌 Resources / linux tar 平铺 / 其他取首层目录
            if [ -f "Weline Agent.app/Contents/Resources/weline-agent.sh" ]; then
              SYNC="Weline Agent.app/Contents/Resources"
            elif [ -f "./weline-agent.sh" ]; then
              SYNC="."
            else
              SYNC=\$(ls -d ./*/ 2>/dev/null | head -1); SYNC=\${SYNC:-.}
            fi
            # var/(数据库·日志·会话) 与 pub/media|tmp(用户上传) 必须保留；
            # generated/ 删除后由重启触发的 setup:upgrade 按新代码重建
            rsync -a --delete --exclude='/var/' --exclude='/pub/media/' --exclude='/pub/tmp/' "\$SYNC/" "\$ROOT/" 2>/dev/null || { mkdir -p "\$ROOT"; cp -R "\$SYNC/." "\$ROOT/"; }
            rm -rf "\$ROOT/generated"
            touch "\$ROOT/var/.needs-setup" 2>/dev/null || true
            cd /; rm -rf "\$UDIR"
            echo "更新完成，正在重启…"
            exec "\$0" "\$@"
          fi
        fi
      fi
    fi
  fi
  rm -f "\$TMPM"
fi

# ---------- 首次初始化 / 更新后重建（sqlite 单写者可能短暂锁库，重试 3 次） ----------
# 桌面 APP 不写系统 crontab：跳过 cron 维护，避免首启 crontab 挂起及 cron/setup 争用 sqlite
export WELINE_DISABLE_CRON=1
if [ ! -s "\$ROOT/var/agent_app.sqlite" ] || [ -f "\$ROOT/var/.needs-setup" ]; then
  echo "初始化数据库…"
  mkdir -p "\$ROOT/var/log"
  INIT_LOG="\$ROOT/var/log/agent-init.log"
  touch "\$ROOT/var/.needs-setup"
  i=1
  while [ "\$i" -le 3 ]; do
    if (cd "\$ROOT" && "\$PHP" -d memory_limit=1G bin/w {$c['INIT_CMD']} > "\$INIT_LOG" 2>&1); then
      tail -5 "\$INIT_LOG"
      rm -f "\$ROOT/var/.needs-setup"
      break
    fi
    echo "初始化第 \$i 次未完成，5 秒后重试…"
    tail -5 "\$INIT_LOG" 2>/dev/null
    sleep 5
    i=\$((i + 1))
  done
fi

# ---------- 启动服务 ----------
cd "\$ROOT"
mkdir -p var/log var/cache var/session var/tmp
"\$PHP" -d variables_order=EGPCS -d memory_limit=512M -S "127.0.0.1:\$PORT" -t pub pub/index.php > var/log/agent-server.log 2>&1 &
SRV=\$!
trap 'kill \$SRV 2>/dev/null' INT TERM EXIT
for i in \$(seq 1 60); do
  curl -fsS -o /dev/null --max-time 2 "http://127.0.0.1:\$PORT/" 2>/dev/null && break
  sleep 0.5
done
URL="http://127.0.0.1:\$PORT\${AGENT_PATH}"
echo "Weline Agent 已启动：\$URL"
case "\$(uname -s)" in
  Darwin) open "\$URL";;
  MINGW*|MSYS*|CYGWIN*) cmd //c start "" "\$URL";;
  *) xdg-open "\$URL" 2>/dev/null || true;;
esac
wait \$SRV
SH;
    }

    /** Windows .bat 启动器（更新检查用 powershell，php -S，start 浏览器） */
    private function batLauncher(array $c): string
    {
        $updateUrl = $c['UPDATE_URL'] !== '' ? $c['UPDATE_URL'] : '';
        $bat = <<<'BAT'
@echo off
chcp 65001 >nul
setlocal EnableDelayedExpansion
set "ROOT=%~dp0"
set "PORT=%WELINE_AGENT_PORT%"
if "%PORT%"=="" set "PORT={PORT}"
set "UPDATE_URL={UPDATE_URL}"
set "AGENT_PATH={AGENT_PATH}"
set "PHP="
if exist "%ROOT%runtime\php\bin\php.exe" set "PHP=%ROOT%runtime\php\bin\php.exe"
if not defined PHP if exist "%ROOT%runtime\php\php.exe" set "PHP=%ROOT%runtime\php\php.exe"
if not defined PHP set "PHP=php"

set /p CUR=<"%ROOT%VERSION"
if "%CUR%"=="" set "CUR=0"

rem ---- 自更新检查 ----
if not "%UPDATE_URL%"=="" (
  set "TMPM=%TEMP%\weline_manifest_%RANDOM%.json"
  curl -fsSL --max-time 10 "%UPDATE_URL%" -o "%TMPM%" 2>nul
  if exist "%TMPM%" (
    for /f "usebackq delims=" %%V in (`"%PHP%" -r "$j=json_decode(file_get_contents($argv[1]),true); echo $j['version']??'';" "%TMPM%"`) do set "NEW=%%V"
    if not "!NEW!"=="" if not "!NEW!"=="%CUR%" (
      for /f %%C in ('"%PHP%" -r "echo version_compare('$NEW','$CUR')>=0?1:0;"') do set "ISNEW=%%C"
      if "!ISNEW!"=="1" (
        echo 发现新版本 !NEW!（当前 %CUR%）
        set /p ANS=是否立即更新？[Y/n]
        if /i not "!ANS!"=="n" (
          for /f %%U in (`"%PHP%" -r "$j=json_decode(file_get_contents($argv[1]),true); echo $j['downloads']['win']['url']??'';" "%TMPM%"`) do set "DLO=%%U"
          if not "!DLO!"=="" (
            if "!DLO:~0,4!"=="http" (set "DLO=!DLO!") else (set "DLO=%UPDATE_URL:~0,-19%!DLO!")
            set "PKG=%TEMP%\weline_update_%RANDOM%.zip"
            curl -fsSL --max-time 300 "!DLO!" -o "%PKG%" 2>nul
            if exist "%PKG%" (
              set "UDIR=%TEMP%\weline_update_%RANDOM%"
              mkdir "%UDIR%" 2>nul
              tar -xf "%PKG%" -C "%UDIR%" 2>nul || powershell -NoProfile -Command "Expand-Archive -Force '%PKG%' '%UDIR%'"
              rem 定位同步源：含 WelineAgent.bat 的目录（zip 根为版本目录，tar 平铺时即 UDIR 自身）
              set "SYNC="
              if exist "%UDIR%\WelineAgent.bat" set "SYNC=%UDIR%"
              if not defined SYNC for /d %%D in ("%UDIR%\*") do (
                if exist "%%D\WelineAgent.bat" set "SYNC=%%D"
              )
              if defined SYNC (
                rem var\(数据库·日志·会话) 与 pub\media|tmp(用户上传) 保留；generated\ 由重启 setup:upgrade 重建
                robocopy "%SYNC%" "%ROOT%" /MIR /XD "%ROOT%\var" "%ROOT%\pub\media" "%ROOT%\pub\tmp" /NFL /NDL /NJH /NJS >nul
                if exist "%ROOT%\generated" rd /s /q "%ROOT%\generated"
                echo.>"%ROOT%var\.needs-setup"
                rd /s /q "%UDIR%" 2>nul & del "%PKG%" 2>nul
                echo 更新完成，正在重启…
                call "%~f0" %*
                exit /b
              )
            )
          )
        )
      )
    )
    del "%TMPM%" 2>nul
  )
)

rem ---- 首次初始化 / 更新后重建（sqlite 单写者可能短暂锁库，重试 1 次） ----
rem 桌面 APP 不写系统计划任务：跳过 cron 维护，避免首启 schtasks 挂起及争用 sqlite
set "WELINE_DISABLE_CRON=1"
set "NEED_INIT=0"
if not exist "%ROOT%var\agent_app.sqlite" set "NEED_INIT=1"
if exist "%ROOT%var\.needs-setup" set "NEED_INIT=1"
if "%NEED_INIT%"=="1" (
  echo 初始化数据库…
  if not exist "%ROOT%var\log" mkdir "%ROOT%var\log"
  cd /d "%ROOT%"
  echo.>"%ROOT%var\.needs-setup"
  "%PHP%" -d memory_limit=1G bin\w {INIT_CMD} > "%ROOT%var\log\agent-init.log" 2>&1
  if errorlevel 1 (
    echo 初始化未完成，5 秒后重试…
    timeout /t 5 /nobreak >nul
    "%PHP%" -d memory_limit=1G bin\w {INIT_CMD} >> "%ROOT%var\log\agent-init.log" 2>&1
  )
  if not errorlevel 1 del /q "%ROOT%var\.needs-setup" 2>nul
)

rem ---- 启动服务 ----
cd /d "%ROOT%"
if not exist var\log mkdir var\log
if not exist var\cache mkdir var\cache
if not exist var\session mkdir var\session
if not exist var\tmp mkdir var\tmp
start "WelineAgent" /min "%PHP%" -d variables_order=EGPCS -d memory_limit=512M -S 127.0.0.1:%PORT% -t pub pub\index.php > var\log\agent-server.log 2>&1
timeout /t 2 /nobreak >nul
set "URL=http://127.0.0.1:%PORT%{AGENT_PATH}"
echo Weline Agent 已启动：%URL%
start "" "%URL%"
BAT;
        return strtr($bat, [
            '{PORT}' => (string)$c['PORT'],
            '{UPDATE_URL}' => $updateUrl,
            '{AGENT_PATH}' => (string)$c['AGENT_PATH'],
            '{INIT_CMD}' => (string)$c['INIT_CMD'],
        ]);
    }

    /** 静默启动 VBS（双击 .vbs 不弹黑窗） */
    private function vbsLauncher(): string
    {
        return <<<'VBS'
Set sh = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
root = fso.GetParentFolderName(WScript.ScriptFullName)
sh.Run "cmd /c """ & root & "\WelineAgent.bat""", 0, False
VBS;
    }

    /** 将 vendor/composer/platform_check.php 的 PHP_VERSION_ID 门槛改写为包内 runtime 实际版本 */
    private function patchPlatformCheck(string $stage, string $phpDir, string $os): void
    {
        $check = $stage . '/vendor/composer/platform_check.php';
        if (!is_file($check)) {
            return;
        }
        // 优先读 runtime 自带的版本标记（下载的 static-php-cli 会写入）
        $vid = '';
        $verFile = $stage . '/runtime/php/.php_version_id';
        if (is_file($verFile)) {
            $vid = preg_replace('/\D/', '', (string)file_get_contents($verFile));
        }
        if ($vid === '') {
            $phpBin = $this->phpBinaryIn($phpDir, $os);
            if ($phpBin === null) {
                return;
            }
            if (function_exists('exec')) {
                exec(escapeshellarg($phpBin) . ' -r \'echo PHP_VERSION_ID;\' 2>/dev/null', $o);
                $vid = preg_replace('/\D/', '', (string)($o[0] ?? ''));
            }
        }
        if ($vid === '' || strlen($vid) < 5) {
            return;
        }
        $src = file_get_contents($check);
        $patched = preg_replace('/PHP_VERSION_ID >= \d+/', 'PHP_VERSION_ID >= ' . $vid, (string)$src, 1);
        if ($patched !== $src) {
            file_put_contents($check, $patched);
        }
    }

    /** 生成/更新 latest.json 更新清单 */
    private function writeManifest(string $outDir, string $version, array $entries, string $notes): void
    {
        $manifestDir = $this->bp . '/pub/downloads/agent-app';
        if (!is_dir($manifestDir)) {
            mkdir($manifestDir, 0775, true);
        }
        // 产物同步到 pub/downloads/agent-app 供前端下载（同版本重建必须覆盖，否则会发旧包）
        foreach ($entries as $os => $e) {
            $dest = $manifestDir . '/' . $e['file'];
            $src = $outDir . '/' . $e['file'];
            if (is_file($src) && (!is_file($dest) || filesize($src) !== filesize($dest) || filemtime($src) > filemtime($dest))) {
                copy($src, $dest);
            }
        }
        // 合并已有清单：单端构建不应清掉其他端已发布的下载条目
        $existing = [];
        $existingFile = $manifestDir . '/latest.json';
        if (is_file($existingFile)) {
            $decoded = json_decode((string)file_get_contents($existingFile), true);
            if (is_array($decoded) && isset($decoded['downloads']) && is_array($decoded['downloads'])) {
                $existing = $decoded['downloads'];
            }
        }
        $merged = $existing;
        foreach (['mac', 'win', 'linux'] as $os) {
            if (isset($entries[$os])) {
                // $entries[$os] 本身就是 manifest 条目（file/url/sha256/size/arch）
                $merged[$os] = $entries[$os];
            }
        }
        $manifest = [
            'version' => $version,
            'released_at' => date('c'),
            'notes' => $notes,
            'downloads' => $merged,
        ];
        file_put_contents($manifestDir . '/latest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        // 同时写到 outDir 便于分发
        file_put_contents($outDir . '/latest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function archive(string $stage, string $os, string $version, string $arch, string $outDir): array
    {
        $baseName = 'WelineAgent-' . $version . '-' . $os . '-' . $arch;
        if ($os === 'linux') {
            $fileName = $baseName . '.tar.gz';
            $abs = $outDir . '/' . $fileName;
            $pkgName = 'WelineAgent-' . $version . '-' . $os . '-' . $arch;
            // 先归档内部目录名
            $tmpTar = $outDir . '/.pack-' . $os . '.tar';
            $this->tarCreate($stage, $tmpTar, $pkgName);
            // gzip：流式压缩，避免整包读入内存（stage 可达 1GB+）
            $in = fopen($tmpTar, 'rb');
            $out = $in !== false ? gzopen($abs, 'wb6') : false;
            if ($in !== false && $out !== false) {
                while (!feof($in)) {
                    gzwrite($out, fread($in, 1048576));
                }
                gzclose($out);
                fclose($in);
            } else {
                // 兜底：系统 gzip
                exec('gzip -c ' . escapeshellarg($tmpTar) . ' > ' . escapeshellarg($abs) . ' 2>/dev/null', $o, $rc);
                if ($rc !== 0 || !is_file($abs)) {
                    throw new RuntimeException('linux gzip 打包失败');
                }
            }
            @unlink($tmpTar);
            return [$fileName, $abs];
        }
        // mac: stage 根即 "Weline Agent.app" 目录本身；win: stage 根目录整体
        $fileName = $baseName . '.zip';
        $abs = $outDir . '/' . $fileName;
        $zip = new \ZipArchive();
        if ($zip->open($abs, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("无法创建 zip: {$abs}");
        }
        if ($os === 'mac') {
            $appDir = $stage . '/Weline Agent.app';
            foreach (scandir($appDir) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->zipPath($zip, $appDir . '/' . $item, 'Weline Agent.app/' . $item);
            }
        } else {
            $this->zipDir($zip, $stage, '', $baseName);
        }
        $zip->close();
        return [$fileName, $abs];
    }

    private function tarCreate(string $src, string $tarFile, string $rootName): void
    {
        if (class_exists(\PharData::class)) {
            try {
                @unlink($tarFile);
                $phar = new \PharData($tarFile);
                // PharData 需要以目录形式 add；临时把 stage 复制为 rootName 结构成本高，
                // 改用递归添加并改前缀不可行——退化为 exec tar
            } catch (\Throwable) {
            }
        }
        $cmd = 'cd ' . escapeshellarg($src) . ' && tar -cf ' . escapeshellarg($tarFile) . ' .';
        exec($cmd . ' 2>&1', $o, $rc);
        if ($rc !== 0) {
            throw new RuntimeException('tar 打包失败: ' . implode("\n", $o));
        }
        // tar 内条目无根目录名前缀——linux 解压后结构平铺，可接受（启动器在根）
    }

    private function zipDir(\ZipArchive $zip, string $dir, string $rel, string $rootName): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            $arc = $rel === '' ? $rootName . '/' . $item : $rel . '/' . $item;
            $this->zipPath($zip, $path, $arc);
        }
    }

    private function zipPath(\ZipArchive $zip, string $path, string $arc): void
    {
        if (is_dir($path)) {
            $zip->addEmptyDir($arc);
            foreach (scandir($path) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->zipPath($zip, $path . '/' . $item, $arc . '/' . $item);
            }
        } else {
            $zip->addFile($path, $arc);
            // 保留 unix 权限位（.app 可执行、php 二进制、.sh 启动器需要 +x）
            $mode = (fileperms($path) & 0777) ?: 0644;
            $zip->setExternalAttributesIndex($zip->count() - 1, \ZipArchive::OPSYS_UNIX, (0100000 | $mode) << 16);
        }
    }

    private function copyTree(string $src, string $dst, array $excludeDirs = []): void
    {
        if (!is_dir($dst)) {
            mkdir($dst, 0775, true);
        }
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($rii as $item) {
            $path = $item->getPathname();
            $rel = substr($path, strlen($src));
            // 排除目录
            $skip = false;
            foreach ($excludeDirs as $ex) {
                if (str_contains($rel, '/' . $ex . '/') || str_ends_with($rel, '/' . $ex) || str_starts_with(ltrim($rel, '/'), $ex . '/')) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            $target = $dst . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0775, true);
                }
            } elseif (is_file($path)) {
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0775, true);
                }
                copy($path, $target);
            }
        }
    }

    private function rrmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($rii as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
