<?php

declare(strict_types=1);

namespace Weline\Ai\Test\Unit\Service\Provider;

use PHPUnit\Framework\TestCase;

/**
 * BUG-238（2026-12-01 R127）契约测试：Anthropic 消息转换必须合并连续同角色。
 *
 * 病灶：convertMessagesForAnthropic 直通输出——Anthropic API 要求 user/assistant
 * 严格交替，两条上游路径制造连续同角色：
 * ①并行工具调用 → 连续 user(tool_result)×N（先于 BUG-238 存在，Anthropic 链对
 *   并行工具形态从来不可用）；
 * ②BUG-236/237 volatile 参考块(user) 紧邻当前问题(user)。
 *
 * 测试方式：mergeConsecutiveSameRole/contentToBlocks 是 private static——
 * 经反射直调契约方法（纯函数无副作用，比端到端 HTTP mock 更贴近病灶层）。
 */
final class AnthropicConsecutiveMergeTest extends TestCase
{
    private static function callMerge(array $messages): array
    {
        $rm = new \ReflectionMethod(
            \Weline\Ai\Service\Provider\AnthropicProvider::class,
            'mergeConsecutiveSameRole'
        );
        $rm->setAccessible(true);
        return $rm->invoke(null, $messages);
    }

    public function testConsecutiveStringUsersMergedWithBlankLine(): void
    {
        // BUG-236/237 volatile+question 形态
        $out = self::callMerge([
            ['role' => 'user', 'content' => '【参考信息】MEM'],
            ['role' => 'user', 'content' => '当前问题'],
        ]);
        $this->assertCount(1, $out);
        $this->assertSame('user', $out[0]['role']);
        // 纯字符串对纯字符串直接拼接（缓存指纹友好，不引入块包装）
        $this->assertSame("【参考信息】MEM\n\n当前问题", $out[0]['content']);
    }

    public function testParallelToolResultsMergedAsBlocks(): void
    {
        // 并行工具调用形态：连续 user(tool_result)×2
        $out = self::callMerge([
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 't1', 'name' => 'a', 'input' => []],
                ['type' => 'tool_use', 'id' => 't2', 'name' => 'b', 'input' => []],
            ]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => 'r1']]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't2', 'content' => 'r2']]],
        ]);
        $this->assertCount(2, $out);
        $this->assertSame('user', $out[1]['role']);
        $this->assertCount(2, $out[1]['content'], '两个 tool_result 块并入同一条 user');
        $this->assertSame('t1', $out[1]['content'][0]['tool_use_id']);
        $this->assertSame('t2', $out[1]['content'][1]['tool_use_id']);
    }

    public function testAlternatingSequenceUntouched(): void
    {
        $seq = [
            ['role' => 'user', 'content' => 'q1'],
            ['role' => 'assistant', 'content' => 'a1'],
            ['role' => 'user', 'content' => 'q2'],
        ];
        $out = self::callMerge($seq);
        $this->assertCount(3, $out, '已交替序列不得被改动');
        $this->assertSame('q1', $out[0]['content']);
    }

    public function testMixedStringAndBlockContent(): void
    {
        // 混合：前条字符串 + 后条 tool_result 块——归一为块数组拼接
        $out = self::callMerge([
            ['role' => 'user', 'content' => '文字部分'],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'x', 'content' => 'r']]],
        ]);
        $this->assertCount(1, $out);
        $this->assertIsArray($out[0]['content']);
        $this->assertSame('text', $out[0]['content'][0]['type']);
        $this->assertSame('文字部分', $out[0]['content'][0]['text']);
        $this->assertSame('tool_result', $out[0]['content'][1]['type']);
    }

    public function testTripleConsecutiveCollapsed(): void
    {
        $out = self::callMerge([
            ['role' => 'user', 'content' => 'a'],
            ['role' => 'user', 'content' => 'b'],
            ['role' => 'user', 'content' => 'c'],
        ]);
        $this->assertCount(1, $out);
        $this->assertSame("a\n\nb\n\nc", $out[0]['content'], '三连连续递归坍缩为一条');
    }
}
