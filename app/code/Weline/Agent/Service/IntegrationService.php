<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Model\AgentIntegration;
use Weline\Framework\Manager\ObjectManager;

/**
 * 集成配置读写：w_weline_agent_integration 键值表
 * 用于 gitlab / ego_browser / chrome_sync 等外部系统连接参数。
 */
class IntegrationService
{
    /** @return array<string,mixed>|null 未配置/已禁用返回 null */
    public function get(string $key): ?array
    {
        $row = $this->find($key);
        if ($row === null) {
            return null;
        }
        if ((string)$row->getData(AgentIntegration::schema_fields_STATUS) === AgentIntegration::STATUS_DISABLED) {
            return null;
        }
        return $row->getConfig();
    }

    public function isConfigured(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /** @param array<string,mixed> $config */
    public function put(string $key, string $name, array $config, string $status = AgentIntegration::STATUS_ACTIVE): void
    {
        $model = ObjectManager::getInstance(AgentIntegration::class);
        $row = $this->find($key, $model);
        if (!$row) {
            $row = clone $model;
            $row->clearData();
            $row->setData(AgentIntegration::schema_fields_INTEGRATION_KEY, $key);
        }
        $row->setData(AgentIntegration::schema_fields_NAME, $name);
        $row->setData(AgentIntegration::schema_fields_STATUS, $status);
        $row->setData(AgentIntegration::schema_fields_CONFIG_JSON, $config);
        $row->save();
    }

    private function find(string $key, ?AgentIntegration $prototype = null): ?AgentIntegration
    {
        try {
            $model = $prototype ?? ObjectManager::getInstance(AgentIntegration::class);
            $query = clone $model;
            $query->reset()->clearQuery()
                ->where(AgentIntegration::schema_fields_INTEGRATION_KEY, $key)
                ->limit(1);
            $row = $query->select()->fetch();
            return $row && $row->getId() ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
