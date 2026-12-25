<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\ThemeUpdate;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeUpdate\ThemeSourceDigest;

/**
 * 构建输入摘要的文件部分：内容变 → 摘要变；只按 (大小, mtime) 记忆，未变文件不重读；
 * 路径相对根目录（跨机器同一份源同一摘要）；点文件（.DS_Store 等）不计入。
 */
final class ThemeSourceDigestTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/tu-digest-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root . '/frontend/css', 0775, true);
        \file_put_contents($this->root . '/frontend/css/a.css', 'body{color:red}');
        \file_put_contents($this->root . '/frontend/layout.phtml', '<div></div>');
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !\is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->root);
    }

    public function testLinesAreRelativeSortedAndSkipDotFiles(): void
    {
        \file_put_contents($this->root . '/frontend/.DS_Store', 'x');
        $lines = $this->lines($this->digest());

        self::assertCount(2, $lines);
        self::assertStringStartsWith("frontend/css/a.css\t", $lines[0]);
        self::assertStringStartsWith("frontend/layout.phtml\t", $lines[1]);
    }

    public function testContentChangeChangesLine(): void
    {
        $digest = $this->digest();
        $before = $this->lines($digest);
        \file_put_contents($this->root . '/frontend/css/a.css', 'body{color:blue;}');
        \clearstatcache();

        self::assertNotSame($before, $this->lines($digest));
    }

    public function testUnchangedStatReusesMemoWithoutRereading(): void
    {
        $digest = $this->digest();
        $file = $this->root . '/frontend/css/a.css';
        $stat = new \ReflectionProperty(ThemeSourceDigest::class, 'stat');
        $stat->setValue($digest, [$file => [\filesize($file), \filemtime($file), 'memo']]);

        self::assertContains("frontend/css/a.css\tmemo", $this->lines($digest));
    }

    private function digest(): ThemeSourceDigest
    {
        $digest = (new \ReflectionClass(ThemeSourceDigest::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ThemeSourceDigest::class, 'stat'))->setValue($digest, []);

        return $digest;
    }

    /** @return list<string> */
    private function lines(ThemeSourceDigest $digest): array
    {
        return (new \ReflectionMethod(ThemeSourceDigest::class, 'fileLines'))->invoke($digest, $this->root);
    }
}
