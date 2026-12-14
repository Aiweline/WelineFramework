<?php

declare(strict_types=1);

/**
 * Configure php.ini: extension_dir, required extensions, log paths,
 * and disable_functions adjustments for the installer/runtime.
 */
final class ConfigurePhpIni
{
    private const MANAGED_EXTENSIONS_BEGIN = '; >>> installer managed extensions >>>';
    private const MANAGED_EXTENSIONS_END = '; <<< installer managed extensions <<<';

    /**
     * Written into both php.ini (FPM/Apache) and php-cli.ini (CLI).
     * PHP 8 loads them separately. bin/w does not raise memory at runtime.
     */
    public const INSTALLED_MEMORY_LIMIT = '2048M';

    private const CACERT_URL = 'https://curl.se/ca/cacert.pem';

    private const MIN_CACERT_SIZE = 100_000;

    private string $projectRoot;
    private string $phpDir;

    /**
     * Functions the installer removes from disable_functions after PHP is installed.
     * Keep in sync with Framework Env unblock_functions.php / env/requirements.php.
     *
     * @var string[]
     */
    private array $defaultFunctions = [
        // process / shell (deploy webhook, WLS, CLI)
        'exec', 'putenv', 'proc_open', 'proc_close', 'proc_get_status',
        'shell_exec', 'passthru', 'system', 'popen',
        // filesystem ownership (Env.php atomic write, deploy checkout)
        'chown', 'chmod', 'chgrp',
        // symlink helpers used by installer / static publish
        'symlink', 'link', 'readlink',
        // WLS multi-process (Linux/macOS)
        'pcntl_fork', 'pcntl_signal', 'pcntl_signal_dispatch', 'pcntl_wait',
        'pcntl_waitpid', 'pcntl_async_signals', 'pcntl_alarm',
    ];

    public function __construct(string $projectRoot, string $phpDir)
    {
        $this->projectRoot = $projectRoot;
        $this->phpDir = rtrim(str_replace('\\', '/', $phpDir), '/');
    }

    /**
     * Required extensions for the framework installer/runtime.
     *
     * @return string[]
     */
    public static function getFrameworkRequiredExtensions(): array
    {
        return [
            'PDO', 'openssl', 'curl', 'mbstring', 'exif', 'fileinfo', 'xsl',
            'intl', 'dom', 'libxml', 'simplexml', 'iconv', 'json',
            'pdo_pgsql', 'pgsql', 'pdo_mysql', 'mysqli', 'sockets', 'zip', 'bcmath',
            'zlib',
            'sodium',
            'brotli', // FPC html-disk：Nginx 只认 index.html.br；缺则安装失败
        ];
    }

    /**
     * Collect ext-* from composer.json and composer.lock.
     *
     * @return string[]
     */
    public function getExtensionsFromComposer(): array
    {
        $extSet = [];
        $addFrom = function (object $req) use (&$extSet): void {
            foreach ((array) $req as $key => $unused) {
                if (strpos((string) $key, 'ext-') === 0) {
                    $extSet[strtolower(substr((string) $key, 4))] = true;
                }
            }
        };

        $jsonPath = $this->projectRoot . '/composer.json';
        if (is_file($jsonPath)) {
            $json = json_decode((string) file_get_contents($jsonPath));
            if ($json) {
                if (isset($json->require) && is_object($json->require)) {
                    $addFrom($json->require);
                }
                if (isset($json->{'require-dev'}) && is_object($json->{'require-dev'})) {
                    $addFrom($json->{'require-dev'});
                }
            }
        }

        $lockPath = $this->projectRoot . '/composer.lock';
        if (is_file($lockPath)) {
            $lock = json_decode((string) file_get_contents($lockPath));
            if ($lock && isset($lock->packages) && is_array($lock->packages)) {
                foreach ($lock->packages as $pkg) {
                    if (isset($pkg->require) && is_object($pkg->require)) {
                        $addFrom($pkg->require);
                    }
                    if (isset($pkg->{'require-dev'}) && is_object($pkg->{'require-dev'})) {
                        $addFrom($pkg->{'require-dev'});
                    }
                }
            }
            if ($lock && isset($lock->{'packages-dev'}) && is_array($lock->{'packages-dev'})) {
                foreach ($lock->{'packages-dev'} as $pkg) {
                    if (isset($pkg->require) && is_object($pkg->require)) {
                        $addFrom($pkg->require);
                    }
                    if (isset($pkg->{'require-dev'}) && is_object($pkg->{'require-dev'})) {
                        $addFrom($pkg->{'require-dev'});
                    }
                }
            }
        }

        $list = array_keys($extSet);
        sort($list);
        return $list;
    }

