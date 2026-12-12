<?php

declare(strict_types=1);

namespace Weline\Framework\Cache\Service;

use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\CachePolicy;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Contract\SingleFlightInterface;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\Namespace\NamespaceGenerationRepository;
use Weline\Framework\Cache\Namespace\NamespaceKeyDecorator;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Pool\CachePool;
use Weline\Framework\Runtime\ProcessBagMetrics;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\PostResponseCaptureMode;
use Weline\Framework\Runtime\PostResponseTaskQueue;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Context;
use Weline\Framework\Runtime\ProcessSharedInterface;

/**
 * Scope-aware hot cache with stale-while-revalidate for storefront read models.
 *
 * - Worker process cache (L1) for sub-millisecond hits on warm workers.
 * - Shared cache pool (WLS memory when available) for cross-worker reuse.
 * - Near-expiry entries are served immediately and refreshed after the response.
 *
 * Process-shared across WLS Fibers: durable entries live in static/$processCache
 * and Memory Service; per-request memos use RequestContext only.
 */
final class StorefrontScopeHotCache implements ProcessSharedInterface
{
    private const ENVELOPE_VERSION = 1;
    private const DEFAULT_STALE_MULTIPLIER = 10;

    /** Worker L1 total payload budget (chrome + structure bags share this). */
    private const PROCESS_CACHE_MAX_BYTES = 3_145_728; // 3 MiB

    /** Cap chrome-pool share so locale variants cannot dominate the whole L1. */
    private const CHROME_POOL_MAX_BYTES = 1_048_576; // 1 MiB

    /** Cap product-pool share (offers / filter panels that still opt into L1). */
    private const PRODUCT_POOL_MAX_BYTES = 1_048_576; // 1 MiB

    /** Cap product-card HTML share so card variants cannot dominate the whole L1. */
    private const CARD_POOL_MAX_BYTES = 524_288; // 512 KiB

    /** Skip process L1 for a single oversized payload (Shared/MS still holds it). */
    private const PROCESS_ENTRY_MAX_BYTES = 262_144; // 256 KiB

    /**
     * Global FPC policy snapshot gets its own entry budget. Its 229 declarations
     * serialize to ~149 KB, but estimateMixedBytes() samples nested arrays and
     * over-reports ~375 KB, so it was rejected from L1 on every store. Once
     * dropped, every fpcSnapshot() call re-reads Shared (~772 µs) although the
     * value is frozen per request and identical process-wide.
     */
    private const PROCESS_POLICY_SNAPSHOT_ENTRY_MAX_BYTES = 786_432; // 768 KiB

    /** @var array<string, array{payload:mixed,fresh_until:float,stale_until:float,version:int}> */
    private static array $processCache = [];

    private static int $processCacheBytes = 0;

    /** @var array<string, true> */
    private static array $refreshQueued = [];

    private ?SingleFlightCoordinator $preflightFileFlight = null;

    public function __construct(
        private ?CacheManager $cacheManager = null,
        private ?NamespaceGenerationInterface $generations = null,
        private ?SingleFlightInterface $singleFlight = null,
        private int $maxProcessEntries = 128,
    ) {
        $this->maxProcessEntries = max(1, $this->maxProcessEntries);
    }

    /** Reuse one value, including null, only within the existing request context. */
    public function rememberForRequest(string $resource, string $logicalKey, callable $builder): mixed
    {
        if (!Context::hasCurrent()) {
            return $builder();
        }
        $key = $this->requestMemoKey($resource, $logicalKey);
        if (RequestContext::has($key)) {
            return RequestContext::get($key);
        }
        $value = $builder();
        RequestContext::set($key, $value);
        return $value;
    }

    public function forgetRequestMemo(string $resource, string $logicalKey): void
    {
        if (!Context::hasCurrent()) {
            return;
        }
        RequestContext::remove($this->requestMemoKey($resource, $logicalKey));
    }

    public function rememberPolicy(CachePolicy|string $policy, string $logicalKey, callable $builder): mixed
    {
        $policy = $this->resolvePolicy($policy);
        if (!KeyBuilder::policyAllowsSharedCache($policy)) {
            return $this->rememberForRequest($policy->resource, $logicalKey, $builder);
        }
        $traceMeta = TraceGate::isArmed() ? [
            'resource' => $policy->resource,
            'scope' => $policy->scope,
            'logical_key_hash' => hash('sha256', $logicalKey),
        ] : null;
        $key = $this->policyKey($policy, $logicalKey, $traceMeta);
        if ($key === null) {
            return $builder();
        }
        return $this->rememberKey(
            $policy->pool,
            $key,
            $policy->freshTtlSeconds,
            $builder,
            $policy->staleTtlSeconds,
            true,
            $traceMeta,
            $policy->singleFlightWaitMs,
            $policy->allowsEmptyResult,
            $policy->storeProcessL1,
        );
    }

    /**
     * Force a shared read/write through rememberKey even when the policy would
     * normally fence it — used by writers that deliberately persist an honest
     * empty marker (chrome_slot_projection). Returns null when no stable shared
     * key exists for this context.
     */
    public function rememberPolicyNoCache(
        CachePolicy|string $policy,
        string $logicalKey,
        callable $builder,
    ): mixed {
        $policy = $this->resolvePolicy($policy);
        $traceMeta = TraceGate::isArmed() ? [
            'resource' => $policy->resource,
            'scope' => $policy->scope,
            'logical_key_hash' => hash('sha256', $logicalKey),
        ] : null;
        $key = $this->policyKey($policy, $logicalKey, $traceMeta);
        if ($key === null) {
            return null;
        }
        return $this->rememberKey(
            $policy->pool,
            $key,
            $policy->freshTtlSeconds,
            $builder,
            $policy->staleTtlSeconds,
            true,
            $traceMeta,
            $policy->singleFlightWaitMs,
            true,
            $policy->storeProcessL1,
        );
    }

