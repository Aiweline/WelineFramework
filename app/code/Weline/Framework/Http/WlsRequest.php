<?php
declare(strict_types=1);

/**
 * Weline Framework - WLS 请求对象
 * 
 * 从原始 HTTP 数据解析为框架 Request 对象
 * 
 * @author Aiweline
 * @email aiweline@qq.com
 */

namespace Weline\Framework\Http;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Policy\RequestEnvelope;

/**
 * WLS 请求对象
 * 
 * 功能：
 * - 解析原始 HTTP 请求数据
 * - 兼容现有 Request API
 * - 支持 HTTP/1.1 Keep-Alive
 */
class WlsRequest extends Request
{
    private const MULTIPART_MAX_PARTS = 128;
    private const MULTIPART_MAX_FILES = 100;
    private const MULTIPART_MAX_HEADER_BYTES = 32 * 1024;
    private const MULTIPART_MAX_TEXT_BYTES = 1024 * 1024;
    private const MULTIPART_WRITE_CHUNK_BYTES = 64 * 1024;

    /**
     * 原始 HTTP 数据
     */
    private string $rawData = '';
    
    /**
     * 解析后的 HTTP 头
     */
    private array $parsedHeaders = [];
    
    /**
     * 请求体
     */
    private string $body = '';
    
    /** 解析出的完整 URI（path?query），不依赖 $_SERVER，供 emulate 后 buildServerArray 使用 */
    private string $parsedUri = '';
    /** 解析出的查询字符串 */
    private string $parsedQueryString = '';
    /** 解析出的 GET 参数 */
    private array $parsedGetParams = [];
    /** 解析出的 POST 参数 */
    private array $parsedPostParams = [];
    /** @var array{post: array, files: array} */
    private array $parsedBodyPayload = ['post' => [], 'files' => []];
    /** @var list<array{path:string,dev:int,ino:int}> Request-owned WLS upload files. */
    private array $multipartTemporaryFiles = [];
    /** 解析出的请求方法 */
    private string $parsedMethod = 'GET';
    /** 策略内核已验证的 HTTP 协议版本 */
    private string $parsedProtocol = 'HTTP/1.1';
    /** 是否 HTTPS（不依赖 $_SERVER） */
    private bool $parsedHttps = false;
    /** 解析出的 Host（不依赖 $_SERVER） */
    private string $parsedHost = '';
    /**
     * 传输层解析出的原始 server 快照。
     *
     * ServerBag 在常驻 Worker 中可能仍绑定上一个 RequestContext；控制面注入的
     * WLS_INTERNAL_* 标记不能依赖该可变对象，否则内部预热会被误判为普通请求。
     *
     * @var array<string, mixed>
     */
    private array $parsedServerSnapshot = [];
    /** Transport hand-off marker for a response already queued in bounded chunks. */
    private ?string $streamedResponseMarker = null;
    
    /**
     * 从原始 HTTP 数据创建请求对象
     * 
     * @param string $rawData 原始 HTTP 数据
     * @param array $serverInfo 额外的服务器信息
     * @return self
     */
    public static function fromRaw(string $rawData, array $serverInfo = []): self
    {
        $request = self::createRequestInstance();
        $request->streamedResponseMarker = null;
        $request->rawData = $rawData;
        $request->parseRawHttp($rawData, $serverInfo);
        return $request;
    }

    /**
     * 从 Worker 已完成强制策略校验的不可变请求快照创建请求。
     *
     * 该入口不再解析原始 HTTP 请求行或头部；它只完成框架
     * Request/ServerBag 所需的水合与 body 格式解码。
     *
     * @param array<string, mixed> $serverInfo
     */
    public static function fromEnvelope(RequestEnvelope $envelope, array $serverInfo = []): self
    {
        $request = self::createRequestInstance();
        $request->streamedResponseMarker = null;
        // Envelope 路径的原始输入语义是 HTTP body，不再保留已消费的传输头字节。
        $request->rawData = $envelope->body;
        $request->parseRawHttp('', $serverInfo, $envelope);

        return $request;
    }

    public function setStreamedResponseMarker(string $marker): void
    {
        if (WlsStreamedResponse::parseMarker($marker) === null) {
            throw new \InvalidArgumentException((string)__('WLS 流式响应标记无效。'));
        }
        $this->streamedResponseMarker = $marker;
    }

    public function consumeStreamedResponseMarker(): ?string
    {
        $marker = $this->streamedResponseMarker;
        $this->streamedResponseMarker = null;

        return $marker;
    }

    private static function createRequestInstance(): self
    {
        try {
            $request = ObjectManager::getInstance(self::class, [], false);
            if ($request instanceof self) {
                return $request;
            }
        } catch (\Throwable) {
            // Fall back to a raw request during early bootstrap or recovery paths.
        }

        return new self();
    }

    private static function normalizeHeaderName(string $name): string
    {
        $name = \strtolower($name);

        return \implode('-', \array_map(static fn(string $part): string => \ucfirst($part), \explode('-', $name)));
    }

    /**
     * Join delimiter for duplicate request headers.
     * Cookie MUST use "; " so each cookie-pair remains parseable (RFC 6265 / RFC 9113).
     */
    private static function duplicateHeaderJoinDelimiter(string $normalizedName): string
    {
        return \strcasecmp($normalizedName, 'Cookie') === 0 ? '; ' : ', ';
    }

    private static function appendDuplicateHeaderValue(
        string $normalizedName,
        string $existing,
        string $value
    ): string {
        return $existing . self::duplicateHeaderJoinDelimiter($normalizedName) . $value;
    }

    public function getUrlPath(string $url = ''): string
    {
        return parent::getUrlPath($url);
    }

    public function replaceParsedUriForRouting(string $uri): static
    {
        $uri = trim($uri);
        if ($uri === '') {
            $uri = '/';
        }
        if (!\str_starts_with($uri, '/')) {
            $uri = '/' . $uri;
        }

        $this->parsedUri = $uri;

        try {
            $parts = \parse_url($uri);
            $parts = \is_array($parts) ? $parts : [];
        } catch (\ValueError) {
            $parts = [];
        }

        $queryString = (string)($parts['query'] ?? '');
        $this->parsedQueryString = $queryString;
        $this->parsedGetParams = [];
        if ($queryString !== '') {
            \parse_str($queryString, $this->parsedGetParams);
        }

        return $this;
    }

    /**
     * @return array{host: string, server_name: string, port: int|null}|null
     */
    private static function parseHostAuthority(string $host): ?array
    {
        $host = \trim($host);
        if ($host === ''
            || \str_contains($host, '/')
            || \str_contains($host, '\\')
            || \preg_match('/[\r\n]/', $host)
        ) {
            return null;
        }

        if ($host[0] === '[') {
            if (!\preg_match('/^\[([0-9A-Fa-f:.]+)\](?::([0-9]{1,5}))?$/', $host, $matches)) {
                return null;
            }
            if (!\filter_var($matches[1], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                return null;
            }
            $port = isset($matches[2]) ? (int)$matches[2] : null;
            if ($port !== null && !self::isValidTcpPort($port)) {
                return null;
            }

            return [
                'host' => '[' . $matches[1] . ']',
                'server_name' => $matches[1],
                'port' => $port,
            ];
        }

        if (\str_contains($host, '[') || \str_contains($host, ']') || \substr_count($host, ':') > 1) {
            return null;
        }

        $hostName = $host;
        $port = null;
        if (\str_contains($host, ':')) {
            [$hostName, $portPart] = \explode(':', $host, 2);
            if (!\ctype_digit($portPart)) {
                return null;
            }
            $port = (int)$portPart;
            if (!self::isValidTcpPort($port)) {
                return null;
            }
        }

        $hostName = \trim($hostName);
        if ($hostName === ''
            || !\preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $hostName)
        ) {
            return null;
        }

        return [
            'host' => $hostName,
            'server_name' => $hostName,
            'port' => $port,
        ];
    }

    private static function isValidTcpPort(int $port): bool
    {
        return $port > 0 && $port <= 65535;
    }

    /**
     * True when the wire Host authority is loopback / unspecified and may be
     * replaced by a trusted X-Forwarded-Host from Nginx (or similar).
     */
    private static function isLoopbackOrUnspecifiedHostAuthority(string $hostHeader): bool
    {
        $parsed = self::parseHostAuthority($hostHeader);
        if ($parsed === null) {
            $hostOnly = \strtolower(\trim(\explode(':', $hostHeader, 2)[0]));
        } else {
            $hostOnly = \strtolower($parsed['host']);
        }
        if ($hostOnly === '') {
            return false;
        }
        if (\in_array($hostOnly, ['localhost', '0.0.0.0', '::', '*'], true)) {
            return true;
        }
        if ($hostOnly === '::1') {
            return true;
        }
        if (\filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return \str_starts_with($hostOnly, '127.');
        }
        if (\filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $hostOnly === '::1' || \str_starts_with($hostOnly, '::ffff:127.');
        }

        return false;
    }

