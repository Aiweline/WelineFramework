<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * web.search 技能种子（BUG-339，2026-12-03 R212）
 *
 * 病灶：技能面无搜索通道，研究型任务被迫 http.request 裸抓搜索引擎
 * （sess2700 汉服尺码调研三连 cURL 28 超时实证）——意图与工具错配。
 *
 * 绑定口径：web.search 绑给已有 http.request 的角色（网页访问能力集
 * 是搜索能力的超集语义——能直连网页的角色理应能先搜后读，不扩大
 * 信息面只补正确姿势）。只读、无审批闸（搜索本身零副作用）。
 * 与 FilesystemOpsSeeder 同构：幂等无条件跑（技能行差异写/角色绑定追加去重）。
 */
final class WebSearchSeeder
{
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\WebSearchSkill';
    private const CODE = 'web.search';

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
        $now = time();
        $params = [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => '搜索关键词'],
                'max_results' => ['type' => 'integer', 'default' => 8, 'description' => '返回条数上限'],
            ],
            'required' => ['query'],
        ];
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, self::CODE)
            ->find()->fetch();
        if (!$skill->getId()) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, self::CODE);
            $skill->setData(AgentSkill::schema_fields_NAME, 'Web 搜索');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '搜索互联网：返回结构化结果清单（标题/链接/摘要）。调研、查资料、找答案首选——比 http.request 裸抓搜索引擎可靠且省上下文');
            $skill->setData(AgentSkill::schema_fields_CATEGORY, 'web');
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode($params, JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_PERMISSION_REQUIRED, json_encode(['http.request'], JSON_UNESCAPED_UNICODE));
            $skill->setData(AgentSkill::schema_fields_IS_DANGEROUS, 0);
            $skill->setData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION, 0);
            $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
            $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
            $skill->setData('updated_at', $now);
            $skill->save();
            return;
        }
        // 自愈：class 漂移/停用复活（schema 以类为事实源，DB 仅展示快照）
        $dirty = false;
        foreach ([
            AgentSkill::schema_fields_NAME => 'Web 搜索',
            AgentSkill::schema_fields_CLASS_NAME => self::SKILL_CLASS,
            AgentSkill::schema_fields_CATEGORY => 'web',
        ] as $field => $value) {
            if ((string)$skill->getData($field) !== (string)$value) {
                $skill->setData($field, $value);
                $dirty = true;
            }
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

    /** 绑定：web.search 追加到持 http.request 的启用角色（幂等去重） */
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
                $role = ObjectManager::getInstance(AgentRole::class);
                $role->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_ROLE_ID, $roleId)
                    ->find()->fetch();
                if (!$role->getId()) {
                    continue;
                }
                $skills = $role->getSkills();
                if (in_array('http.request', $skills, true) && !in_array(self::CODE, $skills, true)) {
                    $skills[] = self::CODE;
                    $role->setSkills($skills);
                    $role->save();
                }
            } catch (\Throwable) {
                continue;
            }
        }
    }
}
