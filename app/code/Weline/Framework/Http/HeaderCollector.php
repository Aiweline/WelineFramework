<?php
declare(strict_types=1);

namespace Weline\Framework\Http;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\StateManager;

class HeaderCollector implements HeaderCollectorInterface
{
    private static ?HeaderCollector $instance = null;

    /** @var \WeakMap<\Fiber, HeaderCollector>|null */
    private static ?\WeakMap $fiberInstances = null;

    private array $headers = [];

    private array $cookies = [];

    private int $statusCode = 200;

    private bool $statusCodeExplicitlySet = false;

    private function __construct(bool $registerReset = true)
    {
        if ($registerReset) {
            StateManager::registerResetCallback('header_collector', function (): void {
                self::reset();
            });
        }
    }

    public static function getInstance(): HeaderCollector
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber !== null) {
            self::$fiberInstances ??= FiberTeardown::registerStore(new \WeakMap());
            if (!isset(self::$fiberInstances[$fiber])) {
                self::$fiberInstances[$fiber] = new self();
            }

            return self::$fiberInstances[$fiber];
        }

        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function createDetached(): HeaderCollector
    {
        return new self(false);
    }

    public static function reset(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber !== null) {
            if (self::$fiberInstances !== null && isset(self::$fiberInstances[$fiber])) {
                self::clearCollector(self::$fiberInstances[$fiber]);
            }
            return;
        }

        if (self::$instance !== null) {
            self::clearCollector(self::$instance);
        }
    }

    /**
     * Drop the collector owned by an explicit Fiber at request teardown.
     */
    public static function clearForFiber(\Fiber $fiber): void
    {
        if (self::$fiberInstances !== null && isset(self::$fiberInstances[$fiber])) {
            unset(self::$fiberInstances[$fiber]);
        }
    }

    public function setHeader(string $name, string $value, bool $replace = true): static
    {
        $normalizedName = $this->normalizeHeaderName($name);

        if ($replace || !isset($this->headers[$normalizedName])) {
            $this->headers[$normalizedName] = $value;
        } elseif (\is_array($this->headers[$normalizedName])) {
            $this->headers[$normalizedName][] = $value;
        } else {
            $this->headers[$normalizedName] = [$this->headers[$normalizedName], $value];
        }

        return $this;
    }

    public function setHeaders(array $headers, bool $replace = true): static
    {
        foreach ($headers as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $headerValue) {
                    $this->setHeader((string)$name, (string)$headerValue, false);
                }
                continue;
            }
            $this->setHeader((string)$name, (string)$value, $replace);
        }

        return $this;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHeader(string $name): string|array|null
    {
        $normalizedName = $this->normalizeHeaderName($name);
        return $this->headers[$normalizedName] ?? null;
    }

    public function hasHeader(string $name): bool
    {
        $normalizedName = $this->normalizeHeaderName($name);
        return isset($this->headers[$normalizedName]);
    }

    public function removeHeader(string $name): static
    {
        $normalizedName = $this->normalizeHeaderName($name);
        unset($this->headers[$normalizedName]);
        return $this;
    }

    public function clearHeaders(): static
    {
        $this->headers = [];
        return $this;
    }

    public function setStatusCode(int $code): static
    {
        $this->statusCode = $code;
        $this->statusCodeExplicitlySet = true;
        return $this;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function hasExplicitStatusCode(): bool
    {
        return $this->statusCodeExplicitlySet;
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
        // Shared anonymous FPC shell (HIT / build / homepage prime): never queue Set-Cookie.
        if (\class_exists(\Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress::class, false)
            || \class_exists(\Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress::class)
        ) {
            if (\Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress::isArmed()) {
                return $this;
            }
        }

        $originalName = \trim($name);
        // Cookie name/Path isolation is contributed by modules via CookieScope
        // event. Protocol cookies keep Path=/ and the exact wire name.
        $protocolCookie = CookieScope::isProtocolCookie($originalName);
        $crossWebsiteScoped = false;
        if ($protocolCookie) {
            $name = $originalName;
            $path = '/';
            $domain = '';
        } else {
            // Already-scoped names from another website jar (e.g. expire
            // WELINE_SESSID_w0 while CookieScope is _w544) must stay exact.
            // Remapping them onto the active suffix then treating the source
            // name as a "legacy alias" wipes the admin login cookie.
            $policy = CookieScope::policy();
            $activeSuffix = (string)($policy['name_suffix'] ?? '');
            $suffixPattern = (string)($policy['name_suffix_pattern'] ?? '');
            if (
                $activeSuffix !== ''
                && $suffixPattern !== ''
                && @\preg_match($suffixPattern, $originalName) === 1
                && !\str_ends_with($originalName, $activeSuffix)
            ) {
                $name = $originalName;
                $path = '/';
                $crossWebsiteScoped = true;
            } else {
                $name = CookieScope::qualifyName($originalName);
                $path = CookieScope::resolvePath($path);
            }
        }

        // TASK-P1D-001 / TEST-SEC-08：HTTPS 下强制 Secure，禁止明文 Cookie。
        if (!$secure && $this->isHttpsTransport()) {
            $secure = true;
        }
        // __Host- cookies are rejected unless Secure is set.
        if (\str_starts_with($originalName, '__Host-') || \str_starts_with($originalName, '__Secure-')) {
            $secure = true;
        }
        $sameSite = \trim($sameSite);
        if ($sameSite === '') {
            $sameSite = 'Lax';
        }

        // Expire legacy unscoped aliases (Path=/) only when the browser still
        // carries that exact name. Blind Expire doubles Set-Cookie on clean jars
        // (WELINE_*_w0 write + empty WELINE_* delete) with no migration value.
        // Cross-website exact writes must not expire sibling _wN jars.
        if (!$protocolCookie && !$crossWebsiteScoped && CookieScope::shouldExpireUnscopedAliases()) {
            foreach (self::legacyCookieAliases($originalName, $name) as $legacyName) {
                if (!self::requestCarriesCookieName($legacyName)) {
                    continue;
                }
                $legacyKey = $this->getCookieStorageKey($legacyName, '/', $domain);
                $this->cookies[$legacyKey] = [
                    'name' => $legacyName,
                    'value' => '',
                    'expire' => \time() - 42000,
                    'path' => '/',
                    'domain' => $domain,
                    'secure' => $secure,
                    'httpOnly' => $httpOnly,
                    'sameSite' => $sameSite,
                ];
            }
        }

        $storageKey = $this->getCookieStorageKey($name, $path, $domain);
        $this->cookies[$storageKey] = [
            'name' => $name,
            'value' => $value,
            'expire' => $expire,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httpOnly' => $httpOnly,
            'sameSite' => $sameSite,
        ];
        return $this;
    }

    /**
     * True when the inbound Cookie header (or request Context bag) includes
     * this exact wire name — used to skip speculative legacy Expire headers.
     */
    private static function requestCarriesCookieName(string $name): bool
    {
        $name = \trim($name);
        if ($name === '') {
            return false;
        }

        try {
            $context = \Weline\Framework\Context::getCurrent();
            if ($context !== null) {
                $all = $context->cookie();
                if (\is_array($all) && \array_key_exists($name, $all)) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return \Weline\Framework\Env\WelineEnv::hasInboundCookie($name);
    }

    /**
     * @return list<string>
     */
    private static function legacyCookieAliases(string $originalName, string $qualifiedName): array
    {
        $aliases = [];
        // Remapping WELINE_SESSID_w0 → WELINE_SESSID_w544 must not list _w0 as a
        // legacy alias; that is a sibling website jar, not an unscoped leftover.
        $originalAlreadyWebsiteScoped = $originalName !== ''
            && \preg_match('/_w\d+$/D', $originalName) === 1;
        if ($originalName !== '' && $originalName !== $qualifiedName && !$originalAlreadyWebsiteScoped) {
            $aliases[] = $originalName;
        }

        if (\preg_match('/^(.*)_w\d+$/', $qualifiedName, $match) === 1) {
            $withoutWebsite = (string)$match[1];
            if ($withoutWebsite !== '' && $withoutWebsite !== $qualifiedName) {
                $aliases[] = $withoutWebsite;
            }
            // WELINE_SESSID_27152 → also expire WELINE_SESSID
            if (\preg_match('/^(.*)_([1-9]\d{1,4})$/', $withoutWebsite, $portMatch) === 1) {
                $port = (int)$portMatch[2];
                if ($port > 443 && $port <= 65535) {
                    $aliases[] = (string)$portMatch[1];
                }
            }
        }

        return \array_values(\array_unique(\array_filter(
            $aliases,
            static function (string $alias) use ($qualifiedName): bool {
                if ($alias === '' || $alias === $qualifiedName) {
                    return false;
                }
                // Never expire a different website-scoped jar as "legacy".
                if (\preg_match('/_w\d+$/D', $alias) === 1 && $alias !== $qualifiedName) {
                    return false;
                }

                return true;
            }
        )));
    }

    private function isHttpsTransport(): bool
    {
        try {
            if (\function_exists('w_env')) {
                $flag = \strtolower(\trim((string)\w_env('server.https', '')));
                if ($flag === 'on' || $flag === '1' || $flag === 'true') {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        $https = (string)(WelineEnv::server('HTTPS', '') ?? '');
        if ($https !== '' && \strtolower($https) !== 'off') {
            return true;
        }
        $proto = \strtolower((string)(WelineEnv::server('HTTP_X_FORWARDED_PROTO', '') ?? ''));

        return $proto === 'https';
    }

    public function removeCookie(string $name): static
    {
        unset($this->cookies[$name]);
        foreach ($this->cookies as $key => $cookie) {
            if (($cookie['name'] ?? '') === $name) {
                unset($this->cookies[$key]);
            }
        }
        return $this;
    }

    public function clearCookies(): static
    {
        $this->cookies = [];

        return $this;
    }

    public function getCookies(): array
    {
        return $this->cookies;
    }

    /**
     * Format pending cookies as raw Set-Cookie header lines (no "Set-Cookie:" prefix).
     *
     * Used by SSE writers that emit HTTP headers directly on the WLS socket and
     * therefore cannot rely on the Worker merging HeaderCollector cookies after
     * the response has already started.
     *
     * @return list<string>
     */
    public function formatSetCookieHeaderLines(): array
    {
        $lines = [];
        foreach ($this->cookies as $cookie) {
            if (!\is_array($cookie)) {
                continue;
            }
            $name = \trim((string)($cookie['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            [$sameSite, $partitioned] = $this->normalizeSameSiteAttributes($cookie);
            $parts = [\rawurlencode($name) . '=' . \rawurlencode((string)($cookie['value'] ?? ''))];
            if (($cookie['expire'] ?? 0) !== 0) {
                $parts[] = 'Expires=' . \gmdate('D, d M Y H:i:s T', (int)$cookie['expire']);
            }
            if (($cookie['path'] ?? '') !== '') {
                $parts[] = 'Path=' . $cookie['path'];
            }
            if (($cookie['domain'] ?? '') !== '') {
                $parts[] = 'Domain=' . $cookie['domain'];
            }
            if (!empty($cookie['secure'])) {
                $parts[] = 'Secure';
            }
            if (!empty($cookie['httpOnly'])) {
                $parts[] = 'HttpOnly';
            }
            if ($sameSite !== '') {
                $parts[] = 'SameSite=' . $sameSite;
            }
            if ($partitioned) {
                $parts[] = 'Partitioned';
            }
            $lines[] = \implode('; ', $parts);
        }

        return $lines;
    }

    public function captureState(): array
    {
        return [
            'headers' => $this->headers,
            'cookies' => $this->cookies,
            'status_code' => $this->statusCode,
            'status_code_explicit' => $this->statusCodeExplicitlySet,
        ];
    }

    public function restoreState(array $state): static
    {
        $this->headers = \is_array($state['headers'] ?? null) ? $state['headers'] : [];
        $this->cookies = \is_array($state['cookies'] ?? null) ? $state['cookies'] : [];
        $this->statusCode = (int)($state['status_code'] ?? 200);
        $this->statusCodeExplicitlySet = (bool)($state['status_code_explicit'] ?? false);

        return $this;
    }

    public function emit(bool $sendStatusCode = true): void
    {
        if (\headers_sent()) {
            return;
        }

        if ($sendStatusCode && $this->statusCode !== 200) {
            \http_response_code($this->statusCode);
        }

        foreach ($this->headers as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $headerValue) {
                    \header("{$name}: {$headerValue}", false);
                }
            } else {
                \header("{$name}: {$value}");
            }
        }

        foreach ($this->cookies as $cookie) {
            [$sameSite, $partitioned] = $this->normalizeSameSiteAttributes($cookie);
            if ($partitioned) {
                $parts = [\rawurlencode((string)$cookie['name']) . '=' . \rawurlencode((string)$cookie['value'])];
                if (($cookie['expire'] ?? 0) !== 0) {
                    $parts[] = 'Expires=' . \gmdate('D, d M Y H:i:s T', (int)$cookie['expire']);
                }
                if (($cookie['path'] ?? '') !== '') {
                    $parts[] = 'Path=' . $cookie['path'];
                }
                if (($cookie['domain'] ?? '') !== '') {
                    $parts[] = 'Domain=' . $cookie['domain'];
                }
                if (!empty($cookie['secure'])) {
                    $parts[] = 'Secure';
                }
                if (!empty($cookie['httpOnly'])) {
                    $parts[] = 'HttpOnly';
                }
                if ($sameSite !== '') {
                    $parts[] = 'SameSite=' . $sameSite;
                }
                $parts[] = 'Partitioned';
                \header('Set-Cookie: ' . \implode('; ', $parts), false);
                continue;
            }

            \setcookie(
                $cookie['name'],
                $cookie['value'],
                [
                    'expires' => $cookie['expire'],
                    'path' => $cookie['path'],
                    'domain' => $cookie['domain'],
                    'secure' => $cookie['secure'],
                    'httponly' => $cookie['httpOnly'],
                    'samesite' => $sameSite !== '' ? $sameSite : 'Lax',
                ]
            );
        }
    }

    public function toHttpHeaderString(): string
    {
        $statusText = $this->getStatusText($this->statusCode);
        $headerString = "HTTP/1.1 {$this->statusCode} {$statusText}\r\n";

        foreach ($this->headers as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $headerValue) {
                    $headerString .= "{$name}: {$headerValue}\r\n";
                }
            } else {
                $headerString .= "{$name}: {$value}\r\n";
            }
        }

        foreach ($this->cookies as $cookie) {
            $headerString .= 'Set-Cookie: ' . $this->buildCookieString($cookie) . "\r\n";
        }

        return $headerString;
    }

    private function buildCookieString(array $cookie): string
    {
        $parts = [\urlencode($cookie['name']) . '=' . \urlencode($cookie['value'])];

        if (($cookie['expire'] ?? 0) !== 0) {
            $parts[] = 'Expires=' . \gmdate('D, d M Y H:i:s T', (int)$cookie['expire']);
        }
        if (($cookie['path'] ?? '') !== '') {
            $parts[] = 'Path=' . $cookie['path'];
        }
        if (($cookie['domain'] ?? '') !== '') {
            $parts[] = 'Domain=' . $cookie['domain'];
        }
        if (!empty($cookie['secure'])) {
            $parts[] = 'Secure';
        }
        if (!empty($cookie['httpOnly'])) {
            $parts[] = 'HttpOnly';
        }
        [$sameSite, $partitioned] = $this->normalizeSameSiteAttributes($cookie);
        if ($sameSite !== '') {
            $parts[] = 'SameSite=' . $sameSite;
        }
        if ($partitioned) {
            $parts[] = 'Partitioned';
        }

        return \implode('; ', $parts);
    }

    /**
     * @return array{0:string,1:bool}
     */
    private function normalizeSameSiteAttributes(array $cookie): array
    {
        $sameSite = \trim((string)($cookie['sameSite'] ?? ''));
        $partitioned = !empty($cookie['partitioned']);
        if ($sameSite !== '' && \preg_match('/^none\s*;\s*partitioned$/i', $sameSite) === 1) {
            return ['None', true];
        }
        if ($sameSite !== '' && \stripos($sameSite, 'Partitioned') !== false) {
            return ['None', true];
        }

        return [$sameSite, $partitioned];
    }

    private function getCookieStorageKey(string $name, string $path, string $domain): string
    {
        foreach ($this->cookies as $key => $cookie) {
            if (
                ($cookie['name'] ?? '') === $name
                && ($cookie['path'] ?? '/') === $path
                && ($cookie['domain'] ?? '') === $domain
            ) {
                return (string)$key;
            }
        }

        if (!isset($this->cookies[$name])) {
            return $name;
        }

        return $name . '#' . \sha1($path . "\0" . $domain);
    }

    private function normalizeHeaderName(string $name): string
    {
        return \str_replace(' ', '-', \ucwords(\str_replace('-', ' ', \strtolower($name))));
    }

    private static function clearCollector(HeaderCollector $collector): void
    {
        $collector->headers = [];
        $collector->cookies = [];
        $collector->statusCode = 200;
        $collector->statusCodeExplicitlySet = false;
    }

    private function getStatusText(int $code): string
    {
        static $statusTexts = [
            100 => 'Continue',
            101 => 'Switching Protocols',
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            206 => 'Partial Content',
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
            408 => 'Request Timeout',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
        ];

        return $statusTexts[$code] ?? 'Unknown';
    }
}
