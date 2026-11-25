<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\FlowLintService;

final class FlowLintServiceTest extends TestCase
{
    private FlowLintService $lint;

    protected function setUp(): void
    {
        $this->lint = new FlowLintService();
    }

    public function testValidChainHasNoErrors(): void
    {
        $graph = [
            'nodes' => [
                ['node_key' => 'a', 'node_type' => 'role', 'role_id' => 1],
                ['node_key' => 'b', 'node_type' => 'role', 'role_id' => 2],
            ],
            'edges' => [['from_node_key' => 'a', 'to_node_key' => 'b']],
        ];
        $issues = $this->lint->structuralLint($graph);
        $this->assertSame([], array_values(array_filter($issues, static fn($i) => $i['level'] === 'error')));
    }

    public function testMissingRoleAndDanglingEdgeAreErrors(): void
    {
        $graph = [
            'nodes' => [
                ['node_key' => 'a', 'node_type' => 'role', 'role_id' => 0],
                ['node_key' => 'b', 'node_type' => 'flow', 'flow_id' => 0],
            ],
            'edges' => [
                ['from_node_key' => 'a', 'to_node_key' => 'ghost'],
            ],
        ];
        $issues = $this->lint->structuralLint($graph);
        $messages = array_column($issues, 'message');
        $this->assertContains('角色节点未选择角色', $messages);
        $this->assertContains('子流程节点未选择流程', $messages);
        $this->assertContains('连线指向不存在的节点', $messages);
    }

    public function testBackEdgeIsWarning(): void
    {
        // b 排在 a 之后，但边是 b→a：a 执行时拿不到 b 的输出
        $graph = [
            'nodes' => [
                ['node_key' => 'a', 'node_type' => 'role', 'role_id' => 1],
                ['node_key' => 'b', 'node_type' => 'role', 'role_id' => 2],
            ],
            'edges' => [['from_node_key' => 'b', 'to_node_key' => 'a']],
        ];
        $issues = $this->lint->structuralLint($graph);
        $backEdges = array_filter($issues, static fn($i) => str_contains((string)$i['message'], '回边'));
        $this->assertNotEmpty($backEdges);
        $this->assertSame('warning', array_values($backEdges)[0]['level']);
    }

    public function testIsolatedNodeWarnsOnlyWhenMultipleNodes(): void
    {
        $graph = [
            'nodes' => [
                ['node_key' => 'a', 'node_type' => 'role', 'role_id' => 1],
                ['node_key' => 'lonely', 'node_type' => 'role', 'role_id' => 2],
            ],
            'edges' => [],
        ];
        $issues = $this->lint->structuralLint($graph);
        $this->assertNotEmpty(array_filter($issues, static fn($i) => str_contains((string)$i['message'], '孤立节点')));

        // 单节点流程不算孤立
        $single = ['nodes' => $graph['nodes'][0] ? [$graph['nodes'][0]] : [], 'edges' => []];
        $this->assertSame([], $this->lint->structuralLint($single));
    }
}
