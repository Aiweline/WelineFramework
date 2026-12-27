<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

class SpeedAuditTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'speed-audit',
            'parent' => null,
            'module' => 'Weline_DeveloperWorkspace',
            'title' => InlinePhraseMarker::plain('速度体检'),
            'icon' => 'clock',
            'order' => 15,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/speed-audit.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-tabs/speed-audit.css'),
            ],
            'query_provider' => 'speed_audit',
            'allowed_operations' => ['listRules', 'serverEvidence', 'prepareColdRun'],
            'contract_version' => 'weline-panel-speed/v1',
            'command' => 'weline-panel:speed-audit',
            'labels' => [
                'instant' => InlinePhraseMarker::plain('当前页即时体检'),
                'cold' => InlinePhraseMarker::plain('冷加载刷新实测'),
                'start' => InlinePhraseMarker::plain('开始测试（自动收起面板）'),
                'startCold' => InlinePhraseMarker::plain('冷加载复测'),
                'cacheMode' => InlinePhraseMarker::plain('缓存口径'),
                'fpcHit' => InlinePhraseMarker::plain('访客缓存态 (FPC HIT)'),
                'fpcMiss' => InlinePhraseMarker::plain('穿章穿透源站态 (MISS)'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
