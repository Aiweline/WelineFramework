<?php

declare(strict_types=1);

namespace Weline\Agent\Service\Detached;

use Weline\Agent\Model\AgentDetachedTurn;
use Weline\Framework\Manager\ObjectManager;

/**
 * 脱壳回合队列（服务端权威）
 *
 * - enqueue：业务方（Care/acquisition 等）入队待执行回合
 * - claim：worker 经 work.request 按 channel 认领最老 pending 行（原子置 running）
 * - markDone / markFailed：turn.done / 异常收尾
 * - 认领有效性：TTL 内 running 视为占用，超时视为可被重新认领（防 worker 死掉卡死队列）
 */
final class DetachedTurnQueue
{
    /** running 认领过期时间（秒）：worker 应在此窗口内上报 turn.done */
    public const CLAIM_TTL = 600;

    public function __construct(
        private readonly ?AgentDetachedTurn $model = null,
    ) {
    }

    private function model(): AgentDetachedTurn
    {
        return $this->model ?? ObjectManager::getInstance(AgentDetachedTurn::class);
    }

    /**
     * 入队一个脱壳回合。
     *
     * @param array<string,mixed> $context 下发给 worker 的上下文（system_prompt/tools/messages）
     * @param array<string,mixed> $meta    业务元数据（sink 投递/审计用）
     * @return AgentDetachedTurn 已落库的回合行
     */
    public function enqueue(
        int $sessionId,
        string $channel,
        string $turnId,
        array $context = [],
        array $meta = [],
    ): AgentDetachedTurn {
        $now = time();
        /** @var AgentDetachedTurn $turn */
        $turn = clone $this->model();
        $turn->clearData()->reset()->setData([
            AgentDetachedTurn::schema_fields_TURN_ID => $turnId !== '' ? $turnId : $this->newTurnId(),
            AgentDetachedTurn::schema_fields_SESSION_ID => $sessionId,
            AgentDetachedTurn::schema_fields_CHANNEL => $channel,
            AgentDetachedTurn::schema_fields_STATUS => AgentDetachedTurn::STATUS_PENDING,
            AgentDetachedTurn::schema_fields_CONTEXT_JSON => $context === [] ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            AgentDetachedTurn::schema_fields_META_JSON => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            AgentDetachedTurn::schema_fields_CLAIMED_AT => 0,
            AgentDetachedTurn::schema_fields_FINISHED_AT => 0,
            AgentDetachedTurn::schema_fields_CREATED_AT => $now,
            AgentDetachedTurn::schema_fields_UPDATED_AT => $now,
        ])->save();
        return $turn;
    }

