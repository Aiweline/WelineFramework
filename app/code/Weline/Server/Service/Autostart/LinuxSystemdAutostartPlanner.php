<?php

declare(strict_types=1);

namespace Weline\Server\Service\Autostart;

/**
 * Plans Linux systemd oneshot + health timer units for a WLS project instance.
 */
final class LinuxSystemdAutostartPlanner
{
    /**
     * 生成物语义版本：改脚本/单元内容时必须 +1。
     * 指纹（写进 unit 的 marker）只覆盖输入参数，不含生成物正文，
     * 不加版本号会导致「生成器修好了但生产永远 already_installed」。
     *
     * v5：edge_adapter=nginx 时 health 脚本追加边缘探针。nginx 死了只重启 nginx，
     *     不再让「WLS 活着、nginx 死了」的场景变成 521 长夜（2026-11-26 长安汉服事故）。
     * v7：health 脚本加启动宽限期（activating 永不重启；active 且距 ExecMainStart
     *     < STARTUP_GRACE_SEC 不重启），cooldown 覆盖所有 heal 路径，并在等待
     *     systemctl restart/start 完成期间持有 health 锁，避免启动未完成时叠加重启
     *     形成重启风暴（2027-01-02 长安汉服 521 / 3040 次重启事故）。
     */
    public const GENERATOR_VERSION = 7;

    public const MARKER = 'X-Weline-Wls-Autostart';
    public const MARKER_VALUE = '1';
    public const FINGERPRINT_HEADER = 'X-Weline-Wls-Autostart-Fingerprint';

