<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Connection\Pool;

use PDO;
use Weline\Framework\App\Env;
use Weline\Framework\Database\Exception\ConnectionPoolExhaustedException;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Database\DbManager\ConfigProviderInterface;

/**
 * PDO 连接池管理器
 * 
 * @package Weline\Framework\Database\Connection\Pool
 */
class ConnectionPool
{
    /**
     * 空闲超过此秒数才在取出时做 SELECT 1 验证，减少频繁验证开销。
     * 默认 0 秒 = 每次取用都验活：本机实测一次 SELECT 1 往返约 0.265ms，
     * 而 PG 重启 / 主备切换后「把死连接交给调用方」会让写请求直接 5xx（写路径不重试）。
     * 需要省这点往返的部署可显式调大 `db.pool.idle_validate_seconds`。
     */
    private const DEFAULT_IDLE_VALIDATE_SECONDS = 0.0;

    /** 验活阈值硬上限（秒）：任何配置都不得把死连接窗口拉回 30 秒量级。 */
    private const MAX_IDLE_VALIDATE_SECONDS = 30.0;

    /**
     * 池满时的默认总等待预算；等待期间让出当前 Fiber，禁止创建池外连接。
     *
     * 必须有界：30 秒级的同步等待会把局部过载放大成整站不可用，
     * 且多级取连接叠加后会远超上游网关的时间预算。
     */
    private const DEFAULT_ACQUIRE_TIMEOUT_SECONDS = 2.0;

    /** 预算覆盖键（毫秒）：允许按部署调整，但仍受硬上限约束。 */
    private const ACQUIRE_TIMEOUT_ENV_KEY = 'db.pool.acquire_timeout_ms';

    /** 预算硬上限（秒）：任何配置都不得把单次同步等待重新拉回 30 秒量级。 */
    private const MAX_ACQUIRE_TIMEOUT_SECONDS = 30.0;

    /**
     * 池中队列元素：PDO 或 array{connection: PDO, last_used: float}（新格式带 last_used）
     * @var array<string, array{pool: \SplQueue, in_use: array, max_size: int, current_size: int}> 连接池存储
     */
    private static array $pools = [];

    /** @var array<int, true> PDO object ids known to be unusable. */
    private static array $unhealthyConnections = [];

    /**
     * MySQL 驱动是否支持 `RESET CONNECTION`（MySQL 8.0.3+ 支持，MariaDB 不支持）。
     * null = 尚未探测；false = 已确认不支持，归还时直接走 SET SESSION 回退，
     * 避免每次归还都付一次失败往返与 1064 Warning。
     */
    private static ?bool $supportsResetConnection = null;

    /**
     * 断链纪元：每次标记连接不健康（断链/重置失败）就自增。
     * 空闲连接在归还时记录当时的纪元，取用时若纪元已变化则强制验活。
     */
    private static int $disconnectEpoch = 0;

    /** @var array<int, float> 物理连接创建时刻（spl_object_id => microtime），用于 max lifetime 淘汰。 */
    private static array $connectionCreatedAt = [];

    /** 取连接序号：用于低频触发空闲巡检，避免空闲连接只能在有流量时才被回收。 */
    private static int $acquireSequence = 0;

    private const IDLE_SWEEP_EVERY_N_ACQUIRES = 128;

    /** 上一次周期性回收（滞留 owner + 过期空闲连接）的时间，保证低频流量进程也能回收。 */
    private static float $lastMaintenanceAt = 0.0;

    private const MAINTENANCE_INTERVAL_SECONDS = 60.0;

    /** 进程级累计计数（只读出口 getMetrics）。 */
    private static int $counterAcquireTotal = 0;
    private static int $counterCreatedTotal = 0;
    private static int $counterExhaustedTotal = 0;

    /**
     * 本次归还已做过事务回滚 + 会话净化的连接。
     * requestEndCleanup 与 releaseConnectionByPoolKey 会先后经过同一连接，
     * 用该标记避免对同一次归还重复执行 DISCARD ALL 而多付一次往返。
     *
     * @var array<int, true> PDO object ids
     */
    private static array $returnPrepared = [];

    /**
     * Active ownership tokens, held weakly so an abandoned lease can release
     * itself from its destructor instead of being retained by the pool.
     *
     * @var array<string, array<int, \WeakReference<ConnectionLease>>>
     */
    private static array $activeLeases = [];

    /**
     * One physical PDO per pool and request/Fiber owner. Connector clones only
     * add logical lease tokens; a PDO returns to the idle queue after the last
     * token is released.
     *
     * @var array<string, array<string, array{
     *     connection: PDO,
     *     connection_id: int,
     *     ref_count: int,
     *     lease_tokens: array<int, true>,
     *     acquired_at: float,
     *     owner_type: string
     * }>>
     */
    private static array $ownerConnections = [];

    /**
     * Raw compatibility checkouts are owner-scoped as well. This prevents one
     * request cleanup from returning another suspended Fiber's connection.
     *
     * @var array<string, array<int, string>> pool key => PDO id => owner key
     */
    private static array $rawOwners = [];

    /** @var \WeakMap<\Fiber, string>|null */
    private static ?\WeakMap $fiberOwners = null;

    /**
     * Owner 所属的请求 Fiber（弱引用）。Fiber 被回收后，它的 PDO 租赁没人能归还，
     * 只能由池自己回收；这里只作为「Fiber 已死」的证据。
     *
     * @var array<string, array<string, \WeakReference<\Fiber>>>
     */
    private static array $ownerFibers = [];

    private static int $ownerSequence = 0;
    private static int $leaseSequence = 0;

    /**
     * 获取连接池键名。
     *
     * 除物理定位信息外，必须包含会话初始化配置（PDO options / pre_sql / charset）：
     * 模块分库常用同一实例同一库、仅切换 search_path 或编码，这类配置若共用一条
     * 物理连接，第二个使用方会继承第一个的会话状态（串库、编码错乱）。
     */
    private static function getPoolKey(ConfigProviderInterface $configProvider): string
    {
        return md5(serialize([
            'type' => $configProvider->getDbType(),
            'host' => $configProvider->getHostName(),
            'port' => $configProvider->getHostPort(),
            'database' => $configProvider->getDatabase(),
            'path' => method_exists($configProvider, 'getData') ? (string)$configProvider->getData('path') : '',
            'username' => $configProvider->getUsername(),
            'options' => self::poolOptionsDigest($configProvider),
            'pre_sql' => method_exists($configProvider, 'getPreSql') ? (string)$configProvider->getPreSql() : '',
            'charset' => method_exists($configProvider, 'getCharset') ? (string)$configProvider->getCharset() : '',
        ]));
    }

    private static function poolOptionsDigest(ConfigProviderInterface $configProvider): string
    {
        if (!method_exists($configProvider, 'getOptions')) {
            return '';
        }

        try {
            $options = $configProvider->getOptions();
        } catch (\Throwable) {
            return '';
        }

        if (!\is_array($options)) {
            return '';
        }

        \ksort($options);

        return \md5(\serialize($options));
    }

    public static function isDisconnectException(\Throwable $exception): bool
    {
        $code = (string) $exception->getCode();
        if ($code === '2006' || $code === '2013') {
            return true;
        }
        $message = \strtolower((string) $exception->getMessage());

        $matched = \str_contains($message, 'no connection to the server')
            || \str_contains($message, 'server closed the connection')
            || \str_contains($message, 'terminating connection')
            || \str_contains($message, 'ssl connection has been closed')
            || \str_contains($message, 'connection not open')
            || \str_contains($message, 'lost connection')
            || \str_contains($message, 'server has gone away')
            || \str_contains($message, 'could not connect to server')
            || \str_contains($message, 'connection refused')
            || \str_contains($message, 'broken pipe')
            || \str_contains($message, 'connection reset by peer');
        if ($matched) {
            return true;
        }

        $previous = $exception->getPrevious();

        return $previous instanceof \Throwable ? self::isDisconnectException($previous) : false;
    }

