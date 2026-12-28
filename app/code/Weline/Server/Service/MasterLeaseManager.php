<?php
declare(strict_types=1);

namespace Weline\Server\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Console\PhpCliRuntimePreflight;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Server\Service\Edge\Gateway\GatewayProjectStateFilesystem;

/**
 * Persistent, boot-bound ownership lease for one WLS Master generation.
 *
 * Schema 1 is migration input only. It never authorizes a credential, vetoes
 * a new Master, or becomes a live overlay. Every mutation is serialized by a
 * private per-instance lock and publishes one fsync-backed atomic generation.
 */
class MasterLeaseManager
{
    public const SCHEMA = 'wls-master-lease/2';
    public const STATE_RUNNING = 'running';
    public const STATE_STOPPING = 'stopping';
    public const HEARTBEAT_STALE_SEC = 30;

    private const MAX_PROTECTED_LEASE_BYTES = 16_384;
    private const LOCK_WAIT_SEC = 5.0;
    private const LOCK_RETRY_USEC = 10_000;
    /**
     * 私有性断言的采样次数与间隔：读侧不持锁，lease 由 Master 每 3s 整份重写，
     * 单次采样可能落在 mode/nlink/父目录的瞬时中间态；3×50ms 与
     * MasterChildCredentialStore::assertPrivateFile() 的既有做法保持一致。
     */
    private const PRIVATE_FILE_ASSERT_ATTEMPTS = 3;
    private const PRIVATE_FILE_ASSERT_RETRY_USEC = 50_000;
    private const WINDOWS_EMULATED_CHILD_CREDENTIAL_WAIT_SEC = 120.0;

    /** @var list<string> */
    private const SCHEMA_FIELDS = [
        'schema',
        'instance',
        'master_pid',
        'control_port',
        'master_epoch',
        'master_token',
        'state',
        'host_boot_id',
        'updated_monotonic',
        'lease_sequence',
        'master_process_birth',
        'pid_namespace_id',
        'diagnostic_updated_at',
    ];

    /** @var list<string> */
    private const LEGACY_FIELDS = [
        'instance',
        'master_pid',
        'control_port',
        'master_epoch',
        'master_token',
        'state',
        'updated_at',
    ];

    public function __construct(
        private readonly ?MasterLeaseRuntimeIdentity $runtimeIdentity = null,
    ) {
    }

    public static function pathForInstance(string $instance): string
    {
        $safeInstance = self::safeInstance($instance);

        return Env::varDir() . 'server' . DIRECTORY_SEPARATOR
            . 'runtime' . DIRECTORY_SEPARATOR
            . $safeInstance . DIRECTORY_SEPARATOR
            . 'master_lease.json';
    }

    public static function lockPathForInstance(string $instance): string
    {
        return \dirname(self::pathForInstance($instance))
            . DIRECTORY_SEPARATOR
            . 'master_lease.lock';
    }

    public function writeRunning(
        string $instance,
        int $masterPid,
        int $controlPort,
        int $epoch,
        string $token,
    ): string {
        $this->assertRequestedIdentity($instance, $masterPid, $controlPort, $epoch, $token);
        $path = self::pathForInstance($instance);
        $this->withLeaseLock($instance, function () use (
            $path,
            $instance,
            $masterPid,
            $controlPort,
            $epoch,
            $token,
        ): void {
            $runtime = $this->identity();
            $now = $runtime->monotonicNow();
            $bootId = $runtime->hostBootId();
            $owner = $runtime->captureOwner($masterPid);
            $current = $this->readMutationLease($path);
            $sequence = 1;

            if (($current['kind'] ?? '') === 'schema2') {
                /** @var array<string,mixed> $lease */
                $lease = $current['lease'];
                $sameBoot = \hash_equals($bootId, (string)$lease['host_boot_id']);
                if ($sameBoot) {
                    $sequence = $this->nextSequence((int)$lease['lease_sequence']);
                    $sameOwner = $this->candidateMatchesLease(
                        $lease,
                        $instance,
                        $masterPid,
                        $controlPort,
                        $epoch,
                        $token,
                        $owner,
                    );
                    $updatedMonotonic = (float)$lease['updated_monotonic'];
                    $futureLease = !\is_finite($updatedMonotonic)
                        || $updatedMonotonic <= 0.0
                        || $updatedMonotonic > $now;
                    if (!$sameOwner && $epoch <= (int)$lease['master_epoch']) {
                        throw new MasterLeaseOwnershipLostException(
                            'WLS Master lease takeover epoch must advance the previous generation.',
                        );
                    }
                    if ($futureLease) {
                        // A monotonic value from a failed restore may be ahead
                        // of this boot's clock. The persistent lease lock is
                        // the CAS boundary: recover only when the previous
                        // owner is conclusively gone or mismatched, and only
                        // with a strictly higher epoch. MATCH and UNKNOWN are
                        // a live-owner veto; overwriting either could create a
                        // double Master.
                        $ownerStatus = $runtime->observeOwner($lease, true);
                        if ($sameOwner || !\in_array($ownerStatus, [
                            MasterLeaseRuntimeIdentity::OWNER_MISSING,
                            MasterLeaseRuntimeIdentity::OWNER_MISMATCH,
                        ], true)) {
                            throw new MasterLeaseOwnershipLostException(
                                'Future WLS Master lease owner is not safely recoverable.',
                            );
                        }
                    } else {
                        $fresh = ($now - $updatedMonotonic)
                            <= self::HEARTBEAT_STALE_SEC;
                        if ($fresh
                            && (!$sameOwner || (string)$lease['state'] !== self::STATE_RUNNING)
                        ) {
                            $ownerStatus = $runtime->observeOwner($lease, true);
                            if (\in_array($ownerStatus, [
                                MasterLeaseRuntimeIdentity::OWNER_MATCH,
                                MasterLeaseRuntimeIdentity::OWNER_UNKNOWN,
                            ], true)) {
                                throw new MasterLeaseOwnershipLostException(
                                    'WLS Master lease is already owned by another live generation.',
                                );
                            }
                        }
                    }
                }
            }

            $lease = [
                'schema' => self::SCHEMA,
                'instance' => $instance,
                'master_pid' => $masterPid,
                'control_port' => $controlPort,
                'master_epoch' => $epoch,
                'master_token' => \strtolower($token),
                'state' => self::STATE_RUNNING,
                'host_boot_id' => $bootId,
                'updated_monotonic' => $now,
                'lease_sequence' => $sequence,
                'master_process_birth' => $owner['birth'],
                'pid_namespace_id' => $owner['pid_namespace_id'],
                'diagnostic_updated_at' => self::diagnosticWallTime(),
            ];
            if ($runtime->observeOwner($lease, true) !== MasterLeaseRuntimeIdentity::OWNER_MATCH) {
                throw new \RuntimeException('The publishing process is not the expected managed WLS Master.');
            }
            $this->publishLease($path, $lease);
            $this->assertPublishedGeneration($path, $lease);
        });

        return $path;
    }

