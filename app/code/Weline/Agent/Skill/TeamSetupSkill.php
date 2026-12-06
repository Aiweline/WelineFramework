<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentTask;
use Weline\Agent\Service\AgentAdminService;
use Weline\Agent\Service\FlowCanvasService;
use Weline\Agent\Service\PatrolService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Agent\Service\TeamDispatchService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Session\SessionFactory;

/**
 * 团队编排技能（team.setup）—— 通用助手「建立一个团队」的执行入口
 *
 * 组织拓扑（2026-11-25 产品经理修正版）：用户 → CEO（常设顶层老板，统管所有团队）
 *   → 牵头人（CEO 直属下属，按团队指派）→ 成员。
 *   通用助手只协助访谈与调用本技能，建团后即退场——团队事务全归 CEO 线。
 *
 * bootstrap：访谈参数齐备后一键落地——
 *   1) 按名查/建 AgentProject（config.team 记录 CEO 与汇报会话）；
 *   2) 解析 CEO 角色：ceo_role_id/code 命中即复用；否则查常设共享 CEO
 *      （固定 code=org_ceo，顶层 parent=0）；都没有才按 ceo_name 新建——
 *      CEO 全局唯一常设，跨团队共享统管；
 *   3) FlowCanvasService::createDraftFlow 建项目主流程草稿；
 *   4) PatrolService::upsertProjectPatrol 给 CEO 挂项目巡检（默认 1h）；
 *   5) 组装结构化建团简报 → TeamDispatchService::dispatch 队列异步派给 CEO，
 *      由 CEO 决定亲自牵头或用 role.manage 指派牵头人（其直属下属）搭建团队。
 *
 * status：汇报项目 CEO/组织树/流程/任务/巡检近况。
 */
class TeamSetupSkill implements SkillInterface
{
    /** CEO/牵头人编排工具集：组织路由 + 角色管理 + 流程画布 + 定时任务 + 任务清单 */
    private const LEAD_SKILLS = [
        'org.route',
        'role.manage',
        'flow.canvas',
        'schedule.manage',
        'todo.write',
        'todo.read',
        'chat.ask',
    ];

    private const DEFAULT_PATROL_INTERVAL = 3600;
    /** 常设共享 CEO 固定 code——全局唯一顶层老板，跨团队复用统管 */
    private const CEO_CODE = 'org_ceo';
    private const DEFAULT_CEO_PROMPT = '你是用户的 AI 组织 CEO（顶层老板），统管全部团队与项目，直接向用户本人汇报。你的职责：承接用户的建团/业务需求，决定亲自牵头还是指派牵头人（用 role.manage 创建你的直属下属），审批团队架构与关键方案，跟踪各项目进度，处理跨团队协调与异常。你有直属下属时必须走 org.route 层级协作：任务派给合适的直属下属，禁止越级直接指挥成员的成员。产出物用 deliverable_register 登记。需要用户确认/决策的关键信息（团队规模、方案取舍、资源投入等）用 chat.ask 投选择问题卡给用户（target=report + reply_back=true），不要埋在汇报文本里等用户自由回复。你是组织树顶层（parent=0），上级只有用户本人——不要向上 escalate 给其他 agent。';

    public function __construct(
        private ?TeamDispatchService $dispatcher = null,
        private ?AgentAdminService $admin = null,
        private ?PatrolService $patrol = null,
        private ?FlowCanvasService $flowCanvas = null,
    ) {
    }

    public function getCode(): string
    {
        return 'team.setup';
    }

    public function getName(): string
    {
        return (string)__('团队编排');
    }

    public function getDescription(): string
    {
        return (string)__('团队编排：bootstrap 按访谈结果创建/复用项目与牵头人、建流程草稿并异步派单让牵头人搭建团队；status 查询团队搭建进度');
    }

