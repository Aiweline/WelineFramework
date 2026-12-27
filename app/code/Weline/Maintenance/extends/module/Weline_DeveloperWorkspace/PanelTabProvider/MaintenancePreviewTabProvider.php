<?php

declare(strict_types=1);

namespace Weline\Maintenance\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\Maintenance\Service\MaintenanceDevPreview;

/**
 * weline 面板「高级维护」下的二级子 Tab「维护页」。
 */
final class MaintenancePreviewTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'maintenance-preview',
            'parent' => 'maintenance-advanced',
            'module' => 'Weline_Maintenance',
            'title' => (string)__('维护页'),
            'icon' => '',
            'order' => 10,
            'areas' => ['frontend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Maintenance::panel-tabs/maintenance-advanced.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Maintenance::panel-tabs/maintenance.css'),
            ],
            'query_provider' => 'maintenance_panel',
            'allowed_operations' => ['previewInfo'],
            'contract_version' => 'weline-panel-maintenance-preview/v1',
            'command' => 'weline-panel:maintenance-preview',
            'labels' => [
                'note' => (string)__('开发预览：此地址仅在 DEV 环境可用。点击下方链接在新标签页查看维护页，可在预览页内切换语言。'),
                'openHtml' => (string)__('打开维护页预览'),
                'openJson' => (string)__('打开 JSON 预览'),
                'loading' => (string)__('正在加载预览地址…'),
                'loadFailed' => (string)__('预览地址加载失败，请稍后重试'),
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
