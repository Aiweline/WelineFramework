<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 任务清单技能种子（OPS plugins/todo.py 对齐）
 *
 * todo.write / todo.read 两个工具码 → TodoSkill；
 * 全部启用角色幂等追加绑定（与 org.route 同一口径）。
 */
final class TodoSeeder
{
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\TodoSkill';
    private const CODES = ['todo.write', 'todo.read'];

    private static function writeParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'todos' => [
                    'type' => 'array',
                    'description' => '全量任务清单（覆盖旧清单）。开始多步任务前先拆解列出；每推进一步更新对应项 status',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string', 'description' => '任务描述'],
                            'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'completed'], 'description' => 'pending/in_progress/completed'],
                        ],
                        'required' => ['content', 'status'],
                    ],
                ],
            ],
            'required' => ['todos'],
        ];
    }

    private static function readParameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function ensure(): void
    {
        $this->ensureSkills();
        $this->ensureRoleBindings();
    }

    private function ensureSkills(): void
    {
        $defs = [
            'todo.write' => [
                'name' => '任务清单·写入',
                'description' => '全量替换本会话任务清单 [{content,status}]：多步任务先拆解列出，每完成一步更新状态，让用户实时看到进度',
                'parameters' => self::writeParameters(),
            ],
            'todo.read' => [
                'name' => '任务清单·读取',
                'description' => '读取当前会话任务清单（一般不需要，todo.write 会回显状态）',
                'parameters' => self::readParameters(),
            ],
        ];
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $now = time();
        foreach ($defs as $code => $def) {
            $skill = clone $model;
            $skill->reset()->clearQuery()
                ->where(AgentSkill::schema_fields_CODE, $code)
                ->find()->fetch();
            $paramsJson = json_encode($def['parameters'], JSON_UNESCAPED_UNICODE);
            if (!$skill->getId()) {
                $skill = clone $model;
                $skill->reset()->clearQuery();
                $skill->setData(AgentSkill::schema_fields_CODE, $code);
                $skill->setData(AgentSkill::schema_fields_NAME, $def['name']);
                $skill->setData(AgentSkill::schema_fields_DESCRIPTION, $def['description']);
                $skill->setData(AgentSkill::schema_fields_CATEGORY, 'agent');
                $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
                $skill->setData(AgentSkill::schema_fields_PARAMETERS, $paramsJson);
                $skill->setData(AgentSkill::schema_fields_MODULE, 'Weline_Agent');
                $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
                $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
                $skill->setData('created_at', $now);
                $skill->setData('updated_at', $now);
                $skill->save();
                continue;
            }
            $dirty = false;
            foreach ([
                AgentSkill::schema_fields_NAME => $def['name'],
                AgentSkill::schema_fields_DESCRIPTION => $def['description'],
                AgentSkill::schema_fields_CLASS_NAME => self::SKILL_CLASS,
                AgentSkill::schema_fields_CATEGORY => 'agent',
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
            if ($skill->getParameters() !== $def['parameters']) {
                $skill->setParameters($def['parameters']);
                $dirty = true;
            }
            if ($dirty) {
                $skill->setData('updated_at', $now);
                $skill->save();
            }
        }
    }

    /** 全部启用角色追加 todo.write/todo.read（幂等去重） */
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
                $dirty = false;
                foreach (self::CODES as $code) {
                    if (!in_array($code, $skills, true)) {
                        $skills[] = $code;
                        $dirty = true;
                    }
                }
                if ($dirty) {
                    $role->setSkills($skills);
                    $role->save();
                }
            } catch (\Throwable) {
                continue;
            }
        }
    }
}
