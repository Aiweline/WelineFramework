<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentMention;
use Weline\Framework\Manager\ObjectManager;

/**
 * @提及审计服务（mention-grouped-dispatch §5.6）
 *
 * 每次 @ 操作落一行 weline_agent_mention 证据；
 * 任务/队列执行完成后按 task_id 回填状态与时间。
 */
final class MentionAuditService
{
    /**
     * 建审计行（先 recorded，后按模式流转）。
     *
     * @param array{project_id?:int,session_id?:int,actor_role_id?:int,actor_agent_code?:string,
     *   actor_context?:string,target_type:string,target_role_id?:int,target_agent_code?:string,
     *   target_label?:string,delivery_mode?:string,task_id?:int,queue_id?:int,
     *   instance_session_id?:int,prompt?:string,mention_depth?:int} $data
     */
    public function record(array $data): int
    {
        try {
            $mention = clone ObjectManager::getInstance(AgentMention::class);
            $mention->clearData();
            $mention->setData(AgentMention::schema_fields_PROJECT_ID, (int)($data['project_id'] ?? 0));
            $mention->setData(AgentMention::schema_fields_SESSION_ID, (int)($data['session_id'] ?? 0));
            $mention->setData(AgentMention::schema_fields_ACTOR_ROLE_ID, (int)($data['actor_role_id'] ?? 0));
            $mention->setData(AgentMention::schema_fields_ACTOR_AGENT_CODE, (string)($data['actor_agent_code'] ?? ''));
            $mention->setData(AgentMention::schema_fields_ACTOR_CONTEXT, (string)($data['actor_context'] ?? ''));
            $mention->setData(AgentMention::schema_fields_CREATED_BY_TYPE, (string)($data['created_by_type'] ?? 'user'));
            $mention->setData(AgentMention::schema_fields_CREATED_BY_ID, (string)($data['created_by_id'] ?? ''));
            $mention->setData(AgentMention::schema_fields_TARGET_TYPE, (string)($data['target_type'] ?? ''));
            $mention->setData(AgentMention::schema_fields_TARGET_ROLE_ID, (int)($data['target_role_id'] ?? 0));
            $mention->setData(AgentMention::schema_fields_TARGET_AGENT_CODE, (string)($data['target_agent_code'] ?? ''));
            $mention->setData(AgentMention::schema_fields_TARGET_LABEL, (string)($data['target_label'] ?? ''));
            $mention->setData(AgentMention::schema_fields_DELIVERY_MODE, (string)($data['delivery_mode'] ?? ''));
            if (!empty($data['task_id'])) {
                $mention->setData(AgentMention::schema_fields_TASK_ID, (int)$data['task_id']);
            }
            if (!empty($data['queue_id'])) {
                $mention->setData(AgentMention::schema_fields_QUEUE_ID, (int)$data['queue_id']);
            }
            if (!empty($data['instance_session_id'])) {
                $mention->setData(AgentMention::schema_fields_INSTANCE_SESSION_ID, (int)$data['instance_session_id']);
            }
            $prompt = (string)($data['prompt'] ?? '');
            if ($prompt !== '') {
                $mention->setData(AgentMention::schema_fields_PROMPT_SHA256, hash('sha256', $prompt));
                $mention->setData(AgentMention::schema_fields_PROMPT_EXCERPT, mb_substr($prompt, 0, 500));
            }
            $mention->setData(AgentMention::schema_fields_STATUS, AgentMention::STATUS_RECORDED);
            $mention->setData(AgentMention::schema_fields_MENTION_DEPTH, (int)($data['mention_depth'] ?? 0));
            $mention->save();
            return (int)$mention->getId();
        } catch (\Throwable $e) {
            error_log('[MentionAuditService::record] ' . $e->getMessage());
            return 0;
        }
    }

