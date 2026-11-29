<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;

/**
 * A1（批后窗口）：FpcHtmlDiskStore::readPreviousGenerationLeaf 盘级契约。
 *
 * 在真实 generated/html live/previous 代树上造唯一假 host（dfa1-a.test，
 * 永不与真实流量冲突）钉死：
 * 1. live 树非 current slot 的完整叶可读回，多 slot 时 mtime 最新者优先；
 * 2. live current slot 明确排除（它已被 nginx/read() 覆盖，重复扫描是浪费）；
 * 3. 不完整叶（无 .ok 标记）跳过且绝不删除（跨代扫描非自愈路径）；
 * 4. 显式 w_pg 探针一律 miss（代探针要精确真相，跨代服务是在说谎）；
 * 5. previous 部署代兜底：live 全无叶时读得到上一代保留叶；
 * 6. ~q 查询变体叶与首页（path=/）叶同样命中；
 * 7. .br 优先于 plain index.html 返回。
 */
final class FpcHtmlDiskPreviousGenerationLeafTest extends TestCase
{
    private const HOST = 'dfa1-a.test';
    private const SLOT_OLD = 'aa11aa11aa11aa11';
    private const SLOT_NEW = 'bb22bb22bb22bb22';
    private const SLOT_CUR = 'cc33cc33cc33cc33';

    protected function setUp(): void
    {
        $this->removeHostEverywhere();
    }

    protected function tearDown(): void
    {
        $this->removeHostEverywhere();
        parent::tearDown();
    }

    public function testServesNewestNonCurrentLiveSlotLeaf(): void
    {
        $this->liveLeaf(self::SLOT_OLD, 'category/x', 'OLD-LEAF', true, 1000);
        $this->liveLeaf(self::SLOT_NEW, 'category/x', 'NEW-LEAF', true, 2000);

        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/x');

        self::assertNotNull($hit);
        self::assertSame(self::doc('NEW-LEAF'), $hit['body'], 'mtime 最新 slot 的叶必须优先');
        self::assertNull($hit['encoding']);
    }

    public function testCurrentSlotIsExcluded(): void
    {
        // 唯一有叶的 slot 正是 current 指向者——必须 miss（该路径已被 nginx/read 覆盖）。
        $this->liveLeaf(self::SLOT_CUR, 'category/y', 'CUR-LEAF', true, 2000);
        $pg = $this->livePgDir();
        @symlink(self::SLOT_CUR, $pg . DIRECTORY_SEPARATOR . 'current');

        self::assertNull(FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/y'));
        // current 符号链接未被破坏。
        self::assertTrue(is_link($pg . DIRECTORY_SEPARATOR . 'current'));
    }

    public function testIncompleteLeafSkippedAndNeverDeleted(): void
    {
        // 新 slot 叶缺 .ok（建到一半死亡的形状）→ 跳过；老 slot 完整叶兜底。
        $this->liveLeaf(self::SLOT_NEW, 'category/z', 'HALF-LEAF', false, 2000);
        $this->liveLeaf(self::SLOT_OLD, 'category/z', 'COMPLETE-LEAF', true, 1000);

        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/z');

        self::assertNotNull($hit);
        self::assertSame(self::doc('COMPLETE-LEAF'), $hit['body']);
        // 非破坏性：不完整叶原样保留（跨代 GC 归 rotation，不归读者）。
        $halfDir = $this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_NEW . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . 'z';
        self::assertFileExists($halfDir . DIRECTORY_SEPARATOR . 'index.html');
    }

    public function testExplicitPageGenerationProbeAlwaysMisses(): void
    {
        $this->liveLeaf(self::SLOT_NEW, 'category/p', 'LEAF', true, 2000);
        $base = 'https://' . self::HOST . '/category/p';

        // 合法 token 探针：要的是该 token 的精确真相，跨代服务不得介入。
        self::assertNull(FpcHtmlDiskStore::readPreviousGenerationLeaf($base . '?w_pg=' . self::SLOT_NEW));
        // 非法 token 形状同样 present=true → miss。
        self::assertNull(FpcHtmlDiskStore::readPreviousGenerationLeaf($base . '?w_pg=nothex'));
    }

    public function testPreviousDeployGenerationFallback(): void
    {
        $prevRoot = $this->previousGenerationRoot();
        if ($prevRoot === null) {
            self::markTestSkipped('dev 树无 previous 部署代符号链接');
        }
        // live 完全无叶；叶只存在于 previous 部署代。
        $this->genLeaf($prevRoot, self::SLOT_NEW, 'category/g', 'PREVGEN-LEAF', true);

        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/g');

        self::assertNotNull($hit);
        self::assertSame(self::doc('PREVGEN-LEAF'), $hit['body']);
    }

    public function testLiveSlotWinsOverPreviousDeployGeneration(): void
    {
        $prevRoot = $this->previousGenerationRoot();
        if ($prevRoot === null) {
            self::markTestSkipped('dev 树无 previous 部署代符号链接');
        }
        $this->liveLeaf(self::SLOT_NEW, 'category/h', 'LIVE-OLD-SLOT', true, 2000);
        $this->genLeaf($prevRoot, self::SLOT_NEW, 'category/h', 'PREVGEN-LEAF', true);

        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/h');

        self::assertNotNull($hit);
        self::assertSame(self::doc('LIVE-OLD-SLOT'), $hit['body'], 'live 旧 slot 比上一整代更新，必须先赢');
    }

    public function testQueryVariantAndHomepageLeaves(): void
    {
        // 查询变体：叶落在 ~q/{sha1(query)} 下（与 resolveHostPath 同规）。
        $query = 'af_color=red';
        $variantPath = 'category/v/~q/' . sha1($query);
        $this->liveLeaf(self::SLOT_NEW, $variantPath, 'VARIANT-LEAF', true, 2000);
        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/v?' . $query);
        self::assertNotNull($hit);
        self::assertSame(self::doc('VARIANT-LEAF'), $hit['body']);

        // 首页：rel 只有 host，叶直接在 slot 根下。
        $this->liveLeaf(self::SLOT_NEW, '', 'HOME-LEAF', true, 2000);
        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/');
        self::assertNotNull($hit);
        self::assertSame(self::doc('HOME-LEAF'), $hit['body']);
    }

    public function testBrotliPreferredWhenMarked(): void
    {
        $dir = $this->liveLeafDir(self::SLOT_NEW, 'category/br');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', self::doc('PLAIN-LEAF'));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.br', 'BR-BYTES');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_NEW, 2000);

