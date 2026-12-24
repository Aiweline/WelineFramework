<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Http\Fpc\StaticAssetBrotliSidecar;

/**
 * 协助烤包的内容寻址静态依赖（theme-head / widget-assets 的 `{hex}.css|js`）。
 *
 * 这些包的文件名键含渲染机自身的主题代次，且由渲染时按需写入渲染机的 pub/static；
 * 出 HTML 改写器对内容寻址 URL 原样保留，被协助方也无法按 URL 反推源文件补发。
 * 因此它们必须随 HTML 一起进包：协助方 collect → 被协助方 install（只补缺、同名须同字节）
 * → verify（独立扫描包内全部 HTML，引用的内容寻址文件必须在本机静态根就位）。
 */
final class FpcWarmStaticDependencies
{
    public const DIR = 'static';
    public const INDEX_FILE = 'static-assets.json';

    private const REF_PATTERN = '~/static/((?:[A-Za-z0-9_.-]+/)+(?:theme-head|widget-assets)/[a-f0-9]{32,64}\.(?:css|js))(?=[?"\'\s)#]|$)~';

    /** @return list<string> 相对静态根的路径（去重，保持出现顺序） */
    public static function extractRefs(string $html): array
    {
        if ($html === '' || !\str_contains($html, '/static/')) {
            return [];
        }
        if (\preg_match_all(self::REF_PATTERN, $html, $m) === false) {
            return [];
        }
        $refs = [];
        foreach ($m[1] as $rel) {
            $refs[(string)$rel] = true;
        }

        return \array_keys($refs);
    }

