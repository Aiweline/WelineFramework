<?php

declare(strict_types=1);

namespace Weline\Framework\Deploy;

final class StaticBuildPublisher
{
    public static function publish(string $staticRoot): string
    {
        $root = \rtrim($staticRoot, '/\\');
        if (!is_dir($root)) {
            throw new \RuntimeException('static_root_missing');
        }
        self::sweepStaleTmp($root);
        self::sweepStalePreviewContexts($root);
        $id = self::computeBuildId($root);
        if (StaticBuildId::isFlatMode()) {
            // flat 契约：URL 不再携带构建段，无需制造整树 12hex 副本；
            // .build.json 仍写，作为 FPC/缓存键维度与 legacy 兼容判定。
            self::writeManifest($root, $id);
            StaticBuildId::forget($root);

            return $id;
        }
        $target = $root . '/' . $id;
        $marker = $target . '/' . StaticBuildId::BUILD_MARKER;
        if (is_file($marker)) {
            self::writeManifest($root, $id);
            StaticBuildId::forget($root);
            return $id;
        }

        $staging = $root . '/.tmp-' . $id;
        if (is_dir($staging)) {
            self::removeTree($staging);
        }
        if (!@mkdir($staging, 0775, true)) {
            throw new \RuntimeException('static_build_tmp_mkdir_failed');
        }
        self::linkTree($root, $staging);
        if (@file_put_contents($staging . '/' . StaticBuildId::BUILD_MARKER, $id) === false) {
            throw new \RuntimeException('static_build_marker_write_failed');
        }
        if (!@\rename($staging, $target)) {
            throw new \RuntimeException('static_build_rename_failed');
        }
        self::writeManifest($root, $id);
        StaticBuildId::forget($root);
        return $id;
    }

