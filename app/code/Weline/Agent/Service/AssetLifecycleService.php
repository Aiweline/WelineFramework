<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Framework\Manager\ObjectManager;

/**
 * 会话/流程资产生命周期治理（spec: doc/开发/spec/session-asset-lifecycle.md）
 *
 * 三块职责：
 *  1) 实体删除联动——用户删除会话/流程时按 with_assets 双路径处理关联产物：
 *     级联物理删除 OR 保留并写孤儿快照（origin_type/origin_label/origin_deleted_at）。
 *  2) 流程执行日志级联——flow_run/node_run 随流程实体一并物理删除（非用户资产）。
 *  3) 会话定期 GC——purgeExpiredSessions 物理清理过期 deleted/archived 会话+消息+孤儿消息。
 */
class AssetLifecycleService
{
    public const DELETED_RETENTION_DAYS = 30;
    public const ARCHIVED_RETENTION_DAYS = 90;
    public const PURGE_LIMIT = 500;
    /**
     * BUG-289：机器会话清扫的 idle 窗口。流程/调度会话本应终态即归档，
     * 本清扫是孤儿兜底（runner 被杀来不及归档）+ 存量回填。7 天足够
     * 覆盖最长运行窗口（单次运行以小时计），且远短于归档 90 天物理清理期。
     */
    public const MACHINE_IDLE_DAYS = 7;
    /** 单次清扫批量上限：存量回填多轮 cron 消化，防单轮长事务 */
    public const SWEEP_LIMIT = 800;
    /**
     * BUG-362：浅层人类会话同窗归档。实证（2026-12-04）：web active 2031 个 7d 未动中
     * 机器仅 14 个，其余 1993 个是 message_count≤2 的测试/试聊遗弃会话——按 spec「永不
     * 自动删除」不误伤实质资产的原则，只对浅层会话（≤2 条消息）套用机器同等待遇；
     * 实质会话（>2 条消息）人类资产永不自动归档，因为归档虽是可逆动作，但会改变用户
     * 在会话列表的位置感知，深度会话可能承载用户想回头再看的价值。复活通道不变：
     * 用户在归档会话里发消息自动归位（BUG-290），误伤面仅是列表位置。
     */
    public const SHALLOW_HUMAN_MAX_MESSAGES = 2;

    /* ================= 1) 实体删除联动 ================= */

    /**
     * 会话删除联动：ref_type=session 产物按 with_assets 双路径处理。
     * @return array{deleted:int,orphaned:int}
     */
    public function handleSessionDeleted(int $sessionId, bool $withAssets, string $sessionTitle): array
    {
        if ($sessionId <= 0) {
            return ['deleted' => 0, 'orphaned' => 0];
        }
        $rows = $this->deliverableRows(AgentDeliverable::REF_SESSION, (string)$sessionId);
        return $this->applyAssetChoice($rows, $withAssets, AgentDeliverable::ORIGIN_SESSION, $sessionTitle);
    }

    /**
     * 流程删除联动：节点产物（ref_type=node, ref_id='{run_id}:{node_key}'）按 with_assets 双路径处理。
     * 必须在 cascadeFlowRuns 之前调用——ref_id 解析依赖 run_id 清单。
     * @return array{deleted:int,orphaned:int}
     */
    public function handleFlowDeleted(int $flowId, bool $withAssets, string $flowName): array
    {
        if ($flowId <= 0) {
            return ['deleted' => 0, 'orphaned' => 0];
        }
        $runIds = $this->flowRunIds($flowId);
        if ($runIds === []) {
            return ['deleted' => 0, 'orphaned' => 0];
        }
        // ref_id 前缀匹配 '{run_id}:' —— 逐 run 合并，避免 LIKE 注入与误配
        $rows = [];
        foreach ($runIds as $runId) {
            foreach ($this->deliverableRowsByRefIdPrefix(AgentDeliverable::REF_NODE, $runId . ':') as $row) {
                $rows[(int)$row[AgentDeliverable::schema_fields_DELIVERABLE_ID]] = $row;
            }
        }
        return $this->applyAssetChoice(array_values($rows), $withAssets, AgentDeliverable::ORIGIN_FLOW, $flowName);
    }

