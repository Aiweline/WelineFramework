<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 流程画布助手种子：flow_builder 角色 + flow.canvas 技能
 *
 * 角色挂 ops_controller 下；技能 class_name 指向 FlowCanvasSkill（薄适配层，
 * 实际读写走 FlowCanvasService::applyOps，作用域由会话 metadata.flow_scope 强制）。
 * 幂等：按 code 查存在则对齐关键字段，不覆盖用户改动（提示词/上级仅在空时回填）。
 */
final class FlowBuilderSeeder
{
    public const ROLE_CODE = 'flow_builder';
    public const SKILL_CODE = 'flow.canvas';

    private const ROLE_NAME = '流程生成助手';
    private const ROLE_DESC = '智能体编排助手：在流程画布上读写节点与连线（flow_scope 限定范围）';
    private const ROLE_PROMPT = '你是智能体流程编排助手（flow_builder，流程生成助手）。用户在流程画布上和你共建工作流。你的画布上下文已注入系统提示（流程全貌/作用域说明），修改画布统一走 flow.canvas 工具：action=overview 看全貌、node_detail 看节点详情、roles 看可用角色目录、patch 应用 ops 补丁（add_node/update_node/delete_node/move_node/add_edge/remove_edge/set_flow）。规则：1) 改动前先 overview 或依据注入的全貌确认现状，需要字段细节再 node_detail；2) 只使用 roles 返回的真实 role_id，不要编造；3) 节点 prompt_override 要写清任务目标、输入来源（上游交接）和产出要求（对齐 output_contract）；4) 默认串行链，按业务顺序组织；5) 每次 patch 后简要说明改了什么节点；6) 最高优先级——任何画布修改必须实际调用 flow.canvas 工具完成，禁止只用文字声称「已修改/已完成」而不发起工具调用；只有工具返回成功后才可以告诉用户变更完成，工具报错或被拒时如实转述原因。你当前的可写范围由服务端 flow_scope 强制限定：全流会话可改整个流程，节点助手会话只能改当前节点及其下游——越权会被拒绝，被拒时如实告知用户建议去对应节点打开助手。';

    public function ensure(): void
    {
        $this->ensureSkill();
        $this->ensureRole();
    }

    /** flow.canvas 工具的 LLM 参数 schema（与 FlowCanvasSkill::getParameters 同口径） */
    private static function skillParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['overview', 'node_detail', 'roles', 'patch'],
                    'description' => '操作类型：overview=流程全貌 node_detail=节点详情 roles=可用角色目录 patch=应用 ops 补丁',
                ],
                'flow_id' => ['type' => 'integer', 'description' => '流程ID（scope 会话可省略）'],
                'node_key' => ['type' => 'string', 'description' => 'node_detail 目标节点 key'],
                'ops' => [
                    'type' => 'array',
                    'description' => 'patch 操作列表，单次 ≤30 条。元素：{action:add_node,after?,node:{node_type:role|flow,role_id|flow_id,label,prompt_override,output_contract,inspect_interval,agent_code,model_code}} / {action:update_node,node_key,fields:{label,prompt_override,output_contract,role_id,flow_id,node_type,agent_code,model_code,inspect_interval}} / {action:delete_node,node_key} / {action:move_node,node_key,after} / {action:add_edge,from_node_key,to_node_key,data_type?} / {action:remove_edge,from_node_key,to_node_key} / {action:set_flow,name?,description?,status?}',
                    'items' => ['type' => 'object'],
                ],
            ],
            'required' => ['action'],
        ];
    }

    private function ensureSkill(): void
    {
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, self::SKILL_CODE)
            ->find()->fetch();
        $now = time();
        if (!$skill->getId()) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, self::SKILL_CODE);
            $skill->setData(AgentSkill::schema_fields_NAME, '流程画布');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '读取/编排流程画布：overview 全貌、node_detail 节点详情、roles 角色目录、patch 应用 ops 补丁（受会话 flow_scope 限制）');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowCanvasSkill');
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode(self::skillParameters(), JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        // 已存在：对齐 class_name/激活态/参数 schema（防类改名或早期占位行失效），其余不覆盖
        $dirty = false;
        if ((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME) !== 'Weline\\Agent\\Skill\\FlowCanvasSkill') {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, 'Weline\\Agent\\Skill\\FlowCanvasSkill');
            $dirty = true;
        }
        if ((int)$skill->getData(AgentSkill::schema_fields_IS_ACTIVE) !== 1) {
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $dirty = true;
        }
        // 参数 schema 与 canonical 不一致时对齐（早期占位行只有裸字段，无 ops 说明）
        if ($skill->getParameters() !== self::skillParameters()) {
            $skill->setParameters(self::skillParameters());
            $dirty = true;
        }
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    private function ensureRole(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        // 上级：挂到 ops_controller（不存在则留空）
        $parentId = 0;
        try {
            $parent = clone $prototype;
            $parent->reset()->clearQuery()
                ->where(AgentRole::schema_fields_CODE, 'ops_controller')
                ->find()->fetch();
            if ($parent->getId()) {
                $parentId = (int)$parent->getData(AgentRole::schema_fields_ROLE_ID);
            }
        } catch (\Throwable) {
        }

        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, self::ROLE_CODE)
            ->find()->fetch();

        $now = time();
        if (!$role->getId()) {
            $role = clone $prototype;
            $role->reset()->clearQuery();
            $role->setData(AgentRole::schema_fields_CODE, self::ROLE_CODE);
            $role->setData(AgentRole::schema_fields_NAME, self::ROLE_NAME);
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, self::ROLE_PROMPT);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, self::ROLE_DESC);
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode([self::SKILL_CODE], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-graph-outline');
            // 复用通用对话 agent 壳（与 general 同 agent_code）
            $role->setData(AgentRole::schema_fields_AGENT_CODE, 'chat_agent');
            if ($parentId > 0) {
                $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
            }
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
            return;
        }

        // 已存在：补齐 skills/agent_code/上级（仅在缺失时回填）
        $dirty = false;
        $skills = $role->getSkills();
        if (!in_array(self::SKILL_CODE, $skills, true)) {
            $role->setSkills(array_values(array_unique(array_merge($skills, [self::SKILL_CODE]))));
            $dirty = true;
        }
        if (trim((string)$role->getData(AgentRole::schema_fields_AGENT_CODE)) === '') {
            $role->setData(AgentRole::schema_fields_AGENT_CODE, 'chat_agent');
            $dirty = true;
        }
        if ($parentId > 0 && (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID) <= 0) {
            $role->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $parentId);
            $dirty = true;
        }
        if ((string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $dirty = true;
        }
        if ($dirty) {
            $role->setData('updated_at', $now);
            $role->save();
        }
    }
}
