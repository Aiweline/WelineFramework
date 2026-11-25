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
 * bootstrap：访谈参数齐备后一键落地——
 *   1) 按名查/建 AgentProject（config.team 记录牵头人与汇报会话）；
 *   2) 解析牵头人角色：lead_role_id/code/name 命中即复用（补齐缺失技能），
 *      否则按 lead_name 新建项目私有角色（LEAD_SKILLS 编排工具集）；
 *   3) FlowCanvasService::createDraftFlow 建项目主流程草稿；
 *   4) PatrolService::upsertProjectPatrol 给牵头人挂项目巡检（默认 1h）；
 *   5) 组装结构化建团简报 → TeamDispatchService::dispatch 队列异步派给牵头人，
 *      由牵头人用 role.manage/flow.canvas/schedule.manage/org.route 自主搭建。
 *
 * status：汇报项目团队配置/牵头人/流程/任务/巡检近况。
 */
class TeamSetupSkill implements SkillInterface
{
    /** 牵头人编排工具集：组织路由 + 角色管理 + 流程画布 + 定时任务 + 任务清单 */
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
    private const DEFAULT_LEAD_PROMPT = '你是本项目的牵头人（团队负责人）。你的职责：拆解项目目标、创建下属角色、编排项目工作流、跟踪进度、处理异常、向用户汇报关键结论。你有直属下属时必须走 org.route 层级协作：任务派给合适的直属下属，越界需求向上反馈（本团队向用户汇报）。产出物用 deliverable_register 登记。需要用户确认/决策的关键信息（团队规模、方案取舍等）用 chat.ask 投选择问题卡给用户（target=report + reply_back=true），不要埋在汇报文本里等用户自由回复。';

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
                'lead_name' => ['type' => 'string', 'description' => (string)__('bootstrap 牵头人名字（必填，用户指定）')],
                'lead_code' => ['type' => 'string', 'description' => (string)__('bootstrap 牵头人角色 code（可选；与 lead_role_id/lead_name 命中复用二选一）')],
                'lead_role_id' => ['type' => 'integer', 'description' => (string)__('bootstrap 复用已有牵头人角色ID（可选）')],
                'lead_system_prompt' => ['type' => 'string', 'description' => (string)__('bootstrap 牵头人系统提示词（可选，缺省用通用牵头人提示）')],
                'lead_parent_role_id' => ['type' => 'integer', 'description' => (string)__('bootstrap 牵头人在组织树中的上级角色ID（可选，默认 0=顶层，向用户汇报）')],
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
            default => SkillResult::error('未知 action: ' . $action),
        };
    }

    /* ================= bootstrap ================= */

    private function actionBootstrap(array $params, SkillContext $context): SkillResult
    {
        $projectName = trim((string)($params['project_name'] ?? ''));
        $leadName = trim((string)($params['lead_name'] ?? ''));
        if ($projectName === '' || $leadName === '') {
            return SkillResult::error('bootstrap 需要 project_name 与 lead_name（先向用户问清楚组织/项目/牵头人名字）');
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

        // 2) 牵头人：复用或新建
        $lead = $this->resolveLeadRole($params, $projectId);
        if (empty($lead['ok'])) {
            return SkillResult::error((string)$lead['error']);
        }
        $leadRoleId = (int)$lead['role_id'];
        $leadCode = (string)$lead['code'];
        $leadReused = (bool)$lead['reused'];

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

        // 4) 项目 config.team：牵头人 + 汇报会话（巡检汇报路由据此投递）
        try {
            $cfg = $project->getConfig();
            $cfg['team'] = [
                'lead_role_id' => $leadRoleId,
                'lead_code' => $leadCode,
                'lead_name' => $leadName,
                'report_session_id' => $sessionId,
                'created_at' => time(),
                'created_via' => 'team.setup',
            ];
            $project->setData(AgentProject::schema_fields_CONFIG_JSON, $cfg);
            $project->save();
        } catch (\Throwable $e) {
            return SkillResult::error('团队配置写入失败: ' . $e->getMessage());
        }

        // 5) 牵头人项目巡检（1h 口径；role 巡检由 PatrolService 自动补）
        try {
            ($this->patrol ?? ObjectManager::getInstance(PatrolService::class))
                ->upsertProjectPatrol($projectId, $leadRoleId, $interval);
        } catch (\Throwable) {
        }

        // 6) 建团简报 → 队列异步派给牵头人
        $brief = $this->buildBrief($params, $projectName, $orgBrief, $leadName, $projectId, $leadRoleId, $leadCode, $flowId, $interval);
        $dispatch = $this->dispatcher ?? ObjectManager::getInstance(TeamDispatchService::class);
        $dr = $dispatch->dispatch(
            $sessionId,
            $leadCode,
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
            'lead' => ['role_id' => $leadRoleId, 'code' => $leadCode, 'name' => $leadName, 'reused' => $leadReused],
            'flow_id' => $flowId,
            'task_id' => (int)($dr['task_id'] ?? 0),
            'task_status' => (string)($dr['status'] ?? 'queued'),
            'patrol_interval_seconds' => $interval,
            'report_session_id' => $sessionId,
            'next' => '牵头人正在队列中异步搭建团队（建成员角色/编排流程/按需建定时任务），进度可用 team.setup status 查询',
        ], '团队编排已启动：牵头人 ' . $leadName . '（' . $leadCode . '）正在异步搭建');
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

        // 牵头人 + 直属下属
        $lead = null;
        $reports = [];
        $leadRoleId = (int)($team['lead_role_id'] ?? 0);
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
     * 牵头人解析：lead_role_id → lead_code → lead_name 依次命中复用；
     * 复用时仅补齐缺失 LEAD_SKILLS（不动其提示词/技能存量）；
     * 未命中则新建项目私有角色。
     */
    private function resolveLeadRole(array $params, int $projectId): array
    {
        $leadName = trim((string)($params['lead_name'] ?? ''));
        $roleProto = ObjectManager::getInstance(AgentRole::class);

        $found = null;
        $leadRoleId = (int)($params['lead_role_id'] ?? 0);
        if ($leadRoleId > 0) {
            $found = $this->loadRoleById($leadRoleId);
            if (!$found) {
                return ['ok' => false, 'error' => 'lead_role_id 不存在或已停用: ' . $leadRoleId];
            }
        }
        if (!$found) {
            $leadCode = strtolower(trim((string)($params['lead_code'] ?? '')));
            if ($leadCode !== '') {
                $found = $this->loadRoleByCode($leadCode);
            }
        }
        if (!$found && $leadName !== '') {
            $found = $this->loadRoleByName($leadName, $projectId);
        }

        if ($found) {
            // 复用：补齐缺失编排技能（幂等），不覆盖其余字段
            try {
                $skills = $found->getSkills();
                $missing = array_values(array_diff(self::LEAD_SKILLS, $skills));
                if ($missing !== []) {
                    $found->setSkills(array_values(array_unique(array_merge($skills, $missing))));
                    $found->save();
                }
                if ((string)$found->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
                    $found->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
                    $found->save();
                }
            } catch (\Throwable) {
            }
            return [
                'ok' => true,
                'reused' => true,
                'role_id' => (int)($found->getData(AgentRole::schema_fields_ROLE_ID) ?: $found->getId()),
                'code' => (string)$found->getData(AgentRole::schema_fields_CODE),
                'name' => (string)($found->getData(AgentRole::schema_fields_NAME) ?: $leadName),
            ];
        }

        // 新建
        $code = $this->uniqueLeadCode($params, $leadName, $projectId, $roleProto);
        if ($code === '') {
            return ['ok' => false, 'error' => '无法生成牵头人角色 code（请提供 lead_code）'];
        }
        $prompt = trim((string)($params['lead_system_prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = self::DEFAULT_LEAD_PROMPT;
        }
        $parentId = max(0, (int)($params['lead_parent_role_id'] ?? 0));
        try {
            $svc = $this->admin ?? ObjectManager::getInstance(AgentAdminService::class);
            $result = $svc->saveRole([
                'code' => $code,
                'name' => $leadName,
                'system_prompt' => $prompt,
                'description' => '团队牵头人（' . ($params['project_name'] ?? '') . '）：负责任务拆解、成员创建、流程编排与进度管理',
                'agent_code' => 'chat_agent',
                'skills' => self::LEAD_SKILLS,
                'parent_role_id' => $parentId,
                'project_id' => $projectId,
                'exec_tier' => 'code',
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => '牵头人角色创建失败: ' . $e->getMessage()];
        }
        if (empty($result['success'])) {
            return ['ok' => false, 'error' => (string)($result['msg'] ?? '牵头人角色创建失败')];
        }
        return [
            'ok' => true,
            'reused' => false,
            'role_id' => (int)($result['data']['id'] ?? 0),
            'code' => $code,
            'name' => $leadName,
        ];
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

    private function loadRoleByName(string $name, int $projectId): ?AgentRole
    {
        try {
            $proto = ObjectManager::getInstance(AgentRole::class);
            // 优先同项目角色，其次全局
            foreach ([$projectId, 0] as $pid) {
                if ($pid < 0) {
                    continue;
                }
                $rows = (clone $proto)->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_NAME, $name)
                    ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                    ->where(AgentRole::schema_fields_PROJECT_ID, $pid)
                    ->limit(5)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $rid = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0);
                    $r = $this->loadRoleById($rid);
                    if ($r) {
                        return $r;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return null;
    }

    private function uniqueLeadCode(array $params, string $leadName, int $projectId, object $roleProto): string
    {
        $code = strtolower(trim((string)($params['lead_code'] ?? '')));
        if ($code === '') {
            $code = (string)preg_replace('/[^a-z0-9_]+/', '_', strtolower($leadName));
            $code = trim($code, '_');
            if ($code === '' || !preg_match('/^[a-z]/', $code)) {
                $code = 'lead_' . $projectId;
            }
        }
        $code = substr($code, 0, 60);
        // 全局唯一（AgentRole.code 全库唯一）：冲突时追加序号
        $base = $code;
        for ($i = 2; $i <= 20; $i++) {
            if (!$this->loadRoleByCode($code)) {
                return $code;
            }
            $code = $base . '_' . $i;
        }
        return '';
    }

    /** 建团简报：结构化任务书，牵头人照此用工具落地 */
    private function buildBrief(array $params, string $projectName, string $orgBrief, string $leadName, int $projectId, int $leadRoleId, string $leadCode, int $flowId, int $interval): string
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
                    . '｜执行者：' . (string)($s['assignee'] ?? 'lead')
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

        return "【团队搭建任务】你是「{$projectName}」项目的牵头人（{$leadName}，角色 code={$leadCode}，role_id={$leadRoleId}，project_id={$projectId}）。"
            . "请用你具备的工具完成团队与流程搭建，全程留痕。\n\n"
            . "一、项目背景\n"
            . "项目名称：{$projectName}\n"
            . $scaleLine
            . "组织/业务要求：" . ($orgBrief !== '' ? $orgBrief : '（用户未补充，按项目名合理推断并在交付物中注明假设）') . "\n\n"
            . "二、你要做的事\n"
            . "1. 用 role.manage 为项目创建所需成员角色（project_id={$projectId}，parent_role_id={$leadRoleId}）：\n"
            . "   - 管理/协调岗：skills 必须含 org.route（层级派单与上报）+ todo.write + todo.read；\n"
            . "   - 执行岗：按职责配置 org.route 与合适技能；\n"
            . "   - 每个成员写清 system_prompt（职责边界、汇报对象=你、产出物要求）。\n"
            . "2. 用 flow.canvas 把项目工作流编排进草稿流程（flow_id={$flowId}，project_id={$projectId}）：\n"
            . "   - 先 action=overview/roles 摸清现状，再 patch 加节点与连线；\n"
            . "   - 节点=成员角色（role_id 取 role.manage/roles 返回的真实值）；prompt_override 写清任务目标+输入来源+产出要求；\n"
            . "   - 需要定期检查状态的节点设 inspect_interval（秒）；\n"
            . "   - 编排完成后用 set_flow 置 status=active。\n"
            . $scheduleText
            . "4. 初始任务可用 org.route dispatch 给直属下属派单启动；需要人工批准的高风险动作用 require_approval=true。\n\n"
            . "三、监控与汇报（已硬编码生效，无需你配置）\n"
            . "- 你有项目巡检（每 {$interval} 秒检查项目任务/轨迹）；你有下属后将自动获得团队巡检（直属下属 1 小时无动静 → 你被唤起检查并向下询问）；\n"
            . "- 巡检结论中值得用户知道的事（异常/风险/需决策/重要进展）用 <!--REPORT-->…<!--/REPORT--> 包裹才会汇报到用户会话；没有值得汇报的事不要输出该标记；\n"
            . "- 需要用户拍板/补充信息时，用 chat.ask（target=report，reply_back=true）把选择问题卡投到用户会话——用户点选后答案会作为任务派回给你；不要只在汇报文本里提问等自由回复；\n"
            . "- 你是项目牵头人，上级是用户本人（汇报落在发起会话），不要向上 escalate 给其他 agent。\n\n"
            . "四、完成后\n"
            . "用 org.route deliverable_register 登记「团队搭建完成」交付物，内容简述：成员清单、流程结构、定时任务、遗留事项。";
    }
}
