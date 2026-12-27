<?php

declare(strict_types=1);

namespace Weline\Server\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Compilation\CompiledPhpRegistry;
use Weline\Framework\Context;
use Weline\Framework\Controller\Extra\ExtraPolicyResolver;
use Weline\Framework\Controller\Extra\FpcPolicySnapshot;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Http\Fpc\FpcBypassEvaluator;
use Weline\Framework\Http\Fpc\FpcBypassFactsBuilder;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\View\Helper\HtmlCacheAdmission;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Server\Runtime\WlsRuntime;
use Weline\Server\Security\WorkerPolicyDecision;

/**
 * Transport-neutral Worker FPC lookup after the mandatory policy decision.
 *
 * The coordinator and immutable configuration are resolved once during Worker
 * bootstrap. A hot hit therefore avoids per-request ObjectManager/Env lookups;
 * only Dispatcher topology adds its required route hint to the wire response.
 */
final class WorkerFullPageCacheFastPath
{
    /** @var list<string> */
    private const BYPASS_INTERNAL_REQUEST_LABELS = [
        'dynamic-first-render',
        'dynamic-warmup',
        'backend-first-render',
        'homepage-fpc-prime',
    ];

    private readonly bool $processOnly;

    public function __construct(
        private readonly FullPageCacheCoordinator $coordinator,
        private readonly ?WlsRuntime $runtime = null,
        ?bool $sharedEnabled = null,
    ) {
        $sharedEnabled ??= (bool)Env::get('wls.worker.fpc_fastpath_shared_enabled', true);
        $this->processOnly = !$sharedEnabled;
    }

