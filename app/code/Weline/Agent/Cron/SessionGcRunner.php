<?php
declare(strict_types=1);

namespace Weline\Agent\Cron;

use Weline\Agent\Service\AssetLifecycleService;
use Weline\Cron\CronTaskInterface;

/**
 * 会话定期 GC（spec: doc/开发/spec/session-asset-lifecycle.md §3.3）
 *
 * 物理清理过期 deleted/archived 会话（含全部消息）+ 孤儿消息，防会话表无界暴涨。
 * active 会话永不触碰；保留产物在会话删除时点已按用户选择处理，GC 只清实体。
 */
class SessionGcRunner implements CronTaskInterface
{
    public function __construct(
        private readonly AssetLifecycleService $lifecycle,
    ) {}

    public function name(): string
    {
        return '智能体会话定期清理';
    }

    public function execute_name(): string
    {
        return 'agent_session_gc';
    }

    public function tip(): string
    {
        return '物理清理过期 deleted(30d)/archived(90d) 会话及消息、孤儿消息；active 会话不动';
    }

    public function cron_time(): string
    {
        return '10 4 * * *'; // 每天 04:10（错开记忆清理 03:00）
    }

    public function execute(): string
    {
        $r = $this->lifecycle->purgeExpiredSessions();
        return sprintf(
            'deleted会话清%d archived清%d 消息清%d 孤儿消息清%d',
            $r['purged_deleted'],
            $r['purged_archived'],
            $r['purged_messages'],
            $r['orphan_messages']
        );
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 10;
    }
}
