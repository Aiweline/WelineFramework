<?php

namespace Weline\Framework\Http;

use Weline\Framework\App\State;
use Weline\Framework\Container\ContainerRuntime;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Deploy\DeployPublicUrlMode;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Fpc\FpcDevAutoPierceClientScript;
use Weline\Framework\Manager\Message;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\TelemetryBroadcaster;
use Weline\Framework\Runtime\System;
use Weline\Framework\Runtime\RequestLocalInterface;
use Weline\Framework\View\Helper\HtmlCacheAdmission;
use Weline\Framework\View\Helper\TitleLocaleProbe;

/**
 * Unified framework response model.
 *
 * Existing request termination helpers are preserved, but the response state is
 * now first-class and can also be normalized from controller return values.
 */
class Response implements ResponseInterface, RequestLocalInterface
{
    public const SERVER_VERSION = '1.0.0';
    public const SERVER_SIGNATURE = 'Weline-Server/' . self::SERVER_VERSION;

    private ?HeaderCollectorInterface $headerCollector = null;

    private string $body = '';

    private bool $telemetryPrepared = false;

    private bool $titleLocaleProbeApplied = false;

    public function __construct(bool $detached = false)
    {
        if ($detached) {
            $this->headerCollector = HeaderCollector::createDetached();
        }
    }

    public static function json(mixed $data, int $statusCode = 200): self
    {
        $response = new self(true);
        $response->setHttpResponseCode($statusCode);
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');
        $response->setBody(self::encodeJson($data));

        return $response;
    }

    public static function html(string $html, int $statusCode = 200): self
    {
        $response = new self(true);
        $response->setHttpResponseCode($statusCode);
        $response->setHeader('Content-Type', 'text/html; charset=utf-8');
        $response->setBody($html);

        return $response;
    }

    public static function text(string $text, int $statusCode = 200, string $contentType = 'text/plain; charset=utf-8'): self
    {
        $response = new self(true);
        $response->setHttpResponseCode($statusCode);
        $response->setHeader('Content-Type', $contentType);
        $response->setBody($text);

        return $response;
    }

    public static function fromContent(string $content, int $statusCode = 200, ?string $contentType = null): self
    {
        $response = new self(true);
        $response->setHttpResponseCode($statusCode);
        $response->setHeader('Content-Type', $contentType ?? self::detectContentType($content));
        $response->setBody($content);

        return $response;
    }

    public static function normalize(mixed $result, ?self $fallback = null): self
    {
        if ($result instanceof self) {
            return $result;
        }

        if ($result === null) {
            return $fallback ?? new self(true);
        }

        if (\is_array($result)) {
            return self::json($result, $fallback?->getStatusCode() ?? 200);
        }

        if (\is_string($result)) {
            $contentType = (string)($fallback?->getHeader('Content-Type') ?? '');
            if ($contentType !== '' && !\str_contains(\strtolower($contentType), 'text/html')) {
                $response = $fallback ?? new self(true);
                $response->setBody($result);
                return $response;
            }

            return self::html($result, $fallback?->getStatusCode() ?? 200);
        }

        return self::text((string)$result, $fallback?->getStatusCode() ?? 200);
    }

    private function getHeaderCollector(): HeaderCollectorInterface
    {
        if ($this->headerCollector === null) {
            $this->headerCollector = HeaderCollector::getInstance();
        }

        return $this->headerCollector;
    }

    public function getEvenManager(): EventsManager
    {
        return ObjectManager::getInstance(EventsManager::class);
    }

    public function getRequest(): Request
    {
        return ObjectManager::getInstance(Request::class);
    }

    public function getHeaders(): array
    {
        return $this->getHeaderCollector()->getHeaders();
    }

    public function getHeader(string $name): string|array|null
    {
        return $this->getHeaderCollector()->getHeader($name);
    }