    public function forgetPolicy(CachePolicy|string $policy, string $logicalKey): void
    {
        $policy = $this->resolvePolicy($policy);
        if (!KeyBuilder::policyAllowsSharedCache($policy)) {
            $this->forgetRequestMemo($policy->resource, $logicalKey);
            return;
        }
        $key = $this->policyKey($policy, $logicalKey);
        if ($key === null) {
            return;
        }
        self::dropProcessEntry($policy->pool . '|' . $key);
        try {
            $this->pool($policy->pool)->deleteCustom($key);
        } catch (\Throwable) {
        }
    }

    /**
     * Purge every namespace-generation variant of one policy logical key.
     *
     * bump()/bumpMany() change the pool fingerprint instead of wiping entries,
     * so a poisoned envelope written under an older generation stays readable
     * after a scope bump. Deleting the bare (undecorated) physical key drops it
     * for all current and future generations.
     */
    public function forgetPolicyAcrossGenerations(
        CachePolicy|string $policy,
        string $logicalKey,
    ): int {
        $policy = $this->resolvePolicy($policy);
        $removed = 0;
        $pool = $this->pool($policy->pool);
        foreach ($this->policyKeyVariants($policy, $logicalKey) as $key) {
            self::dropProcessEntry($policy->pool . '|' . $key);
            try {
                $pool->deleteCustom($key);
                ++$removed;
            } catch (\Throwable) {
            }
        }

        return $removed;
    }

    /**
     * @return list<string> distinct policy keys ('' when the context fences writes)
     */
    private function policyKeyVariants(CachePolicy $policy, string $logicalKey): array
    {
        $keys = [];
        // Current frozen context first (exact live write path), then a bare
        // legacy fallback, then one variant per dependency namespace generation.
        $traceMeta = null;
        $current = $this->policyKey($policy, $logicalKey, $traceMeta);
        if (is_string($current) && $current !== '') {
            $keys[$current] = true;
        }
        $context = StorefrontCacheKeyContext::currentOrRequestFence();
        if ($policy->dependencies !== []) {
            try {
                $this->generations ??= ObjectManager::getInstance(NamespaceGenerationRepository::class);
                $decorator = new NamespaceKeyDecorator();
                $namespacePaths = $policy->namespacePaths(
                    $context->scopeIdentity,
                    $context->translationLocales ?? [],
                );
                $vector = $this->generations->resolveVector($namespacePaths);
                $keys[KeyBuilder::policyKey($policy, $logicalKey, $decorator->fingerprint($vector))] = true;
                foreach ($vector as $namespace => $generation) {
                    $single = $decorator->fingerprint([(string)$namespace => (int)$generation]);
                    $keys[KeyBuilder::policyKey($policy, $logicalKey, $single)] = true;
                }
            } catch (\Throwable) {
            }
        }

        return array_keys($keys);
    }

    /**
     * Read a warm Policy envelope without running a builder.
     *
     * Returns null on L1/L2 miss/expired. Never invents a HIT and never
     * publishes a new shared entry — callers must fall through to rememberPolicy.
     */
    public function peekPolicy(CachePolicy|string $policy, string $logicalKey): mixed
    {
        $policy = $this->resolvePolicy($policy);
        if (!KeyBuilder::policyAllowsSharedCache($policy)) {
            if (!Context::hasCurrent()) {
                return null;
            }
            $memoKey = $this->requestMemoKey($policy->resource, $logicalKey);
            return RequestContext::has($memoKey) ? RequestContext::get($memoKey) : null;
        }
        $key = $this->policyKey($policy, $logicalKey);
        if ($key === null) {
            return null;
        }
        $processKey = $policy->pool . '|' . $key;
        if ($policy->storeProcessL1) {
            $entry = self::$processCache[$processKey] ?? null;
            if (is_array($entry)) {
                $status = $this->entryStatus($entry);
                if ($status === 'fresh' || $status === 'stale') {
                    return $entry['payload'];
                }
                self::dropProcessEntry($processKey);
            }
        } else {
            self::dropProcessEntry($processKey);
        }
        try {
            $cached = $this->readShared($this->pool($policy->pool), $key, true);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($cached) || !array_key_exists('payload', $cached)) {
            return null;
        }
        $entry = $this->normalizeEnvelope($cached, $policy->freshTtlSeconds, $policy->staleTtlSeconds);
        $status = $this->entryStatus($entry);
        if ($status !== 'fresh' && $status !== 'stale') {
            return null;
        }
        $this->maybeStoreProcessEntry($processKey, $entry, $policy->storeProcessL1);

        return $entry['payload'];
    }

    /**
     * Prime L1 from one shared getMultiple for many policy logical keys (cold Worker latch).
     * Subsequent rememberPolicy hits L1 and skips per-key storefront.cache.shared_read.
     *
     * @param list<string>|array<int|string, string> $logicalKeys
     */
    public function prefetchPolicy(CachePolicy|string $policy, array $logicalKeys): int
    {
        $policy = $this->resolvePolicy($policy);
        if (!KeyBuilder::policyAllowsSharedCache($policy) || !$policy->storeProcessL1) {
            return 0;
        }
        $freshTtl = max(1, $policy->freshTtlSeconds);
        $staleTtl = max($freshTtl, $policy->staleTtlSeconds);
        /** @var array<string, string> $toFetch scopedKey => processKey */
        $toFetch = [];
        foreach ($logicalKeys as $logicalKey) {
            $logicalKey = trim((string)$logicalKey);
            if ($logicalKey === '') {
                continue;
            }
            $scopedKey = $this->policyKey($policy, $logicalKey);
            if ($scopedKey === null) {
                continue;
            }
            $processKey = $policy->pool . '|' . $scopedKey;
            $entry = self::$processCache[$processKey] ?? null;
            if (\is_array($entry)) {
                $status = $this->entryStatus($entry);
                if ($status === 'fresh' || $status === 'stale') {
                    continue;
                }
                self::dropProcessEntry($processKey);
            }
            $toFetch[$scopedKey] = $processKey;
        }
        if ($toFetch === []) {
            return 0;
        }

        $pool = $this->pool($policy->pool);
        $phaseMeta = [
            'pool' => $policy->pool,
            'resource' => $policy->resource,
            'scope' => $policy->scope,
            'batch' => true,
            'keys' => \count($toFetch),
            'custom_dimensions' => true,
        ];
        $cachedMap = TraceGate::measurePhase(
            'storefront.cache.shared_read_batch',
            fn(): array => $this->readSharedMultiple($pool, array_keys($toFetch), true),
            $phaseMeta,
        );
        $primed = 0;
        foreach ($toFetch as $scopedKey => $processKey) {
            $cached = $cachedMap[$scopedKey] ?? null;
            if (!\is_array($cached) || !\array_key_exists('payload', $cached)) {
                continue;
            }
            $entry = $this->normalizeEnvelope($cached, $freshTtl, $staleTtl);
            $status = $this->entryStatus($entry);
            if ($status !== 'fresh' && $status !== 'stale') {
                continue;
            }
            $this->maybeStoreProcessEntry($processKey, $entry, true);
            ++$primed;
        }

        return $primed;
    }

