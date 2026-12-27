<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFileLock;
use Weline\Agent\Model\AgentFileLockAnomaly;
use Weline\Agent\Model\AgentFileLockEvent;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentNodeAnomaly;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Model\Runtime\ResumableTask;

/**
 * 智能体文件锁（参照 OPS filelocks.py 移植）
 *
 * 语义：
 * - 粒度 = 规范化绝对路径；持锁方 = AgentEngine 回合 token（engine->execute
 *   每回合一个 token，同 token 重入幂等，回合结束 finally 强制释放全部持锁）。
 * - acquire() 阻塞等待（"一直等待"）：持锁方存活 → 每 POLL_USEC 复查死活；
 *   持锁方死亡（runtime 任务终态/心跳失效、会话非 running、进程不存在）→ 立即释放并获取。
 * - 等待 >WAIT_5M 记 wait_5m 异常到 weline_agent_file_lock_anomaly（pending），
 *   后续智能体 acquire 同路径时继续做存活验证（verify 事件留痕）。
 * - 等待 >WAIT_30M 记 abnormal_30m：等待方与持锁方的画布节点都标异常
 *   （weline_agent_node_anomaly，画布节点卡 ⚠ 可见），锁等待结束自动了结。
 *
 * 死活判定（isHolderAlive）：
 *   ① holder_task_id → runtime task 非终态且心跳新鲜 = 活；终态/缺失 = 死（锁泄漏）
 *   ② 会话 activity_status=running 且 activity_at 新鲜 = 活（同步路径/新会话首回合）
 *   ③ holder_pid 进程存活 = 活（保守兜底，验不出按存活处理）
 */
class FileLockService
{
    public const POLL_USEC = 2_000_000;      // 等待轮询 2s
    public const HEARTBEAT_EVERY = 5.0;      // 等待中心跳续约间隔（秒）
    public const WAIT_5M = 300;              // 等待超 5 分钟 → 标记异常
    public const WAIT_30M = 1800;            // 等待超 30 分钟 → 双方节点标异常
    public const TASK_HB_STALE = 120;        // runtime 任务心跳新鲜窗口（秒）
    public const ACTIVITY_STALE = 600;       // 会话 activity_at 新鲜窗口（秒）

    private const TERMINAL_STATUSES = [
        'completed', 'failed', 'cancelled', 'expired', 'recovery_unsafe', 'event_backlog_limit',
    ];
    private const ACTIVE_TASK_STATUSES = ['starting', 'running', 'recovering', 'cancel_requested'];

    /* ================= 回合生命周期 ================= */

    /** AgentEngine::execute 入口：生成回合锁 token 并写入 turnOpts。 */
    public static function beginTurn(array &$turnOpts): string
    {
        $token = 'turn-' . bin2hex(random_bytes(10));
        $turnOpts['file_lock_token'] = $token;
        return $token;
    }

    /** AgentEngine::execute finally：强制硬编码释放本回合全部持锁 */
    public static function endTurn(string $token): void
    {
        if ($token === '') {
            return;
        }
        try {
            self::releaseAll($token);
        } catch (\Throwable) {
        }
    }

    /* ================= 锁操作 ================= */

