<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Framework\App\Controller\FrontendController;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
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
        // BUG-198：message 无上限=内存/烧费杠杆面（flow postRun 已有 32KB 钳制，聊天同口径补齐）
        if (strlen((string) $message) > 32768) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('消息过长（32KB 内），请拆分发送'),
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
                'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('发送消息')),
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
        // R274：非 pending（expired/timeout_resolved）已终结，拒绝再答
        if (($qMeta['status'] ?? 'pending') !== 'pending') {
            return $this->fetchJson(['success' => false, 'msg' => __('该问题已过答复时限，系统已按最优解自动处理')]);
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
                return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('答案写入'))]);
            }
            // 问题卡转已答态
            try {
                $choiceService->markAnswered($qMsg, $answers, $displayText);
            } catch (\Throwable $e) {
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'choice_mark_answered');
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

        // R274「答案即操作」：问题卡挂 operation 时，答案由服务端确定性执行
        // （合并/拆解流程等），不烧 LLM 回合——用户点选即所见即所得，与超时
        // 最优解路径共用同一执行器（ChoiceTimeoutService::executeOperation）。
        $timeoutSvc = ObjectManager::getInstance(\Weline\Agent\Service\ChoiceTimeoutService::class);
        $opResult = $timeoutSvc->executeFromAnswers($qMsg, $qMeta, $answers);
        if (is_array($opResult) && !empty($opResult['handled'])) {
            // 用户答案落库 + 已答态（与交互路径同口径）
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
            } catch (\Throwable) {
            }
            try {
                $choiceService->markAnswered($qMsg, $answers, $displayText);
            } catch (\Throwable) {
            }
            $result = is_array($opResult['result'] ?? null) ? $opResult['result'] : [];
            $ok = !empty($result['success']);
            $replyText = $opResult['reply'] ?? ($ok
                ? '已按你的选择执行完毕' . $timeoutSvc->resultLine($result)
                : '执行失败：' . (string)($result['error'] ?? '未知错误'));
            try {
                $this->sessionManager->addMessage(
                    $session,
                    \Weline\Agent\Model\AgentChatMessage::ROLE_SYSTEM,
                    $replyText,
                    [],
                    '',
                    '',
                    ['meta_json' => ['kind' => 'choice_operation_result', 'answer_ref' => $questionId, 'success' => $ok]]
                );
            } catch (\Throwable) {
            }
            return $this->fetchJson([
                'success' => true,
                'msg' => $ok ? __('已按你的选择执行') : __('执行失败'),
                'data' => [
                    'routed' => 'operation',
                    'operation_success' => $ok,
                    'operation_result' => $result,
                    'session_id' => $sessionId,
                ],
            ]);
        }

        // 4) 交互路径（BUG-284 流式化）：本端点只做验证+已答态标记+answer_meta 下发，
        // 回合改由前端 runtime_task（agent.chat_turn）流式驱动——修复前此处同步 runTurn
        // 全程阻塞 4-9s+（工具循环更久），卡片「提交中…」冻结零渐进反馈，与普通发送的
        // SSE 流式架构体验断层。验证前置语义不变：问题归属/幂等/会话存在已在本端点核验，
        // meta_json_extra 再经 AgentChatTurnTaskHandler 白名单形状校验双保险。
        // 问题卡先转已答态：即使回合启动失败，用户的选择也已成立不丢（幂等分支
        // 已答直接返回 success，前端可安全重试）。
        try {
            $choiceService->markAnswered($qMsg, $answers, $displayText);
        } catch (\Throwable) {
        }
        return $this->fetchJson([
            'success' => true,
            'msg' => __('答案已受理'),
            'data' => [
                'routed' => 'turn',
                'session_id' => $sessionId,
                'answer_meta' => $answerMeta,
            ],
        ]);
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
        // BUG-198：message 无上限=内存/烧费杠杆面（flow postRun 已有 32KB 钳制，聊天同口径补齐）
        if (strlen((string) $message) > 32768) {
            return $this->fetchJson([
                'success' => false,
                'msg' => __('消息过长（32KB 内），请拆分发送'),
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
                'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('流式接收消息')),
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
            // BUG-196：异常不再直通 content 流冒充正文——人化收口+留证
            $failureMsg = \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('生成回复'));
        }

        if ($result === null || !$result->success) {
            $err = $result === null ? $failureMsg : ($result->error ?: (string)__('未知错误'));
            // BUG-196：result->error 同样可能裸机器串——人话判定再走一道
            if ($result !== null && $result->error && preg_match('/[\x{4e00}-\x{9fff}]/u', (string)$result->error) !== 1) {
                error_log('[weline-agent-api] stream turn error passthrough: ' . mb_substr((string)$result->error, 0, 300));
                $err = (string)__('回复生成失败，请稍后重试');
            }
            echo "data: " . json_encode(['type' => 'content', 'content' => '⚠ ' . $err], JSON_UNESCAPED_UNICODE) . "\n\n";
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
        // BUG-78：limit 直通 SQL 无钳制——limit=100000 是内存/DoS 杠杆。钳 200（与 Task.php 同范式）
        $limit = max(1, min(200, (int) $this->request->getParam('limit', 50)));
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
            } catch (\Throwable $e) {
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'session_viewed_cascade');
            }
        }

        // 待审批工具调用：审批请求 SSE 只在回合可见时渲染卡片——用户切走会话
        // 或刷新页面时卡片丢失，但引擎仍在等审批（最长 120s）。随历史下发
        // pending 列表，前端重开会话即可补回审批卡，避免审批无声超时。
        //
        // BUG-99 懒收割：pending 行的真实等待方是引擎轮询循环，120s 超时后
        // 引擎已按 timeout 继续（行状态由引擎侧翻，但 worker 死亡/reload 时
        // 行永远留在 pending——生产实证 4 行横跨 4 天）。陈旧 pending 补回
        // 前端是「活卡死引擎」：用户点了审批无人消费，行永远挂着。此处按
        // 审批超时时限（120s+30s 余量）甄别：超龄行就地翻 timeout 并剔除。
        $pendingApprovals = [];
        try {
            $apRows = (clone ObjectManager::getInstance(AgentToolApproval::class))
                ->reset()->clearQuery()
                ->where(AgentToolApproval::schema_fields_SESSION_ID, $sessionId)
                ->where(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_PENDING)
                ->select()
                ->fetch()->toModels();
            $approvalTtl = 150; // APPROVAL_TIMEOUT_SECONDS(120) + 30s 轮询余量
            foreach ($apRows as $apRow) {
                // 判龄用 created_at(int unix，时区无关)：datetime 自动列(create_time)
                // 由 DB 按本地时区写、PHP 按 UTC 解析——跨时区部署下年龄计算全线
                // 失真（实测 PHP=UTC DB=Asia/Shanghai 时差 8h，年龄为负）。
                // created_at 由引擎创建时显式写 unix 时间戳（BUG-99 修复同步立法）；
                // NULL 行全是修复前遗留（最早 11-26，必然超龄）——视同超龄收割。
                $createdAt = (int)$apRow->getData(AgentToolApproval::schema_fields_CREATED_AT);
                $age = $createdAt > 0 ? (time() - $createdAt) : PHP_INT_MAX;
                if ($age > $approvalTtl) {
                    // 超龄 = 引擎侧必已按 timeout 走完（或引擎已死无人消费）——
                    // 懒收割为 timeout 终态，不补回前端死卡
                    try {
                        $fresh = clone ObjectManager::getInstance(AgentToolApproval::class);
                        $fresh->clearData()->load((int)$apRow->getData(AgentToolApproval::schema_fields_APPROVAL_ID));
                        if ($fresh->getId() && $fresh->isPending()) {
                            $fresh->setData(AgentToolApproval::schema_fields_STATUS, AgentToolApproval::STATUS_TIMEOUT);
                            $fresh->setData(AgentToolApproval::schema_fields_RESOLVED_AT, time());
                            $fresh->save();
                        }
                    } catch (\Throwable $e) {
                        \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'approval_timeout_save');
                    }
                    continue;
                }
                // 剩余审批时限下发（BUG-100 倒计时 UX 立法）：与 approval_request SSE
                // 同构的 timeout 字段——补回卡与实时卡前端共用同一渲染路径，缺该字段
                // 补回卡倒计时不成立。引擎死亡窗口 = created_at + 120s（不含收割余量）。
                $approvalWindow = 120;
                $remaining = $createdAt > 0 ? max(0, $approvalWindow - (time() - $createdAt)) : $approvalWindow;
                $pendingApprovals[] = [
                    'req_id' => (string)$apRow->getData(AgentToolApproval::schema_fields_REQ_ID),
                    'skill_code' => (string)$apRow->getData(AgentToolApproval::schema_fields_SKILL_CODE),
                    // 与 approval_request SSE 同构：解码为数组，前端统一走 JSON.stringify 美化
                    'arguments' => json_decode((string)$apRow->getData(AgentToolApproval::schema_fields_ARGUMENTS), true) ?: [],
                    // 审批种类分流（权限审批链 2026-12-01）：缺省 'tool' 兼容修复前旧行
                    'kind' => (string)$apRow->getData(AgentToolApproval::schema_fields_KIND) ?: 'tool',
                    'missing_grants' => json_decode((string)$apRow->getData(AgentToolApproval::schema_fields_MISSING_GRANTS), true) ?: [],
                    'timeout' => $remaining,
                ];
            }
        } catch (\Throwable) {
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'session' => $session->getData(),
                // 上游创建者（流程/节点）：聊天页据此渲染「返回流程并高亮」入口
                'origin' => $this->resolveSessionOrigin($session),
                'messages' => array_map(function ($m) {
                    $data = $m->getData();
                    // 反思标记剥除（2026-11-28 BUG-16 立法）：<!--SOP:/-->
                    // <!--REFLECT:--> 是机器可读反思通道——收割沉淀进知识库/轨迹后，
                    // 原文不应渲染给用户（模型把它们写成 HTML 注释形态，markdown
                    // 安全渲染按文本原样展示 → 用户看到一整块机器废料）。
                    // 收割在入库前已完成（harvestReflection），此处仅影响展示层，
                    // DB 原文不动。
                    if (isset($data['content']) && is_string($data['content'])) {
                        $data['content'] = self::stripReflectionMarkup($data['content']);
                    }
                    return $data;
                }, $messages),
                'pending_approvals' => $pendingApprovals,
            ],
        ]);
    }

    /**
     * 会话来源（上游创建者）：流程运行会话 / 画布节点派单会话 → 可回到流程并高亮。
     *
     * @return array{type:string,flow_id:int,flow_name:string,run_id:int,node_key:string}|array{}
     */
    private function resolveSessionOrigin(AgentChatSession $session): array
    {
        $flowId = 0;
        $runId = 0;
        $nodeKey = '';
        $contextId = (string)$session->getData(AgentChatSession::schema_fields_CONTEXT_ID);
        // 1) 画布节点任务会话：context_id = flow_canvas:task:<flowId>:<nodeKey>（getNodeSessions 同口径）
        if (preg_match('/^flow_canvas:task:(\d+):(.+)$/', $contextId, $m)) {
            $flowId = (int)$m[1];
            $nodeKey = trim((string)$m[2]);
        }
        // 2) 运行会话：context_id = flow_run_<runId> 或 metadata.flow_run_id（FlowRunner::resolveRunSession）
        if ($flowId <= 0 && $runId <= 0 && preg_match('/^flow_run_(\d+)$/', $contextId, $m)) {
            $runId = (int)$m[1];
        }
        if ($runId <= 0) {
            try {
                $meta = $session->getMetadata();
                $runId = (int)($meta['flow_run_id'] ?? 0);
            } catch (\Throwable) {
            }
        }
        if ($runId > 0) {
            try {
                $run = ObjectManager::getInstance(AgentFlowRun::class);
                $run->clearData()->load($runId);
                if ($run->getId()) {
                    $flowId = $flowId > 0 ? $flowId : (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID);
                }
            } catch (\Throwable) {
            }
        }
        if ($flowId <= 0) {
            return [];
        }
        // 3) 节点：会话内最新一条带 meta_json 的消息（{flow_run_id, node_key}），run 对得上才采信
        if ($nodeKey === '') {
            try {
                $msgModel = ObjectManager::getInstance(\Weline\Agent\Model\AgentChatMessage::class);
                $msg = (clone $msgModel)->reset()->clearQuery()
                    ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_SESSION_ID, (int)$session->getId())
                    ->where(\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON, '%"node_key"%', 'LIKE')
                    ->order(\Weline\Agent\Model\AgentChatMessage::schema_fields_MESSAGE_ID, 'DESC')
                    ->limit(1)->find()->fetch();
                if ($msg && $msg->getId()) {
                    $meta = json_decode((string)$msg->getData(\Weline\Agent\Model\AgentChatMessage::schema_fields_META_JSON), true);
                    if (is_array($meta)
                        && ($runId <= 0 || (int)($meta['flow_run_id'] ?? 0) === $runId)
                        && trim((string)($meta['node_key'] ?? '')) !== '') {
                        $nodeKey = trim((string)$meta['node_key']);
                    }
                }
            } catch (\Throwable) {
            }
        }
        try {
            $flow = ObjectManager::getInstance(AgentFlow::class);
            $flow->clearData()->load($flowId);
            if (!$flow->getId()) {
                return [];
            }
            return [
                'type' => 'flow',
                'flow_id' => $flowId,
                'flow_name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
                'run_id' => $runId,
                'node_key' => $nodeKey,
            ];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 剥除反思标记块：<!--SOP:key-->…<!--/SOP--> 与 <!--REFLECT:摘要-->…<!--/REFLECT-->，
     * 含未闭合尾部（流式截断/模型忘记收尾的场景）。
     */
    private static function stripReflectionMarkup(string $content): string {
        if (!str_contains($content, '<!--SOP:') && !str_contains($content, '<!--REFLECT:')) {
            return $content;
        }
        // 闭合块整块剥除
        $content = (string)preg_replace('/<!--(?:SOP|REFLECT):[^>]*-->.*?<!--\/(?:SOP|REFLECT)-->/su', '', $content);
        // 未闭合尾部剥除（从标记起始到文末）
        $content = (string)preg_replace('/<!--(?:SOP|REFLECT):[^>]*-->.*$/su', '', $content);
        // 收敛多余空行
        return trim((string)preg_replace("/\n{3,}/", "\n\n", $content));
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
        // BUG-78：limit 直通 SQL 无钳制，钳 100（会话列表是轻量摘要，超出分页无实际场景）
        $limit = max(1, min(100, (int) $this->request->getParam('limit', 50)));
        // status=archived：查看已归档会话（归档前 UI 不可达，需可恢复入口）
        $wantArchived = strtolower((string) $this->request->getParam('status', 'active')) === 'archived';
        // BUG-251：服务端检索/分页——2600+ 活跃会话装船 limit=100 意味着 96% 会话
        // 不可见不可检索（客户端过滤只对已加载 100 条生效）。q 走 SQL concat_like
        // （标题/agent_code/session_id 单关键词），offset 支持「加载更多」深挖。
        $q = trim((string) $this->request->getParam('q', ''));
        $offset = max(0, (int) $this->request->getParam('offset', 0));

        if (empty($contextId)) {
            $contextId = $this->generateContextId();
        }

        $statusWanted = $wantArchived ? AgentChatSession::STATUS_ARCHIVED : AgentChatSession::STATUS_ACTIVE;
        $sessions = [];
        $sessionWarnings = [];
        // BUG-251：检索/分页时 SQL 层拉深——q 过滤后命中稀疏于全表（前 100 可能零命中
        // 但深处有货），offset 分页同理需要越过头部。无检索无分页时保持原 limit 语义。
        // 深挖上限 2000 行/通道：会话摘要是轻量行，2000×2 通道内存无虞，更深无实际场景。
        $deepFetch = ($q !== '' || $offset > 0);
        $sqlFetchLimit = $deepFetch ? 2000 : min($limit, 100);
        $applyQ = static function ($query) use ($q) {
            if ($q !== '') {
                // concat_like 单关键词 OR 语义（title/session_id 任一命中），
                // 且整体是一个 AND 项——避免扁平 OR 逻辑冲垮 channel/status 约束（优先级陷阱）。
                // 注意：会话表无 agent_code 列（实例身份在 role_id/metadata），
                // 引用不存在的列/常量会让整个查询进 catch 归零（验收实证）。
                $query->concat_like(
                    AgentChatSession::schema_fields_TITLE . ',' . AgentChatSession::schema_fields_SESSION_ID,
                    '%' . $q . '%'
                );
            }
            return $query;
        };
        if ($channel === 'all' || $channel === AgentChatSession::CHANNEL_WEB) {
            try {
                $webQuery = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_WEB)
                    ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
                    ->where(AgentChatSession::schema_fields_STATUS, $statusWanted);
                $applyQ($webQuery);
                $webRows = $webQuery
                    ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                    ->limit($sqlFetchLimit)
                    ->select()->fetch()->toModels();
                foreach ($webRows as $s) {
                    $sessions[] = $s;
                }
            } catch (\Throwable $e) {
                // BUG-197：web 会话合并失败原空吞=列表半边静默缺失，降级 warnings 可辨
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'web_sessions_merge');
                $sessionWarnings[] = $wantArchived ? __('部分已归档会话加载失败，列表可能不完整') : __('部分会话加载失败，列表可能不完整');
            }
        }
        if ($channel === 'all') {
            try {
                $agentQuery = (clone ObjectManager::getInstance(AgentChatSession::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_AGENT)
                    ->where(AgentChatSession::schema_fields_STATUS, $statusWanted);
                $applyQ($agentQuery);
                $agentSessions = $agentQuery
                    ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
                    ->limit($sqlFetchLimit)
                    ->select()->fetch()->toModels();
                foreach ($agentSessions as $s) {
                    $sessions[] = $s;
                }
            } catch (\Throwable $e) {
                // BUG-197：实例会话合并失败原空吞=列表半边静默缺失，降级 warnings 可辨
                \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'agent_sessions_merge');
                $sessionWarnings[] = __('部分协作会话加载失败，列表可能不完整');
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

        // BUG-251：合并排序后的分页窗口——offset 切片+has_more 供前端「加载更多」；
        // 无分页参数时行为与历史一致（limit 截断在 SQL 已生效，这里切片是幂等对齐）
        $totalMerged = count($out);
        if ($deepFetch) {
            $out = array_slice($out, $offset, $limit);
        } else {
            $out = array_slice($out, 0, $limit);
        }
        $hasMore = $deepFetch
            ? ($offset + count($out)) < $totalMerged
            : $totalMerged > count($out);

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'sessions' => $out,
                'warnings' => $sessionWarnings,
                'has_more' => $hasMore,
                'total' => $totalMerged,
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
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'workmode_resolve');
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
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('扫描供应商'))]);
        }
        $models = [];
        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'model_context_service');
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
        } catch (\Throwable $e) {
            // BUG-197：模型目录查询失败原空吞=空列表与「未配置模型」不可区分
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'model_catalog_query');
            $catalogBroken = true;
        }
        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable $e) {
            \Weline\Agent\Service\ExceptionHumanizer::swallow($e, 'model_context_service');
        }
        // BUG-351 策展①：面向用户的选择器不应暴露内部/测试供应商行——
        // fake/ollama_webui_test 是纯测试残留，污染目录且可选中必败。
        $hiddenSuppliers = ['fake' => true, 'ollama_webui_test' => true];
        $models = [];
        foreach (is_array($rows) ? $rows : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $mCode = trim((string)($m['model_code'] ?? ''));
            if ($mCode === '') {
                continue;
            }
            $supplier = (string)($m['supplier'] ?? '');
            if (isset($hiddenSuppliers[$supplier])) {
                continue;
            }
            $mName = (string)($m['model_name'] ?? $m['name'] ?? $mCode);
            $ctxTokens = $modelCtx ? $modelCtx->contextTokens($mCode, $mName) : 0;
            $ctxAuto = $modelCtx ? $modelCtx->isAutoContext($mCode, $mName) : false;
            $models[] = [
                'id' => (int)($m['id'] ?? 0),
                'code' => $mCode,
                'name' => $mName,
                'supplier' => $supplier,
                'is_default' => (int)($m['is_default'] ?? 0),
                'ctx' => $ctxTokens,
                'ctx_auto' => $ctxAuto,
                'ctx_label' => $ctxTokens > 0 && $modelCtx ? ($ctxAuto ? __('自动', 'Auto') : $modelCtx->fmtCtx($ctxTokens)) : '',
            ];
        }
        // BUG-351 策展②：同名归并——同一显示名多源行（auto/x 路由行 vs infistar/github-copilot
        // 直连行）在选择器里是 N 个无法区分的重复项。归并规则：保留 ctx 大者（信息更全），
        // ctx 并列时优先非 auto/ 前缀行（直连行语义更确定），其余行并入 alternatives 供 debug。
        // is_default 行恒胜（用户显式钉选不可被归并挤掉）。
        $byName = [];
        foreach ($models as $row) {
            $key = mb_strtolower(trim((string)$row['name']));
            if ($key === '') {
                $key = mb_strtolower($row['code']);
            }
            if (!isset($byName[$key])) {
                $byName[$key] = $row;
                continue;
            }
            $cur = $byName[$key];
            $win = $cur;
            if (($row['is_default'] ?? 0) > ($cur['is_default'] ?? 0)) {
                $win = $row;
            } elseif (($row['is_default'] ?? 0) === ($cur['is_default'] ?? 0)) {
                if (($row['ctx'] ?? 0) > ($cur['ctx'] ?? 0)) {
                    $win = $row;
                } elseif (($row['ctx'] ?? 0) === ($cur['ctx'] ?? 0)
                    && strpos((string)$cur['code'], 'auto/') === 0
                    && strpos((string)$row['code'], 'auto/') !== 0) {
                    $win = $row;
                }
            }
            if ($win !== $cur) {
                $win['alternatives'] = array_merge((array)($win['alternatives'] ?? []), [$cur['code']]);
                $byName[$key] = $win;
            } else {
                $cur['alternatives'] = array_merge((array)($cur['alternatives'] ?? []), [$row['code']]);
                $byName[$key] = $cur;
            }
        }
        $models = array_values($byName);
        // 策展③排序：默认钉选最前，其后按 ctx 降序（大窗模型通常是旗舰），同名升序稳定
        usort($models, function ($a, $b) {
            $d = ($b['is_default'] ?? 0) <=> ($a['is_default'] ?? 0);
            if ($d !== 0) return $d;
            $c = ($b['ctx'] ?? 0) <=> ($a['ctx'] ?? 0);
            if ($c !== 0) return $c;
            return strcasecmp((string)$a['name'], (string)$b['name']);
        });
        return $this->fetchJson(['success' => true, 'data' => [
            'models' => $models,
            'catalog_error' => !empty($catalogBroken) ? (string)__('模型目录加载失败，列表可能不完整') : '',
        ]]);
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
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('读取会话上下文'))]);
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
            // 脱壳回合的工具广告面：客户端 worker 必须拿到与角色同源的技能工具表，
            // 否则「脱壳」只剩聊天、不能执行任何工具（用户 2026-12-11 指出）。
            $tools = [];
            try {
                $role = $session->getRole();
                if ($role && $role->getId()) {
                    $skillManager = ObjectManager::getInstance(\Weline\Agent\Service\SkillPackageManager::class);
                    $validator = ObjectManager::getInstance(\Weline\Agent\Service\PermissionValidator::class);
                    $tools = \array_values(\array_filter(
                        $skillManager->getToolsForRole($role, []),
                        static fn (array $t): bool => $validator->canEverUse((string)($t['name'] ?? ''), $role)
                    ));
                }
            } catch (\Throwable) {
            }
            $payload['tools'] = $tools;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('读取会话上下文'))]);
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
            // 权限审批「本会话授权」（2026-12-01 立法）：missing_grants 授权串服务端
            // 写会话 config granted_permissions——引擎 120s 超时后批准仍生效（用户
            // 重发消息即经 extraGrants 合并转正），引擎侧不写避免「超时后批准丢授权」。
            // 会话级收窄（非角色级永久放权）是有意设计：永久修复走 role.manage/后台表单。
            // tool 类审批的「始终允许」走引擎 auto_approve_tools 原通道，不变。
            if ($decision === 'always'
                && (string)$row->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_KIND) === 'permission') {
                try {
                    $missing = json_decode((string)$row->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_MISSING_GRANTS), true);
                    if (is_array($missing) && $missing !== []) {
                        $approvalSession = $this->sessionManager->getSession((int)$row->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_SESSION_ID));
                        if ($approvalSession) {
                            $config = $this->sessionManager->getSessionConfig($approvalSession);
                            $granted = array_map('strval', (array)($config['granted_permissions'] ?? []));
                            foreach ($missing as $grant) {
                                $grant = trim((string)$grant);
                                if ($grant !== '' && !in_array($grant, $granted, true)) {
                                    $granted[] = $grant;
                                }
                            }
                            $this->sessionManager->setSessionConfig($approvalSession, ['granted_permissions' => array_values($granted)]);
                        }
                    }
                } catch (\Throwable) {
                    // 授权落地失败不阻断决定回写——本次 approved/always 决定引擎照常吃
                }
            }
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 终止控制流原样穿透（ResponseTerminateException extends Error，catch(\Throwable) 会误吞）
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('记录审批'))]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('已记录')]);
    }

    /**
     * 语音转写兜底：浏览器 Web Speech API 不可达时，前端 MediaRecorder
     * 录音上传 base64 音频 → 网关 input_audio 多模态转写。
     * POST /agent/api/v1/chat/transcribe  {audio_base64, format?}
     */
    public function postTranscribe()
    {
        $data = $this->bodyParams();
        $audio = (string)($data['audio_base64'] ?? '');
        $format = (string)($data['format'] ?? 'webm');
        if (trim($audio) === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('音频数据为空')]);
        }
        // BUG-198：audio_base64 无上限=内存炸弹面（解码前 strlen 即成本），钳 14MB ≈ 原始 10MB
        if (strlen($audio) > 14680064) {
            return $this->fetchJson(['success' => false, 'msg' => __('音频过大（10 分钟内/10MB 内），请分段录制')]);
        }
        try {
            $service = ObjectManager::getInstance(\Weline\Agent\Service\AgentTranscribeService::class);
            $text = $service->transcribe($audio, $format);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('语音转写'))]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['text' => $text]]);
    }

    /**
     * 配置用户自定义模型（聊天界面「添加自定义模型」）
     * POST /agent/api/v1/chat/custom-model {name, model_code, base_url, api_key?}
     *
     * 落库为「自定义供应商 + 供应商账户 + 模型」三件套，与 Ai 后台同源：
     * 创建后 is_active=1 / text2text，立刻出现在模型选择器目录。
     */
    public function postCustomModel()
    {
        $data = $this->bodyParams();
        try {
            $result = ObjectManager::getInstance(\Weline\Ai\Service\Provider\UserCustomModelService::class)->upsert(
                (string)($data['name'] ?? ''),
                (string)($data['model_code'] ?? ''),
                (string)($data['base_url'] ?? ''),
                (string)($data['api_key'] ?? '')
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fetchJson(['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('保存自定义模型'))]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('模型已保存，可直接选择'), 'data' => $result]);
    }

    /**
     * 列出聊天界面创建的自定义模型
     * GET /agent/api/v1/chat/custom-models
     */
    public function getCustomModels()
    {
        $models = ObjectManager::getInstance(\Weline\Ai\Service\Provider\UserCustomModelService::class)->list();
        return $this->fetchJson(['success' => true, 'data' => ['models' => $models]]);
    }

    /**
     * 移除（停用）一个自定义模型
     * POST /agent/api/v1/chat/custom-model-remove {model_code}
     */
    public function postCustomModelRemove()
    {
        $data = $this->bodyParams();
        $code = trim((string)($data['model_code'] ?? ''));
        if ($code === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('模型代码不能为空')]);
        }
        try {
            $ok = ObjectManager::getInstance(\Weline\Ai\Service\Provider\UserCustomModelService::class)->remove($code);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('移除自定义模型'))]);
        }
        return $this->fetchJson([
            'success' => $ok,
            'msg' => $ok ? __('模型已移除（Ai 后台仍可恢复）') : __('未找到该自定义模型'),
        ]);
    }

    /**
     * 脱壳回合消息落账（只记录，不触发服务端智能体）
     * POST /agent/api/v1/chat/append {session_id, role, content}
     *
     * 客户端 worker 执行回合后把 user/assistant 消息写回会话台账，
     * 与 DetachedAgentBridge 的轨迹记录互补（内容 vs 事件）。
     */
    public function postAppend()
    {
        $data = $this->bodyParams();
        $sessionId = (int)($data['session_id'] ?? 0);
        $role = strtolower(trim((string)($data['role'] ?? '')));
        $content = (string)($data['content'] ?? '');
        if ($sessionId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        if (!in_array($role, ['user', 'assistant'], true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('role 只允许 user/assistant')]);
        }
        if (trim($content) === '' || strlen($content) > 1048576) {
            return $this->fetchJson(['success' => false, 'msg' => __('内容为空或过大')]);
        }
        $session = $this->sessionManager->getSession($sessionId);
        if (!$session) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话不存在')]);
        }
        try {
            $msg = $this->sessionManager->addMessage($session, $role, $content);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('写入失败：%{1}', [$e->getMessage()])]);
        }
        return $this->fetchJson(['success' => true, 'data' => ['message_id' => (int)$msg->getId()]]);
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
