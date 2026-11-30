<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;

/**
 * D-FW-C：FpcHtmlDiskStore::purgeLocaleSubtrees 盘级契约。
 *
 * 在真实 generated/html 写目标根上手工造树（唯一假 host + 唯一假 locale
 * zz_DF——zz 非 ISO 语言码，永不与真实流量/真实 locale 冲突），钉死：
 * 1. {slot}/{locale}/ 与 {slot}/{CCY}/{locale}/ 两种子树都被删，含嵌套叶文件；
 * 2. 近形目录（zz/zz_DE/zz_DF_extra）与其它 locale（de_DE）及无前缀页树原样存活；
 * 3. pg/current 符号链接被跳过（双重扫描防护），slot 级 zz_DF 文件（非目录）不删；
 * 4. 扫后空父链（{CCY} 桶、空 slot、空 pg、空 host）收敛，未空的父链不动；
 * 5. 非法 locale 形状（空/default/路径穿越/裸 de）零删零扫；
 * 6. stats 计数精确到 trees/files（hosts/slots 受 dev 树残留 host 影响只钉下界）。
 */
final class FpcHtmlDiskPurgeLocaleSubtreesTest extends TestCase
{
    private const HOST_A = 'dfwc-a.test';
    private const HOST_B = 'dfwc-b.test';
    private const SLOT_A1 = 'aa11bb22cc33dd44';
    private const SLOT_A2 = 'ee55ff6677889900';
    private const SLOT_B1 = '1122334455667788';

    protected function setUp(): void
    {
        $this->removeHostTree(self::HOST_A);
        $this->removeHostTree(self::HOST_B);
    }

    protected function tearDown(): void
    {
        $this->removeHostTree(self::HOST_A);
        $this->removeHostTree(self::HOST_B);
        parent::tearDown();
    }

