<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Cache\Console\Cache;

use Weline\Framework\Deploy\DeployStagingSession;
use Weline\Framework\Output\Cli\Printing;

/**
 * Reclaims disk space under the compiled-template root (generated/complicate).
 *
 * Measured 2026-10-29 on the default instance: 23886 artifacts / 811.6 MB, of
 * which 20249 are com_default.phtml. Compilation is continuous rather than
 * request-driven (three consecutive pierced requests wrote 0 artifacts), so the
 * tree is kept bounded by age instead of trying to deduplicate it.
 *
 * Default mode is a dry run. Guardrails: refuses a root that is not a real
 * directory, refuses symlinked entries, and never escapes the resolved compile
 * root via "..".
 *
 * `--dedupe` reclaims content-level duplicates instead of (or in addition to)
 * ageing out old artifacts. Measured 2026-10-29: 9610 artifacts / 331.6 MB hold
 * only 2185 distinct contents / 127.2 MB, so 204.4 MB (61.6%) is byte-identical
 * duplication caused by the locale x host x theme_id key explosion. Dedup uses
 * hard links, which is safe because compiled artifacts are only ever written by
 * tempnam()+rename() (Template.php:1489-1494) — a recompile always lands on a
 * fresh inode, so it can never mutate a shared one.
 */
class ComplicateGc implements \Weline\Framework\Console\CommandInterface
{
    /** Default retention window; measured to keep the 857 keys that recompiled within 6h. */
    private const DEFAULT_KEEP_HOURS = 6;

    /** 单轮位置游标清扫默认时间预算（秒），保证 cron 到点收工不卡盘 */
    private const DEFAULT_MAX_SECONDS = 45;

    /**
     * Shared disk bytecode cache, injected by the WLS runtime. Kept in sync with
     * LongRunningPhpRuntime::RELATIVE_FILE_CACHE_DIR; duplicated here so this
     * Framework command does not depend on the Server module.
     */
    private const RELATIVE_FILE_CACHE_DIR = 'generated/framework/opcache_file_cache';

    private Printing $printing;

