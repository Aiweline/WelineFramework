<?php
declare(strict_types=1);

namespace Weline\Theme\Service\LayoutEntity;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\PostResponseCaptureMode;
use Weline\Framework\Runtime\PostResponseTaskQueue;
use Weline\Framework\Runtime\Runtime;
use Weline\Theme\Service\ThemeScopeVersionService;

/**
 * Durable solidify queue: gate persists jobs; the WLS eager-drain consumes them
 * (PostResponseTaskQueue per-key wiring at enqueue time — the production drain
 * channel, D-FW-23b). Cron drain is a conditional backstop only:
 * `theme_layout_solidify_drain` is non_dev-gated and NOT active in production
 * unless the drain-in-production env is explicitly set (pm-verified 2026-12-01 —
 * never model dead-letter/cleanup rehabilitation on cron reaching production).
 *
 * Slot contract: one pending file per layout dimension; unconsumed updates overwrite;
 * drain re-reads payload before delete so last-write-wins is not lost mid-bake.
 */
final class ThemeLayoutEntitySolidifyQueue
{
    /** @var array<string, int> slotHash => unix time until which the gate must not re-enqueue */
    private static array $enqueueDeferredUntil = [];

    /** @var array<string, bool> 死信惰性清理的 worker 内一次性 memo（键=slot hash）。 */
    private static array $deadLetterCleanupMemo = [];

    public const DEFAULT_ENQUEUE_DEFER_SECONDS = 5;

    /** 熔断冷却退避的最大左移位数：2^4=16×，默认 900s 封顶 4 小时。 */
    private const CIRCUIT_BACKOFF_MAX_SHIFT = 4;

    public function __construct(
        private readonly ThemeLayoutEntitySolidifyLeaseStore $leases,
        private readonly ThemeLayoutEntitySolidifyStampStore $stamps,
        private readonly ThemeLayoutEntitySolidifyJobStore $jobs,
        private readonly ThemeLayoutEntityBakeCoordinator $bakeCoordinator,
        private readonly ThemeScopeVersionService $scopeVersions,
    ) {
    }

    /**
     * @return array{enqueued:bool,coalesced:bool,pending:bool,overwritten:bool}
     */
    public function enqueue(ThemeLayoutEntitySolidifySerialKey $key, string $expectedFingerprint): array
    {
        $queueKey = 'theme-layout-solidify:' . $key->slotHash();

        $leaseHeld = $this->leases->isPending($key);
        $put = $this->jobs->put($key, $expectedFingerprint);

        // WLS only: eager-drain pending slots after response — THE production drain
        // channel (cron is a non_dev-gated backstop, inactive in production by default).
        // Overwrite while lease held relies on drain re-read.
        //
        // D-FW-23b：接线条件必须覆盖「job 文件已存在」——首批 bake 失败后文件留
        // pending，若只在创建瞬间接线（!$put['enqueued'] 跳过），该槽位在 worker
        // 内永久失去消费通道（cron 仅是 backstop，且负载 shed 下会被杀——死亡螺旋）。
        // 去重由两层承担，无需本类静态 latch：
        //   1. PostResponseTaskQueue 同键入队幂等（任务消费前重复 hit 只入队一次）；
        //   2. 任务消费后重复 hit 的重接线是自愈语义而非浪费——drainOne 对无 job 文件
        //      的槽位 O(1) skip，对仍 pending 的槽位正是需要的重试；
        //      且 lease 在握时跳过接线，正在执行的 bake 不会被并发重复。
        // 旧实现 self::$requestEnqueued 是 worker 终身静态（生产无任何 reset 调用方），
        // 槽位每 worker 代际至多接线一次——生产「队列自上线从未被消费」的直接死因。
        if (!$leaseHeld && Runtime::isPersistent()) {
            PostResponseTaskQueue::enqueue(
                $queueKey,
                function () use ($key): void {
                    $this->drainOne($key);
                },
                0.0,
                PostResponseCaptureMode::None,
            );
        }

        return [
            'enqueued' => (bool)($put['enqueued'] ?? false),
            'coalesced' => (bool)($put['coalesced'] ?? false),
            'pending' => true,
            'overwritten' => (bool)($put['overwritten'] ?? false),
        ];
    }

