<?php

declare(strict_types=1);

namespace Weline\Seo\Service;

/**
 * SEO-facing website directory.
 *
 * Weline_Seo reads website data through the published websites query provider
 * instead of depending on Weline_Websites model classes.
 */
class SeoWebsiteDirectory
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listWebsites(): array
    {
        try {
            $rows = w_query('websites', 'getWebsiteList', []);
        } catch (\Throwable) {
            return [];
        }

        $websites = [];
        foreach ($this->unwrapRows($rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $website = $this->normalizeWebsite($row);
            if ($this->hasWebsiteIdentity($row) && (int)$website['website_id'] >= 0) {
                $websites[] = $website;
            }
        }

        return $websites;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getWebsiteById(int $websiteId, bool $forceReload = false): ?array
    {
        if ($websiteId < 0) {
            return null;
        }

        try {
            $row = w_query('websites', 'getWebsiteById', ['website_id' => $websiteId, 'force_reload' => $forceReload]);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($row)) {
            return null;
        }

        $row = $this->unwrapRow($row);
        if (!$this->hasWebsiteIdentity($row)) {
            return null;
        }

        $website = $this->normalizeWebsite($row);
        return (int)$website['website_id'] >= 0 ? $website : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function matchWebsiteByUrl(string $url): ?array
    {
        $websites = $this->matchWebsitesByUrl($url);
        return $websites[0] ?? null;
    }

    /**
     * Match every website that can own the URL.
     *
     * Multiple websites may share a host/path shape, and business entities such
     * as products can intentionally exist in more than one website. Callers that
     * handle URL assets must not collapse matches to a single website.
     *
     * @return list<array<string, mixed>>
     */
    public function matchWebsitesByUrl(string $url): array
    {
        $urlParts = $this->urlParts($url);
        if ($urlParts['host'] === '') {
            return [];
        }

        $matches = [];
        foreach ($this->listWebsites() as $website) {
            $matchedLength = -1;
            foreach ($this->listPublicOrigins($website) as $origin) {
                $websiteParts = $this->urlParts((string)($origin['base_url'] ?? ''));
                if ($websiteParts['host'] === '' || $websiteParts['host'] !== $urlParts['host']
                    || $websiteParts['port'] !== $urlParts['port']
                    || !$this->pathOwnsUrl($websiteParts['path'], $urlParts['path'])) {
                    continue;
                }
                $matchedLength = max($matchedLength, strlen($websiteParts['path']));
            }
            if ($matchedLength >= 0) {
                $matches[] = $website + ['_seo_match_path_length' => $matchedLength];
            }
        }

        usort(
            $matches,
            static fn (array $a, array $b): int => ((int)($b['_seo_match_path_length'] ?? 0))
                <=> ((int)($a['_seo_match_path_length'] ?? 0))
        );

        return array_map(static function (array $website): array {
            unset($website['_seo_match_path_length']);
            return $website;
        }, $matches);
    }

    /**
     * @return array<string, mixed>
     */
    public function currentWebsite(): array
    {
        $websiteId = (int)w_env('website_id', 0);
        if ($websiteId >= 0) {
            $website = $this->getWebsiteById($websiteId);
            if ($website !== null) {
                return $this->withCurrentRequestUrl($website);
            }
        }

        $requestBaseUrl = $this->currentRequestBaseUrl();
        if ($requestBaseUrl !== '') {
            $website = $this->matchWebsiteByUrl($requestBaseUrl);
            if ($website !== null) {
                return $this->withCurrentRequestUrl($website);
            }
        }

        $websites = $this->listWebsites();
        if ($websites !== []) {
            return $this->withCurrentRequestUrl($websites[0]);
        }

        return [
            'website_id' => 0,
            'code' => 'default',
            'name' => 'Weline',
            'url' => $this->currentBaseUrl(),
            'scope' => '',
        ];
    }

    public function currentBaseUrl(): string
    {
        $requestBaseUrl = $this->currentRequestBaseUrl();
        if ($requestBaseUrl !== '') {
            return $requestBaseUrl;
        }

        return rtrim((string)(
            w_env('website_url', '')
            ?: w_env('website.url', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_WEBSITE_URL', '')
        ), '/');
    }

    /**
     * Public base URL for sitemap/robots display and generation.
     *
     * Real configured website URLs stay authoritative. The system default website
     * keeps `http://localhost` / `127.0.0.1` as a DB placeholder; when that
     * placeholder is present, prefer the live request origin so admins see the
     * current project entry such as `https://p{hash}.test.weline.com:{port}`.
     *
     * @param array<string, mixed> $website
     */
    public function effectivePublicBaseUrl(array $website): string
    {
        $configured = rtrim(trim((string)($website['url'] ?? '')), '/');
        $requestBaseUrl = $this->currentBaseUrl();
        $websiteId = (int)($website['website_id'] ?? $website['id'] ?? -1);
        $code = trim((string)($website['code'] ?? ''));
        $isDefaultWebsite = $websiteId === 0 || $code === 'default';
        $needsLiveOrigin = $configured === ''
            || ($isDefaultWebsite && $this->isLoopbackBaseUrl($configured));

        if ($needsLiveOrigin && $requestBaseUrl !== '') {
            return $requestBaseUrl;
        }

        return $configured;
    }

    /**
     * Every public origin that should expose a sitemap for this website.
     *
     * Includes the canonical `Website.url` (via {@see effectivePublicBaseUrl()})
     * plus every active `WebsiteDomain` binding. Deduped by scheme+host+port+path.
     * Canonical generation / same-origin checks still use the primary origin only;
     * this list is for admin display and URL ownership resolution.
     *
     * @param array<string, mixed> $website
     * @return list<array{
     *   base_url:string,
     *   domain:string,
     *   sub_path:string,
     *   is_primary:bool,
     *   is_canonical:bool,
     *   source:string,
     *   sitemap_url:string
     * }>
     */
    public function listPublicOrigins(array $website): array
    {
        $canonicalBase = rtrim($this->effectivePublicBaseUrl($website), '/');
        $origins = [];
        $seen = [];

        $append = static function (
            string $baseUrl,
            string $domain,
            string $subPath,
            bool $isPrimary,
            bool $isCanonical,
            string $source,
        ) use (&$origins, &$seen): void {
            $baseUrl = rtrim(trim($baseUrl), '/');
            if ($baseUrl === '' || !preg_match('#^https?://#i', $baseUrl)) {
                return;
            }
            $parts = parse_url($baseUrl);
            if (
                !is_array($parts)
                || trim((string)($parts['host'] ?? '')) === ''
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
            ) {
                return;
            }
            $host = strtolower((string)$parts['host']);
            $port = isset($parts['port']) ? (string)$parts['port'] : '';
            $path = '/' . trim((string)($parts['path'] ?? ''), '/');
            if ($path === '/') {
                $path = '';
            }
            $identity = strtolower((string)($parts['scheme'] ?? 'https')) . '|' . $host . '|' . $port . '|' . $path;
            if (isset($seen[$identity])) {
                if ($isPrimary && !$origins[$seen[$identity]]['is_primary']) {
                    $origins[$seen[$identity]]['is_primary'] = true;
                }
                if ($isCanonical) {
                    $origins[$seen[$identity]]['is_canonical'] = true;
                    $origins[$seen[$identity]]['source'] = 'website_url';
                }
                return;
            }
            $seen[$identity] = count($origins);
            $origins[] = [
                'base_url' => $baseUrl,
                'domain' => $domain !== '' ? $domain : $host,
                'sub_path' => $path,
                'is_primary' => $isPrimary,
                'is_canonical' => $isCanonical,
                'source' => $source,
                'sitemap_url' => $baseUrl . '/sitemap.xml',
            ];
        };

        if ($canonicalBase !== '') {
            $canonicalHost = strtolower((string)(parse_url($canonicalBase, PHP_URL_HOST) ?: ''));
            $append($canonicalBase, $canonicalHost, '', true, true, 'website_url');
        }

        $websiteId = (int)($website['website_id'] ?? $website['id'] ?? -1);
        if ($websiteId >= 0) {
            try {
                $rows = w_query('websites', 'getWebsiteDomains', ['website_id' => $websiteId]);
            } catch (\Throwable) {
                $rows = [];
            }
            foreach ($this->unwrapRows($rows) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $baseUrl = rtrim(trim((string)($row['base_url'] ?? '')), '/');
                $domain = strtolower(trim((string)($row['domain'] ?? '')));
                $subPath = trim((string)($row['sub_path'] ?? ''));
                $isPrimary = !empty($row['is_primary']);
                if ($baseUrl === '' && $domain !== '') {
                    $scheme = !empty($row['https_enabled']) ? 'https' : 'http';
                    $baseUrl = $scheme . '://' . $domain . ($subPath !== '' ? '/' . ltrim($subPath, '/') : '');
                }
                $append($baseUrl, $domain, $subPath, $isPrimary, false, 'website_domain');
            }
        }

        usort($origins, static function (array $left, array $right): int {
            if (($left['is_canonical'] ?? false) !== ($right['is_canonical'] ?? false)) {
                return ($left['is_canonical'] ?? false) ? -1 : 1;
            }
            if (($left['is_primary'] ?? false) !== ($right['is_primary'] ?? false)) {
                return ($left['is_primary'] ?? false) ? -1 : 1;
            }
            return strcmp((string)($left['domain'] ?? ''), (string)($right['domain'] ?? ''));
        });

        return $origins;
    }

    /**
     * Replace a loopback origin with the live public base while keeping path.
     * Non-loopback URLs are returned unchanged.
     */
    public function rewriteLoopbackPublicUrl(string $url, string $publicBaseUrl): string
    {
        $url = trim($url);
        $publicBaseUrl = rtrim(trim($publicBaseUrl), '/');
        if ($url === '' || $publicBaseUrl === '' || !$this->isLoopbackBaseUrl($url)) {
            return $url;
        }
        if ($this->isLoopbackBaseUrl($publicBaseUrl)) {
            return $url;
        }

        return $this->swapOriginKeepingPath($url, $publicBaseUrl);
    }

    /** Align a registered alias of this Website to its requested public mount. */
    public function rewriteWebsiteOriginUrl(string $url, string $publicBaseUrl, array $registeredOrigins): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return $url;
        }
        $source = $this->urlParts($url);
        $matchedPath = null;
        foreach ($registeredOrigins as $origin) {
            $registered = $this->urlParts((string)($origin['base_url'] ?? ''));
            if ($registered['host'] !== $source['host'] || $registered['port'] !== $source['port']
                || !$this->pathOwnsUrl($registered['path'], $source['path'])) {
                continue;
            }
            if ($matchedPath === null || strlen($registered['path']) > strlen($matchedPath)) {
                $matchedPath = $registered['path'];
            }
        }
        if ($matchedPath === null) {
            return $this->rewriteToPublicOriginUrl($url, $publicBaseUrl);
        }
        $path = (string)($parts['path'] ?? '/');
        $relative = $matchedPath === '/' ? $path : substr($path, strlen($matchedPath));
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
        return rtrim($publicBaseUrl, '/') . ($relative === '' || $relative === '/' ? '' : '/' . ltrim($relative, '/'))
            . $query . $fragment;
    }

    /**
     * Align a URL onto the live public origin when it is loopback or same-host
     * (scheme/port may differ — e.g. configured https://host vs request https://host:9555).
     * Different hosts are left unchanged so same-origin validation still rejects them.
     */
    public function rewriteToPublicOriginUrl(string $url, string $publicBaseUrl): string
    {
        $url = trim($url);
        $publicBaseUrl = rtrim(trim($publicBaseUrl), '/');
        if ($url === '' || $publicBaseUrl === '') {
            return $url;
        }
        if ($this->isLoopbackBaseUrl($publicBaseUrl)) {
            return $url;
        }
        if ($this->isLoopbackBaseUrl($url)) {
            return $this->swapOriginKeepingPath($url, $publicBaseUrl);
        }

        $urlParts = parse_url($url);
        $baseParts = parse_url($publicBaseUrl);
        if (!is_array($urlParts) || !is_array($baseParts)) {
            return $url;
        }
        $urlHost = strtolower((string)($urlParts['host'] ?? ''));
        $baseHost = strtolower((string)($baseParts['host'] ?? ''));
        if ($urlHost === '' || $baseHost === '' || $urlHost !== $baseHost) {
            return $url;
        }

        return $this->swapOriginKeepingPath($url, $publicBaseUrl);
    }

    /**
     * Rewrite loopback / same-host <loc> and xhtml:link href origins inside sitemap XML
     * to the live public base. Used when serving files generated under localhost or a
     * portless configured origin while the crawler hits the live project Host+port.
     */
    public function rewriteLoopbackOriginsInXml(string $xml, string $publicBaseUrl): string
    {
        return $this->rewriteAbsoluteUrlsInSitemapXml($xml, $publicBaseUrl, 'same_host');
    }

    private function swapOriginKeepingPath(string $url, string $publicBaseUrl): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }
        $path = (string)($parts['path'] ?? '');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $publicBaseUrl . ($path === '/' ? '' : $path) . $query;
    }

    /**
     * Rewrite every absolute http(s) <loc> and xhtml:link href onto the live public base
     * (keep path). Used when serving /sitemaps/{code}/… on a Host that is not the file's
     * original origin (e.g. inspecting another website's canonical index on the
     * project entry Host). Same-host / loopback cases reuse {@see rewriteToPublicOriginUrl}.
     */
    public function rewriteAllOriginsInXml(string $xml, string $publicBaseUrl): string
    {
        return $this->rewriteAbsoluteUrlsInSitemapXml($xml, $publicBaseUrl, 'all');
    }

    /**
     * Align absolute URLs in sitemap XML (<loc> text and xhtml:link href=) onto the serve origin.
     *
     * @param 'same_host'|'all' $mode
     */
    private function rewriteAbsoluteUrlsInSitemapXml(string $xml, string $publicBaseUrl, string $mode): string
    {
        $publicBaseUrl = rtrim(trim($publicBaseUrl), '/');
        if ($xml === '' || $publicBaseUrl === '' || $this->isLoopbackBaseUrl($publicBaseUrl)) {
            return $xml;
        }

        $mapUrl = function (string $url) use ($publicBaseUrl, $mode): string {
            $url = html_entity_decode(trim($url), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return $url;
            }
            if ($mode === 'all') {
                return $this->swapOriginKeepingPath($url, $publicBaseUrl);
            }

            return $this->rewriteToPublicOriginUrl($url, $publicBaseUrl);
        };

        $escape = static fn (string $url): string => htmlspecialchars(
            $url,
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );

        $rewritten = preg_replace_callback(
            '#(<loc>)([^<]*)(</loc>)#i',
            static function (array $matches) use ($mapUrl, $escape, $mode): string {
                $decoded = html_entity_decode(trim($matches[2]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                if ($mode === 'all' && ($decoded === '' || !preg_match('#^https?://#i', $decoded))) {
                    return $matches[0];
                }
                $next = $mapUrl($matches[2]);

                return $matches[1] . $escape($next) . $matches[3];
            },
            $xml,
        );
        if (!is_string($rewritten)) {
            $rewritten = $xml;
        }

        // xhtml:link (and similar) href="https://…" — attribute order may vary.
        $rewrittenHref = preg_replace_callback(
            '#\bhref=(["\'])(https?://[^"\']+)\1#i',
            static function (array $matches) use ($mapUrl, $escape): string {
                $next = $mapUrl($matches[2]);
                if ($next === '') {
                    return $matches[0];
                }

                return 'href=' . $matches[1] . $escape($next) . $matches[1];
            },
            $rewritten,
        );

        return is_string($rewrittenHref) ? $rewrittenHref : $rewritten;
    }

    /** Resolve a configured WebsiteDomain mount for the original protocol request. */
    public function requestPublicBaseUrlForWebsite(array $website): string
    {
        $origin = $this->originFromRequestHost();
        $uri = (string)(
            \Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('ORIGIN_REQUEST_URI', '')
            ?: \Weline\Framework\Http\RequestUri::current()
        );
        $request = $this->urlParts($origin . '/' . ltrim((string)(parse_url($uri, PHP_URL_PATH) ?: '/'), '/'));
        $matched = '';
        $longest = -1;
        foreach ($this->listPublicOrigins($website) as $candidate) {
            $base = (string)($candidate['base_url'] ?? '');
            $parts = $this->urlParts($base);
            if ($parts['host'] !== $request['host'] || $parts['port'] !== $request['port']
                || !$this->pathOwnsUrl($parts['path'], $request['path'])) {
                continue;
            }
            if (strlen($parts['path']) > $longest) {
                $longest = strlen($parts['path']);
                $matched = rtrim($origin, '/') . ($parts['path'] === '/' ? '' : $parts['path']);
            }
        }
        return $matched;
    }

    public function isLoopbackBaseUrl(string $url): bool
    {
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }

        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || $host === '[::1]'
            || str_ends_with($host, '.localhost');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function normalizeWebsite(array $row): array
    {
        $websiteId = (int)($row['website_id'] ?? $row['id'] ?? 0);
        $code = trim((string)($row['code'] ?? ''));
        if ($code === '') {
            $code = $websiteId > 0 ? 'website_' . $websiteId : 'default';
        }

        $url = rtrim((string)($row['url'] ?? ''), '/');
        $domain = trim((string)($row['domain'] ?? ''));
        if ($domain === '') {
            $domain = (string)(parse_url($url, PHP_URL_HOST) ?: '');
        }

        return [
            'website_id' => $websiteId,
            'id' => $websiteId,
            'name' => (string)($row['name'] ?? ($websiteId > 0 ? 'Website ' . $websiteId : 'Weline')),
            'code' => $code,
            'url' => $url,
            'domain' => $domain,
            'scope' => (string)($row['scope'] ?? ''),
            'is_default' => (int)($row['is_default'] ?? 0),
        ];
    }

    /**
     * @param mixed $rows
     * @return list<array<string, mixed>>
     */
    private function unwrapRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        foreach (['items', 'data', 'rows', 'list'] as $key) {
            if (isset($rows[$key]) && is_array($rows[$key])) {
                $rows = $rows[$key];
                break;
            }
        }

        $result = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = $this->unwrapRow($row);
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function unwrapRow(array $row): array
    {
        foreach (['item', 'data', 'row'] as $key) {
            if (isset($row[$key]) && is_array($row[$key])) {
                return $row[$key];
            }
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function hasWebsiteIdentity(array $row): bool
    {
        return \array_key_exists('website_id', $row) || \array_key_exists('id', $row);
    }

    /**
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    private function withCurrentRequestUrl(array $website): array
    {
        $requestBaseUrl = $this->currentRequestBaseUrl();
        $configured = rtrim(trim((string)($website['url'] ?? '')), '/');
        if ($requestBaseUrl !== '') {
            // Same host but different port: the request arrived through an internal
            // worker/loopback listener (e.g. FPC prewarm hitting host:21520). The
            // configured URL is the canonical public origin — never leak the internal
            // port into sitemap/robots/canonical output, which gets frozen into FPC
            // leaves and served to crawlers.
            if ($configured !== '') {
                $configuredParts = $this->urlParts($configured);
                $requestParts = $this->urlParts($requestBaseUrl);
                if ($configuredParts['host'] !== '' && $configuredParts['host'] === $requestParts['host']
                    && $configuredParts['port'] !== $requestParts['port']) {
                    $website['url'] = $configured;
                    return $website;
                }
            }
            $website['url'] = $requestBaseUrl;
        } elseif ($configured === '') {
            $website['url'] = $this->currentBaseUrl();
        }

        return $website;
    }

    private function currentRequestBaseUrl(): string
    {
        $fromRequestHost = $this->originFromRequestHost();

        $websiteUrl = (string)(
            w_env('website_url', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_WEBSITE_URL', '')
        );
        if ($websiteUrl !== '' && preg_match('/^https?:\/\//i', $websiteUrl)) {
            $parts = parse_url($websiteUrl);
            if (is_array($parts) && !empty($parts['host'])) {
                $port = isset($parts['port']) ? ':' . $parts['port'] : '';
                $fromWebsiteUrl = (string)($parts['scheme'] ?? 'https') . '://' . (string)$parts['host'] . $port
                    . rtrim((string)($parts['path'] ?? ''), '/');
                // DB/default placeholder `http://localhost` must not hide the live
                // project host (e.g. https://p0cc9fac7.test.weline.com:9513).
                if (!$this->isLoopbackBaseUrl($fromWebsiteUrl) || $fromRequestHost === '' || $this->isLoopbackBaseUrl($fromRequestHost)) {
                    return $fromWebsiteUrl;
                }
            }
        }

        $fullUrl = (string)(
            w_env('full_request_uri', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('WELINE_FULL_REQUEST_URI', '')
        );
        if ($fullUrl !== '' && preg_match('/^https?:\/\//i', $fullUrl)) {
            $parts = parse_url($fullUrl);
            if (is_array($parts) && !empty($parts['host'])) {
                $port = isset($parts['port']) ? ':' . $parts['port'] : '';
                $fromFullUrl = (string)($parts['scheme'] ?? 'https') . '://' . (string)$parts['host'] . $port;
                if (!$this->isLoopbackBaseUrl($fromFullUrl) || $fromRequestHost === '' || $this->isLoopbackBaseUrl($fromRequestHost)) {
                    return $fromFullUrl;
                }
            }
        }

        return $fromRequestHost;
    }

    private function originFromRequestHost(): string
    {
        $scheme = (string)(w_env('request.scheme', '') ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('REQUEST_SCHEME', ''));
        if ($scheme === '') {
            $https = (string)(w_env('server.https', '') ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('HTTPS', ''));
            $forwardedProto = (string)\Weline\Framework\Env\WelineEnv::serverOrGlobal('HTTP_X_FORWARDED_PROTO', '');
            $scheme = $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';
            if ($forwardedProto !== '') {
                $scheme = strtolower(explode(',', $forwardedProto)[0]) === 'https' ? 'https' : $scheme;
            }
        }

        $host = $this->currentHost(false);
        $host = $this->withCurrentPort($host, $scheme);
        return $host !== '' ? $scheme . '://' . $host : '';
    }

    private function currentHost(bool $stripPort = true): string
    {
        $host = (string)(
            w_env('server.http_host', '')
            ?: w_env('request.host', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('HTTP_HOST', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('SERVER_NAME', '')
        );
        if ($host === '') {
            return '';
        }

        return $stripPort ? (preg_replace('/:\d+$/', '', $host) ?: $host) : $host;
    }

    private function withCurrentPort(string $host, string $scheme): string
    {
        if ($host === '' || preg_match('/:\d+$/', $host)) {
            return $host;
        }

        $port = (string)(
            w_env('server.server_port', '')
            ?: w_env('server.port', '')
            ?: w_env('request.port', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('HTTP_X_FORWARDED_PORT', '')
            ?: \Weline\Framework\Env\WelineEnv::serverOrGlobal('SERVER_PORT', '')
        );
        if ($port === '' || !ctype_digit($port)) {
            return $host;
        }

        if (($scheme === 'http' && $port === '80') || ($scheme === 'https' && $port === '443')) {
            return $host;
        }

        return $host . ':' . $port;
    }

    private function hostFromUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        $host = (string)(parse_url($url, PHP_URL_HOST) ?: '');
        return strtolower(preg_replace('/^www\./i', '', $host) ?: $host);
    }

    /**
     * @return array{host:string,port:string,path:string}
     */
    private function urlParts(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['host' => '', 'port' => '', 'path' => '/'];
        }
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['host' => '', 'port' => '', 'path' => '/'];
        }

        $host = strtolower((string)($parts['host'] ?? ''));
        $path = '/' . trim((string)($parts['path'] ?? ''), '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return [
            'host' => $host,
            'port' => (string)($parts['port'] ?? (strtolower((string)($parts['scheme'] ?? 'https')) === 'https' ? 443 : 80)),
            'path' => $path,
        ];
    }

    private function pathOwnsUrl(string $basePath, string $urlPath): bool
    {
        $basePath = '/' . trim($basePath, '/');
        $urlPath = '/' . trim($urlPath, '/');
        if ($basePath === '/') {
            return true;
        }

        return $urlPath === $basePath || str_starts_with($urlPath, $basePath . '/');
    }
}
