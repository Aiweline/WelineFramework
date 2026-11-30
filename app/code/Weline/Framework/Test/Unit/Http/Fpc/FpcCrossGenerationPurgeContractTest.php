<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;

/**
 * P1-A 跨代 purge 契约（2026-12-01，pm 裁决①③硬约束）。
 *
 * 裁决①：跨代 purge 补齐与世代留存同 commit 硬捆绑——契约测试必须钉死
 * 「purge 后**全部存活代**均无叶」。留存世代是 soft-serve 供给，定向 purge
 * 不跨代则毒叶经 readPreviousGenerationLeaf 无限复活。
 *
 * 裁决③：purge 语义单一——翻译清洗（purgeLocaleSubtrees）与冒犯性内容下架
 * （slug/host/url 级）同待遇，一律跨全部存活世代扫除。
 *
 * fixture 形态：generations/ 下手工造两个孤儿世代目录（zzgcxtest-a/b——
 * 模拟 rotation 后脱链的留存代），加上写目标根（live 或 staging）共三根，
 * 每根内置同一 host/slot/slug/locale 叶。测试结束后全部拆除，绝不触碰
 * live/previous/previous2 符号链接与真实内容。
 */
final class FpcCrossGenerationPurgeContractTest extends TestCase
{
    private const GEN_A = 'zzgcxtest-a00000000001';
    private const GEN_B = 'zzgcxtest-b00000000002';
    private const HOST = 'xgc-a.test';
    private const HOST_B = 'xgc-b.test';
    private const SLOT1 = 'aa11bb22cc33dd44';
    private const SLOT2 = 'ee55ff6677889900';
    private const LOCALE = 'qq_XG';

    protected function setUp(): void
    {
        $this->teardownFixtures();
    }

    protected function tearDown(): void
    {
        $this->teardownFixtures();
        parent::tearDown();
    }

    public function testPurgeSlugsAnySlotSweepsEverySurvivingGeneration(): void
    {
        // 三根世代（live 写根 + 两个孤儿代）× 两个 slot 各放同 slug 叶。
        foreach ($this->allRoots() as $root) {
            $this->leafIn($root, self::HOST, self::SLOT1 . '/policy/privacy');
            $this->leafIn($root, self::HOST, self::SLOT2 . '/policy/privacy');
            $this->leafIn($root, self::HOST, self::SLOT1 . '/de_DE/policy/privacy');
            $this->leafIn($root, self::HOST, self::SLOT1 . '/EUR/de_DE/policy/privacy');
            // 对照叶必须存活。
            $this->leafIn($root, self::HOST, self::SLOT1 . '/policy/terms');
        }

        FpcHtmlDiskStore::purgeSlugsAnySlot([self::HOST], ['policy/privacy']);

        // pm 裁决①合同面：全部存活世代目录逐一断言无叶——不止符号链接三根。
        foreach ($this->allGenerationDirs() as $genDir) {
            $hostRoot = $genDir . DIRECTORY_SEPARATOR . self::HOST;
            if (!is_dir($hostRoot)) {
                continue;
            }
            self::assertNull(
                $this->findLeafFiles($hostRoot, 'policy/privacy'),
                'purge 后存活代不得残留 slug 叶: ' . $genDir
            );
        }
        // 对照叶在每根存活。
        foreach ($this->allRoots() as $root) {
            self::assertFileExists(
                $root . DIRECTORY_SEPARATOR . self::HOST . DIRECTORY_SEPARATOR . 'pg'
                . DIRECTORY_SEPARATOR . self::SLOT1 . DIRECTORY_SEPARATOR . 'policy'
                . DIRECTORY_SEPARATOR . 'terms' . DIRECTORY_SEPARATOR . 'index.html.br'
            );
        }
    }

