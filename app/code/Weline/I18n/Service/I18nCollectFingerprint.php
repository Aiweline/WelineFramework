<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\Framework\App\Env;

/**
 * I18n 收集增量指纹：按模块记录「该模块被收集实际扫描的源文件集合」的**内容哈希**，
 * 用于 cron 按模块增量收集，避免每小时全量重扫。
 *
 * 扫描口径与 {@see TranslationCollector::collectLazy()}（源码扫描）及
 * `DictionaryCompiler::discoverModuleCsvFiles()`（模块 i18n/*.csv）一致：
 * - 扩展名 php / phtml / js（TranslationCollector::SCAN_FILE_EXTENSIONS）；
 * - 跳过 TranslationCollector::EXCLUDED_DIRS 中的目录；
 * - 跳过 0 字节与超过 512KB 的文件（TranslationCollector::MAX_FILE_SIZE）；
 * - 额外包含模块 i18n/ 下的 CSV（收集读取的源语言包；收集成功后会回写，故 remember() 必须在收集之后调用）。
 *
 * 增量口径（v2）：
 * - 模块指纹 = 该模块所有被扫描文件 `相对路径:sha256` 排序后的哈希（每次扫描重算内容哈希）；
 * - 因此「只改了 mtime、内容没变」（git checkout / 部署落盘）不会触发重收，
 *   「内容变了但 mtime/size 恰好没变」也能被发现；
 * - 旧版 v1（max_mtime|file_count|total_bytes）状态自动迁移：旧指纹一致的模块直接迁成 v2 指纹
 *   而不重收，避免升级后首轮把全部模块重收一遍。
 */
final class I18nCollectFingerprint
{
    /** 状态文件格式版本：口径变更时递增，旧状态走迁移/视为「有变化」。 */
    private const STATE_VERSION = 2;

    /** 旧版（v1）指纹公式版本号，仅用于迁移比对。 */
    private const LEGACY_VERSION = 1;

    private const DEFAULT_MAX_FILE_SIZE = 524288;

    /** @var array<string, true> */
    private const DEFAULT_SCAN_EXTENSIONS = [
        'php' => true,
        'phtml' => true,
        'js' => true,
    ];

    /** @var array<string, true> */
    private const DEFAULT_EXCLUDED_DIRS = [
        'node_modules' => true,
        'vendor' => true,
        'dist' => true,
        'build' => true,
        'generated' => true,
        'var' => true,
        'pub' => true,
        'doc' => true,
        'docs' => true,
        'test' => true,
        'tests' => true,
        'coverage' => true,
        'tmp' => true,
        'temp' => true,
        'log' => true,
        'logs' => true,
        'cache' => true,
    ];

    /** @var array{excluded: array<string, true>, extensions: array<string, true>, max_size: int}|null */
    private static ?array $scanProfile = null;

    /**
     * @param string $stateFile 状态文件路径；默认 VAR_DIR/state/i18n_collect.json
     * @param array<string, string> $moduleDirectories 模块名 => 模块根目录；默认取 Env 活跃模块（单测注入用）
     */
    public function __construct(
        private readonly string $stateFile = '',
        private readonly array $moduleDirectories = [],
    ) {
    }

    /**
     * 需要重扫的模块名（内容哈希指纹缺失或不一致的活跃模块）。
     *
     * @return list<string>
     */
    public function changedModules(): array
    {
        \clearstatcache(true);
        $directories = $this->resolveModuleDirectories();
        if ($directories === []) {
            return [];
        }

        $state = $this->readState();
        $legacyState = (int)($state['version'] ?? 0) < self::STATE_VERSION;
        $modulesState = $state['modules'];
        $changed = [];
        $stateDirty = false;
        foreach ($directories as $module => $directory) {
            $module = (string)$module;
            $record = $modulesState[$module] ?? null;
            $previousFiles = \is_array($record['files'] ?? null) ? $record['files'] : null;
            $desc = $this->describe($directory, $previousFiles);
            $recorded = \is_array($record) ? ($record['fingerprint'] ?? null) : null;
            if ($legacyState) {
                // v1 → v2 迁移：旧指纹（mtime/数量/字节）一致 ⇒ 自上次收集后源未变，
                // 直接写入 v2 内容哈希指纹，不触发重收。
                if (\is_string($recorded) && \hash_equals($recorded, $desc['legacy_fingerprint'])) {
                    $modulesState[$module] = $this->moduleRecord($desc, (string)($record['collected_at'] ?? ''));
                    $stateDirty = true;
                    continue;
                }
                // 有变化（或从未收集）：保留旧记录，等待本轮 remember() 写入 v2 指纹。
                $changed[] = $module;
                continue;
            }
            if (!\is_string($recorded) || !\hash_equals($recorded, $desc['fingerprint'])) {
                $changed[] = $module;
                continue;
            }
            // 内容未变但 mtime/size 漂移：刷新 stat 缓存，避免下轮重复读文件算哈希。
            if ($previousFiles !== $desc['files']) {
                $modulesState[$module] = $this->moduleRecord($desc, (string)($record['collected_at'] ?? ''));
                $stateDirty = true;
            }
        }

        if ($stateDirty) {
            $this->writeState([
                'version' => self::STATE_VERSION,
                'updated_at' => \date('c'),
                'modules' => $modulesState,
            ]);
        }

        \sort($changed);

        return $changed;
    }

