<?php
declare(strict_types=1);

if (!\function_exists('wlsWorkerMonotonicNow')) {
    function wlsWorkerMonotonicNow(): float
    {
        return (float)\hrtime(true) / 1_000_000_000;
    }
}

if (!\function_exists('wlsFiberBoundaryFailureMap')) {
    /**
     * 以 Fiber 对象为键记录边界异常。
     *
     * PHP Fiber 抛异常终止后 getReturn() 只抛无 previous 的 FiberError，原异常必须在外层
     * start()/resume() 捕获点或闭包 catch 中显式登记；WeakMap 保证 Fiber 回收后键不泄漏。
     */
    function wlsFiberBoundaryFailureMap(): \WeakMap
    {
        static $map = null;
        if (!$map instanceof \WeakMap) {
            $map = new \WeakMap();
        }

        return $map;
    }
}

if (!\function_exists('wlsRecordFiberBoundaryFailure')) {
    function wlsRecordFiberBoundaryFailure(\Fiber $fiber, \Throwable $failure): void
    {
        wlsFiberBoundaryFailureMap()[$fiber] = $failure;
    }
}

if (!\function_exists('wlsResolveTerminatedFiberResponse')) {
    /**
     * 解析已终止请求 Fiber 的响应：正常控制流映射为明确 HTTP 响应，边界异常返回 500 并请求响应后隔离 Worker。
     *
     * 与纯 HTTP Worker 的 wlsFinalizeTerminatedFiberResponseStep 同语义：
     * - RequestExitException 是请求退出控制流，返回 204 + Connection: close，不退役整个 Worker。
     * - ResponseTerminateException 是业务终止响应（如 302），保留其原始状态码与响应头。
     * - 其它 Throwable（含 Fiber finally 覆盖返回值抛出的异常，或无记录时仅剩 FiberError）说明请求边界不可信：
     *   返回显式 500 + Connection: close，并请求 request_fiber_boundary_failure 排水退役。
     */
    function wlsResolveTerminatedFiberResponse(\Fiber $fiber, ?\Throwable $failure = null): string
    {
        $getReturnFailure = null;
        if ($failure === null) {
            try {
                return (string)($fiber->getReturn() ?? '');
            } catch (\Throwable $getReturnError) {
                $getReturnFailure = $getReturnError;
            }
        }

        $map = wlsFiberBoundaryFailureMap();
        if ($failure === null) {
            $recorded = $map[$fiber] ?? null;
            if ($recorded instanceof \Throwable) {
                $failure = $recorded;
            }
        }
        unset($map[$fiber]);
        $boundaryFailure = $failure ?? $getReturnFailure ?? new \RuntimeException('Request Fiber terminated without response');

        try {
            $requestExit = \Weline\Framework\Runtime\RequestExitException::findInChain($boundaryFailure);
            if ($requestExit !== null) {
                return "HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            }
            for ($current = $boundaryFailure; $current !== null; $current = $current->getPrevious()) {
                if ($current instanceof \Weline\Framework\Http\ResponseTerminateException) {
                    return $current->toHttpString();
                }
            }
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'request_fiber_boundary_failure'
            );
            \Weline\Server\Log\WlsLogger::error_(
                'TLS Request Fiber boundary failed; Worker quarantine requested: '
                . \get_class($boundaryFailure) . ': ' . $boundaryFailure->getMessage()
            );
            $body = 'Internal Server Error';
            return "HTTP/1.1 500 Internal Server Error\r\n"
                . "Content-Type: text/plain; charset=utf-8\r\n"
                . 'Content-Length: ' . \strlen($body) . "\r\n"
                . "Connection: close\r\n\r\n"
                . $body;
        } finally {
            \Weline\Framework\Runtime\FiberTeardown::release($fiber);
        }
    }
}

if (!\function_exists('wlsWorkerDeferredWarmupMayStart')) {
    /**
     * Keep deferred bootstrap work behind the first network event-loop turn.
     *
     * The warmup Fiber still runs synchronously until its first suspension, so
     * starting it before the Worker has waited once can starve a just-arrived
     * request even though the work is labelled "deferred".
     */
    function wlsWorkerDeferredWarmupMayStart(
        bool $started,
        bool $workerLoopStarted,
        bool $shuttingDown,
        bool $firstLoopCompleted,
        bool $pendingRequestWork,
        bool $pendingTransportWork,
    ): bool {
        return !$started
            && $workerLoopStarted
            && !$shuttingDown
            && $firstLoopCompleted
            && !$pendingRequestWork
            && !$pendingTransportWork;
    }
}

if (!\function_exists('wlsWorkerDeferredWarmupNotBefore')) {
    /**
     * Leave a short idle after the first event-loop turn so a just-arrived
     * accept is not starved by the deferred Fiber's first synchronous stretch.
     * Keep this well under 1s: a multi-second grace lets near-virgin probes
     * SSR `/`+`/products` before Shared HotCache/FPC are stocked (B回流).
     * Zero-delay still contends; ~350ms + per-worker stagger is the tradeoff.
     */
    function wlsWorkerDeferredWarmupNotBefore(float $now, int $workerId): float
    {
        $workerId = max(1, $workerId);
        $staggerSeconds = (($workerId * 53) % 700) / 1000;

        return $now + 0.35 + $staggerSeconds;
    }
}

if (!\function_exists('wlsWorkerListenerHasPendingConnection')) {
    /**
     * Probe the listener without consuming it so deferred CPU work yields to
     * a connection that arrived between event-loop turns.
     */
    function wlsWorkerListenerHasPendingConnection(mixed $socket): bool
    {
        if (!\is_resource($socket) || !\function_exists('stream_select')) {
            return false;
        }

        $read = [$socket];
        $write = [];
        $except = [];
        $changed = @\stream_select($read, $write, $except, 0, 0);

        return $changed !== false && $changed > 0 && $read !== [];
    }
}

/**
 * Transport-neutral helpers shared by the plain HTTP, stream TLS and
 * experimental EventBuffer TLS Workers.
 *
 * Keep socket accept, TLS handshake, framing and response writes in the owning
 * Transport Adapter. This file only contains process/runtime bookkeeping that
 * must behave identically in both Workers.
 */

if (!\function_exists('wlsBootstrapFrameworkRuntime')) {
    function wlsBootstrapFrameworkRuntime(): \Weline\Server\Runtime\WlsRuntime
    {
        $runtime = new \Weline\Server\Runtime\WlsRuntime();
        $runtime->bootstrap();
        return $runtime;
    }
}

if (!\function_exists('wlsCreateWorkerFullPageCacheFastPath')) {
    function wlsCreateWorkerFullPageCacheFastPath(
        \Weline\Server\Runtime\WlsRuntime $runtime
    ): \Weline\Server\Service\WorkerFullPageCacheFastPath {
        return new \Weline\Server\Service\WorkerFullPageCacheFastPath(
            \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\Router\FullPageCacheCoordinator::class
            ),
            $runtime,
        );
    }
}

if (!\function_exists('wlsTryFpcAlwaysOnlineRescue')) {
    /**
     * Origin empty/5xx rescue: serve anonymous cold-disk FPC when path-index still has a body.
     */
    function wlsTryFpcAlwaysOnlineRescue(
        \Weline\Server\Security\WorkerPolicyDecision $policyDecision,
        string $scheme = 'https',
    ): ?string {
        $method = \strtoupper(\trim((string)$policyDecision->method));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        $headers = $policyDecision->headers;
        $host = \trim((string)($headers['host'] ?? ''));
        if ($host === '') {
            return null;
        }
        $scheme = \strtolower(\trim($scheme));
        $scheme = \in_array($scheme, ['http', 'https'], true) ? $scheme : 'https';
        $path = (string)$policyDecision->path;
        $path = $path !== '' ? $path : '/';
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        $query = '';
        $target = (string)$policyDecision->target;
        if ($target !== '') {
            try {
                $parts = \parse_url($target);
            } catch (\ValueError) {
                $parts = false;
            }
            if (\is_array($parts) && isset($parts['query']) && (string)$parts['query'] !== '') {
                $query = '?' . (string)$parts['query'];
            }
        }
        $fullUri = $scheme . '://' . $host . $path . $query;
        try {
            /** @var \Weline\Framework\Router\FullPageCacheCoordinator $coordinator */
            $coordinator = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\Router\FullPageCacheCoordinator::class
            );
            $response = $coordinator->tryServeColdDiskOnOriginError(
                $fullUri,
                $method,
                (string)($headers['accept-encoding'] ?? ''),
                (string)($headers['cookie'] ?? ''),
            );
            if ($response === null) {
                return null;
            }
            $http = $response->toHttpString($policyDecision->keepAlive());
            if ($method === 'HEAD') {
                $headerEnd = \strpos($http, "\r\n\r\n");
                if ($headerEnd !== false) {
                    $http = \substr($http, 0, $headerEnd + 4);
                }
            }

            return $http;
        } catch (\Throwable) {
            return null;
        }
    }
}

