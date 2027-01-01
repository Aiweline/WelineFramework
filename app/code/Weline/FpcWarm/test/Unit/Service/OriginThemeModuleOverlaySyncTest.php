<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmOriginThemeSourceSync;

final class OriginThemeModuleOverlaySyncTest extends TestCase
{
    public function testListOriginModuleThemePathsKeepsOnlyCanonicalThemeDirs(): void
    {
        $sync = new FpcWarmOriginThemeSourceSync(
            \sys_get_temp_dir(),
            static function (array $argv): array {
                self::assertSame('ssh', $argv[0] ?? '');

                return [
                    'exit' => 0,
                    'output' => "banner\n__ORIGIN_MODULE_THEME_PATHS__\napp/code/Weline/Product/view/theme\napp/code/Weline/Theme/view/theme\n",
                ];
            }
        );

        $listed = $sync->listOriginModuleThemePaths('origin', '/www/wwwroot/site');
        self::assertTrue($listed['ok']);
        self::assertSame(
            ['app/code/Weline/Product/view/theme', 'app/code/Weline/Theme/view/theme'],
            $listed['paths']
        );
    }

    public function testListOriginModuleThemePathsFailsClosedOnUnexpectedPath(): void
    {
        $sync = new FpcWarmOriginThemeSourceSync(
            \sys_get_temp_dir(),
            static fn (array $argv): array => [
                'exit' => 0,
                'output' => "__ORIGIN_MODULE_THEME_PATHS__\napp/code/Weline/Product/view/theme/../etc\n",
            ]
        );

        $listed = $sync->listOriginModuleThemePaths('origin', '/www/wwwroot/site');
        self::assertFalse($listed['ok']);
        self::assertStringContainsString('origin_theme_overlay_module_path_invalid', (string)($listed['reason'] ?? ''));
    }

    public function testSyncOriginModuleThemesRsyncsEachListedDir(): void
    {
        $overlay = \sys_get_temp_dir() . '/fpc-overlay-' . \bin2hex(\random_bytes(4));
        \mkdir($overlay, 0775, true);
        $seen = [];
        $sync = new FpcWarmOriginThemeSourceSync(
            \sys_get_temp_dir(),
            static function (array $argv) use (&$seen): array {
                $seen[] = $argv;
                if (($argv[0] ?? '') === 'ssh') {
                    return [
                        'exit' => 0,
                        'output' => "__ORIGIN_MODULE_THEME_PATHS__\napp/code/Weline/Product/view/theme\n",
                    ];
                }

                return ['exit' => 0, 'output' => ''];
            }
        );

        $synced = $sync->syncOriginModuleThemes('origin', '/www/wwwroot/site', $overlay);
        self::assertTrue($synced['ok']);
        self::assertCount(2, $seen);
        self::assertSame('rsync', $seen[1][0] ?? '');
        self::assertContains('-R', $seen[1]);
        self::assertContains('origin:/www/wwwroot/site/./app/code/Weline/Product/view/theme/', $seen[1]);
        self::assertContains($overlay . '/', $seen[1]);
        self::assertFileExists($overlay . '/.fpc-module-themes.json');
        self::assertSame(
            ['app/code/Weline/Product/view/theme'],
            \json_decode((string)\file_get_contents($overlay . '/.fpc-module-themes.json'), true)
        );

        $this->removeTree($overlay);
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($dir);
    }
}
