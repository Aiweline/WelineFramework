<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Console\Cache\Flush;

final class FlushExcludeGitCacheTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'weline-flush-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->root);
    }

    public function testGetAllCacheDirectoriesExcludesCoreUpdateAndGitRepos(): void
    {
        mkdir($this->root . '/core-update/.git', 0777, true);
        file_put_contents($this->root . '/core-update/source.php', '<?php // core cache');
        mkdir($this->root . '/another_repo/.git', 0777, true);
        mkdir($this->root . '/weline_theme_pool', 0777, true);
        mkdir($this->root . '/eav', 0777, true);

        $method = new \ReflectionMethod(Flush::class, 'getAllCacheDirectories');
        $dirs = (new \ReflectionMethod(Flush::class, 'getAllCacheDirectories'))->invoke(self::makeFlush(), $this->root);

        $names = array_column($dirs, 'name');
        sort($names);
        self::assertSame(['eav', 'weline_theme_pool'], $names);
    }

    public function testCleanupExpiredCacheRemovesStaleAndSkipsFresh(): void
    {
        $pool = $this->root . '/pool';
        mkdir($pool, 0777, true);
        $stale = $pool . '/stale.cache';
        file_put_contents($stale, 'stale');
        touch($stale, time() - 3 * 86400);
        $fresh = $pool . '/fresh.cache';
        file_put_contents($fresh, 'fresh');

        $method = new \ReflectionMethod(Flush::class, 'cleanupExpiredCache');
        $result = $method->invoke(self::makeFlush(), $pool);

        self::assertSame(1, $result['count']);
        self::assertFileDoesNotExist($stale);
        self::assertFileExists($fresh);
    }

    private static function makeFlush(): Flush
    {
        return (new \ReflectionClass(Flush::class))->newInstanceWithoutConstructor();
    }
}