    /**
     * 认领回合（turn_id → 会话/上下文）。
     *
     * @return array<string,mixed>|null {turn_id,session_id,channel,context,meta,status}
     */
    public function findByTurnId(string $turnId): ?array
    {
        $turnId = trim($turnId);
        if ($turnId === '') {
            return null;
        }
        $row = clone $this->model();
        $turn = $row->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_TURN_ID, $turnId)
            ->find()
            ->fetch();
        return ($turn && $turn->getId()) ? $this->row($turn->getData()) : null;
    }

    /**
     * worker 认领：按 channel 抓最老 pending（或已认领但超 CLAIM_TTL 的 running 续跑）。
     *
     * @return array<string,mixed>|null {turn_id,session_id,channel,context,meta}
     */
    public function claim(string $channel): ?array
    {
        $channel = trim($channel);
        if ($channel === '') {
            return null;
        }
        $now = time();
        $staleBefore = $now - self::CLAIM_TTL;

        // 先抓最老 pending；没有再抓超 CLAIM_TTL 的 running（worker 死亡回合重认领）。
        // 两步走而非单条 OR——避免 AND/OR 优先级把 channel 过滤吃掉。
        $candidate = $this->oldestRow($channel, AgentDetachedTurn::STATUS_PENDING);
        if ($candidate === null) {
            $candidate = $this->oldestRow($channel, AgentDetachedTurn::STATUS_RUNNING, $staleBefore);
        }
        if ($candidate === null) {
            return null; // 无可认领（pending 空，running 未过期）
        }

        $rowId = (int)$candidate[AgentDetachedTurn::schema_fields_TURN_ROW_ID];
        clone $this->model();
        $this->model()->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_TURN_ROW_ID, $rowId)
            ->update([
                AgentDetachedTurn::schema_fields_STATUS => AgentDetachedTurn::STATUS_RUNNING,
                AgentDetachedTurn::schema_fields_CLAIMED_AT => $now,
                AgentDetachedTurn::schema_fields_UPDATED_AT => $now,
            ])
            ->fetch();

        return $this->row($candidate) + ['status' => AgentDetachedTurn::STATUS_RUNNING, 'claimed_at' => $now];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function oldestRow(string $channel, string $status, int $claimedBefore = 0): ?array
    {
        $query = clone $this->model();
        $query->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_CHANNEL, $channel)
            ->where(AgentDetachedTurn::schema_fields_STATUS, $status);
        if ($claimedBefore > 0) {
            $query->where(AgentDetachedTurn::schema_fields_CLAIMED_AT, $claimedBefore, '<=');
        }
        $rows = $query->order(AgentDetachedTurn::schema_fields_TURN_ROW_ID, 'ASC')
            ->limit(1)
            ->select()
            ->fetchArray();
        return (is_array($rows) && $rows !== []) ? $rows[0] : null;
    }

    public function markDone(string $turnId): bool
    {
        return $this->finish($turnId, AgentDetachedTurn::STATUS_DONE);
    }

    /** 回合作废（如节点已回退服务器执行，防止迟到的 worker 再执行一遍造成双重副作用）。 */
    public function markCancelled(string $turnId): bool
    {
        return $this->finish($turnId, AgentDetachedTurn::STATUS_CANCELLED);
    }

    public function markFailed(string $turnId, string $error = ''): bool
    {
        $ok = $this->finish($turnId, AgentDetachedTurn::STATUS_FAILED);
        if ($ok && $error !== '') {
            $row = $this->findByTurnId($turnId);
            if ($row !== null) {
                $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
                $meta['error'] = mb_substr($error, 0, 500);
                $this->updateMeta((int)$row['turn_row_id'], $meta);
            }
        }
        return $ok;
    }

    /** 会话/通道维度的待执行回合数（入站防重入队时查重） */
    public function pendingCountForSession(int $sessionId): int
    {
        $q = clone $this->model();
        $rows = $q->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_SESSION_ID, $sessionId)
            ->where(AgentDetachedTurn::schema_fields_STATUS, AgentDetachedTurn::STATUS_PENDING)
            ->select()
            ->fetchArray();
        return is_array($rows) ? count($rows) : 0;
    }

    public function updateMeta(int $rowId, array $meta): void
    {
        $this->model()->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_TURN_ROW_ID, $rowId)
            ->update([
                AgentDetachedTurn::schema_fields_META_JSON => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                AgentDetachedTurn::schema_fields_UPDATED_AT => time(),
            ])
            ->fetch();
    }

    private function finish(string $turnId, string $status): bool
    {
        $row = $this->findByTurnId($turnId);
        if ($row === null) {
            return false;
        }
        $this->model()->clearData()->reset()
            ->where(AgentDetachedTurn::schema_fields_TURN_ROW_ID, (int)$row['turn_row_id'])
            ->update([
                AgentDetachedTurn::schema_fields_STATUS => $status,
                AgentDetachedTurn::schema_fields_FINISHED_AT => time(),
                AgentDetachedTurn::schema_fields_UPDATED_AT => time(),
            ])
            ->fetch();
        return true;
    }

    /** @return array<string,mixed> */
    private function row(array $data): array
    {
        $ctx = $data[AgentDetachedTurn::schema_fields_CONTEXT_JSON] ?? null;
        $meta = $data[AgentDetachedTurn::schema_fields_META_JSON] ?? null;
        return [
            'turn_row_id' => (int)($data[AgentDetachedTurn::schema_fields_TURN_ROW_ID] ?? 0),
            'turn_id' => (string)($data[AgentDetachedTurn::schema_fields_TURN_ID] ?? ''),
            'session_id' => (int)($data[AgentDetachedTurn::schema_fields_SESSION_ID] ?? 0),
            'channel' => (string)($data[AgentDetachedTurn::schema_fields_CHANNEL] ?? ''),
            'status' => (string)($data[AgentDetachedTurn::schema_fields_STATUS] ?? ''),
            'context' => is_string($ctx) ? (json_decode($ctx, true) ?: []) : (is_array($ctx) ? $ctx : []),
            'meta' => is_string($meta) ? (json_decode($meta, true) ?: []) : (is_array($meta) ? $meta : []),
        ];
    }

    private function newTurnId(): string
    {
        return 'dt-' . bin2hex(random_bytes(8));
    }
}