if (!\function_exists('wlsAppendBackendLoginReturnUrl')) {
    function wlsAppendBackendLoginReturnUrl(
        string $redirectUrl,
        \Weline\Framework\Http\Request $request,
        string $method,
        string $requestTarget,
    ): string {
        $method = \strtoupper($method);
        if ($method !== 'GET' && $method !== 'HEAD') {
            return $redirectUrl;
        }

        $redirectPath = (string) (\parse_url($redirectUrl, PHP_URL_PATH) ?: '');
        $normalizedRedirectPath = \strtolower($redirectPath);
        if ($normalizedRedirectPath === ''
            || !\str_ends_with($normalizedRedirectPath, '/admin/login')
        ) {
            return $redirectUrl;
        }

        $uri = $requestTarget;
        if ($uri === '') {
            $uri = (string) ($request->getServer('WELINE_ORIGIN_REQUEST_URI')
                ?: $request->getServer('REQUEST_URI'));
        }
        $queryString = (string) $request->getServer('QUERY_STRING');
        if ($queryString !== '' && !\str_contains($uri, '?')) {
            $uri .= '?' . $queryString;
        }
        if ($uri === '') {
            return $redirectUrl;
        }

        $currentPath = \strtolower((string) (\parse_url($uri, PHP_URL_PATH) ?: ''));
        if ($currentPath === ''
            || \str_ends_with($currentPath, '/admin/login')
            || \str_ends_with($currentPath, '/admin/login/post')
            || \str_ends_with($currentPath, '/admin/login/logout')
        ) {
            return $redirectUrl;
        }

        $backendPrefix = \substr($redirectPath, 0, -\strlen('/admin/login'));
        $uriPath = (string) (\parse_url($uri, PHP_URL_PATH) ?: '');
        if ($backendPrefix !== ''
            && $uriPath !== ''
            && !\str_starts_with($uriPath, $backendPrefix . '/')
        ) {
            $uri = $backendPrefix . (\str_starts_with($uri, '/') ? $uri : '/' . $uri);
        }
        $uri = wlsNormalizeBackendReturnUri($uri);

        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = wlsResolveBackendLoginReturnHost($request, $scheme);
        $returnUrl = $scheme . '://' . $host
            . (\str_starts_with($uri, '/') ? $uri : '/' . $uri);
        $query = [
            'no_access_reason' => 'not_logged_in',
            'return_url' => $returnUrl,
        ];

        $redirectUrl = wlsRemoveBackendLoginReturnParams($redirectUrl);
        return $redirectUrl
            . (\str_contains($redirectUrl, '?') ? '&' : '?')
            . \http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}

if (!\function_exists('wlsResolveBackendLoginReturnHost')) {
    function wlsResolveBackendLoginReturnHost(
        \Weline\Framework\Http\Request $request,
        string $scheme
    ): string {
        $host = \trim((string) ($request->getServer('HTTP_HOST')
            ?: $request->getServer('SERVER_NAME')
            ?: 'localhost'));
        if ($host === '' || \str_contains($host, ':') || \str_starts_with($host, '[')) {
            return $host !== '' ? $host : 'localhost';
        }

        $port = \trim((string) ($request->getServer('HTTP_WELINE_ORIGINAL_PORT') ?: ''));
        if ($port === '' || !\ctype_digit($port)) {
            return $host;
        }

        if (($scheme === 'http' && $port === '80')
            || ($scheme === 'https' && $port === '443')
        ) {
            return $host;
        }

        return $host . ':' . $port;
    }
}

if (!\function_exists('wlsNormalizeBackendReturnUri')) {
    function wlsNormalizeBackendReturnUri(string $uri): string
    {
        $path = (string) (\parse_url($uri, PHP_URL_PATH) ?: '');
        if ($path === '') {
            return $uri;
        }

        $segments = \explode('/', \trim($path, '/'));
        $firstSegment = (string) ($segments[0] ?? '');
        if (!isset($segments[1], $segments[2], $segments[3])
            || $firstSegment === ''
            || !wlsIsBackendReturnCurrencySegment($segments[1])
            || !wlsIsBackendReturnLocaleSegment($segments[2])
            || $segments[3] !== $firstSegment
        ) {
            return $uri;
        }

        \array_splice($segments, 3, 1);
        $normalized = '/' . \implode('/', $segments);
        $query = (string) (\parse_url($uri, PHP_URL_QUERY) ?: '');
        $fragment = (string) (\parse_url($uri, PHP_URL_FRAGMENT) ?: '');
        return $normalized
            . ($query !== '' ? '?' . $query : '')
            . ($fragment !== '' ? '#' . $fragment : '');
    }
}

if (!\function_exists('wlsIsBackendReturnCurrencySegment')) {
    function wlsIsBackendReturnCurrencySegment(string $segment): bool
    {
        return \Weline\Framework\App\State::isAllowedCurrencyCode($segment);
    }
}

if (!\function_exists('wlsIsBackendReturnLocaleSegment')) {
    function wlsIsBackendReturnLocaleSegment(string $segment): bool
    {
        return (bool) \preg_match('/^[a-z]{2}(?:[_-][A-Za-z0-9]{2,8}){1,3}$/', $segment);
    }
}

if (!\function_exists('wlsRemoveBackendLoginReturnParams')) {
    function wlsRemoveBackendLoginReturnParams(string $url): string
    {
        $parts = \parse_url($url);
        if (!\is_array($parts) || empty($parts['query'])) {
            return $url;
        }

        \parse_str((string) $parts['query'], $params);
        unset($params['no_access_reason'], $params['return_url']);
        $query = \http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $base = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost');
        if (isset($parts['port'])) {
            $base .= ':' . $parts['port'];
        }
        $base .= $parts['path'] ?? '';
        return $query === '' ? $base : $base . '?' . $query;
    }
}

if (!\function_exists('wlsNormalizeMemoryLimit')) {
    function wlsNormalizeMemoryLimit(mixed $value, string $default = '256M'): string
    {
        if (\is_int($value) || \is_float($value)) {
            $value = (string) (int) $value;
        }
        $value = \strtoupper(\trim((string) $value));
        $default = \strtoupper(\trim($default)) ?: '256M';
        if ($value === '') {
            return $default;
        }
        if ($value === '-1') {
            return '-1';
        }
        if (\preg_match('/^[1-9]\d*$/', $value)) {
            return $value . 'M';
        }
        if (\preg_match('/^[1-9]\d*(?:K|M|G)$/', $value)) {
            return $value;
        }
        return $default;
    }
}

if (!\function_exists('wlsMemoryLimitToBytes')) {
    function wlsMemoryLimitToBytes(mixed $value): int
    {
        $limit = \strtoupper(\trim((string) $value));
        if ($limit === '' || $limit === '-1' || $limit === '0') {
            return 0;
        }

        $unit = \substr($limit, -1);
        $number = (float) $limit;
        if ($number <= 0) {
            return 0;
        }

        return match ($unit) {
            'G' => (int) \round($number * 1024 * 1024 * 1024),
            'M' => (int) \round($number * 1024 * 1024),
            'K' => (int) \round($number * 1024),
            default => (int) \round($number),
        };
    }
}

if (!\function_exists('wlsResetLongRunningExecutionLimit')) {
    function wlsResetLongRunningExecutionLimit(): void
    {
        if (\function_exists('ini_set') && (string)@\ini_get('max_execution_time') !== '0') {
            @\ini_set('max_execution_time', '0');
        }
        if (\function_exists('set_time_limit')) {
            @\set_time_limit(0);
        }
    }
}

/**
 * Resolve fiber admission defaults.
 *
 * Defaults (when keys omitted): max_active=6, queue_wait_ms=5000 (hard cap 5s),
 * queue_depth=max_active. Prefer short delay over early 503 so Master can scale;
 * FORBIDDEN 30s queue waits (fail closed to 503 within 5s under contention).
 * Explicit max_active=0 keeps unlimited concurrency (memory path still waits).
 *
 * @param array<string, mixed> $wls
 * @param array<string, mixed> $wlsInstance
 * @return array{max_active:int,queue_wait_ms:int,queue_depth:int,queue_slice_ms:int,admission_memory_headroom_bytes:int,pin_max_active:bool,adaptive_max_active:bool}
 */
if (!\function_exists('wlsResolveFiberAdmissionConfig')) {
function wlsResolveFiberAdmissionConfig(array $wls, array $wlsInstance = []): array
{
    $globalFiber = \is_array($wls['fiber'] ?? null) ? $wls['fiber'] : [];
    $instanceFiber = \is_array($wlsInstance['fiber'] ?? null) ? $wlsInstance['fiber'] : [];
    $fiber = \array_merge($globalFiber, $instanceFiber);

    $maxActive = \array_key_exists('max_active', $fiber)
        ? \max(0, (int)$fiber['max_active'])
        : 6;

    // Prefer a short delay for Master scale / peer finish; 503 only after wait.
    $waitMs = (int)($fiber['admission_queue_wait_ms'] ?? 5000);
    if ($waitMs < 0) {
        $waitMs = 0;
    } elseif ($waitMs > 5000) {
        $waitMs = 5000;
    }

    $depth = (int)($fiber['admission_queue_depth'] ?? 0);
    if ($depth <= 0) {
        // Default depth >> max_active so mix/crawler can wait (not instant queue_full).
        // Waiting Fibers still cost sockets — hard cap stays modest.
        $depth = $maxActive > 0 ? \max($maxActive * 8, 64) : 0;
    }

    $sliceMs = (int)($fiber['admission_queue_slice_ms'] ?? 25);
    if ($sliceMs < 5) {
        $sliceMs = 5;
    } elseif ($sliceMs > 200) {
        $sliceMs = 200;
    }

    $admissionMemoryHeadroom = (int)($fiber['admission_memory_headroom_bytes'] ?? 0);
    $pinMaxActive = \filter_var($fiber['pin_max_active'] ?? false, \FILTER_VALIDATE_BOOLEAN);
    // Default on: live headroom drives effective max_active (pin disables).
    $adaptiveMaxActive = \array_key_exists('adaptive_max_active', $fiber)
        ? \filter_var($fiber['adaptive_max_active'], \FILTER_VALIDATE_BOOLEAN)
        : true;

    return [
        'max_active' => $maxActive,
        'queue_wait_ms' => $waitMs,
        'queue_depth' => $depth,
        'queue_slice_ms' => $sliceMs,
        'admission_memory_headroom_bytes' => $admissionMemoryHeadroom > 0 ? $admissionMemoryHeadroom : 0,
        'pin_max_active' => $pinMaxActive,
        'adaptive_max_active' => $adaptiveMaxActive,
    ];
}
}

/**
 * Observe queue depth and refresh water-level max_active into &$fiberMaxActive.
 *
 * @param array<int|string, array<string, mixed>> $activeFibers
 * @param array<int|string, mixed> $admissionWaiters
 */
if (!\function_exists('wlsFiberAdmissionRefreshAdaptiveMaxActive')) {
function wlsFiberAdmissionRefreshAdaptiveMaxActive(
    int &$fiberMaxActive,
    array $activeFibers,
    array $admissionWaiters,
): int {
    if (!\class_exists(\Weline\Server\Service\AdaptiveFiberMaxActive::class, false)
        && !\class_exists(\Weline\Server\Service\AdaptiveFiberMaxActive::class)
    ) {
        return $fiberMaxActive;
    }
    if (!\Weline\Server\Service\AdaptiveFiberMaxActive::isConfigured()) {
        return $fiberMaxActive;
    }
    $active = wlsCountActiveFibersForAdmission($activeFibers, $admissionWaiters);
    $waiters = \function_exists('wlsCountFiberAdmissionWaiters')
        ? wlsCountFiberAdmissionWaiters($admissionWaiters)
        : \count($admissionWaiters);
    \Weline\Server\Service\AdaptiveFiberMaxActive::observe($active, $waiters);
    $fiberMaxActive = \Weline\Server\Service\AdaptiveFiberMaxActive::current();

    return $fiberMaxActive;
}
}

/**
 * Load the selected instance's admission policy before a worker initializes
 * its scheduler. HTTPS workers previously read this file only much later,
 * silently falling back to the tiny built-in queue during startup.
 *
 * @return array{max_active:int,queue_wait_ms:int,queue_depth:int,queue_slice_ms:int}
 */
if (!\function_exists('wlsResolveFiberAdmissionConfigFromEnvironment')) {
function wlsResolveFiberAdmissionConfigFromEnvironment(string $path, string $instanceName): array
{
    $environment = \is_file($path) ? @include $path : [];
    $environment = \is_array($environment) ? $environment : [];
    $wls = \is_array($environment['wls'] ?? null) ? $environment['wls'] : [];
    $servers = \is_array($wls['servers'] ?? null) ? $wls['servers'] : [];
    $instance = \is_array($servers[$instanceName] ?? null) ? $servers[$instanceName] : [];

    return wlsResolveFiberAdmissionConfig($wls, $instance);
}
}

/**
 * Active (non-SSE, non-waiting) fibers that occupy an admission slot.
 *
 * @param array<int|string, array<string, mixed>> $activeFibers
 * @param array<int|string, mixed> $admissionWaiters
 */
if (!\function_exists('wlsCountActiveFibersForAdmission')) {
function wlsCountActiveFibersForAdmission(array $activeFibers, array $admissionWaiters = []): int
{
    $count = 0;
    foreach ($activeFibers as $fiberKey => $fiberState) {
        if (($fiberState['is_sse_protocol'] ?? false) === true) {
            continue;
        }
        if (($fiberState['admission_waiting'] ?? false) === true) {
            continue;
        }
        if (isset($admissionWaiters[$fiberKey])) {
            continue;
        }
        $count++;
    }

    return $count;
}
}

/**
 * @param array<int|string, mixed> $admissionWaiters
 */
if (!\function_exists('wlsCountFiberAdmissionWaiters')) {
function wlsCountFiberAdmissionWaiters(array $admissionWaiters): int
{
    return \count($admissionWaiters);
}
}

/**
 * Whether another request may enter the admission wait queue (not a hard reject of active work).
 */
if (!\function_exists('wlsFiberAdmissionQueueHasRoom')) {
function wlsFiberAdmissionQueueHasRoom(int $waitingCount, int $queueDepth, int $maxActive): bool
{
    if ($maxActive <= 0) {
        return true;
    }
    if ($queueDepth <= 0) {
        return true;
    }

    return $waitingCount < $queueDepth;
}
}

/**
 * Build a 503 for admission queue full / wait timeout / memory pressure
 * (after queueing, not instant reject — except memory with no queue).
 */
if (!\function_exists('wlsFiberAdmissionUnavailableResponse')) {
function wlsFiberAdmissionUnavailableResponse(string $reason = 'timeout'): string
{
    $body = 'Service Unavailable';
    $retryAfter = $reason === 'retirement_draining' ? '0' : ($reason === 'queue_full' ? '1' : '2');

    return 'HTTP/1.1 503 Service Unavailable' . "\r\n"
        . 'Content-Type: text/plain; charset=utf-8' . "\r\n"
        . 'Retry-After: ' . $retryAfter . "\r\n"
        . 'X-WLS-Admission: ' . $reason . "\r\n"
        . 'Content-Length: ' . \strlen($body) . "\r\n"
        . 'Connection: close' . "\r\n\r\n"
        . $body;
}
}

/**
 * Thin wrapper around WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate.
 *
 * @return array{
 *   admit:bool,
 *   critical:bool,
 *   absolute_headroom_bytes:int,
 *   pressure:float,
 *   compacted:bool,
 *   reason:?string
 * }
 */
if (!\function_exists('wlsFiberAdmissionMemoryGateEvaluate')) {
function wlsFiberAdmissionMemoryGateEvaluate(bool $compactIfNeeded = true, ?int $activeFibers = null): array
{
    if (!\class_exists(\Weline\Server\Service\WorkerResponseMemoryGuard::class, false)
        && !\class_exists(\Weline\Server\Service\WorkerResponseMemoryGuard::class)
    ) {
        return [
            'admit' => true,
            'critical' => false,
            'absolute_headroom_bytes' => \PHP_INT_MAX,
            'pressure' => 0.0,
            'compacted' => false,
            'reason' => null,
        ];
    }

    return \Weline\Server\Service\WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate($compactIfNeeded, $activeFibers);
}
}

/**
 * Unlimited max_active path: delay/recompact before memory_pressure 503.
 * Soft miss waits; hard-floor critical may fail-closed early.
 */
if (!\function_exists('wlsFiberAdmissionWaitForMemoryOrReject')) {
function wlsFiberAdmissionWaitForMemoryOrReject(int $waitMs, int $sliceMs = 25): array
{
    $waitMs = \max(0, $waitMs);
    $sliceMs = \max(5, \min(200, $sliceMs));
    $deadline = wlsWorkerMonotonicNow() + ($waitMs / 1000.0);
    $nextCompactAt = 0.0;
    while (true) {
        $now = wlsWorkerMonotonicNow();
        $compact = $now >= $nextCompactAt;
        if ($compact) {
            $nextCompactAt = $now + 2.0;
        }
        $gate = wlsFiberAdmissionMemoryGateEvaluate($compact);
        if (($gate['admit'] ?? false) === true || ($gate['reason'] ?? null) === 'retirement_draining') {
            return $gate;
        }
        if (($gate['critical'] ?? false) === true) {
            return $gate;
        }
        if ($now >= $deadline) {
            return $gate;
        }
        \Weline\Framework\Runtime\SchedulerSystem::yieldDelay($sliceMs);
    }
}
}

/**
 * Apply optional wls.fiber.admission_memory_headroom_bytes from resolved admission config.
 *
 * @param array{admission_memory_headroom_bytes?:int} $fiberAdmissionConfig
 */
if (!\function_exists('wlsFiberAdmissionApplyMemoryHeadroomConfig')) {
function wlsFiberAdmissionApplyMemoryHeadroomConfig(array $fiberAdmissionConfig): void
{
    if (!\class_exists(\Weline\Server\Service\WorkerResponseMemoryGuard::class, false)
        && !\class_exists(\Weline\Server\Service\WorkerResponseMemoryGuard::class)
    ) {
        return;
    }
    $bytes = (int)($fiberAdmissionConfig['admission_memory_headroom_bytes'] ?? 0);
    \Weline\Server\Service\WorkerResponseMemoryGuard::setAdmissionMemoryHeadroomBytes($bytes);
}
}

/** Bound queue cache probes to one in-flight lookup per Worker process. */
if (!\function_exists('wlsTryFiberAdmissionCacheProbe')) {
function wlsTryFiberAdmissionCacheProbe(callable $probe): bool
{
    static $inProgress = false;
    if ($inProgress) {
        return false;
    }
    $inProgress = true;
    try {
        return (bool)$probe();
    } finally {
        try {
            // A waiting Fiber has no admission slot. Cache probes may acquire
            // a request-owned DB lease; return it before the next wait slice.
            \Weline\Framework\Database\Connection\Pool\ConnectionPool::releaseCurrentOwnerIdleConnections();
        } finally {
            $inProgress = false;
        }
    }
}
}

/**
 * Wait inside a request Fiber for an active admission slot.
 *
 * Yields to the scheduler so in-flight requests can finish. Callers must reserve
 * `$admissionWaiters[$fiberKey]` before starting the Fiber (closes depth races);
 * this function clears that reservation when the wait ends (admit, timeout, or
 * an early response). A null result means the optional probe found a response.
 *
 * @param array<int|string, array<string, mixed>> $activeFibers
 * @param array<int|string, mixed> $admissionWaiters
 * @param-out string|null $rejectReason timeout|memory_pressure when returning false
 */
if (!\function_exists('wlsAwaitFiberAdmissionSlot')) {
function wlsAwaitFiberAdmissionSlot(
    array &$activeFibers,
    array &$admissionWaiters,
    int|string $fiberKey,
    int $maxActive,
    int $waitMs,
    int $sliceMs = 25,
    ?callable $earlyResponseReady = null,
    int $probeIntervalMs = 5000,
    ?string &$rejectReason = null,
): ?bool {
    $rejectReason = null;
    if ($maxActive <= 0) {
        unset($admissionWaiters[$fiberKey]);
        if (isset($activeFibers[$fiberKey]) && \is_array($activeFibers[$fiberKey])) {
            $activeFibers[$fiberKey]['admission_waiting'] = false;
        }

        return true;
    }

    $admissionWaiters[$fiberKey] = true;
    if (isset($activeFibers[$fiberKey]) && \is_array($activeFibers[$fiberKey])) {
        $activeFibers[$fiberKey]['admission_waiting'] = true;
    }

    $now = wlsWorkerMonotonicNow();
    $deadline = $now + ($waitMs / 1000.0);
    $nextProbeAt = $now + (\max(1, $probeIntervalMs) / 1000.0);
    // Periodic compact while delaying for soft memory pressure (prefer wait over 503).
    $nextMemoryCompactAt = 0.0;
    try {
        while (true) {
            $now = wlsWorkerMonotonicNow();
            if ($earlyResponseReady !== null && $now >= $nextProbeAt) {
                $nextProbeAt = $now + (\max(1, $probeIntervalMs) / 1000.0);
                if (wlsTryFiberAdmissionCacheProbe($earlyResponseReady)) {
                    return null;
                }
            }

            $slotLimit = $maxActive;
            if (\class_exists(\Weline\Server\Service\AdaptiveFiberMaxActive::class, false)
                || \class_exists(\Weline\Server\Service\AdaptiveFiberMaxActive::class)
            ) {
                if (\Weline\Server\Service\AdaptiveFiberMaxActive::isConfigured()) {
                    \Weline\Server\Service\AdaptiveFiberMaxActive::observe(
                        wlsCountActiveFibersForAdmission($activeFibers, $admissionWaiters),
                        \function_exists('wlsCountFiberAdmissionWaiters')
                            ? wlsCountFiberAdmissionWaiters($admissionWaiters)
                            : \count($admissionWaiters)
                    );
                    $slotLimit = \Weline\Server\Service\AdaptiveFiberMaxActive::current();
                }
            }
            $activeForAdmission = wlsCountActiveFibersForAdmission($activeFibers, $admissionWaiters);
            $slotFree = $activeForAdmission < $slotLimit;
            if ($slotFree) {
                $compactNow = $now >= $nextMemoryCompactAt;
                if ($compactNow) {
                    $nextMemoryCompactAt = $now + 2.0;
                }
                $gate = wlsFiberAdmissionMemoryGateEvaluate($compactNow, $activeForAdmission);
                if (($gate['admit'] ?? false) === true) {
                    return true;
                }
                // 已正式排水：绝不把请求压在队列里等到超时，立即返回让上游/代理切到健康节点。
                if (($gate['reason'] ?? null) === 'retirement_draining') {
                    $rejectReason = 'retirement_draining';

                    return false;
                }
                // Hard floor: fail-closed early (system near collapse). Soft miss → keep waiting.
                if (($gate['critical'] ?? false) === true) {
                    $rejectReason = 'memory_pressure';

                    return false;
                }
            }

            if ($now >= $deadline) {
                $gate = wlsFiberAdmissionMemoryGateEvaluate(false, $activeForAdmission);
                if (($gate['reason'] ?? null) === 'retirement_draining') {
                    $rejectReason = 'retirement_draining';
                } else {
                    $rejectReason = (($gate['admit'] ?? false) !== true)
                        ? 'memory_pressure'
                        : 'timeout';
                }

                return false;
            }
            if (isset($activeFibers[$fiberKey]) && \is_array($activeFibers[$fiberKey])) {
                $activeFibers[$fiberKey]['admission_waiting'] = true;
            }
            \Weline\Framework\Runtime\SchedulerSystem::yieldDelay(\max(5, $sliceMs));
        }
    } finally {
        unset($admissionWaiters[$fiberKey]);
        if (isset($activeFibers[$fiberKey]) && \is_array($activeFibers[$fiberKey])) {
            $activeFibers[$fiberKey]['admission_waiting'] = false;
        }
    }
}
}

/**
 * 进入 Fiber 请求上下文；有其他挂起请求 Fiber 时，省略会破坏同伴状态的 reset 回调。
 */
if (!\function_exists('wlsSharedFiberRequestContextEnter')) {
function wlsSharedFiberRequestContextEnter(mixed $conn, int|string|null $connectionId = null): void
{
    // Establish a Fiber-owned Context before any resetter can consult
    // RequestContext. Without this, Context::getCurrent() falls back to the
    // event-loop main Context and a new request can erase process-main state.
    \Weline\Framework\Context::enter(new \Weline\Framework\Context([
        'meta' => ['type' => 'request', 'mode' => 'wls'],
    ]));

    $failures = [];
    $omitCallbacks = null;
    try {
        if (
            \Weline\Framework\Runtime\Runtime::isPersistent()
            && \Weline\Framework\Runtime\WlsConcurrency::getOtherSuspendedRequestFiberCount() > 0
        ) {
            $omitCallbacks = \Weline\Framework\Runtime\WlsConcurrency::callbackNamesOmittableWithPeerFibers();
        }
        \Weline\Framework\Runtime\StateManager::reset($omitCallbacks);
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'state_manager', $e);
    }

    try {
        \Weline\Framework\Runtime\RequestContext::cleanup();
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'request_context', $e);
    }
    try {
        // New-request enter: HARD clear. Soft projection is restore-only
        // ({@see Url::projectWlsFiberParserScratchAfterRestore}).
        \Weline\Framework\Http\Url::resetParserRequestCaches();
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'url_parser_scratch', $e);
    }
    try {
        \Weline\Framework\Http\Sse\SseContext::reset();
        \Weline\Framework\Http\Sse\SseContext::setConnection($conn);
        \Weline\Framework\Http\Sse\SseContext::clearWriteCallback();
        \Weline\Framework\Http\Sse\SseContext::clearAliveCallback();
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'sse_context', $e);
    }

    $resolvedConnectionId = $connectionId;
    if ($resolvedConnectionId === null && \is_resource($conn)) {
        $resolvedConnectionId = \get_resource_id($conn);
    }

    $context = \Weline\Framework\Context::current();
    $context->set('meta.type', 'request');
    $context->set('meta.mode', 'wls');
    $context->set('runtime.connection_id', $resolvedConnectionId === null ? '' : (string)$resolvedConnectionId);
    $context->set('runtime.chain_id', $resolvedConnectionId === null ? '' : (string)$resolvedConnectionId);
    $context->setRuntimeAttr('connection_id', $resolvedConnectionId === null ? '' : (string)$resolvedConnectionId);
    $context->setRuntimeAttr('chain_id', $resolvedConnectionId === null ? '' : (string)$resolvedConnectionId);
    \Weline\Framework\Runtime\RequestContext::setConnectionId(
        $resolvedConnectionId === null ? null : (string)$resolvedConnectionId
    );

    if ($failures !== []) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_entry_reset_failure'
        );
        throw new \Weline\Framework\Runtime\RequestResetException(
            'worker_request_enter',
            $failures,
        );
    }
}
}