    /**
     * 流程执行日志级联：node_run + flow_run 物理删除。
     * 执行日志不是用户资产——流程实体删除后它们不可展示且无意义，一律随删。
     * @return array{flow_runs:int,node_runs:int}
     */
    public function cascadeFlowRuns(int $flowId): array
    {
        if ($flowId <= 0) {
            return ['flow_runs' => 0, 'node_runs' => 0];
        }
        $runIds = $this->flowRunIds($flowId);
        $nodeRuns = 0;
        if ($runIds !== []) {
            // node_run 按 flow_id 直接命中（模型自带 flow_id 列，无需 IN 子查询）
            $nodeRows = ObjectManager::getInstance(AgentFlowNodeRun::class)
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->select()
                ->fetchArray();
            $nodeRuns = is_array($nodeRows) ? count($nodeRows) : 0;
            ObjectManager::getInstance(AgentFlowNodeRun::class)
                ->reset()->clearQuery()
                ->where(AgentFlowNodeRun::schema_fields_FLOW_ID, $flowId)
                ->delete()
                ->fetch();
        }
        $runRows = ObjectManager::getInstance(AgentFlowRun::class)
            ->reset()->clearQuery()
            ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
            ->select()
            ->fetchArray();
        $flowRuns = is_array($runRows) ? count($runRows) : 0;
        if ($flowRuns > 0) {
            ObjectManager::getInstance(AgentFlowRun::class)
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
                ->delete()
                ->fetch();
        }
        return ['flow_runs' => $flowRuns, 'node_runs' => $nodeRuns];
    }

    /* ================= 2) 会话定期 GC ================= */

    /**
     * 会话 GC 主体：物理清理过期 deleted/archived 会话（含消息）+ 孤儿消息。
     * active 会话永不触碰。单轮上限 PURGE_LIMIT 防历史脏数据拖垮 cron。
     * @return array{purged_deleted:int,purged_archived:int,purged_messages:int,orphan_messages:int}
     */
    public function purgeExpiredSessions(): array
    {
        $now = time();
        $out = ['purged_deleted' => 0, 'purged_archived' => 0, 'purged_messages' => 0, 'orphan_messages' => 0];

        foreach ([
            'purged_deleted' => [AgentChatSession::STATUS_DELETED, $now - self::DELETED_RETENTION_DAYS * 86400],
            'purged_archived' => [AgentChatSession::STATUS_ARCHIVED, $now - self::ARCHIVED_RETENTION_DAYS * 86400],
        ] as $counter => [$status, $before]) {
            $ids = $this->expiredSessionIds($status, $before);
            foreach ($ids as $sid) {
                $out['purged_messages'] += $this->purgeSessionMessages($sid);
                ObjectManager::getInstance(AgentChatSession::class)
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_SESSION_ID, $sid)
                    ->delete()
                    ->fetch();
                $out[$counter]++;
            }
        }

        // 孤儿消息：session_id 无对应会话行（历史硬删残留）。NOT IN 子查询——
        // 消息表体量可控（万级），分批 LIMIT 收口
        $orphanIds = $this->orphanMessageSessionIds();
        foreach ($orphanIds as $sid) {
            $out['orphan_messages'] += $this->purgeSessionMessages($sid);
        }

