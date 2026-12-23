<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\CockpitService;

/**
 * 驾驶舱聚合服务的纯逻辑契约（不触库）：
 * 摘录压缩、调度归属解析、产物摘要拼装。
 * 数据集成由 dev 探针 + 浏览器真机验收覆盖（doc/验收台账.md）。
 */
final class CockpitServiceTest extends TestCase
{
    private function service(): CockpitService
    {
        return (new \ReflectionClass(CockpitService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $ref = new \ReflectionMethod(CockpitService::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke($this->service(), ...$args);
    }

    public function testExcerptCollapsesWhitespaceAndTruncates(): void
    {
        $this->assertSame('a b c', $this->invoke('excerpt', "  a\n\n b\t c  ", 20));
        $long = str_repeat('汉', 30);
        $cut = $this->invoke('excerpt', $long, 10);
        $this->assertSame(str_repeat('汉', 10) . '…', $cut);
        $this->assertSame('', $this->invoke('excerpt', '', 10));
    }

    public function testScheduleProjectIdPrefersBoundFlowProject(): void
    {
        $flowById = [
            15 => ['flow_id' => 15, 'project_id' => 3],
            108 => ['flow_id' => 108, 'project_id' => 23],
        ];
        // 绑定流程：以流程归属为准，忽略调度自带的 project_id
        $this->assertSame(3, $this->invoke('scheduleProjectId', ['flow_id' => 15, 'project_id' => 99], $flowById));
        // 未绑定流程：退回调度自身 project_id
        $this->assertSame(7, $this->invoke('scheduleProjectId', ['flow_id' => 0, 'project_id' => 7], $flowById));
        // 绑定了不存在的流程：仍是自身 project_id（不臆造）
        $this->assertSame(0, $this->invoke('scheduleProjectId', ['flow_id' => 404, 'project_id' => 0], $flowById));
    }

    public function testDeliverableExcerptComposesTypeVersionTagsAndPath(): void
    {
        $text = $this->invoke('deliverableExcerpt', [
            'type' => 'document',
            'version' => 'v2',
            'tags' => [['label' => '已发布'], ['label' => 'P1']],
            'path' => 'opc/report.md',
            'url' => 'https://example.com/x',
        ]);
        $this->assertStringContainsString('document', $text);
        $this->assertStringContainsString('v2', $text);
        $this->assertStringNotContainsString('vv2', $text); // 版本已带 v 前缀时不重复加
        $this->assertStringContainsString('已发布', $text);
        $this->assertStringContainsString('opc/report.md', $text);
        $this->assertStringNotContainsString('https://example.com/x', $text); // path 优先于 url
    }
}