if (!\function_exists('wlsFiberRequestContextEnter')) {
function wlsFiberRequestContextEnter(mixed $conn, int|string|null $connectionId = null): void
{
    wlsSharedFiberRequestContextEnter($conn, $connectionId);
}
}

/**
 * Fiber 请求结束后统一清台（响应已完成/连接已关闭后调用）。
 */
if (!\function_exists('wlsSharedFiberRequestContextLeave')) {
function wlsSharedFiberRequestContextLeave(): void
{
    $failures = [];
    try {
        if (\session_status() === PHP_SESSION_ACTIVE) {
            @\session_write_close();
        }
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'native_session_close', $e);
    }
    try {
        \Weline\Framework\Http\Sse\SseContext::reset();
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'sse_context', $e);
    }

    try {
        if (\class_exists(\Weline\Framework\Session\SessionFactory::class, false)) {
            \Weline\Framework\Session\SessionFactory::getInstance()->resetRequestInstances();
        }
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'session_factory', $e);
    }

    $fiber = \Fiber::getCurrent();
    $hasOwnedContext = $fiber === null
        ? \Weline\Framework\Context::getCurrent() !== null
        : \Weline\Framework\Context::getForFiber($fiber) !== null;
    if ($hasOwnedContext) {
        try {
            \Weline\Framework\Runtime\RequestContext::cleanup();
        } catch (\Throwable $e) {
            \Weline\Framework\Runtime\RequestResetException::append($failures, 'request_context', $e);
        }
    }
    try {
        \Weline\Framework\Manager\ObjectManager::removeInstance(\Weline\Framework\Http\Request::class);
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'request_instance', $e);
    }
    try {
        $resolvedClass = \Weline\Framework\Manager\ObjectManager::parserClass(\Weline\Framework\Http\Request::class);
        if ($resolvedClass !== \Weline\Framework\Http\Request::class) {
            \Weline\Framework\Manager\ObjectManager::removeInstance($resolvedClass);
        }
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'resolved_request_instance', $e);
    }
    try {
        \Weline\Framework\Context::leave();
    } catch (\Throwable $e) {
        \Weline\Framework\Runtime\RequestResetException::append($failures, 'context_leave', $e);
    }

    if ($failures !== []) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_leave_cleanup_failure'
        );
        throw new \Weline\Framework\Runtime\RequestResetException(
            'worker_request_leave',
            $failures,
        );
    }
}
}

