<?php

declare(strict_types=1);

namespace Weline\Server\Shared\Connection;


use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Server\Scheduler\FiberScheduler;
use Weline\Server\Shared\Contract\ConnectionPoolInterface;
use Weline\Server\Shared\Contract\PooledConnectionInterface;

class ConnectionPoolManager implements ConnectionPoolInterface
{
    private static function monotonicSeconds(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }

    /** @var array<string, self> */
    private static array $instances = [];

    /**
     * lease_fiber_id: acquire 时记录 spl_object_id(Fiber::getCurrent())，无 Fiber 时为 0。
     * 用于防止跨 Fiber 误 release 将「半包协议状态」的连接标记为空闲（见 release）。
     *
     * @var array<int, array{conn:PooledConnection,busy:bool,last_used:float,lease_fiber_id:?int}>
     */
    private array $pool = [];
    private float $nextConnectAttemptAt = 0.0;
    private int $consecutiveConnectFailures = 0;
    private string $lastConnectFailureReason = '';

    /**
     * 池槽必须为带 conn 的完整结构；Fiber 交错下对 $pool[$idx]['busy'] 等字段赋值可能在错误 idx 上生成缺 conn 的残缺项，须统一经此校验。
     *
     * @param array<mixed> $item
     */
    private static function poolConnFromSlot(array $item): ?PooledConnectionInterface
    {
        $c = $item['conn'] ?? null;

        return $c instanceof PooledConnectionInterface ? $c : null;
    }

    public static function getInstance(string $host, int $port, array $options = []): self
    {
        $normalizedOptions = self::normalizeOptions($options);
        $tokenFileName = (string)($normalizedOptions['token_file_name'] ?? '');
        if ($tokenFileName === '') {
            $tokenFileName = \Weline\Server\Service\SharedStateRuntimeScope::defaultTokenFileNameForRole(
                (string)($normalizedOptions['service_type'] ?? 'session'),
                $port
            );
            $normalizedOptions['token_file_name'] = $tokenFileName;
        }
        $authorityRoleHint = \strtolower(
            (string)($normalizedOptions['service_type'] ?? '') . ' ' . $tokenFileName,
        );
        $authorityRole = \str_contains($authorityRoleHint, 'memory')
            ? 'memory_server'
            : 'session_server';
        if ((string)($normalizedOptions['token_authority_instance'] ?? '') === '') {
            $normalizedOptions['token_authority_instance']
                = \Weline\Server\Session\Server\SharedStateTokenStore::defaultInstance(
                    $authorityRole,
                    $host,
                    $port,
                );
        }
        // 默认池按连接身份字段（host:port:token）复用；显式 profile 用于隔离启动协调器等
        // 具有不同 deadline/cooldown 语义的控制面连接，避免被请求热路径的 fail-fast 参数污染。
        $poolProfile = \trim((string)($normalizedOptions['pool_profile'] ?? ''));
        $tokenAuthorityInstance = (string)($normalizedOptions['token_authority_instance'] ?? '');
        $key = $host . ':' . $port . ':' . $tokenFileName . ':' . \hash(
            'sha256',
            $poolProfile . "\0" . $tokenAuthorityInstance,
        );
        if (!isset(self::$instances[$key])) {
            self::$instances[$key] = new self($host, $port, $normalizedOptions);
        } else {
            self::$instances[$key]->mergeOptions($normalizedOptions);
        }
        return self::$instances[$key];
    }

    /**
     * 丢弃指定 host:port:token 的连接池（关闭套接字并移除单例），用于共享侧车冷启动探测前清理陈旧状态。
     */
    public static function discardPool(
        string $host,
        int $port,
        string $tokenFileName = '',
        ?string $poolProfile = null
    ): void {
        $tokenFileName = self::normalizeTokenFileName($tokenFileName);
        $normalizedProfile = $poolProfile !== null ? \trim($poolProfile) : null;
        foreach (self::$instances as $key => $instance) {
            if ($instance->host !== $host
                || $instance->port !== $port
                || (string)($instance->options['token_file_name'] ?? '') !== $tokenFileName
                || ($normalizedProfile !== null
                    && \trim((string)($instance->options['pool_profile'] ?? '')) !== $normalizedProfile)) {
                continue;
            }
            $instance->shutdown();
            unset(self::$instances[$key]);
        }
    }