    public function getCookies(): array
    {
        return $this->getHeaderCollector()->getCookies();
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getStatusCode(): int
    {
        return $this->getHeaderCollector()->getStatusCode();
    }

    public function setHeader(string $headerKey, string $headerValue): static
    {
        $this->getHeaderCollector()->setHeader($headerKey, $headerValue);
        return $this;
    }

    public function removeHeader(string $headerKey): static
    {
        $collector = $this->getHeaderCollector();
        if (\method_exists($collector, 'removeHeader')) {
            $collector->removeHeader($headerKey);
        }
        return $this;
    }

    public function setHeaders(array $headers): static
    {
        $this->getHeaderCollector()->setHeaders($headers);
        return $this;
    }

    public function emitHeaders(): void
    {
        $this->getHeaderCollector()->emit();
    }

    public function setCookie(
        string $name,
        string $value,
        int $expire = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = 'Lax'
    ): static {
        $this->getHeaderCollector()->setCookie($name, $value, $expire, $path, $domain, $secure, $httpOnly, $sameSite);
        return $this;
    }

    public function setData(mixed $data): static
    {
        /** @var DataObject $dataObject */
        $dataObject = ContainerRuntime::get()->create(DataObject::class);
        $dataObject->setData($data);

        $contentType = (string)$this->getRequest()->getContentType();
        if (\is_int(\strpos($contentType, 'application/json'))) {
            $this->setHeader('Content-Type', 'application/json; charset=utf-8');
            $this->setBody($dataObject->toJson());
        } elseif (\is_int(\strpos($contentType, 'text/xml'))) {
            $this->setHeader('Content-Type', 'text/xml');
            $this->setBody($dataObject->toXml());
        } else {
            $this->setBody($dataObject->toString());
        }

        return $this;
    }

    private function flushSessionBeforeTerminate(): void
    {
        if (\class_exists(\Weline\Framework\Session\Session::class, false)) {
            \Weline\Framework\Session\Session::flushRequestSessions();
        }
    }

    public function noRouter(int|string $code = 404, string $msg = ''): never
    {
        $this->flushSessionBeforeTerminate();

        $statusCode = \is_int($code) ? $code : (int)$code;
        if ($msg === '') {
            $msg = ErrorPageRenderer::defaultMessage($statusCode);
        }

        $eventData = ['code' => $statusCode, 'msg' => $msg];
        $this->getEvenManager()->dispatch('Weline_Framework_Http::http_response_no_router_before', $eventData);
        $statusCode = \is_int($eventData['code'] ?? $statusCode) ? (int)$eventData['code'] : $statusCode;
        $msg = (string)($eventData['msg'] ?? $msg);

        throw new NoRouterException($statusCode, $msg);
    }

    public function responseHttpCode(int $code = 200): never
    {
        $this->setHttpResponseCode($code);
        throw new ResponseTerminateException($this);
    }

    /**
     * @param array<string, string> $headers 随重定向异常携带的额外响应头。
     *   生产实证（D-FW-A 2026-11-28）：WLS 默认把**所有**重定向盖印为
     *   no-cache,no-store——对 SEO 反爬 canonical 301 而言，爬虫每次重爬都回源
     *   付整页探测成本（同 URL 最高 171 次）。语义正确的 301 必须允许调用方
     *   声明可缓存性；登录/鉴权类 302 不传参，行为完全不变。
     */
    public function redirect(string $url, int $code = 302, array $headers = []): never
    {
        $this->flushSessionBeforeTerminate();

        $redirectCount = ((int)\w_env('wls.redirect_count', 0)) + 1;
        \w_env_set('wls.redirect_count', (string)$redirectCount, 'Response redirect');
        \Weline\Framework\Env\WelineEnv::setServer('REDIRECT_COUNT', $redirectCount, 'Response redirect');
        $currentUri = \w_env('request.uri', '/');

        if ($redirectCount > 5) {
            w_log_warning("[Redirect Warning] Too many redirects: {$redirectCount}, current URI: {$currentUri}, redirect to: {$url}");
        }

        if ($redirectCount > 10) {
            w_log_error("[Redirect Error] Redirect loop detected! Stopping redirect. Current URI: {$currentUri}, Attempted redirect to: {$url}");
            throw new \RuntimeException("Redirect loop detected after {$redirectCount} redirects");
        }

        $data = new DataObject(['url' => $url, 'code' => $code]);
        $this->getEvenManager()->dispatch('Framework_Http::response_redirect_before', $data);
        $url = (string)$data->getData('url');
        $code = (int)$data->getData('code');

        $exception = new RedirectException($url, $code);
        foreach ($headers as $headerName => $headerValue) {
            $headerName = trim((string)$headerName);
            if ($headerName === '' || strtolower($headerName) === 'location') {
                continue;
            }
            $exception->setHeader($headerName, (string)$headerValue);
        }

        throw $exception;
    }

    public function renderJson(array $data): string
    {
        $this->setHeader('Content-Type', 'application/json; charset=utf-8');
        return self::encodeJson($data);
    }

    public function setHttpResponseCode(int $code): static
    {
        $this->getHeaderCollector()->setStatusCode($code);
        return $this;
    }

    /**
     * Alias used by Backend controllers (Config/Order/...).
     * Prefer setHttpResponseCode in new code; keep setCode for compatibility.
     */
    public function setCode(int $code): static
    {
        return $this->setHttpResponseCode($code);
    }

    public function setBody(string $body): static
    {
        // Storefront HTML is the one payload that must carry the global regions. This sits on
        // the response chokepoint because page HTML is produced by several pipelines
        // (compiled layout, solidified artefact, original-source fallback) and this is the
        // only point all of them pass through. No-op for anything that is not a full document.
        if (str_contains($body, '<head') && str_contains($body, '</body>')) {
            try {
                $body = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Runtime\GlobalRegionInjectorInterface::class)
                    ->ensure($body, 'frontend');
            } catch (\Throwable) {
            }
        }
        $this->body = $body;
        $this->telemetryPrepared = false;
        $this->titleLocaleProbeApplied = false;
        return $this;
    }

