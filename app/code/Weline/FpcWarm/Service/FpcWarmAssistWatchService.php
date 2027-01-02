<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\App\Env;

/**
 * 协助预热巡检（每分钟由 cron 任务驱动）：
 *
 * 判定「是否需要协助线上预热」并在需要时拉起 warm/push 子进程。
 * 本类只做取数与拉起，不实现渲染/回传——决策纯函数在
 * {@see FpcWarmAssistWatchPolicy}，执行体仍是既有 `fpc:warm` CLI
 * （warm/push 自带站点 flock 互斥，重复拉起会被 site_*_busy 挡下）。
 *
 * 繁忙门禁：sync_url 为回环地址（SSH 隧道）时，用与 sync 同源的
 * loopback 端点 + 目标站 Host 头 + 穿章参数实测一次 TTFB，
 * 超过 wls.fpc_warm.assist_probe_max_ttfb 秒判定目标机繁忙、本轮跳过。
 * 非回环 sync_url 不做探针（避免从本机打公网 FQDN 触发限流封禁），
 * remote_busy 记 null 交给策略层不拦截。
 */
final class FpcWarmAssistWatchService
{
    private readonly string $bp;
    private readonly FpcWarmEnvProfile $envProfile;
    private readonly FpcWarmAssistService $assistService;
    private readonly FpcWarmSenderService $senderService;
    private readonly FpcWarmReplicationService $replication;

    public function __construct(?string $bp = null, ?FpcWarmEnvProfile $envProfile = null)
    {
        $this->bp = $bp ?? (string)\BP;
        $this->envProfile = $envProfile ?? new FpcWarmEnvProfile($this->bp);
        $this->assistService = new FpcWarmAssistService($this->bp, $this->envProfile);
        $this->senderService = new FpcWarmSenderService($this->bp, $this->envProfile);
        $this->replication = new FpcWarmReplicationService($this->bp, $this->envProfile);
    }

    /**
     * 跑一轮巡检。
     *
     * @return array{enabled:bool,assists:list<array<string,mixed>>,spawned:int}
     */
    public function tick(): array
    {
        $report = ['enabled' => true, 'assists' => [], 'spawned' => 0];
        if (!self::watchEnabled()) {
            $report['enabled'] = false;

            return $report;
        }

        foreach ($this->assistService->listAll() as $row) {
            $entry = $this->tickAssist($row);
            $report['assists'][] = $entry;
            if (!empty($entry['spawned'])) {
                $report['spawned']++;
            }
        }

        return $report;
    }

    /** 巡检总开关（wls.fpc_warm.assist_watch_enabled，默认开）。 */
    public static function watchEnabled(): bool
    {
        return (bool)Env::get('wls.fpc_warm.assist_watch_enabled', true);
    }

