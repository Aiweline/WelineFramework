<?php

declare(strict_types=1);

namespace Weline\Server\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

/**
 * 安全探针面板 Tab（与 wls 共用懒加载 bundle，一级 Tab 位置保持不变）。
 */
class WlsProbesTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'wls-probes',
            'parent' => null,
            'module' => 'Weline_Server',
            'title' => (string)__('安全探针'),
            'icon' => 'shield',
            'order' => 45,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Server::panel-tabs/wls.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Server::panel-tabs/wls.css'),
            ],
            'query_provider' => 'wls_panel',
            'allowed_operations' => [
                'probeSession',
                'probeUnlock',
            ],
            'contract_version' => 'weline-panel-wls/v1',
            'command' => 'weline-panel:wls-probes',
            'labels' => [
                'sessionLoading' => (string)__('加载安全探针会话…'),
                'title' => (string)__('攻击用例快速测试'),
                'help' => (string)__('默认带探针豁免 token：返回 403/400 但不 ban。需要验收真实封禁时，打开下方「实战封禁」。'),
                'runAll' => (string)__('全部运行'),
                'runFailed' => (string)__('重跑失败'),
                'refreshSession' => (string)__('刷新会话'),
                'runOne' => (string)__('运行'),
                'liveTitle' => (string)__('实战封禁（危险）'),
                'liveHelp' => (string)__('开启后请求不带探针豁免，命中规则会锁定当前 IP。可用「解封本机」凭面板授权解除，再访问店面查看锁定表现。'),
                'liveToggle' => (string)__('不带豁免 token（真实封禁）'),
                'unlockSelf' => (string)__('解封本机 IP'),
                'banned' => (string)__('本机已锁定'),
                'notBanned' => (string)__('本机未锁定'),
                'tokenHeader' => (string)__('Token 头'),
                'expiresAt' => (string)__('过期时间'),
                'caseCount' => (string)__('用例数'),
                'roundResult' => (string)__('本轮结果'),
                'tokenMissing' => (string)__('未能签发探针 token，请点「刷新会话」重试。'),
                'expectLabel' => (string)__('期望状态码：'),
                'notRun' => (string)__('尚未运行'),
                'running' => (string)__('运行中…'),
                'passed' => (string)__('通过'),
                'failed' => (string)__('未通过'),
                'requestFail' => (string)__('请求失败：'),
                'statusLabel' => (string)__('状态'),
                'loadFail' => (string)__('加载失败'),
                'unlockFail' => (string)__('解封失败，请刷新会话后重试。'),
                'missingLiveToken' => (string)__('缺少实战封禁凭证，请先点「刷新会话」。'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
