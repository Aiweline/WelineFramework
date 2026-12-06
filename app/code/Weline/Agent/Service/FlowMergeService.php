<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程合并/拆解服务（R274）
 *
 * 合并语义（v1 串行拓扑）：
 *   - 各源流程节点按给定顺序首尾串联成一条链；
 *   - 同一角色（role_id）在多流程重复出现 = 角色重叠——重叠节点合并为首次出现处
 *     （保留首次的 prompt_override/label），用户仅需被提示，无需决策；
 *   - 牵头人（lead_role_id）：无重叠时必须由用户指定（或超时后按最优解=首个流程
 *     首个节点的角色）；有重叠时最优解默认首个重叠角色；
 *   - 源流程转 disabled（不删除，留痕可回查），名字加 [已合并] 前缀；
 *   - 定时拆除：context.flow_id 指向任一源流程的启用中调度任务一律 disabled
 *     （合并产物不继承定时——用户明确要求「合并肯定不能自己定时跑」）。
 *
 * 拆解语义（合并逆操作）：
 *   - 从源流程摘出指定 node_key 子集生成独立子流程（子链内部顺序保持原序串联）；
 *   - 源流程摘除这些节点并重连剩余链（两边都为空则报错）；
 *   - 子流程可独立设置牵头人与定时（schedule），由询问流程或调用方决定。
 */
class FlowMergeService
{
    public const TIMEOUT_SECONDS = 300; // 用户决策询问默认 5 分钟超时

    private function canvas(): FlowCanvasService
    {
        return ObjectManager::getInstance(FlowCanvasService::class);
    }

    /* ================= 分析 ================= */

    /**
     * 载入并校验待合并流程集。返回 [ok, flows|error]。
     * flows[] = {flow_id,name,status,graph,lead_role_id,node_role_ids}
     */
    public function loadFlows(array $flowIds): array
    {
        $flowIds = array_values(array_unique(array_map('intval', $flowIds)));
        if (count($flowIds) < 2) {
            return [false, '合并至少需要 2 个流程'];
        }
        $flows = [];
        foreach ($flowIds as $fid) {
            $flow = $this->canvas()->loadFlow($fid);
            if ($flow === null) {
                return [false, '流程不存在: #' . $fid];
            }
            $nodes = (array)($flow['graph']['nodes'] ?? []);
            if ($nodes === []) {
                return [false, '流程「' . $flow['name'] . '」(#' . $fid . ') 没有节点，无法合并'];
            }
            $flow['node_role_ids'] = array_values(array_filter(array_map(
                static fn($n) => (int)($n['role_id'] ?? 0),
                $nodes
            )));
            $flow['lead_role_id'] = (int)$flow['model']->getData(AgentFlow::schema_fields_LEAD_ROLE_ID);
            $flows[] = $flow;
        }
        // 项目边界：同项目才能合并
        $pids = array_unique(array_map(static fn($f) => (int)$f['project_id'], $flows));
        if (count($pids) > 1) {
            return [false, '所选流程分属不同项目，不能跨项目合并'];
        }
        return [true, $flows];
    }

