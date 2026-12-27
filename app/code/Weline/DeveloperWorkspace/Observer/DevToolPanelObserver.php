<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Observer;

use Weline\DeveloperWorkspace\Service\DevToolPayloadStore;
use Weline\DeveloperWorkspace\Service\PanelAccessService;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\RuntimeCachePolicy;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\View\PublicStaticUrl;
use Weline\Framework\View\TemplateSourceMarker;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * 向 HTML 页面注入极简引子（只监听 weline 键盘词 / weline-panel:open，零外链预载）。
 *
 * Trace 落盘契约：
 * - 只有开发者显式武装（TraceGate::isArmed）或带有效穿章且显式声明 X-Weline-Trace 的请求才写入存储；
 *   普通访客与仅注入引子的请求绝不写 trace 文件/缓存。
 * - trace 存储采用非破坏读取 + TTL 过期，不再读一次即删。
 * - 壳 HTML 不做跨请求缓存（由 panel_core.panelShell 按需渲染）。
 */
class DevToolPanelObserver implements ObserverInterface
{
    public const BOOT_ASSET_VERSION = '20261225-provider-final1';

    private const TRACE_FLUSH_EVENT = 'Weline_Framework::telemetry::trace_flush';
    private const TRACE_TTL_SECONDS = 300;

    private Request $request;
    private DevToolPayloadStore $payloadStore;

    public function __construct(Request $request, ?DevToolPayloadStore $payloadStore = null)
    {
        $this->request = $request;
        $this->payloadStore = $payloadStore ?? new DevToolPayloadStore();
    }

    public function execute(Event &$event): void
    {
        $eventName = (string)$event->getName();
        if ($eventName === self::TRACE_FLUSH_EVENT) {
            $this->finalizeTracePayloadStore($event);
            return;
        }

        if ($eventName === 'Weline_Framework::App::run_after' && Runtime::isPersistent()) {
            return;
        }

        $payload = $this->resolvePayload($event);
        if ($payload === null) {
            return;
        }

        try {
            if ($this->request->isAjax()
                || $this->request->isApiFrontend()
                || $this->request->isApiBackend()
                || $this->request->isIframe()) {
                if ($eventName === 'Weline_Framework::App::run_after') {
                    $this->finalizeTracePayloadStore($event);
                }
                return;
            }

            $result = $payload['result'] ?? '';
            if (!\is_string($result) || $result === '' || !$this->isHtmlResponse($result)) {
                if ($eventName === 'Weline_Framework::App::run_after') {
                    $this->finalizeTracePayloadStore($event);
                }
                return;
            }

            $requestId = TraceGate::ensureRequestId();
            $this->setRequestIdHeader($requestId);

            $panelAccess = new PanelAccessService();
            if ($panelAccess->shouldInjectBootstrap() && !TraceGate::shouldSkipForCurrentRequest()) {
                $panelAlreadyInjected = stripos($result, 'id="dev-tool-panel"') !== false
                    || stripos($result, 'data-weline-panel-bootstrap') !== false;
                if (!$panelAlreadyInjected) {
                    $bootstrap = $this->renderLazyPanelLoader($requestId);
                    $bodyClosePos = \stripos($result, '</body>');
                    if ($bodyClosePos !== false) {
                        $result = \substr($result, 0, $bodyClosePos) . $bootstrap . \substr($result, $bodyClosePos);
                    } else {
                        $result .= $bootstrap;
                    }
                    $payload['result'] = $result;
                    $this->writeBackPayload($event, $payload);
                }
            }

            if ($eventName === 'Weline_Framework::App::run_after') {
                $this->finalizeTracePayloadStore($event);
            }
        } catch (\Throwable $e) {
            \w_log_error('DevToolPanel inject failed: ' . $e->getMessage(), [], 'developer_workspace');
            if ($eventName === 'Weline_Framework::App::run_after') {
                try {
                    $this->finalizeTracePayloadStore($event);
                } catch (\Throwable) {
                }
            }
        }
    }

    private function finalizeTracePayloadStore(?Event $event = null): void
    {
        $requestId = '';
        if ($event !== null) {
            $data = $event->getData('data');
            if (\is_array($data)) {
                $requestId = (string)($data['request_id'] ?? '');
            }
        }
        if ($requestId === '') {
            try {
                $requestId = TraceGate::ensureRequestId();
            } catch (\Throwable) {
                return;
            }
        }
        if ($requestId !== '' && $this->shouldStoreTracePayload($requestId)) {
            $this->storeTracePayload($requestId);
        }
    }

