<?php

declare(strict_types=1);

namespace Weline\Agent\Queue;

use Weline\Agent\Model\AgentTask;
use Weline\Agent\Service\TeamDispatchService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Queue\Api\QueueConsumerInterface;
use Weline\Queue\Api\QueueTaskContextInterface;

/**
 * 智能体派单队列消费者（mention-grouped-dispatch §5.3）
 *
 * 消费 delivery_mode=queue 的 AgentTask：validate 复核 queued →
 * TeamDispatchService::runQueuedTask → executeTask（实例会话 + interrupt
 * 心跳 + 结果回流来源会话 + mention 回填）。失败不抛穿队列。
 */
class AgentTaskDispatchQueue implements QueueConsumerInterface
{
    public function name(): string
    {
        return (string)__('智能体派单队列');
    }

    public function attributes(): array
    {
        return [];
    }

    public function tip(): string
    {
        return (string)__('按 AgentTask 异步执行 @派单；queue 模式经实例会话投递。');
    }

    public function validate(QueueTaskContextInterface $queue): bool
    {
        $content = json_decode((string)$queue->getContent(), true);
        $taskId = is_array($content) ? (int)($content['task_id'] ?? 0) : 0;
        if ($taskId < 1) {
            $queue->setResult((string)__('缺少 task_id'));
            return false;
        }

        try {
            $task = clone ObjectManager::getInstance(AgentTask::class);
            $task->clearData()->load($taskId);
        } catch (\Throwable) {
            $queue->setResult((string)__('任务读取失败'));
            return false;
        }
        if (!$task->getId()) {
            $queue->setResult((string)__('任务不存在'));
            return false;
        }
        if ((string)$task->getData(AgentTask::schema_fields_STATUS) !== AgentTask::STATUS_QUEUED) {
            $queue->setResult((string)__('任务状态不是 queued'));
            return false;
        }
        if ((string)$task->getData(AgentTask::schema_fields_DELIVERY_MODE) !== 'queue') {
            $queue->setResult((string)__('任务投递模式不是 queue'));
            return false;
        }

        return true;
    }

    public function execute(QueueTaskContextInterface $queue): string
    {
        $content = json_decode((string)$queue->getContent(), true);
        $taskId = is_array($content) ? (int)($content['task_id'] ?? 0) : 0;
        if ($taskId < 1) {
            return (string)__('无效队列内容');
        }

        try {
            $res = ObjectManager::getInstance(TeamDispatchService::class)->runQueuedTask($taskId);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return json_encode([
            'task_id' => $taskId,
            'success' => (bool)($res['success'] ?? false),
            'status' => (string)($res['status'] ?? ''),
            'error' => (string)($res['error'] ?? ''),
        ], JSON_UNESCAPED_UNICODE) ?: (string)__('完成');
    }
}
