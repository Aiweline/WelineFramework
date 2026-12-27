<?php

declare(strict_types=1);

namespace Weline\Visitor\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Context;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\PublicThemeNamespace;

/**
 * 生成前台访客像素引导 HTML（配置 + pixel.js 懒加载）。
 *
 * 与主题 hook Weline_Theme::frontend::layouts::base::body-end 行为一致，
 * 供绕过主题 layout 自建整页输出的渲染链路（如 PageBuilder ai_html 页面）注入使用。
 *
 * 开发面板 Tab 不在此服务职责内，见 VisitorPanelBootstrapHtmlService /
 * VisitorPanelBootstrapObserver 的框架全局注入。
 */
class PixelBootstrapHtmlService
{
    private const PIXEL_SCRIPT_VERSION = '20261215-consent-hydrate2';
    /** Request-scoped: header widget already emitted bootstrap HTML this request. */
    public const EMITTED_REQUEST_KEY = 'visitor.pixel_bootstrap_html.emitted.v1';

    public function __construct(
        private readonly VisitorTrackingConfig $trackingConfig
    ) {
    }

    public static function wasEmittedThisRequest(): bool
    {
        if (!Context::hasCurrent()) {
            return false;
        }
        // WLS 每请求多 Fiber/可见中间 reset：Context 局部标记会丢，请求内共享存储
        // （按 request id 隔离、cleanup 时清除）才是跨 Fiber 的权威；两处都查以防早期路径。
        return (bool)RequestContext::sharedGet(self::EMITTED_REQUEST_KEY, false)
            || (bool)RequestContext::get(self::EMITTED_REQUEST_KEY, false);
    }

    public static function markEmittedThisRequest(): void
    {
        if (Context::hasCurrent()) {
            RequestContext::set(self::EMITTED_REQUEST_KEY, true);
            RequestContext::sharedSet(self::EMITTED_REQUEST_KEY, true);
        }
    }

