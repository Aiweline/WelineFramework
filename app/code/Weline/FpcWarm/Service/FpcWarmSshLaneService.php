<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\FpcWarm\Model\FpcWarmOutbox;

/**
 * SSH 直传通道（降级通道）：本地 brotli 预压缩 + 并行 rsync + 服务端 CLI stage/activate。
 *
 * 背景（2026-12-13 长安汉服 5317 页全覆盖实测）：
 *  - HTTP 分片通道在生产高负载（worker 仅 2-3 个、load 8+）下结构性不可用：
 *    连空 body POST 都挂起超时；PUSH_CHUNK_LEAVES=2 设计下 5317 页需 2650 个长请求。
 *  - SSH 通道实测 4 分钟传完：brotli 预压缩 2.1GB→426MB + 并行 rsync -z（压缩流 ~38MB）
 *    + 服务端 `fpc:warm stage/activate`（CLI 不占 worker）。
 *
 * 设计要点：
 *  - entries/payload 布局与 fpc-offline-bake schema 严格同构——线上 importer 只认这个格式；
 *  - rsync 走文件级清单（实测列目录名只建空目录树，文件一个都不传）；
 *  - 远端命令做 PHP 二进制探测（extend/server/php/bin/php 优先）；
 *    ssh 用户为 root 时用 `su -s /bin/sh weline -c` 降级执行框架命令，
 *    并用 rsync --chown 落盘即 weline 属主（root 属主文件是 amayum s:up 事故根因）。
 *
 * 纯函数（payloadRelPath/buildEntry/splitFileGroups/remotePhpCommand/wrapDeployUser/
 * parse*Output/sanitizeName）无副作用可单测；副作用点全部经 $runner 注入。
 */
final class FpcWarmSshLaneService
{
    /** @var callable(array<int,string>):array{exit:int,output:string} */
    private $runner;

    /** 是否使用默认（真实 shell）runner——决定 rsync 组是否真并发。 */
    private readonly bool $realRunner;

    /**
     * @param callable(array<int,string>):array{exit:int,output:string}|null $runner
     *        shell 命令执行器（argv 数组 → exit+output），null 时用真实 proc_open 实现。
     */
    public function __construct(
        private readonly string $bp,
        ?callable $runner = null,
    ) {
        $this->realRunner = $runner === null;
        $this->runner = $runner ?? $this->defaultRunner(...);
    }

    // ============ 纯函数（契约面，单测钉住） ============

    /** payload 内容寻址相对路径（与 FpcOfflineBakeSchema::PAYLOADS_DIR 同构）。 */
    public static function payloadRelPath(string $sha): string
    {
        return 'payloads/' . \substr($sha, 0, 2) . '/' . $sha . '.br';
    }

    /**
     * 构建一条 entries.jsonl 记录（编码恒为 br，sha/bytes 对压缩字节流——
     * 与线上 FpcOfflineBakeImporter 的 hash_equals 校验口径一致）。
     *
     * @return array<string,mixed>
     */
    public static function buildEntry(string $fullUri, string $websiteCode, string $lang, string $currency, string $brBytes): array
    {
        $sha = \hash('sha256', $brBytes);

        return [
            'full_uri' => $fullUri,
            'index_key' => $fullUri,
            'website_code' => $websiteCode,
            'lang' => $lang,
            'currency' => $currency,
            'variant' => ['lang' => $lang, 'currency' => $currency, 'website' => $websiteCode],
            'body_relpath' => self::payloadRelPath($sha),
            'encoding' => 'br',
            'bytes' => \strlen($brBytes),
            'content_sha256' => $sha,
            'source_cache_key' => '',
        ];
    }

    /**
     * 文件清单均衡分组（轮询分配，无重叠全覆盖）。
     *
     * @param list<string> $files
     * @return list<list<string>>
     */
    public static function splitFileGroups(array $files, int $groups): array
    {
        if ($files === [] || $groups < 1) {
            return [];
        }
        $groups = \min($groups, \count($files));
        $out = \array_fill(0, $groups, []);
        foreach ($files as $i => $f) {
            $out[$i % $groups][] = $f;
        }

        return \array_values(\array_filter($out, static fn(array $g): bool => $g !== []));
    }