    private function resolvePolicy(CachePolicy|string $policy): CachePolicy
    {
        $manager = $this->cacheManager ?? ObjectManager::getInstance(CacheManager::class);
        return $policy instanceof CachePolicy ? $manager->registerPolicy($policy) : $manager->getPolicy($policy);
    }

    private function policyKey(CachePolicy $policy, string $logicalKey, ?array &$traceMeta = null): ?string
    {
        $context = StorefrontCacheKeyContext::currentOrRequestFence();
        if (!KeyBuilder::policyAllowsSharedCache($policy, $context)) {
            return null;
        }
        $fingerprint = '';
        $namespacePaths = [];
        $canResolveDependencies = $context->hasCompleteFrozenScope()
            || ($policy->scope === 'website' && $context->hasWebsiteScope());
        if (($policy->scope === 'global' || $canResolveDependencies) && $policy->dependencies !== []) {
            try {
                $this->generations ??= ObjectManager::getInstance(NamespaceGenerationRepository::class);
                $namespacePaths = $policy->namespacePaths($context->scopeIdentity, $context->translationLocales ?? []);
                $fingerprint = $this->generations->fingerprint($namespacePaths);
            } catch (\Throwable) {
                // A generation read failure must not publish an unversioned shared entry.
                return null;
            }
        }
        if ($traceMeta !== null) {
            // 只记录生成实际缓存键时已读取的依赖，不为诊断再读版本权威。
            $traceMeta['dependency_fingerprint'] = $fingerprint;
            $traceMeta['namespace_paths'] = $namespacePaths;
        }
        return KeyBuilder::policyKey($policy, $logicalKey, $fingerprint, $context);
    }

    /**
     * @param array{website?:bool,lang?:bool,currency?:bool,include_area?:bool} $dimensionFlags
     */
    public function remember(
        string $poolIdentity,
        string $logicalKey,
        int $freshTtlSeconds,
        callable $builder,
        array $dimensionFlags = ['website' => true],
        ?int $staleTtlSeconds = null,
    ): mixed {
        if ($this->dimensionFlagsRequireRequestMemo($dimensionFlags)) {
            return $this->rememberForRequest($poolIdentity, $logicalKey, $builder);
        }
        $freshTtlSeconds = max(1, $freshTtlSeconds);
        $staleTtlSeconds = max(
            $freshTtlSeconds,
            $staleTtlSeconds ?? ($freshTtlSeconds * self::DEFAULT_STALE_MULTIPLIER),
        );
        $traceMeta = TraceGate::isArmed() ? ['logical_key_hash' => hash('sha256', $logicalKey)] : null;
        return $this->rememberKey($poolIdentity, $this->scopedKey($logicalKey, $dimensionFlags), $freshTtlSeconds, $builder, $staleTtlSeconds, false, $traceMeta, 0);
    }

