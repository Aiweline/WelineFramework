<?php

declare(strict_types=1);

namespace Weline\Server\Extends\Module\Weline_Framework\Query;

use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Service\Query\Provider\AbstractPanelQueryProvider;
use Weline\Server\Model\AttackLog;
use Weline\Server\Security\AttackDetector;
use Weline\Server\Security\WorkerPolicyKernel;
use Weline\Server\Service\Control\IpcControlGateway;
use Weline\Server\Service\HealthAllowCookieService;
use Weline\Server\Service\Security\AttackScanWarningAnalyzer;
use Weline\Server\Service\Security\SecurityProbeCatalog;
use Weline\Server\Service\Security\SecurityProbeTokenService;
use Weline\Server\Service\WlsPerformanceTraceStore;

/**
 * WLS 服务与安全探针面板 QueryProvider（BinQuery provider 名：wls_panel）。
 *
 * 无参构造，Service 在执行时按需获取，避免常驻 Worker 跨请求缓存请求态对象。
 * 数据查询直接复用 Server 模块 Service / Model，不复制 SQL 与统计逻辑。
 */
class WlsPanelQueryProvider extends AbstractPanelQueryProvider
{
    public function getProviderName(): string
    {
        return 'wls_panel';
    }

    protected function getProviderTitle(): string
    {
        return (string)__('WLS 面板接口');
    }

    protected function getProviderDescription(): string
    {
        return (string)__('WLS 服务诊断、性能追踪、攻击统计与安全探针面板接口');
    }

    protected function getProviderModule(): string
    {
        return 'Weline_Server';
    }

