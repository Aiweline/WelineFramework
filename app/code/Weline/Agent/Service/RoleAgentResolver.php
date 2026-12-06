<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentPlugin;
use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 角色 → 智能体实例枚举与 @ 提及目标解析（mention-grouped-dispatch §5.2）
 *
 * 「角色下的智能体实例」= 该角色可被 @ 派单/引导的执行体清单：
 *   1. leader：role.agent_code > 约定 role_{code}（与 AgentRuntimeService::resolveAgentCode 同口径）
 *   2. 插件声明：enabled 插件 manifest.agents[] 中 catalog 命中（is_active && is_present）的项
 *
 * 路由规则（用户口径）：
 *   - @角色  → 只通知该角色的 leader 调度器（resolveLeaderTarget），不广播；
 *   - @实例  → 直接命中 (role_id, agent_code)；
 *   - kb/file → 不派单，仅注记。
 */
final class RoleAgentResolver
{
    public const SOURCE_LEADER = 'leader';

    /**
     * 角色可被 @ 的智能体实例清单。
     *
     * @return list<array{code:string,label:string,source:string,role_id:int,is_leader:bool,catalog_hit:bool}>
     */
    public function agentsOfRole(AgentRole $role): array
    {
        $roleId = (int)$role->getId();
        $roleCode = (string)$role->getData(AgentRole::schema_fields_CODE);
        $agents = [];
        $seen = [];

        // 1) leader（显式 agent_code > 约定 role_{code}）
        $leaderCode = $this->leaderAgentCode($role);
        if ($leaderCode !== '') {
            $leaderItem = $this->makeItem($leaderCode, $roleId, self::SOURCE_LEADER, true);
            // catalog 未命中时 label 退回机器码（role_xinglan_tester），@树叶子上用户看到的是
            // 电线而非人话——牵头实例用「角色名·牵头」展示（2026-11-26 PM 验收实例名粘连项）
            if (empty($leaderItem['catalog_hit'])) {
                $leaderItem['label'] = (string)$role->getData(AgentRole::schema_fields_NAME) . '·牵头';
            }
            $agents[] = $leaderItem;
            $seen[$leaderCode] = true;
        }

        // 2) 插件声明 agents[]（enabled 插件，catalog 校验）
        foreach ($this->pluginAgentCodes($role) as $pluginCode => $codes) {
            foreach ($codes as $agentCode) {
                $agentCode = trim((string)$agentCode);
                if ($agentCode === '' || isset($seen[$agentCode])) {
                    continue;
                }
                $seen[$agentCode] = true;
                $agents[] = $this->makeItem(
                    $agentCode,
                    $roleId,
                    'plugin:' . $pluginCode,
                    false
                );
            }
        }

        return $agents;
    }

    /**
     * @角色 的唯一落点：leader 调度器。
     *
     * @return array{role_id:int,role_code:string,agent_code:string,label:string}
     */
    public function resolveLeaderTarget(AgentRole $role): array
    {
        $agentCode = $this->leaderAgentCode($role);
        if ($agentCode === '') {
            $agentCode = 'role_' . (string)$role->getData(AgentRole::schema_fields_CODE);
        }
        $catalog = $this->catalogFind($agentCode);

        return [
            'role_id' => (int)$role->getId(),
            'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
            'agent_code' => $agentCode,
            'label' => $catalog !== null
                ? (string)($catalog['effective_name'] ?? $agentCode)
                : (string)$role->getData(AgentRole::schema_fields_NAME),
        ];
    }

