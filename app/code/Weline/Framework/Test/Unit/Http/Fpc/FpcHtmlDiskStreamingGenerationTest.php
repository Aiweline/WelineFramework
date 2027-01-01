<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;

/**
 * 按 URL 流式世代切换：盘级契约。
 *
 * 在真实 generated/html 代树上造唯一假 host（dfs1-a.test，永不与真实流量冲突）钉死：
 * 1. 叶自带 TTL（sidecar v3）过期 → read() 自医删除并 miss（= TTL 到期重新生成）；
 * 2. 未过期叶正常命中；sidecar TTL 优先于请求期策略 TTL；
 * 3. readFreshGenerationLeaf：新页桶叶过期时回退到更旧页桶里**仍未过期**的叶；
 * 4. 全链都过期 → miss（交给源站渲染）；
 * 5. 显式 w_pg 探针不算降级命中；
 * 6. purgeSupersededLeaves：新叶所在的 current 页桶保留，旧页桶/旧世代的同 URL 叶删除；
 * 7. evictExpiredLeaves：只删过期叶（且 host 过滤生效）。
 */
final class FpcHtmlDiskStreamingGenerationTest extends TestCase
{
    private const HOST = 'dfs1-a.test';
    private const SLOT_OLD = 'a1a1a1a1a1a1a1a1';
    private const SLOT_NEW = 'b2b2b2b2b2b2b2b2';
    private const SLOT_CUR = 'c3c3c3c3c3c3c3c3';

    protected function setUp(): void
    {
        $this->removeHostEverywhere();
    }

    protected function tearDown(): void
    {
        $this->removeHostEverywhere();
        parent::tearDown();
    }

    public function testReadGatePurgesExpiredLeaf(): void
    {
        $slotMtime = 2000;
        $dir = $this->liveLeafDir(self::SLOT_CUR, 'category/expired');
        $this->writeLeaf($dir, 'EXPIRED-LEAF', \time() - 600, 10);
        $this->pointCurrent(self::SLOT_CUR);
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_CUR, $slotMtime);

        $hit = FpcHtmlDiskStore::read('https://' . self::HOST . '/category/expired', '', null, 10);