    private function storeTracePayload(string $requestId): void
    {
        try {
            $payload = TraceGate::exportCompactPayload();
            if (!isset($payload['summary']) || !\is_array($payload['summary'])) {
                $payload['summary'] = [];
            }
            $payload['request_id'] = $requestId;
            $payload['summary']['request_id'] = $requestId;
            if ((int)($payload['summary']['span_count'] ?? 0) <= 0) {
                return;
            }
            $this->payloadStore->set('trace', 'trace:' . $requestId, $payload, $this->traceTtl());
        } catch (\Throwable $e) {
            \w_log_warning('Trace store skipped: ' . $e->getMessage(), [], 'developer_workspace');
        }
    }

    private function shouldStoreTracePayload(string $requestId): bool
    {
        if (\defined('ENV_TEST') && ENV_TEST) {
            return TraceGate::isArmed();
        }
        if (TraceGate::isArmed()) {
            return true;
        }

        // 显式追踪声明也必须通过面板穿章鉴权，防止访客自造 header 触发写盘。
        $header = $this->request->getHeader('X-Weline-Trace');
        if (\is_array($header)) {
            $header = $header[0] ?? '';
        }
        $query = $this->request->getGet('weline_trace', '');
        foreach ([$header, $query] as $candidate) {
            if (\in_array(\strtolower(\trim((string)$candidate)), ['1', 'true', 'yes', 'on'], true)) {
                return (new PanelAccessService())->canAccessApi($this->request);
            }
        }

        $rate = (float)Env::get('dev_tool.panel.wls_trace_sample_rate', 0.0);
        $rate = \max(0.0, \min(1.0, $rate));
        if ($rate <= 0.0) {
            return false;
        }
        if ($rate >= 1.0) {
            return true;
        }
        $bucket = (int)(\hexdec(\substr(\hash('sha256', $requestId), 0, 8)) % 10000);

        return $bucket < (int)\round($rate * 10000);
    }

    private function traceTtl(): int
    {
        $ttl = ObjectManager::getInstance(RuntimeCachePolicy::class)->ttl('dev.trace_ttl', self::TRACE_TTL_SECONDS);

        return \max(60, \min(self::TRACE_TTL_SECONDS, (int)$ttl));
    }