    /**
     * 重叠分析：多个流程里都出现的角色。
     * 返回 {overlap_role_ids, overlap_roles:[{role_id,name,code,flow_ids}], candidates:[{role_id,name,code,reason}]}
     * candidates = 牵头人候选（重叠角色优先，其后各流程首节点角色去重）。
     */
    public function analyzeOverlap(array $flows): array
    {
        $seen = [];   // role_id => [flow_id,...]
        $firstRole = []; // flow_index => role_id（首节点角色）
        foreach ($flows as $i => $flow) {
            $firstRole[$i] = 0;
            foreach ((array)$flow['graph']['nodes'] as $n) {
                $rid = (int)($n['role_id'] ?? 0);
                if ($rid <= 0) {
                    continue;
                }
                if ($firstRole[$i] === 0) {
                    $firstRole[$i] = $rid;
                }
                $seen[$rid][] = (int)$flow['flow_id'];
            }
        }
        $overlap = [];
        foreach ($seen as $rid => $fids) {
            if (count(array_unique($fids)) > 1) {
                $overlap[$rid] = array_values(array_unique($fids));
            }
        }
        $catalog = $this->roleNames(array_keys($seen));
        $overlapRoles = [];
        foreach ($overlap as $rid => $fids) {
            $overlapRoles[] = [
                'role_id' => $rid,
                'name' => $catalog[$rid]['name'] ?? ('角色#' . $rid),
                'code' => $catalog[$rid]['code'] ?? '',
                'flow_ids' => $fids,
            ];
        }
        $candidates = [];
        foreach ($overlapRoles as $o) {
            $candidates[] = [
                'role_id' => $o['role_id'],
                'name' => $o['name'],
                'code' => $o['code'],
                'reason' => '重叠角色（多个流程都有它，合并后天然居中协调）',
                'recommended' => true,
            ];
        }
        foreach ($firstRole as $i => $rid) {
            if ($rid <= 0 || isset($overlap[$rid])) {
                continue;
            }
            if (array_filter($candidates, static fn($c) => (int)$c['role_id'] === $rid)) {
                continue;
            }
            $candidates[] = [
                'role_id' => $rid,
                'name' => $catalog[$rid]['name'] ?? ('角色#' . $rid),
                'code' => $catalog[$rid]['code'] ?? '',
                'reason' => '「' . $flows[$i]['name'] . '」的首节点角色',
                'recommended' => false,
            ];
        }
        // 真机体验补漏（2026-12-05）：牵头人候选必须覆盖合并图上的全部角色——
        // 原实现只给「重叠角色+各流程首节点」，非首节点角色（如 B 流程第二棒编辑）
        // 无入口可选，用户想让它牵头只能干瞪眼。其余节点角色按并入序补录。
        $already = [];
        foreach ($candidates as $c) {
            $already[(int)$c['role_id']] = true;
        }
        foreach ($flows as $flow) {
            foreach ((array)$flow['graph']['nodes'] as $n) {
                $rid = (int)($n['role_id'] ?? 0);
                if ($rid <= 0 || isset($already[$rid])) {
                    continue;
                }
                $already[$rid] = true;
                $candidates[] = [
                    'role_id' => $rid,
                    'name' => $catalog[$rid]['name'] ?? ('角色#' . $rid),
                    'code' => $catalog[$rid]['code'] ?? '',
                    'reason' => '「' . $flow['name'] . '」的节点角色',
                    'recommended' => false,
                ];
            }
        }
        return [
            'overlap_role_ids' => array_map('intval', array_keys($overlap)),
            'overlap_roles' => $overlapRoles,
            'candidates' => $candidates,
        ];
    }

    /** 最优解牵头人：有重叠取首个重叠角色；无重叠取首个流程首节点角色 */
    public function optimalLeadRoleId(array $flows, array $analysis): int
    {
        if (($analysis['overlap_role_ids'] ?? []) !== []) {
            return (int)$analysis['overlap_role_ids'][0];
        }
        foreach ((array)($flows[0]['graph']['nodes'] ?? []) as $n) {
            $rid = (int)($n['role_id'] ?? 0);
            if ($rid > 0) {
                return $rid;
            }
        }
        return 0;
    }

    /* ================= 合并执行 ================= */