    /** @param array<string,mixed> $row listAll() 的一行 */
    private function tickAssist(array $row): array
    {
        $assistId = (int)($row['assist_id'] ?? 0);
        $site = (string)($row['target_website'] ?? '');
        $syncUrl = (string)($row['sync_url'] ?? '');
        $status = (string)($row['status'] ?? '');
        $mode = (string)($row['mode'] ?? 'online');
        $sshTarget = (string)($row['ssh_target'] ?? '');
        $entry = [
            'assist_id' => $assistId,
            'target_website' => $site,
            'action' => 'none',
            'reason' => '',
            'spawned' => false,
            'log' => '',
        ];
        if ($assistId <= 0 || $site === '' || $syncUrl === '') {
            $entry['reason'] = 'assist_incomplete';

            return $entry;
        }
        // stopped = 人工停用：巡检不得擅自复活，尊重操作者的 halt。
        if ($status === 'stopped') {
            $entry['reason'] = 'assist_stopped';

            return $entry;
        }
        if ($status === 'origin_deleted') {
            $entry['reason'] = 'origin_deleted';

            return $entry;
        }
        $originState = $this->assistService->refreshOriginGrantState($assistId);
        if (!empty($originState['deleted'])) {
            $entry['reason'] = 'origin_deleted';

            return $entry;
        }
        // mode=ssh 但 ssh_target/ssh_app_root 没配全：push 结构性不可能成功
        // （ssh_lane_not_configured），warm 只会让 outbox 越积越多——整条协助跳过。
        if ($mode === 'ssh' && ($sshTarget === '' || (string)($row['ssh_app_root'] ?? '') === '')) {
            $entry['reason'] = 'unpushable_ssh_lane';

            return $entry;
        }
        // 烘焙 env 不在=本机不是该协助的执行端（如生产机自身的登记行）：直接跳过。
        if (!$this->envProfile->exists($site)) {
            $entry['reason'] = 'no_env_profile';

            return $entry;
        }
        // 自烘焙门禁：烘焙档案指向本机库 ⇒ 这是站点给自己烤（自协助）。
        // 烘焙归协助方，线上不重复烤；只有确实没有协助方时才开
        // fpc_warm.self_bake_enabled=1 由站点自己兜底。
        if (!FpcWarmEnvProfile::selfBakeEnabled() && $this->envProfile->isOwnTarget($site)) {
            $entry['reason'] = 'self_bake_disabled';

            return $entry;
        }

        $warmBusy = $this->senderService->isSiteBusy($site, 'warm');
        $pushBusy = $this->senderService->isSiteBusy($site, 'push');
        $outboxPending = $this->assistService->outboxPending($assistId);
        $renderComplete = $this->senderService->hasRenderComplete($site);
        $originHint = [
            'code_commit' => (string)($originState['code_commit'] ?? ''),
            'theme_build_id' => (string)($originState['theme_build_id'] ?? ''),
            'theme_epochs' => (array)($originState['theme_epochs'] ?? []),
        ];
        $staleBake = $this->assistService->isBakeIdentityStale($assistId, $originHint);
        // 真实身份/代次漂移（不含上次 push 失败原因与契约缺失）：
        // push-result 里的 identity_stale 是「上次失败」信号，正在跑的 --fresh 重烤正是在修它，
        // 若拿它判中止，每分钟都会把重烤进程掐掉 → stale_bake_aborting 死循环永远修不完。
        $staleBakeLive = $this->assistService->isBakeIdentityStale($assistId, $originHint, false, false);
        $rejectedPack = !$staleBake && $this->assistService->isBakePackRejected($site);
        $needsRewarm = $staleBake || $rejectedPack;
        $pushNeeded = !$needsRewarm && ($outboxPending > 0 || $renderComplete);

        // 主从探针每轮都跑：列表页读状态文件，传输中也不能把旧的 error 挂着。
        // probe 只走本地 PDO（隧道端口 + 本机 mariadb + SHOW SLAVE STATUS），不打远程。
        $repl = $this->replication->probe($row);
        $entry['replication'] = (string)$repl['state']
            . (!empty($repl['reason']) && $repl['reason'] !== 'ok' ? '(' . $repl['reason'] . ')' : '');
        // binlog 自动减缩：策略开启且超阈值时，按从库已执行位点清理（内部节流 + 位点未知即拒）。
        if (!empty($repl['managed'])) {
            $gc = $this->replication->maybeAutoGcBinlog($row);
            if (($gc['action'] ?? '') !== 'disabled' && ($gc['action'] ?? '') !== 'none') {
                $entry['binlog_gc'] = (string)$gc['action']
                    . (!empty($gc['purged_bytes']) ? '(' . (int)$gc['purged_bytes'] . 'B)' : '');
            }
        }
        if ($staleBakeLive && ($warmBusy || $pushBusy)) {
            $this->assistService->requestIdentityAbort($site);
            $this->signalAssistJobs($assistId);
            $entry['action'] = FpcWarmAssistWatchPolicy::ACTION_NONE;
            $entry['reason'] = 'stale_bake_aborting';

            return $entry;
        }
        // 上次 push 失败（identity_stale 等）触发的重烤/重传已在跑：等恢复流水线自己收口。
        if ($staleBake && ($warmBusy || $pushBusy)) {
            $entry['action'] = FpcWarmAssistWatchPolicy::ACTION_NONE;
            $entry['reason'] = $warmBusy ? 'stale_bake_rewarming' : 'stale_bake_repushing';

            return $entry;
        }
        // 混代/摘要拒绝后的 --fresh 恢复已经在烤：禁止把恢复进程当旧包再掐掉。
        // 并行 push 自己会拒绝混代包并等新 deploy 入队，巡检不得 SIGTERM 这条流水线。
        if ($rejectedPack && $warmBusy) {
            $entry['action'] = FpcWarmAssistWatchPolicy::ACTION_NONE;
            $entry['reason'] = 'rejected_pack_rewarming';

            return $entry;
        }
        if ($rejectedPack && $pushBusy) {
            $this->assistService->requestIdentityAbort($site);
            $this->signalAssistJobs($assistId);
            $entry['action'] = FpcWarmAssistWatchPolicy::ACTION_NONE;
            $entry['reason'] = 'rejected_pack_aborting';

            return $entry;
        }

        // 只在「可能要拉起预热」时才付盘点成本；传输中不因主从修复打断 push。
        // 身份失效或烤包被拒时必须重烤，不能因为 outbox 还有旧页就跳过主从门禁。
        $warmPending = -1;
        if ((!$pushNeeded && !$warmBusy) || ($needsRewarm && !$warmBusy)) {
            // 主从门禁（纳管协助）：渲染数据源是本机 MariaDB 从库。
            // 从库断流/落后超阈值时渲染出来的是陈旧数据——宁可跳过本轮，
            // 也不把旧库渲染的 HTML 推上生产。
            if (!empty($repl['managed']) && empty($repl['healthy'])) {
                if ($this->replication->shouldSpawnSetup($site)) {
                    $this->replication->markSpawned($site);
                    $entry['action'] = 'replication_setup';
                    $entry['reason'] = 'replica_' . (string)$repl['state'];
                    $entry['log'] = $this->spawnReplicationSetup($assistId, $site);
                    $entry['spawned'] = true;

                    return $entry;
                }
                $entry['reason'] = 'replica_' . (string)$repl['state'] . '_throttled';

                return $entry;
            }
            // 严格门禁：未纳管（无 ssh 目标）也不允许直连线上库/非主从库预热。
            $replicaGate = $this->replication->assertWarmReplica($site);
            if (empty($replicaGate['ok'])) {
                $entry['reason'] = (string)$replicaGate['reason'];

                return $entry;
            }
            if ($needsRewarm) {
                $warmPending = 1;
            } else {
                $inventory = $this->assistService->inventory($assistId);
                if (empty($inventory['ok'])) {
                    $entry['reason'] = 'inventory_fail:' . (string)($inventory['reason'] ?? 'unknown');

                    return $entry;
                }
                // 契约：自动预热待处理量 = 缺失 + 已过期 + 即将过期（TTL 要到）。
                // 即将过期页必须在到期前立刻重烤，否则到期瞬间线上只剩 MISS 冷渲染。
                $warmPending = (int)($inventory['missing'] ?? 0)
                    + (int)($inventory['expired'] ?? 0)
                    + (int)($inventory['expiring_soon'] ?? 0);
            }
        }

        $needProbe = ($pushNeeded && !$pushBusy) || ((!$pushNeeded || $needsRewarm) && !$warmBusy && ($needsRewarm || $warmPending > 0));
        $remoteBusy = $needProbe ? $this->probeRemoteBusy($row) : null;

        $decision = FpcWarmAssistWatchPolicy::decide([
            'warm_busy' => $warmBusy,
            'push_busy' => $pushBusy,
            'outbox_pending' => $outboxPending,
            'render_complete' => $renderComplete,
            'warm_pending' => $warmPending,
            'remote_busy' => $remoteBusy,
            'stale_bake' => $staleBake,
            'rejected_pack' => $rejectedPack,
            // 待处理页很少（TTL 刚到期的几页）时不受繁忙门禁拦截：补烤成本低，
            // 而主机长期高负载时这段等待窗口可能永远不出现。
            'small_batch_limit' => \max(0, (int)Env::get('wls.fpc_warm.assist_busy_small_batch', 50)),
        ]);
        $entry['action'] = (string)$decision['action'];
        $entry['reason'] = (string)$decision['reason'];

        if ($entry['action'] === FpcWarmAssistWatchPolicy::ACTION_NONE) {
            return $entry;
        }

        $entry['log'] = $this->spawn(
            $assistId,
            (string)$entry['action'],
            $site,
            $needsRewarm && $entry['action'] === FpcWarmAssistWatchPolicy::ACTION_WARM
        );
        $entry['spawned'] = true;

        return $entry;
    }