        self::assertNull($hit, 'TTL 已过：必须 miss 让源站重新渲染');
        self::assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'index.html', '过期叶必须自医删除');
        self::assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'index.html.ok');
    }

    public function testReadGateKeepsFreshLeaf(): void
    {
        $dir = $this->liveLeafDir(self::SLOT_CUR, 'category/fresh');
        $this->writeLeaf($dir, 'FRESH-LEAF', \time(), 60);
        $this->pointCurrent(self::SLOT_CUR);

        $hit = FpcHtmlDiskStore::read('https://' . self::HOST . '/category/fresh', '', null, 60);

        self::assertNotNull($hit);
        self::assertSame(self::doc('FRESH-LEAF'), $hit['body']);
    }

    public function testSidecarTtlWinsOverRequestTtl(): void
    {
        // 发布时策略是 1 小时；读侧当前策略只有 60 秒——叶自己的 TTL 说了算，不能误杀。
        $dir = $this->liveLeafDir(self::SLOT_CUR, 'category/long');
        $this->writeLeaf($dir, 'LONG-LEAF', \time() - 600, 3600);
        $this->pointCurrent(self::SLOT_CUR);

        self::assertNotNull(FpcHtmlDiskStore::read('https://' . self::HOST . '/category/long', '', null, 60));
    }

    public function testFreshGenerationLeafFallsBackToOlderUnexpiredSlot(): void
    {
        // 新页桶的叶已过期（刚部署后推过、后来 TTL 到了）；老页桶的叶仍新鲜。
        $newDir = $this->liveLeafDir(self::SLOT_NEW, 'category/deg');
        $this->writeLeaf($newDir, 'NEW-EXPIRED', \time() - 600, 10);
        $oldDir = $this->liveLeafDir(self::SLOT_OLD, 'category/deg');
        $this->writeLeaf($oldDir, 'OLD-FRESH', \time(), 3600);
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_NEW, 3000);
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_OLD, 2000);

        $hit = FpcHtmlDiskStore::readFreshGenerationLeaf('https://' . self::HOST . '/category/deg', 60);

        self::assertNotNull($hit);
        self::assertSame(self::doc('OLD-FRESH'), $hit['body'], '过期的新叶不得冒充命中，必须让位给仍有效的老叶');
        self::assertSame(self::SLOT_OLD, $hit['slot']);
        self::assertNotSame('', $hit['generation']);
    }

    public function testFreshGenerationLeafMissesWhenAllExpired(): void
    {
        $newDir = $this->liveLeafDir(self::SLOT_NEW, 'category/allbad');
        $this->writeLeaf($newDir, 'EXPIRED', \time() - 600, 10);
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_NEW, 3000);

        self::assertNull(FpcHtmlDiskStore::readFreshGenerationLeaf('https://' . self::HOST . '/category/allbad', 60));
    }

    public function testFreshGenerationLeafIgnoresExplicitProbe(): void
    {
        $dir = $this->liveLeafDir(self::SLOT_NEW, 'category/probe');
        $this->writeLeaf($dir, 'LEAF', \time(), 600);

        self::assertNull(
            FpcHtmlDiskStore::readFreshGenerationLeaf(
                'https://' . self::HOST . '/category/probe?w_pg=' . self::SLOT_NEW,
                600
            ),
            '显式 w_pg 探针要的是精确真相，跨代服务不得介入'
        );
    }

    public function testPurgeSupersededLeavesKeepsCurrentSlotOnly(): void
    {
        $curDir = $this->liveLeafDir(self::SLOT_CUR, 'category/sup');
        $this->writeLeaf($curDir, 'NEW-LEAF', \time(), 600);
        $oldDir = $this->liveLeafDir(self::SLOT_OLD, 'category/sup');
        $this->writeLeaf($oldDir, 'OLD-LEAF', \time(), 600);
        $this->pointCurrent(self::SLOT_CUR);

        $prevRoot = $this->previousGenerationRoot();
        if ($prevRoot !== null) {
            $this->genLeaf($prevRoot, self::SLOT_NEW, 'category/sup', 'PREV-LEAF');
        }

        $removed = FpcHtmlDiskStore::purgeSupersededLeaves('https://' . self::HOST . '/category/sup');

        self::assertGreaterThanOrEqual(1, $removed, '至少删掉 live 旧页桶里的同 URL 叶');
        self::assertFileExists($curDir . DIRECTORY_SEPARATOR . 'index.html', '刚落的 current 页桶叶必须保留');
        self::assertFileDoesNotExist($oldDir . DIRECTORY_SEPARATOR . 'index.html', '旧页桶的同 URL 叶必须删除');
        if ($prevRoot !== null) {
            self::assertFileDoesNotExist(
                $prevRoot . DIRECTORY_SEPARATOR . self::HOST . DIRECTORY_SEPARATOR
                . FpcHtmlDiskStore::PAGE_GEN_DIR . DIRECTORY_SEPARATOR . self::SLOT_NEW
                . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . 'sup' . DIRECTORY_SEPARATOR . 'index.html',
                '旧世代的同 URL 叶必须删除'
            );
        }
    }

    public function testEvictExpiredLeavesOnlyDropsExpiredForHost(): void
    {
        $expiredDir = $this->liveLeafDir(self::SLOT_NEW, 'category/gc-expired');
        $this->writeLeaf($expiredDir, 'EXPIRED', \time() - 600, 10);
        $freshDir = $this->liveLeafDir(self::SLOT_NEW, 'category/gc-fresh');
        $this->writeLeaf($freshDir, 'FRESH', \time(), 3600);

        $stats = FpcHtmlDiskStore::evictExpiredLeaves(0, 100, 10, self::HOST);

        self::assertGreaterThanOrEqual(1, $stats['evicted']);
        self::assertFileDoesNotExist($expiredDir . DIRECTORY_SEPARATOR . 'index.html');
        self::assertFileExists($freshDir . DIRECTORY_SEPARATOR . 'index.html', '未过期的叶不得被驱逐');
    }

    public function testForcedWriteSlotLandsInCurrentBucketWithoutMovingPointer(): void
    {
        $dir = $this->liveLeafDir(self::SLOT_CUR, 'category/forced');
        $this->writeLeaf($dir, 'OLD-LEAF', \time(), 3600);
        $this->pointCurrent(self::SLOT_CUR);
        self::assertSame(self::SLOT_CUR, FpcHtmlDiskStore::currentLiveSlotToken(self::HOST));

        FpcHtmlDiskStore::forceWriteSlot(self::SLOT_CUR);
        try {
            if (!FpcHtmlDiskStore::publish(
                'https://' . self::HOST . '/category/forced',
                self::doc('NEW-LEAF'),
                ''
            )) {
                self::markTestSkipped('html-disk publish did not accept this body');
            }
        } finally {
            FpcHtmlDiskStore::forceWriteSlot(null);
        }
        self::assertNull(FpcHtmlDiskStore::forcedWriteSlot(), '导入结束必须复位写路径锁');

        // 指针不动（未推送到的 URL 继续由 Nginx 直出旧叶），新内容就在 current 桶里。
        self::assertSame(self::SLOT_CUR, FpcHtmlDiskStore::currentLiveSlotToken(self::HOST));
        $hit = FpcHtmlDiskStore::read(
            'https://' . self::HOST . '/category/forced',
            '',
            self::SLOT_CUR,
            3600
        );
        self::assertNotNull($hit);
        $body = ($hit['encoding'] ?? null) === 'br'
            ? (string)\brotli_uncompress((string)$hit['body'])
            : (string)$hit['body'];
        self::assertStringContainsString('NEW-LEAF', $body, '新叶必须落在 current 桶，Nginx 才读得到');

        // 写入 token 桶不是当前桶时，不得在那边留叶（否则 Nginx 读不到、还多一份垃圾）。
        $token = FpcHtmlDiskStore::pageGenerationToken();
        if ($token !== self::SLOT_CUR) {
            self::assertFileDoesNotExist(
                $this->livePgDir() . \DIRECTORY_SEPARATOR . $token
                . \DIRECTORY_SEPARATOR . 'category' . \DIRECTORY_SEPARATOR . 'forced'
                . \DIRECTORY_SEPARATOR . 'index.html.br'
            );
        }
    }

    public function testAdoptLeafIntoCurrentSlotMakesItEdgeReadable(): void
    {
        // 当前桶空；新鲜叶只在旧页桶（DEGRADED 命中形态）。
        $oldDir = $this->liveLeafDir(self::SLOT_OLD, 'category/adopt');
        $this->writeLeaf($oldDir, 'ADOPTED-LEAF', \time(), 3600);
        $curSlotDir = $this->livePgDir() . \DIRECTORY_SEPARATOR . self::SLOT_CUR;
        self::assertTrue(@\mkdir($curSlotDir, 0775, true) || \is_dir($curSlotDir), 'mkdir failed: ' . $curSlotDir);
        $this->pointCurrent(self::SLOT_CUR);

        $source = FpcHtmlDiskStore::readFreshGenerationLeaf('https://' . self::HOST . '/category/adopt', 60);
        self::assertNotNull($source);
        self::assertSame(self::SLOT_OLD, $source['slot']);

        self::assertTrue(
            FpcHtmlDiskStore::adoptLeafIntoCurrentSlot(
                'https://' . self::HOST . '/category/adopt',
                (string)$source['path']
            )
        );

        // 收养成功后：current 桶能按 current 页桶读到同一份内容（Nginx 也就读得到）。
        $hit = FpcHtmlDiskStore::read(
            'https://' . self::HOST . '/category/adopt',
            '',
            null,
            3600
        );
        self::assertNotNull($hit);
        $body = ($hit['encoding'] ?? null) === 'br'
            ? (string)\brotli_uncompress((string)$hit['body'])
            : (string)$hit['body'];
        self::assertStringContainsString('ADOPTED-LEAF', $body);
        self::assertFileExists($this->liveLeafDir(self::SLOT_CUR, 'category/adopt') . '/index.html.ok');
    }

    // ---------------------------------------------------------------- helpers

    /** 满足 admitDocument 的最小完整文档（≥1024B + </body> + </html>）。 */
    private static function doc(string $marker): string
    {
        return '<html><head></head><body>' . $marker . \str_repeat(' ', 1024) . '</body></html>';
    }

    /** 写叶 + v3 sidecar（published_at / ttl 均由调用方指定，便于造过期）。 */
    private function writeLeaf(string $dir, string $marker, int $publishedAt, int $ttl): void
    {
        $html = self::doc($marker);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', $html);
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'index.html.ok',
            'v3:' . \strlen($html) . ':' . \crc32($html) . ':' . $publishedAt . ':' . $ttl
        );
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

    private function pointCurrent(string $slot): void
    {
        $link = $this->livePgDir() . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_CURRENT;
        if (is_link($link)) {
            @unlink($link);
        }
        self::assertTrue(@symlink($slot, $link), 'symlink failed: ' . $link);
    }

    private function genLeaf(string $genRoot, string $slot, string $relPath, string $marker): void
    {
        $dir = $genRoot . DIRECTORY_SEPARATOR . self::HOST
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . $slot
            . ($relPath === '' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', self::doc($marker));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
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
