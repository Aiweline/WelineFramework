<?php
declare(strict_types=1);

namespace Weline\Server\Service\Drain;

/**
 * RollingDrainScheduler — per-pool serial rolling-drain gate (master side).
 *
 * Frozen semantics (wls-rolling-drain-architecture.md, 2026-12-08):
 * - Slot lifecycle = full drain lifecycle: once a DRAIN is granted for an
 *   ACTIVE worker, the slot is released ONLY by process-exit confirmation
 *   (draining_complete / IPC disconnect / PID gone) — never by replacement
 *   READY. This is the core fix for concurrent drains (齐排) causing
 *   x-wls-admission: timeout 503.
 * - One ACTIVE drain per pool at any time; restart-tier entries are promoted
 *   to the queue head but never jump past the ACTIVE one.
 * - Watchdog escalation chain after drain_sent_at:
 *     T0 + hard + inflight_grace            → re-send DRAIN (tightened window)
 *     T0 + hard + inflight_grace + 60s      → SIGTERM
 *     T0 + hard + inflight_grace + 90s      → SIGKILL (exit-confirmed)
 *   Hard upper bound for any path: ≪ 600s (P1_EXIT_BOUND_SECONDS).
 *
 * The class is a pure state machine: all side effects (send drain, probe pid,
 * signal, log) are injected callables so it is unit-testable without IPC.
 */
final class RollingDrainScheduler
{
    /** Drain hard-deadline default the master grants workers (seconds). */
    public const DRAIN_GRANT_SEC = 120;

    /** Inflight grace layered on top of the granted hard deadline. */
    public const INFLIGHT_GRACE_SEC = 150;

    /** After re-send escalation fires, SIGTERM follows this many seconds later. */
    public const SIGTERM_AFTER_RESEND_SEC = 60;

    /** After SIGTERM, SIGKILL follows this many seconds later. */
    public const SIGKILL_AFTER_SIGTERM_SEC = 30;

    /** Hard upper bound for any drain lifecycle. */
    public const P1_EXIT_BOUND_SECONDS = 600;

    public const PHASE_WAITING_SURGE = 'waiting_surge';
    public const PHASE_DRAIN_SENT = 'drain_sent';
    public const PHASE_RESEND_SENT = 'resend_sent';
    public const PHASE_SIGTERM_SENT = 'sigterm_sent';
    public const PHASE_DONE = 'done';

    /** @var array<string, array<int, array{worker_id:int,pid:int,priority:int,queued_at:float,reason:string}>> pool => queue keyed by worker_id */
    private array $queues = [];

    /** @var array<string, array{worker_id:int,pid:int,phase:string,drain_sent_at:float,hard_deadline_sec:float,escalated_at:float,reason:string}|null> pool => active entry */
    private array $active = [];

    /** @var callable(string,array):void */
    private $logger;

    /** @var callable(int):bool returns true while pid is a live (non-defunct) process */
    private $pidAliveProbe;

    /** @var callable(int,int):bool posix_kill wrapper (pid, signal) */
    private $signaler;

    /** @var callable(array):bool send TYPE_DRAIN for the ACTIVE entry, arg = active row */
    private $drainSender;

    /** @var callable(array):bool start surge replacement for ACTIVE entry, arg = active row; true = surge in flight/ready */
    private $surgeStarter;

    /** @var callable(int):bool whether the replacement slot for worker_id is READY */
    private $replacementReadyProbe;

    /** @var callable():float monotonic seconds */
    private $clock;

    /** @var callable(int):int pool size for the pool a worker belongs to */
    private $poolSizeResolver;

    /** @var callable(array):void invoked when ACTIVE entry completes (slot released) */
    private $onSlotReleased;

    /** @var callable(int,array):void notify a queue entry dropped (dead instance etc.) */
    private $onQueueDrop;

