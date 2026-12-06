<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Agent\Service\ModelBreakerService;

/**
 * BUG-233（2026-12-01 R123）契约测试：熔断器指数退避升级链必须真实可达。
 *
 * 病灶：recordFailure「窗口过期即重置连败」与熔断预检互斥——recordFailure 只在
 * 模型未被熔断时触发，而未被熔断恰恰蕴含 until<=now，归零分支恒真，连败恒 1、
 * TTL 恒 300s 底价；叠加 mutate 清扫删除 until 过期条目，连败记忆活不到下一次
 * 失败记账。生产实证 grok/grok-4.7 连续四天 27% empty_success 失败率，breaker
 * 条目恒 failures:1/ttl:300——回合间隙（5-7 分钟）>TTL 致每回合重探全链，
 * empty_success 风暴期每回合烧 3 重试+5 跳共 8 次全尺寸调用（sess2667 一小时
 * 50 万 prompt）。
 */
final class ModelBreakerServiceTest extends TestCase
{
    private string $file;
    private int $fakeNow;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'breaker_test_');
        $this->fakeNow = 1_800_000_000;
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    private function breaker(): ModelBreakerService
    {
        return new ModelBreakerService($this->file, fn(): int => $this->fakeNow);
    }

    private function advance(int $seconds): void
    {
        $this->fakeNow += $seconds;
    }

    public function testConsecutiveFailuresEscalateTtlAcrossExpiredWindows(): void
    {
        $breaker = $this->breaker();
        $model = 'grok/grok-4.7';

        // 第一次失败：底价 300s
        $breaker->recordFailure($model, 'empty_success probe 1');
        $state = $breaker->snapshot();
        self::assertSame(1, $state[$model]['failures']);
        self::assertSame(300, $state[$model]['ttl']);

        // 熔断窗口过期后探针再失败（生产真实形态：回合间隙 > TTL）——
        // 连败必须累计而非重置，TTL 升级 600s
        $this->advance(301);
        $breaker->recordFailure($model, 'empty_success probe 2');
        $state = $breaker->snapshot();
        self::assertSame(2, $state[$model]['failures'], '连败必须跨熔断窗口累计（BUG-233 核心契约）');
        self::assertSame(600, $state[$model]['ttl'], 'TTL 必须按连败指数升级');

        // 第三次探针失败：TTL 1200s
        $this->advance(601);
        $breaker->recordFailure($model, 'empty_success probe 3');
        $state = $breaker->snapshot();
        self::assertSame(3, $state[$model]['failures']);
        self::assertSame(1200, $state[$model]['ttl']);

        // 第四次、第五次：2400s → 顶格 3600s
        $this->advance(1201);
        $breaker->recordFailure($model, 'empty_success probe 4');
        $this->advance(2401);
        $breaker->recordFailure($model, 'empty_success probe 5');
        $state = $breaker->snapshot();
        self::assertSame(5, $state[$model]['failures']);
        self::assertSame(3600, $state[$model]['ttl'], '连败 5 次必须达顶格 3600s');
    }

    public function testEntriesSurviveMutationsAcrossExpiredWindows(): void
    {
        $breaker = $this->breaker();
        // 病灶面复现：其他模型的任意记账/成功都会触发 mutate 清扫，
        // until 过期条目不得被删——连败记忆必须活到下一次失败记账
        $breaker->recordFailure('model/a', 'fail 1');
        $this->advance(400); // model/a 的 300s 窗口已过期
        $breaker->recordSuccess('model/b'); // 触发 mutate（含清扫）
        $breaker->recordFailure('model/c', 'unrelated failure'); // 再触发一次
        $state = $breaker->snapshot();
        self::assertArrayHasKey('model/a', $state, 'until 过期但非陈旧（48h）的条目必须存活');
        self::assertSame(1, $state['model/a']['failures']);
    }

    public function testSuccessClearsFailureMemory(): void
    {
        $breaker = $this->breaker();
        $breaker->recordFailure('model/a', 'fail 1');
        $this->advance(400);
        $breaker->recordFailure('model/a', 'fail 2');
        $breaker->recordSuccess('model/a');
        $state = $breaker->snapshot();
        self::assertArrayNotHasKey('model/a', $state, '探针成功即刻平反清零');

        // 平反后的新失败从头开始（底价 300s），不继承历史连败
        $breaker->recordFailure('model/a', 'fail after recovery');
        $state = $breaker->snapshot();
        self::assertSame(1, $state['model/a']['failures']);
        self::assertSame(300, $state['model/a']['ttl']);
    }

    public function testIsBrokenRespectsEscalatedWindow(): void
    {
        $breaker = $this->breaker();
        $breaker->recordFailure('model/a', 'fail 1');
        $this->advance(301);
        $breaker->recordFailure('model/a', 'fail 2'); // TTL 600s

        // 记账当下即入熔断（TTL 从记账时刻起算）
        self::assertTrue($breaker->isBroken('model/a'), '失败记账当下必须熔断');
        $this->advance(599);
        self::assertTrue($breaker->isBroken('model/a'), '升级窗口内必须熔断');
        self::assertGreaterThan(0, $breaker->brokenRemainSeconds('model/a'));
        $this->advance(2);
        self::assertFalse($breaker->isBroken('model/a'), '窗口过期放行探针（半开）');
    }

    public function testStaleEntriesSweptAfter48HoursSilence(): void
    {
        $breaker = $this->breaker();
        $breaker->recordFailure('model/a', 'fail 1');
        $this->advance(172801); // 48h+1s 无任何失败记账
        $breaker->recordSuccess('model/b'); // 触发清扫
        $state = $breaker->snapshot();
        self::assertArrayNotHasKey('model/a', $state, '48h 无记账的化石条目必须清扫');
    }
}