        $hit = FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/category/br');

        self::assertNotNull($hit);
        self::assertSame('br', $hit['encoding']);
        self::assertSame('BR-BYTES', $hit['body']);
    }

    public function testMissWhenNothingExistsAnywhere(): void
    {
        self::assertNull(FpcHtmlDiskStore::readPreviousGenerationLeaf('https://' . self::HOST . '/never-built'));
    }

    // ---------------------------------------------------------------- helpers

    /** 满足 admitDocument 的最小完整文档（≥1024B + </body> + </html>），内容可断言。 */
    private static function doc(string $marker): string
    {
        return '<html><head></head><body>' . $marker . \str_repeat(' ', 1024) . '</body></html>';
    }

    private function livePgDir(): string
    {
        return FpcHtmlDiskStore::liveRoot() . DIRECTORY_SEPARATOR . self::HOST
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR;
    }

    private function liveLeafDir(string $slot, string $relPath): string
    {
        $dir = $this->livePgDir() . DIRECTORY_SEPARATOR . $slot
            . ($relPath === '' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);

        return $dir;
    }

    /**
     * 在 live 树造一枚叶（可选 .ok 标记），并按给定 mtime touch slot 目录控制新旧序。
     */
    private function liveLeaf(string $slot, string $relPath, string $marker, bool $marked, int $slotMtime): void
    {
        $dir = $this->liveLeafDir($slot, $relPath);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', self::doc($marker));
        if ($marked) {
            file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
        }
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . $slot, $slotMtime);
    }

    private function genLeaf(string $genRoot, string $slot, string $relPath, string $marker, bool $marked): void
    {
        $dir = $genRoot . DIRECTORY_SEPARATOR . self::HOST
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . $slot
            . ($relPath === '' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', self::doc($marker));
        if ($marked) {
            file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
        }
    }

    private function previousGenerationRoot(): ?string
    {
        $link = FpcHtmlDiskStore::root() . DIRECTORY_SEPARATOR . 'previous';
        if (!is_link($link)) {
            return null;
        }
        $target = (string)@readlink($link);
        if ($target === '') {
            return null;
        }
        $genRoot = FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . basename($target);

        return is_dir($genRoot) ? $genRoot : null;
    }

    private function removeHostEverywhere(): void
    {
        $roots = [FpcHtmlDiskStore::liveRoot()];
        foreach (['previous', 'previous2'] as $linkName) {
            $link = FpcHtmlDiskStore::root() . DIRECTORY_SEPARATOR . $linkName;
            if (is_link($link)) {
                $target = (string)@readlink($link);
                if ($target !== '') {
                    $roots[] = FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . basename($target);
                }
            }
        }
        foreach (array_unique($roots) as $base) {
            $dir = $base . DIRECTORY_SEPARATOR . self::HOST;
            if (!is_dir($dir) || is_link($dir)) {
                continue;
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
    }
}