    /**
     * 目标机繁忙探针：回环 sync_url 时实测 storefront TTFB。
     *
     * @param array<string,mixed> $row
     * @return bool|null true=繁忙应跳过；false=正常；null=不可测（不拦截）
     */
    private function probeRemoteBusy(array $row): ?bool
    {
        if (!(bool)Env::get('wls.fpc_warm.assist_probe_enabled', true)) {
            return null;
        }
        $syncUrl = (string)($row['sync_url'] ?? '');
        $parts = \parse_url($syncUrl);
        if (!\is_array($parts)) {
            return null;
        }
        $host = \strtolower((string)($parts['host'] ?? ''));
        // 只对回环 sync（SSH 隧道/本机直连）探测；公网 sync 一律不打，
        // 避免诊断流量触发目标站 WAF/限流封禁。
        if (!\in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return null;
        }
        $scheme = \strtolower((string)($parts['scheme'] ?? 'http'));
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $base = $scheme . '://' . $host . ($port !== ($scheme === 'https' ? 443 : 80) ? ':' . $port : '');

        $targetHost = \parse_url((string)($row['target_origin'] ?? ''), \PHP_URL_HOST);
        if (!\is_string($targetHost) || $targetHost === '') {
            return null;
        }

        // 穿章参数强制绕过 FPC 直出真实渲染路径，测的是 worker 排队而非缓存命中。
        $url = $base . '/?_wb_nc=' . \time();
        $ch = \curl_init($url);
        if ($ch === false) {
            return null;
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_CONNECTTIMEOUT => 5,
            \CURLOPT_TIMEOUT => 20,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_HTTPHEADER => [
                'Host: ' . $targetHost,
                'X-Forwarded-Proto: https',
                'X-Forwarded-Port: 443',
                'User-Agent: WelineFpcWarmWatch/1.0',
            ],
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        \curl_exec($ch);
        $ttfb = (float)\curl_getinfo($ch, \CURLINFO_STARTTRANSFER_TIME);
        $errno = (int)\curl_errno($ch);
        \curl_close($ch);

        // 连接级失败（隧道断等）不是「繁忙」：返回 null 让策略层不拦截，
        // 各传输通道自己处理可达性。
        if ($errno !== 0 || $ttfb <= 0.0) {
            return null;
        }

        $threshold = (float)Env::get('wls.fpc_warm.assist_probe_max_ttfb', 10.0);

        return $ttfb > $threshold;
    }

    /**
     * 拉起 detached 的 fpc:warm 子进程（warm 带 --missing-only）。
     * 输出落 var/fpc-warm/watch-*.log；进程脱离本 cron worker 存活。
     */
    private function spawn(int $assistId, string $action, string $site, bool $freshWarm = false): string
    {
        $logName = 'watch-' . \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) . '-' . $assistId . '-' . $action . '-' . \date('YmdHis') . '.log';
        $logPath = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . $logName;
        $dir = \dirname($logPath);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $binW = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'w';
        // push 带 --wait-for-renderer：边烤边传时 outbox 短暂排空不退出，等渲染继续入队；
        // 渲染完成标记出现后再 activate。手动后台「传输」不带此旗，无货立即返回。
        $sub = $action === FpcWarmAssistWatchPolicy::ACTION_WARM
            ? 'warm --assist-id=' . $assistId . ($freshWarm ? ' --fresh' : ' --missing-only')
            : 'push --assist-id=' . $assistId . ' --wait-for-renderer';
        // & 后台化：cron worker 立即返回，warm/push 由 flock 保证不重复。
        $cmd = \escapeshellarg(\PHP_BINARY)
            . ' -d opcache.enable_cli=0 -d mysqlnd.net_read_timeout=120 -d mysqlnd.net_connect_timeout=10'
            . ' ' . \escapeshellarg($binW) . ' fpc:warm ' . $sub
            . ' > ' . \escapeshellarg($logPath) . ' 2>&1 &';
        \exec($cmd, $out, $code);
        // 巡检拉起的 warm 也必须立刻边烤边传；不能等下一分钟才发现 outbox。
        if ($action === FpcWarmAssistWatchPolicy::ACTION_WARM) {
            $pushLog = \dirname($logPath) . \DIRECTORY_SEPARATOR
                . 'watch-' . \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) . '-' . $assistId
                . '-push-' . \date('YmdHis') . '.log';
            $pushCmd = \escapeshellarg(\PHP_BINARY)
                . ' -d opcache.enable_cli=0 -d mysqlnd.net_read_timeout=120 -d mysqlnd.net_connect_timeout=10'
                . ' ' . \escapeshellarg($binW) . ' fpc:warm push --assist-id=' . $assistId
                . ' --wait-for-renderer > ' . \escapeshellarg($pushLog) . ' 2>&1 &';
            \exec($pushCmd);
        }