    public function markTelemetryPrepared(bool $prepared = true): static
    {
        $this->telemetryPrepared = $prepared;
        return $this;
    }

    public function emit(bool $terminate = true): void
    {
        $this->prepareForEmission();
        $this->enforceNonProductionHtmlEdgeNoStore();
        if ($this->body !== '') {
            $this->synchronizeContentLengthHeader();
        }

        if (!\headers_sent()) {
            $contentType = (string)($this->getHeader('Content-Type') ?? '');
            if (!\str_contains(\strtolower($contentType), 'text/event-stream')
                && $this->getHeader('Content-Length') === null) {
                $this->setHeader('Content-Length', (string)\strlen($this->body));
            }
            $this->getHeaderCollector()->emit(true);
        }

        if ($this->body !== '') {
            echo $this->body;
        }

        if ($terminate) {
            System::exit(0);
        }
    }

    public function toHttpString(bool $keepAlive = true): string
    {
        $this->prepareForEmission();
        $this->enforceNonProductionHtmlEdgeNoStore();
        if ($this->body !== '') {
            $this->synchronizeContentLengthHeader();
        }

        $statusCode = $this->getStatusCode();
        $statusText = self::getStatusText($statusCode);
        $response = "HTTP/1.1 {$statusCode} {$statusText}\r\n";

        foreach ($this->getHeaders() as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $headerValue) {
                    $response .= "{$name}: {$headerValue}\r\n";
                }
            } else {
                $response .= "{$name}: {$value}\r\n";
            }
        }

        foreach ($this->getCookies() as $cookie) {
            $response .= 'Set-Cookie: ' . $this->buildCookieString($cookie) . "\r\n";
        }

        $contentType = (string)($this->getHeader('Content-Type') ?? '');
        if (!\str_contains(\strtolower($contentType), 'text/event-stream')
            && $this->getHeader('Content-Length') === null) {
            $response .= 'Content-Length: ' . \strlen($this->body) . "\r\n";
        }

        if ($this->getHeader('Connection') === null) {
            $response .= 'Connection: ' . ($keepAlive ? 'keep-alive' : 'close') . "\r\n";
        }

        if ($this->getHeader('Server') === null) {
            $response .= 'Server: ' . self::SERVER_SIGNATURE . "\r\n";
        }

        if ($this->getHeader('X-Powered-By') === null
            && ResponseObservabilityPolicy::poweredByHeaderEnabled()) {
            $response .= 'X-Powered-By: WLS/' . self::SERVER_VERSION . ' PHP/' . \PHP_VERSION . "\r\n";
        }

        $response .= "\r\n";
        $response .= $this->body;

        return $response;
    }

    public function compress(string $acceptEncoding = ''): self
    {
        $this->ensureDocumentCspMetaApplied();

        if ($this->body === '' || \strlen($this->body) < 1024) {
            return $this;
        }

        if ($this->getHeader('Content-Encoding') !== null) {
            return $this;
        }

        $contentType = (string)($this->getHeader('Content-Type') ?? '');
        if (!ContentEncodingNegotiator::isCompressibleContentType($contentType)) {
            return $this;
        }

        // Prefer Brotli when the client accepts it; otherwise gzip.
        $encoding = ContentEncodingNegotiator::negotiate($acceptEncoding);
        if ($encoding === null) {
            return $this;
        }

        $compressed = ContentEncodingNegotiator::encode($this->body, $encoding);
        if ($compressed === null) {
            return $this;
        }

        $this->body = $compressed;
        $this->setHeader('Content-Encoding', $encoding);
        $this->setHeader('Content-Length', (string)\strlen($this->body));
        $this->ensureVaryAcceptEncoding();

        return $this;
    }

    private function ensureVaryAcceptEncoding(): void
    {
        $vary = $this->getHeader('Vary');
        $varyValue = \is_array($vary) ? \implode(', ', \array_map('strval', $vary)) : (string)($vary ?? '');
        if ($varyValue === '') {
            $this->setHeader('Vary', 'Accept-Encoding');
            return;
        }

        foreach (\array_map('trim', \explode(',', $varyValue)) as $part) {
            if (\strcasecmp($part, 'Accept-Encoding') === 0) {
                return;
            }
        }

        $this->setHeader('Vary', $varyValue . ', Accept-Encoding');
    }

    public function send(): never
    {
        $this->sendResponse();
    }

    public function sendResponse(): never
    {
        $this->flushSessionBeforeTerminate();
        throw new ResponseTerminateException($this);
    }

    public function download(string $file, string $name = '', bool $isDelete = false): never
    {
        if (!\is_file($file)) {
            Message::error(__('鏂囦欢涓嶅瓨鍦紒'));
            throw new NoRouterException(404, 'File not found');
        }

        throw new DownloadException($file, $name, $isDelete);
    }

    public function terminate(): ResponseTerminateException
    {
        return new ResponseTerminateException($this);
    }

    public function getHeaderCollectorInstance(): HeaderCollectorInterface
    {
        return $this->getHeaderCollector();
    }

    private static function encodeJson(mixed $data): string
    {
        $flags = \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE;
        if (\defined('JSON_PARTIAL_OUTPUT_ON_ERROR')) {
            $flags |= \JSON_PARTIAL_OUTPUT_ON_ERROR;
        }

        $json = \json_encode($data, $flags);
        if ($json !== false) {
            return $json;
        }

        $fallback = \json_encode(
            ['code' => 500, 'msg' => 'JSON encode failed', 'data' => []],
            \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $fallback !== false ? $fallback : '{}';
    }

    private static function detectContentType(string $content): string
    {
        $trimmed = \ltrim($content);

        if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[') {
            $decoded = \json_decode($content);
            if (\json_last_error() === \JSON_ERROR_NONE) {
                return 'application/json; charset=utf-8';
            }
        }

        if (\stripos($trimmed, '<!DOCTYPE') === 0 || \stripos($trimmed, '<html') !== false) {
            return 'text/html; charset=utf-8';
        }

        if (\preg_match('/<(div|span|p|a|img|table|form|ul|ol|li|h[1-6]|head|body|html|script|style)\b/i', $trimmed)) {
            return 'text/html; charset=utf-8';
        }

        if (\stripos($trimmed, '<?xml') === 0) {
            return 'application/xml; charset=utf-8';
        }

        return 'text/plain; charset=utf-8';
    }

    /**
     * HTML that is not an FPC HIT stays out of the shared edge when public
     * URL mode is off, so an uncached DEV render cannot be stored at Cloudflare.
     *
     * Publish mode does not veto FPC. A HIT already carries the coordinator's
     * CDN-Cache-Control; wiping it here made deploy=dev pages DYNAMIC forever
     * even though origin FPC had hit. Static URL shape stays with
     * DeployPublicUrlMode and is not decided in this method.
     */
    private function enforceNonProductionHtmlEdgeNoStore(): void
    {
        if ($this->isSharedFpcHit() || DeployPublicUrlMode::useProduction()) {
            return;
        }
        $contentType = \strtolower($this->headerScalar('Content-Type'));
        $looksLikeHtml = \str_contains($contentType, 'text/html')
            || ($contentType === '' && \preg_match('/^\s*(?:<!doctype\s+html|<html\b)/i', $this->body) === 1);
        if (!$looksLikeHtml) {
            return;
        }
        $this->setHeader('CDN-Cache-Control', 'no-store');
        $this->setHeader('Cloudflare-CDN-Cache-Control', 'no-store');
        $this->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
    }

    /**
     * Origin FPC HIT is eligible for the edge in both deploy modes.
     */
    private function isSharedFpcHit(): bool
    {
        foreach (['X-Weline-FPC', 'X-WLS-FPC-Status'] as $name) {
            if (\strtoupper($this->headerScalar($name)) === 'HIT') {
                return true;
            }
        }

        return false;
    }

    private function headerScalar(string $name): string
    {
        $value = $this->getHeader($name);
        if (\is_array($value)) {
            $value = $value[0] ?? '';
        }

        return \trim((string)($value ?? ''));
    }

    private function prepareForEmission(): void
    {
        // Title×locale probe is independent of telemetry prep — FPC HIT marks
        // telemetryPrepared early and must still emit observability headers.
        $this->applyTitleLocaleProbeIfNeeded();

        // Maintenance static HTML is byte-authority (WLS ServiceUnavailablePage +
        // FPM Interceptor). Skip storefront heal / pierce / CSP meta / panel bootstrap.
        $maintenanceHdr = $this->getHeader('X-Weline-Maintenance');
        if ($maintenanceHdr === '1' || $maintenanceHdr === 1) {
            $this->telemetryPrepared = true;

            return;
        }

        // Product-card CSS heal is independent of FPC publish: ?nocache / private
        // responses skip publishResponse and would otherwise ship cards without
        // data-weline-product-card-css (UA buttons + primary-link titles).
        $this->healStorefrontProductCardCssIfNeeded();
        // Storefront generation Cookie + Vary (Cookie header name only). Shared
        // FPC suppress still no-ops setCookie on shareable HIT shells.
        $this->applyStorefrontGenerationOutboundIfNeeded();
        // Dev auto-pierce client: stamp non-Url::getUrl links (category cards etc.).
        $this->injectFpcDevAutoPierceClientIfNeeded();
        // Ad-attribution linker: keep utm_*/gclid on same-origin internal links.
        $this->injectAdAttributionLinkerIfNeeded();

        if ($this->telemetryPrepared) {
            return;
        }

        try {
            $this->ensureDocumentCspMetaApplied();
            if ($this->shouldBroadcastTelemetryBeforeEmission()) {
                $preparedBody = TelemetryBroadcaster::broadcast(
                    $this->body,
                    $this->resolveRequestSafely(),
                    true
                );
                if ($preparedBody !== $this->body) {
                    $this->body = $preparedBody;
                    $this->synchronizeContentLengthHeader();
                }
            }
        } catch (\Throwable) {
            // Response decoration must never block the actual response emission.
        } finally {
            $this->telemetryPrepared = true;
        }
    }

    /**
     * Ensure canonical product-card CSS is present whenever the body already
     * contains storefront cards. Runs on every HTML emission (FPC MISS included).
     */
    private function healStorefrontProductCardCssIfNeeded(): void
    {
        try {
            if ($this->body === '' || \strncmp($this->body, 'WQB1', 4) === 0) {
                return;
            }
            if (!\str_contains($this->body, 'weline-product-card')
                && !\str_contains($this->body, 'data-testid="weline-product-card"')
                && !\str_contains($this->body, "data-testid='weline-product-card'")
            ) {
                return;
            }
            $healed = HtmlCacheAdmission::healStorefrontProductCardCss($this->body);
            if ($healed !== $this->body) {
                $this->body = $healed;
                $this->synchronizeContentLengthHeader();
            }
        } catch (\Throwable) {
            // Decoration must never block emission.
        }
    }

    private function applyStorefrontGenerationOutboundIfNeeded(): void
    {
        try {
            StorefrontGenerationOutbound::applyToResponse($this);
        } catch (\Throwable) {
            // Outbound decoration must never block emission.
        }
    }

    /**
     * When「链接自带签章」is on, stamp same-origin navigational links client-side.
     * Covers localizeHref / hardcoded paths that never hit Url::getUrl.
     */
    private function injectFpcDevAutoPierceClientIfNeeded(): void
    {
        try {
            if ($this->body === '' || \strncmp($this->body, 'WQB1', 4) === 0) {
                return;
            }
            if (!\str_contains($this->body, '</body>') && !\str_contains($this->body, '</BODY>')) {
                return;
            }
            $injected = FpcDevAutoPierceClientScript::injectIntoHtml($this->body);
            if ($injected !== $this->body) {
                $this->body = $injected;
                $this->synchronizeContentLengthHeader();
            }
        } catch (\Throwable) {
            // Decoration must never block emission.
        }
    }

    /**
     * Decorate same-origin navigational URLs with the inbound ad params
     * (utm_*, gclid, fbclid, …). Inert on pages without ad params.
     */
    private function injectAdAttributionLinkerIfNeeded(): void
    {
        try {
            if ($this->body === '' || \strncmp($this->body, 'WQB1', 4) === 0) {
                return;
            }
            if (\stripos($this->body, '</body>') === false) {
                return;
            }
            $injected = AdAttributionLinkerClientScript::injectIntoHtml($this->body);
            if ($injected !== $this->body) {
                $this->body = $injected;
                $this->synchronizeContentLengthHeader();
            }
        } catch (\Throwable) {
            // Decoration must never block emission.
        }
    }

    /**
     * Title × request-locale cross-talk probe (observability only).
     * Regex analysis runs only when TitleLocaleProbe::shouldEmit() is true.
     */
    private function applyTitleLocaleProbeIfNeeded(): void
    {
        if ($this->titleLocaleProbeApplied) {
            return;
        }
        try {
            if (!TitleLocaleProbe::shouldEmit()) {
                return;
            }
            if ($this->body === '' || \strncmp($this->body, 'WQB1', 4) === 0) {
                return;
            }
            // Cheap gate: look for <title in the document head region first.
            $headSample = \substr($this->body, 0, 16384);
            if (\stripos($headSample, '<title') === false
                && \stripos($this->body, '<title') === false
            ) {
                return;
            }

            $locale = $this->resolveRequestLocaleForTitleProbe();
            $uri = TitleLocaleProbe::armedRequestUri();
            if ($uri === '') {
                try {
                    $uri = (string)(WelineEnv::server('REQUEST_URI', '') ?? '');
                    if ($uri === '') {
                        $uri = (string)(WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '') ?? '');
                    }
                } catch (\Throwable) {
                }
            }
            if ($uri === '') {
                $uri = \Weline\Framework\Http\RequestUri::current();
            }
            $path = (string)(\parse_url($uri, PHP_URL_PATH) ?: $uri);
            $analysis = TitleLocaleProbe::analyze($this->body, $locale, $path);
            TitleLocaleProbe::applyToResponse($this, $analysis);
            $this->titleLocaleProbeApplied = true;
        } catch (\Throwable) {
            // Probe must never block emission.
        }
    }

    private function resolveRequestLocaleForTitleProbe(): string
    {
        // Prefer path locale from armed request URI — emission may run after State/Context reset.
        $armedUri = TitleLocaleProbe::armedRequestUri();
        if ($armedUri !== '') {
            $fromArmed = TitleLocaleProbe::localeFromRequestUri($armedUri);
            if ($fromArmed !== '') {
                return $fromArmed;
            }
        }

        try {
            $lang = \trim((string)WelineEnv::getLang());
            if ($lang !== '') {
                return $lang;
            }
        } catch (\Throwable) {
        }

        $uri = $armedUri;
        if ($uri === '') {
            try {
                $uri = (string)(WelineEnv::server('REQUEST_URI', '') ?? '');
                if ($uri === '') {
                    $uri = (string)(WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '') ?? '');
                }
            } catch (\Throwable) {
            }
        }
        if ($uri === '') {
            $uri = \Weline\Framework\Http\RequestUri::current();
        }

        return TitleLocaleProbe::localeFromRequestUri($uri);
    }

    /**
     * meta 交付：在发送前把当前 Scope CSP 写入 HTML head（FPC 明文路径同样受益）。
     * 已压缩正文跳过（依赖 FPC securityVariant 含 CSP digest 失效旧包）。
     */
    private function ensureDocumentCspMetaApplied(): void
    {
        if ($this->body === '' || $this->getHeader('Content-Encoding') !== null) {
            return;
        }

        // Published maintenance HTML (pub/errors/maintenance) is byte-authority for
        // WLS ServiceUnavailablePage and FPM MaintenanceInterceptor — do not inject
        // CSP meta or FPM/WLS bodies diverge.
        $maintenanceHdr = $this->getHeader('X-Weline-Maintenance');
        if ($maintenanceHdr === '1' || $maintenanceHdr === 1) {
            return;
        }

        // Never rewrite binary query-bin packets. WQB1 payloads often embed preview HTML
        // strings; mistaking them for documents prepends CSP <meta> and breaks magic.
        if (\strncmp($this->body, 'WQB1', 4) === 0) {
            return;
        }

        $contentType = \strtolower((string)($this->getHeader('Content-Type') ?? ''));
        if ($contentType !== ''
            && (\str_contains($contentType, 'weline-query-bin')
                || \str_contains($contentType, 'octet-stream')
                || \str_contains($contentType, 'application/octet-stream'))
        ) {
            return;
        }

        $looksHtml = $contentType === ''
            || \str_contains($contentType, 'text/html')
            || \str_contains($contentType, 'application/xhtml');
        if (!$looksHtml) {
            return;
        }
        if ($contentType === ''
            && \preg_match('/<html\b/i', \substr($this->body, 0, 4096)) !== 1
        ) {
            return;
        }

        try {
            $service = new Security\SecurityHeaderPolicyService();
            if (!$service->isMetaDelivery()) {
                return;
            }
            $updated = $service->ensureDocumentCspMeta($this->body);
            if ($updated !== $this->body) {
                $this->body = $updated;
                $this->synchronizeContentLengthHeader();
            }
        } catch (\Throwable) {
            // CSP decoration must never block emission.
        }
    }

    private function shouldBroadcastTelemetryBeforeEmission(): bool
    {
        if ($this->body === '') {
            return false;
        }

        if ($this->getHeader('Content-Encoding') !== null) {
            return false;
        }

        $contentType = \strtolower((string)($this->getHeader('Content-Type') ?? ''));
        if (\str_contains($contentType, 'text/event-stream')) {
            return false;
        }

        if ($contentType !== '') {
            return \str_contains($contentType, 'text/html');
        }

        return \str_contains(\strtolower(self::detectContentType($this->body)), 'text/html');
    }

    private function synchronizeContentLengthHeader(): void
    {
        $contentType = \strtolower((string)($this->getHeader('Content-Type') ?? ''));
        if (\str_contains($contentType, 'text/event-stream')) {
            return;
        }

        if ($this->getHeader('Content-Length') !== null) {
            $this->setHeader('Content-Length', (string)\strlen($this->body));
        }
    }

    private function resolveRequestSafely(): ?Request
    {
        try {
            $request = ObjectManager::getInstance(Request::class);
            return $request instanceof Request ? $request : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildCookieString(array $cookie): string
    {
        $parts = [\urlencode($cookie['name']) . '=' . \urlencode($cookie['value'])];

        if (isset($cookie['expire']) && $cookie['expire'] !== 0) {
            $parts[] = 'Expires=' . \gmdate('D, d M Y H:i:s T', $cookie['expire']);
        }
        if (!empty($cookie['path'])) {
            $parts[] = 'Path=' . $cookie['path'];
        }
        if (!empty($cookie['domain'])) {
            $parts[] = 'Domain=' . $cookie['domain'];
        }
        if (!empty($cookie['secure'])) {
            $parts[] = 'Secure';
        }
        if (!empty($cookie['httpOnly'])) {
            $parts[] = 'HttpOnly';
        }
        if (!empty($cookie['sameSite'])) {
            $parts[] = 'SameSite=' . $cookie['sameSite'];
        }

        return \implode('; ', $parts);
    }

    private static function getStatusText(int $code): string
    {
        static $statusTexts = [
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            303 => 'See Other',
            304 => 'Not Modified',
            307 => 'Temporary Redirect',
            308 => 'Permanent Redirect',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            413 => 'Request Entity Too Large',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
        ];

        return $statusTexts[$code] ?? 'Unknown';
    }
}