    public function __construct(Printing $printing)
    {
        $this->printing = $printing;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $args = [], array $data = [])
    {
        $options = $this->parseOptions($args);
        $keepHours = $options['keep-hours'];
        $dryRun = !$options['purge'];
        $dedupe = $options['dedupe'];
        $binGc = $options['bin-gc'];
        $root = DeployStagingSession::complicateRoot();

        $this->printing->title(__('模板编译产物回收'), '-', $this->printing::SUCCESS);

        $guard = $this->validateRoot($root);
        if ($guard !== '') {
            $this->printing->errorIcon($guard);

            return 1;
        }

        $cutoff = \time() - ($keepHours * 3600);
        if (!$dedupe) {
            // 默认 GC 走「对应位置 + 游标 + 时间预算」：不整树全扫，只看 mtime 过期，
            // 顺手清掉过期空目录；超时准点收工并把游标写盘，下一轮接着处理。
            $sweep = $this->sweepByPositionCursor($root, $cutoff, !$dryRun, $options['max-seconds']);
        } else {
            $single = $this->sweepByAge($root, $cutoff, !$dryRun);
            $sweep = ['scan' => $single['scan'], 'deleted' => $single['deleted'], 'dirs_removed' => 0, 'positions_done' => 0, 'positions_total' => 0];
        }
        $scan = $sweep['scan'];
        $deleted = $sweep['deleted'];

        $this->printing->keyValue([
            __('编译根目录') => $root,
            __('保留窗口') => $keepHours . ' 小时',
            __('模式') => $dryRun ? __('演练（不删除）') : __('执行删除'),
            __('本轮覆盖位置') => ($sweep['positions_done'] ?? 0) . '/' . ($sweep['positions_total'] ?? 0),
            __('清理空目录') => (string)($sweep['dirs_removed'] ?? 0),
            __('产物总数') => $scan['total_files'],
            __('占用空间') => $this->formatBytes($scan['total_bytes']),
            __('陈旧产物') => $scan['stale_files'],
            __('可释放空间') => $this->formatBytes($scan['stale_bytes']),
        ], ':', 14);

        if (!$dryRun && ($deleted['files'] > 0 || $deleted['errors'] > 0)) {
            $this->printing->successIcon(__('已删除 %{1} 个产物，释放 %{2}', [
                $deleted['files'],
                $this->formatBytes($deleted['bytes']),
            ]));

            if ($deleted['errors'] > 0) {
                $this->printing->warningIcon(__('%{1} 个条目删除失败，详见上方日志。', [$deleted['errors']]));
            }
        }

        if ($dedupe) {
            $dedupeResult = $this->dedupeByContent($root, $dryRun);

            $this->printing->keyValue([
                __('唯一内容数') => $dedupeResult['unique'],
                __('重复副本数') => $dedupeResult['duplicates'],
                __('已建立硬链接') => $dedupeResult['linked'],
                __('已是硬链接（跳过）') => $dedupeResult['already'],
                __('可回收空间') => $this->formatBytes($dedupeResult['bytes']),
                __('跳过（失败/跨设备）') => $dedupeResult['skipped'],
            ], ':', 14);

            if ($dryRun) {
                $this->printing->warningIcon(__('演练模式未建立任何硬链接；加 --purge 才真正去重。'));
            }
        }

        if ($binGc) {
            // 字节码孤儿回收同样限制时间预算（20s），防止 .bin 树过大拖住整轮 GC
            $binBudget = \max(5, (int)\floor($options['max-seconds'] * 0.45));
            $binResult = $this->collectOrphanBytecode($dryRun, (float)$binBudget);

            $this->printing->keyValue([
                __('字节码缓存目录') => $binResult['root'] === '' ? __('（不可用）') : $binResult['root'],
                __('缓存文件总数') => $binResult['total_files'],
                __('孤儿缓存（源已不存在）') => $binResult['orphan_files'],
                __('孤儿缓存占用') => $this->formatBytes($binResult['orphan_bytes']),
                __('已删除缓存数') => $binResult['deleted_files'],
                __('删除失败数') => $binResult['errors'],
            ], ':', 14);

            if ($dryRun && $binResult['orphan_files'] > 0) {
                $this->printing->warningIcon(__('演练模式未删除任何字节码缓存；加 --purge 才真正删除。'));
            }
        }

        if ($scan['stale_files'] === 0 && (!$dedupe || ($dedupeResult['linked'] ?? 0) === 0)) {
            $this->printing->successIcon(__('没有超出保留窗口的产物，无需回收。'));
        }

        return 0;
    }

    /**
     * @param array<int|string, mixed> $args
     * @return array{keep-hours:int,purge:bool}
     */
    private function parseOptions(array $args): array
    {
        $keepHours = self::DEFAULT_KEEP_HOURS;
        $purge = false;
        $dedupe = false;
        $binGc = false;

        $maxSeconds = self::DEFAULT_MAX_SECONDS;
        foreach ($args as $key => $value) {
            if (!\is_string($value)) {
                continue;
            }
            if ($value === '--purge') {
                $purge = true;
                continue;
            }
            if ($value === '--dedupe') {
                $dedupe = true;
                continue;
            }
            if ($value === '--bin-gc') {
                $binGc = true;
                continue;
            }
            if (\preg_match('/^--keep-hours=(\d+)$/', $value, $match) === 1) {
                $keepHours = (int)$match[1];
                continue;
            }
            if (\preg_match('/^--max-seconds=(\d+)$/', $value, $match) === 1) {
                $maxSeconds = (int)$match[1];
                continue;
            }
            if ($value === '--max-seconds' && isset($args[$key + 1]) && \is_numeric($args[$key + 1])) {
                $maxSeconds = (int)$args[$key + 1];
            }
            // Supports: --keep-hours 6
            if ($value === '--keep-hours' && isset($args[$key + 1]) && \is_numeric($args[$key + 1])) {
                $keepHours = (int)$args[$key + 1];
            }
        }

        if ($keepHours < 1) {
            $keepHours = self::DEFAULT_KEEP_HOURS;
        }
        if ($maxSeconds < 1) {
            $maxSeconds = self::DEFAULT_MAX_SECONDS;
        }

        return ['keep-hours' => $keepHours, 'purge' => $purge, 'dedupe' => $dedupe, 'bin-gc' => $binGc, 'max-seconds' => $maxSeconds];
    }

