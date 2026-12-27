<?php

declare(strict_types=1);

namespace Weline\Payment\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

/**
 * weline 面板「高级维护」下的二级子 Tab「DevRelay 中继」。
 */
final class DevRelayTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'payment-dev-relay',
            'parent' => 'maintenance-advanced',
            'module' => 'Weline_Payment',
            'title' => (string)__('DevRelay 中继'),
            'icon' => '',
            'order' => 20,
            'areas' => ['frontend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Payment::panel-tabs/dev-relay.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Payment::panel-tabs/dev-relay.css'),
            ],
            'query_provider' => 'dev_relay_panel',
            'allowed_operations' => ['status', 'probe', 'stop', 'logs'],
            'contract_version' => 'weline-panel-dev-relay/v1',
            'command' => 'weline-panel:dev-relay',
            'labels' => [
                'hint' => (string)__('左：实时日志 · 右：发送'),
                'liveTitle' => (string)__('worker 实时日志'),
                'replayTitle' => (string)__('本机 SSE 重放'),
                'realtime' => (string)__('实时刷新'),
                'webhookTitle' => (string)__('Provider Webhook（复制到支付后台）'),
                'copy' => (string)__('复制'),
                'copied' => (string)__('已复制'),
                'searchPlaceholder' => (string)__('搜索支付方式 / Provider / 端点编码'),
                'send' => (string)__('发送探测'),
                'refresh' => (string)__('刷新'),
                'stop' => (string)__('关闭'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        if ((string)($context['area'] ?? 'frontend') !== 'frontend') {
            return false;
        }
        if (\class_exists(\Weline\Maintenance\Service\MaintenanceDevPreview::class)) {
            return \Weline\Maintenance\Service\MaintenanceDevPreview::isAvailable();
        }
        return \defined('DEV') && DEV;
    }
}
