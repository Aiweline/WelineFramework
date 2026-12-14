<?php

declare(strict_types=1);

namespace Weline\Agent\Service\Detached;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTrajectory;
use Weline\Agent\Model\AgentUsageRecord;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\DeliverableService;
use Weline\Agent\Service\PermissionValidator;
use Weline\Agent\Service\PlatformPublishService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillPackageManager;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\WorkerTypeRegistry;

/**
 * 脱壳桥接：服务端只做记录与控制 + 服务端工具执行。
 *
 * v1（2026-12-10）：hello→握手（类型校验+三份短期租约）；turn.start/checkpoint/turn.done→
 * 记录到 AgentTrajectory/检查点文件；tool.call→按租约范围执行服务端工具（org.route 白名单）。
 *
 * v1.1：work.request 帧按 channel 认领 DetachedTurnQueue 队列回合；tool.call 放开
 * `skill:{code}`（SkillPackageManager + PermissionValidator，白名单=租约 scope.tools）；
 * model.done/tool.result 帧回填 AgentChatMessage 账本；turn.done 派发
 * Weline_Agent::detached_turn_done 事件（渠道 sink 订阅投递）。
 */
final class DetachedAgentBridge
{
    public function __construct(
        private readonly ?DetachedAuthorityService $authority = null,
        private readonly ?DetachedTurnQueue $turnQueue = null,
        private readonly ?DeliverableService $deliverables = null,
        private readonly ?PlatformPublishService $platforms = null,
    ) {
    }

    private function authority(): DetachedAuthorityService
    {
        return $this->authority ?? ObjectManager::getInstance(DetachedAuthorityService::class);
    }

    private function turnQueue(): DetachedTurnQueue
    {
        return $this->turnQueue ?? ObjectManager::getInstance(DetachedTurnQueue::class);
    }

    /**
     * 握手：worker 类型必须已注册；下发 session/model/tool 三份短期租约。
     * scope.work_channel 决定 worker 认领哪条队列（care/acquisition）。
     *
     * @return array{protocol:string,worker_type:string,session_lease:array,model_lease:array,tool_lease:array,server_time:int,gateway_url:string}
     */
    public function handshake(array $params): array
    {
        $type = ObjectManager::getInstance(WorkerTypeRegistry::class)
            ->assertKnown(trim((string)($params['worker_type'] ?? 'agent.detached')));
        $scope = [
            'pid' => (int)($params['project_id'] ?? 0),
            'sid' => (int)($params['session_id'] ?? 0),
            'rid' => (int)($params['run_id'] ?? 0),
            'nk' => trim((string)($params['node_key'] ?? '')),
            'mc' => trim((string)($params['model_code'] ?? '')),
            'wch' => trim((string)($params['work_channel'] ?? '')),
        ];
        $modelTtl = (int)($type['lease']['model_ttl'] ?? 0) ?: 120;
        $toolTtl = (int)($type['lease']['tool_ttl'] ?? 0) ?: 120;
        $out = [
            'protocol' => DetachedProtocol::VERSION,
            'worker_type' => $type['code'],
            'session_lease' => $this->authority()->issueLease(DetachedAuthorityService::KIND_SESSION, $scope, (int)($type['ttl'] ?? 0) ?: 300),
            'model_lease' => $this->authority()->issueLease(DetachedAuthorityService::KIND_MODEL, $scope, $modelTtl),
            'tool_lease' => $this->authority()->issueLease(DetachedAuthorityService::KIND_TOOL, $scope + ['tools' => $type['tool_scopes']], $toolTtl),
            'server_time' => time(),
            'gateway_url' => $this->gatewayUrl(),
        ];
        $this->record((int)$scope['pid'], 'detached.handshake', ['worker_type' => $type['code']] + $scope);
        return $out;
    }