    /**
     * 极简内联引子：不预拉任何外链 JS，只在输入 weline 或收到 weline-panel:open 时拉 boot.js。
     */
    public function renderLazyPanelLoader(string $requestId): string
    {
        $bootSrc = \htmlspecialchars(
            PublicStaticUrl::fromModuleSource(
                'Weline_DeveloperWorkspace::panel-shell/boot.js'
            ) . '?v=' . self::BOOT_ASSET_VERSION,
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8'
        );
        $shellCss = \htmlspecialchars(
            PublicStaticUrl::fromModuleSource('Weline_DeveloperWorkspace::panel-shell/shell.css'),
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8'
        );
        $devMode = (new PanelAccessService())->isDeveloperMode() ? '1' : '0';
        $templateInspector = $this->renderTemplateInspectorScript();

        return <<<HTML
<script data-weline-panel-bootstrap="1" data-dev-mode="{$devMode}" data-boot-src="{$bootSrc}" data-shell-css="{$shellCss}" data-no-extract="true">(function(d,w){if(w.__WELINE_PANEL_BOOT__)return;w.__WELINE_PANEL_BOOT__=1;var buf='',s=d.currentScript,bs=s?s.getAttribute('data-boot-src'):'';function loadBoot(mode){if(w.WelinePanelBoot&&typeof w.WelinePanelBoot.open==='function'){w.WelinePanelBoot.open({resumeCold:mode==='cold-resume'});return}w.__WELINE_PANEL_PENDING_OPEN__=mode||1;if(!bs||d.getElementById('weline-panel-boot-js'))return;var x=d.createElement('script');x.id='weline-panel-boot-js';x.src=bs;x.async=true;(d.body||d.documentElement).appendChild(x)}try{if(w.sessionStorage&&sessionStorage.getItem('weline_speed_cold_run')){var lcp=[],cls=[],lt=[],obs=[];function push(list,e){list.push(e)}['largest-contentful-paint','layout-shift','longtask'].forEach(function(t){try{var o=new PerformanceObserver(function(l){l.getEntries().forEach(function(e){push(t==='largest-contentful-paint'?lcp:(t==='layout-shift'?cls:lt),e)})});o.observe({type:t,buffered:true});obs.push(o)}catch(_){}});function sel(el){try{if(!el)return'';if(el.id)return'#'+el.id;var s=el.tagName.toLowerCase(),c=(el.className&&typeof el.className==='string')?el.className.trim().split(/\s+/).slice(0,2).join('.'):'';return s+(c?'.'+c:'')}catch(_){return''}}var done=false;function finish(){if(done)return;done=true;obs.forEach(function(o){try{o.disconnect()}catch(_){}});var lcpLast=lcp.length?lcp[lcp.length-1]:null,clsSum=0,srcMap=[];cls.forEach(function(c){if(c.hadRecentInput)return;clsSum+=c.value||0;(c.sources||[]).forEach(function(s){if(s.node)srcMap.push({selector:sel(s.node),value:c.value||0,currentRect:s.currentRect?{x:Math.round(s.currentRect.x),y:Math.round(s.currentRect.y),width:Math.round(s.currentRect.width),height:Math.round(s.currentRect.height)}:null})})});var nav=(performance.getEntriesByType('navigation')[0]||{}),fcp=0;performance.getEntriesByType('paint').forEach(function(p){if(p.name==='first-contentful-paint')fcp=p.startTime});var tbt=0;lt.forEach(function(e){if(e.duration>50)tbt+=e.duration-50});try{sessionStorage.setItem('weline_speed_cold_metrics',JSON.stringify({mode:'cold',frozenAt:Date.now(),lcp:{time:lcpLast?lcpLast.startTime:0,url:lcpLast&&lcpLast.url||'',size:lcpLast&&lcpLast.size||0,selector:lcpLast?sel(lcpLast.element):''},cls:{value:Math.round(clsSum*10000)/10000,sources:srcMap.slice(0,8)},longtasks:{count:lt.length,tbt:Math.round(tbt)},nav:{ttfb:nav.responseStart||0,fcp:fcp,domInteractive:nav.domInteractive||0,loadEnd:nav.loadEventEnd||nav.duration||0},resources:{count:performance.getEntriesByType('resource').length}}));sessionStorage.removeItem('weline_speed_cold_run')}catch(_){}loadBoot('cold-resume')}var t0=Date.now(),minWait=1700;function tick(){if(done)return;var nav2=(performance.getEntriesByType('navigation')[0]||{});var base=nav2.loadEventEnd||nav2.duration||0,elapsed=Date.now()-t0;if(elapsed>=minWait||elapsed>=6000)finish();else setTimeout(tick,200)}if(d.readyState==='complete')setTimeout(tick,200);else w.addEventListener('load',function(){setTimeout(tick,100)},{once:true});setTimeout(finish,8000);return}}catch(coldErr){if(w.console&&w.console.warn)w.console.warn('[WelineColdBoot] init fallback',coldErr);try{sessionStorage.removeItem('weline_speed_cold_run')}catch(_){}loadBoot('cold-resume');return}function go(){loadBoot('manual')}d.addEventListener('keydown',function(e){if(e.ctrlKey||e.metaKey||e.altKey||e.isComposing||!e.key||e.key.length!==1)return;var t=e.target;if(t&&(t.isContentEditable||/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)))return;buf=(buf+e.key.toLowerCase()).slice(-6);if(buf==='weline'){buf='';go()}},true);w.addEventListener('weline-panel:open',go)})(document,window);</script>{$templateInspector}
HTML;
    }

    private function renderTemplateInspectorScript(): string
    {
        if (!TemplateSourceMarker::isActive()) {
            return '';
        }
        $attributes = [
            'src' => PublicStaticUrl::fromDevWebPath(
                '/Weline/DeveloperWorkspace/view/statics/js/template-inspector.js?v=1.3.36'
            ),
            'data-label-layout' => InlinePhraseMarker::plain('布局'),
            'data-label-partial' => InlinePhraseMarker::plain('片段'),
            'data-label-widget' => InlinePhraseMarker::plain('部件'),
            'data-label-hook' => InlinePhraseMarker::plain('钩子'),
            'data-label-template' => InlinePhraseMarker::plain('模板'),
            'data-label-hint' => InlinePhraseMarker::plain('Alt + 点击复制引用链'),
            'data-label-copied' => InlinePhraseMarker::plain('已复制'),
            'data-label-copy-failed' => InlinePhraseMarker::plain('复制失败，请检查剪贴板权限'),
        ];
        $html = '<script defer data-weline-template-inspector';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return $html . '></script>';
    }

    /**
     * 按需渲染纯壳 HTML（不跨请求缓存、不执行扩展 Hook，文案按当前请求语言生成）。
     */
    public function renderPanelShell(): string
    {
        $templatePath = \dirname(__DIR__) . '/view/hooks/dev-tool-panel.phtml';
        if (!\is_file($templatePath)) {
            return '';
        }

        $isBackend = $this->request->isBackend();
        $versionMeta = $this->resolvePanelVersionMeta();

        return TemplateSourceMarker::suspended(function () use ($templatePath, $isBackend, $versionMeta): string {
            FiberOutputBuffer::beginCapture();
            try {
                $panelType = $isBackend ? 'backend' : 'frontend';
                $showCloseButton = true;
                $systemVersion = $versionMeta['systemVersion'];
                $deployVersion = $versionMeta['deployVersion'];
                $themePublishedVersionId = $versionMeta['themePublishedVersionId'];
                $themePublishedVersion = $versionMeta['themePublishedVersion'];
                $extraTabsHtml = '';
                $extraSearchAreasHtml = '';
                include $templatePath;
                return FiberOutputBuffer::endCapture();
            } catch (\Throwable) {
                FiberOutputBuffer::discardCapture();
                return '';
            }
        });
    }

    /**
     * 兼容旧入口名：同样不缓存、按需渲染。
     */
    public function renderPanel(): string
    {
        return $this->renderPanelShell();
    }

    private function resolvePanelVersionMeta(): array
    {
        $systemVersion = 'unknown';
        try {
            $meta = include BP . 'app/code/Weline/Framework/etc/module.php';
            if (\is_array($meta) && !empty($meta['version'])) {
                $systemVersion = (string)$meta['version'];
            }
        } catch (\Throwable) {
        }

        $deployVersion = '';
        try {
            if (\class_exists(\Weline\Deploy\Service\DeployReleaseRuntimeService::class)) {
                $deployRuntime = ObjectManager::getInstance(\Weline\Deploy\Service\DeployReleaseRuntimeService::class);
                $deployVersion = (string)$deployRuntime->getDeployVersion();
            }
        } catch (\Throwable) {
        }

        $themePublishedVersionId = '';
        $themePublishedVersion = '';
        try {
            if (\class_exists(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class)) {
                $resolver = ObjectManager::getInstance(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class);
                $resolved = $resolver->resolve();
                $themePublishedVersionId = (string)($resolved['themePublishedVersionId'] ?? '');
                $themePublishedVersion = (string)($resolved['themePublishedVersion'] ?? '');
            }
        } catch (\Throwable) {
        }

        return [
            'systemVersion' => $systemVersion,
            'deployVersion' => $deployVersion !== '' ? $deployVersion : 'n/a',
            'themePublishedVersionId' => $themePublishedVersionId,
            'themePublishedVersion' => $themePublishedVersion,
        ];
    }

    private function isHtmlResponse(string $output): bool
    {
        if (\strncmp($output, 'WQB1', 4) === 0 || \str_starts_with($output, "\x1f\x8b")) {
            return false;
        }
        try {
            $encoding = $this->request->getResponse()->getHeader('Content-Encoding');
            $encoding = \strtolower(\trim(\is_array($encoding) ? (string)($encoding[0] ?? '') : (string)$encoding));
            if ($encoding !== '' && $encoding !== 'identity') {
                return false;
            }
        } catch (\Throwable) {
        }

        $trimmed = \trim($output);
        if ($trimmed === '') {
            return false;
        }
        if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[' || \stripos($trimmed, '<?xml') === 0) {
            return false;
        }

        return \stripos($output, '<html') !== false
            || \stripos($output, '<!doctype') !== false
            || \stripos($output, '<body') !== false;
    }

    private function resolvePayload(Event $event): ?array
    {
        $telemetryData = $event->getData('data');
        if (\is_array($telemetryData)) {
            return $telemetryData;
        }
        $legacyResult = $event->getData('result');
        if (\is_string($legacyResult)) {
            return ['result' => $legacyResult, 'trace' => ['spans' => []]];
        }

        return null;
    }

    private function writeBackPayload(Event $event, array $payload): void
    {
        if (\is_array($event->getData('data'))) {
            if (\array_key_exists('result', $payload)) {
                $event->setData('result', (string)($payload['result'] ?? ''));
            }
            return;
        }
        $event->setData('result', (string)($payload['result'] ?? ''));
    }

    private function setRequestIdHeader(string $requestId): void
    {
        try {
            $this->request->getResponse()->setHeader('X-Weline-Request-Id', $requestId);
        } catch (\Throwable) {
        }
    }
}
