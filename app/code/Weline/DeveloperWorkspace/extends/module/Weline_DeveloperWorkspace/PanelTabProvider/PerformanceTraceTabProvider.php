<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

class PerformanceTraceTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'performance',
            'parent' => null,
            'module' => 'Weline_DeveloperWorkspace',
            'title' => InlinePhraseMarker::plain('耗时统计'),
            'icon' => 'clock',
            'order' => 10,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/builtin-tabs.js'),
                'css' => '',
            ],
            'query_provider' => 'panel_core',
            'allowed_operations' => [
                'panelRoutes', 'panelTrace', 'panelTraceRecent', 'panelTraceToggle',
                'panelTplPerfToggle', 'panelDbExplain',
            ],
            'builtin_pane' => 'performance',
            'labels' => [
                'title' => InlinePhraseMarker::plain('耗时统计'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
