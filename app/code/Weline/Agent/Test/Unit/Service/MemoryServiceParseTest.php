<?php
declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\MemoryService;

/**
 * BUG-189：知识图谱半边链修复后提取结果解析契约的回归用例。
 * parseExtractionResult 是私有方法——反射直测，聚焦三种模型输出形态的归一化。
 */
class MemoryServiceParseTest extends TestCase
{
    private function invokeParse(string $raw): array
    {
        $service = (new \ReflectionClass(MemoryService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(MemoryService::class, 'parseExtractionResult');
        return $method->invoke($service, $raw);
    }

    public function testObjectContractWithRelations(): void
    {
        $raw = '前言噪音 {"memories":[{"type":"fact","key":"project_name","value":"Weline","importance":0.8}],"relations":[{"source_key":"a","target_key":"b","relation_type":"uses","weight":0.6}]} 后缀';
        $parsed = $this->invokeParse($raw);
        self::assertCount(1, $parsed['memories']);
        self::assertCount(1, $parsed['relations']);
        self::assertSame('uses', $parsed['relations'][0]['relation_type']);
    }

    public function testLegacyBareArrayStillYieldsMemories(): void
    {
        $raw = '[{"type":"preference","key":"language","value":"中文","importance":0.7}]';
        $parsed = $this->invokeParse($raw);
        self::assertCount(1, $parsed['memories']);
        self::assertSame([], $parsed['relations']);
        self::assertSame('language', $parsed['memories'][0]['key']);
    }

    public function testObjectWithEmptyCollections(): void
    {
        $parsed = $this->invokeParse('{"memories": [], "relations": []}');
        self::assertSame([], $parsed['memories']);
        self::assertSame([], $parsed['relations']);
    }

    public function testGarbageReturnsEmptyBoth(): void
    {
        $parsed = $this->invokeParse('模型自由发挥的非 JSON 文本');
        self::assertSame([], $parsed['memories']);
        self::assertSame([], $parsed['relations']);
    }

    public function testObjectWithoutMemoriesKeyFallsToArrayOrEmpty(): void
    {
        // 对象无 memories 键且无数组——双空，不得误吞
        $parsed = $this->invokeParse('{"foo": 1}');
        self::assertSame([], $parsed['memories']);
        self::assertSame([], $parsed['relations']);
    }

    public function testRelationsMalformedShapeIsArrayRegardless(): void
    {
        // relations 非数组（字符串）时归一为空数组而非类型错误
        $parsed = $this->invokeParse('{"memories":[{"type":"fact","key":"k","value":"v"}],"relations":"oops"}');
        self::assertCount(1, $parsed['memories']);
        self::assertSame([], $parsed['relations']);
    }

    /**
     * BUG-244：max_tokens 截断的输出外层 JSON 永不闭合——完整对象必须逐条打捞。
     * 实证标本：sess2690 杨梅回合 result_len=754 多记忆输出 memories_parsed=0 全丢。
     */
    public function testTruncatedOutputSalvagesCompleteObjects(): void
    {
        // 两条完整记忆 + 一条截断记忆（value 写到一半断掉）
        $raw = "{\n  \"memories\": [\n"
            . "    {\"type\": \"preference\", \"key\": \"favorite_tea\", \"value\": \"用户最喜欢的茶是正山小种\", \"importance\": 0.9},\n"
            . "    {\"type\": \"preference\", \"key\": \"favorite_fruit\", \"value\": \"用户最喜欢的水果是杨梅，尤其是荸荠种\", \"importance\": 0.85},\n"
            . "    {\"type\": \"fact\", \"key\": \"truncated_key\", \"value\": \"这条写到一半被截断";
        $parsed = $this->invokeParse($raw);
        self::assertSame('salvage', $parsed['parse_mode']);
        self::assertCount(2, $parsed['memories']);
        self::assertSame('favorite_tea', $parsed['memories'][0]['key']);
        self::assertSame('favorite_fruit', $parsed['memories'][1]['key']);
        // 截断的不完整对象不得入库（半截 value 是谎言材料）
        $keys = array_column($parsed['memories'], 'key');
        self::assertNotContains('truncated_key', $keys);
        // 打捞路径不产 relations（悬空引用比漏建更毒）
        self::assertSame([], $parsed['relations']);
    }

    public function testCompleteContractPathNotHijackedBySalvage(): void
    {
        // 完整契约输出走 contract 路径而非被拆散打捞
        $raw = '{"memories":[{"type":"fact","key":"k","value":"v"}],"relations":[{"source_key":"a","target_key":"b","relation_type":"uses"}]}';
        $parsed = $this->invokeParse($raw);
        self::assertSame('contract', $parsed['parse_mode']);
        self::assertCount(1, $parsed['memories']);
        self::assertCount(1, $parsed['relations']);
    }

    public function testSalvageDeduplicatesNestedMatches(): void
    {
        // 嵌套对象重复捕获的去重：外层畸形内层合法时同一对象不得入库两次
        $raw = '噪音 {"outer": 坏 {"type": "fact", "key": "solo", "value": "唯一事实", "importance": 0.5} 烂尾';
        $parsed = $this->invokeParse($raw);
        $soloCount = count(array_filter($parsed['memories'], fn($m) => ($m['key'] ?? '') === 'solo'));
        self::assertSame(1, $soloCount);
    }
}