    /**
     * Public listen port when the wire Host omits it.
     *
     * Framework rule (edge vs direct):
     * - Trusted Nginx / dispatcher edge: read X-Forwarded-Port /
     *   Weline-Original-Port. Default 80/443 stay out of the authority; any
     *   other forwarded port is kept (non-standard public listen).
     * - Direct WLS (no trusted forwarded port): the worker listen port
     *   (WLS_PORT) is the public authority — if the worker has a port, URLs
     *   keep that port.
     *
     * Do not invent or strip ports from WLS_PUBLIC_ORIGIN here; that string is
     * a Master bounce/warmup hint, not a substitute for edge port facts.
     *
     * @param array<string, mixed> $serverInfo
     * @param array<string, string> $headers
     */
    private static function directNonStandardListenPort(
        array $serverInfo,
        bool $trustForwardedHeaders,
        array $headers,
    ): ?int {
        if ($trustForwardedHeaders) {
            $forwardedPort = self::trustedForwardedPort($headers);
            if ($forwardedPort === 80 || $forwardedPort === 443) {
                return null;
            }
            if ($forwardedPort !== null) {
                return $forwardedPort;
            }
            // Trusted edge omitted X-Forwarded-Port (common: CF Flexible →
            // origin :80 with X-Forwarded-Proto=https only). Public authority is
            // scheme default 80/443 — never the Worker listen socket (:16314 /
            // :9555 / multi-project ports outside 9xxx). Pure-WLS keeps falling
            // through below when edge_adapter=wls.
            //
            // Do not treat X-Forwarded-Proto alone as a port signal on pure-WLS:
            // ConnectionAdapter may inject it on direct TLS without being Nginx.
            if (WlsPublicOriginPort::edgeAdapter($serverInfo) !== 'wls') {
                return null;
            }
        }

        $raw = $serverInfo['WLS_PORT'] ?? $serverInfo['SERVER_PORT'] ?? \getenv('WLS_PORT') ?: '';
        if (!\is_int($raw) && !(\is_string($raw) && $raw !== '' && \ctype_digit($raw))) {
            return null;
        }

        $port = (int)$raw;
        if (!self::isValidTcpPort($port) || $port === 80 || $port === 443) {
            return null;
        }

        return $port;
    }

    /** @param array<string, string> $headers */
    private static function trustedForwardedPort(array $headers): ?int
    {
        $raw = \trim(\explode(',', (string)(
            $headers['X-Forwarded-Port']
            ?? $headers['x-forwarded-port']
            ?? $headers['Weline-Original-Port']
            ?? $headers['weline-original-port']
            ?? ''
        ), 2)[0]);
        if ($raw === '' || !\ctype_digit($raw)) {
            return null;
        }
        $port = (int)$raw;
        return self::isValidTcpPort($port) ? $port : null;
    }
    
    /**
     * 解析原始 HTTP 数据
     */
    private function parseRawHttp(
        string $rawData,
        array $serverInfo,
        ?RequestEnvelope $envelope = null,
    ): void
    {
        $this->parameterBag = null;
        $this->fileBag = null;
        $this->setObjectData([]);

        if ($envelope instanceof RequestEnvelope) {
            $this->body = $envelope->body;
            $method = \strtoupper($envelope->method);
            $validatedTarget = \trim((string)($envelope->attributes['target'] ?? ''));
            $query = '';
            $targetPath = '';
            if ($validatedTarget !== '') {
                // Never use PHP parse_url on the wire target: bare UTF-8 query
                // bytes (e.g. q=四川) are corrupted into invalid sequences and
                // Url::parser fail-closes with "Invalid request URI encoding".
                $split = Url::splitRequestTargetPathQuery($validatedTarget);
                if (isset($split['error'])) {
                    // WorkerPolicyKernel already validated the target; fail closed if the snapshot was mutated.
                    throw new \InvalidArgumentException('Invalid request target in request envelope.');
                }
                $targetPath = $split['path'];
                $query = $split['raw_query'];
            }
            // Preserve the validated wire encoding here. WorkerPolicyKernel
            // already decoded it once for policy matching; Url::parser owns
            // the single application-side decode. Feeding envelope->path back
            // into Url::parser would double-decode values such as `%252F`.
            $uri = ($targetPath !== '' ? $targetPath : $envelope->path)
                . ($query !== '' ? '?' . $query : '');
            $protocol = \strtoupper(\trim((string)($envelope->attributes['protocol'] ?? 'HTTP/1.1')));
            if (!\in_array($protocol, [
                'HTTP/1.0',
                'HTTP/1.1',
                'HTTP/2',
                'HTTP/2.0',
                'HTTP/3',
                'HTTP/3.0',
            ], true)) {
                throw new \InvalidArgumentException('Unsupported HTTP protocol in request envelope.');
            }
            $headers = [];
            foreach ($envelope->headers as $name => $value) {
                $normalized = self::normalizeHeaderName($name);
                if (\is_array($value)) {
                    $parts = [];
                    foreach ($value as $item) {
                        if (\is_string($item) && $item !== '') {
                            $parts[] = $item;
                        }
                    }
                    $value = $parts === []
                        ? ''
                        : \implode(self::duplicateHeaderJoinDelimiter($normalized), $parts);
                } elseif (!\is_string($value)) {
                    $value = (string)$value;
                }
                if (isset($headers[$normalized]) && $headers[$normalized] !== '' && $value !== '') {
                    $headers[$normalized] = self::appendDuplicateHeaderValue(
                        $normalized,
                        $headers[$normalized],
                        $value
                    );
                } else {
                    $headers[$normalized] = $value;
                }
            }
            if (!isset($headers['Host']) && $envelope->host !== '') {
                $headers['Host'] = $envelope->host;
            }
        } else {
            // 分离头部和正文
            $parts = \explode("\r\n\r\n", $rawData, 2);
            $headerSection = $parts[0] ?? '';
            $this->body = $parts[1] ?? '';

            // 解析请求行
            $lines = \explode("\r\n", $headerSection);
            $requestLine = \array_shift($lines);

            $method = 'GET';
            $uri = '/';
            $protocol = 'HTTP/1.1';

            if (\preg_match('/^(\w+)\s+([^\s]+)\s+(HTTP\/[\d.]+)?$/', (string)$requestLine, $matches)) {
                $method = \strtoupper($matches[1]);
                $uri = $matches[2];
                $protocol = $matches[3] ?? 'HTTP/1.1';
            }
            // Absolute-form target with a malformed authority (e.g. :bad port)
            // is not a routing path: fail closed to root without letting PHP
            // parse_url's ValueError escape (the splitter only extracts a path).
            if (\preg_match('#^[a-z][a-z0-9+.-]*://#i', $uri) === 1) {
                try {
                    $absoluteParts = \parse_url($uri);
                } catch (\ValueError) {
                    $absoluteParts = false;
                }
                if (!\is_array($absoluteParts) || empty($absoluteParts['host'])) {
                    $uri = '/';
                }
            }

            // 解析头部
            $headers = [];
            foreach ($lines as $line) {
                if (\strpos($line, ':') !== false) {
                    list($name, $value) = \explode(':', $line, 2);
                    $name = self::normalizeHeaderName((string)\trim($name));
                    $value = \trim($value);
                    if (isset($headers[$name]) && $headers[$name] !== '') {
                        // RFC 9110: most duplicate headers use comma join.
                        // Cookie MUST use "; " (RFC 6265 / RFC 9113 §8.2.3) —
                        // comma join collapses later cookies into the first value.
                        $headers[$name] = self::appendDuplicateHeaderValue($name, $headers[$name], $value);
                    } else {
                        $headers[$name] = $value;
                    }
                }
            }
        }
        $this->parsedHeaders = $headers;
        $this->parsedUri = $uri;
        $this->parsedMethod = $method;
        $this->parsedProtocol = $protocol;
        // parsedHttps 将在后面根据实际检测结果设置
        
        // 解析 URI（path/query 必须避开 PHP parse_url 的 UTF-8 query 腐蚀）
        $uriSplit = Url::splitRequestTargetPathQuery($uri);
        if (isset($uriSplit['error'])) {
            $uriParts = [];
            // A malformed target is not a routing path: fail closed to root
            // instead of exposing 'https://host:bad/...' as REQUEST_URI.
            $this->parsedUri = '/';
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[WlsRequest] splitRequestTargetPathQuery failed for malformed request URI');
            }
        } else {
            $uriParts = [
                'path' => $uriSplit['path'],
                'query' => $uriSplit['raw_query'],
            ];
        }
        $path = $envelope instanceof RequestEnvelope
            ? $envelope->path
            : ($uriParts['path'] ?? '/');
        // Prefer policy-validated decoded query when present; else wire raw query.
        if ($envelope instanceof RequestEnvelope) {
            $attrQuery = (string)($envelope->attributes['query'] ?? '');
            $queryString = $attrQuery !== '' ? $attrQuery : (string)($uriParts['query'] ?? '');
        } else {
            $queryString = (string)($uriParts['query'] ?? '');
        }
        $this->parsedQueryString = $queryString;
        $isStaticResource = weline_is_static_file_path($path);
        
        // 解析 GET 参数
        $getParams = [];
        if ($queryString) {
            \parse_str($queryString, $getParams);
        }
        $this->parsedGetParams = $getParams;
        
        // 解析请求体（POST / PUT / PATCH / DELETE 均可携带 body）
        $contentType = $headers['Content-Type'] ?? '';
        // A request object can be reused by the current Fiber bucket. Never
        // overwrite ownership metadata for files left by an earlier parse.
        if ($this->multipartTemporaryFiles !== []) {
            $this->releaseMultipartTemporaryFiles();
        }
        $parsed = self::parseRequestBody($this->body, $contentType, $method);
        $ownedTemporaryFiles = $parsed['_temporary_files'] ?? [];
        unset($parsed['_temporary_files']);
        $this->parsedBodyPayload = $parsed;
        $this->multipartTemporaryFiles = self::normalizeMultipartTemporaryFiles($ownedTemporaryFiles);
        $postParams = $parsed['post'] ?? [];
        $this->parsedPostParams = $postParams;
        $_FILES = $parsed['files'] ?? [];
        
        // 解析 Cookie。静态资源请求也必须保留原始 Cookie，避免同源资源请求覆盖已有 WELINE_SESSID。
        $cookies = [];
        $cookieHeader = $headers['Cookie'] ?? '';
        if ($cookieHeader) {
            $cookieParts = \explode(';', $cookieHeader);
            foreach ($cookieParts as $cookie) {
                $parts = \explode('=', \trim($cookie), 2);
                if (\count($parts) === 2) {
                    $cookies[\trim($parts[0])] = \urldecode(\trim($parts[1]));
                }
            }
        }
        
