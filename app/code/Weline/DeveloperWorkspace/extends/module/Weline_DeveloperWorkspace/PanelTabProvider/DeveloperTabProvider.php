<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

class DeveloperTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'developer',
            'parent' => null,
            'module' => 'Weline_DeveloperWorkspace',
            'title' => InlinePhraseMarker::plain('开发者'),
            'icon' => 'code',
            'order' => 60,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/developer.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/developer.css'),
            ],
            'query_provider' => 'template_inspector',
            'allowed_operations' => ['start', 'stop'],
            'contract_version' => 'weline-panel-developer/v1',
            'command' => 'weline-panel:developer',
            'labels' => [
                'title' => InlinePhraseMarker::plain('模板来源标记'),
                'on' => InlinePhraseMarker::plain('已开启'),
                'off' => InlinePhraseMarker::plain('未开启'),
                'start' => InlinePhraseMarker::plain('开启模板标记'),
                'stop' => InlinePhraseMarker::plain('关闭模板标记'),
                'desc' => InlinePhraseMarker::plain('开启后，鼠标移到页面任意位置即可看到它来自哪个模板；下方列出本页全部模板的嵌套关系，点击可在页面上定位。只对当前浏览器生效。'),
                'pending' => InlinePhraseMarker::plain('正在切换，页面即将刷新…'),
                'failed' => InlinePhraseMarker::plain('切换失败，请重试'),
                'copied' => InlinePhraseMarker::plain('已复制'),
                'copyFailed' => InlinePhraseMarker::plain('复制失败，请检查剪贴板权限'),
                'searchPlaceholder' => InlinePhraseMarker::plain('按模板路径或模块筛选'),
                'refresh' => InlinePhraseMarker::plain('重新扫描'),
                'empty' => InlinePhraseMarker::plain('没有匹配的模板'),
                'hidden' => InlinePhraseMarker::plain('页面上不可见'),
                'locate' => InlinePhraseMarker::plain('在页面上定位'),
                'copyPath' => InlinePhraseMarker::plain('复制路径'),
                'inspector_js' => PublicStaticUrl::fromDevWebPath('/Weline/DeveloperWorkspace/view/statics/js/template-inspector.js?v=1.3.36'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
