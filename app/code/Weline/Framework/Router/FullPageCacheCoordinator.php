<?php

declare(strict_types=1);

namespace Weline\Framework\Router;

use Weline\Framework\Cache\SharedResponseCachePolicy;
use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\Contract\AtomicCacheAdapterInterface;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Namespace\NamespaceGenerationRepository;
use Weline\Framework\Cache\Namespace\NamespaceKeyDecorator;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Controller\Extra\ExtraAttributeParser;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Database\Connection\Pool\ConnectionPool;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\ContentEncodingNegotiator;
use Weline\Framework\Http\Fpc\FpcBypassEvaluator;
use Weline\Framework\Http\Fpc\FpcBypassFactsBuilder;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Http\Fpc\FpcPayloadPathIndex;
use Weline\Framework\Http\Fpc\FpcStoreAdapterRegistry;
use Weline\Framework\Http\Fpc\ResponseShareabilityDecider;
use Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress;
use Weline\Framework\Http\GuardHeaders;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\ResponseObservabilityPolicy;
use Weline\Framework\Http\Security\SecurityHeaderPolicyService;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\InternalHomepagePrime;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeProviderResolution;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Runtime\StorefrontScopeInstallerInterface;
use Weline\Framework\Runtime\ProcessSharedInterface;
use Weline\Framework\Session\Auth\AreaConfig;
use Weline\Framework\Session\SessionCookieNameResolver;
use Weline\Framework\Session\SessionFactory;

final class FullPageCacheCoordinator implements ProcessSharedInterface
{
    /**
     * 锁 TTL 语义分层（D-FW-21b 订正）：原子适配器（CAS）路径下该值直达后端；
     * 文件锁 fallback（生产实际形态——single_flight 池 FileAdapter 非原子）
     * 下 TTL 不参与持锁生命周期：flock 随 releaseBuildLock/进程退出即释，
     * worker 死亡泄漏面为零，重型 SSR 55-90s 不存在过期窗口。120s 仅作
     * CAS 形态的死亡泄漏兜底上限。
     */
    private const LOCK_TTL_SECONDS = 120;
    /**
     * D-FW-21：publish-in-flight 标记 TTL。标记只覆盖「锁释放 → drain 执行完
     * publishResponse」的正常窗口（数秒）；TTL 是 worker 中途死亡时的泄漏兜底，
     * 取与锁同族短生命周期——过期后 follower 接管重复重建，属可接受退化。
     */
    private const PUBLISH_IN_FLIGHT_TTL_SECONDS = 60;
    private const LOCK_WAIT_TIMEOUT_MS = 50;
    /**
     * 跟随者渲染许可（render permit）的租约 TTL：无副本、无 stale、构建者仍占用
     * 单飞锁时，私有 SSR 必须受并发上限约束（防止 FPC 击穿）；许可槽位由 CAS
     * 计数维护，worker 中途死亡时靠该 TTL 自愈归零。
     */
    private const RENDER_PERMIT_TTL_SECONDS = 30;
    /** 构建租约心跳最小间隔（CAS 锁形态；flock 形态租约随进程存亡，无需心跳）。 */
    private const LEASE_HEARTBEAT_INTERVAL_SECONDS = 15.0;
    /** 等待时长样本环上限：snapshot 的 p50/p99 只用最近 N 次。 */
    private const CONTENTION_WAIT_SAMPLE_LIMIT = 512;
    private const UNIFIED_CACHE_FPC_GZIP_B64_KEY = 'fpc_gzip_b64';
    private const UNIFIED_CACHE_FPC_BROTLI_B64_KEY = 'fpc_br_b64';
    private const UNIFIED_CACHE_FPC_BODY_FILE_KEY = 'fpc_body_file';
    private const UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY = 'fpc_html_urls_validated';
    private const UNIFIED_CACHE_EXPIRES_AT_KEY = 'fpc_expires_at';
    private const FPC_BODY_FILE_ENCODING_BROTLI = 'br';
    private const FPC_BODY_FILE_ENCODING_IDENTITY = 'identity';
    private const GZIP_CACHE_MIN_BODY_BYTES = 1024;
    /** Sliding window for gzip-only / gzip-preferred demand before materializing a stored gzip body. */
    private const DEFAULT_GZIP_DEMAND_WINDOW_SECONDS = 60;
    /** Gzip serves inside the window that trigger persisting fpc_gzip_b64 (br remains authoritative). */
    private const DEFAULT_GZIP_DEMAND_MATERIALIZE_THRESHOLD = 8;
    /** After this many seconds without gzip demand, drop the materialized gzip body. */
    private const DEFAULT_GZIP_DEMAND_EVICT_IDLE_SECONDS = 120;
    private const FAST_HTTP_GZIP_KEEPALIVE_SUFFIX = ':http:gzip:keepalive:v1';
    private const FAST_HTTP_BROTLI_KEEPALIVE_SUFFIX = ':http:br:keepalive:v1';
    private const FAST_HTTP_ENCODING_KEEPALIVE_PREFIX = ':http:';
    private const STALE_CACHE_SUFFIX = ':stale:v1';
    private const SCHEMA_NEUTRAL_STALE_CACHE_PREFIX =
        'unified-fpc-schema-neutral-stale:20260907-category-summary-facets-v8:';
    private const DEFAULT_STALE_TTL_SECONDS = 86400;
    /** Align soft-stale window with policy CDN year; hard store uses persist-until-purge. */
    private const MAX_STALE_TTL_SECONDS = 31536000;
    /**
     * Edge HTML TTL is a propagation-safety knob, independent from origin FPC
     * policy TTL. A one-year HTML edge TTL is only safe when every deploy can
     * purge the CDN; without a token a single failed purge pins old HTML for a
     * year. Keep the default short so a missed purge self-heals in minutes.
     */
    private const DEFAULT_FPC_EDGE_MAX_AGE_SECONDS = 300;
    private const MAX_FPC_EDGE_MAX_AGE_SECONDS = 86400;
    /** stable 带默认边缘上限：policy > 3600 的页面边缘最多活一天（purge 失败兜底预算）。 */
    private const DEFAULT_FPC_EDGE_STABLE_CAP_SECONDS = 86400;
    /** short/stable 分界：policy ≤ 该值的页面边缘 TTL 与 policy 精确同步。 */
    private const FPC_EDGE_SHORT_BAND_MAX_POLICY_SECONDS = 3600;
    /**
     * Anonymous storefront Shared store TTL for CachePool.
     * Negative = forever at adapter (CachePool maps <0 → adapter ttl 0).
     * Cleared only by admin purge or Changed purgeUrls (persist-until-purge).
     * Cold-disk path-index remains the durable fallback under memory pressure.
     */
    private const ANONYMOUS_SHARED_STORE_TTL_SECONDS = -1;
    private const DEFAULT_SHARED_STALE_MAX_BODY_BYTES = 1048576;
    private const DEFAULT_PRIVATE_SESSION_TTL_SECONDS = 300;
    private const PROCESS_FPC_TTL_SECONDS = 3600;
    private const PROCESS_FPC_MAX_ITEMS = 16;
    /**
     * Process L1 holds pointer receipts (fpc_body_file) + small metadata, not multi-MB bodies.
     * Shared/html-disk remains authoritative; hydrate on process HIT.
     */
    private const PROCESS_FPC_MAX_BYTES = 524288; // 512 KiB of receipts
    /** Skip process L1 when payload has no disk pointer and inline body exceeds this. */
    private const PROCESS_FPC_INLINE_MAX_BYTES = 65536; // 64 KiB
    private const PROCESS_LOCALIZED_HOMEPAGE_RECEIPT_MAX_ITEMS = 128;

    /** Cookieless `/products` catalog receipts pin Process L1 like homepage. */
    private const PROCESS_CRITICAL_CATALOG_RECEIPT_MAX_ITEMS = 16;
    private const PROCESS_FORMATTED_FPC_MAX_ITEMS = 8;
    /** Formatted HTTP responses must not duplicate multi-MB page bodies in process L1. */
    private const PROCESS_FORMATTED_FPC_MAX_BYTES = 262144; // 256 KiB
    private const FRONTEND_LOGIN_SESSION_POSITIVE_TTL_SECONDS = 1.0;
    private const FRONTEND_LOGIN_SESSION_CACHE_MAX_ITEMS = 1024;
    /** Process bag: gzip demand counters by FPC key — must not grow with every unique URI forever. */
    private const GZIP_DEMAND_CACHE_MAX_ITEMS = 1024;
    private const INTERNAL_HOMEPAGE_RECEIPT_CONTEXT_KEY = 'wls.fpc.internal_homepage_receipt';
    private const DEFAULT_LANG = 'zh_Hans_CN';
    private const DEFAULT_CURRENCY = 'CNY';
    private const VARIANT_PAYLOAD_KEY = 'fpc_variant';
    private const FPC_CACHE_SCHEMA_VERSION = '20260907-category-summary-facets-v8';

    /**
     * @var array<string, bool>
     */
    private const IGNORABLE_QUERY_PARAM_KEYS = [
        '_' => true,
        'ai_perf' => true,
        'browser_perf' => true,
        'codex_perf' => true,
        'fbclid' => true,
        'gbraid' => true,
        'gclid' => true,
        'igshid' => true,
        'mc_cid' => true,
        'mc_eid' => true,
        'msclkid' => true,
        'wbraid' => true,
        'yclid' => true,
    ];

    /**
     * @var list<string>
     */
    private const IGNORABLE_QUERY_PARAM_PREFIXES = [
        'utm_',
        'mtm_',
        'pk_',
        'codex_',
    ];

    /**
     * @var array<string, bool>
     */
    private const EXCLUDED_HEADERS = [
        'content-length' => true,
        'connection' => true,
        'server' => true,
        'x-powered-by' => true,
        'set-cookie' => true,
        'x-weline-fpc' => true,
        'x-frame-options' => true,
        'x-content-type-options' => true,
        'x-xss-protection' => true,
        'content-security-policy' => true,
        'content-security-policy-report-only' => true,
        'access-control-allow-origin' => true,
    ];

    /**
     * Headers below describe the current request, debug probes, worker routing,
     * or transient render/build stages. They must never be replayed from FPC.
     *
     * @var list<string>
     */
    private const EXCLUDED_HEADER_PREFIXES = [
        'x-wls-',
        'x-weline-account-',
        'x-weline-debug-',
        'x-weline-layout-',
        'x-weline-request-',
        'x-weline-route-',
    ];

    /**
     * Request-scoped FPC memo keys (stored in RequestContext storage, so
     * RequestContext::init() clears them every request; see also
     * clearRequestMemos() — invoked by clearProcessCache() and the Framework
     * request_resetter capability for belt-and-braces request isolation).
     */
    private const MEMO_RAW_FULL_URI = 'fpc.memo.raw_full_uri.v1';
    private const MEMO_CACHE_KEY_FULL_URI = 'fpc.memo.cache_key_full_uri.v1';
    private const MEMO_CURRENT_VARIANT = 'fpc.memo.current_variant.v1';
    private const MEMO_EFFECTIVE_FPC_POLICY = 'fpc.memo.effective_policy.v1';
    private const MEMO_QUERY_ALLOWLIST = 'fpc.memo.query_allowlist.v1';
    private const MEMO_FPC_SNAPSHOT = 'fpc.memo.fpc_snapshot.v1';
    private const MEMO_SAME_ORIGIN_HOSTS = 'fpc.memo.same_origin_hosts.v1';

    private ?CacheManager $cacheManager;
    private ?CachePoolInterface $cachePool;
    private bool $cachePoolInjected = false;
    private ?NamespaceKeyDecorator $namespaceKeyDecorator;
    private ?RuntimeProviderResolver $runtimeProviderResolver;
    private ?StorefrontCacheKeyContextResolver $storefrontCacheKeyContextResolver;
    private ?RuntimeProviderResolution $storefrontProviderResolution = null;

    /** @var array<string, array<string, mixed>> */
    private static array $processFpcPayloadCache = [];

    /** @var array<string, float> */
    private static array $processFpcPayloadExpiresAt = [];

    /** @var array<string, int> */
    private static array $processFpcPayloadBytes = [];

    private static int $processFpcPayloadTotalBytes = 0;

    /** @var array<string, array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}> */
    private static array $processLocalizedHomepageReceipts = [];

    /**
     * Fingerprint pairs this process actually published for a homepage receipt
     * cache key. Previous-generation soft-serve is continuity for our own past
     * publication only; anything else is a forged receipt and must fail closed.
     *
     * @var array<string, array<string, true>>
     */
    private static array $processHomepageReceiptFingerprints = [];

    private const PROCESS_HOMEPAGE_FINGERPRINT_LEDGER_MAX_CACHE_KEYS = 256;
    private const PROCESS_HOMEPAGE_FINGERPRINT_LEDGER_MAX_FINGERPRINTS = 4;

    /** @var array<string, array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}> */
    private static array $processCriticalCatalogReceipts = [];

    /** @var array<string, string> */
    private static array $processFormattedFpcCache = [];

    /** @var array<string, float> */
    private static array $processFormattedFpcExpiresAt = [];

    /** @var array<string, int> */
    private static array $processFormattedFpcBytes = [];

    private static int $processFormattedFpcTotalBytes = 0;

    /** @var array<string, bool> */
    private static array $frontendLoginSessionCache = [];

    /** @var array<string, float> */
    private static array $frontendLoginSessionCacheExpiresAt = [];

    /**
     * Process-local gzip demand meter per FPC payload key.
     * Counts gzip serves; when the windowed count is high we materialize gzip,
     * and when demand goes idle we drop it again (br stays the compressed authority).
     *
     * @var array<string, array{count:int,window_start:float,last_at:float}>
     */
    private static array $gzipDemandByCacheKey = [];

    /**
     * FPC 争用结局计数（hit/stale-hit/miss/wait/wait-hit/timeout/takeover/
     * render-fallback/bypass）。进程内聚合，供 contentionMetricsSnapshot()
     * 输出；跨进程汇总由 RouterPerf 行（fpc 结局 + fpc_wait_ms）承载。
     *
     * @var array<string, int>
     */
    private static array $contentionCounters = [];

    /** @var list<float> */
    private static array $contentionWaitSamples = [];

    /**
     * 当前 Fiber 持有的构建租约（用于长构建期间续租心跳）。
     *
     * @var \WeakMap<\Fiber, array{owner:self, lock:array, at:float}>|null
     */
    private static ?\WeakMap $activeBuildLocks = null;

    private static bool $buildLockFiberHooksRegistered = false;

    /** 无原子适配器时的进程内渲染许可计数（弱化形态：仅本 worker 生效）。 @var array<string,int> */
    private static array $processRenderPermits = [];

    public function __construct(
        ?CacheManager $cacheManager = null,
        ?CachePoolInterface $cachePool = null,
        ?NamespaceGenerationRepository $namespaceGenerationRepository = null,
        ?NamespaceKeyDecorator $namespaceKeyDecorator = null,
        ?NamespacePath $namespacePath = null,
        ?RuntimeProviderResolver $runtimeProviderResolver = null,
        ?StorefrontCacheKeyContextResolver $storefrontCacheKeyContextResolver = null,
    ) {
        $this->cacheManager = $cacheManager;
        $this->cachePool = $cachePool;
        $this->cachePoolInjected = $cachePool !== null;
        $this->namespaceKeyDecorator = $namespaceKeyDecorator;
        $this->runtimeProviderResolver = $runtimeProviderResolver;
        $this->storefrontCacheKeyContextResolver = $storefrontCacheKeyContextResolver
            ?? ($namespaceGenerationRepository instanceof NamespaceGenerationRepository
                && $namespacePath instanceof NamespacePath
                ? new StorefrontCacheKeyContextResolver($namespaceGenerationRepository, $namespacePath)
                : null);
    }

    /**
     * Read a cached response.
     *
     * `$gateChecked` lets a caller that has already run
     * {@see self::canServeCachedResponse()} for this request skip the repeat.
     * The gate is a pure function of request state, but it costs 0.2–0.5 ms per
     * call, and the storefront fast path ran it three times per request (once in
     * App, then inside each of the two getCachedResponse probes).
     */
    public function getCachedResponse(
        string $method = 'GET',
        bool $processOnly = false,
        bool $gateChecked = false,
    ): ?Response {
        if (!$gateChecked && !$this->canServeCachedResponse($method)) {
            return null;
        }

        $response = $this->getUnifiedCachedResponse($method, $processOnly);
        if ($response !== null) {
            return $this->markCacheHit($response);
        }

        // processOnly probes are expected to miss when L1 is cold; App falls
        // back to a shared read. Skip shared-hit diagnostics for that path.
        if ($processOnly) {
            return null;
        }

        return null;
    }

    /**
     * @return array{driver:string,key:string,token?:string,handle?:resource}|null
     */
    public function acquireBuildLock(string $method = 'GET'): ?array
    {
        if (!$this->canBuildCachedResponse($method)) {
            FpcDiag::event('fpc_lock', ['acquired' => false, 'reason' => 'can_build_cached_response_false']);

            return null;
        }

        $method = $this->normalizeBuildMethod($method);
        $fullUri = $this->getCacheKeyFullUri();
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            FpcDiag::event('fpc_lock', ['acquired' => false, 'reason' => 'invalid_full_page_cache_key']);

            return null;
        }

        $lockKey = $this->getBuildLockKey($method);
        // The shared-state backend currently applies TTL at namespace scope.
        // Keeping the short-lived build lock in cache:router would let the
        // one-second release tombstone expire every route/FPC entry in that
        // namespace. Isolate locks in the dedicated single-flight pool so
        // cache payload lifetime can never be shortened by lock lifecycle.
        // D-FW-21：发布在途与锁占用同义拒绝（adapter 与 file-lock fallback 两路
        // 同闸——标记读写本身已做 adapter/pool 双层路由）。没有这道闸，锁释放 →
        // 发布完成的窗口内 follower 必然获锁成为重复重建者（Path D，生产
        // build_lock ≈ publish 计数实证），grace/单飞全链形同虚设。
        if ($this->isPublishInFlight($method)) {
            FpcDiag::event('fpc_lock', [
                'acquired' => false,
                'reason' => 'publish_in_flight',
            ], static fn(): array => ['key_sha' => \substr(\sha1($lockKey), 0, 12)]);

            return null;
        }
        $adapter = $this->resolveAtomicCacheAdapter('single_flight');
        if ($adapter !== null) {
            $token = $this->generateLockToken();
            if ($adapter->compareAndSet($lockKey, null, $token, self::LOCK_TTL_SECONDS)) {
                $this->canonicalizeCurrentRequestForCacheBuild();
                FpcDiag::event('fpc_lock', [
                    'acquired' => true,
                    'driver' => 'shared',
                    'adapter' => \get_class($adapter),
                ], static fn(): array => ['key_sha' => \substr(\sha1($lockKey), 0, 12)]);

                $lock = [
                    'driver' => 'shared',
                    'key' => $lockKey,
                    'token' => $token,
                ];
                $this->rememberActiveBuildLock($lock);

                return $lock;
            }

            FpcDiag::event('fpc_lock', [
                'acquired' => false,
                'reason' => 'shared_lock_busy',
                'adapter' => \get_class($adapter),
            ], static fn(): array => ['key_sha' => \substr(\sha1($lockKey), 0, 12)]);

            return null;
        }

        $handle = $this->acquireFileLock($lockKey);
        if ($handle === null) {
            FpcDiag::event('fpc_lock', [
                'acquired' => false,
                'reason' => 'file_lock_busy',
            ], static fn(): array => ['key_sha' => \substr(\sha1($lockKey), 0, 12)]);

            return null;
        }

        $this->canonicalizeCurrentRequestForCacheBuild();
        $lock = [
            'driver' => 'file',
            'key' => $lockKey,
            'handle' => $handle,
        ];
        $this->rememberActiveBuildLock($lock);

        return $lock;
    }

    public function waitForPublishedResponse(string $method = 'GET', int $timeoutMs = self::LOCK_WAIT_TIMEOUT_MS): ?Response
    {
        // No peer-wait (2026-11-04, user decision: no request-path locks or waits).
        //
        // This used to poll the shared FPC every 20ms (backing off to 500ms) until
        // `fpc_build_wait_timeout_ms` — capped at 60s — elapsed, burning a whole
        // Worker fibre on the hope that some other Worker would publish. Measured
        // on changanhanfu: `/id_ID/search?q=Layanan+pelanggan` spent 143,006ms
        // inside one request while `storefront.cache.builder` accounted for only
        // 61,989ms of it, and all four Workers sat at `active_requests=4` so the
        // site answered curl with 15s timeouts.
        //
        // A follower that misses now reads whatever is published *right now* and
        // otherwise renders for itself. Duplicate SSR beats a parked Worker: the
        // Worker is the scarce resource, and Nginx/client give up long before 60s.
        unset($timeoutMs);

        return $this->getCachedResponse($method, false) ?? $this->getStaleCachedResponse($method);
    }

    /**
     * A2 有界 grace-wait：只在发布宽限路径使用的有界轮询读取。
     *
     * 与 no-peer-wait 决策（2026-11-04）不冲突——该决策消灭的是**无条件**
     * peer-wait（任何 follower 原地自旋最高 60s）。本方法只服务显式配置的
     * grace 窗口（默认 10s、硬上限 15s），且调用点保证「锁被 peer 占有且
     * 无任何陈旧副本可服务」才进入：此时等待的代价是一个有界 fiber 挂起
     * （SchedulerSystem::usleep 在 WLS 下让出 worker 不阻塞其它 fiber），
     * 收益是避开一次 503+meta-refresh 全量重试（实测放大 ~8 次/25s 窗口）。
     *
     * 轮询只认**新鲜发布**（getCachedResponse）——陈旧副本在进入 grace 前
     * 已被 soft-serve 层覆盖；peer 死亡立即退出，让调用方接管重建而不是
     * 陪跑到死线。D-FW-21 起 busy = 锁占用 ∪ 发布在途标记（isBuildLockHeld
     * 合并判定）：锁释放后发布 drain 仍在执行时 busy 保持 true，宽限不再
     * 被锁释放截断（这是 grace 结构性死亡的根因修复）；锁与标记同时缺席
     * 才是真死亡——无人构建也无人发布，立即交还重建权。
     */
    public function pollForPublishedResponse(string $method = 'GET', int $timeoutMs = 10000): ?Response
    {
        return $this->pollForPublishedResponseOrBuildLock($method, $timeoutMs, false)['response'];
    }

    /**
     * 有界等待发布，同时允许等待者在租约过期后**接手构建**（single-flight
     * 锁交接）。
     *
     * 与 no-peer-wait（2026-11-04）不冲突：只在调用点显式要求宽限时进入，
     * 最长 15s，且每轮都先检查「是否已有发布 / 锁是否仍被占用」。退避是指数
     * 增长 + 全抖动（50ms→500ms 上限），避免所有 follower 同刻重试；租约
     * （锁 TTL / publish-in-flight TTL）过期后，恰好一个等待者能 CAS 到锁，
     * 其余继续等待或走 stale/fallback。绝不做无界等待。
     *
     * @return array{response:?Response,lock:?array,outcome:string,waited_ms:float}
     */
    public function pollForPublishedResponseOrBuildLock(
        string $method = 'GET',
        int $timeoutMs = 10000,
        bool $canBuild = true,
    ): array {
        $method = $this->normalizeBuildMethod($method);
        $budgetMs = \max(500, \min(15000, $timeoutMs));
        $deadline = \microtime(true) + ($budgetMs / 1000);
        $startedAt = \microtime(true);
        $sawBusy = $this->isBuildLockBusy($method);

        // 进入前先读一次：多数情况是发布恰好已完成，一次读直接命中零等待。
        $response = $this->getCachedResponse($method);
        if ($response !== null) {
            $waitedMs = (\microtime(true) - $startedAt) * 1000;
            self::recordContention('wait', $waitedMs);
            self::recordContention('wait_hit');

            return ['response' => $response, 'lock' => null, 'outcome' => 'wait_hit', 'waited_ms' => \round($waitedMs, 2)];
        }

        $attempt = 0;
        while (true) {
            if ($canBuild) {
                $lock = $this->acquireBuildLock($method);
                if ($lock !== null) {
                    // 获锁后再读一次：发布可能刚好落盘，别做冗余重建。
                    $response = $this->getCachedResponse($method);
                    $waitedMs = (\microtime(true) - $startedAt) * 1000;
                    self::recordContention('wait', $waitedMs);
                    if ($response !== null) {
                        $this->releaseBuildLock($lock);
                        self::recordContention('wait_hit');

                        return ['response' => $response, 'lock' => null, 'outcome' => 'wait_hit', 'waited_ms' => \round($waitedMs, 2)];
                    }
                    $outcome = $sawBusy ? 'takeover' : 'build_lock';
                    self::recordContention($outcome);

                    return ['response' => null, 'lock' => $lock, 'outcome' => $outcome, 'waited_ms' => \round($waitedMs, 2)];
                }
                // 获锁失败也可能因为锁刚好易手：把 busy 观测记进 takeover 判定。
                $sawBusy = $sawBusy || $this->isBuildLockBusy($method);
            }

            // 锁与发布标记同时缺席 = 构建者真死亡：立即交还重建权，不陪跑。
            if (!$this->isBuildLockBusy($method)) {
                $waitedMs = (\microtime(true) - $startedAt) * 1000;
                self::recordContention('wait', $waitedMs);
                self::recordContention('peer_dead');

                return ['response' => null, 'lock' => null, 'outcome' => 'peer_dead', 'waited_ms' => \round($waitedMs, 2)];
            }

            if (\microtime(true) >= $deadline) {
                $waitedMs = (\microtime(true) - $startedAt) * 1000;
                self::recordContention('wait', $waitedMs);
                self::recordContention('wait_timeout');

                return ['response' => null, 'lock' => null, 'outcome' => 'wait_timeout', 'waited_ms' => \round($waitedMs, 2)];
            }

            SchedulerSystem::usleep(self::nextPollDelayMs($attempt++) * 1000);
            $response = $this->getCachedResponse($method);
            if ($response !== null) {
                $waitedMs = (\microtime(true) - $startedAt) * 1000;
                self::recordContention('wait', $waitedMs);
                self::recordContention('wait_hit');

                return ['response' => $response, 'lock' => null, 'outcome' => 'wait_hit', 'waited_ms' => \round($waitedMs, 2)];
            }
        }
    }

    /**
     * 指数退避 + 全抖动：base 50ms 起翻倍、500ms 封顶，实际值落在
     * [base/2, base] 区间。抖动避免所有 follower 同刻醒来造成惊群。
     */
    public static function nextPollDelayMs(int $attempt): int
    {
        $attempt = \max(0, $attempt);
        $base = \min(500, 50 * (2 ** \min($attempt, 4)));
        $floor = \max(1, (int)\ceil($base / 2));
        try {
            return \random_int($floor, $base);
        } catch (\Throwable) {
            return $base;
        }
    }

    /**
     * A cacheable follower may build only after it owns the shared lock. A
     * timed-out read must not fall through into a second full-page render.
     *
     * @return array{response:?Response,lock:?array}
     */
    public function waitForPublishedResponseOrBuildLock(
        string $method = 'GET',
        int $timeoutMs = self::LOCK_WAIT_TIMEOUT_MS,
    ): array {
        // No peer-wait (2026-11-04, user decision: no request-path locks or waits).
        //
        // Previously this looped: read shared FPC, try the build lock, sleep 20ms
        // doubling to 500ms, until the deadline. Under crawl load every follower
        // burned a fibre for the whole budget and still fell through to SSR.
        // Now: one shared read, one non-blocking lock attempt, then hand back
        // "no response, no lock" so the caller renders immediately.
        unset($timeoutMs);
        $method = $this->normalizeBuildMethod($method);

        $response = $this->getCachedResponse($method);
        if ($response !== null) {
            return ['response' => $response, 'lock' => null];
        }

        $lock = $this->acquireBuildLock($method);
        if ($lock !== null) {
            // A publisher may have landed its result between the read and
            // the lock handoff. Prefer that result over a redundant build.
            $response = $this->getCachedResponse($method);
            if ($response !== null) {
                $this->releaseBuildLock($lock);

                return ['response' => $response, 'lock' => null];
            }

            return ['response' => null, 'lock' => $lock];
        }

        return ['response' => null, 'lock' => null];
    }

    /**
     * Whether another Worker currently holds the per-URI single-flight build lock.
     * Followers use this to decide whether a publish-only grace wait is worthwhile.
     */
    public function isBuildLockBusy(string $method = 'GET'): bool
    {
        return $this->isBuildLockHeld($this->normalizeBuildMethod($method));
    }

    private function isBuildLockHeld(string $method): bool
    {
        try {
            $lockKey = $this->getBuildLockKey($method);
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            if ($adapter !== null && \method_exists($adapter, 'get')) {
                $value = $adapter->get($lockKey);
                if ($value !== null && $value !== false && $value !== '') {
                    return true;
                }
                // D-FW-21：发布在途标记与锁等义——busy = build-or-publish in flight。
                // 锁在 route() return 前的 finally 即释放，publish 异步 drain 在释放
                // 之后才执行；没有这条合并，grace 命中窗口（published AND busy）
                // 逻辑上不存在，wait_hit 永零行。
                return $this->isPublishInFlight($method);
            }

            // D-FW-21b：无原子适配器时 acquireBuildLock 走文件锁（flock 于
            // VAR_DIR/cache/router-fpc-locks/<sha256>.lock），busy 探测必须同源
            // ——旧实现读 single_flight 池里从不存在的锁键副本（flock 路径从不
            // 写池），busy 恒 false：grace 进入条件（lockBusy）永不成立、
            // follower 全部 wait_miss 私建、宽限机制在生产形同虚设。生产实证：
            // 池适配器 FileAdapter 非原子（hijack_exempt 豁免 wls_memory 劫持的
            // 代价），6 并发探针 follower fpc_probe_ms 全部 <100ms（未进宽限）。
            if ($this->isBuildFileLockHeld($lockKey)) {
                return true;
            }
            return $this->isPublishInFlight($method);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * D-FW-21b：文件锁 busy 探测——对同一锁文件做非阻塞排他试锁。
     *
     * 试锁失败（EWOULDBLOCK）= 有持有者（本进程或跨进程 flock 互斥语义一致，
     * 生产 ext4 自检实证跨进程与同窗双描述符均正确互斥）；成功 = 无锁占用，
     * 立即释放归还。与 acquireFileLock 同路径同文件名派生（sha256 of lockKey），
     * 否则探测与持锁不是同一把锁。
     *
     * 竞态声明：文件从不删除（cleanup 未发现 unlink 路径），不存在 unlink/
     * recreate 的 inode 分叉；若未来引入锁文件清理，本探测退化为「偶发 false」
     * （follower 错过一次宽限， fallback 行为不劣于现状），不致错判 busy=true。
     */
    private function isBuildFileLockHeld(string $lockKey): bool
    {
        $lockDir = VAR_DIR . 'cache' . \DIRECTORY_SEPARATOR . 'router-fpc-locks';
        $lockFile = $lockDir . \DIRECTORY_SEPARATOR . \hash('sha256', $lockKey) . '.lock';
        if (!\is_file($lockFile)) {
            return false;
        }
        $handle = @\fopen($lockFile, 'c+');
        if ($handle === false) {
            return false;
        }
        $acquired = @\flock($handle, \LOCK_EX | \LOCK_NB);
        if ($acquired) {
            @\flock($handle, \LOCK_UN);
        }
        @\fclose($handle);

        return !$acquired;
    }

    /**
     * D-FW-21：写入/刷新 publish-in-flight 标记。
     *
     * 两个写入点：1) Core 入队 publish 任务前（覆盖入队 → drain 启动的间隔）；
     * 2) publishResponse 入口（覆盖 drain 启动后的整个发布执行，兼作 TTL 刷新）。
     * 幂等覆盖写——重复写无害；值无语义，presence-only。
     */
    public function markPublishInFlight(string $method = 'GET', ?string $fence = null): bool
    {
        $value = $fence ?? '1';
        try {
            $key = $this->getPublishInFlightKey($method);
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            if ($adapter !== null) {
                if ($adapter->compareAndSet($key, null, $value, self::PUBLISH_IN_FLIGHT_TTL_SECONDS)) {
                    return true;
                }
                // 已有标记：只有同一 fence 才能刷新 TTL；不同 fence = 已被更年轻的
                // 构建者接管，迟到者不得覆盖（fencing token）。
                return $adapter->compareAndSet($key, $value, $value, self::PUBLISH_IN_FLIGHT_TTL_SECONDS);
            }
            $pool = $this->cacheManager()->pool('single_flight');
            $current = $pool->get($key);
            if ($current !== null && $current !== false && $current !== '' && (string)$current !== $value) {
                return false;
            }

            return (bool)$pool->set($key, $value, self::PUBLISH_IN_FLIGHT_TTL_SECONDS);
        } catch (\Throwable) {
            // 标记是加速优化——写入失败绝不能打挂请求或发布主链。
            return false;
        }
    }

    /**
     * D-FW-21：清除 publish-in-flight 标记（publishResponse finally——成功失败都清：
     * 失败发布不得毒害后续 follower 宽限；锁此刻本已释放，follower 应接管重建）。
     */
    public function clearPublishInFlight(string $method = 'GET', ?string $fence = null): void
    {
        try {
            $key = $this->getPublishInFlightKey($method);
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            if ($fence === null) {
                if ($adapter !== null) {
                    $adapter->delete($key);

                    return;
                }
                $this->cacheManager()->pool('single_flight')->delete($key);

                return;
            }
            // 带 fence 的清除：只清自己的标记，绝不误删接管者的标记。
            if ($adapter !== null) {
                $adapter->compareAndSet($key, $fence, null, 1);

                return;
            }
            $pool = $this->cacheManager()->pool('single_flight');
            $current = $pool->get($key);
            if ($current !== null && $current !== false && $current !== '' && (string)$current === $fence) {
                $pool->delete($key);
            }
        } catch (\Throwable) {
            // 清除失败由 TTL 兜底（≤60s 自然过期），不得抛出。
        }
    }

    /**
     * 标记是否仍属于该 fencing token（迟到发布者在写缓存前必须复核）。
     */
    public function isPublishInFlightOwnedBy(string $method, string $fence): bool
    {
        try {
            $key = $this->getPublishInFlightKey($method);
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            $value = $adapter !== null && \method_exists($adapter, 'get')
                ? $adapter->get($key)
                : $this->cacheManager()->pool('single_flight')->get($key);

            return $value !== null && $value !== false && $value !== '' && (string)$value === $fence;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * D-FW-21：本 URI+变体+方法是否有发布在途（入队待 drain 或 publishResponse 执行中）。
     * 公开给 follower 侧死亡判别用：lock-free + marker-absent = 无人构建无人发布，
     * 立即接管重建；lock-free + marker-present = 发布在途，宽限等待。
     */
    public function isPublishInFlight(string $method = 'GET'): bool
    {
        try {
            $key = $this->getPublishInFlightKey($method);
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            if ($adapter !== null && \method_exists($adapter, 'get')) {
                $value = $adapter->get($key);
                return $value !== null && $value !== false && $value !== '';
            }
            $value = $this->cacheManager()->pool('single_flight')->get($key);
            return $value !== null && $value !== false && $value !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    private function internalStorefrontWarmupMode(): bool
    {
        $contextServer = Context::getCurrent()?->server();
        $value = \is_array($contextServer) && \array_key_exists('WLS_INTERNAL_STOREFRONT_WARMUP', $contextServer)
            ? $contextServer['WLS_INTERNAL_STOREFRONT_WARMUP']
            : WelineEnv::server('WLS_INTERNAL_STOREFRONT_WARMUP', null);

        return \is_scalar($value)
            && \in_array(\strtolower(\trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array{driver:string,key:string,token?:string,handle?:resource}|null $lock
     */
    public function releaseBuildLock(?array $lock): void
    {
        if ($lock === null) {
            return;
        }

        $this->forgetActiveBuildLock($lock);
        $this->releaseSharedBuildLock($lock);
    }

    /**
     * 租约续租（心跳）：CAS 锁形态下以 token→token 重写 TTL，fencing token
     * 不变，只有仍持有该 token 的构建者能续租；flock 形态租约随进程存亡，
     * 无需续租。
     */
    public function refreshBuildLock(?array $lock): bool
    {
        if ($lock === null) {
            return false;
        }
        if (($lock['driver'] ?? '') !== 'shared') {
            return true;
        }
        $adapter = $this->resolveAtomicCacheAdapter('single_flight');
        $key = (string)($lock['key'] ?? '');
        $token = (string)($lock['token'] ?? '');
        if ($adapter === null || $key === '' || $token === '') {
            return false;
        }
        try {
            return $adapter->compareAndSet($key, $token, $token, self::LOCK_TTL_SECONDS);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function fiberHoldsActiveBuildLock(\Fiber $fiber): bool
    {
        return self::$activeBuildLocks !== null && isset(self::$activeBuildLocks[$fiber]);
    }

    /**
     * Tear down leftover build leases for a terminated Fiber.
     * WeakMap drop alone would forget the token and leave the shared lock busy until TTL.
     */
    public static function releaseActiveBuildLockForFiber(\Fiber $fiber): void
    {
        if (self::$activeBuildLocks === null || !isset(self::$activeBuildLocks[$fiber])) {
            return;
        }
        $entry = self::$activeBuildLocks[$fiber];
        unset(self::$activeBuildLocks[$fiber]);
        \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberMustComplete($fiber);
        $owner = \is_array($entry) ? ($entry['owner'] ?? null) : null;
        $lock = \is_array($entry) ? ($entry['lock'] ?? null) : null;
        if ($owner instanceof self && \is_array($lock)) {
            $owner->releaseSharedBuildLock($lock);
        }
    }

    private function rememberActiveBuildLock(array $lock): void
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber) {
            return;
        }
        self::registerBuildLockFiberHooks();
        self::$activeBuildLocks ??= FiberTeardown::registerStore(new \WeakMap());
        self::$activeBuildLocks[$fiber] = ['owner' => $this, 'lock' => $lock, 'at' => \microtime(true)];
        \Weline\Framework\Runtime\SchedulerSystem::markFiberMustComplete($fiber);
    }

    private function forgetActiveBuildLock(array $lock): void
    {
        unset($lock);
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber || self::$activeBuildLocks === null) {
            return;
        }
        unset(self::$activeBuildLocks[$fiber]);
        \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberMustComplete($fiber);
    }

    private static function registerBuildLockFiberHooks(): void
    {
        if (self::$buildLockFiberHooksRegistered) {
            return;
        }
        self::$buildLockFiberHooksRegistered = true;
        FiberTeardown::registerReleaser(static function (\Fiber $fiber): void {
            self::releaseActiveBuildLockForFiber($fiber);
        });
    }

    /**
     * @param array{driver:string,key:string,token?:string,handle?:resource} $lock
     */
    private function releaseSharedBuildLock(array $lock): void
    {
        if (($lock['driver'] ?? '') === 'shared') {
            $adapter = $this->resolveAtomicCacheAdapter('single_flight');
            $token = (string)($lock['token'] ?? '');
            $key = (string)($lock['key'] ?? '');
            if ($adapter !== null && $token !== '' && $key !== '') {
                $adapter->compareAndSet($key, $token, null, 1);
            }

            return;
        }

        $handle = $lock['handle'] ?? null;
        if (\is_resource($handle)) {
            @\flock($handle, \LOCK_UN);
            @\fclose($handle);
        }
    }

    private static function heartbeatActiveBuildLock(): void
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber || self::$activeBuildLocks === null) {
            return;
        }
        $entry = self::$activeBuildLocks[$fiber] ?? null;
        if (!\is_array($entry)) {
            return;
        }
        $now = \microtime(true);
        if (($now - (float)($entry['at'] ?? 0.0)) < self::LEASE_HEARTBEAT_INTERVAL_SECONDS) {
            return;
        }
        $owner = $entry['owner'] ?? null;
        $lock = $entry['lock'] ?? null;
        if ($owner instanceof self && \is_array($lock) && $owner->refreshBuildLock($lock)) {
            self::$activeBuildLocks[$fiber] = ['owner' => $owner, 'lock' => $lock, 'at' => $now];
        }
    }

    /**
     * @param string|null $fence 构建租约的 fencing token：迟到发布者（租约已过期
     *        并被接管）在写缓存前会被拒绝，绝不覆盖新代内容。
     */
    public function publishResponse(
        Response $response,
        string $url,
        array $rule,
        array $router,
        array $generatedParams,
        string $method = 'GET',
        ?string $fence = null
    ): void {
        $method = $this->normalizeBuildMethod($method);
        // 异步发布（PostResponseTaskQueue，Scope 模式）在请求上下文清理后执行：
        // getRawFullUri()/getCacheKeyFullUri() 的冻结分支与 fallback 均已失效（engine identity /
        // $_SERVER 被复位，残留主线程上一请求的 '/' 身份 → 发布键与读侧键不一致，T5.0b 实测）。
        // 调用方闭包携带的 $url 才是本次发布的唯一身份：强制回写（覆盖残留），保证发布与入队同一身份。
        if ($url !== '') {
            try {
                RequestContext::set('fpc.engine_identity_url', $url);
                RequestContext::remove(self::MEMO_RAW_FULL_URI);
                RequestContext::remove(self::MEMO_CACHE_KEY_FULL_URI);
                \Weline\Framework\Env\WelineEnv::set('full_request_uri', $url, 'FPC async publish identity');
                \Weline\Framework\Env\WelineEnv::setServer('REQUEST_URI', (string)(\parse_url($url, PHP_URL_PATH) ?: '/'), 'FPC async publish identity');
            } catch (\Throwable) {
                // RequestContext may be unavailable; re-check below will fail-closed.
            }
        }
        // D-FW-21：drain 启动即写入/刷新发布在途标记——覆盖整个发布执行（TTL 自
        // 此处起算，正常发布秒级完成，远低于 60s 兜底）。Core 入队点的标记覆盖
        // 「入队 → drain 启动」间隔；两点合起来发布全程无标记真空。身份回写必须
        // 先于标记——标记键由 getCacheKeyFullUri() 派生，与发布键同一身份。
        if (!$this->markPublishInFlight($method, $fence)) {
            // 更年轻的构建者已接管该租约：迟到发布直接放弃，缓存保持新代内容。
            self::recordContention('publish_fenced_out');

            return;
        }
        try {
            $this->executePublishResponse($response, $method);
        } finally {
            // 成功失败都清：失败发布不得毒害 follower 宽限（锁此刻本已释放，
            // follower 应立即接管重建而非陪跑）。清除失败由 TTL 兜底自愈。
            // 带 fence 清除只删自己的标记，绝不误删接管者。
            $this->clearPublishInFlight($method, $fence);
        }
    }

    /**
     * publishResponse 主体。发布在途标记的生命周期由外层 wrapper 持有（D-FW-21）
     * ——本方法内所有早退路径（canPublishResponse 拒绝/空 body/admission 拒绝/
     * 污染 SEO URL）都必须解除标记，不得在此复制标记逻辑。
     *
     * $rule/$router/$generatedParams 不参与发布主体：发布身份完全由调用方
     * 传入的 $url 经身份回写承载（见 wrapper 注释）。
     */
    private function executePublishResponse(
        Response $response,
        string $method
    ): void {
        if (!$this->canPublishResponse($response, $method)) {
            return;
        }

        $variant = null;
        if ($this->isFrontendResponseCacheAllowed($method)) {
            $variant = $this->buildCurrentFpcVariant();
            if (ResponseObservabilityPolicy::performanceBreakdownEnabled()) {
                $response->setHeader('X-Wls-Performance-Fpc-Variant', $this->variantDebugToken($variant));
            }
            $this->ensureVaryHeader($response, 'Cookie');
        }

        $fullUri = $this->getCacheKeyFullUri();
        $body = $response->getBody();
        try {
            $policyService = new SecurityHeaderPolicyService();
            // 仅 HTML 文档走 meta CSP；JSON/二进制禁止改写正文（曾污染 shipping region API）
            $publishContentType = $response->getHeader('Content-Type');
            if (\is_array($publishContentType)) {
                $publishContentType = \implode(',', \array_map('strval', $publishContentType));
            }
            $publishContentType = \strtolower((string)$publishContentType);
            $publishLooksHtml = \str_contains($publishContentType, 'text/html')
                || \str_contains($publishContentType, 'application/xhtml');
            if ($policyService->isMetaDelivery() && $publishLooksHtml) {
                $withCsp = $policyService->ensureDocumentCspMeta($body);
                if ($withCsp !== $body) {
                    $body = $withCsp;
                    $response->setBody($body);
                }
            }
        } catch (\Throwable) {
            // Publishing must not fail because CSP decoration threw.
        }
        if ($body === '' || !KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return;
        }
        if ($this->bodyContainsIgnorableHtmlUrlQuery($body) || $this->bodyContainsRawIgnorableRequestQuery($body)) {
            $this->logFpcWarning('skip publish polluted seo url', [
                'cache_key_full_uri' => $fullUri,
                'raw_full_uri' => $this->getRawFullUri(),
                'method' => $method,
            ]);
            return;
        }
        $healedBody = \Weline\Framework\View\Helper\HtmlCacheAdmission::healStorefrontProductCardCss($body);
        if ($healedBody !== $body) {
            $body = $healedBody;
            $response->setBody($body);
            $this->logFpcWarning('healed product-card css before publish', [
                'cache_key_full_uri' => $fullUri,
                'raw_full_uri' => $this->getRawFullUri(),
                'method' => $method,
            ]);
        }
        // 与 FpcHtmlDiskStore::publish 同一契约：烘焙前把字面 /static/ 资产 URL
        // 按代次改写。否则命中路径绕过 normalizeOutput，直接回放未重写字面 → 404。
        if (\str_contains($body, '/static/')) {
            $body = \Weline\Framework\Deploy\StaticAssetHtmlRewriter::rewrite($body);
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
            $this->logFpcWarning('skip publish html cache admission rejected', [
                'cache_key_full_uri' => $fullUri,
                'raw_full_uri' => $this->getRawFullUri(),
                'method' => $method,
            ]);
            return;
        }
        // D-FW-39 写池闸：结构性残缺文档（fiber 输出缓冲漏块碎尸——无 <html>/<body>
        // 开标签或无 </html> 闭标签）拒绝入池。admit() 只做 title/CSS 启发式，碎尸
        // 可轻易穿过；html-disk 的 admitDocument 管不到 process/shared 池路径。
        // 渲染中断语义由此闸承载：capture 层无法识别的「捕获正常结束而字节被偷」
        // 形态，在入池前一刻被结构判据拦截，残缺响应永不成毒叶。
        $structureIssue = \Weline\Framework\View\Helper\HtmlCacheAdmission::documentStructureIssue($body);
        if ($structureIssue !== '') {
            $this->logFpcWarning('skip publish incomplete document structure', [
                'issue' => $structureIssue,
                'cache_key_full_uri' => $fullUri,
                'raw_full_uri' => $this->getRawFullUri(),
                'method' => $method,
            ]);
            return;
        }

        if ($variant === null) {
            $variant = $this->buildCurrentFpcVariant();
            if (ResponseObservabilityPolicy::performanceBreakdownEnabled()) {
                $response->setHeader('X-Wls-Performance-Fpc-Variant', $this->variantDebugToken($variant));
            }
            $this->ensureVaryHeader($response, 'Cookie');
        }

        self::cooperativeBuildYield();
        // This key is owned exclusively by the response FPC. Route, rule and
        // generated-parameter caches have independent keys in Router\Core and
        // are never consumed while serving an FPC hit. Duplicating those data
        // structures here made a small homepage response exceed the bounded
        // shared-memory frame (1.6MB on Windows), delaying startup and leaving
        // followers without a publishable homepage. Keep the shared response
        // payload compact and let the dedicated route caches own route data.
        $payload = [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => $body,
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => $this->sanitizeHeaders($response->getHeaders()),
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => $response->getStatusCode(),
            self::VARIANT_PAYLOAD_KEY => $variant,
            self::UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY => true,
        ];

        self::cooperativeBuildYield();
        // When brotli is available, br is the authoritative body. Gzip is
        // demand-materialized only after enough gzip clients hit the transcoder.
        // Without brotli, plaintext remains authoritative (fail-open compatibility).
        $brotliBody = $this->buildCachedBrotliBody($body);
        if ($brotliBody !== null) {
            $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($brotliBody);
        }

        $isPrivateSession = $this->privateSessionTokenFromVariant($variant) !== '';
        $ttl = $isPrivateSession
            ? $this->privateSessionFpcTtlSeconds()
            : $this->effectiveFpcPolicy($fullUri)['ttl'];
        // Anonymous storefront: Shared store TTL=0 (persist until purge). Soft
        // freshness for CDN/edge still uses policy_ttl / fpc_expires_at.
        $storeTtl = $isPrivateSession ? $ttl : self::ANONYMOUS_SHARED_STORE_TTL_SECONDS;
        $payload['policy_ttl'] = $ttl;
        $payload['policy_fingerprint'] = $this->effectiveFpcPolicy($fullUri)['policy_fingerprint'];
        $payload[self::UNIFIED_CACHE_EXPIRES_AT_KEY] = \microtime(true) + $ttl;
        $unifiedCacheKey = $this->getUnifiedCacheKey($method);
        self::cooperativeBuildYield();
        // Externalize while plaintext length is still known, then drop plaintext
        // from Shared/L1 whenever br authority exists.
        $sharedPayload = $this->stripPlaintextWhenBrotliAuthority(
            $this->externalizeSharedPayload($unifiedCacheKey, $payload, $fullUri)
        );
        \error_clear_last();
        $sharedPublished = $this->cache()->set(
            $unifiedCacheKey,
            $sharedPayload,
            $storeTtl
        );
        $storeError = \error_get_last();
        $cachePool = $this->cache();
        $adapter = \method_exists($cachePool, 'getAdapter') ? $cachePool->getAdapter() : null;
        FpcDiag::event('fpc_publish_store', [
            'stored' => $sharedPublished,
            'ttl' => $storeTtl,
            'policy_ttl' => $ttl,
            'pool_class' => \get_class($cachePool),
            'adapter_class' => \is_object($adapter) ? \get_class($adapter) : '',
            'last_error' => (string)($storeError['message'] ?? ''),
        ], static fn(): array => [
            'key_sha' => \substr(\sha1($unifiedCacheKey), 0, 12),
            'full_key' => $unifiedCacheKey,
            'variant' => $variant,
            'payload_keys' => \is_array($sharedPayload) ? \array_keys($sharedPayload) : [],
        ]);
        if (!$sharedPublished && InternalHomepagePrime::isCurrentRequest()) {
            throw new \RuntimeException('Homepage warmup could not publish the compact shared FPC payload.');
        }
        if (!$isPrivateSession) {
            $staleCacheKey = $this->buildStaleCacheKey($unifiedCacheKey);
            $staleStoreTtl = self::ANONYMOUS_SHARED_STORE_TTL_SECONDS;
            // 正文已按 fullUri 外置过一次：stale 键复用同一 body_file，避免重复 rewrite/原子写。
            $stalePayload = $this->stripPlaintextWhenBrotliAuthority(
                $this->externalizeSharedPayload($staleCacheKey, $sharedPayload, $fullUri)
            );
            if ($this->shouldPublishSharedStalePayload($stalePayload)) {
                self::cooperativeBuildYield();
                $this->cache()->set($staleCacheKey, $stalePayload, $staleStoreTtl);
                self::cooperativeBuildYield();
                $schemaNeutralStaleKey = $this->buildSchemaNeutralStaleCacheKey($fullUri, $method, $variant);
                $schemaNeutralStalePayload = $this->stripPlaintextWhenBrotliAuthority(
                    $this->externalizeSharedPayload($schemaNeutralStaleKey, $sharedPayload, $fullUri)
                );
                if ($this->shouldPublishSharedStalePayload($schemaNeutralStalePayload)) {
                    $this->cache()->set(
                        $schemaNeutralStaleKey,
                        $schemaNeutralStalePayload,
                        $staleStoreTtl
                    );
                }
            }
        }
        $this->setProcessCachedPayload(
            $unifiedCacheKey,
            $this->stripPlaintextWhenBrotliAuthority($payload)
        );
        $this->registerLocalizedHomepageProcessReceipt($fullUri, $variant, $unifiedCacheKey);
        $this->registerRootHomepageProcessReceipt($fullUri, $variant, $unifiedCacheKey);
        $this->registerRootCatalogProcessReceipt($fullUri, $variant, $unifiedCacheKey);
        // Outbound SSR still reports MISS for this request, but the body is now
        // in Process/Shared FPC. Mark the live response no-store so managed Nginx
        // edge must not persist the MISS headers (cookieless probes would otherwise
        // keep serving edge STALE/HIT with x-wls-fpc-status:MISS). Stored payload
        // headers were already snapshotted above and stay edge-cacheable on HIT.
        $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
        $response->setHeader('Pragma', 'no-cache');
        if (InternalHomepagePrime::isCurrentRequest()) {
            RequestContext::set(
                self::INTERNAL_HOMEPAGE_RECEIPT_CONTEXT_KEY,
                $this->buildInternalHomepageWarmupReceipt($fullUri, $variant, $unifiedCacheKey)
            );
        }
        self::cooperativeBuildYield();
        $formatted = $this->buildFormattedEncodedKeepAliveResponse(
            $payload,
            'shared-formatted',
            ContentEncodingNegotiator::ENCODING_BROTLI,
        );
        if ($formatted !== null) {
            $formattedKey = $this->buildFormattedFastHttpCacheKey(
                $unifiedCacheKey,
                ContentEncodingNegotiator::ENCODING_BROTLI,
            );
            $this->setProcessCachedFormattedResponse($formattedKey, $formatted, $ttl);
            if ($this->shouldPublishSharedFormattedResponse($formatted)) {
                self::cooperativeBuildYield();
                $this->cache()->set($formattedKey, $formatted, $storeTtl);
            }
        }
    }

    private static function cooperativeBuildYield(): void
    {
        // 长构建在协作让出点顺带续租（CAS 锁形态），flock 形态为空操作。
        self::heartbeatActiveBuildLock();
        // 协作让出是 WLS 必需行为，不设开关（用户 2026-10-30 指定：必须开，关着没意义）。
        if (!Runtime::isPersistent() || !SchedulerSystem::isSchedulerActive() || !\Fiber::getCurrent()) {
            return;
        }

        static $fiberYieldAt = null;
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber) {
            return;
        }
        if (!$fiberYieldAt instanceof \WeakMap) {
            $fiberYieldAt = FiberTeardown::registerStore(new \WeakMap());
        }

        $now = \microtime(true);
        $lastYieldAt = (float)($fiberYieldAt[$fiber] ?? 0.0);
        if ($lastYieldAt <= 0.0) {
            $fiberYieldAt[$fiber] = $now;
            return;
        }
        if (($now - $lastYieldAt) < 0.01) {
            return;
        }

        $fiberYieldAt[$fiber] = $now;
        SchedulerSystem::yield();
    }

    /**
     * Process-static FPC policy snapshot.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $processFpcSnapshotMemo = null;


    public function canServeCachedResponse(string $method = 'GET'): bool
    {
        if (!$this->hasActiveFpcStoreAdapter()) {
            // 适配器注册表为空会让 FPC 直接 disabled（不做任何查找），
            // 表现为「每个请求都整页 SSR」而非「MISS」。
            FpcDiag::event('can_serve', [
                'allowed' => false,
                'gate' => 'no_active_fpc_store_adapter',
                'adapter_code' => $this->activeFpcStoreAdapterCode(),
                'preferred_adapter' => $this->preferredFpcStoreAdapterCode(),
            ]);

            return false;
        }

        $warmupMode = $this->internalFpcWarmupMode();
        $dynamicBypass = $this->shouldBypassForDynamicFirstRender();
        $clientBypass = $this->shouldBypassCachedResponseForClientCacheControl();
        if (($dynamicBypass && $warmupMode !== 'prime') || $clientBypass) {
            FpcDiag::event('can_serve', [
                'allowed' => false,
                'gate' => 'bypass',
                'dynamic_first_render' => $dynamicBypass,
                'warmup_mode' => $warmupMode,
                'client_cache_control_bypass' => $clientBypass,
            ]);

            return false;
        }

        if (!$this->isFrontendResponseCacheAllowed($method)) {
            FpcDiag::event('can_serve', [
                'allowed' => false,
                'gate' => 'frontend_cache_not_allowed',
                'method' => $method,
            ]);

            return false;
        }

        // Storefront SSR is the anonymous shell. Login session does not decide
        // serve or build. Account soft-reconciles header chrome after HIT.
        $frozen = $this->hasCompleteFrozenStorefrontScope();
        FpcDiag::event('can_serve', [
            'allowed' => $frozen,
            'gate' => $frozen ? 'ok' : 'scope_not_frozen',
        ]);

        return $frozen;
    }

    /** 诊断用：当前选中的 FPC store 适配器 code；无适配器时为空。 */
    private function activeFpcStoreAdapterCode(): string
    {
        try {
            return (string)(ObjectManager::getInstance(FpcStoreAdapterRegistry::class)->active()?->code() ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /** 诊断用：配置偏好的适配器 code，与实际选中值对照即可判断注册是否缺失。 */
    private function preferredFpcStoreAdapterCode(): string
    {
        try {
            return \strtolower(\trim((string)Env::get('wls.fpc.store_adapter', 'wls')));
        } catch (\Throwable) {
            return 'wls';
        }
    }

    public function canBuildCachedResponse(string $method = 'GET'): bool
    {
        if (!$this->hasActiveFpcStoreAdapter()) {
            return false;
        }

        if (($this->shouldBypassForDynamicFirstRender() && $this->internalFpcWarmupMode() !== 'prime')
            || $this->shouldSkipCacheBuildForClientCacheControl()
        ) {
            return false;
        }

        $baseAllowed = $this->normalizeHttpMethod($method) === 'GET'
            && $this->isFrontendResponseCacheAllowed($method)
            && $this->hasCompleteFrozenStorefrontScope();
        if (!$baseAllowed) {
            return false;
        }

        if (!$this->canBuildSharedShellForCurrentRequest()) {
            FpcDiag::event('can_build', [
                'allowed' => false,
                'gate' => 'shell_session_cookie_present',
            ]);

            return false;
        }

        return true;
    }

    public function canPublishResponse(Response $response, string $method = 'GET'): bool
    {
        if (!$this->canBuildCachedResponse($method)) {
            FpcDiag::event('can_publish', ['allowed' => false, 'gate' => 'can_build_cached_response']);

            return false;
        }

        // Shareable anonymous shells never publish Set-Cookie; drop leftovers so the
        // gate is not blocked by Session/route cookies queued before FPC probe.
        SharedFpcSetCookieSuppress::arm('can_publish');
        $response->getHeaderCollectorInstance()->clearCookies();

        if ($response->getStatusCode() !== 200 || $response->getBody() === '') {
            FpcDiag::event('can_publish', [
                'allowed' => false,
                'gate' => 'status_or_empty_body',
                'status' => $response->getStatusCode(),
                'body_bytes' => \strlen($response->getBody()),
            ]);

            return false;
        }

        if ($this->sharedResponseForbidsPublish()) {
            FpcDiag::event('can_publish', [
                'allowed' => false,
                'gate' => 'shared_response_cache_forbidden',
                'reasons' => SharedResponseCachePolicy::reasons(),
                'header_collector_no_store' => $this->sharedHeaderCollectorHasNoStore(),
            ]);
            $this->markLiveResponseUncacheable($response);

            return false;
        }

        $allowed = $this->responseAllowsSharedPageCache($response);
        FpcDiag::event('can_publish', [
            'allowed' => $allowed,
            'gate' => $allowed ? 'ok' : 'response_not_shareable',
            'cache_control' => $this->diagHeaderValue($response, 'Cache-Control'),
            'pragma' => $this->diagHeaderValue($response, 'Pragma'),
            'vary' => $this->diagHeaderValue($response, 'Vary'),
            'content_type' => $this->diagHeaderValue($response, 'Content-Type'),
            'has_set_cookie' => $response->getHeader('Set-Cookie') !== null || $response->getCookies() !== [],
        ]);

        return $allowed;
    }

    /**
     * Shared FPC (WLS process/shared store) must not publish when renderers called
     * SharedResponseCachePolicy::forbid(), or when the shared HeaderCollector already
     * carries Cache-Control: no-store (Response may be detached and miss that header).
     */
    private function sharedResponseForbidsPublish(): bool
    {
        return SharedResponseCachePolicy::isForbidden() || $this->sharedHeaderCollectorHasNoStore();
    }

    private function sharedHeaderCollectorHasNoStore(): bool
    {
        try {
            $raw = HeaderCollector::getInstance()->getHeader('Cache-Control');
        } catch (\Throwable) {
            return false;
        }
        if (\is_array($raw)) {
            $raw = \implode(',', \array_map('strval', $raw));
        }
        foreach (\explode(',', \strtolower((string)$raw)) as $directive) {
            $directive = \trim($directive);
            if ($directive === 'no-store' || \str_starts_with($directive, 'no-store=')) {
                return true;
            }
        }

        return false;
    }

    private function markLiveResponseUncacheable(Response $response): void
    {
        $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
        $response->setHeader('Pragma', 'no-cache');
        GuardHeaders::writeCacheStatus($response, GuardHeaders::STATUS_BYPASS);
        $forbiddenReasons = SharedResponseCachePolicy::isForbidden()
            ? SharedResponseCachePolicy::reasons()
            : [];
        $forbiddenHeader = $forbiddenReasons !== [] ? \implode(',', $forbiddenReasons) : '';
        if ($forbiddenHeader !== '') {
            // Keep Response jar aligned with HeaderCollector when forbid() ran first
            // (detached Response collectors otherwise lose the reason observability header).
            $response->setHeader('X-Weline-Shared-Cache-Forbidden', $forbiddenHeader);
        }
        try {
            $collector = HeaderCollector::getInstance()
                ->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate')
                ->setHeader('Pragma', 'no-cache')
                ->setHeader(GuardHeaders::CACHE_STATUS, GuardHeaders::STATUS_BYPASS);
            if ($forbiddenHeader !== '') {
                $collector->setHeader('X-Weline-Shared-Cache-Forbidden', $forbiddenHeader);
            }
        } catch (\Throwable) {
            // optional
        }
    }

    /** 诊断用：把可能是数组的响应头归一为可读字符串。 */
    private function diagHeaderValue(Response $response, string $name): string
    {
        $value = $response->getHeader($name);
        if (\is_array($value)) {
            $value = \implode(',', \array_map('strval', $value));
        }

        return \strtolower(\trim((string)$value));
    }

    public function canUsePrivateSessionCachedResponse(): bool
    {
        return false;
    }

    public function shouldBypassForDynamicFirstRender(): bool
    {
        // READY-gate warmup runs before the public accept loop and may execute
        // on the persistent Worker main thread. WelineEnv intentionally rejects
        // persistent main-thread fallback to avoid cross-request globals, so
        // read the immutable active request Context first (the same invariant
        // used by InternalHomepagePrime) and only then use the normal accessor.
        $contextServer = Context::getCurrent()?->server();
        foreach ([
            'WLS_FPC_BYPASS',
            'WLS_INTERNAL_DYNAMIC_WARMUP',
            'HTTP_X_WLS_FPC_BYPASS',
            'HTTP_X_WLS_INTERNAL_FPC_BYPASS',
            'HTTP_X_WLS_DYNAMIC_WARMUP',
            'HTTP_X_WLS_INTERNAL_DYNAMIC_WARMUP',
            'HTTP_X_WLS_DYNAMIC_BENCHMARK',
            'HTTP_X_WLS_FPC_PRIME',
            'HTTP_X_FPC_WARM_RENDER',
            // Defensive aliases accepted by WorkerFullPageCacheFastPath.
            'HTTP_WLS_FPC_BYPASS',
            'HTTP_WLS_INTERNAL_DYNAMIC_WARMUP',
            'HTTP_HTTP_X_WLS_FPC_BYPASS',
            'HTTP_HTTP_X_WLS_DYNAMIC_WARMUP',
            'HTTP_HTTP_X_WLS_DYNAMIC_BENCHMARK',
        ] as $key) {
            $flag = \is_array($contextServer) && \array_key_exists($key, $contextServer)
                ? $contextServer[$key]
                : WelineEnv::server($key, null);
            if (\is_scalar($flag)
                && \in_array(\strtolower(\trim((string)$flag)), ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return false;
    }

    private function internalFpcWarmupMode(): string
    {
        return InternalHomepagePrime::isCurrentRequest() ? 'prime' : '';
    }

    public function shouldBypassCachedResponseForClientCacheControl(): bool
    {
        return $this->clientCacheControlRequestsBypass()
            || $this->clientPragmaRequestsNoCache();
    }

    private function shouldSkipCacheBuildForClientCacheControl(): bool
    {
        return $this->clientCacheControlRequestsNoStore();
    }

    private function clientCacheControlRequestsBypass(): bool
    {
        $cacheControl = $this->normalizedRequestHeader('HTTP_CACHE_CONTROL');
        if ($cacheControl === '') {
            return false;
        }

        foreach (\explode(',', $cacheControl) as $directive) {
            $directive = \trim($directive);
            // Browser normal reload sends Cache-Control: max-age=0 (and often
            // Pragma: no-cache). Chrome DevTools "Disable cache" sends
            // Cache-Control: no-cache on every document. Both mean "revalidate
            // the browser disk cache with the origin", not "force the origin to
            // skip its own shared full-page cache". Only no-store forces SSR.
            if ($directive === 'no-store'
                || \str_starts_with($directive, 'no-store=')
            ) {
                return true;
            }
        }

        return false;
    }

    private function clientCacheControlRequestsNoStore(): bool
    {
        $cacheControl = $this->normalizedRequestHeader('HTTP_CACHE_CONTROL');
        if ($cacheControl === '') {
            return false;
        }

        foreach (\explode(',', $cacheControl) as $directive) {
            $directive = \trim($directive);
            if ($directive === 'no-store' || \str_starts_with($directive, 'no-store=')) {
                return true;
            }
        }

        return false;
    }

    private function clientPragmaRequestsNoCache(): bool
    {
        // RFC 9111: Pragma: no-cache is an HTTP/1.0 equivalent of Cache-Control
        // no-cache. Chrome pairs it with max-age=0 / no-cache on ordinary reload
        // and DevTools Disable cache. Treating Pragma alone as an FPC bypass
        // made every F5 pay cold SSR. When any Cache-Control is present, ignore
        // Pragma (CC decides serve policy; only no-store bypasses). Honor
        // Pragma only for legacy clients with no Cache-Control header.
        $cacheControl = $this->normalizedRequestHeader('HTTP_CACHE_CONTROL');
        if ($cacheControl !== '') {
            // Present Cache-Control (max-age=0, no-cache, no-store, …):
            // ignore legacy Pragma; serve bypass is decided by CC only.
            return false;
        }

        $pragma = $this->normalizedRequestHeader('HTTP_PRAGMA');
        if ($pragma === '') {
            return false;
        }

        foreach (\explode(',', $pragma) as $directive) {
            if (\trim($directive) === 'no-cache') {
                return true;
            }
        }

        return false;
    }

    private function normalizedRequestHeader(string $serverKey): string
    {
        $value = Context::getCurrent()?->server($serverKey, null);
        if (!\is_scalar($value) || \trim((string)$value) === '') {
            $value = WelineEnv::server($serverKey, '');
        }
        if (!\is_scalar($value)) {
            return '';
        }

        return \strtolower(\trim((string)$value));
    }

    public function hasLoggedInFrontendSessionForCache(): bool
    {
        return $this->hasLoggedInFrontendSession();
    }

    /**
     * Drop request-scoped FPC memos (URI / cache-key / variant). Signature- and
     * identity-keyed memos self-invalidate on input change; this is the manual
     * escape hatch — invoked from clearProcessCache() (business invalidators)
     * and the Framework request_resetter capability (per-request isolation).
     */
    public static function clearRequestMemos(): void
    {
        RequestContext::remove(self::MEMO_RAW_FULL_URI);
        RequestContext::remove(self::MEMO_CACHE_KEY_FULL_URI);
        RequestContext::remove(self::MEMO_CURRENT_VARIANT);
        RequestContext::remove(self::MEMO_EFFECTIVE_FPC_POLICY);
        RequestContext::remove(self::MEMO_QUERY_ALLOWLIST);
        RequestContext::remove(self::MEMO_FPC_SNAPSHOT);
        RequestContext::remove(self::MEMO_SAME_ORIGIN_HOSTS);
    }

    public static function clearProcessCache(): void
    {
        self::clearRequestMemos();
        self::$processFpcPayloadCache = [];
        self::$processFpcPayloadExpiresAt = [];
        self::$processFpcPayloadBytes = [];
        self::$processFpcPayloadTotalBytes = 0;
        self::$processLocalizedHomepageReceipts = [];
        self::$processHomepageReceiptFingerprints = [];
        self::$processCriticalCatalogReceipts = [];
        self::$processFormattedFpcCache = [];
        self::$processFormattedFpcExpiresAt = [];
        self::$processFormattedFpcBytes = [];
        self::$processFormattedFpcTotalBytes = 0;
        self::$frontendLoginSessionCache = [];
        self::$frontendLoginSessionCacheExpiresAt = [];
        self::$gzipDemandByCacheKey = [];
    }

    public static function processPayloadTotalBytes(): int
    {
        return \max(0, self::$processFpcPayloadTotalBytes)
            + \max(0, self::$processFormattedFpcTotalBytes);
    }

    /**
     * Soft pressure: drop non-pinned process FPC receipts + all formatted HTTP bags.
     * Homepage / critical catalog receipt identities stay; Shared/html-disk remains authority.
     */
    public static function softCompactProcessCache(): int
    {
        $before = self::processPayloadTotalBytes();
        $coord = new self();
        foreach (\array_keys(self::$processFpcPayloadCache) as $cacheKey) {
            $cacheKey = (string)$cacheKey;
            if ($coord->isProcessFpcHomepagePinnedKey($cacheKey)) {
                continue;
            }
            $coord->deleteProcessCachedPayload($cacheKey, true);
        }
        foreach (\array_keys(self::$processFormattedFpcCache) as $formattedKey) {
            $coord->deleteProcessCachedFormattedResponse((string)$formattedKey);
        }

        return \max(0, $before - self::processPayloadTotalBytes());
    }

    /**
     * Changed / FpcStoreAdapter: clear process L1, cold body files, and Shared keys
     * for the given storefront URLs/paths (path-index + pool delete).
     *
     * @param list<string> $urls
     */
    public static function purgeUrls(array $urls): void
    {
        self::clearProcessCache();
        FpcHtmlDiskStore::purgeUrls($urls);
        $indexedKeys = FpcPayloadPathIndex::purgePaths($urls);
        try {
            /** @var self $coordinator */
            $coordinator = ObjectManager::getInstance(self::class);
            foreach ($indexedKeys as $cacheKey) {
                $coordinator->deleteCachedPayloadByKey((string)$cacheKey);
            }
        } catch (\Throwable) {
            foreach ($indexedKeys as $cacheKey) {
                // Fail-open: path index already unlinked body files.
                unset($cacheKey);
            }
        }
        try {
            $manager = ObjectManager::getInstance(CacheManager::class);
            foreach (['router', 'fpc'] as $poolName) {
                if (!\method_exists($manager, 'hasPool') || !$manager->hasPool($poolName)) {
                    continue;
                }
                $pool = $manager->pool($poolName);
                foreach ($urls as $url) {
                    $indexKey = FpcPayloadPathIndex::normalizeIndexKey((string)$url);
                    if ($indexKey === '') {
                        continue;
                    }
                    if (\method_exists($pool, 'deleteMatching')) {
                        $pool->deleteMatching('*' . \md5($indexKey) . '*');
                    }
                }
                foreach ($indexedKeys as $cacheKey) {
                    if (\method_exists($pool, 'delete')) {
                        $pool->delete((string)$cacheKey);
                    }
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Local Always Online: when the origin fails (empty body / 5xx), serve the last
     * anonymous cold-disk FPC snapshot for this storefront path if path-index still
     * points at an on-disk body. Purged pages have no refs → no blind serve.
     * Logged-in / editor / private pages never receive cold HTML.
     */
    public function tryServeColdDiskOnOriginError(
        string $fullUri,
        string $method = 'GET',
        string $acceptEncoding = '',
        string $cookieHeader = '',
    ): ?Response {
        return $this->tryServeColdDiskAnonymous(
            $fullUri,
            $method,
            $acceptEncoding,
            $cookieHeader,
            'always-online',
        );
    }

    /**
     * Persist-until-purge durable HIT: Shared/stale miss but cold-disk path-index
     * still has an anonymous body → serve HIT from disk (not origin SSR).
     * Cleared only by admin purge or resource-update purgeUrls.
     */
    public function tryServeColdDiskDurableHit(
        string $fullUri,
        string $method = 'GET',
        string $acceptEncoding = '',
        string $cookieHeader = '',
    ): ?Response {
        return $this->tryServeColdDiskAnonymous(
            $fullUri,
            $method,
            $acceptEncoding,
            $cookieHeader,
            'durable',
        );
    }

    /** 从请求 Cookie 头取页世代携带值（`weline_page_gen`，无则空串）。 */
    private static function pageGenerationCookieToken(string $cookieHeader): string
    {
        $name = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::PAGE_GEN_COOKIE . '=';
        foreach (\explode(';', $cookieHeader) as $pair) {
            $pair = \trim($pair);
            if (\str_starts_with($pair, $name)) {
                return \trim(\substr($pair, \strlen($name)));
            }
        }

        return '';
    }

    /**
     * @param 'always-online'|'durable' $mode
     */
    private function tryServeColdDiskAnonymous(
        string $fullUri,
        string $method,
        string $acceptEncoding,
        string $cookieHeader,
        string $mode,
    ): ?Response {
        $method = $this->normalizeCacheMethod(\trim($method) ?: 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        $requestedGen = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::requestedPageGeneration(
            $fullUri,
            self::pageGenerationCookieToken($cookieHeader),
        );
        if ($requestedGen['present'] && $requestedGen['token'] === null) {
            return null;
        }
        if (($requestedGen['source'] ?? 'none') === 'query') {
            // pre-router 冷盘 HIT 快路径里 $_SERVER/$_GET 尚未填充，显式 w_pg 必须在此落 Context 标记，
            // 供 markCacheHit 末尾的 no-store 最终闸识别（2026-12-27 插针实测 $_SERVER 全空）。
            RequestContext::set('wls.fpc.page_gen_query', true);
        }
        if (($requestedGen['source'] ?? 'none') === 'cookie_invalid') {
            // 畸形携带 Cookie：miss 到源站渲染，由出口刷新为当前 token。
            return null;
        }
        // Bypass must see the wire URI: canonicalization drops non-allowlisted
        // query params (including the FPC pierce stamp), which would make a
        // preview request look like an ordinary one.
        $fullUri = \trim($fullUri);
        if ($this->isEditorOrPreviewRequest($fullUri)) {
            return null;
        }
        $fullUri = $this->canonicalizeFullUriForCacheKey($fullUri);
        if ($fullUri === '' || !KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }
        if ($this->isExcludedFrontendPath($fullUri)) {
            return null;
        }
        // Anonymous shared HTML only on disk: logged-in shoppers may still HIT the
        // guest shell; login chrome adjusts after Scope/QueryBin (product contract).
        unset($cookieHeader);
        // Path-level Extra may be missing for probe/orphan URLs; cold-disk presence
        // already proves a prior anonymous FPC publish. Only require global FPC on.
        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return null;
        }

        // Prefer URL-tree generated/html (path-only or ~q/{sha1} variant leaf),
        // then legacy path-index. Store maps canonical query → ~q leaf so variants
        // never overwrite the path-only Nginx try_files leaf.


        $policyTtl = (int)($this->effectiveFpcPolicy($fullUri)['ttl'] ?? self::MAX_STALE_TTL_SECONDS);
        if ($policyTtl <= 0) {
            $policyTtl = self::MAX_STALE_TTL_SECONDS;
        }

        $htmlDisk = FpcHtmlDiskStore::read(
            $fullUri,
            $acceptEncoding !== '' ? $acceptEncoding : $this->clientAcceptEncodingHeader(),
            $requestedGen['token'],
            $policyTtl,
        );
        // 按 URL 流式世代切换：当前页桶没有叶（刚部署/刚被 TTL 驱逐）时，先看其它页桶与
        // previous/previous2 里**仍未过期**的同 URL 叶——有就直接出，不让用户等 SSR。
        // 这就是「推了谁就用谁、没推到的先降级用上一份」的读侧落地。
        $degradedGeneration = '';
        if (!\is_array($htmlDisk)
            && (bool)Env::get('wls.performance.fpc_generation_fallback', true)
        ) {
            $freshCrossGen = FpcHtmlDiskStore::readFreshGenerationLeaf($fullUri, $policyTtl);
            if (\is_array($freshCrossGen)) {
                $htmlDisk = $freshCrossGen;
                $degradedGeneration = (string)($freshCrossGen['generation'] ?? '');
            }
        }
        if (\is_array($htmlDisk)) {
            $raw = (string)$htmlDisk['body'];
            $encoding = ($htmlDisk['encoding'] ?? null) === 'br'
                ? self::FPC_BODY_FILE_ENCODING_BROTLI
                : self::FPC_BODY_FILE_ENCODING_IDENTITY;
            $payload = [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                    'Content-Type' => 'text/html; charset=utf-8',
                ],
                'policy_ttl' => $policyTtl,
                self::UNIFIED_CACHE_EXPIRES_AT_KEY => \microtime(true) + $policyTtl,
            ];
            if ($encoding === self::FPC_BODY_FILE_ENCODING_BROTLI) {
                $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($raw);
            } else {
                $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] = $raw;
            }
            $body = $this->resolvePlaintextBody($payload) ?? '';
            if ($body !== ''
                && \Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)
                && \Weline\Framework\View\Helper\HtmlCacheAdmission::admitPathLocale($body, $fullUri)
                && \Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($body, $fullUri)
            ) {
                [$responseBody, $hitEncoding] = $this->resolveEncodedHitBody(
                    $payload,
                    $acceptEncoding !== '' ? $acceptEncoding : $this->clientAcceptEncodingHeader(),
                    'html-disk',
                );
                $response = Response::fromContent($responseBody, 200, 'text/html; charset=utf-8');
                $this->applyCachedHeaders($response, $payload[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
                if ($hitEncoding !== null) {
                    $response->setHeader('Content-Encoding', $hitEncoding);
                    $response->setHeader('Content-Length', (string)\strlen($responseBody));
                    $this->ensureVaryAcceptEncoding($response);
                }
                $this->ensureVaryHeader($response, 'Cookie');
                if ($degradedGeneration !== '') {
                    // 跨代命中：内容仍在自己的 TTL 内，是「有效内容」而不是陈旧兜底，
                    // 所以不设 STALE、也不让 Core 持有等重建（重建只在全链无新鲜叶时发生）。
                    // 边缘 TTL 取短值：旧世代叶被新叶取代后要尽快换掉。
                    $response->setHeader('X-Weline-FPC', 'DEGRADED');
                    $response->setHeader('X-Weline-FPC-Source', 'generation-fallback');
                    $response->setHeader('X-Weline-FPC-Gen', $degradedGeneration);
                    $response->setHeader('X-WLS-Degrade', 'generation-fallback');
                    $response->setHeader(
                        'Cache-Control',
                        'public, max-age=30, must-revalidate, stale-while-revalidate=60'
                    );
                    RequestContext::set('wls.fpc.hit_source', 'generation-fallback');
                    RequestContext::set('wls.fpc.degraded', true);
                    // 收养进当前页桶：下一次请求由 Nginx 直出，不再绕 PHP 走降级读。
                    // 内容与刚发出去的这份完全相同，只是换交付路径。
                    if ((bool)Env::get('wls.performance.fpc_leaf_adopt', true)) {
                        FpcHtmlDiskStore::adoptLeafIntoCurrentSlot(
                            $fullUri,
                            (string)($htmlDisk['path'] ?? '')
                        );
                    }
                } elseif ($mode === 'always-online') {
                    $response->setHeader('X-Weline-FPC', 'ALWAYS-ONLINE');
                    $response->setHeader('X-Weline-FPC-Source', 'html-disk');
                    $response->setHeader(
                        'Cache-Control',
                        'public, max-age=60, must-revalidate, stale-while-revalidate=300, no-transform'
                    );
                    $this->applyDeployGenerationResponseHeaders($response);
                } else {
                    $response->setHeader('X-Weline-FPC', 'HIT');
                    $response->setHeader('X-Weline-FPC-Source', 'html-disk');
                    $this->applyFpcHitEdgeCacheHeaders($response, false, $payload);
                }

                return $this->markCacheHit($response);
            }
        }

        // Host-scoped full URL only — path-only index keys cross websites.
        $indexKey = FpcPayloadPathIndex::normalizeIndexKey($fullUri);
        if ($indexKey === '' || !FpcPayloadPathIndex::isHostScopedIndexKey($indexKey)) {
            return null;
        }
        $refs = FpcPayloadPathIndex::lookup($indexKey);
        if ($refs === []) {
            return null;
        }

        // Prefer newest ref that still has a readable body file.
        for ($i = \count($refs) - 1; $i >= 0; $i--) {
            $bodyFile = (string)($refs[$i]['body_file'] ?? '');
            if ($bodyFile === '' || !\is_file($bodyFile) || !$this->isSharedPayloadPath($bodyFile)) {
                continue;
            }
            $raw = @\file_get_contents($bodyFile);
            if (!\is_string($raw) || $raw === '') {
                continue;
            }
            $encoding = \str_ends_with(\strtolower($bodyFile), '.br')
                ? self::FPC_BODY_FILE_ENCODING_BROTLI
                : self::FPC_BODY_FILE_ENCODING_IDENTITY;
            $policyTtl = (int)($this->effectiveFpcPolicy($fullUri)['ttl'] ?? self::MAX_STALE_TTL_SECONDS);
            if ($policyTtl <= 0) {
                $policyTtl = self::MAX_STALE_TTL_SECONDS;
            }
            $payload = [
                KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
                KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                    'Content-Type' => 'text/html; charset=utf-8',
                ],
                'policy_ttl' => $policyTtl,
                self::UNIFIED_CACHE_EXPIRES_AT_KEY => \microtime(true) + $policyTtl,
            ];
            if ($encoding === self::FPC_BODY_FILE_ENCODING_BROTLI) {
                $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($raw);
            } else {
                $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] = $raw;
            }
            $body = $this->resolvePlaintextBody($payload) ?? '';
            if ($body === '') {
                continue;
            }
            if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
                continue;
            }
            if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitPathLocale($body, $fullUri)) {
                continue;
            }
            if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($body, $fullUri)) {
                continue;
            }

            [$responseBody, $hitEncoding] = $this->resolveEncodedHitBody(
                $payload,
                $acceptEncoding !== '' ? $acceptEncoding : $this->clientAcceptEncodingHeader(),
                (string)($refs[$i]['cache_key'] ?? ''),
            );
            $response = Response::fromContent($responseBody, 200, 'text/html; charset=utf-8');
            $this->applyCachedHeaders($response, $payload[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
            if ($hitEncoding !== null) {
                $response->setHeader('Content-Encoding', $hitEncoding);
                $response->setHeader('Content-Length', (string)\strlen($responseBody));
                $this->ensureVaryAcceptEncoding($response);
            }
            $this->ensureVaryHeader($response, 'Cookie');
            if ($mode === 'always-online') {
                $response->setHeader('X-Weline-FPC', 'ALWAYS-ONLINE');
                $response->setHeader('X-Weline-FPC-Source', 'cold-disk');
                $response->setHeader('X-WLS-Degrade', 'always-online-cold-disk');
                $response->setHeader(
                    'Cache-Control',
                    'public, max-age=60, must-revalidate, stale-while-revalidate=300'
                );
                $this->applyDeployGenerationResponseHeaders($response);
                RequestContext::set('wls.fpc.hit_source', 'always-online-cold-disk');
                RequestContext::set('wls.fpc.stale', true);
                RequestContext::set('wls.fpc.always_online', true);
            } else {
                $response->setHeader('X-Weline-FPC', 'HIT');
                $response->setHeader('X-Weline-FPC-Source', 'cold-disk');
                $this->applyFpcHitEdgeCacheHeaders($response, false, $payload);
                RequestContext::set('wls.fpc.hit_source', 'cold-disk-durable');
                RequestContext::set('wls.fpc.stale', false);
                RequestContext::set('wls.fpc.cold_disk_durable', true);
            }

            // Anonymous cold-disk HTML is always storefront. Pin area + public
            // request identity so worker-scope bootstrap can recover channel Scope
            // (DetectWebsite) and issue HTTPS tokens. Rescue/fast paths often skip
            // App DetectWebsite and leave RequestAuthority/host empty otherwise.
            RequestContext::setWelineArea(RequestContext::AREA_FRONTEND);
            $this->primeColdDiskRequestIdentity($fullUri, $method);

            return $this->markCacheHit($response);
        }

        return null;
    }

    /**
     * Seed Context + WelineEnv so FPC cache_hit_response decorators see the
     * public storefront Host/scheme/URI (not the worker↔nginx hop).
     */
    private function primeColdDiskRequestIdentity(string $fullUri, string $method): void
    {
        $parts = \parse_url($fullUri);
        if (!\is_array($parts)) {
            return;
        }
        $scheme = \strtolower((string)($parts['scheme'] ?? ''));
        $host = \strtolower((string)($parts['host'] ?? ''));
        $path = (string)($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) ? ('?' . (string)$parts['query']) : '';
        $requestUri = $path . $query;
        if ($scheme !== 'http' && $scheme !== 'https') {
            $scheme = 'https';
        }
        if ($host === '') {
            return;
        }

        WelineEnv::set('request.scheme', $scheme, 'FullPageCacheCoordinator cold-disk identity');
        WelineEnv::set('request.method', \strtoupper($method ?: 'GET'), 'FullPageCacheCoordinator cold-disk identity');
        WelineEnv::set('request.uri', $requestUri, 'FullPageCacheCoordinator cold-disk identity');

        $context = Context::getCurrent();
        if (!$context instanceof Context) {
            return;
        }
        $server = (array)$context->get('input.server', []);
        $server['HTTP_HOST'] = $host;
        $server['SERVER_NAME'] = $host;
        $server['REQUEST_METHOD'] = \strtoupper($method ?: 'GET');
        $server['REQUEST_SCHEME'] = $scheme;
        $server['REQUEST_URI'] = $requestUri;
        $server['WELINE_FULL_REQUEST_URI'] = $fullUri;
        $server['HTTP_X_FORWARDED_PROTO'] = $scheme;
        $context->set('input', [
            'method' => \strtoupper($method ?: 'GET'),
            'scheme' => $scheme,
            'host' => $host,
            'uri' => $requestUri,
            'full_request_uri' => $fullUri,
            'server' => $server,
        ]);
        $context->set('route.is_static', false);
        $context->set('route.is_media', false);
    }

    private function getStaleCachedResponse(string $method): ?Response
    {
        if (!$this->canServeCachedResponse($method)) {
            return null;
        }
        if ($this->internalFpcWarmupMode() === 'prime') {
            return null;
        }
        if ($this->canUsePrivateSessionFpc()) {
            return null;
        }

        $freshCacheKey = $this->getUnifiedCacheKey($method);
        $staleCacheKey = $this->buildStaleCacheKey($freshCacheKey);
        $cached = $this->getProcessCachedPayload($staleCacheKey);
        $cacheSource = 'stale-process';
        $cachePayloadFetched = false;
        if ($cached === null) {
            $cached = $this->cache()->get($staleCacheKey);
            $cachePayloadFetched = \is_array($cached);
            $cacheSource = $cachePayloadFetched ? 'stale-shared' : 'stale-miss';
            if ($cachePayloadFetched) {
                $cached = $this->hydrateSharedPayload($cached);
            }
        }
        if (!\is_array($cached)) {
            $schemaNeutralStaleKey = $this->buildSchemaNeutralStaleCacheKey(
                $this->getCacheKeyFullUri(),
                $method,
                $this->buildCurrentFpcVariant()
            );
            $cached = $this->getProcessCachedPayload($schemaNeutralStaleKey);
            $cacheSource = 'stale-schema-neutral-process';
            if ($cached === null) {
                $cached = $this->cache()->get($schemaNeutralStaleKey);
                $cachePayloadFetched = \is_array($cached);
                $cacheSource = $cachePayloadFetched ? 'stale-schema-neutral-shared' : 'stale-schema-neutral-miss';
                if ($cachePayloadFetched) {
                    $cached = $this->hydrateSharedPayload($cached);
                }
            }
            if (\is_array($cached)) {
                $staleCacheKey = $schemaNeutralStaleKey;
            }
        }
        $previousGenerationSoftServe = false;
        if (!\is_array($cached)) {
            $softServe = $this->tryPreviousGenerationHomepageSoftServePayload($method);
            if ($softServe !== null) {
                $cached = $softServe['payload'];
                $staleCacheKey = $softServe['cache_key'];
                $cacheSource = $softServe['cache_source'];
                $cachePayloadFetched = $softServe['payload_fetched'];
                $previousGenerationSoftServe = true;
            }
        }
        if (!\is_array($cached)) {
            return $this->tryColdDiskOrPreviousGenerationSoftServe($method);
        }

        // fpc:clear --url 水位闸（与共享/盘读同语义）：进程 L1 陈旧副本早于水位
        // = 已清理内容，必须自医删除而不是继续 soft-serve。
        $stalePublishedAt = self::payloadPublishedAt($cached);
        $staleHitUrl = $this->getCacheKeyFullUri();
        if ($staleHitUrl !== ''
            && \Weline\Framework\Http\Fpc\FpcPurgeWatermark::isInvalidated($staleHitUrl, $stalePublishedAt)
        ) {
            $this->logFpcWarning('invalidate stale hit predates purge watermark', [
                'cache_key' => $staleCacheKey,
                'cache_source' => $cacheSource,
                'published_at' => $stalePublishedAt,
                'watermark' => \Weline\Framework\Http\Fpc\FpcPurgeWatermark::purgedAt($staleHitUrl),
            ]);
            $this->deleteCachedPayloadByKey($staleCacheKey);
            return null;
        }

        // 内容 TTL 闸：过期副本仍可作 soft-serve（拿不到重建锁的跟随者需要有页可看），
        // 但必须打 `X-Weline-FPC-Expired: 1` 告知 Core「这是过期内容」——Core 据此把
        // 响应降级为持有态：拿到锁就重建，只有锁被 peer 占着才把这份旧页交出去。
        // 没有这道标记，TTL 一到就会永久 STALE、永不重建。
        $stalePastContentTtl = $this->payloadPastContentTtl($cached);

        if (!$this->payloadHasAuthoritativeBody($cached)) {
            return null;
        }

        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '') {
            return null;
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
            $this->logFpcWarning('invalidate stale hit html cache admission rejected', [
                'cache_key' => $staleCacheKey,
                'cache_source' => $cacheSource,
            ]);
            $this->deleteCachedPayloadByKey($staleCacheKey);
            return null;
        }

        $cached = $this->prepareCachedPayloadForFrameworkHit(
            $staleCacheKey,
            $cached,
            $body,
            false,
            true
        );
        if ($cached === null) {
            return $this->tryColdDiskOrPreviousGenerationSoftServe($method);
        }
        if ($cachePayloadFetched) {
            $this->setProcessCachedPayload($staleCacheKey, $cached);
        }

        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody(
            $cached,
            $this->clientAcceptEncodingHeader(),
            $staleCacheKey,
        );
        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'STALE');
        if ($stalePastContentTtl) {
            $response->setHeader('X-Weline-FPC-Expired', '1');
        }
        if ($previousGenerationSoftServe) {
            $response->setHeader('X-Weline-FPC-Source', 'previous-generation-receipt');
        }
        $this->applyFpcHitEdgeCacheHeaders($response, true, $cached);
        $this->applyFpcHitPerformanceHeaders(
            $response,
            $cacheSource,
            $this->buildCurrentFpcVariant(),
            true
        );
        $this->ensureVaryHeader($response, 'Cookie');
        RequestContext::set('wls.fpc.hit_source', $cacheSource);
        RequestContext::set('wls.fpc.stale', true);

        return $this->markCacheHit($response);
    }

    public function getStaleCachedResponseForRebuild(string $method = 'GET'): ?Response
    {
        // 页壳白名单不短路重建：stale_before_build 对非 previous-generation 叶会直接返回
        // STALE 且不再重建（实测 /login TTL 过期后永久 STALE + no-store），导致壳永远刷不新。
        // 返回 null 让 Core 走标准 acquireBuildLock 单飞重建并发布新叶；其它公开页保持原语义。
        if ($this->isShellPageCachePath($this->getRawFullUri())) {
            return null;
        }

        return $this->getStaleCachedResponse($this->normalizeCacheMethod($method));
    }

    /**
     * 陈旧链尾：先冷盘 durable HIT（current slot / path-index），再跨代 slot soft-serve。
     * A1：到达 PHP 的请求必然已在 nginx 错过 live current 叶，冷盘 current-slot 读
     * 在争用路径上命中率趋零——真正的兜底池是页代/部署代 rotation 前的保留叶。
     */
    private function tryColdDiskOrPreviousGenerationSoftServe(string $method): ?Response
    {
        $response = $this->tryServeColdDiskDurableHit(
            $this->getCacheKeyFullUri(),
            $method,
            $this->clientAcceptEncodingHeader(),
            $this->currentRequestCookieHeader(),
        );

        return $response ?? $this->tryPreviousGenerationSlotSoftServe($method);
    }

    /**
     * A1 全页面 soft-serve：从**页代/部署代 rotation 之前的保留叶**服务完整 HTML。
     *
     * 设计要点（与 previous-generation-receipt 首页收据同语义、全页面化）：
     * - 响应携带 X-Weline-FPC-Source: previous-generation-slot——Core 据此把
     *   响应**持有**而非立即返回：拿到重建锁时是重建者，必须产出新内容；
     *   只在锁被 peer 占有时才把这份陈旧副本交给 follower（消灭用户可见 503）。
     * - 陈旧窗口以重建完成时间为界（秒级~分钟级），与首页软服务契约一致；
     *   定向 purge 后的内容法律风险窗口同为重建时长，tradeoff 已由全页面
     *   soft-serve 决策（批后窗口 A1）显式接受。
     * - 与冷盘匿名契约一致：shell 匿名共享，登录态 chrome 由 Scope/QueryBin 修正。
     */
    private function tryPreviousGenerationSlotSoftServe(string $method): ?Response
    {
        $method = $this->normalizeCacheMethod($method);
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        if (!(bool)Env::get('wls.performance.fpc_previous_slot_soft_serve', true)) {
            return null;
        }
        if ($this->internalFpcWarmupMode() === 'prime') {
            return null;
        }
        if ($this->canUsePrivateSessionFpc()) {
            return null;
        }
        $fullUri = $this->getCacheKeyFullUri();
        if ($fullUri === '' || !KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }
        if ($this->isEditorOrPreviewRequest($fullUri) || $this->isExcludedFrontendPath($fullUri)) {
            return null;
        }
        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return null;
        }

        $leaf = FpcHtmlDiskStore::readPreviousGenerationLeaf($fullUri);
        if (!\is_array($leaf)) {
            return null;
        }
        $raw = (string)$leaf['body'];
        $encoding = ($leaf['encoding'] ?? null) === 'br'
            ? self::FPC_BODY_FILE_ENCODING_BROTLI
            : self::FPC_BODY_FILE_ENCODING_IDENTITY;
        $policyTtl = (int)($this->effectiveFpcPolicy($fullUri)['ttl'] ?? self::MAX_STALE_TTL_SECONDS);
        if ($policyTtl <= 0) {
            $policyTtl = self::MAX_STALE_TTL_SECONDS;
        }
        $payload = [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                'Content-Type' => 'text/html; charset=utf-8',
            ],
            'policy_ttl' => $policyTtl,
            self::UNIFIED_CACHE_EXPIRES_AT_KEY => \microtime(true) + $policyTtl,
        ];
        if ($encoding === self::FPC_BODY_FILE_ENCODING_BROTLI) {
            $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($raw);
        } else {
            $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] = $raw;
        }
        $body = $this->resolvePlaintextBody($payload) ?? '';
        if ($body === ''
            || !\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)
            || !\Weline\Framework\View\Helper\HtmlCacheAdmission::admitPathLocale($body, $fullUri)
            || !\Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($body, $fullUri)
        ) {
            return null;
        }

        $acceptEncoding = $this->clientAcceptEncodingHeader();
        [$responseBody, $hitEncoding] = $this->resolveEncodedHitBody(
            $payload,
            $acceptEncoding !== '' ? $acceptEncoding : '',
            'previous-generation-slot',
        );
        $response = Response::fromContent($responseBody, 200, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $payload[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($hitEncoding !== null) {
            $response->setHeader('Content-Encoding', $hitEncoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'STALE');
        $response->setHeader('X-Weline-FPC-Source', 'previous-generation-slot');
        $this->applyFpcHitEdgeCacheHeaders($response, true, $payload);
        $this->ensureVaryHeader($response, 'Cookie');
        RequestContext::set('wls.fpc.hit_source', 'previous-generation-slot');
        RequestContext::set('wls.fpc.stale', true);

        return $this->markCacheHit($response);
    }

    /**
     * Rehydrates the anonymous process cache from the fresh shared key.
     * forceSharedRead never falls back to stale data and never renders.
     */
    public function warmProcessCacheForFullUri(
        string $fullUri,
        string $method = 'GET',
        string $cookieHeader = '',
        bool $forceSharedRead = false
    ): bool
    {
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        $method = $this->normalizeCacheMethod(\trim($method) ?: 'GET');
        if ($method !== 'GET'
            || !KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $this->isEditorOrPreviewRequest($fullUri)
            || $this->isExcludedFrontendPath($fullUri)
            || $this->cookieHeaderHasLoggedInFrontendSession($cookieHeader, $fullUri)
        ) {
            return false;
        }
        // Public pre-router FPC stays gated by legacyPreRouterFpcAllowed.
        // Layer B forceSharedRead (Process L1 Hydrate) must still pull Shared /
        // html-disk when a Storefront Scope installer is configured.
        if (!$forceSharedRead && !$this->legacyPreRouterFpcAllowed()) {
            return false;
        }

        if (!$this->effectiveFpcPolicy($fullUri)['enabled']) {
            return false;
        }
        $variant = null;
        $cacheKey = '';
        try {
            $variant = $this->buildFpcVariantFromCookieHeader($cookieHeader, $fullUri);
            $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, $method, $variant);
        } catch (\Throwable) {
            // Layer B idle Fiber may lack a frozen request context; still allow
            // html-disk→Process hydrate with a minimal anonymous variant.
            $variant = [
                'lang' => $this->normalizeVariantLang(self::DEFAULT_LANG),
                'currency' => $this->normalizeVariantCurrency(self::DEFAULT_CURRENCY),
            ];
            try {
                $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, $method, $variant);
            } catch (\Throwable) {
                $cacheKey = '';
            }
        }
        if ($cacheKey !== '' && !$forceSharedRead && $this->getProcessCachedPayload($cacheKey) !== null) {
            return true;
        }

        $cached = null;
        if ($cacheKey !== '') {
            $cached = $this->cache()->get($cacheKey);
            if (\is_array($cached)) {
                $cached = $this->hydrateSharedPayload($cached);
            }
        }
        if (!$this->payloadHasAuthoritativeBody($cached)) {
            // Layer A Cron/orchestrator may stock URL-tree html-disk without a
            // Memory Shared L2 entry. Layer B still must hydrate Process (no SSR).
            $cached = $this->buildProcessPayloadFromHtmlDisk($fullUri, $variant);
            if ($this->payloadHasAuthoritativeBody($cached) && $cacheKey === '') {
                // No namespace-decorated key available; derive a stable process key
                // from full URI so receipts can still pin Process L1.
                $cacheKey = KeyBuilder::build(
                    'router',
                    'unified-fpc:' . $fullUri . ':html-disk-hydrate:' . \strtoupper($method)
                );
            }
        }
        if (!$this->payloadHasAuthoritativeBody($cached) || $cacheKey === '') {
            // SharedState 短断或单次读失败时保留仍在自身 TTL 内的 process FPC；
            // 显式 cache-clear IPC 仍会立即清理进程缓存，不用一次瞬时故障制造下一个冷请求。
            return false;
        }

        $this->setProcessCachedPayload($cacheKey, $cached);
        $this->deleteProcessCachedFormattedResponsesForPayload($cacheKey);
        if ($this->getProcessCachedPayload($cacheKey) === null) {
            return false;
        }
        // Layer B / peer hydrate: pin Process receipt so READY status and Worker
        // fast-path can adopt without waiting for a public HIT or SSR prime.
        $cachedVariant = $cached[self::VARIANT_PAYLOAD_KEY] ?? null;
        if (!\is_array($cachedVariant)) {
            $cachedVariant = $variant;
        }
        if (\is_array($cachedVariant)) {
            $this->registerLocalizedHomepageProcessReceipt($fullUri, $cachedVariant, $cacheKey);
            $this->registerRootHomepageProcessReceipt($fullUri, $cachedVariant, $cacheKey);
            $this->registerRootCatalogProcessReceipt($fullUri, $cachedVariant, $cacheKey);
        }

        return true;
    }

    /**
     * Build a Process-ready FPC payload from URL-tree html-disk authority.
     *
     * @param array<string, mixed> $variant
     * @return array<string, mixed>|null
     */
    private function buildProcessPayloadFromHtmlDisk(string $fullUri, array $variant): ?array
    {
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if ($fullUri === '' || !KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }
        // Query variants read …/~q/{sha1}/ (same Store mapping as publish/serve).
        $htmlDisk = FpcHtmlDiskStore::read($fullUri, 'identity');
        if (!\is_array($htmlDisk)) {
            $htmlDisk = FpcHtmlDiskStore::read($fullUri, 'gzip, deflate, br');
        }
        if (!\is_array($htmlDisk)) {
            return null;
        }
        $raw = (string)($htmlDisk['body'] ?? '');
        $diskPath = \trim((string)($htmlDisk['path'] ?? ''));
        if ($raw === '' || $diskPath === '' || !\is_file($diskPath)) {
            return null;
        }
        $encoding = ($htmlDisk['encoding'] ?? null) === 'br'
            ? self::FPC_BODY_FILE_ENCODING_BROTLI
            : self::FPC_BODY_FILE_ENCODING_IDENTITY;
        $policyTtl = (int)($this->effectiveFpcPolicy($fullUri)['ttl'] ?? self::MAX_STALE_TTL_SECONDS);
        if ($policyTtl <= 0) {
            $policyTtl = self::MAX_STALE_TTL_SECONDS;
        }
        // Process L1 must stay pointer-only for multi-100KiB homepage bodies
        // (PROCESS_FPC_INLINE_MAX_BYTES). Point at live html-disk authority.
        $payload = [
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [
                'Content-Type' => 'text/html; charset=utf-8',
            ],
            'policy_ttl' => $policyTtl,
            self::UNIFIED_CACHE_EXPIRES_AT_KEY => \microtime(true) + $policyTtl,
            self::VARIANT_PAYLOAD_KEY => $variant,
            self::UNIFIED_CACHE_FPC_BODY_FILE_KEY => [
                'path' => $diskPath,
                'bytes' => \strlen($raw),
                'encoding' => $encoding,
            ],
        ];
        $hydrated = $this->hydrateSharedPayload($payload);
        if (!$this->payloadHasAuthoritativeBody($hydrated)) {
            return null;
        }
        $body = $this->resolvePlaintextBody($hydrated) ?? '';
        if ($body === '' || !\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
            return null;
        }

        return $this->stripPlaintextWhenBrotliAuthority($hydrated);
    }

    /**
     * Rehydrate the exact anonymous FPC entry published by an internal
     * homepage prime. Unlike the public pre-router fast path, this method does
     * not reconstruct Store/Channel scope from raw cookies: it accepts only a
     * receipt whose cache key matches its SHA-256 identity digest.
     *
     * @param array<string, mixed> $receipt
     */
    public function warmProcessCacheForInternalReceipt(
        array $receipt,
        bool $forceSharedRead = false
    ): bool {
        $cacheKey = $this->internalHomepageReceiptCacheKey($receipt);
        if ($cacheKey === null) {
            return false;
        }
        if (!$forceSharedRead && $this->getProcessCachedPayload($cacheKey) !== null) {
            return true;
        }

        $cached = $this->cache()->get($cacheKey);
        if (\is_array($cached)) {
            $cached = $this->hydrateSharedPayload($cached);
        }
        if (!$this->payloadHasAuthoritativeBody($cached)) {
            return false;
        }

        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '') {
            return false;
        }

        $cached = $this->prepareCachedPayloadForFastHit($cacheKey, $cached, $body, true);
        if ($cached === null) {
            return false;
        }

        $this->setProcessCachedPayload($cacheKey, $cached);
        $this->deleteProcessCachedFormattedResponsesForPayload($cacheKey);
        return $this->getProcessCachedPayload($cacheKey) !== null;
    }

    /**
     * Format only the process-local entry identified by an internal receipt.
     * It never falls back to Shared L2, stale data, rendering, or a public
     * pre-router scope guess, so READY proves the preceding exact rehydrate.
     *
     * @param array<string, mixed> $receipt
     * @return array{response:string,source:string,bytes:int}|null
     */
    public function getFormattedProcessCachedResponseForInternalReceipt(
        array $receipt,
        bool $keepAlive = false,
        string $requestMethod = 'GET',
        string $acceptHeader = '',
        string $acceptEncoding = '',
        bool $decorateRequest = false,
    ): ?array {
        $requestMethod = \strtoupper(\trim($requestMethod) ?: 'GET');
        if (($requestMethod !== 'GET' && $requestMethod !== 'HEAD')
            || !$this->acceptHeaderAllowsHtml($acceptHeader)
            || \stripos($acceptHeader, 'text/event-stream') !== false
        ) {
            return null;
        }
        $cacheKey = $this->internalHomepageReceiptCacheKey($receipt);
        if ($cacheKey === null) {
            return null;
        }

        $cached = $this->getProcessCachedPayload($cacheKey);
        if (!\is_array($cached)) {
            return null;
        }
        if (!$this->payloadHasAuthoritativeBody($cached)) {
            return null;
        }
        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '') {
            return null;
        }
        $cached = $this->prepareCachedPayloadForFastHit($cacheKey, $cached, $body, false);
        if ($cached === null) {
            return null;
        }

        $variant = $cached[self::VARIANT_PAYLOAD_KEY] ?? [];
        if (!\is_array($variant)) {
            return null;
        }

        $encoding = $this->resolveHitContentEncoding($acceptEncoding, $cached);
        // Internal READY probes retain the public formatted cache. A browser
        // request gets a private Response, decorated only after cache lookup.
        if (!$decorateRequest && $requestMethod === 'GET' && $encoding !== null) {
            $formattedKey = $this->buildFormattedFastHttpCacheKey($cacheKey, $encoding);
            $formatted = $this->getProcessCachedFormattedResponse($formattedKey);
            if ($formatted === null) {
                $formatted = $this->buildFormattedEncodedKeepAliveResponse(
                    $cached,
                    'process-formatted',
                    $encoding,
                );
                if ($formatted !== null) {
                    $this->setProcessCachedFormattedResponse(
                        $formattedKey,
                        $formatted,
                        $this->payloadRemainingTtlSeconds($cached),
                    );
                }
            }
            if ($formatted !== null) {
                return [
                    'response' => $this->withFormattedResponseConnection($formatted, $keepAlive),
                    'source' => 'process-formatted',
                    'bytes' => \strlen($formatted),
                ];
            }
        }

        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody($cached, $acceptEncoding, $cacheKey);
        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'HIT');
        $response->setHeader('X-Weline-FPC-Source', 'process');
        $this->applyFpcHitEdgeCacheHeaders($response, false, $cached);
        $this->applyFpcHitPerformanceHeaders($response, 'process', $variant);
        $this->ensureVaryHeader($response, 'Cookie');
        $response->markTelemetryPrepared();

        if ($decorateRequest) {
            $response = $this->markCacheHit($response);
        }
        $http = $response->toHttpString($keepAlive);
        if ($requestMethod === 'HEAD') {
            $headerEnd = \strpos($http, "\r\n\r\n");
            if ($headerEnd !== false) {
                $http = \substr($http, 0, $headerEnd + 4);
            }
        }

        return [
            'response' => $http,
            'source' => 'process',
            'bytes' => $decorateRequest ? \strlen($http) : \strlen($responseBody),
        ];
    }

    /**
     * Serve the existing stale copy after the fresh receipt payload expires.
     * The exact receipt is still checked against current scope, policy and
     * namespace before the stale key is read; this never reconstructs a
     * storefront variant from an anonymous transport request.
     *
     * @param array<string, mixed> $receipt
     * @return array{response:string,source:string,bytes:int}|null
     */
    public function getFormattedStaleCachedResponseForInternalReceipt(
        array $receipt,
        bool $keepAlive = false,
        string $requestMethod = 'GET',
        string $acceptHeader = '',
        string $acceptEncoding = '',
        bool $decorateRequest = false,
        bool $processOnly = false,
    ): ?array {
        $requestMethod = \strtoupper(\trim($requestMethod) ?: 'GET');
        if (!\in_array($requestMethod, ['GET', 'HEAD'], true)
            || !$this->acceptHeaderAllowsHtml($acceptHeader)
            || \stripos($acceptHeader, 'text/event-stream') !== false
        ) {
            return null;
        }
        $freshKey = $this->internalHomepageReceiptCacheKey($receipt);
        $previousGenerationSoftServe = false;
        if ($freshKey === null) {
            $freshKey = $this->internalHomepageReceiptSoftServeCacheKey($receipt);
            $previousGenerationSoftServe = $freshKey !== null;
        }
        if ($freshKey === null) {
            return null;
        }
        $staleKey = $this->buildStaleCacheKey($freshKey);
        $cached = $this->getProcessCachedPayload($staleKey);
        $source = $previousGenerationSoftServe
            ? 'stale-previous-generation-process'
            : 'stale-process';
        if ($cached === null && $previousGenerationSoftServe) {
            $cached = $this->getProcessCachedPayload($freshKey);
            if (\is_array($cached)) {
                $staleKey = $freshKey;
                $source = 'stale-previous-generation-fresh-process';
            }
        }
        if ($cached === null && !$processOnly) {
            self::cooperativeBuildYield();
            $lookupKey = $staleKey;
            $cached = $this->cache()->get($lookupKey);
            if (\is_array($cached)) {
                $cached = $this->hydrateSharedPayload($cached);
                $source = $previousGenerationSoftServe
                    ? 'stale-previous-generation-shared'
                    : 'stale-shared';
            } elseif ($previousGenerationSoftServe) {
                $cached = $this->cache()->get($freshKey);
                if (\is_array($cached)) {
                    $cached = $this->hydrateSharedPayload($cached);
                    $staleKey = $freshKey;
                    $source = 'stale-previous-generation-fresh-shared';
                }
            }
        }
        if (!\is_array($cached) || !$this->payloadHasAuthoritativeBody($cached)) {
            return null;
        }
        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '' || !\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
            return null;
        }
        $cached = $this->prepareCachedPayloadForFrameworkHit($staleKey, $cached, $body, false, true);
        if ($cached === null) {
            return null;
        }
        $variant = $cached[self::VARIANT_PAYLOAD_KEY] ?? [];
        if (!\is_array($variant)) {
            return null;
        }
        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody($cached, $acceptEncoding, $staleKey);
        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'STALE');
        if ($previousGenerationSoftServe) {
            $response->setHeader('X-Weline-FPC-Source', 'previous-generation-receipt');
        }
        $this->applyFpcHitEdgeCacheHeaders($response, true, $cached);
        $this->applyFpcHitPerformanceHeaders($response, $source, $variant, true);
        $this->ensureVaryHeader($response, 'Cookie');
        $response->markTelemetryPrepared();
        if ($decorateRequest) {
            $response = $this->markCacheHit($response);
        }
        $http = $response->toHttpString($keepAlive);
        if ($requestMethod === 'HEAD') {
            $headerEnd = \strpos($http, "\r\n\r\n");
            if ($headerEnd !== false) {
                $http = \substr($http, 0, $headerEnd + 4);
            }
        }
        return ['response' => $http, 'source' => $source, 'bytes' => \strlen($http)];
    }

    public function isLocalizedHomepageFullUri(string $fullUri): bool
    {
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $this->isEditorOrPreviewRequest($fullUri)
        ) {
            return false;
        }

        try {
            $path = (string)(\parse_url($fullUri, \PHP_URL_PATH) ?: '/');
        } catch (\ValueError) {
            return false;
        }
        $path = State::stripWebsitePathPrefix($path, $this->currentWebsiteUrlForPathVariant());
        $segments = \array_values(\array_filter(
            \explode('/', \trim($path, '/')),
            static fn(string $segment): bool => $segment !== '',
        ));
        $localized = State::resolveLocalizationFromPathSegments($segments);

        return (int)$localized['area_offset'] === 0
            && (int)$localized['consumed'] > 0
            && $localized['remaining'] === []
            && ((string)$localized['language'] !== '' || (string)$localized['currency'] !== '');
    }

    /**
     * Resolve only an exact anonymous localized-homepage identity already
     * captured after Framework froze every Storefront cache-key dimension.
     * This method never reconstructs scope and never reads Shared L2.
     *
     * @return array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}|null
     */
    public function resolveLocalizedHomepageProcessReceipt(
        string $requestFullUri,
        string $cookieHeader = ''
    ): ?array {
        $receipt = $this->resolveHomepageProcessReceipt($requestFullUri, $cookieHeader);

        return $receipt !== null && $this->isLocalizedHomepageFullUri($requestFullUri)
            ? $receipt
            : null;
    }

    /**
     * Resolve an exact anonymous root-homepage identity learned from a
     * successful Framework FPC publish or hit in this Worker.
     *
     * @return array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}|null
     */
    public function resolveRootHomepageProcessReceipt(
        string $requestFullUri,
        string $cookieHeader = ''
    ): ?array {
        $receipt = $this->resolveHomepageProcessReceipt($requestFullUri, $cookieHeader);

        return $receipt !== null && $this->isRootHomepageFullUri($requestFullUri)
            ? $receipt
            : null;
    }

    /** Keep an exact natural-hit identity available after its fresh body expires. */
    public function resolveRootHomepageStaleReceipt(
        string $requestFullUri,
        string $cookieHeader = ''
    ): ?array {
        // Guest shell identity ignores request cookies (compat arg retained).
        unset($cookieHeader);
        if (!$this->isRootHomepageFullUri($requestFullUri)) {
            return null;
        }
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($requestFullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }
        $receiptIndex = \hash('sha256', $fullUri);
        $receipt = self::$processLocalizedHomepageReceipts[$receiptIndex] ?? null;
        if (!\is_array($receipt)
            || !\hash_equals((string)($receipt['full_uri'] ?? ''), $fullUri)
        ) {
            return null;
        }
        // Worker transport READY/stale stays generation-strict. Previous-generation
        // soft-serve is Framework rebuild-wait only (see tryPreviousGeneration...).
        if ($this->internalHomepageReceiptCacheKey($receipt) === null) {
            return null;
        }

        return $receipt;
    }

    /**
     * @return array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}|null
     */
    private function resolveHomepageProcessReceipt(
        string $requestFullUri,
        string $cookieHeader
    ): ?array {
        // Public guest homepage receipt is cookie-independent; signed-in HIT
        // reuses the same Process identity (Account soft-reconciles chrome).
        unset($cookieHeader);

        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($requestFullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }

        $receiptIndex = \hash('sha256', $fullUri);
        $receipt = self::$processLocalizedHomepageReceipts[$receiptIndex] ?? null;
        if (!\is_array($receipt)
            || !\hash_equals((string)($receipt['full_uri'] ?? ''), $fullUri)
        ) {
            return null;
        }

        $cacheKey = $this->internalHomepageReceiptCacheKey($receipt);
        if ($cacheKey === null) {
            unset(self::$processLocalizedHomepageReceipts[$receiptIndex]);
            return null;
        }
        if ($this->getProcessCachedPayload($cacheKey) === null) {
            // Process L1 may have been evicted by later multi-MB warmup pages
            // while Shared still holds the published payload. Rehydrate instead
            // of dropping the receipt (that caused homepage-ready-but-receipt-missing).
            try {
                $shared = $this->cache()->get($cacheKey);
                if (\is_array($shared)) {
                    $shared = $this->hydrateSharedPayload($shared);
                }
                if (\is_array($shared) && $this->payloadHasAuthoritativeBody($shared)) {
                    $this->setProcessCachedPayload($cacheKey, $shared);
                }
            } catch (\Throwable) {
                $shared = null;
            }
            if ($this->getProcessCachedPayload($cacheKey) === null) {
                // The fresh body has expired. Preserve the validated receipt
                // for a bounded stale lookup in the Worker transport path.
                return null;
            }
        }

        unset(self::$processLocalizedHomepageReceipts[$receiptIndex]);
        self::$processLocalizedHomepageReceipts[$receiptIndex] = $receipt;

        return $receipt;
    }

    private function isRootHomepageFullUri(string $fullUri): bool
    {
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $this->isEditorOrPreviewRequest($fullUri)
        ) {
            return false;
        }

        try {
            $parts = \parse_url($fullUri);
        } catch (\ValueError) {
            return false;
        }
        if (!\is_array($parts) || \trim((string)($parts['query'] ?? '')) !== '') {
            return false;
        }

        $path = (string)($parts['path'] ?? '/');
        $path = State::stripWebsitePathPrefix($path, $this->currentWebsiteUrlForPathVariant());

        return \trim($path, '/') === '';
    }

    private function isRootCatalogProductsFullUri(string $fullUri): bool
    {
        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $this->isEditorOrPreviewRequest($fullUri)
        ) {
            return false;
        }

        try {
            $parts = \parse_url($fullUri);
        } catch (\ValueError) {
            return false;
        }
        if (!\is_array($parts) || \trim((string)($parts['query'] ?? '')) !== '') {
            return false;
        }

        $path = (string)($parts['path'] ?? '/');
        $path = State::stripWebsitePathPrefix($path, $this->currentWebsiteUrlForPathVariant());
        $normalized = \strtolower(\trim($path, '/'));

        return $normalized === 'products';
    }

    /**
     * Return the exact anonymous FPC identity used by the current homepage
     * prime. Public requests can never obtain this receipt: the predicate
     * requires transport-injected server markers which HTTP headers cannot
     * create on their own.
     *
     * @return array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}|null
     */
    public function currentInternalHomepageWarmupReceipt(): ?array
    {
        if (!InternalHomepagePrime::isCurrentRequest()
            || TransactionContext::activeTransactionConnectionCount() > 0
        ) {
            return null;
        }

        $publishedReceipt = RequestContext::get(self::INTERNAL_HOMEPAGE_RECEIPT_CONTEXT_KEY);
        if (\is_array($publishedReceipt)
            && (int)($publishedReceipt['version'] ?? 0) === 2
            && (string)($publishedReceipt['method'] ?? '') === 'GET'
            && KeyBuilder::isValidFullPageCacheKey((string)($publishedReceipt['full_uri'] ?? ''))
            && \preg_match('/^[a-f0-9]{64}$/D', (string)($publishedReceipt['identity_digest'] ?? '')) === 1
        ) {
            return $publishedReceipt;
        }

        $fullUri = $this->getCacheKeyFullUri();
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }

        $variant = $this->buildCurrentFpcVariant();
        if ($this->privateSessionTokenFromVariant($variant) !== '') {
            return null;
        }
        $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, 'GET', $variant);

        return $this->buildInternalHomepageWarmupReceipt($fullUri, $variant, $cacheKey);
    }

    /**
     * Capture the exact identity that was used to publish or serve the
     * internal homepage prime. The caller supplies the already-resolved
     * full URI, variant and unified key so later Context mutations cannot
     * produce a different receipt.
     *
     * @param array<string, mixed> $variant
     * @return array{version:int,full_uri:string,method:string,cookie_header:string,identity_digest:string,cache_key:string,scope_identity:array,namespace_fingerprint:string}|null
     */
    private function buildInternalHomepageWarmupReceipt(
        string $fullUri,
        array $variant,
        string $unifiedCacheKey
    ): ?array {
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $unifiedCacheKey === ''
            || $this->privateSessionTokenFromVariant($variant) !== ''
        ) {
            return null;
        }

        $context = StorefrontCacheKeyContext::current();
        // 只能发布当前请求已经冻结的公共范围；事务内回执不能成为 Worker 公共入口。
        if (TransactionContext::activeTransactionConnectionCount() > 0
            || !$context instanceof StorefrontCacheKeyContext
            || !$context->hasCompleteFrozenScope()
            || !is_string($context->namespaceFingerprint)
            || (isset($variant['cache_version'])
                && !hash_equals($context->cacheKeyFingerprint, (string)$variant['cache_version']))
        ) {
            return null;
        }

        $policy = $this->effectiveFpcPolicy($fullUri);
        if (!$policy['enabled']) {
            return null;
        }

        // Locale/currency identity lives in full_uri + cache_key/variant.
        // Prefer empty cookie_header so preference cookies are not implied.
        $cookieHeader = '';
        // FPC-composed fingerprint (base Scope vector ∪ path Extra), not the
        // path-stable context bag used by Phrase/HotCache.
        $namespaceFingerprint = $this->fpcNamespaceFingerprint($fullUri);
        self::rememberHomepageReceiptFingerprint($unifiedCacheKey, $namespaceFingerprint);

        return [
            'version' => 2,
            'full_uri' => $fullUri,
            'method' => 'GET',
            'cookie_header' => $cookieHeader,
            'identity_digest' => \hash('sha256', $unifiedCacheKey),
            'cache_key' => $unifiedCacheKey,
            'scope_identity' => $context->scopeIdentity->toArray(),
            'namespace_fingerprint' => $namespaceFingerprint,
            'policy_fingerprint' => $policy['policy_fingerprint'],
            'policy_path' => $this->policyPath($fullUri),
            'lang' => $context->lang,
            'default_locale' => $context->defaultLocale,
            'translation_locales' => $context->translationLocales,
            'page_generation' => StorefrontCacheKeyContext::pageGenerationValue(),
            // fpc:clear --url 水位判定基准：早于水位的进程 L1 回执一律退场。
            'registered_at' => \time(),
        ];
    }

    /** @param array<string, mixed> $variant */
    private function registerLocalizedHomepageProcessReceipt(
        string $fullUri,
        array $variant,
        string $cacheKey
    ): void {
        $fullUri = $this->canonicalizeFullUriForCacheKey($fullUri);
        if (!$this->isLocalizedHomepageFullUri($fullUri)
            || $this->getProcessCachedPayload($cacheKey) === null
        ) {
            return;
        }

        $this->registerHomepageProcessReceipt($fullUri, $variant, $cacheKey);
    }

    /** @param array<string, mixed> $variant */
    private function registerRootHomepageProcessReceipt(
        string $fullUri,
        array $variant,
        string $cacheKey
    ): void {
        $fullUri = $this->canonicalizeFullUriForCacheKey($fullUri);
        if (!$this->isRootHomepageFullUri($fullUri)
            || $this->currentRequestCookieHeader() !== ''
            || $this->getProcessCachedPayload($cacheKey) === null
        ) {
            return;
        }

        $this->registerHomepageProcessReceipt($fullUri, $variant, $cacheKey);
        // A validated Shared HIT can be the first root body seen by a new
        // Worker. Offer its exact receipt to proof-only recovery just as a
        // MISS publisher does; the background path still verifies Shared.
        if (Runtime::isWls()) {
            $receipt = self::$processLocalizedHomepageReceipts[\hash('sha256', $fullUri)] ?? null;
            if (\is_array($receipt) && ($receipt['cache_key'] ?? '') === $cacheKey) {
                \Weline\Framework\Runtime\HomepageCanonicalPublicationBroker::note($receipt);
            }
        }
    }

    /**
     * Pin cookieless `/products` Process L1 the same way homepage receipts pin
     * `/`. Locale multi-MB warmup must not evict the catalog representative and
     * force a second full SSR before the first public/probe MISS window closes.
     *
     * @param array<string, mixed> $variant
     */
    private function registerRootCatalogProcessReceipt(
        string $fullUri,
        array $variant,
        string $cacheKey
    ): void {
        $fullUri = $this->canonicalizeFullUriForCacheKey($fullUri);
        if (!$this->isRootCatalogProductsFullUri($fullUri)
            || $this->currentRequestCookieHeader() !== ''
            || $this->getProcessCachedPayload($cacheKey) === null
        ) {
            return;
        }

        $receipt = $this->buildInternalHomepageWarmupReceipt($fullUri, $variant, $cacheKey);
        if ($receipt === null) {
            return;
        }

        $receiptIndex = \hash('sha256', $fullUri);
        unset(self::$processCriticalCatalogReceipts[$receiptIndex]);
        self::$processCriticalCatalogReceipts[$receiptIndex] = $receipt;
        while (\count(self::$processCriticalCatalogReceipts)
            > self::PROCESS_CRITICAL_CATALOG_RECEIPT_MAX_ITEMS
        ) {
            \array_shift(self::$processCriticalCatalogReceipts);
        }
    }

    /** @param array<string, mixed> $variant */
    private function registerHomepageProcessReceipt(
        string $fullUri,
        array $variant,
        string $cacheKey
    ): void {
        $receipt = $this->buildInternalHomepageWarmupReceipt($fullUri, $variant, $cacheKey);
        if ($receipt === null) {
            return;
        }

        $receiptIndex = \hash('sha256', $fullUri);
        unset(self::$processLocalizedHomepageReceipts[$receiptIndex]);
        self::$processLocalizedHomepageReceipts[$receiptIndex] = $receipt;
        while (\count(self::$processLocalizedHomepageReceipts)
            > self::PROCESS_LOCALIZED_HOMEPAGE_RECEIPT_MAX_ITEMS
        ) {
            \array_shift(self::$processLocalizedHomepageReceipts);
        }
    }

    private function currentRequestCookieHeader(): string
    {
        return \trim((string)(
            Context::getCurrent()?->server('HTTP_COOKIE', '')
            ?: WelineEnv::server('HTTP_COOKIE', '')
            ?: WelineEnv::get('server.http_cookie', '')
        ));
    }

    /**
     * READY / prime / formal HIT: receipt must match the current namespace generation.
     *
     * @param array<string, mixed> $receipt
     */
    private function internalHomepageReceiptCacheKey(array $receipt): ?string
    {
        return $this->resolveHomepageReceiptCacheKey($receipt, true);
    }

    /**
     * Whether a receipt still belongs to the current namespace/policy/scope
     * generation. Callers that must fail closed (no previous-generation
     * soft-serve) use this before serving a process/shared stale payload.
     *
     * @param array<string, mixed> $receipt
     */
    public function isInternalHomepageReceiptCurrent(array $receipt): bool
    {
        return $this->internalHomepageReceiptCacheKey($receipt) !== null;
    }

    /**
     * Rebuild-window soft-serve: same URI/scope/lang/policy identity may reuse
     * a previous-generation homepage receipt body as STALE only.
     *
     * @param array<string, mixed> $receipt
     */
    private function internalHomepageReceiptSoftServeCacheKey(array $receipt): ?string
    {
        // Only a fingerprint this process published may open the previous
        // generation. A caller-supplied random fingerprint is not continuity.
        if (!self::publishedHomepageReceiptFingerprint($receipt)) {
            return null;
        }

        return $this->resolveHomepageReceiptCacheKey($receipt, false);
    }

    private static function rememberHomepageReceiptFingerprint(
        string $cacheKey,
        string $fingerprint,
    ): void {
        $cacheKey = \strtolower(\trim($cacheKey));
        $fingerprint = \strtolower(\trim($fingerprint));
        if (\preg_match('/^[a-f0-9]{16}$/D', $cacheKey) !== 1
            || \preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
        ) {
            return;
        }

        $known = self::$processHomepageReceiptFingerprints[$cacheKey] ?? [];
        unset($known[$fingerprint]);
        $known[$fingerprint] = true;
        while (\count($known) > self::PROCESS_HOMEPAGE_FINGERPRINT_LEDGER_MAX_FINGERPRINTS) {
            \array_shift($known);
        }
        unset(self::$processHomepageReceiptFingerprints[$cacheKey]);
        self::$processHomepageReceiptFingerprints[$cacheKey] = $known;
        while (\count(self::$processHomepageReceiptFingerprints)
            > self::PROCESS_HOMEPAGE_FINGERPRINT_LEDGER_MAX_CACHE_KEYS
        ) {
            \array_shift(self::$processHomepageReceiptFingerprints);
        }
    }

    /** @param array<string, mixed> $receipt */
    private static function publishedHomepageReceiptFingerprint(array $receipt): bool
    {
        $cacheKey = \strtolower(\trim((string)($receipt['cache_key'] ?? '')));
        $fingerprint = \strtolower(\trim((string)($receipt['namespace_fingerprint'] ?? '')));

        return \preg_match('/^[a-f0-9]{16}$/D', $cacheKey) === 1
            && \preg_match('/^[a-f0-9]{64}$/D', $fingerprint) === 1
            && isset(self::$processHomepageReceiptFingerprints[$cacheKey][$fingerprint]);
    }

    /**
     * @param array<string, mixed> $receipt
     */
    private function resolveHomepageReceiptCacheKey(
        array $receipt,
        bool $requireMatchingNamespaceFingerprint
    ): ?string {
        if ((int)($receipt['version'] ?? 0) !== 2
            || TransactionContext::activeTransactionConnectionCount() > 0
            || \strtoupper(\trim((string)($receipt['method'] ?? ''))) !== 'GET'
        ) {
            return null;
        }

        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim((string)($receipt['full_uri'] ?? '')));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)
            || $this->isEditorOrPreviewRequest($fullUri)
            || $this->isExcludedFrontendPath($fullUri)
            // fpc:clear --url 落水位后，早于水位的进程 L1 回执（READY 与 soft-serve
            // 同判）不得把已清理内容复活；同刻不判作废，与 payload 水位语义一致。
            || \Weline\Framework\Http\Fpc\FpcPurgeWatermark::purgedAt($fullUri)
                > (int)($receipt['registered_at'] ?? 0)
            || $this->cookieHeaderHasLoggedInFrontendSession(
                (string)($receipt['cookie_header'] ?? ''),
                $fullUri,
            )
        ) {
            return null;
        }

        $cacheKey = \strtolower(\trim((string)($receipt['cache_key'] ?? '')));
        $identityDigest = \strtolower(\trim((string)($receipt['identity_digest'] ?? '')));
        if (\preg_match('/^[a-f0-9]{16}$/D', $cacheKey) !== 1
            || \preg_match('/^[a-f0-9]{64}$/D', $identityDigest) !== 1
            || !\hash_equals($identityDigest, \hash('sha256', $cacheKey))
        ) {
            return null;
        }

        // 旧回执缺少版本证据时安全回落。每个请求由 NamespaceGenerationSnapshot
        // 首次读取 @clock，同请求重复核验只读已冻结向量，不依赖广播是否送达。
        $policyFingerprint = $receipt['policy_fingerprint'] ?? null;
        $policyPath = $receipt['policy_path'] ?? null;
        if (!is_string($policyFingerprint) || $policyFingerprint === ''
            || !is_string($policyPath) || !str_starts_with($policyPath, '/')) {
            return null;
        }
        $scope = $receipt['scope_identity'] ?? null;
        $fingerprint = $receipt['namespace_fingerprint'] ?? null;
        $lang = $receipt['lang'] ?? null;
        $defaultLocale = $receipt['default_locale'] ?? null;
        $translationLocales = $receipt['translation_locales'] ?? null;
        if (!is_array($scope) || !is_string($fingerprint)
            || !is_string($lang) || !is_string($defaultLocale) || !is_array($translationLocales)
            || $translationLocales !== \Weline\Framework\Phrase\LocaleFallbackChain::candidates($lang, $defaultLocale)
            || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
        ) {
            return null;
        }
        try {
            $identity = ScopeIdentity::fromArray($scope);
            $policy = $this->effectiveFpcPolicy($fullUri, $identity, $policyPath);
            if (!$policy['enabled'] || !hash_equals($policyFingerprint, $policy['policy_fingerprint'])) {
                return null;
            }
            $currentFingerprint = $this->storefrontCacheKeyContextResolver()->fingerprintForIdentity($identity, $translationLocales, $policyPath);
            if ($requireMatchingNamespaceFingerprint) {
                if (!hash_equals($fingerprint, $currentFingerprint)) {
                    return null;
                }
            } elseif (hash_equals($fingerprint, $currentFingerprint)) {
                // Soft-serve is only for previous-generation continuity; current
                // generation must keep using the READY/HIT path.
                return null;
            }
            // 页面世代不同就不用这份回执。旧回执留在内存里，不删，回滚后世代对齐还能命中。
            $receiptGeneration = \trim((string)($receipt['page_generation'] ?? ''));
            $currentGeneration = \trim(StorefrontCacheKeyContext::pageGenerationValue());
            if ($receiptGeneration === '' || $currentGeneration === ''
                || !\hash_equals($receiptGeneration, $currentGeneration)
            ) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $cacheKey;
    }

    /**
     * Serve a previously published anonymous homepage body while the current
     * namespace generation rebuilds. Does not open general cross-generation stale.
     *
     * @return array{payload:array,cache_key:string,cache_source:string,payload_fetched:bool}|null
     */
    private function tryPreviousGenerationHomepageSoftServePayload(string $method): ?array
    {
        $method = $this->normalizeCacheMethod($method);
        if ($method !== 'GET') {
            return null;
        }
        $fullUri = $this->getCacheKeyFullUri();
        if (!$this->isRootHomepageFullUri($fullUri) || $this->currentRequestCookieHeader() !== '') {
            return null;
        }
        $receiptIndex = \hash('sha256', $fullUri);
        $receipt = self::$processLocalizedHomepageReceipts[$receiptIndex] ?? null;
        if (!\is_array($receipt)
            || !\hash_equals((string)($receipt['full_uri'] ?? ''), $fullUri)
        ) {
            return null;
        }
        $freshKey = $this->internalHomepageReceiptSoftServeCacheKey($receipt);
        if ($freshKey === null) {
            return null;
        }

        $candidates = [
            [$this->buildStaleCacheKey($freshKey), 'stale-previous-generation-process', 'stale-previous-generation-shared'],
            [$freshKey, 'stale-previous-generation-fresh-process', 'stale-previous-generation-fresh-shared'],
        ];
        foreach ($candidates as [$cacheKey, $processSource, $sharedSource]) {
            $cached = $this->getProcessCachedPayload($cacheKey);
            $payloadFetched = false;
            $cacheSource = $processSource;
            if ($cached === null) {
                $cached = $this->cache()->get($cacheKey);
                $payloadFetched = \is_array($cached);
                $cacheSource = $payloadFetched ? $sharedSource : $cacheSource;
                if ($payloadFetched) {
                    $cached = $this->hydrateSharedPayload($cached);
                }
            }
            if (\is_array($cached) && $this->payloadHasAuthoritativeBody($cached)) {
                return [
                    'payload' => $cached,
                    'cache_key' => $cacheKey,
                    'cache_source' => $cacheSource,
                    'payload_fetched' => $payloadFetched,
                ];
            }
        }

        return null;
    }

    /**
     * Worker-native FPC hit path. It intentionally depends only on the raw
     * request facts so a cached page can bypass App/Router bootstrap entirely.
     *
     * @return array{response:string,source:string,bytes:int}|null
     */
    public function getFormattedCachedResponseForFullUri(
        string $fullUri,
        string $method,
        string $acceptHeader,
        string $acceptEncoding,
        string $cookieHeader,
        bool $keepAlive,
        bool $processOnly = false
    ): ?array {
        $method = \strtoupper(\trim($method) ?: 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        if (!$this->acceptHeaderAllowsHtml($acceptHeader)) {
            return null;
        }
        $cacheMethod = $this->normalizeCacheMethod($method);

        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return null;
        }
        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return null;
        }
        if (\stripos($acceptHeader, 'text/event-stream') !== false) {
            return null;
        }
        $hitEncoding = $this->resolveHitContentEncoding($acceptEncoding, null);
        $privateSessionToken = '';
        // Public FPC key is the anonymous shell. Login cookies must not select a
        // private-session token (P1a stays off) and must not skip this lookup.
        // When legacy Shared rebuild is gated off, still serve Layer B Process L1
        // before falling through to Layer A html-disk (do not skip Process adopt).
        $allowLegacyShared = $this->legacyPreRouterFpcAllowed();
        if ($this->isEditorOrPreviewRequest($fullUri) || $this->isExcludedFrontendPath($fullUri)) {
            return null;
        }

        if (!$this->effectiveFpcPolicy($fullUri)['enabled']) {
            // Persist-until-purge: Extra policy may be gone while cold disk remains.
            $processFirst = $this->tryFormattedProcessL1HitForFullUri(
                $fullUri,
                $cacheMethod,
                $method,
                $acceptEncoding,
                $cookieHeader,
                $keepAlive,
                $hitEncoding,
            );
            if ($processFirst !== null) {
                return $processFirst;
            }

            return $this->tryFormattedColdDiskDurableHit(
                $fullUri,
                $method,
                $acceptEncoding,
                $cookieHeader,
                $keepAlive,
            );
        }
        $variant = $this->buildFpcVariantFromCookieHeader($cookieHeader, $fullUri);
        $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, $cacheMethod, $variant);
        $payloadCacheKey = $cacheKey;
        $source = 'process';
        $cached = $this->getProcessCachedPayload($cacheKey);
        if ($cached === null && !$allowLegacyShared) {
            // Layer B miss → Layer A html-disk (no Shared rebuild on this gate).
            return $this->tryFormattedColdDiskDurableHit(
                $fullUri,
                $method,
                $acceptEncoding,
                $cookieHeader,
                $keepAlive,
            );
        }
        if ($cached === null) {
            if ($processOnly) {
                return null;
            }

            if ($method === 'GET' && $hitEncoding !== null) {
                $formattedKey = $this->buildFormattedFastHttpCacheKey($cacheKey, $hitEncoding);
                $formatted = $this->getProcessCachedFormattedResponse($formattedKey);
                if ($formatted !== null) {
                    return [
                        'response' => $this->withFormattedResponseConnection($formatted, $keepAlive),
                        'source' => 'process-formatted',
                        'bytes' => \strlen($formatted),
                    ];
                }

                self::cooperativeBuildYield();
                $formatted = $this->cache()->get($formattedKey);
                if (\is_string($formatted) && \str_starts_with($formatted, 'HTTP/1.1 ')) {
                    $this->setProcessCachedFormattedResponse($formattedKey, $formatted);
                    return [
                        'response' => $this->withFormattedResponseConnection($formatted, $keepAlive),
                        'source' => 'shared',
                        'bytes' => \strlen($formatted),
                    ];
                }
            }

            self::cooperativeBuildYield();
            $cached = $this->cache()->get($cacheKey);
            if (\is_array($cached)) {
                $cached = $this->hydrateSharedPayload($cached);
            }
            if (!\is_array($cached)) {
                if ($privateSessionToken !== '') {
                    return null;
                }

                // Do not spend the fast path probing a build lock. Public pages
                // can directly try stale and fall through to normal rendering.
                $staleCacheKey = $this->buildStaleCacheKey($cacheKey);
                $payloadCacheKey = $staleCacheKey;
                $cached = $this->getProcessCachedPayload($staleCacheKey);
                $source = 'stale-process';
                if ($cached === null) {
                    self::cooperativeBuildYield();
                    $cached = $this->cache()->get($staleCacheKey);
                    if (\is_array($cached)) {
                        $cached = $this->hydrateSharedPayload($cached);
                    }
                    $source = \is_array($cached) ? 'stale-shared' : 'stale-miss';
                }
                if (!\is_array($cached)) {
                    // Persist-until-purge: cold disk outlives Shared Memory TTL/eviction.
                    return $this->tryFormattedColdDiskDurableHit(
                        $fullUri,
                        $method,
                        $acceptEncoding,
                        $cookieHeader,
                        $keepAlive,
                    );
                }
            } else {
                $source = 'shared';
            }
        }
        if (!\is_array($cached)) {
            return $this->tryFormattedColdDiskDurableHit(
                $fullUri,
                $method,
                $acceptEncoding,
                $cookieHeader,
                $keepAlive,
            );
        }

        if (!$this->payloadHasAuthoritativeBody($cached)) {
            return null;
        }

        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '') {
            return null;
        }

        $prePrepareCached = $cached;
        $cached = $this->prepareCachedPayloadForFastHit(
            $payloadCacheKey,
            $cached,
            $body,
            $source === 'shared'
        );
        if ($cached === null && $privateSessionToken === '') {
            // Soft-expired Shared/Process still authoritative until purge.
            $cached = $this->prepareCachedPayloadForFrameworkHit(
                $payloadCacheKey,
                $prePrepareCached,
                $body,
                false,
                true
            );
            if ($cached !== null && !\str_starts_with($source, 'stale-')) {
                $source = 'stale-' . $source;
            }
        }
        if ($cached === null) {
            return $privateSessionToken !== ''
                ? null
                : $this->tryFormattedColdDiskDurableHit(
                    $fullUri,
                    $method,
                    $acceptEncoding,
                    $cookieHeader,
                    $keepAlive,
                );
        }
        $encoding = $this->resolveHitContentEncoding($acceptEncoding, $cached);
        // $payloadCacheKey === $cacheKey here (assigned above), and every branch
        // below needs the same encoding-suffixed security-variant key
        // (buildFormattedFastHttpCacheKey: 实测 ~0.3–0.5ms/call). Build it once.
        $encodedFormattedKey = ($method === 'GET' && $encoding !== null)
            ? $this->buildFormattedFastHttpCacheKey($payloadCacheKey, $encoding)
            : null;
        if ($source === 'shared') {
            $this->setProcessCachedPayload($cacheKey, $cached);
            if ($encodedFormattedKey !== null) {
                $formatted = $this->buildFormattedEncodedKeepAliveResponse(
                    $cached,
                    'shared-formatted',
                    $encoding,
                );
                if ($formatted !== null) {
                    $this->setProcessCachedFormattedResponse($encodedFormattedKey, $formatted);
                    if ($this->shouldPublishSharedFormattedResponse($formatted)) {
                        $this->cache()->set($encodedFormattedKey, $formatted, max(1, $this->payloadRemainingTtlSeconds($cached) ?? 1));
                    }
                }
            }
        } elseif ($source === 'stale-shared') {
            $this->setProcessCachedPayload($payloadCacheKey, $cached);
            if ($encodedFormattedKey !== null) {
                $formatted = $this->buildFormattedEncodedKeepAliveResponse(
                    $cached,
                    'stale-shared-formatted',
                    $encoding,
                );
                if ($formatted !== null) {
                    $this->setProcessCachedFormattedResponse($encodedFormattedKey, $formatted, $this->staleTtlSeconds());
                    if ($this->shouldPublishSharedFormattedResponse($formatted)) {
                        $this->cache()->set($encodedFormattedKey, $formatted, $this->staleTtlSeconds());
                    }
                }
            }
        }

        if ($encodedFormattedKey !== null) {
            $formattedKey = $encodedFormattedKey;
            $formatted = $this->getProcessCachedFormattedResponse($formattedKey);
            if ($formatted === null) {
                $formattedSource = \str_starts_with($source, 'stale-')
                    ? $source . '-formatted'
                    : ($source === 'process' ? 'process-formatted' : $source . '-formatted');
                $formatted = $this->buildFormattedEncodedKeepAliveResponse(
                    $cached,
                    $formattedSource,
                    $encoding,
                );
                if ($formatted !== null) {
                    $ttl = \str_starts_with($source, 'stale-') ? $this->staleTtlSeconds() : null;
                    $this->setProcessCachedFormattedResponse($formattedKey, $formatted, $ttl);
                }
            }
            if ($formatted !== null) {
                return [
                    'response' => $this->withFormattedResponseConnection($formatted, $keepAlive),
                    'source' => $source . '-formatted',
                    'bytes' => \strlen($formatted),
                ];
            }
        }

        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody($cached, $acceptEncoding, $payloadCacheKey);

        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $isStale = \str_starts_with($source, 'stale-');
        $response->setHeader('X-Weline-FPC', $isStale ? 'STALE' : 'HIT');
        $this->applyFpcHitEdgeCacheHeaders($response, $isStale, $cached);
        $this->applyFpcHitPerformanceHeaders($response, $source, $variant, $isStale);
        $this->ensureVaryHeader($response, 'Cookie');
        $response->markTelemetryPrepared();

        $http = $response->toHttpString($keepAlive);
        if ($method === 'HEAD') {
            $headerEnd = \strpos($http, "\r\n\r\n");
            if ($headerEnd !== false) {
                $http = \substr($http, 0, $headerEnd + 4);
            }
        }

        return [
            'response' => $http,
            'source' => $source,
            'bytes' => \strlen($responseBody),
        ];
    }

    public function hasSharedCachedResponseForFullUri(
        string $fullUri,
        string $method = 'GET',
        string $cookieHeader = ''
    ): bool {
        $method = \strtoupper(\trim($method) ?: 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $fullUri = $this->canonicalizeFullUriForCacheKey(\trim($fullUri));
        if (!KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return false;
        }
        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return false;
        }
        if ($this->isEditorOrPreviewRequest($fullUri) || $this->isExcludedFrontendPath($fullUri)) {
            return false;
        }
        if (!$this->legacyPreRouterFpcAllowed()) {
            return false;
        }

        if (!$this->effectiveFpcPolicy($fullUri)['enabled']) {
            return false;
        }
        $variant = $this->buildFpcVariantFromCookieHeader($cookieHeader, $fullUri);
        $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, $this->normalizeCacheMethod($method), $variant);
        $cached = $this->cache()->get($cacheKey);
        if (\is_array($cached)) {
            $cached = $this->hydrateSharedPayload($cached);
        }

        return $this->payloadHasAuthoritativeBody($cached);
    }

    /**
     * 页面共享性门的唯一出口（页面与接口共用同一套判定）。
     *
     * 等价性说明：重构前这里是「必须接受 HTML + 非 SSE + 非编辑器预览 +
     * 非硬门 + policy.enabled」。现在这四条由
     * {@see ResponseShareabilityDecider} 统一判定，本方法只认 html 叶，
     * 因此页面行为逐条不变；接口叶（bq）改由
     * {@see canShareInterfaceResponse()} 放行。
     *
     * 环境开关 / 静态文件 / 后台 / 缓存键合法性属于传输层前提，
     * 与叶类型无关，故留在本方法内、不进决策器。
     */
    private function isFrontendResponseCacheAllowed(string $method): bool
    {
        $method = \strtoupper($method ?: 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return false;
        }

        if ((bool)WelineEnv::get('is_static_file', false) || (bool)WelineEnv::get('is_backend', false)) {
            return false;
        }
        // Document SSR ignores Authorization. API and query-bin never reach
        // this gate: isExcludedFrontendPath already drops those prefixes.

        $rawFullUri = $this->getRawFullUri();
        $cacheKeyFullUri = $this->getCacheKeyFullUri();
        if (!KeyBuilder::isValidFullPageCacheKey($rawFullUri) || !KeyBuilder::isValidFullPageCacheKey($cacheKeyFullUri)) {
            return false;
        }

        return $this->decideShareability($method, $rawFullUri)['leaf']
            === ResponseShareabilityDecider::LEAF_HTML;
    }

    /**
     * 采集请求态，交给唯一决策点 {@see ResponseShareabilityDecider}。
     *
     * 纯判定：不计数、不写头、不落盘——本方法每请求会被调 3~5 次（R1）。
     * 也不允许用实例属性记结果：本类实现 ProcessSharedInterface，实例跨请求复用（R2）。
     *
     * @param ?string $contentType 发布期传响应 Content-Type 用于定叶；
     *                             服务/读侧留空，按 Accept 定叶。
     * @return array{shareable: bool, leaf: string, reason: string, ttl: int}
     */
    private function decideShareability(string $method, string $fullUri, ?string $contentType = null): array
    {
        $policy = $this->effectiveFpcPolicy($fullUri);

        return (new ResponseShareabilityDecider())->decide([
            'method' => $method,
            'path' => $fullUri,
            'policy' => [
                'enabled' => ExtraAttributeParser::toBool($policy['enabled'] ?? false),
                'ttl' => (int)($policy['ttl'] ?? 0),
            ],
            'accepts_html' => $this->requestAcceptsFrontendHtml(),
            'accepts_json' => $this->requestAcceptsJsonPayload(),
            'has_logged_in_session' => $this->hasLoggedInFrontendSession(),
            'is_sse' => $this->requestHasSseAcceptHeader(),
            'is_editor_or_preview' => $this->isEditorOrPreviewRequest($fullUri),
            'is_excluded_path' => $this->isExcludedFrontendPath($fullUri),
            'content_type' => $contentType ?? '',
        ]);
    }

    /**
     * 接口（JSON / BinQuery wire）共享门：与页面门同一套判定，只认 bq 叶。
     * 传输层前提（环境开关 / 静态 / 后台 / 键合法性）与页面门完全一致。
     */
    private function canShareInterfaceResponse(string $method, ?string $contentType = null): bool
    {
        $method = \strtoupper($method ?: 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        if (!Env::get('cache.status.router_cache', 1) || !Env::get('cache.status.frontend_cache', 1)) {
            return false;
        }
        if ((bool)WelineEnv::get('is_static_file', false) || (bool)WelineEnv::get('is_backend', false)) {
            return false;
        }

        $rawFullUri = $this->getRawFullUri();
        if (!KeyBuilder::isValidFullPageCacheKey($rawFullUri)) {
            return false;
        }

        $decision = $this->decideShareability($method, $rawFullUri, $contentType);

        return $decision['shareable'] && $decision['leaf'] === ResponseShareabilityDecider::LEAF_BQ;
    }

    private function requestAcceptsJsonPayload(): bool
    {
        $accept = (string)(WelineEnv::server('HTTP_ACCEPT', '') ?: WelineEnv::get('server.http_accept', ''));
        if ($accept === '') {
            return false;
        }
        $accept = \strtolower($accept);

        return \str_contains($accept, 'application/json') || \str_contains($accept, '+json');
    }

    private function isEditorOrPreviewRequest(string $fullUri): bool
    {
        $facts = FpcBypassFactsBuilder::buildFromCurrentRequest($fullUri);
        $bypass = FpcBypassEvaluator::shouldBypass($facts);
        if ($bypass && (($facts['env']['cdn_fpc_dev_mode'] ?? '') === '1')) {
            $this->applyCdnFpcDevModeEdgeBypassHeader();
        }

        return $bypass;
    }

    /**
     * CDN Scope 开发模式旁路时出站声明边缘也不缓存（default-rules #4）；不误伤纯 Theme editor bypass。
     */
    private function applyCdnFpcDevModeEdgeBypassHeader(): void
    {
        try {
            RequestContext::set('cdn.fpc_dev_mode_active', true);
            /** @var Response $response */
            $response = ObjectManager::getInstance(Response::class);
            $response->setHeader('X-Weline-Cache-Bypass', '1');
        } catch (\Throwable) {
            // best-effort
        }
    }

    /**
     * 无活跃 StoreAdapter 时 FPC 关闭（只动态渲染）。
     * 单测/无 Server 扩展时 Extends 为空 → false。
     */
    private function hasActiveFpcStoreAdapter(): bool
    {
        if ($this->cachePoolInjected) {
            return true;
        }
        try {
            /** @var FpcStoreAdapterRegistry $registry */
            $registry = ObjectManager::getInstance(FpcStoreAdapterRegistry::class);

            return $registry->active() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 硬门精确豁免表：仅放行「公开只读」的整条路径（不做段级放宽，不含通配）。
     * 每条必须写明所属的公开只读语义；新增一条须同时在 T8 加一条 `enabled=false` 反例（
     * 即“默认放开 + 敏感面显式禁用”两面都要有声明，不能只靠豁免表）。
     */
    private const HARD_GATE_EXEMPT_PATHS = [
        // i18n 前台语言切换目录：无会话态、无写操作，按 locale/country 维度纯只读。
        '/i18n/frontend/switcher/catalog',
        // 前台登录页游客匿名壳：csrf=off 且登录 POST 不校验会话 form_key，验证码走异步 challenge 接口，
        // 已登录跳转与 return_url 由客户端按 localStorage 会话快照与当前 URL 参数回填；
        // 精确整路径豁免（POST 由 ResponseShareabilityDecider method 门拒绝），customer 其余私密页仍硬排除。
        '/customer/account/login',
        // 匿名页壳缓存精确豁免（SSR 只输出匿名中性壳，个人数据由浏览器 BinQuery/API 水合）：
        // 购物车、结算与账户中心整路径精确匹配；退出、订单、支付回调、侧栏接口不在豁免内。
        '/cart',
        '/cart/index',
        '/checkout',
        '/checkout/index',
        '/customer/account',
        '/customer/account/index',
    ];

    /**
     * 框架级匿名页壳白名单（精确整路径，无通配）→ FPC TTL（秒）。
     * 控制器 SSR 对任意访问者都只输出匿名壳（不烘入用户资料、quote_token、购物车行），
     * 因此无论浏览器后续由谁命中，拿到的都是同一份零隐私壳。
     */
    private const SHELL_PAGE_CACHE_TTLS = [
        '/cart' => 3600,
        '/cart/index' => 3600,
        '/checkout' => 3600,
        '/checkout/index' => 3600,
        '/customer/account' => 3600,
        '/customer/account/index' => 3600,
        '/customer/account/login' => 3600,
    ];

    private function isShellPageCachePath(string $path): bool
    {
        $key = $this->shellPageCachePathKey($path);
        return $key !== '' && isset(self::SHELL_PAGE_CACHE_TTLS[$key]);
    }

    private function shellPageCachePathKey(string $path): string
    {
        $path = \trim($path);
        if ($path === '') {
            return '';
        }
        $parsedPath = (string)(\parse_url($path, \PHP_URL_PATH) ?: '');
        if ($parsedPath === '') {
            $parsedPath = $path;
        }
        try {
            $parsedPath = (string)State::stripWebsitePathPrefix(
                $parsedPath,
                $this->currentWebsiteUrlForPathVariant(),
            );
        } catch (\Throwable) {
            // best-effort: fall back to locale/currency-stripped path
        }
        try {
            $parsedPath = $this->stripLocaleAndCurrencyPrefixes('/' . \trim($parsedPath, '/'));
        } catch (\Throwable) {
            $parsedPath = '/' . \trim($parsedPath, '/');
        }

        return \strtolower($parsedPath);
    }

    /**
     * 匿名页壳只允许「无前台 session Cookie 的请求」构建并发布共享 FPC。
     * 带购物车/登录 session Cookie 的 MISS 正常动态渲染（壳本身也是中性的），
     * 但绝不写入共享缓存，杜绝会话级 Set-Cookie 或动态片段污染共享叶。
     * 普通公开页（PLP/PDP/CMS）不受此门影响，内部预热 prime 也不受影响。
     */
    private function canBuildSharedShellForCurrentRequest(): bool
    {
        if ($this->internalFpcWarmupMode() !== '') {
            return true;
        }
        $uri = $this->getRawFullUri();
        if (!$this->isShellPageCachePath($uri)) {
            return true;
        }

        return !$this->requestCarriesFrontendSessionCookie($uri);
    }

    private function requestCarriesFrontendSessionCookie(string $fullUri = ''): bool
    {
        $cookieHeader = (string)(
            Context::getCurrent()?->server('HTTP_COOKIE', '')
            ?: WelineEnv::server('HTTP_COOKIE', '')
            ?: WelineEnv::get('server.http_cookie', '')
        );
        $cookies = $this->parseCookieHeader($cookieHeader);
        if (!Runtime::isPersistent() && !empty($_COOKIE) && \is_array($_COOKIE)) {
            foreach ($_COOKIE as $name => $value) {
                if (!\is_string($name) || $name === '' || \array_key_exists($name, $cookies)) {
                    continue;
                }
                if (\is_scalar($value) && (string)$value !== '') {
                    $cookies[$name] = (string)$value;
                }
            }
        }
        foreach ($this->frontendSessionCookieNamesFromHeader($cookies, $fullUri) as $cookieName) {
            if (\trim((string)($cookies[$cookieName] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function isHardGateExemptPath(string $path): bool
    {
        $normalized = \strtolower(\trim($path, '/'));
        foreach (self::HARD_GATE_EXEMPT_PATHS as $exemptPath) {
            if ($normalized === \strtolower(\trim($exemptPath, '/'))) {
                return true;
            }
        }

        return false;
    }

    private function isExcludedFrontendPath(string $fullUri): bool
    {
        $path = (string)(\parse_url($fullUri, \PHP_URL_PATH) ?: '/');
        // 复用 policyPath 的站点挂载路径规范化，同时保留 API 等区域前缀，
        // 让现有私有路由排除规则继续生效。
        $path = State::stripWebsitePathPrefix($path, $this->currentWebsiteUrlForPathVariant());
        $path = \strtolower($this->stripLocaleAndCurrencyPrefixes('/' . \trim($path, '/')));
        if ($path === '/') {
            return false;
        }

        foreach (['/_wls', '/.well-known', '/static', '/media', '/pub/static', '/pub/media'] as $prefix) {
            if ($path === $prefix || \str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        if (\in_array($path, ['/favicon.ico', '/robots.txt', '/sitemap.xml', '/sitemap_index.xml'], true)
            || \preg_match('/\.(?:avif|bmp|css|csv|docx?|eot|gif|gz|html?|ico|jpe?g|js|json|m3u8|map|mp3|mp4|ogg|otf|pdf|png|pptx?|rar|svg|tar|ttf|txt|wasm|webmanifest|webm|webp|woff2?|xlsx?|xml|zip|7z)$/i', $path) === 1
        ) {
            return true;
        }

        $firstSegment = \explode('/', \trim($path, '/'))[0] ?? '';
        // Deploy /~wh~…: FPM hard-exclude (always origin). WLS uses pierce-gated FpcBypass instead.
        if ($firstSegment !== '' && \str_starts_with($firstSegment, '~wh~') && !Runtime::isWls()) {
            return true;
        }
        $blockedPrefixes = \array_filter([
            \strtolower(\trim((string)Env::getAreaRoutePrefix('backend'), '/')),
            \strtolower(\trim((string)Env::getAreaRoutePrefix('rest_backend'), '/')),
            \strtolower(\trim((string)Env::getAreaRoutePrefix('rest_frontend'), '/')),
            'api',
            'customer',
            'account',
            'cart',
            'checkout',
            'wishlist',
            'auth',
            'logout',
            'login',
            'twofactor',
            'delivery',
            'tax',
            'rma',
            // Never-cache operable / private / token / webhook / tool surfaces (default-allow model).
            // Search is Extra FPC path-only shell (q/type hydrate client-side); do not hard-exclude.
            'compare',
            'payment',
            'newsletter',
            'affiliate',
            'consent',
            'captcha',
            'customerservice',
            'multipass',
            'installer',
            'weline_installer',
            'maintenance',
            'elfinder',
            'mail',
            'weline_mail',
            'deploy',
            'dropship',
            'order',
            'orders',
            'visitor',
            'agent',
            'benchmark',
            'datatable',
            'theme-config',
            'shipping',
            'theme',
            'i18n',
            'server',
            'weline_social',
            'weline_consent',
            'weline_captcha',
            'weline_helppay',
            'h',
            's',
            'q',
        ]);
        if ($firstSegment !== ''
            && \in_array($firstSegment, $blockedPrefixes, true)
            && !$this->isHardGateExemptPath($path)
        ) {
            return true;
        }

        return \str_contains($path, '/workspace-preview')
            || \str_contains($path, '/developer-workspace/')
            || \str_contains($path, '/theme-preview/')
            || \str_contains($path, '/social/smoke');
    }

    private function stripLocaleAndCurrencyPrefixes(string $path): string
    {
        $segments = \array_values(\array_filter(\explode('/', \trim($path, '/')), static function (string $segment): bool {
            return $segment !== '';
        }));
        $localized = State::resolveLocalizationFromPathSegments($segments);
        if ((int)$localized['area_offset'] !== 0) {
            return $segments === [] ? '/' : '/' . \implode('/', $segments);
        }

        $remaining = $localized['remaining'];
        return $remaining === [] ? '/' : '/' . \implode('/', $remaining);
    }

    private function requestHasSseAcceptHeader(): bool
    {
        $accept = (string)(WelineEnv::server('HTTP_ACCEPT', '') ?: WelineEnv::get('server.http_accept', ''));
        return \stripos($accept, 'text/event-stream') !== false;
    }

    private function requestAcceptsFrontendHtml(): bool
    {
        $accept = (string)(WelineEnv::server('HTTP_ACCEPT', '') ?: WelineEnv::get('server.http_accept', ''));
        return $this->acceptHeaderAllowsHtml($accept);
    }

    private function acceptHeaderAllowsHtml(string $accept): bool
    {
        $accept = \strtolower(\trim($accept));
        if ($accept === '') {
            return true;
        }

        $accepted = [
            'text/html' => ['specificity' => -1, 'quality' => 0.0],
            'application/xhtml+xml' => ['specificity' => -1, 'quality' => 0.0],
        ];
        $preferredNonHtmlQuality = 0.0;
        foreach (\explode(',', $accept) as $range) {
            $parts = \array_map('trim', \explode(';', $range));
            $mediaRange = (string)\array_shift($parts);
            if ($mediaRange === '') {
                continue;
            }

            $quality = 1.0;
            foreach ($parts as $parameter) {
                if (\preg_match('/^q\s*=\s*(.*)$/D', $parameter, $matches) !== 1) {
                    continue;
                }
                $qValue = (string)($matches[1] ?? '');
                $quality = \preg_match('/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?|\.\d{1,3})$/D', $qValue) === 1
                    ? (float)$qValue
                    : 0.0;
                break;
            }

            if (!\str_contains($mediaRange, '*') && !\array_key_exists($mediaRange, $accepted)) {
                $preferredNonHtmlQuality = \max($preferredNonHtmlQuality, $quality);
            }

            foreach (\array_keys($accepted) as $target) {
                $targetType = (string)\strstr($target, '/', true);
                $specificity = $mediaRange === $target
                    ? 2
                    : ($mediaRange === $targetType . '/*' ? 1 : ($mediaRange === '*/*' ? 0 : -1));
                if ($specificity < 0 || $specificity < $accepted[$target]['specificity']) {
                    continue;
                }
                if ($specificity > $accepted[$target]['specificity']) {
                    $accepted[$target] = ['specificity' => $specificity, 'quality' => $quality];
                    continue;
                }
                $accepted[$target]['quality'] = \max($accepted[$target]['quality'], $quality);
            }
        }

        $htmlQuality = $accepted['text/html']['specificity'] >= 0
            ? $accepted['text/html']['quality']
            : $accepted['application/xhtml+xml']['quality'];
        // 明确优先接受 CSS 等内容时，低优先级通配不能使资源请求进入 HTML 全页缓存。
        return $htmlQuality > 0.0 && $htmlQuality >= $preferredNonHtmlQuality;
    }

    private function hasLoggedInFrontendSession(): bool
    {
        $cacheKey = 'fpc.frontend_logged_in';
        $cached = RequestContext::get($cacheKey);
        if (\is_bool($cached)) {
            return $cached;
        }

        $cookieHeader = (string)(
            Context::getCurrent()?->server('HTTP_COOKIE', '')
            ?: WelineEnv::server('HTTP_COOKIE', '')
            ?: WelineEnv::get('server.http_cookie', '')
        );
        $cookieName = SessionCookieNameResolver::resolve();
        if ($cookieHeader === '' && !Runtime::isPersistent() && isset($_COOKIE[$cookieName])) {
            $sessionId = (string)$_COOKIE[$cookieName];
            $cookieHeader = $sessionId === ''
                ? ''
                : \rawurlencode($cookieName) . '=' . \rawurlencode($sessionId);
        }
        if ($cookieHeader === '') {
            RequestContext::set($cacheKey, false);
            return false;
        }

        $loggedIn = $this->cookieHeaderHasLoggedInFrontendSession($cookieHeader);
        RequestContext::set($cacheKey, $loggedIn);
        return $loggedIn;
    }

    private function sessionCookieNameForFullUri(string $fullUri = ''): string
    {
        $fullUri = trim($fullUri);
        if ($fullUri === '') {
            return SessionCookieNameResolver::resolve();
        }
        try {
            $parts = parse_url($fullUri);
        } catch (\ValueError) {
            return SessionCookieNameResolver::resolve();
        }
        if (!is_array($parts)) {
            return SessionCookieNameResolver::resolve();
        }
        $host = trim((string)($parts['host'] ?? ''));
        if ($host === '') {
            return SessionCookieNameResolver::resolve();
        }
        $authority = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        if (isset($parts['port'])) {
            $authority .= ':' . (int)$parts['port'];
        }
        return SessionCookieNameResolver::resolve($authority);
    }

    private function cookieHeaderHasLoggedInFrontendSession(string $cookieHeader, string $fullUri = ''): bool
    {
        $cookies = $this->parseCookieHeader($cookieHeader);
        foreach ($this->frontendSessionCookieNamesFromHeader($cookies, $fullUri) as $cookieName) {
            $sessionId = (string)($cookies[$cookieName] ?? '');
            if ($sessionId === '') {
                continue;
            }
            if ($this->sessionIdIndicatesLoggedInFrontend($sessionId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Session readers accept WELINE_SESSID / _{port} / _{port}_w{n} aliases; FPC login
     * bypass must use the same candidate set or logged-in shoppers keep hitting guest HTML.
     *
     * @param array<string, string> $cookies
     * @return list<string>
     */
    private function frontendSessionCookieNamesFromHeader(array $cookies, string $fullUri = ''): array
    {
        $host = '';
        $fullUri = \trim($fullUri);
        if ($fullUri !== '') {
            try {
                $parts = \parse_url($fullUri);
            } catch (\ValueError) {
                $parts = false;
            }
            if (\is_array($parts)) {
                $authorityHost = \trim((string)($parts['host'] ?? ''));
                if ($authorityHost !== '') {
                    $host = \str_contains($authorityHost, ':')
                        ? '[' . \trim($authorityHost, '[]') . ']'
                        : $authorityHost;
                    if (isset($parts['port'])) {
                        $host .= ':' . (int)$parts['port'];
                    }
                }
            }
        }

        $names = SessionCookieNameResolver::requestCookieCandidates(
            $host !== '' ? $host : null,
            'frontend',
        );
        $customerPattern = SessionCookieNameResolver::familyPattern(
            SessionCookieNameResolver::CUSTOMER_NAME,
        );
        foreach (\array_keys($cookies) as $name) {
            if (!\is_string($name) || $name === '') {
                continue;
            }
            if (\preg_match($customerPattern, $name) !== 1) {
                continue;
            }
            $names[] = $name;
        }

        $unique = [];
        foreach ($names as $name) {
            $name = \trim((string)$name);
            if ($name === '' || isset($unique[$name]) || !\array_key_exists($name, $cookies)) {
                continue;
            }
            $unique[$name] = true;
        }

        return \array_keys($unique);
    }

    private function sessionIdIndicatesLoggedInFrontend(string $sessionId): bool
    {
        if (!\preg_match('/^[a-f0-9]{32}$/i', $sessionId)) {
            // Invalid wire shape still counts as a session cookie for observers.
            // It must not gate public FPC; storefront SSR is the anonymous shell.
            return true;
        }

        $now = \microtime(true);
        if (isset(self::$frontendLoginSessionCache[$sessionId], self::$frontendLoginSessionCacheExpiresAt[$sessionId])
            && self::$frontendLoginSessionCacheExpiresAt[$sessionId] > $now) {
            return self::$frontendLoginSessionCache[$sessionId];
        }

        try {
            $sessionData = SessionFactory::getInstance()->createStorage('wls')->read($sessionId);
            if ($sessionData === []) {
                return false;
            }

            $areaConfig = new AreaConfig('frontend');
            $loginName = $sessionData[$areaConfig->getLoginKey()] ?? null;
            $loginId = $sessionData[$areaConfig->getLoginIdKey()] ?? null;

            $loggedIn = $loginName !== null && $loginName !== '' && $loginId !== null && $loginId !== '';
            if ($loggedIn) {
                $this->rememberFrontendLoginSessionState($sessionId);
            }

            return $loggedIn;
        } catch (\Throwable) {
            // Session storage unreadability is not an FPC bypass. Callers that
            // only observe login must fail closed; serve/build ignore this flag.
            return true;
        }
    }

    private function rememberFrontendLoginSessionState(string $sessionId): void
    {
        if (\count(self::$frontendLoginSessionCache) >= self::FRONTEND_LOGIN_SESSION_CACHE_MAX_ITEMS) {
            $oldestSessionId = \array_key_first(self::$frontendLoginSessionCache);
            if (\is_string($oldestSessionId)) {
                unset(self::$frontendLoginSessionCache[$oldestSessionId], self::$frontendLoginSessionCacheExpiresAt[$oldestSessionId]);
            }
        }

        self::$frontendLoginSessionCache[$sessionId] = true;
        self::$frontendLoginSessionCacheExpiresAt[$sessionId] = \microtime(true)
            + self::FRONTEND_LOGIN_SESSION_POSITIVE_TTL_SECONDS;
    }

    private function responseAllowsSharedPageCache(Response $response): bool
    {
        if ($this->sharedResponseForbidsPublish()) {
            return false;
        }

        $contentType = $response->getHeader('Content-Type');
        if (is_array($contentType)) {
            $contentType = implode(',', array_map('strval', $contentType));
        }
        $contentType = strtolower((string)$contentType);
        if ($contentType === ''
            || (!str_contains($contentType, 'text/html')
            && !str_contains($contentType, 'application/xhtml+xml')
            )
        ) {
            return false;
        }

        $cacheControl = $response->getHeader('Cache-Control');
        if (\is_array($cacheControl)) {
            $cacheControl = \implode(',', \array_map('strval', $cacheControl));
        }
        foreach (explode(',', strtolower((string)$cacheControl)) as $directive) {
            $directive = trim($directive);
            if ($directive === 'private'
                || str_starts_with($directive, 'private=')
                || $directive === 'no-store'
                || str_starts_with($directive, 'no-store=')
                || $directive === 'no-cache'
                || str_starts_with($directive, 'no-cache=')
                || preg_match('/^(?:s-)?max-age\s*=\s*0+$/D', $directive) === 1
            ) {
                return false;
            }
        }

        $pragma = $response->getHeader('Pragma');
        if (is_array($pragma)) {
            $pragma = implode(',', array_map('strval', $pragma));
        }
        if (in_array('no-cache', array_map('trim', explode(',', strtolower((string)$pragma))), true)) {
            return false;
        }

        if ($response->getHeader('Set-Cookie') !== null || $response->getCookies() !== []) {
            return false;
        }

        $vary = $response->getHeader('Vary');
        if (is_array($vary)) {
            $vary = implode(',', array_map('strval', $vary));
        }
        foreach (explode(',', strtolower((string)$vary)) as $field) {
            $field = trim($field);
            if ($field !== '' && !in_array($field, ['cookie', 'accept-encoding'], true)) {
                return false;
            }
        }

        return true;
    }

    private function getUnifiedCachedResponse(string $method, bool $processOnly = false): ?Response
    {
        $cacheKey = $this->getUnifiedCacheKey($method);
        $cachePayloadFetched = false;
        $cachePayloadUpdated = false;
        // The fenced READY prime must prove that a shared entry exists or
        // republish it. A process-only hit can outlive a transient shared
        // publish and would otherwise make every later receipt rehydrate fail.
        $forceSharedPrime = InternalHomepagePrime::isCurrentRequest();
        if ($forceSharedPrime) {
            $processOnly = false;
        }
        $cached = $forceSharedPrime ? null : $this->getProcessCachedPayload($cacheKey);
        $cacheSource = 'process';
        if ($cached !== null) {
            FpcDiag::event('fpc_lookup', [
                'cache_key_full_uri' => $this->getCacheKeyFullUri(),
                'raw_full_uri' => $this->getRawFullUri(),
                'engine_identity' => (string)(RequestContext::get('fpc.engine_identity_url', '') ?? ''),
                'source' => 'process',
                'found' => true,
            ], static fn(): array => ['key_sha' => \substr(\sha1($cacheKey), 0, 12), 'full_key' => $cacheKey]);
        }
        if ($cached === null) {
            if ($processOnly) {
                RequestContext::set('wls.fpc.hit_source', 'process-miss');
                return null;
            }

            self::cooperativeBuildYield();
            $cached = $this->cache()->get($cacheKey);
            $rawShared = \is_array($cached);
            // variant stays eager: buildCurrentFpcVariant() throws on a
            // non-cacheable context today — preserving that propagation keeps
            // control flow identical (its cost is now memoized anyway).
            FpcDiag::event('fpc_lookup', [
                'cache_key_full_uri' => $this->getCacheKeyFullUri(),
                'raw_full_uri' => $this->getRawFullUri(),
                'engine_identity' => (string)(RequestContext::get('fpc.engine_identity_url', '') ?? ''),
                'source' => 'shared',
                'variant' => $this->buildCurrentFpcVariant(),
                'found' => \is_array($cached),
            ], static fn(): array => ['key_sha' => \substr(\sha1($cacheKey), 0, 12), 'full_key' => $cacheKey]);
            if (\is_array($cached)) {
                $cached = $this->hydrateSharedPayload($cached);
                if ($cached === null && $rawShared) {
                    // Externalized body missing/corrupt: drop stub so the next
                    // shareable SSR can republish. Login does not block that publish.
                    $this->deleteCachedPayloadByKey($cacheKey);
                }
            }
            self::cooperativeBuildYield();
            $cachePayloadFetched = \is_array($cached);
            $cacheSource = $cachePayloadFetched ? 'shared' : 'miss';
        }
        if (!\is_array($cached)) {
            FpcDiag::event('fpc_read_reject', ['reason' => 'miss', 'cache_source' => $cacheSource]);
            RequestContext::set('wls.fpc.hit_source', 'miss');
            return null;
        }

        // 内容 TTL 闸（按 URL 流式世代切换）：共享/进程副本过了自身 expires_at 就必须重新生成，
        // 否则 TTL 形同虚设（persist-until-purge 会让页面永远停在旧内容上）。
        // 只 miss 不删：stale 副本还留给「别人正在重建」时的兜底。
        if ((bool)Env::get('wls.performance.fpc_ttl_expiry_rebuild', true)
            && $this->payloadPastContentTtl($cached)
        ) {
            FpcDiag::event('fpc_read_reject', [
                'reason' => 'past_content_ttl',
                'cache_source' => $cacheSource,
                'expires_at' => (float)($cached[self::UNIFIED_CACHE_EXPIRES_AT_KEY] ?? 0),
            ]);
            RequestContext::set('wls.fpc.hit_source', 'expired');
            return null;
        }

        if (!$this->payloadHasAuthoritativeBody($cached)) {
            FpcDiag::event('fpc_read_reject', [
                'reason' => 'no_authoritative_body',
                'cache_source' => $cacheSource,
                'payload_keys' => \array_keys($cached),
            ]);
            RequestContext::set('wls.fpc.hit_source', 'invalid');
            return null;
        }
        $body = $this->resolvePlaintextBody($cached) ?? '';
        if ($body === '') {
            FpcDiag::event('fpc_read_reject', [
                'reason' => 'empty_plaintext',
                'cache_source' => $cacheSource,
                'payload_keys' => \array_keys($cached),
            ]);
            RequestContext::set('wls.fpc.hit_source', 'invalid');
            return null;
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admit($body)) {
            $this->logFpcWarning('invalidate hit html cache admission rejected', [
                'cache_key' => $cacheKey,
                'cache_source' => $cacheSource,
            ]);
            FpcDiag::event('fpc_read_reject', [
                'reason' => 'admission_rejected',
                'cache_source' => $cacheSource,
                'body_bytes' => \strlen($body),
            ]);
            $this->deleteCachedPayloadByKey($cacheKey);
            RequestContext::set('wls.fpc.hit_source', 'invalid');
            return null;
        }
        // D-FW-39 读池闸+自医：结构残缺 payload（修复前入池的存量碎尸毒叶）拒绝服务，
        // 并走既有 deleteCachedPayloadByKey 自医路径（删 shared+L1+formatted+stale）。
        // 首个读者清除毒叶后，后续请求 MISS 重渲健康内容——免 CLI/免 worker 换代自愈。
        $hitStructureIssue = \Weline\Framework\View\Helper\HtmlCacheAdmission::documentStructureIssue($body);
        if ($hitStructureIssue !== '') {
            $this->logFpcWarning('invalidate hit incomplete document structure', [
                'issue' => $hitStructureIssue,
                'cache_key' => $cacheKey,
                'cache_source' => $cacheSource,
            ]);
            FpcDiag::event('fpc_read_reject', [
                'reason' => 'incomplete_document_structure',
                'issue' => $hitStructureIssue,
                'cache_source' => $cacheSource,
                'body_bytes' => \strlen($body),
            ]);
            $this->deleteCachedPayloadByKey($cacheKey);
            RequestContext::set('wls.fpc.hit_source', 'invalid');
            return null;
        }
        // D-FW-41-B purge 水位闸：payload 发布时间（expires_at - policy_ttl 零格式重建）
        // 早于该 URL 的 purge 水位=已作废内容（per-URL purge 因 fence nonce 不可重算
        // 无法写侧删键——读侧自医是唯一通道）。缺戳 payload（旧格式）publishedAt=0
        // 永不误判作废，自然淘汰。热路径零IO：水位图 mtime 未变不重读。
        $publishedAt = self::payloadPublishedAt($cached);
        if ($publishedAt > 0) {
            $hitUrl = $this->getCacheKeyFullUri();
            if ($hitUrl !== '' && \Weline\Framework\Http\Fpc\FpcPurgeWatermark::isInvalidated($hitUrl, $publishedAt)) {
                $this->logFpcWarning('invalidate hit predates purge watermark', [
                    'cache_key' => $cacheKey,
                    'cache_source' => $cacheSource,
                    'published_at' => $publishedAt,
                    'watermark' => \Weline\Framework\Http\Fpc\FpcPurgeWatermark::purgedAt($hitUrl),
                ]);
                FpcDiag::event('fpc_read_reject', [
                    'reason' => 'purge_watermark',
                    'cache_source' => $cacheSource,
                ]);
                $this->deleteCachedPayloadByKey($cacheKey);
                RequestContext::set('wls.fpc.hit_source', 'invalid');
                return null;
            }
        }
        $cached = $this->prepareCachedPayloadForFrameworkHit(
            $cacheKey,
            $cached,
            $body,
            $cachePayloadFetched
        );
        if ($cached === null) {
            return null;
        }
        if ($cachePayloadFetched || $cachePayloadUpdated) {
            $this->setProcessCachedPayload($cacheKey, $cached);
        }
        // 叶自愈：共享/进程命中但盘上没有叶（GC 驱逐、世代轮转、手工删叶）时，
        // 用命中正文把叶补回 live 当前页桶——否则该 URL 会永远绕过 Nginx 直打 PHP。
        $this->selfHealDiskLeaf($this->getCacheKeyFullUri(), $cached);
        $cachedVariant = $cached[self::VARIANT_PAYLOAD_KEY] ?? null;
        if (\is_array($cachedVariant)) {
            $this->registerLocalizedHomepageProcessReceipt(
                $this->getCacheKeyFullUri(),
                $cachedVariant,
                $cacheKey,
            );
            $this->registerRootHomepageProcessReceipt(
                $this->getCacheKeyFullUri(),
                $cachedVariant,
                $cacheKey,
            );
            $this->registerRootCatalogProcessReceipt(
                $this->getCacheKeyFullUri(),
                $cachedVariant,
                $cacheKey,
            );
        }

        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody(
            $cached,
            $this->clientAcceptEncodingHeader(),
            $cacheKey,
        );

        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'HIT');
        // Honest Worker Source: process|shared (edge Nginx may still inject html-disk).
        if ($cacheSource === 'process' || $cacheSource === 'shared') {
            $response->setHeader('X-Weline-FPC-Source', $cacheSource);
        }
        $this->applyFpcHitEdgeCacheHeaders($response, false, $cached);
        $this->applyFpcHitPerformanceHeaders(
            $response,
            $cacheSource,
            $this->buildCurrentFpcVariant()
        );
        $this->ensureVaryHeader($response, 'Cookie');
        RequestContext::set('wls.fpc.hit_source', $cacheSource);
        RequestContext::set('wls.fpc.process_items', \count(self::$processFpcPayloadCache));
        RequestContext::set('wls.fpc.process_bytes', self::$processFpcPayloadTotalBytes);

        return $response;
    }

    /**
     * Cache publishing validates rendered HTML before it enters FPC. Legacy
     * payloads may not have the marker, so keep compatibility checks where
     * they matter without reparsing full HTML on every persistent WLS hit.
     *
     * @param array<string, mixed> $cached
     */
    private function shouldValidateCachedHtmlUrlsOnHit(array $cached): bool
    {
        if (($cached[self::UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY] ?? false) === true) {
            return false;
        }

        if (!Runtime::isPersistent()) {
            return true;
        }

        return $this->requestUsesCanonicalizedCacheKey();
    }

    /**
     * @param array<string, mixed> $cached
     * @return array<string, mixed>|null
     */
    private function prepareCachedPayloadForFastHit(
        string $cacheKey,
        array $cached,
        string $body,
        bool $writeShared
    ): ?array {
        return $this->prepareCachedPayloadForHit($cacheKey, $cached, $body, false, $writeShared);
    }

    /**
     * @param array<string, mixed> $cached
     * @return array<string, mixed>|null
     */
    private function prepareCachedPayloadForFrameworkHit(
        string $cacheKey,
        array $cached,
        string $body,
        bool $writeShared,
        bool $allowExpired = false
    ): ?array {
        return $this->prepareCachedPayloadForHit(
            $cacheKey,
            $cached,
            $body,
            $this->shouldValidateCachedHtmlUrlsOnHit($cached),
            $writeShared,
            $allowExpired
        );
    }

    /**
     * Legacy FPC payloads may predate URL validation or cached brotli bodies.
     * Normalize them once at the cache boundary so worker fastpath does not
     * fall back into full App/Router rendering for already-cacheable pages.
     * Gzip is never eagerly rebuilt here — only demand-materialized.
     *
     * @param array<string, mixed> $cached
     * @return array<string, mixed>|null
     */
    private function prepareCachedPayloadForHit(
        string $cacheKey,
        array $cached,
        string $body,
        bool $validateUrls,
        bool $writeShared,
        bool $allowExpired = false
    ): ?array {
        $remainingTtl = $this->payloadRemainingTtlSeconds($cached);
        if (!$allowExpired && $remainingTtl !== null && $remainingTtl <= 0) {
            // A different Worker may already have published a fresh value for
            // this key. Reject this expired snapshot without deleting its key.
            return null;
        }
        $updated = false;

        if (($cached[self::UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY] ?? false) !== true) {
            if (!$validateUrls) {
                $cached[self::UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY] = true;
                $updated = true;
            } elseif ($body !== '' && $this->bodyContainsIgnorableHtmlUrlQuery($body)) {
                $this->deleteCachedPayloadByKey($cacheKey);
                $this->logFpcWarning('drop cached polluted seo url', [
                    'cache_key' => $cacheKey,
                ]);
                return null;
            }
            if ($validateUrls) {
                $cached[self::UNIFIED_CACHE_HTML_URLS_VALIDATED_KEY] = true;
                $updated = true;
            }
        }

        // Ensure br authority when plaintext is available; never write plaintext back.
        if (($cached[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] ?? '') === '' && $body !== '') {
            $brotliBody = $this->buildCachedBrotliBody($body);
            if ($brotliBody !== null) {
                $cached[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($brotliBody);
                $updated = true;
            }
        }
        $hadPlaintext = \is_string($cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null)
            && (string)$cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] !== '';
        $cached = $this->stripPlaintextWhenBrotliAuthority($cached);
        if ($hadPlaintext
            && (!\is_string($cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null)
                || (string)$cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] === '')
        ) {
            $updated = true;
        }

        if ($this->maybeEvictIdleGzipBody($cacheKey, $cached)) {
            $updated = true;
        }

        if ($updated) {
            $this->setProcessCachedPayload($cacheKey, $cached);
            if ($writeShared) {
                $this->cache()->set(
                    $cacheKey,
                    $this->stripPlaintextWhenBrotliAuthority(
                        $this->externalizeSharedPayload($cacheKey, $cached, $this->getCacheKeyFullUri())
                    ),
                    $remainingTtl ?? 3600
                );
            }
        }

        return $cached;
    }

    private function buildCachedGzipBody(string $body): ?string
    {
        if (\strlen($body) < self::GZIP_CACHE_MIN_BODY_BYTES) {
            return null;
        }

        return ContentEncodingNegotiator::encode($body, ContentEncodingNegotiator::ENCODING_GZIP);
    }

    private function buildCachedBrotliBody(string $body): ?string
    {
        if (\strlen($body) < self::GZIP_CACHE_MIN_BODY_BYTES) {
            return null;
        }

        return ContentEncodingNegotiator::encode($body, ContentEncodingNegotiator::ENCODING_BROTLI);
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function resolveCachedGzipBody(array $cached): ?string
    {
        $encoded = $cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] ?? null;
        if (!\is_string($encoded) || $encoded === '') {
            return null;
        }

        $decoded = \base64_decode($encoded, true);

        return \is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function resolveCachedBrotliBody(array $cached): ?string
    {
        $encoded = $cached[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] ?? null;
        if (!\is_string($encoded) || $encoded === '') {
            return null;
        }

        $decoded = \base64_decode($encoded, true);

        return \is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * When br is authoritative, drop plaintext so Shared/L1 do not double-store HTML.
     * Without br, plaintext remains (fail-open compatibility).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function stripPlaintextWhenBrotliAuthority(array $payload): array
    {
        if ($this->resolveCachedBrotliBody($payload) === null) {
            return $payload;
        }

        unset($payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY]);

        return $payload;
    }

    /**
     * Recover plaintext from the payload key or by decoding br authority.
     *
     * @param array<string, mixed> $cached
     */
    private function resolvePlaintextBody(array $cached): ?string
    {
        $body = $cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null;
        if (\is_string($body) && $body !== '') {
            return $body;
        }

        $brotli = $this->resolveCachedBrotliBody($cached);
        if ($brotli === null) {
            return null;
        }

        $decoded = ContentEncodingNegotiator::decode(
            $brotli,
            ContentEncodingNegotiator::ENCODING_BROTLI,
        );

        return \is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * @param array<string, mixed>|null $cached
     */
    /**
     * D-FW-41-B：payload 发布时间零格式重建——expires_at - policy_ttl。
     * 缺任一戳返回 0（旧格式 payload 永不误判作废，自然淘汰）。
     *
     * @param array<mixed> $payload
     */
    private static function payloadPublishedAt(array $payload): float
    {
        $expiresAt = $payload[self::UNIFIED_CACHE_EXPIRES_AT_KEY] ?? null;
        $ttl = $payload['policy_ttl'] ?? null;
        if (!\is_numeric($expiresAt) || !\is_numeric($ttl)) {
            return 0.0;
        }
        $published = (float)$expiresAt - (float)$ttl;

        return $published > 0 ? $published : 0.0;
    }

    /**
     * 内容是否已过自身 TTL（`fpc_expires_at` < now）。
     *
     * 缺 expires_at 的旧格式 payload 一律按「未过期」处理——不误伤存量副本，
     * 交给 purge/TTL 驱逐自然淘汰。
     *
     * @param array<mixed> $payload
     */
    private function payloadPastContentTtl(array $payload): bool
    {
        $expiresAt = $payload[self::UNIFIED_CACHE_EXPIRES_AT_KEY] ?? null;
        if (!\is_numeric($expiresAt)) {
            return false;
        }

        return (float)$expiresAt <= \microtime(true);
    }

    /**
     * 命中副本存在但盘叶缺失时，用副本正文把叶补回 live 当前页桶。
     *
     * 语义边界：只补「本来就应该有叶」的命中——purge 水位/准入闸在调用点之前已把
     * 作废内容挡掉；没有 br 权威正文时不写（避免留下 plaintext-only 叶）。
     *
     * @param array<mixed> $payload
     */
    private function selfHealDiskLeaf(string $fullUri, array $payload): void
    {
        if ($fullUri === '' || !KeyBuilder::isValidFullPageCacheKey($fullUri)) {
            return;
        }
        if (!(bool)Env::get('wls.performance.fpc_leaf_self_heal', true)) {
            return;
        }
        // 私有会话（登录态）正文绝不能落成共享叶——那是把个人化 HTML 写给所有人。
        $variant = $payload[self::VARIANT_PAYLOAD_KEY] ?? null;
        if (\is_array($variant) && $this->privateSessionTokenFromVariant($variant) !== '') {
            return;
        }
        if ($this->canUsePrivateSessionFpc()) {
            return;
        }
        if (FpcHtmlDiskStore::logicalLiveLeafExists($fullUri)) {
            return;
        }
        $brotli = $this->resolveCachedBrotliBody($payload);
        if ($brotli === null || $brotli === '') {
            return;
        }
        $ttl = (int)($payload['policy_ttl'] ?? 0);
        FpcHtmlDiskStore::publish($fullUri, '', $brotli, $ttl > 0 ? $ttl : null);
    }

    private function payloadHasAuthoritativeBody(?array $cached): bool
    {
        if (!\is_array($cached)) {
            return false;
        }

        $plain = $cached[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null;
        if (\is_string($plain) && $plain !== '') {
            return true;
        }
        if ($this->resolveCachedBrotliBody($cached) !== null) {
            return true;
        }
        $meta = $cached[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] ?? null;

        return \is_array($meta) && \trim((string)($meta['path'] ?? '')) !== '';
    }

    /**
     * Prefer br when the client accepts it and the payload has a br body; else gzip
     * (stored or derivable from br/plain).
     *
     * @param array<string, mixed>|null $cached
     */
    private function resolveHitContentEncoding(string $acceptEncoding, ?array $cached): ?string
    {
        $preferred = ContentEncodingNegotiator::negotiate($acceptEncoding);
        if ($preferred === null) {
            return null;
        }
        if ($cached === null) {
            return $preferred;
        }
        if ($preferred === ContentEncodingNegotiator::ENCODING_BROTLI) {
            if ($this->resolveCachedBrotliBody($cached) !== null) {
                return ContentEncodingNegotiator::ENCODING_BROTLI;
            }
            if (ContentEncodingNegotiator::accepts($acceptEncoding, ContentEncodingNegotiator::ENCODING_GZIP)
                && $this->canDeriveGzipBody($cached)) {
                return ContentEncodingNegotiator::ENCODING_GZIP;
            }

            return null;
        }
        if ($preferred === ContentEncodingNegotiator::ENCODING_GZIP
            && $this->canDeriveGzipBody($cached)) {
            return ContentEncodingNegotiator::ENCODING_GZIP;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function canDeriveGzipBody(array $cached): bool
    {
        if ($this->resolveCachedGzipBody($cached) !== null) {
            return true;
        }
        if ($this->resolveCachedBrotliBody($cached) !== null) {
            return true;
        }
        $plain = $this->resolvePlaintextBody($cached) ?? '';

        return \strlen($plain) >= self::GZIP_CACHE_MIN_BODY_BYTES
            && ContentEncodingNegotiator::gzipAvailable();
    }

    /**
     * @param array<string, mixed> $cached
     * @return array{0: string, 1: ?string}
     */
    private function resolveEncodedHitBody(
        array $cached,
        string $acceptEncoding,
        ?string $cacheKey = null,
    ): array {
        $plain = $this->resolvePlaintextBody($cached) ?? '';
        // 缓存 HIT 组装必须走与活渲染同一道全局区注入：HIT 分支用 Response::fromContent
        // 绕过 setBody 的注入钩，socket 层又对压缩响应跳过注入——烘焙期缺席全局区的页面
        // （实测 daocharms 2026-12-17：pixel bootstrap/GA4 在全部 html-disk 命中页缺失）
        // 会永远以裸 HTML 送达访客。injector::ensure 幂等（注释标记守卫），已注入页零成本直通。
        $served = $this->injectGlobalRegionsIntoHitPlaintext($plain);
        $injectedDiffers = $served !== $plain;
        $plain = $served;
        $encoding = $this->resolveHitContentEncoding($acceptEncoding, $cached);
        if ($encoding === ContentEncodingNegotiator::ENCODING_BROTLI) {
            if (!$injectedDiffers) {
                $body = $this->resolveCachedBrotliBody($cached);
                if ($body !== null) {
                    return [$body, ContentEncodingNegotiator::ENCODING_BROTLI];
                }
            } else {
                // 注入改变了内容：缓存压缩字节已失真，从注入后 plaintext 现场重压缩。
                $body = ContentEncodingNegotiator::encode($plain, ContentEncodingNegotiator::ENCODING_BROTLI);
                if ($body !== null) {
                    return [$body, ContentEncodingNegotiator::ENCODING_BROTLI];
                }
            }
        }
        if ($encoding === ContentEncodingNegotiator::ENCODING_GZIP
            || ($encoding === null && ContentEncodingNegotiator::accepts($acceptEncoding, ContentEncodingNegotiator::ENCODING_GZIP))) {
            if (!ContentEncodingNegotiator::accepts($acceptEncoding, ContentEncodingNegotiator::ENCODING_GZIP)) {
                return [$plain, null];
            }
            $stored = $injectedDiffers ? null : $this->resolveCachedGzipBody($cached);
            if ($stored !== null) {
                if ($cacheKey !== null) {
                    $this->recordGzipDemand($cacheKey);
                }

                return [$stored, ContentEncodingNegotiator::ENCODING_GZIP];
            }

            $gzipBody = $injectedDiffers
                ? ContentEncodingNegotiator::encode($plain, ContentEncodingNegotiator::ENCODING_GZIP)
                : $this->transcodeToGzipBody($cached, $plain);
            if ($gzipBody !== null) {
                if ($cacheKey !== null) {
                    $count = $this->recordGzipDemand($cacheKey);
                    if ($count >= $this->gzipDemandMaterializeThreshold()) {
                        $this->materializeGzipBody($cacheKey, $cached, $gzipBody);
                    }
                }

                return [$gzipBody, ContentEncodingNegotiator::ENCODING_GZIP];
            }
        }

        return [$plain, null];
    }

    /**
     * 缓存命中 plaintext 的全局区注入收口：与活渲染（Response::setBody /
     * FiberOutputBuffer::endCapture）同一条契约，保证 HIT 与 MISS 送达访客的字节一致。
     * 注入器不可用时原样放行——缓存命中服务不得因注入器故障而中断（与 setBody 钩同一容错语义）。
     */
    private function injectGlobalRegionsIntoHitPlaintext(string $plain): string
    {
        if ($plain === '') {
            return $plain;
        }
        try {
            // 必须先清请求内 region memo：GlobalRegion::render 一次命中后永久标记
            // 已渲染（含「渲染结果为空」），同一常驻 worker 里此前的 MISS/预热会把
            // memo 污染，HIT 注入若不 reset 拿到的永远是空 region——实测 daocharms
            // 2026-12-17 注入执行但产出为零。此契约与 WlsRuntime::withGlobalRegions 一致。
            \Weline\Theme\Region\GlobalRegion::reset();
            /** @var \Weline\Framework\Runtime\GlobalRegionInjectorInterface $injector */
            $injector = ObjectManager::getInstance(\Weline\Framework\Runtime\GlobalRegionInjectorInterface::class);

            return $injector->ensure($plain, 'frontend');
        } catch (\Throwable) {
            return $plain;
        }
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function transcodeToGzipBody(array $cached, string $plain): ?string
    {
        $brotli = $this->resolveCachedBrotliBody($cached);
        if ($brotli !== null) {
            $fromBrotli = ContentEncodingNegotiator::decode($brotli, ContentEncodingNegotiator::ENCODING_BROTLI);
            if (\is_string($fromBrotli) && $fromBrotli !== '') {
                return $this->buildCachedGzipBody($fromBrotli);
            }
        }

        if ($plain !== '') {
            return $this->buildCachedGzipBody($plain);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function materializeGzipBody(string $cacheKey, array $cached, string $gzipBody): void
    {
        if ($gzipBody === '' || ($cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] ?? '') !== '') {
            return;
        }

        $cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] = \base64_encode($gzipBody);
        $this->setProcessCachedPayload($cacheKey, $cached);

        $remainingTtl = $this->payloadRemainingTtlSeconds($cached) ?? 3600;
        $shared = $this->cache()->get($cacheKey);
        if (\is_array($shared) && !isset($shared[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY])) {
            $shared[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] = $cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY];
            $this->cache()->set($cacheKey, $shared, $remainingTtl);
        }

        $formatted = $this->buildFormattedEncodedKeepAliveResponse(
            $cached,
            'process',
            ContentEncodingNegotiator::ENCODING_GZIP,
        );
        if ($formatted === null) {
            return;
        }
        $formattedKey = $this->buildFormattedFastHttpCacheKey(
            $cacheKey,
            ContentEncodingNegotiator::ENCODING_GZIP,
        );
        $this->setProcessCachedFormattedResponse($formattedKey, $formatted, $remainingTtl);
        if ($this->shouldPublishSharedFormattedResponse($formatted)) {
            $this->cache()->set($formattedKey, $formatted, $remainingTtl);
        }
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function maybeEvictIdleGzipBody(string $cacheKey, array &$cached): bool
    {
        if (($cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] ?? '') === '') {
            return false;
        }
        if (!$this->shouldEvictMaterializedGzip($cacheKey)) {
            return false;
        }

        unset($cached[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY]);
        $formattedKey = $this->buildFormattedFastHttpCacheKey(
            $cacheKey,
            ContentEncodingNegotiator::ENCODING_GZIP,
        );
        $this->deleteProcessCachedFormattedResponse($formattedKey);
        $this->cache()->delete($formattedKey);

        $shared = $this->cache()->get($cacheKey);
        if (\is_array($shared) && isset($shared[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY])) {
            unset($shared[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY]);
            $remainingTtl = $this->payloadRemainingTtlSeconds($cached) ?? 3600;
            $this->cache()->set($cacheKey, $shared, $remainingTtl);
        }

        return true;
    }

    private function recordGzipDemand(string $cacheKey): int
    {
        $now = \microtime(true);
        $window = $this->gzipDemandWindowSeconds();
        $entry = self::$gzipDemandByCacheKey[$cacheKey] ?? [
            'count' => 0,
            'window_start' => $now,
            'last_at' => 0.0,
        ];
        if (($now - (float)$entry['window_start']) >= $window) {
            $entry = [
                'count' => 0,
                'window_start' => $now,
                'last_at' => (float)$entry['last_at'],
            ];
        }
        $entry['count'] = (int)$entry['count'] + 1;
        $entry['last_at'] = $now;
        if (!isset(self::$gzipDemandByCacheKey[$cacheKey])
            && \count(self::$gzipDemandByCacheKey) >= self::GZIP_DEMAND_CACHE_MAX_ITEMS
        ) {
            unset(self::$gzipDemandByCacheKey[\array_key_first(self::$gzipDemandByCacheKey)]);
        }
        unset(self::$gzipDemandByCacheKey[$cacheKey]);
        self::$gzipDemandByCacheKey[$cacheKey] = $entry;

        return (int)$entry['count'];
    }

    private function shouldEvictMaterializedGzip(string $cacheKey): bool
    {
        $entry = self::$gzipDemandByCacheKey[$cacheKey] ?? null;
        if ($entry === null) {
            return false;
        }
        $lastAt = (float)($entry['last_at'] ?? 0.0);
        if ($lastAt <= 0.0) {
            return false;
        }

        return (\microtime(true) - $lastAt) >= $this->gzipDemandEvictIdleSeconds();
    }

    private function gzipDemandWindowSeconds(): int
    {
        $configured = (int)Env::get(
            'wls.performance.fpc_gzip_demand_window_seconds',
            self::DEFAULT_GZIP_DEMAND_WINDOW_SECONDS,
        );

        return $configured > 0 ? $configured : self::DEFAULT_GZIP_DEMAND_WINDOW_SECONDS;
    }

    private function gzipDemandMaterializeThreshold(): int
    {
        $configured = (int)Env::get(
            'wls.performance.fpc_gzip_demand_materialize_threshold',
            self::DEFAULT_GZIP_DEMAND_MATERIALIZE_THRESHOLD,
        );

        return $configured > 0 ? $configured : self::DEFAULT_GZIP_DEMAND_MATERIALIZE_THRESHOLD;
    }

    private function gzipDemandEvictIdleSeconds(): int
    {
        $configured = (int)Env::get(
            'wls.performance.fpc_gzip_demand_evict_idle_seconds',
            self::DEFAULT_GZIP_DEMAND_EVICT_IDLE_SECONDS,
        );

        return $configured > 0 ? $configured : self::DEFAULT_GZIP_DEMAND_EVICT_IDLE_SECONDS;
    }

    /**
     * @param array<string, mixed> $cached
     */
    private function buildFormattedEncodedKeepAliveResponse(array $cached, string $source, string $encoding): ?string
    {
        $encodedBody = $encoding === ContentEncodingNegotiator::ENCODING_BROTLI
            ? $this->resolveCachedBrotliBody($cached)
            : $this->resolveCachedGzipBody($cached);
        if ($encodedBody === null && $encoding === ContentEncodingNegotiator::ENCODING_GZIP) {
            $plain = $this->resolvePlaintextBody($cached) ?? '';
            $plain = $this->withDocumentCspMeta($plain);
            $encodedBody = $this->transcodeToGzipBody($cached, $plain);
        }
        if ($encodedBody === null && $encoding === ContentEncodingNegotiator::ENCODING_BROTLI) {
            $plain = $this->resolvePlaintextBody($cached) ?? '';
            $plain = $this->withDocumentCspMeta($plain);
            $encodedBody = $this->buildCachedBrotliBody($plain);
        }
        if ($encodedBody === null) {
            return null;
        }

        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        $response = Response::fromContent($encodedBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        $response->setHeader('Content-Encoding', $encoding);
        $response->setHeader('Content-Length', (string)\strlen($encodedBody));
        $this->ensureVaryAcceptEncoding($response);
        $response->setHeader('X-Weline-FPC', 'HIT');
        $sourceLabel = \str_starts_with($source, 'process')
            ? 'process'
            : (\str_starts_with($source, 'shared') ? 'shared' : $source);
        if ($sourceLabel === 'process' || $sourceLabel === 'shared') {
            $response->setHeader('X-Weline-FPC-Source', $sourceLabel);
        }
        $this->applyFpcHitEdgeCacheHeaders($response, str_starts_with($source, 'stale-'), $cached);
        $response->setHeader('X-Weline-Fpc-Fresh-Until', (string)($cached[self::UNIFIED_CACHE_EXPIRES_AT_KEY] ?? 0));
        $variant = \is_array($cached[self::VARIANT_PAYLOAD_KEY] ?? null)
            ? $cached[self::VARIANT_PAYLOAD_KEY]
            : [];
        $this->applyFpcHitPerformanceHeaders($response, $source, $variant);
        $this->ensureVaryHeader($response, 'Cookie');
        $response->markTelemetryPrepared();

        return $response->toHttpString(true);
    }

    /** @deprecated Use buildFormattedEncodedKeepAliveResponse() */
    private function buildFormattedGzipKeepAliveResponse(array $cached, string $source): ?string
    {
        return $this->buildFormattedEncodedKeepAliveResponse(
            $cached,
            $source,
            ContentEncodingNegotiator::ENCODING_GZIP,
        );
    }

    private function buildFormattedFastHttpCacheKey(
        string $cacheKey,
        string $encoding = ContentEncodingNegotiator::ENCODING_GZIP,
    ): string {
        $suffix = $encoding === ContentEncodingNegotiator::ENCODING_BROTLI
            ? self::FAST_HTTP_BROTLI_KEEPALIVE_SUFFIX
            : self::FAST_HTTP_GZIP_KEEPALIVE_SUFFIX;
        $securityVariant = \substr(
            \hash('sha256', (new SecurityHeaderPolicyService())->securityVariantMaterial()),
            0,
            16
        );

        return $cacheKey . $suffix . ':' . $securityVariant;
    }

    private function withFormattedResponseConnection(string $http, bool $keepAlive): string
    {
        $headerEnd = strpos($http, "\r\n\r\n");
        if ($headerEnd !== false) {
            $headers = substr($http, 0, $headerEnd + 2);
            $expiresAt = preg_match('/^X-Weline-Fpc-Fresh-Until: ([^\r\n]+)\r\n/mi', $headers, $match) === 1
                ? (float)$match[1] : 0.0;
            $remaining = max(0, (int)floor($expiresAt - microtime(true)));
            $headers = preg_replace('/^X-Weline-Fpc-Fresh-Until: [^\r\n]*\r\n/mi', '', $headers) ?? $headers;
            $headers = preg_replace_callback('/^(CDN-Cache-Control|Cloudflare-CDN-Cache-Control): ([^\r\n]*)\r\n/mi',
                static function (array $match) use ($remaining): string {
                    $cap = preg_match('/max-age=(\d+)/', $match[2], $age) === 1 ? (int)$age[1] : 0;
                    $ttl = min($remaining, $cap);
                    return $match[1] . ': ' . ($ttl > 0 ? 'public, max-age=' . $ttl : 'no-store') . "\r\n";
                }, $headers) ?? $headers;
            $http = $headers . substr($http, $headerEnd + 2);
        }
        if ($keepAlive) {
            return $http;
        }

        $connection = $keepAlive ? 'keep-alive' : 'close';
        $replacement = "Connection: {$connection}\r\n";
        $updated = \preg_replace('/^Connection:\s*[^\r\n]*\r\n/mi', $replacement, $http, 1);
        if (\is_string($updated) && $updated !== '') {
            return $updated;
        }

        $headerEnd = \strpos($http, "\r\n\r\n");
        if ($headerEnd === false) {
            return $http;
        }

        return \substr($http, 0, $headerEnd + 2) . $replacement . \substr($http, $headerEnd + 2);
    }

    private function clientAcceptEncodingHeader(): string
    {
        return (string)(
            WelineEnv::server('HTTP_ACCEPT_ENCODING', '')
            ?: WelineEnv::get('server.http_accept_encoding', '')
        );
    }

    private function clientAcceptsGzip(): bool
    {
        return ContentEncodingNegotiator::accepts(
            $this->clientAcceptEncodingHeader(),
            ContentEncodingNegotiator::ENCODING_GZIP,
        );
    }

    private function acceptEncodingAllowsGzip(string $acceptEncoding): bool
    {
        return ContentEncodingNegotiator::accepts($acceptEncoding, ContentEncodingNegotiator::ENCODING_GZIP);
    }

    private function ensureVaryAcceptEncoding(Response $response): void
    {
        $this->ensureVaryHeader($response, 'Accept-Encoding');
    }

    private function ensureVaryHeader(Response $response, string $headerName): void
    {
        $headerName = \trim($headerName);
        if ($headerName === '') {
            return;
        }

        $vary = $response->getHeader('Vary');
        $varyValue = \is_array($vary) ? \implode(', ', \array_map('strval', $vary)) : (string)($vary ?? '');
        if ($varyValue === '') {
            $response->setHeader('Vary', $headerName);
            return;
        }

        foreach (\array_map('trim', \explode(',', $varyValue)) as $part) {
            if (\strcasecmp($part, $headerName) === 0) {
                return;
            }
        }

        $response->setHeader('Vary', $varyValue . ', ' . $headerName);
    }

    private function withDocumentCspMeta(string $html): string
    {
        if ($html === '') {
            return $html;
        }
        try {
            $service = new SecurityHeaderPolicyService();
            if (!$service->isMetaDelivery()) {
                return $html;
            }

            return $service->ensureDocumentCspMeta($html);
        } catch (\Throwable) {
            return $html;
        }
    }

    private function applyCachedHeaders(Response $response, mixed $headers): void
    {
        $normalized = [];
        if (\is_array($headers)) {
            $isList = \array_is_list($headers);
            if ($isList) {
                foreach ($headers as $headerLine) {
                    if (!\is_string($headerLine) || !\str_contains($headerLine, ':')) {
                        continue;
                    }

                    [$name, $value] = \explode(':', $headerLine, 2);
                    $name = \trim($name);
                    if ($this->shouldSkipHeader($name)) {
                        continue;
                    }

                    $headerValue = \trim($value);
                    if (!isset($normalized[$name])) {
                        $normalized[$name] = $headerValue;
                        continue;
                    }

                    if (\is_array($normalized[$name])) {
                        $normalized[$name][] = $headerValue;
                        continue;
                    }

                    $normalized[$name] = [$normalized[$name], $headerValue];
                }
            } else {
                foreach ($headers as $name => $value) {
                    if (!\is_string($name) || $this->shouldSkipHeader($name)) {
                        continue;
                    }

                    if (\is_array($value)) {
                        $normalized[$name] = \array_values(\array_map('strval', $value));
                    } else {
                        $normalized[$name] = (string)$value;
                    }
                }
            }
        }

        foreach ($normalized as $name => $value) {
            $response->setHeaders([$name => $value]);
        }

        $securityHeaders = (new SecurityHeaderPolicyService())->resolveCurrentResponseHeaders();
        foreach ($securityHeaders as $name => $value) {
            if (\strcasecmp($name, 'Vary') === 0) {
                $this->ensureVaryHeader($response, $value);
                continue;
            }

            $response->setHeader($name, $value);
        }
    }

    /**
     * @param array<string, string|array> $headers
     * @return array<string, string|array>
     */
    private function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];
        foreach ($headers as $name => $value) {
            if (!\is_string($name) || $this->shouldSkipHeader($name)) {
                continue;
            }

            if (\is_array($value)) {
                $sanitized[$name] = \array_values(\array_map('strval', $value));
            } else {
                $sanitized[$name] = (string)$value;
            }
        }

        return $sanitized;
    }

    private function shouldSkipHeader(string $name): bool
    {
        $normalized = \strtolower(\trim($name));
        if ($normalized === '') {
            return true;
        }
        if (self::EXCLUDED_HEADERS[$normalized] ?? false) {
            return true;
        }

        foreach (self::EXCLUDED_HEADER_PREFIXES as $prefix) {
            if (\str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * FPC HIT/STALE 出站：
     * - CDN：policy_ttl / remaining，再按 band 封顶（分组同步，见 resolveEdgeMaxAgeSeconds）
     * - 浏览器：短 TTL（默认 60s），避免语种/货币 Cookie 变体被长缓存；Vary: Cookie 仍由调用方保证
     *
     * 新鲜度主力是 namespace 事件失效链（purge 双向）；边缘 TTL 只是 purge 失败时的
     * 兜底预算——stable 带最坏 24h 自愈，short 带最坏 1h，不再出现
     * 「源站名义一年 vs 边缘实际 300s」的两层皮。
     */
    private function applyFpcHitEdgeCacheHeaders(Response $response, bool $stale = false, array $payload = []): void
    {
        $remaining = $this->payloadRemainingTtlSeconds($payload) ?? 0;
        $policyTtl = (int)($payload['policy_ttl'] ?? 3600);
        $edgeMaxAge = $this->resolveEdgeMaxAgeSeconds($policyTtl);
        $maxAge = max(0, min($policyTtl, $remaining, $edgeMaxAge));
        if ($this->hasExplicitPageGenerationQuery()) {
            // w_pg 世代恢复车道：URL 显式钉住某一页代，只用于把客户端拉回当前代；
            // 边缘一旦缓存该 URL，后续刷新/更新就会一直拿到旧 HTML（2026-12-27
            // specpartssupply 实测 CF 按 cloudflare-cdn-cache-control: public 缓存了 ?w_pg=）。
            $response->setHeader('X-WLS-FPC-Status', $stale ? 'STALE' : 'HIT');
            $response->setHeader('CDN-Cache-Control', 'no-store');
            $response->setHeader('Cloudflare-CDN-Cache-Control', 'no-store');
            $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
            $this->applyDeployGenerationResponseHeaders($response);
            GuardHeaders::writeCacheStatus($response, GuardHeaders::STATUS_HIT);

            return;
        }
        $directive = $stale || $maxAge <= 0 ? 'no-store' : 'public, max-age=' . $maxAge;
        // Transport fast path serializes this Response directly and never
        // reaches WlsRuntime::currentFpcStatus. Stamp the WLS status here so
        // a url-tree hit is observable as HIT/STALE.
        $response->setHeader('X-WLS-FPC-Status', $stale ? 'STALE' : 'HIT');
        $response->setHeader('CDN-Cache-Control', $directive);
        $response->setHeader('Cloudflare-CDN-Cache-Control', $directive);
        if ($stale || $maxAge <= 0) {
            $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
        } else {
            // HTML 浏览器短缓存（默认 60s）+ must-revalidate：发版后过期必须回源换世代。
            // CDN 用上面已封顶的 maxAge，不再跟随 origin policy 的一年。
            // 可配：wls.performance.fpc_browser_max_age_seconds（需完整 Env 引导）。
            $browserTtl = 60;
            if (\defined('BP') && \defined('DS') && \defined('APP_CODE_PATH')) {
                $browserTtl = (int)Env::get('wls.performance.fpc_browser_max_age_seconds', 60);
            }
            $browserTtl = max(0, min($browserTtl, $maxAge, 86400));
            $response->setHeader(
                'Cache-Control',
                $browserTtl > 0
                    ? 'public, max-age=' . $browserTtl . ', must-revalidate, no-transform'
                    : 'public, max-age=0, must-revalidate, no-transform'
            );
        }
        $this->applyDeployGenerationResponseHeaders($response);
        GuardHeaders::writeCacheStatus($response, GuardHeaders::STATUS_HIT);
    }

    /**
     * 边缘 TTL 上限（分组带）：
     * - 显式配置 wls.performance.fpc_edge_max_age_seconds → 全局硬顶（旧语义保留）
     * - 未配置时按 policy 分带：
     *   - policy ≤ 3600（short：搜索/促销/RSS）→ 上限 = policy 自身（同步到分毫不差）
     *   - policy > 3600（stable：PDP/PLP/博客/CMS）→ 上限 = wls.performance.fpc_edge_stable_cap_seconds（默认 86400）
     * 与 ManagedNginxConfigWriter 的 per-band html-disk location 同构：两条出站通道
     * 必须发出一致的边缘 TTL，否则 CDN 在同一 URL 的 HIT/MISS 路径间看到互相矛盾的寿命。
     */
    private function resolveEdgeMaxAgeSeconds(int $policyTtl): int
    {
        $explicit = null;
        $stableCap = self::DEFAULT_FPC_EDGE_STABLE_CAP_SECONDS;
        if (\defined('BP') && \defined('DS') && \defined('APP_CODE_PATH')) {
            // 不传默认值：区分「显式配置」与「未配置」——未配置走 band，显式配置保留旧全局封顶语义。
            $configured = Env::get('wls.performance.fpc_edge_max_age_seconds', null);
            if (\is_numeric($configured)) {
                $explicit = (int)$configured;
            }
            $cap = Env::get('wls.performance.fpc_edge_stable_cap_seconds', self::DEFAULT_FPC_EDGE_STABLE_CAP_SECONDS);
            if (\is_numeric($cap)) {
                $stableCap = (int)$cap;
            }
        }
        if ($explicit !== null) {
            return max(0, min($explicit, self::MAX_FPC_EDGE_MAX_AGE_SECONDS));
        }
        $stableCap = max(0, min($stableCap, self::MAX_FPC_EDGE_MAX_AGE_SECONDS));

        return $policyTtl <= self::FPC_EDGE_SHORT_BAND_MAX_POLICY_SECONDS
            ? max(0, $policyTtl)
            : $stableCap;
    }

    /**
     * Pin current deploy_version on storefront HTML so operators / clients can
     * observe generation; empty stamp is omitted (dev without current.json).
     */
    private function applyDeployGenerationResponseHeaders(Response $response): void
    {
        $stamp = '';
        try {
            if (\defined('BP') && \defined('DS') && \defined('APP_CODE_PATH')) {
                $stamp = \trim((string)Env::get('deploy_version', ''));
            }
        } catch (\Throwable) {
            $stamp = '';
        }
        if ($stamp === '') {
            try {
                $stamp = \trim((string)(new \Weline\Framework\Deploy\DeployFpcInvalidation())->readDeployStamp());
            } catch (\Throwable) {
                $stamp = '';
            }
        }
        if ($stamp === '') {
            return;
        }
        $response->setHeader('X-Weline-Deploy-Version', $stamp);
    }

    /**
     * FPC HIT/STALE 路径上的 X-Wls-Performance-* 调试头；生产默认关闭。
     *
     * @param array<string, mixed> $variant
     */
    private function applyFpcHitPerformanceHeaders(
        Response $response,
        string $source,
        array $variant = [],
        bool $stale = false
    ): void {
        if (!ResponseObservabilityPolicy::performanceBreakdownEnabled()) {
            return;
        }

        $response->setHeader('X-Wls-Performance-Fpc-Hit', '1');
        if ($stale) {
            $response->setHeader('X-Wls-Performance-Fpc-Stale', '1');
        }
        $response->setHeader('X-Wls-Performance-Fpc-Source', $source);
        $response->setHeader('X-Wls-Performance-Fpc-Variant', $this->variantDebugToken($variant));
        $response->setHeader('X-Wls-Performance-Urlparser', '0');
        $response->setHeader('X-Wls-Performance-Urlparserapply', '0');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getProcessCachedPayload(string $cacheKey): ?array
    {
        $expiresAt = self::$processFpcPayloadExpiresAt[$cacheKey] ?? 0.0;
        if ($expiresAt <= \microtime(true)) {
            $this->deleteProcessCachedPayload($cacheKey, true);
            return null;
        }

        $payload = self::$processFpcPayloadCache[$cacheKey] ?? null;
        if (!\is_array($payload)) {
            return null;
        }

        // LRU touch so hot homepage / catalog HIT stay ahead of later inserts.
        unset(self::$processFpcPayloadCache[$cacheKey]);
        self::$processFpcPayloadCache[$cacheKey] = $payload;

        // Process L1 may be pointer-only; hydrate body from html-disk like Shared.
        $hydrated = $this->hydrateSharedPayload($payload);
        if ($hydrated === null) {
            return $this->payloadHasAuthoritativeBody($payload) ? $payload : null;
        }

        return $hydrated;
    }

    /**
     * Homepage root + cookieless `/products` receipts pin Process L1 entries.
     * Evicting them for locale SSR forces a second full SSR even when Shared
     * still holds the body. This is the existing FPC process bag (schema/
     * namespace on shared keys) — not a parallel epoch-less static bag.
     */
    private function isProcessFpcHomepagePinnedKey(string $cacheKey): bool
    {
        if ($cacheKey === '') {
            return false;
        }
        // A fresh homepage receipt also owns its stale fallback. Keeping only
        // the fresh body pinned lets unrelated locale inserts evict the stale
        // body before the next shared-memory outage or FPC rebuild.
        if (\str_ends_with($cacheKey, self::STALE_CACHE_SUFFIX)) {
            $cacheKey = \substr($cacheKey, 0, -\strlen(self::STALE_CACHE_SUFFIX));
        }
        foreach (self::$processLocalizedHomepageReceipts as $receipt) {
            if (!\is_array($receipt)) {
                continue;
            }
            if (\hash_equals((string)($receipt['cache_key'] ?? ''), $cacheKey)) {
                return true;
            }
        }
        foreach (self::$processCriticalCatalogReceipts as $receipt) {
            if (!\is_array($receipt)) {
                continue;
            }
            if (\hash_equals((string)($receipt['cache_key'] ?? ''), $cacheKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prefer evicting non-pinned Process L1 entries. When inserting a non-pinned
     * (locale) payload and only critical-pinned keys remain, refuse the insert
     * so `/` + `/products` HIT slots survive multi-MB warmup thrash.
     *
     * @param bool $incomingPinned Whether the incoming key was critical-pinned
     *     before any same-key delete (receipt may already be cleared by replace).
     */
    private function evictProcessFpcPayloadForIncoming(string $incomingKey, int $bytes, bool $incomingPinned): bool
    {
        $guard = 0;
        $maxGuard = \max(1, \count(self::$processFpcPayloadCache) + 2);

        while ((\count(self::$processFpcPayloadCache) >= self::PROCESS_FPC_MAX_ITEMS
                || self::$processFpcPayloadTotalBytes + $bytes > self::PROCESS_FPC_MAX_BYTES)
            && self::$processFpcPayloadCache !== []
            && $guard < $maxGuard
        ) {
            $guard++;
            $victim = null;
            foreach (\array_keys(self::$processFpcPayloadCache) as $candidate) {
                $candidate = (string)$candidate;
                if ($candidate === $incomingKey) {
                    continue;
                }
                if (!$this->isProcessFpcHomepagePinnedKey($candidate)) {
                    $victim = $candidate;
                    break;
                }
            }
            if ($victim === null) {
                if (!$incomingPinned) {
                    // Keep homepage/catalog receipt L1; Shared still holds locale bodies.
                    return false;
                }
                $victim = (string)\array_key_first(self::$processFpcPayloadCache);
                if ($victim === '' || $victim === $incomingKey) {
                    return false;
                }
            }
            $this->deleteProcessCachedPayload($victim);
        }

        return !(\count(self::$processFpcPayloadCache) >= self::PROCESS_FPC_MAX_ITEMS
            || self::$processFpcPayloadTotalBytes + $bytes > self::PROCESS_FPC_MAX_BYTES);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function setProcessCachedPayload(string $cacheKey, array $payload): void
    {
        $payload = $this->stripPlaintextWhenBrotliAuthority($payload);
        if (!$this->payloadHasAuthoritativeBody($payload)) {
            return;
        }
        $payload = $this->processL1PointerOnlyPayload($payload);
        if (!$this->payloadHasAuthoritativeBody($payload)) {
            return;
        }
        $isStaleKey = \str_ends_with($cacheKey, self::STALE_CACHE_SUFFIX);
        $remainingTtl = $this->payloadRemainingTtlSeconds($payload);
        if ($isStaleKey && $remainingTtl !== null) {
            $remainingTtl += $this->staleTtlSeconds();
        }
        if ($remainingTtl !== null && $remainingTtl <= 0) {
            // Persist-until-purge: soft-expired anonymous payloads may still pin
            // Process L1 briefly; private-session keys stay drop-on-expiry.
            $variant = $payload[self::VARIANT_PAYLOAD_KEY] ?? [];
            if (!\is_array($variant) || $this->privateSessionTokenFromVariant($variant) !== '') {
                return;
            }
            $remainingTtl = self::PROCESS_FPC_TTL_SECONDS;
        }

        $bytes = $this->estimatePayloadBytes($payload);
        if ($bytes <= 0 || $bytes > self::PROCESS_FPC_MAX_BYTES) {
            return;
        }

        // Capture pin before same-key replacement; the exact identity remains
        // valid while only the body/encoding representation changes.
        $incomingPinned = $this->isProcessFpcHomepagePinnedKey($cacheKey);
        $this->deleteProcessCachedPayload($cacheKey, true);
        if (!$this->evictProcessFpcPayloadForIncoming($cacheKey, $bytes, $incomingPinned)) {
            return;
        }

        self::$processFpcPayloadCache[$cacheKey] = $payload;
        $processTtl = $remainingTtl === null
            ? self::PROCESS_FPC_TTL_SECONDS
            : \min(self::PROCESS_FPC_TTL_SECONDS, $remainingTtl);
        self::$processFpcPayloadExpiresAt[$cacheKey] = \microtime(true) + $processTtl;
        self::$processFpcPayloadBytes[$cacheKey] = $bytes;
        self::$processFpcPayloadTotalBytes += $bytes;

        // Keep a bounded process-local stale copy while the fresh entry is hot.
        // Shared Memory may be temporarily unreachable exactly when a rebuild
        // starts; the fresh deadline must not expire the stale fallback too.
        $variant = $payload[self::VARIANT_PAYLOAD_KEY] ?? [];
        if (!$isStaleKey
            && (!\is_array($variant) || $this->privateSessionTokenFromVariant($variant) === '')
        ) {
            $this->setProcessCachedPayload($this->buildStaleCacheKey($cacheKey), $payload);
        }
    }

    private function deleteProcessCachedFormattedResponsesForPayload(string $cacheKey): void
    {
        $prefix = $cacheKey . self::FAST_HTTP_ENCODING_KEEPALIVE_PREFIX;
        foreach (\array_keys(self::$processFormattedFpcCache) as $formattedKey) {
            if (\str_starts_with((string)$formattedKey, $prefix)) {
                $this->deleteProcessCachedFormattedResponse((string)$formattedKey);
            }
        }
    }

    private function deleteProcessCachedPayload(string $cacheKey, bool $preserveHomepageReceipt = false): void
    {
        $this->deleteProcessCachedFormattedResponsesForPayload($cacheKey);
        if (!$preserveHomepageReceipt) {
            foreach (self::$processLocalizedHomepageReceipts as $receiptIndex => $receipt) {
                if (\hash_equals((string)($receipt['cache_key'] ?? ''), $cacheKey)) {
                    unset(self::$processLocalizedHomepageReceipts[$receiptIndex]);
                }
            }
        }
        foreach (self::$processCriticalCatalogReceipts as $receiptIndex => $receipt) {
            if (\hash_equals((string)($receipt['cache_key'] ?? ''), $cacheKey)) {
                unset(self::$processCriticalCatalogReceipts[$receiptIndex]);
            }
        }
        if (!isset(self::$processFpcPayloadCache[$cacheKey])) {
            return;
        }

        self::$processFpcPayloadTotalBytes -= self::$processFpcPayloadBytes[$cacheKey] ?? 0;
        if (self::$processFpcPayloadTotalBytes < 0) {
            self::$processFpcPayloadTotalBytes = 0;
        }
        unset(
            self::$processFpcPayloadCache[$cacheKey],
            self::$processFpcPayloadExpiresAt[$cacheKey],
            self::$processFpcPayloadBytes[$cacheKey]
        );
    }

    private function getProcessCachedFormattedResponse(string $cacheKey): ?string
    {
        $expiresAt = self::$processFormattedFpcExpiresAt[$cacheKey] ?? 0.0;
        if ($expiresAt <= \microtime(true)) {
            $this->deleteProcessCachedFormattedResponse($cacheKey);
            return null;
        }

        $formatted = self::$processFormattedFpcCache[$cacheKey] ?? null;
        return \is_string($formatted) && \str_starts_with($formatted, 'HTTP/1.1 ') ? $formatted : null;
    }

    private function setProcessCachedFormattedResponse(string $cacheKey, string $formatted, ?int $ttl = null): void
    {
        if ($formatted === '' || !\str_starts_with($formatted, 'HTTP/1.1 ')) {
            return;
        }

        $bytes = \strlen($formatted);
        if ($bytes <= 0 || $bytes > self::PROCESS_FORMATTED_FPC_MAX_BYTES) {
            return;
        }

        $this->deleteProcessCachedFormattedResponse($cacheKey);
        while ((\count(self::$processFormattedFpcCache) >= self::PROCESS_FORMATTED_FPC_MAX_ITEMS
                || self::$processFormattedFpcTotalBytes + $bytes > self::PROCESS_FORMATTED_FPC_MAX_BYTES)
            && self::$processFormattedFpcCache !== []
        ) {
            $oldestKey = (string)\array_key_first(self::$processFormattedFpcCache);
            $this->deleteProcessCachedFormattedResponse($oldestKey);
        }

        $expiresAt = \microtime(true) + \max(1, \min(self::PROCESS_FPC_TTL_SECONDS, $ttl ?? self::PROCESS_FPC_TTL_SECONDS));
        $headerEnd = strpos($formatted, "\r\n\r\n");
        $headers = $headerEnd === false ? '' : substr($formatted, 0, $headerEnd + 2);
        if (preg_match('/^CDN-Cache-Control: public, max-age=/mi', $headers) === 1
            && preg_match('/^X-Weline-Fpc-Fresh-Until: ([^\r\n]+)\r\n/mi', $headers, $match) === 1) {
            $expiresAt = min($expiresAt, (float)$match[1]);
        }
        if ($expiresAt <= microtime(true)) {
            return;
        }
        self::$processFormattedFpcCache[$cacheKey] = $formatted;
        self::$processFormattedFpcExpiresAt[$cacheKey] = $expiresAt;
        self::$processFormattedFpcBytes[$cacheKey] = $bytes;
        self::$processFormattedFpcTotalBytes += $bytes;
    }

    private function deleteProcessCachedFormattedResponse(string $cacheKey): void
    {
        if (!isset(self::$processFormattedFpcCache[$cacheKey])) {
            return;
        }

        self::$processFormattedFpcTotalBytes -= self::$processFormattedFpcBytes[$cacheKey] ?? 0;
        if (self::$processFormattedFpcTotalBytes < 0) {
            self::$processFormattedFpcTotalBytes = 0;
        }
        unset(
            self::$processFormattedFpcCache[$cacheKey],
            self::$processFormattedFpcExpiresAt[$cacheKey],
            self::$processFormattedFpcBytes[$cacheKey]
        );
    }

    /**
     * Prefer process L1 pointer receipts when Shared/html-disk already owns the body.
     * Oversized inline-only payloads skip process L1 (Shared still serves them).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function processL1PointerOnlyPayload(array $payload): array
    {
        $meta = $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] ?? null;
        if (\is_array($meta) && \trim((string)($meta['path'] ?? '')) !== '') {
            unset(
                $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY],
                $payload[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY],
                $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY],
            );

            return $payload;
        }

        $bytes = $this->estimatePayloadBytes($payload);
        if ($bytes > self::PROCESS_FPC_INLINE_MAX_BYTES) {
            // Refuse oversized inline process bags; caller sees empty authoritative and skips L1.
            return [];
        }

        return $payload;
    }

    /**
     * Budget Process L1 by authoritative body (br when present) + optional
     * demand-materialized gzip. Do not double-count discarded plaintext.
     *
     * @param array<string, mixed> $payload
     */
    private function estimatePayloadBytes(array $payload): int
    {
        $bytes = 0;
        $hasBrotliAuthority = $this->resolveCachedBrotliBody($payload) !== null;
        foreach ($payload as $key => $value) {
            if ($hasBrotliAuthority && $key === KeyBuilder::UNIFIED_CACHE_FPC_KEY) {
                continue;
            }
            if (\is_string($value)) {
                $bytes += \strlen($value);
                continue;
            }
            if (\is_array($value)) {
                $encoded = \json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
                $bytes += \is_string($encoded) ? \strlen($encoded) : 0;
                continue;
            }
            if (\is_scalar($value)) {
                $bytes += \strlen((string)$value);
            }
        }

        return $bytes;
    }

    private function markCacheHit(Response $response): Response
    {
        WelineEnv::set('response.from_cache', true, 'FullPageCacheCoordinator cache hit');
        // Arms HeaderCollector setCookie no-op + clears any bootstrap jar already queued.
        SharedFpcSetCookieSuppress::arm('cache_hit');
        $responseCollector = $response->getHeaderCollectorInstance();
        if ($responseCollector !== HeaderCollector::getInstance()) {
            $responseCollector->clearCookies();
        }

        // Early FPC responses intentionally bypass App::run_after. Give
        // request-scoped response decorators a narrow hook without replaying
        // unrelated normal-response observers or mutating the cached payload.
        $eventManager = ObjectManager::getInstance(EventsManager::class);
        if ($eventManager->hasObservers('Weline_Framework_Fpc::cache_hit_response')) {
            $eventData = ['response' => $response];
            $eventManager->dispatch('Weline_Framework_Fpc::cache_hit_response', $eventData);
            $decorated = $eventData['response'] ?? null;
            if (!$decorated instanceof Response) {
                throw new \RuntimeException(__('FPC 命中响应装饰器返回了无效响应'));
            }
            $response = $decorated;
            // Decorators must not reintroduce Set-Cookie onto a shared HIT body.
            SharedFpcSetCookieSuppress::arm('cache_hit_after_decorate');
            $decoratedCollector = $response->getHeaderCollectorInstance();
            if ($decoratedCollector !== HeaderCollector::getInstance()) {
                $decoratedCollector->clearCookies();
            }
        }

        $this->enforcePageGenerationQueryNoStore($response);

        return $response;
    }

    /**
     * w_pg 恢复 URL 禁缓存最终闸：放在 cache_hit_response 装饰器之后，防止任何装饰器
     * 把 Cache-Control 重写回 public（2026-12-27 实测装饰器出站 public, max-age=60, must-revalidate）。
     */
    private function enforcePageGenerationQueryNoStore(Response $response): void
    {
        if (!$this->hasExplicitPageGenerationQuery()) {
            return;
        }
        $response->setHeader('CDN-Cache-Control', 'no-store');
        $response->setHeader('Cloudflare-CDN-Cache-Control', 'no-store');
        $response->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
    }

    private function hasExplicitPageGenerationQuery(): bool
    {
        try {
            if (RequestContext::get('wls.fpc.page_gen_query') === true) {
                return true;
            }
        } catch (\Throwable) {
            // RequestContext 不可用时继续下方兜底。
        }
        try {
            if (WelineEnv::getGet('w_pg', null) !== null) {
                return true;
            }
        } catch (\Throwable) {
            // Context 未就绪：继续查 $_GET / $_SERVER 原始 query 兜底。
        }
        if (\is_array($_GET ?? null) && \array_key_exists('w_pg', $_GET)) {
            return true;
        }
        foreach (['QUERY_STRING', 'REQUEST_URI', 'WELINE_ORIGIN_REQUEST_URI', 'ORIGIN_REQUEST_URI'] as $key) {
            $raw = (string)($_SERVER[$key] ?? '');
            if ($raw === '') {
                continue;
            }
            $query = $key === 'QUERY_STRING' ? $raw : (string)(\parse_url($raw, \PHP_URL_QUERY) ?: '');
            if ($query !== '' && \preg_match('/(?:^|&)w_pg=/', $query) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 普通请求与回执使用相同规范路径；回执提供已经冻结的显式 Scope。 */
    private function policyPath(string $fullUri): string
    {
        return \Weline\Framework\Controller\Extra\FpcPolicySnapshot::normalizePath(
            $fullUri, $this->currentWebsiteUrlForPathVariant(),
        );
    }

    private function effectiveFpcPolicy(string $fullUri, ?ScopeIdentity $identity = null, ?string $policyPath = null): array
    {
        try {
            // 调用方已带上回执里的范围时，不要先冻结全局店面上下文。
            // 那一步会去解析主题页面世代，提前占用本请求的命名空间时钟，
            // 后面的回执时钟核对就读不到这次请求该看的权威。
            $context = null;
            if (!$identity instanceof ScopeIdentity) {
                $context = $this->currentStorefrontCacheKeyContext();
                $identity = $context->scopeIdentity;
            }
            if (!$identity instanceof ScopeIdentity) {
                // ttl=0 意味着即使发布成功也会立即过期，是「写了却永远读不到」的直接成因之一。
                FpcDiag::event('fpc_policy', [
                    'fingerprint' => 'scope-unavailable',
                    'ttl' => 0,
                    'enabled' => false,
                    'context_cacheable' => $context?->cacheable,
                    'context_failure_code' => $context?->failureCode,
                ]);

                return ['enabled' => false, 'ttl' => 0, 'policy_fingerprint' => 'scope-unavailable'];
            }
            $resolver = ObjectManager::getInstance(\Weline\Framework\Controller\Extra\ExtraPolicyResolver::class);
            // Request-scoped memo (§3 方向二): FpcPolicySnapshot::resolve() is a
            // pure function of (snapshot, path, scope); policyPath() is a pure
            // function of (fullUri, websiteUrl); fpcSnapshot() is frozen per
            // request and itself memoized (fpcPolicySnapshot(), ~772µs Shared
            // re-read avoided). Structure: one generation (the snapshot array,
            // compared by identity ===) guarding per-fullUri entries, each keyed
            // by its own inputs (explicit policy path, scope, website mount).
            // URI / mount / scope rewrites self-invalidate via entrySignature;
            // clearRequestMemos() drops the snapshot so a mid-request provider
            // swap still takes effect. Entries are keyed per fullUri so call
            // sites mixing raw and canonical URIs cannot thrash a single slot.
            // Miss cost ~0.02µs vs ~131µs resolve + path normalize.
            $snapshot = $this->fpcPolicySnapshot($resolver);
            $memo = RequestContext::get(self::MEMO_EFFECTIVE_FPC_POLICY);
            $entries = (\is_array($memo)
                && ($memo['snap'] ?? null) === $snapshot
                && \is_array($memo['entries'] ?? null))
                ? $memo['entries']
                : [];
            $entrySignature = [$identity->canonicalKey(), $this->currentWebsiteUrlForPathVariant()];
            // Composite key: callers passing an explicit $policyPath (publish)
            // must not clobber read-path entries computed from the same URI.
            $entryKey = $fullUri . "\x1e" . ($policyPath ?? '');
            $entry = $entries[$entryKey] ?? null;
            $resolved = null;
            $path = $policyPath;
            if (\is_array($entry)
                && ($entry['sig'] ?? null) === $entrySignature
                && \is_array($entry['policy'] ?? null)
            ) {
                $resolved = $entry['policy'];
                $path = (string)($entry['path'] ?? $policyPath);
            }
            if ($resolved === null) {
                $path = $policyPath ?? $this->policyPath($fullUri);
                // Default-allow storefront HTML: one year unless @Extra type=fpc declares otherwise.
                $resolved = $resolver->resolveFpcForPath($path, $identity)
                    ?? ['enabled' => true, 'ttl' => 31536000, 'policy_fingerprint' => 'not-applicable'];
                if (Context::hasCurrent()) {
                    $entries[$entryKey] = ['sig' => $entrySignature, 'path' => $path, 'policy' => $resolved];
                    RequestContext::set(self::MEMO_EFFECTIVE_FPC_POLICY, ['snap' => $snapshot, 'entries' => $entries]);
                }
            }
            // 匿名页壳精确白名单覆盖：在 memo 命中与新鲜解析两条分支之后统一生效，
            // 避免控制器 @Extra enabled=false 或同路径方法级声明把壳缓存关掉。
            $shellSource = (isset($path) && \is_string($path) && $path !== '') ? $path : $fullUri;
            $shellKey = $this->shellPageCachePathKey($shellSource);
            if ($shellKey !== '' && isset(self::SHELL_PAGE_CACHE_TTLS[$shellKey])) {
                $resolved['enabled'] = true;
                $resolved['ttl'] = self::SHELL_PAGE_CACHE_TTLS[$shellKey];
                $resolved['policy_fingerprint'] = (string)($resolved['policy_fingerprint'] ?? 'policy') . '+shell-page-cache';
            }
            FpcDiag::event('fpc_policy', [
                'fingerprint' => $resolved['policy_fingerprint'] ?? 'unknown',
                'ttl' => $resolved['ttl'] ?? null,
                'enabled' => $resolved['enabled'] ?? null,
                'policy_path' => $path,
            ]);

            return $resolved;
        } catch (\Throwable $exception) {
            $this->logFpcWarning('FPC policy unavailable', ['error' => $exception->getMessage()]);
            FpcDiag::event('fpc_policy', [
                'fingerprint' => 'policy-unavailable',
                'ttl' => 0,
                'enabled' => false,
                'error' => $exception->getMessage(),
            ]);

            return ['enabled' => false, 'ttl' => 0, 'policy_fingerprint' => 'policy-unavailable'];
        }
    }

    /**
     * Request-scoped memo for ExtraPolicyResolver::fpcSnapshot().
     *
     * The snapshot is declared frozen per request, yet every effectiveFpcPolicy()
     * call re-read it from Shared: hot-cache L1 rejects the ~149 KB declaration
     * map, so policyKey()+readShared() cost ~772 µs each time. Memoizing the
     * array removes that from all but the first call in a request; the process L1
     * admission of the same entry (StorefrontScopeHotCache) covers request #1.
     *
     * @return array<string, mixed>
     */
    private function fpcPolicySnapshot(\Weline\Framework\Controller\Extra\ExtraPolicyResolver $resolver): array
    {
        // Process-static memo, not RequestContext: the FPC policy snapshot is a
        // global publication (declared once, freshTtlSeconds=3600), identical for
        // every request in the Worker. The request-scoped memo meant each request
        // re-entered the hot-cache read path, and because the ~149 KB declaration
        // map is rejected by L1 it fell through to Shared every time — measured
        // 3–4 ms on the first effectiveFpcPolicy() call of every request.
        if (self::$processFpcSnapshotMemo !== null) {
            return self::$processFpcSnapshotMemo;
        }
        $snapshot = $resolver->fpcSnapshot();

        return self::$processFpcSnapshotMemo = $snapshot;
    }

    /**
     * Drop the process-static FPC policy snapshot (policy republished).
     */
    public static function clearProcessCaches(): void
    {
        self::$processFpcSnapshotMemo = null;
    }

    /**
     * Prime the data the full-page-cache serve gate reads on every request.
     *
     * Called from Worker start-up preload. The gate's first call in a cold Worker
     * measured ~5.6 ms, split across three lazy loads: the store adapter registry
     * (provider resolution), the ~149 KB FPC policy snapshot (re-read from Shared
     * because L1 rejects entries that large) and the CDN dev-mode config flag
     * (system-config row resolution). After priming, the gate is memory reads.
     *
     * Fail-open: warm-up never throws into Worker boot.
     */
    public function warmServeGateData(\Weline\Framework\Runtime\ScopeIdentity $identity): void
    {
        try {
            // Store adapter registry (ObjectManager provider resolution).
            $this->hasActiveFpcStoreAdapter();
        } catch (\Throwable) {
        }

        try {
            // Policy snapshot (process-static after this call) + one path resolve
            // so the resolver's own candidate list is built.
            $resolver = ObjectManager::getInstance(\Weline\Framework\Controller\Extra\ExtraPolicyResolver::class);
            $this->fpcPolicySnapshot($resolver);
            try {
                $resolver->resolveFpcForPath('/', $identity);
            } catch (\Throwable) {
            }
        } catch (\Throwable) {
        }

        try {
            // CDN dev-mode flag resolution (system-config rows).
            if (\class_exists(\Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::class)) {
                \Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::resolveCdnFpcDevModeFlag();
            }
        } catch (\Throwable) {
        }

        try {
            // Bypass rule sidecar (generated/framework/fpc_bypass_rules.php).
            // The evaluator caches it process-wide, but the first read is a real
            // file stat + include — measured 0.34 ms on the gate's first call.
            if (\class_exists(\Weline\Framework\Http\Fpc\FpcBypassEvaluator::class)) {
                \Weline\Framework\Http\Fpc\FpcBypassEvaluator::loadRules();
            }
        } catch (\Throwable) {
        }

        try {
            // Fact builder dependencies: pierce-stamp secret file read and the
            // hot-cache L1/L2 wiring used when building request facts.
            if (\class_exists(\Weline\Framework\Http\Fpc\FpcPierceStamp::class)) {
                \Weline\Framework\Http\Fpc\FpcPierceStamp::isValidRequest(null, []);
            }
            if (\class_exists(\Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::class)) {
                \Weline\Framework\Http\Fpc\FpcBypassFactsBuilder::build('', [], '', [], false);
            }
        } catch (\Throwable) {
        }
    }

    private function getUnifiedCacheKey(string $method): string
    {
        $u = $this->getCacheKeyFullUri();
        $v = $this->buildCurrentFpcVariant();
        return $this->buildUnifiedFpcCacheKey(
            $u,
            $this->normalizeCacheMethod($method),
            $v
        );
    }

    private function getBuildLockKey(string $method): string
    {
        return $this->buildBuildLockKeyForFullUri(
            $this->getCacheKeyFullUri(),
            $this->normalizeBuildMethod($method),
            $this->buildCurrentFpcVariant()
        );
    }

    /**
     * @param array<string, string> $variant
     */
    private function buildBuildLockKeyForFullUri(string $fullUri, string $method, array $variant): string
    {
        return KeyBuilder::build(
            'router',
            $this->decorateFpcLogicalKey(
                'fpc-lock:'
                . $fullUri
                . ':'
                . $this->variantSuffix($variant)
                . ':'
                . $this->normalizeBuildMethod($method),
                $fullUri,
            )
        );
    }

    /**
     * D-FW-21：publish-in-flight 标记键——与 build lock 同一身份三元组
     * （fullUri + variant + method）、同一命名空间指纹装饰，仅前缀不同。
     * 读侧（isBuildLockHeld）与写侧（Core 入队点 / publishResponse）因此自动同键。
     */
    private function getPublishInFlightKey(string $method): string
    {
        return KeyBuilder::build(
            'router',
            $this->decorateFpcLogicalKey(
                'fpc-publish-inflight:'
                . $this->getCacheKeyFullUri()
                . ':'
                . $this->variantSuffix($this->buildCurrentFpcVariant())
                . ':'
                . $this->normalizeBuildMethod($method),
                $this->getCacheKeyFullUri(),
            )
        );
    }

    private function buildStaleCacheKey(string $cacheKey): string
    {
        return $cacheKey . self::STALE_CACHE_SUFFIX;
    }

    /**
     * @param array<string, string> $variant
     */
    private function buildSchemaNeutralStaleCacheKey(string $fullUri, string $method, array $variant): string
    {
        return KeyBuilder::build(
            'router',
            $this->decorateFpcLogicalKey(
                self::SCHEMA_NEUTRAL_STALE_CACHE_PREFIX
                . $fullUri
                . ':'
                . $this->variantSuffixWithoutSchema($variant)
                . ':'
                . \strtoupper($this->normalizeBuildMethod($method) ?: 'GET'),
                $fullUri,
            )
        );
    }

    private function staleTtlSeconds(): int
    {
        // TTL 抖动已由 CachePool::set()->applyJitter() 统一施加（防同刻过期雪崩），
        // 此处保持策略值本身可断言（测试与运维口径一致）。
        $configured = (int)Env::get('wls.performance.fpc_stale_ttl_seconds', self::DEFAULT_STALE_TTL_SECONDS);
        return \max(60, \min($configured, self::MAX_STALE_TTL_SECONDS));
    }

    /**
     * 渲染许可：无副本、无 stale、构建者仍占用单飞锁时，私有 SSR 的并发上限
     * （防 FPC 击穿）。原子适配器形态用 CAS 计数（跨 worker 生效）；文件锁形态
     * 退化为进程内计数（每 worker 上限，仍能挡住单 worker 内的惊群）。
     */
    public function tryAcquireRenderPermit(
        string $method = 'GET',
        ?int $limit = null,
        int $ttlSeconds = self::RENDER_PERMIT_TTL_SECONDS,
    ): ?int {
        $limit = $limit ?? \max(1, (int)Env::get('wls.performance.fpc_render_fallback_max_concurrency', 4));
        $key = $this->getBuildLockKey($this->normalizeBuildMethod($method)) . ':render';
        $adapter = $this->resolveAtomicCacheAdapter('single_flight');
        if ($adapter !== null) {
            for ($i = 0; $i < 8; $i++) {
                $current = $adapter->get($key);
                $count = \is_numeric($current) ? (int)$current : 0;
                if ($count >= $limit) {
                    return null;
                }
                if ($adapter->compareAndSet($key, $current, $count + 1, $ttlSeconds)) {
                    self::recordContention('render_permit_acquired');

                    return $count + 1;
                }
            }

            return null;
        }

        $count = self::$processRenderPermits[$key] ?? 0;
        if ($count >= $limit) {
            return null;
        }
        self::$processRenderPermits[$key] = $count + 1;
        self::recordContention('render_permit_acquired');

        return $count + 1;
    }

    public function releaseRenderPermit(string $method = 'GET', ?int $permit = null): void
    {
        if ($permit === null) {
            return;
        }
        $key = $this->getBuildLockKey($this->normalizeBuildMethod($method)) . ':render';
        $adapter = $this->resolveAtomicCacheAdapter('single_flight');
        if ($adapter !== null) {
            for ($i = 0; $i < 8; $i++) {
                $current = $adapter->get($key);
                $count = \is_numeric($current) ? (int)$current : 0;
                if ($count <= 0) {
                    return;
                }
                $next = $count === 1 ? null : $count - 1;
                if ($adapter->compareAndSet($key, $current, $next, $next === null ? 1 : self::RENDER_PERMIT_TTL_SECONDS)) {
                    return;
                }
            }

            return;
        }

        $count = self::$processRenderPermits[$key] ?? 0;
        if ($count <= 1) {
            unset(self::$processRenderPermits[$key]);
        } else {
            self::$processRenderPermits[$key] = $count - 1;
        }
    }

    /** Core 争用结局也要进同一份指标（进程内聚合）。 */
    public function noteContention(string $outcome, float $waitMs = 0.0): void
    {
        self::recordContention($outcome, $waitMs);
    }

    private static function recordContention(string $outcome, float $waitMs = 0.0): void
    {
        self::$contentionCounters[$outcome] = (self::$contentionCounters[$outcome] ?? 0) + 1;
        if ($waitMs <= 0) {
            return;
        }
        self::$contentionWaitSamples[] = $waitMs;
        if (\count(self::$contentionWaitSamples) > self::CONTENTION_WAIT_SAMPLE_LIMIT) {
            \array_shift(self::$contentionWaitSamples);
        }
    }

    /**
     * @return array{counters:array<string,int>,wait_ms:array{count:int,p50:float,p99:float,max:float}}
     */
    public static function contentionMetricsSnapshot(): array
    {
        $samples = self::$contentionWaitSamples;
        \sort($samples);
        $count = \count($samples);
        $percentile = static function (float $q) use ($samples, $count): float {
            if ($count === 0) {
                return 0.0;
            }
            $index = \min($count - 1, \max(0, (int)\ceil($q * $count) - 1));

            return \round((float)$samples[$index], 2);
        };

        return [
            'counters' => self::$contentionCounters,
            'wait_ms' => [
                'count' => $count,
                'p50' => $percentile(0.50),
                'p99' => $percentile(0.99),
                'max' => $count > 0 ? \round((float)\max($samples), 2) : 0.0,
            ],
        ];
    }

    public static function resetContentionMetrics(): void
    {
        self::$contentionCounters = [];
        self::$contentionWaitSamples = [];
    }

    /**
     * Layer B Process L1 formatted HIT for Worker pre-router (before html-disk).
     *
     * @return array{response: string, source: string, bytes: int}|null
     */
    private function tryFormattedProcessL1HitForFullUri(
        string $fullUri,
        string $cacheMethod,
        string $method,
        string $acceptEncoding,
        string $cookieHeader,
        bool $keepAlive,
        ?string $hitEncoding,
    ): ?array {
        $variant = $this->buildFpcVariantFromCookieHeader($cookieHeader, $fullUri);
        $cacheKey = $this->buildUnifiedFpcCacheKey($fullUri, $cacheMethod, $variant);
        $cached = $this->getProcessCachedPayload($cacheKey);
        if (!\is_array($cached)) {
            return null;
        }
        if ($method === 'GET' && $hitEncoding !== null) {
            $formattedKey = $this->buildFormattedFastHttpCacheKey($cacheKey, $hitEncoding);
            $formatted = $this->getProcessCachedFormattedResponse($formattedKey);
            if ($formatted !== null) {
                return [
                    'response' => $this->withFormattedResponseConnection($formatted, $keepAlive),
                    'source' => 'process-formatted',
                    'bytes' => \strlen($formatted),
                ];
            }
        }

        return $this->buildFormattedHitArrayFromPayload(
            $cached,
            $cacheKey,
            $variant,
            $acceptEncoding,
            $method,
            $keepAlive,
            true,
        );
    }

    /**
     * @param array<string, mixed> $cached
     * @param array<string, mixed> $variant
     * @return array{response: string, source: string, bytes: int}|null
     */
    private function buildFormattedHitArrayFromPayload(
        array $cached,
        string $cacheKey,
        array $variant,
        string $acceptEncoding,
        string $method,
        bool $keepAlive,
        bool $decorateRequest,
    ): ?array {
        $statusCode = (int)($cached[KeyBuilder::UNIFIED_CACHE_STATUS_KEY] ?? 200);
        [$responseBody, $encoding] = $this->resolveEncodedHitBody($cached, $acceptEncoding, $cacheKey);
        $response = Response::fromContent($responseBody, $statusCode, 'text/html; charset=utf-8');
        $this->applyCachedHeaders($response, $cached[KeyBuilder::UNIFIED_CACHE_HEADERS_KEY] ?? []);
        if ($encoding !== null) {
            $response->setHeader('Content-Encoding', $encoding);
            $response->setHeader('Content-Length', (string)\strlen($responseBody));
            $this->ensureVaryAcceptEncoding($response);
        }
        $response->setHeader('X-Weline-FPC', 'HIT');
        $response->setHeader('X-Weline-FPC-Source', 'process');
        $this->applyFpcHitEdgeCacheHeaders($response, false, $cached);
        $this->applyFpcHitPerformanceHeaders($response, 'process', $variant);
        $this->ensureVaryHeader($response, 'Cookie');
        $response->markTelemetryPrepared();
        if ($decorateRequest) {
            $response = $this->markCacheHit($response);
        }
        $http = $response->toHttpString($keepAlive);
        if (\strtoupper($method) === 'HEAD') {
            $headerEnd = \strpos($http, "\r\n\r\n");
            if ($headerEnd !== false) {
                $http = \substr($http, 0, $headerEnd + 4);
            }
        }

        return [
            'response' => $http,
            'source' => 'process',
            'bytes' => $decorateRequest ? \strlen($http) : \strlen($responseBody),
        ];
    }

    /**
     * Html-disk leaf for the generation this request names (`w_pg`), or
     * `pg/current` when the request does not name one. Does not consult
     * Shared L2. A named generation with no leaf is a miss.
     *
     * @return array{response:string,source:string,bytes:int}|null
     */
    public function tryFormattedCurrentGenerationDiskHit(
        string $fullUri,
        string $method,
        string $acceptEncoding,
        string $cookieHeader,
        bool $keepAlive,
    ): ?array {
        $hit = $this->tryFormattedColdDiskDurableHit(
            $fullUri,
            $method,
            $acceptEncoding,
            $cookieHeader,
            $keepAlive,
        );
        if ($hit === null) {
            return null;
        }
        $hit['source'] = 'html-disk-generation';

        return $hit;
    }

    private function tryFormattedColdDiskDurableHit(
        string $fullUri,
        string $method,
        string $acceptEncoding,
        string $cookieHeader,
        bool $keepAlive,
    ): ?array {
        $response = $this->tryServeColdDiskDurableHit(
            $fullUri,
            $method,
            $acceptEncoding,
            $cookieHeader,
        );
        if ($response === null) {
            return null;
        }
        $http = $response->toHttpString($keepAlive);
        if (\strtoupper($method) === 'HEAD') {
            $headerEnd = \strpos($http, "\r\n\r\n");
            if ($headerEnd !== false) {
                $http = \substr($http, 0, $headerEnd + 4);
            }
        }
        $body = (string)$response->getBody();

        return [
            'response' => $http,
            'source' => 'cold-disk-durable',
            'bytes' => \strlen($body),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function shouldPublishSharedStalePayload(array $payload): bool
    {
        $maxBytes = (int)(Env::get(
            'wls.performance.fpc_shared_stale_max_body_bytes',
            self::DEFAULT_SHARED_STALE_MAX_BODY_BYTES
        ) ?: 0);
        if ($maxBytes <= 0) {
            return false;
        }

        $bodyFile = $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] ?? null;
        if (\is_array($bodyFile) && \trim((string)($bodyFile['path'] ?? '')) !== '') {
            // The body is already externalized to a bounded file pointer; the
            // shared Memory value no longer carries the multi-megabyte HTML.
            return true;
        }

        $body = $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? '';
        $gzip = $payload[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY] ?? '';
        $brotli = $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] ?? '';
        $hasBrotli = \is_string($brotli) && $brotli !== '';
        $bytes = (!$hasBrotli && \is_string($body)) ? \strlen($body) : 0;
        if (\is_string($gzip)) {
            $bytes += \strlen($gzip);
        }
        if ($hasBrotli) {
            $bytes += \strlen($brotli);
        }

        return $bytes <= $maxBytes;
    }

    private function shouldPublishSharedFormattedResponse(string $formattedResponse): bool
    {
        $maxBytes = (int)(Env::get('wls.performance.fpc_shared_formatted_max_bytes', 0) ?: 0);
        return $maxBytes > 0 && \strlen($formattedResponse) <= $maxBytes;
    }

    /**
     * Keep large rendered bodies out of MemoryService values. Authority is
     * URL-tree cold disk (`generated/html/...`); Shared L2 only stores a file
     * pointer. Legacy `router-fpc-payloads` hash files are read-only compatible
     * (hydrate) — never remember / write new hash leaves.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function externalizeSharedPayload(
        string $cacheKey,
        array $payload,
        string $fullUriForPathIndex = '',
    ): array {
        // $cacheKey kept for call-site / Reflect signature; new writes never touch hash leaves.
        $publishHtmlDisk = function (string $plain, string $brotli) use ($fullUriForPathIndex, $payload): ?array {
            if ($fullUriForPathIndex === '' || ($plain === '' && $brotli === '')) {
                return null;
            }
            // 叶自带内容 TTL：读侧 TTL 闸与 fpc:leaf-ttl-gc 都只认 sidecar，不需要现场解析策略。
            $leafTtl = (int)($payload['policy_ttl'] ?? 0);
            // Canonical query URI → Store ~q/{sha1} leaf (path-only leaf untouched).
            if (!FpcHtmlDiskStore::publish(
                $fullUriForPathIndex,
                $plain,
                $brotli,
                $leafTtl > 0 ? $leafTtl : null
            )) {
                return null;
            }
            // Staging window: disk leaf is under generations/{staging}; Shared must
            // NOT store gen paths. Keep inline body until promote (live leaf exists).
            if (FpcHtmlDiskStore::stagingGenerationId() !== null) {
                return null;
            }
            if ($brotli !== '') {
                $brPath = FpcHtmlDiskStore::logicalLiveBodyPath($fullUriForPathIndex, true);
                if ($brPath !== null && \is_file($brPath)) {
                    return [
                        'path' => $brPath,
                        'bytes' => \strlen($brotli),
                        'encoding' => self::FPC_BODY_FILE_ENCODING_BROTLI,
                    ];
                }
            }
            $htmlPath = FpcHtmlDiskStore::logicalLiveBodyPath($fullUriForPathIndex, false);
            if ($htmlPath === null || !\is_file($htmlPath)) {
                return null;
            }

            return [
                'path' => $htmlPath,
                'bytes' => \strlen($plain),
                'encoding' => self::FPC_BODY_FILE_ENCODING_IDENTITY,
            ];
        };

        $bodyFile = $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] ?? null;
        if (\is_array($bodyFile) && \trim((string)($bodyFile['path'] ?? '')) !== '') {
            // Already externalized: Shared must stay pointer-only (no inline br/plain).
            unset(
                $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY],
                $payload[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY],
                $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY],
            );
            $path = \trim((string)$bodyFile['path']);
            // Retarget generations/ absolute paths onto live logical pointers.
            if ($this->isHtmlDiskPayloadPath($path)
                && !$this->isLogicalLiveHtmlDiskPath($path)
                && $fullUriForPathIndex !== ''
                && FpcHtmlDiskStore::stagingGenerationId() === null
            ) {
                $liveBr = FpcHtmlDiskStore::logicalLiveBodyPath($fullUriForPathIndex, true);
                $liveHtml = FpcHtmlDiskStore::logicalLiveBodyPath($fullUriForPathIndex, false);
                if ($liveBr !== null && \is_file($liveBr) && \str_ends_with(\strtolower($path), '.br')) {
                    $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = [
                        'path' => $liveBr,
                        'bytes' => (int)($bodyFile['bytes'] ?? \filesize($liveBr)),
                        'encoding' => self::FPC_BODY_FILE_ENCODING_BROTLI,
                    ];
                } elseif ($liveHtml !== null && \is_file($liveHtml)) {
                    $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = [
                        'path' => $liveHtml,
                        'bytes' => (int)($bodyFile['bytes'] ?? \filesize($liveHtml)),
                        'encoding' => self::FPC_BODY_FILE_ENCODING_IDENTITY,
                    ];
                }
            }
            // Legacy hash pointer → migrate body onto html-disk and retarget.
            if (!$this->isHtmlDiskPayloadPath($path) && $fullUriForPathIndex !== '') {
                $diskBytes = @\file_get_contents($path);
                if (\is_string($diskBytes) && $diskBytes !== '') {
                    if (\str_ends_with(\strtolower($path), '.br')) {
                        $plain = self::decodeBrotliForHtmlDisk($diskBytes);
                        if ($plain !== '') {
                            $meta = $publishHtmlDisk($plain, $diskBytes);
                            if ($meta !== null) {
                                $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = $meta;
                            }
                        }
                    } else {
                        $meta = $publishHtmlDisk($diskBytes, '');
                        if ($meta !== null) {
                            $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = $meta;
                        }
                    }
                }
            }

            return $payload;
        }

        // Default 4KiB: prefer cold disk for storefront pages on small machines.
        $minBytes = (int)(Env::get('wls.performance.fpc_shared_file_body_min_bytes', 4096) ?: 0);
        if ($minBytes <= 0) {
            return $payload;
        }

        $plain = $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] ?? null;
        $plain = \is_string($plain) ? $plain : '';
        $brotli = $this->resolveCachedBrotliBody($payload);

        if ($brotli !== null && ContentEncodingNegotiator::brotliAvailable()) {
            $authorityBytes = $plain !== '' ? \strlen($plain) : \strlen($brotli);
            if ($authorityBytes < $minBytes) {
                return $payload;
            }
            $plainForDisk = $plain !== '' ? $plain : self::decodeBrotliForHtmlDisk($brotli);
            // Disk may be br-only; empty plaintext is OK when brotli authority exists.
            $meta = $publishHtmlDisk($plainForDisk, $brotli);
            if ($meta === null) {
                // No host-scoped URL ⇒ cannot place URL-tree leaf; keep inline Shared body.
                return $payload;
            }
            unset(
                $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY],
                $payload[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY],
                $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY],
            );
            $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = $meta;

            return $payload;
        }

        if ($plain === '' || \strlen($plain) < $minBytes) {
            return $payload;
        }

        $meta = $publishHtmlDisk($plain, '');
        if ($meta === null) {
            return $payload;
        }

        unset($payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY]);
        unset(
            $payload[self::UNIFIED_CACHE_FPC_GZIP_B64_KEY],
            $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY],
        );
        $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] = $meta;

        return $payload;
    }

    private static function decodeBrotliForHtmlDisk(string $brotli): string
    {
        if ($brotli === '' || !\function_exists('brotli_uncompress')) {
            return '';
        }
        try {
            $plain = \brotli_uncompress($brotli);
        } catch (\Throwable) {
            return '';
        }

        return \is_string($plain) ? $plain : '';
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function hydrateSharedPayload(array $payload): ?array
    {
        if ($this->payloadHasAuthoritativeBody($payload)
            && !isset($payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY])) {
            return $this->stripPlaintextWhenBrotliAuthority($payload);
        }

        $meta = $payload[self::UNIFIED_CACHE_FPC_BODY_FILE_KEY] ?? null;
        if (!\is_array($meta)) {
            return $this->payloadHasAuthoritativeBody($payload)
                ? $this->stripPlaintextWhenBrotliAuthority($payload)
                : null;
        }

        $file = (string)($meta['path'] ?? '');
        if (!$this->isSharedPayloadPath($file)) {
            return null;
        }

        $raw = @\file_get_contents($file);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }

        $expectedBytes = (int)($meta['bytes'] ?? 0);
        if ($expectedBytes > 0 && \strlen($raw) !== $expectedBytes) {
            return null;
        }

        $encoding = \strtolower(\trim((string)($meta['encoding'] ?? '')));
        if ($encoding === '') {
            $encoding = \str_ends_with(\strtolower($file), '.br')
                ? self::FPC_BODY_FILE_ENCODING_BROTLI
                : self::FPC_BODY_FILE_ENCODING_IDENTITY;
        }

        if ($encoding === self::FPC_BODY_FILE_ENCODING_BROTLI) {
            $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($raw);
            unset($payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY]);

            return $payload;
        }

        // Legacy plaintext `.html` externalization: promote to br authority when possible.
        $brotliBody = $this->buildCachedBrotliBody($raw);
        if ($brotliBody !== null) {
            $payload[self::UNIFIED_CACHE_FPC_BROTLI_B64_KEY] = \base64_encode($brotliBody);
            unset($payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY]);

            return $payload;
        }

        $payload[KeyBuilder::UNIFIED_CACHE_FPC_KEY] = $raw;

        return $payload;
    }

    private function writeSharedPayloadFile(string $file, string $body): bool
    {
        $dir = \dirname($file);
        if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            return false;
        }

        try {
            $suffix = \bin2hex(\random_bytes(4));
        } catch (\Throwable) {
            $suffix = \str_replace('.', '', (string)\microtime(true));
        }

        $tmp = $file . '.' . (string)\getmypid() . '.' . $suffix . '.tmp';
        if (@\file_put_contents($tmp, $body, \LOCK_EX) === false) {
            return false;
        }

        if (@\rename($tmp, $file)) {
            return true;
        }

        @\unlink($tmp);
        return false;
    }

    private function deleteSharedPayloadFile(string $cacheKey): void
    {
        foreach ([
            $this->sharedPayloadFilePath($cacheKey, self::FPC_BODY_FILE_ENCODING_BROTLI),
            $this->sharedPayloadFilePath($cacheKey, self::FPC_BODY_FILE_ENCODING_IDENTITY),
        ] as $file) {
            if (\is_file($file)) {
                @\unlink($file);
            }
        }
    }

    private function sharedPayloadFilePath(
        string $cacheKey,
        string $encoding = self::FPC_BODY_FILE_ENCODING_BROTLI,
    ): string {
        $hash = \hash('sha256', $cacheKey);
        $extension = $encoding === self::FPC_BODY_FILE_ENCODING_BROTLI ? '.br' : '.html';

        return $this->sharedPayloadBaseDir()
            . \DIRECTORY_SEPARATOR
            . \substr($hash, 0, 2)
            . \DIRECTORY_SEPARATOR
            . $hash
            . $extension;
    }

    private function sharedPayloadBaseDir(): string
    {
        return VAR_DIR
            . 'cache'
            . \DIRECTORY_SEPARATOR
            . 'router-fpc-payloads';
    }

    private function isSharedPayloadPath(string $file): bool
    {
        if ($file === '') {
            return false;
        }

        if ($this->isHtmlDiskPayloadPath($file)) {
            return true;
        }

        // Legacy hash cold-disk: hydrate-only until drained.
        $base = \rtrim($this->sharedPayloadBaseDir(), '\\/') . \DIRECTORY_SEPARATOR;
        $normalizedFile = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $file);
        $normalizedBase = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $base);

        return \str_starts_with($normalizedFile, $normalizedBase);
    }

    private function isHtmlDiskPayloadPath(string $file): bool
    {
        if ($file === '') {
            return false;
        }
        $root = \rtrim(FpcHtmlDiskStore::root(), '\\/') . \DIRECTORY_SEPARATOR;
        $normalizedFile = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $file);
        $normalizedRoot = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $root);

        return \str_starts_with($normalizedFile, $normalizedRoot);
    }

    private function isLogicalLiveHtmlDiskPath(string $file): bool
    {
        if ($file === '') {
            return false;
        }
        $live = \rtrim(FpcHtmlDiskStore::root(), '\\/')
            . \DIRECTORY_SEPARATOR . FpcHtmlDiskStore::LIVE_NAME
            . \DIRECTORY_SEPARATOR;
        $normalizedFile = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $file);
        $normalizedLive = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $live);

        return \str_starts_with($normalizedFile, $normalizedLive);
    }

    private function privateSessionFpcEnabled(): bool
    {
        // P1a 固定策略：登录用户整页缓存硬旁路，配置不得重新开启。
        return false;
    }

    private function privateSessionFpcTtlSeconds(): int
    {
        $configured = (int)Env::get(
            'wls.performance.fpc_private_session_ttl_seconds',
            self::DEFAULT_PRIVATE_SESSION_TTL_SECONDS
        );

        return \max(5, \min($configured, 300));
    }

    private function canUsePrivateSessionFpc(): bool
    {
        return false;
    }

    private function currentPrivateSessionToken(): string
    {
        $cookieHeader = (string)(
            Context::getCurrent()?->server('HTTP_COOKIE', '')
            ?: WelineEnv::server('HTTP_COOKIE', '')
            ?: WelineEnv::get('server.http_cookie', '')
        );
        $cookieName = SessionCookieNameResolver::resolve();
        if ($cookieHeader === '' && !Runtime::isPersistent() && isset($_COOKIE[$cookieName])) {
            $sessionId = (string)$_COOKIE[$cookieName];
            $cookieHeader = $sessionId === ''
                ? ''
                : \rawurlencode($cookieName) . '=' . \rawurlencode($sessionId);
        }
        if ($cookieHeader === '') {
            return '';
        }

        return $this->privateSessionTokenFromCookieHeader($cookieHeader);
    }

    private function privateSessionTokenFromCookieHeader(string $cookieHeader): string
    {
        $cookieName = $this->sessionCookieNameForFullUri($this->getRawFullUri());
        $sessionId = (string)($this->parseCookieHeader($cookieHeader)[$cookieName] ?? '');
        if ($sessionId === '' || !\preg_match('/^[a-f0-9]{32}$/i', $sessionId)) {
            return '';
        }

        return \sha1($sessionId);
    }

    /**
     * @param array<string, string> $variant
     */
    private function privateSessionTokenFromVariant(array $variant): string
    {
        $token = (string)($variant['session'] ?? '');
        return \preg_match('/^[a-f0-9]{40}$/i', $token) ? $token : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function payloadRemainingTtlSeconds(array $payload): ?int
    {
        $expiresAt = (float)($payload[self::UNIFIED_CACHE_EXPIRES_AT_KEY] ?? 0.0);
        if ($expiresAt <= 0.0) {
            return null;
        }

        return (int)\floor($expiresAt - \microtime(true));
    }

    private function normalizeHttpMethod(string $method): string
    {
        $method = \strtoupper(\trim($method) ?: 'GET');
        return $method !== '' ? $method : 'GET';
    }

    private function normalizeCacheMethod(string $method): string
    {
        $method = $this->normalizeHttpMethod($method);
        return $method === 'HEAD' ? 'GET' : $method;
    }

    private function normalizeBuildMethod(string $method): string
    {
        return $this->normalizeCacheMethod($method);
    }

    /**
     * FPC must vary by the same storefront dimensions that can change visible
     * HTML without changing the URL. URL prefixes/query parameters are already
     * covered by fullUri; these fields protect cookie-driven switches.
     *
     * @return array<string, string>
     */
    private function buildCurrentFpcVariant(): array
    {
        $context = $this->currentStorefrontCacheKeyContext();
        if (!$context->cacheable) {
            throw new \LogicException(__('Storefront 缓存上下文尚未完成版本冻结'));
        }
        // StorefrontCacheKeyContext is final readonly — instance identity (===)
        // changes exactly when the frozen context is replaced, so keying the
        // memo on the object is self-invalidating (locale/currency fixtures
        // install a new instance per change).
        $memo = RequestContext::get(self::MEMO_CURRENT_VARIANT);
        if (\is_array($memo)
            && ($memo['ctx'] ?? null) === $context
            && \is_array($memo['val'] ?? null)
        ) {
            return $memo['val'];
        }
        // App freezes the validated visitor-path locale before FPC. Do not
        // re-read mutable State after freezing its namespace generation vector.
        $value = $this->variantFromStorefrontContext($context, []);
        if (Context::hasCurrent()) {
            RequestContext::set(self::MEMO_CURRENT_VARIANT, ['ctx' => $context, 'val' => $value]);
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    private function buildFpcVariantFromCookieHeader(string $cookieHeader, string $fullUri = ''): array
    {
        // Preference cookies must not fork FPC variants. Path / query / website
        // defaults are applied via mergePathVariant() + State::getLang/getCurrency().
        unset($cookieHeader);
        $variant = [
            'lang' => $this->normalizeVariantLang(self::DEFAULT_LANG),
            'currency' => $this->normalizeVariantCurrency(self::DEFAULT_CURRENCY),
        ];
        $context = $this->currentStorefrontCacheKeyContext();
        if (!$context->cacheable) {
            throw new \LogicException(__('Storefront 缓存上下文尚未完成版本冻结'));
        }
        return $this->variantFromStorefrontContext($context, $variant);
    }

    /**
     * @param array<string, string> $variant
     */
    private function buildUnifiedFpcCacheKey(string $fullUri, string $method, array $variant): string
    {
        return KeyBuilder::build(
            'router',
            $this->decorateFpcLogicalKey(
                'unified-fpc:'
                . $fullUri
                . ':'
                . $this->variantSuffix($variant)
                . ':'
                . \strtoupper($method ?: 'GET'),
                $fullUri,
            )
        );
    }

    /**
     * NamespaceGenerationSnapshot freezes the base storefront version vector
     * for the current request/Fiber; FPC then composes path Extra on top so a
     * build cannot switch versions between lock, publication and receipt.
     */
    private function decorateFpcLogicalKey(string $logicalKey, string $fullUri): string
    {
        $policy = $this->effectiveFpcPolicy($fullUri);
        return $this->namespaceKeyDecorator()->decorate(
            $logicalKey . ':policy:' . $policy['policy_fingerprint'], $this->fpcNamespaceFingerprint($fullUri),
        );
    }

    /**
     * FPC generation fingerprint = Scope-stable base ∪ path Extra namespaces.
     * StorefrontCacheKeyContext.namespaceFingerprint stays base-only (Phrase/HotCache).
     */
    private function fpcNamespaceFingerprint(string $fullUri): string
    {
        $context = $this->currentStorefrontCacheKeyContext();
        if (!$context->cacheable || $context->namespaceFingerprint === null) {
            throw new \LogicException(__('FPC 缺少已冻结的 Storefront 命名空间指纹'));
        }
        $identity = $context->scopeIdentity;
        if ($identity === null) {
            throw new \LogicException(__('FPC 缺少已冻结的 ScopeIdentity'));
        }
        try {
            return $this->storefrontCacheKeyContextResolver()->fingerprintForIdentity(
                $identity,
                $context->translationLocales,
                $this->policyPath($fullUri),
            );
        } catch (\Throwable $e) {
            throw new \LogicException(__('FPC 无法合成路径 Extra 命名空间指纹'), 0, $e);
        }
    }

    private function namespaceKeyDecorator(): NamespaceKeyDecorator
    {
        if ($this->namespaceKeyDecorator === null) {
            $this->namespaceKeyDecorator = ObjectManager::getInstance(NamespaceKeyDecorator::class);
        }

        return $this->namespaceKeyDecorator;
    }

    /**
     * @param array<string, string> $variant
     */
    private function variantSuffix(array $variant): string
    {
        $suffix = $this->variantSuffixWithoutSchema($variant);
        $suffix .= '|schema=' . self::FPC_CACHE_SCHEMA_VERSION;

        return $suffix;
    }

    /**
     * @param array<string, string> $variant
     */
    private function variantSuffixWithoutSchema(array $variant): string
    {
        $suffix = 'lang=' . $this->normalizeVariantLang((string)($variant['lang'] ?? ''))
            . '|currency=' . $this->normalizeResolvedVariantCurrency((string)($variant['currency'] ?? ''));
        foreach ([
            'scope_state',
            'scope_kind',
            'website',
            'store',
            'channel',
            'store_mode',
            'context_version',
            'default_locale',
            'translation_locales',
            'cache_version',
            'page_generation',
        ] as $field) {
            if (isset($variant[$field]) && (string)$variant[$field] !== '') {
                $suffix .= '|' . $field . '=' . \rawurlencode((string)$variant[$field]);
            }
        }

        return $suffix;
    }

    /** @param array<string, string> $variant @return array<string, string> */
    private function variantFromStorefrontContext(
        StorefrontCacheKeyContext $context,
        array $variant,
    ): array
    {
        $dimensions = $context->keyDimensions();
        $variant['lang'] = $this->normalizeVariantLang($context->lang);
        $variant['currency'] = $this->normalizeResolvedVariantCurrency($context->currency);
        $variant['default_locale'] = $context->defaultLocale;
        $variant['translation_locales'] = implode(',', $context->translationLocales);
        $variant['scope_state'] = $dimensions['scope_state'];
        $variant['scope_kind'] = $dimensions['scope_kind'];
        $variant['website'] = $dimensions['website'];
        $variant['store'] = $dimensions['store'];
        $variant['channel'] = $dimensions['channel'];
        $variant['store_mode'] = $dimensions['store_mode'];
        $variant['context_version'] = $dimensions['context_version'];
        $variant['cache_version'] = $dimensions['cache_key_fingerprint'];
        $variant['page_generation'] = (string)($dimensions['page_generation'] ?? '');
        return $variant;
    }

    private function hasCompleteFrozenStorefrontScope(): bool
    {
        $provider = $this->storefrontScopeProviderResolution();
        if ($provider->status === RuntimeProviderResolution::CONFIGURED_UNAVAILABLE) {
            FpcDiag::event('frozen_scope', [
                'ok' => false,
                'reason' => 'provider_configured_unavailable',
                'error_code' => $provider->errorCode,
                'error' => $provider->error,
            ]);

            return false;
        }
        $context = $this->currentStorefrontCacheKeyContext();
        if ($context->isGlobalScopeFallback()) {
            FpcDiag::event('frozen_scope', [
                'ok' => true,
                'reason' => 'global_scope_fallback',
                'context_cacheable' => true,
                'context_failure_code' => '',
                'context_scope_kind' => $context->scopeIdentity?->scopeKind,
            ]);

            return true;
        }
        if ($provider->status === RuntimeProviderResolution::NOT_CONFIGURED) {
            FpcDiag::event('frozen_scope', [
                'ok' => $context->cacheable,
                'reason' => 'provider_not_configured',
                'context_cacheable' => $context->cacheable,
                'context_failure_code' => $context->failureCode,
            ]);

            return $context->cacheable;
        }
        $identity = RequestContext::scopeIdentity();
        $frozen = $context->hasCompleteFrozenScope();
        $identityMatches = $identity instanceof \Weline\Framework\Runtime\ScopeIdentity
            && $context->scopeIdentity?->equals($identity);
        FpcDiag::event('frozen_scope', [
            'ok' => $frozen && $identityMatches,
            'reason' => ($frozen && $identityMatches) ? 'ok' : 'scope_not_frozen_or_identity_mismatch',
            'provider_status' => $provider->status,
            'context_has_complete_frozen_scope' => $frozen,
            'context_cacheable' => $context->cacheable,
            'context_failure_code' => $context->failureCode,
            'context_scope_kind' => $context->scopeIdentity?->scopeKind,
            'request_scope_identity' => $identity instanceof \Weline\Framework\Runtime\ScopeIdentity,
            'identity_matches' => $identityMatches,
        ]);

        return $frozen && $identityMatches;
    }

    private function legacyPreRouterFpcAllowed(): bool
    {
        // Raw Worker requests have no request-local frozen generation vector.
        // Keep them paused even for a Framework-only install; App-level FPC can
        // still use the legacy default context after Context::enter().
        return Context::hasCurrent()
            && Context::getCurrent()?->get('meta.type') !== 'fpc_probe'
            && $this->storefrontScopeProviderResolution()->status === RuntimeProviderResolution::NOT_CONFIGURED;
    }

    private function currentStorefrontCacheKeyContext(): StorefrontCacheKeyContext
    {
        $current = StorefrontCacheKeyContext::current();
        if ($current instanceof StorefrontCacheKeyContext && $current->isGlobalScopeFallback()) {
            // 异步发布（Scope 还原）场景：残留的 global fallback 不能盖住当前已还原的
            // channel identity —— 否则指纹合成抛「缺少完整 Channel Scope」（T5.0b 实测）。
            $liveIdentity = RequestContext::scopeIdentity();
            if (!($liveIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity
                && $liveIdentity->scopeKind === \Weline\Framework\Runtime\ScopeIdentity::KIND_CHANNEL)) {
                return $current;
            }
        }
        if ($current instanceof StorefrontCacheKeyContext && $current->cacheable) {
            $provider = $this->storefrontScopeProviderResolution();
            $identity = RequestContext::scopeIdentity();
            if ($provider->status === RuntimeProviderResolution::NOT_CONFIGURED
                || ($identity instanceof \Weline\Framework\Runtime\ScopeIdentity
                    && $current->scopeIdentity?->equals($identity))
            ) {
                return $current;
            }
        }
        $provider = $this->storefrontScopeProviderResolution();
        if ($provider->status === RuntimeProviderResolution::NOT_CONFIGURED) {
            return $this->storefrontCacheKeyContextResolver()->freezeLegacyDefault();
        }
        return $this->storefrontCacheKeyContextResolver()->freezeCurrent();
    }

    private function storefrontCacheKeyContextResolver(): StorefrontCacheKeyContextResolver
    {
        if ($this->storefrontCacheKeyContextResolver === null) {
            $this->storefrontCacheKeyContextResolver = ObjectManager::getInstance(
                StorefrontCacheKeyContextResolver::class,
            );
        }
        return $this->storefrontCacheKeyContextResolver;
    }

    private function storefrontScopeProviderResolution(): RuntimeProviderResolution
    {
        if ($this->storefrontProviderResolution instanceof RuntimeProviderResolution) {
            return $this->storefrontProviderResolution;
        }
        try {
            return $this->storefrontProviderResolution = $this->runtimeProviderResolver()
                ->resolveDetailed(StorefrontScopeInstallerInterface::class);
        } catch (\Throwable $exception) {
            return $this->storefrontProviderResolution = new RuntimeProviderResolution(
                RuntimeProviderResolution::CONFIGURED_UNAVAILABLE,
                errorCode: 'storefront_provider_resolution_failed',
                error: $exception->getMessage(),
            );
        }
    }

    private function runtimeProviderResolver(): RuntimeProviderResolver
    {
        if ($this->runtimeProviderResolver === null) {
            $this->runtimeProviderResolver = ObjectManager::getInstance(RuntimeProviderResolver::class);
        }
        return $this->runtimeProviderResolver;
    }

    /**
     * @param array<string, string> $variant
     */
    private function variantDebugToken(array $variant): string
    {
        return \substr(\sha1($this->variantSuffix($variant)), 0, 12);
    }

    private function normalizeVariantLang(string $lang): string
    {
        $lang = \trim($lang);
        if ($lang === '') {
            return self::DEFAULT_LANG;
        }

        return \str_replace('-', '_', $lang);
    }

    private function normalizeVariantCurrency(string $currency): string
    {
        $currency = \strtoupper(\trim($currency));
        if (!State::isAllowedCurrencyCode($currency)) {
            return self::DEFAULT_CURRENCY;
        }

        return $currency;
    }

    private function normalizePathVariantCurrency(string $currency): string
    {
        $currency = \strtoupper(\trim($currency));
        return \preg_match('/^[A-Z]{3}$/D', $currency) === 1
            && !Env::isAreaRoutePathSegment($currency)
            ? $currency
            : '';
    }

    /**
     * Variant builders have already validated cookie/default currencies and
     * promoted an exact URL currency route when present. Final serialization
     * must preserve that route identity even when the Website selector does
     * not currently advertise it; applying the selector allowlist again here
     * would collapse `/USD/en_US/` onto `/en_US/`.
     */
    private function normalizeResolvedVariantCurrency(string $currency): string
    {
        $currency = $this->normalizePathVariantCurrency($currency);
        return $currency !== '' ? $currency : self::DEFAULT_CURRENCY;
    }

    /**
     * @param array<string, string> $variant
     * @return array<string, string>
     */
    private function mergePathVariant(array $variant, string $fullUri): array
    {
        $pathVariant = $this->extractPathVariant($fullUri);
        if (($pathVariant['lang'] ?? '') !== '') {
            $variant['lang'] = $this->normalizeVariantLang((string)$pathVariant['lang']);
        } else {
            // No path language: follow WelineEnv::getLang() (override → query → website → zh_Hans_CN).
            // Never fork from preference cookies.
            try {
                $resolved = \trim(WelineEnv::getLang());
                if ($resolved !== '') {
                    $variant['lang'] = $this->normalizeVariantLang($resolved);
                }
            } catch (\Throwable) {
                $websiteLang = $this->resolveWebsiteDefaultLangForUnprefixedFpc();
                if ($websiteLang !== '') {
                    $variant['lang'] = $this->normalizeVariantLang($websiteLang);
                }
            }
        }
        if (($pathVariant['currency'] ?? '') !== '') {
            $pathCurrency = $this->normalizePathVariantCurrency((string)$pathVariant['currency']);
            if ($pathCurrency !== '') {
                $variant['currency'] = $pathCurrency;
            }
        } else {
            try {
                $resolved = \trim(WelineEnv::getCurrency());
                if ($resolved !== '') {
                    $variant['currency'] = $this->normalizeVariantCurrency($resolved);
                }
            } catch (\Throwable) {
                // keep incoming variant currency
            }
        }

        return $variant;
    }

    private function resolveWebsiteDefaultLangForUnprefixedFpc(): string
    {
        try {
            $code = \trim((string)\Weline\Framework\Env\WelineEnv::get('website.language', ''));
            if ($code !== '') {
                return $code;
            }
        } catch (\Throwable) {
        }

        try {
            $code = \trim((string)(
                \Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_LANGUAGE', '')
                ?: \Weline\Framework\Env\WelineEnv::server('WELINE-WEBSITE-LANG', '')
            ));
            if ($code !== '') {
                return $code;
            }
        } catch (\Throwable) {
        }

        return self::DEFAULT_LANG;
    }

    /**
     * @return array{lang:string,currency:string}
     */
    private function extractPathVariant(string $fullUri): array
    {
        try {
            $path = (string)(\parse_url($fullUri, \PHP_URL_PATH) ?: '');
        } catch (\ValueError) {
            return ['lang' => '', 'currency' => ''];
        }
        if ($path === '') {
            return ['lang' => '', 'currency' => ''];
        }
        $path = State::stripWebsitePathPrefix($path, $this->currentWebsiteUrlForPathVariant());

        $segments = \array_values(\array_filter(\explode('/', \trim($path, '/')), static function (string $segment): bool {
            return $segment !== '';
        }));
        $localized = State::resolveLocalizationFromPathSegments($segments);

        return [
            'lang' => (string)$localized['language'],
            'currency' => (string)$localized['currency'],
        ];
    }

    private function currentWebsiteUrlForPathVariant(): string
    {
        $websiteUrl = \trim((string)WelineEnv::get('website_url', ''));
        if ($websiteUrl !== '') {
            return $websiteUrl;
        }

        return \trim((string)WelineEnv::server('WELINE_WEBSITE_URL', ''));
    }

    /**
     * @return array<string, string>
     */
    private function parseCookieHeader(string $cookieHeader): array
    {
        $cookies = [];
        foreach (\preg_split('/;\s*/', \trim($cookieHeader), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (!\str_contains($part, '=')) {
                continue;
            }
            [$name, $value] = \explode('=', $part, 2);
            $name = \trim($name);
            if ($name === '') {
                continue;
            }
            $cookies[$name] = \urldecode(\trim($value));
        }

        return $cookies;
    }

    private function deleteCurrentCacheEntries(string $method): void
    {
        try {
            $unifiedCacheKey = $this->getUnifiedCacheKey($method);
            $this->deleteCachedPayloadByKey($unifiedCacheKey);
        } catch (\Throwable $throwable) {
            $this->logFpcWarning('delete current cache entries failed', [
                'error' => $throwable->getMessage(),
                'cache_key_full_uri' => $this->getCacheKeyFullUri(),
                'method' => $method,
            ]);
        }
    }

    private function deleteCachedPayloadByKey(string $cacheKey): void
    {
        $this->deleteFreshCachedPayloadByKey($cacheKey);
        $staleCacheKey = $this->buildStaleCacheKey($cacheKey);
        $this->cache()->delete($staleCacheKey);
        $this->cache()->delete($this->buildFormattedFastHttpCacheKey($staleCacheKey, ContentEncodingNegotiator::ENCODING_GZIP));
        $this->cache()->delete($this->buildFormattedFastHttpCacheKey($staleCacheKey, ContentEncodingNegotiator::ENCODING_BROTLI));
        $this->deleteSharedPayloadFile($staleCacheKey);
        $this->deleteProcessCachedPayload($staleCacheKey);
        $this->deleteProcessCachedFormattedResponse($this->buildFormattedFastHttpCacheKey($staleCacheKey, ContentEncodingNegotiator::ENCODING_GZIP));
        $this->deleteProcessCachedFormattedResponse($this->buildFormattedFastHttpCacheKey($staleCacheKey, ContentEncodingNegotiator::ENCODING_BROTLI));
    }

    private function deleteFreshCachedPayloadByKey(string $cacheKey): void
    {
        $this->cache()->delete($cacheKey);
        foreach ([ContentEncodingNegotiator::ENCODING_GZIP, ContentEncodingNegotiator::ENCODING_BROTLI] as $encoding) {
            $formattedKey = $this->buildFormattedFastHttpCacheKey($cacheKey, $encoding);
            $this->cache()->delete($formattedKey);
            $this->deleteProcessCachedFormattedResponse($formattedKey);
        }
        $this->deleteSharedPayloadFile($cacheKey);
        $this->deleteProcessCachedPayload($cacheKey);
    }

    private function bodyContainsIgnorableHtmlUrlQuery(string $body): bool
    {
        foreach ($this->extractHtmlUrlAttributeValues($body) as $url) {
            // Only the page's own URLs matter: the body is keyed by this request's
            // canonical URI, so a third-party asset link (?utm_source=... on a CDN
            // image) can never make the stored body disagree with its cache key.
            // Treating those as pollution blocked publish outright — measured on
            // /product/*: can_publish allowed=true 45x, fpc_publish_store 0x, every
            // wikimedia thumb URL carries utm_* so the page never entered FPC.
            if (!$this->isSameOriginUrl($url)) {
                continue;
            }
            if ($this->urlContainsIgnorableQuery($url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a URL extracted from the rendered body belongs to this storefront.
     *
     * Relative / scheme-less / fragment / non-navigational URLs count as "own"
     * (the conservative side of the guard). Absolute and protocol-relative URLs
     * count as "own" only when their host matches the request host or the host of
     * the raw full URI (proxy setups where those differ are still covered).
     */
    private function isSameOriginUrl(string $url): bool
    {
        $url = \trim($url);
        if ($url === '') {
            return false;
        }
        $head = \strtolower(\substr($url, 0, 11));
        if ($url[0] === '#' || \str_starts_with($head, 'data:') || \str_starts_with($head, 'mailto:')
            || \str_starts_with($head, 'tel:') || \str_starts_with($head, 'javascript:')) {
            return false;
        }
        $parts = \parse_url($url);
        $host = \is_array($parts) ? \strtolower((string)($parts['host'] ?? '')) : '';
        if ($host === '') {
            return true;
        }

        return \in_array($host, $this->sameOriginHosts(), true);
    }

    /**
     * Hosts that count as "this storefront" for the pollution guard, normalized
     * without a leading `www.` so www/non-www aliases compare equal.
     *
     * @return list<string>
     */
    private function sameOriginHosts(): array
    {
        $memo = RequestContext::get(self::MEMO_SAME_ORIGIN_HOSTS);
        if (\is_array($memo)) {
            return $memo;
        }
        $candidates = [
            (string)WelineEnv::server('HTTP_HOST', ''),
            (string)WelineEnv::serverOrGlobal('HTTP_HOST', ''),
        ];
        $rawParts = \parse_url($this->getRawFullUri());
        if (\is_array($rawParts)) {
            $candidates[] = (string)($rawParts['host'] ?? '');
        }
        $hosts = [];
        foreach ($candidates as $candidate) {
            $candidate = \strtolower(\trim($candidate));
            if ($candidate === '') {
                continue;
            }
            $bare = \preg_replace('/:\d+$/', '', $candidate) ?? $candidate;
            if ($bare === '') {
                continue;
            }
            foreach ([$bare, \preg_replace('/^www\./', '', $bare) ?? $bare] as $variant) {
                if ($variant !== '') {
                    $hosts[$variant] = true;
                }
            }
        }
        $hosts = \array_keys($hosts);
        RequestContext::set(self::MEMO_SAME_ORIGIN_HOSTS, $hosts);

        return $hosts;
    }

    private function bodyContainsRawIgnorableRequestQuery(string $body): bool
    {
        if (!$this->requestUsesCanonicalizedCacheKey()) {
            return false;
        }

        $query = (string)(\parse_url($this->getRawFullUri(), \PHP_URL_QUERY) ?: '');
        if ($query === '') {
            return false;
        }

        $segments = \preg_split('/[&;]/', $query, -1, \PREG_SPLIT_NO_EMPTY);
        if ($segments === false) {
            return false;
        }

        foreach ($segments as $segment) {
            $rawKey = \explode('=', $segment, 2)[0] ?? '';
            if (!$this->isIgnorableCacheQueryParam((string)\urldecode($rawKey))) {
                continue;
            }

            if (\str_contains($body, $segment)
                || \str_contains($body, \htmlspecialchars($segment, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function extractHtmlUrlAttributeValues(string $body): array
    {
        if ($body === '' || !\preg_match_all('/<[^>]+>/i', $body, $matches)) {
            return [];
        }

        $urls = [];
        foreach ($matches[0] as $tag) {
            $attributes = $this->parseHtmlTagAttributes((string)$tag);
            foreach (['href', 'src', 'action', 'content'] as $attribute) {
                if (isset($attributes[$attribute])) {
                    $urls[] = (string)$attributes[$attribute];
                }
            }
        }

        return $urls;
    }

    private function urlContainsIgnorableQuery(string $url): bool
    {
        $query = (string)(\parse_url($url, \PHP_URL_QUERY) ?: '');
        if ($query === '') {
            return false;
        }

        \parse_str($query, $params);
        foreach (\array_keys($params) as $key) {
            if ($this->isIgnorableCacheQueryParam((string)$key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function parseHtmlTagAttributes(string $tag): array
    {
        if (!\preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/', $tag, $matches, \PREG_SET_ORDER)) {
            return [];
        }

        $attributes = [];
        foreach ($matches as $match) {
            $name = \strtolower((string)$match[1]);
            $value = (string)$match[2];
            $quote = $value[0] ?? '';
            if (($quote === '"' || $quote === "'") && \substr($value, -1) === $quote) {
                $value = \substr($value, 1, -1);
            }
            $attributes[$name] = \html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logFpcWarning(string $message, array $context = []): void
    {
        $context += [
            'request_id' => (string)(RequestContext::get('request_id', '') ?: WelineEnv::get('request_id', '')),
        ];
        if (\function_exists('w_log_warning')) {
            \w_log_warning('[FPC] ' . $message, $context, 'wls_fpc');
            return;
        }

        \error_log('[FPC] ' . $message . ' ' . \json_encode($context, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    private function getRawFullUri(): string
    {
        // Engine-aligned Shared identity: same scheme://host/path as
        // generated/html/live/{host}/{path}. Frozen visitor pretty path wins;
        // reject /guide?view=|/guide?d= controller identities (they collapse
        // to /guide after path-only query strip).
        //
        // The frozen branch is the hot path (App freezes early each request) —
        // it must stay first so the memo below never taxes it.
        try {
            $frozen = \trim((string)(RequestContext::get('fpc.engine_identity_url', '') ?? ''));
            if ($frozen !== ''
                && \str_contains($frozen, '://')
                && KeyBuilder::isValidFullPageCacheKey($frozen)
                && !\Weline\Framework\Http\Fpc\FpcEngineIdentity::isGuideControllerUri($frozen)
            ) {
                return $frozen;
            }
        } catch (\Throwable) {
            // RequestContext may be unavailable in early CLI probes.
        }

        // Non-frozen fallback: memo keyed on a signature over every input this
        // branch reads, so ANY writer (canonicalize, applyParsedUrl, rewrite,
        // unit fixtures) changing a source value invalidates by signature change.
        $memoSignature = $this->rawFullUriMemoSignature();
        $memo = RequestContext::get(self::MEMO_RAW_FULL_URI);
        if (\is_array($memo)
            && ($memo['sig'] ?? null) === $memoSignature
            && \is_string($memo['val'] ?? null)
        ) {
            return $memo['val'];
        }

        // Main-thread persistent bootstrap (WLS warmup / CLI probes) has no
        // request Fiber; WelineEnv deliberately refuses its Context fallback
        // there. Read the active Context's server snapshot directly in that
        // exact case (same rule as InternalHomepagePrime::serverValue()).
        $mainThreadServer = \Fiber::getCurrent() === null
            ? (Context::getCurrent()?->server() ?? [])
            : [];
        $serverValue = static fn(string $key): string =>
            \is_array($mainThreadServer) && \array_key_exists($key, $mainThreadServer)
                ? (string)$mainThreadServer[$key]
                : '';

        $full = \trim((string)(\w_env('full_request_uri', '') ?? ''));
        // Prefer visitor-facing pretty path (pre url_rewrite). Otherwise
        // /destinations and /routes both become /guide?view=* and cold-disk
        // / Shared collide after query stripping or rewrite.
        $originPath = \Weline\Framework\Http\Fpc\FpcEngineIdentity::preferVisitorUri(
            $serverValue('WELINE_VISITOR_REQUEST_URI')
                ?: (string)(
                    WelineEnv::server('WELINE_VISITOR_REQUEST_URI', '')
                    ?: WelineEnv::serverOrGlobal('WELINE_VISITOR_REQUEST_URI', '')
                ),
            $serverValue('WELINE_ORIGIN_REQUEST_URI')
                ?: (string)(
                    WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
                    ?: WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', '')
                    ?: WelineEnv::server('ORIGIN_REQUEST_URI', '')
                    ?: WelineEnv::serverOrGlobal('ORIGIN_REQUEST_URI', '')
                ),
            $serverValue('REQUEST_URI')
                ?: (string)(
                    WelineEnv::server('REQUEST_URI', '')
                    ?: WelineEnv::serverOrGlobal('REQUEST_URI', '')
                ),
        );
        $value = '';
        if ($originPath !== '' && \str_starts_with($originPath, '/')) {
            $scheme = '';
            $host = '';
            if ($full !== '' && \str_contains($full, '://')) {
                $parts = \parse_url($full);
                if (\is_array($parts)) {
                    $scheme = \strtolower((string)($parts['scheme'] ?? ''));
                    $host = \strtolower((string)($parts['host'] ?? ''));
                    $port = isset($parts['port']) ? (int)$parts['port'] : 0;
                    if ($host !== '' && $port > 0) {
                        $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0);
                        if ($defaultPort === 0 || $port !== $defaultPort) {
                            $host .= ':' . $port;
                        }
                    }
                }
            }
            if ($scheme === '') {
                $scheme = \strtolower((string)(
                    $serverValue('REQUEST_SCHEME')
                    ?: WelineEnv::server('REQUEST_SCHEME', '')
                    ?: WelineEnv::serverOrGlobal('REQUEST_SCHEME', '')
                    ?: 'https'
                ));
                if ($scheme !== 'http' && $scheme !== 'https') {
                    $scheme = 'https';
                }
            }
            if ($host === '') {
                $host = \strtolower((string)(
                    $serverValue('HTTP_HOST')
                    ?: WelineEnv::server('HTTP_HOST', '')
                    ?: WelineEnv::serverOrGlobal('HTTP_HOST', '')
                ));
            }
            if ($host !== '') {
                $value = $scheme . '://' . $host . $originPath;
            }
        }

        if ($value === '') {
            if ($full !== '' && \Weline\Framework\Http\Fpc\FpcEngineIdentity::isGuideControllerUri($full)) {
                return '';
            }

            $value = $full;
        }

        if (Context::hasCurrent()) {
            RequestContext::set(self::MEMO_RAW_FULL_URI, ['sig' => $memoSignature, 'val' => $value]);
        }

        return $value;
    }

    /**
     * @return string Signature over every input getRawFullUri() reads
     *               (Env mappings + $_SERVER fallbacks). Pure change detector —
     *               over-invalidation is safe, under-invalidation is not.
     */
    private function rawFullUriMemoSignature(): string
    {
        return \implode("\x1f", [
            (string)(RequestContext::get('fpc.engine_identity_url', '') ?? ''),
            (string)(\w_env('full_request_uri', '') ?? ''),
            (string)WelineEnv::server('WELINE_VISITOR_REQUEST_URI', ''),
            (string)($_SERVER['WELINE_VISITOR_REQUEST_URI'] ?? ''),
            (string)WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', ''),
            (string)($_SERVER['WELINE_ORIGIN_REQUEST_URI'] ?? ''),
            (string)WelineEnv::server('ORIGIN_REQUEST_URI', ''),
            (string)($_SERVER['ORIGIN_REQUEST_URI'] ?? ''),
            (string)WelineEnv::server('REQUEST_URI', ''),
            (string)($_SERVER['REQUEST_URI'] ?? ''),
            (string)WelineEnv::server('REQUEST_SCHEME', ''),
            (string)($_SERVER['REQUEST_SCHEME'] ?? ''),
            (string)WelineEnv::server('HTTP_HOST', ''),
            (string)($_SERVER['HTTP_HOST'] ?? ''),
        ]);
    }

    private function getCacheKeyFullUri(): string
    {
        $rawFullUri = $this->getRawFullUri();
        // canonicalizeFullUriForCacheKey early-returns when the raw URI carries
        // no query — cover only that input in the signature so the clean-URL
        // hot path never pays GET/cookie/stamp probing it cannot affect.
        $memoSignature = $rawFullUri !== '' && \str_contains($rawFullUri, '?')
            ? $this->cacheKeyFullUriMemoSignature($rawFullUri)
            : 'noquery:' . $rawFullUri;
        $memo = RequestContext::get(self::MEMO_CACHE_KEY_FULL_URI);
        if (\is_array($memo)
            && ($memo['sig'] ?? null) === $memoSignature
            && \is_string($memo['val'] ?? null)
        ) {
            return $memo['val'];
        }

        $value = $this->canonicalizeFullUriForCacheKey($rawFullUri);
        if (Context::hasCurrent()) {
            RequestContext::set(self::MEMO_CACHE_KEY_FULL_URI, ['sig' => $memoSignature, 'val' => $value]);
        }

        return $value;
    }

    /**
     * When the raw URI carries a query, the derivation additionally probes
     * FpcPierceStamp (isValidCurrentRequest: QUERY_STRING parse + GET merge +
     * cookie compare), so the memo signature must cover exactly those inputs.
     * The install secret is created before any serving request can present a
     * stamp; if that invariant were ever broken the signature would not observe it.
     */
    private function cacheKeyFullUriMemoSignature(string $rawFullUri): string
    {
        $get = WelineEnv::getGet(null, []);
        $allowlist = \array_keys($this->currentPathCacheKeyQueryAllowlist());
        \sort($allowlist, \SORT_STRING);

        return \implode("\x1f", [
            $rawFullUri,
            (string)WelineEnv::server('QUERY_STRING', ''),
            \is_array($get) ? (string)\serialize($get) : '',
            (string)WelineEnv::server('HTTP_COOKIE', ''),
            (string)(WelineEnv::get('server.http_cookie', '') ?? ''),
            \implode(',', $allowlist),
        ]);
    }

    private function canonicalizeFullUriForCacheKey(string $fullUri): string
    {
        if ($fullUri === '' || !\str_contains($fullUri, '?')) {
            return $fullUri;
        }

        $parts = \parse_url($fullUri);
        if (!\is_array($parts) || ($parts['scheme'] ?? '') === '' || ($parts['host'] ?? '') === '') {
            return $fullUri;
        }

        $query = (string)($parts['query'] ?? '');
        if ($query === '') {
            return $fullUri;
        }

        // Allowlist path MUST come from $fullUri (Worker/probe pass URI explicitly);
        // getRawFullUri() may still point at another request identity.
        $filteredQuery = $this->filterQueryStringForCacheKey($query, $fullUri);
        if ($filteredQuery === $query) {
            return $fullUri;
        }

        return $this->buildFullUriFromParts($parts, $filteredQuery);
    }

    private function requestUsesCanonicalizedCacheKey(): bool
    {
        $rawFullUri = $this->getRawFullUri();
        if ($rawFullUri === '') {
            return false;
        }

        return $rawFullUri !== $this->getCacheKeyFullUri();
    }

    private function canonicalizeCurrentRequestForCacheBuild(): void
    {
        $rawFullUri = $this->getRawFullUri();
        $cacheKeyFullUri = $this->getCacheKeyFullUri();
        if ($rawFullUri === '' || $rawFullUri === $cacheKeyFullUri) {
            return;
        }

        $parts = \parse_url($cacheKeyFullUri);
        if (!\is_array($parts)) {
            return;
        }

        $path = (string)($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = (string)($parts['query'] ?? '');
        $requestUri = $path . ($query !== '' ? '?' . $query : '');
        $originalGet = (array)WelineEnv::getGet(null, []);
        $filteredGet = $this->filterGetParamsForCacheKey($originalGet);

        // §7 memo fence: input signatures would auto-invalidate after the URI
        // rewrite below, but drop the memo explicitly so no stale value can
        // survive this canonicalize boundary even if a signature input changes.
        RequestContext::remove(self::MEMO_RAW_FULL_URI);
        RequestContext::remove(self::MEMO_CACHE_KEY_FULL_URI);
        RequestContext::remove(self::MEMO_QUERY_ALLOWLIST);

        WelineEnv::setServer('REQUEST_URI', $requestUri, 'FPC canonical cache build');
        WelineEnv::setServer('QUERY_STRING', $query, 'FPC canonical cache build');
        // Do NOT overwrite WELINE_ORIGIN_REQUEST_URI / full_request_uri here.
        // Engine disk keys by visitor host+path; Shared must keep the same
        // identity. Rewriting ORIGIN to a stripped /guide (query dropped) made
        // /destinations/* and /routes share one Shared HIT body.
        WelineEnv::set('request.uri', $requestUri, 'FPC canonical cache build');
        WelineEnv::set('request.query_string', $query, 'FPC canonical cache build');
        // Router process_uri_before injects internal layout routing keys into GET
        // (layout_type / layout_option / page_type / theme_page_title). They must
        // survive path-only FPC canonicalize — they are not visitor query and must
        // not enter the cache key, but wiping them makes Policy::index fall back to
        // policy/default ("Policy Page") for /terms|/faq|/policy/*.
        $routingKeys = self::internalRouterGetParamKeys();
        $preservedRouting = [];
        foreach ($routingKeys as $routingKey) {
            if (\array_key_exists($routingKey, $originalGet)) {
                $preservedRouting[$routingKey] = $originalGet[$routingKey];
            }
        }

        // Module routers inject internal params during process_uri_before via
        // input.query (Blog: slug/category_slug, Product: id/slug/path, Faq:
        // slug, Promotion: page_slug, Payment: action/method_code, Customer:
        // provider_code, plus per-module dynamic keys). They derive from the
        // PATH (already inside the cache key) — never visitor input — so they
        // must survive canonicalize. Anything in input.query that the visitor
        // QUERY_STRING did not carry is router-injected; preserve it all, and
        // let the router's value win over a colliding visitor key. Wiping them
        // turned every /blog/{slug}?utm_/fbclid/?v=… request into a 404
        // (View::index saw getParam('slug') === '' → noRouter).
        $rawQueryString = (string)(\parse_url($rawFullUri, \PHP_URL_QUERY) ?? '');
        $visitorGet = [];
        if ($rawQueryString !== '') {
            \parse_str($rawQueryString, $visitorGet);
        }
        foreach ($originalGet as $getKey => $getValue) {
            if (!\array_key_exists($getKey, $visitorGet) || $visitorGet[$getKey] !== $getValue) {
                $preservedRouting[$getKey] = $getValue;
            }
        }

        RequestContext::set('fpc.canonicalized_request', true);
        RequestContext::set('fpc.raw_full_uri', $rawFullUri);
        RequestContext::set('fpc.cache_key_full_uri', $cacheKeyFullUri);
        if ($rawFullUri !== '' && \str_contains($rawFullUri, '://')) {
            // Keep engine identity stable even if callers later mutate Env.
            \Weline\Framework\Http\Fpc\FpcEngineIdentity::freezeFullUrl($rawFullUri);
        }

        try {
            $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            // Prefer live Request bag when Env was not synced yet (legacy injectors).
            foreach ($routingKeys as $routingKey) {
                if (\array_key_exists($routingKey, $preservedRouting)) {
                    continue;
                }
                if (!\method_exists($request, 'getParam')) {
                    break;
                }
                $live = $request->getParam($routingKey, null);
                if ($live !== null && $live !== '') {
                    $preservedRouting[$routingKey] = $live;
                }
            }

            if (\method_exists($request, 'invalidateUriCache')) {
                $request->invalidateUriCache();
            }
            if (\method_exists($request, 'resetParameterBag')) {
                $request->resetParameterBag();
            }

            $removedKeys = $this->getIgnorableGetParamKeys($originalGet);
            if (\method_exists($request, 'unsetData')) {
                $request->unsetData(\array_merge($removedKeys, ['params']));
            }

            WelineEnv::replaceGet($filteredGet);
            foreach ($preservedRouting as $routingKey => $routingValue) {
                WelineEnv::setGet($routingKey, $routingValue);
                if (\method_exists($request, 'setGet')) {
                    $request->setGet($routingKey, $routingValue);
                }
            }
        } catch (\Throwable) {
            // Request may not be available in early observer contexts; Context/Env updates above are sufficient.
            WelineEnv::replaceGet($filteredGet);
            foreach ($preservedRouting as $routingKey => $routingValue) {
                WelineEnv::setGet($routingKey, $routingValue);
            }
        }
    }

    /**
     * Internal GET keys injected by Theme/module routers during process_uri_before.
     * Path-only FPC must keep them out of the cache key but restore them after
     * canonicalize so controllers still see layout_type / layout_option.
     *
     * @return list<string>
     */
    private static function internalRouterGetParamKeys(): array
    {
        return [
            'layout_type',
            'layout_option',
            'page_type',
            'theme_page_title',
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function filterGetParamsForCacheKey(array $params, string $pathContextUri = ''): array
    {
        return \Weline\Framework\Http\Fpc\FpcAllowlistedQueryIdentity::filterGetParams(
            $params,
            $this->currentPathCacheKeyQueryAllowlist($pathContextUri),
            \Weline\Framework\Http\Fpc\FpcPierceStamp::isValidCurrentRequest(),
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function getIgnorableGetParamKeys(array $params, string $pathContextUri = ''): array
    {
        $keys = [];
        foreach (\array_keys($params) as $key) {
            $key = (string)$key;
            if ($this->isCacheKeyRetainedQueryParam($key, $pathContextUri)) {
                continue;
            }
            $keys[] = $key;
        }

        return $keys;
    }

    private function filterQueryStringForCacheKey(string $query, string $pathContextUri = ''): string
    {
        return \Weline\Framework\Http\Fpc\FpcAllowlistedQueryIdentity::filterQueryString(
            $query,
            $this->currentPathCacheKeyQueryAllowlist($pathContextUri),
            \Weline\Framework\Http\Fpc\FpcPierceStamp::isValidCurrentRequest(),
        );
    }

    /**
     * @deprecated use FpcAllowlistedQueryIdentity::canonicalValue
     */
    private static function canonicalCacheKeyQueryValue(mixed $value): string
    {
        return \Weline\Framework\Http\Fpc\FpcAllowlistedQueryIdentity::canonicalValue($value);
    }

    /**
     * After canonicalize: non-empty query means Extra query_keys and/or pierce
     * storm identity (Store maps these to ~q/{sha1} html-disk leaves).
     */
    private function canonicalCacheKeyUriHasQueryVariant(string $canonicalFullUri): bool
    {
        $query = (string)(\parse_url(\trim($canonicalFullUri), \PHP_URL_QUERY) ?: '');

        return $query !== '';
    }

    /**
     * Query params retained in the Process/Shared cache identity:
     * - pierce-gated storm keys (_wb_nc / wls_tpl_perf / wls_tpl_route);
     * - path-scoped Extra `query_keys` allowlist (default empty = path-only).
     *
     * @param string $pathContextUri URI whose path selects the Extra allowlist
     *                               (empty → current request raw URI).
     */
    private function isCacheKeyRetainedQueryParam(string $key, string $pathContextUri = ''): bool
    {
        return \Weline\Framework\Http\Fpc\FpcAllowlistedQueryIdentity::isRetainedKey(
            $key,
            $this->currentPathCacheKeyQueryAllowlist($pathContextUri),
            \Weline\Framework\Http\Fpc\FpcPierceStamp::isValidCurrentRequest(),
        );
    }

    private function isPathAllowlistedCacheKeyQueryParam(string $key, string $pathContextUri = ''): bool
    {
        $allow = $this->currentPathCacheKeyQueryAllowlist($pathContextUri);

        return $allow[\strtolower(\trim($key))] ?? false;
    }

    /**
     * @return array<string, bool>
     */
    private function currentPathCacheKeyQueryAllowlist(string $pathContextUri = ''): array
    {
        try {
            $sourceUri = \trim($pathContextUri);
            if ($sourceUri === '') {
                $sourceUri = $this->getRawFullUri();
            }
            $path = $this->policyPath($sourceUri !== '' ? $sourceUri : '/');
            $memo = RequestContext::get(self::MEMO_QUERY_ALLOWLIST);
            if (\is_array($memo)
                && ($memo['sig'] ?? null) === $path
                && \is_array($memo['map'] ?? null)
            ) {
                /** @var array<string, bool> $map */
                $map = $memo['map'];

                return $map;
            }

            $map = [];
            $fullUri = ($sourceUri !== '' && \str_contains($sourceUri, '://'))
                ? $sourceUri
                : ('https://localhost' . ($path === '' ? '/' : $path));
            $policy = $this->effectiveFpcPolicy($fullUri, null, $path);
            foreach (\Weline\Framework\Controller\Extra\FpcPolicySnapshot::queryKeysFromPolicy($policy) as $allowKey) {
                $allowKey = \strtolower(\trim((string)$allowKey));
                if ($allowKey !== '') {
                    $map[$allowKey] = true;
                }
            }

            if (Context::hasCurrent()) {
                RequestContext::set(self::MEMO_QUERY_ALLOWLIST, ['sig' => $path, 'map' => $map]);
            }

            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    private function isIgnorableCacheQueryParam(string $key): bool
    {
        $key = \strtolower(\trim($key));
        if ($key === '') {
            return false;
        }

        if (self::IGNORABLE_QUERY_PARAM_KEYS[$key] ?? false) {
            return true;
        }

        foreach (self::IGNORABLE_QUERY_PARAM_PREFIXES as $prefix) {
            if (\str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, int|string> $parts
     */
    private function buildFullUriFromParts(array $parts, string $query): string
    {
        $uri = (string)$parts['scheme'] . '://';
        if (isset($parts['user'])) {
            $uri .= (string)$parts['user'];
            if (isset($parts['pass'])) {
                $uri .= ':' . (string)$parts['pass'];
            }
            $uri .= '@';
        }

        $uri .= (string)$parts['host'];
        if (isset($parts['port'])) {
            $uri .= ':' . (string)$parts['port'];
        }

        $path = (string)($parts['path'] ?? '/');
        $uri .= $path === '' ? '/' : $path;
        if ($query !== '') {
            $uri .= '?' . $query;
        }

        return $uri;
    }

    private function cache(): CachePoolInterface
    {
        if ($this->cachePool === null) {
            $this->cachePool = $this->cacheManager()->pool('router');
        }

        return $this->cachePool;
    }

    private function cacheManager(): CacheManager
    {
        if ($this->cacheManager === null) {
            $this->cacheManager = ObjectManager::getInstance(CacheManager::class);
        }

        return $this->cacheManager;
    }

    private function resolveAtomicCacheAdapter(string $poolIdentity = 'router'): ?AtomicCacheAdapterInterface
    {
        // An explicitly supplied pool is the complete cache boundary for
        // isolated construction (for example a module-owned adapter or a
        // focused harness). Production ObjectManager construction supplies
        // neither nullable dependency, so non-router locks still resolve the
        // dedicated single_flight pool through CacheManager.
        $useInjectedPool = $poolIdentity === 'router'
            || ($this->cachePool !== null && $this->cacheManager === null);
        $cache = $useInjectedPool
            ? $this->cache()
            : $this->cacheManager()->pool($poolIdentity);
        if (!\method_exists($cache, 'getAdapter')) {
            return null;
        }

        $adapter = $cache->getAdapter();
        return $adapter instanceof AtomicCacheAdapterInterface ? $adapter : null;
    }

    /**
     * @return resource|null
     */
    private function acquireFileLock(string $lockKey)
    {
        $lockDir = VAR_DIR . 'cache' . \DIRECTORY_SEPARATOR . 'router-fpc-locks';
        if (!\is_dir($lockDir) && !@\mkdir($lockDir, 0775, true) && !\is_dir($lockDir)) {
            return null;
        }

        $lockFile = $lockDir . \DIRECTORY_SEPARATOR . \hash('sha256', $lockKey) . '.lock';
        $handle = @\fopen($lockFile, 'c+');
        if ($handle === false) {
            return null;
        }

        if (!@\flock($handle, \LOCK_EX | \LOCK_NB)) {
            @\fclose($handle);
            return null;
        }

        return $handle;
    }

    private function generateLockToken(): string
    {
        try {
            return \bin2hex(\random_bytes(16));
        } catch (\Throwable) {
            return \md5(\uniqid('fpc-lock', true));
        }
    }
}