    public function getCategory(): string
    {
        return 'agent';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['bootstrap', 'status'],
                    'description' => (string)__('操作类型：bootstrap=创建/编排团队；status=查询团队进度'),
                ],
                'project_name' => ['type' => 'string', 'description' => (string)__('bootstrap 项目/团队名称（必填）')],
                'org_brief' => ['type' => 'string', 'description' => (string)__('bootstrap 组织与项目要求：做什么、给谁、预期产出（访谈结论汇总）')],
                'ceo_name' => ['type' => 'string', 'description' => (string)__('bootstrap 老板/CEO 名字（必填，用户指定——组织顶层老板，统管所有团队；已有常设 CEO 时自动复用）')],
                'ceo_code' => ['type' => 'string', 'description' => (string)__('bootstrap 复用指定 CEO 角色 code（可选）')],
                'ceo_role_id' => ['type' => 'integer', 'description' => (string)__('bootstrap 复用指定 CEO 角色ID（可选）')],
                'ceo_system_prompt' => ['type' => 'string', 'description' => (string)__('bootstrap CEO 系统提示词（可选，缺省用 CEO 默认人格）')],
                'team_scale' => ['type' => 'string', 'description' => (string)__('bootstrap 团队规模预期（可选，如 1-3/4-6/7-10/10+）——进建团简报指导牵头人规划角色数量')],
                'flow_name' => ['type' => 'string', 'description' => (string)__('bootstrap 主流程名（可选，缺省用项目名）')],
                'schedules' => [
                    'type' => 'array',
                    'description' => (string)__('bootstrap 定时任务需求（用户访谈结论；每项 {name,assignee,prompt,when}，when 为 cron 或自然语言）'),
                    'items' => ['type' => 'object'],
                ],
                'patrol_interval_seconds' => ['type' => 'integer', 'description' => (string)__('bootstrap 牵头人项目巡检间隔秒（可选，默认 3600）')],
                'project_id' => ['type' => 'integer', 'description' => (string)__('status 项目ID（可选，缺省用会话绑定项目）')],
            ],
            'required' => ['action'],
        ];
    }

    public function getPermissionRequired(): array
    {
        return [];
    }

    public function isDangerous(): bool
    {
        return false;
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function execute(array $params, SkillContext $context): SkillResult
    {
        $action = strtolower(trim((string)($params['action'] ?? '')));
        return match ($action) {
            'bootstrap' => $this->actionBootstrap($params, $context),
            'status' => $this->actionStatus($params, $context),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
        };
    }

    /* ================= bootstrap ================= */

    private function actionBootstrap(array $params, SkillContext $context): SkillResult
    {
        $projectName = trim((string)($params['project_name'] ?? ''));
        // 兼容旧参数：lead_name 兜底当 ceo_name（旧访谈习惯残留时容错，不阻断建团）
        $ceoName = trim((string)($params['ceo_name'] ?? '')) ?: trim((string)($params['lead_name'] ?? ''));
        if ($projectName === '' || $ceoName === '') {
            return SkillResult::error('bootstrap 需要 project_name 与 ceo_name（先向用户问清楚项目与老板/CEO 名字）');
        }

        $session = $context->getSession();
        $sessionId = (int)($session->getData(AgentChatSession::schema_fields_SESSION_ID) ?: $session->getId());
        $orgBrief = trim((string)($params['org_brief'] ?? ''));
        $interval = (int)($params['patrol_interval_seconds'] ?? 0);
        if ($interval <= 0) {
            $interval = self::DEFAULT_PATROL_INTERVAL;
        }
        $interval = max(300, min(86400, $interval));

        // 1) 项目：按名查/建
        $project = $this->findProjectByName($projectName);
        $projectCreated = false;
        if (!$project) {
            $project = $this->createProject($projectName);
            if (!$project) {
                return SkillResult::error('项目创建失败');
            }
            $projectCreated = true;
        }
        $projectId = (int)$project->getData(AgentProject::schema_fields_PROJECT_ID);
        if ($projectId <= 0) {
            $projectId = (int)$project->getId();
        }
        if ($projectId <= 0) {
            return SkillResult::error('项目ID无效');
        }

        // 2) CEO：复用（指定/常设共享）或新建——顶层老板统管所有团队
        $ceo = $this->resolveCeoRole($params, $ceoName);
        if (empty($ceo['ok'])) {
            return SkillResult::error((string)$ceo['error']);
        }
        $ceoRoleId = (int)$ceo['role_id'];
        $ceoCode = (string)$ceo['code'];
        $ceoReused = (bool)$ceo['reused'];
        $ceoName = (string)($ceo['name'] ?? $ceoName);

        // 3) 主流程草稿
        $flowName = trim((string)($params['flow_name'] ?? ''));
        if ($flowName === '') {
            $flowName = $projectName . '主流程';
        }
        $flowId = 0;
        try {
            $flowId = ($this->flowCanvas ?? ObjectManager::getInstance(FlowCanvasService::class))
                ->createDraftFlow($flowName, $projectId);
        } catch (\Throwable $e) {
            return SkillResult::error('流程草稿创建失败: ' . $e->getMessage());
        }

        // 4) 项目 config.team：CEO + 汇报会话（巡检汇报路由据此投递）；
        //    牵头人由 CEO 建团时自行决定（亲自或指派），不在 bootstrap 预设
        try {
            $cfg = $project->getConfig();
            $cfg['team'] = [
                'ceo_role_id' => $ceoRoleId,
                'ceo_code' => $ceoCode,
                'ceo_name' => $ceoName,
                'lead_role_id' => 0,
                'report_session_id' => $sessionId,
                'created_at' => time(),
                'created_via' => 'team.setup',
            ];
            $project->setData(AgentProject::schema_fields_CONFIG_JSON, $cfg);
            $project->save();
        } catch (\Throwable $e) {
            return SkillResult::error('团队配置写入失败: ' . $e->getMessage());
        }

        // 5) CEO 项目巡检（1h 口径；role 巡检由 PatrolService 自动补）
        try {
            ($this->patrol ?? ObjectManager::getInstance(PatrolService::class))
                ->upsertProjectPatrol($projectId, $ceoRoleId, $interval);
        } catch (\Throwable) {
        }

        // 6) 建团简报 → 队列异步派给 CEO（老板决定亲自牵头或指派牵头人）
        $brief = $this->buildBrief($params, $projectName, $orgBrief, $ceoName, $projectId, $ceoRoleId, $ceoCode, $flowId, $interval);
        $dispatch = $this->dispatcher ?? ObjectManager::getInstance(TeamDispatchService::class);
        $dr = $dispatch->dispatch(
            $sessionId,
            $ceoCode,
            $brief,
            false,
            'system',
            'team.setup',
            $projectId,
            TeamDispatchService::DELIVERY_QUEUE
        );
        if (empty($dr['success'])) {
            return SkillResult::error('牵头人派单失败: ' . (string)($dr['error'] ?? 'unknown'));
        }

        return SkillResult::success([
            'project_id' => $projectId,
            'project_name' => $projectName,
            'project_created' => $projectCreated,
            'ceo' => ['role_id' => $ceoRoleId, 'code' => $ceoCode, 'name' => $ceoName, 'reused' => $ceoReused],
            'flow_id' => $flowId,
            'task_id' => (int)($dr['task_id'] ?? 0),
            'task_status' => (string)($dr['status'] ?? 'queued'),
            'patrol_interval_seconds' => $interval,
            'report_session_id' => $sessionId,
            'next' => 'CEO ' . $ceoName . ' 正在队列中异步搭建团队（亲自牵头或指派牵头人、建成员角色/编排流程/按需建定时任务）。通用助手使命已达——后续团队事务请直接与 CEO 对话',
        ], '团队编排已启动：CEO ' . $ceoName . '（' . $ceoCode . '）正在异步搭建');
    }

    /* ================= status ================= */

    private function actionStatus(array $params, SkillContext $context): SkillResult
    {
        $projectId = (int)($params['project_id'] ?? 0);
        if ($projectId <= 0) {
            try {
                $projectId = (int)$context->getSession()->getData(AgentChatSession::schema_fields_PROJECT_ID);
            } catch (\Throwable) {
                $projectId = 0;
            }
        }
        if ($projectId <= 0) {
            return SkillResult::error('status 需要 project_id（或在项目会话中调用）');
        }

        $project = null;
        try {
            $project = clone ObjectManager::getInstance(AgentProject::class);
            $project->reset()->clearQuery()
                ->where(AgentProject::schema_fields_PROJECT_ID, $projectId)
                ->find()->fetch();
        } catch (\Throwable) {
        }
        if (!$project || !$project->getId()) {
            return SkillResult::error('项目不存在: ' . $projectId);
        }
        $cfg = $project->getConfig();
        $team = is_array($cfg['team'] ?? null) ? $cfg['team'] : [];

        // CEO + 直属下属（组织树顶层视角；兼容旧 lead_role_id 数据）
        $lead = null;
        $reports = [];
        $leadRoleId = (int)($team['ceo_role_id'] ?? 0) ?: (int)($team['lead_role_id'] ?? 0);
        if ($leadRoleId > 0) {
            try {
                $lr = clone ObjectManager::getInstance(AgentRole::class);
                $lr->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_ROLE_ID, $leadRoleId)
                    ->find()->fetch();
                if ($lr->getId()) {
                    $lead = [
                        'role_id' => $leadRoleId,
                        'code' => (string)$lr->getData(AgentRole::schema_fields_CODE),
                        'name' => (string)$lr->getData(AgentRole::schema_fields_NAME),
                        'status' => (string)$lr->getData(AgentRole::schema_fields_STATUS),
                        'is_ceo' => (string)$lr->getData(AgentRole::schema_fields_CODE) === self::CEO_CODE,
                    ];
                    $reports = ObjectManager::getInstance(\Weline\Agent\Service\RoleHierarchyService::class)
                        ->directReports($leadRoleId);
                }
            } catch (\Throwable) {
            }
        }

        // 项目流程 + 近期任务
        $flows = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlow::class))->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_PROJECT_ID, $projectId)
                ->order(AgentFlow::schema_fields_FLOW_ID, 'DESC')
                ->limit(20)
                ->select()->fetchArray();
            foreach ((array)$rows as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $flows[] = [
                    'flow_id' => (int)($f[AgentFlow::schema_fields_FLOW_ID] ?? 0),
                    'name' => (string)($f[AgentFlow::schema_fields_NAME] ?? ''),
                    'status' => (string)($f[AgentFlow::schema_fields_STATUS] ?? ''),
                ];
            }
        } catch (\Throwable) {
        }
        $recentTasks = [];
        try {
            $rows = (clone ObjectManager::getInstance(AgentTask::class))->reset()->clearQuery()
                ->where(AgentTask::schema_fields_PROJECT_ID, $projectId)
                ->order(AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(10)
                ->select()->fetchArray();
            foreach ((array)$rows as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $recentTasks[] = [
                    'task_id' => (int)($t[AgentTask::schema_fields_TASK_ID] ?? 0),
                    'assignee_role_id' => (int)($t[AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0),
                    'status' => (string)($t[AgentTask::schema_fields_STATUS] ?? ''),
                    'prompt' => mb_substr((string)($t[AgentTask::schema_fields_PROMPT] ?? ''), 0, 80),
                ];
            }
        } catch (\Throwable) {
        }

        return SkillResult::success([
            'project_id' => $projectId,
            'project_name' => (string)$project->getData(AgentProject::schema_fields_NAME),
            'team' => $team,
            'lead' => $lead,
            'direct_reports' => $reports,
            'flows' => $flows,
            'recent_tasks' => $recentTasks,
        ]);
    }

    /* ================= helpers ================= */

    private function findProjectByName(string $name): ?AgentProject
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentProject::class))->reset()->clearQuery()
                ->where(AgentProject::schema_fields_NAME, $name)
                ->where(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE)
                ->limit(1)
                ->select()->fetchArray();
            $pid = 0;
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $pid = (int)($row[AgentProject::schema_fields_PROJECT_ID] ?? 0);
                    break;
                }
            }
            if ($pid <= 0) {
                return null;
            }
            $project = clone ObjectManager::getInstance(AgentProject::class);
            $project->reset()->clearQuery()
                ->where(AgentProject::schema_fields_PROJECT_ID, $pid)
                ->find()->fetch();
            return $project->getId() ? $project : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function createProject(string $name): ?AgentProject
    {
        try {
            $ownerId = '0';
            try {
                $session = ObjectManager::getInstance(SessionFactory::class)->createBackendSession();
                $uid = (string)($session->getUserId() ?? '');
                if ($uid !== '') {
                    $ownerId = $uid;
                }
            } catch (\Throwable) {
            }
            $project = clone ObjectManager::getInstance(AgentProject::class);
            $project->reset()->clearQuery();
            $project->setData(AgentProject::schema_fields_NAME, mb_substr($name, 0, 191));
            $project->setData(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE);
            $project->setData(AgentProject::schema_fields_OWNER_TYPE, AgentProject::OWNER_ADMIN);
            $project->setData(AgentProject::schema_fields_OWNER_ID, $ownerId);
            $project->setData(AgentProject::schema_fields_CONFIG_JSON, []);
            $project->save();
            return $project->getId() ? $project : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * CEO 解析（2026-11-25 产品经理修正版：CEO 常设顶层，统管所有团队）：
     *   ceo_role_id → ceo_code → 常设共享 CEO（固定 code=org_ceo）依次命中复用；
     *   复用时仅补齐缺失编排技能（不动其提示词/技能存量）；
     *   都未命中才按 ceo_name 新建——parent=0 顶层、project_id=0 跨项目全局。
     *   用户→CEO→牵头人→成员：CEO 是唯一顶层，牵头人由 CEO 建团时自行指派。
     */
    private function resolveCeoRole(array $params, string $ceoName): array
    {
        $found = null;
        $ceoRoleId = (int)($params['ceo_role_id'] ?? 0);
        if ($ceoRoleId > 0) {
            $found = $this->loadRoleById($ceoRoleId);
            if (!$found) {
                return ['ok' => false, 'error' => 'ceo_role_id 不存在或已停用: ' . $ceoRoleId];
            }
        }
        if (!$found) {
            $ceoCode = strtolower(trim((string)($params['ceo_code'] ?? '')));
            if ($ceoCode !== '') {
                $found = $this->loadRoleByCode($ceoCode);
                if (!$found) {
                    return ['ok' => false, 'error' => 'ceo_code 不存在或已停用: ' . $ceoCode];
                }
            }
        }
        if (!$found) {
            // 常设共享 CEO：全局唯一顶层老板，跨团队统管——有则复用（忽略新名字）
            $found = $this->loadRoleByCode(self::CEO_CODE);
        }

        if ($found) {
            try {
                $skills = $found->getSkills();
                $dirty = false;
                $missing = array_values(array_diff(self::LEAD_SKILLS, $skills));
                if ($missing !== []) {
                    $found->setSkills(array_values(array_unique(array_merge($skills, $missing))));
                    $dirty = true;
                }
                if ((string)$found->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
                    $found->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
                    $dirty = true;
                }
                // 复用路径模型修复（BUG-15 深挖）：既有 CEO 未绑模型会回落弱默认模型，
                // 组织编排空转（幻觉工具名、零结构化调用）——复用时顺带补齐强模型绑定。
                if ((int)$found->getData(AgentRole::schema_fields_MODEL_ID) <= 0) {
                    $strongId = $this->resolveStrongModelId();
                    if ($strongId > 0) {
                        $found->setData(AgentRole::schema_fields_MODEL_ID, $strongId);
                        $dirty = true;
                    }
                }
                if ($dirty) {
                    $found->save();
                }
            } catch (\Throwable) {
            }
            return [
                'ok' => true,
                'reused' => true,
                'role_id' => (int)($found->getData(AgentRole::schema_fields_ROLE_ID) ?: $found->getId()),
                'code' => (string)$found->getData(AgentRole::schema_fields_CODE),
                'name' => (string)$found->getData(AgentRole::schema_fields_NAME),
            ];
        }

        // 新建常设 CEO：固定 code=org_ceo、顶层 parent=0、project_id=0（跨项目全局）
        $prompt = trim((string)($params['ceo_system_prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = self::DEFAULT_CEO_PROMPT;
        }
        try {
            $svc = $this->admin ?? ObjectManager::getInstance(AgentAdminService::class);
            $result = $svc->saveRole([
                'code' => self::CEO_CODE,
                'name' => $ceoName,
                'system_prompt' => $prompt,
                'description' => 'AI 组织 CEO（顶层老板）：统管全部团队与项目，直接向用户汇报；建团时决定亲自牵头或指派牵头人',
                'agent_code' => 'chat_agent',
                'skills' => self::LEAD_SKILLS,
                'parent_role_id' => 0,
                'project_id' => 0,
                'exec_tier' => 'code',
                // BUG-15 深挖立法（2026-11-27 实测）：组织编排（role.manage/flow.canvas/
                // org.route 多步编排）对工具调用可靠性要求高，glm-5.3-flash 级小模型会
                // 幻觉出不存在的 internal_load_skill 而从未发出结构化工具调用，建团
                // 空转。CEO 创建时必须绑强模型；找不到强模型回落默认也不阻断创建。
                'model_id' => $this->resolveStrongModelId(),
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'CEO 角色创建失败: ' . $e->getMessage()];
        }
        if (empty($result['success'])) {
            return ['ok' => false, 'error' => (string)($result['msg'] ?? 'CEO 角色创建失败')];
        }
        return [
            'ok' => true,
            'reused' => false,
            'role_id' => (int)($result['data']['id'] ?? 0),
            'code' => self::CEO_CODE,
            'name' => $ceoName,
        ];
    }

    /**
     * 组织编排角色强模型解析（真实探活版）：
     * 偏好序逐个微型生成探活——「active」≠可用（2026-11-27 实测 claude-sonnet-5-5
     * active 但缺 API key，绑上即硬失败，比弱默认更糟）。探活全灭返回 0
     * （跟随全局默认——不阻断创建，但建团质量自担）。
     */
    private function resolveStrongModelId(): int
    {
        static $resolved = null;
        if ($resolved !== null) {
            return $resolved;
        }
        $preferred = [
            'auto/deepseek-v4-pro', 'auto/claude-sonnet-5-5', 'claude-sonnet-5-5',
            'auto/kimi-k3.1-pro', 'deepseek-v4-pro', 'auto/claude-opus-5-5', 'deepseek-flash',
        ];
        $candidates = [];
        foreach ($preferred as $code) {
            try {
                $model = clone ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
                $model->reset()->clearQuery()
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE, $code)
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_STATUS, 'active')
                    // BUG-329（2026-12-03）：合取 is_active——toggleStatus/UI 停用只写
                    // is_active，status 是编辑表单生命周期遗留列；单读 status 会把
                    // 已停用模型当生产可用
                    ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                    ->find()->fetch();
                if ($model->getId()) {
                    $candidates[(int)$model->getId()] = $code;
                }
            } catch (\Throwable) {
            }
        }
        foreach ($candidates as $id => $code) {
            try {
                $ai = ObjectManager::getInstance(\Weline\Ai\Service\AiService::class);
                $probe = trim((string)$ai->generate('只回复一个字：好', $code, null, null, ['max_tokens' => 8, 'timeout' => 20]));
                if ($probe !== '') {
                    $resolved = $id;
                    return $resolved;
                }
            } catch (\Throwable) {
                // 探活失败 = 该环境此模型不可用，试下一个
            }
        }
        $resolved = 0;
        return $resolved;
    }

    private function loadRoleById(int $roleId): ?AgentRole
    {
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                ->find()->fetch();
            return ($role->getId() && $role->isEnabled()) ? $role : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function loadRoleByCode(string $code): ?AgentRole
    {
        try {
            $role = clone ObjectManager::getInstance(AgentRole::class);
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, $code)
                ->find()->fetch();
            return ($role->getId() && $role->isEnabled()) ? $role : null;
        } catch (\Throwable) {
            return null;
        }
    }



    /** 建团简报：结构化任务书，牵头人照此用工具落地 */
    private function buildBrief(array $params, string $projectName, string $orgBrief, string $ceoName, int $projectId, int $ceoRoleId, string $ceoCode, int $flowId, int $interval): string
    {
        $schedules = $params['schedules'] ?? [];
        $scheduleText = '';
        if (is_array($schedules) && $schedules !== []) {
            $lines = [];
            foreach (array_slice($schedules, 0, 10) as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $lines[] = '- ' . (string)($s['name'] ?? '定时任务')
                    . '｜执行者：' . (string)($s['assignee'] ?? '牵头人')
                    . '｜时间：' . (string)($s['when'] ?? '')
                    . '｜内容：' . mb_substr((string)($s['prompt'] ?? ''), 0, 200);
            }
            $scheduleText = "\n定时任务需求（用 schedule.manage 落成 AgentSchedule）：\n" . implode("\n", $lines) . "\n";
        } else {
            $scheduleText = "\n定时任务需求：用户未明确要求定时，如业务确有需要可自行用 schedule.manage 创建并说明理由。\n";
        }

        $teamScale = trim((string)($params['team_scale'] ?? ''));
        $scaleLine = $teamScale !== ''
            ? "团队规模预期：{$teamScale}（用户指定——按此规划成员角色数量与分工粒度，不要超配也不要缺配）\n"
            : "团队规模预期：用户未指定——按业务需要自行合理规划并在交付物中注明假设\n";

        return "【团队搭建任务】你是用户的 AI 组织 CEO（{$ceoName}，角色 code={$ceoCode}，role_id={$ceoRoleId}）。"
            . "新项目「{$projectName}」（project_id={$projectId}）已立项，请完成团队与流程搭建，全程留痕。\n\n"
            . "一、项目背景\n"
            . "项目名称：{$projectName}\n"
            . $scaleLine
            . "组织/业务要求：" . ($orgBrief !== '' ? $orgBrief : '（用户未补充，按项目名合理推断并在交付物中注明假设）') . "\n\n"
            . "二、先定牵头方式（你的核心决策）\n"
            . "1. 你可以亲自牵头本项目（自己当牵头人），也可以用 role.manage 指派/创建一个牵头人：\n"
            . "   - 指派牵头人：project_id={$projectId}，parent_role_id={$ceoRoleId}（必须是你的直属下属），\n"
            . "     skills 必须含 org.route + role.manage + flow.canvas + todo.write + todo.read + chat.ask；\n"
            . "   - 牵头人人格（名字/风格）按业务需要自定，system_prompt 写清：职责边界、汇报对象=你（CEO）、产出物要求；\n"
            . "   - 以下「搭建事项」由牵头人执行——你亲自牵头则你自己执行。\n\n"
            . "三、搭建事项（牵头人执行）\n"
            . "1. 用 role.manage 为项目创建所需成员角色（project_id={$projectId}，parent_role_id=牵头人 role_id）：\n"
            . "   - 管理/协调岗：skills 必须含 org.route + todo.write + todo.read；\n"
            . "   - 执行岗（开发/测试/评审/发布/运营等实操角色）：skills 必须含 org.route + todo.write + todo.read\n"
            . "     + filesystem.read + filesystem.write + shell.execute；测试/站点类岗位另加 http.request（页面探活）。\n"
            . "     【硬约束】执行岗不配执行工具 = 无牙摆设：实测测试工程师零工具无法实测只能空谈，遭用户投诉。\n"
            . "     评审岗可只读（去掉 filesystem.write）；涉及外部协作的岗位按需加 chat.ask。\n"
            . "   - 【硬约束·权限闸】skills 只是工具面，还必须用 permissions 参数授权（role.manage save 时一并传），\n"
            . "     否则执行时连撞 Permission denied 仍然无法实操（2026-11-26 实测）：\n"
            . "     执行岗 permissions 基线：fs.read + fs.write:@workspace + fs.write:/tmp/*\n"
            . "     （dev/release 岗加 shell.execute；测试/运营岗加 http.request:*）。\n"
            . "     @workspace 是符号授权——执行期自动解析为本项目工作区，可移植、跨项目复用天然正确；\n"
            . "     禁止拼绝对路径授权（工作区路径随项目变，绝对路径种子数学上必死）。\n"
            . "   - 每个成员写清 system_prompt（职责边界、汇报对象=牵头人、产出物要求；\n"
            . "     完工纪律必须写：产出物 org.route deliverable_register 登记 + 完工 org.route report 向直属上级汇报）。\n"
            . "2. 用 flow.canvas 把项目工作流编排进草稿流程（flow_id={$flowId}，project_id={$projectId}）：\n"
            . "   - 先 action=overview/roles 摸清现状，再 patch 加节点与连线；\n"
            . "   - 节点=成员角色（role_id 取 role.manage/roles 返回的真实值）；prompt_override 写清任务目标+输入来源+产出要求；\n"
            . "   - 需要定期检查状态的节点设 inspect_interval（秒）；\n"
            . "   - 编排完成后用 set_flow 置 status=active。\n"
            . $scheduleText
            . "4. 初始任务可用 org.route dispatch 给直属下属派单启动；需要人工批准的高风险动作用 require_approval=true。\n\n"
            . "四、监控与汇报（已硬编码生效，无需配置）\n"
            . "- 你有项目巡检（每 {$interval} 秒检查项目任务/轨迹）；有下属后自动获得团队巡检（直属下属 1 小时无动静 → 被唤起检查并向下询问）；\n"
            . "- 巡检结论中值得用户知道的事（异常/风险/需决策/重要进展）用 <!--REPORT-->…<!--/REPORT--> 包裹才会汇报到用户会话；没有值得汇报的事不要输出该标记；\n"
            . "- 需要用户拍板/补充信息时，用 chat.ask（target=report，reply_back=true）把选择问题卡投到用户会话——用户点选后答案会作为任务派回给你；不要只在汇报文本里提问等自由回复；\n"
            . "- 你是组织顶层（CEO），上级只有用户本人（汇报落在发起会话），不要向上 escalate 给其他 agent。\n\n"
            . "五、完成后\n"
            . "用 org.route deliverable_register 登记「团队搭建完成」交付物，内容简述：牵头方式（亲自/指派了谁）、成员清单、流程结构、定时任务、遗留事项。";
    }
}
