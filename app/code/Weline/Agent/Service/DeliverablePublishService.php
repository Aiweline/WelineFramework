<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentFlowNodeRun;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 产物发布派单（R269，2026-12-04 用户需求）：
 * 用户对「未发布」的产物一键发布 → 系统 @ 派单给该产物的**来源智能体会话所在角色**，
 * 要求它把该产物真实发布到线上（站内内容/CMS/社媒等），拿到发布回执后回写产物状态。
 *
 * 设计要点：
 *  - 复用 TeamDispatchService 既有派单链（幂等、审计、队列消费、回流），不另造通道；
 *  - 来源会话解析优先用持久化列 session_id（R269 同步落库），历史行回退动态解析；
 *  - 派单采用 queue 投递（HTTP 请求秒回，后台 cron 消费），避免撞 nginx 90s 超时；
 *  - prompt 强制给出产物 ID/名称/类型/路径/链接与「发布验收判据」，让目标角色可自证完成。
 */
class DeliverablePublishService
{
    public function __construct(
        private ?DeliverableService $deliverables = null,
        private ?TeamDispatchService $dispatch = null,
    ) {
    }

    /**
     * 派发一个产物发布任务。
     * $platform 非空时为平台定向发布（R272）：prompt 收敛到该平台，
     * 派单成功后产物打上「平台·发布中」标签；终态由角色回写「平台·已发布/失败」。
     *
     * @return array{success:bool,task_id?:int,delivery?:string,session_id?:int,role_code?:string,error?:string,msg?:string}
     */
    public function publish(int $deliverableId, int $actorProjectId = 0, string $extraInstruction = '', string $platform = ''): array
    {
        $platform = trim($platform);
        $svc = $this->deliverables ?? ObjectManager::getInstance(DeliverableService::class);
        $item = $svc->getById($deliverableId);
        if ($item === null) {
            return ['success' => false, 'error' => 'deliverable_not_found', 'msg' => '产物不存在或已被删除'];
        }
        $status = (string)($item['status'] ?? '');
        if ($status === AgentDeliverable::STATUS_PUBLISHED) {
            return ['success' => false, 'error' => 'already_published', 'msg' => '该产物已发布，无需重复派单'];
        }

        // 来源会话：持久化列优先；0 则按 ref 动态解析（历史行）
        $sourceSessionId = (int)($item['session_id'] ?? 0);
        if ($sourceSessionId <= 0) {
            $sourceSessionId = $svc->resolveSessionIdForRef(
                (string)($item['ref_type'] ?? ''),
                (string)($item['ref_id'] ?? '')
            );
        }

        $sm = ObjectManager::getInstance(ChatSessionManager::class);
        $sourceSession = $sourceSessionId > 0 ? $sm->getSession($sourceSessionId) : null;

        $projectId = (int)($item['project_id'] ?? 0);
        if ($projectId <= 0 && $sourceSession) {
            $projectId = (int)$sourceSession->getData(AgentChatSession::schema_fields_PROJECT_ID);
        }
        if ($projectId <= 0) {
            $projectId = $actorProjectId;
        }

        // 2026-12-04 R270（用户纠正）：「发布派单应直接派给**发布者**，发布者失败或
        // 不正常才汇报给总监」。发布者 = 真正产出该产物的那个节点/会话的角色，
        // 绝不能取来源会话角色——流程会话的 role_id 常是 n1 主节点（往往就是总监），
        // 直接拿它会永远派给总监（实证 sess2759 role_id=12 总监，而产物 n3 是 role54
        // 视频制作师、n5 是 role55 站点操作员）。
        $publisher = $this->resolvePublisher($item, $sourceSession);
        $role = $publisher['role'];
        if ($role === null) {
            return ['success' => false, 'error' => 'no_publisher_role', 'msg' => '无法确定产物发布者角色（产物无来源会话且无可解析的生产节点）'];
        }
        $roleCode = (string)$role->getData(AgentRole::schema_fields_CODE);
        // 发布者实例会话：发布必须落在发布者自己的 worker 会话（身份=发布者，
        // 而不是总监宿主会话），失败上报链也由该会话的角色层级自然解析。
        $publisherSession = $publisher['session'];
        if ($publisherSession === null) {
            try {
                $publisherSession = $sm->getOrCreateInstanceSession($projectId, $role, $publisher['agent_code']);
            } catch (\Throwable $e) {
                return ['success' => false, 'error' => 'session_bootstrap_failed', 'msg' => '发布者会话建立失败：' . $e->getMessage()];
            }
        }
        $sourceSession = $publisherSession;

        $prompt = $this->buildPrompt($item, $extraInstruction, $role, $publisher['parent'], $platform);
        $dispatch = $this->dispatch ?? ObjectManager::getInstance(TeamDispatchService::class);

        try {
            // queue 投递：秒回 + 后台 cron 消费（避免同步跑满 HTTP 超时）
            $res = $dispatch->dispatch(
                (int)$sourceSession->getId(),
                $roleCode,
                $prompt,
                false,
                'user',
                'deliverable#' . $deliverableId,
                $projectId > 0 ? $projectId : null,
                TeamDispatchService::DELIVERY_QUEUE
            );
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'dispatch_failed', 'msg' => '派单失败：' . $e->getMessage()];
        }

