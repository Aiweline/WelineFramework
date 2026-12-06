<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentKnowledgeChunk;
use Weline\Agent\Model\AgentMemoryNode;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * Backend admin mutations shared by BinQuery + controllers.
 */
class AgentAdminService
{
    public function __construct(
        private readonly AgentRole $roleModel,
        private readonly AgentSkill $skillModel,
        private readonly AgentSchedule $scheduleModel,
        private readonly AgentChatSession $sessionModel,
        private readonly ChatSessionManager $sessionManager,
        private readonly RoleConfigAssistant $roleConfigAssistant,
        private readonly AgentEngine $agentEngine,
        private readonly AgentMemoryNode $memoryNodeModel,
        private readonly AgentKnowledgeChunk $knowledgeChunkModel,
    ) {}

    /**
     * 归档/恢复知识块（R47）：SOP 纯机器写入零人工治理面——烂 SOP/测试残留
     * 永久污染检索注入，此前只能 SQL 兜底。归档后检索即刻排除（status=active 过滤）。
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function toggleKnowledgeChunk(int $id): array
    {
        $chunk = $this->knowledgeChunkModel->clearData()->load($id);
        if (!$chunk->getId()) {
            return ['success' => false, 'msg' => (string)__('知识块不存在')];
        }
        $isActive = (string)$chunk->getData(AgentKnowledgeChunk::schema_fields_STATUS) === AgentKnowledgeChunk::STATUS_ACTIVE;
        $newStatus = $isActive ? AgentKnowledgeChunk::STATUS_ARCHIVED : AgentKnowledgeChunk::STATUS_ACTIVE;
        $chunk->setData(AgentKnowledgeChunk::schema_fields_STATUS, $newStatus);
        $chunk->save();
        return [
            'success' => true,
            'msg' => $isActive ? (string)__('已归档，检索将不再命中') : (string)__('已恢复'),
            'data' => ['status' => $newStatus],
        ];
    }

    /**
     * 归档/恢复记忆节点。BUG-51：页面宣称「不需要的可以归档」但入口从未存在。
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function toggleMemoryNode(int $id): array
    {
        $node = $this->memoryNodeModel->load($id);
        if (!$node->getId()) {
            return ['success' => false, 'msg' => (string)__('记忆节点不存在')];
        }
        $isActive = (string)$node->getData(AgentMemoryNode::schema_fields_STATUS) === AgentMemoryNode::STATUS_ACTIVE;
        $newStatus = $isActive ? AgentMemoryNode::STATUS_ARCHIVED : AgentMemoryNode::STATUS_ACTIVE;
        $node->setData(AgentMemoryNode::schema_fields_STATUS, $newStatus);
        $node->save();
        return [
            'success' => true,
            'msg' => $isActive ? (string)__('已归档') : (string)__('已恢复'),
            'data' => ['status' => $newStatus],
        ];
    }

    /**
     * 交付物状态流转（BUG-277）：审批闭环此前仅智能体侧（OrgRouteSkill）可达，
     * 管理员/用户 UI 零触达——review 态产物永卡死。状态白名单与
     * DeliverableService::setStatus 同口径（draft/review/approved/published/archived）。
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function setDeliverableStatus(int $id, string $status): array
    {
        if (!in_array($status, DeliverableService::statuses(), true)) {
            return ['success' => false, 'msg' => (string)__('无效的状态值「%{1}」，可选：%{2}', [$status, implode('、', DeliverableService::statuses())])];
        }
        $ok = ObjectManager::getInstance(DeliverableService::class)->setStatus($id, $status);
        if (!$ok) {
            return ['success' => false, 'msg' => (string)__('交付物不存在或已被删除')];
        }
        $labels = [
            'draft' => (string)__('已退回草稿'),
            'review' => (string)__('已提交审核'),
            'approved' => (string)__('已批准'),
            'published' => (string)__('已发布'),
            'archived' => (string)__('已归档'),
        ];
        return [
            'success' => true,
            'msg' => $labels[$status] ?? (string)__('状态已更新'),
            'data' => ['status' => $status],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function saveRole(array $payload): array
    {
        $id = (int)($payload['id'] ?? 0);
        $code = trim((string)($payload['code'] ?? ''));
        $name = trim((string)($payload['name'] ?? ''));
        $systemPrompt = (string)($payload['system_prompt'] ?? '');
        $modelId = (int)($payload['model_id'] ?? 0);
        $scenarioAdapterCode = trim((string)($payload['scenario_adapter_code'] ?? ''));
        $status = (string)($payload['status'] ?? AgentRole::STATUS_ENABLED);
        $description = (string)($payload['description'] ?? '');
        $icon = (string)($payload['icon'] ?? 'mdi-robot');

        $permissions = $this->parseStringList(
            $payload['permissions'] ?? [],
            (string)($payload['permissions_text'] ?? '')
        );
        $selectedSkills = $this->parseStringList($payload['skills'] ?? []);
        $selectedPlugins = $this->parseStringList($payload['plugins'] ?? []);
        $agentCode = trim((string)($payload['agent_code'] ?? ''));
        $modelConfig = $this->parseJsonArray(
            $payload['model_config'] ?? null,
            (string)($payload['model_config_text'] ?? '')
        );
        // 组织维度字段（前台角色管理）：上级角色/项目归属/默认工作模式/执行档位/默认角色
        $hasOrgFields = array_intersect(
            ['parent_role_id', 'project_id', 'work_mode', 'exec_tier', 'is_default'],
            array_keys($payload)
        ) !== [];

        if ($code === '' || $name === '') {
            return ['success' => false, 'msg' => (string)__('角色代码和名称必填')];
        }

        $existingRole = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_CODE, $code)
            ->find()
            ->fetch();

        if ($existingRole->getId() && (int)$existingRole->getId() !== $id) {
            return ['success' => false, 'msg' => (string)__('角色代码已存在')];
        }

        $role = $id > 0 ? $this->roleModel->load($id) : clone $this->roleModel;
        // 系统角色锁定（2026-12-04 用户立法）：系统层通用角色（总控/OPC老板/总监/主管/
        // 通用助手/流程生成助手等）是提供给用户控制系统的固定件，禁止经管理面/API/
        // 智能体技能修改——只允许框架种子（直写 model，不走本服务）维护升级。
        if ($id > 0 && $role->getId() && $role->isSystem()) {
            return ['success' => false, 'msg' => (string)__('「%{1}」是系统角色，属于平台控制平面，不允许修改', [(string)$role->getData(AgentRole::schema_fields_NAME) ?: $code])];
        }
        if ($id <= 0) {
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
        }
        // 自优化学习默认开启；编辑既有角色未传键时保留原值
        if (array_key_exists('self_optimize_enabled', $payload)) {
            $role->setData(AgentRole::schema_fields_SELF_OPTIMIZE_ENABLED, !empty($payload['self_optimize_enabled']) ? 1 : 0);
        } elseif ($id <= 0) {
            $role->setData(AgentRole::schema_fields_SELF_OPTIMIZE_ENABLED, 1);
        }
        if ($id <= 0 && $role->getData(AgentRole::schema_fields_LEARNING_NOTES) === null) {
            $role->setData(AgentRole::schema_fields_LEARNING_NOTES, '[]');
        }
        $role->setData(AgentRole::schema_fields_CODE, $code);
        $role->setData(AgentRole::schema_fields_NAME, $name);
        $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $systemPrompt);
        $role->setData(AgentRole::schema_fields_STATUS, $status);
        $role->setData(AgentRole::schema_fields_DESCRIPTION, $description);
        $role->setData(AgentRole::schema_fields_ICON, $icon !== '' ? $icon : 'mdi-robot');
        $role->setData(AgentRole::schema_fields_MODEL_ID, $modelId > 0 ? $modelId : null);
        $role->setData(
            AgentRole::schema_fields_SCENARIO_ADAPTER_CODE,
            $scenarioAdapterCode !== '' ? $scenarioAdapterCode : null
        );
        // 权限/技能/插件三件套缺键保留（2026-11-26 数据破坏修复）：编辑既有角色时，
        // 键不存在=调用方不管这三件（保留原值）；键存在（含显式空数组）=以入参为准。
        // 此前无条件覆盖——团队页编辑器未暴露权限编辑却硬编码 permissions:[]
        // 任何一次改名/改提示词保存都会把角色权限插件全清空，执行岗瞬间无牙。
        // BUG-126（2026-11-30）：选技能即隐式授予其所需权限——UI 无权限编辑器，
        // 新建角色 permissions 恒空=天生无牙角色（勾了 shell.execute 也永远 Permission
        // denied）。技能是用户显式勾选的能力意图，权限是它的兑现前提：按所选技能
        // 推断授权集并入（union，不覆盖显式授权）。与 RoleConfigAssistant
        // inferPermissionsBySkills 同口径，创建/编辑同构——编辑新增技能同样补授权，
        // 移除技能不回收权限（保留语义宽于技能面无害，收窄是管理员显式行为）。
        $inferredPermissions = $this->inferPermissionsBySkills($selectedSkills);
        if ($inferredPermissions !== []) {
            $permissions = array_values(array_unique(array_merge($permissions, $inferredPermissions)));
        }
        if (array_key_exists('permissions', $payload) || $id <= 0) {
            $role->setPermissions($permissions);
        }
        if (array_key_exists('skills', $payload) || $id <= 0) {
            $role->setSkills($selectedSkills);
        }
        if (array_key_exists('plugins', $payload) || $id <= 0) {
            $role->setPlugins($selectedPlugins);
        }
        if ($agentCode !== '') {
            $role->setData(AgentRole::schema_fields_AGENT_CODE, $agentCode);
        }
        $role->setModelConfig($modelConfig);
        if ($hasOrgFields) {
            // 上级角色：仅允许指向存在的角色；自指/成环显式拒绝（BUG-98——
            // 此前自指静默不写入上级，调用方看到「保存成功」以为生效，数据语义落空；
            // 且本服务是全部写路径（API/role.manage/team.setup）的最后收口，
            // RoleManageSkill 的 wouldCycle 防御不覆盖 API 直写面）。
            if (array_key_exists('parent_role_id', $payload)) {
                $parentId = (int)$payload['parent_role_id'];
                if ($parentId > 0) {
                    if ($id > 0 && $parentId === $id) {
                        return ['success' => false, 'msg' => (string)__('上级角色不能是自己')];
                    }
                    if ($id > 0 && $this->wouldCycle($id, $parentId)) {
                        return ['success' => false, 'msg' => (string)__('上级角色会形成汇报环')];
                    }
                    $parent = $this->roleModel->reset()
                        ->where(AgentRole::schema_fields_ROLE_ID, $parentId)
                        ->find()->fetch();
                    if ($parent->getId()) {
                        $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
                    } else {
                        return ['success' => false, 'msg' => (string)__('上级角色不存在') . ': ' . $parentId];
                    }
                } else {
                    $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, null);
                }
            }
            // 项目归属：0=全局角色；>0 须为存在的项目
            if (array_key_exists('project_id', $payload)) {
                $projectId = max(0, (int)$payload['project_id']);
                if ($projectId > 0) {
                    try {
                        $project = ObjectManager::getInstance(AgentProject::class)->clearData()->load($projectId)->fetch();
                        $projectId = $project->getId() ? $projectId : 0;
                    } catch (\Throwable) {
                        $projectId = 0;
                    }
                }
                $role->setData(AgentRole::schema_fields_PROJECT_ID, $projectId);
            }
            if (array_key_exists('work_mode', $payload)) {
                $role->setData(AgentRole::schema_fields_WORK_MODE, trim((string)$payload['work_mode']));
            }
            if (array_key_exists('exec_tier', $payload)) {
                $tier = strtolower(trim((string)$payload['exec_tier']));
                $role->setData(AgentRole::schema_fields_EXEC_TIER,
                    in_array($tier, ['ask', 'plan', 'code'], true) ? $tier : 'code');
            }
            if (array_key_exists('is_default', $payload)) {
                $role->setData(AgentRole::schema_fields_IS_DEFAULT, !empty($payload['is_default']) ? 1 : 0);
            }
        }
        $role->save();

        return [
            'success' => true,
            'msg' => (string)__('保存成功'),
            'data' => ['id' => (int)$role->getId()],
        ];
    }

    /** parent 祖先链上溯，若能回到 roleId 则成环（BUG-98 写路径收口） */
    private function wouldCycle(int $roleId, int $parentId): bool
    {
        $cur = $parentId;
        for ($i = 0; $i < 20 && $cur > 0; $i++) {
            if ($cur === $roleId) {
                return true;
            }
            try {
                $r = (clone $this->roleModel)->reset()
                    ->where(AgentRole::schema_fields_ROLE_ID, $cur)
                    ->find()->fetch();
                $cur = (int)$r->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
            } catch (\Throwable) {
                return false;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{success: bool, msg: string, data?: mixed}
     */
    public function suggestRole(array $payload): array
    {
        $skills = $this->listActiveSkillsForSuggest();
        $models = [];
        $adapters = [];

        $suggestion = $this->roleConfigAssistant->buildSuggestion($payload, $models, $adapters, $skills);

        return [
            'success' => true,
            'msg' => (string)__('建议已生成'),
            'data' => $suggestion,
        ];
    }

    /**
     * @return array{success: bool, msg: string}
     */
    public function deleteRole(int $id): array
    {
        $role = $this->roleModel->load($id);
        if (!$role->getId()) {
            return ['success' => false, 'msg' => (string)__('角色不存在')];
        }
        if ($role->isSystem()) {
            return ['success' => false, 'msg' => (string)__('「%{1}」是系统角色，属于平台控制平面，不允许删除', [(string)$role->getData(AgentRole::schema_fields_NAME)])];
        }
        if ($role->isDefault()) {
            return ['success' => false, 'msg' => (string)__('默认角色不可删除')];
        }
        // 引用护栏：启用中的调度引用该角色时删除=调度每次执行必败——
        // 先用护栏挡住，管理员自行停用/改绑后再删（BUG-70 UI 首暴露删除入口即需此护栏）。
        $boundSchedules = $this->scheduleModel->reset()
            ->where(AgentSchedule::schema_fields_ROLE_ID, $id)
            ->where(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED)
            ->select()
            ->fetchArray();
        if (is_array($boundSchedules) && $boundSchedules !== []) {
            $names = array_map(
                static fn($row) => is_array($row) ? (string)($row['name'] ?? '') : '',
                array_slice($boundSchedules, 0, 3)
            );
            return [
                'success' => false,
                'msg' => (string)__('该角色被启用中的调度引用，请先停用或改绑：%{1}', implode('、', array_filter($names))),
            ];
        }
        $role->delete();
        return ['success' => true, 'msg' => (string)__('删除成功')];
    }

    /**
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function toggleRole(int $id): array
    {
        $role = $this->roleModel->load($id);
        if (!$role->getId()) {
            return ['success' => false, 'msg' => (string)__('角色不存在')];
        }
        if ($role->isSystem()) {
            return ['success' => false, 'msg' => (string)__('「%{1}」是系统角色，属于平台控制平面，不允许停用/启用切换', [(string)$role->getData(AgentRole::schema_fields_NAME)])];
        }
        $newStatus = $role->isEnabled() ? AgentRole::STATUS_DISABLED : AgentRole::STATUS_ENABLED;
        $role->setData(AgentRole::schema_fields_STATUS, $newStatus);
        $role->save();
        return [
            'success' => true,
            'msg' => (string)__('状态已更新'),
            'data' => ['status' => $newStatus],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function saveSchedule(array $payload): array
    {
        $id = (int)($payload['id'] ?? 0);
        $roleId = (int)($payload['role_id'] ?? 0);
        $name = trim((string)($payload['name'] ?? ''));
        $description = (string)($payload['description'] ?? '');
        $triggerExpr = (string)($payload['trigger_expr'] ?? '');
        $prompt = trim((string)($payload['prompt'] ?? ''));
        $context = $payload['context'] ?? [];
        $status = (string)($payload['status'] ?? AgentSchedule::STATUS_ENABLED);

        if ($name === '' || $prompt === '') {
            return ['success' => false, 'msg' => (string)__('任务名称和提示词不能为空')];
        }

        // BUG-49：服务端 cron 表达式硬校验——此前「banana」可落库并静默按每小时执行。
        $triggerExpr = trim($triggerExpr);
        if ($triggerExpr === '' || !AgentSchedule::validateCronExpr($triggerExpr)) {
            return ['success' => false, 'msg' => (string)__('触发时间格式不正确，请使用标准 Cron 表达式（分 时 日 月 周），如 0 9 * * * 表示每天 9 点')];
        }

        if (!in_array($status, [AgentSchedule::STATUS_ENABLED, AgentSchedule::STATUS_DISABLED], true)) {
            $status = AgentSchedule::STATUS_ENABLED;
        }

        $schedule = $id > 0 ? $this->scheduleModel->load($id) : clone $this->scheduleModel;
        $schedule->setData(AgentSchedule::schema_fields_ROLE_ID, $roleId);
        $schedule->setData(AgentSchedule::schema_fields_NAME, $name);
        $schedule->setData(AgentSchedule::schema_fields_DESCRIPTION, $description);
        $schedule->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
        $schedule->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, $triggerExpr);
        $schedule->setData(AgentSchedule::schema_fields_PROMPT, $prompt);
        $schedule->setData(AgentSchedule::schema_fields_STATUS, $status);

        if (is_string($context)) {
            $decoded = json_decode($context, true);
            $context = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($context)) {
            $context = [];
        }
        $schedule->setContext($context);
        $schedule->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $schedule->calculateNextRun());
        $schedule->save();

        return [
            'success' => true,
            'msg' => (string)__('保存成功'),
            'data' => ['id' => (int)$schedule->getId()],
        ];
    }

    /**
     * @return array{success: bool, msg: string}
     */
    public function deleteSchedule(int $id): array
    {
        $schedule = $this->scheduleModel->load($id);
        if (!$schedule->getId()) {
            return ['success' => false, 'msg' => (string)__('任务不存在')];
        }
        $schedule->delete();
        return ['success' => true, 'msg' => (string)__('删除成功')];
    }

    /**
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function toggleSchedule(int $id): array
    {
        $schedule = $this->scheduleModel->load($id);
        if (!$schedule->getId()) {
            return ['success' => false, 'msg' => (string)__('任务不存在')];
        }
        $newStatus = $schedule->isEnabled() ? AgentSchedule::STATUS_DISABLED : AgentSchedule::STATUS_ENABLED;
        $schedule->setData(AgentSchedule::schema_fields_STATUS, $newStatus);
        $schedule->save();
        return [
            'success' => true,
            'msg' => (string)__('状态已更新'),
            'data' => ['status' => $newStatus],
        ];
    }

    /**
     * @return array{success: bool, msg: string}
     */
    public function runSchedule(int $id): array
    {
        $schedule = $this->scheduleModel->load($id);
        if (!$schedule->getId()) {
            return ['success' => false, 'msg' => (string)__('任务不存在')];
        }
        // BUG-66：原实现纯哑弹——返回 success 但什么都没做（无队列无执行），
        // 管理员点「立即执行」得到绿色提示任务却从不运行。修复为真实领取语义：
        // next_run_at 置为当前时刻，cron 下一周期（≤5 分钟）拾取执行。
        // 执行链复用 ScheduleRunner 全套语义（并发护栏/日志/失败记账），
        // 不在 web 请求内同步跑 LLM（90s nginx 必死，BUG-54 同族病灶）。
        if (!$schedule->isEnabled()) {
            return ['success' => false, 'msg' => (string)__('任务已停用，请先启用再执行')];
        }
        $schedule->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, time());
        $schedule->save();
        return ['success' => true, 'msg' => (string)__('已领取，将在下一调度周期（5 分钟内）执行，执行结果见执行日志')];
    }

    /**
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function toggleSkill(int $id): array
    {
        $skill = $this->skillModel->load($id);
        if (!$skill->getId()) {
            return ['success' => false, 'msg' => (string)__('技能不存在')];
        }
        $newStatus = $skill->isActive() ? 0 : 1;
        $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, $newStatus);
        $skill->save();
        return [
            'success' => true,
            'msg' => (string)__('状态已更新'),
            'data' => ['is_active' => $newStatus],
        ];
    }

    /**
     * @return array{success: bool, msg: string}
     */
    public function archiveSession(int $id): array
    {
        $session = $this->sessionModel->load($id);
        if (!$session->getId()) {
            return ['success' => false, 'msg' => (string)__('会话不存在')];
        }
        $this->sessionManager->archiveSession($session);
        return ['success' => true, 'msg' => (string)__('已归档')];
    }

    /**
     * @return array{success: bool, msg: string}
     */
    public function deleteSession(int $id): array
    {
        $session = $this->sessionModel->load($id);
        if (!$session->getId()) {
            return ['success' => false, 'msg' => (string)__('会话不存在')];
        }
        $this->sessionManager->deleteSession($session);
        return ['success' => true, 'msg' => (string)__('已删除')];
    }

    /**
     * Backend chat console: send one user message and run AgentEngine.
     *
     * @param array<string, mixed> $payload
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function sendMessage(array $payload): array
    {
        $message = trim((string)($payload['message'] ?? ''));
        $roleCode = trim((string)($payload['role_code'] ?? ''));
        $sessionId = (int)($payload['session_id'] ?? 0);
        $contextId = trim((string)($payload['context_id'] ?? ''));
        $channel = trim((string)($payload['channel'] ?? AgentChatSession::CHANNEL_WEB));
        if ($channel === '') {
            $channel = AgentChatSession::CHANNEL_WEB;
        }

        if ($message === '') {
            return ['success' => false, 'msg' => (string)__('消息不能为空')];
        }
        if ($roleCode === '') {
            return ['success' => false, 'msg' => (string)__('请先选择角色')];
        }

        $role = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_CODE, $roleCode)
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->find()
            ->fetch();
        if (!$role->getId()) {
            return ['success' => false, 'msg' => (string)__('角色不存在或已禁用')];
        }

        if ($sessionId > 0) {
            $session = $this->sessionManager->getSession($sessionId);
            if ($session === null) {
                return ['success' => false, 'msg' => (string)__('会话不存在')];
            }
            if ((int)$session->getData(AgentChatSession::schema_fields_ROLE_ID) !== (int)$role->getId()) {
                return ['success' => false, 'msg' => (string)__('会话与角色不匹配')];
            }
        } else {
            $session = $this->sessionManager->getOrCreateSession(
                $role,
                $channel,
                $contextId !== '' ? $contextId : ('backend-console-' . (string)$role->getId())
            );
        }

        $result = $this->agentEngine->execute($message, $role, $session);
        if (!$result->success) {
            return [
                'success' => false,
                'msg' => (string)($result->error ?: __('对话失败')),
                'data' => [
                    'session_id' => (int)$session->getId(),
                    'content' => (string)$result->content,
                    'tool_calls' => is_array($result->toolCalls ?? null) ? $result->toolCalls : [],
                ],
            ];
        }

        return [
            'success' => true,
            'msg' => (string)__('回复已生成'),
            'data' => [
                'session_id' => (int)$session->getId(),
                'content' => (string)$result->content,
                'tool_calls' => is_array($result->toolCalls ?? null) ? $result->toolCalls : [],
            ],
        ];
    }

    /**
     * @return array{success: bool, msg: string, data?: array<string, mixed>}
     */
    public function getChatHistory(int $sessionId, int $limit = 50): array
    {
        if ($sessionId <= 0) {
            return ['success' => false, 'msg' => (string)__('会话 ID 无效')];
        }
        $session = $this->sessionManager->getSession($sessionId);
        if ($session === null) {
            return ['success' => false, 'msg' => (string)__('会话不存在')];
        }

        $limit = max(1, min(200, $limit));
        $messages = $this->sessionManager->getMessageHistory($session, $limit);
        $rows = [];
        foreach ($messages as $message) {
            if (is_object($message) && method_exists($message, 'getData')) {
                $rows[] = $message->getData();
            } elseif (is_array($message)) {
                $rows[] = $message;
            }
        }

        return [
            'success' => true,
            'msg' => (string)__('成功'),
            'data' => [
                'session' => $session->getData(),
                'messages' => $rows,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listActiveSkillsForSuggest(): array
    {
        // 逐行调用 getId()/getData()，必须对象化。
        $skills = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->order(AgentSkill::schema_fields_CATEGORY, 'ASC')
            ->select()
            ->fetch()
            ->toModels();

        $data = [];
        foreach ($skills as $skill) {
            $data[] = [
                'id' => (int)$skill->getId(),
                'code' => (string)$skill->getData(AgentSkill::schema_fields_CODE),
                'name' => (string)$skill->getData(AgentSkill::schema_fields_NAME),
                'description' => (string)$skill->getData(AgentSkill::schema_fields_DESCRIPTION),
                'category' => (string)$skill->getData(AgentSkill::schema_fields_CATEGORY),
                'is_dangerous' => (int)$skill->getData(AgentSkill::schema_fields_IS_DANGEROUS),
                'requires_confirmation' => (int)$skill->getData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION),
            ];
        }
        return $data;
    }

    /**
     * 按所选技能推断所需权限（BUG-126）——与 RoleConfigAssistant::inferPermissionsBySkills
     * 同口径：技能是用户显式勾选的能力意图，权限是兑现前提。仅产出推断集，
     * 合并策略由调用方决定（union 并入，不覆盖显式授权）。
     *
     * @param array<string> $skills
     * @return array<string>
     */
    private function inferPermissionsBySkills(array $skills): array
    {
        $permissions = [];

        foreach ($skills as $skillCode) {
            if (!is_string($skillCode)) {
                continue;
            }
            if (str_starts_with($skillCode, 'filesystem.read')) {
                $permissions[] = 'fs.read:/app/*';
            }
            if (str_starts_with($skillCode, 'filesystem.write')) {
                $permissions[] = 'fs.write:/var/*';
            }
            if (str_starts_with($skillCode, 'shell.execute')) {
                $permissions[] = 'shell.execute:*';
            }
            if (str_starts_with($skillCode, 'http.request')) {
                $permissions[] = 'http.request:*';
            }
            if (str_starts_with($skillCode, 'database.query')) {
                $permissions[] = 'db.read:*';
            }
        }

        return array_values(array_unique($permissions));
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function parseStringList(mixed $raw, string $textFallback = ''): array
    {
        $values = [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = preg_split('/[\r\n,]+/', $raw) ?: [];
            }
        }
        if (is_array($raw)) {
            foreach ($raw as $item) {
                $value = trim((string)$item);
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }
        if ($values === [] && $textFallback !== '') {
            foreach (preg_split('/[\r\n,]+/', $textFallback) ?: [] as $item) {
                $value = trim((string)$item);
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }
        return array_values(array_unique($values));
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>
     */
    private function parseJsonArray(mixed $raw, string $textFallback = ''): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $candidate = is_string($raw) && trim($raw) !== '' ? $raw : $textFallback;
        if (trim($candidate) === '') {
            return [];
        }
        $decoded = json_decode($candidate, true);
        return is_array($decoded) ? $decoded : [];
    }
}
