<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowRunner;

/**
 * FlowRunner 节点上下文（承上启下）单测：
 * - upstreamChain：祖先传递闭包 + direct 标记 + 拓扑序
 * - buildNodeInput：最高指示/上游交接链/本节点任务/输出契约四段式
 * - splitNodeOutput：交付物 vs 交接背景拆分
 */
final class FlowRunnerContextTest extends TestCase
{
    private function runner(): FlowRunner
    {
        return (new \ReflectionClass(FlowRunner::class))->newInstanceWithoutConstructor();
    }

    private function call(string $method, array $args): mixed
    {
        $m = new \ReflectionMethod(FlowRunner::class, $method);
        $m->setAccessible(true);
        return $m->invoke($this->runner(), ...$args);
    }

    public function testUpstreamChainCollectsTransitiveAncestorsInTopoOrder(): void
    {
        // 链 a→b→c：c 的祖先 = a(间接) + b(直接)
        $edges = [
            ['from_node_key' => 'a', 'to_node_key' => 'b'],
            ['from_node_key' => 'b', 'to_node_key' => 'c'],
        ];
        $order = ['a', 'b', 'c'];
        $outputs = ['a' => 'oa', 'b' => 'ob'];
        $chain = $this->call('upstreamChain', [$edges, 'c', $order, $outputs]);
        $this->assertSame(
            [['key' => 'a', 'direct' => false], ['key' => 'b', 'direct' => true]],
            $chain
        );

        // b 的祖先只有 a（直接）
        $chainB = $this->call('upstreamChain', [$edges, 'b', $order, $outputs]);
        $this->assertSame([['key' => 'a', 'direct' => true]], $chainB);

        // a 无上游
        $this->assertSame([], $this->call('upstreamChain', [$edges, 'a', $order, $outputs]));
    }

    public function testUpstreamChainDiamondAndSkipsNodesWithoutOutput(): void
    {
        // 菱形 a→b,a→c,b→d,c→d：d 的祖先 = a(间接) + b,c(直接)
        $edges = [
            ['from_node_key' => 'a', 'to_node_key' => 'b'],
            ['from_node_key' => 'a', 'to_node_key' => 'c'],
            ['from_node_key' => 'b', 'to_node_key' => 'd'],
            ['from_node_key' => 'c', 'to_node_key' => 'd'],
        ];
        $order = ['a', 'b', 'c', 'd'];
        // c 尚无输出 → 被跳过；a/b 有输出
        $outputs = ['a' => 'oa', 'b' => 'ob'];
        $chain = $this->call('upstreamChain', [$edges, 'd', $order, $outputs]);
        $this->assertSame(
            [['key' => 'a', 'direct' => false], ['key' => 'b', 'direct' => true]],
            $chain
        );
    }

    public function testSplitNodeOutputSeparatesHandoffBlock(): void
    {
        $output = "节点产出正文\n\n【交接背景】\n需求理解：xxx\n已完成工作：yyy\n关键结论：zzz\n遗留事项：无";
        $pkg = $this->call('splitNodeOutput', [$output]);
        $this->assertSame("节点产出正文", $pkg['deliverable']);
        $this->assertStringContainsString('需求理解：xxx', $pkg['handoff']);
        $this->assertStringStartsWith('【交接背景】', $pkg['handoff']);

        // markdown 标题写法兼容
        $md = "正文\n\n## 交接背景\n要点";
        $pkg2 = $this->call('splitNodeOutput', [$md]);
        $this->assertSame('正文', $pkg2['deliverable']);
        $this->assertStringContainsString('要点', $pkg2['handoff']);

        // 无交接块：deliverable=全文，handoff 空
        $pkg3 = $this->call('splitNodeOutput', ['纯产出没有交接']);
        $this->assertSame('纯产出没有交接', $pkg3['deliverable']);
        $this->assertSame('', $pkg3['handoff']);

        // 正文中途提及【交接背景】不误切：取最后一个独立成行的标记
        $tricky = "交付物：3 个标题 + 末尾【交接背景】块供下游。\n\n## 产出\n标题A\n\n【交接背景】\n需求理解：x";
        $pkg4 = $this->call('splitNodeOutput', [$tricky]);
        $this->assertStringContainsString('末尾【交接背景】块供下游', $pkg4['deliverable']);
        $this->assertStringContainsString('标题A', $pkg4['deliverable']);
        $this->assertStringNotContainsString('需求理解：x', $pkg4['deliverable']);
        $this->assertStringStartsWith('【交接背景】', $pkg4['handoff']);
        $this->assertStringContainsString('需求理解：x', $pkg4['handoff']);
    }