        // ========== 优先使用 Weline- 自定义头（WLS Dispatcher 专用）==========
        // WorkerPolicyKernel 传入的 canonical peer 是客户端身份权威。只有传输层
        // 已确认 peer 属于 trusted proxy 时，才允许转发头改写请求身份。
        $canonicalRemote = \trim((string)($serverInfo['WLS_CANONICAL_REMOTE_ADDR'] ?? ''));
        $canonicalSpecified = \array_key_exists('WLS_CANONICAL_REMOTE_ADDR', $serverInfo);
        $trustForwardedHeaders = \in_array(
            \strtolower((string)($serverInfo['WLS_TRUST_FORWARDED_HEADERS'] ?? '0')),
            ['1', 'true', 'yes', 'on'],
            true,
        );
        // WorkerPolicyKernel validates the wire Host before framework hydration.
        // A trusted Dispatcher may rewrite that wire authority to its selected
        // Worker listener, so restore the separately preserved public Host only
        // after the transport has authenticated the forwarded metadata.
        $originalHost = \trim((string)($headers['Host'] ?? ''));
        // 检测是否经过 WLS Dispatcher；不再信任公网客户端自报的标记。
        $viaDispatcher = $trustForwardedHeaders
            && isset($headers['Weline-Via-Dispatcher'])
            && $headers['Weline-Via-Dispatcher'] === '1';
        
        if ($viaDispatcher) {
            $dispatcherOriginalHost = \trim(\explode(',', (string)($headers['Weline-Original-Host'] ?? ''), 2)[0]);
            if ($dispatcherOriginalHost !== '') {
                $originalHost = $dispatcherOriginalHost;
            }
            $originalScheme = \strtolower(\trim(\explode(',', $headers['Weline-Original-Scheme'] ?? 'http', 2)[0]));
            $originalSsl = $headers['Weline-Original-Ssl'] ?? 'off';
            $realIp = $headers['CF-Connecting-IP'] ?? ($headers['Weline-Real-Ip'] ?? '');
            $isHttps = ($originalScheme === 'https' || $originalSsl === 'on');
        } else {
            // 受信反代（Nginx → loopback WLS）可能把上游 Host 保留为 127.0.0.1:worker，
            // 而把浏览器 authority 放在 X-Forwarded-Host。仅当 wire Host 本身是回环/内网
            // 时才改写，防止客户端在公网 wire Host 上注入 X-Forwarded-Host。
            if ($trustForwardedHeaders && self::isLoopbackOrUnspecifiedHostAuthority($originalHost)) {
                $forwardedHost = \trim(\explode(',', (string)(
                    $headers['X-Forwarded-Host']
                    ?? $headers['x-forwarded-host']
                    ?? ''
                ), 2)[0]);
                if ($forwardedHost !== '' && self::parseHostAuthority($forwardedHost) !== null) {
                    $originalHost = $forwardedHost;
                }
            }
            // 受信代理可提供 scheme/client 事实，但不得二次改写非回环 Host authority。
            $forwardedProto = $trustForwardedHeaders
                ? \strtolower(\trim(\explode(',', $headers['X-Forwarded-Proto'] ?? '', 2)[0]))
                : '';

            // 明文回环入口（managed nginx / Dispatcher）必须优先于 env.php 的
            // wls.https=true：那是服务器 TLS 监听开关，不是本次请求的传输事实。
            // 曾因此把 Google OAuth redirect_uri 生成成 http://，触发线上
            // Error 400 redirect_uri_mismatch。
            $realIp = $trustForwardedHeaders
                ? ($headers['CF-Connecting-IP'] ?? ($headers['X-Real-IP'] ?? ''))
                : '';
            
            // 检测 HTTPS：多种检测方式
            $isHttps = false;
            $explicitScheme = \strtolower(\trim((string)($serverInfo['REQUEST_SCHEME'] ?? '')));
            if ($trustForwardedHeaders
                && ($forwardedProto === 'https' || isset($headers['X-Forwarded-Ssl']))
            ) {
                $isHttps = true;
            } elseif (isset($serverInfo['ssl']) && $serverInfo['ssl']) {
                $isHttps = true;
            } elseif (isset($serverInfo['HTTPS']) && $serverInfo['HTTPS'] === 'on') {
                // TCP 透传模式：Worker 直接传递 HTTPS 标志
                $isHttps = true;
            } elseif ($explicitScheme === 'https') {
                // TCP 透传模式：Worker 直接传递 REQUEST_SCHEME
                $isHttps = true;
            } elseif ($explicitScheme === 'http') {
                // Same-port cleartext admission (e.g. loopback 127.0.0.1 with
                // force_https=false) must keep http. Do not promote to https
                // just because env.php has wls.https=true — that desyncs the
                // browser Origin from QueryBin assertSameOrigin().
                $isHttps = false;
            } elseif ($trustForwardedHeaders && $forwardedProto === 'http') {
                // 受信边缘明确声明明文（nginx → loopback H1，无 REQUEST_SCHEME）：
                // 按边缘事实保持 http，禁止落入 env.php 回退被提升为 https。
                $isHttps = false;
            } elseif ($trustForwardedHeaders && $forwardedProto === '') {
                // 受信边缘（nginx → loopback 明文 H1）没有自报 scheme 时按明文处理；
                // env.php 的 wls.https=true 只是服务器 TLS 监听开关，不得提升本请求。
                $isHttps = false;
            } else {
                // 回退检测：仅直连（非受信代理）且无任何 scheme 信号时，
                // 才允许按 env.php wls.https=true 识别为 HTTPS。
                if (\defined('BP') && \file_exists(BP . 'etc/env.php')) {
                    $envConfig = include BP . 'etc/env.php';
                    $serverConfig = $envConfig['wls'] ?? [];
                    if (isset($serverConfig['https']) && $serverConfig['https'] === true) {
                        $isHttps = true;
                    }
                }
            }
        }

        // Host 必须来源于用户请求；禁止回退 localhost，避免登录后跳转到 localhost。
        $originalHost = \trim($originalHost);
        if ($originalHost === '') {
            $originalHost = \trim((string)($headers['Host'] ?? ''));
        }
        if ($originalHost === '') {
            throw new \InvalidArgumentException('Missing Host header in request.');
        }
        $hostAuthority = self::parseHostAuthority($originalHost);
        if ($hostAuthority === null) {
            throw new \InvalidArgumentException('Invalid Host header value.');
        }

        // ========== 构建完整的 $_SERVER（兼容 FPM 环境）==========
        // 基础路径信息
        $documentRoot = \defined('BP') ? \rtrim(BP, DIRECTORY_SEPARATOR) : \getcwd();
        $scriptName = '/index.php';
        $scriptFilename = $documentRoot . $scriptName;
        
        $server = \array_merge($serverInfo, [
            // ===== 请求方法和 URI =====
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => $queryString,
            'PATH_INFO' => $path,
            // 唯一判断处：静态文件仅按 path 判断，其他处只读此标志
            'WELINE_IS_STATIC_FILE' => $isStaticResource,

            // ===== 服务器信息（FPM 标准）=====
            'SERVER_SOFTWARE' => Response::SERVER_SIGNATURE,
            'SERVER_PROTOCOL' => $protocol,
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'DOCUMENT_ROOT' => $documentRoot,
            'SCRIPT_FILENAME' => $scriptFilename,
            'SCRIPT_NAME' => $scriptName,
            'PHP_SELF' => $scriptName,
            
            // ===== Host 相关 =====
            'HTTP_HOST' => $originalHost,
            'SERVER_ADDR' => '127.0.0.1',
            
            // ===== 客户端信息 =====
            'REMOTE_PORT' => '0', // WLS 模式下不可知
            
            // ===== HTTP 头 =====
            'HTTP_USER_AGENT' => $isStaticResource ? '' : ($headers['User-Agent'] ?? ''),
            'HTTP_ACCEPT' => $isStaticResource ? '*/*' : ($headers['Accept'] ?? '*/*'),
            'HTTP_ACCEPT_LANGUAGE' => $isStaticResource ? '' : ($headers['Accept-Language'] ?? ''),
            'HTTP_ACCEPT_ENCODING' => $isStaticResource ? '' : ($headers['Accept-Encoding'] ?? ''),
            'HTTP_ACCEPT_CHARSET' => $isStaticResource ? '' : ($headers['Accept-Charset'] ?? ''),
            'HTTP_CONNECTION' => $headers['Connection'] ?? 'keep-alive',
            'HTTP_CACHE_CONTROL' => $isStaticResource ? '' : ($headers['Cache-Control'] ?? ''),
            'HTTP_PRAGMA' => $isStaticResource ? '' : ($headers['Pragma'] ?? ''),
            'HTTP_REFERER' => $isStaticResource ? '' : ($headers['Referer'] ?? ''),
            'HTTP_ORIGIN' => $isStaticResource ? '' : ($headers['Origin'] ?? ''),
            'HTTP_COOKIE' => $headers['Cookie'] ?? '',
            
            // ===== 内容相关 =====
            'CONTENT_TYPE' => $headers['Content-Type'] ?? '',
            'CONTENT_LENGTH' => $headers['Content-Length'] ?? \strlen($this->body),
            
            // ===== 时间戳 =====
            'REQUEST_TIME' => \time(),
            'REQUEST_TIME_FLOAT' => \microtime(true),
            
            // ===== FastCGI 兼容 =====
            'REDIRECT_STATUS' => '200',
            'FCGI_ROLE' => 'RESPONDER',
        ]);

