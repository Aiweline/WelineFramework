<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\WlsFiberContext;
use Weline\Framework\Session\SessionFactory;
use Weline\Server\Service\WorkerResponseMemoryGuard;

require_once BP . 'app/code/Weline/Server/bin/worker_runtime_common.php';

final class WorkerRequestFiberCancellationTest extends TestCase
{
    protected function setUp(): void
    {
        Runtime::setMode('wls');
        SessionFactory::resetAll();
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
    }

    protected function tearDown(): void
    {
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
        RequestContext::cleanup();
        Context::leave();
        SessionFactory::resetAll();
        Runtime::resetModeCache();
        parent::tearDown();
    }

    public function testMustCompleteBuilderIsNotRetiredOnVisitorDisconnect(): void
    {
        $fiber = new \Fiber(static function (): void {
            \Fiber::suspend();
        });
        self::assertNull($fiber->start());
        \Weline\Framework\Runtime\SchedulerSystem::markFiberMustComplete($fiber);
        try {
            self::assertFalse(
                wlsRetireRequestFiber($fiber, null, 'connection_closed'),
                'FPC lock holder must keep running after the visitor disconnects'
            );
            self::assertFalse($fiber->isTerminated());
            self::assertTrue($fiber->isSuspended());
        } finally {
            \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberMustComplete($fiber);
        }
    }

    public function testCancellationUnwindsFiberFinallyBeforeScopeIsDiscarded(): void
    {
        Context::enter(new Context(['meta' => ['id' => 'main']]));
        $finallyCalls = 0;
        $fiber = new \Fiber(static function () use (&$finallyCalls): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            RequestContext::set('sentinel', 'fiber-a');
            try {
                \Fiber::suspend();
            } finally {
                ++$finallyCalls;
                RequestContext::cleanup();
                Context::leave();
            }
        });

        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        self::assertTrue(wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test'));
        self::assertTrue($fiber->isTerminated());
        self::assertSame(1, $finallyCalls);
        self::assertSame('main', Context::current()->get('meta.id'));
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        self::assertSame(0, WorkerResponseMemoryGuard::incompleteRequestFiberCancelStreak());
    }

    public function testCancellationThatSuspendsOnceCompletesOnRetryThrow(): void
    {
        $fiber = new \Fiber(static function (): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                \Fiber::suspend();
            } catch (RequestExitException) {
                \Fiber::suspend();
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });

        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        self::assertTrue(wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_retry'));
        self::assertTrue($fiber->isTerminated());
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        self::assertSame(0, WorkerResponseMemoryGuard::incompleteRequestFiberCancelStreak());
    }

