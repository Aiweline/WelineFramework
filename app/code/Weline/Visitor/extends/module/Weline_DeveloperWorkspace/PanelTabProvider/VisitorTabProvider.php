<?php

declare(strict_types=1);

namespace Weline\Visitor\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

/**
 * weline 面板「访问事件」Tab 元数据 Provider（manifest 驱动 + 静态 bundle 懒水合）。
 */
class VisitorTabProvider implements PanelTabProviderInterface
{
    public const OPERATIONS = [
        'analyticsReport',
        'analyticsDashboard',
        'analyticsBusinessValue',
        'analyticsChangePercentage',
        'analyticsDailyComparison',
        'analyticsAbTest',
        'analyticsAbTestList',
        'analyticsExport',
        'pixelBufferStats',
        'pixelBufferFlush',
        'auditPixelMarkers',
        'getPixelAuditReport',
        'getPixelChannelStatus',
        'getEventDictionary',
        'analyticsAbTestCreate',
    ];

    public function getManifest(): array
    {
        return [
            'id' => 'visitor',
            'parent' => null,
            'module' => 'Weline_Visitor',
            'title' => '访问事件',
            'icon' => 'chart',
            'order' => 190,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Visitor::panel-tabs/visitor.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Visitor::panel-tabs/visitor.css'),
            ],
            'query_provider' => 'visitor_panel',
            'allowed_operations' => self::OPERATIONS,
            'contract_version' => 'weline-panel-visitor/v1',
            'command' => 'weline-panel:visitor',
            'labels' => [
                'title' => '访问事件',
                'sandbox_monitor_js' => PublicStaticUrl::fromModuleSource('Weline_Visitor::js/event-sandbox-monitor.js'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
