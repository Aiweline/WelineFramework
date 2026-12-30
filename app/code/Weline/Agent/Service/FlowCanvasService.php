<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentFlowRun;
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
            'source_template_id' => (int)$flow->getData(AgentFlow::schema_fields_SOURCE_TEMPLATE_ID),
            'has_unresolved_vars' => (int)$flow->getData(AgentFlow::schema_fields_HAS_UNRESOLVED_VARS),
            'vars_json' => $flow->getVarsJson(),
            'graph' => $this->normalizeGraphShape($graph),
            'model' => $flow,
        ];
    }

    /**
     * BUG-271/BUG-294：run_id/flow_id 混淆矫正教学（双技能共用唯一出处）。
     * 数字恰为已知 run_id 时输出区分教学；否则指明合法发现通道。
     */
    public function flowNotFoundMessage(int $flowId): string
    {
        try {
            $rows = (clone ObjectManager::getInstance(AgentFlowRun::class))
                ->reset()->clearQuery()
                ->where(AgentFlowRun::schema_fields_RUN_ID, $flowId)
                ->limit(1)
                ->select()->fetchArray();
            $row = is_array($rows[0] ?? null) ? $rows[0] : null;
            if ($row !== null) {
                $realFlowId = (int)($row[AgentFlowRun::schema_fields_FLOW_ID] ?? 0);
                return '流程不存在: ' . $flowId . '。注意：' . $flowId . ' 是运行ID（run_id，属于流程#' . $realFlowId . '）不是流程ID——'
                    . '查询该运行进度改用 flow_id=' . $realFlowId . ' action=status；要启动新运行也用 flow_id=' . $realFlowId . '。';
            }
        } catch (\Throwable) {
        }
        return '流程不存在: ' . $flowId . '。先用 flow.canvas(action=list) 发现可用流程拿到正确 flow_id 再重试。';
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
                // 节点技能覆盖：空数组=沿用角色；非空=本节点工具面覆盖角色清单
                'skill_codes' => self::normalizeSkillCodes($node['skill_codes'] ?? null),
                // 巡检间隔三态（2026-12-05 流程韧性立法）：null=自动（系统默认节奏）、
                // 显式 0=不巡检、>0=自定义秒数。缺省不得落 0——0 是「显式关闭」语义
                'inspect_interval' => isset($node['inspect_interval']) && is_numeric($node['inspect_interval'])
                    ? max(0, min(2592000, (int)$node['inspect_interval'])) : null,
                // 节点迭代预算（轮，0/null=默认 30，上限 50；FlowRunner 执行端读取）
                'max_iterations' => isset($node['max_iterations']) && is_numeric($node['max_iterations'])
                    ? max(0, min(50, (int)$node['max_iterations'])) : null,
                'requires_input' => !empty($node['requires_input']) ? 1 : 0,
                'input_prompt' => mb_substr(trim((string)($node['input_prompt'] ?? '')), 0, 500),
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
            // 兼容化石边键 from/to（前端历史版本写入形态）——读入即归一为
            // 规范键，避免整边被过滤后误触发按序补链重构非线性图拓扑
            $from = (string)($edge['from_node_key'] ?? $edge['from'] ?? '');
            $to = (string)($edge['to_node_key'] ?? $edge['to'] ?? '');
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
                // BUG-163 配套：补链边必须带 data_type——缺字段的边二次归一化时被
                // 上方循环补默认值，输出不再等于输入，归一化幂等性破损
                //（净态零变化比对永不命中，autosave 版本膨胀死灰复燃）
                $edges[] = ['from_node_key' => $nodes[$i]['node_key'], 'to_node_key' => $nodes[$i + 1]['node_key'], 'data_type' => 'text'];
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
            $needInput = !empty($n['requires_input']) ? ' ⚠需输入' : '';
            $lines[] = sprintf('%d. %s%s %s [%s] 契约:%s%s',
                $i + 1, $key, $mark, $title, $roleTxt, $contract, $needInput);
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
                      'prompt_override', 'output_contract', 'inspect_interval', 'max_iterations',
                      'requires_input', 'input_prompt', 'x', 'y'] as $f) {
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
                if ($f === 'requires_input') {
                    $v = !empty($v) ? '1（启动前需向用户收集 input_prompt 描述的信息）' : '0';
                }
                $out[] = "  {$f}: {$v}";
            }
            $out[] = '可修改字段（patch ops.update_node.fields）：label/role_id/flow_id/node_type/agent_code/model_code/prompt_override/output_contract/skill_codes/inspect_interval/max_iterations/requires_input/input_prompt';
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
            . $this->overview($flow, $mode === self::MODE_TASK ? null : $scope) . "\n";
        if ($mode === self::MODE_TASK && $nodeKey !== '') {
            // 角色对话设计修复（2026-11-26 用户指出）：角色必须知道自己这一环
            // 的运行状态、下游节点在干嘛、派出/收到的工单态势，否则对话脱离实际
            $ctx .= $this->runtimeStateSection($flow, $nodeKey) . "\n";
        }
        $ctx .= '修改画布统一走 flow.canvas 工具（patch ops），不要口头描述改动代替实际调用。';
        return $ctx;
    }

    /**
     * task 模式运行态势注入：本环节点状态 + 全链各节点实时状态 + 角色相关工单。
     * 数据来自最近一次运行（活跃则实时，终态则为最近结果）；无运行时明确说明，不伪造。
     */
    public function runtimeStateSection(array $flow, string $nodeKey): string
    {
        try {
            return $this->buildRuntimeStateSection($flow, $nodeKey);
        } catch (\Throwable) {
            return '';
        }
    }

    private function buildRuntimeStateSection(array $flow, string $nodeKey): string
    {
        $flowId = (int)($flow['flow_id'] ?? 0);
        if ($flowId <= 0) {
            return '';
        }
        $lines = [];
        $lines[] = '【运行态势·实时注入】以下是流程最近一次运行的真实状态，回答用户时必须以此为准，禁止凭印象编造进度。';

        // 最近一次运行
        $runRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowRun::class))
            ->reset()->clearQuery()
            ->where(\Weline\Agent\Model\AgentFlowRun::schema_fields_FLOW_ID, $flowId)
            ->order(\Weline\Agent\Model\AgentFlowRun::schema_fields_RUN_ID, 'DESC')
            ->limit(1)
            ->select()->fetchArray();
        $runRow = is_array($runRows) ? array_values($runRows) : [];
        if ($runRow === [] || !is_array($runRow[0] ?? null) || (int)($runRow[0][\Weline\Agent\Model\AgentFlowRun::schema_fields_RUN_ID] ?? 0) <= 0) {
            $lines[] = '本流程还没有任何运行记录。';
        } else {
            $r = $runRow[0];
            $runId = (int)$r[\Weline\Agent\Model\AgentFlowRun::schema_fields_RUN_ID];
            $runStatus = (string)$r[\Weline\Agent\Model\AgentFlowRun::schema_fields_STATUS];
            $started = (int)($r['created_time'] ?? 0);
            $age = $started > 0 ? max(0, time() - $started) : 0;
            $lines[] = '运行 #' . $runId . ' 状态=' . $runStatus . '，启动于 ' . $this->fmtAge($age) . '前。';

            // 节点状态表（按 graph 顺序，标注本环/上下游关系）
            $nrRows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentFlowNodeRun::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_RUN_ID, $runId)
                ->order(\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_RUN_ID, 'ASC')
                ->select()->fetchArray();
            $nrRows = is_array($nrRows) ? $nrRows : [];
            $byKey = [];
            foreach ($nrRows as $row) {
                $byKey[(string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_NODE_KEY] ?? '')] = $row;
            }

            $scopeDown = $this->scopeKeys($flow['graph'], $nodeKey) ?: [];
            $now = time();
            $lines[] = '全链状态（★=你这一环 ↓=你的下游）：';
            foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
                $key = (string)($n['node_key'] ?? '');
                $label = trim((string)($n['label'] ?? '')) !== '' ? trim((string)$n['label']) : $key;
                $mark = $key === $nodeKey ? '★' : (in_array($key, $scopeDown, true) && $key !== $nodeKey ? '↓' : '·');
                $row = $byKey[$key] ?? null;
                if ($row === null) {
                    $lines[] = sprintf('  %s %s（%s）：未执行/排队中', $mark, $label, $key);
                    continue;
                }
                $st = (string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STATUS] ?? '');
                $stTime = (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_STARTED_TIME] ?? 0);
                $finTime = (int)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_FINISHED_TIME] ?? 0);
                $dur = $stTime > 0 ? (($finTime > 0 ? $finTime : $now) - $stTime) : 0;
                $piece = sprintf('  %s %s（%s）：%s，耗时 %s', $mark, $label, $key, $st, $this->fmtAge(max(0, $dur)));
                $out = trim((string)($row[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_OUTPUT] ?? ''));
                if ($out !== '' && in_array($st, ['done', 'failed'], true)) {
                    $piece .= '；产出/结果：' . mb_substr(preg_replace('/\s+/u', ' ', $out), 0, 120);
                }
                $lines[] = $piece;
            }

            // 本环详情：输入（任务）摘要
            $selfRow = $byKey[$nodeKey] ?? null;
            if ($selfRow !== null) {
                $inSum = trim((string)($selfRow[\Weline\Agent\Model\AgentFlowNodeRun::schema_fields_INPUT_SUMMARY] ?? ''));
                if ($inSum !== '') {
                    $lines[] = '你这一环收到的任务输入（摘要）：' . mb_substr(preg_replace('/\s+/u', ' ', $inSum), 0, 200);
                }
            }
        }

        // 角色工单态势：本节点角色相关的未结工单 + 近 24h 失败单
        $roleId = 0;
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if ((string)($n['node_key'] ?? '') === $nodeKey) {
                $roleId = (int)($n['role_id'] ?? 0);
                break;
            }
        }
        if ($roleId > 0) {
            $lines[] = $this->ticketLines($roleId);
        }
        return implode("\n", array_filter($lines, static fn($l) => $l !== ''));
    }

    /** 角色相关工单行：未结（派出+收到）与近 24h 失败/卡死 */
    private function ticketLines(int $roleId): string
    {
        try {
            $open = ['queued', 'running', 'awaiting_approval'];
            $rows = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentTask::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $roleId)
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_STATUS, $open, 'IN')
                ->order(\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(6)
                ->select()->fetchArray();
            $rows = is_array($rows) ? $rows : [];
            // 派出的未结工单（created_by 本角色）
            $rows2 = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentTask::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_CREATED_BY_ID, $roleId)
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_STATUS, $open, 'IN')
                ->order(\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(6)
                ->select()->fetchArray();
            $rows2 = is_array($rows2) ? $rows2 : [];
            // 近 24h 失败单，暴露卡死没人管的执行失败
            $rows3 = (clone ObjectManager::getInstance(\Weline\Agent\Model\AgentTask::class))
                ->reset()->clearQuery()
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_ASSIGNEE_ROLE_ID, $roleId)
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_STATUS, ['failed'], 'IN')
                ->where(\Weline\Agent\Model\AgentTask::schema_fields_CREATED_TIME, time() - 86400, '>')
                ->order(\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID, 'DESC')
                ->limit(4)
                ->select()->fetchArray();
            $rows3 = is_array($rows3) ? $rows3 : [];

            $out = [];
            $now = time();
            $fmt = static function (array $row, string $dir) use ($now): string {
                $id = (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID] ?? 0);
                $st = (string)($row[\Weline\Agent\Model\AgentTask::schema_fields_STATUS] ?? '');
                $ct = (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_CREATED_TIME] ?? 0);
                $age = $ct > 0 ? max(0, $now - $ct) : 0;
                $p = trim((string)($row[\Weline\Agent\Model\AgentTask::schema_fields_PROMPT] ?? ''));
                $p = mb_substr(preg_replace('/\s+/u', ' ', $p), 0, 60);
                return '#' . $id . '（' . $dir . '，' . $st . '，' . sprintf('%d分钟前', (int)floor($age / 60)) . '）' . $p;
            };
            foreach ($rows as $row) {
                if (is_array($row) && (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID] ?? 0) > 0) {
                    $out[] = '  收到待处理 ' . $fmt($row, '交办给你');
                }
            }
            foreach ($rows2 as $row) {
                if (is_array($row) && (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID] ?? 0) > 0) {
                    $ar = (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_ASSIGNEE_ROLE_ID] ?? 0);
                    if ($ar !== $roleId) {
                        $out[] = '  派出未结 ' . $fmt($row, '你派出');
                    }
                }
            }
            foreach ($rows3 as $row) {
                if (is_array($row) && (int)($row[\Weline\Agent\Model\AgentTask::schema_fields_TASK_ID] ?? 0) > 0) {
                    $out[] = '  失败单 ' . $fmt($row, '失败');
                }
            }
            if ($out === []) {
                return '【工单态势】当前没有与你相关的未结/失败工单。';
            }
            return "【工单态势】与你相关的工单（回答前先正视这些，特别是失败/卡死单）：\n" . implode("\n", array_slice($out, 0, 10));
        } catch (\Throwable) {
            return '';
        }
    }

    private function fmtAge(int $seconds): string
    {
        if ($seconds < 90) {
            return $seconds . ' 秒';
        }
        if ($seconds < 5400) {
            return floor($seconds / 60) . ' 分钟';
        }
        return round($seconds / 3600, 1) . ' 小时';
    }

    /**
     * 应用结构化补丁。ops 支持：
     *  - add_node {after?, node:{node_type,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,max_iterations,agent_code,model_code}}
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
            // BUG-294：写路径同样给 run_id 混淆教学（该出口喂给 flow.canvas 写操作）
            return ['ok' => false, 'msg' => $this->flowNotFoundMessage($flowId)];
        }
        if ($ops === [] || count($ops) > self::MAX_OPS) {
            return ['ok' => false, 'msg' => 'ops 为空或超过 ' . self::MAX_OPS . ' 条'];
        }
        $scope = $this->scopeKeys($flow['graph'], $scopeNodeKey);
        $graph = $flow['graph'];
        $nodes = (array)$graph['nodes'];
        $edges = (array)$graph['edges'];
        $ops = $this->presignBatchNodeKeys($ops, $nodes);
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

    /**
     * BUG-334（2026-12-03 R209）：同批 add_node 缺省 node_key 预签序键 n1/n2/...
     *
     * 病灶实证（sess2725 用户「建一个两节点流程」iteration-cap 全灭）：模型的自然
     * 命名先验就是 n1/n2——ops[0] 不给 key（系统原生成 node_xxxxxxxx 随机 key），
     * ops[1] 天真 after=n1 引用必炸「after 节点不存在」，教学化错误也没救回模型
     * （重试回归畸形缺 ops 三连）。批量执行顺序应用语义下，同批引用前序新建节点
     * 是唯一自然用法，随机 key 等于结构性拒绝服务。
     *
     * 立法：add_node 不显式给 key 时按 op 位置预签 n{opIdx+1}（与画布既有 key、
     * 同批显式 key、同批已签 key 冲突则沿数值递增避让）——序键与模型先验同构，
     * after=n1/edge 引用同批节点零教学零重写自然命中。显式 key 契约完全不变。
     *
     * @param array<int,mixed> $ops
     * @param array<int,array<string,mixed>> $nodes 当前画布节点
     * @return array<int,mixed>
     */
    private function presignBatchNodeKeys(array $ops, array $nodes): array
    {
        $taken = [];
        foreach ($nodes as $n) {
            $k = trim((string)($n['node_key'] ?? ''));
            if ($k !== '') {
                $taken[$k] = true;
            }
        }
        foreach ($ops as $op) {
            if (is_array($op) && ($op['action'] ?? '') === 'add_node') {
                $k = trim((string)($op['node']['node_key'] ?? ''));
                if ($k !== '') {
                    $taken[$k] = true;
                }
            }
        }
        foreach ($ops as $idx => $op) {
            if (!is_array($op) || ($op['action'] ?? '') !== 'add_node') {
                continue;
            }
            $node = is_array($op['node'] ?? null) ? $op['node'] : [];
            if (trim((string)($node['node_key'] ?? '')) !== '') {
                continue;
            }
            $n = $idx + 1;
            do {
                $key = 'n' . $n;
                $n++;
            } while (isset($taken[$key]));
            $taken[$key] = true;
            $node['node_key'] = $key;
            $op['node'] = $node;
            $ops[$idx] = $op;
        }
        return $ops;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function normalizeSkillCodes(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $code) {
            $c = strtolower(trim((string)$code));
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }

        return $out;
    }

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
            // BUG-334：常规路径已被 presignBatchNodeKeys 预签序键（n1/n2/...），
            // 此随机兜底仅防御直接调用 opAddNode 的非标准路径。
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
                // BUG-311（2026-12-03）+ BUG-334（2026-12-03）：教学化错误更新为序键契约——
                // 同批 add_node 不显式给 key 时已按 op 位置预签 n1/n2/...（presignBatchNodeKeys），
                // 走到这里说明引用的 key 既不在画布也不在任何 add_node 的序键/显式键覆盖范围，
                // 属于真正幻觉引用（如引用超出本批序位或不存在的既有节点）。
                return ['ok' => false, 'msg' => "after 节点 {$after} 不存在。链式引用规则：①引用同批新增节点用其序键 n1/n2/...（按 ops 顺序）或显式 node.node_key；②引用既有节点用画布已有 key；③省略 after 则节点按 ops 数组顺序自动串链。当前已有节点 key：" . implode(', ', array_map(fn($n) => (string)($n['node_key'] ?? '?'), $nodes))];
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
            'skill_codes' => self::normalizeSkillCodes($node['skill_codes'] ?? null),
            // 三态同 normalizeGraphShape：缺省 null=自动巡检节奏
            'inspect_interval' => isset($node['inspect_interval']) && is_numeric($node['inspect_interval'])
                ? max(0, min(2592000, (int)$node['inspect_interval'])) : null,
            'max_iterations' => isset($node['max_iterations']) && is_numeric($node['max_iterations'])
                ? max(0, min(50, (int)$node['max_iterations'])) : null,
            'requires_input' => !empty($node['requires_input']) ? 1 : 0,
            'input_prompt' => mb_substr(trim((string)($node['input_prompt'] ?? '')), 0, 500),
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
                    'prompt_override', 'output_contract', 'inspect_interval', 'max_iterations',
                    'requires_input', 'input_prompt', 'skill_codes'];
        $n = $nodes[$idx];
        foreach ($fields as $f => $v) {
            if (!in_array($f, $allowed, true)) {
                continue;
            }
            if ($f === 'skill_codes') {
                $v = self::normalizeSkillCodes($v);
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
                // 三态：null/空串=自动（删键语义），数值按秒 clamp
                $v = ($v === null || $v === '') ? null : max(0, min(2592000, (int)$v));
            }
            if ($f === 'max_iterations') {
                $v = ($v === null || $v === '') ? null : max(0, min(50, (int)$v));
            }
            if ($f === 'requires_input') {
                $v = !empty($v) ? 1 : 0;
            }
            if ($f === 'input_prompt') {
                $v = mb_substr(trim((string)$v), 0, 500);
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
                return ['ok' => false, 'msg' => "after 节点 {$after} 不存在。当前已有节点 key：" . implode(', ', array_map(fn($n) => (string)($n['node_key'] ?? '?'), $nodes))];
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
