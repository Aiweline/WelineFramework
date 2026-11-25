<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 角色管理技能种子：role.manage 技能 + flow_builder 授能
 *
 * 节点助手/流程助手可在画布会话中直接创建/更新/启停可复用角色
 * （落库 w_weline_agent_role，双轨归属 project_id：默认挂当前流程项目）。
 * 幂等：技能按 code 对齐，角色 skills 仅在缺失时追加，不覆盖用户改动。
 */
final class RoleManageSeeder
{
    public const SKILL_CODE = 'role.manage';
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\RoleManageSkill';

    private const SKILL_NAME = '角色管理';
    private const SKILL_DESC = '创建/更新/启停可复用智能体角色：list 角色目录、save 新建或更新、toggle 启停（默认归属当前流程项目）';

    /** 与 RoleManageSkill::getParameters 同口径 */
    private static function skillParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['list', 'save', 'toggle'],
                    'description' => '操作：list=角色目录 save=新建/更新角色 toggle=启停角色',
                ],
                'role_id' => ['type' => 'integer', 'description' => 'save 更新/toggle 目标角色ID'],
                'code' => ['type' => 'string', 'description' => '角色代码（小写字母/数字/下划线，创建必填）'],
                'name' => ['type' => 'string', 'description' => '角色名称（创建必填）'],
                'system_prompt' => ['type' => 'string', 'description' => '系统提示词（人设/职责/输出规范）'],
                'description' => ['type' => 'string', 'description' => '角色描述（一句话）'],
                'parent_role_id' => ['type' => 'integer', 'description' => '直接上级角色ID（0=顶层）'],
                'agent_code' => ['type' => 'string', 'description' => '绑定任务型智能体代码（可空）'],
                'skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '授予的技能代码列表'],
                'exec_tier' => ['type' => 'string', 'enum' => ['ask', 'plan', 'code'], 'description' => '默认执行档位'],
                'scope' => ['type' => 'string', 'enum' => ['project', 'global'], 'description' => '角色归属：project=当前流程项目（默认） global=全局复用'],
                'project_id' => ['type' => 'integer', 'description' => '显式指定项目ID（0=全局）'],
                'enabled' => ['type' => 'boolean', 'description' => 'toggle 目标状态'],
            ],
            'required' => ['action'],
        ];
    }

    public function ensure(): void
    {
        $this->ensureSkill();
        $this->ensureFlowBuilderGrant();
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
            $skill->setData(AgentSkill::schema_fields_NAME, self::SKILL_NAME);
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, self::SKILL_DESC);
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode(self::skillParameters(), JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        $dirty = false;
        if ((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME) !== self::SKILL_CLASS) {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
            $dirty = true;
        }
        if ((int)$skill->getData(AgentSkill::schema_fields_IS_ACTIVE) !== 1) {
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $dirty = true;
        }
        if ($skill->getParameters() !== self::skillParameters()) {
            $skill->setParameters(self::skillParameters());
            $dirty = true;
        }
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    /** flow_builder 角色追加 role.manage 技能（缺失才补，不动提示词——提示词由用户/助手迭代） */
    private function ensureFlowBuilderGrant(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }
        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, 'flow_builder')
            ->find()->fetch();
        if (!$role->getId()) {
            return;
        }
        $skills = $role->getSkills();
        if (in_array(self::SKILL_CODE, $skills, true)) {
            return;
        }
        $role->setSkills(array_values(array_unique(array_merge($skills, [self::SKILL_CODE]))));
        $role->setData('updated_at', time());
        $role->save();
    }
}