    /**
     * 申请文件锁（阻塞直到拿到）。返回规范化路径。
     * @param array $ctx {token,session_id,label,heartbeat,flow_id,node_key}
     */
    public static function acquire(string $path, array $ctx = []): string
    {
        $full = self::normalizePath($path);
        $hash = self::pathHash($full);
        $token = (string)($ctx['token'] ?? '');
        $sessionId = (int)($ctx['session_id'] ?? 0);
        if ($token === '') {
            // 无回合上下文（测试/直调）：一次性 token，调用方负责 finally 释放
            $token = 'adhoc-' . getmypid() . '-' . bin2hex(random_bytes(6));
        }
        $nodeRef = self::resolveNodeRef($sessionId, $ctx);
        $holderTaskId = self::probeOwnTaskId($sessionId);

        if (self::heldByToken($hash, $token)) {
            return $full; // 同 token 重入幂等
        }

        $waitStart = null;
        $flagged5 = false;
        $flagged30 = false;
        $lastBeat = microtime(true);
        $verifyLogged = false;

        while (true) {
            $row = self::loadHeldLock($hash);
            if ($row === null || (string)($row['holder_token'] ?? '') === $token) {
                self::insertLock($hash, $full, $token, $sessionId, $ctx, $nodeRef, $holderTaskId);
                self::event($hash, $full, 'acquire', $token, $sessionId,
                    'label=' . (string)($ctx['label'] ?? $full));
                if ($waitStart !== null) {
                    self::resolveAnomaliesForPath($hash);
                }
                return $full;
            }

            // 被他人持锁：先验死
            if (!self::isHolderAlive($row)) {
                self::releaseRow($row, 'stale_release', $token, $sessionId);
                continue;
            }

            // 存活 → 等待（心跳续约防 runner 租约过期；停止请求异常向上抛）
            if ($waitStart === null) {
                $waitStart = microtime(true);
                self::event($hash, $full, 'wait_start', $token, $sessionId,
                    'holder=' . (string)($row['holder_label'] ?? ''));
            }
            $waited = microtime(true) - $waitStart;

            $hb = $ctx['heartbeat'] ?? null;
            if (is_callable($hb) && microtime(true) - $lastBeat >= self::HEARTBEAT_EVERY) {
                $lastBeat = microtime(true);
                $hb();
            }

            if (!$flagged5 && $waited >= self::WAIT_5M) {
                $flagged5 = true;
                self::markWaitAnomaly($hash, $full, AgentFileLockAnomaly::KIND_WAIT_5M,
                    $token, $sessionId, $row, (int)$waited);
                self::event($hash, $full, 'wait_5m', $token, $sessionId,
                    'holder=' . (string)($row['holder_token'] ?? '')
                    . ' waited=' . (int)$waited . 's ——已标记异常，等待方/下一智能体将复核持锁方');
            } elseif ($flagged5 && !$verifyLogged) {
                // 「下一次智能体验证」：首次复核存活结论落 verify 事件
                $verifyLogged = true;
                self::verifyAnomaly($hash, $token, $sessionId, $row, true);
                self::event($hash, $full, 'verify', $token, $sessionId, 'holder_alive=1 recheck=ok');
            }

            if (!$flagged30 && $waited >= self::WAIT_30M) {
                $flagged30 = true;
                self::markWaitAnomaly($hash, $full, AgentFileLockAnomaly::KIND_ABNORMAL_30M,
                    $token, $sessionId, $row, (int)$waited);
                self::event($hash, $full, 'abnormal_30m', $token, $sessionId,
                    'holder=' . (string)($row['holder_token'] ?? '')
                    . ' waited=' . (int)$waited . 's');
                self::markNodesAbnormal($hash, $full, $token, $sessionId, $row, $nodeRef, (int)$waited);
            }

            SchedulerSystem::usleep(self::POLL_USEC);
        }
    }

    /** 强制释放：回合结束释放该 token 全部持锁 */
    public static function releaseAll(string $token): int
    {
        if ($token === '') {
            return 0;
        }
        $count = 0;
        foreach (self::locksByToken($token) as $row) {
            self::releaseRow($row, 'release', $token, (int)($row['holder_session_id'] ?? 0));
            $count++;
        }
        return $count;
    }

    public static function release(string $path, string $token): bool
    {
        $hash = self::pathHash(self::normalizePath($path));
        $row = self::loadHeldLock($hash);
        if ($row !== null && (string)($row['holder_token'] ?? '') === $token) {
            self::releaseRow($row, 'release', $token, 0);
            return true;
        }
        return false;
    }

