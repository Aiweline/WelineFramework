<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程画布服务：画布会话（flow_architect / 节点助手 / 节点任务）的读写与作用域控制
 *
 * 职责：
 * - graph 载入/规范化/持久化（与 Api/V1/Flow::postSave 同口径）
 * - 作用域解析：node_key 为空 = 全图（生成模式）；否则 = 该节点 + 所有下游节点
 *   （边可达集），上级/无关节点一律禁止修改
 * - applyOps：结构化补丁（add/update/delete/move_node、add/remove_edge、set_flow）
 * - promptContext/overview/nodeDetail：注入系统提示词与 flow.canvas 工具返回
 */
class FlowCanvasService
{
    public const MODE_BUILD = 'build';    // 全图生成/编排
    public const MODE_ASSIST = 'assist';  // 节点助手：可改当前节点+下游
    public const MODE_TASK = 'task';      // 任务下达：会话角色=节点角色，仅注入上下文

    private const MAX_NODES = 60;
    private const MAX_OPS = 30;

    /** 载入流程（含解码 graph）；不存在返回 null */
    public function loadFlow(int $flowId): ?array
    {
        if ($flowId <= 0) {
            return null;
        }
        try {
            $flow = ObjectManager::getInstance(AgentFlow::class);
        } catch (\Throwable) {
            $flow = new AgentFlow();
        }
        $flow->clearData()->load($flowId)->fetch();
        if (!$flow->getId()) {
            return null;
        }
        $graph = $flow->getGraph();
        return [
            'flow_id' => (int)$flow->getId(),
            'project_id' => (int)$flow->getData(AgentFlow::schema_fields_PROJECT_ID),
            'name' => (string)$flow->getData(AgentFlow::schema_fields_NAME),
            'description' => (string)$flow->getData(AgentFlow::schema_fields_DESCRIPTION),
            'status' => (string)$flow->getData(AgentFlow::schema_fields_STATUS),
            'version' => (int)$flow->getData(AgentFlow::schema_fields_VERSION),
            'graph' => $this->normalizeGraphShape($graph),
            'model' => $flow,
        ];
    }

