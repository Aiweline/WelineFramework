<?php
declare(strict_types=1);

namespace Weline\Server\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\System\Process\Processer;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Service\Control\IpcControlGateway;
use Weline\Server\Service\Contract\ServerInstanceInfo;
use Weline\Server\Service\Contract\ServiceInfo;
use Weline\Server\Service\Contract\ServiceInstance;
use Weline\Server\Service\Edge\EdgeAdapterInterface;
use Weline\Server\Service\Edge\Gateway\GatewayProjectEndpointReader;
use Weline\Server\Service\Edge\Gateway\GatewayProjectStateFilesystem;
use Weline\Server\Service\Edge\Gateway\ProjectServingManifestStore;
use Weline\Server\Service\Edge\Nginx\ManagedNginxPublicOrigin;
use Weline\Server\Service\Edge\PureWlsPublicOrigin;
use Weline\Server\Service\Runtime\HttpProtocolSelection;
use Weline\Server\Service\Runtime\RuntimeSelection;
use Weline\Server\Service\Runtime\VerifiedPersistentFileLock;
use Weline\Server\Service\Runtime\ServerLifecycleOperationLock;

/**
 * 服务器实例管理器（单一职责）
 *
 * 统一管理所有 WLS 实例信息的读取、写入、更新。
 * 所有命令（stop、status、restart、listing 等）都应该通过此类获取实例信息，
 * 而不是直接解析实例文件。
 *
 * SOLID 原则：
 * - 单一职责：只负责实例信息的管理
 * - 开闭原则：运行拓扑由 Master registry 扩展，本类只保存 Master endpoint/config
 * - 依赖倒置：命令依赖此接口而非具体字段名
 */
class ServerInstanceManager
{
    private const MAX_ATOMIC_JSON_BYTES = 16 * 1024 * 1024;
    private const MAX_VALIDATED_JSON_RECOVERY_ARTIFACTS = 128;
    private const MAX_VALIDATED_JSON_DIRECTORY_ENTRIES = 16384;
    private const INACTIVE_CLEANUP_LOCK_WAIT_SECONDS = 0.05;
    private const FORCE_CLEANUP_LOCK_WAIT_SECONDS = 2.0;
    private const MAX_INACTIVE_CLEANUP_SELECTED_PIDS = 512;
    private const MAX_INACTIVE_CLEANUP_EXCEPTION_BYTES = 1_048_576;
    public const GATEWAY_ENDPOINT_NAMESPACE_LOCK = '.wls-endpoint-capacity.lock';

    private readonly MasterLeaseManager $masterLeaseManager;

    private ?float $endpointPublicationDeadlineMonotonic = null;

    public function __construct(?MasterLeaseManager $masterLeaseManager = null)
    {
        $this->masterLeaseManager = $masterLeaseManager ?? new MasterLeaseManager();
    }

    public function setEndpointPublicationDeadlineMonotonic(
        ?float $deadlineMonotonic,
    ): self {
        if ($deadlineMonotonic !== null
            && (!\is_finite($deadlineMonotonic) || $deadlineMonotonic < 0.0)
        ) {
            throw new \InvalidArgumentException(
                'WLS endpoint publication deadline is invalid.',
            );
        }
        $this->endpointPublicationDeadlineMonotonic = $deadlineMonotonic;
        return $this;
    }

    /** 实例信息存储相对路径（相对 VAR_DIR） */
    public const INSTANCE_SUBDIR = 'server' . \DIRECTORY_SEPARATOR . 'instances' . \DIRECTORY_SEPARATOR;

    /** 服务角色显示名称映射 */
    private const ROLE_DISPLAY_NAMES = [
        'session_server' => 'Session Server',
        'worker' => 'HTTP Worker',
        'dispatcher' => 'Dispatcher',
        'redirect' => 'HTTP Redirect',
        'maintenance' => 'Maintenance Worker',
        'memory_server' => 'Memory Service',
        'memory_cache' => 'Memory Cache Service',
        'memory_session' => 'Memory Session Service',
    ];

    /**
     * 获取实例信息目录
     */
    public function getInstanceDir(): string
    {
        return Env::varDir() . self::INSTANCE_SUBDIR;
    }

    /**
     * 获取实例文件路径
     */
    public function getInstanceFile(string $name): string
    {
        return $this->getInstanceDir() . $name . '.json';
    }

    /**
     * 检查实例是否存在
     */
    public function hasInstance(string $name): bool
    {
        return $this->getRawInstanceData($name) !== null;
    }

    /**
     * 获取实例的完整信息（统一入口）
     *
     * 所有命令都应该通过此方法获取实例信息，而不是直接解析实例文件。
     */
    public function getInstanceInfo(string $name, bool $validateStale = true): ?ServerInstanceInfo
    {
        return $this->getInstanceInfoUsingIpcTimeout($name, $validateStale, 1.5);
    }

    public function getInstanceInfoWithIpcTimeout(string $name, bool $validateStale, float $ipcTimeout): ?ServerInstanceInfo
    {
        return $this->getInstanceInfoUsingIpcTimeout($name, $validateStale, $ipcTimeout);
    }

    private function getInstanceInfoUsingIpcTimeout(string $name, bool $validateStale, float $ipcTimeout): ?ServerInstanceInfo
    {
        $rawData = $this->getRawInstanceData($name);
        if ($rawData === null) {
            return null;
        }

        // A detached launcher can publish the PID as observed from its outer
        // namespace while the running Master and every control-plane client
        // observe the namespace-local PID. The protected, heartbeat-backed
        // Master lease is the current runtime authority and is already fenced
        // by instance, epoch and exact managed-process identity. Overlay it
        // before building any live view so Benchmark/status/lifecycle callers
        // do not reject a healthy Master merely because the durable endpoint
        // still contains the launcher's outer PID.
        $rawData = $this->overlayLiveMasterLease($name, $rawData);

        // A stopped endpoint is persisted as restart configuration, not as a
        // live runtime authority. Do not rehydrate strict runtime_selection
        // for an inactive record merely because another instance is scanning
        // ports/status. Keep suspicious stopped records visible only when an
        // exact tracked process is still alive.
        if ($validateStale
            && $this->shouldPurgeStoppedInstanceRecord($rawData)
            && !$this->hasTrackedRunningProcess($name, $rawData)
        ) {
            return null;
        }

        $info = $this->buildInstanceInfo($name, $rawData, $ipcTimeout);
        if ($validateStale && $this->isStaleInstanceRecord($name, $rawData, $info)) {
            return null;
        }

        return $info;
    }

    /**
     * 获取所有实例的完整信息
     *
     * @return ServerInstanceInfo[]
     */
    public function getAllInstanceInfo(bool $validateStale = true): array
    {
        $instances = [];
        foreach ($this->listRawInstanceNames() as $name) {
            $info = $this->getInstanceInfo($name, $validateStale);
            if ($info !== null) {
                $instances[$name] = $info;
            }
        }
        return $instances;
    }

    /**
     * 获取所有实例名称
     *
     * @return string[]
     */
    public function listInstanceNames(bool $validateStale = true): array
    {
        return \array_keys($this->getAllInstanceInfo($validateStale));
    }

    /**
     * 控制面快路径：仅列出实例文件名，不做陈旧实例实时校验。
     *
     * 用于 reload/cache-clear 这类 CLI/IPC 调度前置判断，避免被 Windows 进程探测拖慢。
     *
     * @return string[]
     */
    public function listPersistedInstanceNames(): array
    {
        return $this->listRawInstanceNames();
    }

    /**
     * Resolve a user-provided instance name against persisted instances.
     *
     * Exact matches win first. If there is no exact hit, a unique
     * case-insensitive prefix match is accepted.
     */
    public function resolvePersistedInstanceName(string $name): ?string
    {
        $name = \trim($name);
        if ($name === '') {
            return null;
        }

        $persistedNames = $this->listPersistedInstanceNames();
        if ($persistedNames === []) {
            return null;
        }

        foreach ($persistedNames as $candidate) {
            if ($candidate === $name) {
                return $candidate;
            }
        }

        $lowerName = \strtolower($name);
        $caseInsensitiveExactMatches = [];
        $prefixMatches = [];

        foreach ($persistedNames as $candidate) {
            $candidateLower = \strtolower($candidate);
            if ($candidateLower === $lowerName) {
                $caseInsensitiveExactMatches[] = $candidate;
                continue;
            }

            if (\str_starts_with($candidateLower, $lowerName)) {
                $prefixMatches[] = $candidate;
            }
        }

        if (\count($caseInsensitiveExactMatches) === 1) {
            return $caseInsensitiveExactMatches[0];
        }

        if (\count($prefixMatches) === 1) {
            return $prefixMatches[0];
        }

        return null;
    }

    /**
     * Return the closest persisted instance names for a user-provided input.
     *
     * Prefix matches are preferred, then substring matches, then short-edit-distance
     * candidates. The result is deterministic and trimmed to $limit items.
     *
     * @return string[]
     */
    public function suggestPersistedInstanceNames(string $name, int $limit = 3): array
    {
        $name = \trim($name);
        if ($name === '' || $limit <= 0) {
            return [];
        }

        $persistedNames = $this->listPersistedInstanceNames();
        if ($persistedNames === []) {
            return [];
        }

        $lowerName = \strtolower($name);
        $thresholdBase = \max(2, (int) \floor(\strlen($lowerName) / 3));
        $ranked = [];

        foreach ($persistedNames as $candidate) {
            $candidateLower = \strtolower($candidate);
            $score = null;
            $position = 0;

            if ($candidateLower === $lowerName) {
                $score = 0;
            } elseif (\str_starts_with($candidateLower, $lowerName)) {
                $score = 10 + (\strlen($candidateLower) - \strlen($lowerName));
            } else {
                $containsPos = \strpos($candidateLower, $lowerName);
                if ($containsPos !== false) {
                    $score = 30 + $containsPos;
                    $position = $containsPos;
                } else {
                    $distance = \levenshtein($lowerName, $candidateLower);
                    $threshold = \max($thresholdBase, (int) \floor(\strlen($candidateLower) / 3));
                    if ($distance > $threshold) {
                        continue;
                    }
                    $score = 60 + $distance;
                }
            }

            $ranked[] = [
                'name' => $candidate,
                'score' => $score,
                'position' => $position,
                'length' => \strlen($candidateLower),
            ];
        }

        \usort($ranked, static function (array $left, array $right): int {
            if ($left['score'] !== $right['score']) {
                return $left['score'] <=> $right['score'];
            }

            if ($left['position'] !== $right['position']) {
                return $left['position'] <=> $right['position'];
            }

            if ($left['length'] !== $right['length']) {
                return $left['length'] <=> $right['length'];
            }

            return \strcmp($left['name'], $right['name']);
        });

        return \array_values(\array_map(
            static fn(array $item): string => $item['name'],
            \array_slice($ranked, 0, $limit)
        ));
    }

    /**
     * 清理所有陈旧的实例记录
     */
    public function cleanupStaleInstances(): int
    {
        $cleaned = 0;

        foreach ($this->listRawInstanceNames() as $name) {
            $rawData = $this->getRawInstanceData($name);
            if ($rawData === null) {
                continue;
            }

            $info = $this->buildInstanceInfo($name, $rawData);
            if ($this->isStaleInstanceRecord($name, $rawData, $info)) {
                if ($this->cleanupStaleInstanceArtifacts($name, $rawData)) {
                    $cleaned++;
                }
            }
        }

        return $cleaned;
    }

    public function cleanupInactiveInstances(): array
    {
        $cleanedNames = [];

        foreach ($this->listRawInstanceNames() as $name) {
            if ($this->cleanupInactiveInstance($name)) {
                $cleanedNames[] = $name;
            }
        }

        return $cleanedNames;
    }

    /**
     * Safely remove one exact offline instance generation without signalling
     * any process. A live process, held lifecycle/start lock, changed endpoint,
     * or unverifiable artifact makes this operation fail closed.
     */
    public function cleanupInactiveInstance(string $name): bool
    {
        self::assertGatewayEndpointName($name);
        $selected = $this->selectInactiveCleanupEndpoint($name);

        return $selected !== null
            && $this->purgeInactiveInstanceTransaction($name, $selected);
    }

    /**
     * Operator-forced retirement for one named instance after an explicit
     * `-clean -f` (or equivalent). Tries the safe offline transaction first;
     * only then retires corrupt/unparseable endpoints and indeterminate lock
     * probes. Still never signals processes and still refuses a provably held
     * lifecycle/start flock or a live tracked process for this instance.
     */
    public function forceCleanupInstance(string $name): bool
    {
        self::assertGatewayEndpointName($name);
        if ($this->cleanupInactiveInstance($name)) {
            return true;
        }

        $endpointPath = $this->getInstanceFile($name);
        $pidPath = $this->getPidFile($name);
        $exceptionPath = MasterProcess::getServiceExceptionFile($name);
        $hasResidue = \is_file($endpointPath)
            || \is_link($endpointPath)
            || \is_file($pidPath)
            || \is_link($pidPath)
            || \is_file($exceptionPath)
            || \is_link($exceptionPath);
        if (!$hasResidue) {
            return true;
        }

        return $this->purgeForcedInstanceArtifacts($name);
    }

    /**
     * Detect live presence that would make `forceCleanupInstance()` refuse, even
     * when IPC `isInstanceRunning()` and `ServerInstanceInfo::isMasterRunning()`
     * are false (busy control plane, or Master cmdline without `--launch-id`).
     *
     * Used by `server:start -clean -f` so it always runs `server:stop -f` first
     * when a live lease, tracked PID, control port, or held lifecycle/start
     * flock still belongs to this instance.
     */
    public function hasForceCleanBlockingPresence(string $name): bool
    {
        self::assertGatewayEndpointName($name);

        $rawData = null;
        try {
            $rawData = $this->getRawInstanceData($name);
        } catch (\Throwable) {
            $rawData = null;
        }

        if (\is_array($rawData) && $this->hasTrackedRunningProcess($name, $rawData, null)) {
            return true;
        }

        try {
            if ($this->isInstanceIpcControllable($name)) {
                return true;
            }
        } catch (\Throwable) {
            // Port probes may fail closed; continue with lock checks.
        }

        $lifecyclePath = ServerLifecycleOperationLock::pathForInstance($name);
        $startPath = Env::varDir() . 'server' . DS . 'locks' . DS . 'start_' . $name . '.lock';
        if (VerifiedPersistentFileLock::isHeld($lifecyclePath) === true
            || VerifiedPersistentFileLock::isHeld($startPath) === true
        ) {
            return true;
        }

        return false;
    }

    private function shouldPurgeStoppedInstanceRecord(array $rawData): bool
    {
        $lifecycleState = (string)($rawData['lifecycle_state'] ?? $rawData['startup_phase'] ?? '');
        return \in_array($lifecycleState, ['stopped', 'stale_cleanup', 'master_exited'], true);
    }

