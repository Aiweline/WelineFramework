<?php

declare(strict_types=1);

/*
 * This file was authored by Qiuyefei and belongs to Aiweline.
 * Email: aiweline@qq.com
 * Website: aiweline.com
 * Forum: https://bbs.aiweline.com
 */

namespace Weline\DeveloperWorkspace\Observer;

use Weline\DeveloperWorkspace\Api\HookNames;
use Weline\Framework\Cache\RuntimeCachePolicy;
use Weline\DeveloperWorkspace\Service\DevToolPayloadStore;
use Weline\DeveloperWorkspace\Service\PanelAccessService;
use Weline\Framework\App\Env;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\View\PublicStaticUrl;
use Weline\Framework\View\Template;
use Weline\Framework\View\TemplateSourceMarker;
use Weline\I18n\Service\InlineEdit\InlinePhraseMarker;

/**
 * Injects the developer tool panel bootstrap into HTML responses.
 *
 * Request-lifecycle contract (panel-armed):
 * - Spans accumulate request-locally in TraceGate (no compact dict / shared-cache writes).
 * - After {@see TelemetryBroadcaster} finishes {@code request_collected}, Framework
 *   dispatches {@code telemetry::trace_flush}; this observer then writes compact
 *   payload once to SharedCache (+ file) under {@code trace:{request_id}} (TTL 300s).
 * - The Weline panel reads {@code window.__WELINE_REQUEST_ID__} / header, then Trace REST
 *   {@code ?id=}; successful SharedCache read deletes the entry (panel keeps client copy).
 */
class DevToolPanelObserver implements ObserverInterface
{
    private const TRACE_FLUSH_EVENT = 'Weline_Framework::telemetry::trace_flush';

    private const DEFAULT_MAX_RESPONSE_BYTES = 1048576;
    private const MAX_TRACE_SPANS = 300;
    private const MAX_TRACE_META_FIELD_BYTES = 2048;
    /** 内联注入页面的 trace JSON 默认上限（字节），防止超大 JSON 撑爆 Worker 内存 */
    private const DEFAULT_MAX_TRACE_JSON_BYTES = 524288;
    private const TRACE_TTL_SECONDS = 300;
    private const PANEL_HTML_CACHE_TTL = 300.0;

    /** @var array<string, array{expires_at: float, html: string}> */
    private static array $panelHtmlCache = [];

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

        $panelAccess = new PanelAccessService();
        if (!$panelAccess->shouldInjectBootstrap()) {
            return;
        }

        if (TraceGate::shouldSkipForCurrentRequest()) {
            return;
        }

        // Non-document: no HTML inject. Shared-cache write waits for trace_flush
        // (or run_after compat finalize below when telemetry did not run).
        if ($this->request->isAjax() ||
            $this->request->isApiFrontend() ||
            $this->request->isApiBackend() ||
            $this->request->isIframe()) {
            if ($eventName === 'Weline_Framework::App::run_after') {
                $this->finalizeTracePayloadStore($event);
            }

            return;
        }

