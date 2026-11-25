<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\ContextCompactionService;
use Weline\Agent\Service\ModelContextService;

class ContextCompactionServiceTest extends TestCase
{
    private ContextCompactionService $svc;

    protected function setUp(): void
    {
        $this->svc = new ContextCompactionService(null, new ModelContextService());
    }

    private function msgs(array $roles): array
    {
        return array_map(static fn($r) => ['role' => $r, 'content' => str_repeat('测试内容', 20)], $roles);
    }

    public function testNeedsCompactionBelowMinMessages(): void
    {
        $this->assertFalse($this->svc->needsCompaction($this->msgs(array_fill(0, 5, 'user')), 'deepseek'));
    }

    public function testNeedsCompactionSmallContent(): void
    {
        // 12 条小消息远低于 128k×0.6 —— 不压缩
        $this->assertFalse($this->svc->needsCompaction($this->msgs(array_fill(0, 12, 'user')), 'deepseek'));
    }

    public function testNeedsCompactionBigContent(): void
    {
        // 构造超阈值：deepseek 128k×0.6=76800 tokens；CJK 1 token/字 → 需 >76800 字
        $big = [];
        for ($i = 0; $i < 15; $i++) {
            $big[] = ['role' => 'user', 'content' => str_repeat('字', 6000)];
        }
        $this->assertTrue($this->svc->needsCompaction($big, 'deepseek'));
    }

    public function testSafeCutPointAvoidsToolChain(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'a'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 't1']]],
            ['role' => 'tool', 'content' => 'r1', 'tool_call_id' => 't1'],
            ['role' => 'assistant', 'content' => 'done'],
            ['role' => 'user', 'content' => 'b'],
        ];
        // candidate=1 落在带 tool_calls 的 assistant——必须向后滑到 role=assistant 无工具（index 3）
        $cut = $this->svc->safeCutPoint($history, 1);
        $this->assertSame(3, $cut);
    }

    public function testSafeCutPointAcceptsUserBoundary(): void
    {
        $history = $this->msgs(['user', 'assistant', 'user', 'assistant']);
        $this->assertSame(2, $this->svc->safeCutPoint($history, 2));
    }

    public function testSafeCutPointClamped(): void
    {
        $history = $this->msgs(['user', 'user', 'user']);
        // candidate 超界钳到 n-1；user 边界 ok
        $this->assertSame(2, $this->svc->safeCutPoint($history, 99));
    }
}