    public function touchRunning(
        string $instance,
        int $masterPid,
        int $controlPort,
        int $epoch,
        string $token,
    ): void {
        $this->assertRequestedIdentity($instance, $masterPid, $controlPort, $epoch, $token);
        $path = self::pathForInstance($instance);
        $this->withLeaseLock($instance, function () use (
            $path,
            $instance,
            $masterPid,
            $controlPort,
            $epoch,
            $token,
        ): void {
            $lease = $this->requireCurrentOwner(
                $path,
                $instance,
                $masterPid,
                $controlPort,
                $epoch,
                $token,
                self::STATE_RUNNING,
            );
            $lease['updated_monotonic'] = $this->identity()->monotonicNow();
            $lease['lease_sequence'] = $this->nextSequence((int)$lease['lease_sequence']);
            $lease['diagnostic_updated_at'] = self::diagnosticWallTime();
            $this->publishLease($path, $lease);
            $this->assertPublishedGeneration($path, $lease);
        });
    }

    /**
     * Advance the current infrastructure epoch exactly once under the same
     * persistent ownership lock used by heartbeat and stop transitions.
     */
    public function advanceRunningEpoch(
        string $instance,
        int $masterPid,
        int $controlPort,
        int $expectedEpoch,
        int $nextEpoch,
        string $token,
    ): string {
        if ($expectedEpoch <= 0
            || $expectedEpoch >= PHP_INT_MAX
            || $nextEpoch !== $expectedEpoch + 1
        ) {
            throw new \RuntimeException('WLS Master lease epoch transition is invalid.');
        }
        $this->assertRequestedIdentity(
            $instance,
            $masterPid,
            $controlPort,
            $expectedEpoch,
            $token,
        );
        $path = self::pathForInstance($instance);
        $this->withLeaseLock($instance, function () use (
            $path,
            $instance,
            $masterPid,
            $controlPort,
            $expectedEpoch,
            $nextEpoch,
            $token,
        ): void {
            $lease = $this->requireCurrentOwner(
                $path,
                $instance,
                $masterPid,
                $controlPort,
                $expectedEpoch,
                $token,
                self::STATE_RUNNING,
            );
            $lease['master_epoch'] = $nextEpoch;
            $lease['updated_monotonic'] = $this->identity()->monotonicNow();
            $lease['lease_sequence'] = $this->nextSequence((int)$lease['lease_sequence']);
            $lease['diagnostic_updated_at'] = self::diagnosticWallTime();
            $this->publishLease($path, $lease);
            $this->assertPublishedGeneration($path, $lease);
        });

        return $path;
    }

    public function markStopping(string $instance, int $masterPid, string $token): void
    {
        self::safeInstance($instance);
        if ($masterPid <= 0 || \preg_match('/\A[a-f0-9]{64}\z/Di', $token) !== 1) {
            throw new \RuntimeException('WLS Master stopping identity is incomplete.');
        }
        $path = self::pathForInstance($instance);
        $this->withLeaseLock($instance, function () use ($path, $instance, $masterPid, $token): void {
            $state = $this->readMutationLease($path);
            if (($state['kind'] ?? '') !== 'schema2') {
                throw new MasterLeaseOwnershipLostException(
                    'WLS Master lease cannot be marked stopping by an unverified owner.',
                );
            }
            /** @var array<string,mixed> $lease */
            $lease = $state['lease'];
            $this->assertSameBootOwner($lease);
            if (!\hash_equals($instance, (string)$lease['instance'])
                || $masterPid !== (int)$lease['master_pid']
                || !\hash_equals(\strtolower($token), (string)$lease['master_token'])
                || !\in_array((string)$lease['state'], [
                    self::STATE_RUNNING,
                    self::STATE_STOPPING,
                ], true)
            ) {
                throw new MasterLeaseOwnershipLostException(
                    'WLS Master stopping identity does not match the protected owner.',
                );
            }
            $lease['state'] = self::STATE_STOPPING;
            $lease['updated_monotonic'] = $this->identity()->monotonicNow();
            $lease['lease_sequence'] = $this->nextSequence((int)$lease['lease_sequence']);
            $lease['diagnostic_updated_at'] = self::diagnosticWallTime();
            $this->publishLease($path, $lease);
            $this->assertPublishedGeneration($path, $lease);
        });
    }

    /**
     * Strict structural read. This API never returns schema 1, linked,
     * over-permissive, malformed, or unknown-field payloads.
     *
     * @return array<string,mixed>|null
     */
    public function read(string $path): ?array
    {
        return $this->readProtected($path);
    }