        return $out;
    }

    /**
     * BUG-289 机器会话清扫：机器产会话（调度/流程运行）idle 超窗后批量归档，
     * 接通归档→GC 物理清理的生命周期管道。判据与豁免：
     *  1) metadata 含 "machine":true 标记（新产调度/流程会话显式打标）；
     *  2) 存量回填：metadata 含 flow_run_id 或 context_id 前缀 flow_run_/orgroute_escalate
     *     ——两者语义都是机器运行工件，非用户资产；
     *  3) flow_canvas: 前缀豁免——画布助手会话是用户手动驱动的工作上下文；
     *  4) agent_instance: 前缀豁免——实例会话设计语义就是长周期跨任务连续。
     * 复活通道天然存在：用户在任何归档会话里发消息自动归位（BUG-290），
     * 因此误伤面只有「列表里换个位置」，无数据/可用性损失。
     */
    public function sweepIdleMachineSessions(): int
    {
        $before = time() - self::MACHINE_IDLE_DAYS * 86400;
        // 游标分批全表扫描而非 LIMIT 封顶——封顶扫描致命的「够不到」病灶：
        // 最早 N 行若是非机器会话（PHP 侧滤掉），游标永不前进，深部机器行
        // 每轮重复扫描前 N 行而永远轮不到（实证 2614 活跃会话中前 800 行全非机器）。
        $ids = [];
        $lastId = 0;
        $batchSize = 1000;
        for ($round = 0; $round < 20; $round++) {
            $rows = ObjectManager::getInstance(AgentChatSession::class)
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_SESSION_ID, $lastId, '>')
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->where(AgentChatSession::schema_fields_UPDATED_AT, $before, '<')
                ->order(AgentChatSession::schema_fields_SESSION_ID, 'ASC')
                ->limit($batchSize)
                ->select(
                    AgentChatSession::schema_fields_SESSION_ID . ','
                    . AgentChatSession::schema_fields_CONTEXT_ID . ','
                    . AgentChatSession::schema_fields_METADATA . ','
                    . AgentChatSession::schema_fields_MESSAGE_COUNT
                )
                ->fetchArray();
            $rows = array_values(array_filter((array)$rows, 'is_array'));
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $sid = (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0);
                $lastId = max($lastId, $sid);
                if ($sid <= 0) {
                    continue;
                }
                $ctx = (string)($row[AgentChatSession::schema_fields_CONTEXT_ID] ?? '');
                if (str_starts_with($ctx, 'flow_canvas:') || str_starts_with($ctx, 'agent_instance:')) {
                    continue;
                }
                $meta = (string)($row[AgentChatSession::schema_fields_METADATA] ?? '');
                $isMachine = str_contains($meta, '"machine":true')
                    || str_contains($meta, 'flow_run_id')
                    || str_starts_with($ctx, 'flow_run_')
                    || str_starts_with($ctx, 'orgroute_escalate');
                // BUG-362：浅层人类会话同等待遇——message_count 以缓存列为准（该列
                // 由消息写入路径维护，与消息表实数在常规路径下一致；偶发漂移按浅层
                // 方向误判（把深会话漏归），不会反向误伤（浅归深），漏归下轮再扫）。
                $messageCount = (int)($row[AgentChatSession::schema_fields_MESSAGE_COUNT] ?? 0);
                $isShallowHuman = !$isMachine && $messageCount <= self::SHALLOW_HUMAN_MAX_MESSAGES;
                if ($isMachine || $isShallowHuman) {
                    $ids[] = $sid;
                }
            }
            if (count($rows) < $batchSize) {
                break;
            }
        }
        if ($ids === []) {
            return 0;
        }
        ObjectManager::getInstance(AgentChatSession::class)
            ->reset()->clearQuery()
            ->where(AgentChatSession::schema_fields_SESSION_ID, $ids, 'IN')
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->update([AgentChatSession::schema_fields_STATUS => AgentChatSession::STATUS_ARCHIVED])
            ->fetch();
        return count($ids);
    }

    /* ================= 内部 ================= */

    /** @return list<int> */
    private function flowRunIds(int $flowId): array
    {
        $rows = ObjectManager::getInstance(AgentFlowRun::class)
            ->reset()->clearQuery()
            ->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId)
            ->select()
            ->fetchArray();
        $ids = [];
        foreach ((array)$rows as $row) {
            if (is_array($row) && (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0) > 0) {
                $ids[] = (int)$row[AgentFlowRun::schema_fields_RUN_ID];
            }
        }
        return $ids;
    }

    /** @return list<array<string,mixed>> */
    private function deliverableRows(string $refType, string $refId): array
    {
        $rows = ObjectManager::getInstance(AgentDeliverable::class)
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_REF_TYPE, $refType)
            ->where(AgentDeliverable::schema_fields_REF_ID, $refId)
            ->select()
            ->fetchArray();
        return array_values(array_filter((array)$rows, 'is_array'));
    }

    /** @return list<array<string,mixed>> */
    private function deliverableRowsByRefIdPrefix(string $refType, string $refIdPrefix): array
    {
        $rows = ObjectManager::getInstance(AgentDeliverable::class)
            ->reset()->clearQuery()
            ->where(AgentDeliverable::schema_fields_REF_TYPE, $refType)
            ->where(AgentDeliverable::schema_fields_REF_ID, $refIdPrefix . '%', 'LIKE')
            ->select()
            ->fetchArray();
        return array_values(array_filter((array)$rows, 'is_array'));
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{deleted:int,orphaned:int}
     */
    private function applyAssetChoice(array $rows, bool $withAssets, string $originType, string $originLabel): array
    {
        $out = ['deleted' => 0, 'orphaned' => 0];
        if ($rows === []) {
            return $out;
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row[AgentDeliverable::schema_fields_DELIVERABLE_ID];
        }
        if ($withAssets) {
            ObjectManager::getInstance(AgentDeliverable::class)
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, $ids, 'IN')
                ->delete()
                ->fetch();
            $out['deleted'] = count($ids);
            return $out;
        }
        // 保留：写孤儿快照（只写一次——已被快照过的不覆盖原始来源标签）
        foreach ($rows as $row) {
            if ((int)($row[AgentDeliverable::schema_fields_ORIGIN_DELETED_AT] ?? 0) > 0) {
                continue;
            }
            ObjectManager::getInstance(AgentDeliverable::class)
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_DELIVERABLE_ID, (int)$row[AgentDeliverable::schema_fields_DELIVERABLE_ID])
                ->update([
                    AgentDeliverable::schema_fields_ORIGIN_TYPE => $originType,
                    AgentDeliverable::schema_fields_ORIGIN_LABEL => mb_substr($originLabel, 0, 255),
                    AgentDeliverable::schema_fields_ORIGIN_DELETED_AT => time(),
                ])
                ->fetch();
            $out['orphaned']++;
        }
        return $out;
    }

    /** @return list<int> */
    private function expiredSessionIds(string $status, int $updatedBefore): array
    {
        $rows = ObjectManager::getInstance(AgentChatSession::class)
            ->reset()->clearQuery()
            ->where(AgentChatSession::schema_fields_STATUS, $status)
            ->where(AgentChatSession::schema_fields_UPDATED_AT, $updatedBefore, '<')
            ->order(AgentChatSession::schema_fields_SESSION_ID, 'ASC')
            ->limit(self::PURGE_LIMIT)
            ->select()
            ->fetchArray();
        $ids = [];
        foreach ((array)$rows as $row) {
            if (is_array($row) && (int)($row[AgentChatSession::schema_fields_SESSION_ID] ?? 0) > 0) {
                $ids[] = (int)$row[AgentChatSession::schema_fields_SESSION_ID];
            }
        }
        return $ids;
    }

    /** 孤儿消息的 session_id 去重清单（消息表无对应会话行）。分批扫描防全表进内存。 */
    private function orphanMessageSessionIds(): array
    {
        $orphans = [];
        $checked = [];
        $lastId = 0;
        $batchSize = 2000;
        // 消息按主键游标分批，每批只投影 session_id 一列
        for ($round = 0; $round < 200; $round++) {
            $rows = ObjectManager::getInstance(AgentChatMessage::class)
                ->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_MESSAGE_ID, $lastId, '>')
                ->order(AgentChatMessage::schema_fields_MESSAGE_ID, 'ASC')
                ->limit($batchSize)
                ->select(AgentChatMessage::schema_fields_MESSAGE_ID . ',' . AgentChatMessage::schema_fields_SESSION_ID)
                ->fetchArray();
            $rows = array_values(array_filter((array)$rows, 'is_array'));
            if ($rows === []) {
                break;
            }
            $batchSids = [];
            foreach ($rows as $row) {
                $lastId = max($lastId, (int)($row[AgentChatMessage::schema_fields_MESSAGE_ID] ?? 0));
                $sid = (int)($row[AgentChatMessage::schema_fields_SESSION_ID] ?? 0);
                if ($sid > 0 && !isset($checked[$sid])) {
                    $batchSids[$sid] = true;
                }
            }
            // 每批新出现的 session_id 用一次 IN 查询判活
            foreach (array_keys($batchSids) as $sid) {
                $checked[$sid] = true;
                $alive = ObjectManager::getInstance(AgentChatSession::class)
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_SESSION_ID, $sid)
                    ->limit(1)
                    ->select(AgentChatSession::schema_fields_SESSION_ID)
                    ->fetchArray();
                if (!is_array($alive) || $alive === []) {
                    $orphans[] = $sid;
                }
            }
            if (count($rows) < $batchSize) {
                break;
            }
        }
        return $orphans;
    }

    private function purgeSessionMessages(int $sessionId): int
    {
        $rows = ObjectManager::getInstance(AgentChatMessage::class)
            ->reset()->clearQuery()
            ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
            ->select()
            ->fetchArray();
        $count = is_array($rows) ? count($rows) : 0;
        if ($count > 0) {
            ObjectManager::getInstance(AgentChatMessage::class)
                ->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
                ->delete()
                ->fetch();
        }
        return $count;
    }
}
