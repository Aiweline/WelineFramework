<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Server\Runtime\WorkerFiberContextTracker;

/**
 * The WLS concurrency provider must count only Fibers that can still observe
 * process-level state. A terminated Fiber is awaiting teardown; counting it
 * would permanently block cache compaction and deferred native ob-layer
 * reclaim (the dying Fiber cannot observe anything).
 */
final class WorkerFiberContextTrackerObservableCountTest extends TestCase
{
    public function testEmptyWorkerCountsNothing(): void
    {
        self::assertSame(0, WorkerFiberContextTracker::observableCount([]));
    }

    public function testSuspendedFiberIsObservable(): void
    {
        $fiber = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $fiber->start();

        self::assertSame(1, WorkerFiberContextTracker::observableCount([
            ['fiber' => $fiber],
        ]));
    }

    public function testTerminatedFiberIsNotObservable(): void
    {
        $fiber = new \Fiber(static fn (): null => null);
        $fiber->start();
        self::assertTrue($fiber->isTerminated());

        self::assertSame(0, WorkerFiberContextTracker::observableCount([
            ['fiber' => $fiber],
        ]));
    }

    public function testMixedEntriesCountOnlyLiveFibers(): void
    {
        $suspended = new \Fiber(static fn (): mixed => \Fiber::suspend());
        $suspended->start();
        $terminated = new \Fiber(static fn (): null => null);
        $terminated->start();

        self::assertSame(1, WorkerFiberContextTracker::observableCount([
            ['fiber' => $terminated],
            ['fiber' => $suspended],
            ['fiber' => $terminated],
        ]));
    }

    public function testEntryWithoutFiberStaysConservative(): void
    {
        self::assertSame(1, WorkerFiberContextTracker::observableCount([
            ['context' => null],
        ]));
    }

    public function testWorkersUseObservableCountForConcurrencyProvider(): void
    {
        foreach (['worker.php', 'worker_ssl.php', 'worker_ssl_event.php'] as $script) {
            $source = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/' . $script);

            self::assertStringContainsString(
                'WorkerFiberContextTracker::observableCount($activeFibers)',
                $source,
                $script . ' must count only observable Fibers in the WLS concurrency provider'
            );
            self::assertStringNotContainsString(
                'return \count($activeFibers);',
                $source,
                $script . ' must not count terminated Fibers as observers'
            );
        }
    }
}