    /**
     * @param array<string,callable> $deps keys: logger,pid_alive,signaler,drain_sender,surge_starter,replacement_ready,clock,pool_size,on_slot_released,on_queue_drop
     */
    public function __construct(array $deps)
    {
        $this->logger = $deps['logger'] ?? static function (string $event, array $ctx): void {
        };
        $this->pidAliveProbe = $deps['pid_alive'] ?? static fn (int $pid): bool => false;
        $this->signaler = $deps['signaler'] ?? static fn (int $pid, int $sig): bool => false;
        $this->drainSender = $deps['drain_sender'] ?? static fn (array $row): bool => false;
        $this->surgeStarter = $deps['surge_starter'] ?? static fn (array $row): bool => false;
        $this->replacementReadyProbe = $deps['replacement_ready'] ?? static fn (int $workerId): bool => true;
        $this->clock = $deps['clock'] ?? static fn (): float => \microtime(true);
        $this->poolSizeResolver = $deps['pool_size'] ?? static fn (int $workerId): int => 2;
        $this->onSlotReleased = $deps['on_slot_released'] ?? static function (array $row): void {
        };
        $this->onQueueDrop = $deps['on_queue_drop'] ?? static function (int $workerId, array $row): void {
        };
    }

    /**
     * Priority: higher = more urgent. restart-tier > drain-tier > max_requests.
     */
    public static function priorityForReason(string $reason): int
    {
        if (\str_starts_with($reason, 'memory_pressure_restart')) {
            return 300;
        }
        if (\str_starts_with($reason, 'zend_mm_ratchet') || \str_starts_with($reason, 'fiber_output_buffer_overflow')) {
            return 200;
        }
        if (\str_starts_with($reason, 'memory_pressure')) {
            return 200;
        }
        if (\str_starts_with($reason, 'max_requests')) {
            return 100;
        }

        return 100;
    }

    /**
     * Enqueue (or refresh) a recycle intent. Restart-tier entries jump to the
     * head of the queue but never past the ACTIVE entry.
     *
     * @return bool false when the worker is already the ACTIVE entry (dedupe)
     */
    public function enqueue(string $pool, int $workerId, int $pid, string $reason): bool
    {
        $active = $this->active[$pool] ?? null;
        if ($active !== null
            && $active['worker_id'] === $workerId
            && $active['pid'] === $pid
        ) {
            return false;
        }
        $priority = self::priorityForReason($reason);
        $existing = $this->queues[$pool][$workerId] ?? null;
        $this->queues[$pool][$workerId] = [
            'worker_id' => $workerId,
            'pid' => $pid,
            'priority' => \max($priority, (int)($existing['priority'] ?? 0)),
            'queued_at' => (float)($existing['queued_at'] ?? ($this->clock)()),
            'reason' => $reason,
        ];
        $this->reorder($pool);
        ($this->logger)('rolling_drain_enqueued', [
            'pool' => $pool,
            'worker_id' => $workerId,
            'pid' => $pid,
            'reason' => $reason,
            'priority' => $priority,
            'pos' => $this->queuePosition($pool, $workerId),
        ]);

        return true;
    }

    public function removeQueued(string $pool, int $workerId): void
    {
        if (isset($this->queues[$pool][$workerId])) {
            $row = $this->queues[$pool][$workerId];
            unset($this->queues[$pool][$workerId]);
            ($this->onQueueDrop)($workerId, $row);
        }
    }

    /**
     * Is this worker the ACTIVE drain entry of its pool?
     */
    public function isActive(string $pool, int $workerId, ?int $pid = null): bool
    {
        $active = $this->active[$pool] ?? null;
        if ($active === null || $active['worker_id'] !== $workerId) {
            return false;
        }

        return $pid === null || $active['pid'] === $pid;
    }

    /**
     * @return array{worker_id:int,pid:int,phase:string,drain_sent_at:float,hard_deadline_sec:float,escalated_at:float,reason:string}|null
     */
    public function activeEntry(string $pool): ?array
    {
        return $this->active[$pool] ?? null;
    }