if (!\function_exists('wlsFiberRequestContextLeave')) {
function wlsFiberRequestContextLeave(): void
{
    wlsSharedFiberRequestContextLeave();
}
}

if (!\function_exists('wlsDrainPostResponseTasks')) {
function wlsDrainPostResponseTasks(
    int $activeRequests = 0,
    array $requestBuffers = [],
    array $writeBuffers = [],
    ?int $currentConnId = null
): void
{
    if (!\class_exists(\Weline\Framework\Runtime\PostResponseTaskQueue::class)) {
        return;
    }

    // D-FW-26 发布快车道：fpc_publish 豁免 defer-when-busy。生产实证（2026-11-30）
    // publish 入队 → drain 启动实测被推迟 25-63s，而发布执行本身亚秒（26/26 ≤1s，
    // p50 0ms）——延迟 100% 在调度层。grace-wait follower 是悬挂活 fiber，计入
    // activeRequests 的「忙」→ follower 等待的发布被 follower 自己推迟（循环饿死）
    // → follower 超时 → meta-refresh 重试 → 重复重建（25-60s SSR CPU/次）。事件循环
    // 阻塞语义：预算 8ms + 至多一个慢任务超支 ≈ 亚秒/次且调用频率低，比饿死便宜
    // 数个数量级。预算与主 drain 解耦，防止运维调大主预算时放大循环阻塞；
    // budget=0 为运维 kill switch（显式降级回纯 defer 语义）。
    $publishLaneBudget = (float)(\Weline\Framework\App\Env::get('wls.post_response_task_publish_lane_budget_ms', 8) ?? 8);
    if ($publishLaneBudget > 0) {
        $publishLaneMaxTasks = \max(1, (int)(\Weline\Framework\App\Env::get('wls.post_response_task_publish_lane_max_tasks', 4) ?: 4));
        try {
            \Weline\Framework\Runtime\PostResponseTaskQueue::drain($publishLaneBudget, $publishLaneMaxTasks, 'fpc_publish|');
        } catch (\Throwable $publishLaneThrowable) {
            // 快车道逃逸不得阻断主 drain；与本文件主 drain 同纪律：
            // drain 异常按 worker 腐败对待，请求隔离退役。
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'post_response_publish_lane_failure'
            );
            \Weline\Server\Log\WlsLogger::error_(
                'Post-response publish lane failed; Worker quarantine requested: ' . $publishLaneThrowable->getMessage()
            );
        }
    }

    $deferWhenBusy = (bool)(\Weline\Framework\App\Env::get('wls.post_response_task_defer_when_busy', true) ?? true);
    if ($deferWhenBusy && wlsWorkerHasPendingRequestWork($activeRequests, $requestBuffers, $writeBuffers, $currentConnId)) {
        return;
    }

    // Default 8: idle cycles should clear a short backlog under budget_ms, not stick at 1/task/cycle.
    $maxTasks = (int)(\Weline\Framework\App\Env::get('wls.post_response_task_max_per_drain', 8) ?: 8);
    try {
        \Weline\Framework\Runtime\PostResponseTaskQueue::drain(
            (float)(\Weline\Framework\App\Env::get('wls.post_response_task_budget_ms', 8) ?: 8),
            \max(1, $maxTasks)
        );
    } catch (\Throwable $throwable) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'post_response_cleanup_failure'
        );
        \Weline\Server\Log\WlsLogger::error_(
            'Post-response cleanup failed; Worker quarantine requested: ' . $throwable->getMessage()
        );
    }
}
}