    /** 当前持锁列表（排障/画布用） */
    public static function heldLocks(): array
    {
        $out = [];
        try {
            $rows = ObjectManager::getInstance(AgentFileLock::class)->reset()
                ->where(AgentFileLock::schema_fields_STATE, AgentFileLock::STATE_HELD)
                ->order(AgentFileLock::schema_fields_ACQUIRED_AT, 'ASC')
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (is_array($r)) {
                    $out[] = $r;
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /* ================= 死活判定 ================= */

    /**
     * 持锁方进程是否还活着。true=活（继续等），false=死（可夺锁）。
     * @param array<string,mixed> $row file_locks 行
     */
    public static function isHolderAlive(array $row): bool
    {
        $sid = (int)($row['holder_session_id'] ?? 0);
        $taskId = (string)($row['holder_task_id'] ?? '');
        $pid = (int)($row['holder_pid'] ?? 0);

        // ① runtime 任务主信号
        if ($taskId !== '') {
            $task = self::loadTaskById($taskId);
            if ($task === null) {
                return false;
            }
            $status = (string)($task['status'] ?? '');
            if (in_array($status, self::TERMINAL_STATUSES, true)) {
                return false; // 回合终态 → 锁泄漏 → 死
            }
            if (self::taskHeartbeatFresh($task)) {
                return true;
            }
            return self::pidAlive($pid); // 非终态但心跳过期：恢复中或已死，pid 兜底
        }

        // ② 会话活动信号（同步请求路径 / 新会话首回合无 task_id）
        if ($sid > 0 && self::sessionActivityFresh($sid)) {
            return true;
        }

        // ③ pid 保守兜底
        return self::pidAlive($pid);
    }

    /* ---------- 死活判定原语 ---------- */

    /** @return array<string,mixed>|null runtime task 行（select assoc） */
    private static function loadTaskById(string $taskId): ?array
    {
        try {
            $rows = ObjectManager::getInstance(ResumableTask::class)->reset()
                ->where(ResumableTask::schema_fields_TASK_ID, $taskId)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (is_array($r) && $r !== []) {
                    return $r;
                }
            }
        } catch (\Throwable) {
        }
        return null;
    }

    /** @param array<string,mixed> $task */
    private static function taskHeartbeatFresh(array $task): bool
    {
        $hb = (string)($task['heartbeat_at'] ?? '');
        if ($hb === '') {
            return false;
        }
        $ts = strtotime($hb);
        return $ts !== false && (time() - $ts) <= self::TASK_HB_STALE;
    }

    private static function sessionActivityFresh(int $sessionId): bool
    {
        $meta = self::sessionMetadata($sessionId);
        if (($meta['activity_status'] ?? '') !== 'running') {
            return false;
        }
        return (time() - (int)($meta['activity_at'] ?? 0)) <= self::ACTIVITY_STALE;
    }

    private static function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if ($pid === getmypid()) {
            return true;
        }
        if (function_exists('posix_kill')) {
            try {
                return @posix_kill($pid, 0);
            } catch (\Throwable) {
                return true; // 验不出按存活（保守）
            }
        }
        $out = [];
        @exec('kill -0 ' . $pid . ' 2>/dev/null; echo $?', $out);
        return (string)($out[0] ?? '1') === '0';
    }

    /**
     * 获取锁时探测本会话当前活跃 runtime 任务（写入 holder_task_id）。
     * flow_run 会话走 metadata.flow_run_id→run.task_id；其余走 chat_turn input_json 匹配。
     */
    private static function probeOwnTaskId(int $sessionId): string
    {
        if ($sessionId <= 0) {
            return '';
        }
        try {
            // ① flow_run 会话：run.task_id 非终态即当前执行体
            $meta = self::sessionMetadata($sessionId);
            $runId = (int)($meta['flow_run_id'] ?? 0);
            if ($runId > 0) {
                $taskId = self::flowRunTaskId($runId);
                if ($taskId !== '' && self::taskNonTerminal($taskId)) {
                    return $taskId;
                }
            }
            // ② chat_turn：最新 running 任务里 input_json.turn.session_id 匹配
            $rows = ObjectManager::getInstance(ResumableTask::class)->reset()
                ->where(ResumableTask::schema_fields_TYPE_CODE, 'agent.chat_turn')
                ->where(ResumableTask::schema_fields_STATUS, 'running')
                ->order(ResumableTask::schema_fields_ID, 'DESC')
                ->limit(30)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $input = (string)($r['input_json'] ?? '');
                if (str_contains($input, '"session_id":' . $sessionId . ',')
                    || str_contains($input, '"session_id":' . $sessionId . '}')) {
                    return (string)($r['task_id'] ?? '');
                }
            }
        } catch (\Throwable) {
        }
        return '';
    }

    private static function flowRunTaskId(int $runId): string
    {
        $rows = ObjectManager::getInstance(AgentFlowRun::class)->reset()
            ->where(AgentFlowRun::schema_fields_RUN_ID, $runId)
            ->select()->fetchArray();
        foreach ((array)$rows as $r) {
            if (is_array($r) && $r !== []) {
                return (string)($r['task_id'] ?? '');
            }
        }
        return '';
    }