    /** 状态流转（recorded→queued/running/done/failed/cancelled/guided/needs_context） */
    public function markStatus(int $mentionId, string $status, ?string $error = null): void
    {
        if ($mentionId <= 0) {
            return;
        }
        try {
            $mention = clone ObjectManager::getInstance(AgentMention::class);
            $mention->clearData()->load($mentionId);
            if (!$mention->getId()) {
                return;
            }
            $mention->setData(AgentMention::schema_fields_STATUS, $status);
            if ($status === AgentMention::STATUS_QUEUED || $status === AgentMention::STATUS_RUNNING) {
                $mention->setData(AgentMention::schema_fields_DISPATCHED_TIME, time());
            }
            if (in_array($status, [AgentMention::STATUS_DONE, AgentMention::STATUS_FAILED, AgentMention::STATUS_CANCELLED, AgentMention::STATUS_GUIDED, AgentMention::STATUS_NEEDS_CONTEXT], true)) {
                $mention->setData(AgentMention::schema_fields_FINISHED_TIME, time());
            }
            if ($error !== null && $error !== '') {
                $mention->setData(AgentMention::schema_fields_ERROR, mb_substr($error, 0, 2000));
            }
            $mention->save();
        } catch (\Throwable $e) {
            error_log('[MentionAuditService::markStatus] ' . $e->getMessage());
        }
    }

    /** 关联派单任务/队列/实例会话与 interrupt 受害者 */
    public function fillDispatch(int $mentionId, array $fields): void
    {
        if ($mentionId <= 0) {
            return;
        }
        try {
            $mention = clone ObjectManager::getInstance(AgentMention::class);
            $mention->clearData()->load($mentionId);
            if (!$mention->getId()) {
                return;
            }
            if (!empty($fields['task_id'])) {
                $mention->setData(AgentMention::schema_fields_TASK_ID, (int)$fields['task_id']);
            }
            if (!empty($fields['queue_id'])) {
                $mention->setData(AgentMention::schema_fields_QUEUE_ID, (int)$fields['queue_id']);
            }
            if (!empty($fields['instance_session_id'])) {
                $mention->setData(AgentMention::schema_fields_INSTANCE_SESSION_ID, (int)$fields['instance_session_id']);
            }
            if (isset($fields['interrupted_task_ids']) && is_array($fields['interrupted_task_ids'])) {
                $mention->setInterruptedTaskIds(array_map('intval', $fields['interrupted_task_ids']));
            }
            if (!empty($fields['status'])) {
                $mention->setData(AgentMention::schema_fields_STATUS, (string)$fields['status']);
                if (in_array($fields['status'], [AgentMention::STATUS_DONE, AgentMention::STATUS_FAILED, AgentMention::STATUS_CANCELLED, AgentMention::STATUS_GUIDED, AgentMention::STATUS_NEEDS_CONTEXT], true)) {
                    $mention->setData(AgentMention::schema_fields_FINISHED_TIME, time());
                }
            }
            $mention->save();
        } catch (\Throwable $e) {
            error_log('[MentionAuditService::fillDispatch] ' . $e->getMessage());
        }
    }

