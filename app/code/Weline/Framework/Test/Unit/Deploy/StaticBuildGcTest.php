<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Deploy;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Deploy\PublishStateStore;
use Weline\Framework\Deploy\StaticBuildGc;
use Weline\Framework\Deploy\StaticBuildId;

/**
 * 旧构建代 GC：只删带 marker 的版本目录。有发布状态时保留集只来自世代注册表
 * （当前指针 + supported 窗口，不看 mtime）；无状态时才退回代龄/最近 N 代。
 * `.tmp-*` 视为中断产物。
 */
final class StaticBuildGcTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        // Flat-tree mode freezes version-dir GC by contract (never deletes);
        // these tests pin the versioned-dir GC branch regardless of checkout mode.
        StaticBuildId::setFlatUrlsOverride(false);
        $this->root = \sys_get_temp_dir() . '/weline-static-gc-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0775, true);
        // 隔离真实发布状态：默认路径可能存在于工作区，会改变保留集。
        PublishStateStore::overrideStateFile($this->root . '/publish_state.json');
    }

    protected function tearDown(): void
    {
        PublishStateStore::overrideStateFile(null);
        StaticBuildId::setFlatUrlsOverride(null);
        if ($this->root !== '' && \is_dir($this->root)) {
            $this->removeTree($this->root);
        }
    }

    public function testPrunesOnlyExpiredBuildDirectories(): void
    {
        $current = $this->makeBuild('aaaaaaaaaaaa', 0);
        $recent = $this->makeBuild('bbbbbbbbbbbb', 2);
        $expired = $this->makeBuild('cccccccccccc', 30);
        $tmp = $this->root . '/.tmp-dddddddddddd';
        \mkdir($tmp, 0775, true);
        \touch($tmp, \time() - 3 * 86400);
        $legacy = $this->root . '/Weline';
        \mkdir($legacy, 0775, true);
        \file_put_contents($legacy . '/a.js', 'x');
        \file_put_contents($this->root . '/.build.json', \json_encode(['build_id' => $current]));

        $result = StaticBuildGc::prune($this->root, 7, 1, false);

        self::assertDirectoryExists($this->root . '/' . $current);
        self::assertDirectoryExists($this->root . '/' . $recent);
        self::assertDirectoryDoesNotExist($this->root . '/' . $expired);
        self::assertDirectoryDoesNotExist($tmp);
        self::assertDirectoryExists($legacy, 'legacy 非版本目录不得删除');
        self::assertContains($expired, $result['deleted']);
        self::assertContains($current, $result['kept']);

        // 当前代即使超龄也必须保留
        \touch($this->root . '/' . $current, \time() - 90 * 86400);
        StaticBuildGc::prune($this->root, 7, 1, false);
        self::assertDirectoryExists($this->root . '/' . $current);
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->makeBuild('aaaaaaaaaaaa', 0);
        $expired = $this->makeBuild('cccccccccccc', 30);
        \file_put_contents($this->root . '/.build.json', \json_encode(['build_id' => 'aaaaaaaaaaaa']));

        $result = StaticBuildGc::prune($this->root, 7, 1, true);

        self::assertDirectoryExists($this->root . '/' . $expired);
        self::assertContains($expired, $result['deleted']);
    }

    public function testZeroKeepDaysPrunesAllButCurrentAndLastN(): void
    {
        $ids = ['aaaaaaaaaaaa', 'bbbbbbbbbbbb', 'cccccccccccc', 'dddddddddddd'];
        foreach ($ids as $index => $id) {
            $this->makeBuild($id, 0);
            // 用秒级 mtime 保证“最近 N 代”顺序确定
            \touch($this->root . '/' . $id, \time() - $index * 60);
        }
        \file_put_contents($this->root . '/.build.json', \json_encode(['build_id' => $ids[0]]));

        $result = StaticBuildGc::prune($this->root, 0, 2, false);

        self::assertDirectoryExists($this->root . '/' . $ids[0], '当前代必须保留');
        self::assertDirectoryExists($this->root . '/' . $ids[1]);
        self::assertDirectoryDoesNotExist($this->root . '/' . $ids[3], '超出最近 N 代应删除');
        self::assertContains($ids[3], $result['deleted']);
    }

    public function testRegistryRetentionIgnoresAgeAndRecencyWhenPublishStateExists(): void
    {
        $current = $this->makeBuild('aaaaaaaaaaaa', 0);
        $supported = $this->makeBuild('bbbbbbbbbbbb', 0);
        // 很新且排在前列，但注册表没有它 → 必须删除（指针驱动，不看 mtime/最近 N 代）。
        $unregistered = $this->makeBuild('cccccccccccc', 0);
        \touch($this->root . '/' . $supported, \time() - 120);
        \touch($this->root . '/' . $unregistered, \time());
        \file_put_contents($this->root . '/.build.json', \json_encode(['build_id' => $current]));
        \file_put_contents($this->root . '/publish_state.json', \json_encode(['chains' => [
            '1|2|frontend' => [
                'active' => ['generation_uid' => $current . '~v1', 'deploy_build' => $current],
                'supported' => [
                    ['generation_uid' => $current . '~v1'],
                    ['generation_uid' => $supported . '~v1'],
                ],
            ],
        ]]));

        $result = StaticBuildGc::prune($this->root, 30, 3, false);

        self::assertDirectoryExists($this->root . '/' . $current);
        self::assertDirectoryExists($this->root . '/' . $supported);
        self::assertDirectoryDoesNotExist($this->root . '/' . $unregistered);
        self::assertContains($unregistered, $result['deleted']);
    }

    private function makeBuild(string $id, int $ageDays): string
    {
        $dir = $this->root . '/' . $id;
        \mkdir($dir, 0775, true);
        \file_put_contents($dir . '/.weline-build-id', $id);
        \file_put_contents($dir . '/a.js', $id);
        $mtime = \time() - $ageDays * 86400;
        \touch($dir, $mtime);
        \touch($dir . '/.weline-build-id', $mtime);
        \touch($dir . '/a.js', $mtime);

        return $id;
    }

    private function removeTree(string $path): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @\rmdir($item->getPathname()) : @\unlink($item->getPathname());
        }
        @\rmdir($path);
    }
}
