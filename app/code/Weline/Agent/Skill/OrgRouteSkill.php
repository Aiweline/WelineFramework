<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Service\DeliverableService;
use Weline\Agent\Service\RoleHierarchyService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;
use Weline\Agent\Service\TeamDispatchService;
use Weline\Framework\Manager\ObjectManager;

/**
 * 组织路由技能（org.route）—— 各司其职、层级协作、交付物登记
 *
 * 组织规则（与 ContextBuilder【组织协作规则】块配套）：
 *   - 任务在自己职责内 → 自己做；不属于 → 不越界硬做；
 *   - 直属下属中有更合适角色 → dispatch 派单（同步执行，结果回流，AgentTask 留痕）；
 *   - 需要平级/其他角色协作或组织没有的能力 → escalate 向直属上级反馈，
 *     由上级决策（改派/新建角色/自行处理），禁止越级、禁止私自平级协作；
 *   - 顶层无下级可派 → 如实说明缺口请用户决策；
 *   - 工作产出物 → deliverable_register 登记项目交付物台账。
 *
 * 项目边界：session.project_id 优先；未绑项目时按 params.project_id 或
 * session.metadata.flow_scope.flow_id → flow.project_id 兜底。
 */
class OrgRouteSkill implements SkillInterface
{
    public function __construct(
        private ?RoleHierarchyService $hierarchy = null,
        private ?TeamDispatchService $dispatcher = null,
        private ?DeliverableService $deliverables = null,
    ) {
    }

    public function getCode(): string
    {
        return 'org.route';
    }

    public function getName(): string
    {
        return (string)__('组织路由');
    }

