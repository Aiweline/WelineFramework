<?php
declare(strict_types=1);

namespace Weline\Agent\Controller\Api\V1;

use Weline\Agent\Model\AgentChatSession;
use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Service\ChatSessionManager;
use Weline\Agent\Service\FileLockService;
use Weline\Agent\Service\FlowCanvasService;
use Weline\Agent\Service\FlowLintService;
use Weline\Agent\Service\FlowStatsService;
use Weline\Ai\Model\AiModel;
use Weline\Framework\App\Controller\FrontendController;
use Weline\Framework\Manager\ObjectManager;

/**
 * 可视化角色流程 API（前台编辑器/运行页）
 *
 * 端点：
 *  GET  /agent/api/v1/flow/flows            流程列表
 *  GET  /agent/api/v1/flow/flow?id=         流程详情（含 graph_json）
 *  GET  /agent/api/v1/flow/roles            角色目录（节点选择器 + 提示词导入）
 *  POST /agent/api/v1/flow/save             新建/更新流程
 *  GET  /agent/api/v1/flow/runs?flow_id=    运行记录列表
 *  GET  /agent/api/v1/flow/run?id=          单条运行详情（含节点运行）
 *  GET  /agent/api/v1/flow/export?id=       导出流程 JSON（weline-flow/1）
 *  POST /agent/api/v1/flow/import           导入流程 JSON
 *  POST /agent/api/v1/flow/share            开启/关闭分享（share_token）
 *  GET  /agent/api/v1/flow/share?token=     按分享令牌取导出载荷
 *  POST /agent/api/v1/flow/import-url       从 URL 安装（分享链接或远程 JSON）
 * @Extra type=fpc enabled=false
 */
class Flow extends FrontendController
{
    public function __construct(
        private readonly AgentFlow $flowModel,
        private readonly AgentFlowRun $runModel,
        private readonly AgentRole $roleModel,
    ) {}

    public function getFlows()
    {
        $rows = $this->flowModel->reset()
            ->order(AgentFlow::schema_fields_UPDATED_TIME, 'DESC')
            ->limit(100)
            ->select()
            ->fetchArray();

        $list = [];
        $flowIds = [];
        foreach ($rows as $row) {
            $fid = (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0);
            $flowIds[] = $fid;
            $graph = $this->decodeGraph((string)($row[AgentFlow::schema_fields_GRAPH_JSON] ?? ''));
            $list[] = [
                'flow_id' => $fid,
                'project_id' => (int)($row[AgentFlow::schema_fields_PROJECT_ID] ?? 0),
                'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                'description' => (string)($row[AgentFlow::schema_fields_DESCRIPTION] ?? ''),
                'status' => (string)($row[AgentFlow::schema_fields_STATUS] ?? ''),
                'version' => (int)($row[AgentFlow::schema_fields_VERSION] ?? 0),
                'node_count' => count($graph['nodes'] ?? []),
                'updated_time' => (int)($row[AgentFlow::schema_fields_UPDATED_TIME] ?? 0),
            ];
        }

        // 每流程统计：运行次数/进行中/token 合计/产物数/最近运行（点击数字跳详情）
        $statsMap = [];
        try {
            $statsMap = ObjectManager::getInstance(FlowStatsService::class)->statsForFlows($flowIds);
        } catch (\Throwable) {
        }
        foreach ($list as &$item) {
            $item['stats'] = $statsMap[(int)$item['flow_id']] ?? [
                'run_count' => 0, 'running_count' => 0, 'last_run_at' => 0,
                'last_run_status' => '', 'total_tokens' => 0, 'deliverable_count' => 0,
            ];
        }
        unset($item);

        return $this->fetchJson(['success' => true, 'data' => ['flows' => $list]]);
    }