    protected function panelOperations(): array
    {
        return [
            'runtime' => [
                'description' => 'Detect WLS runtime and worker health',
                'mode' => 'read',
                'params' => [
                    ['name' => 'window_sec', 'type' => 'int', 'required' => false, 'default' => 300],
                ],
            ],
            'summary' => [
                'description' => 'WLS performance trace summary',
                'mode' => 'read',
                'params' => [
                    ['name' => 'window_sec', 'type' => 'int', 'required' => false, 'default' => 300],
                    ['name' => 'instance', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'host', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'requests' => [
                'description' => 'Recent WLS traced requests',
                'mode' => 'read',
                'params' => [
                    ['name' => 'limit', 'type' => 'int', 'required' => false, 'default' => 50],
                    ['name' => 'since', 'type' => 'int', 'required' => false, 'default' => 0],
                    ['name' => 'slow_only', 'type' => 'bool', 'required' => false, 'default' => false],
                    ['name' => 'instance', 'type' => 'string', 'required' => false, 'default' => ''],
                    ['name' => 'host', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'requestDetail' => [
                'description' => 'WLS traced request detail by request id',
                'mode' => 'read',
                'params' => [
                    ['name' => 'request_id', 'type' => 'string', 'required' => true, 'default' => ''],
                ],
            ],
            'services' => [
                'description' => 'WLS shared service span statistics',
                'mode' => 'read',
                'params' => [
                    ['name' => 'instance', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'clear' => [
                'description' => 'Clear WLS performance trace store',
                'mode' => 'write',
                'params' => [],
            ],
            'attackStats' => [
                'description' => 'WLS attack statistics and scan warnings',
                'mode' => 'read',
                'params' => [
                    ['name' => 'days', 'type' => 'int', 'required' => false, 'default' => 7],
                    ['name' => 'instance', 'type' => 'string', 'required' => false, 'default' => ''],
                ],
            ],
            'healthAllowCookie' => [
                'description' => 'Issue health check allow cookie (dev mode)',
                'mode' => 'write',
                'params' => [],
            ],
            'probeSession' => [
                'description' => 'Issue security probe session tokens and cases',
                'mode' => 'read',
                'params' => [],
            ],
            'probeUnlock' => [
                'description' => 'Unblock local client IP from security bans',
                'mode' => 'write',
                'params' => [],
            ],
        ];
    }

    protected function handlePanelOperation(string $operation, array $params): mixed
    {
        try {
            return match ($operation) {
                'runtime' => $this->runtime($params),
                'summary' => $this->traceStore()->summary(
                    $this->boundedInt($params['window_sec'] ?? 300, 30, 3600, 300),
                    $this->safeString($params['instance'] ?? ''),
                    $this->safeString($params['host'] ?? '')
                ),
                'requests' => $this->requests($params),
                'requestDetail' => $this->requestDetail($params),
                'services' => $this->traceStore()->services($this->safeString($params['instance'] ?? '')),
                'clear' => $this->traceStore()->clear(),
                'attackStats' => $this->attackStats($params),
                'healthAllowCookie' => ObjectManager::getInstance(HealthAllowCookieService::class)->issue(),
                'probeSession' => $this->probeSession(),
                'probeUnlock' => $this->probeUnlock(),
                default => ['success' => false, 'message' => (string)__('Unsupported operation')],
            };
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('操作失败'),
            ];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function requests(array $params): array
    {
        $requests = $this->traceStore()->requests(
            $this->boundedInt($params['limit'] ?? 50, 1, 200, 50),
            $this->boundedInt($params['since'] ?? 0, 0, \PHP_INT_MAX, 0),
            $this->truthy($params['slow_only'] ?? false),
            $this->safeString($params['instance'] ?? ''),
            $this->safeString($params['host'] ?? '')
        );

        return [
            'success' => true,
            'requests' => $requests,
            'count' => \count($requests),
            'generated_at' => \time(),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function requestDetail(array $params): array
    {
        $requestId = $this->safeString($params['request_id'] ?? '');
        if (!\preg_match('/^[a-zA-Z0-9_.:-]{8,128}$/', $requestId)) {
            return [
                'success' => false,
                'message' => (string)__('请求 ID 无效。'),
                'request' => [],
            ];
        }

        $detail = $this->traceStore()->getDetail($requestId);

        return [
            'success' => $detail !== [],
            'message' => $detail !== [] ? (string)__('WLS 请求链路已加载。') : (string)__('未找到 WLS 请求链路。'),
            'request' => $detail,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function attackStats(array $params): array
    {
        $instance = $this->safeString($params['instance'] ?? '');
        $days = $this->boundedInt($params['days'] ?? 7, 1, 90, 7);

        /** @var AttackLog $attackLog */
        $attackLog = ObjectManager::getInstance(AttackLog::class);
        $stats = $attackLog->getStatistics($instance, $days);
        $recent = $attackLog->getRecentAttacks(80, $instance);

        /** @var AttackScanWarningAnalyzer $analyzer */
        $analyzer = ObjectManager::getInstance(AttackScanWarningAnalyzer::class);
        $stats = $analyzer->enrichStatistics($stats, $recent);

        return [
            'success' => true,
            'data' => $stats,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function runtime(array $params): array
    {
        $request = ObjectManager::getInstance(Request::class);
        $runtimeMode = 'unknown';
        $isWlsHint = false;
        try {
            if (\class_exists(Runtime::class)) {
                $runtimeMode = (string)Runtime::getMode();
                $isWlsHint = Runtime::isWls() || $runtimeMode === Runtime::WLS;
            }
        } catch (\Throwable) {
            $runtimeMode = 'unknown';
        }

        $signals = ['runtime' => $runtimeMode];
        foreach (['WLS_MODE', 'WLS_PROCESS_ROLE', 'WLS_INSTANCE', 'WLS_INSTANCE_NAME', 'WLS_WORKER_ID', 'WLS_WORKER_PORT', 'WLS_WORKER_PID'] as $key) {
            $value = '';
            if (\defined($key)) {
                $value = (string)\constant($key);
            }
            if ($value === '') {
                $value = (string)(WelineEnv::serverOrGlobal($key, null) ?? $_ENV[$key] ?? \getenv($key) ?: '');
            }
            if ($value !== '') {
                $signals[$key] = $value;
                $isWlsHint = true;
            }
        }

        $requestId = '';
        try {
            $requestId = (string)(RequestContext::getId() ?? '');
        } catch (\Throwable) {
            $requestId = '';
        }

        $area = 'frontend';
        try {
            $area = (string)RequestContext::getWelineArea();
        } catch (\Throwable) {
        }
        if ($area === '') {
            $area = (string)(WelineEnv::serverOrGlobal('WELINE_AREA', '') ?? '');
        }
        if ($area === '' && \function_exists('w_env')) {
            $area = (string)\w_env('area', '');
        }
        if ($area === '') {
            $area = 'frontend';
        }
        $isBackend = \in_array($area, ['backend', 'rest_backend'], true);

        $windowSec = $this->boundedInt($params['window_sec'] ?? 300, 30, 3600, 300);
        $health = $this->probeLocalHealth($request, $signals);
        $summary = [];
        try {
            $summary = $this->traceStore()->summary($windowSec, '', '');
        } catch (\Throwable) {
            $summary = [];
        }
        $info = $this->buildWlsInfo($health, $summary, $signals, $isWlsHint);

        $docsUrl = 'dev/tool/docs';
        $monitorUrl = 'server/backend/server-monitor';
        $attackLogUrl = 'server/backend/server-monitor/attack-log';
        try {
            /** @var Url $urlBuilder */
            $urlBuilder = ObjectManager::getInstance(Url::class);
            $docsUrl = $urlBuilder->getUrl('dev/tool/docs');
            $monitorUrl = $urlBuilder->getBackendUrl('server/backend/server-monitor');
            $attackLogUrl = $urlBuilder->getBackendUrl('server/backend/server-monitor/attack-log');
        } catch (\Throwable) {
        }

        return [
            'success' => true,
            'runtimeMode' => $runtimeMode,
            'isWls' => $isWlsHint || ($info['isWls'] === true),
            'requestId' => $requestId,
            'area' => $area,
            'location' => $isBackend ? 'backend' : 'frontend',
            'isBackend' => $isBackend,
            'signals' => $signals,
            'health' => $health,
            'summary' => $summary,
            'info' => $info,
            'links' => [
                'docs' => $docsUrl,
                'monitor' => $monitorUrl,
                'attackLog' => $attackLogUrl,
                'health' => '/_wls/health',
            ],
            'assets' => [
                'performanceJs' => \Weline\Framework\View\PublicStaticUrl::fromModuleSource('Weline_Server::wls-performance-panel/panel.js'),
                'performanceCss' => \Weline\Framework\View\PublicStaticUrl::fromModuleSource('Weline_Server::wls-performance-panel/panel.css'),
            ],
        ];
    }

    /**
     * 经本机回环 TCP 探测当前/目标 worker 的 /_wls/health（避免浏览器跨网段 403，自动带放行 Cookie）。
     *
     * @param array<string, string> $signals
     * @return array{ok:bool,status:int,data:array<string,mixed>|null}
     */
    private function probeLocalHealth(Request $request, array $signals): array
    {
        $ports = [];
        foreach (['WLS_WORKER_PORT' => ($signals['WLS_WORKER_PORT'] ?? ''), 'SERVER_PORT' => (string)($request->getServer('SERVER_PORT') ?? '')] as $candidate) {
            $port = (int)$candidate;
            if ($port >= 1 && $port <= 65535 && !\in_array($port, $ports, true)) {
                $ports[] = $port;
            }
        }

        $host = \trim((string)($request->getServer('HTTP_HOST') ?? ''));
        if ($host === '' || \str_contains($host, "\r") || \str_contains($host, "\n")) {
            $host = '127.0.0.1';
        }
        $cookie = (string)($request->getServer('HTTP_COOKIE') ?? '');
        $cookie = \str_replace(["\r", "\n"], '', $cookie);

        $lastStatus = 0;
        foreach ($ports as $port) {
            $conn = @\stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.5);
            if (!\is_resource($conn)) {
                continue;
            }
            try {
                \stream_set_timeout($conn, 2);
                $headers = "GET /_wls/health?detail=1 HTTP/1.1\r\n"
                    . 'Host: ' . $host . "\r\n"
                    . "Accept: application/json\r\n"
                    . ($cookie !== '' ? 'Cookie: ' . $cookie . "\r\n" : '')
                    . "Connection: close\r\n\r\n";
                @\fwrite($conn, $headers);
                $raw = @\stream_get_contents($conn);
            } finally {
                @\fclose($conn);
            }
            if (!\is_string($raw) || $raw === '') {
                continue;
            }
            $status = 0;
            if (\preg_match('#^HTTP/\S+\s+(\d{3})#', $raw, $m) === 1) {
                $status = (int)$m[1];
            }
            $lastStatus = $status;
            $parts = \explode("\r\n\r\n", $raw, 2);
            $body = (string)($parts[1] ?? '');
            if (\stripos($raw, 'Transfer-Encoding: chunked') !== false) {
                $body = $this->decodeChunkedBody($body);
            }
            $data = \json_decode(\trim($body), true);
            $ok = $status >= 200 && $status < 300;

            return [
                'ok' => $ok,
                'status' => $status,
                'data' => \is_array($data) ? $data : null,
            ];
        }

        return ['ok' => false, 'status' => $lastStatus, 'data' => null];
    }

    private function decodeChunkedBody(string $body): string
    {
        $decoded = '';
        $offset = 0;
        $length = \strlen($body);
        while ($offset < $length) {
            $lineEnd = \strpos($body, "\r\n", $offset);
            if ($lineEnd === false) {
                break;
            }
            $sizeHex = \trim(\substr($body, $offset, $lineEnd - $offset));
            $semi = \strpos($sizeHex, ';');
            if ($semi !== false) {
                $sizeHex = \substr($sizeHex, 0, $semi);
            }
            if ($sizeHex === '' || !\ctype_xdigit($sizeHex)) {
                break;
            }
            $size = \hexdec($sizeHex);
            if ($size === 0) {
                break;
            }
            $chunkStart = $lineEnd + 2;
            $decoded .= \substr($body, $chunkStart, $size);
            $offset = $chunkStart + $size + 2;
        }

        return $decoded !== '' ? $decoded : $body;
    }

    /**
     * @param array{ok:bool,status:int,data:array<string,mixed>|null} $health
     * @param array<string, mixed> $summary
     * @param array<string, string> $signals
     * @return array<string, mixed>
     */
    private function buildWlsInfo(array $health, array $summary, array $signals, bool $hasRuntimeHint): array
    {
        $healthInfo = $this->normalizeHealthInfo($health, $hasRuntimeHint);
        if ($healthInfo['isWls'] === true) {
            return $healthInfo;
        }

        $summaryInfo = $this->normalizeSummaryInfo($summary, $hasRuntimeHint);
        $runtimeInfo = $this->normalizeRuntimeHintInfo($signals, $hasRuntimeHint);
        if ($summaryInfo !== null || $runtimeInfo !== null) {
            return $this->mergeInfo($runtimeInfo, $healthInfo, $summaryInfo, ['isWls' => true]);
        }

        return $healthInfo ?: ['isWls' => false];
    }

    /**
     * @param array{ok:bool,status:int,data:array<string,mixed>|null} $response
     * @return array<string, mixed>
     */
    private function normalizeHealthInfo(array $response, bool $hasRuntimeHint): array
    {
        if (!$response['ok']) {
            if ($response['status'] === 403) {
                return ['isWls' => 'restricted'];
            }

            return ['isWls' => false];
        }
        $data = $response['data'];
        if (!\is_array($data)) {
            return ['isWls' => false];
        }
        $status = \strtolower((string)($data['status'] ?? ''));
        $isHealthy = \in_array($status, ['healthy', 'ok', 'running', 'wls', 'ready'], true);
        $memoryMb = !empty($data['memory_usage']) ? \round(((float)$data['memory_usage']) / 1048576, 2) : null;

        return [
            'workerId' => isset($data['worker_id']) ? (string)$data['worker_id'] : null,
            'workerPort' => !empty($data['port']) ? (string)$data['port'] : null,
            'workerPid' => !empty($data['pid']) ? (string)$data['pid'] : '-',
            'instance' => (string)($data['instance'] ?? 'default'),
            'requestCount' => isset($data['total_requests']) ? (string)$data['total_requests'] : '0',
            'memory' => $memoryMb !== null ? \number_format($memoryMb, 2, '.', '') : null,
            'uptime' => isset($data['uptime']) ? (string)$data['uptime'] : '0',
            'connections' => $data['connections'] ?? 0,
            'activeRequests' => $data['active_requests'] ?? 0,
            'detectionSource' => 'health',
            'isWls' => $isHealthy || $hasRuntimeHint,
        ];
    }

    /**
     * @param array<string, string> $signals
     * @return array<string, mixed>|null
     */
    private function normalizeRuntimeHintInfo(array $signals, bool $hasRuntimeHint): ?array
    {
        if (!$hasRuntimeHint) {
            return null;
        }

        return [
            'workerId' => !empty($signals['WLS_WORKER_ID']) ? (string)$signals['WLS_WORKER_ID'] : null,
            'workerPort' => !empty($signals['WLS_WORKER_PORT']) ? (string)$signals['WLS_WORKER_PORT'] : null,
            'workerPid' => !empty($signals['WLS_WORKER_PID']) ? (string)$signals['WLS_WORKER_PID'] : '-',
            'instance' => $signals['WLS_INSTANCE_NAME'] ?? ($signals['WLS_INSTANCE'] ?? 'default'),
            'requestCount' => '0',
            'memory' => null,
            'uptime' => '0',
            'connections' => '-',
            'activeRequests' => '-',
            'detectionSource' => 'runtime',
            'isWls' => true,
        ];
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>|null
     */
    private function normalizeSummaryInfo(array $summary, bool $hasRuntimeHint): ?array
    {
        if ($summary === [] || ($summary['success'] ?? true) === false) {
            return null;
        }
        $requestCount = (int)($summary['request_count'] ?? 0);
        $slowest = \is_array($summary['slowest'] ?? null) ? $summary['slowest'] : [];
        $hasTraceData = $requestCount > 0 || !empty($slowest['request_id']);
        if (!$hasTraceData && !$hasRuntimeHint) {
            return null;
        }

        return [
            'workerId' => !empty($slowest['worker_id']) ? (string)$slowest['worker_id'] : null,
            'workerPort' => !empty($slowest['worker_port']) ? (string)$slowest['worker_port'] : null,
            'workerPid' => !empty($slowest['pid']) ? (string)$slowest['pid'] : '-',
            'instance' => (string)($slowest['instance'] ?? 'default'),
            'requestCount' => (string)$requestCount,
            'memory' => null,
            'uptime' => '0',
            'connections' => '-',
            'activeRequests' => '-',
            'detectionSource' => $hasTraceData ? 'performance-summary' : 'runtime',
            'isWls' => true,
        ];
    }

    /**
     * @param array<string, mixed>|null ...$sources
     * @return array<string, mixed>
     */
    private function mergeInfo(?array ...$sources): array
    {
        $merged = [];
        foreach ($sources as $source) {
            if (!\is_array($source)) {
                continue;
            }
            foreach ($source as $key => $value) {
                if ($value !== null && $value !== '') {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    private function probeSession(): array
    {
        /** @var SecurityProbeTokenService $tokenService */
        $tokenService = ObjectManager::getInstance(SecurityProbeTokenService::class);
        try {
            $issued = $tokenService->issue();
            $liveBan = $tokenService->issueLiveBan();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('探针凭证签发失败。'),
                'token' => '',
                'cases' => [],
            ];
        }

        $cases = [];
        foreach (SecurityProbeCatalog::cases() as $case) {
            if (!\is_array($case)) {
                continue;
            }
            $group = \trim((string)($case['group'] ?? ''));
            $severity = \trim((string)($case['severity'] ?? ''));
            $cases[] = \array_merge($case, [
                'group_label' => SecurityProbeCatalog::groupLabel($group),
                'severity_label' => SecurityProbeCatalog::severityLabel($severity),
            ]);
        }

        $request = ObjectManager::getInstance(Request::class);
        $clientIp = $this->resolveClientIp($request);

        return [
            'success' => true,
            'header' => SecurityProbeCatalog::HEADER_NAME,
            'token' => (string)($issued['token'] ?? ''),
            'expires_at' => (int)($issued['expires_at'] ?? 0),
            'live_ban_header' => SecurityProbeCatalog::LIVE_BAN_HEADER,
            'live_ban_token' => (string)($liveBan['token'] ?? ''),
            'live_ban_expires_at' => (int)($liveBan['expires_at'] ?? 0),
            'client_ip' => $clientIp,
            'banned' => $this->isClientBanned($clientIp),
            'origin' => $this->resolvePublicOrigin($request),
            'cases' => $cases,
            'case_count' => \count($cases),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function probeUnlock(): array
    {
        $request = ObjectManager::getInstance(Request::class);
        $clientIp = $this->resolveClientIp($request);

        $ipcOk = false;
        if ($clientIp !== '' && $clientIp !== '0.0.0.0' && $clientIp !== '::') {
            try {
                $ipc = ObjectManager::getInstance(IpcControlGateway::class);
                $result = $ipc->securityUnblock('default', $clientIp, false);
                $ipcOk = !empty($result['success']);
            } catch (\Throwable) {
                $ipcOk = false;
            }
            try {
                /** @var AttackDetector $detector */
                $detector = ObjectManager::getInstance(AttackDetector::class);
                $detector->unblock($clientIp);
            } catch (\Throwable) {
            }
            try {
                WorkerPolicyKernel::instance()->clearSecurityBans($clientIp, false);
            } catch (\Throwable) {
            }
        } else {
            $ipcOk = true;
            $clientIp = (string)__('（本连接 peer，由 Worker 解封）');
        }

        $stillBanned = false;
        try {
            $resolved = $this->resolveClientIp($request);
            if ($resolved !== '') {
                $stillBanned = WorkerPolicyKernel::instance()->isSecurityBanned($resolved);
                $clientIp = $resolved;
            }
        } catch (\Throwable) {
        }

        $ok = $ipcOk || !$stillBanned;

        return [
            'success' => $ok,
            'message' => $ok
                ? (string)__('已请求解封本机 IP。')
                : (string)__('解封命令未确认成功，请稍后重试或使用 CLI。'),
            'client_ip' => $clientIp,
            'banned' => $stillBanned,
        ];
    }

    private function resolvePublicOrigin(Request $request): string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = \trim((string)($request->getServer('HTTP_HOST') ?? ''));
        if ($host === '') {
            $host = 'localhost';
        }

        return $scheme . '://' . $host;
    }

    private function resolveClientIp(Request $request): string
    {
        $candidates = [];
        try {
            $candidates[] = (string)$request->getClientIp();
        } catch (\Throwable) {
        }
        foreach (['WLS_CANONICAL_REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'] as $key) {
            try {
                $candidates[] = (string)($request->getServer($key) ?? '');
            } catch (\Throwable) {
            }
            $candidates[] = (string)($_SERVER[$key] ?? '');
        }
        foreach ($candidates as $raw) {
            $raw = \trim((string)$raw);
            if ($raw === '') {
                continue;
            }
            if (\str_contains($raw, ',')) {
                $raw = \trim(\explode(',', $raw, 2)[0]);
            }
            if ($raw === '' || $raw === '0.0.0.0' || $raw === '::') {
                continue;
            }
            if (\filter_var($raw, \FILTER_VALIDATE_IP)) {
                return $raw;
            }
        }

        return '';
    }

    private function isClientBanned(string $clientIp): bool
    {
        if ($clientIp === '') {
            return false;
        }
        try {
            return WorkerPolicyKernel::instance()->isSecurityBanned($clientIp);
        } catch (\Throwable) {
            return false;
        }
    }

    private function traceStore(): WlsPerformanceTraceStore
    {
        return ObjectManager::getInstance(WlsPerformanceTraceStore::class);
    }

    private function boundedInt(mixed $value, int $min, int $max, int $default): int
    {
        if (\is_array($value)) {
            return $default;
        }
        $int = (int)$value;
        if ($int < $min) {
            return $min;
        }
        if ($int > $max) {
            return $max;
        }

        return $int;
    }

    private function safeString(mixed $value): string
    {
        if (!\is_scalar($value)) {
            return '';
        }

        return \trim((string)$value);
    }

    private function truthy(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_scalar($value)) {
            return \in_array(\strtolower(\trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