    /**
     * 物理连接的 PG application_name（`weline:w<workerId|m<pid>>:<poolShort>`）。
     * 写进 DSN（Pgsql Connector 拼装处），属于连接启动包参数，
     * 归还时的 DISCARD ALL 不会重置它，因此无需在归还路径重复 SET。
     */
    public static function applicationNameFor(ConfigProviderInterface $configProvider): string
    {
        $workerId = (string) (\getenv('WLS_WORKER_ID') ?: '');
        $workerId = \preg_replace('/[^A-Za-z0-9_]/', '', $workerId);
        if ($workerId === '') {
            // master / cron / CLI 没有 WLS_WORKER_ID：用 pid 兜底，避免所有进程都叫 weline:w0。
            $workerId = 'm' . (\getmypid() ?: 0);
        }
        $poolShort = \substr(\md5((string) $configProvider->getDatabase()), 0, 6);

        return 'weline:w' . $workerId . ':' . $poolShort;
    }

    public static function markConnectionUnhealthy(PDO $connection): void
    {
        self::$unhealthyConnections[\spl_object_id($connection)] = true;
        // 断链纪元：出现断链后，早于该纪元归还的空闲连接一律强制验活，
        // 这样 PG 重启/主备切换后的死连接不会因为"刚归还 <1s"而被直接交付。
        self::$disconnectEpoch++;
    }

    /**
     * 进程级累计计数：acquire_total / created_total / exhausted_total。
     *
     * reused_total = acquire_total - created_total，可直接回答
     * 「到底有没有每个请求都新建连接」，无需依赖外部采样。
     *
     * @return array{acquire_total: int, created_total: int, reused_total: int, exhausted_total: int}
     */
    public static function getMetrics(): array
    {
        $acquired = self::$counterAcquireTotal;
        $created = self::$counterCreatedTotal;

        return [
            'acquire_total' => $acquired,
            'created_total' => $created,
            'reused_total' => \max(0, $acquired - $created),
            'exhausted_total' => self::$counterExhaustedTotal,
        ];
    }

    public static function resetMetrics(): void
    {
        self::$counterAcquireTotal = 0;
        self::$counterCreatedTotal = 0;
        self::$counterExhaustedTotal = 0;
    }

    public static function isConnectionMarkedUnhealthy(PDO $connection): bool
    {
        return isset(self::$unhealthyConnections[\spl_object_id($connection)]);
    }

