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
 *  - stale_bake：目标站 commit / theme_build_id / 主题代次已前进，旧包再传
 *    也会被 stage/activate 拒绝。此时禁止继续 push；若旧 warm/push 仍在跑，
 *    先中止，空闲后再改走 warm 重烤。
 *  - rejected_pack：混代/摘要拒绝后必须停传旧包并 `--fresh`。若 `--fresh`
 *    重烤已经在跑，判定 `rejected_pack_rewarming`，不得再中止恢复进程。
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
     *   remote_busy:?bool,
     *   stale_bake?:bool,
     *   rejected_pack?:bool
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
        $staleBake = !empty($state['stale_bake']);
        $rejectedPack = !empty($state['rejected_pack']);

        // 旧烤包身份已失效：再 push 只会整包重传后被 stage/activate 拒绝。
        // 进行中的旧 warm/push 必须先中止，不能把「正在跑」当成已经在按新世代重烤。
        if ($staleBake) {
            if ($warmBusy || $pushBusy) {
                return ['action' => self::ACTION_NONE, 'reason' => 'stale_bake_aborting'];
            }
            if ($remoteBusy === true) {
                return ['action' => self::ACTION_NONE, 'reason' => 'remote_busy'];
            }

            return ['action' => self::ACTION_WARM, 'reason' => 'stale_bake_rewarm'];
        }

        // 输入摘要被目标站拒绝：同一包再传永远失败。停传，对齐目标站主题源后重烤。
        // --fresh 重烤已经在跑时不得再中止：那是恢复，不是继续传混代包。
        if ($rejectedPack) {
            if ($warmBusy) {
                return ['action' => self::ACTION_NONE, 'reason' => 'rejected_pack_rewarming'];
            }
            if ($pushBusy) {
                return ['action' => self::ACTION_NONE, 'reason' => 'rejected_pack_aborting'];
            }
            if ($remoteBusy === true) {
                return ['action' => self::ACTION_NONE, 'reason' => 'remote_busy'];
            }

            return ['action' => self::ACTION_WARM, 'reason' => 'rejected_pack_rewarm'];
        }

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
            // 小批量补烤（TTL 刚到期的几页）的成本远低于一次巡检测活，繁忙时也照做：
            // 否则「TTL 到期就自动协助」在长期高负载的机器上永远等不到空闲窗口。
            // 只豁免 warm 道的小批量；身份失效/混代包的全量 --fresh 重烤仍受繁忙门禁保护。
            $smallBatchLimit = \max(0, (int)($state['small_batch_limit'] ?? 0));
            $smallBatchExempt = $smallBatchLimit > 0 && $warmPending <= $smallBatchLimit;
            if ($remoteBusy === true && !$smallBatchExempt) {
                return ['action' => self::ACTION_NONE, 'reason' => 'remote_busy'];
            }

            return ['action' => self::ACTION_WARM, 'reason' => 'warm_due'];
        }

        return ['action' => self::ACTION_NONE, 'reason' => 'nothing_missing'];
    }
}
