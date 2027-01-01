<?php

declare(strict_types=1);

namespace Weline\Deploy\Service;

/**
 * Execute pending webhook release jobs in a CLI/cron process (not the WLS HTTP request cgroup).
 * Also reconciles dispatched_external jobs whose systemd-run process has exited.
 */
class DeployWebhookJobDrainService
{
    public function __construct(
        private readonly DeployWebhookJobQueue $queue,
        private readonly DeployWebhookRefResolver $refResolver,
        private readonly DeployOrchestratorService $orchestrator,
        private readonly DeployConfigService $configService,
        private readonly DeployReleaseNotifier $releaseNotifier,
        private readonly DeployWebhookExternalJobReconciler $externalReconciler,
    ) {
    }

    /**
     * @return array{processed:int,ok:int,failed:int,skipped:int,reconciled:int,messages:list<string>}
     */
    public function drain(int $limit = 3): array
    {
        $processed = 0;
        $ok = 0;
        $failed = 0;
        $skipped = 0;
        $messages = [];

        $external = $this->externalReconciler->reconcile(20);
        $reconciled = (int)($external['reconciled'] ?? 0);
        foreach ($external['messages'] ?? [] as $msg) {
            $messages[] = 'external: ' . (string)$msg;
        }
        $ok += (int)($external['ok'] ?? 0);
        $failed += (int)($external['failed'] ?? 0);
        $skipped += (int)($external['skipped'] ?? 0);

        $staleAbandoned = $this->queue->abandonStaleIncomplete();
        foreach ($staleAbandoned as $row) {
            $abandonedId = (string)($row['job_id'] ?? '');
            $messages[] = 'abandoned_stale:' . $abandonedId;
            $this->releaseNotifier->notifyPhase(DeployReleaseNotifier::PHASE_ABANDONED, [
                'job_id' => $abandonedId,
                'ref' => (string)($row['ref'] ?? ''),
                'trigger' => 'webhook',
                'log_path' => (string)($row['log_path'] ?? ''),
                'reason' => 'stale_incomplete_' . DeployWebhookJobQueue::STALE_INCOMPLETE_SECONDS . 's',
            ]);
            $skipped++;
        }

        // Serialize: never start a pending release while another is in-flight.
        $effectiveLimit = 1;
        foreach ($this->queue->listPending(max(1, $limit)) as $job) {
            if ($this->queue->hasInFlight()) {
                $messages[] = 'defer pending: release_busy';
                break;
            }
            $processed++;
            $jobId = (string)($job['id'] ?? '');
            $ref = trim((string)($job['ref'] ?? ''));
            if ($jobId === '' || $ref === '') {
                $skipped++;
                $messages[] = 'skip invalid job';
                $this->releaseNotifier->notifyPhase(DeployReleaseNotifier::PHASE_DRAIN_SKIPPED, [
                    'job_id' => $jobId,
                    'ref' => $ref,
                    'trigger' => 'webhook',
                    'reason' => 'invalid_job',
                ]);
                continue;
            }

            if ($processed > $effectiveLimit) {
                $messages[] = 'defer remaining pending: single-flight';
                break;
            }

            if (!$this->queue->updateJob($jobId, [
                'status' => 'running',
                'started_at' => time(),
                // 记录执行者 PID：队列的陈旧判定只在「进程已死」时才弃单，
                // 长发布（静态烘焙 40–60 分钟）不会再被 30 分钟阈值腰斩。
                'pid' => \getmypid(),
                'transport' => 'inline',
            ])) {
                $failed++;
                $messages[] = $jobId . ': mark_running_failed';
                continue;
            }

            $this->releaseNotifier->notifyPhase(DeployReleaseNotifier::PHASE_DRAIN_START, [
                'job_id' => $jobId,
                'ref' => $ref,
                'trigger' => 'webhook',
                'log_path' => (string)($job['log_path'] ?? ''),
            ]);

            try {
                $config = $this->configService->getWebhookShellConfig();
                if ($config === []) {
                    $config = $this->configService->getProjectDeployConfig();
                }
                $refInfo = $this->refResolver->resolve($ref, $config);
                if (!empty($refInfo['skipped'])) {
                    $reason = (string)($refInfo['reason'] ?? 'skipped');
                    $this->queue->updateJob($jobId, [
                        'status' => 'skipped',
                        'reason' => $reason,
                        'finished_at' => time(),
                    ]);
                    $skipped++;
                    $messages[] = $jobId . ': skipped ' . $reason;
                    $this->releaseNotifier->notifyPhase(DeployReleaseNotifier::PHASE_DRAIN_SKIPPED, [
                        'job_id' => $jobId,
                        'ref' => $ref,
                        'trigger' => 'webhook',
                        'reason' => $reason,
                    ]);
                    continue;
                }

                $force = !empty($job['force']);
                $noBackup = array_key_exists('no_backup', $job) ? (bool)$job['no_backup'] : true;
                $result = $this->orchestrator->release([
                    'trigger' => 'webhook',
                    'ref_type' => $refInfo['type'],
                    'ref' => $refInfo['ref'],
                    'deploy_version_hint' => $refInfo['deploy_version_hint'] ?? null,
                    'git_checkout' => $refInfo['git_checkout'] ?? null,
                    'git_tag' => ($refInfo['type'] === DeployWebhookRefResolver::TYPE_TAG)
                        ? ($refInfo['deploy_version_hint'] ?? null)
                        : null,
                    'force' => $force,
                    'no_backup' => $noBackup,
                    'printer' => null,
                    'config' => $config,
                ]);

                if (!empty($result['success'])) {
                    $this->queue->updateJob($jobId, [
                        'status' => 'done',
                        'release_id' => (string)($result['release_id'] ?? ''),
                        'deploy_version' => (string)($result['deploy_version'] ?? ''),
                        'finished_at' => time(),
                    ]);
                    $ok++;
                    $messages[] = $jobId . ': ok ' . (string)($result['deploy_version'] ?? '');
                } else {
                    $this->queue->updateJob($jobId, [
                        'status' => 'failed',
                        'message' => (string)($result['message'] ?? 'release_failed'),
                        'finished_at' => time(),
                    ]);
                    $failed++;
                    $messages[] = $jobId . ': fail ' . (string)($result['message'] ?? '');
                }
            } catch (\Throwable $e) {
                $this->queue->updateJob($jobId, [
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                    'finished_at' => time(),
                ]);
                $failed++;
                $messages[] = $jobId . ': exception ' . $e->getMessage();
            }
        }

        return compact('processed', 'ok', 'failed', 'skipped', 'reconciled', 'messages');
    }
}
