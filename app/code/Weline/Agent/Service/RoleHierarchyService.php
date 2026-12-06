<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentRole;
use Weline\Framework\Manager\ObjectManager;

/**
 * 角色汇报链（P2）：parent_role_id → 上级角色解析。
 *
 * 语义：任务先给对应角色处理；AI 判断处理不了时沿 parent 链向上汇报，
 * 禁止越级直达顶层（opc_boss 只收直属下级链路的升级）。
 */
class RoleHierarchyService
{
    /** 角色的上级角色（无上级返回 null） */
    public function parentOf(int $roleId): ?AgentRole
    {
        if ($roleId <= 0) {
            return null;
        }
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
            $role = clone $prototype;
            $role->clearData()->load($roleId);
            if (!$role->getId()) {
                return null;
            }
            $parentId = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
            // 自指归一化（BUG-98）：parent_role_id == role_id 是历史数据损坏形态
            // （写路径早已拒收，但 2026-11-24 前的存量行存在）——语义上当顶层处理，
            // 否则「上级是自己」会让 escalate/report/巡检汇报自派单闭环空转烧 token。
            if ($parentId <= 0 || $parentId === $roleId) {
                return null;
            }
            $parent = clone $prototype;
            $parent->clearData()->load($parentId);
            return $parent->getId() ? $parent : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 直属下属：parent_role_id = roleId 的启用角色列表。
     * 「下属可直接派单、平级须上级审批」的边界判定依据。
     * @return array<int, array{role_id:int,code:string,name:string}>
     */
    public function directReports(int $roleId): array
    {
        if ($roleId <= 0) {
            return [];
        }
        $out = [];
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
            $rows = (clone $prototype)
                ->reset()->clearQuery()
                ->where(AgentRole::schema_fields_PARENT_ROLE_ID, $roleId)
                ->where(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED)
                ->limit(500)
                ->select()
                ->fetchArray();
            foreach ((array)$rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rid = (int)($row[AgentRole::schema_fields_ROLE_ID] ?? $row['role_id'] ?? 0);
                // 自指行（parent_role_id == role_id）不是自己的下属（BUG-98）——
                // 不排除会导致「向自己派单」闭环：巡检汇报自派单、dispatch 打自己。
                if ($rid <= 0 || $rid === $roleId) {
                    continue;
                }
                $out[] = [
                    'role_id' => $rid,
                    'code' => (string)($row[AgentRole::schema_fields_CODE] ?? ''),
                    'name' => (string)($row[AgentRole::schema_fields_NAME] ?? ''),
                ];
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /**
     * 汇报链（自身 → 上级 → … → 顶层），最多 8 层防环。
     * @return AgentRole[]
     */
    public function chain(int $roleId): array
    {
        $chain = [];
        $seen = [];
        $current = $roleId;
        while ($current > 0 && !isset($seen[$current]) && count($chain) < 8) {
            $seen[$current] = true;
            try {
                $prototype = ObjectManager::getInstance(AgentRole::class);
                $role = clone $prototype;
                $role->clearData()->load($current);
                if (!$role->getId()) {
                    break;
                }
                $chain[] = $role;
                $current = (int)$role->getData(AgentRole::schema_fields_PARENT_ROLE_ID);
            } catch (\Throwable) {
                break;
            }
        }
        return $chain;
    }

    /** 汇报链文本（注入系统提示词）："你（X）→ 上级（Y）→ 顶层（Z）" */
    public function reportLineText(int $roleId): string
    {
        $chain = $this->chain($roleId);
        if (count($chain) < 2) {
            return '';
        }
        $parts = [];
        foreach ($chain as $i => $role) {
            $name = (string)$role->getData(AgentRole::schema_fields_NAME);
            $parts[] = $i === 0 ? "你（{$name}）" : $name;
        }
        return implode(' → ', $parts);
    }
}
