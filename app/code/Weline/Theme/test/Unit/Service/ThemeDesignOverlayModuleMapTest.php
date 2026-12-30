<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeDesignOverlay;

/**
 * 覆盖 ThemeDesignOverlay 的模块 view/theme 映射方法（与 ThemePathResolver 调用契约对齐）。
 */
final class ThemeDesignOverlayModuleMapTest extends TestCase
{
    private string $root = '';
    private string $previous = '';

    protected function setUp(): void
    {
        $this->previous = (string)(getenv(ThemeDesignOverlay::ENV) ?: '');
        $this->root = sys_get_temp_dir() . '/weline-tdo-mod-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/app/code/Weline/Product/view/theme/frontend', 0777, true);
        file_put_contents($this->root . '/app/code/Weline/Product/view/theme/frontend/demo.phtml', 'overlay-demo');
        putenv(ThemeDesignOverlay::ENV . '=' . $this->root);
    }

    protected function tearDown(): void
    {
        putenv(ThemeDesignOverlay::ENV . '=' . $this->previous);
        $this->removeDir($this->root);
    }

    public function testOwnershipAndMappingFollowOriginMirrorLayout(): void
    {
        $localThemeFile = '/srv/local/app/code/Weline/Product/view/theme/frontend/demo.phtml';
        $localMissingFile = '/srv/local/app/code/Weline/Product/view/theme/frontend/missing.phtml';
        $localTemplateFile = '/srv/local/app/code/Weline/Product/view/templates/frontend/demo.phtml';

        self::assertTrue(ThemeDesignOverlay::overlayOwnsModuleTheme($localThemeFile));
        self::assertFalse(ThemeDesignOverlay::overlayOwnsModuleTheme($localTemplateFile));

        self::assertSame(
            $this->root . '/app/code/Weline/Product/view/theme/frontend/demo.phtml',
            ThemeDesignOverlay::mapAppCodePath($localThemeFile)
        );
        // 拥有 view/theme 目录但具体文件未同步时返回空串，由调用方回退本地模块文件
        self::assertSame('', ThemeDesignOverlay::mapAppCodePath($localMissingFile));
        self::assertSame('', ThemeDesignOverlay::overlayAppCodePath($localMissingFile));
        self::assertSame('', ThemeDesignOverlay::mapAppCodePath($this->root . '/app/code/Weline/Product/view/theme/frontend/demo.phtml'));
    }

    public function testNoOverlayEnvIsPureNoop(): void
    {
        putenv(ThemeDesignOverlay::ENV);
        self::assertFalse(ThemeDesignOverlay::overlayOwnsModuleTheme('/srv/local/app/code/Weline/Product/view/theme/frontend/demo.phtml'));
        self::assertSame('', ThemeDesignOverlay::mapAppCodePath('/srv/local/app/code/Weline/Product/view/theme/frontend/demo.phtml'));
        self::assertSame('', ThemeDesignOverlay::overlayAppCodePath('/srv/local/app/code/Weline/Product/view/theme/frontend/demo.phtml'));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
