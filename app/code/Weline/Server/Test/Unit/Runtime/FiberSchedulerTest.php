<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Server\Scheduler\FiberScheduler;

final class FiberSchedulerTest extends TestCase
{
    public function testTickInvokesAfterResumeForEachExpiredFiber(): void
    {
        $scheduler = new FiberScheduler();
        $events = [];

        $fiberA = new \Fiber(static function (): void {
            \Fiber::suspend('a');
        });
        $fiberB = new \Fiber(static function (): void {
            \Fiber::suspend('b');
        });

        $fiberA->start();
        $fiberB->start();

        $scheduler->addYieldTimer($fiberA);
        $scheduler->addYieldTimer($fiberB);
        \usleep(50);

        $scheduler->tick(
            static function (\Fiber $fiber) use (&$events): void {
                $events[] = 'before:' . \spl_object_id($fiber);
            },
            null,
            static function (\Fiber $fiber) use (&$events): void {
                $events[] = 'after:' . \spl_object_id($fiber);
            }
        );

        self::assertSame([
            'before:' . \spl_object_id($fiberA),
            'after:' . \spl_object_id($fiberA),
            'before:' . \spl_object_id($fiberB),
            'after:' . \spl_object_id($fiberB),
        ], $events);
        self::assertTrue($fiberA->isTerminated());
        self::assertTrue($fiberB->isTerminated());
    }

    public function testTickReportsBeforeResumeFailureToOwningWorkerCallback(): void
    {
        $scheduler = new FiberScheduler();
        $fiber = new \Fiber(static fn (): mixed => \Fiber::suspend('waiting'));
        self::assertSame('waiting', $fiber->start());
        $scheduler->addYieldTimer($fiber);
        \usleep(50);

        $reportedFiber = null;
        $reportedFailure = null;
        $scheduler->tick(
            static fn () => throw new \RuntimeException('restore failed'),
            null,
            null,
            static function (\Fiber $failedFiber, \Throwable $failure) use (
                &$reportedFiber,
                &$reportedFailure,
            ): void {
                $reportedFiber = $failedFiber;
                $reportedFailure = $failure;
            },
        );

        self::assertSame($fiber, $reportedFiber);
        self::assertInstanceOf(\RuntimeException::class, $reportedFailure);
        self::assertSame('restore failed', $reportedFailure->getMessage());
        self::assertTrue($fiber->isSuspended());

        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
    }

    public function testFiberIndexTracksOnlyOwnedTimersAndIoWaiters(): void
    {
        $scheduler = new FiberScheduler();
        $fiberA = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiberB = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiberA->start();
        $fiberB->start();

        self::assertFalse($scheduler->hasWaker($fiberA));
        $scheduler->addSleepTimer($fiberA, 60);
        self::assertTrue($scheduler->hasWaker($fiberA));
        self::assertFalse($scheduler->hasWaker($fiberB));

        $scheduler->cancelTimersForFiber($fiberA);
        self::assertFalse($scheduler->hasWaker($fiberA));
        self::assertFalse($scheduler->hasPendingTimers());
    }

    public function testIoWaiterIndexRejectsSharedStreamButAllowsSameFiberRearm(): void
    {
        $scheduler = new FiberScheduler();
        [$reader, $writer] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $fiberA = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiberB = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiberA->start();
        $fiberB->start();
        try {
            $scheduler->addReadableWaiter($fiberA, $reader, 60);
            self::assertTrue($scheduler->hasWaker($fiberA));

            $thrown = null;
            try {
                $scheduler->addReadableWaiter($fiberB, $reader, 60);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(\RuntimeException::class, $thrown);
            self::assertSame('Duplicate I/O waiter on shared stream', $thrown->getMessage());

            $scheduler->addReadableWaiter($fiberA, $reader, 60);
            $waiters = (new \ReflectionProperty($scheduler, 'ioWaiters'))->getValue($scheduler);
            self::assertCount(1, $waiters);

            $scheduler->cancelTimersForFiber($fiberA);
            self::assertFalse($scheduler->hasWaker($fiberA));
            self::assertFalse($scheduler->hasPendingIoWaiters());
            // The stream index is released together with the waiter.
            $scheduler->addReadableWaiter($fiberB, $reader, 60);
            self::assertTrue($scheduler->hasWaker($fiberB));
        } finally {
            \fclose($reader);
            \fclose($writer);
        }
    }

    public function testCollectAndMarkIoWaitersDeduplicateByResourceId(): void
    {
        $scheduler = new FiberScheduler();
        [$reader, $writer] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $fiber = new \Fiber(static function ($stream): string {
            $ready = \Fiber::suspend();
            return $ready ? \fread($stream, 4) : 'timeout';
        });
        $fiber->start($reader);
        try {
            $scheduler->addReadableWaiter($fiber, $reader, 60);
            $read = [$reader];
            $write = [];
            $scheduler->collectIoWaitStreams($read, $write);
            self::assertSame([$reader], $read);

            self::assertSame(4, \fwrite($writer, 'ping'));
            $scheduler->markIoReady([$reader], []);
            $scheduler->tick();
            self::assertTrue($fiber->isTerminated());
            self::assertSame('ping', $fiber->getReturn());
            self::assertFalse($scheduler->hasPendingIoWaiters());
        } finally {
            \fclose($reader);
            \fclose($writer);
        }
    }

    public function testClosedStreamWaiterStillResolvesWithFalse(): void
    {
        $scheduler = new FiberScheduler();
        $stream = \fopen('php://memory', 'r');
        self::assertIsResource($stream);
        $fiber = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiber->start();
        $scheduler->addReadableWaiter($fiber, $stream, 60);
        \fclose($stream);

        $scheduler->markIoReady([], []);
        $scheduler->tick();
        self::assertTrue($fiber->isTerminated());
        self::assertFalse($fiber->getReturn());
        self::assertFalse($scheduler->hasPendingIoWaiters());
    }
}