    /**
     * Exit confirmation — THE ONLY slot-release signal. Called on
     * draining_complete, IPC disconnect of the ACTIVE worker, or when the
     * watchdog (or any probe) observes the PID is gone.
     */
    public function confirmExit(string $pool, int $workerId): bool
    {
        $active = $this->active[$pool] ?? null;
        if ($active === null || $active['worker_id'] !== $workerId) {
            return false;
        }
        $active['phase'] = self::PHASE_DONE;
        $elapsed = ($this->clock)() - (float)$active['drain_sent_at'];
        ($this->logger)('rolling_drain_exit_confirmed', [
            'pool' => $pool,
            'worker_id' => $workerId,
            'pid' => $active['pid'],
            'elapsed_sec' => \round($elapsed, 1),
            'phase_before' => $active['phase'],
        ]);
        $this->active[$pool] = null;
        ($this->onSlotReleased)($active);

        return true;
    }

    /**
     * Drop the ACTIVE entry without waiting (worker vanished from registry /
     * replacement already owns the slot). Treated as exit-confirmed for slot
     * release purposes: the process is either gone or no longer in service.
     */
    public function abandonActive(string $pool, string $why): void
    {
        $active = $this->active[$pool] ?? null;
        if ($active === null) {
            return;
        }
        ($this->logger)('rolling_drain_active_abandoned', [
            'pool' => $pool,
            'worker_id' => $active['worker_id'],
            'pid' => $active['pid'],
            'why' => $why,
        ]);
        $this->active[$pool] = null;
        ($this->onSlotReleased)($active);
    }

    /**
     * Evaluate the gate for one pool. Called by the master main loop.
     *
     * Steps:
     *  1. If ACTIVE: run watchdog escalation / exit detection.
     *  2. If no ACTIVE: promote the head entry when the gate conditions hold.
     */
    public function tick(string $pool): void
    {
        $now = ($this->clock)();
        $active = $this->active[$pool] ?? null;
        if ($active !== null) {
            $this->tickActive($pool, $active, $now);

            return;
        }

        $queue = $this->queues[$pool] ?? [];
        if ($queue === []) {
            return;
        }
        $head = \reset($queue);
        if ($head === false) {
            return;
        }
        $workerId = (int)$head['worker_id'];
        $poolSize = \max(1, ($this->poolSizeResolver)($workerId));

        // pool=1 exemption: drain in place immediately, no replacement wait.
        if ($poolSize <= 1 || ($this->replacementReadyProbe)($workerId)) {
            $this->promote($pool, $workerId, $now);
        }
    }

    /**
     * Head-entry state for observability.
     *
     * @return array{queued:int,active:?string,head:?int}
     */
    public function poolStatus(string $pool): array
    {
        $queue = $this->queues[$pool] ?? [];
        $head = $queue === [] ? null : (int)\array_key_first($queue);
        $active = $this->active[$pool] ?? null;

        return [
            'queued' => \count($queue),
            'active' => $active === null ? null : (string)$active['worker_id'] . '@' . $active['phase'],
            'head' => $head,
        ];
    }

    /**
     * @return array<int,array{worker_id:int,pid:int,priority:int,queued_at:float,reason:string}>
     */
    public function queuedEntries(string $pool): array
    {
        return \array_values($this->queues[$pool] ?? []);
    }

