<?php

declare(strict_types=1);

namespace Weline\Deploy\Test\Unit\Console\Update;

use PHPUnit\Framework\TestCase;
use Weline\Deploy\Console\Update\Core;

final class CoreUpdateDeletedTargetCleanupTest extends TestCase
{
    public function testCaseDOnlyDeletesInForceModeAndRespectsProtectedPreChecks(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 4) . '/Console/Update/Core.php',
        );
        self::assertStringContainsString("case 'D': // 删除", $src);
        self::assertStringContainsString('if ($this->forceUpdate && $this->removeDeletedCoreTarget($targetPath))', $src);
        self::assertStringContainsString('$this->deletedFiles++;', $src);

        // 受保护路径检查必须位于 switch 之前，确保 case 'D' 不会误删保护文件
        $switchPos = \strpos($src, 'switch ($status) {');
        $protPos = \strpos($src, 'if ($this->isProtectedCoreUpdatePath($normalizedPath) && file_exists($targetPath))');
        self::assertIsInt($switchPos);
        self::assertIsInt($protPos);
        self::assertLessThan($switchPos, $protPos);
    }

    public function testRemoveDeletedCoreTargetSafetyRules(): void
    {
        $m = new \ReflectionMethod(Core::class, 'removeDeletedCoreTarget');
        $core = (new \ReflectionClass(Core::class))->newInstanceWithoutConstructor();

        $dir = \sys_get_temp_dir() . '/weline-core-d-test-' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0700, true);
        $real = $dir . '/real.phtml';
        \file_put_contents($real, 'old');

        try {
            // 不存在文件 → false 且不报错
            self::assertFalse($m->invoke($core, $dir . '/not-exist.phtml'));
            // 目录 → false 且目录不被删
            self::assertFalse($m->invoke($core, $dir));
            self::assertDirectoryExists($dir);

            // 软链 → false 且软链与目标都不被删
            $link = $dir . '/link.phtml';
            \symlink($real, $link);
            self::assertFalse($m->invoke($core, $link));
            self::assertFileExists($link);
            self::assertFileExists($real);
            \unlink($link);

            // 普通文件 → true 并删除
            self::assertTrue($m->invoke($core, $real));
            self::assertFileDoesNotExist($real);
        } finally {
            foreach (\glob($dir . '/*') ?: [] as $f) {
                @\unlink($f);
            }
            @\rmdir($dir);
        }
    }
}
