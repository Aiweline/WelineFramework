<?php
declare(strict_types=1);

namespace Weline\Server\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ModuleProcessCacheResetterRegistry;
use Weline\Framework\Runtime\ProcessCacheResetContext;
use Weline\Framework\Runtime\ProcessMemoryReclaimFacade;
use Weline\Framework\Runtime\WlsConcurrency;
use Weline\Server\Log\WlsLogger;

final class WorkerResponseMemoryGuard
{
    public const LARGE_RESPONSE_BYTES = 262144;
    public const LARGE_BUFFER_BYTES = 524288;
    /**
     * 超过该体积的响应在改写 Connection 头时必须落诊断日志：
     * ~250MB 级响应在 $headers.$body 拼接时峰值翻倍，是 worker OOM 雪崩
     * 的直接死因（REQ-035）。日志带请求行+响应大小+内存峰值，用于定位
     * 超大响应的来源端点。
     */
    public const DIAGNOSTIC_RESPONSE_BYTES = 67108864;
    /**
     * Soft water mark: reclaim rebuildable process L1 (cold locale bags).
     * Aligned with env.sample + process-l1-pressure-eviction spec (0.70).
     * 0.55 was too eager on small Worker budgets (e.g. 256M) and thrashed dictionaries.
     */
    private const RUNTIME_CACHE_PRESSURE_THRESHOLD = 0.70;
    /** Hard water mark: aggressive process-bag clear + allocator freelist trim (no Worker drain). */
    private const RUNTIME_CACHE_HARD_PRESSURE_THRESHOLD = 0.85;
    /** 绝对量触发 allocator 整理；未知上限时仍保留原 soft 回收。 */
    private const SOFT_HEAP_FORCE_BYTES = 48 * 1024 * 1024;
    /** 未知内存上限时，保留绝对量触发的 aggressive 回收。 */
    private const LARGE_HEAP_FORCE_AGGRESSIVE_BYTES = 64 * 1024 * 1024;
    /**
     * 回收后 shell（real−used）退役下限。小预算（≤~320M）仍≈历史 48MiB；
     * 大预算再按 {@see ZEND_SHELL_DRAIN_LIMIT_FRACTION} 放大，避免 1G Worker 被 ~50MiB 空壳抖死。
     */
    private const ZEND_SHELL_DRAIN_BYTES_FLOOR = 48 * 1024 * 1024;
    private const ZEND_SHELL_DRAIN_BYTES_CAP = 256 * 1024 * 1024;
    private const ZEND_SHELL_DRAIN_LIMIT_FRACTION = 0.15;
    /** limit 未知时的绝对空壳线（高于 floor，低于典型 1G 缩放值）。 */
    private const ZEND_SHELL_DRAIN_BYTES_UNKNOWN_LIMIT = 128 * 1024 * 1024;
    /** real 相对 warm baseline 超标下限；随 limit 略放大。 */
    private const ZEND_REAL_OVER_BASELINE_DRAIN_BYTES_FLOOR = 32 * 1024 * 1024;
    private const ZEND_REAL_OVER_BASELINE_DRAIN_BYTES_CAP = 128 * 1024 * 1024;
    private const ZEND_REAL_OVER_BASELINE_LIMIT_FRACTION = 0.0625;
    private const ZEND_REAL_OVER_BASELINE_BYTES_UNKNOWN_LIMIT = 64 * 1024 * 1024;
    /** Capture warm baseline only when shell is small enough to look like framework floor. */
    private const ZEND_WARM_BASELINE_MAX_SHELL_BYTES = 24 * 1024 * 1024;
    private const ZEND_WARM_BASELINE_MAX_USED_BYTES = 96 * 1024 * 1024;
    /** Absolute Zend-real headroom below this → loop shed even under soft ratio. */
    private const LOOP_HEADROOM_SHED_BYTES = 64 * 1024 * 1024;
    /**
     * Hard floor for Fiber admission fail-closed: only here (or after full queue wait)
     * do we 503. Soft headroom below {@see LOOP_HEADROOM_SHED_BYTES} prefers delay.
     */
    private const ADMISSION_MEMORY_HARD_FLOOR_BYTES = 16 * 1024 * 1024;
    /**
     * When Worker `--memory-limit` is known and no explicit headroom override is set,
     * soft admission headroom scales as this fraction of the limit (never below
     * {@see LOOP_HEADROOM_SHED_BYTES}). 256M → ~102MiB soft → prefer delay/503 over
     * admitting until process-fatal OOM (Nginx 502).
     */
    /**
     * Soft headroom fraction of Worker memory_limit.
     * Keep one budget for all sizes: loosening ≥512M raised max_active and caused
     * upstream closes (Nginx 502) under mix30; prefer queue/503 over process death.
     */
    private const ADMISSION_MEMORY_HEADROOM_FRACTION = 0.40;
    /**
     * Worker memory headroom policy (2026-11-11 design, dead-band fix 2026-11-11).
     * Fixed mode (default) thresholds in absolute bytes ("remaining headroom"):
     * - admit new Fiber while remaining headroom ≥ 50MiB;
     * - drain Worker when remaining headroom ≤ 45MiB  (was 25MiB; raised to close the
     *   (25, 50)MiB dead band where the Worker rejected every request but never drained);
     * - schedule Worker restart when remaining headroom ≤ 10MiB.
     * The resulting dead band is (45, 50)MiB = 5MiB, small enough that a single
     * compaction cycle reliably clears it.
     * Percent mode (configurable) thresholds are fractions of the Worker limit:
     * - admit at ≥ 30% / drain at ≤ 15% / restart at ≤ 10% of remaining.
     */
    private const ADMISSION_FIXED_HEADROOM_BYTES = 50 * 1024 * 1024;
    private const MEMORY_DRAIN_FIXED_HEADROOM_BYTES = 45 * 1024 * 1024;
    private const WORKER_RESTART_FIXED_HEADROOM_BYTES = 10 * 1024 * 1024;
    private const ADMISSION_PERCENT_HEADROOM_FRACTION = 0.30;
    private const MEMORY_DRAIN_PERCENT_HEADROOM_FRACTION = 0.15;
    private const WORKER_RESTART_PERCENT_HEADROOM_FRACTION = 0.10;
    private const GUARD_HEADROOM_MODE_FIXED = 'fixed';
    private const GUARD_HEADROOM_MODE_PERCENT = 'percent';
    /**
     * Budget per admitted short-request Fiber when clamping configured max_active
     * to the Worker memory_limit (storefront render growth, not RSS snapshot).
     */
    private const ADMISSION_PER_ACTIVE_FIBER_BUDGET_BYTES = 32 * 1024 * 1024;
    /** Admission rejects are logged unconditionally: this many, then at most one per interval. */
    private const ADMISSION_REJECT_LOG_BURST = 5;
    private const ADMISSION_REJECT_LOG_INTERVAL_SECONDS = 5.0;
    /**
     * 准入死带自愈窗：admission 阈 = drain 带 + 20MiB，real 高位不回落时
     * worker 会停在 [drain 带, admission 阈) 区间无限 503 且永不退役。
     * 该窗口内确实拒绝过 ⇔ 本 worker 已不可用 → 主循环按退役处理。
     */
    private const ADMISSION_STALL_DRAIN_WINDOW_SECONDS = 60.0;
    /**
     * 小内存上限比例护栏（128M 极限实测 2026-12-13）：固定 50/45/10MiB 储备
     * 在 128M 上是 limit 的 51%，Worker 启动后 real≈96MiB 只剩 32MiB 余量，
     * 准入永远关死 → 全站 503。储备必须随 limit 收缩，且保持
     * admission ≥ drain + margin 的不变式（margin 同比例收缩）。
     * limit ≥ 512M 时比例值 ≥ 固定值，行为与历史完全一致。
     */
    private const SMALL_LIMIT_ADMISSION_FRACTION = 0.20;
    private const SMALL_LIMIT_DRAIN_FRACTION = 0.10;
    private const SMALL_LIMIT_RESTART_FRACTION = 0.05;
    private const SMALL_LIMIT_ADMISSION_MARGIN_FRACTION = 0.06;
    private const SMALL_LIMIT_ADMISSION_FLOOR_BYTES = 16 * 1024 * 1024;
    private const SMALL_LIMIT_DRAIN_FLOOR_BYTES = 8 * 1024 * 1024;
    private const SMALL_LIMIT_RESTART_FLOOR_BYTES = 4 * 1024 * 1024;
    private const SMALL_LIMIT_ADMISSION_MARGIN_FLOOR_BYTES = 4 * 1024 * 1024;
    /**
     * 比例收缩只作用于该上限以下的极限小预算；≥256MiB 时完全保留历史固定带
     * （256MiB 的 50/45/10MiB 是用户 2026-11-11 冻结的决策，不得被小内存护栏顺手改掉）。
     */
    private const SMALL_LIMIT_SCALE_CEILING_BYTES = 256 * 1024 * 1024;
    /** Zend shell (real−used) above this → gc_mem_caches without wiping bags. */
    private const LOOP_SHELL_TRIM_BYTES = 24 * 1024 * 1024;
    /** used above this → soft rebuildable process-cache reclaim (busy-safe OM when peers). */
    private const LOOP_USED_SOFT_RECLAIM_BYTES = 96 * 1024 * 1024;
    /** 1G Worker: used 25% (256MiB) and shell 5% (51MiB) before loop reclaim. */
    private const LOOP_USED_SOFT_RECLAIM_LIMIT_FRACTION = 0.25;
    private const LOOP_SHELL_TRIM_LIMIT_FRACTION = 0.05;
    private const LOOP_USED_SOFT_RECLAIM_CAP_BYTES = 384 * 1024 * 1024;
    private const LOOP_SHELL_TRIM_CAP_BYTES = 128 * 1024 * 1024;
    /**
     * A loop shed that frees less than this is a no-op on the current heap shape
     * (usually the framework floor); do not repeat it every scheduler tick.
     */
    private const LOOP_SHED_MIN_GAIN_BYTES = 4 * 1024 * 1024;
    /** After a no-gain shed, wait for this much used growth or the cooldown. */
    private const LOOP_SHED_RETRY_GROWTH_BYTES = 16 * 1024 * 1024;
    private const LOOP_SHED_RETRY_COOLDOWN_SECONDS = 60.0;

    // ---- D-FW-27b 阶段二：斜率自适应余量 + 翻牌 output capture 保护 ----
    /** 斜率估计窗默认秒数（`wls.memory_guard.slope_window_sec` 可配，夹取 120-900）。 */
    private const ADAPTIVE_SLOPE_WINDOW_SECONDS_DEFAULT = 300.0;
    private const ADAPTIVE_SLOPE_WINDOW_SECONDS_MIN = 120.0;
    private const ADAPTIVE_SLOPE_WINDOW_SECONDS_MAX = 900.0;
    /**
     * 斜率样本冷启动守卫：窗口覆盖不足该秒数时 est_slope=0 退回静态带——
     * warmup 期合法大块分配（opcache 填充/词典预热）不污染斜率。
     */
    private const ADAPTIVE_SLOPE_MIN_COVERAGE_SECONDS = 60.0;
    /**
     * drain 倒排提前量默认 X=600s（裁决确认，`wls.memory_guard.drain_adaptive_lead_sec`
     * 可配，夹取 60-1800；**0 = 回退总阀：整体退回静态带**）。
     */
    private const ADAPTIVE_DRAIN_LEAD_SECONDS_DEFAULT = 600.0;
    private const ADAPTIVE_DRAIN_LEAD_SECONDS_MIN = 60.0;
    private const ADAPTIVE_DRAIN_LEAD_SECONDS_MAX = 1800.0;
    /** restart 带按 X×0.25 派生（裁决认可）：OOM 贴身兜底与 drain 保持量级差。 */
    private const ADAPTIVE_RESTART_LEAD_FRACTION = 0.25;
    /** 自适应带上限：drain ≤ limit×35%（防小预算 worker 被挤出全部寿命）。 */
    private const ADAPTIVE_DRAIN_CAP_LIMIT_FRACTION = 0.35;
    /** restart 带上限：limit×10%，防小预算反超 drain 带。 */
    private const ADAPTIVE_RESTART_CAP_LIMIT_FRACTION = 0.10;
    /** admission ≥ drain + 该余量：drain 触发前准入已关，翻牌窗新请求贡献源机制化归零。 */
    private const ADAPTIVE_ADMISSION_MARGIN_BYTES = 20 * 1024 * 1024;

    /**
     * Zend allocator sweep (gc_mem_caches) + cycle collector are the top cold
     * request CPU cost once a Worker heap sits under hard ratio pressure: the
     * sweep walks every free chunk and was executed per response (up to 4×).
     * Trim only when the heap actually grew or the cooldown expired; keep an
     * emergency path for true OOM headroom.
     */
    private const ALLOCATOR_TRIM_COOLDOWN_SECONDS = 2.0;
    private const ALLOCATOR_TRIM_MIN_GROWTH_BYTES = 8 * 1024 * 1024;
    private const ALLOCATOR_TRIM_EMERGENCY_HEADROOM_BYTES = 32 * 1024 * 1024;

