<?php

declare(strict_types=1);

namespace Weline\Captcha\Service;

use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\ConfigReader;

final class CaptchaConfig
{
    public const MODULE = 'Weline_Captcha';
    public const AREA = ConfigReader::area_BACKEND;

    public function __construct(private readonly ConfigReader $config)
    {
    }

    public function enabled(): bool
    {
        // Compatibility facade: unified form verification is mandatory.
        return true;
    }

    public function googleEnabled(): bool
    {
        return $this->boolean('captcha/google/enabled', true);
    }

    public function googleProjectId(): string
    {
        return $this->string('captcha/google/project_id');
    }

    public function googleSiteKey(): string
    {
        return $this->string('captcha/google/site_key');
    }

    public function googleApiKey(): string
    {
        return $this->string('captcha/google/api_key');
    }

    /**
     * Google Cloud API keys usually start with "AIza". Site keys usually start with "6L".
     * Merchants often paste Site Key into the API Key field; Google then returns
     * "API key not valid".
     */
    public function googleApiKeyLooksLikeSiteKey(): bool
    {
        $apiKey = $this->googleApiKey();
        if ($apiKey === '') {
            return false;
        }
        if (\str_starts_with($apiKey, 'AIza')) {
            return false;
        }

        return \str_starts_with($apiKey, '6L');
    }

    public function googleAccessToken(): string
    {
        return $this->string('captcha/google/access_token');
    }

    public function googleRefreshToken(): string
    {
        return $this->string('captcha/google/refresh_token');
    }

    public function googleClientId(): string
    {
        return $this->string('captcha/google/oauth_client_id');
    }

    public function googleClientSecret(): string
    {
        return $this->string('captcha/google/oauth_client_secret');
    }

    public function scoreThreshold(): float
    {
        return \max(0.0, \min(1.0, (float)$this->config->get(
            'captcha/google/score_threshold',
            self::MODULE,
            self::AREA,
            0.5,
        )));
    }

    public function tokenMaxAge(): int
    {
        return \max(30, \min(600, (int)$this->config->get(
            'captcha/google/token_max_age',
            self::MODULE,
            self::AREA,
            120,
        )));
    }