    /** @return array<string,mixed>|null */
    public function readProtected(string $path): ?array
    {
        try {
            return $this->readExactLease($path);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Single authorization/freshness API for children, instance overlays and
     * lifecycle callers. `authorized` requires same boot, a non-future fresh
     * heartbeat, all requested fields, and an observable birth/namespace
     * match. `veto` additionally accepts UNKNOWN owner visibility, but only
     * inside that same 15-second window.
     *
     * @return array{
     *   authorized:bool,
     *   identity_authorized:bool,
     *   veto:bool,
     *   fresh:bool,
     *   same_boot:bool,
     *   foreign_pid_namespace:bool,
     *   owner_status:string,
     *   reason:string,
     *   lease:array<string,mixed>|null
     * }
     */
    public function validateRunningLease(
        string $path,
        string $expectedInstance = '',
        int $expectedMasterPid = 0,
        int $expectedEpoch = 0,
        string $expectedToken = '',
        int $expectedControlPort = 0,
        bool $requireManagedName = false,
    ): array {
        $result = [
            'authorized' => false,
            'identity_authorized' => false,
            'veto' => false,
            'fresh' => false,
            'same_boot' => false,
            'foreign_pid_namespace' => false,
            'owner_status' => MasterLeaseRuntimeIdentity::OWNER_UNKNOWN,
            'reason' => 'Master lease is missing or invalid.',
            'lease' => null,
        ];
        try {
            $lease = $this->readExactLease($path);
            if ($lease === null) {
                return $result;
            }
            $result['lease'] = $lease;
            if (($expectedInstance !== ''
                    && !\hash_equals($expectedInstance, (string)$lease['instance']))
                || ($expectedMasterPid > 0 && $expectedMasterPid !== (int)$lease['master_pid'])
                || ($expectedEpoch > 0 && $expectedEpoch !== (int)$lease['master_epoch'])
                || ($expectedControlPort > 0
                    && $expectedControlPort !== (int)$lease['control_port'])
                || ($expectedToken !== ''
                    && !\hash_equals(\strtolower($expectedToken), (string)$lease['master_token']))
            ) {
                $result['reason'] = 'Master lease expected identity does not match.';
                return $result;
            }

            $runtime = $this->identity();
            $bootId = $runtime->hostBootId();
            $sameBoot = \hash_equals($bootId, (string)$lease['host_boot_id']);
            $result['same_boot'] = $sameBoot;
            if (!$sameBoot) {
                $result['reason'] = 'Master lease belongs to another host boot.';
                return $result;
            }
            if ((string)$lease['state'] !== self::STATE_RUNNING) {
                $result['reason'] = 'Master lease is not running.';
                return $result;
            }
            $now = $runtime->monotonicNow();
            $this->assertNotFuture($lease, $now);
            $fresh = ($now - (float)$lease['updated_monotonic'])
                <= self::HEARTBEAT_STALE_SEC;
            $result['fresh'] = $fresh;
            $ownerStatus = $runtime->observeOwner($lease, $requireManagedName);
            $result['owner_status'] = $ownerStatus;
            $result['foreign_pid_namespace'] = $runtime->ownerIsOutsideCurrentPidNamespace($lease);
            $identityAuthorized = $ownerStatus === MasterLeaseRuntimeIdentity::OWNER_MATCH;
            $result['identity_authorized'] = $identityAuthorized;
            $result['authorized'] = $fresh && $identityAuthorized;
            $result['veto'] = $fresh && \in_array($ownerStatus, [
                MasterLeaseRuntimeIdentity::OWNER_MATCH,
                MasterLeaseRuntimeIdentity::OWNER_UNKNOWN,
            ], true);
            $result['reason'] = $result['authorized']
                ? ''
                : (!$fresh ? 'Master lease heartbeat is stale.' : 'Master owner evidence is not observable.');
        } catch (\Throwable $throwable) {
            $result['reason'] = \substr($throwable->getMessage(), 0, 512);
        }

        return $result;
    }

    /** @param list<mixed> $arguments */
    public function resolveProtectedCredentialFromArguments(
        array $arguments,
        string $instance = '',
        int $masterPid = 0,
        int $masterEpoch = 0,
    ): string {
        $leaseFile = self::namedArgument($arguments, 'master-lease-file');
        if ($instance === '') {
            $instance = self::namedArgument($arguments, 'instance-name');
        }
        if ($instance === '' && $leaseFile !== '') {
            $instance = \basename(\dirname($leaseFile));
        }
        if ($masterPid <= 0) {
            $masterPid = (int)self::namedArgument($arguments, 'master-pid');
        }
        if ($masterEpoch <= 0) {
            $masterEpoch = (int)self::namedArgument($arguments, 'epoch');
        }
        $slotId = self::namedArgument($arguments, 'slot-id');
        $role = self::namedArgument($arguments, 'child-role');
        if ($role === '' && \str_contains($slotId, '#')) {
            $role = (string)\strstr($slotId, '#', true);
        }

        return $this->resolveProtectedCredential(
            $leaseFile,
            $instance,
            $masterPid,
            $masterEpoch,
            self::namedArgument($arguments, 'launch-id'),
            self::namedArgument($arguments, 'lease-id'),
            (int)self::namedArgument($arguments, 'slot-generation'),
            $role,
            $slotId,
            self::namedArgument($arguments, 'task-id'),
        );
    }

    /** @param list<mixed> $arguments */
    public function resolveProtectedRuntimeCredentialFromArguments(
        array $arguments,
        string $instance = '',
        int $masterPid = 0,
        int $masterEpoch = 0,
    ): string {
        $leaseFile = self::namedArgument($arguments, 'master-lease-file');
        if ($instance === '') {
            $instance = self::namedArgument($arguments, 'instance-name');
        }
        if ($instance === '' && $leaseFile !== '') {
            $instance = \basename(\dirname($leaseFile));
        }
        if ($masterPid <= 0) {
            $masterPid = (int)self::namedArgument($arguments, 'master-pid');
        }
        if ($masterEpoch <= 0) {
            $masterEpoch = (int)self::namedArgument($arguments, 'epoch');
        }
        $slotId = self::namedArgument($arguments, 'slot-id');
        $role = self::namedArgument($arguments, 'child-role');
        if ($role === '' && \str_contains($slotId, '#')) {
            $role = (string)\strstr($slotId, '#', true);
        }
        $resolved = $this->resolveProtectedCredentials(
            $leaseFile,
            $instance,
            $masterPid,
            $masterEpoch,
            self::namedArgument($arguments, 'launch-id'),
            self::namedArgument($arguments, 'lease-id'),
            (int)self::namedArgument($arguments, 'slot-generation'),
            $role,
            $slotId,
            self::namedArgument($arguments, 'task-id'),
        );

        return $resolved['runtime_credential'];
    }

    public function resolveProtectedCredential(
        string $leaseFile,
        string $instance,
        int $masterPid,
        int $masterEpoch,
        string $childLaunchId,
        string $childLeaseId,
        int $childGeneration,
        string $childRole = '',
        string $childSlotId = '',
        string $childTaskId = '',
    ): string {
        $resolved = $this->resolveProtectedCredentials(
            $leaseFile,
            $instance,
            $masterPid,
            $masterEpoch,
            $childLaunchId,
            $childLeaseId,
            $childGeneration,
            $childRole,
            $childSlotId,
            $childTaskId,
        );

        return $resolved['credential'];
    }

    /** @return array{credential:string,runtime_credential:string,credential_id:string} */
    private function resolveProtectedCredentials(
        string $leaseFile,
        string $instance,
        int $masterPid,
        int $masterEpoch,
        string $childLaunchId,
        string $childLeaseId,
        int $childGeneration,
        string $childRole,
        string $childSlotId,
        string $childTaskId,
    ): array {
        if ($leaseFile === ''
            || $masterPid <= 0
            || $masterEpoch <= 0
            || $childGeneration <= 0
            || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $instance) !== 1
            || !self::validOpaqueIdentity($childLaunchId)
            || !self::validOpaqueIdentity($childLeaseId)
            || \preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D', $childRole) !== 1
            || \preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}#[1-9][0-9]{0,9}\z/D', $childSlotId) !== 1
            || !\str_starts_with($childSlotId, $childRole . '#')
        ) {
            throw new \RuntimeException('WLS child Master lease identity is incomplete.');
        }
        $expectedPath = self::pathForInstance($instance);
        if (!self::sameLexicalPath($leaseFile, $expectedPath)) {
            throw new \RuntimeException('WLS child Master lease path does not match the instance.');
        }
        $store = new MasterChildCredentialStore($this, $this->runtimeIdentity);
        // The parent has a shared 2-second process-observation budget plus a
        // 2-second ledger-lock budget. Keep the child's bootstrap wait longer
        // than that complete publication path, while remaining below the
        // 10-second Agent heartbeat cadence.
        $deadline = $this->identity()->monotonicNow()
            + self::childCredentialWaitSeconds();
        do {
            $resolved = $store->resolveForCurrentProcess(
                $expectedPath,
                $instance,
                $masterPid,
                $masterEpoch,
                $childRole,
                $childSlotId,
                $childLaunchId,
                $childLeaseId,
                $childGeneration,
                $childTaskId,
            );
            if (($resolved['authorized'] ?? false) === true) {
                $credential = (string)($resolved['credential'] ?? '');
                $runtimeCredential = (string)($resolved['runtime_credential'] ?? '');
                $credentialId = (string)($resolved['credential_id'] ?? '');
                if (\preg_match('/\A[a-f0-9]{64}\z/D', $credential) !== 1
                    || \preg_match('/\A[a-f0-9]{64}\z/D', $runtimeCredential) !== 1
                    || \preg_match('/\A[a-f0-9]{64}\z/D', $credentialId) !== 1
                ) {
                    throw new \RuntimeException('WLS managed-child derived credential is invalid.');
                }

                return [
                    'credential' => $credential,
                    'runtime_credential' => $runtimeCredential,
                    'credential_id' => $credentialId,
                ];
            }
            if (($resolved['pending'] ?? false) !== true
                || $this->identity()->monotonicNow() >= $deadline
            ) {
                throw new \RuntimeException(
                    'WLS managed-child credential is not authorized: '
                    . (string)($resolved['reason'] ?? 'unknown reason'),
                );
            }
            SchedulerSystem::usleep(10_000);
        } while (true);
    }

