<?php

declare(strict_types=1);

namespace Weline\Ai\Test\Unit\Service\Provider;

use PHPUnit\Framework\TestCase;
use Weline\Ai\Service\Provider\OpenAiProvider;

/**
 * OpenAI function name 只允许 ^[a-zA-Z0-9_-]{1,64}$。
 * 技能码带点号命名空间（flow.canvas / filesystem.read）直接上 wire 会被
 * 网关/上游静默丢弃，模型表现为"没有该工具"。encode/decode 必须可逆无歧义。
 */
final class OpenAiProviderToolNameEncodingTest extends TestCase
{
    private static function invokePrivate(OpenAiProvider $provider, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(OpenAiProvider::class, $method);
        return $m->invokeArgs($provider, $args);
    }

    public function testEncodeProducesWireSafeNames(): void
    {
        $p = new OpenAiProvider();
        foreach (['flow.canvas', 'filesystem.read', 'database.query', 'browser.ego', 'shell.execute', 'read_doc_file', 'a.b.c.d'] as $code) {
            $wire = self::invokePrivate($p, 'encodeToolName', $code);
            self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $wire, "wire name for {$code}");
        }
    }

    public function testEncodeDecodeRoundTrip(): void
    {
        $p = new OpenAiProvider();
        $cases = ['flow.canvas', 'filesystem.read', 'database.query', 'http.request', 'a.b.c.d', 'plain_name', 'a-b_c.d'];
        foreach ($cases as $code) {
            $wire = self::invokePrivate($p, 'encodeToolName', $code);
            $back = self::invokePrivate($p, 'decodeToolName', $wire);
            self::assertSame($code, $back, "round-trip {$code} via {$wire}");
        }
    }

    public function testUnderscoreEscapeIsUnambiguous(): void
    {
        $p = new OpenAiProvider();
        // 原名自带 _x2e_ 字面量时，编码后的 _ 必须先转义，解码不得误还原成点号
        $wire = self::invokePrivate($p, 'encodeToolName', 'a_x2e_b');
        self::assertSame('a_x2e_b', self::invokePrivate($p, 'decodeToolName', $wire));
        // 而真正的点号编码形态不同
        $wireDot = self::invokePrivate($p, 'encodeToolName', 'a.b');
        self::assertNotSame($wire, $wireDot);
        self::assertSame('a.b', self::invokePrivate($p, 'decodeToolName', $wireDot));
    }

    public function testConvertToolsEncodesAndExtractDecodes(): void
    {
        $p = new OpenAiProvider();
        $tools = self::invokePrivate($p, 'convertToolsToOpenAiFormat', [
            ['name' => 'flow.canvas', 'description' => 'd', 'parameters' => ['type' => 'object']],
        ]);
        self::assertSame('function', $tools[0]['type']);
        $wireName = $tools[0]['function']['name'];
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $wireName);
        self::assertStringNotContainsString('.', $wireName);

        // 模拟 provider 响应：tool_calls 回传 wire 名
        $response = [
            'choices' => [[
                'message' => [
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => $wireName, 'arguments' => '{"action":"overview"}'],
                    ]],
                ],
            ]],
        ];
        $calls = self::invokePrivate($p, 'extractToolCalls', $response);
        self::assertCount(1, $calls);
        self::assertSame('flow.canvas', $calls[0]['name']);
        self::assertSame('call_1', $calls[0]['id']);
        self::assertSame(['action' => 'overview'], $calls[0]['arguments']);
    }
}
