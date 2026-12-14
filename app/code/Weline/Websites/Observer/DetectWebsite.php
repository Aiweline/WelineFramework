<?php

namespace Weline\Websites\Observer;

use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\NamespaceScopedCachePoolInterface;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\StorefrontNavigationScope;
use Weline\Framework\Runtime\StorefrontScopeInstallerInterface;
use Weline\Framework\Runtime\StorefrontWebsiteContext;
use Weline\Framework\Runtime\StorefrontWebsiteContextResolverInterface;
use Weline\Framework\Runtime\StorefrontWebsiteCodeResolverInterface;
use Weline\Server\Api\Domain\LocalDomainPolicy;
use Weline\Websites\Data\WebsiteData;
use Weline\Websites\Model\Website;
use Weline\Websites\Model\WebsiteDomain;
use Weline\Websites\Service\Exception\ScopeResolutionException;
use Weline\Websites\Service\ProjectHostSiteMount;
use Weline\Websites\Service\ScopeResolver;
use Weline\Websites\Service\Value\CanonicalStorefrontUrl;

class DetectWebsite implements
    ObserverInterface,
    StorefrontWebsiteCodeResolverInterface,
    StorefrontWebsiteContextResolverInterface,
    StorefrontScopeInstallerInterface
{
    private const CACHE_TTL = 300;
    private const REQUEST_CACHE_PREFIX = 'websites.detect.';
    private const CACHE_KEY_WEBSITE_ROWS = 'websites.detect.website_rows.v1';
    private const CACHE_KEY_WEBSITE_DOMAINS = 'websites.detect.website_domains.v1';
    private const CACHE_KEY_EXPANDED_SITES = 'websites.detect.expanded_sites.v1';
    private const CACHE_KEY_MATCHED_SITE_PREFIX = 'websites.detect.matched_site.';
    private const PROCESS_VALUE_CACHE_MAX_ENTRIES = 256;
    private const MATCH_META_KEY = '__weline_website_match';

    private ?CachePoolInterface $cache = null;

    /**
     * Process-local website cache for WLS/shared observers.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private static array $processArrayCache = [];

    /**
     * @var array<string, int>
     */
    private static array $processArrayCacheExpiresAt = [];

    /**
     * Process-local scalar/mixed cache for request match results.
     *
     * @var array<string, mixed>
     */
    private static array $processValueCache = [];

    /**
     * @var array<string, int>
     */
    private static array $processValueCacheExpiresAt = [];

    private static string $processCacheVersion = '';

    public function execute(Event &$event): void
    {
        /** @var Website $websiteModel */
        $websiteModel = w_obj(Website::class);

        if ($event->getData('get_sites')) {
            $event->setData('sites', $this->getExpandedSites($websiteModel));
            return;
        }

        $requestUrl = (string)($event->getData('url') ?? '');
        if ($requestUrl === '') {
            return;
        }

        try {
            $matchedSite = $this->resolveMatchedSite($requestUrl, $websiteModel);
        } catch (ScopeResolutionException $exception) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter($exception->httpStatus, $exception->getMessage());
        }
        // noRouter() is never-returning; keep analyzer happy if catch is rewritten.
        if ($matchedSite === null) {
            $banUnmatchedDomain = Env::module_env('Weline_Websites', 'ban_unmatched_domain') ?? false;
            if ($banUnmatchedDomain) {
                $response = ObjectManager::getInstance(\Weline\Framework\Http\Response::class);
                $response->noRouter(404, 'Website Not Found');
            }
            return;
        }

        /** @var Website $site */
        $site = $websiteModel->reset();
        $site->setData($matchedSite);
        $this->processSite($event, $site);
    }

    public static function clearProcessCache(): void
    {
        self::$processArrayCache = [];
        self::$processArrayCacheExpiresAt = [];
        self::$processValueCache = [];
        self::$processValueCacheExpiresAt = [];
        self::$processCacheVersion = '';
        // 检测结果全部由这两份目录快照推导而来：只清检测缓存、不清目录快照，
        // 就会用陈旧的站点/域名行重新推导出一份看似全新的检测缓存。
        Website::clearCatalogRowsCache();
        WebsiteDomain::clearCatalogRowsCache();
    }

    public function resolveWebsiteCode(string $fullUri): ?string
    {
        return $this->resolveWebsiteContext($fullUri)?->code;
    }

    public function resolveWebsiteContext(string $fullUri): ?StorefrontWebsiteContext
    {
        /** @var Website $websiteModel */
        $websiteModel = w_obj(Website::class);
        try {
            $matchedSite = $this->resolveMatchedSite($fullUri, $websiteModel);
        } catch (ScopeResolutionException $exception) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter($exception->httpStatus, $exception->getMessage());
        }
        if ($matchedSite === null) {
            return null;
        }

        return $this->websiteContextFromData($matchedSite);
    }

    public function installNavigationScope(string $fullUri): StorefrontNavigationScope
    {
        /** @var Website $websiteModel */
        $websiteModel = w_obj(Website::class);
        try {
            $matchedSite = $this->resolveMatchedSite($fullUri, $websiteModel);
        } catch (ScopeResolutionException $exception) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter($exception->httpStatus, $exception->getMessage());
        }
        if ($matchedSite === null) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter(404, (string)__('当前请求没有匹配到可用网站'));
        }

        /** @var Website $site */
        $site = $websiteModel->reset();
        $site->setData($matchedSite);
        $event = new Event(['data' => new DataObject(['url' => $fullUri])]);
        $this->processSite($event, $site);

        $identity = RequestContext::scopeIdentity();
        if (!$identity instanceof ScopeIdentity) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter(503, (string)__('网站请求未能安装完整商城范围'));
        }

        $routePath = RequestContext::getStorefrontRoutePath();
        if ($routePath === null) {
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter(503, (string)__('网站请求未能产生规范路由剩余路径'));
        }

        return new StorefrontNavigationScope($identity, $routePath);
    }

    public function processSite(Event &$event, Website $site): void
    {
        try {
            $data = $event->getData();
            if (!$data instanceof DataObject) {
                throw new ScopeResolutionException(
                    'website_event_payload_invalid',
                    (string)__('站点解析事件载荷无效'),
                    500,
                );
            }

            $website = $this->websiteContextFromModel($site);
            $data->setData('website_url', $website->url);
            $data->setData('website_id', $website->websiteId);
            $data->setData('code', $website->code);
            $data->setData('default_currency', $website->defaultCurrency);
            $data->setData('default_language', $website->defaultLanguage);
            $data->setData('default_timezone', $website->defaultTimezone);

            $requestUrl = (string)($event->getData('url') ?? '');
            if ($requestUrl === '') {
                throw new ScopeResolutionException(
                    'trusted_request_url_missing',
                    (string)__('缺少可信请求 URL，已拒绝解析商城范围'),
                    400,
                );
            }
            // Same peel as resolveMatchedSite: origin may still carry /~preview/{token}/…
            // while website.url is /~site/{code}. Conflict check must use routing URL.
            $requestUrl = Url::applyVisitorUriNormalizeToUrl($requestUrl);

            $identity = RequestContext::scopeIdentity();
            if ($identity instanceof ScopeIdentity) {
                if ($identity->scopeKind !== ScopeIdentity::KIND_CHANNEL
                    || $identity->websiteId !== $website->websiteId
                    || !\hash_equals((string)$identity->websiteCode, $website->code)) {
                    throw new ScopeResolutionException(
                        'scope_identity_conflict',
                        (string)__('当前请求的商城范围已冻结，站点身份冲突'),
                        409,
                    );
                }
            } else {
                RequestContext::setWelineWebsiteId($website->websiteId);
                RequestContext::setWelineWebsiteCode($website->code);
                ScopeContext::setWebsiteCode($website->code);
                $params = $this->explicitScopeAssertions($requestUrl);
                $scopeTarget = $this->scopeRequestTargetWithoutLocalization($requestUrl, $website->url);
                /** @var ScopeResolver $scopeResolver */
                $scopeResolver = ObjectManager::getInstance(ScopeResolver::class);
                $navigationScope = $scopeResolver->resolve(
                    $website->websiteId,
                    $website->code,
                    $scopeTarget['url'],
                    $params,
                    $scopeTarget['route_path'],
                );
                $identity = $navigationScope->identity;
                // 发布完整范围挂载前缀（网站 + 店铺 + 渠道路径的组合）：
                // 请求路径 = [挂载前缀][本地化前缀][routePath]。default 店铺/渠道通常不写，
                // 但可写，App 的本地化前缀门禁必须先剥掉整个挂载前缀再判定。
                try {
                    $requestPath = CanonicalStorefrontUrl::fromRequestUrl($requestUrl)->path;
                    $finalRoutePath = CanonicalStorefrontUrl::canonicalPath((string)$navigationScope->routePath);
                    $suffixLength = ($finalRoutePath === '/' ? 0 : \strlen($finalRoutePath))
                        + \strlen((string)($scopeTarget['localization_path'] ?? ''));
                    $prefixLength = \strlen($requestPath) - $suffixLength;
                    RequestContext::set(
                        'route.scope_path_prefix',
                        $prefixLength > 0 ? \rtrim(\substr($requestPath, 0, $prefixLength), '/') : ''
                    );
                } catch (\Throwable) {
                    // 前缀推导失败只影响门禁精度，不阻断范围解析。
                }
            }

            RequestContext::setWelineWebsiteUrl($website->url);
            RequestContext::setWelineTimezone($website->defaultTimezone);
            $scopeMeta = RequestContext::scopeMetadata();
            if ($scopeMeta === null || !$identity->equals(RequestContext::scopeIdentity() ?? ScopeIdentity::global())) {
                throw new ScopeResolutionException(
                    'scope_metadata_inconsistent',
                    (string)__('商城范围元数据与已冻结上下文不一致'),
                    500,
                );
            }
            $data->setData('scope_meta', $scopeMeta);
            $data->setData('scope_route_path', RequestContext::getStorefrontRoutePath());

            WebsiteData::setWebsite($site);
        } catch (ScopeResolutionException $scopeError) {
            if (\function_exists('w_log_error')) {
                \w_log_error('Scope 三段解析拒绝请求', [
                    'reason' => $scopeError->reason,
                    'http_status' => $scopeError->httpStatus,
                ], 'websites');
            }
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter($scopeError->httpStatus, $scopeError->getMessage());
        } catch (\Throwable $scopeError) {
            if (\function_exists('w_log_error')) {
                \w_log_error('Scope 三段解析发生内部错误', [
                    'exception' => $scopeError::class,
                    'message' => $scopeError->getMessage(),
                ], 'websites');
            }
            ObjectManager::getInstance(\Weline\Framework\Http\Response::class)
                ->noRouter(500, (string)__('站点范围解析失败'));
        }
    }

    /** @return array<string, mixed> */
    private function explicitScopeAssertions(string $requestUrl): array
    {
        try {
            $query = (string)(\parse_url($requestUrl, PHP_URL_QUERY) ?? '');
        } catch (\ValueError $exception) {
            throw new ScopeResolutionException(
                'trusted_request_url_invalid',
                (string)__('可信请求 URL 无效'),
                400,
                $exception,
            );
        }
        if ($query === '') {
            return [];
        }

        $parsed = [];
        \parse_str($query, $parsed);
        $assertions = [];
        foreach ([ScopeResolver::PARAM_STORE, ScopeResolver::PARAM_CHANNEL] as $parameter) {
            if (\array_key_exists($parameter, $parsed)) {
                $assertions[$parameter] = $parsed[$parameter];
            }
        }

        return $assertions;
    }

    /** @return array{url: string, route_path: string} */
    private function scopeRequestTargetWithoutLocalization(string $requestUrl, string $websiteUrl): array
    {
        try {
            $request = CanonicalStorefrontUrl::fromRequestUrl($requestUrl);
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'trusted_request_url_invalid',
                (string)__('可信请求 URL 无效'),
                400,
                $exception,
            );
        }
        try {
            $website = CanonicalStorefrontUrl::fromStoreUrl($websiteUrl);
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'website_url_invalid',
                (string)__('网站入口 URL 配置无效'),
                503,
                $exception,
            );
        }
        if (!$website->sameOrigin($request) || !$website->matchesRequestPath($request)) {
            throw new ScopeResolutionException(
                'website_request_conflict',
                (string)__('请求 URL 与已命中的网站入口不一致'),
                409,
            );
        }

        $relativePath = $website->path === '/'
            ? \ltrim($request->path, '/')
            : \ltrim((string)\substr($request->path, \strlen($website->path)), '/');
        // 发布挂载前缀：App 的本地化前缀门禁必须先剥掉它再判定，
        // 否则 /shop/ABC/... 这类子路径安装既失去防护、挂载段还会被误判为前缀。
        RequestContext::set(
            'route.website_path_prefix',
            $website->path === '/' ? '' : \rtrim($website->path, '/')
        );
        $segments = $relativePath === '' ? [] : \explode('/', $relativePath);
        $localization = State::resolveLocalizationFromPathSegments($segments);
        $remaining = \is_array($localization['remaining'] ?? null)
            ? $localization['remaining']
            : $segments;
        $consumedPrefixSegments = \array_slice(
            $segments,
            0,
            (int)($localization['area_offset'] ?? 0) + (int)($localization['consumed'] ?? 0)
        );
        $consumedPrefix = $consumedPrefixSegments === []
            ? ''
            : '/' . \implode('/', $consumedPrefixSegments);

        $scopePath = $website->path === '/' ? '' : $website->path;
        if ($remaining !== []) {
            $scopePath .= '/' . \implode('/', $remaining);
        }
        $scopePath = CanonicalStorefrontUrl::canonicalPath($scopePath === '' ? '/' : $scopePath);
        $query = (string)(\parse_url($requestUrl, PHP_URL_QUERY) ?? '');

        $routePath = $remaining === [] ? '/' : '/' . \implode('/', $remaining);

        return [
            'url' => $request->originString()
                . ($scopePath === '/' ? '' : $scopePath)
                . ($query === '' ? '' : '?' . $query),
            'route_path' => CanonicalStorefrontUrl::canonicalPath($routePath),
            // 本地化前缀原文（区域码偏移 + 货币/语言消耗段），供上层推导完整挂载前缀。
            'localization_path' => $consumedPrefix === '' ? '' : $consumedPrefix,
        ];
    }

    private function websiteContextFromModel(Website $site): StorefrontWebsiteContext
    {
        if (!$site->hasData(Website::schema_fields_ID)) {
            throw new ScopeResolutionException(
                'website_id_missing',
                (string)__('站点记录缺少 website_id（0 仅在显式存在时合法）'),
                503,
            );
        }

        $data = $site->getData();
        if (!\is_array($data)) {
            $data = [];
        }
        $data[Website::schema_fields_URL] = (string)($site->getData(Website::schema_fields_URL) ?: $site->getUrl());
        $data[Website::schema_fields_DEFAULT_CURRENCY] = (string)$site->getDefaultCurrency();
        $data[Website::schema_fields_DEFAULT_LANGUAGE] = (string)$site->getDefaultLanguage();
        $data[Website::schema_fields_DEFAULT_TIMEZONE] = (string)$site->getDefaultTimezone();

        return $this->websiteContextFromData($data);
    }

    /** @param array<string, mixed> $data */
    private function websiteContextFromData(array $data): StorefrontWebsiteContext
    {
        if (!\array_key_exists(Website::schema_fields_ID, $data)) {
            throw new ScopeResolutionException(
                'website_id_missing',
                (string)__('站点记录缺少 website_id（0 仅在显式存在时合法）'),
                503,
            );
        }
        $rawWebsiteId = $data[Website::schema_fields_ID];
        if (!\is_int($rawWebsiteId)
            && !(\is_string($rawWebsiteId) && \preg_match('/^(?:0|[1-9][0-9]*)$/D', $rawWebsiteId) === 1)) {
            throw new ScopeResolutionException(
                'website_id_invalid',
                (string)__('站点 website_id 必须是规范非负整数'),
                503,
            );
        }

        try {
            return new StorefrontWebsiteContext(
                (int)$rawWebsiteId,
                \trim((string)($data[Website::schema_fields_CODE] ?? '')),
                \trim((string)($data[Website::schema_fields_NAME] ?? '')),
                \trim((string)($data[Website::schema_fields_URL] ?? '')),
                \trim((string)($data[Website::schema_fields_DEFAULT_CURRENCY] ?? '')),
                \trim((string)($data[Website::schema_fields_DEFAULT_LANGUAGE] ?? '')),
                \trim((string)($data[Website::schema_fields_DEFAULT_TIMEZONE] ?? '')),
            );
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'website_context_invalid',
                (string)__('站点请求上下文不完整或不规范'),
                503,
                $exception,
            );
        }
    }

    /**
     * Whether the given port fragment (":21520" or "") is this worker's internal
     * listen socket. WLS does not export WLS_PORT into worker environments, so
     * fall back to SERVER_PORT — in the worker runtime both describe the same H1
     * upstream socket, never the public edge port.
     */
    private function isWorkerListenPort(string $requestPort): bool
    {
        $port = trim($requestPort, ':');
        if ($port === '' || !ctype_digit($port) || $port === '80' || $port === '443') {
            return false;
        }
        $candidates = array_filter([
            (string)(getenv('WLS_PORT') ?: ''),
            (string)($_SERVER['WLS_PORT'] ?? ''),
            (string)(w_env('server.server_port', '') ?: ($_SERVER['SERVER_PORT'] ?? '')),
        ]);
        // WLS worker H1 upstream sockets: even when the environment carries no
        // listen-port hint (CLI hydration, warmup fibers, stale fiber context),
        // the 21500-21699 worker listen band is never a public storefront port.
        // A public site on such a port would be unreachable by design in WLS
        // production topologies (dispatcher forwards to these sockets internally).
        if (((int)$port >= 21500 && (int)$port <= 21699)
            || ((int)$port >= 9000 && (int)$port <= 9999)) {
            return true;
        }

        return in_array($port, $candidates, true);
    }

    private function isLoopbackHost(string $host): bool
    {
        $host = \strtolower(\trim($host));
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
    }

    private function isHostMatch(string $host1, string $host2): bool
    {
        if ($host1 === $host2) {
            return true;
        }

        $host1WithoutWww = preg_replace('/^www\./', '', $host1);
        $host2WithoutWww = preg_replace('/^www\./', '', $host2);

        return $host1WithoutWww === $host2WithoutWww;
    }

    private function isReservedProjectHost(string $host): bool
    {
        $host = \strtolower(\trim($host));
        return \class_exists(LocalDomainPolicy::class)
            && LocalDomainPolicy::isStandardProjectHost($host);
    }

    private function isReservedProjectHostAlias(string $host): bool
    {
        $host = \strtolower(\trim($host));
        return \str_starts_with($host, 'www.')
            && $this->isReservedProjectHost((string)\substr($host, 4));
    }

    /**
     * @param array<int, array<string, mixed>> $expanded
     * @param array<string, bool> $seen
     * @param array<string, mixed> $site
     */
    private function addExpandedSiteUrls(array &$expanded, array &$seen, array $site, string $baseUrl): void
    {
        if ($baseUrl === '') {
            return;
        }

        $parsed = \parse_url($baseUrl);
        if (!\is_array($parsed)) {
            return;
        }

        $scheme = (($parsed['scheme'] ?? '') === 'http') ? 'http' : 'https';
        $host = \strtolower(\trim((string)($parsed['host'] ?? '')));
        if ($host === '') {
            return;
        }
        $path = (string)($parsed['path'] ?? '');
        // Reserved project Hosts publish their bare binding too. Without it the
        // parser site map has no entry for the host, Url::parser's longest-prefix
        // match misses, and applyParsedUrl() ran its fallback branch on every
        // request only to resolve "default" anyway.
        //
        // Port matters: the bare host is published under the request's own port
        // so the map key matches what the Worker actually parses.
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';

        $hosts = [$host];
        if (!\filter_var($host, FILTER_VALIDATE_IP) && \str_contains($host, '.')) {
            $hosts[] = \str_starts_with($host, 'www.') ? (string)\substr($host, 4) : 'www.' . $host;
        }

        foreach (\array_unique($hosts) as $candidateHost) {
            $url = $scheme . '://' . $candidateHost . $port . $path;
            if (isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $row = $site;
            $row['url'] = $url;
            $expanded[] = $row;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSiteByWebsiteUrl(string $requestUrl, Website $websiteModel): ?array
    {
        $sites = $this->getWebsiteRows($websiteModel);
        if ($sites === []) {
            return null;
        }

        $matchedSite = null;
        $bestHostExact = false;
        $maxLength = -1;
        $ambiguous = false;
        $parsedRequestUrl = \parse_url($requestUrl);
        $requestScheme = (($parsedRequestUrl['scheme'] ?? '') === 'http') ? 'http' : 'https';
        $requestHost = \strtolower(\trim((string)($parsedRequestUrl['host'] ?? '')));
        if ($this->isReservedProjectHost($requestHost)) {
            return null;
        }
        $requestPort = isset($parsedRequestUrl['port']) ? ':' . $parsedRequestUrl['port'] : '';
        $requestPath = Url::parse_url($requestUrl, 'path') ?: '/';
        $requestPath = '/' . \trim((string)$requestPath, '/');
        if ($requestPath === '//') {
            $requestPath = '/';
        }
        $requestPath = $this->canonicalRequestPath($requestPath);

        foreach ($sites as $siteData) {
            $siteUrl = (string)($siteData['url'] ?? '');
            if ($siteUrl === '') {
                continue;
            }

            $parsedSiteUrl = \parse_url($siteUrl);
            if (!\is_array($parsedSiteUrl)) {
                continue;
            }

            $siteHost = \strtolower(\trim((string)($parsedSiteUrl['host'] ?? '')));
            if ($siteHost === '' || !$this->isHostMatch($requestHost, $siteHost)) {
                continue;
            }

            $sitePath = '/' . \trim((string)($parsedSiteUrl['path'] ?? ''), '/');
            if ($sitePath === '//') {
                $sitePath = '/';
            }
            $sitePath = $this->canonicalConfiguredPath($sitePath);
            if (!CanonicalStorefrontUrl::matchesPathSegmentBoundary($sitePath, $requestPath)) {
                continue;
            }

            $length = \strlen($sitePath);
            $hostExact = $requestHost === $siteHost;
            $isBetter = ($hostExact && !$bestHostExact)
                || ($hostExact === $bestHostExact && $length > $maxLength);
            if ($isBetter) {
                $maxLength = $length;
                $bestHostExact = $hostExact;
                $ambiguous = false;
                $matchedSite = $siteData;
                // Canonical-first: the configured row URL that the request matched
                // IS the public base — keep it verbatim. Request-aware rewrite is
                // only valid for hosts that legitimately differ from the configured
                // host (www↔bare normalization is handled by matching, not rewrite):
                // internal H1 upstream hits arrive on plain http with a worker
                // listen port or no port, and rewriting with that origin poisons
                // WebsiteData's cross-worker shared snapshot — canonical/sitemap/
                // robots renders then leak wrong scheme/port into FPC leaves.
                $configuredHost = \strtolower((string)(\parse_url((string)($siteData['url'] ?? ''), PHP_URL_HOST) ?: ''));
                $rewriteAllowed = !$this->isWorkerListenPort($requestPort)
                    && ($configuredHost === '' || $this->isLoopbackHost($configuredHost));
                if ($rewriteAllowed) {
                    $matchedSite['url'] = $requestScheme . '://' . $requestHost . $requestPort . ($sitePath === '/' ? '' : $sitePath);
                }
                continue;
            }

            if ($matchedSite !== null
                && $hostExact === $bestHostExact
                && $length === $maxLength
                && !$this->sameWebsiteRecord($matchedSite, $siteData)) {
                $ambiguous = true;
            }
        }

        if ($ambiguous) {
            throw $this->ambiguousWebsiteRoute();
        }
        if ($matchedSite !== null) {
            $matchedSite[self::MATCH_META_KEY] = [
                'host_exact' => $bestHostExact,
                'path' => (string)(\parse_url((string)$matchedSite['url'], PHP_URL_PATH) ?: '/'),
            ];
        }
        return $matchedSite;
    }

    /**
     * @param array<int, array<string, mixed>> $sites
     * @return array<int, array<string, mixed>>
     */
    private function expandSitesWithDomains(array $sites): array
    {
        $expanded = [];
        $seen = [];
        $domainsByWebsite = [];

        foreach ($this->getWebsiteDomainRows() as $domainRow) {
            $websiteId = $this->canonicalWebsiteIdFromRow(
                $domainRow,
                WebsiteDomain::schema_fields_WEBSITE_ID,
                'WebsiteDomain',
            );
            if ($websiteId >= Website::ID_DEFAULT) {
                $domainsByWebsite[$websiteId][] = $domainRow;
            }
        }

        $projectHosts = $this->collectStandardProjectHosts($domainsByWebsite);

        foreach ($sites as $site) {
            $siteUrl = (string)($site['url'] ?? '');
            $this->addExpandedSiteUrls($expanded, $seen, $site, $siteUrl);

            $websiteId = (int)($site['website_id'] ?? 0);
            $domains = $domainsByWebsite[$websiteId] ?? [];
            $parsedSiteUrl = \parse_url($siteUrl);
            $scheme = (($parsedSiteUrl['scheme'] ?? '') === 'http') ? 'http' : 'https';
            $port = isset($parsedSiteUrl['port']) ? ':' . $parsedSiteUrl['port'] : '';

            foreach ($domains as $domainRow) {
                $domain = \trim((string)($domainRow[WebsiteDomain::schema_fields_DOMAIN] ?? ''));
                if ($domain === '') {
                    continue;
                }
                $subPath = \trim((string)($domainRow[WebsiteDomain::schema_fields_SUB_PATH] ?? ''), '/');
                // Reserved project Host bare bindings are published too: without a
                // bare-host entry Url::parser's longest-prefix match can never
                // resolve the host, so every request fell through the
                // applyParsedUrl() fallback branch just to land on "default".
                // Publishing the binding lets the match happen inline.
                //
                // Synthetic /~site/{code} owns that prefix on the project Host —
                // never publish a colliding WebsiteDomain sub_path into the parser.
                if ($this->isReservedProjectHost($domain)
                    && ProjectHostSiteMount::conflictsWithDomainSubPath('/' . $subPath)
                ) {
                    continue;
                }

                // Reserved project Hosts are served on the public origin (no port);
                // the site row's own :port belongs to its configured storefront URL
                // and would never match a real request.
                $domainPort = $this->isReservedProjectHost($domain) ? '' : $port;
                $baseUrl = $scheme . '://' . $domain . $domainPort;
                if ($subPath !== '') {
                    $baseUrl .= '/' . $subPath;
                }

                $this->addExpandedSiteUrls($expanded, $seen, $site, $baseUrl);
            }

            // Virtual project-Host mounts (no WebsiteDomain row).
            $code = \strtolower(\trim((string)($site[Website::schema_fields_CODE] ?? '')));
            $mount = ProjectHostSiteMount::mountPathForCode($code);
            if ($mount !== '' && $projectHosts !== []) {
                foreach ($projectHosts as $projectHost) {
                    $this->addExpandedSiteUrls(
                        $expanded,
                        $seen,
                        $site,
                        'https://' . $projectHost . $mount,
                    );
                }
            }
        }

        return $expanded;
    }

    /**
     * @param array<int, list<array<string, mixed>>> $domainsByWebsite
     * @return list<string>
     */
    private function collectStandardProjectHosts(array $domainsByWebsite): array
    {
        $hosts = [];
        try {
            if (\class_exists(\Weline\Server\Service\MasterProcess::class)) {
                $hash = \Weline\Server\Service\MasterProcess::getProjectIdentityHash();
                $short = \strtolower(\preg_replace('/[^a-f0-9]/i', '', (string)$hash) ?? '');
                if (\strlen($short) >= 8) {
                    $built = LocalDomainPolicy::buildProjectHost(\substr($short, 0, 8));
                    $built = LocalDomainPolicy::normalizeDomain($built);
                    if ($built !== '' && $this->isReservedProjectHost($built)) {
                        $hosts[$built] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        foreach ($domainsByWebsite as $domainRows) {
            foreach ($domainRows as $domainRow) {
                $domain = LocalDomainPolicy::normalizeDomain(
                    (string)($domainRow[WebsiteDomain::schema_fields_DOMAIN] ?? '')
                );
                if ($domain !== '' && $this->isReservedProjectHost($domain)) {
                    $hosts[$domain] = true;
                }
            }
        }

        return \array_keys($hosts);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSiteByWebsiteDomain(string $requestUrl, string $currentHost, Website $websiteModel): ?array
    {
        $domainRows = $this->getWebsiteDomainRows();
        if ($domainRows === []) {
            return null;
        }

        $websiteRowsById = $this->getWebsiteRowsById($websiteModel);
        if ($websiteRowsById === []) {
            return null;
        }

        $parsedRequestUrl = \parse_url($requestUrl);
        $requestScheme = (($parsedRequestUrl['scheme'] ?? '') === 'http') ? 'http' : 'https';
        $requestPort = isset($parsedRequestUrl['port']) ? ':' . $parsedRequestUrl['port'] : '';
        $path = Url::parse_url($requestUrl, 'path') ?: '';
        $path = '/' . \trim((string)$path, '/');
        if ($path === '') {
            $path = '/';
        }
        $path = $this->canonicalRequestPath($path);

        $hostNorm = \strtolower(\trim($currentHost));
        $candidates = [];

        foreach ($domainRows as $domainRow) {
            $domain = \strtolower(\trim((string)($domainRow[WebsiteDomain::schema_fields_DOMAIN] ?? '')));
            if ($domain === '' || !$this->isHostMatch($hostNorm, $domain)) {
                continue;
            }
            // On the reserved project Host, only non-empty sub_path bindings may
            // claim a request; empty sub_path stays with findDefaultSiteForProjectHost.
            $subPathProbe = \trim((string)($domainRow[WebsiteDomain::schema_fields_SUB_PATH] ?? ''));
            if ($this->isReservedProjectHost($hostNorm) && ($subPathProbe === '' || $subPathProbe === '/')) {
                continue;
            }

            $subPath = $subPathProbe;
            if ($subPath !== '' && !\str_starts_with($subPath, '/')) {
                $subPath = '/' . $subPath;
            }
            // /~site is reserved for ProjectHostSiteMount on the project Host.
            if ($this->isReservedProjectHost($hostNorm)
                && ProjectHostSiteMount::conflictsWithDomainSubPath($subPath)
            ) {
                continue;
            }
            $configuredPath = $this->canonicalConfiguredPath($subPath === '' ? '/' : $subPath);
            if (!CanonicalStorefrontUrl::matchesPathSegmentBoundary($configuredPath, $path)) {
                continue;
            }

            $candidates[] = [
                'sub_path' => $configuredPath,
                'website_id' => $this->canonicalWebsiteIdFromRow(
                    $domainRow,
                    WebsiteDomain::schema_fields_WEBSITE_ID,
                    'WebsiteDomain',
                ),
                'host_exact' => $hostNorm === $domain,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $left, array $right): int {
            if (($left['host_exact'] ?? false) !== ($right['host_exact'] ?? false)) {
                return ($right['host_exact'] ?? false) <=> ($left['host_exact'] ?? false);
            }

            return \strlen((string)($right['sub_path'] ?? '')) <=> \strlen((string)($left['sub_path'] ?? ''));
        });

        $chosen = $candidates[0];
        foreach (\array_slice($candidates, 1) as $candidate) {
            if (($candidate['host_exact'] ?? false) !== ($chosen['host_exact'] ?? false)
                || \strlen((string)($candidate['sub_path'] ?? ''))
                    !== \strlen((string)($chosen['sub_path'] ?? ''))) {
                break;
            }
            if ((int)($candidate['website_id'] ?? -1) !== (int)($chosen['website_id'] ?? -1)) {
                throw $this->ambiguousWebsiteRoute();
            }
        }
        $websiteId = (int)($chosen['website_id'] ?? 0);
        if ($websiteId < Website::ID_DEFAULT || !isset($websiteRowsById[$websiteId])) {
            return null;
        }

        $matchedSubPath = (string)($chosen['sub_path'] ?? '');
        $data = $websiteRowsById[$websiteId];
        // The configured website row URL is the canonical public base for every
        // host it owns. The request wire origin is NOT authoritative: internal
        // H1 upstream hits (nginx/dispatcher → 127.0.0.1:WLS_PORT) arrive with
        // plain http and either a listen port or no port at all; baking that
        // into the matched row poisons WebsiteData's cross-worker shared
        // snapshot, and canonical/sitemap/robots renders leak wrong scheme/port
        // into FPC leaves served to crawlers. Fall back to the request origin
        // only when the row carries no usable configured URL.
        $configuredUrl = rtrim(trim((string)($data['url'] ?? '')), '/');
        $configuredParts = $configuredUrl !== '' ? \parse_url($configuredUrl) : [];
        $configuredHost = \is_array($configuredParts) ? \strtolower((string)($configuredParts['host'] ?? '')) : '';
        $configuredPathPart = \is_array($configuredParts) ? trim((string)($configuredParts['path'] ?? ''), '/') : '';
        $useConfigured = $configuredUrl !== ''
            && $configuredHost !== ''
            && $this->isHostMatch($hostNorm, $configuredHost)
            && !$this->isLoopbackHost($configuredHost);
        if ($useConfigured) {
            $matchedBaseUrl = $configuredUrl;
            if ($matchedSubPath !== '' && $matchedSubPath !== '/' && $configuredPathPart === '') {
                $matchedBaseUrl .= $matchedSubPath;
            }
        } else {
            $matchedBaseUrl = $requestScheme . '://' . $hostNorm . $requestPort;
            if ($matchedSubPath !== '' && $matchedSubPath !== '/') {
                $matchedBaseUrl .= $matchedSubPath;
            }
        }

        $data['url'] = $matchedBaseUrl;
        $data[self::MATCH_META_KEY] = [
            'host_exact' => (bool)($chosen['host_exact'] ?? false),
            'path' => $matchedSubPath === '' ? '/' : $matchedSubPath,
        ];
        return $data;
    }

    private function getCache(): CachePoolInterface
    {
        if ($this->cache === null) {
            $cache = w_cache('website_detect');
            $this->cache = $cache instanceof NamespaceScopedCachePoolInterface
                ? $cache->withNamespace('global/websites-registry')
                : $cache;
        }

        return $this->cache;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveMatchedSite(string $requestUrl, Website $websiteModel): ?array
    {
        $this->syncProcessCacheVersion();
        // Theme (etc.) peels visitor mounts via normalize_visitor_uri; site match
        // must use routing remainder (e.g. /~site/{code}), never /~preview/{token}/….
        $requestUrl = Url::applyVisitorUriNormalizeToUrl($requestUrl);
        $matchContext = $this->parseHttpMatchContext($requestUrl);
        if ($matchContext === null) {
            return null;
        }
        if ($this->isReservedProjectHostAlias($matchContext['host'])) {
            return null;
        }

        $cachePath = $this->resolveSiteInheritedPath($matchContext);
        $cacheIdentity = \implode("\n", [
            $matchContext['scheme'],
            $matchContext['host'],
            (string)$matchContext['port'],
            $cachePath,
            Url::websiteParserSitesVersion(),
        ]);
        $requestKey = self::REQUEST_CACHE_PREFIX . 'match.' . sha1($cacheIdentity);
        if (RequestContext::has($requestKey)) {
            $cached = RequestContext::get($requestKey);
            if (\is_array($cached)) {
                return $cached;
            }
            if ($cached === false) {
                return null;
            }
            RequestContext::remove($requestKey);
        }

        $processKey = self::CACHE_KEY_MATCHED_SITE_PREFIX . sha1($cacheIdentity);
        $processCached = $this->getProcessValueCache($processKey);
        if ($processCached !== null || $this->hasProcessValueCache($processKey)) {
            if ($processCached === false) {
                RequestContext::set($requestKey, false);
                return null;
            }
            if (\is_array($processCached)
                && $this->processCachedMatchStillValid($processCached, $matchContext['path'])
            ) {
                RequestContext::set($requestKey, $processCached);
                return $processCached;
            }
            unset(self::$processValueCache[$processKey], self::$processValueCacheExpiresAt[$processKey]);
        }

        // Cross-worker shared layer. Site matches are global facts: every Worker
        // in this instance resolves the same host/mount to the same website, so a
        // worker that starts cold should hydrate from a peer's result instead of
        // re-reading the store/channel catalogue (~25–53 ms per worker).
        $sharedKey = self::CACHE_KEY_MATCHED_SITE_PREFIX . sha1($cacheIdentity);
        try {
            $sharedCached = $this->getCache()->get($sharedKey);
        } catch (\Throwable) {
            $sharedCached = null;
        }
        if (\is_array($sharedCached)
            && $this->processCachedMatchStillValid($sharedCached, $matchContext['path'])
        ) {
            RequestContext::set($requestKey, $sharedCached);
            $this->setProcessValueCache($processKey, $sharedCached);

            return $sharedCached;
        }
        if ($sharedCached === false) {
            RequestContext::set($requestKey, false);
            $this->setProcessValueCache($processKey, false);

            return null;
        }

        $currentHost = $matchContext['host'];
        if ($this->isReservedProjectHost($currentHost)) {
            // Order: synthetic /~site/{code} → WebsiteDomain non-empty sub_path → bare default.
            $matchedSite = $this->findSiteByProjectHostSiteCode($requestUrl, $currentHost, $websiteModel)
                ?? $this->findSiteByWebsiteDomain($requestUrl, $currentHost, $websiteModel)
                ?? $this->findDefaultSiteForProjectHost($requestUrl, $currentHost, $websiteModel);
        } else {
            $matchedSite = $this->chooseWebsiteCandidate([
                $this->findSiteByWebsiteDomain($requestUrl, $currentHost, $websiteModel),
                $this->findSiteByWebsiteUrl($requestUrl, $websiteModel),
            ]);
        }
        if ($matchedSite === null) {
            $matchedSite = $this->findSiteByWebsiteDomainDirect($requestUrl, $currentHost, $websiteModel);
        }
        if ($matchedSite !== null) {
            unset($matchedSite[self::MATCH_META_KEY]);
        }

        $cachedValue = $matchedSite ?? false;
        RequestContext::set($requestKey, $cachedValue);
        if ($matchedSite !== null) {
            $this->setProcessValueCache($processKey, $matchedSite);
        } else {
            // Keep unmatched hosts/paths short-lived in the worker as well. The
            // parser-site version is part of the key and clearProcessCache()
            // runs on website/domain changes, so a newly added route can still
            // become visible without making invalid probes rescan the catalog.
            $this->setProcessValueCache($processKey, false);
        }

        // Publish to the shared pool so peer Workers hydrate instead of rescanning.
        try {
            $this->getCache()->set($sharedKey, $cachedValue, self::CACHE_TTL);
        } catch (\Throwable) {
            // Shared pool unavailable: the process/request layers still work.
        }

        return $matchedSite;
    }

    /**
     * Query strings and fragments never participate in website selection. The
     * normalized identity keeps hot-path lookups reusable while rejecting
     * non-HTTP schemes before they can be rewritten as HTTPS accidentally.
     *
     * @return array{scheme: string, host: string, port: int, path: string}|null
     */
    private function parseHttpMatchContext(string $requestUrl): ?array
    {
        $parsed = \parse_url(\trim($requestUrl));
        if (!\is_array($parsed)) {
            return null;
        }

        $scheme = \strtolower(\trim((string)($parsed['scheme'] ?? '')));
        if (!\in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = \strtolower(\trim((string)($parsed['host'] ?? '')));
        if ($host === '') {
            return null;
        }

        $path = (string)($parsed['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => isset($parsed['port']) ? (int)$parsed['port'] : 0,
            'path' => $path,
        ];
    }

    /**
     * Synthetic mount on the standard project Host: /~site/{Website.code}.
     * Paths under /~site that do not resolve to a known mountable code fail closed
     * (never fall through to the default site).
     *
     * @return array<string, mixed>|null
     */
    private function findSiteByProjectHostSiteCode(
        string $requestUrl,
        string $currentHost,
        Website $websiteModel,
    ): ?array {
        $matchContext = $this->parseHttpMatchContext($requestUrl);
        if ($matchContext === null || !$this->isReservedProjectHost($currentHost)) {
            return null;
        }

        $path = $this->canonicalRequestPath($matchContext['path']);
        try {
            $parsed = ProjectHostSiteMount::parseMountFromPath($path);
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'project_host_site_mount_invalid',
                (string)__('项目壳站点入口路径无效'),
                404,
                $exception,
            );
        }
        if ($parsed === null) {
            return null;
        }

        $code = $parsed['code'];
        $mount = $parsed['mount'];
        $matchedRow = null;
        foreach ($this->getWebsiteRows($websiteModel) as $site) {
            $siteCode = \strtolower(\trim((string)($site[Website::schema_fields_CODE] ?? '')));
            if ($siteCode === '' || !\hash_equals($siteCode, $code)) {
                continue;
            }
            if ($matchedRow !== null) {
                throw $this->ambiguousWebsiteRoute();
            }
            $matchedRow = $site;
        }
        if ($matchedRow === null) {
            throw new ScopeResolutionException(
                'project_host_site_code_unknown',
                (string)__('项目壳站点代码不存在：%{1}', [$code]),
                404,
            );
        }

        $host = LocalDomainPolicy::normalizeDomain($currentHost);
        if ($host === '') {
            return null;
        }
        $port = $matchContext['port'] > 0 ? ':' . $matchContext['port'] : '';
        $matchedRow[Website::schema_fields_URL] = $matchContext['scheme'] . '://' . $host . $port . $mount;
        $matchedRow[self::MATCH_META_KEY] = [
            'source' => 'project_host_site_code',
            'host_exact' => true,
            'path' => $mount,
        ];

        return $matchedRow;
    }

    /**
     * Standard p<8hex> project hosts are the local entry for the system default
     * website. Keep arbitrary unmatched hosts unbound; only the reserved project
     * host pattern may resolve to website_id=0/code=default.
     *
     * @return array<string, mixed>|null
     */
    private function findDefaultSiteForProjectHost(
        string $requestUrl,
        string $currentHost,
        Website $websiteModel,
    ): ?array {
        $matchContext = $this->parseHttpMatchContext($requestUrl);
        if ($matchContext === null || !$this->isReservedProjectHost($currentHost)) {
            return null;
        }

        foreach ($this->getWebsiteRows($websiteModel) as $site) {
            if (!\array_key_exists(Website::schema_fields_ID, $site)) {
                continue;
            }
            if ((int)$site[Website::schema_fields_ID] !== Website::ID_DEFAULT) {
                continue;
            }
            if ((string)($site[Website::schema_fields_CODE] ?? '') !== Website::CODE_DEFAULT) {
                continue;
            }

            $host = LocalDomainPolicy::normalizeDomain($currentHost);
            if ($host === '') {
                return null;
            }
            $port = $matchContext['port'] > 0 ? ':' . $matchContext['port'] : '';
            $site[Website::schema_fields_URL] = $matchContext['scheme'] . '://' . $host . $port;
            return $site;
        }

        return null;
    }

    /**
     * Direct DB-backed fallback for freshly-bound domains under persistent workers.
     *
     * @return array<string, mixed>|null
     */
    private function findSiteByWebsiteDomainDirect(string $requestUrl, string $currentHost, Website $websiteModel): ?array
    {
        $hostNorm = \strtolower(\trim($currentHost));
        if ($hostNorm === '') {
            return null;
        }
        if ($this->isReservedProjectHost($hostNorm)) {
            return null;
        }

        $candidateHosts = [$hostNorm];
        if (\str_starts_with($hostNorm, 'www.')) {
            $candidateHosts[] = (string)\substr($hostNorm, 4);
        } elseif (\str_contains($hostNorm, '.')) {
            $candidateHosts[] = 'www.' . $hostNorm;
        }

        $path = Url::parse_url($requestUrl, 'path') ?: '';
        $path = '/' . \trim((string)$path, '/');
        if ($path === '//') {
            $path = '/';
        }
        $path = $this->canonicalRequestPath($path);
        $parsedRequestUrl = \parse_url($requestUrl);
        $requestScheme = (($parsedRequestUrl['scheme'] ?? '') === 'http') ? 'http' : 'https';
        $requestPort = isset($parsedRequestUrl['port']) ? ':' . $parsedRequestUrl['port'] : '';

        /** @var WebsiteDomain $baseDomainModel */
        $baseDomainModel = w_obj(WebsiteDomain::class);
        foreach (\array_values(\array_unique($candidateHosts)) as $candidateHost) {
            /** @var WebsiteDomain $domainModel */
            $domainQuery = clone $baseDomainModel;
            $domainQuery->clearData()->clearQuery()
                ->where(WebsiteDomain::schema_fields_DOMAIN, $candidateHost)
                ->where(WebsiteDomain::schema_fields_STATUS, WebsiteDomain::STATUS_ACTIVE)
                ->select()
                ->fetch();
            // fetch() 对多行查询返回数组行（RowCollection）。原写法用
            // `$item instanceof WebsiteDomain` 过滤，数组行会被全部滤掉 →
            // matchedSite=null → 全站 404。这里显式对象化，保持后续模型方法可用。
            $fetched = $domainQuery->fetch();
            $domainItems = $fetched instanceof \Weline\Framework\Database\Query\RowCollection
                ? \array_values(\array_filter(
                    $fetched->toModels(),
                    static fn($item): bool => $item instanceof WebsiteDomain
                ))
                : \array_values(\array_filter(
                    \is_array($fetched) ? $fetched : [],
                    static fn($item): bool => $item instanceof WebsiteDomain
                ));
            if ($domainItems === []) {
                continue;
            }
            \usort($domainItems, static function (WebsiteDomain $left, WebsiteDomain $right): int {
                $leftPath = \trim((string)$left->getSubPath());
                $rightPath = \trim((string)$right->getSubPath());
                if ($leftPath === '/') {
                    $leftPath = '';
                }
                if ($rightPath === '/') {
                    $rightPath = '';
                }
                $lengthCompare = \strlen($rightPath) <=> \strlen($leftPath);
                return $lengthCompare;
            });

            $matchingDomainItems = [];
            foreach ($domainItems as $domainModel) {
                $subPath = \trim($domainModel->getSubPath());
                if ($subPath !== '' && !\str_starts_with($subPath, '/')) {
                    $subPath = '/' . $subPath;
                }
                $configuredPath = $this->canonicalConfiguredPath($subPath === '' ? '/' : $subPath);
                if (!CanonicalStorefrontUrl::matchesPathSegmentBoundary($configuredPath, $path)) {
                    continue;
                }
                $matchingDomainItems[] = [$domainModel, $configuredPath];
            }
            if ($matchingDomainItems === []) {
                continue;
            }
            \usort(
                $matchingDomainItems,
                static fn(array $left, array $right): int => \strlen((string)$right[1]) <=> \strlen((string)$left[1]),
            );

            /** @var WebsiteDomain $chosenDomain */
            [$chosenDomain, $chosenPath] = $matchingDomainItems[0];
            $chosenRank = \strlen($chosenPath);
            foreach (\array_slice($matchingDomainItems, 1) as [$candidateDomain, $candidatePath]) {
                $candidateRank = \strlen($candidatePath);
                if ($candidateRank !== $chosenRank) {
                    break;
                }
                if ($candidateDomain->getWebsiteId() !== $chosenDomain->getWebsiteId()) {
                    throw $this->ambiguousWebsiteRoute();
                }
            }

            /** @var Website $website */
            $website = clone $websiteModel;
            $website->clearData()->clearQuery()->load($chosenDomain->getWebsiteId());
            if (!$website->hasData(Website::schema_fields_ID)) {
                continue;
            }

            $data = $website->getData();
            // Same canonical-first rule as findSiteByWebsiteDomain rows path:
            // the configured row URL is the public base; the request wire origin
            // (internal upstream http / listen port) is never authoritative.
            $configuredUrl = rtrim(trim((string)($data['url'] ?? '')), '/');
            $configuredParts = $configuredUrl !== '' ? \parse_url($configuredUrl) : [];
            $configuredHost = \is_array($configuredParts) ? \strtolower((string)($configuredParts['host'] ?? '')) : '';
            $configuredPathPart = \is_array($configuredParts) ? trim((string)($configuredParts['path'] ?? ''), '/') : '';
            $useConfigured = $configuredUrl !== ''
                && $configuredHost !== ''
                && $this->isHostMatch($hostNorm, $configuredHost)
                && !$this->isLoopbackHost($configuredHost);
            if ($useConfigured) {
                $matchedBaseUrl = $configuredUrl;
                if ($chosenPath !== '/' && $configuredPathPart === '') {
                    $matchedBaseUrl .= $chosenPath;
                }
            } else {
                $matchedBaseUrl = $requestScheme . '://' . $hostNorm . $requestPort;
                if ($chosenPath !== '/') {
                    $matchedBaseUrl .= $chosenPath;
                }
            }

            $data['url'] = $matchedBaseUrl;
            $data[self::MATCH_META_KEY] = [
                'host_exact' => $candidateHost === $hostNorm,
                'path' => $chosenPath,
            ];
            return $data;
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>|null> $candidates
     * @return array<string, mixed>|null
     */
    private function chooseWebsiteCandidate(array $candidates): ?array
    {
        $candidates = \array_values(\array_filter($candidates, static fn(mixed $candidate): bool => \is_array($candidate)));
        if ($candidates === []) {
            return null;
        }

        \usort($candidates, static function (array $left, array $right): int {
            $leftMeta = (array)($left[self::MATCH_META_KEY] ?? []);
            $rightMeta = (array)($right[self::MATCH_META_KEY] ?? []);
            $hostCompare = ((int)($rightMeta['host_exact'] ?? false)) <=> ((int)($leftMeta['host_exact'] ?? false));
            if ($hostCompare !== 0) {
                return $hostCompare;
            }

            return \strlen((string)($rightMeta['path'] ?? '/'))
                <=> \strlen((string)($leftMeta['path'] ?? '/'));
        });

        $chosen = $candidates[0];
        $chosenMeta = (array)($chosen[self::MATCH_META_KEY] ?? []);
        $chosenRank = [
            (bool)($chosenMeta['host_exact'] ?? false),
            \strlen((string)($chosenMeta['path'] ?? '/')),
        ];
        foreach (\array_slice($candidates, 1) as $candidate) {
            $candidateMeta = (array)($candidate[self::MATCH_META_KEY] ?? []);
            $candidateRank = [
                (bool)($candidateMeta['host_exact'] ?? false),
                \strlen((string)($candidateMeta['path'] ?? '/')),
            ];
            if ($candidateRank !== $chosenRank) {
                break;
            }
            if (!$this->sameWebsiteRecord($chosen, $candidate)) {
                throw $this->ambiguousWebsiteRoute();
            }
        }

        return $chosen;
    }

    private function canonicalConfiguredPath(string $path): string
    {
        try {
            return CanonicalStorefrontUrl::canonicalPath($path);
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'website_path_invalid',
                (string)__('网站入口路径配置无效'),
                503,
                $exception,
            );
        }
    }

    private function canonicalRequestPath(string $path): string
    {
        try {
            return CanonicalStorefrontUrl::canonicalPath($path);
        } catch (\InvalidArgumentException $exception) {
            throw new ScopeResolutionException(
                'trusted_request_path_invalid',
                (string)__('可信请求 URL 路径无效'),
                400,
                $exception,
            );
        }
    }

    /** @param array<string, mixed> $row */
    private function canonicalWebsiteIdFromRow(array $row, string $field, string $source): int
    {
        if (!\array_key_exists($field, $row)) {
            throw new ScopeResolutionException(
                'website_reference_missing',
                (string)__('站点或域名记录缺少显式 website_id'),
                503,
            );
        }

        $value = $row[$field];
        if (!\is_int($value)
            && !(\is_string($value) && \preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) === 1)) {
            throw new ScopeResolutionException(
                'website_reference_invalid',
                (string)__('站点或域名记录包含无效 website_id：%{1}', [$source]),
                503,
            );
        }

        return (int)$value;
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function sameWebsiteRecord(array $left, array $right): bool
    {
        if (\array_key_exists(Website::schema_fields_ID, $left)
            && \array_key_exists(Website::schema_fields_ID, $right)) {
            $leftCode = (string)($left[Website::schema_fields_CODE] ?? '');
            $rightCode = (string)($right[Website::schema_fields_CODE] ?? '');
            return (string)$left[Website::schema_fields_ID] === (string)$right[Website::schema_fields_ID]
                && $leftCode !== ''
                && \hash_equals($leftCode, $rightCode);
        }

        $leftCode = (string)($left[Website::schema_fields_CODE] ?? '');
        $rightCode = (string)($right[Website::schema_fields_CODE] ?? '');
        return $leftCode !== '' && \hash_equals($leftCode, $rightCode);
    }

    private function ambiguousWebsiteRoute(): ScopeResolutionException
    {
        return new ScopeResolutionException(
            'website_route_ambiguous',
            (string)__('当前 Host/URI 同优先级匹配到多个网站，已拒绝请求'),
            409,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getExpandedSites(Website $websiteModel): array
    {
        return $this->rememberArray(
            self::REQUEST_CACHE_PREFIX . 'expanded_sites',
            self::CACHE_KEY_EXPANDED_SITES,
            fn(): array => $this->expandSitesWithDomains($this->getWebsiteRows($websiteModel))
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getWebsiteRows(Website $websiteModel): array
    {
        return $this->rememberArray(
            self::REQUEST_CACHE_PREFIX . 'website_rows',
            self::CACHE_KEY_WEBSITE_ROWS,
            function () use ($websiteModel): array {
                try {
                    // 同 getWebsiteDomainRows：纯数组快照，不构造模型对象。
                    $rows = Website::fetchCatalogRows();

                    return \is_array($rows) ? $rows : [];
                } catch (\PDOException $e) {
                    $code = $e->getCode();
                    $message = $e->getMessage();
                    if ($code === '42P01' || $code === '42S02' || str_contains($message, 'does not exist')) {
                        return [];
                    }
                    throw $e;
                }
            }
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getWebsiteDomainRows(): array
    {
        return $this->rememberArray(
            self::REQUEST_CACHE_PREFIX . 'website_domains',
            self::CACHE_KEY_WEBSITE_DOMAINS,
            function (): array {
                try {
                    // 常驻 Worker 内存态：直接 fetchArray 取纯数组并整表驻留。
                    // 不克隆模型、不构造模型对象——站点域名是只读快照，逐行
                    // ObjectManager::make() 既占内存又会在 clone 后触发意料之外的
                    // 模型状态；数组快照才是这里需要的形态。整表只查一次，
                    // 之后命中 rememberArray 的 request/process/cache 三层。
                    $rows = WebsiteDomain::fetchCatalogRows();

                    return \is_array($rows) ? $rows : [];
                } catch (\Throwable $e) {
                    return [];
                }
            }
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rememberArray(string $requestKey, string $cacheKey, callable $loader): array
    {
        $this->syncProcessCacheVersion();
        if (RequestContext::has($requestKey)) {
            $cached = RequestContext::get($requestKey);
            return \is_array($cached) ? $cached : [];
        }

        $processCached = $this->getProcessArrayCache($cacheKey);
        if ($processCached !== null) {
            RequestContext::set($requestKey, $processCached);
            return $processCached;
        }

        $cached = $this->getCache()->get($cacheKey);
        if (\is_array($cached)) {
            $this->setProcessArrayCache($cacheKey, $cached);
            RequestContext::set($requestKey, $cached);
            return $cached;
        }

        $value = $loader();
        if (!\is_array($value)) {
            $value = [];
        }

        RequestContext::set($requestKey, $value);
        $this->setProcessArrayCache($cacheKey, $value);
        $this->getCache()->set($cacheKey, $value, self::CACHE_TTL);

        return $value;
    }

    private function syncProcessCacheVersion(): void
    {
        $version = Url::websiteParserSitesVersion();
        if ($version === '') {
            // Version file temporarily missing must not keep serving stale
            // domain/path match decisions (path-mounted sites would fall back
            // to the bare-host website intermittently across workers).
            if (self::$processCacheVersion !== '') {
                self::clearProcessCache();
                self::$processCacheVersion = '';
            }
            return;
        }
        if (self::$processCacheVersion !== '' && !\hash_equals(self::$processCacheVersion, $version)) {
            self::clearProcessCache();
        }
        self::$processCacheVersion = $version;
    }

    /**
     * Resolve the *site-inherited* path for a request: the longest configured
     * mount (WebsiteDomain.sub_path) that this request path falls under, or '/'
     * when the host has no path mount matching it.
     *
     * Why this is the cache identity
     * ------------------------------
     * Website resolution for a given host depends only on which mount prefix the
     * request path falls under, not on the full path. Keying the match cache by
     * the full path made every distinct URL (/best-sellers, /products, …)
     * recompute the same match (measured 25–28 ms per new path because the cold
     * branch re-reads the store/channel catalog).
     *
     * Keying by the inherited path keeps the semantics identical — a longer mount
     * still wins because the longest matching prefix IS the inherited path — while
     * collapsing every URL under the same mount onto one cache entry.
     *
     * Example (host p05113ef3.test.weline.com, mounts: / (bare), /daocharms):
     *   /daocharms/about  → /daocharms   (same cache entry as /daocharms/products)
     *   /best-sellers     → /            (same cache entry as /products)
     *
     * @param array{scheme:string,host:string,port:string|int,path:string} $matchContext
     */
    private function resolveSiteInheritedPath(array $matchContext): string
    {
        $requestPath = $this->canonicalRequestPath($matchContext['path'] === '' ? '/' : $matchContext['path']);
        $hostNorm = \strtolower(\trim((string)$matchContext['host']));
        if ($hostNorm === '') {
            return $requestPath;
        }

        // Synthetic /~site/{code} mounts are not WebsiteDomain rows: without this
        // branch every mounted path collapses to '/', sharing one cache identity
        // with the bare-Host default site — whichever match lands first then gets
        // served for every /~site request on this Host.
        if ($this->isReservedProjectHost($hostNorm)) {
            try {
                $mount = ProjectHostSiteMount::parseMountFromPath($requestPath);
            } catch (\InvalidArgumentException) {
                // Under /~site but malformed: keep the raw path as identity so the
                // request cannot reuse the default-site slot; the real matcher
                // produces the authoritative 404.
                return $requestPath;
            }
            if ($mount !== null) {
                return $mount['mount'];
            }
        }

        $inherited = '/';
        $inheritedLength = 0;
        foreach ($this->getWebsiteDomainRows() as $domainRow) {
            $domain = \strtolower(\trim((string)($domainRow[WebsiteDomain::schema_fields_DOMAIN] ?? '')));
            if ($domain === '' || !$this->isHostMatch($hostNorm, $domain)) {
                continue;
            }
            $subPath = \trim((string)($domainRow[WebsiteDomain::schema_fields_SUB_PATH] ?? ''));
            if ($subPath === '') {
                continue;
            }
            if (!\str_starts_with($subPath, '/')) {
                $subPath = '/' . $subPath;
            }
            $configuredPath = $this->canonicalConfiguredPath($subPath);
            if ($configuredPath === '/') {
                continue;
            }
            $length = \strlen($configuredPath);
            if ($length <= $inheritedLength) {
                continue;
            }
            if (!CanonicalStorefrontUrl::matchesPathSegmentBoundary($configuredPath, $requestPath)) {
                continue;
            }
            $inherited = $configuredPath;
            $inheritedLength = $length;
        }

        return $inherited;
    }

    /**
     * Reject a process-cached bare-host match when the request path still has a
     * longer WebsiteDomain mount that should win.
     *
     * @param array<string, mixed> $cachedSite
     */
    private function processCachedMatchStillValid(array $cachedSite, string $requestPath): bool
    {
        $cachedUrl = (string)($cachedSite['url'] ?? '');
        $cachedPath = (string)(\parse_url($cachedUrl, \PHP_URL_PATH) ?: '/');
        $cachedPath = $this->canonicalConfiguredPath($cachedPath === '' ? '/' : $cachedPath);
        $requestPath = $this->canonicalRequestPath($requestPath === '' ? '/' : $requestPath);

        if ($cachedPath !== '/' && CanonicalStorefrontUrl::matchesPathSegmentBoundary($cachedPath, $requestPath)) {
            return true;
        }

        foreach ($this->getWebsiteDomainRows() as $domainRow) {
            $subPath = \trim((string)($domainRow[WebsiteDomain::schema_fields_SUB_PATH] ?? ''));
            if ($subPath !== '' && !\str_starts_with($subPath, '/')) {
                $subPath = '/' . $subPath;
            }
            $configuredPath = $this->canonicalConfiguredPath($subPath === '' ? '/' : $subPath);
            if ($configuredPath === '/' || $configuredPath === $cachedPath) {
                continue;
            }
            if (!CanonicalStorefrontUrl::matchesPathSegmentBoundary($configuredPath, $requestPath)) {
                continue;
            }
            if (\strlen($configuredPath) > \strlen($cachedPath)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function getProcessArrayCache(string $cacheKey): ?array
    {
        $expiresAt = self::$processArrayCacheExpiresAt[$cacheKey] ?? 0;
        if ($expiresAt < \time()) {
            unset(self::$processArrayCache[$cacheKey], self::$processArrayCacheExpiresAt[$cacheKey]);
            return null;
        }

        $cached = self::$processArrayCache[$cacheKey] ?? null;
        return \is_array($cached) ? $cached : null;
    }

    /**
     * @param array<int, array<string, mixed>> $value
     */
    private function setProcessArrayCache(string $cacheKey, array $value): void
    {
        self::$processArrayCache[$cacheKey] = $value;
        self::$processArrayCacheExpiresAt[$cacheKey] = \time() + self::CACHE_TTL;
    }

    private function hasProcessValueCache(string $cacheKey): bool
    {
        $expiresAt = self::$processValueCacheExpiresAt[$cacheKey] ?? 0;
        if ($expiresAt < \time()) {
            unset(self::$processValueCache[$cacheKey], self::$processValueCacheExpiresAt[$cacheKey]);
            return false;
        }

        return \array_key_exists($cacheKey, self::$processValueCache);
    }

    private function getProcessValueCache(string $cacheKey): mixed
    {
        if (!$this->hasProcessValueCache($cacheKey)) {
            return null;
        }

        return self::$processValueCache[$cacheKey];
    }

    private function setProcessValueCache(string $cacheKey, mixed $value): void
    {
        if (!\array_key_exists($cacheKey, self::$processValueCache)) {
            while (\count(self::$processValueCache) >= self::PROCESS_VALUE_CACHE_MAX_ENTRIES) {
                $oldestKey = \array_key_first(self::$processValueCache);
                if ($oldestKey === null) {
                    break;
                }
                unset(self::$processValueCache[$oldestKey], self::$processValueCacheExpiresAt[$oldestKey]);
            }
        }

        self::$processValueCache[$cacheKey] = $value;
        self::$processValueCacheExpiresAt[$cacheKey] = \time() + self::CACHE_TTL;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getWebsiteRowsById(Website $websiteModel): array
    {
        $requestKey = self::REQUEST_CACHE_PREFIX . 'website_rows_by_id';
        if (RequestContext::has($requestKey)) {
            $cached = RequestContext::get($requestKey);
            return \is_array($cached) ? $cached : [];
        }

        $rowsById = [];
        foreach ($this->getWebsiteRows($websiteModel) as $row) {
            $websiteId = $this->canonicalWebsiteIdFromRow(
                $row,
                Website::schema_fields_ID,
                'Website',
            );
            if ($websiteId >= Website::ID_DEFAULT) {
                $rowsById[$websiteId] = $row;
            }
        }

        RequestContext::set($requestKey, $rowsById);
        return $rowsById;
    }
}
