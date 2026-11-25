<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentToolApproval;
use Weline\Agent\Service\AgentEngine;
use Weline\Agent\Service\AgentRuntimeService;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Framework\Http\Sse\SseWriter;
use Weline\Framework\Manager\ObjectManager;

/**
 * 聊天 API 控制器
 */
class Chat extends FrontendController
{
    public function __construct(
        private readonly AgentEngine $agentEngine,
        private readonly AgentRuntimeService $runtimeService,
        private readonly ChatSessionManager $sessionManager,
        private readonly AgentRole $roleModel,
        private readonly AgentChatSession $sessionModel,
    ) {}

    /**
     * 发送消息
     */
    public function postSend()
    {
        $bodyParams = $this->request->getBodyParams();
        $data = is_string($bodyParams) ? json_decode($bodyParams, true) : $bodyParams;

        $message = $data['message'] ?? '';
        $sessionId = (int) ($data['session_id'] ?? 0);
        $roleCode = trim((string) ($data['role_code'] ?? ''));
        $modelCode = trim((string) ($data['model_code'] ?? ''));
        $projectId = (int) ($data['project_id'] ?? 0);
        $channel = $data['channel'] ?? AgentChatSession::CHANNEL_WEB;
        $contextId = $data['context_id'] ?? $this->generateContextId();

        if (trim((string) $message) === '') {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('消息不能为空'),
            ]);
        }

        // 统一运行时：角色缺省回落默认角色（general），模型/项目可覆盖
        try {
            $turn = [
                'prompt' => $message,
                'session_id' => $sessionId,
                'channel' => $channel,
                'context_id' => $contextId,
                'guard_concurrent' => true,
            ];
            if ($roleCode !== '') {
                $turn['role_code'] = $roleCode;
            }
            if ($modelCode !== '') {
                $turn['model_code'] = $modelCode;
            }
            if ($projectId > 0) {
                $turn['project_id'] = $projectId;
            }
            // 智能体显式指定（Weline_Ai 任务型 Agent 委托执行器）+ 业务上下文透传
            $agentCode = trim((string)($data['agent_code'] ?? ''));
            if ($agentCode !== '') {
                $turn['agent_code'] = $agentCode;
            }
            foreach (['website_id', 'mode', 'account_id', 'demo_mode'] as $key) {
                if (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) {
                    $turn[$key] = is_numeric($data[$key]) ? (int)$data[$key] : (string)$data[$key];
                }
            }
            // OPS 对齐字段透传
            foreach (['work_mode', 'exec_tier'] as $key) {
                $v = trim((string)($data[$key] ?? ''));
                if ($v !== '') {
                    $turn[$key] = $v;
                }
            }
            foreach (['mentions', 'images', 'kb_ids'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    $turn[$key] = $data[$key];
                }
            }
            if (isset($data['flow_scope']) && is_array($data['flow_scope'])) {
                $turn['flow_scope'] = $data['flow_scope'];
            }
            if (array_key_exists('sandbox', $data)) {
                $turn['sandbox'] = (bool)$data['sandbox'];
            }
            if (!empty($data['goal_loop'])) {
                $turn['goal_loop'] = true;
                $gr = (int)($data['goal_max_rounds'] ?? 0);
                if ($gr > 0) {
                    $turn['goal_max_rounds'] = min($gr, 20);
                }
            }
            $result = $this->runtimeService->runTurn($turn);
            $resolvedSessionId = $this->runtimeService->getLastSessionId() ?: $sessionId;
            $session = $resolvedSessionId > 0
                ? $this->sessionManager->getSession($resolvedSessionId)
                : null;
            $payload = [
                'success' => $result->success,
                'msg' => $result->success ? __('成功') : $result->error,
                'data' => [
                    'session_id' => $session ? (int)$session->getId() : $resolvedSessionId,
                    'content' => $result->content,
                    'tool_calls' => $result->toolCalls,
                    'goal' => $result->goal,
                ],
            ];
        } catch (\Throwable $e) {
            $payload = [
                'success' => false,
                'msg' => $e->getMessage(),
            ];
        }

        return $this->fetchJson($payload);
    }

    /**
     * POST answer {session_id, question_id, answers, display_text} —— 选择问题卡提交
     *
     * 交互场景（问题无 reply_to）：答案驱动会话正常回合（访谈继续/触发 bootstrap）；
     * 异步场景（reply_to 存在）：答案派单回提问角色，本会话不触发 LLM 回合，写系统确认行。
     */
    public function postAnswer()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $questionId = trim((string)($data['question_id'] ?? ''));
        $answers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
        $displayText = trim((string)($data['display_text'] ?? ''));

        if ($sessionId <= 0 || $questionId === '' || $displayText === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('参数不完整（session_id/question_id/display_text）')]);
        }

        $choiceService = ObjectManager::getInstance(\Weline\Agent\Service\ChoiceQuestionService::class);
        $qMsg = $choiceService->findByQuestionId($questionId);
        if (!$qMsg) {
            return $this->fetchJson(['success' => false, 'msg' => __('问题不存在或已过期')]);
        }
        if ((int)$qMsg->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_SESSION_ID) !== $sessionId) {
            return $this->fetchJson(['success' => false, 'msg' => __('问题不属于该会话')]);
        }
        $qMeta = $choiceService->readMeta($qMsg);
        if (($qMeta['kind'] ?? '') !== \Weline\Agent\Service\ChoiceQuestionService::KIND) {
            return $this->fetchJson(['success' => false, 'msg' => __('目标消息不是选择问题')]);
        }
        // 幂等：已答过直接返回成功（不重复写消息/派单）
        if (($qMeta['status'] ?? 'pending') === 'answered') {
            return $this->fetchJson(['success' => true, 'msg' => __('已回答过'), 'data' => ['already' => true]]);
        }

        $session = $this->sessionManager->getSession($sessionId);
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }

        // 答案 meta（两条路径共用——reply_to 手写用户消息；交互路径经 meta_json_extra 随引擎落库不双写）
        $answerMeta = [
            'kind' => \Weline\Agent\Service\ChoiceQuestionService::ANSWER_KIND,
            'answer_ref' => $questionId,
            'answers' => $answers,
        ];

        // reply_to：答案派单回提问角色，本会话不烧回合
        $replyTo = is_array($qMeta['reply_to'] ?? null) ? $qMeta['reply_to'] : null;
        if ($replyTo && trim((string)($replyTo['role_code'] ?? '')) !== '') {
            // 用户答案落库（选择回答留痕）
            try {
                $this->sessionManager->addMessage(
                    $session,
                    \Weline\Agent\Model\AgentChatMessage::ROLE_USER,
                    $displayText,
                    [],
                    '',
                    '',
                    ['meta_json' => $answerMeta]
                );
            } catch (\Throwable $e) {
                return $this->fetchJson(['success' => false, 'msg' => __('答案写入失败: ') . $e->getMessage()]);
            }
            // 问题卡转已答态
            try {
                $choiceService->markAnswered($qMsg, $answers, $displayText);
            } catch (\Throwable) {
            }
            $askerName = (string)($qMeta['asker']['role_name'] ?? $replyTo['role_code']);
            $brief = "【用户回答了你的提问】{$askerName} 你此前通过 chat.ask 向用户提问（question_id={$questionId}），用户已回答：\n\n"
                . $displayText . "\n\n"
                . "请按此答案继续你的工作。\n"
                . '答案明细：' . json_encode($answers, JSON_UNESCAPED_UNICODE);
            $projectId = (int)($replyTo['project_id'] ?? 0);
            $dispatcher = ObjectManager::getInstance(\Weline\Agent\Service\TeamDispatchService::class);
            $dr = $dispatcher->dispatch(
                $sessionId,
                (string)$replyTo['role_code'],
                $brief,
                false,
                'user',
                'choice_answer',
                $projectId > 0 ? $projectId : null,
                \Weline\Agent\Service\TeamDispatchService::DELIVERY_QUEUE
            );
            $dispatched = !empty($dr['success']);
            // 系统确认行（用户即时反馈）
            try {
                $ackText = $dispatched
                    ? '已收到你的选择，答案已转达「' . $askerName . '」。'
                    : '已收到你的选择，但转达失败：' . (string)($dr['error'] ?? '未知错误');
                $this->sessionManager->addMessage(
                    $session,
                    \Weline\Agent\Model\AgentChatMessage::ROLE_SYSTEM,
                    $ackText,
                    [],
                    '',
                    '',
                    ['meta_json' => ['kind' => 'choice_answer_ack', 'answer_ref' => $questionId, 'dispatched' => $dispatched]]
                );
            } catch (\Throwable) {
            }
            return $this->fetchJson([
                'success' => true,
                'msg' => $dispatched ? __('答案已转达') : __('答案已记录（转达失败）'),
                'data' => [
                    'routed' => 'reply_to',
                    'dispatched' => $dispatched,
                    'task_id' => (int)($dr['task_id'] ?? 0),
                    'session_id' => $sessionId,
                ],
            ]);
        }

        // 4) 交互路径：答案驱动会话正常回合（同 postSend 口径）。
        // 用户消息由引擎统一落库——answer meta 经 meta_json_extra 并入，避免双重写入；
        // 问题卡先转已答态：即使回合失败，用户的选择也已成立不丢
        try {
            $choiceService->markAnswered($qMsg, $answers, $displayText);
        } catch (\Throwable) {
        }
        // fetchJson 内部 throw ResponseTerminateException 结束响应——必须在 try 外调用，
        // 否则成功路径被自己的 catch 吞成「Response terminate with status 200」假失败（postSend 同构）
        try {
            $turn = [
                'prompt' => $displayText,
                'session_id' => $sessionId,
                'channel' => $session->getData(AgentChatSession::schema_fields_CHANNEL) ?: AgentChatSession::CHANNEL_WEB,
                'context_id' => $session->getData(AgentChatSession::schema_fields_CONTEXT_ID) ?: '',
                'guard_concurrent' => true,
                'meta_json_extra' => $answerMeta,
            ];
            $result = $this->runtimeService->runTurn($turn);
            $payload = [
                'success' => (bool)$result->success,
                'msg' => $result->success ? __('成功') : (string)$result->error,
                'data' => [
                    'routed' => 'turn',
                    'session_id' => $sessionId,
                    'content' => $result->content,
                ],
            ];
        } catch (\Throwable $e) {
            $payload = ['success' => false, 'msg' => $e->getMessage()];
        }
        return $this->fetchJson($payload);
    }

    /**
     * 流式发送消息 (SSE)
     */
    public function postStream()
    {
        $bodyParams = $this->request->getBodyParams();
        $data = is_string($bodyParams) ? json_decode($bodyParams, true) : $bodyParams;

        $message = $data['message'] ?? '';
        $sessionId = (int) ($data['session_id'] ?? 0);
        $roleCode = trim((string) ($data['role_code'] ?? ''));
        $modelCode = trim((string) ($data['model_code'] ?? ''));
        $projectId = (int) ($data['project_id'] ?? 0);
        $channel = $data['channel'] ?? AgentChatSession::CHANNEL_WEB;
        $contextId = $data['context_id'] ?? $this->generateContextId();

        if (trim((string) $message) === '') {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('消息不能为空'),
            ]);
        }

        // 统一运行时解析（角色缺省→默认角色；模型/项目可覆盖）
        $turn = [
            'prompt' => $message,
            'channel' => $channel,
            'context_id' => $contextId,
            'guard_concurrent' => true,
        ];
        if ($sessionId > 0) {
            $turn['session_id'] = $sessionId;
        }
        if ($roleCode !== '') {
            $turn['role_code'] = $roleCode;
        }
        if ($modelCode !== '') {
            $turn['model_code'] = $modelCode;
        }
        if ($projectId > 0) {
            $turn['project_id'] = $projectId;
        }
        // 智能体显式指定（Weline_Ai 任务型 Agent 委托执行器）+ 业务上下文透传
        $agentCode = trim((string)($data['agent_code'] ?? ''));
        if ($agentCode !== '') {
            $turn['agent_code'] = $agentCode;
        }
        foreach (['website_id', 'mode', 'account_id', 'demo_mode'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) {
                $turn[$key] = is_numeric($data[$key]) ? (int)$data[$key] : (string)$data[$key];
            }
        }
        // OPS 对齐字段透传（与 postSend 同口径）
        foreach (['work_mode', 'exec_tier'] as $key) {
            $v = trim((string)($data[$key] ?? ''));
            if ($v !== '') {
                $turn[$key] = $v;
            }
        }
        foreach (['mentions', 'images', 'kb_ids'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $turn[$key] = $data[$key];
            }
        }
        if (isset($data['flow_scope']) && is_array($data['flow_scope'])) {
            $turn['flow_scope'] = $data['flow_scope'];
        }
        if (array_key_exists('sandbox', $data)) {
            $turn['sandbox'] = (bool)$data['sandbox'];
        }
        if (!empty($data['goal_loop'])) {
            $turn['goal_loop'] = true;
            $gr = (int)($data['goal_max_rounds'] ?? 0);
            if ($gr > 0) {
                $turn['goal_max_rounds'] = min($gr, 20);
            }
        }

        try {
            $role = $this->runtimeService->resolveRole($turn);
            $session = $this->runtimeService->resolveSession($turn, $role, $this->runtimeService->resolveProject($turn));
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'msg' => $e->getMessage(),
            ]);
        }
        // 预解析会话回填，保证 runTurn 复用同一会话
        $turn['session_id'] = (int)$session->getId();

        // 设置 SSE 头
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        // 输出会话 ID
        echo "data: " . json_encode(['type' => 'session', 'session_id' => $session->getId()]) . "\n\n";
        flush();

        // 委托统一运行时：与 postSend/runtime_task 同链路（模式/档位/提及/图片/KB/沙盒/工时轨迹全生效）
        $turn['on_event'] = static function (string $type, array $eventData = []): void {
            echo "data: " . json_encode(['type' => 'event', 'event' => $type, 'data' => $eventData], JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };
        $turn['stream_callback'] = static function (string $content): void {
            echo "data: " . json_encode(['type' => 'content', 'content' => $content], JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };

        try {
            $result = $this->runtimeService->runTurn($turn);
        } catch (\Throwable $e) {
            $result = null;
            $failureMsg = $e->getMessage();
        }

        if ($result === null || !$result->success) {
            $err = $result === null ? $failureMsg : ($result->error ?: 'Unknown error');
            echo "data: " . json_encode(['type' => 'content', 'content' => '[ERROR] ' . $err], JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        }

        echo "data: " . json_encode(['type' => 'done']) . "\n\n";
        flush();

        return '';
    }

    /**
     * 获取会话历史
     */
    public function getHistory()
    {
        $sessionId = (int) $this->request->getParam('session_id', 0);
        $limit = (int) $this->request->getParam('limit', 50);
        $afterId = (int) $this->request->getParam('after_id', 0);

        if ($sessionId <= 0) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('会话 ID 无效'),
            ]);
        }

        $session = $this->sessionManager->getSession($sessionId);
        if (!$session) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('会话不存在'),
            ]);
        }

        $messages = $afterId > 0
            ? $this->sessionManager->getMessageHistorySince($session, $afterId, $limit)
            : $this->sessionManager->getMessageHistory($session, $limit);

        // 「看过=确认」：点开会话即确认自身 + 角色后代的可见会话（级联）；
        // after_id 轮询不重复触发（避免每次轮询都写确认态）
        if ($afterId <= 0) {
            try {
                ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class)
                    ->markSessionViewedCascade($session);
            } catch (\Throwable) {
            }
        }

        // 待审批工具调用：审批请求 SSE 只在回合可见时渲染卡片——用户切走会话
        // 或刷新页面时卡片丢失，但引擎仍在等审批（最长 120s）。随历史下发
        // pending 列表，前端重开会话即可补回审批卡，避免审批无声超时。
        $pendingApprovals = [];
        try {
            $apRows = (clone ObjectManager::getInstance(AgentToolApproval::class))
                ->reset()->clearQuery()
                ->where(AgentToolApproval::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_PENDING)
                ->select()
                ->fetch()->toModels();
            foreach ($apRows as $apRow) {
                $pendingApprovals[] = [
                    'req_id' => (string)$apRow->getData(AgentToolApproval::schema_fields_REQ_ID),
                    'skill_code' => (string)$apRow->getData(AgentToolApproval::schema_fields_SKILL_CODE),
                    // 与 approval_request SSE 同构：解码为数组，前端统一走 JSON.stringify 美化
                    'arguments' => json_decode((string)$apRow->getData(AgentToolApproval::schema_fields_ARGUMENTS), true) ?: [],
                ];
            }
        } catch (\Throwable) {
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'session' => $session->getData(),
                'messages' => array_map(fn($m) => $m->getData(), $messages),
                'pending_approvals' => $pendingApprovals,
            ],
        ]);
    }

    /**
     * 清除会话历史
     */
    public function postClear()
    {
        $sessionId = (int) $this->request->getParam('session_id', 0);

        if ($sessionId <= 0) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('会话 ID 无效'),
            ]);
        }

        $session = $this->sessionManager->getSession($sessionId);
        if (!$session) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('会话不存在'),
            ]);
        }

        $this->sessionManager->clearHistory($session);

        return $this->fetchJson([
            'success' => true,
            'msg' => __('历史已清除'),
        ]);
    }

    /**
     * 获取用户会话列表
     * channel=web：仅本 context 的 web 会话；channel=all：另并入全部活跃 agent 实例会话
     * （数字员工工作上下文，跨 context 共享，供侧栏按项目/角色分组 + 状态色点）
     */
    public function getSessions()
    {
        $channel = (string) $this->request->getParam('channel', AgentChatSession::CHANNEL_WEB);
        $contextId = (string) $this->request->getParam('context_id', '');
        $limit = (int) $this->request->getParam('limit', 50);
        // status=archived：查看已归档会话（归档前 UI 不可达，需可恢复入口）
        $wantArchived = strtolower((string) $this->request->getParam('status', 'active')) === 'archived';

        if (empty($contextId)) {
            $contextId = $this->generateContextId();
        }

        $statusWanted = $wantArchived ? AgentChatSession::STATUS_ARCHIVED : AgentChatSession::STATUS_ACTIVE;
        $sessions = [];
        if ($channel === 'all' || $channel === AgentChatSession::CHANNEL_WEB) {
            if ($wantArchived) {
                // 归档会话无 getActiveSessions 等价物，直接按 status 查
                try {
                    $archivedWeb = (clone ObjectManager::getInstance(AgentChatSession::class))
                        ->reset()->clearQuery()
                        ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_WEB)
                        ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
                        ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ARCHIVED)
                        ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                        ->limit(min($limit, 100))
                        ->select()->fetch()->toModels();
                    foreach ($archivedWeb as $s) {
                        $sessions[] = $s;
                    }
                } catch (\Throwable) {
                }
            } else {
                foreach ($this->sessionManager->getActiveSessions(AgentChatSession::CHANNEL_WEB, $contextId, $limit) as $s) {
                    $sessions[] = $s;
                }
            }
        }
        if ($channel === 'all') {
            try {
                $agentSessions = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_AGENT)
                    ->where(AgentChatSession::schema_fields_STATUS, $statusWanted)
                    ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                    ->limit(min($limit, 100))
                    ->select()->fetch()->toModels();
                foreach ($agentSessions as $s) {
                    $sessions[] = $s;
                }
            } catch (\Throwable) {
            }
        }

        // 实例会话进行中任务 → 「在工作」色点
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        $agentIds = [];
        foreach ($sessions as $s) {
            if ((string)$s->getData(AgentChatSession::schema_fields_CHANNEL) === AgentChatSession::CHANNEL_AGENT) {
                $agentIds[] = (int)$s->getData(AgentChatSession::schema_fields_SESSION_ID);
            }
        }
        $runningIds = $ops->runningInstanceSessionIds($agentIds);

        // 汇报类消息时间戳（team_report/dispatch_result）→ unread_reports 未读角标
        $reportTimes = $ops->reportMessageTimes(array_map(
            static fn($s) => (int)$s->getData(AgentChatSession::schema_fields_SESSION_ID),
            $sessions
        ));

        $out = array_map(fn($s) => $ops->sessionDigest($s, $runningIds, $reportTimes), $sessions);
        usort($out, fn($a, $b) => $b['updated_at'] <=> $a['updated_at']);

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'sessions' => $out,
            ],
        ]);
    }

    /* ---------- OPS 对齐：工作模式 / 会话配置 / 会话操作 / 提及 / 审批 ---------- */

    /** GET workmodes?project_id= —— 可见工作模式列表（全局+项目私有） */
    public function getWorkmodes()
    {
        $projectId = (int)$this->request->getParam('project_id', 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => ['work_modes' => $ops->workModes($projectId)],
        ]);
    }

    /** GET session-config?session_id= —— 当前会话配置 + 生效值 */
    public function getSessionConfig()
    {
        $sessionId = (int)$this->request->getParam('session_id', 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $config = $this->sessionManager->getSessionConfig($session);
        $config['model_code'] = trim((string)$session->getData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE));
        $projectId = (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0);
        try {
            $wm = ObjectManager::getInstance(\Weline\Agent\Service\WorkModeService::class);
            $roleRef = '';
            $roleId = (int)$session->getData(AgentChatSession::schema_fields_ROLE_ID);
            if ($roleId > 0) {
                $role = clone ObjectManager::getInstance(AgentRole::class);
                $role->load($roleId);
                if ($role->getId()) {
                    $roleRef = (string)$role->getData(AgentRole::schema_fields_WORK_MODE);
                }
            }
            $refs = [
                (string)($config['work_mode'] ?? ''),
                $roleRef,
                $wm->projectDefaultRef($projectId),
            ];
            $mode = $wm->resolveMode($refs, $projectId);
            $config['resolved_work_mode'] = $mode ? $wm->toArray($mode) : null;
        } catch (\Throwable) {
        }
        // 沙盒生效值：项目会话跟随项目配置（锁定），个人会话读会话 metadata
        try {
            $ws = ObjectManager::getInstance(\Weline\Agent\Service\ProjectWorkspaceService::class)
                ->resolve(null, $session);
            $config['sandbox'] = (bool)$ws['sandbox'];
            $config['sandbox_root'] = (string)$ws['root'];
            $config['sandbox_managed'] = ($ws['source'] ?? '') === 'project' ? 'project' : 'session';
        } catch (\Throwable) {
        }
        return $this->fetchJson(['success' => true, 'data' => $config]);
    }

    /** POST session-config {session_id, work_mode?, exec_tier?, kb_ids?} —— 更新会话级配置 */
    public function postSessionConfig()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $patch = [];
        if (array_key_exists('work_mode', $data)) {
            $wm = trim((string)$data['work_mode']);
            if ($wm === '') {
                $patch['work_mode'] = null;
            } else {
                $projectId = (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0);
                $mode = ObjectManager::getInstance(\Weline\Agent\Service\WorkModeService::class)
                    ->resolveMode([$wm], $projectId);
                if ($mode === null) {
                    return $this->fetchJson(['success' => false, 'msg' => __('工作模式不存在或不可见')]);
                }
                $patch['work_mode'] = (string)$mode->getData(\Weline\Agent\Model\AgentWorkMode::schema_fields_WORK_MODE_ID);
            }
        }
        if (array_key_exists('exec_tier', $data)) {
            $tier = strtolower(trim((string)$data['exec_tier']));
            $patch['exec_tier'] = in_array($tier, ['ask', 'plan', 'code'], true) ? $tier : null;
        }
        if (array_key_exists('kb_ids', $data)) {
            $ids = [];
            foreach ((array)$data['kb_ids'] as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $patch['kb_ids'] = array_values(array_unique($ids));
        }
        if (array_key_exists('sandbox', $data)) {
            // 沙盒开关仅个人会话可调；项目会话由项目配置锁定，成员不可自行放开
            $sessionProjectId = (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0);
            if ($sessionProjectId > 0) {
                return $this->fetchJson(['success' => false, 'msg' => __('项目会话的沙盒由项目配置管理')]);
            }
            $patch['sandbox'] = (bool)$data['sandbox'];
        }
        // 模型选择持久化到会话 default_model_code 列（metadata patch 只管键值配置，模型走列）
        if (array_key_exists('model_code', $data)) {
            $mc = trim((string)$data['model_code']);
            if ($mc === '') {
                $session->setData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE, '');
            } else {
                if (mb_strlen($mc) > 64) {
                    return $this->fetchJson(['success' => false, 'msg' => __('模型代码无效')]);
                }
                $exists = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                    ->reset()->clearQuery()
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE, $mc)
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                    ->limit(1)->find()->fetch();
                if (!$exists || !$exists->getId()) {
                    return $this->fetchJson(['success' => false, 'msg' => __('模型不存在或已停用')]);
                }
                $session->setData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE, $mc);
            }
            $session->save();
        }
        if ($patch !== []) {
            $this->sessionManager->setSessionConfig($session, $patch);
        }
        $config = $this->sessionManager->getSessionConfig($session);
        $config['model_code'] = trim((string)$session->getData(AgentChatSession::schema_fields_DEFAULT_MODEL_CODE));
        try {
            $ws = ObjectManager::getInstance(\Weline\Agent\Service\ProjectWorkspaceService::class)
                ->resolve(null, $session);
            $config['sandbox'] = (bool)$ws['sandbox'];
            $config['sandbox_root'] = (string)$ws['root'];
            $config['sandbox_managed'] = ($ws['source'] ?? '') === 'project' ? 'project' : 'session';
        } catch (\Throwable) {
        }
        return $this->fetchJson([
            'success' => true,
            'data' => $config,
        ]);
    }

    /** GET export?session_id= —— Markdown 导出（JSON 返回文本，前端落盘） */
    public function getExport()
    {
        $sessionId = (int)$this->request->getParam('session_id', 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        $md = $ops->exportMarkdown($sessionId);
        if ($md === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['markdown' => $md]]);
    }

    /** POST rewind {session_id, upto_message_id?} —— 回退到指定消息（默认删最后一轮） */
    public function postRewind()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $upto = (int)($data['upto_message_id'] ?? 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        $deleted = $ops->rewind($sessionId, $upto);
        if ($deleted < 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话或消息不存在')]);
        }
        return $this->fetchJson(['success' => true, 'msg' => "已回退，删除 {$deleted} 条消息"]);
    }

    /** POST fork {session_id, upto_message_id?} —— 分叉会话 */
    public function postFork()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $upto = (int)($data['upto_message_id'] ?? 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        $newId = $ops->fork($sessionId, $upto);
        if ($newId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('分叉失败')]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['session_id' => $newId]]);
    }

    /** POST compact {session_id, target_context?, model_code?, target_model_code?} —— 压缩历史为摘要+最近消息 */
    public function postCompact()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        // 目标感知压缩（OPS /api/chat/compact 对齐）：target_context>0 → 预算=其×CTX_WORK_RESERVE；
        // 缺省按会话生效模型上下文解析预算
        $targetCtx = (int)($data['target_context'] ?? 0);
        $ctx = $targetCtx > 0 ? $targetCtx : $ops->sessionContextTokens($sessionId);
        $budget = $ctx > 0
            ? (int)($ctx * \Weline\Agent\Service\ModelContextService::CTX_WORK_RESERVE)
            : 0;
        // 摘要模型链：model_code=切换前原模型（缺省按会话生效模型解析）；
        // target_model_code=切换目标小模型，仅在额度/连接类故障时降级试压
        $modelCode = trim((string)($data['model_code'] ?? ''));
        $fallbackCode = trim((string)($data['target_model_code'] ?? ''));
        $r = $ops->compact($sessionId, 8, $budget, $modelCode, $fallbackCode);
        $ok = (bool)($r['ok'] ?? false);
        $skipped = (bool)($r['skipped'] ?? false);
        $needBig = (bool)($r['need_big_model'] ?? false);
        $err = trim((string)($r['error'] ?? ''));
        if ($skipped) {
            // 历史太短无需压缩 = 成功的空操作（OPS ok:true+skipped 对齐），前端继续切换
            return $this->fetchJson([
                'success' => true,
                'skipped' => true,
                'msg' => __('历史较短，无需压缩'),
            ]);
        }
        if (!$ok) {
            $msg = $err !== '' ? $err : __('压缩失败或会话无需压缩');
            return $this->fetchJson([
                'success' => false,
                'skipped' => false,
                'need_big_model' => $needBig,
                'msg' => $msg,
            ]);
        }
        return $this->fetchJson([
            'success' => true,
            'skipped' => false,
            'need_big_model' => false,
            'msg' => __('已压缩'),
            'data' => [
                'model_code' => (string)($r['model_code'] ?? ''),
                'fallback_used' => (bool)($r['fallback_used'] ?? false),
                'est_tokens' => (int)($r['est_tokens'] ?? 0),
            ],
        ]);
    }

    /** POST archive {session_id} —— 归档会话 */
    public function postArchive()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $this->sessionManager->archiveSession($session);
        return $this->fetchJson(['success' => true, 'msg' => __('已归档')]);
    }

    /** POST unarchive {session_id} —— 恢复已归档会话 */
    public function postUnarchive()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $this->sessionManager->unarchiveSession($session);
        return $this->fetchJson(['success' => true, 'msg' => __('已恢复')]);
    }

    /** POST rename {session_id, title} —— 重命名会话（OPS conv-rename 对齐） */
    public function postRename()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 200);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        if ($title === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('标题不能为空')]);
        }
        $session->setData(AgentChatSession::schema_fields_TITLE, $title);
        $session->save();
        return $this->fetchJson(['success' => true, 'msg' => __('已重命名'), 'data' => ['title' => $title]]);
    }

    /** POST delete {session_id, with_assets?} —— 软删除会话；with_assets=1 级联删除关联产物，缺省保留并写孤儿快照 */
    public function postDelete()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $withAssets = !empty($data['with_assets']);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $title = (string)$session->getData(AgentChatSession::schema_fields_TITLE);
        $this->sessionManager->deleteSession($session);
        $lifecycle = ObjectManager::getInstance(\Weline\Agent\Service\AssetLifecycleService::class);
        $assets = $lifecycle->handleSessionDeleted($sessionId, $withAssets, $title !== '' ? $title : ('#' . $sessionId));
        return $this->fetchJson([
            'success' => true,
            'msg' => __('已删除'),
            'data' => ['assets' => $assets],
        ]);
    }

    /** POST report-read {session_id} —— 标记汇报类消息已读（未读角标清零） */
    public function postReportRead()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $meta = $session->getMetadata();
        $meta['last_report_read_at'] = time();
        $session->setMetadata($meta);
        $session->save();
        return $this->fetchJson(['success' => true, 'msg' => __('已标记已读')]);
    }

    /** GET usage?session_id= —— 会话级用量统计 */
    public function getUsage()
    {
        $sessionId = (int)$this->request->getParam('session_id', 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        return $this->fetchJson(['success' => true, 'data' => $ops->usageStats($sessionId)]);
    }

    /** GET mention-candidates?project_id= —— @提及候选（candidates 平铺 + groups 分组，向后兼容） */
    public function getMentionCandidates()
    {
        $projectId = (int)$this->request->getParam('project_id', 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        $groups = $ops->mentionCandidateGroups($projectId);
        return $this->fetchJson([
            'success' => true,
            'data' => [
                'candidates' => $groups['candidates'],
                'groups' => $groups['groups'],
            ],
        ]);
    }

    /** GET mention-tree?project_id= —— @提及树：组织(角色层级)→项目→角色→智能体实例 + kb/files（mention-grouped-dispatch §5.1） */
    public function getMentionTree()
    {
        $projectId = (int)$this->request->getParam('project_id', 0);
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => $ops->mentionTree($projectId),
        ]);
    }

    /** GET mentions?project_id=&session_id=&target_role_id=&instance_session_id=&status=&limit= —— @操作审计查询 */
    public function getMentions()
    {
        $ops = ObjectManager::getInstance(\Weline\Agent\Service\MentionAuditService::class);
        return $this->fetchJson([
            'success' => true,
            'data' => [
                'mentions' => $ops->query([
                    'project_id' => (int)$this->request->getParam('project_id', 0),
                    'session_id' => (int)$this->request->getParam('session_id', 0),
                    'target_role_id' => (int)$this->request->getParam('target_role_id', 0),
                    'instance_session_id' => (int)$this->request->getParam('instance_session_id', 0),
                    'status' => trim((string)$this->request->getParam('status', '')),
                    'limit' => (int)$this->request->getParam('limit', 100),
                ]),
            ],
        ]);
    }

    /** POST scan-providers —— 本地/内网 AI 供应商自动发现并刷新模型清单（复用 Weline_Ai LocalProviderDiscoveryService） */
    public function postScanProviders()
    {
        try {
            $discovery = ObjectManager::getInstance(\Weline\Ai\Service\Provider\LocalProviderDiscoveryService::class);
            $scan = $discovery->scan(['timeout' => 3, 'max_models' => 50]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        $models = [];
        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable) {
        }
        try {
            $rows = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                ->reset()->clearQuery()
                ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(\Weline\Ai\Model\AiModel::schema_fields_PRIMARY_MODALITY, \Weline\Ai\Model\AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(\Weline\Ai\Model\AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(\Weline\Ai\Model\AiModel::schema_fields_ID, 'ASC')
                ->limit(200)
                ->select()->fetchArray();
            foreach (is_array($rows) ? $rows : [] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $mCode = (string)($m['model_code'] ?? '');
                $mName = (string)($m['model_name'] ?? $m['name'] ?? $mCode);
                $ctxTokens = $modelCtx ? $modelCtx->contextTokens($mCode, $mName) : 0;
                $models[] = [
                    'code' => $mCode,
                    'name' => $mName,
                    'ctx' => $ctxTokens,
                    'ctx_label' => $ctxTokens > 0 && $modelCtx ? $modelCtx->fmtCtx($ctxTokens) : '',
                ];
            }
        } catch (\Throwable) {
        }
        return $this->fetchJson(['success' => true, 'data' => ['scan' => $scan, 'models' => $models]]);
    }

    /**
     * GET /agent/api/v1/chat/models —— 全量文本模型目录（树形选择器数据源）
     * 返回 code/name/supplier/is_default/ctx/ctx_label；不设业务上限（本地聚合可达数百个）。
     */
    public function getModels()
    {
        $rows = [];
        try {
            $rows = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                ->reset()->clearQuery()
                ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(\Weline\Ai\Model\AiModel::schema_fields_PRIMARY_MODALITY, \Weline\Ai\Model\AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(\Weline\Ai\Model\AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(\Weline\Ai\Model\AiModel::schema_fields_ID, 'ASC')
                ->limit(1000)
                ->select()->fetchArray();
        } catch (\Throwable) {
        }
        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable) {
        }
        $models = [];
        foreach (is_array($rows) ? $rows : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $mCode = trim((string)($m['model_code'] ?? ''));
            if ($mCode === '') {
                continue;
            }
            $mName = (string)($m['model_name'] ?? $m['name'] ?? $mCode);
            $ctxTokens = $modelCtx ? $modelCtx->contextTokens($mCode, $mName) : 0;
            $models[] = [
                'id' => (int)($m['id'] ?? 0),
                'code' => $mCode,
                'name' => $mName,
                'supplier' => (string)($m['supplier'] ?? ''),
                'is_default' => (int)($m['is_default'] ?? 0),
                'ctx' => $ctxTokens,
                'ctx_label' => $ctxTokens > 0 && $modelCtx ? $modelCtx->fmtCtx($ctxTokens) : '',
            ];
        }
        return $this->fetchJson(['success' => true, 'data' => ['models' => $models]]);
    }

    /** GET model-context?model_code=&model_name= —— 单模型上下文窗口 tokens（OPS /api/modelctx 对齐） */
    public function getModelContext()
    {
        $code = trim((string)$this->request->getParam('model_code', ''));
        $name = trim((string)$this->request->getParam('model_name', ''));
        $payload = null;
        try {
            $mc = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
            $ctx = $mc->contextTokens($code, $name);
            $payload = ['ctx' => $ctx, 'ctx_label' => $mc->fmtCtx($ctx)];
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        return $this->fetchJson(['success' => true, 'data' => $payload]);
    }

    /** GET session-context?session_id= —— 会话历史估算 tokens + 生效模型（切换守卫用，OPS convCtxTokens 对齐） */
    public function getSessionContext()
    {
        $sessionId = (int)$this->request->getParam('session_id', 0);
        $session = $sessionId > 0 ? $this->sessionManager->getSession($sessionId) : null;
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        $payload = null;
        try {
            $ops = ObjectManager::getInstance(\Weline\Agent\Service\SessionOpsService::class);
            $mc = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
            $messages = $this->sessionManager->getMessageHistory($session, 500);
            $estTokens = $mc->estHistoryTokens($messages);
            $modelCode = $ops->sessionEffectiveModelCode($sessionId);
            // 生效模型名：AiModel 按 code 反查（供 ctx 家族匹配与展示）
            $modelName = '';
            if ($modelCode !== '') {
                $m = (clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class))
                    ->reset()->clearQuery()
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE, $modelCode)
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                    ->limit(1)->find()->fetch();
                if ($m && $m->getId()) {
                    $modelName = (string)$m->getData(\Weline\Ai\Model\AiModel::schema_fields_NAME);
                }
            }
            $ctx = $mc->contextTokens($modelCode, $modelName);
            $payload = [
                'est_tokens' => $estTokens,
                'messages' => count($messages),
                'model_code' => $modelCode,
                'model_name' => $modelName,
                'ctx' => $ctx,
                'ctx_label' => $mc->fmtCtx($ctx),
            ];
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        // fetchJson 内部 throw ResponseTerminateException：必须在 try 外调用，否则被自己的 catch 吞掉
        return $this->fetchJson(['success' => true, 'data' => $payload]);
    }

    /** POST tool-approval {req_id, decision: approved|denied|always} —— 工具审批回写 */
    public function postToolApproval()
    {
        $data = $this->bodyParams();
        $reqId = trim((string)($data['req_id'] ?? ''));
        $decision = strtolower(trim((string)($data['decision'] ?? '')));
        if ($reqId === '' || !in_array($decision, ['approved', 'denied', 'always'], true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('参数无效')]);
        }
        try {
            $row = clone ObjectManager::getInstance(\Weline\Agent\Model\AgentToolApproval::class);
            $row->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentToolApproval::schema_fields_REQ_ID, $reqId)
                ->find()->fetch();
            if (!$row->getId() || !$row->isPending()) {
                return $this->fetchJson(['success' => false, 'msg' => __('审批请求不存在或已处理')]);
            }
            $row->setData(\Weline\Agent\Model\AgentToolApproval::schema_fields_STATUS, $decision);
            $row->setData(\Weline\Agent\Model\AgentToolApproval::schema_fields_RESOLVED_AT, time());
            $row->save();
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('已记录')]);
    }

    /** 解析 JSON body（postSend/postStream 同款容错） */
    private function bodyParams(): array
    {
        $bodyParams = $this->request->getBodyParams();
        $data = is_string($bodyParams) ? json_decode($bodyParams, true) : $bodyParams;
        return is_array($data) ? $data : [];
    }

    /**
     * 生成上下文 ID
     */
    private function generateContextId(): string
    {
        return 'user_' . md5(uniqid('', true));
    }
}
