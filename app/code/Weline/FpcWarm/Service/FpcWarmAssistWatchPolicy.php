<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * 协助巡检决策策略（纯函数，无 IO）：
 *
 * 每 5 分钟一轮判定「是否需要协助线上预热」。巡检服务负责取数
 * （站点锁、outbox、render-complete 标记、inventory 盘点、繁忙探针），
 * 本类只把状态映射成动作，保证决策可单测、可推理。
 *
 * 语义约定：
 *  - push 道优先于 warm 道：outbox 有待传页或渲染完成标记在 → 该 push；
 *    warm 正在跑时 push 仍可并发（边烤边传是模块既定设计，warmed 集合
 *    要等 activate 才更新，此时再烤只会重复渲染同一批页）。
 *  - warm 道只在「已排空」（无 outbox、无 render-complete）且 warm 空闲时
 *    才依据盘点结果决定，warm_pending<0（未盘点）一律不动作。
 *  - remote_busy 只有三态：true=实测超阈值繁忙（跳过）、false=实测正常、
 *    null=未测/不可测（不拦截——繁忙门禁只负责「测到忙就跳过」，
 *    不替各传输通道判可达性）。
 */
final class FpcWarmAssistWatchPolicy
{
    public const ACTION_NONE = 'none';
    public const ACTION_WARM = 'warm';
    public const ACTION_PUSH = 'push';

    /**
     * @param array{
     *   warm_busy:bool,
     *   push_busy:bool,
     *   outbox_pending:int,
     *   render_complete:bool,
     *   warm_pending:int,
     *   remote_busy:?bool
     * } $state
     * @return array{action:string,reason:string}
     */
    public static function decide(array $state): array
    {
        $warmBusy = !empty($state['warm_busy']);
        $pushBusy = !empty($state['push_busy']);
        $outboxPending = (int)($state['outbox_pending'] ?? 0);
        $renderComplete = !empty($state['render_complete']);
        $warmPending = (int)($state['warm_pending'] ?? -1);
        $remoteBusy = $state['remote_busy'] ?? null;
        $remoteBusy = \is_bool($remoteBusy) ? $remoteBusy : null;

        // push 道：有待传页或渲染已完成待激活。
        if ($outboxPending > 0 || $renderComplete) {
            if ($pushBusy) {
                return ['action' => self::ACTION_NONE, 'reason' => 'push_running'];
            }
            if ($remoteBusy === true) {
                return ['action' => self::ACTION_NONE, 'reason' => 'remote_busy'];
            }

            return ['action' => self::ACTION_PUSH, 'reason' => 'push_due'];
        }

        // warm 道：只在排空且 warm 空闲时看盘点。
        if ($warmBusy) {
            return ['action' => self::ACTION_NONE, 'reason' => 'warm_running'];
        }
        if ($warmPending < 0) {
            return ['action' => self::ACTION_NONE, 'reason' => 'inventory_unknown'];
        }
        if ($warmPending > 0) {
            if ($remoteBusy === true) {
                return ['action' => self::ACTION_NONE, 'reason' => 'remote_busy'];
            }

            return ['action' => self::ACTION_WARM, 'reason' => 'warm_due'];
        }

        return ['action' => self::ACTION_NONE, 'reason' => 'nothing_missing'];
    }
}
