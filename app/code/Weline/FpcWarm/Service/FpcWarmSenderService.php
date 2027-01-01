<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

use Weline\Framework\Manager\ObjectManager;
use Weline\FpcWarm\Model\FpcWarmAssist;
use Weline\FpcWarm\Model\FpcWarmFailure;
use Weline\FpcWarm\Model\FpcWarmJob;
use Weline\FpcWarm\Model\FpcWarmOutbox;
use Weline\Seo\Api\Sitemap\SitemapBakeSource;

/**
 * 协助预热主链路（在「帮别人预热」的本机侧）：
 * 读目标站 sitemap 全量 locs（含全部语言/币种路径变体）→ 子进程池按线上域名渲染
 * → 打包 → 推送（或按 rsync 逃生门落盘）→ 登记任务进度。
 */
final class FpcWarmSenderService
{
    private const BATCH_SIZE = 100;
    private const PUSH_CHUNK_LEAVES = 2; // 每片回传的页数（上行慢链路下单请求不宜过大，否则长时间占用线上 worker）
    private const SSH_SHIP_BATCH = 100; // SSH 边烤边传：每轮只 stage 当前已入队的一批，禁止攒齐全部 pending 再传
    private const PUSH_PARALLEL = 1; // 并发分片数（单站单进程；多 TCP 连接才能线性提速）

    /** 站点级互斥锁句柄（进程生命周期内持有，防同站并发实例）。 */
    private static array $siteLocks = [];

    /** @var array<string,int> 最近一次 locs 响应里的 path → FPC TTL */
    private array $lastTtls = [];

    /** @var array<string,string> 最近一次 locs 响应里的 path → 分类（sitemap entity/module） */
    private array $lastCategoriesByPath = [];

    /** 是否向线上请求每条 URL 的 FPC TTL（缺失/过期判定时需要）。 */
    private bool $wantTtl = false;

    /** 是否向线上请求 path → 分类映射（按分类筛选/失败归类时需要）。 */
    private bool $wantCategories = false;

    /** @var array<int,array<string,array{id:int,status:string}>> assist_id => path => 台账行（避免逐页查库） */
    private array $failureIndex = [];

    /** 最近一次 syncGet 失败是否确定性（404/403 等：重试不会变好，盘点须快速失败不再空转）。 */
    private bool $lastSyncDeterministicFailure = false;

    // 连接类错误的重试轮数：隧道可能长时间抖动，宁可多等几轮也不要把页判死。
    private const MAX_CONN_RETRIES = 30;
    private const MAX_RECONCILE_PASSES = 3;
    private const WAIT_DB_SECONDS = 30;

    private readonly string $bp;
    private readonly FpcWarmEnvProfile $envProfile;

    /**
     * 强制预热：本次运行忽略「已预热/TTL/断点」选择，全量重烤，并在激活时跳过
     * 线上版本断言（后台「临时强制预热」窗口或 CLI --force 置位）。
     */
    private bool $force = false;

    public function __construct(?string $bp = null, ?FpcWarmEnvProfile $envProfile = null)
    {
        $this->bp = $bp ?? (string)\BP;
        $this->envProfile = $envProfile ?? new FpcWarmEnvProfile($this->bp);
    }

    /**
     * 执行一次完整协助预热。
     *
     * @param array{assist_id:int,website_code:string,origin:string,host:string,concurrency?:int} $target
     * @param callable(array<string,mixed>):void|null $onProgress
     * @return array{ok:bool,reason?:string,job_id?:int,rendered?:int,pushed?:int,failed?:int,package_dir?:string}
     */
    public function run(array $target, ?callable $onProgress = null, ?callable $shouldStop = null): array
    {
        $assistId = (int)($target['assist_id'] ?? 0);
        $websiteCode = \trim((string)($target['website_code'] ?? ''));
        $origin = \rtrim(\trim((string)($target['origin'] ?? '')), '/');
        $host = \trim((string)($target['host'] ?? ''));
        if ($websiteCode === '' || $origin === '' || $host === '') {
            return ['ok' => false, 'reason' => 'target_incomplete'];
        }

        // 一站一进程：同站同类任务只允许一个实例，避免共享资源串站。
        if (!$this->acquireSiteLock($websiteCode, 'warm')) {
            return ['ok' => false, 'reason' => 'site_warm_busy'];
        }

        // 烘焙环境必须已生成（由 AssistService 在登记时写入）；渲染改连单次预热临时库时由调用方给出其环境。
        $renderEnvFile = \trim((string)($target['render_env_file'] ?? ''));
        $envPath = $renderEnvFile !== '' ? $renderEnvFile : $this->envProfile->path($websiteCode);
        if (!\is_file($envPath)) {
            return ['ok' => false, 'reason' => 'env_profile_missing'];
        }

        // 全量 locs：sitemap 全烤（含语言/币种路径变体），不是抽样。
        // limit>0 仅用于单 URL 试点/分阶段验证，正式协助预热不传（全量）。
        $assist = $this->loadAssist($assistId);
        $this->force = !empty($target['force']);
        $scope = \strtolower(\trim((string)($target['scope'] ?? '')));
        if ($this->force) {
            // 强制预热：不看已预热/TTL，全量重烤；并丢弃断点，避免 spool 里已完成的页被跳过。
            $scope = 'all';
            $target['fresh'] = 1;
        }
        if ($scope === '') {
            $scope = !empty($target['missing_only']) ? 'missing_expired' : 'all';
        }
        if (!\in_array($scope, ['all', 'missing', 'expired', 'missing_expired', 'failed'], true)) {
            return ['ok' => false, 'reason' => 'invalid_scope:' . $scope];
        }
        $statePath = $this->statePath($websiteCode);
        $identity = [
            'assist_id' => $assistId,
            'origin' => $origin,
            'host' => $host,
            'code_commit' => (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
            'theme_build_id' => (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
        ];
        $profile = $this->envProfile->read($websiteCode);
        if (\is_array($profile) && !empty($profile['has_static_contract'])) {
            $identity['bake_contract'] = \json_encode([
                'theme_build_id' => (string)($profile['theme_build_id'] ?? ''),
                'static_flat_urls' => !empty($profile['static_flat_urls']),
                'static_rand_version' => !empty($profile['static_rand_version']),
                'system_deploy' => (string)($profile['system_deploy'] ?? ''),
            ], \JSON_UNESCAPED_SLASHES);
        }
        $themeBatches = $this->normalizeThemeBatches((array)($target['theme_batches'] ?? []));
        if ($themeBatches !== []) {
            $identity['theme_batches'] = \json_encode($themeBatches);
        }
        // 渲染断点续跑：勿重新 SSH 拉全站 action=locs（万级 JSON 可卡数分钟）。
        $checkpoint = empty($target['fresh']) && !$this->force ? $this->loadState($statePath, $identity) : null;
        $resumeBreakpoint = false;
        $locs = [];
        if ($checkpoint !== null) {
            $cursor = (int)($checkpoint['cursor'] ?? 0);
            $savedLocs = (array)($checkpoint['locs'] ?? []);
            if ($cursor > 0 && $savedLocs !== [] && $cursor < \count($savedLocs)) {
                $resumeBreakpoint = true;
                $locs = $savedLocs;
            }
        }
        $categories = $this->normalizeCategories($target['categories'] ?? [], (string)($target['category'] ?? ''));
        $retryPaths = \array_values(\array_filter(
            \array_map('strval', (array)($target['retry_paths'] ?? [])),
            static fn (string $p): bool => $p !== ''
        ));
        if (!$resumeBreakpoint) {
        $this->wantTtl = \in_array($scope, ['missing', 'expired', 'missing_expired'], true);
        $this->wantCategories = $categories !== [] || $scope === 'failed' || !empty($target['with_categories']);
        $locs = $this->sitemapLocs($websiteCode, $assist, '');
        // 只烤站点已启用的语言：sitemap/hreflang 会列出全部语言变体，未启用的前缀线上只会 404/301，
        // 白烧 CPU 又制造海量失败台账。取不到启用池时保持原样（不误删）。
        $enabledLocales = $this->enabledLocaleCodes($websiteCode);
        if ($enabledLocales !== []) {
            $locs = $this->filterEnabledLocales($locs, $enabledLocales);
        }
        $locs = $this->filterLocsByCategories($locs, $categories);

        if ($retryPaths !== []) {
            $allowed = \array_fill_keys($retryPaths, true);
            $locs = \array_values(\array_filter($locs, static fn (string $p): bool => isset($allowed[$p])));
            if ($locs === []) {
                // 台账里的失败页可能已从 sitemap 下线：仍按原路径重试，避免「点了没反应」。
                $locs = $retryPaths;
            }
        }
        if ($scope === 'failed') {
            $locs = $this->failedScopeLocs($assistId, $locs, $categories);
            if ($locs === []) {
                return ['ok' => true, 'reason' => 'nothing_failed', 'rendered' => 0, 'total' => 0];
            }
        } elseif ($scope !== 'all') {
            $scoped = $this->scopeLocs($assist, $locs, $scope);
            if ($scoped === null) {
                return ['ok' => false, 'reason' => 'warmed_list_unavailable'];
            }
            $locs = $scoped;
            if ($locs === []) {
                return ['ok' => true, 'reason' => 'nothing_missing', 'rendered' => 0, 'total' => 0];
            }
        }
        }

        $limit = \max(0, (int)($target['limit'] ?? 0));
        if ($limit > 0 && \count($locs) > $limit) {
            $locs = \array_slice($locs, 0, $limit);
        }
        if (!empty($target['dry_run'])) {
            return [
                'ok' => true,
                'reason' => 'dry_run',
                'scope' => $scope,
                'total' => \count($locs),
                'categories' => $this->countByCategory($locs),
                'sample' => \array_slice($locs, 0, 5),
            ];
        }
        if ($locs === []) {
            return ['ok' => false, 'reason' => 'no_sitemap_locs'];
        }

        // 断点续跑：身份（assist/站点/版本）一致就复用上次的 deploy_id / spool / 游标，
        // 做一批是一批，连接断了不丢已完成的批次。
        $state = $resumeBreakpoint ? $checkpoint : (empty($target['fresh']) ? $this->loadState($statePath, $identity) : null);
        $resumedFrom = 0;
        if ($state === null) {
            $deployId = 'fw-' . $websiteCode . '-' . \date('YmdHis') . '-' . \bin2hex(\random_bytes(3));
            $state = [
                'version' => 1,
                'identity' => $identity,
                'deploy_id' => $deployId,
                'package_dir' => $this->packageDir($deployId),
                'locs' => $locs,
                'cursor' => 0,
                'rendered' => 0,
                'failures' => [],
                'job_id' => 0,
                'created_at' => \date('c'),
            ];
        } else {
            $resumedFrom = (int)($state['cursor'] ?? 0);
            if (!\is_array($state['locs'] ?? null) || $state['locs'] === []) {
                $state['locs'] = $locs;
            }
        }
        $state['spool'] = (string)($state['spool'] ?? ((string)$state['package_dir'] . '.leaves.jsonl'));
        $deployId = (string)$state['deploy_id'];
        $packageDir = (string)$state['package_dir'];
        $spoolPath = (string)$state['spool'];
        if (!\is_dir($packageDir) && !@\mkdir($packageDir, 0775, true) && !\is_dir($packageDir)) {
            return ['ok' => false, 'reason' => 'package_dir_create_failed'];
        }
        if ($themeBatches !== [] && !$this->writeDeployThemeBatches($deployId, $themeBatches)) {
            return ['ok' => false, 'reason' => 'theme_batches_write_failed'];
        }
        $this->saveState($statePath, $state);
        if ($resumedFrom === 0) {
            @\unlink($this->renderCompletePath($websiteCode));
            $this->purgeStaleOutbox($assistId, $websiteCode, true);
        }

        $job = $this->jobForState($state, $assistId, $websiteCode, \count($state['locs']));
        $jobId = (int)$job->getId();
        $state['job_id'] = $jobId;

        // CLI/巡检未传或传 0 表示「用模块默认」，不能 max(1, 0) 压成单 worker / 单页一批。
        $concurrency = (int)($target['concurrency'] ?? 0);
        if ($concurrency <= 0) {
            $concurrency = FpcWarmProcessPool::DEFAULT_CONCURRENCY;
        }
        $pool = new FpcWarmProcessPool(
            $this->bp,
            $envPath,
            $host,
            (string)(\parse_url($origin, \PHP_URL_SCHEME) ?: 'https'),
            $concurrency,
            \max(0, (int)($target['timeout'] ?? 0)) ?: FpcWarmProcessPool::DEFAULT_TIMEOUT_SEC,
            // 隧道看门狗回收隧道时 touch 此文件，池据此立刻换 worker（默认仓内 var）。
            (string)(\getenv('FPCWARM_TUNNEL_POISON_FILE') ?: (\rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR
                . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . '.tunnel-recycled')),
            fn (string $error): bool => $this->isConnectionError($error),
        );

        // 叶面 HTML 不驻留内存：每页渲染完成立即落 spool 文件，打包阶段流式读回。
        // 全量协助预热是万页级，常驻全部 HTML 会把 PHP 进程撑爆。
        if ($resumedFrom > 0 && \is_file($spoolPath)) {
            $this->dedupeSpool($spoolPath);
        } elseif ($resumedFrom > 0) {
            // spool 丢了但游标还在：只能从头再烤，绝不带着空洞打包。
            $state['cursor'] = 0;
            $state['rendered'] = 0;
            $resumedFrom = 0;
        }
        $spool = @\fopen($spoolPath, 'ab');
        if ($spool === false) {
            return ['ok' => false, 'reason' => 'spool_open_failed'];
        }

        $batchSize = (int)($target['batch'] ?? 0);
        if ($batchSize <= 0) {
            $batchSize = self::BATCH_SIZE;
        }
        $total = \count($state['locs']);
        // 续跑时 spool 里已完成的页不再重复渲染。
        $spoolDone = $this->spoolPathSet($spoolPath);
        $this->setJobStatus($job, FpcWarmJob::STATUS_RENDERING, ['rendered' => (int)$state['rendered']]);
        $interrupted = false;
        $pushOnly = !empty($target['push_only']); // 只做回传+激活（渲染已完成、spool 已就绪时）
        if (!$pushOnly) {
        while ((int)$state['cursor'] < $total) {
            if ($shouldStop !== null && $shouldStop()) {
                $interrupted = true;
                break;
            }
            // 连不上就等（隧道/库恢复即继续），不把整轮判死。
            if (!$this->waitForDb($websiteCode, $shouldStop)) {
                $interrupted = true;
                break;
            }
            $batch = \array_slice($state['locs'], (int)$state['cursor'], $batchSize);
            $batch = \array_values(\array_filter($batch, static fn ($p): bool => !isset($spoolDone[(string)$p])));
            if ($batch !== [] && !$this->renderBatchWithRetry(\array_values(\array_map('strval', $batch)), $pool, $state, $onProgress, $deployId, $origin, $websiteCode, $spool, $shouldStop, $spoolDone)) {
                $interrupted = true;
                break;
            }
            $state['cursor'] = (int)$state['cursor'] + $batchSize;
            \fflush($spool);
            $this->saveState($statePath, $state);
            $this->setJobStatus($job, FpcWarmJob::STATUS_RENDERING, [
                'rendered' => (int)$state['rendered'],
                'failed' => \count($state['failures']),
            ]);
        }

        // 收尾补齐：以「sitemap 里还没烤成功的页」为准继续补，直到没有要预热的。
        $reconcilePass = 0;
        while (!$interrupted && $reconcilePass < self::MAX_RECONCILE_PASSES) {
            $missing = $this->missingLocs($state['locs'], $spoolPath, (array)($state['failures'] ?? []));
            if ($missing === []) {
                break;
            }
            $reconcilePass++;
            $before = (int)$state['rendered'];
            foreach (\array_chunk($missing, $batchSize) as $chunk) {
                if (!$this->waitForDb($websiteCode, $shouldStop)
                    || !$this->renderBatchWithRetry($chunk, $pool, $state, $onProgress, $deployId, $origin, $websiteCode, $spool, $shouldStop, $spoolDone)
                ) {
                    $interrupted = true;
                    break 2;
                }
                $this->saveState($statePath, $state);
            }
            if ((int)$state['rendered'] <= $before) {
                break; // 零进展，避免空转
            }
        }
        }
        \fclose($spool);

        if ($pushOnly) {
            return $this->drainOutboxAndActivate($assist, $websiteCode, $origin, $host, $shouldStop, $job);
        }

        if ($interrupted) {
            $this->saveState($statePath, $state);
            $this->setJobStatus($job, FpcWarmJob::STATUS_QUEUED, [
                'rendered' => (int)$state['rendered'],
                'failed' => \count($state['failures']),
            ]);

            return [
                'ok' => false,
                'reason' => 'interrupted',
                'job_id' => $jobId,
                'deploy_id' => $deployId,
                'rendered' => (int)$state['rendered'],
                'failed' => \count($state['failures']),
                'cursor' => (int)$state['cursor'],
                'total' => $total,
                'resumed_from' => $resumedFrom,
                'resume_hint' => 'php bin/w fpc-warm:warm --assist-id=' . $assistId,
            ];
        }

        if ((int)$state['rendered'] === 0) {
            $this->setJobStatus($job, FpcWarmJob::STATUS_FAILED, ['failures' => $state['failures']]);

            return ['ok' => false, 'reason' => 'all_render_failed', 'job_id' => $jobId];
        }

        // 渲染完成：任务进入「待回传」，回传由 push（HTTP 分片或 SSH 直传）消费 outbox。
        $this->setJobStatus($job, FpcWarmJob::STATUS_PUSHING, [
            'rendered' => (int)$state['rendered'],
            'failed' => \count((array)($state['failures'] ?? [])),
        ]);
        @\file_put_contents($this->renderCompletePath($websiteCode), $deployId . "\n", \LOCK_EX);

        return [
            'ok' => true,
            'reason' => 'render_complete_pending_push',
            'job_id' => $jobId,
            'deploy_id' => $deployId,
            'rendered' => (int)$state['rendered'],
            'failed' => \count($state['failures']),
            'package_dir' => $packageDir,
            'resumed_from' => $resumedFrom,
            'push_hint' => 'php bin/w fpc:warm push --assist-id=' . $assistId,
        ];
    }

    /**
     * 分片回传 + 线上激活（纯 HTTP，地址+token）。
     *
     * @param array<string,mixed> $state
     * @return array{ok:bool,reason?:string,pushed?:int,chunks?:int,activation?:array<string,mixed>}
     */
    private function syncPush(FpcWarmAssist $assist, string $spoolPath, array &$state, string $statePath, ?callable $shouldStop): array
    {
        $syncUrl = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL));
        $sealed = (string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET);
        if ($syncUrl === '' || $sealed === '') {
            return ['ok' => false, 'reason' => 'sync_url_or_token_missing'];
        }
        $token = $this->unsealToken($sealed);
        if ($token === '') {
            return ['ok' => false, 'reason' => 'token_unseal_failed'];
        }
        $origin = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN);
        $websiteCode = (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE);
        $host = (string)(\parse_url($origin, \PHP_URL_HOST) ?: '');
        $deployId = (string)$state['deploy_id'];
        $codeCommit = (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT);
        $themeBuildId = (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID);