    /**
     * mention → 派单/引导目标。
     *
     * @param array{type?:string,id?:int,code?:string,role_id?:int,label?:string} $mention
     * @return array{role_id:int,role_code:string,agent_code:string,label:string,catalog_hit:bool}|null
     *         null = 不派单（kb/file 或解析失败）
     */
    public function resolveDispatchTarget(array $mention): ?array
    {
        $type = strtolower(trim((string)($mention['type'] ?? '')));
        // project/kb/file=纯上下文引用（非派单目标）——project 的 id 是项目主键，
        // 绝不能落入下方 role_id 回退链被误解析成角色派单
        if ($type === 'kb' || $type === 'file' || $type === 'project') {
            return null;
        }

        $roleId = (int)($mention['role_id'] ?? $mention['id'] ?? 0);
        $role = $this->loadRole($roleId);
        if (!$role) {
            return null;
        }

        if ($type === 'role') {
            // @角色 → 只通知 leader 调度器（用户口径：角色不能广播到全部实例）
            return $this->resolveLeaderTarget($role) + ['catalog_hit' => true];
        }

        if ($type === 'agent') {
            $agentCode = trim((string)($mention['code'] ?? ''));
            if ($agentCode === '') {
                return null;
            }
            // 复核：code 应在 agentsOfRole 清单内或命中 leader 绑定；不在清单仍允许但标记 catalog_hit=false
            $allowed = false;
            foreach ($this->agentsOfRole($role) as $item) {
                if ($item['code'] === $agentCode) {
                    $allowed = true;
                    break;
                }
            }
            $catalog = $this->catalogFind($agentCode);
            $label = (string)($mention['label'] ?? '');
            if ($label === '') {
                $label = $catalog !== null
                    ? (string)($catalog['effective_name'] ?? $agentCode)
                    : $agentCode;
            }

            return [
                'role_id' => (int)$role->getId(),
                'role_code' => (string)$role->getData(AgentRole::schema_fields_CODE),
                'agent_code' => $agentCode,
                'label' => $label,
                'catalog_hit' => $allowed || ($catalog !== null && $catalog['is_active'] && $catalog['is_present']),
            ];
        }

        return null;
    }

    /** leader agent_code：role.agent_code > 约定 role_{code}；解析不出返回 '' */
    public function leaderAgentCode(AgentRole $role): string
    {
        $bound = trim((string)$role->getData(AgentRole::schema_fields_AGENT_CODE));
        if ($bound !== '') {
            return $bound;
        }
        $code = (string)$role->getData(AgentRole::schema_fields_CODE);
        return $code !== '' ? 'role_' . $code : '';
    }

    /** @return array<string, list<string>> plugin_code => agent codes */
    private function pluginAgentCodes(AgentRole $role): array
    {
        try {
            $resolver = ObjectManager::getInstance(EffectiveCapabilityResolver::class);
            $plugins = $resolver->resolvePlugins($role);
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($plugins as $plugin) {
            if (!$plugin instanceof AgentPlugin) {
                continue;
            }
            $manifest = $plugin->getManifest();
            $codes = $manifest['agents'] ?? [];
            if (!is_array($codes)) {
                continue;
            }
            $pluginCode = (string)$plugin->getData(AgentPlugin::schema_fields_CODE);
            $filtered = [];
            foreach ($codes as $code) {
                $code = trim((string)$code);
                if ($code === '') {
                    continue;
                }
                // catalog 校验：仅 active+present 保留
                $catalog = $this->catalogFind($code);
                if ($catalog !== null && $catalog['is_active'] && $catalog['is_present']) {
                    $filtered[] = $code;
                }
            }
            if ($filtered !== []) {
                $out[$pluginCode] = $filtered;
            }
        }

        return $out;
    }

    /** @return array{code:string,label:string,source:string,role_id:int,is_leader:bool,catalog_hit:bool} */
    private function makeItem(string $code, int $roleId, string $source, bool $isLeader): array
    {
        $catalog = $this->catalogFind($code);
        $label = $catalog !== null
            ? (string)($catalog['effective_name'] ?? $code)
            : $code;

        return [
            'code' => $code,
            'label' => $label,
            'source' => $source,
            'role_id' => $roleId,
            'is_leader' => $isLeader,
            'catalog_hit' => $catalog !== null,
        ];
    }

    /** @return array<string,mixed>|null */
    private function catalogFind(string $code): ?array
    {
        try {
            $catalog = ObjectManager::getInstance(\Weline\Ai\Service\Agent\AgentCatalogService::class);
            $item = $catalog->findByCode($code);
            return is_array($item) ? $item : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function loadRole(int $roleId): ?AgentRole
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->clearData()->load($roleId);
            if (!$role->getId() || $role->getData(AgentRole::schema_fields_STATUS) === AgentRole::STATUS_DISABLED) {
                return null;
            }
            return $role;
        } catch (\Throwable) {
            return null;
        }
    }
}
