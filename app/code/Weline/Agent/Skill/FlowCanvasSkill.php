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
                    'enum' => ['overview', 'node_detail', 'roles', 'patch'],
                    'description' => (string)__('操作类型：overview=流程全貌 node_detail=节点详情 roles=可用角色目录 patch=应用 ops 补丁'),
                ],
                'flow_id' => ['type' => 'integer', 'description' => (string)__('流程ID（scope 会话可省略）')],
                'node_key' => ['type' => 'string', 'description' => (string)__('node_detail 目标节点 key')],
                'ops' => [
                    'type' => 'array',
                    'description' => (string)__('patch 操作列表，单次 ≤30 条。元素：{action:add_node,after?,node:{node_type:role|flow,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,agent_code,model_code}} / {action:update_node,node_key,fields:{label,prompt_override,output_contract,role_id,flow_id,node_type,agent_code,model_code,inspect_interval}} / {action:delete_node,node_key} / {action:move_node,node_key,after} / {action:add_edge,from_node_key,to_node_key,data_type?} / {action:remove_edge,from_node_key,to_node_key} / {action:set_flow,name?,description?,status?}'),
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
        if ($flowId <= 0 && $action !== 'roles') {
            return SkillResult::error('缺少 flow_id（会话未绑定流程画布）');
        }

        return match ($action) {
            'overview' => $this->actionOverview($svc, $flowId, $scope),
            'node_detail' => $this->actionNodeDetail($svc, $flowId, $params, $scope),
            'roles' => $this->actionRoles($svc),
            'patch' => $this->actionPatch($svc, $flowId, $params, $scope),
            default => SkillResult::error('未知 action: ' . $action),
        };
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
            return SkillResult::error('流程不存在: ' . $flowId);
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
            return SkillResult::error('流程不存在: ' . $flowId);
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

    private function actionPatch(FlowCanvasService $svc, int $flowId, array $params, array $scope): SkillResult
    {
        $ops = $params['ops'] ?? null;
        if (!is_array($ops) || $ops === []) {
            return SkillResult::error('缺少 ops 数组');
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
}
