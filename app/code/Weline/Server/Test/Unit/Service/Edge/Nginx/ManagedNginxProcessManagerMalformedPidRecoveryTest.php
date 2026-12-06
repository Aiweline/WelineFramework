<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Edge\Nginx;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Edge\Nginx\ManagedNginxPaths;
use Weline\Server\Service\Edge\Nginx\ManagedNginxProcessManager;

/**
 * 2026-12-01 长安汉服事故回归：
 * 被中断的启动会留下 0 字节 nginx.pid。旧 status() 在 readPid() 抛错时直接
 * fail-closed，导致 server:nginx:start 在身份门禁处拒绝任何清理，看门狗与整实例
 * 启动都解不开，边缘 Nginx 长期不在，站点 503 自循环。
 * 修复后：畸形 pid 文件按「缺失」同等处理——无存活实例绑定即报 not running，
 * 让 start() 清理坏文件并正常拉起；只有确有存活/未知实例绑定身份时才 fail-closed。
 */
final class ManagedNginxProcessManagerMalformedPidRecoveryTest extends TestCase
{
    private string $root = '';
    private ManagedNginxPaths $paths;
    private ManagedNginxProcessManager $manager;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'wls-nginx-malformed-pid-' . \bin2hex(\random_bytes(8));
        self::assertTrue(\mkdir($this->root, 0700, true));
        $canonicalRoot = \realpath($this->root);
        self::assertIsString($canonicalRoot);
        $this->root = $canonicalRoot;
        $this->paths = new ManagedNginxPaths($this->root, [
            'install_root' => 'nginx-install',
            'runtime_root' => 'nginx-runtime',
        ]);
        $this->paths->ensureRuntimeDirectories();
        $this->manager = new ManagedNginxProcessManager($this->paths);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testZeroBytePidFileWithNoBoundGenerationReportsNotRunning(): void
    {
        $this->write($this->paths->pidFile(), '');

        $status = $this->manager->status();

        self::assertTrue($status['ok'], 'malformed pid without a bound generation must be recoverable');
        self::assertFalse($status['running']);
        self::assertNull($status['pid']);
        self::assertStringContainsString('malformed', \strtolower($status['message']));
    }

    public function testGarbagePidFileWithNoBoundGenerationReportsNotRunning(): void
    {
        $this->write($this->paths->pidFile(), "not-a-pid\n");

        $status = $this->manager->status();

        self::assertTrue($status['ok']);
        self::assertFalse($status['running']);
    }

    public function testMalformedPidWithLiveBoundGenerationStillFailsClosed(): void
    {
        $this->write($this->paths->pidFile(), '');
        $manifest = $this->paths->runDir() . DIRECTORY_SEPARATOR
            . 'nginx.process-identity.json';
        $this->write($manifest, (string)\json_encode([
            'schema_version' => 1,
            'pid' => \getmypid(),
        ]));

        $status = $this->manager->status();

        self::assertFalse($status['ok'], 'a live bound generation must keep the fence closed');
        self::assertFalse($status['running']);
        self::assertSame(\getmypid(), $status['pid']);
    }

    private function write(string $path, string $contents): void
    {
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            self::assertTrue(\mkdir($dir, 0700, true));
        }
        self::assertNotFalse(\file_put_contents($path, $contents));
    }

    private function removeTree(string $path): void
    {
        if (!\file_exists($path)) {
            return;
        }
        if (\is_dir($path) && !\is_link($path)) {
            foreach (\scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
            @\rmdir($path);
            return;
        }
        @\unlink($path);
    }
}
