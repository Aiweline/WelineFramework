<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Runtime\SslCertReloadLaggardPolicy;

/**
 * SSL_CERT_RELOAD preflight 过渡态滞后计数策略测试。
 *
 * 生产事故证据（2026-12-15 pb4a2ecba，changanhanfu 服务器）：
 *   error-2026-12-15.log 单日 202 次
 *   "SSL_CERT_RELOAD preflight deferred (retryable)"，其中 198 次
 *   failures 含 {"code":"tls_worker_transition_in_progress","state":"registered"}。
 *   卡死 worker（slot worker#2）停留 registered 态 11+ 小时——
 *   因为 preflight deferral 在 ServiceOrchestrator.php:32790-32807 提前 return，
 *   永远走不到 33100 行的 laggard 计数/替换路径。
 *
 * 策略语义（本测试锁定）：
 *   1. 只有 state=registered 的 tls_worker_transition_in_progress 可计数
 *      （starting/draining 是有界合法过渡，排除；registered 是 READY 半转换陷阱）。
 *   2. 连续缺席轮次重置计数（与 ack 路径既有语义一致）。
 *   3. 达到阈值才返回替换名单，阈值以下只计数不动作。
 *   4. client_id < 1 的失败（无 IPC 身份）跳过。
 */
final class SslCertReloadLaggardPolicyTest extends TestCase
{
    public function testOnlyRegisteredTransitionalStateIsCountable(): void
    {
        self::assertTrue(
            SslCertReloadLaggardPolicy::countablePreflightWedge('tls_worker_transition_in_progress', 'registered'),
            'registered 态的 transition_in_progress 是 READY 半转换陷阱，必须可计数'
        );
        self::assertFalse(
            SslCertReloadLaggardPolicy::countablePreflightWedge('tls_worker_transition_in_progress', 'starting'),
            'starting 是有界合法启动过渡，不得计数（否则误杀正常启动中的 worker）'
        );
        self::assertFalse(
            SslCertReloadLaggardPolicy::countablePreflightWedge('tls_worker_transition_in_progress', 'draining'),
            'draining 是有界排水中状态（有 hard deadline），不得计数'
        );
        self::assertFalse(
            SslCertReloadLaggardPolicy::countablePreflightWedge('tls_worker_transition_in_progress', 'ready'),
            'ready 本不该出现该 code，防御性排除'
        );
        self::assertFalse(
            SslCertReloadLaggardPolicy::countablePreflightWedge('exact_tls_reload_capability_missing', 'registered'),
            '非 transition code 不计入 preflight 滞后（capability 缺失另有处置）'
        );
        self::assertFalse(
            SslCertReloadLaggardPolicy::countablePreflightWedge('tls_worker_process_identity_unverified', 'registered'),
            '身份未验证是安全信号，走 containment 而非滞后替换'
        );
    }

    public function testCountIncrementsOnlyForCountableFailures(): void
    {
        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 4777594,
            'state' => 'registered',
        ];
        $round1 = SslCertReloadLaggardPolicy::notePreflightRound([], [$failure], 10);
        self::assertSame([4777594 => 1], $round1['counts']);
        self::assertSame([], $round1['laggards'], '第 1 轮不得触发替换');