    public function getDescription(): string
    {
        return (string)__('组织协作路由：查看组织位置(chart)、向直属下属派单(dispatch)、向上级反馈决策(escalate)、登记/查询项目交付物(deliverable_register/deliverable_list)、按名查项目(projects——会话未绑定项目时先这里拿 project_id)');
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
                    'enum' => ['chart', 'dispatch', 'escalate', 'deliverable_register', 'deliverable_list', 'deliverable_get', 'projects'],
                    'description' => (string)__('操作类型'),
                ],
                'role_code' => ['type' => 'string', 'description' => (string)__('dispatch 目标角色 code（必须是你的直属下属，chart 可查）')],
                'prompt' => ['type' => 'string', 'description' => (string)__('dispatch 派单内容：任务目标+输入+验收口径')],
                'require_approval' => ['type' => 'boolean', 'description' => (string)__('dispatch 可选：true 时任务停 awaiting_approval 等人工批准后才执行（高风险/不可逆操作用）')],
                'request' => ['type' => 'string', 'description' => (string)__('escalate 上报事项：需要上级决策什么')],
                'reason' => ['type' => 'string', 'description' => (string)__('原因/上下文（可选）')],
                'context' => ['type' => 'string', 'description' => (string)__('escalate 原始任务上下文摘录（可选）')],
                'name' => ['type' => 'string', 'description' => (string)__('deliverable_register 交付物名称')],
                'type' => ['type' => 'string', 'description' => (string)__('交付物类型：document/code/site/page/report/data/artifact')],
                'content' => ['type' => 'string', 'description' => (string)__('交付物内容/摘要')],
                'url' => ['type' => 'string', 'description' => (string)__('交付物链接')],
                'path' => ['type' => 'string', 'description' => (string)__('交付物文件路径')],
                'status' => ['type' => 'string', 'description' => (string)__('deliverable_list 筛选状态：draft/review/approved/published/archived')],
                'deliverable_id' => ['type' => 'integer', 'description' => (string)__('deliverable_get 交付物ID（deliverable_list 返回的 deliverable_id）')],
                'project_id' => ['type' => 'integer', 'description' => (string)__('项目ID（可选，缺省用会话/流程绑定项目；不知道ID时先 action=projects 按名查）')],
                'project' => ['type' => 'string', 'description' => (string)__('项目名称/项目key（可选，自动解析为 project_id——不知道数字ID时直接传名字）')],
                'query' => ['type' => 'string', 'description' => (string)__('projects 动作：按名称/key/workdir 模糊过滤（可选，缺省列全部活跃项目）')],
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
        $role = $context->getRole();
        $roleId = (int)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_ROLE_ID);
        if ($roleId <= 0) {
            $roleId = (int)$role->getId();
        }
        $hierarchy = $this->hierarchy ?? new RoleHierarchyService();

        return match ($action) {
            'chart' => $this->actionChart($hierarchy, $roleId, $role),
            'dispatch' => $this->actionDispatch($params, $context, $hierarchy, $roleId, $role),
            'escalate' => $this->actionEscalate($params, $context, $hierarchy, $roleId, $role),
            'deliverable_register' => $this->actionDeliverableRegister($params, $context),
            'deliverable_list' => $this->actionDeliverableList($params, $context),
            'deliverable_get' => $this->actionDeliverableGet($params, $context),
            'projects' => $this->actionProjects($params),
            default => SkillResult::error('未知 action: ' . $action),
        };
    }

    /* ================= chart ================= */

    private function actionChart(RoleHierarchyService $hierarchy, int $roleId, $role): SkillResult
    {
        $selfCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $selfName = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
        $chain = $hierarchy->chain($roleId);
        $reports = $hierarchy->directReports($roleId);
        $parent = $hierarchy->parentOf($roleId);

        $line = [];
        foreach ($chain as $i => $r) {
            $line[] = ($i === 0 ? '你（' : '') . (string)$r->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME)
                . ($i === 0 ? '）' : '');
        }
        return SkillResult::success([
            'self' => ['role_id' => $roleId, 'code' => $selfCode, 'name' => $selfName],
            'report_line' => $line,
            'is_top' => $parent === null,
            'parent' => $parent ? [
                'role_id' => (int)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_ROLE_ID),
                'code' => (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                'name' => (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME),
            ] : null,
            'direct_reports' => $reports,
            'rule' => 'dispatch 只能发给 direct_reports；其他角色协作一律 escalate 给 parent 由上级决策',
        ]);
    }

    /* ================= dispatch（仅直属下属） ================= */

    private function actionDispatch(array $params, SkillContext $context, RoleHierarchyService $hierarchy, int $roleId, $role): SkillResult
    {
        $targetCode = trim((string)($params['role_code'] ?? ''));
        $prompt = trim((string)($params['prompt'] ?? ''));
        if ($targetCode === '' || $prompt === '') {
            return SkillResult::error('dispatch 需要 role_code 与 prompt');
        }

        // 边界硬校验：目标必须是自己的直属下属，平级/上级/无关角色一律拒绝并引导 escalate
        $reports = $hierarchy->directReports($roleId);
        $hit = null;
        foreach ($reports as $r) {
            if ($r['code'] === $targetCode) {
                $hit = $r;
                break;
            }
        }
        if ($hit === null) {
            $codes = array_map(static fn($r) => $r['code'], $reports);
            return SkillResult::error(
                "角色 '{$targetCode}' 不是你的直属下属，禁止越级/平级私自派单。"
                . '你的下属：' . ($codes ? implode('、', $codes) : '无')
                . '。如需该角色协作或组织没有的能力，请改用 action=escalate 向直属上级反馈。'
            );
        }

        $projectId = $this->resolveProjectId($params, $context);
        $selfCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $reason = trim((string)($params['reason'] ?? ''));
        $requireApproval = !empty($params['require_approval']);
        $fullPrompt = $prompt;
        if ($reason !== '') {
            $fullPrompt = "【派单说明】{$reason}\n\n【任务】\n{$prompt}";
        }

        try {
            $svc = $this->dispatcher ?? new TeamDispatchService();
            $res = $svc->dispatch(
                (int)$context->getSession()->getId(),
                $targetCode,
                $fullPrompt,
                $requireApproval,
                'agent',
                $selfCode,
                $projectId > 0 ? $projectId : null
            );
        } catch (\Throwable $e) {
            return SkillResult::error('dispatch 失败: ' . $e->getMessage());
        }

        if (empty($res['success'])) {
            return SkillResult::error('dispatch 失败: ' . (string)($res['error'] ?? 'unknown'));
        }
        return SkillResult::success([
            'dispatched' => true,
            'task_id' => (int)($res['task_id'] ?? 0),
            'status' => (string)($res['status'] ?? ''),
            'awaiting_approval' => $requireApproval,
            'assignee' => $hit,
            'result_preview' => isset($res['result']) ? mb_substr((string)$res['result'], 0, 2000) : null,
            'note' => $requireApproval
                ? '任务已建并停在 awaiting_approval，须人工批准后执行；对外回复请注明 task_id 与待批状态'
                : '任务已同步执行完毕，上方 result_preview 为下属产出摘要；对外回复请转述要点并注明 task_id 留痕',
        ]);
    }

    /* ================= escalate（仅直属上级） ================= */

    private function actionEscalate(array $params, SkillContext $context, RoleHierarchyService $hierarchy, int $roleId, $role): SkillResult
    {
        $request = trim((string)($params['request'] ?? ''));
        if ($request === '') {
            return SkillResult::error('escalate 需要 request（需要上级决策什么）');
        }
        $parent = $hierarchy->parentOf($roleId);
        if ($parent === null) {
            return SkillResult::error('你已是组织顶层，没有上级可反馈；请直接向用户说明能力缺口并请用户决策');
        }
        $parentCode = (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $parentName = (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
        $selfCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $selfName = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);

        $reason = trim((string)($params['reason'] ?? ''));
        $ctxText = trim((string)($params['context'] ?? ''));
        $body = "【上级决策请求】来自下级「{$selfName}({$selfCode})」\n"
            . "请求事项：{$request}\n"
            . ($reason !== '' ? "原因：{$reason}\n" : '')
            . ($ctxText !== '' ? "上下文：{$ctxText}\n" : '')
            . "请决策：①批准并派给你辖下合适角色（用 org.route dispatch）；②需要新建角色/智能体则说明；③你自行处理；④驳回并说明。";

        $projectId = $this->resolveProjectId($params, $context);
        try {
            $svc = $this->dispatcher ?? new TeamDispatchService();
            $res = $svc->dispatch(
                (int)$context->getSession()->getId(),
                $parentCode,
                $body,
                false,
                'agent',
                $selfCode,
                $projectId > 0 ? $projectId : null
            );
        } catch (\Throwable $e) {
            return SkillResult::error('escalate 失败: ' . $e->getMessage());
        }
        if (empty($res['success'])) {
            return SkillResult::error('escalate 失败: ' . (string)($res['error'] ?? 'unknown'));
        }
        return SkillResult::success([
            'escalated' => true,
            'task_id' => (int)($res['task_id'] ?? 0),
            'status' => (string)($res['status'] ?? ''),
            'to' => ['role_id' => (int)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_ROLE_ID), 'code' => $parentCode, 'name' => $parentName],
            'result_preview' => isset($res['result']) ? mb_substr((string)$res['result'], 0, 2000) : null,
            'note' => '已向直属上级同步反馈并取得决策结果；对外回复请转述决策要点并注明 task_id 留痕',
        ]);
    }

    /* ================= deliverable ================= */

    private function actionDeliverableRegister(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        if ($projectId <= 0) {
            return SkillResult::error('无法确定项目ID：会话未绑定项目且未传 project_id——先 action=projects 按名称查项目拿 ID（或直接传 project=项目名）');
        }
        $data = [
            'name' => (string)($params['name'] ?? ''),
            'type' => (string)($params['type'] ?? ''),
            'content' => (string)($params['content'] ?? ''),
            'url' => (string)($params['url'] ?? ''),
            'path' => (string)($params['path'] ?? ''),
        ];
        try {
            $d = ($this->deliverables ?? new DeliverableService())->register(
                $projectId,
                \Weline\Agent\Model\AgentDeliverable::REF_SESSION,
                (string)$context->getSession()->getId(),
                $data
            );
        } catch (\Throwable $e) {
            return SkillResult::error('交付物登记失败: ' . $e->getMessage());
        }
        if ($d === null) {
            return SkillResult::error('交付物登记失败：name 不能为空');
        }
        return SkillResult::success([
            'registered' => true,
            'deliverable_id' => (int)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_DELIVERABLE_ID),
            'version' => (string)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_VERSION),
            'status' => (string)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_STATUS),
        ]);
    }

    private function actionDeliverableList(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        if ($projectId <= 0) {
            return SkillResult::error('无法确定项目ID：会话未绑定项目且未传 project_id——先 action=projects 按名称查项目拿 ID（或直接传 project=项目名）');
        }
        $status = trim((string)($params['status'] ?? ''));
        try {
            $list = ($this->deliverables ?? new DeliverableService())->listByProject($projectId, $status, 50);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        return SkillResult::success(['project_id' => $projectId, 'count' => count($list), 'deliverables' => $list]);
    }

    /**
     * deliverable_get：按 ID 取交付物全文（content 上限 60000）。
     * list 只回 2000 字预览，跨会话取回完整产出物走这里。
     */
    private function actionDeliverableGet(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_get 需要 deliverable_id（先用 deliverable_list 查 ID）');
        }
        try {
            $d = ($this->deliverables ?? new DeliverableService())->getById($deliverableId);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        if ($d === null) {
            return SkillResult::error('交付物不存在: #' . $deliverableId);
        }
        // 项目边界校验：会话/流程绑定项目必须与交付物项目一致（显式 project_id 亦可）
        $pid = $this->resolveProjectId($params, $context);
        if ($pid > 0 && (int)$d['project_id'] !== $pid) {
            return SkillResult::error('交付物 #' . $deliverableId . ' 不属于当前项目（project_id=' . $d['project_id'] . '）');
        }
        return SkillResult::success(['deliverable' => $d]);
    }

    /* ================= 项目解析 ================= */

    /**
     * 项目目录查询（projects 动作）：活跃项目名录，支持名称/key/workdir 模糊过滤。
     * 无需会话项目绑定——个人会话（无项目）的 agent 靠它把「长安汉服」这样的人话
     * 解析成 project_id，再驱动 deliverable_list 等需要项目上下文的动作。
     */
    private function actionProjects(array $params): SkillResult
    {
        $query = mb_strtolower(trim((string)($params['query'] ?? '')));
        $out = [];
        try {
            $rows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentProject::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentProject::schema_fields_STATUS, \Weline\Agent\Model\AgentProject::STATUS_ACTIVE)
                ->order(\Weline\Agent\Model\AgentProject::schema_fields_PROJECT_ID, 'ASC')
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[\Weline\Agent\Model\AgentProject::schema_fields_PROJECT_ID] ?? 0);
                $name = (string)($row[\Weline\Agent\Model\AgentProject::schema_fields_NAME] ?? '');
                $key = (string)($row[\Weline\Agent\Model\AgentProject::schema_fields_PROJECT_KEY] ?? '');
                $workdir = (string)($row[\Weline\Agent\Model\AgentProject::schema_fields_WORKDIR] ?? '');
                if ($pid <= 0) {
                    continue;
                }
                if ($query !== '') {
                    $hay = mb_strtolower($name . ' ' . $key . ' ' . $workdir);
                    if (!str_contains($hay, $query)) {
                        continue;
                    }
                }
                $out[] = [
                    'project_id' => $pid,
                    'name' => $name,
                    'project_key' => $key,
                    'workdir' => $workdir,
                ];
            }
        } catch (\Throwable $e) {
            return SkillResult::error('项目查询失败: ' . $e->getMessage());
        }
        return SkillResult::success([
            'count' => count($out),
            'projects' => $out,
            'note' => count($out) > 0
                ? '用 project_id 或 project=名称 调用 deliverable_list 等动作'
                : '无匹配项目——换关键词或缺省 query 列全部',
        ]);
    }

    /** 按名称/key 解析项目ID：精确（name/key）优先，退化为唯一模糊命中；多义/无命中返回 0 */
    private function findProjectIdByName(string $name): int
    {
        try {
            $rows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentProject::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentProject::schema_fields_STATUS, \Weline\Agent\Model\AgentProject::STATUS_ACTIVE)
                ->limit(100)
                ->select()->fetchArray();
            $fuzzy = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int)($row[\Weline\Agent\Model\AgentProject::schema_fields_PROJECT_ID] ?? 0);
                $pname = (string)($row[\Weline\Agent\Model\AgentProject::schema_fields_NAME] ?? '');
                $pkey = (string)($row[\Weline\Agent\Model\AgentProject::schema_fields_PROJECT_KEY] ?? '');
                if ($pid <= 0) {
                    continue;
                }
                if (strcasecmp($pname, $name) === 0 || strcasecmp($pkey, $name) === 0) {
                    return $pid;
                }
                if (mb_strpos($pname, $name) !== false || mb_strpos($pkey, $name) !== false) {
                    $fuzzy[$pid] = true;
                }
            }
            if (count($fuzzy) === 1) {
                return (int)array_key_first($fuzzy);
            }
        } catch (\Throwable) {
        }
        return 0;
    }

    private function resolveProjectId(array $params, SkillContext $context): int
    {
        $pid = (int)($params['project_id'] ?? 0);
        if ($pid > 0) {
            return $pid;
        }
        // project 名称/key 直传自动解析（个人会话无绑定时的主路径——agent 不知 ID 只知名）
        $pname = trim((string)($params['project'] ?? ''));
        if ($pname !== '') {
            $found = $this->findProjectIdByName($pname);
            if ($found > 0) {
                return $found;
            }
        }
        try {
            $pid = (int)$context->getSession()->getData(AgentChatSession::schema_fields_PROJECT_ID);
        } catch (\Throwable) {
            $pid = 0;
        }
        if ($pid > 0) {
            return $pid;
        }
        // 流程画布/节点会话兜底：flow_scope.flow_id → flow.project_id
        try {
            $meta = $context->getSession()->getMetadata();
            $fs = $meta['flow_scope'] ?? [];
            if (is_string($fs)) {
                $decoded = json_decode($fs, true);
                $fs = is_array($decoded) ? $decoded : [];
            }
            $fid = (int)($fs['flow_id'] ?? 0);
            if ($fid > 0) {
                $flow = clone ObjectManager::getInstance(AgentFlow::class);
                $flow->clearData()->load($fid);
                if ($flow->getId()) {
                    return (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID);
                }
            }
        } catch (\Throwable) {
        }
        return 0;
    }
}