    /**
     * @return array{response:string,source:string,bytes:int}|null
     */
    public function lookup(WorkerPolicyDecision $decision, string $scheme): ?array
    {
        if (!$decision->fpcProcessCacheEnabled()
            || !\in_array($decision->method, ['GET', 'HEAD'], true)
        ) {
            return null;
        }

        $headers = $decision->headers;
        $host = \trim((string)($headers['host'] ?? ''));
        if ($host === '' || $this->isProtocolUpgrade($headers)) {
            return null;
        }
        // Never serve or prime FPC fastpath cache for internal/loopback hostnames or
        // internal health probes: those requests belong to non-public scopes and
        // must not interact with guest storefront FPC state in a persistent worker.
        if (HtmlCacheAdmission::isLocalOrLoopbackHost($host)
            || \str_contains(\strtolower((string)($headers['cache-control'] ?? '')), 'no-cache')
            || \strtolower((string)($headers['x-weline-internal-health'] ?? '')) === '1'
            || \stripos((string)($headers['user-agent'] ?? ''), 'weline-wls-health') !== false
        ) {
            return null;
        }

        $scheme = \strtolower(\trim($scheme));
        $scheme = \in_array($scheme, ['http', 'https'], true) ? $scheme : 'http';
        $target = $decision->target !== '' ? $decision->target : '/';
        try {
            $targetParts = \parse_url($target);
        } catch (\ValueError) {
            return null;
        }

        if (!\is_array($targetParts)) {
            return null;
        }
        $absoluteTarget = !empty($targetParts['scheme']) || !empty($targetParts['host']);
        if ($absoluteTarget && !$this->absoluteTargetMatchesHost($targetParts, $host, $scheme)) {
            return null;
        }

        $requestPath = (string)($targetParts['path'] ?? '/');
        $requestPath = $requestPath !== '' ? $requestPath : '/';
        $requestUri = \str_starts_with($requestPath, '/') ? $requestPath : '/' . $requestPath;
        if (isset($targetParts['query']) && (string)$targetParts['query'] !== '') {
            $requestUri .= '?' . (string)$targetParts['query'];
        }
        $fullUri = $scheme . '://' . $host . $requestUri;

        if ($this->mustBypass($headers, $requestUri)) {
            return null;
        }

        // Cookie-bearing requests must return to Framework: the probe Context
        // cannot prove a guest receipt still matches the caller's cookies, and
        // a shared/process hit would bypass per-visitor personalization.
        if (\trim((string)($headers['cookie'] ?? '')) !== '') {
            return null;
        }

        if (TransactionContext::activeTransactionConnectionCount() > 0) {
            return null;
        }

        // 时机前置条件：本快路径跑在请求分发最早期（ScopeIdentity 尚未安装）。
        // 它依赖「已冻结的完整 Channel Scope」来合成 FPC 命名空间指纹；此时若
        // RequestContext 里还没有 channel 身份，buildUnifiedFpcCacheKey() 会拿着
        // 探针上下文里的 global 身份去合成，直接
        // `Storefront 缓存版本缺少完整 Channel Scope` → 全站 500。
        // 未安装身份 = 不是可验证的 FPC 命中场景，交回框架（applyParsedUrl 会
        // 安装身份，再由 Router 内的 FPC 正常读写）。
        $currentIdentity = \Weline\Framework\Runtime\RequestContext::scopeIdentity();
        if (!$currentIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity
            || $currentIdentity->scopeKind !== \Weline\Framework\Runtime\ScopeIdentity::KIND_CHANNEL
        ) {
            return null;
        }

        // Keep cache lookup and its response decorators in one isolated
        // request Context. Scope comes only from the verified cache receipt.
        $previousContext = Context::getCurrent();
        $probeContext = new Context(['meta' => ['type' => 'fpc_probe', 'mode' => 'wls']]);
        Context::enter($probeContext);
        RequestContext::setId('fpc-probe-' . spl_object_id($probeContext));
        try {
            $requestedGen = FpcHtmlDiskStore::requestedPageGeneration($fullUri);
            if ($requestedGen['present']) {
                // This request names a generation. Serve only that slot.
                // Miss or a bad token goes to the process; do not substitute another generation.
                $cached = $requestedGen['token'] === null
                    ? null
                    : $this->coordinator->tryFormattedCurrentGenerationDiskHit(
                        $fullUri,
                        $decision->method,
                        (string)($headers['accept-encoding'] ?? ''),
                        (string)($headers['cookie'] ?? ''),
                        $decision->keepAlive(),
                    );
            } elseif ($requestUri === '/') {
                $cookieHeader = (string)($headers['cookie'] ?? '');
                // Guest homepage receipt ignores cookies; still pass header for
                // cold-disk / formatted fallthrough identity helpers.
                // READY often stores https:// public origin while the Worker
                // transport is plain http://:port — try scheme peers so Process
                // L1 adopt is not false-missed as html-disk.
                $receipt = $this->resolveRootHomepageReceiptAcrossOriginPeers(
                    $fullUri,
                    $scheme,
                    $cookieHeader,
                );
                if (\is_array($receipt) && !$this->coordinator->isInternalHomepageReceiptCurrent($receipt)) {
                    // Namespace receipt is an older generation. Select the current
                    // html-disk generation only — do not drop the request, and do
                    // not open Shared L2 for a receipt that failed the generation check.
                    $cached = $this->coordinator->tryFormattedCurrentGenerationDiskHit(
                        $fullUri,
                        $decision->method,
                        (string)($headers['accept-encoding'] ?? ''),
                        $cookieHeader,
                        $decision->keepAlive(),
                    );
                    if ($cached === null) {
                        return null;
                    }
                } elseif (\is_array($receipt)) {
                    $this->prepareReceiptResponseContext($probeContext, $decision, $scheme, $host, $requestUri, $fullUri);
                    RequestContext::installScopeIdentity(ScopeIdentity::fromArray($receipt['scope_identity']));
                    RequestContext::setWelineArea(RequestContext::AREA_FRONTEND);
                    $cached = $this->coordinator->getFormattedProcessCachedResponseForInternalReceipt(
                        $receipt,
                        $decision->keepAlive(),
                        $decision->method,
                        (string)($headers['accept'] ?? ''),
                        (string)($headers['accept-encoding'] ?? ''),
                        true,
                    );
                    if ($cached === null) {
                        $cached = $this->coordinator->getFormattedStaleCachedResponseForInternalReceipt(
                            $receipt,
                            $decision->keepAlive(),
                            $decision->method,
                            (string)($headers['accept'] ?? ''),
                            (string)($headers['accept-encoding'] ?? ''),
                            true,
                            $this->processOnly || !$decision->fpcSharedCacheEnabled(),
                        );
                    }
                } else {
                    $cached = null;
                }
                // Receipt miss: still allow URL-tree generated/html (same tree Nginx try_files).
                if ($cached === null) {
                    // Prime URI identity so Extra query_keys allowlist can retain
                    // variants and skip path-only html-disk (β pairing).
                    $this->prepareReceiptResponseContext($probeContext, $decision, $scheme, $host, $requestUri, $fullUri);
                    RequestContext::setWelineArea(RequestContext::AREA_FRONTEND);
                    $cached = $this->coordinator->getFormattedCachedResponseForFullUri(
                        $fullUri,
                        $decision->method,
                        (string)($headers['accept'] ?? ''),
                        (string)($headers['accept-encoding'] ?? ''),
                        (string)($headers['cookie'] ?? ''),
                        $decision->keepAlive(),
                        $this->processOnly || !$decision->fpcSharedCacheEnabled(),
                    );
                }
            } else {
                $localizedReceipt = $this->coordinator->resolveLocalizedHomepageProcessReceipt(
                    $fullUri,
                    (string)($headers['cookie'] ?? ''),
                );
                $cached = null;
                if (\is_array($localizedReceipt) && !$this->coordinator->isInternalHomepageReceiptCurrent($localizedReceipt)) {
                    $cached = $this->coordinator->tryFormattedCurrentGenerationDiskHit(
                        $fullUri,
                        $decision->method,
                        (string)($headers['accept-encoding'] ?? ''),
                        (string)($headers['cookie'] ?? ''),
                        $decision->keepAlive(),
                    );
                    if ($cached === null) {
                        return null;
                    }
                } elseif (\is_array($localizedReceipt)) {
                    $this->prepareReceiptResponseContext($probeContext, $decision, $scheme, $host, $requestUri, $fullUri);
                    RequestContext::installScopeIdentity(ScopeIdentity::fromArray($localizedReceipt['scope_identity']));
                    RequestContext::setWelineArea(RequestContext::AREA_FRONTEND);
                    $cached = $this->coordinator->getFormattedProcessCachedResponseForInternalReceipt(
                        $localizedReceipt,
                        $decision->keepAlive(),
                        $decision->method,
                        (string)($headers['accept'] ?? ''),
                        (string)($headers['accept-encoding'] ?? ''),
                        true,
                    );
                    if ($cached === null) {
                        $cached = $this->coordinator->getFormattedStaleCachedResponseForInternalReceipt(
                            $localizedReceipt,
                            $decision->keepAlive(),
                            $decision->method,
                            (string)($headers['accept'] ?? ''),
                            (string)($headers['accept-encoding'] ?? ''),
                            true,
                            $this->processOnly || !$decision->fpcSharedCacheEnabled(),
                        );
                    }
                }
                // Process receipt miss (language/currency path included): still
                // serve the URL-tree html-disk leaf. Do not enter the router.
                if ($cached === null) {
                    $this->prepareReceiptResponseContext($probeContext, $decision, $scheme, $host, $requestUri, $fullUri);
                    RequestContext::setWelineArea(RequestContext::AREA_FRONTEND);
                    $cached = $this->coordinator->getFormattedCachedResponseForFullUri(
                        $fullUri,
                        $decision->method,
                        (string)($headers['accept'] ?? ''),
                        (string)($headers['accept-encoding'] ?? ''),
                        (string)($headers['cookie'] ?? ''),
                        $decision->keepAlive(),
                        $this->processOnly || !$decision->fpcSharedCacheEnabled(),
                    );
                }
            }
        } catch (\Throwable) {
            return null;
        } finally {
            try {
                RequestContext::cleanup();
            } finally {
                Context::leave();
                if ($previousContext !== null) {
                    Context::enter($previousContext);
                }
            }
        }

        if (!\is_array($cached) || !\is_string($cached['response'] ?? null) || $cached['response'] === '') {
            return null;
        }

        // Final defense against cross-host contamination (including formatted L1
        // wire strings which bypass Coordinator's per-body admission): a cached
        // document baked for another domain may never be served for $host.
        if (!$this->cachedWireResponseMatchesHost($cached['response'], $fullUri)) {
            return null;
        }
        if (RouteHintService::isEnabled()) {
            $cached['response'] = $this->stripCachedRouteHint($cached['response']);
            $cached['response'] = RouteHintService::addHintToResponse(
                $cached['response'],
                RouteHintService::extractSniFromHeaders($headers),
            );
        }
        $this->runtime?->noteHomepageNaturalHit($decision->path);

        return [
            'response' => $cached['response'],
            'source' => (string)($cached['source'] ?? 'worker_fastpath'),
            'bytes' => (int)($cached['bytes'] ?? 0),
        ];
    }