        if (!($res['success'] ?? false)) {
            return [
                'success' => false,
                'error' => (string)($res['error'] ?? 'dispatch_failed'),
                'msg' => (string)(($res['error'] ?? '') !== '' ? $res['error'] : '派单失败'),
            ];
        }

        // R271：记录发布任务 id + 状态机 dispatched（服务端权威状态，用户面板直读）。
        // 后续任务转 running → markPublishRunning；任务终态 → finalizePublish 自动回写
        // published/failed，不再依赖角色自觉调 deliverable_set_status。
        $taskId = (int)($res['task_id'] ?? 0);
        try {
            $svc->markPublishDispatched($deliverableId, $taskId);
        } catch (\Throwable) {
        }
        // R272：平台定向发布——派单成功即在产物上落「平台·发布中」标签，
        // 用户在面板实时看到该平台进入发布流；终态标签由角色回写覆盖（平台互斥）。
        if ($platform !== '') {
            try {
                $svc->tagPlatformState($deliverableId, $platform, '发布中');
            } catch (\Throwable) {
            }
        }
        // 2026-12-10 平台门禁：派单时登记要求覆盖的平台并把该平台置 publishing，
        // 产物置 published 前必须逐平台达成（PlatformPublishService::assertGate）。
        try {
            $platformSvc = ObjectManager::getInstance(PlatformPublishService::class);
            $required = $platform !== ''
                ? array_merge($platformSvc->requiredPlatforms($deliverableId), [$platform])
                : [];
            if ($required !== []) {
                $platformSvc->requirePlatforms($deliverableId, $required);
                foreach (array_unique($required) as $pl) {
                    try {
                        $platformSvc->setState($deliverableId, $pl, PlatformPublishService::STATE_PUBLISHING, [
                            'task_id' => $taskId,
                            'updated_by' => 'publish_dispatch',
                        ]);
                    } catch (\Throwable) {
                        // 已 published/已终止的平台不因新派单降级
                    }
                }
            }
        } catch (\Throwable) {
        }

