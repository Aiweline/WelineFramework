<?php

declare(strict_types=1);

namespace Weline\Server\Security;

use Weline\Framework\App\Env;
use Weline\Framework\Binary\WelineBinaryCodec;
use Weline\Framework\Http\Url;
use Weline\Framework\Runtime\Policy\PolicyStage;
use Weline\Framework\Runtime\Policy\RequestEnvelope;
use Weline\Framework\Runtime\Policy\RuntimePolicyBundle;
use Weline\Framework\Runtime\Policy\RuntimePolicyDescriptor;
use Weline\Server\Service\AttackLogService;
use Weline\Server\Service\Contract\MemoryStateFacadeInterface;
use Weline\Server\Service\Edge\Gateway\GatewayBackendIngressProtocol;
use Weline\Server\Service\MemoryStateFacade;
use Weline\Server\Service\Policy\RuntimePolicyCompiler;
use Weline\Server\Service\Policy\RuntimePolicyStore;
use Weline\Server\Service\Policy\RuntimePolicyValidator;
use Weline\Server\Service\Runtime\RoutingPolicyRegistry;
use Weline\Server\Service\Security\SecurityProbeTokenService;

require_once \dirname(__DIR__) . '/bin/worker_http_message.php';

/**
 * Topology-neutral mandatory request policy engine.
 *
 * It is booted once per Worker, consumes immutable data descriptors and runs
 * before Static/FPC in every transport adapter. Dispatcher and direct modes
 * therefore differ only at the connection/transport layer.
 */
final class WorkerPolicyKernel
{
    private static function monotonicSeconds(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }

    private const EDGE_AUTH_HEADER = GatewayBackendIngressProtocol::AUTH_HEADER_KEY;

    private const EDGE_CLIENT_PROTOCOL_HEADER = GatewayBackendIngressProtocol::CLIENT_PROTOCOL_HEADER_KEY;

    private const MAX_ATTACK_URI_BYTES = 8192;

    private const MAX_ATTACK_HEADER_BYTES = 2048;

    private const MAX_ATTACK_SUBJECT_BYTES = 65536;

    /**
     * Normal browser asset fan-out must not look like a path scanner. Sensitive
     * dot paths and executable/server-side extensions intentionally remain in
     * the scan budget and are still evaluated by protected-path rules.
     *
     * @var array<string, true>
     */
    private const PATH_SCAN_STATIC_EXTENSIONS = [
        'avif' => true,
        'css' => true,
        'eot' => true,
        'gif' => true,
        'glb' => true,
        'gltf' => true,
        'ico' => true,
        'jpeg' => true,
        'jpg' => true,
        'js' => true,
        'map' => true,
        'mjs' => true,
        'm4a' => true,
        'aac' => true,
        'mp3' => true,
        'mp4' => true,
        'ogg' => true,
        'otf' => true,
        'png' => true,
        'svg' => true,
        'ttf' => true,
        'wasm' => true,
        'wav' => true,
        'webm' => true,
        'webp' => true,
        'woff' => true,
        'woff2' => true,
    ];

    /** @var list<string> */
    private const SAFE_ATTACK_SCAN_HEADERS = [
        'origin',
        'x-forwarded-host',
        'x-original-url',
        'x-rewrite-url',
    ];

    /** @var list<string> */
    private const SAFE_ATTACK_LOG_HEADERS = [
        'accept',
        'accept-language',
        'content-type',
        'host',
        'origin',
        'referer',
        'sec-fetch-dest',
        'sec-fetch-mode',
        'sec-fetch-site',
        'user-agent',
        'x-forwarded-host',
        'x-original-url',
        'x-requested-with',
        'x-rewrite-url',
    ];

    private static ?self $instance = null;

    private RuntimePolicyBundle $bundle;

    /** @var list<RuntimePolicyDescriptor> */
    private array $mandatoryDescriptors = [];

    /** @var list<string> */
    private array $trustedProxyCidrs = [];

    /** @var list<string> */
    private array $whitelistCidrs = [];

    private int $maxRequestHeaderBytes = 65536;

    private int $maxRequestBodyBytes = 536870912;

    /**
     * Request-path cache execution facts compiled once from the active bundle.
     * The integer is copied into each immutable WorkerPolicyDecision so a hot
     * policy activation cannot mix old cache behavior with a new digest.
     */
    private int $cachePolicyFlags = 0;

    private string $loadedDigest = '';

    private bool $maintenanceMode;

    private float $lastStateReconnectAttempt = 0.0;

    /** Empty for Direct and explicit compatibility/diagnostic Dispatcher transports. */
    private string $gatewayBackendToken = '';

    /** Cached gate for X-WLS-Deny-Reason on deny responses (default on). */
    private ?bool $exposeDenyReasonHeader = null;

    private function __construct(
        private readonly string $instanceName,
        private readonly string $topology,
        private readonly int $readyWorkers,
        private readonly CanonicalClientIdentity $identityResolver,
        private readonly GlobalRateLimiter $rateLimiter,
        private ?MemoryStateFacadeInterface $state,
        RuntimePolicyBundle $bundle,
    ) {
        $this->maintenanceMode = (bool)Env::get('system.maintenance', Env::get('maintenance', false));
        $this->installBundle($bundle);
    }

    public static function boot(string $instanceName, string $topology = 'direct', int $readyWorkers = 1): self
    {
        $instanceName = \trim($instanceName) !== '' ? \trim($instanceName) : 'default';
        $topology = \strtolower(\trim($topology));
        if ($topology === 'auto') {
            $topology = 'direct';
        }
        if (!\in_array($topology, ['direct', 'dispatcher'], true)) {
            throw new \InvalidArgumentException('Worker policy topology must be auto, direct, or dispatcher.');
        }
        $_SERVER['WLS_RUNTIME_TOPOLOGY'] = $topology;
        $_ENV['WLS_RUNTIME_TOPOLOGY'] = $topology;
        @\putenv('WLS_RUNTIME_TOPOLOGY=' . $topology);

        $bundle = RoutingPolicyRegistry::getActiveBundle();
        if (!$bundle instanceof RuntimePolicyBundle) {
            try {
                $bundle = (new RuntimePolicyStore())->active($instanceName);
            } catch (\Throwable) {
                $bundle = null;
            }
        }
        if (!$bundle instanceof RuntimePolicyBundle) {
            $bundle = (new RuntimePolicyCompiler())->compile($topology, ['instance' => $instanceName]);
        }
        if (!$bundle->supportsTopology($topology)) {
            throw new \RuntimeException("Runtime policy {$bundle->digest} does not support topology {$topology}.");
        }
        RoutingPolicyRegistry::prepare($bundle);
        RoutingPolicyRegistry::activate($bundle->digest);

        $state = null;
        try {
            $state = new MemoryStateFacade([
                'consumer_code' => $instanceName . ':policy:' . (string)(\getmypid() ?: 0),
                'pool_profile' => 'worker_policy',
                'prefer_direct_connect' => true,
                'fail_fast_on_unhealthy' => true,
                'connect_timeout' => 0.02,
                'timeout' => 0.02,
                'acquire_timeout' => 0.005,
                'pool_size' => 1,
            ]);
        } catch (\Throwable) {
            $state = null;
        }

        $instance = new self(
            $instanceName,
            $topology,
            \max(1, $readyWorkers),
            new CanonicalClientIdentity(),
            new GlobalRateLimiter($state, \max(1, $readyWorkers), $instanceName),
            $state,
            $bundle,
        );
        $instance->configureGatewayBackendFromEnvironment();

        return self::$instance = $instance;
    }