    /**
     * @param array{
     *   project_root:string,
     *   php_binary:string,
     *   run_user:string,
     *   instance:string,
     *   project_hash:string,
     *   worker_count:int,
     *   worker_memory_limit:string,
     *   php_memory_limit:string,
     *   use_dispatcher:bool,
     *   cli_memory_flag:string
     * } $spec
     * @return array{
     *   unit_basename:string,
     *   service_unit:string,
     *   health_service_unit:string,
     *   health_timer_unit:string,
     *   script_path:string,
     *   health_script_path:string,
     *   fingerprint:string,
     *   service_body:string,
     *   health_service_body:string,
     *   health_timer_body:string,
     *   script_body:string,
     *   health_script_body:string
     * }
     */
    public function plan(array $spec): array
    {
        $projectRoot = $this->requireAbsolutePath((string)$spec['project_root'], 'project_root');
        $phpBinary = $this->requireAbsolutePath((string)$spec['php_binary'], 'php_binary');
        $runUser = $this->requireSafeName((string)$spec['run_user'], 'run_user');
        $instance = $this->requireSafeName((string)$spec['instance'], 'instance');
        $hash = \strtolower(\preg_replace('/[^a-f0-9]/i', '', (string)$spec['project_hash']) ?? '');
        if (\strlen($hash) < 8) {
            throw new \InvalidArgumentException('project_hash must contain at least 8 hex chars.');
        }
        $shortHash = \substr($hash, 0, 8);
        $workerCount = \max(1, (int)$spec['worker_count']);
        $workerMemoryLimit = $this->requireMemoryLimit((string)$spec['worker_memory_limit']);
        $phpMemoryLimit = $this->requireMemoryLimit((string)$spec['php_memory_limit']);
        $useDispatcher = (bool)$spec['use_dispatcher'];
        $healthPort = (int)($spec['health_port'] ?? 0);
        if ($healthPort < 1 || $healthPort > 65535) {
            throw new \InvalidArgumentException(
                'health_port must be the resolved WLS listen port (1-65535); refusing to generate a health check for a dead port.'
            );
        }
        // 边缘（托管 Nginx）探针参数：仅当 edge_adapter=nginx 时有意义。
        // 缺省不写进 fingerprint——没接边缘的实例不应该因为缺这几个键而变指纹。
        $edgeAdapter = \strtolower(\trim((string)($spec['edge_adapter'] ?? '')));
        $edgePublicHost = \trim((string)($spec['edge_public_host'] ?? ''));
        $edgeHttpPort = (int)($spec['edge_http_port'] ?? 80);
        $edgeHttpsPort = (int)($spec['edge_https_port'] ?? 443);
        $edgeEnabled = $edgeAdapter === 'nginx' && $edgePublicHost !== '';
        $unitBasename = 'weline-wls-p' . $shortHash . '-' . $instance;
        $scriptPath = '/usr/local/sbin/' . $unitBasename . '.sh';
        $healthScriptPath = '/usr/local/sbin/' . $unitBasename . '-health.sh';
        $fingerprintInput = [
            $projectRoot,
            $phpBinary,
            $runUser,
            $instance,
            (string)$workerCount,
            $workerMemoryLimit,
            $phpMemoryLimit,
            $useDispatcher ? '1' : '0',
            (string)self::GENERATOR_VERSION,
            (string)$healthPort,
            $scriptPath,
            $healthScriptPath,
            self::MARKER_VALUE,
        ];
        if ($edgePublicHost !== '') {
            $fingerprintInput[] = 'probe_host=' . $edgePublicHost;
        }
        if ($edgeEnabled) {
            $fingerprintInput[] = 'edge=' . $edgeAdapter;
            $fingerprintInput[] = 'edge_host=' . $edgePublicHost;
            $fingerprintInput[] = 'edge_http=' . $edgeHttpPort;
            $fingerprintInput[] = 'edge_https=' . $edgeHttpsPort;
        }
        $fingerprint = \hash('sha256', \implode("\n", $fingerprintInput));

        // -n/--no-wait 只属于 server:reload；server:start 传它没有语义（且会误导运维以为已就绪）。
        $startArgs = ['server:start', $instance];
        if ($useDispatcher) {
            $startArgs[] = '--dispatcher';
        }
        $startArgs[] = '-c';
        $startArgs[] = (string)$workerCount;
        $startArgs[] = '--worker-memory-limit=' . $workerMemoryLimit;

        $scriptBody = $this->buildStartScript(
            $projectRoot,
            $phpBinary,
            $runUser,
            $instance,
            $phpMemoryLimit,
            $startArgs,
        );
        $healthScriptBody = $this->buildHealthScript(
            $scriptPath,
            $projectRoot,
            $healthPort,
            $unitBasename . '.service',
            $edgeEnabled ? [
                'public_host' => $edgePublicHost,
                'http_port' => $edgeHttpPort,
                'https_port' => $edgeHttpsPort,
                'instance' => $instance,
                'php_binary' => $phpBinary,
                'run_user' => $runUser,
            ] : null,
            $edgePublicHost,
        );

        $serviceBody = <<<UNIT
[Unit]
Description=Weline WLS autostart ({$unitBasename})
After=network-online.target
Wants=network-online.target
{$this->markerHeaders($fingerprint)}

[Service]
Type=oneshot
RemainAfterExit=yes
KillMode=process
TimeoutStartSec=600
ExecStart={$scriptPath} start
ExecStop={$scriptPath} stop

[Install]
WantedBy=multi-user.target
UNIT;

        $healthServiceBody = <<<UNIT
[Unit]
Description=Weline WLS health check ({$unitBasename})
After=network-online.target {$unitBasename}.service
Wants=network-online.target
{$this->markerHeaders($fingerprint)}

[Service]
Type=oneshot
KillMode=process
# 脚本在 heal 时 exec systemctl restart 并等其完成（WLS TimeoutStartSec=600）；
# 默认 90s 会先杀掉等待中的 systemctl，必须给足超过 600s 的启动超时。
TimeoutStartSec=660
ExecStart={$healthScriptPath}
UNIT;

        $healthTimerBody = <<<UNIT
[Unit]
Description=Weline WLS health timer ({$unitBasename})
{$this->markerHeaders($fingerprint)}

[Timer]
OnBootSec=45s
OnUnitActiveSec=60s
AccuracySec=10s
Unit={$unitBasename}-health.service

[Install]
WantedBy=timers.target
UNIT;

        return [
            'unit_basename' => $unitBasename,
            'service_unit' => $unitBasename . '.service',
            'health_service_unit' => $unitBasename . '-health.service',
            'health_timer_unit' => $unitBasename . '-health.timer',
            'script_path' => $scriptPath,
            'health_script_path' => $healthScriptPath,
            'fingerprint' => $fingerprint,
            'service_body' => $serviceBody . "\n",
            'health_service_body' => $healthServiceBody . "\n",
            'health_timer_body' => $healthTimerBody . "\n",
            'script_body' => $scriptBody,
            'health_script_body' => $healthScriptBody,
        ];
    }

