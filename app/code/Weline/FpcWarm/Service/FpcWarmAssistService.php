<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\FpcWarm\Model\FpcWarmAssist;
use Weline\FpcWarm\Model\FpcWarmJob;

/**
 * 「帮别人预热」：填 token → register 解析目标身份 → 生成本地烘焙 env → 立即/中断预热。
 *
 * 不维护绑定状态机：填了 token+地址就是能力，token 轮换即旧接入失效。
 */
final class FpcWarmAssistService
{
    private readonly string $bp;
    private readonly FpcWarmEnvProfile $envProfile;

    public function __construct(?string $bp = null, ?FpcWarmEnvProfile $envProfile = null)
    {
        $this->bp = $bp ?? (string)\BP;
        $this->envProfile = $envProfile ?? new FpcWarmEnvProfile($this->bp);
    }

    /**
     * 登记一条协助关系。
     *
     * @param array{website_code:string,origin:string,domains:list<string>,code_commit:string,theme_build_id:string} $identity
     *        目标身份（线上 register 回告，或本地直连线上库时从库中解析）
     * @param array{database:array{host:string,port:int,name:string,user:string,password:string}} $database 线上只读库
     * @return array{ok:bool,assist_id?:int,reason?:string}
     */
    public function register(string $syncUrl, string $token, array $identity, array $database, string $syncHost = ''): array
    {
        $syncUrl = \rtrim(\trim($syncUrl), '/');
        $websiteCode = \trim((string)($identity['website_code'] ?? ''));
        $origin = \rtrim(\trim((string)($identity['origin'] ?? '')), '/');
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        if ($syncUrl === '' || $token === '' || $websiteCode === '' || $host === '') {
            return ['ok' => false, 'reason' => 'register_input_incomplete'];
        }

        // 本地烘焙环境（连线上只读库 + Host=线上域名），主 env.php 绝不写。
        // 兼容两种入参形状：{host,port,name,user,password} 或 {database:{...}}（嵌套时自动展开）。
        $dbConn = isset($database['database']) && \is_array($database['database'])
            ? $database['database']
            : $database;
        $dbConn = [
            'host' => (string)($dbConn['host'] ?? $dbConn['hostname'] ?? ''),
            'port' => (int)($dbConn['port'] ?? $dbConn['hostport'] ?? 5432),
            'name' => (string)($dbConn['name'] ?? $dbConn['database'] ?? ''),
            'user' => (string)($dbConn['user'] ?? $dbConn['username'] ?? ''),
            'password' => (string)($dbConn['password'] ?? ''),
            'type' => (string)($dbConn['type'] ?? 'pgsql'),
            'prefix' => (string)($dbConn['prefix'] ?? 'w_'),
        ];
        if ($dbConn['host'] === '' || $dbConn['name'] === '') {
            return ['ok' => false, 'reason' => 'database_incomplete'];
        }

        $envOk = $this->envProfile->write($websiteCode, [
            'host' => $host,
            'origin' => $origin,
            'database' => $dbConn,
        ]);
        if (!$envOk) {
            return ['ok' => false, 'reason' => 'env_profile_write_failed'];
        }

        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $existing = $assist->reset()
            ->where(FpcWarmAssist::schema_fields_TARGET_ORIGIN, $origin)
            ->limit(1)
            ->select()
            ->fetchArray();

        $now = \date('Y-m-d H:i:s');
        if (!empty($existing[0])) {
            $assist->reset()->load((int)$existing[0][FpcWarmAssist::schema_fields_ID]);
        } else {
            // 默认走 ssh 通道；ssh 不可用时 push 会自动回退到 online。
            $assist->clearData()
                ->setData(FpcWarmAssist::schema_fields_CREATED_AT, $now)
                ->setData(FpcWarmAssist::schema_fields_MODE, 'ssh');
        }
        $assist->setData(FpcWarmAssist::schema_fields_TARGET_WEBSITE, $websiteCode)
            ->setData(FpcWarmAssist::schema_fields_TARGET_ORIGIN, $origin)
            ->setData(FpcWarmAssist::schema_fields_TARGET_DOMAINS, \json_encode(
                \array_values((array)($identity['domains'] ?? [$host])),
                \JSON_UNESCAPED_SLASHES
            ))
            ->setData(FpcWarmAssist::schema_fields_SYNC_URL, $syncUrl)
            ->setData(FpcWarmAssist::schema_fields_TOKEN_SECRET, $this->sealToken($token))
            ->setData(FpcWarmAssist::schema_fields_CODE_COMMIT, (string)($identity['code_commit'] ?? ''))
            ->setData(FpcWarmAssist::schema_fields_THEME_BUILD_ID, (string)($identity['theme_build_id'] ?? ''))
            ->setData(FpcWarmAssist::schema_fields_SSH_APP_ROOT, \rtrim((string)($identity['app_root'] ?? ''), '\\/'))
            ->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_REGISTERED)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, $now)
            ->save();

        return ['ok' => true, 'assist_id' => (int)$assist->getId()];
    }

    /**
     * 一键登记：只给「同步地址 + token」，身份与库配置全部由线上 register 回告获取。
     * 协助方无需手填站点/域名/库参数——这正是 token 的用途。
     *
     * @return array{ok:bool,assist_id?:int,reason?:string,identity?:array<string,mixed>}
     */
    public function registerFromToken(string $syncUrl, string $token, string $syncHost = '', array $dbOverride = []): array
    {
        $syncUrl = \rtrim(\trim($syncUrl), '/');
        $token = \trim($token);
        if ($syncUrl === '' || $token === '') {
            return ['ok' => false, 'reason' => 'sync_url_or_token_empty'];
        }

        $handshake = $this->handshake($syncUrl, $token, $syncHost);
        if (empty($handshake['ok'])) {
            return ['ok' => false, 'reason' => 'handshake_failed:' . (string)($handshake['error'] ?? '')];
        }

        $dbConfig = (array)($handshake['db_config'] ?? []);
        if ($dbConfig === []) {
            return ['ok' => false, 'reason' => 'handshake_missing_db_config'];
        }
        $database = ['database' => [
            'host' => (string)($dbConfig['host'] ?? '127.0.0.1'),
            'port' => (int)($dbConfig['port'] ?? 5432),
            'name' => (string)($dbConfig['name'] ?? ''),
            'user' => (string)($dbConfig['user'] ?? ''),
            'password' => (string)($dbConfig['password'] ?? ''),
            'prefix' => (string)($dbConfig['prefix'] ?? 'w_'),
            'type' => (string)($dbConfig['type'] ?? 'pgsql'),
        ]];
        // 本机协助线上：允许用隧道地址/只读账号覆盖回告的库连接（如 127.0.0.1:13306 + weline_fpc_ro）。
        foreach (['host', 'port', 'name', 'user', 'password', 'type', 'prefix'] as $field) {
            if (!isset($dbOverride[$field]) || \trim((string)$dbOverride[$field]) === '') {
                continue;
            }
            $database['database'][$field] = $field === 'port' ? (int)$dbOverride[$field] : (string)$dbOverride[$field];
        }

        $identity = [
            'website_code' => (string)($handshake['website_code'] ?? ''),
            'origin' => (string)($handshake['primary_origin'] ?? ''),
            'domains' => (array)($handshake['domains'] ?? []),
            'code_commit' => (string)($handshake['code_commit'] ?? ''),
            'theme_build_id' => (string)($handshake['theme_build_id'] ?? ''),
            'app_root' => (string)($handshake['app_root'] ?? ''),
        ];

        $result = $this->register($syncUrl, $token, $identity, $database);
        // 回环 sync 时记录 Host 供后续 push 使用（存到 assist 的 target_origin 已有，无需额外）
        if (!empty($result['ok'])) {
            $result['identity'] = $identity;
        }

        return $result;
    }

    /**
     * 调线上 register 端点，取回站点身份 + 完整库差异配置。
     *
     * @return array<string,mixed>
     */
    private function handshake(string $syncUrl, string $token, string $host = ''): array
    {
        $url = \rtrim($syncUrl, '/') . '?action=register';
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        // WLS attack_guard 拦默认 curl UA（server.request.attack_guard 403），显式声明调用方。
        $headers[] = 'User-Agent: WelineFpcWarm/1.0';
        if ($host !== '') {
            $headers[] = 'Host: ' . $host;
        }
        // 线上站点在负载高时 register 可达十几秒（实测 2.4s~14.4s），30s 会偶发超时。
        $http = FpcWarmCooperativeHttp::get($url, $headers, 60, 10);
        $resp = $http['body'];
        $status = $http['status'];
        $err = $http['error'];
        if ($resp === '' && $err !== '') {
            return ['ok' => false, 'error' => 'curl:' . $err];
        }
        $json = \json_decode($resp, true);
        if ($status < 200 || $status >= 300 || !\is_array($json)) {
            return ['ok' => false, 'error' => 'http_' . $status];
        }
        if (empty($json['ok'])) {
            return ['ok' => false, 'error' => (string)($json['error'] ?? 'register_refused')];
        }

        return $json;
    }

    /**
     * 在指定烘焙环境（临时库 + 独立状态命名空间）里跑 `theme:update site`（按构建输入摘要收敛，不加 -f）。
     *
     * @return array{ok:bool,reason?:string,themes?:list<array<string,mixed>>}
     */
    private function compileSiteThemesInEnv(string $websiteCode, string $envFile): array
    {
        if (!\is_file($envFile)) {
            return ['ok' => false, 'reason' => 'theme_compile_env_missing'];
        }
        $cmd = [
            \PHP_BINARY,
            '-d', 'opcache.enable_cli=0',
            $this->bp . 'bin' . \DIRECTORY_SEPARATOR . 'w',
            'theme:update',
            'site',
            '--site=' . $websiteCode,
        ];
        $env = \getenv();
        $env['WELINE_ENV_FILE'] = $envFile;
        $proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->bp, $env);
        if (!\is_resource($proc)) {
            return ['ok' => false, 'reason' => 'theme_compile_spawn_failed'];
        }
        \fclose($pipes[0]);
        $stdout = (string)\stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        $exit = \proc_close($proc);

        $result = null;
        foreach (\preg_split('/\R/', $stdout) ?: [] as $line) {
            $pos = \strpos($line, \Weline\Theme\Console\Theme\Update::SITE_RESULT_PREFIX);
            if ($pos !== false) {
                $result = \json_decode(\substr($line, $pos + \strlen(\Weline\Theme\Console\Theme\Update::SITE_RESULT_PREFIX)), true);
            }
        }
        if (!\is_array($result)) {
            $tail = \trim(\substr(\trim($stdout), -400));

            return ['ok' => false, 'reason' => 'theme_compile_no_result:exit=' . $exit . ($tail !== '' ? ':' . $tail : '')];
        }
        if ($exit !== 0 && !empty($result['ok'])) {
            return ['ok' => false, 'reason' => 'theme_compile_exit_' . $exit];
        }

        return $result;
    }

    /**
     * 立即预热：解析目标 → 调用 SenderService。
     *
     * @return array<string,mixed>
     */
    public function warm(int $assistId, ?callable $onProgress = null, ?callable $shouldStop = null, array $options = []): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        $prevStatus = (string)$assist->getData(FpcWarmAssist::schema_fields_STATUS);
        $force = !empty($options['force']) || $assist->isForceActive();

        // 数据源门禁：必须读本站本机主从从库（不再允许直连线上库）。
        // 从库未建/断流/落后时拒绝预热，避免把陈旧或远端数据渲染后推上生产。
        $replication = new FpcWarmReplicationService($this->bp, $this->envProfile);
        $replica = $replication->assertWarmReplica(
            (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE)
        );
        if (empty($replica['ok'])) {
            return ['ok' => false, 'reason' => (string)$replica['reason']];
        }

        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        // 要渲染时：从从库复制一个临时库，主题编译与渲染都连它（从库只读，绝不写回）；
        // 本次预热结束（成功/失败/中断）即删除临时库与其本地运行态，下次重新复制。
        $renders = empty($options['dry_run']) && empty($options['push_only']);
        $renderEnvFile = '';
        if ($renders) {
            try {
                $clone = $replication->openWarmClone($websiteCode);
            } catch (\Throwable $e) {
                return ['ok' => false, 'reason' => 'warm_clone_failed:' . $e->getMessage()];
            }
            if (empty($clone['ok'])) {
                return ['ok' => false, 'reason' => 'warm_clone_failed:' . (string)$clone['reason']];
            }
            $renderEnvFile = (string)$clone['env_file'];
            if ($onProgress !== null) {
                $onProgress(['ok' => true, 'path' => 'warm clone ' . $clone['database'] . ' tables=' . $clone['tables'] . ' ' . $clone['seconds'] . 's']);
            }
        }

        try {
            return $this->warmWithRenderEnv($assist, $assistId, $websiteCode, $origin, $host, $prevStatus, $force, $renderEnvFile, $onProgress, $shouldStop, $options);
        } finally {
            try {
                if ($renders) {
                    $replication->closeWarmClone($websiteCode);
                }
            } finally {
                $this->releaseWarmHeapInHostWorker();
            }
        }
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function warmWithRenderEnv(
        FpcWarmAssist $assist,
        int $assistId,
        string $websiteCode,
        string $origin,
        string $host,
        string $prevStatus,
        bool $force,
        string $renderEnvFile,
        ?callable $onProgress,
        ?callable $shouldStop,
        array $options
    ): array {
        // 渲染前先把本机该站主题编译到可用（强制预热同样执行）：渲染产出的
        // theme-head/widget-assets 包与静态路径都取自本机主题产物。
        // 编译与渲染同库（临时库）同状态命名空间；按构建输入摘要收敛：输入未变且本机已有该代次产物则零编译，
        // 本机缺产物只补齐当前代次，输入变了才增量构建新代次。
        // 页面烘焙所在的代次（批次号 + 世代 + 输入摘要）随包上送；目标站沿用同一代次后才导入。
        $themeBatches = [];
        if ($renderEnvFile !== '') {
            $compiled = $this->compileSiteThemesInEnv($websiteCode, $renderEnvFile);
            if (empty($compiled['ok'])) {
                return ['ok' => false, 'reason' => 'local_' . (string)($compiled['reason'] ?? 'theme_compile_failed')];
            }
            foreach ((array)$compiled['themes'] as $t) {
                $themeBatches[(string)(int)$t['theme_id']] = [
                    'batch_id' => (string)($t['batch_id'] ?? ''),
                    'epoch' => (int)($t['epoch'] ?? 0),
                    'source_digest' => (string)($t['source_digest'] ?? ''),
                ];
                if ($onProgress !== null) {
                    $onProgress([
                        'ok' => true,
                        'path' => 'theme#' . (int)$t['theme_id'] . ' ' . (string)($t['outcome'] ?? '') . ' ' . (string)($t['batch_id'] ?? '')
                            . ' epoch=' . (int)($t['epoch'] ?? 0),
                    ]);
                }
            }
        }

        $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_RUNNING)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
            ->save();

        // 协助期间暂停线上预热池（账本 assist_pause）；activate 成功或中断时恢复。
        $poolGate = new FpcWarmPoolGate($this->bp);
        $poolGate->pause($websiteCode, 'assist-' . $assistId . '-' . \date('YmdHis'));

        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        try {
            $result = $sender->run([
                'render_env_file' => $renderEnvFile,
                'theme_batches' => $themeBatches,
                'assist_id' => $assistId,
                'website_code' => $websiteCode,
                'origin' => $origin,
                'host' => $host,
                'limit' => (int)($options['limit'] ?? 0),
                'concurrency' => (int)($options['concurrency'] ?? 0),
                'timeout' => (int)($options['timeout'] ?? 0),
                'batch' => (int)($options['batch'] ?? 0),
                'category' => (string)($options['category'] ?? ''),
                'categories' => (array)($options['categories'] ?? []),
                'scope' => (string)($options['scope'] ?? ''),
                'retry_paths' => (array)($options['retry_paths'] ?? []),
                'fresh' => (int)($options['fresh'] ?? 0),
                'push_only' => (int)($options['push_only'] ?? 0),
                'missing_only' => (int)($options['missing_only'] ?? 0),
                'dry_run' => (int)($options['dry_run'] ?? 0),
                'force' => $force ? 1 : 0,
            ], $onProgress, $shouldStop);
        } finally {
            // 预热完成（成功或失败）即恢复预热池：池子续跑时会跳过已标 fpc_warm 的 loc。
            $poolGate->resume($websiteCode);
        }

        // 渲染完成只代表「待回传」：真正 done 要等 push+activate；失败态才置 failed。
        $reason = (string)($result['reason'] ?? '');
        if (!empty($result['ok'])) {
            $nextStatus = match (true) {
                $reason === 'render_complete_pending_push' => FpcWarmAssist::STATUS_PUSHING,
                \in_array($reason, ['dry_run', 'nothing_missing', 'nothing_failed'], true) => $prevStatus,
                default => FpcWarmAssist::STATUS_DONE,
            };
        } else {
            $nextStatus = $reason === 'interrupted' ? FpcWarmAssist::STATUS_STOPPED : FpcWarmAssist::STATUS_FAILED;
        }
        $assist->setData(FpcWarmAssist::schema_fields_STATUS, $nextStatus)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))->save();
        $this->invalidateInventory($assistId);

        return $result;
    }

    /**
     * 后台异步执行 warm / push / 失败重试：Web 请求只拉起 detached CLI 子进程。
     *
     * 整站预热是分钟级重活，同步跑在常驻 Worker 里既会撞 90s 网关读超时，
     * 又会因堆峰值触发 WLS 内存准入 503。子进程走 CLI（无准入），
     * 进度由任务表/状态文件回写，页面刷新即可看到。
     *
     * @param array<string,mixed> $options 与 warm() 同名选项
     * @return array{ok:bool,reason?:string,log?:string,pid?:int}
     */
    public function spawnBackground(int $assistId, string $action, array $options = []): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $args = [$action, '--assist-id=' . $assistId];
        if ($action === 'replication') {
            $args[] = '--op=panel';
        }
        if ($action === 'warm') {
            $scope = (string)($options['scope'] ?? '');
            if ($scope !== '') {
                $args[] = '--scope=' . $scope;
            }
            $categories = (array)($options['categories'] ?? []);
            if ($categories !== []) {
                $args[] = '--categories=' . \implode(',', \array_map('strval', $categories));
            }
            $domains = (array)($options['domains'] ?? []);
            if ($domains !== []) {
                $args[] = '--domains=' . \implode(',', \array_map('strval', $domains));
            }
            if ((int)($options['limit'] ?? 0) > 0) {
                $args[] = '--limit=' . (int)$options['limit'];
            }
            foreach (['fresh' => '--fresh', 'force' => '--force', 'dry_run' => '--dry-run'] as $key => $flag) {
                if (!empty($options[$key])) {
                    $args[] = $flag;
                }
            }
        } elseif ((int)($options['force'] ?? 0) === 1 || $assist->isForceActive()) {
            $args[] = '--force';
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $dir = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm';
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $stamp = \date('YmdHis');
        $log = $dir . \DIRECTORY_SEPARATOR . 'ui-' . \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site)
            . '-' . $action . '-' . $stamp . '.log';
        // WLS worker 会回收 shell `nohup ... &` 子进程（Queue 同款坑）：
        // 必须走 Processer 的脱离式 argv 启动器，子进程才能活过请求生命周期。
        $argv = [\PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'mysqlnd.net_read_timeout=120', '-d', 'mysqlnd.net_connect_timeout=10',
            \rtrim($this->bp, '\\/') . '/bin/w', 'fpc:warm'];
        foreach ($args as $arg) {
            $argv[] = $arg;
        }
        $identity = 'fpc:warm ' . $action . ' --assist-id=' . $assistId
            . ' --name=fpcwarm-' . $assistId . '-' . $action . '-' . $stamp;
        try {
            $pid = \Weline\Framework\System\Process\Processer::createDetachedPhpArgv(
                $argv,
                \rtrim($this->bp, '\\/'),
                $identity,
                true,
                $log,
                $log
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => 'spawn_exception:' . $e->getMessage()];
        }
        $statusChanging = !\in_array($action, ['inventory', 'replication'], true);
        if ($pid > 0 && $statusChanging) {
            // 立即标记状态，让页面重定向/SSE 能马上看到“已启动”。
            $next = $action === 'push' ? FpcWarmAssist::STATUS_PUSHING : FpcWarmAssist::STATUS_RUNNING;
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, $next)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();

            if ($action === 'warm') {
                $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', $site) ?: 'default';
                $isFresh = !empty($options['fresh']) || !empty($options['force']);
                if ($isFresh) {
                    $base = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR;
                    @\unlink($base . $safe . '.warm-state.json');
                    @\unlink($base . $safe . '.render-complete.deploy');
                }
                // 立即创建排队任务行，页面/SSE 第一时间能看到“排队中/待盘点”而不是旧任务。
                try {
                    /** @var \Weline\FpcWarm\Model\FpcWarmJob $job */
                    $job = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmJob::class);
                    $job->clearData()
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_DEPLOY_ID, 'queued-' . $safe . '-' . \date('YmdHis'))
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmJob::STATUS_QUEUED)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_TOTAL, 0)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_RENDERED, 0)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_PUSHED, 0)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_FAILED, 0)
                        ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_CREATED_AT, \date('Y-m-d H:i:s'))
                        ->save();
                } catch (\Throwable $e) {
                    // 不阻断启动
                }
            }
        }

        return $pid > 0
            ? ['ok' => true, 'log' => $log, 'pid' => $pid]
            : ['ok' => false, 'reason' => 'spawn_failed'];
    }

    /**
     * 盘点线上增量：总页数/已预热/未预热/过期/失败（按分类）。
     *
     * @param list<string> $categories
     * @return array<string,mixed>
     */
    public function inventory(int $assistId, array $categories = [], bool $force = false): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $cacheFile = $this->inventoryCachePath($assistId, $categories);
        if (!$force && \is_file($cacheFile) && (\time() - (int)@\filemtime($cacheFile)) < 60) {
            $cached = \json_decode((string)@\file_get_contents($cacheFile), true);
            if (\is_array($cached) && !empty($cached['ok'])) {
                return $cached;
            }
        }
        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        $inventory = $sender->inventory($assist, $categories);
        if (empty($inventory['ok'])) {
            @\unlink($this->inventoryPendingPath($assistId));

            return $inventory;
        }
        $inventory['outbox_pending'] = $this->outboxPending($assistId);
        $inventory['assist_status'] = (string)$assist->getData(FpcWarmAssist::schema_fields_STATUS);
        $inventory['last_job'] = $this->lastJob($assistId);
        $dir = \dirname($cacheFile);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents($cacheFile, \json_encode($inventory, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), \LOCK_EX);
        @\unlink($this->inventoryPendingPath($assistId));

        return $inventory;
    }

    /**
     * 后台 AJAX 盘点：命中短缓存立刻返回；否则拉起 CLI 写缓存，避免请求 Fiber 上 curl 120s。
     *
     * @return array<string,mixed>
     */
    public function inventoryForHttp(int $assistId, bool $force = false): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $cacheFile = $this->inventoryCachePath($assistId, []);
        $cached = $this->readInventoryCacheFile($cacheFile);
        $pendingFile = $this->inventoryPendingPath($assistId);
        $inflight = \is_file($pendingFile) && (\time() - (int)@\filemtime($pendingFile)) < 90;
        if (!$force && !$inflight && $cached !== null && (\time() - (int)@\filemtime($cacheFile)) < 60) {
            return $cached;
        }
        if (!$inflight) {
            $dir = \dirname($pendingFile);
            if (!\is_dir($dir)) {
                @\mkdir($dir, 0775, true);
            }
            @\file_put_contents($pendingFile, (string)\time(), \LOCK_EX);
            $spawn = $this->spawnBackground($assistId, 'inventory', ['force' => 1]);
            if (empty($spawn['ok'])) {
                @\unlink($pendingFile);

                return ['ok' => false, 'reason' => 'inventory_spawn_failed:' . (string)($spawn['reason'] ?? '')];
            }
        }
        $out = $cached ?? ['ok' => true, 'assist_id' => $assistId];
        $out['pending'] = true;
        $out['ok'] = true;
        return $out;
    }

    private function inventoryPendingPath(int $assistId): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache'
            . \DIRECTORY_SEPARATOR . 'fpcwarm' . \DIRECTORY_SEPARATOR . 'inventory-' . $assistId . '.pending';
    }

    /** @return array<string,mixed>|null */
    private function readInventoryCacheFile(string $cacheFile): ?array
    {
        if (!\is_file($cacheFile)) {
            return null;
        }
        $cached = \json_decode((string)@\file_get_contents($cacheFile), true);

        return \is_array($cached) && !empty($cached['ok']) ? $cached : null;
    }

    /** 清掉盘点缓存（预热/回传/清理后数据已变）。 */
    public function invalidateInventory(int $assistId): void
    {
        foreach ((array)\glob($this->inventoryCachePath($assistId, []) . '*') as $file) {
            if (\is_file((string)$file)) {
                @\unlink((string)$file);
            }
        }
    }

    /** @param list<string> $categories */
    private function inventoryCachePath(int $assistId, array $categories): string
    {
        $suffix = $categories === [] ? '' : '-' . \substr(\sha1(\implode(',', $categories)), 0, 8);

        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache'
            . \DIRECTORY_SEPARATOR . 'fpcwarm' . \DIRECTORY_SEPARATOR . 'inventory-' . $assistId . $suffix . '.json';
    }

    /**
     * 失败重试：台账 pending 且可重试的页，按分类选择性重烤。
     *
     * @param list<string> $categories
     * @return array<string,mixed>
     */
    public function retryFailed(int $assistId, array $categories = []): array
    {
        return $this->warm($assistId, null, null, [
            'scope' => 'failed',
            'categories' => $categories,
        ]);
    }

    /**
     * 预热是单个 HTTP 请求内的重任务：整站 loc 清单（十万级）常驻数组 + 渲染 HTML 流，
     * 实测 Worker 峰值可达 memory_limit 的近九成（完整 READY 预热约 900MB）。
     * Worker 是常驻进程，请求结束不会把 Zend 竞技场页归还给系统；不主动退役时，
     * 该进程会长期停在「准入拒绝带」里对新请求回 503，直到内存 tick 把它推过 drain 带。
     *
     * 这里在预热收尾（成功/失败/中断都走 finally）显式申请 planned recycle：
     * 响应照常回给后台页，共享监听由 Master 新优先接管，峰值堆随旧进程消亡。
     * CLI 预热（非持久运行时）不做任何事；Server 模块未加载时静默跳过。
     */
    private function releaseWarmHeapInHostWorker(): void
    {
        try {
            if (!\class_exists(\Weline\Framework\Runtime\Runtime::class)
                || !\Weline\Framework\Runtime\Runtime::isPersistent()
            ) {
                return;
            }
            if (!\class_exists(\Weline\Server\Service\WorkerResponseMemoryGuard::class)) {
                return;
            }
            // memory_pressure_ 前缀 = 内存类退役族：Master 走「新优先」planned recycle，
            // 不会立即掐断在途兄弟请求。
            \Weline\Server\Service\WorkerResponseMemoryGuard::requestDrainAfterResponse(
                'memory_pressure_warm_release'
            );
        } catch (\Throwable) {
            // 退役申请只是资源回收，绝不能影响预热结果。
        }
    }

    /** 持续回传 outbox 并在完成后激活线上（传一批清一批）。 */
    public function push(int $assistId, array $options = []): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $prevStatus = (string)$assist->getData(FpcWarmAssist::schema_fields_STATUS);
        $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_PUSHING)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
            ->save();
        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        $force = !empty($options['force']) || $assist->isForceActive();
        $res = $sender->drainOutboxAndActivate(
            $assist,
            $websiteCode,
            $origin,
            $host,
            $options['should_stop'] ?? null,
            null,
            (int)($options['throttle'] ?? 0),
            (bool)($options['wait_for_renderer'] ?? false),
            $force
        );
        $reason = (string)($res['reason'] ?? '');
        if (!empty($res['ok'])) {
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_DONE)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        } elseif (\in_array($reason, ['nothing_to_push', 'render_incomplete', 'site_push_busy', 'interrupted'], true)) {
            // 无待传/渲染未完成/站点忙/被中断：非致命，不把协助状态打成 failed。
            $keep = $reason === 'interrupted' ? FpcWarmAssist::STATUS_STOPPED : $prevStatus;
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, $keep)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        } else {
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_FAILED)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        }
        $this->invalidateInventory($assistId);

        return $res;
    }

    /** 按分类清理线上 FPC/CDN（触发线上 purge 端点）。 */
    public function purge(int $assistId, array $options = []): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $categories = (array)($options['categories'] ?? []);
        if ($categories === [] && (string)($options['category'] ?? '') !== '') {
            $categories = [(string)$options['category']];
        }
        $cdn = !isset($options['cdn']) || (bool)$options['cdn'];
        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        $result = $sender->remotePurge($assist, $categories, $cdn);
        $this->invalidateInventory($assistId);

        return $result;
    }

    /** 回传队列里还没传出去的页数（队列行传完即删）。 */
    public function outboxPending(int $assistId): int
    {
        if ($assistId <= 0) {
            return 0;
        }
        try {
            /** @var \Weline\FpcWarm\Model\FpcWarmOutbox $outbox */
            $outbox = ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmOutbox::class);
            $rows = $outbox->reset()
                ->where(\Weline\FpcWarm\Model\FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
                ->where(\Weline\FpcWarm\Model\FpcWarmOutbox::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmOutbox::STATUS_PENDING)
                ->select()
                ->fetchArray();

            return \count((array)$rows);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<string,mixed>|null */
    public function lastJob(int $assistId): ?array
    {
        if ($assistId <= 0) {
            return null;
        }
        try {
            /** @var FpcWarmJob $job */
            $job = ObjectManager::getInstance(FpcWarmJob::class);
            $rows = $job->reset()
                ->where(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
                ->order(FpcWarmJob::schema_fields_ID, 'DESC')
                ->limit(1)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return null;
        }
        if (empty($rows[0])) {
            return null;
        }
        $r = $rows[0];

        return [
            'job_id' => (int)($r[FpcWarmJob::schema_fields_ID] ?? 0),
            'deploy_id' => (string)($r[FpcWarmJob::schema_fields_DEPLOY_ID] ?? ''),
            'status' => (string)($r[FpcWarmJob::schema_fields_STATUS] ?? ''),
            'total' => (int)($r[FpcWarmJob::schema_fields_TOTAL] ?? 0),
            'rendered' => (int)($r[FpcWarmJob::schema_fields_RENDERED] ?? 0),
            'pushed' => (int)($r[FpcWarmJob::schema_fields_PUSHED] ?? 0),
            'failed' => (int)($r[FpcWarmJob::schema_fields_FAILED] ?? 0),
            'created_at' => (string)($r[FpcWarmJob::schema_fields_CREATED_AT] ?? ''),
        ];
    }

    /** 每个 assist 的待重试失败数（列表页展示/按钮可见性用）。 */
    public function failurePendingCount(int $assistId): int
    {
        if ($assistId <= 0) {
            return 0;
        }
        try {
            /** @var \Weline\FpcWarm\Model\FpcWarmFailure $model */
            $model = ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmFailure::class);
            $rows = $model->reset()
                ->where(\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_ASSIST_ID, $assistId)
                ->where(\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmFailure::STATUS_PENDING)
                ->limit(5000)
                ->select()
                ->fetchArray();

            return \count((array)$rows);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 失败列表（弹窗查看）：支持关键字搜索与分页。
     *
     * @return array{ok:bool,items:list<array<string,mixed>>,total:int,page:int,page_size:int,pages:int,keyword:string,status:string}
     */
    public function listFailures(int $assistId, string $keyword = '', int $page = 1, int $pageSize = 20, string $status = ''): array
    {
        $page = \max(1, $page);
        $pageSize = \max(1, \min(100, $pageSize));
        $keyword = \trim($keyword);
        $status = \trim($status);
        $result = [
            'ok' => true,
            'items' => [],
            'total' => 0,
            'page' => $page,
            'page_size' => $pageSize,
            'pages' => 1,
            'keyword' => $keyword,
            'status' => $status,
        ];
        if ($assistId <= 0) {
            $result['ok'] = false;
            return $result;
        }
        try {
            /** @var \Weline\FpcWarm\Model\FpcWarmFailure $model */
            $model = ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmFailure::class);
            $q = $model->reset()
                ->where(\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_ASSIST_ID, $assistId);
            if ($status !== '') {
                $q = $q->where(\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_STATUS, $status);
            }
            $rows = $q->order(\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_ID, 'DESC')
                ->limit(2000)
                ->select()
                ->fetchArray();
        } catch (\Throwable $e) {
            $result['ok'] = false;
            $result['error'] = $e->getMessage();
            return $result;
        }

        $items = [];
        foreach ((array)$rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $path = (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_PATH] ?? '');
            $reason = (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_REASON] ?? '');
            $category = (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_CATEGORY] ?? '');
            if ($keyword !== '') {
                $hay = $path . "\n" . $reason . "\n" . $category;
                if (\stripos($hay, $keyword) === false) {
                    continue;
                }
            }
            $items[] = [
                'id' => (int)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_ID] ?? 0),
                'path' => $path,
                'category' => $category,
                'reason' => $reason,
                'exit_code' => (int)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_EXIT_CODE] ?? 0),
                'retryable' => (int)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_RETRYABLE] ?? 1),
                'status' => (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_STATUS] ?? ''),
                'deploy_id' => (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_DEPLOY_ID] ?? ''),
                'created_at' => (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_CREATED_AT] ?? ''),
                'updated_at' => (string)($row[\Weline\FpcWarm\Model\FpcWarmFailure::schema_fields_UPDATED_AT] ?? ''),
            ];
        }

        $total = \count($items);
        $pages = \max(1, (int)\ceil($total / $pageSize));
        $page = \min($page, $pages);
        $offset = ($page - 1) * $pageSize;
        $result['total'] = $total;
        $result['pages'] = $pages;
        $result['page'] = $page;
        $result['items'] = \array_slice($items, $offset, $pageSize);

        return $result;
    }

    /**
     * 只握手不登记：用地址+token 拉取线上站点身份（与支持的模式）供确认弹窗使用。
     *
     * @return array{ok:bool,reason?:string,identity?:array<string,mixed>,modes?:list<string>}
     */
    public function preview(string $syncUrl, string $token, string $syncHost = ''): array
    {
        $syncUrl = \rtrim(\trim($syncUrl), '/');
        $token = \trim($token);
        if ($syncUrl === '' || $token === '') {
            return ['ok' => false, 'reason' => 'sync_url_or_token_empty'];
        }
        $handshake = $this->handshake($syncUrl, $token, $syncHost);
        if (empty($handshake['ok'])) {
            return ['ok' => false, 'reason' => 'handshake_failed:' . (string)($handshake['error'] ?? '')];
        }

        return [
            'ok' => true,
            'identity' => [
                'website_code' => (string)($handshake['website_code'] ?? ''),
                'origin' => (string)($handshake['primary_origin'] ?? ''),
                'domains' => \array_values((array)($handshake['domains'] ?? [])),
                'code_commit' => (string)($handshake['code_commit'] ?? ''),
                'theme_build_id' => (string)($handshake['theme_build_id'] ?? ''),
            ],
            'modes' => \array_values((array)($handshake['modes'] ?? ['online'])),
        ];
    }

    /**
     * 登记后按用户在确认弹窗里的选择落库（域名集合 + 模式）。
     *
     * @param list<string> $domains
     */
    public function applySelection(int $assistId, array $domains, string $mode, ?string $sshTarget = null): bool
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return false;
        }
        $domains = \array_values(\array_filter(\array_unique(\array_map(
            static fn ($d): string => \strtolower(\trim((string)$d)),
            $domains
        )), static fn (string $d): bool => $d !== ''));
        if ($domains !== []) {
            $assist->setData(FpcWarmAssist::schema_fields_TARGET_DOMAINS, \json_encode($domains, \JSON_UNESCAPED_SLASHES));
        }
        if ($mode !== '') {
            $assist->setData(FpcWarmAssist::schema_fields_MODE, $mode);
        }
        if ($sshTarget !== null) {
            // null=不动；''=清空（切回纯 online）；非空=设置 ssh 通道目标
            $sshTarget = \trim($sshTarget);
            if ($sshTarget === '' || \preg_match('/^[A-Za-z0-9._@-]{1,120}$/', $sshTarget) === 1) {
                $assist->setData(FpcWarmAssist::schema_fields_SSH_TARGET, $sshTarget);
            }
        }
        $assist->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))->save();

        return true;
    }

    public function stop(int $assistId): bool    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return false;
        }
        $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_STOPPED)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
            ->save();
        // 任务级中断：当前 running 的 job 置 stopped（进程池由 shouldStop 回调感知）
        /** @var FpcWarmJob $job */
        $job = ObjectManager::getInstance(FpcWarmJob::class);
        $rows = $job->reset()
            ->where(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
            ->where(FpcWarmJob::schema_fields_STATUS, FpcWarmJob::STATUS_RENDERING)
            ->select()
            ->fetchArray();
        foreach ($rows as $r) {
            $job->reset()->load((int)$r[FpcWarmJob::schema_fields_ID])
                ->setData(FpcWarmJob::schema_fields_STATUS, FpcWarmJob::STATUS_STOPPED)
                ->save();
        }
        (new FpcWarmPoolGate($this->bp))->resume(
            (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE)
        );
        $this->invalidateInventory($assistId);

        return true;
    }


    /** @return list<array<string,mixed>> */
    public function listAll(int $limit = 100): array
    {
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $rows = $assist->reset()->order(FpcWarmAssist::schema_fields_ID, 'DESC')->limit($limit)->select()->fetchArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'assist_id' => (int)($r[FpcWarmAssist::schema_fields_ID] ?? 0),
                'target_website' => (string)($r[FpcWarmAssist::schema_fields_TARGET_WEBSITE] ?? ''),
                'target_origin' => (string)($r[FpcWarmAssist::schema_fields_TARGET_ORIGIN] ?? ''),
                'target_domains' => \json_decode((string)($r[FpcWarmAssist::schema_fields_TARGET_DOMAINS] ?? '[]'), true) ?: [],
                'sync_url' => (string)($r[FpcWarmAssist::schema_fields_SYNC_URL] ?? ''),
                'code_commit' => (string)($r[FpcWarmAssist::schema_fields_CODE_COMMIT] ?? ''),
                'theme_build_id' => (string)($r[FpcWarmAssist::schema_fields_THEME_BUILD_ID] ?? ''),
                'status' => (string)($r[FpcWarmAssist::schema_fields_STATUS] ?? ''),
                'mode' => (string)($r[FpcWarmAssist::schema_fields_MODE] ?? 'online'),
                'ssh_target' => (string)($r[FpcWarmAssist::schema_fields_SSH_TARGET] ?? ''),
                'ssh_app_root' => (string)($r[FpcWarmAssist::schema_fields_SSH_APP_ROOT] ?? ''),
                'force_until' => (string)($r[FpcWarmAssist::schema_fields_FORCE_UNTIL] ?? ''),
                'force_active' => (static function (array $row): bool {
                    $until = \trim((string)($row[FpcWarmAssist::schema_fields_FORCE_UNTIL] ?? ''));
                    $ts = $until !== '' ? \strtotime($until . ' UTC') : false;

                    return $ts !== false && $ts > \time();
                })($r),
                'updated_at' => (string)($r[FpcWarmAssist::schema_fields_UPDATED_AT] ?? ''),
            ];
        }

        return $out;
    }

    private function load(int $assistId): FpcWarmAssist
    {
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $assist->reset()->load($assistId);

        return $assist;
    }

    /**
     * token 本地保存：不落明文。用 var/fpc-warm/.key 做密钥流（HKDF 派生）异或后 base64，
     * 无需 IV/补位，seal/unseal 严格对称；本地 .key 0600 且不随包外传。
     */
    private function sealToken(string $token): string
    {
        return FpcWarmTokenCipher::seal($this->bp, $token);
    }
}