    /**
     * 在已启用 SchedulerSystem + 已注入 FiberScheduler 的前提下，将回调放入 Fiber 并泵送 tick，
     * 使池内 ensureMinIdleConnections 的 SchedulerSystem::yield() 能生效；结束后不保留任何额外调度状态。
     */
    public static function runWithFiberScheduler(FiberScheduler $scheduler, callable $body): void
    {
        $fiber = new \Fiber($body);
        $fiber->start();
        $guard = 0;
        while (!$fiber->isTerminated()) {
            $scheduler->tick();
            if ($fiber->isSuspended() && $scheduler->getNextTimerDelay() === null) {
                if (++$guard > 5000) {
                    \Weline\Server\Log\WlsLogger::warning_('[ConnectionPool] Fiber 预热挂起但无到期定时器，中止泵送');
                    break;
                }
                SchedulerSystem::usleep(500);
            } else {
                $guard = 0;
            }
        }
    }

    /**
     * 合并后续 getInstance 传入的池参数（取 max(min_idle)、max(max_size) 等），
     * 避免「先探测 min_idle=0 占坑」导致后续显式长连参数永远不生效。
     *
     * @param array<string, mixed> $incoming
     */
    private function mergeOptions(array $incoming): void
    {
        $a = $this->options;
        if ((string)($a['token_authority_instance'] ?? '')
            !== (string)($incoming['token_authority_instance'] ?? '')
        ) {
            throw new \LogicException(
                'A shared-state connection pool cannot change capability authority.'
            );
        }
        $merged = $a;
        $merged['min_idle'] = \max((int)($a['min_idle'] ?? 0), (int)($incoming['min_idle'] ?? 0));
        $merged['max_size'] = \max((int)($a['max_size'] ?? 8), (int)($incoming['max_size'] ?? 8));
        // 连接/读超时取更小值：同池被探测端或慢参数污染后，后续业务请求应保持 fail-fast。
        $merged['connect_timeout'] = self::mergeFloatOptionPreferLower(
            $a['connect_timeout'] ?? null,
            $incoming['connect_timeout'] ?? null,
            1.0
        );
        $merged['timeout'] = self::mergeFloatOptionPreferLower(
            $a['timeout'] ?? null,
            $incoming['timeout'] ?? null,
            2.0
        );
        $merged['idle_timeout'] = \max((float)($a['idle_timeout'] ?? 300.0), (float)($incoming['idle_timeout'] ?? 300.0));
        $merged['pool_health_ping_idle'] = (bool)(($a['pool_health_ping_idle'] ?? false) || ($incoming['pool_health_ping_idle'] ?? false));
        $merged['fail_fast_on_cooldown'] = (bool)(($a['fail_fast_on_cooldown'] ?? false) || ($incoming['fail_fast_on_cooldown'] ?? false));
        $merged['log_connect_fail'] = (bool)(($a['log_connect_fail'] ?? true) || ($incoming['log_connect_fail'] ?? false));
        $merged['log_pool_lifecycle'] = (bool)(($a['log_pool_lifecycle'] ?? true) && ($incoming['log_pool_lifecycle'] ?? true));
        if (isset($incoming['service_type']) && \trim((string)$incoming['service_type']) !== '') {
            $merged['service_type'] = (string)$incoming['service_type'];
        }
        $timeoutsChanged = !\array_key_exists('connect_timeout', $a)
            || !\array_key_exists('timeout', $a)
            || (float)$a['connect_timeout'] !== $merged['connect_timeout']
            || (float)$a['timeout'] !== $merged['timeout'];
        $this->options = $merged;
        if ($timeoutsChanged) {
            $this->refreshIdleConnectionTimeouts();
        }
        $this->ensureMinIdleConnections();
    }

