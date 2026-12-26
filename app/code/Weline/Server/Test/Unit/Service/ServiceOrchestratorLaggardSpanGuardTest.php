<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * SSL_CERT_RELOAD「可延迟/保留 Worker」分支绝不强杀 Worker 的契约测试。
 *
 * 生产实证（2026-12-27 playinginchina）：
 * - ack_timeout（Worker 渲染 53.4s 慢请求未及时 ACK）被分类为可延迟失败（workers preserved），
 *   但旧代码在该分支内调用 replaceSslCertReloadLaggards 强杀累计失败成员，且计数跨十几分钟安静期不清零
 *   （02:01 攒 2 次，02:15 再超时 1 次就凑满 3 次被强杀），造成 Worker 反复换代与探针 code=000。
 * 修复后：可延迟分支只返回 deferred=true 保留 Worker；preflight registered 半转换滞后策略保持独立。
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

    public function testAckTimeoutAndTransitionFailuresRemainDeferrable(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'sslCertReloadFailureIsDeferrable');

        foreach (['ack_timeout', 'ack_operation_mismatch', 'worker_ack_incomplete', 'ipc_disconnected'] as $code) {
            self::assertTrue(
                (bool)$method->invoke($orchestrator, [['code' => $code, 'client_id' => 99]], false),
                "{$code} 必须归类为可延迟（保留 Worker）失败",
            );
        }
    }

    public function testDeferrableBranchContainsNoFailStopOrLaggardReplacement(): void
    {
        $source = (string)\file_get_contents(
            (string)\constant('BP') . 'app/code/Weline/Server/Service/ServiceOrchestrator.php',
        );

        $anchor = \strpos($source, '$this->sslCertReloadFailureIsDeferrable($failures, $mutationException !== null)');
        self::assertIsInt($anchor);
        $endAnchor = \strpos($source, "'[Orchestrator] SSL_CERT_RELOAD deferred (retryable failures", $anchor);
        self::assertIsInt($endAnchor);

        // 截取 deferrable if 分支到日志语句之前的代码块，内部不得出现 replace / fail-stop / laggard 计数。
        $branch = \substr($source, $anchor, $endAnchor - $anchor);
        self::assertStringContainsString('$deferred = true;', $branch);
        self::assertStringNotContainsString('->replaceSslCertReloadLaggards(', $branch);
        self::assertStringNotContainsString('->noteSslCertReloadDeferredLaggards(', $branch);
        self::assertStringNotContainsString('->failStopSslCertReloadTargets(', $branch);
        self::assertStringNotContainsString('->containFailedSslCertReload(', $branch);

        // 全类不再保留旧 ACK 路径 laggard 跨轮残留计数器，避免安静期后累计误杀。
        self::assertStringNotContainsString('noteSslCertReloadDeferredLaggards', $source);
        self::assertStringNotContainsString('$sslCertReloadLaggardDeferredCounts', $source);
        self::assertStringNotContainsString('$sslCertReloadLaggardFirstMissMonotonic', $source);
    }

    public function testPreflightLaggardPolicyRemainsAvailableForGenuinelyStuckRegisteredWorkers(): void
    {
        self::assertTrue(\method_exists(ServiceOrchestrator::class, 'noteSslCertReloadPreflightDeferral'));
        self::assertTrue(\method_exists(ServiceOrchestrator::class, 'replaceSslCertReloadLaggards'));
    }
}