    /** 在线续签：旧租约未过期才可续。 */
    public function renew(array $params): array
    {
        $kind = (string)($params['kind'] ?? DetachedAuthorityService::KIND_SESSION);
        $payload = $this->authority()->verifyLease((string)($params['lease'] ?? ''), $kind);
        $ttl = max(1, min(300, (int)($params['ttl'] ?? 120)));
        $renewed = $this->authority()->issueLease($kind, (array)($payload['sc'] ?? []), $ttl);
        $this->record((int)(($payload['sc'] ?? [])['pid'] ?? 0), 'detached.lease_renewed', ['kind' => $kind, 'lease_id' => $renewed['lease_id']]);
        return $renewed;
    }

    /**
     * 模型网关转发（POST /detached/gateway）：验模型租约后由服务端代调 Ai 模块，
     * 供应商 Key 永不下发。worker 端侧模型直调本机网关时不经过此路径。
     *
     * @param array<string,mixed> $payload {prompt|messages, model_code?, params?}
     * @return array{content:string,usage:array,model_code:string}
     */
    public function forwardModel(string $lease, array $payload): array
    {
        $leaseData = $this->authority()->verifyLease($lease, DetachedAuthorityService::KIND_MODEL);
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $modelCode = (string)($payload['model_code'] ?? '')
            ?: (string)(((array)($leaseData['sc'] ?? []))['mc'] ?? '');
        // 原生 function calling：worker 带 tools 时必须把工具定义原样送到模型，
        // 否则模型只看到文字提示，会把工具当成「不存在的工具」拒绝调用。
        // 走本地模型网关（OpenAI 兼容），供应商 Key 仍不下发。
        if (!empty($params['tools']) && is_array($params['tools'])) {
            return $this->forwardNativeTools($modelCode, $messages, $params);
        }
        if (!interface_exists(\Weline\Ai\Api\AiRuntimeInterface::class)) {
            throw new \RuntimeException(__('AI 模块未安装，脱壳模型转发不可用'));
        }
        /** @var \Weline\Ai\Api\AiRuntimeInterface $ai */
        $ai = ObjectManager::getInstance(\Weline\Ai\Api\AiRuntimeInterface::class);
        $prompt = (string)($payload['prompt'] ?? '');
        if ($messages !== []) {
            $params['messages'] = $messages;
        }
        $content = $ai->generate($prompt, $modelCode !== '' ? $modelCode : null, null, null, $params, null, false);
        return [
            'content' => $content,
            'usage' => is_array($payload['usage'] ?? null) ? $payload['usage'] : [],
            'model_code' => $modelCode,
        ];
    }

