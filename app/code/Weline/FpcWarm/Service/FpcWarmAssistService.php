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
        // 自烘焙门禁：目标库就是本机库 ⇒ 登记方与执行端是同一台（站点给自己烤）。
        // 烘焙由协助方负责，线上不再重复烤；只有确实没有协助方时才开
        // fpc_warm.self_bake_enabled=1。
        if (!FpcWarmEnvProfile::selfBakeEnabled() && FpcWarmEnvProfile::matchesOwnDatabase($dbConn)) {
            return ['ok' => false, 'reason' => 'self_bake_disabled'];
        }

        $envTarget = [
            'host' => $host,
            'origin' => $origin,
            'database' => $dbConn,
            'theme_build_id' => (string)($identity['theme_build_id'] ?? ''),
        ];
        if (\array_key_exists('static_flat_urls', $identity) && $identity['static_flat_urls'] !== null) {
            $envTarget['static_flat_urls'] = !empty($identity['static_flat_urls']);
            $envTarget['static_rand_version'] = !empty($identity['static_rand_version']);
            $envTarget['system_env'] = \trim((string)($identity['system_env'] ?? '')) ?: 'prod';
            $envTarget['system_deploy'] = \trim((string)($identity['system_deploy'] ?? '')) ?: 'prod';
        }
        $envOk = $this->envProfile->write($websiteCode, $envTarget);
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
            'static_flat_urls' => \array_key_exists('static_flat_urls', $handshake) ? !empty($handshake['static_flat_urls']) : null,
            'static_rand_version' => \array_key_exists('static_rand_version', $handshake) ? !empty($handshake['static_rand_version']) : null,
            'system_env' => (string)($handshake['system_env'] ?? ''),
            'system_deploy' => (string)($handshake['system_deploy'] ?? ''),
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
        if (\is_array($json) && ((string)($json['error'] ?? '') === 'grant_deleted' || !empty($json['deleted']))) {
            return ['ok' => false, 'error' => 'grant_deleted', 'deleted' => true];
        }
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
        $profile = include $envFile;
        $buildId = \is_array($profile) ? \trim((string)($profile['fpc_warm']['theme_build_id'] ?? '')) : '';
        if ($buildId !== '') {
            $env['WELINE_STATIC_BUILD_ID'] = $buildId;
        }
        $overlay = \trim((string)(\getenv('WELINE_THEME_DESIGN_OVERLAY') ?: ''));
        if ($overlay !== '') {
            $env['WELINE_THEME_DESIGN_OVERLAY'] = $overlay;
        }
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
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_STATUS) === FpcWarmAssist::STATUS_ORIGIN_DELETED) {
            return $this->warmFailed($assistId, 'origin_deleted');
        }
        $alive = $this->refreshOriginGrantState($assistId);
        if (($alive['deleted'] ?? false) === true) {
            return $this->warmFailed($assistId, 'origin_deleted');
        }
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        $prevStatus = (string)$assist->getData(FpcWarmAssist::schema_fields_STATUS);
        $force = !empty($options['force']) || $assist->isForceActive();

        // 开烤前对齐目标站当前 commit / theme_build_id。身份变了必须新开 deploy，
        // 否则旧页会带着过期 theme_batches 继续进 outbox。
        $identity = $this->refreshRegisteredIdentity($assistId);
        if (empty($identity['ok'])) {
            return $this->warmFailed($assistId, (string)($identity['reason'] ?? 'identity_refresh_failed'));
        }
        $assist = $this->load($assistId);
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $lastPush = $this->readPushResult($site);
        $stalePages = !empty($identity['changed'])
            || FpcWarmBakeIdentity::isStalePushReason((string)($lastPush['reason'] ?? ''))
            || FpcWarmBakeIdentity::isRejectedPackReason((string)($lastPush['reason'] ?? ''))
            || $this->isBakeContractMissing($site);
        if ($stalePages) {
            $options['fresh'] = 1;
            $this->clearRenderCompleteMarker($site);
        }
        $bakeContract = $this->applyOriginBakeContract($assist);
        if (empty($bakeContract['ok'])) {
            return $this->warmFailed($assistId, (string)($bakeContract['reason'] ?? 'origin_static_contract_missing'));
        }
        // 数据源门禁：必须读本站本机主从从库（不再允许直连线上库）。
        // 从库未建/断流/落后时拒绝预热，避免把陈旧或远端数据渲染后推上生产。
        $replication = new FpcWarmReplicationService($this->bp, $this->envProfile);
        $replica = $replication->assertWarmReplica(
            (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE)
        );
        if (empty($replica['ok'])) {
            return $this->warmFailed($assistId, (string)$replica['reason']);
        }

        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $renders = empty($options['dry_run']) && empty($options['push_only']);
        if ($renders) {
            $warmLock = new FpcWarmSenderService($this->bp, $this->envProfile);
            if (!$warmLock->tryAcquireSiteLock($websiteCode, 'warm')) {
                return $this->warmFailed($assistId, 'site_warm_busy');
            }
            $overlay = (new FpcWarmOriginThemeSourceSync($this->bp))->syncForAssist($assist);
            if (empty($overlay['ok'])) {
                return $this->warmFailed($assistId, (string)($overlay['reason'] ?? 'origin_theme_overlay_failed'));
            }
            if (!empty($overlay['overlay'])) {
                (new FpcWarmOriginThemeSourceSync($this->bp))->applyOverlayEnv((string)$overlay['overlay']);
            }
        }
        // 要渲染时：从从库复制临时库；渲染未完中断时保留临时库，续跑复用（勿每次全库复制）。
        // 自协助（协助目标就是本机站点）不需要隔离克隆：本机库就是线上正在服务的那个库，
        // 直接只读渲染即可。硬走 openWarmClone 会因目标站不是 MariaDB 主从（如 PostgreSQL）
        // 直接报 fpc_warm_mysql_failed，TTL 到期后的补烤永远起不来。
        $localDb = FpcWarmLocalOriginSource::modelAllowsLocalRead($assist);
        $renderEnvFile = '';
        $reuseWarmClone = false;
        $partialCheckpoint = !$force && empty($options['fresh']) ? $this->partialWarmCheckpoint($websiteCode) : null;
        $cloneEnv = $this->envProfile->warmClonePath($websiteCode);
        if ($renders && !$localDb && $partialCheckpoint !== null && \is_file($cloneEnv)) {
            $reuseWarmClone = true;
            $renderEnvFile = $cloneEnv;
            if ($onProgress !== null) {
                $onProgress([
                    'ok' => true,
                    'path' => 'warm clone reuse cursor=' . $partialCheckpoint['cursor'] . '/' . $partialCheckpoint['total'],
                ]);
            }
        }
        if ($renders && !$localDb && !$reuseWarmClone) {
            try {
                $clone = $replication->openWarmClone($websiteCode);
            } catch (\Throwable $e) {
                return $this->warmFailed($assistId, 'warm_clone_failed:' . $e->getMessage());
            }
            if (empty($clone['ok'])) {
                return $this->warmFailed($assistId, 'warm_clone_failed:' . (string)$clone['reason']);
            }
            $renderEnvFile = (string)$clone['env_file'];
            if ($onProgress !== null) {
                $onProgress(['ok' => true, 'path' => 'warm clone ' . $clone['database'] . ' tables=' . $clone['tables'] . ' ' . $clone['seconds'] . 's']);
            }
        }

        $this->clearIdentityAbort($websiteCode);
        if ($shouldStop === null) {
            $shouldStop = $this->identityShouldStop($assistId);
        }
        $result = ['ok' => false, 'reason' => 'warm_not_started'];
        try {
            $result = $this->warmWithRenderEnv($assist, $assistId, $websiteCode, $origin, $host, $prevStatus, $force, $renderEnvFile, $onProgress, $shouldStop, $options);
            // 任何失败（含 site_warm_busy 撞锁、interrupted 被中止）都要收口占位任务行，
            // 否则该 queued-* 行成为最新任务，页面永远停在「排队中」。
            if (empty($result['ok'])) {
                $this->failQueuedPlaceholderJobs($assistId, (string)($result['reason'] ?? 'warm_failed'));
            }

            return $result;
        } finally {
            try {
                // 自协助没建隔离克隆（本机库就是线上库），收尾时也不能去 drop 那个不存在的克隆库：
                // rootExec 连不上 /tmp/weline-fpc-replica.sock 会在 finally 抛异常，
                // 把本来成功的预热结果覆盖成 fpc_warm_mysql_failed。
                if ($renders && !$localDb && !$reuseWarmClone && !$this->shouldRetainWarmCloneAfterRun($result)) {
                    $replication->closeWarmClone($websiteCode);
                }
            } finally {
                $this->releaseWarmHeapInHostWorker();
            }
        }
    }

    /**
     * 预热提前失败：把后台点击「立即预热」时写入的占位任务行（deploy_id=queued-*）
     * 收口为失败，避免页面永远停在「排队中」。
     */
    private function warmFailed(int $assistId, string $reason): array
    {
        if ($assistId > 0) {
            $this->failQueuedPlaceholderJobs($assistId, $reason);
        }

        return ['ok' => false, 'reason' => $reason];
    }

    private function failQueuedPlaceholderJobs(int $assistId, string $reason): void
    {
        if ($assistId <= 0) {
            return;
        }
        try {
            /** @var \Weline\FpcWarm\Model\FpcWarmJob $job */
            $job = ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmJob::class);
            $rows = $job->reset()
                ->where(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
                ->where(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmJob::STATUS_QUEUED)
                ->select()
                ->fetchArray();
            foreach ((array)$rows as $row) {
                $deployId = (string)($row[\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_DEPLOY_ID] ?? '');
                if (!\str_starts_with($deployId, 'queued-')) {
                    continue;
                }
                $job->reset()
                    ->load((int)($row[\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_ID] ?? 0))
                    ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmJob::STATUS_FAILED)
                    ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_FAILURES, \json_encode([['reason' => $reason]], \JSON_UNESCAPED_UNICODE))
                    ->setData(\Weline\FpcWarm\Model\FpcWarmJob::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                    ->save();
            }
        } catch (\Throwable) {
            // 任务行收口失败不阻断预热主流程
        }
    }

    /** @return array{cursor:int,total:int}|null */
    private function partialWarmCheckpoint(string $websiteCode): ?array
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';
        $path = \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.warm-state.json';
        if (!\is_file($path)) {
            return null;
        }
        $state = \json_decode((string)\file_get_contents($path), true);
        if (!\is_array($state)) {
            return null;
        }
        $cursor = (int)($state['cursor'] ?? 0);
        $locs = (array)($state['locs'] ?? []);
        $total = \count($locs);
        if ($cursor > 0 && $total > 0 && $cursor < $total) {
            return ['cursor' => $cursor, 'total' => $total];
        }

        return null;
    }

    /** 渲染未完成时保留临时库，供下轮 resumeBreakpoint 续烤。 */
    private function shouldRetainWarmCloneAfterRun(array $result): bool
    {
        if (empty($result['ok']) && (string)($result['reason'] ?? '') === 'interrupted') {
            return (int)($result['cursor'] ?? 0) > 0;
        }
        $total = (int)($result['total'] ?? 0);
        $cursor = (int)($result['cursor'] ?? 0);
        if ($total > 0 && $cursor > 0 && $cursor < $total) {
            return true;
        }

        return false;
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
            $seeded = $this->seedOriginGenerationState($assist, $renderEnvFile);
            if (empty($seeded['ok'])) {
                return ['ok' => false, 'reason' => (string)($seeded['reason'] ?? 'origin_generation_sync_failed')];
            }
            $compiled = $this->compileSiteThemesInEnv($websiteCode, $renderEnvFile);
            if (empty($compiled['ok'])) {
                return ['ok' => false, 'reason' => 'local_' . (string)($compiled['reason'] ?? 'theme_compile_failed')];
            }
            $reseeded = $this->seedOriginGenerationState($assist, $renderEnvFile);
            if (empty($reseeded['ok'])) {
                return ['ok' => false, 'reason' => (string)($reseeded['reason'] ?? 'origin_generation_sync_failed')];
            }
            $this->clearPushResult($websiteCode);
            $originThemes = new FpcWarmOriginThemeSourceSync($this->bp);
            foreach ((array)$compiled['themes'] as $t) {
                $themeId = (int)($t['theme_id'] ?? 0);
                $digest = (string)($t['source_digest'] ?? '');
                if ($themeId > 0 && (string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh') {
                    $originDigest = $originThemes->readOriginDigest(
                        \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET)),
                        \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/'),
                        $themeId
                    );
                    if (empty($originDigest['ok'])) {
                        return ['ok' => false, 'reason' => (string)($originDigest['reason'] ?? 'origin_theme_digest_failed')];
                    }
                    if ($digest === '' || $digest !== (string)$originDigest['digest']) {
                        return ['ok' => false, 'reason' => 'origin_theme_source_unaligned:' . $themeId];
                    }
                    $originEpoch = $originThemes->readOriginEpoch(
                        \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET)),
                        \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/'),
                        $themeId
                    );
                    if (empty($originEpoch['ok'])) {
                        return ['ok' => false, 'reason' => (string)($originEpoch['reason'] ?? 'origin_theme_epoch_failed')];
                    }
                    // 编译可能抬高本机 epoch，随后 reseed 又把 clone 指针写回目标站。
                    // 允许两种对齐：与线上同代（沿用），或恰好领先一代（输入摘要已与线上一致，
                    // 新批次随包上送，接收端 stage/activate 用 adoptThemeBatches 以 CAS 推进一代）。
                    // 其余偏差（落后 / 超前多代）stage 必被拒，fail-closed 提前中止。
                    $compiledEpoch = (int)($t['epoch'] ?? 0);
                    $originEpochValue = (int)$originEpoch['epoch'];
                    if ($compiledEpoch !== $originEpochValue && $compiledEpoch !== $originEpochValue + 1) {
                        return ['ok' => false, 'reason' => 'origin_theme_epoch_unaligned:' . $themeId
                            . ':baked_e' . $compiledEpoch
                            . '_online_e' . $originEpochValue];
                    }
                }
                $themeBatches[(string)$themeId] = [
                    'batch_id' => (string)($t['batch_id'] ?? ''),
                    'epoch' => (int)($t['epoch'] ?? 0),
                    'source_digest' => $digest,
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
        if ($reason === 'interrupted' && $this->hasIdentityAbort($websiteCode)) {
            $reason = 'identity_stale';
            $result['reason'] = 'identity_stale';
        }
        if (!empty($result['ok'])) {
            $nextStatus = match (true) {
                $reason === 'render_complete_pending_push' => FpcWarmAssist::STATUS_PUSHING,
                \in_array($reason, ['dry_run', 'nothing_missing', 'nothing_failed'], true) => $prevStatus,
                default => FpcWarmAssist::STATUS_DONE,
            };
        } else {
            // 世代中止不得标 stopped：巡检会尊重人工 halt，再也不会自动重烤。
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
        } elseif ($action === 'verify') {
            $sample = (int)($options['sample'] ?? 3);
            if ($sample < 1) {
                $sample = 3;
            }
            $args[] = '--sample=' . $sample;
        } elseif ($action === 'push') {
            $siteForPush = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
            $senderForPush = new FpcWarmSenderService($this->bp, $this->envProfile);
            $pipelinePush = !empty($options['wait_for_renderer']) || !empty($options['wait-for-renderer'])
                || $senderForPush->isSiteBusy($siteForPush, 'warm')
                || !$senderForPush->hasRenderComplete($siteForPush);
            if ($pipelinePush) {
                $args[] = '--wait-for-renderer';
            }
            if ((int)($options['force'] ?? 0) === 1 || $assist->isForceActive()) {
                $args[] = '--force';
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
        $statusChanging = !\in_array($action, ['inventory', 'replication', 'verify'], true);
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

        if ($pid <= 0) {
            return ['ok' => false, 'reason' => 'spawn_failed'];
        }

        // 边烤边传：真实预热启动时立刻并行拉起 push（wait_for_renderer），
        // 与 warm 分锁，不依赖巡检分钟级才发现 outbox。dry-run / 只试算不拉。
        $pipelinePush = null;
        if ($action === 'warm' && empty($options['dry_run'])) {
            $pipelinePush = $this->spawnBackground($assistId, 'push', [
                'wait_for_renderer' => 1,
                'force' => !empty($options['force']) ? 1 : 0,
            ]);
        }

        $out = ['ok' => true, 'log' => $log, 'pid' => $pid];
        if (\is_array($pipelinePush)) {
            $out['pipeline_push'] = $pipelinePush;
        }

        return $out;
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
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_STATUS) === FpcWarmAssist::STATUS_ORIGIN_DELETED) {
            return ['ok' => false, 'reason' => 'origin_deleted'];
        }
        $alive = $this->refreshOriginGrantState($assistId);
        if (($alive['deleted'] ?? false) === true) {
            return ['ok' => false, 'reason' => 'origin_deleted'];
        }
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $prevStatus = (string)$assist->getData(FpcWarmAssist::schema_fields_STATUS);
        $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_PUSHING)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
            ->save();
        // 只比真实身份/代次漂移：push-result 里上次失败的 identity_stale 不能再当成「当前仍陈旧」，
        // 否则 push 一失败就自我判 stale 死循环（每次都被上次记录挡回）。
        // 重烤（--fresh）正在跑时必须让路：它启动后才会把登记身份刷到最新，push 若此刻判 stale
        // 并请求中止，会把刚开始的重烤当场掐死（发布后「自动重烤」永远起步失败）。
        $senderForStale = new FpcWarmSenderService($this->bp, $this->envProfile);
        $warmInFlight = $senderForStale->isSiteBusy($websiteCode, 'warm');
        if (!$warmInFlight && $this->isBakeIdentityStale($assistId, [], true, false)) {
            $this->writePushResult($websiteCode, false, 'identity_stale');
            $this->requestIdentityAbort($websiteCode);
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_FAILED)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
            $this->invalidateInventory($assistId);
            if (!$senderForStale->isSiteBusy($websiteCode, 'warm')) {
                $this->spawnBackground($assistId, 'warm', ['fresh' => 1]);
            }

            return ['ok' => false, 'reason' => 'identity_stale', 'pushed' => 0];
        }
        if ($this->isBakePackRejected($websiteCode)) {
            $senderForReject = new FpcWarmSenderService($this->bp, $this->envProfile);
            $senderBusy = $senderForReject->isSiteBusy($websiteCode, 'warm');
            $waitRejected = !empty($options['wait_for_renderer']) || !empty($options['wait-for-renderer'])
                || $senderBusy
                || !$senderForReject->hasRenderComplete($websiteCode);
            // --fresh 恢复已经在烤：旧混代包不得再传，也不得 abort 恢复进程。
            // 流水线等到新 deploy 清掉拒绝标记后再 stage。
            if ($senderBusy && $waitRejected) {
                $stop = $options['should_stop'] ?? $this->identityShouldStop($assistId);
                while ($this->isBakePackRejected($websiteCode)) {
                    if ($stop()) {
                        return ['ok' => false, 'reason' => 'interrupted', 'pushed' => 0];
                    }
                    if (!$senderForReject->isSiteBusy($websiteCode, 'warm')) {
                        break;
                    }
                    \sleep(10);
                }
            }
            if ($this->isBakePackRejected($websiteCode)) {
                $this->requestIdentityAbort($websiteCode);
                $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_FAILED)
                    ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                    ->save();
                $this->invalidateInventory($assistId);
                $senderBusy = $senderForReject->isSiteBusy($websiteCode, 'warm');
                if (!$senderBusy) {
                    $this->spawnBackground($assistId, 'warm', ['fresh' => 1]);
                }

                $rejectedReason = (string)($this->readPushResult($websiteCode)['reason'] ?? '');

                return ['ok' => false, 'reason' => $rejectedReason !== '' ? $rejectedReason : 'rejected_pack', 'pushed' => 0];
            }
        }
        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        $force = !empty($options['force']) || $assist->isForceActive();
        $shouldStop = $options['should_stop'] ?? null;
        if ($shouldStop === null) {
            $shouldStop = $this->identityShouldStop($assistId);
        }
        // 渲染还在跑或还没写出完成标记时，传输必须进入流水线：有页就 stage，
        // 等后续入队，禁止当前队列推完就退出、把「已传输」停在 0 直到整站烤完。
        $waitForRenderer = !empty($options['wait_for_renderer']) || !empty($options['wait-for-renderer']);
        if (!$waitForRenderer
            && ($sender->isSiteBusy($websiteCode, 'warm') || !$sender->hasRenderComplete($websiteCode))
        ) {
            $waitForRenderer = true;
        }
        $res = $sender->drainOutboxAndActivate(
            $assist,
            $websiteCode,
            $origin,
            $host,
            $shouldStop,
            null,
            (int)($options['throttle'] ?? 0),
            $waitForRenderer,
            $force
        );
        $reason = (string)($res['reason'] ?? '');
        if ($reason === 'interrupted' && $this->hasIdentityAbort($websiteCode)) {
            $reason = 'identity_stale';
            $res['reason'] = 'identity_stale';
            $this->writePushResult($websiteCode, false, 'identity_stale');
        }
        if (FpcWarmBakeIdentity::isStalePushReason($reason)
            || FpcWarmBakeIdentity::isRejectedPackReason($reason)
        ) {
            $this->requestIdentityAbort($websiteCode);
            $senderWarmBusy = (new FpcWarmSenderService($this->bp, $this->envProfile))->isSiteBusy($websiteCode, 'warm');
            if (!$senderWarmBusy) {
                $this->spawnBackground($assistId, 'warm', ['fresh' => 1]);
            }
        }
        if (!empty($res['ok']) && $reason === 'partial_pushed') {
            // SSH/HTTP 边烤边传：本轮只 stage 了已入队页，渲染还在继续——保持 running，
            // 禁止标 done（否则巡检/UI 以为整单结束，后续待传无人再推）。
            $keepRunning = \in_array($prevStatus, [
                FpcWarmAssist::STATUS_RUNNING,
                FpcWarmAssist::STATUS_PUSHING,
            ], true) ? $prevStatus : FpcWarmAssist::STATUS_RUNNING;
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, $keepRunning)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        } elseif (!empty($res['ok'])) {
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_DONE)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        } elseif (\in_array($reason, ['nothing_to_push', 'render_incomplete', 'site_push_busy', 'interrupted', 'identity_stale'], true)) {
            // 无待传/渲染未完成/站点忙/被中断：非致命，不把协助状态打成 failed。
            // identity_stale 标 failed，让巡检按 stale_bake 重烤；禁止标 stopped。
            $keep = $reason === 'interrupted'
                ? FpcWarmAssist::STATUS_STOPPED
                : ($reason === 'identity_stale' ? FpcWarmAssist::STATUS_FAILED : $prevStatus);
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, $keep)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        } else {
            $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_FAILED)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
        }
        $this->writePushResult(
            $websiteCode,
            !empty($res['ok']),
            (string)($res['reason'] ?? '')
        );
        if (!empty($res['ok']) && $reason === 'activated') {
            $this->writeActivateProof($assistId, $res);
            $this->spawnBackground($assistId, 'verify', ['sample' => 3]);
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

    /**
     * 回传队列里还没传出去的页数（队列行传完即删）。
     *
     * 必须走 ORM COUNT：pending 常上万行，无界 fetchArray 会触发
     * Unbounded SELECT（阈值 10000）并被旧实现 catch 成 0——UI「待传」假 0、
     * 巡检以为无货可推，边烤边传整条链断掉（2026-12-28 实测 assist=2 pending≈7 万）。
     */
    public function outboxPending(int $assistId): int
    {
        if ($assistId <= 0) {
            return 0;
        }
        /** @var \Weline\FpcWarm\Model\FpcWarmOutbox $outbox */
        $outbox = ObjectManager::getInstance(\Weline\FpcWarm\Model\FpcWarmOutbox::class);

        return (int)$outbox->reset()
            ->where(\Weline\FpcWarm\Model\FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
            ->where(\Weline\FpcWarm\Model\FpcWarmOutbox::schema_fields_STATUS, \Weline\FpcWarm\Model\FpcWarmOutbox::STATUS_PENDING)
            ->count();
    }

    /**
     * 清理本协助条目下「非当前 deploy」的 pending outbox / 本地 ssh-pkg 残留。
     *
     * @return array{ok:bool,reason?:string,keep_deploy?:string,removed_deploys?:array<string,int>,removed_rows?:int,removed_pkg_dirs?:list<string>}
     */
    public function purgeStaleOutbox(int $assistId, bool $removePkgDirs = true): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $sender = new FpcWarmSenderService($this->bp, $this->envProfile);
        $res = $sender->purgeStaleOutbox($assistId, $websiteCode, $removePkgDirs);
        $this->invalidateInventory($assistId);

        return $res;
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

    private function unsealToken(string $sealed): string
    {
        return FpcWarmTokenCipher::unseal($this->bp, $sealed);
    }

    /**
     * 本机若有使用同一 token 哈希的协助登记，立即标为原站已删除。
     */
    public function markOriginDeletedByTokenHash(string $tokenHash): int
    {
        $tokenHash = \trim($tokenHash);
        if ($tokenHash === '') {
            return 0;
        }
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $rows = $assist->reset()->limit(200)->select()->fetchArray();
        $marked = 0;
        foreach ((array)$rows as $row) {
            $token = $this->unsealToken((string)($row[FpcWarmAssist::schema_fields_TOKEN_SECRET] ?? ''));
            if ($token === '' || !\hash_equals($tokenHash, \hash('sha256', $token))) {
                continue;
            }
            if ($this->markOriginDeleted((int)($row[FpcWarmAssist::schema_fields_ID] ?? 0))) {
                $marked++;
            }
        }

        return $marked;
    }

    public function markOriginDeleted(int $assistId): bool
    {
        if ($assistId <= 0) {
            return false;
        }
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $assist->reset()->where(FpcWarmAssist::schema_fields_ID, $assistId)->find()->fetch();
        if (!$assist->getId()) {
            return false;
        }
        $assist->setData(FpcWarmAssist::schema_fields_STATUS, FpcWarmAssist::STATUS_ORIGIN_DELETED)
            ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
            ->save();

        return true;
    }

    /**
     * 协助方查看原站授权是否仍存在。已删除则落本地标记。
     *
     * @return array{ok:bool,deleted:bool,reason?:string}
     */
    /**
     * 目标站当前身份已离开登记值/烤包身份，或上次 stage/activate 因代次门禁失败。
     * 握手失败时只信上次 push 原因，不把网络抖动当成身份失效。
     *
     * @param array{code_commit?:string,theme_build_id?:string,theme_epochs?:array<string,array{batch_id?:string,epoch?:int}>} $liveHint status 回告，避免巡检再打一次 register
     * @param bool $includeContract 巡检/传输要把缺静态契约的旧烤包当 stale；进行中的 --fresh 重烤不得因此自杀
     * @param bool $includePushReason 上次 push 原因属于代次门禁也判 stale（触发 --fresh 重烤）。
     *        进行中的重烤自身必须传 false：否则上次失败的 identity_stale 会把正在修复的 --fresh 进程自己掐死（死循环）。
     */
    public function isBakeIdentityStale(int $assistId, array $liveHint = [], bool $includeContract = true, bool $includePushReason = true): bool
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return false;
        }
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $last = $this->readPushResult($site);
        if ($includePushReason && FpcWarmBakeIdentity::isStalePushReason((string)($last['reason'] ?? ''))) {
            return true;
        }
        $liveCommit = \trim((string)($liveHint['code_commit'] ?? ''));
        $liveTheme = \trim((string)($liveHint['theme_build_id'] ?? ''));
        if ($liveCommit === '' && $liveTheme === '') {
            $live = $this->liveIdentity($assist);
            if (empty($live['ok'])) {
                return false;
            }
            $liveCommit = (string)($live['code_commit'] ?? '');
            $liveTheme = (string)($live['theme_build_id'] ?? '');
        }
        if (FpcWarmBakeIdentity::handshakeDrift(
            (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
            (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
            $liveCommit,
            $liveTheme
        )) {
            return true;
        }
        $baked = $this->bakedIdentity($site);
        if (FpcWarmBakeIdentity::bakeDrift(
            (string)($baked['code_commit'] ?? ''),
            (string)($baked['theme_build_id'] ?? ''),
            $liveCommit,
            $liveTheme
        )) {
            return true;
        }
        $liveEpochs = (array)($liveHint['theme_epochs'] ?? []);
        if (FpcWarmBakeIdentity::themeBatchDrift((string)($baked['theme_batches'] ?? ''), $liveEpochs)) {
            return true;
        }

        return $includeContract && $this->isBakeContractMissing($site);
    }

    public function isBakePackRejected(string $site): bool
    {
        $last = $this->readPushResult($site);

        return FpcWarmBakeIdentity::isRejectedPackReason((string)($last['reason'] ?? ''));
    }

    /**
     * 旧烤包没把目标站静态发布契约写进 overlay / warm-state。
     * 即使 commit 与 theme_build_id 仍对得上，HTML 也会带着协助方本机静态代次。
     */
    public function isBakeContractMissing(string $site): bool
    {
        $baked = $this->bakedIdentity($site);
        if (($baked['code_commit'] ?? '') === '' && ($baked['theme_build_id'] ?? '') === '') {
            return false;
        }
        if (\trim((string)($baked['bake_contract'] ?? '')) === '') {
            return true;
        }
        $profile = $this->envProfile->read($site);

        return $profile === null || empty($profile['has_static_contract']);
    }

    /** @return array{ok:bool,reason?:string,changed?:bool,code_commit?:string,theme_build_id?:string} */
    public function refreshRegisteredIdentity(int $assistId): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'reason' => 'assist_not_found'];
        }
        $live = $this->liveIdentity($assist);
        if (empty($live['ok'])) {
            return ['ok' => false, 'reason' => (string)($live['reason'] ?? 'handshake_failed')];
        }
        $commit = (string)($live['code_commit'] ?? '');
        $theme = (string)($live['theme_build_id'] ?? '');
        $changed = FpcWarmBakeIdentity::handshakeDrift(
            (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
            (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
            $commit,
            $theme
        );
        if ($changed) {
            $assist->setData(FpcWarmAssist::schema_fields_CODE_COMMIT, $commit)
                ->setData(FpcWarmAssist::schema_fields_THEME_BUILD_ID, $theme)
                ->setData(FpcWarmAssist::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
            $this->clearPushResult((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE));
        }

        return [
            'ok' => true,
            'changed' => $changed,
            'code_commit' => $commit,
            'theme_build_id' => $theme,
        ];
    }

    /** @return array{ok?:bool,reason?:string,at?:string} */
    public function readPushResult(string $websiteCode): array
    {
        $path = $this->pushResultPath($websiteCode);
        if (!\is_file($path)) {
            return [];
        }
        $json = \json_decode((string)@\file_get_contents($path), true);

        return \is_array($json) ? $json : [];
    }

    public function refreshOriginGrantState(int $assistId): array
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return ['ok' => false, 'deleted' => false, 'reason' => 'assist_not_found'];
        }
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_STATUS) === FpcWarmAssist::STATUS_ORIGIN_DELETED) {
            return ['ok' => true, 'deleted' => true, 'reason' => 'origin_deleted'];
        }
        // 自协助（无 ssh 远端 + sync_url 回环）：origin 就是本机，身份直接读本站。
        // 不再绕回环 HTTP——机器繁忙时它会被 WLS 准入 shed 成 503（x-wls-admission: timeout），
        // 巡检每轮都拿不到身份，版本漂移就永远触发不了 --fresh 重烤。
        if (FpcWarmLocalOriginSource::modelAllowsLocalRead($assist)) {
            $local = (new FpcWarmLocalOriginSource($this->bp))->status();
            $out = [
                'ok' => true,
                'deleted' => false,
                'reason' => 'self_assist_local',
                'code_commit' => (string)$local['code_commit'],
                'theme_build_id' => (string)$local['theme_build_id'],
                'theme_epochs' => (array)$local['theme_epochs'],
                'static_flat_urls' => (bool)$local['static_flat_urls'],
                'static_rand_version' => (bool)$local['static_rand_version'],
                'system_env' => (string)$local['system_env'],
                'system_deploy' => (string)$local['system_deploy'],
            ];
            $this->writeOriginGrantSnapshot((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE), $out);

            return $out;
        }
        $token = $this->unsealToken((string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET));
        $syncUrl = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL), '/');
        if ($token === '' || $syncUrl === '') {
            return ['ok' => false, 'deleted' => false, 'reason' => 'assist_incomplete'];
        }
        $url = $syncUrl . '?action=status';
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'User-Agent: WelineFpcWarm/1.0',
        ];
        $targetHost = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        if ($targetHost !== '') {
            $headers[] = 'Host: ' . $targetHost;
        }
        $syncHost = \strtolower((string)(\parse_url($syncUrl, \PHP_URL_HOST) ?: ''));
        $syncScheme = \strtolower((string)(\parse_url($syncUrl, \PHP_URL_SCHEME) ?: 'https'));
        $syncPort = (int)(\parse_url($syncUrl, \PHP_URL_PORT) ?: ($syncScheme === 'https' ? 443 : 80));
        $loopbackDead = false;
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh'
            && \in_array($syncHost, ['127.0.0.1', 'localhost', '::1'], true)
        ) {
            $probeHost = $syncHost === 'localhost' ? '127.0.0.1' : $syncHost;
            $fp = @\fsockopen($probeHost, $syncPort, $errno, $errstr, 0.3);
            if (\is_resource($fp)) {
                \fclose($fp);
            } else {
                $loopbackDead = true;
            }
        }
        // 回环隧道已死时跳过 HTTP（避免每轮白等连接超时），直接走 SSH 身份回读。
        $http = $loopbackDead
            ? ['body' => '', 'status' => 0, 'error' => 'sync_tunnel_down']
            : FpcWarmCooperativeHttp::get($url, $headers, 20, 8);
        $json = \json_decode((string)($http['body'] ?? ''), true);
        if (\is_array($json) && ((string)($json['error'] ?? '') === 'grant_deleted' || !empty($json['deleted']))) {
            $this->markOriginDeleted($assistId);

            return ['ok' => true, 'deleted' => true, 'reason' => 'grant_deleted'];
        }

        $httpError = \trim((string)($http['error'] ?? ''));
        $httpStatus = (int)($http['status'] ?? 0);
        $identityCommit = \is_array($json) ? \trim((string)($json['code_commit'] ?? '')) : '';
        $identityTheme = \is_array($json) ? \trim((string)($json['theme_build_id'] ?? '')) : '';
        $authCode = \is_array($json)
            ? \strtolower(\trim((string)($json['error'] ?? $json['code'] ?? '')))
            : '';
        $authRejected = \in_array($authCode, ['invalid_token', 'unauthorized', 'forbidden', 'grant_deleted'], true);
        // 维护页 / 非身份 JSON / 非 JSON 都不能当成「身份没变」。mode=ssh 时改走 SSH 回读。
        if (($identityCommit === '' && $identityTheme === '') && !$authRejected) {
            $httpReason = $httpError !== '' ? ('status_http:' . $httpError) : ('status_http:' . $httpStatus);
            if ($authCode !== '') {
                $httpReason .= ':' . $authCode;
            }
            $sync = new FpcWarmOriginThemeSourceSync($this->bp);
            $sshIdentity = $sync->readOriginIdentity($assist);
            if (!empty($sshIdentity['ok'])) {
                $out = [
                    'ok' => true,
                    'deleted' => false,
                    'reason' => $httpReason . ':ssh_fallback',
                    'code_commit' => (string)($sshIdentity['code_commit'] ?? ''),
                    'theme_build_id' => (string)($sshIdentity['theme_build_id'] ?? ''),
                    'theme_epochs' => $this->themeEpochsFromSsh($assist, $sync, []),
                ];
                $this->writeOriginGrantSnapshot((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE), $out);

                return $out;
            }

            return [
                'ok' => false,
                'deleted' => false,
                'reason' => $httpReason,
                'code_commit' => '',
                'theme_build_id' => '',
            ];
        }
        if (!\is_array($json) || $authRejected) {
            return [
                'ok' => false,
                'deleted' => false,
                'reason' => $authRejected ? $authCode : ('status_http:' . ($httpError !== '' ? $httpError : (string)$httpStatus)),
                'code_commit' => '',
                'theme_build_id' => '',
            ];
        }

        $themeEpochs = \is_array($json['theme_epochs'] ?? null) ? (array)$json['theme_epochs'] : [];
        $themeEpochs = $this->themeEpochsFromSsh($assist, new FpcWarmOriginThemeSourceSync($this->bp), $themeEpochs);

        $out = [
            'ok' => !empty($json['ok']) || $identityCommit !== '' || $identityTheme !== '',
            'deleted' => false,
            'reason' => (string)($json['error'] ?? ''),
            'code_commit' => $identityCommit,
            'theme_build_id' => $identityTheme,
            'theme_epochs' => $themeEpochs,
            'static_flat_urls' => \array_key_exists('static_flat_urls', $json) ? !empty($json['static_flat_urls']) : null,
            'static_rand_version' => \array_key_exists('static_rand_version', $json) ? !empty($json['static_rand_version']) : null,
            'system_env' => \trim((string)($json['system_env'] ?? '')),
            'system_deploy' => \trim((string)($json['system_deploy'] ?? '')),
        ];
        if (($out['code_commit'] ?? '') !== '' || ($out['theme_build_id'] ?? '') !== '' || ($out['theme_epochs'] ?? []) !== []) {
            $this->writeOriginGrantSnapshot((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE), $out);
        }

        return $out;
    }

    /**
     * warm clone 的 env-scope 一开始没有目标站世代文件。
     * 必须写入 origin `publish_state.json` 与主题指针，否则 HTML 的 generationUid 会退化成部署构建号。
     *
     * @return array{ok:bool,reason?:string,generation_uid?:string,scope?:string}
     */
    private function seedOriginGenerationState(FpcWarmAssist $assist, string $cloneEnvFile): array
    {
        return (new FpcWarmOriginGenerationSync($this->bp))->seedCloneScope($assist, $cloneEnvFile);
    }

    /**
     * 烘焙进程用 WELINE_ENV_FILE 整文件替换本机 env.php。
     * 必须把目标站 StaticBuildId 与 static_flat_urls 写进 overlay，否则 HTML 会带上协助方本机静态代次。
     *
     * @return array{ok:bool,reason?:string}
     */
    private function applyOriginBakeContract(FpcWarmAssist $assist): array
    {
        $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $status = $this->refreshOriginGrantState((int)$assist->getId());
        $themeBuildId = \trim((string)($status['theme_build_id'] ?? $assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID)));
        $flat = $status['static_flat_urls'] ?? null;
        $rand = $status['static_rand_version'] ?? null;
        $systemEnv = \trim((string)($status['system_env'] ?? ''));
        $systemDeploy = \trim((string)($status['system_deploy'] ?? ''));
        if ($flat === null || $systemDeploy === '') {
            $remote = $this->readOriginStaticFlagsViaSsh($assist);
            if (empty($remote['ok'])) {
                return ['ok' => false, 'reason' => (string)($remote['reason'] ?? 'origin_static_contract_missing')];
            }
            $flat = !empty($remote['static_flat_urls']);
            $rand = !empty($remote['static_rand_version']);
            $systemEnv = \trim((string)($remote['system_env'] ?? '')) ?: 'prod';
            $systemDeploy = \trim((string)($remote['system_deploy'] ?? '')) ?: 'prod';
        }
        if ($themeBuildId === '') {
            return ['ok' => false, 'reason' => 'origin_theme_build_id_missing'];
        }
        if (!$this->envProfile->applyBakeContract($site, [
            'theme_build_id' => $themeBuildId,
            'static_flat_urls' => !empty($flat),
            'static_rand_version' => !empty($rand),
            'system_env' => $systemEnv !== '' ? $systemEnv : 'prod',
            'system_deploy' => $systemDeploy !== '' ? $systemDeploy : 'prod',
        ])) {
            return ['ok' => false, 'reason' => 'bake_contract_write_failed'];
        }

        return ['ok' => true];
    }

    /** @return array{ok:bool,reason?:string,static_flat_urls?:bool,static_rand_version?:bool,system_env?:string,system_deploy?:string} */
    private function readOriginStaticFlagsViaSsh(FpcWarmAssist $assist): array
    {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $appRoot = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT), '/');
        if ($sshTarget === '' || $appRoot === '') {
            return ['ok' => false, 'reason' => 'origin_static_contract_missing'];
        }
        $phpExpr = 'PHPBIN=' . \escapeshellarg($appRoot) . '/extend/server/php/bin/php; '
            . '[ -x "$PHPBIN" ] || PHPBIN=php';
        $inner = $phpExpr . '; cd ' . \escapeshellarg($appRoot)
            . ' && HOME=' . \escapeshellarg('/home/weline')
            . ' "$PHPBIN" -r ' . \escapeshellarg(
                '$e=include "app/etc/env.php";'
                . 'echo json_encode(['
                . '"static_flat_urls"=>(bool)($e["dev"]["static_flat_urls"]??false),'
                . '"static_rand_version"=>(bool)($e["dev"]["static_rand_version"]??false),'
                . '"system_env"=>(string)($e["system"]["env"]??""),'
                . '"system_deploy"=>(string)($e["system"]["deploy"]??"")'
                . ']);'
            );
        $remote = FpcWarmSshLaneService::wrapDeployUser($inner, 'weline');
        $cmd = FpcWarmSshLaneService::sshCommandPrefix(15) . ' ' . \escapeshellarg($sshTarget) . ' ' . \escapeshellarg($remote);
        $out = [];
        $exit = 0;
        \exec($cmd . ' 2>&1', $out, $exit);
        $text = \trim(\implode("\n", $out));
        $json = \json_decode($text, true);
        if ($exit !== 0 || !\is_array($json) || !\array_key_exists('static_flat_urls', $json)) {
            return ['ok' => false, 'reason' => 'origin_static_contract_ssh_failed:' . \substr($text, 0, 160)];
        }

        return [
            'ok' => true,
            'static_flat_urls' => !empty($json['static_flat_urls']),
            'static_rand_version' => !empty($json['static_rand_version']),
            'system_env' => \trim((string)($json['system_env'] ?? '')),
            'system_deploy' => \trim((string)($json['system_deploy'] ?? '')),
        ];
    }

    /**
     * 进行中的 warm/push 用来感知目标站世代变化或巡检发出的中止标记。
     *
     * @return callable():bool
     */
    public function identityShouldStop(int $assistId): callable
    {
        $lastPoll = 0;
        $self = $this;

        return static function () use ($assistId, $self, &$lastPoll): bool {
            $assist = $self->load($assistId);
            if (!$assist->getId()) {
                return true;
            }
            $site = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
            if ((string)$assist->getData(FpcWarmAssist::schema_fields_STATUS) === FpcWarmAssist::STATUS_STOPPED) {
                return true;
            }
            if ($self->hasIdentityAbort($site)) {
                return true;
            }
            $now = \time();
            if ($lastPoll > 0 && ($now - $lastPoll) < 15) {
                return false;
            }
            $lastPoll = $now;
            // 禁止在渲染主循环里同步 HTTP/SSH 拉身份：会卡住进程池 stdout 排空并与 worker 死锁。
            // 巡检每分钟 refreshOriginGrantState 并写快照；漂移时由 watch 置 identity-abort。
            $hint = $self->readOriginGrantSnapshot($site);
            if ($hint === []) {
                return false;
            }
            // 只看真实身份/烘焙代次漂移，不看上次 push 原因：本次 --fresh 重烤正是在修复它，
            // 否则 push-result 里的 identity_stale 会让重烤进程每 15s 把自己掐死（永远修不完）。
            if ($self->isBakeIdentityStale($assistId, $hint, false, false)) {
                $self->requestIdentityAbort($site);

                return true;
            }

            return false;
        };
    }

    /** 巡检/refresh 写入；warm 侧只读，避免进行中任务打远程。 */
    public function writeOriginGrantSnapshot(string $websiteCode, array $originState): void
    {
        $commit = \trim((string)($originState['code_commit'] ?? ''));
        $theme = \trim((string)($originState['theme_build_id'] ?? ''));
        $epochs = (array)($originState['theme_epochs'] ?? []);
        if ($commit === '' && $theme === '' && $epochs === []) {
            return;
        }
        $path = $this->originGrantSnapshotPath($websiteCode);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $payload = [
            'at' => \date('c'),
            'code_commit' => $commit,
            'theme_build_id' => $theme,
            'theme_epochs' => $epochs,
        ];
        @\file_put_contents($path, (string)\json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), \LOCK_EX);
    }

    /**
     * @return array{code_commit?:string,theme_build_id?:string,theme_epochs?:array<string,array{batch_id:string,epoch:int}>}
     */
    public function readOriginGrantSnapshot(string $websiteCode, int $maxAgeSec = 120): array
    {
        $path = $this->originGrantSnapshotPath($websiteCode);
        if (!\is_file($path)) {
            return [];
        }
        $json = \json_decode((string)\file_get_contents($path), true);
        if (!\is_array($json)) {
            return [];
        }
        $at = \strtotime((string)($json['at'] ?? ''));
        if ($at <= 0 || (\time() - $at) > $maxAgeSec) {
            return [];
        }

        return [
            'code_commit' => \trim((string)($json['code_commit'] ?? '')),
            'theme_build_id' => \trim((string)($json['theme_build_id'] ?? '')),
            'theme_epochs' => \is_array($json['theme_epochs'] ?? null) ? (array)$json['theme_epochs'] : [],
        ];
    }

    private function originGrantSnapshotPath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.origin-grant-snapshot.json';
    }

    public function requestIdentityAbort(string $websiteCode): void
    {
        $path = $this->identityAbortPath($websiteCode);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents($path, \date('c'), \LOCK_EX);
    }

    public function hasIdentityAbort(string $websiteCode): bool
    {
        return \is_file($this->identityAbortPath($websiteCode));
    }

    public function clearIdentityAbort(string $websiteCode): void
    {
        $path = $this->identityAbortPath($websiteCode);
        if (\is_file($path)) {
            @\unlink($path);
        }
    }

    /** @return array{code_commit:string,theme_build_id:string,bake_contract:string,theme_batches:string} */
    public function bakedIdentity(string $websiteCode): array
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';
        $path = \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.warm-state.json';
        if (!\is_file($path)) {
            return ['code_commit' => '', 'theme_build_id' => '', 'bake_contract' => '', 'theme_batches' => ''];
        }
        $json = \json_decode((string)\file_get_contents($path), true);
        $identity = \is_array($json) ? (array)($json['identity'] ?? []) : [];

        return [
            'code_commit' => (string)($identity['code_commit'] ?? ''),
            'theme_build_id' => (string)($identity['theme_build_id'] ?? ''),
            'bake_contract' => (string)($identity['bake_contract'] ?? ''),
            'theme_batches' => (string)($identity['theme_batches'] ?? ''),
        ];
    }

    private function identityAbortPath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.identity-abort';
    }

    /**
     * @param array<string,array{batch_id?:string,epoch?:int}> $fromHttp
     * @return array<string,array{batch_id:string,epoch:int}>
     */
    private function themeEpochsFromSsh(
        FpcWarmAssist $assist,
        FpcWarmOriginThemeSourceSync $sync,
        array $fromHttp
    ): array {
        if ($fromHttp !== []) {
            return $fromHttp;
        }
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_MODE) !== 'ssh') {
            return [];
        }
        $read = $sync->readOriginThemeEpochs($assist);
        if (empty($read['ok'])) {
            return [];
        }

        return (array)($read['theme_epochs'] ?? []);
    }

    /** @return array{ok:bool,reason?:string,code_commit?:string,theme_build_id?:string} */
    private function liveIdentity(FpcWarmAssist $assist): array
    {
        $status = $this->refreshOriginGrantState((int)$assist->getId());
        if (!empty($status['deleted'])) {
            return ['ok' => false, 'reason' => 'origin_deleted'];
        }
        $commit = \trim((string)($status['code_commit'] ?? ''));
        $theme = \trim((string)($status['theme_build_id'] ?? ''));
        if ($commit !== '' || $theme !== '') {
            return ['ok' => true, 'code_commit' => $commit, 'theme_build_id' => $theme];
        }
        // status 超时/隧道卡死时禁止再打 60s register：进行中的 warm 会被身份轮询拖死。
        if (empty($status['ok'])) {
            return ['ok' => false, 'reason' => (string)($status['reason'] ?? 'status_failed')];
        }
        $token = $this->unsealToken((string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET));
        $syncUrl = \rtrim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL), '/');
        if ($token === '' || $syncUrl === '') {
            return ['ok' => false, 'reason' => 'assist_incomplete'];
        }
        $host = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        $handshake = $this->handshake($syncUrl, $token, $host);
        if (empty($handshake['ok'])) {
            return ['ok' => false, 'reason' => 'handshake_failed:' . (string)($handshake['error'] ?? '')];
        }

        return [
            'ok' => true,
            'code_commit' => (string)($handshake['code_commit'] ?? ''),
            'theme_build_id' => (string)($handshake['theme_build_id'] ?? ''),
        ];
    }

    /**
     * activate 成功后登记期望世代，供 fpc:warm verify 对比线上 HTML。
     *
     * @param array<string,mixed> $pushResult drainOutboxAndActivate 回包
     */
    public function writeActivateProof(int $assistId, array $pushResult): void
    {
        $assist = $this->load($assistId);
        if (!$assist->getId()) {
            return;
        }
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $epochs = (new FpcWarmOriginThemeSourceSync($this->bp))->readOriginThemeEpochs($assist);
        $themeEpochs = !empty($epochs['ok']) ? (array)($epochs['theme_epochs'] ?? []) : [];
        $genSync = new FpcWarmOriginGenerationSync($this->bp);
        $payload = $genSync->fetchOriginPayload($assist);
        $expectedUid = \is_array($payload) && !empty($payload['ok'])
            ? $genSync->firstGenerationUid((array)($payload['publish_state'] ?? []))
            : '';
        $activation = (array)($pushResult['activation'] ?? []);
        $job = $this->lastJob($assistId);
        $proof = [
            'assist_id' => $assistId,
            'deploy_id' => (string)($job['deploy_id'] ?? ''),
            'disk_generation' => (string)($activation['generation'] ?? ''),
            'expected_generation_uid' => $expectedUid,
            'code_commit' => (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
            'theme_build_id' => (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
            'theme_epochs' => $themeEpochs,
            'activated_at' => \date('c'),
        ];
        $path = $this->activateProofPath($websiteCode);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents(
            $path,
            (string)\json_encode($proof, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT),
            \LOCK_EX
        );
    }

    /** @return array<string,mixed> */
    public function readActivateProof(string $websiteCode): array
    {
        $path = $this->activateProofPath($websiteCode);
        if (!\is_file($path)) {
            return [];
        }
        $json = \json_decode((string)\file_get_contents($path), true);

        return \is_array($json) ? $json : [];
    }

    private function activateProofPath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.activate-proof.json';
    }

    private function writePushResult(string $websiteCode, bool $ok, string $reason): void
    {
        $path = $this->pushResultPath($websiteCode);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        // 代次门禁失败必须留到下一次成功激活或新烤完成；nothing_to_push 不得把 stale 盖掉。
        if (!$ok
            && !FpcWarmBakeIdentity::isStalePushReason($reason)
            && !FpcWarmBakeIdentity::isRejectedPackReason($reason)
        ) {
            $prev = $this->readPushResult($websiteCode);
            $prevReason = (string)($prev['reason'] ?? '');
            if (FpcWarmBakeIdentity::isStalePushReason($prevReason)
                || FpcWarmBakeIdentity::isRejectedPackReason($prevReason)
            ) {
                return;
            }
        }
        $payload = [
            'ok' => $ok,
            'reason' => $reason,
            'at' => \date('c'),
        ];
        @\file_put_contents($path, (string)\json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), \LOCK_EX);
    }

    private function clearPushResult(string $websiteCode): void
    {
        $path = $this->pushResultPath($websiteCode);
        if (\is_file($path)) {
            @\unlink($path);
        }
    }

    private function pushResultPath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.push-result.json';
    }

    private function clearRenderCompleteMarker(string $websiteCode): void
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';
        $path = \rtrim($this->bp, '\\/') . '/var/fpc-warm/' . $safe . '.render-complete';
        if (\is_file($path)) {
            @\unlink($path);
        }
    }
}
