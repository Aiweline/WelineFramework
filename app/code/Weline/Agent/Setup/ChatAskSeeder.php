<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 聊天选择问题种子：chat.ask 技能 + 全启用角色绑定
 *
 * 「需要用户确认关键信息/决策」是所有面向用户的角色的通用能力，
 * 与 org.route 同口径对全部 enabled 角色幂等追加；用户手动摘除的角色不再回绑。
 */
final class ChatAskSeeder
{
    public const SKILL_CODE = 'chat.ask';
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\ChatAskSkill';

    public function ensure(): void
    {
        $this->ensureSkill();
        $this->ensureRoleBindings();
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
            $skill->setData(AgentSkill::schema_fields_NAME, '聊天选择问题');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '向用户抛出结构化选择问题卡（点选或自定义回答）：需要用户确认关键信息/决策时使用；target=report+reply_back 可异步向用户提问并把答案派单回本角色');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode($this->skillParameters(), JSON_UNESCAPED_UNICODE));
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
        if ($dirty) {
            $skill->setData('updated_at', $now);
            $skill->save();
        }
    }

    private function skillParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'description' => '问题集（必填，1-6 题）：每项 {key?, question(必填), options?: [{value,label,hint?}](最多8个), allow_custom?: bool(默认true), required?: bool(默认true)}',
                    'items' => ['type' => 'object'],
                ],
                'target' => [
                    'type' => 'string',
                    'enum' => ['current', 'report'],
                    'description' => '投递目标：current=当前会话（默认）；report=项目汇报会话（牵头人异步向用户提问）',
                ],
                'reply_back' => [
                    'type' => 'boolean',
                    'description' => 'true=用户答案作为任务派单回本角色（异步回路）；false=答案在用户会话内驱动正常回合（默认）',
                ],
            ],
            'required' => ['questions'],
        ];
    }

    /** 全部启用角色追加 chat.ask（幂等去重，摘除不回绑） */
    private function ensureRoleBindings(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
            $rows = (clone $prototype)
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->limit(500)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return;
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $roleId = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? $row['role_id'] ?? 0);
            if ($roleId <= 0) {
                continue;
            }
            try {
                // 用查询装载（clearData+load 会丢更新跟踪，save 会误判 INSERT）
                $role = clone $prototype;
                $role->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                    ->find()->fetch();
                if (!$role->getId() || !$role->isEnabled()) {
                    continue;
                }
                $skills = $role->getSkills();
                if (in_array(self::SKILL_CODE, $skills, true)) {
                    continue;
                }
                $skills[] = self::SKILL_CODE;
                $role->setSkills($skills);
                $role->save();
            } catch (\Throwable) {
                // 单角色失败不阻塞其余
            }
        }
    }
}