/**
 * Unwind a suspended request Fiber so its Runtime and Worker finally blocks
 * execute before the connection state and request scope are discarded.
 *
 * Request cleanup can cross several cooperative suspension points while nested
 * finally blocks release sessions, cache leases, and database state. Retry a
 * bounded number of throws before grading the cancel incomplete, and only
 * quarantine the Worker after a streak of incomplete cancels (not a single flake).
 */
if (!\function_exists('wlsUnwindRequestFiberForCancellation')) {
function wlsUnwindRequestFiberForCancellation(
    \Fiber $fiber,
    mixed $fiberContext = null,
    string $reason = 'request_cancelled',
): bool {
    if ($fiber->isTerminated()) {
        \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberCancelling($fiber);
        \Weline\Server\Service\WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
        return true;
    }
    if (\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber)) {
        // Already quarantined and parked without a waker: only the Worker
        // drain (hard deadline) may reclaim it. Re-requesting drain here on
        // every retry tick resets drainStartTime and turns the quarantine into
        // a zombie Worker that closed its listener but never exits.
        return false;
    }
    if (!$fiber->isSuspended()) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_fiber_cancel_not_suspended'
        );
        return false;
    }

    $maxThrows = 16;
    for ($attempt = 0; $attempt < $maxThrows; $attempt++) {
        if ($fiber->isTerminated()) {
            break;
        }
        if (\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber)) {
            break;
        }
        if (!$fiber->isSuspended()) {
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'request_fiber_cancel_not_suspended'
            );
            return false;
        }
        // Cleanup frames that swallow \Throwable park again; while marked,
        // their next cooperative wait re-throws instead of parking so a finite
        // finally chain can finish inside this throw's budget.
        \Weline\Framework\Runtime\SchedulerSystem::markFiberCancelling($fiber);
        if (!\Weline\Framework\Runtime\SchedulerSystem::beginCancellationThrow($fiber)) {
            break;
        }
        try {
            if ($fiberContext !== null && \method_exists($fiberContext, 'restoreForFiber')) {
                $fiberContext->restoreForFiber($fiber);
            }
            $fiber->throw(new \Weline\Framework\Runtime\RequestExitException());
        } catch (\Weline\Framework\Runtime\RequestExitException) {
            // Expected control flow after request finally blocks have unwound.
        } catch (\Throwable $throwable) {
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'request_fiber_cancel_failure'
            );
            \Weline\Server\Log\WlsLogger::error_(
                'Request Fiber cancellation failed (' . $reason . '): ' . $throwable->getMessage()
            );
            return false;
        }
    }

    if ($fiber->isTerminated()) {
        \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberCancelling($fiber);
        \Weline\Server\Service\WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
        return true;
    }

    if (\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber)) {
        // The shared wait/throw budget is exhausted: an adversarial catch-all
        // loop kept re-suspending. The Fiber is parked without a waker and is
        // retained (never force-closed, so its finally chain is not run at an
        // arbitrary point). Quarantine now and let the drain/hard deadline
        // retire the Worker instead of looping on this Fiber.
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_fiber_cancel_exhausted'
        );
        \Weline\Server\Log\WlsLogger::error_(
            'Request Fiber cancellation budget exhausted ('
            . $reason . '); Worker quarantine requested'
        );

        return false;
    }

    $streak = \Weline\Server\Service\WorkerResponseMemoryGuard::noteIncompleteRequestFiberCancel();
    $threshold = \Weline\Server\Service\WorkerResponseMemoryGuard::INCOMPLETE_REQUEST_FIBER_CANCEL_QUARANTINE_STREAK;
    if ($streak >= $threshold) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_fiber_cancel_incomplete'
        );
        \Weline\Server\Log\WlsLogger::error_(
            'Request Fiber remained suspended after cancellation ('
            . $reason . '); Worker quarantine streak ' . $streak . '/' . $threshold
        );
    } else {
        \Weline\Server\Log\WlsLogger::warning_(
            'Request Fiber remained suspended after cancellation ('
            . $reason . '); incomplete streak ' . $streak . '/' . $threshold
            . ' (quarantine deferred)'
        );
    }

    return false;
}
}

