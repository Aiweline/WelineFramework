<?php
declare(strict_types=1);

namespace Weline\Framework\Runtime;

use Weline\Framework\Context;
use Weline\Framework\Service\Query\Value\FrontendWorkerExecutionContext;
use Weline\Framework\Service\Query\Value\FrontendWorkerScopeBinding;

/**
 * Compatibility facade over the single framework Context.
 *
 * The long-term target is to remove direct RequestContext usage, but during the
 * refactor this keeps the rest of the framework running while centralizing
 * actual request state into Context.
 */
class RequestContext
{
    public const AREA_FRONTEND = 'frontend';
    public const AREA_BACKEND = 'backend';
    public const AREA_REST_FRONTEND = 'rest_frontend';
    public const AREA_REST_BACKEND = 'rest_backend';

    public const SSE_WRITER_KEY = 'framework.sse.writer';

    private const STORAGE_PATH = 'runtime.request_context.storage';
    private const CLEANUP_PATH = 'runtime.request_context.cleanup_callbacks';
    private const CAPTURE_DISCARD_PATH = 'runtime.request_context.capture_discard_callbacks';
    private const REQUEST_ID_PATH = 'runtime.request_context.request_id';
    private const CONNECTION_ID_PATH = 'runtime.request_context.connection_id';
    private const START_TIME_PATH = 'runtime.request_context.start_time';
    private const INITIALIZED_PATH = 'runtime.request_context.initialized';
    private const SCOPE_IDENTITY_PATH = 'runtime.request_context.scope_identity';
    private const SCOPE_STORE_ID_PATH = 'runtime.request_context.scope_store_id';
    private const SCOPE_CHANNEL_ID_PATH = 'runtime.request_context.scope_channel_id';
    private const SCOPE_TIMEZONE_PATH = 'runtime.request_context.scope_timezone';
    private const STOREFRONT_ROUTE_PATH = 'runtime.request_context.storefront_route_path';
    private const LEGACY_STOREFRONT_ROUTE_PATH = 'route.storefront_path';

    /** Max memo entries kept per request by {@see sharedSet()} (memory safety valve). */
    private const SHARED_MEMO_MAX_ENTRIES = 8192;
    /** Max bytes kept per request (safety valve against large config/theme JSON). */
    private const SHARED_MEMO_MAX_BYTES = 8388608; // 8 MiB
    /** A single value above this size is never memoised (256 KiB). */
    private const SHARED_MEMO_MAX_VALUE_BYTES = 262144;
    /** Max request memo scopes kept when cleanup did not run (worker crash safety). */
    private const SHARED_MEMO_MAX_SCOPES = 8;

    /**
     * 请求级共享 memo 的唯一袋（cross-Fiber）：一个请求一条记录。
     *
     * 值、字节、计数、代次曾是四条按 requestId 平行的静态数组，
     * 清理/溢出/淘汰时必须同时记得四条；现在只有这一个键，
     * {@see self::sharedClear()} 与 {@see self::pruneSharedMemoScopes()} 不可能漏删。
     *
     * @var array<string, array{values: array<string, mixed>, bytes: int, stats: array<string, int>, generations: array<string, int>}>
     */
    private static array $sharedRequests = [];

    /** @var bool|null diagnostics/test override for the request-memo kill switch */
    private static ?bool $sharedMemoEnabledOverride = null;

    /** @var array<string, array{0:int,1:bool}> file switch cache: path => [unixtime, present] */
    private static array $sharedMemoFileFlagCache = [];

    public static function init(): void
    {
        $context = self::ensureContext(true);
        $context->set(self::STORAGE_PATH, []);
        $context->set(self::CLEANUP_PATH, []);
        $context->set(self::CAPTURE_DISCARD_PATH, []);
        $requestId = self::generateRequestId();
        $connectionId = self::isWlsRequestContext($context)
            ? self::resolveConnectionId($context, (array)$context->get('input.server', []))
            : null;
        if ($connectionId === null) {
            $connectionId = $requestId;
        }
        $context->set(self::CONNECTION_ID_PATH, $connectionId);
        $context->set('runtime.connection_id', $connectionId ?? '');
        $context->set('runtime.chain_id', self::buildChainId($context, $connectionId));
        $context->set(self::REQUEST_ID_PATH, $requestId);
        $context->set(self::START_TIME_PATH, \microtime(true));
        $context->set(self::INITIALIZED_PATH, true);

        self::syncFromServer();
        // Arm request-trace only when panel cookies are present — otherwise TraceGate
        // stays disarmed and RequestLifecycleTrace is never autoloaded this request.
        if (\class_exists(TraceGate::class, false) || \class_exists(TraceGate::class)) {
            TraceGate::bootstrapFromRequest();
        }
    }

    public static function getRequestId(): ?string
    {
        return self::getId();
    }