    /**
     * Push current pool timeouts onto idle connections so prewarm sockets do not
     * keep a longer readonly budget after a later facade merge.
     */
    private function refreshIdleConnectionTimeouts(): void
    {
        foreach (\array_keys($this->pool) as $idx) {
            $item = $this->pool[$idx] ?? null;
            if (!\is_array($item) || ($item['busy'] ?? false)) {
                continue;
            }
            $conn = self::poolConnFromSlot($item);
            if ($conn instanceof PooledConnection) {
                $this->applyCurrentTimeouts($conn);
            }
        }
    }

    private function applyCurrentTimeouts(PooledConnectionInterface $conn): void
    {
        if ($conn instanceof PooledConnection) {
            $conn->applyTimeouts(
                (float)($this->options['connect_timeout'] ?? 1.0),
                (float)($this->options['timeout'] ?? 2.0)
            );
        }
    }

    /**
     * 补足最小空闲长连接（Worker/门面侧 pool_min_idle 依赖此项）。
     */
    private function ensureMinIdleConnections(): void
    {
        $minIdle = \max(0, (int)($this->options['min_idle'] ?? 0));
        if ($minIdle <= 0) {
            return;
        }
        $maxSize = \max(1, (int)($this->options['max_size'] ?? 8));
        while (true) {
            $idleConnected = 0;
            $purged = false;
            foreach (\array_keys($this->pool) as $idx) {
                $item = $this->pool[$idx] ?? null;
                if (!\is_array($item)) {
                    unset($this->pool[$idx]);
                    $purged = true;
                    continue;
                }
                $conn = self::poolConnFromSlot($item);
                if ($conn === null) {
                    unset($this->pool[$idx]);
                    $purged = true;
                    continue;
                }
                if (!($item['busy'] ?? false) && $conn->isConnected()) {
                    $idleConnected++;
                }
            }
            if ($purged) {
                $this->pool = \array_values($this->pool);
            }
            if ($idleConnected >= $minIdle || \count($this->pool) >= $maxSize) {
                break;
            }
            $conn = $this->createConnection();
            if (!$conn->connect()) {
                break;
            }
            $this->registerConnectSuccess();
            $this->pool[] = [
                'conn' => $conn,
                'busy' => false,
                'last_used' => self::monotonicSeconds(),
                'lease_fiber_id' => null,
            ];
            // WLS 下在 Fiber 内预热时让出，避免独占 Worker/Dispatcher 主循环前的同步段
            SchedulerSystem::yield();
        }
    }

    /** @param array<string, mixed> $options */
    private function __construct(
        private readonly string $host,
        private readonly int $port,
        private array $options
    ) {
        // 默认 0：就绪探测等场景不得在建池时抢先建连；显式 min_idle / pool_min_idle 仍会预热。
        $this->ensureMinIdleConnections();
    }

