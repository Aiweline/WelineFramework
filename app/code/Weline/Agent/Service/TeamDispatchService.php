<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatMessage;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentDeliverable;
use Weline\Agent\Model\AgentMention;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Queue\Service\IdempotentQueueAdmission;

/**
 * 团队 @派单服务（P4 + mention-grouped-dispatch）
 *
 * - parseMentions：识别 @role:code / @agent:code；
 * - dispatch/dispatchForProject：项目级派单（delivery=sync 内联执行）；
 * - dispatchMention：结构化 @ 提及三模式投递（queue/interrupt/guide，另有 sync 兼容档）；
 * - require_approval=1 时任务停在 awaiting_approval，待人工确认后 approve() 放行执行。
 *
 * 实例会话：所有 AgentTask 执行统一落到 (project×role×agent_code) 实例会话
 * （channel=agent），实例跨任务保有连续上下文；interrupt 经 interrupt_at +
 * 心跳在引擎边界中止；结果回流来源会话并回填 weline_agent_mention。
 */
final class TeamDispatchService
{
    public const DELIVERY_SYNC = 'sync';
    public const DELIVERY_QUEUE = 'queue';
    public const DELIVERY_INTERRUPT = 'interrupt';
    public const DELIVERY_GUIDE = 'guide';

    /** 反向通知链深度上限（防环） */
    public const MAX_MENTION_DEPTH = 3;

    private const MODULE = 'Weline_Agent';

    public function __construct(
        private readonly ?AgentRuntimeService $runtime = null,
        private readonly ?ChatSessionManager $sessionManager = null,
        private readonly ?AgentRole $roleModel = null,
    ) {}

    /**
     * 解析文本中的 @ 派单目标
     *
     * @return list<array{kind:string,code:string}>
     */
    public function parseMentions(string $text): array
    {
        if (!preg_match_all('/@(role|agent):([A-Za-z0-9_-]+)/', $text, $m, PREG_SET_ORDER)) {
            return [];
        }
        $out = [];
        foreach ($m as $match) {
            $out[] = ['kind' => strtolower($match[1]), 'code' => $match[2]];
        }
        return $out;
    }

    /**
     * 派单：来源会话 → 目标角色
     *
     * @return array{success:bool,task_id?:int,error?:string,result?:string}
     */
    public function dispatch(
        int $fromSessionId,
        string $toRoleCode,
        string $prompt,
        bool $requireApproval = false,
        string $createdByType = 'system',
        string $createdById = '',
        ?int $projectIdOverride = null,
        string $delivery = self::DELIVERY_SYNC
    ): array {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return ['success' => false, 'error' => 'prompt is empty'];
        }