    public function getFlow()
    {
        $flowId = (int)$this->request->getParam('id', 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'flow' => [
                    'flow_id' => (int)$flow->getId(),
                    'project_id' => (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID),
                    'name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
                    'description' => (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION),
                    'status' => (string)$flow->getData(AgentFlow::schema_fields_STATUS),
                    'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION),
                    'graph' => $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON)),
                ],
                // 画布节点异常（文件锁 30min 双节点标记等）：前端节点卡 ⚠ 徽标 + 详情
                'anomalies' => FileLockService::openNodeAnomalies($flowId),
                // 本流程持锁中文件（holder_flow_id 匹配），画布可提示「节点 X 正在改文件」
                'locks' => array_values(array_filter(
                    FileLockService::heldLocks(),
                    static fn(array $l): bool => (int)($l['holder_flow_id'] ?? 0) === $flowId
                )),
            ],
        ]);
    }

    /**
     * 节点角色目录：project_id>0 时返回 全局角色 + 该项目私有角色
     * （项目私有角色不外泄到其他项目的画布选择器）。
     * GET /agent/api/v1/flow/roles?project_id=
     */
    public function getRoles()
    {
        $projectId = max(0, (int)$this->request->getParam('project_id', 0));
        $rows = $this->roleModel->reset()
            ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
            ->order(AgentRole::schema_fields_IS_DEFAULT, 'DESC')
            ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
            ->limit(200)
            ->select()
            ->fetchArray();

        $roles = [];
        foreach ($rows as $row) {
            $rid = (int)($row[AgentRole::schema_fields_PROJECT_ID] ?? 0);
            if ($projectId > 0 && $rid > 0 && $rid !== $projectId) {
                continue;
            }
            $roles[] = [
                'role_id' => (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0),
                'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                'system_prompt' => (string)($row[AgentRole::schema_fields_SYSTEM_PROMPT] ?? ''),
                'is_default' => (int)($row[AgentRole::schema_fields_IS_DEFAULT] ?? 0),
                'parent_role_id' => (int)($row[AgentRole::schema_fields_PARENT_ROLE_ID] ?? 0),
                'project_id' => $rid,
                'agent_code' => (string)($row[AgentRole::schema_fields_AGENT_CODE] ?? ''),
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['roles' => $roles]]);
    }

    /**
     * 任务型智能体目录（节点「智能体」选择器）：与聊天页同口径
     * GET /agent/api/v1/flow/agents
     */
    public function getAgents()
    {
        $agents = [];
        try {
            $catalog = ObjectManager::getInstance(\Weline\Ai\Service\Agent\AgentCatalogService::class);
            foreach ($catalog->listCatalog(false) as $item) {
                if (empty($item['is_active']) || empty($item['is_present'])) {
                    continue;
                }
                $code = trim((string)($item['code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $agents[] = [
                    'code' => $code,
                    'name' => (string)($item['effective_name'] ?? $code),
                    'module' => (string)($item['module'] ?? ''),
                    'description' => (string)($item['effective_description'] ?? ''),
                ];
            }
        } catch (\Throwable) {
        }
        usort($agents, static fn(array $a, array $b): int => strcmp((string)$a['code'], (string)$b['code']));

        return $this->fetchJson(['success' => true, 'data' => ['agents' => $agents]]);
    }

    /**
     * 可用文本模型目录：节点执行模型 + 画布会话助手模型选择器共用
     * GET /agent/api/v1/flow/models
     */
    public function getModels()
    {
        try {
            $rows = ObjectManager::getInstance(AiModel::class)->reset()
                ->where(AiModel::schema_fields_IS_ACTIVE, 1)
                ->where(AiModel::schema_fields_PRIMARY_MODALITY, AiModel::PRIMARY_MODALITY_TEXT_TO_TEXT)
                ->order(AiModel::schema_fields_IS_DEFAULT, 'DESC')
                ->order(AiModel::schema_fields_ID, 'ASC')
                ->limit(1000)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            $rows = [];
        }

        $modelCtx = null;
        try {
            $modelCtx = ObjectManager::getInstance(\Weline\Agent\Service\ModelContextService::class);
        } catch (\Throwable) {
        }
        $models = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row[AiModel::schema_fields_MODEL_CODE] ?? ''));
            if ($code === '') {
                continue;
            }
            $mName = (string)($row[AiModel::schema_fields_NAME] ?? $code);
            $ctxTokens = $modelCtx ? $modelCtx->contextTokens($code, $mName) : 0;
            $models[] = [
                'id' => (int)($row['id'] ?? 0),
                'code' => $code,
                'name' => $mName,
                'supplier' => (string)($row[AiModel::schema_fields_SUPPLIER] ?? ''),
                'is_default' => (int)($row[AiModel::schema_fields_IS_DEFAULT] ?? 0),
                'ctx' => $ctxTokens,
                'ctx_label' => $ctxTokens > 0 && $modelCtx ? $modelCtx->fmtCtx($ctxTokens) : '',
            ];
        }

        return $this->fetchJson(['success' => true, 'data' => ['models' => $models]]);
    }

    public function postSave()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $projectId = (int)($data['project_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $status = (string)($data['status'] ?? AgentFlow::STATUS_DRAFT);
        $graph = $data['graph'] ?? null;

        if ($name === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('流程名称不能为空')]);
        }
        if (!is_array($graph) || !isset($graph['nodes']) || !is_array($graph['nodes'])) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph.nodes 必须为数组')]);
        }
        if (!in_array($status, [AgentFlow::STATUS_DRAFT, AgentFlow::STATUS_ACTIVE, AgentFlow::STATUS_DISABLED], true)) {
            $status = AgentFlow::STATUS_DRAFT;
        }

        // 规范化节点：node_key 唯一、role_id 必填、prompt_override 可空
        $nodes = [];
        $seen = [];
        foreach ($graph['nodes'] as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = trim((string)($node['node_key'] ?? ''));
            if ($key === '') {
                $key = 'node_' . ($i + 1);
            }
            if (isset($seen[$key])) {
                $key .= '_' . ($i + 1);
            }
            $seen[$key] = true;
            // 节点类型：role=角色节点（默认）；flow=子流程节点（接入其他流程当小流程）
            $nodeType = (string)($node['node_type'] ?? 'role');
            $nodeType = in_array($nodeType, ['role', 'flow'], true) ? $nodeType : 'role';
            $subFlowId = $nodeType === 'flow' ? (int)($node['flow_id'] ?? 0) : 0;
            $roleId = (int)($node['role_id'] ?? 0);
            if ($nodeType === 'role' && $roleId <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 未选择角色'), $key)]);
            }
            if ($nodeType === 'flow' && $subFlowId <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 未选择子流程'), $key)]);
            }
            $nodes[] = [
                'node_key' => $key,
                'node_type' => $nodeType,
                'role_id' => $roleId,
                'flow_id' => $subFlowId,
                'agent_code' => trim((string)($node['agent_code'] ?? '')),
                'model_code' => trim((string)($node['model_code'] ?? '')),
                'prompt_override' => trim((string)($node['prompt_override'] ?? '')),
                'label' => trim((string)($node['label'] ?? '')),
                // 节点输出契约：规定默认输出信息（文字描述），作为下游节点输入上下文
                'output_contract' => trim((string)($node['output_contract'] ?? '')) !== ''
                    ? trim((string)$node['output_contract'])
                    : FlowLintService::DEFAULT_OUTPUT_CONTRACT,
                // 节点巡检间隔（秒，0=不巡检）；上限 30 天
                'inspect_interval' => isset($node['inspect_interval']) && is_numeric($node['inspect_interval'])
                    ? max(0, min(2592000, (int)$node['inspect_interval'])) : 0,
                // 画布坐标（可选）：收起/展开布局由前端持久化
                'x' => isset($node['x']) && is_numeric($node['x']) ? (float)$node['x'] : null,
                'y' => isset($node['y']) && is_numeric($node['y']) ? (float)$node['y'] : null,
            ];
        }
        if ($nodes === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程至少需要一个节点')]);
        }

        // 子流程引用校验：目标必须存在、不能是自身（间接循环由运行时深度栈兜底）
        $subFlowIds = [];
        foreach ($nodes as $node) {
            if ($node['node_type'] === 'flow' && $node['flow_id'] > 0) {
                $subFlowIds[$node['flow_id']] = $node['node_key'];
            }
        }
        foreach ($subFlowIds as $subId => $nodeKey) {
            if ($flowId > 0 && $subId === $flowId) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 的子流程不能引用自身'), $nodeKey)]);
            }
            $probe = clone $this->flowModel;
            $probe->clearData()->load($subId)->fetch();
            if (!$probe->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 引用的子流程不存在'), $nodeKey)]);
            }
            if (($probe->getData(AgentFlow::schema_fields_STATUS) ?? '') === AgentFlow::STATUS_DISABLED) {
                return $this->fetchJson(['success' => false, 'msg' => sprintf(__('节点 %s 引用的子流程已停用'), $nodeKey)]);
            }
        }

        // 边：仅保留指向已存在节点的边；缺省按节点顺序串成链
        $validKeys = array_column($nodes, 'node_key');
        $edges = [];
        if (isset($graph['edges']) && is_array($graph['edges'])) {
            foreach ($graph['edges'] as $edge) {
                if (!is_array($edge)) {
                    continue;
                }
                $from = (string)($edge['from_node_key'] ?? '');
                $to = (string)($edge['to_node_key'] ?? '');
                if (in_array($from, $validKeys, true) && in_array($to, $validKeys, true) && $from !== $to) {
                    $dataType = strtolower(trim((string)($edge['data_type'] ?? 'text')));
                    $edges[] = [
                        'from_node_key' => $from,
                        'to_node_key' => $to,
                        'data_type' => in_array($dataType, ['text', 'json', 'file', 'link', 'any'], true) ? $dataType : 'text',
                    ];
                }
            }
        }
        if ($edges === [] && count($nodes) > 1) {
            for ($i = 0; $i < count($nodes) - 1; $i++) {
                $edges[] = ['from_node_key' => $nodes[$i]['node_key'], 'to_node_key' => $nodes[$i + 1]['node_key']];
            }
        }

        $graphJson = json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            $prevStatus = (string)$flow->getData(AgentFlow::schema_fields_STATUS);
            // 项目绑定可更新（请求显式带 project_id 时）：派单/节点任务依赖 project_id
            if (array_key_exists('project_id', $data)) {
                $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, $projectId));
            }
        } else {
            $prevStatus = '';
            // clearData 清掉共享实例上可能残留的上一个流程主键，保证走 INSERT
            $flow = $this->flowModel->clearData();
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, $projectId));
        }

        $flow->setData(AgentFlow::schema_fields_NAME, $name);
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, $description);
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, $graphJson);
        $flow->setData(AgentFlow::schema_fields_STATUS, $status);
        if (!$flowId) {
            $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        } else {
            $flow->setData(AgentFlow::schema_fields_VERSION, (int)$flow->getData(AgentFlow::schema_fields_VERSION) + 1);
        }
        $flow->save();

        // 状态降级为 disabled：立即级联收敛（在途 run 取消 + 节点巡检停用），不等 cron；
        // 恢复 active 时由 PatrolRunner::syncNodePatrols 自动重建巡检
        if ($status === AgentFlow::STATUS_DISABLED && $prevStatus !== AgentFlow::STATUS_DISABLED) {
            try {
                $health = ObjectManager::getInstance(\Weline\Agent\Service\AgentHealthService::class);
                $health->sweepDisabledFlowRuns((int)$flow->getId());
                $health->sweepDisabledFlowPatrols((int)$flow->getId());
            } catch (\Throwable) {
            }
        }

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已保存'),
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION)],
        ]);
    }

    /**
     * 画布自动同步：宽松持久化（允许未配置节点 role_id=0/flow_id=0、允许空 graph），
     * 供前端画布变更后防抖/即时落库——保证节点助手/派单/优化等按 node_key
     * 引用服务端 graph 时一定命中（「新加节点立即成为空节点」）。
     * POST /agent/api/v1/flow/canvas-sync
     *   {flow_id?, name?, description?, project_id?, graph, base_version?}
     * 与 postSave 差异：不强制角色/子流程/名称/最少节点；status 不改（新建=draft）；
     * base_version 乐观锁——服务端版本已前进时拒绝覆盖（防助手补丁被静默冲掉），
     * 返回 conflict+version 由前端提示刷新。
     */
    public function postCanvasSync()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $graph = $data['graph'] ?? null;
        if (!is_array($graph)) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph 必须为对象')]);
        }

        // node_key 预去重（normalizeGraphShape 之前），保证 edges 归一化引用一致
        $rawNodes = (array)($graph['nodes'] ?? []);
        $seen = [];
        foreach ($rawNodes as $i => &$rn) {
            if (!is_array($rn)) {
                continue;
            }
            $key = trim((string)($rn['node_key'] ?? ''));
            if ($key === '') {
                $key = 'node_' . ($i + 1);
            }
            if (isset($seen[$key])) {
                $key .= '_' . ($i + 1);
            }
            $seen[$key] = true;
            $rn['node_key'] = $key;
        }
        unset($rn);
        $graph['nodes'] = $rawNodes;

        $normalized = (new FlowCanvasService())->normalizeGraphShape($graph);
        $nodes = (array)$normalized['nodes'];
        $edges = (array)$normalized['edges'];
        if (count($nodes) > 100) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点数超过上限')]);
        }

        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
            }
            // 乐观锁：画布版本已被他人（助手 patch 等）推进 → 拒绝静默覆盖
            $baseVersion = isset($data['base_version']) ? (int)$data['base_version'] : null;
            $curVersion = (int)$flow->getData(AgentFlow::schema_fields_VERSION);
            if ($baseVersion !== null && $baseVersion !== $curVersion) {
                return $this->fetchJson([
                    'success' => false,
                    'conflict' => true,
                    'msg' => __('画布已被更新，请刷新后再改'),
                    'data' => ['version' => $curVersion],
                ]);
            }
        } else {
            // clearData 清掉共享实例上可能残留的上一个流程主键，保证走 INSERT
            $flow = $this->flowModel->clearData();
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, (int)($data['project_id'] ?? 0)));
            $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
            $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        }

        $name = trim((string)($data['name'] ?? ''));
        if ($name !== '') {
            $flow->setData(AgentFlow::schema_fields_NAME, mb_substr($name, 0, 120));
        } elseif ($flowId <= 0) {
            $flow->setData(AgentFlow::schema_fields_NAME, '未命名流程');
        }
        if (isset($data['description'])) {
            $flow->setData(AgentFlow::schema_fields_DESCRIPTION, mb_substr((string)$data['description'], 0, 500));
        }
        if ($flowId > 0 && array_key_exists('project_id', $data)) {
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, (int)$data['project_id']));
        }
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, json_encode(
            ['nodes' => $nodes, 'edges' => $edges],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        if ($flowId > 0) {
            $flow->setData(AgentFlow::schema_fields_VERSION, (int)$flow->getData(AgentFlow::schema_fields_VERSION) + 1);
        }
        $flow->save();

        return $this->fetchJson([
            'success' => true,
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION)],
        ]);
    }

    public function getRuns()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $query = $this->runModel->reset()
            ->order(AgentFlowRun::schema_fields_CREATED_TIME, 'DESC')
            ->limit(50);
        if ($flowId > 0) {
            $query->where(AgentFlowRun::schema_fields_FLOW_ID, $flowId);
        }
        $rows = $query->select()->fetchArray();

        $runs = [];
        $runStatInput = [];
        foreach ($rows as $row) {
            $rid = (int)($row[AgentFlowRun::schema_fields_RUN_ID] ?? 0);
            $pid = (int)($row[AgentFlowRun::schema_fields_PROJECT_ID] ?? 0);
            $runs[] = [
                'run_id' => $rid,
                'flow_id' => (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0),
                'status' => (string)($row[AgentFlowRun::schema_fields_STATUS] ?? ''),
                'input_text' => mb_substr((string)($row[AgentFlowRun::schema_fields_INPUT_TEXT] ?? ''), 0, 200),
                'created_time' => (int)($row[AgentFlowRun::schema_fields_CREATED_TIME] ?? 0),
                'finished_time' => (int)($row[AgentFlowRun::schema_fields_FINISHED_TIME] ?? 0),
            ];
            $runStatInput[] = ['run_id' => $rid, 'flow_id' => (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0), 'project_id' => $pid];
        }

        // 每 run 统计：tokens/产物数/牵头人会话（异步展开详情用）
        $runStats = [];
        try {
            $runStats = ObjectManager::getInstance(FlowStatsService::class)->statsForRuns($runStatInput);
        } catch (\Throwable) {
        }
        foreach ($runs as &$run) {
            $st = $runStats[(int)$run['run_id']] ?? null;
            $run['tokens'] = (int)($st['tokens'] ?? 0);
            $run['deliverable_count'] = (int)($st['deliverable_count'] ?? 0);
            $run['session_id'] = (int)($st['session_id'] ?? 0);
        }
        unset($run);

        return $this->fetchJson(['success' => true, 'data' => ['runs' => $runs]]);
    }

    public function getRun()
    {
        $runId = (int)$this->request->getParam('id', 0);
        if ($runId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('运行 ID 无效')]);
        }
        $run = $this->runModel->clearData()->load($runId)->fetch();
        if (!$run->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('运行不存在')]);
        }

        $nodeRuns = [];
        try {
            $nodeRunModel = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class);
            $rows = $nodeRunModel->reset()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'ASC')
                ->select()
                ->fetchArray();
            foreach ($rows as $row) {
                $nodeRuns[] = [
                    'node_run_id' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID] ?? 0),
                    'node_key' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY] ?? ''),
                    'status' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? ''),
                    'output' => (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_OUTPUT] ?? ''),
                    'duration_ms' => (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_DURATION_MS] ?? 0),
                ];
            }
        } catch (\Throwable) {
        }

        $result = json_decode((string)$run->getData(AgentFlowRun::schema_fields_RESULT_JSON), true);

        // 单 run 统计：tokens/产物数/牵头人会话
        $runStat = ['tokens' => 0, 'deliverable_count' => 0, 'session_id' => 0];
        try {
            $st = ObjectManager::getInstance(FlowStatsService::class)->statsForRuns([[
                'run_id' => $runId,
                'flow_id' => (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID),
                'project_id' => (int)$run->getData(AgentFlowRun::schema_fields_PROJECT_ID),
            ]]);
            $runStat = $st[$runId] ?? $runStat;
        } catch (\Throwable) {
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'run' => [
                    'run_id' => $runId,
                    'flow_id' => (int)$run->getData(AgentFlowRun::schema_fields_FLOW_ID),
                    'status' => (string)$run->getData(AgentFlowRun::schema_fields_STATUS),
                    'input_text' => (string)$run->getData(AgentFlowRun::schema_fields_INPUT_TEXT),
                    'result' => is_array($result) ? $result : null,
                    'node_runs' => $nodeRuns,
                    'tokens' => (int)$runStat['tokens'],
                    'deliverable_count' => (int)$runStat['deliverable_count'],
                    'session_id' => (int)$runStat['session_id'],
                    'created_time' => (int)$run->getData(AgentFlowRun::schema_fields_CREATED_TIME),
                    'finished_time' => (int)$run->getData(AgentFlowRun::schema_fields_FINISHED_TIME),
                ],
            ],
        ]);
    }

    /**
     * 流程产物列表（时间倒序）：该流程全部 run 的节点产出
     * GET /agent/api/v1/flow/deliverables?flow_id=&limit=
     */
    public function getDeliverables()
    {
        $flowId = (int)$this->request->getParam('flow_id', 0);
        $limit = max(1, min(200, (int)$this->request->getParam('limit', 100)));
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $items = [];
        try {
            $items = ObjectManager::getInstance(FlowStatsService::class)->deliverablesForFlow($flowId, $limit);
        } catch (\Throwable) {
        }
        return $this->fetchJson(['success' => true, 'data' => ['deliverables' => $items]]);
    }

    /**
     * 流程体检：结构规则 + AI 连线语义校验（扭头不对马嘴检测）
     * POST /agent/api/v1/flow/lint  {graph:{nodes,edges}} 或 {flow_id}，可选 model_code
     */
    public function postLint()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $graph = null;
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId > 0) {
            $flow = $this->flowModel->clearData()->load($flowId)->fetch();
            if ($flow->getId()) {
                $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));
            }
        }
        if ($graph === null && isset($data['graph']) && is_array($data['graph'])) {
            $graph = $data['graph'];
        }
        if ($graph === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('graph 或 flow_id 必填')]);
        }

        $lint = new FlowLintService();
        $structural = $lint->structuralLint($graph);
        $ai = $lint->aiLint($graph, trim((string)($data['model_code'] ?? '')));
        $issues = array_merge($structural, $ai);

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'issues' => $issues,
                'error_count' => count(array_filter($issues, static fn($i) => ($i['level'] ?? '') === 'error')),
                'warning_count' => count(array_filter($issues, static fn($i) => ($i['level'] ?? '') === 'warning')),
            ],
        ]);
    }

    /**
     * AI 创建流程：自然语言 → graph 草稿（不落库，前端载入编辑器后由用户保存）
     * POST /agent/api/v1/flow/generate  {prompt, project_id?, model_code?}
     */
    public function postGenerate()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $prompt = trim((string)($data['prompt'] ?? ''));
        if ($prompt === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('请描述要创建的流程')]);
        }

        // 角色目录注入：让 AI 用真实角色
        $roles = [];
        try {
            $rows = $this->roleModel->reset()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->order(AgentRole::schema_fields_ROLE_ID, 'ASC')
                ->limit(100)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $roles[] = [
                        'role_id' => (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0),
                        'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                        'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable) {
        }
        // 可引用的已有流程（子流程节点候选）
        $flows = [];
        try {
            $frows = $this->flowModel->reset()
                ->where(AgentFlow::schema_fields_STATUS, '!=', AgentFlow::STATUS_DISABLED)
                ->order(AgentFlow::schema_fields_FLOW_ID, 'DESC')
                ->limit(50)
                ->select()->fetchArray();
            foreach ((array)$frows as $row) {
                if (is_array($row)) {
                    $flows[] = [
                        'flow_id' => (int)($row[AgentFlow::schema_fields_FLOW_ID] ?? 0),
                        'name' => (string)($row[AgentFlow::schema_fields_NAME] ?? ''),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $roleText = implode('、', array_map(
            static fn($r) => $r['name'] . '(role_id=' . $r['role_id'] . ')',
            $roles
        ));
        $flowText = $flows === [] ? '无' : implode('、', array_map(
            static fn($f) => $f['name'] . '(flow_id=' . $f['flow_id'] . ')',
            $flows
        ));

        $aiPrompt = "你是多智能体流程编排器。根据用户需求生成一个流程图 JSON。\n"
            . "可用角色：{$roleText}\n可引用的已有流程（可作子流程节点 flow_id）：{$flowText}\n\n"
            . "用户需求：{$prompt}\n\n"
            . "只输出 JSON，不要其他文字。格式：\n"
            . "{\"name\":\"流程名\",\"description\":\"一句话描述\",\"nodes\":[{\"node_key\":\"英文key\",\"label\":\"中文名\",\"node_type\":\"role|flow\",\"role_id\":数字,\"flow_id\":数字或null,\"prompt_override\":\"可选提示词\",\"output_contract\":\"该节点产出什么\"}],\"edges\":[{\"from_node_key\":\"key\",\"to_node_key\":\"key\",\"data_type\":\"text|json|file|link|any\"}]}\n"
            . "规则：node_key 唯一小写；role 节点必须给 role_id；flow 节点必须给 flow_id 且 node_type=flow；edges 只允许指向已存在节点；默认串行链。";

        try {
            $params = ['prompt' => $aiPrompt];
            $modelCode = trim((string)($data['model_code'] ?? ''));
            if ($modelCode !== '') {
                $params['model_code'] = $modelCode;
            }
            $raw = w_query('ai', 'generateText', $params);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 生成失败：') . $e->getMessage()]);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 未返回内容')]);
        }
        // 提取 JSON（容忍代码块包裹）
        $jsonText = $raw;
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $raw, $m)) {
            $jsonText = $m[1];
        } elseif (preg_match('/\{[\s\S]*\}/', $raw, $m)) {
            $jsonText = $m[0];
        }
        $draft = json_decode($jsonText, true);
        if (!is_array($draft) || !isset($draft['nodes']) || !is_array($draft['nodes']) || $draft['nodes'] === []) {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 返回无法解析为流程图'), 'data' => ['raw' => mb_substr($raw, 0, 2000)]]);
        }

        // 校验：role 节点 role_id 必须在角色目录内；flow 节点 flow_id 必须存在
        $validRoleIds = array_column($roles, 'role_id');
        $validFlowIds = array_column($flows, 'flow_id');
        $problems = [];
        foreach ($draft['nodes'] as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string)($node['node_type'] ?? 'role');
            if ($type === 'flow') {
                $fid = (int)($node['flow_id'] ?? 0);
                if (!in_array($fid, $validFlowIds, true)) {
                    $problems[] = '节点' . ($i + 1) . ' 引用了不存在的子流程';
                }
            } else {
                $rid = (int)($node['role_id'] ?? 0);
                if (!in_array($rid, $validRoleIds, true)) {
                    $problems[] = '节点' . ($i + 1) . ' 的 role_id=' . $rid . ' 不存在';
                }
            }
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'draft' => $draft,
                'problems' => $problems,
            ],
        ]);
    }

    /**
     * 画布会话：为流程编排助手/节点助手/节点任务建（或复用）绑定会话
     * POST /agent/api/v1/flow/canvas-session
     *   {flow_id, mode: build|assist|task, node_key?, name?, description?, project_id?}
     *
     * - build：flow_builder 角色，全流 scope（无 node_key）
     * - assist：flow_builder 角色，scope=当前节点+下游
     * - task：节点绑定角色本人，scope 同 assist（仅作上下文注入）
     * flow_id=0 且 mode=build 时自动建草稿流程，返回新 flow_id 供前端载入。
     */
    public function postCanvasSession()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $mode = (string)($data['mode'] ?? 'build');
        if (!in_array($mode, ['build', 'assist', 'task'], true)) {
            $mode = 'build';
        }
        $nodeKey = trim((string)($data['node_key'] ?? ''));

        $svc = new FlowCanvasService();

        // 未保存流程：build 模式自动落草稿，其余模式必须先有流程
        if ($flowId <= 0) {
            if ($mode !== 'build') {
                return $this->fetchJson(['success' => false, 'msg' => __('请先保存流程再使用该模式')]);
            }
            $flowId = $svc->createDraftFlow(
                trim((string)($data['name'] ?? '')),
                (int)($data['project_id'] ?? 0)
            );
        }
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        // 解析目标角色
        $role = null;
        if ($mode === 'task') {
            if ($nodeKey === '') {
                return $this->fetchJson(['success' => false, 'msg' => __('task 模式需要 node_key')]);
            }
            $node = null;
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                if ((string)($n['node_key'] ?? '') === $nodeKey) {
                    $node = $n;
                    break;
                }
            }
            if ($node === null) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
            }
            if ((string)($node['node_type'] ?? 'role') === 'flow') {
                return $this->fetchJson(['success' => false, 'msg' => __('子流程节点不支持节点会话')]);
            }
            $rid = (int)($node['role_id'] ?? 0);
            if ($rid <= 0) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
            }
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if (!$role->getId()
                || (string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
                return $this->fetchJson(['success' => false, 'msg' => __('节点角色不存在或已停用')]);
            }
        } else {
            if ($mode === 'assist' && $nodeKey === '') {
                return $this->fetchJson(['success' => false, 'msg' => __('assist 模式需要 node_key')]);
            }
            if ($mode === 'assist') {
                // 校验节点存在
                $found = false;
                foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                    if ((string)($n['node_key'] ?? '') === $nodeKey) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
                }
            }
            $role = clone $this->roleModel;
            $role->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, 'flow_builder')
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->find()->fetch();
            if (!$role->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('流程生成助手角色未就绪，请先运行模块升级')]);
            }
        }

        $scope = [
            'flow_id' => $flowId,
            'node_key' => $mode === 'build' ? '' : $nodeKey,
        ];
        $contextId = 'flow_canvas:' . $mode . ':' . $flowId . ':' . $nodeKey;

        try {
            $sm = ObjectManager::getInstance(ChatSessionManager::class);
            // 复用：同角色+web 渠道+确定性 context_id 的活跃会话
            $existing = clone ObjectManager::getInstance(AgentChatSession::class);
            $existing->reset()->clearQuery()
                ->where(AgentChatSession::schema_fields_ROLE_ID, $role->getId())
                ->where(AgentChatSession::schema_fields_CHANNEL, AgentChatSession::CHANNEL_WEB)
                ->where(AgentChatSession::schema_fields_CONTEXT_ID, $contextId)
                ->where(AgentChatSession::schema_fields_STATUS, AgentChatSession::STATUS_ACTIVE)
                ->find()->fetch();

            if ($existing->getId()) {
                // 对齐最新 scope（节点可能被重命名/移动）
                $meta = $existing->getMetadata();
                $meta['flow_scope'] = $scope;
                $meta['flow_mode'] = $mode;
                $existing->setMetadata($meta);
                $existing->save();
                $sessionId = (int)$existing->getId();
            } else {
                $session = $sm->createSession(
                    $role,
                    AgentChatSession::CHANNEL_WEB,
                    $contextId,
                    ['flow_scope' => $scope, 'flow_mode' => $mode],
                    [
                        'project_id' => (int)$flow['project_id'],
                        'default_model_code' => $this->pickCanvasModelCode(),
                    ]
                );
                $sessionId = (int)$session->getId();
            }
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('会话创建失败：') . $e->getMessage()]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'session_id' => $sessionId,
                'flow_id' => $flowId,
                'mode' => $mode,
                'node_key' => $nodeKey,
                'role_name' => (string)$role->getData(AgentRole::schema_fields_NAME),
                'flow_name' => (string)$flow['name'],
                'model_code' => $this->pickCanvasModelCode(),
            ],
        ]);
    }

    /**
     * 画布会话默认模型：优先本地/网关供应商（magpie/ollama 等），
     * 避免落到密钥失效的云端默认模型；无可用则返回 ''（走全局默认）。
     */
    private function pickCanvasModelCode(): string
    {
        try {
            $model = ObjectManager::getInstance(\Weline\Ai\Model\AiModel::class);
            $rows = $model->reset()
                ->where(\Weline\Ai\Model\AiModel::schema_fields_IS_ACTIVE, 1)
                ->limit(300)
                ->select()->fetchArray();
        } catch (\Throwable) {
            return '';
        }
        $localSuppliers = ['magpie', 'ollama', 'lmstudio', 'vllm', 'workbuddy', 'pollinations', 'ai_work', 'local'];
        $fallback = '';
        $default = '';
        $preferred = '';
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row[\Weline\Ai\Model\AiModel::schema_fields_MODEL_CODE] ?? ''));
            if ($code === '') {
                continue;
            }
            $supplier = strtolower((string)($row[\Weline\Ai\Model\AiModel::schema_fields_SUPPLIER] ?? ''));
            if (in_array($supplier, $localSuppliers, true)) {
                // 已验证可对话的本地模型优先，其次 magpie auto/* 网关模型
                if ($code === 'auto/glm-5.3-flash' || $code === 'glm-5.3-flash') {
                    $preferred = $code;
                    continue;
                }
                if (str_starts_with($code, 'auto/') && $fallback === '') {
                    $fallback = $code;
                }
                continue;
            }
            if ((int)($row[\Weline\Ai\Model\AiModel::schema_fields_IS_DEFAULT] ?? 0) === 1 && $default === '') {
                $default = $code;
            }
        }
        if ($preferred !== '') {
            return $preferred;
        }
        return $fallback !== '' ? $fallback : $default;
    }

    /**
     * 节点提示词 AI 优化：prompt-engineer 改写节点 prompt_override（不落库，前端回填编辑）
     * POST /agent/api/v1/flow/node-optimize {flow_id,node_key,instruction?,model_code?}
     */
    public function postNodeOptimize()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $nodeKey = trim((string)($data['node_key'] ?? ''));
        if ($flowId <= 0 || $nodeKey === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('flow_id/node_key 必填')]);
        }

        $svc = new \Weline\Agent\Service\FlowCanvasService();
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $node = null;
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') === $nodeKey) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
        }

        // 角色默认提示词作为优化基线
        $rolePrompt = '';
        $rid = (int)($node['role_id'] ?? 0);
        if ($rid > 0) {
            $role = clone $this->roleModel;
            $role->clearData()->load($rid)->fetch();
            if ($role->getId()) {
                $rolePrompt = (string)$role->getData(AgentRole::schema_fields_SYSTEM_PROMPT);
            }
        }
        $current = trim((string)($node['prompt_override'] ?? ''));
        $base = $current !== '' ? $current : $rolePrompt;
        $instruction = trim((string)($data['instruction'] ?? ''));
        $nodeDesc = '节点「' . ($node['label'] ?? $nodeKey) . '」'
            . ' 类型=' . (string)($node['node_type'] ?? 'role')
            . ' 输出契约=' . mb_substr((string)($node['output_contract'] ?? ''), 0, 300);

        $aiPrompt = "你是提示词工程专家。请把下面的智能体节点提示词优化为高质量系统提示词。\n"
            . "要求：明确角色职责、输入来源（上游交接/总背景）、产出要求（对齐输出契约）、边界与禁止事项；"
            . "保留原意与专有名词；中文输出；只输出优化后的提示词正文，不要解释。\n\n"
            . "节点信息：{$nodeDesc}\n流程：{$flow['name']}\n"
            . ($instruction !== '' ? "用户额外要求：{$instruction}\n" : '')
            . "\n当前提示词：\n" . ($base !== '' ? $base : '（空，使用角色默认）') . "\n";

        try {
            $params = ['prompt' => $aiPrompt];
            $modelCode = trim((string)($data['model_code'] ?? ''));
            if ($modelCode === '') {
                $modelCode = $this->pickCanvasModelCode();
            }
            if ($modelCode !== '') {
                $params['model_code'] = $modelCode;
            }
            $raw = w_query('ai', 'generateText', $params);
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 优化失败：') . $e->getMessage()]);
        }
        $optimized = is_string($raw) ? trim($raw) : '';
        if ($optimized === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('AI 未返回内容')]);
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'node_key' => $nodeKey,
                'optimized_prompt' => $optimized,
                'base_was_role_default' => $current === '',
            ],
        ]);
    }

    /**
     * 节点下达任务：把指令派给节点绑定的角色（AgentTask + 审计）
     * POST /agent/api/v1/flow/node-task {flow_id,node_key,prompt,require_approval?,session_id?}
     */
    public function postNodeTask()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        $flowId = (int)($data['flow_id'] ?? 0);
        $nodeKey = trim((string)($data['node_key'] ?? ''));
        $prompt = trim((string)($data['prompt'] ?? ''));
        if ($flowId <= 0 || $nodeKey === '' || $prompt === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('flow_id/node_key/prompt 必填')]);
        }

        $svc = new \Weline\Agent\Service\FlowCanvasService();
        $flow = $svc->loadFlow($flowId);
        if ($flow === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $node = null;
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') === $nodeKey) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点不存在')]);
        }
        if ((string)($node['node_type'] ?? 'role') === 'flow') {
            return $this->fetchJson(['success' => false, 'msg' => __('子流程节点不支持直接下达任务，请进入子流程操作')]);
        }
        $rid = (int)($node['role_id'] ?? 0);
        if ($rid <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点未绑定角色')]);
        }
        $role = clone $this->roleModel;
        $role->clearData()->load($rid)->fetch();
        if (!$role->getId()
            || (string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
            return $this->fetchJson(['success' => false, 'msg' => __('节点角色不存在或已停用')]);
        }

        $projectId = (int)$flow['project_id'];
        if ($projectId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程未绑定项目，无法派单')]);
        }

        // 任务上下文前缀：节点身份 + 流程背景，保证角色知道自己在链路中的位置
        $nodeLabel = trim((string)($node['label'] ?? '')) !== ''
            ? (string)$node['label'] : $nodeKey;
        $taskPrompt = "【流程节点任务】流程「{$flow['name']}」节点「{$nodeLabel}」(key={$nodeKey}) 下达任务：\n"
            . $prompt;

        $dispatcher = \Weline\Framework\Manager\ObjectManager::getInstance(
            \Weline\Agent\Service\TeamDispatchService::class
        );
        $result = $dispatcher->dispatchForProject(
            $projectId,
            (string)$role->getData(AgentRole::schema_fields_CODE),
            $taskPrompt,
            !empty($data['require_approval']),
            'node',
            'flow:' . $flowId . ':' . $nodeKey,
            trim((string)($node['agent_code'] ?? ''))
        );

        return $this->fetchJson([
            'success' => (bool)($result['success'] ?? false),
            'msg' => $result['success'] ? __('任务已下达') : (string)($result['error'] ?? __('派单失败')),
            'data' => $result,
        ]);
    }

    /**
     * 删除流程：POST /agent/api/v1/flow/delete {flow_id, with_assets?}
     * 级联：节点产物按 with_assets 双路径（级联删除 / 保留+孤儿快照），
     * 执行日志（run/node_run）一律随流程删除。
     */
    public function postDelete()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        $withAssets = !empty($data['with_assets']);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        $flowName = (string)$flow->getData(AgentFlow::schema_fields_NAME);
        $lifecycle = ObjectManager::getInstance(\Weline\Agent\Service\AssetLifecycleService::class);
        // 顺序硬约束：先按 run 清单处理产物（依赖 ref_id='{run_id}:{node_key}' 解析），再删 run，最后删流程行
        $assets = $lifecycle->handleFlowDeleted($flowId, $withAssets, $flowName !== '' ? $flowName : ('#' . $flowId));
        $runs = $lifecycle->cascadeFlowRuns($flowId);
        $flow->delete();

        return $this->fetchJson([
            'success' => true,
            'msg' => __('流程已删除'),
            'data' => ['assets' => $assets, 'runs' => $runs],
        ]);
    }

    /**
     * 复制流程：POST /agent/api/v1/flow/duplicate {flow_id}
     * 同项目内克隆 graph_json，名称加「（副本）」，状态回到 draft。
     */
    public function postDuplicate()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $src = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$src->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }
        // 先把源字段读进局部变量：flowModel->clearData() 会清空共享数据存储，
        // 若 $src 与模型共用存储，后建 $copy 会把 $src 的 name/graph 一并抹掉
        $srcProjectId = (int)$src->getData(AgentFlow::schema_fields_PROJECT_ID);
        $srcName = (string)$src->getData(AgentFlow::schema_fields_NAME);
        $srcDesc = (string)$src->getData(AgentFlow::schema_fields_DESCRIPTION);
        $srcGraph = (string)$src->getData(AgentFlow::schema_fields_GRAPH_JSON);

        $copy = $this->flowModel->clearData();
        $copy->setData(AgentFlow::schema_fields_PROJECT_ID, $srcProjectId);
        $copy->setData(AgentFlow::schema_fields_NAME, mb_substr($srcName . '（副本）', 0, 255));
        $copy->setData(AgentFlow::schema_fields_DESCRIPTION, $srcDesc);
        $copy->setData(AgentFlow::schema_fields_GRAPH_JSON, $srcGraph);
        $copy->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $copy->setData(AgentFlow::schema_fields_VERSION, 1);
        $copy->save();

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已复制'),
            'data' => ['flow_id' => (int)$copy->getId(), 'version' => 1],
        ]);
    }

    /**
     * 导出流程：GET /agent/api/v1/flow/export?id=
     * 返回可分享的 JSON 文本（weline-flow/1），含 name/description/graph。
     */
    public function getExport()
    {
        $flowId = (int)$this->request->getParam('id', 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        return $this->fetchJson(['success' => true, 'data' => $this->exportPayload($flow)]);
    }

    /** 导出载荷（getExport / getShare 共用）：format=weline-flow/1 */
    private function exportPayload(AgentFlow $flow): array
    {
        $graph = $this->decodeGraph((string)$flow->getData(AgentFlow::schema_fields_GRAPH_JSON));

        return [
            'format' => 'weline-flow/1',
            'exported_at' => time(),
            'name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
            'description' => (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION),
            'graph' => $graph,
        ];
    }

    /**
     * 导入流程：POST /agent/api/v1/flow/import
     * body = 导出 JSON（或 {name,description,graph}）。节点 role_id/flow_id 按本机环境原样保留；
     * 导入后为 draft 状态，需在画布复核角色/子流程引用后启用。
     */
    public function postImport()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];

        // 兼容直接粘贴导出文本：body 可能是 {"format":"weline-flow/1",...} 或内嵌 data
        $graph = $data['graph'] ?? null;
        if (!is_array($graph) && isset($data['data']['graph']) && is_array($data['data']['graph'])) {
            $graph = $data['data']['graph'];
            $data = $data['data'];
        }

        return $this->fetchJson($this->createFlowFromPayload($data));
    }

    /**
     * 校验导出载荷并落库为 draft 流程（postImport / postImportUrl / 分享安装共用）。
     * @return array{success:bool,msg?:string,data?:array}
     */
    private function createFlowFromPayload(array $data): array
    {
        $graph = $data['graph'] ?? null;
        $format = (string)($data['format'] ?? '');
        if ($format !== '' && $format !== 'weline-flow/1') {
            return ['success' => false, 'msg' => __('不支持的流程格式：') . $format];
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            $name = __('导入的流程');
        }
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        if ($nodes === []) {
            return ['success' => false, 'msg' => __('流程至少需要一个节点')];
        }

        $graphJson = json_encode([
            'nodes' => $nodes,
            'edges' => is_array($graph['edges'] ?? null) ? $graph['edges'] : [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $flow = $this->flowModel->clearData();
        $flow->setData(AgentFlow::schema_fields_PROJECT_ID, 0); // 导入默认全局流程，画布内可改项目
        $flow->setData(AgentFlow::schema_fields_NAME, mb_substr($name, 0, 255));
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, trim((string)($data['description'] ?? '')));
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, (string)$graphJson);
        $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        $flow->save();

        return [
            'success' => true,
            'msg' => __('已导入'),
            'data' => ['flow_id' => (int)$flow->getId(), 'version' => 1],
        ];
    }

    /**
     * 开启/关闭流程分享：POST /agent/api/v1/flow/share
     * body = {flow_id, revoke?}。返回 share_token 与可复制的安装链接。
     */
    public function postShare()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $flowId = (int)($data['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程 ID 无效')]);
        }
        $flow = $this->flowModel->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('流程不存在')]);
        }

        if (!empty($data['revoke'])) {
            (clone $this->flowModel)
                ->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_FLOW_ID, (int)$flow->getId())
                ->update([AgentFlow::schema_fields_SHARE_TOKEN => null])
                ->fetch();
            $flow->setData(AgentFlow::schema_fields_SHARE_TOKEN, null);
            return $this->fetchJson(['success' => true, 'msg' => __('已关闭分享'), 'data' => ['shared' => false]]);
        }

        // 幂等：已开启则复用原令牌，分享链接不漂移
        $token = trim((string)$flow->getData(AgentFlow::schema_fields_SHARE_TOKEN));
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $flow->setData(AgentFlow::schema_fields_SHARE_TOKEN, $token);
            $flow->save();
        }

        return $this->fetchJson([
            'success' => true,
            'msg' => __('已开启分享'),
            'data' => [
                'shared' => true,
                'share_token' => $token,
                'install_url' => '/agent/frontend/flow?share=' . $token,
            ],
        ]);
    }

    /**
     * 按分享令牌取流程导出载荷：GET /agent/api/v1/flow/share?token=
     */
    public function getShare()
    {
        $token = trim((string)$this->request->getParam('token', ''));
        if ($token === '' || strlen($token) > 64) {
            return $this->fetchJson(['success' => false, 'msg' => __('分享令牌无效')]);
        }
        $flow = clone $this->flowModel;
        $flow->reset()->clearQuery()
            ->where(AgentFlow::schema_fields_SHARE_TOKEN, $token)
            ->find()->fetch();
        if (!$flow->getId()) {
            return $this->fetchJson(['success' => false, 'msg' => __('分享不存在或已关闭')]);
        }

        return $this->fetchJson(['success' => true, 'data' => $this->exportPayload($flow)]);
    }

    /**
     * 从 URL 安装流程：POST /agent/api/v1/flow/import-url
     * body = {url}。支持两类：
     *  1) 站内分享链接 /agent/frontend/flow?share=<token>（直接解析令牌，不走 HTTP）
     *  2) 任意 http(s) URL 指向的流程 JSON（weline-flow/1 或 {name,description,graph}）
     */
    public function postImportUrl()
    {
        $body = $this->request->getBodyParams();
        $data = is_string($body) ? json_decode($body, true) : $body;
        $data = is_array($data) ? $data : [];
        $url = trim((string)($data['url'] ?? ''));
        if ($url === '') {
            return $this->fetchJson(['success' => false, 'msg' => __('请提供流程 URL')]);
        }

        // 站内分享链接：?share= / ?share_token= 参数直接命中令牌
        $shareToken = $this->extractShareToken($url);
        if ($shareToken !== null) {
            $flow = clone $this->flowModel;
            $flow->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_SHARE_TOKEN, $shareToken)
                ->find()->fetch();
            if (!$flow->getId()) {
                return $this->fetchJson(['success' => false, 'msg' => __('分享不存在或已关闭')]);
            }
            return $this->fetchJson($this->createFlowFromPayload($this->exportPayload($flow)));
        }

        $remote = $this->fetchRemoteFlowJson($url);
        if (!$remote['ok']) {
            return $this->fetchJson(['success' => false, 'msg' => $remote['msg']]);
        }
        $payload = json_decode($remote['body'], true);
        if (!is_array($payload)) {
            return $this->fetchJson(['success' => false, 'msg' => __('URL 内容不是合法 JSON')]);
        }
        // 兼容 API 信封 {success,data:{...}}（如本站 /flow/export 输出）
        if (isset($payload['data']) && is_array($payload['data'])
            && (isset($payload['data']['graph']) || isset($payload['data']['format']))) {
            $payload = $payload['data'];
        }

        return $this->fetchJson($this->createFlowFromPayload($payload));
    }

    /** 从分享链接中提取令牌；非分享链接返回 null。 */
    private function extractShareToken(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['query'])) {
            return null;
        }
        parse_str((string)$parts['query'], $query);
        $token = trim((string)($query['share'] ?? $query['share_token'] ?? ''));
        return $token !== '' && strlen($token) <= 64 ? $token : null;
    }

    /**
     * 服务端拉取远程流程 JSON（绕开浏览器 CORS）。仅 http/https，限大小与超时。
     * @return array{ok:bool,msg?:string,body?:string}
     */
    private function fetchRemoteFlowJson(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return ['ok' => false, 'msg' => __('仅支持 http/https 链接')];
        }

        $maxBytes = 2 * 1024 * 1024;
        $received = 0;
        $buf = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'WelineAgent/1.0 flow-import',
            CURLOPT_HTTPHEADER => ['Accept: application/json, text/plain, */*'],
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$received, &$buf, $maxBytes) {
                $received += strlen($chunk);
                if ($received > $maxBytes) {
                    return 0;
                }
                $buf .= $chunk;
                return strlen($chunk);
            },
        ]);
        $execOk = curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($execOk === false || $errno !== 0) {
            return ['ok' => false, 'msg' => __('URL 拉取失败：') . curl_strerror($errno)];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'msg' => __('URL 返回 HTTP ') . $httpCode];
        }
        if ($received > $maxBytes) {
            return ['ok' => false, 'msg' => __('URL 内容超过 2MB 上限')];
        }

        return ['ok' => true, 'body' => $buf];
    }

    /** @return array{nodes?:array,edges?:array} */
    private function decodeGraph(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : ['nodes' => [], 'edges' => []];
    }
}