    public static function instance(): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }
        $instance = (string)(\getenv('WLS_INSTANCE') ?: \getenv('WLS_INSTANCE_NAME') ?: 'default');
        $topology = (string)(\getenv('WLS_RUNTIME_TOPOLOGY') ?: Env::get('wls.runtime.topology', 'auto'));
        $workers = (int)(\getenv('WLS_WORKER_COUNT') ?: Env::get('wls.worker_count', 1));
        return self::boot($instance, $topology, $workers);
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    public function setMaintenanceMode(bool $enabled): void
    {
        $this->maintenanceMode = $enabled;
    }

    public function clearSecurityBans(?string $ip = null, bool $clearAll = false): bool
    {
        $cleared = $this->rateLimiter->clearBans($ip, $clearAll);
        $connectionGates = ConnectionAcceptGatePool::instanceOrNull();
        if ($connectionGates !== null) {
            $cleared = $connectionGates->clearBans($ip, $clearAll) && $cleared;
        }

        return $cleared;
    }

    public function isSecurityBanned(string $ip): bool
    {
        $ip = \trim($ip);
        if ($ip === '') {
            return false;
        }

        return $this->rateLimiter->isBanned($ip);
    }

    /**
     * 本 Worker 的共享内存门面（与 kernel 的限流/策略状态同一实例）。
     *
     * 供同进程的防护观察者复用，避免在请求路径上重复构造第二个门面。
     */
    public function sharedState(): ?MemoryStateFacadeInterface
    {
        return $this->state;
    }

    public function policyDigest(): string
    {
        $this->refreshActivatedBundle();
        return $this->loadedDigest;
    }

    /**
     * Install the newly activated immutable bundle before an activation ACK is
     * emitted. This keeps descriptor compilation in the control plane instead
     * of charging the first request after a hot policy switch.
     */
    public function synchronizeActivatedBundle(string $expectedDigest): void
    {
        $expectedDigest = \strtolower(\trim($expectedDigest));
        $active = RoutingPolicyRegistry::getActiveBundle();
        if (!$active instanceof RuntimePolicyBundle
            || $expectedDigest === ''
            || !\hash_equals($expectedDigest, $active->digest)
        ) {
            throw new \RuntimeException('Activated Worker policy bundle is unavailable or mismatched.');
        }
        if (!\hash_equals($this->loadedDigest, $active->digest)) {
            $this->installBundle($active);
        }
        if (!\hash_equals($this->loadedDigest, $expectedDigest)) {
            throw new \RuntimeException('Worker policy kernel did not install the activated digest.');
        }
    }

    /** @return array{max_header_bytes:int,max_body_bytes:int,max_buffer_bytes:int} */
    public function framingLimits(): array
    {
        $this->refreshActivatedBundle();

        return [
            'max_header_bytes' => $this->maxRequestHeaderBytes,
            'max_body_bytes' => $this->maxRequestBodyBytes,
            'max_buffer_bytes' => $this->maxRequestHeaderBytes + $this->maxRequestBodyBytes,
        ];
    }

    /**
     * Direct Workers share the policy kernel's already-open SharedState facade
     * with the L4 gate; no second policy connection is created per process.
     */
    public function bootConnectionAcceptGatePool(int $workerOrdinal): ConnectionAcceptGatePool
    {
        $this->refreshActivatedBundle();
        return ConnectionAcceptGatePool::boot(
            topology: $this->topology,
            instanceName: $this->instanceName,
            state: $this->state,
            readyWorkers: $this->readyWorkers,
            workerOrdinal: $workerOrdinal,
            initialBundle: $this->bundle,
        );
    }

    /**
     * @param array<string, mixed>|null $parsedFrame Frame metadata returned by
     *        wlsParseHttpRequestFrame() in the transport adapter.
     */
    public function evaluate(
        string $rawRequest,
        string $transportPeer = '',
        ?array $parsedFrame = null,
        bool $forceTrustedProxy = false,
    ): WorkerPolicyDecision
    {
        $this->refreshActivatedBundle();
        $this->reconnectSharedStateIfDue();

        $parsed = $this->parseRequest($rawRequest, $parsedFrame);
        if (isset($parsed['error'])) {
            $shapeIp = $this->identityResolver->normalizePeer($transportPeer) ?: '127.0.0.1';
            $shapeError = (string)$parsed['error'];
            $probeMode = SecurityProbeTokenService::headerHasValidToken(
                \is_array($parsed['headers'] ?? null) ? $parsed['headers'] : []
            );
            // 非法编码 / 畸形目标多为扫描或探测：记攻击日志，短封禁，避免静默 400 无审计。
            // 面板探针 token 有效时仍返回 400，但不 ban、不记真实攻击账。
            // 环回不 ban：本机 Agent/curl 误伤会封死经 nginx 的整站（peer 皆为 127.0.0.1）。
            if (!$probeMode
                && \in_array($shapeError, ['invalid_path', 'invalid_query', 'invalid_target', 'path_traversal'], true)
            ) {
                $loopbackShape = $this->identityResolver->matchesCidr($shapeIp, '127.0.0.0/8')
                    || $this->identityResolver->matchesCidr($shapeIp, '::1/128');
                $blockDuration = $loopbackShape ? 0 : 300;
                if (!$loopbackShape) {
                    $this->rateLimiter->ban($shapeIp, $blockDuration);
                }
                AttackLogService::log(
                    [
                        'is_attack' => true,
                        'type' => 'request_shape',
                        'reason' => 'malformed request target: ' . $shapeError,
                        'should_block' => true,
                    ],
                    [
                        'instance' => $this->instanceName,
                        'ip' => $shapeIp,
                        'domain' => (string)($parsed['host'] ?? ''),
                        'uri' => (string)($parsed['target'] ?? '/'),
                        'method' => (string)($parsed['method'] ?? 'GET'),
                        'user_agent' => (string)(($parsed['headers']['user-agent'] ?? '') ?: ''),
                        'headers' => $this->safeAttackLogHeaders(
                            \is_array($parsed['headers'] ?? null) ? $parsed['headers'] : []
                        ),
                        'block_duration' => $blockDuration,
                    ],
                );
            }
            return $this->deny(
                $parsed,
                $shapeIp,
                false,
                400,
                ($probeMode ? 'probe:' : '') . 'request_shape:' . $shapeError,
            );
        }
        $parsed['client_protocol'] = $parsed['protocol'];

        $trustedProxyCidrs = $this->trustedProxyCidrs;
        if ($this->gatewayBackendToken !== '') {
            $transportIp = $this->identityResolver->normalizePeer($transportPeer);
            $loopbackTransport = $transportIp !== '' && (
                $this->identityResolver->matchesCidr($transportIp, '127.0.0.0/8')
                || $this->identityResolver->matchesCidr($transportIp, '::1/128')
            );
            $receivedToken = \trim((string)($parsed['headers'][self::EDGE_AUTH_HEADER] ?? ''));
            if (!$loopbackTransport
                || \strlen($receivedToken) !== \strlen($this->gatewayBackendToken)
                || !\hash_equals($this->gatewayBackendToken, $receivedToken)
            ) {
                unset(
                    $parsed['headers'][self::EDGE_AUTH_HEADER],
                    $parsed['headers'][self::EDGE_CLIENT_PROTOCOL_HEADER],
                );
                return $this->deny($parsed, $transportIp ?: '0.0.0.0', false, 403, 'gateway_backend_auth');
            }

            $clientProtocol = $this->normalizeEdgeClientProtocol(
                (string)($parsed['headers'][self::EDGE_CLIENT_PROTOCOL_HEADER] ?? '')
            );
            if ($clientProtocol === '') {
                unset(
                    $parsed['headers'][self::EDGE_AUTH_HEADER],
                    $parsed['headers'][self::EDGE_CLIENT_PROTOCOL_HEADER],
                );
                return $this->deny($parsed, $transportIp, false, 400, 'gateway_backend_protocol');
            }
            $parsed['client_protocol'] = $clientProtocol;
            $trustedProxyCidrs = \array_values(\array_unique([
                ...$trustedProxyCidrs,
                '127.0.0.0/8',
                '::1/128',
            ]));
        }
        // Transport authentication metadata is never exposed to application
        // code, logs, FPC keys or module hooks, even when the edge is disabled.
        unset(
            $parsed['headers'][self::EDGE_AUTH_HEADER],
            $parsed['headers'][self::EDGE_CLIENT_PROTOCOL_HEADER],
        );

        $identity = $this->identityResolver->resolve(
            $transportPeer,
            $parsed['headers'],
            $trustedProxyCidrs,
            $forceTrustedProxy,
        );
        $trustedProxy = $identity['trusted_proxy'];
        $refined = ClientIpEventResolver::refine(
            $identity['ip'],
            $trustedProxy,
            $identity['transport_ip'],
            $parsed['headers'],
            $trustedProxyCidrs,
        );
        $clientIp = $refined['ip'];
        $whitelisted = $this->identityResolver->matchesAny($clientIp, $this->whitelistCidrs);
        $probeMode = SecurityProbeTokenService::headerHasValidToken($parsed['headers']);
        $liveBanMode = SecurityProbeTokenService::headerHasValidLiveBanToken($parsed['headers']);
        $piercePass = $this->isPiercePass(
            \is_array($parsed['headers'] ?? null) ? $parsed['headers'] : [],
            $this->parsePierceQuery($parsed['query'] ?? '')
        );
        $envelope = new RequestEnvelope(
            peerIp: $clientIp,
            method: $parsed['method'],
            path: $parsed['path'],
            host: $parsed['host'],
            headers: $parsed['headers'],
            body: $parsed['body'],
            attributes: [
                'target' => $parsed['target'],
                'query' => $parsed['query'],
                'protocol' => $parsed['client_protocol'],
                'transport_protocol' => $parsed['protocol'],
                'trusted_proxy' => $trustedProxy,
                'topology' => $this->topology,
                'policy_digest' => $this->loadedDigest,
                'live_ban_mode' => $liveBanMode,
            ],
        );

        // 探针自助解封：面板会话签发的豁免/实战凭证即可解本连接 peer IP（不依赖 PHP 读到 REMOTE_ADDR）。
        if ($piercePass
            || ($this->isSecurityProbeUnlockPath($parsed['method'], $parsed['path'])
                && ($probeMode || $liveBanMode))
        ) {
            $this->clearSecurityBans($clientIp, false);
        }

        // 已封禁 IP：即便在 CIDR 白名单也要拦（否则无法验收「锁定后访问」）；
        // 探针豁免 token / 探针自助解封路径除外。
        // 爬虫策略 allow 通行证（站内放行 + 友好搜索硬底）：跳过 shared_ban，避免 path_scan
        // 误封 Googlebot 等同 IP 后整站 403 杀收录。非 Origin/攻击 deny 旁路。
        if (!$piercePass
            && !$probeMode
            && !$this->isSecurityProbeSelfServicePath($parsed['path'])
            && $this->rateLimiter->isBanned($clientIp)
            && !$this->isCrawlerAllowPass($parsed['headers'] ?? [], (string)($parsed['host'] ?? ''))
        ) {
            return $this->deny($parsed, $clientIp, $trustedProxy, 403, 'shared_ban');
        }

        // 错误 w_pg 三振：显式携带版本不在主题版本窗口内（含畸形）计 1 次，
        // 第 3 次封 IP 600 秒。穿章/探针/白名单豁免；Cookie 携带不计次。
        if (!$piercePass && !$probeMode && !$whitelisted) {
            $pageGenerationDeny = $this->evaluateInvalidPageGeneration($parsed, $clientIp, $trustedProxy);
            if ($pageGenerationDeny instanceof WorkerPolicyDecision) {
                return $pageGenerationDeny;
            }
        }

        // Only requests which a transport adapter handles as a dedicated
        // system response may use the system-policy bypass. Prefix matches,
        // aliases and unsupported methods must continue through maintenance,
        // quota and attack policies like ordinary application requests.
        $systemPath = $this->isTransportSystemRequest($parsed['method'], $parsed['path']);

        foreach ($this->mandatoryDescriptors as $descriptor) {
            if (!\in_array($this->topology, $descriptor->supportedTopologies, true)) {
                if ($descriptor->critical) {
                    return $this->deny($parsed, $clientIp, $trustedProxy, 503, 'critical_policy_topology');
                }
                continue;
            }
            $decision = $this->evaluateDescriptor($descriptor, $envelope, $parsed, $whitelisted, $systemPath);
            if ($decision instanceof WorkerPolicyDecision) {
                return $decision;
            }
        }

        $headers = $parsed['headers'];
        // Public static assets never consume session/consent cookies. Align with
        // Framework Cookie::static_file() and managed Nginx Cookie stripping so
        // Static L1 / origin never treat browser same-origin Cookie as identity.
        if ($this->isPublicStaticAssetPath((string)$parsed['path'])) {
            unset($headers['cookie'], $headers['authorization']);
        }

        return WorkerPolicyDecision::allow(
            $clientIp,
            $parsed['method'],
            $parsed['protocol'],
            $parsed['target'],
            $parsed['path'],
            $headers,
            $parsed['body'],
            $this->loadedDigest,
            $trustedProxy,
            $this->cachePolicyFlags,
            (string)$parsed['client_protocol'],
        );
    }

    private function configureGatewayBackendFromEnvironment(): void
    {
        $configured = \Weline\Server\Service\Edge\Gateway\GatewayBackendIngressTokenStore::resolveConfiguredTokenEnvironment();
        $this->gatewayBackendToken = $configured['token'];
    }

    private function normalizeEdgeClientProtocol(string $protocol): string
    {
        return match (\strtolower(\trim($protocol))) {
            'h3', 'http3', 'http/3', 'http/3.0' => 'HTTP/3.0',
            'h2', 'http2', 'http/2', 'http/2.0' => 'HTTP/2.0',
            'h1', 'http1', 'http1.1', 'http/1', 'http/1.1' => 'HTTP/1.1',
            default => '',
        };
    }

    private function installBundle(RuntimePolicyBundle $bundle): void
    {
        (new RuntimePolicyValidator())->assertValid($bundle, $this->topology);
        $mandatory = [];
        $trusted = [];
        $whitelist = [];
        $maxHeaderBytes = 65536;
        $maxBodyBytes = 536870912;
        $cachePolicyFlags = 0;
        foreach ($bundle->descriptors as $descriptor) {
            if ($descriptor->stage === PolicyStage::CONNECTION
                || $descriptor->stage === PolicyStage::MANDATORY_REQUEST
                || $descriptor->stage === PolicyStage::DEEP_REQUEST
            ) {
                $mandatory[] = $descriptor;
            }
            if (($descriptor->matcher['type'] ?? '') === 'ip_policy') {
                $trusted = $this->normalizeStringList($descriptor->matcher['trusted_proxy_cidrs'] ?? []);
                $whitelist = $this->normalizeStringList($descriptor->matcher['whitelist_cidrs'] ?? []);
            }
            if (($descriptor->matcher['type'] ?? '') === 'request_limits') {
                $maxHeaderBytes = \max(1024, (int)($descriptor->matcher['max_header_bytes'] ?? 65536));
                $maxBodyBytes = \max(0, (int)($descriptor->matcher['max_body_bytes'] ?? 536870912));
            }
            if ($descriptor->stage !== PolicyStage::CACHE
                || !\in_array($this->topology, $descriptor->supportedTopologies, true)
                || ($descriptor->action['type'] ?? '') !== 'cache_lookup'
                || !($descriptor->matcher['enabled'] ?? true)
            ) {
                continue;
            }

            $methods = $this->normalizeStringList($descriptor->matcher['methods'] ?? []);
            if (!\in_array('GET', $methods, true) && !\in_array('HEAD', $methods, true)) {
                continue;
            }
            $layers = $descriptor->action['layers'] ?? [$descriptor->action['layer'] ?? ''];
            $layers = $this->normalizeStringList(\is_array($layers) ? $layers : []);
            if ($descriptor->id === 'server.cache.static'
                && ($descriptor->matcher['type'] ?? '') === 'static_cache'
                && \in_array('process_l1', $layers, true)
            ) {
                $cachePolicyFlags |= WorkerPolicyDecision::CACHE_STATIC_PROCESS_L1;
            }
            if ($descriptor->id === 'server.cache.fpc' && ($descriptor->matcher['type'] ?? '') === 'fpc') {
                if (\in_array('process_l1', $layers, true)) {
                    $cachePolicyFlags |= WorkerPolicyDecision::CACHE_FPC_PROCESS_L1;
                }
                if (\in_array('shared_l2', $layers, true)) {
                    $cachePolicyFlags |= WorkerPolicyDecision::CACHE_FPC_SHARED_L2;
                }
            }
        }
        $this->bundle = $bundle;
        $this->mandatoryDescriptors = $mandatory;
        $this->trustedProxyCidrs = $trusted;
        $this->whitelistCidrs = $whitelist;
        $this->maxRequestHeaderBytes = $maxHeaderBytes;
        $this->maxRequestBodyBytes = $maxBodyBytes;
        $this->cachePolicyFlags = $cachePolicyFlags;
        $this->loadedDigest = $bundle->digest;
    }

    private function refreshActivatedBundle(): void
    {
        $active = RoutingPolicyRegistry::getActiveBundle();
        if ($active instanceof RuntimePolicyBundle && !\hash_equals($this->loadedDigest, $active->digest)) {
            $this->installBundle($active);
        }
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function evaluateDescriptor(
        RuntimePolicyDescriptor $descriptor,
        RequestEnvelope $envelope,
        array $parsed,
        bool $whitelisted,
        bool $systemPath,
    ): ?WorkerPolicyDecision {
        if ($descriptor->stage === PolicyStage::DEEP_REQUEST && $envelope->body === '') {
            return null;
        }
        $type = (string)($descriptor->matcher['type'] ?? '');
        switch ($type) {
            case 'ip_policy':
                return null;

            case 'host_guard':
                if ($parsed['host'] === '' || !$this->validHost($parsed['host'])) {
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 400, $descriptor->id);
                }
                $allowedHosts = $this->normalizeStringList($descriptor->matcher['allowed_hosts'] ?? []);
                $managedLocalRoots = $this->normalizeStringList($descriptor->matcher['managed_local_roots'] ?? []);
                $hostOnly = $this->hostWithoutPort($parsed['host']);
                $legacyLocalHost = \preg_match('/^weline-p[0-9a-f]{8}\.local$/iD', $hostOnly) === 1;
                $loopbackAllowed = (bool)($descriptor->matcher['allow_loopback'] ?? false)
                    && ($hostOnly === 'localhost' || $hostOnly === '::1' || \str_starts_with($hostOnly, '127.'));
                $managedLocalAllowed = $this->managedSingleLabelHostAllowed($hostOnly, $managedLocalRoots);
                $strict = (bool)($descriptor->matcher['strict'] ?? ($allowedHosts !== []));
                if ($legacyLocalHost || ($strict
                    && !$loopbackAllowed
                    && !$managedLocalAllowed
                    && !$this->hostAllowed($hostOnly, $allowedHosts)
                )) {
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 403, $descriptor->id);
                }
                return null;

            case 'request_limits':
                $maxUri = \max(256, (int)($descriptor->matcher['max_uri_bytes'] ?? 8192));
                $maxHeader = \max(1024, (int)($descriptor->matcher['max_header_bytes'] ?? 65536));
                $maxBody = \max(0, (int)($descriptor->matcher['max_body_bytes'] ?? 536870912));
                if (\strlen($parsed['target']) > $maxUri
                    || $parsed['header_bytes'] > $maxHeader
                    || \strlen($parsed['body']) > $maxBody
                ) {
                    $status = \strlen($parsed['body']) > $maxBody ? 413 : 400;
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], $status, $descriptor->id);
                }
                return null;

            case 'backend_key':
                if ($this->shouldDenyBackendKeyPath($parsed['path'], $descriptor->matcher)) {
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 404, $descriptor->id);
                }
                return null;

            case 'origin_token':
                if ($systemPath || !($descriptor->matcher['enabled'] ?? false)) {
                    return null;
                }
                // Origin authentication follows the same single bypass source
                // as the rest of the policy kernel. Loopback alone is never a
                // credential because it may be a local reverse proxy peer.
                if ($whitelisted) {
                    return null;
                }
                $header = \strtolower((string)($descriptor->matcher['header'] ?? 'X-Weline-Origin-Token'));
                $expectedHash = (string)($descriptor->matcher['token_sha256'] ?? '');
                $received = (string)($envelope->headers[$header] ?? '');
                if ($expectedHash === '' || !\hash_equals($expectedHash, \hash('sha256', $received))) {
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 403, $descriptor->id);
                }
                return null;

            case 'token_bucket':
                if ($whitelisted || $systemPath) {
                    return null;
                }
                $config = \is_array($descriptor->matcher['config'] ?? null) ? $descriptor->matcher['config'] : [];
                if (($config['enabled'] ?? true)
                    && !$this->rateLimiter->allow(
                        'global',
                        $envelope->peerIp,
                        (int)($config['max_requests'] ?? 3000),
                        (int)($config['window'] ?? 60),
                    )
                ) {
                    return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 429, $descriptor->id);
                }
                return null;

            case 'path_token_bucket':
                if ($whitelisted || $systemPath) {
                    return null;
                }
                return $this->evaluatePathRateLimit($descriptor, $envelope, $parsed);

            case 'attack_rules':
            case 'body_attack_rules':
                // 白名单跳过攻击规则；但安全探针 token / 实战封禁凭证仍要跑匹配。
                // probe：deny 不 ban；live-ban：deny 且 ban（验收真实封禁）。
                if ($systemPath) {
                    return null;
                }
                $probeMode = $this->isSecurityProbeRequest($envelope);
                $liveBanMode = !empty($envelope->attributes['live_ban_mode'])
                    || SecurityProbeTokenService::headerHasValidLiveBanToken($envelope->headers);
                $piercePass = $this->isPiercePass(
                    $envelope->headers,
                    $this->parsePierceQuery($envelope->attributes['query'] ?? '')
                );
                if ($piercePass || ($whitelisted && !$probeMode && !$liveBanMode)) {
                    return null;
                }
                if ($type === 'attack_rules') {
                    $pathScan = \is_array($descriptor->matcher['path_scan'] ?? null)
                        ? $descriptor->matcher['path_scan']
                        : [];
                    if (($pathScan['enabled'] ?? false)
                        && $this->shouldTrackPathForScan($envelope)
                        && !$this->isCrawlerAllowPass($envelope->headers, (string)$envelope->host)
                        && !$this->rateLimiter->allowUniquePath(
                            $envelope->peerIp,
                            $envelope->path,
                            (int)($pathScan['max_unique_paths'] ?? 50),
                            (int)($pathScan['window'] ?? 60),
                        )
                    ) {
                        $blockDuration = (int)($pathScan['block_duration'] ?? 600);
                        if (!$probeMode && !$piercePass) {
                            $this->rateLimiter->ban($envelope->peerIp, $blockDuration);
                            AttackLogService::log(
                                [
                                    'is_attack' => true,
                                    'type' => 'path_scan',
                                    'reason' => 'unique request path threshold exceeded',
                                    'should_block' => true,
                                ],
                                [
                                    'instance' => $this->instanceName,
                                    'ip' => $envelope->peerIp,
                                    'domain' => $envelope->host,
                                    'uri' => $envelope->path,
                                    'method' => $envelope->method,
                                    'user_agent' => (string)($envelope->headers['user-agent'] ?? ''),
                                    'headers' => $this->safeAttackLogHeaders($envelope->headers),
                                    'block_duration' => $blockDuration,
                                ],
                            );
                        }
                        return $this->deny(
                            $parsed,
                            $envelope->peerIp,
                            (bool)$envelope->attributes['trusted_proxy'],
                            403,
                            ($probeMode ? 'probe:' : '') . $descriptor->id . ':path_scan',
                        );
                    }
                }
                $attack = $this->matchCompiledAttackRules($descriptor, $envelope, $type === 'body_attack_rules');
                if ($attack !== null) {
                    if (!$probeMode) {
                        $banSeconds = (int)($attack['block_duration'] ?? 300);
                        // 0 = deny this request only (GlobalRateLimiter::ban clamps ttl to >=1)
                        // Crawler allow pass: still deny this request, never poison IP ban list.
                        if ($banSeconds > 0
                            && !$this->isCrawlerAllowPass($envelope->headers, (string)$envelope->host)
                        ) {
                            $this->rateLimiter->ban($envelope->peerIp, $banSeconds);
                        }
                        AttackLogService::log(
                            ['is_attack' => true, 'type' => $attack['type'], 'reason' => $attack['reason'], 'should_block' => true],
                            [
                                'instance' => $this->instanceName,
                                'ip' => $envelope->peerIp,
                                'domain' => $envelope->host,
                                'uri' => $envelope->path,
                                'method' => $envelope->method,
                                'user_agent' => (string)($envelope->headers['user-agent'] ?? ''),
                                'headers' => $this->safeAttackLogHeaders($envelope->headers),
                                'block_duration' => $banSeconds,
                            ],
                        );
                    }
                    return $this->deny(
                        $parsed,
                        $envelope->peerIp,
                        (bool)$envelope->attributes['trusted_proxy'],
                        403,
                        ($probeMode ? 'probe:' : '') . $descriptor->id,
                    );
                }
                return null;

            case 'maintenance_epoch':
                if ($systemPath) {
                    return null;
                }
                // Wait-gift / recovery-check APIs must reach PHP; do not serve static 503 JSON here.
                if ($this->isMaintenanceFrontendApiPath((string)($parsed['path'] ?? ''))) {
                    return null;
                }
                // Maintenance HTML embeds Theme logo/favicon under /Weline/.../*.png (and
                // /static/, /pub/errors/, …). Short-circuiting those to 503 HTML makes
                // the browser show broken images. Align with MaintenanceInterceptor.
                if ($this->isMaintenanceStaticAssetPath((string)($parsed['path'] ?? ''))) {
                    return null;
                }
                // 运维本人不应被自己开启的维护页挡住：面板开启维护时会种 bypass cookie。
                if ($this->isMaintenancePreviewBypass($envelope)) {
                    return null;
                }
                if ($this->maintenanceMode) {
                    return $this->maintenanceResponse(
                        $parsed,
                        $envelope->peerIp,
                        (bool)$envelope->attributes['trusted_proxy'],
                        $descriptor->id,
                    );
                }
                return null;

            default:
                return $descriptor->critical
                    ? $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 503, 'unsupported:' . $descriptor->id)
                    : null;
        }
    }

    /** @param array<string, mixed> $parsed */
    private function evaluatePathRateLimit(
        RuntimePolicyDescriptor $descriptor,
        RequestEnvelope $envelope,
        array $parsed,
    ): ?WorkerPolicyDecision {
        $config = \is_array($descriptor->matcher['config'] ?? null) ? $descriptor->matcher['config'] : [];
        if (!($config['enabled'] ?? true)) {
            return null;
        }
        foreach ((array)($config['rules'] ?? []) as $rule) {
            if (!\is_array($rule) || !($rule['enabled'] ?? true)) {
                continue;
            }
            $prefix = '/' . \trim((string)($rule['path'] ?? ''), '/');
            if ($prefix === '/' || ($envelope->path !== $prefix && !\str_starts_with($envelope->path, $prefix . '/'))) {
                continue;
            }
            if (!$this->rateLimiter->allow(
                'path:' . $prefix,
                $envelope->peerIp,
                (int)($rule['max_requests'] ?? 120),
                (int)($rule['window'] ?? 60),
            )) {
                return $this->deny($parsed, $envelope->peerIp, (bool)$envelope->attributes['trusted_proxy'], 429, $descriptor->id);
            }
        }
        return null;
    }

    private function shouldTrackPathForScan(RequestEnvelope $envelope): bool
    {
        if (!\in_array($envelope->method, ['GET', 'HEAD'], true)) {
            return true;
        }

        $path = \strtolower($envelope->path);
        $slash = \strrpos($path, '/');
        $basename = $slash === false ? $path : \substr($path, $slash + 1);
        if ($basename === '' || \str_starts_with($basename, '.')) {
            return true;
        }

        $dot = \strrpos($basename, '.');
        if ($dot === false || $dot === \strlen($basename) - 1) {
            return true;
        }

        return !isset(self::PATH_SCAN_STATIC_EXTENSIONS[\substr($basename, $dot + 1)]);
    }

    /**
     * @return array{type:string,reason:string,block_duration:int}|null
     */
    private function matchCompiledAttackRules(
        RuntimePolicyDescriptor $descriptor,
        RequestEnvelope $envelope,
        bool $bodyOnly,
    ): ?array {
        $matcher = $descriptor->matcher;
        $malicious = \is_array($matcher['malicious_patterns'] ?? null) ? $matcher['malicious_patterns'] : [];
        if (!$bodyOnly) {
            foreach (['ban_on_path_match', 'protected_paths'] as $ruleName) {
                $rule = \is_array($matcher[$ruleName] ?? null) ? $matcher[$ruleName] : [];
                if (!($rule['enabled'] ?? true)) {
                    continue;
                }
                $pathCandidates = $this->attackPathCandidates($envelope);
                foreach ((array)($rule['paths'] ?? []) as $path) {
                    $path = \strtolower(\trim((string)$path));
                    if ($path === '') {
                        continue;
                    }
                    foreach ($pathCandidates as $candidate) {
                        if (\str_contains($candidate, $path)) {
                            return [
                                'type' => $ruleName,
                                'reason' => 'request path matched a protected policy',
                                'block_duration' => (int)($rule['block_duration'] ?? 1800),
                            ];
                        }
                    }
                }
            }
            $badUa = \is_array($matcher['bad_user_agents'] ?? null) ? $matcher['bad_user_agents'] : [];
            if ($badUa['enabled'] ?? true) {
                // Browser fetch cannot set User-Agent; probe UI mirrors it on
                // X-Weline-Security-Probe-UA only when a valid probe token is present.
                $uaSubjects = [
                    (string)($envelope->headers['user-agent'] ?? $envelope->headers['User-Agent'] ?? ''),
                ];
                if ($this->isSecurityProbeRequest($envelope)) {
                    $probeUa = (string)(
                        $envelope->headers['x-weline-security-probe-ua']
                        ?? $envelope->headers['X-Weline-Security-Probe-UA']
                        ?? ''
                    );
                    if ($probeUa !== '') {
                        $uaSubjects[] = $probeUa;
                    }
                }
                foreach ((array)($badUa['patterns'] ?? []) as $pattern) {
                    foreach ($uaSubjects as $ua) {
                        if ($ua !== '' && $this->safeRegexMatch((string)$pattern, $ua)) {
                            return [
                                'type' => 'bad_user_agent',
                                'reason' => 'user agent matched a blocked policy',
                                'block_duration' => (int)($badUa['block_duration'] ?? 300),
                            ];
                        }
                    }
                }
            }

            $crawlerRule = $this->resolveCrawlerBlockRuleForHost($matcher, (string)($envelope->host ?? ''));
            // Agent discovery documents (.well-known/ard.json, ai-catalog, llms.txt …) are
            // protocol endpoints for arbitrary agents; UA-based crawler_block would make
            // ARD/Lighthouse validators see 403 text instead of the manifest. Genuine
            // attack rules (malicious patterns, bad UA, protected paths, path scan) stay on.
            if (($crawlerRule['enabled'] ?? true)
                && !$this->isAgentDiscoveryDocumentPath($this->attackPathCandidates($envelope))
            ) {
                $hasUaHeader = \array_key_exists('user-agent', $envelope->headers)
                    || \array_key_exists('User-Agent', $envelope->headers);
                $uaSubjects = [];
                if ($hasUaHeader) {
                    $uaSubjects[] = (string)($envelope->headers['user-agent'] ?? $envelope->headers['User-Agent'] ?? '');
                }
                if ($this->isSecurityProbeRequest($envelope)) {
                    $hasProbeUa = \array_key_exists('x-weline-security-probe-ua', $envelope->headers)
                        || \array_key_exists('X-Weline-Security-Probe-UA', $envelope->headers);
                    if ($hasProbeUa) {
                        $uaSubjects[] = (string)(
                            $envelope->headers['x-weline-security-probe-ua']
                            ?? $envelope->headers['X-Weline-Security-Probe-UA']
                            ?? ''
                        );
                    }
                }
                foreach ($uaSubjects as $ua) {
                    $hit = CrawlerBlockCatalog::match($ua, $crawlerRule);
                    if ($hit !== null) {
                        return [
                            'type' => 'crawler_block',
                            'reason' => 'crawler blocked: ' . $hit['name'],
                            'block_duration' => (int)($crawlerRule['block_duration'] ?? 0),
                        ];
                    }
                }
            }
        }
        if ($bodyOnly) {
            if (!($malicious['enabled'] ?? true)) {
                return null;
            }
            if ($this->bodyMatchesCompiledAttackRules($descriptor, $envelope, (array)($malicious['patterns'] ?? []))) {
                return [
                    'type' => 'malicious_body',
                    'reason' => 'request content matched a blocked policy',
                    'block_duration' => (int)($malicious['block_duration'] ?? 3600),
                ];
            }

            return null;
        }

        $subjectSet = $this->attackRuleSubjects($descriptor, $envelope);
        if ($subjectSet['invalid']) {
            return [
                'type' => 'malformed_url_header',
                'reason' => 'URL-like request header decoded to a forbidden control character',
                'block_duration' => (int)($malicious['block_duration'] ?? 3600),
            ];
        }
        if (!($malicious['enabled'] ?? true)) {
            return null;
        }
        foreach ((array)($malicious['patterns'] ?? []) as $pattern) {
            foreach ($subjectSet['subjects'] as $subject) {
                if ($subject !== '' && $this->safeRegexMatch((string)$pattern, $subject)) {
                    return [
                        'type' => 'malicious_uri',
                        'reason' => 'request content matched a blocked policy',
                        'block_duration' => (int)($malicious['block_duration'] ?? 3600),
                    ];
                }
            }
        }
        return null;
    }

    /**
     * Paths used for ban_on_path_match / protected_paths.
     * Prefer envelope path, plus target/path variants (decoded) so rewrite/proxy
     * shapes still hit scanner path policies.
     *
     * @return list<string>
     */
    private function attackPathCandidates(RequestEnvelope $envelope): array
    {
        $candidates = [];
        $push = static function (string $value) use (&$candidates): void {
            $value = \strtolower(\trim($value));
            if ($value === '' || \in_array($value, $candidates, true)) {
                return;
            }
            $candidates[] = $value;
        };

        $push($envelope->path);
        $target = (string)($envelope->attributes['target'] ?? '');
        if ($target !== '') {
            $split = $this->splitRequestTargetPathQuery($target);
            $rawPath = isset($split['error']) ? '' : (string)($split['path'] ?? '');
            if ($rawPath !== '') {
                $push($rawPath);
                foreach ($this->attackDecodeVariants($rawPath) as $variant) {
                    $push($variant);
                }
            }
            $push($target);
        }

        return $candidates;
    }

    /** @return array{subjects:list<string>,invalid:bool} */
    private function attackRuleSubjects(
        RuntimePolicyDescriptor $descriptor,
        RequestEnvelope $envelope,
    ): array {
        $target = (string)($envelope->attributes['target'] ?? $envelope->path);
        $split = $this->splitRequestTargetPathQuery($target);
        if (isset($split['error'])) {
            // Prefer envelope path already validated on the allow path; do not
            // reintroduce PHP parse_url UTF-8 corruption as an "attack".
            $rawPath = $envelope->path;
            $rawQuery = (string)($envelope->attributes['query'] ?? '');
        } else {
            $rawPath = (string)$split['path'] !== '' ? (string)$split['path'] : $envelope->path;
            $rawQuery = (string)$split['raw_query'];
        }

        // 扫描 wire / 一次解码 / 二次解码，堵住 %2527 → %27 → ' 等双重编码绕过。
        $pathVariants = $this->attackDecodeVariants($rawPath);
        $queryVariants = $this->attackDecodeVariants($rawQuery);
        $formQuery = \urldecode($rawQuery);
        if ($formQuery !== '' && !\in_array($formQuery, $queryVariants, true)) {
            $queryVariants[] = $formQuery;
        }

        foreach ([...$pathVariants, ...$queryVariants] as $variant) {
            if ($variant !== '' && !$this->isValidUtf8Text($variant)) {
                return ['subjects' => [], 'invalid' => true];
            }
        }

        $subjects = [];
        $totalBytes = 0;
        foreach ($pathVariants as $pathVariant) {
            foreach ($queryVariants === [] ? [''] : $queryVariants as $query) {
                $canonicalUri = $pathVariant . ($query !== '' ? '?' . $query : '');
                $subject = \substr($canonicalUri, 0, self::MAX_ATTACK_URI_BYTES);
                if (\in_array($subject, $subjects, true)) {
                    continue;
                }
                if ($totalBytes + \strlen($subject) > self::MAX_ATTACK_SUBJECT_BYTES) {
                    continue;
                }
                $subjects[] = $subject;
                $totalBytes += \strlen($subject);
            }
        }
        $selected = $this->normalizeStringList($descriptor->matcher['selected_headers'] ?? []);
        foreach ($selected as $headerName) {
            $headerName = \strtolower($headerName);
            if (!\in_array($headerName, self::SAFE_ATTACK_SCAN_HEADERS, true)) {
                continue;
            }
            $value = (string)($envelope->headers[$headerName] ?? '');
            if ($value === '') {
                continue;
            }
            $headerVariants = $this->attackDecodeVariants($value);
            foreach ($headerVariants as $decodedValue) {
                if (\str_contains($decodedValue, "\0")
                    || \preg_match('/[\r\n]/', $decodedValue) === 1
                    || !$this->isValidUtf8Text($decodedValue)
                ) {
                    return ['subjects' => $subjects, 'invalid' => true];
                }
            }
            foreach ($headerVariants as $headerValue) {
                $subject = $headerName . ': ' . \substr($headerValue, 0, self::MAX_ATTACK_HEADER_BYTES);
                if (\in_array($subject, $subjects, true)) {
                    continue;
                }
                if ($totalBytes + \strlen($subject) > self::MAX_ATTACK_SUBJECT_BYTES) {
                    continue;
                }
                $subjects[] = $subject;
                $totalBytes += \strlen($subject);
            }
        }

        return ['subjects' => $subjects, 'invalid' => false];
    }

    /**
     * @return list<string>
     */
    private function attackDecodeVariants(string $value): array
    {
        $variants = [$value];
        $once = \rawurldecode($value);
        if ($once !== $value) {
            $variants[] = $once;
        }
        $twice = \rawurldecode($once);
        if ($twice !== $once) {
            $variants[] = $twice;
        }

        return \array_values(\array_unique($variants));
    }

    /**
     * @param list<mixed> $patterns
     */
    private function bodyMatchesCompiledAttackRules(
        RuntimePolicyDescriptor $descriptor,
        RequestEnvelope $envelope,
        array $patterns,
    ): bool {
        if ($envelope->body === '' || $patterns === []) {
            return false;
        }
        // Query-bin is a bounded WQB1 binary envelope. Treating its
        // bytes as textual input makes ordinary payload bytes match attack
        // regexes such as `|`, then incorrectly bans the browser client.
        // Its URI, headers, strict packet decoder, same-origin guard and
        // worker-session/signature validation remain independently enforced downstream.
        if ($this->isOpaqueWelineQueryBinPacket($envelope)) {
            return false;
        }
        $chunkBytes = \max(32768, \min(524288, (int)($descriptor->matcher['scan_chunk_bytes'] ?? 262144)));
        $overlapBytes = \max(4096, \min(65536, (int)($descriptor->matcher['scan_overlap_bytes'] ?? 65536)));
        $overlapBytes = \min($overlapBytes, (int)($chunkBytes / 2));

        if ($this->bodyVariantMatchesPatterns($envelope->body, $patterns, $chunkBytes, $overlapBytes)) {
            return true;
        }

        $contentType = \strtolower(\trim((string)($envelope->headers['content-type'] ?? '')));
        $separator = \strpos($contentType, ';');
        if ($separator !== false) {
            $contentType = \trim(\substr($contentType, 0, $separator));
        }
        $urlEncodedTypes = $this->normalizeStringList(
            $descriptor->matcher['urlencoded_content_types'] ?? ['application/x-www-form-urlencoded'],
        );
        if (!\in_array($contentType, $urlEncodedTypes, true)) {
            return false;
        }

        // Decode the form body exactly once. The decoded value is bounded by
        // request_limits and each PCRE still sees only a bounded chunk.
        $decodedBody = \urldecode($envelope->body);
        return $decodedBody !== $envelope->body
            && $this->bodyVariantMatchesPatterns($decodedBody, $patterns, $chunkBytes, $overlapBytes);
    }

    private function isOpaqueWelineQueryBinPacket(RequestEnvelope $envelope): bool
    {
        if (\strtoupper($envelope->method) !== 'POST'
            || \strtolower($envelope->path) !== \strtolower(Env::getFrontendQueryBinPath())
            || \strlen($envelope->body) < 5
        ) {
            return false;
        }

        $contentType = \strtolower(\trim((string)($envelope->headers['content-type'] ?? '')));
        $separator = \strpos($contentType, ';');
        if ($separator !== false) {
            $contentType = \trim(\substr($contentType, 0, $separator));
        }
        if ($contentType !== WelineBinaryCodec::CONTENT_TYPE) {
            return false;
        }

        return \str_starts_with($envelope->body, WelineBinaryCodec::MAGIC)
            && \ord($envelope->body[4]) === WelineBinaryCodec::VERSION;
    }

    /**
     * @param list<mixed> $patterns
     */
    private function bodyVariantMatchesPatterns(
        string $body,
        array $patterns,
        int $chunkBytes,
        int $overlapBytes,
    ): bool {
        $bodyBytes = \strlen($body);
        for ($offset = 0; $offset < $bodyBytes; $offset += $chunkBytes) {
            $start = \max(0, $offset - $overlapBytes);
            $length = \min($bodyBytes - $start, $chunkBytes + $overlapBytes);
            $chunk = \substr($body, $start, $length);
            foreach ($patterns as $pattern) {
                if ($this->safeRegexMatch((string)$pattern, $chunk)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, string> $headers @return array<string, string> */
    private function safeAttackLogHeaders(array $headers): array
    {
        $safe = [];
        foreach (self::SAFE_ATTACK_LOG_HEADERS as $name) {
            $value = (string)($headers[$name] ?? '');
            if ($value !== '') {
                $safe[$name] = \substr($value, 0, self::MAX_ATTACK_HEADER_BYTES);
            }
        }

        return $safe;
    }

    private function isTransportSystemRequest(string $method, string $path): bool
    {
        if ($method !== 'GET') {
            return false;
        }
        if ($path === '/_wls/health') {
            return true;
        }

        return \preg_match('#^/\.well-known/acme-challenge/[A-Za-z0-9_-]{1,256}/?$#D', $path) === 1;
    }

    /**
     * Public agent/AI discovery documents served for any HTTP client.
     *
     * These are advertised in the page head (rel="ard", rel="ai-catalog", llms) and are
     * fetched by validators that do not send a browser UA. UA-based crawler_block must not
     * turn them into a 403 text body; provider-specific rules (malicious patterns, bad UA,
     * protected paths, path scan) still apply.
     *
     * @param list<string> $pathCandidates
     */
    private function isAgentDiscoveryDocumentPath(array $pathCandidates): bool
    {
        static $documents = [
            '/.well-known/ard.json' => true,
            '/.well-known/ai-catalog.json' => true,
            '/.well-known/tdmrep.json' => true,
            '/.well-known/trust.txt' => true,
            '/ai.txt' => true,
            '/llms.txt' => true,
            '/llms-full.txt' => true,
        ];

        foreach ($pathCandidates as $candidate) {
            $path = \strtolower(\trim((string)$candidate));
            if ($path === '') {
                continue;
            }
            $queryAt = \strpos($path, '?');
            if ($queryAt !== false) {
                $path = \substr($path, 0, $queryAt);
            }
            $path = '/' . \trim($path, '/');
            if (isset($documents[$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Maintenance frontend APIs (wait-gift + lightweight recovery-check).
     * These are intentionally allowed through the policy short-circuit so
     * Weline_Maintenance can mint/validate file-ledger tokens without DB,
     * and recovery probes never render business HTML.
     */
    private function isMaintenanceFrontendApiPath(string $path): bool
    {
        $pathOnly = (string)(\parse_url($path, \PHP_URL_PATH) ?: $path);

        return \str_starts_with($pathOnly, '/maintenance/frontend/wait-gift')
            || \str_starts_with($pathOnly, '/maintenance/frontend/recovery-check');
    }

    /**
     * Public fingerprinted static assets (module view/statics, pub/static, common
     * binary extensions). Same path set as the maintenance static whitelist.
     */
    public function isPublicStaticAssetPath(string $path): bool
    {
        return $this->isMaintenanceStaticAssetPath($path);
    }

    /**
     * Static assets that must reach PHP/static serving during maintenance.
     *
     * Mirrors Weline\Maintenance\Observer\MaintenanceInterceptor white-list:
     * extension fan-out plus /static/, /pub/static/, /pub/media/, /pub/errors/,
     * and /view/statics/ module assets. Theme default logo lives at
     * /Weline/Theme/view/theme/.../logo.png and is matched by extension.
     */
    private function isMaintenanceStaticAssetPath(string $path): bool
    {
        $pathOnly = (string)(\parse_url($path, \PHP_URL_PATH) ?: $path);
        $lower = \strtolower($pathOnly);

        if (\str_starts_with($lower, '/static/')
            || \str_starts_with($lower, '/pub/static/')
            || \str_starts_with($lower, '/pub/media/')
            || \str_starts_with($lower, '/pub/errors/')
            || \str_contains($lower, '/view/statics/')
        ) {
            return true;
        }

        $slash = \strrpos($lower, '/');
        $basename = $slash === false ? $lower : \substr($lower, $slash + 1);
        if ($basename === '' || \str_starts_with($basename, '.')) {
            return false;
        }

        $dot = \strrpos($basename, '.');
        if ($dot === false || $dot === \strlen($basename) - 1) {
            return false;
        }

        return isset(self::PATH_SCAN_STATIC_EXTENSIONS[\substr($basename, $dot + 1)]);
    }

    /**
     * @return array{method:string,protocol:string,target:string,path:string,query:string,host:string,headers:array<string,string>,body:string,header_bytes:int,error?:string}
     */
    private function parseRequest(string $rawRequest, ?array $parsedFrame = null): array
    {
        if (\is_array($parsedFrame)
            && ($parsedFrame['status'] ?? '') === 'complete'
            && (int)($parsedFrame['consumed'] ?? 0) === \strlen($rawRequest)
            && isset(
                $parsedFrame['method'],
                $parsedFrame['target'],
                $parsedFrame['protocol'],
                $parsedFrame['headers'],
                $parsedFrame['body'],
            )
        ) {
            return $this->parseValidatedFrame($parsedFrame);
        }

        $frame = \wlsParseHttpRequestFrame(
            $rawRequest,
            $this->maxRequestHeaderBytes,
            $this->maxRequestBodyBytes,
        );
        if (($frame['status'] ?? '') !== 'complete'
            || (int)($frame['consumed'] ?? 0) !== \strlen($rawRequest)
        ) {
            return $this->invalidParsed(
                (string)($frame['error'] ?? '') !== ''
                    ? (string)$frame['error']
                    : 'invalid_message_framing'
            );
        }

        $headerEnd = \strpos($rawRequest, "\r\n\r\n");
        if ($headerEnd === false || $headerEnd > 1024 * 1024) {
            return $this->invalidParsed('incomplete_headers');
        }
        $headerBlock = \substr($rawRequest, 0, $headerEnd);
        $body = \substr($rawRequest, $headerEnd + 4);
        $lines = \explode("\r\n", $headerBlock);
        $requestLine = \array_shift($lines);
        if (!\is_string($requestLine)
            || \preg_match('/^([A-Z][A-Z0-9-]{0,31})\s+(\S{1,65535})\s+HTTP\/(1\.0|1\.1)$/D', $requestLine, $match) !== 1
        ) {
            return $this->invalidParsed('invalid_request_line');
        }
        $method = \strtoupper($match[1]);
        $protocol = 'HTTP/' . $match[3];
        $target = $match[2];

        // 先解析 headers，再验 path/query：畸形目标仍要能读到 probe token，避免误 ban。
        $headers = [];
        foreach ($lines as $line) {
            if ($line === '' || \str_starts_with($line, ' ') || \str_starts_with($line, "\t")) {
                return $this->invalidParsed('invalid_header_folding', $headers);
            }
            $separator = \strpos($line, ':');
            if ($separator === false) {
                return $this->invalidParsed('invalid_header', $headers);
            }
            $name = \strtolower(\trim(\substr($line, 0, $separator)));
            $value = \trim(\substr($line, $separator + 1));
            if ($name === '' || \preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/D', $name) !== 1
                || \preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1
            ) {
                return $this->invalidParsed('invalid_header', $headers);
            }
            $headers[$name] = isset($headers[$name])
                ? (
                    $name === 'cookie'
                        ? $headers[$name] . '; ' . $value
                        : $headers[$name] . ', ' . $value
                )
                : $value;
        }

        $split = $this->splitRequestTargetPathQuery($target);
        if (isset($split['error'])) {
            return $this->invalidParsed((string)$split['error'], $headers, $target);
        }
        $normalized = $this->normalizeAndValidatePathQuery(
            (string)$split['path'],
            (string)$split['raw_query'],
        );
        if (isset($normalized['error'])) {
            return $this->invalidParsed((string)$normalized['error'], $headers, $target);
        }
        $path = (string)$normalized['path'];
        $query = (string)$normalized['query'];

        $host = (string)($headers['host'] ?? '');
        if ($host === '') {
            return $this->invalidParsed('missing_host', $headers, $target);
        }
        if (!$this->requestTargetMatchesHost($target, $host)) {
            return $this->invalidParsed('target_host_mismatch', $headers, $target);
        }
        return [
            'method' => $method,
            'protocol' => $protocol,
            'target' => $target,
            'path' => $path,
            'query' => $query,
            'host' => $host,
            'headers' => $headers,
            'body' => $body,
            'header_bytes' => $headerEnd + 4,
        ];
    }

    /**
     * Consume the transport's already validated immutable frame without a
     * second request-line/header scan.
     *
     * @param array<string, mixed> $frame
     * @return array{method:string,protocol:string,target:string,path:string,query:string,host:string,headers:array<string,string>,body:string,header_bytes:int,error?:string}
     */
    private function parseValidatedFrame(array $frame): array
    {
        $target = (string)$frame['target'];
        $rawHeaders = \is_array($frame['headers'] ?? null) ? $frame['headers'] : [];
        $headers = [];
        foreach ($rawHeaders as $name => $value) {
            $key = \strtolower(\trim((string)$name));
            if ($key === '') {
                continue;
            }
            if (\is_array($value)) {
                $value = (string)($value[0] ?? '');
            }
            $headers[$key] = (string)$value;
        }
        $split = $this->splitRequestTargetPathQuery($target);
        if (isset($split['error'])) {
            return $this->invalidParsed((string)$split['error'], $headers, $target);
        }
        $normalized = $this->normalizeAndValidatePathQuery(
            (string)$split['path'],
            (string)$split['raw_query'],
        );
        if (isset($normalized['error'])) {
            return $this->invalidParsed((string)$normalized['error'], $headers, $target);
        }
        $path = (string)$normalized['path'];
        $query = (string)$normalized['query'];

        $host = (string)($headers['host'] ?? '');
        if ($host === '') {
            return $this->invalidParsed('missing_host', $headers, $target);
        }
        if (!$this->requestTargetMatchesHost($target, $host)) {
            return $this->invalidParsed('target_host_mismatch', $headers, $target);
        }
        $protocol = $this->normalizeValidatedProtocol((string)$frame['protocol']);
        if ($protocol === null) {
            return $this->invalidParsed('invalid_protocol', $headers, $target);
        }

        return [
            'method' => (string)$frame['method'],
            'protocol' => $protocol,
            'target' => $target,
            'path' => $path,
            'query' => $query,
            'host' => $host,
            'headers' => $headers,
            'body' => (string)$frame['body'],
            'header_bytes' => (int)($frame['header_bytes'] ?? 0),
        ];
    }

    private function normalizeValidatedProtocol(string $protocol): ?string
    {
        return match (\strtoupper(\trim($protocol))) {
            'HTTP/1.0' => 'HTTP/1.0',
            'HTTP/1.1' => 'HTTP/1.1',
            'H2', 'HTTP/2', 'HTTP/2.0' => 'HTTP/2',
            'H3', 'HTTP/3', 'HTTP/3.0' => 'HTTP/3',
            default => null,
        };
    }

    /**
     * Reject non-UTF-8 request text before it reaches Url rewrite / PDO.
     * Empty strings are allowed (no query).
     */
    private function isValidUtf8Text(string $value): bool
    {
        return $value === '' || \preg_match('//u', $value) === 1;
    }

    private function isSecurityProbeRequest(RequestEnvelope $envelope): bool
    {
        return SecurityProbeTokenService::headerHasValidToken($envelope->headers);
    }

    /**
     * FPC 通行章：URL query / Cookie 带安装级打穿章时，视为受信运维流量。
     * 与 probe token 的区别：长命、可轮换、后台可查；因此语义是"解封 + 跳过攻击规则"。
     */
    private function isPiercePass(array $headers, array $query): bool
    {
        $cookie = $headers['cookie'] ?? '';
        if (\is_array($cookie)) {
            $cookie = \implode('; ', $cookie);
        }
        return \Weline\Framework\Http\Fpc\FpcPierceStamp::hasValidStamp($query, (string)$cookie);
    }

    /**
     * parseRequest 产出的 query 是**原始查询串**（字符串），不是数组；
     * 直接当数组用会让 URL 上的 ?w_fpc_pierce= 被静默丢弃，只剩 Cookie 生效。
     *
     * @return array<string, mixed>
     */
    private function parsePierceQuery(mixed $rawQuery): array
    {
        if (\is_array($rawQuery)) {
            return $rawQuery;
        }
        $raw = \trim((string)$rawQuery);
        if ($raw === '') {
            return [];
        }
        $query = [];
        \parse_str($raw, $query);

        return \is_array($query) ? $query : [];
    }

    /**
     * 被封禁后仍可访问的探针自助路径（刷新会话 / 解封本机 IP）。
     */
    private function isSecurityProbeSelfServicePath(string $path): bool
    {
        $path = \strtolower(\rtrim(\trim($path), '/') ?: '/');
        return $path === '/server/test/wls-security-probes'
            || \str_starts_with($path, '/server/test/wls-security-probes/');
    }

    private function isSecurityProbeUnlockPath(string $method, string $path): bool
    {
        if (!\in_array(\strtoupper(\trim($method)), ['POST', 'GET'], true)) {
            return false;
        }
        $path = \strtolower(\rtrim(\trim($path), '/') ?: '/');

        return $path === '/server/test/wls-security-probes/unlock';
    }

    /**
     * Split request-target into path + raw query without PHP parse_url.
     * Delegates to {@see Url::splitRequestTargetPathQuery()} (parse_url corrupts bare UTF-8).
     *
     * @return array{path:string,raw_query:string}|array{error:string}
     */
    private function splitRequestTargetPathQuery(string $target): array
    {
        return Url::splitRequestTargetPathQuery($target);
    }

    /**
     * Validate wire path/query UTF-8, then decode and re-validate.
     * Detection stays; the true source is request bytes, not parse_url debris.
     *
     * @return array{path:string,query:string}|array{error:string}
     */
    private function normalizeAndValidatePathQuery(string $rawPath, string $rawQuery): array
    {
        if ($rawPath === '' || !$this->isValidUtf8Text($rawPath)) {
            return ['error' => 'invalid_path'];
        }
        if (!$this->isValidUtf8Text($rawQuery)
            || \str_contains($rawQuery, "\0")
            || \preg_match('/[\r\n]/', $rawQuery) === 1
        ) {
            return ['error' => 'invalid_query'];
        }

        $decodedPath = \rawurldecode($rawPath);
        if (\str_contains($decodedPath, "\0")
            || \str_contains($decodedPath, '\\')
            || \str_contains($decodedPath, '://')
            || !$this->isValidUtf8Text($decodedPath)
        ) {
            return ['error' => 'invalid_path'];
        }
        foreach (\explode('/', $decodedPath) as $segment) {
            if ($segment === '..' || $segment === '.') {
                return ['error' => 'path_traversal'];
            }
        }
        $path = '/' . \ltrim((string)(\preg_replace('#/+#', '/', $decodedPath) ?? $decodedPath), '/');

        $query = $rawQuery === '' ? '' : \rawurldecode($rawQuery);
        if (\str_contains($query, "\0")
            || \preg_match('/[\r\n]/', $query) === 1
            || !$this->isValidUtf8Text($query)
        ) {
            return ['error' => 'invalid_query'];
        }

        return ['path' => $path, 'query' => $query];
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array{method:string,protocol:string,target:string,path:string,query:string,host:string,headers:array<string,string>,body:string,header_bytes:int,error:string}
     */
    private function invalidParsed(string $reason, array $headers = [], string $target = '/'): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $key = \strtolower(\trim((string)$name));
            if ($key === '') {
                continue;
            }
            if (\is_array($value)) {
                $value = (string)($value[0] ?? '');
            }
            $normalized[$key] = (string)$value;
        }
        $safeTarget = $target !== '' ? $target : '/';

        return [
            'method' => 'GET',
            'protocol' => 'HTTP/1.1',
            'target' => $safeTarget,
            'path' => '/',
            'query' => '',
            'host' => (string)($normalized['host'] ?? ''),
            'headers' => $normalized,
            'body' => '',
            'header_bytes' => 0,
            'error' => $reason,
        ];
    }

    /**
     * @param array<string, mixed> $matcher
     */
    /**
     * Fast-reject unkeyed `/admin*` and wrong/stale secret-shaped area keys
     * before FPC/Router/theme work. Correct configured area prefixes never deny.
     *
     * @param array<string, mixed> $matcher
     */
    private function shouldDenyBackendKeyPath(string $path, array $matcher): bool
    {
        $segments = \array_values(\array_filter(\explode('/', \trim($path, '/')), static fn(string $part): bool => $part !== ''));
        if ($segments === []) {
            return false;
        }

        $knownPrefixes = $this->knownAreaRoutePrefixes($matcher);
        $first = (string)$segments[0];
        foreach ($knownPrefixes as $known) {
            if ($known !== '' && \hash_equals($known, $first)) {
                return false;
            }
        }

        // Stale/guessed secret key (e.g. old bookmark after reinstall): tiny 404,
        // never storefront theme work. Charset matches Text::random_string +
        // historical admin_* keys; hyphens (SEO slugs) never match.
        if (!$this->isLocalizationSegment($first) && $this->looksLikeSecretAreaKey($first)) {
            return true;
        }

        $index = 0;
        while ($index < 2 && isset($segments[$index]) && $this->isLocalizationSegment($segments[$index])) {
            $index++;
        }
        $candidate = \strtolower((string)($segments[$index] ?? ''));
        foreach ((array)($matcher['protected_prefixes'] ?? ['admin']) as $protected) {
            if ($candidate === \strtolower(\trim((string)$protected, '/'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $matcher
     * @return list<string>
     */
    private function knownAreaRoutePrefixes(array $matcher): array
    {
        $out = [];
        foreach (['backend_prefix', 'rest_backend_prefix', 'rest_frontend_prefix'] as $key) {
            $prefix = \trim((string)($matcher[$key] ?? ''), '/');
            if ($prefix !== '') {
                $out[] = $prefix;
            }
        }
        foreach ((array)($matcher['known_area_prefixes'] ?? []) as $prefix) {
            $normalized = \trim((string)$prefix, '/');
            if ($normalized !== '') {
                $out[] = $normalized;
            }
        }
        return \array_values(\array_unique($out));
    }

    /**
     * Secret-shaped first segment: Framework area keys are random alnum
     * (often 32) or historical `admin_*` tokens — not hyphenated SEO slugs.
     */
    private function looksLikeSecretAreaKey(string $segment): bool
    {
        if (\preg_match('/\A[A-Za-z0-9_]{16,64}\z/', $segment) !== 1) {
            return false;
        }
        return \preg_match('/[A-Za-z]/', $segment) === 1
            && \preg_match('/\d/', $segment) === 1;
    }

    /**
     * Crawler-policy allow pass for this Host + UA (site allow entries + friendly floor).
     *
     * @param array<string, mixed> $headers
     */
    private function isCrawlerAllowPass(array $headers, string $host): bool
    {
        $ua = '';
        if (\array_key_exists('user-agent', $headers)) {
            $ua = \is_array($headers['user-agent'])
                ? (string)($headers['user-agent'][0] ?? '')
                : (string)$headers['user-agent'];
        } elseif (\array_key_exists('User-Agent', $headers)) {
            $ua = \is_array($headers['User-Agent'])
                ? (string)($headers['User-Agent'][0] ?? '')
                : (string)$headers['User-Agent'];
        }
        $ua = \trim($ua);
        if ($ua === '') {
            return false;
        }

        $matcher = $this->attackRulesMatcher();
        $rule = $matcher !== []
            ? $this->resolveCrawlerBlockRuleForHost($matcher, $host)
            : [];

        return CrawlerBlockCatalog::isAllowPass($ua, $rule);
    }

    /**
     * @return array<string, mixed>
     */
    private function attackRulesMatcher(): array
    {
        foreach ($this->mandatoryDescriptors as $descriptor) {
            $type = (string)($descriptor->matcher['type'] ?? '');
            if ($type === 'attack_rules'
                || (string)($descriptor->id ?? '') === 'server.request.attack_guard'
            ) {
                return \is_array($descriptor->matcher ?? null) ? $descriptor->matcher : [];
            }
        }

        return [];
    }

    /**
     * Prefer website-synced domain_overrides[host].rules.crawler_block; fall back to global.
     *
     * @param array<string, mixed> $matcher
     * @return array<string, mixed>
     */
    private function resolveCrawlerBlockRuleForHost(array $matcher, string $host): array
    {
        $base = \is_array($matcher['crawler_block'] ?? null) ? $matcher['crawler_block'] : [];
        $host = $this->hostWithoutPort(\strtolower(\trim($host)));
        if ($host === '') {
            return $base;
        }

        $domainOverrides = \is_array($matcher['domain_overrides'] ?? null) ? $matcher['domain_overrides'] : [];
        if (!($domainOverrides['enabled'] ?? true)) {
            return $base;
        }
        $domains = \is_array($domainOverrides['domains'] ?? null) ? $domainOverrides['domains'] : [];
        $override = \is_array($domains[$host] ?? null) ? $domains[$host] : [];
        if ($override === [] || !($override['enabled'] ?? true)) {
            return $base;
        }
        $overrideRules = \is_array($override['rules'] ?? null) ? $override['rules'] : [];
        if (!\is_array($overrideRules['crawler_block'] ?? null)) {
            return $base;
        }

        $siteRule = $overrideRules['crawler_block'];
        // Website policies publish explicit entries — replace wholesale, do not recursive-merge lists.
        if (\is_array($siteRule['entries'] ?? null) && $siteRule['entries'] !== []) {
            return $siteRule;
        }

        $merged = \array_replace_recursive($base, $siteRule);
        foreach (['disabled_builtin_ids', 'custom_entries', 'entries'] as $listKey) {
            if (\array_key_exists($listKey, $siteRule) && \is_array($siteRule[$listKey])) {
                $merged[$listKey] = \array_values($siteRule[$listKey]);
            }
        }

        return $merged;
    }

    private function isLocalizationSegment(string $segment): bool
    {
        return \preg_match('/^[A-Z]{3}$/D', $segment) === 1
            || \preg_match('/^[a-z]{2,3}(?:[-_][A-Za-z]{2,8}){1,2}$/D', $segment) === 1;
    }

    private function validHost(string $host): bool
    {
        if ($host === '' || \strlen($host) > 255 || \preg_match('~[\x00-\x20\x7f\\\\/]~', $host) === 1) {
            return false;
        }
        if ($host[0] === '[') {
            if (\preg_match('/^\[([^]]+)\](?::([0-9]{1,5}))?$/D', $host, $match) !== 1
                || \filter_var($match[1], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) === false
            ) {
                return false;
            }
            return !isset($match[2]) || $this->validHostPort($match[2]);
        }
        if (\preg_match('/^([^:]+)(?::([0-9]{1,5}))?$/D', $host, $match) !== 1) {
            return false;
        }
        $hostname = $match[1];
        if (\strlen($hostname) > 253) {
            return false;
        }
        foreach (\explode('.', $hostname) as $label) {
            if ($label === ''
                || \strlen($label) > 63
                || \preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $label) !== 1
            ) {
                return false;
            }
        }

        return !isset($match[2]) || $this->validHostPort($match[2]);
    }

    private function validHostPort(string $port): bool
    {
        $port = (int)$port;
        return $port >= 1 && $port <= 65535;
    }

    private function requestTargetMatchesHost(string $target, string $host): bool
    {
        if (\str_starts_with($target, '//')) {
            return false;
        }
        try {
            $parts = \parse_url($target);
        } catch (\ValueError) {
            return false;
        }
        if (!\is_array($parts)) {
            return false;
        }
        $scheme = \strtolower((string)($parts['scheme'] ?? ''));
        $targetHost = \strtolower(\rtrim((string)($parts['host'] ?? ''), '.'));
        if ($scheme === '' && $targetHost === '') {
            return \str_starts_with($target, '/');
        }
        if (!\in_array($scheme, ['http', 'https'], true)
            || $targetHost === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            return false;
        }
        try {
            $header = \parse_url($scheme . '://' . $host);
        } catch (\ValueError) {
            return false;
        }
        if (!\is_array($header)) {
            return false;
        }
        $headerHost = \strtolower(\rtrim((string)($header['host'] ?? ''), '.'));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        return $headerHost !== ''
            && \hash_equals($targetHost, $headerHost)
            && (int)($parts['port'] ?? $defaultPort) === (int)($header['port'] ?? $defaultPort);
    }

    /** @param list<string> $allowedHosts */
    private function hostAllowed(string $host, array $allowedHosts): bool
    {
        $hostOnly = $this->hostWithoutPort($host);
        foreach ($allowedHosts as $allowed) {
            $allowed = $this->hostWithoutPort($allowed);
            if ($allowed === $hostOnly || (\str_starts_with($allowed, '*.') && \str_ends_with($hostOnly, \substr($allowed, 1)))) {
                return true;
            }
        }
        return false;
    }

    private function hostWithoutPort(string $host): string
    {
        $host = \strtolower(\trim($host));
        if ($host === '') {
            return '';
        }
        if ($host[0] === '[') {
            $end = \strpos($host, ']');
            return $end === false ? $host : \substr($host, 1, $end - 1);
        }
        if (\substr_count($host, ':') === 1) {
            $host = (string)\explode(':', $host, 2)[0];
        }

        return \rtrim($host, '.');
    }

    /** @param list<string> $roots */
    private function managedSingleLabelHostAllowed(string $host, array $roots): bool
    {
        foreach ($roots as $root) {
            $root = \strtolower(\trim($root, '.'));
            $suffix = '.' . $root;
            if ($root === '' || !\str_ends_with($host, $suffix)) {
                continue;
            }
            $label = \substr($host, 0, -\strlen($suffix));
            if ($label !== '' && !\str_contains($label, '.')
                && \preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D', $label) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    private function safeRegexMatch(string $pattern, string $subject): bool
    {
        if ($pattern === '' || \strlen($pattern) > 1024 || \strlen($subject) > 2 * 1024 * 1024) {
            return false;
        }
        return @\preg_match($pattern, $subject) === 1;
    }

    /** @param mixed $value @return list<string> */
    private function normalizeStringList(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $normalized = [];
        foreach ($value as $item) {
            $item = \trim((string)$item);
            if ($item !== '') {
                $normalized[] = $item;
            }
        }
        return \array_values(\array_unique($normalized));
    }

    /**
     * 显式 `w_pg` 版本门禁：不在主题版本支持窗口内视为乱填版本。
     *
     * 合法 = 当前页桶 token、注册表窗口内 servable 主题版本推导 token、或该 Host
     * 已建桶目录；其余（含畸形）经共享限流计数，前 2 次放行（版本纠正服务），
     * 第 3 次封禁 600 秒并当场拒绝。回环/边缘 IP 的封禁由 GlobalRateLimiter 跳过。
     *
     * @param array<string, mixed> $parsed
     */
    private function evaluateInvalidPageGeneration(array $parsed, string $clientIp, bool $trustedProxy): ?WorkerPolicyDecision
    {
        $method = \strtoupper(\trim((string)($parsed['method'] ?? '')));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        $path = (string)($parsed['path'] ?? '/');
        if ($path === '' || $this->isPublicStaticAssetPath($path) || \str_starts_with($path, '/api/')) {
            return null;
        }
        $query = (string)($parsed['query'] ?? '');
        if ($query === '' || !\str_contains($query, 'w_pg=')) {
            return null;
        }

        $requested = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::requestedPageGeneration('/?' . $query);
        if (($requested['present'] ?? false) !== true) {
            return null;
        }

        $token = $requested['token'] ?? null;
        // 合法 = 当前页桶，或主题版本支持窗口内（注册表按 generation_uid 实时推导）。
        if (\is_string($token) && $token !== ''
            && ($token === \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::pageGenerationToken()
                || \Weline\Framework\Deploy\GenerationRegistry::isSupportedPageToken($token))
        ) {
            return null;
        }

        if (!$this->rateLimiter->allow('invalid_page_generation', $clientIp, 2, 600)) {
            $this->rateLimiter->ban($clientIp, 600);

            return $this->deny($parsed, $clientIp, $trustedProxy, 403, 'invalid_page_generation');
        }

        return null;
    }

    /** @param array<string, mixed> $parsed */
    private function deny(array $parsed, string $clientIp, bool $trustedProxy, int $status, string $reason): WorkerPolicyDecision
    {
        $reasonPhrase = match ($status) {
            400 => 'Bad Request',
            403 => 'Forbidden',
            404 => 'Not Found',
            413 => 'Request Entity Too Large',
            429 => 'Too Many Requests',
            503 => 'Service Unavailable',
            default => 'Rejected',
        };
        $host = '';
        $headersIn = \is_array($parsed['headers'] ?? null) ? $parsed['headers'] : [];
        foreach (['host', 'x-forwarded-host'] as $headerName) {
            $candidate = \trim((string)($headersIn[$headerName] ?? ''));
            if ($candidate !== '') {
                $host = $candidate;
                break;
            }
        }
        $safeHeaders = $this->safeAttackLogHeaders($headersIn);
        @\error_log(\json_encode([
            'channel' => 'wls.policy.deny',
            'reason' => $reason,
            'status' => $status,
            'digest' => $this->loadedDigest,
            'host' => $host,
            'peer' => $clientIp,
            'trusted_proxy' => $trustedProxy,
            'method' => (string)($parsed['method'] ?? 'GET'),
            'path' => (string)($parsed['path'] ?? '/'),
            'instance' => $this->instanceName,
            'user_agent' => (string)($headersIn['user-agent'] ?? ''),
            'headers' => $safeHeaders,
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: (
            '[wls.policy.deny] reason=' . $reason
            . ' digest=' . $this->loadedDigest
            . ' peer=' . $clientIp
            . ' host=' . $host
        ));
        $body = $reasonPhrase;
        $headers = "Content-Type: text/plain; charset=utf-8\r\n"
            . 'Content-Length: ' . \strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . 'X-WLS-Policy-Digest: ' . $this->loadedDigest . "\r\n";
        if ($this->shouldExposeDenyReasonHeader()) {
            $headers .= 'X-WLS-Deny-Reason: ' . $this->sanitizeDenyReasonHeader($reason) . "\r\n";
        }
        if ($status === 429) {
            $headers .= "Retry-After: 1\r\n";
        }
        $response = "HTTP/1.1 {$status} {$reasonPhrase}\r\n{$headers}\r\n{$body}";
        return WorkerPolicyDecision::deny(
            $clientIp,
            (string)($parsed['method'] ?? 'GET'),
            (string)($parsed['protocol'] ?? 'HTTP/1.1'),
            (string)($parsed['target'] ?? '/'),
            (string)($parsed['path'] ?? '/'),
            $headersIn,
            (string)($parsed['body'] ?? ''),
            $response,
            $reason,
            $this->loadedDigest,
            $trustedProxy,
        );
    }

    /**
     * Default ON: P0 showed digest-only 403s were misread as Host Guard.
     * Opt-out: wls.policy.expose_deny_reason=false or WLS_POLICY_EXPOSE_DENY_REASON=0.
     */
    private function shouldExposeDenyReasonHeader(): bool
    {
        if ($this->exposeDenyReasonHeader !== null) {
            return $this->exposeDenyReasonHeader;
        }
        $envFlag = \strtolower(\trim((string)\getenv('WLS_POLICY_EXPOSE_DENY_REASON')));
        if ($envFlag === '0' || $envFlag === 'false' || $envFlag === 'no' || $envFlag === 'off') {
            return $this->exposeDenyReasonHeader = false;
        }
        if ($envFlag === '1' || $envFlag === 'true' || $envFlag === 'yes' || $envFlag === 'on') {
            return $this->exposeDenyReasonHeader = true;
        }
        try {
            $envConfig = Env::getInstance()->getConfig();
            $wls = \is_array($envConfig['wls'] ?? null) ? $envConfig['wls'] : [];
            $policy = \is_array($wls['policy'] ?? null) ? $wls['policy'] : [];
            if (\array_key_exists('expose_deny_reason', $policy)) {
                $flag = $policy['expose_deny_reason'];
                $this->exposeDenyReasonHeader = !($flag === false
                    || $flag === 0
                    || $flag === '0'
                    || $flag === 'false'
                    || $flag === 'off'
                    || $flag === 'no');
            } else {
                $this->exposeDenyReasonHeader = true;
            }
        } catch (\Throwable) {
            $this->exposeDenyReasonHeader = true;
        }

        return $this->exposeDenyReasonHeader;
    }

    private function sanitizeDenyReasonHeader(string $reason): string
    {
        $reason = \trim($reason);
        $reason = \preg_replace('/[\r\n\x00]+/', '', $reason) ?? '';
        if ($reason === '') {
            return 'denied';
        }

        return \substr($reason, 0, 200);
    }
    /**
     * 维护模式的「运维自见」旁路：与 MaintenanceInterceptor::checkBypassKey() 同一份配置
     * （maintenance.bypass.bypass_key），支持 Cookie / 请求头两种方式，密钥用常数时间比较。
     * 匿名访客没有这个 Cookie，照常拿到维护页。
     *
     * @param array<string, mixed> $headers
     */
    private function isMaintenancePreviewBypass(\Weline\Framework\Runtime\Policy\RequestEnvelope $envelope): bool
    {
        $config = Env::getInstance()->getConfig('maintenance.bypass', []);
        $keyConfig = \is_array($config) && \is_array($config['bypass_key'] ?? null) ? $config['bypass_key'] : [];
        if (empty($keyConfig['enabled']) || empty($keyConfig['name']) || empty($keyConfig['value'])) {
            return false;
        }
        $name = (string)$keyConfig['name'];
        $expected = (string)$keyConfig['value'];
        $methods = \is_array($keyConfig['methods'] ?? null) ? $keyConfig['methods'] : ['url', 'header', 'cookie'];

        if (\in_array('cookie', $methods, true)) {
            $rawCookie = (string)($envelope->headers['cookie'] ?? '');
            if ($rawCookie !== '') {
                foreach (\explode(';', $rawCookie) as $pair) {
                    $sep = \strpos($pair, '=');
                    if ($sep === false) {
                        continue;
                    }
                    if (\trim(\substr($pair, 0, $sep)) !== $name) {
                        continue;
                    }
                    $value = \urldecode(\trim(\substr($pair, $sep + 1)));
                    if ($value !== '' && \hash_equals($expected, $value)) {
                        return true;
                    }
                }
            }
        }

        if (\in_array('header', $methods, true)) {
            $headerName = \strtolower($name);
            $headerValue = (string)($envelope->headers[$headerName] ?? '');
            if ($headerValue !== '' && \hash_equals($expected, $headerValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Policy action maintenance_response: framework maintenance HTML/JSON, never bare text.
     *
     * @param array<string, mixed> $parsed
     */
    private function maintenanceResponse(
        array $parsed,
        string $clientIp,
        bool $trustedProxy,
        string $reason,
    ): WorkerPolicyDecision {
        $headers = \is_array($parsed['headers'] ?? null) ? $parsed['headers'] : [];
        $path = (string)($parsed['path'] ?? '/');
        $query = (string)($parsed['query'] ?? '');
        if ($query !== '') {
            $path .= '?' . $query;
        }
        $response = \Weline\Server\Http\ServiceUnavailablePage::httpResponse(
            \Weline\Server\Http\ServiceUnavailablePage::VARIANT_MAINTENANCE,
            policyDigest: $this->loadedDigest,
            retryAfter: 5,
            headers: $headers,
            path: $path,
        );

        return WorkerPolicyDecision::deny(
            $clientIp,
            (string)($parsed['method'] ?? 'GET'),
            (string)($parsed['protocol'] ?? 'HTTP/1.1'),
            (string)($parsed['target'] ?? '/'),
            $path,
            $headers,
            (string)($parsed['body'] ?? ''),
            $response,
            $reason,
            $this->loadedDigest,
            $trustedProxy,
        );
    }


    private function reconnectSharedStateIfDue(): void
    {
        if (!$this->rateLimiter->shouldReconnectSharedState()) {
            return;
        }
        $now = self::monotonicSeconds();
        if ($now - $this->lastStateReconnectAttempt < 1.0) {
            return;
        }
        $this->lastStateReconnectAttempt = $now;
        try {
            $state = new MemoryStateFacade([
                'consumer_code' => $this->instanceName . ':policy:' . (string)(\getmypid() ?: 0),
                'pool_profile' => 'worker_policy',
                'prefer_direct_connect' => true,
                'fail_fast_on_unhealthy' => true,
                'connect_timeout' => 0.01,
                'timeout' => 0.01,
                'acquire_timeout' => 0.003,
                'pool_size' => 1,
            ]);
            $this->state = $state;
            $this->rateLimiter->attachState($state);
            ConnectionAcceptGatePool::instanceOrNull()?->attachState($state);
        } catch (\Throwable) {
            $this->state = null;
            $this->rateLimiter->attachState(null);
            ConnectionAcceptGatePool::instanceOrNull()?->attachState(null);
        }
    }
}