    public function acquire(float $timeoutSec = 0.05): ?PooledConnectionInterface
    {
        $startTime = self::monotonicSeconds();
        $deadline = $startTime + $timeoutSec;
        $maxSize = \max(1, (int)($this->options['max_size'] ?? 8));
        $retryCount = 0;

        $leaseFiberId = self::currentFiberLeaseId();

        while (self::monotonicSeconds() <= $deadline) {
            if ($this->isInConnectCooldown()) {
                if ((bool)($this->options['fail_fast_on_cooldown'] ?? false)) {
                    $this->recordAcquireMetric($startTime, 'cooldown', $retryCount);
                    $this->incrementMetric('wls_pool_acquire_cooldown_fast_fail_total', []);

                    return null;
                }
                $retryCount++;
                $this->sleepUntilRetryWindow($deadline);
                continue;
            }
            $purgedAcquire = false;
            foreach (\array_keys($this->pool) as $idx) {
                $item = $this->pool[$idx] ?? null;
                if (!\is_array($item)) {
                    unset($this->pool[$idx]);
                    $purgedAcquire = true;
                    continue;
                }
                $conn = self::poolConnFromSlot($item);
                if ($conn === null) {
                    unset($this->pool[$idx]);
                    $purgedAcquire = true;
                    continue;
                }
                if ($item['busy'] ?? false) {
                    continue;
                }
                // Reserve before connect: socket authentication may suspend this Fiber.
                $this->pool[$idx] = [
                    'conn' => $conn,
                    'busy' => true,
                    'last_used' => self::monotonicSeconds(),
                    'lease_fiber_id' => $leaseFiberId,
                ];
                $acquired = false;
                try {
                    if (!$conn->isConnected() && !$conn->connect()) {
                        $this->registerConnectFailure('reuse_connect');
                        continue;
                    }
                    if (!$this->ownsConnectionLease($conn, $leaseFiberId)) {
                        continue;
                    }
                    $this->registerConnectSuccess();
                    $this->applyCurrentTimeouts($conn);
                    $acquired = true;
                } finally {
                    if (!$acquired && $this->ownsConnectionLease($conn, $leaseFiberId)) {
                        $this->release($conn);
                    }
                }

                // 记录成功获取延迟
                $this->recordAcquireMetric($startTime, 'success', $retryCount);

                if ($purgedAcquire) {
                    $this->pool = \array_values($this->pool);
                }

                return $conn;
            }
            if ($purgedAcquire) {
                $this->pool = \array_values($this->pool);
            }

            if (\count($this->pool) < $maxSize) {
                $conn = $this->createConnection();
                // Count connecting sockets toward capacity before any I/O yield.
                $this->pool[] = [
                    'conn' => $conn,
                    'busy' => true,
                    'last_used' => self::monotonicSeconds(),
                    'lease_fiber_id' => $leaseFiberId,
                ];
                $acquired = false;
                try {
                    if ($conn->connect() && $this->ownsConnectionLease($conn, $leaseFiberId)) {
                        $this->registerConnectSuccess();
                        $this->applyCurrentTimeouts($conn);
                        $acquired = true;
                        $this->recordAcquireMetric($startTime, 'success', $retryCount);
                        return $conn;
                    }
                    $this->registerConnectFailure('create_connect');
                } catch (\Throwable $e) {
                    $this->log('Connection failed during acquire: ' . $e->getMessage());
                    $this->registerConnectFailure('create_exception');
                } finally {
                    if (!$acquired && $this->ownsConnectionLease($conn, $leaseFiberId)) {
                        $this->invalidate($conn);
                    }
                }

            }
            $retryCount++;
            SchedulerSystem::usleep(1000);
        }

        // 记录超时
        $this->recordAcquireMetric($startTime, 'timeout', $retryCount);
        $this->incrementMetric('wls_pool_acquire_timeout_total', []);

        return null;
    }

    private function ownsConnectionLease(PooledConnectionInterface $connection, int $leaseFiberId): bool
    {
        foreach ($this->pool as $item) {
            if (\is_array($item) && self::poolConnFromSlot($item) === $connection
                && ($item['busy'] ?? false)
                && ($item['lease_fiber_id'] ?? null) === $leaseFiberId) {
                return true;
            }
        }
        return false;
    }