    /** 按 task_id 找 mention（执行完成回填用） */
    public function findByTaskId(int $taskId): ?AgentMention
    {
        if ($taskId <= 0) {
            return null;
        }
        try {
            $mention = clone ObjectManager::getInstance(AgentMention::class);
            $mention->reset()->clearQuery()
                ->where(AgentMention::schema_fields_TASK_ID, $taskId)
                ->order(AgentMention::schema_fields_MENTION_ID, 'DESC')
                ->limit(1)
                ->find()->fetch();
            return $mention->getId() ? $mention : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 审计查询（API 用）。
     *
     * @param array{project_id?:int,session_id?:int,target_role_id?:int,instance_session_id?:int,status?:string,created_by_type?:string,limit?:int} $filter
     * @return list<array<string,mixed>>
     */
    public function query(array $filter): array
    {
        try {
            $q = (clone ObjectManager::getInstance(AgentMention::class))
                ->reset()->clearQuery();
            if (!empty($filter['project_id'])) {
                $q->where(AgentMention::schema_fields_PROJECT_ID, (int)$filter['project_id']);
            }
            if (!empty($filter['session_id'])) {
                $q->where(AgentMention::schema_fields_SESSION_ID, (int)$filter['session_id']);
            }
            if (!empty($filter['target_role_id'])) {
                $q->where(AgentMention::schema_fields_TARGET_ROLE_ID, (int)$filter['target_role_id']);
            }
            if (!empty($filter['instance_session_id'])) {
                $q->where(AgentMention::schema_fields_INSTANCE_SESSION_ID, (int)$filter['instance_session_id']);
            }
            if (!empty($filter['status'])) {
                $q->where(AgentMention::schema_fields_STATUS, (string)$filter['status']);
            }
            if (!empty($filter['created_by_type'])) {
                $q->where(AgentMention::schema_fields_CREATED_BY_TYPE, (string)$filter['created_by_type']);
            }
            $limit = max(1, min(200, (int)($filter['limit'] ?? 100)));
            $rows = $q->order(AgentMention::schema_fields_MENTION_ID, 'DESC')
                ->limit($limit)
                ->select()->fetch()->toModels();

            $out = [];
            foreach ($rows as $m) {
                if (!$m instanceof AgentMention) {
                    continue;
                }
                $out[] = [
                    // toModels() 行模型 getId() 恒为 0，主键须取 mention_id 字段
                    'mention_id' => (int)$m->getData(AgentMention::schema_fields_MENTION_ID),
                    'project_id' => (int)$m->getData(AgentMention::schema_fields_PROJECT_ID),
                    'session_id' => (int)$m->getData(AgentMention::schema_fields_SESSION_ID),
                    'actor_role_id' => (int)$m->getData(AgentMention::schema_fields_ACTOR_ROLE_ID),
                    'actor_agent_code' => (string)$m->getData(AgentMention::schema_fields_ACTOR_AGENT_CODE),
                    'actor_context' => (string)$m->getData(AgentMention::schema_fields_ACTOR_CONTEXT),
                    'created_by_type' => (string)$m->getData(AgentMention::schema_fields_CREATED_BY_TYPE),
                    'created_by_id' => (string)$m->getData(AgentMention::schema_fields_CREATED_BY_ID),
                    'target_type' => (string)$m->getData(AgentMention::schema_fields_TARGET_TYPE),
                    'target_role_id' => (int)$m->getData(AgentMention::schema_fields_TARGET_ROLE_ID),
                    'target_agent_code' => (string)$m->getData(AgentMention::schema_fields_TARGET_AGENT_CODE),
                    'target_label' => (string)$m->getData(AgentMention::schema_fields_TARGET_LABEL),
                    'delivery_mode' => (string)$m->getData(AgentMention::schema_fields_DELIVERY_MODE),
                    'task_id' => (int)$m->getData(AgentMention::schema_fields_TASK_ID),
                    'queue_id' => (int)$m->getData(AgentMention::schema_fields_QUEUE_ID),
                    'instance_session_id' => (int)$m->getData(AgentMention::schema_fields_INSTANCE_SESSION_ID),
                    'status' => (string)$m->getData(AgentMention::schema_fields_STATUS),
                    'error' => (string)$m->getData(AgentMention::schema_fields_ERROR),
                    'interrupted_task_ids' => $m->getInterruptedTaskIds(),
                    'mention_depth' => (int)$m->getData(AgentMention::schema_fields_MENTION_DEPTH),
                    // BUG-246：excerpt 是协作面板唯一的「说了什么」凭证——漏下发=has-excerpt 永不点亮、
                    // 展开机制形同虚设（库里 72/72 行有数据，用户一行都看不到）
                    'prompt_excerpt' => (string)$m->getData(AgentMention::schema_fields_PROMPT_EXCERPT),
                    'created_time' => (int)$m->getData(AgentMention::schema_fields_CREATED_TIME),
                    'dispatched_time' => (int)$m->getData(AgentMention::schema_fields_DISPATCHED_TIME),
                    'finished_time' => (int)$m->getData(AgentMention::schema_fields_FINISHED_TIME),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[MentionAuditService::query] ' . $e->getMessage());
            return [];
        }
    }
}
