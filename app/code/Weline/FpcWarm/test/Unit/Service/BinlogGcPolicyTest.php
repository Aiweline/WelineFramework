<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmReplicationService;

/**
 * binlog GC 安全边界：只有从库已执行位点在清单内才允许清理，位点未知一律拒绝。
 */
final class BinlogGcPolicyTest extends TestCase
{
    private string $bp;

    protected function setUp(): void
    {
        $this->bp = \sys_get_temp_dir() . '/fpcwarm-binlog-' . \bin2hex(\random_bytes(6));
        @\mkdir($this->bp, 0700, true);
    }

    protected function tearDown(): void
    {
        $dir = $this->bp . '/var/fpc-warm/replication';
        foreach ((array)\glob($dir . '/*') as $file) {
            @\unlink((string)$file);
        }
        @\rmdir($dir);
        @\rmdir($this->bp . '/var/fpc-warm');
        @\rmdir($this->bp . '/var');
        @\rmdir($this->bp);
    }

    public function testPurgeableCountsOnlyFilesBeforeSafePosition(): void
    {
        $files = [
            ['file' => 'ON.000001', 'bytes' => 100],
            ['file' => 'ON.000002', 'bytes' => 200],
            ['file' => 'ON.000003', 'bytes' => 300],
        ];
        self::assertSame(['bytes' => 0, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000001'));
        self::assertSame(['bytes' => 100, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000002'));
        self::assertSame(['bytes' => 300, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000003'));
    }

    public function testUnknownSafePositionRefusesPurge(): void
    {
        $files = [['file' => 'ON.000001', 'bytes' => 100]];
        self::assertSame(['bytes' => 0, 'safe' => false], FpcWarmReplicationService::purgeableBytes($files, ''));
        self::assertSame(['bytes' => 0, 'safe' => false], FpcWarmReplicationService::purgeableBytes($files, 'ON.000099'));
        self::assertSame(['bytes' => 0, 'safe' => false], FpcWarmReplicationService::purgeableBytes([], 'ON.000001'));
    }

    public function testKeepLastFilesCapsPurgeBoundary(): void
    {
        $files = [
            ['file' => 'ON.000001', 'bytes' => 100],
            ['file' => 'ON.000002', 'bytes' => 200],
            ['file' => 'ON.000003', 'bytes' => 300],
            ['file' => 'ON.000004', 'bytes' => 400],
        ];
        // 从库已执行到最新文件，但没有保留要求 → 前 3 个都可清。
        self::assertSame(['bytes' => 600, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000004'));
        // 保留最后 2 份 → 只能清前 2 个。
        self::assertSame(['bytes' => 300, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000004', 2));
        // 保留份数超过文件数 → 一个都不清，但仍然 safe（不是位点未知）。
        self::assertSame(['bytes' => 0, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000004', 10));
        // 从库落后时，位点边界优先于保留窗口。
        self::assertSame(['bytes' => 100, 'safe' => true], FpcWarmReplicationService::purgeableBytes($files, 'ON.000002', 1));
    }

    public function testPolicyPersistsAndClampsThreshold(): void
    {
        $svc = new FpcWarmReplicationService($this->bp);
        $default = $svc->readBinlogPolicy('demo');
        self::assertFalse($default['enabled']);
        self::assertSame(FpcWarmReplicationService::DEFAULT_BINLOG_THRESHOLD_BYTES, $default['threshold_bytes']);
        self::assertSame(3, $default['keep_last_files']);

        $svc->writeBinlogPolicy('demo', true, 1024);
        $saved = $svc->readBinlogPolicy('demo');
        self::assertTrue($saved['enabled']);
        // 阈值下限 64 MiB：1 KiB 的输入被抬到下限，避免把 binlog 清光。
        self::assertSame(64 * 1024 * 1024, $saved['threshold_bytes']);

        $svc->writeBinlogPolicy('demo', false, 3 * 1024 * 1024 * 1024, 0);
        $saved = $svc->readBinlogPolicy('demo');
        self::assertFalse($saved['enabled']);
        self::assertSame(3 * 1024 * 1024 * 1024, $saved['threshold_bytes']);
        // 保留份数下限 1。
        self::assertSame(1, $saved['keep_last_files']);

        $svc->writeBinlogPolicy('demo', true, 512 * 1024 * 1024, 5);
        self::assertSame(5, $svc->readBinlogPolicy('demo')['keep_last_files']);
    }
}