    private function prepareReceiptResponseContext(
        Context $context,
        WorkerPolicyDecision $decision,
        string $scheme,
        string $host,
        string $requestUri,
        string $fullUri,
    ): void {
        $context->set('input', [
            'method' => $decision->method,
            'scheme' => $scheme,
            'host' => $host,
            'uri' => $requestUri,
            'full_request_uri' => $fullUri,
            'server' => [
                'HTTP_HOST' => $host,
                'REQUEST_METHOD' => $decision->method,
                'REQUEST_SCHEME' => $scheme,
                'REQUEST_URI' => $requestUri,
                'QUERY_STRING' => (string)(\parse_url($requestUri, \PHP_URL_QUERY) ?: ''),
                'WELINE_ORIGIN_REQUEST_URI' => $requestUri,
                'ORIGIN_REQUEST_URI' => $requestUri,
                'HTTP_X_REQUESTED_WITH' => (string)($decision->headers['x-requested-with'] ?? ''),
            ],
        ]);
        $context->set('route.is_static', false);
        $context->set('route.is_media', false);
    }

    /** Strip baked X-Weline-Route-Hint header so hint reflects current request. */
    private function stripCachedRouteHint(string $http): string
    {
        $end = \strpos($http, "\r\n\r\n");
        if ($end === false) {
            return $http;
        }
        $head = (string)\preg_replace('/^X-Weline-Route-Hint:[^\r\n]*\r\n/mi', '', \substr($http, 0, $end + 2));

        return $head . \substr($http, $end + 2);
    }