    public function testCancellationCompletesAcrossMultipleCleanupSuspensions(): void
    {
        $remainingCleanupSuspensions = 6;
        $finallyCalls = 0;
        $fiber = new \Fiber(static function () use (&$remainingCleanupSuspensions, &$finallyCalls): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                while ($remainingCleanupSuspensions > 0) {
                    try {
                        \Fiber::suspend();
                    } catch (RequestExitException) {
                        --$remainingCleanupSuspensions;
                    }
                }
            } finally {
                ++$finallyCalls;
                RequestContext::cleanup();
                Context::leave();
            }
        });

        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        self::assertTrue(wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_cleanup_chain'));
        self::assertTrue($fiber->isTerminated());
        self::assertSame(0, $remainingCleanupSuspensions);
        self::assertSame(1, $finallyCalls);
        self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
        self::assertSame(0, WorkerResponseMemoryGuard::incompleteRequestFiberCancelStreak());
    }

    public function testCaptureFailureWithSchedulerClearsFiberAndReturnsNull(): void
    {
        $fiber = new \Fiber(static function (): void {
            // Suspended without an owned Context → captureForFiber must fail.
            \Fiber::suspend();
        });
        self::assertNull($fiber->start());

        $scheduler = new \Weline\Server\Scheduler\FiberScheduler();
        $scheduler->registerFiber();
        self::assertSame(1, $scheduler->getActiveFiberCount());

        $context = wlsCaptureSuspendedRequestFiberOrQuarantine($fiber, $scheduler);

        self::assertNull($context);
        self::assertSame(0, $scheduler->getActiveFiberCount());
        self::assertSame(
            'request_fiber_initial_capture_failure',
            WorkerResponseMemoryGuard::consumeDrainAfterResponseReason(),
        );
    }

    public function testCancellationBudgetOutlastsCleanupThatSwallowsMoreThanTheThrowLimit(): void
    {
        $cleanupWaits = 40; // More than the 16 external throws of one retirement.
        $swallowed = 0;
        $fiber = new \Fiber(static function () use ($cleanupWaits, &$swallowed): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                for ($remaining = $cleanupWaits; $remaining > 0; $remaining--) {
                    try {
                        \Weline\Framework\Runtime\SchedulerSystem::yield();
                    } catch (RequestExitException) {
                        ++$swallowed;
                    }
                }
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });

        \Weline\Framework\Runtime\SchedulerSystem::enableScheduler();
        \Weline\Framework\Runtime\SchedulerSystem::setWaitDispatcher(static function (): void {
        });
        try {
            self::assertNull($fiber->start());
            self::assertTrue($fiber->isSuspended());
            $snapshot = WlsFiberContext::captureForFiber($fiber);

            self::assertTrue(
                wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_cancel_budget')
            );
            self::assertTrue($fiber->isTerminated());
            self::assertSame($cleanupWaits, $swallowed);
            self::assertFalse(\Weline\Framework\Runtime\SchedulerSystem::isFiberCancelling($fiber));
        } finally {
            \Weline\Framework\Runtime\SchedulerSystem::disableScheduler();
            \Weline\Framework\Runtime\SchedulerSystem::setWaitDispatcher(null);
        }
    }

    public function testStubbornIncompleteCancelDefersQuarantineUntilStreakThreshold(): void
    {
        $threshold = WorkerResponseMemoryGuard::INCOMPLETE_REQUEST_FIBER_CANCEL_QUARANTINE_STREAK;
        $fiber = $this->createStubbornCancelFiber();
        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        for ($i = 1; $i < $threshold; $i++) {
            self::assertFalse(
                wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_incomplete_' . $i)
            );
            self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());
            self::assertSame($i, WorkerResponseMemoryGuard::incompleteRequestFiberCancelStreak());
            self::assertFalse($fiber->isTerminated());
            self::assertTrue($fiber->isSuspended());
        }

        self::assertFalse(
            wlsUnwindRequestFiberForCancellation($fiber, $snapshot, 'unit_test_incomplete_final')
        );
        self::assertSame(
            'request_fiber_cancel_incomplete',
            WorkerResponseMemoryGuard::consumeDrainAfterResponseReason(),
        );
        self::assertSame($threshold, WorkerResponseMemoryGuard::incompleteRequestFiberCancelStreak());
    }

    public function testRequestEnterAndLeaveNeverCleanMainContextFallback(): void
    {
        Context::enter(new Context(['meta' => ['id' => 'main']]));
        RequestContext::set('main-sentinel', 'preserved');

        $fiber = new \Fiber(static function (): array {
            wlsFiberRequestContextEnter(null, 'connection-7');
            $inside = [
                'context_id' => Context::current()->get('meta.id'),
                'connection_id' => RequestContext::getConnectionId(),
            ];
            wlsFiberRequestContextLeave();

            return $inside;
        });

        self::assertNull($fiber->start());
        self::assertTrue($fiber->isTerminated());
        $inside = $fiber->getReturn();
        self::assertIsString($inside['context_id']);
        self::assertNotSame('', $inside['context_id']);
        self::assertSame('connection-7', $inside['connection_id']);
        self::assertSame('preserved', RequestContext::get('main-sentinel'));
        self::assertSame('main', Context::current()->get('meta.id'));
    }

    public function testLeaveAfterRuntimeContextLeaveDoesNotFallBackToMainCleanup(): void
    {
        Context::enter(new Context(['meta' => ['id' => 'main']]));
        RequestContext::set('main-sentinel', 'preserved');

        $fiber = new \Fiber(static function (): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            RequestContext::set('fiber-sentinel', 'request-only');
            Context::leave();
            wlsFiberRequestContextLeave();
        });

        self::assertNull($fiber->start());
        self::assertTrue($fiber->isTerminated());
        self::assertSame('preserved', RequestContext::get('main-sentinel'));
        self::assertSame('main', Context::current()->get('meta.id'));
    }

    public function testWorkerRequestLeaveReleasesCurrentFiberSessionScope(): void
    {
        $factory = SessionFactory::getInstance();
        $fiber = new \Fiber(static function () use ($factory): int {
            wlsFiberRequestContextEnter(null, 'session-cleanup');
            $factory->createSession();
            self::assertSame(1, $factory->getFiberRequestScopeCount());

            wlsFiberRequestContextLeave();

            return $factory->getFiberRequestScopeCount();
        });

        self::assertNull($fiber->start());
        self::assertTrue($fiber->isTerminated());
        self::assertSame(0, $fiber->getReturn());
    }

    public function testAdversarialCatchAllLoopIsHardStoppedAndQuarantinedWithoutForceClose(): void
    {
        $caught = 0;
        $dispatched = 0;
        $fiber = new \Fiber(static function () use (&$caught): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                while (true) {
                    try {
                        \Weline\Framework\Runtime\SchedulerSystem::yield();
                    } catch (RequestExitException) {
                        ++$caught;
                    }
                }
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });

        \Weline\Framework\Runtime\SchedulerSystem::enableScheduler();
        \Weline\Framework\Runtime\SchedulerSystem::setWaitDispatcher(
            static function () use (&$dispatched): void {
                ++$dispatched;
            }
        );
        try {
            self::assertNull($fiber->start());
            self::assertSame(1, $dispatched, 'Only the initial park registers a waker.');
            $snapshot = WlsFiberContext::captureForFiber($fiber);

            self::assertFalse(wlsRetireRequestFiber($fiber, $snapshot, 'unit_test_adversarial'));
            self::assertFalse($fiber->isTerminated());
            self::assertTrue(\Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($fiber));
            self::assertSame(
                'request_fiber_cancel_exhausted',
                WorkerResponseMemoryGuard::consumeDrainAfterResponseReason(),
            );
            self::assertLessThanOrEqual(
                \Weline\Framework\Runtime\SchedulerSystem::CANCELLATION_WAIT_BUDGET + 2,
                $caught,
                'The catch-all loop is bounded by the cancellation wait budget.',
            );
            self::assertSame(1, $dispatched, 'A hard-stopped wait must not register another waker.');
            self::assertTrue(wlsIsFiberRetiring($fiber));

            $caughtBeforeDrain = $caught;
            self::assertSame(0, wlsDrainPendingFiberRetirements());
            self::assertSame(
                $caughtBeforeDrain,
                $caught,
                'A hard-stopped Fiber must never be thrown into again.',
            );
            self::assertNull(WorkerResponseMemoryGuard::consumeDrainAfterResponseReason());

            // Regression: retrying retirement on a hard-stopped Fiber must be
            // a silent no-op. Re-emitting drain on every tick used to reset
            // drainStartTime and keep the Worker alive with its listener closed.
            self::assertFalse(wlsRetireRequestFiber($fiber, $snapshot, 'unit_test_adversarial_retry'));
            self::assertSame($caughtBeforeDrain, $caught);
            self::assertNull(
                WorkerResponseMemoryGuard::consumeDrainAfterResponseReason(),
                'Hard-stopped retirement retry must not re-request drain.',
            );
        } finally {
            \Weline\Framework\Runtime\SchedulerSystem::disableScheduler();
            \Weline\Framework\Runtime\SchedulerSystem::setWaitDispatcher(null);
            \Weline\Framework\Runtime\SchedulerSystem::unmarkFiberCancelling($fiber);
            wlsClearPendingFiberRetirements();
        }
    }

    public function testRequestExitControlFlowIsNeverSwallowedByRuntimeOrWidgets(): void
    {
        $runtimeSource = (string)\file_get_contents(BP . 'app/code/Weline/Server/Runtime/WlsRuntime.php');
        self::assertStringContainsString(
            'RequestExitException::findInChain($e)',
            $runtimeSource,
            'WlsRuntime must rethrow RequestExitException instead of logging a fake request error.'
        );
        self::assertMatchesRegularExpression(
            '/catch \(\\\\Throwable \$e\) \{\s*\/\/.*?\s*\$requestExit = \\\\Weline\\\\Framework\\\\Runtime\\\\RequestExitException::findInChain\(\$e\);\s*if \(\$requestExit !== null\) \{\s*throw \$requestExit;\s*\}/s',
            $runtimeSource
        );

        $widgetSource = (string)\file_get_contents(BP . 'app/code/Weline/Widget/Taglib/Widget.php');
        self::assertMatchesRegularExpression(
            "/self::rethrowRequestExit\(\\\$e\);\s*w_log_error\('Widget runtime inline 渲染错误/",
            $widgetSource
        );
        self::assertMatchesRegularExpression(
            '/self::rethrowRequestExit\(\$e\);\s*w_log_error\("Widget 标签渲染错误/',
            $widgetSource
        );

        foreach (['worker.php', 'worker_ssl.php'] as $workerFile) {
            $workerSource = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/' . $workerFile);
            self::assertGreaterThanOrEqual(
                2,
                \substr_count($workerSource, 'RequestExitException::findInChain('),
                $workerFile . ' must rethrow RequestExitException from handleRequest catches instead of logging a fake error/500.'
            );
        }
    }

    private function createStubbornCancelFiber(): \Fiber
    {
        return new \Fiber(static function (): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                while (true) {
                    try {
                        \Fiber::suspend();
                    } catch (RequestExitException) {
                        // Ignore cancel and re-suspend so multi-throw cannot finish.
                    }
                }
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });
    }
}