    public function testPurgeLocaleSubtreesSweepsEverySurvivingGeneration(): void
    {
        foreach ($this->allRoots() as $root) {
            $this->leafIn($root, self::HOST, self::SLOT1 . '/' . self::LOCALE . '/page-a');
            $this->leafIn($root, self::HOST, self::SLOT1 . '/EUR/' . self::LOCALE . '/page-b');
            // 对照 locale 存活。
            $this->leafIn($root, self::HOST, self::SLOT1 . '/de_DE/keep');
        }

        $stats = FpcHtmlDiskStore::purgeLocaleSubtrees(self::LOCALE);

        // 三根 × （直缀 + CCY 双前缀） = 至少 6 棵树（其它代真实 host 不含 qq_XG）。
        self::assertGreaterThanOrEqual(6, $stats['trees']);
        foreach ($this->allGenerationDirs() as $genDir) {
            $hostRoot = $genDir . DIRECTORY_SEPARATOR . self::HOST;
            if (!is_dir($hostRoot)) {
                continue;
            }
            self::assertNull(
                $this->findLocaleDir($hostRoot, self::LOCALE),
                'purge 后存活代不得残留 locale 子树: ' . $genDir
            );
        }
        foreach ($this->allRoots() as $root) {
            self::assertDirectoryExists(
                $root . DIRECTORY_SEPARATOR . self::HOST . DIRECTORY_SEPARATOR . 'pg'
                . DIRECTORY_SEPARATOR . self::SLOT1 . DIRECTORY_SEPARATOR . 'de_DE'
            );
        }
    }

    public function testPurgeHostsSweepsEverySurvivingGeneration(): void
    {
        foreach ($this->allRoots() as $root) {
            $this->leafIn($root, self::HOST, self::SLOT1 . '/any-page');
            $this->leafIn($root, self::HOST_B, self::SLOT1 . '/witness');
        }

        FpcHtmlDiskStore::purgeHosts([self::HOST]);

        foreach ($this->allGenerationDirs() as $genDir) {
            self::assertDirectoryDoesNotExist(
                $genDir . DIRECTORY_SEPARATOR . self::HOST,
                'host 级 purge 后存活代不得残留 host 树: ' . $genDir
            );
            // 目击 host 树存活。
            if (is_dir($genDir . DIRECTORY_SEPARATOR . self::HOST_B)) {
                self::assertFileExists(
                    $genDir . DIRECTORY_SEPARATOR . self::HOST_B . DIRECTORY_SEPARATOR . 'pg'
                    . DIRECTORY_SEPARATOR . self::SLOT1 . DIRECTORY_SEPARATOR . 'witness'
                    . DIRECTORY_SEPARATOR . 'index.html.br'
                );
            }
        }
    }

    public function testPurgeUrlsSweepsGenerationsAndCascadesQueryVariants(): void
    {
        foreach ($this->allRoots() as $root) {
            // 两个不同 slot 的同 URL 叶 + query 变体叶 + 对照。
            $this->leafIn($root, self::HOST, self::SLOT1 . '/product/widget');
            $this->leafIn($root, self::HOST, self::SLOT2 . '/product/widget');
            $variantDir = self::SLOT1 . '/product/widget/~q/' . sha1('color=red');
            $this->leafIn($root, self::HOST, $variantDir);
            $this->leafIn($root, self::HOST, self::SLOT1 . '/product/other');
        }

        FpcHtmlDiskStore::purgeUrls(['https://' . self::HOST . '/product/widget']);

        foreach ($this->allGenerationDirs() as $genDir) {
            $hostRoot = $genDir . DIRECTORY_SEPARATOR . self::HOST;
            if (!is_dir($hostRoot)) {
                continue;
            }
            self::assertNull(
                $this->findLeafFiles($hostRoot, 'product/widget'),
                'url purge 后存活代不得残留叶（含 query 变体级联）: ' . $genDir
            );
        }
        foreach ($this->allRoots() as $root) {
            self::assertFileExists(
                $root . DIRECTORY_SEPARATOR . self::HOST . DIRECTORY_SEPARATOR . 'pg'
                . DIRECTORY_SEPARATOR . self::SLOT1 . DIRECTORY_SEPARATOR . 'product'
                . DIRECTORY_SEPARATOR . 'other' . DIRECTORY_SEPARATOR . 'index.html.br'
            );
        }
    }

    /**
     * pm 裁决①形态钉：发布链两处 rotation 调用点均不得再配 discardAllButLive——
     * 留存与跨代 purge 同 commit 硬捆绑，灭绝调用回归即 soft-serve 供给灭绝复发。
     */
    public function testPublishChainNoLongerDiscardsGenerations(): void
    {
        $source = (string)file_get_contents(
            (new \ReflectionClass(ThemeUpdateBatchService::class))->getFileName() ?: ''
        );
        self::assertStringNotContainsString(
            'discardAllButLive();',
            $this->stripComments($source),
            '发布链任何位置不得再调 discardAllButLive（P1-A 灭绝令）'
        );
        // 两处 rotation 调用点存活（翻转仍是发布语义的一部分）。
        self::assertStringContainsString('rotateToEmptyGeneration();', $source);
    }