    public function isPending(ThemeLayoutEntitySolidifySerialKey $key): bool
    {
        return $this->leases->isPending($key) || $this->jobs->has($key);
    }

    /**
     * Age (seconds) of this slot's pending state: `now - min(job.queued_at, lease mtime)`.
     *
     * `queued_at` is rewritten on every gate re-enqueue, so a bake that keeps running can
     * look brand new forever; the slot lease mtime (created when the drain acquires the
     * lease) is the oldest marker that actually survives. Null when neither marker exists.
     */
    public function pendingAgeSeconds(ThemeLayoutEntitySolidifySerialKey $key, ?int $now = null): ?int
    {
        $now ??= time();
        $startedAt = null;
        if ($this->jobs->has($key)) {
            $job = $this->jobs->read($key);
            $queuedAt = $job === null ? '' : trim((string)($job['queued_at'] ?? ''));
            if ($queuedAt !== '') {
                $queuedTs = strtotime($queuedAt);
                if (is_int($queuedTs)) {
                    $startedAt = $queuedTs;
                }
            }
        }
        $leaseAt = $this->leases->leaseStartedAt($key);
        if ($leaseAt !== null) {
            $startedAt = $startedAt === null ? $leaseAt : min($startedAt, $leaseAt);
        }
        if ($startedAt === null) {
            return null;
        }

        return max(0, $now - $startedAt);
    }

    /**
     * After a slot's pending budget is exceeded the gate must stop re-enqueueing it for a
     * short window, otherwise every request rewrites `queued_at` and the deadline never
     * fires. Per-worker statics: slots are few and expired entries are pruned.
     */
    public function deferEnqueue(
        ThemeLayoutEntitySolidifySerialKey $key,
        int $seconds = self::DEFAULT_ENQUEUE_DEFER_SECONDS,
    ): void {
        if (\count(self::$enqueueDeferredUntil) > 64) {
            self::pruneEnqueueDeferrals((string)$key->slotHash());
        }
        self::$enqueueDeferredUntil[(string)$key->slotHash()] = time() + max(1, $seconds);
    }

    public function isEnqueueDeferred(ThemeLayoutEntitySolidifySerialKey $key): bool
    {
        $id = (string)$key->slotHash();
        $until = self::$enqueueDeferredUntil[$id] ?? 0;
        if ($until < 1) {
            return false;
        }
        if ($until <= time()) {
            unset(self::$enqueueDeferredUntil[$id]);

            return false;
        }

        return true;
    }

    private static function pruneEnqueueDeferrals(string $keepId): void
    {
        $now = time();
        foreach (self::$enqueueDeferredUntil as $id => $until) {
            if ($until <= $now || (string)$id === $keepId) {
                unset(self::$enqueueDeferredUntil[$id]);
            }
        }
    }