if (!\function_exists('wlsPendingFiberRetirements')) {
/**
 * Fibers whose cancellation could not finish yet.
 *
 * The entry is the strong reference that keeps a still-suspended Fiber alive
 * for a later retry. Dropping it would force-close the Fiber (finally and
 * destructors run at an arbitrary point), which is exactly what must not
 * happen while it still owns request state.
 *
 * @return array<int, array{fiber:\Fiber, context:mixed, reason:string, attempts:int}>
 */
function &wlsPendingFiberRetirements(): array
{
    static $pending = [];

    return $pending;
}
}

if (!\function_exists('wlsIsFiberRetiring')) {
function wlsIsFiberRetiring(\Fiber $fiber): bool
{
    return isset(wlsPendingFiberRetirements()[\spl_object_id($fiber)]);
}
}

if (!\function_exists('wlsHasPendingFiberRetirement')) {
function wlsHasPendingFiberRetirement(\Fiber $fiber): bool
{
    return wlsIsFiberRetiring($fiber);
}
}

if (!\function_exists('wlsFiberBoundaryResultWritable')) {
/**
 * A retiring Fiber must not publish boundary results: its connId may already
 * belong to a new connection by the time a retry resumes it.
 */
function wlsFiberBoundaryResultWritable(?\Fiber $fiber): bool
{
    return !$fiber instanceof \Fiber || !wlsIsFiberRetiring($fiber);
}
}

if (!\function_exists('wlsForgetFiberBoundaryResult')) {
function wlsForgetFiberBoundaryResult(array &$fiberResults, int|string $connId): void
{
    unset($fiberResults[$connId]);
}
}

