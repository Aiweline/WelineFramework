<?php

declare(strict_types=1);

namespace Weline\Server\Runtime\Resumable;

use DateTimeImmutable;
use Throwable;
use Weline\Framework\Runtime\Resumable\Runner\RuntimeProcessProbe;
use Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerProcessLauncherInterface;
use Weline\Framework\Runtime\Resumable\Runner\RuntimeRunnerProcessSupervisorInterface;

/**
 * One cooperative watchdog tick for resumable task Runners.
 *
 * This is designed to be called by a WLS service provider once per second, or
 * by the standalone runtime:task:watch daemon outside WLS. It does not execute
 * task business logic and does not rely on a browser connection.
 */
final class RuntimeTaskWatchdog
{
    private bool $shutdownDrain = false;

    public function __construct(
        private readonly RuntimeWatchdogGatewayInterface $gateway,
        private readonly RuntimeRunnerProcessSupervisorInterface $supervisor,
        private readonly RuntimeRunnerProcessLauncherInterface $launcher,
    ) {
    }

    /** Cooperative WLS shutdown: stop Runners without launching recovery. */
    public function beginShutdownDrain(): void
    {
        $this->shutdownDrain = true;
    }

    public function tick(?DateTimeImmutable $now = null, int $limit = 100): RuntimeWatchdogReport
    {
        $now ??= new DateTimeImmutable('now');
        $limit = max(1, min(1000, $limit));
        $report = new RuntimeWatchdogReport();

        foreach ($this->gateway->dueSubjects($now, $limit) as $subject) {
            if (!$subject instanceof RuntimeWatchdogSubject || $subject->isTerminal) {
                continue;
            }

            $report->inspected++;
            $probe = $this->resolveProbe($subject);
            $this->gateway->recordProcessProbe($subject, $probe, $now);

            if ($this->shutdownDrain && !$subject->stopRequested && !$subject->recoveryStopRequested) {
                $this->gateway->requestRecoveryStop($subject, 'wls_shutdown', $now);
                $report->recoveryStopsRequested++;
                continue;
            }

            if ($subject->allClientLeasesExpired && !$subject->stopRequested) {
                $this->gateway->requestCooperativeStop($subject, 'client_lease_expired', $now);
                $report->leaseExpiryStopsRequested++;
                continue;
            }

            // Recovery is enabled but the attempt budget is gone. Terminalize
            // once instead of re-inspecting the row on every watchdog tick.
            // This must run before cooperative-stop finalization: a stale
            // recovering row may already carry recovery_stop_requested while
            // its status never reached cancel_requested.
            if (!$this->shutdownDrain && $probe->allowsRecovery() && $subject->recoveryExhausted) {
                $this->gateway->recordRecoveryBlocked($subject, 'recovery_exhausted', $now);
                $report->recoveriesBlocked++;
                continue;
            }

            if ($subject->stopRequested) {
                $this->handleCooperativeStop($subject, $probe, $now, $report);
                continue;
            }

            if ($subject->runnerHeartbeatExpired) {
                $this->handleHeartbeatExpiry($subject, $probe, $now, $report);
                continue;
            }

            // An exited process can be discovered before the heartbeat lease
            // expires. Recover it only when the durable task adapter confirms
            // the task is still eligible and atomically advances its fence.
            if (!$this->shutdownDrain && $probe->allowsRecovery() && $subject->recoveryEligible) {
                $this->launchRecovery($subject, $now, $report);
            }
        }

        return $report;
    }

    private function resolveProbe(RuntimeWatchdogSubject $subject): RuntimeProcessProbe
    {
        if ($subject->runnerLeaseReleased && $subject->process->pid === 0) {
            return new RuntimeProcessProbe(
                $subject->process,
                RuntimeProcessProbe::EXITED,
                'runner_launch_lease_released',
                released: true,
            );
        }

        return $this->supervisor->probe($subject->process);
    }

    private function handleCooperativeStop(
        RuntimeWatchdogSubject $subject,
        RuntimeProcessProbe $probe,
        DateTimeImmutable $now,
        RuntimeWatchdogReport $report,
    ): void {
        if ($probe->isRunning() && $subject->cooperativeStopDeadlineReached) {
            $forced = $this->supervisor->forceTerminate($subject->process);
            $this->gateway->recordForceTermination($subject, $forced, $now);
            $report->forceTerminations++;
            $this->completeStopOrRecovery($subject, $forced, $now, $report);
            return;
        }

        if ($probe->state === RuntimeProcessProbe::UNKNOWN && $subject->forceTerminationConfirmationExpired) {
            $this->gateway->recordRecoveryBlocked($subject, 'runner_process_identity_unknown', $now);
            $report->recoveriesBlocked++;
            return;
        }

        $this->completeStopOrRecovery($subject, $probe, $now, $report);
    }

    private function handleHeartbeatExpiry(
        RuntimeWatchdogSubject $subject,
        RuntimeProcessProbe $probe,
        DateTimeImmutable $now,
        RuntimeWatchdogReport $report,
    ): void {
        if ($probe->isRunning()) {
            // BUG-82（2026-11-30 实证立法）：runner 心跳是事件驱动的——业务侧
            // 无事件即无心跳，而 runner_lease 只有 15s。阻塞 I/O 型工作负载
            // （LLM 首字节分钟级、ffmpeg 合成、大文件传输）合法地长时间零事件，
            // 按心跳到期驱逐活体进程必然误杀健康 runner（run#111 实证：n1
            // 执行 32s 无 chunk 被 recovery-stop，整个 run 陪葬 cancelled）。
            // 「live but stale heartbeat」对这类负载是误判语义而非异常信号：
            // 真正永久挂死的进程只占自身槽位，用户可取消（cancel 链在），而
            // 误杀的代价是中断真实工作+重复计费——两害相权，活体不驱逐。
            // 死进程恢复（下方 allowsRecovery 分支）与强杀（cooperative stop
            // 期限后 forceTerminate）均不受影响。
            return;
        }

        if ($probe->allowsRecovery() && $subject->recoveryEligible) {
            $this->launchRecovery($subject, $now, $report);
            return;
        }

        $this->gateway->recordRecoveryBlocked($subject, 'runner_process_identity_unknown', $now);
        $report->recoveriesBlocked++;
    }

    private function launchRecovery(
        RuntimeWatchdogSubject $subject,
        DateTimeImmutable $now,
        RuntimeWatchdogReport $report,
    ): void {
        if ($this->shutdownDrain) {
            return;
        }
        $command = $this->gateway->claimRecovery($subject, $now);
        if ($command === null) {
            // A concurrent watchdog or a manual action won the CAS. This is a
            // normal no-op and never warrants a second launch attempt.
            return;
        }

        try {
            $process = $this->launcher->launch($command);
            $this->gateway->recordRunnerLaunched($subject, $process, $now);
            $report->recoveriesLaunched++;
        } catch (Throwable $_throwable) {
            $this->gateway->recordRunnerLaunchFailure(
                $subject,
                'runner_launch_failed',
                $now,
            );
            $report->launchFailures++;
        }
    }

    private function completeStopOrRecovery(
        RuntimeWatchdogSubject $subject,
        RuntimeProcessProbe $probe,
        DateTimeImmutable $now,
        RuntimeWatchdogReport $report,
    ): void {
        if (!$probe->allowsRecovery()) {
            return;
        }

        // Only a watchdog-initiated recovery stop starts another generation.
        if ($subject->recoveryStopRequested && $subject->recoveryEligible) {
            $this->launchRecovery($subject, $now, $report);
            return;
        }

        $this->gateway->finalizeStop($subject, $probe, $now);
    }
}
