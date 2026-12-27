<?php
declare(strict_types=1);

namespace Weline\Framework\Runtime;

use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberTeardown;

/**
 * 调度感知的阻塞原语封装
 *
 * 业务代码统一调用本类方法替代 PHP 原生 sleep/usleep。
 * - FPM / CLI（无调度器）：直接调用原生函数
 * - WLS（有调度器）：dispatch 事件 + Fiber::suspend()，由调度器定时器 resume
 */
class SchedulerSystem
{
    private static bool $schedulerActive = false;
    /**
     * I/O await is opt-in: only Worker loops that merge Fiber socket waiters into
     * CoroutineRuntime::wait() may enable it. Master / EventBuffer Workers stay
     * on sync stream_select fallback so Fibers are never suspended without a waker.
     */
    private static bool $ioWaitEnabled = false;
    /** @var null|callable(string, array): void */
    private static $waitDispatcher = null;
    private const BACKGROUND_PARK_SLICE_MS = 10;
    /** @var null|callable(): bool */
    private static $foregroundBusyProbe = null;
    private static int $backgroundMaxParkMs = 500;
    /** @var \WeakMap<\Fiber, true>|null */
    private static ?\WeakMap $backgroundFibers = null;
    /** @var \WeakMap<\Fiber, true>|null */
    private static ?\WeakMap $mustCompleteFibers = null;
    /**
     * 每个请求 Fiber 的下次「协作让出」时间（hrtime ns）。
     * 用于 cooperate()：同一 Fiber 每 slice 毫秒最多让出一次，其余调用只做一次时间比较。
     *
     * @var \WeakMap<\Fiber, int>|null
     */
    private static ?\WeakMap $cooperateNextAtNs = null;
    /** cooperate() 重入深度（yield→dispatchWait→事件派发会回到 cooperate）。 */
    private static int $cooperateDepth = 0;
    /**
     * Scheduler frames hidden while a nested local Fiber pool is active.
     *
     * The top frame is still able to wake the current parent Fiber. This lets a
     * long-running nested pool periodically return control to the WLS Worker
     * loop instead of starving Worker IPC/heartbeats while cURL streams.
     *
     * @var list<array{
     *     frame_id: int,
     *     owner_fiber_id: int,
     *     scheduler_active: bool,
     *     io_wait_enabled: bool,
     *     wait_dispatcher: null|callable(string, array): void
     * }>
     */
    private static array $suppressedSchedulerFrames = [];
    private static int $nextSuppressedSchedulerFrameId = 0;

    /**
     * Request Fibers being retired.
     *
     * A retirement throws RequestExitException into the Fiber so its finally
     * chain unwinds. Cleanup frames may swallow every \Throwable and then park
     * again. While marked, a cooperative wait re-throws RequestExitException
     * instead of parking, so a finite finally chain finishes without one
     * external throw per park.
     *
     * The budget is shared by every throw of one retirement (it is never reset
     * by a retry): an adversarial catch-all loop cannot convert waits forever.
     * Once the wait or throw budget is exhausted the Fiber is hard-stopped:
     * its next wait parks WITHOUT registering a waker, the retirement stops
     * throwing into it, and the Worker quarantines + drains instead of
     * spinning. The Fiber is never force-closed, so its finally chain is not
     * run at an arbitrary point.
     *
     * @var \WeakMap<\Fiber, array{remaining_waits:int, remaining_throws:int, hard_stopped:bool}>|null
     */
    private static ?\WeakMap $cancellingFibers = null;

    public const CANCELLATION_WAIT_BUDGET = 64;
    public const CANCELLATION_THROW_BUDGET = 64;