    /**
     * Circuit breaker for a slot whose bake keeps failing.
     *
     * Open = `fail_count >= theme.layout_entity.solidify_circuit_failures` (default 3) and the
     * last failure is younger than the effective cooldown. While open the request gate must
     * serve the source template **without** forbidding shared FPC and without re-enqueueing.
     * After cooldown the circuit is half-open: one more enqueue is allowed; success clears
     * the record (and bumps the scoped Theme generation so source-template FPC entries are
     * superseded), failure re-opens it.
     *
     * Effective cooldown backs off with consecutive failures: `base × 2^min(fc−threshold, 4)`
     * (cap 16×, default 900s → at most 4h). Without backoff a permanently broken slot on a
     * hot layout would burn a full multi-second bake every single cooldown window forever;
     * with backoff the steady-state cost of a never-healing slot decays to ≈4 bakes/day
     * while genuinely transient failures (the common case — drain outage, lock contention)
     * still rehabilitate within one base window. fail_count only ever resets on success,
     * so the count is monotonic evidence of how long the slot has been broken.
     *
     * @return array{open:bool,fail_count:int,failed_at:int,threshold:int,cooldown_seconds:int,reason:string}
     */
    public function circuitState(ThemeLayoutEntitySolidifySerialKey $key): array
    {
        $threshold = max(1, (int)(Env::get('theme.layout_entity.solidify_circuit_failures', 3) ?: 3));
        $cooldown = max(60, (int)(Env::get('theme.layout_entity.solidify_circuit_cooldown_seconds', 900) ?: 900));
        $state = $this->jobs->failureState($key);
        if ($state === null) {
            return [
                'open' => false,
                'fail_count' => 0,
                'failed_at' => 0,
                'threshold' => $threshold,
                'cooldown_seconds' => $cooldown,
                'reason' => '',
            ];
        }
        // 失败次数越多冷却越长（退避）：fc=threshold 时 1×base，之后每多一次失败翻倍，封顶 16×。
        $shift = min(self::CIRCUIT_BACKOFF_MAX_SHIFT, max(0, $state['fail_count'] - $threshold));
        $effectiveCooldown = $cooldown * (1 << $shift);
        $open = $state['fail_count'] >= $threshold
            && (time() - $state['failed_at']) < $effectiveCooldown;

        return [
            'open' => $open,
            'fail_count' => $state['fail_count'],
            'failed_at' => $state['failed_at'],
            'threshold' => $threshold,
            'cooldown_seconds' => $effectiveCooldown,
            'reason' => $state['fail_reason'],
        ];
    }

    /**
     * 调度前置检查：是否有待排水的持久化 job（仅目录扫描，不做固化）。
     */
    public function hasPendingJobs(): bool
    {
        return $this->jobs->listPending(1) !== [];
    }

    /**
     * Cron / tests: drain up to $limit durable jobs within an optional time budget.
     *
     * 每个 job 是一次槽位级固化烘焙（整页 rematerialize + mini-cart + chrome），
     * 单次可能数十秒；旧实现固定 16 个串行 = 单轮可吃 600+ 秒。队列本身是增量的
     * （只有闸门判定 stale 的槽位才有 job），但一轮不能无限拉长：超出预算即停，
     * 剩余 job 留在 pending，下一轮继续（不丢任务）。
     *
     * @param int|null $budgetSeconds 本轮时间预算（秒）；null 取 env theme.layout_solidify.drain_budget_seconds，默认 15
     * @return array{processed:int,skipped:int,failed:int,deferred:int,folded?:array{folded:int,removed:int,slots:int}}
     */
    public function drainPendingJobs(int $limit = 16, ?int $budgetSeconds = null): array
    {
        $budgetSeconds ??= $this->drainBudgetSeconds();
        $startedAt = \microtime(true);
        $fold = $this->jobs->foldLegacyMultiVersionJobs();
        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $deferred = 0;
        $jobs = $this->jobs->listPending($limit);
        foreach ($jobs as $index => $job) {
            // 至少处理 1 个 job 再判预算，避免预算过小导致永远不动队头。
            if ($index > 0 && $budgetSeconds > 0 && (\microtime(true) - $startedAt) >= $budgetSeconds) {
                $deferred = \count($jobs) - $index;
                break;
            }
            $key = $job['key'];
            $status = $this->drainOne($key, (string)($job['expected_fp'] ?? ''));
            if ($status === 'ok') {
                $processed++;
            } elseif ($status === 'fail') {
                $failed++;
            } else {
                $skipped++;
            }
        }

        return [
            'processed' => $processed,
            'skipped' => $skipped,
            'failed' => $failed,
            'deferred' => $deferred,
            'folded' => $fold,
        ];
    }

    /**
     * 单轮排水时间预算（秒）；默认 15，可用 env theme.layout_solidify.drain_budget_seconds 覆盖。
     */
    private function drainBudgetSeconds(): int
    {
        try {
            $value = Env::get('theme.layout_solidify.drain_budget_seconds', 15);
            if (\is_numeric($value) && (int)$value > 0) {
                return (int)$value;
            }
        } catch (\Throwable) {
        }

        return 15;
    }