    private static ?array $runtimeCacheThresholds = null;
    /** Pressure denominator from Worker `--memory-limit` (ignore DevTool-inflated ini). */
    private static ?int $pressureLimitBytes = null;
    /**
     * Optional override for Fiber admission absolute headroom (bytes).
     * Null → {@see LOOP_HEADROOM_SHED_BYTES} or env `wls.fiber.admission_memory_headroom_bytes`.
     */
    private static ?int $admissionMemoryHeadroomBytes = null;
    /** Optional override for hard fail-closed floor (bytes). Null → {@see ADMISSION_MEMORY_HARD_FLOOR_BYTES}. */
    private static ?int $admissionMemoryHardFloorBytes = null;
    /** Headroom policy mode: null → {@see GUARD_HEADROOM_MODE_FIXED}. */
    private static ?string $headroomMode = null;
    /** Optional fixed-mode drain headroom override (bytes); null → {@see MEMORY_DRAIN_FIXED_HEADROOM_BYTES}. */
    private static ?int $drainHeadroomBytes = null;
    /** Optional fixed-mode worker-restart headroom override (bytes); null → {@see WORKER_RESTART_FIXED_HEADROOM_BYTES}. */
    private static ?int $restartHeadroomBytes = null;
    /** Lowest clean Zend-real seen after reclaim (framework warm floor). */
    private static ?int $warmRealBaselineBytes = null;
    /** D-FW-27b 阶段二件套一：与 real 基线同点捕获的 warm used 基线（双证归因面）。 */
    private static ?int $warmUsedBaselineBytes = null;
    /**
     * 斜率样本环形缓冲：[['t'=>float,'real'=>int,'used'=>int], ...]。
     * 由 worker 主循环 5s 内存检查点喂入；只保留 slope_window 内的样本。
     *
     * @var list<array{t:float,real:int,used:int}>
     */
    private static array $memorySlopeSamples = [];
    /**
     * 退役意向终生标志：任一内存类退役通道（memory_pressure_drain/restart、
     * zend_mm_ratchet、fiber_output_buffer_overflow）发出意向即置位——该 worker
     * 已判死，不存在「回心转意」，无需复位逻辑（进程随退役消亡）。
     */
    private static bool $retirementIntentNoted = false;

    /**
     * 真正进入排水（TYPE_DRAIN / 已关监听 / 等待在途归零退出）才为 true。
     * 仅发出回收意向、仍在 await_master 等待 new-first 接班 Worker 就绪期间不得置位——
     * 否则监听 socket 还开着接新请求，准入却恒拒，造成长达数十秒的错误 503 窗口。
     */
    private static bool $retirementDrainEnforced = false;
    private static ?string $drainAfterResponseReason = null;
    private static int $incompleteRequestFiberCancelStreak = 0;
    /** Passiveive counters for Master capacity advisor (statusReport scalars). */
    private static int $compactSoftCount = 0;
    private static int $compactHardCount = 0;
    private static int $drainRequestCount = 0;
    private static float $lastPressure = 0.0;
    private static int $admissionMemoryRejects = 0;
    /** 最近一次准入内存拒绝的墙钟时间（microtime）；0 = 本进程从未拒绝。 */
    private static float $lastAdmissionMemoryRejectAt = 0.0;
    private static int $lastAbsoluteHeadroomBytes = 0;
    /** Effective headroom required by the last admission evaluation (bytes). */
    private static int $lastAdmissionHeadroomThresholdBytes = 0;
    /** Active short-request Fibers seen by the last admission evaluation; null = legacy fixed fraction. */
    private static ?int $lastAdmissionActiveFibers = null;
    /** Rate limiting for reject `error_log` (admission rejects must stay visible without verbose logging). */
    private static int $admissionRejectLogEmitted = 0;
    private static int $admissionRejectLogSuppressed = 0;
    private static float $lastAdmissionRejectLogAt = 0.0;
    /** Loop-shed hysteresis: avoid clearing rebuildable caches when the last attempt freed nothing. */
    private static float $lastLoopShedAt = 0.0;
    private static int $lastLoopShedUsed = 0;
    private static int $lastLoopShedGain = 0;
    private static bool $loopShedSuppressedLogged = false;
    private static float $lastAllocatorTrimAt = 0.0;
    private static int $lastAllocatorTrimReal = 0;

    /** Consecutive incomplete Fiber cancels before Worker quarantine. */
    public const INCOMPLETE_REQUEST_FIBER_CANCEL_QUARANTINE_STREAK = 3;

    /** SSE 等长连接写队列上限：客户端读慢时防止无限积压导致 Worker OOM */
    public const SSE_MAX_PENDING_WRITE_BYTES = 8388608;

    public static function shouldForceConnectionClose(
        bool $keepAlive,
        bool $isLongLivedProtocol,
        int $responseBytes,
        int $bufferedBytes = 0
    ): bool {
        if (!$keepAlive || $isLongLivedProtocol) {
            return false;
        }

        if ($responseBytes >= self::LARGE_RESPONSE_BYTES) {
            return true;
        }

        if ($bufferedBytes >= self::LARGE_BUFFER_BYTES) {
            return true;
        }

        return ($responseBytes + $bufferedBytes) >= self::LARGE_BUFFER_BYTES;
    }

    /**
     * D-FW-27b-1：诊断阈值 env 可配（`wls.memory_guard.diagnostic_response_bytes`）。
     * 默认 64MB 在生产零命中——单发巨型响应不存在，贡献面在 20-60MB 级中端点；
     * 投产观测期建议配置 16MB 抓取贡献面。读 env 失败/未配置时回落常量默认。
     */
    private static function diagnosticResponseBytes(): int
    {
        static $resolved = null;
        if ($resolved !== null) {
            return $resolved;
        }
        $resolved = self::DIAGNOSTIC_RESPONSE_BYTES;
        try {
            if (\defined('BP') && \class_exists(\Weline\Framework\App\Env::class, false)) {
                $raw = \Weline\Framework\App\Env::get('wls.memory_guard.diagnostic_response_bytes', 0);
                if (\is_numeric($raw) && (int)$raw > 0) {
                    $resolved = \max(1024 * 1024, \min(512 * 1024 * 1024, (int)$raw));
                }
            }
        } catch (\Throwable) {
            // 配置读取失败回落默认常量
        }

        return $resolved;
    }

    public static function forceConnectionCloseHeader(string $httpResponse, string $requestLine = ''): string
    {
        $responseBytes = \strlen($httpResponse);
        if ($responseBytes >= self::diagnosticResponseBytes()) {
            $diagLine = '[REQ-035] 超大响应改写 Connection 头（内存峰值翻倍 OOM 风险）'
                . ' response_bytes=' . $responseBytes
                . ' memory_usage=' . \memory_get_usage(true)
                . ' memory_peak=' . \memory_get_peak_usage(true)
                . ' request=' . ($requestLine !== '' ? \substr($requestLine, 0, 300) : '(unknown)');
            // 双通道：WlsLogger 走 worker 主日志；error_log 保底进 PHP/WLS error log
            // （即 REQ-035 原 OOM fatal 的同一监控通道，不依赖 logger 缓冲初始化环境）
            \error_log($diagLine);
            WlsLogger::warning_($diagLine);
        }

        $headerEnd = \strpos($httpResponse, "\r\n\r\n");
        if ($headerEnd === false) {
            return $httpResponse;
        }

        $headers = \substr($httpResponse, 0, $headerEnd);
        $body = \substr($httpResponse, $headerEnd);

        if (\preg_match('/\r\nConnection:\s*[^\r\n]*/i', $headers) === 1) {
            $headers = (string) \preg_replace(
                '/\r\nConnection:\s*[^\r\n]*/i',
                "\r\nConnection: close",
                $headers,
                1
            );
        } else {
            $headers .= "\r\nConnection: close";
        }

        return $headers . $body;
    }

    public static function responseRequestsConnectionClose(string $httpResponse): bool
    {
        $headerEnd = \strpos($httpResponse, "\r\n\r\n");
        if ($headerEnd === false) {
            return false;
        }

        $headers = \substr($httpResponse, 0, $headerEnd);
        if (\preg_match('/(?:^|\r\n)Connection:\s*close(?:\r\n|$)/i', $headers) === 1) {
            return true;
        }

        return false;
    }

    /**
     * An event-backed listener shared by multiple processes can deliver one
     * wake-up for a whole connection burst. Accepting only one socket from
     * that wake-up leaves the kernel queue exposed while the Worker handles
     * the accepted request. This is especially visible on macOS, where the
     * effective listen backlog is commonly 128 and an HTTP/2 edge connection
     * can fan out hundreds of loopback upstream connects at once.
     *
     * Drain a bounded batch for every event-backed shared listener. Retain
     * one-at-a-time fairness only for the level-triggered select driver.
     */
    public static function listenerAcceptBatchLimit(
        bool $sharedListener,
        string $osFamily,
        string $eventLoopDriver
    ): int {
        if (!$sharedListener) {
            return 64;
        }

        return \strtolower(\trim($eventLoopDriver)) === 'event'
            ? 64
            : 1;
    }

    /**
     * During a server-initiated drain the response already advertises
     * `Connection: close`. Keep the transport readable until the peer
     * acknowledges that contract with FIN (or the bounded drain deadline
     * expires) instead of closing immediately after fwrite().
     *
     * This prevents an upstream keepalive peer from selecting the socket in
     * the small interval between the Worker write and its response-header
     * parsing, which would otherwise turn the close into a request-side RST.
     * Multiplexed protocols use their own GOAWAY/stream-drain handshake.
     */
    public static function shouldAwaitPeerCloseAfterDrainResponse(
        bool $drainRequested,
        bool $isLongLivedProtocol,
        bool $isMultiplexedProtocol = false
    ): bool {
        return $drainRequested && !$isLongLivedProtocol && !$isMultiplexedProtocol;
    }

    public static function shouldCompactAfterDrain(int $releasedBytes): bool
    {
        return $releasedBytes >= self::LARGE_RESPONSE_BYTES;
    }

    /**
     * Call after the request Fiber is removed from the Worker active set.
     * During after_reset the current Fiber is still counted, so compaction must
     * wait until the active set no longer includes it (keep-warm lifecycle).
     *
     * @return array<string,mixed>|null
     */
    public static function setPressureMemoryLimitBytes(int $bytes): void
    {
        self::$pressureLimitBytes = $bytes > 0 ? $bytes : null;
    }

    /**
     * Optional absolute headroom threshold for Fiber admission (bytes).
     * Pass 0 to clear and fall back to {@see LOOP_HEADROOM_SHED_BYTES} / env.
     */
    public static function setAdmissionMemoryHeadroomBytes(int $bytes): void
    {
        self::$admissionMemoryHeadroomBytes = $bytes > 0 ? $bytes : null;
    }

    /**
     * Absolute Zend-real headroom: memory_limit − memory_get_usage(true).
     * Unknown / unlimited limit → {@see \PHP_INT_MAX}.
     */
    public static function absoluteHeadroomBytes(): int
    {
        $limitBytes = self::getMemoryLimitBytes();
        $realBytes = \memory_get_usage(true);
        $headroom = $limitBytes > 0 ? \max(0, $limitBytes - $realBytes) : \PHP_INT_MAX;
        self::$lastAbsoluteHeadroomBytes = $headroom;

        return $headroom;
    }

