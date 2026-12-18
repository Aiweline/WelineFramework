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
        return Env::get('wls.fpc_warm.replica.' . $key, $default);
    }

    private function tunnelPort(): int
    {
        return (int)$this->cfg('tunnel_port', 13306);
    }

    private function mariadbPort(): int
    {
        return (int)$this->cfg('mariadb_port', 3307);
    }

    private function replUser(): string
    {
        return (string)$this->cfg('repl_user', 'weline_fpc_repl');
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

    private function mariadbCnf(): string
    {
        return (string)$this->cfg('mariadb_cnf', '/opt/homebrew/etc/weline-fpc-replica.cnf');
    }

    private function mariadbDatadir(): string
    {
        return (string)$this->cfg('mariadb_datadir', '/opt/homebrew/var/weline-fpc-replica');
    }

    private function mariadbSocket(): string
    {
        return (string)$this->cfg('mariadb_socket', '/tmp/weline-fpc-replica.sock');
    }

    private function maxLagSeconds(): int
    {
        return (int)$this->cfg('max_lag_seconds', 300);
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

        // 隧道端口不通 → 从库必然断流，直接判 broken 走修复。
        if (!$this->portAlive('127.0.0.1', $this->tunnelPort())) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'tunnel_down';

            return $this->recordProbe($site, $out);
        }
        // 本机 mariadb 不在 → broken。
        if (!$this->portAlive('127.0.0.1', $this->mariadbPort())) {
            $out['state'] = self::STATE_ERROR;
            $out['reason'] = 'mariadb_down';

            return $this->recordProbe($site, $out);
        }

        $st = $this->replicaStatus();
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

        try {
            // 1) SSH 隧道：本机 127.0.0.1:tunnel_port → 线上 127.0.0.1:3306
            if (!$this->ensureTunnel($sshTarget)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'tunnel_establish_failed']);

                return ['ok' => false, 'reason' => 'tunnel_establish_failed'];
            }
            // 2) 线上状态（sync token 通道）：binlog / 版本 / 库名
            $remote = $this->remoteStatus($syncUrl, $token, $site);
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
            if (!$this->sshCreateReplUser($sshTarget, $this->replUser(), $replPass)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'repl_user_create_failed']);

                return ['ok' => false, 'reason' => 'repl_user_create_failed'];
            }
            // 5) 本机 MariaDB 实例（cnf 需带库过滤，故传 prodDb）
            if (!$this->ensureLocalMariadb($prodDb)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'local_mariadb_start_failed']);

                return ['ok' => false, 'reason' => 'local_mariadb_start_failed'];
            }
            // 6) 本机渲染账号
            $localPass = (string)($state['local_db_password'] ?? '');
            if ($localPass === '') {
                $localPass = \bin2hex(\random_bytes(24));
            }
            if (!$this->ensureLocalDbUser($replicaDb, $this->localDbUser(), $localPass)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'local_db_user_failed']);

                return ['ok' => false, 'reason' => 'local_db_user_failed'];
            }
            // 7) 从库引导：库不存在 → mysqldump|mysql 整库快照（GTID 坐标随 dump 带）
            $this->writeState($site, \array_merge($state, [
                'status' => self::STATE_BOOTSTRAPPING,
                'tunnel_port' => $this->tunnelPort(),
                'mariadb_port' => $this->mariadbPort(),
                'prod_db' => $prodDb,
                'replica_db' => $replicaDb,
                'repl_user' => $this->replUser(),
                'repl_password' => $replPass,
                'local_db_user' => $this->localDbUser(),
                'local_db_password' => $localPass,
                'db_prefix' => $prefix,
            ]));
            if (!$this->ensureReplicaDatabase($sshTarget, $prodDb, $replicaDb)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'replica_bootstrap_failed']);

                return ['ok' => false, 'reason' => 'replica_bootstrap_failed'];
            }
            // 8) CHANGE REPLICATION SOURCE + START REPLICA
            if (!$this->configureSlave($replicaDb, $this->replUser(), $replPass)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'slave_configure_failed']);

                return ['ok' => false, 'reason' => 'slave_configure_failed'];
            }
            if (!$this->waitReplicaRunning(90)) {
                $this->writeState($site, ['status' => self::STATE_ERROR, 'last_reason' => 'replica_not_running']);

                return ['ok' => false, 'reason' => 'replica_not_running'];
            }
            // 9) env profile 改指本机从库（渲染数据源切到实时复制）
            if (!$this->rewriteEnvProfile($site, $replicaDb, $this->localDbUser(), $localPass, $prefix)) {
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
    private function ensureTunnel(string $sshTarget): bool
    {
        if ($this->portAlive('127.0.0.1', $this->tunnelPort())) {
            return true;
        }
        $cmd = 'ssh -fN -L 127.0.0.1:' . $this->tunnelPort() . ':127.0.0.1:3306'
            . ' -o ExitOnForwardFailure=yes -o ConnectTimeout=15 -o BatchMode=yes'
            . ' -o ServerAliveInterval=30 -o ServerAliveCountMax=3'
            . ' ' . \escapeshellarg($sshTarget) . ' >/dev/null 2>&1 &';
        \exec($cmd);
        for ($i = 0; $i < 15; $i++) {
            \usleep(400000);
            if ($this->portAlive('127.0.0.1', $this->tunnelPort())) {
                return true;
            }
        }

        return false;
    }

    /** 线上 replication_status（sync token 通道，只读）。 */
    private function remoteStatus(string $syncUrl, string $token, string $site): array
    {
        $url = \rtrim($syncUrl, '/') . '?action=replication_status';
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
            \CURLOPT_TIMEOUT => 30,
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

    /** ssh 执行远程命令，返回 [ok, output]。 */
    private function sshExec(string $sshTarget, string $remoteCmd, int $timeout = 60): array
    {
        $cmd = 'ssh -o ConnectTimeout=15 -o BatchMode=yes ' . \escapeshellarg($sshTarget)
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

    /** 本机 MariaDB 实例：端口不通则初始化 datadir 并拉起 mariadbd。 */
    private function ensureLocalMariadb(string $prodDb): bool
    {
        if ($this->portAlive('127.0.0.1', $this->mariadbPort())) {
            return true;
        }
        $datadir = $this->mariadbDatadir();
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
        // cnf 每次重写（幂等）：replicate-wild-do-table 必须随 prodDb 更新，
        // 同实例 mysqld 的 binlog 含同机其它库的写入，过滤是必需不是可选。
        $cnf = "[mysqld]\n"
            . 'datadir=' . $datadir . "\n"
            . 'port=' . $this->mariadbPort() . "\n"
            . 'socket=' . $this->mariadbSocket() . "\n"
            . "bind-address=127.0.0.1\n"
            . "skip-name-resolve\n"
            . 'server_id=2\n'
            . 'replicate-wild-do-table=' . $prodDb . ".%\n"
            . 'log-error=' . \rtrim($this->bp, '\\/') . '/var/fpc-warm/replication/mariadb-error.log' . "\n"
            . 'pid-file=' . \rtrim($this->bp, '\\/') . '/var/fpc-warm/replication/mariadb.pid' . "\n"
            . "innodb_buffer_pool_size=512M\n"
            . "max_allowed_packet=512M\n";
        @\file_put_contents($this->mariadbCnf(), $cnf);
        if (!\is_file($this->mariadbBin())) {
            return false;
        }
        $cmd = \escapeshellarg($this->mariadbBin()) . ' --defaults-file=' . \escapeshellarg($this->mariadbCnf())
            . ' >/dev/null 2>&1 &';
        \exec($cmd);
        for ($i = 0; $i < 30; $i++) {
            \usleep(500000);
            if ($this->portAlive('127.0.0.1', $this->mariadbPort())) {
                return true;
            }
        }

        return false;
    }

    /** 本机从库渲染账号：root@localhost（normal auth）经 socket 创建。 */
    private function ensureLocalDbUser(string $db, string $user, string $pass): bool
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
        $cmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
        $out = [];
        $code = 1;
        \exec($cmd, $out, $code);
        if ($code !== 0) {
            // socket auth 失败时退 TCP root（normal auth 空密码）
            $cmd2 = 'mysql -h127.0.0.1 -P' . $this->mariadbPort() . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
            $out2 = [];
            \exec($cmd2, $out2, $code);
        }

        return $code === 0;
    }

    /** 从库不存在 → ssh mysqldump | 本机 mysql 整库快照（GTID 坐标随 dump）。 */
    private function ensureReplicaDatabase(string $sshTarget, string $prodDb, string $replicaDb): bool
    {
        $exists = $this->localDbExists($replicaDb);
        if ($exists === null) {
            return false; // 连不上本机库，无法判断
        }
        if ($exists === true && $this->localDbTableCount($replicaDb) > 0) {
            return true; // 已有数据的库视为引导完成（dump|import 约 50 分钟，不重跑）
        }
        // 库不存在或空壳（上次中断）→ 走 mysqldump|mysql 全量引导；
        // dump 自带 DROP TABLE IF EXISTS，重复导入幂等。
        // 建库
        $sql = 'CREATE DATABASE IF NOT EXISTS `' . $replicaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci';
        \exec('mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1');
        // dump|import 流式。MariaDB 的 GTID 引导参数是 --gtid --master-data=1
        // （dump 尾部输出 SET GLOBAL gtid_slave_pos='domain-server-seq'，
        // 导入即把从库已执行位点对齐到快照时刻，AUTO_POSITION 从该点续传；
        // --set-gtid-purged 是 MySQL 语法，MariaDB mysqldump 不认）。
        // 两端 stderr 都进 err 文件，失败可查。
        $dumpCmd = 'mysqldump --gtid --master-data=1 --single-transaction --quick --hex-blob'
            . ' --no-tablespaces --default-character-set=utf8mb4 ' . \escapeshellarg($prodDb);
        $importCmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot '
            . \escapeshellarg($replicaDb);
        $errFile = \rtrim($this->bp, '\\/') . '/var/fpc-warm/replication/bootstrap-import.err';
        $pipeline = '( ssh -o ConnectTimeout=15 -o BatchMode=yes ' . \escapeshellarg($sshTarget)
            . ' ' . \escapeshellarg($dumpCmd) . ' ) 2>>' . \escapeshellarg($errFile)
            . ' | ' . $importCmd . ' 2>>' . \escapeshellarg($errFile);
        $out = [];
        $code = 1;
        \exec($pipeline, $out, $code);

        return $code === 0 && $this->localDbExists($replicaDb) === true;
    }

    /** 本机 mariadb 里库是否存在；连不上返回 null。 */
    private function localDbExists(string $db): ?bool
    {
        $db = \preg_replace('/[^A-Za-z0-9_]/', '', $db);
        $cmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -N -e '
            . \escapeshellarg("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{$db}'") . ' 2>/dev/null';
        $out = [];
        \exec($cmd, $out, $code);
        if ($code !== 0) {
            // socket 不行试 TCP
            $cmd = 'mysql -h127.0.0.1 -P' . $this->mariadbPort() . ' -uroot -N -e '
                . \escapeshellarg("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{$db}'") . ' 2>/dev/null';
            $out = [];
            \exec($cmd, $out, $code);
            if ($code !== 0) {
                return null;
            }
        }

        return \in_array($db, \array_map('trim', $out), true);
    }

    /** 本机 mariadb 里库的表数量；连不上返回 -1。 */
    private function localDbTableCount(string $db): int
    {
        $db = \preg_replace('/[^A-Za-z0-9_]/', '', $db);
        $cmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -N -e '
            . \escapeshellarg("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{$db}'") . ' 2>/dev/null';
        $out = [];
        \exec($cmd, $out, $code);
        if ($code !== 0 || !isset($out[0])) {
            $cmd = 'mysql -h127.0.0.1 -P' . $this->mariadbPort() . ' -uroot -N -e '
                . \escapeshellarg("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{$db}'") . ' 2>/dev/null';
            $out = [];
            \exec($cmd, $out, $code);
            if ($code !== 0 || !isset($out[0])) {
                return -1;
            }
        }

        return (int)\trim((string)$out[0]);
    }

    /** SHOW SLAVE STATUS（本机 mariadb，socket 优先）。 */
    private function replicaStatus(): ?array
    {
        // 注意不能带 -N：-N 会让 \G 只输出值不带字段名，解析会拿到空 map。
        $cmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket())
            . ' -uroot -e "SHOW SLAVE STATUS\\G" 2>/dev/null';
        $out = [];
        \exec($cmd, $out, $code);
        if ($code !== 0 || $out === []) {
            $cmd = 'mysql -h127.0.0.1 -P' . $this->mariadbPort() . ' -uroot -e "SHOW SLAVE STATUS\\G" 2>/dev/null';
            $out = [];
            \exec($cmd, $out, $code);
            if ($code !== 0) {
                return null;
            }
        }
        $map = [];
        foreach ($out as $line) {
            if (\preg_match('/^([A-Za-z_]+):\s*(.*)$/', \trim($line), $m) === 1) {
                $map[$m[1]] = \trim($m[2]);
            }
        }
        if ($map === []) {
            return $map;
        }
        // SHOW SLAVE STATUS 不含已执行 GTID 位点，单独取全局变量补进指纹。
        $gtidCmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket())
            . ' -uroot -N -e "SELECT @@global.gtid_slave_pos" 2>/dev/null';
        $gtidOut = [];
        \exec($gtidCmd, $gtidOut, $gtidCode);
        if ($gtidCode === 0 && isset($gtidOut[0])) {
            $map['gtid_slave_pos'] = \trim((string)$gtidOut[0]);
        }

        return $map;
    }

    /** CHANGE REPLICATION SOURCE + START REPLICA（GTID auto-position）。 */
    private function configureSlave(string $db, string $user, string $pass): bool
    {
        // 库名必须存在才能对其 START REPLICA
        if ($this->localDbExists($db) !== true) {
            return false;
        }
        // STOP SLAVE 未配置时会报错但不影响后续 CHANGE——单独执行忽略返回码。
        \exec('mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -e "STOP SLAVE" 2>/dev/null');
        // MariaDB 语法（与 MySQL 的 CHANGE REPLICATION SOURCE/AUTO_POSITION 不同）：
        // MASTER_USE_GTID=slave_pos 即 GTID 自动位点；MASTER_SSL=0 因为
        // MariaDB 11.4 复制客户端默认要 SSL 而 MariaDB 10.11 主库未启用。
        $sql = "CHANGE MASTER TO MASTER_HOST='127.0.0.1',MASTER_PORT={$this->tunnelPort()},"
            . "MASTER_USER='{$user}',MASTER_PASSWORD='{$pass}',MASTER_USE_GTID=slave_pos,MASTER_SSL=0;"
            . "START SLAVE;";
        // CHANGE/START 是服务器级命令，root 经 socket 执行
        $cmd = 'mysql --socket=' . \escapeshellarg($this->mariadbSocket()) . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
        $out = [];
        $code = 1;
        \exec($cmd, $out, $code);
        if ($code !== 0) {
            $cmd = 'mysql -h127.0.0.1 -P' . $this->mariadbPort() . ' -uroot -e ' . \escapeshellarg($sql) . ' 2>&1';
            $out = [];
            \exec($cmd, $out, $code);
        }

        return $code === 0;
    }

    private function waitReplicaRunning(int $timeoutSec): bool
    {
        $deadline = \time() + $timeoutSec;
        while (\time() < $deadline) {
            $st = $this->replicaStatus();
            if ($st !== null && ($st['Slave_IO_Running'] ?? '') === 'Yes' && ($st['Slave_SQL_Running'] ?? '') === 'Yes') {
                return true;
            }
            \sleep(3);
        }

        return false;
    }

    /** env profile 改指本机从库（保留 host/origin/prefix 语义）。 */
    private function rewriteEnvProfile(string $site, string $replicaDb, string $user, string $pass, string $prefix): bool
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
                'port' => $this->mariadbPort(),
                'name' => $replicaDb,
                'user' => $user,
                'password' => $pass,
                'type' => 'mysql',
                'prefix' => $prefix,
            ],
        ]);
    }

    /** CLI 状态输出用。 */
    public function status(int $assistId): array
    {
        $assist = $this->loadAssist($assistId);
        if ($assist === null) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $row = [
            'assist_id' => $assistId,
            'target_website' => $site,
            'managed' => $this->isManaged([
                'target_website' => $site,
                'ssh_target' => (string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET),
            ]),
            'state' => $this->readState($site),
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
