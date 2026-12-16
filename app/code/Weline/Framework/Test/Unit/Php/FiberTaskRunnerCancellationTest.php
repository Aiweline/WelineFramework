<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Php;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Php\FiberTaskRunner;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Framework\Runtime\SchedulerSystem;

/**
 * FiberTaskRunner::yield() suspends directly (no SchedulerSystem.wait
 * dispatcher). A request Fiber being retired must not park there: the WLS
 * scheduler has no waker for a local-pool suspend, so the retirement would
 * never see the Fiber again. The guard converts that suspend into the
 * cancellation throw while the budget lasts, and parks without a waker after
 * the hard stop.
 */
final class FiberTaskRunnerCancellationTest extends TestCase
{
    protected function tearDown(): void
    {
        SchedulerSystem::disableScheduler();
        SchedulerSystem::setWaitDispatcher(null);
        parent::tearDown();
    }

    public function testYieldThrowsCancellationInsteadOfSuspendingWhileFiberIsRetiring(): void
    {
        $fiber = new \Fiber(static function (): void {
            FiberTaskRunner::yield('progress');
        });
        SchedulerSystem::markFiberCancelling($fiber);

        try {
            $fiber->start();
            self::fail('A retiring Fiber must not suspend in FiberTaskRunner::yield().');
        } catch (RequestExitException) {
            self::assertTrue($fiber->isTerminated());
        } finally {
            SchedulerSystem::unmarkFiberCancelling($fiber);
        }
    }

    public function testYieldParksWithoutThrowingAgainAfterCancellationBudgetIsExhausted(): void
    {
        $caught = 0;
        $fiber = new \Fiber(static function () use (&$caught): void {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    FiberTaskRunner::yield();
                } catch (RequestExitException) {
                    ++$caught;
                }
            }
        });
        SchedulerSystem::markFiberCancelling($fiber, 1);

        try {
            $fiber->start();

            self::assertSame(1, $caught, 'Exactly one wait is converted before the hard stop.');
            self::assertTrue($fiber->isSuspended());
            self::assertTrue(SchedulerSystem::isFiberCancellationHardStopped($fiber));
        } finally {
            SchedulerSystem::unmarkFiberCancelling($fiber);
        }
    }
}