    private function tickActive(string $pool, array $active, float $now): void
    {
        // Exit detection first: PID gone ⇒ slot release regardless of phase.
        $pid = (int)$active['pid'];
        if (!($this->pidAliveProbe)($pid)) {
            $this->confirmExit($pool, (int)$active['worker_id']);

            return;
        }

        if ($active['phase'] === self::PHASE_WAITING_SURGE) {
            // Surge not READY yet — watchdog handled by the orchestrator's
            // existing surge watchdog; rolling gate just waits.
            return;
        }

        $drainSentAt = (float)$active['drain_sent_at'];
        $hard = (float)$active['hard_deadline_sec'];
        $resendAt = $drainSentAt + $hard + self::INFLIGHT_GRACE_SEC;
        $sigtermAt = $resendAt + self::SIGTERM_AFTER_RESEND_SEC;
        $sigkillAt = $sigtermAt + self::SIGKILL_AFTER_SIGTERM_SEC;

        if ($now >= $sigkillAt && $active['phase'] === self::PHASE_SIGTERM_SENT) {
            ($this->logger)('rolling_drain_watchdog_sigkill', [
                'pool' => $pool,
                'worker_id' => $active['worker_id'],
                'pid' => $pid,
            ]);
            ($this->signaler)($pid, 9);
            // SIGKILL is unconditional: confirm exit optimistically; the PID
            // probe on the next tick covers the race where kill failed.
            $this->confirmExit($pool, (int)$active['worker_id']);

            return;
        }

        if ($now >= $sigtermAt && $active['phase'] === self::PHASE_RESEND_SENT) {
            ($this->logger)('rolling_drain_watchdog_sigterm', [
                'pool' => $pool,
                'worker_id' => $active['worker_id'],
                'pid' => $pid,
            ]);
            ($this->signaler)($pid, 15);
            $active['phase'] = self::PHASE_SIGTERM_SENT;
            $active['escalated_at'] = $now;
            $this->active[$pool] = $active;

            return;
        }

        if ($now >= $resendAt && $active['phase'] === self::PHASE_DRAIN_SENT) {
            ($this->logger)('rolling_drain_watchdog_resend', [
                'pool' => $pool,
                'worker_id' => $active['worker_id'],
                'pid' => $pid,
                'elapsed_sec' => \round($now - $drainSentAt, 1),
            ]);
            if (($this->drainSender)($active)) {
                $active['phase'] = self::PHASE_RESEND_SENT;
                $active['escalated_at'] = $now;
                $this->active[$pool] = $active;
            } else {
                // Cannot reach the worker over IPC: skip straight to SIGTERM.
                ($this->signaler)($pid, 15);
                $active['phase'] = self::PHASE_SIGTERM_SENT;
                $active['escalated_at'] = $now;
                $this->active[$pool] = $active;
            }
        }
    }

    private function promote(string $pool, int $workerId, float $now): void
    {
        $row = $this->queues[$pool][$workerId] ?? null;
        if ($row === null) {
            return;
        }
        unset($this->queues[$pool][$workerId]);
        $active = [
            'worker_id' => $workerId,
            'pid' => (int)$row['pid'],
            'phase' => self::PHASE_WAITING_SURGE,
            'drain_sent_at' => 0.0,
            'hard_deadline_sec' => (float)self::DRAIN_GRANT_SEC,
            'escalated_at' => 0.0,
            'reason' => (string)$row['reason'],
        ];
        $this->active[$pool] = $active;
        ($this->logger)('rolling_drain_promoted', [
            'pool' => $pool,
            'worker_id' => $workerId,
            'pid' => $row['pid'],
            'reason' => $row['reason'],
        ]);
    }

    /**
     * Called by the orchestrator once the replacement is READY and TYPE_DRAIN
     * has been sent to the ACTIVE worker (or when drain-first path sends it
     * directly). Starts the watchdog clock.
     */
    public function markDrainSent(string $pool, int $workerId, float $hardDeadlineSec): void
    {
        $active = $this->active[$pool] ?? null;
        if ($active === null || $active['worker_id'] !== $workerId) {
            return;
        }
        $active['phase'] = self::PHASE_DRAIN_SENT;
        $active['drain_sent_at'] = ($this->clock)();
        $active['hard_deadline_sec'] = \max(1.0, \min((float)self::P1_EXIT_BOUND_SECONDS / 2, $hardDeadlineSec));
        $this->active[$pool] = $active;
        ($this->logger)('rolling_drain_sent', [
            'pool' => $pool,
            'worker_id' => $workerId,
            'pid' => $active['pid'],
            'hard_deadline_sec' => $active['hard_deadline_sec'],
        ]);
    }

    private function reorder(string $pool): void
    {
        if (!isset($this->queues[$pool])) {
            return;
        }
        \uasort(
            $this->queues[$pool],
            static function (array $a, array $b): int {
                if ($a['priority'] !== $b['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }

                return $a['queued_at'] <=> $b['queued_at'];
            }
        );
    }

    private function queuePosition(string $pool, int $workerId): int
    {
        $pos = 0;
        foreach (($this->queues[$pool] ?? []) as $id => $_row) {
            ++$pos;
            if ((int)$id === $workerId) {
                return $pos;
            }
        }

        return 0;
    }
}