    /** Verify (decoded when needed) cached HTML canonical host matches request host. */
    private function cachedWireResponseMatchesHost(string $http, string $fullUri): bool
    {
        $end = \strpos($http, "\r\n\r\n");
        if ($end === false) {
            return true;
        }
        $head = \strtolower(\substr($http, 0, $end));
        $body = \substr($http, $end + 4);
        if ($body === '' || \str_starts_with($http, 'HTTP/1.1 204') || \str_starts_with($http, 'HTTP/1.1 304')) {
            return true;
        }
        $plain = '';
        try {
            if (\str_contains($head, 'content-encoding: br') || \str_contains($head, 'content-encoding:br')) {
                if (!\function_exists('brotli_uncompress')) {
                    return true;
                }
                $decoded = @\brotli_uncompress($body);
                $plain = \is_string($decoded) ? $decoded : '';
            } elseif (\str_contains($head, 'content-encoding: gzip') || \str_contains($head, 'content-encoding:gzip')) {
                $decoded = @\gzdecode($body);
                $plain = \is_string($decoded) ? $decoded : '';
            } else {
                $plain = $body;
            }
        } catch (\Throwable) {
            return true;
        }
        if ($plain === '' || \stripos($plain, '<html') === false) {
            return true;
        }

        return HtmlCacheAdmission::admitHost($plain, $fullUri);
    }

