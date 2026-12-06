<?php

declare(strict_types=1);

namespace Weline\Framework\Runtime\Resumable;

/**
 * Central, side-effect-free definition of the persisted task lifecycle.
 */
final class ResumableTaskStateMachine
{
    /**
     * @return list<ResumableTaskStatus>
     */
    public static function transitionsFrom(ResumableTaskStatus $from): array
    {
        return match ($from) {
            ResumableTaskStatus::STARTING => [
                ResumableTaskStatus::RUNNING,
                // The independently launched CLI process can fail before it
                // ever acquires its reservation. Keep that transient launch
                // failure recoverable; no task business code has run yet.
                ResumableTaskStatus::RECOVERING,
                ResumableTaskStatus::FAILED,
                ResumableTaskStatus::CANCELLED,
                ResumableTaskStatus::EXPIRED,
                // A launch identity that cannot be proven safe to stop or
                // resume must be surfaced instead of blindly retrying it.
                ResumableTaskStatus::RECOVERY_UNSAFE,
            ],
            ResumableTaskStatus::RUNNING => [
                ResumableTaskStatus::COMPLETED,
                ResumableTaskStatus::FAILED,
                ResumableTaskStatus::RECOVERING,
                // BUG-83：业务 handler 可因自身语义直接终态 cancelled（子流程收割/
                // resume 找回历史 cancelled 行等）——不要求先经 cancel_requested，
                // 否则如实上报被改写为 invalid_task_result failed（取消混进失败）。
                ResumableTaskStatus::CANCELLED,
                ResumableTaskStatus::CANCEL_REQUESTED,
                ResumableTaskStatus::RECOVERY_UNSAFE,
                ResumableTaskStatus::EVENT_BACKLOG_LIMIT,
            ],
            ResumableTaskStatus::RECOVERING => [
                ResumableTaskStatus::RUNNING,
                ResumableTaskStatus::FAILED,
                // BUG-83：resume-in-place 找回历史 cancelled 终态行时如实回报
                // cancelled——recovered-generation 的结算路径不再强制经
                // cancel_requested 九曲桥。
                ResumableTaskStatus::CANCELLED,
                ResumableTaskStatus::CANCEL_REQUESTED,
                ResumableTaskStatus::RECOVERY_UNSAFE,
                ResumableTaskStatus::EVENT_BACKLOG_LIMIT,
            ],
            ResumableTaskStatus::CANCEL_REQUESTED => [
                ResumableTaskStatus::CANCELLED,
                ResumableTaskStatus::EXPIRED,
            ],
            ResumableTaskStatus::COMPLETED,
            ResumableTaskStatus::FAILED,
            ResumableTaskStatus::CANCELLED,
            ResumableTaskStatus::EXPIRED,
            ResumableTaskStatus::RECOVERY_UNSAFE,
            ResumableTaskStatus::EVENT_BACKLOG_LIMIT => [],
        };
    }

    public static function canTransition(ResumableTaskStatus $from, ResumableTaskStatus $to): bool
    {
        return \in_array($to, self::transitionsFrom($from), true);
    }

    public static function assertTransition(ResumableTaskStatus $from, ResumableTaskStatus $to): void
    {
        if (!self::canTransition($from, $to)) {
            throw new InvalidTaskStateTransition($from, $to);
        }
    }
}