    /**
     * Run one job if lease acquired. Removes durable job file only on success when payload
     * is unchanged after bake (re-read). Dirty leftover stays for next drain.
     *
     * @return 'ok'|'skip'|'fail'
     */
    public function drainOne(ThemeLayoutEntitySolidifySerialKey $key, string $expectedFp = ''): string
    {
        if (!$this->jobs->has($key)) {
            Env::log('theme/layout_solidify_drain', 'job_missing key=' . $key->toString());

            return 'skip';
        }
        if (!$this->leases->tryAcquire($key)) {
            Env::log('theme/layout_solidify_drain', 'lease_busy key=' . $key->toString());

            return 'skip';
        }
        $ok = false;
        $failed = false;
        $dirty = false;
        $failReason = '';
        try {
            $snap = $this->jobs->read($key);
            if ($snap === null) {
                Env::log('theme/layout_solidify_drain', 'job_missing key=' . $key->toString());

                return 'skip';
            }
            $bakeKey = $snap['key'];
            $fp = (string)$snap['expected_fp'];
            if ($fp === '') {
                $fp = $expectedFp;
            }
            $this->executeBake($bakeKey, $fp);

            $after = $this->jobs->read($key);
            if ($after === null) {
                $ok = true;
            } elseif ($this->payloadChanged($snap, $after)) {
                // Gate overwrote during bake — bake latest once more.
                $this->executeBake($after['key'], (string)$after['expected_fp']);
                $after2 = $this->jobs->read($key);
                if ($after2 !== null && $this->payloadChanged($after, $after2)) {
                    $dirty = true;
                } else {
                    $ok = true;
                }
            } else {
                $ok = true;
            }
        } catch (\Throwable $e) {
            $failed = true;
            $failReason = $e->getMessage();
            Env::log_error('theme/layout_solidify_queue', $failReason . ' key=' . $key->toString());
        } finally {
            $this->leases->release($key);
            if ($ok && !$dirty) {
                $this->jobs->delete($key);
                // Bake landed after earlier failures: pages may have entered shared FPC
                // rendered from the source template while the circuit was open — bump
                // the scoped theme generation so readers pick up the derived layout.
                if ($this->jobs->clearFailure($key)) {
                    $this->invalidateScopeAfterRecovery($key);
                }
            } elseif ($failed) {
                $this->jobs->moveToFailed($key, $failReason !== '' ? $failReason : 'drain_fail');
            }
            // dirty: leave slot file for next Cron tick
        }

        if ($dirty) {
            Env::log('theme/layout_solidify_drain', 'payload_dirty key=' . $key->toString());

            return 'skip';
        }

        return $ok ? 'ok' : ($failed ? 'fail' : 'skip');
    }

    /**
     * @param array{key:ThemeLayoutEntitySolidifySerialKey,expected_fp:string,path:string,queued_at:string} $a
     * @param array{key:ThemeLayoutEntitySolidifySerialKey,expected_fp:string,path:string,queued_at:string} $b
     */
    private function payloadChanged(array $a, array $b): bool
    {
        if (!hash_equals((string)$a['expected_fp'], (string)$b['expected_fp'])) {
            return true;
        }
        $ka = $a['key'];
        $kb = $b['key'];

        return $ka->themeVersionId !== $kb->themeVersionId
            || $ka->contentRevision !== $kb->contentRevision;
    }

    /**
     * Run bake body (tests / forced). Prefer drainOne for lease + durable job lifecycle.
     *
     * @param array<string, mixed> $payload
     */
    public function runJob(ThemeLayoutEntitySolidifySerialKey $key, array $payload = []): void
    {
        $expectedFp = trim((string)($payload['expected_fp'] ?? ''));
        try {
            $this->executeBake($key, $expectedFp);
        } catch (\Throwable $e) {
            Env::log_error('theme/layout_solidify_queue', $e->getMessage() . ' key=' . $key->toString());
            throw $e;
        }
    }