    private static function taskNonTerminal(string $taskId): bool
    {
        $task = self::loadTaskById($taskId);
        return $task !== null
            && in_array((string)($task['status'] ?? ''), self::ACTIVE_TASK_STATUSES, true);
    }

    /* ================= 节点归属 ================= */

    /**
     * 解析会话/回合对应的画布节点 {flow_id,node_key}；无节点上下文返回 null。
     * 优先 ctx.flow_id/node_key（flow_run 节点回合经 turnOpts 注入），其次 session.metadata.flow_scope。
     */
    private static function resolveNodeRef(int $sessionId, array $ctx): ?array
    {
        $flowId = (int)($ctx['flow_id'] ?? 0);
        $nodeKey = trim((string)($ctx['node_key'] ?? ''));
        if ($sessionId > 0) {
            $meta = self::sessionMetadata($sessionId);
            $fs = is_array($meta['flow_scope'] ?? null) ? $meta['flow_scope'] : [];
            if ($flowId <= 0) {
                $flowId = (int)($fs['flow_id'] ?? 0);
            }
            if ($nodeKey === '') {
                $nodeKey = trim((string)($fs['node_key'] ?? ''));
            }
            if ($flowId <= 0) {
                $runId = (int)($meta['flow_run_id'] ?? 0);
                if ($runId > 0) {
                    $rows = ObjectManager::getInstance(AgentFlowRun::class)->reset()
                        ->where(AgentFlowRun::schema_fields_RUN_ID, $runId)
                        ->select()->fetchArray();
                    foreach ((array)$rows as $r) {
                        if (is_array($r)) {
                            $flowId = (int)($r['flow_id'] ?? 0);
                            break;
                        }
                    }
                }
            }
        }
        if ($flowId <= 0 || $nodeKey === '') {
            return null;
        }
        return ['flow_id' => $flowId, 'node_key' => $nodeKey];
    }