    private function rememberKey(
        string $poolIdentity,
        string $scopedKey,
        int $freshTtlSeconds,
        callable $builder,
        int $staleTtlSeconds,
        bool $explicitDimensions = false,
        ?array $traceMeta = null,
        int $singleFlightWaitMs = 0,
        bool $allowEmptyResult = false,
        bool $storeProcessL1 = true,
    ): mixed {
        $processKey = $poolIdentity . '|' . $scopedKey;

        $entry = self::$processCache[$processKey] ?? null;
        $l1Status = 'absent';
        if (\is_array($entry)) {
            $status = $this->entryStatus($entry);
            $l1Status = $status;
            if ($status === 'fresh' || $status === 'stale') {
                if ($status === 'stale') {
                    $this->queueRefresh(
                        $poolIdentity,
                        $scopedKey,
                        $processKey,
                        $freshTtlSeconds,
                        $staleTtlSeconds,
                        $builder,
                        $explicitDimensions,
                        $allowEmptyResult,
                        $storeProcessL1,
                    );
                }

                $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                ProcessBagMetrics::hit('storefront.hot');
                return $entry['payload'];
            }
            self::dropProcessEntry($processKey);
        }
        ProcessBagMetrics::miss('storefront.hot');

        $pool = $this->pool($poolIdentity);
        $phaseMeta = ['pool' => $poolIdentity, 'custom_dimensions' => $explicitDimensions];
        if ($traceMeta !== null) {
            // 汇总只保留最后一次 meta；既有逐次 span 保留各资源的 miss 证据。
            // 不记录原始业务 key，也不为观察创建或展开额外缓存池。
            $phaseMeta += $traceMeta + [
                'scoped_key_hash' => hash('sha256', $scopedKey),
                'fresh_ttl_seconds' => $freshTtlSeconds,
                'stale_ttl_seconds' => $staleTtlSeconds,
                'pool_class' => $pool::class,
            ] + $this->entryTraceMetadata($entry, $l1Status, 'l1');
            if (method_exists($pool, 'getAdapter')) {
                $adapter = $pool->getAdapter();
                if (is_object($adapter)) {
                    $phaseMeta['adapter_class'] = $adapter::class;
                }
            }
        }

        // Heavy public policies may wait for one cross-worker builder before
        // reading WLS. The default zero budget keeps legacy callers non-blocking.
        if ($singleFlightWaitMs > 0) {
            $preflightLockKey = 'storefront-hot-cache:' . hash('sha256', $processKey);
            // Explicit policy waits use a local file lock: WLS CAS may block well beyond the policy budget under load.
            $preflightFlight = $this->preflightFileFlight ??= new SingleFlightCoordinator(preferFileLock: true);
            $preflightToken = TraceGate::measurePhase(
                'storefront.cache.singleflight_acquire',
                fn(): mixed => $preflightFlight->acquire($preflightLockKey, $singleFlightWaitMs, 30),
                $phaseMeta,
            );
            if ($traceMeta !== null) {
                $phaseMeta['singleflight_acquired'] = $preflightToken !== null;
            }
            if ($preflightToken !== null) {
                try {
                    $cached = TraceGate::measurePhase(
                        'storefront.cache.shared_read',
                        fn(): mixed => $this->readShared($pool, $scopedKey, $explicitDimensions),
                        $phaseMeta,
                    );
                    if ($traceMeta !== null) {
                        $phaseMeta += $this->entryTraceMetadata(null, $cached === null ? 'absent' : 'invalid', 'l2');
                    }
                    if (is_array($cached) && array_key_exists('payload', $cached)) {
                        $entry = $this->normalizeEnvelope($cached, $freshTtlSeconds, $staleTtlSeconds);
                        $status = $this->entryStatus($entry);
                        if ($traceMeta !== null) {
                            $phaseMeta = array_replace($phaseMeta, $this->entryTraceMetadata($entry, $status, 'l2'));
                        }
                        if ($status === 'fresh' || $status === 'stale') {
                            $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                            if ($status === 'stale') {
                                $this->queueRefresh(
                                    $poolIdentity,
                                    $scopedKey,
                                    $processKey,
                                    $freshTtlSeconds,
                                    $staleTtlSeconds,
                                    $builder,
                                    $explicitDimensions,
                                    $allowEmptyResult,
                                    $storeProcessL1,
                                );
                            }
                            return $entry['payload'];
                        }
                    }
                    $payload = TraceGate::measurePhase(
                        'storefront.cache.builder',
                        $builder,
                        $phaseMeta,
                    );
                    // 空结果不落共享/L1：否则一次瞬时缺件（bake 未就绪、锁冲突）会被
                    // 固化成 fresh 负缓存，在 TTL 内持续交白卷且无自愈路径。
                    // 仅当策略显式声明 allowEmptyResult（诚实空标记）时才允许写入。
                    if (!$allowEmptyResult && $this->isEmptyResult($payload)) {
                        return $payload;
                    }
                    $entry = $this->makeEnvelope($payload, $freshTtlSeconds, $staleTtlSeconds);
                    $wrote = false;
                    if ($traceMeta !== null) {
                        // measurePhase snapshots meta before the callback runs:
                        // the deadlines being written must be in the span up front.
                        $phaseMeta['write_fresh_until'] = $entry['fresh_until'];
                        $phaseMeta['write_stale_until'] = $entry['stale_until'];
                    }
                    TraceGate::measurePhase(
                        'storefront.cache.shared_write',
                        function () use ($pool, $scopedKey, $entry, $freshTtlSeconds, $staleTtlSeconds, $explicitDimensions, &$wrote): void {
                            $wrote = $this->writeShared($pool, $scopedKey, $entry, $freshTtlSeconds + $staleTtlSeconds, $explicitDimensions);
                        },
                        $phaseMeta,
                    );
                    if ($traceMeta !== null) {
                        $phaseMeta['shared_write_ok'] = $wrote;
                    }
                    // L1 仅在策略允许时写入；L2 失败时下一请求会再 miss（shared_write_ok=false）。
                    $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                    return $payload;
                } finally {
                    $preflightFlight->release($preflightLockKey, $preflightToken);
                }
            }
        }

        $cached = TraceGate::measurePhase(
            'storefront.cache.shared_read',
            fn(): mixed => $this->readShared($pool, $scopedKey, $explicitDimensions),
            $phaseMeta,
        );
        if ($traceMeta !== null) {
            $phaseMeta += $this->entryTraceMetadata(null, $cached === null ? 'absent' : 'invalid', 'l2');
        }
        if (\is_array($cached) && \array_key_exists('payload', $cached)) {
            $entry = $this->normalizeEnvelope($cached, $freshTtlSeconds, $staleTtlSeconds);
            $status = $this->entryStatus($entry);
            if ($traceMeta !== null) {
                $phaseMeta = array_replace($phaseMeta, $this->entryTraceMetadata($entry, $status, 'l2'));
            }
            if ($status === 'fresh' || $status === 'stale') {
                $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                if ($status === 'stale') {
                    $this->queueRefresh(
                        $poolIdentity,
                        $scopedKey,
                        $processKey,
                        $freshTtlSeconds,
                        $staleTtlSeconds,
                        $builder,
                        $explicitDimensions,
                        $allowEmptyResult,
                        $storeProcessL1,
                    );
                }

                return $entry['payload'];
            }
        }

        $lockKey = 'storefront-hot-cache:' . hash('sha256', $processKey);
        $flight = $this->singleFlight ??= new SingleFlightCoordinator();
        // Policies without a wait budget remain non-blocking. A timed-out
        // policy preflight also falls through here and keeps the old
        // shared-recheck-then-build availability path.
        $token = TraceGate::measurePhase(
            'storefront.cache.singleflight_acquire',
            fn(): mixed => $flight->acquire($lockKey, 0, 30),
            $phaseMeta,
        );
        if ($traceMeta !== null) {
            $phaseMeta['singleflight_acquired'] = $token !== null;
        }
        // 未占到 single-flight 令牌时绝不能回退执行 builder：否则每次请求都会
        // 重跑冷构建并反复写共享池（占位失败风暴下会自旋放大）。持锁者完成
        // 后，本请求走下方 raw builder 只服务当前请求、不落缓存。
        if ($token === null) {
            return TraceGate::measurePhase(
                'storefront.cache.builder_uncontended',
                $builder,
                $phaseMeta,
            );
        }
        try {
            // Another worker may have populated the entry while this worker waited.
            $cached = TraceGate::measurePhase(
                'storefront.cache.shared_recheck',
                fn(): mixed => $this->readShared($pool, $scopedKey, $explicitDimensions),
                $phaseMeta,
            );
            if ($traceMeta !== null) {
                $phaseMeta += $this->entryTraceMetadata(null, $cached === null ? 'absent' : 'invalid', 'l2_recheck');
            }
            if (is_array($cached) && array_key_exists('payload', $cached)) {
                $entry = $this->normalizeEnvelope($cached, $freshTtlSeconds, $staleTtlSeconds);
                $status = $this->entryStatus($entry);
                if ($traceMeta !== null) {
                    $phaseMeta = array_replace($phaseMeta, $this->entryTraceMetadata($entry, $status, 'l2_recheck'));
                }
                if ($status !== 'miss') {
                    $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                    return $entry['payload'];
                }
            }
            $payload = TraceGate::measurePhase(
                'storefront.cache.builder',
                $builder,
                $phaseMeta,
            );
            // 空结果不落共享/L1：否则一次瞬时缺件（bake 未就绪、锁冲突）会被
            // 固化成 fresh 负缓存，在 TTL 内持续交白卷且无自愈路径。
            // 仅当策略显式声明 allowEmptyResult（诚实空标记）时才允许写入。
            if (!$allowEmptyResult && $this->isEmptyResult($payload)) {
                return $payload;
            }
            $entry = $this->makeEnvelope($payload, $freshTtlSeconds, $staleTtlSeconds);
            $wrote = false;
            if ($traceMeta !== null) {
                // measurePhase snapshots meta before the callback runs: the
                // deadlines being written must be in the span up front.
                $phaseMeta['write_fresh_until'] = $entry['fresh_until'];
                $phaseMeta['write_stale_until'] = $entry['stale_until'];
            }
            TraceGate::measurePhase(
                'storefront.cache.shared_write',
                function () use ($pool, $scopedKey, $entry, $freshTtlSeconds, $staleTtlSeconds, $explicitDimensions, &$wrote): void {
                    $wrote = $this->writeShared($pool, $scopedKey, $entry, $freshTtlSeconds + $staleTtlSeconds, $explicitDimensions);
                },
                $phaseMeta,
            );
            if ($traceMeta !== null) {
                $phaseMeta['shared_write_ok'] = $wrote;
            }
            $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
            return $payload;
        } finally {
            $flight->release($lockKey, $token);
        }
    }

