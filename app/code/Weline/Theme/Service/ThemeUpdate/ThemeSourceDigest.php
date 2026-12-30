<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Framework\App\Env;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPageInputDigest;

/**
 * 主题构建输入的内容摘要：输入不变 → 产物不变 → 不必再建代次。
 *
 * 输入 = 主题及父主题链的设计目录 + 已启用模块中含 view/theme 的目录
 *      + 主题链的范围版本行（编辑器发布/内容修订）+ 注入计划摘要（planDigest）。
 * 不含 view/theme 的模块（如本机 Weline_Demo 或其他站专用模块）不参与主题构建，不计入摘要，
 * 以免多站协助机与单站生产机跨机协助时因无关模块差异产生假失配。
 * 路径一律相对 BP，跨机器（本机烘焙 ↔ 线上）同一份源得到同一摘要；
 * 宁可多判「有变化」（多编一次），不可漏判（发陈旧产物）。
 *
 * 文件内容哈希按 (路径, 大小, mtime) 记忆在 var 下，未变文件不重读。
 * 这份记忆只记文件事实，与环境作用域无关，故不走 scopedVarPath。
 */
final class ThemeSourceDigest
{
    /** 摘要口径变更时递增：旧批次清单里的摘要随之失配，各站各重建一次。 */
    public const VERSION = 2;

    private const STAT_CACHE_RELATIVE = 'theme-update/source-digest-stat.json';

    /** @var array<string,array{0:int,1:int,2:string}>|null */
    private ?array $stat = null;
    private bool $statDirty = false;

    public function __construct(
        private readonly WelineTheme $theme,
        private readonly ThemeScopeVersion $scopeVersion,
    ) {
    }

    public function forTheme(int $themeId): string
    {
        if ($themeId < 1) {
            throw new \InvalidArgumentException('theme_source_digest_theme_id_invalid');
        }
        $chain = $this->themeChain($themeId);
        $roots = [];
        foreach ($chain as $path) {
            $roots['design:' . $this->relative($path)] = $path;
        }
        foreach (Env::getInstance()->getActiveModules() as $module) {
            $name = (string)($module['name'] ?? '');
            $basePath = \rtrim(\str_replace('\\', '/', (string)($module['base_path'] ?? '')), '/');
            if ($name === '' || $basePath === '') {
                continue;
            }
            $themeDir = $basePath . '/view/theme';
            if (\is_dir($themeDir)) {
                $roots['module:' . $name] = $themeDir;
            }
        }
        \ksort($roots);

        $context = \hash_init('sha256');
        \hash_update($context, 'v' . self::VERSION . "\n");
        foreach ($roots as $key => $root) {
            foreach ($this->fileLines($root) as $line) {
                \hash_update($context, $key . "\t" . $line . "\n");
            }
        }
        \hash_update($context, 'scope_versions:' . $this->scopeVersionsDigest(\array_keys($chain)) . "\n");
        \hash_update($context, 'plan:' . ThemeLayoutEntityPageInputDigest::planDigest() . "\n");
        $this->saveStat();

        return \hash_final($context);
    }

    /** @return array<int,string> theme_id => 绝对设计目录（自身在前，父链在后） */
    private function themeChain(int $themeId): array
    {
        $theme = $this->theme->reset()->clearQuery()->where('id', $themeId)->find()->fetch();
        if (!$theme instanceof WelineTheme || (int)$theme->getId() !== $themeId) {
            throw new \RuntimeException('theme_source_digest_theme_missing: ' . $themeId);
        }
        $chain = [];
        while ($theme instanceof WelineTheme) {
            $id = (int)$theme->getId();
            if ($id < 1 || isset($chain[$id])) {
                break;
            }
            $path = \rtrim(\str_replace('\\', '/', $theme->getPath()), '/');
            if ($path === '' || !\is_dir($path)) {
                throw new \RuntimeException('theme_source_digest_theme_path_missing: ' . $id . ':' . $path);
            }
            $chain[$id] = $path;
            $theme = $theme->getParentTheme();
        }

        return $chain;
    }

