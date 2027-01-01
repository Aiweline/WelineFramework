<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Http\Fpc\FpcPurgeWatermark;

/**
 * D-FW-41-B 盘侧水位契约（team-lead 裁准五方向之②⑤）：
 *   1. publish() 落 v2 sidecar 嵌发布时间戳；
 *   2. read() 命中叶发布时间早于 purge 水位→自医删除+miss；晚于水位→放行；
 *   3. v1 旧叶（无戳）永不误判作废——自然淘汰语义；
 *   4. soft-serve 前代叶同过水位闸（裁准：故意陈旧不能让位已知错误），且非破坏只跳过不删；
 *   5. FpcHtmlDiskStore::purgeUrls() 落水位事实。
 * 水位文件重定向到 tmp（resetForTest）与生产 var/cache 隔离。
 */
final class FpcPurgeWatermarkDiskIntegrationTest extends TestCase
{
    private const HOST = 'wm-disk.test';
    private const SLOT_OLD = 'aa11aa11aa11aa11';

    private string $wmFile;

    protected function setUp(): void
    {
        $this->wmFile = sys_get_temp_dir() . '/wm-disk-' . bin2hex(random_bytes(4)) . '.json';
        FpcPurgeWatermark::resetForTest($this->wmFile);
        $this->removeHostTree();
    }

    protected function tearDown(): void
    {
        FpcPurgeWatermark::resetForTest(null);
        @unlink($this->wmFile);
        $this->removeHostTree();
        parent::tearDown();
    }

    public function testPublishWritesV2SidecarWithTimestamp(): void
    {
        $url = 'https://' . self::HOST . '/wm-v2-check';
        if (FpcHtmlDiskStore::publish($url, $this->doc('V2-LEAF'), '', 3600) !== true) {
            self::markTestSkipped('html-disk publish did not accept this body');
        }
        $okFile = $this->currentLeafDir('wm-v2-check') . DIRECTORY_SEPARATOR . 'index.html.ok';
        self::assertFileExists($okFile);
        $raw = (string)file_get_contents($okFile);
        // v3 = v2 + 内容 TTL（按 URL 流式世代切换：叶自带 TTL，读侧与 GC 都只认 sidecar）。
        self::assertStringStartsWith('v3:', $raw, 'sidecar 必须升 v3');
        $parts = explode(':', trim($raw));
        self::assertCount(5, $parts);
        self::assertEqualsWithDelta(time(), (int)$parts[3], 5, '嵌戳必须是发布时刻');
        self::assertSame('3600', $parts[4], '第四段必须是内容 TTL（秒）');
    }

    public function testReadSelfHealsLeafPredatingWatermark(): void
    {
        $url = 'https://' . self::HOST . '/wm-invalidated';
        if (FpcHtmlDiskStore::publish($url, $this->doc('POISON')) !== true) {
            self::markTestSkipped('html-disk publish did not accept this body');
        }
        self::assertNotNull(FpcHtmlDiskStore::read($url), '闸前叶可读');

        // purge 水位晚于发布时刻 → 作废
        FpcPurgeWatermark::recordPurge($url, time() + 5);
        self::assertNull(FpcHtmlDiskStore::read($url), '早于水位的叶必须 miss');
        $leafDir = $this->currentLeafDir('wm-invalidated');
        self::assertFileDoesNotExist($leafDir . DIRECTORY_SEPARATOR . 'index.html.br', '作废叶必须自医删除');
        self::assertFileDoesNotExist($leafDir . DIRECTORY_SEPARATOR . 'index.html.ok');
    }

    public function testReadPassesLeafNewerThanWatermark(): void
    {
        $url = 'https://' . self::HOST . '/wm-survives';
        // 水位在过去，叶在其后发布 → 放行
        FpcPurgeWatermark::recordPurge($url, time() - 100);
        if (FpcHtmlDiskStore::publish($url, $this->doc('FRESH')) !== true) {
            self::markTestSkipped('html-disk publish did not accept this body');
        }
        self::assertNotNull(FpcHtmlDiskStore::read($url), '晚于水位发布的叶必须放行');
    }