    /**
     * 原生工具调用转发：返回完整 assistant 消息（content/tool_calls）与 usage。
     *
     * @return array{content:string,message:array,tool_calls:array,finish_reason:string,usage:array,model_code:string}
     */
    private function forwardNativeTools(string $modelCode, array $messages, array $params): array
    {
        $body = [
            'model' => $modelCode,
            'messages' => $messages,
            'tools' => array_values($params['tools']),
        ];
        foreach (['tool_choice', 'max_tokens', 'temperature', 'top_p', 'stop', 'reasoning_effort'] as $key) {
            if (array_key_exists($key, $params)) {
                $body[$key] = $params[$key];
            }
        }
        $url = rtrim($this->gatewayUrl(), '/') . '/chat/completions';
        $data = json_decode($this->httpPostJson($url, $body, 600), true);
        if (!is_array($data)) {
            throw new \RuntimeException('模型网关返回非 JSON');
        }
        if (isset($data['error'])) {
            $err = $data['error'];
            throw new \RuntimeException(mb_substr(is_string($err) ? $err : (string)json_encode($err, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300));
        }
        $choice = is_array($data['choices'][0] ?? null) ? $data['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $toolCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        return [
            'content' => (string)($message['content'] ?? ''),
            'message' => $message,
            'tool_calls' => $toolCalls,
            'finish_reason' => (string)($choice['finish_reason'] ?? ''),
            'usage' => is_array($data['usage'] ?? null) ? $data['usage'] : [],
            'model_code' => (string)($data['model'] ?? $modelCode),
        ];
    }

    /** POST JSON 到模型网关（curl 优先，流式上下文兜底）。 */
    private function httpPostJson(string $url, array $body, int $timeoutSeconds): string
    {
        $json = (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('模型网关客户端不可用');
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSeconds,
            ]);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($raw === false) {
                throw new \RuntimeException('模型网关不可达：' . $err);
            }
            if ($code >= 400) {
                throw new \RuntimeException('模型网关错误（HTTP ' . $code . '）：' . mb_substr((string)$raw, 0, 300));
            }
            return (string)$raw;
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $json,
            'timeout' => $timeoutSeconds,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            throw new \RuntimeException('模型网关不可达');
        }
        return (string)$raw;
    }

    /**
     * 处理一帧（worker→server），返回响应帧。
     *
     * @return array{frame:string,data:array}
     */
    public function handleFrame(array $frame): array
    {
        $name = (string)($frame['f'] ?? '');
        $data = is_array($frame['d'] ?? null) ? $frame['d'] : [];
        DetachedProtocol::validatePayload($name, $data);
        if (DetachedProtocol::directionOf($name) !== DetachedProtocol::DIR_W2S) {
            throw new \InvalidArgumentException(__('该帧只能由服务端发出：%{1}', [$name]));
        }
        if ($name === 'hello') {
            return ['frame' => 'hello.ok', 'data' => $this->handshake($data)];
        }
        // 其余帧必须携带有效会话租约（短期、在线签发）
        $lease = $this->authority()->verifyLease((string)($data['lease'] ?? ''), DetachedAuthorityService::KIND_SESSION);
        $scope = (array)($lease['sc'] ?? []);
        $projectId = (int)($scope['pid'] ?? 0);

        switch ($name) {
            case 'attach':
                return ['frame' => 'context', 'data' => ['accepted' => true, 'sid' => (int)($scope['sid'] ?? 0), 'server_time' => time()]];

            case 'turn.start':
                $turnId = (string)($data['turn_id'] ?? '');
                $turn = $this->turnQueue()->findByTurnId($turnId);
                $sessionId = (int)($turn['session_id'] ?? 0) ?: (int)($scope['sid'] ?? 0);
                $context = is_array($turn['context'] ?? null) ? $turn['context'] : [];
                $this->record($projectId, 'detached.turn_start', ['turn_id' => $turnId, 'sid' => $sessionId]);
                return ['frame' => 'context', 'data' => $context + ['server_time' => time(), 'protocol' => DetachedProtocol::VERSION]];

            case 'work.request':
                $channel = (string)($scope['wch'] ?? '');
                $work = $channel === '' ? null : $this->turnQueue()->claim($channel);
                $this->record($projectId, 'detached.work_request', ['channel' => $channel, 'got' => $work !== null, 'sid' => (int)($scope['sid'] ?? 0)]);
                if ($work === null) {
                    return ['frame' => 'context', 'data' => ['queue' => 'empty', 'server_time' => time()]];
                }
                return ['frame' => 'context', 'data' => [
                    'work' => [
                        'turn_id' => (string)$work['turn_id'],
                        'session_id' => (int)$work['session_id'],
                        'channel' => (string)$work['channel'],
                        'meta' => (array)($work['meta'] ?? []),
                    ] + (array)($work['context'] ?? []),
                    'server_time' => time(),
                ]];

            case 'model.done':
                $turnId = (string)($data['turn_id'] ?? '');
                $sessionId = $this->resolveSessionId($scope, $data);
                $this->persistAssistantMessage($turnId, $sessionId, $data);
                $this->record($projectId, 'detached.model_done', ['turn_id' => $turnId, 'sid' => $sessionId]);
                return ['frame' => 'context', 'data' => ['recorded' => true, 'server_time' => time()]];

            case 'tool.call':
                $tool = (string)($data['tool'] ?? '');
                $callId = (string)($data['call_id'] ?? '');
                $turnId = (string)($data['turn_id'] ?? '');
                $sessionId = $this->resolveSessionId($scope, $data);
                $this->persistAssistantToolRequest($turnId, $sessionId, $tool, $callId, (array)($data['args'] ?? []));
                // 工具白名单在 tool 租约 scope.tools 上；帧附带 tool_lease 时用它验权，
                // 未附带时退回 session scope（无 tools → 按租约范围拒绝）。
                $toolScope = $scope;
                $toolLeaseRaw = trim((string)($data['tool_lease'] ?? ''));
                if ($toolLeaseRaw !== '') {
                    try {
                        $toolScope = (array)($this->authority()
                            ->verifyLease($toolLeaseRaw, DetachedAuthorityService::KIND_TOOL)['sc'] ?? []) + $scope;
                    } catch (\Throwable $e) {
                        $this->persistToolResult($turnId, $sessionId, $tool, $callId, ['ok' => false, 'result' => ['error' => 'tool_lease_invalid']]);
                        return ['frame' => 'tool.result', 'data' => [
                            'call_id' => $callId,
                            'ok' => false,
                            'result' => ['error' => 'tool_lease_invalid', 'message' => mb_substr($e->getMessage(), 0, 200)],
                        ]];
                    }
                }
                $result = $this->executeTool($tool, (array)($data['args'] ?? []), $toolScope, $sessionId, $turnId);
                $this->persistToolResult($turnId, $sessionId, $tool, $callId, $result);
                $this->record($projectId, 'detached.tool_call', ['tool' => $tool, 'ok' => $result['ok'], 'sid' => $sessionId]);
                return ['frame' => 'tool.result', 'data' => [
                    'call_id' => $callId,
                    'ok' => $result['ok'],
                    'result' => $result['result'],
                ]];

            case 'checkpoint':
                $path = $this->writeCheckpoint((string)($data['turn_id'] ?? ''), (int)($data['seq'] ?? 0), (array)($data['state'] ?? []));
                $this->record($projectId, 'detached.checkpoint', ['turn_id' => (string)($data['turn_id'] ?? ''), 'seq' => (int)($data['seq'] ?? 0), 'path' => $path, 'sid' => (int)($scope['sid'] ?? 0)]);
                return ['frame' => 'context', 'data' => ['checkpoint' => $path, 'server_time' => time()]];

            case 'turn.fail':
                $turnId = (string)($data['turn_id'] ?? '');
                $error = (string)($data['error'] ?? '');
                // 验收期隔离开关：同机并行会话的通用消费者可能对不属于它的回合并发 turn.fail，
                // AGENT_DETACHED_ACCEPT_TURN_FAIL=0 时只记录不落失败，回合以执行器超时/真正收口为准。
                $acceptFail = strtolower(trim((string)getenv('AGENT_DETACHED_ACCEPT_TURN_FAIL'))) !== '0';
                if ($acceptFail) {
                    $this->turnQueue()->markFailed($turnId, $error);
                }
                $this->record($projectId, 'detached.turn_failed', ['turn_id' => $turnId, 'error' => mb_substr($error, 0, 300), 'accepted' => $acceptFail, 'sid' => (int)($scope['sid'] ?? 0)]);
                return ['frame' => 'context', 'data' => ['failed' => $acceptFail, 'server_time' => time()]];

            case 'turn.done':
                $turnId = (string)($data['turn_id'] ?? '');
                $output = (string)($data['output'] ?? '');
                $sessionId = $this->resolveSessionId($scope, $data);
                // 先把 worker 输出持久化到回合行 meta 再收口：
                // DetachedNodeExecutor 以队列行（服务端权威）为据回写 AgentFlowNodeRun.output。
                $turnRow = $this->turnQueue()->findByTurnId($turnId);
                // 顺序敏感：先落 output 再置终态。反过来的话轮询方（DetachedNodeExecutor）
                // 可能在两步之间读到 status=done 而 output 尚未写入，节点被回写成空输出。
                if (is_array($turnRow) && (int)($turnRow['turn_row_id'] ?? 0) > 0) {
                    $meta = (array)($turnRow['meta'] ?? []);
                    $meta['output'] = $output;
                    $this->turnQueue()->updateMeta((int)$turnRow['turn_row_id'], $meta);
                }
                $this->turnQueue()->markDone($turnId);
                $this->record($projectId, 'detached.turn_done', ['turn_id' => $turnId, 'output' => mb_substr($output, 0, 2000), 'sid' => $sessionId]);
                $this->dispatchTurnDone($turnId, $sessionId, $output, $data, $projectId);
                return ['frame' => 'context', 'data' => ['accepted' => true, 'server_time' => time()]];

            default:
                $this->record($projectId, 'detached.frame', ['f' => $name]);
                return ['frame' => 'context', 'data' => ['recorded' => $name, 'server_time' => time()]];
        }
    }

    /**
     * 服务端工具执行。
     *
     * v1：`org.route` 的 deliverable_* 动作（租约 scope.tools 含 org.route）。
     * v1.1：`skill:{code}`（或裸 code 命中注册技能时按 skill 处理）→ SkillPackageManager
     * + PermissionValidator 双闸：租约 scope.tools 白名单 ∩ 角色广告面 ∩ 参数级校验。
     *
     * @param array<string,mixed> $sessionScope
     * @return array{ok:bool,result:mixed}
     */
    private function executeTool(string $tool, array $args, array $sessionScope, int $sessionId, string $turnId = ''): array
    {
        $allowed = (array)($sessionScope['tools'] ?? []);
        $skillCode = $this->resolveSkillCode($tool, $allowed);
        if ($skillCode !== null) {
            return $this->executeSkill($skillCode, $args, $sessionId, $turnId);
        }
        // 兼容 v1：org.route
        if ($tool !== 'org.route' || ($allowed !== [] && !in_array('org.route', $allowed, true))) {
            return ['ok' => false, 'result' => ['error' => 'tool_denied', 'message' => '该工具不在本次脱壳租约范围']];
        }
        $action = trim((string)($args['action'] ?? ''));
        $dlvId = (int)($args['deliverable_id'] ?? 0);
        $platforms = $this->platforms ?? ObjectManager::getInstance(PlatformPublishService::class);
        try {
            $result = match ($action) {
                'deliverable_platform_set' => $platforms->setState(
                    $dlvId,
                    (string)($args['platform'] ?? ''),
                    (string)($args['platform_state'] ?? ''),
                    [
                        'url' => (string)($args['url'] ?? ''),
                        'receipt_id' => (string)($args['receipt_id'] ?? ''),
                        'reason' => (string)($args['reason'] ?? ''),
                        'user_step' => (string)($args['user_step'] ?? ''),
                        'updated_by' => 'detached-worker',
                    ]
                ),
                'deliverable_platform_list' => ['platforms' => $platforms->listFor($dlvId), 'gate' => $platforms->gate($dlvId)],
                'deliverable_publish_gate' => $platforms->gate($dlvId),
                'deliverable_platform_require' => ['required_platforms' => $platforms->requirePlatforms($dlvId, (array)($args['platforms'] ?? []))],
                'deliverable_get' => ($this->deliverables ?? ObjectManager::getInstance(DeliverableService::class))->getById($dlvId),
                default => null,
            };
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'result' => ['error' => 'invalid_args', 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            return ['ok' => false, 'result' => ['error' => 'tool_failed', 'message' => mb_substr($e->getMessage(), 0, 300)]];
        }
        if ($result === null) {
            return ['ok' => false, 'result' => ['error' => 'action_denied', 'message' => '脱壳租约只允许 deliverable_* 动作']];
        }
        return ['ok' => true, 'result' => $result];
    }

    /**
     * skill 命名空间解析：skill:{code} 显式，或裸 code 命中注册技能时按 skill 处理。
     * 返回 null 表示不是 skill 调用（走 org.route 兼容路径）。
     */
    private function resolveSkillCode(string $tool, array $allowed): ?string
    {
        $code = '';
        if (str_starts_with($tool, 'skill:')) {
            $code = substr($tool, 6);
        } else {
            // 裸 code：只在白名单放行且确为技能时按 skill（避免与 org.route 混淆）
            if (!in_array('skill:*', $allowed, true) && !in_array('skill:' . $tool, $allowed, true)) {
                return null;
            }
            $code = $tool;
        }
        if ($code === '') {
            return null;
        }
        if (!in_array('skill:*', $allowed, true) && !in_array('skill:' . $code, $allowed, true)) {
            return null;
        }
        return $code;
    }

    /**
     * @return array{ok:bool,result:mixed}
     */
    private function executeSkill(string $skillCode, array $args, int $sessionId, string $turnId = ''): array
    {
        try {
            $session = $sessionId > 0 ? (clone ObjectManager::getInstance(AgentChatSession::class))->load($sessionId) : null;
            if (!$session || !$session->getId()) {
                return ['ok' => false, 'result' => ['error' => 'session_not_found', 'message' => '脱壳工具执行需有效会话']];
            }
            // 节点角色优先：流程节点回合的授权主体是节点角色（role_id 随回合 meta 下发），
            // 不是运行会话的牵头角色；缺失时回落会话角色。
            $role = null;
            $roleId = 0;
            $turnRow = null;
            if ($turnId !== '') {
                $turnRow = $this->turnQueue()->findByTurnId($turnId);
                $roleId = (int)($turnRow['meta']['role_id'] ?? 0);
            }
            if ($roleId > 0) {
                $roleModel = clone ObjectManager::getInstance(AgentRole::class);
                $roleModel->clearData()->load($roleId);
                if ($roleModel->getId()) {
                    $role = $roleModel;
                }
            }
            $role ??= $session->getRole();
            if (!$role || !$role->getId()) {
                return ['ok' => false, 'result' => ['error' => 'role_not_found', 'message' => '会话未绑定角色']];
            }
            /** @var SkillPackageManager $skillManager */
            $skillManager = ObjectManager::getInstance(SkillPackageManager::class);
            $skillModel = $skillManager->getSkill($skillCode);
            if (!$skillModel) {
                return ['ok' => false, 'result' => ['error' => 'skill_not_found', 'message' => '技能未注册或已停用：' . $skillCode]];
            }
            $skillClass = trim((string)$skillModel->getData(\Weline\Agent\Model\AgentSkill::schema_fields_CLASS_NAME));
            if ($skillClass === '' || !class_exists($skillClass)) {
                return ['ok' => false, 'result' => ['error' => 'skill_class_missing', 'message' => '技能类不可解析：' . $skillCode]];
            }
            /** @var \Weline\Agent\Interface\SkillInterface $skill */
            $skill = new $skillClass();
            $validator = ObjectManager::getInstance(PermissionValidator::class);
            if (!$validator->canEverUse($skillCode, $role)) {
                return ['ok' => false, 'result' => ['error' => 'permission_denied', 'message' => '角色无权使用技能：' . $skillCode]];
            }
            if (!$validator->validate($skillCode, $args, $role)) {
                return ['ok' => false, 'result' => ['error' => 'permission_denied', 'message' => '技能参数越权：' . $skillCode]];
            }
            // 寻客归属站点：脱壳回合没有 AcquisitionAgent 写 RunScope，
            // 工具读不到 website_id 会把线索落到 site=0；从回合 meta 补齐。
            if (is_array($turnRow) && class_exists(\Weline\AiAcquisition\Service\Scan\RunScope::class)) {
                \Weline\AiAcquisition\Service\Scan\RunScope::setFromParams((array)($turnRow['meta'] ?? []));
            }
            // 工作区随回合上下文下发（站柜/@资料 只读授权 + 项目沙盒），
            // 否则脱壳工具执行时只能拿到会话默认工作区，读不到站柜与授权资料。
            $extra = ['invoked_skill_code' => $skillCode, 'detached' => true];
            $workspace = is_array($turnRow['context']['workspace'] ?? null) ? $turnRow['context']['workspace'] : null;
            if ($workspace !== null) {
                $extra['workspace'] = $workspace;
            }
            $context = new SkillContext($role, $session, $extra);
            $result = $skill->execute($args, $context);
            return ['ok' => $result->isSuccess(), 'result' => $result->toArray()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'result' => ['error' => 'skill_failed', 'message' => mb_substr($e->getMessage(), 0, 300)]];
        }
    }

    // ---- 账本落库（服务端权威） ----

    /** 帧载 turn_id 经队列反查优先，scope.sid 兜底。 */
    private function resolveSessionId(array $scope, array $data): int
    {
        $turnId = trim((string)($data['turn_id'] ?? ''));
        if ($turnId !== '') {
            $turn = $this->turnQueue()->findByTurnId($turnId);
            if ($turn !== null && (int)$turn['session_id'] > 0) {
                return (int)$turn['session_id'];
            }
        }
        return (int)($scope['sid'] ?? 0);
    }

    private function persistAssistantMessage(string $turnId, int $sessionId, array $data): void
    {
        if ($sessionId <= 0) {
            return;
        }
        $session = (clone ObjectManager::getInstance(AgentChatSession::class))->load($sessionId);
        if (!$session || !$session->getId()) {
            return;
        }
        $content = (string)($data['assistant_message'] ?? $data['content'] ?? '');
        $toolCalls = is_array($data['tool_calls'] ?? null) ? $data['tool_calls'] : [];
        if ($content === '' && $toolCalls === []) {
            return;
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        ObjectManager::getInstance(ChatSessionManager::class)->addMessage(
            $session,
            AgentChatMessage::ROLE_ASSISTANT,
            $content,
            $toolCalls,
            '',
            '',
            [
                'meta_json' => ['detached' => true, 'turn_id' => $turnId],
                'model_code' => (string)($data['model_code'] ?? ''),
            ]
        );
        $this->recordUsage($sessionId, $session, $data, $usage);
    }

    private function persistAssistantToolRequest(string $turnId, int $sessionId, string $tool, string $callId, array $args): void
    {
        if ($sessionId <= 0) {
            return;
        }
        $session = (clone ObjectManager::getInstance(AgentChatSession::class))->load($sessionId);
        if (!$session || !$session->getId()) {
            return;
        }
        $tc = [[
            'id' => $callId,
            'type' => 'function',
            'function' => ['name' => $tool, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
        ]];
        ObjectManager::getInstance(ChatSessionManager::class)->addMessage(
            $session,
            AgentChatMessage::ROLE_ASSISTANT,
            '',
            $tc,
            '',
            '',
            ['meta_json' => ['detached' => true, 'turn_id' => $turnId, 'tool_request' => true]]
        );
    }

    private function persistToolResult(string $turnId, int $sessionId, string $tool, string $callId, array $result): void
    {
        if ($sessionId <= 0) {
            return;
        }
        $session = (clone ObjectManager::getInstance(AgentChatSession::class))->load($sessionId);
        if (!$session || !$session->getId()) {
            return;
        }
        $content = (string)json_encode($result['result'] ?? $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ObjectManager::getInstance(ChatSessionManager::class)->addMessage(
            $session,
            AgentChatMessage::ROLE_TOOL,
            $content,
            [],
            $tool,
            $callId,
            ['meta_json' => ['detached' => true, 'turn_id' => $turnId]]
        );
    }

    private function recordUsage(int $sessionId, AgentChatSession $session, array $data, array $usage): void
    {
        try {
            $prompt = (int)($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
            $completion = (int)($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
            if ($prompt <= 0 && $completion <= 0) {
                return;
            }
            /** @var AgentUsageRecord $r */
            $r = ObjectManager::getInstance(AgentUsageRecord::class)->clearData();
            $r->setData([
                AgentUsageRecord::schema_fields_PROJECT_ID => (int)($session->getData(AgentChatSession::schema_fields_PROJECT_ID) ?? 0),
                AgentUsageRecord::schema_fields_ROLE_ID => (int)($session->getData(AgentChatSession::schema_fields_ROLE_ID) ?? 0),
                AgentUsageRecord::schema_fields_SESSION_ID => $sessionId,
                AgentUsageRecord::schema_fields_REF_TYPE => 'detached_turn',
                AgentUsageRecord::schema_fields_MODEL_CODE => (string)($data['model_code'] ?? ''),
                AgentUsageRecord::schema_fields_SUPPLIER => 'detached',
                AgentUsageRecord::schema_fields_PROMPT_TOKENS => $prompt,
                AgentUsageRecord::schema_fields_COMPLETION_TOKENS => $completion,
                AgentUsageRecord::schema_fields_TOTAL_TOKENS => $prompt + $completion,
                AgentUsageRecord::schema_fields_USAGE_SOURCE => 'detached_worker',
                AgentUsageRecord::schema_fields_STATUS => 'ok',
            ]);
            $r->save();
        } catch (\Throwable) {
            // 记账失败不阻断协议
        }
    }

    /** turn.done：队列收口 + 事件派发（渠道 sink 订阅投递） */
    private function dispatchTurnDone(string $turnId, int $sessionId, string $output, array $data, int $projectId): void
    {
        try {
            $turn = $this->turnQueue()->findByTurnId($turnId);
            $payload = [
                'turn_id' => $turnId,
                'session_id' => $sessionId > 0 ? $sessionId : (int)($turn['session_id'] ?? 0),
                'channel' => (string)($turn['channel'] ?? ''),
                'meta' => (array)($turn['meta'] ?? []),
                'output' => $output,
                'finish_reason' => (string)($data['finish_reason'] ?? ''),
                'project_id' => $projectId,
            ];
            ObjectManager::getInstance(EventsManager::class)
                ->dispatch('Weline_Agent::detached_turn_done', $payload);
        } catch (\Throwable) {
            // 事件失败不影响协议返回
        }
    }

    private function writeCheckpoint(string $turnId, int $seq, array $state): string
    {
        $dir = VAR_DIR . 'detached' . DS . 'checkpoints' . DS;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $turnId !== '' ? $turnId : 'turn') ?: 'turn';
        $path = $dir . $safe . '-' . max(0, $seq) . '.json';
        file_put_contents($path, (string)json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod($path, 0600);
        return $path;
    }

    /** 记录到项目轨迹（只记录事实，不保存全量 token 流） */
    private function record(int $projectId, string $kind, array $payload): void
    {
        try {
            $t = ObjectManager::getInstance(AgentTrajectory::class)->clearData();
            $t->setData(AgentTrajectory::schema_fields_PROJECT_ID, $projectId);
            $t->setData(AgentTrajectory::schema_fields_KIND, $kind);
            $t->setData(AgentTrajectory::schema_fields_REF_TYPE, 'detached_worker');
            $t->setData(AgentTrajectory::schema_fields_REF_ID, (int)($payload['sid'] ?? 0));
            $t->setData(AgentTrajectory::schema_fields_SUMMARY, mb_substr($kind . ' ' . (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500));
            $t->setData(AgentTrajectory::schema_fields_PAYLOAD_JSON, $payload);
            $t->save();
        } catch (\Throwable) {
            // 记录失败不阻断协议；由轨迹缺失被发现，不在 worker 面前假报
        }
    }

    private function gatewayUrl(): string
    {
        try {
            $file = rtrim((string)getenv('HOME'), '/') . '/.config/magpie/gateway.json';
            if (is_file($file)) {
                $data = json_decode((string)file_get_contents($file), true);
                $port = (int)($data['port'] ?? 0);
                if ($port > 0) {
                    return 'http://127.0.0.1:' . $port . '/v1';
                }
            }
        } catch (\Throwable) {
        }
        return 'http://127.0.0.1:3425/v1';
    }
}