    /**
     * Cheap probe (+ optional critical shed) before admitting a short-request Fiber.
     * Does not emit HTTP, drain, or exit. Healthy path skips compact.
     *
     * Policy: soft headroom miss → prefer queue/delay (`admit=false`, `critical=false`);
     * hard floor miss → fail-closed (`critical=true`). Callers MUST wait when not critical.
     *
     * `$activeFibers` is the number of running non-SSE request Fibers (see
     * `wlsCountActiveFibersForAdmission`). When supplied, the required headroom
     * scales with the concurrency that can actually grow the heap; `null` keeps
     * the legacy fixed fraction (unlimited / max_active=0 paths).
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
    public static function evaluateAdmissionMemoryGate(
        bool $compactIfNeeded = true,
        ?int $activeFibers = null,
    ): array {
        // D-FW-27b：仅真正进入排水（已关监听/在途排空）才恒拒新 admit（`critical=false` 队列语义，调用方快速放行重试）。
        // 仅发出回收意向的 await_master 窗口保持正常服役：new-first 语义由接班 Worker READY 后再收 TYPE_DRAIN 保证。
        if (self::$retirementDrainEnforced) {
            self::$lastAdmissionActiveFibers = $activeFibers;

            return [
                'admit' => false,
                'critical' => false,
                'absolute_headroom_bytes' => self::absoluteHeadroomBytes(),
                'pressure' => self::getMemoryPressure(),
                'compacted' => false,
                'reason' => 'retirement_draining',
            ];
        }

        $thresholds = self::getRuntimeCacheThresholds();
        $pressure = self::getMemoryPressure();
        self::$lastPressure = $pressure;
        $headroom = self::absoluteHeadroomBytes();
        // D-FW-27b 阶段二：准入阈走自适应不变式 admission=max(静态, drain+20MiB)。
        // 静态口径 admissionMemoryHeadroomThresholdBytes() 本身不改（它是自适应的 floor 输入）。
        $baseThreshold = self::adaptiveAdmissionHeadroomBytesForLimit();
        $threshold = $activeFibers === null
            ? $baseThreshold
            : self::admissionHeadroomThresholdBytesForConcurrency($baseThreshold, $activeFibers);
        self::$lastAdmissionHeadroomThresholdBytes = $threshold;
        self::$lastAdmissionActiveFibers = $activeFibers;
        $hardFloor = self::admissionMemoryHardFloorBytes();
        $compacted = false;

        // Healthy: enough absolute headroom and below soft ratio → admit without shed.
        if ($headroom >= $threshold && $pressure < $thresholds['soft']) {
            return [
                'admit' => true,
                'critical' => false,
                'absolute_headroom_bytes' => $headroom,
                'pressure' => $pressure,
                'compacted' => false,
                'reason' => null,
            ];
        }

        if ($compactIfNeeded) {
            self::compactForNewRequestHeadroom(false);
            $compacted = true;
            $pressure = self::getMemoryPressure();
            self::$lastPressure = $pressure;
            $headroom = self::absoluteHeadroomBytes();
        }

        $admit = $headroom >= $threshold;
        $critical = !$admit && $headroom < $hardFloor;

        return [
            'admit' => $admit,
            'critical' => $critical,
            'absolute_headroom_bytes' => $headroom,
            'pressure' => $pressure,
            'compacted' => $compacted,
            'reason' => $admit ? null : 'memory_pressure',
        ];
    }

    /**
     * Headroom required for the given concurrency.
     *
     * {@see GUARD_HEADROOM_MODE_FIXED} (default): the Worker design headroom
     * (`ADMISSION_FIXED_HEADROOM_BYTES` = 50MiB remaining) governs directly —
     * admission is decided by the remaining headroom, not by an additive
     * per-Fiber budget, so an idle Worker keeps accepting Fibers while a busy
     * one is bounded only by the 50MiB / 25MiB / 10MiB chain.
     *
     * {@see GUARD_HEADROOM_MODE_PERCENT}: scales with the Worker limit
     * (30% remaining for the next Fiber).
     */
    public static function admissionHeadroomThresholdBytesForConcurrency(
        int $baseThresholdBytes,
        int $activeFibers,
    ): int {
        unset($activeFibers);

        $base = \max(0, $baseThresholdBytes);
        if ($base <= 0) {
            return 0;
        }

        if (self::fiberHeadroomMode() === self::GUARD_HEADROOM_MODE_PERCENT) {
            $limitBytes = self::getMemoryLimitBytes();
            if ($limitBytes <= 0) {
                return \max(self::admissionMemoryHardFloorBytes(), $base);
            }

            $threshold = (int) \floor($limitBytes * self::ADMISSION_PERCENT_HEADROOM_FRACTION);
            $hardFloor = self::admissionMemoryHardFloorBytes();
            $capped = \max($hardFloor, \min($threshold, \max($hardFloor, $limitBytes - $hardFloor)));

            // D-FW-27b 阶段二：percent 推导值同样不得压穿自适应不变式
            //（admission ≥ drain+20MiB，base 已是自适应口径）。
            return \max($capped, $base);
        }

        return $base;
    }

    /**
     * Optional hard-floor override (bytes). Pass 0 to clear.
     */
    public static function setAdmissionMemoryHardFloorBytes(int $bytes): void
    {
        self::$admissionMemoryHardFloorBytes = $bytes > 0 ? $bytes : null;
    }

    public static function noteAdmissionMemoryReject(): void
    {
        self::$admissionMemoryRejects++;
        self::$lastAdmissionMemoryRejectAt = \microtime(true);
        self::logAdmissionMemoryReject();
    }

    /**
     * 近期（默认 60s）是否发生过准入内存拒绝。
     */
    public static function admissionRejectWithin(float $windowSeconds = self::ADMISSION_STALL_DRAIN_WINDOW_SECONDS, ?float $now = null): bool
    {
        if (self::$lastAdmissionMemoryRejectAt <= 0.0) {
            return false;
        }
        $now ??= \microtime(true);

        return ($now - self::$lastAdmissionMemoryRejectAt) <= \max(0.0, $windowSeconds);
    }

    /**
     * 准入死带自愈判定（worker 主循环 5s tick 调用）。
     *
     * admission 阈恒为 drain 带 + 20MiB，用于「drain 前先关准入」；但当 Zend-real
     * 高位不回落（allocator 竞技场只涨不还 / 进程级缓存）时，worker 会永久停在
     * [drain 带, admission 阈)：新请求全拒（503）却永远到不了 drain 带，形成自锁。
     * 判据 = 余量已低于 admission 阈（准入已关）且窗口内确实拒绝过 → 该 worker
     * 已无自愈可能，主循环应走既有退役排水链路，而不是无限 503。
     */
    public static function shouldDrainForAdmissionStall(int $realBytes, ?float $now = null): bool
    {
        $limitBytes = self::getMemoryLimitBytes();
        if ($limitBytes <= 0 || $realBytes <= 0) {
            return false;
        }
        $headroom = \max(0, $limitBytes - $realBytes);
        if ($headroom > self::adaptiveAdmissionHeadroomBytesForLimit($limitBytes)) {
            return false;
        }

        return self::admissionRejectWithin(self::ADMISSION_STALL_DRAIN_WINDOW_SECONDS, $now);
    }

    /**
     * `WlsLogger::warning_()` is dropped unless `wls.log.verbose` is set, which
     * turns a Worker that rejects 100% of uncached traffic into a silent 503.
     * Emit one line per rejection (then rate-limited) straight to `error_log`
     * so the reason is always visible on disk.
     */
    private static function logAdmissionMemoryReject(): void
    {
        try {
            $now = \microtime(true);
            $burst = self::$admissionRejectLogEmitted < self::ADMISSION_REJECT_LOG_BURST;
            if (!$burst && ($now - self::$lastAdmissionRejectLogAt) < self::ADMISSION_REJECT_LOG_INTERVAL_SECONDS) {
                self::$admissionRejectLogSuppressed++;

                return;
            }

            $suppressed = self::$admissionRejectLogSuppressed;
            self::$admissionRejectLogSuppressed = 0;
            self::$admissionRejectLogEmitted++;
            self::$lastAdmissionRejectLogAt = $now;

            $threshold = self::$lastAdmissionHeadroomThresholdBytes > 0
                ? self::$lastAdmissionHeadroomThresholdBytes
                : self::admissionMemoryHeadroomThresholdBytes();
            $limit = self::getMemoryLimitBytes();
            // D-FW-27b 阶段二：增列 slope_real——503 与泄漏速度的关系可查。
            $slopeRealMiBPerMin = \round(self::memorySlopeEstimate()['slope_real'] * 60 / 1048576, 2);
            \error_log(\sprintf(
                '[WLS][admission] memory_pressure reject pid=%d headroom=%d bytes threshold=%d bytes'
                . ' active_fibers=%s used=%d bytes real=%d bytes limit=%s rejects=%d suppressed=%d slope_real=%sMiB/min',
                \getmypid(),
                self::$lastAbsoluteHeadroomBytes,
                $threshold,
                self::$lastAdmissionActiveFibers === null ? 'legacy' : (string) self::$lastAdmissionActiveFibers,
                \memory_get_usage(false),
                \memory_get_usage(true),
                $limit > 0 ? (string) $limit : 'unlimited',
                self::$admissionMemoryRejects,
                $suppressed,
                (string)$slopeRealMiBPerMin
            ));
        } catch (\Throwable) {
        }
    }

    /**
     * Soft admission headroom. Mode {@link GUARD_HEADROOM_MODE_FIXED} (default):
     * the Worker design headroom is used directly ({@see ADMISSION_FIXED_HEADROOM_BYTES});
     * an explicit setter / env override wins. Mode
     * {@link GUARD_HEADROOM_MODE_PERCENT}: scales with Worker `--memory-limit`
     * ({@see ADMISSION_PERCENT_HEADROOM_FRACTION} remaining).
     */
    public static function admissionMemoryHeadroomThresholdBytes(): int
    {
        if (self::$admissionMemoryHeadroomBytes !== null && self::$admissionMemoryHeadroomBytes > 0) {
            return self::$admissionMemoryHeadroomBytes;
        }

        if (self::fiberHeadroomMode() === self::GUARD_HEADROOM_MODE_PERCENT) {
            $limitBytes = self::getMemoryLimitBytes();
            if ($limitBytes <= 0) {
                return self::LOOP_HEADROOM_SHED_BYTES;
            }

            $threshold = (int) \floor($limitBytes * self::ADMISSION_PERCENT_HEADROOM_FRACTION);
            $hardFloor = self::admissionMemoryHardFloorBytes();
            $capped = \max($hardFloor, \min($threshold, \max($hardFloor, $limitBytes - $hardFloor)));

            return $capped;
        }

        // Fixed mode: explicit env override wins over the 50MiB design default.
        foreach ([
            'wls.memory_guard.fiber_admission_headroom_bytes',
            'wls.fiber.admission_memory_headroom_bytes',
        ] as $envKey) {
            $envRaw = $_ENV[$envKey]
                ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal($envKey, null)
                ?? \getenv($envKey);
            if (\is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw)) {
                $parsed = (int)$envRaw;
                if ($parsed > 0) {
                    return $parsed;
                }
            }
        }

