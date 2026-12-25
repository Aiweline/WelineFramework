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

    public function testPreflightFailureCarriesAgeAndReadyReportContextSoBootstrapIsProtected(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $now = (float)\hrtime(true) / 1_000_000_000;

        $instance = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 3,
            epoch: 1,
            launchId: 'bootstrap-launch-3',
            pid: 12345,
            port: 16314,
            state: ServiceInstance::STATE_REGISTERED,
            ipcClientId: 903,
        );
        $instance->setMeta('slot_id', 'worker#3');
        $instance->setMeta('lease_id', 'lease-3');
        $instance->setMeta('generation', 1);
        $instance->setMeta('register_received_at', $now - 45.0);

        $builder = new \ReflectionMethod(ServiceOrchestrator::class, 'buildTlsTransitionPreflightFailure');
        $failure = $builder->invoke($orchestrator, $instance, $now);

        self::assertIsArray($failure);
        self::assertFalse((bool)$failure['ready_reported']);
        self::assertEqualsWithDelta(45.0, (float)$failure['registered_age_seconds'], 0.01);

        $deferral = new \ReflectionMethod(ServiceOrchestrator::class, 'noteSslCertReloadPreflightDeferral');
        for ($round = 1; $round <= 12; $round++) {
            self::assertSame(
                [],
                $deferral->invoke($orchestrator, [$failure]),
                '45s 正常 bootstrap 的 registered 连续多轮 preflight 不得被判定为滞后替换',
            );
        }

        // 同一实例随后上报了 READY，但 20s 仍未完成 READY_ACK 晋升：进入半转换滞后计数。
        $instance->setMeta('ready_reported_at', $now - 20.0);
        $wedgedFailure = $builder->invoke($orchestrator, $instance, $now);
        self::assertTrue((bool)$wedgedFailure['ready_reported']);
        self::assertEqualsWithDelta(20.0, (float)$wedgedFailure['ready_wait_seconds'], 0.01);

        $laggards = [];
        for ($round = 1; $round <= 10; $round++) {
            $laggards = $deferral->invoke($orchestrator, [$wedgedFailure]);
        }
        self::assertSame([903], $laggards, '上报 READY 后卡 registered 20s 的真半转换陷阱仍须在第 10 轮进入替换名单');
    }

    public function testHandleReadyRecordsReadyReportTimestampAndNewRegisterClearsIt(): void
    {
        $orchestrator = new ServiceOrchestrator();
        $orchestrator->getRegistry()->registerProvider(new WorkerProvider());

        $instance = new ServiceInstance(
            role: ControlMessage::ROLE_WORKER,
            instanceId: 4,
            epoch: 1,
            launchId: 'launch-ready-4',
            pid: 23456,
            port: 16314,
            state: ServiceInstance::STATE_READY,
            ipcClientId: 904,
        );
        $instance->setMeta('slot_id', 'worker#4');
        $instance->setMeta('lease_id', 'lease-4');
        $instance->setMeta('generation', 1);
        $instance->setMeta('ready_at', (float)\hrtime(true) / 1_000_000_000);
        $orchestrator->getRegistry()->addInstance($instance);

        $handleReady = new \ReflectionMethod(ServiceOrchestrator::class, 'handleReady');
        $handleReady->invoke($orchestrator, [
            'role' => 'worker',
            'msg_id' => 'launch-ready-4',
            'launch_id' => 'launch-ready-4',
            'slot_id' => 'worker#4',
            'lease_id' => 'lease-4',
            'generation' => 1,
            'epoch' => 1,
        ], 904);
        self::assertIsNumeric($instance->getMeta('ready_reported_at'), '收到 READY 时必须记录 ready_reported_at');

        // 预置内存 generation floor，避免单测无实例落盘文件时 rememberSlotGeneration 写盘抛错。
        (new \ReflectionProperty($orchestrator, 'slotGenerationFloor'))
            ->setValue($orchestrator, ['worker#4' => 1]);

        $registerIpc = new \ReflectionMethod(ServiceOrchestrator::class, 'registerInstanceIpc');
        $registerIpc->invoke(
            $orchestrator,
            $instance,
            904,
            23456,
            4,
            1,
            'launch-ready-4',
            ControlMessage::PROCESS_KIND_FRAMEWORK,
            '',
            'worker#4',
            'lease-4',
            1,
        );
        self::assertNull($instance->getMeta('ready_reported_at'), '新一轮 REGISTER 必须重置上一轮 ready_reported_at');
    }
}