    public function release(PooledConnectionInterface $connection): void
    {
        $currentLease = self::currentFiberLeaseId();

        $purgedRelease = false;
        foreach (\array_keys($this->pool) as $idx) {
            $item = $this->pool[$idx] ?? null;
            if (!\is_array($item)) {
                unset($this->pool[$idx]);
                $purgedRelease = true;
                continue;
            }
            $slotConn = self::poolConnFromSlot($item);
            if ($slotConn === null) {
                unset($this->pool[$idx]);
                $purgedRelease = true;
                continue;
            }
            if ($slotConn !== $connection) {
                continue;
            }

            $expected = $item['lease_fiber_id'] ?? 0;
            if ($expected !== $currentLease) {
                $this->incrementMetric('wls_pool_fiber_lease_violation_total', ['op' => 'release']);
                $this->log(\sprintf(
                    'release ignored: fiber lease mismatch (expected=%s current=%s), invalidating',
                    (string)$expected,
                    (string)$currentLease
                ));
                if ($purgedRelease) {
                    $this->pool = \array_values($this->pool);
                }
                $this->invalidate($connection);

                return;
            }

            $this->pool[$idx] = [
                'conn' => $connection,
                'busy' => false,
                'last_used' => self::monotonicSeconds(),
                'lease_fiber_id' => null,
            ];

            if ($purgedRelease) {
                $this->pool = \array_values($this->pool);
            }

            return;
        }
        if ($purgedRelease) {
            $this->pool = \array_values($this->pool);
        }
    }

    public function invalidate(PooledConnectionInterface $connection): void
    {
        foreach (\array_keys($this->pool) as $idx) {
            $item = $this->pool[$idx] ?? null;
            if (!\is_array($item)) {
                unset($this->pool[$idx]);
                continue;
            }
            $slotConn = self::poolConnFromSlot($item);
            if ($slotConn === null) {
                unset($this->pool[$idx]);
                continue;
            }
            if ($slotConn === $connection) {
                $slotConn->close();
                unset($this->pool[$idx]);
                $this->pool = \array_values($this->pool);
                return;
            }
        }
        $this->pool = \array_values($this->pool);
    }

    public function healthCheck(): bool
    {
        $ok = true;
        $now = self::monotonicSeconds();
        $idleTimeout = (float)($this->options['idle_timeout'] ?? 300.0); // 默认 5 分钟空闲超时
        $minIdle = \max(0, (int)($this->options['min_idle'] ?? 0));

        if ($this->pool === []) {
            $conn = $this->createConnection();
            if (!$conn->connect()) {
                return false;
            }
            $this->pool[] = [
                'conn' => $conn,
                'busy' => false,
                'last_used' => $now,
                'lease_fiber_id' => null,
            ];

            return true;
        }

        foreach (\array_keys($this->pool) as $idx) {
            if (!isset($this->pool[$idx])) {
                continue;
            }
            $item = $this->pool[$idx];
            if (!\is_array($item)) {
                unset($this->pool[$idx]);
                $this->pool = \array_values($this->pool);
                continue;
            }
            $pooledConn = self::poolConnFromSlot($item);
            if ($pooledConn === null) {
                unset($this->pool[$idx]);
                $this->pool = \array_values($this->pool);
                continue;
            }
            if ($item['busy'] ?? false) {
                continue;
            }

            // 检查空闲超时：超过阈值的连接关闭（但保留最小空闲数）
            $idleDuration = $now - (float)($item['last_used'] ?? 0.0);
            if ($idleDuration > $idleTimeout && \count($this->pool) > $minIdle) {
                $pooledConn->close();
                unset($this->pool[$idx]);
                $this->pool = \array_values($this->pool);
                $this->log(\sprintf('Closed idle connection (idle: %.2fs)', $idleDuration));
                continue;
            }

            // 可选：对空闲连接逐条 ping（易与业务请求交错误判，默认关闭，见 pool_health_ping_idle）
            if (($this->options['pool_health_ping_idle'] ?? false) && !$pooledConn->ping()) {
                $ok = false;
                $pooledConn->close();
                $conn = $this->createConnection();
                if ($conn->connect()) {
                    $this->registerConnectSuccess();
                } else {
                    $this->registerConnectFailure('health_check');
                }
                $this->pool[$idx] = [
                    'conn' => $conn,
                    'busy' => false,
                    'last_used' => self::monotonicSeconds(),
                    'lease_fiber_id' => null,
                ];
            }
        }
        return $ok;
    }