    public function testBuildNodeInputFourSections(): void
    {
        $chain = [
            ['key' => 'a', 'direct' => false],
            ['key' => 'b', 'direct' => true],
        ];
        $outputs = ['a' => 'out-a', 'b' => 'out-b'];
        $packages = [
            'a' => ['deliverable' => 'del-a', 'handoff' => 'hand-a', 'role_name' => '角色A', 'label' => '甲'],
            'b' => ['deliverable' => 'del-b', 'handoff' => 'hand-b', 'role_name' => '角色B', 'label' => '乙'],
        ];
        $node = ['node_key' => 'c', 'output_contract' => '输出 JSON'];
        $runCtx = [
            'position' => 3, 'total' => 3,
            'flow_name' => '测试流程', 'flow_desc' => '流程描述',
            'project_name' => '测试项目', 'node_key' => 'c',
        ];
        $input = $this->call('buildNodeInput', ['原始需求XYZ', $chain, $outputs, $packages, $node, $runCtx]);

        // 1. 最高指示开头且含总背景
        $this->assertStringStartsWith('【最高指示·总背景（不可修改）】', $input);
        $this->assertStringContainsString('项目：测试项目', $input);
        $this->assertStringContainsString('流程：测试流程 —— 流程描述', $input);
        $this->assertStringContainsString('原始需求XYZ', $input);

        // 2. 上游交接链：祖先按序、direct 标 ★、交接背景+产出物
        $this->assertStringContainsString('【上游交接链】', $input);
        $this->assertMatchesRegularExpression('/■ a(?! ★)/u', $input);
        $this->assertStringContainsString('■ b ★', $input);
        $this->assertStringContainsString('交接背景：hand-a', $input);
        $this->assertStringContainsString('产出物：del-b', $input);

        // 3. 本节点任务：位置 + 承上启下 + 交接输出义务
        $this->assertStringContainsString('【本节点任务】你是流程第 3/3 环（c）', $input);
        $this->assertStringContainsString('【交接背景】块', $input);

        // 4. 输出契约
        $this->assertStringContainsString('【输出契约】' . "\n" . '输出 JSON', $input);

        // 顺序断言：最高指示 在 上游交接链 之前
        $this->assertLessThan(
            strpos($input, '【上游交接链】'),
            strpos($input, '【最高指示·总背景')
        );
    }

    public function testBuildNodeInputFirstNodeHasNoUpstreamSection(): void
    {
        $node = ['node_key' => 'a'];
        $runCtx = ['position' => 1, 'total' => 1, 'node_key' => 'a'];
        $input = $this->call('buildNodeInput', ['需求', [], [], [], $node, $runCtx]);
        $this->assertStringNotContainsString('【上游交接链】', $input);
        $this->assertStringContainsString('【最高指示·总背景（不可修改）】', $input);
    }

    public function testBuildNodeInputInjectsMaterialContextBeforeTask(): void
    {
        $node = [
            'node_key' => 'a',
            'material_context' => "【资料·长安汉服运营SOP】（material_key=hanfu_ops_sop，位置=/tmp/sop.md，只读——禁止修改）\nSOP 正文\n【资料完】",
        ];
        $runCtx = ['position' => 1, 'total' => 1, 'node_key' => 'a'];
        $input = $this->call('buildNodeInput', ['需求', [], [], [], $node, $runCtx]);
        $this->assertStringContainsString('【节点资料·只读引用】', $input);
        $this->assertStringContainsString('material_key=hanfu_ops_sop', $input);
        $this->assertStringContainsString('只读——禁止修改', $input);
        $this->assertLessThan(
            strpos($input, '【本节点任务】'),
            strpos($input, '【节点资料·只读引用】')
        );
    }
}
