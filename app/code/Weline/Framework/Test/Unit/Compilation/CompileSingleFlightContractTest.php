<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Compilation;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Compilation\AtomicCompiledFilePublisher;

final class CompileSingleFlightContractTest extends TestCase
{
    public function testNowaitLockReturnsImmediatelyWhenExternalHandleHoldsLock(): void
    {
        $dir = sys_get_temp_dir() . '/compile-nowait-test-' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        $lockFile = $dir . '/.framework-compile.lock';
        $external = fopen($lockFile, 'c+b');
        self::assertIsResource($external);
        self::assertTrue(flock($external, LOCK_EX | LOCK_NB));

        $publisher = new AtomicCompiledFilePublisher();
        $t0 = microtime(true);
        $acquired = $publisher->tryAcquireDirectoryLockNowait($dir, LOCK_EX);
        $elapsedMs = (microtime(true) - $t0) * 1000;

        try {
            self::assertFalse($acquired, '外部进程持有锁时 nowait 必须返回 false');
            self::assertLessThan(200, $elapsedMs, 'nowait 不得排队等待');

            flock($external, LOCK_UN);
            fclose($external);
            $external = null;

            self::assertTrue($publisher->tryAcquireDirectoryLockNowait($dir, LOCK_EX), '外部锁释放后应可立即拿到锁');
        } finally {
            if (is_resource($external)) {
                flock($external, LOCK_UN);
                fclose($external);
            }
            AtomicCompiledFilePublisher::releaseDirectoryLock($dir);
            @unlink($lockFile);
            @rmdir($dir);
        }
    }

    public function testWorkerBootIsDataPlanePureAndUsesSharedGenerationLock(): void
    {
        $path = \dirname(__DIR__, 4) . '/Server/bin/worker.php';
        self::assertFileExists($path);
        $src = (string)file_get_contents($path);

        self::assertStringNotContainsString('framework:compile', $src, 'Worker 进程脚本严禁调用或派生编译命令');
        self::assertStringNotContainsString('GenerationRepairService', $src, 'Worker 启动严禁执行编译自愈');
        self::assertStringNotContainsString('generation-ensure', $src, '不得保留脱壳编译审计日志路径');
        self::assertStringNotContainsString('exec(', $src, 'Worker 启动不得使用 exec 派生脱壳子进程');

        $lockPos = strpos($src, 'acquireDirectoryLock($bootstrapGenerationLockDir, \\LOCK_SH)');
        $bootstrapPos = strpos($src, '$runtime->bootstrap()');
        $releasePos = strpos($src, 'releaseDirectoryLock($bootstrapGenerationLockDir)');
        self::assertNotFalse($lockPos, 'Worker 启动读取产物前必须持有共享读锁 LOCK_SH');
        self::assertNotFalse($bootstrapPos);
        self::assertNotFalse($releasePos);
        self::assertLessThan($bootstrapPos, $lockPos, '共享读锁必须先于 runtime->bootstrap() 获取');
        self::assertGreaterThan($bootstrapPos, $releasePos, '共享读锁必须包住 runtime->bootstrap() 后释放');
    }
}