if (!\function_exists('wlsRetireRequestFiber')) {
/**
 * Retire one request Fiber: cancel timers, unwind its finally chain, and only
 * report success once it is really terminated.
 *
 * On failure the Fiber stays registered for {@see wlsDrainPendingFiberRetirements()};
 * callers must NOT unset their entry and must not run teardown yet.
 */
function wlsRetireRequestFiber(
    \Fiber $fiber,
    mixed $fiberContext = null,
    string $reason = 'request_cancelled',
    ?\Weline\Server\Scheduler\FiberScheduler $fiberScheduler = null,
): bool {
    $pending = &wlsPendingFiberRetirements();
    $key = \spl_object_id($fiber);

    if ($fiber->isTerminated()) {
        unset($pending[$key]);

        return true;
    }
    // FPC single-flight builders are shared work: a visitor abort must not
    // cancel timers or throw into the lock holder. Drain/shutdown still retire.
    if (
        \Weline\Framework\Runtime\SchedulerSystem::fiberMustComplete($fiber)
        && \in_array($reason, [
            'connection_closed',
            'tls_connection_closed',
            'idle_or_heartbeat_timeout',
            'tls_idle_or_heartbeat_timeout',
            'http3_idle_or_heartbeat_timeout',
            'http2_stream_reset',
            'http2_connection_error',
            'request_cancelled',
        ], true)
    ) {
        return false;
    }

    if ($fiberScheduler instanceof \Weline\Server\Scheduler\FiberScheduler) {
        $fiberScheduler->cancelTimersForFiber($fiber);
    }
    if (\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber)) {
        // Hard-stopped Fibers are idempotently left for the Worker drain;
        // retries must not throw again, log again, or re-arm the drain clock.
        return false;
    }

    // Register before unwinding so boundary-result writes during the unwind
    // are suppressed (the connId may be reused while this Fiber is retained).
    $pending[$key] = [
        'fiber' => $fiber,
        'context' => $fiberContext,
        'reason' => $reason,
        'attempts' => (int)($pending[$key]['attempts'] ?? 0) + 1,
    ];

    if (wlsUnwindRequestFiberForCancellation($fiber, $fiberContext, $reason) && $fiber->isTerminated()) {
        unset($pending[$key]);

        return true;
    }

    if ($fiber->isTerminated()) {
        unset($pending[$key]);

        return true;
    }

    return false;
}
}

if (!\function_exists('wlsDrainPendingFiberRetirements')) {
/**
 * Retry retained Fiber retirements. Successful entries are torn down and
 * dropped; the rest stay registered for the next event-loop tick.
 */
function wlsDrainPendingFiberRetirements(int $maxPerTick = 8): int
{
    $pending = &wlsPendingFiberRetirements();
    if ($pending === []) {
        return 0;
    }
    if (\Weline\Server\Service\WorkerResponseMemoryGuard::hasDrainAfterResponseRequest()) {
        // The Worker is retiring anyway; do not burn finally chains in a loop.
        return 0;
    }

    $completed = 0;
    $attempted = 0;
    foreach ($pending as $key => $entry) {
        if ($attempted >= $maxPerTick) {
            break;
        }
        $attempted++;
        $fiber = $entry['fiber'] ?? null;
        if (!$fiber instanceof \Fiber) {
            unset($pending[$key]);
            continue;
        }
        if (\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber)) {
            // Parked without a waker and quarantined: throwing into it again
            // would resume the adversarial loop. The Worker drain reclaims it.
            continue;
        }

        $terminated = $fiber->isTerminated();
        if (!$terminated) {
            $terminated = wlsUnwindRequestFiberForCancellation(
                $fiber,
                $entry['context'] ?? null,
                (string)($entry['reason'] ?? 'request_cancelled'),
            ) && $fiber->isTerminated();
        }
        if (!$terminated) {
            continue;
        }

        try {
            \Weline\Framework\Runtime\FiberTeardown::release($fiber);
        } catch (\Throwable $throwable) {
            \Weline\Server\Log\WlsLogger::warning_(
                'Fiber teardown after retirement failed: ' . $throwable->getMessage()
            );
        }
        unset($pending[$key]);
        // Drop the last local strong references in this tick.
        unset($entry, $fiber);
        $completed++;
    }

    return $completed;
}
}

if (!\function_exists('wlsClearPendingFiberRetirements')) {
/** @internal Test isolation: drop the retry ledger without touching the Fibers. */
function wlsClearPendingFiberRetirements(): void
{
    $pending = &wlsPendingFiberRetirements();
    $pending = [];
}
}

/**
 * Capture a suspended request Fiber's WlsFiberContext.
 *
 * When $fiberScheduler is provided (SSL/HTTP3), capture failure must NOT leave
 * a suspended Fiber unregistered: cancel timers, unwind, clear OM/Template/FOB
 * bags, unregister, and return null so the caller can close the transport.
 * Without a scheduler (legacy), rethrow after quarantine signal — callers must
 * clean up themselves (see worker.php).
 */
if (!\function_exists('wlsCaptureSuspendedRequestFiberOrQuarantine')) {
function wlsCaptureSuspendedRequestFiberOrQuarantine(
    \Fiber $fiber,
    ?\Weline\Server\Scheduler\FiberScheduler $fiberScheduler = null,
): ?\Weline\Framework\Runtime\WlsFiberContext {
    try {
        return \Weline\Framework\Runtime\WlsFiberContext::captureForFiber($fiber);
    } catch (\Throwable $throwable) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_fiber_initial_capture_failure'
        );
        \Weline\Server\Log\WlsLogger::error_(
            'Initial Request Fiber capture failed; Worker quarantine requested: '
            . $throwable->getMessage()
        );
        if ($fiberScheduler instanceof \Weline\Server\Scheduler\FiberScheduler) {
            if (wlsRetireRequestFiber(
                $fiber,
                null,
                'initial_context_capture_failure',
                $fiberScheduler,
            )) {
                \Weline\Framework\Runtime\FiberTeardown::release($fiber);
            }
            // On failure the retirement ledger retains the Fiber; the caller
            // closes the transport and the next tick retries the unwind.
            try {
                $fiberScheduler->unregisterFiber();
            } catch (\Throwable) {
            }

            return null;
        }
        throw $throwable;
    }
}
}

if (!\function_exists('wlsWorkerHasPendingRequestWork')) {
function wlsWorkerHasPendingRequestWork(
    int $activeRequests,
    array $requestBuffers,
    array $writeBuffers,
    ?int $currentConnId
): bool {
    if ($activeRequests > 0) {
        return true;
    }

    foreach ($requestBuffers as $connId => $buffer) {
        if ($currentConnId !== null && (int)$connId === $currentConnId) {
            continue;
        }
        if (\is_string($buffer) && $buffer !== '') {
            return true;
        }
    }

    foreach ($writeBuffers as $connId => $buffer) {
        if ($currentConnId !== null && (int)$connId === $currentConnId) {
            continue;
        }
        if (\is_string($buffer) && $buffer !== '') {
            return true;
        }
    }

    return false;
}
}

if (!\function_exists('wlsGetStaticFileCacheStatus')) {
function wlsGetStaticFileCacheStatus(): array
{
    if (!\function_exists('handleStaticFile')) {
        return [];
    }

    $rawStatus = handleStaticFile('__CACHE_STATUS__', '');
    if (!\is_string($rawStatus) || $rawStatus === '') {
        return [];
    }

    $decoded = \json_decode($rawStatus, true);
    return \is_array($decoded) ? $decoded : [];
}
}

if (!\function_exists('wlsCompactWorkerMemoryCaches')) {
function wlsCompactWorkerMemoryCaches(
    string $reason,
    int $maxMemoryBytes = 0,
    float $staticClearPressure = 0.70,
    int $staticClearMinBytes = 16777216,
    bool $forceStaticClear = false
): array {
    $beforeMemory = \memory_get_usage(true);
    $pressure = $maxMemoryBytes > 0 ? $beforeMemory / $maxMemoryBytes : 0.0;
    $status = wlsGetStaticFileCacheStatus();
    $staticSize = (int)($status['size'] ?? 0);
    $staticCount = (int)($status['count'] ?? 0);
    $staticClear = [
        'cleared' => false,
        'reason' => $reason,
        'count' => $staticCount,
        'size' => $staticSize,
        'pressure' => $pressure,
    ];

    if (
        \function_exists('handleStaticFile')
        && ($forceStaticClear || $staticSize >= $staticClearMinBytes || $pressure >= $staticClearPressure)
        && ($staticSize > 0 || $staticCount > 0 || $forceStaticClear)
    ) {
        $rawClear = handleStaticFile('__CLEAR_CACHE__', '');
        if (\is_string($rawClear) && \preg_match('/^cleared:(\d+):(\d+)$/', $rawClear, $matches) === 1) {
            $staticClear['count'] = (int)$matches[1];
            $staticClear['size'] = (int)$matches[2];
        }
        $staticClear['cleared'] = true;
    }

    $compaction = \Weline\Server\Service\WorkerResponseMemoryGuard::compact();
    $compaction['static_file_cache'] = $staticClear;
    $compaction['memory_before_bytes'] = $beforeMemory;
    $compaction['memory_after_bytes'] = \memory_get_usage(true);

    return $compaction;
}
}