        // 项目边界：来源会话必须绑定项目
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $fromSession = $sm->getSession($fromSessionId);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'session lookup failed: ' . $e->getMessage()];
        }
        if (!$fromSession) {
            return ['success' => false, 'error' => 'source session not found'];
        }
        // 目标角色解析（提前于项目门禁：角色自身项目归属可作项目解析兜底）
        $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
        try {
            $role = $runtime->resolveRole(['role_code' => $toRoleCode]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'role resolve failed: ' . $e->getMessage()];
        }
        // resolveRole 按 code 未命中时会落到默认角色——必须校验确实命中了目标 code
        if ((string)$role->getData(AgentRole::schema_fields_CODE) !== $toRoleCode) {
            return ['success' => false, 'error' => "role '{$toRoleCode}' not found"];
        }

        $projectId = (int)$fromSession->getData(AgentChatSession::schema_fields_PROJECT_ID);
        if ($projectId <= 0 && $projectIdOverride !== null) {
            // 会话未绑项目时的显式兜底（流程节点会话 → flow.project_id 等）
            $projectId = $projectIdOverride;
        }
        if ($projectId <= 0) {
            // 用户最常见的入口是个人会话（无项目绑定）：目标角色若属某项目，
            // 任务天然归属该项目——按目标角色项目兜底，不再硬死
            $projectId = (int)$role->getData(AgentRole::schema_fields_PROJECT_ID);
        }
        if ($projectId <= 0) {
            return ['success' => false, 'error' => 'dispatch requires a project-bound session'
                . '（会话未绑定项目且目标角色为组织级无项目角色：请先用 org.route action=projects 查项目，'
                . '并在 dispatch/escalate 参数里带 project_id 或 project 名称）'];
        }

        // 递归深度：来源会话若是某任务的实例会话，继承该任务回合深度+1；
        // 用户会话深度=0。超过上限拒绝，防 org.route dispatch/escalate 跨任务无限套娃
        $depth = $this->resolveSourceDepth($fromSessionId) + 1;
        if ($depth > self::MAX_MENTION_DEPTH) {
            // BUG-161（2026-11-30）：裸机码零语义——模型把「重试也许能过」当默认
            // 反应，sess=2128 同指令连环重派 3 次全撞墙（70 例/周）。附判决级
            // 语义：深度是终局事实不会因重试改变，并给两条合法出路。
            return ['success' => false, 'error' => 'mention_depth_exceeded：派单链深度 ' . $depth . ' 超过上限 ' . self::MAX_MENTION_DEPTH
                . '（防无限套娃的终局性拒绝，重试必然同结果，不要重试）。合法出路：'
                . '①把任务内容整合进你自己的回复/交付物，由你这一层直接完成；'
                . '②确实需要更高层协调时 action=report 向上一级汇报（report 深度计算独立）'];
        }

        // BUG-93：幂等键必须带时间维度——此前键只含 会话|角色|prompt 且 DB 有
        // 唯一索引，意味着同一文本派单终身只能执行一次：用户/组织角色隔天重派
        // 同一指令（「帮我写个周报」类高频合法操作）被幂等回放静默吞掉，
        // 返回 success+旧任务——什么都没执行却报成功（谎言式幂等，BUG-77 同族）。
        // 分钟桶语义：分钟内的重复调用（模型工具循环重击/双击重发）照常去重，
        // 跨分钟的显式重派是用户明确意图必须执行。
        $minuteBucket = (int)floor(time() / 60);
        $idempotencyKey = 'dispatch_' . hash('sha256', $fromSessionId . '|' . $toRoleCode . '|' . $prompt)
            . '|m' . $minuteBucket;

        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            $existing = clone $prototype;
            $existing->reset()->clearQuery()
                ->where(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey)
                ->find()->fetch();
            if ($existing->getId()) {
                return [
                    'success' => true,
                    'task_id' => (int)$existing->getId(),
                    'idempotent_replay' => true,
                    'status' => (string)$existing->getData(AgentTask::schema_fields_STATUS),
                ];
            }
        } catch (\Throwable) {
        }

        $task = clone $prototype;
        $task->clearData();
        $task->setData(AgentTask::schema_fields_PROJECT_ID, $projectId);
        $task->setData(AgentTask::schema_fields_SESSION_ID, $fromSessionId);
        $task->setData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, (int)$role->getId());
        $task->setData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE, $runtime->resolveAgentCode([], $role));
        $task->setData(AgentTask::schema_fields_PROMPT, $prompt);
        $task->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, $requireApproval ? 1 : 0);
        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED);
        $task->setData(AgentTask::schema_fields_DELIVERY_MODE, $delivery === self::DELIVERY_QUEUE ? self::DELIVERY_QUEUE : self::DELIVERY_SYNC);
        $task->setData(AgentTask::schema_fields_MENTION_DEPTH, $depth);
        $task->setData(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey);
        $task->setData(AgentTask::schema_fields_CREATED_BY_TYPE, $createdByType);
        $task->setData(AgentTask::schema_fields_CREATED_BY_ID, $createdById);
        $task->save();
        $taskId = (int)$task->getId();

        if ($requireApproval) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL);
            $task->save();
            return ['success' => true, 'task_id' => $taskId, 'status' => AgentTask::STATUS_AWAITING_APPROVAL];
        }

        // queue 投递：任务留 queued，Weline.Queue 消费端 runQueuedTask → executeTask
        if ($delivery === self::DELIVERY_QUEUE) {
            $queueId = $this->admitQueue($taskId);
            return [
                'success' => true,
                'task_id' => $taskId,
                'status' => AgentTask::STATUS_QUEUED,
                'delivery' => self::DELIVERY_QUEUE,
                'queue_id' => $queueId,
            ];
        }

        return $this->executeTask($task, $taskId, $projectId, $role, $prompt, $runtime);
    }

    /**
     * 来源会话当前回合的派单深度：
     * 会话是某 AgentTask 的实例会话 → 取该实例最近任务的 mention_depth（即当前回合深度）；
     * 用户/普通会话 → 0。
     */
    private function resolveSourceDepth(int $fromSessionId): int
    {
        if ($fromSessionId <= 0) {
            return 0;
        }
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))
                ->reset()->clearQuery()
                ->where(AgentTask::schema_fields_INSTANCE_SESSION_ID, $fromSessionId)
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(1)
                ->select()
                ->fetchArray();
            $row = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : [];
            return (int)($row[AgentTask::schema_fields_MENTION_DEPTH] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 项目级直接派单（无来源会话）：巡检重拉、系统任务等场景。
     * 项目边界由显式 projectId 强制；roleCode 必须精确命中。
     *
     * @return array{success:bool,task_id?:int,error?:string,result?:string,status?:string}
     */
    public function dispatchForProject(
        int $projectId,
        string $roleCode,
        string $prompt,
        bool $requireApproval = false,
        string $createdByType = 'system',
        string $createdById = '',
        string $agentCode = '',
        string $delivery = self::DELIVERY_SYNC
    ): array {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return ['success' => false, 'error' => 'prompt is empty'];
        }
        if ($projectId <= 0) {
            return ['success' => false, 'error' => 'project required'];
        }

        $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
        try {
            $role = $runtime->resolveRole(['role_code' => $roleCode]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'role resolve failed: ' . $e->getMessage()];
        }
        if ((string)$role->getData(AgentRole::schema_fields_CODE) !== $roleCode) {
            return ['success' => false, 'error' => "role '{$roleCode}' not found"];
        }

        // BUG-93 同立法（dispatch() 分钟桶注释）：时间维度幂等
        $idempotencyKey = 'dispatch_' . hash('sha256', 'project|' . $projectId . '|' . $roleCode . '|' . $prompt . '|' . $createdById)
            . '|m' . (int)floor(time() / 60);
        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            $existing = clone $prototype;
            $existing->reset()->clearQuery()
                ->where(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey)
                ->find()->fetch();
            if ($existing->getId()) {
                return [
                    'success' => true,
                    'task_id' => (int)$existing->getId(),
                    'idempotent_replay' => true,
                    'status' => (string)$existing->getData(AgentTask::schema_fields_STATUS),
                ];
            }
        } catch (\Throwable) {
        }

        $task = clone ObjectManager::getInstance(AgentTask::class);
        $task->clearData();
        $task->setData(AgentTask::schema_fields_PROJECT_ID, $projectId);
        $task->setData(AgentTask::schema_fields_SESSION_ID, 0);
        $task->setData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, (int)$role->getId());
        // 节点级 agent_code 覆盖：流程节点显式指定智能体时优先于角色绑定
        $turnOverride = trim($agentCode) !== '' ? ['agent_code' => trim($agentCode)] : [];
        $task->setData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE, $runtime->resolveAgentCode($turnOverride, $role));
        $task->setData(AgentTask::schema_fields_PROMPT, $prompt);
        $task->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, $requireApproval ? 1 : 0);
        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED);
        $task->setData(AgentTask::schema_fields_DELIVERY_MODE, $delivery === self::DELIVERY_QUEUE ? self::DELIVERY_QUEUE : self::DELIVERY_SYNC);
        $task->setData(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey);
        $task->setData(AgentTask::schema_fields_CREATED_BY_TYPE, $createdByType);
        $task->setData(AgentTask::schema_fields_CREATED_BY_ID, $createdById);
        $task->save();
        $taskId = (int)$task->getId();

        if ($requireApproval) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL);
            $task->save();
            return ['success' => true, 'task_id' => $taskId, 'status' => AgentTask::STATUS_AWAITING_APPROVAL];
        }

        if ($delivery === self::DELIVERY_QUEUE) {
            $queueId = $this->admitQueue($taskId);
            return [
                'success' => true,
                'task_id' => $taskId,
                'status' => AgentTask::STATUS_QUEUED,
                'delivery' => self::DELIVERY_QUEUE,
                'queue_id' => $queueId,
            ];
        }

        return $this->executeTask($task, $taskId, $projectId, $role, $prompt, $runtime);
    }

    /**
     * 审批放行：awaiting_approval → 排队执行。
     *
     * BUG-94：此前批准后同步 executeTask 内联执行——审批 HTTP 请求被阻塞到
     * 整个 LLM 任务跑完（分钟级），撞 nginx 90s 结构性超时（BUG-54 同族），
     * 用户点「批准」后看到的是网关超时但任务其实还在跑（执行语义与反馈脱节）。
     * 批准是放行决策不是同步执行请求：正确语义是置 queued 走标准队列消费链
     * （Weline.Queue runQueuedTask → executeTask），审批请求秒回。
     * require_approval 同步清零——批准动作本身即审批要求的满足，否则消费端
     * 「requires approval」防御分支会永远拒执。
     */
    public function approve(int $taskId): array
    {
        try {
            $task = clone ObjectManager::getInstance(AgentTask::class);
            $task->clearData()->load($taskId);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
        if (!$task->getId()) {
            return ['success' => false, 'error' => 'task not found'];
        }
        if ($task->getData(AgentTask::schema_fields_STATUS) !== AgentTask::STATUS_AWAITING_APPROVAL) {
            return ['success' => false, 'error' => 'task is not awaiting approval'];
        }

        $task->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, 0);
        $task->setData(AgentTask::schema_fields_DELIVERY_MODE, self::DELIVERY_QUEUE);
        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED);
        $task->save();

        $queueId = $this->admitQueue($taskId);
        if ($queueId <= 0) {
            // 入队失败不能让任务死在 queued 无人消费——回滚待批状态如实报错
            $task->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, 1);
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_AWAITING_APPROVAL);
            $task->save();
            return ['success' => false, 'error' => 'queue admission failed'];
        }

        return [
            'success' => true,
            'task_id' => $taskId,
            'status' => AgentTask::STATUS_QUEUED,
            'queue_id' => $queueId,
            'note' => 'approved_and_queued',
        ];
    }

    /**
     * 结构化 @ 提及派单（mention-grouped-dispatch §5.2）
     *
     * @param array{type?:string,id?:int,code?:string,role_id?:int,label?:string,wake?:mixed,project_id?:int} $mention
     * @param string $delivery queue|interrupt|guide|sync（sync=旧文本派单内联档）
     * @return array{success:bool,dispatched?:bool,delivery?:string,task_id?:int,mention_id?:int,
     *   instance_session_id?:int,status?:string,result?:string,error?:string,interrupted_task_ids?:list<int>,
     *   reason?:string,context_reply?:array<string,mixed>}
     *   context_reply：组织外 @ 应答负载（needs_context），由来源会话回合结束后落库
     */
    public function dispatchMention(
        int $fromSessionId,
        array $mention,
        string $prompt,
        string $delivery = self::DELIVERY_QUEUE,
        string $createdByType = 'user',
        string $createdById = '',
        int $mentionDepth = 0
    ): array {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return ['success' => false, 'error' => 'prompt is empty'];
        }
        $delivery = strtolower(trim($delivery));
        if (!in_array($delivery, [self::DELIVERY_QUEUE, self::DELIVERY_INTERRUPT, self::DELIVERY_GUIDE, self::DELIVERY_SYNC], true)) {
            $delivery = self::DELIVERY_QUEUE;
        }
        if ($mentionDepth > self::MAX_MENTION_DEPTH) {
            // BUG-161 同构：判决级语义+合法出路（见 dispatch 同源注释）
            return ['success' => false, 'error' => 'mention_depth_exceeded：提及链深度 ' . $mentionDepth . ' 超过上限 ' . self::MAX_MENTION_DEPTH
                . '（终局性拒绝，重试必然同结果，不要重试）。合法出路：'
                . '①把任务整合进你自己的回复/交付物由本层直接完成；②需要更高层协调时向上一级 report'];
        }

        // 来源会话解析（项目上下文在目标解析后统一裁决，见 resolveDispatchProject）
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $fromSession = $sm->getSession($fromSessionId);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'session lookup failed: ' . $e->getMessage()];
        }
        if (!$fromSession) {
            return ['success' => false, 'error' => 'source session not found'];
        }
        // 审计归属：mention 显式 project_id 优先（记录用户点选的项目），否则来源会话项目
        $sessionProjectId = (int)$fromSession->getData(AgentChatSession::schema_fields_PROJECT_ID);
        $mentionAuditProjectId = (int)($mention['project_id'] ?? 0);
        $auditProjectId = $mentionAuditProjectId > 0 ? $mentionAuditProjectId : $sessionProjectId;

        // 目标解析：role→leader 调度器；agent→(role_id,agent_code)；kb/file→仅审计
        $resolver = ObjectManager::getInstance(RoleAgentResolver::class);
        $target = $resolver->resolveDispatchTarget($mention);
        $mentionType = strtolower(trim((string)($mention['type'] ?? '')));
        if ($target === null) {
            $mentionId = $this->audit()->record([
                'project_id' => $auditProjectId,
                'session_id' => $fromSessionId,
                'actor_role_id' => (int)$fromSession->getData(AgentChatSession::schema_fields_ROLE_ID),
                'target_type' => in_array($mentionType, ['kb', 'file', 'project'], true) ? $mentionType : 'unknown',
                'target_label' => (string)($mention['label'] ?? ''),
                'delivery_mode' => '',
                'prompt' => $prompt,
                'mention_depth' => $mentionDepth,
                'created_by_type' => $createdByType,
                'created_by_id' => $createdById,
            ]);
            return [
                'success' => true,
                'dispatched' => false,
                'mention_id' => $mentionId,
                'reason' => 'non_dispatch_target',
            ];
        }

        // 项目上下文裁决：mention.project_id 显式优先（须为 active 项目），否则来源会话项目；
        // 无有效项目 → 组织外应答（needs_context 审计 + context_reply 负载），
        // 不静默丢弃也不建派单任务——角色智能体只能在组织（项目）下工作
        $proj = $this->resolveDispatchProject($fromSession, $mention);
        if ($proj['invalid']) {
            return $this->outsideOrgReply(
                $fromSessionId, $fromSession, $mention, $target, $prompt, $delivery,
                $createdByType, $createdById, $mentionDepth, (int)$proj['pid'], 'project_unavailable'
            );
        }
        $projectId = $proj['id'];
        if ($projectId <= 0) {
            return $this->outsideOrgReply(
                $fromSessionId, $fromSession, $mention, $target, $prompt, $delivery,
                $createdByType, $createdById, $mentionDepth, 0, 'no_project'
            );
        }

        // 目标角色对象（resolveDispatchTarget 已校验启用；此处按 id 载入）
        $role = $this->loadRole((int)$target['role_id']);
        if (!$role) {
            return ['success' => false, 'error' => 'target role missing'];
        }
        $agentCode = (string)$target['agent_code'];

        // 实例会话：(project×role×agent_code) 唯一 worker 会话
        try {
            $instanceSession = $sm->getOrCreateInstanceSession($projectId, $role, $agentCode);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'instance session failed: ' . $e->getMessage()];
        }
        $instanceSessionId = (int)$instanceSession->getId();

        $mentionId = $this->audit()->record([
            'project_id' => $projectId,
            'session_id' => $fromSessionId,
            'actor_role_id' => (int)$fromSession->getData(AgentChatSession::schema_fields_ROLE_ID),
            'actor_agent_code' => $this->actorAgentCode($fromSession),
            'actor_context' => $this->actorContext($fromSession),
            'target_type' => $mentionType === 'agent' ? 'agent' : 'role',
            'target_role_id' => (int)$role->getId(),
            'target_agent_code' => $agentCode,
            'target_label' => (string)$target['label'],
            'delivery_mode' => $delivery,
            'instance_session_id' => $instanceSessionId,
            'prompt' => $prompt,
            'mention_depth' => $mentionDepth,
            'created_by_type' => $createdByType,
            'created_by_id' => $createdById,
        ]);

        // guide：引导语写入实例会话上下文，不建派单任务
        if ($delivery === self::DELIVERY_GUIDE) {
            return $this->guideInstance($mentionId, $instanceSession, $fromSessionId, $prompt, $mentionDepth, $mention, $agentCode, (int)$role->getId());
        }

        // interrupt：先标记同实例 running 任务 interrupt_at，再同步执行新任务
        $interruptedIds = [];
        if ($delivery === self::DELIVERY_INTERRUPT) {
            $interruptedIds = $this->interruptTarget($projectId, (int)$role->getId(), $agentCode);
        }

        $task = $this->createTask([
            'project_id' => $projectId,
            'session_id' => $fromSessionId,
            'role' => $role,
            'agent_code' => $agentCode,
            'prompt' => $prompt,
            'delivery_mode' => $delivery === self::DELIVERY_SYNC ? self::DELIVERY_SYNC : $delivery,
            'instance_session_id' => $instanceSessionId,
            'mention_depth' => $mentionDepth,
            'created_by_type' => $createdByType,
            'created_by_id' => $createdById,
        ]);
        if (isset($task['error'])) {
            $this->audit()->markStatus($mentionId, AgentMention::STATUS_FAILED, (string)$task['error']);
            return ['success' => false, 'error' => (string)$task['error'], 'mention_id' => $mentionId];
        }
        $taskModel = $task['task'];
        $taskId = (int)$taskModel->getId();

        $this->audit()->fillDispatch($mentionId, [
            'task_id' => $taskId,
            'instance_session_id' => $instanceSessionId,
            'interrupted_task_ids' => $interruptedIds,
        ]);

        // queue：任务留 queued，入 Weline.Queue 由 cron 消费
        if ($delivery === self::DELIVERY_QUEUE) {
            $queueId = $this->admitQueue($taskId);
            $this->audit()->fillDispatch($mentionId, ['queue_id' => $queueId]);
            $this->audit()->markStatus($mentionId, 'queued');
            return [
                'success' => true,
                'dispatched' => true,
                'delivery' => $delivery,
                'task_id' => $taskId,
                'mention_id' => $mentionId,
                'instance_session_id' => $instanceSessionId,
                'queue_id' => $queueId,
                'interrupted_task_ids' => $interruptedIds,
                'status' => AgentTask::STATUS_QUEUED,
            ];
        }

        // interrupt/sync：同步执行（interrupt 已标记旧任务，executeTask 内心跳接管中止）
        $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
        $res = $this->executeTask($taskModel, $taskId, $projectId, $role, $prompt, $runtime);

        $mentionStatus = match ((string)($res['status'] ?? '')) {
            AgentTask::STATUS_DONE => 'done',
            AgentTask::STATUS_CANCELLED => 'cancelled',
            default => 'failed',
        };
        $this->audit()->markStatus($mentionId, $mentionStatus, isset($res['error']) ? (string)$res['error'] : null);

        return [
            'success' => (bool)($res['success'] ?? false),
            'dispatched' => true,
            'delivery' => $delivery,
            'task_id' => $taskId,
            'mention_id' => $mentionId,
            'instance_session_id' => $instanceSessionId,
            'interrupted_task_ids' => $interruptedIds,
            'status' => (string)($res['status'] ?? ''),
            'result' => $res['result'] ?? null,
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * 项目上下文裁决：mention.project_id 显式优先（须为 active 项目），
     * 否则回落来源会话 project_id；invalid=显式项目不可用（不静默降级到别的项目）。
     *
     * @return array{id:int,invalid:bool,pid:int}
     */
    private function resolveDispatchProject(AgentChatSession $fromSession, array $mention): array
    {
        $sessionPid = (int)$fromSession->getData(AgentChatSession::schema_fields_PROJECT_ID);
        $mentionPid = (int)($mention['project_id'] ?? 0);
        if ($mentionPid <= 0) {
            return ['id' => $sessionPid, 'invalid' => false, 'pid' => $sessionPid];
        }
        if ($this->projectIsActive($mentionPid)) {
            return ['id' => $mentionPid, 'invalid' => false, 'pid' => $mentionPid];
        }
        return ['id' => 0, 'invalid' => true, 'pid' => $mentionPid];
    }

    private function projectIsActive(int $projectId): bool
    {
        if ($projectId <= 0) {
            return false;
        }
        try {
            $project = clone ObjectManager::getInstance(AgentProject::class);
            $project->clearData()->load($projectId);
            return (bool)$project->getId()
                && (string)$project->getData(AgentProject::schema_fields_STATUS) === AgentProject::STATUS_ACTIVE;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 组织外 @ 应答：审计 needs_context + 返回 context_reply 负载。
     * 消息本体不在此落库——由来源会话 runTurn 在回合结束后以目标角色身份补写，
     * 保证会话内顺序为 user → assistant → 该角色应答。
     */
    private function outsideOrgReply(
        int $fromSessionId,
        AgentChatSession $fromSession,
        array $mention,
        array $target,
        string $prompt,
        string $delivery,
        string $createdByType,
        string $createdById,
        int $mentionDepth,
        int $attemptProjectId,
        string $reason
    ): array {
        $role = $this->loadRole((int)($target['role_id'] ?? 0));
        if (!$role) {
            return ['success' => false, 'error' => 'target role missing'];
        }
        $agentCode = (string)($target['agent_code'] ?? '');
        $mentionType = strtolower(trim((string)($mention['type'] ?? '')));
        $mentionId = $this->audit()->record([
            'project_id' => $attemptProjectId > 0 ? $attemptProjectId : (int)$fromSession->getData(AgentChatSession::schema_fields_PROJECT_ID),
            'session_id' => $fromSessionId,
            'actor_role_id' => (int)$fromSession->getData(AgentChatSession::schema_fields_ROLE_ID),
            'actor_agent_code' => $this->actorAgentCode($fromSession),
            'actor_context' => $this->actorContext($fromSession),
            'target_type' => $mentionType === 'agent' ? 'agent' : 'role',
            'target_role_id' => (int)$role->getId(),
            'target_agent_code' => $agentCode,
            'target_label' => (string)($target['label'] ?? ''),
            'delivery_mode' => $delivery,
            'prompt' => $prompt,
            'mention_depth' => $mentionDepth,
            'created_by_type' => $createdByType,
            'created_by_id' => $createdById,
        ]);
        $this->audit()->markStatus($mentionId, AgentMention::STATUS_NEEDS_CONTEXT, 'outside_org:' . $reason);

        return [
            'success' => true,
            'dispatched' => false,
            'delivery' => '',
            'mention_id' => $mentionId,
            'status' => AgentMention::STATUS_NEEDS_CONTEXT,
            'reason' => 'outside_org',
            'context_reply' => [
                'role_id' => (int)$role->getId(),
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'agent_code' => $agentCode,
                'agent_label' => (string)($target['label'] ?? ''),
                'mention_label' => (string)($mention['label'] ?? ''),
                'text' => $this->outsideOrgReplyText($role, $agentCode, $attemptProjectId, $reason),
                'mention_id' => $mentionId,
            ],
        ];
    }

    /**
     * 组织外 @ 应答文案：自报角色/智能体身份 + 说明组织外 @ + 缺项目归属 + 所需补充信息
     */
    private function outsideOrgReplyText(AgentRole $role, string $agentCode, int $attemptProjectId, string $reason): string
    {
        $roleName = trim((string)$role->getData(AgentRole::schema_fields_NAME));
        $roleCode = trim((string)$role->getData(AgentRole::schema_fields_CODE));
        $who = $roleName !== '' ? $roleName : ($roleCode !== '' ? $roleCode : '智能体');
        $identity = '我是「' . $who . '」，角色代码 ' . ($roleCode !== '' ? $roleCode : '-')
            . '，当前智能体 ' . ($agentCode !== '' ? $agentCode : '-') . '。';
        if ($reason === 'project_unavailable') {
            $identity .= '你在组织外部 @ 我，且指定的项目（#' . $attemptProjectId . '）不存在或已停用，无法作为工作上下文。';
        } else {
            $identity .= '你在组织（项目）上下文之外 @ 我：当前会话没有可用的项目归属。';
        }
        $identity .= '我不知道你要我为哪个项目工作。';
        return '【' . $who . ' 应答】' . "\n\n" . $identity . "\n\n"
            . "角色智能体只能在组织（项目）下工作。要让我开工，请补充：\n"
            . "1. 项目归属：在 @ 菜单「项目」分组选择目标项目下的角色/智能体，或先把会话切换到对应项目再 @ 我；\n"
            . "2. 任务内容：说明具体要做什么（本条 @ 的消息会作为任务输入）；\n"
            . "3. 投递方式（可选）：排队 / 直接打断 / 引导。";
    }

    /**
     * 队列消费入口（Queue/AgentTaskDispatchQueue 调用）：
     * 校验 queued → executeTask（实例会话 + interrupt 心跳 + 结果回流）。
     *
     * @return array{success:bool,task_id?:int,status?:string,result?:string,error?:string}
     */
    public function runQueuedTask(int $taskId): array
    {
        try {
            $task = clone ObjectManager::getInstance(AgentTask::class);
            $task->clearData()->load($taskId);
        } catch (\Throwable $e) {
            return ['success' => false, 'task_id' => $taskId, 'error' => $e->getMessage()];
        }
        if (!$task->getId()) {
            return ['success' => false, 'task_id' => $taskId, 'error' => 'task not found'];
        }
        $status = (string)$task->getData(AgentTask::schema_fields_STATUS);
        if ($status !== AgentTask::STATUS_QUEUED) {
            return ['success' => false, 'task_id' => $taskId, 'status' => $status, 'error' => 'task is not queued'];
        }
        if ((string)$task->getData(AgentTask::schema_fields_REQUIRE_APPROVAL) === '1'
            || (int)$task->getData(AgentTask::schema_fields_REQUIRE_APPROVAL) === 1) {
            return ['success' => false, 'task_id' => $taskId, 'error' => 'task requires approval'];
        }

        $projectId = (int)$task->getData(AgentTask::schema_fields_PROJECT_ID);
        $roleId = (int)$task->getData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID);
        $prompt = (string)$task->getData(AgentTask::schema_fields_PROMPT);
        $role = $this->loadRole($roleId);
        if (!$role) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_FAILED);
            $task->setData(AgentTask::schema_fields_ERROR, 'assignee role missing');
            $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
            $task->save();
            // BUG-130：直写终态旁路 finishTask，mention/回流须显式同步
            $this->writebackTerminal($task, $taskId, AgentTask::STATUS_FAILED, 'assignee role missing');
            return ['success' => false, 'task_id' => $taskId, 'error' => 'assignee role missing'];
        }

        $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
        return $this->executeTask($task, $taskId, $projectId, $role, $prompt, $runtime);
    }

    /**
     * 孤儿 running 任务懒收割（由会话列表/提及树/监控等读路径顺带触发，无需 cron）：
     * worker 进程死亡或 reload 时 executeTask 走不到 finishTask，任务永远停在
     * running，会话「在工作」点与监控计数被永久污染。
     *
     * 活性判据复用实例会话 activity 水位（与侧栏色点同口径）：
     * - activity_status=running 且 activity_at 300s 内 → 回合存活，跳过；
     * - 终态活动 60s 内 → finishTask 回写在途，跳过；
     * - 其余 running 任务再叠加宽限（有实例会话 120s 覆盖「翻 running 后、
     *   回合打点前」启动窗口；无实例会话 30min 兜底）→ 收割。
     * 收割走 finishTask 归一（failed + 结果回流来源会话），与正常失败同路径。
     */
    public function reapStaleTasks(): int
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))
                ->reset()->clearQuery()
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING)
                ->limit(200)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return 0;
        }
        $rows = array_values(array_filter((array)$rows, 'is_array'));
        if ($rows === []) {
            return 0;
        }

        $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
        $now = time();
        $reaped = 0;
        foreach ($rows as $row) {
            try {
                $taskId = (int)($row[AgentTask::schema_fields_TASK_ID] ?? 0);
                if ($taskId <= 0) {
                    continue;
                }
                $instSid = (int)($row[AgentTask::schema_fields_INSTANCE_SESSION_ID] ?? 0);
                // update_time 是 datetime 字符串（2026-11-27 误收割实测立法）：
                // (int)强转得到年份 2026，now-2026 恒超宽限，grace 判据从未生效——
                // 一切收割决定退化纯看会话活水位。必须 strtotime 规范化。
                $rawTouched = (string)($row['update_time'] ?? '');
                $taskTouched = $rawTouched !== '' ? (int)strtotime($rawTouched) : 0;
                if ($taskTouched <= 0) {
                    $taskTouched = (int)($row[AgentTask::schema_fields_STARTED_TIME] ?? 0);
                }
                if ($taskTouched <= 0) {
                    $taskTouched = (int)($row[AgentTask::schema_fields_CREATED_TIME] ?? 0);
                }

                $alive = false;
                $finalizing = false;
                if ($instSid > 0) {
                    $sess = $sm->getSession($instSid);
                    if ($sess) {
                        $act = $sm->sessionActivity($sess);
                        $st = (string)$act['activity_status'];
                        $at = (int)$act['activity_at'];
                        if ($st === 'running' && $at > 0 && ($now - $at) < 300) {
                            $alive = true;
                        } elseif ($at > 0 && ($now - $at) < 60
                            && in_array($st, ['done', 'failed', 'cancelled'], true)) {
                            $finalizing = true;
                        }
                    }
                }
                if ($alive || $finalizing) {
                    continue;
                }
                // 宽限必须覆盖「单次阻塞型 LLM 调用的最大静音期」（2026-11-28
                // task#296 伪收割实测立法）：心跳只在 LLM/工具边界点火，一次
                // 480s 的非流式调用全程静默——120s 宽限必然把所有长思考任务
                // 判成死人（执行体其实活着，完成后还会真 done，账本被收割器
                // 撕成矛盾态）。600s = llm_timeout 480s + 边界余量 120s。
                // 代价：真死 worker 的任务最晚 10 分钟才被收割——比误杀活人
                // 便宜得多。
                $grace = $instSid > 0 ? 600 : 1800;
                if (($now - $taskTouched) < $grace) {
                    continue;
                }

                $task = clone ObjectManager::getInstance(AgentTask::class);
                $task->clearData()->load($taskId);
                if (!$task->getId()
                    || (string)$task->getData(AgentTask::schema_fields_STATUS) !== AgentTask::STATUS_RUNNING) {
                    continue;
                }
                $role = $this->loadRole((int)$task->getData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID));
                if (!$role) {
                    $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_FAILED);
                    $task->setData(AgentTask::schema_fields_ERROR, 'stale task reaped: assignee role missing');
                    $task->setData(AgentTask::schema_fields_FINISHED_TIME, $now);
                    $task->save();
                    // BUG-130：直写终态旁路 finishTask，mention/回流须显式同步
                    $this->writebackTerminal($task, $taskId, AgentTask::STATUS_FAILED, 'stale task reaped: assignee role missing');
                    $reaped++;
                    continue;
                }
                // 收割竞态防护（2026-11-27 run5 立法）：收割判据永远落后于真实
                // 执行体状态——finishTask 直接判 failed 时，若执行体其实活着且接近
                // 完成，会出现「账本 failed 但随后被 done 覆盖/双写回流」矛盾。
                // 先戳 interrupt_at：活着的执行体下一心跳自决 cancelled（干净路径）；
                // 只有执行体真的死了（心跳不再来）才由收割 finishTask 归一 failed。
                // 真死场景 interrupt_at 无消费者，不影响归一结果。
                $interruptAt = (int)$task->getData(AgentTask::schema_fields_INTERRUPT_AT);
                if ($interruptAt <= 0) {
                    $task->setData(AgentTask::schema_fields_INTERRUPT_AT, $now);
                    $task->save();
                }
                $this->finishTask(
                    $task,
                    $taskId,
                    (int)$task->getData(AgentTask::schema_fields_PROJECT_ID),
                    $role,
                    (string)$task->getData(AgentTask::schema_fields_PROMPT),
                    null,
                    'stale task reaped: worker lost'
                );
                $reaped++;
            } catch (\Throwable) {
            }
        }
        return $reaped;
    }

    /**
     * 打断目标实例：同 (project, assignee_role, assignee_agent) 的 running 任务
     * 标记 interrupt_at=now，executeTask 心跳在下一引擎边界中止（status=cancelled）。
     *
     * @return list<int> 被标记的任务ID
     */
    public function interruptTarget(int $projectId, int $roleId, string $agentCode, int $excludeTaskId = 0): array
    {
        $ids = [];
        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            $rows = (clone $prototype)->reset()->clearQuery()
                ->where(AgentTask::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $roleId)
                ->where(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE, $agentCode)
                ->where(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING)
                ->select()->fetch()->toModels();
            foreach ($rows as $row) {
                if (!$row instanceof AgentTask) {
                    continue;
                }
                // toModels() 行模型 getId() 恒为 0（_primary_key 未初始化），主键须取 task_id 字段
                $id = (int)($row->getData(AgentTask::schema_fields_TASK_ID) ?: $row->getId());
                if ($id <= 0 || $id === $excludeTaskId) {
                    continue;
                }
                if ((int)$row->getData(AgentTask::schema_fields_INTERRUPT_AT) > 0) {
                    continue;
                }
                // toModels() 行模型未带主键上下文，save() 不会命中行；按 ID 重载再写
                $fresh = clone ObjectManager::getInstance(AgentTask::class);
                $fresh->clearData()->load($id);
                if (!$fresh->getId()
                    || (int)$fresh->getData(AgentTask::schema_fields_INTERRUPT_AT) > 0) {
                    continue;
                }
                $fresh->setData(AgentTask::schema_fields_INTERRUPT_AT, time());
                $fresh->save();
                $ids[] = $id;
            }
        } catch (\Throwable) {
        }
        return $ids;
    }

    /** guide 投递：引导语写入实例会话（role=user 进入 LLM 上下文）；wake=1 时立即唤醒执行 */
    private function guideInstance(int $mentionId, AgentChatSession $instanceSession, int $fromSessionId, string $prompt, int $mentionDepth, array $mention, string $agentCode, int $roleId): array
    {
        $guideText = "【引导】来自会话 #{$fromSessionId} 的 @ 提及（guide 模式，不产生派单任务）：\n" . $prompt;
        $wake = !empty($mention['wake']) && (string)$mention['wake'] !== '0';

        if ($wake) {
            // 唤醒：直接以引导语跑一个实例回合（引擎负责落 user/assistant 消息）
            try {
                $role = $this->loadRole($roleId);
                if ($role) {
                    $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
                    $runtime->runTurn([
                        'prompt' => $guideText,
                        'session_id' => (int)$instanceSession->getId(),
                        'role_id' => $roleId,
                        'project_id' => (int)$instanceSession->getData(AgentChatSession::schema_fields_PROJECT_ID),
                        'agent_code' => $agentCode,
                        'channel' => AgentChatSession::CHANNEL_AGENT,
                        'skip_mentions' => true,
                        'mention_depth' => $mentionDepth,
                        // 无人值守免审批（同 executeTask 立法）：guide+wake 回合
                        // 对端无人，审批必超时；安全边界在角色授权 scope。
                        'auto_approve_tools' => true,
                    ]);
                }
            } catch (\Throwable $e) {
                $this->audit()->markStatus($mentionId, 'failed', $e->getMessage());
                return ['success' => false, 'error' => $e->getMessage(), 'mention_id' => $mentionId];
            }
        } else {
            try {
                $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
                $sm->addMessage(
                    $instanceSession,
                    AgentChatMessage::ROLE_USER,
                    $guideText,
                    [],
                    '',
                    '',
                    ['kind' => 'mention_guide', 'mention_id' => $mentionId, 'from_session_id' => $fromSessionId]
                );
            } catch (\Throwable $e) {
                $this->audit()->markStatus($mentionId, 'failed', $e->getMessage());
                return ['success' => false, 'error' => $e->getMessage(), 'mention_id' => $mentionId];
            }
        }

        $this->audit()->markStatus($mentionId, 'guided');
        return [
            'success' => true,
            'dispatched' => true,
            'delivery' => self::DELIVERY_GUIDE,
            'mention_id' => $mentionId,
            'instance_session_id' => (int)$instanceSession->getId(),
            'status' => 'guided',
        ];
    }

    /** 创建 AgentTask（幂等键含 delivery+depth；重复提交返回既有任务） */
    private function createTask(array $opts): array
    {
        $role = $opts['role'];
        $agentCode = (string)$opts['agent_code'];
        $prompt = (string)$opts['prompt'];
        $delivery = (string)($opts['delivery_mode'] ?? self::DELIVERY_SYNC);
        $depth = (int)($opts['mention_depth'] ?? 0);
        $fromSessionId = (int)($opts['session_id'] ?? 0);

        // BUG-93 同立法（dispatch() 分钟桶注释）：时间维度幂等
        $idempotencyKey = 'mention_' . hash('sha256', implode('|', [
            $fromSessionId,
            (int)$role->getId(),
            $agentCode,
            $delivery,
            $depth,
            $prompt,
        ])) . '|m' . (int)floor(time() / 60);

        try {
            $prototype = ObjectManager::getInstance(AgentTask::class);
            $existing = clone $prototype;
            $existing->reset()->clearQuery()
                ->where(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey)
                ->find()->fetch();
            if ($existing->getId()) {
                return ['task' => $existing, 'idempotent_replay' => true];
            }
        } catch (\Throwable) {
        }

        $task = clone ObjectManager::getInstance(AgentTask::class);
        $task->clearData();
        $task->setData(AgentTask::schema_fields_PROJECT_ID, (int)$opts['project_id']);
        $task->setData(AgentTask::schema_fields_SESSION_ID, $fromSessionId);
        $task->setData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID, (int)$role->getId());
        $task->setData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE, $agentCode);
        $task->setData(AgentTask::schema_fields_PROMPT, $prompt);
        $task->setData(AgentTask::schema_fields_REQUIRE_APPROVAL, 0);
        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_QUEUED);
        $task->setData(AgentTask::schema_fields_DELIVERY_MODE, $delivery);
        $task->setData(AgentTask::schema_fields_INSTANCE_SESSION_ID, (int)($opts['instance_session_id'] ?? 0));
        $task->setData(AgentTask::schema_fields_MENTION_DEPTH, $depth);
        $task->setData(AgentTask::schema_fields_IDEMPOTENCY_KEY, $idempotencyKey);
        $task->setData(AgentTask::schema_fields_CREATED_BY_TYPE, (string)($opts['created_by_type'] ?? 'system'));
        $task->setData(AgentTask::schema_fields_CREATED_BY_ID, (string)($opts['created_by_id'] ?? ''));
        $task->save();

        return ['task' => $task];
    }

    /** Weline.Queue 幂等入队（biz_key=agent_task:{id}，单消费槽位）；BUG-201 public 化——postRetry 曾反射私刑调用 */
    public function admitQueue(int $taskId): int
    {
        try {
            $admission = ObjectManager::getInstance(IdempotentQueueAdmission::class);
            return (int)$admission->admit([
                'class' => \Weline\Agent\Queue\AgentTaskDispatchQueue::class,
                'name' => 'Agent task #' . $taskId,
                'module' => self::MODULE,
                'content' => ['task_id' => $taskId],
                'biz_key' => 'agent_task:' . $taskId,
                'idempotency_scope' => 'agent_task_dispatch',
                'idempotency_key' => 'agent_task:' . $taskId,
                'auto' => true,
            ]);
        } catch (\Throwable $e) {
            error_log('[TeamDispatchService::admitQueue] task=' . $taskId . ' ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * 派单结果转述回合（dispatch-relay-identity §AC-3/AC-4）：
     * 来源会话空闲时以主持人角色跑一个轻量回合——读 system 回报并第三人称
     * 转述给用户。skip_mentions 防再派单；kind=dispatch_relay 标记触发指令
     * 消息供前端隐藏；任何失败静默（转述是增强不是阻断点）。
     */
    private function triggerRelayTurn(AgentChatSession $source, AgentTask $task, int $taskId, string $statusText, string $excerpt = '', bool $waitForDrain = true): void
    {
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            // 快队列环境下回流常落在来源回合在途期间——等待排水（6×10s 上限），
            // 否则转述永远不发、用户只能看到裸 system 回报。排水失败则放弃
            // （system 消息已在库，前端「协作回流」仍可见，不丢失）。
            // BUG-12 修复（2026-11-27）：放弃不再永久——sweepPendingRelays cron
            // 会扫到缺转述的回报补投。$waitForDrain=false 供 sweep 非阻塞调用。
            if ($waitForDrain) {
                for ($i = 0; $i < 6; $i++) {
                    $act = $sm->sessionActivity($source);
                    $busy = (($act['activity_status'] ?? '') === 'running'
                        && (int)($act['activity_at'] ?? 0) > 0
                        && (time() - (int)$act['activity_at']) < 300);
                    if (!$busy) {
                        break;
                    }
                    SchedulerSystem::sleep(10);
                }
            }
            $act = $sm->sessionActivity($source);
            if (($act['activity_status'] ?? '') === 'running'
                && (int)($act['activity_at'] ?? 0) > 0
                && (time() - (int)$act['activity_at']) < 300) {
                return; // 60s 未排水——放弃转述，回报本身不丢
            }
            $assigneeLabel = (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE);
            // 回报正文直接嵌入指令——早期版本让模型「见上方系统消息」，
            // 实测它锚定到原用户消息里的「已排队」占位块（同前缀【团队派单结果】）
            // 而看不见真正回报。嵌正文后零歧义。
            $relayPrompt = "【转述指令】派单任务 #{$taskId}（@{$assigneeLabel}，{$statusText}）。"
                . "以下是该角色真实执行后的回报正文：\n----------\n{$excerpt}\n----------\n"
                . "请以你的主持人身份用第三人称向用户转述以上回报："
                . "开头点名这是谁的回报，正文如实转述要点（长回报可适当归纳但不得遗漏关键结论），"
                . "末尾可补一句你的简要点评或下一步建议。禁止以第一人称扮演该角色，禁止重新派单。";
            $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
            $runtime->runTurn([
                'prompt' => $relayPrompt,
                'session_id' => (int)$source->getId(),
                'project_id' => (int)$source->getData(AgentChatSession::schema_fields_PROJECT_ID),
                'channel' => AgentChatSession::CHANNEL_AGENT,
                'skip_mentions' => true,
                'guard_concurrent' => true,
                'meta_json_extra' => ['kind' => 'dispatch_relay', 'task_id' => $taskId],
            ]);
        } catch (\Throwable) {
            // 并发护栏命中/会话异常等——静默，回报 system 消息已在库不丢失
        }
    }

    /**
     * 缺转述回报补投（BUG-12，2026-11-27 立法）：
     * triggerRelayTurn 排水失败/并发护栏命中时转述永久丢失，用户永远等不到
     * 承诺的「第一时间转述」（实测 task#254 完成恰逢 interrupt 回合在途，
     * relay 静默放弃）。本方法由 cron 周期调用：扫最近 dispatch_result 回报，
     * 同会话无 dispatch_relay 即补投（非阻塞，忙则下轮再试）。
     *
     * @return array{scanned:int,relayed:int,skipped:int}
     */
    public function sweepPendingRelays(int $sinceSeconds = 86400): array
    {
        $stats = ['scanned' => 0, 'relayed' => 0, 'skipped' => 0];
        try {
            $rows = (clone ObjectManager::getInstance(AgentChatMessage::class))
                ->reset()->clearQuery()
                ->where(AgentChatMessage::schema_fields_CREATED_AT, time() - $sinceSeconds, '>=')
                ->where('meta_json', '%"kind":"dispatch_result"%', 'LIKE')
                ->order(AgentChatMessage::schema_fields_CREATED_AT, 'ASC')
                ->limit(100)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return $stats;
        }
        if (!is_array($rows) || $rows === []) {
            return $stats;
        }

        $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $stats['scanned']++;
            try {
                $meta = json_decode((string)($row['meta_json'] ?? ''), true);
                if (!is_array($meta)) {
                    continue;
                }
                $taskId = (int)($meta['task_id'] ?? 0);
                $sessionId = (int)($row[AgentChatMessage::schema_fields_SESSION_ID] ?? 0);
                if ($taskId <= 0 || $sessionId <= 0) {
                    continue;
                }
                // 已有转述（触发指令或应答任一即算）→ 跳过
                // BUG-134（2026-11-30）：dedup 原用 LIKE '%"kind":"dispatch_relay","task_id":12%'
                // 前缀碰撞——task_id=12 会误配 120/123/128 等全部前缀家族，后续 task 被判
                // 「已有转述」跳过，补投承诺对用户静默违约。LIKE 仅作粗筛（索引友好），
                // 精确判定必须 PHP 侧解码比对。
                $dupRows = (clone ObjectManager::getInstance(AgentChatMessage::class))
                    ->reset()->clearQuery()
                    ->where(AgentChatMessage::schema_fields_SESSION_ID, $sessionId)
                    ->where('meta_json', '%"kind":"dispatch_relay"%', 'LIKE')
                    ->limit(50)
                    ->select()->fetchArray();
                $hasRelay = false;
                foreach ((array)$dupRows as $dr) {
                    if (!is_array($dr)) {
                        continue;
                    }
                    $dm = json_decode((string)($dr['meta_json'] ?? ''), true);
                    if (is_array($dm) && ($dm['kind'] ?? '') === 'dispatch_relay' && (int)($dm['task_id'] ?? 0) === $taskId) {
                        $hasRelay = true;
                        break;
                    }
                }
                if ($hasRelay) {
                    $stats['skipped']++;
                    continue;
                }
                // 仅 queue 档需要转述（sync/interrupt 本在用户回合上下文呈现）
                $task = clone ObjectManager::getInstance(AgentTask::class);
                $task->clearData()->load($taskId);
                if (!$task->getId()
                    || (string)$task->getData(AgentTask::schema_fields_DELIVERY_MODE) !== self::DELIVERY_QUEUE) {
                    $stats['skipped']++;
                    continue;
                }
                // 会话繁忙 → 下轮再试（不计 skipped，保持在 pending 池）
                $source = $sm->getSession($sessionId);
                if (!$source) {
                    $stats['skipped']++;
                    continue;
                }
                $act = $sm->sessionActivity($source);
                if (($act['activity_status'] ?? '') === 'running'
                    && (int)($act['activity_at'] ?? 0) > 0
                    && (time() - (int)$act['activity_at']) < 300) {
                    continue;
                }
                $finalStatus = (string)$task->getData(AgentTask::schema_fields_STATUS);
                $statusText = match ($finalStatus) {
                    AgentTask::STATUS_DONE => '完成',
                    AgentTask::STATUS_CANCELLED => '已被打断',
                    default => '失败：' . ((string)$task->getData(AgentTask::schema_fields_ERROR) ?: 'unknown'),
                };
                $excerpt = '';
                $rj = json_decode((string)$task->getData(AgentTask::schema_fields_RESULT_JSON), true);
                if (is_array($rj)) {
                    $excerpt = mb_substr(trim((string)($rj['content'] ?? '')), 0, 1500);
                }
                $this->triggerRelayTurn($source, $task, $taskId, $statusText, $excerpt, false);
                $stats['relayed']++;
            } catch (\Throwable) {
                $stats['skipped']++;
            }
        }
        return $stats;
    }

    /**
     * 任务终态旁路回填（BUG-130）：reap/级联/前置失败等不走 finishTask 的
     * 直写终态路径，mention 账与系统回流仍须同步——否则任务已终态而 mention
     * 永驻 queued/running 假活（实测 mention#71↔task#425 收割后断裂）。
     *
     * relay 置 false：收割多在 cron/巡检上下文执行，同步转述是阻塞型 LLM
     * 调用会拖死巡检；system 回流落库后 sweepPendingRelays 自然会补投转述。
     */
    public function writebackTerminal(AgentTask $task, int $taskId, string $finalStatus, ?string $error): void
    {
        try {
            $role = $this->loadRole((int)$task->getData(AgentTask::schema_fields_ASSIGNEE_ROLE_ID));
        } catch (\Throwable) {
            $role = null;
        }
        try {
            $this->writebackResult(
                $task,
                $taskId,
                (int)$task->getData(AgentTask::schema_fields_PROJECT_ID),
                $role,
                (string)$task->getData(AgentTask::schema_fields_PROMPT),
                null,
                $error,
                $finalStatus,
                false
            );
        } catch (\Throwable) {
        }
    }

    /** 结果回流：来源会话 system 消息 + mention 按 task_id 回填 + 轨迹事件 */
    private function writebackResult(AgentTask $task, int $taskId, int $projectId, ?AgentRole $role, string $prompt, mixed $result, ?string $error, string $finalStatus, bool $relay = true): void
    {
        $sourceSessionId = (int)$task->getData(AgentTask::schema_fields_SESSION_ID);
        $excerpt = '';
        if ($result !== null && isset($result->content)) {
            $excerpt = mb_substr(trim((string)$result->content), 0, 1500);
        }
        $statusText = match ($finalStatus) {
            AgentTask::STATUS_DONE => '完成',
            AgentTask::STATUS_CANCELLED => '已被打断',
            default => '失败：' . ($error ?? 'unknown'),
        };
        $body = "【团队派单结果】@" . (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE)
            . "（任务 #{$taskId}，{$statusText}）\n" . $excerpt;

        // system 回流消息仅 queue 档落库（BUG-13，2026-11-27 立法）：
        // sync/interrupt 的结果已通过实时 dispatch_result 气泡（进度呈现）+
        // 主持人回合答案（终稿，用户在场亲见）双重呈现，再落 system 消息是
        // 同答案第三遍渲染——历史里用户看到生硬回流原文+主持人转述两遍。
        // queue 档不同：用户不在场/异步，system 回流是 relay 转述的载体与未读数源。
        $deliveryMode = (string)$task->getData(AgentTask::schema_fields_DELIVERY_MODE);
        if ($sourceSessionId > 0 && $deliveryMode === self::DELIVERY_QUEUE) {
            try {
                $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
                $source = $sm->getSession($sourceSessionId);
                if ($source) {
                    $sm->addMessage(
                        $source,
                        AgentChatMessage::ROLE_SYSTEM,
                        $body,
                        [],
                        '',
                        '',
                        ['kind' => 'dispatch_result', 'task_id' => $taskId, 'status' => $finalStatus]
                    );
                    if ($relay) {
                        $this->triggerRelayTurn($source, $task, $taskId, $statusText, $excerpt);
                    }
                    // relay=false 的旁路终态（BUG-130 收割类）：转述由
                    // sweepPendingRelays 补投——system 回报已在库，补投扫描会命中。
                }
            } catch (\Throwable) {
            }
        }

        try {
            $mention = $this->audit()->findByTaskId($taskId);
            if ($mention) {
                $mentionStatus = match ($finalStatus) {
                    AgentTask::STATUS_DONE => 'done',
                    AgentTask::STATUS_CANCELLED => 'cancelled',
                    default => 'failed',
                };
                $this->audit()->markStatus((int)$mention->getId(), $mentionStatus, $error);
            }
        } catch (\Throwable) {
        }

        try {
            ObjectManager::getInstance(AgentLedgerService::class)->track('mention_dispatch', [
                'project_id' => $projectId,
                'ref_type' => AgentLedgerService::REF_TASK,
                'ref_id' => $taskId,
                'actor_role_id' => $role !== null ? (int)$role->getId() : 0,
                'actor_agent_code' => (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE),
                'summary' => '派单任务' . $statusText . '：@' . (string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE),
                'payload' => ['task_id' => $taskId, 'status' => $finalStatus, 'source_session_id' => $sourceSessionId],
            ]);
        } catch (\Throwable) {
        }

        // R271：产物发布任务终态 → 服务端权威回写发布状态机（用户面板直读）。
        // note 优先取执行结果摘要（常含线上链接），失败时取错误原因。
        $publishNote = $excerpt !== '' ? $excerpt : (string)($error ?? '');
        $this->syncDeliverablePublishState($task, $finalStatus, mb_substr($publishNote, 0, 1500));
    }

    /**
     * R271：产物发布状态机同步（服务端权威，不依赖角色自觉）。
     * 按 publish_task_id 反查产物行：
     *  - running：任务进入执行 → markPublishRunning；
     *  - done/failed/cancelled：终态 → finalizePublish（其内部有不降级守卫，
     *    角色已自行置 published 时不会被 failed 覆盖）。
     */
    private function syncDeliverablePublishState(AgentTask $task, string $state, string $note = ''): void
    {
        try {
            $taskId = (int)$task->getData(AgentTask::schema_fields_TASK_ID);
            if ($taskId <= 0) {
                $taskId = (int)$task->getId();
            }
            if ($taskId <= 0) {
                return;
            }
            $row = (clone ObjectManager::getInstance(AgentDeliverable::class))
                ->reset()->clearQuery()
                ->where(AgentDeliverable::schema_fields_PUBLISH_TASK_ID, $taskId)
                ->limit(1)
                ->select()->fetchArray();
            $first = is_array($row) ? ($row[0] ?? null) : null;
            if (!is_array($first)) {
                return;
            }
            $deliverableId = (int)($first[AgentDeliverable::schema_fields_DELIVERABLE_ID] ?? 0);
            if ($deliverableId <= 0) {
                return;
            }
            $svc = ObjectManager::getInstance(DeliverableService::class);
            if ($state === AgentDeliverable::PUBLISH_RUNNING) {
                $svc->markPublishRunning($deliverableId);
                return;
            }
            // 终态：done=成功；failed/cancelled=失败（cancelled 语义=发布未完成）
            $svc->finalizePublish($deliverableId, $state === 'done', $note);
            // R275：成功终态做真实核验——任务 done ≠ 真上线，服务端探测回执 URL
            // 判四态（confirmed/blocked/failed/unverified）独立落 publish_verify
            ObjectManager::getInstance(PublishVerificationService::class)
                ->verifyTerminal($deliverableId, $state === 'done', $note);
        } catch (\Throwable) {
        }
    }

    private function audit(): MentionAuditService
    {
        return ObjectManager::getInstance(MentionAuditService::class);
    }

    private function loadRole(int $roleId): ?AgentRole
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $prototype = $this->roleModel ?? ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->clearData()->load($roleId);
            if (!$role->getId() || $role->getData(AgentRole::schema_fields_STATUS) === AgentRole::STATUS_DISABLED) {
                return null;
            }
            return $role;
        } catch (\Throwable) {
            return null;
        }
    }

    private function actorAgentCode(AgentChatSession $session): string
    {
        try {
            $role = $this->loadRole($this->actorRoleIdOf($session));
            if ($role) {
                $runtime = $this->runtime ?? ObjectManager::getInstance(AgentRuntimeService::class);
                return $runtime->resolveAgentCode([], $role);
            }
        } catch (\Throwable) {
        }
        return '';
    }

    private function actorContext(AgentChatSession $session): string
    {
        $channel = (string)$session->getData(AgentChatSession::schema_fields_CHANNEL);
        $contextId = (string)$session->getData(AgentChatSession::schema_fields_CONTEXT_ID);
        return trim($channel . ':' . $contextId, ':');
    }

    private function executeTask(
        AgentTask $task,
        int $taskId,
        int $projectId,
        AgentRole $role,
        string $prompt,
        AgentRuntimeService $runtime
    ): array {
        $agentCode = trim((string)$task->getData(AgentTask::schema_fields_ASSIGNEE_AGENT_CODE));
        if ($agentCode === '') {
            $agentCode = $runtime->resolveAgentCode([], $role);
        }

        // 实例会话：任务统一落到 (project×role×agent_code) worker 会话，
        // 实例跨任务保有连续上下文（mention-grouped-dispatch §5.2）
        $instanceSessionId = (int)$task->getData(AgentTask::schema_fields_INSTANCE_SESSION_ID);
        try {
            $sm = $this->sessionManager ?? ObjectManager::getInstance(ChatSessionManager::class);
            $instanceSession = $instanceSessionId > 0 ? $sm->getSession($instanceSessionId) : null;
            if (!$instanceSession) {
                $instanceSession = $sm->getOrCreateInstanceSession($projectId, $role, $agentCode);
            }
            $instanceSessionId = (int)$instanceSession->getId();
        } catch (\Throwable $e) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_FAILED);
            $task->setData(AgentTask::schema_fields_ERROR, 'instance session failed: ' . $e->getMessage());
            $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
            $task->save();
            // BUG-130：直写终态旁路 finishTask，mention/回流须显式同步
            $this->writebackTerminal($task, $taskId, AgentTask::STATUS_FAILED, 'instance session failed: ' . $e->getMessage());
            return ['success' => false, 'task_id' => $taskId, 'error' => $task->getData(AgentTask::schema_fields_ERROR)];
        }

        $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_RUNNING);
        $task->setData(AgentTask::schema_fields_STARTED_TIME, time());
        $task->setData(AgentTask::schema_fields_INSTANCE_SESSION_ID, $instanceSessionId);
        $task->save();

        // R271：产物发布任务转入执行中 → 发布状态机 running（用户在产物面板可见）。
        $this->syncDeliverablePublishState($task, AgentDeliverable::PUBLISH_RUNNING);

        // interrupt 心跳：引擎在 LLM/工具边界周期性调用；interrupt_at 非空或
        // status=cancelled → 抛错中止，executeTask 归一为 cancelled
        $heartbeat = static function () use ($taskId): void {
            try {
                $fresh = clone ObjectManager::getInstance(AgentTask::class);
                $fresh->clearData()->load($taskId);
                if (!$fresh->getId()) {
                    return;
                }
                $status = (string)$fresh->getData(AgentTask::schema_fields_STATUS);
                $interruptAt = (int)$fresh->getData(AgentTask::schema_fields_INTERRUPT_AT);
                if ($status === AgentTask::STATUS_CANCELLED || ($interruptAt > 0 && $status === AgentTask::STATUS_RUNNING)) {
                    throw new \RuntimeException('agent_task_interrupted');
                }
                // 任务行活性水位（2026-11-27 误收割立法二）：收割器的宽限判据
                // 是 taskTouched（任务行 update_time），而 executeTask 只在状态迁移时
                // save——长任务开场 120s 后 update_time 静止，实例会话一旦也静默
                // （嵌套派单链阻塞）收割器无任何活信号可认。心跳顺带戳任务行，
                // 让「worker 还在干活」在收割判据里直接可见。
                //
                // 必须走 query 级单字段 UPDATE（2026-11-28 僵尸覆写实测立法）：
                // save() 按 getModelChangedData 差异写——心跳若 load 到收割器
                // finishTask 前的快照，update_time 之外还带一串陈旧字段差异，
                // 会把 error/状态列覆写回旧值。单字段 UPDATE 只戳水位、永不
                // 搬运其他列。注意 ->fetch() 才真正执行。
                try {
                    $fresh->getQuery()->clearQuery()
                        ->where(AgentTask::schema_fields_TASK_ID, $taskId)
                        ->update(['update_time' => date('Y-m-d H:i:s')])
                        ->fetch();
                } catch (\Throwable) {
                }
            } catch (\RuntimeException $e) {
                throw $e;
            } catch (\Throwable) {
                // 读取失败不阻断执行
            }
            // 活性上溯（2026-11-27 BUG-15 run5 误收割立法）：嵌套同步派单链中
            // 祖先回合阻塞等后代，自己的实例会话停止打点——收割器以「会话 activity
            // 300s 静默」判死，把活着的编排链整树误杀（实测 task#289/291 在
            // 后代 task#292 正在执行时被 reap）。后代有心跳 = 祖先会话必然有在途
            // 派单，此处顺带刷新祖先实例会话的 activity_at 水位。
            try {
                $taskRow = clone ObjectManager::getInstance(AgentTask::class);
                $taskRow->clearData()->load($taskId);
                $dispatcherSid = (int)$taskRow->getData(AgentTask::schema_fields_SESSION_ID);
                if ($dispatcherSid > 0) {
                    $sm = ObjectManager::getInstance(ChatSessionManager::class);
                    $ancestor = $sm->getSession($dispatcherSid);
                    if ($ancestor) {
                        $sm->touchSessionActivity($ancestor);
                    }
                }
            } catch (\Throwable) {
                // 活性上溯失败不阻断执行
            }
        };

        try {
            $result = $runtime->runTurn([
                'prompt' => $prompt,
                'role_id' => (int)$role->getId(),
                'project_id' => $projectId,
                // 不传 agent_code：实例会话的 agent_code 是角色绑定元数据，
                // 显式透传会让 resolveExecutorKind 误判为「用户直选任务型 Agent」
                // 而委托给零工具的 Weline_Ai catalog agent（chat_agent tools_count=0），
                // 角色技能面（filesystem/shell 等）将整体失效。agent_code 由
                // resolveAgentCode 回退 role.agent_code 解析，meta/账本口径不变。
                'session_id' => $instanceSessionId,
                'channel' => AgentChatSession::CHANNEL_AGENT,
                'meta_json' => null,
                'skip_mentions' => true,
                'mention_depth' => (int)$task->getData(AgentTask::schema_fields_MENTION_DEPTH),
                'heartbeat' => $heartbeat,
                // 异步工作回合：编排/多步任务工具迭代放宽（默认 5 轮不够建团队）
                'max_iterations' => 20,
                // BUG-15 复测实测（2026-11-27）：强模型组织编排单次 LLM 调用
                // （大 prompt×多工具 schema）远超 180s 默认超时，无人值守回合
                // 时间便宜——放宽到 480s 防复杂编排任务被误杀。
                'llm_timeout' => 480,
                // 无人值守任务回合免人工审批（2026-11-27 伪完成根因立法）：
                // 派单执行链路另一端没有任何人——filesystem.write/shell.execute
                // 这类 is_dangerous 工具的审批请求永远等不到点击，120s 后批准
                // 超时、写操作全部 failed，执行者只能在报告里「纸面完成」
                // （实测 task#292 六次写全部 Tool approval timeout，零落盘
                // 零交付物却记 done）。安全边界由 PermissionValidator 的角色
                // 授权（fs.write:<项目工作目录> 等 scope）承担，与 FlowRunner
                // 无人值守节点同口径（其 turnOpts 早已 auto_approve_tools=true）。
                'auto_approve_tools' => true,
            ]);
        } catch (\Throwable $e) {
            return $this->finishTask($task, $taskId, $projectId, $role, $prompt, null, $e->getMessage());
        }

        if (!$result->success) {
            return $this->finishTask($task, $taskId, $projectId, $role, $prompt, $result, (string)($result->error ?? 'turn failed'));
        }

        return $this->finishTask($task, $taskId, $projectId, $role, $prompt, $result, null);
    }

    /** 任务终态归一：done/failed/cancelled（interrupt 中止识别）+ 结果回流 */
    private function finishTask(
        AgentTask $task,
        int $taskId,
        int $projectId,
        AgentRole $role,
        string $prompt,
        mixed $result,
        ?string $error
    ): array {
        $interrupted = $error !== null && str_contains($error, 'agent_task_interrupted');
        $ok = $result !== null && (bool)($result->success ?? false) && !$interrupted;

        if ($interrupted) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_CANCELLED);
            $task->setData(AgentTask::schema_fields_ERROR, 'interrupted by newer mention');
        } elseif ($ok) {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_DONE);
            // 账本一致性（2026-11-27 收割竞态立法）：收割器误杀/中断竞态下 error
            // 字段可能已被写入（stale task reaped / interrupted），而执行体其实
            // 活着并完成——done 终态必须清 error 残留，否则下游验收/审计读到
            // 「done 但带错误」的矛盾账本（run5 task#289 实测）。
            $task->setData(AgentTask::schema_fields_ERROR, null);
            $task->setData(AgentTask::schema_fields_RESULT_JSON, json_encode([
                'content' => (string)$result->content,
                'agent_code' => $result->agentCode ?? '',
                'model_code' => $result->modelCode ?? '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $task->setData(AgentTask::schema_fields_STATUS, AgentTask::STATUS_FAILED);
            $task->setData(AgentTask::schema_fields_ERROR, mb_substr((string)($error ?? 'turn failed'), 0, 8000));
        }
        $task->setData(AgentTask::schema_fields_FINISHED_TIME, time());
        $task->save();

        // 强制清账（2026-11-28 task#296 实测立法）：save() 按差异写——竞态下
        // 收割器已把 error 写库，而本对象内存快照 error 本就为 null（未变更），
        // setData(null) 不产生差异 → DB 里的 reap 错误永远清不掉，产出
        // 「done 但 error 残留」矛盾账本。终态归一必须按终态事实强制落写
        // error 列（done/cancelled=空，failed=截断文本）。
        try {
            $forcedErrorValue = match ($task->getData(AgentTask::schema_fields_STATUS)) {
                AgentTask::STATUS_DONE => null,
                default => mb_substr((string)$task->getData(AgentTask::schema_fields_ERROR), 0, 8000),
            };
            $task->getQuery()->clearQuery()
                ->where(AgentTask::schema_fields_TASK_ID, $taskId)
                ->update(['error' => $forcedErrorValue])
                ->fetch();
        } catch (\Throwable) {
        }

        $finalStatus = (string)$task->getData(AgentTask::schema_fields_STATUS);
        try {
            $this->writebackResult($task, $taskId, $projectId, $role, $prompt, $result, $error, $finalStatus);
        } catch (\Throwable) {
        }

        if (!$ok) {
            return [
                'success' => false,
                'task_id' => $taskId,
                'status' => $finalStatus,
                'error' => (string)$task->getData(AgentTask::schema_fields_ERROR),
            ];
        }

        return [
            'success' => true,
            'task_id' => $taskId,
            'status' => AgentTask::STATUS_DONE,
            'result' => (string)$result->content,
        ];
    }
}