    /**
     * WLS 全局调度已激活时，暂停其全局标记与 waitDispatcher，便于
     * {@see \Weline\Framework\Php\FiberTaskRunner} / {@see \Weline\Ai\Service\AiService::runCooperativeSessionTasks()}
     * 安装本地 Fiber 等待环与并发池。返回的闭包必须在 finally 中调用以恢复。
     */
    public static function suppressGlobalSchedulerMomentarily(): \Closure
    {
        if (!self::$schedulerActive) {
            return static function (): void {};
        }

        /** @var null|callable(string,array):void $savedDispatcher */
        $savedDispatcher = self::$waitDispatcher;
        $savedIoWait = self::$ioWaitEnabled;
        $currentFiber = \Fiber::getCurrent();
        $frameId = ++self::$nextSuppressedSchedulerFrameId;
        self::$suppressedSchedulerFrames[] = [
            'frame_id' => $frameId,
            'owner_fiber_id' => $currentFiber instanceof \Fiber ? \spl_object_id($currentFiber) : 0,
            'scheduler_active' => true,
            'io_wait_enabled' => $savedIoWait,
            'wait_dispatcher' => $savedDispatcher,
        ];
        self::$schedulerActive = false;
        self::$ioWaitEnabled = false;
        self::$waitDispatcher = null;

        $restored = false;
        return static function () use ($frameId, &$restored): void {
            if ($restored) {
                return;
            }
            $restored = true;

            $frameIndex = null;
            foreach (self::$suppressedSchedulerFrames as $index => $candidate) {
                if (($candidate['frame_id'] ?? 0) === $frameId) {
                    $frameIndex = $index;
                    break;
                }
            }
            if ($frameIndex === null) {
                return;
            }

            $frame = self::$suppressedSchedulerFrames[$frameIndex];
            $wasTopFrame = $frameIndex === \array_key_last(self::$suppressedSchedulerFrames);
            \array_splice(self::$suppressedSchedulerFrames, $frameIndex, 1);

            if (!$wasTopFrame) {
                // An outer request may be cancelled while a nested Fiber pool is
                // still suspended. Re-parent that pool to the removed frame's
                // scheduler so its later cleanup cannot resurrect a dead local
                // dispatcher.
                self::$suppressedSchedulerFrames[$frameIndex]['scheduler_active']
                    = (bool)($frame['scheduler_active'] ?? false);
                self::$suppressedSchedulerFrames[$frameIndex]['io_wait_enabled']
                    = (bool)($frame['io_wait_enabled'] ?? false);
                self::$suppressedSchedulerFrames[$frameIndex]['wait_dispatcher']
                    = $frame['wait_dispatcher'] ?? null;
                return;
            }

            self::$schedulerActive = (bool)($frame['scheduler_active'] ?? false);
            self::$ioWaitEnabled = (bool)($frame['io_wait_enabled'] ?? false);
            self::$waitDispatcher = $frame['wait_dispatcher'] ?? null;
        };
    }

