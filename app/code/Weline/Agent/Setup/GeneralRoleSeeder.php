<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 通用默认角色（general）种子/对齐
 *
 * - 新装：Install 直接写入；
 * - 升级：保证 code=general 存在、启用、is_default=1、agent_code=chat_agent，
 *   并把其它角色的 is_default 清零（general 是「未选角色时的缺省角色」）。
 */
final class GeneralRoleSeeder
{
    public const ROLE_CODE = 'general';
    public const AGENT_CODE = 'chat_agent';

    /**
     * 权限基线（2026-12-01 立法）：@workspace 符号授权执行期解析为本项目工作区——
     * 权限是静态数据、项目工作区是动态的，绝对路径种子（旧 /app/*、/var/*）数学上
     * 永不覆盖 dev/agent-work/<project>，是「配了技能没授权」配置病的温床。
     * shell.execute 裸授权：seatbelt OS 级写墙 + 危险确认卡 + 无人值守 auto_approve
     * 已是纵深（与 http.request:* 同口径）。
     */
    public const PERMISSIONS_BASELINE = [
        'fs.read',
        'fs.write:@workspace',
        'fs.write:/tmp/*',
        'http.request:*',
        'shell.execute',
    ];

    /** 旧种子精确同构集（healing 判据）：只有与上古种子一字不差才修——
     *  用户手工改过的权限跳过（覆盖手工窄授权=资损） */
    private const LEGACY_SEED_PERMISSIONS = [
        'fs.read:/app/*',
        'fs.read:/var/*',
        'fs.write:/var/*',
        'http.request:*',
    ];

    public function ensure(): void
    {
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return;
        }

        $role = clone $prototype;
        $role->reset()->clearQuery()
            ->where(AgentRole::schema_fields_CODE, self::ROLE_CODE)
            ->find()->fetch();

        if (!$role->getId()) {
            // 姓名/模型沿用当前默认角色（若有），保证升级后能力不缩水
            $modelId = null;
            $defaultRole = clone $prototype;
            $defaultRole->reset()->clearQuery()
                ->where(AgentRole::schema_fields_IS_DEFAULT, 1)
                ->find()->fetch();
            if ($defaultRole->getId()) {
                $modelId = (int)$defaultRole->getData(AgentRole::schema_fields_MODEL_ID);
            }

            $now = time();
            $role = clone $prototype;
            $role->reset()->clearQuery();
            $role->setData(AgentRole::schema_fields_CODE, self::ROLE_CODE);
            $role->setData(AgentRole::schema_fields_NAME, '通用助手');
            $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT,
                '你是一个通用智能助手，具备文件操作、Shell执行、网络请求等能力。请根据用户指令安全、高效地完成任务。对于危险操作，请务必先询问用户确认。');
            $role->setData(AgentRole::schema_fields_SKILLS, json_encode(
                ['filesystem.read', 'filesystem.write', 'http.request', 'shell.execute'],
                JSON_UNESCAPED_UNICODE));
            // 新建分支补权限（2026-12-01 立法）：此前新建角色不写 permissions——
            // 技能与权限两套独立数据，「配了技能零授权」的必死配置病从种子期就埋下
            $role->setData(AgentRole::schema_fields_PERMISSIONS, json_encode(self::PERMISSIONS_BASELINE, JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_SCENARIO_ADAPTER_CODE, 'agent');
            if ($modelId !== null && $modelId > 0) {
                $role->setData(AgentRole::schema_fields_MODEL_ID, $modelId);
            }
            $role->setData(AgentRole::schema_fields_MODEL_CONFIG, json_encode([
                'temperature' => 0.7,
                'max_tokens' => 4096,
            ], JSON_UNESCAPED_UNICODE));
            $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
            $role->setData(AgentRole::schema_fields_IS_DEFAULT, 1);
            $role->setData(AgentRole::schema_fields_IS_SYSTEM, 1);
            $role->setData(AgentRole::schema_fields_DESCRIPTION, '默认通用角色，具备基础文件操作和网络请求能力');
            $role->setData(AgentRole::schema_fields_ICON, 'mdi-robot');
            $role->setData(AgentRole::schema_fields_AGENT_CODE, self::AGENT_CODE);
            $role->setData('created_at', $now);
            $role->setData('updated_at', $now);
            $role->save();
        } else {
            $dirty = false;
            // 系统角色标记回填（2026-12-04 用户立法）：general 是用户控制系统的默认件，禁止修改
            if ((int)$role->getData(AgentRole::schema_fields_IS_SYSTEM) !== 1) {
                $role->setData(AgentRole::schema_fields_IS_SYSTEM, 1);
                $dirty = true;
            }
            if ($role->getData(AgentRole::schema_fields_AGENT_CODE) !== self::AGENT_CODE) {
                $role->setData(AgentRole::schema_fields_AGENT_CODE, self::AGENT_CODE);
                $dirty = true;
            }
            if ((int)$role->getData(AgentRole::schema_fields_IS_DEFAULT) !== 1) {
                $role->setData(AgentRole::schema_fields_IS_DEFAULT, 1);
                $dirty = true;
            }
            if ((string)$role->getData(AgentRole::schema_fields_STATUS) !== AgentRole::STATUS_ENABLED) {
                $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
                $dirty = true;
            }
            // 权限 healing（2026-12-01 立法）：只修「空权限」或「与旧种子精确同构」
            // 的 general——这两类都是零人工意志的债务（空=种子期漏写，同构=从未被
            // 人工调整过）。用户手工改过的（哪怕只动一个字符）跳过，防覆盖资损。
            $currentPerms = $role->getPermissions();
            $currentPerms = array_values(array_filter(array_map('strval', is_array($currentPerms) ? $currentPerms : [])));
            sort($currentPerms);
            $legacySorted = self::LEGACY_SEED_PERMISSIONS;
            sort($legacySorted);
            if ($currentPerms === [] || $currentPerms === $legacySorted) {
                $role->setData(AgentRole::schema_fields_PERMISSIONS, json_encode(self::PERMISSIONS_BASELINE, JSON_UNESCAPED_UNICODE));
                $dirty = true;
            }
            if ($dirty) {
                $role->save();
            }
        }

        // general 为唯一默认角色
        try {
            $others = clone $prototype;
            $rows = $others->reset()->clearQuery()
                ->where(AgentRole::schema_fields_IS_DEFAULT, 1)
                ->where(AgentRole::schema_fields_CODE, self::ROLE_CODE, '!=')
                ->limit(500)
                ->select()->fetchArray();
            $ids = [];
            foreach ($rows as $row) {
                $id = (int)(\is_array($row)
                    ? ($row[AgentRole::schema_fields_ROLE_ID] ?? 0)
                    : $row->getData(AgentRole::schema_fields_ROLE_ID));
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            foreach ($ids as $id) {
                // 每行独立新实例 + 独立 try：共享原型状态会让首行异常吞掉整批清理
                try {
                    $other = ObjectManager::make(AgentRole::class);
                    $other->load($id);
                    if ((int)$other->getData(AgentRole::schema_fields_IS_DEFAULT) !== 1) {
                        continue;
                    }
                    $other->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
                    $other->save();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }
}