    /**
     * Process several distinct-layout jobs under Fiber concurrency (same owner lock per identity).
     *
     * @param list<array{key:ThemeLayoutEntitySolidifySerialKey,expected_fp:string}> $jobs
     */
    public function runDistinctLayoutJobsConcurrently(array $jobs): void
    {
        $byLayout = [];
        foreach ($jobs as $job) {
            $key = $job['key'] ?? null;
            if (!$key instanceof ThemeLayoutEntitySolidifySerialKey) {
                continue;
            }
            $byLayout[$key->layoutDimension()] = $job;
        }
        if ($byLayout === []) {
            return;
        }
        if (count($byLayout) === 1) {
            $only = array_values($byLayout)[0];
            $this->jobs->put($only['key'], (string)($only['expected_fp'] ?? ''));
            $this->drainOne($only['key'], (string)($only['expected_fp'] ?? ''));

            return;
        }

        $fibers = [];
        foreach ($byLayout as $job) {
            /** @var ThemeLayoutEntitySolidifySerialKey $key */
            $key = $job['key'];
            $fp = (string)($job['expected_fp'] ?? '');
            $this->jobs->put($key, $fp);
            $fibers[] = new \Fiber(function () use ($key, $fp): void {
                $this->drainOne($key, $fp);
            });
        }
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        $pending = $fibers;
        while ($pending !== []) {
            $next = [];
            foreach ($pending as $fiber) {
                if (!$fiber->isTerminated()) {
                    if ($fiber->isSuspended()) {
                        $fiber->resume();
                    }
                    if (!$fiber->isTerminated()) {
                        $next[] = $fiber;
                    }
                }
            }
            $pending = $next;
            if ($pending !== []) {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(1000);
            }
        }
    }

    private function executeBake(ThemeLayoutEntitySolidifySerialKey $key, string $expectedFp): void
    {
        if ($key->themeId < 1) {
            return;
        }

        $version = $this->resolveVersionForBake($key);
        if ($version === null) {
            throw new \RuntimeException('theme_layout_solidify_version_unresolved');
        }

        // Selection may point at a draft lifecycle row; seal + mark so readers/bake agree.
        // Only persist when something actually changes: every save() emits a resource
        // change (namespace bump) and markPublished() invalidates chrome pointers — doing
        // that on each bake of an already-sealed, already-published version restarts
        // storefront warmup and drops hot caches for nothing.
        $needsSeal = false;
        if ((int)$version->getContentRevision() < 1) {
            $version->setContentRevision(1);
            $needsSeal = true;
        }
        if ((string)$version->getLifecycle() !== \Weline\Theme\Model\ThemeScopeVersion::LIFECYCLE_SEALED) {
            $version->setLifecycle(\Weline\Theme\Model\ThemeScopeVersion::LIFECYCLE_SEALED);
            $needsSeal = true;
        }
        if ($needsSeal) {
            $version->save();
        }
        if ($needsSeal || !$version->isPublished()) {
            $this->scopeVersions->markPublished($version);
        }

        $versionId = (int)$version->getVersionId();
        // D-FW-25-D1/D3：bake 前后字节比对判 outcome——rematerialize 返回 ''
        // 即 null-intent（candidate 设计性无产出，与「丢失」严格区分，这是
        // 闸门抑制唯一合法依据）；返回路径但字节未变 = skipped_identical
        // （BatchPublisher 字节级短路）；字节变化 = baked。
        $outputPath = '';
        $hashBefore = null;
        try {
            $probeIdentity = new \Weline\Theme\Api\Version\ThemeVersionIdentity(
                $key->themeId,
                $key->canonicalScope,
                $key->storeMode,
                $key->area,
                $versionId,
                'formal',
                max(1, (int)$version->getContentRevision()),
            );
            $probePath = ObjectManager::getInstance(ThemeLayoutEntityPaths::class)
                ->pageLayoutPhtml($probeIdentity, $key->layoutType, $key->layoutOption);
            $hashBefore = is_file($probePath) ? (string)@hash_file('sha256', $probePath) : '';
        } catch (\Throwable) {
            $hashBefore = null;
        }
        $pagePath = $this->bakeCoordinator->rematerializeVersionPageAt(
            $key->themeId,
            $key->canonicalScope,
            $versionId,
            $key->layoutType,
            $key->layoutOption,
            $key->area,
            $key->storeMode,
        );
        if ($key->layoutType !== 'mini-cart') {
            $this->bakeCoordinator->rematerializeVersionPageAt(
                $key->themeId,
                $key->canonicalScope,
                $versionId,
                'mini-cart',
                'default',
                $key->area,
                $key->storeMode,
            );
        }
        // Chrome RAW / digest drift may remain when page short-circuit skipped materialize.
        $this->bakeCoordinator->rematerializeChromeIfStale(
            $key->themeId,
            $key->canonicalScope,
            $versionId,
            $key->area,
            $key->storeMode,
        );

        if ($pagePath === '') {
            $bakeOutcome = ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT;
        } else {
            $outputPath = $pagePath;
            $hashAfter = is_file($pagePath) ? (string)@hash_file('sha256', $pagePath) : '';
            $bakeOutcome = ($hashBefore !== null && $hashBefore !== '' && hash_equals($hashBefore, $hashAfter))
                ? ThemeLayoutEntitySolidifyStampStore::OUTCOME_SKIPPED_IDENTICAL
                : ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED;
        }

        if ($expectedFp === '') {
            $expectedFp = ObjectManager::getInstance(ThemeLayoutEntityRequestSolidifyGate::class)
                ->expectedInjectionFingerprint();
        }
        $stampKey = ThemeLayoutEntitySolidifySerialKey::fromParts(
            $key->themeId,
            $key->area,
            $key->canonicalScope,
            $key->storeMode,
            $key->layoutType,
            $key->layoutOption,
            $versionId,
            max(1, (int)$version->getContentRevision()),
        );
        // Slot-scoped stamp path: survives V bump with same fingerprint.
        // D-FW-25-D3：此处曾有并列第二次 write($key, ...)——stamp 文件名由
        // V/R-less slot hash 派生，两次写同一文件互相覆盖（payload serial 的
        // V/R 是信息字段，以真实烘焙对象 $stampKey 为准）。纯冗余时尚无害，
        // 但 outcome 进入 payload 后双写顺序即成实际 bug，必须单写。
        $this->stamps->write($stampKey, $expectedFp, [
            'bake_outcome' => $bakeOutcome,
            'output_path' => $outputPath,
            'baked_version_id' => $versionId,
            'baked_content_revision' => max(1, (int)$version->getContentRevision()),
        ]);
    }