    public function shutdown(): void
    {
        foreach ($this->pool as $item) {
            $c = \is_array($item) ? self::poolConnFromSlot($item) : null;
            if ($c !== null) {
                $c->close();
            }
        }
        $this->pool = [];
    }

    private function createConnection(): PooledConnection
    {
        $tokenFileName = (string)($this->options['token_file_name'] ?? '');
        $serviceType = (string)($this->options['service_type'] ?? '');
        if ($tokenFileName === '') {
            $normalizedServiceType = \strtolower(\trim($serviceType));
            $tokenFileName = \Weline\Server\Service\SharedStateRuntimeScope::defaultTokenFileNameForRole(
                $normalizedServiceType,
                $this->port
            );
        } elseif ($serviceType === '') {
            $normalizedToken = \strtolower($tokenFileName);
            if (\str_contains($normalizedToken, 'memory')) {
                $serviceType = 'Memory';
            } elseif (\str_contains($normalizedToken, 'session')) {
                $serviceType = 'Session';
            }
        }
        $tokenFilePath = \Weline\Server\Service\SharedStateRuntimeScope::tokenFilePath($tokenFileName);

        return new PooledConnection(
            $this->host,
            $this->port,
            (float)($this->options['connect_timeout'] ?? 1.0),
            (float)($this->options['timeout'] ?? 2.0),
            $tokenFilePath,
            (bool)($this->options['log_connect_fail'] ?? true),
            $serviceType !== '' ? $serviceType : null,
            (bool)($this->options['log_pool_lifecycle'] ?? true),
            (string)($this->options['token_authority_instance'] ?? '') ?: null,
            \max(0.0, (float)($this->options['sync_await_window_sec'] ?? PooledConnection::DEFAULT_SYNC_AWAIT_WINDOW_SEC)),
        );
    }

    private function log(string $message): void
    {
        if (\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') {
            return;
        }
        if (!($this->options['log_pool_lifecycle'] ?? true)) {
            return;
        }
        \Weline\Server\Log\WlsLogger::info_('[ConnectionPool] ' . $message);
    }

    private static function normalizeOptions(array $options): array
    {
        if (!isset($options['min_idle']) && isset($options['pool_min_idle'])) {
            $options['min_idle'] = (int)$options['pool_min_idle'];
        }
        if (!isset($options['max_size']) && isset($options['pool_size'])) {
            $options['max_size'] = (int)$options['pool_size'];
        }
        if (\array_key_exists('token_file_name', $options)) {
            $options['token_file_name'] = self::normalizeTokenFileName((string)$options['token_file_name']);
        }
        if (\array_key_exists('token_authority_instance', $options)) {
            $instance = \strtolower(\trim((string)$options['token_authority_instance']));
            if (\strlen($instance) > 192 || \preg_match('/[\x00-\x1f\x7f]/', $instance) === 1) {
                throw new \InvalidArgumentException(
                    'Shared-state token authority instance is invalid.'
                );
            }
            $options['token_authority_instance'] = $instance;
        }
        return $options;
    }

    private static function normalizeTokenFileName(string $tokenFileName): string
    {
        $tokenFileName = \trim($tokenFileName, " \t\n\r\0\x0B\"'");

        return \basename(\str_replace('\\', '/', $tokenFileName));
    }

    /**
     * Merge explicit timeout options with lower-wins semantics. A missing or
     * non-positive option is "not configured" and must not be replaced by the
     * fallback before comparing: otherwise a first caller that omitted timeout
     * pins the shared pool to the fallback and clamps later explicit budgets
     * (e.g. env runtime_policy memory.timeout=3.0 -> 2.0).
     */
    private static function mergeFloatOptionPreferLower(mixed $current, mixed $incoming, float $fallback): float
    {
        $values = [];
        foreach ([$current, $incoming] as $candidate) {
            if ($candidate === null || !\is_numeric($candidate)) {
                continue;
            }
            $value = (float)$candidate;
            if ($value > 0.0) {
                $values[] = $value;
            }
        }
        if ($values === []) {
            return $fallback;
        }

        return \min($values);
    }

