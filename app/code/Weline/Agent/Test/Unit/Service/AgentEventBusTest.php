<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\AgentEventBus;

class AgentEventBusTest extends TestCase
{
    protected function setUp(): void
    {
        AgentEventBus::reset();
    }

    public function testOnAndDispatch(): void
    {
        $hits = [];
        AgentEventBus::on('tool.after', function ($type, $payload) use (&$hits) {
            $hits[] = [$type, $payload['skill_code']];
        });
        AgentEventBus::dispatch('tool.after', ['skill_code' => 'filesystem.read'], []);
        AgentEventBus::dispatch('tool.error', ['skill_code' => 'x'], []);
        $this->assertCount(1, $hits);
        $this->assertSame('filesystem.read', $hits[0][1]);
    }

    public function testWildcardListener(): void
    {
        $types = [];
        AgentEventBus::on('*', function ($type) use (&$types) {
            $types[] = $type;
        });
        AgentEventBus::dispatch('turn.start', [], []);
        AgentEventBus::dispatch('llm.retry', [], []);
        $this->assertSame(['turn.start', 'llm.retry'], $types);
    }

    public function testBlockIntervention(): void
    {
        AgentEventBus::on('tool.before', fn() => ['block' => true, 'reason' => '门禁测试']);
        $r = AgentEventBus::dispatch('tool.before', ['skill_code' => 'shell.exec'], []);
        $this->assertTrue($r['blocked']);
        $this->assertSame('门禁测试', $r['reason']);
    }

    public function testPayloadRewrite(): void
    {
        AgentEventBus::on('tool.before', fn($t, $p) => ['payload' => ['arguments' => ['injected' => true]]]);
        $r = AgentEventBus::dispatch('tool.before', ['arguments' => ['a' => 1]], []);
        $this->assertSame(['injected' => true], $r['payload']['arguments']);
    }

    public function testListenerExceptionSwallowed(): void
    {
        AgentEventBus::on('turn.end', function () {
            throw new \RuntimeException('boom');
        });
        $r = AgentEventBus::dispatch('turn.end', ['x' => 1], []);
        $this->assertFalse($r['blocked']);
        $this->assertSame(1, $r['payload']['x']);
    }

    public function testUnsubscribe(): void
    {
        $hits = 0;
        $off = AgentEventBus::on('turn.start', function () use (&$hits) {
            $hits++;
        });
        AgentEventBus::dispatch('turn.start', [], []);
        $off();
        AgentEventBus::dispatch('turn.start', [], []);
        $this->assertSame(1, $hits);
    }

    public function testSseBridgeInvoked(): void
    {
        $bridged = [];
        AgentEventBus::dispatch('llm.retry', ['attempt' => 1], [
            'sse_bridge' => function ($type, $payload) use (&$bridged) {
                $bridged[] = [$type, $payload['attempt']];
            },
        ]);
        $this->assertSame([['llm.retry', 1]], $bridged);
    }
}