    /**
     * pm 裁决②形态钉：磁盘水位守卫必须按真实树深计量（2026-12-01 前深度 3
     * 在叶深 ~7 树上恒近零，守卫形同虚设），且跨代硬链接按 inode 去重。
     */
    public function testDiskHeadroomGuardMeasuresRealTree(): void
    {
        $source = (string)file_get_contents(
            (new \ReflectionClass(FpcHtmlDiskStore::class))->getFileName() ?: ''
        );
        // 深度上限必须 ≥7（叶深）——钉死「depth 3 虚设」不得回归。
        self::assertMatchesRegularExpression(
            '/treeBytes\(\$gensRoot,\s*(?:[7-9]|1\d|2\d)\)/',
            $source,
            'treeBytes 深度必须覆盖叶深（≥7），depth=3 虚设形态不得回归'
        );
        self::assertStringContainsString('fileinode', $source, '跨代硬链接必须按 inode 去重');
    }

    // ------------------------------------------------------------- fixture 工具

    /**
     * 写目标根 + 两个孤儿世代根（fixture 建造用：孤儿代不存在就先创建，
     * 保证三根都有叶可扫）。
     *
     * @return list<string>
     */
    private function allRoots(): array
    {
        $roots = [$this->writeBase()];
        foreach ([self::GEN_A, self::GEN_B] as $gen) {
            $dir = FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . $gen;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $roots[] = $dir;
        }

        return $roots;
    }

    /**
     * generations/ 下全部实体世代目录（pm 裁决①「全部存活代」的权威全集）。
     *
     * @return list<string>
     */
    private function allGenerationDirs(): array
    {
        $gensRoot = FpcHtmlDiskStore::generationsRoot();
        $items = @scandir($gensRoot);
        $dirs = [];
        foreach (is_array($items) ? $items : [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $gensRoot . DIRECTORY_SEPARATOR . $name;
            if (is_dir($path) && !is_link($path)) {
                $dirs[] = $path;
            }
        }

        return $dirs;
    }

    private function writeBase(): string
    {
        $staging = FpcHtmlDiskStore::stagingGenerationId();
        if ($staging !== null) {
            return FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . $staging;
        }

        return FpcHtmlDiskStore::liveRoot();
    }

    /**
     * 在指定世代根造一枚叶：{host}/pg/{pgRel}/index.html.br + .ok（每叶恰 2 文件）。
     */
    private function leafIn(string $genRoot, string $host, string $pgRelativePath): void
    {
        // 孤儿世代目录本身按需创建。
        if (!is_dir($genRoot) && !@mkdir($genRoot, 0775, true) && !is_dir($genRoot)) {
            self::fail('mkdir gen root failed: ' . $genRoot);
        }
        $dir = $genRoot . DIRECTORY_SEPARATOR . $host
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pgRelativePath);
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.br', 'br-bytes');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
    }

    /**
     * 在 host 树内查找路径含 $needle 的叶文件（index.html.br），找到即返回路径。
     */
    private function findLeafFiles(string $hostRoot, string $needle): ?string
    {
        $needleFs = str_replace('/', DIRECTORY_SEPARATOR, $needle);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($hostRoot, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->getFilename() !== 'index.html.br') {
                continue;
            }
            $parent = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$item->getPath());
            if (str_contains($parent, $needleFs . DIRECTORY_SEPARATOR)
                || str_ends_with($parent, $needleFs)) {
                return $item->getPathname();
            }
        }

        return null;
    }

    /**
     * 在 host 树内查找确切成段的 locale 目录，找到即返回路径。
     */
    private function findLocaleDir(string $hostRoot, string $locale): ?string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($hostRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink() && $item->getFilename() === $locale) {
                return $item->getPathname();
            }
        }

        return null;
    }

    private function teardownFixtures(): void
    {
        // 孤儿世代整树拆除。
        foreach ([self::GEN_A, self::GEN_B] as $gen) {
            $this->removeTree(FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . $gen);
        }
        // 写根/live 内的 fixture host 树拆除。
        foreach ([$this->writeBase(), FpcHtmlDiskStore::liveRoot()] as $base) {
            foreach ([self::HOST, self::HOST_B] as $host) {
                $this->removeTree($base . DIRECTORY_SEPARATOR . $host);
            }
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * 去除 PHP 注释（形态钉断言用——注释里的纪律叙述不构成调用）。
     */
    private function stripComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }

        return $out;
    }
}