    /**
     * 记录连接获取指标
     */
    private function recordAcquireMetric(float $startTime, string $result, int $retryCount): void
    {
        $durationMs = (self::monotonicSeconds() - $startTime) * 1000;
        $metrics = \Weline\Server\Service\Telemetry\MetricsCollector::getInstance();

        $metrics->recordHistogram(
            'wls_pool_acquire_duration_ms',
            $durationMs,
            ['host' => $this->host, 'port' => (string)$this->port, 'result' => $result]
        );

        if ($retryCount > 0) {
            $metrics->incrementCounter(
                'wls_pool_acquire_retry_total',
                $retryCount,
                ['host' => $this->host, 'port' => (string)$this->port]
            );
        }

        if (($result === 'success' && $durationMs < 10.0)
            || !\Weline\Framework\Runtime\TraceGate::isArmed()
        ) {
            return;
        }

        $pool = $this->getPoolMetrics();
        $meta = [
            'host' => $this->host,
            'port' => $this->port,
            'pool_profile' => \substr((string)($this->options['pool_profile'] ?? ''), 0, 128),
            'timeout_sec' => (float)($this->options['timeout'] ?? 2.0),
            'connect_timeout_sec' => (float)($this->options['connect_timeout'] ?? 1.0),
            'result' => $result,
            // acquire loop retries are not RPC retries or TCP connection attempts.
            'retry_count' => $retryCount,
            'busy' => $pool['busy'],
            'idle' => $pool['idle'],
            'total' => $pool['total'],
            'max_size' => \max(1, (int)($this->options['max_size'] ?? 8)),
            'cooldown_ms' => \round(\max(0.0, $this->nextConnectAttemptAt - self::monotonicSeconds()) * 1000, 3),
            // These two values are pool history, not a diagnosis of this acquire.
            'last_connect_failure_reason' => $this->lastConnectFailureReason,
            'consecutive_connect_failures' => $this->consecutiveConnectFailures,
        ];
        \Weline\Framework\Runtime\TraceGate::recordSpan(
            'wls.pool.acquire', $durationMs, 'rpc', null, $meta
        );
        if ($result !== 'success') {
            // Keep the last failure after the detail cap without inflating its duration.
            \Weline\Framework\Runtime\TraceGate::recordPhase(
                'wls.pool.acquire.last_failure',
                $durationMs,
                $meta + ['measurement' => 'last_failure']
            );
        }
    }

    /**
     * 递增指标计数器
     */
    private function incrementMetric(string $name, array $labels): void
    {
        \Weline\Server\Service\Telemetry\MetricsCollector::getInstance()->incrementCounter(
            $name,
            1,
            \array_merge(['host' => $this->host, 'port' => (string)$this->port], $labels)
        );
    }

    /**
     * 检测连接泄漏并自动回收
     */
    private function isInConnectCooldown(): bool
    {
        return self::monotonicSeconds() < $this->nextConnectAttemptAt;
    }

    private function sleepUntilRetryWindow(float $deadline): void
    {
        $remainingSec = \min(
            \max(0.0, $this->nextConnectAttemptAt - self::monotonicSeconds()),
            \max(0.0, $deadline - self::monotonicSeconds())
        );
        if ($remainingSec <= 0) {
            return;
        }

        SchedulerSystem::usleep((int)\max(1000, \min(250000, $remainingSec * 1000000)));
    }