    /** @return list<string> 「相对路径\t内容哈希」，已排序 */
    private function fileLines(string $root): array
    {
        $lines = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => !\str_starts_with($file->getFilename(), '.')
            )
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $absolute = \str_replace('\\', '/', $file->getPathname());
            $lines[] = \substr($absolute, \strlen($root) + 1) . "\t" . $this->fileHash($absolute, $file);
        }
        \sort($lines, \SORT_STRING);

        return $lines;
    }

    private function fileHash(string $absolute, \SplFileInfo $file): string
    {
        $this->loadStat();
        $size = (int)$file->getSize();
        $mtime = (int)$file->getMTime();
        $known = $this->stat[$absolute] ?? null;
        if (\is_array($known) && $known[0] === $size && $known[1] === $mtime) {
            return $known[2];
        }
        $hash = \hash_file('xxh128', $absolute);
        if (!\is_string($hash)) {
            throw new \RuntimeException('theme_source_digest_read_failed: ' . $absolute);
        }
        $this->stat[$absolute] = [$size, $mtime, $hash];
        $this->statDirty = true;

        return $hash;
    }

    /** @param list<int> $themeIds */
    private function scopeVersionsDigest(array $themeIds): string
    {
        $rows = (clone $this->scopeVersion)->reset()->clearQuery()
            ->fields(\implode(',', [
                ThemeScopeVersion::schema_fields_ID,
                ThemeScopeVersion::schema_fields_THEME_ID,
                ThemeScopeVersion::schema_fields_SCOPE,
                ThemeScopeVersion::schema_fields_SCOPE_KIND,
                ThemeScopeVersion::schema_fields_WEBSITE_ID,
                ThemeScopeVersion::schema_fields_STORE_MODE,
                ThemeScopeVersion::schema_fields_AREA,
                ThemeScopeVersion::schema_fields_LIFECYCLE,
                ThemeScopeVersion::schema_fields_CONTENT_REVISION,
                ThemeScopeVersion::schema_fields_STRUCTURE_KEY,
                ThemeScopeVersion::schema_fields_IS_CURRENT,
                ThemeScopeVersion::schema_fields_IS_PUBLISHED,
            ]))
            ->where(ThemeScopeVersion::schema_fields_THEME_ID, $themeIds, 'in')
            ->order(ThemeScopeVersion::schema_fields_ID, 'ASC')
            ->limit(100000)
            ->select()
            ->fetchArray();
        if (!\is_array($rows) || !\array_is_list($rows)) {
            throw new \RuntimeException('theme_source_digest_scope_versions_unreadable');
        }
        $normalized = [];
        foreach ($rows as $row) {
            $row = (array)$row;
            \ksort($row);
            $normalized[] = \array_map(static fn ($v): string => (string)$v, $row);
        }

        return \hash('sha256', \json_encode($normalized, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    private function relative(string $absolute): string
    {
        $overlay = \Weline\Theme\Service\ThemeDesignOverlay::canonicalDesignRelative($absolute);
        if ($overlay !== '') {
            return $overlay;
        }
        $base = \rtrim(\str_replace('\\', '/', (string)BP), '/') . '/';

        return \str_starts_with($absolute . '/', $base) ? \substr($absolute, \strlen($base)) : $absolute;
    }

    private function statFile(): string
    {
        $var = \defined('VAR_DIR') ? (string)\VAR_DIR : \rtrim((string)BP, '/\\') . '/var/';

        return \rtrim($var, '/\\') . '/' . self::STAT_CACHE_RELATIVE;
    }

    private function loadStat(): void
    {
        if ($this->stat !== null) {
            return;
        }
        $this->stat = [];
        $file = $this->statFile();
        if (!\is_file($file)) {
            return;
        }
        $raw = \file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('theme_source_digest_stat_unreadable: ' . $file);
        }
        $decoded = \json_decode($raw, true);
        // 记忆损坏只意味着要重算哈希，不影响摘要正确性。
        $this->stat = \is_array($decoded) ? $decoded : [];
    }

    private function saveStat(): void
    {
        if (!$this->statDirty || $this->stat === null) {
            return;
        }
        $file = $this->statFile();
        $dir = \dirname($file);
        if (!\is_dir($dir) && !\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            throw new \RuntimeException('theme_source_digest_stat_dir_failed: ' . $dir);
        }
        $tmp = $file . '.' . \getmypid() . '.tmp';
        if (\file_put_contents($tmp, \json_encode($this->stat, \JSON_UNESCAPED_SLASHES)) === false || !\rename($tmp, $file)) {
            throw new \RuntimeException('theme_source_digest_stat_write_failed: ' . $file);
        }
        $this->statDirty = false;
    }
}
