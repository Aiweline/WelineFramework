<?php

declare(strict_types=1);

namespace Weline\Agent\Skill;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Service\FlowCanvasService;
use Weline\Agent\Service\SkillContext;
use Weline\Agent\Service\SkillResult;

/**
 * 流程画布技能（flow.canvas）—— 智能体编排画布的读写工具
 *
 * 会话 metadata.flow_scope 决定权限（由 AgentRuntimeService 在 turn 时持久化）：
 *   {flow_id:N}            → 全流可写（流程生成/编排会话，MODE_BUILD）
 *   {flow_id:N,node_key:K} → 仅 K 及其下游节点可写（节点助手会话，MODE_ASSIST）
 *   无 scope               → 只读
 *
 * 写操作统一走 FlowCanvasService::applyOps（结构化 ops 补丁，作用域服务端强制）。
 */
class FlowCanvasSkill implements SkillInterface
{
    public function getCode(): string
    {
        return 'flow.canvas';
    }

    public function getName(): string
    {
        return (string)__('流程画布');
    }

    public function getDescription(): string
    {
        return (string)__('读取/编排流程画布：查看全貌与节点详情，应用结构化 ops 补丁增删改节点与连线（受会话 flow_scope 限制）');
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
                    'enum' => ['overview', 'node_detail', 'roles', 'patch', 'list', 'create', 'recommend_template', 'inherit_template', 'resolve_vars'],
                    'description' => (string)__('操作类型：create=创建新流程（name 必填，ops 可同批初始编排，不需 flow_id——「从零建流程」唯一合法入口，建完即拿到 flow_id） list=发现可用流程（不需 flow_id） overview=流程全貌 node_detail=节点详情 roles=可用角色目录 patch=应用 ops 补丁 recommend_template=推荐流程模板 inherit_template=继承模板生成流程 resolve_vars=补全流程变量'),
                ],
                'flow_id' => ['type' => 'integer', 'description' => (string)__('流程ID（create/list/roles 不需要；scope 会话可省略；不知道时用 action=list 先查）')],
                'name' => ['type' => 'string', 'description' => (string)__('流程名称（action=create 必填，≤120 字符）')],
                'project_id' => ['type' => 'integer', 'description' => (string)__('归属项目ID（action=create/list 可选，缺省取会话绑定项目）')],
                'node_key' => ['type' => 'string', 'description' => (string)__('node_detail 目标节点 key')],
                'ops' => [
                    'type' => 'array',
                    'description' => (string)__('patch/create 操作列表，单次 ≤30 条。元素：{action:add_node,after?,node:{node_type:role|flow,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,agent_code,model_code,requires_input,input_prompt,node_key?}} / {action:update_node,node_key,fields:{label,prompt_override,output_contract,role_id,flow_id,node_type,agent_code,model_code,inspect_interval,requires_input,input_prompt}} / {action:delete_node,node_key} / {action:move_node,node_key,after} / {action:add_edge,from_node_key,to_node_key,data_type?} / {action:remove_edge,from_node_key,to_node_key} / {action:set_flow,name?,description?,status?}。requires_input=1 表示节点执行依赖用户每次运行提供的信息（通用型流程必配），input_prompt 为缺参时向用户询问的引导语。链式引用规则：add_node 不显式给 node_key 时系统按 ops 顺序自动预签序键 n1/n2/...——同批后续 op 用 after=n1/n2 或 edge 引用序键/显式 key 均可；省略 after 则节点按 ops 数组顺序自动串链（两节点直线流程的最简形态）'),
                    'items' => ['type' => 'object'],
                ],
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
        $scope = $this->resolveScope($context);
        $svc = new FlowCanvasService();