    /**
     * @return string[]
     */
    public function getAllowedFunctions(array $envVars): array
    {
        $raw = $envVars['PHP_FUNCTIONS'] ?? '';
        if (trim((string) $raw) !== '') {
            $parsed = array_map('trim', explode(',', (string) $raw));
            $parsed = array_values(array_filter($parsed, static fn(string $item): bool => $item !== ''));
            if ($parsed !== []) {
                return $parsed;
            }
        }
        return $this->defaultFunctions;
    }

    public function apply(array $envVars): void
    {
        $iniPath = $this->phpDir . '/php.ini';
        $iniDev = $this->phpDir . '/php.ini-development';
        if (!is_file($iniPath) && is_file($iniDev)) {
            copy($iniDev, $iniPath);
        }
        if (!is_file($iniPath)) {
            // Linux 源码编译 PHP 的 make install 不会把 php.ini-development 拷进 prefix，
            // 两个模板都不存在。此处不能静默 return：memory_limit=2048M 将永不落地，
            // CLI 停在编译默认 128M（大快照 gzdecode 必爆内存）。自建最小 [PHP] 骨架，
            // 后续每条指令的 upsert 都支持向不存在的键追加，骨架即可获得全部托管配置。
            file_put_contents($iniPath, "[PHP]\n");
        }

        $isWindows = (DIRECTORY_SEPARATOR === '\\');
        $extDir = $this->resolveExtensionDir();
        $content = (string) file_get_contents($iniPath);

        // 非 Windows 解析不到真实扩展目录时不写 extension_dir：错误路径会把
        // extension= 行拐进不存在的目录（fcdc 2026-12-14 实证：ini 指 <prefix>/ext，
        // brotli.so 实际在 lib/php/extensions/<api>/，编译完也永远加载不到）。
        // 缺省则回退 PHP 编译期默认（恰好同一路径），严格更好。
        $extensionDirValue = $isWindows ? 'ext' : $extDir;
        if (is_string($extensionDirValue) && $extensionDirValue !== '') {
            $content = preg_replace('/^\s*;?\s*extension_dir\s*=.*$/mi', 'extension_dir = "' . $extensionDirValue . '"', $content, -1, $count);
            if (($count ?? 0) === 0) {
                $content = preg_replace('/(\[PHP\])/', '$1' . "\nextension_dir = \"" . $extensionDirValue . "\"\n", $content, 1) ?? $content;
            }
        }

        $extList = array_merge(self::getFrameworkRequiredExtensions(), $this->getExtensionsFromComposer());
        $extList = array_values(array_unique(array_map(static fn(string $ext): string => strtolower(trim($ext)), $extList)));
        $content = $this->upsertManagedExtensionBlock($content, $extList, $isWindows);

        $allowed = $this->getAllowedFunctions($envVars);
        $content = preg_replace_callback(
            '/^\s*disable_functions\s*=\s*(.*)$/mi',
            static function (array $matches) use ($allowed): string {
                $current = array_filter(array_map('trim', preg_split('/\s*,\s*/', trim((string) $matches[1])) ?: []));
                $allowedLower = array_map('strtolower', $allowed);
                $newList = array_filter($current, static fn(string $f): bool => !in_array(strtolower($f), $allowedLower, true));
                return 'disable_functions = ' . implode(', ', $newList);
            },
            $content
        ) ?? $content;

        $content = $this->applyInstalledMemoryLimit($content);

        $this->ensurePublicCaBundle();
        $content = $this->configureLogPaths($content);
        $content = $this->configureSslCaPaths($content);
        if ($this->isOpcacheSharedObjectPresent($isWindows)) {
            $content = $this->ensureZendOpcacheLine($content);
        }
        $content = $this->configureOpcache($content, $isWindows);
        $content = $this->upsertIniDirective($content, 'ffi.enable', 'true');
        file_put_contents($iniPath, $content);
        file_put_contents($this->phpDir . '/php.installer.ini', $this->buildInstallerIni($extList, $isWindows));
        $this->ensurePhpAndCliIniPair($iniPath, $content);
        $this->applyEnvDependencyProfileToSiblingInis($iniPath, $isWindows);
    }