        $pushed = (int)($state['push_cursor'] ?? 0);
        $chunks = (int)($state['push_chunks'] ?? 0);
        $buffer = [];
        $window = [];
        $index = 0;
        $flushWindow = function (array &$window, int &$pushed, int &$chunks) use ($token, $syncUrl, $host, $deployId, &$state, $statePath): array {
            if ($window === []) {
                return ['ok' => true];
            }
            $r = $this->pushWindow($token, $syncUrl, $host, $deployId, $window);
            if (empty($r['ok'])) {
                return $r;
            }
            $pushed += \array_sum(\array_column($window, 'leaves'));
            $state['push_cursor'] = $pushed;
            $state['push_chunks'] = $chunks;
            $this->saveState($statePath, $state);
            $window = [];

            return ['ok' => true];
        };
        foreach ($this->spoolLeaves($spoolPath) as $leaf) {
            $index++;
            if ($index <= $pushed) {
                continue; // 已推送过的分片不重复
            }
            $buffer[] = $leaf;
            if (\count($buffer) >= self::PUSH_CHUNK_LEAVES) {
                $chunk = $this->buildChunkBody($websiteCode, $origin, $codeCommit, $themeBuildId, $deployId, $chunks, $buffer);
                if (empty($chunk['ok'])) {
                    return ['ok' => false, 'reason' => (string)($chunk['error'] ?? 'chunk_build_failed'), 'pushed' => $pushed];
                }
                $window[] = ['no' => $chunks, 'body' => (string)$chunk['body'], 'leaves' => \count($buffer)];
                $chunks++;
                $buffer = [];
                if (\count($window) >= self::PUSH_PARALLEL) {
                    $r = $flushWindow($window, $pushed, $chunks);
                    if (empty($r['ok'])) {
                        return ['ok' => false, 'reason' => (string)($r['error'] ?? 'window_push_failed'), 'pushed' => $pushed];
                    }
                }
            }
        }
        if ($buffer !== []) {
            $chunk = $this->buildChunkBody($websiteCode, $origin, $codeCommit, $themeBuildId, $deployId, $chunks, $buffer);
            if (empty($chunk['ok'])) {
                return ['ok' => false, 'reason' => (string)($chunk['error'] ?? 'chunk_build_failed'), 'pushed' => $pushed];
            }
            $window[] = ['no' => $chunks, 'body' => (string)$chunk['body'], 'leaves' => \count($buffer)];
            $chunks++;
        }
        $r = $flushWindow($window, $pushed, $chunks);
        if (empty($r['ok'])) {
            return ['ok' => false, 'reason' => (string)($r['error'] ?? 'window_push_failed'), 'pushed' => $pushed];
        }

        $activation = $this->remoteActivate($token, $syncUrl, $host, $websiteCode, $origin, $deployId, $codeCommit, $themeBuildId, $pushed);
        if (empty($activation['ok'])) {
            return ['ok' => false, 'reason' => 'activate_failed:' . (string)($activation['reason'] ?? ''), 'pushed' => $pushed, 'chunks' => $chunks];
        }