        return self::scaleBandForLimit(
            self::ADMISSION_FIXED_HEADROOM_BYTES,
            self::SMALL_LIMIT_ADMISSION_FLOOR_BYTES,
            self::SMALL_LIMIT_ADMISSION_FRACTION,
            self::getMemoryLimitBytes()
        );
    }

    /**
     * Headroom policy mode: {@see GUARD_HEADROOM_MODE_FIXED} (default) or
     * {@see GUARD_HEADROOM_MODE_PERCENT}. Configurable via
     * `wls.memory_guard.fiber_headroom_mode`.
     */
    public static function fiberHeadroomMode(): string
    {
        if (self::$headroomMode !== null && self::$headroomMode !== '') {
            return self::$headroomMode;
        }

        $envRaw = $_ENV['wls.memory_guard.fiber_headroom_mode']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.memory_guard.fiber_headroom_mode', null)
            ?? \getenv('wls.memory_guard.fiber_headroom_mode');
        if (\is_string($envRaw) && \in_array(\trim($envRaw), [self::GUARD_HEADROOM_MODE_FIXED, self::GUARD_HEADROOM_MODE_PERCENT], true)) {
            return \trim($envRaw);
        }

        return self::GUARD_HEADROOM_MODE_FIXED;
    }

    public static function setFiberHeadroomMode(string $mode): void
    {
        $normalized = \trim($mode);
        self::$headroomMode = $normalized !== '' ? $normalized : self::GUARD_HEADROOM_MODE_FIXED;
    }

    /**
     * 固定储备的小内存比例收缩：max(floor, min(fixed, floor(limit×fraction)))。
     * limit 未知（≤0）或 ≥{@see SMALL_LIMIT_SCALE_CEILING_BYTES} 时保持固定值
     *（256MiB 历史带是冻结决策，小内存护栏只在极限预算下生效）。
     */
    private static function scaleBandForLimit(int $fixedBytes, int $floorBytes, float $fraction, int $limitBytes): int
    {
        if ($limitBytes <= 0 || $limitBytes >= self::SMALL_LIMIT_SCALE_CEILING_BYTES) {
            return $fixedBytes;
        }

        return \max($floorBytes, \min($fixedBytes, (int) \floor($limitBytes * $fraction)));
    }

    /**
     * Drain headroom in FIXED mode (remaining headroom ≤ this → drain) with
     * {@see MEMORY_DRAIN_FIXED_HEADROOM_BYTES} default (45MiB, dead-band-fix); in PERCENT mode the
     * threshold is {@see MEMORY_DRAIN_PERCENT_HEADROOM_FRACTION} of the limit.
     * Optional override via `wls.memory_guard.fiber_drain_headroom_bytes`.
     */
    public static function memoryDrainHeadroomBytesForLimit(?int $limitBytes = null): int
    {
        $limitBytes ??= self::$pressureLimitBytes;
        if ($limitBytes === null || $limitBytes <= 0) {
            return self::MEMORY_DRAIN_FIXED_HEADROOM_BYTES;
        }

        if (self::fiberHeadroomMode() === self::GUARD_HEADROOM_MODE_PERCENT) {
            return (int) \floor($limitBytes * self::MEMORY_DRAIN_PERCENT_HEADROOM_FRACTION);
        }

        if (self::$drainHeadroomBytes !== null && self::$drainHeadroomBytes > 0) {
            return self::$drainHeadroomBytes;
        }

        $envRaw = $_ENV['wls.memory_guard.fiber_drain_headroom_bytes']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.memory_guard.fiber_drain_headroom_bytes', null)
            ?? \getenv('wls.memory_guard.fiber_drain_headroom_bytes');
        if (\is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw)) {
            $parsed = (int)$envRaw;
            if ($parsed > 0) {
                return $parsed;
            }
        }

        return self::scaleBandForLimit(
            self::MEMORY_DRAIN_FIXED_HEADROOM_BYTES,
            self::SMALL_LIMIT_DRAIN_FLOOR_BYTES,
            self::SMALL_LIMIT_DRAIN_FRACTION,
            $limitBytes
        );
    }

    /**
     * Worker-restart headroom in FIXED mode (remaining headroom ≤ this → schedule
     * worker restart) with {@see WORKER_RESTART_FIXED_HEADROOM_BYTES} default (10MiB);
     * in PERCENT mode the threshold is {@see WORKER_RESTART_PERCENT_HEADROOM_FRACTION}
     * of the limit. Optional override via `wls.memory_guard.fiber_restart_headroom_bytes`.
     */
    public static function workerRestartHeadroomBytesForLimit(?int $limitBytes = null): int
    {
        $limitBytes ??= self::$pressureLimitBytes;
        if ($limitBytes === null || $limitBytes <= 0) {
            return self::WORKER_RESTART_FIXED_HEADROOM_BYTES;
        }

        if (self::fiberHeadroomMode() === self::GUARD_HEADROOM_MODE_PERCENT) {
            return (int) \floor($limitBytes * self::WORKER_RESTART_PERCENT_HEADROOM_FRACTION);
        }

        if (self::$restartHeadroomBytes !== null && self::$restartHeadroomBytes > 0) {
            return self::$restartHeadroomBytes;
        }

        $envRaw = $_ENV['wls.memory_guard.fiber_restart_headroom_bytes']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.memory_guard.fiber_restart_headroom_bytes', null)
            ?? \getenv('wls.memory_guard.fiber_restart_headroom_bytes');
        if (\is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw)) {
            $parsed = (int)$envRaw;
            if ($parsed > 0) {
                return $parsed;
            }
        }

        return self::scaleBandForLimit(
            self::WORKER_RESTART_FIXED_HEADROOM_BYTES,
            self::SMALL_LIMIT_RESTART_FLOOR_BYTES,
            self::SMALL_LIMIT_RESTART_FRACTION,
            $limitBytes
        );
    }

    /**
     * True when the current remaining headroom is within the Worker-restart band
     * (FIXED default: ≤10MiB / PERCENT default: ≤10% of the Worker limit).
     */
    public static function shouldScheduleWorkerRestart(?int $limitBytes = null): bool
    {
        $limitBytes = $limitBytes !== null ? $limitBytes : self::getMemoryLimitBytes();
        $limitBytes = $limitBytes > 0 ? $limitBytes : 0;
        if ($limitBytes <= 0) {
            return false;
        }

        $realBytes = \memory_get_usage(true);
        $headroom = \max(0, $limitBytes - $realBytes);
        $restartHeadroom = self::workerRestartHeadroomBytesForLimit($limitBytes);

        return $headroom <= $restartHeadroom;
    }

    /** Optional fixed-mode drain headroom override in bytes (0 = unset → default). */
    public static function setMemoryDrainHeadroomBytes(int $bytes): void
    {
        self::$drainHeadroomBytes = $bytes > 0 ? $bytes : null;
    }

    /** Optional fixed-mode worker-restart headroom override in bytes (0 = unset → default). */
    public static function setMemoryRestartHeadroomBytes(int $bytes): void
    {
        self::$restartHeadroomBytes = $bytes > 0 ? $bytes : null;
    }

    /**
     * Scale soft headroom to Worker memory_limit so low limits stop admitting earlier.
     * Unknown / unlimited limit → {@see LOOP_HEADROOM_SHED_BYTES}.
     */
    public static function scaledAdmissionMemoryHeadroomThresholdBytes(?int $limitBytes): int
    {
        $floor = self::LOOP_HEADROOM_SHED_BYTES;
        if ($limitBytes === null || $limitBytes <= 0) {
            return $floor;
        }

        $scaled = (int) \floor($limitBytes * self::ADMISSION_MEMORY_HEADROOM_FRACTION);
        $hardFloor = self::admissionMemoryHardFloorBytes();
        // Leave at least hard-floor bytes for fail-closed detection.
        $capped = \max($floor, \min($scaled, \max($floor, $limitBytes - $hardFloor)));

        return $capped;
    }

    /** @internal exposed for contracts */
    public static function admissionMemoryHeadroomFractionForLimit(int $limitBytes): float
    {
        unset($limitBytes);

        return self::ADMISSION_MEMORY_HEADROOM_FRACTION;
    }

    /**
     * Clamp configured Fiber max_active to a budget that fits under memory_limit
     * after soft headroom. Prefer queue/503 over process-fatal OOM → Nginx 502.
     * Unlimited (`0`) is left unchanged (memory gate still delays/rejects).
     * Pass `$pinned=true` (fiber.pin_max_active) to keep the configured value.
     */
    public static function clampMaxActiveForMemoryLimit(
        int $configuredMaxActive,
        ?int $limitBytes = null,
        bool $pinned = false
    ): int {
        if ($pinned || $configuredMaxActive <= 0) {
            return $configuredMaxActive;
        }

        $limit = $limitBytes;
        if ($limit === null || $limit <= 0) {
            $limit = self::$pressureLimitBytes;
        }
        if ($limit === null || $limit <= 0) {
            return $configuredMaxActive;
        }

        $headroomNeed = self::scaledAdmissionMemoryHeadroomThresholdBytes($limit);
        if (self::$admissionMemoryHeadroomBytes !== null && self::$admissionMemoryHeadroomBytes > 0) {
            $headroomNeed = self::$admissionMemoryHeadroomBytes;
        }
        $budget = \max(0, $limit - $headroomNeed);
        $perFiber = self::admissionPerActiveFiberBudgetBytesForLimit($limit);
        $byBudget = \max(1, (int) \floor($budget / $perFiber));

        return \min($configuredMaxActive, $byBudget);
    }

    /** Per admitted short-request Fiber budget used by clamp / adaptive max_active. */
    public static function admissionPerActiveFiberBudgetBytes(): int
    {
        return self::ADMISSION_PER_ACTIVE_FIBER_BUDGET_BYTES;
    }

    /** @internal exposed for contracts */
    public static function admissionPerActiveFiberBudgetBytesForLimit(?int $limitBytes): int
    {
        unset($limitBytes);

        return self::ADMISSION_PER_ACTIVE_FIBER_BUDGET_BYTES;
    }

    /**
     * Hard fail-closed floor. Soft misses prefer delay; only below this (or after
     * full admission wait) should callers emit memory_pressure 503.
     */
    public static function admissionMemoryHardFloorBytes(): int
    {
        if (self::$admissionMemoryHardFloorBytes !== null && self::$admissionMemoryHardFloorBytes > 0) {
            return self::$admissionMemoryHardFloorBytes;
        }

        $envRaw = $_ENV['wls.fiber.admission_memory_hard_floor_bytes']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.fiber.admission_memory_hard_floor_bytes', null)
            ?? \getenv('wls.fiber.admission_memory_hard_floor_bytes');
        if (\is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw)) {
            $parsed = (int)$envRaw;
            if ($parsed > 0) {
                return $parsed;
            }
        }

        return self::ADMISSION_MEMORY_HARD_FLOOR_BYTES;
    }

    /**
     * 空壳退役线：max(floor, min(cap, limit×15%))；limit 未知 → 128MiB。
     * 1024M → ~153MiB；256M → 48MiB（保持小预算敏感度）。
     *
     * @internal 契约/诊断可调用
     */
    public static function zendShellDrainBytesForLimit(?int $limitBytes): int
    {
        // 运维可覆盖：wls.memory_guard.zend_shell_drain_bytes（字节）。
        // 1024M Worker 在真实负载下 real-used 常年 450-500MB（单次大响应把 Zend 竞技场撑大后不归还），
        // 默认 153MB 空壳线会让 Worker 每 20-30 秒退役一次 → 缓存全冷 → 冷渲染 12-45s。
        $override = self::configuredZendShellDrainBytes();
        if ($override > 0) {
            return $override;
        }
        if ($limitBytes === null || $limitBytes <= 0) {
            return self::ZEND_SHELL_DRAIN_BYTES_UNKNOWN_LIMIT;
        }

        $scaled = (int) \floor($limitBytes * self::ZEND_SHELL_DRAIN_LIMIT_FRACTION);

        return \max(
            self::ZEND_SHELL_DRAIN_BYTES_FLOOR,
            \min(self::ZEND_SHELL_DRAIN_BYTES_CAP, $scaled)
        );
    }

    /** 读取 wls.memory_guard.zend_shell_drain_bytes（0 = 未配置，走默认线）。 */
    private static function configuredZendShellDrainBytes(): int
    {
        try {
            if (!\defined('BP') || !\class_exists(\Weline\Framework\App\Env::class, false)) {
                return 0;
            }
            $config = \Weline\Framework\App\Env::get('wls.memory_guard', []);
            if (!\is_array($config)) {
                return 0;
            }
            $raw = $config['zend_shell_drain_bytes'] ?? 0;
            if (!\is_numeric($raw)) {
                return 0;
            }
            $bytes = (int) $raw;

            return $bytes > 0
                ? \max(self::ZEND_SHELL_DRAIN_BYTES_FLOOR, \min(8 * 1024 * 1024 * 1024, $bytes))
                : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * baseline 超标增量：max(32MiB, min(128MiB, limit×6.25%))；未知 → 64MiB。
     *
     * @internal 契约/诊断可调用
     */
    public static function zendRealOverBaselineDrainBytesForLimit(?int $limitBytes): int
    {
        if ($limitBytes === null || $limitBytes <= 0) {
            return self::ZEND_REAL_OVER_BASELINE_BYTES_UNKNOWN_LIMIT;
        }

        $scaled = (int) \floor($limitBytes * self::ZEND_REAL_OVER_BASELINE_LIMIT_FRACTION);

        return \max(
            self::ZEND_REAL_OVER_BASELINE_DRAIN_BYTES_FLOOR,
            \min(self::ZEND_REAL_OVER_BASELINE_DRAIN_BYTES_CAP, $scaled)
        );
    }

    /**
     * 回收后请求安全退役。
     * shell≥缩放空壳线：不过 soft 比（used↓ 后 ratio 常跌破 soft）。
     * baseline 超标路径仍要求 real/limit ≥ soft（limit≤0 时仅看 baseline）。
     */
    public static function shouldDrainForZendRatchet(
        int $realBytes,
        int $usedBytes,
        ?int $warmRealBaselineBytes,
        bool $afterForcedReclaim
    ): bool {
        if (!$afterForcedReclaim || $realBytes <= 0) {
            return false;
        }
        $limitBytes = self::getMemoryLimitBytes();
        $shell = \max(0, $realBytes - \max(0, $usedBytes));
        if ($shell >= self::zendShellDrainBytesForLimit($limitBytes > 0 ? $limitBytes : null)) {
            return true;
        }
        $baselineOver = self::zendRealOverBaselineDrainBytesForLimit($limitBytes > 0 ? $limitBytes : null);
        if ($warmRealBaselineBytes !== null
            && $warmRealBaselineBytes > 0
            && $realBytes >= ($warmRealBaselineBytes + $baselineOver)
        ) {
            if ($limitBytes <= 0) {
                return true;
            }

            return ($realBytes / $limitBytes) >= self::getRuntimeCacheThresholds()['soft'];
        }

        return false;
    }

    public static function noteWarmHeapBaseline(int $realBytes, int $usedBytes): void
    {
        $shell = \max(0, $realBytes - \max(0, $usedBytes));
        if ($shell > self::ZEND_WARM_BASELINE_MAX_SHELL_BYTES
            || $usedBytes > self::ZEND_WARM_BASELINE_MAX_USED_BYTES
            || $realBytes <= 0
        ) {
            return;
        }
        if (self::$warmRealBaselineBytes === null || $realBytes < self::$warmRealBaselineBytes) {
            self::$warmRealBaselineBytes = $realBytes;
        }
        // D-FW-27b 阶段二件套一：used 基线同点捕获（原先 MAX_USED 门槛存在但基线不落，
        // 斜率归因无法分解「漏的是 live zval 还是 allocator 碎片」）。
        if (self::$warmUsedBaselineBytes === null || $usedBytes < self::$warmUsedBaselineBytes) {
            self::$warmUsedBaselineBytes = $usedBytes;
        }
    }

    public static function warmRealBaselineBytes(): ?int
    {
        return self::$warmRealBaselineBytes;
    }

    /** @internal D-FW-27b 阶段二：双证归因面（容量标量/退役剖面用）。 */
    public static function warmUsedBaselineBytes(): ?int
    {
        return self::$warmUsedBaselineBytes;
    }

    // ==================== D-FW-27b 阶段二：斜率估计器 ====================

    /**
     * 喂入一个斜率样本（worker 主循环 5s 内存检查点调用）。
     * 环形窗：只保留 slope_window_sec 内样本，缓冲本体有界（窗/5s+余量）。
     */
    public static function noteMemorySlopeSample(int $realBytes, int $usedBytes, ?float $now = null): void
    {
        $now = $now ?? \microtime(true);
        self::$memorySlopeSamples[] = ['t' => $now, 'real' => \max(0, $realBytes), 'used' => \max(0, $usedBytes)];
        $cutoff = $now - self::adaptiveSlopeWindowSeconds() - 30.0;
        while (self::$memorySlopeSamples !== [] && self::$memorySlopeSamples[0]['t'] < $cutoff) {
            \array_shift(self::$memorySlopeSamples);
        }
        // 硬上限防御：采样间隔异常小也不失控（窗 900s/最小间隔假设 1s + 余量）。
        while (\count(self::$memorySlopeSamples) > 1024) {
            \array_shift(self::$memorySlopeSamples);
        }
    }

    /**
     * 斜率估计（bytes/sec，只取正方向）。
     *
     * 算法：`est = (real_now − min(real 近窗)) / elapsed`。
     * min-基线保守方向（裁决特别批准）：compact 回落只把基线 min 拉近当下使斜率
     * 估低——回落方向由 compact 负责，自适应系统不因虚高振荡。冷启动窗覆盖不足
     * {@see ADAPTIVE_SLOPE_MIN_COVERAGE_SECONDS} 时恒 0（退回静态带）。
     *
     * @return array{slope_real:float,slope_shell:float,slope_used:float,coverage_seconds:float,samples:int}
     */
    public static function memorySlopeEstimate(?float $now = null): array
    {
        $now = $now ?? \microtime(true);
        $empty = ['slope_real' => 0.0, 'slope_shell' => 0.0, 'slope_used' => 0.0, 'coverage_seconds' => 0.0, 'samples' => 0];
        if (self::$memorySlopeSamples === []) {
            return $empty;
        }
        $window = self::adaptiveSlopeWindowSeconds();
        $cutoff = $now - $window;
        $minReal = null;
        $minShell = null;
        $firstT = null;
        $last = null;
        $count = 0;
        foreach (self::$memorySlopeSamples as $sample) {
            if ($sample['t'] < $cutoff) {
                continue;
            }
            $count++;
            if ($firstT === null) {
                $firstT = $sample['t'];
            }
            $last = $sample;
            $shell = \max(0, $sample['real'] - $sample['used']);
            $minReal = $minReal === null ? $sample['real'] : \min($minReal, $sample['real']);
            $minShell = $minShell === null ? $shell : \min($minShell, $shell);
        }
        if ($last === null || $firstT === null) {
            return $empty;
        }
        $elapsed = \max(0.0, $last['t'] - $firstT);
        if ($elapsed < self::ADAPTIVE_SLOPE_MIN_COVERAGE_SECONDS) {
            return ['slope_real' => 0.0, 'slope_shell' => 0.0, 'slope_used' => 0.0, 'coverage_seconds' => $elapsed, 'samples' => $count];
        }
        $lastShell = \max(0, $last['real'] - $last['used']);
        $slopeReal = \max(0.0, ($last['real'] - (int)$minReal) / $elapsed);
        $slopeShell = \max(0.0, ($lastShell - (int)$minShell) / $elapsed);

        return [
            'slope_real' => $slopeReal,
            'slope_shell' => $slopeShell,
            // 分解见证：used 斜率 = real − shell（两个 min 基线时点未必同刻，
            // 允许估为负——归因面只关心量级，保守方向 clamp 到 0）。
            'slope_used' => \max(0.0, $slopeReal - $slopeShell),
            'coverage_seconds' => $elapsed,
            'samples' => $count,
        ];
    }

    /** 斜率估计窗（env `wls.memory_guard` 数组键 `slope_window_sec`，热生效）。 */
    public static function adaptiveSlopeWindowSeconds(): float
    {
        $raw = self::memoryGuardConfigValue('slope_window_sec');
        if (\is_numeric($raw)) {
            return \max(
                self::ADAPTIVE_SLOPE_WINDOW_SECONDS_MIN,
                \min(self::ADAPTIVE_SLOPE_WINDOW_SECONDS_MAX, (float)$raw)
            );
        }

        return self::ADAPTIVE_SLOPE_WINDOW_SECONDS_DEFAULT;
    }

    /**
     * drain 倒排提前量 X（env `wls.memory_guard` 数组键 `drain_adaptive_lead_sec`，热生效）。
     * **0 = 回退总阀：自适应整体关闭退回静态带**；未配置 = 默认 600s（裁决确认）。
     */
    public static function adaptiveDrainLeadSeconds(): float
    {
        $raw = self::memoryGuardConfigValue('drain_adaptive_lead_sec');
        if (\is_numeric($raw)) {
            $lead = (float)$raw;
            if ($lead <= 0.0) {
                return 0.0;
            }

            return \max(
                self::ADAPTIVE_DRAIN_LEAD_SECONDS_MIN,
                \min(self::ADAPTIVE_DRAIN_LEAD_SECONDS_MAX, $lead)
            );
        }

        return self::ADAPTIVE_DRAIN_LEAD_SECONDS_DEFAULT;
    }

    /** 读取 env `wls.memory_guard` 数组键（与 worker.php memoryGuardConfig 同源，热生效）。 */
    private static function memoryGuardConfigValue(string $key): mixed
    {
        try {
            if (!\defined('BP') || !\class_exists(\Weline\Framework\App\Env::class, false)) {
                return null;
            }
            $config = \Weline\Framework\App\Env::get('wls.memory_guard', []);
            if (!\is_array($config)) {
                return null;
            }

            return $config[$key] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    // ==================== D-FW-27b 阶段二：自适应余量带 ====================

    /**
     * drain 带（剩余余量字节数）：`max(静态带, slope×X)`，floor=静态带，cap=limit×35%。
     *
     * 优先级链（裁决约束入接线契约）：**显式 env/setter 覆盖 > 自适应 > 静态 floor**——
     * 显式覆盖是运维的紧急手，压一切自动行为；X=0（回退总阀）时自适应项恒 0。
     *
     * @param float|null $slopeBytesPerSec null = 内部调 memorySlopeEstimate 现算
     */
    public static function adaptiveDrainHeadroomBytesForLimit(?int $limitBytes = null, ?float $slopeBytesPerSec = null): int
    {
        $limitBytes = $limitBytes !== null && $limitBytes > 0 ? $limitBytes : self::getMemoryLimitBytes();
        $staticBand = self::memoryDrainHeadroomBytesForLimit($limitBytes > 0 ? $limitBytes : null);
        if (self::hasExplicitDrainHeadroomOverride()) {
            return $staticBand;
        }
        if ($limitBytes <= 0) {
            return $staticBand;
        }
        $lead = self::adaptiveDrainLeadSeconds();
        if ($lead <= 0.0) {
            return $staticBand;
        }
        $slope = $slopeBytesPerSec ?? self::memorySlopeEstimate()['slope_real'];
        $adaptiveBand = (int)\ceil(\max(0.0, $slope) * $lead);
        $cap = (int)\floor($limitBytes * self::ADAPTIVE_DRAIN_CAP_LIMIT_FRACTION);

        return \max($staticBand, \min($cap, \max($staticBand, $adaptiveBand)));
    }

    /**
     * restart 带：X×0.25 派生（OOM 贴身兜底与 drain 保持量级差），floor=静态带，cap=limit×10%。
     * 与 drain 同样式优先级链：显式覆盖 > 自适应 > 静态 floor。
     */
    public static function adaptiveRestartHeadroomBytesForLimit(?int $limitBytes = null, ?float $slopeBytesPerSec = null): int
    {
        $limitBytes = $limitBytes !== null && $limitBytes > 0 ? $limitBytes : self::getMemoryLimitBytes();
        $staticBand = self::workerRestartHeadroomBytesForLimit($limitBytes > 0 ? $limitBytes : null);
        if (self::hasExplicitRestartHeadroomOverride()) {
            return $staticBand;
        }
        if ($limitBytes <= 0) {
            return $staticBand;
        }
        $lead = self::adaptiveDrainLeadSeconds();
        if ($lead <= 0.0) {
            return $staticBand;
        }
        $slope = $slopeBytesPerSec ?? self::memorySlopeEstimate()['slope_real'];
        $adaptiveBand = (int)\ceil(\max(0.0, $slope) * $lead * self::ADAPTIVE_RESTART_LEAD_FRACTION);
        $cap = (int)\floor($limitBytes * self::ADAPTIVE_RESTART_CAP_LIMIT_FRACTION);

        return \max($staticBand, \min($cap, \max($staticBand, $adaptiveBand)));
    }

    /**
     * admission 阈（不变式：admission ≥ drain + 20MiB）。
     *
     * drain 触发前准入已关——「drain 期禁新 admit」由余量关系自然达成，
     * 不靠监听开关时机（裁决：无状态时序竞态，优于开关方案）。
     * 注意：该不变式**压显式 admission env 覆盖**——覆盖可以放松准入，
     * 但绝不可把它压到 drain 带+余量之下（否则翻牌窗新请求贡献源复活）。
     */
    public static function adaptiveAdmissionHeadroomBytesForLimit(?int $limitBytes = null, ?float $slopeBytesPerSec = null): int
    {
        $limitBytes = $limitBytes !== null && $limitBytes > 0 ? $limitBytes : self::getMemoryLimitBytes();
        $staticAdmission = self::admissionMemoryHeadroomThresholdBytes();
        $drainBand = self::adaptiveDrainHeadroomBytesForLimit($limitBytes, $slopeBytesPerSec);
        if ($limitBytes <= 0 || $limitBytes >= self::SMALL_LIMIT_SCALE_CEILING_BYTES) {
            return \max($staticAdmission, $drainBand + self::ADAPTIVE_ADMISSION_MARGIN_BYTES);
        }
        $margin = self::scaleBandForLimit(
            self::ADAPTIVE_ADMISSION_MARGIN_BYTES,
            self::SMALL_LIMIT_ADMISSION_MARGIN_FLOOR_BYTES,
            self::SMALL_LIMIT_ADMISSION_MARGIN_FRACTION,
            $limitBytes
        );

        return \max($staticAdmission, $drainBand + $margin);
    }

    /** 显式 drain 覆盖存在？（setter 或 env——优先级链中压自适应） */
    private static function hasExplicitDrainHeadroomOverride(): bool
    {
        if (self::$drainHeadroomBytes !== null && self::$drainHeadroomBytes > 0) {
            return true;
        }
        $envRaw = $_ENV['wls.memory_guard.fiber_drain_headroom_bytes']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.memory_guard.fiber_drain_headroom_bytes', null)
            ?? \getenv('wls.memory_guard.fiber_drain_headroom_bytes');

        return \is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw) && (int)$envRaw > 0;
    }

    /** 显式 restart 覆盖存在？（setter 或 env） */
    private static function hasExplicitRestartHeadroomOverride(): bool
    {
        if (self::$restartHeadroomBytes !== null && self::$restartHeadroomBytes > 0) {
            return true;
        }
        $envRaw = $_ENV['wls.memory_guard.fiber_restart_headroom_bytes']
            ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('wls.memory_guard.fiber_restart_headroom_bytes', null)
            ?? \getenv('wls.memory_guard.fiber_restart_headroom_bytes');

        return \is_string($envRaw) && $envRaw !== '' && \ctype_digit($envRaw) && (int)$envRaw > 0;
    }

    // ==================== D-FW-27b 阶段二：翻牌期 output capture 保护 ====================

    /**
     * 退役意向终生置位：任一内存类退役通道发出意向即调用。
     * 从此 admission 恒拒新 fiber（队列等待语义非 503）——「drain 期禁新 admit」兜底保险。
     */
    public static function noteRetirementIntent(): void
    {
        self::$retirementIntentNoted = true;
    }

    public static function retirementIntentNoted(): bool
    {
        return self::$retirementIntentNoted;
    }

    /** 进入真实排水阶段（关闭监听/排空在途退出）时置位，准入层据此停止接收新 Fiber。 */
    public static function noteRetirementDrainEnforced(): void
    {
        self::$retirementIntentNoted = true;
        self::$retirementDrainEnforced = true;
    }

    public static function retirementDrainEnforced(): bool
    {
        return self::$retirementDrainEnforced;
    }

    /**
     * @internal 测试专用：复位终生标志与斜率样本（worker 进程内真实路径从不复位）。
     */
    public static function resetRetirementIntentForTests(): void
    {
        self::$retirementIntentNoted = false;
        self::$retirementDrainEnforced = false;
        self::$memorySlopeSamples = [];
        self::$lastAdmissionMemoryRejectAt = 0.0;
    }

    public static function compactAfterRequestFiberReleased(int $releasedResponseBytes = 0): ?array
    {
        if (!WlsConcurrency::canCompactProcessCaches()) {
            // BUG-291：fiber 活跃不再整体放弃——预热并发期 fiber 池几乎恒非空，
            // 旧逻辑下「压力最大时 compaction 全员封死」，词典袋/热缓存/allocator
            // 外壳全部无人回收。对象态缓存（模板/AST/模块 resetter）仍然 fiber-gated
            // 不动；纯值缓存（locale 词袋/热缓存/内存店）+ allocator 整理对运行中
            // fiber 无害——fiber 持有的 zval 引用计数保护其副本，被逐条目只是 miss 重建。
            return self::compactFiberSafeSubset();
        }

        $real = \memory_get_usage(true);
        $largeResponse = $releasedResponseBytes >= self::LARGE_RESPONSE_BYTES;
        $limitBytes = self::getMemoryLimitBytes();
        if ($limitBytes > 0) {
            $pressure = $real / $limitBytes;
            $thresholds = self::getRuntimeCacheThresholds();
            $forceAggressive = $pressure >= $thresholds['hard'];
            $forceSoft = $pressure >= $thresholds['soft'];
        } else {
            $forceAggressive = $largeResponse || $real >= self::LARGE_HEAP_FORCE_AGGRESSIVE_BYTES;
            $forceSoft = $forceAggressive || $real >= self::SOFT_HEAP_FORCE_BYTES;
        }
        // 大响应或绝对量仍整理 allocator；有限预算下只按真实压力清进程缓存。
        if ($forceSoft || $largeResponse || $real >= self::SOFT_HEAP_FORCE_BYTES) {
            return self::compactMemory($forceSoft, $forceAggressive, true);
        }

        return self::compactIfPressure();
    }

    /**
     * BUG-291：fiber 活跃期的 fiber-safe 回收子集。
     *
     * 只动三类语义上「miss 重建」的纯值缓存与 allocator：
     *  1) 词典冷 locale 桶（pin 保护活跃渲染 locale，见 Parser::pinRequestRegion）；
     *  2) 店面作用域热缓存（纯值 memoize）；
     *  3) OM 内存店/元数据（loop shed 同款 fiber-safe 路径）+ GC/allocator trim。
     * 明确不动：模板进程缓存、AST 节点池、模块 resetter——对象态缓存在 fiber
     * 中途被清可能污染在途渲染语义，保持 fiber-gated。
     *
     * 触发门槛对齐 loop shed 的 soft 哲学：无压力不添乱。
     *
     * @return array{fiber_safe_partial:bool,pressure:float,locales_evicted:list<string>,hotcache_trimmed_bytes:int,allocator_trimmed_bytes:int,om_store_clears:int}
     */
    private static function compactFiberSafeSubset(): array
    {
        $pressure = self::getMemoryPressure();
        $thresholds = self::getRuntimeCacheThresholds();
        $limitBytes = self::getMemoryLimitBytes();
        $realBefore = \memory_get_usage(true);
        $absoluteHeadroom = $limitBytes > 0 ? \max(0, $limitBytes - $realBefore) : \PHP_INT_MAX;
        $lowHeadroom = $absoluteHeadroom < self::LOOP_HEADROOM_SHED_BYTES;
        $result = [
            'fiber_safe_partial' => true,
            'pressure' => $pressure,
            'locales_evicted' => [],
            'hotcache_trimmed_bytes' => 0,
            'allocator_trimmed_bytes' => 0,
            'om_store_clears' => 0,
        ];
        if ($pressure < $thresholds['soft'] && !$lowHeadroom) {
            return $result;
        }

        $aggressive = $pressure >= $thresholds['hard']
            || ($lowHeadroom && $absoluteHeadroom < (56 * 1024 * 1024));

        if (\class_exists(\Weline\Framework\Phrase\DictionaryCacheNamespace::class, false)
            || \class_exists(\Weline\Framework\Phrase\DictionaryCacheNamespace::class)
        ) {
            $shed = \Weline\Framework\Phrase\DictionaryCacheNamespace::shedColdLocalesForHeadroom(
                $aggressive ? \PHP_INT_MAX : 0
            );
            $result['locales_evicted'] = $shed['evicted'];
        }

        if (\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class, false)
            || \class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)
        ) {
            $budget = $aggressive ? (512 * 1024) : (1536 * 1024);
            $result['hotcache_trimmed_bytes'] = (int)\Weline\Framework\Cache\Service\StorefrontScopeHotCache::trimProcessCacheToBudget($budget);
        }

        if (\class_exists(ObjectManager::class, false) || \class_exists(ObjectManager::class)) {
            try {
                $om = ObjectManager::relieveMemoryPressure($aggressive);
                $result['om_store_clears'] = (int)(($om['memory_store_clears'] ?? 0) + ($om['memory_store_evictions'] ?? 0));
            } catch (\Throwable) {
            }
        }

        // allocator 外壳整理：cycle collect + freelist trim 对 fiber 天然无害
        // （fiber 持有的对象引用计数非零，GC 不会回收可达对象）。
        $trimDue = self::allocatorTrimDue($realBefore, self::allocatorHeadroomEmergency());
        if ($trimDue) {
            \gc_collect_cycles();
            if (\function_exists('gc_mem_caches')) {
                $result['allocator_trimmed_bytes'] = \max(0, (int)\gc_mem_caches());
            }
        }

        if (($result['locales_evicted'] !== [] || $result['hotcache_trimmed_bytes'] > 0 || $result['om_store_clears'] > 0)
            && \class_exists(\Weline\Framework\Runtime\MemDiag::class, false)
        ) {
            \Weline\Framework\Runtime\MemDiag::event('worker_fiber_safe_compact', $result + [
                'used_after' => \memory_get_usage(false),
                'real_after' => \memory_get_usage(true),
                'peers' => WlsConcurrency::getOtherSuspendedRequestFiberCount(),
            ]);
        }

        return $result;
    }

    public static function requestDrainAfterResponse(string $reason): void
    {
        $reason = \trim($reason);
        self::$drainAfterResponseReason = $reason !== '' ? $reason : 'memory_pressure';
        self::$drainRequestCount++;
    }

    /**
     * Scalar diagnostics for ControlMessage::statusReport context.
     *
     * @return array{
     *   compact_soft_count:int,
     *   compact_hard_count:int,
     *   drain_request_count:int,
     *   last_pressure:float,
     *   admission_memory_rejects:int,
     *   admission_headroom_threshold_bytes:int,
     *   admission_active_fibers:int,
     *   absolute_headroom_bytes:int,
     *   fiber_max_active_effective:int,
     *   fiber_max_active_ceiling:int,
     *   fiber_admission_waiters:int,
     *   fiber_admission_active:int,
     *   fiber_admission_saturated:int
     * }
     */
    public static function capacityStatusScalars(): array
    {
        try {
            self::$lastPressure = self::getMemoryPressure();
            self::absoluteHeadroomBytes();
        } catch (\Throwable) {
        }

        $adaptive = [];
        try {
            if (\class_exists(AdaptiveFiberMaxActive::class, false)
                || \class_exists(AdaptiveFiberMaxActive::class)
            ) {
                $adaptive = AdaptiveFiberMaxActive::capacityScalars();
            }
        } catch (\Throwable) {
            $adaptive = [];
        }

        // D-FW-27b 阶段二：斜率三元组+基线二元组+自适应带值上健康面——
        // master 健康面/`/_wls/health?detail=1` 直接可读，无需挖日志。
        $slopeNow = self::memorySlopeEstimate();

        return [
            'compact_soft_count' => self::$compactSoftCount,
            'compact_hard_count' => self::$compactHardCount,
            'drain_request_count' => self::$drainRequestCount,
            'last_pressure' => self::$lastPressure,
            'admission_memory_rejects' => self::$admissionMemoryRejects,
            'absolute_headroom_bytes' => self::$lastAbsoluteHeadroomBytes,
            'slope_real_bytes_per_sec' => \round($slopeNow['slope_real'], 2),
            'slope_shell_bytes_per_sec' => \round($slopeNow['slope_shell'], 2),
            'slope_used_bytes_per_sec' => \round($slopeNow['slope_used'], 2),
            'slope_coverage_seconds' => \round($slopeNow['coverage_seconds'], 1),
            'warm_real_baseline_bytes' => self::$warmRealBaselineBytes ?? 0,
            'warm_used_baseline_bytes' => self::$warmUsedBaselineBytes ?? 0,
            'retirement_intent_noted' => self::$retirementIntentNoted ? 1 : 0,
            'adaptive_drain_headroom_bytes' => self::adaptiveDrainHeadroomBytesForLimit(null, $slopeNow['slope_real']),
            'adaptive_restart_headroom_bytes' => self::adaptiveRestartHeadroomBytesForLimit(null, $slopeNow['slope_real']),
        ] + self::admissionStatusScalars() + $adaptive;
    }

    /**
     * Admission observability: what the next `memory_pressure` reject is measured
     * against. `active_fibers` is -1 until a gate evaluation supplied a count
     * (legacy fixed-fraction path). Also exposed on `/_wls/health?detail=1`.
     *
     * @return array{admission_headroom_threshold_bytes:int,admission_active_fibers:int,admission_memory_rejects:int,admission_headroom_mode:string,admission_drain_headroom_bytes:int,admission_restart_headroom_bytes:int}
     */
    public static function admissionStatusScalars(): array
    {
        return [
            'admission_headroom_threshold_bytes' => self::$lastAdmissionHeadroomThresholdBytes > 0
                ? self::$lastAdmissionHeadroomThresholdBytes
                : self::admissionMemoryHeadroomThresholdBytes(),
            'admission_active_fibers' => self::$lastAdmissionActiveFibers ?? -1,
            'admission_memory_rejects' => self::$admissionMemoryRejects,
            'admission_headroom_mode' => self::fiberHeadroomMode(),
            'admission_drain_headroom_bytes' => self::memoryDrainHeadroomBytesForLimit(),
            'admission_restart_headroom_bytes' => self::workerRestartHeadroomBytesForLimit(),
        ];
    }

    /**
     * D-FW-27b 阶段二内存类退役族判定：zend_mm_ratchet / memory_pressure_* /
     * fiber_output_buffer_overflow——与 TYPE_DRAIN 前缀分类（worker.php）同源同表。
     * 前缀语义：intent reason 携带 `:worker=N,used=…` 后缀（如 `zend_mm_ratchet:worker=3`），
     * 精确匹配会把 DRAIN 分类漏进立即排水分支；drainTimeout 场景的单 token 原因是前缀自身的子集，兼容。
     */
    public static function isMemoryClassRetirementReason(string $reason): bool
    {
        return \str_starts_with($reason, 'zend_mm_ratchet')
            || \str_starts_with($reason, 'fiber_output_buffer_overflow')
            || \str_starts_with($reason, 'memory_pressure_');
    }

    public static function drainTimeoutSecondsForReason(string $reason, int $currentTimeout): int
    {
        // D-FW-27b 阶段二：内存族排水窗统一 max(120)——与在途归零上限对齐，
        // 不再出现「等了 120s 在途然后只给 10s 排水」的剪刀差。
        // fiber_output_buffer_overflow 已转 planned 族（废立即自排水屠戮窗）。
        if (self::isMemoryClassRetirementReason($reason)) {
            return \max($currentTimeout, 120);
        }

        return \min($currentTimeout, 10);
    }

    public static function shouldRestartDrainAfterResponse(string $reason, bool $alreadyDraining): bool
    {
        // A large response can request the same allocator retirement again
        // while older HTTP/2 streams drain. Do not restart its hard deadline.
        // D-FW-27b 阶段二：去重判定扩为内存类退役族——fiber_output_buffer_overflow 转
        // planned 族后，排水中重复 overflow 不得重置排水时钟（与 ratchet 同一道理：
        // worker 已判死，时钟重置纯亏损）。
        return !$alreadyDraining || !self::isMemoryClassRetirementReason($reason);
    }

    public static function noteIncompleteRequestFiberCancel(): int
    {
        self::$incompleteRequestFiberCancelStreak++;

        return self::$incompleteRequestFiberCancelStreak;
    }

    public static function clearIncompleteRequestFiberCancelStreak(): void
    {
        self::$incompleteRequestFiberCancelStreak = 0;
    }

    public static function incompleteRequestFiberCancelStreak(): int
    {
        return self::$incompleteRequestFiberCancelStreak;
    }

    public static function consumeDrainAfterResponseReason(): ?string
    {
        $reason = self::$drainAfterResponseReason;
        self::$drainAfterResponseReason = null;

        return $reason;
    }

    public static function hasDrainAfterResponseRequest(): bool
    {
        return self::$drainAfterResponseReason !== null;
    }

    public static function sseWriteBufferWouldExceed(int $currentBufferedBytes, int $appendBytes): bool
    {
        if ($appendBytes <= 0) {
            return false;
        }

        return ($currentBufferedBytes + $appendBytes) > self::SSE_MAX_PENDING_WRITE_BYTES;
    }

    /**
     * @return array{
     *     cycles:int,
     *     trimmed_bytes:int,
     *     runtime_cache_compactions:array{
     *         memory_store_clears:int,
     *         metadata_entries_cleared:int,
     *         cleared_process_caches:int
     *     },
     *     cycle_collection_skipped:bool,
     *     drain_requested:bool
     * }
     */
    /**
     * @param bool $forceSoftReclaim 显式请求 soft 进程缓存回收，保留原调用语义。
     * @param bool $forceAggressive 显式请求 aggressive 进程缓存回收。
     */
    public static function compact(bool $forceSoftReclaim = false, bool $forceAggressive = false): array
    {
        return self::compactMemory($forceSoftReclaim, $forceAggressive);
    }

    private static function allocatorTrimDue(int $realBefore, bool $emergency = false): bool
    {
        if ($emergency) {
            self::$lastAllocatorTrimAt = \microtime(true);
            self::$lastAllocatorTrimReal = $realBefore;

            return true;
        }
        $now = \microtime(true);
        $cooldownElapsed = self::$lastAllocatorTrimAt <= 0.0
            || ($now - self::$lastAllocatorTrimAt) >= self::ALLOCATOR_TRIM_COOLDOWN_SECONDS;
        $shellGrew = ($realBefore - self::$lastAllocatorTrimReal) >= self::ALLOCATOR_TRIM_MIN_GROWTH_BYTES;
        if (!$cooldownElapsed && !$shellGrew) {
            return false;
        }
        self::$lastAllocatorTrimAt = $now;
        self::$lastAllocatorTrimReal = $realBefore;

        return true;
    }

    private static function allocatorHeadroomEmergency(): bool
    {
        $limit = self::getMemoryLimitBytes();
        if ($limit <= 0) {
            return false;
        }

        return \max(0, $limit - \memory_get_usage(true)) < self::ALLOCATOR_TRIM_EMERGENCY_HEADROOM_BYTES;
    }

    private static function compactMemory(
        bool $forceSoftReclaim,
        bool $forceAggressive,
        bool $forceAllocatorTrim = false,
    ): array
    {
        $runtimeCacheCompactions = [
            'memory_store_clears' => 0,
            'metadata_entries_cleared' => 0,
            'cleared_process_caches' => 0,
        ];

        $pressure = self::getMemoryPressure();
        self::$lastPressure = $pressure;
        $thresholds = self::getRuntimeCacheThresholds();
        // hard 压力先清可重建缓存；退役还须满足回收后的 ratchet 与预算判据。
        $criticalHard = $pressure >= $thresholds['hard'];
        $aggressive = $forceAggressive || $criticalHard;

        if ($forceSoftReclaim || $forceAggressive || $pressure >= $thresholds['soft']) {
            $runtimeCacheCompactions = self::compactRuntimeCaches($aggressive);
            if ($aggressive || $criticalHard) {
                self::$compactHardCount++;
            } else {
                self::$compactSoftCount++;
            }
        }

        $forcedReclaim = $forceSoftReclaim || $forceAggressive || $forceAllocatorTrim;
        $cycles = 0;
        $trimmedBytes = 0;
        $realBefore = \memory_get_usage(true);
        $trimDue = self::allocatorTrimDue($realBefore, self::allocatorHeadroomEmergency());
        // Skip cycle collect only under true hard *ratio* pressure (STW risk).
        // Forced aggressive after large responses still runs GC — keep-warm needs it.
        if (!$criticalHard && $trimDue) {
            $cycles = \gc_collect_cycles();
        }
        if ($trimDue && \function_exists('gc_mem_caches')) {
            $trimmedBytes = \max(0, (int) \gc_mem_caches());
            if ($forcedReclaim && self::allocatorHeadroomEmergency()) {
                $trimmedBytes += \max(0, (int) \gc_mem_caches());
            }
        }

        $realAfter = \memory_get_usage(true);
        $usedAfter = \memory_get_usage(false);
        $shellAfter = \max(0, $realAfter - $usedAfter);
        if ($forcedReclaim) {
            self::noteWarmHeapBaseline($realAfter, $usedAfter);
            if (self::shouldDrainForZendRatchet(
                $realAfter,
                $usedAfter,
                self::$warmRealBaselineBytes,
                true
            )) {
                // D-FW-27b-1：退役决策落定前的填充度剖面诊断——compact 后 shell
                // 仍超线的样本是棘轮机理的直接证据，携带 real/used/shell/trimmed
                // 四元组供 shell 形成源归因（生产 2026-12-06 剖面 avg shell 373MB）。
                // D-FW-27b 阶段二：增列斜率三元组（MiB/min）+ used 基线——每次
                // ratchet 退役自带归因分解（漏的是 live zval 还是 allocator 碎片）。
                $slopeNow = self::memorySlopeEstimate();
                $drainLine = '[D-FW-27b] zend shell 退役剖面'
                    . ' real=' . \round($realAfter / 1048576, 1) . 'MB'
                    . ' used=' . \round($usedAfter / 1048576, 1) . 'MB'
                    . ' shell=' . \round($shellAfter / 1048576, 1) . 'MB'
                    . ' trimmed=' . \round($trimmedBytes / 1048576, 1) . 'MB'
                    . ' pressure=' . \round($pressure, 3)
                    . ' slope_real=' . \round($slopeNow['slope_real'] * 60 / 1048576, 2) . 'MiB/min'
                    . ' slope_shell=' . \round($slopeNow['slope_shell'] * 60 / 1048576, 2) . 'MiB/min'
                    . ' slope_used=' . \round($slopeNow['slope_used'] * 60 / 1048576, 2) . 'MiB/min'
                    . ' warm_real_baseline=' . (self::$warmRealBaselineBytes !== null ? \round(self::$warmRealBaselineBytes / 1048576, 1) . 'MB' : 'n/a')
                    . ' warm_used_baseline=' . (self::$warmUsedBaselineBytes !== null ? \round(self::$warmUsedBaselineBytes / 1048576, 1) . 'MB' : 'n/a');
                \error_log($drainLine);
                WlsLogger::warning_($drainLine);
                self::requestDrainAfterResponse('zend_mm_ratchet');
            }
        }

        if (\class_exists(\Weline\Framework\Runtime\MemDiag::class, false)
            && \Weline\Framework\Runtime\MemDiag::isArmed()
        ) {
            \Weline\Framework\Runtime\MemDiag::event('worker_memory_compact', [
                'pressure' => $pressure,
                'soft' => $thresholds['soft'],
                'hard' => $thresholds['hard'],
                'aggressive' => $aggressive,
                'force_soft' => $forceSoftReclaim,
                'force_aggressive' => $forceAggressive,
                'force_allocator_trim' => $forceAllocatorTrim,
                'critical_hard' => $criticalHard,
                'cycles' => $cycles,
                'trimmed_bytes' => $trimmedBytes,
                'runtime_cache_compactions' => $runtimeCacheCompactions,
                'real_after' => $realAfter,
                'used_after' => $usedAfter,
                'shell_after' => $shellAfter,
                'warm_real_baseline' => self::$warmRealBaselineBytes,
                'drain_requested' => self::hasDrainAfterResponseRequest(),
                'drain_reason' => self::$drainAfterResponseReason,
            ]);
        }

        return [
            'cycles' => $cycles,
            'trimmed_bytes' => $trimmedBytes,
            'runtime_cache_compactions' => $runtimeCacheCompactions,
            'cycle_collection_skipped' => $criticalHard,
            'drain_requested' => self::hasDrainAfterResponseRequest(),
        ];
    }

    public static function compactIfPressure(float $threshold = self::RUNTIME_CACHE_PRESSURE_THRESHOLD): ?array
    {
        $threshold = self::normalizeThreshold($threshold, self::RUNTIME_CACHE_PRESSURE_THRESHOLD);
        if (self::getMemoryPressure() < $threshold) {
            return null;
        }

        return self::compact();
    }

    /**
     * 清理长生命周期 Worker 中可安全重建的热点缓存。
     * 只编排：OM → ProcessMemoryReclaimFacade → ModuleProcessCacheResetterRegistry。
     *
     * @return array{memory_store_clears:int, metadata_entries_cleared:int, cleared_process_caches:int}
     */
    public static function compactRuntimeCaches(bool $aggressive = false): array
    {
        $compactions = [
            'memory_store_clears' => 0,
            'metadata_entries_cleared' => 0,
            'cleared_process_caches' => 0,
        ];

        if (!WlsConcurrency::canCompactProcessCaches()) {
            return $compactions;
        }

        if (\class_exists(\Weline\Framework\Manager\ObjectManager::class, false)) {
            $objectManagerCompaction = \Weline\Framework\Manager\ObjectManager::relieveMemoryPressure($aggressive);
            $compactions['memory_store_clears'] = (int) ($objectManagerCompaction['memory_store_clears'] ?? 0);
            $compactions['metadata_entries_cleared'] = (int) ($objectManagerCompaction['metadata_entries_cleared'] ?? 0);
        }

        $registry = ProcessMemoryReclaimFacade::registry();
        if ($aggressive) {
            $evict = $registry->evictBytes(ProcessMemoryReclaimFacade::HARD_EVICT_BYTES, true);
            // Ensure FPC last-resort even when estimate was zero (critical parity).
            $fpc = $registry->evictBytes(1, true);
            $compactions['cleared_process_caches'] += \count($evict['details'] ?? []) + \count($fpc['details'] ?? []);
            $compactions['phrase_freed_bytes'] = self::phraseFreedFromDetails(
                \array_merge($evict['details'] ?? [], $fpc['details'] ?? [])
            );
            if (((int)($fpc['freed_bytes'] ?? 0)) > 0 || ((int)($evict['freed_bytes'] ?? 0)) > 0) {
                $compactions['fpc_process_cache_cleared'] = 1;
            }
        } else {
            // Request soft: compactAll (Phrase half-locale / NodePool trim) — not evictBytes(8MiB).
            $compact = $registry->compactAll();
            $compactions['cleared_process_caches'] += \count($compact['details'] ?? []);
            $compactions['phrase_freed_bytes'] = self::phraseFreedFromDetails($compact['details'] ?? []);
        }

        try {
            $context = $aggressive
                ? new ProcessCacheResetContext(
                    ProcessCacheResetContext::REASON_MEMORY_PRESSURE,
                    true,
                    ProcessCacheResetContext::SURFACE_ALL,
                    ProcessCacheResetContext::TIER_HARD,
                )
                : new ProcessCacheResetContext(
                    ProcessCacheResetContext::REASON_MEMORY_PRESSURE,
                    false,
                    ProcessCacheResetContext::SURFACE_CONTENT,
                    ProcessCacheResetContext::TIER_SOFT,
                );
            $compactions['cleared_process_caches'] += ObjectManager::getInstance(
                ModuleProcessCacheResetterRegistry::class,
            )->reset($context);
        } catch (\Throwable) {
            // Incomplete bootstrap (no BP / cache adapters) must not abort reclaim.
        }

        return $compactions;
    }

    /**
     * Absolute used threshold for loop reclaim, scaled to the Worker budget.
     * A fixed 96MiB floor was calibrated for small Workers; on a 1G Worker it
     * fired at ~10% usage and repeatedly cleared caches that immediately rebuilt.
     */
    public static function loopUsedSoftReclaimBytesForLimit(int $limitBytes): int
    {
        if ($limitBytes <= 0) {
            return self::LOOP_USED_SOFT_RECLAIM_BYTES;
        }
        $scaled = (int)\floor($limitBytes * self::LOOP_USED_SOFT_RECLAIM_LIMIT_FRACTION);

        return \max(
            self::LOOP_USED_SOFT_RECLAIM_BYTES,
            \min(self::LOOP_USED_SOFT_RECLAIM_CAP_BYTES, $scaled)
        );
    }

    /**
     * Zend shell threshold for allocator trim, scaled to the Worker budget.
     */
    public static function loopShellTrimBytesForLimit(int $limitBytes): int
    {
        if ($limitBytes <= 0) {
            return self::LOOP_SHELL_TRIM_BYTES;
        }
        $scaled = (int)\floor($limitBytes * self::LOOP_SHELL_TRIM_LIMIT_FRACTION);

        return \max(
            self::LOOP_SHELL_TRIM_BYTES,
            \min(self::LOOP_SHELL_TRIM_CAP_BYTES, $scaled)
        );
    }

    /**
     * Hysteresis for absolute (not ratio/headroom/force) loop sheds: if the last
     * attempt freed less than {@see LOOP_SHED_MIN_GAIN_BYTES}, require either
     * {@see LOOP_SHED_RETRY_GROWTH_BYTES} of new used memory or the cooldown.
     */
    public static function shouldSuppressLoopShed(
        int $usedBefore,
        float $pressure,
        float $softThreshold,
        bool $lowHeadroom,
        bool $force = false
    ): bool {
        if ($force || $lowHeadroom || $pressure >= $softThreshold) {
            return false;
        }
        if (self::$lastLoopShedAt <= 0.0 || self::$lastLoopShedGain >= self::LOOP_SHED_MIN_GAIN_BYTES) {
            return false;
        }
        if ((\microtime(true) - self::$lastLoopShedAt) >= self::LOOP_SHED_RETRY_COOLDOWN_SECONDS) {
            return false;
        }

        return $usedBefore < (self::$lastLoopShedUsed + self::LOOP_SHED_RETRY_GROWTH_BYTES);
    }

    /**
     * A shed's real relief includes allocator/shell trims that lower Zend-real
     * without lowering used. Used by the no-op hysteresis.
     */
    public static function loopShedTotalGain(int $usedGain, int $allocatorTrimmed, int $hotTrimmed): int
    {
        return \max(0, $usedGain) + \max(0, $allocatorTrimmed) + \max(0, $hotTrimmed);
    }

    /**
     * Worker event-loop shed: free headroom for *new* requests while peer Fibers
     * may still be running. Does NOT require {@see WlsConcurrency::canCompactProcessCaches()}.
     * Does NOT request Worker suicide/drain — slow miss is OK; OOM is not.
     *
     * @return array{
     *   triggered:bool,
     *   suppressed:bool,
     *   pressure:float,
     *   locales_evicted:list<string>,
     *   hotcache_trimmed_bytes:int,
     *   allocator_trimmed_bytes:int,
     *   process_caches_cleared:int,
     *   used_before:int,
     *   used_after:int,
     *   gain?:int,
     *   total_gain?:int,
     *   used_threshold?:int,
     *   shell_threshold?:int
     * }
     */
    public static function compactForNewRequestHeadroom(bool $force = false): array
    {
        $pressure = self::getMemoryPressure();
        self::$lastPressure = $pressure;
        $thresholds = self::getRuntimeCacheThresholds();
        $usedBefore = \memory_get_usage(false);
        $realBefore = \memory_get_usage(true);
        $shellBefore = \max(0, $realBefore - $usedBefore);
        $limitBytes = self::getMemoryLimitBytes();
        $absoluteHeadroom = $limitBytes > 0 ? \max(0, $limitBytes - $realBefore) : \PHP_INT_MAX;
        $lowHeadroom = $absoluteHeadroom < self::LOOP_HEADROOM_SHED_BYTES;
        $usedThreshold = self::loopUsedSoftReclaimBytesForLimit($limitBytes);
        $shellThreshold = self::loopShellTrimBytesForLimit($limitBytes);
        $shellHigh = $shellBefore >= $shellThreshold;
        $usedHigh = $usedBefore >= $usedThreshold;
        $empty = [
            'triggered' => false,
            'suppressed' => false,
            'pressure' => $pressure,
            'locales_evicted' => [],
            'hotcache_trimmed_bytes' => 0,
            'allocator_trimmed_bytes' => 0,
            'process_caches_cleared' => 0,
            'used_before' => $usedBefore,
            'used_after' => $usedBefore,
        ];
        // Soft ratio, absolute headroom, Zend shell creep, or used climb.
        if (!$force && $pressure < $thresholds['soft'] && !$lowHeadroom && !$shellHigh && !$usedHigh) {
            return $empty;
        }
        if (self::shouldSuppressLoopShed($usedBefore, $pressure, $thresholds['soft'], $lowHeadroom, $force)) {
            if (!self::$loopShedSuppressedLogged) {
                self::$loopShedSuppressedLogged = true;
                if (\class_exists(\Weline\Framework\Runtime\MemDiag::class, false)
                    || \class_exists(\Weline\Framework\Runtime\MemDiag::class)
                ) {
                    \Weline\Framework\Runtime\MemDiag::event('worker_loop_shed_suppressed', [
                        'pressure' => $pressure,
                        'used' => $usedBefore,
                        'last_shed_used' => self::$lastLoopShedUsed,
                        'last_shed_gain' => self::$lastLoopShedGain,
                        'retry_growth_bytes' => self::LOOP_SHED_RETRY_GROWTH_BYTES,
                        'cooldown_s' => self::LOOP_SHED_RETRY_COOLDOWN_SECONDS,
                    ]);
                }
            }
            $empty['suppressed'] = true;

            return $empty;
        }

        $shedBags = $force || $lowHeadroom || $pressure >= $thresholds['soft'] || $usedHigh;
        $localesEvicted = [];
        $hotTrimmed = 0;
        $processCachesCleared = 0;
        if ($shedBags) {
            // Soft pressure (and low absolute headroom) must shed cold Phrase locales —
            // waiting for hard pressure lets multi-locale crawls inflate bagRefs first.
            $keepWarmLocales = ($pressure >= $thresholds['soft'] || $absoluteHeadroom < (48 * 1024 * 1024))
                ? 0
                : 1;

            if (\class_exists(\Weline\Framework\Phrase\DictionaryCacheNamespace::class, false)
                || \class_exists(\Weline\Framework\Phrase\DictionaryCacheNamespace::class)
            ) {
                // keepWarm=0 表示冷语种全丢。shed 把 maxDrop<=0 当成「只丢一半」，这里改传全部。
                $shed = \Weline\Framework\Phrase\DictionaryCacheNamespace::shedColdLocalesForHeadroom(
                    $keepWarmLocales === 0 ? \PHP_INT_MAX : $keepWarmLocales
                );
                $localesEvicted = $shed['evicted'];
            }

            if (\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class, false)
                || \class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)
            ) {
                $budget = ($pressure >= $thresholds['hard'] || $keepWarmLocales === 0)
                    ? (512 * 1024)
                    : (1536 * 1024);
                $hotTrimmed = (int)\Weline\Framework\Cache\Service\StorefrontScopeHotCache::trimProcessCacheToBudget($budget);
            }

            // Rebuildable reclaim when used climbs (no drain). Near ceiling + idle → hard;
            // peers → OM soft only; otherwise soft Facade + Resetter.
            if ($usedHigh || $pressure >= $thresholds['soft'] || $lowHeadroom) {
                $aggressive = $lowHeadroom && $absoluteHeadroom < (56 * 1024 * 1024);
                if (WlsConcurrency::canCompactProcessCaches()) {
                    $runtime = self::compactRuntimeCaches($aggressive);
                    $processCachesCleared = (int)($runtime['cleared_process_caches'] ?? 0);
                } elseif (\class_exists(ObjectManager::class, false)
                    || \class_exists(ObjectManager::class)
                ) {
                    $om = ObjectManager::relieveMemoryPressure($aggressive);
                    $processCachesCleared = (int)(($om['memory_store_clears'] ?? 0) + ($om['memory_store_evictions'] ?? 0));
                }
            }
        }

        // Allocator freelist trim — primary fix for 256M shell balloon; no bag wipe, no drain.
        // Gated: sweeping every free chunk on each loop tick is the top cold-request CPU cost.
        $allocatorTrimmed = 0;
        $trimDue = self::allocatorTrimDue($realBefore, self::allocatorHeadroomEmergency());
        if ($trimDue) {
            \gc_collect_cycles();
            if (\function_exists('gc_mem_caches')) {
                $allocatorTrimmed = \max(0, (int)\gc_mem_caches());
            }
        }

        if ($localesEvicted !== [] || $hotTrimmed > 0 || $allocatorTrimmed > 0 || $processCachesCleared > 0) {
            self::$compactSoftCount++;
        }

        $usedAfter = \memory_get_usage(false);
        $gain = \max(0, $usedBefore - $usedAfter);
        // Allocator trim lowers Zend-real/RSS without lowering used; count it as
        // relief so a beneficial trim does not trigger the no-op hysteresis.
        $totalGain = self::loopShedTotalGain($gain, $allocatorTrimmed, $hotTrimmed);
        self::$lastLoopShedAt = \microtime(true);
        self::$lastLoopShedUsed = $usedBefore;
        self::$lastLoopShedGain = $totalGain;
        if ($totalGain >= self::LOOP_SHED_MIN_GAIN_BYTES) {
            self::$loopShedSuppressedLogged = false;
        }
        if (\class_exists(\Weline\Framework\Runtime\MemDiag::class, false)
            || \class_exists(\Weline\Framework\Runtime\MemDiag::class)
        ) {
            \Weline\Framework\Runtime\MemDiag::event('worker_loop_headroom_shed', [
                'pressure' => $pressure,
                'used_threshold' => $usedThreshold,
                'shell_threshold' => $shellThreshold,
                'locales_evicted' => $localesEvicted,
                'hotcache_trimmed_bytes' => $hotTrimmed,
                'allocator_trimmed_bytes' => $allocatorTrimmed,
                'process_caches_cleared' => $processCachesCleared,
                'shell_before' => $shellBefore,
                'peers' => WlsConcurrency::getOtherSuspendedRequestFiberCount(),
                'delta_used' => $usedBefore - $usedAfter,
                'gain' => $gain,
                'total_gain' => $totalGain,
                'next_suppressed' => $totalGain < self::LOOP_SHED_MIN_GAIN_BYTES,
            ]);
        }

        return [
            'triggered' => true,
            'suppressed' => false,
            'pressure' => $pressure,
            'locales_evicted' => $localesEvicted,
            'hotcache_trimmed_bytes' => $hotTrimmed,
            'allocator_trimmed_bytes' => $allocatorTrimmed,
            'process_caches_cleared' => $processCachesCleared,
            'used_before' => $usedBefore,
            'used_after' => $usedAfter,
            'gain' => $gain,
            'total_gain' => $totalGain,
            'used_threshold' => $usedThreshold,
            'shell_threshold' => $shellThreshold,
        ];
    }

    /**
     * Host pressure levels → single Guard entry (no private Applier Registry).
     * yellow=soft compactAll; red=evictBytes(8MiB)+soft; critical=hard+FPC.
     *
     * @return array{freed_bytes:int, skipped:int, runtime_cache_compactions?:array}
     */
    public static function compactForHostLevel(string $level): array
    {
        $level = \strtolower(\trim($level));
        if ($level === 'green' || $level === '') {
            return ['freed_bytes' => 0, 'skipped' => 0];
        }
        if (!WlsConcurrency::canCompactProcessCaches()) {
            return ['freed_bytes' => 0, 'skipped' => 1];
        }

        $before = \memory_get_usage(true);
        $result = ['freed_bytes' => 0, 'skipped' => 0];

        if ($level === 'red') {
            $evict = ProcessMemoryReclaimFacade::registry()->evictBytes(
                ProcessMemoryReclaimFacade::SOFT_EVICT_BYTES,
                false
            );
            $result['freed_bytes'] = (int)($evict['freed_bytes'] ?? 0);
            $result['skipped'] = (int)($evict['skipped'] ?? 0);
            $runtime = self::compactRuntimeCaches(false);
        } elseif ($level === 'critical') {
            $runtime = self::compactRuntimeCaches(true);
        } else { // yellow
            $runtime = self::compactRuntimeCaches(false);
        }

        $after = \memory_get_usage(true);
        $observed = \max(0, $before - $after);
        $result['freed_bytes'] = \max((int)($result['freed_bytes'] ?? 0), $observed);
        $result['runtime_cache_compactions'] = $runtime;

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $details
     */
    private static function phraseFreedFromDetails(array $details): int
    {
        foreach ($details as $row) {
            if (($row['name'] ?? '') === 'phrase_dictionary_process_store') {
                return (int)($row['freed_bytes'] ?? 0);
            }
        }

        return 0;
    }

    private static function getMemoryPressure(): float
    {
        $limitBytes = self::getMemoryLimitBytes();
        if ($limitBytes <= 0) {
            return 0.0;
        }

        return \memory_get_usage(true) / $limitBytes;
    }

    private static function getMemoryLimitBytes(): int
    {
        if (self::$pressureLimitBytes !== null && self::$pressureLimitBytes > 0) {
            return self::$pressureLimitBytes;
        }

        $limit = \ini_get('memory_limit');
        if ($limit === false) {
            return 0;
        }

        return self::parseMemoryLimit((string) $limit);
    }

    /**
     * @return array{soft:float, hard:float}
     */
    private static function getRuntimeCacheThresholds(): array
    {
        if (self::$runtimeCacheThresholds !== null) {
            return self::$runtimeCacheThresholds;
        }

        $soft = self::RUNTIME_CACHE_PRESSURE_THRESHOLD;
        $hard = self::RUNTIME_CACHE_HARD_PRESSURE_THRESHOLD;

        try {
            if (\defined('BP') && \class_exists(\Weline\Framework\App\Env::class, false)) {
                $config = \Weline\Framework\App\Env::get('wls.memory_guard', []);
                if (\is_array($config)) {
                    $soft = self::normalizeThreshold(
                        $config['runtime_cache_pressure_threshold'] ?? $soft,
                        $soft
                    );
                    $hard = \max(
                        $soft,
                        self::normalizeThreshold(
                            $config['runtime_cache_hard_pressure_threshold'] ?? $hard,
                            $hard
                        )
                    );
                }
            }
        } catch (\Throwable) {
            // 框架尚未完整引导时回退默认阈值
        }

        self::$runtimeCacheThresholds = [
            'soft' => $soft,
            'hard' => $hard,
        ];

        return self::$runtimeCacheThresholds;
    }

    private static function normalizeThreshold(mixed $value, float $default): float
    {
        if (!\is_numeric($value)) {
            return $default;
        }

        $threshold = (float) $value;
        if ($threshold <= 0.0) {
            return $default;
        }
        if ($threshold >= 1.0) {
            return 1.0;
        }

        return $threshold;
    }

    public static function resetThresholdCache(): void
    {
        self::$runtimeCacheThresholds = null;
        self::$pressureLimitBytes = null;
        self::$admissionMemoryHeadroomBytes = null;
        self::$admissionMemoryHardFloorBytes = null;
        self::$headroomMode = null;
        self::$drainHeadroomBytes = null;
        self::$restartHeadroomBytes = null;
        self::$warmRealBaselineBytes = null;
        self::$warmUsedBaselineBytes = null;
        self::$admissionMemoryRejects = 0;
        self::$lastAdmissionMemoryRejectAt = 0.0;
        self::$lastAbsoluteHeadroomBytes = 0;
        self::$lastAdmissionHeadroomThresholdBytes = 0;
        self::$lastAdmissionActiveFibers = null;
        self::$admissionRejectLogEmitted = 0;
        self::$admissionRejectLogSuppressed = 0;
        self::$lastAdmissionRejectLogAt = 0.0;
        self::$lastPressure = 0.0;
        self::$lastLoopShedAt = 0.0;
        self::$lastLoopShedUsed = 0;
        self::$lastLoopShedGain = 0;
        self::$loopShedSuppressedLogged = false;
        if (\class_exists(AdaptiveFiberMaxActive::class, false)
            || \class_exists(AdaptiveFiberMaxActive::class)
        ) {
            AdaptiveFiberMaxActive::resetForTests();
        }
    }

    private static function parseMemoryLimit(string $limit): int
    {
        $limit = \trim($limit);
        if ($limit === '' || $limit === '-1' || $limit === '0') {
            return 0;
        }

        $unit = \strtolower($limit[\strlen($limit) - 1]);
        $value = (int) $limit;
        switch ($unit) {
            case 'g':
                $value *= 1024;
                // no break
            case 'm':
                $value *= 1024;
                // no break
            case 'k':
                $value *= 1024;
                break;
        }

        return $value;
    }
}