    public static function getId(): ?string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }

        $id = $context->get(self::REQUEST_ID_PATH, null);
        return $id === null ? null : (string)$id;
    }

    public static function setId(?string $id): void
    {
        $context = self::ensureContext();
        $context->set(self::REQUEST_ID_PATH, $id);
        $context->set(self::INITIALIZED_PATH, $id !== null);
    }

    public static function getConnectionId(): ?string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }

        $id = $context->get(self::CONNECTION_ID_PATH, null);
        return $id === null || $id === '' ? null : (string)$id;
    }

    public static function setConnectionId(?string $id): void
    {
        $context = self::ensureContext();
        $normalized = self::normalizeScopeId($id);
        $context->set(self::CONNECTION_ID_PATH, $normalized);
        $context->set('runtime.connection_id', $normalized ?? '');
        $context->set('runtime.chain_id', self::buildChainId($context, $normalized));
        if ($normalized !== null) {
            self::publishServer('WELINE_CONNECTION_ID', $normalized);
        } else {
            self::forgetServer('WELINE_CONNECTION_ID');
        }
    }

    public static function getChainId(): ?string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }

        $chainId = $context->get('runtime.chain_id', null);
        if (\is_string($chainId) && $chainId !== '') {
            return $chainId;
        }

        return self::getStorageScopeId();
    }

    public static function getStorageScopeId(): ?string
    {
        return self::getConnectionId();
    }

    public static function getStartTime(): float
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return 0.0;
        }

        return (float)$context->get(self::START_TIME_PATH, 0.0);
    }

    public static function getElapsedMs(): float
    {
        return (\microtime(true) - self::getStartTime()) * 1000;
    }

    public static function set(string $key, mixed $value): void
    {
        $context = self::ensureContext();
        $storage = (array)$context->get(self::STORAGE_PATH, []);
        $storage[$key] = $value;
        $context->set(self::STORAGE_PATH, $storage);
        $context->set(self::INITIALIZED_PATH, true);
    }

    /**
     * Request-scoped memo: compute once per Fiber request, reuse downstream.
     *
     * Use for request-stable facts without a CachePolicy (DB snapshots, resolved
     * codes). Shareable L2 storefront facts still use StorefrontScopeHotCache.
     * Keys should be dotted + versioned (e.g. `product.identity_cutover.snapshot.v1`).
     *
     * @template T
     * @param callable(): T $builder
     * @return T
     */
    public static function remember(string $key, callable $builder): mixed
    {
        if (self::has($key)) {
            return self::get($key);
        }
        $value = $builder();
        self::set($key, $value);

        return $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return $default;
        }

        $storage = (array)$context->get(self::STORAGE_PATH, []);
        return $storage[$key] ?? $default;
    }

    /**
     * Request-scoped memo shared by every Fiber of the SAME logical request.
     *
     * `set()/get()` live in the current Context. WLS creates one Context per
     * request Fiber, and a child Fiber spawned inside a request receives a copy
     * of the parent Context, so Context-backed memos are not shared with it.
     * This store is keyed by request id (which the copy keeps) and dropped by
     * {@see cleanup()}, so request isolation is preserved while intra-request
     * Context forks keep seeing the same memo.
     *
     * INVARIANTS (do not relax):
     * - one scope per request id; request ids never repeat across requests;
     * - `cleanup()` drops the scope; if a request dies without cleanup, at most
     *   SHARED_MEMO_MAX_SCOPES scopes are kept (oldest dropped first);
     * - overflow (entries / bytes / single value) drops the whole scope — losing
     *   a memo is always semantically safe, it only costs one extra read;
     * - values must be request-stable DB snapshots; keys must be dotted +
     *   versioned and carry a generation bumped by every in-request write
     *   (e.g. `theme.model.row.v1.{key}.g{generation}`), so read-after-write
     *   stays live;
     * - kill switch: `wls.request_memo.enabled=false` turns the store inert
     *   without a code rollback (env / config).
     *
     * Use for request-stable DB snapshots (config rows, theme/version rows,
     * cache namespace generations).
     */
    public static function shared(string $key, callable $builder): mixed
    {
        if (self::sharedHas($key)) {
            return self::sharedGet($key);
        }
        $value = $builder();
        self::sharedSet($key, $value);

        return $value;
    }

    public static function sharedHas(string $key): bool
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return false;
        }
        $hit = \array_key_exists($key, self::$sharedRequests[$requestId]['values'] ?? []);
        self::sharedCount($requestId, $hit ? 'hits' : 'misses');

        return $hit;
    }

    public static function sharedGet(string $key, mixed $default = null): mixed
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return $default;
        }
        $values = self::$sharedRequests[$requestId]['values'] ?? [];

        return \array_key_exists($key, $values) ? $values[$key] : $default;
    }

    public static function sharedSet(string $key, mixed $value): void
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return;
        }
        $size = self::sharedValueSize($value);
        if ($size > self::SHARED_MEMO_MAX_VALUE_BYTES) {
            // A single oversized value must never be pinned in request memory.
            self::sharedCount($requestId, 'single_value_too_large');

            return;
        }
        $bytes = (int)(self::$sharedRequests[$requestId]['bytes'] ?? 0) + $size;
        if ($bytes > self::SHARED_MEMO_MAX_BYTES
            || \count(self::$sharedRequests[$requestId]['values'] ?? []) >= self::SHARED_MEMO_MAX_ENTRIES
        ) {
            // Safety valve: a runaway key/value space must not grow a worker's
            // request memory without bound. Dropping the memo is always safe;
            // stats and generations stay so counters do not restart at zero.
            self::$sharedRequests[$requestId]['values'] = [];
            self::$sharedRequests[$requestId]['bytes'] = 0;
            self::sharedCount($requestId, 'overflow_drop');

            return;
        }
        self::$sharedRequests[$requestId]['values'][$key] = $value;
        self::$sharedRequests[$requestId]['bytes'] = $bytes;
        self::sharedCount($requestId, 'sets');
        self::pruneSharedMemoScopes($requestId);
    }

    public static function sharedRemove(string $key): void
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return;
        }
        if (isset(self::$sharedRequests[$requestId]['values'][$key])) {
            $size = self::sharedValueSize(self::$sharedRequests[$requestId]['values'][$key]);
            self::$sharedRequests[$requestId]['bytes'] = \max(
                0,
                (int)(self::$sharedRequests[$requestId]['bytes'] ?? 0) - $size
            );
        }
        unset(self::$sharedRequests[$requestId]['values'][$key]);
    }

    /**
     * Current value of a request-scoped generation counter (0 when absent).
     *
     * Writers bump the counter; every memo key includes it, so a write
     * invalidates all reader memos captured before it in the same request.
     */
    public static function sharedGeneration(string $generationKey): int
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return 0;
        }

        return (int)(self::$sharedRequests[$requestId]['generations'][$generationKey] ?? 0);
    }

    /** Bump a request-scoped generation counter; returns the new value. */
    public static function sharedBumpGeneration(string $generationKey): int
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return 0;
        }
        $next = (int)(self::$sharedRequests[$requestId]['generations'][$generationKey] ?? 0) + 1;
        self::$sharedRequests[$requestId]['generations'][$generationKey] = $next;
        self::pruneSharedMemoScopes($requestId);

        return $next;
    }

    /** Drop every shared memo of the current request (request cleanup). */
    public static function sharedClear(): void
    {
        $requestId = self::sharedRequestId();
        if ($requestId === null) {
            return;
        }
        self::logSharedMemoStats($requestId);
        unset(self::$sharedRequests[$requestId]);
    }

    /**
     * Per-request memo counters (hits/misses/sets/overflow/…, bytes held).
     *
     * Low-frequency observability: logged from {@see sharedClear()} when
     * `wls.request_memo.stats_log` is enabled; also readable from diagnostics.
     *
     * @return array<string, int>
     */
    public static function sharedMemoStats(?string $requestId = null): array
    {
        $requestId ??= self::sharedRequestId();
        if ($requestId === null) {
            return [];
        }

        return (self::$sharedRequests[$requestId]['stats'] ?? []) + [
            'bytes' => (int)(self::$sharedRequests[$requestId]['bytes'] ?? 0),
            'entries' => \count(self::$sharedRequests[$requestId]['values'] ?? []),
        ];
    }

    /** Master switch + stats switch: LIVE file switches (no reload/compile needed). */
    public static function sharedMemoEnabled(): bool
    {
        if (self::$sharedMemoEnabledOverride !== null) {
            return self::$sharedMemoEnabledOverride;
        }
        // File kill switch: `touch generated/framework/request_memo.disabled`
        // makes the memo inert within ~1s in long-running WLS workers, without
        // reload/compile. The env flag below still works but needs a worker
        // restart (env is loaded at process start), so it is the secondary path.
        if (self::sharedMemoFileFlag('request_memo.disabled', 0) === true) {
            return false;
        }
        try {
            return (bool)\Weline\Framework\App\Env::get('wls.request_memo.enabled', true);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * File switch reader with a per-second cache (cheap: one is_file per second).
     *
     * @param string $relativePath relative to `BP . 'generated/framework/'`
     * @param int $default 0 = absent is false, 1 = absent is true
     */
    private static function sharedMemoFileFlag(string $relativePath, int $default): bool
    {
        $now = \time();
        $cached = self::$sharedMemoFileFlagCache[$relativePath] ?? null;
        if (\is_array($cached) && (int)($cached[0] ?? 0) === $now) {
            return (bool)($cached[1] ?? $default);
        }
        $present = \defined('BP')
            && \is_string(BP)
            && BP !== ''
            && \is_file(\rtrim(BP, '/\\') . '/generated/framework/' . $relativePath);
        self::$sharedMemoFileFlagCache[$relativePath] = [$now, $present];

        return $present;
    }

    /** Stats logging: env flag OR live file `generated/framework/request_memo.stats`. */
    private static function sharedMemoStatsLogEnabled(): bool
    {
        if (self::sharedMemoFileFlag('request_memo.stats', 0) === true) {
            return true;
        }
        try {
            return (bool)\Weline\Framework\App\Env::get('wls.request_memo.stats_log', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Diagnostics / tests only: force the memo on or off at runtime.
     *
     * Production kill switch is the env flag (`wls.request_memo.enabled=false`);
     * this hook exists so the switch itself is testable without rewriting env.
     */
    public static function overrideSharedMemoEnabled(?bool $enabled): void
    {
        self::$sharedMemoEnabledOverride = $enabled;
        self::$sharedMemoFileFlagCache = [];
    }

    private static function sharedRequestId(): ?string
    {
        if (!self::sharedMemoEnabled()) {
            return null;
        }
        $requestId = self::getId();
        if (!\is_string($requestId) || $requestId === '') {
            return null;
        }

        return $requestId;
    }

    private static function sharedCount(string $requestId, string $counter): void
    {
        self::$sharedRequests[$requestId]['stats'][$counter] =
            (int)(self::$sharedRequests[$requestId]['stats'][$counter] ?? 0) + 1;
    }

    private static function sharedValueSize(mixed $value): int
    {
        if (\is_string($value)) {
            return \strlen($value);
        }
        try {
            return \strlen((string)\serialize($value));
        } catch (\Throwable) {
            // Non-serializable value (closure/resource): treat as oversized.
            return self::SHARED_MEMO_MAX_VALUE_BYTES + 1;
        }
    }

    private static function logSharedMemoStats(string $requestId): void
    {
        $stats = self::$sharedRequests[$requestId]['stats'] ?? [];
        if ($stats === []) {
            return;
        }
        try {
            if (!self::sharedMemoStatsLogEnabled()) {
                return;
            }
            $line = '[request-memo] ' . \json_encode($stats + [
                'bytes' => (int)(self::$sharedRequests[$requestId]['bytes'] ?? 0),
                'entries' => \count(self::$sharedRequests[$requestId]['values'] ?? []),
            ], JSON_UNESCAPED_SLASHES);
            if (\function_exists('w_log')) {
                \w_log($line);
            } else {
                \error_log($line);
            }
        } catch (\Throwable) {
            // Observability must never break request cleanup.
        }
    }

    /** Keep at most SHARED_MEMO_MAX_SCOPES request scopes (crash without cleanup). */
    private static function pruneSharedMemoScopes(string $currentRequestId): void
    {
        if (\count(self::$sharedRequests) <= self::SHARED_MEMO_MAX_SCOPES) {
            return;
        }
        foreach (\array_keys(self::$sharedRequests) as $requestId) {
            if ($requestId === $currentRequestId) {
                continue;
            }
            unset(self::$sharedRequests[$requestId]);
            if (\count(self::$sharedRequests) <= self::SHARED_MEMO_MAX_SCOPES) {
                return;
            }
        }
    }

    public static function has(string $key): bool
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return false;
        }

        $storage = (array)$context->get(self::STORAGE_PATH, []);
        return \array_key_exists($key, $storage);
    }

    public static function remove(string $key): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }

        $storage = (array)$context->get(self::STORAGE_PATH, []);
        unset($storage[$key]);
        $context->set(self::STORAGE_PATH, $storage);
    }

    public static function all(): array
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return [];
        }

        return (array)$context->get(self::STORAGE_PATH, []);
    }

    public static function onCleanup(callable $callback, ?string $name = null): void
    {
        $context = self::ensureContext();
        $callbacks = (array)$context->get(self::CLEANUP_PATH, []);
        if ($name !== null) {
            $callbacks[$name] = $callback;
        } else {
            $callbacks[] = $callback;
        }
        $context->set(self::CLEANUP_PATH, $callbacks);
        $context->set(self::INITIALIZED_PATH, true);
    }

    /**
     * Register a callback when FiberOutputBuffer::discardCapture() drops a capture frame.
     * Used so once-per-request asset flags can reset when HTML containing those assets is discarded.
     */
    public static function onCaptureDiscard(callable $callback, ?string $name = null): void
    {
        $context = self::ensureContext();
        $callbacks = (array)$context->get(self::CAPTURE_DISCARD_PATH, []);
        if ($name !== null) {
            $callbacks[$name] = $callback;
        } else {
            $callbacks[] = $callback;
        }
        $context->set(self::CAPTURE_DISCARD_PATH, $callbacks);
        $context->set(self::INITIALIZED_PATH, true);
    }

    public static function removeCaptureDiscard(string $name): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }
        $callbacks = (array)$context->get(self::CAPTURE_DISCARD_PATH, []);
        if (!\array_key_exists($name, $callbacks)) {
            return;
        }
        unset($callbacks[$name]);
        $context->set(self::CAPTURE_DISCARD_PATH, $callbacks);
    }

    /**
     * Run capture-discard listeners without clearing request storage (unlike cleanup()).
     */
    public static function notifyCaptureDiscarded(): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }

        $callbacks = (array)$context->get(self::CAPTURE_DISCARD_PATH, []);
        if ($callbacks === []) {
            return;
        }
        // Snapshot then clear so a callback that re-registers sees a clean slate.
        $context->set(self::CAPTURE_DISCARD_PATH, []);
        foreach ($callbacks as $callback) {
            if (!\is_callable($callback)) {
                continue;
            }
            try {
                $callback();
            } catch (\Throwable $e) {
                $message = '[RequestContext] Capture-discard callback error: ' . $e->getMessage();
                try {
                    if (\function_exists('w_log_error')) {
                        \w_log_error($message);
                    } else {
                        \error_log($message);
                    }
                } catch (\Throwable) {
                    // Logging must never mask discard recovery.
                }
            }
        }
    }

    public static function cleanup(): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }
        self::sharedClear();

        $failures = [];
        $callbacks = (array)$context->get(self::CLEANUP_PATH, []);
        foreach ($callbacks as $name => $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                $message = '[RequestContext] Cleanup callback error: ' . $e->getMessage();
                try {
                    if (\function_exists('w_log_error')) {
                        \w_log_error($message);
                    } else {
                        \error_log($message);
                    }
                } catch (\Throwable) {
                    // Logging must never mask the original cleanup failure.
                }
                RequestResetException::append(
                    $failures,
                    'cleanup_callback:' . (\is_string($name) ? $name : (string)$name),
                    $e,
                );
            }
        }

        try {
            $context->set(self::STORAGE_PATH, []);
            $context->set(self::CLEANUP_PATH, []);
            $context->set(self::CAPTURE_DISCARD_PATH, []);
            $context->set(self::REQUEST_ID_PATH, null);
            $context->set(self::CONNECTION_ID_PATH, null);
            $context->set(self::START_TIME_PATH, 0.0);
            $context->set(self::INITIALIZED_PATH, false);
            self::resetWelineVars();
        } catch (\Throwable $e) {
            RequestResetException::append($failures, 'context_projection_reset', $e);
        }

        if ($failures !== []) {
            throw new RequestResetException('request_context', $failures);
        }
    }

    public static function isInitialized(): bool
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return false;
        }

        return (bool)$context->get(self::INITIALIZED_PATH, false);
    }

    public static function getWelineArea(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return self::AREA_FRONTEND;
        }

        return (string)$context->get('route.area', self::AREA_FRONTEND);
    }

    public static function setWelineArea(string $area): void
    {
        $context = self::ensureContext();
        $context->set('route.area', $area);
        self::set('env.area', $area);
        self::publishServer('WELINE_AREA', $area);
    }

    public static function getWelineAreaRoute(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.area_route', '');
    }

    public static function setWelineAreaRoute(string $route): void
    {
        $context = self::ensureContext();
        $context->set('route.area_route', $route);
        self::set('env.area_route', $route);
        self::publishServer('WELINE_AREA_ROUTE', $route);
    }

    public static function getWelineWebsiteId(): int
    {
        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->websiteId ?? 0;
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return 0;
        }

        return (int)$context->get('route.website_id', 0);
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineWebsiteId(int $websiteId): void
    {
        if (!self::allowFrozenScopeFieldWrite('website_id', $websiteId)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.website_id', $websiteId);
        self::set('env.website_id', (string)$websiteId);
        self::publishServer('WELINE_WEBSITE_ID', (string)$websiteId);
    }

    public static function getWelineStoreId(): int
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return 0;
        }

        if (self::scopeIdentity() instanceof ScopeIdentity) {
            return (int)$context->get(
                self::SCOPE_STORE_ID_PATH,
                $context->get('route.store_id', 0),
            );
        }

        return (int)$context->get('route.store_id', 0);
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineStoreId(int $storeId): void
    {
        if (!self::allowFrozenScopeIdWrite('store_id', $storeId)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.store_id', $storeId);
        self::set('env.store_id', (string)$storeId);
        self::publishServer('WELINE_STORE_ID', (string)$storeId);
    }

    public static function getWelineStoreCode(): string
    {
        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->storeCode ?? '';
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.store_code', '');
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineStoreCode(string $storeCode): void
    {
        if (!self::allowFrozenScopeFieldWrite('store_code', $storeCode)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.store_code', $storeCode);
        self::set('env.store_code', $storeCode);
        self::publishServer('WELINE_STORE_CODE', $storeCode);
    }

    public static function getWelineStoreMode(): string
    {
        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->storeMode ?? '';
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.store_mode', '');
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineStoreMode(string $storeMode): void
    {
        if (!self::allowFrozenScopeFieldWrite('store_mode', $storeMode)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.store_mode', $storeMode);
        self::set('env.store_mode', $storeMode);
        self::publishServer('WELINE_STORE_MODE', $storeMode);
    }

    public static function getWelineChannelId(): int
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return 0;
        }

        if (self::scopeIdentity() instanceof ScopeIdentity) {
            return (int)$context->get(
                self::SCOPE_CHANNEL_ID_PATH,
                $context->get('route.channel_id', 0),
            );
        }

        return (int)$context->get('route.channel_id', 0);
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineChannelId(int $channelId): void
    {
        if (!self::allowFrozenScopeIdWrite('channel_id', $channelId)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.channel_id', $channelId);
        self::set('env.channel_id', (string)$channelId);
        self::publishServer('WELINE_CHANNEL_ID', (string)$channelId);
    }

    public static function getWelineChannelCode(): string
    {
        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->channelCode ?? '';
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.channel_code', '');
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineChannelCode(string $channelCode): void
    {
        if (!self::allowFrozenScopeFieldWrite('channel_code', $channelCode)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.channel_code', $channelCode);
        self::set('env.channel_code', $channelCode);
        self::publishServer('WELINE_CHANNEL_CODE', $channelCode);
    }

    public static function installScopeIdentity(ScopeIdentity $identity): void
    {
        $context = self::ensureContext();
        $existing = self::scopeIdentity();
        if ($existing !== null && !$existing->equals($identity)) {
            throw new \LogicException(__('当前请求的 ScopeIdentity 已冻结，禁止二次改写'));
        }
        if ($existing !== null) {
            return;
        }

        $storeId = self::getWelineStoreId();
        $channelId = self::getWelineChannelId();

        // Clear every mutable compatibility projection before publishing the
        // immutable identity. Omitted segments must not inherit stale values.
        self::setWelineWebsiteId(0);
        self::setWelineWebsiteCode('');
        self::setWelineStoreId(0);
        self::setWelineStoreCode('');
        self::setWelineStoreMode('');
        self::setWelineChannelId(0);
        self::setWelineChannelCode('');

        if (!$identity->isGlobal()) {
            self::setWelineWebsiteId((int)$identity->websiteId);
            self::setWelineWebsiteCode((string)$identity->websiteCode);
            if ($identity->scopeKind === ScopeIdentity::KIND_STORE
                || $identity->scopeKind === ScopeIdentity::KIND_CHANNEL) {
                self::setWelineStoreId($storeId);
                self::setWelineStoreCode((string)$identity->storeCode);
                self::setWelineStoreMode((string)$identity->storeMode);
            }
            if ($identity->scopeKind === ScopeIdentity::KIND_CHANNEL) {
                self::setWelineChannelId($channelId);
                self::setWelineChannelCode((string)$identity->channelCode);
            }
        }

        $legacyScope = $identity->toLegacyScopeString();
        self::set(ScopeContext::KEY, $legacyScope);
        self::set(ScopeContext::LEGACY_KEY, $legacyScope);
        $context->set(self::SCOPE_STORE_ID_PATH, self::getWelineStoreId());
        $context->set(self::SCOPE_CHANNEL_ID_PATH, self::getWelineChannelId());
        $context->set(self::SCOPE_IDENTITY_PATH, $identity);
    }

    /**
     * Temporary Website + frontend-area pin for offline Template/Taglib compile
     * (e.g. Theme Formal locale → com_* bake of literal @url).
     *
     * Unfreezes any prior ScopeIdentity for the duration, installs $identity,
     * pins website_url + frontend area, then restores previous projections.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function runWithCompileTimeWebsitePin(
        ScopeIdentity $identity,
        string $websiteUrl,
        callable $fn,
    ): mixed {
        $context = self::ensureContext();
        $previousIdentity = self::scopeIdentity();
        $previousWebsiteUrl = self::getWelineWebsiteUrl();
        $previousArea = self::getWelineArea();
        $previousStoreId = self::getWelineStoreId();
        $previousChannelId = self::getWelineChannelId();
        $previousUserLang = self::getWelineUserLang();
        $previousUserCurrency = self::getWelineUserCurrency();

        $context->set(self::SCOPE_IDENTITY_PATH, null);
        $context->set(self::SCOPE_STORE_ID_PATH, null);
        $context->set(self::SCOPE_CHANNEL_ID_PATH, null);
        $context->set(self::STOREFRONT_ROUTE_PATH, null);
        $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, null);

        try {
            self::installScopeIdentity($identity);
            self::setWelineWebsiteUrl($websiteUrl);
            self::setWelineArea(self::AREA_FRONTEND);

            return $fn();
        } finally {
            $context->set(self::SCOPE_IDENTITY_PATH, null);
            $context->set(self::SCOPE_STORE_ID_PATH, null);
            $context->set(self::SCOPE_CHANNEL_ID_PATH, null);
            $context->set(self::STOREFRONT_ROUTE_PATH, null);
            $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, null);
            if ($previousIdentity instanceof ScopeIdentity) {
                if ($previousStoreId > 0) {
                    self::setWelineStoreId($previousStoreId);
                }
                if ($previousChannelId > 0) {
                    self::setWelineChannelId($previousChannelId);
                }
                self::installScopeIdentity($previousIdentity);
            }
            self::setWelineWebsiteUrl($previousWebsiteUrl);
            self::setWelineArea($previousArea);
            // Compile pins may switch locale/currency per unit; the projections
            // must not leak back into the surrounding request (bg chrome bug).
            self::setWelineUserLang($previousUserLang);
            self::setWelineUserCurrency($previousUserCurrency);
        }
    }

    /**
     * Replace the navigation-derived Store/Channel only after QueryBin has
     * installed the matching server-constructed Worker execution context.
     *
     * The public API endpoint has no storefront Store path, so its initial
     * navigation Scope can only identify the Host's default Store. A current,
     * authoritative Worker binding may refine that Scope within the same
     * Website after token and Catalog revalidation. Cross-Website replacement,
     * non-REST use, or a binding that differs from the execution context is
     * always rejected.
     */
    public static function replaceScopeIdentityForTrustedWorker(
        FrontendWorkerScopeBinding $binding,
        int $storeId,
        int $channelId,
    ): void {
        $context = self::ensureContext();
        $existing = self::scopeIdentity();
        $replacement = $binding->scope;
        $executionContext = self::get(FrontendWorkerExecutionContext::REQUEST_CONTEXT_KEY);
        if (!$existing instanceof ScopeIdentity
            || $existing->scopeKind !== ScopeIdentity::KIND_CHANNEL
            || $replacement->scopeKind !== ScopeIdentity::KIND_CHANNEL
            || self::getWelineArea() !== self::AREA_REST_FRONTEND
            || !$executionContext instanceof FrontendWorkerExecutionContext
            || $executionContext->area !== FrontendWorkerExecutionContext::AREA_FRONTEND
            || !$executionContext->scopeBinding instanceof FrontendWorkerScopeBinding
            || !\hash_equals($executionContext->scopeBinding->digest(), $binding->digest())
            || $existing->websiteId !== $replacement->websiteId
            || !\hash_equals((string)$existing->websiteCode, (string)$replacement->websiteCode)
            // Store::ID_DEFAULT / SalesChannel::ID_DEFAULT are 0 on the system
            // default Website — reject only negative ids, never the lawful zero.
            || $storeId < 0
            || $channelId < 0) {
            throw new \LogicException('Trusted Worker Scope replacement precondition failed.');
        }
        if ($existing->equals($replacement)) {
            return;
        }

        // Temporarily unfreeze only the Scope projections. Request authority,
        // method, URI, locale/currency and every unrelated request value stay
        // intact. installScopeIdentity() then republishes one complete identity.
        $context->set(self::SCOPE_IDENTITY_PATH, null);
        $context->set(self::SCOPE_STORE_ID_PATH, null);
        $context->set(self::SCOPE_CHANNEL_ID_PATH, null);
        $context->set(self::STOREFRONT_ROUTE_PATH, null);
        $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, null);
        self::setWelineStoreId($storeId);
        self::setWelineChannelId($channelId);
        self::installScopeIdentity($replacement);
    }

    /**
     * Replace the navigation-derived Store only for a server-authorized frontend
     * preview. The caller must first validate its opaque preview credential and
     * rebuild the replacement from the authoritative Store catalog.
     *
     * CMS/Theme previews may switch between Stores that share a host and
     * therefore cannot rely on navigation alone. Keep this exception narrower
     * than a general scope setter: frontend only, Store identity only, and never
     * across Websites.
     */
    public static function replaceScopeIdentityForAuthorizedPreview(
        ScopeIdentity $replacement,
        int $storeId,
    ): void {
        $context = self::ensureContext();
        $existing = self::scopeIdentity();
        if (!$existing instanceof ScopeIdentity
            || $existing->isGlobal()
            || $replacement->scopeKind !== ScopeIdentity::KIND_STORE
            || self::getWelineArea() !== self::AREA_FRONTEND
            || $existing->websiteId !== $replacement->websiteId
            || !\hash_equals((string)$existing->websiteCode, (string)$replacement->websiteCode)
            // Store::ID_DEFAULT is 0 — lawful on the system default Website.
            || $storeId < 0
        ) {
            throw new \LogicException('Authorized preview Scope replacement precondition failed.');
        }
        if ($existing->equals($replacement)) {
            if (self::getWelineStoreId() !== $storeId) {
                throw new \LogicException('Authorized preview Store identity is inconsistent.');
            }
            return;
        }

        $context->set(self::SCOPE_IDENTITY_PATH, null);
        $context->set(self::SCOPE_STORE_ID_PATH, null);
        $context->set(self::SCOPE_CHANNEL_ID_PATH, null);
        $context->set(self::STOREFRONT_ROUTE_PATH, null);
        $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, null);
        self::setWelineStoreId($storeId);
        self::installScopeIdentity($replacement);
    }

    public static function scopeIdentity(): ?ScopeIdentity
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }
        $identity = $context->get(self::SCOPE_IDENTITY_PATH, null);
        if ($identity instanceof ScopeIdentity) {
            return $identity;
        }
        if (is_array($identity)) {
            $identity = ScopeIdentity::fromArray($identity);
            $context->set(self::SCOPE_IDENTITY_PATH, $identity);
            return $identity;
        }
        return null;
    }

    public static function getWelineWebsiteCode(): string
    {
        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->websiteCode ?? '';
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.website_code', '');
    }

    /** @deprecated Install a ScopeIdentity after pre-freeze request assembly. */
    public static function setWelineWebsiteCode(string $code): void
    {
        if (!self::allowFrozenScopeFieldWrite('website_code', $code)) {
            return;
        }
        $context = self::ensureContext();
        $context->set('route.website_code', $code);
        self::set('env.website_code', $code);
        self::publishServer('WELINE_WEBSITE_CODE', $code);
    }

    public static function getWelineWebsiteUrl(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }

        return (string)$context->get('route.website_url', '');
    }

    public static function setWelineWebsiteUrl(string $url): void
    {
        $context = self::ensureContext();
        $context->set('route.website_url', $url);
        self::set('env.website_url', $url);
        self::publishServer('WELINE_WEBSITE_URL', $url);
    }

    public static function getWelineUserLang(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return 'zh_Hans_CN';
        }

        return (string)$context->get('route.language', 'zh_Hans_CN');
    }

    public static function setWelineUserLang(string $lang): void
    {
        $context = self::ensureContext();
        $context->set('route.language', $lang);
        self::set('env.user.lang', $lang);
        self::publishServer('WELINE_USER_LANG', $lang);
        \Weline\Framework\App\State::resetLangLocalCache();
    }

    public static function getWelineUserCurrency(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return 'CNY';
        }

        return (string)$context->get('route.currency', 'CNY');
    }

    public static function setWelineUserCurrency(string $currency): void
    {
        $context = self::ensureContext();
        $context->set('route.currency', $currency);
        self::set('env.user.currency', $currency);
        self::publishServer('WELINE_USER_CURRENCY', $currency);
        \Weline\Framework\App\State::resetLangLocalCache();
    }

    public static function getWelineTimezone(): string
    {
        $context = Context::getCurrent();
        $timezone = $context === null
            ? ''
            : \trim((string)$context->get(
                self::SCOPE_TIMEZONE_PATH,
                $context->get('route.timezone', ''),
            ));

        return $timezone !== '' ? $timezone : \date_default_timezone_get();
    }

    public static function setWelineTimezone(string $timezone): void
    {
        $timezone = \trim($timezone);
        if ($timezone === '') {
            throw new \InvalidArgumentException('Request timezone cannot be empty.');
        }
        try {
            new \DateTimeZone($timezone);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('Request timezone is invalid.', 0, $exception);
        }

        $context = self::ensureContext();
        $existing = \trim((string)$context->get(
            self::SCOPE_TIMEZONE_PATH,
            $context->get('route.timezone', ''),
        ));
        if ($existing !== '') {
            if (\hash_equals($existing, $timezone)) {
                return;
            }
            if (self::scopeIdentity() instanceof ScopeIdentity) {
                throw new \LogicException('The frozen request timezone cannot be changed.');
            }
        }

        $context->set(self::SCOPE_TIMEZONE_PATH, $timezone);
        $context->set('route.timezone', $timezone);
    }

    /**
     * Stable response-safe metadata for the currently frozen Storefront Scope.
     *
     * Tokens, signatures, opaque bootstrap ids, fingerprints and secrets are
     * intentionally absent. A null result means no Storefront Scope was frozen.
     *
     * @return array{scope_kind:string,website_id:int,website_code:string,store_id:int,store_code:string,store_mode:string,channel_id:int,channel_code:string,locale:string,currency:string,timezone:string,context_version:string}|null
     */
    public static function scopeMetadata(): ?array
    {
        $identity = self::scopeIdentity();
        if (!$identity instanceof ScopeIdentity || $identity->scopeKind !== ScopeIdentity::KIND_CHANNEL) {
            return null;
        }

        return [
            'scope_kind' => $identity->scopeKind,
            'website_id' => (int)$identity->websiteId,
            'website_code' => (string)$identity->websiteCode,
            'store_id' => self::getWelineStoreId(),
            'store_code' => (string)$identity->storeCode,
            'store_mode' => (string)$identity->storeMode,
            'channel_id' => self::getWelineChannelId(),
            'channel_code' => (string)$identity->channelCode,
            'locale' => self::getWelineUserLang(),
            'currency' => self::getWelineUserCurrency(),
            'timezone' => self::getWelineTimezone(),
            'context_version' => $identity->contextVersion,
        ];
    }

    public static function setStorefrontRoutePath(string $routePath): void
    {
        $identity = self::scopeIdentity();
        if (!$identity instanceof ScopeIdentity || $identity->scopeKind !== ScopeIdentity::KIND_CHANNEL) {
            throw new \LogicException('A complete ScopeIdentity must be installed before publishing its route path.');
        }

        $navigation = new StorefrontNavigationScope($identity, $routePath);
        $context = self::ensureContext();
        $existing = $context->get(
            self::STOREFRONT_ROUTE_PATH,
            $context->get(self::LEGACY_STOREFRONT_ROUTE_PATH, null),
        );
        if (\is_string($existing) && $existing !== '') {
            if (\hash_equals($existing, $navigation->routePath)) {
                return;
            }
            throw new \LogicException('The frozen Storefront route path cannot be changed.');
        }

        $context->set(self::STOREFRONT_ROUTE_PATH, $navigation->routePath);
        $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, $navigation->routePath);
    }

    public static function getStorefrontRoutePath(): ?string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }

        $routePath = $context->get(
            self::STOREFRONT_ROUTE_PATH,
            $context->get(self::LEGACY_STOREFRONT_ROUTE_PATH, null),
        );
        return \is_string($routePath) && $routePath !== '' ? $routePath : null;
    }

    public static function isBackendArea(): bool
    {
        $area = self::getWelineArea();
        return $area === self::AREA_BACKEND || $area === self::AREA_REST_BACKEND;
    }

    private static function publishServer(string $key, mixed $value): void
    {
        \Weline\Framework\Env\WelineEnv::setServer($key, $value, 'RequestContext');
        self::mirrorProcessServer($key, $value);
    }

    private static function forgetServer(string $key): void
    {
        \Weline\Framework\Env\WelineEnv::removeServer($key);
        self::unmirrorProcessServer($key);
    }

    private static function mirrorProcessServer(string $key, mixed $value): void
    {
        if (!Runtime::isPersistent()) {
            $_SERVER[$key] = $value;
        }
    }

    private static function unmirrorProcessServer(string $key): void
    {
        if (!Runtime::isPersistent()) {
            unset($_SERVER[$key]);
        }
    }

    public static function syncFromServer(): void
    {
        $context = self::ensureContext(true);
        $server = \is_array($_SERVER ?? null) ? $_SERVER : [];
        self::syncSnapshot($context, $server, false);
    }

    public static function syncFromContext(?Context $context = null): void
    {
        $context ??= self::ensureContext(true);
        $server = (array)$context->get('input.server', []);
        if ($server === []) {
            $server = \is_array($_SERVER ?? null) ? $_SERVER : [];
        }

        self::syncSnapshot($context, $server, true);
    }

    public static function resetWelineVars(): void
    {
        $context = Context::getCurrent();
        if ($context !== null) {
            $context->set('input.query', []);
            $context->set('input.post', []);
            $context->set('input.cookie', []);
            $context->set('input.files', []);
            $context->set('input.headers', []);
            $context->set('input.server', []);
            $context->set('input.uri', '/');
            $context->set('input.origin_request_uri', '/');
            $context->set('input.full_request_uri', '');
            $context->set('input.method', 'GET');
            $context->set('input.scheme', 'http');
            $context->set('input.host', '');
            $context->set('input.ip', '');
            $context->set('route.area', self::AREA_FRONTEND);
            $context->set('route.area_route', '');
            $context->set('route.website_id', 0);
            $context->set('route.website_code', '');
            $context->set('route.website_url', '');
            $context->set('route.store_id', 0);
            $context->set('route.store_code', '');
            $context->set('route.store_mode', '');
            $context->set('route.channel_id', 0);
            $context->set('route.channel_code', '');
            $context->set(self::SCOPE_IDENTITY_PATH, null);
            $context->set(self::SCOPE_STORE_ID_PATH, null);
            $context->set(self::SCOPE_CHANNEL_ID_PATH, null);
            $context->set(\Weline\Framework\Runtime\ScopeContext::KEY, '');
            $context->set(\Weline\Framework\Runtime\ScopeContext::LEGACY_KEY, '');
            self::remove(\Weline\Framework\Runtime\ScopeContext::KEY);
            self::remove(\Weline\Framework\Runtime\ScopeContext::LEGACY_KEY);
            $context->set('route.language', 'zh_Hans_CN');
            $context->set('route.currency', 'CNY');
            $context->set('route.timezone', '');
            $context->set(self::SCOPE_TIMEZONE_PATH, null);
            $context->set(self::STOREFRONT_ROUTE_PATH, null);
            $context->set(self::LEGACY_STOREFRONT_ROUTE_PATH, null);
            $context->set('route.is_backend', false);
            $context->set('route.is_static', false);
            $context->set('route.is_media', false);
            $context->set('route.url_parsed', false);
            $context->set('runtime.connection_id', '');
            $context->set('runtime.chain_id', '');
        }

        // Context 字段已在上面清空。这里只镜像 FPM 的进程表，禁止再走 setServer：
        // setServer 会 RequestContext::set() 并把 initialized 重新写成 true。
        self::mirrorProcessServer('WELINE_AREA', self::AREA_FRONTEND);
        self::mirrorProcessServer('WELINE_AREA_ROUTE', '');
        self::mirrorProcessServer('WELINE_IS_BACKEND', false);
        foreach ([
            'WELINE_WEBSITE_ID',
            'WELINE_WEBSITE_CODE',
            'WELINE_WEBSITE_URL',
            'WELINE_STORE_ID',
            'WELINE_STORE_CODE',
            'WELINE_STORE_MODE',
            'WELINE_CHANNEL_ID',
            'WELINE_CHANNEL_CODE',
            'WELINE_USER_LANG',
            'WELINE_USER_CURRENCY',
            'WELINE_CONNECTION_ID',
        ] as $serverKey) {
            self::unmirrorProcessServer($serverKey);
        }
        \Weline\Framework\App\State::resetLangLocalCache();
    }

    /**
     * @deprecated Passing a value is deprecated; install ScopeIdentity instead.
     *             Read access remains a canonical compatibility facade.
     */
    public static function websiteId(?int $websiteId = null): ?int
    {
        if ($websiteId !== null) {
            self::setWelineWebsiteId($websiteId);
        }

        $identity = self::scopeIdentity();
        if ($identity instanceof ScopeIdentity) {
            return $identity->websiteId;
        }

        // website_id=0 是合法系统默认站，不得转成 null；仅在无请求上下文时返回 null
        $context = Context::getCurrent();
        if ($context === null) {
            return null;
        }

        return (int)$context->get('route.website_id', 0);
    }

    public static function locale(?string $locale = null): ?string
    {
        if ($locale !== null) {
            self::setWelineUserLang($locale);
        }

        return self::getWelineUserLang();
    }

    public static function currency(?string $currency = null): ?string
    {
        if ($currency !== null) {
            self::setWelineUserCurrency($currency);
        }

        return self::getWelineUserCurrency();
    }

    public static function area(?string $area = null): ?string
    {
        if ($area !== null) {
            self::setWelineArea($area);
        }

        return self::getWelineArea();
    }

    /**
     * A legacy scope setter may populate request assembly state before freeze.
     * After freeze, an equal call is an idempotent no-op and any conflict is
     * rejected so mutable compatibility projections cannot become a second
     * source of truth.
     */
    private static function allowFrozenScopeFieldWrite(string $field, int|string $candidate): bool
    {
        $identity = self::scopeIdentity();
        if (!$identity instanceof ScopeIdentity) {
            return true;
        }

        $canonical = match ($field) {
            'website_id' => $identity->websiteId,
            'website_code' => $identity->websiteCode ?? '',
            'store_code' => $identity->storeCode ?? '',
            'store_mode' => $identity->storeMode ?? '',
            'channel_code' => $identity->channelCode ?? '',
            default => throw new \LogicException('Unknown frozen ScopeIdentity field: ' . $field),
        };
        if ($candidate === $canonical) {
            return false;
        }

        throw new \LogicException(__('当前请求的 ScopeIdentity 已冻结，禁止二次改写'));
    }

    private static function allowFrozenScopeIdWrite(string $field, int $candidate): bool
    {
        $identity = self::scopeIdentity();
        if (!$identity instanceof ScopeIdentity) {
            return true;
        }

        $context = self::ensureContext();
        $canonical = match ($field) {
            'store_id' => (int)$context->get(
                self::SCOPE_STORE_ID_PATH,
                $context->get('route.store_id', 0),
            ),
            'channel_id' => (int)$context->get(
                self::SCOPE_CHANNEL_ID_PATH,
                $context->get('route.channel_id', 0),
            ),
            default => throw new \LogicException('Unknown frozen ScopeIdentity id field: ' . $field),
        };
        if ($candidate === $canonical) {
            return false;
        }

        throw new \LogicException(__('当前请求的 ScopeIdentity 已冻结，禁止二次改写'));
    }

    private static function ensureContext(bool $hydrateFromGlobals = false): Context
    {
        $context = Context::getCurrent();
        if ($context !== null) {
            return $context;
        }

        $context = $hydrateFromGlobals ? Context::fromGlobals() : new Context();
        Context::enter($context);
        return $context;
    }

    private static function generateRequestId(): string
    {
        if (\function_exists('hrtime')) {
            return \bin2hex(\random_bytes(8)) . '-' . \hrtime(true);
        }

        return \bin2hex(\random_bytes(8)) . '-' . (int)(\microtime(true) * 1000000);
    }

    private static function syncSnapshot(Context $context, array $server, bool $preferContext): void
    {
        $routeArea = (string)$context->get('route.area', self::AREA_FRONTEND);
        $area = (string)(
            $preferContext
                ? ($routeArea ?: ($server['WELINE_AREA'] ?? self::AREA_FRONTEND))
                : (($server['WELINE_AREA'] ?? $routeArea) ?: self::AREA_FRONTEND)
        );
        if ($area === '') {
            $area = self::AREA_FRONTEND;
        }

        $areaRoute = (string)(
            $preferContext
                ? ($context->get('route.area_route', '') ?: ($server['WELINE_AREA_ROUTE'] ?? ''))
                : ($server['WELINE_AREA_ROUTE'] ?? $context->get('route.area_route', ''))
        );
        $websiteId = (int)(
            $preferContext
                ? ($context->get('route.website_id', $server['WELINE_WEBSITE_ID'] ?? 0) ?: 0)
                : (($server['WELINE_WEBSITE_ID'] ?? $context->get('route.website_id', 0)) ?: 0)
        );
        $websiteCode = (string)(
            $preferContext
                ? ($context->get('route.website_code', '') ?: ($server['WELINE_WEBSITE_CODE'] ?? ''))
                : ($server['WELINE_WEBSITE_CODE'] ?? $context->get('route.website_code', ''))
        );
        $websiteUrl = (string)(
            $preferContext
                ? ($context->get('route.website_url', '') ?: ($server['WELINE_WEBSITE_URL'] ?? ''))
                : ($server['WELINE_WEBSITE_URL'] ?? $context->get('route.website_url', ''))
        );
        $storeId = (int)self::snapshotRouteValue(
            $context,
            $server,
            'route.store_id',
            'WELINE_STORE_ID',
            0,
            $preferContext,
        );
        $storeCode = (string)self::snapshotRouteValue(
            $context,
            $server,
            'route.store_code',
            'WELINE_STORE_CODE',
            '',
            $preferContext,
        );
        $storeMode = (string)self::snapshotRouteValue(
            $context,
            $server,
            'route.store_mode',
            'WELINE_STORE_MODE',
            '',
            $preferContext,
        );
        $channelId = (int)self::snapshotRouteValue(
            $context,
            $server,
            'route.channel_id',
            'WELINE_CHANNEL_ID',
            0,
            $preferContext,
        );
        $channelCode = (string)self::snapshotRouteValue(
            $context,
            $server,
            'route.channel_code',
            'WELINE_CHANNEL_CODE',
            '',
            $preferContext,
        );
        $userLang = (string)(
            $preferContext
                ? ($context->get('route.language', 'zh_Hans_CN') ?: ($server['WELINE_USER_LANG'] ?? 'zh_Hans_CN'))
                : (($server['WELINE_USER_LANG'] ?? $context->get('route.language', 'zh_Hans_CN')) ?: 'zh_Hans_CN')
        );
        $userCurrency = (string)(
            $preferContext
                ? ($context->get('route.currency', 'CNY') ?: ($server['WELINE_USER_CURRENCY'] ?? 'CNY'))
                : (($server['WELINE_USER_CURRENCY'] ?? $context->get('route.currency', 'CNY')) ?: 'CNY')
        );
        $isBackend = \array_key_exists('WELINE_IS_BACKEND', $server)
            ? (bool)$server['WELINE_IS_BACKEND']
            : (bool)$context->get('route.is_backend', \in_array($area, [self::AREA_BACKEND, self::AREA_REST_BACKEND], true));
        if ($preferContext && $context->has('route.is_backend')) {
            $isBackend = (bool)$context->get('route.is_backend', $isBackend);
        }
        $isStatic = \array_key_exists('WELINE_IS_STATIC_FILE', $server)
            ? (bool)$server['WELINE_IS_STATIC_FILE']
            : (bool)$context->get('route.is_static', false);
        if ($preferContext && $context->has('route.is_static')) {
            $isStatic = (bool)$context->get('route.is_static', $isStatic);
        }
        $isMedia = \array_key_exists('WELINE_IS_MEDIA', $server)
            ? (bool)$server['WELINE_IS_MEDIA']
            : (bool)$context->get('route.is_media', false);
        if ($preferContext && $context->has('route.is_media')) {
            $isMedia = (bool)$context->get('route.is_media', $isMedia);
        }
        $urlParsed = \array_key_exists('WELINE_URL_PARSED', $server)
            ? (bool)$server['WELINE_URL_PARSED']
            : (bool)$context->get('route.url_parsed', false);
        if ($preferContext && $context->has('route.url_parsed')) {
            $urlParsed = (bool)$context->get('route.url_parsed', $urlParsed);
        }

        // preferContext=true 时不能优先用 input.uri：WLS 下 Url::parser 已把剥前缀后的路径写进
        // input.server.REQUEST_URI，但 input.uri 可能仍是入口阶段（如 WlsRuntime）写入的旧值，
        // 若此处优先 input.uri，会把错误 URI 写回 $_SERVER，导致 FPM 正常、WLS 路由 404。
        $uri = (string)(
            $preferContext
                ? (($server['REQUEST_URI'] ?? '') !== ''
                    ? (string)$server['REQUEST_URI']
                    : ($context->get('input.uri', '/') ?: '/'))
                : (($server['REQUEST_URI'] ?? $context->get('input.uri', '/')) ?: '/')
        );
        if ($uri === '') {
            $uri = '/';
        }
        $method = (string)(
            $preferContext
                ? ($context->get('input.method', 'GET') ?: ($server['REQUEST_METHOD'] ?? 'GET'))
                : (($server['REQUEST_METHOD'] ?? $context->get('input.method', 'GET')) ?: 'GET')
        );
        $scheme = (string)(
            $preferContext
                ? ($context->get('input.scheme', 'http') ?: ($server['REQUEST_SCHEME'] ?? 'http'))
                : (($server['REQUEST_SCHEME'] ?? $context->get('input.scheme', 'http')) ?: 'http')
        );
        $host = (string)(
            $preferContext
                ? ($context->get('input.host', '') ?: ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? ''))
                : (($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? $context->get('input.host', '')) ?: '')
        );
        $ip = (string)(
            $preferContext
                ? ($context->get('input.ip', '') ?: ($server['REMOTE_ADDR'] ?? ''))
                : (($server['REMOTE_ADDR'] ?? $context->get('input.ip', '')) ?: '')
        );
        $originRequestUri = (string)(
            $preferContext
                ? ($context->get('input.origin_request_uri', $uri) ?: ($server['WELINE_ORIGIN_REQUEST_URI'] ?? $uri))
                : (($server['WELINE_ORIGIN_REQUEST_URI'] ?? $context->get('input.origin_request_uri', $uri)) ?: $uri)
        );
        $fullRequestUri = (string)(
            $preferContext
                ? ($context->get('input.full_request_uri', '') ?: ($server['WELINE_FULL_REQUEST_URI'] ?? ''))
                : (($server['WELINE_FULL_REQUEST_URI'] ?? $context->get('input.full_request_uri', '')) ?: '')
        );
        $connectionId = self::isWlsRequestContext($context)
            ? self::resolveConnectionId($context, $server)
            : self::normalizeScopeId($context->get(self::CONNECTION_ID_PATH, null));
        if ($connectionId === null && !self::isWlsRequestContext($context)) {
            $connectionId = self::normalizeScopeId($context->get(self::REQUEST_ID_PATH, null));
        }

        $server['REQUEST_URI'] = $uri;
        $server['REQUEST_METHOD'] = $method;
        $server['REQUEST_SCHEME'] = $scheme;
        $server['WELINE_ORIGIN_REQUEST_URI'] = $originRequestUri;
        $server['WELINE_FULL_REQUEST_URI'] = $fullRequestUri;
        $server['WELINE_AREA'] = $area;
        $server['WELINE_AREA_ROUTE'] = $areaRoute;
        $server['WELINE_WEBSITE_ID'] = (string)$websiteId;
        $server['WELINE_WEBSITE_CODE'] = $websiteCode;
        $server['WELINE_WEBSITE_URL'] = $websiteUrl;
        $server['WELINE_STORE_ID'] = (string)$storeId;
        $server['WELINE_STORE_CODE'] = $storeCode;
        $server['WELINE_STORE_MODE'] = $storeMode;
        $server['WELINE_CHANNEL_ID'] = (string)$channelId;
        $server['WELINE_CHANNEL_CODE'] = $channelCode;
        $server['WELINE_USER_LANG'] = $userLang;
        $server['WELINE_USER_CURRENCY'] = $userCurrency;
        $server['WELINE_IS_BACKEND'] = $isBackend;
        $server['WELINE_IS_STATIC_FILE'] = $isStatic;
        $server['WELINE_IS_MEDIA'] = $isMedia;
        $server['WELINE_URL_PARSED'] = $urlParsed;
        if ($connectionId !== null) {
            $server['WELINE_CONNECTION_ID'] = $connectionId;
        } else {
            unset($server['WELINE_CONNECTION_ID']);
        }
        if ($host !== '') {
            $server['HTTP_HOST'] = $host;
        }
        if ($ip !== '') {
            $server['REMOTE_ADDR'] = $ip;
        }

        $context->set('input.server', $server);
        $context->set('input.uri', $uri);
        $context->set('input.origin_request_uri', $originRequestUri);
        $context->set('input.full_request_uri', $fullRequestUri);
        $context->set('input.method', $method);
        $context->set('input.scheme', $scheme);
        $context->set('input.host', $host);
        $context->set('input.ip', $ip);
        $context->set('route.area', $area);
        $context->set('route.area_route', $areaRoute);
        $context->set('route.path', (string)(\parse_url($uri, \PHP_URL_PATH) ?: '/'));
        $context->set('route.website_id', $websiteId);
        $context->set('route.website_code', $websiteCode);
        $context->set('route.website_url', $websiteUrl);
        $context->set('route.store_id', $storeId);
        $context->set('route.store_code', $storeCode);
        $context->set('route.store_mode', $storeMode);
        $context->set('route.channel_id', $channelId);
        $context->set('route.channel_code', $channelCode);
        // 语/币被重密封时必须走失效通道：同 Fiber 内 WelineEnv::getLang()/getLangLocal()
        // 的上下文 memo 挂在 State::resetLangLocalCache() 信号上。此处若裸写，渲染中途
        // 重同步（如 WLS 解析完成后 applyParsedUrl）会让先钉住的 memo 与 route.language
        // 分叉，Url::getPrefix() 等读点相互矛盾——生产事故实证（locale 篡位）。
        $prevLang = (string)$context->get('route.language', '');
        $prevCurrency = (string)$context->get('route.currency', '');
        $context->set('route.language', $userLang);
        $context->set('route.currency', $userCurrency);
        if (($prevLang !== '' && $prevLang !== $userLang) || ($prevCurrency !== '' && $prevCurrency !== $userCurrency)) {
            \Weline\Framework\App\State::resetLangLocalCache();
        }
        $context->set('route.is_backend', $isBackend);
        $context->set('route.is_static', $isStatic);
        $context->set('route.is_media', $isMedia);
        $context->set('route.url_parsed', $urlParsed);
        $context->set(self::CONNECTION_ID_PATH, $connectionId);
        $context->set('runtime.connection_id', $connectionId ?? '');
        $context->set('runtime.chain_id', self::buildChainId($context, $connectionId));

        if (!Runtime::isPersistent()) {
            $_SERVER = \array_replace(\is_array($_SERVER ?? null) ? $_SERVER : [], $server);
        }

        self::set('env.area', $area);
        self::set('env.area_route', $areaRoute);
        self::set('env.website_id', (string)$websiteId);
        self::set('env.website_code', $websiteCode);
        self::set('env.website_url', $websiteUrl);
        self::set('env.store_id', (string)$storeId);
        self::set('env.store_code', $storeCode);
        self::set('env.store_mode', $storeMode);
        self::set('env.channel_id', (string)$channelId);
        self::set('env.channel_code', $channelCode);
        self::set('env.user.lang', $userLang);
        self::set('env.user.currency', $userCurrency);
    }

    private static function snapshotRouteValue(
        Context $context,
        array $server,
        string $contextKey,
        string $serverKey,
        mixed $default,
        bool $preferContext,
    ): mixed {
        if ($preferContext) {
            if ($context->has($contextKey)) {
                return $context->get($contextKey, $default);
            }
            return array_key_exists($serverKey, $server) ? $server[$serverKey] : $default;
        }
        if (array_key_exists($serverKey, $server)) {
            return $server[$serverKey];
        }
        return $context->has($contextKey) ? $context->get($contextKey, $default) : $default;
    }

    private static function resolveConnectionId(Context $context, array $server = []): ?string
    {
        $candidates = [
            $context->get(self::CONNECTION_ID_PATH, null),
            $context->get('runtime.connection_id', null),
            $context->getRuntimeAttr('connection_id', null),
            $server['WELINE_CONNECTION_ID'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $normalized = self::normalizeScopeId($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private static function normalizeScopeId(mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $normalized = \trim((string)$id);
        return $normalized === '' ? null : $normalized;
    }

    private static function isWlsRequestContext(Context $context): bool
    {
        return (string)$context->get('meta.type', '') === 'request'
            && (string)$context->get('meta.mode', '') === 'wls';
    }

    private static function buildChainId(Context $context, ?string $connectionId): string
    {
        if ($connectionId !== null) {
            return $connectionId;
        }

        return (string)($context->get(self::REQUEST_ID_PATH, '') ?? '');
    }
}
