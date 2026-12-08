<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Setup;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\OpcFlowTemplateYamlParser;
use Weline\Agent\Setup\FlowTemplateSeeder;

final class FlowTemplateSeederTest extends TestCase
{
    private const OPC_DIR = 'app/code/Weline/Ai/doc/ai/skills/weline-opc/references/flow-templates';

    /** 向上定位框架根（含 composer.json 与 OPC 模板目录的目录），不依赖固定层数 */
    private function rootDir(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 10; $i++) {
            if (is_file($dir . '/composer.json') && is_dir($dir . '/' . self::OPC_DIR)) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        // 兜底：从测试目录向上 7 层（.../Agent/test/Unit/Setup → 框架根）
        return dirname(__DIR__, 7);
    }

    private function tplPath(string $id): string
    {
        return $this->rootDir() . '/' . self::OPC_DIR . '/' . $id . '.tpl.yaml';
    }

    public function testSeederClassExists(): void
    {
        $this->assertTrue(class_exists(FlowTemplateSeeder::class));
        $this->assertTrue(method_exists(new FlowTemplateSeeder(), 'ensure'));
    }

    public function testOpcTemplateFilesExist(): void
    {
        foreach (['marketing-cycle', 'site-daily-ops', 'weekly-ops', 'project-run-through', 'product-analysis', 'sentiment-watch', '_base'] as $id) {
            $this->assertFileExists($this->tplPath($id), "OPC 模板文件不存在: {$id}");
        }
    }

    /**
     * 真实 OPC 模板经 seeder 转换后结构正确（角色/参数/applies_when 不再被正则截断）。
     */
    public function testConversionOfRealTemplateIsStructured(): void
    {
        $path = $this->tplPath('marketing-cycle');
        if (!is_file($path)) {
            $this->markTestSkipped('OPC 模板未安装');
        }

        $seeder = new FlowTemplateSeeder();
        $conv = new \ReflectionMethod($seeder, 'convertOpcTemplate');
        $conv->setAccessible(true);

        $tpl = (new OpcFlowTemplateYamlParser())->parse((string) file_get_contents($path));
        $json = $conv->invoke($seeder, $tpl, 'marketing-cycle');

        $this->assertIsArray($json);
        foreach (['nodes', 'edges', 'roles', 'params', 'vars', 'applies_when', 'produces', 'override_points', 'requires_gaps'] as $k) {
            $this->assertArrayHasKey($k, $json);
        }

        // 角色是结构化数组，不是 "id": "{id: R_x, ...}" 字符串
        $this->assertNotEmpty($json['roles']);
        $this->assertSame('R_growth_planner', $json['roles'][0]['code']);
        $this->assertSame('R_growth_planner', $json['roles'][0]['inherits_role']);

        // slot_set 参数是数组，不是被逗号截断的 "[traffic"
        $this->assertSame(['traffic', 'capture', 'convert'], $json['params']['slot_set']);
        $this->assertSame(90, $json['params']['horizon_days']);
        $this->assertSame('simulate', $json['params']['mode']);

        // applies_when.business_type 干净字符串数组（无行尾注释）
        $this->assertContains('dtc-ecommerce', $json['applies_when']['business_type']);
        $this->assertStringNotContainsString('#', implode('|', $json['applies_when']['intent']));

        // 节点来自 workflows（≥1），edges 串行连接
        $this->assertGreaterThanOrEqual(1, count($json['nodes']));
        $this->assertSame(count($json['nodes']) - 1, count($json['edges']));
    }

    public function testResolvedRootPathPointsToRealFile(): void
    {
        $seeder = new FlowTemplateSeeder();
        $m = new \ReflectionMethod($seeder, 'resolveYamlPath');
        $m->setAccessible(true);
        $p = $m->invoke($seeder, 'marketing-cycle.tpl.yaml');
        if ($p === null) {
            $this->markTestSkipped('OPC 模板未安装');
        }
        $this->assertFileExists($p);
        $this->assertStringEndsWith('marketing-cycle.tpl.yaml', $p);
    }
}