    /**
     * After a slot recovers from dead-letter, bump the scoped Theme generation so FPC
     * entries rendered from the source template (circuit open) are superseded.
     */
    private function invalidateScopeAfterRecovery(ThemeLayoutEntitySolidifySerialKey $key): void
    {
        try {
            $version = $this->resolveVersionForBake($key);
            if ($version === null) {
                return;
            }
            $identity = new \Weline\Theme\Api\Version\ThemeVersionIdentity(
                $key->themeId,
                $key->canonicalScope,
                $key->storeMode,
                $key->area,
                (int)$version->getVersionId(),
                'formal',
                max(1, (int)$version->getContentRevision()),
            );
            ObjectManager::getInstance(\Weline\Theme\Service\ThemeRuntimeCacheCleaner::class)
                ->invalidateAfterVersionPublish($identity, 'theme_layout_solidify_circuit_recovered');
        } catch (\Throwable $e) {
            Env::log_error('theme/layout_solidify_queue', 'circuit_recovery_invalidate_failed: ' . $e->getMessage() . ' key=' . $key->toString());
        }
    }

    private function resolveVersionForBake(ThemeLayoutEntitySolidifySerialKey $key): ?\Weline\Theme\Model\ThemeScopeVersion
    {
        $version = $this->scopeVersions->getPublished(
            $key->themeId,
            $key->canonicalScope,
            $key->storeMode,
            $key->area,
        );
        if ($version !== null) {
            return $version;
        }
        if ($key->themeVersionId > 0) {
            $loaded = (clone ObjectManager::getInstance(\Weline\Theme\Model\ThemeScopeVersion::class))
                ->clearData()->clearQuery()->load($key->themeVersionId);
            if ((int)$loaded->getVersionId() === $key->themeVersionId
                && (int)$loaded->getThemeId() === $key->themeId
            ) {
                return $loaded;
            }
        }
        $current = $this->scopeVersions->getCurrent(
            $key->themeId,
            $key->canonicalScope,
            $key->storeMode,
            $key->area,
        );
        if ($current !== null) {
            return $current;
        }

        return $this->scopeVersions->ensureCurrent(
            $key->themeId,
            $key->canonicalScope,
            'website',
            null,
            $key->storeMode,
            $key->area,
        );
    }

