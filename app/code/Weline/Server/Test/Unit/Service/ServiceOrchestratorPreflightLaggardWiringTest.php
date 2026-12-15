<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\Provider\WorkerProvider;
use Weline\Server\Service\ServiceOrchestrator;

/**
 * SSL_CERT_RELOAD preflight 滞后替换接线测试（行为级）。
 *
 * 缺陷（生产事故 2026-12-15 pb4a2ecba，单日 202 次 preflight deferred）：
 * preflight deferral 分支提前 return，永远不会触碰 laggard 计数/替换，
 * 卡 registered 态的 worker（READY 半转换陷阱）无限阻塞 reload 且无人替换。
 *
 * 验收行为：
 * - noteSslCertReloadPreflightDeferral 存在且可反射调用；
 * - 同一 client 的 registered 过渡态失败累计达阈值后，该方法返回该 client_id
 *   进入替换名单（替换动作本身由既有 replaceSslCertReloadLaggards 执行）。
 */
final class ServiceOrchestratorPreflightLaggardWiringTest extends TestCase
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

    public function testPreflightDeferralAccountingMethodExists(): void
    {
        self::assertTrue(
            \method_exists(ServiceOrchestrator::class, 'noteSslCertReloadPreflightDeferral'),
            'ServiceOrchestrator 必须暴露 noteSslCertReloadPreflightDeferral，'
            . '否则 preflight deferral 分支无法累计过渡态滞后（562967 卡 11h 同款缺陷）。'
        );
    }

    public function testWedgedRegisteredWorkerEntersReplacementListAfterThreshold(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());

        // 卡死 worker：registered 态（READY 半转换陷阱），IPC 已注册。
        $wedged = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 2,
            epoch: 1,
            launchId: 'wedged-ready-transition',
            pid: 562967,
            port: 16314,
            state: ServiceInstance::STATE_REGISTERED,
            ipcClientId: 4777594,
        );
        $wedged->setMeta('slot_id', 'worker#2');
        $orchestrator->getRegistry()->addInstance($wedged);

        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadPreflightDeferral');
        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 4777594,
            'state' => 'registered',
        ];

        // 阈值（10）以下不替换。
        $laggards = [];
        for ($round = 1; $round <= 9; $round++) {
            $laggards = $method->invoke($orchestrator, [$failure]);
            self::assertSame([], $laggards, "第 {$round} 轮未达阈值不得返回替换名单");
        }
        // 第 10 轮达到阈值：进入替换名单。
        $laggards = $method->invoke($orchestrator, [$failure]);
        self::assertSame(
            [4777594],
            $laggards,
            '连续 10 轮 registered 过渡态必须返回该 client_id 进入替换名单'
        );
    }

    public function testHealthyWorkerResetExcludesItFromReplacement(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());
        $method = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadPreflightDeferral');

        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 88,
            'state' => 'registered',
        ];
        for ($round = 1; $round <= 9; $round++) {
            $method->invoke($orchestrator, [$failure]);
        }
        // worker 恢复 READY：本轮 preflight 没有它的失败 → 计数清零。
        $method->invoke($orchestrator, []);
        // 再连续 9 轮仍不得替换（计数从 1 重新累计）。
        $laggards = [];
        for ($round = 1; $round <= 9; $round++) {
            $laggards = $method->invoke($orchestrator, [$failure]);
        }
        self::assertSame([], $laggards, '恢复过一次 READY 的 worker 计数已重置，不得沿用旧计数替换');
    }
}