    /**
     * Windows ARM64 may run x64 PHP through an emulation transition. The
     * parent must retain the WMI broker and resolve the durable execution PID
     * before publishing a credential, which can legally outlive the ordinary
     * producer-derived child bootstrap window. A cold six-child batch performs the
     * bounded result-row pass and the exact PID-authority pass sequentially;
     * Windows ARM64 x64 emulation has measured that path above 50 seconds.
     * Keep the child unprivileged and fail closed, but retain it through the
     * complete parent publication path inside the Master's startup budget.
     *
     * @param array{profile?:mixed,requires_jit_isolation?:mixed}|null $runtimeProfile
     */
    private static function childCredentialWaitSeconds(?array $runtimeProfile = null): float
    {
        $runtimeProfile ??= PhpCliRuntimePreflight::inspect();
        if (!empty($runtimeProfile['requires_jit_isolation'])
            && \hash_equals(
                PhpCliRuntimePreflight::PROFILE,
                \trim((string)($runtimeProfile['profile'] ?? '')),
            )
        ) {
            return self::WINDOWS_EMULATED_CHILD_CREDENTIAL_WAIT_SEC;
        }

        return MasterChildCredentialStore::publicationWaitSeconds();
    }

    /** @return array{authorized:bool,reason:string} */
    public function validateProtectedChildCredential(
        string $leaseFile,
        string $instance,
        int $masterPid,
        int $masterEpoch,
        string $credential,
        bool $requireFreshness = true,
    ): array {
        if ($leaseFile === ''
            || $masterPid <= 0
            || $masterEpoch <= 0
            || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $instance) !== 1
            || \preg_match('/\A[a-f0-9]{64}\z/D', $credential) !== 1
            || !self::sameLexicalPath($leaseFile, self::pathForInstance($instance))
        ) {
            return [
                'authorized' => false,
                'reason' => 'WLS managed-child guard identity is incomplete.',
            ];
        }