        return [
            'success' => true,
            'task_id' => $taskId,
            'delivery' => (string)($res['delivery'] ?? TeamDispatchService::DELIVERY_QUEUE),
            'session_id' => (int)$sourceSession->getId(),
            'role_code' => $roleCode,
            'msg' => '已派单给「' . (string)$role->getData(AgentRole::schema_fields_NAME) . '」发布，完成后产物状态会自动更新',
        ];
    }

    private function buildPrompt(array $item, string $extraInstruction, AgentRole $role, ?array $parent, string $platform = ''): string
    {
        $id = (int)($item['deliverable_id'] ?? 0);
        $name = (string)($item['name'] ?? '');
        $type = (string)($item['type'] ?? '');
        $path = (string)($item['path'] ?? '');
        $url = (string)($item['url'] ?? '');
        $content = trim((string)($item['content'] ?? ''));
        $contentPreview = $content !== '' ? mb_substr($content, 0, 1200) : '';

        $roleName = (string)$role->getData(AgentRole::schema_fields_NAME);
        $parentName = $parent !== null ? (string)$parent['name'] : '';

        $lines = [];
        $lines[] = '【产物发布任务·硬】你是本产物的发布者（' . $roleName . '），请亲自把本项目该产物真实发布到线上，不要只回复计划，也不要转派给他人。';
        $lines[] = "产物ID：{$id}";
        $lines[] = "产物名称：{$name}";
        if ($type !== '') {
            $lines[] = "产物类型：{$type}";
        }
        if ($path !== '') {
            $lines[] = "产物文件路径：{$path}";
        }
        if ($url !== '') {
            $lines[] = "已有链接：{$url}";
        }
        if ($contentPreview !== '') {
            $lines[] = "产物内容摘要：\n{$contentPreview}" . ($content !== $contentPreview ? "\n…（全文用 org.route deliverable_get 取）" : '');
        }
        // R272：平台定向发布——目标收敛到指定平台，标签只写该平台维度
        if ($platform !== '') {
            $lines[] = "【目标平台·硬】本次发布只针对平台「{$platform}」，不要发布到其他平台。";
        }
        $lines[] = '发布要求：';
        if ($platform !== '') {
            $lines[] = '①把产物发布到「' . $platform . '」平台的正确通道（账号/凭据以项目配置为准，缺凭据如实上报）；';
        } else {
            $lines[] = '①按产物类型选正确发布通道（站内内容→对应 CMS/博客管理服务；社媒图文→对应平台发布通道；站内页面→主题/内容发布链路）；';
        }
        $lines[] = '②发布成功后必须拿到线上可访问 URL 或平台回执 ID，并在回复里明确列出；';
        $lines[] = '③【平台状态·工具化·硬】先 org.route action=deliverable_platform_require 登记目标平台清单'
            . ($platform !== '' ? '（本次至少含「' . $platform . '」）' : '（站柜渠道全集）')
            . '；每发完一个平台用 org.route action=deliverable_platform_set 登记真实结果：'
            . 'published 必带 url，submitted 带 url 或 receipt_id，failed 必带 reason，blocked 必带 reason+user_step。'
            . '平台标签由服务端派生，禁止手写终态标签；';
        $lines[] = '④【门禁·硬】收口前 org.route action=deliverable_publish_gate 查产物 #' . $id
            . '：pass 后才可 deliverable_set_status published；未过门禁置 published 会被服务端拒绝。'
            . '把 gate 结果与平台矩阵原文写进回复；未过门禁 = 本次发布未完成；';
        $lines[] = '⑤发布成功后用 org.route report 向上级回报发布结论（含线上链接），这是正常收尾。';
        $lines[] = '⑥【失败才上报总监】若发布失败或无法正常发布（缺登录/缺凭据/平台限制/通道故障），**不要谎报**，'
            . '先如实说明卡点与所需用户操作；判断需要上级决策或协调时，用 org.route escalate 向'
            . ($parentName !== '' ? '总监（' . $parentName . '）' : '上级')
            . ' 汇报失败原因、已尝试的动作、需要它决策/协调什么。发布正常则无需惊动总监。';
        if (trim($extraInstruction) !== '') {
            $lines[] = '额外要求：' . trim($extraInstruction);
        }
        return implode("\n", $lines);
    }

    /**
     * 解析产物发布者（真正生产者）：
     *  1) ref_type=node → ref_id='run_id:node_key' → flow_node_run 该节点的 role_id/agent_code，
     *     该节点执行会话即发布者会话（context=flow_run_{rid} 且 role 匹配优先）。
     *  2) 其它来源（session/task）→ 来源会话角色即发布者。
     *  3) 解析不到 → 回退 project 首个启用角色。
     *
     * @return array{role:?AgentRole,session:?AgentChatSession,agent_code:string,parent:?array{role_id:int,name:string}}
     */
    private function resolvePublisher(array $item, ?AgentChatSession $sourceSession): array
    {
        $parent = null;
        $role = null;
        $session = null;
        $agentCode = '';

        $refType = (string)($item['ref_type'] ?? '');
        $refId = (string)($item['ref_id'] ?? '');

        if ($refType === AgentDeliverable::REF_NODE) {
            // ref_id 形如 "run_id:node_key"；节点键本身不含冒号，按首个冒号切分
            $sep = strpos($refId, ':');
            if ($sep !== false) {
                $runId = (int)substr($refId, 0, $sep);
                $nodeKey = substr($refId, $sep + 1);
            } else {
                $runId = 0;
                $nodeKey = '';
            }
            if ($runId > 0 && $nodeKey !== '') {
                try {
                    $row = (clone ObjectManager::getInstance(AgentFlowNodeRun::class))
                        ->reset()->clearQuery()
                        ->where(AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                        ->where(AgentFlowNodeRun::schema_fields_NODE_KEY, $nodeKey)
                        ->order(AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'DESC')
                        ->limit(1)
                        ->select()->fetchArray();
                    $first = is_array($row) ? ($row[0] ?? null) : null;
                    if (is_array($first)) {
                        $nodeRoleId = (int)($first[AgentFlowNodeRun::schema_fields_ROLE_ID] ?? 0);
                        $agentCode = (string)($first[AgentFlowNodeRun::schema_fields_AGENT_CODE] ?? '');
                        $role = $this->loadRole($nodeRoleId);
                    }
                } catch (\Throwable) {
                }
            }
        }

        // node 未命中 / 非 node 来源 → 来源会话角色
        if ($role === null && $sourceSession !== null) {
            $role = $this->loadRole((int)$sourceSession->getData(AgentChatSession::schema_fields_ROLE_ID));
            if ($role !== null) {
                $session = $sourceSession;
            }
        }
        if ($role === null) {
            $role = $this->pickProjectRole((int)($item['project_id'] ?? 0));
        }

        if ($role !== null) {
            $parentRole = $this->loadParentRole((int)$role->getId());
            if ($parentRole !== null) {
                $parent = [
                    'role_id' => (int)$parentRole->getId(),
                    'name' => (string)$parentRole->getData(AgentRole::schema_fields_NAME),
                ];
            }
        }

        return ['role' => $role, 'session' => $session, 'agent_code' => $agentCode, 'parent' => $parent];
    }

    private function loadParentRole(int $roleId): ?AgentRole
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $self = clone ObjectManager::getInstance(AgentRole::class);
            $self->clearData()->load($roleId);
            if (!$self->getId()) {
                return null;
            }
            $parentId = (int)$self->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
            if ($parentId <= 0) {
                return null;
            }
            return $this->loadRole($parentId);
        } catch (\Throwable) {
            return null;
        }
    }

    private function loadRole(int $roleId): ?AgentRole
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->clearData()->load($roleId);
            return $role->getId() ? $role : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function pickProjectRole(int $projectId): ?AgentRole
    {
        if ($projectId <= 0) {
            return null;
        }
        try {
            $row = (clone ObjectManager::getInstance(AgentRole::class))
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentRole::schema_fields_STATUS, 'enabled')
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(1)
                ->select()->fetchArray();
            $first = is_array($row) ? ($row[0] ?? null) : null;
            if (!is_array($first)) {
                return null;
            }
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->clearData()->load((int)($first[AgentRole::schema_fields_ROLE_ID] ?? 0));
            return $role->getId() ? $role : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
