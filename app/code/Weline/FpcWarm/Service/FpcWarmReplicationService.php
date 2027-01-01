<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\FpcWarm\Model\FpcWarmAssist;

/**
 * 协助预热的「主从数据库」链路（本机侧编排）。
 *
 * 职责边界：
 * - 本类跑在协助方（本机），把「线上 MariaDB binlog → SSH 隧道 → 本机 MariaDB 从库」
 *   建成自动主从：隧道保活、binlog 开启（cnf+重启）、复制账号、mysqldump 引导、
 *   CHANGE REPLICATION SOURCE、env profile 改指从库。
 * - 线上侧只做只读上报（sync action=replication_status）；需要 root 的操作
 *   （写 cnf、重启 mariadb、建复制账号、mysqldump）一律走 assist 的 ssh_target
 *   ——与 push 的 ssh lane 同一信任通道。
 * - 每分钟由 FpcWarmAssistWatchService::probe() 走廉价本地检查
 *   （隧道端口 + 本机 mariadb + SHOW REPLICA STATUS），不打远程 HTTP、不走 ssh；
 *   重活（ensure）只由 `fpc:warm replication --op=setup` detached 子进程执行。
 *
 * 状态文件 var/fpc-warm/replication/{site}.json 记录 provisioning/running/error
 * 与复制指纹（Relay_Source_Log_File|Pos|Executed_Gtid 尾哈希），供巡检判「主从是否更新」。
 */
final class FpcWarmReplicationService
{
    public const STATE_RUNNING = 'running';
    public const STATE_PROVISIONING = 'provisioning';
    public const STATE_BOOTSTRAPPING = 'bootstrapping';
    public const STATE_ERROR = 'error';

    private readonly string $bp;
    private readonly FpcWarmEnvProfile $envProfile;

    public function __construct(?string $bp = null, ?FpcWarmEnvProfile $envProfile = null)
    {
        $this->bp = $bp ?? (string)\BP;
        $this->envProfile = $envProfile ?? new FpcWarmEnvProfile($this->bp);
    }

    // ------------------------------------------------------------------
    // 配置（wls.fpc_warm.replica.*，默认值即本机 Homebrew MariaDB 11.4 布局）
    // ------------------------------------------------------------------

    private function cfg(string $key, $default)
    {
        // 注意：Env::get 的第二参数若含 "/" 或首字母大写，会被当成模块名而非默认值
        // （路径类默认值会因此静默变成 null）。这里显式传空默认值再自行兜底。
        $value = Env::get('wls.fpc_warm.replica.' . $key, '');

        return ($value === null || $value === '') ? $default : $value;
    }

    private function replUser(): string
    {
        return (string)$this->cfg('repl_user', 'weline_fpc_repl');
    }

    /** 每个站点一个复制账号：共享同一账号时，一个站点的口令轮换会打断其它站点的复制。 */
    private function replUserForSite(string $site): string
    {
        $base = $this->replUser();

        return $site === 'default' ? $base : $base . '_' . \substr(\sha1($site), 0, 6);
    }

    private function localDbUser(): string
    {
        return (string)$this->cfg('local_db_user', 'weline_fpc');
    }

    private function mariadbBin(): string
    {
        return (string)$this->cfg('mariadb_bin', '/opt/homebrew/opt/mariadb@11.4/bin/mariadbd');
    }

    private function mariadbInstallDb(): string
    {
        return (string)$this->cfg('mariadb_install_db', '/opt/homebrew/opt/mariadb@11.4/bin/mariadb-install-db');
    }

    /**
     * 本机 mysql/mariadb 客户端绝对路径。
     * cron / WLS 的 PATH 通常只有 /usr/bin:/bin，裸命令 `mysql` 会匹配失败，
     * 把仍在跑的从库误判成 replica_status_unavailable。
     */
    private function mysqlClientBin(): string
    {
        $configured = \trim((string)$this->cfg('mysql_bin', ''));
        if ($configured !== '' && \is_file($configured)) {
            return $configured;
        }
        $dir = \dirname($this->mariadbBin());
        foreach (['mariadb', 'mysql'] as $name) {
            $candidate = $dir . \DIRECTORY_SEPARATOR . $name;
            if (\is_file($candidate)) {
                return $candidate;
            }
        }
        foreach ([
            '/opt/homebrew/opt/mariadb@11.4/bin/mariadb',
            '/opt/homebrew/bin/mysql',
            '/usr/local/mysql/bin/mysql',
            '/usr/local/bin/mysql',
            '/usr/bin/mariadb',
            '/usr/bin/mysql',
        ] as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }
        $which = [];
        \exec('command -v mysql 2>/dev/null', $which, $code);
        if ($code === 0 && isset($which[0])) {
            $found = \trim((string)$which[0]);
            if ($found !== '' && \is_file($found)) {
                return $found;
            }
        }

        return 'mysql';
    }

    private function mysqlCli(): string
    {
        return \escapeshellarg($this->mysqlClientBin());
    }