    /** @return list<string> */
    public function allowedDomains(): array
    {
        $raw = $this->string('captcha/google/allowed_domains');
        $parts = \preg_split('/[\s,;]+/', \strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $domains = [];
        foreach ($parts as $part) {
            $domain = \trim($part, ". \t\n\r\0\x0B");
            if ($domain !== '' && \preg_match('/\A(?:\*\.)?[a-z0-9.-]+\z/D', $domain) === 1) {
                $domains[$domain] = true;
            }
        }
        return \array_keys($domains);
    }

    /**
     * Verify Google key domain binding from server side (cached). grecaptcha.enterprise.ready()
     * fires even when the key rejects the domain; the failure only surfaces as an opaque empty
     * Error on execute(). Probing Google's anchor HTML avoids a broken Google flash followed by
     * a degraded first form submit. Positive TTL 1h, negative TTL 120s; network errors fail open.
     */
    public function isGoogleDomainValidForHost(array $server): bool
    {
        $siteKey = $this->googleSiteKey();
        if ($siteKey === '') {
            return false;
        }
        $rawHost = \strtolower(\trim((string)($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? '')));
        if ($rawHost === '') {
            return false;
        }
        $parsed = \parse_url('http://' . \ltrim($rawHost, '/'));
        $host = \strtolower((string)($parsed['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        $forwarded = \explode(',', \strtolower(\trim((string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))));
        $forwardedProto = \trim((string)($forwarded[0] ?? ''));
        $isHttps = $forwardedProto !== ''
            ? $forwardedProto === 'https'
            : ((!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') || (int)($server['SERVER_PORT'] ?? 80) === 443);
        $scheme = $isHttps ? 'https' : 'http';
        $defaultPort = $isHttps ? 443 : 80;
        $port = isset($parsed['port']) ? (int)$parsed['port'] : $defaultPort;
        if ($port <= 0) {
            $port = $defaultPort;
        }
        $origin = $scheme . '://' . $host . ':' . $port;
        // reCAPTCHA's co parameter uses '.' in place of base64 '=' padding.
        $co = \strtr(\base64_encode($origin), '=', '.');

        $cacheKey = 'google_domain_ok:' . \md5($siteKey . '|' . $origin);
        try {
            $cached = \w_cache('captcha_domain_probe')->getCustom($cacheKey);
            if (\is_bool($cached)) {
                return $cached;
            }
            if ($cached === '1' || $cached === '0') {
                return $cached === '1';
            }
        } catch (\Throwable $e) {
            // Cache miss/unavailable: probe directly.
        }

        $url = 'https://www.google.com/recaptcha/enterprise/anchor?ar=1&k=' . \rawurlencode($siteKey)
            . '&co=' . \rawurlencode($co) . '&hl=en&size=invisible';
        $referer = $scheme . '://' . $host . '/';
        try {
            [$html, $status] = $this->fetchAnchorOnce($url, $referer, true);
            if ($status !== 200 || !\is_string($html) || $html === '') {
                // Configured proxy (often a local 127.0.0.1 tunnel) may be down; retry direct.
                [$html, $status] = $this->fetchAnchorOnce($url, $referer, false);
            }
        } catch (\Throwable $e) {
            return true;
        }

        if (!\is_string($html) || $status !== 200 || $html === '') {
            return true;
        }

        $invalid = \str_contains($html, 'Invalid domain for site key')
            || \str_contains($html, 'Invalid site key')
            || \str_contains($html, 'Invalid key type');
        try {
            \w_cache('captcha_domain_probe')->setCustom($cacheKey, !$invalid ? '1' : '0', $invalid ? 120 : 3600);
        } catch (\Throwable $e) {
            // Non-fatal cache write failure.
        }
        if ($invalid) {
            \w_log_warning(
                'Google reCAPTCHA Enterprise key does not allow this host; using fallback until domain added in Google Cloud',
                ['host' => $host, 'origin' => $origin, 'site_key_prefix' => \substr($siteKey, 0, 8)],
                'captcha'
            );
        }
        return !$invalid;
    }

    /** @return array{0:string|false,1:int} */
    private function fetchAnchorOnce(string $url, string $referer, bool $useProxy): array
    {
        $ch = \curl_init($url);
        if ($ch === false) {
            return [false, 0];
        }
        \curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Referer: ' . $referer,
                'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            ],
        ]);
        if ($useProxy) {
            \Weline\Captcha\Service\CaptchaOutboundProxy::apply($ch);
        }
        $html = \curl_exec($ch);
        $status = (int)\curl_getinfo($ch, CURLINFO_HTTP_CODE);
        \curl_close($ch);
        return [$html, $status];
    }

    /**
     * Manual allowlist + host domains contributed by Websites via Weline_Captcha::domains::collect.
     *
     * @return list<string>
     */
    public function resolvedAllowedDomains(): array
    {
        $domains = $this->allowedDomains();
        try {
            $data = new DataObject(['domains' => $domains]);
            ObjectManager::getInstance(EventsManager::class)->dispatch('Weline_Captcha::domains::collect', $data);
            $collected = $data->getData('domains');
            if (\is_array($collected)) {
                $domains = \array_merge($domains, $collected);
            }
        } catch (\Throwable $e) {
            // Event subsystem unavailable (early bootstrap/CLI edge): keep manual allowlist.
        }
        $out = [];
        foreach ($domains as $domain) {
            $domain = \strtolower(\trim((string)$domain, ". \t\n\r\0\x0B"));
            if ($domain !== '' && \preg_match('/\A(?:\*\.)?[a-z0-9.-]+\z/D', $domain) === 1) {
                $out[$domain] = true;
            }
        }
        return \array_keys($out);
    }

    /**
     * Shared host matcher for both routing and post-assessment verification.
     * Empty effective allowlist → current request host only; non-wildcard rules cover
     * their subdomains (Google key domain semantics); `*.example.com` matches subdomains.
     */
    public function isAllowedDomainHost(string $host): bool
    {
        $host = \strtolower(\trim($host));
        if ($host === '') {
            return false;
        }
        $host = \trim((string)\parse_url('http://' . \ltrim($host, '/'), PHP_URL_HOST), '.');
        if ($host === '') {
            return false;
        }
        $bare = \str_starts_with($host, 'www.') ? \substr($host, 4) : $host;
        $allowed = $this->resolvedAllowedDomains();
        if ($allowed === []) {
            return true;
        }
        foreach ($allowed as $rule) {
            $rule = \strtolower(\trim($rule));
            if ($rule === '' || $rule === '*') {
                continue;
            }
            if (\str_starts_with($rule, '*.')) {
                if (\str_ends_with($host, \substr($rule, 1))) {
                    return true;
                }
                continue;
            }
            $ruleBare = \str_starts_with($rule, 'www.') ? \substr($rule, 4) : $rule;
            if ($bare === $ruleBare || \str_ends_with($bare, '.' . $ruleBare)) {
                return true;
            }
        }
        return false;
    }

    public function isGoogleReady(): bool
    {
        if ($this->googleProjectId() === '' || $this->googleSiteKey() === '') {
            return false;
        }
        // This key is host-bound. Blank manual allowlist (allowedDomains() === []) uses
        // Websites-collected domains; when both are empty, allow current request host
        // only (isAllowedDomainHost enforces the host binding at route & verify time).
        if ($this->allowedDomains() === [] && $this->resolvedAllowedDomains() === []) {
            $reqHost = \strtolower(\trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
            if ($reqHost === '') {
                return false;
            }
        }
        // OAuth bearer/refresh can authenticate assessments without an API key.
        if ($this->googleAccessToken() !== '' || $this->googleRefreshToken() !== '') {
            return true;
        }
        $apiKey = $this->googleApiKey();
        if ($apiKey === '') {
            return false;
        }
        // Site-key-shaped values (6L…) are never valid Cloud API keys (AIza…).
        // Always not-ready → Router falls back to local/Tencent (DEV and production).
        // createAssessment still rejects 6L if Google is forced somehow.
        if ($this->googleApiKeyLooksLikeSiteKey()) {
            return false;
        }

        return true;
    }

    public function tencentEnabled(): bool
    {
        return $this->boolean('captcha/tencent/enabled', true);
    }

    public function tencentAppId(): string
    {
        return $this->string('captcha/tencent/app_id');
    }

    public function tencentAppSecretKey(): string
    {
        return $this->string('captcha/tencent/app_secret_key');
    }

    public function isTencentReady(): bool
    {
        return $this->tencentEnabled()
            && $this->tencentAppId() !== ''
            && $this->tencentAppSecretKey() !== '';
    }

    /** @return list<string> */
    public function chinaCodes(): array
    {
        return $this->countryCodeList('captcha/routing/china_codes', ['CN']);
    }

    public function chinaDefaultProvider(): string
    {
        return $this->providerCode('captcha/routing/china_default', CaptchaProviderRouter::TENCENT);
    }

    public function worldDefaultProvider(): string
    {
        return $this->providerCode('captcha/routing/world_default', CaptchaProviderRouter::GOOGLE);
    }

    public function unknownDefaultProvider(): string
    {
        return $this->providerCode('captcha/routing/unknown_default', CaptchaProviderRouter::GOOGLE);
    }

    /**
     * @return array<string, string> ISO2 => provider
     */
    public function countryOverrides(): array
    {
        $raw = $this->string('captcha/routing/country_overrides');
        if ($raw === '') {
            return [];
        }
        $map = [];
        foreach (\preg_split('/\R/', $raw) ?: [] as $line) {
            $line = \trim((string)$line);
            if ($line === '' || \str_starts_with($line, '#')) {
                continue;
            }
            if (!\str_contains($line, '=')) {
                continue;
            }
            [$country, $provider] = \array_map('trim', \explode('=', $line, 2));
            $country = \strtoupper($country);
            $provider = \strtolower($provider);
            if (\preg_match('/\A[A-Z]{2}\z/D', $country) !== 1) {
                continue;
            }
            if (!\in_array($provider, CaptchaProviderRouter::KNOWN_PROVIDERS, true)) {
                continue;
            }
            $map[$country] = $provider;
        }
        return $map;
    }

    /** @return list<string> */
    public function fallbackChain(): array
    {
        $raw = $this->string('captcha/routing/fallback_chain');
        if ($raw === '') {
            return [
                CaptchaProviderRouter::TENCENT,
                CaptchaProviderRouter::GOOGLE,
                CaptchaProviderRouter::LOCAL,
            ];
        }
        // Select UI encodes ordered chains with "+" to avoid options CSV collisions.
        $raw = \str_replace('+', ',', $raw);
        $chain = [];
        foreach (\preg_split('/[\s,;]+/', \strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $code) {
            if (\in_array($code, CaptchaProviderRouter::KNOWN_PROVIDERS, true)) {
                $chain[] = $code;
            }
        }
        if ($chain === []) {
            return [
                CaptchaProviderRouter::TENCENT,
                CaptchaProviderRouter::GOOGLE,
                CaptchaProviderRouter::LOCAL,
            ];
        }
        return $chain;
    }

    public function allowLocalDegrade(): bool
    {
        return $this->boolean('captcha/routing/allow_local_degrade', true);
    }

    /** @return list<string> */
    public function geoHeaders(): array
    {
        $raw = $this->string('captcha/routing/geo_headers');
        if ($raw === '') {
            return [
                'CF-IPCountry',
                'CloudFront-Viewer-Country',
                'X-Country-Code',
                'X-Geo-Country',
            ];
        }
        $headers = [];
        foreach (\preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $header) {
            $header = \trim($header);
            if ($header !== '' && \preg_match('/\A[A-Za-z0-9_-]+\z/D', $header) === 1) {
                $headers[] = $header;
            }
        }
        return $headers !== [] ? $headers : [
            'CF-IPCountry',
            'CloudFront-Viewer-Country',
            'X-Country-Code',
            'X-Geo-Country',
        ];
    }

    private function providerCode(string $key, string $default): string
    {
        $code = \strtolower($this->string($key));
        if (\in_array($code, CaptchaProviderRouter::KNOWN_PROVIDERS, true)) {
            return $code;
        }
        return $default;
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    private function countryCodeList(string $key, array $default): array
    {
        $raw = $this->string($key);
        if ($raw === '') {
            return $default;
        }
        $codes = [];
        foreach (\preg_split('/[\s,;]+/', \strtoupper($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $code) {
            if (\preg_match('/\A[A-Z]{2}\z/D', $code) === 1) {
                $codes[$code] = true;
            }
        }
        return $codes !== [] ? \array_keys($codes) : $default;
    }

    private function string(string $key): string
    {
        return \trim((string)$this->config->get($key, self::MODULE, self::AREA, ''));
    }

    private function boolean(string $key, bool $default): bool
    {
        $value = $this->config->get($key, self::MODULE, self::AREA, $default);
        if (\is_bool($value)) {
            return $value;
        }
        return \in_array(\strtolower(\trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }
}