    /**
     * 返回可直接拼接到页头/页尾的引导 HTML；像素与 GA4 均被禁用时返回空串。
     *
     * @param array{eager?:bool} $options eager=true：header 部件路径，解析后立刻拉 pixel.js（带 track 队列）
     */
    public function render(array $options = []): string
    {
        $eager = !empty($options['eager']);
        $config = $this->trackingConfig->getRuntimeConfig();

        $pixelEnabled = !empty($config['pixel']['enabled']);
        $ga4Enabled = !empty($config['ga4']['enabled']);

        // 与主题 hook 保持一致：允许通过事件关闭像素输出
        $pixelName = 'weshop_storefront_behavior';
        $eventData = new DataObject([
            'pixel_code' => '',
            'name' => $pixelName,
            'enable' => $pixelEnabled ? 1 : 0,
        ]);
        try {
            /** @var EventsManager $eventsManager */
            $eventsManager = ObjectManager::getInstance(EventsManager::class);
            $eventsManager->dispatch('Weline_Visitor::taglib_pixel', $eventData);
        } catch (\Throwable) {
            // 事件系统不可用时按配置值继续
        }
        $pixelEnabled = $pixelEnabled && !empty($eventData->getData('enable'));
        $config['pixel']['enabled'] = $pixelEnabled;

        if (!$pixelEnabled && !$ga4Enabled) {
            return '';
        }

        // Always emit when asked: early-return on wasEmitted caused empty chrome shells when
        // a cached chrome peek marked the request before a live chrome.phtml include.
        $html = $this->renderPixelBootstrap($config, $pixelName, $eager);
        if ($html !== '') {
            self::markEmittedThisRequest();
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function renderPixelBootstrap(array $config, string $pixelName, bool $eager = false): string
    {
        $configJson = \json_encode(
            $config,
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP
        );
        if ($configJson === false) {
            $configJson = '{}';
        }

        // Site cookies are HttpOnly — inject readable env for GA4 funnel attribution.
        $pixelEnvJson = \json_encode(
            $this->buildPixelEnvironmentPayload(),
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP
        );
        if ($pixelEnvJson === false) {
            $pixelEnvJson = '{}';
        }

        $scriptUrl = $this->moduleStaticUrl('Weline/Visitor', 'js/pixel.js') . '?v=' . self::PIXEL_SCRIPT_VERSION;
        // pixel.js 通过 Weline.Api.resource('visitor') 走 worker 通道上报；
        // 自建整页的渲染链路没有 theme.js，需要一并加载 API 运行时。
        // Api/Worker must share Frontend deploy assetVersion — NEVER Pixel's sticky
        // PIXEL_SCRIPT_VERSION (looked like "old theme" and dual-loaded Scope client).
        $frontendAssetVersion = $this->resolveFrontendApiAssetVersion();
        $apiScriptUrl = $this->moduleStaticUrl('Weline/Frontend', 'js/weline-api.js')
            . '?v=' . \rawurlencode($frontendAssetVersion);
        // 自建页面无 theme.js 提供的 DEV 标记，weline-api.js 会按 PROD 规则解析 worker URL，
        // 这里由服务端直接给出正确地址，避免 404。
        $workerScriptUrl = $this->moduleStaticUrl('Weline/Frontend', 'js/weline-api-worker.js')
            . '?v=' . \rawurlencode($frontendAssetVersion);
        $safePixelName = \htmlspecialchars($pixelName, \ENT_QUOTES, 'UTF-8');
        $eagerJs = $eager ? 'true' : 'false';

        return <<<HTML
<script data-weline-pixel-bootstrap="1" data-weline-pixel-eager="{$eagerJs}">
(function () {
    'use strict';

    var visitorTrackingConfig = {$configJson};
    var eagerLoad = {$eagerJs};
    window.__WelineVisitorTrackingConfig = visitorTrackingConfig;
    window.__WelinePixelEnv = Object.assign({}, window.__WelinePixelEnv || {}, {$pixelEnvJson});
    window.__SITE_GA4__ = Object.assign({}, window.__SITE_GA4__ || {}, visitorTrackingConfig.ga4 || {}, {
        source: (visitorTrackingConfig.ga4 && visitorTrackingConfig.ga4.source) || 'Weline_Visitor SystemConfig'
    });
    try {
        window.dispatchEvent(new CustomEvent('weline:visitor-tracking-config', { detail: visitorTrackingConfig }));
    } catch (error) {
    }

    // track 队列：pixel.js 未就绪时先缓冲，避免结账确认等业务 track 静默丢事件。
    window.__WelinePixelPending = window.__WelinePixelPending || [];
    if (!window.WelinePixel || typeof window.WelinePixel.track !== 'function') {
        window.WelinePixel = {
            track: function () {
                window.__WelinePixelPending.push({ fn: 'track', args: Array.prototype.slice.call(arguments) });
            }
        };
    }

    if (window.__WelinePixelLazyScheduled) {
        if (eagerLoad && typeof window.__WelineLoadPixel === 'function') {
            window.__WelineLoadPixel('header-widget-reentry');
        }
        return;
    }
    window.__WelinePixelLazyScheduled = true;

    function isLocalDevHost() {
        try {
            var host = String(window.location && window.location.hostname || '');
            return !!(window.DEV
                || window.WELINE_ENV === 'DEV'
                || window.__WELINE_DEBUG__
                || host === 'localhost'
                || host === '127.0.0.1'
                || /\\.(?:test\\.weline\\.com|weline\\.test)$/i.test(host));
        } catch (e) {
            return !!(window.DEV || window.WELINE_ENV === 'DEV');
        }
    }

    // Console noise follows deploy mode only — PROD on *.test.weline.com must stay quiet.
    function isDevConsoleEnabled() {
        return !!(window.DEV || window.WELINE_ENV === 'DEV' || window.__WELINE_DEBUG__);
    }

    function devLog() {
        if (!isDevConsoleEnabled() || typeof console === 'undefined' || typeof console.log !== 'function') {
            return;
        }
        var args = Array.prototype.slice.call(arguments);
        args.unshift('[WelinePixel]');
        console.log.apply(console, args);
    }

    function flushPendingTracks() {
        var q = window.__WelinePixelPending || [];
        window.__WelinePixelPending = [];
        if (!q.length || !window.WelinePixel || typeof window.WelinePixel.track !== 'function') {
            return;
        }
        // 跳过仍是 stub 的情况（pixel.js 未真正替换）
        if (window.WelinePixel.__welineStub) {
            window.__WelinePixelPending = q;
            return;
        }
        for (var i = 0; i < q.length; i++) {
            try {
                window.WelinePixel.track.apply(window.WelinePixel, q[i].args || []);
            } catch (eFlush) {
            }
        }
    }

    function loadWelinePixel(reason) {
        if (window.__WelinePixelLazyLoaded || window.__WelinePixelLoaded) {
            flushPendingTracks();
            return;
        }

        window.__WelinePixelLazyLoaded = true;
        window.__WelinePixelName = '{$safePixelName}';
        // Prefer Frontend ModuleLoader (weline.js + runtime-config). Only self-inject
        // Api on self-built pages without that runtime — never dual-load on storefront
        // (eager Pixel runs before defer weline.js → second Api → scope-bootstrap spam / 401).
        if (!(window.Weline && window.Weline.Api && window.Weline.Api.__full)) {
            var hasFrontendRuntime = false;
            try {
                hasFrontendRuntime = !!(document.getElementById('weline-frontend-runtime-config')
                    || document.querySelector('script[src*="weline.js"]'));
            } catch (_runtimeDetectError) {
                hasFrontendRuntime = false;
            }
            if (!hasFrontendRuntime) {
                var hasApiScript = false;
                try {
                    hasApiScript = Array.prototype.some.call(document.scripts || [], function (s) {
                        return /\\/weline-api\\.js(\\?|$)/i.test(String(s && s.src || ''));
                    });
                } catch (_hasApiScriptError) {
                    hasApiScript = false;
                }
                if (!hasApiScript) {
                    window.WelineApiConfig = Object.assign({}, window.WelineApiConfig || {});
                    if (!window.WelineApiConfig.workerUrl) {
                        window.WelineApiConfig.workerUrl = '{$workerScriptUrl}';
                    }
                    var apiScript = document.createElement('script');
                    apiScript.src = '{$apiScriptUrl}';
                    apiScript.async = true;
                    document.head.appendChild(apiScript);
                }
            }
        }
        var script = document.createElement('script');
        script.src = '{$scriptUrl}';
        script.async = true;
        script.onload = function () {
            flushPendingTracks();
            devLog('loaded', { reason: reason || 'schedule', hasTrack: !!(window.WelinePixel && window.WelinePixel.track) });
        };
        script.onerror = function () {
            devLog('load-failed', { reason: reason || 'schedule', src: script.src });
        };
        document.head.appendChild(script);
        devLog('loading', { reason: reason || 'schedule', src: script.src });
    }

    function scheduleWelinePixel() {
        // Header 部件 / eager：bootstrap 仍在解析期就绪（track 队列 + 捕获点击不丢事件），
        // 但 329KB 的 pixel.js 拉取推迟到 load 后空闲或首次真实交互，避免抢占 LCP 带宽与首屏长任务。
        if (eagerLoad) {
            var eagerKicked = false;
            var kickEager = function () {
                if (eagerKicked) {
                    return;
                }
                eagerKicked = true;
                loadWelinePixel('header-widget-eager');
            };
            var armEager = function () {
                if ('requestIdleCallback' in window) {
                    window.requestIdleCallback(kickEager, { timeout: 2500 });
                } else {
                    kickEager();
                }
            };
            if (document.readyState === 'complete') {
                armEager();
            } else {
                window.addEventListener('load', armEager, { once: true });
            }
            var onEagerIntent = function () {
                window.removeEventListener('pointerdown', onEagerIntent, true);
                window.removeEventListener('keydown', onEagerIntent, true);
                kickEager();
            };
            window.addEventListener('pointerdown', onEagerIntent, { capture: true, passive: true });
            window.addEventListener('keydown', onEagerIntent, true);
            return;
        }
        // Local/dev: load immediately so CTA clicks are measurable while debugging.
        // Production keeps the delayed idle schedule.
        if (isLocalDevHost()) {
            loadWelinePixel('eager-dev');
            return;
        }
        window.setTimeout(function () {
            if ('requestIdleCallback' in window) {
                window.requestIdleCallback(function () { loadWelinePixel('idle'); }, { timeout: 8000 });
                return;
            }
            window.setTimeout(function () { loadWelinePixel('timeout'); }, 1000);
        }, 3500);
    }

    function closestCta(node) {
        if (!node || !node.closest) {
            return null;
        }
        return node.closest([
            '[data-cta]',
            '[data-cta-event]',
            '[data-pixel-event]',
            '[data-visitor-event]',
            '[data-pb-ai-action]',
            '[class*="weline-pixel::"]',
            'a[class*="-cta"]',
            'button[class*="-cta"]',
            '.pb-c-cta'
        ].join(','));
    }

    function declaredPixelEventName(cta) {
        if (!cta || !cta.getAttribute) {
            return '';
        }
        var attr = String(
            cta.getAttribute('data-visitor-event')
            || cta.getAttribute('data-pixel-event')
            || cta.getAttribute('data-cta-event')
            || ''
        ).trim();
        if (attr) {
            return attr;
        }
        var className = typeof cta.className === 'string' ? cta.className : '';
        var tokens = className.split(/\\s+/);
        for (var i = 0; i < tokens.length; i++) {
            var token = tokens[i];
            if (token.indexOf('weline-pixel::') === 0 && token.indexOf(':value') === -1) {
                return token.replace('weline-pixel::', '');
            }
        }
        return '';
    }

    function enqueuePendingDeclaredTrack(cta, event) {
        var eventName = declaredPixelEventName(cta);
        if (!eventName) {
            return;
        }
        window.__WelinePixelPending = window.__WelinePixelPending || [];
        window.__WelinePixelPending.push({
            fn: 'track',
            args: [
                eventName,
                {
                    trigger: 'click',
                    source: 'behavior_monitor',
                    bootstrap_queued: true
                },
                {
                    element: cta,
                    startedAt: Date.now(),
                    domEvent: event || null
                }
            ]
        });
    }

    // Capture CTA clicks even before pixel.js finishes loading.
    document.addEventListener('click', function (event) {
        var cta = closestCta(event.target);
        if (!cta) {
            return;
        }
        var className = typeof cta.className === 'string' ? cta.className : '';
        var pixelClass = declaredPixelEventName(cta);
        var pixelReady = !!(window.WelinePixel
            && typeof window.WelinePixel.track === 'function'
            && !window.WelinePixel.__welineStub);
        var info = {
            tag: cta.tagName,
            text: ((cta.innerText || cta.textContent || '') + '').trim().slice(0, 80),
            href: cta.getAttribute('href') || cta.href || '',
            action: cta.getAttribute('data-pb-ai-action') || '',
            dataCtaEvent: cta.getAttribute('data-cta-event') || '',
            pixelClass: pixelClass,
            className: className,
            pixelReady: pixelReady
        };
        if (isDevConsoleEnabled()) {
            console.log('[WelineCTA] click', info);
        }
        if (!pixelReady) {
            // 关键声明事件入队，避免「仅 load 脚本、本次数未 track」的偶发丢加购。
            enqueuePendingDeclaredTrack(cta, event);
            loadWelinePixel('cta-click');
        }
    }, true);

    // 标记 stub，便于 flush / CTA 判断真实 pixel.js
    if (window.WelinePixel && !window.__WelinePixelLoaded) {
        window.WelinePixel.__welineStub = true;
    }

    window.__WelineLoadPixel = loadWelinePixel;
    if (eagerLoad) {
        scheduleWelinePixel();
    } else if (document.readyState === 'complete') {
        scheduleWelinePixel();
    } else {
        window.addEventListener('load', scheduleWelinePixel, { once: true });
    }
})();
</script>
HTML;
    }

    /**
     * Server-injected pixel environment (cookies are HttpOnly and invisible to JS).
     *
     * @return array<string, string>
     */
    private function buildPixelEnvironmentPayload(): array
    {
        $websiteUrl = (string)WelineEnv::server('WELINE_WEBSITE_URL', '');
        if ($websiteUrl === '') {
            $websiteUrl = (string)WelineEnv::serverOrGlobal('WELINE_WEBSITE_URL', '');
        }
        try {
            if ($websiteUrl !== '' && \str_contains($websiteUrl, '%')) {
                $decoded = \rawurldecode($websiteUrl);
                if (\is_string($decoded) && $decoded !== '') {
                    $websiteUrl = $decoded;
                }
            }
        } catch (\Throwable) {
        }

        return [
            'website_id' => (string)WelineEnv::serverOrGlobal('WELINE_WEBSITE_ID', ''),
            'website_code' => (string)WelineEnv::serverOrGlobal('WELINE_WEBSITE_CODE', ''),
            'website_url' => $websiteUrl,
            'language' => WelineEnv::getLang(),
            'currency' => WelineEnv::getCurrency(),
        ];
    }

    /**
     * Align api/worker cache-bust with Frontend header assetVersion
     * (deploy_version + max Frontend api/worker/weline.js mtime).
     */
    private function resolveFrontendApiAssetVersion(): string
    {
        $deployVersion = '';
        $deployMetaPath = VAR_DIR . 'deploy/current.json';
        if (\is_file($deployMetaPath)) {
            try {
                $decoded = \json_decode((string)@\file_get_contents($deployMetaPath), true);
                if (\is_array($decoded)) {
                    $deployVersion = \trim((string)($decoded['deploy_version'] ?? ''));
                }
            } catch (\Throwable) {
                $deployVersion = '';
            }
        }
        if ($deployVersion === '') {
            $deployVersion = 'dev';
        }
        $mtime = 0;
        foreach ([
            BP . 'app/code/Weline/Frontend/view/statics/js/weline-api.js',
            BP . 'app/code/Weline/Frontend/view/statics/js/weline-api-worker.js',
            BP . 'app/code/Weline/Frontend/view/statics/js/weline.js',
        ] as $path) {
            $t = @\filemtime($path);
            if (\is_int($t) && $t > $mtime) {
                $mtime = $t;
            }
        }

        return $deployVersion . ($mtime > 0 ? ('-' . (string)$mtime) : '');
    }

    /**
     * 模块静态资源的可访问 URL；与 TraitTemplate::fetchTagSource 的兜底规则一致。
     */
    private function moduleStaticUrl(string $modulePath, string $file): string
    {
        if (\defined('PROD') && PROD) {
            // Canonical published path: deploy transform writes minified JS + .br sidecar here.
            // Old /static/{theme}/Module/view/statics/... path served raw unminified source (329KB pixel.js).
            return '/static/' . \trim($modulePath, '/') . '/' . \ltrim($file, '/');
        }

        return '/' . \trim($modulePath, '/') . '/view/statics/' . \ltrim($file, '/');
    }
}