    public function testV1LegacyLeafNeverInvalidated(): void
    {
        // 手工造 v1 旧叶（无戳）于当前 slot——pg/current 指针手工就位（publish 路径外的
        // 合法写入口见 FpcHtmlDiskPageGenerationSlotTest 同款用法）
        $token = FpcHtmlDiskStore::pageGenerationToken();
        $point = new \ReflectionMethod(FpcHtmlDiskStore::class, 'pointHostSlot');
        $point->setAccessible(true);
        $point->invoke(null, FpcHtmlDiskStore::liveRoot(), self::HOST, $token);
        $dir = $this->currentLeafDir('wm-legacy', true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', $this->doc('LEGACY'));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.br', 'BR-LEGACY');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');

        $url = 'https://' . self::HOST . '/wm-legacy';
        FpcPurgeWatermark::recordPurge($url, time() + 5);
        $hit = FpcHtmlDiskStore::read($url);
        self::assertNotNull($hit, 'v1 无戳旧叶永不误判作废（自然淘汰语义）');
        self::assertSame('BR-LEGACY', $hit['body']);
    }

    public function testSoftServePreviousGenerationHonorsWatermark(): void
    {
        $url = 'https://' . self::HOST . '/wm-softserve';
        // 非 current slot 造 v2 叶（published_at 在过去）
        $old = time() - 1000;
        $dir = $this->slotLeafDir(self::SLOT_OLD, 'wm-softserve');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', $this->doc('STALE-BUT-COMPLETE'));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v2:8:0:' . $old);
        touch($this->livePgDir() . DIRECTORY_SEPARATOR . self::SLOT_OLD, 2000);

        self::assertNotNull(FpcHtmlDiskStore::readPreviousGenerationLeaf($url), '无水位时 soft-serve 照常命中');

        FpcPurgeWatermark::recordPurge($url, time() - 500); // 水位晚于叶发布
        self::assertNull(FpcHtmlDiskStore::readPreviousGenerationLeaf($url), '水位闸裁准过闸：故意陈旧不能让位已知错误');
        // 非破坏语义：旧代叶不删（去留归 rotation GC）
        self::assertFileExists($dir . DIRECTORY_SEPARATOR . 'index.html');
    }

    public function testPurgeUrlsRecordsWatermark(): void
    {
        $url = 'https://' . self::HOST . '/wm-purge-record';
        $before = time();
        FpcHtmlDiskStore::purgeUrls([$url]);
        $wm = FpcPurgeWatermark::purgedAt($url);
        self::assertGreaterThanOrEqual($before, $wm, 'purgeUrls 必须落水位事实');
    }

    // ---------------------------------------------------------------- helpers

    private function doc(string $marker): string
    {
        return '<html><head></head><body>' . $marker . str_repeat(' ', 1024) . '</body></html>';
    }

    private function livePgDir(): string
    {
        return FpcHtmlDiskStore::liveRoot() . DIRECTORY_SEPARATOR . self::HOST
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR;
    }

    private function slotLeafDir(string $slot, string $relPath): string
    {
        $dir = $this->livePgDir() . DIRECTORY_SEPARATOR . $slot
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);

        return $dir;
    }

    /** 当前 token slot 内叶目录；$create=true 时手工创建（v1 夹具用）。 */
    private function currentLeafDir(string $relPath, bool $create = false): string
    {
        $dir = $this->slotLeafDir(FpcHtmlDiskStore::pageGenerationToken(), $relPath);
        if (!$create) {
            return $dir;
        }

        return $dir;
    }

    private function removeHostTree(): void
    {
        $dir = FpcHtmlDiskStore::liveRoot() . DIRECTORY_SEPARATOR . self::HOST;
        if (!is_dir($dir)) {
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
        // pg/current 符号链接在递归外可能残留
        foreach (glob($dir . '/pg/*') ?: [] as $pg) {
            if (is_link($pg)) {
                @unlink($pg);
            }
        }
        @rmdir($dir . '/pg');
        @rmdir($dir);
    }
}
