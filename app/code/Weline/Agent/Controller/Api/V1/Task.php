<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentTask;
use Weline\Agent\Service\TeamDispatchService;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 团队任务 API：列表 / 审批放行 / 拒绝取消
 *
 * 路由（自动生成）：
 *   GET  /agent/api/v1/task/tasks?project_id=&status=
 *   POST /agent/api/v1/task/approve  {task_id}
 *   POST /agent/api/v1/task/reject   {task_id}
 */
class Task extends FrontendController
{
    /** 任务列表（默认近 50 条，按创建时间倒序）
     *
     * 作用域参数（可组合，AND）：
     *  - project_id：项目
     *  - session_id：来源会话（谁发起的任务）
     *  - instance_session_id：执行会话（任务在哪个会话里跑）
     *  - status / q / limit / offset 不变
     */
    public function getTasks()
    {
        $projectId = (int)$this->request->getQuery('project_id', 0);
        $sessionId = (int)$this->request->getQuery('session_id', 0);
        $instanceSessionId = (int)$this->request->getQuery('instance_session_id', 0);
        $status = trim((string)$this->request->getQuery('status', ''));
        $q = trim((string)$this->request->getQuery('q', ''));
        $limit = max(1, min(200, (int)$this->request->getQuery('limit', 50)));
        $offset = max(0, (int)$this->request->getQuery('offset', 0));

        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            $query = clone $prototype;
            $query->reset()->clearQuery();
            if ($projectId > 0) {
                $query->where(AgentTask::schema_fields_PROJECT_ID, $projectId);
            }
            if ($sessionId > 0) {
                $query->where(AgentTask::schema_fields_SESSION_ID, $sessionId);
            }
            if ($instanceSessionId > 0) {
                $query->where(AgentTask::schema_fields_INSTANCE_SESSION_ID, $instanceSessionId);
            }
            if ($status !== '') {
                $query->where(AgentTask::schema_fields_STATUS, $status);
            }
            if ($q !== '') {
                $query->where(AgentTask::schema_fields_PROMPT, '%' . $q . '%', 'LIKE');
            }
            // 同过滤条件的总数（分页用），不带 limit/offset
            $total = 0;
            try {
                $countQuery = clone $query;
                $total = (int)$countQuery->count();
            } catch (\Throwable $e) {
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'task_count_query');
                $total = 0;
            }
            $rows = $query
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit($limit, $offset)
                ->select()->fetchArray();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('任务操作'))]);
        }

        $list = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $list[] = [
                'task_id' => (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0),
                'project_id' => (int)($row[AgentTask::schema_fields_PROJECT_ID] ?? 0),
                'assignee_role_id' => (int)($row[AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0),
                'assignee_agent_code' => (string)($row[AgentTask::schema_fields_ASSIGNEE_AGENT_CODE] ?? ''),
                'prompt' => mb_substr((string)($row[AgentTask::schema_fields_PROMPT] ?? ''), 0, 200),
                'require_approval' => (int)($row[AgentTask::schema_fields_REQUIRE_APPROVAL] ?? 0),
                'status' => (string)($row[AgentTask::schema_fields_STATUS] ?? ''),
                'delivery_mode' => (string)($row[AgentTask::schema_fields_DELIVERY_MODE] ?? ''),
                'interrupt_at' => (int)($row[AgentTask::schema_fields_INTERRUPT_AT] ?? 0),
                'instance_session_id' => (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0),
                'mention_depth' => (int)($row[AgentTask::schema_fields_MENTION_DEPTH] ?? 0),
                'error' => (string)($row[AgentTask::schema_fields_ERROR] ?? ''),
                'created_by_type' => (string)($row[AgentTask::schema_fields_CREATED_BY_TYPE] ?? ''),
                'created_time' => (int)($row[AgentTask::schema_fields_CREATED_TIME] ?? 0),
                'finished_time' => (int)($row[AgentTask::schema_fields_FINISHED_TIME] ?? 0),
            ];
        }

        return $this->fetchJson(['success' => true, 'tasks' => $list, 'total' => $total]);
    }

    /**
     * 单任务详情（BUG-04）：任务行点击展开的完整数据——全 prompt/终稿/错误/时间线。
     * GET /agent/api/v1/task/detail?task_id=N
     */
    public function getDetail()
    {
        $taskId = (int)$this->request->getQuery('task_id', 0);
        if ($taskId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务 ID 无效')]);
        }
        try {
            $task = clone ObjectManager::getInstance(AgentTask::class);
            $task->clearData()->load($taskId);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('任务操作'))]);
        }
        if (!$task->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务不存在')]);
        }
        return $this->fetchJson([
            'success' => true,
            'task' => [
                'task_id' => (int)$task->getId(),
                'project_id' => (int)$task->getData(AgentTask::schema_fields_PROJECT_ID),
                'session_id' => (int)$task->getData(AgentTask::schema_fields_SESSION_ID),
                'flow_run_id' => (int)$task->getData(AgentTask::schema_fields_FLOW_RUN_ID),
                'assignee_role_id' => (int)$task->getData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID),
                'assignee_agent_code' => (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE),
                'prompt' => (string)$task->getData(AgentTask::schema_fields_PROMPT),
                'require_approval' => (int)$task->getData(AgentTask::schema_fields_REQUIRE_APPROVAL),
                'status' => (string)$task->getData(AgentTask::schema_fields_STATUS),
                'delivery_mode' => (string)$task->getData(AgentTask::schema_fields_DELIVERY_MODE),
                'instance_session_id' => (int)$task->getData(AgentTask::schema_fields_INSTANCE_SESSION_ID),
                'mention_depth' => (int)$task->getData(AgentTask::schema_fields_MENTION_DEPTH),
                'result_json' => (string)$task->getData(AgentTask::schema_fields_RESULT_JSON),
                'error' => (string)$task->getData(AgentTask::schema_fields_ERROR),
                'idempotency_key' => (string)$task->getData(AgentTask::schema_fields_IDEMPOTENCY_KEY),
                'created_by_type' => (string)$task->getData(AgentTask::schema_fields_CREATED_BY_TYPE),
                'created_by_id' => (string)$task->getData(AgentTask::schema_fields_CREATED_BY_ID),
                'created_time' => (int)$task->getData(AgentTask::schema_fields_CREATED_TIME),
                'started_time' => (int)$task->getData(AgentTask::schema_fields_STARTED_TIME),
                'finished_time' => (int)$task->getData(AgentTask::schema_fields_FINISHED_TIME),
            ],
        ]);
    }

    /** 审批放行 awaiting_approval 任务 */
    public function postApprove()
    {
        $data = $this->jsonBody();
        $taskId = (int)($data['task_id'] ?? 0);
        if ($taskId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务 ID 无效')]);
        }
        $service = ObjectManager::getInstance(TeamDispatchService::class);
        $result = $service->approve($taskId);
        return $this->fetchJson([
            'success' => (bool)($result['success'] ?? false),
            'msg' => $result['error'] ?? null,
            'task_id' => $result['task_id'] ?? $taskId,
            'status' => $result['status'] ?? null,
        ]);
    }

    /**
     * 失败/取消任务重试（BUG-08）：以原 prompt+原班配置克隆一条新队列任务，
     * 走标准 queue 消费链执行（幂等键带重试序号防撞）。返回新 task_id。
     */
    public function postRetry()
    {
        $data = $this->jsonBody();
        $taskId = (int)($data['task_id'] ?? 0);
        if ($taskId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务 ID 无效')]);
        }
        try {
            $task = clone ObjectManager::getInstance(AgentTask::class);
            $task->clearData()->load($taskId);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('任务操作'))]);
        }
        if (!$task->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务不存在')]);
        }
        $status = (string)$task->getData(AgentTask::schema_fields_STATUS);
        if (!in_array($status, [AgentTask::STATUS_FAILED, AgentTask::STATUS_CANCELLED], true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('只有失败或已取消的任务可以重试（当前状态：%{1}）', [self::statusLabel($status)])]);
        }

        try {
            $newTask = clone ObjectManager::getInstance(AgentTask::class);
            $newTask->clearData();
            $newTask->setData(AgentTask::schema_fields_PROJECT_ID, (int)$task->getData(AgentTask::schema_fields_PROJECT_ID));
            $newTask->setData(AgentTask::schema_fields_SESSION_ID, (int)$task->getData(AgentTask::schema_fields_SESSION_ID));
            $newTask->setData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, (int)$task->getData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID));
            $newTask->setData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE, (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE));
            $newTask->setData(AgentTask::schema_fields_PROMPT, (string)$task->getData(AgentTask::schema_fields_PROMPT));
            $newTask->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, 0);
            $newTask->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED);
            $newTask->setData(AgentTask::schema_fields_DELIVERY_MODE, 'queue');
            $newTask->setData(AgentTask::schema_fields_MENTION_DEPTH, (int)$task->getData(AgentTask::schema_fields_MENTION_DEPTH));
            $newTask->setData(AgentTask::schema_fields_IDEMPOTENCY_KEY, 'retry_' . $taskId . '_' . time() . '_' . random_int(1000, 9999));
            $newTask->setData(AgentTask::schema_fields_CREATED_BY_TYPE, 'user');
            $newTask->setData(AgentTask::schema_fields_CREATED_BY_ID, 'retry');
            $newTask->save();
            $newTaskId = (int)$newTask->getId();

            // BUG-201：admitQueue 已 public 化，反射私刑废除
            ObjectManager::getInstance(TeamDispatchService::class)->admitQueue($newTaskId);
        } catch (\Throwable $e) {
            // 注意：成功返回的 fetchJson 必须在 try 外——WLS 下 fetchJson 以
            // ResponseTerminateException(\Error) 做控制流，若写进 try 会被这个
            // catch 吞成「业务失败」并二次 fetchJson 误报（BUG-08 实测
            // "Response terminate with status 200"）。
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('任务操作'))]);
        }

        return $this->fetchJson(['success' => true, 'task_id' => $newTaskId, 'retry_of' => $taskId, 'status' => AgentTask::STATUS_QUEUED]);
    }

    /** 拒绝：awaiting_approval/queued → cancelled */
    public function postReject()
    {
        $data = $this->jsonBody();
        $taskId = (int)($data['task_id'] ?? 0);
        if ($taskId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务 ID 无效')]);
        }
        try {
            $task = ObjectManager::getInstance(AgentTask::class)->clearData()->load($taskId);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('任务操作'))]);
        }
        if (!$task->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('任务不存在')]);
        }
        $status = (string)$task->getData(AgentTask::schema_fields_STATUS);
        if (!in_array($status, [AgentTask::STATUS_QUEUED, AgentTask::STATUS_AWAITING_APPROVAL], true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('当前状态（%{1}）的任务不能拒绝，只有排队中或待审批的任务可以拒绝', [self::statusLabel($status)])]);
        }
        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_CANCELLED);
        $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
        $task->save();
        return $this->fetchJson(['success' => true, 'task_id' => $taskId, 'status' => AgentTask::STATUS_CANCELLED]);
    }

    private function jsonBody(): array
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        return is_array($data) ? $data : [];
    }

    /** 任务状态中文标签（BUG-195：状态机内部词不再直泄用户） */
    private static function statusLabel(string $status): string
    {
        return match ($status) {
            AgentTask::STATUS_QUEUED => __('排队中'),
            AgentTask::STATUS_RUNNING => __('执行中'),
            AgentTask::STATUS_AWAITING_APPROVAL => __('待审批'),
            AgentTask::STATUS_DONE => __('已完成'),
            AgentTask::STATUS_FAILED => __('失败'),
            AgentTask::STATUS_CANCELLED => __('已取消'),
            default => $status,
        };
    }
}
