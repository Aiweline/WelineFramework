<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 组织路由种子：org.route 技能 + 全启用角色技能绑定
 *
 * 组织协作规范（各司其职/层级派单/上级决策/交付物登记）要求所有角色
 * 都具备 org.route 工具，因此对全部 enabled 角色幂等追加技能码；
 * 用户手动摘除的角色不再回绑（仅在缺失时追加，已含则跳过）。
 */
final class OrgRouteSeeder
{
    public const SKILL_CODE = 'org.route';
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\OrgRouteSkill';

    /**
     * schema 事实源是技能类本身——这里仅作「类不可加载」时的兜底快照。
     * 历史教训：此副本曾冻结漂移两轮（缺 deliverable_get/projects）；
     * 模型侧 schema 类优先（SkillPackageManager::resolveEffectiveParameters），
     * DB 展示快照由 Upgrade 无条件 ensureSkill 自愈（BUG-191），
     * 本兜底仅当类文件不存在时上场——保持与技能类 enum 同步仍是纪律，漂移不致病但误导。
     */
    private static function skillParameters(): array
    {
        if (class_exists(self::SKILL_CLASS)) {
            try {
                $instance = \Weline\Framework\Manager\ObjectManager::getInstance(self::SKILL_CLASS);
                if ($instance instanceof \Weline\Agent\Interface\SkillInterface) {
                    $params = $instance->getParameters();
                    if (is_array($params) && $params !== []) {
                        return $params;
                    }
                }
            } catch (\Throwable) {
            }
        }
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['chart', 'dispatch', 'escalate', 'report', 'deliverable_register', 'deliverable_list', 'deliverable_get', 'deliverable_set_status', 'projects', 'tasks'],
                    'description' => '操作类型',
                ],
                'role_code' => ['type' => 'string', 'description' => 'dispatch 目标角色 code（必须是你的直属下属，chart 可查）'],
                'prompt' => ['type' => 'string', 'description' => 'dispatch 派单内容：任务目标+输入+验收口径'],
                'require_approval' => ['type' => 'boolean', 'description' => 'dispatch 可选：true 时任务停 awaiting_approval 等人工批准后才执行'],
                'request' => ['type' => 'string', 'description' => 'escalate/report 上报事项：需要上级决策什么'],
                'reason' => ['type' => 'string', 'description' => '原因/上下文（可选）'],
                'summary' => ['type' => 'string', 'description' => 'report 完工汇报正文：结论+关键数据+交付物清单（必填）'],
                'next_step' => ['type' => 'string', 'description' => 'report 可选：建议的下一步（如打回开发/转发布/归档）'],
                'context' => ['type' => 'string', 'description' => 'escalate 原始任务上下文摘录（可选）'],
                'name' => ['type' => 'string', 'description' => 'deliverable_register 交付物名称'],
                'type' => ['type' => 'string', 'description' => '交付物类型：document/code/site/page/report/data/artifact'],
                'content' => ['type' => 'string', 'description' => '交付物内容/摘要'],
                'url' => ['type' => 'string', 'description' => '交付物链接'],
                'path' => ['type' => 'string', 'description' => '交付物文件路径'],
                'status' => ['type' => 'string', 'description' => 'deliverable_list 筛选/deliverable_set_status 目标状态：draft/review/approved/published/archived'],
                'deliverable_id' => ['type' => 'integer', 'description' => 'deliverable_get/set_status 交付物 ID'],
                'project_id' => ['type' => 'integer', 'description' => '项目ID（可选，缺省用会话/流程绑定项目；不知道ID时先 action=projects 按名查）'],
                'project' => ['type' => 'string', 'description' => '项目名称/项目key（可选，自动解析为 project_id）'],
                'query' => ['type' => 'string', 'description' => 'projects 动作：按名称/key/workdir 模糊过滤（可选，缺省列全部活跃项目）'],
                'limit' => ['type' => 'integer', 'description' => 'tasks 动作：返回条数上限（1-50，缺省 20）'],
            ],
            'required' => ['action'],
        ];
    }

    public function ensure(): void
    {
        $this->ensureSkill();
        $this->ensureRoleBindings();
    }

    public function ensureSkill(): void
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
            $skill->setData(AgentSkill::schema_fields_NAME, '组织路由');
            $skill->setData(AgentSkill::schema_fields_DESCRIPTION, '组织协作路由：chart 组织位置、dispatch 向直属下属派单、escalate 向上级反馈决策、deliverable_register/list 项目交付物');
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
        // schema/描述漂移自愈：DB 快照与类不一致时刷新为类版本
        $freshParams = json_encode(self::skillParameters(), JSON_UNESCAPED_UNICODE);
        if ((string)$skill->getData(AgentSkill::schema_fields_PARAMETERS) !== $freshParams) {
            $skill->setData(AgentSkill::schema_fields_PARAMETERS, $freshParams);
            $dirty = true;
        }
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

    /** 全部启用角色追加 org.route（幂等去重） */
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
            } catch (\Throwable $e) {
                if (\defined('STDERR')) {
                    fwrite(STDERR, '[OrgRouteSeeder] role ' . ($roleId ?? 0) . ' failed: ' . $e->getMessage() . "\n");
                }
            }
        }
    }
}