    private function validateRoot(string $root): string
    {
        $root = \rtrim($root, '/\\');
        if ($root === '' || !\is_dir($root)) {
            return __('编译根目录不存在或不是目录：%{1}', [$root]);
        }

        $real = \realpath($root);
        if (!\is_string($real) || $real === '' || !\is_dir($real)) {
            return __('编译根目录无法解析为真实路径：%{1}', [$root]);
        }

        // Never operate on a bare filesystem root or a path that lost its
        // generated/ ancestry (e.g. a mis-resolved staging override).
        if (!\str_contains(\str_replace('\\', '/', $real), '/generated/')) {
            return __('编译根目录不在 generated/ 下，拒绝操作：%{1}', [$real]);
        }

        return '';
    }

    /**
     * 按「<Vendor>/<Module>/<section>/<position>」对应位置游标分批清扫。
     *
     * - 不做整棵树一次性全扫：每次最多运行 $maxSeconds 秒；
     * - 只按 lstat 的 mtime 判过期，绝不打开/读取文件内容；
     * - 后序遍历顺手 rmdir 掉过期且已清空的目录（消除百万级历史空目录，越跑越快）；
     * - 游标记录上次处理的位置路径，下轮从未处理过的下一个位置继续。
     *
     * @return array{scan:array<string,int>,deleted:array{files:int,bytes:int,errors:int},dirs_removed:int,positions_done:int,positions_total:int}
     */
    private function sweepByPositionCursor(string $root, int $cutoff, bool $doDelete, int $maxSeconds): array
    {
        $rootReal = \realpath($root);
        $rootNorm = \rtrim((string)$rootReal, '/\\');
        $positions = $this->listVariantPositions($rootNorm);
        \sort($positions, \SORT_STRING);
        $totalPositions = \count($positions);
        $deadline = \microtime(true) + $maxSeconds;

        $cursorFile = \dirname($rootNorm) . DIRECTORY_SEPARATOR . 'complicate-gc-position.cursor';
        $lastPos = '';
        if (\is_file($cursorFile)) {
            $lastPos = (string)@\file_get_contents($cursorFile);
        }

        $startIndex = 0;
        if ($lastPos !== '' && $totalPositions > 0) {
            foreach ($positions as $idx => $pos) {
                if (\strcmp($pos, $lastPos) > 0) {
                    $startIndex = $idx;
                    break;
                }
            }
        }

        $scan = ['total_files' => 0, 'total_bytes' => 0, 'stale_files' => 0, 'stale_bytes' => 0];
        $deleted = ['files' => 0, 'bytes' => 0, 'errors' => 0];
        $dirsRemoved = 0;
        $done = 0;

        if ($totalPositions === 0) {
            $sub = $this->sweepOnePosition($rootNorm, $cutoff, $doDelete, $deadline, $scan, $deleted, $dirsRemoved);
        } else {
            $count = $totalPositions;
            for ($step = 0; $step < $count; $step++) {
                if ($step > 0 && \microtime(true) >= $deadline) {
                    break;
                }
                $pos = $positions[($startIndex + $step) % $count];
                $innerDeadline = \min($deadline, \microtime(true) + 5.0);
                $this->sweepOnePosition($pos, $cutoff, $doDelete, $innerDeadline, $scan, $deleted, $dirsRemoved);
                $done++;
                if (\microtime(true) >= $deadline) {
                    $lastPos = $pos;
                    break;
                }
                $lastPos = $pos;
            }
        }

        if ($doDelete && $lastPos !== '') {
            @\file_put_contents($cursorFile, $lastPos, \LOCK_EX);
        }

        return [
            'scan' => $scan,
            'deleted' => $deleted,
            'dirs_removed' => $dirsRemoved,
            'positions_done' => $done,
            'positions_total' => $totalPositions,
        ];
    }