    /** 本机从库 root 连接：socket 优先，失败再试回环 TCP。连不上返回 null。 */
    private function replicaRootPdo(array $inst): ?\PDO
    {
        $opts = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_TIMEOUT => 3,
        ];
        $socket = (string)($inst['socket'] ?? '');
        if ($socket !== '' && \file_exists($socket)) {
            try {
                return new \PDO('mysql:unix_socket=' . $socket, 'root', '', $opts);
            } catch (\Throwable $e) {
                unset($e);
            }
        }
        try {
            return new \PDO(
                'mysql:host=127.0.0.1;port=' . (int)($inst['port'] ?? 0),
                'root',
                '',
                $opts
            );
        } catch (\Throwable $e) {
            unset($e);

            return null;
        }
    }

    private function maxLagSeconds(): int
    {
        return (int)$this->cfg('max_lag_seconds', 300);
    }

    /**
     * 站点专属的本机 MariaDB 实例（一站点一实例，端口/socket/datadir/cnf 全部隔离）。
     *
     * 首次使用时分配并持久化到状态文件 `instance` 段：
     * - `default` 站点无记录时沿用旧的全局配置，保证已在跑的 3307 实例平滑过渡；
     * - 其它站点从 3308 / 13307 起找空闲端口，互不影响。
     *
     * @return array{tunnel_port:int,port:int,socket:string,datadir:string,cnf:string,pid_file:string,error_log:string,server_id:int,buffer_pool:string}
     */
    public function instance(string $site): array
    {
        $state = $this->readState($site);
        $saved = (array)($state['instance'] ?? []);
        if (isset($saved['port'], $saved['tunnel_port'], $saved['socket'], $saved['datadir'], $saved['cnf'])) {
            return $this->normalizeInstance($saved);
        }
        if ($site === 'default') {
            $inst = [
                'tunnel_port' => (int)$this->cfg('tunnel_port', 13306),
                'port' => (int)$this->cfg('mariadb_port', 3307),
                'socket' => (string)$this->cfg('mariadb_socket', '/tmp/weline-fpc-replica.sock'),
                'datadir' => (string)$this->cfg('mariadb_datadir', '/opt/homebrew/var/weline-fpc-replica'),
                'cnf' => (string)$this->cfg('mariadb_cnf', '/opt/homebrew/etc/weline-fpc-replica.cnf'),
                'buffer_pool' => '512M',
            ];
        } else {
            $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) ?: 'site';
            $usedPorts = [3307];
            $usedTunnels = [13306];
            foreach ((array)\glob($this->stateDir() . '/*.json') as $file) {
                $other = \json_decode((string)@\file_get_contents((string)$file), true);
                $oi = \is_array($other) ? (array)($other['instance'] ?? []) : [];
                if (isset($oi['port'])) {
                    $usedPorts[] = (int)$oi['port'];
                }
                if (isset($oi['tunnel_port'])) {
                    $usedTunnels[] = (int)$oi['tunnel_port'];
                }
            }
            $port = 3308;
            while (\in_array($port, $usedPorts, true) || $this->portAlive('127.0.0.1', $port)) {
                $port++;
            }
            $tunnel = 13307;
            while (\in_array($tunnel, $usedTunnels, true) || $this->portAlive('127.0.0.1', $tunnel)) {
                $tunnel++;
            }
            $inst = [
                'tunnel_port' => $tunnel,
                'port' => $port,
                'socket' => '/tmp/weline-fpc-replica-' . $safe . '.sock',
                'datadir' => '/opt/homebrew/var/weline-fpc-replica-' . $safe,
                'cnf' => '/opt/homebrew/etc/weline-fpc-replica-' . $safe . '.cnf',
                'buffer_pool' => '256M',
            ];
        }
        $state['instance'] = $inst;
        $this->writeState($site, $state);

        return $this->normalizeInstance($inst);
    }

    /** @return array{tunnel_port:int,port:int,socket:string,datadir:string,cnf:string,pid_file:string,error_log:string,server_id:int,buffer_pool:string} */
    private function normalizeInstance(array $inst): array
    {
        $port = (int)($inst['port'] ?? 3307);
        $varDir = \rtrim($this->bp, '\\/') . '/var/fpc-warm/replication';
        $legacy = $port === 3307;

        return [
            'tunnel_port' => (int)($inst['tunnel_port'] ?? 13306),
            'port' => $port,
            'socket' => (string)($inst['socket'] ?? '/tmp/weline-fpc-replica.sock'),
            'datadir' => \rtrim((string)($inst['datadir'] ?? '/opt/homebrew/var/weline-fpc-replica'), '\\/'),
            'cnf' => (string)($inst['cnf'] ?? '/opt/homebrew/etc/weline-fpc-replica.cnf'),
            'pid_file' => (string)($inst['pid_file'] ?? ($legacy ? $varDir . '/mariadb.pid' : $varDir . '/mariadb-' . $port . '.pid')),
            'error_log' => (string)($inst['error_log'] ?? ($legacy ? $varDir . '/mariadb-error.log' : $varDir . '/mariadb-' . $port . '-error.log')),
            // server_id 必须全实例唯一（复制拓扑里不能撞号）。
            'server_id' => (int)($inst['server_id'] ?? (2 + \max(0, $port - 3307))),
            'buffer_pool' => (string)($inst['buffer_pool'] ?? ($legacy ? '512M' : '256M')),
        ];
    }

    // ------------------------------------------------------------------
    // 状态文件
    // ------------------------------------------------------------------

    private function stateDir(): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'replication';
    }

    private function statePath(string $site): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($site)) ?: 'default';

        return $this->stateDir() . \DIRECTORY_SEPARATOR . $safe . '.json';
    }

    /** @return array<string,mixed> */
    public function readState(string $site): array
    {
        $path = $this->statePath($site);
        if (!\is_file($path)) {
            return [];
        }
        $data = \json_decode((string)@\file_get_contents($path), true);

        return \is_array($data) ? $data : [];
    }

    /** @param array<string,mixed> $state */
    private function writeState(string $site, array $state): void
    {
        $dir = $this->stateDir();
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        // 合并而非覆盖：错误分支只带 status/last_reason 时，不得抹掉
        // repl_password / fingerprint / binlog_gc 等既有字段。
        $state = \array_merge($this->readState($site), $state);
        $state['updated_at'] = \date('Y-m-d H:i:s');
        @\file_put_contents(
            $this->statePath($site),
            \json_encode($state, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            \LOCK_EX
        );
        @\chmod($this->statePath($site), 0600);
    }

    // ------------------------------------------------------------------
    // 管理判定：ssh 通道 + 本地 mysql 型 env + 回环库地址 → 走主从
    // ------------------------------------------------------------------

    /**
     * 该 assist 是否纳入主从管理。
     * 条件：ssh_target 已配（有特权通道）+ env 烘焙库是 mysql 系 + 库地址回环
     * （本地副本）。公网只读库/pgsql 目标不做主从——直接读远端更快更真。
     */
    public function isManaged(array $assistRow): bool
    {
        $sshTarget = \trim((string)($assistRow['ssh_target'] ?? ''));
        if ($sshTarget === '') {
            return false;
        }
        $site = (string)($assistRow['target_website'] ?? '');
        if ($site === '') {
            return false;
        }
        $profile = $this->envProfile->read($site);
        if ($profile === null) {
            return false;
        }
        $db = (array)($profile['db'] ?? []);
        $type = \strtolower((string)($db['type'] ?? ''));
        if (!\in_array($type, ['mysql', 'mariadb'], true)) {
            return false;
        }
        $host = \strtolower((string)($db['hostname'] ?? ''));

        return \in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * 本次协助是否是「本机自协助」：无 SSH 远端 + sync_url 指向回环。
     *
     * 只有这种形态才允许直接读本站库预热——有远端目标时，本机库可能是陈旧副本，必须走主从门禁。
     */
    private function isSelfAssistSite(string $site): bool
    {
        if (!(bool)\Weline\Framework\App\Env::get('fpc_warm.allow_self_assist_local_db', true)) {
            return false;
        }
        try {
            $rows = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmAssist::class)
                ->reset()
                ->where(\Weline\FpcWarm\Model\FpcWarmAssist::schema_fields_TARGET_WEBSITE, $site)
                ->limit(1)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return false;
        }
        if (empty($rows[0]) || !\is_array($rows[0])) {
            return false;
        }

        return self::selfAssistRowAllowsLocalDb($rows[0]);
    }

    /**
     * 纯判定：协助行是否属于「本机自协助」。
     *
     * @param array<string,mixed> $row
     */
    public static function selfAssistRowAllowsLocalDb(array $row): bool
    {
        $sshTarget = \trim((string)($row['ssh_target'] ?? ''));
        if ($sshTarget !== '') {
            return false;
        }
        $syncHost = \strtolower((string)(\parse_url((string)($row['sync_url'] ?? ''), \PHP_URL_HOST) ?: ''));
        // IPv6 字面量带方括号（parse_url 保留 [::1]），归一后再判回环。
        $syncHost = \trim($syncHost, '[]');

        return \in_array($syncHost, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * 预热数据源门禁：必须是本机主从从库（不再允许直连线上库）。
     *
     * 判定：env 是 mysql 系 + 回环地址 + 指向本站专属实例端口 + SHOW SLAVE STATUS 两线程 Yes 且不落后。
     * 从库未建/断流/落后时一律拒绝预热，宁可不烤也不读陈旧或远端数据。
     *
     * @return array{ok:bool,reason:string,state?:string}
     */
    public function assertWarmReplica(string $site): array
    {
        $profile = $this->envProfile->read($site);
        if ($profile === null) {
            return ['ok' => false, 'reason' => 'replica_required:no_env_profile'];
        }
        // 自协助（协助目标就是本机站点：没有 ssh 远端、sync_url 走回环）：渲染数据源就是
        // 本站正在服务的同一个库，不存在「远端/陈旧库」风险，因此不要求主从从库。
        // PostgreSQL 站点也根本建不出 MariaDB 从库——这条豁免让「TTL 过期/版本变化自动协助」
        // 在本机自协助形态下能真正跑起来。
        if ($this->isSelfAssistSite($site)) {
            return ['ok' => true, 'reason' => 'self_assist_local_db'];
        }
        $db = (array)($profile['db'] ?? []);
        $type = \strtolower((string)($db['type'] ?? ''));
        if (!\in_array($type, ['mysql', 'mariadb'], true)) {
            return ['ok' => false, 'reason' => 'replica_required:mysql_only:' . ($type ?: 'unknown')];
        }
        $host = \strtolower((string)($db['hostname'] ?? ''));
        if (!\in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return ['ok' => false, 'reason' => 'replica_required:remote_database_not_allowed'];
        }
        $inst = $this->instance($site);
        if ((int)($db['hostport'] ?? 0) !== (int)$inst['port']) {
            return ['ok' => false, 'reason' => 'replica_required:env_not_replica_instance'];
        }
        try {
            $this->recoverAbandonedClonePause($site);
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => 'replica_required:clone_pause_unrecovered:' . $e->getMessage()];
        }
        $st = $this->replicaStatus($inst);
        if ($st === null) {
            return ['ok' => false, 'reason' => 'replica_required:local_mariadb_unreachable'];
        }
        if ($st === []) {
            return ['ok' => false, 'reason' => 'replica_required:not_configured'];
        }
        $io = (string)($st['Slave_IO_Running'] ?? '');
        $sql = (string)($st['Slave_SQL_Running'] ?? '');
        if ($io !== 'Yes' || $sql !== 'Yes') {
            return ['ok' => false, 'reason' => 'replica_required:threads_stopped:' . $io . '/' . $sql];
        }
        $lag = (int)($st['Seconds_Behind_Master'] ?? $st['Seconds_Behind_Source'] ?? 0);
        if ($lag > $this->maxLagSeconds()) {
            return ['ok' => false, 'reason' => 'replica_required:lag_' . $lag . 's'];
        }

        return ['ok' => true, 'reason' => 'ok', 'state' => self::STATE_RUNNING];
    }

    // ------------------------------------------------------------------
    // 单次预热临时库：从库只读，预热期间要写库（主题编译代次/指针、渲染副作用）
    // 一律写在从从库复制出的临时库里，预热结束即删，下次重新复制。
    // ------------------------------------------------------------------

    /** 临时库名：同站固定一个，开新库前先删旧的（上次异常中断的残留）。 */
    public function warmCloneDatabase(string $site): string
    {
        $profile = $this->envProfile->read($site);
        $source = \preg_replace('/[^A-Za-z0-9_]/', '', (string)($profile['db']['database'] ?? '')) ?? '';
        if ($source === '') {
            throw new \RuntimeException('fpc_warm_clone_source_db_unknown: ' . $site);
        }

        return \substr($source, 0, 54) . '_warmrun';
    }

    /**
     * 复制本站从库为临时库并写出指向它的烘焙环境。
     *
     * 复制期间暂停从库 SQL 线程，拿到一致快照；无论成败都恢复复制。
     *
     * @return array{ok:bool,reason:string,env_file?:string,database?:string,tables?:int,seconds?:float}
     */
    public function openWarmClone(string $site): array
    {
        $profile = $this->envProfile->read($site);
        $db = (array)($profile['db'] ?? []);
        $source = \preg_replace('/[^A-Za-z0-9_]/', '', (string)($db['database'] ?? '')) ?? '';
        $user = \preg_replace('/[^A-Za-z0-9_]/', '', (string)($db['username'] ?? '')) ?? '';
        if ($source === '' || $user === '') {
            return ['ok' => false, 'reason' => 'clone_profile_incomplete'];
        }
        $clone = $this->warmCloneDatabase($site);
        $inst = $this->instance($site);
        $started = \microtime(true);

        $tables = $this->rootQuery($inst, "SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$source}'");
        $views = \array_values(\array_filter($tables, static fn (array $r): bool => ($r[1] ?? '') !== 'BASE TABLE'));
        if ($views !== []) {
            return ['ok' => false, 'reason' => 'clone_unsupported_views:' . \implode(',', \array_column($views, 0))];
        }
        $routines = $this->rootQuery($inst, "SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$source}')"
            . " + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '{$source}')");
        if ((int)($routines[0][0] ?? 0) > 0) {
            return ['ok' => false, 'reason' => 'clone_unsupported_triggers_or_routines'];
        }
        $columns = [];
        foreach ($this->rootQuery($inst, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$source}'"
            . " AND EXTRA NOT LIKE '%GENERATED%' ORDER BY TABLE_NAME, ORDINAL_POSITION") as $row) {
            $columns[(string)$row[0]][] = '`' . \str_replace('`', '``', (string)$row[1]) . '`';
        }
        $charset = $this->rootQuery($inst, "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '{$source}'");
        if ($charset === []) {
            return ['ok' => false, 'reason' => 'clone_source_db_missing:' . $source];
        }

        // 显式主键 0 的行（如 website_id=0 默认站）在缺 NO_AUTO_VALUE_ON_ZERO 时会被自增改号或撞键。
        $sql = "SET SESSION sql_log_bin = 0; SET SESSION foreign_key_checks = 0; SET SESSION unique_checks = 0;\n"
            . "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_AUTO_VALUE_ON_ZERO');\n"
            . "DROP DATABASE IF EXISTS `{$clone}`;\n"
            . "CREATE DATABASE `{$clone}` CHARACTER SET {$charset[0][0]} COLLATE {$charset[0][1]};\n";
        foreach ($tables as $row) {
            $t = '`' . \str_replace('`', '``', (string)$row[0]) . '`';
            $cols = \implode(',', $columns[(string)$row[0]] ?? []);
            if ($cols === '') {
                return ['ok' => false, 'reason' => 'clone_table_without_columns:' . $row[0]];
            }
            $sql .= "CREATE TABLE `{$clone}`.{$t} LIKE `{$source}`.{$t};\n"
                . "INSERT INTO `{$clone}`.{$t} ({$cols}) SELECT {$cols} FROM `{$source}`.{$t};\n";
        }
        $sql .= "GRANT ALL PRIVILEGES ON `{$clone}`.* TO '{$user}'@'127.0.0.1';\n"
            . "GRANT ALL PRIVILEGES ON `{$clone}`.* TO '{$user}'@'localhost';\n";

        // 进程在暂停期间被杀时 finally 不会执行：先落标记，交给 recoverAbandonedClonePause 接管。
        $this->writeState($site, ['clone_pause' => ['pid' => \getmypid(), 'database' => $clone, 'at' => \date('Y-m-d H:i:s')]]);
        $this->rootExec($inst, 'STOP SLAVE SQL_THREAD;');
        try {
            $this->rootExec($inst, $sql);
            $this->assertCloneRowCounts($inst, $source, $clone, \array_column($tables, 0));
        } catch (\Throwable $e) {
            $this->dropCloneDatabase($inst, $clone);
            throw $e;
        } finally {
            $this->rootExec($inst, 'START SLAVE SQL_THREAD;');
            $this->writeState($site, ['clone_pause' => null]);
        }
        $this->envProfile->writeWarmClone($site, $clone);
        // 上次异常中断留下的运行态（站点目录缓存等）是旧临时库推导出来的，不得带进新库。
        $this->removeWarmCloneScope($this->envProfile->warmClonePath($site));

        return [
            'ok' => true,
            'reason' => 'ok',
            'env_file' => $this->envProfile->warmClonePath($site),
            'database' => $clone,
            'tables' => \count($tables),
            'seconds' => \round(\microtime(true) - $started, 1),
        ];
    }

    /** 删除临时库、它的烘焙环境与该环境下的全部本地运行态（下次预热重新复制）。 */
    public function closeWarmClone(string $site): void
    {
        $envFile = $this->envProfile->warmClonePath($site);
        if (\is_file($envFile)) {
            $this->removeWarmCloneScope($envFile);
        }
        $this->dropCloneDatabase($this->instance($site), $this->warmCloneDatabase($site));
        $this->envProfile->deleteWarmClone($site);
    }

    private function removeWarmCloneScope(string $envFile): void
    {
        $this->removeTree(\dirname(\Weline\Framework\App\Env::scopedVarPath('x', \Weline\Framework\App\Env::stateScopeForFile($envFile))));
    }

    /**
     * 复制临时库的进程在暂停 SQL 线程期间死亡 → 恢复线程并删掉半成品临时库。
     *
     * 只接管自己留下的现场：标记在、持有进程已死、SQL 线程是干净停止（无 Last_SQL_Error）。
     * 真实复制错误停下的线程不在此处理（交给修复流程，不能掩盖）。
     *
     * @return string 已执行的恢复动作（空串 = 无需恢复）
     */
    public function recoverAbandonedClonePause(string $site): string
    {
        $pause = $this->readState($site)['clone_pause'] ?? null;
        if (!\is_array($pause) || (int)($pause['pid'] ?? 0) <= 0) {
            return '';
        }
        $pid = (int)$pause['pid'];
        if (!\function_exists('posix_kill')) {
            throw new \RuntimeException('fpc_warm_clone_pause_recovery_requires_posix: pid=' . $pid);
        }
        if ($pid === \getmypid() || \posix_kill($pid, 0)) {
            return '';
        }
        $inst = $this->instance($site);
        $st = $this->replicaStatus($inst);
        if (\is_array($st) && $st !== [] && (string)($st['Slave_SQL_Running'] ?? '') !== 'Yes') {
            $sqlError = \trim((string)($st['Last_SQL_Error'] ?? ''));
            if ($sqlError !== '') {
                throw new \RuntimeException('fpc_warm_clone_pause_sql_error: ' . $sqlError);
            }
            $this->rootExec($inst, 'START SLAVE SQL_THREAD;');
        }
        $this->dropCloneDatabase($inst, $this->warmCloneDatabase($site));
        $this->writeState($site, ['clone_pause' => null]);

        return 'resumed_sql_thread_after_dead_pid_' . $pid;
    }

    /**
     * 复制线程暂停期间逐表比对精确行数：任何一张表不齐即失败（不拿缺行的库去渲染）。
     *
     * @param list<string> $tables
     */
    private function assertCloneRowCounts(array $inst, string $source, string $clone, array $tables): void
    {
        $mismatch = [];
        foreach (\array_chunk($tables, 100) as $chunk) {
            $parts = [];
            foreach ($chunk as $name) {
                $t = '`' . \str_replace('`', '``', (string)$name) . '`';
                $parts[] = "SELECT '" . \str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$name) . "',"
                    . " (SELECT COUNT(*) FROM `{$source}`.{$t}), (SELECT COUNT(*) FROM `{$clone}`.{$t})";
            }
            foreach ($this->rootQuery($inst, \implode("\nUNION ALL ", $parts) . ';') as $row) {
                if (($row[1] ?? '') !== ($row[2] ?? '')) {
                    $mismatch[] = $row[0] . '(' . ($row[1] ?? '?') . '→' . ($row[2] ?? '?') . ')';
                }
            }
        }
        if ($mismatch !== []) {
            throw new \RuntimeException('fpc_warm_clone_row_mismatch: ' . \implode(', ', \array_slice($mismatch, 0, 20)));
        }
    }

    private function dropCloneDatabase(array $inst, string $clone): void
    {
        if (!\str_ends_with($clone, '_warmrun')) {
            throw new \LogicException('fpc_warm_refuse_drop_non_clone: ' . $clone);
        }
        $this->rootExec($inst, "SET SESSION sql_log_bin = 0; DROP DATABASE IF EXISTS `{$clone}`;");
    }

    private function removeTree(string $dir): void
    {
        $root = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'env-scope' . \DIRECTORY_SEPARATOR;
        if (!\str_starts_with($dir . \DIRECTORY_SEPARATOR, $root) || \rtrim($dir, '\\/') . \DIRECTORY_SEPARATOR === $root) {
            throw new \LogicException('fpc_warm_refuse_remove_outside_env_scope: ' . $dir);
        }
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if (!($item->isDir() && !$item->isLink() ? \rmdir($path) : \unlink($path))) {
                throw new \RuntimeException('fpc_warm_scope_remove_failed: ' . $path);
            }
        }
        if (!\rmdir($dir)) {
            throw new \RuntimeException('fpc_warm_scope_remove_failed: ' . $dir);
        }
    }

    /** @return list<list<string>> */
    private function rootQuery(array $inst, string $sql): array
    {
        $rows = [];
        foreach (\preg_split('/\R/', \rtrim($this->rootExec($inst, $sql, true))) ?: [] as $line) {
            if ($line !== '') {
                $rows[] = \explode("\t", $line);
            }
        }

        return $rows;
    }

    /** 以 root 经 socket 执行 SQL；失败抛出带 mysql 原文的异常。 */
    private function rootExec(array $inst, string $sql, bool $tabular = false): string
    {
        $cmd = [$this->mysqlClientBin(), '--socket=' . (string)$inst['socket'], '-uroot'];
        if ($tabular) {
            $cmd[] = '-N';
            $cmd[] = '-B';
        }
        $proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!\is_resource($proc)) {
            throw new \RuntimeException('fpc_warm_mysql_spawn_failed');
        }
        \fwrite($pipes[0], $sql);
        \fclose($pipes[0]);
        $out = (string)\stream_get_contents($pipes[1]);
        $err = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $code = \proc_close($proc);
        if ($code !== 0) {
            throw new \RuntimeException('fpc_warm_mysql_failed(' . $code . '): ' . \trim(\substr($err, 0, 600)));
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // 每分钟廉价探针（巡检 tick 用：不打远程 HTTP、不走 ssh）
    // ------------------------------------------------------------------

    /**
     * @return array{managed:bool,healthy:bool,state:string,reason:string,lag:int,fingerprint:string}
     */
    public function probe(array $assistRow): array
    {
        $out = ['managed' => false, 'healthy' => false, 'state' => 'unmanaged', 'reason' => '', 'lag' => -1, 'fingerprint' => ''];
        if (!$this->isManaged($assistRow)) {
            return $out;
        }
        $out['managed'] = true;
        $site = (string)$assistRow['target_website'];
        $inst = $this->instance($site);
        $state = $this->readState($site);
        $status = (string)($state['status'] ?? '');

        // setup 子进程在途（provisioning/bootstrapping 且未超时）→ 交给它跑完。
        if (\in_array($status, [self::STATE_PROVISIONING, self::STATE_BOOTSTRAPPING], true)) {
            $updated = (int)\strtotime((string)($state['updated_at'] ?? ''));
            if ($updated > 0 && (\time() - $updated) < (int)$this->cfg('setup_stale_seconds', 3600)) {
                $out['state'] = $status;
                $out['reason'] = 'setup_in_flight';

                return $out;
            }
        }

        // 隧道端口不通 → 先尝试轻量拉起 SSH 转发（不等同于完整 setup）。
        if (!$this->portAlive('127.0.0.1', (int)$inst['tunnel_port'])) {
            $sshTarget = \trim((string)($state['master_ssh'] ?? ''));
            if ($sshTarget !== '') {
                $this->ensureTunnel($sshTarget, $inst);
            }
        }
        if (!$this->portAlive('127.0.0.1', (int)$inst['tunnel_port'])) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'tunnel_down';

            return $this->recordProbe($site, $out);
        }
        // 本机 mariadb 不在 → broken。
        if (!$this->portAlive('127.0.0.1', $inst['port'])) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'mariadb_down';

            return $this->recordProbe($site, $out);
        }
        try {
            $this->recoverAbandonedClonePause($site);
        } catch (\Throwable $e) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'clone_pause_unrecovered:' . $e->getMessage();

            return $this->recordProbe($site, $out);
        }

        $st = $this->replicaStatus($inst);
        if ($st === null) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'replica_status_unavailable';

            return $this->recordProbe($site, $out);
        }
        if ($st === []) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'no_replica_configured';

            return $this->recordProbe($site, $out);
        }
        $io = (string)($st['Slave_IO_Running'] ?? '');
        $sql = (string)($st['Slave_SQL_Running'] ?? '');
        // MariaDB 字段名是 Seconds_Behind_Master（MySQL 8 才是 _Source）。
        $lag = (int)($st['Seconds_Behind_Master'] ?? $st['Seconds_Behind_Source'] ?? -1);
        $out['lag'] = $lag;
        // 指纹用「已执行位点」：Relay_Master_Log_File|Exec_Master_Log_Pos|gtid_slave_pos，
        // 只在 SQL 线程真正应用了新事件时变化——这正是「主从是否更新」的判据。
        $fingerprint = \sha1(
            (string)($st['Relay_Master_Log_File'] ?? '') . '|'
            . (string)($st['Exec_Master_Log_Pos'] ?? '') . '|'
            . \substr((string)($st['gtid_slave_pos'] ?? ''), -96)
        );
        $out['fingerprint'] = $fingerprint;

        if ($io !== 'Yes' || $sql !== 'Yes') {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'replica_thread_stopped:' . $io . '/' . $sql . ':' . (string)($st['Last_IO_Error'] ?? $st['Last_SQL_Error'] ?? '');

            return $this->recordProbe($site, $out);
        }
        if ($lag > $this->maxLagSeconds()) {
            $out['state'] = 'lagging';
            $out['reason'] = 'lag_' . $lag . 's';
            // 落后超阈值：数据陈旧，暖渲染会拿旧库——按不健康处理。
            $out['healthy'] = false;

            return $this->recordProbe($site, $out);
        }

        $out['state'] = self::STATE_RUNNING;
        $out['healthy'] = true;
        $out['reason'] = 'ok';

        return $this->recordProbe($site, $out);
    }

    /** 探针结果落状态文件（fingerprint/lag 供「主从是否更新」观测与修复判定）。 */
    private function recordProbe(string $site, array $probe): array
    {
        $state = $this->readState($site);
        $state['status'] = (string)$probe['state'];
        $state['last_probe'] = \date('Y-m-d H:i:s');
        $state['last_reason'] = (string)$probe['reason'];
        if (($probe['fingerprint'] ?? '') !== '') {
            $prev = (string)($state['fingerprint'] ?? '');
            $state['fingerprint'] = (string)$probe['fingerprint'];
            $state['advanced'] = $prev !== '' && $prev !== (string)$probe['fingerprint'];
            if ($prev === '') {
                $state['advanced'] = false;
            }
        }
        if (($probe['lag'] ?? -1) >= 0) {
            $state['lag'] = (int)$probe['lag'];
        }
        $this->writeState($site, $state);

        return $probe;
    }

    /** 修复拉起节流：同一 assist 两次 setup 间隔不小于该秒数。 */
    public function shouldSpawnSetup(string $site): bool
    {
        $state = $this->readState($site);
        $last = (int)\strtotime((string)($state['last_spawn_at'] ?? ''));

        return $last <= 0 || (\time() - $last) >= (int)$this->cfg('setup_respawn_seconds', 600);
    }

    public function markSpawned(string $site): void
    {
        $state = $this->readState($site);
        $state['last_spawn_at'] = \date('Y-m-d H:i:s');
        $state['status'] = self::STATE_PROVISIONING;
        $this->writeState($site, $state);
    }

    // ------------------------------------------------------------------
    // ensure：detached 子进程跑完整建立链（fpc:warm replication --op=setup）
    // ------------------------------------------------------------------

    /**
     * @return array{ok:bool,reason?:string,state?:string}
     */
    public function ensure(int $assistId): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $syncUrl = \rtrim(\trim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL)), '/');
        $token = FpcWarmTokenCipher::unseal($this->bp, (string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET));
        if ($site === '' || $sshTarget === '' || $syncUrl === '' || $token === '') {
            return ['ok' => false, 'reason' => 'assist_incomplete_or_token_unseal_failed'];
        }
        $this->markSpawned($site);
        $inst = $this->instance($site);
        $replUser = $this->replUserForSite($site);

        try {
            // 1) SSH 隧道：本机 127.0.0.1:tunnel_port → 线上 127.0.0.1:3306
            if (!$this->ensureTunnel($sshTarget, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'tunnel_establish_failed']);

                return ['ok' => false, 'reason' => 'tunnel_establish_failed'];
            }
            // 2) 线上状态（sync token 通道）：binlog / 版本 / 库名
            //    HTTP 通道不可达（本机 180xx 隧道掉线/被限流）时 mode=ssh 改走 SSH 只读回读，
            //    不得让主从修复卡在一条会掉线的本地隧道上。
            $remote = $this->remoteStatus($syncUrl, $token, $site, $assist);
            if (empty($remote['ok']) && (string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh') {
                $remote = $this->remoteStatusViaSsh($assist, $syncUrl, $token);
            }
            if (empty($remote['ok'])) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'remote_status:' . (string)($remote['reason'] ?? '')]);

                return ['ok' => false, 'reason' => 'remote_status_failed:' . (string)($remote['reason'] ?? '')];
            }
            $prodDb = \preg_replace('/[^A-Za-z0-9_]/', '', (string)($remote['db_name'] ?? ''));
            if ($prodDb === '') {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'remote_db_name_missing']);

                return ['ok' => false, 'reason' => 'remote_db_name_missing'];
            }
            // 副本库名必须与主库同名：binlog 行事件/语句事件里的库名是生产名，
            // 不加后缀才能直接落到本地同名 schema（实例间以 3307 端口隔离，
            // 不存在与 mysql@8.4 的库名冲突）。加 replicate-rewrite-db 反而更脆。
            $replicaDb = $prodDb;
            $prefix = \preg_replace('/[^A-Za-z0-9_]/', '', (string)($remote['db_prefix'] ?? 'w_')) ?: 'w_';

            // 3) binlog 未开 → 写 cnf + 重启 mariadb（线上 root ssh 通道）
            if ((string)($remote['log_bin'] ?? '') !== 'ON' && (string)($remote['log_bin'] ?? '') !== '1') {
                if (!$this->sshEnableBinlog($sshTarget)) {
                    $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'binlog_enable_failed']);

                    return ['ok' => false, 'reason' => 'binlog_enable_failed'];
                }
                if (!$this->waitRemoteBinlog($syncUrl, $token, $site, 150)) {
                    $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'binlog_restart_timeout']);

                    return ['ok' => false, 'reason' => 'binlog_restart_timeout'];
                }
            }
            // 4) 复制账号（幂等；密码只在首次生成，之后复用 state 里的）
            $state = $this->readState($site);
            $replPass = (string)($state['repl_password'] ?? '');
            if ($replPass === '') {
                $replPass = \bin2hex(\random_bytes(24));
            }
            if (!$this->sshCreateReplUser($sshTarget, $replUser, $replPass)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'repl_user_create_failed']);

                return ['ok' => false, 'reason' => 'repl_user_create_failed'];
            }
            // 5) 本机 MariaDB 实例（一站点一实例；cnf 只过滤本站库）
            if (!$this->ensureLocalMariadb($prodDb, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'local_mariadb_start_failed']);

                return ['ok' => false, 'reason' => 'local_mariadb_start_failed'];
            }
            // 6) 本机渲染账号
            $localPass = (string)($state['local_db_password'] ?? '');
            if ($localPass === '') {
                $localPass = \bin2hex(\random_bytes(24));
            }
            if (!$this->ensureLocalDbUser($replicaDb, $this->localDbUser(), $localPass, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'local_db_user_failed']);

                return ['ok' => false, 'reason' => 'local_db_user_failed'];
            }
            // 7) 从库引导：库不存在 → mysqldump|mysql 整库快照（GTID 坐标随 dump 带）
            $this->writeState($site, \array_merge($state, [
                'status' => self::STATE_BOOTSTRAPPING,
                'tunnel_port' => $inst['tunnel_port'],
                'mariadb_port' => $inst['port'],
                // 同一主库可能有多个本机从库：binlog GC 按此归属取最慢位点。
                'master_ssh' => $sshTarget,
                'prod_db' => $prodDb,
                'replica_db' => $replicaDb,
                'repl_user' => $replUser,
                'repl_password' => $replPass,
                'local_db_user' => $this->localDbUser(),
                'local_db_password' => $localPass,
                'db_prefix' => $prefix,
            ]));
            if (!$this->ensureReplicaDatabase($sshTarget, $prodDb, $replicaDb, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'replica_bootstrap_failed']);

                return ['ok' => false, 'reason' => 'replica_bootstrap_failed'];
            }
            // 8) CHANGE REPLICATION SOURCE + START REPLICA
            if (!$this->configureSlave($replicaDb, $replUser, $replPass, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'slave_configure_failed']);

                return ['ok' => false, 'reason' => 'slave_configure_failed'];
            }
            if (!$this->waitReplicaRunning(90, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'replica_not_running']);

                return ['ok' => false, 'reason' => 'replica_not_running'];
            }
            // 9) env profile 改指本机从库（渲染数据源切到实时复制）
            if (!$this->rewriteEnvProfile($site, $replicaDb, $this->localDbUser(), $localPass, $prefix, $inst)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'env_profile_rewrite_failed']);

                return ['ok' => false, 'reason' => 'env_profile_rewrite_failed'];
            }
            $this->writeState($site, \array_merge($this->readState($site), [
                'status' => self::STATE_RUNNING,
                'last_reason' => 'ok',
            ]));

            return ['ok' => true, 'state' => self::STATE_RUNNING];
        } catch (\Throwable $e) {
            $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'exception:' . $e->getMessage()]);

            return ['ok' => false, 'reason' => 'exception:' . $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------
    // ensure 的子步骤
    // ------------------------------------------------------------------

    private function loadAssist(int $assistId): ?FpcWarmAssist
    {
        try {
            /** @var FpcWarmAssist $assist */
            $assist = ObjectManager::getInstance(FpcWarmAssist::class);
            $assist->reset()->load($assistId);

            return $assist->getId() ? $assist : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function portAlive(string $host, int $port, float $timeout = 2.0): bool
    {
        $errno = 0;
        $errstr = '';
        $fp = @\fsockopen($host, $port, $errno, $errstr, $timeout);
        if ($fp === false) {
            return false;
        }
        \fclose($fp);

        return true;
    }

    /** 隧道：127.0.0.1:tunnel_port → 线上 127.0.0.1:3306（ssh -fN 常驻转发）。 */
    private function ensureTunnel(string $sshTarget, array $inst): bool
    {
        if ($this->portAlive('127.0.0.1', (int)$inst['tunnel_port'])) {
            return true;
        }
        // 隧道连接独立 ControlPath（ControlPersist=yes 常驻），避免共享 mux master 空闲退出连带断隧道。
        // 必须用短路径 /tmp：ControlPath 展开 %C 后有 104 字节上限（macOS sys_get_temp_dir 必超限）。
        $tunnelCtl = '/tmp/weline-fpc-tunnel-%C';
        $cmd = 'ssh -fN -L 127.0.0.1:' . (int)$inst['tunnel_port'] . ':127.0.0.1:3306'
            . ' -o ControlMaster=auto -o ControlPath=' . \escapeshellarg($tunnelCtl) . ' -o ControlPersist=yes'
            . ' -o ExitOnForwardFailure=yes -o ConnectTimeout=15 -o BatchMode=yes'
            . ' -o ServerAliveInterval=30 -o ServerAliveCountMax=3'
            . ' ' . \escapeshellarg($sshTarget) . ' >/dev/null 2>&1 &';
        \exec($cmd);
        for ($i = 0; $i < 15; $i++) {
            \usleep(400000);
            if ($this->portAlive('127.0.0.1', (int)$inst['tunnel_port'])) {
                return true;
            }
        }

        return false;
    }

    /** 线上 replication_status（sync token 通道，只读）。 */
    private function remoteStatus(string $syncUrl, string $token, string $site, ?FpcWarmAssist $assist = null): array
    {
        $url = \rtrim($syncUrl, '/') . '?action=replication_status';
        // 回环 sync 依赖本地 SSH 转发隧道；端口已死时不必等 curl 连接超时，直接交给 SSH 兜底。
        $syncHost = \strtolower((string)(\parse_url($syncUrl, \PHP_URL_HOST) ?: ''));
        $syncPort = (int)(\parse_url($syncUrl, \PHP_URL_PORT) ?: 443);
        if ($assist !== null
            && (string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh'
            && \in_array($syncHost, ['127.0.0.1', 'localhost', '::1'], true)
            && !$this->portAlive($syncHost === 'localhost' ? '127.0.0.1' : $syncHost, $syncPort)
        ) {
            return ['ok' => false, 'reason' => 'sync_tunnel_down'];
        }
        $ch = \curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'reason' => 'curl_init_failed'];
        }
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'User-Agent: WelineFpcWarm/1.0',
        ];
        $targetHost = \parse_url($syncUrl, \PHP_URL_HOST);
        // 回环 sync 走隧道时需要 Host 头指到线上域名（与 probeRemoteBusy 同口径）。
        $originHost = '';
        try {
            $profile = $this->envProfile->read($site);
            $originHost = (string)($profile['origin'] ?? '');
            $originHost = (string)\parse_url($originHost, \PHP_URL_HOST);
        } catch (\Throwable) {
            $originHost = '';
        }
        if ($originHost !== '' && \in_array(\strtolower((string)$targetHost), ['127.0.0.1', 'localhost', '::1'], true)) {
            $headers[] = 'Host: ' . $originHost;
            $headers[] = 'X-Forwarded-Proto: https';
            $headers[] = 'X-Forwarded-Port: 443';
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_HTTPHEADER => $headers,
            // 线上站点负载高时同步端点可达十几秒，30s 会偶发超时。
            \CURLOPT_TIMEOUT => 60,
            \CURLOPT_CONNECTTIMEOUT => 10,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = (string)\curl_exec($ch);
        $status = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
        \curl_close($ch);
        $json = \json_decode($resp, true);
        if (!\is_array($json)) {
            return ['ok' => false, 'reason' => 'http_' . $status];
        }
        if (empty($json['ok'])) {
            return ['ok' => false, 'reason' => (string)($json['error'] ?? 'remote_refused')];
        }

        return $json;
    }

    /**
     * 线上 replication_status 的 SSH 只读兜底：经 ssh_target 在目标机本机读 env + MySQL 变量，
     * 不依赖协助方本地 HTTP 隧道（180xx 掉线时主从修复仍可自愈）。
     *
     * @return array<string,mixed>
     */
    private function remoteStatusViaSsh(FpcWarmAssist $assist, string $syncUrl, string $token): array
    {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'ssh_lane_not_configured'];
        }
        // 优先在目标机回环打同步端点（与 syncGetViaSsh 同口径，拿到的是端点权威结果）；
        // 回环也失败时再退回直接读目标机 env + MySQL 变量。
        $path = (string)(\parse_url($syncUrl, \PHP_URL_PATH) ?: '');
        $originHost = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        if ($path !== '' && \str_starts_with($path, '/') && $originHost !== '') {
            $inner = 'curl -sk --max-time 30'
                . ' -H ' . \escapeshellarg('Host: ' . $originHost)
                . ' -H ' . \escapeshellarg('Authorization: Bearer ' . $token)
                . ' -H ' . \escapeshellarg('Accept: application/json')
                . ' -H ' . \escapeshellarg('User-Agent: WelineFpcWarm/1.0')
                . ' ' . \escapeshellarg('https://127.0.0.1' . $path . '?action=replication_status');
            [$ok, $out] = $this->sshExec($sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline'), 45);
            $json = \json_decode(\trim($out), true);
            if ($ok && \is_array($json) && !empty($json['ok'])) {
                return $json;
            }
        }
        $phpExpr = 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php';
        $script = 'require "app/bootstrap.php";'
            . '$m=(array)Weline\\Framework\\App\\Env::get("db.master",[]);'
            . '$out=["ok"=>true,"log_bin"=>"unknown","server_id"=>0,"gtid_domain_id"=>0,"binlog_format"=>"","version"=>"",'
            . '"db_name"=>(string)($m["database"]??""),"db_prefix"=>(string)($m["prefix"]??"w_"),"mysql_port"=>(int)($m["hostport"]??3306)];'
            . 'if($out["db_name"]===""){echo json_encode($out+["ok"=>false,"error"=>"db_name_missing"]);exit(0);}'
            . 'mysqli_report(MYSQLI_REPORT_OFF);'
            . '$li=@new mysqli((string)($m["hostname"]??"127.0.0.1"),(string)($m["username"]??""),(string)($m["password"]??""),$out["db_name"],(int)($m["hostport"]??3306));'
            . 'if($li->connect_errno!==0){echo json_encode($out+["ok"=>false,"error"=>"db_connect_failed:".$li->connect_error]);exit(0);}'
            . '$r=$li->query("SELECT @@global.log_bin AS log_bin, @@global.server_id AS server_id, @@global.gtid_domain_id AS gtid_domain_id, @@global.binlog_format AS binlog_format, VERSION() AS version");'
            . '$row=$r?$r->fetch_assoc():null;$li->close();'
            . 'if(!is_array($row)){echo json_encode($out+["ok"=>false,"error"=>"vars_query_failed"]);exit(0);}'
            . '$out["log_bin"]=(string)$row["log_bin"];$out["server_id"]=(int)$row["server_id"];'
            . '$out["gtid_domain_id"]=(int)$row["gtid_domain_id"];$out["binlog_format"]=(string)$row["binlog_format"];'
            . '$out["version"]=(string)$row["version"];echo json_encode($out);';
        $inner = $phpExpr . '; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline')
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r ' . \escapeshellarg($script);
        [$ok, $out] = $this->sshExec($sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline'), 60);
        $json = \json_decode(\trim($out), true);
        if ($ok && \is_array($json) && !empty($json['ok'])) {
            return $json;
        }
        $reason = \is_array($json) ? (string)($json['error'] ?? 'ssh_status_refused') : 'ssh_status_failed';

        return ['ok' => false, 'reason' => 'ssh_fallback_' . $reason];
    }

    /** 等线上 binlog 生效（写 cnf+重启后轮询 remoteStatus）。 */
    private function waitRemoteBinlog(string $syncUrl, string $token, string $site, int $timeoutSec): bool
    {
        $deadline = \time() + $timeoutSec;
        while (\time() < $deadline) {
            $st = $this->remoteStatus($syncUrl, $token, $site);
            $lb = (string)($st['log_bin'] ?? '');
            if ($lb === 'ON' || $lb === '1') {
                return true;
            }
            \sleep(3);
        }

        return false;
    }

    /** ssh 执行远程命令，返回 [ok, output]。ServerAlive 让卡死的连接 ~30s 自断，不无限挂住请求。 */
    private function sshExec(string $sshTarget, string $remoteCmd, int $timeout = 60): array
    {
        $cmd = FpcWarmSshLaneService::sshCommandPrefix(15)
            . ' -o ServerAliveInterval=15 -o ServerAliveCountMax=2 '
            . \escapeshellarg($sshTarget)
            . ' ' . \escapeshellarg($remoteCmd) . ' 2>&1';
        $out = [];
        $code = 1;
        \exec($cmd, $out, $code);

        return [$code === 0, \implode("\n", $out)];
    }

    /** 写 99-weline-fpc-replica.cnf 开 binlog（幂等）+ 重启 mariadb。 */
    private function sshEnableBinlog(string $sshTarget): bool
    {
        $cnf = "/etc/mysql/mariadb.conf.d/99-weline-fpc-replica.cnf";
        // base64 传输避免引号/换行歧义；内容含 log_bin 与 3 天 binlog 保留。
        $content = "[mysqld]\nlog_bin = ON\nbinlog_expire_logs_seconds = 259200\n";
        $b64 = \base64_encode($content);
        [$ok1] = $this->sshExec($sshTarget,
            'echo ' . $b64 . ' | base64 -d > ' . $cnf . ' && grep -q "log_bin" ' . $cnf);
        if (!$ok1) {
            return false;
        }
        [$ok2] = $this->sshExec($sshTarget, 'systemctl restart mariadb', 120);

        return $ok2;
    }

    /** 创建复制账号（127.0.0.1 与 localhost 两个 host 通吃隧道来源）。 */
    private function sshCreateReplUser(string $sshTarget, string $user, string $pass): bool
    {
        // CREATE IF NOT EXISTS + ALTER IDENTIFIED BY：幂等且保证口令与 state 一致
        // （仅 CREATE 时已存在账号不会改密，会与 state 里的新密码失配）。
        $sql = "CREATE USER IF NOT EXISTS '{$user}'@'127.0.0.1' IDENTIFIED BY '{$pass}';"
            . "CREATE USER IF NOT EXISTS '{$user}'@'localhost' IDENTIFIED BY '{$pass}';"
            . "ALTER USER '{$user}'@'127.0.0.1' IDENTIFIED BY '{$pass}';"
            . "ALTER USER '{$user}'@'localhost' IDENTIFIED BY '{$pass}';"
            . "GRANT REPLICATION SLAVE ON *.* TO '{$user}'@'127.0.0.1';"
            . "GRANT REPLICATION SLAVE ON *.* TO '{$user}'@'localhost';"
            . 'FLUSH PRIVILEGES;';
        [$ok] = $this->sshExec($sshTarget, 'mysql -e ' . \escapeshellarg($sql), 60);

        return $ok;
    }

    /** 本机 MariaDB 实例：端口不通则初始化 datadir 并拉起 mariadbd（一站点一实例）。 */
    private function ensureLocalMariadb(string $prodDb, array $inst): bool
    {
        if ($this->portAlive('127.0.0.1', (int)$inst['port'])) {
            return true;
        }
        $datadir = (string)$inst['datadir'];
        if (!\is_dir($datadir)) {
            if (!\is_file($this->mariadbInstallDb())) {
                return false;
            }
            // --no-defaults 必须：Homebrew /opt/homebrew/etc/my.cnf 是 mysql@8.4 的
            // 配置（含 mysqlx-* 变量），MariaDB 读到会 unknown variable 中止安装。
            $cmd = \escapeshellarg($this->mariadbInstallDb())
                . ' --no-defaults --datadir=' . \escapeshellarg($datadir)
                . ' --auth-root-authentication-method=normal'
                . ' --skip-test-db >/dev/null 2>&1';
            \exec($cmd, $out, $code);
            if ($code !== 0) {
                return false;
            }
        }
        // cnf 每次重写（幂等）：本实例只过滤本站 prodDb（其它站各有独立实例）。
        $cnf = "[mysqld]\n"
            . 'datadir=' . $datadir . "\n"
            . 'port=' . (int)$inst['port'] . "\n"
            . 'socket=' . (string)$inst['socket'] . "\n"
            . "bind-address=127.0.0.1\n"
            . "skip-name-resolve\n"
            . 'server_id=' . (int)$inst['server_id'] . "\n"
            . 'replicate-wild-do-table=' . $prodDb . ".%\n"
            . 'log-error=' . (string)$inst['error_log'] . "\n"
            . 'pid-file=' . (string)$inst['pid_file'] . "\n"
            . 'innodb_buffer_pool_size=' . (string)$inst['buffer_pool'] . "\n"
            . "max_allowed_packet=512M\n";
        @\file_put_contents((string)$inst['cnf'], $cnf);
        if (!\is_file($this->mariadbBin())) {
            return false;
        }
        $cmd = \escapeshellarg($this->mariadbBin()) . ' --defaults-file=' . \escapeshellarg((string)$inst['cnf'])
            . ' >/dev/null 2>&1 &';
        \exec($cmd);
        for ($i = 0; $i < 60; $i++) {
            \usleep(500000);
            if ($this->portAlive('127.0.0.1', (int)$inst['port'])) {
                return true;
            }
        }

        return false;
    }

    /** 本机从库渲染账号：root@localhost（normal auth）经 socket 创建。 */
    private function ensureLocalDbUser(string $db, string $user, string $pass, array $inst): bool
    {
        $db = \preg_replace('/[^A-Za-z0-9_]/', '', $db);
        $user = \preg_replace('/[^A-Za-z0-9_]/', '', $user);
        if ($db === '' || $user === '') {
            return false;
        }
        $sql = "CREATE USER IF NOT EXISTS '{$user}'@'127.0.0.1' IDENTIFIED BY '{$pass}';"
            . "CREATE USER IF NOT EXISTS '{$user}'@'localhost' IDENTIFIED BY '{$pass}';"
            . "ALTER USER '{$user}'@'127.0.0.1' IDENTIFIED BY '{$pass}';"
            . "ALTER USER '{$user}'@'localhost' IDENTIFIED BY '{$pass}';"
            . "GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'127.0.0.1';"
            . "GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'localhost';"
            // 管理面 TCP 账号：skip-name-resolve 下 127.0.0.1 ≠ localhost，
            // root@localhost 的 socket/本地账号覆盖不到 TCP 管理连接。
            . "CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '';"
            . "GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;"
            . 'FLUSH PRIVILEGES;';
        $cmd = $this->mysqlCli() . ' --socket=' . \escapeshellarg((string)$inst['socket']) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
        $out = [];
        $code = 1;
        \exec($cmd, $out, $code);
        if ($code !== 0) {
            // socket auth 失败时退 TCP root（normal auth 空密码）
            $cmd2 = $this->mysqlCli() . ' -h127.0.0.1 -P' . (int)$inst['port'] . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
            $out2 = [];
            \exec($cmd2, $out2, $code);
        }

        return $code === 0;
    }

    /** 从库不存在 → ssh mysqldump | 本机 mysql 整库快照（GTID 坐标随 dump）。 */
    private function ensureReplicaDatabase(string $sshTarget, string $prodDb, string $replicaDb, array $inst): bool
    {
        $exists = $this->localDbExists($replicaDb, $inst);
        if ($exists === null) {
            return false; // 连不上本机库，无法判断
        }
        if ($exists === true && $this->localDbTableCount($replicaDb, $inst) > 0) {
            return true; // 已有数据的库视为引导完成（dump|import 约 50 分钟，不重跑）
        }
        // 库不存在或空壳（上次中断）→ 走 mysqldump|mysql 全量引导；
        // dump 自带 DROP TABLE IF EXISTS，重复导入幂等。
        // 建库
        $sql = 'CREATE DATABASE IF NOT EXISTS `' . $replicaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci';
        \exec($this->mysqlCli() . ' --socket=' . \escapeshellarg((string)$inst['socket']) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1');
        // dump|import 流式。MariaDB 的 GTID 引导参数是 --gtid --master-data=1
        // （dump 尾部输出 SET GLOBAL gtid_slave_pos='domain-server-seq'，
        // 导入即把从库已执行位点对齐到快照时刻，AUTO_POSITION 从该点续传；
        // --set-gtid-purged 是 MySQL 语法，MariaDB mysqldump 不认）。
        // 两端 stderr 都进 err 文件，失败可查。
        $dumpCmd = 'mysqldump --gtid --master-data=1 --single-transaction --quick --hex-blob'
            . ' --no-tablespaces --default-character-set=utf8mb4 ' . \escapeshellarg($prodDb);
        $importCmd = $this->mysqlCli() . ' --socket=' . \escapeshellarg((string)$inst['socket']) . ' -uroot '
            . \escapeshellarg($replicaDb);
        $errFile = \rtrim($this->bp, '\\/') . '/var/fpc-warm/replication/bootstrap-import.err';
        $pipeline = '( ' . FpcWarmSshLaneService::sshCommandPrefix(15) . ' ' . \escapeshellarg($sshTarget)
            . ' ' . \escapeshellarg($dumpCmd) . ' ) 2>>' . \escapeshellarg($errFile)
            . ' | ' . $importCmd . ' 2>>' . \escapeshellarg($errFile);
        $out = [];
        $code = 1;
        \exec($pipeline, $out, $code);

        return $code === 0 && $this->localDbExists($replicaDb, $inst) === true;
    }

    /** 本机 mariadb 里库是否存在；连不上返回 null。 */
    private function localDbExists(string $db, array $inst): ?bool
    {
        $db = \preg_replace('/[^A-Za-z0-9_]/', '', $db);
        $pdo = $this->replicaRootPdo($inst);
        if ($pdo === null) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([$db]);
            $found = $stmt->fetchColumn();

            return \is_string($found) && $found === $db;
        } catch (\Throwable $e) {
            unset($e);

            return null;
        }
    }

    /** 本机 mariadb 里库的表数量；连不上返回 -1。 */
    private function localDbTableCount(string $db, array $inst): int
    {
        $db = \preg_replace('/[^A-Za-z0-9_]/', '', $db);
        $pdo = $this->replicaRootPdo($inst);
        if ($pdo === null) {
            return -1;
        }
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
            $stmt->execute([$db]);

            return (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            unset($e);

            return -1;
        }
    }

    /** SHOW SLAVE STATUS（本机 mariadb）。走 PDO，不依赖 cron PATH 里的 mysql 客户端。 */
    private function replicaStatus(array $inst): ?array
    {
        $pdo = $this->replicaRootPdo($inst);
        if ($pdo === null) {
            return null;
        }
        try {
            $row = $pdo->query('SHOW SLAVE STATUS')->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            unset($e);

            return null;
        }
        if (!\is_array($row) || $row === []) {
            return [];
        }
        $map = [];
        foreach ($row as $key => $value) {
            $map[(string)$key] = $value === null ? '' : (string)$value;
        }
        try {
            $gtid = $pdo->query('SELECT @@global.gtid_slave_pos')->fetchColumn();
            if ($gtid !== false && $gtid !== null) {
                $map['gtid_slave_pos'] = \trim((string)$gtid);
            }
        } catch (\Throwable $e) {
            unset($e);
        }

        return $map;
    }

    /** CHANGE REPLICATION SOURCE + START REPLICA（GTID auto-position）。 */
    private function configureSlave(string $db, string $user, string $pass, array $inst): bool
    {
        // 库名必须存在才能对其 START REPLICA
        if ($this->localDbExists($db, $inst) !== true) {
            return false;
        }
        // STOP SLAVE 未配置时会报错但不影响后续 CHANGE——单独执行忽略返回码。
        \exec($this->mysqlCli() . ' --socket=' . \escapeshellarg((string)$inst['socket']) . ' -uroot -e "STOP SLAVE" 2>/dev/null');
        // MariaDB 语法（与 MySQL 的 CHANGE REPLICATION SOURCE/AUTO_POSITION 不同）：
        // MASTER_USE_GTID=slave_pos 即 GTID 自动位点；MASTER_SSL=0 因为
        // MariaDB 11.4 复制客户端默认要 SSL 而 MariaDB 10.11 主库未启用。
        $tunnelPort = (int)$inst['tunnel_port'];
        $sql = "CHANGE MASTER TO MASTER_HOST='127.0.0.1',MASTER_PORT={$tunnelPort},"
            . "MASTER_USER='{$user}',MASTER_PASSWORD='{$pass}',MASTER_USE_GTID=slave_pos,MASTER_SSL=0;"
            . "START SLAVE;";
        // CHANGE/START 是服务器级命令，root 经 socket 执行
        $cmd = $this->mysqlCli() . ' --socket=' . \escapeshellarg((string)$inst['socket']) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
        $out = [];
        $code = 1;
        \exec($cmd, $out, $code);
        if ($code !== 0) {
            $cmd = $this->mysqlCli() . ' -h127.0.0.1 -P' . (int)$inst['port'] . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
            $out = [];
            \exec($cmd, $out, $code);
        }

        return $code === 0;
    }

    private function waitReplicaRunning(int $timeoutSec, array $inst): bool
    {
        $deadline = \time() + $timeoutSec;
        while (\time() < $deadline) {
            $st = $this->replicaStatus($inst);
            if ($st !== null && ($st['Slave_IO_Running'] ?? '') === 'Yes' && ($st['Slave_SQL_Running'] ?? '') === 'Yes') {
                return true;
            }
            \sleep(3);
        }

        return false;
    }

    /** env profile 改指本机从库（保留 host/origin/prefix 语义）。 */
    private function rewriteEnvProfile(string $site, string $replicaDb, string $user, string $pass, string $prefix, array $inst): bool
    {
        $profile = $this->envProfile->read($site);
        if ($profile === null) {
            return false;
        }
        $origin = (string)($profile['origin'] ?? '');
        $host = (string)\parse_url($origin, \PHP_URL_HOST);
        if ($host === '') {
            return false;
        }

        return $this->envProfile->write($site, [
            'host' => $host,
            'origin' => $origin,
            'database' => [
                'host' => '127.0.0.1',
                'port' => (int)$inst['port'],
                'name' => $replicaDb,
                'user' => $user,
                'password' => $pass,
                'type' => 'mysql',
                'prefix' => $prefix,
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // binlog 观测与回收（GC）
    //
    // 从库 SQL 线程的 Relay_Master_Log_File 是唯一可安全清理的边界：
    // 该文件之前的 master binlog 已被从库完整执行，删除不影响复制续传。
    // 从库未运行 / 位点未知时一律拒绝 GC，宁可不清理也不破坏主从。
    // ------------------------------------------------------------------

    /** 默认 binlog 自动 GC 阈值：2 GiB。 */
    public const DEFAULT_BINLOG_THRESHOLD_BYTES = 2147483648;

    /** 自动 GC 检查节流（秒）：每次 ssh 往返有成本，不必每分钟都查。 */
    private function binlogGcCheckSeconds(): int
    {
        return (int)$this->cfg('binlog_gc_check_seconds', 300);
    }

    /**
     * 该站点的 binlog 自动 GC 策略（存状态文件 binlog_gc 段）。
     *
     * @return array{enabled:bool,threshold_bytes:int,keep_last_files:int,last_check_at:string,last_gc_at:string,last_gc_bytes:int,last_result:string}
     */
    public function readBinlogPolicy(string $site): array
    {
        $policy = (array)($this->readState($site)['binlog_gc'] ?? []);

        return [
            'enabled' => !empty($policy['enabled']),
            'threshold_bytes' => \max(0, (int)($policy['threshold_bytes'] ?? self::DEFAULT_BINLOG_THRESHOLD_BYTES)),
            // 无论从库位点多新，最后 N 份 binlog 永远保留（默认 3，最少 1）。
            'keep_last_files' => \max(1, (int)($policy['keep_last_files'] ?? 3)),
            'last_check_at' => (string)($policy['last_check_at'] ?? ''),
            'last_gc_at' => (string)($policy['last_gc_at'] ?? ''),
            'last_gc_bytes' => (int)($policy['last_gc_bytes'] ?? 0),
            'last_result' => (string)($policy['last_result'] ?? ''),
        ];
    }

    /** 保存 binlog 自动 GC 策略；阈值下限 64 MiB，避免手滑设成 0 把 binlog 清光。 */
    public function writeBinlogPolicy(string $site, bool $enabled, int $thresholdBytes, int $keepLastFiles = 3): array
    {
        $state = $this->readState($site);
        $policy = (array)($state['binlog_gc'] ?? []);
        $policy['enabled'] = $enabled;
        $policy['threshold_bytes'] = \max(64 * 1024 * 1024, $thresholdBytes);
        $policy['keep_last_files'] = \max(1, \min(50, $keepLastFiles));
        $state['binlog_gc'] = $policy;
        $this->writeState($site, $state);

        return $this->readBinlogPolicy($site);
    }

    /** @return array{ok:bool,reason?:string,policy?:array<string,mixed>} */
    public function saveBinlogPolicy(int $assistId, bool $enabled, int $thresholdBytes, int $keepLastFiles = 3): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);

        return ['ok' => true, 'policy' => $this->writeBinlogPolicy($site, $enabled, $thresholdBytes, $keepLastFiles)];
    }

    /**
     * 线上主库 binlog 清单 + 本机从库已执行位点。
     *
     * @return array{ok:bool,reason:string,total_bytes:int,file_count:int,oldest:string,newest:string,files:list<array{file:string,bytes:int}>,disk_avail_bytes:int,safe_file:string,safe_pos:int,purgeable_bytes:int,lag:int,replica_running:bool}
     */
    public function binlogInfo(string $sshTarget, ?array $inst = null, int $keepLastFiles = 0): array
    {
        $inst ??= $this->instance('default');
        $out = [
            'ok' => false, 'reason' => '', 'total_bytes' => 0, 'file_count' => 0,
            'oldest' => '', 'newest' => '', 'files' => [], 'disk_avail_bytes' => -1,
            'safe_file' => '', 'safe_pos' => 0, 'purgeable_bytes' => 0, 'lag' => -1,
            'replica_running' => false,
        ];
        $sshTarget = \trim($sshTarget);
        if ($sshTarget === '') {
            $out['reason'] = 'ssh_target_missing';

            return $out;
        }
        // 一次 ssh 往返同时取 binlog 清单与数据盘余量（df 失败不影响清单）。
        [$ok, $raw] = $this->sshExec(
            $sshTarget,
            'mysql -N -e ' . \escapeshellarg('SHOW BINARY LOGS')
            . '; echo __DF__; df -B1 /var/lib/mysql 2>/dev/null | tail -1',
            60
        );
        if (!$ok) {
            $out['reason'] = 'ssh_binlog_query_failed';
            $out['detail'] = \substr($raw, 0, 400);

            return $out;
        }
        [$logsPart, $dfPart] = \array_pad(\explode('__DF__', $raw, 2), 2, '');
        $files = [];
        foreach (\preg_split('/\r?\n/', \trim((string)$logsPart)) ?: [] as $line) {
            // mysql -N 输出「文件名<TAB>字节数」；警告行等非数据行直接跳过。
            if (\preg_match('/^(\S+)\t(\d+)/', \trim($line), $m) !== 1) {
                continue;
            }
            $files[] = ['file' => $m[1], 'bytes' => (int)$m[2]];
        }
        if ($files === []) {
            $out['reason'] = 'binlog_list_empty';

            return $out;
        }
        $out['ok'] = true;
        $out['reason'] = 'ok';
        $out['files'] = $files;
        $out['file_count'] = \count($files);
        $out['oldest'] = (string)$files[0]['file'];
        $out['newest'] = (string)$files[\count($files) - 1]['file'];
        foreach ($files as $f) {
            $out['total_bytes'] += (int)$f['bytes'];
        }
        // df -B1 行：Filesystem 1B-blocks Used Available Use% Mounted，取第 4 列 Available。
        $dfCols = \preg_split('/\s+/', \trim((string)$dfPart)) ?: [];
        if (isset($dfCols[3]) && \ctype_digit($dfCols[3])) {
            $out['disk_avail_bytes'] = (int)$dfCols[3];
        }
        // 从库位点：Relay_Master_Log_File 是 SQL 线程正在执行的 master 文件。
        // 同一主库可能有多个本机从库（每站一实例）：GC 边界必须取最慢者；
        // 任何一个从库位点未知（未运行/不在清单内）都拒绝 GC。
        $names = \array_column($files, 'file');
        $minIdx = \count($files);
        $allKnown = true;
        $positions = [];
        foreach ($this->replicaInstancesForMaster($sshTarget, $inst) as $i => $one) {
            $st = $this->replicaStatus($one);
            if ($st === null || $st === []) {
                $allKnown = false;
                break;
            }
            $sibSafe = (string)($st['Relay_Master_Log_File'] ?? '');
            $sibPos = (int)($st['Exec_Master_Log_Pos'] ?? 0);
            $idx = $sibSafe !== '' ? \array_search($sibSafe, $names, true) : false;
            if ($idx === false) {
                $allKnown = false;
                break;
            }
            $positions[] = $sibSafe . ':' . $sibPos;
            $minIdx = \min($minIdx, (int)$idx);
            if ($i === 0) {
                $out['own_safe_file'] = $sibSafe;
                $out['own_safe_pos'] = $sibPos;
                $out['lag'] = (int)($st['Seconds_Behind_Master'] ?? $st['Seconds_Behind_Source'] ?? -1);
                $out['replica_running'] = ($st['Slave_IO_Running'] ?? '') === 'Yes'
                    && ($st['Slave_SQL_Running'] ?? '') === 'Yes';
            }
        }
        $out['replica_positions'] = $positions;
        $out['keep_last_files'] = \max(0, $keepLastFiles);
        if ($allKnown && $positions !== []) {
            $out['replica_safe_file'] = (string)$names[$minIdx];
            // 保留最后 N 份：有效边界取「最慢从库位点」与「保留窗口起点」的更早者。
            $boundary = \min($minIdx, \max(0, \count($files) - \max(0, $keepLastFiles)));
            $out['safe_file'] = (string)$names[$boundary];
            $out['safe_pos'] = (int)$out['own_safe_pos'];
            for ($i = 0; $i < $boundary; $i++) {
                $out['purgeable_bytes'] += (int)$files[$i]['bytes'];
            }
        }

        return $out;
    }

    /**
     * 同一主库（同一 ssh 目标）下的本机从库实例：当前实例排第一，其余按状态文件补上。
     * master_ssh 由 ensure() 写入状态文件；没有记录的老状态不参与（宁可不清理）。
     *
     * @return list<array<string,mixed>>
     */
    private function replicaInstancesForMaster(string $sshTarget, array $current): array
    {
        $instances = [$current];
        $seen = [(string)($current['socket'] ?? '') => true];
        foreach ((array)\glob($this->stateDir() . '/*.json') as $file) {
            $data = \json_decode((string)@\file_get_contents((string)$file), true);
            if (!\is_array($data) || (string)($data['master_ssh'] ?? '') !== $sshTarget) {
                continue;
            }
            $saved = (array)($data['instance'] ?? []);
            if (!isset($saved['port'], $saved['socket'])) {
                continue;
            }
            $one = $this->normalizeInstance($saved);
            if (isset($seen[(string)$one['socket']])) {
                continue;
            }
            $seen[(string)$one['socket']] = true;
            $instances[] = $one;
        }

        return $instances;
    }

    /**
     * 计算可安全清理的 binlog 字节数：safeFile 之前的文件都已被从库执行完。
     * safeFile 不在清单内（从库未运行 / 位点未知 / 清单已被清过）时返回 0 且 safe=false，
     * 调用方必须拒绝 GC，不得猜测。
     *
     * @param list<array{file:string,bytes:int}> $files
     * @return array{bytes:int,safe:bool}
     */
    public static function purgeableBytes(array $files, string $safeFile, int $keepLastFiles = 0): array
    {
        if ($safeFile === '') {
            return ['bytes' => 0, 'safe' => false];
        }
        $safeIdx = null;
        $bytes = 0;
        $before = [];
        foreach ($files as $i => $f) {
            $before[$i] = $bytes;
            if ((string)($f['file'] ?? '') === $safeFile) {
                $safeIdx = $i;
            }
            $bytes += (int)($f['bytes'] ?? 0);
        }
        if ($safeIdx === null) {
            return ['bytes' => 0, 'safe' => false];
        }
        // 保留最后 N 份：边界取「从库位点」与「保留窗口起点」的更早者。
        $boundary = \min($safeIdx, \max(0, \count($files) - \max(0, $keepLastFiles)));
        $purgeable = 0;
        for ($i = 0; $i < $boundary; $i++) {
            $purgeable += (int)($files[$i]['bytes'] ?? 0);
        }

        return ['bytes' => $purgeable, 'safe' => true];
    }

    /**
     * 手动 GC：只清「从库已执行完」的 binlog 文件，绝不动从库正在执行的文件及更新的文件。
     *
     * @return array{ok:bool,reason?:string,purged_bytes?:int,before_bytes?:int,after_bytes?:int,kept_from?:string,detail?:string}
     */
    public function purgeBinlogs(string $sshTarget, ?array $inst = null, int $keepLastFiles = 0): array
    {
        $info = $this->binlogInfo($sshTarget, $inst, $keepLastFiles);
        if (empty($info['ok'])) {
            return ['ok' => false, 'reason' => (string)$info['reason']];
        }
        $safe = (string)$info['safe_file'];
        if (!self::purgeableBytes((array)$info['files'], $safe, $keepLastFiles)['safe']) {
            return ['ok' => false, 'reason' => 'replica_position_unknown'];
        }
        if ((int)$info['purgeable_bytes'] <= 0) {
            return [
                'ok' => true, 'reason' => 'nothing_to_purge', 'purged_bytes' => 0,
                'before_bytes' => (int)$info['total_bytes'], 'after_bytes' => (int)$info['total_bytes'],
                'kept_from' => $safe,
            ];
        }
        $safeSql = \preg_replace('/[^A-Za-z0-9._-]/', '', $safe) ?: '';
        if ($safeSql === '') {
            return ['ok' => false, 'reason' => 'invalid_safe_file'];
        }
        // PURGE BINARY LOGS TO x：删除 x 之前的所有文件，保留 x 及之后（含活动文件）。
        [$ok, $raw] = $this->sshExec($sshTarget, 'mysql -e ' . \escapeshellarg("PURGE BINARY LOGS TO '{$safeSql}'"), 120);
        if (!$ok) {
            return ['ok' => false, 'reason' => 'purge_failed', 'detail' => \substr($raw, 0, 400)];
        }
        $after = $this->binlogInfo($sshTarget, $inst);

        return [
            'ok' => true,
            'purged_bytes' => \max(0, (int)$info['total_bytes'] - (int)$after['total_bytes']),
            'before_bytes' => (int)$info['total_bytes'],
            'after_bytes' => (int)$after['total_bytes'],
            'kept_from' => $safeSql,
        ];
    }

    /** 后台「GC binlog」按钮：清理并记状态文件。 */
    public function gcBinlogNow(int $assistId): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $policy = $this->readBinlogPolicy($site);
        $res = $this->purgeBinlogs($sshTarget, $this->instance($site), (int)$policy['keep_last_files']);
        if (!empty($res['ok'])) {
            $state = $this->readState($site);
            $policy = (array)($state['binlog_gc'] ?? []);
            $policy['last_gc_at'] = \date('Y-m-d H:i:s');
            $policy['last_gc_bytes'] = (int)($res['purged_bytes'] ?? 0);
            $policy['last_result'] = (string)($res['reason'] ?? 'ok');
            $state['binlog_gc'] = $policy;
            $this->writeState($site, $state);
        }

        return $res;
    }

    /**
     * 自动 GC：策略开启且 binlog 总占用超过阈值时，按从库已执行位点清理。
     * 由巡检 tick 调用；按 binlog_gc_check_seconds 节流，不做无谓 ssh。
     *
     * @return array{ok:bool,action:string,reason?:string,total_bytes?:int,threshold_bytes?:int,purged_bytes?:int}
     */
    public function maybeAutoGcBinlog(array $assistRow): array
    {
        $site = (string)($assistRow['target_website'] ?? '');
        $sshTarget = \trim((string)($assistRow['ssh_target'] ?? ''));
        if ($site === '' || $sshTarget === '') {
            return ['ok' => true, 'action' => 'none'];
        }
        $policy = $this->readBinlogPolicy($site);
        if (!$policy['enabled']) {
            return ['ok' => true, 'action' => 'disabled'];
        }
        $last = (int)\strtotime($policy['last_check_at']);
        if ($last > 0 && (\time() - $last) < $this->binlogGcCheckSeconds()) {
            return ['ok' => true, 'action' => 'throttled'];
        }
        // 先落检查时间，避免并发 tick 重复 ssh。
        $state = $this->readState($site);
        $gcState = (array)($state['binlog_gc'] ?? []);
        $gcState['last_check_at'] = \date('Y-m-d H:i:s');
        $state['binlog_gc'] = $gcState;
        $this->writeState($site, $state);

        $inst = $this->instance($site);
        $keepLast = (int)$policy['keep_last_files'];
        $info = $this->binlogInfo($sshTarget, $inst, $keepLast);
        if (empty($info['ok'])) {
            return ['ok' => false, 'action' => 'query_failed', 'reason' => (string)$info['reason']];
        }
        if ((int)$info['total_bytes'] < (int)$policy['threshold_bytes']) {
            return [
                'ok' => true, 'action' => 'below_threshold',
                'total_bytes' => (int)$info['total_bytes'], 'threshold_bytes' => (int)$policy['threshold_bytes'],
            ];
        }
        $res = $this->purgeBinlogs($sshTarget, $inst, $keepLast);
        $state = $this->readState($site);
        $gcState = (array)($state['binlog_gc'] ?? []);
        $gcState['last_result'] = (string)($res['reason'] ?? 'ok');
        if (!empty($res['ok'])) {
            $gcState['last_gc_at'] = \date('Y-m-d H:i:s');
            $gcState['last_gc_bytes'] = (int)($res['purged_bytes'] ?? 0);
        }
        $state['binlog_gc'] = $gcState;
        $this->writeState($site, $state);
        $action = !empty($res['ok'])
            ? (($res['reason'] ?? '') === 'nothing_to_purge' ? 'nothing_to_purge' : 'purged')
            : 'purge_failed';

        return $res + ['action' => $action];
    }

    /**
     * 后台「主从 / binlog」面板：状态 + binlog 清单 + 策略一次取回。
     *
     * @return array<string,mixed>
     */
    public function panel(int $assistId, bool $refreshBinlog = true): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $row = ['target_website' => $site, 'ssh_target' => $sshTarget];
        $managed = $this->isManaged($row);
        $probe = $managed
            ? $this->probe($row)
            : ['managed' => false, 'healthy' => false, 'state' => 'unmanaged', 'reason' => 'ssh_target_or_local_db_missing', 'lag' => -1, 'fingerprint' => ''];
        $state = $this->readState($site);
        $policy = $this->readBinlogPolicy($site);

        return [
            'ok' => true,
            'assist_id' => $assistId,
            'site' => $site,
            'ssh_target' => $sshTarget,
            'managed' => $managed,
            'probe' => $probe,
            'state' => [
                'status' => (string)($state['status'] ?? ''),
                'last_probe' => (string)($state['last_probe'] ?? ''),
                'last_reason' => (string)($state['last_reason'] ?? ''),
                'lag' => (int)($state['lag'] ?? -1),
                'advanced' => !empty($state['advanced']),
            ],
            'policy' => $policy,
            'binlog' => $refreshBinlog
                ? $this->binlogInfo($sshTarget, $this->instance($site), (int)$policy['keep_last_files'])
                : ['ok' => false, 'reason' => 'not_queried'],
        ];
    }

    /**
     * 后台 AJAX：读上次 CLI 写出的面板缓存；刷新走 detached CLI，禁止请求 Fiber 上 ssh/binlog。
     *
     * @return array<string,mixed>
     */
    public function panelForHttp(int $assistId, bool $refresh = true): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $cacheFile = $this->panelCachePath($assistId);
        $cached = $this->readPanelCache($cacheFile);
        $pendingFile = $this->panelPendingPath($assistId);
        $inflight = \is_file($pendingFile) && (\time() - (int)@\filemtime($pendingFile)) < 90;
        if (!$refresh && !$inflight && $cached !== null) {
            return $cached;
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        if ($refresh) {
            if (!$inflight) {
                $dir = \dirname($pendingFile);
                if (!\is_dir($dir)) {
                    @\mkdir($dir, 0775, true);
                }
                @\file_put_contents($pendingFile, (string)\time(), \LOCK_EX);
                $assistSvc = new FpcWarmAssistService($this->bp);
                $spawn = $assistSvc->spawnBackground($assistId, 'replication');
                if (empty($spawn['ok'])) {
                    @\unlink($pendingFile);
                    if ($cached !== null) {
                        $cached['pending'] = false;
                        $cached['refresh_error'] = (string)($spawn['reason'] ?? 'spawn_failed');

                        return $cached;
                    }

                    return ['ok' => false, 'reason' => 'replication_spawn_failed:' . (string)($spawn['reason'] ?? '')];
                }
            }
        } elseif ($cached === null) {
            return [
                'ok' => true,
                'pending' => true,
                'assist_id' => $assistId,
                'site' => $site,
                'ssh_target' => \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET)),
                'managed' => false,
                'probe' => ['managed' => false, 'healthy' => false, 'state' => 'pending', 'reason' => 'cli_refresh', 'lag' => -1, 'fingerprint' => ''],
                'state' => ['status' => '', 'last_probe' => '', 'last_reason' => '', 'lag' => -1, 'advanced' => false],
                'policy' => $this->readBinlogPolicy($site),
                'binlog' => ['ok' => false, 'reason' => 'pending'],
            ];
        }
        $out = $cached ?? [
            'ok' => true,
            'assist_id' => $assistId,
            'site' => $site,
            'ssh_target' => \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET)),
            'managed' => false,
            'probe' => ['managed' => false, 'healthy' => false, 'state' => 'pending', 'reason' => 'cli_refresh', 'lag' => -1, 'fingerprint' => ''],
            'state' => ['status' => '', 'last_probe' => '', 'last_reason' => '', 'lag' => -1, 'advanced' => false],
            'policy' => $this->readBinlogPolicy($site),
            'binlog' => ['ok' => false, 'reason' => 'pending'],
        ];
        $out['pending'] = true;
        $out['ok'] = true;

        return $out;
    }

    /** CLI 刷新面板并落盘，供后台 AJAX 读取。 */
    public function refreshPanelCache(int $assistId): array
    {
        $panel = $this->panel($assistId, true);
        if (empty($panel['ok'])) {
            @\unlink($this->panelPendingPath($assistId));

            return $panel;
        }
        $cacheFile = $this->panelCachePath($assistId);
        $dir = \dirname($cacheFile);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents(
            $cacheFile,
            \json_encode($panel, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            \LOCK_EX
        );
        @\unlink($this->panelPendingPath($assistId));

        return $panel;
    }

    private function panelCachePath(int $assistId): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache'
            . \DIRECTORY_SEPARATOR . 'fpcwarm' . \DIRECTORY_SEPARATOR . 'replication-panel-' . $assistId . '.json';
    }

    private function panelPendingPath(int $assistId): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache'
            . \DIRECTORY_SEPARATOR . 'fpcwarm' . \DIRECTORY_SEPARATOR . 'replication-panel-' . $assistId . '.pending';
    }

    /** @return array<string,mixed>|null */
    private function readPanelCache(string $cacheFile): ?array
    {
        if (!\is_file($cacheFile)) {
            return null;
        }
        $cached = \json_decode((string)@\file_get_contents($cacheFile), true);

        return \is_array($cached) && !empty($cached['ok']) ? $cached : null;
    }

    /** CLI 状态输出用。 */
    public function status(int $assistId): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        // 口令绝不出现在 CLI 输出/日志：状态文件里的密文只给后台自己用。
        $state = $this->readState($site);
        foreach (['repl_password', 'local_db_password'] as $secret) {
            if (isset($state[$secret])) {
                $state[$secret] = '***';
            }
        }
        $row = [
            'assist_id' => $assistId,
            'target_website' => $site,
            'managed' => $this->isManaged([
                'target_website' => $site,
                'ssh_target' => (string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET),
            ]),
            'state' => $state,
        ];
        if ($row['managed']) {
            $row['probe'] = $this->probe([
                'target_website' => $site,
                'ssh_target' => (string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET),
            ]);
        }

        return ['ok' => true] + $row;
    }
}
