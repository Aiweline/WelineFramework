<?php

declare(strict_types=1);

namespace Weline\I18n\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * weline 面板一级 Tab「国际化」清单。
 */
final class I18nTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'i18n',
            'parent' => null,
            'module' => 'Weline_I18n',
            'title' => InlinePhraseMarker::plain('国际化'),
            'icon' => 'language',
            'order' => 50,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_I18n::panel-tabs/i18n.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_I18n::panel-tabs/i18n.css'),
            ],
            'query_provider' => 'i18n_panel',
            'allowed_operations' => ['start', 'stop'],
            'contract_version' => 'weline-panel-i18n/v1',
            'command' => 'weline-panel:i18n',
            'labels' => [
                'title' => InlinePhraseMarker::plain('在线翻译'),
                'stateOff' => InlinePhraseMarker::plain('未开启'),
                'stateOn' => InlinePhraseMarker::plain('已开启'),
                'description' => InlinePhraseMarker::plain('开启后，页面词条旁会出现书本图标，点击即可直接修改译文。在后台页面开启时，会打开默认店面。'),
                'start' => InlinePhraseMarker::plain('开启在线翻译'),
                'stop' => InlinePhraseMarker::plain('关闭在线翻译'),
                'starting' => InlinePhraseMarker::plain('正在开启在线翻译…'),
                'startFailed' => InlinePhraseMarker::plain('开启在线翻译失败，请重试'),
                'stopping' => InlinePhraseMarker::plain('正在关闭在线翻译…'),
                'stopFailed' => InlinePhraseMarker::plain('关闭在线翻译失败，请重试'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