    public function markerHeaders(string $fingerprint): string
    {
        return self::MARKER . '=' . self::MARKER_VALUE . "\n"
            . self::FINGERPRINT_HEADER . '=' . $fingerprint;
    }

    /**
     * @param array<string,string> $unitTextByName unit file basename => body
     */
    public function isInstallSatisfied(array $unitTextByName, string $expectedFingerprint, bool $serviceEnabled, bool $timerEnabled): bool
    {
        if (!$serviceEnabled || !$timerEnabled) {
            return false;
        }
        foreach ($unitTextByName as $body) {
            if (!\str_contains($body, self::MARKER . '=' . self::MARKER_VALUE)) {
                return false;
            }
            if (!\str_contains($body, self::FINGERPRINT_HEADER . '=' . $expectedFingerprint)) {
                return false;
            }
        }

        return $unitTextByName !== [];
    }

    /**
     * @param array<int,string> $startArgs
     */
    private function buildStartScript(
        string $projectRoot,
        string $phpBinary,
        string $runUser,
        string $instance,
        string $phpMemoryLimit,
        array $startArgs,
    ): string {
        $escapedRoot = $this->shellSingleQuote($projectRoot);
        $escapedPhp = $this->shellSingleQuote($phpBinary);
        $escapedUser = $this->shellSingleQuote($runUser);
        $escapedInstance = $this->shellSingleQuote($instance);
        $escapedMem = $this->shellSingleQuote($phpMemoryLimit);
        $startArgLine = '';
        foreach ($startArgs as $arg) {
            $startArgLine .= ' ' . $this->shellSingleQuote($arg);
        }

        return <<<SH
#!/usr/bin/env bash
# Generated by Weline WLS LinuxSystemdAutostartPlanner. Do not hand-edit.
set -euo pipefail
PROJECT={$escapedRoot}
PHP={$escapedPhp}
RUN_USER={$escapedUser}
INSTANCE={$escapedInstance}
PHP_MEM={$escapedMem}
LOG=/var/log/weline-wls-autostart-\${INSTANCE}.log

mkdir -p /var/log
stamp() { date "+%Y-%m-%d %H:%M:%S"; }
log() { printf "[%s] %s\\n" "\$(stamp)" "\$*" | tee -a "\$LOG" >/dev/null; }

run_w() {
  # 参数按位置传给内层 bash：$0=项目根，$@=php 及 bin/w 参数。
  # 不要把参数拼进 -c 的双引号字符串（-n/--dispatcher 会打坏引号，systemd 启动直接 exit 2）。
  runuser -u "\$RUN_USER" -- /bin/bash -c 'cd "\$0" || exit 1; exec "\$@"' "\$PROJECT" "\$PHP" -d "memory_limit=\$PHP_MEM" bin/w "\$@" >>"\$LOG" 2>&1
}

case "\${1:-}" in
  start)
    log "autostart begin instance=\$INSTANCE"
    run_w server:shared:start -n || true
    rc=0
    run_w{$startArgLine} || rc=\$?
    if [ "\$rc" -ne 0 ]; then
      # Worker 已 READY（degraded 退出码 2）但收尾验收/托管 nginx 检查返回非零时，
      # 若实例实际已有 Worker 运行中，不能把健康 serving 实例判成 systemd failed 诱发后续反复互撞。
      status_out="\$(runuser -u "\$RUN_USER" -- /bin/bash -c 'cd "\$0" || exit 1; exec "\$@"' "\$PROJECT" "\$PHP" -d "memory_limit=\$PHP_MEM" bin/w server:status "\$INSTANCE" 2>&1 || true)"
      # 必须按行匹配 HTTP Worker 运行中：Session/Memory sidecar 常驻「运行中」，不能用 *运行中* 匹配全文，
      # 否则编译预检失败、0 个 HTTP Worker 时也会把 unit 误判为 healthy，诱发健康守护无限 restart。
      if printf '%s\n' "\$status_out" | grep -E 'HTTP Worker' | grep -qE '运行中|Running'; then
        log "server:start rc=\$rc but server:status reports running HTTP workers; mark unit start healthy"
      else
        exit "\$rc"
      fi
    fi
    log "autostart finished instance=\$INSTANCE"
    ;;
  stop)
    log "autostop begin instance=\$INSTANCE"
    run_w server:stop "\$INSTANCE" -n || true
    log "autostop finished instance=\$INSTANCE"
    ;;
  *)
    echo "usage: \$0 start|stop" >&2
    exit 64
    ;;
