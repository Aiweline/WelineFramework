<?php

declare(strict_types=1);

namespace Weline\Seo\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

/**
 * weline 面板一级「SEO」Tab（懒水合 bundle + seo_panel QueryProvider）。
 */
class SeoTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'seo',
            'parent' => null,
            'module' => 'Weline_Seo',
            'title' => 'SEO',
            'icon' => 'search',
            'order' => 200,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Seo::panel-tabs/seo.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Seo::panel-tabs/seo.css'),
            ],
            'query_provider' => 'seo_panel',
            'allowed_operations' => [
                'gscInspect',
                'crawlStart',
                'crawlResult',
            ],
            'contract_version' => 'weline-panel-seo/v1',
            'command' => 'weline-panel:seo',
            'labels' => [
                'inspector_js' => PublicStaticUrl::fromModuleSource('Weline_Seo::seo-inspector/inspector.js'),
                'inspector_css' => PublicStaticUrl::fromModuleSource('Weline_Seo::seo-inspector/inspector.css'),
                'loading' => (string)__('正在加载 SEO 诊断…'),
                'load_failed' => (string)__('SEO 诊断加载失败'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