        return ['ok' => true, 'pushed' => $pushed, 'chunks' => $chunks, 'activation' => $activation];
    }

    /**
     * 构建分片包（manifest + entries + payloads）并压成 tar.gz，返回 base64 请求体。
     *
     * @param list<array{path:string,html:string,lang:string,currency:string}> $leaves
     * @return array{ok:bool,error?:string,body?:string}
     */
    private function buildChunkBody(string $websiteCode, string $origin, string $codeCommit, string $themeBuildId, string $deployId, int $chunkNo, array $leaves): array
    {
        $chunkDir = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . 'chunks' . \DIRECTORY_SEPARATOR . $deployId . \DIRECTORY_SEPARATOR . $chunkNo;
        // 分片号跨进程会重置：先清掉同名旧目录，避免旧 payload 混进新分片包。
        $this->purgeDir($chunkDir);
        $builder = new FpcWarmPackageBuilder($chunkDir, $websiteCode, $origin, $this->defaultLang($websiteCode), 'CNY');
        $build = $builder->build($leaves, [
            'warm_mode' => 'assist',
            'deploy_id' => $deployId,
            'code_commit' => $codeCommit,
            'theme_build_id' => $themeBuildId,
            'theme_batches' => $this->deployThemeBatches($deployId),
        ]);
        if (empty($build['ok'])) {
            $this->purgeDir($chunkDir);

            return ['ok' => false, 'error' => 'chunk_build_failed:' . (string)($build['reason'] ?? '')];
        }
        $tarPath = $chunkDir . '.tar.gz';
        try {
            if (\is_file($tarPath)) {
                @\unlink($tarPath);
            }
            $tar = new \PharData($tarPath);
            $tar->buildFromDirectory($chunkDir);
        } catch (\Throwable $e) {
            $this->purgeDir($chunkDir);

            return ['ok' => false, 'error' => 'chunk_tar_failed:' . $e->getMessage()];
        }
        $bytes = (string)\file_get_contents($tarPath);
        @\unlink($tarPath);
        $this->purgeDir($chunkDir);
        if ($bytes === '') {
            return ['ok' => false, 'error' => 'chunk_tar_empty'];
        }

        return ['ok' => true, 'body' => \base64_encode($bytes)];
    }

    /**
     * 并发推送一组分片；5xx/传输错误在窗口内重试。
     *
     * @param list<array{no:int,body:string,leaves:int}> $window
     * @return array{ok:bool,error?:string}
     */
    private function pushWindow(string $token, string $syncUrl, string $host, string $deployId, array $window): array
    {
        if (\count($window) === 1) {
            // 单分片：走已验证的同步 curl 路径（multi 在部分服务端握手场景不可靠）。
            $item = $window[0];

            return $this->sendSingle($token, $syncUrl, $host, $deployId, (int)$item['no'], (string)$item['body']);
        }
        $pending = $window;
        for ($round = 1; $round <= 3; $round++) {
            $results = $this->multiSend($token, $syncUrl, $host, $deployId, $pending);
            $retry = [];
            foreach ($pending as $i => $item) {
                $r = $results[$i] ?? ['ok' => false, 'error' => 'no_result'];
                if (!empty($r['ok'])) {
                    continue;
                }
                $err = (string)($r['error'] ?? '');
                if (\str_contains($err, 'http_5') || \str_contains($err, 'curl_error') || $err === 'no_result') {
                    $retry[] = $item;
                } else {
                    return ['ok' => false, 'error' => $err];
                }
            }
            if ($retry === []) {
                return ['ok' => true];
            }
            $pending = \array_values($retry);
            \sleep(15);
        }

        return ['ok' => false, 'error' => 'chunk_retries_exhausted'];
    }

    /**
     * 同步发送单个分片（curl_exec，传输错误/5xx 重试）。
     *
     * @return array{ok:bool,error?:string,generation?:string}
     */
    private function sendSingle(string $token, string $syncUrl, string $host, string $deployId, int $chunkNo, string $body): array
    {
        $url = \rtrim($syncUrl, '/') . '?action=push&deploy_id=' . \rawurlencode($deployId) . '&chunk=' . $chunkNo;
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/octet-stream',
            'X-FpcWarm-Encoding: base64',
            'Accept: application/json',
            'User-Agent: WelineFpcWarm/1.0',
        ];
        if ($host !== '' && \str_contains($syncUrl, '127.0.0.1')) {
            $headers[] = 'Host: ' . $host;
        }
        $ch = \curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'error' => 'curl_init_failed'];
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $body,
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_TIMEOUT => 120,
            \CURLOPT_CONNECTTIMEOUT => 15,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = '';
        $status = 0;
        $err = '';
        // 隧道抖动可能持续数分钟：最多等 ~10 分钟，别把整轮判死。
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $resp = (string)\curl_exec($ch);
            $status = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
            $err = (string)\curl_error($ch);
            if ($err === '' && $status > 0 && $status < 500) {
                break;
            }
            \sleep(20);
        }
        \curl_close($ch);
        $json = \json_decode($resp, true);
        if ($err !== '') {
            return ['ok' => false, 'error' => 'curl_error:' . $err];
        }
        if ($status >= 200 && $status < 300 && \is_array($json) && !empty($json['ok'])) {
            return ['ok' => true, 'generation' => (string)($json['generation'] ?? '')];
        }
        $errorText = \is_array($json) ? (string)($json['error'] ?? '') : \substr($resp, 0, 120);

        // 截断/解包类错误属传输偶发：换一片重传即可，不把整轮判死。
        return ['ok' => false, 'error' => 'http_' . $status . ':' . $errorText, 'retryable' => $this->isRetryablePushError($errorText)];
    }

    /**
     * 并发发送（curl_multi）。inbox 目录按分片号隔离，互不干扰。
     *
     * @param list<array{no:int,body:string,leaves:int}> $items
     * @return array<int,array{ok:bool,error?:string,generation?:string}>
     */
    private function multiSend(string $token, string $syncUrl, string $host, string $deployId, array $items): array
    {
        $mh = \curl_multi_init();
        if ($mh === false) {
            return [];
        }
        $handles = [];
        foreach ($items as $i => $item) {
            $url = \rtrim($syncUrl, '/') . '?action=push&deploy_id=' . \rawurlencode($deployId) . '&chunk=' . (int)$item['no'];
            $headers = [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/octet-stream',
                'X-FpcWarm-Encoding: base64',
                'Accept: application/json',
                'User-Agent: WelineFpcWarm/1.0',
            ];
            if ($host !== '' && \str_contains($syncUrl, '127.0.0.1')) {
                $headers[] = 'Host: ' . $host;
            }
            $ch = \curl_init($url);
            if ($ch === false) {
                continue;
            }
            \curl_setopt_array($ch, [
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_POST => true,
                \CURLOPT_POSTFIELDS => (string)$item['body'],
                \CURLOPT_HTTPHEADER => $headers,
                \CURLOPT_TIMEOUT => 900,
                \CURLOPT_CONNECTTIMEOUT => 15,
                \CURLOPT_SSL_VERIFYPEER => false,
                \CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            \curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }

        $active = null;
        do {
            $status = \curl_multi_exec($mh, $active);
            if ($active) {
                \curl_multi_select($mh, 1.0);
            }
        } while ($active && $status === \CURLM_OK);

        $out = [];
        foreach ($handles as $i => $ch) {
            $resp = (string)\curl_multi_getcontent($ch);
            $code = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
            $err = (string)\curl_error($ch);
            \curl_multi_remove_handle($mh, $ch);
            \curl_close($ch);
            $json = \json_decode($resp, true);
            if ($err !== '') {
                $out[$i] = ['ok' => false, 'error' => 'curl_error:' . $err];
            } elseif ($code >= 200 && $code < 300 && \is_array($json) && !empty($json['ok'])) {
                $out[$i] = ['ok' => true, 'generation' => (string)($json['generation'] ?? '')];
            } else {
                $out[$i] = ['ok' => false, 'error' => 'http_' . $code . ':' . (\is_array($json) ? (string)($json['error'] ?? '') : \substr($resp, 0, 120))];
            }
        }
        \curl_multi_close($mh);

        return $out;
    }

    /**
     * @deprecated 已被 buildChunkBody + pushWindow 取代（保留至清理）。
     * 推一个分片包（base64 请求体，绕开 WLS body_attack_guard 对压缩二进制的误杀）。
     *
     * @param list<array{path:string,html:string,lang:string,currency:string}> $leaves
     * @return array{ok:bool,error?:string,generation?:string,imported?:int}
     */
    private function pushChunk(string $token, string $syncUrl, string $host, string $websiteCode, string $origin, string $deployId, int $chunkNo, string $codeCommit, string $themeBuildId, array $leaves): array
    {
        $chunkDir = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . 'chunks' . \DIRECTORY_SEPARATOR . $deployId . \DIRECTORY_SEPARATOR . $chunkNo;
        // 分片号跨进程会重置：先清掉同名旧目录，避免旧 payload 混进新分片包。
        $this->purgeDir($chunkDir);
        $builder = new FpcWarmPackageBuilder($chunkDir, $websiteCode, $origin, $this->defaultLang($websiteCode), 'CNY');
        $build = $builder->build($leaves, [
            'warm_mode' => 'assist',
            'deploy_id' => $deployId,
            'code_commit' => $codeCommit,
            'theme_build_id' => $themeBuildId,
            'theme_batches' => $this->deployThemeBatches($deployId),
        ]);
        if (empty($build['ok'])) {
            $this->purgeDir($chunkDir);

            return ['ok' => false, 'error' => 'chunk_build_failed:' . (string)($build['reason'] ?? '')];
        }

        $tarPath = $chunkDir . '.tar.gz';
        try {
            if (\is_file($tarPath)) {
                @\unlink($tarPath);
            }
            $tar = new \PharData($tarPath);
            $tar->buildFromDirectory($chunkDir);
        } catch (\Throwable $e) {
            $this->purgeDir($chunkDir);

            return ['ok' => false, 'error' => 'chunk_tar_failed:' . $e->getMessage()];
        }
        $bytes = (string)\file_get_contents($tarPath);
        @\unlink($tarPath);
        $this->purgeDir($chunkDir);
        if ($bytes === '') {
            return ['ok' => false, 'error' => 'chunk_tar_empty'];
        }

        $url = \rtrim($syncUrl, '/') . '?action=push&deploy_id=' . \rawurlencode($deployId);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/octet-stream',
            'X-FpcWarm-Encoding: base64',
            'Accept: application/json',
            'User-Agent: WelineFpcWarm/1.0',
        ];
        if ($host !== '' && \str_contains($syncUrl, '127.0.0.1')) {
            $headers[] = 'Host: ' . $host;
        }
        $ch = \curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'error' => 'curl_init_failed'];
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => \base64_encode($bytes),
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_TIMEOUT => 120,
            \CURLOPT_CONNECTTIMEOUT => 15,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        // 隧道抖动/线上 worker 饱和：传输层错误与 5xx 都重试（HTTP 业务错误不重试）。
        $resp = '';
        $status = 0;
        $err = '';
        // 隧道抖动可能持续数分钟：最多等 ~10 分钟，别把整轮判死。
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $resp = (string)\curl_exec($ch);
            $status = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
            $err = (string)\curl_error($ch);
            if ($err === '' && $status > 0 && $status < 500) {
                break;
            }
            \sleep(20);
        }
        \curl_close($ch);

        if ($resp === '' && $err !== '') {
            return ['ok' => false, 'error' => 'curl_error:' . $err];
        }
        $json = \json_decode($resp, true);
        if ($status >= 200 && $status < 300 && \is_array($json) && !empty($json['ok'])) {
            return ['ok' => true, 'generation' => (string)($json['generation'] ?? ''), 'imported' => (int)($json['imported'] ?? 0)];
        }

        return ['ok' => false, 'error' => 'push_http_' . $status . ':' . \substr(\is_array($json) ? (string)($json['error'] ?? '') : $resp, 0, 200)];
    }

    /** 调线上 activate（按 deploy 原子切换）。 @return array{ok:bool,reason?:string,generation?:string,warmed?:int} */
    private function remoteActivate(string $token, string $syncUrl, string $host, string $websiteCode, string $origin, string $deployId, string $codeCommit, string $themeBuildId, int $expectedCount): array
    {
        $url = \rtrim($syncUrl, '/') . '?action=activate';
        $post = \http_build_query([
            'deploy_id' => $deployId,
            'code_commit' => $codeCommit,
            'theme_build_id' => $themeBuildId,
            'website_code' => $websiteCode,
            'origin' => $origin,
            'expected_count' => $expectedCount,
            'force' => $this->force ? '1' : '0',
        ]);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
            'User-Agent: WelineFpcWarm/1.0',
        ];
        if ($host !== '' && \str_contains($syncUrl, '127.0.0.1')) {
            $headers[] = 'Host: ' . $host;
        }
        $last = ['ok' => false, 'reason' => 'not_attempted'];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = \curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'reason' => 'curl_init_failed'];
            }
            \curl_setopt_array($ch, [
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_POST => true,
                \CURLOPT_POSTFIELDS => $post,
                \CURLOPT_HTTPHEADER => $headers,
                \CURLOPT_TIMEOUT => 120,
                \CURLOPT_CONNECTTIMEOUT => 15,
                \CURLOPT_SSL_VERIFYPEER => false,
                \CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            $resp = (string)\curl_exec($ch);
            $status = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
            \curl_close($ch);
            $json = \json_decode($resp, true);
            if ($status >= 200 && $status < 300 && \is_array($json) && !empty($json['ok'])) {
                return ['ok' => true, 'generation' => (string)($json['generation'] ?? ''), 'warmed' => (int)($json['warmed'] ?? 0)];
            }
            $last = ['ok' => false, 'reason' => 'http_' . $status . ':' . (\is_array($json) ? (string)($json['error'] ?? '') : \substr($resp, 0, 120))];
            \sleep(15);
        }

        return $last;
    }

    /** 递归删除目录（分片临时目录）。 */
    private function purgeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach ((array)@\scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $item;
            if (\is_dir($path) && !\is_link($path)) {
                $this->purgeDir($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }

    /** 渲染完成标记文件（push 进程据此判断可以收尾 activate）。 */
    private function renderCompletePath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . $safe . '.render-complete';
    }

    /**
     * 站点级任务是否在跑（只探测、不持有锁）：巡检等外部调度用它判断
     * 「本 tick 还要不要拉起 warm/push」，避免对运行中的实例发起重复启动。
     * 无法打开锁文件时按忙处理（fail-safe：宁可跳过一轮，也不误启动并发实例）。
     */
    public function isSiteBusy(string $websiteCode, string $kind): bool
    {
        $kind = \in_array($kind, ['warm', 'push'], true) ? $kind : 'warm';
        $path = $this->siteLockPath($websiteCode, $kind);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            return false;
        }
        $fh = @\fopen($path, 'c');
        if ($fh === false) {
            return true;
        }
        $busy = !\flock($fh, \LOCK_EX | \LOCK_NB);
        if (!$busy) {
            \flock($fh, \LOCK_UN);
        }
        @\fclose($fh);
        if (!$busy) {
            return false;
        }

        // 锁被持有但没有任何 fpc:warm warm|push 进程在跑 → 是渲染子进程继承了主进程的 flock
        // （主进程被中止后锁留在常驻 fpc:render --serve 上）。此时若照旧判「忙」，巡检会永远
        // 停在 stale_bake_aborting / warm_running 而不再动作。
        // 处理：确认无 warm/push 进程后，终止继承锁的孤儿渲染进程释放锁，再判空闲。
        // 判空闲是安全的：真去启动时 tryAcquireSiteLock() 仍会撞锁，只会得到 site_warm_busy。
        if ($this->hasLiveSiteProcess($kind)) {
            return true;
        }
        $this->releaseInheritedSiteLock($websiteCode, $kind);

        return false;
    }

    private function hasLiveSiteProcess(string $kind): bool
    {
        $lines = [];
        // 用 ps 输出整条命令行再由 PHP 过滤：pgrep -f 会把承载 pattern 的 shell 自身也匹配上，
        // 导致「永远有进程」的假忙。这里显式排除 ps/pgrep 自身的命令行。
        \exec('ps -eo args= 2>/dev/null', $lines);
        $needle = 'fpc:warm ' . $kind . ' --assist-id=';
        foreach ($lines as $line) {
            if (!\str_contains($line, $needle)) {
                continue;
            }
            if (\str_contains($line, 'ps -eo') || \str_contains($line, 'pgrep')) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * 终止继承了站点锁 fd 的孤儿渲染进程（只动 fpc:render，不碰其他进程）。
     */
    private function releaseInheritedSiteLock(string $websiteCode, string $kind): void
    {
        if (!\is_dir('/proc')) {
            return;
        }
        $lock = $this->siteLockPath($websiteCode, $kind);
        if (!\is_file($lock)) {
            return;
        }
        $pids = [];
        \exec('lsof -t ' . \escapeshellarg($lock) . ' 2>/dev/null', $pids);
        foreach ($pids as $pid) {
            $pid = (int)$pid;
            if ($pid <= 1 || $pid === \getmypid() || !\function_exists('posix_kill')) {
                continue;
            }
            $cmdline = (string)@\file_get_contents('/proc/' . $pid . '/cmdline');
            if (!\str_contains($cmdline, 'fpc:render')) {
                continue;
            }
            @\posix_kill($pid, \SIGTERM);
        }
    }

    /** 渲染完成、待 activate 的标记是否存在（巡检判定 push 需求用）。 */
    public function hasRenderComplete(string $websiteCode): bool
    {
        return \is_file($this->renderCompletePath($websiteCode));
    }

    /**
     * 预热克隆/编译前先占 warm 锁。锁若只在 Sender::run 才拿，并发 warm 会同时
     * DROP/CREATE 同一 `_warmrun` 库，编译就会撞上「表不存在」。
     */
    public function tryAcquireSiteLock(string $websiteCode, string $kind): bool
    {
        $kind = \in_array($kind, ['warm', 'push'], true) ? $kind : 'warm';

        return $this->acquireSiteLock($websiteCode, $kind);
    }

    /**
     * 站点级互斥锁（flock，进程退出自动释放）：一站一进程，避免同站多实例串资源。
     * warm 与 push 用不同的锁，允许边烤边传。
     */
    private function acquireSiteLock(string $websiteCode, string $kind): bool
    {
        $key = $kind . ':' . $websiteCode;
        if (isset(self::$siteLocks[$key])) {
            return true;
        }
        $path = $this->siteLockPath($websiteCode, $kind);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $fh = @\fopen($path, 'c');
        if ($fh === false) {
            return false;
        }
        if (!\flock($fh, \LOCK_EX | \LOCK_NB)) {
            @\fclose($fh);

            return false;
        }
        self::$siteLocks[$key] = $fh;

        return true;
    }

    /** 站点级锁文件路径（warm/push 各一把；文件名规则与 acquireSiteLock 一致）。 */
    private function siteLockPath(string $websiteCode, string $kind): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . $safe . '.' . $kind . '.lock';
    }

    /** payload 内容寻址落盘 + outbox 入队（只存路径映射，不存 HTML 本体）。 */
    private function enqueueOutbox(int $assistId, string $deployId, string $path, string $fullUri, string $html, string $lang, string $currency): void
    {
        $sha = \hash('sha256', $html);
        $rel = 'payloads' . \DIRECTORY_SEPARATOR . \substr($sha, 0, 2) . \DIRECTORY_SEPARATOR . $sha . '.html';
        $abs = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . $rel;
        if (!\is_file($abs)) {
            $dir = \dirname($abs);
            if (!\is_dir($dir)) {
                @\mkdir($dir, 0775, true);
            }
            @\file_put_contents($abs, $html);
        }
        try {
            /** @var FpcWarmOutbox $row */
            $row = ObjectManager::getInstance(FpcWarmOutbox::class);
            $row->clearData()
                ->setData(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
                ->setData(FpcWarmOutbox::schema_fields_DEPLOY_ID, $deployId)
                ->setData(FpcWarmOutbox::schema_fields_PATH, $path)
                ->setData(FpcWarmOutbox::schema_fields_FULL_URI, $fullUri)
                ->setData(FpcWarmOutbox::schema_fields_PAYLOAD_RELPATH, $rel)
                ->setData(FpcWarmOutbox::schema_fields_SHA, $sha)
                ->setData(FpcWarmOutbox::schema_fields_BYTES, \strlen($html))
                ->setData(FpcWarmOutbox::schema_fields_LANG, $lang)
                ->setData(FpcWarmOutbox::schema_fields_CURRENCY, $currency)
                ->setData(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
                ->setData(FpcWarmOutbox::schema_fields_CHUNK_NO, 0)
                ->setData(FpcWarmOutbox::schema_fields_CREATED_AT, \date('Y-m-d H:i:s'));
            $row->save();
        } catch (\Throwable $e) {
            // 入队失败不影响渲染：spool 仍是完整记录，可回填
            \fwrite(\STDERR, '[fpc-warm] outbox enqueue failed: ' . $e->getMessage() . \PHP_EOL);
        }
    }

    /**
     * 持续消费 outbox（传一批清一批）；渲染完成且队列清空后调线上 activate。
     *
     * @return array{ok:bool,reason?:string,pushed?:int,chunks?:int,activation?:array<string,mixed>}
     */
    public function drainOutboxAndActivate(FpcWarmAssist $assist, string $websiteCode, string $origin, string $host, ?callable $shouldStop, ?FpcWarmJob $job = null, int $throttleSec = 0, bool $waitForRenderer = true, bool $force = false): array
    {
        $this->force = $force;
        // 一站一进程：同站回传只允许一个实例，避免多站/多实例共享渲染与线上 staging。
        if (!$this->acquireSiteLock($websiteCode, 'push')) {
            return ['ok' => false, 'reason' => 'site_push_busy'];
        }
        $syncUrl = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL));
        $sealed = (string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET);
        if ($syncUrl === '' || $sealed === '') {
            return ['ok' => false, 'reason' => 'sync_url_or_token_missing'];
        }
        $token = $this->unsealToken($sealed);
        if ($token === '') {
            return ['ok' => false, 'reason' => 'token_unseal_failed'];
        }
        $assistId = (int)$assist->getId();
        $codeCommit = (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT);
        $themeBuildId = (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID);
        $markerPath = $this->renderCompletePath($websiteCode);

        // mode=ssh：只走 SSH 整包直传。通道失败把真实 rsync/ssh 原因返回，禁止回退 HTTP 分片。
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh') {
            return $this->pushViaSshLane($assist, $websiteCode, $origin, $shouldStop, $job, $waitForRenderer);
        }
        // mode=online：HTTP 分片通道；配置了 ssh_target 时失败可降级到 ssh。
        $trySshFallback = function (array $httpResult) use ($assist, $websiteCode, $origin, $shouldStop, $job, $waitForRenderer): array {
            if ((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET) === '') {
                return $httpResult;
            }
            \fwrite(\STDERR, '[fpc-warm] HTTP lane failed (' . (string)($httpResult['reason'] ?? '?')
                . '), falling back to SSH lane...' . \PHP_EOL);
            $sshRes = $this->pushViaSshLane($assist, $websiteCode, $origin, $shouldStop, $job, $waitForRenderer);
            if (!empty($sshRes['ok'])) {
                $sshRes['fallback'] = 'http_to_ssh';

                return $sshRes;
            }
            // 两条通道都失败：原因并列呈现，便于一次性定位
            $httpResult['reason'] = (string)($httpResult['reason'] ?? 'http_failed')
                . '|ssh_fallback_failed:' . (string)($sshRes['reason'] ?? $sshRes['error'] ?? '?');

            return $httpResult;
        };

        $pushed = 0;
        $chunks = 0;
        $idle = 0;
        $pushRetries = 0;
        $deployId = $this->resolveActiveDeployId($assistId, $websiteCode, $markerPath);
        if ($job === null && $assistId > 0 && $deployId !== '') {
            $job = $this->jobByDeploy($assistId, $deployId);
        }
        if ($job !== null && (int)$job->getId() > 0) {
            $this->setJobStatus($job, FpcWarmJob::STATUS_PUSHING, []);
        }
        while (true) {
            if ($shouldStop !== null && $shouldStop()) {
                return ['ok' => false, 'reason' => 'interrupted', 'pushed' => $pushed, 'chunks' => $chunks];
            }
            /** @var FpcWarmOutbox $model */
            $model = ObjectManager::getInstance(FpcWarmOutbox::class);
            // 只消费本站本 deploy 的队列行（一站一实例，不跨站）。
            $q = $model->reset()
                ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
                ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING);
            if ($deployId !== '') {
                $q->where(FpcWarmOutbox::schema_fields_DEPLOY_ID, $deployId);
            }
            $rows = (array)$q->order(FpcWarmOutbox::schema_fields_ID, 'ASC')
                ->limit(self::PUSH_CHUNK_LEAVES)
                ->select()
                ->fetchArray();
            if ($rows !== [] && $deployId === '') {
                $deployId = (string)($rows[0][FpcWarmOutbox::schema_fields_DEPLOY_ID] ?? '');
                $rows = \array_values(\array_filter($rows, static fn(array $r): bool => (string)($r[FpcWarmOutbox::schema_fields_DEPLOY_ID] ?? '') === $deployId));
            }
            if ($rows === []) {
                if (\is_file($markerPath)) {
                    $deployId = \trim((string)@\file_get_contents($markerPath));
                    break; // 渲染完成且队列清空 → 收尾
                }
                if (!$waitForRenderer) {
                    // 手动「传输」按钮：没有待传页也没有渲染完成标记，直接返回，不能挂住请求。
                    return ['ok' => false, 'reason' => 'nothing_to_push', 'pushed' => $pushed, 'chunks' => $chunks];
                }
                if (++$idle % 6 === 1) {
                    \fwrite(\STDERR, '[fpc-warm] outbox empty, waiting for renderer...' . \PHP_EOL);
                }
                \sleep(10);
                continue;
            }
            $idle = 0;
            $deployId = (string)($rows[0][FpcWarmOutbox::schema_fields_DEPLOY_ID] ?? $deployId);
            $leaves = [];
            $rowIds = [];
            foreach ($rows as $r) {
                $rel = (string)($r[FpcWarmOutbox::schema_fields_PAYLOAD_RELPATH] ?? '');
                $abs = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . $rel;
                $html = \is_file($abs) ? (string)\file_get_contents($abs) : '';
                $rowIds[] = (int)($r[FpcWarmOutbox::schema_fields_ID] ?? 0);
                if ($html === '') {
                    continue;
                }
                $leaves[] = [
                    'path' => (string)($r[FpcWarmOutbox::schema_fields_PATH] ?? ''),
                    'html' => $html,
                    'lang' => (string)($r[FpcWarmOutbox::schema_fields_LANG] ?? ''),
                    'currency' => (string)($r[FpcWarmOutbox::schema_fields_CURRENCY] ?? ''),
                ];
            }
            if ($leaves !== []) {
                $chunk = $this->buildChunkBody($websiteCode, $origin, $codeCommit, $themeBuildId, $deployId, $chunks, $leaves);
                if (empty($chunk['ok'])) {
                    return ['ok' => false, 'reason' => (string)($chunk['error'] ?? 'chunk_build_failed'), 'pushed' => $pushed, 'chunks' => $chunks];
                }
                $sent = $this->sendSingle($token, $syncUrl, $host, $deployId, $chunks, (string)$chunk['body']);
                if (empty($sent['ok'])) {
                    // 传输类错误的重试预算：无降级通道时 20 次（等线上负载/隧道恢复）；
                    // 配置了 ssh_target 时 3 连败即降级——高负载生产机上 20×20s 的重试
                    // 大概率全部打满（2026-12-13 实测 worker 2-3 个时连空 body POST 都超时）。
                    $hasSshFallback = (string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET) !== '';
                    $retryBudget = $hasSshFallback ? 3 : 20;
                    if (!empty($sent['retryable']) && ++$pushRetries <= $retryBudget) {
                        \fwrite(\STDERR, '[fpc-warm] chunk retryable error: ' . (string)($sent['error'] ?? '') . ' - retry in 20s' . \PHP_EOL);
                        \sleep(20);
                        continue; // 队列行仍 pending，下一轮重取同一批
                    }

                    return $trySshFallback(['ok' => false, 'reason' => (string)($sent['error'] ?? 'chunk_push_failed'), 'pushed' => $pushed, 'chunks' => $chunks]);
                }
                $pushed += \count($leaves);
                $chunks++;
                if ($job !== null && (int)$job->getId() > 0) {
                    // 整行 save 与渲染进程可能互相覆盖计数：pushed 只作展示，outbox 才是权威。
                    $fresh = ObjectManager::getInstance(FpcWarmJob::class);
                    $fresh->reset()->where(FpcWarmJob::schema_fields_ID, (int)$job->getId())->find()->fetch();
                    if ((int)$fresh->getId() > 0) {
                        $fresh->setData(FpcWarmJob::schema_fields_PUSHED, (int)$fresh->getData(FpcWarmJob::schema_fields_PUSHED) + \count($leaves))
                            ->setData(FpcWarmJob::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                            ->save();
                    }
                }
                \fwrite(\STDERR, '[fpc-warm] pushed ' . $pushed . ' pages (' . $chunks . ' chunks)' . \PHP_EOL);
                if ($throttleSec > 0) {
                    // 线上是共享生产资源：每片之间留呼吸时间，避免把 WLS 打到 memory_pressure 503。
                    \sleep($throttleSec);
                }
            }
            // 传一批清一批
            foreach ($rowIds as $id) {
                if ($id > 0) {
                    $model->reset()->load($id)->delete();
                }
            }
        }

        $activation = $this->remoteActivate($token, $syncUrl, $host, $websiteCode, $origin, $deployId, $codeCommit, $themeBuildId, $pushed);
        if (empty($activation['ok'])) {
            if ($job !== null && (int)$job->getId() > 0) {
                $this->setJobStatus($job, FpcWarmJob::STATUS_FAILED, ['pushed' => $pushed]);
            }

            return $trySshFallback(['ok' => false, 'reason' => 'activate_failed:' . (string)($activation['reason'] ?? ''), 'pushed' => $pushed, 'chunks' => $chunks]);
        }
        if ($job !== null && (int)$job->getId() > 0) {
            $this->setJobStatus($job, FpcWarmJob::STATUS_ACTIVATED, ['pushed' => $pushed]);
        }

        // 收尾清理现场（下次重新实例化）：完成标记、本站 state/spool、未被引用的 payload。
        @\unlink($markerPath);
        $statePath = $this->statePath($websiteCode);
        $st = \json_decode((string)@\file_get_contents($statePath), true);
        if (\is_array($st) && !empty($st['spool'])) {
            @\unlink((string)$st['spool']);
        }
        @\unlink($statePath);
        $this->gcPayloads();

        return ['ok' => true, 'pushed' => $pushed, 'chunks' => $chunks, 'activation' => $activation];
    }

    /**
     * SSH 直传通道：整包 brotli 预压缩 + 并行 rsync + 服务端 CLI stage/activate。
     * mode=ssh 的主路径；失败返回真实原因，不回退 HTTP 分片。
     *
     * 语义与 HTTP 通道对齐：成功后删除已传 outbox 行、清理渲染完成标记/spool/state，
     * 同一 deploy 的 staging 世代在服务端复用累积（HTTP 已传分片不丢）。
     *
     * @return array{ok:bool,reason?:string,pushed?:int,activation?:array<string,mixed>,lane?:string}
     */
    private function pushViaSshLane(
        FpcWarmAssist $assist,
        string $websiteCode,
        string $origin,
        ?callable $shouldStop,
        ?FpcWarmJob $job,
        bool $waitForRenderer,
    ): array {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        $sshAppRoot = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_APP_ROOT));
        if ($sshTarget === '' || $sshAppRoot === '') {
            return ['ok' => false, 'reason' => 'ssh_lane_not_configured'];
        }
        $assistId = (int)$assist->getId();
        $markerPath = $this->renderCompletePath($websiteCode);
        /** @var FpcWarmOutbox $model */
        $model = ObjectManager::getInstance(FpcWarmOutbox::class);
        $lane = new FpcWarmSshLaneService($this->bp);

        $peekDeployId = function () use ($assistId, $websiteCode, $markerPath): string {
            return $this->resolveActiveDeployId($assistId, $websiteCode, $markerPath);
        };

        $pushed = 0;
        $imported = 0;
        $generation = '';
        $activated = false;
        $idle = 0;
        $deployId = '';

        // 边烤边传：有 pending 就 stage（无 marker 不 activate）；等 marker 后再带 activate 收口。
        // 禁止先空转等 marker——那会把已入队的上万页晾在 outbox 里（2026-12-28 根因链之一）。
        while (true) {
            if ($shouldStop !== null && $shouldStop()) {
                return ['ok' => false, 'reason' => 'interrupted', 'pushed' => $pushed, 'lane' => 'ssh'];
            }
            if ($deployId === '') {
                $deployId = $peekDeployId();
            }
            if ($deployId === '') {
                if (!$waitForRenderer) {
                    return ['ok' => false, 'reason' => 'render_incomplete', 'pushed' => $pushed, 'lane' => 'ssh'];
                }
                if (++$idle % 6 === 1) {
                    \fwrite(\STDERR, '[fpc-warm] ssh lane: waiting for renderer/outbox...' . \PHP_EOL);
                }
                // 渲染进程已死且仍无 deploy：结束等待，避免永久挂住。
                if ($idle >= 3 && !$this->isSiteBusy($websiteCode, 'warm')) {
                    return [
                        'ok' => $pushed > 0,
                        'reason' => $pushed > 0 ? 'partial_pushed' : 'render_incomplete',
                        'pushed' => $pushed,
                        'lane' => 'ssh',
                    ];
                }
                \sleep(10);
                continue;
            }
            if ($job === null && $assistId > 0) {
                $job = $this->jobByDeploy($assistId, $deployId);
            }

            $rows = $this->fetchPendingOutboxRows($model, $assistId, $deployId);
            $drainReady = $this->sshLaneDrainReady($markerPath, $job);
            if ($rows === []) {
                if ($drainReady) {
                    // 渲染完成且队列已空：若本轮已 stage 过，远端 staging 已有叶；
                    // 无行可带 activate 的 ship 无法再跑——交 HTTP remoteActivate 不在本通道。
                    // 已推过 → partial 交巡检/下轮；零推送 → nothing。
                    break;
                }
                if (!$waitForRenderer) {
                    return [
                        'ok' => $pushed > 0,
                        'reason' => $pushed > 0 ? 'partial_pushed' : 'nothing_to_push',
                        'pushed' => $pushed,
                        'lane' => 'ssh',
                        'activation' => ['ok' => false, 'generation' => $generation, 'imported' => $imported],
                    ];
                }
                if (++$idle % 6 === 1) {
                    \fwrite(\STDERR, '[fpc-warm] ssh lane: outbox empty, waiting for renderer...' . \PHP_EOL);
                }
                if ($idle >= 3 && !$this->isSiteBusy($websiteCode, 'warm')) {
                    break;
                }
                \sleep(10);
                continue;
            }
            $idle = 0;
            $rowIds = \array_values(\array_filter(\array_map(
                static fn(array $r): int => (int)($r[FpcWarmOutbox::schema_fields_ID] ?? 0),
                $rows
            )));
            $pendingLeft = $this->countPendingOutbox($model, $assistId, $deployId);
            // 渲染完成也必须先把本 deploy 剩余 pending 传完，禁止首批带 activate 后直接返回。
            // 已激活任务若仍有 pending，说明上次提前切换，剩余页传完后必须再激活一次。
            $activateNow = $drainReady && $pendingLeft <= \count($rows);
            \fwrite(\STDERR, '[fpc-warm] ssh lane: packaging ' . \count($rows)
                . ' pages... (activate=' . ($activateNow ? 'yes' : 'no') . ")\n");
            $shipIdentity = [
                'deploy_id' => $deployId,
                'origin' => $origin,
                'website_code' => $websiteCode,
                'code_commit' => (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
                'theme_build_id' => (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
                'theme_batches' => $this->deployThemeBatches($deployId),
            ];
            $result = $lane->shipAndActivate($sshTarget, $sshAppRoot, $rows, $shipIdentity, 4, $activateNow);
            // SSH 瞬时故障有界重试（2026-12-31 changanhanfu 事故：一次 sshd 拒连即
            // 整任务失败关闭，132 页失败且诊断全被丢弃）：
            //  - 只重试白名单瞬时签名（可短期自愈的网络层故障），永久错误立即失败关闭不重试；
            //  - 硬上限 MAX_RETRIES + 指数退避，worker 生命周期有界；
            //  - rows 只在成功后才从 outbox 移除，重试同一批是幂等的。
            $shipRetryCount = 0;
            while (empty($result['ok'])
                && FpcWarmSshRetryPolicy::shouldRetry((string)($result['error'] ?? ''), $shipRetryCount)) {
                $backoff = FpcWarmSshRetryPolicy::backoffSeconds($shipRetryCount + 1);
                \fwrite(\STDERR, '[fpc-warm] ssh lane: transient ship failure, retry ' . ($shipRetryCount + 1)
                    . '/' . FpcWarmSshRetryPolicy::MAX_RETRIES . ' in ' . $backoff . 's: '
                    . (string)($result['error'] ?? '') . \PHP_EOL);
                \sleep($backoff);
                ++$shipRetryCount;
                $result = $lane->shipAndActivate($sshTarget, $sshAppRoot, $rows, $shipIdentity, 4, $activateNow);
            }
            if (empty($result['ok'])) {
                if ($job !== null && (int)$job->getId() > 0) {
                    $this->setJobStatus($job, FpcWarmJob::STATUS_FAILED, []);
                }

                return ['ok' => false, 'reason' => (string)($result['error'] ?? 'ssh_lane_failed'), 'pushed' => $pushed, 'lane' => 'ssh'];
            }
            foreach ($rowIds as $id) {
                if ($id > 0) {
                    $model->reset()->load($id)->delete();
                }
            }
            $batchPushed = (int)($result['pushed'] ?? \count($rowIds));
            $pushed += $batchPushed;
            $imported += (int)($result['imported'] ?? 0);
            $generation = (string)($result['generation'] ?? $generation);
            $activated = !empty($result['activated']);
            if ($job !== null && (int)$job->getId() > 0) {
                $fresh = ObjectManager::getInstance(FpcWarmJob::class);
                $fresh->reset()->where(FpcWarmJob::schema_fields_ID, (int)$job->getId())->find()->fetch();
                if ((int)$fresh->getId() > 0) {
                    $fresh->setData(FpcWarmJob::schema_fields_PUSHED, (int)$fresh->getData(FpcWarmJob::schema_fields_PUSHED) + $batchPushed)
                        ->setData(FpcWarmJob::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                        ->save();
                }
                if ($activated) {
                    $this->setJobStatus($job, FpcWarmJob::STATUS_ACTIVATED, ['pushed' => $pushed]);
                }
            }
            if ($activated) {
                @\unlink($markerPath);
                $statePath = $this->statePath($websiteCode);
                $st = \json_decode((string)@\file_get_contents($statePath), true);
                if (\is_array($st) && !empty($st['spool'])) {
                    @\unlink((string)$st['spool']);
                }
                @\unlink($statePath);
                $this->gcPayloads();
                \fwrite(\STDERR, '[fpc-warm] ssh lane: activated generation ' . $generation
                    . ' pushed=' . $pushed . \PHP_EOL);

                return [
                    'ok' => true,
                    'reason' => 'activated',
                    'pushed' => $pushed,
                    'lane' => 'ssh',
                    'activation' => [
                        'ok' => true,
                        'generation' => $generation,
                        'imported' => $imported,
                    ],
                ];
            }
            // 渲染未完成时，手动传输推完当前 pending 即返回；渲染已完成则继续排空再激活。
            if (!$waitForRenderer && !$drainReady) {
                $this->gcPayloads();
                \fwrite(\STDERR, '[fpc-warm] ssh lane: staged_partial pushed=' . $pushed . \PHP_EOL);

                return [
                    'ok' => true,
                    'reason' => 'partial_pushed',
                    'pushed' => $pushed,
                    'lane' => 'ssh',
                    'activation' => [
                        'ok' => false,
                        'generation' => $generation,
                        'imported' => $imported,
                    ],
                ];
            }
            // wait 模式：继续消费后续入队页，直到 marker + 排空后 activate。
        }

        if ($deployId !== '' && $this->sshLaneDrainReady($markerPath, $job)
            && $this->countPendingOutbox($model, $assistId, $deployId) === 0
        ) {
            $pkgDir = \rtrim($this->bp, '\\/') . '/var/fpc-warm/ssh-pkg/' . $deployId;
            \fwrite(\STDERR, '[fpc-warm] ssh lane: outbox drained, activating last package...' . \PHP_EOL);
            $close = $lane->activateExistingPackage($sshTarget, $sshAppRoot, $pkgDir, [
                'deploy_id' => $deployId,
                'origin' => $origin,
                'website_code' => $websiteCode,
                'code_commit' => (string)$assist->getData(FpcWarmAssist::schema_fields_CODE_COMMIT),
                'theme_build_id' => (string)$assist->getData(FpcWarmAssist::schema_fields_THEME_BUILD_ID),
            ]);
            if (empty($close['ok'])) {
                if ($job !== null && (int)$job->getId() > 0) {
                    $this->setJobStatus($job, FpcWarmJob::STATUS_FAILED, []);
                }

                return ['ok' => false, 'reason' => (string)($close['error'] ?? 'ssh_activate_failed'), 'pushed' => $pushed, 'lane' => 'ssh'];
            }
            if ($job !== null && (int)$job->getId() > 0) {
                $this->setJobStatus($job, FpcWarmJob::STATUS_ACTIVATED, ['pushed' => $pushed > 0 ? $pushed : (int)$job->getData(FpcWarmJob::schema_fields_PUSHED)]);
            }
            @\unlink($markerPath);
            $statePath = $this->statePath($websiteCode);
            @\unlink($statePath);
            $this->gcPayloads();
            $generation = (string)($close['generation'] ?? $generation);
            \fwrite(\STDERR, '[fpc-warm] ssh lane: activated generation ' . $generation
                . ' pushed=' . $pushed . \PHP_EOL);

            return [
                'ok' => true,
                'reason' => 'activated',
                'pushed' => $pushed,
                'lane' => 'ssh',
                'activation' => [
                    'ok' => true,
                    'generation' => $generation,
                    'imported' => (int)($close['imported'] ?? $imported),
                ],
            ];
        }

        $this->gcPayloads();
        if ($pushed <= 0) {
            return ['ok' => false, 'reason' => 'nothing_to_push', 'pushed' => 0, 'lane' => 'ssh'];
        }
        \fwrite(\STDERR, '[fpc-warm] ssh lane: staged_partial pushed=' . $pushed . \PHP_EOL);

        return [
            'ok' => true,
            'reason' => 'partial_pushed',
            'pushed' => $pushed,
            'lane' => 'ssh',
            'activation' => [
                'ok' => false,
                'generation' => $generation,
                'imported' => $imported,
            ],
        ];
    }

    /**
     * 拉取本 deploy 当前可传的一批 pending。边烤边传：有页就 stage，
     * 禁止把当前全部 pending 攒成一大包再传。单次 limit 低于 Unbounded SELECT 阈值。
     *
     * @return list<array<string,mixed>>
     */
    private function fetchPendingOutboxRows(FpcWarmOutbox $model, int $assistId, string $deployId, int $limit = self::SSH_SHIP_BATCH): array
    {
        $limit = \max(1, \min($limit, 2000));
        $rows = (array)$model->reset()
            ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
            ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
            ->where(FpcWarmOutbox::schema_fields_DEPLOY_ID, $deployId)
            ->order(FpcWarmOutbox::schema_fields_ID, 'ASC')
            ->limit($limit)
            ->select()
            ->fetchArray();

        return \array_values($rows);
    }

    /**
     * 本 deploy 可否收口激活：渲染完成标记在，或任务已激活但仍有剩余 pending。
     */
    private function sshLaneDrainReady(string $markerPath, ?FpcWarmJob $job): bool
    {
        if (\is_file($markerPath)) {
            return true;
        }
        if ($job === null || (int)$job->getId() <= 0) {
            return false;
        }

        return (string)$job->getData(FpcWarmJob::schema_fields_STATUS) === FpcWarmJob::STATUS_ACTIVATED;
    }

    /**
     * 本 deploy 仍待传页数。激活前必须确认排空，禁止用无界 fetchArray。
     */
    private function countPendingOutbox(FpcWarmOutbox $model, int $assistId, string $deployId): int
    {
        if ($assistId <= 0 || $deployId === '') {
            return 0;
        }

        return (int)$model->reset()
            ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
            ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
            ->where(FpcWarmOutbox::schema_fields_DEPLOY_ID, $deployId)
            ->count();
    }

    /**
     * 清理「非当前 deploy」的 pending outbox（历史未完成推送残留）。
     *
     * 保留：render-complete / warm-state / 最新 rendering|pushing job 指向的 deploy。
     * 可选删对应本地 ssh-pkg 目录；payload 走 gcPayloads。
     *
     * @return array{ok:bool,reason?:string,keep_deploy?:string,removed_deploys?:array<string,int>,removed_rows?:int,removed_pkg_dirs?:list<string>}
     */
    public function purgeStaleOutbox(int $assistId, string $websiteCode, bool $removePkgDirs = true): array
    {
        if ($assistId <= 0 || \trim($websiteCode) === '') {
            return ['ok' => false, 'reason' => 'assist_or_site_missing'];
        }
        $markerPath = $this->renderCompletePath($websiteCode);
        $keep = $this->resolveActiveDeployId($assistId, $websiteCode, $markerPath);
        if ($keep === '') {
            return ['ok' => false, 'reason' => 'no_active_deploy'];
        }

        /** @var FpcWarmOutbox $model */
        $model = ObjectManager::getInstance(FpcWarmOutbox::class);
        $staleCounts = [];
        foreach ($model->reset()
            ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
            ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
            ->select()
            ->fetchIterator() as $r
        ) {
            $deploy = (string)($r[FpcWarmOutbox::schema_fields_DEPLOY_ID] ?? '');
            if ($deploy === '' || $deploy === $keep) {
                continue;
            }
            $staleCounts[$deploy] = ($staleCounts[$deploy] ?? 0) + 1;
        }

        $removedRows = 0;
        foreach ($staleCounts as $deploy => $count) {
            $model->reset()
                ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
                ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
                ->where(FpcWarmOutbox::schema_fields_DEPLOY_ID, $deploy)
                ->delete();
            $removedRows += (int)$count;
        }

        $removedPkgDirs = [];
        if ($removePkgDirs && $staleCounts !== []) {
            $pkgRoot = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
                . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'ssh-pkg';
            foreach (\array_keys($staleCounts) as $deploy) {
                $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', $deploy) ?: '';
                if ($safe === '' || $safe !== $deploy) {
                    continue;
                }
                $dir = $pkgRoot . \DIRECTORY_SEPARATOR . $safe;
                if (\is_dir($dir)) {
                    $this->removeDirRecursive($dir);
                    $removedPkgDirs[] = $safe;
                }
            }
        }

        $this->gcPayloads();

        return [
            'ok' => true,
            'keep_deploy' => $keep,
            'removed_deploys' => $staleCounts,
            'removed_rows' => $removedRows,
            'removed_pkg_dirs' => $removedPkgDirs,
        ];
    }

    /** @internal 仅供 stale ssh-pkg 目录清理 */
    private function removeDirRecursive(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = @\scandir($dir);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $item;
            if (\is_dir($path)) {
                $this->removeDirRecursive($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }

    /** 清理不再被 outbox 引用的 payload 文件（payload 目录多站共享，不能整目录删）。 */
    private function gcPayloads(): void
    {
        $root = \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'payloads';
        if (!\is_dir($root)) {
            return;
        }
        $referenced = [];
        /** @var FpcWarmOutbox $model */
        $model = ObjectManager::getInstance(FpcWarmOutbox::class);
        // outbox 可能过万行：用 fetchIterator 流式读，避免 Unbounded SELECT 保护抛出。
        foreach ($model->reset()->select()->fetchIterator() as $r) {
            $rel = (string)($r[FpcWarmOutbox::schema_fields_PAYLOAD_RELPATH] ?? '');
            if ($rel !== '') {
                $referenced[\basename($rel)] = true;
            }
        }
        foreach ((array)@\scandir($root) as $sub) {
            if ($sub === '.' || $sub === '..' || !\is_dir($root . \DIRECTORY_SEPARATOR . $sub)) {
                continue;
            }
            foreach ((array)@\scandir($root . \DIRECTORY_SEPARATOR . $sub) as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }
                if (!isset($referenced[$file])) {
                    @\unlink($root . \DIRECTORY_SEPARATOR . $sub . \DIRECTORY_SEPARATOR . $file);
                }
            }
        }
    }

    /**
     * 渲染一批并用「连接类错误等库恢复后重试」策略收口。
     *
     * @param list<string> $pending
     * @return bool false=被 shouldStop 中断
     */
    private function renderBatchWithRetry(
        array $pending,
        FpcWarmProcessPool $pool,
        array &$state,
        ?callable $onProgress,
        string $deployId,
        string $origin,
        string $websiteCode,
        $spool,
        ?callable $shouldStop,
        array &$spoolDone
    ): bool {
        $round = 0;
        while ($pending !== []) {
            if ($shouldStop !== null && $shouldStop()) {
                return false;
            }
            if (++$round > self::MAX_CONN_RETRIES) {
                foreach ($pending as $p) {
                    $this->recordFailure($state, (string)$p, 'connection_retries_exhausted', -1);
                }

                return true;
            }
            $retry = [];
            $pool->renderAll($pending, function (string $path, bool $ok, string $body, int $exit, float $ms) use (&$state, &$retry, &$spoolDone, $onProgress, $deployId, $origin, $spool): void {
                if ($ok) {
                    // 出包前准入（与线上 publish 同口径）：不完整文档、路径 locale 与正文语言
                    // 不符（典型：/en_US 渲染成默认语言首页）、错域叶面都不打包。
                    $admit = $this->admitLeaf($body, $origin . '/' . \ltrim($path, '/'));
                    if ($admit !== '') {
                        $this->recordFailure($state, $path, 'admission_refused:' . $admit, 0);
                    } else {
                        // html 用 base64 保证任意字节可无损往返（页面可能含非 UTF-8 片段）。
                        $line = \json_encode([
                            'path' => $path,
                            'html_b64' => \base64_encode($body),
                            'lang' => $this->langFromPath($path),
                            'currency' => $this->currencyFromPath($path),
                        ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
                        if ($line === false || \fwrite($spool, $line . "\n") === false) {
                            $this->recordFailure($state, $path, 'spool_write_failed', 0);
                        } else {
                            $state['rendered'] = (int)$state['rendered'] + 1;
                            $spoolDone[$path] = true;
                            $this->markFailureRetried((int)($state['identity']['assist_id'] ?? 0), $path);
                            // 入回传队列（只记路径映射，HTML 落内容寻址 payload 文件）
                            $this->enqueueOutbox(
                                (int)($state['identity']['assist_id'] ?? 0),
                                $deployId,
                                $path,
                                $origin . '/' . \ltrim($path, '/'),
                                $body,
                                $this->langFromPath($path),
                                $this->currencyFromPath($path)
                            );
                        }
                    }
                } elseif ($this->isConnectionError($body)) {
                    // 连接类错误（隧道断/库重启）：等库恢复后重试，不记死。
                    $retry[$path] = true;
                } else {
                    $this->recordFailure($state, $path, (string)$body, $exit);
                }
                if ($onProgress !== null) {
                    $onProgress(['deploy_id' => $deployId, 'rendered' => (int)$state['rendered'], 'path' => $path, 'ok' => $ok, 'ms' => $ms]);
                }
            }, $shouldStop);
            $pending = \array_keys($retry);
            if ($pending !== []) {
                \fflush($spool);
                if (!$this->waitForDb($websiteCode, $shouldStop)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** spool 里已成功的路径集合。 @return array<string,true> */
    private function spoolPathSet(string $spoolPath): array
    {
        $done = [];
        $fh = @\fopen($spoolPath, 'rb');
        if ($fh === false) {
            return $done;
        }
        while (($line = \fgets($fh)) !== false) {
            $d = \json_decode($line, true);
            if (\is_array($d) && isset($d['path'])) {
                $done[(string)$d['path']] = true;
            }
        }
        \fclose($fh);

        return $done;
    }

    /**
     * sitemap 里还没烤成功的路径（以 spool 实际内容为准）。
     * 准入拒绝（path_locale_mismatch 等）是永久失败，不再进收尾补齐。
     *
     * @param list<string> $locs
     * @param list<array<string,mixed>> $failures
     * @return list<string>
     */
    private function missingLocs(array $locs, string $spoolPath, array $failures = []): array
    {
        $done = [];
        $fh = @\fopen($spoolPath, 'rb');
        if ($fh !== false) {
            while (($line = \fgets($fh)) !== false) {
                $d = \json_decode($line, true);
                if (\is_array($d) && isset($d['path'])) {
                    $done[(string)$d['path']] = true;
                }
            }
            \fclose($fh);
        }
        // 每个路径最后一次失败原因
        $lastReason = [];
        foreach ($failures as $f) {
            $p = (string)($f['path'] ?? '');
            if ($p !== '' && $p[0] === '/') {
                $lastReason[$p] = (string)($f['reason'] ?? '');
            }
        }
        $missing = [];
        foreach ($locs as $p) {
            $p = (string)$p;
            if (isset($done[$p])) {
                continue;
            }
            if (\str_starts_with((string)($lastReason[$p] ?? ''), 'admission_refused')) {
                continue;
            }
            $missing[] = $p;
        }

        return $missing;
    }

    /**
     * 流式读回 spool 的叶面（html 从 base64 还原），供打包器逐条消费而不整批入内存。
     *
     * @return \Generator<int, array{path:string,html:string,lang:string,currency:string}>
     */
    private function spoolLeaves(string $spoolPath): \Generator
    {
        $fh = @\fopen($spoolPath, 'rb');
        if ($fh === false) {
            return;
        }
        $seen = [];
        try {
            while (($line = \fgets($fh)) !== false) {
                $d = \json_decode($line, true);
                if (!\is_array($d)) {
                    continue;
                }
                $path = (string)($d['path'] ?? '');
                // 断点续跑重烤的页可能在 spool 里出现多次：打包只留第一条。
                if ($path === '' || isset($seen[$path])) {
                    continue;
                }
                $html = \base64_decode((string)($d['html_b64'] ?? ''), true);
                if ($html === false) {
                    continue;
                }
                $seen[$path] = true;
                yield [
                    'path' => $path,
                    'html' => $html,
                    'lang' => (string)($d['lang'] ?? ''),
                    'currency' => (string)($d['currency'] ?? ''),
                ];
            }
        } finally {
            \fclose($fh);
        }
    }

    private const MAX_HTTP_PACKAGE_BYTES = 67108864; // 64MB：HTTP push 通道上限，超限走同机 stage/rsync 逃生门

    /** 包目录总字节数（只统计普通文件，用于 HTTP push 通道容量判定）。 */
    private function dirBytes(string $dir): int
    {
        if (!\is_dir($dir)) {
            return 0;
        }
        $total = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                    $total += (int)$file->getSize();
                }
            }
        } catch (\Throwable) {
            return $total;
        }

        return $total;
    }

    /**
     * 把包打成 tar.gz 推到线上 push 端点（解包+staging 导入在线上完成）。
     *
     * @return array{ok:bool,error?:string,generation?:string,imported?:int}
     */
    private function pushPackage(FpcWarmAssist $assist, string $packageDir, string $deployId): array
    {
        $syncUrl = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL));
        $sealed = (string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET);
        if ($syncUrl === '' || $sealed === '') {
            return ['ok' => false, 'error' => 'sync_url_or_token_missing'];
        }
        // 大包不走 HTTP：整包读入内存会 OOM，且端点侧也吃不下超大请求体。
        // 返回失败让上层走同机 stage / rsync 逃生门。
        $packageBytes = $this->dirBytes($packageDir);
        if ($packageBytes > self::MAX_HTTP_PACKAGE_BYTES) {
            return ['ok' => false, 'error' => 'package_too_large_for_http:' . $packageBytes];
        }
        $token = $this->unsealToken($sealed);
        if ($token === '') {
            return ['ok' => false, 'error' => 'token_unseal_failed'];
        }

        $tarPath = $packageDir . '.tar.gz';
        try {
            if (\is_file($tarPath)) {
                @\unlink($tarPath);
            }
            $tar = new \PharData($tarPath);
            $tar->buildFromDirectory($packageDir);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'tar_build_failed:' . $e->getMessage()];
        }
        if (!\is_file($tarPath)) {
            return ['ok' => false, 'error' => 'tar_missing'];
        }
        $bytes = (string)\file_get_contents($tarPath);
        @\unlink($tarPath);

        $url = \rtrim($syncUrl, '/') . '?action=push&deploy_id=' . \rawurlencode($deployId);
        // 回环 sync_url 需要 Host 头（公网 Host 会被 WAF 拦）；用目标站真实 host。
        $targetHost = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        $pushHeaders = ['Authorization: Bearer ' . $token, 'Content-Type: application/gzip', 'Accept: application/json', 'User-Agent: WelineFpcWarm/1.0'];
        if ($targetHost !== '' && \str_contains($syncUrl, '127.0.0.1')) {
            $pushHeaders[] = 'Host: ' . $targetHost;
        }
        $ch = \curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'error' => 'curl_init_failed'];
        }
        \curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $bytes,
            \CURLOPT_HTTPHEADER => $pushHeaders,
            \CURLOPT_TIMEOUT => 300,
            \CURLOPT_CONNECTTIMEOUT => 10,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = (string)\curl_exec($ch);
        $status = (int)\curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
        $err = (string)\curl_error($ch);
        \curl_close($ch);

        if ($resp === '' && $err !== '') {
            return ['ok' => false, 'error' => 'curl_error:' . $err];
        }
        $json = \json_decode($resp, true);
        if ($status >= 200 && $status < 300 && \is_array($json) && !empty($json['ok'])) {
            return [
                'ok' => true,
                'generation' => (string)($json['generation'] ?? ''),
                'imported' => (int)($json['imported'] ?? 0),
            ];
        }

        return [
            'ok' => false,
            'error' => 'push_http_' . $status . ':' . \substr(\is_array($json) ? (string)($json['error'] ?? '') : $resp, 0, 200),
        ];
    }

    /** 解封本地保存的 token（与 AssistService 的 sealToken 对称：HKDF 密钥流异或）。 */
    private function unsealToken(string $sealed): string
    {
        return FpcWarmTokenCipher::unseal($this->bp, $sealed);
    }

    /**
     * 叶面准入：返回空串表示通过，否则返回拒绝原因。
     * 与 FpcHtmlDiskStore::publish() 的完整性/路径语言门同口径，提前在发送端拦。
     */
    private function admitLeaf(string $html, string $fullUri): string
    {
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitDocument($html)) {
            return 'incomplete_document';
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitPathLocale($html, $fullUri)) {
            return 'path_locale_mismatch';
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($html, $fullUri)) {
            return 'host_mismatch';
        }

        return '';
    }

    /** sitemap 全量 locs（相对路径），保留语言/币种段；默认语言优先。 @return list<string> */
    private function sitemapLocs(string $websiteCode, FpcWarmAssist $assist, string $category = ''): array
    {
        // 自协助（协助目标就是本机站点）：loc 清单 / 路由 TTL / 分类直接读本站，不再绕回环 HTTP。
        // 回环被 WLS 准入 shed 成 503 时只回退裸清单会把 TTL 全丢 → expired/expiring_soon 恒 0，
        // 「TTL 到期自动协助」就永远不触发。
        if (FpcWarmLocalOriginSource::modelAllowsLocalRead($assist)) {
            $local = (new FpcWarmLocalOriginSource($this->bp))
                ->locs($websiteCode, $this->wantTtl, $this->wantCategories);
            if (!empty($local['ok'])) {
                $this->lastTtls = (array)$local['ttls'];
                $this->lastCategoriesByPath = [];
                foreach ((array)$local['categories'] as $url => $cat) {
                    $p = (string)(\parse_url((string)$url, \PHP_URL_PATH) ?: '');
                    if ($p !== '') {
                        $this->lastCategoriesByPath[$p] = \strtolower((string)$cat);
                    }
                }
                $locs = (array)$local['locs'];
                if ($category !== '') {
                    $locs = $this->filterLocsByCategories($locs, [\strtolower($category)]);
                }

                return $this->pathsOfLocs($locs, (string)($local['default_lang'] ?? ''));
            }
        }
        // 本机协助线上：loc 清单以线上为准（stale 的本地克隆不能决定烤哪些页）。
        $remote = $this->remoteLocs($assist, $category);
        if ($remote !== null) {
            $locs = $remote['locs'];
            $defaultLang = $remote['default_lang'];
        } else {
            $locs = $this->localSitemapLocs($websiteCode);
            $defaultLang = '';
        }

        return $this->pathsOfLocs($locs, $defaultLang);
    }

    /**
     * loc 清单归一成 path（带 query）并按默认语言优先排序。
     *
     * @param list<string> $locs
     * @return list<string>
     */
    private function pathsOfLocs(array $locs, string $defaultLang): array
    {
        $paths = [];
        foreach ($locs as $loc) {
            $parts = \parse_url((string)$loc);
            if (!\is_array($parts)) {
                continue;
            }
            $p = (string)($parts['path'] ?? '/');
            if ($p === '') {
                $p = '/';
            }
            if (!empty($parts['query'])) {
                $p .= '?' . $parts['query'];
            }
            $paths[$p] = true;
        }

        return $this->orderDefaultLanguageFirst(\array_keys($paths), $defaultLang);
    }

    /** @var array<string,list<string>> website_code => 已启用 locale（小写、下划线规范） */
    private array $enabledLocalesCache = [];

    /**
     * 站点已启用的语言池（目标库 weline_websites_website_language）。
     *
     * 协助预热跑在独立 env profile 上，不能拿本机框架库冒充目标站；直接按 profile 里的
     * 只读库连接查。查不到/驱动缺失返回空数组，调用方保持 sitemap 原样（不误删）。
     *
     * @return list<string>
     */
    private function enabledLocaleCodes(string $websiteCode): array
    {
        if (isset($this->enabledLocalesCache[$websiteCode])) {
            return $this->enabledLocalesCache[$websiteCode];
        }
        $profile = $this->envProfile->read($websiteCode);
        $db = (array)($profile['db'] ?? []);
        if ($db === []) {
            return $this->enabledLocalesCache[$websiteCode] = [];
        }
        $type = \strtolower((string)($db['type'] ?? 'pgsql'));
        $prefix = (string)($db['prefix'] ?? '');
        $host = (string)($db['hostname'] ?? '127.0.0.1');
        $port = (string)($db['hostport'] ?? ($type === 'mysql' ? '3306' : '5432'));
        $name = (string)($db['database'] ?? '');
        if ($name === '') {
            return $this->enabledLocalesCache[$websiteCode] = [];
        }
        $dsn = match ($type) {
            'mysql' => 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8',
            'pgsql' => 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name,
            default => '',
        };
        if ($dsn === '') {
            return $this->enabledLocalesCache[$websiteCode] = [];
        }
        $codes = [];
        try {
            $pdo = new \PDO($dsn, (string)($db['username'] ?? ''), (string)($db['password'] ?? ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
            $sql = 'SELECT l.language_code FROM ' . $prefix . 'weline_websites_website_language l'
                . ' INNER JOIN ' . $prefix . 'weline_websites_website w ON w.website_id = l.website_id'
                . ' WHERE w.code = ?';
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$websiteCode]);
            foreach ((array)$stmt->fetchAll(\PDO::FETCH_COLUMN) as $code) {
                $code = \strtolower(\str_replace('-', '_', \trim((string)$code)));
                if ($code !== '') {
                    $codes[$code] = true;
                }
            }
        } catch (\Throwable) {
            return $this->enabledLocalesCache[$websiteCode] = [];
        }

        return $this->enabledLocalesCache[$websiteCode] = \array_keys($codes);
    }

    /**
     * 丢掉未启用语言的路径变体；无语言段路径（默认语言）永远保留。
     *
     * @param list<string> $locs
     * @param list<string> $enabled
     * @return list<string>
     */
    private function filterEnabledLocales(array $locs, array $enabled): array
    {
        if ($enabled === []) {
            return $locs;
        }
        $set = \array_fill_keys($enabled, true);

        return \array_values(\array_filter($locs, static function (string $path) use ($set): bool {
            if (\preg_match('#^/([A-Za-z]{2,3}_[A-Za-z]{2,4})(?:/|$)#', $path, $m) !== 1) {
                return true;
            }

            return isset($set[\strtolower($m[1])]);
        }));
    }

    /**
     * 默认语言优先：无语言段（或语言段=站点默认语言）的路径排前面，其余保持原顺序。
     * 先跑默认语言，再跑其他语言。
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function orderDefaultLanguageFirst(array $paths, string $defaultLang): array
    {
        $defaultLang = \strtolower(\str_replace('-', '_', \trim($defaultLang)));
        $default = [];
        $others = [];
        foreach ($paths as $p) {
            $isDefault = true;
            if (\preg_match('#^/([A-Za-z]{2,3}_[A-Za-z]{2,4})(?:/|$)#', $p, $m) === 1) {
                $isDefault = $defaultLang !== '' && \strtolower($m[1]) === $defaultLang;
            }
            if ($isDefault) {
                $default[] = $p;
            } else {
                $others[] = $p;
            }
        }

        return \array_merge($default, $others);
    }

    /**
     * 线上同步端点的 locs（action=locs）。失败返回 null，自烤场景回退本地库。
     *
     * @return array{locs:list<string>,default_lang:string}|null
     */
    private function remoteLocs(FpcWarmAssist $assist, string $category = ''): ?array
    {
        $params = [];
        if ($category !== '') {
            $params['category'] = $category;
        }
        if ($this->wantTtl) {
            $params['with_ttl'] = '1';
        }
        if ($this->wantCategories) {
            $params['with_categories'] = '1';
        }
        $json = $this->syncGet($assist, 'locs', $params);
        if ($json === null || !\is_array($json['locs'] ?? null)) {
            return null;
        }
        $this->lastTtls = (array)($json['ttls'] ?? []);
        $this->lastCategoriesByPath = [];
        foreach ((array)($json['categories'] ?? []) as $path => $category) {
            if ((string)$path !== '' && (string)$category !== '') {
                $this->lastCategoriesByPath[(string)$path] = \strtolower((string)$category);
            }
        }

        return [
            'locs' => \array_values(\array_map('strval', $json['locs'])),
            'default_lang' => (string)($json['default_lang'] ?? ''),
        ];
    }

    /** 线上已成功入包激活过的 URL 集合（--missing-only 用）。 @return list<string>|null */
    private function remoteWarmed(FpcWarmAssist $assist): ?array
    {
        // 自协助（协助目标就是本机站点）：warmed 清单直接读本站磁盘。
        // 回环 HTTP 会被繁忙时的 WLS 准入 shed 成 503，巡检就会一直停在
        // warmed_list_unavailable，TTL 到期与版本漂移都触发不了协助。
        if (FpcWarmLocalOriginSource::modelAllowsLocalRead($assist)) {
            $local = (new FpcWarmLocalOriginSource($this->bp))
                ->warmed((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE));

            return ['urls' => $local['urls'], 'times' => $local['times']];
        }
        $json = $this->syncGet($assist, 'warmed');
        if (!\is_array($json['urls'] ?? null)) {
            return null;
        }

        return [
            'urls' => \array_values(\array_map('strval', $json['urls'])),
            'times' => (array)($json['times'] ?? []),
        ];
    }

    /** @param mixed $raw @return list<string> */
    private function normalizeCategories(mixed $raw, string $single = ''): array
    {
        $out = [];
        foreach ((array)$raw as $c) {
            $c = \strtolower(\trim((string)$c));
            if ($c !== '') {
                $out[$c] = true;
            }
        }
        $single = \strtolower(\trim($single));
        if ($single !== '') {
            $out[$single] = true;
        }

        return \array_keys($out);
    }

    /**
     * 按分类过滤 locs：优先用线上 path → 分类映射；老端点没有映射时退化为路径首段。
     *
     * @param list<string> $locs
     * @param list<string> $categories
     * @return list<string>
     */
    private function filterLocsByCategories(array $locs, array $categories): array
    {
        if ($categories === []) {
            return $locs;
        }
        $allowed = \array_fill_keys(\array_map('strtolower', $categories), true);

        return \array_values(\array_filter(
            $locs,
            fn (string $p): bool => isset($allowed[$this->categoryForPath($p)])
        ));
    }

    /** 路径所属分类：线上映射优先，否则取首个非语言段（/blog/x → blog）。 */
    private function categoryForPath(string $path): string
    {
        $mapped = $this->lastCategoriesByPath[$path] ?? '';
        if ($mapped !== '') {
            return \strtolower($mapped);
        }
        $p = (string)(\parse_url($path, \PHP_URL_PATH) ?: $path);
        foreach (\explode('/', \trim($p, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            if (\preg_match('/^[a-z]{2,3}(?:_[a-z]{2,4})+$/i', $seg) === 1) {
                continue; // 语言/地区段（en_US、zh_hans_cn）不是分类
            }

            return \strtolower($seg);
        }

        return 'root';
    }

    /** @param list<string> $locs @return array<string,int> */
    private function countByCategory(array $locs): array
    {
        $out = [];
        foreach ($locs as $p) {
            $key = $this->categoryForPath((string)$p);
            $out[$key] = ($out[$key] ?? 0) + 1;
        }
        \arsort($out);

        return $out;
    }

    /**
     * 按范围过滤 locs（missing=未预热；expired=已预热且 TTL 到期；missing_expired=未预热∪已过期∪TTL 即将到期）。
     *
     * @param list<string> $locs
     * @return list<string>|null null=线上 warmed 清单取不到
     */
    private function scopeLocs(FpcWarmAssist $assist, array $locs, string $scope): ?array
    {
        // 线上端点会偶发 503：多轮重试再判不可用。但 404/403（路由缺失/被拒）等确定性失败
        // 重试不会变好，立即失败（否则每轮巡检白等 6×15s=90s，拖垮 cron）。
        $warmed = null;
        for ($attempt = 0; $attempt < 6 && $warmed === null; $attempt++) {
            if ($attempt > 0) {
                \sleep(15);
            }
            $warmed = $this->remoteWarmed($assist);
            if ($warmed === null && $this->lastSyncDeterministicFailure) {
                return null;
            }
        }
        if ($warmed === null) {
            return null;
        }
        $donePaths = [];
        foreach ((array)($warmed['urls'] ?? []) as $u) {
            $p = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '');
            if ($p !== '') {
                $donePaths[$p] = true;
            }
        }
        $warmedAtByPath = [];
        foreach ((array)($warmed['times'] ?? []) as $u => $at) {
            $p = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '');
            $ts = \strtotime((string)$at) ?: 0;
            if ($p !== '' && $ts > 0) {
                $warmedAtByPath[$p] = $ts;
            }
        }
        $ttls = $this->lastTtls;
        $now = \time();

        return \array_values(\array_filter($locs, static function (string $p) use ($donePaths, $warmedAtByPath, $ttls, $now, $scope): bool {
            $isWarmed = isset($donePaths[$p]);
            if ($scope === 'missing') {
                return !$isWarmed;
            }
            $ttl = (int)($ttls[$p] ?? 0);
            $at = (int)($warmedAtByPath[$p] ?? 0);
            $expired = $isWarmed && $ttl > 0 && $at > 0 && ($now - $at) >= $ttl;
            if ($scope === 'expired') {
                return $expired;
            }
            $expiringSoon = FpcWarmTtlInventory::isExpiringSoon($isWarmed, $ttl, $at, $now);

            return !$isWarmed || $expired || $expiringSoon;
        }));
    }

    /**
     * 失败重试范围：台账里 pending 且可重试的路径（可按分类过滤）。
     *
     * @param list<string> $locs
     * @param list<string> $categories
     * @return list<string>
     */
    private function failedScopeLocs(int $assistId, array $locs, array $categories): array
    {
        if ($assistId <= 0) {
            return [];
        }
        try {
            /** @var FpcWarmFailure $model */
            $model = ObjectManager::getInstance(FpcWarmFailure::class);
            $rows = $model->reset()
                ->where(FpcWarmFailure::schema_fields_ASSIST_ID, $assistId)
                ->where(FpcWarmFailure::schema_fields_STATUS, FpcWarmFailure::STATUS_PENDING)
                ->where(FpcWarmFailure::schema_fields_RETRYABLE, 1)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        $allowed = $categories === [] ? null : \array_fill_keys(\array_map('strtolower', $categories), true);
        $paths = [];
        foreach ((array)$rows as $r) {
            $p = (string)($r[FpcWarmFailure::schema_fields_PATH] ?? '');
            if ($p === '') {
                continue;
            }
            $cat = \strtolower((string)($r[FpcWarmFailure::schema_fields_CATEGORY] ?? ''));
            if ($allowed !== null && !isset($allowed[$cat])) {
                continue;
            }
            $paths[$p] = true;
        }
        if ($paths === []) {
            return [];
        }
        if ($locs === []) {
            return \array_keys($paths);
        }

        return \array_values(\array_filter($locs, static fn (string $p): bool => isset($paths[$p])));
    }

    /**
     * 失败台账写入（同一 assist+path 只保留一行，重试成功由 markFailureRetried 置 retried）。
     *
     * @param array<string,mixed> $state
     */
    private function recordFailure(array &$state, string $path, string $reason, int $exit): void
    {
        $state['failures'][] = ['path' => $path, 'reason' => $reason, 'exit' => $exit];
        $assistId = (int)($state['identity']['assist_id'] ?? 0);
        if ($assistId <= 0 || $path === '') {
            return;
        }
        try {
            $this->loadFailureIndex($assistId);
            $failureId = (int)($this->failureIndex[$assistId][$path]['id'] ?? 0);
            /** @var FpcWarmFailure $model */
            $model = ObjectManager::getInstance(FpcWarmFailure::class);
            $now = \date('Y-m-d H:i:s');
            if ($failureId > 0) {
                $model->reset()->load($failureId);
            } else {
                $model->clearData()->setData(FpcWarmFailure::schema_fields_CREATED_AT, $now);
            }
            $model->setData(FpcWarmFailure::schema_fields_ASSIST_ID, $assistId)
                ->setData(FpcWarmFailure::schema_fields_JOB_ID, (int)($state['job_id'] ?? 0))
                ->setData(FpcWarmFailure::schema_fields_DEPLOY_ID, (string)($state['deploy_id'] ?? ''))
                ->setData(FpcWarmFailure::schema_fields_PATH, $path)
                ->setData(FpcWarmFailure::schema_fields_CATEGORY, $this->categoryForPath($path))
                ->setData(FpcWarmFailure::schema_fields_REASON, \mb_substr($reason, 0, 240))
                ->setData(FpcWarmFailure::schema_fields_EXIT_CODE, $exit)
                ->setData(FpcWarmFailure::schema_fields_RETRYABLE, \str_starts_with($reason, 'admission_refused') ? 0 : 1)
                ->setData(FpcWarmFailure::schema_fields_STATUS, FpcWarmFailure::STATUS_PENDING)
                ->setData(FpcWarmFailure::schema_fields_UPDATED_AT, $now)
                ->save();
            $this->failureIndex[$assistId][$path] = [
                'id' => $failureId > 0 ? $failureId : (int)$model->getId(),
                'status' => FpcWarmFailure::STATUS_PENDING,
            ];
        } catch (\Throwable) {
            // 台账只是管控数据，绝不能影响渲染主链路。
        }
    }

    /** 同一路径重试成功后把台账行置 retried。 */
    private function markFailureRetried(int $assistId, string $path): void
    {
        if ($assistId <= 0 || $path === '') {
            return;
        }
        try {
            $this->loadFailureIndex($assistId);
            $entry = $this->failureIndex[$assistId][$path] ?? null;
            if ($entry === null || (string)($entry['status'] ?? '') !== FpcWarmFailure::STATUS_PENDING) {
                return;
            }
            /** @var FpcWarmFailure $model */
            $model = ObjectManager::getInstance(FpcWarmFailure::class);
            $model->reset()->load((int)$entry['id'])
                ->setData(FpcWarmFailure::schema_fields_STATUS, FpcWarmFailure::STATUS_RETRIED)
                ->setData(FpcWarmFailure::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();
            $this->failureIndex[$assistId][$path]['status'] = FpcWarmFailure::STATUS_RETRIED;
        } catch (\Throwable) {
        }
    }

    /** 一次性把该 assist 的失败台账读进内存（path → failure_id）。 */
    private function loadFailureIndex(int $assistId): void
    {
        if (isset($this->failureIndex[$assistId])) {
            return;
        }
        $this->failureIndex[$assistId] = [];
        try {
            /** @var FpcWarmFailure $model */
            $model = ObjectManager::getInstance(FpcWarmFailure::class);
            $rows = $model->reset()
                ->where(FpcWarmFailure::schema_fields_ASSIST_ID, $assistId)
                ->select()
                ->fetchArray();
            foreach ((array)$rows as $r) {
                $p = (string)($r[FpcWarmFailure::schema_fields_PATH] ?? '');
                $id = (int)($r[FpcWarmFailure::schema_fields_ID] ?? 0);
                if ($p !== '' && $id > 0) {
                    $this->failureIndex[$assistId][$p] = [
                        'id' => $id,
                        'status' => (string)($r[FpcWarmFailure::schema_fields_STATUS] ?? FpcWarmFailure::STATUS_PENDING),
                    ];
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 盘点：线上总页数 / 已预热 / 未预热 / 已过期 / 即将过期 / 重新排队展示 / 失败（按分类分组）。
     * 失败时只返回 {ok:false, reason}，不得用全 0 冒充成功空态。
     * 即将过期页进入巡检 warm_pending 与 missing_expired 范围（TTL 要到即立刻重烤）。
     *
     * @param list<string> $categories 只统计这些分类（空=全部）
     * @return array<string,mixed>
     */
    public function inventory(FpcWarmAssist $assist, array $categories = []): array
    {
        $this->wantTtl = true;
        $this->wantCategories = true;
        $locs = $this->sitemapLocs(
            (string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_WEBSITE),
            $assist,
            ''
        );
        $locs = $this->filterLocsByCategories($locs, $categories);
        $warmed = $this->remoteWarmed($assist);
        if ($warmed === null) {
            return ['ok' => false, 'reason' => 'warmed_list_unavailable'];
        }
        $donePaths = [];
        foreach ((array)($warmed['urls'] ?? []) as $u) {
            $p = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '');
            if ($p !== '') {
                $donePaths[$p] = true;
            }
        }
        $warmedAtByPath = [];
        foreach ((array)($warmed['times'] ?? []) as $u => $at) {
            $p = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '');
            $ts = \strtotime((string)$at) ?: 0;
            if ($p !== '' && $ts > 0) {
                $warmedAtByPath[$p] = $ts;
            }
        }
        $ttls = $this->lastTtls;
        $now = \time();

        $failedByCategory = [];
        $permanentByCategory = [];
        $assistId = (int)$assist->getId();
        if ($assistId > 0) {
            try {
                /** @var FpcWarmFailure $model */
                $model = ObjectManager::getInstance(FpcWarmFailure::class);
                $rows = $model->reset()
                    ->where(FpcWarmFailure::schema_fields_ASSIST_ID, $assistId)
                    ->where(FpcWarmFailure::schema_fields_STATUS, FpcWarmFailure::STATUS_PENDING)
                    ->select()
                    ->fetchArray();
                foreach ((array)$rows as $r) {
                    $cat = \strtolower((string)($r[FpcWarmFailure::schema_fields_CATEGORY] ?? ''));
                    if ($cat === '') {
                        $cat = $this->categoryForPath((string)($r[FpcWarmFailure::schema_fields_PATH] ?? ''));
                    }
                    if ((int)($r[FpcWarmFailure::schema_fields_RETRYABLE] ?? 1) === 1) {
                        $failedByCategory[$cat] = ($failedByCategory[$cat] ?? 0) + 1;
                    } else {
                        $permanentByCategory[$cat] = ($permanentByCategory[$cat] ?? 0) + 1;
                    }
                }
            } catch (\Throwable) {
            }
        }

        $rowsByCategory = [];
        $totals = ['total' => 0, 'warmed' => 0, 'missing' => 0, 'expired' => 0, 'expiring_soon' => 0];
        $soonPages = [];
        foreach ($locs as $p) {
            $p = (string)$p;
            $cat = $this->categoryForPath($p);
            if (!isset($rowsByCategory[$cat])) {
                $rowsByCategory[$cat] = [
                    'key' => $cat,
                    'total' => 0,
                    'warmed' => 0,
                    'missing' => 0,
                    'expired' => 0,
                    'expiring_soon' => 0,
                    'failed' => (int)($failedByCategory[$cat] ?? 0),
                    'permanent' => (int)($permanentByCategory[$cat] ?? 0),
                ];
            }
            $row = &$rowsByCategory[$cat];
            $row['total']++;
            $totals['total']++;
            $isWarmed = isset($donePaths[$p]);
            if ($isWarmed) {
                $row['warmed']++;
                $totals['warmed']++;
                $ttl = (int)($ttls[$p] ?? 0);
                $at = (int)($warmedAtByPath[$p] ?? 0);
                // 过期公式保持：ttl>0 且 warmed_at>0 且 (now-at)>=ttl。即将过期与过期互斥，
                // 并计入巡检 warm_pending（TTL 要到即立刻重烤）。
                if (FpcWarmTtlInventory::isExpired($isWarmed, $ttl, $at, $now)) {
                    $row['expired']++;
                    $totals['expired']++;
                } elseif (FpcWarmTtlInventory::isExpiringSoon($isWarmed, $ttl, $at, $now)) {
                    $row['expiring_soon']++;
                    $totals['expiring_soon']++;
                    $soonPages[] = [
                        'path' => $p,
                        'category' => $cat,
                        'ttl' => $ttl,
                        'remaining_seconds' => FpcWarmTtlInventory::remainingSeconds($ttl, $at, $now),
                        'warmed_at' => $at,
                        'need_requeue' => 'soon',
                    ];
                }
            } else {
                $row['missing']++;
                $totals['missing']++;
            }
            unset($row);
        }
        // 台账里有、但当前 sitemap 已下线的失败页也要在盘点里可见。
        foreach ($failedByCategory as $cat => $count) {
            if (!isset($rowsByCategory[$cat])) {
                $rowsByCategory[$cat] = [
                    'key' => $cat, 'total' => 0, 'warmed' => 0, 'missing' => 0,
                    'expired' => 0, 'expiring_soon' => 0, 'failed' => $count,
                    'permanent' => (int)($permanentByCategory[$cat] ?? 0),
                ];
            }
        }
        foreach ($rowsByCategory as &$catRow) {
            $catRow['expiring_soon'] = (int)($catRow['expiring_soon'] ?? 0);
            $catRow['requeue_now'] = (int)$catRow['missing'] + (int)$catRow['expired'];
            $catRow['requeue_soon'] = $catRow['expiring_soon'];
        }
        unset($catRow);
        \usort($rowsByCategory, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        $expiringSoon = (int)$totals['expiring_soon'];

        return [
            'ok' => true,
            'total' => $totals['total'],
            'warmed' => $totals['warmed'],
            'missing' => $totals['missing'],
            'expired' => $totals['expired'],
            'expiring_soon' => $expiringSoon,
            'requeue_now' => (int)$totals['missing'] + (int)$totals['expired'],
            'requeue_soon' => $expiringSoon,
            'failed' => \array_sum($failedByCategory),
            'permanent' => \array_sum($permanentByCategory),
            'categories' => \array_values($rowsByCategory),
            'expiring_soon_pages' => FpcWarmTtlInventory::sortAndLimitPages($soonPages),
        ];
    }

    /**
     * 触发线上按分类清理（FPC 盘叶 + 可选 CDN）。
     *
     * @param string|list<string> $categories 分类（空=全部）
     * @return array{ok:bool,reason?:string,purged?:int,category?:string,categories?:list<string>,cdn?:array<string,mixed>}
     */
    public function remotePurge(FpcWarmAssist $assist, array|string $categories = [], bool $cdn = true): array
    {
        $list = \is_array($categories) ? $categories : [$categories];
        $list = \array_values(\array_filter(\array_map(
            static fn ($c): string => \strtolower(\trim((string)$c)),
            $list
        ), static fn (string $c): bool => $c !== ''));
        $params = [];
        if ($list !== []) {
            $params['categories'] = \implode(',', $list);
            // 老端点只认单分类：取第一个，保证向后兼容。
            $params['category'] = $list[0];
        }
        if (!$cdn) {
            $params['cdn'] = '0';
        }
        $json = $this->syncGet($assist, 'purge', $params);
        if ($json === null) {
            return ['ok' => false, 'reason' => 'purge_endpoint_failed'];
        }

        return [
            'ok' => true,
            'purged' => (int)($json['purged'] ?? 0),
            'category' => (string)($json['category'] ?? ''),
            'categories' => \array_values((array)($json['categories'] ?? $list)),
            'cdn' => (array)($json['cdn'] ?? []),
        ];
    }

    /**
     * 同步端点 GET（带 token；回环地址补 Host 头）。
     *
     * @return array<string,mixed>|null
     */
    private function syncGet(FpcWarmAssist $assist, string $action, array $extra = []): ?array
    {
        $this->lastSyncDeterministicFailure = false;
        $syncUrl = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SYNC_URL));
        $sealed = (string)$assist->getData(FpcWarmAssist::schema_fields_TOKEN_SECRET);
        if ($syncUrl === '' || $sealed === '') {
            return null;
        }
        $token = $this->unsealToken($sealed);
        if ($token === '') {
            return null;
        }
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: WelineFpcWarm/1.0'];
        $targetHost = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        if ($targetHost !== '' && \str_contains($syncUrl, '127.0.0.1')) {
            $headers[] = 'Host: ' . $targetHost;
        }
        $query = '?action=' . $action;
        foreach ($extra as $k => $v) {
            if ((string)$v !== '') {
                $query .= '&' . \rawurlencode((string)$k) . '=' . \rawurlencode((string)$v);
            }
        }
        $isSshMode = (string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh';
        $syncHost = \strtolower((string)(\parse_url($syncUrl, \PHP_URL_HOST) ?: ''));
        $syncScheme = \strtolower((string)(\parse_url($syncUrl, \PHP_URL_SCHEME) ?: 'https'));
        $syncPort = (int)(\parse_url($syncUrl, \PHP_URL_PORT) ?: ($syncScheme === 'https' ? 443 : 80));
        // 回环 sync 依赖本地 SSH 转发隧道：端口已死时跳过 HTTP（否则每次白等 10s 连接超时），直接走 SSH 兜底。
        if ($isSshMode && \in_array($syncHost, ['127.0.0.1', 'localhost', '::1'], true)) {
            $probeHost = $syncHost === 'localhost' ? '127.0.0.1' : $syncHost;
            $fp = @\fsockopen($probeHost, $syncPort, $errno, $errstr, 0.3);
            if (!\is_resource($fp)) {
                return $this->syncGetViaSsh($assist, $syncUrl, $query, $token, $targetHost);
            }
            \fclose($fp);
        }
        $http = FpcWarmCooperativeHttp::get(\rtrim($syncUrl, '/') . $query, $headers, 120, 10);
        $resp = $http['body'];
        $json = \json_decode($resp, true);
        if (\is_array($json) && !empty($json['ok'])) {
            return $json;
        }
        $status = (int)($http['status'] ?? 0);
        $code = \is_array($json)
            ? \strtolower(\trim((string)($json['code'] ?? $json['error'] ?? '')))
            : '';
        if (\in_array($status, [401, 403, 404, 405, 410, 502, 504], true) || $code === 'maintenance') {
            $this->lastSyncDeterministicFailure = true;
        }
        $authCode = \is_array($json)
            ? \strtolower(\trim((string)($json['error'] ?? $json['code'] ?? '')))
            : '';
        if (\in_array($authCode, ['invalid_token', 'unauthorized', 'forbidden', 'grant_deleted'], true)) {
            $this->lastSyncDeterministicFailure = true;

            return null;
        }
        // HTTPS 隧道断开、回环 403、或公网 sync 不可达时，mode=ssh 改走目标机回环，
        // 盘点/增量预热不得因为本机 18080 掉线就停摆。
        if ((string)$assist->getData(FpcWarmAssist::schema_fields_MODE) === 'ssh') {
            return $this->syncGetViaSsh($assist, $syncUrl, $query, $token, $targetHost);
        }

        return null;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function syncGetViaSsh(
        FpcWarmAssist $assist,
        string $syncUrl,
        string $query,
        string $token,
        string $targetHost
    ): ?array {
        $sshTarget = \trim((string)$assist->getData(FpcWarmAssist::schema_fields_SSH_TARGET));
        if ($sshTarget === '' || $token === '') {
            return null;
        }
        $path = (string)(\parse_url($syncUrl, \PHP_URL_PATH) ?: '');
        if ($path === '' || !\str_starts_with($path, '/')) {
            return null;
        }
        $host = $targetHost !== '' ? $targetHost : (string)(\parse_url($syncUrl, \PHP_URL_HOST) ?: '');
        if ($host === '' || \in_array(\strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
            $host = (string)(\parse_url((string)$assist->getData(FpcWarmAssist::schema_fields_TARGET_ORIGIN), \PHP_URL_HOST) ?: '');
        }
        if ($host === '') {
            return null;
        }
        $remoteUrl = 'https://127.0.0.1' . $path . $query;
        $inner = 'curl -sk --max-time 60 -w ' . \escapeshellarg("\n%{http_code}")
            . ' -H ' . \escapeshellarg('Host: ' . $host)
            . ' -H ' . \escapeshellarg('Authorization: Bearer ' . $token)
            . ' -H ' . \escapeshellarg('Accept: application/json')
            . ' -H ' . \escapeshellarg('User-Agent: WelineFpcWarm/1.0')
            . ' ' . \escapeshellarg($remoteUrl);
        $cmd = FpcWarmSshLaneService::sshCommandPrefix(15)
            . ' ' . \escapeshellarg($sshTarget) . ' '
            . \escapeshellarg(FpcWarmSshLaneService::wrapDeployUser($inner, 'weline'));
        $out = [];
        $exit = 0;
        \exec($cmd . ' 2>&1', $out, $exit);
        $text = \trim(\implode("\n", $out));
        $httpStatus = 0;
        if (\preg_match('/\n?(\d{3})$/', $text, $m) === 1) {
            $httpStatus = (int)$m[1];
            $text = \trim((string)\preg_replace('/\n?\d{3}$/', '', $text));
        }
        $json = \json_decode($text, true);
        $code = \is_array($json)
            ? \strtolower(\trim((string)($json['code'] ?? $json['error'] ?? '')))
            : '';
        if (\in_array($httpStatus, [401, 403, 404, 405, 410, 502, 504], true) || $code === 'maintenance') {
            // 路由未注册/被拒/维护模式/网关 502·504 等确定性失败：本轮重试不会变好，盘点须立刻判不可用
            // （否则 6 轮重试空转 90s+，拖垮每分钟巡检）。
            $this->lastSyncDeterministicFailure = true;

            return null;
        }
        if (\is_array($json) && \in_array(
            \strtolower(\trim((string)($json['error'] ?? $json['code'] ?? ''))),
            ['invalid_token', 'unauthorized', 'forbidden', 'grant_deleted'],
            true
        )) {
            $this->lastSyncDeterministicFailure = true;

            return null;
        }

        return $exit === 0 && \is_array($json) && !empty($json['ok']) ? $json : null;
    }

    /** 本机库的 sitemap locs（自烤场景）。 @return list<string> */
    private function localSitemapLocs(string $websiteCode): array
    {
        $websiteId = $this->websiteId($websiteCode);
        // website_id=0 是合法的默认站，只有「查不到站」(-1) 才空。
        if ($websiteId < 0) {
            return [];
        }
        try {
            /** @var SitemapBakeSource $source */
            $source = ObjectManager::getInstance(SitemapBakeSource::class);

            return \array_values(\array_map('strval', (array)$source->listActiveLocs($websiteId)));
        } catch (\Throwable) {
            return [];
        }
    }

    private function websiteId(string $websiteCode): int
    {
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $websiteCode)
                ->limit(1)
                ->select()
                ->fetchArray();

            return (int)($row[0][\Weline\Websites\Model\Website::schema_fields_ID] ?? -1);
        } catch (\Throwable) {
            return -1;
        }
    }

    /** 按 assist + deploy 找任务行（push 独立调用时用于回写状态）。 */
    private function jobByDeploy(int $assistId, string $deployId): ?FpcWarmJob
    {
        if ($assistId <= 0 || $deployId === '') {
            return null;
        }
        try {
            /** @var FpcWarmJob $job */
            $job = ObjectManager::getInstance(FpcWarmJob::class);
            $rows = $job->reset()
                ->where(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
                ->where(FpcWarmJob::schema_fields_DEPLOY_ID, $deployId)
                ->order(FpcWarmJob::schema_fields_ID, 'DESC')
                ->limit(1)
                ->select()
                ->fetchArray();
            if (empty($rows[0])) {
                return null;
            }
            $job->reset()->load((int)$rows[0][FpcWarmJob::schema_fields_ID]);

            return (int)$job->getId() > 0 ? $job : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 复用状态里的 job 行（续跑同一 deploy），没有则新建。 */
    private function jobForState(array &$state, int $assistId, string $websiteCode, int $total): FpcWarmJob
    {
        /** @var FpcWarmJob $job */
        $job = ObjectManager::getInstance(FpcWarmJob::class);
        $jobId = (int)($state['job_id'] ?? 0);
        if ($jobId > 0) {
            $job->reset()->where(FpcWarmJob::schema_fields_ID, $jobId)->find()->fetch();
        }
        if ($jobId > 0 && (int)$job->getId() > 0) {
            $job->setData(FpcWarmJob::schema_fields_TOTAL, $total)
                ->setData(FpcWarmJob::schema_fields_RENDERED, (int)($state['rendered'] ?? 0))
                ->setData(FpcWarmJob::schema_fields_FAILED, \count((array)($state['failures'] ?? [])))
                ->setData(FpcWarmJob::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'))
                ->save();

            return $job;
        }
        $job->clearData()
            ->setData(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
            ->setData(FpcWarmJob::schema_fields_DEPLOY_ID, (string)$state['deploy_id'])
            ->setData(FpcWarmJob::schema_fields_STATUS, FpcWarmJob::STATUS_QUEUED)
            ->setData(FpcWarmJob::schema_fields_TOTAL, $total)
            ->setData(FpcWarmJob::schema_fields_RENDERED, (int)($state['rendered'] ?? 0))
            ->setData(FpcWarmJob::schema_fields_PUSHED, 0)
            ->setData(FpcWarmJob::schema_fields_FAILED, \count((array)($state['failures'] ?? [])))
            ->setData(FpcWarmJob::schema_fields_CREATED_AT, \date('Y-m-d H:i:s'));
        $job->save();

        return $job;
    }

    private function statePath(string $websiteCode): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9_.-]/', '_', \trim($websiteCode)) ?: 'default';

        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . $safe . '.warm-state.json';
    }

    /**
     * 边烤边传时选定「当前该推」的 deploy：
     * marker → warm-state → 最新任务若仍 rendering/pushing → outbox 最旧 pending。
     * 禁止默认吃历史残留 deploy（会把正在烤的那单晾着）；旧 rendering/pushing 行不得盖过最新已激活单。
     */
    private function resolveActiveDeployId(int $assistId, string $websiteCode, string $markerPath): string
    {
        if (\is_file($markerPath)) {
            $fromMarker = \trim((string)@\file_get_contents($markerPath));
            if ($fromMarker !== '') {
                return $fromMarker;
            }
        }
        $statePath = $this->statePath($websiteCode);
        if (\is_file($statePath)) {
            $st = \json_decode((string)@\file_get_contents($statePath), true);
            $fromState = \is_array($st) ? \trim((string)($st['deploy_id'] ?? '')) : '';
            if ($fromState !== '') {
                return $fromState;
            }
        }
        if ($assistId > 0) {
            try {
                /** @var FpcWarmJob $jobModel */
                $jobModel = ObjectManager::getInstance(FpcWarmJob::class);
                $latest = (array)$jobModel->reset()
                    ->where(FpcWarmJob::schema_fields_ASSIST_ID, $assistId)
                    ->order(FpcWarmJob::schema_fields_ID, 'DESC')
                    ->limit(1)
                    ->select()
                    ->fetchArray();
                $latestStatus = (string)($latest[0][FpcWarmJob::schema_fields_STATUS] ?? '');
                $fromJob = (string)($latest[0][FpcWarmJob::schema_fields_DEPLOY_ID] ?? '');
                // 只认最新任务。旧 rendering/pushing 残留不得盖过已激活单上仍待传的 outbox。
                if (\in_array($latestStatus, [
                    FpcWarmJob::STATUS_RENDERING,
                    FpcWarmJob::STATUS_PUSHING,
                ], true) && $fromJob !== '' && !\str_starts_with($fromJob, 'queued-')) {
                    return $fromJob;
                }
            } catch (\Throwable) {
                // 任务表不可用时退到 outbox peek。
            }
        }
        /** @var FpcWarmOutbox $model */
        $model = ObjectManager::getInstance(FpcWarmOutbox::class);
        $peek = (array)$model->reset()
            ->where(FpcWarmOutbox::schema_fields_ASSIST_ID, $assistId)
            ->where(FpcWarmOutbox::schema_fields_STATUS, FpcWarmOutbox::STATUS_PENDING)
            ->order(FpcWarmOutbox::schema_fields_ID, 'ASC')
            ->limit(1)
            ->select()
            ->fetchArray();
        $fromPeek = (string)($peek[0][FpcWarmOutbox::schema_fields_DEPLOY_ID] ?? '');
        if ($fromPeek !== '') {
            return $fromPeek;
        }
        // 队列已空时仍回到最新任务 deploy，便于把已 stage 的世代收口激活。
        if (isset($fromJob) && $fromJob !== '' && !\str_starts_with($fromJob, 'queued-')) {
            return $fromJob;
        }

        return '';
    }

    /**
     * 读断点状态：身份（assist/站点/版本）一致才复用。
     *
     * @param array<string,mixed> $identity
     * @return array<string,mixed>|null
     */
    private function loadState(string $path, array $identity): ?array
    {
        if (!\is_file($path)) {
            return null;
        }
        $raw = (string)@\file_get_contents($path);
        $state = \json_decode($raw, true);
        if (!\is_array($state)) {
            return null;
        }
        $saved = (array)($state['identity'] ?? []);
        foreach (['assist_id', 'origin', 'host', 'code_commit', 'theme_build_id', 'bake_contract'] as $k) {
            if ((string)($saved[$k] ?? '') !== (string)($identity[$k] ?? '')) {
                return null;
            }
        }
        // 只推送（未编译）时不带代次，沿用已存状态；带了就必须一致。
        if (isset($identity['theme_batches']) && (string)($saved['theme_batches'] ?? '') !== (string)$identity['theme_batches']) {
            return null;
        }

        return $state;
    }

    /**
     * @param array<mixed> $raw
     * @return array<string,array{batch_id:string,epoch:int,source_digest:string}> theme_id => 代次（键升序）
     */
    private function normalizeThemeBatches(array $raw): array
    {
        $out = [];
        foreach ($raw as $themeId => $batch) {
            if ((int)$themeId > 0 && \is_array($batch)) {
                $out[(string)(int)$themeId] = [
                    'batch_id' => (string)($batch['batch_id'] ?? ''),
                    'epoch' => \max(0, (int)($batch['epoch'] ?? 0)),
                    'source_digest' => (string)($batch['source_digest'] ?? ''),
                ];
            }
        }
        \ksort($out);

        return $out;
    }

    private function deployThemeBatchesPath(string $deployId): string
    {
        return $this->packageDir($deployId) . '.theme-batches.json';
    }

    /** @param array<string,array{batch_id:string,epoch:int,source_digest:string}> $batches */
    private function writeDeployThemeBatches(string $deployId, array $batches): bool
    {
        $path = $this->deployThemeBatchesPath($deployId);
        $tmp = $path . '.tmp.' . \getmypid();

        return \file_put_contents($tmp, (string)\json_encode($batches), \LOCK_EX) !== false && \rename($tmp, $path);
    }

    /**
     * 本部署页面烘焙时的主题代次；随包写进 manifest，目标站 stage 据此沿用同一代次并门禁。
     *
     * @return array<string,array{batch_id:string,epoch:int,source_digest:string}>
     */
    private function deployThemeBatches(string $deployId): array
    {
        $path = $this->deployThemeBatchesPath($deployId);
        if (!\is_file($path)) {
            return [];
        }
        $decoded = \json_decode((string)\file_get_contents($path), true);
        if (!\is_array($decoded)) {
            throw new \RuntimeException('fpc_warm_theme_batches_corrupt: ' . $path);
        }

        return $this->normalizeThemeBatches($decoded);
    }

    /** @param array<string,mixed> $state */
    private function saveState(string $path, array $state): void
    {
        $state['updated_at'] = \date('c');
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp.' . \getmypid();
        $json = \json_encode($state, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        if (@\file_put_contents($tmp, $json, \LOCK_EX) !== false) {
            @\rename($tmp, $path);
        }
    }

    /**
     * spool 去重（续跑时同一路径可能被重复追加）：按路径保留最后一条。
     * 流式处理，只把 path→offset 的小索引放内存。
     */
    private function dedupeSpool(string $spoolPath): void
    {
        $fh = @\fopen($spoolPath, 'rb');
        if ($fh === false) {
            return;
        }
        $offsets = [];
        $offset = 0;
        while (($line = \fgets($fh)) !== false) {
            $d = \json_decode($line, true);
            if (\is_array($d) && isset($d['path'])) {
                $offsets[(string)$d['path']] = $offset;
            }
            $offset += \strlen($line);
        }
        \asort($offsets);
        $tmp = $spoolPath . '.dedupe.' . \getmypid();
        $out = @\fopen($tmp, 'wb');
        if ($out === false) {
            \fclose($fh);

            return;
        }
        foreach ($offsets as $off) {
            \fseek($fh, $off);
            $line = \fgets($fh);
            if ($line !== false) {
                \fwrite($out, $line);
            }
        }
        \fclose($out);
        \fclose($fh);
        @\rename($tmp, $spoolPath);
    }

    /**
     * 等线上库可用（隧道/库恢复即返回 true）；shouldStop 可中断。
     *
     * 用带超时的 TCP 握手探测而不是直接 PDO 连接：隧道半死时 PDO 的 MySQL 握手
     * 读会无限挂起（实测），探测在 3~5 秒内必有结论。
     */
    private function waitForDb(string $websiteCode, ?callable $shouldStop = null): bool
    {
        $profile = $this->envProfile->read($websiteCode);
        if ($profile === null) {
            return false;
        }
        $db = (array)($profile['db'] ?? []);
        $startedAt = \microtime(true);
        $attempt = 0;
        while (true) {
            if ($shouldStop !== null && $shouldStop()) {
                return false;
            }
            $attempt++;
            if ($this->dbProbe($db)) {
                return true;
            }
            if ($attempt === 1 || $attempt % 10 === 0) {
                \fwrite(\STDERR, '[fpc-warm] db unreachable (' . \round(\microtime(true) - $startedAt)
                    . 's, attempt ' . $attempt . '), waiting ' . self::WAIT_DB_SECONDS . 's' . \PHP_EOL);
            }
            \sleep(self::WAIT_DB_SECONDS);
        }
    }

    /** 带超时的库可达性探测：TCP 连通 + MySQL 握手包首读。 @param array<string,mixed> $db */
    private function dbProbe(array $db): bool
    {
        $type = \strtolower((string)($db['type'] ?? 'pgsql')) ?: 'pgsql';
        $host = (string)($db['hostname'] ?? $db['host'] ?? '127.0.0.1');
        $port = (int)($db['hostport'] ?? $db['port'] ?? ($type === 'mysql' ? 3306 : 5432));
        if ($host === '' || $port <= 0) {
            return false;
        }
        $sock = @\fsockopen($host, $port, $errno, $errstr, 3);
        if ($sock === false) {
            return false;
        }
        \stream_set_timeout($sock, 5);
        $greeting = @\fread($sock, 5);
        @\fclose($sock);

        // MySQL 服务端连接建立后立即发握手包；半死隧道下永远读不到 → 判不可用。
        return $type !== 'mysql' || (\is_string($greeting) && $greeting !== '');
    }

    /** @param array<string,mixed> $db */
    private function pdoDsn(array $db): string
    {
        $type = \strtolower((string)($db['type'] ?? 'pgsql')) ?: 'pgsql';
        $host = (string)($db['hostname'] ?? $db['host'] ?? '127.0.0.1');
        $port = (string)($db['hostport'] ?? $db['port'] ?? ($type === 'mysql' ? '3306' : '5432'));
        $name = (string)($db['database'] ?? $db['name'] ?? '');

        return $type === 'mysql'
            ? 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8'
            : 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name;
    }

    /** HTTP 回传里属传输偶发、可换片重传的错误。 */
    private function isRetryablePushError(string $error): bool
    {
        foreach (['body_truncated', 'manifest_missing', 'extract_failed', 'import_failed', 'import_incomplete', 'staging'] as $needle) {
            if (\str_contains($error, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** 连接类错误（隧道断/库重启）可等库恢复后重试，不记为永久失败。 */
    private function isConnectionError(string $reason): bool
    {
        $r = \strtolower($reason);
        foreach ([
            'gone away',
            "can't connect",
            'connection refused',
            'lost connection',
            'worker_died',
            'timeout',
            'timed out',
            'sqlstate[hy000] [2002]',
            'sqlstate[hy000] [2006]',
            'sqlstate[hy000] [2013]',
        ] as $needle) {
            if (\str_contains($r, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function setJobStatus(FpcWarmJob $job, string $status, array $fields = []): void
    {
        $id = (int)$job->getId();
        if ($id <= 0) {
            return;
        }
        // 渲染进程手里的 $job 是开烤时的快照，pushed 仍是 0。整行 save 会把
        // 流水线刚写上的已传输计数盖掉，列表就会在边烤边传时显示「已传输 0」。
        /** @var FpcWarmJob $fresh */
        $fresh = ObjectManager::getInstance(FpcWarmJob::class);
        $fresh->reset()->where(FpcWarmJob::schema_fields_ID, $id)->find()->fetch();
        if ((int)$fresh->getId() <= 0) {
            return;
        }
        $fresh->setData(FpcWarmJob::schema_fields_STATUS, $status)
            ->setData(FpcWarmJob::schema_fields_UPDATED_AT, \date('Y-m-d H:i:s'));
        if (isset($fields['rendered'])) {
            $fresh->setData(FpcWarmJob::schema_fields_RENDERED, (int)$fields['rendered']);
        }
        if (isset($fields['pushed'])) {
            $fresh->setData(FpcWarmJob::schema_fields_PUSHED, (int)$fields['pushed']);
        }
        if (isset($fields['failed'])) {
            $fresh->setData(FpcWarmJob::schema_fields_FAILED, (int)$fields['failed']);
        }
        if (isset($fields['failures'])) {
            $fresh->setData(FpcWarmJob::schema_fields_FAILURES, \json_encode(
                \array_slice((array)$fields['failures'], 0, 200),
                \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES
            ));
        }
        $fresh->save();
        $job->setData($fresh->getData());
    }

    private function loadAssist(int $assistId): FpcWarmAssist
    {
        /** @var FpcWarmAssist $assist */
        $assist = ObjectManager::getInstance(FpcWarmAssist::class);
        $assist->reset()->load($assistId);

        return $assist;
    }

    private function packageDir(string $deployId): string
    {
        return \rtrim($this->bp, '\\/') . \DIRECTORY_SEPARATOR . 'var'
            . \DIRECTORY_SEPARATOR . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'packages'
            . \DIRECTORY_SEPARATOR . $deployId;
    }

    private function langFromPath(string $path): string
    {
        // 货币双前缀键位（/{CCY}/{locale}/...）语言码在第二段——2026-12-14 货币键位
        // 重打包实测：只查第一段导致全部货币变体 lang 元数据为空。
        if (\preg_match('#^/(?:[A-Z]{3})?/?([a-z]{2}_(?:[A-Za-z]{2,4}_)?[A-Z]{2})(/|$)#', $path, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    private function currencyFromPath(string $path): string
    {
        if (\preg_match('#^/([A-Z]{3})(/|$)#', $path, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    private function defaultLang(string $websiteCode): string
    {
        $websiteId = $this->websiteId($websiteCode);
        if ($websiteId <= 0) {
            return 'en_US';
        }
        try {
            $lang = \Weline\Websites\Data\WebsiteData::defaultLanguageForWebsite($websiteId);

            return $lang !== null && $lang !== '' ? $lang : 'en_US';
        } catch (\Throwable) {
            return 'en_US';
        }
    }
}