    /** 新建空画布流程（草稿），供画布会话落点 */
    public function createDraftFlow(string $name, int $projectId = 0): int
    {
        $name = trim($name);
        if ($name === '') {
            $name = '未命名流程';
        }
        $flow = ObjectManager::getInstance(AgentFlow::class);
        $flow->clearData();
        $flow->setData(AgentFlow::schema_fields_PROJECT_ID, max(0, $projectId));
        $flow->setData(AgentFlow::schema_fields_NAME, mb_substr($name, 0, 120));
        $flow->setData(AgentFlow::schema_fields_DESCRIPTION, '');
        $flow->setData(AgentFlow::schema_fields_GRAPH_JSON, json_encode(['nodes' => [], 'edges' => []], JSON_UNESCAPED_UNICODE));
        $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DRAFT);
        $flow->setData(AgentFlow::schema_fields_VERSION, 1);
        $flow->save();
        return (int)$flow->getId();
    }

    /** graph 形状规整：nodes/edges 数组化，节点补默认字段 */
    public function normalizeGraphShape(array $graph): array
    {
        $nodes = [];
        foreach ((array)($graph['nodes'] ?? []) as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = trim((string)($node['node_key'] ?? ''));
            if ($key === '') {
                $key = 'node_' . ($i + 1);
            }
            $type = (string)($node['node_type'] ?? 'role');
            $nodes[] = [
                'node_key' => $key,
                'node_type' => $type === 'flow' ? 'flow' : 'role',
                'role_id' => (int)($node['role_id'] ?? 0),
                'flow_id' => (int)($node['flow_id'] ?? 0),
                'agent_code' => trim((string)($node['agent_code'] ?? '')),
                'model_code' => trim((string)($node['model_code'] ?? '')),
                'prompt_override' => (string)($node['prompt_override'] ?? ''),
                'output_contract' => trim((string)($node['output_contract'] ?? '')) !== ''
                    ? trim((string)$node['output_contract'])
                    : FlowLintService::DEFAULT_OUTPUT_CONTRACT,
                'label' => trim((string)($node['label'] ?? '')),
                'inspect_interval' => max(0, min(2592000, (int)($node['inspect_interval'] ?? 0))),
                'x' => isset($node['x']) && is_numeric($node['x']) ? (float)$node['x'] : null,
                'y' => isset($node['y']) && is_numeric($node['y']) ? (float)$node['y'] : null,
            ];
        }
        $validKeys = array_column($nodes, 'node_key');
        $edges = [];
        foreach ((array)($graph['edges'] ?? []) as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = (string)($edge['from_node_key'] ?? '');
            $to = (string)($edge['to_node_key'] ?? '');
            if (!in_array($from, $validKeys, true) || !in_array($to, $validKeys, true) || $from === $to) {
                continue;
            }
            $dt = strtolower(trim((string)($edge['data_type'] ?? 'text')));
            $edges[] = [
                'from_node_key' => $from,
                'to_node_key' => $to,
                'data_type' => in_array($dt, ['text', 'json', 'file', 'link', 'any'], true) ? $dt : 'text',
            ];
        }
        // 无边时按节点顺序补链（与 postSave 口径一致）
        if ($edges === [] && count($nodes) > 1) {
            for ($i = 0; $i < count($nodes) - 1; $i++) {
                $edges[] = ['from_node_key' => $nodes[$i]['node_key'], 'to_node_key' => $nodes[$i + 1]['node_key']];
            }
        }
        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * 作用域节点集合：nodeKey 为空 = 全部（null 返回）；否则 = 该节点 + 边可达下游。
     * 返回 null 表示不限制；返回 array 表示只允许动这些 node_key。
     */
    public function scopeKeys(array $graph, string $nodeKey): ?array
    {
        $nodeKey = trim($nodeKey);
        if ($nodeKey === '') {
            return null;
        }
        $nodes = (array)($graph['nodes'] ?? []);
        $keys = array_column($nodes, 'node_key');
        $idx = array_search($nodeKey, $keys, true);
        if ($idx === false) {
            return []; // 锚点不存在 → 什么都不许改
        }
        // 下游 = nodes 数组中排在锚点之后的节点（执行链语义与 FlowRunner 一致）。
        // 不用边可达性：流程常含 accept→dispatch 汇报回边，按边会把上游误判为下游。
        return array_values(array_slice($keys, (int)$idx));
    }

    /** 节点是否在作用域内 */
    public function inScope(?array $scope, string $nodeKey): bool
    {
        if ($scope === null) {
            return true;
        }
        return in_array($nodeKey, $scope, true);
    }

    /** 角色目录（id → name/code），供概览与校验 */
    public function roleCatalog(): array
    {
        $map = [];
        try {
            $rows = ObjectManager::getInstance(AgentRole::class)->reset()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->limit(200)
                ->select()->fetchArray();
            foreach ((array)$rows as $row) {
                if (is_array($row)) {
                    $id = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? 0);
                    if ($id > 0) {
                        $map[$id] = [
                            'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                            'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                        ];
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $map;
    }

    /** 流程概览文本（注入系统提示词；scope=null 全图，否则只列可见范围并标注禁区） */
    public function overview(array $flow, ?array $scope): string
    {
        $graph = (array)($flow['graph'] ?? []);
        $nodes = (array)($graph['nodes'] ?? []);
        $edges = (array)($graph['edges'] ?? []);
        $roles = $this->roleCatalog();

        $lines = [];
        $lines[] = '【流程画布】name=' . (string)($flow['name'] ?? '')
            . ' flow_id=' . (int)($flow['flow_id'] ?? 0)
            . ' version=' . (int)($flow['version'] ?? 0)
            . ' project_id=' . (int)($flow['project_id'] ?? 0);
        if (trim((string)($flow['description'] ?? '')) !== '') {
            $lines[] = '描述：' . mb_substr((string)$flow['description'], 0, 300);
        }
        if ($nodes === []) {
            $lines[] = '当前画布为空。用 flow.canvas(action=patch) 的 ops 逐个 add_node 搭建节点链；'
                . '每个节点需 node_type/role_id 或 flow_id/label/prompt_override/output_contract。';
            return implode("\n", $lines);
        }

        $scopeSet = $scope === null ? null : array_fill_keys($scope, true);
        $lines[] = '节点清单（#序号 key 名称 [类型/角色] 输出契约）：';
        foreach ($nodes as $i => $n) {
            $key = (string)($n['node_key'] ?? '');
            $inScope = $scopeSet === null || isset($scopeSet[$key]);
            $mark = $inScope ? ' ' : ' 🔒';
            $type = (string)($n['node_type'] ?? 'role');
            if ($type === 'flow') {
                $roleTxt = '子流程#' . (int)($n['flow_id'] ?? 0);
            } else {
                $rid = (int)($n['role_id'] ?? 0);
                $roleTxt = $roles[$rid]['name'] ?? ('role#' . $rid);
            }
            $label = trim((string)($n['label'] ?? ''));
            $title = $label !== '' ? $label : ($type === 'flow' ? '子流程' : $roleTxt);
            $contract = mb_substr((string)($n['output_contract'] ?? ''), 0, 80);
            $lines[] = sprintf('%d. %s%s %s [%s] 契约:%s',
                $i + 1, $key, $mark, $title, $roleTxt, $contract);
        }
        if ($edges !== []) {
            $lines[] = '连线：' . implode(' → ', array_map(
                static fn($e) => ($e['from_node_key'] ?? '?') . '→' . ($e['to_node_key'] ?? '?'),
                $edges
            ));
        }
        if ($scope !== null) {
            $lines[] = '作用域：你只能修改 🔒 之外（可见）的节点及其连线；'
                . '标记 🔒 的上级/无关节点禁止改动。需要调整它们时请用户在对应节点打开助手。';
        }
        $lines[] = '工具：flow.canvas overview=看全貌 node_detail=看节点详情 patch=应用修改 ops lint=体检。';
        return implode("\n", $lines);
    }

    /** 单节点详情（含角色默认提示词摘要、可改字段清单） */
    public function nodeDetail(array $flow, string $nodeKey): string
    {
        $graph = (array)($flow['graph'] ?? []);
        foreach ((array)($graph['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') !== $nodeKey) {
                continue;
            }
            $roles = $this->roleCatalog();
            $out = ['节点详情 ' . $nodeKey . '：'];
            foreach (['node_type', 'role_id', 'flow_id', 'agent_code', 'model_code', 'label',
                      'prompt_override', 'output_contract', 'inspect_interval', 'x', 'y'] as $f) {
                $v = $n[$f] ?? null;
                if ($v === null || $v === '') {
                    continue;
                }
                if ($f === 'role_id') {
                    $v = ((int)$v) . ' ' . ($roles[(int)$v]['name'] ?? '');
                }
                if ($f === 'prompt_override' || $f === 'output_contract') {
                    $v = mb_substr((string)$v, 0, 600);
                }
                $out[] = "  {$f}: {$v}";
            }
            $out[] = '可修改字段（patch ops.update_node.fields）：label/role_id/flow_id/node_type/agent_code/model_code/prompt_override/output_contract/inspect_interval';
            return implode("\n", $out);
        }
        return '节点不存在：' . $nodeKey;
    }

    /** 注入系统提示词的流程上下文（会话 metadata.flow_* 驱动） */
    public function promptContext(int $flowId, string $nodeKey, string $mode): string
    {
        $flow = $this->loadFlow($flowId);
        if ($flow === null) {
            return '';
        }
        $scope = $this->scopeKeys($flow['graph'], $nodeKey);
        if ($mode === '') {
            // flow_scope 语义：无 node_key = 全流编排；有 node_key = 节点助手（当前+下游）
            $mode = $nodeKey === '' ? self::MODE_BUILD : self::MODE_ASSIST;
        }
        $modeText = [
            self::MODE_BUILD => '生成模式：你在为空画布/流程做整体编排，可增删任意节点与连线',
            self::MODE_ASSIST => '节点助手模式：你在节点「' . $nodeKey . '」的上下文中工作，只能修改该节点及其下游节点，禁止触碰上级节点',
            self::MODE_TASK => '任务模式：用户在向节点「' . $nodeKey . '」对应的角色下达任务，请结合节点上下文完成任务',
        ][$mode] ?? ('模式：' . $mode);

        $ctx = "【流程画布会话】{$modeText}\n"
            . $this->overview($flow, $mode === self::MODE_TASK ? null : $scope) . "\n"
            . '修改画布统一走 flow.canvas 工具（patch ops），不要口头描述改动代替实际调用。';
        return $ctx;
    }

    /**
     * 应用结构化补丁。ops 支持：
     *  - add_node {after?, node:{node_type,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,agent_code,model_code}}
     *  - update_node {node_key, fields:{...}}
     *  - delete_node {node_key}
     *  - move_node {node_key, after}（after=null 移到最前）
     *  - add_edge {from_node_key,to_node_key,data_type?} / remove_edge {from_node_key,to_node_key}
     *  - set_flow {name?,description?,status?}
     * @return array{ok:bool,msg:string,version?:int,graph?:array,changes?:list<string>}
     */
    public function applyOps(int $flowId, array $ops, string $scopeNodeKey = ''): array
    {
        $flow = $this->loadFlow($flowId);
        if ($flow === null) {
            return ['ok' => false, 'msg' => '流程不存在'];
        }
        if ($ops === [] || count($ops) > self::MAX_OPS) {
            return ['ok' => false, 'msg' => 'ops 为空或超过 ' . self::MAX_OPS . ' 条'];
        }
        $scope = $this->scopeKeys($flow['graph'], $scopeNodeKey);
        $graph = $flow['graph'];
        $nodes = (array)$graph['nodes'];
        $edges = (array)$graph['edges'];
        $roles = $this->roleCatalog();
        $changes = [];

        foreach ($ops as $opIdx => $op) {
            if (!is_array($op)) {
                return ['ok' => false, 'msg' => "ops[{$opIdx}] 不是对象"];
            }
            $action = (string)($op['action'] ?? '');
            switch ($action) {
                case 'add_node':
                    $r = $this->opAddNode($nodes, $edges, $op, $scope, $roles, $flowId, $changes);
                    break;
                case 'update_node':
                    $r = $this->opUpdateNode($nodes, $op, $scope, $roles, $flowId, $changes);
                    break;
                case 'delete_node':
                    $r = $this->opDeleteNode($nodes, $edges, $op, $scope, $changes);
                    break;
                case 'move_node':
                    $r = $this->opMoveNode($nodes, $edges, $op, $scope, $changes);
                    break;
                case 'add_edge':
                    $r = $this->opAddEdge($edges, $op, $scope, $changes);
                    break;
                case 'remove_edge':
                    $r = $this->opRemoveEdge($edges, $op, $scope, $changes);
                    break;
                case 'set_flow':
                    $r = ['ok' => true, 'flow_patch' => $op];
                    break;
                default:
                    $r = ['ok' => false, 'msg' => "未知 action：{$action}"];
            }
            if (!($r['ok'] ?? false)) {
                return ['ok' => false, 'msg' => "ops[{$opIdx}]({$action}) 失败：" . ($r['msg'] ?? '未知错误')];
            }
            if (isset($r['flow_patch'])) {
                // set_flow 直接落到 flow 模型（在循环后统一保存）
                $flowPatch = $r['flow_patch'];
            }
        }

        if (count($nodes) > self::MAX_NODES) {
            return ['ok' => false, 'msg' => '节点数超过上限 ' . self::MAX_NODES];
        }
        // 节点 key 唯一性兜底
        $keys = array_column($nodes, 'node_key');
        if (count($keys) !== count(array_unique($keys))) {
            return ['ok' => false, 'msg' => '节点 key 重复'];
        }

        // 落库：graph + 可选 flow 字段 + version+1
        $model = $flow['model'];
        $model->setData(AgentFlow::schema_fields_GRAPH_JSON, json_encode(
            ['nodes' => $nodes, 'edges' => $edges],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        if (isset($flowPatch) && is_array($flowPatch)) {
            if (isset($flowPatch['name']) && trim((string)$flowPatch['name']) !== '') {
                $model->setData(AgentFlow::schema_fields_NAME, mb_substr(trim((string)$flowPatch['name']), 0, 120));
                $changes[] = '流程名→' . trim((string)$flowPatch['name']);
            }
            if (isset($flowPatch['description'])) {
                $model->setData(AgentFlow::schema_fields_DESCRIPTION, mb_substr((string)$flowPatch['description'], 0, 500));
            }
            if (isset($flowPatch['status'])) {
                $st = (string)$flowPatch['status'];
                if (in_array($st, [AgentFlow::STATUS_DRAFT, AgentFlow::STATUS_ACTIVE, AgentFlow::STATUS_DISABLED], true)) {
                    $model->setData(AgentFlow::schema_fields_STATUS, $st);
                }
            }
        }
        $model->setData(AgentFlow::schema_fields_VERSION, (int)$flow['version'] + 1);
        $model->save();

        return [
            'ok' => true,
            'msg' => '已应用 ' . count($ops) . ' 个操作，版本 v' . ((int)$flow['version'] + 1),
            'version' => (int)$flow['version'] + 1,
            'changes' => $changes,
            'graph' => ['nodes' => $nodes, 'edges' => $edges],
        ];
    }

    /* ---------------- ops 实现 ---------------- */

    private function findNodeIdx(array $nodes, string $key): int
    {
        foreach ($nodes as $i => $n) {
            if ((string)($n['node_key'] ?? '') === $key) {
                return $i;
            }
        }
        return -1;
    }

    private function opAddNode(array &$nodes, array &$edges, array $op, ?array $scope, array $roles, int $flowId, array &$changes): array
    {
        $node = is_array($op['node'] ?? null) ? $op['node'] : [];
        $type = (string)($node['node_type'] ?? 'role');
        $type = $type === 'flow' ? 'flow' : 'role';
        if ($type === 'flow') {
            $subFlowId = (int)($node['flow_id'] ?? 0);
            if ($subFlowId <= 0 || $subFlowId === $flowId) {
                return ['ok' => false, 'msg' => 'flow 节点需要有效的 flow_id 且不能引用自身'];
            }
            $probe = $this->loadFlow($subFlowId);
            if ($probe === null) {
                return ['ok' => false, 'msg' => "子流程 flow_id={$subFlowId} 不存在"];
            }
        } else {
            $rid = (int)($node['role_id'] ?? 0);
            if ($rid <= 0 || !isset($roles[$rid])) {
                return ['ok' => false, 'msg' => "role 节点需要有效 role_id（可用：" . $this->roleCatalogText($roles) . '）'];
            }
        }
        $key = trim((string)($node['node_key'] ?? ''));
        if ($key === '') {
            $key = 'node_' . substr(md5((string)microtime(true) . random_int(0, 9999)), 0, 8);
        }
        if ($this->findNodeIdx($nodes, $key) >= 0) {
            return ['ok' => false, 'msg' => "node_key {$key} 已存在"];
        }
        // 作用域：新节点挂在边界上也允许（它属于「下游新增」）；after 必须在作用域内
        $after = trim((string)($op['after'] ?? ''));
        $insertIdx = count($nodes);
        // 位置参数优先：position 为 1 起插入位（插入后成为第 N 个节点）
        if (isset($op['position']) && is_numeric($op['position'])) {
            $pos = max(1, min(count($nodes) + 1, (int)$op['position']));
            $insertIdx = $pos - 1;
            if ($scope !== null) {
                $lastInScope = -1;
                foreach ($nodes as $i => $n) {
                    if ($this->inScope($scope, (string)($n['node_key'] ?? ''))) {
                        $lastInScope = $i;
                    }
                }
                // 插入点前驱必须在作用域内（允许插到作用域末尾之后=下游追加）
                if ($insertIdx - 1 > $lastInScope) {
                    return ['ok' => false, 'msg' => '插入位置超出可修改范围（上级节点之前禁止插入）'];
                }
            }
            $after = $insertIdx > 0 ? (string)($nodes[$insertIdx - 1]['node_key'] ?? '') : '';
        } elseif ($after !== '') {
            $ai = $this->findNodeIdx($nodes, $after);
            if ($ai < 0) {
                return ['ok' => false, 'msg' => "after 节点 {$after} 不存在"];
            }
            if (!$this->inScope($scope, $after)) {
                return ['ok' => false, 'msg' => "after 节点 {$after} 不在可修改范围内"];
            }
            $insertIdx = $ai + 1;
        } elseif ($scope !== null && $nodes !== []) {
            // 助手模式追加：只允许挂到作用域内最后一个节点之后
            $lastInScope = -1;
            foreach ($nodes as $i => $n) {
                if ($this->inScope($scope, (string)($n['node_key'] ?? ''))) {
                    $lastInScope = $i;
                }
            }
            if ($lastInScope < 0) {
                return ['ok' => false, 'msg' => '作用域内没有可挂载的节点'];
            }
            $insertIdx = $lastInScope + 1;
            $after = (string)($nodes[$lastInScope]['node_key'] ?? '');
        }

        $newNode = [
            'node_key' => $key,
            'node_type' => $type,
            'role_id' => $type === 'role' ? (int)($node['role_id'] ?? 0) : 0,
            'flow_id' => $type === 'flow' ? (int)($node['flow_id'] ?? 0) : 0,
            'agent_code' => trim((string)($node['agent_code'] ?? '')),
            'model_code' => trim((string)($node['model_code'] ?? '')),
            'prompt_override' => (string)($node['prompt_override'] ?? ''),
            'output_contract' => trim((string)($node['output_contract'] ?? '')) !== ''
                ? trim((string)$node['output_contract']) : FlowLintService::DEFAULT_OUTPUT_CONTRACT,
            'label' => trim((string)($node['label'] ?? '')),
            'inspect_interval' => max(0, min(2592000, (int)($node['inspect_interval'] ?? 0))),
            'x' => null, 'y' => null,
        ];
        array_splice($nodes, $insertIdx, 0, [$newNode]);

        // 连线维护（按插入后位置统一处理）：prev→new→next，原 prev→next 旧边改接
        $prevKey = $insertIdx > 0 ? (string)($nodes[$insertIdx - 1]['node_key'] ?? '') : '';
        $nextNode = $nodes[$insertIdx + 1] ?? null;
        $nextKey = $nextNode ? (string)($nextNode['node_key'] ?? '') : '';
        if ($prevKey !== '' && $nextKey !== '') {
            $edges = array_values(array_filter($edges, static function ($e) use ($prevKey, $nextKey) {
                return !(($e['from_node_key'] ?? '') === $prevKey
                    && ($e['to_node_key'] ?? '') === $nextKey);
            }));
        }
        if ($prevKey !== '') {
            $edges[] = ['from_node_key' => $prevKey, 'to_node_key' => $key, 'data_type' => 'text'];
        }
        if ($nextKey !== '') {
            $edges[] = ['from_node_key' => $key, 'to_node_key' => $nextKey, 'data_type' => 'text'];
        }
        $changes[] = "新增节点 {$key}（{$type}）";
        return ['ok' => true];
    }

    private function opUpdateNode(array &$nodes, array $op, ?array $scope, array $roles, int $flowId, array &$changes): array
    {
        $key = trim((string)($op['node_key'] ?? ''));
        $idx = $this->findNodeIdx($nodes, $key);
        if ($idx < 0) {
            return ['ok' => false, 'msg' => "节点 {$key} 不存在"];
        }
        if (!$this->inScope($scope, $key)) {
            return ['ok' => false, 'msg' => "节点 {$key} 不在可修改范围内"];
        }
        $fields = is_array($op['fields'] ?? null) ? $op['fields'] : [];
        $allowed = ['label', 'role_id', 'flow_id', 'node_type', 'agent_code', 'model_code',
                    'prompt_override', 'output_contract', 'inspect_interval'];
        $n = $nodes[$idx];
        foreach ($fields as $f => $v) {
            if (!in_array($f, $allowed, true)) {
                continue;
            }
            if ($f === 'role_id') {
                $v = (int)$v;
                if ($v > 0 && !isset($roles[$v])) {
                    return ['ok' => false, 'msg' => "role_id={$v} 不存在"];
                }
            }
            if ($f === 'flow_id') {
                $v = (int)$v;
                if ($v > 0) {
                    if ($v === $flowId) {
                        return ['ok' => false, 'msg' => '不能引用自身流程'];
                    }
                    if ($this->loadFlow($v) === null) {
                        return ['ok' => false, 'msg' => "子流程 flow_id={$v} 不存在"];
                    }
                }
            }
            if ($f === 'node_type') {
                $v = $v === 'flow' ? 'flow' : 'role';
            }
            if ($f === 'inspect_interval') {
                $v = max(0, min(2592000, (int)$v));
            }
            $n[$f] = is_string($v) ? trim($v) : $v;
        }
        // 类型一致性：role 节点必须有 role_id；flow 节点必须有 flow_id
        if (($n['node_type'] ?? 'role') === 'flow') {
            if ((int)($n['flow_id'] ?? 0) <= 0) {
                return ['ok' => false, 'msg' => "节点 {$key} 切为 flow 类型但缺 flow_id"];
            }
            $n['role_id'] = 0;
        } else {
            if ((int)($n['role_id'] ?? 0) <= 0) {
                return ['ok' => false, 'msg' => "节点 {$key} 切为 role 类型但缺 role_id"];
            }
            $n['flow_id'] = 0;
        }
        $nodes[$idx] = $n;
        $changes[] = "更新节点 {$key}";
        return ['ok' => true];
    }

    private function opDeleteNode(array &$nodes, array &$edges, array $op, ?array $scope, array &$changes): array
    {
        $key = trim((string)($op['node_key'] ?? ''));
        $idx = $this->findNodeIdx($nodes, $key);
        if ($idx < 0) {
            return ['ok' => false, 'msg' => "节点 {$key} 不存在"];
        }
        if (!$this->inScope($scope, $key)) {
            return ['ok' => false, 'msg' => "节点 {$key} 不在可修改范围内"];
        }
        // 找唯一前驱/后继，删除后前驱→后继重连
        $prev = null;
        $next = null;
        foreach ($edges as $e) {
            if ((string)($e['to_node_key'] ?? '') === $key) {
                $prev = (string)($e['from_node_key'] ?? '');
            }
            if ((string)($e['from_node_key'] ?? '') === $key) {
                $next = (string)($e['to_node_key'] ?? '');
            }
        }
        array_splice($nodes, $idx, 1);
        $edges = array_values(array_filter($edges, static function ($e) use ($key) {
            return (string)($e['from_node_key'] ?? '') !== $key
                && (string)($e['to_node_key'] ?? '') !== $key;
        }));
        if ($prev !== null && $next !== null && $prev !== $next) {
            $edges[] = ['from_node_key' => $prev, 'to_node_key' => $next, 'data_type' => 'text'];
            $changes[] = "删除节点 {$key}（已重连 {$prev}→{$next}）";
        } else {
            $changes[] = "删除节点 {$key}";
        }
        return ['ok' => true];
    }

    private function opMoveNode(array &$nodes, array &$edges, array $op, ?array $scope, array &$changes): array
    {
        $key = trim((string)($op['node_key'] ?? ''));
        $idx = $this->findNodeIdx($nodes, $key);
        if ($idx < 0) {
            return ['ok' => false, 'msg' => "节点 {$key} 不存在"];
        }
        if (!$this->inScope($scope, $key)) {
            return ['ok' => false, 'msg' => "节点 {$key} 不在可修改范围内"];
        }
        $after = trim((string)($op['after'] ?? ''));
        $node = $nodes[$idx];
        array_splice($nodes, $idx, 1);
        if ($after === '') {
            array_unshift($nodes, $node);
        } else {
            $ai = $this->findNodeIdx($nodes, $after);
            if ($ai < 0) {
                return ['ok' => false, 'msg' => "after 节点 {$after} 不存在"];
            }
            if (!$this->inScope($scope, $after)) {
                return ['ok' => false, 'msg' => "after 节点 {$after} 不在可修改范围内"];
            }
            array_splice($nodes, $ai + 1, 0, [$node]);
        }
        // 简化：移动后按节点顺序重建链式边（画布 v1 语义即顺序链）
        $edges = [];
        for ($i = 0; $i < count($nodes) - 1; $i++) {
            $edges[] = [
                'from_node_key' => (string)$nodes[$i]['node_key'],
                'to_node_key' => (string)$nodes[$i + 1]['node_key'],
                'data_type' => 'text',
            ];
        }
        $changes[] = "移动节点 {$key}";
        return ['ok' => true];
    }

    private function opAddEdge(array &$edges, array $op, ?array $scope, array &$changes): array
    {
        $from = trim((string)($op['from_node_key'] ?? ''));
        $to = trim((string)($op['to_node_key'] ?? ''));
        if ($from === '' || $to === '' || $from === $to) {
            return ['ok' => false, 'msg' => 'from/to 无效'];
        }
        if (!$this->inScope($scope, $from) || !$this->inScope($scope, $to)) {
            return ['ok' => false, 'msg' => '连线端点不在可修改范围内'];
        }
        foreach ($edges as $e) {
            if (($e['from_node_key'] ?? '') === $from && ($e['to_node_key'] ?? '') === $to) {
                return ['ok' => true]; // 已存在幂等
            }
        }
        $dt = strtolower(trim((string)($op['data_type'] ?? 'text')));
        $edges[] = [
            'from_node_key' => $from,
            'to_node_key' => $to,
            'data_type' => in_array($dt, ['text', 'json', 'file', 'link', 'any'], true) ? $dt : 'text',
        ];
        $changes[] = "新增连线 {$from}→{$to}";
        return ['ok' => true];
    }

    private function opRemoveEdge(array &$edges, array $op, ?array $scope, array &$changes): array
    {
        $from = trim((string)($op['from_node_key'] ?? ''));
        $to = trim((string)($op['to_node_key'] ?? ''));
        if (!$this->inScope($scope, $from) || !$this->inScope($scope, $to)) {
            return ['ok' => false, 'msg' => '连线端点不在可修改范围内'];
        }
        $before = count($edges);
        $edges = array_values(array_filter($edges, static function ($e) use ($from, $to) {
            return !(($e['from_node_key'] ?? '') === $from && ($e['to_node_key'] ?? '') === $to);
        }));
        if (count($edges) === $before) {
            return ['ok' => false, 'msg' => "连线 {$from}→{$to} 不存在"];
        }
        $changes[] = "删除连线 {$from}→{$to}";
        return ['ok' => true];
    }

    private function roleCatalogText(array $roles): string
    {
        $parts = [];
        foreach ($roles as $id => $r) {
            $parts[] = $id . '=' . ($r['name'] ?? '');
        }
        return implode('、', array_slice($parts, 0, 30));
    }
}