    /** @param array<string, string> $headers */
    private function isProtocolUpgrade(array $headers): bool
    {
        if (\trim((string)($headers['upgrade'] ?? '')) !== '') {
            return true;
        }

        foreach (\explode(',', \strtolower((string)($headers['connection'] ?? ''))) as $token) {
            if (\trim($token) === 'upgrade') {
                return true;
            }
        }

        return \stripos((string)($headers['accept'] ?? ''), 'text/event-stream') !== false;
    }

    /**
     * Serve-policy（internal label / no-store）仍归早路径。
     * 文档请求的 Authorization 不在这里旁路；接口与 BinQuery 由协调器按路径排除。
     * 身份/显式参数旁路一律走 Framework Evaluator + 侧车。
     *
     * @param array<string, string> $headers
     */
    private function mustBypass(array $headers, string $requestUri = ''): bool
    {
        $internalLabel = \strtolower(\trim((string)($headers['x-wls-internal-request'] ?? '')));
        if (\in_array($internalLabel, self::BYPASS_INTERNAL_REQUEST_LABELS, true)) {
            return true;
        }

        foreach (\explode(',', \strtolower((string)($headers['cache-control'] ?? ''))) as $directive) {
            $directive = \trim($directive);
            if ($directive === 'no-store' || \str_starts_with($directive, 'no-store=')) {
                return true;
            }
        }

        $query = [];
        $qPos = \strpos($requestUri, '?');
        if ($qPos !== false) {
            \parse_str(\substr($requestUri, $qPos + 1), $query);
        }

        // Allowlisted Extra query_keys no longer force bypass: Coordinator +
        // FpcHtmlDiskStore serve …/~q/{sha}/index.html.br (edge njs mirrors).
        // Path-only wrong HIT is prevented by URI priming before disk read.

        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[\strtolower((string)$name)] = (string)$value;
        }