    public function testPurgesLocaleAndCcyLocaleTreesAcrossHostsAndSlots(): void
    {
        $base = $this->writeBase();
        // host A · slot A1：zz_DF 子树（2 文件 + 嵌套 2 文件）+ 对照树。
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF/page-a');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF/nested/deep');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/de_DE/page-c');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/unprefixed-page');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz/near-shape');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF_extra/near-shape');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DE/near-shape');
        // host A · slot A1：CCY 双前缀——EUR/zz_DF 应删，USD/zz_DF 应删且空 USD 桶收敛。
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/EUR/zz_DF/page-b');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/EUR/de_DE/keep');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/USD/zz_DF/page-c');
        // host A · slot A2：仅 zz_DF 子树——删后 slot 整个收敛。
        $this->leaf(self::HOST_A, self::SLOT_A2 . '/zz_DF/page-d');
        // host B · slot B1：zz_DF 子树——删后 host B 整个收敛。
        $this->leaf(self::HOST_B, self::SLOT_B1 . '/zz_DF/page-e');
        // pg/current 符号链接 → slot A1（跳过防双扫；目标本身是实体目录照扫）。
        $pgA = $base . DIRECTORY_SEPARATOR . self::HOST_A . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR;
        @symlink(self::SLOT_A1, $pgA . DIRECTORY_SEPARATOR . 'current');

        $stats = FpcHtmlDiskStore::purgeLocaleSubtrees('zz_DF');

        // 5 棵 zz_DF 树：slot1 直缀 + EUR/ + USD/ + slot2 + hostB。
        self::assertSame(5, $stats['trees']);
        // 文件：slot1(4) + EUR(2) + USD(2) + slot2(2) + hostB(2) = 12。
        self::assertSame(12, $stats['files']);
        self::assertGreaterThanOrEqual(3, $stats['slots']);
        self::assertGreaterThanOrEqual(2, $stats['hosts']);

        $slotA1 = $pgA . DIRECTORY_SEPARATOR . self::SLOT_A1;
        // 已删。
        self::assertDirectoryDoesNotExist($slotA1 . DIRECTORY_SEPARATOR . 'zz_DF');
        self::assertDirectoryDoesNotExist($slotA1 . DIRECTORY_SEPARATOR . 'EUR' . DIRECTORY_SEPARATOR . 'zz_DF');
        // 存活对照。
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'de_DE');
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'unprefixed-page');
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'zz');
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'zz_DF_extra');
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'zz_DE');
        // EUR 因 de_DE 残留而存活；USD 空桶收敛。
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'EUR');
        self::assertDirectoryDoesNotExist($slotA1 . DIRECTORY_SEPARATOR . 'USD');
        // 空 slot A2 整个收敛；host B（唯一内容被删）整个收敛。
        self::assertDirectoryDoesNotExist($pgA . DIRECTORY_SEPARATOR . self::SLOT_A2);
        self::assertDirectoryDoesNotExist($base . DIRECTORY_SEPARATOR . self::HOST_B);
        // current 符号链接仍指向 slot A1（未被动过）。
        self::assertTrue(is_link($pgA . DIRECTORY_SEPARATOR . 'current'));
    }

    public function testSymlinkCurrentSlotIsSkippedNotDoubleScanned(): void
    {
        $base = $this->writeBase();
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF/page-a');
        // 对照文件放实体 slot 之外：current 链接内若被误扫，会把同一棵树删两遍——
        // 用 trees/files 精确计数钉死单扫。
        $pgA = $base . DIRECTORY_SEPARATOR . self::HOST_A . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR;
        @symlink(self::SLOT_A1, $pgA . DIRECTORY_SEPARATOR . 'current');

        $stats = FpcHtmlDiskStore::purgeLocaleSubtrees('zz_DF');

        self::assertSame(1, $stats['trees'], '符号链接 current 不得造成第二次扫描');
        self::assertSame(2, $stats['files']);
        self::assertGreaterThanOrEqual(1, $stats['skipped_symlink_slots']);
    }

    public function testLocaleNamedFileAtSlotLevelIsUntouched(): void
    {
        $base = $this->writeBase();
        // slot 级存在名为 zz_DF 的**文件**（非目录）——扫描只删目录树。
        $slotDir = $base . DIRECTORY_SEPARATOR . self::HOST_A
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . self::SLOT_A1;
        self::assertTrue(@mkdir($slotDir, 0775, true) || is_dir($slotDir));
        file_put_contents($slotDir . DIRECTORY_SEPARATOR . 'zz_DF', 'not-a-tree');
        // 需要一个存活物防止 host 整个收敛影响断言——放一页。
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/de_DE/keep');

        FpcHtmlDiskStore::purgeLocaleSubtrees('zz_DF');

        self::assertFileExists($slotDir . DIRECTORY_SEPARATOR . 'zz_DF');
    }

    public function testInvalidLocaleShapesPurgeNothing(): void
    {
        $base = $this->writeBase();
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF/page-a');

        foreach (['', 'default', 'de', 'zz', '../etc', 'zz_DF/../../x', '1x_DF'] as $bad) {
            $stats = FpcHtmlDiskStore::purgeLocaleSubtrees($bad);
            self::assertSame(0, $stats['trees'], $bad . ' 不得触发任何删除');
            self::assertSame(0, $stats['files']);
        }

        $slotA1 = $base . DIRECTORY_SEPARATOR . self::HOST_A
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . self::SLOT_A1;
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'zz_DF');
    }

    public function testHyphenLocaleIsNormalizedBeforeScanning(): void
    {
        $base = $this->writeBase();
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/zz_DF/page-a');
        $this->leaf(self::HOST_A, self::SLOT_A1 . '/de_DE/keep');

        // 与 LocaleFpcPurgeStateStore::normalizeLocale 同规：zz-DF → zz_DF。
        $stats = FpcHtmlDiskStore::purgeLocaleSubtrees('zz-DF');

        self::assertSame(1, $stats['trees']);
        $slotA1 = $base . DIRECTORY_SEPARATOR . self::HOST_A
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . self::SLOT_A1;
        self::assertDirectoryDoesNotExist($slotA1 . DIRECTORY_SEPARATOR . 'zz_DF');
        self::assertDirectoryExists($slotA1 . DIRECTORY_SEPARATOR . 'de_DE');
    }

    /**
     * 与 writeBaseRoot() 同语义：staging 会话存在时落在 staging，否则 live。
     */
    private function writeBase(): string
    {
        $staging = FpcHtmlDiskStore::stagingGenerationId();
        if ($staging !== null) {
            return FpcHtmlDiskStore::generationsRoot() . DIRECTORY_SEPARATOR . $staging;
        }

        return FpcHtmlDiskStore::liveRoot();
    }

    /**
     * 造一枚叶：{host}/pg/{path}/index.html.br + index.html.ok（每叶恰 2 文件）。
     */
    private function leaf(string $host, string $pgRelativePath): void
    {
        $dir = $this->writeBase() . DIRECTORY_SEPARATOR . $host
            . DIRECTORY_SEPARATOR . FpcHtmlDiskStore::PAGE_GEN_DIR
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pgRelativePath);
        self::assertTrue(@mkdir($dir, 0775, true) || is_dir($dir), 'mkdir failed: ' . $dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.br', 'br-bytes');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html.ok', 'v1:8:0');
    }

    private function removeHostTree(string $host): void
    {
        $bases = [$this->writeBase(), FpcHtmlDiskStore::liveRoot()];
        // P1-A：purge 已跨全部存活世代扫除——历史中断 run 的残留若留在脱链孤儿
        // 世代里会 inflate 精确计数断言，清场必须覆盖 generations/ 全集。
        $gensRoot = FpcHtmlDiskStore::generationsRoot();
        foreach ((array)@scandir($gensRoot) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $genDir = $gensRoot . DIRECTORY_SEPARATOR . $name;
            if (is_dir($genDir) && !is_link($genDir)) {
                $bases[] = $genDir;
            }
        }
        foreach (array_unique($bases) as $base) {
            $dir = $base . DIRECTORY_SEPARATOR . $host;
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