    /**
     * 只浅层枚举到变体位置一层（vendor / module / section / position），不深入每个位置内部。
     *
     * @return list<string>
     */
    private function listVariantPositions(string $root): array
    {
        $positions = [];
        $listDirs = static function (string $dir): array {
            $entries = @\scandir($dir, \SCANDIR_SORT_NONE);
            if (!\is_array($entries)) {
                return [];
            }
            $dirs = [];
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $p = $dir . '/' . $e;
                if (\is_dir($p) && !\is_link($p)) {
                    $dirs[] = $p;
                }
            }
            return $dirs;
        };

        foreach ($listDirs($root) as $vendorDir) {
            foreach ($listDirs($vendorDir) as $moduleDir) {
                $sections = $listDirs($moduleDir);
                foreach ($sections as $sectionDir) {
                    $variants = $listDirs($sectionDir);
                    if ($variants === []) {
                        // section 本身即一个位置
                        $positions[] = $sectionDir;
                    } else {
                        foreach ($variants as $v) {
                            $positions[] = $v;
                        }
                    }
                }
            }
        }
        return $positions;
    }

    /**
     * 单个位置内的后序 mtime 过期清扫（lstat 一次拿 type/size/mtime，不读文件内容），严格受 $deadline 约束。
     */
    private function sweepOnePosition(string $dir, int $cutoff, bool $doDelete, float $deadline, array &$scan, array &$deleted, int &$dirsRemoved): void
    {
        $rootSt = @\lstat($dir);
        $stack = [[$dir, false, \is_array($rootSt) ? (int)$rootSt['mtime'] : \time()]];
        $steps = 0;
        while ($stack !== []) {
            if ((++$steps & 31) === 0 && \microtime(true) >= $deadline) {
                return;
            }
            [$path, $post, $origMtime] = \array_pop($stack);
            if ($post) {
                // 后序收尾：按「进入目录前的原始 mtime」判过期（删文件会刷新父目录 mtime，不能删后再读），
                // 非空目录 rmdir 由系统调用原子拒绝，不会误删存活文件。
                if ($path !== $dir && $doDelete && $origMtime < $cutoff && @\rmdir($path)) {
                    $dirsRemoved++;
                }
                continue;
            }

            $dirStat = @\lstat($path);
            $dirMtime = \is_array($dirStat) ? (int)$dirStat['mtime'] : \time();
            $entries = @\scandir($path, \SCANDIR_SORT_NONE);
            if (!\is_array($entries)) {
                continue;
            }
            foreach ($entries as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $full = $path . '/' . $name;
                $st = @\lstat($full);
                if (!\is_array($st)) {
                    continue;
                }
                $mode = (int)$st['mode'] & 0170000;
                if ($mode === 0040000) {
                    $stack[] = [$full, true, (int)$st['mtime']];
                    $stack[] = [$full, false, (int)$st['mtime']];
                } elseif ($mode === 0100000) {
                    $size = (int)$st['size'];
                    $scan['total_files']++;
                    $scan['total_bytes'] += $size;
                    if ((int)$st['mtime'] < $cutoff) {
                        $scan['stale_files']++;
                        $scan['stale_bytes'] += $size;
                        if ($doDelete) {
                            if (@\unlink($full)) {
                                $deleted['files']++;
                                $deleted['bytes'] += $size;
                            } else {
                                $deleted['errors']++;
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * 单遍按 mtime 扫描并（可选）删除过期产物；不打开/读取任何产物文件内容。
     *
     * @return array{scan:array{total_files:int,total_bytes:int,stale_files:int,stale_bytes:int},deleted:array{files:int,bytes:int,errors:int}}
     */
    private function sweepByAge(string $root, int $cutoff, bool $doDelete): array
    {
        $scan = ['total_files' => 0, 'total_bytes' => 0, 'stale_files' => 0, 'stale_bytes' => 0];
        $deleted = ['files' => 0, 'bytes' => 0, 'errors' => 0];
        $directories = [];

        foreach ($this->iterateEntries($root) as $entry) {
            $size = $entry['size'];
            $scan['total_files']++;
            $scan['total_bytes'] += $size;
            if ($entry['mtime'] >= $cutoff) {
                continue;
            }
            $scan['stale_files']++;
            $scan['stale_bytes'] += $size;
            if (!$doDelete) {
                continue;
            }
            $path = $entry['path'];
            if (@\unlink($path)) {
                $deleted['files']++;
                $deleted['bytes'] += $size;
                $directories[\dirname($path)] = true;
            } else {
                $deleted['errors']++;
            }
        }

        if ($doDelete && $directories !== []) {
            $this->pruneEmptyDirs($directories, $root);
        }

        return ['scan' => $scan, 'deleted' => $deleted];
    }

    /**
     * Remove directories that became empty, deepest first, without ever touching the compile root.
     *
     * @param array<string,bool> $directories
     */
    private function pruneEmptyDirs(array $directories, string $root): void
    {
        $rootNorm = \rtrim(\str_replace('\\', '/', $root), '/');
        \krsort($directories);
        $remaining = \array_keys($directories);
        while ($remaining !== []) {
            $next = [];
            foreach ($remaining as $directory) {
                $normalized = \rtrim(\str_replace('\\', '/', $directory), '/');
                if ($normalized === $rootNorm || !\str_starts_with($normalized, $rootNorm . '/')) {
                    continue;
                }
                if (!\is_dir($directory) || \is_link($directory)) {
                    continue;
                }
                $entries = @\scandir($directory, \SCANDIR_SORT_NONE);
                if (!\is_array($entries) || \count(\array_diff($entries, ['.', '..'])) > 0) {
                    continue;
                }
                if (!@\rmdir($directory)) {
                    continue;
                }
                $parent = \dirname($directory);
                if ($parent !== $rootNorm) {
                    $next[$parent] = true;
                }
            }
            $remaining = \array_keys($next);
        }
    }

    /**
     * Yields regular files only, skipping symlinks and anything that resolves
     * outside the compile root.
     *
     * @return \Generator<int, array{path:string,size:int,mtime:int}>
     */
    private function iterateEntries(string $root): \Generator
    {
        $rootReal = \realpath($root);
        if (!\is_string($rootReal) || $rootReal === '') {
            return;
        }
        $rootNorm = \rtrim($rootReal, '/\\');
        $rootPrefix = \str_replace('\\', '/', $rootNorm) . '/';

        // 不设置 FOLLOW_SYMLINKS：迭代器不会下钻目录符号链接；叠加 isLink 判断跳过文件符号链接，
        // 因此无需对每个文件调用 realpath()（百万级文件下 realpath 逐组件 lstat 是主要 I/O 瓶颈）。
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($rootNorm, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        try {
            foreach ($iterator as $file) {
                try {
                    if (!$file instanceof \SplFileInfo || $file->isLink() || !$file->isFile()) {
                        continue;
                    }
                    $path = $file->getPathname();
                    if (!\str_starts_with(\str_replace('\\', '/', $path), $rootPrefix)) {
                        continue;
                    }
                    yield [
                        'path' => $path,
                        'size' => (int)$file->getSize(),
                        'mtime' => (int)$file->getMTime(),
                    ];
                } catch (\RuntimeException) {
                    // 单条目在扫描中被删除或无权限读取时跳过，继续回收其余产物
                    continue;
                }
            }
        } catch (\UnexpectedValueException) {
            // 根目录或深层目录在扫描期间变为不可读时不抛出，保证其余 GC 阶段（去重/字节码）照常执行
            return;
        }
    }

    /**
     * Replaces byte-identical artifacts with hard links to a single canonical
     * file. Lookup paths, filenames and include() semantics are unchanged.
     *
     * Safety: compiled artifacts are only ever written via tempnam()+rename()
     * (Template.php:1489-1494), so a recompile always creates a fresh inode and
     * can never mutate the inode shared by other paths.
     *
     * @return array{unique:int,duplicates:int,linked:int,bytes:int,skipped:int,already:int}
     */
    private function dedupeByContent(string $root, bool $dryRun): array
    {
        $result = ['unique' => 0, 'duplicates' => 0, 'linked' => 0, 'bytes' => 0, 'skipped' => 0, 'already' => 0];
        $canonical = [];
        $errors = 0;

        foreach ($this->iterateEntries($root) as $entry) {
            $path = $entry['path'];
            $identity = $this->identityOf($path);
            if ($identity === null) {
                $result['skipped']++;
                continue;
            }

            // Cheap first pass: an artifact that already shares an inode with
            // another path is deduped, so hashing it again is wasted work and
            // must not be reported as reclaimable space.
            $inoKey = $identity['dev'] . ':' . $identity['ino'];
            if (isset($canonical['ino'][$inoKey])) {
                $result['already']++;
                continue;
            }

            $hash = @\hash_file('sha256', $path);
            if (!\is_string($hash) || $hash === '') {
                $result['skipped']++;
                continue;
            }

            if (!isset($canonical['hash'][$hash])) {
                $canonical['hash'][$hash] = $path;
                $canonical['ino'][$inoKey] = $path;
                $result['unique']++;
                continue;
            }

            $result['duplicates']++;
            $target = $canonical['hash'][$hash];

            // Hard links cannot span filesystems.
            $targetDev = $this->deviceOf($target);
            if ($targetDev === null || $targetDev !== $identity['dev']) {
                $result['skipped']++;
                continue;
            }

            if ($dryRun) {
                $result['bytes'] += $entry['size'];
                continue;
            }

            if ($this->replaceWithHardLink($target, $path)) {
                $result['linked']++;
                $result['bytes'] += $entry['size'];
                // The path now points at the canonical inode, so re-read the
                // identity: the pre-link inode is gone.
                $linkedIdentity = $this->identityOf($path);
                if ($linkedIdentity !== null) {
                    $canonical['ino'][$linkedIdentity['dev'] . ':' . $linkedIdentity['ino']] = $path;
                }
            } else {
                $errors++;
                $result['skipped']++;
            }
        }

        if ($errors > 0) {
            $this->printing->warningIcon(__('%{1} 个副本建立硬链接失败，详见上方日志。', [$errors]));
        }

        return $result;
    }

    /**
     * Atomically replaces $path with a hard link to $canonicalPath.
     *
     * A sibling temp name is linked first and then renamed over the destination,
     * so a failure never leaves a half-linked artifact behind.
     */
    private function replaceWithHardLink(string $canonicalPath, string $path): bool
    {
        $temp = $path . '.ghl-' . \bin2hex(\random_bytes(4));
        if (!@\link($canonicalPath, $temp)) {
            return false;
        }

        // rename() over the existing file drops the old inode while keeping the
        // temp link, so both names end up on the canonical inode.
        if (!@\rename($temp, $path)) {
            @\unlink($temp);

            return false;
        }

        return true;
    }

    private function deviceOf(string $path): ?int
    {
        $stat = @\stat($path);

        return \is_array($stat) && isset($stat['dev']) ? (int)$stat['dev'] : null;
    }

    /**
     * Filesystem identity of a path (device + inode). Two paths sharing this
     * identity are already the same file instance, i.e. deduped.
     *
     * @return array{dev:int,ino:int}|null
     */
    private function identityOf(string $path): ?array
    {
        $stat = @\stat($path);
        if (!\is_array($stat) || !isset($stat['dev'], $stat['ino'])) {
            return null;
        }

        return ['dev' => (int)$stat['dev'], 'ino' => (int)$stat['ino']];
    }

    /**
     * Removes stale entries from the shared opcache disk cache.
     *
     * PHP names a cache file `{system_id}/{absolute source path}.bin`, so an
     * entry is orphaned exactly when its source file no longer exists. That
     * happens because the compile_id is part of the compiled-template path: once
     * a template recompiles, the previous generation's `.bin` can never be hit
     * again and would otherwise accumulate forever.
     *
     * Only entries whose source is provably absent are removed; a live source
     * always keeps its cache.
     *
     * @return array{root:string,total_files:int,orphan_files:int,orphan_bytes:int,deleted_files:int,errors:int}
     */
    private function collectOrphanBytecode(bool $dryRun, float $maxSeconds = 20.0): array
    {
        $result = [
            'root' => '',
            'total_files' => 0,
            'orphan_files' => 0,
            'orphan_bytes' => 0,
            'deleted_files' => 0,
            'errors' => 0,
        ];

        $base = \defined('BP') ? (string)\BP : '';
        if ($base === '') {
            return $result;
        }

        $root = \rtrim($base, '/\\') . \DIRECTORY_SEPARATOR
            . \str_replace('/', \DIRECTORY_SEPARATOR, self::RELATIVE_FILE_CACHE_DIR);
        $result['root'] = $root;

        $real = \realpath($root);
        if (!\is_string($real) || $real === '' || !\is_dir($real)) {
            return $result;
        }

        $deadline = \microtime(true) + $maxSeconds;
        foreach ($this->iterateBytecodeEntries($real) as $entry) {
            if (\microtime(true) >= $deadline) {
                break;
            }
            $result['total_files']++;
            if ($entry['source_exists']) {
                continue;
            }

            $result['orphan_files']++;
            $result['orphan_bytes'] += $entry['size'];

            if ($dryRun) {
                continue;
            }

            if (@\unlink($entry['path'])) {
                $result['deleted_files']++;
            } else {
                $result['errors']++;
            }
        }

        return $result;
    }

    /**
     * Yields `{path,size,source_exists}` for every `.bin` under the disk cache.
     *
     * @return \Generator<int, array{path:string,size:int,source_exists:bool}>
     */
    private function iterateBytecodeEntries(string $root): \Generator
    {
        $root = \rtrim($root, '/\\') . \DIRECTORY_SEPARATOR;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        try {
            foreach ($iterator as $file) {
                try {
                    if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    if (\strtolower($file->getExtension()) !== 'bin') {
                        continue;
                    }

                    $path = $file->getPathname();
                    $relative = \substr($path, \strlen($root));

                    // Strip the leading {system_id}/ segment, then the trailing ".bin".
                    $slash = \strpos($relative, \DIRECTORY_SEPARATOR);
                    if ($slash === false) {
                        continue;
                    }
                    $source = '/' . \str_replace(\DIRECTORY_SEPARATOR, '/', \substr($relative, $slash + 1, -4));

                    yield [
                        'path' => $path,
                        'size' => (int)$file->getSize(),
                        'source_exists' => \is_file($source),
                    ];
                } catch (\RuntimeException) {
                    continue;
                }
            }
        } catch (\UnexpectedValueException) {
            return;
        }
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = \max($bytes, 0);
        $pow = (int)\floor(($bytes ? \log($bytes) : 0) / \log(1024));
        $pow = (int)\min($pow, \count($units) - 1);

        return \round($bytes / (1024 ** $pow), 2) . ' ' . $units[$pow];
    }

    /**
     * @inheritDoc
     */
    public function tip(): string
    {
        return __('回收生成的模板编译产物。[--keep-hours=N]:保留最近 N 小时（默认 6） [--dedupe]:按内容去重（硬链接） [--bin-gc]:清理孤儿字节码缓存 [--purge]:真正执行，默认仅演练');
    }

    public function help(): array|string
    {
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            '',
            $this->tip(),
            [
                '--keep-hours=N' => __('保留最近 N 小时内的产物，默认 6'),
                '--dedupe' => __('手动内容级去重（需逐文件读取做 sha256，大目录很慢；自动 cron 不启用）'),
                '--bin-gc' => __('清理源文件已不存在的 opcache 盘缓存（.bin）'),
                '--purge' => __('执行删除；不加时只打印将要释放的空间'),
            ],
            [],
            []
        );
    }
}