        $flowId = (int)($params['flow_id'] ?? 0);
        if ($flowId <= 0) {
            $flowId = $scope['flow_id'];
        }
        // BUG-160（2026-11-30）：list/roles 是发现通道不需要 flow_id；
        // BUG-334（2026-12-03）：create 是创建通道同样不需要 flow_id（
        // 「从零建流程」第一需求此前在技能面根本不存在——模型被迫幻觉式 patch
        // 不存在流程 id，sess2725 iteration-cap 全灭实证）。
        // 其余动作缺 flow_id 时必须指路 list——「让用户去画布打开」对无人值守
        // 链路是死路（对端没有人），27 例/周实证大半是巡逻/派单会话幻觉式调用
        if ($flowId <= 0 && !in_array($action, ['roles', 'list', 'create'], true)) {
            return SkillResult::error('缺少 flow_id（会话未绑定流程画布）。先用 action=list 发现可用流程拿到 flow_id 再重试；若目标是创建新流程用 action=create；用户在场时才可让其去画布打开目标流程');
        }

        return match ($action) {
            'overview' => $this->actionOverview($svc, $flowId, $scope),
            'node_detail' => $this->actionNodeDetail($svc, $flowId, $params, $scope),
            'roles' => $this->actionRoles($svc),
            'patch' => $this->actionPatch($svc, $flowId, $params, $scope),
            'list' => $this->actionList($params, $context),
            'create' => $this->actionCreate($svc, $params, $context),
            'recommend_template' => $this->actionRecommendTemplate($params),
            'inherit_template' => $this->actionInheritTemplate($params, $context),
            'resolve_vars' => $this->actionResolveVars($params),
            default => SkillResult::error('未知 action: ' . $action . '（合法值：' . implode('、', $this->getParameters()['properties']['action']['enum'] ?? []) . '）'),
        };
    }

    /* ================= list（BUG-160：流程发现通道） ================= */

    /**
     * 列出可用流程（flow_id/name/status/节点数/所属项目）。
     * 非画布会话的运行前置：模型被指示运行流程但没有 flow_id 时的唯一合法发现路径。
     * 按会话项目过滤（项目会话只见本项目流程+全局流程）。
     */
    private function actionList(array $params, SkillContext $context): SkillResult
    {
        $projectId = (int)($params['project_id'] ?? 0);
        if ($projectId <= 0) {
            try {
                $projectId = (int)$context->getSession()->getData(\Weline\Agent\Model\AgentChatSession::schema_fields_PROJECT_ID);
            } catch (\Throwable) {
                $projectId = 0;
            }
        }
        try {
            $q = (clone \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentFlow::class))
                ->reset()->clearQuery()
                ->order(\Weline\Agent\Model\AgentFlow::schema_fields_FLOW_ID, 'DESC')
                ->limit(100);
            $rows = $q->select()->fetchArray();
        } catch (\Throwable $e) {
            return SkillResult::error('查询失败：' . $e->getMessage());
        }
        $items = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pid = (int)($row[\Weline\Agent\Model\AgentFlow::schema_fields_PROJECT_ID] ?? 0);
            // 项目会话：本项目流程 + 全局流程（project_id=0）；无项目会话：全部
            if ($projectId > 0 && $pid > 0 && $pid !== $projectId) {
                continue;
            }
            $nodeCount = 0;
            $graphRaw = $row[\Weline\Agent\Model\AgentFlow::schema_fields_GRAPH_JSON] ?? '';
            if (is_string($graphRaw) && $graphRaw !== '') {
                $graph = json_decode($graphRaw, true);
                if (is_array($graph)) {
                    $nodeCount = count((array)($graph['nodes'] ?? []));
                }
            }
            $items[] = [
                'flow_id' => (int)($row[\Weline\Agent\Model\AgentFlow::schema_fields_FLOW_ID] ?? 0),
                'name' => (string)($row[\Weline\Agent\Model\AgentFlow::schema_fields_NAME] ?? ''),
                'status' => (string)($row[\Weline\Agent\Model\AgentFlow::schema_fields_STATUS] ?? ''),
                'project_id' => $pid,
                'nodes' => $nodeCount,
                'description' => mb_substr((string)($row[\Weline\Agent\Model\AgentFlow::schema_fields_DESCRIPTION] ?? ''), 0, 80),
            ];
        }
        return SkillResult::success([
            'flows' => $items,
            'count' => count($items),
            'project_filter' => $projectId,
            'next' => '用目标流程的 flow_id 调 action=overview 查结构，或 flow.run 启动运行',
        ], count($items) . ' 个可用流程');
    }

    /* ================= scope ================= */

    /** @return array{flow_id:int,node_key:string} */
    private function resolveScope(SkillContext $context): array
    {
        $fs = [];
        try {
            $meta = $context->getSession()->getMetadata();
            $fs = $meta['flow_scope'] ?? [];
        } catch (\Throwable) {
        }
        if (is_string($fs)) {
            $decoded = json_decode($fs, true);
            $fs = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($fs)) {
            $fs = [];
        }
        return [
            'flow_id' => (int)($fs['flow_id'] ?? 0),
            'node_key' => trim((string)($fs['node_key'] ?? '')),
        ];
    }

    /* ================= 只读 ================= */

    private function actionOverview(FlowCanvasService $svc, int $flowId, array $scope): SkillResult
    {
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            // BUG-294：BUG-271 教学画布侧破口接线——run_id 误投同样得到矫正
            return SkillResult::error($svc->flowNotFoundMessage($flowId));
        }
        $scopeKeys = $scope['node_key'] !== ''
            ? $svc->scopeKeys($flow['graph'], $scope['node_key'])
            : null;
        return SkillResult::success([
            'flow_id' => $flowId,
            'version' => (int)$flow['version'],
            'scope' => $scope['node_key'] !== '' ? 'node:' . $scope['node_key'] : 'flow',
            'text' => $svc->overview($flow, $scopeKeys),
        ]);
    }

    private function actionNodeDetail(FlowCanvasService $svc, int $flowId, array $params, array $scope): SkillResult
    {
        $nodeKey = trim((string)($params['node_key'] ?? ''));
        if ($nodeKey === '') {
            return SkillResult::error('缺少 node_key');
        }
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return SkillResult::error($svc->flowNotFoundMessage($flowId));
        }
        // 节点助手不可窥探作用域外节点（上级/无关节点）
        if ($scope['node_key'] !== '') {
            $scopeKeys = $svc->scopeKeys($flow['graph'], $scope['node_key']);
            if (!$svc->inScope($scopeKeys, $nodeKey)) {
                return SkillResult::error('无权查看该节点：仅可查看当前节点及其下游');
            }
        }
        return SkillResult::success(['text' => $svc->nodeDetail($flow, $nodeKey)]);
    }

    private function actionRoles(FlowCanvasService $svc): SkillResult
    {
        $catalog = $svc->roleCatalog();
        $out = [];
        foreach ($catalog as $id => $r) {
            $out[] = ['role_id' => (int)$id, 'code' => (string)($r['code'] ?? ''), 'name' => (string)($r['name'] ?? '')];
        }
        return SkillResult::success(['roles' => $out]);
    }

    /* ================= 写 ================= */

    /**
     * BUG-334（2026-12-03 R209）：创建新流程——「从零建流程」第一需求的合法入口。
     *
     * 病灶实证（sess2725）：用户一句「建一个最简单的两节点流程」，模型 roles 目录
     * 查完发现无 create 通道，幻觉式 patch flow_id=102（不存在），after=n1 幻影引用
     * 被教学错误拒绝后应激回归畸形调用（三连「缺少 ops 数组」）iteration-cap 全灭——
     * 技能面结构性缺口的代价由用户任务失败买单。
     *
     * 契约：name 必填；ops 可选同批初始编排（与 patch 同一 applyOps 语义，
     * add_node 缺省 key 自动预签序键 n1/n2/...）——建+编一次成型免二次往返。
     * project_id 缺省取会话绑定项目（与 actionList 同口径）。
     */
    private function actionCreate(FlowCanvasService $svc, array $params, SkillContext $context): SkillResult
    {
        $name = trim((string)($params['name'] ?? ''));
        if ($name === '') {
            return SkillResult::error('创建流程必须提供 name（≤120 字符）。示例：{"action":"create","name":"翻译流水线","ops":[{"action":"add_node","node":{"node_type":"role","role_id":1,"label":"步骤一"}},{"action":"add_node","after":"n1","node":{"node_type":"role","role_id":1,"label":"步骤二"}}]}——同批 add_node 缺省自动预签序键 n1/n2，after 直接引用序键即可');
        }
        $projectId = (int)($params['project_id'] ?? 0);
        if ($projectId <= 0) {
            try {
                $projectId = (int)$context->getSession()->getData(\Weline\Agent\Model\AgentChatSession::schema_fields_PROJECT_ID);
            } catch (\Throwable) {
                $projectId = 0;
            }
        }
        $flowId = $svc->createDraftFlow($name, max(0, $projectId));
        if ($flowId <= 0) {
            return SkillResult::error('流程创建失败（存储层拒绝），请重试');
        }

        $payload = [
            'ok' => true,
            'flow_id' => $flowId,
            'name' => mb_substr($name, 0, 120),
            'project_id' => max(0, $projectId),
        ];

        $ops = $params['ops'] ?? null;
        if (is_string($ops) && $ops !== '') {
            $decoded = json_decode($ops, true);
            if (is_array($decoded)) {
                $ops = $decoded;
            }
        }
        if (is_array($ops) && $ops !== []) {
            $result = $svc->applyOps($flowId, $ops);
            if (empty($result['ok'])) {
                $payload['patch_error'] = (string)($result['msg'] ?? '应用失败');
                return SkillResult::error(
                    '流程已创建（flow_id=' . $flowId . '），但初始编排失败：' . $payload['patch_error'] . '——可用 action=patch 修正，节点引用同批序键 n1/n2/...',
                    $payload
                );
            }
            $payload['version'] = (int)($result['version'] ?? 1);
            $payload['changes'] = (array)($result['changes'] ?? []);
            $payload['node_keys'] = array_values(array_map(
                static fn($n) => (string)($n['node_key'] ?? ''),
                (array)($result['graph']['nodes'] ?? [])
            ));
            return SkillResult::success($payload, '流程已创建并完成初始编排：' . ($result['msg'] ?? ''));
        }
        return SkillResult::success($payload, '流程已创建（草稿，空画布）——下一步 action=patch 编排节点，add_node 缺省自动预签序键 n1/n2 可直接链式引用');
    }

    private function actionPatch(FlowCanvasService $svc, int $flowId, array $params, array $scope): SkillResult
    {
        $ops = $params['ops'] ?? null;
        // BUG-311（2026-12-03）：模型应激会把 ops 数组整体序列化成 JSON 字符串输出
        // （schema 声明 array 但模型在连续失败后易回归字符串化）——先容错归一，
        // 归一失败再给教学化错误而非裸拒绝（裸拒绝会诱使模型重复同错误死循环）。
        if (is_string($ops) && $ops !== '') {
            $decoded = json_decode($ops, true);
            if (is_array($decoded)) {
                $ops = $decoded;
            }
        }
        if (!is_array($ops) || $ops === []) {
            return SkillResult::error('ops 必须是数组而非 JSON 字符串或空值。正确形态："ops":[{"action":"add_node","node":{"node_type":"role","role_id":1,"label":"..."}}]——直接输出 JSON 数组结构，不要把数组整体包成字符串；数组也不要为空');
        }
        // 节点助手 scope：node_key 非空 → 只允许动当前节点及下游（applyOps 内部强制）
        $scopeNodeKey = $scope['node_key'];
        // 会话 scope 的 flow_id 必须与目标一致（防跨流程误写）
        if ($scope['flow_id'] > 0 && $scope['flow_id'] !== $flowId) {
            return SkillResult::error('会话绑定的流程与目标 flow_id 不一致');
        }
        $result = $svc->applyOps($flowId, $ops, $scopeNodeKey);
        if (empty($result['ok'])) {
            return SkillResult::error((string)($result['msg'] ?? '应用失败'), $result);
        }
        return SkillResult::success($result, (string)($result['msg'] ?? '已应用'));
    }

    /* ================= 模板动作（流程模板继承） ================= */

    /**
     * 推荐流程模板：按上下文信号打分返回 top-N
     */
    private function actionRecommendTemplate(array $params): SkillResult
    {
        $svc = new \Weline\Agent\Service\FlowTemplateService();
        $context = $params['context'] ?? [];
        if (!is_array($context)) {
            $context = [];
        }
        $limit = min(10, max(1, (int)($params['limit'] ?? 3)));
        $recommendations = $svc->recommendTemplates($context, $limit);
        return SkillResult::success([
            'recommendations' => $recommendations,
            'count' => count($recommendations),
            'next' => '选择推荐模板后用 action=inherit_template(template_id=N) 生成流程实例',
        ], count($recommendations) . ' 个推荐模板');
    }

    /**
     * 继承模板生成流程实例
     */
    private function actionInheritTemplate(array $params, SkillContext $context): SkillResult
    {
        $svc = new \Weline\Agent\Service\FlowTemplateService();
        $templateId = (int)($params['template_id'] ?? 0);
        if ($templateId <= 0) {
            return SkillResult::error('template_id 必填。先用 action=recommend_template 获取推荐模板列表');
        }

        $projectId = (int)($params['project_id'] ?? 0);
        if ($projectId <= 0) {
            try {
                $projectId = (int)$context->getSession()->getData(\Weline\Agent\Model\AgentChatSession::schema_fields_PROJECT_ID);
            } catch (\Throwable) {
                $projectId = 0;
            }
        }

        $userVars = $params['user_vars'] ?? [];
        if (!is_array($userVars)) {
            $userVars = [];
        }
        $contextVars = $params['context'] ?? [];
        if (!is_array($contextVars)) {
            $contextVars = [];
        }

        try {
            $result = $svc->instantiate($templateId, [
                'project_id' => $projectId,
                'name' => $params['name'] ?? '',
                'user_vars' => $userVars,
                'context' => $contextVars,
            ]);
            return SkillResult::success([
                'flow_id' => $result['flow_id'],
                'unresolved_vars' => $result['unresolved_vars'],
                'created_roles' => $result['created_roles'],
                'warnings' => $result['warnings'],
                'next' => !empty($result['unresolved_vars'])
                    ? '流程已创建但存在未解析变量：请用 action=resolve_vars 补全后再运行'
                    : '流程已创建且变量已解析，可直接用 flow.run 启动',
            ], '流程已从模板生成');
        } catch (\Throwable $e) {
            return SkillResult::error('继承失败：' . $e->getMessage());
        }
    }

    /**
     * 补全流程变量（用户填写后调用）
     */
    private function actionResolveVars(array $params): SkillResult
    {
        $svc = new \Weline\Agent\Service\FlowTemplateService();
        $flowId = (int)($params['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return SkillResult::error('flow_id 必填');
        }
        $userVars = $params['user_vars'] ?? [];
        if (!is_array($userVars)) {
            return SkillResult::error('user_vars 必须是对象');
        }

        try {
            $result = $svc->resolveFlowVariables($flowId, $userVars);
            return SkillResult::success([
                'resolved' => $result['resolved'],
                'missing' => $result['missing'],
                'flow_id' => $result['flow_id'],
                'next' => $result['resolved']
                    ? '变量已全部解析，可用 flow.run 启动流程'
                    : '仍有未解析变量：' . implode(', ', $result['missing']),
            ], $result['resolved'] ? '变量已补全' : '仍有未解析变量');
        } catch (\Throwable $e) {
            return SkillResult::error('变量补全失败：' . $e->getMessage());
        }
    }
}
