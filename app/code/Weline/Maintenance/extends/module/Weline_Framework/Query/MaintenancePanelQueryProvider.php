<?php

declare(strict_types=1);

namespace Weline\Maintenance\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\Maintenance\Service\MaintenanceDevPreview;

/**
 * weline 面板「高级维护」BinQuery Provider。
 */
final class MaintenancePanelQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'maintenance_panel';
    }

    protected function getProviderModule(): string
    {
        return 'Weline_Maintenance';
    }

    protected function getProviderTitle(): string
    {
        return (string)__('weline 面板高级维护');
    }

    protected function panelOperations(): array
    {
        return [
            'previewInfo' => [
                'description' => (string)__('获取维护页开发预览地址与说明文案'),
                'mode' => 'read',
                'params' => [],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        if (!MaintenanceDevPreview::isAvailable()) {
            return [
                'success' => false,
                'message' => (string)__('维护页预览仅在 DEV 环境可用'),
            ];
        }

        return [
            'success' => true,
            'preview_url' => MaintenanceDevPreview::URI_MARKER,
            'preview_api_url' => MaintenanceDevPreview::apiUrl(),
            'note' => (string)__('开发预览：此地址仅在 DEV 环境可用。点击下方链接在新标签页查看维护页，可在预览页内切换语言。'),
            'hint' => (string)__('DEV 维护与连调入口'),
            'open_html_label' => (string)__('打开维护页预览'),
            'open_json_label' => (string)__('打开 JSON 预览'),
        ];
    }
}
