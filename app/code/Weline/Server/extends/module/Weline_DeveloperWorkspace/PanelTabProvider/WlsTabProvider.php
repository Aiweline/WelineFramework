<?php

declare(strict_types=1);

namespace Weline\Server\Extends\Module\Weline_DeveloperWorkspace\PanelTabProvider;

use Weline\DeveloperWorkspace\Interface\PanelTabProviderInterface;
use Weline\Framework\View\PublicStaticUrl;

/**
 * WLS 服务面板 Tab（原 Weline_DeveloperWorkspace::backend::partials::dev-tool-panel::tabs-after Hook 迁移）。
 */
class WlsTabProvider implements PanelTabProviderInterface
{
    public function getManifest(): array
    {
        return [
            'id' => 'wls',
            'parent' => null,
            'module' => 'Weline_Server',
            'title' => (string)__('WLS 服务'),
            'icon' => 'server',
            'order' => 40,
            'areas' => ['frontend', 'backend'],
            'entry' => [
                'js' => PublicStaticUrl::fromModuleSource('Weline_Server::panel-tabs/wls.js'),
                'css' => PublicStaticUrl::fromModuleSource('Weline_Server::panel-tabs/wls.css'),
            ],
            'query_provider' => 'wls_panel',
            'allowed_operations' => [
                'runtime',
                'summary',
                'requests',
                'requestDetail',
                'services',
                'clear',
                'attackStats',
                'healthAllowCookie',
            ],
            'contract_version' => 'weline-panel-wls/v1',
            'command' => 'weline-panel:wls',
            'labels' => [
                'heading' => (string)__('WLS (Weline Server) 服务与性能诊断'),
                'refresh' => (string)__('刷新'),
                'loading' => (string)__('检测 WLS 服务...'),
                'detectError' => (string)__('检测 WLS 服务时发生错误'),
                'restrictedTitle' => (string)__('WLS 可能正在运行'),
                'restrictedDesc' => (string)__('健康检查接口仅允许本机访问。您通过外网或 Nginx 反向代理访问时，此处无法获取详情。'),
                'notWlsTitle' => (string)__('未检测到 WLS 服务'),
                'notWlsDesc' => (string)__('当前页面可能由 Apache/Nginx 或 PHP 内置服务器提供'),
                'docsGuide' => (string)__('WLS 使用指南'),
                'docsServer' => (string)__('Server 模块文档'),
                'sectionRuntime' => (string)__('请求处理'),
                'sectionWorkers' => (string)__('Worker 分配'),
                'sectionSecurity' => (string)__('安全监控'),
                'sectionLinks' => (string)__('快速链接'),
                'sectionPerformance' => (string)__('性能诊断'),
                'runtimeTitle' => (string)__('当前请求处理信息'),
                'running' => (string)__('● 运行中'),
                'currentRequest' => (string)__('当前请求'),
                'port' => (string)__('端口'),
                'instance' => (string)__('实例'),
                'requestCount' => (string)__('已处理请求'),
                'connections' => (string)__('当前连接'),
                'activeRequests' => (string)__('活跃请求'),
                'memory' => (string)__('内存使用'),
                'uptime' => (string)__('运行时间'),
                'workersTitle' => (string)__('各 Worker 分配次数'),
                'recentRequests' => (string)__('最近请求'),
                'workerHint' => (string)__('刷新页面或点击「刷新」多次，即可看到各 Worker 被分配的次数。'),
                'refreshAttack' => (string)__('刷新攻击统计'),
                'healthUrlLabel' => (string)__('健康检查'),
                'healthAllowCookie' => (string)__('放行健康检查（开发模式）'),
                'monitorPanel' => (string)__('监控面板'),
                'attackLog' => (string)__('攻击日志'),
                'perfTitle' => (string)__('WLS 性能诊断'),
                'perfWaiting' => (string)__('等待加载性能快照...'),
                'perfLoading' => (string)__('正在加载 WLS 性能快照...'),
                'perfDetailWaiting' => (string)__('等待加载 WLS 性能明细...'),
                'perfDetailLoading' => (string)__('正在加载 WLS 性能明细...'),
                'perfDetailFail' => (string)__('WLS 性能诊断加载失败'),
                'refreshSummary' => (string)__('刷新快照'),
                'publishReport' => (string)__('发布 AI 报告'),
                'refreshDetail' => (string)__('刷新明细'),
                'reportPublished' => (string)__('AI 报告已写入 window.__WELINE_PANEL_REPORT__ 和 script#weline-panel-report'),
                'totalAttacks' => (string)__('总攻击'),
                'blockedAttacks' => (string)__('已拦截'),
                'cdnNotifications' => (string)__('CDN通知'),
                'byType' => (string)__('按类型'),
                'scanWarnings' => (string)__('扫描特征警告'),
                'loadFail' => (string)__('加载失败'),
            ],
        ];
    }

    public function isAvailable(array $context): bool
    {
        return true;
    }
}
