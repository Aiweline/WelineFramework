<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Backend;

use Weline\Agent\Service\AgentRuntimeService;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\Acl\Acl;
use Weline\Framework\Http\Sse\SseWriter;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentChatSession;

/**
 * 聊天控制台控制器
 */
#[Acl('Weline_Agent::console', '聊天控制台', '与 AI 智能体对话', '', parent_source: 'Weline_Agent::agent')]
class Chat extends BackendController
{
    public function __construct(
        private readonly AgentRole $roleModel,
        private readonly AgentChatSession $sessionModel,
        private readonly AgentRuntimeService $runtimeService,
    ) {}

    #[Acl('Weline_Agent::console_index', '聊天界面', '', '访问聊天控制台')]
    public function getIndex()
    {
        $roles = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
            ->order(AgentRole::schema_fields_NAME, 'ASC')
            ->select()
            ->fetchArray();

        $recentSessions = $this->sessionModel->reset()
            ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
            ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_WEB)
            ->order(AgentChatSession::schema_fields_UPDATED_AT, 'DESC')
            ->limit(12)
            ->select()
            ->fetchArray();

        $this->assign('roles', $roles);
        $this->assign('recent_sessions', $recentSessions);
        return $this->fetch();
    }

    /**
     * SSE 流式对话端点。
     *
     * 为什么必须是流式：同步 sendMessage 走 /api/framework/query-bin，nginx 对 /api/
     * 的 proxy_read_timeout 是 90s，而真实 LLM 同步往返实测 180s 级——超 90s 的回合
     * 客户端永远拿到网关错误（回复其实已在服务端落库但用户永远看不见，且重复发送
     * 会制造并发交错回合）。SSE 首帧秒级到达、心跳/增量文本持续续约，读取超时永不触发。
     *
     * 为什么必须走 SseWriter 而非原生 header()+echo：
     * 原生 header() 在框架 Response 管线中不生效（WLS 响应头走 HeaderCollector），
     * 客户端收到 text/html；且输出经 FiberOutputBuffer 缓冲后 ensureDocumentCspMetaApplied
     * 判定 text/html 通过、把 CSP meta prepend 进 SSE 流首包——浏览器 fetch 读到的
     * content-type 非 text/event-stream 直接报错。SseWriter 在 WLS 下直写 socket 构建
     * 完整响应（含 Set-Cookie 收集），并让路由层（Core.php sse_context_return）跳过
     * Response 缓冲管线——无 CSP 污染且是真流式。
     */
    #[Acl('Weline_Agent::console_index', '聊天界面', '', '访问聊天控制台')]
    public function postStream()
    {
        $bodyParams = $this->request->getBodyParams();
        $data = is_string($bodyParams) ? json_decode($bodyParams, true) : $bodyParams;
        if (!is_array($data)) {
            $data = [];
        }

        $message = trim((string)($data['message'] ?? ''));
        $sessionId = (int)($data['session_id'] ?? 0);
        $roleCode = trim((string)($data['role_code'] ?? ''));
        $channel = trim((string)($data['channel'] ?? AgentChatSession::CHANNEL_WEB));
        $contextId = trim((string)($data['context_id'] ?? ''));

        if ($message === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('消息不能为空')]);
        }
        if ($roleCode === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('请先选择角色')]);
        }

        $turn = [
            'prompt' => $message,
            'channel' => $channel !== '' ? $channel : AgentChatSession::CHANNEL_WEB,
            'context_id' => $contextId !== '' ? $contextId : ('backend-console-' . $roleCode),
            'role_code' => $roleCode,
            'guard_concurrent' => true,
        ];
        if ($sessionId > 0) {
            $turn['session_id'] = $sessionId;
        }

        try {
            $role = $this->runtimeService->resolveRole($turn);
            $session = $this->runtimeService->resolveSession($turn, $role, $this->runtimeService->resolveProject($turn));
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('解析回合'))]);
        }
        $turn['session_id'] = (int)$session->getId();

        // 同源后台页面，禁通配 CORS（参照 Frontend\Controller\Api\Stream）
        $sse = (new SseWriter())->setCorsOrigin(null);
        $sse->start();
        // 帧协议与前端 agent-admin-chat.js 的 handleFrame 契约：仅 data: 行，
        // type ∈ session/event/content/error/done。sendData 不携带 id/event 游标行
        // （fetch 消费不依赖 Last-Event-ID，游标行纯属冗余）。
        $sse->sendData(['type' => 'session', 'session_id' => $session->getId()]);

        $turn['on_event'] = static function (string $type, array $eventData = []) use ($sse): void {
            $sse->sendData(['type' => 'event', 'event' => $type, 'data' => $eventData]);
        };
        $turn['stream_callback'] = static function (string $content) use ($sse): void {
            $sse->sendData(['type' => 'content', 'content' => $content]);
        };

        $failureMsg = '';
        try {
            $result = $this->runtimeService->runTurn($turn);
        } catch (\Throwable $e) {
            $result = null;
            $failureMsg = $e->getMessage();
        }

        if ($result === null || !$result->success) {
            $err = $result === null ? $failureMsg : ($result->error ?: 'Unknown error');
            $sse->sendData(['type' => 'error', 'message' => (string)$err]);
        }

        $sse->sendData(['type' => 'done']);
        $sse->close();

        return '';
    }

    /**
     * 工具审批回写（镜像 Api/V1/Chat::postToolApproval）。
     *
     * 为什么控制台必须有审批入口：本页的存在意义是「验证技能是否可用」——
     * 审批类技能（requires_confirmation/is_dangerous，如 shell.execute）没有审批
     * 通道时回合必 120s 超时死亡，验证台的核心职责对最需要验证的技能完全失效。
     */
    #[Acl('Weline_Agent::console_index', '聊天界面', '', '访问聊天控制台')]
    public function postApprove()
    {
        $bodyParams = $this->request->getBodyParams();
        $data = is_string($bodyParams) ? json_decode($bodyParams, true) : $bodyParams;
        if (!is_array($data)) {
            $data = [];
        }
        $reqId = trim((string)($data['req_id'] ?? ''));
        $decision = strtolower(trim((string)($data['decision'] ?? '')));
        if ($reqId === '' || !in_array($decision, ['approved', 'denied', 'always'], true)) {
            return $this->fetchJson(['success' => false, 'msg' => __('参数无效')]);
        }
        try {
            $approval = clone \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentToolApproval::class);
            $approval->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentToolApproval::schema_fields_REQ_ID, $reqId)
                ->find()->fetch();
            if (!$approval->getId() || !$approval->isPending()) {
                return $this->fetchJson(['success' => false, 'msg' => __('审批请求不存在或已处理')]);
            }
            $approval->setData(\Weline\Agent\Model\AgentToolApproval::schema_fields_STATUS, $decision);
            $approval->setData(\Weline\Agent\Model\AgentToolApproval::schema_fields_RESOLVED_AT, time());
            $approval->save();
            // 权限审批「本会话授权」（镜像 Api/V1/Chat::postToolApproval 立法）：
            // missing_grants 授权串服务端写会话 config granted_permissions，
            // 后续 validate/canEverUse 经 extraGrants 合并转正。
            if ($decision === 'always'
                && (string)$approval->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_KIND) === 'permission') {
                try {
                    $missing = json_decode((string)$approval->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_MISSING_GRANTS), true);
                    if (is_array($missing) && $missing !== []) {
                        $sm = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Service\ChatSessionManager::class);
                        $approvalSession = $sm->getSession((int)$approval->getData(\Weline\Agent\Model\AgentToolApproval::schema_fields_SESSION_ID));
                        if ($approvalSession) {
                            $config = $sm->getSessionConfig($approvalSession);
                            $granted = array_map('strval', (array)($config['granted_permissions'] ?? []));
                            foreach ($missing as $grant) {
                                $grant = trim((string)$grant);
                                if ($grant !== '' && !in_array($grant, $granted, true)) {
                                    $granted[] = $grant;
                                }
                            }
                            $sm->setSessionConfig($approvalSession, ['granted_permissions' => array_values($granted)]);
                        }
                    }
                } catch (\Throwable) {
                    // 授权落地失败不阻断决定回写
                }
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => \Weline\Agent\Service\ExceptionHumanizer::humanize($e, (string)__('记录审批'))]);
        }
        return $this->fetchJson(['success' => true, 'msg' => __('已记录')]);
    }
}
