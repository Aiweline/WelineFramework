<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Console\Cache\ComplicateGc;
use Weline\Framework\Deploy\DeployStagingSession;
use Weline\Framework\Output\Cli\Printing;
use Weline\Framework\Service\Log\LogDirectoryGcService;

final class ComplicateGcPermissionResilienceTest extends TestCase
{
    private string $root;
    private string $previousStagingRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline-cgc-' . bin2hex(random_bytes(4));
        $this->previousStagingRoot = (string)getenv(DeployStagingSession::ENV_ROOT);
        putenv(DeployStagingSession::ENV_ROOT . '=' . $this->root . '/generated');
    }

    protected function tearDown(): void
    {
        if ($this->previousStagingRoot !== '') {
            putenv(DeployStagingSession::ENV_ROOT . '=' . $this->previousStagingRoot);
        } else {
            putenv(DeployStagingSession::ENV_ROOT);
        }
        $this->rmTree($this->root);
    }

    public function testUnreadableSubdirectoryDoesNotAbortComplicateGc(): void
    {
        $complicate = $this->root . '/generated/complicate';
        mkdir($complicate . '/pkg', 0777, true);
        file_put_contents($complicate . '/pkg/fresh.php', "<?php\n");
        $stale = $complicate . '/pkg/stale.php';
        file_put_contents($stale, "<?php\n");
        touch($stale, time() - 12 * 3600);

        $locked = $complicate . '/locked';
        mkdir($locked, 0777, true);
        file_put_contents($locked . '/inside.php', "<?php\n");
        chmod($locked, 0000);

        try {
            $command = new ComplicateGc(new Printing());
            ob_start();
            try {
                $exit = $command->execute(['--purge', '--dedupe', '--bin-gc'], []);
            } finally {
                ob_end_clean();
            }
        } finally {
            chmod($locked, 0777);
        }

        self::assertSame(0, $exit);
        self::assertFileDoesNotExist($stale, 'Stale artifact outside locked directory must still be reclaimed.');
        self::assertFileExists($complicate . '/pkg/fresh.php');
    }

    public function testPositionCursorSweepRemovesStaleFilesAndStaleEmptyDirs(): void
    {
        $variant = $this->root . '/generated/complicate/Weline/Demo/view/variant_old/shared/templates';
        mkdir($variant, 0777, true);
        $stale = $variant . '/old.phtml';
        file_put_contents($stale, str_repeat('x', 64));
        touch($stale, time() - 12 * 3600);
        touch($variant, time() - 12 * 3600);
        touch(\dirname($variant), time() - 12 * 3600);
        touch(\dirname($variant, 2), time() - 12 * 3600);

        // 45 天前的空目录树
        $oldEmpty = $this->root . '/generated/complicate/Weline/Demo/view/variant_empty/nested/sub';
        mkdir($oldEmpty, 0777, true);
        touch($oldEmpty, time() - 40 * 86400);
        touch(\dirname($oldEmpty), time() - 40 * 86400);

        $freshFile = $this->root . '/generated/complicate/Weline/Demo/view/variant_fresh/shared/templates/new.phtml';
        mkdir(\dirname($freshFile), 0777, true);
        file_put_contents($freshFile, 'fresh');

        // 通过 Cron\ComplicateGc 入口执行（不带 --dedupe）
        $cronTask = new \Weline\Framework\Cron\ComplicateGc();
        ob_start();
        try {
            $msg = $cronTask->execute();
        } finally {
            ob_end_clean();
        }

        self::assertIsString($msg);
        self::assertFileDoesNotExist($stale, 'mtime 过期的产物文件必须被删除');
        self::assertFileDoesNotExist(\dirname($variant), '清空后的过期模板目录应被 rmdir 回收');
        self::assertDirectoryDoesNotExist($oldEmpty, '历史过期空目录应被 rmdir 回收');
        self::assertDirectoryDoesNotExist(\dirname($oldEmpty), '已过期的空目录父层应一并回收');
        self::assertFileExists($freshFile, '保留窗口内的新产物不得删除');
        self::assertFileExists(\dirname($this->root . '/generated/complicate') . '/complicate-gc-position.cursor');
    }

    public function testLogDirectoryGcSkipsUnreadableSubdirectory(): void
    {
        $logDir = $this->root . '/log';
        mkdir($logDir, 0777, true);
        $locked = $logDir . '/locked';
        mkdir($locked, 0777, true);
        file_put_contents($locked . '/inside.log', str_repeat('x', 1024));
        chmod($locked, 0000);

        $cronLog = $this->root . '/cron.log';
        file_put_contents($cronLog, 'ok');

        try {
            $stats = (new LogDirectoryGcService())->run($logDir, $cronLog, 10_000, 5, 7);
        } finally {
            chmod($locked, 0777);
        }

        self::assertSame([], $stats['errors']);
        self::assertSame(1, $stats['scanned'], 'cron.log is still scanned when one subdirectory is unreadable.');
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0777);
        $entries = @scandir($dir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                @chmod($path, 0777);
                $this->rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