esac
SH;
    }

    /**
     * @param array{public_host:string,http_port:int,https_port:int,instance:string,php_binary:string,run_user:string}|null $edge
     */
    private function buildHealthScript(
        string $startScriptPath,
        string $projectRoot,
        int $healthPort,
        string $serviceUnit,
        ?array $edge = null,
        string $publicHost = '',
    ): string {
        $escapedStart = $this->shellSingleQuote($startScriptPath);
        $escapedRoot = $this->shellSingleQuote($projectRoot);
        $escapedServiceUnit = $this->shellSingleQuote($serviceUnit);
        $probeHost = $this->shellSingleQuote(
            $publicHost !== ''
                ? $publicHost
                : ($edge !== null && !empty($edge['public_host']) ? (string)$edge['public_host'] : 'localhost')
        );

        $edgeHealthyFn = '';
        $edgeHealthyBody = '';
        $edgeRestartFn = '';
        $edgeRepairBranch = '';
        if ($edge !== null) {
            $escapedEdgeHost = $this->shellSingleQuote($edge['public_host']);
            $edgeHttpsPort = (int)$edge['https_port'];
            $escapedInstance = $this->shellSingleQuote($edge['instance']);
            $escapedPhp = $this->shellSingleQuote($edge['php_binary']);
            $escapedRunUser = $this->shellSingleQuote((string)$edge['run_user']);
            $runUserRaw = (string)$edge['run_user'];
            $edgeHealthyFn = <<<SH

# --- 边缘（托管 Nginx）探针 -------------------------------------------------
# WLS 活着不代表公网通：nginx master 死了 WLS 还在 200，但 Cloudflare 回源 521。
# 2026-11-26 长安汉服事故：旧脚本只探 PROBE_PORT，nginx 死了数小时无人察觉。
EDGE_HOST={$escapedEdgeHost}
EDGE_HTTPS_PORT={$edgeHttpsPort}

probe_edge() {
  # 边缘探针：hit-or-miss 都行，只看 nginx 是否回了 HTTP 状态码。
  # 000=连接失败/超时；其他 4xx/5xx 都说明 nginx 还在监听并应答。
  local code
  code="\$(curl -sk -o /dev/null --max-time 6 -A "\$UA" \\
    -H "Host: \${EDGE_HOST}" \\
    -H "Cache-Control: no-cache" \\
    -H "X-Weline-Internal-Health: 1" \\
    -w "%{http_code}" \\
    "https://127.0.0.1:\${EDGE_HTTPS_PORT}/robots.txt" 2>/dev/null || echo 000)"
  case "\$code" in
    000|"") return 1 ;;
    *) return 0 ;;
  esac
}