    /**
     * 记录本轮已成功收集的模块（按收集后的磁盘状态计算指纹）。
     *
     * @param list<string> $modules
     */
    public function remember(array $modules): void
    {
        if ($modules === []) {
            return;
        }
        $directories = $this->resolveModuleDirectories();
        if ($directories === []) {
            return;
        }

        \clearstatcache(true);
        $state = $this->readState();
        $modulesState = $state['modules'];
        $now = \date('c');
        $dirty = false;
        foreach ($modules as $module) {
            $module = \trim((string)$module);
            if ($module === '' || !isset($directories[$module])) {
                continue;
            }
            $record = $modulesState[$module] ?? null;
            $previousFiles = \is_array($record['files'] ?? null) ? $record['files'] : null;
            $desc = $this->describe($directories[$module], $previousFiles);
            $modulesState[$module] = $this->moduleRecord($desc, $now);
            $dirty = true;
        }
        if (!$dirty) {
            return;
        }

        $this->writeState([
            'version' => self::STATE_VERSION,
            'updated_at' => $now,
            'modules' => $modulesState,
        ]);
    }

    /**
     * @param array{fingerprint: string, max_mtime: int, file_count: int, total_bytes: int, files: array<string, array{mtime:int,size:int,sha256:string}>} $desc
     * @return array<string, mixed>
     */
    private function moduleRecord(array $desc, string $collectedAt): array
    {
        return [
            'fingerprint' => $desc['fingerprint'],
            'max_mtime' => $desc['max_mtime'],
            'file_count' => $desc['file_count'],
            'total_bytes' => $desc['total_bytes'],
            'files' => $desc['files'],
            'collected_at' => $collectedAt,
        ];
    }

    /**
     * @param array<string, array{mtime?:int,size?:int,sha256?:string}>|null $previousFiles 保留参数（兼容调用方），不参与哈希短路
     * @return array{
     *   fingerprint: string,
     *   legacy_fingerprint: string,
     *   max_mtime: int,
     *   file_count: int,
     *   total_bytes: int,
     *   files: array<string, array{mtime:int,size:int,sha256:string}>
     * }
     */
    private function describe(string $directory, ?array $previousFiles = null): array
    {
        $maxMtime = 0;
        $fileCount = 0;
        $totalBytes = 0;
        $files = [];
        $prefix = \rtrim(\str_replace('\\', '/', $directory), '/') . '/';

        foreach ($this->scanFiles($directory) as $file) {
            $stat = @\stat($file);
            if (!\is_array($stat)) {
                continue;
            }
            $mtime = (int)($stat['mtime'] ?? 0);
            $size = (int)($stat['size'] ?? 0);
            $normalized = \str_replace('\\', '/', $file);
            $relative = \str_starts_with($normalized, $prefix)
                ? \substr($normalized, \strlen($prefix))
                : $normalized;
            // 始终按文件内容重算哈希：mtime/size 只作诊断记录，不作为「内容未变」的短路依据，
            // 否则同 mtime 同字节数的内容改动会被漏掉（用户要求「增量哈希变化才处理」）。
            $sha = @\hash_file('sha256', $file) ?: '';
            $files[$relative] = ['mtime' => $mtime, 'size' => $size, 'sha256' => $sha];
            $maxMtime = \max($maxMtime, $mtime);
            $fileCount++;
            $totalBytes += $size;
        }

        \ksort($files);
        $digestLines = [];
        foreach ($files as $relative => $meta) {
            $digestLines[] = $relative . ':' . $meta['sha256'];
        }

        return [
            'fingerprint' => \hash('sha256', 'v2|' . \implode("\n", $digestLines)),
            'legacy_fingerprint' => \hash(
                'sha256',
                self::LEGACY_VERSION . '|' . $maxMtime . '|' . $fileCount . '|' . $totalBytes
            ),
            'max_mtime' => $maxMtime,
            'file_count' => $fileCount,
            'total_bytes' => $totalBytes,
            'files' => $files,
        ];
    }

