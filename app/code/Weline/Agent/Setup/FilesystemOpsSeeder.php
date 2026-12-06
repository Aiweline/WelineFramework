<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * filesystem 目录操作码种子（BUG-150，2026-11-30）
 *
 * filesystem.list/exists/delete 三码执行层一直支持（FilesystemSkill::execute
 * action 分流），但注册表从未播种子码——模型从技能类语义推导调用
 * filesystem.list 直接撞「Skill not found」（7 天 6 例实证全灭）。
 * wire schema 以技能类 getParametersForCode 为准（BUG-147 架构），
 * DB parameters 仅注册快照。
 *
 * 绑定口径：list/exists（只读）绑给已有 filesystem.read 的角色；
 * delete 绑给已有 filesystem.write 的角色（写权限集是删除权限的超集语义——
 * 能写就能改内容，删除不扩大破坏面）。审批口径分化（BUG-223）：write 沙盒内
 * 可重写恢复免审批，delete 不可逆保留 is_dangerous/requires_confirmation 审批闸。
 */
final class FilesystemOpsSeeder
{
    private const SKILL_CLASS = 'Weline\\Agent\\Skill\\FilesystemSkill';
    private const READONLY_CODES = ['filesystem.list', 'filesystem.exists'];
    private const DELETE_CODE = 'filesystem.delete';

    public function ensure(): void
    {
        $this->ensureSkills();
        $this->ensureRoleBindings();
    }

    private function ensureSkills(): void
    {
        $defs = [
            'filesystem.list' => [
                'name' => '目录列表',
                'description' => '列出目录内容（名称/类型/大小），探查工作区结构首选——比 shell ls 更结构化',
                'permission_required' => ['fs.read'],
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
            ],
            'filesystem.exists' => [
                'name' => '文件存在检查',
                'description' => '检查路径是否存在（is_file/is_dir），写入前先验避免覆盖或落空',
                'permission_required' => ['fs.read'],
                'is_dangerous' => 0,
                'requires_confirmation' => 0,
            ],
            'filesystem.delete' => [
                'name' => '文件删除',
                'description' => '删除指定文件（不可删目录）；删除不可逆，确认目标无误再执行',
                'permission_required' => ['fs.write'],
                'is_dangerous' => 1,
                'requires_confirmation' => 1,
            ],
        ];
        $pathOnlyParams = [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => '文件或目录路径'],
            ],
            'required' => ['path'],
        ];
        try {
            $model = ObjectManager::getInstance(AgentSkill::class);
        } catch (\Throwable) {
            return;
        }
        $now = time();

        // BUG-223（2026-12-01 R113）：filesystem.write 审批闸拆除。
        // write 与 delete 审批同口径是破坏面错配：write 沙盒内+可重写恢复
        // （内容型操作，覆盖了再写回即可），是产出型角色的每日常态动作
        // （7 天 120 成功/35 失败中 24 例审批超时——等 120s 用户未点卡，
        // 回合烧 2min 空手而归）；delete 不可逆才真正值审批。
        // 证据链：写失败 69% 是 approval timeout 而非真实破坏事件——
        // 审批闸挡住的全部是生产力，零真实威胁。沙盒围栏（越界拒绝）
        // +文件锁+@资料只读分层仍在，安全语义不降级。
        $writeRow = clone $model;
        $writeRow->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, 'filesystem.write')
            ->find()->fetch();
        if ($writeRow->getId()
            && ((int)$writeRow->getData(AgentSkill::schema_fields_IS_DANGEROUS) !== 0
                || (int)$writeRow->getData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION) !== 0)) {
            $writeRow->setData(AgentSkill::schema_fields_IS_DANGEROUS, 0);
            $writeRow->setData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION, 0);
            $writeRow->setData('updated_at', $now);
            $writeRow->save();
        }

        foreach ($defs as $code => $def) {
            $skill = clone $model;
            $skill->reset()->clearQuery()
                ->where(AgentSkill::schema_fields_CODE, $code)
                ->find()->fetch();
            $paramsJson = json_encode($pathOnlyParams, JSON_UNESCAPED_UNICODE);
            if (!$skill->getId()) {
                $skill = clone $model;
                $skill->reset()->clearQuery();
                $skill->setData(AgentSkill::schema_fields_CODE, $code);
                $skill->setData(AgentSkill::schema_fields_NAME, $def['name']);
                $skill->setData(AgentSkill::schema_fields_DESCRIPTION, $def['description']);
                $skill->setData(AgentSkill::schema_fields_CATEGORY, 'filesystem');
                $skill->setData(AgentSkill::schema_fields_CLASS_NAME, self::SKILL_CLASS);
                $skill->setData(AgentSkill::schema_fields_PARAMETERS, $paramsJson);
                $skill->setData(AgentSkill::schema_fields_PERMISSION_REQUIRED, json_encode($def['permission_required'], JSON_UNESCAPED_UNICODE));
                $skill->setData(AgentSkill::schema_fields_IS_DANGEROUS, $def['is_dangerous']);
                $skill->setData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION, $def['requires_confirmation']);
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
                AgentSkill::schema_fields_CATEGORY => 'filesystem',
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
    }

    /**
     * 绑定：list/exists 追加到持 filesystem.read 的角色，
     * delete 追加到持 filesystem.write 的角色（幂等去重）。
     */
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
                if (in_array('filesystem.read', $skills, true)) {
                    foreach (self::READONLY_CODES as $code) {
                        if (!in_array($code, $skills, true)) {
                            $skills[] = $code;
                            $dirty = true;
                        }
                    }
                }
                if (in_array('filesystem.write', $skills, true) && !in_array(self::DELETE_CODE, $skills, true)) {
                    $skills[] = self::DELETE_CODE;
                    $dirty = true;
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