edge_listening() {
  port_listening "\$EDGE_HTTPS_PORT"
}
SH;
            $edgeHealthyBody = <<<'SH'

healthy() {
  port_listening "$PROBE_PORT" || { log "missing :$PROBE_PORT"; return 1; }
  pgrep -f "weline-wls-master-" >/dev/null 2>&1 || { log "master not running"; return 1; }
  probe_worker || return 1
  # 有边缘时必须同时健康；边缘死了走 restart_edge 分支，不再当作全实例故障。
  edge_listening && probe_edge
}
SH;
            $edgeRestartFn = <<<SH

# 只重启边缘 nginx：WLS 还在跑就别动它，避免整站分钟级断流。
restart_edge() {
  log "edge unhealthy; restarting managed nginx only (upstream=:\${PROBE_PORT})"
  # 与 wls 主启动脚本同一 idiom：runuser + 位置参数 + 内层 bash -c
  # HOME 必须显式给，否则 server:nginx:start 会在 root 的家目录找配置（2026-11-27 实测）。
  runuser -u {$escapedRunUser} -- /bin/bash -c 'cd "\$0" && HOME="/home/{$runUserRaw}" exec "\$@"' \\
    {$escapedRoot} \\
    {$escapedPhp} -d memory_limit=512M bin/w server:nginx:start \\
    --upstream=\${PROBE_PORT} --owner={$escapedInstance} </dev/null >>"\$LOG" 2>&1
}
SH;
            $edgeRepairBranch = <<<'SH'

# 分层修复：WLS 健康但边缘死了，只重启 nginx；不动 WLS。
if port_listening "$PROBE_PORT" && probe_worker_once; then
  if ! edge_listening || ! probe_edge; then
    edge_now="$(date +%s)"
    if [[ -f "$COOLDOWN" ]]; then
      edge_last="$(cat "$COOLDOWN" 2>/dev/null || echo 0)"
      case "$edge_last" in ""|*[!0-9]*) edge_last=0 ;; esac
      if [[ $((edge_now - edge_last)) -lt "$COOLDOWN_SEC" ]]; then
        log "edge unhealthy; heal cooldown remaining $((COOLDOWN_SEC - (edge_now - edge_last)))s"
        exit 0
      fi
    fi
    printf "%s" "$edge_now" > "$COOLDOWN"
    restart_edge
    exit 0
  fi
fi
SH;
        }

        // 当没接边缘时，保持原有 healthy() 定义。
        if ($edge === null) {
            $edgeHealthyBody = <<<'SH'

healthy() {
  port_listening "$PROBE_PORT" || { log "missing :$PROBE_PORT"; return 1; }
  pgrep -f "weline-wls-master-" >/dev/null 2>&1 || { log "master not running"; return 1; }
  probe_worker
}
SH;
        }

        return <<<SH
#!/usr/bin/env bash
# Generated by Weline WLS LinuxSystemdAutostartPlanner. Do not hand-edit.
# Must probe WLS (worker/markers). Never treat bare nginx HTTP→HTTPS 308 as healthy.
set -euo pipefail
LOCK=/run/weline-wls-health-\$(basename {$escapedStart}).lock
LOG=/var/log/weline-wls-health.log
START={$escapedStart}
PROJECT={$escapedRoot}
SERVICE_UNIT={$escapedServiceUnit}
COOLDOWN=/run/weline-wls-health-\$(basename {$escapedStart}).cooldown
COOLDOWN_SEC=300
STARTUP_GRACE_SEC=300
FAILCOUNT=/run/weline-wls-health-\$(basename {$escapedStart}).failcount
UA="Mozilla/5.0 (compatible; weline-wls-health/1.1)"
HDR="\$(mktemp /tmp/weline-wls-health-hdr.XXXXXX)"
trap 'rm -f "\$HDR"' EXIT
PROBE_PORT={$healthPort}
PROBE_HOST={$probeHost}