        return (new MasterChildCredentialStore($this, $this->runtimeIdentity))
            ->validateCurrentProcessCredential(
                $leaseFile,
                $instance,
                $masterPid,
                $masterEpoch,
                $credential,
                $requireFreshness,
            );
    }

    /**
     * @return array<string,mixed>
     */
    private function requireCurrentOwner(
        string $path,
        string $instance,
        int $masterPid,
        int $controlPort,
        int $epoch,
        string $token,
        string $requiredState,
    ): array {
        $state = $this->readMutationLease($path);
        if (($state['kind'] ?? '') !== 'schema2') {
            throw new MasterLeaseOwnershipLostException('WLS Master lease ownership is unavailable.');
        }
        /** @var array<string,mixed> $lease */
        $lease = $state['lease'];
        $this->assertSameBootOwner($lease);
        if (!\hash_equals($instance, (string)$lease['instance'])
            || $masterPid !== (int)$lease['master_pid']
            || $controlPort !== (int)$lease['control_port']
            || $epoch !== (int)$lease['master_epoch']
            || !\hash_equals(\strtolower($token), (string)$lease['master_token'])
            || !\hash_equals($requiredState, (string)$lease['state'])
        ) {
            throw new MasterLeaseOwnershipLostException(
                'WLS Master lease running identity does not match.',
            );
        }

        return $lease;
    }

    /** @param array<string,mixed> $lease */
    private function assertSameBootOwner(array $lease): void
    {
        $runtime = $this->identity();
        if (!\hash_equals($runtime->hostBootId(), (string)$lease['host_boot_id'])
            || $runtime->observeOwner($lease, true) !== MasterLeaseRuntimeIdentity::OWNER_MATCH
        ) {
            throw new MasterLeaseOwnershipLostException(
                'WLS Master lease process birth or namespace identity was lost.',
            );
        }
        $this->assertNotFuture($lease, $runtime->monotonicNow());
    }

    /** @param array<string,mixed> $lease @param array{birth:string,pid_namespace_id:string} $owner */
    private function candidateMatchesLease(
        array $lease,
        string $instance,
        int $masterPid,
        int $controlPort,
        int $epoch,
        string $token,
        array $owner,
    ): bool {
        return \hash_equals($instance, (string)$lease['instance'])
            && $masterPid === (int)$lease['master_pid']
            && $controlPort === (int)$lease['control_port']
            && $epoch === (int)$lease['master_epoch']
            && \hash_equals(\strtolower($token), (string)$lease['master_token'])
            && \hash_equals($owner['birth'], (string)$lease['master_process_birth'])
            && \hash_equals($owner['pid_namespace_id'], (string)$lease['pid_namespace_id']);
    }

    /** @param array<string,mixed> $lease */
    private function assertNotFuture(array $lease, float $now): void
    {
        $updated = (float)$lease['updated_monotonic'];
        if (!\is_finite($updated) || $updated <= 0.0 || $updated > $now) {
            throw new \RuntimeException('WLS Master lease monotonic timestamp is invalid or future.');
        }
    }

    private function nextSequence(int $sequence): int
    {
        if ($sequence < 1 || $sequence >= PHP_INT_MAX) {
            throw new \RuntimeException('WLS Master lease sequence is exhausted or invalid.');
        }

        return $sequence + 1;
    }

    private function assertRequestedIdentity(
        string $instance,
        int $masterPid,
        int $controlPort,
        int $epoch,
        string $token,
    ): void {
        self::safeInstance($instance);
        if ($masterPid <= 0
            || $controlPort < 1
            || $controlPort > 65_535
            || $epoch <= 0
            || \preg_match('/\A[a-f0-9]{64}\z/Di', $token) !== 1
        ) {
            throw new \RuntimeException('WLS Master lease running identity is incomplete.');
        }
    }

    /** @return array{kind:string,lease?:array<string,mixed>} */
    private function readMutationLease(string $path): array
    {
        $raw = $this->readRawLease($path, true);
        if ($raw === null) {
            return ['kind' => 'absent'];
        }
        if (!\array_key_exists('schema', $raw)) {
            $this->assertLegacyPayload($raw);
            return ['kind' => 'legacy'];
        }

        return ['kind' => 'schema2', 'lease' => $this->assertSchema2Payload($raw)];
    }

    /** @return array<string,mixed>|null */
    private function readExactLease(string $path): ?array
    {
        for ($attempt = 0; ; $attempt++) {
            \clearstatcache(true, $path);
            try {
                $raw = $this->readRawLease($path, false);
                break;
            } catch (\RuntimeException $exception) {
                // heartbeat 原子换代不撤销 owner；只对明确快照碰撞/原子替换元数据竞争重读，安全错误照旧拒绝。
                // 生产实证 2026-12-28：GatewayProjectStateFilesystem::read 在 lstat 撞上 rename 换代时会抛
                // 「WLS Master lease must be one regular non-linked file.」，未纳入重试导致 Worker 单次读取即退出；
                // 且原重试无休眠，3 次尝试在 <1ms 内全部落在同一 rename 窗口内。加 20ms 间隔使其真正跨过发布窗口。
                if ($attempt >= 2 || !\in_array($exception->getMessage(), [
                    'WLS Master lease changed before reading.',
                    'WLS Master lease changed while being read.',
                    'WLS Master lease must be one regular non-linked file.',
                ], true)) {
                    throw $exception;
                }
                \Weline\Framework\Runtime\SchedulerSystem::usleep(20_000);
            }
        }
        if ($raw === null || !\array_key_exists('schema', $raw)) {
            return null;
        }

        return $this->assertSchema2Payload($raw);
    }

    /** @return array<string,mixed>|null */
    private function readRawLease(string $path, bool $allowLegacyMode): ?array
    {
        if ($path === '' || \str_contains($path, "\0")) {
            throw new \RuntimeException('WLS Master lease path is invalid.');
        }
        $this->assertExistingLeaseDirectory(\dirname($path));
        $status = @\lstat($path);
        if (!\is_array($status)) {
            if (\file_exists($path) || \is_link($path)) {
                throw new \RuntimeException('WLS Master lease path is indeterminate or unsafe.');
            }
            return null;
        }
        $this->assertRegularPrivateFile($path, $status, $allowLegacyMode, 'master_lease.json');
        $raw = $this->readLeaseSnapshot($path);
        try {
            $decoded = \json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('WLS Master lease JSON is malformed.', 0, $exception);
        }
        if (!\is_array($decoded) || \array_is_list($decoded)) {
            throw new \RuntimeException('WLS Master lease payload must be one JSON object.');
        }
        if ($allowLegacyMode && \array_key_exists('schema', $decoded)) {
            // A schema-2 credential is never silently repaired from an
            // over-permissive mode. Only the recognized schema-1 migration
            // payload may be read with its historical 0640 mode.
            $this->assertRegularPrivateFile($path, $status, false, 'master_lease.json');
        }

        return $decoded;
    }

    /** 只委托快照读取；目录、私有文件、JSON/schema 与租约身份检查仍由原 owner 执行。 */
    protected function readLeaseSnapshot(string $path): string
    {
        return GatewayProjectStateFilesystem::read($path, self::MAX_PROTECTED_LEASE_BYTES, 'WLS Master lease');
    }

    /** @param array<string,mixed> $lease @return array<string,mixed> */
    private function assertSchema2Payload(array $lease): array
    {
        $fields = \array_keys($lease);
        \sort($fields, SORT_STRING);
        $expected = self::SCHEMA_FIELDS;
        \sort($expected, SORT_STRING);
        if ($fields !== $expected
            || !\is_string($lease['schema'] ?? null)
            || !\hash_equals(self::SCHEMA, $lease['schema'])
            || !\is_string($lease['instance'] ?? null)
            || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $lease['instance']) !== 1
            || !\is_int($lease['master_pid'] ?? null)
            || $lease['master_pid'] <= 0
            || !\is_int($lease['control_port'] ?? null)
            || $lease['control_port'] < 1
            || $lease['control_port'] > 65_535
            || !\is_int($lease['master_epoch'] ?? null)
            || $lease['master_epoch'] <= 0
            || !\is_string($lease['master_token'] ?? null)
            || \preg_match('/\A[a-f0-9]{64}\z/D', $lease['master_token']) !== 1
            || !\is_string($lease['state'] ?? null)
            || !\in_array($lease['state'], [self::STATE_RUNNING, self::STATE_STOPPING], true)
            || !\is_string($lease['host_boot_id'] ?? null)
            || \preg_match('/\A[a-f0-9]{64}\z/D', $lease['host_boot_id']) !== 1
            || (!\is_int($lease['updated_monotonic'] ?? null)
                && !\is_float($lease['updated_monotonic'] ?? null))
            || !\is_finite((float)$lease['updated_monotonic'])
            || (float)$lease['updated_monotonic'] <= 0.0
            || !\is_int($lease['lease_sequence'] ?? null)
            || $lease['lease_sequence'] <= 0
            || !\is_string($lease['master_process_birth'] ?? null)
            || \preg_match('/\A[a-f0-9]{64}\z/D', $lease['master_process_birth']) !== 1
            || !\is_string($lease['pid_namespace_id'] ?? null)
            || ($lease['pid_namespace_id'] !== ''
                && \preg_match(
                    '/\Apid:\[[1-9][0-9]{0,19}\]\z/D',
                    $lease['pid_namespace_id'],
                ) !== 1)
            || !\is_string($lease['diagnostic_updated_at'] ?? null)
            || \preg_match(
                '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D',
                $lease['diagnostic_updated_at'],
            ) !== 1
        ) {
            throw new \RuntimeException('WLS Master lease schema 2 is invalid or contains unknown fields.');
        }

        return $lease;
    }

    /** @param array<string,mixed> $lease */
    private function assertLegacyPayload(array $lease): void
    {
        $fields = \array_keys($lease);
        \sort($fields, SORT_STRING);
        $expected = self::LEGACY_FIELDS;
        \sort($expected, SORT_STRING);
        if ($fields !== $expected
            || !\is_string($lease['instance'] ?? null)
            || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $lease['instance']) !== 1
            || !\is_int($lease['master_pid'] ?? null)
            || !\is_int($lease['control_port'] ?? null)
            || !\is_int($lease['master_epoch'] ?? null)
            || !\is_string($lease['master_token'] ?? null)
            || !\is_string($lease['state'] ?? null)
            || (!\is_int($lease['updated_at'] ?? null) && !\is_float($lease['updated_at'] ?? null))
        ) {
            throw new \RuntimeException('Legacy WLS Master lease is malformed and cannot be replaced safely.');
        }
    }

    /** @param array<string,mixed> $lease */
    private function publishLease(string $path, array $lease): void
    {
        $lease = $this->assertSchema2Payload($lease);
        $json = \json_encode(
            $lease,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_PRETTY_PRINT
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR,
        );
        GatewayProjectStateFilesystem::atomicWrite($path, $json . PHP_EOL, 0600);
    }

    /** @param array<string,mixed> $expected */
    private function assertPublishedGeneration(string $path, array $expected): void
    {
        $published = $this->readExactLease($path);
        if ($published === null
            || (int)$published['lease_sequence'] !== (int)$expected['lease_sequence']
            || !\hash_equals(
                self::canonicalDigest($expected),
                self::canonicalDigest($published),
            )
        ) {
            throw new \RuntimeException('Published WLS Master lease generation did not verify.');
        }
    }

    /** @param array<string,mixed> $payload */
    private static function canonicalDigest(array $payload): string
    {
        \ksort($payload, SORT_STRING);
        $json = \json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        );

        return \is_string($json) ? \hash('sha256', $json) : '';
    }

    /** @template TResult @param \Closure():TResult $operation @return TResult */
    private function withLeaseLock(string $instance, \Closure $operation): mixed
    {
        $directory = \dirname(self::pathForInstance($instance));
        $this->ensurePrivateLeaseDirectory($directory);
        $path = self::lockPathForInstance($instance);
        $handle = $this->openPrivateLock($path);
        $locked = false;
        try {
            $deadline = $this->identity()->monotonicNow() + self::LOCK_WAIT_SEC;
            do {
                if (@\flock($handle, LOCK_EX | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                if ($this->identity()->monotonicNow() >= $deadline) {
                    break;
                }
                SchedulerSystem::usleep(self::LOCK_RETRY_USEC);
            } while (true);
            if (!$locked) {
                throw new \RuntimeException('Timed out acquiring the WLS Master lease lock.');
            }
            $opened = @\fstat($handle);
            $published = @\lstat($path);
            if (!\is_array($opened)
                || !\is_array($published)
                || !self::sameFileIdentity($opened, $published)
            ) {
                throw new \RuntimeException('WLS Master lease lock identity changed after locking.');
            }

            $leasePath = self::pathForInstance($instance);
            // An interrupted first publication (a master killed between staging
            // and rename) leaves a complete uncommitted staging leaf while the
            // paired lease target is absent. The generic recovery collector
            // rightfully refuses to discard that only after-image; without
            // reconciliation every later generation deadlocks on startup.
            // A schema-valid staging payload is the interrupted writer's final
            // lease state (typically the stopping write), so it is adopted as
            // the paired target — preserving epoch lineage for
            // computeNextEpoch(). Anything unparseable holds no lease state and
            // is discarded as uncommitted first-publication staging.
            $this->reconcileInterruptedLeasePublication($leasePath, $instance);
            GatewayProjectStateFilesystem::cleanupAtomicWriteRecoveryBackups(
                $leasePath,
                self::MAX_PROTECTED_LEASE_BYTES,
                'WLS Master lease',
                function (string $contents) use ($leasePath): void {
                    unset($contents);
                    $state = $this->readMutationLease($leasePath);
                    if (($state['kind'] ?? 'absent') === 'absent') {
                        throw new \RuntimeException(
                            'WLS Master lease recovery target is absent.',
                        );
                    }
                },
            );

            return $operation();
        } finally {
            if ($locked) {
                @\flock($handle, LOCK_UN);
            }
            @\fclose($handle);
        }
    }

    /**
     * Reconcile staging leaves left by a hard kill inside the atomic write
     * window while the paired lease target is absent.
     *
     * The caller holds the exclusive lease lock, so no other writer can race
     * this reconciliation. Adoption republishes the payload through the same
     * atomic-write machinery used for every lease generation instead of a bare
     * rename: permissions, size fencing and staging identity are all re-verified
     * on the canonical path.
     */
    private function reconcileInterruptedLeasePublication(string $leasePath, string $instance): void
    {
        if (@\lstat($leasePath) !== false || \file_exists($leasePath) || \is_link($leasePath)) {
            return;
        }
        $directory = \dirname($leasePath);
        if (!\is_dir($directory)) {
            return;
        }
        $prefix = \basename($leasePath) . '.tmp-';
        $candidates = [];
        foreach ((array)@\scandir($directory) as $leaf) {
            if (!\is_string($leaf)
                || !\str_starts_with($leaf, $prefix)
                || \preg_match('/\A[a-f0-9]{24}\z/D', \substr($leaf, \strlen($prefix))) !== 1
            ) {
                continue;
            }
            $candidatePath = $directory . DIRECTORY_SEPARATOR . $leaf;
            $status = @\lstat($candidatePath);
            if (!\is_array($status)) {
                continue;
            }
            $candidates[] = [
                'path' => $candidatePath,
                'mtime' => (float)($status['mtime'] ?? 0),
                'identity' => $status,
            ];
        }
        if ($candidates === []) {
            return;
        }
        \usort(
            $candidates,
            static fn (array $left, array $right): int => $right['mtime'] <=> $left['mtime']
        );

        $adopted = false;
        $sawValidPayload = false;
        foreach ($candidates as $candidate) {
            $raw = null;
            try {
                $raw = GatewayProjectStateFilesystem::read(
                    $candidate['path'],
                    self::MAX_PROTECTED_LEASE_BYTES,
                    'WLS Master lease interrupted staging',
                );
                $decoded = \json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                if (!\is_array($decoded) || \array_is_list($decoded)) {
                    throw new \RuntimeException('interrupted staging payload is not a JSON object');
                }
                $payload = $this->assertSchema2Payload($decoded);
                if ((string)$payload['instance'] !== $instance) {
                    throw new \RuntimeException('interrupted staging payload belongs to another instance');
                }
            } catch (\Throwable) {
                // Unparseable or foreign staging carries no adoptable lease
                // state: it is uncommitted first-publication residue.
                continue;
            }
            $sawValidPayload = true;

            // The payload must still be the same bytes at adoption time; a
            // racing writer would have been serialized by the lease lock, so
            // any drift here is external interference and aborts adoption.
            $statusNow = @\lstat($candidate['path']);
            if (!\is_array($statusNow)
                || (int)($statusNow['ino'] ?? -1) !== (int)($candidate['identity']['ino'] ?? -2)
                || (int)($statusNow['size'] ?? -1) !== (int)($candidate['identity']['size'] ?? -2)
                || \file_exists($leasePath)
                || \is_link($leasePath)
            ) {
                break;
            }
            // Adoption must not republish through atomicWrite: its unresolved
            // artifact guard would reject the write precisely because these
            // staging leaves exist. The candidate bytes were already produced
            // by that same atomic machinery and re-validated above, so the
            // adoption is a plain rename inside the same directory (atomic on
            // POSIX), after pinning the private mode the lease contract
            // requires.
            $mode = (int)($statusNow['mode'] ?? 0);
            if (($mode & 0777) !== 0600 && !@\chmod($candidate['path'], 0600)) {
                break;
            }
            if (!@\rename($candidate['path'], $leasePath)) {
                break;
            }
            $adoptedStatus = @\lstat($leasePath);
            $adopted = \is_array($adoptedStatus)
                && (int)($adoptedStatus['ino'] ?? -1) === (int)($statusNow['ino'] ?? -2);
            break;
        }

        if (!$adopted
            && !$sawValidPayload
            && @\lstat($leasePath) === false
            && !\file_exists($leasePath)
        ) {
            // Nothing adoptable: the leaves are uncommitted first-publication
            // staging and must not deadlock later generations forever. A valid
            // payload whose adoption failed is lineage evidence instead and is
            // preserved for the next generation to retry.
            try {
                GatewayProjectStateFilesystem::discardUnpairedFirstPublicationStaging(
                    $leasePath,
                    self::MAX_PROTECTED_LEASE_BYTES,
                    'WLS Master lease',
                );
            } catch (\Throwable) {
                // Conservative refusal (backup artifacts present, quota, case
                // alias) keeps the deadlock fail-closed exactly as before.
            }
        }
    }

    /** @return resource */
    private function openPrivateLock(string $path)
    {
        $handle = false;
        $created = false;
        $before = false;
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $before = @\lstat($path);
            if (\is_array($before)) {
                $this->assertRegularPrivateFile($path, $before, false, 'master_lease.lock');
                $handle = @\fopen($path, 'r+b');
                $created = false;
            } else {
                if (\file_exists($path) || \is_link($path)) {
                    throw new \RuntimeException('WLS Master lease lock path is unsafe.');
                }
                // umask 022 下 fopen('x+b') 落盘是 0644；随后 fchmod(0600) 之前存在窗口，
                // 并发的 openPrivateLock() 读到 0644 就抛
                // “WLS Master lease file must be private, regular and unlinked”，
                // 经 ChildMasterGuard 放大成 Worker 自治退出（生产 2026-10-30 实测）。
                $handle = self::openExclusivePrivateFile($path);
                $created = \is_resource($handle);
            }
            if (\is_resource($handle)) {
                break;
            }
            SchedulerSystem::usleep(2_000);
        }
        if (!\is_resource($handle)) {
            throw new \RuntimeException('Unable to open the WLS Master lease lock.');
        }
        if ($created && PHP_OS_FAMILY !== 'Windows'
            && !(
                \function_exists('fchmod')
                    ? @\fchmod($handle, 0600)
                    : @\chmod($path, 0600)
            )
        ) {
            @\fclose($handle);
            throw new \RuntimeException('Unable to seal the WLS Master lease lock.');
        }
        $opened = @\fstat($handle);
        $current = @\lstat($path);
        if (!\is_array($opened)
            || !\is_array($current)
            || (!$created && (!\is_array($before) || !self::sameFileIdentity($before, $opened)))
            || !self::sameFileIdentity($opened, $current)
        ) {
            @\fclose($handle);
            throw new \RuntimeException('WLS Master lease lock changed while opening.');
        }
        $this->assertRegularPrivateFile($path, $opened, false, 'master_lease.lock');
        if ($created) {
            if (!@\fflush($handle)
                || (\function_exists('fsync') && !@\fsync($handle))
            ) {
                @\fclose($handle);
                throw new \RuntimeException('Unable to persist the WLS Master lease lock.');
            }
            GatewayProjectStateFilesystem::syncDirectory(\dirname($path));
        }

        return $handle;
    }

    /**
     * 以 0600 原子创建独占文件。
     *
     * `fopen('x+b')` 的落地权限来自 umask（生产实测 644），随后再 fchmod(0600) 必然存在
     * 一个「文件已存在但还不私有」的窗口；并发的 openPrivateLock() 会在窗口内读到 0644
     * 并抛 fail-closed 断言，把一次正常的锁创建放大成 Worker 自治退出。
     * 收窄 umask 后再创建，文件从第一个瞬间就是 0600，窗口消失。
     *
     * @return resource|false
     */
    private static function openExclusivePrivateFile(string $path)
    {
        $previousUmask = \umask(0077);
        try {
            return @\fopen($path, 'x+b');
        } finally {
            \umask($previousUmask);
        }
    }

    private function ensurePrivateLeaseDirectory(string $directory): void
    {
        $root = \rtrim(Env::varDir(), '/\\');
        if ($root === '' || !\str_starts_with($directory . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('WLS Master lease directory escapes the project runtime root.');
        }
        $rootStatus = @\lstat($root);
        if (!\is_array($rootStatus)
            || \is_link($root)
            || ((((int)($rootStatus['mode'] ?? 0)) & 0170000) !== 0040000)
        ) {
            throw new \RuntimeException('WLS project runtime root is unsafe.');
        }
        $relative = \trim((string)\substr($directory, \strlen($root)), '/\\');
        $current = $root;
        foreach (\preg_split('#[/\\\\]+#', $relative) ?: [] as $component) {
            if ($component === '' || $component === '.' || $component === '..') {
                throw new \RuntimeException('WLS Master lease directory component is invalid.');
            }
            $current .= DIRECTORY_SEPARATOR . $component;
            $status = @\lstat($current);
            if (!\is_array($status)) {
                if (\file_exists($current) || \is_link($current) || !@\mkdir($current, 0700)) {
                    throw new \RuntimeException('Unable to create the WLS Master lease directory.');
                }
                $status = @\lstat($current);
            }
            if (!\is_array($status)
                || \is_link($current)
                || ((((int)($status['mode'] ?? 0)) & 0170000) !== 0040000)
                || (PHP_OS_FAMILY !== 'Windows'
                    && (int)($status['uid'] ?? -1) !== (int)($rootStatus['uid'] ?? -2))
            ) {
                throw new \RuntimeException('WLS Master lease directory ownership is unsafe.');
            }
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@\chmod($directory, 0700)) {
                throw new \RuntimeException('Unable to restrict the WLS Master lease directory.');
            }
            $status = @\lstat($directory);
            if (!\is_array($status) || (((int)$status['mode'] & 0777) !== 0700)) {
                throw new \RuntimeException('WLS Master lease directory mode is not private.');
            }
        }
    }

    private function assertExistingLeaseDirectory(string $directory): void
    {
        $root = \rtrim(Env::varDir(), '/\\');
        if ($root === ''
            || !\str_starts_with($directory . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)
        ) {
            throw new \RuntimeException('WLS Master lease directory escapes the project runtime root.');
        }
        $rootStatus = @\lstat($root);
        if (!\is_array($rootStatus)
            || \is_link($root)
            || ((((int)($rootStatus['mode'] ?? 0)) & 0170000) !== 0040000)
        ) {
            throw new \RuntimeException('WLS project runtime root is unsafe.');
        }
        $relative = \trim((string)\substr($directory, \strlen($root)), '/\\');
        $current = $root;
        foreach (\preg_split('#[/\\\\]+#', $relative) ?: [] as $component) {
            if ($component === '' || $component === '.' || $component === '..') {
                throw new \RuntimeException('WLS Master lease directory component is invalid.');
            }
            $current .= DIRECTORY_SEPARATOR . $component;
            $status = @\lstat($current);
            if (!\is_array($status)
                || \is_link($current)
                || ((((int)($status['mode'] ?? 0)) & 0170000) !== 0040000)
                || (PHP_OS_FAMILY !== 'Windows'
                    && (int)($status['uid'] ?? -1) !== (int)($rootStatus['uid'] ?? -2))
            ) {
                throw new \RuntimeException('WLS Master lease directory ownership is unsafe.');
            }
        }
        $status = @\lstat($directory);
        if (!\is_array($status)
            || (PHP_OS_FAMILY !== 'Windows' && (((int)$status['mode'] & 0777) !== 0700))
        ) {
            throw new \RuntimeException('WLS Master lease directory is not private.');
        }
    }

    /**
     * 文件私有性断言（lease 文件与 lease 锁共用）。
     *
     * 现场故障：2026-10-30 03:15/04:07 UTC Worker 因本断言失败而「自治退出」并被反复
     * 重建（Nginx connect() failed 突发），但事后 stat 三根的 lease 都是 600/uid=1000/nlink=1
     * —— 说明读到的是**瞬时中间态**（mtime/mode/nlink/父目录 lstat 抖动）。
     *
     * 因此判据不做任何放宽（持续不安全照旧抛），只把「单次采样」改成
     * 「3 次采样、间隔 50ms」——与 MasterChildCredentialStore::assertPrivateFile() 的既有做法一致：
     * 瞬时翻转被第二次采样吃掉，持续异常 100% 抛；异常里带 address + observed 便于定论。
     *
     * @param array<string|int,mixed> $status
     */
    private function assertRegularPrivateFile(
        string $path,
        array $status,
        bool $allowLegacyMode,
        string $address = ''
    ): void {
        $lastObserved = [];
        for ($attempt = 1; ; ++$attempt) {
            $mode = (int)($status['mode'] ?? 0);
            $parent = @\lstat(\dirname($path));
            if (!\is_link($path)
                && \is_array($parent)
                && (($mode & 0170000) === 0100000)
                && (int)($status['nlink'] ?? 0) === 1
                && (PHP_OS_FAMILY === 'Windows'
                    || ((int)($status['uid'] ?? -1) === (int)($parent['uid'] ?? -2)
                        && ($allowLegacyMode
                            ? \in_array(($mode & 0777), [0600, 0640], true)
                            : (($mode & 0777) === 0600))))
            ) {
                return;
            }

            $lastObserved = [
                'address' => $address !== '' ? $address : \basename($path),
                'attempt' => $attempt,
                'mode' => \sprintf('%o', $mode & 0777),
                'type' => \sprintf('%o', $mode & 0170000),
                'nlink' => (int)($status['nlink'] ?? -1),
                'uid' => (int)($status['uid'] ?? -1),
                'parent_uid' => \is_array($parent) ? (int)($parent['uid'] ?? -1) : -1,
                'path_is_link' => \is_link($path),
            ];
            if ($attempt >= self::PRIVATE_FILE_ASSERT_ATTEMPTS) {
                break;
            }

            SchedulerSystem::usleep(self::PRIVATE_FILE_ASSERT_RETRY_USEC);
            \clearstatcache(true, $path);
            $refreshed = @\lstat($path);
            if (!\is_array($refreshed)) {
                // 文件在重采样窗口内消失：交给上层按「缺失/被替换」处理，不在这里自造状态。
                return;
            }
            $status = $refreshed;
        }

        throw new \RuntimeException(
            'WLS Master lease file must be private, regular and unlinked.'
            . ' observed=' . \json_encode($lastObserved, JSON_UNESCAPED_SLASHES)
        );
    }

    /** @param array<string|int,mixed> $left @param array<string|int,mixed> $right */
    private static function sameFileIdentity(array $left, array $right): bool
    {
        foreach (['dev', 'ino', 'mode', 'nlink'] as $field) {
            if (!\array_key_exists($field, $left)
                || !\array_key_exists($field, $right)
                || (int)$left[$field] !== (int)$right[$field]
            ) {
                return false;
            }
        }

        return true;
    }

    private function identity(): MasterLeaseRuntimeIdentity
    {
        return $this->runtimeIdentity ?? new MasterLeaseRuntimeIdentity();
    }

    /** @param list<mixed> $arguments */
    private static function namedArgument(array $arguments, string $name): string
    {
        $prefix = '--' . $name . '=';
        foreach ($arguments as $argument) {
            if (!\is_scalar($argument)) {
                continue;
            }
            $argument = (string)$argument;
            if (\str_starts_with($argument, $prefix)) {
                return \trim((string)\substr($argument, \strlen($prefix)), " \t\n\r\0\x0B\"'");
            }
        }

        return '';
    }

    private static function validOpaqueIdentity(string $value): bool
    {
        return \preg_match('/\A[A-Za-z0-9_.:-]{1,160}\z/D', $value) === 1;
    }

    private static function sameLexicalPath(string $left, string $right): bool
    {
        $left = \str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $left);
        $right = \str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $right);

        return PHP_OS_FAMILY === 'Windows'
            ? \strcasecmp($left, $right) === 0
            : \hash_equals($left, $right);
    }

    private static function diagnosticWallTime(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function safeInstance(string $instance): string
    {
        if (\preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $instance) !== 1
            || $instance === '.'
            || $instance === '..'
        ) {
            throw new \InvalidArgumentException('WLS instance name is invalid for a Master lease.');
        }

        return $instance;
    }
}