    /**
     * Select one immutable endpoint generation before entering the lifecycle
     * transaction. Both content and file identity are fences: an atomic
     * publication, an in-place rewrite, or a disappearing endpoint invalidates
     * this selection and forces the caller to defer cleanup.
     *
     * @return array{
     *   data:array<string,mixed>,
     *   digest:string,
     *   identity:array<string|int,mixed>
     * }|null
     */
    private function selectInactiveCleanupEndpoint(string $name): ?array
    {
        $file = $this->getInstanceFile($name);
        $before = @\lstat($file);
        if (!\is_array($before)
            || \is_link($file)
            || ((((int)($before['mode'] ?? 0)) & 0170000) !== 0100000)
            || (int)($before['nlink'] ?? 0) !== 1
        ) {
            return null;
        }

        try {
            $data = $this->getRawInstanceData($name);
            $after = @\lstat($file);
            if ($data === null
                || !\is_array($after)
                || !self::sameValidatedJsonFileState($before, $after)
            ) {
                return null;
            }
            return [
                'data' => $data,
                'digest' => self::inactiveCleanupEndpointDigest($data),
                'identity' => $after,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Destructive force-clean is one fenced lifecycle transaction:
     * lifecycle -> persistent start lock -> endpoint namespace -> endpoint
     * JSON lock. Every observation is repeated after lock acquisition, and
     * the endpoint removal itself is a semantic + inode compare-and-swap.
     *
     * @param array{
     *   data:array<string,mixed>,
     *   digest:string,
     *   identity:array<string|int,mixed>
     * } $selected
     */
    private function purgeInactiveInstanceTransaction(string $name, array $selected): bool
    {
        $lockDir = Env::varDir() . 'server' . DS . 'locks' . DS;
        $lifecyclePath = ServerLifecycleOperationLock::pathForInstance($name);
        $startPath = $lockDir . 'start_' . $name . '.lock';
        // Force-clean is never a legitimate re-entrant lifecycle action. A
        // held, unsafe, or indeterminate stable lock therefore vetoes cleanup
        // before any diagnostic payload can be rewritten. The subsequent
        // acquisitions close the probe-to-lock race.
        if (VerifiedPersistentFileLock::isHeld($lifecyclePath) !== false
            || VerifiedPersistentFileLock::isHeld($startPath) !== false
        ) {
            return false;
        }
        $lifecycleLock = new ServerLifecycleOperationLock();
        if (!$lifecycleLock->acquire(
            $name,
            'force-clean',
            self::INACTIVE_CLEANUP_LOCK_WAIT_SECONDS,
        )) {
            return false;
        }

        if (!\is_dir($lockDir)
            && !@\mkdir($lockDir, 0755, true)
            && !\is_dir($lockDir)
        ) {
            $lifecycleLock->release();
            return false;
        }
        $startLock = VerifiedPersistentFileLock::acquire(
            $startPath,
            self::INACTIVE_CLEANUP_LOCK_WAIT_SECONDS,
            static fn(): array => [
                'pid' => \getmypid(),
                'instance' => $name,
                'purpose' => 'force_clean',
                'started_at' => \date('Y-m-d H:i:s'),
            ],
        );
        if (!\is_resource($startLock)) {
            $lifecycleLock->release();
            return false;
        }

        try {
            $current = $this->selectInactiveCleanupEndpoint($name);
            if (!$this->sameInactiveCleanupEndpoint($selected, $current)) {
                return false;
            }
            $rawData = $current['data'];

            // A fresh lease, a live exact process identity, or a replacement
            // generation is a cleanup veto. No PID is ever signalled here.
            if ($this->hasTrackedRunningProcess($name, $rawData, null)) {
                return false;
            }
            if (!$this->shouldPurgeStoppedInstanceRecord($rawData)) {
                $status = $this->getMasterIpcStatusResult($name, 0.5);
                if (($status['success'] ?? false) === true
                    && (bool)($status['data']['running'] ?? false)
                ) {
                    return false;
                }
                $current = $this->selectInactiveCleanupEndpoint($name);
                if (!$this->sameInactiveCleanupEndpoint($selected, $current)) {
                    return false;
                }
                $rawData = $current['data'];
                if ($this->hasTrackedRunningProcess($name, $rawData, null)) {
                    return false;
                }
            }

            $managedLeases = $this->selectInactiveCleanupManagedLeases(
                $name,
                $rawData,
            );
            if ($managedLeases === null) {
                return false;
            }
            $pidArtifact = $this->selectInactiveCleanupArtifact(
                $this->getPidFile($name),
                64,
                'WLS instance PID sidecar',
            );
            $exceptionArtifact = $this->selectInactiveCleanupArtifact(
                MasterProcess::getServiceExceptionFile($name),
                self::MAX_INACTIVE_CLEANUP_EXCEPTION_BYTES,
                'WLS instance exception sidecar',
            );

            // Re-observe after every potentially slow probe. This is the last
            // endpoint identity admitted into the CAS removal below.
            $current = $this->selectInactiveCleanupEndpoint($name);
            if (!$this->sameInactiveCleanupEndpoint($selected, $current)
                || $this->hasTrackedRunningProcess($name, $current['data'], null)
            ) {
                return false;
            }

            // Serving references are retired before the endpoint commit. If
            // this process crashes during the authority-last retirement, the
            // stopped endpoint remains discoverable and the next force-clean
            // replays the exact same fenced generation.
            $this->retireInactiveServingManifestReferences(
                $name,
                $current['data'],
            );
            $current = $this->selectInactiveCleanupEndpoint($name);
            if (!$this->sameInactiveCleanupEndpoint($selected, $current)
                || $this->hasTrackedRunningProcess($name, $current['data'], null)
            ) {
                return false;
            }

            $file = $this->getInstanceFile($name);
            $validator = self::inactiveCleanupEndpointValidator($name);
            $removed = GatewayProjectStateFilesystem::withExclusiveLock(
                \rtrim($this->getInstanceDir(), '/\\') . DIRECTORY_SEPARATOR
                    . self::GATEWAY_ENDPOINT_NAMESPACE_LOCK,
                static function () use (
                    $file,
                    $selected,
                    $validator,
                ): bool {
                    $lockedIdentity = @\lstat($file);
                    if (!\is_array($lockedIdentity)
                        || !self::sameValidatedJsonFileState(
                            $selected['identity'],
                            $lockedIdentity,
                        )
                    ) {
                        return false;
                    }
                    return self::removeValidatedJsonFileIf(
                        $file,
                        static fn(array $candidate): bool => \hash_equals(
                            $selected['digest'],
                            self::inactiveCleanupEndpointDigest($candidate),
                        ),
                        $validator,
                        'WLS inactive instance endpoint',
                        GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES,
                        self::INACTIVE_CLEANUP_LOCK_WAIT_SECONDS,
                    );
                },
                waitTimeoutSeconds: self::INACTIVE_CLEANUP_LOCK_WAIT_SECONDS,
            );
            if (!$removed) {
                return false;
            }

            // Endpoint removal is the commit point. Residue retirement remains
            // inside the lifecycle/start fence and uses only frozen identities;
            // a concurrent replacement is preserved instead of name-swept.
            $this->removeInactiveCleanupArtifact($pidArtifact);
            $this->removeInactiveCleanupArtifact($exceptionArtifact);
            foreach ($managedLeases as $lease) {
                if (Processer::probeProcessState($lease['pid'], true)
                    !== Processer::PROCESS_STATE_EXITED
                ) {
                    continue;
                }
                Processer::removeManagedProcessLeaseRecord(
                    $lease['pid'],
                    $lease['process_name'],
                    $lease['launch_id'],
                );
            }
            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            @\flock($startLock, LOCK_UN);
            @\fclose($startLock);
            $lifecycleLock->release();
        }
    }

    /**
     * Forced artifact retirement after the safe offline transaction failed.
     * Provably held flocks and live tracked processes still veto; corrupt JSON
     * and indeterminate lock probes do not.
     */
    private function purgeForcedInstanceArtifacts(string $name): bool
    {
        $lockDir = Env::varDir() . 'server' . DS . 'locks' . DS;
        $lifecyclePath = ServerLifecycleOperationLock::pathForInstance($name);
        $startPath = $lockDir . 'start_' . $name . '.lock';
        if (VerifiedPersistentFileLock::isHeld($lifecyclePath) === true
            || VerifiedPersistentFileLock::isHeld($startPath) === true
        ) {
            return false;
        }

        $lifecycleLock = new ServerLifecycleOperationLock();
        if (!$lifecycleLock->acquire(
            $name,
            'force-clean',
            self::FORCE_CLEANUP_LOCK_WAIT_SECONDS,
        )) {
            return false;
        }

        if (!\is_dir($lockDir)
            && !@\mkdir($lockDir, 0755, true)
            && !\is_dir($lockDir)
        ) {
            $lifecycleLock->release();
            return false;
        }
        $startLock = VerifiedPersistentFileLock::acquire(
            $startPath,
            self::FORCE_CLEANUP_LOCK_WAIT_SECONDS,
            static fn(): array => [
                'pid' => \getmypid(),
                'instance' => $name,
                'purpose' => 'force_clean_forced',
                'started_at' => \date('Y-m-d H:i:s'),
            ],
        );
        if (!\is_resource($startLock)) {
            $lifecycleLock->release();
            return false;
        }

        try {
            $rawData = null;
            try {
                $rawData = $this->getRawInstanceData($name);
            } catch (\Throwable) {
                $rawData = null;
            }
            if (\is_array($rawData)
                && $this->hasTrackedRunningProcess($name, $rawData, null)
            ) {
                return false;
            }
            if ($this->readLiveMasterLease($name, \is_array($rawData) ? $rawData : [])
                !== null
            ) {
                return false;
            }

            if (\is_array($rawData)) {
                try {
                    $this->retireInactiveServingManifestReferences($name, $rawData);
                } catch (\Throwable) {
                    // Serving residue is best-effort under forced cleanup.
                }
            }

            if (!$this->forceRemoveNamedInstanceEndpoint($name)) {
                return false;
            }

            $this->forceRemoveNamedRegularFile(
                $this->getPidFile($name),
                'WLS instance PID sidecar',
            );
            $this->forceRemoveNamedRegularFile(
                MasterProcess::getServiceExceptionFile($name),
                'WLS instance exception sidecar',
            );

            if (\is_array($rawData)) {
                $managedLeases = $this->selectInactiveCleanupManagedLeases(
                    $name,
                    $rawData,
                );
                if (\is_array($managedLeases)) {
                    foreach ($managedLeases as $lease) {
                        if (Processer::probeProcessState($lease['pid'], true)
                            !== Processer::PROCESS_STATE_EXITED
                        ) {
                            continue;
                        }
                        Processer::removeManagedProcessLeaseRecord(
                            $lease['pid'],
                            $lease['process_name'],
                            $lease['launch_id'],
                        );
                    }
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            @\flock($startLock, LOCK_UN);
            @\fclose($startLock);
            $lifecycleLock->release();
        }
    }

    private function forceRemoveNamedInstanceEndpoint(string $name): bool
    {
        $file = $this->getInstanceFile($name);
        if (!\is_file($file) && !\is_link($file)) {
            return true;
        }
        if (\is_link($file)) {
            return false;
        }

        $selected = $this->selectInactiveCleanupEndpoint($name);
        $validator = self::inactiveCleanupEndpointValidator($name);

        return (bool) GatewayProjectStateFilesystem::withExclusiveLock(
            \rtrim($this->getInstanceDir(), '/\\') . DIRECTORY_SEPARATOR
                . self::GATEWAY_ENDPOINT_NAMESPACE_LOCK,
            function () use ($file, $selected, $validator, $name): bool {
                if ($selected !== null) {
                    $lockedIdentity = @\lstat($file);
                    if (\is_array($lockedIdentity)
                        && self::sameValidatedJsonFileState(
                            $selected['identity'],
                            $lockedIdentity,
                        )
                    ) {
                        $removed = self::removeValidatedJsonFileIf(
                            $file,
                            static fn(array $candidate): bool => \hash_equals(
                                $selected['digest'],
                                self::inactiveCleanupEndpointDigest($candidate),
                            ),
                            $validator,
                            'WLS forced inactive instance endpoint',
                            GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES,
                            self::FORCE_CLEANUP_LOCK_WAIT_SECONDS,
                        );
                        if ($removed) {
                            return true;
                        }
                    }
                }

                $identity = @\lstat($file);
                if (!\is_array($identity)) {
                    return !\file_exists($file) && !\is_link($file);
                }
                if (\is_link($file)
                    || ((((int)($identity['mode'] ?? 0)) & 0170000) !== 0100000)
                ) {
                    return false;
                }

                try {
                    return GatewayProjectStateFilesystem::removeRegular(
                        $file,
                        'WLS forced inactive instance endpoint [' . $name . ']',
                        $identity,
                    );
                } catch (\Throwable) {
                    return false;
                }
            },
            waitTimeoutSeconds: self::FORCE_CLEANUP_LOCK_WAIT_SECONDS,
        );
    }

    private function forceRemoveNamedRegularFile(string $path, string $label): void
    {
        if ($path === '' || \str_contains($path, "\0")) {
            return;
        }
        if (!\is_file($path) && !\is_link($path)) {
            return;
        }
        if (\is_link($path)) {
            return;
        }
        try {
            $identity = @\lstat($path);
            if (!\is_array($identity)
                || ((((int)($identity['mode'] ?? 0)) & 0170000) !== 0100000)
            ) {
                return;
            }
            GatewayProjectStateFilesystem::removeRegular($path, $label, $identity);
        } catch (\Throwable) {
            // Sidecar residue after endpoint commit remains diagnostic evidence.
        }
    }

    /** @param array<string,mixed> $rawData */
    protected function retireInactiveServingManifestReferences(
        string $name,
        array $rawData,
    ): void {
        $gateway = \is_array($rawData['gateway'] ?? null)
            ? $rawData['gateway']
            : [];
        $generation = (int)($gateway['serving_manifest_generation'] ?? 0);
        $digest = \strtolower(\trim((string)(
            $gateway['serving_manifest_digest'] ?? ''
        )));
        if ($generation === 0 && $digest === '') {
            return;
        }
        $gatewayInstanceId = \trim((string)($gateway['instance_id'] ?? $name));
        if (!\hash_equals($name, $gatewayInstanceId)
            || $generation < 1
            || \preg_match('/\A[a-f0-9]{64}\z/D', $digest) !== 1
        ) {
            throw new \RuntimeException(
                'Inactive endpoint serving manifest proof is invalid.',
            );
        }
        (new ProjectServingManifestStore((string)BP))
            ->retireInactiveInstanceReferences(
                $name,
                $generation,
                $digest,
                terminalEndpointFence: [
                    'project_uuid' => (string)($gateway['project_uuid'] ?? ''),
                    'instance_generation' => (int)(
                        $gateway['instance_generation'] ?? 0
                    ),
                    'master_epoch' => (int)($rawData['master_epoch'] ?? 0),
                    'launch_id' => (string)($gateway['launch_id'] ?? ''),
                ],
            );
    }

    /**
     * @param array{
     *   data:array<string,mixed>,digest:string,identity:array<string|int,mixed>
     * } $expected
     * @param array{
     *   data:array<string,mixed>,digest:string,identity:array<string|int,mixed>
     * }|null $current
     */
    private function sameInactiveCleanupEndpoint(array $expected, ?array $current): bool
    {
        return $current !== null
            && \hash_equals($expected['digest'], $current['digest'])
            && self::sameValidatedJsonFileState(
                $expected['identity'],
                $current['identity'],
            );
    }

    /** @param array<string,mixed> $data */
    private static function inactiveCleanupEndpointDigest(array $data): string
    {
        return \hash('sha256', \json_encode(
            $data,
            JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * Legacy 1.x stopped endpoints did not universally persist `name` beside
     * their filename. Force-clean may retire such a terminal record, but it
     * must never accept a conflicting embedded identity or a nameless active
     * generation. The stricter publication/recovery validator remains
     * unchanged for every writer path.
     */
    private static function inactiveCleanupEndpointValidator(string $name): \Closure
    {
        self::assertGatewayEndpointName($name);
        return static function (string $contents) use ($name): void {
            try {
                $endpoint = \json_decode(
                    $contents,
                    true,
                    64,
                    JSON_THROW_ON_ERROR,
                );
            } catch (\JsonException $exception) {
                throw new \RuntimeException(
                    'WLS inactive endpoint JSON is invalid.',
                    0,
                    $exception,
                );
            }
            if (!\is_array($endpoint) || \array_is_list($endpoint)) {
                throw new \RuntimeException(
                    'WLS inactive endpoint must be one JSON object.',
                );
            }
            $identityPresent = false;
            foreach (['name', 'instance_name'] as $field) {
                if (!\array_key_exists($field, $endpoint)) {
                    continue;
                }
                $identityPresent = true;
                if (!\is_string($endpoint[$field])
                    || !\hash_equals($name, $endpoint[$field])
                ) {
                    throw new \RuntimeException(
                        'WLS inactive endpoint identity is foreign.',
                    );
                }
            }
            if (!$identityPresent) {
                $state = (string)(
                    $endpoint['lifecycle_state']
                        ?? $endpoint['startup_phase']
                        ?? ''
                );
                if (!\in_array(
                    $state,
                    ['stopped', 'stale_cleanup', 'master_exited'],
                    true,
                )) {
                    throw new \RuntimeException(
                        'Nameless WLS endpoint is not a terminal legacy record.',
                    );
                }
            }
            if (\is_array($endpoint['gateway'] ?? null)
                && \array_key_exists('traffic_mode', $endpoint['gateway'])
            ) {
                throw new \RuntimeException(
                    'Removed WLS endpoint gateway.traffic_mode cannot authorize cleanup.',
                );
            }
        };
    }

    /**
     * Freeze only leases whose PID is explicitly part of this endpoint
     * generation. Name-index discovery remains a liveness veto, but never an
     * authority to delete another generation sharing the same process name.
     *
     * @param array<string,mixed> $rawData
     * @return list<array{pid:int,process_name:string,launch_id:string}>|null
     */
    private function selectInactiveCleanupManagedLeases(
        string $name,
        array $rawData,
    ): ?array {
        $selectedPids = $this->collectEndpointGenerationPids($rawData);
        if ($selectedPids === null) {
            return null;
        }
        $allowedTasks = [];
        foreach ($this->collectManagedProcessNames($name, $rawData) as $pname) {
            try {
                $allowedTasks[Processer::getTaskName($pname)] = true;
            } catch (\Throwable) {
                // An unparseable legacy name cannot authorize deletion.
            }
        }

        $leases = [];
        foreach ($selectedPids as $pid) {
            $record = Processer::getProcessRecordByPid($pid);
            if ($record === []) {
                if (Processer::probeProcessState($pid, true)
                    !== Processer::PROCESS_STATE_EXITED
                ) {
                    return null;
                }
                continue;
            }
            $pname = \trim((string)($record['pname'] ?? ''));
            try {
                $taskName = $pname !== '' ? Processer::getTaskName($pname) : '';
            } catch (\Throwable) {
                $taskName = '';
            }
            if ($taskName === '' || !isset($allowedTasks[$taskName])) {
                // The PID was reused by a foreign identity. Preserve its
                // record and never reinterpret it as this stopped endpoint.
                continue;
            }
            $processName = \trim((string)(
                $record['process_name'] ?? $record['task_name'] ?? ''
            ));
            $launchId = \trim((string)($record['launch_id'] ?? ''));
            $exact = $pname !== ''
                ? Processer::getManagedProcessLeaseRecord($pid, $pname)
                : [];
            if ($processName === ''
                || $launchId === ''
                || $exact === []
                || !\hash_equals(
                    $launchId,
                    \trim((string)($exact['launch_id'] ?? '')),
                )
            ) {
                if (Processer::probeProcessState($pid, true)
                    !== Processer::PROCESS_STATE_EXITED
                ) {
                    return null;
                }
                // Legacy generation-less residue is preserved. It may be
                // diagnosed later but cannot be destructively selected here.
                continue;
            }
            if (Processer::probeProcessState($pid, true)
                !== Processer::PROCESS_STATE_EXITED
            ) {
                return null;
            }
            $leases[] = [
                'pid' => $pid,
                'process_name' => $processName,
                'launch_id' => $launchId,
            ];
        }
        return $leases;
    }

    /**
     * @param array<string,mixed> $rawData
     * @return list<int>|null
     */
    private function collectEndpointGenerationPids(array $rawData): ?array
    {
        $pids = [];
        $add = static function (mixed $candidate) use (&$pids): bool {
            $pid = (int)$candidate;
            if ($pid <= 0) {
                return true;
            }
            $pids[$pid] = true;
            return \count($pids) <= self::MAX_INACTIVE_CLEANUP_SELECTED_PIDS;
        };
        foreach (['pid', 'launcher_pid', 'master_pid', 'master_exited_pid'] as $field) {
            if (!$add($rawData[$field] ?? 0)) {
                return null;
            }
        }
        foreach ((array)($rawData['retained_pids'] ?? []) as $pid) {
            if (!$add($pid)) {
                return null;
            }
        }
        foreach ((array)($rawData['startup_events'] ?? []) as $event) {
            if (\is_array($event) && !$add($event['pid'] ?? 0)) {
                return null;
            }
        }
        $failureContext = $rawData['startup_failure_context'] ?? null;
        if (\is_array($failureContext) && !$add($failureContext['pid'] ?? 0)) {
            return null;
        }
        return \array_map('intval', \array_keys($pids));
    }

    /**
     * @return array{
     *   path:string,label:string,maximum_bytes:int,
     *   identity:array<string|int,mixed>,digest:string
     * }|null
     */
    private function selectInactiveCleanupArtifact(
        string $path,
        int $maximumBytes,
        string $label,
    ): ?array {
        try {
            $before = @\lstat($path);
            if (!\is_array($before)) {
                return null;
            }
            $contents = GatewayProjectStateFilesystem::read(
                $path,
                $maximumBytes,
                $label,
                true,
            );
            $after = @\lstat($path);
            if (!\is_array($after)
                || !self::sameValidatedJsonFileState($before, $after)
            ) {
                return null;
            }
            return [
                'path' => $path,
                'label' => $label,
                'maximum_bytes' => $maximumBytes,
                'identity' => $after,
                'digest' => \hash('sha256', $contents),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array{
     *   path:string,label:string,maximum_bytes:int,
     *   identity:array<string|int,mixed>,digest:string
     * }|null $selected
     */
    private function removeInactiveCleanupArtifact(?array $selected): void
    {
        if ($selected === null) {
            return;
        }
        try {
            $contents = GatewayProjectStateFilesystem::read(
                $selected['path'],
                $selected['maximum_bytes'],
                $selected['label'],
                true,
            );
            $identity = @\lstat($selected['path']);
            if (!\is_array($identity)
                || !self::sameValidatedJsonFileState(
                    $selected['identity'],
                    $identity,
                )
                || !\hash_equals(
                    $selected['digest'],
                    \hash('sha256', $contents),
                )
            ) {
                return;
            }
            GatewayProjectStateFilesystem::removeRegular(
                $selected['path'],
                $selected['label'],
                $identity,
            );
        } catch (\Throwable) {
            // Endpoint removal is already committed. Unsafe/replaced residue
            // is retained as evidence instead of broadening the deletion.
        }
    }

    /**
     * 根据端口查找正在运行的实例
     */
    public function findRunningInstanceNameByPort(int $port): ?string
    {
        foreach ($this->listRawInstanceNames() as $name) {
            $rawData = $this->getRawInstanceData($name);
            if ($rawData === null || $this->shouldPurgeStoppedInstanceRecord($rawData)) {
                continue;
            }

            // Port ownership discovery is a control-plane liveness query. It
            // must not parse every persisted instance into a runtime object,
            // and a dead endpoint must not add seconds to server:start.
            $status = $this->getMasterIpcStatus($name, 0.15);
            if ($status === null || !((bool)($status['running'] ?? false))) {
                continue;
            }

            if ((int)($rawData['port'] ?? 0) === $port) {
                return $name;
            }

            $httpRedirectPort = $this->resolveHttpRedirectPort($rawData);
            if ($httpRedirectPort > 0 && $httpRedirectPort === $port) {
                return $name;
            }

            if (\in_array($port, $this->collectRunningPortsFromServices((array)($status['services'] ?? []), 'worker'), true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * 更新实例的服务信息（Orchestrator 调用）
     *
     * @param ServiceInfo[] $services 服务实例列表
     */
    public function updateServices(string $name, array $services): void
    {
        // Runtime service topology belongs to Master registry and IPC status only.
        // The instance file is only a Master endpoint/config record.
    }

    private function mergeInstanceRecordData(array $existing, array $data): array
    {
        $merged = $this->filterEndpointRecord(\array_merge($existing, $data));
        $merged['lifecycle_state'] = (string)($data['startup_phase'] ?? 'starting');

        return $merged;
    }

    /**
     * Instance JSON is limited to startup configuration and Master endpoint
     * metadata. Worker/dispatcher/service topology is excluded by default.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function filterEndpointRecord(array $data): array
    {
        $allowedFields = [
            'schema_version', 'name', 'instance_name', 'pid', 'launcher_pid',
            'master_pid', 'master_enabled', 'master_started_at', 'runtime_selection',
            'policy_digest', 'container_registry_digest', 'orchestrator_mode',
            'control_plane_mode', 'supervisor_enabled', 'supervisor_reason',
            'supervisor_channel', 'supervisor_endpoint', 'control_port', 'control_token',
            'control_token_created_at', 'epoch', 'master_epoch', 'host', 'public_host', 'public_origin',
            'port', 'main_port', 'count', 'daemon', 'ssl_enabled', 'ssl_cert', 'ssl_key',
            'http3', 'edge_adapter', 'http_protocol_selection',
            'dispatcher_port', 'worker_port', 'worker_base_port', 'worker_memory_limit',
            'dispatcher_memory_limit', 'session_server_port', 'session_server_token_file_name',
            'memory_server_port', 'memory_server_token_file_name', 'shared_state', 'gateway',
            'orchestrator_runtime_options', 'http_redirect_port', 'started_by', 'started_at',
            'started_timestamp', 'started_monotonic', 'startup_host_boot_id',
            'startup_process_birth', 'startup_pid_namespace_id',
            'php_version', 'os', 'window_mode', 'enable_log',
            'runtime_state', 'last_verified_at', 'startup_phase', 'lifecycle_state',
            'stopped_reason', 'stopped_at', 'stopped_timestamp', 'server_ready_at',
            'server_ready_service_count', 'startup_event_seq', 'startup_events',
            'startup_failure_reason', 'startup_failure_at', 'startup_failure_timestamp',
            'startup_failure_pending', 'startup_failure_class', 'startup_failure_code',
            'startup_failure_context', 'startup_failure_diagnostics', 'master_exited_pid',
            'master_exited_at', 'master_exited_timestamp',
            'retained_pids', 'retained_pid_count', 'retained_at', 'retained_timestamp',
            'slot_generations', 'slot_generations_updated_at', 'updated_at',
        ];

        $filtered = [];
        foreach ($allowedFields as $field) {
            if (\array_key_exists($field, $data)) {
                $filtered[$field] = $data[$field];
            }
        }
        if (\is_array($filtered['gateway'] ?? null)
            && \array_key_exists('traffic_mode', $filtered['gateway'])
        ) {
            throw new \RuntimeException(
                'Removed WLS endpoint field "gateway.traffic_mode" is not supported; use wls.runtime.topology.'
            );
        }
        if (\array_key_exists('edge_adapter', $filtered)) {
            if (!\is_string($filtered['edge_adapter'])) {
                throw new \RuntimeException('WLS endpoint edge_adapter must be a string.');
            }
            $edgeAdapter = \strtolower(\trim($filtered['edge_adapter']));
            if (!\in_array($edgeAdapter, [
                EdgeAdapterInterface::NAME_NGINX,
                EdgeAdapterInterface::NAME_WLS,
            ], true)) {
                throw new \RuntimeException('WLS endpoint edge_adapter must be nginx or wls.');
            }
            $filtered['edge_adapter'] = $edgeAdapter;
        }
        if (\array_key_exists('public_origin', $filtered)) {
            if (!\is_string($filtered['public_origin'])) {
                throw new \RuntimeException('WLS endpoint public_origin must be a string.');
            }
            $edgeAdapter = (string)($filtered['edge_adapter'] ?? EdgeAdapterInterface::NAME_NGINX);
            $filtered['public_origin'] = $edgeAdapter === EdgeAdapterInterface::NAME_WLS
                ? PureWlsPublicOrigin::normalize($filtered['public_origin'])
                : ManagedNginxPublicOrigin::normalize($filtered['public_origin']);
        }
        if (\array_key_exists('http_protocol_selection', $filtered)) {
            if (!\is_array($filtered['http_protocol_selection'])) {
                throw new \RuntimeException('WLS endpoint http_protocol_selection must be an array.');
            }
            $selection = HttpProtocolSelection::fromArray($filtered['http_protocol_selection']);
            $filtered['http_protocol_selection'] = $selection->toArray();
            if (!\is_string($filtered['edge_adapter'] ?? null)) {
                throw new \RuntimeException('WLS endpoint protocol selection requires edge_adapter=nginx or wls.');
            }
            $selection->assertCompatibleEdgeAdapter($filtered['edge_adapter']);
        }

        return $filtered;
    }

    public function updateMasterPid(string $instanceName, int $masterPid): void
    {
        $file = $this->getInstanceFile($instanceName);
        if (!\is_file($file)) {
            return;
        }
        $updated = $this->atomicUpdateJson($file, function (array $data) use ($masterPid): array {
            $data['master_pid'] = $masterPid;
            $data['pid'] = $masterPid;
            return $this->filterEndpointRecord($data);
        });
        if (!$updated) {
            throw new \RuntimeException('Failed to atomically publish WLS Master PID.');
        }
    }

    /**
     * Persist runtime Desired Worker count only (endpoint `count` + saved `worker_count`).
     *
     * Never touches `worker_count_requested` (user baseline). Auto-scale / pressure Applier
     * and temporary `server:scale` water-level changes MUST use this path (G8 / UC-W2-07).
     */
    public function updateRuntimeDesiredWorkerCount(
        string $instanceName,
        int $workerCount,
        ?string $savedConfigDirectory = null,
    ): void {
        $workerCount = \max(1, $workerCount);
        $file = $this->getInstanceFile($instanceName);
        if (\is_file($file)) {
            $updated = $this->atomicUpdateJson($file, function (array $data) use ($workerCount): array {
                $data['count'] = $workerCount;
                $data['updated_at'] = \time();
                return $this->filterEndpointRecord($data);
            });
            if (!$updated) {
                throw new \RuntimeException('Failed to atomically publish WLS runtime desired worker count.');
            }
        }

        $configDir = $savedConfigDirectory
            ?? (Env::varDir() . 'server' . DIRECTORY_SEPARATOR . 'config');
        $store = new \Weline\Server\Service\Edge\Gateway\SavedInstanceConfigStore($configDir);
        try {
            $store->update(
                $instanceName,
                static function (array $config) use ($workerCount): array {
                    $config['worker_count'] = $workerCount;
                    // Freeze baseline on first wave2 write if missing.
                    if (!\array_key_exists('worker_count_requested', $config)
                        || $config['worker_count_requested'] === null
                        || $config['worker_count_requested'] === ''
                    ) {
                        $config['worker_count_requested'] = $workerCount;
                    }
                    $config['saved_at'] = \date('Y-m-d H:i:s');
                    return [$config, true];
                },
                requireExisting: true,
            );
        } catch (\Throwable $e) {
            // Missing saved config is allowed for virgin instances that only have an endpoint file.
            if (!\str_contains($e->getMessage(), 'missing')) {
                throw $e;
            }
        }
    }

    /**
     * Persist user baseline Worker count only (`worker_count_requested`).
     * Explicit ops path — never used by auto-scale.
     */
    public function updateBaselineWorkerCount(
        string $instanceName,
        int $baselineCount,
        ?string $savedConfigDirectory = null,
        bool $alignRuntime = false,
    ): void {
        $baselineCount = \max(1, $baselineCount);
        $configDir = $savedConfigDirectory
            ?? (Env::varDir() . 'server' . DIRECTORY_SEPARATOR . 'config');
        $store = new \Weline\Server\Service\Edge\Gateway\SavedInstanceConfigStore($configDir);
        try {
            $store->update(
                $instanceName,
                static function (array $config) use ($baselineCount, $alignRuntime): array {
                    $config['worker_count_requested'] = $baselineCount;
                    if ($alignRuntime) {
                        $config['worker_count'] = $baselineCount;
                    }
                    $config['saved_at'] = \date('Y-m-d H:i:s');
                    return [$config, true];
                },
                requireExisting: true,
            );
        } catch (\Throwable $e) {
            if (!\str_contains($e->getMessage(), 'missing')) {
                throw $e;
            }
        }
        if ($alignRuntime) {
            $this->updateRuntimeDesiredWorkerCount($instanceName, $baselineCount, $savedConfigDirectory);
        }
    }

    /**
     * @deprecated Use updateRuntimeDesiredWorkerCount for temporary/runtime Desired, or
     *             updateBaselineWorkerCount for explicit baseline changes. Kept as a thin
     *             alias of runtime-only persist so callers cannot wipe baseline (G8).
     */
    public function updateDesiredWorkerCount(
        string $instanceName,
        int $workerCount,
        ?string $savedConfigDirectory = null,
    ): void {
        $this->updateRuntimeDesiredWorkerCount($instanceName, $workerCount, $savedConfigDirectory);
    }

    /**
     * Publish a terminal Master bootstrap failure so the parent start command
     * can stop immediately instead of waiting for a control port that can never
     * appear.
     *
     * @param list<string> $diagnostics
     */
    public function recordStartupFailure(
        string $instanceName,
        string $code,
        string $reason,
        string $failureClass = 'master_bootstrap',
        array $diagnostics = []
    ): void {
        $file = $this->getInstanceFile($instanceName);
        if (!\is_file($file)) {
            throw new \RuntimeException('Cannot record WLS startup failure: instance endpoint is missing.');
        }

        $reason = \trim($reason);
        if ($reason === '') {
            $reason = 'Unknown Master bootstrap failure.';
        }
        $reason = \substr($reason, 0, 2000);
        $normalizedDiagnostics = [];
        foreach ($diagnostics as $diagnostic) {
            $diagnostic = \trim((string)$diagnostic);
            if ($diagnostic !== '') {
                $normalizedDiagnostics[] = \substr($diagnostic, 0, 1000);
            }
            if (\count($normalizedDiagnostics) >= 8) {
                break;
            }
        }

        $now = \time();
        $saved = $this->atomicUpdateJson(
            $file,
            function (array $data) use (
                $instanceName,
                $code,
                $reason,
                $failureClass,
                $normalizedDiagnostics,
                $now
            ): array {
                $data['pid'] = 0;
                $data['master_pid'] = 0;
                $data['master_enabled'] = false;
                $data['startup_phase'] = 'failed';
                $data['lifecycle_state'] = 'failed';
                $data['startup_failure_reason'] = $reason;
                $data['startup_failure_code'] = \strtoupper(\trim($code));
                $data['startup_failure_class'] = \trim($failureClass);
                $data['startup_failure_at'] = \date('Y-m-d H:i:s', $now);
                $data['startup_failure_timestamp'] = $now;
                $data['startup_failure_pending'] = [];
                $data['startup_failure_context'] = [
                    'instance' => $instanceName,
                    'pid' => (int)\getmypid(),
                ];
                $data['startup_failure_diagnostics'] = $normalizedDiagnostics;
                $data['updated_at'] = $now;

                return $this->filterEndpointRecord($data);
            }
        );
        if (!$saved) {
            throw new \RuntimeException('Failed to atomically publish WLS startup failure.');
        }
    }

    /**
     * 注册单个服务实例（子进程调用或 Orchestrator 单个更新）
     */
    public function registerService(string $instanceName, ServiceInfo $service): void
    {
        // Child processes must report to Master IPC. They no longer mutate the
        // instance endpoint file.
    }

    public function deleteInstance(string $name): bool
    {
        $file = $this->getInstanceFile($name);
        if (\is_file($file)) {
            return $this->markInstanceRecordStopped($file, 'deleted');
        }
        return true;
    }

    private function markInstanceRecordStopped(string $file, string $reason): bool
    {
        if (!\is_file($file)) {
            return true;
        }

        $now = \time();
        $at = \date('Y-m-d H:i:s', $now);

        return $this->atomicUpdateJson($file, function (array $data) use ($reason, $now, $at): array {
            $data['pid'] = 0;
            $data['master_pid'] = 0;
            $data['master_enabled'] = false;
            $data['startup_phase'] = 'stopped';
            $data['lifecycle_state'] = 'stopped';
            $data['stopped_reason'] = $reason;
            $data['stopped_at'] = $at;
            $data['stopped_timestamp'] = $now;
            $data['updated_at'] = $now;

            return $this->filterEndpointRecord($data);
        });
    }

    /**
     * Master 退出后整理实例记录：
     * - 清空 master_pid / pid 等主控信息
     * - 若仍有受管子进程存活，则保留实例文件，供 stop/status 继续恢复控制
     * - 若已无存活进程，则清理实例记录及其痕迹
     *
     * @return bool true 表示实例记录被保留；false 表示实例已不存在或已被清理
     */
    public function finalizeAfterMasterExit(string $name, int $masterPid): bool
    {
        $file = $this->getInstanceFile($name);
        if (!\is_file($file)) {
            return false;
        }

        // A concurrent start transaction owns every endpoint publication for
        // the next generation. An exiting Master must not mutate it.
        if ($this->isStartLockHeld($name)) {
            return true;
        }

        // A Windows restart can observe the old Master process for a short
        // period after its control port and child services have drained. If a
        // new Master has already claimed the same instance, the old Master's
        // finally block must not zero the new endpoint record.
        if ($this->hasSupersedingLiveMasterGeneration($name, $masterPid)) {
            return true;
        }

        $exitTimestamp = \time();
        $exitAt = \date('Y-m-d H:i:s', $exitTimestamp);

        $superseded = false;

        $exitStatePublished = $this->atomicUpdateJson($file, function (array $data) use (
            $masterPid,
            $exitTimestamp,
            $exitAt,
            &$superseded
        ): array {
            $recordedMasterPid = (int)($data['master_pid'] ?? $data['pid'] ?? 0);
            if ($recordedMasterPid > 0 && $recordedMasterPid !== $masterPid) {
                $superseded = true;
                return $data;
            }

            $data['pid'] = 0;
            $data['master_pid'] = 0;
            $data['master_enabled'] = false;
            $data['startup_phase'] = 'master_exited';
            $data['lifecycle_state'] = 'master_exited';
            $data['master_exited_pid'] = $masterPid;
            $data['master_exited_at'] = $exitAt;
            $data['master_exited_timestamp'] = $exitTimestamp;
            $data['updated_at'] = $exitTimestamp;

            return $this->filterEndpointRecord($data);
        });
        if (!$exitStatePublished) {
            // The old endpoint is the only remaining recovery evidence. Do not
            // reinterpret it as a post-exit snapshot or attempt stale cleanup.
            throw new \RuntimeException('Failed to atomically publish WLS Master exit state.');
        }

        if ($superseded || $this->hasSupersedingLiveMasterGeneration($name, $masterPid)) {
            return true;
        }

        $rawData = $this->getRawInstanceData($name);
        if ($rawData === null) {
            return false;
        }

        $runningPids = $this->collectRunningTrackedPids($name, $rawData, [$masterPid]);
        if ($runningPids === []) {
            $cleaned = $this->cleanupStaleInstanceArtifacts(
                $name,
                $rawData,
                $masterPid,
                $exitTimestamp
            );
            return !$cleaned;
        }

        $retainedStatePublished = $this->atomicUpdateJson($file, function (array $data) use (
            $runningPids,
            $exitTimestamp,
            $exitAt,
            $masterPid
        ): array {
            if ((int)($data['master_pid'] ?? 0) > 0
                || (int)($data['master_exited_pid'] ?? 0) !== $masterPid
                || (int)($data['master_exited_timestamp'] ?? 0) !== $exitTimestamp
            ) {
                return $data;
            }

            $data['lifecycle_state'] = 'master_exited_children_retained';
            $data['retained_pids'] = $runningPids;
            $data['retained_pid_count'] = \count($runningPids);
            $data['retained_at'] = $exitAt;
            $data['retained_timestamp'] = $exitTimestamp;
            $data['updated_at'] = $exitTimestamp;

            return $this->filterEndpointRecord($data);
        });
        if (!$retainedStatePublished) {
            throw new \RuntimeException(
                'Failed to atomically publish retained WLS child process state.'
            );
        }

        return true;
    }

    /**
     * Return true when a concurrent start transaction or a different, live
     * Master generation owns this instance. The start lock, endpoint record,
     * and heartbeat lease are checked because any publication may win the
     * restart race first.
     */
    public function hasSupersedingLiveMasterGeneration(string $name, int $masterPid): bool
    {
        if ($this->isStartLockHeld($name)) {
            return true;
        }

        $processName = MasterProcess::getMasterProcessName($name);
        $rawData = $this->getRawInstanceData($name);
        $recordedMasterPid = (int)($rawData['master_pid'] ?? $rawData['pid'] ?? 0);
        if ($recordedMasterPid > 0
            && $recordedMasterPid !== $masterPid
            && Processer::isManagedProcessRunning(
                $recordedMasterPid,
                $processName,
                '',
                '--name=' . $processName
            )
        ) {
            return true;
        }

        $validation = $this->masterLeaseManager->validateRunningLease(
            MasterLeaseManager::pathForInstance($name),
            expectedInstance: $name,
            requireManagedName: true,
        );
        $lease = $validation['lease'] ?? null;
        if (($validation['veto'] ?? false) !== true || !\is_array($lease)) {
            return false;
        }

        $leasePid = (int)($lease['master_pid'] ?? 0);
        $leaseEpoch = (int)($lease['master_epoch'] ?? 0);
        $recordEpoch = (int)($rawData['master_epoch'] ?? 0);
        if ($leasePid <= 0
            || $leasePid === $masterPid
            || $leaseEpoch <= 0
            || ($recordEpoch > 0 && $leaseEpoch < $recordEpoch)
        ) {
            return false;
        }

        // A fresh, protected lease from another non-regressing generation is
        // sufficient to veto destructive cleanup. The replacement PID may be
        // valid only in another PID namespace, where this stale Master cannot
        // inspect it. Such a lease never authorizes signalling that PID; it
        // only preserves the newer generation's endpoint and process indexes.
        return true;
    }

    /**
     * 获取原始实例数据（不解析为对象）
     */
    public function getRawInstanceData(string $name): ?array
    {
        try {
            // The reader calls only getInstanceDir()/getInstanceFile() on this
            // manager, so this replacement cannot recurse through getRawInstanceData().
            return (new GatewayProjectEndpointReader($this))->read($name);
        } catch (\InvalidArgumentException) {
            // Invalid user input is not an endpoint identity. Unsafe/torn
            // persisted state remains an observable fail-closed exception.
            return null;
        }
    }

    /**
     * 获取服务角色的显示名称
     */
    public function getDisplayName(string $role): string
    {
        return self::ROLE_DISPLAY_NAMES[$role] ?? \ucwords(\str_replace('_', ' ', $role));
    }

    /**
     * 获取所有原始实例名称（不过滤陈旧记录）
     *
     * @return string[]
     */
    private function listRawInstanceNames(): array
    {
        // Complete discovery is fixed at 256 raw entries/2 MiB per endpoint
        // by GatewayProjectEndpointReader. Overflow, links, special files,
        // malformed JSON, or a changing generation fail closed.
        return \array_keys((new GatewayProjectEndpointReader($this))->all());
    }

    /**
     * 判断实例记录是否已陈旧
     */
    private function isStaleInstanceRecord(string $name, array $rawData, ?ServerInstanceInfo $info = null): bool
    {
        if ($this->isStartLockHeld($name)) {
            return false;
        }
        if (\in_array((string)($rawData['lifecycle_state'] ?? ''), ['stopped', 'stale_cleanup', 'master_exited'], true)
            && !$this->hasTrackedRunningProcess($name, $rawData, $info)) {
            return false;
        }

        return !$this->hasTrackedRunningProcess($name, $rawData, $info);
    }

    /**
     * 检查实例是否仍有可确认的受管进程存活
     */
    private function hasTrackedRunningProcess(string $name, array $rawData, ?ServerInstanceInfo $info = null): bool
    {
        if ($info !== null && $info->isMasterRunning()) {
            return true;
        }

        if ($this->readLiveMasterLease($name, $rawData) !== null) {
            return true;
        }

        return $this->collectRunningTrackedPids($name, $rawData) !== [];
    }

    /**
     * Overlay the durable endpoint view with a currently valid Master lease.
     *
     * The overlay is deliberately read-only: status/peek operations must not
     * rewrite instance metadata. It also lets stop/restart recover control of a
     * live Master after an older reader incorrectly persisted stale_cleanup.
     *
     * @param array<string,mixed> $rawData
     * @return array<string,mixed>
     */
    private function overlayLiveMasterLease(string $name, array $rawData): array
    {
        $lease = $this->readLiveMasterLease($name, $rawData);
        if ($lease === null) {
            return $rawData;
        }

        $masterPid = (int)($lease['master_pid'] ?? 0);
        $controlPort = (int)($lease['control_port'] ?? 0);
        $rawData['pid'] = $masterPid;
        $rawData['master_pid'] = $masterPid;
        $rawData['master_enabled'] = true;
        if ($controlPort > 0) {
            $rawData['control_port'] = $controlPort;
        }

        if (\in_array((string)($rawData['lifecycle_state'] ?? ''), [
            'stopped',
            'stale_cleanup',
            'master_exited',
        ], true)) {
            $rawData['startup_phase'] = 'running';
            $rawData['lifecycle_state'] = 'running';
        }

        return $rawData;
    }

    /**
     * Return a Master lease only after validating freshness, generation and
     * exact process identity. PID existence alone is never trusted because of
     * PID reuse.
     *
     * @param array<string,mixed> $rawData
     * @return array<string,mixed>|null
     */
    private function readLiveMasterLease(string $name, array $rawData): ?array
    {
        $validation = $this->masterLeaseManager->validateRunningLease(
            MasterLeaseManager::pathForInstance($name),
            expectedInstance: $name,
            requireManagedName: true,
        );
        $lease = $validation['lease'] ?? null;
        if (($validation['authorized'] ?? false) !== true || !\is_array($lease)) {
            return null;
        }

        $masterPid = (int)($lease['master_pid'] ?? 0);
        $leaseEpoch = (int)($lease['master_epoch'] ?? 0);
        $recordEpoch = (int)($rawData['master_epoch'] ?? 0);
        if ($masterPid <= 0
            || $leaseEpoch <= 0
            || ($recordEpoch > 0 && $leaseEpoch < $recordEpoch)
        ) {
            return null;
        }

        return $lease;
    }

    /**
     * 收集当前仍存活的受管 PID。
     *
     * @param int[] $ignoredPids
     * @return int[]
     */
    private function collectRunningTrackedPids(string $name, array $rawData, array $ignoredPids = []): array
    {
        $ignored = [];
        foreach ($ignoredPids as $ignoredPid) {
            $ignoredPid = (int) $ignoredPid;
            if ($ignoredPid > 0) {
                $ignored[$ignoredPid] = true;
            }
        }

        $candidatePids = [];
        foreach ($this->collectTrackedPids($name, $rawData) as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0 || isset($ignored[$pid])) {
                continue;
            }

            $candidatePids[$pid] = true;
        }

        if ($candidatePids === []) {
            return [];
        }

        $processInfo = Processer::batchGetProcessInfo(\array_map('intval', \array_keys($candidatePids)));
        $running = [];
        foreach (\array_keys($candidatePids) as $pid) {
            $pid = (int) $pid;
            $info = \is_array($processInfo[$pid] ?? null) ? $processInfo[$pid] : [];
            if (!(bool)($info['exists'] ?? false) || (bool)($info['is_zombie'] ?? false)) {
                continue;
            }
            if ($this->isTrackedProcessIdentityForInstance($name, $rawData, $pid)) {
                $running[$pid] = true;
            }
        }

        return \array_map('intval', \array_keys($running));
    }

    private function isTrackedProcessIdentityForInstance(string $name, array $rawData, int $pid): bool
    {
        $allowedPnames = [];
        $allowedProcessNames = [];
        foreach ($this->collectManagedProcessNames($name, $rawData) as $pname) {
            $allowedPnames[$pname] = true;
            try {
                $processName = \str_starts_with($pname, '--name=')
                    ? \substr($pname, 7)
                    : Processer::getTaskName($pname);
            } catch (\Throwable) {
                $processName = '';
            }
            if ($processName !== '') {
                $allowedProcessNames[$processName] = true;
            }
        }

        $record = Processer::getProcessRecordByPid($pid);
        $indexedPname = Processer::getNameByPid($pid);
        $recordPname = (string)($record['pname'] ?? '');
        foreach ([$recordPname, $indexedPname] as $pname) {
            if ($pname !== '' && isset($allowedPnames[$pname])) {
                return true;
            }
            if (\str_starts_with($pname, '--name=')) {
                $processName = \substr($pname, 7);
                if ($processName !== '' && isset($allowedProcessNames[$processName])) {
                    return true;
                }
            }
        }

        $recordProcessName = (string)($record['process_name'] ?? $record['task_name'] ?? '');
        return $recordProcessName !== '' && isset($allowedProcessNames[$recordProcessName]);
    }

    /**
     * 收集实例关联的受管 PID
     *
     * @return int[]
     */
    private function collectTrackedPids(string $name, array $rawData): array
    {
        $pids = [];

        foreach (['pid', 'launcher_pid', 'master_pid'] as $field) {
            $pid = (int) ($rawData[$field] ?? 0);
            if ($pid > 0) {
                $pids[$pid] = true;
            }
        }

        foreach ($this->collectIndexedPidsByInstance($name, $rawData) as $pid) {
            if ($pid > 0) {
                $pids[$pid] = true;
            }
        }

        return \array_map('intval', \array_keys($pids));
    }

    /**
     * 基于进程索引收集实例关联 PID
     *
     * @return int[]
     */
    private function collectIndexedPidsByInstance(string $name, array $rawData): array
    {
        $pidIndex = Processer::readPidIndex();
        if (empty($pidIndex)) {
            return [];
        }

        return $this->collectIndexedPidsByInstanceFromPidIndex($pidIndex, $name, $rawData);
    }

    /**
     * @param array<int, array{pname: string, jsonPath: string}> $pidIndex
     * @return int[]
     */
    private function collectIndexedPidsByInstanceFromPidIndex(array $pidIndex, string $name, array $rawData): array
    {
        $allowedTaskNames = [];
        foreach ($this->collectManagedProcessNames($name, $rawData) as $processName) {
            try {
                $allowedTaskNames[Processer::getTaskName($processName)] = true;
            } catch (\Throwable) {
                if (\str_starts_with($processName, '--name=')) {
                    $allowedTaskNames[\substr($processName, 7)] = true;
                }
            }
        }

        $pids = [];
        foreach ($pidIndex as $pid => $record) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }

            $jsonPath = (string) ($record['jsonPath'] ?? '');
            if ($jsonPath === '' || !\is_file($jsonPath)) {
                continue;
            }

            $pname = (string) ($record['pname'] ?? '');
            if ($pname === '') {
                continue;
            }

            try {
                $taskName = Processer::getTaskName($pname);
            } catch (\Throwable) {
                $taskName = \str_starts_with($pname, '--name=')
                    ? \substr($pname, 7)
                    : '';
            }

            if ($taskName !== '' && isset($allowedTaskNames[$taskName])) {
                $pids[$pid] = true;
            }
        }

        return \array_map('intval', \array_keys($pids));
    }

    /**
     * 收集实例关联的受管进程名
     *
     * @return string[]
     */
    private function collectManagedProcessNames(string $name, array $rawData): array
    {
        $names = [
            '--name=' . MasterProcess::getMasterProcessName($name),
            '--name=' . MasterProcess::buildScopedProcessName('weline-wls-dispatcher', $name),
            '--name=' . MasterProcess::buildScopedProcessName('weline-wls-session', $name),
            '--name=' . MasterProcess::buildScopedProcessName('weline-wls-memory', $name),
            '--name=' . MasterProcess::buildScopedProcessName(MasterProcess::HTTP_REDIRECT_PROCESS_NAME, $name),
        ];

        $count = (int) ($rawData['count'] ?? 0);
        for ($i = 1; $i <= $count; $i++) {
            $names[] = '--name=' . MasterProcess::buildScopedProcessName('weline-wls-worker', $name, $i);
        }

        $maintenancePrefix = MasterProcess::buildScopedProcessName('weline-wls-maintenance', $name) . '-';
        foreach (Processer::getProcessNamesByPrefix($maintenancePrefix) as $processName) {
            $names[] = $processName;
        }

        return \array_values(\array_unique(\array_filter($names)));
    }

    /**
     * 清理陈旧实例留下的文件痕迹。
     *
     * @return bool true when cleanup was committed; false when a concurrent
     * start/new Master generation owns the record.
     */
    private function cleanupStaleInstanceArtifacts(
        string $name,
        array $rawData,
        ?int $expectedExitedMasterPid = null,
        ?int $expectedExitTimestamp = null
    ): bool {
        $lifecycleLock = new ServerLifecycleOperationLock();
        if (!$lifecycleLock->acquire($name, 'stale-cleanup', 0.05)) {
            return false;
        }
        $lockDir = Env::varDir() . 'server' . DS . 'locks' . DS;
        if (!\is_dir($lockDir) && !@\mkdir($lockDir, 0755, true) && !\is_dir($lockDir)) {
            $lifecycleLock->release();
            return false;
        }

        $lockFile = $lockDir . 'start_' . $name . '.lock';
        $lockHandle = VerifiedPersistentFileLock::acquire(
            $lockFile,
            0.05,
            static fn(): array => [
                'pid' => \getmypid(),
                'instance' => $name,
                'purpose' => 'stale_instance_cleanup',
                'started_at' => \date('Y-m-d H:i:s'),
            ],
        );
        if (!\is_resource($lockHandle)) {
            $lifecycleLock->release();
            return false;
        }

        try {
            $currentData = $this->getRawInstanceData($name);
            if ($currentData === null) {
                return false;
            }

            if ($expectedExitedMasterPid !== null
                && ((int)($currentData['master_pid'] ?? 0) > 0
                    || (int)($currentData['master_exited_pid'] ?? 0) !== $expectedExitedMasterPid
                    || ($expectedExitTimestamp !== null
                        && (int)($currentData['master_exited_timestamp'] ?? 0) !== $expectedExitTimestamp))
            ) {
                return false;
            }

            // Always validate the current endpoint epoch against the current
            // lease. An old snapshot can reject a healthy new lease by epoch
            // mismatch and must never authorize destructive cleanup.
            $rawData = $currentData;
            if ($this->readLiveMasterLease($name, $rawData) !== null) {
                return false;
            }

            $trackedPids = $this->collectTrackedPids($name, $rawData);
            if (!$this->markInstanceRecordStopped(
                $this->getInstanceFile($name),
                'stale_cleanup'
            )) {
                return false;
            }

            foreach ($this->collectManagedProcessNames($name, $rawData) as $processName) {
                Processer::removePidFile($processName);
            }

            $pidFile = $this->getPidFile($name);
            if (\is_file($pidFile)) {
                @\unlink($pidFile);
            }

            $exceptionFile = MasterProcess::getServiceExceptionFile($name);
            if (\is_file($exceptionFile)) {
                @\unlink($exceptionFile);
            }

            Processer::cleanupStalePidFilesForPids($trackedPids);
            return true;
        } finally {
            @\flock($lockHandle, \LOCK_UN);
            @\fclose($lockHandle);
            $lifecycleLock->release();
        }
    }

    /**
     * 判断实例启动锁是否仍被持有
     */
    private function isStartLockHeld(string $name): bool
    {
        $lockFile = Env::varDir() . 'server' . DS . 'locks' . DS . 'start_' . $name . '.lock';
        // Unsafe/indeterminate lock state is a cleanup veto, never evidence
        // that no launcher owns the instance.
        return VerifiedPersistentFileLock::isHeld($lockFile) !== false;
    }

    /**
     * 从原始数据构建 ServerInstanceInfo 对象
     */
    private function buildInstanceInfo(string $name, array $rawData, float $ipcTimeout = 1.5): ServerInstanceInfo
    {
        $runtimeData = $rawData;
        $runtimeSelection = RuntimeSelection::fromEndpoint($runtimeData);
        if (\is_array($runtimeData['gateway'] ?? null)
            && \array_key_exists('traffic_mode', $runtimeData['gateway'])
        ) {
            throw new \RuntimeException(
                'Removed WLS endpoint field "gateway.traffic_mode" is not supported; use wls.runtime.topology.'
            );
        }

        $ipcStatus = $ipcTimeout > 0.0 ? $this->getMasterIpcStatus($name, $ipcTimeout) : null;
        $httpRedirectPort = $this->resolveHttpRedirectPort($runtimeData);
        $services = $ipcStatus === null ? [] : $this->buildServiceInfoListFromIpcStatus($ipcStatus);
        if ($services === []) {
            $services = $this->buildServiceInfoListFromRuntimeFallback($name, $runtimeData, $runtimeSelection);
        }
        $services = $this->mergeSharedStateServiceInfo($services, $runtimeData);

        return new ServerInstanceInfo(
            name: $name,
            masterPid: (int)($runtimeData['master_pid'] ?? 0),
            controlPort: (int)($runtimeData['control_port'] ?? 0),
            host: (string)($runtimeData['host'] ?? '127.0.0.1'),
            port: (int)($runtimeData['port'] ?? 0),
            sslEnabled: (bool)($runtimeData['ssl_enabled'] ?? false),
            runtimeSelection: $runtimeSelection,
            workerCount: (int)($runtimeData['count'] ?? 0),
            workerBasePort: (int)($runtimeData['worker_port'] ?? $runtimeData['port'] ?? 0),
            httpRedirectPort: $httpRedirectPort,
            startedAt: (string)($runtimeData['started_at'] ?? ''),
            startedTimestamp: (int)($runtimeData['started_timestamp'] ?? 0),
            services: ServerInstanceInfo::sortServicesByPriority($services),
            controlToken: (string)($runtimeData['control_token'] ?? ''),
            startupFailureReason: (string)($runtimeData['startup_failure_reason'] ?? ''),
            startupFailureCode: (string)($runtimeData['startup_failure_code'] ?? ''),
            startupFailureClass: (string)($runtimeData['startup_failure_class'] ?? ''),
            startupFailureContext: \is_array($runtimeData['startup_failure_context'] ?? null)
                ? $runtimeData['startup_failure_context'] : [],
            startupFailureDiagnostics: \is_array($runtimeData['startup_failure_diagnostics'] ?? null)
                ? \array_values($runtimeData['startup_failure_diagnostics']) : [],
        );
    }

    /**
     * @param list<ServiceInfo> $services
     * @return list<ServiceInfo>
     */
    private function mergeSharedStateServiceInfo(array $services, array $runtimeData): array
    {
        $sharedState = \is_array($runtimeData['shared_state'] ?? null) ? $runtimeData['shared_state'] : [];
        if ($sharedState === []) {
            return $services;
        }

        $roleMap = [
            'session' => ControlMessage::ROLE_SESSION_SERVER,
            'memory' => ControlMessage::ROLE_MEMORY_SERVER,
        ];

        foreach ($roleMap as $runtimeKey => $role) {
            if ($this->hasServiceRole($services, $role)) {
                continue;
            }

            $runtime = \is_array($sharedState[$runtimeKey] ?? null) ? $sharedState[$runtimeKey] : [];
            if ($runtime === []) {
                continue;
            }

            $service = $this->buildSharedStateServiceInfo($role, $runtime);
            if ($service !== null) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * @param list<ServiceInfo> $services
     */
    private function hasServiceRole(array $services, string $role): bool
    {
        foreach ($services as $service) {
            if ($service->role === $role) {
                return true;
            }
        }

        return false;
    }

    private function buildSharedStateServiceInfo(string $role, array $runtime): ?ServiceInfo
    {
        $port = (int) ($runtime['port'] ?? 0);
        $pid = (int) ($runtime['pid'] ?? 0);
        $healthy = $runtime['healthy'] ?? null;

        if ($port <= 0 && $pid <= 0) {
            return null;
        }

        $state = $healthy === false
            ? ServiceInstance::STATE_STOPPED
            : (($pid > 0 || $healthy === true) ? ServiceInstance::STATE_READY : ServiceInstance::STATE_STOPPED);

        $displayName = self::ROLE_DISPLAY_NAMES[$role] ?? \ucwords(\str_replace('_', ' ', $role));

        return new ServiceInfo(
            role: $role,
            displayName: $displayName,
            instanceId: 1,
            pid: $pid,
            port: $port > 0 ? $port : null,
            state: $state,
            priority: $role === ControlMessage::ROLE_SESSION_SERVER ? 10 : 12,
            metadata: [
                'shared_service' => true,
                'process_name' => (string) ($runtime['process_name'] ?? ''),
                'instance_name' => (string) ($runtime['instance_name'] ?? $runtime['service_instance_name'] ?? ''),
                'token_file_name' => (string) ($runtime['token_file_name'] ?? ''),
                'reuse_existing' => (bool) ($runtime['reuse_existing'] ?? false),
                'created_now' => (bool) ($runtime['created_now'] ?? false),
            ],
            rootPid: $pid,
            launcherPid: $pid,
        );
    }

    /**
     * @return list<ServiceInfo>
     */
    private function buildServiceInfoListFromIpcStatus(array $status): array
    {
        $services = [];
        $roles = \is_array($status['services'] ?? null) ? $status['services'] : [];

        foreach ($roles as $role => $roleData) {
            if (!\is_array($roleData)) {
                continue;
            }

            $instances = \is_array($roleData['instances'] ?? null) ? $roleData['instances'] : [];
            $displayName = (string)($roleData['display_name'] ?? self::ROLE_DISPLAY_NAMES[(string)$role] ?? (string)$role);
            $priority = (int)($roleData['priority'] ?? 99);

            foreach ($instances as $instance) {
                if (!\is_array($instance)) {
                    continue;
                }

                $instance['role'] = (string)($instance['role'] ?? $role);
                $instance['display_name'] = (string)($instance['display_name'] ?? $displayName);
                $instance['priority'] = (int)($instance['priority'] ?? $priority);
                $metadata = \is_array($instance['metadata'] ?? null) ? $instance['metadata'] : [];
                $instance['metadata'] = \Weline\Server\Service\Runtime\WorkerReadinessState::overlayHomepageFpcMetaFromLastStatusReport(
                    $metadata
                );
                $services[] = ServiceInfo::fromArray($instance);
            }
        }

        return $services;
    }

    /**
     * Rebuild a read-only service view from durable startup events and live
     * port owners when Master IPC is busy or returns an incomplete status
     * payload. The instance file remains endpoint/config-only.
     *
     * @return list<ServiceInfo>
     */
    private function buildServiceInfoListFromRuntimeFallback(
        string $name,
        array $runtimeData,
        RuntimeSelection $runtimeSelection
    ): array {
        $services = [];
        if ($runtimeSelection->isDispatcher()) {
            $dispatcher = $this->buildDispatcherServiceInfoFromPortOwner($name, $runtimeData);
            if ($dispatcher !== null) {
                $services[] = $dispatcher;
            }
        }

        foreach ($this->buildWorkerServiceInfoFromStartupEvents($name, $runtimeData) as $worker) {
            $services[] = $worker;
        }

        if (!$this->hasServiceRole($services, 'worker')) {
            foreach ($this->buildWorkerServiceInfoFromExpectedPorts($name, $runtimeData) as $worker) {
                $services[] = $worker;
            }
        }

        return $services;
    }

    private function buildDispatcherServiceInfoFromPortOwner(string $name, array $runtimeData): ?ServiceInfo
    {
        $port = (int)($runtimeData['port'] ?? $runtimeData['main_port'] ?? 0);
        if ($port <= 0) {
            return null;
        }

        $processName = MasterProcess::buildScopedProcessName('weline-wls-dispatcher', $name);
        $owner = $this->inspectExpectedWlsPortOwner($port, $processName);
        if ($owner === null) {
            return null;
        }

        return new ServiceInfo(
            role: 'dispatcher',
            displayName: self::ROLE_DISPLAY_NAMES['dispatcher'],
            instanceId: 1,
            pid: $owner['pid'],
            port: $port,
            state: ServiceInstance::STATE_READY,
            priority: 20,
            metadata: [
                'process_name' => $processName,
                'status_source' => 'runtime_fallback',
            ],
            rootPid: $owner['pid'],
            launcherPid: $owner['pid'],
        );
    }

    /**
     * @return list<ServiceInfo>
     */
    private function buildWorkerServiceInfoFromStartupEvents(string $name, array $runtimeData): array
    {
        $events = \is_array($runtimeData['startup_events'] ?? null) ? $runtimeData['startup_events'] : [];
        if ($events === []) {
            return [];
        }

        // Startup events are durable diagnostics and therefore also contain
        // retired direct-reload surge slots (for example worker #1100).  The
        // runtime fallback is a view of the current desired generation, so it
        // must never promote those historical auxiliary slots back into the
        // status tree after Master IPC times out.
        $desiredWorkerCount = (int)($runtimeData['count'] ?? 0);

        $latestByWorker = [];
        foreach ($events as $event) {
            if (!\is_array($event) || (string)($event['kind'] ?? '') !== 'worker_ready') {
                continue;
            }

            $workerId = (int)($event['worker_id'] ?? $event['instance_id'] ?? 0);
            $port = (int)($event['port'] ?? 0);
            if ($workerId <= 0
                || $port <= 0
                || ($desiredWorkerCount > 0 && $workerId > $desiredWorkerCount)) {
                continue;
            }

            $latestByWorker[$workerId] = $event;
        }

        \ksort($latestByWorker);
        $services = [];
        foreach ($latestByWorker as $workerId => $event) {
            $port = (int)($event['port'] ?? 0);
            $processName = MasterProcess::buildScopedProcessName('weline-wls-worker', $name, (int)$workerId);
            $owner = $this->inspectExpectedWlsPortOwner($port, $processName);
            $pid = $owner['pid'] ?? (int)($event['pid'] ?? 0);
            if ($pid <= 0) {
                continue;
            }

            $services[] = new ServiceInfo(
                role: 'worker',
                displayName: self::ROLE_DISPLAY_NAMES['worker'],
                instanceId: (int)$workerId,
                pid: $pid,
                port: $port,
                state: ServiceInstance::STATE_READY,
                priority: 30,
                metadata: [
                    'process_name' => $processName,
                    'status_source' => 'startup_events',
                ],
                rootPid: $pid,
                launcherPid: $pid,
            );
        }

        return $services;
    }

    /**
     * @return list<ServiceInfo>
     */
    private function buildWorkerServiceInfoFromExpectedPorts(string $name, array $runtimeData): array
    {
        $count = (int)($runtimeData['count'] ?? 0);
        $basePort = (int)($runtimeData['worker_port'] ?? 0);
        if ($count <= 0 || $basePort <= 0) {
            return [];
        }

        $services = [];
        for ($workerId = 1; $workerId <= $count; $workerId++) {
            $port = $basePort + $workerId - 1;
            $processName = MasterProcess::buildScopedProcessName('weline-wls-worker', $name, $workerId);
            $owner = $this->inspectExpectedWlsPortOwner($port, $processName);
            if ($owner === null) {
                continue;
            }

            $services[] = new ServiceInfo(
                role: 'worker',
                displayName: self::ROLE_DISPLAY_NAMES['worker'],
                instanceId: $workerId,
                pid: $owner['pid'],
                port: $port,
                state: ServiceInstance::STATE_READY,
                priority: 30,
                metadata: [
                    'process_name' => $processName,
                    'status_source' => 'port_owner',
                ],
                rootPid: $owner['pid'],
                launcherPid: $owner['pid'],
            );
        }

        return $services;
    }

    /**
     * @return array{pid:int, process_name:string}|null
     */
    private function inspectExpectedWlsPortOwner(int $port, string $expectedProcessName): ?array
    {
        if ($port <= 0 || $expectedProcessName === '') {
            return null;
        }

        try {
            $inspect = Processer::inspectPortOccupantWithHistory($port);
        } catch (\Throwable) {
            return null;
        }

        $pid = (int)($inspect['pid'] ?? 0);
        if ($pid <= 0 || !($inspect['pid_running'] ?? false) || !($inspect['is_weline'] ?? false)) {
            return null;
        }

        $ownerName = \trim((string)($inspect['pname'] ?? ''));
        if ($ownerName !== '' && $ownerName !== '--name=' . $expectedProcessName) {
            return null;
        }

        return [
            'pid' => $pid,
            'process_name' => $expectedProcessName,
        ];
    }

    private function resolveHttpRedirectPort(array $rawData): int
    {
        $httpRedirectPort = (int) ($rawData['http_redirect_port'] ?? 0);
        if ($httpRedirectPort > 0) {
            return $httpRedirectPort;
        }

        $mainPort = (int) ($rawData['port'] ?? 0);
        $sslEnabled = (bool) ($rawData['ssl_enabled'] ?? $mainPort === 443);
        if ($sslEnabled && $mainPort === 443) {
            return 80;
        }

        return 0;
    }

    /**
     * 原子更新 JSON 文件
     */
    protected function atomicUpdateJson(string $file, callable $updater): bool
    {
        $deadlineMonotonic = (\hrtime(true) / 1_000_000_000) + 5.0;
        $recoveryValidator = self::endpointRecoveryValidator($file);
        try {
            return GatewayProjectStateFilesystem::withExclusiveLock(
                \rtrim($this->getInstanceDir(), '/\\') . DIRECTORY_SEPARATOR
                    . self::GATEWAY_ENDPOINT_NAMESPACE_LOCK,
                static function () use (
                    $file,
                    $updater,
                    $deadlineMonotonic,
                    $recoveryValidator,
                ): bool {
                    $remaining = $deadlineMonotonic
                        - (\hrtime(true) / 1_000_000_000);
                    if ($remaining <= 0.0) {
                        throw new \RuntimeException(
                            'WLS endpoint namespace update deadline was exhausted.',
                        );
                    }
                    return self::updateJsonFileAtomicallyUnlocked(
                        $file,
                        $updater,
                        $remaining,
                        $recoveryValidator,
                    );
                },
                waitTimeoutSeconds: 5.0,
            );
        } catch (\Throwable) {
            return false;
        }
    }

    // ========================================================================
    // 以下方法来自原 WlsInstanceRegistry，提供运行时状态检测能力
    // ========================================================================

    /**
     * 获取所有运行中的 Master 进程 PID 列表
     *
     * @return int[]
     */
    public function getRunningMasterPids(): array
    {
        $pids = [];
        foreach ($this->getAllInstanceInfo() as $info) {
            if ($info->isMasterRunning()) {
                $pids[] = $info->masterPid;
            }
        }
        return \array_values(\array_unique($pids));
    }

    /**
     * 获取所有实例的 Worker PID 列表（合并去重）
     *
     * @return int[]
     */
    public function getAllWorkerPids(): array
    {
        $all = [];
        foreach ($this->getAllInstanceInfo() as $info) {
            foreach ($info->getWorkers() as $worker) {
                if ($worker->pid > 0) {
                    $all[] = $worker->pid;
                }
            }
        }
        return \array_values(\array_unique($all));
    }

    /**
     * 获取所有真正运行中的 Worker PID 列表
     *
     * @return int[]
     */
    public function getRunningWorkerPids(): array
    {
        $runningPids = [];
        foreach ($this->getAllInstanceInfo() as $info) {
            foreach ($info->getWorkers() as $worker) {
                if ($worker->isRunning() && $worker->pid > 0) {
                    $runningPids[] = $worker->pid;
                }
            }
        }
        return \array_values(\array_unique($runningPids));
    }

    /**
     * 检查指定实例是否有服务在运行
     */
    public function isInstanceRunning(string $name): bool
    {
        $status = $this->getMasterIpcStatus($name);
        return $status !== null && (bool)($status['running'] ?? false);
    }

    /**
     * Check whether an instance can currently receive Master IPC control commands.
     *
     * D-FW-18：只取「control_port + 端口可达」所需的轻量数据（原始实例记录 +
     * live lease overlay），不得走 getPersistedInstanceInfo() 的全量
     * ServerInstanceInfo 构建——后者在 Master IPC 不可达时为重建服务视图会对
     * 每个 worker 端口做 lsof 级端口占用者解剖（macOS 单端口 ~66ms，
     * live 实例 4 worker 实测 ~270ms、dead 实例 ~68ms），而本方法从来不读
     * 服务视图。翻译热写路径的广播目标解析逐实例调用本方法，
     * 全量构建曾让单次写入的命名空间广播成本达到 ~830ms（双 publish × 逐实例解剖）。
     *
     * 行为差异仅一处：实例记录 JSON 损坏/违例时 getPersistedInstanceInfo 会抛
     * RuntimeException，而本方法视为不可控返回 false——纯 boolean 消费方语义不变。
     */
    public function isInstanceIpcControllable(string $name): bool
    {
        try {
            $rawData = $this->getRawInstanceData($name);
            if (!\is_array($rawData) || $rawData === []) {
                return false;
            }

            $rawData = $this->overlayLiveMasterLease($name, $rawData);
        } catch (\Throwable) {
            return false;
        }

        $controlPort = (int)($rawData['control_port'] ?? 0);
        if ($controlPort <= 0) {
            return false;
        }

        // CLI 启动路径下，instance file 记录的 master_pid 可能对应最外层
        // `php bin/w server:start` 进程，而不是带 `--name=weline-wls-master-*`
        // 的受管子进程。此时严格的 Master 身份校验会误判，但真正决定
        // IPC 可控性的仍是控制端口是否可达。
        return Processer::isPortInUse($controlPort);
    }

    /**
     * 统计实例中真正运行的 Worker 数量
     *
     * 使用实时 IPC 校验，避免 endpoint 停止态或陈旧文件被误判为「有 Worker」，
     * 导致 server:reload 等命令跳过发送控制指令。
     */
    public function countRunningWorkers(string $name): int
    {
        $status = $this->getMasterIpcStatus($name);
        if ($status === null) {
            return 0;
        }

        return $this->countRunningRoleFromIpcStatus($status, 'worker');
    }

    /**
     * 是否有任意运行中的 WLS Worker
     *
     * 仍走持久化快路径（避免 Observer/配置刷新场景反复触发系统进程探测）。
     * 需要精确进程存活判断时请用 {@see countRunningWorkers}（按实例、实时校验）。
     */
    public function hasRunningWorkers(): bool
    {
        foreach ($this->listPersistedInstanceNames() as $name) {
            $status = $this->getMasterIpcStatus($name);
            if ($status !== null && $this->countRunningRoleFromIpcStatus($status, 'worker') > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * 获取所有真正运行中的实例统计信息
     *
     * 默认走控制面快路径：基于实例文件中的活跃状态统计，而不是逐 Worker 做实时系统探测。
     *
     * @return array{instances: int, workers: int, dispatchers: int, ports: int[]}
     */
    public function getRunningStats(): array
    {
        $instances = 0;
        $workers = 0;
        $dispatchers = 0;
        $ports = [];

        foreach ($this->getAllPersistedInstanceInfo() as $info) {
            $status = $this->getMasterIpcStatus($info->name);
            if ($status === null || !((bool)($status['running'] ?? false))) {
                continue;
            }

            $runtimeStats = $this->collectRuntimeStatsFromIpcStatus($status);
            if ($runtimeStats['instance_running']) {
                $instances++;
            }
            $workers += $runtimeStats['workers'];
            $dispatchers += $runtimeStats['dispatchers'];
            $ports = \array_merge($ports, $runtimeStats['ports']);
        }

        return [
            'instances' => $instances,
            'workers' => $workers,
            'dispatchers' => $dispatchers,
            'ports' => $ports,
        ];
    }

    /**
     * @return array{success:bool,message:string,data:array}
     */
    public function getMasterIpcStatusResult(string $name, float $timeout = 1.5): array
    {
        $status = (new IpcControlGateway())->getStatus($name, $timeout);
        return [
            'success' => (bool)($status['success'] ?? false),
            'message' => (string)($status['message'] ?? ''),
            'data' => \is_array($status['data'] ?? null) ? $status['data'] : [],
            // A timeout is NOT the same as an unreachable Master: the control
            // port accepted the connection and the command was written, the
            // Master's single control loop just did not answer in budget.
            'timed_out' => (bool)($status['timed_out'] ?? false),
        ];
    }

    private function getMasterIpcStatus(string $name, float $timeout = 1.5): ?array
    {
        $status = $this->getMasterIpcStatusResult($name, $timeout);
        if (!$status['success'] || $status['data'] === []) {
            return null;
        }

        return $status['data'];
    }

    /**
     * @return array{instance_running: bool, workers: int, dispatchers: int, ports: int[]}
     */
    private function collectRuntimeStatsFromIpcStatus(array $status): array
    {
        $services = \is_array($status['services'] ?? null) ? $status['services'] : [];

        return [
            'instance_running' => (bool)($status['running'] ?? false),
            'workers' => $this->countRunningRoleFromServices($services, 'worker'),
            'desired_workers' => (int)($status['desired_state']['worker'] ?? 0),
            'dispatchers' => $this->countRunningRoleFromServices($services, 'dispatcher'),
            'ports' => $this->collectRunningPortsFromServices($services, 'worker'),
        ];
    }

    private function countRunningRoleFromIpcStatus(array $status, string $role): int
    {
        $services = \is_array($status['services'] ?? null) ? $status['services'] : [];
        return $this->countRunningRoleFromServices($services, $role);
    }

    private function countRunningRoleFromServices(array $services, string $role): int
    {
        $instances = \is_array($services[$role]['instances'] ?? null) ? $services[$role]['instances'] : [];
        $count = 0;
        foreach ($instances as $instance) {
            if (\is_array($instance) && $this->isIpcServiceStateRunning((string)($instance['state'] ?? ''))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return int[]
     */
    private function collectRunningPortsFromServices(array $services, string $role): array
    {
        $instances = \is_array($services[$role]['instances'] ?? null) ? $services[$role]['instances'] : [];
        $ports = [];
        foreach ($instances as $instance) {
            if (!\is_array($instance) || !$this->isIpcServiceStateRunning((string)($instance['state'] ?? ''))) {
                continue;
            }
            $port = (int)($instance['port'] ?? 0);
            if ($port > 0) {
                $ports[] = $port;
            }
        }

        return $ports;
    }

    private function isIpcServiceStateRunning(string $state): bool
    {
        return \in_array($state, [
            ServiceInstance::STATE_STARTING,
            ServiceInstance::STATE_REGISTERED,
            ServiceInstance::STATE_READY,
            ServiceInstance::STATE_DRAINING,
        ], true);
    }

    public function getPersistedInstanceInfo(string $name): ?ServerInstanceInfo
    {
        $rawData = $this->getRawInstanceData($name);
        if ($rawData === null) {
            return null;
        }

        $rawData = $this->overlayLiveMasterLease($name, $rawData);
        return $this->buildInstanceInfo($name, $rawData, 0.0);
    }

    /**
     * @param array<string, string>|null $rejected Invalid records rejected by the v4 contract.
     * @return array<string, ServerInstanceInfo>
     */
    public function getAllPersistedInstanceInfo(?array &$rejected = null): array
    {
        $instances = [];
        $rejected = [];

        foreach ($this->listPersistedInstanceNames() as $name) {
            try {
                $info = $this->getPersistedInstanceInfo($name);
            } catch (\RuntimeException $exception) {
                $rejected[$name] = $exception->getMessage();
                continue;
            }

            if ($info !== null) {
                $instances[$name] = $info;
            }
        }

        return $instances;
    }

    /**
     * @return array{instance_running: bool, workers: int, dispatchers: int, ports: int[]}
     */
    public function getRuntimeStatsForInstance(ServerInstanceInfo $info, bool $realtime = false): array
    {
        unset($realtime);
        $status = $this->getMasterIpcStatus($info->name);
        if ($status !== null && (bool)($status['running'] ?? false)) {
            return $this->collectRuntimeStatsFromIpcStatus($status);
        }

        return [
            'instance_running' => false,
            'workers' => 0,
            'dispatchers' => 0,
            'ports' => [],
        ];
    }

    /**
     * @return array{instance_running: bool, workers: int, dispatchers: int, ports: int[], ipc_success: bool, ipc_message: string}
     */
    public function probeRuntimeStatsForInstance(ServerInstanceInfo $info, float $timeout = 6.0): array
    {
        $result = $this->getMasterIpcStatusResult($info->name, $timeout);
        if ($result['success'] && (bool)($result['data']['running'] ?? false)) {
            return $this->collectRuntimeStatsFromIpcStatus($result['data']) + [
                'ipc_success' => true,
                'ipc_message' => $result['message'],
            ];
        }

        return [
            'instance_running' => false,
            'workers' => 0,
            'dispatchers' => 0,
            'ports' => [],
            'ipc_success' => false,
            'ipc_timed_out' => (bool)($result['timed_out'] ?? false),
            'ipc_message' => $result['message'],
        ];
    }

    // ========================================================================
    // 以下方法来自原 ServerInstanceService，提供实例写入和管理能力
    // ========================================================================

    /**
     * 保存实例信息（用于 Start 命令）
     */
    public function saveInstance(string $name, array $info): void
    {
        $deadlineMonotonic = $this->endpointPublicationDeadlineMonotonic;
        self::assertGatewayEndpointName($name);
        $file = $this->getInstanceFile($name);
        $dir = $this->getInstanceDir();
        if (!\is_dir($dir)
            && !@\mkdir($dir, 0755, true)
            && !\is_dir($dir)
        ) {
            throw new \RuntimeException('Unable to create WLS instance endpoint directory.');
        }

        $data = \array_merge([
            'name' => $name,
            'pid' => 0,
            'host' => '127.0.0.1',
            'port' => 8080,
            'count' => 4,
            'daemon' => false,
            'started_by' => $this->getCurrentUser(),
            'started_at' => \date('Y-m-d H:i:s'),
            'started_timestamp' => \time(),
            'php_version' => PHP_VERSION,
            'os' => PHP_OS,
        ], $info);

        $recoveryValidator = self::endpointRecoveryValidator($file, $name);
        $publish = function () use ($file, $data, $recoveryValidator): bool {
            try {
                return self::updateJsonFileAtomicallyUnlocked(
                    $file,
                    fn(array $existing): array => $this->mergeInstanceRecordData(
                        $existing,
                        $data,
                    ),
                    recoveryValidator: $recoveryValidator,
                );
            } catch (\Throwable) {
                return false;
            }
        };
        $gateway = \is_array($data['gateway'] ?? null) ? $data['gateway'] : [];
        $requestedEdgeMode = \strtolower(\trim((string)(
            $gateway['requested_mode'] ?? ''
        )));
        $wls2Endpoint = \in_array($requestedEdgeMode, ['auto', 'gateway', 'wls'], true);
        $published = $wls2Endpoint
            ? GatewayProjectStateFilesystem::withExclusiveLock(
                \rtrim($dir, '/\\') . DIRECTORY_SEPARATOR
                    . self::GATEWAY_ENDPOINT_NAMESPACE_LOCK,
                function () use (
                    $dir,
                    $name,
                    $publish,
                    $deadlineMonotonic,
                ): bool {
                    self::endpointDeadlineRemaining($deadlineMonotonic);
                    $this->assertGatewayEndpointPublicationCapacity($dir, $name);
                    return $publish();
                },
                waitTimeoutSeconds: self::endpointLockWaitTimeout(
                    $deadlineMonotonic,
                ),
            )
            : $publish();
        if (!$published) {
            throw new \RuntimeException('Failed to publish WLS instance endpoint.');
        }
    }

    private static function endpointLockWaitTimeout(
        ?float $deadlineMonotonic,
    ): float {
        if ($deadlineMonotonic === null) {
            return 300.0;
        }
        return \min(0.25, self::endpointDeadlineRemaining($deadlineMonotonic));
    }

    private static function endpointDeadlineRemaining(
        ?float $deadlineMonotonic,
    ): float {
        if ($deadlineMonotonic === null) {
            return 300.0;
        }
        if (!\is_finite($deadlineMonotonic)) {
            throw new \RuntimeException('WLS endpoint publication deadline is invalid.');
        }
        $remaining = $deadlineMonotonic - (\hrtime(true) / 1_000_000_000);
        if ($remaining <= 0.0) {
            throw new \RuntimeException('WLS endpoint publication deadline was exhausted.');
        }
        return $remaining;
    }

    private static function assertGatewayEndpointName(string $name): void
    {
        if (\preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/D', $name) !== 1) {
            throw new \InvalidArgumentException('WLS instance endpoint name is invalid.');
        }
    }

    private static function endpointRecoveryValidator(
        string $file,
        ?string $expectedName = null,
    ): \Closure {
        $expectedName ??= \str_ends_with(\basename($file), '.json')
            ? \substr(\basename($file), 0, -5)
            : '';
        self::assertGatewayEndpointName($expectedName);

        return static function (string $contents) use ($expectedName): void {
            if (\strlen($contents) > GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES) {
                throw new \RuntimeException(
                    'WLS endpoint recovery target exceeds its fixed size limit.',
                );
            }
            try {
                $endpoint = \json_decode(
                    $contents,
                    true,
                    64,
                    JSON_THROW_ON_ERROR,
                );
            } catch (\JsonException $exception) {
                throw new \RuntimeException(
                    'WLS endpoint recovery target JSON is invalid.',
                    0,
                    $exception,
                );
            }
            if (!\is_array($endpoint) || \array_is_list($endpoint)) {
                throw new \RuntimeException(
                    'WLS endpoint recovery target must be one JSON object.',
                );
            }
            $identities = [];
            foreach (['name', 'instance_name'] as $field) {
                if (!\array_key_exists($field, $endpoint)) {
                    continue;
                }
                if (!\is_string($endpoint[$field])
                    || !\hash_equals($expectedName, $endpoint[$field])
                ) {
                    throw new \RuntimeException(
                        'WLS endpoint recovery target identity is foreign.',
                    );
                }
                $identities[] = $endpoint[$field];
            }
            if ($identities === []) {
                throw new \RuntimeException(
                    'WLS endpoint recovery target identity is missing.',
                );
            }
            if (\is_array($endpoint['gateway'] ?? null)
                && \array_key_exists('traffic_mode', $endpoint['gateway'])
            ) {
                throw new \RuntimeException(
                    'Removed WLS endpoint gateway.traffic_mode cannot authorize recovery.',
                );
            }
        };
    }

    /**
     * The gateway reader is deliberately fail-closed at 256 endpoint files.
     * Reserve that semantic capacity under one directory lock before creating
     * a new endpoint so a successful server:start cannot poison every later
     * registration/renewal scan with endpoint 257. Replacing an existing
     * endpoint consumes no additional slot.
     */
    private function assertGatewayEndpointPublicationCapacity(
        string $directory,
        string $targetName,
    ): void {
        $directoryStatus = @\lstat($directory);
        if (!\is_array($directoryStatus)
            || \is_link($directory)
            || ((((int)($directoryStatus['mode'] ?? 0)) & 0170000) !== 0040000)
        ) {
            throw new \RuntimeException('WLS instance endpoint directory is unsafe.');
        }
        $handle = @\opendir($directory);
        if (!\is_resource($handle)) {
            throw new \RuntimeException('Unable to enumerate WLS instance endpoint capacity.');
        }
        $rawEntries = 0;
        $endpointEntries = 0;
        $targetExists = false;
        try {
            while (($leaf = @\readdir($handle)) !== false) {
                if ($leaf === '.' || $leaf === '..') {
                    continue;
                }
                if (++$rawEntries > GatewayProjectEndpointReader::MAX_RAW_DIRECTORY_ENTRIES) {
                    throw new \RuntimeException(
                        'WLS instance endpoint directory exceeds its raw capacity.',
                    );
                }
                if (GatewayProjectEndpointReader::isReservedStateLeaf($leaf)) {
                    continue;
                }
                if (!\str_ends_with($leaf, '.json')) {
                    continue;
                }
                $instanceName = \substr($leaf, 0, -5);
                self::assertGatewayEndpointName($instanceName);
                if (++$endpointEntries > GatewayProjectEndpointReader::MAX_ENDPOINT_ENTRIES) {
                    throw new \RuntimeException(
                        'WLS instance endpoint directory exceeds its semantic capacity.',
                    );
                }
                GatewayProjectStateFilesystem::size(
                    \rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $leaf,
                    GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES,
                    'WLS instance endpoint capacity entry',
                );
                if (\hash_equals($targetName, $instanceName)) {
                    $targetExists = true;
                }
            }
        } finally {
            @\closedir($handle);
        }
        if (!$targetExists
            && $endpointEntries >= GatewayProjectEndpointReader::MAX_ENDPOINT_ENTRIES
        ) {
            throw new \RuntimeException(
                'WLS instance endpoint publication exceeds its semantic capacity.',
            );
        }
    }

    public function getPidFile(string $name): string
    {
        self::assertGatewayEndpointName($name);
        return $this->getInstanceDir() . $name . '.pid';
    }

    /**
     * 获取实例日志文件路径
     */
    public function getLogFile(string $name): string
    {
        $dir = WlsLogService::getLogDir($name);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0755, true);
        }
        return $dir . $name . '.log';
    }

    /**
     * 更新实例 PID
     */
    public function updatePid(string $name, int $pid): void
    {
        self::assertGatewayEndpointName($name);
        if ($pid <= 0) {
            throw new \InvalidArgumentException('WLS PID must be positive.');
        }
        $file = $this->getInstanceFile($name);
        if (!\is_file($file)) {
            return;
        }

        $previousPid = 0;
        $updated = $this->atomicUpdateJson($file, function (array $data) use (
            $pid,
            &$previousPid,
        ): array {
            $previousPid = (int)($data['pid'] ?? 0);
            $data['pid'] = $pid;
            return $data;
        });
        if (!$updated) {
            throw new \RuntimeException('Failed to atomically publish WLS PID.');
        }

        $pidFile = $this->getPidFile($name);
        $expected = (string)$pid . PHP_EOL;
        try {
            GatewayProjectStateFilesystem::withExclusiveLock(
                $pidFile . '.lock',
                static function () use ($pidFile, $expected, $pid, $previousPid): void {
                    GatewayProjectStateFilesystem::cleanupAtomicWriteRecoveryBackups(
                        $pidFile,
                        32,
                        'WLS PID sidecar',
                        static function (string $contents) use ($pid, $previousPid): void {
                            $normalized = \trim($contents);
                            $parsed = (int)$normalized;
                            if ($parsed <= 0
                                || !\hash_equals((string)$parsed, $normalized)
                                || \preg_match('/\A[1-9][0-9]{0,18}\z/D', $normalized) !== 1
                                || !\in_array($parsed, [$previousPid, $pid], true)
                            ) {
                                throw new \RuntimeException(
                                    'WLS PID sidecar recovery target is invalid.',
                                );
                            }
                        },
                    );
                    GatewayProjectStateFilesystem::atomicWrite(
                        $pidFile,
                        $expected,
                        0600,
                    );
                    $published = GatewayProjectStateFilesystem::read(
                        $pidFile,
                        32,
                        'WLS PID sidecar',
                    );
                    if (!\hash_equals($expected, $published)) {
                        throw new \RuntimeException(
                            'Published WLS PID sidecar did not verify.',
                        );
                    }
                },
                waitTimeoutSeconds: 5.0,
            );
        } catch (\Throwable $throwable) {
            throw new \RuntimeException(
                'Failed to publish WLS PID sidecar: ' . $throwable->getMessage(),
                0,
                $throwable,
            );
        }
    }

    /**
     * 获取当前用户
     */
    protected function getCurrentUser(): string
    {
        if (\strtoupper(\substr(PHP_OS, 0, 3)) === 'WIN') {
            return \getenv('USERNAME') ?: \getenv('USER') ?: 'unknown';
        }
        if (\function_exists('posix_getpwuid') && \function_exists('posix_geteuid')) {
            $userInfo = \posix_getpwuid(\posix_geteuid());
            return $userInfo['name'] ?? 'unknown';
        }
        return \getenv('USER') ?: 'unknown';
    }

    /**
     * 格式化时长
     */
    public function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . __('秒');
        }
        if ($seconds < 3600) {
            $minutes = (int) ($seconds / 60);
            $secs = $seconds % 60;
            return $minutes . __('分') . $secs . __('秒');
        }
        if ($seconds < 86400) {
            $hours = (int) ($seconds / 3600);
            $minutes = (int) (($seconds % 3600) / 60);
            return $hours . __('小时') . $minutes . __('分');
        }
        $days = (int) ($seconds / 86400);
        $hours = (int) (($seconds % 86400) / 3600);
        return $days . __('天') . $hours . __('小时');
    }

    /**
     * 获取所有原始实例数据
     *
     * @return array<string, array>
     */
    public function getAllRawInstanceData(): array
    {
        $out = [];
        foreach ($this->listInstanceNames() as $name) {
            $data = $this->getRawInstanceData($name);
            if ($data !== null) {
                $out[$name] = $data;
            }
        }
        return $out;
    }

    // ========================================================================
    // 静态方法（供 Start.php 等直接调用，带文件锁保护）
    // ========================================================================

    /**
     * 静态原子写入 JSON 文件（带排他锁）
     */
    public static function atomicWriteJsonStatic(
        string $file,
        array $data,
        float $timeout = 5.0,
    ): bool
    {
        $dir = \dirname($file);
        if ($timeout <= 0
            || (!\is_dir($dir) && !@\mkdir($dir, 0755, true) && !\is_dir($dir))
        ) {
            return false;
        }
        try {
            $timeout = \min(300.0, (float)$timeout);
            $deadlineMonotonic = (\hrtime(true) / 1_000_000_000) + $timeout;
            $namespaceLock = self::gatewayEndpointNamespaceLockForFile($file);
            if ($namespaceLock === null) {
                return self::atomicWriteJsonStaticUnlocked($file, $data, $timeout);
            }
            $recoveryValidator = self::endpointRecoveryValidator($file);
            return GatewayProjectStateFilesystem::withExclusiveLock(
                $namespaceLock,
                static function () use (
                    $file,
                    $data,
                    $deadlineMonotonic,
                    $recoveryValidator,
                ): bool {
                    $remaining = $deadlineMonotonic
                        - (\hrtime(true) / 1_000_000_000);
                    if ($remaining <= 0.0) {
                        throw new \RuntimeException(
                            'WLS endpoint namespace publication deadline was exhausted.',
                        );
                    }
                    return self::atomicWriteJsonStaticUnlocked(
                        $file,
                        $data,
                        $remaining,
                        $recoveryValidator,
                    );
                },
                waitTimeoutSeconds: $timeout,
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 静态原子更新 JSON 文件（带排他锁）
     */
    public static function updateJsonFileAtomically(
        string $file,
        callable $modifier,
        float $timeout = 5.0,
    ): bool
    {
        $dir = \dirname($file);
        if ($timeout <= 0
            || (!\is_dir($dir) && !@\mkdir($dir, 0755, true) && !\is_dir($dir))
        ) {
            return false;
        }
        try {
            $timeout = \min(300.0, (float)$timeout);
            $deadlineMonotonic = (\hrtime(true) / 1_000_000_000) + $timeout;
            $namespaceLock = self::gatewayEndpointNamespaceLockForFile($file);
            if ($namespaceLock === null) {
                return self::updateJsonFileAtomicallyUnlocked(
                    $file,
                    $modifier,
                    $timeout,
                );
            }
            $recoveryValidator = self::endpointRecoveryValidator($file);
            return GatewayProjectStateFilesystem::withExclusiveLock(
                $namespaceLock,
                static function () use (
                    $file,
                    $modifier,
                    $deadlineMonotonic,
                    $recoveryValidator,
                ): bool {
                    $remaining = $deadlineMonotonic
                        - (\hrtime(true) / 1_000_000_000);
                    if ($remaining <= 0.0) {
                        throw new \RuntimeException(
                            'WLS endpoint namespace update deadline was exhausted.',
                        );
                    }
                    return self::updateJsonFileAtomicallyUnlocked(
                        $file,
                        $modifier,
                        $remaining,
                        $recoveryValidator,
                    );
                },
                waitTimeoutSeconds: $timeout,
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Read one bounded JSON authority without following links. Recovery is a
     * writer concern and is intentionally not triggered by status/peek reads.
     *
     * @param \Closure(string):void $validator
     * @return array<string, mixed>|null
     */
    public static function readValidatedJsonStatic(
        string $file,
        \Closure $validator,
        string $label,
        int $maximumBytes = self::MAX_ATOMIC_JSON_BYTES,
    ): ?array {
        if ($label === '' || $maximumBytes < 1) {
            throw new \InvalidArgumentException(
                'Validated WLS JSON read boundary is invalid.'
            );
        }
        $raw = GatewayProjectStateFilesystem::readOptional(
            $file,
            $maximumBytes,
            $label,
        );
        if ($raw === null) {
            return null;
        }
        $validator($raw);
        $decoded = \json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($decoded)) {
            throw new \RuntimeException($label . ' is not a JSON object.');
        }
        return $decoded;
    }

    /**
     * Publish a semantically validated JSON authority and converge exact old
     * `.tmp.<pid>` plus current atomic-write recovery artifacts under one
     * stable target lock.
     *
     * @param \Closure(string):void $validator
     */
    public static function atomicWriteValidatedJsonStatic(
        string $file,
        array $data,
        \Closure $validator,
        string $label,
        int $maximumBytes = self::MAX_ATOMIC_JSON_BYTES,
        float $timeout = 5.0,
    ): bool {
        $json = self::encodeValidatedJson($data, $validator, $label, $maximumBytes);
        if ($json === null
            || !self::prepareValidatedJsonDirectory($file, $timeout)
        ) {
            return false;
        }
        try {
            return GatewayProjectStateFilesystem::withExclusiveLock(
                $file . '.lock',
                static function () use (
                    $file,
                    $json,
                    $validator,
                    $label,
                    $maximumBytes,
                ): bool {
                    self::recoverValidatedJsonArtifactsLocked(
                        $file,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    GatewayProjectStateFilesystem::atomicWrite($file, $json, 0600);
                    self::recoverValidatedJsonArtifactsLocked(
                        $file,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    $published = GatewayProjectStateFilesystem::read(
                        $file,
                        $maximumBytes,
                        $label,
                    );
                    $validator($published);
                    if (!\hash_equals($json, $published)) {
                        throw new \RuntimeException(
                            $label . ' publication did not preserve the selected generation.'
                        );
                    }
                    return true;
                },
                waitTimeoutSeconds: \min(300.0, $timeout),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $modifier
     * @param \Closure(string):void $validator
     */
    public static function updateValidatedJsonFileAtomically(
        string $file,
        callable $modifier,
        \Closure $validator,
        string $label,
        int $maximumBytes = self::MAX_ATOMIC_JSON_BYTES,
        float $timeout = 5.0,
    ): bool {
        if (!self::prepareValidatedJsonDirectory($file, $timeout)) {
            return false;
        }
        try {
            return GatewayProjectStateFilesystem::withExclusiveLock(
                $file . '.lock',
                static function () use (
                    $file,
                    $modifier,
                    $validator,
                    $label,
                    $maximumBytes,
                ): bool {
                    self::recoverValidatedJsonArtifactsLocked(
                        $file,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    $raw = GatewayProjectStateFilesystem::readOptional(
                        $file,
                        $maximumBytes,
                        $label,
                    );
                    $data = [];
                    if ($raw !== null) {
                        $validator($raw);
                        $decoded = \json_decode(
                            $raw,
                            true,
                            512,
                            JSON_THROW_ON_ERROR,
                        );
                        if (!\is_array($decoded)) {
                            throw new \RuntimeException(
                                $label . ' is not a JSON object.'
                            );
                        }
                        $data = $decoded;
                    }
                    $next = $modifier($data);
                    if (!\is_array($next)) {
                        throw new \RuntimeException(
                            $label . ' modifier returned invalid state.'
                        );
                    }
                    if ($next === $data) {
                        return true;
                    }
                    $json = self::encodeValidatedJson(
                        $next,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    if ($json === null) {
                        throw new \RuntimeException(
                            $label . ' could not be encoded safely.'
                        );
                    }
                    if ($raw !== null && \hash_equals($raw, $json)) {
                        return true;
                    }
                    GatewayProjectStateFilesystem::atomicWrite($file, $json, 0600);
                    self::recoverValidatedJsonArtifactsLocked(
                        $file,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    $published = GatewayProjectStateFilesystem::read(
                        $file,
                        $maximumBytes,
                        $label,
                    );
                    $validator($published);
                    if (!\hash_equals($json, $published)) {
                        throw new \RuntimeException(
                            $label . ' update did not preserve the selected generation.'
                        );
                    }
                    return true;
                },
                waitTimeoutSeconds: \min(300.0, $timeout),
            );
        } catch (\Throwable $throwable) {
            throw new \RuntimeException(
                $label . ' atomic update failed: ' . $throwable->getMessage(),
                0,
                $throwable,
            );
        }
    }

    /**
     * Remove only the exact semantic generation selected by the caller.
     *
     * @param \Closure(array<string,mixed>):bool $predicate
     * @param \Closure(string):void $validator
     */
    public static function removeValidatedJsonFileIf(
        string $file,
        \Closure $predicate,
        \Closure $validator,
        string $label,
        int $maximumBytes = self::MAX_ATOMIC_JSON_BYTES,
        float $timeout = 5.0,
    ): bool {
        if (!self::prepareValidatedJsonDirectory($file, $timeout)) {
            return false;
        }
        try {
            return GatewayProjectStateFilesystem::withExclusiveLock(
                $file . '.lock',
                static function () use (
                    $file,
                    $predicate,
                    $validator,
                    $label,
                    $maximumBytes,
                ): bool {
                    self::recoverValidatedJsonArtifactsLocked(
                        $file,
                        $validator,
                        $label,
                        $maximumBytes,
                    );
                    $selected = @\lstat($file);
                    if (!\is_array($selected)) {
                        if (\file_exists($file) || \is_link($file)) {
                            throw new \RuntimeException(
                                $label . ' removal target is indeterminate.'
                            );
                        }
                        return true;
                    }
                    $raw = GatewayProjectStateFilesystem::read(
                        $file,
                        $maximumBytes,
                        $label,
                    );
                    $validator($raw);
                    $decoded = \json_decode(
                        $raw,
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                    if (!\is_array($decoded) || !$predicate($decoded)) {
                        return false;
                    }
                    $recheckedRaw = GatewayProjectStateFilesystem::read(
                        $file,
                        $maximumBytes,
                        $label,
                    );
                    $validator($recheckedRaw);
                    $rechecked = @\lstat($file);
                    if (!\hash_equals($raw, $recheckedRaw)
                        || !\is_array($rechecked)
                        || !self::sameValidatedJsonFileState($selected, $rechecked)
                    ) {
                        throw new \RuntimeException(
                            $label . ' generation changed before removal.'
                        );
                    }
                    if (!GatewayProjectStateFilesystem::removeRegular(
                        $file,
                        $label,
                        $rechecked,
                    )) {
                        throw new \RuntimeException(
                            'Unable to remove ' . $label . '.'
                        );
                    }
                    return true;
                },
                waitTimeoutSeconds: \min(300.0, $timeout),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    private static function prepareValidatedJsonDirectory(
        string $file,
        float $timeout,
    ): bool {
        if ($file === ''
            || \str_contains($file, "\0")
            || !\is_finite($timeout)
            || $timeout <= 0.0
            || $timeout > 300.0
        ) {
            return false;
        }
        $directory = \dirname($file);
        if (!\is_dir($directory)
            && !@\mkdir($directory, 0755, true)
            && !\is_dir($directory)
        ) {
            return false;
        }
        $status = @\lstat($directory);
        return \is_array($status)
            && !\is_link($directory)
            && ((((int)($status['mode'] ?? 0)) & 0170000) === 0040000);
    }

    /**
     * @param \Closure(string):void $validator
     */
    private static function encodeValidatedJson(
        array $data,
        \Closure $validator,
        string $label,
        int $maximumBytes,
    ): ?string {
        if ($label === '' || $maximumBytes < 1) {
            return null;
        }
        try {
            $json = \json_encode(
                $data,
                JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR,
            );
            if (\strlen($json) > $maximumBytes) {
                return null;
            }
            $validator($json);
            return $json;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param \Closure(string):void $validator
     */
    private static function recoverValidatedJsonArtifactsLocked(
        string $target,
        \Closure $validator,
        string $label,
        int $maximumBytes,
    ): void {
        $selected = self::validatedJsonRecoverySnapshot(
            $target,
            $validator,
            $label,
            $maximumBytes,
        );
        if ($selected['artifacts'] === []) {
            if ($selected['target_status'] !== null && !$selected['target_valid']) {
                throw new \RuntimeException($label . ' committed target is invalid.');
            }
            return;
        }
        $rechecked = self::validatedJsonRecoverySnapshot(
            $target,
            $validator,
            $label,
            $maximumBytes,
        );
        self::assertEquivalentValidatedJsonRecoverySnapshots(
            $selected,
            $rechecked,
            $label,
        );

        if (!$rechecked['target_valid']) {
            $backups = \array_values(\array_filter(
                $rechecked['artifacts'],
                static fn(array $artifact): bool => $artifact['kind'] === 'atomic backup',
            ));
            if (\count($backups) !== 1) {
                if ($rechecked['target_status'] !== null || $backups !== []) {
                    throw new \RuntimeException(
                        $label . ' has no unambiguous valid backup generation.'
                    );
                }
            } else {
                $backup = $backups[0];
                GatewayProjectStateFilesystem::restoreVerifiedAtomicBackup(
                    $backup['path'],
                    $target,
                    $backup['identity'],
                    $rechecked['target_status'],
                    $backup['digest'],
                    $backup['size'],
                    0600,
                );
                $rechecked = self::validatedJsonRecoverySnapshot(
                    $target,
                    $validator,
                    $label,
                    $maximumBytes,
                );
                if (!$rechecked['target_valid']) {
                    throw new \RuntimeException(
                        $label . ' backup restoration did not publish a valid target.'
                    );
                }
            }
        }

        $targetIdentity = $rechecked['target_status'];
        foreach ($rechecked['artifacts'] as $artifact) {
            $currentTarget = @\lstat($target);
            if (!self::sameOptionalValidatedJsonFileState(
                $targetIdentity,
                \is_array($currentTarget) ? $currentTarget : null,
            )) {
                throw new \RuntimeException(
                    $label . ' target changed during recovery cleanup.'
                );
            }
            if (!GatewayProjectStateFilesystem::removeRegular(
                $artifact['path'],
                $label . ' interrupted publication artifact',
                $artifact['identity'],
            )) {
                throw new \RuntimeException(
                    'Unable to collect an interrupted ' . $label . ' publication.'
                );
            }
        }
        $after = self::validatedJsonRecoverySnapshot(
            $target,
            $validator,
            $label,
            $maximumBytes,
        );
        if ($after['artifacts'] !== []
            || !self::sameOptionalValidatedJsonFileState(
                $targetIdentity,
                $after['target_status'],
            )
        ) {
            throw new \RuntimeException(
                $label . ' recovery did not converge on one stable generation.'
            );
        }
    }

    /**
     * @param \Closure(string):void $validator
     * @return array{
     *   directory:array<string|int,mixed>,
     *   target_status:array<string|int,mixed>|null,
     *   target_valid:bool,
     *   artifacts:array<string,array{
     *     path:string,kind:string,identity:array<string|int,mixed>,digest:string,size:int
     *   }>
     * }
     */
    private static function validatedJsonRecoverySnapshot(
        string $target,
        \Closure $validator,
        string $label,
        int $maximumBytes,
    ): array {
        $directory = \dirname($target);
        $directoryBefore = @\lstat($directory);
        if (!\is_array($directoryBefore)
            || \is_link($directory)
            || ((((int)($directoryBefore['mode'] ?? 0)) & 0170000) !== 0040000)
        ) {
            throw new \RuntimeException($label . ' directory is missing or unsafe.');
        }
        $targetLeaf = \basename(\str_replace('\\', '/', $target));
        if ($targetLeaf === '' || $targetLeaf === '.' || $targetLeaf === '..') {
            throw new \RuntimeException($label . ' target leaf is invalid.');
        }
        $targetFolded = \strtolower($targetLeaf);
        $legacyPrefix = $targetLeaf . '.tmp.';
        $stagingPrefix = $targetLeaf . '.tmp-';
        $backupPrefix = $targetLeaf . '.wls-backup-';
        $legacyPattern = '/\A' . \preg_quote($legacyPrefix, '/')
            . '[1-9][0-9]{0,18}\z/Du';
        $stagingPattern = '/\A' . \preg_quote($stagingPrefix, '/')
            . '[a-f0-9]{24}\z/Du';
        $backupPattern = '/\A' . \preg_quote($backupPrefix, '/')
            . '[a-f0-9]{16}\z/Du';
        $handle = @\opendir($directory);
        if (!\is_resource($handle)) {
            throw new \RuntimeException($label . ' directory cannot be enumerated.');
        }
        $targetStatus = null;
        $targetValid = false;
        $artifacts = [];
        $visited = 0;
        try {
            while (($leaf = @\readdir($handle)) !== false) {
                if ($leaf === '.' || $leaf === '..') {
                    continue;
                }
                if (++$visited > self::MAX_VALIDATED_JSON_DIRECTORY_ENTRIES) {
                    throw new \RuntimeException(
                        $label . ' directory exceeds its fixed raw entry quota.'
                    );
                }
                $folded = \strtolower($leaf);
                $path = $directory . DIRECTORY_SEPARATOR . $leaf;
                if (\hash_equals($targetFolded, $folded)) {
                    if (!\hash_equals($targetLeaf, $leaf)) {
                        throw new \RuntimeException(
                            $label . ' target has a non-canonical case alias.'
                        );
                    }
                    $targetStatus = self::validatedJsonManagedFileStatus(
                        $path,
                        $maximumBytes,
                        $label,
                        false,
                    );
                    $raw = GatewayProjectStateFilesystem::read(
                        $path,
                        $maximumBytes,
                        $label,
                    );
                    try {
                        $validator($raw);
                        $targetValid = true;
                    } catch (\Throwable) {
                        $targetValid = false;
                    }
                    $after = @\lstat($path);
                    if (!\is_array($after)
                        || !self::sameValidatedJsonFileState($targetStatus, $after)
                    ) {
                        throw new \RuntimeException(
                            $label . ' target changed during semantic validation.'
                        );
                    }
                    $targetStatus = $after;
                    continue;
                }
                $legacyNamespace = \str_starts_with(
                    $folded,
                    \strtolower($legacyPrefix),
                );
                $stagingNamespace = \str_starts_with(
                    $folded,
                    \strtolower($stagingPrefix),
                );
                $backupNamespace = \str_starts_with(
                    $folded,
                    \strtolower($backupPrefix),
                );
                if (!$legacyNamespace && !$stagingNamespace && !$backupNamespace) {
                    continue;
                }
                if (!\hash_equals($leaf, $folded)) {
                    throw new \RuntimeException(
                        $label . ' recovery contains a non-canonical case alias.'
                    );
                }
                $kind = '';
                if ($legacyNamespace && \preg_match($legacyPattern, $leaf) === 1) {
                    $kind = 'legacy staging';
                } elseif ($stagingNamespace && \preg_match($stagingPattern, $leaf) === 1) {
                    $kind = 'atomic staging';
                } elseif ($backupNamespace && \preg_match($backupPattern, $leaf) === 1) {
                    $kind = 'atomic backup';
                } else {
                    throw new \RuntimeException(
                        $label . ' recovery contains a malformed reserved leaf.'
                    );
                }
                if (\count($artifacts) >= self::MAX_VALIDATED_JSON_RECOVERY_ARTIFACTS) {
                    throw new \RuntimeException(
                        $label . ' recovery artifact quota is exhausted.'
                    );
                }
                $identity = self::validatedJsonManagedFileStatus(
                    $path,
                    $maximumBytes,
                    $label . ' recovery artifact',
                    $kind === 'atomic backup' || $kind === 'atomic staging',
                );
                $digest = '';
                $size = (int)($identity['size'] ?? -1);
                if ($kind === 'atomic backup') {
                    $raw = GatewayProjectStateFilesystem::read(
                        $path,
                        $maximumBytes,
                        $label . ' recovery backup',
                    );
                    $validator($raw);
                    $digest = \hash('sha256', $raw);
                    $after = @\lstat($path);
                    if (!\is_array($after)
                        || !self::sameValidatedJsonFileState($identity, $after)
                    ) {
                        throw new \RuntimeException(
                            $label . ' recovery backup changed during validation.'
                        );
                    }
                    $identity = $after;
                }
                $artifacts[$path] = [
                    'path' => $path,
                    'kind' => $kind,
                    'identity' => $identity,
                    'digest' => $digest,
                    'size' => $size,
                ];
            }
        } finally {
            @\closedir($handle);
        }
        if ($targetStatus === null
            && (\file_exists($target) || \is_link($target))
        ) {
            throw new \RuntimeException($label . ' target is indeterminate or unsafe.');
        }
        $directoryAfter = @\lstat($directory);
        if (!\is_array($directoryAfter)
            || !self::sameValidatedJsonFileState($directoryBefore, $directoryAfter)
        ) {
            throw new \RuntimeException(
                $label . ' recovery directory changed during inspection.'
            );
        }
        \ksort($artifacts, SORT_STRING);
        return [
            'directory' => $directoryAfter,
            'target_status' => $targetStatus,
            'target_valid' => $targetValid,
            'artifacts' => $artifacts,
        ];
    }

    /** @return array<string|int,mixed> */
    private static function validatedJsonManagedFileStatus(
        string $path,
        int $maximumBytes,
        string $label,
        bool $requireAtomicMode,
    ): array {
        $before = @\lstat($path);
        if (!\is_array($before)
            || \is_link($path)
            || ((((int)($before['mode'] ?? 0)) & 0170000) !== 0100000)
            || (int)($before['nlink'] ?? 0) !== 1
        ) {
            throw new \RuntimeException(
                $label . ' must be one regular non-linked file.'
            );
        }
        $mode = ((int)($before['mode'] ?? 0)) & 0777;
        if (\PHP_OS_FAMILY !== 'Windows'
            && (($requireAtomicMode && $mode !== 0600)
                || (!$requireAtomicMode && ($mode & 0022) !== 0))
        ) {
            throw new \RuntimeException($label . ' mode is unsafe.');
        }
        $size = GatewayProjectStateFilesystem::size(
            $path,
            $maximumBytes,
            $label,
        );
        $after = @\lstat($path);
        if (!\is_int($size)
            || !\is_array($after)
            || !self::sameValidatedJsonFileState($before, $after)
        ) {
            throw new \RuntimeException($label . ' changed during inspection.');
        }
        return $after;
    }

    /**
     * @param array{
     *   directory:array<string|int,mixed>,
     *   target_status:array<string|int,mixed>|null,
     *   target_valid:bool,
     *   artifacts:array<string,array{path:string,kind:string,identity:array<string|int,mixed>,digest:string,size:int}>
     * } $selected
     * @param array{
     *   directory:array<string|int,mixed>,
     *   target_status:array<string|int,mixed>|null,
     *   target_valid:bool,
     *   artifacts:array<string,array{path:string,kind:string,identity:array<string|int,mixed>,digest:string,size:int}>
     * } $rechecked
     */
    private static function assertEquivalentValidatedJsonRecoverySnapshots(
        array $selected,
        array $rechecked,
        string $label,
    ): void {
        if (!self::sameValidatedJsonFileState(
            $selected['directory'],
            $rechecked['directory'],
        )
            || !self::sameOptionalValidatedJsonFileState(
                $selected['target_status'],
                $rechecked['target_status'],
            )
            || $selected['target_valid'] !== $rechecked['target_valid']
            || \array_keys($selected['artifacts']) !== \array_keys($rechecked['artifacts'])
        ) {
            throw new \RuntimeException(
                $label . ' recovery namespace changed before cleanup.'
            );
        }
        foreach ($selected['artifacts'] as $path => $artifact) {
            $current = $rechecked['artifacts'][$path] ?? null;
            if (!\is_array($current)
                || !\hash_equals($artifact['kind'], $current['kind'])
                || !\hash_equals($artifact['digest'], $current['digest'])
                || $artifact['size'] !== $current['size']
                || !self::sameValidatedJsonFileState(
                    $artifact['identity'],
                    $current['identity'],
                )
            ) {
                throw new \RuntimeException(
                    $label . ' recovery artifact changed before cleanup.'
                );
            }
        }
    }

    /**
     * @param array<string|int,mixed> $before
     * @param array<string|int,mixed> $after
     */
    private static function sameValidatedJsonFileState(
        array $before,
        array $after,
    ): bool {
        foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
            if (!\array_key_exists($field, $before)
                || !\array_key_exists($field, $after)
                || (int)$before[$field] !== (int)$after[$field]
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string|int,mixed>|null $before
     * @param array<string|int,mixed>|null $after
     */
    private static function sameOptionalValidatedJsonFileState(
        ?array $before,
        ?array $after,
    ): bool {
        if ($before === null || $after === null) {
            return $before === null && $after === null;
        }
        return self::sameValidatedJsonFileState($before, $after);
    }

    private static function atomicWriteJsonStaticUnlocked(
        string $file,
        array $data,
        float $timeout,
        ?\Closure $recoveryValidator = null,
    ): bool {
        $json = \json_encode(
            $data,
            JSON_PRETTY_PRINT
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR,
        );
        if (\strlen($json) > self::MAX_ATOMIC_JSON_BYTES) {
            return false;
        }
        return GatewayProjectStateFilesystem::withExclusiveLock(
            $file . '.lock',
            static function () use ($file, $json, $recoveryValidator): bool {
                if ($recoveryValidator !== null) {
                    GatewayProjectStateFilesystem::cleanupAtomicWriteRecoveryBackups(
                        $file,
                        GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES,
                        'WLS instance endpoint',
                        $recoveryValidator,
                    );
                }
                GatewayProjectStateFilesystem::atomicWrite($file, $json, 0600);
                return true;
            },
            waitTimeoutSeconds: $timeout,
        );
    }

    private static function updateJsonFileAtomicallyUnlocked(
        string $file,
        callable $modifier,
        float $timeout = 5.0,
        ?\Closure $recoveryValidator = null,
    ): bool {
        return GatewayProjectStateFilesystem::withExclusiveLock(
            $file . '.lock',
            static function () use ($file, $modifier, $recoveryValidator): bool {
                if ($recoveryValidator !== null) {
                    GatewayProjectStateFilesystem::cleanupAtomicWriteRecoveryBackups(
                        $file,
                        GatewayProjectEndpointReader::MAX_ENDPOINT_BYTES,
                        'WLS instance endpoint',
                        $recoveryValidator,
                    );
                }
                $content = GatewayProjectStateFilesystem::readOptional(
                    $file,
                    self::MAX_ATOMIC_JSON_BYTES,
                    'WLS atomic JSON state',
                    true,
                );
                $data = [];
                if ($content !== null && $content !== '') {
                    $decoded = \json_decode(
                        $content,
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                    if (!\is_array($decoded)) {
                        throw new \RuntimeException(
                            'WLS atomic JSON state is not an object or array.',
                        );
                    }
                    $data = $decoded;
                }
                $newData = $modifier($data);
                if (!\is_array($newData)) {
                    throw new \RuntimeException(
                        'WLS atomic JSON modifier returned invalid state.',
                    );
                }
                $json = \json_encode(
                    $newData,
                    JSON_PRETTY_PRINT
                        | JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES
                        | JSON_THROW_ON_ERROR,
                );
                if (\strlen($json) > self::MAX_ATOMIC_JSON_BYTES) {
                    throw new \RuntimeException(
                        'WLS atomic JSON state exceeds its fixed size limit.',
                    );
                }
                GatewayProjectStateFilesystem::atomicWrite($file, $json, 0600);
                return true;
            },
            waitTimeoutSeconds: \min(300.0, $timeout),
        );
    }

    private static function gatewayEndpointNamespaceLockForFile(
        string $file,
    ): ?string {
        if (\str_contains($file, "\0")
            || \preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\.json\z/D', \basename($file)) !== 1
        ) {
            return null;
        }
        $expectedDirectory = \realpath(Env::varDir() . self::INSTANCE_SUBDIR);
        $actualDirectory = \realpath(\dirname($file));
        if (!\is_string($expectedDirectory)
            || !\is_string($actualDirectory)
            || !\hash_equals(
                \PHP_OS_FAMILY === 'Windows' ? \strtolower($expectedDirectory) : $expectedDirectory,
                \PHP_OS_FAMILY === 'Windows' ? \strtolower($actualDirectory) : $actualDirectory,
            )
        ) {
            return null;
        }
        return \rtrim($actualDirectory, '/\\') . DIRECTORY_SEPARATOR
            . self::GATEWAY_ENDPOINT_NAMESPACE_LOCK;
    }
}