mkdir -p /run /var/log
exec 9>"\$LOCK"
flock -n 9 || exit 0

stamp() { date "+%Y-%m-%d %H:%M:%S"; }
log() { printf "[%s] %s\\n" "\$(stamp)" "\$*" >> "\$LOG"; }

port_listening() {
  local port="\$1"
  ss -lnt 2>/dev/null | grep -qE ":\${port}[[:space:]]" || return 1
}

has_wls_marker() {
  grep -qiE "^(x-weline-request-id|x-wls-request-id|x-weline-fpc|x-wls-fpc-status|x-weline-cache-status|x-wls-edge-cache):[[:space:]]*.+" "\$HDR"
}

probe_worker_once() {
  local code
  : > "\$HDR"
  # 探轻量 /robots.txt 而非 DB 密集首页；带 X-Forwarded-Proto 避免直连明文 Worker 被判 URL 入口不一致 409。
  # `|| true` 防止 curl 失败已输出 000 后再 echo 000 拼出 000000。
  code="\$(curl -sk -D "\$HDR" -o /dev/null --connect-timeout 3 --max-time 20 -A "\$UA" \\
    -H "Host: \${PROBE_HOST}" \\
    -H "Cache-Control: no-cache" \\
    -H "X-Weline-Internal-Health: 1" \\
    -H "X-Forwarded-Proto: https" \\
    -H "X-Forwarded-Port: 443" \\
    -w "%{http_code}" \\
    "http://127.0.0.1:\${PROBE_PORT}/robots.txt" 2>/dev/null || true)"
  code="\${code:-000}"
  case "\$code" in
    200|301|302|303|307|308|401|403)
      if has_wls_marker || grep -qiE "^(server|content-type):" "\$HDR"; then
        return 0
      fi
      log "worker :\${PROBE_PORT} code=\${code} but no usable headers"
      ;;
    *)
      log "worker :\${PROBE_PORT} code=\${code}"
      ;;
  esac
  return 1
}

probe_worker() {
  probe_worker_once && return 0
  sleep 2
  probe_worker_once
}

# 启动宽限期：systemd 正在拉起的 oneshot（activating）绝不重启；
# 已 active 但距本次 ExecStart 不足 STARTUP_GRACE_SEC 也不重启。
# 2027-01-02 实测：server:start 耗时 135s，启动期间 worker 尚未监听端口，
# 旧脚本每 60s 判 missing :port 并 systemctl restart，且 exec 前释放锁允许叠加重启，
# 形成「启动未完成→重启」自持风暴（单日 3040 次）。
startup_grace_active() {
  if [ "\$(id -u)" != "0" ] || ! command -v systemctl >/dev/null 2>&1; then
    return 1
  fi
  local st start_us uptime_s now_us age_s
  st="\$(systemctl is-active "\$SERVICE_UNIT" 2>/dev/null || true)"
  if [ "\$st" = "activating" ]; then
    return 0
  fi
  if [ "\$st" != "active" ]; then
    return 1
  fi
  start_us="\$(systemctl show -p ExecMainStartTimestampMonotonic --value "\$SERVICE_UNIT" 2>/dev/null || echo 0)"
  case "\$start_us" in ""|*[!0-9]*) return 1 ;; esac
  if [ "\$start_us" -le 0 ]; then
    return 1
  fi
  uptime_s="\$(cut -d. -f1 /proc/uptime 2>/dev/null || echo 0)"
  case "\$uptime_s" in ""|*[!0-9]*) return 1 ;; esac
  now_us=\$((uptime_s * 1000000))
  age_s=\$(((now_us - start_us) / 1000000))
  if [ "\$age_s" -ge 0 ] && [ "\$age_s" -lt "\$STARTUP_GRACE_SEC" ]; then
    return 0
  fi
  return 1
}