if (!\function_exists('wlsWorkerMemoryHealthDiagnostics')) {
function wlsWorkerMemoryHealthDiagnostics(bool $includeStaticProperties = false, bool $includeObjectProperties = false): array
{
    $diagnostics = [
        'memory_usage_allocated' => \memory_get_usage(true),
        'memory_usage_used' => \memory_get_usage(false),
        'memory_peak_allocated' => \memory_get_peak_usage(true),
        'memory_peak_used' => \memory_get_peak_usage(false),
        'static_file_cache' => wlsGetStaticFileCacheStatus(),
        'gc_status' => \function_exists('gc_status') ? \gc_status() : [],
        'object_manager' => [],
        'state_manager' => [],
    ];

    if (\class_exists(\Weline\Framework\Manager\ObjectManager::class, false)) {
        try {
            $diagnostics['object_manager'] = \Weline\Framework\Manager\ObjectManager::getRuntimeMemoryDiagnostics(12, $includeObjectProperties);
        } catch (\Throwable $throwable) {
            $diagnostics['object_manager_error'] = $throwable->getMessage();
        }
    }

    if (\class_exists(\Weline\Framework\Runtime\StateManager::class, false)) {
        try {
            $diagnostics['state_manager'] = \Weline\Framework\Runtime\StateManager::getStats();
        } catch (\Throwable $throwable) {
            $diagnostics['state_manager_error'] = $throwable->getMessage();
        }
    }

    // 与 worker_ssl 同款：暴露 post-response 任务队列状态，供 /_wls/health?memory=1 排水诊断（T5.0b）。
    if (\class_exists(\Weline\Framework\Runtime\PostResponseTaskQueue::class, false)) {
        try {
            $diagnostics['post_response_tasks'] = \Weline\Framework\Runtime\PostResponseTaskQueue::getRuntimeDiagnostics();
        } catch (\Throwable $throwable) {
            $diagnostics['post_response_tasks_error'] = $throwable->getMessage();
        }
    }

    if ($includeStaticProperties) {
        $diagnostics['static_properties'] = wlsWorkerStaticPropertyDiagnostics();
    }

    return $diagnostics;
}
}

if (!\function_exists('wlsWorkerStaticPropertyDiagnostics')) {
function wlsWorkerStaticPropertyDiagnostics(int $limit = 25, int $thresholdBytes = 8192): array
{
    $limit = \max(1, \min(100, $limit));
    $thresholdBytes = \max(0, $thresholdBytes);
    $items = [];
    $classesScanned = 0;
    $propertiesScanned = 0;

    foreach (\get_declared_classes() as $className) {
        if (!\str_starts_with($className, 'Weline\\') && !\str_starts_with($className, 'GuoLaiRen\\')) {
            continue;
        }

        try {
            $reflection = new \ReflectionClass($className);
            $properties = $reflection->getStaticProperties();
        } catch (\Throwable) {
            continue;
        }

        $classesScanned++;
        foreach ($properties as $propertyName => $value) {
            $propertiesScanned++;
            $approxBytes = wlsApproxMemoryValueSize($value);
            if ($approxBytes < $thresholdBytes) {
                continue;
            }
            $items[] = [
                'property' => $className . '::$' . (string)$propertyName,
                'type' => \get_debug_type($value),
                'count' => \is_countable($value) ? \count($value) : null,
                'approx_bytes' => $approxBytes,
            ];
        }
    }

    \usort(
        $items,
        static fn(array $a, array $b): int => ((int)$b['approx_bytes']) <=> ((int)$a['approx_bytes'])
    );

    return [
        'classes_scanned' => $classesScanned,
        'properties_scanned' => $propertiesScanned,
        'threshold_bytes' => $thresholdBytes,
        'top' => \array_slice($items, 0, $limit),
    ];
}
}


if (!\function_exists('wlsStripSetCookieFromFormattedHttp')) {
    /**
     * Remove all Set-Cookie header lines from a formatted HTTP/1.x response.
     * Used when shareable FPC suppress is pending after StateManager::reset.
     */
    function wlsStripSetCookieFromFormattedHttp(string $http): string
    {
        $headerEnd = \strpos($http, "\r\n\r\n");
        if ($headerEnd === false) {
            return $http;
        }
        $headerPart = \substr($http, 0, $headerEnd);
        $bodyPart = \substr($http, $headerEnd + 4);
        $lines = \preg_split("/\r\n/", $headerPart) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            if (\strncasecmp($line, 'Set-Cookie:', 11) === 0) {
                continue;
            }
            $kept[] = $line;
        }
        return \implode("\r\n", $kept) . "\r\n\r\n" . $bodyPart;
    }
}

if (!\function_exists('wlsWorkerApplyPendingSetCookieSuppress')) {
    /**
     * Re-arm FPC Set-Cookie suppress after reset; return true when suppress is active.
     *
     * @param object $runtime WlsRuntime (duck-typed for peek/rearm APIs)
     */
    function wlsWorkerApplyPendingSetCookieSuppress(object $runtime): bool
    {
        if (!\method_exists($runtime, 'peekPendingSuppressSetCookie')
            || !\method_exists($runtime, 'rearmPendingSetCookieSuppress')
        ) {
            return false;
        }
        if (!$runtime->peekPendingSuppressSetCookie()) {
            return false;
        }
        $runtime->rearmPendingSetCookieSuppress();

        return true;
    }
}

if (!\function_exists('wlsApproxMemoryValueSize')) {
function wlsApproxMemoryValueSize(mixed $value, int $depth = 0, int &$visited = 0): int
{
    if ($visited > 50000) {
        return 0;
    }
    $visited++;

    if (\is_string($value)) {
        return \strlen($value);
    }
    if (\is_int($value) || \is_float($value) || \is_bool($value) || $value === null) {
        return 16;
    }
    if (\is_object($value)) {
        return 128;
    }
    if (\is_resource($value)) {
        return 32;
    }
    if (!\is_array($value)) {
        return 0;
    }
    if ($depth >= 5) {
        return \count($value) * 32;
    }

    $size = 16;
    foreach ($value as $key => $item) {
        $size += \is_string($key) ? \strlen($key) : 16;
        $size += wlsApproxMemoryValueSize($item, $depth + 1, $visited);
        if ($visited > 50000) {
            break;
        }
    }

    return $size;
}
}

if (!\function_exists('wlsTryPublishModuleStatic')) {
    /**
     * 模块静态（`/static/{Vendor}/{Module}/...`）发布副本缺失时按需补发一次。
     *
     * 背景：模块静态只由部署期静态发布铺进 `pub/static/<Vendor>/<Module>/...`，
     * 请求期没有补发入口；一旦发布被跳过/中断，这些 URL 会**永久 404**
     * （整站部件 JS 全挂，例如 /static/Weline/Frontend/base/weline.modules.js）。
     * 本函数只在静态快路径已确认找不到文件时调用，命中后返回可读的发布后绝对路径。
     */
    function wlsTryPublishModuleStatic(string $uriPath): ?string
    {
        $path = '/' . \ltrim(\str_replace('\\', '/', $uriPath), '/');
        if (!\str_starts_with($path, '/static/')) {
            return null;
        }
        // 只有「模块静态」命名空间才补发：/static/{Vendor}/{Module}/...
        if (\preg_match('#^/static/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/#', $path) !== 1) {
            return null;
        }
        try {
            $gateway = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Theme\Service\ThemeResourceGateway::class
            );
            $published = $gateway->publishForRequestPath($path);
            if (!\is_string($published) || $published === '') {
                return null;
            }
            $absolute = \rtrim((string)\BP, '/\\') . $published;
            $absolute = \str_replace(['//', DS . DS], ['/', DS], $absolute);

            return (\is_file($absolute) && \is_readable($absolute)) ? $absolute : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