    /**
     * A builder that returns nothing meaningful must not be persisted: negative
     * results would otherwise pin empty renders for the whole fresh TTL.
     */
    private function isEmptyResult(mixed $payload): bool
    {
        return $payload === null || (is_array($payload) && $payload === []);
    }

    /** 复用已完成的命中分类和原始截止时间，不重新判定过期或读取缓存。 */
    private function entryTraceMetadata(?array $entry, string $status, string $layer): array    {
        $meta = [$layer . '_status' => $status === 'miss' ? 'expired' : $status];
        if ($entry !== null) {
            $meta[$layer . '_fresh_until'] = $entry['fresh_until'] ?? null;
            $meta[$layer . '_stale_until'] = $entry['stale_until'] ?? null;
        }
        return $meta;
    }

    /**
     * Drop worker-local entries for one logical key across all scope variants.
     */
    public function purgeProcessCacheForLogicalKey(string $logicalKey): void
    {
        foreach (\array_keys(self::$processCache) as $processKey) {
            if (\str_contains($processKey, $logicalKey)) {
                self::dropProcessEntry($processKey);
            }
        }
        foreach (\array_keys(self::$refreshQueued) as $queuedKey) {
            if (\str_contains($queuedKey, \sha1($logicalKey)) || \str_contains($queuedKey, $logicalKey)) {
                unset(self::$refreshQueued[$queuedKey]);
            }
        }
    }

    /**
     * Drop process L1 for Policy-keyed entries. {@see purgeProcessCacheForLogicalKey}
     * only matches substring of the logical key, but rememberPolicy stores
     * `pool|policy:resource:sha256…` which does NOT embed the logical key —
     * warmers' verify peek then false-HIT from L1 while durable L2 is empty.
     */
    public function purgeProcessCacheForPolicy(CachePolicy|string $policy, string $logicalKey): void
    {
        $policy = $this->resolvePolicy($policy);
        foreach ($this->policyKeyVariants($policy, $logicalKey) as $scopedKey) {
            if ($scopedKey === '') {
                continue;
            }
            self::dropProcessEntry($policy->pool . '|' . $scopedKey);
            $hash = \hash('sha256', $scopedKey);
            foreach (\array_keys(self::$refreshQueued) as $queuedKey) {
                if (\str_contains($queuedKey, $hash) || \str_contains($queuedKey, $scopedKey)) {
                    unset(self::$refreshQueued[$queuedKey]);
                }
            }
        }
        $this->purgeProcessCacheForLogicalKey($logicalKey);
    }

    /**
     * @param array{website?:bool,lang?:bool,currency?:bool,include_area?:bool} $dimensionFlags
     */
    public function forget(string $poolIdentity, string $logicalKey, array $dimensionFlags = ['website' => true]): void
    {
        $scopedKey = $this->scopedKey($logicalKey, $dimensionFlags);
        $this->purgeProcessCacheForLogicalKey($logicalKey);
        try {
            $this->pool($poolIdentity)->delete($scopedKey);
        } catch (\Throwable) {
        }
    }

