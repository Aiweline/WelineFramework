<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RequestExitException;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\WlsFiberContext;
use Weline\Server\Service\WorkerResponseMemoryGuard;

require_once BP . 'app/code/Weline/Server/bin/worker_runtime_common.php';

/**
 * Request Fiber retirement: destroy must mean destroy, and an incomplete
 * cancel must retain the Fiber for a later retry instead of force-closing it.
 */
final class WorkerRequestFiberTeardownTest extends TestCase
{
    protected function setUp(): void
    {
        Runtime::setMode('wls');
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
    }

    protected function tearDown(): void
    {
        if (\function_exists('wlsClearPendingFiberRetirements')) {
            wlsClearPendingFiberRetirements();
        }
        WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
        WorkerResponseMemoryGuard::clearIncompleteRequestFiberCancelStreak();
        RequestContext::cleanup();
        Context::leave();
        Runtime::resetModeCache();
        parent::tearDown();
    }

    public function testIncompleteRetirementKeepsFiberAliveAndRegisteredForRetry(): void
    {
        $ignoredCancels = 16;
        $fiber = new \Fiber(static function () use (&$ignoredCancels): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            try {
                while (true) {
                    try {
                        \Fiber::suspend();
                    } catch (RequestExitException) {
                        if ($ignoredCancels-- <= 0) {
                            return;
                        }
                    }
                }
            } finally {
                RequestContext::cleanup();
                Context::leave();
            }
        });
        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        self::assertFalse(wlsRetireRequestFiber($fiber, $snapshot, 'unit_test_incomplete_retire'));
        $weak = \WeakReference::create($fiber);
        // Drop the only local strong reference: the retirement ledger must be
        // the keeper, otherwise the incomplete Fiber is force-closed here.
        unset($fiber);
        $retained = $weak->get();
        self::assertInstanceOf(\Fiber::class, $retained);
        self::assertFalse($retained->isTerminated());
        self::assertTrue(wlsHasPendingFiberRetirement($retained));

        self::assertSame(1, wlsDrainPendingFiberRetirements());
        self::assertTrue($retained->isTerminated());
        self::assertFalse(wlsHasPendingFiberRetirement($retained));
        self::assertFalse(
            \Weline\Framework\Runtime\FiberTeardown::hasRetainedKey($retained),
            'Drained retirement must run full teardown, not just drop the ledger entry.'
        );
    }

    public function testRetirementRunsFinallyAndTerminatesFiber(): void
    {
        $finallyCalls = 0;
        $fiber = new \Fiber(static function () use (&$finallyCalls): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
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

        self::assertTrue(wlsRetireRequestFiber($fiber, $snapshot, 'unit_test_retire'));
        self::assertTrue($fiber->isTerminated());
        self::assertSame(1, $finallyCalls);
        self::assertFalse(wlsHasPendingFiberRetirement($fiber));
    }

    public function testRetiringFiberCannotWriteBoundaryResult(): void
    {
        $fiber = $this->createStubbornCancelFiber();
        self::assertNull($fiber->start());
        $snapshot = WlsFiberContext::captureForFiber($fiber);

        self::assertTrue(wlsFiberBoundaryResultWritable($fiber));
        self::assertFalse(wlsRetireRequestFiber($fiber, $snapshot, 'unit_test_retiring_guard'));
        self::assertTrue(wlsIsFiberRetiring($fiber));
        self::assertFalse(wlsFiberBoundaryResultWritable($fiber));
    }

    public function testCancelPathForgetsBoundaryResultSoConnIdReuseCannotSeeIt(): void
    {
        $results = [
            7 => ['failure' => new \RuntimeException('cancelled request')],
            8 => ['request_exit' => true, 'exit_code' => 0],
        ];

        wlsForgetFiberBoundaryResult($results, 7);

        self::assertArrayNotHasKey(7, $results);
        self::assertSame(['request_exit' => true, 'exit_code' => 0], $results[8]);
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
