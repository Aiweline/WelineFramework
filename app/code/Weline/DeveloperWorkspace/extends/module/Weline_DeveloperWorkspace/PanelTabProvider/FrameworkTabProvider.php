<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

class FrameworkTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'framework',
            'parent' => null,
            'module' => 'Weline_DeveloperWorkspace',
            'title' => InlinePhraseMarker::plain('框架'),
            'icon' => 'box',
            'order' => 20,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/builtin-tabs.js'),
                'css' => '',
            ],
            'query_provider' => 'panel_core',
            'allowed_operations' => [
                'panelRoutes', 'panelRoutesSearch', 'panelTrace', 'panelTraceRecent',
                'panelTraceToggle', 'panelDbExplain',
            ],
            'builtin_pane' => 'framework',
            'labels' => [
                'title' => InlinePhraseMarker::plain('框架'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