    /**
     * 解析真实扩展目录。非 Windows 是 <prefix>/lib/php/extensions/no-debug-non-zts-<api>/
     * （PHP 源码 make install 的布局，亦是 configure 默认 extension_dir），不是 Windows
     * 语义的 <prefix>/ext。解析失败返回 null：调用方必须省略 extension_dir 行，
     * 让 PHP 回退编译期默认——写一个错误目录等于把所有共享扩展判死刑。
     */
    private function resolveExtensionDir(): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $winExt = $this->phpDir . '/ext';
            return is_dir($winExt) ? str_replace('\\', '/', $winExt) : null;
        }
        $candidates = glob($this->phpDir . '/lib/php/extensions/no-debug-non-zts-*', GLOB_ONLYDIR) ?: [];
        if ($candidates === []) {
            return null;
        }
        // 多次重装/变 ABI 时可能并存多个：优先挑含 .so 的，无则取第一个。
        foreach ($candidates as $dir) {
            if ((glob(rtrim($dir, '/') . '/*.so') ?: []) !== []) {
                return $dir;
            }
        }

        return $candidates[0];
    }

    /**
     * 共享对象是否真实存在于扩展目录。解析不到目录时按不存在处理：
     * 加载行只会制造每个进程启动的 "Unable to load dynamic library" 噪音。
     */
    private function hasSharedObject(string $ext, bool $isWindows): bool
    {
        $extDir = $this->resolveExtensionDir();
        if ($extDir === null) {
            return false;
        }
        $suffix = $isWindows ? 'php_' . $ext . '.dll' : $ext . '.so';

        return is_file($extDir . '/' . $suffix);
    }

    /**
     * Rewrite every memory_limit line. PHP uses the last one, so a leftover 128M wins.
     */
    public function applyInstalledMemoryLimit(string $content): string
    {
        $line = 'memory_limit = ' . self::INSTALLED_MEMORY_LIMIT;
        $content = preg_replace('/^\s*;?\s*memory_limit\s*=.*$/mi', $line, $content, -1, $count) ?? $content;
        if (($count ?? 0) === 0) {
            $content = preg_replace('/(\[PHP\])/', '$1' . "\n" . $line . "\n", $content, 1) ?? $content;
            if (!str_contains($content, 'memory_limit')) {
                $content = $line . "\n" . $content;
            }
        }

        return $content;
    }

    /**
     * PHP 8 CLI reads php-cli.ini when it sits beside php.ini; FPM/Apache keep php.ini.
     * Both get the installed memory limit. A missing php-cli.ini is created as a copy of
     * the configured php.ini so CLI does not keep a stock 128M file.
     */
    private function ensurePhpAndCliIniPair(string $phpIniPath, string $phpIniContent): void
    {
        $this->writeCliIniBeside($phpIniPath, $phpIniContent, true);
        $etcPhp = $this->phpDir . '/etc/php.ini';
        $primaryReal = realpath($phpIniPath) ?: $phpIniPath;
        if (is_file($etcPhp) && (realpath($etcPhp) ?: $etcPhp) !== $primaryReal) {
            $etcRaw = (string) file_get_contents($etcPhp);
            $etcNext = $this->applyInstalledMemoryLimit($etcRaw);
            if ($etcNext !== $etcRaw) {
                file_put_contents($etcPhp, $etcNext);
            }
            $this->writeCliIniBeside($etcPhp, $etcNext);
        }
        foreach (['conf.d', 'etc/conf.d', 'scan'] as $scan) {
            foreach (glob($this->phpDir . '/' . $scan . '/*.ini') ?: [] as $scanned) {
                $raw = (string) file_get_contents($scanned);
                if (!preg_match('/^\s*;?\s*memory_limit\s*=/mi', $raw)) {
                    continue;
                }
                $next = $this->applyInstalledMemoryLimit($raw);
                if ($next !== $raw) {
                    file_put_contents($scanned, $next);
                }
            }
        }
    }

    private function writeCliIniBeside(string $phpIniPath, string $phpIniContent, bool $isPrimaryPair = false): void
    {
        $cliPath = dirname($phpIniPath) . '/php-cli.ini';
        $phpReal = realpath($phpIniPath) ?: $phpIniPath;
        if ((realpath($cliPath) ?: $cliPath) === $phpReal) {
            return;
        }
        if ($isPrimaryPair) {
            // PHP CLI 优先读 php-cli.ini。历史装坏的毒 php-cli.ini（错误 extension_dir /
            // 静态扩展加载行噪音）会让全新 php.ini 全部失效，php -m 恒缺扩展、安装死循环
            // （fcdc round-4 实证）。主对的兄弟 php-cli.ini 必须与 php.ini 完全同步，
            // 不是只补 memory_limit。
            file_put_contents($cliPath, $phpIniContent);
            return;
        }
        if (!is_file($cliPath)) {
            file_put_contents($cliPath, $phpIniContent);
            return;
        }
        $raw = (string) file_get_contents($cliPath);
        $next = $this->applyInstalledMemoryLimit($raw);
        if ($next !== $raw) {
            file_put_contents($cliPath, $next);
        }
    }

    public function getCaBundlePath(): string
    {
        return $this->phpDir . '/extras/ssl/cacert.pem';
    }

    /**
     * 确保公网 CA 证书包存在（用于 HTTPS 下载 composer.phar 等）。
     * 本地 _local_ca 仅适用于开发自签证书，不能用于校验 getcomposer.org 等公网站点。
     */
    public function ensurePublicCaBundle(): bool
    {
        $path = $this->getCaBundlePath();
        if ($this->isValidCaBundle($path)) {
            return true;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $this->downloadCaBundle($path);
    }

    private function isValidCaBundle(string $path): bool
    {
        if (!is_file($path) || filesize($path) < self::MIN_CACERT_SIZE) {
            return false;
        }
        $sample = @file_get_contents($path, false, null, 0, 8192);
        if (!is_string($sample) || $sample === '') {
            return false;
        }

        return str_contains($sample, 'BEGIN CERTIFICATE')
            || str_contains($sample, 'Bundle of CA Root Certificates');
    }

    private function downloadCaBundle(string $outPath): bool
    {
        $tmpPath = $outPath . '.download';
        if (is_file($tmpPath)) {
            @unlink($tmpPath);
        }

        $ok = false;
        if (function_exists('curl_init')) {
            $fp = fopen($tmpPath, 'w');
            if ($fp) {
                $ch = curl_init(self::CACERT_URL);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 10,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_TIMEOUT => 120,
                    CURLOPT_FILE => $fp,
                    CURLOPT_HTTPHEADER => [
                        'User-Agent: Mozilla/5.0 (compatible; WelineInstaller/1.0)',
                        'Accept: text/plain, */*',
                    ],
                    // 引导阶段尚无可用 CA 包，仅对 curl.se 官方 cacert.pem 关闭校验
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_ENCODING => '',
                ]);
                $ok = curl_exec($ch) !== false && (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
                curl_close($ch);
                fclose($fp);
            }
        }

        if (!$ok || !$this->isValidCaBundle($tmpPath)) {
            @unlink($tmpPath);
            return is_file($outPath) && $this->isValidCaBundle($outPath);
        }

        if (is_file($outPath)) {
            @unlink($outPath);
        }

        return @rename($tmpPath, $outPath);
    }

    private function configureSslCaPaths(string $content): string
    {
        $caPath = str_replace('\\', '/', $this->getCaBundlePath());
        if (!$this->isValidCaBundle($this->getCaBundlePath())) {
            return $content;
        }

        foreach (['curl.cainfo', 'openssl.cafile'] as $key) {
            $content = $this->upsertIniDirective($content, $key, $caPath);
        }

        return $content;
    }

    private function ensureZendOpcacheLine(string $content): string
    {
        $active = '/^\s*zend_extension\s*=\s*["\']?(?:.*[\/\\\\])?(?:php_)?opcache(?:\.(?:so|dll))?["\']?\s*$/mi';
        if (preg_match($active, $content) === 1) {
            return $content;
        }
        if (preg_match('/^;\s*zend_extension\s*=.*opcache.*$/mi', $content) === 1) {
            return (string) preg_replace('/^;\s*zend_extension\s*=.*opcache.*$/mi', 'zend_extension=opcache', $content, 1);
        }

        return rtrim($content) . "\nzend_extension=opcache\n";
    }

    private function applyEnvDependencyProfileToSiblingInis(string $primaryIni, bool $isWindows): void
    {
        $primaryReal = realpath($primaryIni) ?: $primaryIni;
        foreach (['php.ini', 'php-cli.ini', 'etc/php.ini', 'etc/php-cli.ini'] as $name) {
            $path = $this->phpDir . '/' . $name;
            if (!is_file($path)) {
                continue;
            }
            $real = realpath($path) ?: $path;
            if ($real === $primaryReal) {
                continue;
            }
            $raw = (string) file_get_contents($path);
            $next = $raw;
            if ($this->isOpcacheSharedObjectPresent($isWindows)) {
                $next = $this->ensureZendOpcacheLine($next);
            }
            $next = $this->configureOpcache($next, $isWindows);
            $next = $this->upsertIniDirective($next, 'ffi.enable', 'true');
            if ($next !== $raw) {
                file_put_contents($path, $next);
            }
        }
    }

    private function isOpcacheAvailable(bool $isWindows): bool
    {
        if ($isWindows) {
            return is_file($this->phpDir . '/ext/php_opcache.dll');
        }

        return true;
    }

    /**
     * zend_extension=opcache 加载行只在 opcache.so/php_opcache.dll 真实存在时才可写：
     * 静态编译布局下该文件不存在，加载行只会给每个进程制造
     * "Failed loading Zend extension" 启动噪音（静态编译时模块本已内建）。
     * 注意与 isOpcacheAvailable 区分：后者决定 opcache.* 指令集是否落地
     * （静态编译同样需要这些指令才生效），本方法只管「加载行」。
     */
    private function isOpcacheSharedObjectPresent(bool $isWindows): bool
    {
        return $this->hasSharedObject('opcache', $isWindows);
    }

    private function getOpcacheFileCacheDir(): string
    {
        return $this->phpDir . '/opcache_file_cache';
    }

    private function ensureOpcacheFileCacheDir(): void
    {
        $cacheDir = $this->getOpcacheFileCacheDir();
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
    }

    private function configureOpcache(string $content, bool $isWindows): string
    {
        if (!$this->isOpcacheAvailable($isWindows)) {
            return $content;
        }

        $this->ensureOpcacheFileCacheDir();

        $directives = [
            'opcache.enable' => '1',
            'opcache.enable_cli' => '1',
            'opcache.jit' => 'disable',
            'opcache.memory_consumption' => '256',
            'opcache.validate_timestamps' => '1',
            'opcache.revalidate_freq' => '0',
        ];

        // Windows + ASLR：必须启用二级文件缓存，否则安装/CLI 可能 Fatal（Opcode handlers unusable）
        if ($isWindows) {
            $cacheDir = str_replace('\\', '/', $this->getOpcacheFileCacheDir());
            $directives['opcache.file_cache'] = $cacheDir;
            $directives['opcache.file_cache_fallback'] = '1';
            $directives['opcache.file_cache_consistency_checks'] = '1';
        }

        foreach ($directives as $key => $value) {
            $content = $this->upsertIniDirective($content, $key, (string) $value, '[opcache]');
        }

        return $content;
    }

    /**
     * @return string[]
     */
    private function getOpcacheInstallerIniLines(bool $isWindows): array
    {
        if (!$this->isOpcacheAvailable($isWindows)) {
            return [];
        }

        $this->ensureOpcacheFileCacheDir();

        $lines = [
            'opcache.enable=1',
            'opcache.enable_cli=1',
            'opcache.jit=disable',
        ];

        if ($isWindows) {
            $cacheDir = str_replace('\\', '/', $this->getOpcacheFileCacheDir());
            $lines[] = 'opcache.file_cache=' . $cacheDir;
            $lines[] = 'opcache.file_cache_fallback=1';
            $lines[] = 'opcache.file_cache_consistency_checks=1';
        }

        return $lines;
    }

    private function upsertIniDirective(string $content, string $key, string $value, string $preferredSection = '[PHP]'): string
    {
        $needsQuotes = preg_match('/\s/', $value) === 1;
        $formattedValue = $needsQuotes ? '"' . $value . '"' : $value;
        $line = $key . ' = ' . $formattedValue;
        $escapedKey = preg_quote($key, '/');

        if (preg_match('/^\s*;?\s*' . $escapedKey . '\s*=.*$/mi', $content)) {
            return preg_replace('/^\s*;?\s*' . $escapedKey . '\s*=.*$/mi', $line, $content, 1) ?? $content;
        }

        if (preg_match('/^\[' . preg_quote(trim($preferredSection, '[]'), '/') . '\]/mi', $content)) {
            $section = trim($preferredSection, '[]');
            return preg_replace(
                '/(\[' . preg_quote($section, '/') . '\]\r?\n)/i',
                '$1' . $line . "\n",
                $content,
                1
            ) ?? $content;
        }

        return $content . "\n" . $preferredSection . "\n" . $line . "\n";
    }

    private function upsertManagedExtensionBlock(string $content, array $extList, bool $isWindows): string
    {
        $managedLines = [self::MANAGED_EXTENSIONS_BEGIN];

        // 加载行只写给共享对象真实存在的扩展。静态编译（无 .so）时写 extension=
        // 只会给每个进程制造 "Unable to load dynamic library" 启动噪音；
        // PECL 后装的扩展由 PhpInstallIniOptimizer/PhpExtensionIniEnabler 按 .so 存在性补写。
        foreach ($extList as $ext) {
            if ($ext === '' || $ext === 'pdo') {
                continue;
            }
            if (!$this->hasSharedObject($ext, $isWindows)) {
                continue;
            }
            $managedLines[] = 'extension=' . $ext;
        }

        if ($this->isOpcacheSharedObjectPresent($isWindows)) {
            $managedLines[] = 'zend_extension=opcache';
        }

        $managedLines[] = self::MANAGED_EXTENSIONS_END;
        $managedBlock = implode("\n", $managedLines) . "\n";

        $pattern = '/' . preg_quote(self::MANAGED_EXTENSIONS_BEGIN, '/') . '.*?' . preg_quote(self::MANAGED_EXTENSIONS_END, '/') . '\R?/s';
        if (preg_match($pattern, $content)) {
            return preg_replace($pattern, $managedBlock, $content, 1) ?? $content;
        }

        if (preg_match('/^\s*extension_dir\s*=.*$/mi', $content, $matches, PREG_OFFSET_CAPTURE)) {
            $fullLine = $matches[0][0];
            $offset = $matches[0][1] + strlen($fullLine);
            return substr($content, 0, $offset) . "\n" . $managedBlock . substr($content, $offset);
        }

        return preg_replace('/(\[PHP\])/', '$1' . "\n" . $managedBlock, $content, 1) ?? $content;
    }

    private function configureLogPaths(string $content): string
    {
        $logDir = str_replace('\\', '/', $this->projectRoot . '/var/log/php');
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        $directives = [
            'error_log' => $logDir . '/php_errors.log',
            'mail.log' => $logDir . '/mail.log',
        ];

        foreach ($directives as $key => $path) {
            $escaped = preg_quote($key, '/');
            $content = preg_replace('/^\s*;?\s*' . $escaped . '\s*=.*$/mi', $key . ' = "' . $path . '"', $content, 1, $count) ?? $content;
            if (($count ?? 0) === 0) {
                $content = preg_replace('/(\[PHP\])/', '$1' . "\n" . $key . ' = "' . $path . '"' . "\n", $content, 1) ?? $content;
            }
        }

        $content = preg_replace('/^\s*;?\s*log_errors\s*=.*$/mi', 'log_errors = On', $content, 1, $count) ?? $content;
        if (($count ?? 0) === 0) {
            $content = preg_replace('/(\[PHP\])/', '$1' . "\nlog_errors = On\n", $content, 1) ?? $content;
        }

        return $content;
    }

    private function buildInstallerIni(array $extList, bool $isWindows): string
    {
        // 与 apply() 同规则：非 Windows 解析不到真实扩展目录就不写 extension_dir。
        $extDir = $this->resolveExtensionDir();
        $extensionDirValue = $isWindows ? 'ext' : $extDir;
        $lines = [
            'memory_limit = ' . self::INSTALLED_MEMORY_LIMIT,
            'log_errors = On',
        ];
        if (is_string($extensionDirValue) && $extensionDirValue !== '') {
            array_unshift($lines, 'extension_dir = "' . $extensionDirValue . '"');
        }

        foreach ($extList as $ext) {
            if ($ext === '' || $ext === 'pdo') {
                continue;
            }
            if (!$this->hasSharedObject($ext, $isWindows)) {
                continue;
            }
            $lines[] = 'extension=' . $ext;
        }

        if ($this->isOpcacheSharedObjectPresent($isWindows)) {
            $lines[] = 'zend_extension=opcache';
        }
        if ($this->isOpcacheAvailable($isWindows)) {
            foreach ($this->getOpcacheInstallerIniLines($isWindows) as $opcacheLine) {
                $lines[] = $opcacheLine;
            }
        }
        $lines[] = 'ffi.enable=true';

        $this->ensurePublicCaBundle();
        $caPath = str_replace('\\', '/', $this->getCaBundlePath());
        if ($this->isValidCaBundle($this->getCaBundlePath())) {
            $lines[] = 'curl.cainfo = "' . $caPath . '"';
            $lines[] = 'openssl.cafile = "' . $caPath . '"';
        }

        return implode("\n", $lines) . "\n";
    }
}
