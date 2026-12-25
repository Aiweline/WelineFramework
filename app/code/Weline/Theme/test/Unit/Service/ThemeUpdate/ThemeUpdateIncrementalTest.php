<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\ThemeUpdate;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBuildService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime;

/**
 * 主题更新增量：变化相对上一代批根判定（不是相对部署底座），删除也算变化；
 * 强制全量（fresh）全部记为变化；「源可能变了」标记与「内容已发布」标记分开。
 */
final class ThemeUpdateIncrementalTest extends TestCase
{
    private const FAKE_THEME_ID = 987654321;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/tu-incr-' . \bin2hex(\random_bytes(4));
        foreach (['staging/Weline/demo/css', 'batch/Weline/demo/css', 'previous/Weline/demo/css'] as $dir) {
            \mkdir($this->root . '/' . $dir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        ThemeUpdateRuntime::clearDirty(self::FAKE_THEME_ID);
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

    public function testChangedIsMeasuredAgainstPreviousGenerationNotDeployBase(): void
    {
        // 部署底座（批目录初始）没有主题产物；上一代已有同内容 → 写入批目录但不算变化
        $this->put('staging/Weline/demo/css/same.css', 'a{}');
        $this->put('previous/Weline/demo/css/same.css', 'a{}');
        $this->put('staging/Weline/demo/css/new.css', 'b{}');
        $this->put('staging/Weline/demo/css/edit.css', 'c{color:red}');
        $this->put('previous/Weline/demo/css/edit.css', 'c{color:blue}');

        $files = $this->overlay(true, $this->root . '/previous');

        self::assertSame(['Weline/demo/css/edit.css', 'Weline/demo/css/new.css'], $this->sorted($files));
        self::assertFileExists($this->root . '/batch/Weline/demo/css/same.css');
    }

    public function testRevertToDeployBaseStillCountsAsChanged(): void
    {
        // 底座与新产物一致（不必写），但上一代是另一版本 → 仍是变化，否则世代段留着上一代
        $this->put('staging/Weline/demo/css/theme.css', 'base');
        $this->put('batch/Weline/demo/css/theme.css', 'base');
        $this->put('previous/Weline/demo/css/theme.css', 'probe');

        self::assertSame(['Weline/demo/css/theme.css'], $this->overlay(true, $this->root . '/previous'));
    }

    public function testRemovedFileFromPreviousGenerationIsChanged(): void
    {
        $this->put('staging/Weline/demo/css/keep.css', 'k');
        $this->put('previous/Weline/demo/css/keep.css', 'k');
        $this->put('previous/Weline/demo/css/gone.css', 'g');

        $files = $this->overlay(true, $this->root . '/previous');
        $build = $this->builder();
        $collect = new \ReflectionMethod(ThemeUpdateBuildService::class, 'collectRemoved');
        $collect->invokeArgs($build, [$this->root . '/previous', $this->root . '/batch', 'Weline/demo', &$files]);

        self::assertSame(['Weline/demo/css/gone.css'], $files);
    }

    public function testFreshRecordsEveryFile(): void
    {
        $this->put('staging/Weline/demo/css/same.css', 'a{}');
        $this->put('batch/Weline/demo/css/same.css', 'a{}');
        $this->put('previous/Weline/demo/css/same.css', 'a{}');

        self::assertSame(['Weline/demo/css/same.css'], $this->overlay(false, $this->root . '/previous'));
    }

    public function testWithoutPreviousGenerationChangedFollowsActualWrites(): void
    {
        $this->put('staging/Weline/demo/css/same.css', 'a{}');
        $this->put('batch/Weline/demo/css/same.css', 'a{}');
        $this->put('staging/Weline/demo/css/new.css', 'b{}');

        self::assertSame(['Weline/demo/css/new.css'], $this->overlay(true, ''));
    }

    public function testSourceOnlyMarkerIsDistinguishedFromContentMarker(): void
    {
        $file = ThemeUpdateRuntime::dirtyFile(self::FAKE_THEME_ID);
        if (!\is_dir(\dirname($file))) {
            \mkdir(\dirname($file), 0775, true);
        }

        self::assertFalse(ThemeUpdateRuntime::isSourceOnlyDirty(self::FAKE_THEME_ID));

        \file_put_contents($file, \json_encode(['reason' => 'setup_upgrade', 'layouts' => [], 'all' => false, 'content' => false]));
        self::assertTrue(ThemeUpdateRuntime::isSourceOnlyDirty(self::FAKE_THEME_ID));

        \file_put_contents($file, \json_encode(['reason' => 'layout_publish', 'layouts' => [], 'all' => false, 'content' => true]));
        self::assertFalse(ThemeUpdateRuntime::isSourceOnlyDirty(self::FAKE_THEME_ID));

        // 旧格式（无 content 字段）按有内容处理
        \file_put_contents($file, \json_encode(['reason' => 'publish', 'layouts' => [], 'all' => true]));
        self::assertFalse(ThemeUpdateRuntime::isSourceOnlyDirty(self::FAKE_THEME_ID));
    }

    /** @return list<string> */
    private function overlay(bool $onlyChanged, string $compareRoot): array
    {
        $count = 0;
        $files = [];
        $overlay = new \ReflectionMethod(ThemeUpdateBuildService::class, 'overlayTree');
        $overlay->invokeArgs($this->builder(), [
            $this->root . '/staging',
            $this->root . '/batch',
            &$count,
            &$files,
            '',
            $onlyChanged,
            $compareRoot,
        ]);

        return $this->sorted($files);
    }

    private function builder(): ThemeUpdateBuildService
    {
        return (new \ReflectionClass(ThemeUpdateBuildService::class))->newInstanceWithoutConstructor();
    }

    private function put(string $relative, string $content): void
    {
        \file_put_contents($this->root . '/' . $relative, $content);
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private function sorted(array $files): array
    {
        \sort($files);

        return $files;
    }
}