    /**
     * 产出该模块被收集扫描的文件绝对路径（只遍历目录，不读文件内容）。
     *
     * @return \Generator<int, string>
     */
    private function scanFiles(string $directory): \Generator
    {
        $directory = \rtrim($directory, '/\\');
        if ($directory === '' || !\is_dir($directory)) {
            return;
        }

        $profile = $this->scanProfile();
        $i18nPrefix = \str_replace('\\', '/', $directory . '/i18n') . '/';

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator(
                    $directory,
                    \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO,
                ),
                static function (\SplFileInfo $current) use ($profile): bool {
                    if (!$current->isDir()) {
                        return true;
                    }

                    return !isset($profile['excluded'][\strtolower($current->getFilename())]);
                },
            ),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $extension = \strtolower($file->getExtension());
            if ($extension === 'csv') {
                // 只有模块 i18n/ 下的 CSV 会被收集读取（DictionaryCompiler::discoverModuleCsvFiles）
                if (!\str_starts_with(\str_replace('\\', '/', $path), $i18nPrefix)) {
                    continue;
                }
                yield $path;
                continue;
            }
            if (!isset($profile['extensions'][$extension])) {
                continue;
            }
            $size = $file->getSize();
            if ($size === 0 || $size > $profile['max_size']) {
                continue;
            }
            yield $path;
        }
    }

    /**
     * @return array{excluded: array<string, true>, extensions: array<string, true>, max_size: int}
     */
    private function scanProfile(): array
    {
        if (self::$scanProfile !== null) {
            return self::$scanProfile;
        }

        $excluded = self::DEFAULT_EXCLUDED_DIRS;
        $extensions = self::DEFAULT_SCAN_EXTENSIONS;
        $maxSize = self::DEFAULT_MAX_FILE_SIZE;
        try {
            $reflection = new \ReflectionClass(TranslationCollector::class);
            $value = $reflection->getConstant('EXCLUDED_DIRS');
            if (\is_array($value) && $value !== []) {
                $excluded = $value;
            }
            $value = $reflection->getConstant('SCAN_FILE_EXTENSIONS');
            if (\is_array($value) && $value !== []) {
                $extensions = $value;
            }
            $value = $reflection->getConstant('MAX_FILE_SIZE');
            if (\is_int($value) && $value > 0) {
                $maxSize = $value;
            }
        } catch (\Throwable) {
            // 口径常量取不到时用本地兜底，宁可多扫也不漏扫。
        }

        return self::$scanProfile = [
            'excluded' => $excluded,
            'extensions' => $extensions,
            'max_size' => $maxSize,
        ];
    }

    /**
     * @return array<string, string> 模块名 => 模块根目录
     */
    private function resolveModuleDirectories(): array
    {
        if ($this->moduleDirectories !== []) {
            $directories = [];
            foreach ($this->moduleDirectories as $module => $directory) {
                $directory = \rtrim((string)$directory, '/\\');
                if ($directory === '' || (string)$module === '') {
                    continue;
                }
                $directories[(string)$module] = $directory;
            }

            return $directories;
        }

        try {
            $modules = Env::getInstance()->getActiveModules();
        } catch (\Throwable) {
            return [];
        }

        $directories = [];
        foreach ($modules as $module => $info) {
            $basePath = \rtrim((string)($info['base_path'] ?? ''), '/\\');
            if ($basePath === '' || !\is_dir($basePath)) {
                continue;
            }
            $directories[(string)$module] = $basePath;
        }

        return $directories;
    }

    /**
     * @return array{version: int, modules: array<string, array<string, mixed>>}
     */
    private function readState(): array
    {
        $file = $this->stateFilePath();
        if ($file === '' || !\is_file($file)) {
            return ['version' => 0, 'modules' => []];
        }
        $raw = @\file_get_contents($file);
        if (!\is_string($raw) || $raw === '') {
            return ['version' => 0, 'modules' => []];
        }
        $state = \json_decode($raw, true);
        if (!\is_array($state)) {
            return ['version' => 0, 'modules' => []];
        }
        $version = (int)($state['version'] ?? 0);
        if ($version < self::LEGACY_VERSION || $version > self::STATE_VERSION) {
            // 未知版本：旧状态不可比，全部当作有变化。
            return ['version' => 0, 'modules' => []];
        }
        if (!\is_array($state['modules'] ?? null)) {
            return ['version' => 0, 'modules' => []];
        }

        return ['version' => $version, 'modules' => $state['modules']];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $file = $this->stateFilePath();
        if ($file === '') {
            return;
        }
        $directory = \dirname($file);
        if (!\is_dir($directory) && !@\mkdir($directory, 0755, true) && !\is_dir($directory)) {
            return;
        }
        $json = \json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!\is_string($json)) {
            return;
        }
        $tmp = $file . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $json) === false) {
            return;
        }
        if (!@\rename($tmp, $file)) {
            @\unlink($tmp);
        }
    }

    private function stateFilePath(): string
    {
        if ($this->stateFile !== '') {
            return $this->stateFile;
        }
        if (!\defined('VAR_DIR')) {
            return '';
        }

        return \rtrim((string)\constant('VAR_DIR'), '/\\') . '/state/i18n_collect.json';
    }
}
