<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

class DocsTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'docs',
            'parent' => null,
            'module' => 'Weline_DeveloperWorkspace',
            'title' => InlinePhraseMarker::plain('文档'),
            'icon' => 'file',
            'order' => 30,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/builtin-tabs.js'),
                'css' => '',
            ],
            'query_provider' => 'panel_core',
            'allowed_operations' => ['panelDocModules', 'panelDocSearch', 'panelDocDetail', 'panelDocCatalogs'],
            'builtin_pane' => 'docs',
            'labels' => [
                'title' => InlinePhraseMarker::plain('文档'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
