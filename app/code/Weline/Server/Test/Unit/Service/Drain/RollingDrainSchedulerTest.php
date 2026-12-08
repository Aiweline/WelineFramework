<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service\Drain;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\Drain\RollingDrainScheduler;

final class RollingDrainSchedulerTest extends TestCase
{
    /** @var array<int,array{0:string,1:array}> */
    private array $events = [];
    /** @var array<int,int> */
    private array $signals = [];
    /** @var array<int,array> */
    private array $drains = [];
    /** @var array<int,int> */
    private array $alivePids = [];
    private float $now = 1000.0;
    /** @var array<int,array> */
    private array $released = [];

    private function makeScheduler(array $overrides = []): RollingDrainScheduler
    {
        return new RollingDrainScheduler($overrides + [
            'logger' => function (string $event, array $ctx): void {
                $this->events[] = [$event, $ctx];
            },
            'pid_alive' => fn (int $pid): bool => \in_array($pid, $this->alivePids, true),
            'signaler' => function (int $pid, int $sig): bool {
                $this->signals[] = $sig;
                if ($sig === 9) {
                    $this->alivePids = \array_values(\array_diff($this->alivePids, [$pid]));
                }

                return true;
            },
            'drain_sender' => function (array $row): bool {
                $this->drains[] = $row;

                return true;
            },
            'replacement_ready' => static fn (int $workerId): bool => true,
            'clock' => fn (): float => $this->now,
            'pool_size' => static fn (int $workerId): int => 2,
            'on_slot_released' => function (array $row): void {
                $this->released[] = $row;
            },
        ]);
    }

    public function testSerialGateDoesNotPromoteSecondWhileActiveAlive(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111, 222];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->enqueue('http', 2, 222, 'memory_pressure_drain:worker=2');

        $s->tick('http');
        self::assertSame(1, (int)($s->activeEntry('http')['worker_id'] ?? 0));
        $s->markDrainSent('http', 1, 120.0);

        // While worker#1 is still alive mid-drain, worker#2 must NOT promote.
        $s->tick('http');
        self::assertSame(1, (int)($s->activeEntry('http')['worker_id'] ?? 0));
        self::assertCount(1, $s->queuedEntries('http'));

        // Exit confirmation releases the slot; next tick promotes worker#2.
        $s->confirmExit('http', 1);
        $s->tick('http');
        self::assertSame(2, (int)($s->activeEntry('http')['worker_id'] ?? 0));
    }

    public function testReplacementReadyAloneDoesNotReleaseSlot(): void
    {
        // This is the core semantic regression guard: slot release requires
        // exit confirmation, not replacement READY.
        $s = $this->makeScheduler();
        $this->alivePids = [111, 222];
        $s->enqueue('http', 1, 111, 'max_requests_recycle:worker=1');
        $s->tick('http');
        $s->markDrainSent('http', 1, 120.0);

        $s->enqueue('http', 2, 222, 'max_requests_recycle:worker=2');
        for ($i = 0; $i < 5; ++$i) {
            $this->now += 5.0;
            $s->tick('http');
        }
        self::assertSame(1, (int)($s->activeEntry('http')['worker_id'] ?? 0));
        self::assertSame([], $this->released);
    }

    public function testRestartTierJumpsQueueHeadButNotPastActive(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111, 222, 333];
        $s->enqueue('http', 1, 111, 'max_requests_recycle:worker=1');
        $s->enqueue('http', 2, 222, 'max_requests_recycle:worker=2');
        $s->enqueue('http', 3, 333, 'memory_pressure_restart:worker=3');

        $entries = $s->queuedEntries('http');
        self::assertSame(3, (int)$entries[0]['worker_id'], 'restart tier must be queue head');

        $s->tick('http');
        self::assertSame(3, (int)($s->activeEntry('http')['worker_id'] ?? 0));
    }

    public function testWatchdogEscalationChainResendThenSigtermThenSigkill(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->tick('http');
        $s->markDrainSent('http', 1, 120.0);

        // resend fires at drain_sent + hard(120) + inflight_grace(150) = +270s
        $this->now += 271.0;
        $s->tick('http');
        self::assertCount(1, $this->drains, 'resend must re-send TYPE_DRAIN');
        self::assertSame([], $this->signals);
        self::assertSame(RollingDrainScheduler::PHASE_RESEND_SENT, $s->activeEntry('http')['phase'] ?? null);

        // SIGTERM at +60 more
        $this->now += 61.0;
        $s->tick('http');
        self::assertContains(15, $this->signals);

        // SIGKILL at +30 more, slot released
        $this->now += 31.0;
        $s->tick('http');
        self::assertContains(9, $this->signals);
        self::assertNull($s->activeEntry('http'));
        self::assertCount(1, $this->released);
    }

    public function testWatchdogTotalBoundedWellUnder600Seconds(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->tick('http');
        $sentAt = $this->now;
        $s->markDrainSent('http', 1, 120.0);

        while ($s->activeEntry('http') !== null && ($this->now - $sentAt) < 610.0) {
            $this->now += 10.0;
            $s->tick('http');
        }
        self::assertNull($s->activeEntry('http'));
        self::assertLessThanOrEqual(
            RollingDrainScheduler::P1_EXIT_BOUND_SECONDS,
            $this->now - $sentAt,
        );
    }

    public function testPidGoneConfirmsExitWithoutIpc(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->tick('http');
        $s->markDrainSent('http', 1, 120.0);

        // Process dies on its own: PID probe must release the slot.
        $this->alivePids = [];
        $this->now += 5.0;
        $s->tick('http');
        self::assertNull($s->activeEntry('http'));
    }

    public function testWaitingSurgeDoesNotStartWatchdog(): void
    {
        $s = $this->makeScheduler(['replacement_ready' => static fn (int $id): bool => true]);
        $this->alivePids = [111];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->tick('http');
        // Still in waiting_surge phase — even after long wall time, no escalation.
        $this->now += 400.0;
        $s->tick('http');
        self::assertSame(RollingDrainScheduler::PHASE_WAITING_SURGE, $s->activeEntry('http')['phase'] ?? null);
        self::assertSame([], $this->signals);
    }

    public function testDedupeActiveEntry(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->tick('http');
        self::assertFalse($s->enqueue('http', 1, 111, 'memory_pressure_restart:worker=1'));
    }

    public function testPoolsAreIndependent(): void
    {
        $s = $this->makeScheduler();
        $this->alivePids = [111, 222];
        $s->enqueue('http', 1, 111, 'memory_pressure_drain:worker=1');
        $s->enqueue('ssl', 2, 222, 'memory_pressure_drain:worker=2');
        $s->tick('http');
        $s->tick('ssl');
        self::assertNotNull($s->activeEntry('http'));
        self::assertNotNull($s->activeEntry('ssl'));
    }
}