heal_wls() {
  rm -f "\$FAILCOUNT"
  if startup_grace_active; then
    log "unhealthy; WLS startup grace active (grace=\${STARTUP_GRACE_SEC}s); skip heal"
    return 0
  fi
  now="\$(date +%s)"
  if [[ -f "\$COOLDOWN" ]]; then
    last="\$(cat "\$COOLDOWN" 2>/dev/null || echo 0)"
    case "\$last" in ""|*[!0-9]*) last=0 ;; esac
    if [[ \$((now - last)) -lt "\$COOLDOWN_SEC" ]]; then
      log "unhealthy; heal cooldown remaining \$((COOLDOWN_SEC - (now - last)))s"
      return 0
    fi
  fi
  printf "%s" "\$now" > "\$COOLDOWN"
  if [ "\$(id -u)" = "0" ] && command -v systemctl >/dev/null 2>&1; then
    local st
    st="\$(systemctl is-active "\$SERVICE_UNIT" 2>/dev/null || true)"
    if [ "\$st" = "active" ]; then
      # Type=oneshot RemainAfterExit=yes 在 active(exited) 时 systemctl start 是 no-op，必须 restart。
      # 不关闭 fd 9：systemctl restart 等待启动完成期间持有 health 锁，避免下一个 60s tick 叠加重启。
      log "unhealthy; systemctl restart \$SERVICE_UNIT (state=\$st)"
      exec systemctl restart "\$SERVICE_UNIT"
    fi
    systemctl reset-failed "\$SERVICE_UNIT" >/dev/null 2>&1 || true
    log "unhealthy; systemctl start \$SERVICE_UNIT"
    exec systemctl start "\$SERVICE_UNIT"
  fi

  log "unhealthy; invoking \$START start"
  exec "\$START" start
}
{$edgeHealthyFn}
{$edgeHealthyBody}
{$edgeRestartFn}

if healthy; then
  rm -f "\$FAILCOUNT"
  exit 0
fi
{$edgeRepairBranch}

# 端口与 Master 仍在：仅是 HTTP 响应慢/繁忙，连续 3 个健康周期失败才升级重启，避免误杀慢请求中的 Worker。
if port_listening "\$PROBE_PORT" && pgrep -f "weline-wls-master-" >/dev/null 2>&1; then
  fails="\$(cat "\$FAILCOUNT" 2>/dev/null || echo 0)"
  case "\$fails" in ""|*[!0-9]*) fails=0 ;; esac
  fails=\$((fails + 1))
  printf "%s" "\$fails" > "\$FAILCOUNT"
  if [ "\$fails" -lt 3 ]; then
    log "worker HTTP probe failed but master alive and :\${PROBE_PORT} listening (consecutive=\${fails}/3); skip WLS heal"
    exit 0
  fi
fi

# 端口未监听 / Master 已退出 / 连续 3 次 HTTP 失败：统一走 heal_wls（启动宽限 + cooldown 保护）。
heal_wls
SH;
    }

    private function requireAbsolutePath(string $path, string $label): string
    {
        $path = \trim($path);
        if ($path === '' || \str_contains($path, "\0") || !\str_starts_with($path, '/')) {
            throw new \InvalidArgumentException($label . ' must be an absolute POSIX path.');
        }
        if (\str_contains($path, '..')) {
            throw new \InvalidArgumentException($label . ' must not contain ..');
        }

        return \rtrim($path, '/');
    }

    private function requireSafeName(string $name, string $label): string
    {
        $name = \trim($name);
        if ($name === '' || !\preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $name)) {
            throw new \InvalidArgumentException($label . ' is not a safe systemd name token.');
        }

        return $name;
    }

    private function requireMemoryLimit(string $limit): string
    {
        $limit = \strtoupper(\trim($limit));
        if ($limit === '-1') {
            return '-1';
        }
        if (!\preg_match('/^[1-9]\d*[KMG]?$/D', $limit)) {
            throw new \InvalidArgumentException('Invalid memory limit: ' . $limit);
        }

        return $limit;
    }

    private function shellSingleQuote(string $value): string
    {
        return "'" . \str_replace("'", "'\\''", $value) . "'";
    }
}
