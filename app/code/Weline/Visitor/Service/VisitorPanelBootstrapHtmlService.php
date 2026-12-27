<?php

declare(strict_types=1);

namespace Weline\Visitor\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\DeveloperAccessPolicy;
use Weline\Framework\View\PublicThemeNamespace;

/**
 * 事件沙盒监视器（event-sandbox-monitor）按需引导 HTML。
 *
 * 访问事件 Tab 已由 VisitorTabProvider + panel-tabs/visitor.js 懒水合接管，
 * 本服务不再注入任何面板 Tab 注册脚本或面板 bundle 加载器；
 * 仅保留用户在 Cookie / sessionStorage 显式开启开关时的事件监视脚本加载。
 */
class VisitorPanelBootstrapHtmlService
{
    private const PANEL_SCRIPT_VERSION = '20261017-event-scope-2';

    public function shouldInject(): bool
    {
        try {
            return (bool)ObjectManager::getInstance(DeveloperAccessPolicy::class)->shouldInjectBootstrap();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 返回可拼接到 </body> 前的沙盒监视脚本引导标签；策略拒绝时返回空串。
     * 永不输出面板队列、registerTab 或面板静态包加载代码。
     */
    public function render(): string
    {
        if (!$this->shouldInject()) {
            return '';
        }

        $assistantScriptUrl = $this->moduleStaticUrl('Weline/Visitor', 'js/event-sandbox-monitor.js')
            . '?v=' . self::PANEL_SCRIPT_VERSION . '-wesm';
        $assistantScriptUrlJson = \json_encode(
            $assistantScriptUrl,
            \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP
        );
        if (!\is_string($assistantScriptUrlJson)) {
            return '';
        }

        return <<<HTML
<script data-no-extract="true"
        data-load-order="last"
        data-wesm-bootstrap="1">
(function () {
  var SRC = {$assistantScriptUrlJson};
  function need() {
    try {
      if (sessionStorage.getItem('weline_event_sandbox_monitor_v1') === '1') return true;
      if (sessionStorage.getItem('weline_lifecycle_assistant_v1') === '1') return true;
      if (/(^|;\\s*)weline_event_sandbox_monitor=1(;|$)/.test(String(document.cookie || ''))) return true;
      return /(^|;\\s*)weline_lifecycle_assistant=1(;|$)/.test(String(document.cookie || ''));
    } catch (e) { return false; }
  }
  function load() {
    if (window.WelineEventSandboxMonitor) return;
    if (document.querySelector('script[data-weline-event-sandbox-monitor-bundle="true"],script[data-wesm-src]')) return;
    var s = document.createElement('script');
    s.src = SRC;
    s.async = false;
    s.setAttribute('data-wesm-src', '1');
    s.setAttribute('data-weline-event-sandbox-monitor-bundle', 'true');
    (document.body || document.documentElement).appendChild(s);
  }
  if (need()) load();
})();
</script>
HTML;
    }

    private function moduleStaticUrl(string $modulePath, string $file): string
    {
        $url = '/' . \trim($modulePath, '/') . '/view/statics/' . \ltrim($file, '/');
        if (\defined('PROD') && PROD) {
            $themePath = PublicThemeNamespace::resolve(
                (string)(Env::getInstance()->getTheme()['path'] ?? 'Weline/Theme/view/theme')
            );
            $url = '/static/' . \trim($themePath, '/') . $url;
        }

        return $url;
    }
}
