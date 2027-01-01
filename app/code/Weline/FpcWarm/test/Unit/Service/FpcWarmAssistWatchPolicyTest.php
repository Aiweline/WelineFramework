<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistWatchPolicy;

/**
 * 协助巡检决策策略契约（2026-12-18）：
 *
 * 每 5 分钟一轮的「是否需要协助线上预热」判定必须是纯函数，
 * cron 适配层只负责取数与拉起进程：
 *
 *  - push 道优先：outbox 有待传页或渲染完成标记在 → 该 push；
 *    warm 正在跑时 push 仍可并发（边烤边传是模块既定设计）。
 *  - warm 道只在「已排空」（无 outbox、无 render-complete）且 warm 空闲时才盘点，
 *    避免 warmed 集合未激活前重复烤同一批页。
 *  - 目标机实测繁忙（remote_busy=true）一律跳过本轮拉起；
 *    remote_busy=null（非回环 sync / 探针关闭 / 探测失败）不拦截——
 *    繁忙门禁只负责「测到忙就跳过」，不负责替各通道判可达性。
 *  - warm_pending<0 表示未盘点：不得臆造动作。
 */
final class FpcWarmAssistWatchPolicyTest extends TestCase
{
    /** @param array<string,mixed> $overrides */
    private function state(array $overrides = []): array
    {
        return \array_merge([
            'warm_busy' => false,
            'push_busy' => false,
            'outbox_pending' => 0,
            'render_complete' => false,
            'warm_pending' => -1,
            'remote_busy' => null,
            'stale_bake' => false,
            'rejected_pack' => false,
        ], $overrides);
    }

    public function testPushDueWhenOutboxPending(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'outbox_pending' => 120,
            'warm_pending' => -1,
        ]));
        self::assertSame('push', $d['action']);
        self::assertSame('push_due', $d['reason']);
    }

    public function testPushDueWhenRenderCompleteMarkerOnly(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'render_complete' => true,
        ]));
        self::assertSame('push', $d['action']);
    }

    public function testPushSkippedWhilePushBusy(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'outbox_pending' => 5,
            'push_busy' => true,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('push_running', $d['reason']);
    }

    public function testPushSkippedWhenRemoteBusy(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'outbox_pending' => 5,
            'remote_busy' => true,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('remote_busy', $d['reason']);
    }

    public function testPushStillLaunchesWhileWarmBusy(): void
    {
        // 边烤边传：warm 占用不阻塞 push 道。
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_busy' => true,
            'outbox_pending' => 3,
        ]));
        self::assertSame('push', $d['action']);
    }

    public function testWarmDueWhenMissingPagesAndDrained(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 42,
            'remote_busy' => false,
        ]));
        self::assertSame('warm', $d['action']);
        self::assertSame('warm_due', $d['reason']);
    }

    public function testWarmSkippedWhenRemoteBusy(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 42,
            'remote_busy' => true,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('remote_busy', $d['reason']);
    }

    public function testWarmSkippedWhenWarmBusy(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_busy' => true,
            'warm_pending' => 42,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('warm_running', $d['reason']);
    }

    public function testNothingMissing(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 0,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('nothing_missing', $d['reason']);
    }

    public function testUnknownPendingNeverActs(): void
    {
        // warm_pending=-1（未盘点）且无 push 需求：禁止臆造 warm 动作。
        $d = FpcWarmAssistWatchPolicy::decide($this->state());
        self::assertSame('none', $d['action']);
        self::assertSame('inventory_unknown', $d['reason']);
    }

    public function testStaleBakeRewarmsInsteadOfPush(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'stale_bake' => true,
            'outbox_pending' => 2127,
            'render_complete' => true,
        ]));
        self::assertSame('warm', $d['action']);
        self::assertSame('stale_bake_rewarm', $d['reason']);
    }

    public function testStaleBakeAbortsInFlightWarmOrPush(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'stale_bake' => true,
            'warm_busy' => true,
            'outbox_pending' => 2127,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('stale_bake_aborting', $d['reason']);

        $pushing = FpcWarmAssistWatchPolicy::decide($this->state([
            'stale_bake' => true,
            'push_busy' => true,
            'outbox_pending' => 2127,
        ]));
        self::assertSame('none', $pushing['action']);
        self::assertSame('stale_bake_aborting', $pushing['reason']);
    }

    public function testRejectedPackRewarmsInsteadOfPush(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'rejected_pack' => true,
            'outbox_pending' => 6391,
            'render_complete' => true,
        ]));
        self::assertSame('warm', $d['action']);
        self::assertSame('rejected_pack_rewarm', $d['reason']);
    }

    public function testRejectedPackAbortsInFlightPush(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'rejected_pack' => true,
            'push_busy' => true,
            'render_complete' => true,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('rejected_pack_aborting', $d['reason']);
    }

    public function testRejectedPackLetsFreshRewarmContinue(): void
    {
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'rejected_pack' => true,
            'warm_busy' => true,
            'push_busy' => true,
            'outbox_pending' => 975,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('rejected_pack_rewarming', $d['reason']);
    }

    public function testNullRemoteBusyDoesNotBlock(): void
    {
        // 探针不可用（非回环 sync/探测失败）时繁忙门禁不拦截。
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 7,
            'remote_busy' => null,
        ]));
        self::assertSame('warm', $d['action']);
    }

    public function testSmallWarmBatchBypassesBusyGate(): void
    {
        // TTL 刚到期的几页：补烤成本远低于一次巡检测活，繁忙时也照做，
        // 否则长期高负载的机器上「TTL 到期自动协助」永远等不到窗口。
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 2,
            'remote_busy' => true,
            'small_batch_limit' => 50,
        ]));
        self::assertSame('warm', $d['action']);
        self::assertSame('warm_due', $d['reason']);
    }

    public function testLargeWarmBatchStillBlockedWhenBusy(): void
    {
        // 大批量（含全量重烤）不得借小批量豁免绕过繁忙门禁。
        $d = FpcWarmAssistWatchPolicy::decide($this->state([
            'warm_pending' => 500,
            'remote_busy' => true,
            'small_batch_limit' => 50,
        ]));
        self::assertSame('none', $d['action']);
        self::assertSame('remote_busy', $d['reason']);
    }
}
