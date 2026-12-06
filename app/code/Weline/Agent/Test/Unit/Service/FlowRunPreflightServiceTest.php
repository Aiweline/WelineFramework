<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowRunPreflightService;

/**
 * 启动预检服务单测（REQ-启动智能化）
 *
 * 核心语义：
 *  - 无 requires_input 节点 → 永远 ready（空输入走默认）
 *  - 有需求节点 + 有效输入 → ready
 *  - 有需求节点 + 空/纯口令输入（开始/启动/run）→ ask（question 逐节点列全）
 *  - mergeInput：口令基输入被丢弃、逐节点答案分节、全空落默认
 */
class FlowRunPreflightServiceTest extends TestCase
{
    private FlowRunPreflightService $svc;

    protected function setUp(): void
    {
        $this->svc = new FlowRunPreflightService();
    }

    private function flow(array $nodes, string $status = 'active'): array
    {
        return [
            'flow_id' => 15,
            'name' => '测试流程',
            'status' => $status,
            'graph' => ['nodes' => $nodes, 'edges' => []],
        ];
    }

    private function node(string $key, int $requiresInput = 0, string $inputPrompt = ''): array
    {
        return [
            'node_key' => $key,
            'node_type' => 'role',
            'role_id' => 1,
            'label' => '节点' . $key,
            'requires_input' => $requiresInput,
            'input_prompt' => $inputPrompt,
        ];
    }

    public function testNoRequiresInputNodesAlwaysReady(): void
    {
        $r = $this->svc->evaluate($this->flow([$this->node('a'), $this->node('b')]), '');
        $this->assertSame('ready', $r['verdict']);
        $this->assertSame(FlowRunPreflightService::DEFAULT_INPUT, $r['effective_input']);
        $this->assertSame([], $r['nodes']);
    }

    public function testNoRequiresInputPassesUserInputThrough(): void
    {
        $r = $this->svc->evaluate($this->flow([$this->node('a')]), '做一支汉服视频');
        $this->assertSame('ready', $r['verdict']);
        $this->assertSame('做一支汉服视频', $r['effective_input']);
    }

    public function testRequiresInputWithEmptyInputAsks(): void
    {
        $r = $this->svc->evaluate($this->flow([
            $this->node('a', 1, '请提供商品链接'),
            $this->node('b'),
        ]), '');
        $this->assertSame('ask', $r['verdict']);
        $this->assertCount(1, $r['nodes']);
        $this->assertSame('a', $r['nodes'][0]['node_key']);
        $this->assertSame('请提供商品链接', $r['nodes'][0]['input_prompt']);
        $this->assertStringContainsString('节点「节点a」', $r['question']);
        $this->assertStringContainsString('请提供商品链接', $r['question']);
        $this->assertStringContainsString('直接运行', $r['question']);
    }

    public function testRequiresInputWithTrivialStartCommandAsks(): void
    {
        foreach (['开始', '开始吧', '启动', 'run', 'start', 'go', '运行流程', '好'] as $trivial) {
            if (!$this->svc->isTrivialInput($trivial)) {
                // 运行流程/好 不一定在口令表内，逐个验证核心口令即可
                continue;
            }
            $r = $this->svc->evaluate($this->flow([$this->node('a', 1, '要什么')]), $trivial);
            $this->assertSame('ask', $r['verdict'], "口令「{$trivial}」应触发 ask");
        }
    }

    public function testRequiresInputWithRealInputReady(): void
    {
        $r = $this->svc->evaluate($this->flow([$this->node('a', 1, '要什么')]), '给这款汉服做视频：https://example.com/p/1');
        $this->assertSame('ready', $r['verdict']);
        $this->assertStringContainsString('汉服', $r['effective_input']);
    }

    public function testTrivialInputDetection(): void
    {
        $this->assertTrue($this->svc->isTrivialInput(''));
        $this->assertTrue($this->svc->isTrivialInput('开始'));
        $this->assertTrue($this->svc->isTrivialInput('开始吧！'));
        $this->assertTrue($this->svc->isTrivialInput('  启动  '));
        $this->assertTrue($this->svc->isTrivialInput('run'));
        $this->assertTrue($this->svc->isTrivialInput('GO'));
        $this->assertFalse($this->svc->isTrivialInput('给这款汉服做视频'));
        $this->assertFalse($this->svc->isTrivialInput('开始做汉服视频')); // 含业务信息的长句不是纯口令
    }

    public function testQuestionFallbackWithoutInputPrompt(): void
    {
        $r = $this->svc->evaluate($this->flow([$this->node('a', 1, '')]), '');
        $this->assertSame('ask', $r['verdict']);
        $this->assertStringContainsString('业务信息', $r['question']);
    }

    public function testMultipleNodesAllListed(): void
    {
        $r = $this->svc->evaluate($this->flow([
            $this->node('a', 1, '链接'),
            $this->node('b', 1, '风格'),
            $this->node('c'),
        ]), '');
        $this->assertSame('ask', $r['verdict']);
        $this->assertCount(2, $r['nodes']);
        $this->assertStringContainsString('1.', $r['question']);
        $this->assertStringContainsString('2.', $r['question']);
    }

    public function testMergeInputDropsTrivialBase(): void
    {
        $nodes = [
            ['node_key' => 'a', 'label' => '制作', 'input_prompt' => '链接'],
        ];
        $merged = $this->svc->mergeInput('开始', $nodes, ['a' => 'https://x.com/p1']);
        $this->assertStringNotContainsString('开始', $merged);
        $this->assertStringContainsString('https://x.com/p1', $merged);
        $this->assertStringContainsString('【节点「制作」所需信息】', $merged);
    }

    public function testMergeInputKeepsRealBase(): void
    {
        $nodes = [['node_key' => 'a', 'label' => '制作', 'input_prompt' => '']];
        $merged = $this->svc->mergeInput('做汉服视频', $nodes, ['a' => '风格要唐制']);
        $this->assertStringContainsString('做汉服视频', $merged);
        $this->assertStringContainsString('风格要唐制', $merged);
    }

    public function testMergeInputFreeTextAppended(): void
    {
        $nodes = [['node_key' => 'a', 'label' => '制作', 'input_prompt' => '']];
        $merged = $this->svc->mergeInput('', $nodes, ['_free' => '都要竖屏']);
        $this->assertStringContainsString('都要竖屏', $merged);
    }

    public function testMergeInputAllEmptyFallsToDefault(): void
    {
        $nodes = [['node_key' => 'a', 'label' => '制作', 'input_prompt' => '']];
        $merged = $this->svc->mergeInput('', $nodes, ['a' => '', '_free' => '']);
        $this->assertSame(FlowRunPreflightService::DEFAULT_INPUT, $merged);
    }
}
