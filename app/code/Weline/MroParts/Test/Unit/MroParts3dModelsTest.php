<?php

declare(strict_types=1);

namespace Weline\MroParts\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Deploy\StaticPublicSurface;

/**
 * Blender 导出的 Draco 压缩 GLB 爆炸模型资产与页面接入契约测试（纯离线 PHP 校验，不依赖 Blender 运行）。
 */
final class MroParts3dModelsTest extends TestCase
{
    private function moduleRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string, array<string, mixed>> */
    private function manifestModels(): array
    {
        $file = $this->moduleRoot() . '/view/statics/models/manifest.json';
        self::assertFileExists($file);
        $data = json_decode((string)file_get_contents($file), true);
        self::assertIsArray($data['models'] ?? null);
        self::assertCount(11, $data['models'], '11 个设备系统组合应各有专属 Blender 3D 模型');
        return $data['models'];
    }

    /** @return array<string, mixed> */
    private function parseGlbJsonChunk(string $file): array
    {
        $bytes = (string)file_get_contents($file);
        self::assertSame('glTF', substr($bytes, 0, 4), basename($file) . ' 必须是合法 GLB 魔数');
        self::assertSame(2, unpack('V', substr($bytes, 4, 4))[1], '必须为 glTF 2.0 容器版本');
        $jsonLen = unpack('V', substr($bytes, 12, 4))[1];
        $json = json_decode(substr($bytes, 20, $jsonLen), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        return $json;
    }

    public function testAllModelsAreDracoCompressedAndBindExactOemAndExplodeMetadata(): void
    {
        $modelsDir = $this->moduleRoot() . '/view/statics/models';
        foreach ($this->manifestModels() as $key => $meta) {
            $glbPath = $modelsDir . '/' . $meta['file'];
            self::assertFileExists($glbPath, $key . ' 缺少 .glb 文件');
            self::assertLessThanOrEqual(600 * 1024, filesize($glbPath), $key . ' 压缩模型体积应控制在 600KB 内以保证首屏加载');
            self::assertSame((int)$meta['bytes'], filesize($glbPath), $key . ' manifest 记录的字节数应与实际一致');

            // 对应 WebP 海报兜底图存在且非空
            $webpPath = substr($glbPath, 0, -4) . '.webp';
            self::assertFileExists($webpPath, $key . ' 缺少 WebP 海报图');
            self::assertSame('RIFF', substr((string)file_get_contents($webpPath, false, null, 0, 4), 0, 4));

            $gltf = $this->parseGlbJsonChunk($glbPath);
            self::assertContains('KHR_draco_mesh_compression', $gltf['extensionsRequired'] ?? [], $key . ' 必须启用 Draco 网格压缩');
            self::assertNotEmpty($gltf['meshes'] ?? [], $key . ' 必须包含网格数据');

            $foundOems = [];
            $contextCount = 0;
            foreach ($gltf['nodes'] ?? [] as $node) {
                $ex = $node['extras'] ?? [];
                if (($ex['role'] ?? '') === 'context') {
                    $contextCount++;
                }
                if (($ex['role'] ?? '') === 'part') {
                    self::assertArrayHasKey('oem', $ex, 'part 节点必须携带 extras.oem');
                    self::assertArrayHasKey('label', $ex);
                    self::assertIsArray($ex['explode'] ?? null);
                    self::assertCount(3, $ex['explode'], 'explode 必须是三维向量');
                    $foundOems[] = (string)$ex['oem'];
                }
            }
            sort($foundOems);
            $expectedOems = $meta['oems'];
            sort($expectedOems);
            self::assertSame($expectedOems, array_values(array_unique($foundOems)), $key . ' 3D OEM 分组必须与 BOM 件号一一对应');
            self::assertSame((int)$meta['bom_count'], count($foundOems), $key . ' 每个 BOM 行应对应恰好一个顶层可点击零件组');
            self::assertGreaterThan(0, $contextCount, $key . ' 必须包含结构参考壳体/轴 context 分组');

            // 确认模型在框架静态公共面允许直出
            self::assertTrue(StaticPublicSurface::isServableUrlPath('static/Weline/MroParts/models/' . $meta['file']));
        }
    }

    public function testThreeJsDracoVendorAssetsAndViewerEntryExistAndTemplatesWireImportMap(): void
    {
        $statics = $this->moduleRoot() . '/view/statics';
        foreach ([
            'js/vendor/three/three.module.js',
            'js/vendor/three/addons/controls/OrbitControls.js',
            'js/vendor/three/addons/loaders/GLTFLoader.js',
            'js/vendor/three/addons/loaders/DRACOLoader.js',
            'js/vendor/three/addons/utils/BufferGeometryUtils.js',
            'js/vendor/three/addons/environments/RoomEnvironment.js',
            'js/vendor/draco/draco_decoder.wasm',
            'js/vendor/draco/draco_wasm_wrapper.js',
            'js/mro-exploded-3d.js',
        ] as $rel) {
            self::assertFileExists($statics . '/' . $rel);
            self::assertTrue(StaticPublicSurface::isServableUrlPath('static/Weline/MroParts/' . $rel), $rel . ' 必须可作为静态资源提供服务');
        }

        $viewerJs = (string)file_get_contents($statics . '/js/mro-exploded-3d.js');
        self::assertStringContainsString("from 'three'", $viewerJs);
        self::assertStringContainsString('DRACOLoader', $viewerJs);
        self::assertStringContainsString('GLTFLoader', $viewerJs);
        self::assertStringContainsString("setAttribute('data-part-number'", $viewerJs);

        foreach ([
            $this->moduleRoot() . '/view/templates/frontend/equipment-system.phtml',
            '/Users/weline/Project/Official/框架/app/design/Weline/mro/Weline_MroParts/templates/frontend/equipment-system.phtml',
        ] as $tpl) {
            if (!is_file($tpl)) {
                continue; // 主题目录若不在当前环境则跳过（模块默认模板必须存在）
            }
            $src = (string)file_get_contents($tpl);
            self::assertStringContainsString('data-mro-3d-viewer', $src);
            self::assertStringContainsString('type="importmap"', $src);
            self::assertStringContainsString('type="module"', $src);
            self::assertStringContainsString('data-mro-3d-slider', $src);
            self::assertStringContainsString('id="mro-bom-table"', $src, 'BOM 文本表必须保留供爬虫与无 JS 用户阅读');
        }
    }
}
