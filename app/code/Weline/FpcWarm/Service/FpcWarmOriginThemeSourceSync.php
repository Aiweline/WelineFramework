<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\FpcWarm\Model\FpcWarmAssist;
use Weline\Theme\Service\ThemeDesignOverlay;

/**
 * 把目标站 `app/design` 拉到协助方 overlay，供烘焙编译/渲染使用。
 * 不覆盖本机 `app/design`，也不改生产文件。
 */
final class FpcWarmOriginThemeSourceSync
{
    /** @var callable(array<int,string>):array{exit:int,output:string} */
    private $runner;

    /**
     * @param callable(array<int,string>):array{exit:int,output:string}|null $runner
     */
    public function __construct(
        private readonly string $bp,
        ?callable $runner = null,
        private readonly ?FpcWarmEnvProfile $envProfile = null,
    ) {
        $this->runner = $runner ?? $this->defaultRunner(...);
    }

    public function overlayDir(string $site): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) ?: 'site';

        return \rtrim($this->bp, '\\/') . '/var/fpc-warm/origin-design/' . $safe;
    }

    /**
     * @param int $themeId 0=按站点当前主题链解析（禁止写死默认主题 id：非默认主题站点会查错主题）
     * @return array{ok:bool,reason?:string,overlay?:string,origin_digest?:string}
     */
    public function syncForAssist(FpcWarmAssist $assist, int $themeId = 0): array
    {
        $mode = (string)$assist->getData(FpcWarmAssist::schema_fields_MODE);
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        if ($mode !== 'ssh' || $sshTarget === '' || $appRoot === '' || $site === '') {
            return ['ok' => true, 'reason' => 'overlay_not_required'];
        }
        $overlay = $this->overlayDir($site);
        if (!\is_dir($overlay) && !@\mkdir($overlay, 0775, true) && !\is_dir($overlay)) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_mkdir_failed'];
        }
        \putenv('COPYFILE_DISABLE=1');
        $paths = $this->designRelativePaths($site);
        if ($paths === []) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_paths_missing'];
        }
        // 一次 rsync 批量拉取（-R 保留相对路径，源锚点 appRoot/./）：
        // 每起一个 rsync 都要付一次远端进程启动（实测 ~6s），逐个主题目录起会拖到分钟级。
        $argv = ['rsync', '-a', '--inplace', '--delete', '--exclude', '._*', '-R', '-e', FpcWarmSshLaneService::rsyncSshCommand(15)];
        foreach ($paths as $relative) {
            $argv[] = $sshTarget . ':' . $appRoot . '/./app/design/' . $relative . '/';
        }
        $argv[] = \rtrim($overlay, '/') . '/';
        $rsync = ($this->runner)($argv);
        if ((int)($rsync['exit'] ?? 1) !== 0) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_rsync_failed:' . \substr(\trim((string)($rsync['output'] ?? '')), 0, 160)];
        }
        // 模块 view/theme 也是主题构建输入（ThemeSourceDigest 计入、ThemePathResolver 渲染时走 overlay）：
        // 不把目标站模块主题拉进 overlay，本机较新的模块主题会让摘要与线上失配（origin_theme_source_unaligned）。
        $modules = $this->syncOriginModuleThemes($sshTarget, $appRoot, $overlay);
        if (empty($modules['ok'])) {
            return ['ok' => false, 'reason' => (string)($modules['reason'] ?? 'origin_theme_overlay_module_sync_failed')];
        }
        if ($themeId < 1) {
            $themeId = $this->websiteThemeId($site);
        }
        $digest = $this->readOriginDigest($sshTarget, $appRoot, $themeId);
        if (empty($digest['ok'])) {
            return ['ok' => false, 'reason' => (string)($digest['reason'] ?? 'origin_theme_digest_failed')];
        }

        return [
            'ok' => true,
            'overlay' => $overlay,
            'origin_digest' => (string)$digest['digest'],
        ];
    }

    /**
     * 列出源站模块主题目录（fail-closed：仅认规范的 app/code/<Vendor>/<Module>/view/theme 路径，
     * 拒绝 ..、绝对路径与其它目录——模块主题覆盖通道与 design 主题通道同源对齐）。
     *
     * @return array{ok:bool,paths?:array<int,string>,reason?:string}
     */
    public function listOriginModuleThemePaths(string $sshTarget, string $appRoot): array
    {
        $marker = '__ORIGIN_MODULE_THEME_PATHS__';
        // 只列目标站「已启用模块」的 view/theme（与目标机 ThemeSourceDigest 的模块根口径一致）：
        // 磁盘上残留的未启用模块主题目录不计入摘要，同步进 overlay 会让本机摘要多出根 → 跨机假失配。
        $inner = $this->phpBootstrapExpr($appRoot)
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r ' . \escapeshellarg(
                'require "app/bootstrap.php";'
                . '$bp=rtrim(str_replace("\\\\","/",(string)BP),"/");'
                . '$out=[];'
                . 'foreach(Weline\\Framework\\App\\Env::getInstance()->getActiveModules() as $m){'
                . '$b=rtrim(str_replace("\\\\","/",(string)($m["base_path"]??"")),"/");'
                . 'if($b===""||!is_dir($b."/view/theme")){continue;}'
                . '$rel=($bp!==""&&str_starts_with($b,$bp."/"))?substr($b,strlen($bp)+1):$b;'
                . '$out[]=$rel."/view/theme";'
                . '}'
                . '$out=array_values(array_unique($out));sort($out);'
                . 'echo "__ORIGIN_MODULE_THEME_PATHS__\\n".implode("\\n",$out);'
            );
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', $sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline')]
        ));
        if ((int)($result['exit'] ?? 1) !== 0) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_module_list_failed'];
        }
        $output = (string)($result['output'] ?? '');
        $pos = \strpos($output, $marker);
        if ($pos === false) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_module_marker_missing'];
        }
        $lines = \preg_split('/\R/', (string)\substr($output, $pos + \strlen($marker))) ?: [];
        $paths = [];
        foreach ($lines as $line) {
            $line = \trim($line);
            if ($line === '') {
                continue;
            }
            // fail-closed：仅认规范模块主题目录；任何越界路径整批拒绝，不部分采纳。
            if (!\preg_match('#^app/code/[A-Za-z0-9_]+/[A-Za-z0-9_]+/view/theme$#', $line)) {
                return ['ok' => false, 'reason' => 'origin_theme_overlay_module_path_invalid:' . \substr($line, 0, 120)];
            }
            $paths[] = $line;
        }

        return ['ok' => true, 'paths' => $paths];
    }

    /**
     * 把源站模块主题目录逐个 rsync 到本机 overlay（源尾斜杠=目录内容，参数风格与 syncForAssist 的 design 主题通道一致）。
     *
     * @return array{ok:bool,reason?:string,paths?:array<int,string>}
     */
    public function syncOriginModuleThemes(string $sshTarget, string $appRoot, string $overlayDir): array
    {
        $listed = $this->listOriginModuleThemePaths($sshTarget, $appRoot);
        if (empty($listed['ok'])) {
            return ['ok' => false, 'reason' => (string)($listed['reason'] ?? 'origin_theme_overlay_module_list_failed')];
        }
        \putenv('COPYFILE_DISABLE=1');
        $appRoot = \rtrim($appRoot, '/');
        $paths = (array)($listed['paths'] ?? []);
        if ($paths !== []) {
            // 批量单次 rsync（-R 保留 app/code/<Vendor>/<Module>/view/theme 相对路径）：
            // 逐个模块起 rsync 时每次远端启动 ~6s，20+ 模块会把主题源同步拖到 150s+。
            $argv = ['rsync', '-a', '--inplace', '--delete', '--exclude', '._*', '-R', '-e', FpcWarmSshLaneService::rsyncSshCommand(15)];
            foreach ($paths as $relative) {
                $argv[] = $sshTarget . ':' . $appRoot . '/./' . $relative . '/';
            }
            $argv[] = \rtrim($overlayDir, '/') . '/';
            $rsync = ($this->runner)($argv);
            if ((int)($rsync['exit'] ?? 1) !== 0) {
                return ['ok' => false, 'reason' => 'origin_theme_overlay_rsync_failed:' . \substr(\trim((string)($rsync['output'] ?? '')), 0, 160)];
            }
        }
        // 目标站启用模块主题清单落盘：overlay 里残留的历史目录不再被摘要误计，
        // 本机摘要的模块根集合严格等于目标站启用模块集合。
        $manifest = \rtrim($overlayDir, '/') . '/.fpc-module-themes.json';
        $encoded = \json_encode(\array_values($listed['paths']), \JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @\file_put_contents($manifest, $encoded, \LOCK_EX) === false) {
            return ['ok' => false, 'reason' => 'origin_theme_overlay_manifest_write_failed'];
        }

        return ['ok' => true, 'paths' => $listed['paths']];
    }

    /**
     * @return array{ok:bool,reason?:string,code_commit?:string,theme_build_id?:string}
     */
    public function readOriginIdentity(FpcWarmAssist $assist): array
    {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'origin_identity_ssh_missing'];
        }
        $inner = $this->phpBootstrapExpr($appRoot)
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r '
            . \escapeshellarg(
                'require "app/bootstrap.php";'
                . 'echo json_encode(['
                . '"code_commit"=>(string)(new Weline\\Deploy\\Service\\DeployGitMetadataService())->getShortCommit(),'
                . '"theme_build_id"=>(string)Weline\\Framework\\Deploy\\StaticBuildId::current()'
                . '], JSON_UNESCAPED_SLASHES);'
            );
        $json = $this->sshJson($sshTarget, $inner);
        if (empty($json['ok'])) {
            return ['ok' => false, 'reason' => (string)($json['reason'] ?? 'origin_identity_ssh_failed')];
        }
        $payload = (array)$json['payload'];
        $commit = \trim((string)($payload['code_commit'] ?? ''));
        $theme = \trim((string)($payload['theme_build_id'] ?? ''));
        if ($commit === '' && $theme === '') {
            return ['ok' => false, 'reason' => 'origin_identity_empty'];
        }

        return ['ok' => true, 'code_commit' => $commit, 'theme_build_id' => $theme];
    }

    /**
     * 目标站 current.json 主题代次（旧 Receiver 无 HTTP theme_epochs 时，协助巡检 SSH 回读）。
     *
     * @return array{ok:bool,reason?:string,theme_epochs?:array<string,array{batch_id:string,epoch:int}>}
     */
    public function readOriginThemeEpochs(FpcWarmAssist $assist): array
    {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'origin_theme_epochs_ssh_missing'];
        }
        $inner = $this->phpBootstrapExpr($appRoot)
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r '
            . \escapeshellarg(
                'require "app/bootstrap.php";'
                . '$path=Weline\\Theme\\Service\\ThemeUpdate\\ThemeUpdateBatchService::pointerFile();'
                . 'if(!is_file($path)){echo json_encode([]);exit(0);}'
                . '$decoded=json_decode((string)file_get_contents($path),true);'
                . 'if(!is_array($decoded)){echo json_encode([]);exit(0);}'
                . '$global=max(0,(int)($decoded["epoch"]??0));'
                . '$map=is_array($decoded["map"]??null)?$decoded["map"]:[];'
                . '$out=[];'
                . 'foreach($map as $key=>$row){'
                . 'if(!is_array($row))continue;'
                . '$themeId=(int)($row["theme_id"]??0);'
                . 'if($themeId<1&&is_string($key)){$p=explode("|",$key);$themeId=(int)($p[1]??0);}'
                . 'if($themeId<1)continue;'
                . '$batch=trim((string)($row["batch_id"]??""));'
                . '$epoch=max(0,(int)($row["epoch"]??0));'
                . 'if($epoch<1&&$global>0)$epoch=$global;'
                . 'if($batch==="")continue;'
                . '$out[(string)$themeId]=["batch_id"=>$batch,"epoch"=>$epoch];'
                . '}'
                . 'ksort($out);'
                . 'echo json_encode($out,JSON_UNESCAPED_SLASHES);'
            );
        $json = $this->sshJson($sshTarget, $inner);
        if (empty($json['ok'])) {
            return ['ok' => false, 'reason' => (string)($json['reason'] ?? 'origin_theme_epochs_ssh_failed')];
        }
        $payload = (array)$json['payload'];
        $epochs = [];
        foreach ($payload as $k => $row) {
            if (!\is_array($row)) {
                continue;
            }
            $id = (string)(int)$k;
            if ((int)$id < 1) {
                continue;
            }
            $epochs[$id] = [
                'batch_id' => \trim((string)($row['batch_id'] ?? '')),
                'epoch' => \max(0, (int)($row['epoch'] ?? 0)),
            ];
        }
        \ksort($epochs);
        if ($epochs === []) {
            return ['ok' => false, 'reason' => 'origin_theme_epochs_empty'];
        }

        return ['ok' => true, 'theme_epochs' => $epochs];
    }

    /**
     * @return array{ok:bool,reason?:string,digest?:string}
     */
    public function readOriginDigest(string $sshTarget, string $appRoot, int $themeId): array
    {
        if ($themeId < 1) {
            return ['ok' => false, 'reason' => 'origin_theme_digest_theme_invalid'];
        }
        $inner = $this->phpBootstrapExpr($appRoot)
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r '
            . \escapeshellarg(
                'require "app/bootstrap.php";'
                . '$d=Weline\\Framework\\Manager\\ObjectManager::getInstance(Weline\\Theme\\Service\\ThemeUpdate\\ThemeSourceDigest::class);'
                . 'echo $d->forTheme(' . $themeId . ');'
            );
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', $sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline')]
        ));
        $text = \trim((string)($result['output'] ?? ''));
        $digest = self::parseSha256DigestFromSshOutput($text);
        if ($digest !== '') {
            return ['ok' => true, 'digest' => $digest];
        }

        return ['ok' => false, 'reason' => 'origin_theme_digest_ssh_failed:' . \substr($text, 0, 160)];
    }

    /**
     * SSH 在远端已 echo digest 后因 Connection reset 等非 0 退出时，stdout 会夹带噪音；取首个 64 位 hex。
     */
    public static function parseSha256DigestFromSshOutput(string $output): string
    {
        $output = \trim($output);
        if (\preg_match('/^[a-f0-9]{64}$/', $output)) {
            return $output;
        }
        if (\preg_match('/([a-f0-9]{64})/', $output, $m)) {
            return (string)$m[1];
        }

        return '';
    }

    /**
     * @return array{ok:bool,reason?:string,epoch?:int}
     */
    public function readOriginEpoch(string $sshTarget, string $appRoot, int $themeId): array
    {
        if ($themeId < 1) {
            return ['ok' => false, 'reason' => 'origin_theme_epoch_theme_invalid'];
        }
        $inner = $this->phpBootstrapExpr($appRoot)
            . ' "$PHPBIN" -d opcache.enable_cli=0 -r '
            . \escapeshellarg(
                'require "app/bootstrap.php";'
                . 'echo (string)Weline\\Theme\\Service\\ThemeUpdate\\ThemeUpdateRuntime::epochForTheme(' . $themeId . ');'
            );
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', $sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline')]
        ));
        $text = \trim((string)($result['output'] ?? ''));
        if ((int)($result['exit'] ?? 1) !== 0 || !\preg_match('/^[0-9]+$/', $text)) {
            return ['ok' => false, 'reason' => 'origin_theme_epoch_ssh_failed:' . \substr($text, 0, 160)];
        }
        $epoch = (int)$text;
        if ($epoch < 1) {
            return ['ok' => false, 'reason' => 'origin_theme_epoch_invalid'];
        }

        return ['ok' => true, 'epoch' => $epoch];
    }

    /**
     * @return list<string>
     */
    public function designRelativePaths(string $site): array
    {
        $rows = $this->themeRows($site);
        $paths = [];
        foreach ($rows as $row) {
            $path = \trim(\str_replace('\\', '/', (string)($row['path'] ?? '')), '/');
            if ($path === '' || \str_contains($path, '..') || \str_contains($path, '/view/theme')) {
                continue;
            }
            $paths[$path] = true;
        }

        return \array_keys($paths);
    }

    public function websiteThemeId(string $site): int
    {
        foreach ($this->themeRows($site) as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }

        return 0;
    }

    public function applyOverlayEnv(string $overlayDir): void
    {
        $overlayDir = \rtrim($overlayDir, '/\\');
        if ($overlayDir === '' || !\is_dir($overlayDir)) {
            return;
        }
        \putenv(ThemeDesignOverlay::ENV . '=' . $overlayDir);
        $_ENV[ThemeDesignOverlay::ENV] = $overlayDir;
    }

    /**
     * @return list<array{id:int,path:string,parent_id:int}>
     */
    private function themeRows(string $site): array
    {
        $profile = ($this->envProfile ?? new FpcWarmEnvProfile($this->bp))->read($site);
        $db = \is_array($profile) ? (array)($profile['db'] ?? []) : [];
        $name = (string)($db['database'] ?? '');
        if ($name === '') {
            return [];
        }
        $type = \strtolower((string)($db['type'] ?? 'mysql'));
        $prefix = (string)($db['prefix'] ?? 'w_');
        $host = (string)($db['hostname'] ?? '127.0.0.1');
        $port = (string)($db['hostport'] ?? '3306');
        $dsn = $type === 'pgsql'
            ? ('pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name)
            : ('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8');
        try {
            $pdo = new \PDO($dsn, (string)($db['username'] ?? ''), (string)($db['password'] ?? ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
            $apps = $pdo->query('SELECT reference_json FROM ' . $prefix . 'websites_theme_application')->fetchAll(\PDO::FETCH_COLUMN);
            $themeId = 0;
            foreach ((array)$apps as $json) {
                $ref = \json_decode((string)$json, true);
                $id = (int)($ref['theme_id'] ?? 0);
                if ($id > 0) {
                    $themeId = $id;
                    break;
                }
            }
            if ($themeId < 1) {
                return [];
            }
            $rows = [];
            $guard = 0;
            while ($themeId > 0 && $guard < 8) {
                $stmt = $pdo->prepare('SELECT id, path, parent_id FROM ' . $prefix . 'weline_theme WHERE id = ?');
                $stmt->execute([$themeId]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                if (!\is_array($row)) {
                    break;
                }
                $rows[] = [
                    'id' => (int)$row['id'],
                    'path' => (string)$row['path'],
                    'parent_id' => (int)$row['parent_id'],
                ];
                $themeId = (int)$row['parent_id'];
                $guard++;
            }

            return $rows;
        } catch (\Throwable) {
            return [];
        }
    }

    private function phpBootstrapExpr(string $appRoot): string
    {
        return 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline');
    }

    /**
     * @return array{ok:bool,reason?:string,payload?:array<string,mixed>}
     */
    private function sshJson(string $sshTarget, string $inner): array
    {
        $result = ($this->runner)(\array_merge(
            ['ssh'],
            FpcWarmSshLaneService::sshMuxOptions(),
            ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', $sshTarget, FpcWarmSshLaneService::wrapDeployUser($inner, 'weline')]
        ));
        $text = \trim((string)($result['output'] ?? ''));
        $json = \json_decode($text, true);
        if ((int)($result['exit'] ?? 1) !== 0 || !\is_array($json)) {
            return ['ok' => false, 'reason' => 'origin_identity_ssh_failed:' . \substr($text, 0, 160)];
        }

        return ['ok' => true, 'payload' => $json];
    }

    /**
     * @param array<int,string> $argv
     * @return array{exit:int,output:string}
     */
    private function defaultRunner(array $argv): array
    {
        $cmd = '';
        foreach ($argv as $i => $arg) {
            $cmd .= ($i === 0 ? '' : ' ') . \escapeshellarg((string)$arg);
        }
        $out = [];
        $exit = 0;
        \exec($cmd . ' 2>&1', $out, $exit);

        return ['exit' => $exit, 'output' => \implode("\n", $out)];
    }
}