    /**
     * D-FW-25-D2（2026-12-01，pm W32 硬约束=请求面形态，禁 cron）：
     * 槽位健康（gate 判 needsJob=false）但死信在案时的惰性清理。
     *
     *  zombie 死信的来历：复学通道只在 needsJob=true 时被咨询——而健康槽位
     *  needsJob=false 天经地义，drainOne 的 clearFailure 永不进场，死信于是
     *  随槽位健康而永生。害处不是阻塞而是 fail_count 税：fc 单调不平复，
     *  未来无关故障的首轮冷却被历史失败按 base×2^min(fc-threshold,4) 退避加倍，
     *  复学响应人为拖慢，且死信报表永远像警报。
     *
     * 形态约束（pm 实证 2026-12-01）：cron theme_layout_solidify_drain 生产
     *  skip:non_dev 是死通道（drain-in-production env 未设）——清理必须走请求面。
     *  经 capture=None post-response 任务执行（不阻塞请求热路径）；任务丢失
     *  （有损队列/退休不 drain）无碍——下个 worker 代际的首次健康评估重试。
     *
     * 安全栏：
     *  - compare-and-clear：捕获检查时的 failed_at/fail_count，清理前复核记录
     *    未变——落在「评估后又有新失败」的交错上绝不清除（新失败必须留作熔断证据）；
     *  - 不触发 invalidateScopeAfterRecovery：无复学 bake 发生，产出本就健康在役，
     *    代际推进只会无谓吹掉热缓存；
     *  - worker 内一次性 memo：memo 先于死信读取落键，热路径至多一次文件 stat；
     *    memo 化后同代际出现的「新」死信留待下一代际——fc 税的代价是分钟级延迟，
     *    正确性让位于热路径成本。
     */
    public function cleanupDeadLetterIfHealthy(ThemeLayoutEntitySolidifySerialKey $key): void
    {
        $id = (string)$key->slotHash();
        if (isset(self::$deadLetterCleanupMemo[$id])) {
            return;
        }
        self::$deadLetterCleanupMemo[$id] = true;
        $state = $this->jobs->failureState($key);
        if ($state === null) {
            return;
        }
        $expectedFailedAt = (int)$state['failed_at'];
        $expectedFailCount = (int)$state['fail_count'];
        $clear = function () use ($key, $expectedFailedAt, $expectedFailCount): void {
            try {
                $current = $this->jobs->failureState($key);
                if ($current === null
                    || (int)$current['failed_at'] !== $expectedFailedAt
                    || (int)$current['fail_count'] !== $expectedFailCount
                ) {
                    return;
                }
                if ($this->jobs->clearFailure($key)) {
                    Env::log(
                        'theme/layout_solidify_drain',
                        'zombie_dead_letter_cleared key=' . $key->toString()
                            . ' fc=' . $expectedFailCount
                    );
                }
            } catch (\Throwable) {
                // 清理是纯卫生动作，任何失败都不得影响请求/排水——下个代际重试。
            }
        };
        if (Runtime::isPersistent() && \class_exists(PostResponseTaskQueue::class)) {
            PostResponseTaskQueue::enqueue(
                'theme-layout-solidify:' . $id . ':zombie-clear',
                $clear,
                0.0,
                PostResponseCaptureMode::None,
            );

            return;
        }
        // 非持久运行时（FPM/CLI/测试）：同步执行——同语义，无 post-response 通道可用。
        $clear();
    }

    public static function resetRequestEnqueued(): void
    {
        self::$enqueueDeferredUntil = [];
        self::$deadLetterCleanupMemo = [];
    }
}