    /**
     * 执行合并（确定性，不经过 LLM）。
     * @param array $flowIds 源流程ID（顺序=串联顺序）
     * @param int   $leadRoleId 牵头角色（0=自动最优解）
     * @param string $name 新流程名（空=自动「甲+乙」）
     * @return array{success:bool,error?:string,flow_id?:int,...}
     */
    public function merge(array $flowIds, int $leadRoleId = 0, string $name = ''): array
    {
        [$ok, $flowsOrErr] = $this->loadFlows($flowIds);
        if (!$ok) {
            return ['success' => false, 'error' => (string)$flowsOrErr];
        }
        $flows = $flowsOrErr;
        $analysis = $this->analyzeOverlap($flows);
        if ($leadRoleId <= 0) {
            $leadRoleId = $this->optimalLeadRoleId($flows, $analysis);
        }

        // 串联节点：按 flows 顺序拼接，重叠角色去重（保留首次出现）
        $nodes = [];
        $nodeKeySeen = [];
        $roleSeen = [];
        $droppedOverlap = [];
        $catalog = [];
        foreach ($flows as $fi => $flow) {
            foreach ((array)$flow['graph']['nodes'] as $ni => $node) {
                $rid = (int)($node['role_id'] ?? 0);
                if ($rid > 0 && isset($roleSeen[$rid])) {
                    // 角色重叠合并：跳到首次出现节点，不重复占位
                    $droppedOverlap[] = [
                        'role_id' => $rid,
                        'flow_id' => (int)$flow['flow_id'],
                        'merged_into_node' => $roleSeen[$rid],
                    ];
                    continue;
                }
                $base = 'm' . ($fi + 1) . '_' . (string)($node['node_key'] ?? ('n' . ($ni + 1)));
                $key = $base;
                $suffix = 2;
                while (isset($nodeKeySeen[$key])) {
                    $key = $base . '_' . $suffix++;
                }
                $nodeKeySeen[$key] = true;
                if ($rid > 0) {
                    $roleSeen[$rid] = $key;
                }
                $copy = $node;
                $copy['node_key'] = $key;
                $copy['x'] = null; // 坐标清空让前端自动布局
                $copy['y'] = null;
                $nodes[] = $copy;
            }
        }
        // 串行链边
        $edges = [];
        for ($i = 0; $i < count($nodes) - 1; $i++) {
            $edges[] = [
                'from_node_key' => $nodes[$i]['node_key'],
                'to_node_key' => $nodes[$i + 1]['node_key'],
                'data_type' => 'text',
            ];
        }

        if ($name === '') {
            $parts = array_map(static fn($f) => (string)$f['name'], $flows);
            $name = mb_substr(implode('+', $parts), 0, 100);
        }

        // 建新流程
        try {
            $newId = $this->canvas()->createDraftFlow($name, (int)$flows[0]['project_id']);
            // 注意：ObjectManager::getInstance 是共享单例——持有跨操作必须用 clone，
            // 否则后续 load 会把同一对象刷成别的行（实证：源流程停用写到了新流程上）
            $model = (clone ObjectManager::getInstance(AgentFlow::class))->reset();
            $model->clearData()->load($newId)->fetch();
            $graph = $this->canvas()->normalizeGraphShape(['nodes' => $nodes, 'edges' => $edges]);
            $model->setGraph($graph);
            $model->setData(AgentFlow::schema_fields_LEAD_ROLE_ID, $leadRoleId > 0 ? $leadRoleId : null);
            $model->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE);
            $srcNames = implode('、', array_map(static fn($f) => '「' . $f['name'] . '」#' . $f['flow_id'], $flows));
            $model->setData(AgentFlow::schema_fields_DESCRIPTION, '由流程合并而来：' . $srcNames);
            $model->save();
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => '合并流程创建失败: ' . $e->getMessage()];
        }

        // 源流程转 disabled + 标注（clone 隔离单例别名——不用 $flow['model'] 引用）
        foreach ($flows as $flow) {
            try {
                $m = (clone ObjectManager::getInstance(AgentFlow::class))->reset();
                $m->clearData()->load((int)$flow['flow_id'])->fetch();
                if (!$m->getId()) {
                    continue;
                }
                $m->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_DISABLED);
                $oldName = (string)$m->getData(AgentFlow::schema_fields_NAME);
                if (!str_starts_with($oldName, '[已合并]')) {
                    $m->setData(AgentFlow::schema_fields_NAME, mb_substr('[已合并]' . $oldName, 0, 120));
                }
                $m->setData(AgentFlow::schema_fields_DESCRIPTION,
                    trim((string)$m->getData(AgentFlow::schema_fields_DESCRIPTION))
                    . "\n[合并记录] " . date('Y-m-d H:i') . ' 已并入流程 #' . $newId . '「' . $name . '」');
                $m->save();
            } catch (\Throwable) {
            }
        }

        // 拆定时：凡 context.flow_id 指向源流程的启用调度一律禁用
        $disabledSchedules = $this->disableSchedulesOfFlows(array_map(static fn($f) => (int)$f['flow_id'], $flows));

        return [
            'success' => true,
            'flow_id' => $newId,
            'name' => $name,
            'lead_role_id' => $leadRoleId,
            'node_count' => count($nodes),
            'overlap_roles' => $analysis['overlap_roles'],
            'overlap_merged' => $droppedOverlap,
            'disabled_source_flows' => array_map(static fn($f) => (int)$f['flow_id'], $flows),
            'disabled_schedules' => $disabledSchedules,
        ];
    }

    /** 禁用绑定指定流程的启用中调度任务；返回处理清单 */
    public function disableSchedulesOfFlows(array $flowIds): array
    {
        $out = [];
        foreach ($flowIds as $fid) {
            try {
                $rows = (clone ObjectManager::getInstance(AgentSchedule::class))
                    ->reset()->clearQuery()
                    ->where(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED)
                    ->select()->fetchArray();
                foreach ((array)$rows as $row) {
                    $ctx = json_decode((string)($row[AgentSchedule::schema_fields_CONTEXT] ?? ''), true);
                    $hit = is_array($ctx) && (int)($ctx['flow_id'] ?? 0) === (int)$fid;
                    // 兼容历史调度：flow_id 只写在 prompt 里（与 getFlows 同口径）
                    if (!$hit && preg_match('/flow_id\s*=\s*(\d+)/', (string)($row[AgentSchedule::schema_fields_PROMPT] ?? ''), $m2)) {
                        $hit = (int)$m2[1] === (int)$fid;
                    }
                    if (!$hit) {
                        continue;
                    }
                    $sid = (int)$row[AgentSchedule::schema_fields_SCHEDULE_ID];
                    try {
                        // clone 隔离共享单例（循环内逐行写必须独立实例）
                        $m = (clone ObjectManager::getInstance(AgentSchedule::class))->reset();
                        $m->clearData()->load($sid)->fetch();
                        if ($m->getId()) {
                            $m->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_DISABLED);
                            $m->setData(AgentSchedule::schema_fields_DESCRIPTION,
                                trim((string)$m->getData(AgentSchedule::schema_fields_DESCRIPTION))
                                . "\n[自动停用] 流程合并不继承定时（" . date('Y-m-d H:i') . '）');
                            $m->save();
                            $out[] = [
                                'schedule_id' => $sid,
                                'name' => (string)$row[AgentSchedule::schema_fields_NAME],
                                'flow_id' => (int)$fid,
                            ];
                        }
                    } catch (\Throwable) {
                    }
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /* ================= 拆解执行 ================= */

    /**
     * 拆解：从源流程摘出 nodeKeys 生成独立子流程。
     * @param array $opts lead_role_id/schedule_cron（空=不定时）/name
     */
    public function split(int $flowId, array $nodeKeys, array $opts = []): array
    {
        $flow = $this->canvas()->loadFlow($flowId);
        if ($flow === null) {
            return ['success' => false, 'error' => '流程不存在: #' . $flowId];
        }
        $nodeKeys = array_values(array_unique(array_map('strval', $nodeKeys)));
        $nodes = (array)$flow['graph']['nodes'];
        $byKey = [];
        foreach ($nodes as $n) {
            $byKey[(string)$n['node_key']] = $n;
        }
        foreach ($nodeKeys as $k) {
            if (!isset($byKey[$k])) {
                return ['success' => false, 'error' => '节点不存在: ' . $k];
            }
        }
        $picked = [];
        $remain = [];
        foreach ($nodes as $n) {
            if (in_array((string)$n['node_key'], $nodeKeys, true)) {
                $picked[] = $n;
            } else {
                $remain[] = $n;
            }
        }
        if ($remain === []) {
            return ['success' => false, 'error' => '不能拆走全部节点——那等于整个流程独立，直接用原流程即可'];
        }

        $leadRoleId = (int)($opts['lead_role_id'] ?? 0);
        if ($leadRoleId <= 0) {
            foreach ($picked as $n) {
                if ((int)($n['role_id'] ?? 0) > 0) {
                    $leadRoleId = (int)$n['role_id'];
                    break;
                }
            }
        }
        $name = trim((string)($opts['name'] ?? ''));
        if ($name === '') {
            $name = mb_substr((string)$flow['name'] . '·拆分子流程', 0, 110);
        }

        // 子流程节点重编号串联
        $subNodes = [];
        foreach ($picked as $i => $n) {
            $copy = $n;
            $copy['node_key'] = 's1_n' . ($i + 1);
            $copy['x'] = null;
            $copy['y'] = null;
            $subNodes[] = $copy;
        }
        $subEdges = [];
        for ($i = 0; $i < count($subNodes) - 1; $i++) {
            $subEdges[] = ['from_node_key' => $subNodes[$i]['node_key'], 'to_node_key' => $subNodes[$i + 1]['node_key'], 'data_type' => 'text'];
        }
        try {
            $newId = $this->canvas()->createDraftFlow($name, (int)$flow['project_id']);
            $model = (clone ObjectManager::getInstance(AgentFlow::class))->reset();
            $model->clearData()->load($newId)->fetch();
            $model->setGraph($this->canvas()->normalizeGraphShape(['nodes' => $subNodes, 'edges' => $subEdges]));
            $model->setData(AgentFlow::schema_fields_LEAD_ROLE_ID, $leadRoleId > 0 ? $leadRoleId : null);
            $model->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE);
            $model->setData(AgentFlow::schema_fields_DESCRIPTION,
                '自流程 #' . $flowId . '「' . $flow['name'] . '」拆解独立（节点：' . implode('、', $nodeKeys) . '）');
            $model->save();
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => '子流程创建失败: ' . $e->getMessage()];
        }

        // 源流程摘除节点重连（clone 隔离单例别名——不能用 $flow['model']，
        // 那是 loadFlow 时代的共享对象，此时已装载成子流程的数据）
        try {
            $srcModel = (clone ObjectManager::getInstance(AgentFlow::class))->reset();
            $srcModel->clearData()->load($flowId)->fetch();
            if ($srcModel->getId()) {
                $reEdges = [];
                for ($i = 0; $i < count($remain) - 1; $i++) {
                    $reEdges[] = ['from_node_key' => $remain[$i]['node_key'], 'to_node_key' => $remain[$i + 1]['node_key'], 'data_type' => 'text'];
                }
                $srcModel->setGraph($this->canvas()->normalizeGraphShape(['nodes' => $remain, 'edges' => $reEdges]));
                $srcModel->save();
            }
        } catch (\Throwable) {
        }

        // 可选：子流程定时
        $schedule = null;
        $cron = trim((string)($opts['schedule_cron'] ?? ''));
        if ($cron !== '') {
            if (!AgentSchedule::validateCronExpr($cron)) {
                return ['success' => false, 'error' => 'cron 表达式非法: ' . $cron . '（子流程已创建 #' . $newId . '，定时未设置）', 'flow_id' => $newId];
            }
            $schedule = $this->createFlowSchedule($newId, $name, $leadRoleId, $cron);
        }

        return [
            'success' => true,
            'flow_id' => $newId,
            'name' => $name,
            'lead_role_id' => $leadRoleId,
            'node_count' => count($subNodes),
            'source_flow_id' => $flowId,
            'source_remaining_nodes' => count($remain),
            'schedule' => $schedule,
        ];
    }

    /** 为流程建定时调度（context.flow_id 绑定，与 postSchedule 同口径） */
    public function createFlowSchedule(int $flowId, string $name, int $leadRoleId, string $cron): ?array
    {
        if ($leadRoleId <= 0) {
            return null;
        }
        try {
            $m = (clone ObjectManager::getInstance(AgentSchedule::class))->reset();
            $m->clearData();
            $m->setData(AgentSchedule::schema_fields_ROLE_ID, $leadRoleId);
            $m->setData(AgentSchedule::schema_fields_NAME, mb_substr('定时·' . $name, 0, 240));
            $m->setData(AgentSchedule::schema_fields_DESCRIPTION, '拆解子流程定时触发（自动创建）');
            $m->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
            $m->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, $cron);
            $m->setData(AgentSchedule::schema_fields_PROMPT, '请按你的职责推进本流程的工作。');
            $m->setContext(['flow_id' => $flowId]);
            $m->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED);
            $m->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, 0);
            $m->save();
            // 首次 next_run_at 计算
            $m->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $m->calculateNextRun());
            $m->save();
            return [
                'schedule_id' => (int)$m->getId(),
                'cron' => $cron,
                'next_run_at' => (int)$m->getData(AgentSchedule::schema_fields_NEXT_RUN_AT),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /* ================= 工具 ================= */

    private function roleNames(array $roleIds): array
    {
        $out = [];
        foreach (array_filter(array_map('intval', $roleIds)) as $rid) {
            try {
                $r = (clone ObjectManager::getInstance(AgentRole::class))->reset();
                $r->clearData()->load($rid)->fetch();
                if ($r->getId()) {
                    $out[$rid] = [
                        'name' => (string)$r->getData(AgentRole::schema_fields_NAME),
                        'code' => (string)$r->getData(AgentRole::schema_fields_CODE),
                    ];
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }
}
