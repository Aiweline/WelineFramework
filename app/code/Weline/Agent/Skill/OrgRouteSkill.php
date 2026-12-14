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
        // BUG-147 瘦身：行为规范（何时 dispatch/escalate、完工三件套、状态流转时机）
        // 由系统提示【组织协作规则】块承载（org.route 在技能集时必注入），schema desc
        // 只保留动作语义索引——双份重复每回合每迭代白烧 wire
        return (string)__('组织协作路由：chart 查看组织位置 / dispatch 向直属下属派单 / escalate 向上级反馈决策 / report 完工汇报 / deliverable_register·deliverable_list·deliverable_get·deliverable_set_status·deliverable_tag 项目交付物登记查询流转打标签 / deliverable_platform_set·deliverable_platform_list·deliverable_publish_gate·deliverable_platform_require 产物平台级发布状态登记与门禁（平台状态唯一写通道；缺平台记录不得置 published） / projects 按名查项目ID / tasks 检查任务工作现场 / flow_list 列项目流程 / flow_merge 合并多个流程（牵头人询问用户，超时按最优解） / flow_split 拆解流程子链独立');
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
                    'enum' => ['chart', 'dispatch', 'escalate', 'report', 'deliverable_register', 'deliverable_list', 'deliverable_get', 'deliverable_set_status', 'deliverable_tag', 'deliverable_platform_set', 'deliverable_platform_list', 'deliverable_publish_gate', 'deliverable_platform_require', 'projects', 'tasks', 'flow_list', 'flow_merge', 'flow_split'],
                    'description' => (string)__('操作类型'),
                ],
                'role_code' => ['type' => 'string', 'description' => (string)__('dispatch 目标角色 code（必须是你的直属下属，chart 可查）')],
                'prompt' => ['type' => 'string', 'description' => (string)__('dispatch 派单内容：任务目标+输入+验收口径')],
                'require_approval' => ['type' => 'boolean', 'description' => (string)__('dispatch 可选：true 时任务停 awaiting_approval 等人工批准后才执行（高风险/不可逆操作用）')],
                'request' => ['type' => 'string', 'description' => (string)__('escalate 上报事项：需要上级决策什么')],
                'reason' => ['type' => 'string', 'description' => (string)__('原因/上下文（可选）')],
                'summary' => ['type' => 'string', 'description' => (string)__('report 完工汇报正文：结论+关键数据+交付物清单（必填）')],
                'next_step' => ['type' => 'string', 'description' => (string)__('report 可选：建议的下一步（如打回开发/转发布/归档）')],
                'context' => ['type' => 'string', 'description' => (string)__('escalate 原始任务上下文摘录（可选）')],
                'name' => ['type' => 'string', 'description' => (string)__('deliverable_register 交付物名称')],
                'type' => ['type' => 'string', 'description' => (string)__('交付物类型：document/code/site/page/report/data/artifact')],
                'content' => ['type' => 'string', 'description' => (string)__('交付物内容/摘要')],
                'url' => ['type' => 'string', 'description' => (string)__('交付物链接')],
                'path' => ['type' => 'string', 'description' => (string)__('交付物文件路径')],
                'status' => ['type' => 'string', 'description' => (string)__('状态值：deliverable_list 筛选用 / deliverable_set_status 目标状态：draft/review/approved/published/archived')],
                'deliverable_id' => ['type' => 'integer', 'description' => (string)__('deliverable_get/deliverable_set_status/deliverable_tag 交付物ID（deliverable_list 返回的 deliverable_id）')],
                'tags' => [
                    'type' => 'array',
                    'description' => (string)__('交付物标签：字符串数组（默认 info）或 [{"label":"已发布:YouTube","severity":"info","values":[{"value":"https://...","kind":"url"}]}]；severity=critical/high/medium/low/info；values 是标签的可配置数组值（最多 8 个）——发布节点必须把社媒公开地址作为标签 values 回填（kind=url），前端可直接点击访问'),
                    'items' => ['type' => 'string'],
                ],
                'tag' => ['type' => 'string', 'description' => (string)__('单个标签快捷写法（与 severity、tag_values 搭配；与 tags 二选一或合并）')],
                'tag_values' => [
                    'type' => 'array',
                    'description' => (string)__('单个标签快捷写法的数组值：字符串数组或 [{"value":"https://...","kind":"url"}]——与 tag 搭配；已发布类标签必须回填公开链接'),
                    'items' => ['type' => 'string'],
                ],
                'severity' => ['type' => 'string', 'enum' => \Weline\Agent\Service\DeliverableTagCodec::SEVERITIES, 'description' => (string)__('标签严重程度：critical 严重/high 高/medium 中/low 低/info 提示（决定标签颜色）')],
                'tags_replace' => ['type' => 'boolean', 'description' => (string)__('deliverable_tag 可选：true=整体替换既有标签（默认合并）')],
                'platform' => ['type' => 'string', 'description' => (string)__('deliverable_platform_set/require 的平台标识：YouTube/TikTok/Facebook/Mastodon/X/Pinterest/Instagram/Bluesky/博客…（大小写自动归一）')],
                'platform_state' => ['type' => 'string', 'enum' => \Weline\Agent\Service\PlatformPublishService::STATES, 'description' => (string)__('deliverable_platform_set 目标状态：pending/publishing/published/submitted/failed/blocked/skipped。硬约束：published/submitted 必带 url 或 receipt_id；failed 必带 reason；blocked 必带 reason+user_step；published 是终态不可回退。这是平台状态的唯一写通道，平台标签由服务端自动派生，禁止手写终态标签')],
                'receipt_id' => ['type' => 'string', 'description' => (string)__('平台回执 ID（无公开链接时的证据，如作品ID）')],
                'user_step' => ['type' => 'string', 'description' => (string)__('blocked 时用户需做的一步（如「在 X App 里手动发布」）')],
                'platforms' => ['type' => 'array', 'description' => (string)__('deliverable_platform_require：本次发布要求覆盖的平台清单（如 ["YouTube","TikTok","Instagram"]）。登记后，产物置 published 前每个平台必须落到 published/submitted，否则服务端门禁拒绝'), 'items' => ['type' => 'string']],
                'project_id' => ['type' => 'integer', 'description' => (string)__('项目ID（可选，缺省用会话/流程绑定项目；不知道ID时先 action=projects 按名查）')],
                'project' => ['type' => 'string', 'description' => (string)__('项目名称/项目key（可选，自动解析为 project_id——不知道数字ID时直接传名字）')],
                'query' => ['type' => 'string', 'description' => (string)__('projects 动作：按名称/key/workdir 模糊过滤（可选，缺省列全部活跃项目）')],
                'limit' => ['type' => 'integer', 'description' => (string)__('tasks 动作：返回条数上限（1-50，缺省 20）')],
                'flow_ids' => ['type' => 'array', 'description' => (string)__('flow_merge：要合并的流程ID数组（顺序=串联顺序，至少2个；先 flow_list 发现）'), 'items' => ['type' => 'integer']],
                'flow_id' => ['type' => 'integer', 'description' => (string)__('flow_split：要拆解的源流程ID')],
                'node_keys' => ['type' => 'array', 'description' => (string)__('flow_split：摘出独立成子流程的节点 node_key 数组（flow_list 详情可见）'), 'items' => ['type' => 'string']],
                'lead_role_id' => ['type' => 'integer', 'description' => (string)__('flow_merge/flow_split 可选：用户已明确指定牵头人角色ID时直传（免询问）；缺省发限时询问卡让用户点选，超时5分钟按最优解')],
                'flow_name' => ['type' => 'string', 'description' => (string)__('flow_merge/flow_split 可选：新流程命名')],
                'schedule_cron' => ['type' => 'string', 'description' => (string)__('flow_split 可选：子流程定时 cron（用户明确要定时才传；合并流程一律不继承定时）')],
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

        // 流程节点硬墙（2026-11-28 run#77 立法）：流程节点执行者的组织性动作
        // （dispatch/escalate/report）一律禁止——节点协作由流程边驱动，交接经
        // 【交接背景】块与最终验收完成。prompt 提示被模型钻字面漏洞（禁 dispatch/
        // escalate 但调 report，触发上级汇报链同步阻塞——165k tokens prompt 烧
        // never-stuck 480s 超时、节点卡死 15 分钟），组织纪律必须代码级执行。
        // chart/deliverable/projects/tasks 等只读/登记动作不受影响。
        if (in_array($action, ['dispatch', 'escalate', 'report'], true)
            && is_array($context->getExtra('flow_node'))) {
            return SkillResult::error(
                '流程节点仅禁止组织调度动作（dispatch/escalate/report）——本次调用的 ' . $action . ' 被拦截：'
                . '你是流程节点执行者，不是组织调度者，协作与交接通过流程上下游完成'
                . '（把结论写进你的回复正文与【交接背景】块，下游节点与验收节点会接管）。'
                . '注意：deliverable_register/deliverable_list/deliverable_get/deliverable_set_status/deliverable_tag/'
                . 'chart/tasks/projects 等登记、打标签与只读动作完全可用，不要误判为 org.route 整体不可用。'
            );
        }

        return match ($action) {
            'chart' => $this->actionChart($hierarchy, $roleId, $role),
            'dispatch' => $this->actionDispatch($params, $context, $hierarchy, $roleId, $role),
            'escalate' => $this->actionEscalate($params, $context, $hierarchy, $roleId, $role),
            'report' => $this->actionReport($params, $context, $hierarchy, $roleId, $role),
            'deliverable_register' => $this->actionDeliverableRegister($params, $context),
            'deliverable_list' => $this->actionDeliverableList($params, $context),
            'deliverable_get' => $this->actionDeliverableGet($params, $context),
            'deliverable_set_status' => $this->actionDeliverableSetStatus($params, $context),
            'deliverable_tag' => $this->actionDeliverableTag($params, $context),
            'deliverable_platform_set' => $this->actionDeliverablePlatformSet($params, $context),
            'deliverable_platform_list' => $this->actionDeliverablePlatformList($params, $context),
            'deliverable_publish_gate' => $this->actionDeliverablePublishGate($params, $context),
            'deliverable_platform_require' => $this->actionDeliverablePlatformRequire($params, $context),
            'projects' => $this->actionProjects($params),
            'tasks' => $this->actionTasks($params, $context),
            'flow_list' => $this->actionFlowList($params, $context),
            'flow_merge' => $this->actionFlowMerge($params, $context),
            'flow_split' => $this->actionFlowSplit($params, $context),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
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

    /* ================= report（完工汇报 → 直属上级） ================= */

    /**
     * report：完工汇报。与 escalate（需上级决策）语义区分——report 是完工知会：
     * 执行岗完成任务后把结论+交付物清单+下一步建议同步给直属上级，由上级续走流水线
     * （打回/转下一工序/归档）。机制复用同步派单通道，prompt 框架不同。
     */
    private function actionReport(array $params, SkillContext $context, RoleHierarchyService $hierarchy, int $roleId, $role): SkillResult
    {
        $summary = trim((string)($params['summary'] ?? ''));
        if ($summary === '') {
            return SkillResult::error('report 需要 summary（完工汇报正文：结论+关键数据+交付物清单）');
        }
        $parent = $hierarchy->parentOf($roleId);
        if ($parent === null) {
            return SkillResult::error('你已是组织顶层，没有上级可汇报；顶层完工直接向用户汇报结论即可，无需 report');
        }
        $parentCode = (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $parentName = (string)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
        $selfCode = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $selfName = (string)$role->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);

        $nextStep = trim((string)($params['next_step'] ?? ''));
        $body = "【完工汇报】来自下级「{$selfName}({$selfCode})」\n"
            . "汇报正文：{$summary}\n"
            . ($nextStep !== '' ? "下一步建议：{$nextStep}\n" : '')
            . "请你（上级）按流水线续走：①验收结论并决策下一步（dispatch 给辖下合适角色，如打回开发/转测试/转发布）；②若结论不达标，派回原角色返工并说明差距；③无后续动作则归档知悉。完工汇报不需要你逐级再上转，除非涉及需更高级决策的事项（那时用 escalate）。";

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
            return SkillResult::error('report 失败: ' . $e->getMessage());
        }
        if (empty($res['success'])) {
            return SkillResult::error('report 失败: ' . (string)($res['error'] ?? 'unknown'));
        }
        return SkillResult::success([
            'reported' => true,
            'task_id' => (int)($res['task_id'] ?? 0),
            'status' => (string)($res['status'] ?? ''),
            'to' => ['role_id' => (int)$parent->getData(\Weline\Agent\Model\AgentRole::schema_fields_ROLE_ID), 'code' => $parentCode, 'name' => $parentName],
            'note' => '完工汇报已同步给直属上级（task_id 留痕）；对用户/派单方回复时转述汇报去向即可',
        ]);
    }

    /* ================= deliverable ================= */

    private function actionDeliverableRegister(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        if ($projectId <= 0) {
            return SkillResult::error('无法确定项目ID：会话未绑定项目且未传 project_id——先 action=projects 按名称查项目拿 ID（或直接传 project=项目名）');
        }
        // 角色归因：哪个角色登记的产出物——后台列表/产出页签可见归属，
        // 溯源「谁产出了什么」（2026-11-26 用户投诉：测试工程师产物无归属无法追踪）
        $roleName = (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME);
        $roleCode = (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE);
        $data = [
            'name' => (string)($params['name'] ?? ''),
            'type' => (string)($params['type'] ?? ''),
            'content' => (string)($params['content'] ?? ''),
            'url' => (string)($params['url'] ?? ''),
            'path' => (string)($params['path'] ?? ''),
            'tags' => $this->tagsFromParams($params),
            'origin_type' => 'role',
            'origin_label' => $roleName . '(' . $roleCode . ')',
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
        $result = [
            'registered' => true,
            'deliverable_id' => (int)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_DELIVERABLE_ID),
            'version' => (string)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_VERSION),
            'status' => (string)$d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_STATUS),
            'tags' => \Weline\Agent\Service\DeliverableTagCodec::decode(
                $d->getData(\Weline\Agent\Model\AgentDeliverable::schema_fields_TAGS)
            ),
        ];
        // 同名异源重复提示（2026-11-26 PM 验收）：版本去重键 ref_type+ref_id+name 管得住
        // 同源升版，管不住跨会话/跨角色重复登记（实证 #73/#74/#76 三份同质报告）。
        // 不阻断（合法同名独立产出存在），回执提示让组织自我纠偏。
        try {
            $ownId = $result['deliverable_id'];
            $siblings = ($this->deliverables ?? new DeliverableService())->findByName($projectId, (string)$data['name']);
            $others = array_values(array_filter($siblings, fn ($s) => (int)($s['deliverable_id'] ?? 0) !== $ownId));
            if ($others !== []) {
                $refs = implode('、', array_map(fn ($s) => '#' . (int)$s['deliverable_id'], array_slice($others, 0, 5)));
                $result['duplicate_notice'] = '项目内已存在同名交付物 ' . $refs
                    . '——若非同一产物请改名区分；若是对同一产物的更新，后续登记请说明继承关系，避免台账重复';
                $result['duplicate_ids'] = array_map(fn ($s) => (int)$s['deliverable_id'], $others);
            }
        } catch (\Throwable) {
        }
        return SkillResult::success($result);
    }

    private function actionDeliverableList(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        if ($projectId <= 0) {
            return SkillResult::error('无法确定项目ID：会话未绑定项目且未传 project_id——先 action=projects 按名称查项目拿 ID（或直接传 project=项目名）');
        }
        $status = trim((string)($params['status'] ?? ''));
        try {
            $list = ($this->deliverables ?? new DeliverableService())->listByProject($projectId, $status, 50, '', 0, false);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        // BUG-170（2026-11-30 R82）：BUG-119 的 400 字预览×50 条仍 avg 22KB/峰值 61KB
        // 进回合（高频巡逻空转放大 55 倍烧费）——预览识别价值在 LLM 消费链上趋零
        // （模型按 ID+name 决策，需要正文自然走 deliverable_get）。根治：list 纯导航
        // 契约——content 整体剥除、UI 会话标记/session_title 等渲染专用字段剥除，
        // content_len 保留供「哪条值得 get」决策。
        $navKeys = ['deliverable_id', 'type', 'status', 'version', 'content_len', 'tags', 'updated_time', 'origin_type', 'origin_label'];
        $nav = [];
        foreach ($list as $row) {
            $navRow = [];
            foreach ($navKeys as $k) {
                $navRow[$k] = $row[$k] ?? null;
            }
            $navRow['name'] = mb_substr((string)($row['name'] ?? ''), 0, 48);
            $navRow['ref'] = trim((string)($row['ref_type'] ?? '') . ':' . (string)($row['ref_id'] ?? ''), ':');
            $nav[] = $navRow;
        }
        return SkillResult::success([
            'project_id' => $projectId,
            'count' => count($nav),
            'deliverables' => $nav,
            'note' => '列表为纯导航形态（无正文）——读取交付物内容用 deliverable_get deliverable_id=N（content_len 指示正文长度，0/短文可直接跳过）',
        ]);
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
            return SkillResult::error('交付物 #' . $deliverableId . ' 归属项目 project_id=' . $d['project_id'] . '，与当前会话项目 project_id=' . $pid . ' 不一致。确需跨项目访问请在参数中显式传 project/project_id 指定归属项目');
        }
        return SkillResult::success(['deliverable' => $d]);
    }

    /* ================= 项目解析 ================= */

    /**
     * 项目目录查询（projects 动作）：活跃项目名录，支持名称/key/workdir 模糊过滤。
     * 无需会话项目绑定——个人会话（无项目）的 agent 靠它把「长安汉服」这样的人话
     * 解析成 project_id，再驱动 deliverable_list 等需要项目上下文的动作。
     */
    /* ================= tasks 工作现场检查 ================= */

    /**
     * tasks：任务现场检查（REQ-088 日志挖矿——2026-11-26 巡逻角色自认「我无直接节点轨迹工具」，
     * 被迫逐项目 deliverable_list 近似推理，空转十余次工具调用还答非所问）。
     * 与 deliverable_list 的硬差异：项目未绑定时跨项目扫描是合法主路径（巡逻会话天然无项目），
     * 不报错逼角色逐项目遍历。卡死判定：running 超 30 分钟 / queued 超 10 分钟未消费。
     */
    private function actionTasks(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        $status = trim((string)($params['status'] ?? ''));
        $limit = max(1, min(50, (int)($params['limit'] ?? 20)));
        try {
            $rows = $this->fetchRecentTasks($projectId > 0 ? $projectId : null, $status, $limit);
        } catch (\Throwable $e) {
            return SkillResult::error('任务查询失败: ' . $e->getMessage());
        }
        $now = time();
        $tasks = [];
        $stuckCount = 0;
        foreach ($rows as $row) {
            $tid = (int)($row['task_id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            $st = (string)($row['status'] ?? '');
            $created = (int)($row['created_time'] ?? 0);
            $started = (int)($row['started_time'] ?? 0);
            $finished = (int)($row['finished_time'] ?? 0);
            $stuck = '';
            if ($st === \Weline\Agent\Model\AgentTask::STATUS_RUNNING && $started > 0 && ($now - $started) > 1800) {
                $stuck = 'running_over_30min';
            } elseif ($st === \Weline\Agent\Model\AgentTask::STATUS_QUEUED && $created > 0 && ($now - $created) > 600) {
                $stuck = 'queued_over_10min';
            }
            if ($stuck !== '') {
                $stuckCount++;
            }
            $refTs = $finished > 0 ? $finished : ($started > 0 ? $started : $created);
            $tasks[] = [
                'task_id' => $tid,
                'project_id' => (int)($row['project_id'] ?? 0),
                'status' => $st,
                'assignee_role_id' => (int)($row['assignee_role_id'] ?? 0),
                'age_s' => $refTs > 0 ? max(0, $now - $refTs) : 0,
                'stuck' => $stuck,
                'prompt' => mb_substr((string)($row['prompt'] ?? ''), 0, 60),
            ];
        }
        return SkillResult::success([
            'scope' => $projectId > 0 ? 'project' : 'cross_project',
            'project_id' => $projectId,
            'count' => count($tasks),
            'stuck_count' => $stuckCount,
            'tasks' => $tasks,
            'note' => $stuckCount > 0
                ? '有 ' . $stuckCount . ' 个疑似卡死任务（stuck 非空）——可 dispatch 复查或 escalate 上报'
                : '无卡死迹象；stuck 判定口径：running>30min / queued>10min',
        ]);
    }

    /** 任务查询（子类可覆盖以便测试）：projectId null=跨项目；按创建时间倒序取近 limit 条 */
    protected function fetchRecentTasks(?int $projectId, string $status, int $limit): array
    {
        $q = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentTask::class))
            ->reset()->clearQuery();
        if ($projectId !== null && $projectId > 0) {
            $q->where(\Weline\Agent\Model\AgentTask::schema_fields_PROJECT_ID, $projectId);
        }
        if ($status !== '') {
            $q->where(\Weline\Agent\Model\AgentTask::schema_fields_STATUS, $status);
        }
        $rows = $q->order(\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID, 'DESC')
            ->limit($limit)
            ->select()->fetchArray();
        return is_array($rows) ? $rows : [];
    }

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

    /**
     * deliverable_set_status：交付物状态机流转（draft/review/approved/published/archived）。
     * 2026-11-26 组织运转涌现需求：星阑团队完工后交付物堆在 draft 无法归档，
     * PM/交付岗连撞「状态变更动作不存在」——状态机写死在 draft 等于没有生命周期。
     */
    private function actionDeliverableSetStatus(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        $status = trim((string)($params['status'] ?? ''));
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_set_status 需要 deliverable_id');
        }
        if ($status === '') {
            return SkillResult::error('deliverable_set_status 需要 status（draft/review/approved/published/archived）');
        }
        if (!in_array($status, \Weline\Agent\Service\DeliverableService::statuses(), true)) {
            return SkillResult::error('非法状态: ' . $status . '（可选 draft/review/approved/published/archived）');
        }
        try {
            $svc = $this->deliverables ?? new DeliverableService();
            $d = $svc->getById($deliverableId);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        if ($d === null) {
            return SkillResult::error('交付物不存在: #' . $deliverableId);
        }
        // 项目边界校验（与 deliverable_get 同口径）
        $pid = $this->resolveProjectId($params, $context);
        if ($pid > 0 && (int)$d['project_id'] !== $pid) {
            return SkillResult::error('交付物 #' . $deliverableId . ' 归属项目 project_id=' . $d['project_id'] . '，与当前会话项目 project_id=' . $pid . ' 不一致。确需跨项目访问请在参数中显式传 project/project_id 指定归属项目');
        }
        try {
            $ok = $svc->setStatus($deliverableId, $status);
        } catch (\Throwable $e) {
            return SkillResult::error('状态变更失败: ' . $e->getMessage());
        }
        if (!$ok) {
            return SkillResult::error('状态变更失败');
        }
        $after = $svc->getById($deliverableId);
        return SkillResult::success([
            'deliverable_id' => $deliverableId,
            'status' => $status,
            'previous_status' => (string)$d['status'],
            'tags' => $after['tags'] ?? [],
            'note' => $status === \Weline\Agent\Model\AgentDeliverable::STATUS_PUBLISHED
                ? '状态已置为 published，并已自动补「已发布」标签（发布节点仍应显式调用 deliverable_tag 补平台/失败标签）'
                : '状态已更新',
        ]);
    }

    /**
     * deliverable_tag：给交付物补标签（发布/验收节点）。
     * 默认合并；tags_replace=true 整体替换。严重程度决定前端颜色。
     */
    private function actionDeliverableTag(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_tag 需要 deliverable_id（先用 deliverable_list 查 ID）');
        }
        $tags = $this->tagsFromParams($params);
        if ($tags === []) {
            return SkillResult::error('deliverable_tag 需要 tags（数组）或 tag（单个标签），可带 severity=critical/high/medium/low/info 与 tag_values（数组值，发布链接必须回填）');
        }
        try {
            $svc = $this->deliverables ?? new DeliverableService();
            $d = $svc->getById($deliverableId);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        if ($d === null) {
            return SkillResult::error('交付物不存在: #' . $deliverableId);
        }
        $pid = $this->resolveProjectId($params, $context);
        if ($pid > 0 && (int)$d['project_id'] !== $pid) {
            return SkillResult::error('交付物 #' . $deliverableId . ' 归属项目 project_id=' . $d['project_id'] . '，与当前会话项目 project_id=' . $pid . ' 不一致。确需跨项目访问请在参数中显式传 project/project_id 指定归属项目');
        }
        try {
            $merged = $svc->addTags($deliverableId, $tags, !empty($params['tags_replace']));
        } catch (\Throwable $e) {
            return SkillResult::error('标签写入失败: ' . $e->getMessage());
        }
        if ($merged === null) {
            return SkillResult::error('标签写入失败：交付物不存在或保存失败');
        }
        return SkillResult::success([
            'deliverable_id' => $deliverableId,
            'tags' => $merged,
            'note' => '标签已保存；严重程度 critical/high/medium/low/info 对应红/橙/黄/蓝/灰，前端按 severity 着色；values 数组值（含发布链接）随标签展示，可直接点击',
        ]);
    }

    /* ================= deliverable 平台级发布状态（2026-12-10） ================= */

    /**
     * deliverable_platform_set：登记单个平台的发布状态（唯一写通道）。
     * 服务端校验状态↔证据并派生展示标签；产物 publish_platforms 非空时，
     * 置 published 必须所有平台达成（deliverable_publish_gate）。
     */
    private function actionDeliverablePlatformSet(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_platform_set 需要 deliverable_id');
        }
        $platform = trim((string)($params['platform'] ?? ''));
        if ($platform === '') {
            return SkillResult::error('deliverable_platform_set 需要 platform（如 YouTube/Instagram/X）');
        }
        $state = mb_strtolower(trim((string)($params['platform_state'] ?? '')));
        if ($state === '') {
            return SkillResult::error('deliverable_platform_set 需要 platform_state（' . implode('/', \Weline\Agent\Service\PlatformPublishService::STATES) . '）');
        }
        $boundary = $this->checkDeliverableBoundary($deliverableId, $params, $context);
        if ($boundary !== null) {
            return $boundary;
        }
        try {
            $res = ObjectManager::getInstance(\Weline\Agent\Service\PlatformPublishService::class)->setState(
                $deliverableId,
                $platform,
                $state,
                [
                    'url' => (string)($params['url'] ?? ''),
                    'receipt_id' => (string)($params['receipt_id'] ?? ''),
                    'reason' => (string)($params['reason'] ?? ''),
                    'user_step' => (string)($params['user_step'] ?? ''),
                    'updated_by' => (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                ]
            );
        } catch (\InvalidArgumentException $e) {
            return SkillResult::error($e->getMessage());
        } catch (\Throwable $e) {
            return SkillResult::error('平台状态写入失败: ' . $e->getMessage());
        }
        return SkillResult::success($res + [
            'note' => '平台状态已登记，展示标签由服务端派生。全部目标平台达成（已公开/已提交审核）后才能把产物置 published',
        ]);
    }

    /** deliverable_platform_list：列产物的平台发布矩阵 + 当前门禁判定 */
    private function actionDeliverablePlatformList(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_platform_list 需要 deliverable_id');
        }
        $boundary = $this->checkDeliverableBoundary($deliverableId, $params, $context);
        if ($boundary !== null) {
            return $boundary;
        }
        try {
            $svc = ObjectManager::getInstance(\Weline\Agent\Service\PlatformPublishService::class);
            return SkillResult::success([
                'deliverable_id' => $deliverableId,
                'platforms' => $svc->listFor($deliverableId),
                'gate' => $svc->gate($deliverableId),
            ]);
        } catch (\Throwable $e) {
            return SkillResult::error('平台记录查询失败: ' . $e->getMessage());
        }
    }

    /** deliverable_publish_gate：产物发布门禁判定（pass/missing/summary） */
    private function actionDeliverablePublishGate(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_publish_gate 需要 deliverable_id');
        }
        $boundary = $this->checkDeliverableBoundary($deliverableId, $params, $context);
        if ($boundary !== null) {
            return $boundary;
        }
        try {
            return SkillResult::success(
                ObjectManager::getInstance(\Weline\Agent\Service\PlatformPublishService::class)->gate($deliverableId)
            );
        } catch (\Throwable $e) {
            return SkillResult::error('门禁判定失败: ' . $e->getMessage());
        }
    }

    /** deliverable_platform_require：登记本次发布要求覆盖的平台清单 */
    private function actionDeliverablePlatformRequire(array $params, SkillContext $context): SkillResult
    {
        $deliverableId = (int)($params['deliverable_id'] ?? 0);
        if ($deliverableId <= 0) {
            return SkillResult::error('deliverable_platform_require 需要 deliverable_id');
        }
        $boundary = $this->checkDeliverableBoundary($deliverableId, $params, $context);
        if ($boundary !== null) {
            return $boundary;
        }
        $platforms = $params['platforms'] ?? [];
        if (!is_array($platforms) || $platforms === []) {
            $single = trim((string)($params['platform'] ?? ''));
            $platforms = $single !== '' ? [$single] : [];
        }
        if ($platforms === []) {
            return SkillResult::error('deliverable_platform_require 需要 platforms（平台名数组，如 ["YouTube","Instagram"]）');
        }
        try {
            $list = ObjectManager::getInstance(\Weline\Agent\Service\PlatformPublishService::class)
                ->requirePlatforms($deliverableId, $platforms);
        } catch (\InvalidArgumentException $e) {
            return SkillResult::error($e->getMessage());
        } catch (\Throwable $e) {
            return SkillResult::error('平台清单写入失败: ' . $e->getMessage());
        }
        return SkillResult::success([
            'deliverable_id' => $deliverableId,
            'required_platforms' => $list,
            'note' => '已登记本次发布要求覆盖的平台；逐平台用 deliverable_platform_set 登记状态，全部达成后产物才能置 published',
        ]);
    }

    /**
     * 产物项目边界校验（deliverable_get 同口径）。
     * @return SkillResult|null null=通过；否则错误结果
     */
    private function checkDeliverableBoundary(int $deliverableId, array $params, SkillContext $context): ?SkillResult
    {
        try {
            $d = ($this->deliverables ?? new DeliverableService())->getById($deliverableId);
        } catch (\Throwable $e) {
            return SkillResult::error('交付物查询失败: ' . $e->getMessage());
        }
        if ($d === null) {
            return SkillResult::error('交付物不存在: #' . $deliverableId);
        }
        $pid = $this->resolveProjectId($params, $context);
        if ($pid > 0 && (int)$d['project_id'] !== $pid) {
            return SkillResult::error('交付物 #' . $deliverableId . ' 归属项目 project_id=' . $d['project_id'] . '，与当前会话项目 project_id=' . $pid . ' 不一致。确需跨项目访问请在参数中显式传 project/project_id 指定归属项目');
        }
        return null;
    }

    /**
     * 统一解析标签参数：tags（数组/JSON 字符串）+ tag + severity + tag_values。
     * @return list<array{label:string,severity:string,values:list<array{value:string,kind:string}>}>
     */
    private function tagsFromParams(array $params): array    {
        $codec = \Weline\Agent\Service\DeliverableTagCodec::class;
        $tags = $codec::normalize($params['tags'] ?? null);
        $single = trim((string)($params['tag'] ?? ''));
        if ($single !== '') {
            $severity = mb_strtolower(trim((string)($params['severity'] ?? '')));
            $entry = [
                'label' => $single,
                'severity' => $severity !== '' ? $severity : $codec::DEFAULT_SEVERITY,
            ];
            $values = $params['tag_values'] ?? $params['values'] ?? null;
            if ($values !== null) {
                $entry['values'] = $values;
            }
            $tags = $codec::merge($tags, [$entry]);
        }
        return $tags;
    }

    /* ================= flow_list / flow_merge / flow_split（R274） ================= */

    /** 列项目流程（含节点角色明细，供合并/拆解前发现） */
    private function actionFlowList(array $params, SkillContext $context): SkillResult
    {
        $projectId = $this->resolveProjectId($params, $context);
        try {
            $q = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlow::class))
                ->reset()->clearQuery()
                ->order(\Weline\Agent\Model\AgentFlow::schema_fields_FLOW_ID, 'DESC')
                ->limit(50);
            if ($projectId > 0) {
                $q->where(\Weline\Agent\Model\AgentFlow::schema_fields_PROJECT_ID, $projectId);
            }
            $rows = $q->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('流程查询失败: ' . $e->getMessage());
        }
        $flows = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $graph = json_decode((string)($row[\Weline\Agent\Model\AgentFlow::schema_fields_GRAPH_JSON] ?? ''), true);
            $nodes = [];
            foreach ((array)($graph['nodes'] ?? []) as $n) {
                if (!is_array($n)) {
                    continue;
                }
                $nodes[] = [
                    'node_key' => (string)($n['node_key'] ?? ''),
                    'role_id' => (int)($n['role_id'] ?? 0),
                    'label' => mb_substr((string)($n['label'] ?? ''), 0, 30),
                ];
            }
            $flows[] = [
                'flow_id' => (int)$row[\Weline\Agent\Model\AgentFlow::schema_fields_FLOW_ID],
                'name' => (string)$row[\Weline\Agent\Model\AgentFlow::schema_fields_NAME],
                'status' => (string)$row[\Weline\Agent\Model\AgentFlow::schema_fields_STATUS],
                'project_id' => (int)$row[\Weline\Agent\Model\AgentFlow::schema_fields_PROJECT_ID],
                'lead_role_id' => (int)($row[\Weline\Agent\Model\AgentFlow::schema_fields_LEAD_ROLE_ID] ?? 0),
                'node_count' => count($nodes),
                'nodes' => $nodes,
            ];
        }
        return SkillResult::success([
            'count' => count($flows),
            'flows' => $flows,
            'note' => '合并流程用 flow_merge flow_ids=[id,...]（至少2个，顺序=串联顺序）；拆解用 flow_split flow_id+node_keys。'
                . '合并后源流程自动停用、绑定源流程的定时任务一并拆除；重叠角色自动合并为单一节点（只需提示用户）。',
        ]);
    }

    /**
     * flow_merge：合并多个流程。
     * 用户已在对话中明确牵头人（lead_role_id 直传）→ 立即执行；
     * 否则发限时询问卡（5分钟）让用户点选，超时按最优解（重叠角色优先）。
     */
    private function actionFlowMerge(array $params, SkillContext $context): SkillResult
    {
        $flowIds = array_values(array_filter(array_map('intval', (array)($params['flow_ids'] ?? []))));
        if (count($flowIds) < 2) {
            return SkillResult::error('flow_merge 需要 flow_ids 数组（至少 2 个流程ID，先 flow_list 发现）');
        }
        $svc = ObjectManager::getInstance(\Weline\Agent\Service\FlowMergeService::class);
        [$ok, $flowsOrErr] = $svc->loadFlows($flowIds);
        if (!$ok) {
            return SkillResult::error((string)$flowsOrErr);
        }
        $flows = $flowsOrErr;
        $analysis = $svc->analyzeOverlap($flows);
        $name = trim((string)($params['flow_name'] ?? ''));
        $leadRoleId = (int)($params['lead_role_id'] ?? 0);

        if ($leadRoleId > 0) {
            $result = $svc->merge($flowIds, $leadRoleId, $name);
            return $this->mergeResultToSkillResult($result, '用户已指定牵头人，直接执行');
        }

        // 发限时询问卡：牵头人候选（重叠角色优先推荐）
        $sessionId = (int)$context->getSession()->getId();
        if ($sessionId <= 0) {
            // 无会话可问——按最优解直接执行
            $result = $svc->merge($flowIds, 0, $name);
            return $this->mergeResultToSkillResult($result, '无会话上下文无法询问，已按最优解执行');
        }
        $options = [];
        foreach ((array)$analysis['candidates'] as $c) {
            $options[] = [
                'value' => (string)(int)$c['role_id'],
                'label' => (string)$c['name'] . '（#' . (int)$c['role_id'] . '）',
                'description' => (string)$c['reason'],
                'recommended' => !empty($c['recommended']),
            ];
        }
        if ($options === []) {
            $result = $svc->merge($flowIds, 0, $name);
            return $this->mergeResultToSkillResult($result, '无有效牵头人候选，已按最优解执行');
        }
        $flowNames = implode('、', array_map(static fn($f) => '「' . $f['name'] . '」#' . $f['flow_id'], $flows));
        $overlapNote = '';
        if (($analysis['overlap_roles'] ?? []) !== []) {
            $names = implode('、', array_map(static fn($r) => (string)$r['name'], $analysis['overlap_roles']));
            $overlapNote = '检测到角色重叠：' . $names . ' 在多个流程中都出现——合并后重叠角色自动合并为单一节点（无需你处理）。';
        }
        $optimal = $svc->optimalLeadRoleId($flows, $analysis);
        $questions = [[
            'key' => 'lead_role',
            'question' => '合并流程 ' . $flowNames . ' ——合并后由哪个角色牵头领导？' . $overlapNote,
            'options' => $options,
            'allow_custom' => true,
        ]];
        [$asked, $payload] = ObjectManager::getInstance(\Weline\Agent\Service\ChoiceQuestionService::class)->ask(
            $sessionId,
            $questions,
            [
                'asker' => [
                    'role_code' => (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                    'role_name' => (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME),
                ],
                'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
                'operation' => [
                    'type' => 'flow_merge',
                    'params' => ['flow_ids' => $flowIds, 'name' => $name],
                    'fallback_answers' => ['lead_role' => $optimal],
                    'fallback_display' => '牵头人=候选最优解角色#' . $optimal,
                ],
            ]
        );
        if (!$asked) {
            return SkillResult::error('询问卡发送失败: ' . (string)$payload);
        }
        return SkillResult::success([
            'pending_user_choice' => true,
            'question_id' => (string)$payload['question_id'],
            'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
            'overlap_roles' => $analysis['overlap_roles'],
            'candidates' => $analysis['candidates'],
            'note' => '已向用户发出牵头人限时询问（5分钟）。用户点选后服务端直接执行合并；超时未答按最优解（角色#' . $optimal . '）自动执行。'
                . '合并执行后：源流程停用、[已合并] 前缀标注、源流程定时任务全部拆除、重叠角色合并为单一节点。请如实转达用户：等待选择，不用你代答。',
        ]);
    }

    /** flow_split：拆解子流程独立（询问牵头人+是否定时） */
    private function actionFlowSplit(array $params, SkillContext $context): SkillResult
    {
        $flowId = (int)($params['flow_id'] ?? 0);
        $nodeKeys = array_values(array_filter(array_map('strval', (array)($params['node_keys'] ?? []))));
        if ($flowId <= 0 || $nodeKeys === []) {
            return SkillResult::error('flow_split 需要 flow_id 与 node_keys 数组（先 flow_list 查节点）');
        }
        $svc = ObjectManager::getInstance(\Weline\Agent\Service\FlowMergeService::class);
        $flow = ObjectManager::getInstance(\Weline\Agent\Service\FlowCanvasService::class)->loadFlow($flowId);
        if ($flow === null) {
            return SkillResult::error('流程不存在: #' . $flowId);
        }
        $leadRoleId = (int)($params['lead_role_id'] ?? 0);
        $cron = trim((string)($params['schedule_cron'] ?? ''));
        $name = trim((string)($params['flow_name'] ?? ''));

        if ($leadRoleId > 0) {
            $result = $svc->split($flowId, $nodeKeys, ['lead_role_id' => $leadRoleId, 'schedule_cron' => $cron, 'name' => $name]);
            return $this->splitResultToSkillResult($result, '用户已指定牵头人，直接执行');
        }

        // 询问卡：牵头人（候选=摘出节点涉及角色）+ 是否定时
        $sessionId = (int)$context->getSession()->getId();
        if ($sessionId <= 0) {
            $result = $svc->split($flowId, $nodeKeys, ['name' => $name]);
            return $this->splitResultToSkillResult($result, '无会话上下文无法询问，按最优解执行（首节点角色牵头、不设定时）');
        }
        $catalog = [];
        $options = [];
        foreach ((array)$flow['graph']['nodes'] as $n) {
            if (!in_array((string)$n['node_key'], $nodeKeys, true)) {
                continue;
            }
            $rid = (int)($n['role_id'] ?? 0);
            if ($rid > 0 && !isset($catalog[$rid])) {
                $catalog[$rid] = true;
                try {
                    $r = ObjectManager::getInstance(\Weline\Agent\Model\AgentRole::class);
                    $r->clearData()->load($rid)->fetch();
                    $rname = $r->getId() ? (string)$r->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME) : ('角色#' . $rid);
                } catch (\Throwable) {
                    $rname = '角色#' . $rid;
                }
                $options[] = [
                    'value' => (string)$rid,
                    'label' => $rname . '（#' . $rid . '）',
                    'description' => '摘出子链中的节点角色',
                ];
            }
        }
        $optimal = $options !== [] ? (int)$options[0]['value'] : 0;
        $questions = [
            [
                'key' => 'lead_role',
                'question' => '拆解流程「' . $flow['name'] . '」的节点 ' . implode('、', $nodeKeys) . ' 独立成子流程——由哪个角色牵头？',
                'options' => $options,
                'allow_custom' => true,
            ],
            [
                'key' => 'schedule_cron',
                'question' => '子流程要不要定时自动跑？要就填 cron 表达式（如 "0 9 * * *" 每天9点），不要就选「不定时」',
                'options' => [['value' => '', 'label' => '不定时（手动触发）', 'recommended' => true]],
                'allow_custom' => true,
                'required' => false,
            ],
        ];
        [$asked, $payload] = ObjectManager::getInstance(\Weline\Agent\Service\ChoiceQuestionService::class)->ask(
            $sessionId,
            $questions,
            [
                'asker' => [
                    'role_code' => (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_CODE),
                    'role_name' => (string)$context->getRole()->getData(\Weline\Agent\Model\AgentRole::schema_fields_NAME),
                ],
                'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
                'operation' => [
                    'type' => 'flow_split',
                    'params' => ['flow_id' => $flowId, 'node_keys' => $nodeKeys],
                    'fallback_answers' => ['lead_role' => $optimal, 'schedule_cron' => ''],
                    'fallback_display' => '牵头人=子链首角色#' . $optimal . '、不设定时',
                ],
            ]
        );
        if (!$asked) {
            return SkillResult::error('询问卡发送失败: ' . (string)$payload);
        }
        return SkillResult::success([
            'pending_user_choice' => true,
            'question_id' => (string)$payload['question_id'],
            'timeout_seconds' => \Weline\Agent\Service\FlowMergeService::TIMEOUT_SECONDS,
            'note' => '已向用户发出拆解询问（牵头人+是否定时，限时5分钟）。用户点选或超时后服务端直接执行：摘出节点独立成新流程，源流程摘除这些节点重连剩余链。请如实转达用户：等待选择，不用你代答。',
        ]);
    }

    private function mergeResultToSkillResult(array $result, string $note): SkillResult
    {
        if (empty($result['success'])) {
            return SkillResult::error('合并失败: ' . (string)($result['error'] ?? '未知错误'));
        }
        $result['note'] = $note . '。合并完成：新流程 #' . (int)$result['flow_id'] . ' 已激活，源流程已停用并标注 [已合并]，'
            . '绑定源流程的定时任务已拆除' . (count((array)($result['disabled_schedules'] ?? [])) ? '（' . count((array)$result['disabled_schedules']) . ' 个）' : '')
            . '。合并流程不继承定时——如用户需要定时，须另行明确创建。';
        return SkillResult::success($result);
    }

    private function splitResultToSkillResult(array $result, string $note): SkillResult
    {
        if (empty($result['success'])) {
            return SkillResult::error('拆解失败: ' . (string)($result['error'] ?? '未知错误'));
        }
        $result['note'] = $note . '。拆解完成：子流程 #' . (int)$result['flow_id'] . ' 已独立激活，源流程剩余 ' . (int)($result['source_remaining_nodes'] ?? 0) . ' 个节点已重连。';
        return SkillResult::success($result);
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
