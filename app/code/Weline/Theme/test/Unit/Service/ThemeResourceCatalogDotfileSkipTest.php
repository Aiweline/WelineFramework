<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeDirectoryResolver;
use Weline\Theme\Service\ThemeResourceCatalog;

/**
 * 生产事故（2026-12-16）：主题目录中的 macOS AppleDouble 文件（._default.phtml）
 * 被 catalog 枚举为布局选项 "._default"，烘焙时被 ThemeEditorContext 正则拒绝，
 * theme:update 整代发布失败（15968311 前无任何守卫）。枚举层必须跳过点文件/点目录，
 * 与 LayoutScanner 死代码中已有的 dotfile 守卫同口径。
 */
final class ThemeResourceCatalogDotfileSkipTest extends TestCase
{
    private string $rootDir = '';

    protected function tearDown(): void
    {
        if ($this->rootDir !== '' && is_dir($this->rootDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->rootDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->rootDir);
        }
        parent::tearDown();
    }

    public function testIterateFilesSkipsDotfilesAndDotDirectories(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/weline-catalog-dotfile-' . bin2hex(random_bytes(6));
        mkdir($this->rootDir . '/cart', 0777, true);
        mkdir($this->rootDir . '/.hidden', 0777, true);
        file_put_contents($this->rootDir . '/cart/default.phtml', '<?php // layout');
        file_put_contents($this->rootDir . '/cart/._default.phtml', 'AppleDouble junk');
        file_put_contents($this->rootDir . '/.hidden/secret.phtml', '<?php // hidden');
        file_put_contents($this->rootDir . '/homepage.phtml', '<?php // layout');

        $catalog = new ThemeResourceCatalog($this->createMock(ThemeDirectoryResolver::class));
        $method = new \ReflectionMethod($catalog, 'iterateFiles');
        $method->setAccessible(true);

        $found = [];
        foreach ($method->invoke($catalog, $this->rootDir, 'layouts') as $path) {
            $found[] = str_replace('\\', '/', (string)$path);
        }

        self::assertStringContainsString('/cart/default.phtml', implode("\n", $found));
        self::assertStringContainsString('/homepage.phtml', implode("\n", $found));
        foreach ($found as $path) {
            self::assertStringNotContainsString('/._', $path, 'AppleDouble file must be skipped: ' . $path);
            self::assertStringNotContainsString('/.hidden/', $path, 'Dot directory must be skipped: ' . $path);
        }
        self::assertCount(2, $found);
    }
}
