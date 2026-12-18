<?php
declare(strict_types=1);

/**
 * Weline Server Worker 独立进程
 *
 * 用法: php worker.php <host> <port> <worker_id> [instance_name]
 *
 * 该 Worker 进程集成框架路由，支持完整的 HTTP 请求处理
 * 包含健康检查接口 /_wls/health（仅本地访问）
 * 维护模式由框架自动处理
 *
 * ┌─────────────────────────────────────────────────────────────────────────────┐
 * │  WLS 仅监听 loopback 明文 HTTP/1.1，不能直接暴露公网。                         │
 * │  公网 TLS 1.3、H2/H1 与可用时 H3 只由项目托管 Nginx 提供。                     │
 * │  Nginx 回源示例：proxy_pass http://127.0.0.1:9090;                            │
 * │  worker.php 只接受由认证 Master 启动的内部监听。                              │
 * └─────────────────────────────────────────────────────────────────────────────┘
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worker_runtime_common.php';

$wlsMemoryLimit = '256M';
@\ini_set('memory_limit', $wlsMemoryLimit);

// 获取参数
$host = $argv[1] ?? '127.0.0.1';
$port = (int) ($argv[2] ?? 9981);
$workerId = (int) ($argv[3] ?? 1);
$instanceName = $argv[4] ?? 'default';

// 解析命令行参数
$processName = '';
$isFrontend = false;
$wlsListenerMode = '';
$listenFd = 0;          // POSIX direct: Master 预绑定的共享监听 FD
$wlsLoopDriver = 'auto';
$orchestratorEpoch = 0;
$orchestratorLaunchId = '';
$workerCount = 1;
$wlsRuntimeTopology = '';
$masterLeaseFile = '';
$masterToken = '';
$publicOrigin = '';
$wlsEdgeAdapter = '';
$gatewayBackendTokenFile = '';
$gatewayProjectUuid = '';
$gatewayInstanceGeneration = 0;
$gatewayInstanceLaunchId = '';
$gatewayListenerHost = '';
$gatewayListenerPort = 0;
$gatewayHostLeaseId = '';
$gatewaySessionCapability = '';
$gatewaySessionCapabilityEvidenceDigest = '';
$isMaintenanceWorker = false;
$isGatewayJoinBackend = false;
$orchestratorSlotId = '';
$orchestratorLeaseId = '';
$orchestratorGeneration = 0;
$windowsListenerHandoffPath = '';
$windowsListenerHandoffId = '';
$windowsListenerIntentDigest = '';
$windowsListenerLeaseInstance = '';
$windowsListenerWlsInstance = '';
$windowsListenerMasterLaunchId = '';

foreach ($argv as $arg) {
    if (\str_starts_with($arg, '--name=')) {
        $processName = \substr($arg, 7);
    } elseif ($arg === '--frontend' || $arg === '-frontend') {
        $isFrontend = true;
    } elseif (\str_starts_with($arg, '--wls-listener-mode=')) {
        $wlsListenerMode = \strtolower(\trim((string)\substr($arg, 20)));
    } elseif (\str_starts_with($arg, '--listen-fd=')) {
        $listenFd = (int)\substr($arg, 12);
    } elseif (\str_starts_with($arg, '--control-port=')) {
        $controlPort = (int)\substr($arg, 15);
    } elseif ($arg === '--maintenance') {
        $isMaintenanceWorker = true;
    } elseif ($arg === '--gateway-join-backend') {
        $isGatewayJoinBackend = true;
    } elseif (\str_starts_with($arg, '--master-pid=')) {
        $masterPid = (int)\substr($arg, 13);
    } elseif (\str_starts_with($arg, '--epoch=')) {
        $orchestratorEpoch = (int)\substr($arg, 8);
    } elseif (\str_starts_with($arg, '--launch-id=')) {
        $orchestratorLaunchId = (string)\substr($arg, 12);
    } elseif (\str_starts_with($arg, '--master-lease-file=')) {
        $masterLeaseFile = (string)\substr($arg, 20);
    } elseif (\str_starts_with($arg, '--master-token=')) {
        \fwrite(\STDERR, "Worker --master-token is forbidden; use the protected child ledger.\n");
        exit(1);
    } elseif (\str_starts_with($arg, '--wls-loop-driver=')) {
        $wlsLoopDriver = (string)\substr($arg, 18);
    } elseif (\str_starts_with($arg, '--memory-limit=')) {
        $wlsMemoryLimit = wlsNormalizeMemoryLimit(\substr($arg, 15));
    } elseif (\str_starts_with($arg, '--worker-count=')) {
        $workerCount = \max(1, (int)\substr($arg, 15));
    } elseif (\str_starts_with($arg, '--wls-runtime-topology=')) {
        $wlsRuntimeTopology = \strtolower(\trim((string)\substr($arg, 23)));
    } elseif (\str_starts_with($arg, '--public-origin=')) {
        $publicOrigin = (string)\substr($arg, 16);
    } elseif (\str_starts_with($arg, '--wls-edge-adapter=')) {
        $wlsEdgeAdapter = \strtolower(\trim((string)\substr($arg, 19)));
    } elseif (\str_starts_with($arg, '--gateway-backend-token-file=')) {
        $candidate = \trim((string)\substr(
            $arg,
            \strlen('--gateway-backend-token-file='),
        ));
        if ($gatewayBackendTokenFile !== ''
            && !\hash_equals($gatewayBackendTokenFile, $candidate)
        ) {
            throw new \RuntimeException(
                'Worker received conflicting gateway backend token arguments.',
            );
        }
        $gatewayBackendTokenFile = $candidate;
    } elseif (\str_starts_with($arg, '--gateway-project-uuid=')) {
        $gatewayProjectUuid = \strtolower(\trim((string)\substr($arg, 23)));
    } elseif (\str_starts_with($arg, '--gateway-instance-generation=')) {
        $gatewayInstanceGeneration = (int)\substr($arg, 30);
    } elseif (\str_starts_with($arg, '--gateway-instance-launch-id=')) {
        $gatewayInstanceLaunchId = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--gateway-instance-launch-id='),
        )));
    } elseif (\str_starts_with($arg, '--gateway-listener-host=')) {
        $candidate = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--gateway-listener-host='),
        )));
        if ($gatewayListenerHost !== '' && !\hash_equals($gatewayListenerHost, $candidate)) {
            throw new \RuntimeException(
                'Worker received conflicting gateway listener host arguments.',
            );
        }
        $gatewayListenerHost = $candidate;
    } elseif (\str_starts_with($arg, '--gateway-listener-port=')) {
        $candidate = (int)\substr($arg, \strlen('--gateway-listener-port='));
        if ($gatewayListenerPort !== 0 && $gatewayListenerPort !== $candidate) {
            throw new \RuntimeException(
                'Worker received conflicting gateway listener port arguments.',
            );
        }
        $gatewayListenerPort = $candidate;
    } elseif (\str_starts_with($arg, '--gateway-host-lease-id=')) {
        $gatewayHostLeaseId = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--gateway-host-lease-id='),
        )));
    } elseif (\str_starts_with($arg, '--gateway-session-capability=')) {
        $gatewaySessionCapability = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--gateway-session-capability='),
        )));
    } elseif (\str_starts_with($arg, '--gateway-session-capability-evidence-digest=')) {
        $gatewaySessionCapabilityEvidenceDigest = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--gateway-session-capability-evidence-digest='),
        )));
    } elseif (\str_starts_with($arg, '--slot-id=')) {
        $orchestratorSlotId = \trim((string)\substr($arg, 10));
    } elseif (\str_starts_with($arg, '--lease-id=')) {
        $orchestratorLeaseId = \strtolower(\trim((string)\substr($arg, 11)));
    } elseif (\str_starts_with($arg, '--slot-generation=')) {
        $orchestratorGeneration = (int)\substr($arg, 18);
    } elseif (\str_starts_with($arg, '--windows-listener-handoff=')) {
        $windowsListenerHandoffPath = (string)\substr(
            $arg,
            \strlen('--windows-listener-handoff='),
        );
    } elseif (\str_starts_with($arg, '--windows-listener-handoff-id=')) {
        $windowsListenerHandoffId = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--windows-listener-handoff-id='),
        )));
    } elseif (\str_starts_with($arg, '--windows-listener-intent-digest=')) {
        $windowsListenerIntentDigest = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--windows-listener-intent-digest='),
        )));
    } elseif (\str_starts_with($arg, '--windows-listener-lease-instance=')) {
        $windowsListenerLeaseInstance = \trim((string)\substr(
            $arg,
            \strlen('--windows-listener-lease-instance='),
        ));
    } elseif (\str_starts_with($arg, '--windows-listener-wls-instance=')) {
        $windowsListenerWlsInstance = \trim((string)\substr(
            $arg,
            \strlen('--windows-listener-wls-instance='),
        ));
    } elseif (\str_starts_with($arg, '--windows-listener-master-launch-id=')) {
        $windowsListenerMasterLaunchId = \strtolower(\trim((string)\substr(
            $arg,
            \strlen('--windows-listener-master-launch-id='),
        )));
    }
}
$configuredEnvironmentPath = static function (string $name): string {
    $values = [];
    foreach ([
        $_SERVER[$name] ?? null,
        $_ENV[$name] ?? null,
        \getenv($name),
    ] as $value) {
        if (!\is_string($value) || \trim($value) === '') {
            continue;
        }
        $value = \trim($value);
        if (\str_contains($value, "\0")) {
            throw new \RuntimeException($name . ' contains a null byte.');
        }
        $identity = PHP_OS_FAMILY === 'Windows'
            ? \strtolower(\str_replace('\\', '/', $value))
            : \str_replace('\\', '/', $value);
        $values[$identity] = $value;
    }
    if (\count($values) > 1) {
        throw new \RuntimeException($name . ' has conflicting environment values.');
    }
    return $values === [] ? '' : (string)\reset($values);
};
$mergeConfiguredPath = static function (
    string $argument,
    string $environment,
    string $label,
): string {
    if ($argument === '') {
        return $environment;
    }
    if ($environment === '') {
        return $argument;
    }
    $argumentIdentity = \str_replace('\\', '/', $argument);
    $environmentIdentity = \str_replace('\\', '/', $environment);
    if (PHP_OS_FAMILY === 'Windows') {
        $argumentIdentity = \strtolower($argumentIdentity);
        $environmentIdentity = \strtolower($environmentIdentity);
    }
    if (!\hash_equals($argumentIdentity, $environmentIdentity)) {
        throw new \RuntimeException($label . ' argument and environment paths disagree.');
    }
    return $argument;
};
$gatewayBackendTokenFile = $mergeConfiguredPath(
    $gatewayBackendTokenFile,
    $configuredEnvironmentPath('WLS_GATEWAY_BACKEND_TOKEN_FILE'),
    'Worker gateway backend token',
);
unset($configuredEnvironmentPath, $mergeConfiguredPath);
@\ini_set('memory_limit', $wlsMemoryLimit);
$normalizedListenerHost = \strtolower(\trim((string)$host));
if (!\in_array($normalizedListenerHost, ['127.0.0.1', '::1'], true)) {
    \fwrite(\STDERR, "Nginx-only Worker backend must bind to loopback.\n");
    exit(1);
}
$normalizedGatewayListenerHost = $gatewayListenerHost !== ''
    ? \strtolower(\trim($gatewayListenerHost))
    : $normalizedListenerHost;
$normalizedGatewayListenerPort = $gatewayListenerPort > 0
    ? $gatewayListenerPort
    : $port;
$controlPort = (int)($controlPort ?? 0);
$masterPid = (int)($masterPid ?? 0);
if ($controlPort <= 0
    || $masterPid <= 0
    || $orchestratorEpoch <= 0
    || \trim($orchestratorLaunchId) === ''
    || \trim($masterLeaseFile) === ''
) {
    \fwrite(\STDERR, "Authenticated Master identity is required.\n");
    exit(1);
}
if ($gatewayBackendTokenFile !== ''
    && (
        \preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            $gatewayProjectUuid,
        ) !== 1
        || $gatewayInstanceGeneration < 1
        || \preg_match('/^[a-f0-9]{32}$/D', $gatewayInstanceLaunchId) !== 1
        || !\in_array($normalizedGatewayListenerHost, ['127.0.0.1', '::1'], true)
        || $normalizedGatewayListenerPort < 1
        || $normalizedGatewayListenerPort > 65535
        || (!$isMaintenanceWorker
            && \preg_match('/^[a-f0-9]{32}$/D', $gatewayHostLeaseId) !== 1)
        || (!$isMaintenanceWorker
            && $wlsRuntimeTopology === 'dispatcher'
            && ($gatewayListenerHost === '' || $gatewayListenerPort < 1))
        || !\in_array(
            $gatewaySessionCapability,
            ['isolated', 'stateless', 'shared_session'],
            true,
        )
        || \preg_match(
            '/^[a-f0-9]{64}$/D',
            $gatewaySessionCapabilityEvidenceDigest,
        ) !== 1
        || ($gatewaySessionCapability === 'isolated'
            && !\hash_equals(
                \str_repeat('0', 64),
                $gatewaySessionCapabilityEvidenceDigest,
            ))
        || ($gatewaySessionCapability !== 'isolated'
            && \hash_equals(
                \str_repeat('0', 64),
                $gatewaySessionCapabilityEvidenceDigest,
            ))
    )
) {
    \fwrite(\STDERR, "Authenticated Gateway instance identity is required.\n");
    exit(1);
}
if ($isGatewayJoinBackend
    && \preg_match('/^[a-f0-9]{32}$/D', $gatewayHostLeaseId) !== 1
) {
    \fwrite(\STDERR, "Gateway join backend host lease identity is required.\n");
    exit(1);
}
$windowsHandoffValues = [
    $windowsListenerHandoffPath,
    $windowsListenerHandoffId,
    $windowsListenerIntentDigest,
    $windowsListenerLeaseInstance,
    $windowsListenerWlsInstance,
    $windowsListenerMasterLaunchId,
];
$windowsListenerHandoffPresent = \count(\array_filter(
    $windowsHandoffValues,
    static fn (string $value): bool => $value !== '',
)) > 0;
if ($windowsListenerHandoffPresent
    && (\PHP_OS_FAMILY !== 'Windows'
        || \in_array('', $windowsHandoffValues, true)
        || !$isGatewayJoinBackend
        || $listenFd !== 0
        || $wlsListenerMode !== 'single'
        || !\hash_equals((string)$instanceName, $windowsListenerWlsInstance)
        || !\hash_equals($gatewayInstanceLaunchId, $windowsListenerMasterLaunchId)
        || !\hash_equals($orchestratorLaunchId, $orchestratorLeaseId)
        || \preg_match('/\A[a-f0-9]{32}\z/D', $gatewayHostLeaseId) !== 1
        || \preg_match('/\A[a-f0-9]{32}\z/D', $windowsListenerHandoffId) !== 1
        || \preg_match('/\A[a-f0-9]{64}\z/D', $windowsListenerIntentDigest) !== 1
        || \preg_match('/\A[a-f0-9]{32}\z/D', $windowsListenerMasterLaunchId) !== 1
        || \preg_match('/\A[a-f0-9]{32}\z/D', $orchestratorLaunchId) !== 1
        || \preg_match('/\A[a-f0-9]{32}\z/D', $orchestratorLeaseId) !== 1
        || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $windowsListenerLeaseInstance) !== 1
        || \preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D', $windowsListenerWlsInstance) !== 1
        || \preg_match('/\Agateway_backend#[1-9][0-9]*\z/D', $orchestratorSlotId) !== 1
        || $orchestratorGeneration <= 0)
) {
    \fwrite(\STDERR, "Windows gateway join listener handoff identity is invalid.\n");
    exit(1);
}
if (\PHP_OS_FAMILY === 'Windows'
    && $isGatewayJoinBackend
    && !$windowsListenerHandoffPresent
) {
    \fwrite(\STDERR, "Windows gateway join backend requires target-bound listener adoption.\n");
    exit(1);
}
if ($gatewayHostLeaseId !== '') {
    $_SERVER['WLS_GATEWAY_HOST_LEASE_ID'] = $gatewayHostLeaseId;
    $_ENV['WLS_GATEWAY_HOST_LEASE_ID'] = $gatewayHostLeaseId;
    @\putenv('WLS_GATEWAY_HOST_LEASE_ID=' . $gatewayHostLeaseId);
}

if (!\in_array($wlsRuntimeTopology, ['direct', 'dispatcher'], true)) {
    \fwrite(\STDERR, "--wls-runtime-topology must be direct or dispatcher.\n");
    exit(1);
}
if (!\in_array($wlsListenerMode, ['single', 'reuseport', 'shared_fd', 'worker_ports'], true)) {
    \fwrite(\STDERR, "--wls-listener-mode must be single, reuseport, shared_fd, or worker_ports.\n");
    exit(1);
}
$privateListenerRequired = $isMaintenanceWorker
    || \trim($gatewayBackendTokenFile) !== '';
$privateListenerHost = \strtolower(\trim((string)$host));
if ($privateListenerRequired
    && !\in_array($privateListenerHost, ['127.0.0.1', '::1'], true)
) {
    \fwrite(\STDERR, "Private Worker requires a loopback listener.\n");
    exit(1);
}
if ($isMaintenanceWorker && $isGatewayJoinBackend) {
    \fwrite(\STDERR, "Gateway join backend cannot run in maintenance mode.\n");
    exit(1);
}
if (($wlsRuntimeTopology === 'dispatcher' && $wlsListenerMode !== 'single')
    || ($wlsRuntimeTopology === 'direct'
        && $wlsListenerMode === 'single'
        && !$privateListenerRequired)
) {
    \fwrite(\STDERR, "Listener mode does not match the selected WLS topology.\n");
    exit(1);
}
$useReusePort = $wlsListenerMode === 'reuseport';
if ($wlsListenerMode === 'shared_fd') {
    if ($listenFd < 3 || $wlsRuntimeTopology !== 'direct' || \PHP_OS_FAMILY === 'Windows') {
        \fwrite(\STDERR, "shared_fd requires POSIX direct topology and an inherited descriptor >= 3.\n");
        exit(1);
    }
} elseif ($listenFd !== 0) {
    \fwrite(\STDERR, "--listen-fd is only valid with --wls-listener-mode=shared_fd.\n");
    exit(1);
}

// 检测根目录
$bp = \dirname(__DIR__, 5) . DIRECTORY_SEPARATOR;
if (!\defined('BP')) {
    \define('BP', $bp);
}
if (!\defined('DS')) {
    \define('DS', DIRECTORY_SEPARATOR);
}
require_once __DIR__ . DS . 'windows_start_process_working_directory.php';

// Autoload before resolving the Master bootstrap endpoint.
require_once BP . 'app' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'worker_http_message.php';
$gatewayBackendTokenConfiguration = \Weline\Server\Service\Edge\Gateway\GatewayBackendIngressTokenStore::resolveConfiguredTokenFile(
    $gatewayBackendTokenFile,
);
$gatewayBackendTokenFile = $gatewayBackendTokenConfiguration['path'];
unset($gatewayBackendTokenConfiguration);

if ($windowsListenerHandoffPresent
    && !\hash_equals(
        \Weline\Server\Service\Edge\Gateway\GatewayLeaseIdentity::forRole(
            $instanceName,
            \Weline\Server\Service\Edge\Gateway\GatewayLeaseIdentity::ROLE_BACKEND,
        ),
        $windowsListenerLeaseInstance,
    )
) {
    \fwrite(\STDERR, "Windows gateway join listener lease instance is invalid.\n");
    exit(1);
}

// Publish the child-owned PHP PID before the protected credential wait. On
// Windows ARM64 x64 emulation the launcher PID is not the durable Worker PID;
// the parent needs this redacted lease before it can authorize the credential.
\Weline\Server\Service\Runtime\WorkerProcessLease::register(
    $processName,
    $orchestratorLaunchId,
    $orchestratorEpoch
);

$masterLeaseManager = new \Weline\Server\Service\MasterLeaseManager();
$masterToken = $masterLeaseManager->resolveProtectedCredentialFromArguments(
        $argv,
        $instanceName,
        $masterPid,
        $orchestratorEpoch,
    );
$masterRuntimeCredential = $masterLeaseManager->resolveProtectedRuntimeCredentialFromArguments(
    $argv,
    $instanceName,
    $masterPid,
    $orchestratorEpoch,
);

\Weline\Server\Log\LogConfig::bootstrapVerboseFromInstanceFile($instanceName);

// Master PID / lease 先验检查要早于 endpoint resolve 与 listen/bind。
if (!isset($masterPid) || $masterPid <= 0) {
    $masterPid = 0;
}
if (!isset($isMaintenanceWorker)) {
    $isMaintenanceWorker = false;
}
$childMasterGuard = new \Weline\Server\IPC\ChildControl\ChildMasterGuard(
    $masterPid,
    $masterLeaseFile,
    $masterToken,
    ($isMaintenanceWorker ? 'MaintenanceWorker' : 'Worker') . "#{$workerId}",
    $instanceName,
    $orchestratorEpoch
);
$childMasterGuard->assertAliveOrExit('启动前 Master 自治检查');

// IPC control port. Prefer the explicit Master-provided argument; the endpoint
// file is only a bootstrap pointer when the argument is absent.
if (!isset($controlPort)) {
    $controlPort = 0;
}
$supervisorEnabledRaw = \getenv('WLS_SUPERVISOR_ENABLED');
$supervisorEnabled = $supervisorEnabledRaw !== false
    && $supervisorEnabledRaw !== ''
    && \in_array(\strtolower((string) $supervisorEnabledRaw), ['1', 'true', 'yes', 'on'], true);
if ($controlPort <= 0 && !$supervisorEnabled) {
    $controlPort = \Weline\Server\IPC\ChildControl\SubprocessControlKernel::resolveControlPort($instanceName, $controlPort, 30);
}
if ($isMaintenanceWorker && !\defined('WLS_MAINTENANCE_WORKER')) {
    \define('WLS_MAINTENANCE_WORKER', true);
}
$_SERVER['WLS_PROCESS_ROLE'] = $isMaintenanceWorker ? 'maintenance' : 'worker';
$_ENV['WLS_PROCESS_ROLE'] = $_SERVER['WLS_PROCESS_ROLE'];
@\putenv('WLS_PROCESS_ROLE=' . $_SERVER['WLS_PROCESS_ROLE']);
$_SERVER['WLS_INSTANCE'] = $instanceName;
$_ENV['WLS_INSTANCE'] = $instanceName;
@\putenv('WLS_INSTANCE=' . $instanceName);
$_SERVER['WLS_WORKER_ID'] = (string)$workerId;
$_ENV['WLS_WORKER_ID'] = (string)$workerId;
@\putenv('WLS_WORKER_ID=' . (string)$workerId);
$_SERVER['WLS_WORKER_COUNT'] = (string)$workerCount;
$_ENV['WLS_WORKER_COUNT'] = (string)$workerCount;
@\putenv('WLS_WORKER_COUNT=' . (string)$workerCount);
$_SERVER['WLS_RUNTIME_TOPOLOGY'] = $wlsRuntimeTopology;
$_ENV['WLS_RUNTIME_TOPOLOGY'] = $wlsRuntimeTopology;
@\putenv('WLS_RUNTIME_TOPOLOGY=' . $wlsRuntimeTopology);
\Weline\Server\Service\Runtime\WorkerReadinessState::reset($wlsRuntimeTopology);
$_SERVER['WLS_PORT'] = (string)$port;
$_ENV['WLS_PORT'] = (string)$port;
@\putenv('WLS_PORT=' . (string)$port);
$_SERVER['WLS_MASTER_EPOCH'] = (string)$orchestratorEpoch;
$_ENV['WLS_MASTER_EPOCH'] = (string)$orchestratorEpoch;
@\putenv('WLS_MASTER_EPOCH=' . (string)$orchestratorEpoch);
$_SERVER['WLS_LAUNCH_ID'] = $orchestratorLaunchId;
$_ENV['WLS_LAUNCH_ID'] = $orchestratorLaunchId;
@\putenv('WLS_LAUNCH_ID=' . $orchestratorLaunchId);
if (!\defined('WLS_WORKER_MASTER_EPOCH')) {
    \define('WLS_WORKER_MASTER_EPOCH', $orchestratorEpoch);
}
if (!\defined('WLS_WORKER_LAUNCH_ID')) {
    \define('WLS_WORKER_LAUNCH_ID', $orchestratorLaunchId);
}
if (!\defined('WLS_WORKER_GATEWAY_BACKEND_TOKEN_FILE')) {
    \define('WLS_WORKER_GATEWAY_BACKEND_TOKEN_FILE', $gatewayBackendTokenFile);
}
if (!\defined('WLS_WORKER_GATEWAY_PROJECT_UUID')) {
    \define('WLS_WORKER_GATEWAY_PROJECT_UUID', $gatewayProjectUuid);
}
if (!\defined('WLS_WORKER_GATEWAY_INSTANCE_GENERATION')) {
    \define('WLS_WORKER_GATEWAY_INSTANCE_GENERATION', $gatewayInstanceGeneration);
}
if (!\defined('WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID')) {
    \define('WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID', $gatewayInstanceLaunchId);
}
if (!\defined('WLS_WORKER_GATEWAY_LISTENER_HOST')) {
    \define('WLS_WORKER_GATEWAY_LISTENER_HOST', $normalizedGatewayListenerHost);
}
if (!\defined('WLS_WORKER_GATEWAY_LISTENER_PORT')) {
    \define('WLS_WORKER_GATEWAY_LISTENER_PORT', $normalizedGatewayListenerPort);
}
if (!\defined('WLS_WORKER_GATEWAY_HOST_LEASE_ID')) {
    \define('WLS_WORKER_GATEWAY_HOST_LEASE_ID', $gatewayHostLeaseId);
}
if (!\defined('WLS_WORKER_GATEWAY_SESSION_CAPABILITY')) {
    \define('WLS_WORKER_GATEWAY_SESSION_CAPABILITY', $gatewaySessionCapability);
}
if (!\defined('WLS_WORKER_GATEWAY_SESSION_CAPABILITY_EVIDENCE_DIGEST')) {
    \define(
        'WLS_WORKER_GATEWAY_SESSION_CAPABILITY_EVIDENCE_DIGEST',
        $gatewaySessionCapabilityEvidenceDigest,
    );
}
if ($publicOrigin !== '') {
    $_SERVER['WLS_PUBLIC_ORIGIN'] = $publicOrigin;
    $_ENV['WLS_PUBLIC_ORIGIN'] = $publicOrigin;
    @\putenv('WLS_PUBLIC_ORIGIN=' . $publicOrigin);
}
if (\in_array($wlsEdgeAdapter, ['nginx', 'wls'], true)) {
    $_SERVER['WLS_EDGE_ADAPTER'] = $wlsEdgeAdapter;
    $_ENV['WLS_EDGE_ADAPTER'] = $wlsEdgeAdapter;
    @\putenv('WLS_EDGE_ADAPTER=' . $wlsEdgeAdapter);
}
if ($gatewayBackendTokenFile !== '') {
    $_SERVER['WLS_GATEWAY_BACKEND_TOKEN_FILE'] = $gatewayBackendTokenFile;
    $_ENV['WLS_GATEWAY_BACKEND_TOKEN_FILE'] = $gatewayBackendTokenFile;
    @\putenv('WLS_GATEWAY_BACKEND_TOKEN_FILE=' . $gatewayBackendTokenFile);
    $_SERVER['WLS_GATEWAY_PROJECT_UUID'] = $gatewayProjectUuid;
    $_ENV['WLS_GATEWAY_PROJECT_UUID'] = $gatewayProjectUuid;
    @\putenv('WLS_GATEWAY_PROJECT_UUID=' . $gatewayProjectUuid);
    $_SERVER['WLS_GATEWAY_INSTANCE_GENERATION'] = (string)$gatewayInstanceGeneration;
    $_ENV['WLS_GATEWAY_INSTANCE_GENERATION'] = (string)$gatewayInstanceGeneration;
    @\putenv('WLS_GATEWAY_INSTANCE_GENERATION=' . (string)$gatewayInstanceGeneration);
    $_SERVER['WLS_GATEWAY_INSTANCE_LAUNCH_ID'] = $gatewayInstanceLaunchId;
    $_ENV['WLS_GATEWAY_INSTANCE_LAUNCH_ID'] = $gatewayInstanceLaunchId;
    @\putenv('WLS_GATEWAY_INSTANCE_LAUNCH_ID=' . $gatewayInstanceLaunchId);
}

// 定义前端模式常量（供 WlsRuntime 使用）
if ($isFrontend && !\defined('WLS_FRONTEND_MODE')) {
    \define('WLS_FRONTEND_MODE', true);
}
// 预读 env.php 判断开发模式（在框架初始化前定义，供 WlsRequest 等使用）
$_wlsEnvFile = BP . 'app' . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'env.php';
$_wlsEnvConfig = \is_file($_wlsEnvFile) ? @include $_wlsEnvFile : [];
$_wlsSystemConfig = \is_array($_wlsEnvConfig['system'] ?? null) ? $_wlsEnvConfig['system'] : [];
$_wlsDevMode = (($_wlsSystemConfig['deploy'] ?? $_wlsEnvConfig['deploy'] ?? '') === 'dev');
if (!\defined('WLS_DEV_MODE')) {
    \define('WLS_DEV_MODE', $_wlsDevMode);
}
unset($_wlsEnvFile, $_wlsEnvConfig, $_wlsSystemConfig, $_wlsDevMode);

(new \Weline\Server\Service\LongRunningPhpRuntime())->apply();

// 初始化 WLS 统一错误捕获系统（Layer 1-3）
use Weline\Server\Log\Error\ErrorBootstrap;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Log\LogLevel;
use Weline\Server\Service\InternalRequestLabel;
use Weline\Server\Service\WorkerProcessLabel;

$processTag = WorkerProcessLabel::buildLogTag(false, $isMaintenanceWorker, $workerId, $port, $instanceName);
if (\function_exists('cli_set_process_title')) {
    @\cli_set_process_title(
        WorkerProcessLabel::buildProcessTitle(
            false,
            $isMaintenanceWorker,
            $workerId,
            $port,
            $instanceName,
            $orchestratorLaunchId
        )
    );
}

// 必须早于 ErrorBootstrap 的 shutdown，内存致命时先放开备用内存并写出 503。
\Weline\Server\Service\WorkerMemoryExhaustionResponder::arm();

ErrorBootstrap::init($processTag, [
    'worker_id' => $workerId,
    'port' => $port,
    'instance' => $instanceName,
    'process_name' => $processName,
    'is_maintenance' => $isMaintenanceWorker,
]);

// ========== 进程日志文件（持久化，跨重启保留） ==========
// Worker 自身负责将错误和关键日志写入 var/process/{processName}.log
// 确保即使 Windows 隐藏窗口或 Linux 重定向丢失，日志也不会丢
$processLogFile = '';
if ($processName) {
    $processLogFile = \Weline\Server\Service\WlsLogService::prepareProcessLogFile($processName, $instanceName, $processTag);
    // 将 PHP error_log() 重定向到进程日志文件（追加模式）
}

// 预先读取 env.php 中的 deploy 配置（备用方案，用于在 App::init() 之前检测 DEV 模式）
$envConfig = null;
$envFile = BP . 'app' . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'env.php';
if (\is_file($envFile)) {
    $envConfig = @include $envFile;
}
$envConfig = \is_array($envConfig) ? $envConfig : [];
$sharedStateRuntime = \Weline\Server\Service\SharedStateRuntimeOptions::fromCliArgs($argv, $instanceName, $envConfig);
$envOverrides = $sharedStateRuntime->toEnvOverrides();
$envConfig = \array_replace_recursive($envConfig, $envOverrides);
\Weline\Framework\App\Env::getInstance()->applyRuntimeConfig($envOverrides);
$sessionRuntime = $sharedStateRuntime->getSession();
$memoryRuntime = $sharedStateRuntime->getMemory();
$envLoopDriver = (string) (($envConfig['wls']['loop']['driver'] ?? 'auto'));
$wlsLoopDriver = $wlsLoopDriver !== '' ? $wlsLoopDriver : $envLoopDriver;
$wlsLoopDriver = \Weline\Server\EventLoop\EventLoopFactory::normalizeDriver($wlsLoopDriver);
$wlsEnv = \is_array($envConfig['wls'] ?? null) ? $envConfig['wls'] : [];
$hotPathLogsEnabled = (bool)($wlsEnv['debug']['hot_path_logs'] ?? false)
    || \Weline\Server\Log\LogConfig::isVerboseWlsLog();
if (!\defined('WLS_WORKER_HOT_PATH_LOGS_ENABLED')) {
    \define('WLS_WORKER_HOT_PATH_LOGS_ENABLED', $hotPathLogsEnabled);
}

// Origin Token 回源校验配置（可选安全增强）
$originToken = '';
$originTokenValidationEnabled = false;
$originTokenHeader = 'X-Weline-Origin-Token';
$originTokenAllowLocal = true;
if ($envConfig !== []) {
    $originToken = (string)($wlsEnv['origin_token'] ?? '');
    $originValidationConfig = $wlsEnv['origin_token_validation'] ?? [];
    if (\is_array($originValidationConfig)) {
        $originTokenValidationEnabled = (bool)($originValidationConfig['enabled'] ?? false);
        $originTokenHeader = (string)($originValidationConfig['header'] ?? $originTokenHeader);
        $originTokenAllowLocal = (bool)($originValidationConfig['allow_local'] ?? true);
    }
}
$mainLoopUnblockedLogEvery = \Weline\Server\Service\MainLoopUnblockedLogConfig::resolve($wlsEnv, ['worker']);
$mainLoopUnblockedLogIntervalSec = \Weline\Server\Service\MainLoopUnblockedLogConfig::resolveInterval($wlsEnv, ['worker']);
$lastMainLoopUnblockedLogAt = 0.0;

// ========== 日志系统：直接使用 WlsLogger ==========
// 检测模式（只检测一次）
$isDev = false;
if (\defined('DEV') && DEV) {
    $isDev = true;
} elseif ($envConfig !== null
    && (($envConfig['system']['deploy'] ?? $envConfig['deploy'] ?? '') === 'dev')
) {
    $isDev = true;
}
// stdout：默认显示子进程启动/操作日志；只有显式配置关闭时才静默
WlsLogger::getInstance()
    ->setStdoutEnabled(\Weline\Server\Log\LogConfig::isStdoutEnabled($isFrontend, \Weline\Server\Log\LogConfig::isDevMode()))
    ->setProcessTag($processTag);
// ========== 日志系统结束 ==========

// 子进程只发布脱敏的 generation lease；Master/IPC 仍是槽位、READY 与监听能力权威。

// 初始化路由提示服务（用于 TCP 透传模式下的智能路由）
$kernel = null;
$ipcClient = null;
$ipcReceivedShutdown = false;
$ipcDraining = false;
$drainStartTime = 0.0;
$maxDrainTime = 10;
$waitingForAck = false;
$readySentTime = 0.0;
$ackRetryCount = 0;
$maxAckRetries = 0;
$ackTimeout = 10.0;
$ipcSelfTag = null;
$shouldExit = false;
$ipcReconnectDueTime = null;
$ipcReconnectAttempts = 0;
$ipcReconnectMaxAttempts = $isGatewayJoinBackend ? 3 : 30;
$orphanGuard = new \Weline\Server\IPC\ChildControl\MasterOrphanGuard();
$ipcRole = $isMaintenanceWorker
    ? \Weline\Server\IPC\ControlMessage::ROLE_MAINTENANCE
    : ($isGatewayJoinBackend
        ? \Weline\Server\IPC\ControlMessage::ROLE_GATEWAY_BACKEND
        : \Weline\Server\IPC\ControlMessage::ROLE_WORKER);
$supervisorEnabledRaw = \getenv('WLS_SUPERVISOR_ENABLED');
$supervisorEnabled = $supervisorEnabledRaw !== false
    && $supervisorEnabledRaw !== ''
    && \in_array(\strtolower((string) $supervisorEnabledRaw), ['1', 'true', 'yes', 'on'], true);
$earlyIpcHandler = null;

if ($controlPort > 0 || $supervisorEnabled) {
    $ipcSelfTag = ($isMaintenanceWorker
        ? 'Maintenance'
        : ($isGatewayJoinBackend ? 'GatewayBackend' : 'Worker')) . "#{$workerId}";
    $identity = new \Weline\Server\IPC\ChildControl\ChildProcessIdentity(
        $ipcRole,
        \getmypid(),
        $port,
        $workerId,
        $orchestratorEpoch,
        $orchestratorLaunchId
    );
    $earlyIpcHandler = new \Weline\Server\IPC\ChildControl\Handler\DelegatingControlHandler();
    $kernel = new \Weline\Server\IPC\ChildControl\SubprocessControlKernel(
        $identity,
        $earlyIpcHandler,
        $ipcSelfTag,
        (\defined('DEV') && DEV) || (\defined('WLS_DEV_MODE') && WLS_DEV_MODE),
        $instanceName
    );
    $ipcClient = $kernel->getClient();
    if ($kernel->connectAndRegister($controlPort, false)) {
        $ipcClient = $kernel->getClient();
        WlsLogger::info_("[IPC] Registered with Master before worker bootstrap; READY deferred until socket/runtime is ready");
    } else {
        WlsLogger::warning_("[IPC] Early register failed (control port: {$controlPort}); will retry after worker bootstrap");
    }
}

\Weline\Server\Service\RouteHintService::init($port, $wlsRuntimeTopology === 'dispatcher', 3600);

// 初始化框架运行时
$runtime = null;
$runtimeError = null;
$fpcFastPath = null;

try {
    WlsLogger::info_("Worker 启动，监听 tcp://{$host}:{$port}");
    // 深橙色输出 WLS 配置提示
    if (\defined('STDOUT') && \is_resource(STDOUT)) {
        $tips = [
            "\033[38;5;208m⚠ WLS 仅监听 loopback 明文 HTTP/1.1，不能直接暴露公网\033[0m",
            "\033[38;5;208m公网 TLS 与 HTTP 协商只由项目托管 Nginx 提供\033[0m",
            "\033[38;5;208mNginx 回源示例：proxy_pass http://127.0.0.1:9090;\033[0m",
        ];
        foreach ($tips as $tip) {
            \fwrite(STDOUT, $tip . "\n");
        }
    }
    // 编译产物自愈：Worker 启动是 GenerationRepairService 契约允许的控制面调用点
    // （Web 请求永不编译）。不阻塞启动——后台派生 `php bin/w framework:compile --ensure`
    // 子进程修复后立刻继续预检：产物原子发布（旧/新二选一，无半成品），
    // 并发 Worker 的子进程经编译目录锁串行发布、后到者覆盖，允许冗余编译。
    // Worker 的 WLS_* 环境变量（WLS_PROCESS_ROLE/WLS_INSTANCE 等）会让
    // Runtime::detectMode() 把子进程误判为 WLS 模式、CLI 引导静默退出，
    // 派生前必须按前缀剥离。编译链需要完整 CLI 引导环境（Common 助手、
    // PROD、模块配置），Worker 进程 bootstrap 前不具备，故走子进程而非进程内调用。
    // 修复不阻塞也不致命：容器预检仍是最终闸门——产物缺失时本 Worker 预检失败，
    // 但自愈子进程已脱壳运行，下一轮 Worker 复验即过。
    try {
        $generationRoot = BP . 'generated';
        $generationDirectory = $generationRoot . \DIRECTORY_SEPARATOR . 'framework';
        $generationModulesRoot = BP . 'app' . \DIRECTORY_SEPARATOR . 'code' . \DIRECTORY_SEPARATOR . 'Weline';
        $generationIsValid = static function () use ($generationModulesRoot, $generationDirectory, $generationRoot): bool {
            return (new \Weline\Framework\Compilation\FrameworkCompileManifest())->isPublishedGenerationValid(
                $generationModulesRoot,
                $generationDirectory,
                $generationRoot . \DIRECTORY_SEPARATOR . 'hooks.php',
            );
        };
        if (!$generationIsValid()) {
            $ensureEnvStrip = '';
            foreach ((array)\getenv() as $ensureEnvName => $ensureEnvValue) {
                if (\is_string($ensureEnvName)
                    && \str_starts_with($ensureEnvName, 'WLS_')
                    && \preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $ensureEnvName) === 1
                ) {
                    $ensureEnvStrip .= ' -u ' . $ensureEnvName;
                }
            }
            // var/ 是可搬迁根（env.php directories.var）：Worker 引导期尚未跑
            // DirectoryList::defineBootstrapConstants，按 env 文件解析，禁止拼 BP 字面量。
            $ensureVarRoot = \defined('VAR_DIR')
                ? (string)\constant('VAR_DIR')
                : \Weline\Framework\App\DirectoryList::bootstrapFromEnvFile(BP)->getVar();
            $ensureAudit = $ensureVarRoot . 'log' . \DIRECTORY_SEPARATOR
                . 'wls' . \DIRECTORY_SEPARATOR . 'generation-ensure.log';
            @\file_put_contents(
                $ensureAudit,
                \date(\DATE_ATOM) . ' pid=' . (\getmypid() ?: 0) . ' spawn=ensure'
                . ' php=' . \PHP_BINARY . "\n",
                \FILE_APPEND,
            );
            // 后台脱壳：`&` 让 exec 立即返回，子进程 reparent 后独立跑完编译；
            // 结果由子进程自身追加到审计文件。
            \exec(
                '( env' . $ensureEnvStrip
                . ' ' . \PHP_BINARY
                . ' ' . \escapeshellarg(BP . 'bin' . \DIRECTORY_SEPARATOR . 'w')
                . ' framework:compile --ensure'
                . ' ; echo ensure_exit=$? ) >> ' . \escapeshellarg($ensureAudit) . ' 2>&1 &'
            );
            WlsLogger::info_('[WorkerBoot] framework generation stale; ensure subprocess spawned');
        }
    } catch (\Throwable $generationEnsureError) {
        WlsLogger::warning_(
            '[WorkerBoot] framework generation ensure skipped: '
            . $generationEnsureError::class . ' ' . $generationEnsureError->getMessage()
        );
        WlsLogger::flush_(true);
    }

    $runtime = new \Weline\Server\Runtime\WlsRuntime();
    $runtime->bootstrap();
    $fpcFastPath = new \Weline\Server\Service\WorkerFullPageCacheFastPath(
        \Weline\Framework\Manager\ObjectManager::getInstance(
            \Weline\Framework\Router\FullPageCacheCoordinator::class
        ),
        $runtime,
    );
    WlsLogger::info_("框架运行时初始化成功");

    // OPcache argv 漂移守卫：Master 用启动时捕获的 argv 派生 Worker。若 LongRunningPhpRuntime
    // 已改而 Master 未完整重启，Worker 会静默继承旧段大小（2026-10-30：88MB 段撑满、
    // 71% 脚本 miss、单请求 6–12 CPU 秒）。启动时把实际值写进日志，漂移即告警。
    $wlsOpcacheRuntime = \Weline\Server\Service\LongRunningPhpRuntime::effectiveOpcacheRuntime();
    if ($wlsOpcacheRuntime['drift']) {
        WlsLogger::warning_(
            '[opcache] worker runtime drift — full master restart required: '
            . \Weline\Server\Service\LongRunningPhpRuntime::opcacheRuntimeSummary()
        );
    } else {
        WlsLogger::info_(
            '[opcache] worker runtime '
            . \Weline\Server\Service\LongRunningPhpRuntime::opcacheRuntimeSummary()
        );
    }

    // 启动期预热主库连接：把首请求冷建连成本前移，连接建立后立刻归还空闲队列。
    if (\class_exists(\Weline\Framework\Database\Connection\Pool\ConnectionPool::class)) {
        try {
            $prewarmed = \Weline\Framework\Database\Connection\Pool\ConnectionPool::prewarmDefaultPool();
            WlsLogger::info_('[ConnectionPool] startup prewarm ' . ($prewarmed ? 'ready' : 'skipped') . ' worker=' . $workerId);
        } catch (\Throwable $e) {
            WlsLogger::error_('[ConnectionPool] startup prewarm failed: ' . $e->getMessage());
        }
    }

    // 共享服务检查延迟到后台进行，不阻塞 IPC 连接
    // IPC 连接应该尽快建立，让 Master 能立即感知到 Worker
    // SharedState 的 session/memory 信息在首次请求时通过 ConnectionPool 自动获取
    // 不再在这里同步等待 SharedStateServiceManager::ensureRuntime()

    // Use only the Master/runtime-provided shared service addresses.
    $sessionHost = \trim((string) ($sessionRuntime['host'] ?? '127.0.0.1'));
    if ($sessionHost === '') {
        $sessionHost = '127.0.0.1';
    }
    $sessionPort = (int) ($sessionRuntime['port'] ?? 0);
    if ($sessionPort <= 0) {
        $sessionPort = 19970 + \Weline\Server\Service\MasterProcess::getProjectPortOffset();
    }
    $defaultSessionTokenFileName = \Weline\Server\Service\SharedStateRuntimeScope::defaultTokenFileNameForRole('session_server', $sessionPort);
    $sessionTokenFileName = \trim((string) ($sessionRuntime['token_file_name'] ?? $defaultSessionTokenFileName));
    if ($sessionTokenFileName === '') {
        $sessionTokenFileName = $defaultSessionTokenFileName;
    }

    $memoryHost = \trim((string) ($memoryRuntime['host'] ?? '127.0.0.1'));
    if ($memoryHost === '') {
        $memoryHost = '127.0.0.1';
    }
    $memoryPort = (int) ($memoryRuntime['port'] ?? 0);
    if ($memoryPort <= 0) {
        $memoryPort = 19971 + \Weline\Server\Service\MasterProcess::getProjectPortOffset();
    }
    $defaultMemoryTokenFileName = \Weline\Server\Service\SharedStateRuntimeScope::defaultTokenFileNameForRole('memory_server', $memoryPort);
    $memoryTokenFileName = \trim((string) ($memoryRuntime['token_file_name'] ?? $defaultMemoryTokenFileName));
    if ($memoryTokenFileName === '') {
        $memoryTokenFileName = $defaultMemoryTokenFileName;
    }

    WlsLogger::info_("[Session] Session service address configured {$sessionHost}:{$sessionPort}");
    WlsLogger::info_("[Memory] Memory service address configured {$memoryHost}:{$memoryPort}");
    // 启动期禁止同步预热连接，避免阻塞 IPC READY；消费者令牌由 Master 管理。
    try {
        \Weline\Server\Service\SharedRuntimeConnectionWarmup::primeWorkerPools($workerId, $instanceName, [
            'session' => [
                'host' => $sessionHost,
                'port' => $sessionPort,
                'token_file_name' => $sessionTokenFileName,
            ],
            'memory' => [
                'host' => $memoryHost,
                'port' => $memoryPort,
                'token_file_name' => $memoryTokenFileName,
            ],
        ]);
        WlsLogger::info_('[ConnectionPool] Session/Memory pools primed without blocking; async prewarm runs after IPC loop starts');
    } catch (\Throwable $e) {
        WlsLogger::warning_('[ConnectionPool] 预热失败，将在首次请求时自动重试: ' . $e->getMessage());
    }
} catch (\Throwable $e) {
    $runtimeError = $e->getMessage();
    WlsLogger::error_("框架运行时初始化失败: " . $e->getMessage());
    w_log_error('[WLS Worker] Bootstrap error: ' . $e->getMessage());
}

// Bootstrap 失败时仍补齐地址，避免后续代码访问未定义变量（维护 Worker 不做 Session/Memory 预检）
if (!isset($sessionHost, $sessionPort, $memoryHost, $memoryPort)) {
    $sessionHost = (string) ($sessionRuntime['host'] ?? '127.0.0.1');
    $sessionPort = (int) ($sessionRuntime['port'] ?? 0);
    if ($sessionPort <= 0) {
        $sessionPort = 19970 + \Weline\Server\Service\MasterProcess::getProjectPortOffset();
    }
    $memoryHost = (string) ($memoryRuntime['host'] ?? '127.0.0.1');
    $memoryPort = (int) ($memoryRuntime['port'] ?? 0);
    if ($memoryPort <= 0) {
        $memoryPort = 19971 + \Weline\Server\Service\MasterProcess::getProjectPortOffset();
    }
}

// ========== Fiber 调度器初始化 ==========
$fiberScheduler = new \Weline\Server\Scheduler\FiberScheduler();
$eventLoopMeta = \Weline\Server\EventLoop\EventLoopFactory::create($wlsLoopDriver);
$eventLoop = $eventLoopMeta['loop'];
$coroutineRuntime = new \Weline\Server\Runtime\CoroutineRuntime($eventLoop, $fiberScheduler);
\Weline\Server\Observer\SchedulerWaitObserver::setScheduler($fiberScheduler);
\Weline\Framework\Runtime\SchedulerSystem::enableScheduler();
\Weline\Framework\Runtime\SchedulerSystem::enableIoWait();
$longLivedProtocolResolver = new \Weline\Server\Service\Protocol\LongLived\ProtocolResolver();
WlsLogger::info_("Fiber 调度器已初始化");
WlsLogger::info_("Fiber I/O await 已启用（CoroutineRuntime 驱动）");
WlsLogger::info_(
    "EventLoop 已初始化 requested={$eventLoopMeta['requested']} resolved={$eventLoopMeta['resolved']} backend={$coroutineRuntime->getLoopBackend()}"
);
$asyncBizAdapters = new \Weline\Server\Runtime\Async\AsyncBizAdapters();

// 活跃 Fiber 列表：connId => Fiber
$activeFibers = [];
$fiberTickBudgetMs = (float)(\Weline\Framework\App\Env::get('wls.worker.fiber_tick_budget_ms', 8) ?: 8);
\Weline\Framework\Runtime\WlsConcurrency::setOtherSuspendedFiberCountProvider(
    static function () use (&$activeFibers): int {
        return \Weline\Server\Runtime\WorkerFiberContextTracker::observableCount($activeFibers);
    }
);
// Fiber 关联的连接 ID（用于 Fiber 完成后的响应发送）
$fiberResults = [];

// ========== WLS 内存缓存配置（智能模式） ==========
$wlsCacheConfig = [];
if ($envConfig !== null && isset(($envConfig['wls'] ?? [])['cache'])) {
    $wlsCacheConfig = $envConfig['wls']['cache'];
}

// 内存检测函数（与 worker_ssl.php 共用逻辑）
if (!\function_exists('getSystemFreeMemory')) {
    function getSystemFreeMemory(): int
    {
        return \Weline\Server\Service\Runtime\SystemMemoryProbe::freeBytes();
    }
}

if (!\function_exists('getSystemTotalMemory')) {
    function getSystemTotalMemory(): int
    {
        return \Weline\Server\Service\Runtime\SystemMemoryProbe::totalBytes();
    }
}

if (!\function_exists('calculateCacheSize')) {
    function calculateCacheSize(string|int $configValue, int $defaultPercent, int $defaultMin, int $defaultMax): int
    {
        if (\is_int($configValue)) return $configValue;
        $configValue = \strtolower(\trim($configValue));
        if ($configValue === 'auto' || $configValue === '') {
            $totalMem = getSystemTotalMemory();
            $calculated = (int)($totalMem * $defaultPercent / 100);
            return \max($defaultMin, \min($defaultMax, $calculated));
        }
        if (\preg_match('/^(\d+(?:\.\d+)?)\s*(k|kb|m|mb|g|gb)?$/i', $configValue, $matches)) {
            $value = (float)$matches[1];
            $unit = \strtolower($matches[2] ?? '');
            return match($unit) {
                'k', 'kb' => (int)($value * 1024),
                'm', 'mb' => (int)($value * 1024 * 1024),
                'g', 'gb' => (int)($value * 1024 * 1024 * 1024),
                default => (int)$value,
            };
        }
        return $defaultMin;
    }
}

$staticFileCacheMaxTotalConfig = $wlsCacheConfig['static_file_max_total'] ?? 'auto';
$WLS_STATIC_CACHE_MAX_TOTAL = calculateCacheSize($staticFileCacheMaxTotalConfig, 2, 32 * 1024 * 1024, 256 * 1024 * 1024);
// 单文件最大缓存大小
$staticFileCacheMaxSizeConfig = $wlsCacheConfig['static_file_max_size'] ?? '2M';
$WLS_STATIC_CACHE_MAX_SIZE = calculateCacheSize($staticFileCacheMaxSizeConfig, 0, 512 * 1024, 10 * 1024 * 1024);
$WLS_CACHE_EVICTION_THRESHOLD = (int)($wlsCacheConfig['eviction_threshold'] ?? 5 * 1024 * 1024);

// 内存检查
$freeMemory = getSystemFreeMemory();
$requiredMemory = $WLS_STATIC_CACHE_MAX_TOTAL + 50 * 1024 * 1024;
if ($freeMemory > 0 && $freeMemory < $requiredMemory) {
    $freeMB = \round($freeMemory / 1024 / 1024, 1);
    $requiredMB = \round($requiredMemory / 1024 / 1024, 1);
    WlsLogger::warning_("内存不足警告：可用 {$freeMB}MB，需要 {$requiredMB}MB");
    if ($freeMemory < $requiredMemory * 0.5) {
        WlsLogger::error_("内存严重不足，无法启动");
        exit(1);
    }
    $WLS_STATIC_CACHE_MAX_TOTAL = (int)($freeMemory * 0.6);
    WlsLogger::warning_("自动缩减缓存至 " . \round($WLS_STATIC_CACHE_MAX_TOTAL / 1024 / 1024, 1) . "MB");
}

WlsLogger::info_("内存缓存：上限 " . \round($WLS_STATIC_CACHE_MAX_TOTAL / 1024 / 1024, 1) . "MB，单文件 " . \round($WLS_STATIC_CACHE_MAX_SIZE / 1024, 1) . "KB");
// ========== 内存缓存配置结束 ==========

// uopz：将请求内的 exit()/die() 转为异常，避免整 Worker 进程退出（需安装 uopz 扩展）
$WLS_UOPZ_EXIT_GUARD = false;
if (\extension_loaded('uopz') && \function_exists('uopz_allow_exit')) {
    try {
        // 通过 call_user_func 调用，避免静态分析误报未安装 uopz 扩展。
        \call_user_func('uopz_allow_exit', false);
        $WLS_UOPZ_EXIT_GUARD = true;
        WlsLogger::info_('uopz 已启用：业务代码中裸 exit()/die() 不再结束 Worker 进程（请优先使用 System::exit）');
    } catch (\Throwable) {
    }
}

// 注册补充 shutdown handler（检测 die()/exit() 非正常退出）
// 注：致命错误由 ErrorBootstrap 统一处理，此处仅处理非致命退出
\register_shutdown_function(function() use ($workerId, $port, $instanceName) {
    $error = \error_get_last();
    $fatalErrorTypes = [\E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR, \E_RECOVERABLE_ERROR, \E_USER_ERROR];
    
    // 致命错误由 ErrorBootstrap 处理，不在此重复
    if ($error !== null && \in_array($error['type'], $fatalErrorTypes, true)) {
        return;
    }
    
    // 无致命错误但进程即将退出：多为业务代码 die()/exit() 或信号终止
    $exitMsg = "Worker 非致命退出，可能为 die()/exit() 或信号终止";
    WlsLogger::warning_($exitMsg);
    \Weline\Server\Service\AttackLogService::flushForShutdown();
    WlsLogger::flush_(true);
});

// ========== 验证 RuntimeSelection 下发的 SO_REUSEPORT 原语 ==========
$isWindows = \PHP_OS_FAMILY === 'Windows';
$supportsReusePort = $useReusePort && (
    \defined('SO_REUSEPORT')
    && \extension_loaded('sockets')
    && \function_exists('socket_create')
    && \function_exists('socket_set_option')
);

// Master 只有在最终 RuntimeSelection=direct/reuseport 且真实 probe 通过后才会
// 下发 --wls-listener-mode=reuseport。Worker 不再二次猜测内核能力；以实际 set/bind/listen
// 与 READY 作为最终门禁。
if ($useReusePort && !$supportsReusePort) {
    WlsLogger::error_("RuntimeSelection 要求 SO_REUSEPORT，但当前 Worker 缺少 sockets/SO_REUSEPORT 原语");
    exit(1);
}

// ========== Socket 创建 ==========
$socket = null;
$reusePortBound = false;
$sharedListenerBound = false;
$sharedListenerSocket = null;
$windowsListenerSocket = null;
$windowsListenerProof = [];
$windowsListenerAdopted = false;

// Windows supplemental gateway backend consumes the exact target-PID
// duplicate. The Master retains its source until this child proves adoption.
if ($windowsListenerHandoffPresent) {
    try {
        $importedListener = \Weline\Server\Service\Runtime\WindowsListenerHandoff::awaitChildSocket(
            $windowsListenerHandoffPath,
            [
                'handoff_id' => $windowsListenerHandoffId,
                'intent_digest' => $windowsListenerIntentDigest,
                'lease_id' => $gatewayHostLeaseId,
                'lease_instance' => $windowsListenerLeaseInstance,
                'wls_instance' => $windowsListenerWlsInstance,
                'bind_host' => $normalizedListenerHost,
                'port' => $port,
                'master_launch_id' => $windowsListenerMasterLaunchId,
                'launch_id' => $orchestratorLaunchId,
                'slot_id' => $orchestratorSlotId,
                'generation' => $orchestratorGeneration,
            ],
        );
        $windowsListenerSocket = $importedListener['socket'];
        $windowsListenerProof = $importedListener['proof'];
        $socket = @\socket_export_stream($windowsListenerSocket);
        if (!\is_resource($socket)) {
            @\socket_close($windowsListenerSocket);
            $windowsListenerSocket = null;
            throw new \RuntimeException(
                'Windows adopted gateway join listener could not be exported as a stream.',
            );
        }
        $windowsListenerAdopted = true;
        WlsLogger::info_("Using target-bound Windows gateway join listener on {$host}:{$port}");
    } catch (\Throwable $throwable) {
        WlsLogger::error_('Windows gateway join listener adoption failed: '
            . $throwable->getMessage());
        exit(1);
    }

// POSIX direct 使用 Master 预绑定的单个共享 accept queue，不使用 Dispatcher 或字节透传。
} elseif ($listenFd > 0) {
    $socket = @\fopen('php://fd/' . $listenFd, 'r+');
    if (!\is_resource($socket)) {
        WlsLogger::error_("Unable to open inherited direct listener FD {$listenFd}");
        exit(1);
    }
    $expectedSharedEndpoint = \str_contains($host, ':')
        ? '[' . \trim($host, '[]') . ']:' . $port
        : $host . ':' . $port;
    $actualSharedEndpoint = (string)@\stream_socket_get_name($socket, false);
    if ($actualSharedEndpoint !== $expectedSharedEndpoint) {
        @\fclose($socket);
        $socket = null;
        WlsLogger::error_(
            "Inherited direct listener FD {$listenFd} endpoint mismatch: expected "
            . "{$expectedSharedEndpoint}, received {$actualSharedEndpoint}"
        );
        exit(1);
    }
    // php://fd produces a plain tcp_socket wrapper. stream_socket_accept
    // clients cannot enable TLS on macOS ("This stream does not support
    // SSL/crypto"). Keep the stream for readiness; accept via sockets and
    // export each client so PHP builds a crypto-capable wrapper (same as
    // worker_ssl defer-ssl inherited direct listener).
    if (\function_exists('socket_import_stream')
        && \function_exists('socket_accept')
        && \function_exists('socket_export_stream')
    ) {
        $sharedListenerSocket = @\socket_import_stream($socket);
        if (!$sharedListenerSocket instanceof \Socket) {
            $sharedListenerSocket = null;
            WlsLogger::warning_(
                'Inherited direct listener could not be imported as a native socket; '
                . 'TLS ClientHello bounce on :' . $port . ' will not be available'
            );
        }
    }
    $sharedListenerBound = true;
    WlsLogger::info_("Using inherited direct shared listener FD {$listenFd} on {$host}:{$port}");

// 方案1：使用 socket 扩展创建支持 SO_REUSEPORT 的 socket（Linux direct）
} elseif ($useReusePort && $supportsReusePort && \function_exists('socket_create')) {
    WlsLogger::info_("使用 socket 扩展创建 SO_REUSEPORT socket...");
    
    $rawSocket = false;
    $maxBindRetries = \Weline\Server\Socket\ListenSocketOptions::BIND_RETRY_ATTEMPTS;
    $bindRetryDelay = \Weline\Server\Socket\ListenSocketOptions::BIND_RETRY_DELAY_MICROSECONDS;
    $lastErrno = 0;
    $lastErrstr = '';

    for ($attempt = 1; $attempt <= $maxBindRetries; $attempt++) {
        $rawSocket = @\socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if (!$rawSocket) {
            $lastErrno = \socket_last_error();
            $lastErrstr = \socket_strerror($lastErrno);
            WlsLogger::error_("socket_create 失败: {$lastErrstr}");
            break;
        }
        if (!\Weline\Server\Socket\ListenSocketOptions::applyRawListenSocketReuseOption($rawSocket)['success']) {
            WlsLogger::warning_("设置 SO_REUSEADDR 失败");
        }
        if (!@\socket_set_option($rawSocket, SOL_SOCKET, SO_REUSEPORT, 1)) {
            WlsLogger::error_("设置 SO_REUSEPORT 失败: " . \socket_strerror(\socket_last_error($rawSocket)));
            @\socket_close($rawSocket);
            $rawSocket = false;
            break;
        }
        if (@\socket_bind($rawSocket, $host, $port)) {
            break;
        }
        $lastErrno = \socket_last_error($rawSocket);
        $lastErrstr = \socket_strerror($lastErrno);
        @\socket_close($rawSocket);
        $rawSocket = false;
        if (!\Weline\Server\Socket\ListenSocketOptions::isAddressInUseError(
            $lastErrno,
            $lastErrstr,
        )) {
            WlsLogger::error_("socket_bind 失败: {$lastErrstr} (errno: {$lastErrno})");
            break;
        }
        WlsLogger::warning_("端口 {$port} 瞬时占用 (errno: {$lastErrno})，50 毫秒后重试 ({$attempt}/{$maxBindRetries})");
        if ($attempt < $maxBindRetries) {
            \Weline\Framework\Runtime\SchedulerSystem::usleep($bindRetryDelay);
        }
    }

    if (!$rawSocket) {
        WlsLogger::error_("Socket 创建失败: " . ($lastErrstr ?: \socket_strerror($lastErrno)));
        exit(1);
    }
    
    // 开始监听
    if (!@\socket_listen($rawSocket, 102400)) {
        WlsLogger::error_("socket_listen 失败: " . \socket_strerror(\socket_last_error($rawSocket)));
        @\socket_close($rawSocket);
        exit(1);
    }
    
    // 将 socket 资源转换为 stream
    $socket = \socket_export_stream($rawSocket);
    if (!$socket) {
        WlsLogger::error_("socket_export_stream 失败");
        @\socket_close($rawSocket);
        exit(1);
    }
    $reusePortBound = true;
    
    WlsLogger::info_("SO_REUSEPORT socket 创建成功，Worker #{$workerId} 监听 {$host}:{$port}");
    
} else {
    // 方案2：标准 stream_socket_server 方式
    $socketOptions = \Weline\Server\Socket\ListenSocketOptions::streamContextOptions([
        'backlog' => 102400,
    ]);
    
    // Linux 下尝试启用 SO_REUSEPORT（通过 stream context）
    if ($supportsReusePort && !$useReusePort) {
        $socketOptions['so_reuseport'] = true;
        WlsLogger::info_("尝试通过 stream_context 启用 SO_REUSEPORT");
    }
    
    $context = \stream_context_create([
        'socket' => $socketOptions
    ]);

    $maxStreamRetries = \Weline\Server\Socket\ListenSocketOptions::BIND_RETRY_ATTEMPTS;
    $streamRetryDelay = \Weline\Server\Socket\ListenSocketOptions::BIND_RETRY_DELAY_MICROSECONDS;
    $socket = null;
    $streamErrno = 0;
    $streamErrstr = '';

    for ($attempt = 1; $attempt <= $maxStreamRetries; $attempt++) {
        $socket = @\stream_socket_server(
            "tcp://{$host}:{$port}",
            $streamErrno,
            $streamErrstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );
        if ($socket) {
            break;
        }
        if (!\Weline\Server\Socket\ListenSocketOptions::isAddressInUseError(
            $streamErrno,
            $streamErrstr,
        )) {
            break;
        }
        WlsLogger::warning_("端口 {$port} 瞬时占用 (errno: {$streamErrno})，50 毫秒后重试 ({$attempt}/{$maxStreamRetries})");
        if ($attempt < $maxStreamRetries) {
            \Weline\Framework\Runtime\SchedulerSystem::usleep($streamRetryDelay);
        }
    }

    if (!$socket) {
        WlsLogger::error_("Socket 创建失败: {$streamErrstr} (errno: {$streamErrno})");
        w_log_error("[WLS Worker] Failed to create socket: {$streamErrstr}");
        exit(1);
    }
}

WlsLogger::info_("Socket 创建成功，开始监听连接");

\stream_set_blocking($socket, false);
\Weline\Server\Service\Runtime\WorkerReadinessState::markListenerBound(
    $reusePortBound,
    (string)($eventLoopMeta['resolved'] ?? $wlsLoopDriver),
    'none',
    $sharedListenerBound
        ? 'shared_fd'
        : ($reusePortBound ? 'reuseport' : ($wlsListenerMode === 'worker_ports' ? 'worker_ports' : 'single')),
    $sharedListenerBound ? $listenFd : 0,
);
if ($windowsListenerAdopted) {
    \Weline\Server\Service\Runtime\WorkerReadinessState::setWindowsListenerHandoffProof(
        $windowsListenerProof,
    );
}

// ========== 上报 READY 前跳过 Session/Memory 验证（按需连接） ==========
// Session/Memory 是共享服务，连接在首次使用时自动建立，无需在启动时预验证
// 这样可以大幅缩短 Worker 启动时间，避免启动阶段阻塞
$sessionReadyVerified = false;
$memoryReadyVerified = false;

if ($isMaintenanceWorker) {
    WlsLogger::info_('[Session/Memory] 维护 Worker 跳过连接验证（按需连接）');
} else {
    // 业务 Worker 也跳过验证，Session/Memory 连接在 ConnectionPool 首次使用时自动建立
    WlsLogger::info_('[Session/Memory] 业务 Worker 跳过连接验证（连接在首次使用时自动建立）');
}

// ========== IPC 控制通道：连接 Master 并注册 + 上报就绪 ==========
$kernel = $kernel ?? null;
$ipcClient = $ipcClient ?? null;
\Weline\Server\Security\GlobalRateLimiter::setBanDeltaPublisher(
    static function (string $deltaInstance, string $ip, int $expiresAt) use (&$ipcClient): void {
        if ($ipcClient !== null && $ipcClient->isConnected()) {
            $ipcClient->send(\Weline\Server\IPC\ControlMessage::policyStateDelta($deltaInstance, $ip, $expiresAt), false);
        }
    }
);
$ipcReceivedShutdown = false;
$ipcDraining = false; // 是否正在排水
/** @var float Monotonic deadline while waiting for Master TYPE_DRAIN after planned recycle intent. */
$plannedRecycleAwaitMasterUntil = 0.0;
/** @var array<string,float> 内存回收窗口（wls.memory_guard.*，含默认值；主循环前填充） */
$memoryRecyclePolicy = [];
/** @var string 最近一次回收意向的 reason（闭包据此判定是否走内存压力闸） */
$memoryRecycleIntentReason = '';
/** @var float 忙态首次被闸挡下的 monotonic 秒（0=未挡） */
$pendingMemoryDrainSince = 0.0;
/** @var bool Master 已发来内存压力回收的 DRAIN，等空闲再起排水时钟 */
$memoryDrainDrainRequested = false;
/** @var float 收到内存压力 DRAIN 的 monotonic 秒 */
$memoryDrainDrainReceivedAt = 0.0;
/** @var int 本次内存压力 DRAIN 的硬期限（秒） */
$memoryDrainDrainTimeoutSec = 120;
/**
 * D-FW-27b 阶段二缺陷③修复：DRAIN 生命周期类落存（'memory'|'other'）。
 * intent reason 被首个 DRAIN 消费清空后，后续 DRAIN 按落存类判定，
 * 不再依赖一次性字符串——restart 升级 DRAIN 不再坍缩在途等待优雅窗。
 */
$memoryDrainLifecycleClass = '';
/** @var float 闸内冻结跳过的最近一次 debug 记录（monotonic 秒；限速免噪音） */
$memoryGateFrozenLoggedAt = 0.0;
$drainStartTime = 0.0;   // 排水开始的 monotonic 秒
$maxDrainTime = 10;     // 排水硬期限（秒）；soft 由 ControlMessage 派生
$orphanGuard = new \Weline\Server\IPC\ChildControl\MasterOrphanGuard();

// 如果启用了维护模式
if ($isMaintenanceWorker) {
    try {
        \Weline\Framework\App\Env::getInstance()->setRuntimeMaintenanceMode(true);
        WlsLogger::info_("维护 Worker 模式已启用");
    } catch (\Throwable $e) {
        WlsLogger::warning_("设置维护模式失败: " . $e->getMessage());
    }
} else {
    try {
        \Weline\Framework\App\Env::getInstance()->setRuntimeMaintenanceMode(false);
        WlsLogger::info_("业务 Worker 模式已固定为非维护");
    } catch (\Throwable $e) {
        WlsLogger::warning_("设置业务 Worker 非维护模式失败: " . $e->getMessage());
    }
}

try {
    $workerPolicyKernel = \Weline\Server\Security\WorkerPolicyKernel::boot(
        $instanceName,
        $wlsRuntimeTopology,
        $workerCount
    );
    $workerPolicyKernel->setMaintenanceMode($isMaintenanceWorker);
    \Weline\Server\Service\Runtime\WorkerReadinessState::markPolicyLoaded(
        $workerPolicyKernel->policyDigest()
    );
    $requestFramingLimits = $workerPolicyKernel->framingLimits();
    $maxRequestHeaderBytes = $requestFramingLimits['max_header_bytes'];
    $maxRequestBodyBytes = $requestFramingLimits['max_body_bytes'];
    $maxBufferedRequestBytes = $requestFramingLimits['max_buffer_bytes'];
    WlsLogger::info_('[PolicyKernel] ready topology=' . $wlsRuntimeTopology
        . ' digest=' . $workerPolicyKernel->policyDigest());
    if ($wlsRuntimeTopology === 'direct' && $gatewayBackendTokenFile === '') {
        $workerOrdinal = ($workerId - 1) % \max(1, $workerCount);
        $workerPolicyKernel->bootConnectionAcceptGatePool(\max(0, $workerOrdinal));
        WlsLogger::info_('[AcceptGate] direct public accept enabled ordinal=' . \max(0, $workerOrdinal));
    } elseif ($gatewayBackendTokenFile !== '') {
        WlsLogger::info_('[AcceptGate] public connection gate owned by authenticated Nginx gateway backend; Worker L7 policy remains enabled');
    }
} catch (\Throwable $policyError) {
    WlsLogger::error_('[PolicyKernel] bootstrap failed: ' . $policyError->getMessage());
    throw $policyError;
}
$workerTelemetryReporter = \Weline\Server\Service\Telemetry\WorkerTelemetryReporter::boot($instanceName);
$workerHealthAccessPolicy = \Weline\Server\Service\WorkerHealthAccessPolicy::boot($instanceName);

// 获取控制端口
if ($controlPort <= 0 && !$supervisorEnabled) {
    $controlPort = \Weline\Server\IPC\ChildControl\SubprocessControlKernel::resolveControlPort($instanceName, $controlPort);
}

$ipcRole = $isMaintenanceWorker
    ? \Weline\Server\IPC\ControlMessage::ROLE_MAINTENANCE
    : ($isGatewayJoinBackend
        ? \Weline\Server\IPC\ControlMessage::ROLE_GATEWAY_BACKEND
        : \Weline\Server\IPC\ControlMessage::ROLE_WORKER);
$supervisorEnabledRaw = \getenv('WLS_SUPERVISOR_ENABLED');
$supervisorEnabled = $supervisorEnabledRaw !== false
    && $supervisorEnabledRaw !== ''
    && \in_array(\strtolower((string) $supervisorEnabledRaw), ['1', 'true', 'yes', 'on'], true);
$waitingForAck = $waitingForAck ?? false;
$readySentTime = $readySentTime ?? 0.0;
$ackRetryCount = $ackRetryCount ?? 0;
$maxAckRetries = $maxAckRetries ?? 0;
$ackTimeout = $ackTimeout ?? 10.0;

$ipcClient = $ipcClient ?? null;
$ipcSelfTag = $ipcSelfTag ?? null;
$ipcDraining = $ipcDraining ?? false;
$ipcReceivedShutdown = $ipcReceivedShutdown ?? false;
$drainStartTime = $drainStartTime ?? 0.0;
$shouldExit = $shouldExit ?? false;
$cacheClearEpoch = 0;
$maintenanceDrainState = new \Weline\Server\Service\Runtime\WorkerMaintenanceDrainState($isMaintenanceWorker);
$readyGateWorkerBootstrapWarmupCompleted = false;
$readyGateSharedRuntimeConnectionWarmupCompleted = false;
$runReadyGateWorkerBootstrapWarmup = static function () use (
    &$readyGateWorkerBootstrapWarmupCompleted,
    &$readyGateSharedRuntimeConnectionWarmupCompleted,
    &$runtime,
    &$runtimeError,
    $isMaintenanceWorker,
    $workerId,
    $instanceName,
    $sessionHost,
    $sessionPort,
    $sessionTokenFileName,
    $memoryHost,
    $memoryPort,
    $memoryTokenFileName
): void {
    if ($readyGateWorkerBootstrapWarmupCompleted) {
        if ($runtimeError === null && $runtime instanceof \Weline\Server\Runtime\WlsRuntime) {
            $runtime->assertFrontendWorkerCredentialStoreReady();
        }
        return;
    }
    if ($isMaintenanceWorker) {
        \Weline\Server\Service\Runtime\WorkerReadinessState::markMaintenanceReady();
        $readyGateWorkerBootstrapWarmupCompleted = true;
        return;
    }
    if ($runtimeError !== null || !$runtime instanceof \Weline\Server\Runtime\WlsRuntime) {
        return;
    }

    WlsLogger::info_("[WorkerWarmup] ready-gate bootstrap warmup start worker={$workerId}");
    $poolWarmup = \Weline\Server\Service\SharedRuntimeConnectionWarmup::warmReadyMemory(
        $workerId,
        $instanceName,
        [
            'session' => [
                'host' => $sessionHost,
                'port' => $sessionPort,
                'token_file_name' => $sessionTokenFileName,
            ],
            'memory' => [
                'host' => $memoryHost,
                'port' => $memoryPort,
                'token_file_name' => $memoryTokenFileName,
            ],
        ]
    );
    $poolWarmupErrors = \is_array($poolWarmup['errors'] ?? null) ? $poolWarmup['errors'] : [];
    if ($poolWarmupErrors !== []) {
        throw new \RuntimeException(
            'READY gate memory connection warmup failed: '
            . (\json_encode($poolWarmupErrors, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}')
        );
    }
    $readyGateSharedRuntimeConnectionWarmupCompleted = true;
    $homepageFpcProof = [
        'hit' => false,
        'fpc_status' => '',
        'source' => '',
        'full_uri' => '',
        'reason' => 'homepage-fpc:not-run',
        'http_status' => 0,
    ];
    $dynamicFirstRenderProof = [];
    try {
        [$homepageFpcProof, $dynamicFirstRenderProof]
            = \Weline\Server\Service\Runtime\WorkerReadyGateRetry::run(
                static fn (): array => [
                    $runtime->runReadyGateWorkerBootstrapWarmup(),
                    $runtime->readyGateDynamicFirstRenderProof(),
                ],
                $workerId,
                static function (
                    int $attempt,
                    \Throwable $throwable,
                    int $delay,
                ) use ($workerId): void {
                    WlsLogger::warning_(
                        '[WorkerWarmup] transient database contention; retrying READY gate '
                        . "worker={$workerId}, attempt={$attempt}, delay_us={$delay}, "
                        . 'error=' . $throwable::class
                    );
                },
            );
    } catch (\Throwable $warmupError) {
        WlsLogger::warning_(
            '[WorkerWarmup] ready-gate business warmup failed open worker='
            . $workerId
            . ' error=' . $warmupError::class
            . ' message=' . $warmupError->getMessage()
        );
        $homepageFpcProof = [
            'hit' => false,
            'fpc_status' => '',
            'source' => '',
            'full_uri' => '',
            'reason' => 'homepage-fpc:exception:' . $warmupError::class . ':fail-open',
            'http_status' => 0,
        ];
        $dynamicFirstRenderProof = [];
    }
    \Weline\Server\Service\Runtime\WorkerReadinessState::markBusinessHomepageHot($homepageFpcProof);
    \Weline\Server\Service\Runtime\WorkerReadinessState::markDynamicFirstRenderProof(
        $dynamicFirstRenderProof
    );
    $readyGateWorkerBootstrapWarmupCompleted = true;
    WlsLogger::info_("[WorkerWarmup] ready-gate bootstrap warmup done worker={$workerId}");
};

if ($controlPort > 0 || $supervisorEnabled) {
    $ipcSelfTag = ($isMaintenanceWorker ? 'Maintenance' : 'Worker') . "#{$workerId}";
    $identity = new \Weline\Server\IPC\ChildControl\ChildProcessIdentity(
        $ipcRole,
        \getmypid(),
        $port,
        $workerId,
        $orchestratorEpoch,
        $orchestratorLaunchId
    );
    $handler = new \Weline\Server\IPC\ChildControl\Handler\WorkerControlHandler(
        static function (array $msg) use (&$shouldExit, &$ipcDraining, &$ipcReceivedShutdown, &$socket, &$drainStartTime, &$maxDrainTime, &$waitingForAck, &$ipcReconnectAttempts, &$ipcReconnectMaxAttempts, $workerId, &$activeFibers, &$ipcClient, $port, &$fiberIdleTtlSec, &$fiberMaxActive, &$fiberReleaseIdleRequested, $isMaintenanceWorker, $isGatewayJoinBackend, $wlsRuntimeTopology, $instanceName, &$cacheClearEpoch, $maintenanceDrainState, &$plannedRecycleAwaitMasterUntil, &$memoryRecyclePolicy, &$memoryRecycleIntentReason, &$memoryDrainDrainRequested, &$memoryDrainDrainReceivedAt, &$memoryDrainDrainTimeoutSec, &$memoryDrainLifecycleClass): void {
            $type = $msg['type'] ?? '';
            // 帝王令：shutdown 至高无上，一旦收到则不再处理其他 IPC（RELOAD/DRAIN/CACHE_CLEAR 等）
            if ($type !== \Weline\Server\IPC\ControlMessage::TYPE_SHUTDOWN && $ipcReceivedShutdown) {
                return;
            }
            switch ($type) {
                case \Weline\Server\IPC\ControlMessage::TYPE_PING:
                    // 健康检查：立即响应 pong
                    $stats = [
                        'active_fibers' => \count($activeFibers),
                        'memory_usage' => \memory_get_usage(true),
                    ];
                    $ipcClient->send(\Weline\Server\IPC\ControlMessage::pongForPing($msg, $stats));
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_ACK_READY:
                case \Weline\Server\IPC\ControlMessage::TYPE_READY_ACK:
                    $accepted = !\array_key_exists('accepted', $msg) || (bool)($msg['accepted'] ?? false);
                    if (!$accepted) {
                        $reason = (string)($msg['reason'] ?? 'ready_rejected');
                        $waitingForAck = false;
                        $shouldExit = true;
                        $ipcDraining = true;
                        $drainStartTime = (\hrtime(true) / 1_000_000_000) - 10.0;
                        if ($socket && \is_resource($socket)) {
                            @\fclose($socket);
                            $socket = null;
                            \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                        }
                        if ($ipcClient !== null && $ipcClient->isConnected()) {
                            $ipcClient->send(\Weline\Server\IPC\ControlMessage::exitReason('master_rejected_ready:' . $reason, 0));
                        }
                        WlsLogger::warning_("Master ACK 确认结果：失败（reason={$reason}），Worker 自毁退出");
                        break;
                    }
                    // 收到 Master ACK 确认，启动完成
                    $waitingForAck = false;
                    $ipcReconnectAttempts = 0;
                    $ipcReconnectMaxAttempts = $isGatewayJoinBackend ? 3 : 30;
                    $ackWorkerId = $msg['worker_id'] ?? 0;
                    $dispatcherConfirmed = (bool)($msg['dispatcher_confirmed'] ?? false);
                    $ackPort = (int)($msg['port'] ?? 0);
                    WlsLogger::info_(
                        "收到 Master ACK_READY 确认，Master ACK 确认结果：成功 (worker_id={$ackWorkerId}, dispatcher_confirmed="
                        . ($dispatcherConfirmed ? '1' : '0') . ", port={$ackPort})，停止 READY 重报"
                    );
                    break;
                    
                case \Weline\Server\IPC\ControlMessage::TYPE_WORKER_POOL_ACK:
                    if (($msg['role'] ?? '') !== \Weline\Server\IPC\ControlMessage::ROLE_WORKER) {
                        break;
                    }
                    if ((bool)($msg['in_pool'] ?? false)) {
                        break;
                    }
                    $reason = (string)($msg['reason'] ?? 'dispatcher_not_in_pool');
                    $retrying = (bool)($msg['retrying'] ?? false);
                    $ackPort = (int)($msg['port'] ?? 0);
                    WlsLogger::warning_(
                        "Master ACK 确认结果：失败（reason={$reason}, port={$ackPort}）"
                        . ($retrying ? '，已触发自愈重试，继续等待闭环 ACK' : '')
                    );
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_RELOAD:
                    // 代码重载：先清 opcache（共享内存级），确保新 Worker 加载最新文件
                    if (\function_exists('opcache_reset')) {
                        \opcache_reset();
                    }
                    \clearstatcache(true);
                    // L2：reload 不是内存回收回执，作废未兑现的回收意向，避免后续 DRAIN 误命中内存闸。
                    $memoryRecycleIntentReason = '';
                    $shouldExit = true;
                    $ipcDraining = true;
                    $drainStartTime = \hrtime(true) / 1_000_000_000;
                    $dt = (int) ($msg['drain_timeout_sec'] ?? 0);
                    if ($dt > 0) {
                        $maxDrainTime = \max(1, \min(300, $dt));
                    }
                    // 关键修复：reload 时不立即关闭 socket，继续接受新连接并快速响应
                    // 这样可以避免连接在内核队列中自旋等待，直到新 Worker 启动
                    // socket 会在排水完成或超时后才关闭
                    WlsLogger::info_("收到 reload 命令，已清除 opcache，开始排水（继续接受新连接直到新 Worker 就绪，最多等待 10 秒）...");
                    break;
                    
                case \Weline\Server\IPC\ControlMessage::TYPE_CACHE_NAMESPACE_INVALIDATE_V1:
                    \Weline\Server\Service\Runtime\WorkerNamespaceInvalidationControlHandler::handle(
                        $msg,
                        $ipcClient,
                        $isMaintenanceWorker
                            ? \Weline\Server\IPC\ControlMessage::ROLE_MAINTENANCE
                            : \Weline\Server\IPC\ControlMessage::ROLE_WORKER,
                        $workerId,
                    );
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_MEMORY_PRESSURE:
                    $hostLevel = (string)($msg['level'] ?? 'green');
                    $staggerMs = \max(0, (int)($msg['stagger_ms'] ?? 0));
                    $slotDelay = $staggerMs > 0 ? ($workerId * $staggerMs) : 0;
                    \Weline\Server\Service\Memory\WorkerHostPressureApplier::apply($hostLevel, $slotDelay);
                    $reclaimBytes = \Weline\Server\Service\Memory\WorkerHostPressureApplier::consumeReclaimBytes();
                    $ipcClient?->send(\Weline\Server\IPC\ControlMessage::memoryReclaimReport(
                        $reclaimBytes,
                        \Weline\Server\Service\Memory\WorkerHostPressureApplier::getHostLevel(),
                        [
                            'worker_id' => $workerId,
                            'skip_count' => \Weline\Server\Service\Memory\WorkerHostPressureApplier::getReclaimSkipCount(),
                        ]
                    ));
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_CACHE_CLEAR:
                    $requestedCacheEpoch = \max(0, (int)($msg['cache_epoch'] ?? 0));
                    if ($requestedCacheEpoch > 0 && $requestedCacheEpoch < $cacheClearEpoch) {
                        $ipcClient?->send(\Weline\Server\IPC\ControlMessage::cacheClearAck(
                            $requestedCacheEpoch,
                            false,
                            'stale_cache_epoch',
                            $workerId,
                            false,
                            $cacheClearEpoch,
                        ));
                        WlsLogger::warning_("拒绝过期 cache_clear 代际 {$requestedCacheEpoch}，当前代际 {$cacheClearEpoch}");
                        break;
                    }
                    if ($requestedCacheEpoch > 0 && $requestedCacheEpoch === $cacheClearEpoch) {
                        $ipcClient?->send(\Weline\Server\IPC\ControlMessage::cacheClearAck(
                            $requestedCacheEpoch,
                            true,
                            '',
                            $workerId,
                            false,
                            $cacheClearEpoch,
                        ));
                        break;
                    }

                    try {
                        if (\function_exists('opcache_reset')) {
                            \opcache_reset();
                        }
                        \clearstatcache(true);
                        \Weline\Framework\App\Env::getInstance()->reloadPersistentConfigFromDisk();
                        $cachePoolResults = \Weline\Server\Service\Runtime\WorkerCachePoolResetter::clearFrameworkPools();
                        $failedCachePools = \Weline\Server\Service\Runtime\WorkerCachePoolResetter::failedPools(
                            $cachePoolResults
                        );
                        if ($failedCachePools !== []) {
                            throw new \RuntimeException(
                                'cache_pool_clear_failed:' . \implode(',', $failedCachePools)
                            );
                        }
                        \Weline\Framework\Manager\ObjectManager::clearInstances();
                        if (\class_exists(\Weline\Framework\Phrase\Parser::class)) {
                            \Weline\Framework\Phrase\Parser::clearWorkerCaches();
                        }
                        if (\class_exists(\Weline\Framework\Hook\Config\HookReader::class)) {
                            \Weline\Framework\Hook\Config\HookReader::invalidateProcessCaches();
                        }
                        if (\class_exists(\Weline\Framework\View\Taglib::class)) {
                            \Weline\Framework\View\Taglib::invalidateProcessCaches();
                        }
                        if (\class_exists(\Weline\Framework\View\Template::class)) {
                            \Weline\Framework\View\Template::clearStaticHookCaches();
                        }
                        \Weline\Framework\Manager\ObjectManager::getInstance(
                            \Weline\Framework\Runtime\ModuleProcessCacheResetterRegistry::class
                        )->reset(new \Weline\Framework\Runtime\ProcessCacheResetContext(
                            \Weline\Framework\Runtime\ProcessCacheResetContext::REASON_CACHE_CLEAR,
                            true
                        ));
                        if (\class_exists(\Weline\Framework\Router\FullPageCacheCoordinator::class)) {
                            \Weline\Framework\Router\FullPageCacheCoordinator::clearProcessCache();
                        }
                        if (\function_exists('handleStaticFile')) {
                            handleStaticFile('__CLEAR_CACHE__', '');
                        }
                        if ($requestedCacheEpoch > 0) {
                            $cacheClearEpoch = $requestedCacheEpoch;
                            $ipcClient?->send(\Weline\Server\IPC\ControlMessage::cacheClearAck(
                                $requestedCacheEpoch,
                                true,
                                '',
                                $workerId,
                                true,
                                $cacheClearEpoch,
                            ));
                        }
                        WlsLogger::info_("收到 cache_clear 命令，已清理缓存，代际={$cacheClearEpoch}");
                    } catch (\Throwable $throwable) {
                        if ($requestedCacheEpoch > 0) {
                            $ipcClient?->send(\Weline\Server\IPC\ControlMessage::cacheClearAck(
                                $requestedCacheEpoch,
                                false,
                                'cache_reset_failed',
                                $workerId,
                                false,
                                $cacheClearEpoch,
                            ));
                        }
                        WlsLogger::error_("cache_clear 执行失败：" . $throwable->getMessage());
                    }
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_SSL_CERT_RELOAD:
                    // 非 SSL Worker 不处理证书重载，仅记录
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_ROUTING_POLICY:
                    $policyData = $msg['data'] ?? [];
                    if (\is_array($policyData)) {
                        \Weline\Server\Service\Runtime\RoutingPolicyRegistry::update($policyData);
                        WlsLogger::info_('收到 routing_policy 命令，已更新进程内路由策略快照');
                    }
                    break;
                    
                case \Weline\Server\IPC\ControlMessage::TYPE_DRAIN:
                    // 内存压力回收：先立刻关监听（admission 不再进新请求），排水时钟等在途归零后
                    // 由主循环起（上限 drain_wait_inflight_sec）。reload / stop 不走这里。
                    // 仅「已热」的 Worker 才启用「等在途归零」：启动/预热期的 ratchet 或内存 DRAIN
                    // 必须走原立即排水路径，否则会关掉监听导致托管 Nginx 健康探测失败（2026-10-29 实测）。
                    $recycleGateWarm = false;
                    try {
                        $readinessSnapshot = \Weline\Server\Service\Runtime\WorkerReadinessState::snapshot();
                        $recycleGateWarm = (string) ($readinessSnapshot['warmup_state'] ?? '') === 'hot';
                    } catch (\Throwable) {
                        $recycleGateWarm = false;
                    }
                    $recycleIntentReason = (string) ($GLOBALS['wlsWorkerRecycleIntentReason'] ?? $memoryRecycleIntentReason);
                    // D-FW-27b 阶段二缺陷③修复：内存类判定前缀族扩为四成员（memory_pressure_*
                    // 覆盖 drain/restart、zend_mm_ratchet、fiber_output_buffer_overflow），
                    // 且 intent 被首个 DRAIN 消费清空后按落存类 $memoryDrainLifecycleClass 判定——
                    // restart 升级 DRAIN 不再坍缩 120s 在途等待优雅窗。
                    if ($memoryDrainLifecycleClass === '' && $recycleIntentReason !== '') {
                        $memoryDrainLifecycleClass = \Weline\Server\Service\WorkerResponseMemoryGuard::isMemoryClassRetirementReason($recycleIntentReason)
                            ? 'memory'
                            : 'other';
                    }
                    $isMemoryClassDrain = $memoryDrainLifecycleClass === 'memory'
                        || ($memoryDrainLifecycleClass === ''
                            && \Weline\Server\Service\WorkerResponseMemoryGuard::isMemoryClassRetirementReason($recycleIntentReason));
                    // 内存压力回收与 zend_mm_ratchet 回收都属于「内存类」退役：热态下先关监听、
                    // 等在途归零再起排水时钟；reload / stop 不走这里（架构评审 2026-10-29）。
                    if ($recycleGateWarm && $isMemoryClassDrain) {
                        // 已在排水/退出中：重收 DRAIN 是 master 看门狗收紧信号——
                        // 取 min 收紧硬排水窗口（R5 修复:wls-rolling-drain 2026-12-08），
                        // 不得放宽，否则 restart 级水位升级反而排得更慢。
                        if ($ipcDraining || $shouldExit) {
                            $dt = (int) ($msg['drain_timeout_sec'] ?? 0);
                            if ($dt > 0) {
                                $maxDrainTime = \max(1, \min($maxDrainTime, \min(300, $dt)));
                            }
                            break;
                        }
                        if (!$memoryDrainDrainRequested) {
                            $memoryDrainDrainReceivedAt = wlsWorkerMonotonicNow();
                        }
                        $memoryDrainDrainRequested = true;
                        $dt = (int) ($msg['drain_timeout_sec'] ?? 0);
                        $drainWaitCap = (float)($memoryRecyclePolicy['drain_wait_inflight_sec'] ?? 120.0);
                        $memoryDrainDrainTimeoutSec = $dt > 0
                            ? (int)\max(1, \min($drainWaitCap, $dt))
                            : (int)\max(1, $drainWaitCap);
                        if ($socket && \is_resource($socket)) {
                            @\fclose($socket);
                            $socket = null;
                            \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                        }
                        // D1：意向已兑现，必须清掉请求时设的 await 窗口，否则 30s 后
                        // 「Planned recycle intent timed out」会抢在在途归零前自排水。
                        $plannedRecycleAwaitMasterUntil = 0.0;
                        WlsLogger::warning_(
                            '收到 drain 命令（内存压力回收）：已关监听，等在途请求归零后起排水'
                            . ', drain_timeout_sec=' . $dt
                            . ', effective_sec=' . $memoryDrainDrainTimeoutSec
                            . ', reason=' . $memoryRecycleIntentReason
                        );
                        // L2：意向只对本次回收回执有效，消费后清空，避免 reload/stop 的 DRAIN 误命中。
                        $memoryRecycleIntentReason = '';
                        break;
                    }
                    // 排水模式：停止接受新连接，完成现有请求后退出
                    $shouldExit = true;
                    $ipcDraining = true;
                    $plannedRecycleAwaitMasterUntil = 0.0;
                    $drainStartTime = \hrtime(true) / 1_000_000_000;
                    $dt = (int) ($msg['drain_timeout_sec'] ?? 0);
                    if ($dt > 0) {
                        $maxDrainTime = \max(1, \min(300, $dt));
                    }
                    // Close only this Worker's listener. With shared_fd the
                    // Master and healthy generation keep the common accept queue.
                    if ($socket && \is_resource($socket)) {
                        @\fclose($socket);
                        $socket = null;
                        \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                    }
                    WlsLogger::info_("收到 drain 命令，开始排水...");
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_FIBER_SET_CONFIG:
                    $fiberIdleTtlSec = (int) ($msg['idle_ttl_sec'] ?? 0);
                    $fiberMaxActiveConfigured = (int) ($msg['max_active'] ?? 0);
                    $fiberPinMaxActive = (bool)($fiberAdmissionConfig['pin_max_active'] ?? false);
                    $fiberAdaptiveMaxActive = (bool)($fiberAdmissionConfig['adaptive_max_active'] ?? true);
                    $fiberMaxActive = \Weline\Server\Service\WorkerResponseMemoryGuard::clampMaxActiveForMemoryLimit(
                        $fiberMaxActiveConfigured,
                        $maxMemoryBytes,
                        $fiberPinMaxActive
                    );
                    $fiberCapacityApplied = \Weline\Server\Service\Capacity\HostCapacityTier::applyFiberAdmission(
                        $fiberAdmissionConfig,
                        $fiberMaxActive
                    );
                    $fiberMaxActive = (int)$fiberCapacityApplied['max_active'];
                    $fiberPinMaxActive = (bool)$fiberCapacityApplied['pin_max_active'];
                    $fiberAdaptiveMaxActive = (bool)$fiberCapacityApplied['adaptive_max_active'];
                    $fiberAdmissionQueueWaitMs = (int)$fiberCapacityApplied['queue_wait_ms'];
                    \Weline\Server\Service\WorkerResponseMemoryGuard::setAdmissionMemoryHardFloorBytes(
                        (int)$fiberCapacityApplied['admission_hard_floor_bytes']
                    );
                    \Weline\Server\Service\AdaptiveFiberMaxActive::configure(
                        $fiberMaxActive,
                        $fiberPinMaxActive,
                        $fiberAdaptiveMaxActive
                    );
                    $fiberMaxActive = \Weline\Server\Service\AdaptiveFiberMaxActive::current();
                    WlsLogger::info_(
                        "收到 fiber_set_config: idle_ttl_sec={$fiberIdleTtlSec}, max_active={$fiberMaxActive}"
                        . ($fiberMaxActive !== $fiberMaxActiveConfigured
                            ? (" (configured={$fiberMaxActiveConfigured}, clamped)")
                            : '')
                        . ' capacity_tier=' . (string)$fiberCapacityApplied['capacity_tier']
                    );
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_FIBER_RELEASE_IDLE:
                    $fiberReleaseIdleRequested = true;
                    WlsLogger::info_("收到 fiber_release_idle，下一轮循环执行释放");
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_FIBER_POOL_QUERY:
                    $requestId = $msg['request_id'] ?? '';
                    if ($requestId !== '' && $ipcClient !== null && $ipcClient->isConnected()) {
                        $ipcClient->send(\Weline\Server\IPC\ControlMessage::fiberPoolStats(
                            $requestId,
                            $workerId,
                            \count($activeFibers),
                            (int) $fiberIdleTtlSec,
                            (int) $fiberMaxActive,
                            0
                        ));
                    }
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_SET_MAINTENANCE_MODE:
                    $mEnabled = (bool) ($msg['enabled'] ?? false);
                    $mReqId = (string) ($msg['request_id'] ?? '');
                    $effectiveMaintenance = $isMaintenanceWorker ? true : $mEnabled;
                    \Weline\Framework\App\Env::getInstance()->setRuntimeMaintenanceMode($effectiveMaintenance);
                    \Weline\Server\Security\WorkerPolicyKernel::instance()->setMaintenanceMode($effectiveMaintenance);
                    $maintenanceDrainState->modeApplied($effectiveMaintenance, $mReqId);
                    WlsLogger::info_(
                        "已应用 Worker 维护模式 enabled=" . ($effectiveMaintenance ? 'true' : 'false')
                        . " request_id={$mReqId}"
                        . " pinned_role=" . ($isMaintenanceWorker ? 'maintenance' : 'business')
                    );
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_SECURITY_UNBLOCK:
                case \Weline\Server\IPC\ControlMessage::TYPE_POLICY_STATE_DELTA:
                case \Weline\Server\IPC\ControlMessage::TYPE_POLICY_PREPARE:
                case \Weline\Server\IPC\ControlMessage::TYPE_POLICY_ACTIVATE:
                case \Weline\Server\IPC\ControlMessage::TYPE_POLICY_COMMIT:
                case \Weline\Server\IPC\ControlMessage::TYPE_POLICY_ROLLBACK:
                    $policyReply = \Weline\Server\Service\Policy\WorkerPolicyControl::handle($msg, $wlsRuntimeTopology, $instanceName);
                    if ($policyReply !== null && $ipcClient !== null && $ipcClient->isConnected()) {
                        $ipcClient->send($policyReply);
                    }
                    break;

                case \Weline\Server\IPC\ControlMessage::TYPE_SHUTDOWN:
                    $ipcReceivedShutdown = true;
                    $shouldExit = true;
                    $ipcDraining = true;
                    $maxDrainTime = 1;
                    $drainStartTime = \hrtime(true) / 1_000_000_000;
                    if ($socket && \is_resource($socket)) {
                        @\fclose($socket);
                        $socket = null;
                        \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                    }
                    WlsLogger::info_("收到 shutdown 命令，准备退出");
                    break;
            }
        },
        static function () use (&$ipcReconnectDueTime, &$ipcReconnectAttempts, &$ipcReconnectMaxAttempts, &$ipcReceivedShutdown, &$shouldExit, $isGatewayJoinBackend): void {
            if ($ipcReceivedShutdown || $shouldExit || isset($ipcReconnectDueTime)) {
                return;
            }
            $ipcReconnectAttempts = (int)($ipcReconnectAttempts ?? 0);
            $ipcReconnectMaxAttempts = (int)($ipcReconnectMaxAttempts ?? 0);
            if ($ipcReconnectMaxAttempts <= 0) {
                $ipcReconnectMaxAttempts = $isGatewayJoinBackend ? 3 : 30;
            }
            $ipcReconnectDueTime = wlsWorkerMonotonicNow() + 1.0;
        }
    );
    if ($earlyIpcHandler instanceof \Weline\Server\IPC\ChildControl\Handler\DelegatingControlHandler) {
        $earlyIpcHandler->setDelegate($handler);
    }
    if (!$kernel instanceof \Weline\Server\IPC\ChildControl\SubprocessControlKernel) {
        $kernel = new \Weline\Server\IPC\ChildControl\SubprocessControlKernel(
            $identity,
            $handler,
            $ipcSelfTag,
            (\defined('DEV') && DEV) || (\defined('WLS_DEV_MODE') && WLS_DEV_MODE),
            $instanceName
        );
    }
    $kernel->setBeforeReadyGuard(
        static function (string $role) use (&$runtime, &$runtimeError): void {
            if ($role !== \Weline\Server\IPC\ControlMessage::ROLE_WORKER) {
                return;
            }
            if ($runtimeError !== null || !$runtime instanceof \Weline\Server\Runtime\WlsRuntime) {
                throw new \RuntimeException('Worker runtime is unavailable for the READY credential-store guard.');
            }
            $runtime->assertFrontendWorkerCredentialStoreReady();
        }
    );
    $ipcClient = $kernel->getClient();
    $runReadyGateWorkerBootstrapWarmup();
    $readyReported = $kernel->isConnected()
        ? $kernel->sendReady()
        : $kernel->connectAndRegister($controlPort);
    if ($readyReported) {
        $ipcClient = $kernel->getClient();
        $ipcTransportLabel = $supervisorEnabled && $controlPort <= 0 ? 'Supervisor channel' : "控制端口: {$controlPort}";
        WlsLogger::info_("IPC 控制通道已连接 ({$ipcTransportLabel})");
        $waitingForAck = !($ipcClient?->isReadyStateConfirmed() ?? false);
        WlsLogger::info_(
            $waitingForAck
                ? "已上报就绪状态，等待 Master+Dispatcher 入池闭环 ACK（当前：等待中）"
                : "已上报就绪状态，Master ACK 确认结果：成功（控制面已同步确认 READY）"
        );
        $readySentTime = wlsWorkerMonotonicNow();
        if ((\Weline\Server\Log\LogConfig::isDevMode() || $isFrontend) && $ipcClient !== null) {
            WlsLogger::getInstance()->setIpcLogSink(static function (string $line, string $level, string $tag) use ($ipcClient): void {
                if ($ipcClient->isConnected()) {
                    $ipcClient->sendLogLine($line, $level, $tag);
                }
            });
        }
    } else {
        WlsLogger::error_("[IPC] IPC 控制通道初始连接失败 (控制端口: {$controlPort})");
        WlsLogger::error_("[IPC] 可能原因: Master 未正确启动、IPC 服务故障或网络隔离");
        WlsLogger::warning_("[IPC] Worker 将标记为孤立模式，进入重连循环");
        $ipcClient = $kernel->getClient();
        $ipcReconnectAttempts = 0;
        $ipcReconnectMaxAttempts = $isGatewayJoinBackend ? 3 : 30;
        $ipcReconnectDueTime = wlsWorkerMonotonicNow() + 5.0;
    }
}
// ========== IPC 控制通道结束 ==========

// ACK 等待状态变量（在外部作用域定义，确保主循环可访问）
// 如果 IPC 未连接，这些变量不会被使用
if (!isset($waitingForAck)) {
    $waitingForAck = false;
}
if (!isset($readySentTime)) {
    $readySentTime = 0.0;
}
if (!isset($ackRetryCount)) {
    $ackRetryCount = 0;
}
if (!isset($maxAckRetries)) {
    $maxAckRetries = 0;
}
if (!isset($ackTimeout)) {
    $ackTimeout = 10.0;
}
if (!isset($ipcRole)) {
    $ipcRole = \Weline\Server\IPC\ControlMessage::ROLE_WORKER;
}
$connections = [];
/** @var array<int, string> canonical peer received through optional PROXY v2 */
$connectionPeerIps = [];
$connectionTrustedProxy = [];
/** @var array<int, string> SSE/大块响应非阻塞写队列（与 worker_ssl 语义对齐） */
$writeBuffers = [];
/** @var array<int, resource> */
$writableConnections = [];
/** @var array<int, array{connection: resource, started_at: float, retry_at: float, attempts: int}> */
$writeZeroProgress = [];
/** @var array<int, true> 缓冲区排空后关闭 */
$pendingClose = [];
$requestCount = 0;
$activeRequests = 0; // 正在处理的请求数
\Weline\Framework\Runtime\SchedulerSystem::setForegroundBusyProbe(static function () use (&$activeRequests): bool {
    return $activeRequests > 0;
});
$requestBuffers = [];
$connectionLastActivity = []; // 连接最后活动时间（用于超时清理）
$requestLogged = []; // 记录已输出日志的连接（前端模式使用）
$http1ContinueSent = []; // 当前 HTTP/1 请求已排的 interim，保留确切资源身份。
$startTime = wlsWorkerMonotonicNow(); // 进程内 uptime 的 monotonic 起点

// Keep-Alive 连接超时配置（秒）——电商店面默认
$keepAliveTimeout = \Weline\Server\Service\WorkerConnectionIdlePolicy::DEFAULT_KEEP_ALIVE_SEC;
$responseWriteStallTimeout = \Weline\Server\Service\WorkerConnectionIdlePolicy::DEFAULT_WRITE_STALL_SEC;
$connectionTimeoutCheckInterval = \Weline\Server\Service\WorkerConnectionIdlePolicy::DEFAULT_TIMEOUT_CHECK_INTERVAL_SEC;
$lastTimeoutCheck = wlsWorkerMonotonicNow();
if (\defined('BP') && \is_file(BP . 'app' . \DIRECTORY_SEPARATOR . 'etc' . \DIRECTORY_SEPARATOR . 'env.php')) {
    $env = @include BP . 'app' . \DIRECTORY_SEPARATOR . 'etc' . \DIRECTORY_SEPARATOR . 'env.php';
    $env = \is_array($env) ? $env : [];
    $wls = \is_array($env['wls'] ?? null) ? $env['wls'] : [];
    $wlsServers = \is_array($wls['servers'] ?? null) ? $wls['servers'] : [];
    $wlsInstance = \is_array($wlsServers[$instanceName] ?? null) ? $wlsServers[$instanceName] : [];
    $configuredKeepAliveTimeout = $wlsInstance['keep_alive_timeout'] ?? $wls['keep_alive_timeout'] ?? null;
    if (\is_numeric($configuredKeepAliveTimeout)) {
        $configuredKeepAliveTimeout = (int)$configuredKeepAliveTimeout;
        if ($configuredKeepAliveTimeout > 0) {
            $keepAliveTimeout = $configuredKeepAliveTimeout;
        }
    }
    $configuredWriteStallTimeout = $wlsInstance['response_write_stall_timeout']
        ?? $wls['response_write_stall_timeout']
        ?? null;
    if (\is_numeric($configuredWriteStallTimeout)) {
        $configuredWriteStallTimeout = (int)$configuredWriteStallTimeout;
        if ($configuredWriteStallTimeout > 0) {
            $responseWriteStallTimeout = $configuredWriteStallTimeout;
        }
    }
}

// 内存监控配置（防止内存泄漏导致 OOM）
$maxMemoryBytes = wlsMemoryLimitToBytes($wlsMemoryLimit);
if ($maxMemoryBytes <= 0) {
    $maxMemoryBytes = 256 * 1024 * 1024;
}
\Weline\Server\Service\WorkerResponseMemoryGuard::setPressureMemoryLimitBytes($maxMemoryBytes);
$memoryCheckInterval = 5;
$lastMemoryCheck = wlsWorkerMonotonicNow();
$memoryWarningThreshold = 0.80;
$memoryDrainThreshold = 0.88;
$memoryGuardConfig = \is_array($wlsEnv['memory_guard'] ?? null) ? $wlsEnv['memory_guard'] : [];
if (isset($memoryGuardConfig['worker_memory_warning_threshold']) && \is_numeric($memoryGuardConfig['worker_memory_warning_threshold'])) {
    $memoryWarningThreshold = \max(0.50, \min(0.99, (float)$memoryGuardConfig['worker_memory_warning_threshold']));
}
if (isset($memoryGuardConfig['worker_memory_drain_threshold']) && \is_numeric($memoryGuardConfig['worker_memory_drain_threshold'])) {
    $memoryDrainThreshold = \max($memoryWarningThreshold, \min(0.99, (float)$memoryGuardConfig['worker_memory_drain_threshold']));
} else {
    // D22: unify with SSL default 0.92 when key absent.
    $memoryDrainThreshold = 0.92;
}
// 2026-11-11 memory headroom policy: drain when remaining headroom drops to the
// configured drain band (fixed default ≤25MiB / percent default ≤15% of limit).
// D-FW-27b 阶段二：boot 一次性冻结 percent 废除——drain/restart 带改为每 tick 动态计算
//（斜率自适应倒排：band = max(静态带, slope×X)，X 默认 600s）。此处仅留静态兜底初值，
// 实际判定一律用 tick 内的动态值。
$memoryDrainPercentThreshold = $memoryDrainThreshold;
$memoryRestartPercentThreshold = $memoryDrainThreshold;
// 内存回收窗口（全部可被 wls.memory_guard.* 覆盖；默认值经架构评审定稿）。
$memoryRecyclePolicy = [
    // Master 已收到回收意向却迟迟不发 DRAIN 时，Worker 自排水前的等待秒数（旧值 5）。
    'await_master_sec' => \is_numeric($memoryGuardConfig['recycle_await_master_sec'] ?? null)
        ? \max(5.0, \min(600.0, (float)$memoryGuardConfig['recycle_await_master_sec']))
        : 30.0,
    // 内存压力自排水的硬期限（旧值 10）。
    'self_drain_sec' => \is_numeric($memoryGuardConfig['recycle_self_drain_sec'] ?? null)
        ? \max(5.0, \min(600.0, (float)$memoryGuardConfig['recycle_self_drain_sec']))
        : 30.0,
    // 绝对安全阀：压力达到该值即使在途也发回收（OOM 兜底，不作唯一阀）。
    'force_ratio' => \is_numeric($memoryGuardConfig['recycle_force_ratio'] ?? null)
        ? \max(0.90, \min(0.999, (float)$memoryGuardConfig['recycle_force_ratio']))
        : 0.97,
    // 时间安全阀：忙态持续超阈达到该秒数后仍发回收，避免长尾 admission 503。
    'recycle_defer_max_sec' => \is_numeric($memoryGuardConfig['recycle_defer_max_sec'] ?? null)
        ? \max(5.0, \min(600.0, (float)$memoryGuardConfig['recycle_defer_max_sec']))
        : 20.0,
    // 收到内存压力 DRAIN 后等在途请求归零的上限秒数。
    'drain_wait_inflight_sec' => \is_numeric($memoryGuardConfig['drain_wait_inflight_sec'] ?? null)
        ? \max(10.0, \min(600.0, (float)$memoryGuardConfig['drain_wait_inflight_sec']))
        : 120.0,
];
$configuredRequestGcInterval = $memoryGuardConfig['request_gc_interval'] ?? 512;
$requestGcInterval = \is_numeric($configuredRequestGcInterval)
    ? \max(64, \min(65536, (int)$configuredRequestGcInterval))
    : 512;
$lastRequestGcCount = 0;

// 最大请求数限制是兼容性的显式 opt-in；默认长期常驻，由内存压力守卫在压实后仍超限时排水。
// 固定相同阈值会让均衡负载下的所有 Worker 同时回收，形成全池空档；
// 显式启用时按稳定的 Worker 槽位错峰，不使用随机数，保证 Windows/macOS/Linux 行为一致且可测。
$configuredMaxRequests = $wlsInstance['worker_max_requests']
    ?? $wls['worker_max_requests']
    ?? $wlsInstance['max_request']
    ?? $wls['max_request']
    ?? 0;
$maxRequestsBase = \is_numeric($configuredMaxRequests) ? \max(0, (int)$configuredMaxRequests) : 0;
$configuredRecycleStagger = $wlsInstance['worker_recycle_stagger_requests']
    ?? $wls['worker_recycle_stagger_requests']
    ?? 10000;
$recycleStaggerRequests = \is_numeric($configuredRecycleStagger)
    ? \max(0, (int)$configuredRecycleStagger)
    : 10000;
$maxRequests = $maxRequestsBase > 0
    ? $maxRequestsBase + (\max(0, $workerId - 1) * $recycleStaggerRequests)
    : 0;
$maxRequestsRecycleReportAt = 0.0;

// Fiber 池配置（可由 IPC 下发：fiber_set_config）
$fiberIdleTtlSec = 0;   // 挂起超过此秒数视为闲置并释放，0=不自动释放
$fiberAdmissionConfig = wlsResolveFiberAdmissionConfig(
    \is_array($wls ?? null) ? $wls : [],
    \is_array($wlsInstance ?? null) ? $wlsInstance : []
);
wlsFiberAdmissionApplyMemoryHeadroomConfig($fiberAdmissionConfig);
$fiberMaxActiveConfigured = (int)$fiberAdmissionConfig['max_active']; // 活跃渲染上限；0=不限制
$fiberPinMaxActive = (bool)($fiberAdmissionConfig['pin_max_active'] ?? false);
$fiberAdaptiveMaxActive = (bool)($fiberAdmissionConfig['adaptive_max_active'] ?? true);
$fiberMaxActive = \Weline\Server\Service\WorkerResponseMemoryGuard::clampMaxActiveForMemoryLimit(
    $fiberMaxActiveConfigured,
    $maxMemoryBytes,
    $fiberPinMaxActive
);
$fiberCapacityApplied = \Weline\Server\Service\Capacity\HostCapacityTier::applyFiberAdmission(
    $fiberAdmissionConfig,
    $fiberMaxActive
);
$fiberMaxActive = (int)$fiberCapacityApplied['max_active'];
$fiberPinMaxActive = (bool)$fiberCapacityApplied['pin_max_active'];
$fiberAdaptiveMaxActive = (bool)$fiberCapacityApplied['adaptive_max_active'];
$fiberAdmissionConfig['queue_wait_ms'] = (int)$fiberCapacityApplied['queue_wait_ms'];
\Weline\Server\Service\WorkerResponseMemoryGuard::setAdmissionMemoryHardFloorBytes(
    (int)$fiberCapacityApplied['admission_hard_floor_bytes']
);
\Weline\Server\Service\AdaptiveFiberMaxActive::configure(
    $fiberMaxActive,
    $fiberPinMaxActive,
    $fiberAdaptiveMaxActive
);
$fiberMaxActive = \Weline\Server\Service\AdaptiveFiberMaxActive::current();
$fiberAdmissionQueueWaitMs = (int)$fiberCapacityApplied['queue_wait_ms'];
$fiberAdmissionQueueDepth = (int)$fiberAdmissionConfig['queue_depth'];
$fiberAdmissionQueueSliceMs = (int)$fiberAdmissionConfig['queue_slice_ms'];
$fiberAdmissionWaiters = []; // fiberKey => true（排队中，不占活跃槽）
$fiberReleaseIdleRequested = false;  // IPC 请求立即释放闲置时置 true
$lastFiberIdleCheck = \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicNowNs();
WlsLogger::info_(
    'Fiber admission: max_active=' . $fiberMaxActive
    . ($fiberMaxActive !== $fiberMaxActiveConfigured
        ? (' (configured=' . $fiberMaxActiveConfigured . ', clamped for memory_limit=' . $wlsMemoryLimit . ')')
        : '')
    . ' capacity_tier=' . (string)$fiberCapacityApplied['capacity_tier']
    . ' adaptive=' . ($fiberAdaptiveMaxActive && !$fiberPinMaxActive ? '1' : '0')
    . ' queue_wait_ms=' . $fiberAdmissionQueueWaitMs
    . ' queue_depth=' . $fiberAdmissionQueueDepth
    . ' admission_headroom_bytes='
    . \Weline\Server\Service\WorkerResponseMemoryGuard::admissionMemoryHeadroomThresholdBytes()
);

// 长连接（长连接/SSE）独立计数与饱和机制
$longLivedConnections = [];          // connId => ['type' => 'sse'|'longpoll', 'start' => timestamp]
$longLivedMaxActive = 0;             // 长连接上限，0=不限制（可由 IPC 下发配置）
$longLivedSaturationReported = false; // 本次饱和已上报（避免重复上报）
$longLivedSaturationCleared = false; // 饱和解除已上报
$lastLongLivedSaturationReport = 0.0; // 上次饱和上报的 monotonic 秒（节流）
$longLivedSaturationInterval = 10;    // 饱和状态上报间隔（秒）

// 重载日志输出函数
$logReload = function (string $method) use ($workerId, $instanceName) {
    $time = \date('Y-m-d H:i:s');
    if ($method === 'FLAG-CACHE' || $method === 'IPC-CACHE') {
        $message = "[{$time}] [WLS] Worker #{$workerId} ({$instanceName}) 已清理缓存（opcache + ObjectManager）[{$method}]";
    } else {
        $message = "[{$time}] [WLS] Worker #{$workerId} ({$instanceName}) 正在重载（优雅退出，由 Master 重启）[{$method}]";
    }
    w_log_info($message);
    if (\defined('STDOUT') && \is_resource(STDOUT)) {
        \fwrite(STDOUT, "\033[33m{$message}\033[0m\n");
    }
};

$configuredLongLivedMaxActive = (int)($wlsInstance['fiber']['long_lived_max_active'] ?? $wls['fiber']['long_lived_max_active'] ?? 4);
if ($configuredLongLivedMaxActive >= 0) {
    $longLivedMaxActive = $configuredLongLivedMaxActive;
}

// 是否需要优雅退出（重载时设置为 true）

// ========== Session Server 自治连接状态 ==========
$sessionClient = null;
$sessionConnected = false;
$sessionConnecting = false;  // 是否正在连接中
$sessionReadyReported = false; // 是否已上报 Session 就绪
$sessionReadySentTime = 0.0;
$sessionReadyTimeout = 30.0;   // Session 连接超时（秒）

// Worker 优雅退出函数（统一使用进程管理器清理）
// 优雅关闭配置：热重载给足时间排水，停止服务器短超时（与 Windows 一致，不长时间等待）
$gracefulShutdownTimeout = 30; // 热重载时等待活跃请求的最大时间（秒）
$stopShutdownTimeout = 3;      // server:stop 时等待连接的最大时间（秒）

$plannedExitReason = '';
$exitReasonSent = false;
$buildWorkerRuntimeSnapshot = static function (string $event = 'runtime') use (
    &$connections,
    &$activeRequests,
    &$requestCount,
    &$longLivedConnections,
    &$activeFibers,
    &$writableConnections,
    &$pendingClose,
    &$plannedExitReason,
    &$shouldExit,
    &$ipcDraining,
    $workerId,
    $port,
    $startTime,
    $wlsMemoryLimit,
    &$maxMemoryBytes
): array {
    $memoryUsed = \memory_get_usage(false);
    $memoryAllocated = \memory_get_usage(true);
    $memoryPercent = $maxMemoryBytes > 0 ? \round($memoryUsed / $maxMemoryBytes, 4) : 0.0;
    $drainCounters = wlsDrainConnectionCounters($longLivedConnections);

    return [
        'event' => $event,
        'worker_id' => $workerId,
        'port' => $port,
        'pid' => \getmypid(),
        'connections' => \count($connections),
        'active_requests' => $activeRequests,
        'requests' => $requestCount,
        'long_lived_connections' => $drainCounters['long_lived_connections'],
        'sse_connections' => $drainCounters['sse_connections'],
        'websocket_connections' => $drainCounters['websocket_connections'],
        'http2_connections' => 0,
        'drain_counters_version' => 1,
        'active_fibers' => \count($activeFibers),
        'writable_connections' => \count($writableConnections),
        'pending_close' => \count($pendingClose),
        'memory_used' => $memoryUsed,
        'memory_allocated' => $memoryAllocated,
        'memory_peak' => \memory_get_peak_usage(true),
        'memory_peak_used' => \memory_get_peak_usage(false),
        'memory_percent' => $memoryPercent,
        'max_memory_bytes' => $maxMemoryBytes,
        'memory_limit' => $wlsMemoryLimit,
        'uptime' => \max(0, (int)\floor(wlsWorkerMonotonicNow() - $startTime)),
        'planned_exit_reason' => $plannedExitReason,
        'should_exit' => $shouldExit ? 1 : 0,
        'ipc_draining' => $ipcDraining ? 1 : 0,
        'ts' => \microtime(true),
    ] + \Weline\Server\Service\Runtime\WorkerReadinessState::statusReportHomepageFields()
      + \Weline\Server\Service\WorkerResponseMemoryGuard::capacityStatusScalars();
};
$sendExitReasonToMaster = static function (string $reason, int $code = 0, array $context = []) use (&$ipcClient, &$exitReasonSent, $buildWorkerRuntimeSnapshot): void {
    $reason = \trim($reason);
    if ($exitReasonSent || $reason === '' || !$ipcClient || !$ipcClient->isConnected()) {
        return;
    }

    try {
        $ipcClient->send(\Weline\Server\IPC\ControlMessage::exitReason(
            \substr($reason, 0, 512),
            $code,
            \array_merge($buildWorkerRuntimeSnapshot('exit_reason'), $context)
        ));
        $ipcClient->flushPendingWrites(0.2);
        $exitReasonSent = true;
    } catch (\Throwable) {
        // Best-effort observability only; exit must not be blocked by IPC state.
    }
};

$gracefulExit = function (string $reason = '', bool $waitForRequests = true) use ($socket, &$connections, &$requestBuffers, &$connectionLastActivity, &$activeRequests, $processName, $gracefulShutdownTimeout, $stopShutdownTimeout, &$ipcClient, $workerId, $port, $ipcRole, &$plannedExitReason, $sendExitReasonToMaster) {
    // 刷新日志缓冲区
    WlsLogger::flush_(true);
    \Weline\Server\Service\AttackLogService::flushForShutdown();
    
    // 记录退出原因
    $effectiveExitReason = $plannedExitReason !== '' ? $plannedExitReason : $reason;
    if ($effectiveExitReason) {
        $sendExitReasonToMaster($effectiveExitReason);
        w_log_info("[WLS Worker] 退出原因: {$effectiveExitReason}");
        WlsLogger::info_("优雅关闭: {$effectiveExitReason}");
    }
    
    // 停止接受新连接（关闭监听 socket；仅对有效 stream 调用 fclose，避免已关闭 resource 导致 TypeError）
    if (\is_resource($socket) && \get_resource_type($socket) === 'stream') {
        @\fclose($socket);
        \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
    }
    WlsLogger::info_("已停止接受新连接");
    
    // 停止服务器用短超时，热重载用长超时（与 Windows 一致）
    $waitTimeout = (\str_contains($reason, '热重载') || $reason === '') ? $gracefulShutdownTimeout : $stopShutdownTimeout;
    
    // 等待活跃请求完成
    if ($waitForRequests && !empty($connections)) {
        $waitStartMonotonicNs = \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicNowNs();
        $waitDeadlineMonotonicNs = \Weline\Server\Runtime\WorkerFiberContextTracker::deadlineAfterSeconds(
            (float)$waitTimeout,
            $waitStartMonotonicNs,
        );
        WlsLogger::info_("等待 " . \count($connections) . " 个活跃连接完成...");
        
        while (!empty($connections)
            && !\Weline\Server\Runtime\WorkerFiberContextTracker::deadlineReached($waitDeadlineMonotonicNs)
        ) {
            // 继续处理现有连接的数据
            $read = $connections;
            $write = [];
            $except = [];
            
            $changed = @\stream_select($read, $write, $except, 1, 0);
            if ($changed === false) {
                break;
            }
            
            foreach ($read as $conn) {
                $connId = \get_resource_id($conn);
                $data = @\fread($conn, 65535);
                
                if ($data === false || $data === '') {
                    // 连接已关闭
                    if (\is_resource($conn) && \get_resource_type($conn) === 'stream') {
                        @\fclose($conn);
                    }
                    unset($connections[$connId]);
                    unset($requestBuffers[$connId]);
                    unset($connectionLastActivity[$connId]);
                }
            }
            
            // 每秒检查一次
            if (!empty($connections)) {
                $remaining = \count($connections);
                $elapsed = (int)\floor(
                    \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicElapsedSeconds(
                        $waitStartMonotonicNs,
                    )
                );
                WlsLogger::info_("等待中... 剩余 {$remaining} 个连接，已等待 {$elapsed}s");
            }
        }
        
        $elapsed = (int)\floor(
            \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicElapsedSeconds(
                $waitStartMonotonicNs,
            )
        );
        if (!empty($connections)) {
            WlsLogger::warning_("超时 ({$elapsed}s)，强制关闭 " . \count($connections) . " 个连接");
        } else {
            WlsLogger::info_("所有连接已完成 ({$elapsed}s)");
        }
    }
    
    // 关闭剩余连接（仅对有效 stream 调用 fclose，避免已关闭 resource 导致 TypeError）
    foreach ($connections as $conn) {
        if (\is_resource($conn) && \get_resource_type($conn) === 'stream') {
            @\fclose($conn);
        }
    }
    
    // 清理连接相关数据
    $connections = [];
    $requestBuffers = [];
    $connectionLastActivity = [];
    
    // 刷新异步日志缓冲
    \Weline\Server\Service\AsyncLogger::flushAll();
    
    // 通知 Master 即将退出（IPC exited 消息）
    if ($ipcClient && $ipcClient->isConnected()) {
        $ipcClient->send(\Weline\Server\IPC\ControlMessage::exited(
            $ipcRole,
            \getmypid(),
            $port,
            $workerId,
        ));
        $ipcClient->flushPendingWrites(0.2);
        WlsLogger::info_("已发送 exited 消息给 Master");
    }
    
    // Master owns process-record cleanup; child exit must not block on shared
    // PID/name/port index locks.
    
    WlsLogger::info_("Worker 已退出");
    exit(0);
};

// 信号处理（热更新支持，仅 Linux/Mac）
// 注意：子进程不处理 SIGINT（Ctrl+C），由 Master 通过 IPC 广播 SHUTDOWN 通知退出
// Daemon 下向已关闭连接写数据会触发 SIGPIPE 导致进程退出，与 Nginx 一致忽略 SIGPIPE
if (\function_exists('pcntl_signal')) {
    if (\defined('SIGPIPE')) {
        \pcntl_signal(SIGPIPE, SIG_IGN);
    }
    \pcntl_signal(SIGINT, SIG_IGN);
    \pcntl_signal(SIGUSR1, function () use (&$shouldExit, &$ipcDraining, &$drainStartTime, &$socket, $logReload) {
        // 收到重载信号，标记优雅退出（Master 会重新启动新进程加载新代码）
        $shouldExit = true;
        $ipcDraining = true;
        $drainStartTime = \hrtime(true) / 1_000_000_000;
        // 关键修复：reload 时不立即关闭 socket，继续接受新连接并快速响应
        // 这样可以避免连接在内核队列中自旋等待，直到新 Worker 启动
        $logReload('SIGUSR1');
    });
    
    \pcntl_signal(SIGTERM, function () use ($gracefulExit) {
        $gracefulExit('收到 SIGTERM 信号');
    });
}

// Master 感知通过 IPC 控制通道（TCP 连接断开 = Master 死亡/重启，无需文件轮询）

// 连续错误计数器（Workerman 模式：避免单次错误导致进程退出）
$consecutiveErrors = 0;
$maxConsecutiveErrors = 100; // 连续 100 次错误才考虑重启（给予足够的恢复机会）

// 进入事件循环后向 Master 上报一次（IPC 重连后会再次上报）
$workerLoopStartedSent = false;
$sharedRuntimeConnectionWarmupStarted = false;
$sharedRuntimeConnectionWarmupNotBefore = wlsWorkerMonotonicNow()
    + 0.10
    + ((($workerId * 53) % 700) / 1000);
$deferredWorkerBootstrapWarmupStarted = false;
$deferredWorkerBootstrapWarmupNotBefore = wlsWorkerDeferredWarmupNotBefore(
    wlsWorkerMonotonicNow(),
    $workerId,
);
$deferredWorkerBootstrapLoopCompleted = false;
$processL1HydrateFiber = null;
$attackLogNextFlushCheckAt = 0.0;

/**
 * 后台预热 Fiber 收尾：归还「本 Fiber owner」的空闲数据库连接。
 *
 * WLS 的后台 Fiber（shared-state 预热 / deferred warmup / keep-warm / L1 hydrate）
 * 会把连接带到下一次调度；不逐轮归还会让它以 fiber owner 形式长期占住池位
 * （实测单 worker held>429s、leases 不变）。该 API 只结算当前 owner，并跳过活跃事务。
 */
function wlsReleaseFiberDbOwner(string $tag): void
{
    if (!\class_exists(\Weline\Framework\Database\Connection\Pool\ConnectionPool::class)) {
        return;
    }
    try {
        $released = \Weline\Framework\Database\Connection\Pool\ConnectionPool::releaseCurrentOwnerIdleConnections();
        if ($released > 0) {
            WlsLogger::info_('[ConnectionPool] fiber owner released connections=' . $released . ' tag=' . $tag);
        }
    } catch (\Throwable $e) {
        WlsLogger::error_('[ConnectionPool] fiber owner release failed tag=' . $tag . ': ' . $e->getMessage());
    }
}

// 主上下文（process owner）在 bootstrap / 延迟预热 / 周期性后台任务里取到的连接，
// 请求阶段（Fiber owner）复用不到，会变成每 worker 每池一条常驻空转连接。
// 事件循环里首轮立即结算，之后每 30 秒再结算一次（延迟任务可能重新取连接）。
$dbPoolProcessSettleNextAt = 0.0;

// 事件循环（Workerman 模式：外层 try-catch 防止意外退出）
while (true) {
    try {
    if (\class_exists(\Weline\Framework\Database\Connection\Pool\ConnectionPool::class)) {
        $loopNowMonotonic = wlsWorkerMonotonicNow();
        if ($loopNowMonotonic >= $dbPoolProcessSettleNextAt) {
            $dbPoolProcessSettleNextAt = $loopNowMonotonic + 30.0;
            try {
                $settled = \Weline\Framework\Database\Connection\Pool\ConnectionPool::releaseProcessOwnerConnections();
                if ($settled > 0) {
                    WlsLogger::info_('[ConnectionPool] settled process-owner connections=' . $settled
                        . ' worker=' . $workerId);
                }
            } catch (\Throwable $e) {
                WlsLogger::error_('[ConnectionPool] process-owner settle failed: ' . $e->getMessage());
            }
        }
    }
    wlsResetLongRunningExecutionLimit();
    wlsDrainPendingFiberRetirements();
    wlsPruneHttpContinueState($http1ContinueSent, $connections);
    if (\function_exists('pcntl_signal_dispatch')) {
        \pcntl_signal_dispatch();
    }

    // Worker 主循环计数
    if (!isset($workerLoopCount)) {
        $workerLoopCount = 0;
    }
    $workerLoopCount++;
    $workerLoopHeartbeatNow = wlsWorkerMonotonicNow();
    if (
        \Weline\Server\Service\MainLoopUnblockedLogConfig::shouldEmit($workerLoopCount, $mainLoopUnblockedLogEvery)
        || \Weline\Server\Service\MainLoopUnblockedLogConfig::shouldEmitByInterval(
            $workerLoopHeartbeatNow,
            $lastMainLoopUnblockedLogAt,
            $mainLoopUnblockedLogIntervalSec
        )
    ) {
        $lastMainLoopUnblockedLogAt = $workerLoopHeartbeatNow;
        WlsLogger::info_("[Worker] 主循环未被阻塞 #{$workerLoopCount}");
        // Preserve the legacy mojibake line in a dead branch to avoid risky re-encoding of this script.
        if (false) {
        WlsLogger::info_("[Worker] 循环未被阻塞 #{$workerLoopCount} #{$workerLoopCount}");
        }
    }

    // Loop-layer memory autonomy (same as worker_ssl): shed while peers may be busy.
    if (($workerLoopCount % 8) === 0) {
        try {
            \Weline\Server\Service\WorkerResponseMemoryGuard::compactForNewRequestHeadroom(false);
        } catch (\Throwable) {
        }
    }

    // 定期刷新日志缓冲区（避免日志堆积）
    WlsLogger::flush_(false);
    $workerTelemetryReporter->tick($ipcClient);
    if ($workerLoopHeartbeatNow >= $attackLogNextFlushCheckAt) {
        $attackLogNextFlushCheckAt = $workerLoopHeartbeatNow + 0.25;
        if ($activeRequests <= 0 && $writeBuffers === []) {
            \Weline\Server\Service\AttackLogService::flushIfDue();
        }
    }

    $connectionAcceptGates = \Weline\Server\Security\ConnectionAcceptGatePool::instanceOrNull();
    if ($connectionAcceptGates !== null) {
        foreach ($connectionAcceptGates->sweep() as $directive) {
            $gateConnId = (int)$directive->connectionId;
            $gateConn = $connections[$gateConnId] ?? null;
            if (\is_resource($gateConn)) {
                @\fclose($gateConn);
            }
            unset(
                $connections[$gateConnId],
                $requestBuffers[$gateConnId],
                $connectionLastActivity[$gateConnId],
                $requestLogged[$gateConnId],
                $connectionPeerIps[$gateConnId],
                $writeBuffers[$gateConnId],
                $writableConnections[$gateConnId],
                $pendingClose[$gateConnId]
            );
        }
        $connectionAcceptGates->reconcileMapsIfDue($connections);
    }

    $now = $workerLoopHeartbeatNow;

    if ($childMasterGuard->shouldExit()) {
        $leaseExitReason = $childMasterGuard->getLastExitReason();
        WlsLogger::warning_('[Worker] Master lease/PID 已失效，子进程自治退出: ' . $leaseExitReason);
        // Keep the concrete validateRunningLease reason in exit_reason so
        // startup-trace / Master revive can distinguish stale heartbeat from
        // flaky Darwin managed-name probes.
        $gracefulExit(
            $leaseExitReason !== ''
                ? ('Master lease/PID 自治退出: ' . $leaseExitReason)
                : 'Master lease/PID 自治退出'
        );
    }

    // ========== 定时GC触发（防止内存泄漏） ==========
    // 每60秒触发一次主动GC，减少内存占用
    if (!isset($lastGcTime)) {
        $lastGcTime = $now;
    }
    if ($now - $lastGcTime >= 60) {
        $lastGcTime = $now;
        $gcResult = wlsCompactWorkerMemoryCaches('timer', $maxMemoryBytes, 0.70, 32 * 1024 * 1024);
        if ($gcResult['cycles'] > 0 || $gcResult['trimmed_bytes'] > 0) {
            WlsLogger::debug_("[GC] cycles={$gcResult['cycles']}, trimmed={$gcResult['trimmed_bytes']} bytes");
        }
    }

    // ========== 孤儿检测（IPC 优先） ==========
    if (!$childMasterGuard->isEnabled() && $orphanGuard->shouldExit(
        $masterPid,
        $ipcClient && $ipcClient->isConnected(),
        $ipcReceivedShutdown,
        $ipcSelfTag ?? 'Worker'
    )) {
        WlsLogger::warning_("Master PID {$masterPid} 已死亡，Worker 自行退出（孤儿保护）");
        $gracefulExit('孤儿检测：Master 已死亡');
    }
    
    // ========== IPC 控制通道处理 ==========
    // 如果初始连接失败，定期尝试与 Master 重新连接（自愈机制）
    if (isset($ipcReconnectDueTime) && wlsWorkerMonotonicNow() >= $ipcReconnectDueTime && $ipcReconnectAttempts < $ipcReconnectMaxAttempts) {
        $ipcReconnectAttempts++;
        
        WlsLogger::warning_("[IPC] 第 {$ipcReconnectAttempts}/{$ipcReconnectMaxAttempts} 次尝试与 Master 重新连接 (端口: {$controlPort})");
        $runReadyGateWorkerBootstrapWarmup();
        if ($kernel->connectAndRegister($controlPort)) {
            $ipcClient = $kernel->getClient();
            // A successful write is not yet an accepted generation. Preserve
            // the bounded attempt counter until Master confirms final READY.
            unset($ipcReconnectDueTime);
            $waitingForAck = !($ipcClient?->isReadyStateConfirmed() ?? false);
            WlsLogger::info_(
                $waitingForAck
                    ? "[IPC] 成功重新连接到 Master，已重新上报就绪状态，Master ACK 确认结果：等待中"
                    : "[IPC] 成功重新连接到 Master，已重新上报就绪状态，Master ACK 确认结果：成功"
            );
            $readySentTime = wlsWorkerMonotonicNow();
        } else {
            $nextRetryDelay = 5 + \min($ipcReconnectAttempts, 10);
            $ipcReconnectDueTime = wlsWorkerMonotonicNow() + $nextRetryDelay;
        }
    }

    if (\Weline\Server\Service\Runtime\WorkerIpcReconnectPolicy::scheduledReconnectExhausted(
        isset($ipcReconnectDueTime),
        (int)($ipcReconnectAttempts ?? 0),
        (int)($ipcReconnectMaxAttempts ?? 0),
    )) {
        WlsLogger::error_(
            '[IPC] 与 Master 的计划重连次数已耗尽，关闭监听并退出，交由当前代际 Master 重新拉起'
        );
        unset($ipcReconnectDueTime, $ipcReconnectAttempts, $ipcReconnectMaxAttempts);
        $shouldExit = true;
        $ipcDraining = true;
        $maxDrainTime = 1;
        $drainStartTime = (\hrtime(true) / 1_000_000_000) - $maxDrainTime;
        if ($socket && \is_resource($socket)) {
            @\fclose($socket);
            $socket = null;
            \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
        }
    }

    if (\Weline\Server\Service\Runtime\WorkerIpcReconnectPolicy::shouldScheduleReconnect(
        $ipcClient !== null,
        $ipcClient?->isConnected() ?? false,
        $ipcReceivedShutdown || $shouldExit,
        isset($ipcReconnectDueTime),
    )) {
        $ipcReconnectAttempts = (int)($ipcReconnectAttempts ?? 0);
        $ipcReconnectMaxAttempts = (int)($ipcReconnectMaxAttempts ?? 0);
        if ($ipcReconnectMaxAttempts <= 0) {
            $ipcReconnectMaxAttempts = $isGatewayJoinBackend ? 3 : 30;
        }
        $ipcReconnectDueTime = wlsWorkerMonotonicNow() + 1.0;
    }
    if ($ipcClient && !$ipcClient->isConnected()) {
        $workerLoopStartedSent = false;
    }
    if ($ipcClient && $ipcClient->isConnected() && !$waitingForAck && !$workerLoopStartedSent) {
        $ipcClient->sendWorkerLoopStarted($workerId, $port, (int) \getmypid());
        $workerLoopStartedSent = true;
    }

    if (!$sharedRuntimeConnectionWarmupStarted
        && !$isMaintenanceWorker
        && isset($sessionHost, $sessionPort, $memoryHost, $memoryPort)
        && $workerLoopStartedSent
        && !$ipcReceivedShutdown
        && wlsWorkerMonotonicNow() >= $sharedRuntimeConnectionWarmupNotBefore
    ) {
        $sharedRuntimeConnectionWarmupStarted = true;
        $fiberScheduler->registerFiber();
        $sharedRuntimeConnectionWarmupFiber = new \Fiber(static function () use (
            $workerId,
            $instanceName,
            $sessionHost,
            $sessionPort,
            $sessionTokenFileName,
            $memoryHost,
            $memoryPort,
            $memoryTokenFileName,
            $fiberScheduler
        ): void {
            $self = \Fiber::getCurrent();
            try {
                WlsLogger::info_("[ConnectionPoolWarmup] async shared-state prewarm start worker={$workerId}");
                $stats = \Weline\Server\Service\SharedRuntimeConnectionWarmup::warmWorkerPools($workerId, $instanceName, [
                    'session' => [
                        'host' => $sessionHost,
                        'port' => $sessionPort,
                        'token_file_name' => $sessionTokenFileName,
                    ],
                    'memory' => [
                        'host' => $memoryHost,
                        'port' => $memoryPort,
                        'token_file_name' => $memoryTokenFileName,
                    ],
                ]);
                WlsLogger::info_('[ConnectionPoolWarmup] async shared-state prewarm done worker=' . $workerId . ' stats=' . \json_encode($stats, JSON_UNESCAPED_SLASHES));
            } catch (\Throwable $e) {
                WlsLogger::warning_("[ConnectionPoolWarmup] async shared-state prewarm failed worker={$workerId}: " . $e->getMessage());
            } finally {
                wlsReleaseFiberDbOwner('shared-runtime-prewarm');
                if ($self instanceof \Fiber) {
                    \Weline\Framework\Manager\ObjectManager::clearRequestScopeForFiber($self);
                }
                $fiberScheduler->unregisterFiber();
            }
        });
        try {
            $sharedRuntimeConnectionWarmupFiber->start();
        } catch (\Throwable $e) {
            $fiberScheduler->unregisterFiber();
            WlsLogger::warning_("[ConnectionPoolWarmup] async shared-state prewarm start failed worker={$workerId}: " . $e->getMessage());
        }
    }

    // ========== Deferred worker bootstrap warmup ==========
    if ($runtime instanceof \Weline\Server\Runtime\WlsRuntime
        && wlsWorkerDeferredWarmupMayStart(
            $deferredWorkerBootstrapWarmupStarted,
            $workerLoopStartedSent,
            $ipcReceivedShutdown,
            $deferredWorkerBootstrapLoopCompleted,
            wlsWorkerHasPendingRequestWork($activeRequests, $requestBuffers, $writeBuffers, null),
            wlsWorkerListenerHasPendingConnection($socket),
        )
        && wlsWorkerMonotonicNow() >= $deferredWorkerBootstrapWarmupNotBefore
    ) {
        $deferredWorkerBootstrapWarmupStarted = true;
        $warmupIpcClient = $ipcClient;
        $fiberScheduler->registerFiber();
        $deferredWarmupFiber = new \Fiber(static function () use ($runtime, $workerId, $fiberScheduler, $warmupIpcClient): void {
            $self = \Fiber::getCurrent();
            $warmupLog = static function (string $message, string $level = 'INFO') use ($workerId, $warmupIpcClient): void {
                if ($warmupIpcClient !== null && $warmupIpcClient->isConnected()) {
                    $warmupIpcClient->sendLogLine("[WorkerWarmup] Worker{$workerId} {$message}" . PHP_EOL, $level, "Worker#{$workerId}");
                }
            };
            try {
                $warmupLog('warmup_started');
                WlsLogger::info_("[WorkerWarmup] deferred bootstrap warmup start worker={$workerId}");
                $runtime->runDeferredWorkerBootstrapWarmup();
                WlsLogger::info_("[WorkerWarmup] deferred bootstrap warmup done worker={$workerId}");
                $warmupLog('warmup_success');
                // Immediately refresh Master homepage_fpc after deferred adopt
                // (do not wait for the next periodic status_report tick).
                if ($warmupIpcClient !== null && $warmupIpcClient->isConnected()) {
                    $homepageFields = \Weline\Server\Service\Runtime\WorkerReadinessState::statusReportHomepageFields();
                    if ((int)($homepageFields['homepage_fpc_hit'] ?? 0) === 1) {
                        $warmupIpcClient->send(
                            \Weline\Server\IPC\ControlMessage::statusReport(
                                0,
                                \memory_get_usage(true),
                                0,
                                $homepageFields
                            ),
                            false
                        );
                    }
                }
            } catch (\Throwable $e) {
                WlsLogger::warning_("[WorkerWarmup] deferred bootstrap warmup failed worker={$workerId}: " . $e->getMessage());
                $warmupLog('warmup_failed', 'WARNING');
            } finally {
                wlsReleaseFiberDbOwner('deferred-bootstrap-warmup');
                if ($self instanceof \Fiber) {
                    \Weline\Framework\Manager\ObjectManager::clearRequestScopeForFiber($self);
                }
                $fiberScheduler->unregisterFiber();
            }
        });
        try {
            $deferredWarmupFiber->start();
        } catch (\Throwable $e) {
            $fiberScheduler->unregisterFiber();
            WlsLogger::warning_("[WorkerWarmup] deferred bootstrap warmup start failed worker={$workerId}: " . $e->getMessage());
        }
    }

    // ========== Homepage keep-warm / Process L1 Hydrate (idle, low priority) ==========
    foreach ([
        'processL1HydrateFiber',
        'deferredWarmupFiber',
        'sharedRuntimeConnectionWarmupFiber',
    ] as $bgFiberVar) {
        $bgFiber = ${$bgFiberVar} ?? null;
        if ($bgFiber instanceof \Fiber && $bgFiber->isTerminated()) {
            \Weline\Framework\Runtime\FiberTeardown::release($bgFiber);
            ${$bgFiberVar} = null;
        }
    }
    $homepageMemoryPressure = $maxMemoryBytes > 0
        && \memory_get_usage(true) >= (int)($maxMemoryBytes * 0.70);
    if (\Weline\Server\Service\Memory\WorkerHostPressureApplier::shouldSkipKeepWarm()) {
        $homepageMemoryPressure = true;
    }
    // Layer B hydrate is Shared→Process only; must retry while deferred even if
    // the public application gate is closed (maintenance / policy). Keep-warm
    // stays gated; hydrate must not wait for public traffic.
    if ($runtime instanceof \Weline\Server\Runtime\WlsRuntime
        && $workerLoopStartedSent
        && !$isMaintenanceWorker
        && !$ipcReceivedShutdown
        && $processL1HydrateFiber === null
        && !wlsWorkerHasPendingRequestWork($activeRequests, $requestBuffers, $writeBuffers, null)
        && $runtime->shouldScheduleProcessL1Hydrate($activeRequests, $ipcDraining, $homepageMemoryPressure)
    ) {
        $fiberScheduler->registerFiber();
        $processL1HydrateFiber = new \Fiber(static function () use ($runtime, $fiberScheduler, $ipcClient): void {
            $self = \Fiber::getCurrent();
            try {
                $result = $runtime->runProcessL1HydrateCycle();
                if ((bool)($result['homepage_ok'] ?? false)
                    && $ipcClient !== null
                    && $ipcClient->isConnected()
                ) {
                    $homepageFields = \Weline\Server\Service\Runtime\WorkerReadinessState::statusReportHomepageFields();
                    if ((int)($homepageFields['homepage_fpc_hit'] ?? 0) === 1) {
                        $ipcClient->send(
                            \Weline\Server\IPC\ControlMessage::statusReport(
                                0,
                                \memory_get_usage(true),
                                0,
                                $homepageFields
                            ),
                            false
                        );
                    }
                }
            } finally {
                wlsReleaseFiberDbOwner('process-l1-hydrate');
                if ($self instanceof \Fiber) {
                    \Weline\Framework\Manager\ObjectManager::clearRequestScopeForFiber($self);
                }
                $fiberScheduler->unregisterFiber();
            }
        });
        try {
            $processL1HydrateFiber->start();
        } catch (\Throwable $e) {
            $fiberScheduler->unregisterFiber();
            $processL1HydrateFiber = null;
            WlsLogger::warning_('[WorkerWarmup] process-l1-hydrate start failed: ' . $e->getMessage());
        }
    }

    // Partial/preconnected input will observe maintenance before dispatch and
    // must not hold the control barrier. Only dispatched request Fibers and
    // response bytes already being flushed delay the ACK.
    $maintenanceRequestWorkDrained = $activeFibers === [] && $activeRequests === 0;
    if ($maintenanceRequestWorkDrained) {
        foreach ($writeBuffers as $maintenanceWriteBuffer) {
            if (\is_string($maintenanceWriteBuffer) && $maintenanceWriteBuffer !== '') {
                $maintenanceRequestWorkDrained = false;
                break;
            }
        }
    }
    $maintenanceAckRequestId = $maintenanceDrainState->nextAcknowledgement($maintenanceRequestWorkDrained);
    if ($maintenanceAckRequestId !== null
        && $ipcClient !== null
        && $ipcClient->isConnected()
        && $ipcClient->send(\Weline\Server\IPC\ControlMessage::encode([
            'type' => \Weline\Server\IPC\ControlMessage::TYPE_MAINTENANCE_MODE_ACK,
            'request_id' => $maintenanceAckRequestId,
            'worker_id' => $workerId,
        ]))
    ) {
        $maintenanceDrainState->markAcknowledged($maintenanceAckRequestId);
        WlsLogger::info_(
            '维护排水已完成，已上报 Master ACK request_id=' . $maintenanceAckRequestId
        );
    }

    // ========== ACK wait timeout check ==========
    if ($waitingForAck && $ipcClient && $ipcClient->isConnected()) {
        $ackElapsed = wlsWorkerMonotonicNow() - $readySentTime;
        if ($ackElapsed >= $ackTimeout) {
            $ackRetryCount++;
            // 直到收到闭环确认前持续重发 ready（不中断）
            WlsLogger::warning_("Master ACK 确认结果：超时未确认（{$ackElapsed}s），第 {$ackRetryCount} 次重发 ready...");
            $ipcClient->sendReady($ipcRole, $workerId, $port, $orchestratorEpoch, $orchestratorLaunchId);
            $readySentTime = wlsWorkerMonotonicNow();
        }
    }

    // ========== 连接延迟策略 ==========
    // Worker 不在主循环中进行 Session/Memory 连接
    // 所有连接由框架按需在首次使用时自动建立（Lazy Initialization）
    
    // 检查是否需要优雅退出（排水模式）
    if ($shouldExit) {
        if ($ipcDraining) {
            // DRAIN 先关闭 listener，但已 accept 连接（包括 SSE/WebSocket）
            // 必须留在事件循环中，直到自然结束或 hard deadline。
            $drainDeadlines = \Weline\Server\IPC\ControlMessage::drainDeadlines((float)$maxDrainTime);
            $drainNow = \hrtime(true) / 1_000_000_000;
            $drainElapsed = $drainStartTime > 0.0 ? \max(0.0, $drainNow - $drainStartTime) : 0.0;
            if ($drainElapsed >= $drainDeadlines['soft']) {
                foreach ($longLivedConnections as $drainConnectionId => &$drainConnectionState) {
                    if (!wlsHttpIsActiveWebSocketConnection($drainConnectionState)
                        || !isset($connections[$drainConnectionId])
                        || !\is_resource($connections[$drainConnectionId])
                    ) {
                        continue;
                    }
                    $closeResult = \Weline\Server\IPC\ControlMessage::webSocketInitiateServerClose(
                        (array)($drainConnectionState['websocket_state'] ?? []),
                        1001,
                    );
                    $drainConnectionState['websocket_state'] = $closeResult['state'];
                    if ($closeResult['outbound'] !== []) {
                        $writeBuffers[$drainConnectionId] = ($writeBuffers[$drainConnectionId] ?? '')
                            . \implode('', $closeResult['outbound']);
                        $writableConnections[$drainConnectionId] = $connections[$drainConnectionId];
                    }
                    if (($closeResult['close_transport'] ?? false) === true) {
                        $pendingClose[$drainConnectionId] = true;
                    }
                }
                unset($drainConnectionState);
            }
            $drainCounters = wlsDrainConnectionCounters($longLivedConnections);
            $pendingApplicationWork = \count($activeFibers);
            foreach ($writeBuffers as $drainWriteBuffer) {
                if (\is_string($drainWriteBuffer) && $drainWriteBuffer !== '') {
                    ++$pendingApplicationWork;
                }
            }
            $bufferedRequestConnections = 0;
            foreach ($requestBuffers as $drainRequestBuffer) {
                if (\is_string($drainRequestBuffer) && $drainRequestBuffer !== '') {
                    ++$bufferedRequestConnections;
                    ++$pendingApplicationWork;
                }
            }
            $drainObserved = [
                'connections' => \count($connections),
                'active_requests' => $activeRequests,
                'long_lived_connections' => $drainCounters['long_lived_connections'],
                'sse_connections' => $drainCounters['sse_connections'],
                'websocket_connections' => $drainCounters['websocket_connections'],
                'http2_connections' => 0,
            ];
            $drainAction = \Weline\Server\IPC\ControlMessage::drainLifecycleDecision(
                elapsedSeconds: $drainElapsed,
                softDeadlineSeconds: $drainDeadlines['soft'],
                hardDeadlineSeconds: $drainDeadlines['hard'],
                connectionCount: \count($connections),
                activeRequests: $activeRequests,
                pendingApplicationWork: $pendingApplicationWork,
                longLivedConnections: $drainCounters['long_lived_connections'],
                http2Connections: 0,
            );

            if ($drainAction === \Weline\Server\IPC\ControlMessage::DRAIN_ACTION_COMPLETE) {
                if ($plannedExitReason === '') {
                    $plannedExitReason = $ipcReceivedShutdown
                        ? "shutdown_command:worker={$workerId}"
                        : "drain_or_reload:worker={$workerId}";
                }
                $sendExitReasonToMaster($plannedExitReason);
                if ($ipcClient && $ipcClient->isConnected()) {
                    $ipcClient->send(\Weline\Server\IPC\ControlMessage::drainingComplete(
                        workerId: $workerId,
                        port: $port,
                        reason: $plannedExitReason,
                        drainReport: \Weline\Server\IPC\ControlMessage::drainCompletionReport(
                            outcome: \Weline\Server\IPC\ControlMessage::DRAIN_OUTCOME_NATURAL,
                            elapsedSeconds: $drainElapsed,
                            softDeadlineSeconds: $drainDeadlines['soft'],
                            hardDeadlineSeconds: $drainDeadlines['hard'],
                            observed: $drainObserved,
                        ),
                    ));
                    $ipcClient->flushPendingWrites(0.2);
                }
                WlsLogger::info_("排水完成（{$drainElapsed}秒），Worker 退出");
                // 排水完成后主动关池：让 PG backend 随 reload 及时释放，而不是等进程退出，
                // 避免热重载窗口内新旧 Worker 连接数叠加。
                if (\class_exists(\Weline\Framework\Database\Connection\Pool\ConnectionPool::class)) {
                    try {
                        // BUG-87 定论：健康排水的 pool 计数是性能遥测，恒归 INFO。
                        // verbose 关（fileEnabled=false）时 INFO 在 WlsLogger 早期返回、
                        // 零输出零成本——这是正确行为：drain 生命周期的外部取证已由
                        // IPC drainReport（master last_drain_report meta）与
                        // traceStartup child_exit_reason 持久行覆盖，真故障信号是
                        // closePool 失败的 WARNING。ERROR 冒充数据只会以 355 行/天
                        // 淹没 error-*.log 里的真错误。遥测并入 IPC drainReport 的
                        // 架构方向已否决：validateDataPlaneDrainReport 严格校验顶层键
                        // 与 observed 精确键集，滚动重载窗口内新 worker 向旧 master
                        // 发扩展 schema 会被拒收 draining_complete（reload 卡死回归）。
                        $drainMetricsLine = '[ConnectionPool] drain metrics worker=' . $workerId . ' '
                            . \json_encode(\Weline\Framework\Database\Connection\Pool\ConnectionPool::getMetrics(), JSON_UNESCAPED_SLASHES);
                        WlsLogger::info_($drainMetricsLine);
                        \Weline\Framework\Database\Connection\Pool\ConnectionPool::closePool();
                    } catch (\Throwable $e) {
                        WlsLogger::warning_('[ConnectionPool] drain closePool failed: ' . $e->getMessage());
                    }
                }
                $gracefulExit($ipcReceivedShutdown ? 'shutdown命令' : '热重载');
            }

            if ($drainAction === \Weline\Server\IPC\ControlMessage::DRAIN_ACTION_CLOSE_IDLE) {
                $remaining = \count($connections);
                foreach ($connections as $cconn) {
                    if (\is_resource($cconn)) {
                        @\fclose($cconn);
                    }
                }
                $connections = [];
                $requestBuffers = [];
                $connectionLastActivity = [];
                $requestLogged = [];
                $writeBuffers = [];
                $writableConnections = [];
                $writeZeroProgress = [];
                $pendingClose = [];
                $longLivedConnections = [];
                $activeFibers = [];
                if ($plannedExitReason === '') {
                    $plannedExitReason = $ipcReceivedShutdown
                        ? "shutdown_command_idle_cleanup:worker={$workerId},remaining={$remaining}"
                        : "drain_or_reload_idle_cleanup:worker={$workerId},remaining={$remaining}";
                }
                $sendExitReasonToMaster($plannedExitReason);
                if ($ipcClient && $ipcClient->isConnected()) {
                    $ipcClient->send(\Weline\Server\IPC\ControlMessage::drainingComplete(
                        workerId: $workerId,
                        port: $port,
                        reason: $plannedExitReason,
                        drainReport: \Weline\Server\IPC\ControlMessage::drainCompletionReport(
                            outcome: \Weline\Server\IPC\ControlMessage::DRAIN_OUTCOME_IDLE_CLEANUP,
                            elapsedSeconds: $drainElapsed,
                            softDeadlineSeconds: $drainDeadlines['soft'],
                            hardDeadlineSeconds: $drainDeadlines['hard'],
                            observed: $drainObserved,
                            terminated: ['connections' => $remaining],
                        ),
                    ));
                    $ipcClient->flushPendingWrites(0.2);
                }
                $gracefulExit($ipcReceivedShutdown ? 'shutdown命令' : '热重载（空闲连接清理）');
            }

            if ($drainAction === \Weline\Server\IPC\ControlMessage::DRAIN_ACTION_FORCE) {
                $terminatedLongLived = [];
                foreach ($longLivedConnections as $longLivedConnectionId => $longLivedState) {
                    if ((isset($connections[$longLivedConnectionId])
                            && \is_resource($connections[$longLivedConnectionId]))
                        || \array_key_exists($longLivedConnectionId, $activeFibers)
                    ) {
                        $terminatedLongLived[$longLivedConnectionId] = $longLivedState;
                    }
                }
                $terminatedDrainCounters = wlsDrainConnectionCounters($terminatedLongLived);
                $terminatedConnections = 0;
                foreach ($connections as $cconn) {
                    if (\is_resource($cconn)) {
                        @\fclose($cconn);
                        ++$terminatedConnections;
                    }
                }
                $terminatedRequests = 0;
                foreach (\array_keys($activeFibers) as $fiberConnectionId) {
                    if (wlsCancelActiveFiberForHttpConnection(
                        $activeFibers,
                        (int)$fiberConnectionId,
                        $fiberScheduler,
                        $activeRequests,
                        $fiberResults,
                    )) {
                        ++$terminatedRequests;
                    }
                }
                $connections = [];
                $requestBuffers = [];
                $connectionLastActivity = [];
                $requestLogged = [];
                $writeBuffers = [];
                $writableConnections = [];
                $writeZeroProgress = [];
                $pendingClose = [];
                $longLivedConnections = [];
                $activeFibers = [];
                $plannedExitReason = $ipcReceivedShutdown
                    ? "shutdown_command_hard_deadline:worker={$workerId},remaining={$terminatedConnections}"
                    : "drain_or_reload_hard_deadline:worker={$workerId},remaining={$terminatedConnections}";
                $sendExitReasonToMaster($plannedExitReason);
                if ($ipcClient && $ipcClient->isConnected()) {
                    $ipcClient->send(\Weline\Server\IPC\ControlMessage::drainingComplete(
                        workerId: $workerId,
                        port: $port,
                        reason: $plannedExitReason,
                        drainReport: \Weline\Server\IPC\ControlMessage::drainCompletionReport(
                            outcome: \Weline\Server\IPC\ControlMessage::DRAIN_OUTCOME_FORCED,
                            elapsedSeconds: $drainElapsed,
                            softDeadlineSeconds: $drainDeadlines['soft'],
                            hardDeadlineSeconds: $drainDeadlines['hard'],
                            observed: $drainObserved,
                            terminated: [
                                'connections' => $terminatedConnections,
                                'active_requests' => $terminatedRequests,
                                'long_lived_connections' => $terminatedDrainCounters['long_lived_connections'],
                                'sse_connections' => $terminatedDrainCounters['sse_connections'],
                                'websocket_connections' => $terminatedDrainCounters['websocket_connections'],
                            ],
                        ),
                    ));
                    $ipcClient->flushPendingWrites(0.2);
                }
                WlsLogger::warning_(
                    '[WorkerDrain] phase=hard_deadline_force_close'
                    . ', elapsed_sec=' . $drainElapsed
                    . ', connections=' . $terminatedConnections
                    . ', active_requests=' . $terminatedRequests
                    . ', long_lived=' . $terminatedDrainCounters['long_lived_connections']
                );
                $gracefulExit($ipcReceivedShutdown ? 'shutdown命令（硬期限）' : '热重载（硬期限）');
            }

            static $lastDrainWaitLogAt = 0.0;
            if ($drainElapsed >= $drainDeadlines['soft'] && ($drainNow - $lastDrainWaitLogAt) >= 1.0) {
                WlsLogger::warning_(
                    '[WorkerDrain] phase=application_wait'
                    . ', elapsed_sec=' . $drainElapsed
                    . ', hard_deadline_sec=' . $drainDeadlines['hard']
                    . ', active=' . $activeRequests
                    . ', fibers=' . \count($activeFibers)
                    . ', request_buffers_nonempty=' . $bufferedRequestConnections
                    . ', long_lived=' . $drainCounters['long_lived_connections']
                );
                $lastDrainWaitLogAt = $drainNow;
            }
        } elseif (empty($connections)) {
            // 非排水模式退出（如 shutdown 命令）
            $gracefulExit($ipcReceivedShutdown ? 'shutdown命令' : '热重载');
        }
    }
    
    // Keep-Alive / 写停滞清理（与 worker_ssl 共用策略）：只关闭真正空闲的连接，
    // 在途请求按独立进度预算放行，不能在 45s 把仍在渲染的冷页面掐断。
    if ($now - $lastTimeoutCheck >= $connectionTimeoutCheckInterval) {
        $lastTimeoutCheck = $now;
        foreach ($connections as $connId => $conn) {
            $lastActivity = $connectionLastActivity[$connId] ?? $now;
            $idleTime = $now - $lastActivity;
            $hasBufferedData = isset($writeBuffers[$connId]) && $writeBuffers[$connId] !== '';
            $hasActiveRequestWork = isset($activeFibers[$connId])
                || ($requestBuffers[$connId] ?? '') !== ''
                || isset($longLivedConnections[$connId]);
            $idleAction = \Weline\Server\Service\WorkerConnectionIdlePolicy::decide(
                (float)$idleTime,
                (float)$keepAliveTimeout,
                (float)$responseWriteStallTimeout,
                $hasBufferedData,
                $hasActiveRequestWork && !$hasBufferedData,
                (float)$idleTime,
            );
            if ($idleAction === \Weline\Server\Service\WorkerConnectionIdlePolicy::ACTION_KEEP) {
                continue;
            }

            if ($idleAction === \Weline\Server\Service\WorkerConnectionIdlePolicy::ACTION_CLOSE_STALL) {
                WlsLogger::warning_(
                    'HTTP 连接写停滞/无进展，强制关闭以防浏览器永久 pending'
                    . " (connId: {$connId}, idle: " . \round($idleTime, 1)
                    . 's, buffered: ' . \strlen((string)($writeBuffers[$connId] ?? ''))
                    . ', active_request: ' . ($hasActiveRequestWork ? '1' : '0') . ')'
                );
            }

            @\fclose($conn);
            unset($connections[$connId]);
            unset($requestBuffers[$connId]);
            unset($connectionLastActivity[$connId]);
            unset($requestLogged[$connId]);
            unset($writeBuffers[$connId]);
            unset($writableConnections[$connId]);
            unset($pendingClose[$connId]);
            if (isset($longLivedConnections[$connId])) {
                unset($longLivedConnections[$connId]);
            }
            wlsCancelActiveFiberForHttpConnection(
                $activeFibers,
                $connId,
                $fiberScheduler,
                $activeRequests,
                $fiberResults
            );
        }
    }
    
    // 内存监控：检测内存使用是否超限，超限则优雅重启
    if ($now - $lastMemoryCheck >= $memoryCheckInterval) {
        $lastMemoryCheck = $now;
        $currentMemory = \memory_get_usage(true);
        $currentMemoryUsed = \memory_get_usage(false);
        $memoryPercent = $maxMemoryBytes > 0 ? $currentMemoryUsed / $maxMemoryBytes : 0.0;
        // 2026-11-11 memory headroom policy: the drain / restart bands are measured on
        // remaining headroom (limit − Zend-real), matching the admission gate.
        // D-FW-27b 阶段二：①斜率样本喂入环形窗（件套一见证+件套二自适应输入）；
        // ②drain/restart 带每 tick 动态重算——斜率倒排 max(静态带, slope×X)，
        // 退役时机从静态字节带改造为「按泄漏速度倒排死线」的时间语义。
        \Weline\Server\Service\WorkerResponseMemoryGuard::noteMemorySlopeSample($currentMemory, $currentMemoryUsed);
        $slopeEstimate = \Weline\Server\Service\WorkerResponseMemoryGuard::memorySlopeEstimate();
        $adaptiveDrainBytes = \Weline\Server\Service\WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit($maxMemoryBytes, $slopeEstimate['slope_real']);
        $adaptiveRestartBytes = \Weline\Server\Service\WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit($maxMemoryBytes, $slopeEstimate['slope_real']);
        $memoryDrainPercentThreshold = ($maxMemoryBytes > 0 && $adaptiveDrainBytes > 0)
            ? (float)(1.0 - ($adaptiveDrainBytes / $maxMemoryBytes))
            : $memoryDrainThreshold;
        $memoryRestartPercentThreshold = ($maxMemoryBytes > 0 && $adaptiveRestartBytes > 0)
            ? (float)(1.0 - ($adaptiveRestartBytes / $maxMemoryBytes))
            : $memoryDrainPercentThreshold;
        $memoryRealPercent = $maxMemoryBytes > 0 ? $currentMemory / $maxMemoryBytes : 0.0;
        // 准入死带自愈：余量低于 admission 阈且近期确实拒绝过 → 已无自愈可能，
        // 必须按退役处理（否则永久 503 且永远到不了 drain 带）。
        $memoryAdmissionStall = \Weline\Server\Service\WorkerResponseMemoryGuard::shouldDrainForAdmissionStall($currentMemory);
        // D-FW-27b 阶段二件套三：闸内冻结——退役意向已发/DRAIN 在途等待/排水中三态任一时，
        // 整体跳过本轮 drain/restart 评估。worker 已判死，real 涨到哪都不再改变退役决策，
        // restart 升级在语义上无对象（缺陷③病根：升级 DRAIN 坍缩在途优雅窗）。
        // compact 保留——在途归零受益于内存回落，翻牌期 overflow 防线需要它。
        // 注：zend_mm_ratchet/fiber_output_buffer_overflow 通道的退役意向只写
        // $GLOBALS['wlsWorkerRecycleIntentReason']（wlsHttpDrainAfterResponseIfRequested
        // 无本地变量访问权）——冻结判定必须并查 global，否则该通道 await-master 窗内
        // restart 升级评估漏冻结（设计「意向已发」语义覆盖两通道汇流）。
        $memoryGateFrozen = $memoryRecycleIntentReason !== ''
            || (string)($GLOBALS['wlsWorkerRecycleIntentReason'] ?? '') !== ''
            || $memoryDrainDrainRequested
            || $shouldExit
            || $ipcDraining;
        if ($memoryGateFrozen && $memoryRealPercent >= $memoryDrainPercentThreshold) {
            // 冻结期超阈仍执行 compact（在途请求的 overflow 防线），但不评估退役。
            if (($now - $memoryGateFrozenLoggedAt) >= 60.0) {
                $memoryGateFrozenLoggedAt = $now;
                WlsLogger::debug_('memory gate frozen (retirement in flight); compact-only tick'
                    . ', intent=' . ($memoryRecycleIntentReason !== '' ? '1' : '0')
                    . ', drain_requested=' . ($memoryDrainDrainRequested ? '1' : '0')
                    . ', draining=' . (($shouldExit || $ipcDraining) ? '1' : '0'));
            }
            wlsCompactWorkerMemoryCaches('frozen_retirement', $maxMemoryBytes, 0.0, 0, true);
            $currentMemory = \memory_get_usage(true);
            $currentMemoryUsed = \memory_get_usage(false);
            $memoryRealPercent = $maxMemoryBytes > 0 ? $currentMemory / $maxMemoryBytes : 0.0;
        }
        if ($memoryRealPercent < $memoryDrainPercentThreshold && !$memoryAdmissionStall) {
            // 压力已回落（compact 见效或请求结束）：清掉忙态暂缓起点，
            // 避免下次超阈时立刻命中 defer_ceiling 提前回收。
            $pendingMemoryDrainSince = 0.0;
        }

        if (!$memoryGateFrozen && ($memoryRealPercent >= $memoryDrainPercentThreshold || $memoryAdmissionStall)) {
            $beforeMb = \round($currentMemoryUsed / 1024 / 1024, 1);
            $beforeAllocatedMb = \round($currentMemory / 1024 / 1024, 1);
            $compaction = wlsCompactWorkerMemoryCaches('drain_threshold', $maxMemoryBytes, 0.0, 0, true);
            $currentMemory = \memory_get_usage(true);
            $currentMemoryUsed = \memory_get_usage(false);
            $memoryPercent = $maxMemoryBytes > 0 ? $currentMemoryUsed / $maxMemoryBytes : 0.0;
            $memoryRealPercent = $maxMemoryBytes > 0 ? $currentMemory / $maxMemoryBytes : 0.0;
            $afterMb = \round($currentMemoryUsed / 1024 / 1024, 1);
            $afterAllocatedMb = \round($currentMemory / 1024 / 1024, 1);
            $memoryAdmissionStall = \Weline\Server\Service\WorkerResponseMemoryGuard::shouldDrainForAdmissionStall($currentMemory);
            if ($memoryRealPercent < $memoryDrainPercentThreshold && !$memoryAdmissionStall) {
                // compact 已把压力压回阈值下：清掉忙态暂缓起点。
                $pendingMemoryDrainSince = 0.0;
            }

            if ($memoryRealPercent >= $memoryDrainPercentThreshold || $memoryAdmissionStall) {
                $memoryDrainBusy = wlsWorkerHasPendingRequestWork(
                    $activeRequests,
                    $requestBuffers,
                    $writeBuffers,
                    null,
                ) || $activeFibers !== [];
                $memoryDrainForceRatio = (float)($memoryRecyclePolicy['force_ratio'] ?? 0.97);
                $memoryDrainDeferMaxSec = (float)($memoryRecyclePolicy['recycle_defer_max_sec'] ?? 20.0);
                $memoryDrainValve = ($memoryAdmissionStall && $memoryRealPercent < $memoryDrainPercentThreshold)
                    ? 'admission_stall'
                    : 'idle';
                $memoryDrainAllowed = !$memoryDrainBusy;
                // 2026-11-11 memory headroom policy: tighter band (remaining ≤ restart
                // headroom) schedules a Worker restart instead of waiting for drain.
                $memoryDrainExitReason = ($memoryRealPercent >= $memoryRestartPercentThreshold)
                    ? 'memory_pressure_restart'
                    : 'memory_pressure_drain';
                if (!$memoryDrainAllowed && $memoryRealPercent >= $memoryDrainForceRatio) {
                    $memoryDrainAllowed = true;
                    $memoryDrainValve = 'force_ratio';
                }
                if (!$memoryDrainAllowed && $memoryRealPercent >= $memoryRestartPercentThreshold) {
                    // Restart band (remaining ≤ restart headroom): too close to OOM to
                    // keep deferring; schedule the replacement now even if busy.
                    $memoryDrainAllowed = true;
                    $memoryDrainValve = 'restart_band';
                }
                if (!$memoryDrainAllowed) {
                    if ($pendingMemoryDrainSince <= 0.0) {
                        $pendingMemoryDrainSince = $now;
                    }
                    if (($now - $pendingMemoryDrainSince) >= $memoryDrainDeferMaxSec) {
                        // 时间安全阀：忙太久也必须回收，否则把截断 503 换成长尾 admission 503。
                        $memoryDrainAllowed = true;
                        $memoryDrainValve = 'defer_ceiling';
                    }
                }
                if (!$memoryDrainAllowed) {
                    // 绝不在在途响应期间截断：只记录，等下一个 tick 重判。
                    WlsLogger::warning_(
                        "Worker memory pressure deferred (busy) {$afterMb}MB used ({$afterAllocatedMb}MB allocated) after compact "
                        . ', active_requests=' . $activeRequests
                        . ', fibers=' . \count($activeFibers)
                        . ', deferred_sec=' . \round($now - $pendingMemoryDrainSince, 1)
                        . ', defer_ceiling_sec=' . $memoryDrainDeferMaxSec
                        . ', threshold=' . \round($memoryDrainPercentThreshold * 100, 1) . '%'
                    );
                } else {
                $pendingMemoryDrainSince = 0.0;
                WlsLogger::warning_(
                    "Worker memory pressure {$afterMb}MB used ({$afterAllocatedMb}MB allocated) after compact "
                    . "(before={$beforeMb}MB used, before_allocated={$beforeAllocatedMb}MB), "
                    . 'request Master planned recycle (keep listen until drain/timeout)'
                );
                $plannedExitReason = $memoryDrainExitReason
                    . ":worker={$workerId}"
                    . ",memory={$afterMb}MB"
                    . ",before={$beforeMb}MB"
                    . ",allocated={$afterAllocatedMb}MB"
                    . ",before_allocated={$beforeAllocatedMb}MB"
                    . ",limit={$wlsMemoryLimit}"
                    . ',threshold=' . \round($memoryDrainPercentThreshold * 100, 1) . '%'
                    . ",requests={$requestCount}"
                    . ',valve=' . $memoryDrainValve;
                $memoryRecycleIntentReason = $plannedExitReason;
                $GLOBALS['wlsWorkerRecycleIntentReason'] = $plannedExitReason;
                // D-FW-27b 阶段二：退役意向终生置位——从此 admission 恒拒新 fiber
                //（retirement_draining 队列语义），「drain 期禁新 admit」兜底保险。
                \Weline\Server\Service\WorkerResponseMemoryGuard::noteRetirementIntent();
                if ($ipcClient && $ipcClient->isConnected()) {
                    $sendExitReasonToMaster($plannedExitReason);
                    if ($plannedRecycleAwaitMasterUntil <= 0.0) {
                        $plannedRecycleAwaitMasterUntil = wlsWorkerMonotonicNow()
                            + (float)($memoryRecyclePolicy['await_master_sec'] ?? 30.0);
                    }
                } else {
                    $sendExitReasonToMaster($plannedExitReason);
                    $shouldExit = true;
                    $ipcDraining = true;
                    $drainStartTime = \hrtime(true) / 1_000_000_000;
                    $maxDrainTime = \min(
                        $maxDrainTime,
                        (int)\max(1.0, (float)($memoryRecyclePolicy['self_drain_sec'] ?? 30.0))
                    );
                    if ($socket && \is_resource($socket)) {
                        @\fclose($socket);
                        $socket = null;
                        \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                    }
                }
                }
            } elseif ($memoryPercent >= $memoryWarningThreshold) {
                WlsLogger::warning_(
                    "Worker memory high {$afterMb}MB used ({$afterAllocatedMb}MB allocated) after compact "
                    . "(before={$beforeMb}MB used, before_allocated={$beforeAllocatedMb}MB, cycles="
                    . (int)($compaction['cycles'] ?? 0) . ")"
                );
            }
        } elseif (!$memoryGateFrozen && $memoryPercent >= $memoryWarningThreshold) {
            // D-FW-27b 阶段二：冻结态跳过本支——退役周期内 high-memory warning
            // 每 tick 复读是噪音（设计口径「记 debug 不记 warning」）。
            WlsLogger::warning_(
                "Worker memory high: " . \round($currentMemoryUsed / 1024 / 1024, 1)
                . 'MB used (' . \round($currentMemory / 1024 / 1024, 1) . 'MB allocated)'
            );
        }

        // BUG-254：opcache SHM 棘轮饱和退役（与 worker_ssl.php 同型）。wasted 在
        // CLI 持久 worker 永不回收，SHM 又不计入 memory_get_usage——袋重写风暴
        // 可填死段而 worker 永不退役，i18n 准入地板合法拒载后译文静默降级。
        // free+wasted 双条件同时成立才判死（见 WorkerOpcacheShmGuard 头注）。
        if (!$memoryGateFrozen) {
            $shmGuard = \Weline\Server\Service\WorkerOpcacheShmGuard::evaluate();
            if ($shmGuard['pressure']) {
                $shmDrainBusy = wlsWorkerHasPendingRequestWork(
                    $activeRequests,
                    $requestBuffers,
                    $writeBuffers,
                    null,
                ) || $activeFibers !== [];
                $shmDrainAllowed = !$shmDrainBusy;
                if (!$shmDrainAllowed) {
                    if ($pendingMemoryDrainSince <= 0.0) {
                        $pendingMemoryDrainSince = $now;
                    }
                    if (($now - $pendingMemoryDrainSince) >= (float)($memoryRecyclePolicy['recycle_defer_max_sec'] ?? 20.0)) {
                        // 时间安全阀：SHM 棘轮只会恶化不会自愈，忙太久也必须回收。
                        $shmDrainAllowed = true;
                    } else {
                        WlsLogger::warning_(
                            'Worker opcache SHM pressure deferred (busy)'
                            . ', free=' . \round($shmGuard['free'] / 1048576, 1) . 'MB'
                            . ', wasted=' . \round($shmGuard['wasted'] / 1048576, 1) . 'MB'
                            . ', deferred_sec=' . \round($now - $pendingMemoryDrainSince, 1)
                        );
                    }
                }
                if ($shmDrainAllowed) {
                    $pendingMemoryDrainSince = 0.0;
                    $shmFreeMb = \round($shmGuard['free'] / 1048576, 1);
                    $shmWastedMb = \round($shmGuard['wasted'] / 1048576, 1);
                    $shmUsedMb = \round($shmGuard['used'] / 1048576, 1);
                    WlsLogger::warning_(
                        "Worker opcache SHM saturated: free={$shmFreeMb}MB wasted={$shmWastedMb}MB used={$shmUsedMb}MB"
                        . ', request Master planned recycle (ratchet unrecoverable in-process)'
                    );
                    $plannedExitReason = 'shm_pressure_restart'
                        . ":worker={$workerId}"
                        . ",shm_free={$shmFreeMb}MB"
                        . ",shm_wasted={$shmWastedMb}MB"
                        . ",shm_used={$shmUsedMb}MB"
                        . ",requests={$requestCount}";
                    $memoryRecycleIntentReason = $plannedExitReason;
                    $GLOBALS['wlsWorkerRecycleIntentReason'] = $plannedExitReason;
                    \Weline\Server\Service\WorkerResponseMemoryGuard::noteRetirementIntent();
                    if ($ipcClient && $ipcClient->isConnected()) {
                        $sendExitReasonToMaster($plannedExitReason);
                        if ($plannedRecycleAwaitMasterUntil <= 0.0) {
                            $plannedRecycleAwaitMasterUntil = wlsWorkerMonotonicNow()
                                + (float)($memoryRecyclePolicy['await_master_sec'] ?? 30.0);
                        }
                    } else {
                        $sendExitReasonToMaster($plannedExitReason);
                        $shouldExit = true;
                        $ipcDraining = true;
                        $drainStartTime = \hrtime(true) / 1_000_000_000;
                        $maxDrainTime = \min(
                            $maxDrainTime,
                            (int)\max(1.0, (float)($memoryRecyclePolicy['self_drain_sec'] ?? 30.0))
                        );
                        if ($socket && \is_resource($socket)) {
                            @\fclose($socket);
                            $socket = null;
                            \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
                        }
                    }
                }
            }
        }

        // 定期记录 Worker 状态到数据库
        if ($ipcClient && $ipcClient->isConnected()) {
            try {
                $ipcClient->send(\Weline\Server\IPC\ControlMessage::statusReport(
                    \count($connections),
                    $currentMemory,
                    $requestCount,
                    $buildWorkerRuntimeSnapshot('periodic_status')
                ), false);
            } catch (\Throwable) {
                // Runtime diagnostics are best-effort and must not affect traffic.
            }
        }

        try {
            \Weline\Server\Service\StatusLogService::logWorkerStatus([
                'instance' => $instanceName,
                'worker_id' => $workerId,
                'port' => $port,
                'pid' => \getmypid(),
                'connections' => \count($connections),
                'active_requests' => $activeRequests,
                'total_requests' => $requestCount,
                'memory_usage' => $currentMemory,
                'memory_peak' => \memory_get_peak_usage(true),
                'uptime' => \max(0, (int)\floor($now - $startTime)),
                'ssl' => false,
            ]);
        } catch (\Throwable $e) {
            // 忽略日志记录失败
        }
    }
    
    // 内存压力 DRAIN：监听已关（见 TYPE_DRAIN 分支），在途归零或等待上限到达后才起排水时钟。
    if ($memoryDrainDrainRequested
        && !$shouldExit
        && !$ipcDraining
    ) {
        $memoryDrainWaitElapsed = wlsWorkerMonotonicNow() - $memoryDrainDrainReceivedAt;
        // R1 修复（wls-rolling-drain 2026-12-08）：long-lived fiber（SSE/WebSocket/H2）
        // 在 idle 释放中无条件豁免、其连接可能半开永驻——若计入归零口径，排水钟永不启动。
        // 归零只认「非 long-lived 在途」；long-lived fiber 由 FORCE 路径统一收割。
        $nonLongLivedInflight = 0;
        foreach ($activeFibers as $afRow) {
            if (($afRow['is_long_lived'] ?? false) !== true) {
                ++$nonLongLivedInflight;
            }
        }
        if (($activeRequests === 0 && $nonLongLivedInflight === 0)
            || $memoryDrainWaitElapsed >= (float)($memoryRecyclePolicy['drain_wait_inflight_sec'] ?? 120.0)
        ) {
            $memoryDrainDrainRequested = false;
            $shouldExit = true;
            $ipcDraining = true;
            $drainStartTime = \hrtime(true) / 1_000_000_000;
            $maxDrainTime = \max(1, \min(300, $memoryDrainDrainTimeoutSec));
            WlsLogger::warning_(
                'memory-pressure drain started'
                . ', active_requests=' . $activeRequests
                . ', fibers=' . \count($activeFibers)
                . ', waited_sec=' . \round($memoryDrainWaitElapsed, 1)
                . ', hard_deadline_sec=' . $maxDrainTime
            );
        }
    }

    // Planned recycle intent timed out waiting for Master TYPE_DRAIN.
    // Rolling-drain A5（wls-rolling-drain 2026-12-08）：autonomous self-drain is
    // ONLY legitimate when master IPC is dead (master itself is gone — no
    // serialization is possible anyway). While IPC is alive the worker must
    // re-emit its intent and keep waiting: the 30s self-determination timeout
    // was the second root cause of concurrent drains (齐排) under synchronized
    // memory climb.
    if ($plannedRecycleAwaitMasterUntil > 0.0
        && !$shouldExit
        && !$ipcDraining
        && wlsWorkerMonotonicNow() >= $plannedRecycleAwaitMasterUntil
    ) {
        if ($ipcClient && $ipcClient->isConnected()) {
            // Master alive: re-send intent, extend the await window, stay in service.
            $plannedRecycleAwaitMasterUntil = wlsWorkerMonotonicNow()
                + (float)($memoryRecyclePolicy['await_master_sec'] ?? 30.0);
            if ($plannedExitReason !== '') {
                @$ipcClient->send(\Weline\Server\IPC\ControlMessage::exitReason($plannedExitReason, 0), false);
            }
            WlsLogger::warning_(
                'Worker planned recycle still awaiting Master drain; re-emitted intent'
                . ($plannedExitReason !== '' ? " reason={$plannedExitReason}" : '')
            );
        } else {
            WlsLogger::warning_(
                'Worker planned recycle await Master drain timed out with master IPC lost; self-drain'
                . ($plannedExitReason !== '' ? " reason={$plannedExitReason}" : '')
            );
            $plannedRecycleAwaitMasterUntil = 0.0;
            $shouldExit = true;
            $ipcDraining = true;
            $drainStartTime = \hrtime(true) / 1_000_000_000;
            $maxDrainTime = \min(
                $maxDrainTime,
                (int)\max(1.0, (float)($memoryRecyclePolicy['self_drain_sec'] ?? 30.0))
            );
            if ($socket && \is_resource($socket)) {
                @\fclose($socket);
                $socket = null;
                \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
            }
        }
    }

    // Plan request-count recycling with Master so peer Workers do not all
    // close their listeners before the first replacement becomes READY.
    if ($maxRequests > 0
        && $requestCount >= $maxRequests
        && !$shouldExit
        && (\wlsWorkerMonotonicNow() - $maxRequestsRecycleReportAt) >= 10.0
    ) {
        WlsLogger::info_("已处理 {$requestCount} 个请求，达到上限 {$maxRequests}，请求 Master 安排优雅重启");
        $plannedExitReason = "max_requests_recycle:worker={$workerId},requests={$requestCount},limit={$maxRequests}";
        if ($ipcClient && $ipcClient->isConnected()) {
            $maxRequestsRecycleReportAt = \wlsWorkerMonotonicNow();
            @$ipcClient->send(\Weline\Server\IPC\ControlMessage::exitReason($plannedExitReason, 0));
        } else {
            $shouldExit = true;
            $ipcDraining = true;
            $drainStartTime = \hrtime(true) / 1_000_000_000;
            if ($socket && \is_resource($socket)) {
                @\fclose($socket);
                $socket = null;
                \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
            }
        }
    }
    
    // 构建 stream_select 读数组
    // SSE 仅参与写事件；已完成 101 的 WebSocket 必须持续参与读事件，
    // 否则握手后的 frame 会永久留在内核缓冲区。
    $readSockets = [];
    $applicationAdmissionOpen = !$waitingForAck
        && \Weline\Server\Service\Policy\WorkerPolicyControl::isApplicationGateOpen();
    if ($applicationAdmissionOpen && $socket && \is_resource($socket)) {
        $readSockets[] = $socket;
    }
    foreach ($connections as $connId => $conn) {
        $longLivedState = $longLivedConnections[$connId] ?? null;
        if (($applicationAdmissionOpen && $longLivedState === null)
            || wlsHttpIsActiveWebSocketConnection($longLivedState)
        ) {
            $readSockets[] = $conn;
        }
    }

    // 加入 IPC 控制 socket
    $ipcSocket = ($ipcClient && $ipcClient->isConnected()) ? $ipcClient->getSocket() : null;
    if ($ipcSocket && \is_resource($ipcSocket)) {
        $readSockets[] = $ipcSocket;
    }
    
    $read = $readSockets;
    $write = [];
    foreach ($writeZeroProgress as $connId => $state) {
        if (!isset($writableConnections[$connId])
            || ($state['connection'] ?? null) !== $writableConnections[$connId]
        ) {
            unset($writeZeroProgress[$connId]);
        }
    }
    $queuedWriteNow = wlsWorkerMonotonicNow();
    $queuedWriteRetryUsec = null;
    foreach ($writableConnections as $connId => $wc) {
        if (\is_resource($wc)) {
            $retryAt = (float) ($writeZeroProgress[$connId]['retry_at'] ?? 0.0);
            if ($retryAt > $queuedWriteNow) {
                $retryUsec = (int) \ceil(($retryAt - $queuedWriteNow) * 1_000_000);
                $queuedWriteRetryUsec = $queuedWriteRetryUsec === null
                    ? $retryUsec
                    : \min($queuedWriteRetryUsec, $retryUsec);
                continue;
            }
            $write[] = $wc;
        } else {
            unset($writableConnections[$connId], $writeBuffers[$connId], $writeZeroProgress[$connId]);
        }
    }
    if ($ipcSocket && $ipcClient && $ipcClient->hasPendingWrites()) {
        $write[] = $ipcSocket;
    }
    $except = [];

    // EventLoop + CoroutineRuntime：统一等待语义（select/event 后端可切换）
    // I/O readiness 会立即唤醒事件循环，FiberScheduler 也会按最近定时器缩短该上限。
    // 空闲的 Nginx 回源 Keep-Alive 连接不能把 Worker 退化成 1ms 轮询。
    $loopWaitUsec = 100000;
    if ($queuedWriteRetryUsec !== null) {
        $loopWaitUsec = \min($loopWaitUsec, \max(1000, $queuedWriteRetryUsec));
    }
    $changed = $coroutineRuntime->wait($read, $write, $except, $loopWaitUsec);
    // #endregion

    // 调度器 tick：处理到期定时器，resume 前恢复该 Fiber 的请求级上下文
    $fiberScheduler->tick(
        function (\Fiber $fiber) use (&$activeFibers): void {
            \Weline\Server\Runtime\WorkerFiberContextTracker::restore($activeFibers, $fiber);
        },
        $fiberTickBudgetMs > 0.0 ? $fiberTickBudgetMs : null,
        function (\Fiber $fiber) use (&$activeFibers): void {
            $activeFibers = \Weline\Server\Runtime\WorkerFiberContextTracker::capture(
                $activeFibers,
                $fiber,
                static fn (\Fiber $targetFiber) => \Weline\Framework\Runtime\WlsFiberContext::captureForFiber(
                    $targetFiber
                )
            );
            wlsResetLongRunningExecutionLimit();
        },
        static function (\Fiber $fiber, \Throwable $failure): void {
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'request_fiber_resume_failure'
            );
            WlsLogger::error_(
                'Request Fiber resume/capture failed; Worker quarantine requested: '
                . $failure->getMessage()
                . ' fiber=' . \spl_object_id($fiber)
            );
        }
    );

    wlsResumeOrphanEditorCanvasFibers($fiberScheduler, $activeFibers);
    
    wlsProcessActiveFibersAfterTick(
        $fiberScheduler,
        $activeFibers,
        $fiberResults,
        $connections,
        $requestBuffers,
        $connectionLastActivity,
        $requestLogged,
        $ipcClient,
        $instanceName,
        $activeRequests,
        $ipcDraining,
        $longLivedConnections,
        $writeBuffers,
        $writableConnections,
        $pendingClose
    );
    wlsHttpDrainAfterResponseIfRequested(
        $socket,
        $shouldExit,
        $ipcDraining,
        $drainStartTime,
        $maxDrainTime,
        $plannedExitReason,
        $workerId,
        $sendExitReasonToMaster,
        $plannedRecycleAwaitMasterUntil,
        $ipcClient,
    );

    // 更新 Fiber 快照供健康检查 /_wls/health?detail=1&fibers=1 读取
    \Weline\Server\Runtime\WorkerFiberSnapshot::setSnapshot(\Weline\Server\Runtime\WorkerFiberHealthSnapshot::build($activeFibers));

    wlsReleaseIdleFibersStep(
        $fiberScheduler,
        $activeFibers,
        $connections,
        $requestBuffers,
        $connectionLastActivity,
        $requestLogged,
        $longLivedConnections,
        $activeRequests,
        $envConfig,
        $fiberIdleTtlSec,
        $fiberReleaseIdleRequested,
        $lastFiberIdleCheck,
        $writeBuffers,
        $writableConnections,
        $pendingClose,
        $fiberResults
    );

    // Fiber tick 后尽早刷写队列，减轻 SSE 与同 Worker 其它请求之间的写方向头阻塞（与 worker_ssl 一致）
    wlsHttpFlushQueuedWrites(
        $activeRequests,
        $writableConnections,
        $writeBuffers,
        $writeZeroProgress,
        $connections,
        $requestBuffers,
        $connectionLastActivity,
        $requestLogged,
        $pendingClose,
        $longLivedConnections
    );
    // 本轮前台读写与 Fiber 已先推进；与 worker_ssl 同款空闲排水：无活跃 Fiber、
    // 无活跃请求、非排水退出时，处理到期 post-response 任务（如 FPC 发布）。
    // 缺了它，响应后 drain 因 busy 闸跳过的任务会一直滞留到下一个请求（T5.0b）。
    if (!$shouldExit && !$ipcDraining && $activeFibers === [] && $activeRequests === 0) {
        wlsDrainPostResponseTasks($activeRequests, $requestBuffers, $writeBuffers, null);
    }
    wlsHttpDrainAfterResponseIfRequested(
        $socket,
        $shouldExit,
        $ipcDraining,
        $drainStartTime,
        $maxDrainTime,
        $plannedExitReason,
        $workerId,
        $sendExitReasonToMaster,
        $plannedRecycleAwaitMasterUntil,
        $ipcClient,
    );
    
    if ($changed === false) {
        continue;
    }
    
    // 处理 IPC 控制通道消息
    if ($ipcSocket && \in_array($ipcSocket, $read, true)) {
        if ($ipcClient) {
            $ipcClient->handleReadable();
        }
        // 从 $read 中移除 IPC socket，避免在后续的客户端连接处理循环中被误处理
        $ipcKey = \array_search($ipcSocket, $read, true);
        if ($ipcKey !== false) {
            unset($read[$ipcKey]);
        }
    }
    if ($ipcSocket && \in_array($ipcSocket, $write, true) && $ipcClient) {
        $ipcClient->handleWritable();
    }

    if ($ipcClient !== null && $ipcClient->isConnected()) {
        $policyTrackedFibers = \count($activeFibers);
        foreach ([
            $processL1HydrateFiber ?? null,
            $deferredWarmupFiber ?? null,
            $sharedRuntimeConnectionWarmupFiber ?? null,
        ] as $backgroundFiber) {
            if ($backgroundFiber instanceof \Fiber && !$backgroundFiber->isTerminated()) {
                $policyTrackedFibers++;
            }
        }
        $policyDrainReply = \Weline\Server\Service\Policy\WorkerPolicyControl::pollAfterApplicationDrain(
            $activeRequests,
            $policyTrackedFibers,
            \count($writeBuffers)
        );
        if ($policyDrainReply !== null) {
            $ipcClient->send($policyDrainReply);
        }
    }
    $applicationAdmissionOpen = !$waitingForAck
        && \Weline\Server\Service\Policy\WorkerPolicyControl::isApplicationGateOpen();
    
    wlsAcceptHttpConnections(
        $socket,
        $read,
        $ipcDraining,
        $applicationAdmissionOpen,
        $connections,
        $requestBuffers,
        $connectionLastActivity,
        $connectionPeerIps,
        $connectionTrustedProxy,
        $gatewayBackendTokenFile !== '',
        \Weline\Server\Service\WorkerResponseMemoryGuard::listenerAcceptBatchLimit(
            $sharedListenerBound,
            \PHP_OS_FAMILY,
            (string)($eventLoopMeta['resolved'] ?? $wlsLoopDriver),
        ),
        $sharedListenerSocket,
    );

    // A single socket read may contain more than one keep-alive request. Once
    // the previous response/Fiber is drained, surface an already complete (or
    // invalid) buffered frame without waiting for another readability edge.
    foreach ($requestBuffers as $bufferedConnId => $bufferedRequest) {
        if (!\is_string($bufferedRequest)
            || $bufferedRequest === ''
            || !isset($connections[$bufferedConnId])
            || isset($activeFibers[$bufferedConnId])
            || ($writeBuffers[$bufferedConnId] ?? '') !== ''
            || isset($pendingClose[$bufferedConnId])
        ) {
            continue;
        }
        if (wlsHttpIsActiveWebSocketConnection($longLivedConnections[$bufferedConnId] ?? null)) {
            if (!\in_array($connections[$bufferedConnId], $read, true)) {
                $read[] = $connections[$bufferedConnId];
            }
            continue;
        }
        $bufferedFrame = wlsParseHttpRequestFrame(
            $bufferedRequest,
            $maxRequestHeaderBytes,
            $maxRequestBodyBytes,
        );
        wlsQueueHttpContinue($bufferedFrame, $connections[$bufferedConnId], (int)$bufferedConnId, $http1ContinueSent, $writeBuffers, $writableConnections);
        if (($bufferedFrame['status'] ?? '') !== 'incomplete'
            && !\in_array($connections[$bufferedConnId], $read, true)
        ) {
            $read[] = $connections[$bufferedConnId];
        }
    }
    foreach ($longLivedConnections as $webSocketConnId => $webSocketState) {
        if (!wlsHttpIsActiveWebSocketConnection($webSocketState)
            || (($webSocketState['resume_pending'] ?? false) !== true
                && ($webSocketState['read_pump_pending'] ?? false) !== true)
            || !isset($connections[$webSocketConnId])
            || isset($activeFibers[$webSocketConnId])
            || ($writeBuffers[$webSocketConnId] ?? '') !== ''
            || isset($pendingClose[$webSocketConnId])
            || \in_array($connections[$webSocketConnId], $read, true)
        ) {
            continue;
        }
        $read[] = $connections[$webSocketConnId];
    }
    
    // 处理连接
    foreach ($read as $conn) {
        $connId = \get_resource_id($conn);
        $activeWebSocket = wlsHttpIsActiveWebSocketConnection($longLivedConnections[$connId] ?? null);

        if (!$applicationAdmissionOpen && !$activeWebSocket) {
            continue;
        }

        if (\Weline\Server\Service\ConnectionReadWriteGuard::shouldDeferRead(
            $writeBuffers,
            $pendingClose,
            $connId,
            isset($activeFibers[$connId])
        )) {
            continue;
        }

        if ($activeWebSocket) {
            wlsHttpWebSocketReadStep(
                $conn,
                $connId,
                $connections,
                $requestBuffers,
                $connectionLastActivity,
                $requestLogged,
                $writeBuffers,
                $writableConnections,
                $pendingClose,
                $longLivedConnections,
                $connectionPeerIps,
                $writeZeroProgress,
            );
            continue;
        }

        $readStep = wlsHttpReadStep(
            $conn,
            $connId,
            $isFrontend,
            $fiberScheduler,
            $activeFibers,
            $longLivedConnections,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $requestCount,
            $activeRequests,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
            $connectionPeerIps,
            $connectionTrustedProxy,
            $maxRequestHeaderBytes,
            $maxRequestBodyBytes,
            $maxBufferedRequestBytes,
            $wlsRuntimeTopology,
            $masterRuntimeCredential,
            $http1ContinueSent,
            $port,
            $fiberResults,
        );
        if (($readStep['closed'] ?? false) === true) {
            continue;
        }
        if (($readStep['request_ready'] ?? false) !== true) {
            continue;
        }

        $rawRequest = (string) ($readStep['raw_request'] ?? '');
        if (!isset($requestLogged[$connId])) {
            $requestCount++;
        }
        unset($requestLogged[$connId]); // 清理标记（如果不存在也不会报错）
        $activeRequests++;

        wlsDispatchRequestFiberStep(
            $conn,
            $connId,
            $rawRequest,
            $connectionPeerIps[$connId]
                ?? ((\is_string($peer = @\stream_socket_get_name($conn, true))) ? $peer : ''),
            $fiberMaxActive,
            $fiberAdmissionQueueWaitMs,
            $fiberAdmissionQueueDepth,
            $fiberAdmissionQueueSliceMs,
            $fiberAdmissionWaiters,
            $longLivedMaxActive,
            $longLivedProtocolResolver,
            $activeFibers,
            $longLivedConnections,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $activeRequests,
            $fiberScheduler,
            $runtime,
            $runtimeError,
            $fpcFastPath,
            $asyncBizAdapters,
            $instanceName,
            $workerId,
            $port,
            $requestCount,
            $startTime,
            $originToken,
            $originTokenValidationEnabled,
            $originTokenHeader,
            $originTokenAllowLocal,
            $ipcClient,
            $fiberResults,
            $WLS_UOPZ_EXIT_GUARD,
            $ipcDraining,
            $longLivedSaturationReported,
            $longLivedSaturationCleared,
            $lastLongLivedSaturationReport,
            $longLivedSaturationInterval,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
            $requestGcInterval,
            $lastRequestGcCount,
            $maxMemoryBytes,
            $connectionPeerIps,
            $connectionTrustedProxy,
            $isFrontend,
            \is_array($readStep['frame'] ?? null) ? $readStep['frame'] : null,
        );
        if (wlsHttpDrainAfterResponseIfRequested(
            $socket,
            $shouldExit,
            $ipcDraining,
            $drainStartTime,
            $maxDrainTime,
            $plannedExitReason,
            $workerId,
            $sendExitReasonToMaster,
            $plannedRecycleAwaitMasterUntil,
            $ipcClient,
        )) {
            break;
        }
        
    }
    
    // 重置连续错误计数（本轮循环成功完成）
    $deferredWorkerBootstrapLoopCompleted = true;
    $consecutiveErrors = 0;
    
    } catch (\Throwable $loopException) {
        // Workerman 模式：捕获所有异常，防止 Worker 意外退出
        $consecutiveErrors++;
        $errorMessage = $loopException->getMessage();
        $errorFile = $loopException->getFile();
        $errorLine = $loopException->getLine();
        
        // 记录错误日志
        w_log_error("[WLS Worker #{$workerId}] 事件循环异常 ({$consecutiveErrors}/{$maxConsecutiveErrors}): {$errorMessage} in {$errorFile}:{$errorLine}");
        WlsLogger::error_("事件循环异常: {$errorMessage}");
        
        // 刷新日志缓冲区
        WlsLogger::flush_(true);
        
        // 如果连续错误过多，优雅退出让 Master 重启
        if ($consecutiveErrors >= $maxConsecutiveErrors) {
            w_log_error("[WLS Worker #{$workerId}] 连续错误过多，优雅退出");
            $gracefulExit("连续错误过多 ({$consecutiveErrors} 次)");
        }
        
        // 短暂休眠后继续（避免错误风暴）
        \Weline\Framework\Runtime\SchedulerSystem::usleep(10000); // 10ms
        continue;
    }
}

/**
 * Step-0.5: 调度器 tick 之后推进活跃 Fiber（已完成写回、挂起快照续约）。
 *
 * @param array<int, array<string, mixed>> $activeFibers
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @param array<int, array<string, mixed>> $longLivedConnections
 */
/**
 * Consume a Runtime quarantine request after its current response has reached
 * the Worker boundary, stop admission, and let the normal drain loop retire
 * the contaminated process.
 */
function wlsHttpDrainAfterResponseIfRequested(
    mixed &$socket,
    bool &$shouldExit,
    bool &$ipcDraining,
    float &$drainStartTime,
    int &$maxDrainTime,
    string &$plannedExitReason,
    int $workerId,
    callable $sendExitReasonToMaster,
    float &$plannedRecycleAwaitMasterUntil,
    mixed $ipcClient = null,
): bool {
    $reason = \Weline\Server\Service\WorkerResponseMemoryGuard::consumeDrainAfterResponseReason();
    if ($reason === null) {
        return false;
    }
    $alreadyDraining = $shouldExit && $ipcDraining;
    if (!\Weline\Server\Service\WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse(
        $reason,
        $alreadyDraining,
    )) {
        return true;
    }
    if ($alreadyDraining) {
        // A repeat quarantine request while already draining must never reset
        // drainStartTime / maxDrainTime; otherwise a repeatable reason keeps
        // the Worker alive with its listener closed forever (zombie drain).
        return true;
    }

    $safeReason = (string)\preg_replace('/[^a-z0-9_.:-]+/i', '_', $reason);
    $safeReason = \trim($safeReason, '_');
    if ($safeReason === '') {
        $safeReason = 'request_boundary_failure';
    }
    $usedMb = \round(\memory_get_usage(false) / 1024 / 1024, 1);
    $realMb = \round(\memory_get_usage(true) / 1024 / 1024, 1);
    // D-FW-27b 阶段二缺陷②修复：内存类退役族（zend_mm_ratchet /
    // fiber_output_buffer_overflow / memory_pressure_*）整体转 planned-recycle 族——
    // fiber_output_buffer_overflow 废除立即 10s 自排水屠戮窗：受害者请求输出已弃是事实，
    // 同进程在途兄弟姐妹从容排水是正义。reason 必须保持内存族前缀（不得套
    // request_quarantine 壳），否则 master 回执 DRAIN 在 TYPE_DRAIN 前缀分类中漏判。
    $isMemoryClassReason = \Weline\Server\Service\WorkerResponseMemoryGuard::isMemoryClassRetirementReason($safeReason);
    $plannedExitReason = $isMemoryClassReason
        ? "{$safeReason}:worker={$workerId},used={$usedMb}MB,real={$realMb}MB"
        : 'request_quarantine:worker=' . $workerId . ',reason=' . $safeReason
            . ",used={$usedMb}MB,real={$realMb}MB";
    $ipcConnected = $ipcClient !== null
        && \is_object($ipcClient)
        && \method_exists($ipcClient, 'isConnected')
        && $ipcClient->isConnected();
    // 内存类退役族：ask Master for new-first recycle; keep listen until TYPE_DRAIN or timeout.
    if ($isMemoryClassReason) {
        // 退役意向终生置位（裁决：任一内存类退役通道发出意向即置位）——planned 与
        // IPC 断连 fallback 两路径同置；从此 admission 恒拒新 fiber（retirement_draining 队列语义）。
        \Weline\Server\Service\WorkerResponseMemoryGuard::noteRetirementIntent();
    }
    if ($isMemoryClassReason && $ipcConnected) {
        WlsLogger::warning_(
            'Worker requested planned recycle after response (await Master drain): ' . $plannedExitReason
        );
        $GLOBALS['wlsWorkerRecycleIntentReason'] = $plannedExitReason;
        $sendExitReasonToMaster($plannedExitReason);
        if ($plannedRecycleAwaitMasterUntil <= 0.0) {
            $plannedRecycleAwaitMasterUntil = wlsWorkerMonotonicNow() + 12.0;
        }

        return true;
    }
    WlsLogger::warning_(
        'Worker requested drain after response (will retire after in-flight drain): ' . $plannedExitReason
    );
    $sendExitReasonToMaster($plannedExitReason);
    $shouldExit = true;
    $ipcDraining = true;
    $plannedRecycleAwaitMasterUntil = 0.0;
    $drainStartTime = \hrtime(true) / 1_000_000_000;
    $maxDrainTime = \Weline\Server\Service\WorkerResponseMemoryGuard::drainTimeoutSecondsForReason(
        $safeReason,
        $maxDrainTime,
    );
    if ($socket && \is_resource($socket)) {
        @\fclose($socket);
        $socket = null;
        \Weline\Server\Service\Runtime\WorkerReadinessState::markListenerClosed();
    }

    return true;
}

/**
 * Step-0.4: 统一处理“已终止 Fiber”的响应回写与连接清理。
 *
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @param array<int, array<string, mixed>> $longLivedConnections
 */
function wlsFinalizeTerminatedFiberResponseStep(
    \Fiber $fiber,
    mixed $conn,
    int $connId,
    array &$fiberResults,
    string $rawRequest,
    float $handleStartTime,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    mixed $ipcClient,
    string $instanceName,
    int &$activeRequests,
    bool $ipcDraining,
    array &$longLivedConnections,
    bool $isSseProtocolRequest,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
): void {
    $response = '';
    $boundaryResult = $fiberResults[$connId] ?? null;
    unset($fiberResults[$connId]);
    try {
        $response = $fiber->getReturn() ?? '';
    } catch (\Throwable $returnFailure) {
        if (($boundaryResult['request_exit'] ?? false) === true) {
            $response = "HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
        } else {
            $failure = $boundaryResult['failure'] ?? $returnFailure;
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'request_fiber_boundary_failure'
            );
            WlsLogger::error_(
                'Request Fiber boundary failed; Worker quarantine requested: ' . $failure->getMessage()
            );
            $body = (string)__('请求边界清理失败，请稍后重试。');
            $response = "HTTP/1.1 500 Internal Server Error\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Length: " . \strlen($body) . "\r\n"
                . "Connection: close\r\n\r\n"
                . $body;
        }
    } finally {
        \Weline\Framework\Runtime\FiberTeardown::release($fiber);
    }

    $handleDuration = \round((wlsWorkerMonotonicNow() - $handleStartTime) * 1000, 2);
    $response = injectWlsProcessTimeHeader($response, $handleDuration);
    $currentConn = $connections[$connId] ?? null;
    $hasLiveCurrentConn = \is_resource($currentConn) && \in_array(\get_resource_type($currentConn), ['stream', 'Socket'], true);
    if ($hasLiveCurrentConn) {
        // 关键：Fiber 结束时优先使用连接表中的当前连接句柄，避免使用闭包捕获的陈旧资源。
        // 在高并发/复用边界下，陈旧句柄会导致收尾阶段误写/误关，触发 SSE 尾包丢失。
        $conn = $currentConn;
        sendResponseAndCleanup(
            $conn,
            $connId,
            $response,
            $rawRequest,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $ipcClient,
            $instanceName,
            $activeRequests,
            $handleDuration,
            $ipcDraining,
            $longLivedConnections,
            $isSseProtocolRequest,
            $writeBuffers,
            $writableConnections,
            $pendingClose
        );
        return;
    }

    $activeRequests--;
    \Weline\Framework\Http\Sse\SseContext::reset();
}

function wlsProcessActiveFibersAfterTick(
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    array &$activeFibers,
    array &$fiberResults,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    mixed $ipcClient,
    string $instanceName,
    int &$activeRequests,
    bool $ipcDraining,
    array &$longLivedConnections,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose
): void {
    foreach ($activeFibers as $afConnId => $afData) {
        $af = $afData['fiber'];
        if ($af->isTerminated()) {
            $fiberScheduler->unregisterFiber();
            wlsFinalizeTerminatedFiberResponseStep(
                $af,
                $afData['conn'] ?? null,
                $afConnId,
                $fiberResults,
                (string) ($afData['rawRequest'] ?? ''),
                (float) ($afData['handleStartTime'] ?? wlsWorkerMonotonicNow()),
                $connections,
                $requestBuffers,
                $connectionLastActivity,
                $requestLogged,
                $ipcClient,
                $instanceName,
                $activeRequests,
                $ipcDraining,
                $longLivedConnections,
                (bool) ($afData['is_sse_protocol'] ?? false),
                $writeBuffers,
                $writableConnections,
                $pendingClose
            );
            unset($activeFibers[$afConnId]);
            // Response size already handled in finalize/write-drain paths; reclaim by water mark here.
            \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased(0);
            continue;
        }

        if ($af->isSuspended()) {
            $activeFibers[$afConnId] = $afData;
        }
    }
}

/**
 * 编辑器画布 Fiber 挂起后若没有定时器也没有 I/O 等待者，事件循环不会再叫醒它。
 * 页面会一直白到网关 45 秒取消。这里把这种孤儿画布请求拉起来，并记下挂起栈。
 *
 * @param array<int, array<string, mixed>> $activeFibers
 */
function wlsResumeOrphanEditorCanvasFibers(
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    array &$activeFibers
): void {
    foreach ($activeFibers as $connId => $afData) {
        $fiber = $afData['fiber'] ?? null;
        if (!$fiber instanceof \Fiber || !$fiber->isSuspended()) {
            continue;
        }
        $raw = (string) ($afData['rawRequest'] ?? '');
        if (!\str_contains($raw, 'shell=theme-editor')) {
            continue;
        }
        if ($fiberScheduler->hasWaker($fiber)) {
            unset($activeFibers[$connId]['orphan_since']);
            continue;
        }
        $now = \wlsWorkerMonotonicNow();
        $since = (float) ($afData['orphan_since'] ?? 0.0);
        if ($since <= 0.0) {
            $activeFibers[$connId]['orphan_since'] = $now;
            continue;
        }
        if (($now - $since) < 0.2) {
            continue;
        }

        $site = \Weline\Framework\Runtime\SchedulerSystem::editorCanvasSuspendSite($fiber);
        $payload = \json_encode([
            'event' => 'orphan_resume',
            'conn' => $connId,
            'waited_ms' => \round(($now - $since) * 1000, 1),
            'site' => $site,
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (\defined('BP')) {
            @\file_put_contents(BP . '/var/log/canvas-shell-probe.log', $payload . "\n", \FILE_APPEND);
        }
        WlsLogger::warning_('Editor canvas fiber had no waker; resuming. ' . $payload);
        unset($activeFibers[$connId]['orphan_since']);
        $fiberScheduler->resumeOrphan(
            $fiber,
            function (\Fiber $target) use (&$activeFibers): void {
                \Weline\Server\Runtime\WorkerFiberContextTracker::restore($activeFibers, $target);
            },
            function (\Fiber $target) use (&$activeFibers): void {
                $activeFibers = \Weline\Server\Runtime\WorkerFiberContextTracker::capture(
                    $activeFibers,
                    $target,
                    static fn (\Fiber $captured) => \Weline\Framework\Runtime\WlsFiberContext::captureForFiber($captured)
                );
                wlsResetLongRunningExecutionLimit();
            },
            static function (\Fiber $target, \Throwable $failure): void {
                WlsLogger::error_(
                    'Orphan canvas fiber resume failed: ' . $failure->getMessage()
                    . ' fiber=' . \spl_object_id($target)
                );
            }
        );
    }
}

/**
 * Step-0.6: 周期回收闲置/僵死 Fiber，释放连接与调度器定时器。
 *
 * @param array<int, array<string, mixed>> $activeFibers
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @param array<int, array<string, mixed>> $longLivedConnections
 * @param array<string, mixed> $envConfig
 */
function wlsReleaseIdleFibersStep(
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    array &$activeFibers,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    array &$longLivedConnections,
    int &$activeRequests,
    array $envConfig,
    int $fiberIdleTtlSec,
    bool &$fiberReleaseIdleRequested,
    int|float &$lastFiberIdleCheck,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
    array &$fiberResults
): void {
    $nowMonotonicNs = \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicNowNs();
    $idleCheckInterval = 5;
    $doReleaseIdle = $fiberReleaseIdleRequested
        || ($fiberIdleTtlSec > 0
            && ($nowMonotonicNs - $lastFiberIdleCheck) >= ($idleCheckInterval * 1_000_000_000));
    if (!$doReleaseIdle) {
        // A Fiber whose cancel could not finish must be retried even when the
        // idle TTL is disabled; its entry is the only owner of live state.
        // Hard-stopped Fibers are parked for the Worker drain only: retrying
        // them here would re-request quarantine on every tick and reset the
        // drain hard deadline forever.
        foreach ($activeFibers as $afScanData) {
            if (\is_array($afScanData) && ($afScanData['retire_pending'] ?? false) === true) {
                $afScanFiber = $afScanData['fiber'] ?? null;
                if ($afScanFiber instanceof \Fiber
                    && \Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($afScanFiber)
                ) {
                    continue;
                }
                $doReleaseIdle = true;
                break;
            }
        }
    }
    if (!$doReleaseIdle || $activeFibers === []) {
        return;
    }

    $lastFiberIdleCheck = $nowMonotonicNs;
    $fiberReleaseIdleRequested = false;
    $releaseThreshold = $fiberIdleTtlSec > 0 ? $fiberIdleTtlSec : 0;
    $toRelease = [];

    $fiberHeartbeatTimeout = 60;
    if (isset($envConfig['wls']['fiber']['heartbeat_timeout'])) {
        $fiberHeartbeatTimeout = (int)$envConfig['wls']['fiber']['heartbeat_timeout'];
    }

    foreach ($activeFibers as $afConnId => $afData) {
        if (($afData['retire_pending'] ?? false) === true) {
            $afPendingFiber = $afData['fiber'] ?? null;
            if ($afPendingFiber instanceof \Fiber
                && \Weline\Framework\Runtime\SchedulerSystem::isFiberCancellationHardStopped($afPendingFiber)
            ) {
                // Parked without a waker: leave it for the Worker hard deadline.
                continue;
            }
            // A previous cancel could not finish; keep retrying it.
            $toRelease[$afConnId] = $afData;
            continue;
        }
        $idleDecision = \Weline\Server\Runtime\WorkerFiberContextTracker::idleReleaseDecision(
            $afData,
            $nowMonotonicNs,
            $fiberHeartbeatTimeout,
            $releaseThreshold,
        );
        if (($idleDecision['release'] ?? false) !== true) {
            continue;
        }
        if (($idleDecision['reason'] ?? '') === 'heartbeat_timeout') {
            $inactiveTime = (int)\floor((float)($idleDecision['inactive_seconds'] ?? 0.0));
            WlsLogger::warning_("Fiber 心跳超时: connId={$afConnId} inactive_time={$inactiveTime}s (超过 {$fiberHeartbeatTimeout}s 未续约)");
        }
        $toRelease[$afConnId] = $afData;
    }

    foreach ($toRelease as $afConnId => $afData) {
        $releasedFiber = $afData['fiber'];
        if (!$releasedFiber instanceof \Fiber) {
            unset($activeFibers[$afConnId]);
            continue;
        }
        if (!wlsRetireRequestFiber(
            $releasedFiber,
            $afData['context'] ?? null,
            'idle_or_heartbeat_timeout',
            $fiberScheduler,
        )) {
            // Keep the entry and its transport: a still-suspended Fiber owns
            // live request state, so neither counters nor resources may drop.
            $activeFibers[$afConnId]['retire_pending'] = true;
            $activeFibers[$afConnId]['retire_reason'] = 'idle_or_heartbeat_timeout';
            wlsForgetFiberBoundaryResult($fiberResults, $afConnId);
            continue;
        }
        \Weline\Framework\Runtime\FiberTeardown::release($releasedFiber);
        wlsForgetFiberBoundaryResult($fiberResults, $afConnId);
        if (isset($afData['conn']) && \is_resource($afData['conn'])) {
            @\fclose($afData['conn']);
        }
        unset(
            $connections[$afConnId],
            $requestBuffers[$afConnId],
            $connectionLastActivity[$afConnId],
            $requestLogged[$afConnId],
            $writeBuffers[$afConnId],
            $writableConnections[$afConnId],
            $pendingClose[$afConnId],
            $activeFibers[$afConnId]
        );
        if (isset($longLivedConnections[$afConnId])) {
            unset($longLivedConnections[$afConnId]);
        }
        $activeRequests--;
        $fiberScheduler->unregisterFiber();
    }

    $released = \count($toRelease);
    if ($released > 0) {
        WlsLogger::info_("Fiber 池释放闲置: {$released} 个 (connIds 已关闭)");
    }
}

/**
 * Step-1: 接入普通 HTTP 连接（排水期直接 503）。
 *
 * @param resource|null $socket
 * @param array<int, resource> $read
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 */
function wlsAcceptHttpConnections(
    mixed $socket,
    array &$read,
    bool $ipcDraining,
    bool $applicationAdmissionOpen,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$connectionPeerIps,
    array &$connectionTrustedProxy,
    bool $gatewayBackendIngressEnabled = false,
    int $maxAcceptPerLoop = 64,
    mixed $nativeListenerSocket = null,
): void {
    if (!$socket || !\is_resource($socket) || !\in_array($socket, $read, true)) {
        return;
    }

    if (!$applicationAdmissionOpen) {
        $key = \array_search($socket, $read, true);
        if ($key !== false) {
            unset($read[$key]);
        }
        return;
    }

    $maxAcceptPerLoop = \max(1, \min(64, $maxAcceptPerLoop));
    $accepted = 0;
    while ($accepted < $maxAcceptPerLoop) {
        if ($nativeListenerSocket instanceof \Socket) {
            $acceptedSocket = @\socket_accept($nativeListenerSocket);
            if (!$acceptedSocket instanceof \Socket) {
                break;
            }
            $accepted++;
            $conn = @\socket_export_stream($acceptedSocket);
            if (!\is_resource($conn)) {
                @\socket_close($acceptedSocket);
                continue;
            }
        } else {
            $conn = @\stream_socket_accept($socket, 0);
            if (!$conn) {
                break;
            }
            $accepted++;
        }
        \stream_set_blocking($conn, false);
        $connId = \get_resource_id($conn);
        unset($connectionPeerIps[$connId], $connectionTrustedProxy[$connId]);
        $acceptGates = \Weline\Server\Security\ConnectionAcceptGatePool::instanceOrNull();
        if ($acceptGates !== null) {
            $peer = @\stream_socket_get_name($conn, true);
            $peer = \is_string($peer) ? $peer : '';
            $trustedGatewayBackend = $gatewayBackendIngressEnabled
                && \Weline\Server\Protocol\ProxyProtocolV2::isLoopbackPeer($peer);
            $decision = $acceptGates->accept(
                (string)$connId,
                $peer,
                null,
                $trustedGatewayBackend,
            );
            if (!$decision->allowed) {
                @\fclose($conn);
                continue;
            }
            $connectionPeerIps[$connId] = $decision->peerIp;
        }
        if ($ipcDraining) {
            $drainBody = 'Server is reloading, please retry in a moment';
            $drainResponse = "HTTP/1.1 503 Service Unavailable\r\n";
            $drainResponse .= "Content-Type: text/plain; charset=utf-8\r\n";
            $drainResponse .= "Retry-After: 2\r\n";
            $drainResponse .= "Connection: close\r\n";
            $drainResponse .= "Content-Length: " . \strlen($drainBody) . "\r\n\r\n";
            $drainResponse .= $drainBody;
            @\fwrite($conn, $drainResponse);
            @\fclose($conn);
            WlsLogger::info_("排水期间拒绝新连接 (connId: {$connId})，已返回 503");
        } else {
            $connections[$connId] = $conn;
            $requestBuffers[$connId] = '';
            $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();
            // The request may already be readable before the event watcher is
            // rebuilt for this newly accepted socket. Process one non-blocking
            // read in this loop so a shared-listener reload cannot strand the
            // final accepted connection until the client timeout.
            $read[] = $conn;
        }
    }

    $key = \array_search($socket, $read, true);
    if ($key !== false) {
        unset($read[$key]);
    }
}

/**
 * 将 writeBuffers 中非阻塞写入 TCP 流（与 worker_ssl 的 wlsSslFlushQueuedWrites 同源策略）。
 *
 * @param array<int, resource> $writableConnections
 * @param array<int, string> $writeBuffers
 * @param array<int, array{connection: resource, started_at: float, retry_at: float, attempts: int}> $writeZeroProgress
 */
function wlsHttpFlushQueuedWrites(
    int $activeRequests,
    array &$writableConnections,
    array &$writeBuffers,
    array &$writeZeroProgress,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    array &$pendingClose,
    array &$longLivedConnections
): void {
    $maxBytesPerConnectionPerLoop = 131072;
    $zeroProgressTimeoutSeconds = 5.0;
    $maxZeroProgressBackoffUsec = 50_000;
    // stream/socket 本身已是非阻塞，一次提交 64KB 可避免中等响应在 PHP 层
    // 反复 substr/复制剩余缓冲；每连接每轮仍受 128KB 总预算限制。
    $maxChunkPerWrite = 65536;
    foreach ($writableConnections as $connId => $conn) {
        if (!isset($writeBuffers[$connId]) || $writeBuffers[$connId] === '') {
            unset($writeBuffers[$connId], $writableConnections[$connId], $writeZeroProgress[$connId]);
            if (isset($pendingClose[$connId])) {
                @\fclose($conn);
                unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $pendingClose[$connId]);
                unset($longLivedConnections[$connId]);
            }
            wlsDrainPostResponseTasks($activeRequests, $requestBuffers, $writeBuffers, $connId);
            continue;
        }
        if (!\is_resource($conn) || !\in_array(\get_resource_type($conn), ['stream', 'Socket'], true)) {
            unset($writeBuffers[$connId], $writableConnections[$connId], $writeZeroProgress[$connId]);
            continue;
        }
        $retryState = $writeZeroProgress[$connId] ?? null;
        if (\is_array($retryState) && ($retryState['connection'] ?? null) !== $conn) {
            unset($writeZeroProgress[$connId]);
            $retryState = null;
        }
        if ((float) ($retryState['retry_at'] ?? 0.0) > wlsWorkerMonotonicNow()) {
            continue;
        }

        $initialBufferLen = \strlen($writeBuffers[$connId]);
        $totalWrittenThisLoop = 0;
        $maxWriteAttempts = 16;
        $writeAttempts = 0;

        while (isset($writeBuffers[$connId]) && $writeBuffers[$connId] !== '' && $writeAttempts < $maxWriteAttempts) {
            $writeAttempts++;
            if (!\is_resource($conn) || !\in_array(\get_resource_type($conn), ['stream', 'Socket'], true)) {
                @\fclose($conn);
                unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $writeZeroProgress[$connId], $pendingClose[$connId]);
                unset($longLivedConnections[$connId]);
                \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased($initialBufferLen);
                break;
            }
            $buffer = $writeBuffers[$connId];
            $bufferLen = \strlen($buffer);
            if ($totalWrittenThisLoop >= $maxBytesPerConnectionPerLoop) {
                break;
            }
            $remainingBudget = $maxBytesPerConnectionPerLoop - $totalWrittenThisLoop;
            $writeLen = \min($bufferLen, $maxChunkPerWrite, $remainingBudget);
            if ($writeLen <= 0) {
                break;
            }

            $written = @\fwrite($conn, \substr($buffer, 0, $writeLen));

            if ($written === false) {
                WlsLogger::warning_("HTTP 写队列写入失败 (connId: {$connId}, 剩余: {$bufferLen} 字节)");
                @\fclose($conn);
                unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $writeZeroProgress[$connId], $pendingClose[$connId]);
                unset($longLivedConnections[$connId]);
                \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased($initialBufferLen);
                break;
            }

            if ($written === 0) {
                $zeroNow = wlsWorkerMonotonicNow();
                $zeroState = $writeZeroProgress[$connId] ?? null;
                if (!\is_array($zeroState) || ($zeroState['connection'] ?? null) !== $conn) {
                    $zeroState = [
                        'connection' => $conn,
                        'started_at' => $zeroNow,
                        'retry_at' => $zeroNow,
                        'attempts' => 0,
                    ];
                }
                $zeroStartedAt = (float) ($zeroState['started_at'] ?? $zeroNow);
                $zeroAttempts = (int) ($zeroState['attempts'] ?? 0) + 1;
                $streamMeta = \get_resource_type($conn) === 'stream'
                    ? (@\stream_get_meta_data($conn) ?: [])
                    : [];
                // Read-side EOF may be a legal TCP half-close: the peer can still
                // receive this response. Only an explicit stream timeout or the
                // bounded zero-progress deadline makes the write side terminal.
                $streamTimedOut = (bool) ($streamMeta['timed_out'] ?? false);
                $zeroElapsed = $zeroNow - $zeroStartedAt;

                if ($streamTimedOut || $zeroElapsed >= $zeroProgressTimeoutSeconds) {
                    $reason = $streamTimedOut ? 'stream_timeout' : 'zero_progress_timeout';
                    WlsLogger::warning_(
                        "HTTP 写队列无进展，关闭连接 (connId: {$connId}, reason: {$reason}, "
                        . 'elapsed_ms: ' . (int) \round($zeroElapsed * 1000)
                        . ", attempts: {$zeroAttempts}, 剩余: {$bufferLen} 字节)"
                    );
                    @\fclose($conn);
                    unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $writeZeroProgress[$connId], $pendingClose[$connId]);
                    unset($longLivedConnections[$connId]);
                    \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased($initialBufferLen);
                    break;
                }

                $backoffUsec = \min(
                    $maxZeroProgressBackoffUsec,
                    1000 * (1 << \min(6, \max(0, $zeroAttempts - 1)))
                );
                $writeZeroProgress[$connId] = [
                    'connection' => $conn,
                    'started_at' => $zeroStartedAt,
                    'retry_at' => $zeroNow + ($backoffUsec / 1_000_000),
                    'attempts' => $zeroAttempts,
                ];
                break;
            }

            unset($writeZeroProgress[$connId]);
            $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();
            $totalWrittenThisLoop += $written;
            $writeBuffers[$connId] = \substr($buffer, $written);

            if ($writeBuffers[$connId] === '' || $writeBuffers[$connId] === false) {
                unset($writeBuffers[$connId]);
                unset($writableConnections[$connId]);
                unset($writeZeroProgress[$connId]);

                if (isset($pendingClose[$connId])) {
                    @\fclose($conn);
                    unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $pendingClose[$connId]);
                    unset($longLivedConnections[$connId]);
                }
                \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased($initialBufferLen);
                wlsDrainPostResponseTasks($activeRequests, $requestBuffers, $writeBuffers, $connId);
                break;
            }
        }
    }
}

/**
 * SSE 写入接入 HTTP Worker 写缓冲，并协作等待排空（与 worker_ssl enqueueSseWriteAndAwaitDrain 对齐）。
 */
function wlsHttpIsSseClientConnected(
    int $connId,
    mixed $conn,
    array &$connections,
    array &$pendingClose
): bool {
    if (isset($pendingClose[$connId])) {
        return false;
    }
    if (!isset($connections[$connId]) || $connections[$connId] !== $conn) {
        return false;
    }
    if (!\is_resource($conn) || !\in_array(\get_resource_type($conn), ['stream', 'Socket'], true)) {
        return false;
    }

    $meta = @\stream_get_meta_data($conn);
    if ($meta === false || ($meta['eof'] ?? false) || ($meta['timed_out'] ?? false)) {
        return false;
    }

    if (!\function_exists('stream_select')) {
        return true;
    }

    $read = [$conn];
    $write = [];
    $except = [$conn];
    $changed = @\stream_select($read, $write, $except, 0, 0);
    if ($changed === false) {
        return true;
    }
    if ($except !== []) {
        return false;
    }
    if ($changed === 0 || $read === []) {
        return true;
    }

    if (\function_exists('socket_import_stream') && \function_exists('socket_recv')) {
        $socket = @\socket_import_stream($conn);
        if ($socket !== false) {
            $peekBuffer = '';
            $peekFlag = \defined('MSG_PEEK') ? (int) \constant('MSG_PEEK') : 2;
            $peek = @\socket_recv($socket, $peekBuffer, 1, $peekFlag);
            if ($peek === 0) {
                return false;
            }
            if ($peek === false) {
                $error = \socket_last_error($socket);
                if (\function_exists('socket_clear_error')) {
                    \socket_clear_error($socket);
                }
                // EAGAIN/EWOULDBLOCK/WSAEWOULDBLOCK：无数据可读，连接仍可能正常
                if (\in_array($error, [11, 35, 10035], true)) {
                    return true;
                }
                // 其它 errno 下 MSG_PEEK 不可靠（TLS/平台差异），勿直接判死；
                // 误判会导致 SSE 仍在上游吐 token 时 isAlive=false → 业务停写、浏览器像「发包被掐断」。
                return !@\feof($conn);
            }
        }
    }

    return !@\feof($conn);
}

function wlsHttpEnqueueSseWriteAndAwaitDrain(
    int $connId,
    mixed $conn,
    string $data,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose
): bool {
    if ($data === '') {
        return !@\feof($conn);
    }

    $streamOk = isset($connections[$connId])
        && \is_resource($conn)
        && \in_array(\get_resource_type($conn), ['stream', 'Socket'], true);

    if (!$streamOk) {
        if (\is_resource($conn) && \in_array(\get_resource_type($conn), ['stream', 'Socket'], true)) {
            @\fclose($conn);
        }
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );

        return false;
    }

    // 防止资源 ID 复用污染：验证 $conn 是否仍是 $connections[$connId] 的同一资源
    // 如果 SSE 连接已关闭且 ID 被新连接复用，$conn !== $connections[$connId]，跳过写入
    if ($conn !== $connections[$connId]) {
        return false;
    }

    $currentBuffered = \strlen($writeBuffers[$connId] ?? '');
    $appendLen = \strlen($data);
    if (\Weline\Server\Service\WorkerResponseMemoryGuard::sseWriteBufferWouldExceed($currentBuffered, $appendLen)) {
        WlsLogger::warning_(
            'SSE 写缓冲超限，关闭连接 (connId: ' . $connId
            . ', buffered=' . $currentBuffered . ', append=' . $appendLen . ')'
        );
        @\fclose($conn);
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );

        return false;
    }

    $writeBuffers[$connId] = ($writeBuffers[$connId] ?? '') . $data;
    $writableConnections[$connId] = $conn;
    $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();

    return true;
}

/**
 * 取消普通 HTTP 连接上的请求 Fiber，并确保 activeRequests 只递减一次。
 *
 * @param array<int,array<string,mixed>> $activeFibers
 */
function wlsCancelActiveFiberForHttpConnection(
    array &$activeFibers,
    int $connectionId,
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    int &$activeRequests,
    array &$fiberResults
): bool {
    if (!\array_key_exists($connectionId, $activeFibers)) {
        return false;
    }

    $state = $activeFibers[$connectionId];
    $fiber = \is_array($state) ? ($state['fiber'] ?? null) : null;
    if ($fiber instanceof \Fiber) {
        if (!wlsRetireRequestFiber(
            $fiber,
            \is_array($state) ? ($state['context'] ?? null) : null,
            'connection_closed',
            $fiberScheduler,
        )) {
            // The Fiber still owns live request state; keep it registered for a
            // later retry instead of force-closing it through unset().
            $activeFibers[$connectionId]['retire_pending'] = true;
            $activeFibers[$connectionId]['retire_reason'] = 'connection_closed';
            // A retiring Fiber cannot publish boundary results, so a stale
            // connId entry must not survive into the next connection.
            wlsForgetFiberBoundaryResult($fiberResults, $connectionId);

            return false;
        }
        \Weline\Framework\Runtime\FiberTeardown::release($fiber);
        $fiberScheduler->unregisterFiber();
    }
    unset($activeFibers[$connectionId]);
    wlsForgetFiberBoundaryResult($fiberResults, $connectionId);
    $activeRequests = \max(0, $activeRequests - 1);

    return true;
}

/**
 * A WebSocket becomes a frame connection only after the application response
 * passed the complete RFC 6455 upgrade validation.
 */
function wlsHttpIsActiveWebSocketConnection(mixed $state): bool
{
    return \is_array($state)
        && ($state['upgraded'] ?? false) === true
        && \in_array(\strtolower((string)($state['type'] ?? '')), ['websocket', 'ws'], true);
}

/**
 * Advance one non-blocking WebSocket read turn on the production HTTP worker.
 *
 * @param array<int,resource> $connections
 * @param array<int,string> $requestBuffers
 * @param array<int,array<string,mixed>> $longLivedConnections
 */
function wlsHttpWebSocketReadStep(
    mixed $conn,
    int $connId,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
    array &$longLivedConnections,
    array &$connectionPeerIps,
    array &$writeZeroProgress,
): void {
    if (!\is_resource($conn)
        || !isset($connections[$connId])
        || $connections[$connId] !== $conn
        || !wlsHttpIsActiveWebSocketConnection($longLivedConnections[$connId] ?? null)
    ) {
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId],
            $longLivedConnections[$connId],
            $connectionPeerIps[$connId],
            $writeZeroProgress[$connId],
        );
        return;
    }

    $registration = $longLivedConnections[$connId];
    $bytes = (string)($requestBuffers[$connId] ?? '');
    $requestBuffers[$connId] = '';
    $frameResumePending = ($registration['resume_pending'] ?? false) === true;
    $readPumpPending = ($registration['read_pump_pending'] ?? false) === true
        || $frameResumePending
        || $bytes !== '';
    $readFromStream = false;
    if ($bytes === '' && !$frameResumePending) {
        $bytes = @\fread($conn, 65535);
        $readFromStream = true;
        if ($bytes === false || ($bytes === '' && @\feof($conn))) {
            @\fclose($conn);
            unset(
                $connections[$connId],
                $requestBuffers[$connId],
                $connectionLastActivity[$connId],
                $requestLogged[$connId],
                $writeBuffers[$connId],
                $writableConnections[$connId],
                $pendingClose[$connId],
                $longLivedConnections[$connId],
                $connectionPeerIps[$connId],
                $writeZeroProgress[$connId],
            );
            return;
        }
        if ($bytes === '') {
            $longLivedConnections[$connId]['read_pump_pending'] = false;
            return;
        }
    }

    $result = \Weline\Server\IPC\ControlMessage::webSocketConsumeClientBytes(
        (array)($registration['websocket_state'] ?? []),
        $bytes,
    );
    $longLivedConnections[$connId]['websocket_state'] = $result['state'];
    $longLivedConnections[$connId]['resume_pending'] =
        ($result['frame_budget_exhausted'] ?? false) === true;
    $longLivedConnections[$connId]['read_pump_pending'] = $readFromStream
        ? \strlen($bytes) === 65535
        : $readPumpPending;
    if ($bytes !== '') {
        $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();
    }

    if ($result['outbound'] !== []) {
        $writeBuffers[$connId] = ($writeBuffers[$connId] ?? '') . \implode('', $result['outbound']);
        $writableConnections[$connId] = $conn;
    }
    if (($result['error_code'] ?? null) !== null) {
        WlsLogger::warning_(
            'WebSocket 协议错误，关闭连接 (connId: ' . $connId
            . ', close_code: ' . (int)$result['error_code'] . ')'
        );
    }
    if (($result['close_transport'] ?? false) !== true) {
        return;
    }

    if (($writeBuffers[$connId] ?? '') !== '') {
        $pendingClose[$connId] = true;
        return;
    }

    @\fclose($conn);
    unset(
        $connections[$connId],
        $requestBuffers[$connId],
        $connectionLastActivity[$connId],
        $requestLogged[$connId],
        $writeBuffers[$connId],
        $writableConnections[$connId],
        $pendingClose[$connId],
        $longLivedConnections[$connId],
        $connectionPeerIps[$connId],
        $writeZeroProgress[$connId],
    );
}

/**
 * Peek for TLS ClientHello on a plaintext Worker; complete a short TLS session
 * and 308 to WLS_PUBLIC_ORIGIN so HSTS/HTTPS-First browsers 跟跳 instead of
 * ERR_CONNECTION_RESET.
 *
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @param array<int, bool> $http1ContinueSent
 * @param array<int, string> $writeBuffers
 * @param array<int, resource> $writableConnections
 * @param array<int, true> $pendingClose
 */
function wlsHttpBounceTlsClientHelloToPublicOriginIfNeeded(
    mixed $conn,
    int $connId,
    int $workerListenPort,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    array &$http1ContinueSent,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
): bool {
    if (!\is_resource($conn) || $workerListenPort < 1) {
        return false;
    }

    $peek = '';
    // Prefer STREAM_PEEK only. socket_import_stream on an accepted client can
    // leave the PHP stream unreadable to later stream_select (macOS hang).
    $wasBlockingPeek = true;
    try {
        $metaPeek = @\stream_get_meta_data($conn);
        $wasBlockingPeek = (bool)($metaPeek['blocked'] ?? true);
    } catch (\Throwable) {
        $wasBlockingPeek = true;
    }
    @\stream_set_blocking($conn, false);
    if (\defined('STREAM_PEEK')) {
        $streamPeek = @\stream_socket_recvfrom($conn, 65536, \STREAM_PEEK);
        if (\is_string($streamPeek) && $streamPeek !== '') {
            $peek = $streamPeek;
        }
    }
    @\stream_set_blocking($conn, $wasBlockingPeek);

    if ($peek === '') {
        // Data not here yet (eager post-accept read) — wait for next readable.
        return false;
    }

    if (!\Weline\Server\Service\Edge\Nginx\PlaintextWorkerTlsPublicOriginBounce::isTlsHandshakePrefix($peek)) {
        return false;
    }
    // Pure-WLS owns https://host:workerPort — only managed Nginx bounces TLS-on-plaintext.
    if (!\Weline\Server\Service\Edge\Nginx\PlaintextWorkerPublicHttpsRedirect::isManagedNginxEdge()) {
        return false;
    }

    $publicOrigin = \trim((string)($_SERVER['WLS_PUBLIC_ORIGIN'] ?? ''));
    $sni = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerTlsPublicOriginBounce::sniFromClientHelloPeek($peek);
    $fallbackHost = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerTlsPublicOriginBounce::preferredHostFromPublicOrigin($publicOrigin);
    $pair = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerTlsPublicOriginBounce::resolveCertificatePair(
        $sni !== '' ? $sni : $fallbackHost
    );
    if ($pair === null && $fallbackHost !== '' && $sni !== $fallbackHost) {
        $pair = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerTlsPublicOriginBounce::resolveCertificatePair($fallbackHost);
    }

    $rstClose = static function (
        mixed $conn,
        int $connId,
        array &$connections,
        array &$requestBuffers,
        array &$connectionLastActivity,
        array &$requestLogged,
        array &$http1ContinueSent,
        array &$writeBuffers,
        array &$writableConnections,
        array &$pendingClose,
    ): void {
        if (\function_exists('socket_import_stream')) {
            $native = @\socket_import_stream($conn);
            if ($native instanceof \Socket) {
                @\socket_set_option($native, \SOL_SOCKET, \SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
            }
        }
        @\fclose($conn);
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $http1ContinueSent[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );
    };

    if ($pair === null) {
        // No cert to speak TLS — fail closed fast (same as prior RST path).
        $rstClose(
            $conn,
            $connId,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $http1ContinueSent,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
        );
        return true;
    }

    $cryptoMethod = 0;
    if (\defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER')) {
        $cryptoMethod |= \STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
    }
    if (\defined('STREAM_CRYPTO_METHOD_TLSv1_2_SERVER')) {
        $cryptoMethod |= \STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
    }
    if ($cryptoMethod === 0) {
        $cryptoMethod = \STREAM_CRYPTO_METHOD_TLS_SERVER;
    }

    foreach ([
        'local_cert' => $pair['local_cert'],
        'local_pk' => $pair['local_pk'],
        'verify_peer' => false,
        'verify_peer_name' => false,
        'allow_self_signed' => true,
        'disable_compression' => true,
        'SNI_enabled' => false,
        'crypto_method' => $cryptoMethod,
    ] as $opt => $val) {
        @\stream_context_set_option($conn, 'ssl', $opt, $val);
    }

    @\stream_set_blocking($conn, true);
    @\stream_set_timeout($conn, 2);
    $cryptoOk = @\stream_socket_enable_crypto($conn, true, $cryptoMethod);
    if ($cryptoOk !== true) {
        $rstClose(
            $conn,
            $connId,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $http1ContinueSent,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
        );
        return true;
    }

    // Best-effort: read request line/headers for path-preserving Location.
    $raw = '';
    $deadline = \wlsWorkerMonotonicNow() + 1.0;
    while (\wlsWorkerMonotonicNow() < $deadline && !\str_contains($raw, "\r\n\r\n") && \strlen($raw) < 16384) {
        $chunk = @\fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    $target = '/';
    $hostHeader = $sni !== '' ? $sni . ':' . $workerListenPort : '';
    if ($raw !== '') {
        $lineEnd = \strpos($raw, "\r\n");
        if ($lineEnd !== false) {
            $requestLine = \substr($raw, 0, $lineEnd);
            if (\preg_match('/\A[A-Z]+\s+(\S+)\s+HTTP\//', $requestLine, $m) === 1) {
                $target = (string)$m[1];
            }
        }
        if (\preg_match('/(?:^|\r\n)Host:\s*([^\r\n]+)/i', $raw, $hm) === 1) {
            $hostHeader = \trim((string)$hm[1]);
        }
    }
    if ($hostHeader === '' && $fallbackHost !== '') {
        $hostHeader = $fallbackHost . ':' . $workerListenPort;
    }

    $location = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerPublicHttpsRedirect::locationOrNull(
        $hostHeader,
        $workerListenPort,
        $publicOrigin,
        $target,
        (string)($_SERVER['WLS_EDGE_ADAPTER'] ?? ''),
    );
    if ($location === null && $publicOrigin !== '') {
        try {
            $origin = \Weline\Server\Service\Edge\Nginx\ManagedNginxPublicOrigin::normalize($publicOrigin);
        } catch (\Throwable) {
            $origin = \rtrim($publicOrigin, '/');
        }
        $path = \str_starts_with($target, '/') ? $target : '/';
        $location = $origin . ($path === '/' ? '/' : $path);
    }
    if (!\is_string($location) || $location === '') {
        $location = $fallbackHost !== '' ? ('https://' . $fallbackHost . '/') : 'https://localhost/';
    }

    $response = "HTTP/1.1 308 Permanent Redirect\r\n"
        . 'Location: ' . $location . "\r\n"
        . "Cache-Control: no-store\r\n"
        . "Content-Length: 0\r\n"
        . "Connection: close\r\n\r\n";
    @\fwrite($conn, $response);
    @\fclose($conn);
    unset(
        $connections[$connId],
        $requestBuffers[$connId],
        $connectionLastActivity[$connId],
        $requestLogged[$connId],
        $http1ContinueSent[$connId],
        $writeBuffers[$connId],
        $writableConnections[$connId],
        $pendingClose[$connId]
    );

    return true;
}

/**
 * Step-2: 普通 HTTP 连接读阶段推进。
 *
 * @param array<int, array<string, mixed>> $activeFibers
 * @param array<int, array<string, mixed>> $longLivedConnections
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @return array{closed: bool, request_ready: bool, raw_request?: string, frame?: array<string,mixed>}
 */
function wlsHttpReadStep(
    mixed $conn,
    int $connId,
    bool $isFrontend,
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    array &$activeFibers,
    array &$longLivedConnections,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    int &$requestCount,
    int &$activeRequests,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
    array &$connectionPeerIps,
    array &$connectionTrustedProxy,
    int $maxRequestHeaderBytes,
    int $maxRequestBodyBytes,
    int $maxBufferedRequestBytes,
    string $runtimeTopology,
    string $proxyAuthenticationSecret,
    array &$http1ContinueSent,
    int $workerListenPort = 0,
    array &$fiberResults = [],
): array {
    if (!\is_resource($conn) || !isset($connections[$connId]) || $connections[$connId] !== $conn) {
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $http1ContinueSent[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );
        if (isset($longLivedConnections[$connId])) {
            unset($longLivedConnections[$connId]);
        }
        wlsCancelActiveFiberForHttpConnection(
            $activeFibers,
            $connId,
            $fiberScheduler,
            $activeRequests,
            $fiberResults
        );
        return ['closed' => true, 'request_ready' => false];
    }

    if (\Weline\Server\Service\ConnectionReadWriteGuard::shouldDeferRead(
        $writeBuffers,
        $pendingClose,
        $connId,
        isset($activeFibers[$connId])
    )) {
        return ['closed' => false, 'request_ready' => false];
    }

    // Empty buffer + TLS ClientHello: terminate TLS then 308 to public HTTPS.
    // Do not fread first — enable_crypto needs ClientHello still in the kernel.
    if (($requestBuffers[$connId] ?? '') === ''
        && $workerListenPort > 0
        && wlsHttpBounceTlsClientHelloToPublicOriginIfNeeded(
            $conn,
            $connId,
            $workerListenPort,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $http1ContinueSent,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
        )
    ) {
        return ['closed' => true, 'request_ready' => false];
    }

    $bufferedFrame = null;
    if (isset($connectionPeerIps[$connId]) && ($requestBuffers[$connId] ?? '') !== '') {
        $bufferedFrame = wlsParseHttpRequestFrame(
            $requestBuffers[$connId],
            $maxRequestHeaderBytes,
            $maxRequestBodyBytes,
        );
    }

    $data = '';
    if (!\is_array($bufferedFrame) || ($bufferedFrame['status'] ?? '') === 'incomplete') {
        $data = @\fread($conn, 65535);
    }
    if ($data === false) {
        @\fclose($conn);
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $http1ContinueSent[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );
        if (isset($longLivedConnections[$connId])) {
            unset($longLivedConnections[$connId]);
            WlsLogger::info_("客户端断开，长连接已清理 (connId: {$connId}, 剩余长连接数: " . \count($longLivedConnections) . ")");
        }
        if (wlsCancelActiveFiberForHttpConnection(
            $activeFibers,
            $connId,
            $fiberScheduler,
            $activeRequests,
            $fiberResults
        )) {
            WlsLogger::info_("客户端断开，Fiber 已清理 (connId: {$connId}, 剩余活跃 Fiber: " . \count($activeFibers) . ")");
        }
        return ['closed' => true, 'request_ready' => false];
    }
    if ($data === '' && (!\is_array($bufferedFrame) || ($bufferedFrame['status'] ?? '') === 'incomplete')) {
        if (@\feof($conn)) {
            @\fclose($conn);
            unset(
                $connections[$connId],
                $requestBuffers[$connId],
                $connectionLastActivity[$connId],
                $requestLogged[$connId],
                $http1ContinueSent[$connId],
                $writeBuffers[$connId],
                $writableConnections[$connId],
                $pendingClose[$connId]
            );
            if (isset($longLivedConnections[$connId])) {
                unset($longLivedConnections[$connId]);
            }
            wlsCancelActiveFiberForHttpConnection(
                $activeFibers,
                $connId,
                $fiberScheduler,
                $activeRequests,
                $fiberResults
            );
            return ['closed' => true, 'request_ready' => false];
        }
        // 非阻塞 socket 空读只表示“当前无数据可读”，并不等于连接断开。
        // 若在此直接关闭，会导致 SSE 长连接被误杀并触发浏览器重连。
        return ['closed' => false, 'request_ready' => false];
    }

    if ($data !== '') {
        $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();
        \Weline\Server\Security\ConnectionAcceptGatePool::instanceOrNull()?->beginRequest((string)$connId);
        $requestBuffers[$connId] = ($requestBuffers[$connId] ?? '') . $data;
    } else {
        // A pipelined request may already be fully buffered after the previous
        // response. Start a fresh gate lease without waiting for another
        // kernel-readable edge that may never arrive.
        \Weline\Server\Security\ConnectionAcceptGatePool::instanceOrNull()?->beginRequest((string)$connId);
    }

    if ($runtimeTopology !== 'dispatcher'
        && (\str_starts_with(\Weline\Server\Protocol\ProxyProtocolV2::SIGNATURE, $requestBuffers[$connId])
            || \str_starts_with($requestBuffers[$connId], \Weline\Server\Protocol\ProxyProtocolV2::SIGNATURE))
    ) {
        // Direct/public sockets must never interpret or forward a client-supplied
        // PROXY signature. Reject even a partial signature before HTTP parsing.
        @\fclose($conn);
        unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId]);
        return ['closed' => true, 'request_ready' => false];
    }

    if (!isset($connectionPeerIps[$connId])) {
        $transportPeer = @\stream_socket_get_name($conn, true);
        $transportPeer = \is_string($transportPeer) ? $transportPeer : '';
        $trustedDispatcherBackend = $runtimeTopology === 'dispatcher'
            && \Weline\Server\Protocol\ProxyProtocolV2::isLoopbackPeer($transportPeer);
        if ($trustedDispatcherBackend) {
            try {
                $proxy = \Weline\Server\Protocol\ProxyProtocolV2::consumeFromBuffer(
                    $requestBuffers[$connId],
                    $proxyAuthenticationSecret,
                    true
                );
            } catch (\Throwable) {
                @\fclose($conn);
                unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId]);
                return ['closed' => true, 'request_ready' => false];
            }
            if (($proxy['present'] ?? false) && !($proxy['complete'] ?? false)) {
                return ['closed' => false, 'request_ready' => false];
            }
            $proxyIp = (string)($proxy['source_ip'] ?? '');
            if ($proxyIp !== '' && \filter_var($proxyIp, FILTER_VALIDATE_IP)) {
                $connectionPeerIps[$connId] = $proxyIp;
                $connectionTrustedProxy[$connId] = true;
            }
        }
        if (!isset($connectionPeerIps[$connId])) {
            // Direct topology never interprets client bytes as PROXY metadata.
            // Dispatcher mode also falls back only to the real loopback peer
            // when no authenticated preface was present (health probes).
            $connectionPeerIps[$connId] = $transportPeer;
        }
    }

    if (\strlen($requestBuffers[$connId]) > $maxBufferedRequestBytes) {
        WlsLogger::warning_("请求体过大，拒绝连接 (connId: {$connId}, size: " . \strlen($requestBuffers[$connId]) . ")");
        $errorResponse = wlsHttpFramingErrorResponse(413);
        @\fwrite($conn, $errorResponse);
        @\fclose($conn);
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $http1ContinueSent[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );
        return ['closed' => true, 'request_ready' => false];
    }

    if ($isFrontend && !isset($requestLogged[$connId])) {
        $firstLineEnd = \strpos($requestBuffers[$connId], "\r\n");
        if ($firstLineEnd !== false) {
            $requestLine = \substr($requestBuffers[$connId], 0, $firstLineEnd);
            if (\preg_match('/^(\w+)\s+([^\s]+)/', $requestLine, $matches)) {
                $method = $matches[1];
                $uri = \parse_url($matches[2], PHP_URL_PATH) ?? '/';
                $requestCount++;
                $requestLogPrefix = InternalRequestLabel::buildLogPrefix($requestBuffers[$connId]);
                if ($requestLogPrefix !== '') {
                    $method = $requestLogPrefix . $method;
                }
                if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
                    WlsLogger::info_("→ {$method} {$uri}");
                }
                $requestLogged[$connId] = true;
            }
        }
    }

    $frame = wlsParseHttpRequestFrame(
        $requestBuffers[$connId],
        $maxRequestHeaderBytes,
        $maxRequestBodyBytes,
    );
    wlsQueueHttpContinue($frame, $conn, $connId, $http1ContinueSent, $writeBuffers, $writableConnections);
    if (($frame['status'] ?? '') === 'error') {
        WlsLogger::warning_(
            'Invalid HTTP request framing, reject connection (connId=' . $connId
            . ', reason=' . (string)($frame['error'] ?? 'invalid_framing') . ')'
        );
        @\fwrite($conn, wlsHttpFramingErrorResponse((int)($frame['status_code'] ?? 400)));
        @\fclose($conn);
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $http1ContinueSent[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId]
        );
        return ['closed' => true, 'request_ready' => false];
    }
    if (($frame['status'] ?? '') !== 'complete') {
        return ['closed' => false, 'request_ready' => false];
    }

    \Weline\Server\Security\ConnectionAcceptGatePool::instanceOrNull()?->markRequestComplete((string)$connId);

    $consumed = (int)($frame['consumed'] ?? 0);
    $rawRequest = (string)($frame['request'] ?? '');
    $requestBuffers[$connId] = \substr($requestBuffers[$connId], $consumed);

    return [
        'closed' => false,
        'request_ready' => true,
        'raw_request' => $rawRequest,
        'frame' => $frame,
    ];
}

/**
 * Step-3: 将完整 HTTP 请求投递到 Fiber，并根据同步/挂起分支推进状态。
 *
 * @param object $longLivedProtocolResolver
 * @param array<int, array<string, mixed>> $activeFibers
 * @param array<int, array<string, mixed>> $longLivedConnections
 * @param array<int, resource> $connections
 * @param array<int, string> $requestBuffers
 * @param array<int, float> $connectionLastActivity
 * @param array<int, bool> $requestLogged
 * @param mixed $ipcClient
 * @param array<string, mixed> $fiberResults
 */
function wlsDispatchRequestFiberStep(
    mixed $conn,
    int $connId,
    string $rawRequest,
    string $transportPeer,
    int $fiberMaxActive,
    int $fiberAdmissionQueueWaitMs,
    int $fiberAdmissionQueueDepth,
    int $fiberAdmissionQueueSliceMs,
    array &$fiberAdmissionWaiters,
    int $longLivedMaxActive,
    object $longLivedProtocolResolver,
    array &$activeFibers,
    array &$longLivedConnections,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    int &$activeRequests,
    \Weline\Server\Scheduler\FiberScheduler $fiberScheduler,
    mixed $runtime,
    mixed $runtimeError,
    ?\Weline\Server\Service\WorkerFullPageCacheFastPath $fpcFastPath,
    \Weline\Server\Runtime\Async\AsyncBizAdapters $asyncBizAdapters,
    string $instanceName,
    int $workerId,
    int $port,
    int $requestCount,
    int|float $startTime,
    string $originToken,
    bool $originTokenValidationEnabled,
    string $originTokenHeader,
    bool $originTokenAllowLocal,
    mixed $ipcClient,
    array &$fiberResults,
    bool $WLS_UOPZ_EXIT_GUARD,
    bool $ipcDraining,
    bool &$longLivedSaturationReported,
    bool &$longLivedSaturationCleared,
    float &$lastLongLivedSaturationReport,
    int $longLivedSaturationInterval,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
    int $requestGcInterval,
    int &$lastRequestGcCount,
    int $maxMemoryBytes,
    array &$connectionPeerIps,
    array &$connectionTrustedProxy,
    bool $isFrontend,
    ?array $parsedFrame = null,
): void {
    $staticFastPathStartedAt = wlsWorkerMonotonicNow();
    $policyDecision = \Weline\Server\Security\WorkerPolicyKernel::instance()->evaluate(
        $rawRequest,
        $transportPeer,
        $parsedFrame,
        (bool)($connectionTrustedProxy[$connId] ?? false),
    );

    // Policy deny (host_guard / backend_key / attack / …) must not enter Fiber
    // admission — wrong/stale admin keys and bare /admin would otherwise queue
    // under load and surface as Service Unavailable while holding waiters.
    if (!$policyDecision->allowed) {
        $handleDuration = \round((wlsWorkerMonotonicNow() - $staticFastPathStartedAt) * 1000, 2);
        sendResponseAndCleanup(
            $conn,
            $connId,
            (string)$policyDecision->response,
            $rawRequest,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $ipcClient,
            $instanceName,
            $activeRequests,
            $handleDuration,
            $ipcDraining,
            $longLivedConnections,
            false,
            $writeBuffers,
            $writableConnections,
            $pendingClose,
            true,
            (string)($policyDecision->headers['host'] ?? ''),
            false,
        );
        return;
    }

    if ($policyDecision->allowed) {
        // Managed Nginx owns browser HTTPS. Direct hits on the plaintext Worker
        // listen port (Host host:workerPort) must bounce to the public origin so
        // Scope Kernel allowlist/on and Theme Editor QueryBin never see http.
        $publicHttpsRedirect = \Weline\Server\Service\Edge\Nginx\PlaintextWorkerPublicHttpsRedirect::responseOrNull(
            (string)($policyDecision->headers['host'] ?? ''),
            $port,
            (string)($_SERVER['WLS_PUBLIC_ORIGIN'] ?? ''),
            (string)$policyDecision->target,
            (string)($_SERVER['WLS_EDGE_ADAPTER'] ?? ''),
        );
        if ($publicHttpsRedirect !== null) {
            $handleDuration = \round((wlsWorkerMonotonicNow() - $staticFastPathStartedAt) * 1000, 2);
            sendResponseAndCleanup(
                $conn,
                $connId,
                $publicHttpsRedirect,
                $rawRequest,
                $connections,
                $requestBuffers,
                $connectionLastActivity,
                $requestLogged,
                $ipcClient,
                $instanceName,
                $activeRequests,
                $handleDuration,
                $ipcDraining,
                $longLivedConnections,
                false,
                $writeBuffers,
                $writableConnections,
                $pendingClose,
                false,
                (string)($policyDecision->headers['host'] ?? ''),
                false,
            );
            return;
        }

        // Cache execution facts are part of the same immutable decision as the
        // mandatory policy digest. No descriptor scan or Env lookup occurs on
        // this hot path, including immediately after an atomic policy switch.
        $staticCacheEnabled = $policyDecision->staticProcessCacheEnabled();
        $fpcCacheEnabled = $policyDecision->fpcCacheEnabled();
        $staticFastResponse = $staticCacheEnabled
            ? \Weline\Server\Service\WorkerStaticResponseL1::lookup($policyDecision)
            : null;
        if ($staticFastResponse !== null) {
            $staticFastResponse = wlsMaybeCompressStaticHttpResponse($staticFastResponse, $rawRequest);
            $handleDuration = \round((wlsWorkerMonotonicNow() - $staticFastPathStartedAt) * 1000, 2);
            $staticFastResponse = injectWlsProcessTimeHeader($staticFastResponse, $handleDuration);
            sendResponseAndCleanup(
                $conn,
                $connId,
                $staticFastResponse,
                $rawRequest,
                $connections,
                $requestBuffers,
                $connectionLastActivity,
                $requestLogged,
                $ipcClient,
                $instanceName,
                $activeRequests,
                $handleDuration,
                $ipcDraining,
                $longLivedConnections,
                false,
                $writeBuffers,
                $writableConnections,
                $pendingClose,
                false,
                (string)($policyDecision->headers['host'] ?? ''),
                $policyDecision->keepAlive(),
            );
            return;
        }

        if ($fpcCacheEnabled
            && $fpcFastPath instanceof \Weline\Server\Service\WorkerFullPageCacheFastPath
        ) {
            $forwardedScheme = \strtolower(\trim(\explode(
                ',',
                (string)($policyDecision->headers['x-forwarded-proto'] ?? ''),
                2,
            )[0] ?? ''));
            $fpcScheme = $policyDecision->trustedProxy && $forwardedScheme === 'https'
                ? 'https'
                : 'http';
            $fpcHit = $fpcFastPath->lookup($policyDecision, $fpcScheme);
            if ($fpcHit !== null) {
                $handleDuration = \round((wlsWorkerMonotonicNow() - $staticFastPathStartedAt) * 1000, 2);
                $fpcResponse = wlsDecorateFormattedFpcFastResponseForPerformancePanel(
                    (string)$fpcHit['response'],
                    $rawRequest,
                    $handleDuration,
                    $workerId,
                    $port,
                    (string)$fpcHit['source'],
                );
                sendResponseAndCleanup(
                    $conn,
                    $connId,
                    $fpcResponse,
                    $rawRequest,
                    $connections,
                    $requestBuffers,
                    $connectionLastActivity,
                    $requestLogged,
                    $ipcClient,
                    $instanceName,
                    $activeRequests,
                    $handleDuration,
                    $ipcDraining,
                    $longLivedConnections,
                    false,
                    $writeBuffers,
                    $writableConnections,
                    $pendingClose,
                    false,
                    (string)($policyDecision->headers['host'] ?? ''),
                    $policyDecision->keepAlive(),
                    true,
                );
                return;
            }
        }
    }

    // GC, request-log parsing and dynamic protocol detection are below both
    // immutable cache gates. Hot Static/FPC traffic never pays these costs.
    if ($requestGcInterval > 0 && $requestCount - $lastRequestGcCount >= $requestGcInterval) {
        $lastRequestGcCount = $requestCount;
        $compaction = wlsCompactWorkerMemoryCaches('request_interval', $maxMemoryBytes, 0.70, 16 * 1024 * 1024);
        $currentMemory = \memory_get_usage(true);
        $memoryPeak = \memory_get_peak_usage(true);
        $runtimeCompactions = (array)($compaction['runtime_cache_compactions'] ?? []);
        $staticCacheCompaction = (array)($compaction['static_file_cache'] ?? []);
        if (
            ($compaction['cycles'] ?? 0) > 0
            || ($compaction['trimmed_bytes'] ?? 0) > 0
            || (int)($runtimeCompactions['cleared_process_caches'] ?? 0) > 0
            || ($staticCacheCompaction['cleared'] ?? false)
            || $currentMemory > 150 * 1024 * 1024
        ) {
            WlsLogger::debug_(
                '[GC] request_compact worker=http requests=' . $requestCount
                . ' cycles=' . (int)($compaction['cycles'] ?? 0)
                . ' trimmed=' . (int)($compaction['trimmed_bytes'] ?? 0)
                . ' memory=' . \round($currentMemory / 1024 / 1024, 1) . 'MB'
                . ' peak=' . \round($memoryPeak / 1024 / 1024, 1) . 'MB'
                . ' static=' . (($staticCacheCompaction['cleared'] ?? false) ? 'cleared' : 'kept')
                . ':' . (int)($staticCacheCompaction['count'] ?? 0)
                . ':' . (int)($staticCacheCompaction['size'] ?? 0)
                . ' runtime=' . (\json_encode($runtimeCompactions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}')
            );
        }
        foreach (\array_keys($connectionPeerIps) as $peerConnId) {
            if (!isset($connections[$peerConnId])) {
                unset($connectionPeerIps[$peerConnId], $connectionTrustedProxy[$peerConnId]);
            }
        }
    }

    if (!$isFrontend) {
        $uri = $policyDecision->allowed ? $policyDecision->path : '/';
        $method = $policyDecision->allowed ? $policyDecision->method : 'GET';
        if (!$policyDecision->allowed && \preg_match('/^\w+\s+([^\s]+)/', $rawRequest, $matches)) {
            $uri = \parse_url($matches[1], PHP_URL_PATH) ?? '/';
        }
        if (!$policyDecision->allowed && \preg_match('/^(\w+)\s+/', $rawRequest, $matches)) {
            $method = $matches[1];
        }
        $requestLogPrefix = InternalRequestLabel::buildLogPrefix($rawRequest);
        if ($requestLogPrefix !== '') {
            $method = $requestLogPrefix . $method;
        }
        WlsLogger::debug_("收到请求: {$method} {$uri} (connId: {$connId}, requestCount: {$requestCount})");
    }

    $longLivedDetection = $longLivedProtocolResolver->detect($rawRequest);
    $isLongLived = ($longLivedDetection['is_long_lived'] ?? false) === true;
    $requestProtocol = (string) ($longLivedDetection['protocol'] ?? 'http');
    $isSseProtocolRequest = ($requestProtocol === 'sse');
    $applyLongLivedLimit = !$isSseProtocolRequest;

    wlsFiberAdmissionRefreshAdaptiveMaxActive($fiberMaxActive, $activeFibers, $fiberAdmissionWaiters);
    $activeAdmissionFibers = wlsCountActiveFibersForAdmission($activeFibers, $fiberAdmissionWaiters);
    if (!$isSseProtocolRequest && $fiberMaxActive > 0) {
        if (!wlsFiberAdmissionQueueHasRoom(
            wlsCountFiberAdmissionWaiters($fiberAdmissionWaiters),
            $fiberAdmissionQueueDepth,
            $fiberMaxActive
        )) {
            $activeRequests--;
            $resp = wlsFiberAdmissionUnavailableResponse('queue_full');
            @\fwrite($conn, $resp);
            @\fclose($conn);
            unset(
                $connections[$connId],
                $requestBuffers[$connId],
                $connectionLastActivity[$connId],
                $requestLogged[$connId],
                $writeBuffers[$connId],
                $writableConnections[$connId],
                $pendingClose[$connId]
            );
            WlsLogger::warning_(
                "Fiber 准入队列已满 (max_active={$fiberMaxActive}, depth={$fiberAdmissionQueueDepth}, "
                . "active={$activeAdmissionFibers})，拒绝请求 (connId: {$connId})"
            );
            return;
        }
    }
    // Memory Gate after queue_full: soft miss prefers delay; hard floor / full wait → 503.
    // Queued Fibers re-check inside wlsAwaitFiberAdmissionSlot.
    if (!$isSseProtocolRequest) {
        if ($fiberMaxActive <= 0) {
            $memoryGate = wlsFiberAdmissionWaitForMemoryOrReject(
                $fiberAdmissionQueueWaitMs,
                $fiberAdmissionQueueSliceMs
            );
            if (($memoryGate['admit'] ?? false) !== true) {
                $activeRequests--;
                \Weline\Server\Service\WorkerResponseMemoryGuard::noteAdmissionMemoryReject();
                $resp = wlsFiberAdmissionUnavailableResponse('memory_pressure');
                @\fwrite($conn, $resp);
                @\fclose($conn);
                unset(
                    $connections[$connId],
                    $requestBuffers[$connId],
                    $connectionLastActivity[$connId],
                    $requestLogged[$connId],
                    $writeBuffers[$connId],
                    $writableConnections[$connId],
                    $pendingClose[$connId]
                );
                WlsLogger::warning_(
                    'Fiber 准入内存门闩拒绝 (unlimited, headroom='
                    . (int)($memoryGate['absolute_headroom_bytes'] ?? 0)
                    . ', critical=' . ((($memoryGate['critical'] ?? false) === true) ? '1' : '0')
                    . ', connId: ' . $connId . ')'
                );
                return;
            }
        } else {
            // Reserve waiter slot before Fiber start so depth accounting closes races.
            $fiberAdmissionWaiters[$connId] = true;
        }
    }

    // 长连分层：见 SseMatcher / ProtocolResolver；protocol===sse 时与 worker_ssl 一样走写队列 + SseContext 回调。
    if ($isLongLived) {
        $layer = (string)($longLivedDetection['layer'] ?? 'unknown');
        $protocol = (string)($longLivedDetection['protocol'] ?? 'long-lived');
        WlsLogger::info_("长链分层命中: layer={$layer}, protocol={$protocol}, connId={$connId}");

        $quotaLongLivedCount = wlsDrainConnectionCounters(
            $longLivedConnections,
        )['quota_connections'];
        if ($applyLongLivedLimit
            && $longLivedMaxActive > 0
            && $quotaLongLivedCount >= $longLivedMaxActive
        ) {
            $isWorkspaceStreamSse = $isSseProtocolRequest && \str_contains($rawRequest, '/stream-sse');
            if ($isWorkspaceStreamSse) {
                $waitDeadline = wlsWorkerMonotonicNow() + 1.2;
                while (wlsWorkerMonotonicNow() < $waitDeadline
                    && $quotaLongLivedCount >= $longLivedMaxActive
                ) {
                    foreach (\array_keys($longLivedConnections) as $llConnId) {
                        $llConn = $connections[$llConnId] ?? null;
                        if (!$llConn || !\is_resource($llConn)) {
                            unset($longLivedConnections[$llConnId]);
                        }
                    }
                    $quotaLongLivedCount = wlsDrainConnectionCounters(
                        $longLivedConnections,
                    )['quota_connections'];
                    if ($quotaLongLivedCount < $longLivedMaxActive) {
                        break;
                    }
                    \Weline\Framework\Runtime\SchedulerSystem::yieldDelay(50);
                }
            }
        }

        if ($applyLongLivedLimit
            && $longLivedMaxActive > 0
            && $quotaLongLivedCount >= $longLivedMaxActive
        ) {
            unset($fiberAdmissionWaiters[$connId]);
            $activeRequests--;
            $body = 'Too Many Long Connections - Retry Shortly';
            $resp = "HTTP/1.1 429 Too Many Requests\r\nContent-Type: text/plain; charset=utf-8\r\nRetry-After: 2\r\nContent-Length: " . \strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
            @\fwrite($conn, $resp);
            @\fclose($conn);
            unset(
                $connections[$connId],
                $requestBuffers[$connId],
                $connectionLastActivity[$connId],
                $requestLogged[$connId],
                $writeBuffers[$connId],
                $writableConnections[$connId],
                $pendingClose[$connId]
            );
            WlsLogger::warning_("长连接池已满 (max_long_lived={$longLivedMaxActive})，拒绝长连接请求 (connId: {$connId})");
            return;
        }

        $longLivedConnections[$connId] = [
            'type' => $protocol,
            'start' => \time(),
            'quota_exempt' => !$applyLongLivedLimit,
        ];
        if (\in_array(\strtolower($protocol), ['websocket', 'ws'], true)) {
            $longLivedConnections[$connId]['upgraded'] = false;
            $longLivedConnections[$connId]['websocket_state'] =
                \Weline\Server\IPC\ControlMessage::webSocketInitialState();
            $longLivedConnections[$connId]['resume_pending'] = false;
            $longLivedConnections[$connId]['read_pump_pending'] = false;
        }
        if ($applyLongLivedLimit) {
            WlsLogger::info_("长连接槽位已分配 (connId: {$connId}, protocol: {$protocol}, 当前长连接数: " . \count($longLivedConnections) . ")");
        } else {
            WlsLogger::info_("SSE 长连接不参与 long_lived_max_active 限制 (connId: {$connId}, protocol: {$protocol})");
        }
    }

    $handleStartTime = wlsWorkerMonotonicNow();
    $fiberConnId = $connId;
    $fiberConn = $conn;
    $requestFiber = new \Fiber(function () use (
        $rawRequest, $runtime, $runtimeError, $asyncBizAdapters, $instanceName, $workerId, $port,
        $requestCount, &$activeRequests, &$connections, $startTime,
        $originToken, $originTokenValidationEnabled, $originTokenHeader, $originTokenAllowLocal,
        $fiberConn, $fiberConnId, &$connectionLastActivity, &$requestBuffers, &$requestLogged,
        $ipcClient, &$fiberResults, $WLS_UOPZ_EXIT_GUARD,
        $isSseProtocolRequest,
        $transportPeer,
        $policyDecision,
        &$writeBuffers,
        &$writableConnections,
        &$pendingClose,
        &$longLivedConnections,
        &$activeFibers,
        &$fiberAdmissionWaiters,
        $fiberMaxActive,
        $fiberAdmissionQueueWaitMs,
        $fiberAdmissionQueueSliceMs,
        $handleStartTime,
    ) {
        try {
            wlsFiberRequestContextEnter($fiberConn, $fiberConnId);
            if (!$isSseProtocolRequest && $fiberMaxActive > 0) {
                $admissionRejectReason = null;
                $admitted = wlsAwaitFiberAdmissionSlot(
                    $activeFibers,
                    $fiberAdmissionWaiters,
                    $fiberConnId,
                    $fiberMaxActive,
                    $fiberAdmissionQueueWaitMs,
                    $fiberAdmissionQueueSliceMs,
                    null,
                    5000,
                    $admissionRejectReason
                );
                if (!$admitted) {
                    $reason = ($admissionRejectReason === 'memory_pressure')
                        ? 'memory_pressure'
                        : 'timeout';
                    if ($reason === 'memory_pressure') {
                        \Weline\Server\Service\WorkerResponseMemoryGuard::noteAdmissionMemoryReject();
                    }
                    WlsLogger::warning_(
                        "Fiber 准入排队拒绝 reason={$reason} (max_active={$fiberMaxActive}, "
                        . "wait_ms={$fiberAdmissionQueueWaitMs}, connId: {$fiberConnId})"
                    );
                    return wlsFiberAdmissionUnavailableResponse($reason);
                }
            } elseif (!$isSseProtocolRequest) {
                unset($fiberAdmissionWaiters[$fiberConnId]);
                // Unlimited path already waited at accept; final soft re-check only.
                $memoryGate = wlsFiberAdmissionMemoryGateEvaluate(true);
                if (($memoryGate['admit'] ?? false) !== true) {
                    \Weline\Server\Service\WorkerResponseMemoryGuard::noteAdmissionMemoryReject();
                    WlsLogger::warning_(
                        'Fiber 准入内存门闩拒绝 (unlimited max_active recheck, connId: ' . $fiberConnId . ')'
                    );
                    return wlsFiberAdmissionUnavailableResponse('memory_pressure');
                }
            } else {
                unset($fiberAdmissionWaiters[$fiberConnId]);
            }
            // Generic downloads and SSE share the same bounded, Fiber-owned
            // non-blocking transport writer.
            \Weline\Framework\Http\Sse\SseContext::setWriteCallback(
                static function (string $data) use (
                    $fiberConnId,
                    $fiberConn,
                    &$connections,
                    &$requestBuffers,
                    &$connectionLastActivity,
                    &$requestLogged,
                    &$writeBuffers,
                    &$writableConnections,
                    &$pendingClose
                ): bool {
                    return wlsHttpEnqueueSseWriteAndAwaitDrain(
                        $fiberConnId,
                        $fiberConn,
                        $data,
                        $connections,
                        $requestBuffers,
                        $connectionLastActivity,
                        $requestLogged,
                        $writeBuffers,
                        $writableConnections,
                        $pendingClose
                    );
                }
            );
            \Weline\Framework\Http\Sse\SseContext::setAliveCallback(
                static function () use (
                    $fiberConnId,
                    $fiberConn,
                    &$connections,
                    &$pendingClose
                ): bool {
                    return wlsHttpIsSseClientConnected(
                        $fiberConnId,
                        $fiberConn,
                        $connections,
                        $pendingClose
                    );
                }
            );
            \Weline\Server\Service\WorkerMemoryExhaustionResponder::attach($fiberConn);
            $admissionWaitMs = \round((wlsWorkerMonotonicNow() - $handleStartTime) * 1000, 2);
            return handleRequest(
                $rawRequest,
                $runtime,
                $runtimeError,
                $asyncBizAdapters,
                $instanceName,
                $workerId,
                $port,
                $requestCount,
                $activeRequests,
                \count($connections),
                $startTime,
                $originToken,
                $originTokenValidationEnabled,
                $originTokenHeader,
                $originTokenAllowLocal,
                $transportPeer,
                $policyDecision,
                $longLivedConnections,
                0,
                $admissionWaitMs,
            );
        } catch (\Weline\Framework\Runtime\RequestExitException $e) {
            if (wlsFiberBoundaryResultWritable(\Fiber::getCurrent())) {
                $fiberResults[$fiberConnId] = [
                    'request_exit' => true,
                    'exit_code' => $e->getExitCode(),
                ];
            }
            throw $e;
        } catch (\Error $e) {
            if ($WLS_UOPZ_EXIT_GUARD && \str_contains($e->getMessage(), 'uopz')) {
                WlsLogger::warning_(
                    '请求内 exit()/die() 已由 uopz 拦截，返回 500（请改用 \\Weline\\Framework\\Runtime\\System::exit）'
                );
                return "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/plain; charset=UTF-8\r\n"
                    . "Connection: close\r\nContent-Length: 52\r\n\r\n"
                    . "Internal error: exit()/die() not allowed in WLS request\n";
            }
            if (wlsFiberBoundaryResultWritable(\Fiber::getCurrent())) {
                $fiberResults[$fiberConnId] = ['failure' => $e];
            }
            throw $e;
        } catch (\Throwable $e) {
            if (wlsFiberBoundaryResultWritable(\Fiber::getCurrent())) {
                $fiberResults[$fiberConnId] = ['failure' => $e];
            }
            throw $e;
        } finally {
            unset($fiberAdmissionWaiters[$fiberConnId]);
            \Weline\Server\Service\WorkerMemoryExhaustionResponder::detach($fiberConn);
            $leaveFailure = null;
            try {
                wlsFiberRequestContextLeave();
            } catch (\Throwable $e) {
                $leaveFailure = $e;
                if (wlsFiberBoundaryResultWritable(\Fiber::getCurrent())) {
                    $fiberResults[$fiberConnId] = ['failure' => $e];
                }
            }
            wlsResetLongRunningExecutionLimit();
            if ($leaveFailure !== null) {
                throw $leaveFailure;
            }
        }
    });

    $fiberScheduler->registerFiber();
    try {
        $requestFiber->start();
    } catch (\Weline\Framework\Runtime\RequestExitException) {
    } catch (\Throwable $e) {
        unset($fiberAdmissionWaiters[$connId]);
        WlsLogger::error_("Fiber 启动异常: " . $e->getMessage());
    }

    if ($requestFiber->isTerminated()) {
        $fiberScheduler->unregisterFiber();
        wlsFinalizeTerminatedFiberResponseStep(
            $requestFiber,
            $conn,
            $connId,
            $fiberResults,
            $rawRequest,
            $handleStartTime,
            $connections,
            $requestBuffers,
            $connectionLastActivity,
            $requestLogged,
            $ipcClient,
            $instanceName,
            $activeRequests,
            $ipcDraining,
            $longLivedConnections,
            $isSseProtocolRequest,
            $writeBuffers,
            $writableConnections,
            $pendingClose
        );
        return;
    }

    if (!$requestFiber->isSuspended()) {
        return;
    }

    try {
        $suspendedFiberContext = \Weline\Framework\Runtime\WlsFiberContext::captureForFiber($requestFiber);
    } catch (\Throwable $captureFailure) {
        \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
            'request_fiber_initial_capture_failure'
        );
        WlsLogger::error_(
            'Initial Request Fiber capture failed; Worker quarantine requested: '
            . $captureFailure->getMessage()
        );
        $retired = wlsRetireRequestFiber(
            $requestFiber,
            null,
            'initial_context_capture_failure',
            $fiberScheduler,
        );
        if ($retired) {
            \Weline\Framework\Runtime\FiberTeardown::release($requestFiber);
        }
        // Whether or not the unwind finished, the Fiber is now either dead or
        // retained by the retirement ledger; dropping the connection tables
        // can no longer force-close it. A retiring Fiber cannot write boundary
        // results, so the connId entry is safe to forget for reuse.
        $fiberScheduler->unregisterFiber();
        wlsForgetFiberBoundaryResult($fiberResults, $connId);
        unset($fiberAdmissionWaiters[$connId]);
        $activeRequests = \max(0, $activeRequests - 1);
        if (\is_resource($conn)) {
            @\fclose($conn);
        }
        unset(
            $connections[$connId],
            $requestBuffers[$connId],
            $connectionLastActivity[$connId],
            $requestLogged[$connId],
            $writeBuffers[$connId],
            $writableConnections[$connId],
            $pendingClose[$connId],
            $longLivedConnections[$connId]
        );
        return;
    }

    $fiberActivityWall = \time();
    $fiberActivityMonotonicNs = \Weline\Server\Runtime\WorkerFiberContextTracker::monotonicNowNs();
    $activeFibers[$connId] = [
        'fiber' => $requestFiber,
        'conn' => $conn,
        'rawRequest' => $rawRequest,
        'handleStartTime' => $handleStartTime,
        'context' => $suspendedFiberContext,
        'suspended_at' => $fiberActivityWall,
        'last_activity' => $fiberActivityWall,
        'suspended_at_monotonic_ns' => $fiberActivityMonotonicNs,
        'last_activity_monotonic_ns' => $fiberActivityMonotonicNs,
        'is_long_lived' => $isLongLived,
        'is_sse_protocol' => $isSseProtocolRequest,
        'admission_waiting' => isset($fiberAdmissionWaiters[$connId]),
    ];
    if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
        WlsLogger::info_("请求进入 Fiber 异步模式 (connId: {$connId})");
    }

    // A normal suspended request did not mutate the long-lived registry and
    // must not turn Fiber dispatch into an O(n) connection-table scan. The
    // only non-long-lived exception is a previously reported saturation that
    // still needs its one-shot cleared transition.
    $shouldSampleLongLivedSaturation = $isLongLived
        || ($longLivedSaturationReported && !$longLivedSaturationCleared);
    if (!$shouldSampleLongLivedSaturation || $longLivedMaxActive <= 0) {
        return;
    }

    $now = wlsWorkerMonotonicNow();
    $quotaLongLivedCount = wlsDrainConnectionCounters(
        $longLivedConnections,
    )['quota_connections'];
    $isSaturated = $quotaLongLivedCount >= $longLivedMaxActive;
    if ($isSaturated && !$longLivedSaturationReported && ($now - $lastLongLivedSaturationReport) >= $longLivedSaturationInterval) {
        if ($ipcClient && $ipcClient->isConnected()) {
            $ipcClient->send(\Weline\Server\IPC\ControlMessage::workerSaturation(
                $workerId,
                $port,
                $quotaLongLivedCount,
                $longLivedMaxActive,
                \count($activeFibers),
                $fiberMaxActive
            ));
            $lastLongLivedSaturationReport = $now;
            $longLivedSaturationReported = true;
            $longLivedSaturationCleared = false;
            WlsLogger::warning_(
                "长连接饱和上报 (long_lived_count={$quotaLongLivedCount}, max={$longLivedMaxActive})"
            );
        }
        return;
    }

    if (!$isSaturated && $longLivedSaturationReported && !$longLivedSaturationCleared) {
        if ($ipcClient && $ipcClient->isConnected()) {
            $ipcClient->send(\Weline\Server\IPC\ControlMessage::workerSaturationCleared(
                $workerId,
                $port,
                $quotaLongLivedCount,
                $longLivedMaxActive
            ));
            $longLivedSaturationReported = false;
            $longLivedSaturationCleared = true;
            WlsLogger::info_("长连接饱和解除 (long_lived_count={$quotaLongLivedCount})");
        }
    }
}

/**
 * 发送 HTTP 响应并清理连接状态
 *
 * 从 Fiber 化后的主循环中提取，同时用于同步路径和异步路径（Fiber resume 后）。
 */
function sendResponseAndCleanup(
    mixed $conn,
    int $connId,
    string $response,
    string $rawRequest,
    array &$connections,
    array &$requestBuffers,
    array &$connectionLastActivity,
    array &$requestLogged,
    $ipcClient,
    string $instanceName,
    int &$activeRequests,
    float $handleDuration,
    bool $ipcDraining,
    array &$longLivedConnections,
    bool $isSseProtocolRequest,
    array &$writeBuffers,
    array &$writableConnections,
    array &$pendingClose,
    bool $recordObservability = true,
    ?string $precomputedRequestHost = null,
    ?bool $precomputedKeepAlive = null,
    bool $trustedCacheHit = false,
): void {
    $streamedResponse = \Weline\Framework\Http\WlsStreamedResponse::parseMarker($response);
    $isStreamedResponse = $streamedResponse !== null;
    $response = $isStreamedResponse
        ? ''
        : wlsDecorateFormattedBenchmarkWorkerIdentity($response, $rawRequest);

    // 防御性修正：避免响应里出现 header/body 分隔后多出 leading CRLF，
    // 从而导致 Content-Length 与实际 body 字节数不一致（curl/浏览器会超时等待）。
    $headerEnd = $trustedCacheHit ? false : \strpos($response, "\r\n\r\n");
    if (!$trustedCacheHit && $headerEnd !== false) {
        $headersPart = \substr($response, 0, $headerEnd);
        $bodyPart = \substr($response, $headerEnd + 4);
        if (\preg_match('/^Content-Length:\s*(\d+)/mi', $headersPart, $m)) {
            $contentLength = (int)($m[1] ?? 0);
            $bodyLen = \strlen($bodyPart);
            if ($bodyLen > $contentLength) {
                if (\str_starts_with($bodyPart, "\r\n") && ($bodyLen - 2) === $contentLength) {
                    $bodyPart = \substr($bodyPart, 2);
                    $response = $headersPart . "\r\n\r\n" . $bodyPart;
                } elseif (\str_starts_with($bodyPart, "\n") && ($bodyLen - 1) === $contentLength) {
                    $bodyPart = \substr($bodyPart, 1);
                    $response = $headersPart . "\r\n\r\n" . $bodyPart;
                }
            }
        }
    }

    $responseStatus = $isStreamedResponse ? (int)$streamedResponse['status'] : 200;
    if (!$isStreamedResponse
        && !$trustedCacheHit
        && \preg_match('/^HTTP\/\d\.\d\s+(\d{3})/', $response, $statusMatches)
    ) {
        $responseStatus = (int) $statusMatches[1];
    }

    $webSocketRegistration = $longLivedConnections[$connId] ?? null;
    $isWebSocketRequest = \is_array($webSocketRegistration)
        && \in_array(\strtolower((string)($webSocketRegistration['type'] ?? '')), ['websocket', 'ws'], true);
    $isWebSocketMode = false;
    if ($responseStatus === 101) {
        if ($isWebSocketRequest
            && \Weline\Server\IPC\ControlMessage::webSocketUpgradeAccepted($rawRequest, $response)
        ) {
            $longLivedConnections[$connId]['upgraded'] = true;
            $longLivedConnections[$connId]['websocket_state'] =
                \Weline\Server\IPC\ControlMessage::webSocketInitialState();
            $longLivedConnections[$connId]['resume_pending'] = false;
            $longLivedConnections[$connId]['read_pump_pending'] = false;
            $isWebSocketMode = true;
        } else {
            $body = 'Invalid WebSocket Upgrade';
            $response = "HTTP/1.1 502 Bad Gateway\r\n"
                . "Content-Type: text/plain; charset=utf-8\r\n"
                . 'Content-Length: ' . \strlen($body) . "\r\n"
                . "Connection: close\r\n\r\n"
                . $body;
            $responseStatus = 502;
            unset($longLivedConnections[$connId]);
            WlsLogger::warning_("WebSocket 101 握手校验失败，已拒绝升级 (connId: {$connId})");
        }
    } elseif ($isWebSocketRequest) {
        // Matcher 只表示请求意图；应用没有返回有效 101 时仍是普通 HTTP。
        unset($longLivedConnections[$connId]);
    }

    // 防御性策略：错误响应不复用连接，避免异常包在 keep-alive 链路中影响后续请求。
    if ($responseStatus >= 400) {
        $headerEndErr = \strpos($response, "\r\n\r\n");
        if ($headerEndErr !== false) {
            $headersPartErr = \substr($response, 0, $headerEndErr);
            $bodyPartErr = \substr($response, $headerEndErr + 4);
            if (\preg_match('/^Connection:\s*[^\r\n]*/mi', $headersPartErr)) {
                $headersPartErr = (string)\preg_replace('/^Connection:\s*[^\r\n]*/mi', 'Connection: close', $headersPartErr);
            } else {
                $headersPartErr .= "\r\nConnection: close";
            }
            $response = $headersPartErr . "\r\n\r\n" . $bodyPartErr;
        }
    }

    if ($responseStatus === 400) {
        $requestLine = '';
        if (\preg_match('/^([^\r\n]+)/', $rawRequest, $lineMatches)) {
            $requestLine = (string) ($lineMatches[1] ?? '');
        }
        WlsLogger::warning_("HTTP 400 响应 (connId: {$connId}, 请求: {$requestLine})");
    }

    $responseBytes = $isStreamedResponse ? (int)$streamedResponse['queued_bytes'] : 0;
    $requestHost = $precomputedRequestHost ?? (getHeaderValue($rawRequest, 'Host') ?? '');
    if (\str_contains($requestHost, ':')) {
        $requestHost = (string) \explode(':', $requestHost, 2)[0];
    }

    $activeRequests = \max(0, $activeRequests - 1);

    $responseLenPre = $isStreamedResponse ? $responseBytes : \strlen($response);
    if ($recordObservability) {
        WlsLogger::debug_("Worker 即将写回响应 connId={$connId} len={$responseLenPre}");
    }

    $hasQueuedSsePayload = isset($writeBuffers[$connId]) && $writeBuffers[$connId] !== '';
    $actualSseStarted = $isSseProtocolRequest
        && (
            \Weline\Framework\Http\Sse\SseContext::isSseEnabled()
            || \Weline\Framework\Http\Sse\SseContext::isHeadersSent()
        );
    if ($isSseProtocolRequest && !$actualSseStarted && $response !== '') {
        $statusLine = \trim((string) (\strtok($response, "\r\n") ?: ''));
        WlsLogger::warning_(
            'SSE 路径未实际启动流式响应，普通响应将按 HTTP 回写 (connId: '
            . $connId . ', status: ' . $statusLine . ', len: ' . \strlen($response) . ')'
        );
    }
    // SSE 收尾兜底：即便当前上下文标记已经被重置，只要该连接仍有 SSE 写队列待排空，仍按 SSE 模式处理，
    // 禁止回退到普通 HTTP 分支导致提前关连。
    $isSseMode = $isStreamedResponse
        || $actualSseStarted
        || ($isSseProtocolRequest && $hasQueuedSsePayload);
    $keepAlive = $isWebSocketMode ? true : ($precomputedKeepAlive ?? isKeepAlive($rawRequest));
    $runtimeDrainPending = \Weline\Server\Service\WorkerResponseMemoryGuard::hasDrainAfterResponseRequest();
    $drainRequestedBeforeResponse = $ipcDraining || $runtimeDrainPending;
    if ($drainRequestedBeforeResponse && !$isSseMode && !$isWebSocketMode) {
        // Advertise retirement before the first byte is written. The normal
        // HTTP peer-close handshake below then leaves Nginx/client time to
        // observe this header and acknowledge it with FIN.
        $oomDiagRequestLine = \preg_match('/^([^\r\n]+)/', (string)$rawRequest, $oomDiagM) ? (string)$oomDiagM[1] : '';
        $response = \Weline\Server\Service\WorkerResponseMemoryGuard::forceConnectionCloseHeader($response, $oomDiagRequestLine);
        $keepAlive = false;
        $responseLenPre = \strlen($response);
    }
    $bufferedBytesBeforeWrite = isset($writeBuffers[$connId]) ? \strlen($writeBuffers[$connId]) : 0;
    $forceCloseAfterResponse = \Weline\Server\Service\WorkerResponseMemoryGuard::shouldForceConnectionClose(
        $keepAlive,
        $isSseMode || $isWebSocketMode,
        $responseLenPre,
        $bufferedBytesBeforeWrite
    );
    if ($forceCloseAfterResponse && !$isSseMode && !$isWebSocketMode) {
        $oomDiagRequestLine = \preg_match('/^([^\r\n]+)/', (string)$rawRequest, $oomDiagM) ? (string)$oomDiagM[1] : '';
        $response = \Weline\Server\Service\WorkerResponseMemoryGuard::forceConnectionCloseHeader($response, $oomDiagRequestLine);
    }

    $responseFullyWritten = false;
    if (!$isSseMode) {
        $responseLen = \strlen($response);
        $hasBufferedData = isset($writeBuffers[$connId]) && $writeBuffers[$connId] !== '';

        if ($hasBufferedData) {
            // 非 SSE 响应遇到缓冲区有残留数据时：直接覆盖，不再追加。
            // 这样可以避免：前一个 SSE 连接关闭后缓冲区残留 SSE 数据碎片，
            // 而后同一个 connId 的普通 HTTP 响应把 SSE 碎片拼在前面，导致浏览器解析出错。
            // 如果确实需要追加（如分块 Transfer-Encoding），应在 Controller 层用
            // chunked encoding 处理，而不在 Worker 侧做跨请求拼接。
            \Weline\Server\Service\WorkerMemoryExhaustionResponder::markBytesSent($conn);
            $writeBuffers[$connId] = $response;
            $writableConnections[$connId] = $conn;
            if ($recordObservability) {
                WlsLogger::debug_("Worker 响应覆盖缓冲区（替换残留） connId={$connId} len={$responseLen}");
            }
            goto http_finalize_skip_write;
        }

        \Weline\Server\Service\WorkerMemoryExhaustionResponder::markBytesSent($conn);
        $totalWritten = 0;
        $streamOk = \is_resource($conn) && \in_array(\get_resource_type($conn), ['stream', 'Socket'], true);
        if (!$streamOk) {
            unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $pendingClose[$connId]);
            \Weline\Framework\Http\Sse\SseContext::reset();

            return;
        }

        $immediateRetries = 0;
        $maxImmediateRetries = 10;

        while ($totalWritten < $responseLen && $immediateRetries < $maxImmediateRetries) {
            $remaining = \substr($response, $totalWritten);
            $written = @\fwrite($conn, $remaining);

            if ($written === false) {
                @\fclose($conn);
                unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $pendingClose[$connId]);
                \Weline\Framework\Http\Sse\SseContext::reset();

                return;
            }

            if ($written === 0) {
                break;
            }

            $totalWritten += $written;
            $immediateRetries++;
        }

        if ($totalWritten >= $responseLen) {
            if ($recordObservability) {
                WlsLogger::debug_("Worker 已写完响应 connId={$connId} written={$totalWritten}");
            }
            $responseBytes = $totalWritten;
            $responseFullyWritten = true;
            goto http_finalize_skip_write;
        }

        $responseBytes = $totalWritten;
        $writeBuffers[$connId] = \substr($response, $totalWritten);
        $writableConnections[$connId] = $conn;
        if ($recordObservability) {
            WlsLogger::debug_(
                'Worker 响应入队 connId=' . $connId . ' written=' . $totalWritten . ' total=' . $responseLen
                . ' remaining=' . ($responseLen - $totalWritten)
            );
        }

        http_finalize_skip_write:
    } else {
        $responseLength = \strlen($response);
        if ($responseLength > 0 && !$isStreamedResponse) {
            WlsLogger::warning_("SSE 模式收到响应体: {$responseLength} bytes，可能未调用 \$sse->complete() (connId: {$connId})");
        } else {
            WlsLogger::info_(($isStreamedResponse ? 'File' : 'SSE') . " 流式响应完成 (connId: {$connId})");
        }
    }

    \Weline\Framework\Http\Sse\SseContext::reset();
    $connectionLastActivity[$connId] = wlsWorkerMonotonicNow();

    if ($recordObservability) {
        // 浏览器侧出现 7~8s 文档请求时，需要在 Worker 侧直接落点，避免只看前端 waterfall 无法分辨
        // 是业务处理慢、队列等待，还是网络写回慢。默认阈值 1000ms，可由 env.php 配置覆盖。
        $slowThresholdMs = (float) (\Weline\Framework\App\Env::get('wls.slow_request_threshold_ms', 1000) ?: 1000);
        if ($handleDuration >= $slowThresholdMs) {
            $requestLine = '';
            if (\preg_match('/^([A-Z]+)\s+([^\s]+)\s+HTTP\/\d\.\d/i', $rawRequest, $matches)) {
                $requestLine = (string) ($matches[1] ?? '') . ' ' . (string) ($matches[2] ?? '');
            }
            WlsLogger::warning_(
                "Slow request detected (worker=http, connId={$connId}, status={$responseStatus}, "
                . "duration_ms={$handleDuration}, host={$requestHost}, request=\"{$requestLine}\")"
            );
        }

        \Weline\Server\Service\Telemetry\WorkerTelemetryReporter::instance($instanceName)->record(
            $ipcClient instanceof \Weline\Server\IPC\ChildControl\ChildControlClientInterface ? $ipcClient : null,
            $requestHost,
            $responseStatus,
            (int)$handleDuration,
            $responseBytes,
        );

        WlsLogger::tick_();
    }

    $responseRequestsClose = !$trustedCacheHit
        && \Weline\Server\Service\WorkerResponseMemoryGuard::responseRequestsConnectionClose($response);
    unset($response, $rawRequest);

    if ($recordObservability && !$isSseMode && !$isWebSocketMode && $responseFullyWritten) {
        // 本请求此时仍被计入 $activeRequests（递减在调用方 finalize 尾部），
        // 直接传原值会被 busy 闸判定为「有待办工作」而跳过 drain —— 发布任务
        // 只能等下一个请求顺带排水，低流量站点表现为 FPC 永远 MISS（T5.0b）。
        // 传自排除值：当前请求已响应完毕，不算待办工作。
        wlsDrainPostResponseTasks($activeRequests - 1, $requestBuffers, $writeBuffers, $connId);
    }

    $awaitPeerCloseAfterDrain = \Weline\Server\Service\WorkerResponseMemoryGuard::shouldAwaitPeerCloseAfterDrainResponse(
        $drainRequestedBeforeResponse,
        $isSseMode,
    );
    $shouldClose = !$isWebSocketMode
        && !$awaitPeerCloseAfterDrain
        && (
            $isSseMode
            || !$keepAlive
            || $ipcDraining
            || $runtimeDrainPending
            || $forceCloseAfterResponse
            || $responseRequestsClose
        );
    if ($shouldClose) {
        $hasBufferedData = isset($writeBuffers[$connId]) && $writeBuffers[$connId] !== '';

        if ($hasBufferedData) {
            $pendingClose[$connId] = true;
        } else {
            @\fclose($conn);
            unset($connections[$connId], $requestBuffers[$connId], $connectionLastActivity[$connId], $requestLogged[$connId], $writeBuffers[$connId], $writableConnections[$connId], $pendingClose[$connId]);
            if (isset($longLivedConnections[$connId])) {
                unset($longLivedConnections[$connId]);
            }
            \Weline\Server\Service\WorkerResponseMemoryGuard::compactAfterRequestFiberReleased($responseLenPre);
        }
    }
}

/**
 * @param array<int,array{type?:string,quota_exempt?:bool}> $connections
 * @return array{long_lived_connections:int,sse_connections:int,websocket_connections:int,quota_connections:int}
 */
function wlsDrainConnectionCounters(array $connections): array
{
    $counters = [
        'long_lived_connections' => 0,
        'sse_connections' => 0,
        'websocket_connections' => 0,
        'quota_connections' => 0,
    ];
    foreach ($connections as $connection) {
        if (!\is_array($connection)) {
            continue;
        }
        ++$counters['long_lived_connections'];
        $protocol = \strtolower((string)($connection['type'] ?? ''));
        if ($protocol === 'sse') {
            ++$counters['sse_connections'];
        } elseif (\in_array($protocol, ['websocket', 'ws'], true)) {
            ++$counters['websocket_connections'];
        }
        if (($connection['quota_exempt'] ?? false) !== true) {
            ++$counters['quota_connections'];
        }
    }
    return $counters;
}

/**
 * Canonical JSON for the private gateway/backend attestation. Keep this
 * dependency-free so health proof remains available when application
 * bootstrap is degraded.
 *
 * @param mixed $value
 */
function wlsWorkerAttestationCanonicalJson(mixed $value): string
{
    $sort = static function (mixed $candidate) use (&$sort): mixed {
        if (!\is_array($candidate)) {
            return $candidate;
        }
        if (!\array_is_list($candidate)) {
            \ksort($candidate, SORT_STRING);
        }
        foreach ($candidate as $key => $item) {
            $candidate[$key] = $sort($item);
        }
        return $candidate;
    };
    return (string)\json_encode(
        $sort($value),
        JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR,
    );
}

/** @return non-empty-string|null */
function wlsWorkerReadStableEdgeSecret(string $file): ?string
{
    if ($file === '' || !\is_file($file) || \is_link($file)) {
        return null;
    }
    $before = @\lstat($file);
    $stream = @\fopen($file, 'rb');
    if (!\is_array($before) || !\is_resource($stream)) {
        return null;
    }
    try {
        $opened = @\fstat($stream);
        $contents = @\fread($stream, 66);
    } finally {
        @\fclose($stream);
    }
    $after = @\lstat($file);
    if (!\is_array($opened)
        || !\is_array($after)
        || !\is_string($contents)
        || \strlen($contents) > 65
        || (int)($opened['dev'] ?? -1) !== (int)($before['dev'] ?? -2)
        || (int)($opened['ino'] ?? -1) !== (int)($before['ino'] ?? -2)
        || (int)($after['dev'] ?? -1) !== (int)($before['dev'] ?? -2)
        || (int)($after['ino'] ?? -1) !== (int)($before['ino'] ?? -2)
        || (int)($after['size'] ?? -1) !== (int)($before['size'] ?? -2)
        || (int)($after['mtime'] ?? -1) !== (int)($before['mtime'] ?? -2)
        || (((int)($opened['mode'] ?? 0)) & 0170000) !== 0100000
        || (int)($opened['nlink'] ?? 0) !== 1
        || (PHP_OS_FAMILY !== 'Windows'
            && ((((int)($opened['mode'] ?? 0)) & 0077) !== 0
                || (\function_exists('posix_geteuid')
                    && (int)($opened['uid'] ?? -1) !== (int)\posix_geteuid())))
    ) {
        return null;
    }
    $secret = \strtolower(\trim($contents));
    return \preg_match('/\A[a-f0-9]{64}\z/D', $secret) === 1
        ? $secret
        : null;
}

function wlsInjectGlobalRegions(string $httpResponse, string $requestPath = ''): string
{
    // 全局区是店面契约：后台响应在本层 env 已清空，只能按原始请求路径跳过。
    if ($requestPath !== '') {
        try {
            if (\Weline\Theme\Region\GlobalRegionHtmlInjector::isBackendRequestUri($requestPath)) {
                return $httpResponse;
            }
        } catch (\Throwable) {
            // 配置未就绪时不阻断注入主流程。
        }
    }
    $sep = \strpos($httpResponse, "\r\n\r\n");
    if ($sep === false) {
        return $httpResponse;
    }
    $header = \substr($httpResponse, 0, $sep + 4);
    $body = \substr($httpResponse, $sep + 4);
    if ($body === '' || !\str_contains($body, '<head') || !\str_contains($body, '</body>')) {
        return $httpResponse;
    }
    // Compressed bodies cannot be patched as text.
    if (\preg_match('/\r\nContent-Encoding:\s*(?!identity)/i', $header) === 1) {
        return $httpResponse;
    }
    try {
        $body = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Theme\Region\GlobalRegionHtmlInjector::class)
            ->ensure($body, 'frontend');
    } catch (\Throwable) {
        return $httpResponse;
    }
    $replaced = \preg_replace('/(\r\nContent-Length:\s*)\d+/i', '${1}' . \strlen($body), $header, 1);

    return (\is_string($replaced) ? $replaced : $header) . $body;
}

function handleRequest(
    string $rawRequest,
    ?\Weline\Server\Runtime\WlsRuntime $runtime,
    ?string $runtimeError,
    \Weline\Server\Runtime\Async\AsyncBizAdapters $asyncBizAdapters,
    string $instanceName,
    int $workerId,
    int $port,
    int $requestCount,
    int $activeRequests,
    int $connectionCount,
    float $startTime,
    string $originToken,
    bool $originTokenValidationEnabled,
    string $originTokenHeader,
    bool $originTokenAllowLocal,
    string $transportPeer = '',
    ?\Weline\Server\Security\WorkerPolicyDecision $precomputedPolicyDecision = null,
    array $longLivedConnections = [],
    int $http2ConnectionCount = 0,
    float $admissionWaitMs = 0.0,
): string {
    $policyDecision = $precomputedPolicyDecision
        ?? \Weline\Server\Security\WorkerPolicyKernel::instance()->evaluate($rawRequest, $transportPeer);
    if (!$policyDecision->allowed) {
        return (string)$policyDecision->response;
    }
    $policyServerInfo = $policyDecision->requestServerInfo();
    $policyServerInfo['WLS_ADMISSION_WAIT_MS'] = (string)\max(0, $admissionWaitMs);

    // Host/Method/URI 已由统一策略内核完成一次解析与验证。
    $uri = $policyDecision->path;
    $method = $policyDecision->method;

    $clientIp = $policyDecision->clientIp;
    
    // ========== 健康检查接口（仅本地访问，不受维护模式影响） ==========
    if ($method === 'GET' && $uri === '/_wls/health') {
        $keepAlive = $policyDecision->keepAlive();
        if (!\Weline\Server\Service\WorkerHealthAccessPolicy::instance($instanceName)->allowsClient(
            $clientIp,
            $policyDecision->headers,
        )) {
            // 非本地请求且未配置允许且无有效放行 Cookie：返回 403（极简响应）
            return $keepAlive
                ? "HTTP/1.1 403 Forbidden\r\nContent-Length: 9\r\nConnection: keep-alive\r\n\r\nForbidden"
                : "HTTP/1.1 403 Forbidden\r\nContent-Length: 9\r\nConnection: close\r\n\r\nForbidden";
        }
        
        // 高性能健康检查：使用极简响应，避免 json_encode/memory_get_usage 开销
        // 完整信息可通过 /_wls/health?detail=1 获取；fibers=1 时附带每个 Fiber 的闲忙与协议
        // HTTP/2 requests are normalized into a synthetic HTTP/1.1 envelope
        // before reaching this function, so the original raw request cannot
        // be relied on to retain :path query parameters. The policy decision
        // is the canonical request target for every transport.
        $healthOptions = [];
        $healthQuery = \parse_url($policyDecision->target, PHP_URL_QUERY);
        if (\is_string($healthQuery) && $healthQuery !== '') {
            \parse_str($healthQuery, $healthOptions);
        }
        $healthOptionEnabled = static function (string $name) use ($healthOptions): bool {
            $value = $healthOptions[$name] ?? null;
            return \is_scalar($value)
                && \in_array(\strtolower(\trim((string)$value)), ['1', 'true'], true);
        };
        $wantsDetail = $healthOptionEnabled('detail');
        $wantsFibers = $healthOptionEnabled('fibers');
        $wantsMemory = $healthOptionEnabled('memory');
        $wantsStaticMemory = $healthOptionEnabled('static');
        $wantsObjectMemory = $healthOptionEnabled('objects');
        $wantsGatewayAttestation = $healthOptionEnabled('gateway');

        // The public gateway sentinel reaches this branch only after the
        // mandatory Worker policy has authenticated the configured edge token.
        // Return the minimum nonce-bound identity needed by the SNI/Host probe;
        // ordinary health stays the two-byte response and the private signed
        // detail challenge remains loopback-only.
        $gatewayProbeNonce = \strtolower(\trim((string)(
            $policyDecision->headers['x-wls-probe-nonce'] ?? ''
        )));
        if (\trim((string)WLS_WORKER_GATEWAY_BACKEND_TOKEN_FILE) !== ''
            && \preg_match('/\A[a-f0-9]{32}\z/D', $gatewayProbeNonce) === 1
        ) {
            $gatewayProbeLaunchId = \strtolower(\trim((string)(
                WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID !== ''
                    ? WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID
                    : WLS_WORKER_LAUNCH_ID
            )));
            if ((int)WLS_WORKER_MASTER_EPOCH < 1
                || \preg_match('/\A[a-f0-9]{32}\z/D', $gatewayProbeLaunchId) !== 1
            ) {
                return "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            }
            $body = (string)\json_encode([
                'status' => 'healthy',
                'instance' => $instanceName,
                'master_epoch' => (int)WLS_WORKER_MASTER_EPOCH,
                'launch_id' => $gatewayProbeLaunchId,
                'nonce' => $gatewayProbeNonce,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $len = \strlen($body);
            return $keepAlive
                ? "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nCache-Control: no-store\r\nContent-Length: {$len}\r\nConnection: keep-alive\r\n\r\n{$body}"
                : "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nCache-Control: no-store\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}";
        }
        
        if ($wantsDetail) {
            // 详细模式：返回完整信息
            $drainCounters = wlsDrainConnectionCounters($longLivedConnections);
            $fiberSnapshot = \Weline\Server\Runtime\WorkerFiberSnapshot::getSnapshot();
            $health = [
                'status' => 'healthy',
                'instance' => $instanceName,
                'master_epoch' => (int)WLS_WORKER_MASTER_EPOCH,
                'launch_id' => (string)(
                    WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID !== ''
                        ? WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID
                        : WLS_WORKER_LAUNCH_ID
                ),
                'worker_launch_id' => (string)WLS_WORKER_LAUNCH_ID,
                'worker_id' => $workerId,
                'port' => $port,
                'connections' => $connectionCount,
                'active_requests' => $activeRequests - 1,
                'long_lived_connections' => \max(
                    0,
                    (int)($drainCounters['long_lived_connections'] ?? 0),
                ),
                'sse_connections' => \max(
                    0,
                    (int)($drainCounters['sse_connections'] ?? 0),
                ),
                'websocket_connections' => \max(
                    0,
                    (int)($drainCounters['websocket_connections'] ?? 0),
                ),
                'http2_connections' => \max(0, $http2ConnectionCount),
                'drain_counters_version' => 1,
                'total_requests' => $requestCount,
                'memory_usage' => \memory_get_usage(true),
                'memory_usage_used' => \memory_get_usage(false),
                'memory_peak' => \memory_get_peak_usage(true),
                'memory_peak_used' => \memory_get_peak_usage(false),
                'uptime' => \max(0, (int)\floor(wlsWorkerMonotonicNow() - $startTime)),
                'php_version' => PHP_VERSION,
                'timestamp' => \time(),
                'fiber_count' => \count($fiberSnapshot),
                // 准入可观测面：503 x-wls-admission 之前先看这三个数（threshold 随活跃 Fiber 数缩放）。
                'admission' => \Weline\Server\Service\WorkerResponseMemoryGuard::admissionStatusScalars(),
                // OPcache 实况（ini + 与当前代码期望值的漂移）：2026-10-30 事故里
                // 88MB 段撑满、71% 脚本 miss，面板/巡检却看不到，只能从 CPU 反推。
                'opcache' => \Weline\Server\Service\LongRunningPhpRuntime::effectiveOpcacheRuntime(),
                // 连接池观测面（仅 detail=1）：created_total 在 total_requests=0 时已 ≥1
                // 即证明启动期建连；acquire_total-created_total 即复用次数。
                'db_pool' => \class_exists(\Weline\Framework\Database\Connection\Pool\ConnectionPool::class)
                    ? [
                        'metrics' => \Weline\Framework\Database\Connection\Pool\ConnectionPool::getMetrics(),
                        'pools' => \Weline\Framework\Database\Connection\Pool\ConnectionPool::getPoolStats(null, true),
                    ]
                    : null,
            ];
            if ($wantsGatewayAttestation) {
                // A challenge carries no secret. The Worker proves possession
                // of the project edge capability by signing the challenge and
                // its immutable launch/listener identity. This endpoint is
                // loopback-only and is never proxied by the public sentinel.
                $nonce = \is_scalar($healthOptions['nonce'] ?? null)
                    ? \strtolower(\trim((string)$healthOptions['nonce']))
                    : '';
                $sessionMode = \strtolower(\trim((string)(
                    WLS_WORKER_GATEWAY_SESSION_CAPABILITY
                )));
                $evidenceDigest = \strtolower(\trim((string)(
                    WLS_WORKER_GATEWAY_SESSION_CAPABILITY_EVIDENCE_DIGEST
                )));
                $edgeSecret = wlsWorkerReadStableEdgeSecret(
                    \trim((string)WLS_WORKER_GATEWAY_BACKEND_TOKEN_FILE),
                );
                $projectUuid = \strtolower(\trim((string)WLS_WORKER_GATEWAY_PROJECT_UUID));
                $launchId = \strtolower(\trim((string)(
                    WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID !== ''
                        ? WLS_WORKER_GATEWAY_INSTANCE_LAUNCH_ID
                        : WLS_WORKER_LAUNCH_ID
                )));
                $listenerHost = \strtolower(\trim((string)WLS_WORKER_GATEWAY_LISTENER_HOST));
                $listenerPort = (int)WLS_WORKER_GATEWAY_LISTENER_PORT;
                if (\preg_match('/\A[a-f0-9]{32}\z/D', $nonce) !== 1
                    || !\in_array($sessionMode, ['isolated', 'stateless', 'shared_session'], true)
                    || \preg_match('/\A[a-f0-9]{64}\z/D', $evidenceDigest) !== 1
                    || $edgeSecret === null
                    || \preg_match(
                        '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',
                        $projectUuid,
                    ) !== 1
                    || (int)WLS_WORKER_GATEWAY_INSTANCE_GENERATION < 1
                    || (int)WLS_WORKER_MASTER_EPOCH < 1
                    || \preg_match('/\A[a-f0-9]{32}\z/D', $launchId) !== 1
                    || !\in_array($listenerHost, ['127.0.0.1', '::1'], true)
                    || $listenerPort < 1
                    || $listenerPort > 65535
                ) {
                    return "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
                }
                $attestation = [
                    'schema' => 'wls-backend-attestation/1',
                    'nonce' => $nonce,
                    'project_uuid' => $projectUuid,
                    'instance_id' => $instanceName,
                    'instance_generation' => (int)WLS_WORKER_GATEWAY_INSTANCE_GENERATION,
                    'master_epoch' => (int)WLS_WORKER_MASTER_EPOCH,
                    'launch_id' => $launchId,
                    'edge_capability_digest' => \hash('sha256', $edgeSecret),
                    'backend_host' => $listenerHost,
                    'backend_port' => $listenerPort,
                    'listener_lease_id' => \strtolower(\trim((string)(
                        WLS_WORKER_GATEWAY_HOST_LEASE_ID
                    ))),
                    'session_capability' => $sessionMode,
                    'session_capability_evidence_digest' => $evidenceDigest,
                    'issued_at' => \time(),
                ];
                $binaryKey = \hex2bin($edgeSecret);
                if (!\is_string($binaryKey) || \strlen($binaryKey) !== 32) {
                    return "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
                }
                try {
                    $attestation['signature'] = \hash_hmac(
                        'sha256',
                        wlsWorkerAttestationCanonicalJson($attestation),
                        $binaryKey,
                    );
                } finally {
                    if (\function_exists('sodium_memzero')) {
                        \sodium_memzero($binaryKey);
                        \sodium_memzero($edgeSecret);
                    }
                }
                $health['backend_attestation'] = $attestation;
            }
            if ($wantsFibers) {
                $health['fibers'] = $fiberSnapshot;
            }
            if ($wantsMemory) {
                $health['memory_diagnostics'] = wlsWorkerMemoryHealthDiagnostics($wantsStaticMemory, $wantsObjectMemory);
            }
            $body = \json_encode($health, JSON_UNESCAPED_UNICODE);
            $len = \strlen($body);
            return $keepAlive
                ? "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {$len}\r\nConnection: keep-alive\r\n\r\n{$body}"
                : "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}";
        }
        
        // 极简模式（默认）：直接返回静态字符串，最大性能
        return $keepAlive
            ? "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nOK"
            : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK";
    }
    // ========== 健康检查接口结束 ==========

    // ========== ACME HTTP-01 校验（仅读取项目权威事实包） ==========
    if ($method === 'GET' && \preg_match('#^/\.well-known/acme-challenge/([^/]+)/?$#', $uri, $acmeMatches)) {
        $requestToken = $acmeMatches[1];
        $hostAuthority = \trim((string)($policyDecision->headers['host'] ?? ''));
        try {
            $parsedHost = \parse_url('http://' . $hostAuthority, PHP_URL_HOST);
        } catch (\ValueError) {
            $parsedHost = false;
        }
        $hostHeader = \is_string($parsedHost) ? $parsedHost : '';
        if (\defined('BP')) {
            $acmeDirectory = \rtrim(BP, \DIRECTORY_SEPARATOR)
                . \DIRECTORY_SEPARATOR . 'generated'
                . \DIRECTORY_SEPARATOR . 'acme-http01';
            $body = \Weline\Server\Service\Edge\Gateway\ProjectAcmeHttp01ChallengeStore::resolvePublishedChallenge(
                $acmeDirectory,
                $hostHeader,
                (string)$requestToken,
            );
            if ($body !== null) {
                $len = \strlen($body);
                $keepAlive = $policyDecision->keepAlive();
                return $keepAlive
                    ? "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=UTF-8\r\nCache-Control: no-store\r\nContent-Length: {$len}\r\nConnection: keep-alive\r\n\r\n{$body}"
                    : "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=UTF-8\r\nCache-Control: no-store\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}";
            }
        }
        $notFoundBody = 'ACME challenge not found';
        return "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Length: " . \strlen($notFoundBody) . "\r\nConnection: close\r\n\r\n{$notFoundBody}";
    }
    // ========== ACME HTTP-01 校验结束 ==========

    // ========== 静态文件处理（WLS 模式特有） ==========
    $staticFileStart = wlsWorkerMonotonicNow();
    $staticResponse = $policyDecision->staticProcessCacheEnabled()
        ? handleStaticFile($uri, $rawRequest)
        : null;
    if ($staticResponse !== null) {
        $cacheInfo = \Weline\Server\Service\WlsWorkerGlobals::getLastStaticCache();
        $cacheStatus = $cacheInfo['status'] ?? 'miss';
        $cacheUri = $cacheInfo['uri'] ?? $uri;
        if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
            WlsLogger::info_(__('静态文件缓存: %{1} %{2}', [\strtoupper($cacheStatus), $cacheUri]));
        }
        if (\function_exists('wlsDecorateFormattedStaticResponseForPerformancePanel')) {
            $staticResponse = wlsDecorateFormattedStaticResponseForPerformancePanel(
                $staticResponse,
                $rawRequest,
                (wlsWorkerMonotonicNow() - $staticFileStart) * 1000,
                $workerId,
                $port,
                \is_array($cacheInfo) ? $cacheInfo : []
            );
        }
        // Static path returns before framework Response::compress(); gzip text/JS/CSS here.
        return wlsMaybeCompressStaticHttpResponse($staticResponse, $rawRequest);
    }
    // ========== 静态文件处理结束 ==========

    // 如果运行时初始化失败，返回错误
    if ($runtime === null) {
        return \Weline\Server\Service\Runtime\WorkerRuntimeFailureResponse::create($runtimeError, [
            'instance' => $instanceName,
            'worker_id' => $workerId,
            'port' => $port,
            'transport' => 'http',
        ]);
    }
    
    if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
        WlsLogger::info_("准备进入框架处理: {$method} {$uri}");
    }
    // Fatal / uncaught 日志需带上当前请求 URI（ErrorBootstrap Layer3）
    ErrorBootstrap::updateRequestContext((string)$uri, (string)$method, (string)$clientIp);
    try {
        // 创建 WLS 请求对象（框架会自动处理维护模式）
        try {
            if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
                WlsLogger::info_("开始创建 WlsRequest 对象");
            }
            $request = \Weline\Framework\Http\WlsRequest::fromEnvelope($policyDecision->requestEnvelope(), $policyServerInfo + [
                'WLS_INSTANCE' => $instanceName,
                'WLS_WORKER_ID' => $workerId,
                'WLS_PORT' => $port,
                'WLS_REQUEST_COUNT' => $requestCount,
            ]);
            if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
                WlsLogger::info_("WlsRequest 对象创建成功: " . \get_class($request));
            }
        } catch (\Throwable $reqE) {
            WlsLogger::error_("创建 WlsRequest 失败: " . $reqE->getMessage() . " (" . $reqE->getFile() . ":" . $reqE->getLine() . ")");
            throw $reqE;
        }
        
        if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
            WlsLogger::info_("调用 runtime->handle()，URI: {$uri}, 后端: " . ($request->isBackend() ? 'YES' : 'NO'));
        }
        $handleStartTime = wlsWorkerMonotonicNow();
        try {
            $result = $asyncBizAdapters->dispatch(
                static fn() => $runtime->handle($request)
            );
            $handleEndTime = wlsWorkerMonotonicNow();
            $handleDuration = \round(($handleEndTime - $handleStartTime) * 1000, 2);
            if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
                WlsLogger::info_("runtime->handle() 完成，耗时: {$handleDuration}ms，结果类型: " . \gettype($result));
            }
        } catch (\Throwable $handleE) {
            // RequestExitException is Fiber-boundary control flow (System::exit /
            // Fiber retirement); never log it as a request failure.
            $requestExit = \Weline\Framework\Runtime\RequestExitException::findInChain($handleE);
            if ($requestExit !== null) {
                throw $requestExit;
            }
            $streamedMarker = $request->consumeStreamedResponseMarker();
            if ($streamedMarker !== null) {
                $runtime->consumePendingCookies();
                $runtime->consumePendingHeaders();
                $runtime->consumePendingResponseStatus();
                if (\session_status() === PHP_SESSION_ACTIVE) {
                    \session_write_close();
                }
                return wlsInjectGlobalRegions($streamedMarker, $uri);
            }
            // 302 等响应终止为正常控制流，不记错误
            if (!$handleE instanceof \Weline\Framework\Http\ResponseTerminateException) {
                WlsLogger::error_("runtime->handle() 异常: " . $handleE->getMessage() . " (" . $handleE->getFile() . ":" . $handleE->getLine() . ")");
            }
            throw $handleE;
        }
        $streamedMarker = $request->consumeStreamedResponseMarker();
        if ($streamedMarker !== null) {
            $runtime->consumePendingCookies();
            $runtime->consumePendingHeaders();
            $runtime->consumePendingResponseStatus();
            if (\session_status() === PHP_SESSION_ACTIVE) {
                \session_write_close();
            }
            return wlsInjectGlobalRegions($streamedMarker, $uri);
        }
        if (\session_status() === PHP_SESSION_ACTIVE) {
            \session_write_close();
        }
        
        // 检查 $result 是否已经是 HTTP 响应字符串（例如重定向响应）
        // 如果以 "HTTP/" 开头，说明已经是完整的 HTTP 响应，直接返回
        if (\is_string($result) && \str_starts_with($result, 'HTTP/')) {
            if (WLS_WORKER_HOT_PATH_LOGS_ENABLED) {
                WlsLogger::info_("返回已格式化的 HTTP 响应（可能是重定向）");
            }
            // Shareable FPC HIT/build: never merge or leave Set-Cookie (CF BYPASS otherwise).
            $suppressSetCookie = wlsWorkerApplyPendingSetCookieSuppress($runtime);
            if ($suppressSetCookie) {
                $result = wlsStripSetCookieFromFormattedHttp($result);
                $runtime->consumePendingCookies();
            } else {
            // 合并 Runtime 保存的 Cookie（登录 302 等必须随响应发送 Set-Cookie，与 worker_ssl 一致）
            $pendingCookies = $runtime->consumePendingCookies();
            if (!empty($pendingCookies)) {
                $headerEnd = \strpos($result, "\r\n\r\n");
                if ($headerEnd !== false) {
                    $cookieHeaders = '';
                    foreach ($pendingCookies as $cookie) {
                        $parts = [\urlencode($cookie['name']) . '=' . \urlencode($cookie['value'])];
                        if (isset($cookie['expire']) && $cookie['expire'] !== 0) {
                            $parts[] = 'Expires=' . \gmdate('D, d M Y H:i:s T', $cookie['expire']);
                        }
                        if (!empty($cookie['path'])) {
                            $parts[] = 'Path=' . $cookie['path'];
                        }
                        if (!empty($cookie['domain'])) {
                            $parts[] = 'Domain=' . $cookie['domain'];
                        }
                        if (!empty($cookie['secure'])) {
                            $parts[] = 'Secure';
                        }
                        if (!empty($cookie['httpOnly'])) {
                            $parts[] = 'HttpOnly';
                        }
                        if (!empty($cookie['sameSite'])) {
                            $parts[] = 'SameSite=' . $cookie['sameSite'];
                        }
                        $cookieHeaders .= 'Set-Cookie: ' . \implode('; ', $parts) . "\r\n";
                    }
                    // 可靠拆分 header/body，避免拼接时产生多余 CRLF 导致 Content-Length 与实际收到字节不一致。
                    $bodyPart = \substr($result, $headerEnd + 4);
                    $headerPart = \substr($result, 0, $headerEnd);

                    $cookieHeaders = \rtrim($cookieHeaders, "\r\n");
                    $headerPart = \rtrim($headerPart, "\r\n");

                    if ($cookieHeaders !== '') {
                        $headerPart .= "\r\n" . $cookieHeaders;
                    }

                    $result = $headerPart . "\r\n\r\n" . $bodyPart;
                }
            }
            }
            $sni = \Weline\Server\Service\RouteHintService::extractSniFromHeaders($policyDecision->headers);
            $result = \Weline\Server\Service\RouteHintService::addHintToResponse($result, $sni);

            // 防御性修正：避免已格式化 HTTP 响应在 header/body 分隔后多出 leading CRLF，
            // 导致 Content-Length 与实际收到字节不一致（curl/浏览器会因此等待到超时）。
            $headerEnd = \strpos($result, "\r\n\r\n");
            if ($headerEnd !== false) {
                $headersPart = \substr($result, 0, $headerEnd);
                $bodyPart = \substr($result, $headerEnd + 4);
                if (\preg_match('/^Content-Length:\s*(\d+)/mi', $headersPart, $m)) {
                    $contentLength = (int)($m[1] ?? 0);
                    $bodyLen = \strlen($bodyPart);
                    if ($bodyLen > $contentLength) {
                        // 常见异常：body 实际只多了 2 字节前导 CRLF
                        if (\str_starts_with($bodyPart, "\r\n") && ($bodyLen - 2) === $contentLength) {
                            $bodyPart = \substr($bodyPart, 2);
                        } elseif (\str_starts_with($bodyPart, "\n") && ($bodyLen - 1) === $contentLength) {
                            $bodyPart = \substr($bodyPart, 1);
                        }
                        $result = $headersPart . "\r\n\r\n" . $bodyPart;
                    }
                }
            }
            // HEAD 请求只返回头，不返回 body
            $acceptEncoding = $request->getHeader('Accept-Encoding');
            if ($acceptEncoding && \is_string($acceptEncoding)) {
                $result = wlsCompressFormattedHttpResponse($result, $acceptEncoding);
            }
            if (\strtoupper($method) === 'HEAD') {
                $headerEnd = \strpos($result, "\r\n\r\n");
                if ($headerEnd !== false) {
                    $result = \substr($result, 0, $headerEnd + 4);
                }
            }
            return $result;
        }
        
        // WLS 模式下控制器通过 return 返回 body，header() 无效；需对 body trim 并可从 JSON 的 code 解析出状态码
        $result = \is_string($result) ? $result : (string) $result;
        $pendingResponseStatus = $runtime->consumePendingResponseStatus();
        $statusCode = (new \Weline\Server\Service\ResponseStatusResolver())->resolve(
            $result,
            $pendingResponseStatus['status_code'] ?? null,
            (bool) ($pendingResponseStatus['explicit'] ?? false)
        );

        $response = \Weline\Framework\Http\Response::fromContent($result, $statusCode);
        
        // 合并应用通过 HeaderCollector 设置的响应头（否则 WLS 会“吞掉”页面/控制器设置的 header）
        $pendingHeaders = $runtime->consumePendingHeaders();
        foreach ($pendingHeaders as $name => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $value = \is_array($value) ? \implode(', ', $value) : (string) $value;
            $response->setHeader($name, $value);
        }
        // Re-arm suppress AFTER headers (FPC HIT markers) so prepareForEmission
        // cannot reintroduce weline_storefront_gen after StateManager::reset.
        $suppressSetCookie = wlsWorkerApplyPendingSetCookieSuppress($runtime);
        // 合并应用通过 HeaderCollector 设置的 Cookie（与“HTTP/” 分支行为一致）
        $pendingCookies = $suppressSetCookie ? [] : $runtime->consumePendingCookies();
        if ($suppressSetCookie) {
            $runtime->consumePendingCookies();
        }
        foreach ($pendingCookies as $cookie) {
            $response->setCookie(
                (string)$cookie['name'],
                (string)$cookie['value'],
                (int)($cookie['expire'] ?? 0),
                (string)($cookie['path'] ?? '/'),
                (string)($cookie['domain'] ?? ''),
                (bool)($cookie['secure'] ?? false),
                (bool)($cookie['httpOnly'] ?? true),
                (string)($cookie['sameSite'] ?? 'Lax')
            );
        }
        
        // 添加路由提示头（用于 TCP 透传模式下的智能路由）
        $sni = \Weline\Server\Service\RouteHintService::extractSniFromHeaders($policyDecision->headers);
        \Weline\Server\Service\RouteHintService::addHintToFrameworkResponse($response, $sni);
        
        // Worker 身份/资源观测头：生产默认关闭，开发或显式配置才放出
        if (\Weline\Framework\Http\ResponseObservabilityPolicy::identityHeadersEnabled()) {
            $response->setHeader('X-WLS-Worker-Id', (string) $workerId);
            $response->setHeader('X-WLS-Worker-Port', (string) $port);
            $response->setHeader('X-WLS-Worker-PID', (string) \getmypid());
            $response->setHeader('X-WLS-Instance', $instanceName);
            $response->setHeader('X-WLS-Request-Count', (string) $requestCount);
            $response->setHeader('X-WLS-Memory', (string) \round(\memory_get_usage(true) / 1024 / 1024, 2));
            $response->setHeader(
                'X-WLS-Uptime',
                (string)\max(0, (int)\floor(wlsWorkerMonotonicNow() - $startTime)),
            );
            try {
                $originMode = \Weline\Server\Service\Edge\Nginx\ManagedNginxOriginMode::normalize(
                    (string)(\Weline\Framework\App\Env::getInstance()
                        ->getConfig('wls.edge.nginx.origin_mode') ?? 'wls'),
                );
            } catch (\Throwable) {
                $originMode = \Weline\Server\Service\Edge\Nginx\ManagedNginxOriginMode::WLS;
            }
            $response->setHeader('X-Wls-Origin-Mode', $originMode);
        }

        // 慢请求/verbose 性能摘要头：随 performanceBreakdown 闸门
        if (\Weline\Framework\Http\ResponseObservabilityPolicy::performanceBreakdownEnabled()
            && ($handleDuration >= 500 || \Weline\Server\Log\LogConfig::isVerboseWlsLog())) {
            $response->setHeader('X-WLS-Performance-Total', (string) \round($handleDuration, 2));
            $response->setHeader('X-WLS-Performance-Warning', $handleDuration >= 1000 ? 'SLOW' : 'OK');
        }
        
        // 临时禁用 gzip 压缩以排除压缩问题
        $responseLocation = (string)($response->getHeader('Location') ?? '');
        if ($responseLocation !== '') {
            $response->setHeader('Location', wlsAppendBackendLoginReturnUrl(
                $responseLocation,
                $request,
                $method,
                $policyDecision->target,
            ));
        }

        $responseBody = (string)$response->getBody();
        $responseContentType = \strtolower((string)($response->getHeader('Content-Type') ?? ''));
        $responseLocation = (string)($response->getHeader('Location') ?? '');
        $isExpectedEmptyResponse = \strtoupper($method) === 'HEAD'
            || \in_array($statusCode, [204, 205, 304], true)
            || $responseLocation !== ''
            || \str_contains($responseContentType, 'text/event-stream');
        if ($responseBody === '' && !$isExpectedEmptyResponse) {
            $responseRequestId = (string)($response->getHeader('X-Weline-Request-Id') ?? '');
            $responseContentLength = (string)($response->getHeader('Content-Length') ?? '');
            $requestAccept = $request->getHeader('Accept');
            $requestAccept = \is_array($requestAccept) ? \implode(',', $requestAccept) : (string)$requestAccept;
            $router = \method_exists($request, 'getRouter') ? (array)$request->getRouter() : [];
            $lang = '';
            $langLocal = '';
            $currency = '';
            try {
                $lang = (string)\Weline\Framework\Env\WelineEnv::getLang();
                $langLocal = (string)\Weline\Framework\Env\WelineEnv::getLangLocal();
                $currency = (string)\Weline\Framework\Env\WelineEnv::getCurrency();
            } catch (\Throwable) {
            }
            WlsLogger::error_(
                '[UnexpectedEmptyResponse] method=' . $method
                . ' uri=' . ($request->getUri() ?: ($request->getServer('REQUEST_URI') ?? ''))
                . ' status=' . $statusCode
                . ' request_id=' . ($responseRequestId !== '' ? $responseRequestId : '(empty)')
                . ' body_len=' . \strlen($responseBody)
                . ' content_length=' . ($responseContentLength !== '' ? $responseContentLength : '(empty)')
                . ' content_type=' . ($responseContentType !== '' ? $responseContentType : '(empty)')
                . ' location=' . ($responseLocation !== '' ? $responseLocation : '(none)')
                . ' lang=' . ($lang !== '' ? $lang : '(empty)')
                . ' lang_local=' . ($langLocal !== '' ? $langLocal : '(empty)')
                . ' currency=' . ($currency !== '' ? $currency : '(empty)')
                . ' router_module=' . (string)($router['module'] ?? '')
                . ' router_controller=' . (string)($router['controller'] ?? '')
                . ' router_action=' . (string)($router['action'] ?? '')
                . ' accept=' . ($requestAccept !== '' ? $requestAccept : '(empty)')
                . ' worker_id=' . $workerId
                . ' worker_port=' . $port
            );
        }

        if ($responseBody === '' && !$isExpectedEmptyResponse) {
            // Local Always Online: prefer cold-disk anonymous FPC over blank 503.
            if (\function_exists('wlsTryFpcAlwaysOnlineRescue')) {
                $alwaysOnline = wlsTryFpcAlwaysOnlineRescue($policyDecision, 'http');
                if (\is_string($alwaysOnline) && $alwaysOnline !== '') {
                    return $alwaysOnline;
                }
            }
            // 渲染失败不得返回 200 空体：空页会被搜索引擎收录，用户也只会看到白屏。
            // 降级为 503 + Retry-After，让爬虫与用户都按「可重试」处理。
            $degradedBody = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
                . '<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate">'
                . '<title>服务暂时不可用</title></head><body>'
                . '<h1>服务暂时不可用</h1><p>页面渲染未完成，请稍后重试。</p></body></html>';
            $statusCode = 503;
            $responseBody = $degradedBody;
            $response->setHttpResponseCode(503);
            $response->setHeader('Content-Type', 'text/html; charset=UTF-8');
            $response->setHeader('Content-Length', (string)\strlen($degradedBody));
            $response->setHeader('Retry-After', '5');
            $response->setHeader('X-WLS-Degrade', 'empty-response');
            $response->setBody($degradedBody);
        }

        $acceptEncoding = $request->getHeader('Accept-Encoding');
        if ($acceptEncoding && \is_string($acceptEncoding)) {
            $response->compress($acceptEncoding);
        }
        
        $httpResponse = $response->toHttpString($request->isKeepAlive());
        
        // HTTP 规范：HEAD 请求应该返回与 GET 请求相同的响应头，但不返回响应体
        // Content-Length 头部应该保留，告知客户端如果是 GET 请求会返回多大的内容
        if (\strtoupper($method) === 'HEAD') {
            $headerEnd = \strpos($httpResponse, "\r\n\r\n");
            if ($headerEnd !== false) {
                // 只保留响应头部分（包括末尾的 \r\n\r\n）
                $httpResponse = \substr($httpResponse, 0, $headerEnd + 4);
            }
        }
        
        return wlsInjectGlobalRegions($httpResponse, $uri);
    } catch (\Throwable $e) {
        // RequestExitException is control flow owned by the Fiber boundary
        // (204 close-cleanup). Rethrow before logging/rescue so it is never
        // turned into a bogus 500 response.
        $requestExit = \Weline\Framework\Runtime\RequestExitException::findInChain($e);
        if ($requestExit !== null) {
            throw $requestExit;
        }
        // 302 等响应终止为正常控制流，不记错误
        if (!$e instanceof \Weline\Framework\Http\ResponseTerminateException) {
            WlsLogger::error_("请求处理错误: " . $e->getMessage() . " (文件: " . $e->getFile() . ":" . $e->getLine() . ")");
            w_log_error('[WLS Worker] Request error: ' . $e->getMessage());
        }

        if (!$e instanceof \Weline\Framework\Http\ResponseTerminateException
            && \function_exists('wlsTryFpcAlwaysOnlineRescue')
        ) {
            $alwaysOnline = wlsTryFpcAlwaysOnlineRescue($policyDecision, 'http');
            if (\is_string($alwaysOnline) && $alwaysOnline !== '') {
                return $alwaysOnline;
            }
        }

        $statusCode = 500;
        $errorMessage = $e->getMessage() ?: 'Internal Server Error';
        
        if ($e instanceof \Weline\Framework\App\Exception) {
            $code = $e->getCode();
            if ($code >= 400 && $code < 600) {
                $statusCode = $code;
            }
        }
        
        $isDev = \defined('DEV') && DEV;
        if ($isDev || (\defined('DEBUG') && DEBUG)) {
            $errorBody = \json_encode([
                'error' => true,
                'message' => $errorMessage,
                'exception' => \get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => \explode("\n", $e->getTraceAsString()),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        } else {
            // 生产模式：非 App\Exception 不暴露内部错误细节
            $safeMessage = ($e instanceof \Weline\Framework\App\Exception) ? $errorMessage : 'Internal Server Error';
            $errorBody = \json_encode([
                'error' => true,
                'message' => $safeMessage,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        if ($errorBody === false) {
            $errorBody = '{"error":true,"message":"JSON encode failed"}';
        }
        
        $response = \Weline\Framework\Http\Response::fromContent($errorBody, $statusCode, 'application/json; charset=utf-8');
        
        return $response->toHttpString(false);
    } finally {
        ErrorBootstrap::clearRequestContext();
        wlsResetLongRunningExecutionLimit();
    }
}

/**
 * 处理静态文件请求（WLS 模式特有）
 * 
 * 在 WLS 模式下，PHP 的 header() 和 readfile() 不起作用，
 * 需要在 Worker 层面直接读取文件并返回 HTTP 响应字符串。
 * 
 * 内存缓存策略：
 * - 小于 1MB 的文件缓存到内存，避免重复读取磁盘
 * - 缓存有效期 7 天（基于文件修改时间验证）
 * - 大于 1MB 的文件直接从磁盘读取（避免内存占用过大）
 * 
 * @param string $uri 请求 URI
 * @param string $rawRequest 原始请求（用于获取 If-Modified-Since 等头部）
 * @return string|null 如果是静态文件则返回 HTTP 响应字符串，否则返回 null
 */
function handleStaticFile(string $uri, string $rawRequest): ?string
{
    \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache(null);
    $requestTarget = $uri;
    $requestLine = \explode("\r\n", $rawRequest, 2)[0] ?? '';
    if (\is_string($requestLine) && $requestLine !== '') {
        $requestLineParts = \explode(' ', $requestLine, 3);
        if (isset($requestLineParts[1]) && \trim((string)$requestLineParts[1]) !== '') {
            $requestTarget = (string)$requestLineParts[1];
        }
    }
    $keepAlive = isKeepAlive($rawRequest);
    $connectionHeader = $keepAlive ? 'keep-alive' : 'close';

    // ========== 静态文件内存缓存（冷热淘汰策略） ==========
    static $staticFileCache = [];
    static $staticFileCacheTotalSize = 0;
    static $staticFileCacheMaxAge = 31536000;
    /** @var array<string, string> normalized URI => cached absolute path */
    static $staticUriIndex = [];
    static $staticUriIndexMaxEntries = 4096;

    $maxTotal = \Weline\Server\Service\WlsWorkerGlobals::getStaticCacheMaxTotal();
    $maxSize = \Weline\Server\Service\WlsWorkerGlobals::getStaticCacheMaxSize();
    $evictionThreshold = \Weline\Server\Service\WlsWorkerGlobals::getCacheEvictionThreshold();
    
    // 特殊命令：清理内存缓存
    if ($uri === '__CLEAR_CACHE__') {
        $count = \count($staticFileCache);
        $size = $staticFileCacheTotalSize;
        $staticFileCache = [];
        $staticFileCacheTotalSize = 0;
        $staticUriIndex = [];
        \Weline\Server\Service\WorkerStaticResponseL1::clear();
        return "cleared:{$count}:{$size}";
    }
    
    // 特殊命令：获取缓存状态
    if ($uri === '__CACHE_STATUS__') {
        return \json_encode([
            'count' => \count($staticFileCache),
            'size' => $staticFileCacheTotalSize,
            'max_total' => $maxTotal,
            'uri_index_count' => \count($staticUriIndex),
            'uri_index_max_entries' => $staticUriIndexMaxEntries,
            'response_l1' => \Weline\Server\Service\WorkerStaticResponseL1::status(),
        ]);
    }

    // 冷热淘汰函数
    $evictColdCache = static function (int $neededSpace) use (&$staticFileCache, &$staticFileCacheTotalSize, $maxTotal, $evictionThreshold): void {
        $targetSize = $maxTotal - $evictionThreshold - $neededSpace;
        if ($staticFileCacheTotalSize <= $targetSize) return;
        
        $now = wlsWorkerMonotonicNow();
        $candidates = [];
        foreach ($staticFileCache as $path => $item) {
            $hits = $item['hits'] ?? 0;
            $lastAccess = $item['last_access'] ?? $item['cached_at'];
            $age = $now - $lastAccess;
            $recencyBonus = \max(0, 100 - (int)($age / 60));
            $score = $hits * 10 + $recencyBonus;
            $candidates[] = ['path' => $path, 'score' => $score, 'size' => $item['size']];
        }
        \usort($candidates, fn($a, $b) => $a['score'] <=> $b['score']);
        foreach ($candidates as $c) {
            if ($staticFileCacheTotalSize <= $targetSize) break;
            if (isset($staticFileCache[$c['path']])) {
                $staticFileCacheTotalSize -= $staticFileCache[$c['path']]['size'];
                unset($staticFileCache[$c['path']]);
            }
        }
    };
    
    // 静态文件扩展名列表
    //
    // ⚠️ 这是「快路径」清单，不是安全边界：不匹配的请求会 return null 并继续
    // 交给框架（Router\Core::StaticFile），后者会执行完整口径
    // Framework\Deploy\StaticPublicSurface。切勿把「传输层不接管」理解成「允许」——
    // 那正是纯 WLS 下 PHP 源码被原样回吐的成因。
    //
    // 本清单必须与 Framework\Deploy\StaticPublicSurface::FAST_PATH_EXTENSIONS
    // 完全一致（且为其 SERVABLE_EXTENSIONS 的子集），由
    // Framework/Test/Unit/Deploy/StaticPublicSurfaceContractTest 锁定。
    static $staticExtensions = [
        'css', 'js', 'map',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp',
        'woff', 'woff2', 'eot', 'ttf', 'otf',
        'mp4', 'mp3', 'm4a', 'aac', 'webm', 'ogg', 'm3u8',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'txt', 'json', 'xml',
        'zip', 'rar', '7z', 'gz', 'tar', 'apk', 'ipa',
    ];
    
    // MIME 类型映射
    static $mimeTypes = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'map' => 'application/json',
        'json' => 'application/json; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'bmp' => 'image/bmp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'eot' => 'application/vnd.ms-fontobject',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogg' => 'audio/ogg',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'm3u8' => 'application/vnd.apple.mpegurl',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'apk' => 'application/vnd.android.package-archive',
        'ipa' => 'application/octet-stream',
        'gz' => 'application/gzip',
    ];
    
    // 解析文件扩展名（去除查询字符串；URL 解码以支持中文等非 ASCII 文件名）
    $uriPath = \Weline\Server\Service\WlsStaticUriPathResolver::resolvePath($requestTarget);
    if ($uriPath === null) {
        \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache([
            'status' => 'rejected',
            'uri' => $requestTarget,
        ]);
        $body = 'Bad Request';
        return "HTTP/1.1 400 Bad Request\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: "
            . \strlen($body)
            . "\r\nConnection: close\r\n\r\n{$body}";
    }
    $extension = \strtolower(\pathinfo($uriPath, PATHINFO_EXTENSION));
    
    // 不是静态文件，交给框架处理
    if (empty($extension) || !\in_array($extension, $staticExtensions, true)) {
        return null;
    }
    
    // URI resolver 已按 segment 完成单次解码和目录边界校验。
    $normalizedUri = \trim($uriPath, '/');
    if ($normalizedUri === '') {
        return null;
    }

    // 真正的 Static L1：普通 GET 命中时不再做路径搜索、stat/filemtime、
    // MIME/ETag/Expires 重算。文件更新由既有 cache epoch / __CLEAR_CACHE__
    // 统一失效；条件请求和 Range 仍走下面的完整校验路径。
    $plainGetCacheEligible = \str_starts_with($rawRequest, 'GET ')
        && \stripos($rawRequest, "\r\nRange:") === false
        && \stripos($rawRequest, "\r\nIf-Modified-Since:") === false
        && \stripos($rawRequest, "\r\nIf-None-Match:") === false
        && \stripos($rawRequest, "\r\nIf-Match:") === false
        && \stripos($rawRequest, "\r\nIf-Unmodified-Since:") === false
        && \stripos($rawRequest, "\r\nIf-Range:") === false;
    // 2026-11-01：静态 URL 不再带 ?v= 版本号，刷新交给「theme:update 就地覆盖 + FPC/CDN 清理」。
    // 进程级静态缓存的 1 年有效期只对「内容寻址文件名」成立；命名路由（handlers/…）会被
    // 就地覆盖，必须按 mtime 校验，否则覆盖后本 worker 仍回吐旧字节。
    // 判定只看 URI，不读盘：内容寻址（32~64 位 hex 文件名校验过）才允许跳过 stat。
    $staticUriContentAddressed = \preg_match(
        '#(?:^|/)[0-9a-f]{32,64}\.(?:css|js|mjs|map|json|svg|png|jpe?g|gif|webp|avif|ico|woff2?|ttf|otf|eot|txt|xml|wasm|mp4|webm|mp3|ogg|wav)$#i',
        '/' . ltrim($normalizedUri, '/')
    ) === 1;
    if ($plainGetCacheEligible && $staticUriContentAddressed && isset($staticUriIndex[$normalizedUri])) {
        $indexedFilename = $staticUriIndex[$normalizedUri];
        $indexed = $staticFileCache[$indexedFilename] ?? null;
        $now = wlsWorkerMonotonicNow();
        if (\is_array($indexed)
            && isset($indexed['content'], $indexed['response_headers_keep_alive'], $indexed['response_headers_close'])
            && ($now - (int)($indexed['cached_at'] ?? 0)) < $staticFileCacheMaxAge
        ) {
            $staticFileCache[$indexedFilename]['hits'] = (int)($indexed['hits'] ?? 0) + 1;
            $staticFileCache[$indexedFilename]['last_access'] = $now;
            \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache([
                'status' => 'hit',
                'uri' => $uriPath,
                'path' => $indexedFilename,
                'source' => 'process_response',
            ]);
            // Process L1 may skip disk search — still remirror for Nginx FPC try_files.
            \Weline\Server\Service\FpcStaticEdgeMirror::mirrorAfterResolve(
                $rawRequest,
                $uriPath,
                $indexedFilename,
            );
            $headers = isKeepAlive($rawRequest)
                ? (string)$indexed['response_headers_keep_alive']
                : (string)$indexed['response_headers_close'];

            return $headers . (string)$indexed['content'];
        }

        unset($staticUriIndex[$normalizedUri]);
    }

    $candidateUris = [];
    $addCandidateUri = static function (string $candidate) use (&$candidateUris): void {
        $candidate = \trim(\str_replace('\\', '/', $candidate), '/');
        if ($candidate === '') {
            return;
        }
        $candidateUris[] = $candidate;
        if (\str_starts_with($candidate, 'pub/')) {
            $stripped = \substr($candidate, 4);
            if ($stripped !== '') {
                $candidateUris[] = $stripped;
            }
        }
    };
    $isCurrencySegment = static fn(string $segment): bool => \Weline\Framework\App\State::isAllowedCurrencyCode($segment);
    $isLocaleSegment = static fn(string $segment): bool => \preg_match('/^[a-z]{2}_[A-Za-z]{2,4}(?:_[A-Z]{2})?$/', $segment) === 1;

    $addCandidateUri($normalizedUri);
    $segments = \array_values(\array_filter(\explode('/', $normalizedUri), static fn(string $segment): bool => $segment !== ''));
    $segmentCount = \count($segments);

    if ($segmentCount >= 2 && $segments[0] === 'pub') {
        $addCandidateUri(\implode('/', \array_slice($segments, 1)));
    }
    if ($segmentCount >= 3 && $isCurrencySegment($segments[1]) && $isLocaleSegment($segments[2])) {
        $addCandidateUri(\implode('/', \array_slice($segments, 3)));
    }
    if ($segmentCount >= 2 && $isCurrencySegment($segments[0]) && $isLocaleSegment($segments[1])) {
        $addCandidateUri(\implode('/', \array_slice($segments, 2)));
    }
    if ($segmentCount >= 1 && $isLocaleSegment($segments[0])) {
        $addCandidateUri(\implode('/', \array_slice($segments, 1)));
    }
    if ($segmentCount >= 2
        && !\str_contains($segments[0], '.')
        && \in_array($segments[1], ['pub', 'statics', 'theme_previews', 'media', '.well-known', 'errors'], true)
    ) {
        $addCandidateUri(\implode('/', \array_slice($segments, 1)));
    }

    $candidateUris = \array_values(\array_unique($candidateUris));

    foreach ($candidateUris as $candidateUri) {
        if (\Weline\Server\Service\StaticRequestBypassDecider::shouldDeferToFramework($candidateUri, $requestTarget)) {
            return null;
        }
    }

    // 查找文件位置（按优先级）
    $filename = null;
    foreach ($candidateUris as $candidateUri) {
        $searchPaths = [];
        $searchPaths = [];
        $diskRel = \str_replace('/', DS, $candidateUri);
        if (\str_starts_with($candidateUri, 'media/')) {
            $mediaRel = \substr($candidateUri, \strlen('media/'));
            $mediaRoot = \defined('MEDIA_DIR') ? \rtrim((string)\constant('MEDIA_DIR'), '/\\') : (\rtrim((string)PUB, '/\\') . DS . 'media');
            $searchPaths[] = $mediaRoot . DS . \str_replace('/', DS, $mediaRel);
        }
        $searchPaths[] = \rtrim((string)PUB, '/\\') . DS . $diskRel;
        $searchPaths[] = BP . 'app' . DS . 'code' . DS . $diskRel;
        // PSR-4 模块目录可能大写（Framework/View），静态 URL 约定小写 view；
        // Linux 大小写敏感，补一次大小写变体，避免模块静态资源 404。
        if (\str_contains($candidateUri, '/view/')) {
            $searchPaths[] = BP . 'app' . DS . 'code' . DS . \str_replace('/view/', '/View/', $diskRel);
        }
        $searchPaths[] = BP . 'vendor' . DS . $diskRel;
        $searchPaths[] = BP . $diskRel;

        foreach ($searchPaths as $path) {
            $path = \str_replace([DS . DS, '//'], DS, $path);
            if (\is_file($path) && \is_readable($path)) {
                $filename = $path;
                break 2;
            }
        }
    }
    
    // 模块静态发布副本缺失时按需补发一次（部署期静态发布被跳过/中断后自愈）。
    if ($filename === null) {
        $filename = wlsTryPublishModuleStatic($uriPath);
    }

    // 文件不存在，交给框架处理（可能是动态生成的资源）
    if ($filename === null) {
        foreach ($candidateUris as $candidateUri) {
            if (\Weline\Server\Service\StaticRequestBypassDecider::shouldReturnFastMissingStatic($candidateUri)) {
                \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache([
                    'status' => 'missing',
                    'uri' => $uriPath,
                    'candidate' => $candidateUri,
                ]);
                $body = 'Static file not found';
                $bodyLength = \strlen($body);
                return "HTTP/1.1 404 Not Found\r\n" .
                    "Content-Type: text/plain; charset=utf-8\r\n" .
                    "Content-Length: {$bodyLength}\r\n" .
                    "Cache-Control: no-store\r\n" .
                    "Connection: close\r\n" .
                    "X-WLS-Static-Missing: fastpath\r\n" .
                    "\r\n" .
                    $body;
            }
        }
        return null;
    }

    // DEV / non-pub resolves: mirror into generated/static/live/{host}/{path}
    // so managed Nginx can try_files without reading app/code next time.
    \Weline\Server\Service\FpcStaticEdgeMirror::mirrorAfterResolve($rawRequest, $uriPath, $filename);
    
    // 默认标记为 MISS（非内存缓存命中）
    \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache([
        'status' => 'miss',
        'uri' => $uriPath,
        'path' => $filename,
    ]);

    $validatedCached = null;
    $cacheHeaderStatus = 'MISS';
    $now = wlsWorkerMonotonicNow();
    if (isset($staticFileCache[$filename])) {
        $cached = $staticFileCache[$filename];
        if (($cached['mtime'] ?? null) === \filemtime($filename)
            && ($now - (int)($cached['cached_at'] ?? 0)) < $staticFileCacheMaxAge
        ) {
            $validatedCached = $cached;
            $cacheHeaderStatus = 'HIT';
            $cacheInfo = \Weline\Server\Service\WlsWorkerGlobals::getLastStaticCache() ?: [];
            $cacheInfo['status'] = 'hit';
            \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache($cacheInfo);
            $staticFileCache[$filename]['hits'] = ($cached['hits'] ?? 0) + 1;
            $staticFileCache[$filename]['last_access'] = $now;
        } else {
            $staticFileCacheTotalSize -= $cached['size'];
            unset($staticFileCache[$filename]);
        }
    }
    
    // 获取文件修改时间
    $mtime = \filemtime($filename);
    $lastModified = \gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
    $etag = 'W/"' . \md5($filename . $mtime) . '"';

    // 条件先于 Range；mtime 校验器由各编码共享，统一使用弱标签。
    $conditions = [];
    foreach (['If-Match', 'If-Unmodified-Since', 'If-None-Match', 'If-Modified-Since'] as $name) {
        $value = getHeaderValue($rawRequest, $name);
        if ($value !== null) {
            $conditions[\strtolower($name)] = $value;
        }
    }
    $conditionStatus = \Weline\Server\Service\WorkerStaticResponseL1::preconditionStatus($conditions, $etag, $mtime);
    if ($conditionStatus === 412) {
        return "HTTP/1.1 412 Precondition Failed\r\nContent-Length: 0\r\nETag: {$etag}\r\n"
            . "Last-Modified: {$lastModified}\r\nVary: Accept-Encoding\r\nConnection: {$connectionHeader}\r\n\r\n";
    }
    if ($conditionStatus === 304) {
        return "HTTP/1.1 304 Not Modified\r\nETag: {$etag}\r\n"
            . "Last-Modified: {$lastModified}\r\nAccept-Ranges: bytes\r\nVary: Accept-Encoding\r\n"
            . "X-WLS-Static-Cache: {$cacheHeaderStatus}\r\nConnection: {$connectionHeader}\r\n\r\n";
    }
    
    // 获取文件大小
    $fileSize = \filesize($filename);
    
    // 获取 MIME 类型
    $mimeType = $mimeTypes[$extension] ?? 'application/octet-stream';
    
    // 缓存控制（2026-11-01 用户决定：静态资源统一强缓存 1 年）
    // URL 不再带版本号，靠 theme:update 就地覆盖 + FPC 页桶重指 + CDN 前缀清理来换内容；
    // 浏览器侧代价：旧标签页会继续用旧资源直到刷新，属已确认接受的取舍。
    $maxAge = 31536000;
    $staticCacheControl = "public, max-age={$maxAge}, immutable";
    $expires = \gmdate('D, d M Y H:i:s', \time() + \max(1, $maxAge)) . ' GMT';
    
    // 大文件阈值（超过此大小使用流式传输标记）
    $largeFileThreshold = 2 * 1024 * 1024; // 2MB
    
    $method = wlsStaticRequestMethod($rawRequest);
    $range = wlsResolveStaticByteRange(
        $method === 'GET' ? getHeaderValue($rawRequest, 'Range') : null,
        getHeaderValue($rawRequest, 'If-Range'),
        $fileSize,
        $etag,
        $mtime,
    );
    if ($range['status'] === 'unsatisfiable') {
        return "HTTP/1.1 416 Range Not Satisfiable\r\n"
            . "Content-Range: bytes */{$fileSize}\r\nContent-Length: 0\r\n"
            . "Accept-Ranges: bytes\r\nConnection: {$connectionHeader}\r\n\r\n";
    }
    $isRangeRequest = $range['status'] === 'range';
    $rangeStart = $range['start'];
    $rangeEnd = $range['end'];
    $contentLength = $range['length'];
    
    // 小文件：直接读取并返回（精简响应头，移除冗余信息）
    if ($fileSize <= $largeFileThreshold && !$isRangeRequest) {
        $content = $validatedCached['content'] ?? null;
        $fromCache = $validatedCached !== null;
        $now = $now ?? wlsWorkerMonotonicNow();
        
        // ========== 内存缓存策略（冷热淘汰） ==========
        if ($fileSize <= $maxSize) {
            // 检查缓存是否存在且有效
            if (!$fromCache && isset($staticFileCache[$filename])) {
                $cached = $staticFileCache[$filename];
                if ($cached['mtime'] === $mtime && ($now - $cached['cached_at']) < $staticFileCacheMaxAge) {
                    $content = $cached['content'];
                    $fromCache = true;
                    $cacheInfo = \Weline\Server\Service\WlsWorkerGlobals::getLastStaticCache() ?: [];
                    $cacheInfo['status'] = 'hit';
                    \Weline\Server\Service\WlsWorkerGlobals::setLastStaticCache($cacheInfo);
                    // 更新访问统计（冷热计数）
                    $staticFileCache[$filename]['hits'] = ($cached['hits'] ?? 0) + 1;
                    $staticFileCache[$filename]['last_access'] = $now;
                } else {
                    $staticFileCacheTotalSize -= $cached['size'];
                    unset($staticFileCache[$filename]);
                }
            }
            
            if ($content === null) {
                $content = \Weline\Server\Runtime\Async\AsyncBizAdapters::fileGetContentsWithYield($filename);
                if ($content === false) {
                    return null;
                }
                
                // 剩余空间不足时启动冷热淘汰
                $remainingSpace = $maxTotal - $staticFileCacheTotalSize;
                if ($remainingSpace - $fileSize < $evictionThreshold) {
                    $evictColdCache($fileSize);
                }
                
                if ($staticFileCacheTotalSize + $fileSize <= $maxTotal) {
                    $staticFileCache[$filename] = [
                        'content' => $content,
                        'mtime' => $mtime,
                        'size' => $fileSize,
                        'cached_at' => $now,
                        'hits' => 1,
                        'last_access' => $now,
                    ];
                    $staticFileCacheTotalSize += $fileSize;
                }
            }
        } else {
            $content = \Weline\Server\Runtime\Async\AsyncBizAdapters::fileGetContentsWithYield($filename);
            if ($content === false) {
                return null;
            }
        }
        
        // 使用实际内容长度，避免 Content-Length 与实际内容不匹配
        $actualContentLength = \strlen($content);
        
        // 验证内容长度与文件大小
        if ($actualContentLength !== $fileSize && !$fromCache) {
            // 文件可能在读取过程中被修改，重新读取
            $content = \Weline\Server\Runtime\Async\AsyncBizAdapters::fileGetContentsWithYield($filename);
            if ($content === false) {
                return null;
            }
            $actualContentLength = \strlen($content);
        }
        
        $responseHeaders = "HTTP/1.1 200 OK\r\n";
        $responseHeaders .= "Content-Type: {$mimeType}\r\n";
        $responseHeaders .= "Content-Length: {$actualContentLength}\r\n";
        $responseHeaders .= "Cache-Control: {$staticCacheControl}\r\n";
        $responseHeaders .= "ETag: {$etag}\r\n";
        $responseHeaders .= "Vary: Accept-Encoding\r\n";
        $responseHeaders .= "Last-Modified: {$lastModified}\r\n";
        $responseHeaders .= "Accept-Ranges: bytes\r\n";
        $responseHeaders .= "Connection: {$connectionHeader}\r\n";
        // WLS 内存缓存状态标识（HIT=内存缓存命中, MISS=磁盘读取）
        $responseHeaders .= "X-WLS-Static-Cache: " . ($fromCache ? 'HIT' : 'MISS') . "\r\n";
        $responseHeaders .= "X-WLS-File-Size: {$fileSize}\r\n";
        $responseHeaders .= "X-WLS-Content-Length: {$actualContentLength}\r\n";
        $responseHeaders .= "\r\n";
        $response = $responseHeaders . ($method === 'HEAD' ? '' : $content);

        if (isset($staticFileCache[$filename])) {
            $cachedResponseHeaders = (string)\preg_replace(
                '/^X-WLS-Static-Cache:\s*(?:MISS|HIT)\r?$/mi',
                'X-WLS-Static-Cache: HIT',
                $responseHeaders,
            );
            $staticFileCache[$filename]['response_headers_keep_alive'] = $cachedResponseHeaders;
            $staticFileCache[$filename]['response_headers_close'] = (string)\preg_replace(
                '/^Connection:\s*keep-alive\r?$/mi',
                'Connection: close',
                $cachedResponseHeaders,
            );
            if (!isset($staticUriIndex[$normalizedUri])
                && \count($staticUriIndex) >= $staticUriIndexMaxEntries
            ) {
                // URI aliases are attacker-controlled even though file bytes
                // are bounded by the content cache. Keep the O(1) route index
                // bounded as well; epoch clear still resets it immediately.
                \array_shift($staticUriIndex);
            }
            $staticUriIndex[$normalizedUri] = $filename;
        }
        
        // 验证响应完整性
        $headerEndPos = \strpos($response, "\r\n\r\n");
        $actualBodyLen = \strlen($response) - $headerEndPos - 4;
        if ($method !== 'HEAD' && $actualBodyLen !== $actualContentLength) {
            return "HTTP/1.1 500 Internal Server Error\r\n" .
                   "Content-Type: text/plain\r\n" .
                   "Content-Length: 25\r\n" .
                   "Connection: close\r\n" .
                   "\r\n" .
                   "Response build error: {$actualBodyLen}/{$actualContentLength}";
        }

        if ($method === 'GET') {
            \Weline\Server\Service\WorkerStaticResponseL1::publish(
                $requestTarget,
                $response,
                $filename,
                $etag,
                $lastModified,
                $staticFileCacheMaxAge,
            );
        }
        
        return $response;
    }
    
    // 大文件或 Range 请求：使用分块读取
    $fp = @\fopen($filename, 'rb');
    if ($fp === false) {
        return null;
    }
    
    // 定位到起始位置
    if ($rangeStart > 0) {
        \fseek($fp, $rangeStart);
    }
    
    // 构建精简响应头
    if ($isRangeRequest) {
        $response = "HTTP/1.1 206 Partial Content\r\n";
        $response .= "Content-Range: bytes {$rangeStart}-{$rangeEnd}/{$fileSize}\r\n";
    } else {
        $response = "HTTP/1.1 200 OK\r\n";
    }
    
    $response .= "Content-Type: {$mimeType}\r\n";
    $response .= "Content-Length: {$contentLength}\r\n";
    $response .= "Cache-Control: {$staticCacheControl}\r\n";
    $response .= "ETag: {$etag}\r\n";
    $response .= "Vary: Accept-Encoding\r\n";
    $response .= "Last-Modified: {$lastModified}\r\n";
    $response .= "Accept-Ranges: bytes\r\n";
    $response .= "Connection: {$connectionHeader}\r\n";
    // WLS 内存缓存状态标识（DISK=大文件/Range请求，不缓存直接磁盘读取）
    $response .= "X-WLS-Static-Cache: DISK\r\n";
    $response .= "X-WLS-File-Size: {$fileSize}\r\n";
    $response .= "\r\n";
    
    // 分块读取文件内容
    // 注意：必须确保实际读取的字节数与 Content-Length 匹配
    $chunkSize = 64 * 1024;
    $remaining = $contentLength;
    $totalRead = 0;
    
    while ($method !== 'HEAD' && $remaining > 0 && !\feof($fp)) {
        $readSize = \min($chunkSize, $remaining);
        $chunk = \fread($fp, $readSize);
        if ($chunk === false) {
            // 读取失败，关闭文件并返回错误
            \fclose($fp);
            return "HTTP/1.1 500 Internal Server Error\r\n" .
                   "Content-Type: text/plain\r\n" .
                   "Content-Length: 21\r\n" .
                   "Connection: close\r\n" .
                   "\r\n" .
                   "File read error: {$uri}";
        }
        $chunkLen = \strlen($chunk);
        if ($chunkLen === 0) {
            // EOF 提前到达，可能是文件在读取过程中被修改
            break;
        }
        $response .= $chunk;
        $remaining -= $chunkLen;
        $totalRead += $chunkLen;
    }
    
    \fclose($fp);
    
    // 验证实际读取字节数与 Content-Length
    // 如果不匹配，需要修正响应或返回错误
    if ($method !== 'HEAD' && $totalRead !== $contentLength) {
        // 文件可能在读取过程中被修改，返回错误而不是不完整的响应
        return "HTTP/1.1 500 Internal Server Error\r\n" .
               "Content-Type: text/plain\r\n" .
               "Content-Length: 35\r\n" .
               "Connection: close\r\n" .
               "\r\n" .
               "File changed during read: {$totalRead}/{$contentLength}";
    }
    
    return $response;
}
