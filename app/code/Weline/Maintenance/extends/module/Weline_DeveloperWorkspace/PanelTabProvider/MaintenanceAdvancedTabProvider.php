<?php

declare(strict_types=1);

namespace Weline\Maintenance\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\Maintenance\Service\MaintenanceDevPreview;

/**
 * weline 面板一级 Tab「高级维护」（二级子项由壳按 parent 自动编排）。
 */
final class MaintenanceAdvancedTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'maintenance-advanced',
            'parent' => null,
            'module' => 'Weline_Maintenance',
            'title' => (string)__('高级维护'),
            'icon' => '',
            'order' => 9990,
            'areas' => ['frontend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Maintenance::panel-tabs/maintenance-advanced.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Maintenance::panel-tabs/maintenance.css'),
            ],
            'query_provider' => 'maintenance_panel',
            'allowed_operations' => [],
            'contract_version' => 'weline-panel-maintenance-advanced/v1',
            'command' => 'weline-panel:maintenance-advanced',
            'labels' => [
                'hint' => (string)__('DEV 维护与连调入口'),
                'description' => (string)__('选择下方子项查看维护页或中继工具'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        if (($context['area'] ?? 'frontend') !== 'frontend') {
            return false;
        }

        return MaintenanceDevPreview::isAvailable();
    }
}