    public static function computeBuildId(string $staticRoot): string
    {
        $root = \rtrim($staticRoot, '/\\');
        $hashes = [];
        $iterator = self::iterateSourceTree($root);
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            $relative = \substr($item->getPathname(), \strlen($root) + 1);
            $relative = \str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            if (self::isExcludedFromBuild($relative)) {
                continue;
            }
            $sha = @\hash_file('sha256', $item->getPathname());
            if (\is_string($sha)) {
                $hashes[$relative] = $sha;
            }
        }
        \ksort($hashes);
        $payload = '';
        foreach ($hashes as $relative => $sha) {
            $payload .= $relative . "\0" . $sha . "\n";
        }
        return \substr(\hash('sha256', $payload), 0, 12);
    }

    private static function linkTree(string $root, string $staging): void
    {
        $directories = [];
        $iterator = self::iterateSourceTree($root);
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            $relative = \substr($item->getPathname(), \strlen($root) + 1);
            $relative = \str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            if (self::isExcludedFromBuild($relative)) {
                continue;
            }
            $target = $staging . '/' . \str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $targetDir = \dirname($target);
            if (!isset($directories[$targetDir])) {
                if (!is_dir($targetDir) && !@\mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
                    throw new \RuntimeException('static_build_mkdir_failed:' . $relative);
                }
                $directories[$targetDir] = true;
            }
            if (!@\link($item->getPathname(), $target) && !@\copy($item->getPathname(), $target)) {
                throw new \RuntimeException('static_build_copy_failed:' . $relative);
            }
        }
    }

    private static function isExcludedFromBuild(string $relative): bool
    {
        if ($relative === StaticBuildId::MANIFEST
            || $relative === StaticBuildId::MANIFEST . '.tmp') {
            return true;
        }
        $base = \basename($relative);
        return $base === '.DS_Store'
            || $base === 'Thumbs.db'
            || $base === 'desktop.ini'
            || \str_ends_with($base, '.lock')
            || \str_ends_with($base, '.tmp')
            || \str_ends_with($base, '.log');
    }

    /**
     * 只遍历当前发布树：旧代目录与 .tmp-* 在「进入前」就被排除，
     * 否则每次发布都会把所有旧代整树重扫一遍（代次越多越慢）。
     */
    private static function iterateSourceTree(string $root): \RecursiveIteratorIterator
    {
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $item) use ($root): bool {
                if (!$item->isDir()) {
                    return true;
                }
                $name = $item->getFilename();
                if (\str_starts_with($name, '.tmp-') || $name === '__MACOSX') {
                    return false;
                }
                // 主题更新代次根（pub/static/tu-*）不参与构建哈希与版本树复制。
                if (\str_starts_with($name, 'tu-')
                    && \rtrim(\str_replace('\\', '/', \dirname($item->getPathname())), '/') === \rtrim(\str_replace('\\', '/', $root), '/')
                ) {
                    return false;
                }
                // D-FW-28 批二：预览会话产物根（pub/static/__preview）同理排除——
                // 它是编辑器会话期按需再生的派生物，不是部署输入；纳入哈希会让
                // 内容寻址 id 随预览用量漂移（无变化部署 id 旋转失效）。
                if ($name === '__preview'
                    && \rtrim(\str_replace('\\', '/', \dirname($item->getPathname())), '/') === \rtrim(\str_replace('\\', '/', $root), '/')
                ) {
                    return false;
                }
                if (\preg_match('/^[0-9a-f]{12}$/', $name) === 1
                    && \is_file($item->getPathname() . '/' . StaticBuildId::BUILD_MARKER)) {
                    return false;
                }

                return true;
            },
        );

        return new \RecursiveIteratorIterator($filter);
    }

    private static function writeManifest(string $root, string $id): void
    {
        $json = \json_encode([
            'build_id' => $id,
            'digest' => $id,
            'built_at' => \time(),
        ]);
        $tmp = $root . '/' . StaticBuildId::MANIFEST . '.tmp';
        if (@\file_put_contents($tmp, $json) === false || !@\rename($tmp, $root . '/' . StaticBuildId::MANIFEST)) {
            throw new \RuntimeException('static_build_manifest_write_failed');
        }
    }

    /**
     * 清理中断发布留下的 .tmp-* 暂存目录（实测 prod 残留过 1.8G 孤儿）。
     * 阈值 6 小时：正常发布秒级完成，远超此值的必是崩溃残留。
     */
    private static function sweepStaleTmp(string $root): void
    {
        $cutoff = \time() - 6 * 3600;
        foreach ((array)\glob($root . '/.tmp-*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (!\is_string($dir) || !\is_dir($dir)) {
                continue;
            }
            $mtime = @(int)\filemtime($dir);
            if ($mtime > 0 && $mtime < $cutoff) {
                self::removeTree($dir);
            }
        }
    }

    /**
     * D-FW-28 批二：预览会话产物 TTL 清扫（ctx_* 无限增长治理）。
     *
     * `pub/static/__preview/ctx_<sha>` 以编辑器会话指纹为键、按需再生——
     * 会话结束后无引用（键本身含 session_id，重开预览即新键新目录）。
     * TTL 72h：远超任何编辑会话长度；过期即孤儿，删除零风险（再访问只会
     * 命中「不存在→重新生成」路径）。生产实证 17 天残留 11 个 6.2M，
     * 随预览用量无限增长且曾参与构建哈希（本次已排除，双管齐断）。
     */
    private static function sweepStalePreviewContexts(string $root): void
    {
        $previewRoot = $root . '/__preview';
        if (!\is_dir($previewRoot)) {
            return;
        }
        $ttlSeconds = \getenv('WELINE_STATIC_PREVIEW_CTX_TTL_SECONDS');
        $ttlSeconds = \is_numeric($ttlSeconds) ? \max(3600, (int)$ttlSeconds) : 72 * 3600;
        $cutoff = \time() - $ttlSeconds;
        foreach ((array)\glob($previewRoot . '/ctx_*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (!\is_string($dir) || !\is_dir($dir) || \is_link($dir)) {
                continue;
            }
            $mtime = @(int)\filemtime($dir);
            if ($mtime > 0 && $mtime < $cutoff) {
                self::removeTree($dir);
            }
        }
    }

    private static function removeTree(string $path): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @\rmdir($item->getPathname()) : @\unlink($item->getPathname());
        }
        @\rmdir($path);
    }
}
