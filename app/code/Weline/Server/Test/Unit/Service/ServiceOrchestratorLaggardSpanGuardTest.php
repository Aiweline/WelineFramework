<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * SSL_CERT_RELOAD ACK 路径 laggard fail-stop 最小时间跨度护栏测试。
 *
 * 生产实证（2026-12-27 playinginchina）：
 * 退役回放一轮内对 3 个卡死 intent 连发 SSL_CERT_RELOAD（01:00:58、01:01:18、01:01:34，56 秒内 3 轮），
 * Worker 3（pid=825915）恰在 01:00:37.6–01:01:31.0 处理一个 53.4s 慢渲染请求，错过全部 3 轮后
 * 在 01:01:34 被 `laggard replacement: fail-stopping wedged workers` 强杀——而它 3 秒前刚正常完成请求。
 * 修复后：轮次达到阈值的同时，首次失败至今的 monotonic 跨度必须 >= 90s，避免密集重试误杀忙 Worker。
 */
final class ServiceOrchestratorLaggardSpanGuardTest extends TestCase
{
    protected function setUp(): void
    {
        WlsLogger::reset();
        WlsLogger::getInstance()->setStdoutEnabled(false)->setFileEnabled(false);
    }

    protected function tearDown(): void
    {
        WlsLogger::reset();
    }

    public function testRapidFireThreeRoundsInsideOneBusyRequestDoNotTriggerLaggardReplacement(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadDeferredLaggards');
        $failure = [['client_id' => 2981203, 'code' => 'ack_timeout']];

        // 即便 56 秒内连打 10 轮 ack_timeout，未跨 90s 最小跨度都不得判死替换。
        for ($round = 1; $round <= 10; ++$round) {
            self::assertSame([], $method->invoke($orchestrator, $failure), "第 {$round} 轮密集失败不得触发强杀");
        }

        $countsProp = new \ReflectionProperty(ServiceOrchestrator::class, 'sslCertReloadLaggardDeferredCounts');
        self::assertSame(10, $countsProp->getValue($orchestrator)[2981203]);
    }

    public function testSustainedNonAckAcrossMinimumSpanStillReplacesWedgedWorker(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadDeferredLaggards');
        $failure = [['client_id' => 2981203, 'code' => 'ack_timeout']];

        $method->invoke($orchestrator, $failure);
        $method->invoke($orchestrator, $failure);
        self::assertSame([], $method->invoke($orchestrator, $failure));

        // 模拟同一卡死 streak 已持续超过 90s 且仍连续未 ACK。
        $prop = new \ReflectionProperty(ServiceOrchestrator::class, 'sslCertReloadLaggardFirstMissMonotonic');
        $firstMiss = $prop->getValue($orchestrator);
        $firstMiss[2981203] = $firstMiss[2981203] - 95.0;
        $prop->setValue($orchestrator, $firstMiss);

        self::assertSame([2981203], $method->invoke($orchestrator, $failure), '跨 90s 且连续 >=3 轮不 ACK 的真死 Worker 必须仍能被替换');
    }

    public function testHealthyRoundResetsBothCountAndFirstMissClock(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadDeferredLaggards');
        $failure = [['client_id' => 88, 'code' => 'ack_timeout']];

        $method->invoke($orchestrator, $failure);
        $method->invoke($orchestrator, $failure);

        // 本轮缺席（已恢复 ACK）→ 计数与首次失败时钟一并清零。
        self::assertSame([], $method->invoke($orchestrator, []));
        $prop = new \ReflectionProperty(ServiceOrchestrator::class, 'sslCertReloadLaggardFirstMissMonotonic');
        self::assertSame([], $prop->getValue($orchestrator));

        // 重新累计 2 轮失败，把新 first_miss 回填超 90s：前 2 轮未达轮次阈值仍不触发，第 3 轮才触发。
        self::assertSame([], $method->invoke($orchestrator, $failure));
        self::assertSame([], $method->invoke($orchestrator, $failure));
        $fresh = $prop->getValue($orchestrator);
        $fresh[88] -= 95.0;
        $prop->setValue($orchestrator, $fresh);
        self::assertSame([88], $method->invoke($orchestrator, $failure), '重新累计满 3 轮且跨 90s 才触发');
    }

    public function testOrchestratorSourceClearsFirstMissClockAtFullSuccessAndReplacement(): void
    {
        $source = (string)\file_get_contents(
            (string)\constant('BP') . 'app/code/Weline/Server/Service/ServiceOrchestrator.php',
        );
        self::assertStringContainsString('SSL_CERT_RELOAD_LAGGARD_MIN_SPAN_SECONDS = 90.0', $source);
        self::assertSame(
            2,
            \substr_count($source, '$this->sslCertReloadLaggardFirstMissMonotonic = [];'),
            '全量 ACK 成功 1 处 + 替换完成 1 处都应清理首次失败时钟',
        );
        self::assertStringContainsString('private array $sslCertReloadLaggardFirstMissMonotonic = [];', $source);
    }
}
