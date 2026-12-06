<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\AgentEngine;

/**
 * BUG-143 工具载荷落盘外溢：超阈值 → 预览+指针信封（workspace 可用时全文落盘）；
 * 小载荷原样；无 workspace 硬截断信封。
 * spillLargePayload 是 private——经反射直测契约（纯函数型，无引擎依赖）。
 */
class SpillLargePayloadTest extends TestCase
{
    private \ReflectionMethod $method;
    private object $engine;

    protected function setUp(): void
    {
        // 不经构造函数：spillLargePayload 只依赖 turnOpts 与文件系统，无成员状态
        $ref = new \ReflectionClass(AgentEngine::class);
        $this->engine = $ref->newInstanceWithoutConstructor();
        $this->method = $ref->getMethod('spillLargePayload');
        $this->method->setAccessible(true);
    }

    private function spill(string $payload, array $turnOpts = []): string
    {
        return (string)$this->method->invoke(
            $this->engine, $payload, 'tc_test_1', 'shell.execute', 'result', $turnOpts
        );
    }

    public function testSmallPayloadPassesThrough(): void
    {
        $small = json_encode(['ok' => true, 'data' => 'short']);
        $this->assertSame($small, $this->spill((string)$small));
    }

    public function testBoundaryPayloadPassesThrough(): void
    {
        $exact = str_repeat('a', 4096);
        $this->assertSame($exact, $this->spill($exact));
    }

    public function testLargePayloadBecomesEnvelopeWithoutWorkspace(): void
    {
        $large = str_repeat('x', 20000);
        $out = $this->spill($large); // 无 workspace
        $env = json_decode($out, true);
        $this->assertIsArray($env);
        $this->assertTrue($env['__spilled'] ?? false);
        $this->assertSame(20000, $env['original_bytes'] ?? 0);
        $this->assertArrayNotHasKey('artifact', $env);
        $this->assertStringContainsString('截断', (string)($env['note'] ?? ''));
        $this->assertLessThan(20000, strlen($out));
        // 预览不切碎 UTF-8（ASCII 场景长度=预览上限）
        $this->assertSame(2400, strlen((string)($env['preview'] ?? '')));
    }

    public function testLargePayloadSpillsToArtifactWithWorkspace(): void
    {
        $root = sys_get_temp_dir() . '/spill_ws_' . uniqid();
        mkdir($root, 0775, true);
        try {
            $large = str_repeat('y', 30000);
            $out = $this->spill($large, ['workspace' => ['root' => $root, 'sandbox' => true]]);
            $env = json_decode($out, true);
            $this->assertIsArray($env);
            $this->assertTrue($env['__spilled'] ?? false);
            $artifact = (string)($env['artifact'] ?? '');
            $this->assertNotSame('', $artifact);
            $this->assertFileExists($artifact);
            $this->assertSame($large, (string)file_get_contents($artifact));
            $this->assertStringContainsString('filesystem.read', (string)($env['note'] ?? ''));
        } finally {
            // 清理测试工件
            foreach ((array)glob($root . '/artifacts/spill/*') as $f) {
                @unlink((string)$f);
            }
            @rmdir($root . '/artifacts/spill');
            @rmdir($root . '/artifacts');
            @rmdir($root);
        }
    }

    public function testUtf8PreviewNotBroken(): void
    {
        // 全中文 3000 字（每字 3 字节=9000 字节，超阈值）：预览 2400 字节边界
        // 不能切碎多字节字符（mb_strcut 契约，BUG-26 同族教训）
        $large = str_repeat('汉', 3000);
        $out = $this->spill($large);
        $env = json_decode($out, true);
        $this->assertIsArray($env);
        $preview = (string)($env['preview'] ?? '');
        $this->assertTrue(mb_check_encoding($preview, 'UTF-8'));
        // json_decode 成功即证明信封合法 UTF-8（碎字符会致整个 json_encode false）
        $this->assertNotEmpty($preview);
    }
}