    /**
     * 协助方：把引用到的内容寻址文件从本机静态根拷进包目录并写索引。
     * 本机缺文件说明本机渲染产物本身不完整，直接失败。
     *
     * @param array<string,true>|list<string> $refs
     * @return array{ok:bool,reason?:string,assets?:int}
     */
    public function collect(string $pkgDir, array $refs, string $staticRoot): array
    {
        $rels = \array_is_list($refs) ? $refs : \array_keys($refs);
        $pkgDir = \rtrim($pkgDir, '\\/');
        $staticRoot = \rtrim($staticRoot, '\\/');
        $index = [];
        foreach ($rels as $rel) {
            $rel = (string)$rel;
            if (!self::isSafeRel($rel)) {
                return ['ok' => false, 'reason' => 'static_dependency_path_invalid:' . $rel];
            }
            $src = $staticRoot . \DIRECTORY_SEPARATOR . $rel;
            if (!\is_file($src)) {
                return ['ok' => false, 'reason' => 'static_dependency_missing_locally:' . $rel];
            }
            $bytes = \file_get_contents($src);
            if (!\is_string($bytes) || $bytes === '') {
                return ['ok' => false, 'reason' => 'static_dependency_unreadable:' . $rel];
            }
            $dest = $pkgDir . \DIRECTORY_SEPARATOR . self::DIR . \DIRECTORY_SEPARATOR . $rel;
            $destDir = \dirname($dest);
            if (!\is_dir($destDir) && !\mkdir($destDir, 0775, true) && !\is_dir($destDir)) {
                return ['ok' => false, 'reason' => 'static_dependency_mkdir_failed:' . $rel];
            }
            if (\file_put_contents($dest, $bytes) !== \strlen($bytes)) {
                return ['ok' => false, 'reason' => 'static_dependency_copy_failed:' . $rel];
            }
            $index[$rel] = ['sha256' => \hash('sha256', $bytes), 'bytes' => \strlen($bytes)];
        }
        \ksort($index);
        $json = \json_encode($index, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
        if (\file_put_contents($pkgDir . \DIRECTORY_SEPARATOR . self::INDEX_FILE, $json . "\n") === false) {
            return ['ok' => false, 'reason' => 'static_dependency_index_write_failed'];
        }

        return ['ok' => true, 'assets' => \count($index)];
    }

    /**
     * 包内需要随传的相对文件（索引 + 依赖文件），供文件级直传通道使用。
     *
     * @return list<string>
     */
    public function packageFiles(string $pkgDir): array
    {
        $index = $this->readIndex($pkgDir);
        if ($index === null) {
            return [];
        }
        $files = [self::INDEX_FILE];
        foreach (\array_keys($index) as $rel) {
            $files[] = self::DIR . '/' . $rel;
        }

        return $files;
    }

    /**
     * 被协助方：校验包内依赖字节后补缺写入静态根；已存在的同名文件必须同字节。
     *
     * @return array{ok:bool,reason?:string,installed?:int,present?:int}
     */
    public function install(string $pkgDir, string $staticRoot): array
    {
        $index = $this->readIndex($pkgDir);
        if ($index === null) {
            return ['ok' => true, 'installed' => 0, 'present' => 0];
        }
        $pkgDir = \rtrim($pkgDir, '\\/');
        $staticRoot = \rtrim($staticRoot, '\\/');
        $installed = 0;
        $present = 0;
        foreach ($index as $rel => $meta) {
            $rel = (string)$rel;
            if (!self::isSafeRel($rel)) {
                return ['ok' => false, 'reason' => 'static_dependency_path_invalid:' . $rel];
            }
            $expected = (string)($meta['sha256'] ?? '');
            $bytes = \file_get_contents($pkgDir . \DIRECTORY_SEPARATOR . self::DIR . \DIRECTORY_SEPARATOR . $rel);
            if (!\is_string($bytes) || !\hash_equals($expected, \hash('sha256', $bytes))) {
                return ['ok' => false, 'reason' => 'static_dependency_corrupt:' . $rel];
            }
            $target = $staticRoot . \DIRECTORY_SEPARATOR . $rel;
            if (\is_file($target)) {
                $current = \hash_file('sha256', $target);
                if (!\is_string($current) || !\hash_equals($expected, $current)) {
                    return ['ok' => false, 'reason' => 'static_dependency_conflict:' . $rel];
                }
                $present++;
                continue;
            }
            $dir = \dirname($target);
            if (!\is_dir($dir) && !\mkdir($dir, 0755, true) && !\is_dir($dir)) {
                return ['ok' => false, 'reason' => 'static_dependency_mkdir_failed:' . $rel];
            }
            $tmp = $target . '.fpcwarm.' . \getmypid() . '.tmp';
            if (\file_put_contents($tmp, $bytes) !== \strlen($bytes)) {
                return ['ok' => false, 'reason' => 'static_dependency_write_failed:' . $rel];
            }
            \chmod($tmp, 0644);
            if (!\rename($tmp, $target)) {
                \unlink($tmp);

                return ['ok' => false, 'reason' => 'static_dependency_rename_failed:' . $rel];
            }
            StaticAssetBrotliSidecar::publish($target);
            $installed++;
        }

        return ['ok' => true, 'installed' => $installed, 'present' => $present];
    }

    /**
     * 被协助方门禁：独立扫描包内全部 HTML（不信任协助方索引），
     * 引用的每个内容寻址文件必须已在本机静态根。
     *
     * @return array{ok:bool,reason?:string,checked?:int}
     */
    public function verify(string $pkgDir, string $staticRoot): array
    {
        $pkgDir = \rtrim($pkgDir, '\\/');
        $staticRoot = \rtrim($staticRoot, '\\/');
        $entriesPath = $pkgDir . \DIRECTORY_SEPARATOR . 'entries.jsonl';
        $fh = \is_file($entriesPath) ? \fopen($entriesPath, 'rb') : false;
        if ($fh === false) {
            return ['ok' => false, 'reason' => 'static_dependency_entries_unreadable'];
        }
        $refs = [];
        try {
            while (($line = \fgets($fh)) !== false) {
                $entry = \json_decode(\trim($line), true);
                if (!\is_array($entry)) {
                    continue;
                }
                $html = $this->readEntryHtml($pkgDir, $entry);
                if ($html === null) {
                    return ['ok' => false, 'reason' => 'static_dependency_payload_unreadable:' . (string)($entry['body_relpath'] ?? '')];
                }
                foreach (self::extractRefs($html) as $rel) {
                    $refs[$rel] = true;
                }
            }
        } finally {
            \fclose($fh);
        }
        $missing = [];
        foreach (\array_keys($refs) as $rel) {
            if (!\is_file($staticRoot . \DIRECTORY_SEPARATOR . $rel)) {
                $missing[] = $rel;
            }
        }
        if ($missing !== []) {
            return ['ok' => false, 'reason' => 'static_dependencies_missing:' . \count($missing) . ':' . $missing[0]];
        }

        return ['ok' => true, 'checked' => \count($refs)];
    }

    /** @return array<string,array{sha256:string,bytes:int}>|null */
    private function readIndex(string $pkgDir): ?array
    {
        $path = \rtrim($pkgDir, '\\/') . \DIRECTORY_SEPARATOR . self::INDEX_FILE;
        if (!\is_file($path)) {
            return null;
        }
        $decoded = \json_decode((string)\file_get_contents($path), true);

        return \is_array($decoded) ? $decoded : null;
    }

    /** @param array<string,mixed> $entry */
    private function readEntryHtml(string $pkgDir, array $entry): ?string
    {
        $rel = (string)($entry['body_relpath'] ?? '');
        if ($rel === '' || \str_contains($rel, '..')) {
            return null;
        }
        $raw = \file_get_contents($pkgDir . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $rel));
        if (!\is_string($raw)) {
            return null;
        }
        if ((string)($entry['encoding'] ?? 'identity') === 'br') {
            $plain = \brotli_uncompress($raw);

            return \is_string($plain) ? $plain : null;
        }

        return $raw;
    }

    private static function isSafeRel(string $rel): bool
    {
        return $rel !== '' && \preg_match('#^(?:[A-Za-z0-9_.-]+/)+(?:theme-head|widget-assets)/[a-f0-9]{32,64}\.(?:css|js)$#D', $rel) === 1
            && !\str_contains($rel, '..');
    }
}