    private static function sessionMetadata(int $sessionId): array
    {
        try {
            $rows = ObjectManager::getInstance(AgentChatSession::class)->reset()
                ->where(AgentChatSession::schema_fields_SESSION_ID, $sessionId)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r) || $r === []) {
                    continue;
                }
                $raw = $r['metadata'] ?? '{}';
                $meta = is_string($raw) ? (json_decode($raw, true) ?: []) : (array)$raw;
                return is_array($meta) ? $meta : [];
            }
        } catch (\Throwable) {
        }
        return [];
    }

    /* ================= 异常标记 ================= */

    /** >5min：锁异常落表（pending），后续智能体 acquire 复核 */
    private static function markWaitAnomaly(string $hash, string $path, string $kind,
        string $waiterToken, int $waiterSid, array $holderRow, int $waited): void
    {
        try {
            $now = time();
            $existing = self::firstRow(ObjectManager::getInstance(AgentFileLockAnomaly::class)->reset()
                ->where(AgentFileLockAnomaly::schema_fields_PATH_HASH, $hash)
                ->where(AgentFileLockAnomaly::schema_fields_KIND, $kind)
                ->where(AgentFileLockAnomaly::schema_fields_WAITER_TOKEN, $waiterToken)
                ->select()->fetchArray());
            if ($existing !== null) {
                self::updateById(AgentFileLockAnomaly::class, (int)$existing['anomaly_id'], [
                    'waited_seconds' => $waited,
                    'status' => AgentFileLockAnomaly::STATUS_PENDING,
                    'updated_at' => $now,
                ]);
                return;
            }
            self::insertRow(AgentFileLockAnomaly::class, [
                'path_hash' => $hash,
                'path' => $path,
                'kind' => $kind,
                'waiter_token' => $waiterToken,
                'waiter_session_id' => $waiterSid,
                'holder_token' => (string)($holderRow['holder_token'] ?? ''),
                'holder_session_id' => (int)($holderRow['holder_session_id'] ?? 0),
                'waited_seconds' => $waited,
                'status' => AgentFileLockAnomaly::STATUS_PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
        }
    }

    /** 存活复核结论回写异常行 */
    private static function verifyAnomaly(string $hash, string $waiterToken, int $waiterSid, array $holderRow, bool $alive): void
    {
        try {
            $rows = ObjectManager::getInstance(AgentFileLockAnomaly::class)->reset()
                ->where(AgentFileLockAnomaly::schema_fields_PATH_HASH, $hash)
                ->where(AgentFileLockAnomaly::schema_fields_WAITER_TOKEN, $waiterToken)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r) || ($r['status'] ?? '') !== AgentFileLockAnomaly::STATUS_PENDING) {
                    continue;
                }
                $detail = json_decode((string)($r['detail'] ?? ''), true) ?: [];
                $verifies = is_array($detail['verify'] ?? null) ? $detail['verify'] : [];
                $verifies[] = ['at' => time(), 'by_session' => $waiterSid, 'holder_alive' => $alive ? 1 : 0];
                $detail['verify'] = $verifies;
                $patch = [
                    'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                    'updated_at' => time(),
                ];
                if ($alive) {
                    $patch['status'] = AgentFileLockAnomaly::STATUS_VERIFIED;
                }
                self::updateById(AgentFileLockAnomaly::class, (int)($r['anomaly_id'] ?? 0), $patch);
            }
        } catch (\Throwable) {
        }
    }

    /** 等待结束：该路径全部锁异常了结 + 画布节点异常同步了结 */
    private static function resolveAnomaliesForPath(string $hash): void
    {
        try {
            $now = time();
            $rows = ObjectManager::getInstance(AgentFileLockAnomaly::class)->reset()
                ->where(AgentFileLockAnomaly::schema_fields_PATH_HASH, $hash)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r) || ($r['status'] ?? '') === AgentFileLockAnomaly::STATUS_RESOLVED) {
                    continue;
                }
                self::updateById(AgentFileLockAnomaly::class, (int)($r['anomaly_id'] ?? 0), [
                    'status' => AgentFileLockAnomaly::STATUS_RESOLVED,
                    'resolved_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        } catch (\Throwable) {
        }
        self::resolveNodeAnomaliesForPath($hash);
    }

    /**
     * >30min：等待方与持锁方的画布节点都标异常（画布 ⚠ 可见）。
     * 双方都能解析出节点才标；纯会话级异常已由 file_lock_anomaly 留痕。
     */
    private static function markNodesAbnormal(string $hash, string $path, string $waiterToken,
        int $waiterSid, array $holderRow, ?array $waiterNode, int $waited): void
    {
        $base = [
            'path' => $path,
            'path_hash' => $hash,
            'waited_seconds' => $waited,
            'at' => time(),
            'waiter_session_id' => $waiterSid,
            'holder_session_id' => (int)($holderRow['holder_session_id'] ?? 0),
        ];
        if ($waiterNode !== null) {
            self::upsertNodeAnomaly($waiterNode['flow_id'], $waiterNode['node_key'], $base + ['side' => 'waiter']);
        }
        $hFlow = (int)($holderRow['holder_flow_id'] ?? 0);
        $hNode = (string)($holderRow['holder_node_key'] ?? '');
        if ($hFlow > 0 && $hNode !== '') {
            self::upsertNodeAnomaly($hFlow, $hNode, $base + ['side' => 'holder']);
        }
        self::event($hash, $path, 'node_flag', $waiterToken, $waiterSid,
            'waiter_node=' . ($waiterNode['node_key'] ?? '-') . '@' . ($waiterNode['flow_id'] ?? 0)
            . ' holder_node=' . $hNode . '@' . $hFlow);
    }

    private static function upsertNodeAnomaly(int $flowId, string $nodeKey, array $detail): void
    {
        if ($flowId <= 0 || $nodeKey === '') {
            return;
        }
        try {
            $now = time();
            $detailJson = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $existing = self::firstRow(ObjectManager::getInstance(AgentNodeAnomaly::class)->reset()
                ->where(AgentNodeAnomaly::schema_fields_FLOW_ID, $flowId)
                ->where(AgentNodeAnomaly::schema_fields_NODE_KEY, $nodeKey)
                ->where(AgentNodeAnomaly::schema_fields_KIND, AgentNodeAnomaly::KIND_FILELOCK)
                ->where(AgentNodeAnomaly::schema_fields_STATUS, AgentNodeAnomaly::STATUS_OPEN)
                ->select()->fetchArray());
            if ($existing !== null) {
                self::updateById(AgentNodeAnomaly::class, (int)$existing['anomaly_id'], [
                    'detail' => $detailJson,
                    'updated_at' => $now,
                ]);
                return;
            }
            self::insertRow(AgentNodeAnomaly::class, [
                'flow_id' => $flowId,
                'node_key' => $nodeKey,
                'kind' => AgentNodeAnomaly::KIND_FILELOCK,
                'detail' => $detailJson,
                'status' => AgentNodeAnomaly::STATUS_OPEN,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
        }
    }

    /** 锁等待结束 → 了结该路径的画布节点异常（detail.path_hash 匹配） */
    private static function resolveNodeAnomaliesForPath(string $hash): void
    {
        try {
            $now = time();
            $rows = ObjectManager::getInstance(AgentNodeAnomaly::class)->reset()
                ->where(AgentNodeAnomaly::schema_fields_KIND, AgentNodeAnomaly::KIND_FILELOCK)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r) || ($r['status'] ?? '') !== AgentNodeAnomaly::STATUS_OPEN) {
                    continue;
                }
                $detail = json_decode((string)($r['detail'] ?? ''), true);
                if (!is_array($detail) || (string)($detail['path_hash'] ?? '') !== $hash) {
                    continue;
                }
                self::updateById(AgentNodeAnomaly::class, (int)($r['anomaly_id'] ?? 0), [
                    'status' => AgentNodeAnomaly::STATUS_RESOLVED,
                    'resolved_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        } catch (\Throwable) {
        }
    }

    /** 画布用：某流程的 open 节点异常列表 */
    public static function openNodeAnomalies(int $flowId): array
    {
        $out = [];
        if ($flowId <= 0) {
            return $out;
        }
        try {
            $rows = ObjectManager::getInstance(AgentNodeAnomaly::class)->reset()
                ->where(AgentNodeAnomaly::schema_fields_FLOW_ID, $flowId)
                ->where(AgentNodeAnomaly::schema_fields_STATUS, AgentNodeAnomaly::STATUS_OPEN)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $detail = json_decode((string)($r['detail'] ?? ''), true);
                $out[] = [
                    'anomaly_id' => (int)($r['anomaly_id'] ?? 0),
                    'flow_id' => $flowId,
                    'node_key' => (string)($r['node_key'] ?? ''),
                    'kind' => (string)($r['kind'] ?? ''),
                    'detail' => is_array($detail) ? $detail : [],
                    'updated_at' => (int)($r['updated_at'] ?? 0),
                ];
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /* ================= 持久化原语 ================= */

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') {
            return $path;
        }
        if (!str_starts_with($path, '/')) {
            $path = (getcwd() ?: (defined('BP') ? BP : '/')) . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        $real = realpath($norm);
        return $real !== false ? str_replace('\\', '/', $real) : $norm;
    }

    private static function pathHash(string $path): string
    {
        return hash('sha256', $path);
    }

    /** fetchArray 首行（assoc） */
    private static function firstRow(array $rows): ?array
    {
        foreach ($rows as $r) {
            if (is_array($r) && $r !== []) {
                return $r;
            }
        }
        return null;
    }

    /** 通用按主键 update（模型 hydrate → setData → save） */
    private static function updateById(string $modelClass, int $id, array $patch): void
    {
        if ($id <= 0 || $patch === []) {
            return;
        }
        $pk = $modelClass === AgentFileLock::class ? 'lock_id'
            : ($modelClass === AgentFileLockAnomaly::class ? 'anomaly_id' : 'anomaly_id');
        $m = clone ObjectManager::getInstance($modelClass);
        $m->reset()->clearQuery()->where($pk, $id)->find()->fetch();
        if (!$m->getId()) {
            return;
        }
        foreach ($patch as $field => $value) {
            $m->setData($field, $value);
        }
        $m->save();
    }

    /** 通用 insert（clearData → setData → save） */
    private static function insertRow(string $modelClass, array $data): void
    {
        $m = clone ObjectManager::getInstance($modelClass);
        $m->clearData();
        foreach ($data as $field => $value) {
            $m->setData($field, $value);
        }
        $m->save();
    }

    private static function loadHeldLock(string $hash): ?array
    {
        try {
            return self::firstRow(ObjectManager::getInstance(AgentFileLock::class)->reset()
                ->where(AgentFileLock::schema_fields_PATH_HASH, $hash)
                ->where(AgentFileLock::schema_fields_STATE, AgentFileLock::STATE_HELD)
                ->select()->fetchArray());
        } catch (\Throwable) {
            return null;
        }
    }

    private static function heldByToken(string $hash, string $token): bool
    {
        $row = self::loadHeldLock($hash);
        return $row !== null && (string)($row['holder_token'] ?? '') === $token;
    }

    private static function insertLock(string $hash, string $path, string $token, int $sessionId,
        array $ctx, ?array $nodeRef, string $holderTaskId): void
    {
        $now = time();
        // path_hash 唯一：复用既有行（含 released 历史行）避免唯一键冲突
        $probe = self::firstRow(ObjectManager::getInstance(AgentFileLock::class)->reset()
            ->where(AgentFileLock::schema_fields_PATH_HASH, $hash)
            ->select()->fetchArray());
        $label = trim((string)($ctx['label'] ?? ''));
        if ($label === '') {
            $label = $sessionId > 0 ? 'session#' . $sessionId : 'adhoc';
        }
        if ($probe !== null) {
            self::updateById(AgentFileLock::class, (int)($probe['lock_id'] ?? 0), [
                'path' => $path,
                'holder_token' => $token,
                'holder_session_id' => $sessionId,
                'holder_label' => mb_substr($label, 0, 191),
                'holder_pid' => getmypid(),
                'holder_task_id' => $holderTaskId,
                'holder_flow_id' => (int)($nodeRef['flow_id'] ?? 0),
                'holder_node_key' => (string)($nodeRef['node_key'] ?? ''),
                'state' => AgentFileLock::STATE_HELD,
                'acquired_at' => $now,
                'released_at' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            return;
        }
        self::insertRow(AgentFileLock::class, [
            'path_hash' => $hash,
            'path' => $path,
            'holder_token' => $token,
            'holder_session_id' => $sessionId,
            'holder_label' => mb_substr($label, 0, 191),
            'holder_pid' => getmypid(),
            'holder_task_id' => $holderTaskId,
            'holder_flow_id' => (int)($nodeRef['flow_id'] ?? 0),
            'holder_node_key' => (string)($nodeRef['node_key'] ?? ''),
            'state' => AgentFileLock::STATE_HELD,
            'acquired_at' => $now,
            'released_at' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return list<array<string,mixed>> */
    private static function locksByToken(string $token): array
    {
        $out = [];
        try {
            $rows = ObjectManager::getInstance(AgentFileLock::class)->reset()
                ->where(AgentFileLock::schema_fields_HOLDER_TOKEN, $token)
                ->where(AgentFileLock::schema_fields_STATE, AgentFileLock::STATE_HELD)
                ->select()->fetchArray();
            foreach ((array)$rows as $r) {
                if (is_array($r) && $r !== []) {
                    $out[] = $r;
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    private static function releaseRow(array $row, string $kind, string $actorToken, int $actorSid): void
    {
        try {
            $lockId = (int)($row['lock_id'] ?? 0);
            $hash = (string)($row['path_hash'] ?? '');
            $path = (string)($row['path'] ?? '');
            if ($lockId > 0) {
                self::updateById(AgentFileLock::class, $lockId, [
                    'state' => AgentFileLock::STATE_RELEASED,
                    'released_at' => time(),
                    'updated_at' => time(),
                ]);
            }
            if ($hash !== '') {
                self::event($hash, $path, $kind, $actorToken, $actorSid,
                    'holder=' . (string)($row['holder_token'] ?? ''));
                self::resolveAnomaliesForPath($hash);
            }
        } catch (\Throwable) {
        }
    }

    private static function event(string $hash, string $path, string $kind, string $actorToken, int $actorSid, string $detail): void
    {
        try {
            self::insertRow(AgentFileLockEvent::class, [
                'path_hash' => $hash,
                'path' => $path,
                'kind' => $kind,
                'actor_token' => $actorToken,
                'actor_session_id' => $actorSid,
                'detail' => mb_substr($detail, 0, 800),
                'created_at' => time(),
            ]);
        } catch (\Throwable) {
            // 事件写入失败不阻塞锁流程
        }
    }
}