    public static function resetProcessCache(): void
    {
        self::$processCache = [];
        self::$processCacheBytes = 0;
        self::$refreshQueued = [];
    }

    /**
     * Soft memory-pressure trim: prefer product/card, then non-chrome FIFO.
     * Chrome / theme.head Layer B peeks are last-resort only (Shared/MS remains).
     */
    public static function trimProcessCacheToBudget(int $maxBytes): int
    {
        $maxBytes = \max(0, $maxBytes);
        $before = self::$processCacheBytes;
        if ($before <= $maxBytes && \count(self::$processCache) <= 128) {
            return 0;
        }
        while (
            self::$processCache !== []
            && (self::$processCacheBytes > $maxBytes || \count(self::$processCache) > 64)
        ) {
            $evictKey = self::oldestProductProcessKey()
                ?? self::oldestCardProcessKey()
                ?? self::oldestNonChromeProcessKey()
                ?? self::oldestChromeProcessKey()
                ?? \array_key_first(self::$processCache);
            if (!\is_string($evictKey)) {
                break;
            }
            self::dropProcessEntry($evictKey);
        }

        return \max(0, $before - self::$processCacheBytes);
    }

    /**
     * @param array{website?:bool,lang?:bool,currency?:bool,include_area?:bool} $dimensionFlags
     */
    private function scopedKey(string $logicalKey, array $dimensionFlags): string
    {
        return KeyBuilder::applyDimensionFlags(
            $logicalKey,
            (bool)($dimensionFlags['website'] ?? false),
            (bool)($dimensionFlags['lang'] ?? false),
            (bool)($dimensionFlags['currency'] ?? false),
            (bool)($dimensionFlags['include_area'] ?? false),
        );
    }

    /**
     * Website-scoped remember must not publish under request-fence (keys would be
     * request-unique or collide). Use request memo until storefront is frozen.
     *
     * @param array{website?:bool,lang?:bool,currency?:bool,include_area?:bool} $dimensionFlags
     */
    private function dimensionFlagsRequireRequestMemo(array $dimensionFlags): bool
    {
        if (!(bool)($dimensionFlags['website'] ?? false)) {
            return false;
        }
        $context = StorefrontCacheKeyContext::currentOrRequestFence();

        return !$context->cacheable;
    }

    private function requestMemoKey(string $resource, string $logicalKey): string
    {
        return 'framework.cache.request_memo.v1:' . hash('sha256', serialize([$resource, $logicalKey]));
    }

    /** @param array{payload:mixed,fresh_until:float,stale_until:float,version:int} $entry */
    private function maybeStoreProcessEntry(string $key, array $entry, bool $storeProcessL1): void
    {
        if (!$storeProcessL1) {
            self::dropProcessEntry($key);

            return;
        }
        if (self::isPolicySnapshotProcessKey($key) && isset(self::$processCache[$key])) {
            // Single process-wide entry that is already resident: the hit path
            // re-stores on every read, and estimateProcessEntryBytes() alone
            // costs ~291 µs on the 229-declaration snapshot (drop re-estimates
            // again). Keeping the resident copy is strictly cheaper.
            return;
        }
        $this->storeProcessEntry($key, $entry);
    }

    /** @param array{payload:mixed,fresh_until:float,stale_until:float,version:int} $entry */
    private function storeProcessEntry(string $key, array $entry): void
    {
        $entryBytes = self::estimateProcessEntryBytes($entry);
        $entryLimit = self::isPolicySnapshotProcessKey($key)
            ? self::PROCESS_POLICY_SNAPSHOT_ENTRY_MAX_BYTES
            : self::PROCESS_ENTRY_MAX_BYTES;
        if ($entryBytes > $entryLimit) {
            // Oversized chrome/structure belongs in Shared/MS, not the worker bag.
            self::dropProcessEntry($key);

            return;
        }

        if (isset(self::$processCache[$key])) {
            self::dropProcessEntry($key);
        }

        $chromeOnly = self::isChromeProcessKey($key);
        $productOnly = self::isProductProcessKey($key);
        $cardOnly = self::isCardProcessKey($key);
        while (
            self::$processCache !== []
            && (
                \count(self::$processCache) >= $this->maxProcessEntries
                || self::$processCacheBytes + $entryBytes > self::PROCESS_CACHE_MAX_BYTES
                || ($chromeOnly && self::chromePoolBytes() + $entryBytes > self::CHROME_POOL_MAX_BYTES)
                || ($productOnly && self::productPoolBytes() + $entryBytes > self::PRODUCT_POOL_MAX_BYTES)
                || ($cardOnly && self::cardPoolBytes() + $entryBytes > self::CARD_POOL_MAX_BYTES)
            )
        ) {
            $evictKey = null;
            if ($chromeOnly) {
                $evictKey = self::oldestChromeProcessKey();
            } elseif ($productOnly) {
                $evictKey = self::oldestProductProcessKey();
            } elseif ($cardOnly) {
                $evictKey = self::oldestCardProcessKey();
            }
            $evictKey ??= self::oldestProductProcessKey()
                ?? self::oldestCardProcessKey()
                ?? \array_key_first(self::$processCache);
            if (!\is_string($evictKey)) {
                break;
            }
            self::dropProcessEntry($evictKey);
        }

        if ($entryBytes > self::PROCESS_CACHE_MAX_BYTES) {
            return;
        }
        if ($chromeOnly && $entryBytes > self::CHROME_POOL_MAX_BYTES) {
            return;
        }
        if ($productOnly && $entryBytes > self::PRODUCT_POOL_MAX_BYTES) {
            return;
        }
        if ($cardOnly && $entryBytes > self::CARD_POOL_MAX_BYTES) {
            return;
        }

        self::$processCache[$key] = $entry;
        self::$processCacheBytes += $entryBytes;
        if (self::$processCacheBytes < 0) {
            self::$processCacheBytes = self::recountProcessCacheBytes();
        }
        ProcessBagMetrics::setBytes('storefront.hot', self::$processCacheBytes);
        ProcessBagMetrics::setSize('storefront.hot', \count(self::$processCache));
    }

