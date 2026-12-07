<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http\Fpc;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcPurgeWatermark;

/**
 * D-FW-41-B per-URL purge watermark 契约（team-lead 2026-12-07 裁准五方向）：
 *   ①单文件 JSON 水位表 md5(scheme://host/path)→purged_at 纯追加语义；
 *   ②shared payload 发布时间 = expires_at - policy_ttl 零格式变更重建；
 *   ③读侧热路径零IO——mtime 未变不重读；
 *   ④GC：30 天 TTL + 5 万硬顶按龄淘汰 + clearAll 换代整体清空；
 *   ⑤soft-serve 前代叶同过水位闸（故意陈旧不能让位已知错误）。
 */
final class FpcPurgeWatermarkTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wm-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->file = $this->dir . '/watermarks.json';
        FpcPurgeWatermark::resetForTest($this->file);
    }

    protected function tearDown(): void
    {
        FpcPurgeWatermark::resetForTest(null);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testRecordAndLookupRoundTrip(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/ru/blog/foo', 1700000000);
        self::assertSame(1700000000, FpcPurgeWatermark::purgedAt('https://www.example.com/ru/blog/foo'));
    }

    public function testLookupNormalizesQueryAndCase(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/ru/blog/foo', 1700000000);
        // 查询串不入水位（与 path-index 同规）；host 大小写归一
        self::assertSame(1700000000, FpcPurgeWatermark::purgedAt('https://WWW.example.com/ru/blog/foo?view=grid&utm=x'));
    }

    public function testUnknownUrlReturnsZero(): void
    {
        self::assertSame(0, FpcPurgeWatermark::purgedAt('https://www.example.com/never-purged'));
    }

    public function testInvalidationSemantics(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/x', 1700000000);
        self::assertTrue(FpcPurgeWatermark::isInvalidated('https://www.example.com/x', 1699999999), '早于水位=作废');
        self::assertFalse(FpcPurgeWatermark::isInvalidated('https://www.example.com/x', 1700000000), '同刻=不作废（purge 后重发布边界）');
        self::assertFalse(FpcPurgeWatermark::isInvalidated('https://www.example.com/x', 1700000001));
        self::assertFalse(FpcPurgeWatermark::isInvalidated('https://www.example.com/x', 0), '无戳 payload（v1 旧叶）永不作废');
    }

    public function testRecordOverwriteKeepsLatest(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/x', 1700000000);
        FpcPurgeWatermark::recordPurge('https://www.example.com/x', 1700000500);
        self::assertSame(1700000500, FpcPurgeWatermark::purgedAt('https://www.example.com/x'));
    }

    public function testMtimeCachingAvoidsRereadButSeesExternalUpdate(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/a', 1700000000);
        // 外部进程直接改文件（模拟另一 worker/CLI 写入）
        $data = json_decode((string)file_get_contents($this->file), true);
        $data[FpcPurgeWatermark::keyFor('https://www.example.com/b')] = 1700001000;
        // mtime 必须变化（同秒写入测试不可靠——强制 touch 到未来）
        file_put_contents($this->file, json_encode($data));
        touch($this->file, time() + 2);
        clearstatcache(true, $this->file);
        self::assertSame(1700001000, FpcPurgeWatermark::purgedAt('https://www.example.com/b'), 'mtime 变化必须重读');
    }

    public function testGcExpiresOldEntries(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/old', 1000);
        FpcPurgeWatermark::recordPurge('https://www.example.com/new', time());
        FpcPurgeWatermark::gc();
        self::assertSame(0, FpcPurgeWatermark::purgedAt('https://www.example.com/old'), '超 30 天 TTL 淘汰');
        self::assertGreaterThan(0, FpcPurgeWatermark::purgedAt('https://www.example.com/new'));
    }

    public function testGcTrimsToCapByOldest(): void
    {
        for ($i = 0; $i < 30; $i++) {
            FpcPurgeWatermark::recordPurge('https://www.example.com/p' . $i, 1700000000 + $i);
        }
        FpcPurgeWatermark::gc(10, PHP_INT_MAX); // cap=10，TTL 不淘汰
        $survivors = 0;
        $oldestGone = FpcPurgeWatermark::purgedAt('https://www.example.com/p0') === 0;
        for ($i = 0; $i < 30; $i++) {
            if (FpcPurgeWatermark::purgedAt('https://www.example.com/p' . $i) > 0) {
                ++$survivors;
            }
        }
        self::assertSame(10, $survivors, '硬顶按龄淘汰后恰留 cap 条');
        self::assertTrue($oldestGone, '最老者先淘汰');
        self::assertGreaterThan(0, FpcPurgeWatermark::purgedAt('https://www.example.com/p29'), '最新者存活');
    }

    public function testClearAllWipesEverything(): void
    {
        FpcPurgeWatermark::recordPurge('https://www.example.com/x', 1700000000);
        FpcPurgeWatermark::clearAll();
        self::assertSame(0, FpcPurgeWatermark::purgedAt('https://www.example.com/x'));
    }

    public function testCorruptFileTolerated(): void
    {
        file_put_contents($this->file, '{not json!!!');
        touch($this->file, time() + 5);
        clearstatcache(true, $this->file);
        FpcPurgeWatermark::resetForTest($this->file); // 冷进程视角
        self::assertSame(0, FpcPurgeWatermark::purgedAt('https://www.example.com/x'), '损坏文件按空水位处理不炸');
        // 且 recordPurge 能从损坏态恢复重写
        FpcPurgeWatermark::recordPurge('https://www.example.com/x', 1700000000);
        self::assertSame(1700000000, FpcPurgeWatermark::purgedAt('https://www.example.com/x'));
    }

    public function testKeyForIgnoresQueryButKeepsHost(): void
    {
        self::assertSame(
            FpcPurgeWatermark::keyFor('https://www.example.com/ru/x'),
            FpcPurgeWatermark::keyFor('https://www.example.com/ru/x?a=1&b=2'),
            '查询串不入键'
        );
        self::assertNotSame(
            FpcPurgeWatermark::keyFor('https://www.example.com/ru/x'),
            FpcPurgeWatermark::keyFor('https://example.com/ru/x'),
            'www 与 apex 不同键（host 粒度）'
        );
    }
}
