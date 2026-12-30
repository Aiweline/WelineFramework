<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Deploy;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Deploy\StaticPublicSurface;

/**
 * 3D 模型（glTF / GLB）与 WebAssembly 解码器在静态公共面各层的一致性与可服务性契约。
 */
final class Static3dModelSurfaceTest extends TestCase
{
    public function testGlbGltfWasmAreServableUnderCompiledTreesAndDevModulePaths(): void
    {
        foreach (['glb', 'gltf', 'wasm'] as $ext) {
            self::assertContains($ext, StaticPublicSurface::SERVABLE_EXTENSIONS);
            self::assertContains($ext, StaticPublicSurface::FAST_PATH_EXTENSIONS);
            self::assertTrue(StaticPublicSurface::isServableUrlPath("static/Weline/MroParts/models/scene.{$ext}"));
            self::assertTrue(StaticPublicSurface::isServableUrlPath("s/20261229/Weline/MroParts/models/scene.{$ext}"));
        }
        self::assertTrue(
            StaticPublicSurface::isServableFile('/nonpub/app/code/Weline/MroParts/view/statics/models/pump.glb')
        );
    }

    public function testWorkersAndNginxBinaryExtInclude3dTypesInSync(): void
    {
        $root = defined('BP') ? rtrim((string)BP, '/\\') : dirname(__DIR__, 7);
        foreach (['worker.php', 'worker_ssl.php'] as $worker) {
            $src = (string)file_get_contents($root . '/app/code/Weline/Server/bin/' . $worker);
            self::assertStringContainsString("'glb' => 'model/gltf-binary'", $src, $worker);
            self::assertStringContainsString("'gltf' => 'model/gltf+json'", $src, $worker);
            self::assertStringContainsString("'wasm' => 'application/wasm'", $src, $worker);
        }

        $writerSrc = (string)file_get_contents(
            $root . '/app/code/Weline/Server/Service/Edge/Nginx/ManagedNginxConfigWriter.php'
        );
        self::assertMatchesRegularExpression('/\$staticBinaryExt\s*=\s*\'[^\']*\|glb\|gltf\'/', $writerSrc);

        $policySrc = (string)file_get_contents(
            $root . '/app/code/Weline/Server/Security/WorkerPolicyKernel.php'
        );
        self::assertStringContainsString("'glb' => true", $policySrc);
        self::assertStringContainsString("'gltf' => true", $policySrc);
    }

    public function testStatic3dAssetsRemainExcludedForScriptsOnly(): void
    {
        self::assertFalse(StaticPublicSurface::isServableUrlPath('static/Weline/MroParts/models/build.py'));
        self::assertFalse(StaticPublicSurface::isServableUrlPath('static/Weline/MroParts/models/register.php'));
    }
}