    private static function dropProcessEntry(string $key): void
    {
        if (!isset(self::$processCache[$key])) {
            return;
        }
        self::$processCacheBytes -= self::estimateProcessEntryBytes(self::$processCache[$key]);
        unset(self::$processCache[$key]);
        if (self::$processCacheBytes < 0) {
            self::$processCacheBytes = self::recountProcessCacheBytes();
        }
        ProcessBagMetrics::evict('storefront.hot');
        ProcessBagMetrics::setBytes('storefront.hot', self::$processCacheBytes);
        ProcessBagMetrics::setSize('storefront.hot', \count(self::$processCache));
    }

    /**
     * Global FPC policy snapshot entry (`router|policy:framework.fpc_policy_snapshot:...`):
     * one per process, shared by every request, so keeping it in L1 removes a
     * Shared re-read from each effectiveFpcPolicy() call.
     */
    private static function isPolicySnapshotProcessKey(string $key): bool
    {
        return \str_contains($key, 'framework.fpc_policy_snapshot');
    }

    private static function isChromeProcessKey(string $key): bool
    {
        $lower = \strtolower($key);
        $pool = \explode('|', $key, 2)[0] ?? $key;
        if (\str_contains(\strtolower($pool), 'chrome')) {
            return true;
        }
        // Layer B peeks: theme.chrome.* / theme.head.* / storefront_chrome|head resource.
        return \str_contains($lower, 'theme.chrome.')
            || \str_contains($lower, 'theme.head.')
            || \str_contains($lower, 'storefront_chrome')
            || \str_contains($lower, 'storefront_head');
    }

    private static function oldestChromeProcessKey(): ?string
    {
        foreach (\array_keys(self::$processCache) as $processKey) {
            if (self::isChromeProcessKey($processKey)) {
                return $processKey;
            }
        }

        return null;
    }

    /** Soft trim: FIFO among non-chrome keys so Layer B chrome peeks survive longer. */
    private static function oldestNonChromeProcessKey(): ?string
    {
        foreach (\array_keys(self::$processCache) as $processKey) {
            if (!self::isChromeProcessKey($processKey)) {
                return $processKey;
            }
        }

        return null;
    }

    private static function chromePoolBytes(): int
    {
        $bytes = 0;
        foreach (self::$processCache as $processKey => $entry) {
            if (self::isChromeProcessKey($processKey)) {
                $bytes += self::estimateProcessEntryBytes($entry);
            }
        }

        return $bytes;
    }

    private static function isProductProcessKey(string $key): bool
    {
        $pool = \explode('|', $key, 2)[0] ?? $key;
        $pool = \strtolower($pool);

        // Exact product pool — not product_card_html (handled by card cap).
        return $pool === 'product';
    }

    private static function isCardProcessKey(string $key): bool
    {
        $pool = \explode('|', $key, 2)[0] ?? $key;

        return \str_contains(\strtolower($pool), 'product_card');
    }

    private static function oldestProductProcessKey(): ?string
    {
        foreach (\array_keys(self::$processCache) as $processKey) {
            if (self::isProductProcessKey($processKey)) {
                return $processKey;
            }
        }

        return null;
    }

    private static function oldestCardProcessKey(): ?string
    {
        foreach (\array_keys(self::$processCache) as $processKey) {
            if (self::isCardProcessKey($processKey)) {
                return $processKey;
            }
        }

        return null;
    }

    private static function productPoolBytes(): int
    {
        $bytes = 0;
        foreach (self::$processCache as $processKey => $entry) {
            if (self::isProductProcessKey($processKey)) {
                $bytes += self::estimateProcessEntryBytes($entry);
            }
        }

        return $bytes;
    }

    private static function cardPoolBytes(): int
    {
        $bytes = 0;
        foreach (self::$processCache as $processKey => $entry) {
            if (self::isCardProcessKey($processKey)) {
                $bytes += self::estimateProcessEntryBytes($entry);
            }
        }

        return $bytes;
    }

    private static function recountProcessCacheBytes(): int
    {
        $bytes = 0;
        foreach (self::$processCache as $entry) {
            $bytes += self::estimateProcessEntryBytes($entry);
        }

        return $bytes;
    }

    /** @param array{payload?:mixed} $entry */
    private static function estimateProcessEntryBytes(array $entry): int
    {
        $payload = $entry['payload'] ?? null;
        if (\is_string($payload)) {
            return \strlen($payload) + 64;
        }
        // Never json_encode large payloads for metering — that itself OOMs near ceiling.
        // Sample nested arrays/strings with a hard ceiling so few-key huge panels
        // still trip PROCESS_ENTRY_MAX_BYTES and skip process L1.
        if (\is_array($payload)) {
            return \min(
                self::PROCESS_CACHE_MAX_BYTES,
                self::estimateMixedBytes($payload, 0, 4) + 256,
            );
        }
        if (\is_object($payload)) {
            return 4096;
        }
        if ($payload === null) {
            return 64;
        }

        return 128;
    }

    private static function estimateMixedBytes(mixed $value, int $depth, int $maxDepth): int
    {
        if (\is_string($value)) {
            return \strlen($value) + 16;
        }
        if (\is_int($value) || \is_float($value)) {
            return 24;
        }
        if (\is_bool($value) || $value === null) {
            return 8;
        }
        if (!\is_array($value)) {
            return 64;
        }
        if ($depth >= $maxDepth) {
            return \min(65_536, \count($value) * 256 + 256);
        }
        $bytes = 64;
        $n = 0;
        foreach ($value as $child) {
            $bytes += self::estimateMixedBytes($child, $depth + 1, $maxDepth);
            if (++$n >= 256 || $bytes >= self::PROCESS_CACHE_MAX_BYTES) {
                break;
            }
        }

        return \min(self::PROCESS_CACHE_MAX_BYTES, $bytes);
    }