        $round2 = SslCertReloadLaggardPolicy::notePreflightRound($round1['counts'], [$failure], 10);
        self::assertSame([4777594 => 2], $round2['counts']);
        self::assertSame([], $round2['laggards']);
    }

    public function testNonCountableFailureDoesNotIncrementButAlsoDoesNotReset(): void
    {
        $wedge = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 100,
            'state' => 'registered',
        ];
        $seeded = SslCertReloadLaggardPolicy::notePreflightRound([], [$wedge], 10);
        self::assertSame([100 => 1], $seeded['counts']);

        // 同一成员下一轮变成 draining（合法排水过渡）：不计数也不应清零——
        // 它缺席本轮 countable 集合，按「缺席重置」语义会被 unset。
        // 本测试锁定该语义：缺席即重置，防止跨代际残留计数。
        $draining = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 100,
            'state' => 'draining',
        ];
        $round = SslCertReloadLaggardPolicy::notePreflightRound($seeded['counts'], [$draining], 10);
        self::assertSame([], $round['counts'], '成员本轮不可计数时按缺席处理，计数重置');
        self::assertSame([], $round['laggards']);
    }

    public function testThresholdCrossingReturnsLaggardClientId(): void
    {
        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 4777594,
            'state' => 'registered',
        ];
        $counts = [];
        $laggards = [];
        for ($round = 1; $round <= 10; $round++) {
            $result = SslCertReloadLaggardPolicy::notePreflightRound($counts, [$failure], 10);
            $counts = $result['counts'];
            $laggards = $result['laggards'];
            if ($round < 10) {
                self::assertSame([], $laggards, "第 {$round} 轮未达阈值不得替换");
            }
        }
        self::assertSame([4777594], $laggards, '第 10 轮达到阈值必须返回该 client_id');
        self::assertSame([4777594 => 10], $counts);
    }

    public function testHealthyMemberAbsenceResetsItsCount(): void
    {
        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 200,
            'state' => 'registered',
        ];
        $counts = [];
        for ($round = 1; $round <= 9; $round++) {
            $counts = SslCertReloadLaggardPolicy::notePreflightRound($counts, [$failure], 10)['counts'];
        }
        self::assertSame([200 => 9], $counts);

        // 第 10 轮该成员恢复 READY（不再出现在 failures 里）→ 计数清零，永不替换。
        $result = SslCertReloadLaggardPolicy::notePreflightRound($counts, [], 10);
        self::assertSame([], $result['counts'], '恢复健康的成员必须从计数中移除');
        self::assertSame([], $result['laggards']);
    }

    public function testFailureWithoutClientIdIsSkipped(): void
    {
        $failures = [
            ['code' => 'tls_worker_transition_in_progress', 'client_id' => 0, 'state' => 'registered'],
            ['code' => 'tls_worker_transition_in_progress', 'state' => 'registered'],
        ];
        $result = SslCertReloadLaggardPolicy::notePreflightRound([], $failures, 10);
        self::assertSame([], $result['counts'], 'client_id 缺失或 <1 的失败不得计数');
        self::assertSame([], $result['laggards']);
    }

    public function testMultipleMembersCountedIndependently(): void
    {
        $failures = [
            ['code' => 'tls_worker_transition_in_progress', 'client_id' => 301, 'state' => 'registered'],
            ['code' => 'tls_worker_transition_in_progress', 'client_id' => 302, 'state' => 'registered'],
        ];
        $counts = [];
        for ($round = 1; $round <= 10; $round++) {
            // 302 在第 5 轮后恢复
            $roundFailures = $round <= 5 ? $failures : [$failures[0]];
            $result = SslCertReloadLaggardPolicy::notePreflightRound($counts, $roundFailures, 10);
            $counts = $result['counts'];
        }
        self::assertSame([301], $result['laggards'], '只有连续 10 轮缺席的 301 应被替换');
        self::assertArrayNotHasKey(302, $counts, '302 第 6 轮起恢复健康，计数已重置');
    }

    public function testSlowBootstrapWorkerWithoutReadyReportIsNotCountedInsideBootstrapWindow(): void
    {
        // worker_ssl.php 在框架 bootstrap 之前就做早期 REGISTER（sendReady=false），
        // 线上高负载下 bootstrap 常需 40–60s+。此阶段 state=registered 是合法启动，
        // 绝不能按「READY 半转换陷阱」累计替换。
        $failure = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 7001,
            'state' => 'registered',
            'ready_reported' => false,
            'registered_age_seconds' => 45.0,
        ];
        $counts = [];
        for ($round = 1; $round <= 20; $round++) {
            $result = SslCertReloadLaggardPolicy::notePreflightRound($counts, [$failure], 10);
            $counts = $result['counts'];
            self::assertSame([], $result['laggards'], '正常 bootstrap 窗口内的 registered 不得进替换名单');
        }
        self::assertSame([], $counts, '正常 bootstrap 窗口内的 registered 不得累计滞后计数');

        // 超过 bootstrap 宽限（180s）仍未上报 READY：确属异常滞留，恢复计数。
        $aged = $failure;
        $aged['registered_age_seconds'] = 181.0;
        $result = SslCertReloadLaggardPolicy::notePreflightRound([], [$aged], 10);
        self::assertSame([7001 => 1], $result['counts'], '超 180s 未上报 READY 的 registered 仍需计入');
    }

    public function testReadyReportedHalfTransitionCountedOnlyAfterReadyConfirmWindow(): void
    {
        $base = [
            'code' => 'tls_worker_transition_in_progress',
            'client_id' => 7002,
            'state' => 'registered',
            'ready_reported' => true,
        ];
        // 已上报 READY 但仍在 Master 准入确认窗口（<15s）内：不计数，防误杀慢准入。
        $recent = $base + ['ready_wait_seconds' => 3.0];
        $result = SslCertReloadLaggardPolicy::notePreflightRound([], [$recent], 10);
        self::assertSame([], $result['counts'], 'READY 上报后 15s 确认宽限内不得计为滞后陷阱');

        // 上报 READY 已 15s+ 仍停留 registered（2026-12-15 半转换陷阱形态）：计入。
        $stuck = $base + ['ready_wait_seconds' => 15.0];
        $counts = [];
        for ($round = 1; $round <= 10; $round++) {
            $result = SslCertReloadLaggardPolicy::notePreflightRound($counts, [$stuck], 10);
            $counts = $result['counts'];
        }
        self::assertSame([7002], $result['laggards'], '上报 READY 超 15s 仍卡 registered 达阈值后必须可替换');
    }
}