    /**
     * Worker 启动期预热主库连接：把「首个请求冷建连」的成本前移到启动阶段。
     *
     * 连接建立后立即归还到空闲队列（不留租约），请求阶段可直接复用。
     * 失败必须静默：DB 未就绪时不能因此让 Worker 起不来。
     */
    public static function prewarmDefaultPool(): bool
    {
        try {
            $connector = \Weline\Framework\Database\ConnectionFactory::getInstance()->getConnector();
            $configProvider = $connector->getConfigProvider();
            $connector->close();
            // bootstrap 阶段的连接由 process owner 持有；不结算就会一直被钉在 in_use，
            // 请求 Fiber 无法复用（每个 Worker 每个池白占一条 PG backend）。
            // 只结算本次预热对应的池键：多库场景下不得误结算其它库的 owner 连接。
            self::releaseOwnerConnectionsForPool($configProvider);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 对所有池回收「Fiber 已结束但 owner 条目仍在」的滞留连接。
     * 供长驻进程（Worker 事件循环 / Master 主循环）周期性调用。
     *
     * @return int 回收的 owner 数
     */
    public static function reapAbandonedOwnersForAllPools(): int
    {
        $reaped = 0;
        foreach (\array_keys(self::$pools) as $poolKey) {
            $reaped += self::reapAbandonedOwners($poolKey);
        }

        return $reaped;
    }

    /**
     * 结算所有「process owner」持有的连接（WLS 启动收尾专用）。
     *
     * Worker 的 bootstrap / 延迟预热在主上下文里取连接时，owner 是 `process:<pid>`；
     * 这些连接在以 Fiber 为 owner 的请求阶段无法复用，会变成每 worker 每池一条的常驻空转连接。
     * 在主事件循环开始、且没有请求在飞时调用，把它们归还到空闲队列。
     *
     * 注意：只处理 owner_type=process，不触碰正在执行的请求 Fiber。
     *
     * @return int 结算的连接数
     */
    public static function releaseProcessOwnerConnections(): int
    {
        $released = 0;
        // 护栏：有活跃事务时不得结算，否则会把正在写入的事务回滚掉。
        if (TransactionContext::activeTransactionConnectionCount() > 0) {
            return 0;
        }
        foreach (\array_keys(self::$pools) as $poolKey) {
            foreach (\array_keys(self::$ownerConnections[$poolKey] ?? []) as $ownerKey) {
                if (self::ownerType((string) $ownerKey) !== 'process') {
                    continue;
                }
                $owner = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
                if (!\is_array($owner) || !(($owner['connection'] ?? null) instanceof PDO)) {
                    continue;
                }
                $reusable = self::prepareConnectionForReturn($owner['connection']);
                self::settleOwnerConnection($poolKey, (string) $ownerKey, !$reusable);
                $released++;
            }
        }

        return $released;
    }

    /**
     * 只结算指定库配置在当前 owner 下的连接（prewarm 收尾专用）。
     * 与 requestEndCleanup() 的区别：不会遍历其它池键，避免误结算分库连接。
     */
    public static function releaseOwnerConnectionsForPool(ConfigProviderInterface $configProvider): void
    {
        $poolKey = self::getPoolKey($configProvider);
        $ownerKey = self::resolveCurrentOwnerKey();
        $owner = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
        if (!\is_array($owner) || !(($owner['connection'] ?? null) instanceof PDO)) {
            return;
        }

        $reusable = self::prepareConnectionForReturn($owner['connection']);
        self::settleOwnerConnection($poolKey, $ownerKey, !$reusable);
    }

    /**
     * 解析一次连接获取的等待预算（秒）。
     *
     * 显式入参优先；否则读 `db.pool.acquire_timeout_ms`（毫秒）。
     * 无论来源如何都夹紧到 [0, MAX_ACQUIRE_TIMEOUT_SECONDS]：
     * 预算必须有界，否则单次同步等待会超过上游网关预算，
     * 把局部过载放大成整站不可用。
     */
    public static function resolveAcquireTimeoutSeconds(?float $explicitSeconds = null): float
    {
        if ($explicitSeconds !== null) {
            return \min(\max(0.0, $explicitSeconds), self::MAX_ACQUIRE_TIMEOUT_SECONDS);
        }

        $configuredMs = null;
        try {
            $configuredMs = Env::get(self::ACQUIRE_TIMEOUT_ENV_KEY, null);
        } catch (\Throwable) {
            // 环境未就绪（如极早期引导或单测）时退回默认预算，不能因此阻断取连接。
            $configuredMs = null;
        }

        if (!\is_numeric($configuredMs)) {
            return self::DEFAULT_ACQUIRE_TIMEOUT_SECONDS;
        }

        return \min(\max(0.0, (float)$configuredMs / 1000), self::MAX_ACQUIRE_TIMEOUT_SECONDS);
    }

    /**
     * 取连接时是否验活（`db.pool.validate_on_acquire`，默认开）。
     *
     * PG 重启 / 主备切换后，空闲队列里的连接已在服务端终止；若不做验活，
     * 调用方会拿到死连接并在首个查询（含写语句）上失败，写路径不重试即 5xx。
     */
    public static function resolveValidateOnAcquire(): bool
    {
        try {
            $configured = Env::get('db.pool.validate_on_acquire', null);
        } catch (\Throwable) {
            return true;
        }

        if ($configured === null) {
            return true;
        }

        $parsed = \filter_var($configured, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? true;
    }

    /**
     * 空闲多久后淘汰（`db.pool.idle_ttl_seconds`，默认 300 秒；0 = 不淘汰）。
     * 没有它，池会按历史峰值把 PG backend 永久占住（实测每 worker 3–4 条、42 条里 36 条 idle）。
     */
    public static function resolveIdleTtlSeconds(): float
    {
        return self::resolveNonNegativeSeconds('db.pool.idle_ttl_seconds', 300.0);
    }

    /**
     * 新建物理连接的会话 wait_timeout（`db.pool.session_wait_timeout_seconds`，默认 600 秒；0 = 沿用服务端全局值）。
     * 全局 wait_timeout 常为 8 小时，长驻守护进程或泄漏租约一旦持有连接不放，空闲连接会在服务端挂数小时。
     * 连接池自身 idle_ttl（默认 300s）会先于会话超时回收空闲连接，二者不会互相争抢。
     */
    public static function resolveSessionWaitTimeoutSeconds(): float
    {
        return self::resolveNonNegativeSeconds('db.pool.session_wait_timeout_seconds', 600.0);
    }

    private static function configureNewConnectionSession(PDO $connection): void
    {
        $sessionTimeout = (int) \round(self::resolveSessionWaitTimeoutSeconds());
        if ($sessionTimeout < 60) {
            return;
        }
        try {
            if (\strtolower((string) $connection->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql') {
                @$connection->exec('SET SESSION wait_timeout = ' . $sessionTimeout);
            }
        } catch (\Throwable) {
            // 会话超时设置失败不阻断连接建立，服务端全局 wait_timeout 仍是兜底。
        }
    }

    /**
     * 物理连接最长存活时间（`db.pool.max_lifetime_seconds`，默认 1800 秒；0 = 不淘汰）。
     * 用于滚动回收，避免连接跨越多轮 DB 端配置变更/证书轮换仍被复用。
     */
    public static function resolveMaxLifetimeSeconds(): float
    {
        return self::resolveNonNegativeSeconds('db.pool.max_lifetime_seconds', 1800.0);
    }

    /**
     * 空闲超 TTL 或超过最大存活时间的连接必须淘汰，否则池会按历史峰值永久占用 PG backend。
     */
    private static function isConnectionExpired(
        PDO $connection,
        float $lastUsed,
        float $idleTtlSeconds,
        float $maxLifetimeSeconds,
        float $now
    ): bool {
        if ($idleTtlSeconds > 0 && $lastUsed > 0 && ($now - $lastUsed) > $idleTtlSeconds) {
            return true;
        }

        if ($maxLifetimeSeconds > 0) {
            $createdAt = self::$connectionCreatedAt[\spl_object_id($connection)] ?? 0.0;
            if ($createdAt > 0 && ($now - $createdAt) > $maxLifetimeSeconds) {
                return true;
            }
        }

        return false;
    }

    /**
     * 低频巡检：把各池中已过期的空闲连接清掉（不触碰 in_use 中的连接）。
     * 由取连接序号触发，保证「有流量就会回收」；worker 也可在事件循环里显式调用。
     */
    public static function sweepExpiredIdleConnections(
        ?float $idleTtlSeconds = null,
        ?float $maxLifetimeSeconds = null,
        ?float $now = null
    ): int {
        $idleTtlSeconds ??= self::resolveIdleTtlSeconds();
        $maxLifetimeSeconds ??= self::resolveMaxLifetimeSeconds();
        $now ??= \microtime(true);
        $removed = 0;

        foreach (\array_keys(self::$pools) as $poolKey) {
            $pool = &self::$pools[$poolKey];
            if ($pool['pool']->isEmpty()) {
                unset($pool);
                continue;
            }

            $queue = new \SplQueue();
            while (!$pool['pool']->isEmpty()) {
                $item = $pool['pool']->dequeue();
                $connection = \is_array($item) ? ($item['connection'] ?? null) : $item;
                $lastUsed = \is_array($item) ? (float)($item['last_used'] ?? 0) : 0.0;
                if ($connection instanceof PDO
                    && self::isConnectionExpired($connection, $lastUsed, $idleTtlSeconds, $maxLifetimeSeconds, $now)) {
                    unset(self::$connectionCreatedAt[\spl_object_id($connection)]);
                    $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                    $removed++;
                    continue;
                }
                $queue->enqueue($item);
            }
            $pool['pool'] = $queue;
            unset($pool);
        }

        return $removed;
    }

    private static function resolveNonNegativeSeconds(string $envKey, float $default): float
    {
        try {
            $configured = Env::get($envKey, null);
        } catch (\Throwable) {
            return $default;
        }

        if (!\is_numeric($configured)) {
            return $default;
        }

        return \min(\max(0.0, (float)$configured), 86400.0);
    }

    /**
     * 空闲多久后必须在取出时验活（`db.pool.idle_validate_seconds`，默认 0 = 每次验活）。
     */
    public static function resolveIdleValidateSeconds(): float
    {
        try {
            $configured = Env::get('db.pool.idle_validate_seconds', null);
        } catch (\Throwable) {
            return self::DEFAULT_IDLE_VALIDATE_SECONDS;
        }

        if (!\is_numeric($configured)) {
            return self::DEFAULT_IDLE_VALIDATE_SECONDS;
        }

        return \min(\max(0.0, (float)$configured), self::MAX_IDLE_VALIDATE_SECONDS);
    }

    /**
     * Acquire one RAII ownership token. New framework code should prefer this
     * API; getConnection()/releaseConnection() remain as the raw compatibility
     * bridge for existing integrations.
     */
    public static function acquire(
        ConfigProviderInterface $configProvider,
        callable $createConnection,
        ?float $acquireTimeoutSeconds = null
    ): ConnectionLease
    {
        $poolKey = self::getPoolKey($configProvider);
        $ownerKey = self::resolveCurrentOwnerKey();

        $existing = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
        if (\is_array($existing)) {
            $connection = $existing['connection'] ?? null;
            $connectionId = $connection instanceof PDO ? \spl_object_id($connection) : 0;
            $isCheckedOut = $connection instanceof PDO
                && isset(self::$pools[$poolKey]['in_use'][$connectionId]);
            if (
                $isCheckedOut
                && !self::isConnectionMarkedUnhealthy($connection)
            ) {
                return self::registerLogicalLease($connection, $poolKey, $ownerKey);
            }

            // Never resurrect a stale/broken owner checkout. Invalidate all of
            // its logical tokens before obtaining a fresh bounded slot.
            self::settleOwnerConnection($poolKey, $ownerKey, true);
        }

        $connection = self::getConnection(
            $configProvider,
            $createConnection,
            $acquireTimeoutSeconds
        );
        $connectionId = \spl_object_id($connection);
        unset(self::$rawOwners[$poolKey][$connectionId]);
        if (empty(self::$rawOwners[$poolKey])) {
            unset(self::$rawOwners[$poolKey]);
        }

        self::$ownerConnections[$poolKey][$ownerKey] = [
            'connection' => $connection,
            'connection_id' => $connectionId,
            'ref_count' => 0,
            'lease_tokens' => [],
            'acquired_at' => \microtime(true),
            'owner_type' => self::ownerType($ownerKey),
        ];
        $ownerFiber = \Fiber::getCurrent();
        if ($ownerFiber instanceof \Fiber) {
            self::$ownerFibers[$poolKey][$ownerKey] = \WeakReference::create($ownerFiber);
        }

        return self::registerLogicalLease($connection, $poolKey, $ownerKey);
    }

    public static function discardConnection(PDO $connection, ConfigProviderInterface $configProvider): void
    {
        $poolKey = self::getPoolKey($configProvider);
        $connectionId = \spl_object_id($connection);
        $ownerKey = self::findLogicalOwnerByConnection($poolKey, $connectionId);
        if ($ownerKey !== null) {
            self::assertCurrentRawOwner($ownerKey);
            self::settleOwnerConnection($poolKey, $ownerKey, true);
            return;
        }

        self::assertAndForgetRawOwner($poolKey, $connectionId);
        self::discardConnectionByPoolKey($connection, $poolKey);
    }

    /** @internal Called by ConnectionLease after its local state transition. */
    public static function discardLease(ConnectionLease $lease): void
    {
        if (!self::isRegisteredLease($lease)) {
            return;
        }

        // A broken PDO invalidates every logical checkout owned by this
        // request/Fiber. Sibling Connector clones must reacquire as well.
        self::settleOwnerConnection($lease->getPoolKey(), $lease->getOwnerKey(), true);
    }

    private static function discardConnectionByPoolKey(PDO $connection, string $poolKey): void
    {
        $connectionId = \spl_object_id($connection);
        unset(self::$unhealthyConnections[$connectionId]);
        unset(self::$returnPrepared[$connectionId]);
        unset(self::$connectionCreatedAt[$connectionId]);
        unset(self::$rawOwners[$poolKey][$connectionId]);
        if (empty(self::$rawOwners[$poolKey])) {
            unset(self::$rawOwners[$poolKey]);
        }

        if (!isset(self::$pools[$poolKey])) {
            return;
        }

        $pool = &self::$pools[$poolKey];
        $removed = false;
        if (isset($pool['in_use'][$connectionId])) {
            unset($pool['in_use'][$connectionId]);
            $removed = true;
        }

        if (!$pool['pool']->isEmpty()) {
            $queue = new \SplQueue();
            while (!$pool['pool']->isEmpty()) {
                $item = $pool['pool']->dequeue();
                $itemConnection = \is_array($item) ? ($item['connection'] ?? null) : $item;
                if ($itemConnection instanceof PDO && \spl_object_id($itemConnection) === $connectionId) {
                    $removed = true;
                    continue;
                }
                $queue->enqueue($item);
            }
            $pool['pool'] = $queue;
        }

        if ($removed) {
            $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
        }
    }

    /**
     * 从连接池获取 PDO 连接
     * 
     * @param ConfigProviderInterface $configProvider
     * @param callable $createConnection 创建连接的闭包函数
     * @return PDO
     */
    public static function getConnection(
        ConfigProviderInterface $configProvider,
        callable $createConnection,
        ?float $acquireTimeoutSeconds = null
    ): PDO
    {
        $acquireTimeoutSeconds = self::resolveAcquireTimeoutSeconds($acquireTimeoutSeconds);
        $poolKey = self::getPoolKey($configProvider);
        $poolSize = $configProvider->getPoolSize();
        $validateOnAcquire = self::resolveValidateOnAcquire();
        $idleValidateSeconds = self::resolveIdleValidateSeconds();
        $idleTtlSeconds = self::resolveIdleTtlSeconds();
        $maxLifetimeSeconds = self::resolveMaxLifetimeSeconds();
        $now = \microtime(true);

        self::$acquireSequence++;
        if (self::$acquireSequence % self::IDLE_SWEEP_EVERY_N_ACQUIRES === 0
            || ($now - self::$lastMaintenanceAt) >= self::MAINTENANCE_INTERVAL_SECONDS) {
            self::$lastMaintenanceAt = $now;
            // 先回收「Fiber 已结束但 owner 条目还在」的滞留连接：长驻进程（worker / master 主循环）
            // 里这类滞留会让 in_use 永久顶住池位，且只有池满那次取连接才会被清理。
            foreach (\array_keys(self::$pools) as $maintenancePoolKey) {
                self::reapAbandonedOwners($maintenancePoolKey);
            }
            self::sweepExpiredIdleConnections($idleTtlSeconds, $maxLifetimeSeconds, $now);
        }

        // 初始化连接池
        if (!isset(self::$pools[$poolKey])) {
            self::$pools[$poolKey] = [
                'pool' => new \SplQueue(),
                'in_use' => [],
                'max_size' => $poolSize,
                'current_size' => 0,
            ];
        }

        $pool = &self::$pools[$poolKey];

        // 后台预热/水合（homepage keep-warm、deferred bootstrap、L1 hydrate）不得吃光连接池：
        // 后台最多占用池的 75%，其余留给前台请求；余量不足时后台立即失败、由上层延后重试。
        // 现场依据：max_size=24 的池被后台水合占满，前台请求 2000ms 后
        // ConnectionPoolExhaustedException，WLS 表现为「全部 Worker 不可用」。
        if (SchedulerSystem::isCurrentFiberBackground()) {
            $backgroundCap = \max(1, (int) \floor((int) $pool['max_size'] * 0.75));
            $inUse = \count($pool['in_use']);
            if ($inUse >= $backgroundCap) {
                throw new ConnectionPoolExhaustedException(
                    'Database connection pool reserved for foreground '
                    . '(background owner, in_use=' . $inUse
                    . ', background_cap=' . $backgroundCap
                    . ', max_size=' . (int) $pool['max_size'] . ').',
                    [
                        'reason' => 'background_reserved',
                        'max_size' => (int) $pool['max_size'],
                        'in_use' => $inUse,
                        'background_cap' => $backgroundCap,
                    ]
                );
            }
        }

        // 如果池中有可用连接，取出并视情况验证
        if (!$pool['pool']->isEmpty()) {
            $item = $pool['pool']->dequeue();
            $connection = is_array($item) ? $item['connection'] : $item;
            $lastUsed = is_array($item) ? (float)($item['last_used'] ?? 0) : 0.0;
            $releasedEpoch = is_array($item) ? (int)($item['epoch'] ?? 0) : 0;
            $connectionValid = false;
            // 仅当空闲超过阈值时做 SELECT 1 验证，减少高频验证；
            // 发生过断链（纪元变化）时，早于该纪元的连接必须无条件验活。
            if (!$connection instanceof PDO) {
                $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
            } elseif (self::isConnectionExpired($connection, $lastUsed, $idleTtlSeconds, $maxLifetimeSeconds, $now)) {
                // 空闲超 TTL 或超最大存活时间：直接丢弃，由后面的分支按需重建。
                unset(self::$connectionCreatedAt[\spl_object_id($connection)]);
                $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
            } elseif (self::isConnectionMarkedUnhealthy($connection)) {
                $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                unset(self::$unhealthyConnections[\spl_object_id($connection)]);
            } elseif (!$validateOnAcquire
                || ($releasedEpoch >= self::$disconnectEpoch
                    && (microtime(true) - $lastUsed) <= $idleValidateSeconds)) {
                $connectionValid = true;
            } else {
                try {
                    $connection->query('SELECT 1');
                    $connectionValid = true;
                } catch (\Throwable $e) {
                    $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                    unset(self::$unhealthyConnections[\spl_object_id($connection)]);
                }
            }
            if ($connectionValid && $connection instanceof PDO) {
                $connectionId = spl_object_id($connection);
                $pool['in_use'][$connectionId] = $connection;
                self::trackRawCheckout($poolKey, $connectionId);
                return $connection;
            }
        }

        // 如果池未满，创建新连接
        if ($pool['current_size'] < $pool['max_size']) {
            $connection = $createConnection();
            if (!$connection instanceof PDO) {
                throw new \UnexpectedValueException('Connection factory must return PDO.');
            }
            self::configureNewConnectionSession($connection);
            $connectionId = spl_object_id($connection);
            $pool['in_use'][$connectionId] = $connection;
            $pool['current_size']++;
            self::$counterCreatedTotal++;
            self::$connectionCreatedAt[$connectionId] = $now;
            self::trackRawCheckout($poolKey, $connectionId);
            return $connection;
        }

        // 池已满：在单一 deadline 内等待归还。达到上限后必须显式失败，
        // 不能创建不受池统计和释放协议管理的临时连接。
        // 等待前先回收「Fiber 已结束且无活租约」的滞留连接：WLS 长驻 Worker 里
        // 这类滞留会让 in_use/lease 永久顶满 pool，后续请求只能超时失败。
        if (self::reapAbandonedOwners($poolKey) > 0 && !$pool['pool']->isEmpty()) {
            $item = $pool['pool']->dequeue();
            $connection = is_array($item) ? $item['connection'] : $item;
            if ($connection instanceof PDO) {
                $connectionId = \spl_object_id($connection);
                $pool['in_use'][$connectionId] = $connection;
                self::trackRawCheckout($poolKey, $connectionId);
                return $connection;
            }
            $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
        }
        // No pool-full wait (2026-11-04, user decision: no request-path waits).
        //
        // This used to sleep in an exponential-backoff loop (1ms → 100ms slices)
        // for up to $acquireTimeoutSeconds — default 2s, capped at 30s — hoping a
        // lease would come back. Under crawl load the pool is full *because* every
        // Worker is already parked: waiting cannot create capacity, it only parks
        // more Fibres and pushes latency past every Nginx/client timeout. Measured
        // on changanhanfu: all four Workers at active_requests=4 with 15s client
        // timeouts, while `storefront.cache.builder` ran 62s inside one request.
        //
        // The loop body below is unchanged and still runs exactly once: the deadline
        // is pinned to "now", so the first `$remainingUs <= 0` check breaks before
        // any usleep() and any re-entry skips straight out. One idle dequeue, one
        // stale-entry refill, one create-when-under-max attempt — then a genuine
        // miss fails fast with the diagnostic ConnectionPoolExhaustedException
        // instead of parking the request and starving the Worker.
        $deadline = \microtime(true) - 1.0;
        do {
            $remainingUs = (int) \floor(($deadline - \microtime(true)) * 1_000_000);
            if ($remainingUs <= 0) {
                break;
            }
            if (!$pool['pool']->isEmpty()) {
                $item = $pool['pool']->dequeue();
                $connection = is_array($item) ? $item['connection'] : $item;
                $lastUsed = is_array($item) ? (float)($item['last_used'] ?? 0) : 0.0;
                $releasedEpoch = is_array($item) ? (int)($item['epoch'] ?? 0) : 0;
                if (!$connection instanceof PDO) {
                    $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                    $connectionValid = false;
                } elseif (self::isConnectionExpired($connection, $lastUsed, $idleTtlSeconds, $maxLifetimeSeconds, $now)) {
                    unset(self::$connectionCreatedAt[\spl_object_id($connection)]);
                    $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                    $connectionValid = false;
                } elseif (self::isConnectionMarkedUnhealthy($connection)) {
                    $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                    unset(self::$unhealthyConnections[\spl_object_id($connection)]);
                    $connectionValid = false;
                } elseif (!$validateOnAcquire
                    || ($releasedEpoch >= self::$disconnectEpoch
                        && (microtime(true) - $lastUsed) <= $idleValidateSeconds)) {
                    $connectionValid = true;
                } else {
                    try {
                        $connection->query('SELECT 1');
                        $connectionValid = true;
                    } catch (\Throwable $e) {
                        $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                        unset(self::$unhealthyConnections[\spl_object_id($connection)]);
                        $connectionValid = false;
                    }
                }
                if ($connectionValid && $connection instanceof PDO) {
                    $connectionId = spl_object_id($connection);
                    $pool['in_use'][$connectionId] = $connection;
                    self::trackRawCheckout($poolKey, $connectionId);
                    return $connection;
                }
            }

            // A stale/invalid idle entry may have reduced current_size after
            // the pool was observed full. Refill the bounded slot immediately
            // while retaining the original acquisition deadline.
            if ($pool['current_size'] < $pool['max_size'] && \microtime(true) < $deadline) {
                $connection = $createConnection();
                if (!$connection instanceof PDO) {
                    throw new \UnexpectedValueException('Connection factory must return PDO.');
                }
                self::configureNewConnectionSession($connection);
                if (\microtime(true) >= $deadline) {
                    $connection = null;
                    break;
                }
                $connectionId = \spl_object_id($connection);
                $pool['in_use'][$connectionId] = $connection;
                $pool['current_size']++;
                self::$counterCreatedTotal++;
                self::$connectionCreatedAt[$connectionId] = \microtime(true);
                self::trackRawCheckout($poolKey, $connectionId);
                return $connection;
            }
        } while (\microtime(true) < $deadline);

        $diagnostics = self::poolDiagnostics($poolKey, $pool);
        // 日志层只落 message + trace、不带走异常 context，故把「谁持了多久」
        // 压缩进 message：下一次复现即可直接归因，无需再挂采样器。
        $heldOwners = $diagnostics['owners'];
        \usort($heldOwners, static fn (array $a, array $b): int => (float)$b['held_ms'] <=> (float)$a['held_ms']);
        $ownerTrace = [];
        foreach (\array_slice($heldOwners, 0, 5) as $heldOwner) {
            $ownerTrace[] = (string)$heldOwner['owner_type']
                . '/' . (int)$heldOwner['leases'] . 'L'
                . '/' . (int)\round((float)$heldOwner['held_ms']) . 'ms';
        }
        $elapsedMilliseconds = \round(\max(0.0, $acquireTimeoutSeconds) * 1000, 2);
        self::$counterExhaustedTotal++;
        throw new ConnectionPoolExhaustedException(
            'Database connection pool exhausted after '
            . $elapsedMilliseconds
            . 'ms (max_size=' . (int)$pool['max_size']
            . ', current_size=' . (int)$pool['current_size']
            . ', in_use=' . \count($pool['in_use'])
            . ', owners=' . (int)$diagnostics['owner_count']
            . ', leases=' . (int)$diagnostics['lease_count']
            . ', held=[' . \implode(' ', $ownerTrace) . ']).',
            [
                'reason' => 'pool_deadline_exhausted',
                'pool_id' => \substr($poolKey, 0, 12),
                'timeout_ms' => $elapsedMilliseconds,
                'max_size' => (int)$pool['max_size'],
                'current_size' => (int)$pool['current_size'],
                'available' => $pool['pool']->count(),
                'in_use' => \count($pool['in_use']),
                'owner_count' => $diagnostics['owner_count'],
                'lease_count' => $diagnostics['lease_count'],
                'raw_owner_count' => $diagnostics['raw_owner_count'],
                'owners' => $diagnostics['owners'],
            ]
        );
    }

    /**
     * 归还连接到池中
     * 
     * @param PDO $connection
     * @param ConfigProviderInterface $configProvider
     */
    public static function releaseConnection(PDO $connection, ConfigProviderInterface $configProvider): void
    {
        $poolKey = self::getPoolKey($configProvider);
        $connectionId = \spl_object_id($connection);
        $ownerKey = self::findLogicalOwnerByConnection($poolKey, $connectionId);
        if ($ownerKey !== null) {
            self::assertCurrentRawOwner($ownerKey);
            self::settleOwnerConnection($poolKey, $ownerKey, false);
            return;
        }

        self::assertAndForgetRawOwner($poolKey, $connectionId);
        self::releaseConnectionByPoolKey($connection, $poolKey);
    }

    /** @internal Called by ConnectionLease after its local state transition. */
    public static function releaseLease(ConnectionLease $lease): void
    {
        if (!self::isRegisteredLease($lease)) {
            return;
        }

        $poolKey = $lease->getPoolKey();
        $ownerKey = $lease->getOwnerKey();
        $leaseToken = $lease->getLeaseToken();
        unset(self::$activeLeases[$poolKey][$leaseToken]);
        if (empty(self::$activeLeases[$poolKey])) {
            unset(self::$activeLeases[$poolKey]);
        }

        if (!isset(self::$ownerConnections[$poolKey][$ownerKey])) {
            return;
        }

        $owner = &self::$ownerConnections[$poolKey][$ownerKey];
        unset($owner['lease_tokens'][$leaseToken]);
        $owner['ref_count'] = \count($owner['lease_tokens']);
        if ($owner['ref_count'] > 0) {
            unset($owner);
            return;
        }

        $connection = $owner['connection'];
        unset($owner);
        unset(self::$ownerConnections[$poolKey][$ownerKey]);
        if (empty(self::$ownerConnections[$poolKey])) {
            unset(self::$ownerConnections[$poolKey]);
        }
        self::releaseConnectionByPoolKey($connection, $poolKey);
    }

    private static function releaseConnectionByPoolKey(PDO $connection, string $poolKey): void
    {
        if (!isset(self::$pools[$poolKey])) {
            return;
        }

        $pool = &self::$pools[$poolKey];
        $connectionId = spl_object_id($connection);
        unset(self::$rawOwners[$poolKey][$connectionId]);
        if (empty(self::$rawOwners[$poolKey])) {
            unset(self::$rawOwners[$poolKey]);
        }

        // 如果连接在使用列表中，归还到池中（带 last_used 供取出时按需验证）
        if (isset($pool['in_use'][$connectionId])) {
            unset($pool['in_use'][$connectionId]);
            if (isset(self::$unhealthyConnections[$connectionId])) {
                unset(self::$unhealthyConnections[$connectionId]);
                unset(self::$returnPrepared[$connectionId]);
                unset(self::$connectionCreatedAt[$connectionId]);
                $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                return;
            }
            // release/析构路径不经过 requestEndCleanup：入队前必须自行结算事务与会话态，
            // 否则 idle in transaction、GUC、advisory lock 会被下一个请求原样继承。
            if (!isset(self::$returnPrepared[$connectionId])
                && !self::prepareConnectionForReturn($connection)) {
                unset(self::$returnPrepared[$connectionId]);
                $pool['current_size'] = \max(0, (int) $pool['current_size'] - 1);
                return;
            }
            unset(self::$returnPrepared[$connectionId]);
            $pool['pool']->enqueue([
                'connection' => $connection,
                'last_used' => microtime(true),
                'epoch' => self::$disconnectEpoch,
            ]);
            
            // 注释掉归还时的验证，改为在获取时验证
            // // 检查连接是否仍然有效
            // try {
            //     $connection->query('SELECT 1');
            //     $pool['pool']->enqueue($connection);
            //     $released = true;
            // } catch (\PDOException $e) {
            //     // 连接已失效，从池中移除
            //     $pool['current_size']--;
            //     $invalid = true;
            // }
        }
    }

    private static function registerLogicalLease(
        PDO $connection,
        string $poolKey,
        string $ownerKey
    ): ConnectionLease
    {
        if (!isset(self::$ownerConnections[$poolKey][$ownerKey])) {
            throw new \LogicException('Database pool owner checkout is missing.');
        }

        $leaseToken = ++self::$leaseSequence;
        self::$counterAcquireTotal++;
        $lease = new ConnectionLease($connection, $poolKey, $ownerKey, $leaseToken, \Fiber::getCurrent());
        self::$ownerConnections[$poolKey][$ownerKey]['lease_tokens'][$leaseToken] = true;
        self::$ownerConnections[$poolKey][$ownerKey]['ref_count'] = \count(
            self::$ownerConnections[$poolKey][$ownerKey]['lease_tokens']
        );
        self::$activeLeases[$poolKey][$leaseToken] = \WeakReference::create($lease);
        return $lease;
    }

    private static function isRegisteredLease(ConnectionLease $lease): bool
    {
        $poolKey = $lease->getPoolKey();
        $leaseToken = $lease->getLeaseToken();
        $reference = self::$activeLeases[$poolKey][$leaseToken] ?? null;
        $registered = $reference instanceof \WeakReference ? $reference->get() : null;
        if ($registered !== $lease) {
            return false;
        }

        $owner = self::$ownerConnections[$poolKey][$lease->getOwnerKey()] ?? null;
        return \is_array($owner)
            && isset($owner['lease_tokens'][$leaseToken])
            && ($owner['connection'] ?? null) === $lease->getConnection();
    }

    private static function settleOwnerConnection(
        string $poolKey,
        string $ownerKey,
        bool $discarded
    ): void
    {
        $owner = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
        if (!\is_array($owner)) {
            return;
        }
        unset(self::$ownerConnections[$poolKey][$ownerKey]);
        if (empty(self::$ownerConnections[$poolKey])) {
            unset(self::$ownerConnections[$poolKey]);
        }
        unset(self::$ownerFibers[$poolKey][$ownerKey]);
        if (empty(self::$ownerFibers[$poolKey])) {
            unset(self::$ownerFibers[$poolKey]);
        }

        foreach (\array_keys($owner['lease_tokens']) as $leaseToken) {
            $reference = self::$activeLeases[$poolKey][$leaseToken] ?? null;
            unset(self::$activeLeases[$poolKey][$leaseToken]);
            $lease = $reference instanceof \WeakReference ? $reference->get() : null;
            if ($lease instanceof ConnectionLease) {
                $lease->finalizeFromPool($discarded);
            }
        }
        if (empty(self::$activeLeases[$poolKey])) {
            unset(self::$activeLeases[$poolKey]);
        }

        $connection = $owner['connection'];
        if ($discarded) {
            self::discardConnectionByPoolKey($connection, $poolKey);
            return;
        }
        self::releaseConnectionByPoolKey($connection, $poolKey);
    }

    private static function invalidatePoolLeases(string $poolKey): void
    {
        foreach (self::$activeLeases[$poolKey] ?? [] as $reference) {
            $lease = $reference instanceof \WeakReference ? $reference->get() : null;
            if ($lease instanceof ConnectionLease) {
                $lease->finalizeFromPool(true);
            }
        }
        unset(self::$activeLeases[$poolKey]);
        unset(self::$ownerConnections[$poolKey], self::$rawOwners[$poolKey]);
        unset(self::$ownerFibers[$poolKey]);
    }

    /**
     * 回收「owner Fiber 已结束且没有任何活租约」的滞留连接。
     *
     * WLS 长驻 Worker 里请求 Fiber 被强制关闭/超时后，它的 PDO 租赁可能没人归还：
     * in_use 与 lease 计数长期大于 max_size（现场实测 max_size=24、leases=36），
     * 后续请求只能等到 ConnectionPoolExhaustedException。
     *
     * 只在两条证据同时成立时才回收，绝不碰仍可能运行的请求：
     * ① 该 owner 记录的请求 Fiber 已被 GC（WeakReference 取不到对象）；
     * ② 该 owner 名下没有任何仍然存活的 ConnectionLease 对象。
     */
    private static function reapAbandonedOwners(string $poolKey): int
    {
        $owners = self::$ownerConnections[$poolKey] ?? [];
        if ($owners === []) {
            return 0;
        }

        $reapable = [];
        foreach ($owners as $ownerKey => $owner) {
            // process owner 由 releaseProcessOwnerConnections() 周期结算（含事务护栏），
            // 本收割器只管 fiber owner——process owner 在 $ownerFibers 无登记，
            // 原先会被第一条判定无条件跳过，语义上讲不属于这里。
            if (self::ownerType((string) $ownerKey) === 'process') {
                continue;
            }
            $fiberRef = self::$ownerFibers[$poolKey][$ownerKey] ?? null;
            $fiber = $fiberRef instanceof \WeakReference ? $fiberRef->get() : null;
            // 挂起/运行中的活 fiber 仍合法持有连接，绝不收割；
            // 已终止（isTerminated）或已被 GC（WeakReference 失效）的 fiber
            // 不可能再归还连接，其 owner 条目即「滞留」，必须回收。
            if ($fiber instanceof \Fiber && !$fiber->isTerminated()) {
                continue;
            }
            $hasLiveLease = false;
            foreach (\array_keys($owner['lease_tokens'] ?? []) as $leaseToken) {
                $leaseRef = self::$activeLeases[$poolKey][$leaseToken] ?? null;
                $lease = $leaseRef instanceof \WeakReference ? $leaseRef->get() : null;
                // lease 对象活着不算数：owner fiber 已死的 lease 永远不会被使用，
                // 只是被残留引用（如旧 fiber 连接器缓存）钉住，不能因此挡住回收。
                if ($lease instanceof ConnectionLease && !$lease->isOwnerFiberDead()) {
                    $hasLiveLease = true;
                    break;
                }
            }
            if (!$hasLiveLease) {
                $reapable[] = $ownerKey;
            }
        }

        foreach ($reapable as $ownerKey) {
            self::settleOwnerConnection($poolKey, $ownerKey, false);
        }

        return \count($reapable);
    }

    private static function findLogicalOwnerByConnection(string $poolKey, int $connectionId): ?string
    {
        foreach (self::$ownerConnections[$poolKey] ?? [] as $ownerKey => $owner) {
            if ((int)($owner['connection_id'] ?? 0) === $connectionId) {
                return $ownerKey;
            }
        }
        return null;
    }

    private static function trackRawCheckout(string $poolKey, int $connectionId): void
    {
        self::$rawOwners[$poolKey][$connectionId] = self::resolveCurrentOwnerKey();
    }

    private static function assertAndForgetRawOwner(string $poolKey, int $connectionId): void
    {
        $ownerKey = self::$rawOwners[$poolKey][$connectionId] ?? null;
        if ($ownerKey === null) {
            return;
        }

        self::assertCurrentRawOwner($ownerKey);
        unset(self::$rawOwners[$poolKey][$connectionId]);
        if (empty(self::$rawOwners[$poolKey])) {
            unset(self::$rawOwners[$poolKey]);
        }
    }

    private static function assertCurrentRawOwner(string $expectedOwnerKey): void
    {
        if (self::resolveCurrentOwnerKey() !== $expectedOwnerKey) {
            throw new \LogicException(
                'A raw database connection cannot be returned by another request or Fiber owner.'
            );
        }
    }

    private static function resolveCurrentOwnerKey(): string
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber instanceof \Fiber) {
            self::$fiberOwners ??= FiberTeardown::registerStore(new \WeakMap());
            if (!isset(self::$fiberOwners[$fiber])) {
                self::$fiberOwners[$fiber] = 'fiber:' . (\getmypid() ?: 0) . ':' . (++self::$ownerSequence);
            }
            return self::$fiberOwners[$fiber];
        }

        // Non-Fiber runtimes execute one request at a time. A process owner is
        // stable across bootstrap Context enter/leave transitions and is reset
        // by normal PHP request teardown or requestEndCleanup().
        return 'process:' . (\getmypid() ?: 0);
    }

    public static function currentOwnerKey(): string
    {
        return self::resolveCurrentOwnerKey();
    }

    private static function ownerType(string $ownerKey): string
    {
        $separator = \strpos($ownerKey, ':');
        return $separator === false ? 'unknown' : \substr($ownerKey, 0, $separator);
    }

    /**
     * 关闭连接池
     * 
     * @param ConfigProviderInterface|null $configProvider 如果为 null，关闭所有连接池
     */
    public static function closePool(?ConfigProviderInterface $configProvider = null): void
    {
        if ($configProvider === null) {
            foreach (\array_keys(self::$activeLeases) as $poolKey) {
                self::invalidatePoolLeases($poolKey);
            }
            // 关闭所有连接池
            foreach (self::$pools as $pool) {
                while (!$pool['pool']->isEmpty()) {
                    $item = $pool['pool']->dequeue();
                    $connection = is_array($item) ? $item['connection'] : $item;
                    $connection = null;
                }
                foreach ($pool['in_use'] as $connection) {
                    $connection = null; // 释放连接
                }
            }
            self::$pools = [];
            self::$unhealthyConnections = [];
            self::$returnPrepared = [];
            self::$connectionCreatedAt = [];
            self::$activeLeases = [];
            self::$ownerConnections = [];
            self::$rawOwners = [];
            self::$supportsResetConnection = null;
        } else {
            // 关闭指定配置的连接池
            $poolKey = self::getPoolKey($configProvider);
            self::invalidatePoolLeases($poolKey);
            if (isset(self::$pools[$poolKey])) {
                $pool = self::$pools[$poolKey];
                while (!$pool['pool']->isEmpty()) {
                    $item = $pool['pool']->dequeue();
                    $connection = is_array($item) ? $item['connection'] : $item;
                    if ($connection instanceof PDO) {
                        unset(self::$connectionCreatedAt[\spl_object_id($connection)]);
                    }
                    $connection = null;
                }
                foreach ($pool['in_use'] as $connection) {
                    if ($connection instanceof PDO) {
                        unset(self::$connectionCreatedAt[\spl_object_id($connection)]);
                    }
                    $connection = null;
                }
                unset(self::$pools[$poolKey]);
            }
        }
    }

    /**
     * 获取连接池统计信息
     * 
     * @param ConfigProviderInterface|null $configProvider
     * @return array
     */
    public static function getPoolStats(
        ?ConfigProviderInterface $configProvider = null,
        bool $includeOwners = false
    ): array
    {
        if ($configProvider === null) {
            $stats = [];
            foreach (self::$pools as $poolKey => $pool) {
                $stats[$poolKey] = [
                    'available' => $pool['pool']->count(),
                    'in_use' => count($pool['in_use']),
                    'max_size' => $pool['max_size'],
                    'current_size' => $pool['current_size'],
                ];
                if ($includeOwners) {
                    $stats[$poolKey] += self::poolDiagnostics($poolKey, $pool);
                }
            }
            return $stats;
        } else {
            $poolKey = self::getPoolKey($configProvider);
            if (isset(self::$pools[$poolKey])) {
                $pool = self::$pools[$poolKey];
                $stats = [
                    'available' => $pool['pool']->count(),
                    'in_use' => count($pool['in_use']),
                    'max_size' => $pool['max_size'],
                    'current_size' => $pool['current_size'],
                ];
                if ($includeOwners) {
                    $stats += self::poolDiagnostics($poolKey, $pool);
                }
                return $stats;
            }
            return [];
        }
    }

    /**
     * @param array{pool: \SplQueue, in_use: array, max_size: int, current_size: int} $pool
     * @return array{
     *     owner_count: int,
     *     lease_count: int,
     *     raw_owner_count: int,
     *     owners: list<array{owner_id: string, owner_type: string, connection_id: int, leases: int, held_ms: float}>
     * }
     */
    private static function poolDiagnostics(string $poolKey, array $pool): array
    {
        unset($pool);
        $owners = [];
        $leaseCount = 0;
        $now = \microtime(true);
        foreach (self::$ownerConnections[$poolKey] ?? [] as $ownerKey => $owner) {
            $leases = \count($owner['lease_tokens'] ?? []);
            $leaseCount += $leases;
            $owners[] = [
                'owner_id' => \substr(\hash('sha256', $ownerKey), 0, 12),
                'owner_type' => (string)($owner['owner_type'] ?? self::ownerType($ownerKey)),
                'connection_id' => (int)($owner['connection_id'] ?? 0),
                'leases' => $leases,
                'held_ms' => \round(\max(0.0, $now - (float)($owner['acquired_at'] ?? $now)) * 1000, 2),
            ];
        }

        return [
            'owner_count' => \count($owners),
            'lease_count' => $leaseCount,
            'raw_owner_count' => \count(self::$rawOwners[$poolKey] ?? []),
            'owners' => $owners,
        ];
    }

    /**
     * 预热连接池
     * 如果池子不够就新建连接，直到达到配置的最大连接数
     * 
     * @param ConfigProviderInterface $configProvider
     * @param callable $createConnection 创建连接的闭包函数
     * @param int|null $targetSize 目标连接数，如果为 null 则使用配置的 pool_size
     * @return array 返回预热结果统计
     */
    public static function warmup(ConfigProviderInterface $configProvider, callable $createConnection, ?int $targetSize = null): array
    {
        $poolKey = self::getPoolKey($configProvider);
        $poolSize = $targetSize ?? $configProvider->getPoolSize();

        // 初始化连接池
        if (!isset(self::$pools[$poolKey])) {
            self::$pools[$poolKey] = [
                'pool' => new \SplQueue(),
                'in_use' => [],
                'max_size' => $poolSize,
                'current_size' => 0,
            ];
        }

        $pool = &self::$pools[$poolKey];
        $created = 0;
        $errors = 0;

        // 计算需要创建的连接数
        $needed = $poolSize - ($pool['pool']->count() + count($pool['in_use']));

        // 如果池子不够，创建新连接
        for ($i = 0; $i < $needed && $pool['current_size'] < $poolSize; $i++) {
            try {
                $connection = $createConnection();
                if (!$connection instanceof PDO) {
                    throw new \UnexpectedValueException('Connection factory must return PDO.');
                }
                $connection->query('SELECT 1');
                $pool['pool']->enqueue([
                    'connection' => $connection,
                    'last_used' => microtime(true),
                    'epoch' => self::$disconnectEpoch,
                ]);
                self::$connectionCreatedAt[\spl_object_id($connection)] = \microtime(true);
                $pool['current_size']++;
                $created++;
            } catch (\PDOException $e) {
                $errors++;
                // 连接池预热失败，静默处理（错误已计入统计）
            } catch (\Throwable $e) {
                $errors++;
                // 连接池预热异常，静默处理（错误已计入统计）
            }
        }

        return [
            'pool_key' => $poolKey,
            'target_size' => $poolSize,
            'created' => $created,
            'errors' => $errors,
            'current_available' => $pool['pool']->count(),
            'current_in_use' => count($pool['in_use']),
            'current_total' => $pool['current_size'],
        ];
    }

    /**
     * 请求结束时清理连接状态
     * 
     * FPM 下进程结束时 PHP 自动关闭连接，未提交的事务由数据库自动回滚。
     * WLS 下连接跨请求复用，必须手动清理：
     * 1. 回滚未提交的事务（防止事务泄漏到下一个请求）
     * 2. 只归还当前请求/Fiber owner 的连接，不影响挂起的同辈 Fiber
     */
    /** Return completed, non-transactional queries before a Fiber waits for shared FPC. */
    public static function releaseCurrentOwnerIdleConnections(): int
    {
        if (TransactionContext::activeTransactionConnectionCount() > 0) {
            return 0;
        }

        $ownerKey = self::resolveCurrentOwnerKey();
        $released = 0;
        foreach (\array_keys(self::$ownerConnections) as $poolKey) {
            $connection = self::$ownerConnections[$poolKey][$ownerKey]['connection'] ?? null;
            if (!$connection instanceof PDO) {
                continue;
            }
            try {
                if ($connection->inTransaction()) {
                    continue;
                }
            } catch (\Throwable) {
                self::markConnectionUnhealthy($connection);
            }

            $discard = self::isConnectionMarkedUnhealthy($connection);
            self::settleOwnerConnection($poolKey, $ownerKey, $discard);
            if (!$discard) {
                $released++;
            }
        }

        return $released;
    }

    public static function requestEndCleanup(): void
    {
        $ownerKey = self::resolveCurrentOwnerKey();

        foreach (\array_keys(self::$ownerConnections) as $poolKey) {
            $owner = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
            if (!\is_array($owner) || !(($owner['connection'] ?? null) instanceof PDO)) {
                continue;
            }

            $reusable = self::prepareConnectionForReturn($owner['connection']);
            self::settleOwnerConnection($poolKey, $ownerKey, !$reusable);
        }

        // Compatibility checkouts also carry an owner token. Clean only the
        // current one so a suspended peer request cannot lose its PDO.
        foreach (\array_keys(self::$rawOwners) as $poolKey) {
            foreach (self::$rawOwners[$poolKey] ?? [] as $connectionId => $rawOwnerKey) {
                if ($rawOwnerKey !== $ownerKey) {
                    continue;
                }

                $connection = self::$pools[$poolKey]['in_use'][$connectionId] ?? null;
                unset(self::$rawOwners[$poolKey][$connectionId]);
                if (!$connection instanceof PDO) {
                    continue;
                }

                if (self::prepareConnectionForReturn($connection)) {
                    self::releaseConnectionByPoolKey($connection, $poolKey);
                } else {
                    self::discardConnectionByPoolKey($connection, $poolKey);
                }
            }
            if (empty(self::$rawOwners[$poolKey])) {
                unset(self::$rawOwners[$poolKey]);
            }
        }
    }

    /**
     * Settle every pool connection owned by an explicit (terminated) Fiber.
     *
     * Request Fibers can be force-retired after a timeout/reset while their
     * leases are still registered. Without this settlement the owner entry is
     * pinned forever by the Worker's Fiber reference and the pool starves.
     * Fail-closed: callers must only pass a terminated Fiber.
     */
    public static function releaseOwnerConnectionsForFiber(\Fiber $fiber): int
    {
        if (self::$fiberOwners === null || !isset(self::$fiberOwners[$fiber])) {
            return 0;
        }

        $ownerKey = self::$fiberOwners[$fiber];
        unset(self::$fiberOwners[$fiber]);

        $released = 0;
        foreach (\array_keys(self::$ownerConnections) as $poolKey) {
            $owner = self::$ownerConnections[$poolKey][$ownerKey] ?? null;
            if (!\is_array($owner) || !(($owner['connection'] ?? null) instanceof PDO)) {
                continue;
            }

            $reusable = self::prepareConnectionForReturn($owner['connection']);
            self::settleOwnerConnection($poolKey, $ownerKey, !$reusable);
            if ($reusable) {
                $released++;
            }
        }

        // Raw compatibility checkouts carry the same owner token.
        foreach (\array_keys(self::$rawOwners) as $poolKey) {
            foreach (self::$rawOwners[$poolKey] ?? [] as $connectionId => $rawOwnerKey) {
                if ($rawOwnerKey !== $ownerKey) {
                    continue;
                }

                $connection = self::$pools[$poolKey]['in_use'][$connectionId] ?? null;
                unset(self::$rawOwners[$poolKey][$connectionId]);
                if (!$connection instanceof PDO) {
                    continue;
                }
                if (self::prepareConnectionForReturn($connection)) {
                    self::releaseConnectionByPoolKey($connection, $poolKey);
                } else {
                    self::discardConnectionByPoolKey($connection, $poolKey);
                }
            }
            if (empty(self::$rawOwners[$poolKey])) {
                unset(self::$rawOwners[$poolKey]);
            }
        }

        return $released;
    }

    private static function prepareConnectionForReturn(PDO $connection): bool
    {
        if (self::isConnectionMarkedUnhealthy($connection)) {
            return false;
        }

        try {
            if ($connection->inTransaction() && !$connection->rollBack()) {
                self::markConnectionUnhealthy($connection);
                return false;
            }
        } catch (\Throwable) {
            self::markConnectionUnhealthy($connection);
            return false;
        }

        if (!self::resetConnectionSessionState($connection)) {
            return false;
        }

        self::$returnPrepared[\spl_object_id($connection)] = true;

        return !self::isConnectionMarkedUnhealthy($connection);
    }

    /**
     * 归还前清理会话级状态，避免 GUC、search_path、advisory lock、临时表、
     * prepared statement 被下一个请求（或分库的另一套配置）继承。
     *
     * 无法识别驱动时保持既有行为（不重置）；识别到驱动但重置失败时标记不健康，
     * 由调用方丢弃该物理连接，绝不把脏会话放回空闲队列。
     */
    private static function resetConnectionSessionState(PDO $connection): bool
    {
        try {
            $driver = \strtolower((string) $connection->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (\Throwable) {
            return true;
        }

        if ($driver === '') {
            return true;
        }

        try {
            if ($driver === 'pgsql') {
                // DISCARD ALL = RESET ALL + DEALLOCATE ALL + UNLISTEN * + 清理临时对象。
                $connection->exec('DISCARD ALL');
            } elseif ($driver === 'mysql') {
                // MySQL 8.0.3+ 才有 RESET CONNECTION；MariaDB 同样报 driver=mysql 但不支持该语句
                // （现场：SQLSTATE[42000] ... near 'CONNECTION'）。不支持时退回最小可移植复位，
                // 否则每次归还都判 unhealthy、丢连接，连接池被反复打穿。
                //
                // 2026-10-30 修正（marker: reset-connection-capability-memo-v2）：原实现对每次归还都
                // 先 exec('RESET CONNECTION')，在 MariaDB 上必然失败 —— 每请求多一次失败往返 + 一条
                // PHP Warning（实测 php_error.log 被 1064 刷屏，每次归还都付这个成本）。
                //
                // v1 用 try/catch 记忆能力，实测**无效**：本项目 PDO 处于 WARNING 模式（不抛异常），
                // exec() 只返回 false + 发 Warning，catch 永不触发 → 标志一直 null，每回合照旧失败。
                // v2 改为两条硬判据：
                //   ① 先看 ATTR_SERVER_VERSION，含 "mariadb" 直接判定不支持（不发那条注定失败的 SQL）；
                //   ② 其余情况用 @ 抑制 warning + 检查 exec() 返回值，false 即记忆为不支持。
                if (self::$supportsResetConnection === null) {
                    $version = '';
                    try {
                        $version = (string) $connection->getAttribute(PDO::ATTR_SERVER_VERSION);
                    } catch (\Throwable) {
                        $version = '';
                    }
                    if ($version !== '' && \stripos($version, 'mariadb') !== false) {
                        self::$supportsResetConnection = false;
                    } else {
                        $probe = @$connection->exec('RESET CONNECTION');
                        self::$supportsResetConnection = ($probe !== false);
                    }
                } elseif (self::$supportsResetConnection === true) {
                    @$connection->exec('RESET CONNECTION');
                }
                if (self::$supportsResetConnection !== true) {
                    // 单条合并语句把 3 次网络往返降为 1 次；不重置 wait_timeout，
                    // 避免每次归还都把连接级超时改回全局 8 小时，覆盖建连时的会话超时保护。
                    $connection->exec('SET SESSION sql_mode = DEFAULT, time_zone = DEFAULT');
                }
            }
        } catch (\Throwable) {
            self::markConnectionUnhealthy($connection);
            return false;
        }

        return true;
    }
    
    /**
     * 获取所有连接池的键名（用于预热所有连接池）
     * 
     * @return array<string> 返回所有连接池的配置信息摘要
     */
    public static function getAllPoolKeys(): array
    {
        return array_keys(self::$pools);
    }
}