    private function readShared(CachePoolInterface $pool, string $key, bool $explicitDimensions): mixed
    {
        return $explicitDimensions ? $pool->getCustom($key) : $pool->get($key);
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function readSharedMultiple(CachePoolInterface $pool, array $keys, bool $explicitDimensions): array
    {
        if ($keys === []) {
            return [];
        }
        if ($explicitDimensions && \method_exists($pool, 'getMultipleCustom')) {
            /** @var array<string, mixed> $values */
            $values = $pool->getMultipleCustom($keys);

            return $values;
        }
        if (!$explicitDimensions && \method_exists($pool, 'getMultiple')) {
            /** @var array<string, mixed> $values */
            $values = $pool->getMultiple($keys);

            return $values;
        }
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->readShared($pool, $key, $explicitDimensions);
        }

        return $values;
    }

    /**
     * Persist the envelope to the shared adapter.
     * Callers must honor false: WlsMemoryAdapter (and peers) can refuse writes
     * while still returning control; pretending success yields perpetual L2 miss.
     */
    private function writeShared(CachePoolInterface $pool, string $key, array $entry, int $ttl, bool $explicitDimensions): bool
    {
        if ($explicitDimensions) {
            return (bool)$pool->setCustom($key, $entry, $ttl);
        }

        return (bool)$pool->set($key, $entry, $ttl);
    }

    private function pool(string $identity): CachePoolInterface
    {
        $manager = $this->cacheManager ?? ObjectManager::getInstance(CacheManager::class);

        return $manager->pool($identity);
    }

  /**
     * @param array{payload:mixed,fresh_until:float,stale_until:float,version?:int} $entry
     * @return 'fresh'|'stale'|'miss'
     */
    private function entryStatus(array $entry): string
    {
        $now = \microtime(true);
        $freshUntil = (float)($entry['fresh_until'] ?? 0.0);
        $staleUntil = (float)($entry['stale_until'] ?? 0.0);
        if ($freshUntil >= $now) {
            return 'fresh';
        }
        if ($staleUntil >= $now) {
            return 'stale';
        }

        return 'miss';
    }

    /**
     * @return array{payload:mixed,fresh_until:float,stale_until:float,version:int}
     */
    private function makeEnvelope(mixed $payload, int $freshTtlSeconds, int $staleTtlSeconds): array
    {
        $now = \microtime(true);

        return [
            'payload' => $payload,
            'fresh_until' => $now + $freshTtlSeconds,
            'stale_until' => $now + $freshTtlSeconds + $staleTtlSeconds,
            'version' => self::ENVELOPE_VERSION,
        ];
    }

    /**
     * @param array<string, mixed> $cached
     * @return array{payload:mixed,fresh_until:float,stale_until:float,version:int}
     */
    private function normalizeEnvelope(array $cached, int $freshTtlSeconds, int $staleTtlSeconds): array
    {
        if (!isset($cached['fresh_until'], $cached['stale_until'])) {
            return $this->makeEnvelope($cached['payload'] ?? $cached, $freshTtlSeconds, $staleTtlSeconds);
        }

        return [
            'payload' => $cached['payload'],
            'fresh_until' => (float)$cached['fresh_until'],
            'stale_until' => (float)$cached['stale_until'],
            'version' => (int)($cached['version'] ?? self::ENVELOPE_VERSION),
        ];
    }

    private function queueRefresh(
        string $poolIdentity,
        string $scopedKey,
        string $processKey,
        int $freshTtlSeconds,
        int $staleTtlSeconds,
        callable $builder,
        bool $explicitDimensions = false,
        bool $allowEmptyResult = false,
        bool $storeProcessL1 = true,
    ): void {
        $queueKey = $poolIdentity . ':' . $scopedKey;
        if (isset(self::$refreshQueued[$queueKey])) {
            return;
        }
        self::$refreshQueued[$queueKey] = true;

        // SCOPE: keys are precomputed; builder must be self-contained under restored
        // website/store/channel/lang/currency. Avoid FULL fiber capture stickiness.
        PostResponseTaskQueue::enqueue('storefront-hot-cache:' . \sha1($queueKey), function () use (
            $poolIdentity,
            $scopedKey,
            $processKey,
            $freshTtlSeconds,
            $staleTtlSeconds,
            $builder,
            $queueKey,
            $explicitDimensions,
            $allowEmptyResult,
            $storeProcessL1,
        ): void {
            $flight = $this->singleFlight ??= new SingleFlightCoordinator();
            $lockKey = 'storefront-hot-cache:' . hash('sha256', $processKey);
            $token = null;
            try {
                $token = $flight->acquire($lockKey, 0);
                if ($token === null) {
                    return;
                }
                $pool = $this->pool($poolIdentity);
                $cached = $this->readShared($pool, $scopedKey, $explicitDimensions);
                if (is_array($cached) && array_key_exists('payload', $cached)) {
                    $entry = $this->normalizeEnvelope($cached, $freshTtlSeconds, $staleTtlSeconds);
                    if ($this->entryStatus($entry) === 'fresh') {
                        $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
                        return;
                    }
                }
                $payload = $builder();
                if (!$allowEmptyResult && $this->isEmptyResult($payload)) {
                    return;
                }
                $entry = $this->makeEnvelope($payload, $freshTtlSeconds, $staleTtlSeconds);
                $this->writeShared($pool, $scopedKey, $entry, $freshTtlSeconds + $staleTtlSeconds, $explicitDimensions);
                $this->maybeStoreProcessEntry($processKey, $entry, $storeProcessL1);
            } catch (\Throwable) {
                return;
            } finally {
                unset(self::$refreshQueued[$queueKey]);
                if ($token !== null) {
                    $flight->release($lockKey, $token);
                }
            }
        }, 0.0, PostResponseCaptureMode::Scope);
    }

}