        try {
            $result = $payload['result'] ?? '';
            if (empty($result) || !is_string($result)) {
                if ($eventName === 'Weline_Framework::App::run_after') {
                    $this->finalizeTracePayloadStore($event);
                }

                return;
            }

            $requestId = TraceGate::ensureRequestId();
            $this->setRequestIdHeader($requestId);

            if (!$this->isHtmlResponse($result)) {
                if ($eventName === 'Weline_Framework::App::run_after') {
                    $this->finalizeTracePayloadStore($event);
                }

                return;
            }

            // Oversized HTML still gets the tiny lazy bootstrap so keyboard "weline" works
            // on heavy storefront pages (e.g. /categories ~1.4MB). Full panel HTML stays gated.
            $skipFullPanelForSize = $this->shouldSkipForResponseSize($result);

            $panelAlreadyInjected = stripos($result, 'id="dev-tool-panel"') !== false
                || stripos($result, 'data-weline-panel-bootstrap') !== false;
            if (!$panelAlreadyInjected) {
                $panelTraceStart = TraceGate::isArmed() ? microtime(true) : 0.0;
                if ($panelTraceStart > 0) {
                    TraceGate::pushCurrentParent('dev_tool_panel');
                }

                try {
                    if ($this->shouldUseLazyPanel()) {
                        $loaderHtml = $this->measureTraceStage(
                            'dev_tool_panel::render_lazy_loader',
                            fn() => $this->renderLazyPanelLoader($requestId)
                        );
                        if ($loaderHtml !== '') {
                            $result = $this->measureTraceStage(
                                'dev_tool_panel::inject_lazy_loader',
                                fn() => $this->appendPanelHtml($result, $loaderHtml)
                            );
                        }
                    } elseif (!$skipFullPanelForSize) {
                        $panelHtml = $this->measureTraceStage(
                            'dev_tool_panel::render_panel',
                            fn() => $this->renderPanel()
                        );

                        if ($panelHtml !== '') {
                            $result = $this->measureTraceStage(
                                'dev_tool_panel::inject_html',
                                fn() => $this->appendPanelHtml($result, $panelHtml)
                            );
                        }
                    }
                } finally {
                    if ($panelTraceStart > 0) {
                        TraceGate::popCurrentParent();
                        TraceGate::recordSpan(
                            'dev_tool_panel',
                            (microtime(true) - $panelTraceStart) * 1000,
                            'developer'
                        );
                    }
                }
            }

            if (!$this->shouldUseLazyPanel() || stripos($result, 'data-weline-panel-bootstrap') === false) {
                $result = $this->injectRequestMetaScript($result, $requestId);
            }

            $payload['result'] = $result;
            $this->writeBackPayload($event, $payload);
            // Telemetry path: SharedCache write is deferred to telemetry::trace_flush
            // (after this inject returns). run_after compat (no telemetry) flushes here.
            if ($eventName === 'Weline_Framework::App::run_after') {
                $this->finalizeTracePayloadStore($event);
            }
        } catch (\Exception $e) {
            $this->logToConsole('error', 'DevToolPanel Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            if ($eventName === 'Weline_Framework::App::run_after') {
                $this->finalizeTracePayloadStore($event);
            }
        }
    }

    /**
     * Persist compact lifecycle once into SharedCache (cross-worker), keyed by
     * this request_id only. Never remap onto ids found in HTML bags.
     */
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
        if ($requestId === '') {
            return;
        }
        // End-of-cycle flush: write even when the TraceGate latch is briefly false,
        // as long as this request already collected spans in the recorder.
        $this->storeTracePayload($requestId, true);
    }

    /**
     * Supports both:
     * 1) Weline_Framework::telemetry::request_collected => ['data' => [...]]
     * 2) Weline_Framework::App::run_after => ['result' => '...']
     */
    private function resolvePayload(Event $event): ?array
    {
        $telemetryData = $event->getData('data');
        if (is_array($telemetryData)) {
            return $telemetryData;
        }

        $legacyResult = $event->getData('result');
        if (is_string($legacyResult)) {
            return [
                'result' => $legacyResult,
                'trace' => ['spans' => []],
            ];
        }

        return null;
    }

    private function writeBackPayload(Event $event, array $payload): void
    {
        if (is_array($event->getData('data'))) {
            if (array_key_exists('result', $payload)) {
                $event->setData('result', (string)($payload['result'] ?? ''));
            }
            if (array_key_exists('trace', $payload) && is_array($payload['trace'])) {
                $event->setData('trace', $payload['trace']);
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

    private function storeTracePayload(string $requestId, bool $endOfCycleFlush = false): void
    {
        if ($requestId === '') {
            return;
        }
        // Sampling / header gates apply to opportunistic stores only.
        // End-of-cycle flush always persists whatever this request collected.
        if (!$endOfCycleFlush && !$this->shouldStoreTracePayload($requestId)) {
            return;
        }

        try {
            $payload = TraceGate::exportCompactPayload();
            // Bind identity explicitly so consumers never trust a stale summary.request_id.
            if (!isset($payload['summary']) || !\is_array($payload['summary'])) {
                $payload['summary'] = [];
            }
            $payload['request_id'] = $requestId;
            $payload['summary']['request_id'] = $requestId;
            if ((int)($payload['summary']['span_count'] ?? 0) <= 0) {
                return;
            }
            $stored = $this->payloadStore->set('trace', 'trace:' . $requestId, $payload, $this->traceTtl());
            if (!$stored) {
                $this->logToConsole('debug', 'DevToolPanel trace store skipped: unable to persist payload', [
                    'request_id' => $requestId,
                    'span_count' => (int)($payload['summary']['span_count'] ?? 0),
                ]);
            }
        } catch (\Throwable $e) {
            $this->logToConsole('debug', 'DevToolPanel trace store skipped: ' . $e->getMessage());
        }
    }

    private function shouldStoreTracePayload(string $requestId): bool
    {
        if (\defined('ENV_TEST') && ENV_TEST) {
            return true;
        }
        // Panel open (TraceGate armed): always persist this request's lifecycle so
        // the framework tab can default to the current document without sampling.
        if (TraceGate::isArmed()) {
            return true;
        }
        if (!Runtime::isPersistent()) {
            return true;
        }

        $header = $this->request->getHeader('X-Weline-Trace');
        if (\is_array($header)) {
            $header = $header[0] ?? '';
        }
        $query = $this->request->getGet('weline_trace', '');
        foreach ([$header, $query] as $candidate) {
            if (\in_array(\strtolower(\trim((string)$candidate)), ['1', 'true', 'yes', 'on'], true)) {
                return true;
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

    private function injectRequestMetaScript(string $result, string $requestId): string
    {
        $config = [
            'requestId' => $requestId,
            'traceTtl' => $this->traceTtl(),
            'apiBase' => $this->resolveApiBase(),
        ];
        $json = \json_encode($config, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_string($json)) {
            $json = '{}';
        }
        $script = '<script>window.__WELINE_REQUEST_ID__='
            . \json_encode($requestId, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            . ';window.__WELINE_DEV_TOOL__=' . $json . ';</script>';

        if (stripos($result, 'window.__WELINE_REQUEST_ID__=') !== false) {
            $count = 0;
            $updated = preg_replace(
                '/<script>\s*window\.__WELINE_REQUEST_ID__=.*?<\/script>/is',
                $script,
                $result,
                1,
                $count
            );
            if ($count > 0 && is_string($updated)) {
                return $updated;
            }
        }

        $bodyClosePos = strripos($result, '</body>');
        if ($bodyClosePos !== false) {
            return substr($result, 0, $bodyClosePos) . $script . substr($result, $bodyClosePos);
        }

        return $result . $script;
    }

    private function resolveApiBase(): string
    {
        $restBackendPrefix = (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_REST_BACKEND_PREFIX', '');
        if ($restBackendPrefix === '') {
            $restBackendPrefix = (string)(Env::getAreaRoutePrefix('rest_backend') ?? '');
        }
        if ($restBackendPrefix === '') {
            $envConfig = \is_file(BP . 'app' . DS . 'etc' . DS . 'env.php')
                ? (include BP . 'app' . DS . 'etc' . DS . 'env.php')
                : [];
            if (\is_array($envConfig)) {
                $restBackendPrefix = (string)($envConfig['router']['area_routes']['rest_backend']['prefix'] ?? '');
            }
        }

        return ($restBackendPrefix !== '' ? trim($restBackendPrefix, '/') . '/' : '') . 'dev/tool/rest/v1';
    }

    private function traceTtl(): int
    {
        // Request-lifecycle shared-cache TTL: 5 minutes (auto-delete if panel never fetches).
        $ttl = ObjectManager::getInstance(RuntimeCachePolicy::class)->ttl('dev.trace_ttl', self::TRACE_TTL_SECONDS);

        return \max(60, \min(self::TRACE_TTL_SECONDS, (int)$ttl));
    }

    /**
     * @return string[]
     */
    private function extractRequestIdsFromResult(string $result): array
    {
        $requestIds = [];
        if (preg_match_all('/window\.__WELINE_REQUEST_ID__\s*=\s*["\']([^"\']+)["\']/', $result, $matches)) {
            foreach ($matches[1] as $requestId) {
                $requestIds[(string)$requestId] = true;
            }
        }

        if (preg_match_all('/"requestId"\s*:\s*"([^"]+)"/', $result, $matches)) {
            foreach ($matches[1] as $requestId) {
                $requestIds[(string)$requestId] = true;
            }
        }

        return array_values(array_filter(array_keys($requestIds), static function (string $requestId): bool {
            return $requestId !== '' && preg_match('/^[a-zA-Z0-9_.:-]{8,128}$/', $requestId) === 1;
        }));
    }

    private function injectTraceScript(string $result, array $traceSpans): string
    {
        $traceScript = '<script>window.__WELINE_REQUEST_TRACE__=' . $this->buildTraceInlineJson($traceSpans) . ';</script>';
        if (stripos($result, 'window.__WELINE_REQUEST_TRACE__=') !== false) {
            $count = 0;
            $updated = preg_replace(
                '/<script>\s*window\.__WELINE_REQUEST_TRACE__=.*?<\/script>/is',
                $traceScript,
                $result,
                1,
                $count
            );
            if ($count > 0 && is_string($updated)) {
                return $updated;
            }
        }

        $bodyClosePos = strripos($result, '</body>');
        if ($bodyClosePos !== false) {
            $before = substr($result, 0, $bodyClosePos);
            $after = substr($result, $bodyClosePos);
            return $before . $traceScript . $after;
        }

        return $result . $traceScript;
    }

    /**
     * 将 trace 序列化为可嵌入 HTML 的 JSON；超长时降级为占位 span，避免 json_encode 与字符串拼接 OOM。
     *
     * @param array<int, array<string, mixed>> $traceSpans
     */
    private function buildTraceInlineJson(array $traceSpans): string
    {
        $flags = JSON_UNESCAPED_UNICODE;
        if (\defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= \JSON_INVALID_UTF8_SUBSTITUTE;
        }

        $encoded = \json_encode($traceSpans, $flags);
        if (!\is_string($encoded)) {
            $encoded = '[]';
        }

        $maxBytes = (int)Env::get('dev_tool.max_trace_json_bytes', self::DEFAULT_MAX_TRACE_JSON_BYTES);
        if ($maxBytes > 0 && \strlen($encoded) > $maxBytes) {
            $stub = [
                [
                    'name' => 'dev_tool_trace_json_truncated',
                    'duration_ms' => 0.0,
                    'category' => 'framework',
                    'meta' => [
                        'bytes' => \strlen($encoded),
                        'limit' => $maxBytes,
                        'hint' => 'dev_tool.max_trace_json_bytes',
                    ],
                ],
            ];
            $encoded = \json_encode($stub, $flags);
            if (!\is_string($encoded)) {
                $encoded = '[]';
            }
        }

        return $encoded;
    }

    private function appendPanelHtml(string $result, string $panelHtml): string
    {
        $bodyClosePos = strripos($result, '</body>');
        if ($bodyClosePos !== false) {
            $before = substr($result, 0, $bodyClosePos);
            $after = substr($result, $bodyClosePos);
            return $before . $panelHtml . $after;
        }

        return $result . $panelHtml;
    }

    private function shouldUseLazyPanel(): bool
    {
        return true;
    }

    private function renderLazyPanelLoader(string $requestId): string
    {
        $panelAccess = new PanelAccessService();
        $apiBase = \htmlspecialchars($this->resolveApiBase(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $requestId = \htmlspecialchars($requestId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tokenRequired = $panelAccess->requiresTokenForUi($this->request) ? '1' : '0';
        $sessionUrl = \htmlspecialchars('/' . $this->resolveApiBase() . '/panel/session', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $loaderSrc = \Weline\Framework\View\PublicStaticUrl::fromDevWebPath('/Weline/DeveloperWorkspace/view/statics/js/dev-tool-panel-loader.js?v=20261101-no-auto-reload');
        // HttpOnly cookie 武装徽标时前端读不到 cookie；把服务端真实状态注入 bootstrap，避免开关显示「开启」却仍渲染 timing。
        $tplPerfArmed = TraceGate::isTemplatePerfOverlayRequested() ? '1' : '0';
        $templateInspector = $this->renderTemplateInspectorScript();

        return <<<HTML
<script data-weline-panel-bootstrap="1" data-api-base="{$apiBase}" data-request-id="{$requestId}" data-token-required="{$tokenRequired}" data-session-url="{$sessionUrl}" data-tpl-perf-armed="{$tplPerfArmed}" data-src="{$loaderSrc}">(function(d,w){if(w.__WELINE_PANEL_BOOT__)return;w.__WELINE_PANEL_BOOT__=1;var s=d.currentScript;function l(){if(d.getElementById('weline-panel-loader-js'))return;var x=d.createElement('script');x.id='weline-panel-loader-js';x.src=s.getAttribute('data-src');x.async=false;x.setAttribute('data-api-base',s.getAttribute('data-api-base')||'');x.setAttribute('data-request-id',s.getAttribute('data-request-id')||'');x.setAttribute('data-token-required',s.getAttribute('data-token-required')||'0');x.setAttribute('data-session-url',s.getAttribute('data-session-url')||'');x.setAttribute('data-tpl-perf-armed',s.getAttribute('data-tpl-perf-armed')||'0');(d.body||d.documentElement).appendChild(x)}if(d.body||d.documentElement){l()}else{d.addEventListener('DOMContentLoaded',l,{once:true})}})(document,window);
</script>{$templateInspector}
HTML;
    }

    /**
     * 模板来源标记开启时，页面不必打开面板也要能悬停查看，因此随面板引导一起输出查看器。
     */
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
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function resolveCurrentTraceSpans(array $payload): array
    {
        $traceSpans = TraceGate::getSpansWithDbSummary();
        if (!empty($traceSpans)) {
            return $this->normalizeTraceSpansForPayload(
                $this->filterTraceSpansForPayload($traceSpans)
            );
        }

        $payloadTraceSpans = $payload['trace']['spans'] ?? [];
        if (!is_array($payloadTraceSpans)) {
            return [];
        }

        return $this->normalizeTraceSpansForPayload(
            $this->filterTraceSpansForPayload($payloadTraceSpans)
        );
    }

    private function measureTraceStage(string $spanName, callable $callback): mixed
    {
        $spanStart = TraceGate::isArmed() ? microtime(true) : 0.0;

        try {
            return $callback();
        } finally {
            if ($spanStart > 0) {
                TraceGate::recordSpan(
                    $spanName,
                    (microtime(true) - $spanStart) * 1000,
                    'developer'
                );
            }
        }
    }

    /**
     * Keep the panel summary spans but trim nested descendants generated while
     * rendering the panel so the inline payload does not grow recursively.
     *
     * @param array<int, array<string, mixed>> $traceSpans
     * @return array<int, array<string, mixed>>
     */
    private function filterTraceSpansForPayload(array $traceSpans): array
    {
        $filtered = [];
        $excludedDescendants = [];

        foreach ($traceSpans as $span) {
            $name = (string)($span['name'] ?? '');
            $parent = (string)($span['parent'] ?? '');

            if ($name !== '' && str_starts_with($name, 'dev_tool_panel')) {
                $filtered[] = $span;
                continue;
            }

            if ($parent === 'dev_tool_panel' || isset($excludedDescendants[$parent])) {
                if ($name !== '') {
                    $excludedDescendants[$name] = true;
                }
                continue;
            }

            $filtered[] = $span;
        }

        return $filtered;
    }

    public function renderPanel(): string
    {
        try {
            $templatePath = dirname(__DIR__) . '/view/hooks/dev-tool-panel.phtml';
            if (!is_file($templatePath)) {
                $this->logToConsole('error', 'DevToolPanel: Template file not found: ' . $templatePath);
                return '';
            }

            $isBackend = $this->request->isBackend();
            $panelAccess = new PanelAccessService();
            $hasPanelSession = $panelAccess->canAccessPanel($this->request);
            $runtimeMode = Runtime::getMode();
            $isWlsRuntime = Runtime::isWls();
            $versionMeta = $this->resolvePanelVersionMeta();
            $systemVersion = (string)($versionMeta['systemVersion'] ?? '');
            $deployVersion = (string)($versionMeta['deployVersion'] ?? '');
            $themePublishedVersionId = (string)($versionMeta['themePublishedVersionId'] ?? '');
            $themePublishedVersion = (string)($versionMeta['themePublishedVersion'] ?? '');
            $deployStampFile = VAR_DIR . 'deploy' . DIRECTORY_SEPARATOR . 'current.json';
            $deployFileMtime = \is_file($deployStampFile) ? (string)\filemtime($deployStampFile) : '0';
            $cacheKey = sha1(json_encode([
                'backend' => $isBackend,
                'session' => $hasPanelSession,
                'base_url' => (string)$this->request->getBaseUrl(),
                'runtime' => $runtimeMode,
                'is_wls' => $isWlsRuntime,
                'system_version' => $systemVersion,
                'deploy_version' => $deployVersion,
                'deploy_file_mtime' => $deployFileMtime,
                'theme_published_version_id' => $themePublishedVersionId,
                'theme_published_version' => $themePublishedVersion,
                'shell' => $this->panelShellCacheSignature($templatePath),
            ], JSON_UNESCAPED_SLASHES) ?: 'dev-tool-panel');
            $cached = self::$panelHtmlCache[$cacheKey] ?? null;
            if (is_array($cached)
                && isset($cached['expires_at'], $cached['html'])
                && (float)$cached['expires_at'] >= microtime(true)
                && is_string($cached['html'])) {
                return $cached['html'];
            }
            try {
                $sharedCached = $this->payloadStore->get('panel', 'html:' . $cacheKey);
                if (is_string($sharedCached)) {
                    self::$panelHtmlCache[$cacheKey] = [
                        'expires_at' => microtime(true) + self::PANEL_HTML_CACHE_TTL,
                        'html' => $sharedCached,
                    ];
                    return $sharedCached;
                }
            } catch (\Throwable) {
                // Panel cache is an optimization only.
            }

            $extraTabsHtml = '';
            $extraSearchAreasHtml = '';
            try {
                $template = Template::getInstance();
                // 必须取字符串结果：外层已有输出捕获时，getHook() 会直接写入外层并返回空串，扩展标签随之丢失。
                // 面板 HTML 跨会话缓存，不能带模板来源标记。
                $renderHook = static fn(string $name): string => TemplateSourceMarker::suspended(
                    static fn(): string => $template->getHookResult($name, false, true)->html
                );
                $extraTabsHtml = $renderHook(HookNames::DEVTOOL_PANEL_TABS_AFTER);
                $extraSearchAreasHtml = $renderHook(HookNames::DEVTOOL_PANEL_SEARCH_AREAS_AFTER);
            } catch (\Throwable $e) {
                // 扩展标签出错不影响内置标签，但必须留下原因，否则只会看到标签整体消失。
                \w_log_error('DevToolPanel extension hooks failed: ' . $e->getMessage(), [], 'developer_workspace');
            }

            FiberOutputBuffer::beginCapture();
            try {
                $panelType = $isBackend ? 'backend' : 'frontend';
                $showCloseButton = true;
                $devToolCookieNameJs = $panelAccess->cookieName();
                include $templatePath;
                $html = FiberOutputBuffer::endCapture();
            } catch (\Throwable $e) {
                FiberOutputBuffer::discardCapture();
                throw $e;
            }

            $html = is_string($html) ? $html : '';
            if ($html !== '') {
                if (count(self::$panelHtmlCache) > 16) {
                    self::$panelHtmlCache = [];
                }
                self::$panelHtmlCache[$cacheKey] = [
                    'expires_at' => microtime(true) + self::PANEL_HTML_CACHE_TTL,
                    'html' => $html,
                ];
                try {
                    $this->payloadStore->set('panel', 'html:' . $cacheKey, $html, (int)self::PANEL_HTML_CACHE_TTL);
                } catch (\Throwable) {
                    // Panel cache is an optimization only.
                }
            }

            return $html;
        } catch (\Exception $e) {
            $this->logToConsole('error', 'DevToolPanel Render Error: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * @return array{systemVersion:string,deployVersion:string,themePublishedVersionId:string,themePublishedVersion:string}
     */
    private function resolvePanelVersionMeta(): array
    {
        $systemVersion = 'unknown';
        try {
            $frameworkModule = BP . 'app/code/Weline/Framework/etc/module.php';
            if (\is_file($frameworkModule)) {
                /** @var mixed $meta */
                $meta = include $frameworkModule;
                if (\is_array($meta)) {
                    $systemVersion = \trim((string)($meta['version'] ?? 'unknown')) ?: 'unknown';
                }
            }
        } catch (\Throwable) {
            $systemVersion = 'unknown';
        }

        // Same source as Frontend runtime deployVersion / Weline.config.deployVersion.
        $deployVersion = '';
        try {
            if (\class_exists(\Weline\Deploy\Service\DeployReleaseRuntimeService::class)) {
                /** @var \Weline\Deploy\Service\DeployReleaseRuntimeService $deployRuntime */
                $deployRuntime = ObjectManager::getInstance(
                    \Weline\Deploy\Service\DeployReleaseRuntimeService::class
                );
                $deployVersion = \trim($deployRuntime->getDeployVersion());
            }
        } catch (\Throwable) {
            $deployVersion = '';
        }
        if ($deployVersion === '') {
            try {
                $deployFile = VAR_DIR . 'deploy' . DIRECTORY_SEPARATOR . 'current.json';
                if (\is_file($deployFile)) {
                    $deployMeta = \json_decode((string)\file_get_contents($deployFile), true);
                    if (\is_array($deployMeta)) {
                        $deployVersion = \trim((string)($deployMeta['deploy_version'] ?? ''));
                    }
                }
            } catch (\Throwable) {
                $deployVersion = '';
            }
        }
        if ($deployVersion === '') {
            try {
                $deployVersion = \trim((string)(Env::getInstance()->getConfig('deploy_version') ?? ''));
            } catch (\Throwable) {
                $deployVersion = '';
            }
        }
        if ($deployVersion === '') {
            $deployVersion = 'n/a';
        }

        $themePublishedVersionId = '';
        $themePublishedVersion = '';
        try {
            if (\class_exists(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class)) {
                /** @var \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver $resolver */
                $resolver = ObjectManager::getInstance(
                    \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class
                );
                $resolved = $resolver->resolve();
                $themePublishedVersionId = \trim((string)($resolved['themePublishedVersionId'] ?? ''));
                $themePublishedVersion = \trim((string)($resolved['themePublishedVersion'] ?? ''));
            }
        } catch (\Throwable) {
            $themePublishedVersionId = '';
            $themePublishedVersion = '';
        }

        return [
            'systemVersion' => $systemVersion,
            'deployVersion' => $deployVersion,
            'themePublishedVersionId' => $themePublishedVersionId,
            'themePublishedVersion' => $themePublishedVersion,
        ];
    }

    private function panelShellCacheSignature(string $templatePath): string
    {
        $parts = [
            'version=20261224-weline-panel-hook-string-result-v1',
            'template=' . $this->fileCacheSignature($templatePath),
        ];

        foreach ([
            HookNames::DEVTOOL_PANEL_TABS_AFTER,
            HookNames::DEVTOOL_PANEL_SEARCH_AREAS_AFTER,
        ] as $hookName) {
            $parts[] = 'hook=' . $hookName;
            try {
                $hookReader = ObjectManager::make(\Weline\Framework\Hook\Config\HookReader::class);
                $hookReader->setPath($hookName);
                $hookFilesWithMeta = $hookReader->getFileListWithMeta();
                $parts[] = \json_encode($hookFilesWithMeta, JSON_UNESCAPED_SLASHES) ?: '[]';
                foreach ($this->hookImplementationCacheSignatures($hookFilesWithMeta) as $signature) {
                    $parts[] = $signature;
                }
            } catch (\Throwable $e) {
                $parts[] = 'error=' . $e->getMessage();
            }
        }

        return \sha1(\implode('|', $parts));
    }

    /**
     * @param array<string, array{file?: string}> $hookFilesWithMeta
     * @return string[]
     */
    private function hookImplementationCacheSignatures(array $hookFilesWithMeta): array
    {
        $signatures = [];
        $env = Env::getInstance();
        foreach ($hookFilesWithMeta as $moduleName => $meta) {
            $relativeFile = (string)($meta['file'] ?? '');
            if ($relativeFile === '') {
                $signatures[] = (string)$moduleName . '=missing-relative';
                continue;
            }

            $moduleInfo = $env->getModuleInfo((string)$moduleName);
            $basePath = \is_array($moduleInfo) ? (string)($moduleInfo['base_path'] ?? '') : '';
            if ($basePath === '') {
                $signatures[] = (string)$moduleName . '=' . $relativeFile . ':missing-module';
                continue;
            }

            $path = \rtrim($basePath, '/\\') . DS . 'view' . DS . 'hooks' . DS . \str_replace(['/', '\\'], DS, $relativeFile);
            $signatures[] = (string)$moduleName . '=' . $relativeFile . ':' . $this->fileCacheSignature($path);
        }

        return $signatures;
    }

    private function fileCacheSignature(string $file): string
    {
        if (!\is_file($file)) {
            return 'missing';
        }
        \clearstatcache(true, $file);

        return (string)(@\filemtime($file) ?: 0) . ':' . (string)(@\filesize($file) ?: 0);
    }

    private function isHtmlResponse(string $output): bool
    {
        // WQB1 is the QueryBin wire packet: embedded preview HTML is payload,
        // not a document to decorate (same guard as the Response decorators).
        if (\strncmp($output, 'WQB1', 4) === 0) {
            return false;
        }
        // Telemetry observers receive the wire body after compression. Binary
        // bytes may coincidentally look like an HTML tag; appending a raw panel
        // script then corrupts the encoded response.
        if (\str_starts_with($output, "\x1f\x8b")) {
            return false;
        }
        try {
            $encoding = $this->request->getResponse()->getHeader('Content-Encoding');
            $encoding = \strtolower(\trim(\is_array($encoding)
                ? (string)($encoding[0] ?? '')
                : (string)($encoding ?? '')
            ));
            if ($encoding !== '' && $encoding !== 'identity') {
                return false;
            }
        } catch (\Throwable) {
        }

        $trimmed = trim($output);
        if ($trimmed === '') {
            return false;
        }

        if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[') {
            json_decode($trimmed);
            if (json_last_error() === JSON_ERROR_NONE) {
                return false;
            }
        }

        if (stripos($trimmed, '<?xml') === 0) {
            return false;
        }

        return stripos($output, '<html') !== false ||
            stripos($output, '<!doctype') !== false ||
            stripos($output, '<body') !== false ||
            preg_match('/<(?:div|span|p|a|img|table|form|ul|ol|li|section|article|main|header|footer|nav|h[1-6]|script|style)\b/i', $output) === 1;
    }

    private function shouldSkipForResponseSize(string $result): bool
    {
        $limit = (int)Env::get('dev_tool.max_response_bytes', self::DEFAULT_MAX_RESPONSE_BYTES);
        if ($limit <= 0) {
            return false;
        }

        return \strlen($result) > $limit;
    }

    /**
     * @param array<int, array<string, mixed>> $traceSpans
     * @return array<int, array<string, mixed>>
     */
    private function normalizeTraceSpansForPayload(array $traceSpans): array
    {
        if ($traceSpans === []) {
            return [];
        }

        $limit = $this->maxTraceSpansForPayload();
        $limited = \array_slice($traceSpans, -$limit);
        $maxMetaField = $this->maxTraceMetaFieldBytesForPayload();
        foreach ($limited as &$span) {
            if (!\is_array($span)) {
                continue;
            }

            if ($maxMetaField > 0 && isset($span['meta']) && \is_array($span['meta'])) {
                foreach ($span['meta'] as $key => $value) {
                    if (!\is_scalar($value) && $value !== null) {
                        continue;
                    }
                    $stringValue = (string)$value;
                    if (\strlen($stringValue) <= $maxMetaField) {
                        continue;
                    }
                    $span['meta'][$key] = \substr($stringValue, 0, $maxMetaField) . '...(truncated)';
                }
            }
        }
        unset($span);

        return $limited;
    }

    private function maxTraceSpansForPayload(): int
    {
        $v = (int)Env::get('dev_tool.max_trace_spans', self::MAX_TRACE_SPANS);
        if ($v <= 0) {
            return self::MAX_TRACE_SPANS;
        }

        return \min($v, 5000);
    }

    /**
     * 0 表示不截断 meta（便于复制完整 SQL）；>0 为单字段最大字节；<0 回退为 MAX_TRACE_META_FIELD_BYTES。
     */
    private function maxTraceMetaFieldBytesForPayload(): int
    {
        $v = (int)Env::get('dev_tool.max_trace_meta_field_bytes', 0);
        if ($v < 0) {
            return self::MAX_TRACE_META_FIELD_BYTES;
        }

        return $v;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function logToConsole(string $level, string $message, array $data = []): void
    {
        $level = in_array($level, ['error', 'warn', 'info', 'log'], true) ? $level : 'log';

        $output = '<script>';
        $output .= "console.{$level}('[DevToolPanel] " . addslashes($message) . "');";

        if (!empty($data)) {
            $output .= "console.{$level}('[DevToolPanel] Details:', " . json_encode($data, JSON_UNESCAPED_UNICODE) . ");";
        }

        $output .= '</script>';

        echo $output;
    }
}