        return FpcBypassEvaluator::shouldBypass(FpcBypassFactsBuilder::build(
            $requestUri,
            $query,
            (string)($headers['cookie'] ?? ''),
            $normalizedHeaders,
            null,
        ));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function requestCarriesFpcQueryAllowlist(string $requestUri, array $query): bool
    {
        try {
            $path = (string)(\parse_url($requestUri, \PHP_URL_PATH) ?: '/');
            $path = FpcPolicySnapshot::normalizePath($path);
            $keys = $this->fpcQueryKeysForPath($path);
            if ($keys === []) {
                return false;
            }

            return FpcPolicySnapshot::requestCarriesAllowlistedQuery($keys, $query);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Same source as Nginx β map / Coordinator: compiled fpc_policy_snapshot.
     *
     * @return list<string>
     */
    private function fpcQueryKeysForPath(string $path): array
    {
        try {
            /** @var ExtraPolicyResolver $resolver */
            $resolver = ObjectManager::getInstance(ExtraPolicyResolver::class);

            return $resolver->queryKeysForPath($path, ScopeIdentity::website(0, 'default'));
        } catch (\Throwable) {
            // Probe / unit contexts may lack the resolver — read compiled snapshot.
        }

        $file = (\defined('BP') ? (string)BP : '') . '/generated/framework/fpc_policy_snapshot.php';
        if ($file === '/generated/framework/fpc_policy_snapshot.php' || !\is_file($file)) {
            return [];
        }
        try {
            $snapshot = CompiledPhpRegistry::load($file);
        } catch (\Throwable) {
            $snapshot = @include $file;
        }
        if (!\is_array($snapshot)) {
            return [];
        }
        $policy = FpcPolicySnapshot::resolve($snapshot, $path, ScopeIdentity::global());

        return FpcPolicySnapshot::queryKeysFromPolicy($policy);
    }

    /** @param array<string, mixed> $targetParts */
    private function absoluteTargetMatchesHost(array $targetParts, string $host, string $scheme): bool
    {
        $targetScheme = \strtolower((string)($targetParts['scheme'] ?? ''));
        if ($targetScheme !== '' && $targetScheme !== $scheme) {
            return false;
        }

        try {
            $hostParts = \parse_url($scheme . '://' . $host);
        } catch (\ValueError) {
            return false;
        }
        if (!\is_array($hostParts)) {
            return false;
        }

        $targetHost = \strtolower(\rtrim((string)($targetParts['host'] ?? ''), '.'));
        $headerHost = \strtolower(\rtrim((string)($hostParts['host'] ?? ''), '.'));
        if ($targetHost === '' || $headerHost === '' || $targetHost !== $headerHost) {
            return false;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $targetPort = (int)($targetParts['port'] ?? $defaultPort);
        $headerPort = (int)($hostParts['port'] ?? $defaultPort);

        return $targetPort === $headerPort;
    }

    /**
     * Resolve anonymous `/` receipt across port peers and http↔https peers.
     *
     * TLS terminates at the edge; Worker often sees `http://host/` while READY
     * hydrated `https://host/`. Port peers alone are not enough — without the
     * scheme peer, Process L1 HIT falls through to html-disk despite Status
     * `source=process` adopt.
     *
     * @return array<string, mixed>|null
     */
    private function resolveRootHomepageReceiptAcrossOriginPeers(
        string $fullUri,
        string $scheme,
        string $cookieHeader,
    ): ?array {
        foreach ($this->rootHomepageReceiptCandidateUris($fullUri, $scheme) as $candidateUri) {
            $receipt = $this->runtime?->resolveHomepageFastPathReceipt(
                $candidateUri,
                $cookieHeader,
            ) ?? $this->coordinator->resolveRootHomepageProcessReceipt(
                $candidateUri,
                $cookieHeader,
            );
            if (\is_array($receipt)) {
                return $receipt;
            }
        }
        foreach ($this->rootHomepageReceiptCandidateUris($fullUri, $scheme) as $candidateUri) {
            $receipt = $this->coordinator->resolveRootHomepageStaleReceipt(
                $candidateUri,
                $cookieHeader,
            );
            if (\is_array($receipt)) {
                return $receipt;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function rootHomepageReceiptCandidateUris(string $fullUri, string $scheme): array
    {
        $scheme = \strtolower(\trim($scheme));
        $scheme = \in_array($scheme, ['http', 'https'], true) ? $scheme : 'http';
        $peerScheme = $scheme === 'https' ? 'http' : 'https';
        $candidates = [
            $fullUri,
            $this->alternateRootFullUri($fullUri, $scheme),
        ];
        try {
            $parts = \parse_url($fullUri);
        } catch (\ValueError) {
            $parts = null;
        }
        if (\is_array($parts)) {
            $host = \strtolower(\rtrim((string)($parts['host'] ?? ''), '.'));
            if ($host !== '') {
                $path = (string)($parts['path'] ?? '/');
                $path = $path !== '' ? $path : '/';
                $query = isset($parts['query']) && (string)$parts['query'] !== ''
                    ? '?' . (string)$parts['query']
                    : '';
                $peerUri = $peerScheme . '://' . $host . $path . $query;
                $candidates[] = $peerUri;
                $candidates[] = $this->alternateRootFullUri($peerUri, $peerScheme);
            }
        }

        $unique = [];
        foreach ($candidates as $uri) {
            if ($uri !== '' && !\in_array($uri, $unique, true)) {
                $unique[] = $uri;
            }
        }

        return $unique;
    }

    /**
     * READY/natural receipts may be stored with an explicit :443/:80 while the
     * live Host header omits the default port (or the reverse). Try the peer
     * form so fail-open Workers still bind the anonymous root identity.
     */
    private function alternateRootFullUri(string $fullUri, string $scheme): string
    {
        try {
            $parts = \parse_url($fullUri);
        } catch (\ValueError) {
            return $fullUri;
        }
        if (!\is_array($parts)) {
            return $fullUri;
        }

        $host = \strtolower(\rtrim((string)($parts['host'] ?? ''), '.'));
        if ($host === '') {
            return $fullUri;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = (int)($parts['port'] ?? 0);
        $authority = $port > 0 && $port !== $defaultPort
            ? $host
            : $host . ':' . $defaultPort;
        $path = (string)($parts['path'] ?? '/');
        $path = $path !== '' ? $path : '/';

        return $scheme . '://' . $authority . $path;
    }
}