    private function registerConnectFailure(string $reason): void
    {
        $this->consecutiveConnectFailures++;
        $step = \min(5, $this->consecutiveConnectFailures - 1);
        $delaySec = \min(5.0, 0.25 * (2 ** $step));
        $this->nextConnectAttemptAt = self::monotonicSeconds() + $delaySec;

        if (
            $this->consecutiveConnectFailures === 1
            || $this->lastConnectFailureReason !== $reason
            || $this->consecutiveConnectFailures % 5 === 0
        ) {
            $this->log(\sprintf(
                'Entering connect cooldown: %.2fs after %d failure(s) to %s:%d (%s)',
                $delaySec,
                $this->consecutiveConnectFailures,
                $this->host,
                $this->port,
                $reason
            ));
        }

        $this->lastConnectFailureReason = $reason;
        $this->incrementMetric('wls_pool_connect_backoff_total', ['reason' => $reason]);
    }

    private function registerConnectSuccess(): void
    {
        if ($this->consecutiveConnectFailures > 0) {
            $this->log(\sprintf(
                'Connect cooldown cleared after %d failure(s) to %s:%d',
                $this->consecutiveConnectFailures,
                $this->host,
                $this->port
            ));
        }

        $this->consecutiveConnectFailures = 0;
        $this->nextConnectAttemptAt = 0.0;
        $this->lastConnectFailureReason = '';
    }

    public function detectLeaks(float $leakThresholdSec = 30.0, bool $autoReclaim = true): int
    {
        $now = self::monotonicSeconds();
        $leakCount = 0;
        $toInvalidate = [];

        foreach ($this->pool as $item) {
            if (!\is_array($item) || !($item['busy'] ?? false)) {
                continue;
            }
            $pooledConn = self::poolConnFromSlot($item);
            if ($pooledConn === null) {
                continue;
            }

            $busyDuration = $now - (float)($item['last_used'] ?? 0.0);
            if ($busyDuration > $leakThresholdSec) {
                $leakCount++;

                \Weline\Server\Service\Telemetry\MetricsCollector::getInstance()->incrementCounter(
                    'wls_pool_connection_leak_total',
                    1,
                    ['host' => $this->host, 'port' => (string)$this->port]
                );

                $this->log(\sprintf(
                    'Connection leak detected: busy for %.2fs (threshold: %.2fs)',
                    $busyDuration,
                    $leakThresholdSec
                ));

                // 半开/卡死连接不可再标为空闲入池，避免下一 Fiber 复用污染协议状态
                if ($autoReclaim) {
                    $this->log('Auto-reclaiming leaked connection (invalidate/close)');
                    $toInvalidate[] = $pooledConn;
                }
            }
        }

        foreach ($toInvalidate as $conn) {
            $this->invalidate($conn);
        }

        return $leakCount;
    }

    /**
     * 0 表示非 Fiber 上下文（如同步 CLI）；与 acquire 时记录的值一致才可 release。
     */
    private static function currentFiberLeaseId(): int
    {
        $fiber = \Fiber::getCurrent();

        return $fiber !== null ? \spl_object_id($fiber) : 0;
    }

    /**
     * 获取连接池状态指标
     */
    public function getPoolMetrics(): array
    {
        $idle = 0;
        $busy = 0;

        foreach ($this->pool as $item) {
            if (!\is_array($item) || self::poolConnFromSlot($item) === null) {
                continue;
            }
            if ($item['busy'] ?? false) {
                $busy++;
            } else {
                $idle++;
            }
        }

        $total = $idle + $busy;

        // 更新 Gauge 指标
        $labels = ['host' => $this->host, 'port' => (string)$this->port];
        $metrics = \Weline\Server\Service\Telemetry\MetricsCollector::getInstance();
        $metrics->setGauge('wls_pool_connections_total', (float)$idle, \array_merge($labels, ['state' => 'idle']));
        $metrics->setGauge('wls_pool_connections_total', (float)$busy, \array_merge($labels, ['state' => 'busy']));
        $metrics->setGauge('wls_pool_connections_total', (float)$total, \array_merge($labels, ['state' => 'total']));

        return [
            'idle' => $idle,
            'busy' => $busy,
            'total' => $total,
        ];
    }
}
