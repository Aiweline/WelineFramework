<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework;

use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\App\Helper;
use Weline\Framework\App\State;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Runtime\StorefrontRenderContextInstaller;
use Weline\Framework\Context;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Cookie;
use Weline\Framework\Http\NoRouterException;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\ResponseTerminateException;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Router\StorefrontPathClaimRegistry;
use Weline\Framework\Router\StorefrontRouteInvalidSignal;
use Weline\Framework\Runtime\DevToolMemoryLimitBootstrap;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RequestPipeline;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeProviderResolution;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\StorefrontNavigationScope;
use Weline\Framework\Runtime\StorefrontScopeInstallerInterface;
use Weline\Framework\Runtime\InternalHomepagePrime;
use Weline\Framework\Runtime\TelemetryBroadcaster;
use Weline\Framework\Runtime\System;
use Weline\Framework\Router\Core as Router;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Session\SessionCookieNameResolver;
use Weline\Framework\Session\SessionFactory;

class App
{
    /**
     * @var Env
     */

    private static Env $_env;

    private Context $context;

    /**
     * @var array<string, array>
     */
    private static array $moduleConfigByRouteAndKey = [];

    /**
     * App 不再负责创建请求上下文。
     * 上下文必须由 Runtime 在构造 App 之前完成 Context::enter()。
     */
    public function __construct()
    {
        $current = Context::getCurrent();
        if ($current === null) {
            throw new \LogicException('Runtime must enter Context before constructing App');
        }
        $this->context = $current;
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function dispatch(): Response
    {
        $response = Response::normalize(
            $this->runPipeline(),
            ObjectManager::getInstance(Response::class)
        );
        return $this->finalizeResponse($response);
    }

    /** Apply the same response observers to normal and runtime error pages. */
    public function finalizeResponse(Response $response): Response
    {
        $eventManager = $this->resolveEventManager();
        if ($eventManager->hasObservers('Weline_Framework_Http::response_ready')) {
            $eventData = ['response' => $response];
            $eventManager->dispatch('Weline_Framework_Http::response_ready', $eventData);
            $decorated = $eventData['response'] ?? null;
            if (!$decorated instanceof Response) {
                throw new \RuntimeException(__('最终响应装饰器返回了无效响应'));
            }
            $response = $decorated;
        }

        return $response->markTelemetryPrepared();
    }

    public function runResponse(): Response
    {
        return $this->dispatch();
    }

    public function runRaw(): string
    {
        return $this->runPipeline();
    }

    private static function isRequestRuntime(): bool
    {
        if (!\defined('CLI') || !CLI) {
            return true;
        }

        $context = Context::getCurrent();
        return $context !== null && $context->get('meta.type') === 'request';
    }

    public function bootstrapRequestCycle(): void
    {
        DevToolMemoryLimitBootstrap::captureProcessMemoryBaselineIfUnset();
        self::init();
        self::syncCurrentContextFromGlobals();

        WelineEnv::set('parser_url', true, 'App bootstrapRequestCycle');
        WelineEnv::set('is_media', false, 'App bootstrapRequestCycle');
        WelineEnv::set('response.from_cache', false, 'App bootstrapRequestCycle');

        if (self::isRequestRuntime() && WelineEnv::get('is_static_file', null) === null) {
            $reqPath = \parse_url($this->getCurrentRequestUri(), \PHP_URL_PATH) ?: '/';
            WelineEnv::set('is_static_file', weline_is_static_file_path($reqPath), 'App bootstrapRequestCycle');
        }

        // RequestContext first, then bind lang/currency/website hints into it.
        // Later readers (State / WidgetI18n / Phrase) must use the request Context —
        // not re-derive from process-static State caches under WLS Fibers.
        RequestContext::init();
        $this->primeRequestRouteHints($this->resolveOriginRequestUriForPrime());
        DevToolMemoryLimitBootstrap::applyIfDevToolSessionActive();
    }

    public function dispatchRunBefore(): void
    {
        if (!$this->shouldDispatchRunBefore()) {
            return;
        }

        $eventManager = $this->resolveEventManager();
        if ($eventManager->hasObservers('Weline_Framework::App::run_before')) {
            $eventManager->dispatch('Weline_Framework::App::run_before');
        }
    }

    /**
     * Mandatory guards that must run before URL/FPC and are not allowed to
     * perform routing, controller dispatch or optional business integration.
     */
    public function dispatchPreRouteGate(): void
    {
        $eventManager = $this->resolveEventManager();
        if ($eventManager->hasObservers('Weline_Framework::App::pre_route_gate')) {
            $eventManager->dispatch('Weline_Framework::App::pre_route_gate');
        }
    }

    private function shouldDispatchRunBefore(): bool
    {
        if (\defined('WLS_MAINTENANCE_WORKER') && WLS_MAINTENANCE_WORKER) {
            return true;
        }

        if ((string)WelineEnv::server('WLS_INTERNAL_DYNAMIC_WARMUP', '') === '1') {
            return false;
        }

        if (PROD) {
            return true;
        }

        if (Env::system('maintenance')) {
            return true;
        }

        $path = \parse_url($this->getCurrentRequestUri(), \PHP_URL_PATH);
        $path = \is_string($path) ? $path : '/';
        $lowerPath = \strtolower($path);

        // DEV run_before only has built-in maintenance/static/FPC observers in this checkout.
        // Dynamic storefront requests can skip it; static/media paths still need MediaManager.
        if (\str_starts_with($lowerPath, '/static/')
            || \str_starts_with($lowerPath, '/pub/static/')
            || \str_starts_with($lowerPath, '/pub/media/')
            || \str_starts_with($lowerPath, '/media/image/')
            || \str_starts_with($lowerPath, '/media/file/')
        ) {
            return true;
        }

        return (bool)\preg_match('#^/[a-z0-9_]+/[a-z0-9_]+/view/(statics|theme)/#i', $path);
    }

    public function parseUrl(): ?array
    {
        if (!self::isRequestRuntime() || !WelineEnv::get('parser_url', false)) {
            return null;
        }

        $parse = Url::parser();
        return \is_array($parse) ? $parse : null;
    }

    private function normalizeParsedUri(mixed $uri): string
    {
        if (\is_array($uri)) {
            $path = $uri['path'] ?? $uri['uri'] ?? $uri['REQUEST_URI'] ?? $uri['data'] ?? '';
            if (!\is_scalar($path)) {
                $path = '';
            }
            $path = (string)$path;

            $query = $uri['query'] ?? '';
            if (\is_array($query)) {
                $query = \http_build_query($query);
            }
            if (\is_scalar($query) && $query !== '') {
                $query = (string)$query;
                $path .= (\str_contains($path, '?') ? '&' : '?') . \ltrim($query, '?');
            }

            return $path;
        }

        return \is_scalar($uri) ? (string)$uri : '';
    }

    /** Read current URL sources without building URLs or retaining request state. */
    private static function parsedUrlOriginProfile(array $parsedServer): array
    {
        $originOnly = static function (mixed $value): string {
            if (!\is_string($value) || $value === '') {
                return '';
            }
            $parts = \parse_url($value);
            if (!\is_array($parts)
                || !\in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || empty($parts['host'])
            ) {
                return '';
            }

            return $parts['scheme'] . '://' . $parts['host']
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
        };
        $serverOrigins = static function (array $server) use ($originOnly): array {
            $scheme = $server['REQUEST_SCHEME'] ?? '';
            $host = $server['HTTP_HOST'] ?? '';

            return [
                'http_origin' => \is_string($scheme) && \is_string($host)
                    ? $originOnly($scheme . '://' . $host) : '',
                'server_port' => (int)($server['SERVER_PORT'] ?? 0),
                'website_origin' => $originOnly($server['WELINE_WEBSITE_URL'] ?? ''),
            ];
        };
        $context = Context::getCurrent();

        return [
            'parsed' => $serverOrigins($parsedServer),
            'context' => $serverOrigins((array)($context?->server() ?? [])),
            'global' => $serverOrigins(\is_array($_SERVER ?? null) ? $_SERVER : []),
            'route_website_origin' => $originOnly($context?->get('route.website_url', '')),
            'env_website_origin' => $originOnly(WelineEnv::get('website_url', '')),
            'env_base_origin' => $originOnly(WelineEnv::get('base_url', '')),
        ];
    }

    public function applyParsedUrl(array $parse): void
    {
        // Stage totals are always produced by RequestPipeline
        // (process_url_parse_ms), so this stage can never be a black box. The 22
        // per-step samples below only run while the trace panel is armed: they
        // allocate an array on every request whose content nobody reads.
        $applyUrlProfileEnabled = TraceGate::isArmed();
        $applyUrlProfile = [];
        $applyUrlLast = \microtime(true);
        $markApplyUrlStep = static function (string $name, array $meta = []) use (&$applyUrlProfile, &$applyUrlLast, $applyUrlProfileEnabled): void {
            if (!$applyUrlProfileEnabled) {
                return;
            }
            $now = \microtime(true);
            $step = [
                'name' => $name,
                'duration_ms' => \round(($now - $applyUrlLast) * 1000, 2),
            ];
            if ($meta !== []) {
                $step['meta'] = $meta;
            }
            $applyUrlProfile[] = $step;
            $applyUrlLast = $now;
        };
        $flushApplyUrlProfile = static function () use (&$applyUrlProfile, $applyUrlProfileEnabled): void {
            if ($applyUrlProfileEnabled && $applyUrlProfile !== []) {
                RequestContext::set('app.apply_url.profile', $applyUrlProfile);
            }
        };

        if (!isset($parse['server']) || !\is_array($parse['server'])) {
            $parse['server'] = [];
        }
        $markApplyUrlStep('normalize_parse_server');

        $server = Context::current()->server();
        if (!\is_array($server)) {
            $server = [];
        }
        $markApplyUrlStep('load_context_server', [
            'parse_server_keys' => \count($parse['server']),
            'context_server_keys' => \count($server),
            'origin' => TraceGate::isArmed() ? self::parsedUrlOriginProfile($parse['server']) : [],
        ]);
        // Prefer the visitor-facing pretty path for localization. ORIGIN / REQUEST_URI
        // may already be peeled to /journal after detectLanguage; VISITOR keeps /en_US/journal.
        // Keep that visitor URI intact for synchronize / redirect / ORIGIN identity.
        // Url::decode_url (SEO rewrite) may return a controller path without the
        // locale segment (e.g. /en_US/contact → /contact); feeding that into
        // synchronizeParsedLocalization would wipe path language back to the
        // website default. Routing still uses decode via parse['uri'] / REQUEST_URI.
        $visitorLocalizationUri = \trim((string)(
            WelineEnv::server('WELINE_VISITOR_REQUEST_URI', '')
            ?: ($server['WELINE_VISITOR_REQUEST_URI'] ?? '')
        ));
        if ($visitorLocalizationUri === '') {
            $visitorLocalizationUri = \trim((string)(
                WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
                ?: ($server['WELINE_ORIGIN_REQUEST_URI'] ?? '')
                ?: WelineEnv::server('REQUEST_URI', '')
                ?: ($server['REQUEST_URI'] ?? '')
                ?: $this->getCurrentRequestUri()
            ));
        }
        $visitorLocalizationUri = $this->normalizeParsedUri($visitorLocalizationUri);
        if ($visitorLocalizationUri === '') {
            $visitorLocalizationUri = '/';
        }
        if (!\str_starts_with($visitorLocalizationUri, '/')) {
            $visitorLocalizationUri = '/' . $visitorLocalizationUri;
        }
        $rawRequestUri = $visitorLocalizationUri;
        $markApplyUrlStep('raw_request_uri');

        $area = (string)($parse['area'] ?? $parse['server']['WELINE_AREA'] ?? $server['WELINE_AREA'] ?? '');
        $isBackendArea = $area === 'backend' || $area === 'rest_backend';
        WelineEnv::set('route.is_backend', $isBackendArea, 'App applyParsedUrl');
        if (isset($parse['uri'])) {
            $uri = Url::decode_url($this->normalizeParsedUri($parse['uri']));
            // 必须始终把 parser 产出的 uri 写回 REQUEST_URI。
            // 否则 backend 场景会保留旧 URI（含 backend key 前缀），
            // 导致后续 w_env('request.uri') / Router 读取到错误路径并 404。
            $parse['server']['REQUEST_URI'] = $uri;
            $parse['server']['QUERY_STRING'] = Url::parse_url($uri, 'query');
        }
        $markApplyUrlStep('normalize_request_uri', [
            'area' => $area,
            'is_backend_area' => $isBackendArea,
        ]);

        if (!isset($parse['server']['REQUEST_URI']) || $parse['server']['REQUEST_URI'] === '') {
            $parse['server']['REQUEST_URI'] = isset($parse['uri'])
                ? Url::decode_url($this->normalizeParsedUri($parse['uri']))
                : $this->getCurrentRequestUri();
        }

        foreach ($parse['server'] as $key => $value) {
            Context::current()->set('input.server.' . $key, $value);
        }
        $markApplyUrlStep('server_context_set', [
            'keys' => \count($parse['server']),
            'origin' => TraceGate::isArmed() ? self::parsedUrlOriginProfile($parse['server']) : [],
        ]);

        if ($area !== '') {
            WelineEnv::set('area', $area, 'App applyParsedUrl');
        }

        $parsedWebsiteId = $parse['server']['WELINE_WEBSITE_ID'] ?? null;
        $hasParsedWebsite = $parsedWebsiteId !== null && $parsedWebsiteId !== '';
        if ($hasParsedWebsite) {
            WelineEnv::set('website_id', (int)$parsedWebsiteId, 'App applyParsedUrl');
            WelineEnv::set(
                'website_code',
                (string)($parse['server']['WELINE_WEBSITE_CODE'] ?? ''),
                'App applyParsedUrl'
            );
            WelineEnv::set(
                'website_url',
                (string)($parse['server']['WELINE_WEBSITE_URL'] ?? ''),
                'App applyParsedUrl'
            );
            WelineEnv::set('website.currency',
                (string)($parse['server']['WELINE_WEBSITE_CURRENCY'] ?? ''),
                'App applyParsedUrl'
            );
            WelineEnv::set('website.language',
                (string)($parse['server']['WELINE_WEBSITE_LANGUAGE'] ?? ''),
                'App applyParsedUrl'
            );
        }

        // Url::parser may return a controller/rewrite path whose localization
        // fields contain only defaults even though the immutable visitor URI
        // carried /USD/en_US/ or /en_US/USD/. Freeze the validated visitor
        // dimensions once here, before Storefront scope and every cache key.
        State::resetRequestPathLocalizationCache();
        $this->synchronizeParsedLocalization($parse, $rawRequestUri);
        Context::current()->set(
            'app.localization.synced_website_url',
            \trim((string)(RequestContext::getWelineWebsiteUrl() ?? '')),
        );

        $welineArea = (string)WelineEnv::get('area', 'frontend');
        $isBackend = $welineArea === 'backend' || $welineArea === 'rest_backend';
        // 关键：syncCurrentContextFromGlobals() 会基于 input.server 重建 Context，
        // 若 parse['server'] 缺少 WELINE_IS_BACKEND，会把 route.is_backend 回写为 false。
        // 这里在回写前显式补齐该标记，确保后续 Router::__init() 读取一致。
        $parse['server']['WELINE_IS_BACKEND'] = $isBackend;
        Context::current()->set('input.server.WELINE_IS_BACKEND', $isBackend);
        WelineEnv::set('is_backend', $isBackend, 'App applyParsedUrl');
        WelineEnv::set('url_parsed', true, 'App applyParsedUrl');
        $markApplyUrlStep('env_route_state', [
            'area' => $welineArea,
            'is_backend' => $isBackend,
            'language' => (string)($parse['language'] ?? ''),
            'currency' => (string)($parse['currency'] ?? ''),
        ]);

        // 语言/货币段不是 301 目标：路径里的语言与货币就是访客要的地址，
        // 不得重定向到更短路径或英语。历史上这里调用过一个方法体只有
        // unset() 的空实现（redirectDefaultLocalizationPrefixIfNeeded），已删除。

        // 必须用 parser 已合并进 input.server 的 REQUEST_URI，不能读旧的 request.uri（WlsRuntime 预写会残留）。
        $serverMerged = Context::current()->server();
        $currentUri = Url::decode_url($this->normalizeParsedUri($serverMerged['REQUEST_URI'] ?? '/'));
        if ($currentUri === '') {
            $currentUri = '/';
        }
        if (!\str_starts_with($currentUri, '/')) {
            $currentUri = '/' . $currentUri;
        }
        WelineEnv::set('request.uri', $currentUri, 'App applyParsedUrl');
        $markApplyUrlStep('current_uri');

        // The ingress HTTP_HOST is the validated public authority and retains a
        // non-default port. Parser-derived input.host may intentionally contain
        // only the hostname; using it here would make FPC reads and publishes
        // derive different keys on dedicated ports.
        $scheme = (string)(($server['REQUEST_SCHEME'] ?? '')
            ?: WelineEnv::get('request.scheme', Context::current()->get('input.scheme', 'http')));
        $host = \trim((string)($server['HTTP_HOST'] ?? ''));
        // Visitor identity keeps origin (may still carry /~preview/{token}/…).
        // DetectWebsite::installNavigationScope re-resolves the Website from the
        // install URL. Peeled routing URI (e.g. "/" after /~site/{code}/) would
        // match the project-Host default site and bleed Hanfu chrome into grocery.
        // Pass origin so synthetic mounts stay visible; route remainder is peeled
        // inside processSite via scopeRequestTargetWithoutLocalization.
        $originFullRequestUri = $host === '' ? '' : $scheme . '://' . $host . $rawRequestUri;
        $routingFullRequestUri = $host === '' ? '' : $scheme . '://' . $host . $currentUri;
        Context::current()->set('input.server.WELINE_ORIGIN_REQUEST_URI', $rawRequestUri);
        Context::current()->set('input.server.WELINE_FULL_REQUEST_URI', $originFullRequestUri);
        WelineEnv::set('origin_request_uri', $rawRequestUri, 'App applyParsedUrl');
        WelineEnv::set('full_request_uri', $originFullRequestUri, 'App applyParsedUrl');
        // Freeze Shared FPC identity to the same host+path engine disk uses
        // (generated/html/live/{host}/{path}). Prefer visitor pretty path when
        // ORIGIN was already promoted to /guide?view=|/guide?d= by SEO rewrite.
        $visitorIdentityPath = \Weline\Framework\Http\Fpc\FpcEngineIdentity::preferVisitorUri(
            (string)(
                WelineEnv::server('WELINE_VISITOR_REQUEST_URI', '')
                ?: ($server['WELINE_VISITOR_REQUEST_URI'] ?? '')
            ),
            $rawRequestUri,
            $currentUri,
            (string)WelineEnv::server('REQUEST_URI', ''),
        );
        $visitorIdentityFull = ($host !== '' && $visitorIdentityPath !== '')
            ? $scheme . '://' . $host . (
                \str_starts_with($visitorIdentityPath, '/') ? $visitorIdentityPath : '/' . $visitorIdentityPath
            )
            : $originFullRequestUri;
        \Weline\Framework\Http\Fpc\FpcEngineIdentity::freezeFullUrl($visitorIdentityFull);
        $markApplyUrlStep('full_request_uri', [
            'host' => $host,
            'scheme' => $scheme,
        ]);

        $scopeInstallUri = $originFullRequestUri !== '' ? $originFullRequestUri : $routingFullRequestUri;
        $navigationScope = $this->installStorefrontNavigationScope(
            $scopeInstallUri,
            $currentUri,
            $isBackend
        );
        if ($navigationScope instanceof StorefrontNavigationScope) {
            $currentUri = $navigationScope->routePath;
            Context::current()->set('input.server.REQUEST_URI', $currentUri);
            Context::current()->set('input.uri', $currentUri);
            WelineEnv::set('request.uri', $currentUri, 'App apply storefront route path');
        }
        // The Scope provider may install Website defaults while resolving the
        // Store/Channel identity. Re-assert the immutable visitor-path
        // localization before freezing the one shared cache-key context.
        //
        // Only re-run when the Scope install actually changed the website facts
        // this pass reads. When the site was already known (the steady state) the
        // inputs are identical and the whole normalization walk would repeat
        // identical work on every storefront request.
        $scopeWebsiteUrl = \trim((string)(RequestContext::getWelineWebsiteUrl() ?? ''));
        $lastSyncedWebsiteUrl = (string)(Context::current()->get('app.localization.synced_website_url', '') ?? '');
        if ($scopeWebsiteUrl !== $lastSyncedWebsiteUrl) {
            State::resetRequestPathLocalizationCache();
            $this->synchronizeParsedLocalization($parse, $rawRequestUri);
            Context::current()->set('app.localization.synced_website_url', $scopeWebsiteUrl);
        }
        $markApplyUrlStep('storefront_scope_install', [
            'installed' => RequestContext::scopeIdentity() instanceof ScopeIdentity,
            'route_path' => $navigationScope?->routePath,
            'origin' => TraceGate::isArmed() ? self::parsedUrlOriginProfile($parse['server']) : [],
        ]);

        $scopeGateEventManager = $this->resolveEventManager();
        if ($scopeGateEventManager->hasObservers('Weline_Framework::App::storefront_scope_ready_gate')) {
            $scopeGateData = [
                'navigation_scope' => $navigationScope,
                'scope_identity' => RequestContext::scopeIdentity(),
            ];
            $scopeGateEventManager->dispatch(
                'Weline_Framework::App::storefront_scope_ready_gate',
                $scopeGateData,
            );
        }
        $markApplyUrlStep('storefront_scope_ready_gate');

        // 使用方在正式缓存身份冻结前安装中性应用输入，不让能力模块反查宿主业务。
        if ($scopeGateEventManager->hasObservers('Weline_Framework::App::application_context_ready')) {
            $applicationContextData = [
                'area' => $isBackend ? 'backend' : 'frontend',
                'navigation_scope' => $navigationScope,
                'scope_identity' => RequestContext::scopeIdentity(),
            ];
            $scopeGateEventManager->dispatch(
                'Weline_Framework::App::application_context_ready',
                $applicationContextData,
            );
        }
        $scopeIdentity = RequestContext::scopeIdentity();
        $cacheKeyContextResolver = ObjectManager::getInstance(StorefrontCacheKeyContextResolver::class);
        if ($scopeIdentity instanceof ScopeIdentity
            && $scopeIdentity->scopeKind === ScopeIdentity::KIND_CHANNEL
        ) {
            $cacheKeyContext = $cacheKeyContextResolver->freezeCurrent();
        } else {
            $scopeProvider = ObjectManager::getInstance(RuntimeProviderResolver::class)
                ->resolveDetailed(StorefrontScopeInstallerInterface::class);
            $cacheKeyContext = ($isBackend || $scopeProvider->status === RuntimeProviderResolution::NOT_CONFIGURED)
                ? $cacheKeyContextResolver->freezeLegacyDefault()
                : StorefrontCacheKeyContext::currentOrRequestFence('storefront_scope_deferred');
        }
        $markApplyUrlStep('storefront_cache_key_context', [
            'cacheable' => $cacheKeyContext->cacheable,
            'failure_code' => $cacheKeyContext->failureCode,
        ]);

        // WS1: render facts bag — parallel to cache-key fingerprint; ScopeIdentity frozen above.
        $renderContext = ObjectManager::getInstance(StorefrontRenderContextInstaller::class)->installOnce();
        $markApplyUrlStep('storefront_render_context', [
            'complete' => $renderContext->complete,
            'failure_code' => $renderContext->failureCode,
            'bag_key' => \Weline\Framework\Runtime\StorefrontRenderContext::BAG_KEY,
        ]);

        $shouldDispatchUrlParsedAfter = (PROD || Runtime::isPersistent()) && !WelineEnv::get('is_backend', false);
        $markApplyUrlStep('dispatch_guard', [
            'should_dispatch' => $shouldDispatchUrlParsedAfter,
        ]);
        if ($shouldDispatchUrlParsedAfter) {
            if ($this->tryPersistentFpcFastPath()) {
                $markApplyUrlStep('fpc_fast_path', ['hit' => true]);
                $flushApplyUrlProfile();
                return;
            }
            $markApplyUrlStep('fpc_fast_path', ['hit' => false]);
            $this->resolveEventManager()->dispatch('Weline_Framework::App::url_parsed_after');
            $markApplyUrlStep('url_parsed_after_dispatch');
            if (RequestPipeline::earlyResponse() instanceof Response) {
                $markApplyUrlStep('url_parsed_after_cached_response', ['hit' => true]);
                $flushApplyUrlProfile();
                return;
            }
            $markApplyUrlStep('url_parsed_after_cached_response', ['hit' => false]);
        }

        $this->syncCookieRouteStateFromServer();
        $markApplyUrlStep('sync_cookie_route_state');
        self::syncCurrentContextFromGlobals();
        $markApplyUrlStep('sync_current_context_from_globals');
        RequestContext::syncFromContext();
        $markApplyUrlStep('request_context_sync');
        $this->invalidateCurrentRequestUriCache();
        $markApplyUrlStep('invalidate_uri_cache');
        $flushApplyUrlProfile();
    }

    /**
     * Synchronize the authoritative language/currency dimensions before any
     * Storefront cache context is frozen.
     *
     * Path localization wins over parser query/cookie/default values. Language
     * remains constrained by the Website language provider; an exact currency
     * path segment is itself a route identity and therefore must not collapse
     * merely because the Website selector does not currently advertise it.
     * Both orders converge on one semantic variant without merging their exact
     * visitor-facing URI cache keys.
     *
     * @param array<string, mixed> $parse
     */
    private function synchronizeParsedLocalization(array &$parse, string $rawRequestUri): void
    {
        if (!isset($parse['server']) || !\is_array($parse['server'])) {
            $parse['server'] = [];
        }

        // Path currency/language must be read from the routing URI after
        // normalize_visitor_uri peels mounts (Theme /~preview/{token}/… →
        // /~site/{code}/…). Origin still carries the preview namespace, so
        // feeding it here would leave ~preview/token as the first segments and
        // drop path currency — collapsing EUR onto the website default under
        // live preview while formal /~site/…/EUR kept working.
        $localizationUri = $rawRequestUri;
        try {
            $normalized = Url::normalizeVisitorUri($rawRequestUri);
            $routing = \trim((string)($normalized['routing_uri'] ?? ''));
            if ($routing !== '') {
                $localizationUri = $routing;
            }
        } catch (\Throwable) {
        }

        $path = (string)(\parse_url($localizationUri, \PHP_URL_PATH) ?: '/');
        $websiteUrl = \trim((string)(
            $parse['server']['WELINE_WEBSITE_URL'] ?? WelineEnv::get('website_url', '')
        ));
        $path = State::stripWebsitePathPrefix($path, $websiteUrl);
        // 子路径安装：站点探测解析出的挂载前缀（Website.path / 域名 sub_path / 店铺 / 渠道）
        // 必须先剥掉再判定本地化前缀，否则挂载段会被当成货币/语言段（甚至误杀整站）。
        foreach (['route.website_path_prefix', 'route.scope_path_prefix'] as $mountPrefixKey) {
            $mountPrefix = (string)(RequestContext::get($mountPrefixKey, '') ?? '');
            if ($mountPrefix !== '') {
                $path = State::stripWebsitePathPrefix($path, $mountPrefix);
            }
        }
        $segments = \array_values(\array_filter(
            \explode('/', \trim($path, '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        $pathLocalization = State::resolveLocalizationFromPathSegments($segments);

        $pathCurrency = \strtoupper(\trim((string)($pathLocalization['currency'] ?? '')));
        $pathCurrencyRejected = false;
        $rejectedPathCurrency = '';
        $area = (string)(
            ($parse['area'] ?? '')
            ?: ($parse['server']['WELINE_AREA'] ?? '')
            ?: WelineEnv::get('area', '')
        );
        $isBackendArea = $area === 'backend' || $area === 'rest_backend';

        $pathLanguage = \str_replace('-', '_', \trim((string)($pathLocalization['language'] ?? '')));
        $pathLanguageRejected = false;
        $rejectedPathLanguage = '';
        if ($pathLanguage !== '') {
            $pathLanguageAllowed = $isBackendArea
                ? State::isLanguageCodeShape($pathLanguage)
                : State::isAllowedLanguageCode($pathLanguage);
            if (!$pathLanguageAllowed) {
                $pathLanguageRejected = true;
                $rejectedPathLanguage = $pathLanguage;
                $pathLanguage = '';
            }
        }
        if ($pathLanguageRejected && !$isBackendArea && $rejectedPathLanguage !== '') {
            RequestContext::set('route.rejected_path_language', $rejectedPathLanguage);
        } else {
            RequestContext::set('route.rejected_path_language', '');
        }
        if (!$isBackendArea && $pathCurrency !== '' && !State::isAllowedCurrencyCode($pathCurrency)) {
            // Unsupported currency stays on the URL. Page prices use the website default.
            $pathCurrencyRejected = true;
            $rejectedPathCurrency = $pathCurrency;
            $pathCurrency = '';
        }
        RequestContext::set(
            'route.rejected_path_currency',
            $pathCurrencyRejected ? $rejectedPathCurrency : ''
        );
        if (!$isBackendArea
            && ($pathCurrencyRejected || $pathLanguageRejected)
            && !WelineEnv::get('is_static_file', false)
        ) {
            $this->rejectStorefrontRoutePrefix($rejectedPathCurrency, $rejectedPathLanguage, $rawRequestUri);
        }
        if ($pathLanguageRejected) {
            // Rejected path locale must not linger as PATH_LANG memory (fake prefix).
            unset($parse['server']['WELINE_URL_PATH_LANG']);
            try {
                WelineEnv::removeServer('WELINE_URL_PATH_LANG');
            } catch (\Throwable) {
            }
            State::resetRequestPathLocalizationCache();
        }

        $parsedCurrency = \strtoupper(\trim((string)(
            $parse['currency'] ?? $parse['server']['WELINE_USER_CURRENCY'] ?? ''
        )));
        if ($parsedCurrency !== '' && !State::isAllowedCurrencyCode($parsedCurrency)) {
            $parsedCurrency = '';
        }
        $effectiveCurrency = $pathCurrency !== '' ? $pathCurrency : $parsedCurrency;
        if ($effectiveCurrency === '') {
            $effectiveCurrency = \strtoupper(\trim((string)WelineEnv::get('user.currency', '')));
        }
        if ($pathCurrencyRejected
            || ($pathCurrency === ''
                && ($effectiveCurrency === '' || !State::isAllowedCurrencyCode($effectiveCurrency)))
        ) {
            $effectiveCurrency = State::resolveWebsiteDefaultCurrency();
        }

        $parsedLanguage = \str_replace('-', '_', \trim((string)(
            $parse['language'] ?? $parse['server']['WELINE_USER_LANG'] ?? ''
        )));
        if ($parsedLanguage !== '' && !State::isAllowedLanguageCode($parsedLanguage)) {
            $parsedLanguage = '';
        }
        if ($pathLanguage !== '') {
            $effectiveLanguage = $pathLanguage;
        } elseif ($isBackendArea) {
            // Unprefixed backend URLs: personal language > global backend default.
            // Independent of the website storefront default.
            $effectiveLanguage = State::resolveBackendEffectiveDefaultLanguage();
        } else {
            // Unprefixed storefront URLs: always re-fill from Website default data.
            // Never keep the previous Fiber/request route.language (Worker leftover),
            // Cookie residual, or a hardcoded zh_Hans_CN bootstrap.
            $effectiveLanguage = State::resolveWebsiteDefaultLanguage();
        }
        if ($isBackendArea) {
            if ($effectiveLanguage === '' || !State::isLanguageCodeShape($effectiveLanguage)) {
                $effectiveLanguage = State::resolveBackendEffectiveDefaultLanguage();
            }
        } elseif ($effectiveLanguage === '' || !State::isAllowedLanguageCode($effectiveLanguage)) {
            $effectiveLanguage = State::resolveWebsiteDefaultLanguage();
        }

        $parse['currency'] = $effectiveCurrency;
        $parse['language'] = $effectiveLanguage;
        $parse['server']['WELINE_USER_CURRENCY'] = $effectiveCurrency;
        $parse['server']['WELINE_USER_LANG'] = $effectiveLanguage;
        // Canonical write: overwrite RequestContext every request — path language or
        // Website default. Leftover route.language from the prior request must not win.
        RequestContext::setWelineUserCurrency($effectiveCurrency);
        RequestContext::setWelineUserLang($effectiveLanguage);
        State::resetLangLocalCache();
    }

    /**
     * 店面非法前缀门禁（2026-12-14 用户架构裁决）：
     *
     * 路径首段形似货币/语言但被站点白名单拒绝 = 确定的攻击（正常页面链接只会带
     * 启用中的货币/激活语言）。按模式处置：
     *  - enforce（默认）：立即 404，不进渲染管线（零冷渲成本）；
     *  - observe：照常服务，只发事件（灰度期收集误伤证据）。
     *
     * 两种模式都 dispatch Weline_Framework::storefront_route_invalid：
     * WLS 监听事件按 client_ip 计数 → 临时 ban → 多次重犯永久封禁，
     * 通过 rDNS 双向验证的正规爬虫豁免（爬死链是它们的索引职责）。
     */
    private function rejectStorefrontRoutePrefix(
        string $rejectedCurrency,
        string $rejectedLanguage,
        string $rawRequestUri,
    ): void {
        // synchronizeParsedLocalization 在 scope 安装前后可能跑两次：
        // 同一请求的同一攻击只发一次事件（否则计数翻倍）。
        if (RequestContext::get('route.prefix_gate.fired', false) === true) {
            return;
        }
        // 认领登记表：被静态路由 / Router.php 声明 / URL 重写认领的段
        // 一律放行给路由器裁决（/FAQ、/en_US 类真实路径不得误杀）。
        try {
            $claims = ObjectManager::getInstance(StorefrontPathClaimRegistry::class);
            if (($rejectedCurrency !== '' && $claims->claims($rejectedCurrency))
                || ($rejectedLanguage !== '' && $claims->claims($rejectedLanguage))
            ) {
                return;
            }
        } catch (\Throwable) {
        }
        $mode = \strtolower(\trim((string)WelineEnv::get(
            'storefront_route_gate',
            StorefrontRouteInvalidSignal::MODE_ENFORCE
        )));
        $signal = StorefrontRouteInvalidSignal::fromRejection(
            rejectedCurrency: $rejectedCurrency,
            rejectedLanguage: $rejectedLanguage,
            uri: $rawRequestUri,
            host: (string)WelineEnv::server('HTTP_HOST', ''),
            clientIp: (string)WelineEnv::server('REMOTE_ADDR', ''),
            mode: $mode,
        );
        if ($signal === null) {
            return;
        }
        RequestContext::set('route.prefix_gate.fired', true);
        try {
            $payload = $signal->payload();
            $this->resolveEventManager()->dispatch(StorefrontRouteInvalidSignal::EVENT_NAME, $payload);
        } catch (\Throwable) {
            // 观测事件不得影响请求处置：WLS 侧不可用时仍按模式执行。
        }
        if ($signal->isEnforceMode()) {
            throw new NoRouterException(404, 'Unknown storefront route');
        }
    }

    /**
     * Install Website/Store/Channel exactly once before any storefront FPC
     * lookup. QueryBin uses its signed Worker/Scope recovery gate because its
     * fixed API URI cannot authoritatively select a path-based Store.
     */
    private function installStorefrontNavigationScope(
        string $fullRequestUri,
        string $currentUri,
        bool $isBackend,
    ): ?StorefrontNavigationScope {
        if ($isBackend
            || WelineEnv::get('is_static_file', false)
            || $this->isFrontendWorkerScopeDeferredRequestUri($currentUri)) {
            return null;
        }

        $existingIdentity = RequestContext::scopeIdentity();
        if ($existingIdentity instanceof ScopeIdentity) {
            if ($existingIdentity->scopeKind !== ScopeIdentity::KIND_CHANNEL
                || RequestContext::scopeMetadata() === null) {
                ObjectManager::getInstance(Response::class)
                    ->noRouter(503, (string)__('当前请求的商城范围未完整冻结'));
            }
            $routePath = RequestContext::getStorefrontRoutePath();
            if ($routePath === null) {
                ObjectManager::getInstance(Response::class)
                    ->noRouter(503, (string)__('当前请求的商城路由上下文未完整冻结'));
            }
            return new StorefrontNavigationScope($existingIdentity, $routePath);
        }

        $resolution = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolveDetailed(StorefrontScopeInstallerInterface::class);
        if ($resolution->status === RuntimeProviderResolution::NOT_CONFIGURED) {
            return null;
        }
        if (!$resolution->isAvailable()
            || !$resolution->provider instanceof StorefrontScopeInstallerInterface) {
            ObjectManager::getInstance(Response::class)
                ->noRouter(503, (string)__('商城范围服务暂不可用'));
        }

        $navigationScope = $resolution->provider->installNavigationScope($fullRequestUri);
        $identity = $navigationScope->identity;
        $installedIdentity = RequestContext::scopeIdentity();
        if ($identity->scopeKind !== ScopeIdentity::KIND_CHANNEL
            || !$installedIdentity instanceof ScopeIdentity
            || !$installedIdentity->equals($identity)) {
            ObjectManager::getInstance(Response::class)
                ->noRouter(503, (string)__('商城范围安装失败'));
        }

        return $navigationScope;
    }

    private function tryPersistentFpcFastPath(): bool
    {
        if (!Runtime::isPersistent()) {
            return false;
        }
        if ((string)WelineEnv::get('request.method', 'GET') !== 'GET') {
            return false;
        }
        if (!WelineEnv::get('url_parsed', false) || WelineEnv::get('is_backend', false)) {
            return false;
        }

        try {
            $coordinator = ObjectManager::getInstance(FullPageCacheCoordinator::class);
            if (!$coordinator->canServeCachedResponse('GET')) {
                return false;
            }
            // Process L1 first, then shared. processOnly-only misses forced a full
            // Router SSR even when shared FPC was warm (debug 70285b: process-miss
            // + shared_hit/hydrate_ok for logged-in `/` and `/products`).
            // The gate above already ran for this request, so the probes must not
            // re-run it (0.2–0.5 ms each).
            $response = $coordinator->getCachedResponse('GET', true, true);
            if (!$response instanceof Response) {
                $response = $coordinator->getCachedResponse('GET', false, true);
            }
            if (!$response instanceof Response) {
                return false;
            }
            RequestPipeline::registerEarlyResponse($response);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function initializeRouter(): Router
    {
        $router = ObjectManager::getInstance(Router::class);
        $router->__init();
        return $router;
    }

    public function startSessionIfNeeded(): void
    {
        if (!$this->shouldEagerStartSessionForCurrentRequest()) {
            return;
        }

        $requestUri = (string)WelineEnv::get('request.uri', '/');
        $requestMethod = (string)WelineEnv::get('request.method', 'GET');
        $protocol = (string)WelineEnv::server('HTTP_X_WELINE_PROTOCOL', '');
        if (
            $requestMethod === 'POST'
            && $this->isFrontendQueryBinRequestUri($requestUri)
            && $protocol === 'worker-query-bin-v1'
        ) {
            return;
        }
        // Scope hole-punch must only emit the protocol bootstrap cookie — never
        // eager-mint/reassert WELINE_CUSTOMER_SESSID* and risk racing the login jar.
        if ($this->isFrontendScopeBootstrapRequestUri($requestUri)) {
            return;
        }

        if ($this->canDeferFrontendSessionStart($requestMethod)) {
            return;
        }

        $session = SessionFactory::getInstance()->createSession();
        // 只有进入本方法前已经启动（例如 run_before 先行启动）才需要重写 Cookie：
        // 新建会话时 start() 已按 cookie_lifetime 发过一次，再 reassert 会用 defaultTtl 覆盖 Expires。
        $wasStarted = $session->isStarted();
        $session->start('');
        if ($wasStarted) {
            $this->reassertSessionCookieWire();
        }
    }

    private function isFrontendQueryBinRequestUri(string $requestUri): bool
    {
        $path = (string)(\parse_url($requestUri, \PHP_URL_PATH) ?: $requestUri);
        $normalizedPath = \strtolower('/' . \ltrim($path, '/'));

        return $normalizedPath === \strtolower(Env::getFrontendQueryBinPath())
            // Url::parser removes the rest_frontend prefix before scope/session
            // gates run. Keep the exact internal transport path deferred too.
            || $normalizedPath === '/framework/query-bin';
    }

    private function isFrontendWorkerScopeDeferredRequestUri(string $requestUri): bool
    {
        if ($this->isFrontendQueryBinRequestUri($requestUri)) {
            return true;
        }
        if ($this->isFrontendScopeBootstrapRequestUri($requestUri)) {
            return true;
        }

        $path = (string)(\parse_url($requestUri, \PHP_URL_PATH) ?: $requestUri);
        $normalizedPath = '/' . \ltrim($path, '/');
        $restPrefix = \trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/');
        $streamPath = '/' . ($restPrefix !== '' ? $restPrefix . '/' : '') . 'framework/stream';

        $normalizedPath = \strtolower($normalizedPath);
        return $normalizedPath === \strtolower($streamPath)
            || $normalizedPath === '/framework/stream';
    }

    private function isFrontendScopeBootstrapRequestUri(string $requestUri): bool
    {
        $path = (string)(\parse_url($requestUri, \PHP_URL_PATH) ?: $requestUri);
        $normalizedPath = \strtolower('/' . \ltrim($path, '/'));
        $restPrefix = \trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/');
        $prefixed = $restPrefix !== ''
            ? '/' . \strtolower($restPrefix) . '/frontend/scope-bootstrap'
            : '';

        return $normalizedPath === '/api/frontend/scope-bootstrap'
            || $normalizedPath === '/frontend/scope-bootstrap'
            || $normalizedPath === '/api/frontend/scopebootstrap'
            || $normalizedPath === '/frontend/scopebootstrap'
            || ($prefixed !== '' && (
                $normalizedPath === $prefixed
                || $normalizedPath === \str_replace('scope-bootstrap', 'scopebootstrap', $prefixed)
            ));
    }

    private function canDeferFrontendSessionStart(string $requestMethod): bool
    {
        if (WelineEnv::get('is_backend', false)) {
            return false;
        }

        $method = \strtoupper(\trim($requestMethod) ?: 'GET');
        if (!\in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }

        return true;
    }

    private function shouldEagerStartSessionForCurrentRequest(): bool
    {
        if (WelineEnv::get('is_static_file', false)) {
            return false;
        }

        $path = $this->normalizeRequestPath($this->getCurrentRequestUri());
        $sessionConfig = $this->getSessionConfigForRequestPath($path);
        if (!\is_array($sessionConfig)) {
            $sessionConfig = [];
        }

        if (($sessionConfig['eager_start'] ?? true) === false) {
            return false;
        }

        $excludedPaths = $sessionConfig['eager_start_excluded_paths'] ?? [];
        if (\is_string($excludedPaths)) {
            $excludedPaths = \array_filter(\array_map('trim', \explode(',', $excludedPaths)));
        }
        if (!\is_array($excludedPaths) || $excludedPaths === []) {
            return true;
        }

        foreach ($excludedPaths as $excludedPath) {
            if (!\is_string($excludedPath) || $excludedPath === '') {
                continue;
            }

            $excludedPath = $this->normalizeRequestPath($excludedPath);
            if (\str_ends_with($excludedPath, '/*')) {
                $prefix = \rtrim(\substr($excludedPath, 0, -2), '/');
                if ($prefix === '' || $path === $prefix || \str_starts_with($path, $prefix . '/')) {
                    return false;
                }
                continue;
            }

            if ($path === $excludedPath) {
                return false;
            }
        }

        return true;
    }

    private function getSessionConfigForRequestPath(string $path): array
    {
        $sessionConfig = Env::getInstance()->getConfig('session', []);
        if (!\is_array($sessionConfig)) {
            $sessionConfig = [];
        }

        $moduleSessionConfig = $this->getModuleSessionConfigForRequestPath($path);
        if ($moduleSessionConfig !== []) {
            $sessionConfig = \array_replace_recursive($sessionConfig, $moduleSessionConfig);
        }

        return $sessionConfig;
    }

    private function getModuleSessionConfigForRequestPath(string $path): array
    {
        return $this->getModuleConfigForRequestPath($path, 'session');
    }

    private function getModuleConfigForRequestPath(string $path, string $configKey): array
    {
        $route = \strtolower((string)(\explode('/', \trim($path, '/'))[0] ?? ''));
        if ($route === '') {
            return [];
        }

        $cacheKey = $configKey . "\0" . $route;
        if (!\array_key_exists($cacheKey, self::$moduleConfigByRouteAndKey)) {
            self::$moduleConfigByRouteAndKey[$cacheKey] = [];
            foreach (Env::getInstance()->getActiveModules() as $moduleName => $module) {
                $router = \strtolower(\trim((string)($module['router'] ?? ''), '/'));
                $backendRouter = \strtolower(\trim((string)($module['backend_router'] ?? ''), '/'));
                if ($route !== $router && $route !== $backendRouter) {
                    continue;
                }

                $moduleConfig = Env::module_env((string)$moduleName, $configKey) ?? [];
                self::$moduleConfigByRouteAndKey[$cacheKey] = \is_array($moduleConfig) ? $moduleConfig : [];
                break;
            }
        }

        return self::$moduleConfigByRouteAndKey[$cacheKey] ?? [];
    }

    public function runRouter(?Router $router = null): mixed
    {
        $router ??= $this->initializeRouter();

        if (PROD) {
            try {
                return $router->start();
            } catch (\ReflectionException|App\Exception $e) {
                throw new Exception(__('系统错误：%{1}', $e->getMessage()));
            }
        }

        return $router->start();
    }

    public function dispatchRunAfter(mixed $result): mixed
    {
        $eventManager = $this->resolveEventManager();
        if (!$eventManager->hasObservers('Weline_Framework::App::run_after')) {
            return $result;
        }

        $data = new DataObject(['result' => $result]);
        $eventManager->dispatch('Weline_Framework::App::run_after', $data);
        return $data->getData('result');
    }

    public function normalizeOutput(mixed $result): string
    {
        if ($result instanceof Response) {
            $result = self::absorbResponseObject($result);
        }

        if (\is_array($result)) {
            $result = \json_encode($result);
            throw new ResponseTerminateException(200, $result, ['Content-Type' => 'application/json']);
        }

        $output = (string)$result;
        $rewriter = \Weline\Framework\Deploy\StaticAssetHtmlRewriter::class;
        if (\str_contains($output, '/static/')) {
            // WLS 正常响应不走 response_ready，这里兜底：占位符解析 + 字面 /static/ 按代次改写。
            // rewrite() 内部对无可改写内容自行早退。
            $output = $rewriter::rewrite($output);
        }

        return $output;
    }

    public function broadcastTelemetry(string $result, ?Request $request = null, bool $forceResultMutation = false): string
    {
        return TelemetryBroadcaster::broadcast($result, $request, $forceResultMutation);
    }

    /**
     * @DESC         |环境变量操作
     *
     * 参数区：
     *
     * @param string|null $key
     * @param null $value
     *
     * @return mixed
     */
    public static function Env(string $key = '', mixed $value = null): mixed
    {
        if (!isset(self::$_env)) {
            self::$_env = Env::getInstance();
        }

        if ($key === '') {
            return self::$_env;
        }

        if (\func_num_args() === 1) {
            return self::$_env->getConfig($key);
        }

        return self::$_env->setConfig($key, $value);
    }

    /**
     * @DESC         |初始化
     *
     * 参数区：
     */
    public static function init()
    {
        # 系统变量
        #--1 目录分隔符
        if (!defined('DS')) {
            define('DS', DIRECTORY_SEPARATOR);
        }
        // ############################# 系统配置 #####################
        // 执行时间
        if (!defined('START_TIME')) {
            define('START_TIME', microtime(true));
        }
        // 单元测试环境
        if (!defined('ENV_TEST')) {
            // 检查是否通过参数启用了测试模式
            $enableTest = false;
            if (PHP_SAPI === 'cli') {
                global $argv;
                if (isset($argv) && is_array($argv)) {
                    foreach ($argv as $arg) {
                        if ($arg === '--test' || $arg === '-t' || strpos($arg, '--test=') === 0) {
                            $enableTest = true;
                            break;
                        }
                    }
                }
                // 检查环境变量
                if (!$enableTest && (getenv('WELINE_ENABLE_TEST') === '1' || getenv('WELINE_ENABLE_TEST') === 'true')) {
                    $enableTest = true;
                }
            }
            // Web 环境下不允许启用测试模式
            // 注释掉以下代码，确保 Web 请求中不会启用测试
            // if (!$enableTest && Context::current()->get('input.server.WELINE_ENABLE_TEST') === '1') {
            //     $enableTest = true;
            // }
            define('ENV_TEST', $enableTest);
        }
        // 运行模式
        if (!defined('CLI')) {
            define('CLI', PHP_SAPI === 'cli');
        }
        // 系统是否WIN
        if (!defined('IS_WIN')) {
            define('IS_WIN', strtolower(substr(PHP_OS, 0, 3)) === 'win');
        }
        // 检测项目根目录
        if (!defined('BP')) {
            echo('请告知根目录BP(常量)的位置。');
            System::exit(0);
        }
        // Relocatable pub/var/media roots from env.php directories (defaults = BP/*).
        \Weline\Framework\App\DirectoryList::defineBootstrapConstants(BP);
        // SERVER 整理
        if (self::isRequestRuntime()) {
            $context = Context::current();
            $requestUri = (string)$context->get('input.server.REQUEST_URI', $context->get('input.uri', '/'));
            if ($requestUri === '') {
                $requestUri = '/';
            }
            $context->set('input.server.WELINE_ORIGIN_REQUEST_URI', $requestUri);
            // 完整的地址拼接（包含端口）
            $scheme = (string)$context->get('input.server.REQUEST_SCHEME', $context->get('input.scheme', 'http'));
            // Only the validated public Host authority is allowed here. Do not
            // reconstruct it from SERVER_NAME/input.host or guess a public port
            // from the local listener's SERVER_PORT.
            $host = \trim((string)$context->get('input.server.HTTP_HOST', ''));
            if ($host !== '') {
                $context->set('input.server.WELINE_FULL_REQUEST_URI', $scheme . '://' . $host . $requestUri);
            } else {
                // WLS：GlobalsEmulator / processUrlParse 可能已写入完整 URI；避免 host 暂不可见时清空导致 FPC 键回退到 http://localhost/
                $prior = (string)$context->get('input.server.WELINE_FULL_REQUEST_URI', '');
                if ($prior !== '' && str_contains($prior, '://')) {
                    // 保留
                } else {
                    $context->set('input.server.WELINE_FULL_REQUEST_URI', '');
                }
            }
        } else {
            Context::current()->set('input.server.WELINE_FULL_REQUEST_URI', '');
        }

        // ############################# 应用相关配置 #####################
        // 应用 目录 (默认访问 web)
        if (!defined('APP_PATH')) {
            define('APP_PATH', BP . 'app' . DS);
        }
        if (!defined('APP_CODE_PATH')) {
            define('APP_CODE_PATH', BP . 'app' . DS . 'code' . DS);
        }
        // 应用配置文件
        if (is_file(APP_CODE_PATH . 'config.php')) {
            require APP_CODE_PATH . 'config.php';
        }
        // 开发 目录
        if (!defined('DEV_PATH')) {
            define('DEV_PATH', BP . 'dev' . DS);
        }
        // 主题 目录
        if (!defined('APP_DESIGN_PATH')) {
            define('APP_DESIGN_PATH', APP_CODE_PATH . 'design' . DS);
        }
        // 静态 目录
        if (!defined('APP_STATIC_PATH')) {
            define('APP_STATIC_PATH', PUB . 'static' . DS);
        }
        // 应用 配置 目录 (默认访问 etc)
        if (!defined('APP_ETC_PATH')) {
            define('APP_ETC_PATH', BP . 'app' . DS . 'etc' . DS);
        }

        // 系统UMASK
        if (!defined('SYSTEM_UMASK')) {
            define('SYSTEM_UMASK', 0022);
        }
        umask(SYSTEM_UMASK);
        // ############################# 环境配置 #####################
        // 先加载环境配置，以便判断是否为开发者模式
        // 环境
        $config = (array) Env::getInstance()->getConfig();
        
        // 提前加载辅助函数，以便使用 w_array_get 点号语法访问配置
        require_once __DIR__ . '/Common/functions.php';
        
        // 开发者模式下的 OpCache 处理
        // 性能优化：不再每次请求都调用 opcache_reset()，改为按需失效
        // opcache_reset() 会清除所有缓存，严重影响性能
        // 建议：在开发环境中配置 opcache.revalidate_freq=0 和 opcache.validate_timestamps=1
        if (w_array_get($config, 'system.deploy') === 'dev') {
            // 仅在需要时禁用 OpCache（通过配置控制）
            if (isset($config['opcache_disable']) && $config['opcache_disable'] && function_exists('opcache_get_status')) {
                if (ini_get('opcache.enable')) {
                    ini_set('opcache.enable', '0');
                }
            }
            // 注意：如果需要强制刷新 OpCache，请运行 CLI 命令: php bin/w cache:flush
            // 或在配置中设置 opcache_reset_on_request=true（不推荐，影响性能）
            if (isset($config['opcache_reset_on_request']) && $config['opcache_reset_on_request']) {
                if (function_exists('opcache_reset')) {
                    opcache_reset();
                }
            }
        }
        
        // 调试模式
        if (!defined('DEBUG')) {
            if (isset($config['debug']) and $config['debug']) {
                define('DEBUG', true);
            } else {
                if (!defined('DEBUG') and isset($config['debug_key'])) {
                    if ((\w_env_get('debug') !== null && (\w_env_get('debug') === $config['debug_key'])) || (Cookie::get('w_debug') === '1')) {
                        define('DEBUG', true);
                    } else {
                        define('DEBUG', false);
                    }
                } else {
                    define('DEBUG', false);
                }
            }
        }
        if (\w_env_get('debug') !== null && isset($config['debug_key'])) {
            if (\w_env_get('debug') === $config['debug_key']) {
                setcookie('w_debug', '1', 0, '/', '', false, false);
                setcookie('w_debug', '1', 0, '/' . $config['admin'], '', false, false);
            } elseif (\w_env_get('debug') === '0') {
                setcookie('w_debug', '', 0, '/', '', false, false);
                setcookie('w_debug', '', 0, '/' . $config['admin'], '', false, false);
            }
        }
        // 沙盒模式
        if (!defined('SANDBOX')) {
            if (isset($config['sandbox_key'])) {
                if ((\w_env_get('sandbox') !== null && (\w_env_get('sandbox') === $config['sandbox_key'])) || (Cookie::get('w_sandbox') === '1')) {
                    define('SANDBOX', true);
                } else {
                    define('SANDBOX', false);
                }
            } else {
                define('SANDBOX', false);
            }
        }
        if (isset($config['sandbox_key']) && \w_env_get('sandbox') !== null) {
            if (\w_env_get('sandbox') === $config['sandbox_key']) {
                setcookie('w_sandbox', '1', 0, '/', '', false, false);
                setcookie('w_sandbox', '1', 0, '/' . $config['admin'], '', false, false);
            } elseif (\w_env_get('sandbox') === '0') {
                setcookie('w_sandbox', '', 0, '/', '', false, false);
                setcookie('w_sandbox', '', 0, '/' . $config['admin'], '', false, false);
            }
        }

        // 通用加载（在关闭 OpCache 之后加载，确保代码不会被缓存）
        \Weline\Framework\Common\Loader::load();
        
        // 如果启用了测试模式，尝试加载 Pest 测试框架
        // 重要：只在 CLI 模式下加载，Web 请求生命周期中不允许运行测试框架
        if (CLI && defined('ENV_TEST') && ENV_TEST === true) {
            try {
                \Weline\Framework\Test\Pest\Boot::boot();
            } catch (\Exception $e) {
                // 如果 Pest 未安装，静默失败（不影响正常应用运行）
                if (DEBUG) {
                    w_log_error('Pest 测试框架加载失败: ' . $e->getMessage(), [], 'framework_pest');
                }
            }
        }
        
        // 助手函数
        $handle_functions = APP_ETC_PATH . 'functions.php';
        if (is_file($handle_functions)) {
            require $handle_functions;
        }

        // 调试模式
        if (!defined('DEV')) {
            define('DEV', w_array_get($config, 'system.deploy') === 'dev');
        };
        if (!defined('PROD')) {
            define('PROD', w_array_get($config, 'system.deploy') === 'prod');
        };
        
        // 代码美化模式
        if (!defined('PHP_CS')) {
            define('PHP_CS', w_array_get($config, 'dev.php_cs', false));
        };
        //报告错误：生产也必须记录 warning/error（display_errors 已在下方单独关闭），
        //只降噪 notice/deprecated，不再整体静音——否则排障时日志里什么都没有。
        error_reporting(DEBUG
            ? E_ALL
            : (E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE));

        // 根据调试模式设置PHP错误显示
        if (DEBUG) {
            // 调试模式：显示所有错误
            ini_set('display_errors', '1');
            ini_set('display_startup_errors', '1');
            ini_set('log_errors', '1');
        } else {
            // 生产模式：关闭错误显示，但记录到日志
            ini_set('display_errors', '0');
            ini_set('display_startup_errors', '0');
            ini_set('log_errors', '1');
        }
        
        // 设置 PHP 错误日志路径到 var/log/php_error.log
        $phpErrorLogFile = Env::varDir() . 'log' . DS . 'php_error.log';
        $phpErrorLogDir = dirname($phpErrorLogFile);
        if (!is_dir($phpErrorLogDir)) {
            @mkdir($phpErrorLogDir, 0755, true);
        }
        ini_set('error_log', $phpErrorLogFile);

        // 错误报告（致命错误由 Framework\Exception\Handler\ShutdownHandler 或 Server\Log\Error 层统一输出 [E_ERROR] 格式，此处不再重复输出「致命错误」）
        if (DEV || CLI) {
            ini_set('error_reporting', E_ALL);
        }
    }

    /**
     * 运行时抽象层入口：Runtime::createRuntime() 按当前进程检测选用 WLS Provider（Server WlsRuntime）或 FpmRuntime，再 bootstrap → handle → terminate。
     *
     * @return string 响应内容
     * @throws Exception
     */
    public static function runWithRuntime(): string
    {
        $runtime = Runtime::createRuntime();
        $runtime->bootstrap();
        try {
            return $runtime->handle();
        } finally {
            $runtime->terminate();
        }
    }

    private function runPipeline(): mixed
    {
        if (!self::isRequestRuntime()) {
            $this->bootstrapRequestCycle();
            $this->dispatchRunBefore();
            $resultStr = $this->applyGlobalRegions($this->normalizeOutput($this->dispatchRunAfter('')));
            return $this->broadcastTelemetry($resultStr, $this->resolveRequest());
        }

        $execution = (new RequestPipeline())->execute($this);
        $resultStr = $this->applyGlobalRegions($this->normalizeOutput($execution->output()));
        return $this->broadcastTelemetry($resultStr, $this->resolveRequest());
    }

    /**
     * Append the global regions to storefront HTML.
     *
     * This is the single engine-independent outlet of the request pipeline: it does not
     * matter whether the page came from a compiled template, a solidified artefact or the
     * original-source fallback. Additive and idempotent; non-page payloads are untouched.
     */
    private function applyGlobalRegions(string $html): string
    {
        if (!str_contains($html, '<head') || !str_contains($html, '</body>')) {
            return $html;
        }
        try {
            return \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Runtime\GlobalRegionInjectorInterface::class)
                ->ensure($html, 'frontend');
        } catch (\Throwable) {
            return $html;
        }
    }

    /**
     * @DESC         |框架应用运行
     *
     * @Author       秋枫雁飞
     * @Email        aiweline@qq.com
     * @Forum        https://bbs.aiweline.com
     * @Description  此文件源码由Aiweline（秋枫雁飞）开发，请勿随意修改源码！
     *
     * 参数区：
     * @throws Exception
     * @throws \Weline\Framework\Http\ResponseTerminateException 响应终止异常，由 Runtime 层捕获处理
     */
    public static function run(): string
    {
        # ----------事件：run之前 开始------------
        return (new self())->runPipeline();
    }

    /**
     * @DESC         |安装
     *
     * 参数区：
     */
    public function install(): void
    {
        require BP . 'setup/index.php';
    }

    /**
     * @DESC         | 助手函数
     *
     * 参数区：
     *
     * @return Helper
     */
    public static function helper(): Helper
    {
        return new App\Helper();
    }

    private function primeRequestRouteHints(string $uri): void
    {
        // Single early writer: path localization → RequestContext only.
        // Readers (State::getLang/getCurrency, WidgetI18n) must not re-parse URI.
        State::writeLocalizationHintsFromUri($uri);
    }

    /**
     * Visitor URI that may still carry /{CURRENCY}/{locale}/ before SEO rewrite strips REQUEST_URI.
     */
    private function resolveOriginRequestUriForPrime(): string
    {
        $candidates = [
            (string)WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', ''),
            (string)WelineEnv::server('ORIGIN_REQUEST_URI', ''),
            (string)WelineEnv::get('origin_request_uri', ''),
            (string)WelineEnv::server('WELINE_FULL_REQUEST_URI', ''),
            (string)WelineEnv::get('full_request_uri', ''),
            $this->getCurrentRequestUri(),
        ];
        foreach ($candidates as $uri) {
            $uri = \trim($uri);
            if ($uri === '' || $uri === '/') {
                continue;
            }
            if (!\str_starts_with($uri, '/') && \str_contains($uri, '://')) {
                $path = (string)(\parse_url($uri, \PHP_URL_PATH) ?: '');
                if ($path !== '' && $path !== '/') {
                    return $path;
                }
                continue;
            }

            return \str_starts_with($uri, '/') ? $uri : '/' . $uri;
        }

        return '/';
    }

    private function syncCookieRouteStateFromServer(): void
    {
        if (WelineEnv::get('is_static_file', false)) {
            return;
        }

        // A first-time public GET can derive Website/Store/Channel from its
        // host and path on every request. Avoid emitting route-state cookies
        // for that anonymous shell so the response remains publishable to FPC.
        // Existing cookie-bearing visitors keep the legacy synchronization.
        if ($this->shouldDeferAnonymousFrontendRouteStateCookies()) {
            return;
        }

        if ($this->shouldSuppressResponseCookiesForCurrentRequest()) {
            return;
        }

        // Site / lang / currency identity is Host + path/query + RequestContext —
        // never sticky cookies. Expire residuals only (do not rewrite).
        $this->expireStorefrontLanguageCookies();
        $this->expireStorefrontCurrencyCookies();
        $this->expireStorefrontWebsiteStickyCookies();

        // CookieScope comes from RequestContext website_id; re-emit Session under
        // the active scoped wire name so login does not stay on an unscoped alias.
        $this->reassertSessionCookieWire();
    }

    private function shouldDeferAnonymousFrontendRouteStateCookies(): bool
    {
        $method = \strtoupper(\trim((string)(
            WelineEnv::server('REQUEST_METHOD', '')
            ?: $this->context->get('input.server.REQUEST_METHOD', '')
            ?: 'GET'
        )));
        if (!\in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }

        if ((bool)WelineEnv::get('is_backend', false)) {
            return false;
        }
        $area = \strtolower(\trim((string)WelineEnv::get('area', 'frontend')));
        if ($area !== '' && $area !== 'frontend') {
            return false;
        }

        try {
            if (SessionCookieNameResolver::hasRequestCookie()) {
                return false;
            }
        } catch (\Throwable) {
            // If the session-cookie resolver cannot inspect the request, keep
            // the existing route-state behavior rather than suppressing state.
            return false;
        }

        $cookieHeader = \trim((string)(
            $this->context->get('input.server.HTTP_COOKIE', '')
            ?: WelineEnv::server('HTTP_COOKIE', '')
            ?: WelineEnv::get('server.http_cookie', '')
        ));
        if ($cookieHeader !== '') {
            return false;
        }

        $cookies = $this->context->get('input.cookie', []);
        if (\is_array($cookies)) {
            foreach ($cookies as $value) {
                if ($value !== null && \trim((string)$value) !== '') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * After CookieScope (or Session start) is known, rewrite the Session cookie
     * under the active scoped name. No-op when Session has not started yet.
     */
    private function reassertSessionCookieWire(): void
    {
        if (WelineEnv::get('is_static_file', false)) {
            return;
        }

        try {
            $session = SessionFactory::getInstance()->createSession();
            if (!$session->isStarted() || $session->getId() === '') {
                return;
            }
            $session->reassertCookieWire();
        } catch (\Throwable) {
            // Cookie reassert must never break the response.
        }
    }

    /**
     * Clear residual WELINE_WEBSITE_ID / CODE / URL cookies (bare + website-scoped).
     * Website identity is Host + Url::parser / RequestContext only.
     */
    private function expireStorefrontWebsiteStickyCookies(): void
    {
        $bases = ['WELINE_WEBSITE_ID', 'WELINE_WEBSITE_CODE', 'WELINE_WEBSITE_URL'];
        $candidates = $bases;
        $websiteId = \trim((string)WelineEnv::get('website_id', ''));
        if ($websiteId !== '' && \ctype_digit($websiteId)) {
            foreach ($bases as $base) {
                $candidates[] = $base . '_w' . $websiteId;
            }
        }

        try {
            $bag = \w_env('cookie', []);
            if (\is_array($bag)) {
                foreach (\array_keys($bag) as $key) {
                    $key = (string)$key;
                    foreach ($bases as $base) {
                        if ($key === $base || \preg_match('/^' . \preg_quote($base, '/') . '_w\d+$/', $key) === 1) {
                            $candidates[] = $key;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        $options = ['httponly' => false];
        foreach (\array_values(\array_unique($candidates)) as $name) {
            if (!$this->requestCarriesExactCookieName($name)) {
                continue;
            }
            Cookie::delete($name, $options);
        }
    }

    /**
     * Exact wire-name presence in the inbound cookie bag (no CookieScope qualify).
     */
    private function requestCarriesExactCookieName(string $name): bool
    {
        $name = \trim($name);
        if ($name === '') {
            return false;
        }

        try {
            $bag = \w_env('cookie', []);
            if (\is_array($bag) && \array_key_exists($name, $bag)) {
                return true;
            }
        } catch (\Throwable) {
        }

        $cookies = $this->context->get('input.cookie', []);
        if (\is_array($cookies) && \array_key_exists($name, $cookies)) {
            return true;
        }

        return WelineEnv::hasInboundCookie($name);
    }

    /**
     * Clear residual WELINE_USER_LANG cookies (bare + website-scoped).
     * Language identity is the request path / query only.
     */
    private function expireStorefrontLanguageCookies(): void
    {
        $candidates = ['WELINE_USER_LANG'];
        $websiteId = \trim((string)WelineEnv::get('website_id', ''));
        if ($websiteId !== '' && \ctype_digit($websiteId)) {
            $candidates[] = 'WELINE_USER_LANG_w' . $websiteId;
        }

        try {
            $bag = \w_env('cookie', []);
            if (\is_array($bag)) {
                foreach (\array_keys($bag) as $key) {
                    $key = (string)$key;
                    if ($key === 'WELINE_USER_LANG'
                        || \preg_match('/^WELINE_USER_LANG_w\d+$/', $key) === 1
                    ) {
                        $candidates[] = $key;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $options = ['httponly' => false];
        foreach (\array_values(\array_unique($candidates)) as $name) {
            if (!$this->requestCarriesExactCookieName($name)) {
                continue;
            }
            Cookie::delete($name, $options);
        }
    }

    /**
     * Clear residual WELINE_USER_CURRENCY cookies (bare + website-scoped).
     * Currency identity is the request path / query only.
     */
    private function expireStorefrontCurrencyCookies(): void
    {
        $candidates = ['WELINE_USER_CURRENCY'];
        $websiteId = \trim((string)WelineEnv::get('website_id', ''));
        if ($websiteId !== '' && \ctype_digit($websiteId)) {
            $candidates[] = 'WELINE_USER_CURRENCY_w' . $websiteId;
        }

        try {
            $bag = \w_env('cookie', []);
            if (\is_array($bag)) {
                foreach (\array_keys($bag) as $key) {
                    $key = (string)$key;
                    if ($key === 'WELINE_USER_CURRENCY'
                        || \preg_match('/^WELINE_USER_CURRENCY_w\d+$/', $key) === 1
                    ) {
                        $candidates[] = $key;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $options = ['httponly' => false];
        foreach (\array_values(\array_unique($candidates)) as $name) {
            if (!$this->requestCarriesExactCookieName($name)) {
                continue;
            }
            Cookie::delete($name, $options);
        }
    }

    private function shouldSuppressResponseCookiesForCurrentRequest(): bool
    {
        if (\Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress::isArmed()
            || InternalHomepagePrime::isCurrentRequest()
        ) {
            return true;
        }
        if (InternalHomepagePrime::hasServerOnlyMarker() && \function_exists('w_log_warning')) {
            \w_log_warning('[InternalHomepagePrime] cookie suppression predicate rejected: ' . \json_encode(
                InternalHomepagePrime::diagnostics(),
                \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            ));
        }

        $path = $this->normalizeRequestPath($this->getCurrentRequestUri());
        $cookieConfig = Env::getInstance()->getConfig('cookie', []);
        if (!\is_array($cookieConfig)) {
            $cookieConfig = [];
        }

        $moduleCookieConfig = $this->getModuleConfigForRequestPath($path, 'cookie');
        if ($moduleCookieConfig !== []) {
            $cookieConfig = \array_replace_recursive($cookieConfig, $moduleCookieConfig);
        }

        $suppressedPaths = $cookieConfig['suppress_response_paths'] ?? [];
        if (\is_string($suppressedPaths)) {
            $suppressedPaths = \array_filter(\array_map('trim', \explode(',', $suppressedPaths)));
        }
        if (!\is_array($suppressedPaths) || $suppressedPaths === []) {
            return false;
        }

        foreach ($suppressedPaths as $suppressedPath) {
            if (!\is_string($suppressedPath) || $suppressedPath === '') {
                continue;
            }

            $suppressedPath = $this->normalizeRequestPath($suppressedPath);
            if (\str_ends_with($suppressedPath, '/*')) {
                $prefix = \rtrim(\substr($suppressedPath, 0, -2), '/');
                if ($prefix === '' || $path === $prefix || \str_starts_with($path, $prefix . '/')) {
                    return true;
                }
                continue;
            }

            if ($path === $suppressedPath) {
                return true;
            }
        }

        return false;
    }

    private function invalidateCurrentRequestUriCache(): void
    {
        $request = $this->resolveRequest();
        if ($request !== null) {
            // SERVER values are read straight from the request Context now, so
            // there is no per-call snapshot to force-refresh here.
            Request::clearStaticUrlPathCache();
        }
        if ($request !== null && \method_exists($request, 'invalidateUriCache')) {
            $request->invalidateUriCache();
        }
    }

    private function resolveEventManager(): EventsManager
    {
        return ObjectManager::getInstance(EventsManager::class);
    }

    private function resolveRequest(): ?Request
    {
        $resolvedClass = ObjectManager::parserClass(Request::class);
        $resolvedInstance = ObjectManager::_getInstance($resolvedClass);
        if ($resolvedInstance instanceof Request) {
            return $resolvedInstance;
        }

        $requestInstance = ObjectManager::_getInstance(Request::class);
        return $requestInstance instanceof Request ? $requestInstance : null;
    }

    private function getCurrentRequestUri(): string
    {
        return (string)WelineEnv::get('request.uri', Context::current()->get('input.uri', '/'));
    }

    private function normalizeRequestPath(string $uri): string
    {
        $path = \parse_url($uri, \PHP_URL_PATH);
        if (!\is_string($path) || $path === '') {
            $path = $uri === '' ? '/' : $uri;
        }

        if (!\str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        return \rtrim($path, '/') ?: '/';
    }

    private function getContextServerValue(string $key, mixed $default = null): mixed
    {
        return Context::current()->get('input.server.' . $key, $default);
    }

    private static function syncCurrentContextFromGlobals(): void
    {
        if (!Context::hasCurrent()) {
            return;
        }

        $context = Context::current();
        WelineEnv::getInstance()->initFromSnapshot(
            \is_array($context->get('input.query')) ? $context->get('input.query') : [],
            \is_array($context->get('input.post')) ? $context->get('input.post') : [],
            \is_array($context->get('input.cookie')) ? $context->get('input.cookie') : [],
            \is_array($context->get('input.files')) ? $context->get('input.files') : [],
            \is_array($context->get('input.server')) ? $context->get('input.server') : [],
        );
    }

    private static function absorbResponseObject(Response $response): string
    {
        $requestResponse = ObjectManager::getInstance(Response::class);
        $requestResponse->setHttpResponseCode($response->getStatusCode());
        $requestHeaderCollector = $requestResponse->getHeaderCollectorInstance();

        foreach ($response->getHeaders() as $name => $value) {
            if (\is_array($value)) {
                $replace = true;
                foreach ($value as $headerValue) {
                    $requestHeaderCollector->setHeader($name, (string)$headerValue, $replace);
                    $replace = false;
                }
            } else {
                $requestHeaderCollector->setHeader($name, (string)$value);
            }
        }

        foreach ($response->getCookies() as $cookie) {
            $requestResponse->setCookie(
                (string)$cookie['name'],
                (string)$cookie['value'],
                (int)($cookie['expire'] ?? 0),
                (string)($cookie['path'] ?? '/'),
                (string)($cookie['domain'] ?? ''),
                (bool)($cookie['secure'] ?? false),
                (bool)($cookie['httpOnly'] ?? true),
                (string)($cookie['sameSite'] ?? 'Lax')
            );
        }

        return $response->getBody();
    }

}