        foreach ($headers as $headerName => $headerValue) {
            $normalizedHeader = \strtoupper(\str_replace('-', '_', (string)$headerName));
            if (\in_array($normalizedHeader, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                continue;
            }
            $serverKey = 'HTTP_' . $normalizedHeader;
            if (!\array_key_exists($serverKey, $server)) {
                $server[$serverKey] = $headerValue;
            }
        }
        
        // 保存 Host 信息（供 getBaseHost() 使用）
        
        // 保存 HTTPS 状态（供 isSecure() 和 getBaseHost() 使用）
        $this->parsedHttps = $isHttps;
        
        // 设置 HTTPS 相关
        $server['HTTPS'] = $isHttps ? 'on' : '';
        $server['REQUEST_SCHEME'] = $isHttps ? 'https' : 'http';
        
        // 设置客户端 IP：canonical transport identity 优先级最高。
        if ($canonicalSpecified && \filter_var($canonicalRemote, FILTER_VALIDATE_IP)) {
            $server['REMOTE_ADDR'] = $canonicalRemote;
        } elseif ($realIp && (!$canonicalSpecified || $trustForwardedHeaders)) {
            $server['REMOTE_ADDR'] = $realIp;
        } elseif (!isset($server['REMOTE_ADDR']) || empty($server['REMOTE_ADDR'])) {
            // 从 X-Forwarded-For 取第一个 IP
            $forwardedFor = $trustForwardedHeaders
                ? ($headers['CF-Connecting-IP'] ?? ($headers['X-Forwarded-For'] ?? $headers['Weline-Forwarded-For'] ?? ''))
                : '';
            if ($forwardedFor) {
                $ips = \explode(',', $forwardedFor);
                $server['REMOTE_ADDR'] = \trim($ips[0]);
            } else {
                $server['REMOTE_ADDR'] = '127.0.0.1';
            }
        }
        
        // 解析标准 Host authority 中的端口。
        $hostName = $hostAuthority['host'];
        $serverName = $hostAuthority['server_name'];
        $hostPort = $hostAuthority['port'];
        
        // 端口优先级：Host 头中的端口 > 直连非标准监听端口 > 协议默认端口。
        // HTTP/2 :authority 经常省略非默认端口；若因此把 SERVER_PORT 写成 443，
        // Session Cookie 会在 WELINE_SESSID_9555 与 WELINE_SESSID 之间漂移。
        if ($hostPort !== null) {
            $serverPort = $hostPort;
        } else {
            $serverPort = self::directNonStandardListenPort($serverInfo, $trustForwardedHeaders, $headers)
                ?? ($isHttps ? 443 : 80);
        }
        
        // 清理 Host 头：如果包含默认端口号（:80 或 :443），去掉它
        // HTTP 默认端口是 80，HTTPS 默认端口是 443，URL 中不应显示这些默认端口
        if ($hostPort !== null) {
            $portNum = (int)$hostPort;
            if (($portNum == 80 && !$isHttps) || ($portNum == 443 && $isHttps)) {
                // 默认端口，从 Host 头中移除
                $server['HTTP_HOST'] = $hostName;
            }
        }
        
        $isDefaultPort = (($serverPort == 80 && !$isHttps) || ($serverPort == 443 && $isHttps));
        // Internal listen sockets (Worker H1 upstream :215xx etc.) are transport
        // addresses, not public authority. When the port was NOT explicitly in
        // the client Host/:authority header, baking it into HTTP_HOST leaks the
        // internal port into every absolute URL built downstream — canonical,
        // sitemap, robots, og:url — which then freeze into FPC leaves served to
        // crawlers. Exception: local-dev sites whose public origin genuinely IS
        // a non-default port (WLS_PUBLIC_ORIGIN=https://host:9555) must keep it.
        // SERVER_PORT stays as-is (session-cookie keys depend on it).
        $forwardedPort = $trustForwardedHeaders ? self::trustedForwardedPort($headers) : null;
        $portFromForwarded = $forwardedPort !== null && $forwardedPort === (int)$serverPort;
        $portFromListenSocket = $hostPort === null && !$isDefaultPort && !$portFromForwarded;
        if ($portFromListenSocket) {
            $publicPort = WlsPublicOriginPort::nonDefaultListenPort($serverInfo);
            if ($publicPort !== null && (string)$serverPort === $publicPort) {
                $portFromListenSocket = false;
            } elseif (WlsPublicOriginPort::edgeAdapter($serverInfo) === 'wls') {
                $portFromListenSocket = false;
            } elseif ((int)$serverPort >= 9000 && (int)$serverPort <= 9999) {
                $portFromListenSocket = false;
            }
        }
        $normalizedHost = $hostName . (($isDefaultPort || $portFromListenSocket) ? '' : ':' . $serverPort);
        $server['HTTP_HOST'] = $normalizedHost;
        $this->parsedHost = $normalizedHost;

        $server['SERVER_NAME'] = $serverName;
        $server['SERVER_PORT'] = (string)$serverPort;
        
        // 构建完整请求 URI（默认端口 80/443 不在 URL 中显示）
        $server['WELINE_ORIGIN_REQUEST_URI'] = $uri;
        // 如果是默认端口（HTTP 80 或 HTTPS 443），不在 URL 中包含端口号
        $portSuffix = $isDefaultPort ? '' : ':' . $serverPort;
        $server['WELINE_FULL_REQUEST_URI'] = $server['REQUEST_SCHEME'] . '://' . 
            $hostName . $portSuffix . $uri;
        
        // 添加所有 HTTP 头到 $_SERVER
        foreach ($headers as $name => $value) {
            $serverKey = 'HTTP_' . \strtoupper(\str_replace('-', '_', $name));
            if (!isset($server[$serverKey])) {
                $server[$serverKey] = $value;
            }
        }
        
        // 静态资源：保留 Cookie，只去掉浏览器附带的大量非必要头，降低 $_SERVER 噪音。
        if ($isStaticResource) {
            $staticStrip = [
                'HTTP_SEC_FETCH_SITE', 'HTTP_SEC_FETCH_MODE', 'HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_USER',
                'HTTP_SEC_CH_UA', 'HTTP_SEC_CH_UA_MOBILE', 'HTTP_SEC_CH_UA_PLATFORM', 'HTTP_SEC_CH_UA_ARCH',
                'HTTP_SEC_CH_UA_BITNESS', 'HTTP_SEC_CH_UA_MODEL', 'HTTP_SEC_CH_UA_FULL_VERSION_LIST',
                'HTTP_UPGRADE_INSECURE_REQUESTS', 'HTTP_PRIORITY', 'HTTP_DNT',
            ];
            foreach ($staticStrip as $rk) {
                unset($server[$rk]);
            }
            foreach (\array_keys($server) as $sk) {
                if (!\is_string($sk) || !\str_starts_with($sk, 'HTTP_SEC_')) {
                    continue;
                }
                unset($server[$sk]);
            }
        }
        
        // 保存不可变的传输层快照，再同步兼容超全局。后续 GlobalsEmulator 必须优先
        // 使用该快照，避免复用 Request/ServerBag 时读取到上一请求的 server 状态。
        $this->parsedServerSnapshot = $server;

        // 设置超全局变量
        $_GET = $getParams;
        $_POST = $postParams;
        $_COOKIE = $cookies;
        \Weline\Framework\Env\WelineEnv::set('cookie', $cookies);
        $_SERVER = $server;
        $_REQUEST = \array_merge($getParams, $postParams);
        
        // 开发模式下打印 $_SERVER 用于调试（通过 WLS_DEV_MODE 常量控制）
        if (self::shouldWriteDevServerDump(\defined('WLS_DEV_MODE') && WLS_DEV_MODE)) {
            $debugServerVars = [
                // ===== 核心请求信息 =====
                'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? '(未设置)',
                'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? '(未设置)',
                'REQUEST_SCHEME' => $_SERVER['REQUEST_SCHEME'] ?? '(未设置)',
                'HTTPS' => $_SERVER['HTTPS'] ?? '(未设置)',
                'QUERY_STRING' => $_SERVER['QUERY_STRING'] ?? '(未设置)',
                'PATH_INFO' => $_SERVER['PATH_INFO'] ?? '(未设置)',
                // ===== 服务器信息 =====
                'HTTP_HOST' => $_SERVER['HTTP_HOST'] ?? '(未设置)',
                'SERVER_NAME' => $_SERVER['SERVER_NAME'] ?? '(未设置)',
                'SERVER_PORT' => $_SERVER['SERVER_PORT'] ?? '(未设置)',
                'SERVER_ADDR' => $_SERVER['SERVER_ADDR'] ?? '(未设置)',
                'SERVER_SOFTWARE' => $_SERVER['SERVER_SOFTWARE'] ?? '(未设置)',
                'SERVER_PROTOCOL' => $_SERVER['SERVER_PROTOCOL'] ?? '(未设置)',
                // ===== 路径信息（FPM 兼容）=====
                'DOCUMENT_ROOT' => $_SERVER['DOCUMENT_ROOT'] ?? '(未设置)',
                'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'] ?? '(未设置)',
                'SCRIPT_NAME' => $_SERVER['SCRIPT_NAME'] ?? '(未设置)',
                'PHP_SELF' => $_SERVER['PHP_SELF'] ?? '(未设置)',
                // ===== 客户端信息 =====
                'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? '(未设置)',
                'HTTP_USER_AGENT' => \substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 50) . '...',
                // ===== Weline 自定义头 =====
                'HTTP_WELINE_VIA_DISPATCHER' => $_SERVER['HTTP_WELINE_VIA_DISPATCHER'] ?? '(未设置)',
                'HTTP_WELINE_ORIGINAL_SCHEME' => $_SERVER['HTTP_WELINE_ORIGINAL_SCHEME'] ?? '(未设置)',
                'HTTP_WELINE_ORIGINAL_HOST' => $_SERVER['HTTP_WELINE_ORIGINAL_HOST'] ?? '(未设置)',
                'HTTP_WELINE_ORIGINAL_PORT' => $_SERVER['HTTP_WELINE_ORIGINAL_PORT'] ?? '(未设置)',
                // ===== 标准代理头 =====
                'HTTP_X_FORWARDED_PROTO' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '(未设置)',
                'HTTP_X_FORWARDED_HOST' => $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '(未设置)',
                // ===== 完整 URI =====
                'WELINE_FULL_REQUEST_URI' => $_SERVER['WELINE_FULL_REQUEST_URI'] ?? '(未设置)',
            ];
            $jsonOutput = \json_encode($debugServerVars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            
            // 始终写入日志文件（便于查看）
            $logDir = \defined('BP') ? VAR_DIR . 'log/wls/' : '';
            if ($logDir && !\is_dir($logDir)) {
                @\mkdir($logDir, 0755, true);
            }
            if ($logDir && \is_dir($logDir)) {
                @\file_put_contents($logDir . 'wls.log', '[' . \date('Y-m-d H:i:s') . "] [WlsRequest] \$_SERVER:\n{$jsonOutput}\n", FILE_APPEND);
            }
            
            // 前台模式同时输出到 STDOUT
            if (\defined('WLS_FRONTEND_MODE') && WLS_FRONTEND_MODE && \defined('STDOUT') && \is_resource(STDOUT)) {
                \fwrite(STDOUT, "\033[36m[WlsRequest] \$_SERVER:\n{$jsonOutput}\033[0m\n");
                \fflush(STDOUT);
            }
        }
        
