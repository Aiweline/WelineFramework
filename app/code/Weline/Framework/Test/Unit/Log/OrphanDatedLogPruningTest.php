<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Log;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Service\Log\LogDirectoryGcService;

final class OrphanDatedLogPruningTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->tempDirs = [];
    }

    public function testOrphanDailyWlsLogsWithoutBaseLogArePrunedByAgeAndNewestKept(): void
    {
        $root = $this->makeTempDir();
        $wls = $root . '/wls/default';
        \mkdir($wls, 0777, true);

        // 场景还原线上 wls/default/：只有 error-YYYY-MM-DD.log 和 crash-YYYY-MM-DD.log，没有 error.log/crash.log。
        $today = \date('Y-m-d');
        $oldFile = $wls . '/error-2026-11-06.log';
        \file_put_contents($oldFile, 'old');
        \touch($oldFile, \time() - 50 * 86400);

        $recentFile = $wls . '/error-' . \date('Y-m-d', \time() - 2 * 86400) . '.log';
        \file_put_contents($recentFile, 'recent');
        \touch($recentFile, \time() - 2 * 86400);

        $todayFile = $wls . '/error-' . $today . '.log';
        \file_put_contents($todayFile, 'today-active');
        \touch($todayFile, \time());

        $crashOld = $wls . '/crash-2026-11-17.log';
        \file_put_contents($crashOld, 'crash-old');
        \touch($crashOld, \time() - 40 * 86400);

        $nonLog = $wls . '/readme.txt';
        \file_put_contents($nonLog, 'keep');

        $stats = (new LogDirectoryGcService())->run($wls, $root . '/cron.log', 50 * 1024 * 1024, 7, 7);

        self::assertFileDoesNotExist($oldFile, '超 7 天的孤儿日期日志必须被清理');
        self::assertFileDoesNotExist($crashOld, '超 7 天的孤儿 crash 日志必须被清理');
        self::assertFileExists($recentFile, '保留期内近期日志必须保留');
        self::assertFileExists($todayFile, '当天正在写入的日志绝不能被删');
        self::assertSame('today-active', (string)\file_get_contents($todayFile));
        self::assertFileExists($nonLog);
        self::assertSame(2, $stats['pruned_archives']);
    }

    public function testOrphanFamilyCountLimitKeepsNewestMaxFiles(): void
    {
        $root = $this->makeTempDir();
        \mkdir($root . '/wls', 0777, true);
        $files = [];
        for ($i = 1; $i <= 12; $i++) {
            $p = \sprintf('%s/wls/warn-2026-12-%02d.log', $root, $i);
            \file_put_contents($p, 'data-' . $i);
            \touch($p, \time() - (12 - $i) * 3600); // 全部在 7 天内，最新的是 i=12
            $files[$i] = $p;
        }

        $stats = (new LogDirectoryGcService())->run($root, $root . '/cron.log', 50 * 1024 * 1024, 5, 7);

        self::assertSame(7, $stats['pruned_archives']);
        for ($i = 1; $i <= 7; $i++) {
            self::assertFileDoesNotExist($files[$i]);
        }
        for ($i = 8; $i <= 12; $i++) {
            self::assertFileExists($files[$i]);
        }
    }

    public function testByteBudgetUsesConfiguredMaxSizeParameterNotUndefinedFallback(): void
    {
        $root = $this->makeTempDir();
        \file_put_contents($root . '/timing.log', 'live');
        // 10 个归档各 16MB，maxFiles=7：若 byteBudget 取 max(64MB, maxSize*maxFiles=16MB*7=112MB) → 预算 112MB，
        // 最新 7 个共 112MB 刚好不超预算可全留；若错用未定义 $maxSize 退回 64MB，只会留 4 个。
        for ($i = 1; $i <= 10; $i++) {
            $p = \sprintf('%s/timing-2026-11-%02d_10-00-00.log', $root, $i);
            \file_put_contents($p, '');
            \file_put_contents($p, \str_repeat('a', 16 * 1024 * 1024));
            \touch($p, \time() - (20 - $i) * 60);
        }

        (new LogDirectoryGcService())->run($root, $root . '/cron.log', 16 * 1024 * 1024, 7, 7);
        $remaining = \count(\glob($root . '/timing-*.log') ?: []);
        self::assertSame(7, $remaining, '字节预算应按传入 maxSize*maxFiles（112MB）计算，而非未定义变量退回 64MB');
    }

    private function makeTempDir(): string
    {
        $dir = \sys_get_temp_dir() . '/weline-orphan-log-gc-' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (\is_dir($path)) {
                $this->removeTree($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }
}