        return $logPath;
    }

    /** 中止仍在跑旧世代的 warm/push；新进程自己会看 identity-abort 标记。 */
    private function signalAssistJobs(int $assistId): void
    {
        foreach ([
            'fpc:warm warm --assist-id=' . $assistId . '($| )',
            'fpc:warm push --assist-id=' . $assistId . '($| )',
        ] as $pattern) {
            $pids = [];
            \exec('pgrep -f ' . \escapeshellarg($pattern), $pids);
            foreach ($pids as $pid) {
                $pid = (int)$pid;
                if ($pid > 1 && $pid !== \getmypid() && \function_exists('posix_kill')) {
                    @\posix_kill($pid, \SIGTERM);
                }
            }
        }
    }

    /**
     * 拉起 detached 的主从建立/修复子进程（fpc:warm replication --op=setup）。
     * 建库 dump|import 是分钟级重活，只在这里跑；tick 永远不等待它。
     */
    private function spawnReplicationSetup(int $assistId, string $site): string
    {
        $logName = 'watch-' . \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) . '-' . $assistId
            . '-replsetup-' . \date('YmdHis') . '.log';
        $logPath = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'fpc-warm' . \DIRECTORY_SEPARATOR . $logName;
        $dir = \dirname($logPath);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $binW = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'w';
        $cmd = \escapeshellarg(\PHP_BINARY)
            . ' -d opcache.enable_cli=0 -d mysqlnd.net_read_timeout=120 -d mysqlnd.net_connect_timeout=10'
            . ' ' . \escapeshellarg($binW) . ' fpc:warm replication --assist-id=' . $assistId . ' --op=setup'
            . ' > ' . \escapeshellarg($logPath) . ' 2>&1 &';
        \exec($cmd, $out, $code);

        return $logPath;
    }
}
