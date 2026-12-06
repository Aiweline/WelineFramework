<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Framework\Manager\ObjectManager;

/**
 * 限时询问超时处理与「答案即操作」执行器（R274）
 *
 * 机制：ChoiceQuestionService meta 可挂 operation={type, params, fallback_answers,
 * fallback_display}。两条触发路：
 *   ① 超时——cron（ChoiceTimeoutRunner，每分钟）扫过期 pending，按 operation 的
 *      fallback（最优解）执行，问题卡转 status=timeout_resolved；
 *   ② 用户作答——postAnswer 已答态后检测 operation，服务端直接按用户答案执行
 *      （不烧 LLM 回合），结果以系统消息回执。
 *
 * operation.type 注册表（executeOperation）：
 *   - flow_merge：params={flow_ids, name}；答案 answers.lead_role → lead_role_id；
 *     fallback = 最优解（重叠角色优先，否则首流程首节点角色）
 *   - flow_split：params={flow_id, node_keys}；答案 answers.lead_role / answers.schedule_cron；
 *     fallback = 首节点角色牵头、不设定时
 */
class ChoiceTimeoutService
{
    /* ================= 超时扫描 ================= */

    /** cron 入口：处理到期未答问题。返回 ['resolved'=>n,'errors'=>n] */
    public function runDue(): array
    {
        $choice = ObjectManager::getInstance(ChoiceQuestionService::class);
        $expired = $choice->findExpiredPending(20);
        $resolved = 0;
        $errors = 0;
        foreach ($expired as $msg) {
            try {
                $meta = $choice->readMeta($msg);
                $op = is_array($meta['operation'] ?? null) ? $meta['operation'] : null;
                if ($op === null) {
                    // 无操作纯询问：标记过期即可
                    $choice->markResolved($msg, 'expired', ['expired_at' => time()]);
                    $resolved++;
                    continue;
                }
                $answers = is_array($op['fallback_answers'] ?? null) ? $op['fallback_answers'] : [];
                $display = (string)($op['fallback_display'] ?? '（超时未答，按最优解自动处理）');
                $result = $this->executeOperation($op, $answers);
                $choice->markResolved($msg, 'timeout_resolved', [
                    'expired_at' => time(),
                    'answers' => $answers,
                    'answer_text' => $display,
                    'timeout_decision' => 'optimal',
                    'operation_result' => $this->briefResult($result),
                ]);
                $this->postSystemNote($msg, $choice, '超时未收到你的选择（限时 ' . (int)($meta['timeout_seconds'] ?? 300) . ' 秒），已按最优解自动处理：' . $display . $this->resultLine($result));
                $resolved++;
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        return ['resolved' => $resolved, 'errors' => $errors];
    }

    /* ================= 用户作答后的操作执行 ================= */

    /**
     * 用户答案驱动操作（postAnswer 调用）。无 operation 返回 null（走原回合逻辑）。
     * 返回 ['handled'=>bool,'result'=>array,'reply'=>string]
     */
    public function executeFromAnswers(AgentChatMessage $qMsg, array $meta, array $answers): ?array
    {
        $op = is_array($meta['operation'] ?? null) ? $meta['operation'] : null;
        if ($op === null) {
            return null;
        }
        // 已超时处理过的问题不再执行
        if (($meta['status'] ?? 'pending') !== 'pending') {
            return ['handled' => true, 'result' => ['success' => false, 'error' => '该问题已超时按最优解处理完毕'], 'reply' => '这个问题已经过了答复时限，系统已按最优解自动处理，无需再答。'];
        }
        $flat = $this->flattenAnswers($answers);
        $result = $this->executeOperation($op, $flat);
        return ['handled' => true, 'result' => $result, 'reply' => null];
    }

    /** 把 [{key,value}] 或 {key:value} 答案形状摊平为 key→value */
    private function flattenAnswers(array $answers): array
    {
        $flat = [];
        foreach ($answers as $k => $v) {
            if (is_array($v) && isset($v['key'])) {
                $flat[(string)$v['key']] = $v['value'] ?? ($v['values'][0] ?? '');
            } elseif (!is_array($v)) {
                $flat[(string)$k] = $v;
            } elseif (isset($v['value'])) {
                $flat[(string)$k] = $v['value'];
            }
        }
        return $flat;
    }

    /* ================= 操作注册表 ================= */

    public function executeOperation(array $op, array $answers): array
    {
        $type = (string)($op['type'] ?? '');
        $params = is_array($op['params'] ?? null) ? $op['params'] : [];
        $svc = ObjectManager::getInstance(FlowMergeService::class);
        switch ($type) {
            case 'flow_merge':
                $flowIds = array_map('intval', (array)($params['flow_ids'] ?? []));
                $leadRoleId = (int)($answers['lead_role'] ?? 0);
                // 答案形态容错：lead_role 可能是 "12" 或 "role_12" 或名称——数字提取
                if ($leadRoleId <= 0 && isset($answers['lead_role'])) {
                    if (preg_match('/(\d+)/', (string)$answers['lead_role'], $m)) {
                        $leadRoleId = (int)$m[1];
                    }
                }
                $name = trim((string)($answers['flow_name'] ?? $params['name'] ?? ''));
                return $svc->merge($flowIds, $leadRoleId, $name);
            case 'flow_split':
                $leadRoleId = (int)($answers['lead_role'] ?? 0);
                if ($leadRoleId <= 0 && isset($answers['lead_role']) && preg_match('/(\d+)/', (string)$answers['lead_role'], $m)) {
                    $leadRoleId = (int)$m[1];
                }
                return $svc->split(
                    (int)($params['flow_id'] ?? 0),
                    array_map('strval', (array)($params['node_keys'] ?? [])),
                    [
                        'lead_role_id' => $leadRoleId,
                        'schedule_cron' => trim((string)($answers['schedule_cron'] ?? '')),
                        'name' => trim((string)($answers['flow_name'] ?? '')),
                    ]
                );
            default:
                return ['success' => false, 'error' => '未知 operation type: ' . $type];
        }
    }

    /** 操作结果 → 单行回执 */
    public function resultLine(array $result): string
    {
        if (empty($result['success'])) {
            return '，但执行失败：' . (string)($result['error'] ?? '未知错误');
        }
        $parts = [];
        if (!empty($result['flow_id'])) {
            $parts[] = '新流程 #' . (int)$result['flow_id'] . '「' . (string)($result['name'] ?? '') . '」';
        }
        if (!empty($result['overlap_roles'])) {
            $names = implode('、', array_map(static fn($r) => (string)$r['name'], (array)$result['overlap_roles']));
            $parts[] = '重叠角色（已合并为单一节点）：' . $names;
        }
        if (!empty($result['disabled_schedules'])) {
            $parts[] = '已停用源流程定时 ' . count((array)$result['disabled_schedules']) . ' 个（合并不继承定时）';
        }
        if (!empty($result['schedule'])) {
            $parts[] = '已创建定时（cron: ' . (string)$result['schedule']['cron'] . '）';
        }
        return $parts ? '。' . implode('；', $parts) : '';
    }

    private function briefResult(array $result): array
    {
        return [
            'success' => !empty($result['success']),
            'flow_id' => (int)($result['flow_id'] ?? 0),
            'error' => (string)($result['error'] ?? ''),
        ];
    }

    /** 系统消息回执到问题所在会话 */
    private function postSystemNote(AgentChatMessage $qMsg, ChoiceQuestionService $choice, string $text): void
    {
        try {
            $sessionId = (int)$qMsg->getData(AgentChatMessage::schema_fields_SESSION_ID);
            $session = (clone ObjectManager::getInstance(AgentChatSession::class))
                ->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_SESSION_ID, $sessionId)
                ->find()->fetch();
            if (!$session || !$session->getId()) {
                return;
            }
            ObjectManager::getInstance(ChatSessionManager::class)->addMessage(
                $session,
                AgentChatMessage::ROLE_SYSTEM,
                $text,
                [],
                '',
                '',
                ['meta_json' => ['kind' => 'choice_timeout_note']]
            );
        } catch (\Throwable) {
        }
    }
}