    /**
     * 远端 PHP CLI 命令串：extend/server/php/bin/php 存在则优先（与 WLS 同版本托管 PHP），
     * 否则回退 PATH 里的 php。参数经 escapeshellarg 转义。
     *
     * @param list<string> $binArgs 传给 bin/w 的参数（如 ['fpc:warm','stage','--dir=x']）
     */
    public static function remotePhpCommand(string $appRoot, array $binArgs): string
    {
        $appRoot = \rtrim($appRoot, '/');
        $phpExpr = 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php';
        $args = \implode(' ', \array_map(static fn(string $a): string => \escapeshellarg($a), $binArgs));

        return $phpExpr . '; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline') . ' "$PHPBIN" -d opcache.enable_cli=0 bin/w ' . $args;
    }

    /**
     * root 登录时用 su 把框架命令降级到部署用户执行。
     * 内层命令作为 su -c 的单引号参数，内层单引号按 POSIX 惯例转义为 '\''。
     */
    public static function wrapDeployUser(string $innerCommand, string $deployUser): string
    {
        $escaped = \str_replace("'", "'\\''", $innerCommand);

        return 'su -s /bin/sh ' . \escapeshellarg($deployUser) . ' -c ' . "'" . $escaped . "'";
    }

    /** 远端目录/文件名消毒（只允许安全字符）。 */
    public static function sanitizeName(string $name): string
    {
        return (string)\preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    }

    /** @return array{ok:bool,imported?:int,generation?:string,reason?:string} */
    public static function parseStageOutput(string $output): array
    {
        if (\preg_match('/Staged generation=([A-Za-z0-9._-]+) imported=(\d+)/', $output, $m) === 1) {
            return ['ok' => true, 'generation' => $m[1], 'imported' => (int)$m[2]];
        }
        if (\preg_match('/Stage failed: (\S+)/', $output, $m) === 1) {
            return ['ok' => false, 'reason' => \rtrim($m[1], "\n")];
        }

        return ['ok' => false, 'reason' => 'stage_output_unrecognized:' . \substr(\trim($output), 0, 200)];
    }

    /** @return array{ok:bool,generation?:string,reason?:string} */
    public static function parseActivateOutput(string $output): array
    {
        if (\preg_match('/Activated generation=([A-Za-z0-9._-]+)/', $output, $m) === 1) {
            return ['ok' => true, 'generation' => $m[1]];
        }
        if (\preg_match('/Activate refused: (\S+)/', $output, $m) === 1) {
            return ['ok' => false, 'reason' => \rtrim($m[1], "\n")];
        }

        return ['ok' => false, 'reason' => 'activate_output_unrecognized:' . \substr(\trim($output), 0, 200)];
    }

    // ============ SSH 连接复用（巡检/状态回读/rsync 共用） ============

    /**
     * SSH 连接复用参数：同一 ssh_target 复用一条已认证的控制连接。
     *
     * 实测单次握手 6~9s，复用后 0.2~2s；巡检每分钟多站多次 ssh（状态回读/盘点/主题源），
     * 不复用会让单轮 tick 上百秒（cron 被拖垮 → 定时不生效）。ControlPersist=600 让
     * 控制连接跨 tick 存活（每分钟一轮 < 600s），下一轮首个 ssh 直接复用。
     *
     * @return list<string>
     */
    public static function sshMuxOptions(): array
    {
        return [
            '-o', 'ControlMaster=auto',
            '-o', 'ControlPath=' . self::sshControlPath(),
            '-o', 'ControlPersist=600',
        ];
    }

    public static function sshControlPath(): string
    {
        // ControlPath 长度上限 104 字节，且 `%C` 会展开成 40 位 hash：
        // macOS 的 sys_get_temp_dir()（/var/folders/...）展开后必超限（ssh 直接 255 失败），
        // 故固定用短路径 /tmp（macOS 上是 /private/tmp 的符号链接）。
        return '/tmp/weline-fpc-ssh-%C';
    }

    /** rsync 专用控制连接：大包传输独占一条 mux 通道，不把状态查询/SSH 探针挤在同一条连接上。 */
    public static function rsyncControlPath(): string
    {
        return '/tmp/weline-fpc-rsync-%C';
    }

    /** rsync `-e` 用的 ssh 命令串（与 sshMuxOptions 同源）。 */
    public static function rsyncSshCommand(int $connectTimeout = 20): string
    {
        $opts = [
            '-o', 'ControlMaster=auto',
            '-o', 'ControlPath=' . self::rsyncControlPath(),
            '-o', 'ControlPersist=600',
            '-o', 'ConnectTimeout=' . $connectTimeout,
            '-o', 'BatchMode=yes',
        ];
        $parts = ['ssh'];
        foreach ($opts as $opt) {
            $parts[] = \escapeshellarg($opt);
        }

        return \implode(' ', $parts);
    }

    /** 内联 ssh 命令前缀（exec 用）：ssh <mux> -o BatchMode=yes -o ConnectTimeout=N */
    public static function sshCommandPrefix(int $connectTimeout = 15): string
    {
        $opts = \array_merge(self::sshMuxOptions(), ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=' . $connectTimeout]);
        $parts = ['ssh'];
        foreach ($opts as $opt) {
            $parts[] = \escapeshellarg($opt);
        }

        return \implode(' ', $parts);
    }

    // ============ 副作用操作（runner 注入可测） ============

    /**
     * 用 ssh 在远端执行一条 shell 命令串。
     *
     * @return array{exit:int,output:string}
     */
    public function sshExec(string $sshTarget, string $remoteCommand): array
    {
        return ($this->runner)(\array_merge(
            ['ssh'],
            self::sshMuxOptions(),
            ['-o', 'ConnectTimeout=20', '-o', 'BatchMode=yes', $sshTarget, $remoteCommand]
        ));
    }

    /**
     * 从 ssh `id -un` 输出里取出登录名。runner 会把 stderr 并进 stdout，
     * 横幅/告警不得让 `root` 探测失败后退化成按当前用户跑框架命令。
     */
    public static function parseRemoteUser(string $output): string
    {
        $lines = \preg_split('/\R/', $output) ?: [];
        for ($i = \count($lines) - 1; $i >= 0; $i--) {
            $line = \trim((string)$lines[$i]);
            if ($line !== '' && \preg_match('/^[A-Za-z_][A-Za-z0-9._-]*$/', $line) === 1) {
                return $line;
            }
        }

        return '';
    }

    /**
     * 探测远端 ssh 登录用户名（决定是否 su 到 weline）。
     * 失败时 user=''，并携带最后一次 ssh 的 exit code 与截断输出，
     * 调用方必须失败关闭，且把诊断拼进任务原因
     * （2026-12-31 changanhanfu 事故：诊断被整体丢弃，后台只见
     * remote_user_detect_failed 一个不透明串，无法区分网络层拒绝与配置/鉴权问题）。
     */
    public function detectRemoteUser(string $sshTarget): array
    {
        $lastExit = -1;
        $lastOutput = '';
        for ($attempt = 1; $attempt <= self::TRANSFER_ATTEMPTS; $attempt++) {
            $res = $this->sshExec($sshTarget, 'id -un');
            $lastExit = (int)($res['exit'] ?? 1);
            $lastOutput = \substr(\trim((string)($res['output'] ?? '')), 0, 160);
            if ($lastExit === 0) {
                $user = self::parseRemoteUser((string)($res['output'] ?? ''));
                if ($user !== '') {
                    return ['user' => $user, 'exit' => 0, 'output' => $user];
                }
            }
            if ($attempt < self::TRANSFER_ATTEMPTS && $this->realRunner) {
                \sleep(2 * $attempt);
            }
        }

        return ['user' => '', 'exit' => $lastExit, 'output' => $lastOutput];
    }

    /**
     * rsync 传一个文件/目录组（文件级清单驱动）。
     *
     * @param list<string> $files 相对 $localBaseDir 的文件相对路径
     * @return array{ok:bool,error?:string}
     */
    public function rsyncPayloadsParallel(
        string $localBaseDir,
        string $sshTarget,
        string $remoteDir,
        array $files,
        int $parallel = 4,
        string $chown = '',
    ): array {
        return $this->retryTransfer(
            fn(): array => $this->rsyncPayloadsParallelOnce($localBaseDir, $sshTarget, $remoteDir, $files, $parallel, $chown)
        );
    }

    /**
     * @param list<string> $files
     * @return array{ok:bool,error?:string}
     */
    private function rsyncPayloadsParallelOnce(
        string $localBaseDir,
        string $sshTarget,
        string $remoteDir,
        array $files,
        int $parallel = 4,
        string $chown = '',
    ): array {
        if ($files === []) {
            return ['ok' => true];
        }
        $groups = self::splitFileGroups($files, \max(1, $parallel));
        $handles = [];
        $tmpFiles = [];
        foreach ($groups as $gi => $group) {
            $listFile = \tempnam(\sys_get_temp_dir(), 'fw-rsync-list-');
            if ($listFile === false) {
                $this->drainProcHandles($handles);

                return ['ok' => false, 'error' => 'tmpfile_create_failed'];
            }
            \file_put_contents($listFile, \implode("\n", $group) . "\n");
            $tmpFiles[] = $listFile;
            $argv = [
                'rsync', '-az', '--timeout=120',
                '--files-from=' . $listFile,
            ];
            if ($chown !== '') {
                // rsync 3.1+ 接收端为 root 时落盘直接改属主（root 登录直传场景：
                // 避免 root 属主文件阻塞后续部署用户读写——2026-12-13 amayum 事故教训）。
                $argv[] = '--chown=' . $chown;
            }
            $argv[] = '-e';
            $argv[] = self::rsyncSshCommand(20);
            // 源目录以 /. 结尾：files-from 的相对路径基于它
            $argv[] = \rtrim($localBaseDir, '/') . '/.';
            $argv[] = $sshTarget . ':' . \rtrim($remoteDir, '/') . '/';
            if ($this->runnerIsDefault()) {
                // 真实并发：proc_open 非阻塞句柄，统一 wait；stdout/stderr 落到临时文件以免丢 255 原文
                $handles[] = $this->procOpen($argv);
            } else {
                // 注入 runner（测试）：同步执行
                $res = ($this->runner)($argv);
                if ($res['exit'] !== 0) {
                    foreach ($tmpFiles as $tf) {
                        @\unlink($tf);
                    }

                    return ['ok' => false, 'error' => 'rsync_failed:exit' . $res['exit'] . ':' . \substr($res['output'], 0, 160)];
                }
            }
        }
        $failures = [];
        if ($this->runnerIsDefault()) {
            foreach ($handles as $pi => $handle) {
                $waited = $this->procWait($handle);
                if ($waited['exit'] !== 0) {
                    $failures[] = 'exit' . $waited['exit'] . ':group' . $pi . ':' . \substr($waited['output'], 0, 160);
                }
            }
        }
        foreach ($tmpFiles as $tf) {
            @\unlink($tf);
        }
        if ($failures !== []) {
            return ['ok' => false, 'error' => 'rsync_failed:' . \implode('|', $failures)];
        }

        return ['ok' => true];
    }

    /**
     * rsync 直传少量散文件（manifest/entries，无需清单）。
     *
     * @param list<string> $localFiles 本地绝对路径
     * @return array{ok:bool,error?:string}
     */
    public function rsyncFiles(string $sshTarget, array $localFiles, string $remoteDir, string $chown = ''): array
    {
        return $this->retryTransfer(function () use ($sshTarget, $localFiles, $remoteDir, $chown): array {
            $argv = ['rsync', '-az', '--timeout=120'];
            if ($chown !== '') {
                $argv[] = '--chown=' . $chown;
            }
            $argv[] = '-e';
            $argv[] = self::rsyncSshCommand(20);
            foreach ($localFiles as $f) {
                $argv[] = $f;
            }
            $argv[] = $sshTarget . ':' . \rtrim($remoteDir, '/') . '/';
            $res = ($this->runner)($argv);
            if ($res['exit'] !== 0) {
                return ['ok' => false, 'error' => 'rsync_failed:exit' . $res['exit'] . ':' . \substr($res['output'], 0, 160)];
            }

            return ['ok' => true];
        });
    }

    // ============ 编排（SSH 通道主推流程） ============

    /**
     * 打包全部 pending outbox 行（brotli 预压缩）+ 并行直传 + 远端 stage/activate。
     *
     * @param list<array<string,mixed>> $rows    outbox 行（含 payload_relpath/path/lang/currency/id）
     * @param array{deploy_id:string,origin:string,website_code:string,code_commit:string,theme_build_id:string,theme_batches?:array<string,array{batch_id:string,epoch:int,source_digest:string}>} $identity
     * @return array{ok:bool,error?:string,pushed?:int,generation?:string,imported?:int}
     */
    public function shipAndActivate(string $sshTarget, string $sshAppRoot, array $rows, array $identity, int $compressWorkers = 4, bool $activate = true): array
    {
        if ($rows === []) {
            return ['ok' => false, 'error' => 'no_rows'];
        }
        if ($sshTarget === '' || $sshAppRoot === '') {
            return ['ok' => false, 'error' => 'ssh_lane_not_configured'];
        }
        $deployId = self::sanitizeName((string)$identity['deploy_id']);
        if ($deployId === '') {
            return ['ok' => false, 'error' => 'deploy_id_invalid'];
        }

        // 1) 先探测远端登录用户。探测失败不得继续打包/传输，更不得按 root 跑 stage。
        // 失败时把 ssh exit code 与截断输出拼进原因，后台可区分网络层拒绝与配置/鉴权问题。
        $detect = $this->detectRemoteUser($sshTarget);
        $remoteUser = $detect['user'];
        if ($remoteUser === '') {
            return ['ok' => false, 'error' => 'remote_user_detect_failed:exit' . $detect['exit'] . ':' . $detect['output']];
        }
        $isRoot = $remoteUser === 'root';
        $dropToDeployUser = $remoteUser !== 'weline';
        // macOS openrsync 2.6.9 不支持 --chown（2026-12-13 实测 unrecognized option），
        // 改为传输完成后远端 chown 补刀（只对 root 登录场景，weline 直传天然属主正确）。
        $chown = '';

        // 2) 本地打包（brotli 预压缩，多进程并行）
        $pkgDir = \rtrim($this->bp, '\\/') . '/var/fpc-warm/ssh-pkg/' . $deployId;
        $build = $this->buildCompressedPackage($pkgDir, $rows, $identity, $compressWorkers);
        if (empty($build['ok'])) {
            return ['ok' => false, 'error' => (string)($build['error'] ?? 'package_build_failed')];
        }

        // 3) 远端包目录
        $remotePkgDir = \rtrim($sshAppRoot, '/') . '/var/fpc-warm/inbox/ssh-' . $deployId;
        $mk = $this->retryTransfer(function () use ($sshTarget, $remotePkgDir): array {
            $res = $this->sshExec($sshTarget, 'mkdir -p ' . \escapeshellarg($remotePkgDir . '/payloads'));
            if ($res['exit'] !== 0) {
                return ['ok' => false, 'error' => 'remote_mkdir_failed:' . \substr($res['output'], 0, 120)];
            }

            return ['ok' => true];
        });
        if (empty($mk['ok'])) {
            return ['ok' => false, 'error' => (string)($mk['error'] ?? 'remote_mkdir_failed')];
        }

        // 4) 传 manifest + entries
        $meta = $this->rsyncFiles($sshTarget, [
            $pkgDir . '/manifest.json',
            $pkgDir . '/entries.jsonl',
        ], $remotePkgDir, $chown);
        if (empty($meta['ok'])) {
            return ['ok' => false, 'error' => 'meta_transfer_' . (string)$meta['error']];
        }

        // 5) 并行传 payloads
        $relFiles = [];
        foreach ((array)$build['entries'] as $entry) {
            $relFiles[] = (string)$entry['body_relpath'];
        }
        foreach ((new FpcWarmStaticDependencies())->packageFiles($pkgDir) as $rel) {
            $relFiles[] = $rel;
        }
        $xfer = $this->rsyncPayloadsParallel(
            $pkgDir,
            $sshTarget,
            $remotePkgDir,
            \array_values(\array_unique($relFiles)),
            4,
            $chown
        );
        if (empty($xfer['ok'])) {
            return ['ok' => false, 'error' => 'payload_transfer_' . (string)$xfer['error']];
        }

        // 5b) root 登录直传：传输完成后把包属主补刀给 weline（框架 CLI 以 weline 身份读包）
        if ($isRoot) {
            $chown = $this->sshExec($sshTarget, 'chown -R weline:weline ' . \escapeshellarg($remotePkgDir));
            if ((int)($chown['exit'] ?? 1) !== 0) {
                return [
                    'ok' => false,
                    'error' => 'remote_chown_failed:' . \substr((string)($chown['output'] ?? ''), 0, 160),
                ];
            }
        }

        // 6) 远端 stage（非 weline 登录一律降级到部署用户）
        $stageCmd = self::remotePhpCommand($sshAppRoot, ['fpc:warm', 'stage', '--dir=' . $remotePkgDir]);
        if ($dropToDeployUser) {
            $stageCmd = self::wrapDeployUser($stageCmd, 'weline');
        }
        $stage = $this->sshExec($sshTarget, $stageCmd);
        $parsedStage = self::parseStageOutput($stage['output']);
        if (empty($parsedStage['ok'])) {
            return [
                'ok' => false,
                'error' => 'remote_stage_failed:' . (string)($parsedStage['reason'] ?? ('exit' . $stage['exit'] . ':' . \substr($stage['output'], 0, 160))),
            ];
        }

        $parsedActivate = ['ok' => true, 'generation' => (string)($parsedStage['generation'] ?? ''), 'skipped' => true];
        if ($activate) {
            // 7) 远端 activate
            $activateCmd = self::remotePhpCommand($sshAppRoot, [
                'fpc:warm', 'activate',
                '--dir=' . $remotePkgDir,
                '--code-commit=' . (string)$identity['code_commit'],
                '--theme-build-id=' . (string)$identity['theme_build_id'],
                '--website=' . (string)$identity['website_code'],
                '--origin=' . (string)$identity['origin'],
            ]);
            if ($dropToDeployUser) {
                $activateCmd = self::wrapDeployUser($activateCmd, 'weline');
            }
            $activateRes = $this->sshExec($sshTarget, $activateCmd);
            $parsedActivate = self::parseActivateOutput($activateRes['output']);
            if (empty($parsedActivate['ok'])) {
                return [
                    'ok' => false,
                    'error' => 'remote_activate_failed:' . (string)($parsedActivate['reason'] ?? ('exit' . $activateRes['exit'] . ':' . \substr($activateRes['output'], 0, 160))),
                ];
            }
        }

        // 8) 远端包清理（叶子已硬链接/拷贝进世代，inbox 不再必要；失败时保留现场）
        $this->sshExec($sshTarget, 'rm -rf ' . \escapeshellarg($remotePkgDir));

        return [
            'ok' => true,
            'pushed' => (int)$build['count'],
            'generation' => (string)($parsedActivate['generation'] ?? $parsedStage['generation'] ?? ''),
            'imported' => (int)($parsedStage['imported'] ?? 0),
            'activated' => $activate,
        ];
    }

    /**
     * 队列已排空但上次只 stage 未 activate：重传本地最后一包，复用 staging 后按 --dir 激活。
     * 生产 CLI 仍只认 `fpc:warm activate --dir`，不得改走 HTTP。
     *
     * @param array{deploy_id:string,origin:string,website_code:string,code_commit:string,theme_build_id:string} $identity
     * @return array{ok:bool,error?:string,generation?:string,imported?:int,activated?:bool}
     */
    public function activateExistingPackage(string $sshTarget, string $sshAppRoot, string $pkgDir, array $identity): array
    {
        if ($sshTarget === '' || $sshAppRoot === '') {
            return ['ok' => false, 'error' => 'ssh_lane_not_configured'];
        }
        $deployId = self::sanitizeName((string)($identity['deploy_id'] ?? ''));
        $pkgDir = \rtrim($pkgDir, '\\/');
        if ($deployId === '' || !\is_file($pkgDir . '/manifest.json') || !\is_file($pkgDir . '/entries.jsonl')) {
            return ['ok' => false, 'error' => 'activate_package_missing'];
        }
        $detect = $this->detectRemoteUser($sshTarget);
        $remoteUser = $detect['user'];
        if ($remoteUser === '') {
            return ['ok' => false, 'error' => 'remote_user_detect_failed:exit' . $detect['exit'] . ':' . $detect['output']];
        }
        $isRoot = $remoteUser === 'root';
        $dropToDeployUser = $remoteUser !== 'weline';
        $remotePkgDir = \rtrim($sshAppRoot, '/') . '/var/fpc-warm/inbox/ssh-' . $deployId;
        $mk = $this->retryTransfer(function () use ($sshTarget, $remotePkgDir): array {
            $res = $this->sshExec($sshTarget, 'mkdir -p ' . \escapeshellarg($remotePkgDir . '/payloads'));
            if ($res['exit'] !== 0) {
                return ['ok' => false, 'error' => 'remote_mkdir_failed:' . \substr($res['output'], 0, 120)];
            }

            return ['ok' => true];
        });
        if (empty($mk['ok'])) {
            return ['ok' => false, 'error' => (string)($mk['error'] ?? 'remote_mkdir_failed')];
        }
        $meta = $this->rsyncFiles($sshTarget, [
            $pkgDir . '/manifest.json',
            $pkgDir . '/entries.jsonl',
        ], $remotePkgDir, '');
        if (empty($meta['ok'])) {
            return ['ok' => false, 'error' => 'meta_transfer_' . (string)$meta['error']];
        }
        $relFiles = [];
        $entriesRaw = (string)\file_get_contents($pkgDir . '/entries.jsonl');
        foreach (\preg_split("/\r\n|\n|\r/", $entriesRaw) ?: [] as $line) {
            $line = \trim($line);
            if ($line === '') {
                continue;
            }
            $entry = \json_decode($line, true);
            if (\is_array($entry) && (string)($entry['body_relpath'] ?? '') !== '') {
                $relFiles[] = (string)$entry['body_relpath'];
            }
        }
        foreach ((new FpcWarmStaticDependencies())->packageFiles($pkgDir) as $rel) {
            $relFiles[] = $rel;
        }
        $xfer = $this->rsyncPayloadsParallel(
            $pkgDir,
            $sshTarget,
            $remotePkgDir,
            \array_values(\array_unique($relFiles)),
            4,
            ''
        );
        if (empty($xfer['ok'])) {
            return ['ok' => false, 'error' => 'payload_transfer_' . (string)$xfer['error']];
        }
        if ($isRoot) {
            $chown = $this->sshExec($sshTarget, 'chown -R weline:weline ' . \escapeshellarg($remotePkgDir));
            if ((int)($chown['exit'] ?? 1) !== 0) {
                return [
                    'ok' => false,
                    'error' => 'remote_chown_failed:' . \substr((string)($chown['output'] ?? ''), 0, 160),
                ];
            }
        }
        $stageCmd = self::remotePhpCommand($sshAppRoot, ['fpc:warm', 'stage', '--dir=' . $remotePkgDir]);
        if ($dropToDeployUser) {
            $stageCmd = self::wrapDeployUser($stageCmd, 'weline');
        }
        $stage = $this->sshExec($sshTarget, $stageCmd);
        $parsedStage = self::parseStageOutput($stage['output']);
        if (empty($parsedStage['ok'])) {
            return [
                'ok' => false,
                'error' => 'remote_stage_failed:' . (string)($parsedStage['reason'] ?? ('exit' . $stage['exit'] . ':' . \substr($stage['output'], 0, 160))),
            ];
        }
        $activateCmd = self::remotePhpCommand($sshAppRoot, [
            'fpc:warm', 'activate',
            '--dir=' . $remotePkgDir,
            '--code-commit=' . (string)($identity['code_commit'] ?? ''),
            '--theme-build-id=' . (string)($identity['theme_build_id'] ?? ''),
            '--website=' . (string)($identity['website_code'] ?? ''),
            '--origin=' . (string)($identity['origin'] ?? ''),
        ]);
        if ($dropToDeployUser) {
            $activateCmd = self::wrapDeployUser($activateCmd, 'weline');
        }
        $activateRes = $this->sshExec($sshTarget, $activateCmd);
        $parsedActivate = self::parseActivateOutput($activateRes['output']);
        if (empty($parsedActivate['ok'])) {
            return [
                'ok' => false,
                'error' => 'remote_activate_failed:' . (string)($parsedActivate['reason'] ?? ('exit' . $activateRes['exit'] . ':' . \substr($activateRes['output'], 0, 160))),
            ];
        }
        $this->sshExec($sshTarget, 'rm -rf ' . \escapeshellarg($remotePkgDir));

        return [
            'ok' => true,
            'generation' => (string)($parsedActivate['generation'] ?? $parsedStage['generation'] ?? ''),
            'imported' => (int)($parsedStage['imported'] ?? 0),
            'activated' => true,
        ];
    }

    /**
     * 本地构建 brotli 压缩包（payloads/xx/sha.br + entries.jsonl + manifest.json）。
     * pcntl 可用且 worker>1 时按行分片并行压缩（实测 8 路并行 5300 页 20 秒，
     * 单进程约 5 分钟）；无 pcntl 退化为顺序压缩。
     *
     * @param list<array<string,mixed>> $rows
     * @param array{deploy_id:string,origin:string,website_code:string,code_commit:string,theme_build_id:string,theme_batches?:array<string,array{batch_id:string,epoch:int,source_digest:string}>} $identity
     * @return array{ok:bool,error?:string,count?:int,entries?:list<array<string,mixed>>}
     */
    public function buildCompressedPackage(string $pkgDir, array $rows, array $identity, int $workers = 4): array
    {
        $pkgDir = \rtrim($pkgDir, '\\/');
        if (\is_dir($pkgDir)) {
            // 断点续传/重试安全：先清旧产物，避免混入上次的分片文件
            $this->purgeDir($pkgDir);
        }
        if (!@\mkdir($pkgDir . '/payloads', 0775, true) && !\is_dir($pkgDir . '/payloads')) {
            return ['ok' => false, 'error' => 'package_dir_create_failed'];
        }

        $origin = \rtrim((string)$identity['origin'], '/');
        $items = [];
        foreach ($rows as $r) {
            $rel = (string)($r[FpcWarmOutbox::schema_fields_PAYLOAD_RELPATH] ?? '');
            $abs = \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $rel;
            if (!\is_file($abs) || \filesize($abs) === 0) {
                continue;
            }
            $path = (string)($r[FpcWarmOutbox::schema_fields_PATH] ?? '');
            if ($path === '') {
                continue;
            }
            $items[] = [
                'full_uri' => $origin . '/' . \ltrim($path, '/'),
                'abs' => $abs,
                'lang' => \trim((string)($r[FpcWarmOutbox::schema_fields_LANG] ?? '')) ?: 'en_US',
                'currency' => \trim((string)($r[FpcWarmOutbox::schema_fields_CURRENCY] ?? '')) ?: 'CNY',
            ];
        }
        if ($items === []) {
            return ['ok' => false, 'error' => 'no_valid_payloads'];
        }

        $entries = [];
        $useFork = \function_exists('pcntl_fork') && \function_exists('brotli_compress') && $workers > 1 && \count($items) >= 32;
        if ($useFork) {
            $entries = $this->compressParallel($pkgDir, $items, $workers, (string)$identity['website_code']);
        } else {
            foreach ($items as $item) {
                $entry = $this->compressOne($pkgDir, $item, (string)$identity['website_code']);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        }
        if ($entries === []) {
            return ['ok' => false, 'error' => 'compress_all_failed'];
        }

        $staticRefs = [];
        foreach ($items as $item) {
            $html = \file_get_contents((string)$item['abs']);
            if (!\is_string($html)) {
                return ['ok' => false, 'error' => 'payload_unreadable:' . (string)$item['full_uri']];
            }
            foreach (FpcWarmStaticDependencies::extractRefs($html) as $ref) {
                $staticRefs[$ref] = true;
            }
        }
        $deps = (new FpcWarmStaticDependencies())->collect(
            $pkgDir,
            $staticRefs,
            \Weline\Framework\Deploy\DeployStagingSession::staticRoot()
        );
        if (empty($deps['ok'])) {
            return ['ok' => false, 'error' => (string)$deps['reason']];
        }

        // entries.jsonl
        $fh = \fopen($pkgDir . '/entries.jsonl', 'wb');
        if ($fh === false) {
            return ['ok' => false, 'error' => 'entries_write_failed'];
        }
        foreach ($entries as $entry) {
            \fwrite($fh, \json_encode($entry, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");
        }
        \fclose($fh);

        // manifest.json（与 fpc-offline-bake schema 同构）
        $manifest = [
            'schema' => 'fpc-offline-bake.v1',
            'website_code' => (string)$identity['website_code'],
            'primary_origin' => $origin,
            'created_at' => \gmdate('c'),
            'entry_count' => \count($entries),
            'tool_version' => 'fpc-warm-ssh-lane-1',
            'warm_mode' => 'assist',
            'deploy_id' => (string)$identity['deploy_id'],
            'code_commit' => (string)$identity['code_commit'],
            'theme_build_id' => (string)$identity['theme_build_id'],
            'theme_batches' => (array)($identity['theme_batches'] ?? []),
        ];
        if (@\file_put_contents($pkgDir . '/manifest.json', \json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n") === false) {
            return ['ok' => false, 'error' => 'manifest_write_failed'];
        }

        return ['ok' => true, 'count' => \count($entries), 'entries' => $entries];
    }

    /** 压缩单页并写 payload 文件，返回 entry；失败返回 null。 */
    private function compressOne(string $pkgDir, array $item, string $websiteCode): ?array
    {
        $html = (string)@\file_get_contents((string)$item['abs']);
        if ($html === '') {
            return null;
        }
        $br = \brotli_compress($html, 4);
        if (!\is_string($br) || $br === '') {
            return null;
        }
        $entry = self::buildEntry(
            (string)$item['full_uri'],
            $websiteCode,
            (string)$item['lang'],
            (string)$item['currency'],
            $br
        );
        $dest = $pkgDir . '/' . $entry['body_relpath'];
        $destDir = \dirname($dest);
        if (!\is_dir($destDir)) {
            @\mkdir($destDir, 0775, true);
        }
        if (@\file_put_contents($dest, $br) === false) {
            return null;
        }

        return $entry;
    }

    /**
     * pcntl 并行压缩：每个子进程处理一个分片，entry 写 shard jsonl，父进程合并。
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function compressParallel(string $pkgDir, array $items, int $workers, string $websiteCode): array
    {
        $shards = self::splitFileGroups(\array_keys($items), \min($workers, \count($items)));
        $pids = [];
        foreach ($shards as $si => $keys) {
            $pid = \pcntl_fork();
            if ($pid === -1) {
                // fork 失败：本进程直接处理这个分片
                $this->compressShardToFile($pkgDir, $items, $keys, $si, $websiteCode);
                continue;
            }
            if ($pid === 0) {
                // 子进程：压缩写盘后退出。严禁 exit()/return——子进程继承了父进程的
                // PDO socket 等共享 fd，exit 触发对象析构会把父进程的数据库连接一起杀死
                //（2026-12-13 实测：push 收尾 save() 报 server closed the connection）。
                // posix_kill 自杀不跑析构，fd 由内核按进程分别回收，父连接安然无恙。
                try {
                    $this->compressShardToFile($pkgDir, $items, $keys, $si, $websiteCode);
                } catch (\Throwable) {
                    // 子进程失败只损失本分片，父进程合并时按缺失处理
                }
                if (\function_exists('posix_kill') && \function_exists('posix_getpid')) {
                    \posix_kill(\posix_getpid(), \SIGKILL);
                }
                // posix 缺失的退化路径：借外部 kill 硬退（SIGKILL 不跑 PHP 析构）
                @\exec('kill -9 ' . \getmypid() . ' 2>/dev/null');
                exit(1);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            \pcntl_waitpid($pid, $status);
        }
        $entries = [];
        foreach ($shards as $si => $keys) {
            $shardFile = $pkgDir . '/entries.shard' . $si . '.jsonl';
            if (!\is_file($shardFile)) {
                continue;
            }
            foreach ((array)\file($shardFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) as $line) {
                $entry = \json_decode((string)$line, true);
                if (\is_array($entry)) {
                    $entries[] = $entry;
                }
            }
            @\unlink($shardFile);
        }

        return $entries;
    }

    /** @param list<array<string,mixed>> $items @param list<int> $keys */
    private function compressShardToFile(string $pkgDir, array $items, array $keys, int $shardIndex, string $websiteCode): void
    {
        $fh = \fopen($pkgDir . '/entries.shard' . $shardIndex . '.jsonl', 'wb');
        if ($fh === false) {
            return;
        }
        foreach ($keys as $k) {
            $entry = $this->compressOne($pkgDir, $items[$k], $websiteCode);
            if ($entry !== null) {
                \fwrite($fh, \json_encode($entry, \JSON_UNESCAPED_SLASHES) . "\n");
            }
        }
        \fclose($fh);
    }

    private function purgeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                @\rmdir($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }

    // ============ runner 基础设施 ============

    private const TRANSFER_ATTEMPTS = 3;

    private function runnerIsDefault(): bool
    {
        return $this->realRunner;
    }

    /**
     * SSH/rsync 瞬时失败重试。注入 runner 的单测不 sleep。
     *
     * @param callable():array{ok:bool,error?:string} $once
     * @return array{ok:bool,error?:string}
     */
    private function retryTransfer(callable $once): array
    {
        $last = ['ok' => false, 'error' => 'rsync_failed'];
        for ($attempt = 1; $attempt <= self::TRANSFER_ATTEMPTS; $attempt++) {
            $last = $once();
            if (!empty($last['ok'])) {
                return $last;
            }
            if ($attempt < self::TRANSFER_ATTEMPTS && $this->realRunner) {
                \sleep(5 * $attempt);
            }
        }

        return $last;
    }

    /**
     * @return array{exit:int,output:string}
     */
    private function defaultRunner(array $argv): array
    {
        $cmd = \implode(' ', \array_map(static fn(string $a): string => \escapeshellarg($a), $argv)) . ' 2>&1';
        $proc = \proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!\is_resource($proc)) {
            return ['exit' => 127, 'output' => 'proc_open_failed'];
        }
        $output = (string)\stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        if (isset($pipes[2]) && \is_resource($pipes[2])) {
            \fclose($pipes[2]);
        }
        $exit = \proc_close($proc);

        return ['exit' => \is_int($exit) ? $exit : 127, 'output' => $output];
    }

    /**
     * 并行 rsync 不能走未读管道（会堵死），改为把 stdout/stderr 落到临时文件，失败时保留原文。
     *
     * @return array{proc:resource|false,out:string,err:string}
     */
    private function procOpen(array $argv): array
    {
        $outFile = \tempnam(\sys_get_temp_dir(), 'fw-rsync-out-');
        $errFile = \tempnam(\sys_get_temp_dir(), 'fw-rsync-err-');
        if ($outFile === false || $errFile === false) {
            if (\is_string($outFile)) {
                @\unlink($outFile);
            }
            if (\is_string($errFile)) {
                @\unlink($errFile);
            }

            return ['proc' => false, 'out' => '', 'err' => ''];
        }
        $cmd = \implode(' ', \array_map(static fn(string $a): string => \escapeshellarg($a), $argv));
        $cmd .= ' < /dev/null > ' . \escapeshellarg($outFile) . ' 2> ' . \escapeshellarg($errFile);
        $pipes = [];
        $proc = \proc_open($cmd, [], $pipes);

        return ['proc' => $proc, 'out' => $outFile, 'err' => $errFile];
    }

    /**
     * @param array{proc?:resource|false,out?:string,err?:string} $handle
     * @return array{exit:int,output:string}
     */
    private function procWait(array $handle): array
    {
        $proc = $handle['proc'] ?? false;
        $outFile = (string)($handle['out'] ?? '');
        $errFile = (string)($handle['err'] ?? '');
        $exit = 127;
        if (\is_resource($proc)) {
            $closed = \proc_close($proc);
            $exit = \is_int($closed) ? $closed : 127;
        }
        $output = \trim(
            ($outFile !== '' && \is_file($outFile) ? (string)\file_get_contents($outFile) : '')
            . "\n"
            . ($errFile !== '' && \is_file($errFile) ? (string)\file_get_contents($errFile) : '')
        );
        if ($outFile !== '') {
            @\unlink($outFile);
        }
        if ($errFile !== '') {
            @\unlink($errFile);
        }

        return ['exit' => $exit, 'output' => $output];
    }

    /**
     * @param list<array{proc?:resource|false,out?:string,err?:string}> $handles
     */
    private function drainProcHandles(array $handles): void
    {
        foreach ($handles as $handle) {
            $this->procWait($handle);
        }
    }
}