        // 初始化请求对象数据
        $this->setData(\array_merge($getParams, $postParams));
        
        // ========== 初步判断是否为后端请求（在 URL 解析之前）==========
        // 检查 URI 路径中是否包含后端路径标识
        // 注意：这里只是初步判断，最终判断会在 Url::parser() 之后通过 getRequestArea() 完成
        $backendPath = '/admin';
        $envFile = \defined('BP') ? BP . 'app/etc/env.php' : '';
        if ($envFile && \is_file($envFile)) {
            $envConfig = @include $envFile;
            // 检查 env.php 中是否有自定义的后端路径配置
            if (isset($envConfig['admin']) && \is_string($envConfig['admin']) && $envConfig['admin'] !== '') {
                // env.php 中的 'admin' 配置是网站代码，不是路径
                // 我们需要检查 URI 中是否包含这个网站代码，然后检查是否有 /admin 路径
                $websiteCode = $envConfig['admin'];
                // 如果 URI 以 /{websiteCode}/admin 开头，则可能是后端请求
                if (\str_starts_with($path, '/' . $websiteCode . '/admin')) {
                    $this->setBackend();
                }
            }
        }
        
        // 通用检查：如果路径中包含 /admin，初步标记为后端请求
        // 注意：这只是一个启发式判断，最终判断需要等待 Url::parser() 完成
        if (\str_contains($path, '/admin')) {
            $this->setBackend();
        }
    }
    
    /**
     * 获取解析后的头部
     */
    public function getParsedHeaders(): array
    {
        return $this->parsedHeaders;
    }

    /**
     * @return array<string, mixed>
     */
    public function getParsedServerSnapshot(): array
    {
        return $this->parsedServerSnapshot;
    }
    
    /**
     * 获取请求体
     */
    public function getRawBody(): string
    {
        return $this->body;
    }
    
    /**
     * 获取原始 HTTP 数据
     */
    public function getRawData(): string
    {
        return $this->rawData;
    }
    
    /**
     * 重写 getParameterBag()：WLS 模式下直接注入解析后的 body 数据
     * 
     * FPM 模式下 ParameterBag 通过 php://input 读取请求体，
     * 但 WLS 模式下 php://input 不可用，需要从已解析的原始 HTTP 数据中注入。
     * 
     * 使用 parsedGetParams/parsedPostParams（parseRawHttp 阶段保存的不可变数据），
     * 而非 $_GET/$_POST（可能被 GlobalsEmulator::reset() 清空后尚未恢复）。
     * 
     * @return \Weline\Framework\Http\Request\ParameterBag
     */
    public function getParameterBag(): \Weline\Framework\Http\Request\ParameterBag
    {
        if ($this->parameterBag === null) {
            $parsed = $this->parsedBodyPayload;
            $bodyData = $parsed['post'];
            $_FILES = $parsed['files'] ?? [];
            
            $this->parameterBag = new \Weline\Framework\Http\Request\ParameterBag(
                $this->parsedGetParams ?: ($_GET ?? []),
                $this->parsedPostParams ?: ($_POST ?? []),
                $bodyData
            );
            $this->parameterBag->setRawBody($this->body);
        }
        return $this->parameterBag;
    }
    
    /**
     * 重写 getBodyParams()：WLS 模式下使用解析的原始 body 替代 php://input
     * 
     * @param bool $array 是否强制返回数组
     * @return mixed
     */
    public function getBodyParams(bool $array = false)
    {
        $body_params_key = $array ? 'array_body_params' : 'body_params';
        if ($params = $this->getData($body_params_key)) {
            return $params;
        }
        
        // 使用 ParameterBag 获取已解析的 Body 参数
        $params = $this->getParameterBag()->getBody();
        
        // 如果解析后的参数为空且不要求数组格式，返回原始 body 字符串
        // WLS 模式：使用 $this->body 替代 file_get_contents('php://input')
        if (!$array && empty($params)) {
            $params = $this->body;
        }
        
        $this->setData($body_params_key, $params);
        return $params;
    }
    
    /**
     * 检查是否为 Keep-Alive 连接
     */
    public function isKeepAlive(): bool
    {
        return ConnectionSemantics::shouldKeepAlive(
            $this->parsedProtocol,
            (string)($this->parsedHeaders['Connection'] ?? ''),
        );
    }
    
    /**
     * 获取特定头部值
     */
    public function getHeader(string $key = ''): array|string|null
    {
        if (empty($key)) {
            return $this->parsedHeaders;
        }
        
        // 尝试原始名称
        if (isset($this->parsedHeaders[$key])) {
            return $this->parsedHeaders[$key];
        }
        
        // 尝试不区分大小写匹配
        foreach ($this->parsedHeaders as $name => $value) {
            if (\strtolower($name) === \strtolower($key)) {
                return $value;
            }
        }
        
        return null;
    }
    
    /**
     * 获取所有头部
     */
    public function getHeaders(): array
    {
        return $this->parsedHeaders;
    }
    
    /**
     * 获取完整 URI（path?query），不依赖 $_SERVER
     * 这样 GlobalsEmulator::emulate 在 reset 后 buildServerArray 仍能拿到正确 REQUEST_URI
     * WLS 下 URL 解析后 REQUEST_URI 已由 Url::parser 改写，此时应返回解析后的值供 Router 使用
     * 
     * 关键修复：WLS 模式下 $_SERVER['REQUEST_URI'] 经历两个阶段：
     * 1. emulate() 后 = 原始 URI（含 backend key、货币、语言前缀）
     * 2. Url::parser() 后 = 纯路由 URI（已去除前缀）
     * 
     * parent::getUri() 会缓存第一次读取的值。如果在 Url::parser() 之前被调用（如 run_before 事件），
     * 会缓存阶段1的原始 URI。之后 Router 使用这个缓存值就会导致路由匹配失败（间歇性 404）。
     * 
     * 修复：URL 解析完成后（WELINE_URL_PARSED=true），直接从 $_SERVER 读取，绕过 parent 缓存。
     */
    public function getUri(): string
    {
        // WLS 模式：URL 解析完成后，$_SERVER['REQUEST_URI'] 已是最终的纯路由
        // 必须直接读取，不能依赖 parent 的缓存（可能缓存了解析前的原始 URI）
        if (\Weline\Framework\Runtime\Runtime::isPersistent()) {
            if (\w_env('url_parsed', false)) {
                // URL 已解析完成，从 $_SERVER 读取最新的纯路由 URI
                return \w_env('request.uri', '/');
            }
            // URL 尚未解析，使用从原始 HTTP 请求中解析的 URI
            if ($this->parsedUri !== '') {
                return $this->parsedUri;
            }
        }
        return parent::getUri();
    }
    
    /**
     * 获取查询字符串，不依赖 $_SERVER
     */
    public function getQueryString(): string
    {
        if ($this->parsedQueryString !== '' || $this->parsedUri !== '') {
            return $this->parsedQueryString;
        }
        return parent::getQueryString();
    }
    
    /**
     * 获取 GET+POST 合并参数，不依赖 $_SERVER/$_GET/$_POST
     * 这样 emulate 在 reset 后 populateFromRequest 能正确设置 $_GET
     */
    public function getParams()
    {
        $params = \array_merge($this->parsedGetParams, $this->parsedPostParams);
        if ($params !== []) {
            return $params;
        }
        return parent::getParams();
    }
    
    /**
     * 获取 URL 查询参数，供 GlobalsEmulator 设置 $_GET 使用
     */
    public function getQueryParams(): array
    {
        return $this->parsedGetParams;
    }
    
    /**
     * 获取 POST 参数，供 GlobalsEmulator::populateFromRequest 使用
     */
    public function getPostParams(): array
    {
        return $this->parsedPostParams;
    }

    public function getFiles(): array
    {
        $files = $this->parsedBodyPayload['files'] ?? [];
        return \is_array($files) ? $files : [];
    }

    public function getFile(string $key = '')
    {
        $files = $this->getFiles();
        if ($key === '') {
            return $files;
        }

        return $files[$key] ?? null;
    }
    
    /**
     * 获取请求方法，不依赖 $_SERVER
     */
    public function getMethod(): string
    {
        if ($this->parsedMethod !== '') {
            return $this->parsedMethod;
        }
        return parent::getMethod();
    }
    
    /**
     * 判断是否为 HTTPS，不依赖 $_SERVER
     */
    public function isSecure(): bool
    {
        return $this->parsedHttps;
    }
    
    /**
     * 判断是否为 GET 请求，不依赖 $_SERVER
     */
    public function isGet(bool $set_get = false): bool
    {
        if ($this->parsedMethod !== '') {
            return $this->parsedMethod === 'GET';
        }
        return parent::isGet($set_get);
    }
    
    /**
     * 判断是否为 POST 请求，不依赖 $_SERVER
     */
    public function isPost(): bool
    {
        if ($this->parsedMethod !== '') {
            return $this->parsedMethod === 'POST';
        }
        return parent::isPost();
    }
    
    /**
     * 判断是否为 AJAX 请求，不依赖 $_SERVER
     */
    public function isAjax(): bool
    {
        // 检查 X-Requested-With 头部
        $xRequestedWith = $this->getHeader('X-Requested-With');
        if ($xRequestedWith && strtolower($xRequestedWith) === 'xmlhttprequest') {
            return true;
        }
        // 检查 GET/POST 参数
        return isset($this->parsedGetParams['isAjax']) || isset($this->parsedPostParams['isAjax']);
    }
    
    /**
     * 判断是否为 iframe 请求。
     *
     * 优先查询/表单参数（OffCanvas 显式 isIframe=true）；
     * 并认 Sec-Fetch-Dest: iframe（对齐 RequestAbstract，避免参数丢失时抽屉仍套完整后台壳）。
     */
    public function isIframe(): bool
    {
        if (isset($this->parsedGetParams['isIframe']) || isset($this->parsedPostParams['isIframe'])) {
            return true;
        }

        $fetchDest = strtolower(trim((string)($this->getHeader('Sec-Fetch-Dest') ?? '')));

        return $fetchDest === 'iframe';
    }
    
    /**
     * 获取基础主机 URL，不依赖 $_SERVER。
     *
     * 与 RequestAbstract 同契约：站柜 website_url（公开源）优先于 wire
     * REQUEST_SCHEME / WLS_PORT。Nginx→Worker 明文 H1 时若仍用请求口叠进
     * website_url，会烤成 http://host:9555/，HTTPS 店面混合内容拦掉 CSS。
     */
    public function getBaseHost(): string
    {
        $currentScheme = $this->isSecure() ? 'https' : 'http';
        // Managed nginx sets X-Forwarded-Proto=https while the Worker wire is
        // cleartext H1. isSecure() is trust-gated; detectScheme() still sees
        // the forwarded proto via w_env and must win for <base>/@url scheme.
        if ($currentScheme !== 'https' && self::detectScheme() === 'https') {
            $currentScheme = 'https';
        }
        $host = $this->parsedHost ?: (string)($this->getHeader('Host') ?? '');
        if ($host === '') {
            throw new \RuntimeException('Host is not available for current request.');
        }

        $currentPort = '';
        if (\str_contains($host, ':')) {
            $parts = \explode(':', $host, 2);
            $hostName = $parts[0];
            $currentPort = $parts[1] ?? '';
        } else {
            $hostName = $host;
            $currentPort = $currentScheme === 'https' ? '443' : '80';
        }

        // Url::parser → WELINE_WEBSITE_URL：借 scheme/端口清洁；文档源 Host 必须对齐请求 Host。
        // 跨 Host（项目壳打开 Host-only 站）不得把 <base>/@url 改写到兄弟域，否则 CSP 'self' 拦 /static。
        $websiteUrl = (string) \w_env('website_url', '');
        if ($websiteUrl !== '') {
            $parsed = \parse_url($websiteUrl);
            if (\is_array($parsed) && !empty($parsed['host'])) {
                $websiteHost = (string)$parsed['host'];
                $hostsAligned = \strcasecmp($hostName, $websiteHost) === 0;
                $wHost = $hostsAligned ? $websiteHost : $hostName;
                $wPath = $hostsAligned
                    ? $this->sanitizeWebsiteUrlPathForBaseHost((string)($parsed['path'] ?? ''))
                    : '';
                $websiteScheme = \strtolower((string)($parsed['scheme'] ?? ''));
                if ($websiteScheme !== 'http' && $websiteScheme !== 'https') {
                    $websiteScheme = $currentScheme;
                }
                // Same as RequestAbstract: TLS edge / public_origin + http website_url
                // must not bake <base href="http://…"> (mixed content kills relative Api).
                if ($websiteScheme === 'http') {
                    if ($currentScheme === 'https') {
                        $websiteScheme = 'https';
                    } else {
                        $publicOrigin = \trim((string)(
                            \w_env('server.wls_public_origin', '')
                            ?: ($_SERVER['WLS_PUBLIC_ORIGIN'] ?? $_ENV['WLS_PUBLIC_ORIGIN'] ?? \getenv('WLS_PUBLIC_ORIGIN') ?: '')
                        ));
                        if ($publicOrigin !== '') {
                            $publicScheme = \strtolower((string)(\parse_url($publicOrigin, PHP_URL_SCHEME) ?? ''));
                            if ($publicScheme === 'https') {
                                $websiteScheme = 'https';
                            }
                        }
                    }
                }
                $websitePortExplicit = $hostsAligned && isset($parsed['port']);
                $resolvedPort = ($hostsAligned && isset($parsed['port'])) ? (string)(int)$parsed['port'] : '';
                if ($resolvedPort === '') {
                    $resolvedPort = $websiteScheme === 'https' ? '443' : '80';
                }
                $wlsPortRaw = \w_env('server.wls_port', \getenv('WLS_PORT') ?: '');
                $wlsPort = (\is_int($wlsPortRaw) || (\is_string($wlsPortRaw) && $wlsPortRaw !== '' && \ctype_digit($wlsPortRaw)))
                    ? (string)(int)$wlsPortRaw
                    : '';
                // 站柜/解析若误把 Worker 口写进 website_url，仍按公开源剥掉。
                if ($resolvedPort !== '' && $resolvedPort !== '80' && $resolvedPort !== '443') {
                    $explicitWorker = ($wlsPort !== '' && $resolvedPort === $wlsPort)
                        || ((int)$resolvedPort >= 9000 && (int)$resolvedPort <= 9999);
                    if ($explicitWorker) {
                        $resolvedPort = $websiteScheme === 'https' ? '443' : '80';
                        $websitePortExplicit = false;
                    }
                }
                // website_url 未写端口：保留公开非默认口；丢弃等于 WLS_PORT 的 Worker 监听口。
                // WLS_PORT 未知时也不得把 Host 上的 9xxx 监听口叠进公开 https 源（与 RequestAbstract 同契约）。
                if (!$websitePortExplicit && $currentPort !== ''
                    && $currentPort !== '80' && $currentPort !== '443'
                ) {
                    $isWorkerListenPort = ($wlsPort !== '' && $currentPort === $wlsPort);
                    $looksLikePrivateWorkerPort = (int)$currentPort >= 9000 && (int)$currentPort <= 9999;
                    if (!$isWorkerListenPort && !$looksLikePrivateWorkerPort) {
                        $resolvedPort = $currentPort;
                    }
                }
                // Pure-WLS only. nginx edge never keeps the Worker listen port.
                if (WlsPublicOriginPort::keepNonDefaultListenPort($currentPort)) {
                    $resolvedPort = $currentPort;
                }
                $isNonStandardPort = !(
                    ($websiteScheme === 'https' && $resolvedPort === '443')
                    || ($websiteScheme === 'http' && $resolvedPort === '80')
                );

                return $websiteScheme . '://' . $wHost
                    . ($isNonStandardPort ? ':' . $resolvedPort : '')
                    . $wPath;
            }
        }

        // No website_url yet: strip Worker listen port unless pure-WLS self-decides.
        $wlsPortRaw = \w_env('server.wls_port', \getenv('WLS_PORT') ?: '');
        $wlsPort = (\is_int($wlsPortRaw) || (\is_string($wlsPortRaw) && $wlsPortRaw !== '' && \ctype_digit($wlsPortRaw)))
            ? (string)(int)$wlsPortRaw
            : '';
        if ($wlsPort !== '' && $currentPort === $wlsPort
            && !WlsPublicOriginPort::keepNonDefaultListenPort($currentPort)
        ) {
            $currentPort = $currentScheme === 'https' ? '443' : '80';
        }

        $isNonStandardPort = $currentPort !== '' && !(
            ($currentScheme === 'https' && $currentPort === '443')
            || ($currentScheme !== 'https' && $currentPort === '80')
        );

        return $currentScheme . '://' . $hostName . ($isNonStandardPort ? ':' . $currentPort : '');
    }

    // ==================== 请求体解析引擎 ====================

    /**
     * 统一解析 HTTP 请求体
     *
     * FPM 下由 PHP SAPI 自动完成，WLS 常驻内存模式需手动解析原始字节流。
     * 支持所有常见 Content-Type，且不限于 POST（PUT / PATCH / DELETE 也可携带 body）。
     *
     * 支持的 Content-Type：
     *   - application/x-www-form-urlencoded
     *   - application/json 及 +json 后缀（如 application/vnd.api+json、application/ld+json）
     *   - multipart/form-data（含文件上传、RFC 5987 filename* 编码文件名）
     *   - text/xml / application/xml 及 +xml 后缀（如 application/soap+xml）
     *   - text/plain（尝试 JSON → URL-encoded → 原始文本）
     *   - text/csv / application/csv
     *   - application/graphql
     *   - application/x-ndjson（Newline Delimited JSON）
     *   - application/msgpack / application/x-msgpack（需 msgpack 扩展）
     *
     * @return array{post: array, files: array}
     */
    public static function parseRequestBody(string $body, string $contentType, string $method = 'POST'): array
    {
        $empty = ['post' => [], 'files' => []];

        // 无 body 或 GET/HEAD/OPTIONS 不解析
        if ($body === '' || \in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $empty;
        }

        // 提取主类型（去掉 charset / boundary 等参数）
        $ct = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

        return match (true) {
            // ── URL-encoded ──
            $ct === 'application/x-www-form-urlencoded' => self::parseUrlEncoded($body),

            // ── JSON 系列：application/json, text/json, application/vnd.api+json, application/ld+json ──
            $ct === 'application/json'
                || $ct === 'text/json'
                || \str_ends_with($ct, '+json') => self::parseJson($body),

            // ── Multipart form-data（含文件上传）──
            $ct === 'multipart/form-data' => self::parseMultipartFormData($body, $contentType),

            // ── XML 系列：text/xml, application/xml, application/soap+xml, +xml 后缀 ──
            $ct === 'text/xml'
                || $ct === 'application/xml'
                || \str_ends_with($ct, '+xml') => self::parseXml($body),

            // ── CSV ──
            $ct === 'text/csv' || $ct === 'application/csv' => self::parseCsv($body),

            // ── GraphQL ──
            $ct === 'application/graphql' => ['post' => ['query' => $body], 'files' => []],

            // ── Newline Delimited JSON（Elasticsearch bulk、日志流等）──
            $ct === 'application/x-ndjson' || $ct === 'application/ndjson' => self::parseNdJson($body),

            // ── MessagePack（需 msgpack 扩展）──
            ($ct === 'application/msgpack' || $ct === 'application/x-msgpack')
                && \function_exists('msgpack_unpack') => self::parseMsgPack($body),

            // ── text/plain：智能嗅探（依次尝试 JSON → URL-encoded → 原始文本）──
            $ct === 'text/plain' || $ct === '' => self::parsePlainText($body),

            // ── 未知/未声明类型：用 parsePlainText 兜底（尝试 JSON → URL-encoded → 原始文本），避免漏解析
            default => self::parsePlainText($body),
        };
    }

    // ── 各格式解析器 ─────────────────────────────────────

    private static function parseUrlEncoded(string $body): array
    {
        \parse_str($body, $params);
        return ['post' => $params, 'files' => []];
    }

    private static function parseJson(string $body): array
    {
        $data = \json_decode($body, true);
        return ['post' => \is_array($data) ? $data : [], 'files' => []];
    }

    /**
     * 解析 multipart/form-data
     *
     * - 文本字段收集后交给 parse_str() 处理 PHP 数组命名（name[], name[key]）
     * - 文件上传写入临时文件，构造 $_FILES 兼容结构
     * - 支持 RFC 5987 filename*=UTF-8''encoded 编码文件名
     * - 支持同名多文件（files[]）
     */
    public static function parseMultipartFormData(string $body, string $contentType): array
    {
        // 提取 boundary（可能被引号包裹）
        if (!\preg_match('/boundary=(["\']?)(.+?)\1(?:\s*;|$)/i', $contentType, $m)) {
            return ['post' => [], 'files' => []];
        }
        $boundary = \trim($m[2]);
        if ($boundary === ''
            || \strlen($boundary) > 70
            || \preg_match('/^[0-9A-Za-z\'()+_,.\/:=? -]+$/D', $boundary) !== 1
        ) {
            return ['post' => [], 'files' => []];
        }

        // Boundary 只能出现在行首，且后面必须是换行或关闭标记。直接按
        // 字符串 explode() 会在二进制文件正文包含 boundary 文本时破坏内容。
        $boundaryPattern = '~(?:\A|\r?\n)--'
            . \preg_quote($boundary, '~')
            . '(--)?[\t ]*(?:\r?\n|\z)~';
        $matchCount = \preg_match_all($boundaryPattern, $body, $boundaryMatches, \PREG_OFFSET_CAPTURE);
        if ($matchCount === false || $matchCount < 1) {
            return ['post' => [], 'files' => []];
        }
        if ($matchCount > self::MULTIPART_MAX_PARTS + 1) {
            throw new \InvalidArgumentException((string)__('WLS multipart 字段数量超过安全上限。'));
        }

        $textBytes = 0;
        $fileCount = 0;
        $parts = [];
        // First pass validates the entire envelope before creating a single
        // file. A malformed later part therefore cannot strand earlier files.
        for ($index = 0; $index < $matchCount; ++$index) {
            $closing = (string)($boundaryMatches[1][$index][0] ?? '') === '--';
            if ($closing || !isset($boundaryMatches[0][$index + 1])) {
                break;
            }
            $partStart = (int)$boundaryMatches[0][$index][1]
                + \strlen((string)$boundaryMatches[0][$index][0]);
            $partEnd = (int)$boundaryMatches[0][$index + 1][1];
            if ($partEnd <= $partStart) {
                continue;
            }

            $sep = \strpos($body, "\r\n\r\n", $partStart);
            $sepLen = 4;
            if ($sep === false || $sep >= $partEnd) {
                $sep = \strpos($body, "\n\n", $partStart);
                $sepLen = 2;
            }
            if ($sep === false || $sep >= $partEnd) {
                continue;
            }
            $headerBytes = $sep - $partStart;
            if ($headerBytes < 1 || $headerBytes > self::MULTIPART_MAX_HEADER_BYTES) {
                throw new \InvalidArgumentException((string)__('WLS multipart 字段头超过安全上限。'));
            }
            $head = \substr($body, $partStart, $headerBytes);
            $dataStart = $sep + $sepLen;
            $dataBytes = $partEnd - $dataStart;
            if ($dataBytes < 0
                || !\preg_match('/Content-Disposition:\s*form-data;\s*name="([^"]*)"/i', $head, $nm)
            ) {
                continue;
            }
            $fieldName = $nm[1];
            if ($fieldName === ''
                || \strlen($fieldName) > 255
                || \preg_match('/[\x00-\x1F\x7F]/', $fieldName) === 1
            ) {
                throw new \InvalidArgumentException((string)__('WLS multipart 字段名称无效。'));
            }

            $isFile = \preg_match('/filename="([^"]*)"/i', $head, $fnm) === 1
                || \preg_match('/filename\*=(?:UTF-8|utf-8)\'\'[^;\r\n]*/i', $head) === 1;
            $filename = '';
            $fileContentType = '';
            if ($isFile) {
                if (++$fileCount > self::MULTIPART_MAX_FILES) {
                    throw new \InvalidArgumentException((string)__('WLS multipart 文件数量超过安全上限。'));
                }
                if (\preg_match('/filename\*=(?:UTF-8|utf-8)\'\'([^;\r\n]*)/i', $head, $fnStar)) {
                    $filename = \rawurldecode(\trim($fnStar[1]));
                } elseif (isset($fnm[1])) {
                    $filename = $fnm[1];
                }
                if ($filename !== '' && (
                    \strlen($filename) > 1024
                    || \preg_match('//u', $filename) !== 1
                    || \preg_match('/[\x00-\x1F\x7F]/', $filename) === 1
                )) {
                    throw new \InvalidArgumentException((string)__('WLS multipart 文件名无效。'));
                }
                $fileContentType = 'application/octet-stream';
                if (\preg_match('/Content-Type:\s*([^\r\n]+)/i', $head, $ctm)) {
                    $candidateContentType = \trim($ctm[1]);
                    if ($candidateContentType !== ''
                        && \strlen($candidateContentType) <= 255
                        && \preg_match('/^[\x20-\x7E]+$/D', $candidateContentType) === 1
                    ) {
                        $fileContentType = $candidateContentType;
                    }
                }
            } else {
                $textBytes += $dataBytes;
                if ($textBytes > self::MULTIPART_MAX_TEXT_BYTES) {
                    throw new \InvalidArgumentException((string)__('WLS multipart 文本字段超过安全上限。'));
                }
            }
            $parts[] = [
                'field' => $fieldName,
                'start' => $dataStart,
                'bytes' => $dataBytes,
                'file' => $isFile,
                'filename' => $filename,
                'content_type' => $fileContentType,
            ];
        }

        $textPairs = [];
        $files = [];
        $temporaryFiles = [];
        foreach ($parts as $part) {
            if (!$part['file']) {
                $data = \substr($body, $part['start'], $part['bytes']);
                $textPairs[] = \urlencode($part['field']) . '=' . \urlencode($data);
                continue;
            }
            if ($part['filename'] === '') {
                self::addFileEntry($files, $part['field'], [
                    'name' => '', 'type' => '', 'tmp_name' => '',
                    'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0,
                ]);
                continue;
            }

            $write = self::writeMultipartTemporaryFile($body, $part['start'], $part['bytes']);
            $owned = $write['file'];
            if ($owned !== null) {
                $temporaryFiles[] = $owned;
            }
            self::addFileEntry($files, $part['field'], [
                'name' => $part['filename'],
                'type' => $part['content_type'],
                'tmp_name' => $write['complete'] && $owned !== null ? $owned['path'] : '',
                'error' => $write['complete'] ? \UPLOAD_ERR_OK : \UPLOAD_ERR_CANT_WRITE,
                'size' => $write['complete'] ? $part['bytes'] : 0,
            ]);
        }

        $postParams = [];
        if ($textPairs !== []) {
            \parse_str(\implode('&', $textPairs), $postParams);
        }

        return [
            'post' => $postParams,
            'files' => $files,
            '_temporary_files' => $temporaryFiles,
        ];
    }

    /** @return array{file:array{path:string,dev:int,ino:int}|null,complete:bool} */
    private static function writeMultipartTemporaryFile(string $body, int $offset, int $bytes): array
    {
        $tmpDirectory = \realpath(\sys_get_temp_dir());
        if (!\is_string($tmpDirectory)
            || $tmpDirectory === ''
            || !\is_dir($tmpDirectory)
            || !\is_writable($tmpDirectory)
        ) {
            return ['file' => null, 'complete' => false];
        }
        $stream = false;
        $tmpFile = '';
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $tmpFile = $tmpDirectory . \DIRECTORY_SEPARATOR . 'wls_' . \bin2hex(\random_bytes(16));
            } catch (\Throwable) {
                return ['file' => null, 'complete' => false];
            }
            $stream = @\fopen($tmpFile, 'x+b');
            if ($stream !== false) {
                break;
            }
        }
        if ($stream === false) {
            return ['file' => null, 'complete' => false];
        }
        $opened = @\fstat($stream);
        $identity = [
            'path' => $tmpFile,
            'dev' => (int)($opened['dev'] ?? -1),
            'ino' => (int)($opened['ino'] ?? -1),
        ];
        $permissionsSet = @\chmod($tmpFile, 0600);
        $pathStat = @\lstat($tmpFile);
        $valid = $permissionsSet
            && \is_array($opened)
            && \is_array($pathStat)
            && !\is_link($tmpFile)
            && (((int)($opened['mode'] ?? 0)) & 0170000) === 0100000
            && (((int)($pathStat['mode'] ?? 0)) & 0170000) === 0100000
            && (((int)($pathStat['mode'] ?? 0)) & 0777) === 0600
            && (int)($opened['nlink'] ?? 0) === 1
            && (int)($pathStat['nlink'] ?? 0) === 1
            && (int)($pathStat['dev'] ?? -2) === $identity['dev']
            && (int)($pathStat['ino'] ?? -2) === $identity['ino']
            && $identity['dev'] >= 0
            && $identity['ino'] >= 0;
        $written = 0;
        $valid = $valid && @\flock($stream, \LOCK_EX);
        if ($valid) {
            while ($written < $bytes) {
                $chunk = \substr(
                    $body,
                    $offset + $written,
                    \min(self::MULTIPART_WRITE_CHUNK_BYTES, $bytes - $written),
                );
                if ($chunk === '') {
                    $valid = false;
                    break;
                }
                $chunkOffset = 0;
                $chunkBytes = \strlen($chunk);
                while ($chunkOffset < $chunkBytes) {
                    $result = @\fwrite($stream, \substr($chunk, $chunkOffset));
                    if (!\is_int($result) || $result < 1) {
                        $valid = false;
                        break 2;
                    }
                    $chunkOffset += $result;
                    $written += $result;
                }
            }
            $valid = $valid && $written === $bytes && @\fflush($stream);
        }
        @\flock($stream, \LOCK_UN);
        $closed = @\fclose($stream);
        if (!$valid || !$closed) {
            return self::cleanupMultipartTemporaryFile($identity)
                ? ['file' => null, 'complete' => false]
                : ['file' => $identity, 'complete' => false];
        }

        return ['file' => $identity, 'complete' => true];
    }

    /** @return list<array{path:string,dev:int,ino:int}> */
    private static function normalizeMultipartTemporaryFiles(mixed $files): array
    {
        if (!\is_array($files)) {
            return [];
        }
        $normalized = [];
        foreach ($files as $file) {
            if (!\is_array($file)
                || !\is_string($file['path'] ?? null)
                || !\is_int($file['dev'] ?? null)
                || !\is_int($file['ino'] ?? null)
            ) {
                continue;
            }
            $normalized[] = $file;
        }
        return $normalized;
    }

    /** @param array{path:string,dev:int,ino:int} $file */
    private static function cleanupMultipartTemporaryFile(array $file): bool
    {
        $path = $file['path'];
        if (!\file_exists($path) && !\is_link($path)) {
            return true;
        }
        $current = @\lstat($path);
        if (!\is_array($current)
            || \is_link($path)
            || (((int)($current['mode'] ?? 0)) & 0170000) !== 0100000
            || (int)($current['nlink'] ?? 0) !== 1
            || (int)($current['dev'] ?? -1) !== $file['dev']
            || (int)($current['ino'] ?? -1) !== $file['ino']
        ) {
            return false;
        }
        return @\unlink($path);
    }

    /**
     * Release files owned by the WLS multipart parser at the end of a request.
     * Native FPM upload files are never recorded here.
     */
    public function releaseMultipartTemporaryFiles(): void
    {
        $temporaryFiles = $this->multipartTemporaryFiles;
        $this->multipartTemporaryFiles = [];
        $failedFiles = [];
        foreach ($temporaryFiles as $temporaryFile) {
            if (!self::cleanupMultipartTemporaryFile($temporaryFile)) {
                $failedFiles[] = $temporaryFile;
            }
        }
        if ($failedFiles !== []) {
            // Keep failed paths for the destructor/finalizer to retry rather
            // than forgetting a transient cleanup failure permanently.
            $this->multipartTemporaryFiles = $failedFiles;
            throw new \RuntimeException((string)__('WLS 上传临时文件清理失败：%{1} 个文件仍未删除。', [count($failedFiles)]));
        }
    }

    public function __destruct()
    {
        try {
            $this->releaseMultipartTemporaryFiles();
        } catch (\Throwable) {
            // The WLS runtime reports cleanup failures while the request
            // context is still active; destruction is only a final fallback.
        }
    }

    /**
     * 向 $_FILES 兼容结构中添加文件条目
     *
     * 处理同名多文件（如 files[]）：PHP 原生 $_FILES 对同名字段会合并为
     * ['name' => [...], 'type' => [...], ...] 结构，此方法模拟该行为。
     */
    private static function addFileEntry(array &$files, string $fieldName, array $entry): void
    {
        // 数组字段名（如 files[] 或 photos[profile]）
        $isArray = \str_contains($fieldName, '[]');
        $baseName = $isArray ? \str_replace('[]', '', $fieldName) : $fieldName;

        if ($isArray) {
            // 多文件数组
            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
                $files[$baseName][$key][] = $entry[$key];
            }
        } elseif (isset($files[$fieldName])) {
            // 同名重复字段 → 自动转为数组
            if (isset($files[$fieldName]['name']) && !\is_array($files[$fieldName]['name'])) {
                $existing = $files[$fieldName];
                $files[$fieldName] = [];
                foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
                    $files[$fieldName][$key] = [$existing[$key]];
                }
            }
            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
                $files[$fieldName][$key][] = $entry[$key];
            }
        } else {
            $files[$fieldName] = $entry;
        }
    }

    /**
     * 解析 XML 请求体（text/xml, application/xml, application/soap+xml, +xml）
     *
     * 转为关联数组。SOAP Envelope 自动提取 Body 内容。
     */
    private static function parseXml(string $body): array
    {
        // 安全：抑制 libxml 警告，LIBXML_NONET 已阻止外部实体
        $prevErrors = \libxml_use_internal_errors(true);

        try {
            $xml = \simplexml_load_string($body, 'SimpleXMLElement', \LIBXML_NOCDATA | \LIBXML_NONET);
            if ($xml === false) {
                return ['post' => [], 'files' => []];
            }

            // SOAP Envelope → 自动提取 Body 内容
            $namespaces = $xml->getNamespaces(true);
            foreach ($namespaces as $ns) {
                if (\str_contains($ns, 'schemas.xmlsoap.org/soap/envelope')
                    || \str_contains($ns, 'www.w3.org/2003/05/soap-envelope')) {
                    $xml->registerXPathNamespace('soap', $ns);
                    $soapBody = $xml->xpath('//soap:Body');
                    if (!empty($soapBody)) {
                        $xml = $soapBody[0];
                    }
                    break;
                }
            }

            $data = \json_decode(\json_encode($xml), true);
            return ['post' => \is_array($data) ? $data : [], 'files' => []];
        } finally {
            \libxml_use_internal_errors($prevErrors);
        }
    }

    /**
     * 解析 CSV 请求体（text/csv, application/csv）
     *
     * 首行视为 header，后续行为数据行，返回 ['rows' => [...]]。
     */
    private static function parseCsv(string $body): array
    {
        $rows = [];
        $headers = null;

        // 逐行解析，兼容 \r\n 和 \n
        foreach (\explode("\n", \str_replace("\r\n", "\n", $body)) as $line) {
            $line = \trim($line);
            if ($line === '') {
                continue;
            }
            $fields = \str_getcsv($line);
            if ($headers === null) {
                $headers = $fields;
                continue;
            }
            // 将 header 与值配对（列数不足用空串填充）
            $row = [];
            foreach ($headers as $i => $h) {
                $row[$h] = $fields[$i] ?? '';
            }
            $rows[] = $row;
        }

        return ['post' => ['rows' => $rows, 'headers' => $headers ?? []], 'files' => []];
    }

    /**
     * 解析 Newline Delimited JSON（application/x-ndjson）
     *
     * 每行一个 JSON 对象，常用于 Elasticsearch bulk API、日志流。
     */
    private static function parseNdJson(string $body): array
    {
        $items = [];
        foreach (\explode("\n", $body) as $line) {
            $line = \trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = \json_decode($line, true);
            if (\is_array($decoded)) {
                $items[] = $decoded;
            }
        }
        return ['post' => ['items' => $items], 'files' => []];
    }

    /**
     * 解析 MessagePack（application/msgpack, application/x-msgpack）
     */
    private static function parseMsgPack(string $body): array
    {
        $data = \msgpack_unpack($body);
        return ['post' => \is_array($data) ? $data : [], 'files' => []];
    }

    /**
     * 解析 text/plain —— 智能嗅探
     *
     * 依次尝试：JSON → URL-encoded → 作为 body 键返回原始文本
     */
    private static function parsePlainText(string $body): array
    {
        // 1. 尝试 JSON（以 { 或 [ 开头）
        $trimmed = \ltrim($body);
        if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[') {
            $data = \json_decode($body, true);
            if (\is_array($data)) {
                return ['post' => $data, 'files' => []];
            }
        }

        // 2. 尝试 URL-encoded（包含 = 且无换行）
        if (\str_contains($body, '=') && !\str_contains($body, "\n")) {
            \parse_str($body, $params);
            if (!empty($params)) {
                return ['post' => $params, 'files' => []];
            }
        }

        // 3. 作为原始文本
        return ['post' => ['body' => $body], 'files' => []];
    }
    private static function shouldWriteDevServerDump(bool $devMode): bool
    {
        if (!$devMode) {
            return false;
        }

        if ((bool)Env::get('wls.debug.request_server_dump', false)) {
            return true;
        }

        // Verbose WLS log mode is the historical dev-dump switch; the 2.0
        // runtime refactor dropped it here while keeping it elsewhere.
        return \class_exists(\Weline\Server\Log\LogConfig::class)
            && \Weline\Server\Log\LogConfig::isVerboseWlsLog();
    }
}