    /**
     * Yield the current parent Fiber to the scheduler hidden by
     * suppressGlobalSchedulerMomentarily().
     *
     * Nested FiberTaskRunner instances use this checkpoint while their own
     * scheduler is active. For an HTTP request the hidden dispatcher belongs to
     * the WLS Worker, so every checkpoint lets the Worker flush SSE output,
     * service IPC and renew the request Fiber activity timestamp.
     */
    public static function yieldToSuppressedScheduler(): bool
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber || self::$suppressedSchedulerFrames === []) {
            return false;
        }

        $fiberId = \spl_object_id($fiber);
        $frame = null;
        for ($index = \count(self::$suppressedSchedulerFrames) - 1; $index >= 0; --$index) {
            $candidate = self::$suppressedSchedulerFrames[$index];
            if (($candidate['owner_fiber_id'] ?? 0) === $fiberId) {
                $frame = $candidate;
                break;
            }
        }
        if ($frame === null && \count(self::$suppressedSchedulerFrames) === 1) {
            $candidate = self::$suppressedSchedulerFrames[0];
            if (($candidate['owner_fiber_id'] ?? -1) === 0) {
                $frame = $candidate;
            }
        }
        if ($frame === null) {
            return false;
        }
        $dispatcher = $frame['wait_dispatcher'] ?? null;
        if (($frame['scheduler_active'] ?? false) !== true || !\is_callable($dispatcher)) {
            return false;
        }
        if (!self::prepareCurrentFiberForSuspend()) {
            return false;
        }
        $cancellationAction = self::consumeCancellationWait($fiber);
        if ($cancellationAction === 'throw') {
            throw new RequestExitException();
        }
        if ($cancellationAction === 'park') {
            self::suspendCurrentFiber();
            throw new RequestExitException();
        }

        $dispatcher('yield', ['fiber' => $fiber]);
        self::suspendCurrentFiber();

        return true;
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function runWithoutGlobalScheduler(callable $callback): mixed
    {
        $restore = self::suppressGlobalSchedulerMomentarily();

        try {
            return $callback();
        } finally {
            $restore();
        }
    }

    /**
     * 标记调度器已激活（由 WLS Server 模块在 Worker 启动时调用）
     */
    public static function enableScheduler(): void
    {
        self::$schedulerActive = true;
    }

    /**
     * 标记调度器已停用
     */
    public static function disableScheduler(): void
    {
        self::$schedulerActive = false;
        self::$ioWaitEnabled = false;
        self::$waitDispatcher = null;
    }

    /**
     * 调度器是否激活
     */
    public static function isSchedulerActive(): bool
    {
        return self::$schedulerActive;
    }

    /**
     * Enable Fiber socket readable/writable await when the active Worker loop
     * actually drives CoroutineRuntime::wait() (worker.php / worker_ssl.php).
     */
    public static function enableIoWait(): void
    {
        self::$ioWaitEnabled = true;
    }

    public static function disableIoWait(): void
    {
        self::$ioWaitEnabled = false;
    }

    public static function isIoWaitEnabled(): bool
    {
        return self::$ioWaitEnabled;
    }

    /**
     * Mark a request Fiber as being retired.
     *
     * The first call initializes the shared budget; later calls (one per
     * external throw or per tick retry) never reset it. That is what turns the
     * budget into a hard bound for an adversarial catch-all loop instead of a
     * per-throw allowance.
     */
    public static function markFiberCancelling(
        \Fiber $fiber,
        int $waitBudget = self::CANCELLATION_WAIT_BUDGET,
        int $throwBudget = self::CANCELLATION_THROW_BUDGET
    ): void {
        self::$cancellingFibers ??= FiberTeardown::registerStore(new \WeakMap());
        if (isset(self::$cancellingFibers[$fiber])) {
            return;
        }
        self::$cancellingFibers[$fiber] = [
            'remaining_waits' => \max(1, $waitBudget),
            'remaining_throws' => \max(1, $throwBudget),
            'hard_stopped' => false,
        ];
    }

    public static function unmarkFiberCancelling(\Fiber $fiber): void
    {
        if (self::$cancellingFibers !== null) {
            unset(self::$cancellingFibers[$fiber]);
        }
    }

    /**
     * Shared work (FPC single-flight build) must finish after the visitor
     * disconnects; otherwise the lock holder dies and followers 503.
     */
    public static function markFiberMustComplete(\Fiber $fiber): void
    {
        self::$mustCompleteFibers ??= FiberTeardown::registerStore(new \WeakMap());
        self::$mustCompleteFibers[$fiber] = true;
    }

    public static function unmarkFiberMustComplete(\Fiber $fiber): void
    {
        if (self::$mustCompleteFibers !== null) {
            unset(self::$mustCompleteFibers[$fiber]);
        }
    }

    public static function fiberMustComplete(\Fiber $fiber): bool
    {
        return self::$mustCompleteFibers !== null && isset(self::$mustCompleteFibers[$fiber]);
    }

    public static function isFiberCancelling(\Fiber $fiber): bool
    {
        return self::$cancellingFibers !== null && isset(self::$cancellingFibers[$fiber]);
    }

    /**
     * True once the shared wait/throw budget of a retirement is exhausted.
     *
     * Callers must stop throwing into such a Fiber: it is parked without a
     * waker and only the Worker drain (process exit) may reclaim it.
     */
    public static function isFiberCancellationHardStopped(\Fiber $fiber): bool
    {
        return self::$cancellingFibers !== null
            && (bool)(self::$cancellingFibers[$fiber]['hard_stopped'] ?? false);
    }

    /**
     * Account for one external cancellation throw.
     *
     * @return bool false when the Fiber is already hard-stopped (do not throw)
     */
    public static function beginCancellationThrow(\Fiber $fiber): bool
    {
        if (self::$cancellingFibers === null || !isset(self::$cancellingFibers[$fiber])) {
            return true;
        }
        $state = self::$cancellingFibers[$fiber];
        if ((bool)($state['hard_stopped'] ?? false)) {
            return false;
        }
        $remaining = (int)($state['remaining_throws'] ?? 0);
        if ($remaining <= 1) {
            $state['remaining_throws'] = 0;
            $state['hard_stopped'] = true;
        } else {
            $state['remaining_throws'] = $remaining - 1;
        }
        self::$cancellingFibers[$fiber] = $state;

        return true;
    }

    /**
     * Classify the current cooperative wait of a retiring Fiber.
     *
     * - none: not retiring, park normally.
     * - throw: budget left, throw RequestExitException instead of parking.
     * - park: budget exhausted (hard stop), park without a waker. The caller
     *   must not register a timer/IO waiter for this suspension.
     *
     * @return 'none'|'throw'|'park'
     */
    private static function consumeCancellationWait(\Fiber $fiber): string
    {
        if (self::fiberMustComplete($fiber)) {
            return 'none';
        }
        if (self::$cancellingFibers === null || !isset(self::$cancellingFibers[$fiber])) {
            return 'none';
        }
        $state = self::$cancellingFibers[$fiber];
        if ((bool)($state['hard_stopped'] ?? false)) {
            return 'park';
        }
        $remaining = (int)($state['remaining_waits'] ?? 0);
        if ($remaining <= 0) {
            $state['hard_stopped'] = true;
            self::$cancellingFibers[$fiber] = $state;

            return 'park';
        }
        $state['remaining_waits'] = $remaining - 1;
        self::$cancellingFibers[$fiber] = $state;

        return 'throw';
    }

    /**
     * Cooperative suspend for call sites that bypass dispatchWait() (for
     * example {@see \Weline\Framework\Php\FiberTaskRunner::yield()}).
     *
     * A retiring Fiber gets the same invariant as scheduler waits: throw while
     * the budget lasts, then park without a waker. A resumed hard-stopped Fiber
     * throws again instead of continuing as if nothing happened.
     */
    public static function suspendWithCancellation(mixed $value = null): mixed
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber) {
            return \Fiber::suspend($value);
        }
        $cancellationAction = self::consumeCancellationWait($fiber);
        if ($cancellationAction === 'throw') {
            throw new RequestExitException();
        }
        $resumed = \Fiber::suspend($value);
        if ($cancellationAction === 'park') {
            throw new RequestExitException();
        }

        return $resumed;
    }

    /**
     * Suspend the current Fiber until $stream is readable, or fall back to a
     * bounded stream_select when I/O await is unavailable.
     *
     * $syncWindowSec: poll synchronously for this long before suspending. Sub-millisecond
     * local RPCs then never yield; a yielded Fiber waits behind every other Fiber's
     * CPU slice on this Worker, which turns a 0.05 ms reply into hundreds of ms.
     *
     * @param resource $stream
     */
    public static function awaitReadable(mixed $stream, float $timeoutSec, float $syncWindowSec = 0.0): bool
    {
        return self::awaitSocket($stream, false, $timeoutSec, $syncWindowSec);
    }

    /**
     * Suspend the current Fiber until $stream is writable, or fall back to a
     * bounded stream_select when I/O await is unavailable.
     *
     * @param resource $stream
     */
    public static function awaitWritable(mixed $stream, float $timeoutSec, float $syncWindowSec = 0.0): bool
    {
        return self::awaitSocket($stream, true, $timeoutSec, $syncWindowSec);
    }

    /**
     * @param resource $stream
     */
    private static function awaitSocket(mixed $stream, bool $writable, float $timeoutSec, float $syncWindowSec = 0.0): bool
    {
        if (!\is_resource($stream)) {
            return false;
        }

        $timeoutSec = \max(0.0, $timeoutSec);
        if ($syncWindowSec > 0.0 && self::$schedulerActive && self::$ioWaitEnabled && \Fiber::getCurrent()) {
            $windowStartNs = \hrtime(true);
            if (self::selectOnce($stream, $writable, \min($syncWindowSec, $timeoutSec))) {
                return true;
            }
            $timeoutSec = \max(0.0, $timeoutSec - (\hrtime(true) - $windowStartNs) / 1_000_000_000);
        }
        // Core I/O must not autoload request tracing outside an already traced request.
        if (!\class_exists(TraceGate::class, false) || !TraceGate::isArmed()) {
            if (!self::$schedulerActive || !self::$ioWaitEnabled || !\Fiber::getCurrent()) {
                return self::selectOnce($stream, $writable, $timeoutSec);
            }
            if (!self::prepareCurrentFiberForSuspend()) {
                return self::selectOnce($stream, $writable, $timeoutSec);
            }
            self::dispatchWait($writable ? 'io_writable' : 'io_readable', [
                'stream' => $stream,
                'timeout' => $timeoutSec,
                'fiber' => \Fiber::getCurrent(),
            ]);
            $result = self::suspendCurrentFiber();

            return $result === true;
        }

        $startNs = \hrtime(true);
        $stages = [];
        $ioTiming = null;
        $stage = '';
        $mode = 'select';
        $outcome = 'not_ready';
        $exceptionClass = null;
        try {
            $useFiber = self::$schedulerActive && self::$ioWaitEnabled && \Fiber::getCurrent();
            if ($useFiber) {
                $mode = 'fiber';
                $stage = 'prepare';
                $stageStartNs = \hrtime(true);
                try {
                    $useFiber = self::prepareCurrentFiberForSuspend();
                } finally {
                    $stages['prepare'] = [$stageStartNs, \hrtime(true)];
                }
            }
            if (!$useFiber) {
                $mode = 'select';
                $stage = 'select';
                $stageStartNs = \hrtime(true);
                try {
                    $ready = self::selectOnce($stream, $writable, $timeoutSec);
                } finally {
                    $stages['select'] = [$stageStartNs, \hrtime(true)];
                }
                $outcome = $ready ? 'ready' : 'not_ready';

                return $ready;
            }

            $ioTiming = new \stdClass();
            $stage = 'dispatch';
            $stageStartNs = \hrtime(true);
            try {
                self::dispatchWait($writable ? 'io_writable' : 'io_readable', [
                    'stream' => $stream,
                    'timeout' => $timeoutSec,
                    'fiber' => \Fiber::getCurrent(),
                    'io_timing' => $ioTiming,
                ]);
            } finally {
                $stages['dispatch'] = [$stageStartNs, \hrtime(true)];
            }
            $stage = 'suspend';
            $stageStartNs = \hrtime(true);
            try {
                $result = self::suspendCurrentFiber();
            } finally {
                $stages['suspend'] = [$stageStartNs, \hrtime(true)];
            }
            $ready = $result === true;
            $outcome = $ready ? 'ready' : 'not_ready';

            return $ready;
        } catch (\Throwable $error) {
            $outcome = 'exception';
            $exceptionClass = $error::class;
            throw $error;
        } finally {
            $endNs = \hrtime(true);
            $durationMs = ($endNs - $startNs) / 1_000_000;
            if ($durationMs >= 10.0 || $exceptionClass !== null) {
                $meta = [
                    'direction' => $writable ? 'write' : 'read',
                    'mode' => $mode,
                    'timeout_sec' => $timeoutSec,
                    'result' => $outcome,
                    'exception_class' => $exceptionClass,
                    'failed_stage' => $exceptionClass === null ? null : $stage,
                    'start_monotonic_us' => \intdiv($startNs, 1000),
                    'end_monotonic_us' => \intdiv($endNs, 1000),
                    'measurement' => 'monotonic_wall',
                ];
                foreach (['prepare', 'dispatch', 'suspend', 'select'] as $name) {
                    $bounds = $stages[$name] ?? null;
                    $meta[$name . '_ms'] = $bounds === null ? null : \round(($bounds[1] - $bounds[0]) / 1_000_000, 3);
                    $meta[$name . '_start_monotonic_us'] = $bounds === null ? null : \intdiv($bounds[0], 1000);
                    $meta[$name . '_end_monotonic_us'] = $bounds === null ? null : \intdiv($bounds[1], 1000);
                }
                foreach ([
                    'registered', 'deadline', 'yield_return', 'after_resume_start',
                    'after_resume_end', 'guard_start', 'guard_end', 'collect_seen',
                    'first_poll_start', 'first_poll_end',
                    'resolved', 'before_resume_start', 'before_resume_end', 'resume_call',
                ] as $name) {
                    $stamp = $ioTiming->{$name . '_ns'} ?? null;
                    $meta['io_' . $name . '_monotonic_us'] = $stamp === null
                        ? null
                        : (int) \floor($stamp / 1000);
                }
                $meta['io_resolution'] = $ioTiming->resolution ?? null;
                try {
                    TraceGate::recordSpan('runtime.io.await_socket', $durationMs, 'runtime', null, $meta);
                } catch (\Throwable) {
                    // Observability must preserve the original await result or exception.
                }
            }
        }
    }

    /**
     * @param resource $stream
     */
    private static function selectOnce(mixed $stream, bool $writable, float $timeoutSec): bool
    {
        $read = $writable ? null : [$stream];
        $write = $writable ? [$stream] : null;
        $except = null;
        $sec = (int) $timeoutSec;
        $usec = (int) \round(($timeoutSec - $sec) * 1_000_000);
        if ($usec < 0) {
            $usec = 0;
        }
        if ($timeoutSec > 0.0 && $sec === 0 && $usec === 0) {
            $usec = 1;
        }

        $ready = @\stream_select($read, $write, $except, $sec, $usec);

        return $ready !== false && $ready > 0;
    }

    /**
     * 注入调度等待分发器，WLS 运行时优先直连调度器，避免为 sleep/yield 再走事件系统。
     *
     * @param null|callable(string, array): void $dispatcher
     */
    public static function setWaitDispatcher(?callable $dispatcher): void
    {
        self::$waitDispatcher = $dispatcher;
    }

    /**
     * 替代 \sleep()
     *
     * WLS 下挂起 Fiber 并注册定时器；FPM/CLI 下调用原生 sleep。
     */
    public static function sleep(int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if (!self::$schedulerActive || !\Fiber::getCurrent()) {
            self::fallbackNativeWait('sleep', $seconds);
            return;
        }
        if (!self::prepareCurrentFiberForSuspend()) {
            self::fallbackNativeWait('sleep', $seconds);
            return;
        }

        self::dispatchWait('sleep', ['seconds' => $seconds]);
        self::suspendCurrentFiber();
    }

    /**
     * 替代 \usleep()
     *
     * WLS 下挂起 Fiber 并注册定时器；FPM/CLI 下调用原生 usleep。
     */
    public static function usleep(int $microseconds): void
    {
        if ($microseconds <= 0) {
            return;
        }

        if (!self::$schedulerActive || !\Fiber::getCurrent()) {
            self::fallbackNativeWait('usleep', $microseconds);
            return;
        }
        if (!self::prepareCurrentFiberForSuspend()) {
            self::fallbackNativeWait('usleep', $microseconds);
            return;
        }

        self::dispatchWait('usleep', ['microseconds' => $microseconds]);
        self::suspendCurrentFiber();
    }

    /**
     * 向调度器派发等待请求
     */
    private static function dispatchWait(string $type, array $params): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber instanceof \Fiber) {
            $cancellationAction = self::consumeCancellationWait($fiber);
            if ($cancellationAction === 'throw') {
                throw new RequestExitException();
            }
            if ($cancellationAction === 'park') {
                // Hard stop: no waker is registered, so this Fiber can only
                // run again if something explicitly resumes it. A resumed
                // hard-stopped Fiber must not continue as a normal request.
                self::suspendCurrentFiber();
                throw new RequestExitException();
            }
        }

        if (\is_callable(self::$waitDispatcher)) {
            (self::$waitDispatcher)($type, $params);
            return;
        }

        /** @var EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(EventsManager::class);
        $eventData = [
            'data' => \array_merge(['type' => $type, 'fiber' => \Fiber::getCurrent()], $params),
        ];
        $eventsManager->dispatch('Weline_Framework::scheduler::wait', $eventData);
    }

    /**
     * 让出控制权给其他 Fiber（I/O 让步）
     *
     * 在长连接场景中，每次发送数据后调用此方法让出控制权，
     * 使 Worker 可以处理其他请求，避免一个长连接独占整个 Worker。
     *
     * WLS 下挂起当前 Fiber 并注册 0 延迟定时器，下一轮事件循环自动 resume；
     * FPM/CLI 下无操作（因为没有其他 Fiber 需要处理）。
     */
    /**
     * Worker loops report whether foreground requests are in flight. Background
     * Fibers (warmup / keep-warm renders) then park at yield points instead of
     * round-robining with requests, bounded by $maxParkMs per yield.
     *
     * @param null|callable(): bool $probe
     */
    public static function setForegroundBusyProbe(?callable $probe, int $maxParkMs = 500): void
    {
        self::$foregroundBusyProbe = $probe;
        self::$backgroundMaxParkMs = \max(1, $maxParkMs);
    }

    public static function markCurrentFiberBackground(): void
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber) {
            return;
        }
        self::$backgroundFibers ??= FiberTeardown::registerStore(new \WeakMap());
        self::$backgroundFibers[$fiber] = true;
    }

    public static function isCurrentFiberBackground(): bool
    {
        $fiber = \Fiber::getCurrent();

        return $fiber instanceof \Fiber && isset(self::$backgroundFibers[$fiber]);
    }

    /** @return bool true when the Fiber already yielded while parked */
    private static function parkBackgroundFiberWhileForegroundBusy(): bool
    {
        $probe = self::$foregroundBusyProbe;
        if ($probe === null || !self::isCurrentFiberBackground()) {
            return false;
        }
        $parked = false;
        $deadlineNs = \hrtime(true) + self::$backgroundMaxParkMs * 1_000_000;
        while (\hrtime(true) < $deadlineNs) {
            try {
                if (!$probe()) {
                    break;
                }
            } catch (\Throwable) {
                break;
            }
            self::yieldDelay(self::BACKGROUND_PARK_SLICE_MS);
            $parked = true;
        }

        return $parked;
    }

    /**
     * 时间预算式协作让出（WLS 请求 Fiber 内的长任务用）。
     *
     * PHP Fiber 是协作式、不可抢占：渲染 / 查询 / hook 这类长任务如果不主动让出，
     * 同一个 Worker 内其它已准入的请求 Fiber 一个都推进不了（head-of-line blocking），
     * 最终表现为上游读超时 → 502/504 → 503。
     *
     * - 无调度器（FPM / CLI）或当前不在 Fiber 内：立即返回，零行为变化。
     * - 同一 Fiber 内每 $sliceMs 毫秒最多让出一次；其余调用只做一次 hrtime 比较。
     *
     * 这是 WLS 请求路径的**必需行为**，不提供关闭开关：PHP Fiber 协作式、不可抢占，
     * 关掉就等于允许单个慢页把同 Worker 其它请求饿到上游超时（502/504→503）。
     */
    public static function cooperate(int $sliceMs = 8): void
    {
        if (!self::$schedulerActive) {
            return;
        }
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return;
        }
        // 防重入：yield() 内部的 dispatchWait 可能再次派发事件，事件派发又会调用本方法。
        if (self::$cooperateDepth > 0) {
            return;
        }
        $now = \hrtime(true);
        self::$cooperateNextAtNs ??= FiberTeardown::registerStore(new \WeakMap());
        $nextAt = self::$cooperateNextAtNs[$fiber] ?? 0;
        if ($now < $nextAt) {
            return;
        }
        self::$cooperateNextAtNs[$fiber] = $now + \max(1, $sliceMs) * 1_000_000;
        ++self::$cooperateDepth;
        try {
            self::yield();
        } finally {
            --self::$cooperateDepth;
        }
    }

    public static function yield(): void
    {
        // A generator may temporarily return from a nested local Fiber pool to
        // its HTTP/SSE caller while that pool's dispatcher is still installed
        // process-wide. In that window the current request Fiber must yield to
        // the scheduler frame it owns, not to the nested child's dispatcher.
        if (self::yieldToSuppressedScheduler()) {
            return;
        }
        if (!self::$schedulerActive || !\Fiber::getCurrent()) {
            return;
        }
        if (self::parkBackgroundFiberWhileForegroundBusy()) {
            return;
        }
        if (!self::prepareCurrentFiberForSuspend()) {
            return;
        }

        if (!\class_exists(TraceGate::class, false) || !TraceGate::isArmed()) {
            self::dispatchWait('yield', []);
            self::suspendCurrentFiber();
            return;
        }
        $startNs = \hrtime(true);
        self::dispatchWait('yield', []);
        self::suspendCurrentFiber();
        $durationMs = (\hrtime(true) - $startNs) / 1_000_000;
        if ($durationMs >= 5.0) {
            try {
                TraceGate::recordSpan('runtime.yield.wait', $durationMs, 'runtime');
            } catch (\Throwable) {
                // Observability must not change yield semantics.
            }
        }
    }

    /**
     * 让出控制权并注册延迟定时器（用于限速场景）
     *
     * @param int $milliseconds 延迟毫秒数
     */
    public static function yieldDelay(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            self::yield();
            return;
        }

        if (!self::$schedulerActive || !\Fiber::getCurrent()) {
            self::fallbackNativeWait('usleep', $milliseconds * 1000);
            return;
        }
        if (!self::prepareCurrentFiberForSuspend()) {
            self::fallbackNativeWait('usleep', $milliseconds * 1000);
            return;
        }

        self::dispatchWait('yield_delay', ['milliseconds' => $milliseconds]);
        self::suspendCurrentFiber();
    }

    private static function prepareCurrentFiberForSuspend(): bool
    {
        if (!Runtime::isPersistent()) {
            return true;
        }

        return FiberOutputBuffer::flushBeforeYield();
    }

    /**
     * CLI/FPM 可回落原生等待。WLS 请求 Fiber 禁止原生 sleep/usleep：
     * 那会钉死 Worker 事件循环。调度器被 nested runner 藏起时先把 Fiber 交还 WLS。
     */
    private static function fallbackNativeWait(string $kind, int $amount): void
    {
        if (Runtime::isPersistent() && \Fiber::getCurrent() instanceof \Fiber) {
            self::yieldToSuppressedScheduler();
            throw new \RuntimeException(
                'WLS request Fiber cannot fall back to native ' . $kind
                . '; scheduler inactive or Fiber suspend prepare failed'
            );
        }
        if ($kind === 'sleep') {
            \sleep($amount);
            return;
        }
        \usleep($amount);
    }

    private static ?\WeakMap $editorCanvasSuspendSites = null;

    /**
     * The only Fiber::suspend() primitive of this class.
     *
     * Every caller inside SchedulerSystem runs consumeCancellationWait()
     * first (directly or through dispatchWait()/yieldToSuppressedScheduler()),
     * so a retiring Fiber never parks here with a waker: the wait either
     * throws RequestExitException or parks without registering one.
     */
    private static function suspendCurrentFiber(): mixed
    {
        self::rememberEditorCanvasSuspendSite();
        try {
            return \Fiber::suspend();
        } catch (\FiberError $e) {
            if (\str_contains($e->getMessage(), 'force-closed fiber')) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * 编辑器画布请求如果挂起后没有定时器或 I/O 等待者，Worker 会把它叫醒。
     * 这里留下挂起时的调用栈，方便对上是哪一次 yield / await 弄丢了唤醒。
     */
    private static function rememberEditorCanvasSuspendSite(): void
    {
        $fiber = \Fiber::getCurrent();
        if (!$fiber instanceof \Fiber) {
            return;
        }
        $uri = \Weline\Framework\Http\RequestUri::current();
        if ($uri === '' || !\str_contains($uri, 'shell=theme-editor')) {
            return;
        }
        $frames = [];
        foreach (\debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 10) as $frame) {
            $file = (string)($frame['file'] ?? '');
            if ($file === '' || \str_contains($file, 'SchedulerSystem.php')) {
                continue;
            }
            $frames[] = \basename($file) . ':' . (int)($frame['line'] ?? 0) . ' ' . (string)($frame['function'] ?? '');
            if (\count($frames) >= 4) {
                break;
            }
        }
        self::$editorCanvasSuspendSites ??= FiberTeardown::registerStore(new \WeakMap());
        self::$editorCanvasSuspendSites[$fiber] = [
            'uri' => \substr($uri, 0, 180),
            'frames' => $frames,
            'at' => \date('H:i:s'),
        ];
    }

    /**
     * @return array{uri:string,frames:list<string>,at:string}|null
     */
    public static function editorCanvasSuspendSite(\Fiber $fiber): ?array
    {
        if (self::$editorCanvasSuspendSites === null || !isset(self::$editorCanvasSuspendSites[$fiber])) {
            return null;
        }
        $site = self::$editorCanvasSuspendSites[$fiber];

        return \is_array($site) ? $site : null;
    }
}
