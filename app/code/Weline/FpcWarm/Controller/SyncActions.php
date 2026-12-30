<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Controller;

use Weline\FpcWarm\Model\FpcWarmJob;
use Weline\FpcWarm\Service\FpcWarmGrantService;
use Weline\FpcWarm\Service\FpcWarmPoolGate;
use Weline\FpcWarm\Service\FpcWarmReceiverService;
use Weline\FpcWarm\Service\FpcWarmThemeEpochSnapshot;
use Weline\Framework\Manager\ObjectManager;

/**
 * 协助预热同步端点（线上侧接收面）的共用动作。
 *
 * token 门：Authorization: Bearer <token> 或 X-FpcWarm-Token。
 * token 由「让别人协助预热」生成（绑定站点+域名），轮换即旧 token 失效。
 *
 * ?action=register|locs|push|complete|activate|rollback|status
 *
 * 挂载：Controller/Backend/Sync（后台前缀下，私密行为不进前台路由）。
 */
trait SyncActions
{
    public function __construct(
        private readonly FpcWarmGrantService $grantService,
        private readonly FpcWarmReceiverService $receiver,
    ) {
    }

    public function index(): string
    {
        $action = \strtolower(\trim((string)$this->request->getParam('action', '')));
        $token = $this->bearerToken();
        $inspected = $this->grantService->inspect($token);
        if (($inspected['state'] ?? '') === 'deleted') {
            return $this->fetchJsonStatus([
                'ok' => false,
                'error' => 'grant_deleted',
                'deleted' => true,
                'grant_exists' => false,
            ], 410);
        }
        $grant = (($inspected['state'] ?? '') === 'active') ? (array)($inspected['grant'] ?? []) : null;
        if ($grant === null || $grant === []) {
            return $this->fetchJsonStatus(['ok' => false, 'error' => 'invalid_token'], 403);
        }
        $this->grantService->touch($token);

        return match ($action) {
            'register' => $this->doRegister($grant),
            'locs' => $this->doLocs($grant),
            'categories' => $this->doCategories($grant),
            'warmed' => $this->doWarmed($grant),
            'purge' => $this->doPurge($grant),
            'push' => $this->doPush($grant),
            'complete' => $this->doComplete($grant),
            'activate' => $this->doActivate($grant),
            'rollback' => $this->doRollback($grant),
            'status' => $this->doStatus($grant),
            'replication_status' => $this->doReplicationStatus($grant),
            default => $this->jsonError('unknown_action:' . $action, 400),
        };
    }

    /** @param array<string,mixed> $grant */
    private function doRegister(array $grant): string
    {
        return $this->fetchJson([
            'ok' => true,
            'website_code' => (string)$grant['website_code'],
            'primary_origin' => (string)$grant['primary_origin'],
            'domains' => (array)$grant['domains'],
            'db_prefix' => (string)($grant['db_prefix'] ?? 'w_'),
            'db_config' => (array)($grant['db_config'] ?? []),
            'code_commit' => $this->currentCommit(),
            'theme_build_id' => $this->currentThemeBuildId(),
            'static_flat_urls' => $this->originStaticFlatUrls(),
            'static_rand_version' => $this->originStaticRandVersion(),
            'system_env' => $this->originSystemEnv(),
            'system_deploy' => $this->originSystemDeploy(),
            // 当前端点支持的模式：online=HTTP 分片回传；ssh=上传/直传（rsync+stage）；
            // replica=从库模式（需线上开启 binlog 后可用）。
            'modes' => $this->supportedModes(),
            // ssh 通道服务端基址：协助方据此拼 inbox 包目录与 stage/activate 命令。
            'app_root' => \rtrim((string)\BP, '\\/'),
        ]);
    }

    /**
     * 本端点可提供的协助模式。
     *
     * @return list<string>
     */
    private function supportedModes(): array
    {
        $modes = ['online'];
        // ssh 上传模式：服务器侧具备 rsync + 可写 inbox 即可用（本端点自己就是接收方）。
        if (\is_dir(\rtrim((string)\BP, '\\/') . '/var/fpc-warm/inbox')) {
            $modes[] = 'ssh';
        }
        // replica 从库模式：需要线上开启 binlog 与复制账号（配置就绪才声明支持）。
        try {
            $replica = (bool)\Weline\Framework\App\Env::get('fpc_warm.replica.enabled', false);
        } catch (\Throwable) {
            $replica = false;
        }
        if ($replica) {
            $modes[] = 'replica';
        }

        return $modes;
    }

    /**
     * locs：回给协助方本站在线 sitemap 的 active loc 清单（以线上为准，防止用陈旧克隆决定烤哪些页）。
     *
     * @param array<string,mixed> $grant
     */
    private function doLocs(array $grant): string
    {
        $websiteCode = (string)($grant['website_code'] ?? '');
        $websiteId = $this->websiteIdByCode($websiteCode);
        if ($websiteId < 0) {
            return $this->jsonError('website_not_found:' . $websiteCode, 404);
        }
        try {
            /** @var \Weline\Seo\Api\Sitemap\SitemapBakeSource $source */
            $source = ObjectManager::getInstance(\Weline\Seo\Api\Sitemap\SitemapBakeSource::class);
            $locs = (array)$source->listActiveLocs($websiteId);
        } catch (\Throwable) {
            return $this->jsonError('sitemap_query_failed', 500);
        }
        $defaultLang = '';
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $websiteCode)
                ->limit(1)
                ->select()
                ->fetchArray();
            $defaultLang = (string)($row[0][\Weline\Websites\Model\Website::schema_fields_DEFAULT_LANGUAGE] ?? '');
        } catch (\Throwable) {
            $defaultLang = '';
        }

        // 按项目分类过滤（供应商/实体类型，如 blog、product、category、faq）。
        // categories=blog,product 支持多选；category 保留单值兼容。
        $category = \strtolower(\trim((string)$this->request->getParam('category', '')));
        $categoryList = [];
        foreach (\explode(',', (string)$this->request->getParam('categories', '')) as $c) {
            $c = \strtolower(\trim($c));
            if ($c !== '') {
                $categoryList[$c] = true;
            }
        }
        if ($category !== '') {
            $categoryList[$category] = true;
        }
        $categoryMap = [];
        $withCategories = (string)$this->request->getParam('with_categories', '') !== ''
            || $categoryList !== [];
        if ($withCategories) {
            $categoryMap = $this->categoryMapByUrl($websiteId);
        }
        if ($categoryList !== []) {
            $locs = \array_values(\array_filter(
                \array_values(\array_map('strval', $locs)),
                static function (string $u) use ($categoryMap, $categoryList): bool {
                    $key = $categoryMap[$u] ?? '';
                    if ($key === '') {
                        return false;
                    }

                    return isset($categoryList[$key]);
                }
            ));
        }

        // 可选：带上每条 URL 的 FPC TTL（路由 @Extra type=fpc ttl=…），供 TTL 感知的预热判定。
        $ttls = [];
        if ((string)$this->request->getParam('with_ttl', '') !== '') {
            $ttls = $this->resolveTtls($locs, $websiteId);
        }

        $categoriesByPath = [];
        if ($withCategories) {
            foreach ($locs as $u) {
                $p = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '/');
                if ($p === '') {
                    $p = '/';
                }
                if (!empty($categoryMap[(string)$u])) {
                    $categoriesByPath[$p] = $categoryMap[(string)$u];
                }
            }
        }

        return $this->fetchJson([
            'ok' => true,
            'website_code' => $websiteCode,
            'website_id' => $websiteId,
            'default_lang' => $defaultLang,
            'category' => $category,
            'categories_filter' => \array_keys($categoryList),
            'count' => \count($locs),
            'locs' => \array_values(\array_map('strval', $locs)),
            'ttls' => $ttls,
            'categories' => $categoriesByPath,
        ]);
    }

    /**
     * URL → 分类键（entity_type 优先，否则 module 小写），与 categories 动作同口径。
     *
     * @return array<string,string>
     */
    private function categoryMapByUrl(int $websiteId): array
    {
        $map = [];
        foreach ($this->sitemapRows($websiteId) as $r) {
            $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
            if ($url === '') {
                continue;
            }
            $entity = \strtolower(\trim((string)($r['entity_type'] ?? '')));
            $module = \strtolower(\trim((string)($r['module'] ?? '')));
            $key = $entity !== '' ? $entity : $module;
            if ($key !== '') {
                $map[$url] = $key;
            }
        }

        return $map;
    }

    /**
     * 解析每条 URL 的 FPC TTL（0/缺省 = 路由未声明 TTL，走世代逻辑）。
     *
     * @param array<int,mixed> $locs
     * @return array<string,int> path => ttl
     */
    private function resolveTtls(array $locs, int $websiteId): array
    {
        $ttls = [];
        try {
            $scope = \Weline\Framework\Runtime\ScopeIdentity::websiteById($websiteId);
            /** @var \Weline\Framework\Controller\Extra\ExtraPolicyResolver $resolver */
            $resolver = ObjectManager::getInstance(\Weline\Framework\Controller\Extra\ExtraPolicyResolver::class);
            // 按路径前缀（前 3 段）记忆化：6340 条 URL 通常只对应几十~几百个路由形态。
            // 另设 5 秒预算：超时未解析的 URL 不带 TTL，落到世代逻辑（保守、正确）。
            $memo = [];
            $deadline = \microtime(true) + 5.0;
            foreach ($locs as $u) {
                if (\microtime(true) > $deadline) {
                    break;
                }
                $path = (string)(\parse_url((string)$u, \PHP_URL_PATH) ?: '/');
                $segments = \array_values(\array_filter(\explode('/', \trim($path, '/')), static fn (string $s): bool => $s !== ''));
                $memoKey = \implode('/', \array_slice($segments, 0, 3));
                if (!\array_key_exists($memoKey, $memo)) {
                    $policy = $resolver->resolveFpcForPath($path, $scope);
                    $memo[$memoKey] = \is_array($policy)
                        ? (int)($policy['ttl'] ?? ($policy['attributes']['ttl'] ?? 0))
                        : 0;
                }
                $ttl = (int)$memo[$memoKey];
                if ($ttl > 0) {
                    $ttls[$path] = $ttl;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $ttls;
    }

    /**
     * categories：本月站点 sitemap 的分类（module/entity_type）与数量，供后台只烤/清理某个项目。
     *
     * @param array<string,mixed> $grant
     */
    private function doCategories(array $grant): string
    {
        $websiteId = $this->websiteIdByCode((string)($grant['website_code'] ?? ''));
        if ($websiteId < 0) {
            return $this->jsonError('website_not_found', 404);
        }
        $out = [];
        foreach ($this->sitemapRows($websiteId) as $r) {
            $module = (string)($r['module'] ?? '');
            $entity = (string)($r['entity_type'] ?? '');
            $key = $entity !== '' ? $entity : \strtolower($module);
            $out[$key] = ($out[$key] ?? 0) + 1;
        }
        \arsort($out);

        return $this->fetchJson(['ok' => true, 'categories' => $out]);
    }

    /**
     * @param list<string> $locs
     * @return list<string>
     */
    private function filterLocsByCategory(array $locs, int $websiteId, string $category): array
    {
        $allowed = [];
        foreach ($this->sitemapRows($websiteId) as $r) {
            $module = \strtolower((string)($r['module'] ?? ''));
            $entity = \strtolower((string)($r['entity_type'] ?? ''));
            if (!\str_contains($module, $category) && !\str_contains($entity, $category)) {
                continue;
            }
            $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
            if ($url !== '') {
                $allowed[$url] = true;
            }
        }

        return \array_values(\array_filter($locs, static fn (string $u): bool => isset($allowed[$u])));
    }

    /** @return list<array<string,mixed>> */
    private function sitemapRows(int $websiteId): array
    {
        try {
            /** @var \Weline\Seo\Model\SitemapUrl $model */
            $model = ObjectManager::getInstance(\Weline\Seo\Model\SitemapUrl::class);

            return (array)$model->reset()
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_WEBSITE_ID, $websiteId)
                ->where(\Weline\Seo\Model\SitemapUrl::schema_fields_STATUS, 1)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * warmed：已成功入包并激活过的 URL 集合（跨 assist 的 warmed 清单并集）。
     * 本机据此只补「还没成功的页」（--missing-only）。
     *
     * @param array<string,mixed> $grant
     */
    private function doWarmed(array $grant): string
    {
        $dir = \rtrim((string)\BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm';
        $urls = [];
        foreach ((array)\glob($dir . \DIRECTORY_SEPARATOR . 'warmed-*.jsonl') as $file) {
            $fh = @\fopen((string)$file, 'rb');
            if ($fh === false) {
                continue;
            }
            while (($line = \fgets($fh)) !== false) {
                $line = \trim($line);
                if ($line !== '') {
                    $urls[$line] = true;
                }
            }
            \fclose($fh);
        }

        $times = [];
        try {
            $websiteId = $this->websiteIdByCode((string)($grant['website_code'] ?? ''));
            if ($websiteId >= 0) {
                foreach ($this->sitemapRows($websiteId) as $r) {
                    $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
                    if ($url === '') {
                        continue;
                    }
                    $meta = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_METADATA] ?? '');
                    $decoded = $meta !== '' ? \json_decode($meta, true) : [];
                    $warmedAt = \is_array($decoded) ? (string)($decoded['fpc_warm']['warmed_at'] ?? '') : '';
                    if ($warmedAt !== '') {
                        $times[$url] = $warmedAt;
                    }
                }
            }
        } catch (\Throwable) {
            $times = [];
        }

        return $this->fetchJson([
            'ok' => true,
            'website_code' => (string)($grant['website_code'] ?? ''),
            'count' => \count($urls),
            'urls' => \array_keys($urls),
            'times' => $times,
        ]);
    }

    /**
     * purge：按分类清理本站 FPC 盘叶（带清除水位，shared/L1 同 URL 一并作废）并触发 CDN 清理。
     *
     * @param array<string,mixed> $grant
     */
    private function doPurge(array $grant): string
    {
        $websiteCode = (string)($grant['website_code'] ?? '');
        $websiteId = $this->websiteIdByCode($websiteCode);
        if ($websiteId < 0) {
            return $this->jsonError('website_not_found:' . $websiteCode, 404);
        }
        $category = \strtolower(\trim((string)$this->request->getParam('category', '')));
        $categoryList = [];
        foreach (\explode(',', (string)$this->request->getParam('categories', '')) as $c) {
            $c = \strtolower(\trim($c));
            if ($c !== '') {
                $categoryList[$c] = true;
            }
        }
        if ($category !== '') {
            $categoryList[$category] = true;
        }
        $urls = [];
        foreach ($this->sitemapRows($websiteId) as $r) {
            if ($categoryList !== []) {
                $module = \strtolower((string)($r['module'] ?? ''));
                $entity = \strtolower((string)($r['entity_type'] ?? ''));
                $key = $entity !== '' ? $entity : $module;
                if (!isset($categoryList[$key])) {
                    continue;
                }
            }
            $url = (string)($r[\Weline\Seo\Model\SitemapUrl::schema_fields_URL] ?? '');
            if ($url !== '') {
                $urls[$url] = true;
            }
        }
        if ($urls === []) {
            return $this->jsonError('no_urls_for_category:' . ($categoryList === [] ? 'all' : \implode(',', \array_keys($categoryList))), 409);
        }
        $urls = \array_keys($urls);

        // 1) FPC 盘叶清理（带清除水位，shared/L1 同 URL 一并作废）
        \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::purgeUrls($urls);

        // 2) CDN 边缘清理（凭证未配置时只降级报告，不影响本地清理；cdn=0 跳过）
        $cdnEnabled = (string)$this->request->getParam('cdn', '1') !== '0';
        $cdn = ['ok' => false, 'error' => $cdnEnabled ? 'skipped' : 'disabled'];
        if ($cdnEnabled) {
            try {
                $cdn = (array)ObjectManager::getInstance(\Weline\Cdn\Service\CachePurger::class)
                    ->purgeWebsiteScope($websiteId, $urls);
            } catch (\Throwable $e) {
                $cdn = ['ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $this->fetchJson([
            'ok' => true,
            'category' => $category,
            'categories' => \array_keys($categoryList),
            'purged' => \count($urls),
            'cdn' => $cdn,
        ]);
    }

    /** 站点 code → id；查不到返回 -1（website_id=0 是合法默认站）。 */
    private function websiteIdByCode(string $code): int
    {
        $code = \trim($code);
        if ($code === '') {
            return -1;
        }
        try {
            $website = ObjectManager::getInstance(\Weline\Websites\Model\Website::class);
            $row = $website->reset()
                ->where(\Weline\Websites\Model\Website::schema_fields_CODE, $code)
                ->limit(1)
                ->select()
                ->fetchArray();

            return (int)($row[0][\Weline\Websites\Model\Website::schema_fields_ID] ?? -1);
        } catch (\Throwable) {
            return -1;
        }
    }

    /**
     * push：接收协助方上传的整包（请求体=tar.gz），解到 inbox/{deploy_id} 后导入 staging。
     * 解包后调用 stage()，返回 generation（待 activate）。
     *
     * @param array<string,mixed> $grant
     */
    private function doPush(array $grant): string
    {
        $deployId = \trim((string)$this->request->getParam('deploy_id', ''));
        if ($deployId === '' || \preg_match('/^[A-Za-z0-9._-]{1,64}$/', $deployId) !== 1) {
            return $this->jsonError('deploy_id_invalid', 400);
        }
        $raw = (string)$this->request->getParameterBag()->getRawBody();
        if ($raw === '') {
            $file = $this->request->getFile('package');
            if (\is_array($file) && \is_file((string)($file['tmp_name'] ?? ''))) {
                $raw = (string)\file_get_contents((string)$file['tmp_name']);
            }
        }
        if ($raw === '') {
            return $this->jsonError('package_body_empty', 400);
        }
        // 完整性闸：接收字节数必须等于 Content-Length（长链路下实测出现过截断但请求仍「成功」）。
        $expectedBytes = (int)\trim((string)$this->request->getHeader('Content-Length'));
        if ($expectedBytes > 0 && \strlen($raw) !== $expectedBytes) {
            return $this->jsonError('body_truncated:' . \strlen($raw) . '/' . $expectedBytes, 409);
        }
        // 请求体可为 base64：WLS body_attack_guard 会误杀压缩二进制流里偶然命中的特征串。
        $encoding = \strtolower(\trim((string)$this->request->getHeader('X-FpcWarm-Encoding')));
        if ($encoding === '') {
            $encoding = \strtolower(\trim((string)$this->request->getParam('encoding', '')));
        }
        if ($encoding === 'base64') {
            $decoded = \base64_decode($raw, true);
            if ($decoded === false || $decoded === '') {
                return $this->jsonError('package_body_base64_invalid', 400);
            }
            $raw = $decoded;
        }

        $inbox = \rtrim((string)\BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR
            . 'fpc-warm' . \DIRECTORY_SEPARATOR . 'inbox' . \DIRECTORY_SEPARATOR . $deployId;
        // 并发分片：inbox 按分片号 + 请求唯一后缀隔离，避免并行/迟到的旧请求互相 purge/覆盖。
        $chunk = (string)\preg_replace('/[^0-9]/', '', (string)$this->request->getParam('chunk', ''));
        if ($chunk !== '') {
            $inbox .= '-c' . $chunk;
        }
        $inbox .= '-' . \substr(\sha1($deployId . \microtime(true) . \random_int(1, 999999)), 0, 10);
        // 清空同 deploy_id 的旧目录，避免残留
        if (\is_dir($inbox)) {
            $this->purgeDir($inbox);
        }
        if (!\is_dir($inbox) && !@\mkdir($inbox, 0775, true) && !\is_dir($inbox)) {
            return $this->jsonError('inbox_create_failed', 500);
        }

        $tmp = $inbox . '.tar.gz';
        if (@\file_put_contents($tmp, $raw) === false) {
            return $this->jsonError('inbox_write_failed', 500);
        }
        try {
            $tar = new \PharData($tmp);
            $tar->extractTo($inbox, null, true);
        } catch (\Throwable $e) {
            @\unlink($tmp);

            return $this->jsonError('extract_failed:' . $e->getMessage(), 400);
        }
        @\unlink($tmp);

        // 解包后目录里可能有一层顶层目录，定位含 manifest.json 的目录
        $pkgDir = $this->locatePackageRoot($inbox);
        if ($pkgDir === null) {
            return $this->jsonError('manifest_not_found_after_extract', 400);
        }

        $result = $this->receiver->stage($pkgDir);
        if (empty($result['ok'])) {
            return $this->jsonError((string)($result['reason'] ?? 'stage_failed'), 409);
        }

        return $this->fetchJson([
            'ok' => true,
            'deploy_id' => $deployId,
            'package_dir' => $pkgDir,
            'generation' => (string)($result['generation'] ?? ''),
            'imported' => (int)($result['imported'] ?? 0),
        ]);
    }

    private function locatePackageRoot(string $dir, int $depth = 0): ?string
    {
        if (\is_file($dir . \DIRECTORY_SEPARATOR . 'manifest.json')) {
            return $dir;
        }
        if ($depth >= 3) {
            return null;
        }
        foreach ((array)@\scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $sub = $dir . \DIRECTORY_SEPARATOR . $item;
            if (\is_dir($sub)) {
                $found = $this->locatePackageRoot($sub, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function purgeDir(string $dir): void
    {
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

    /** @param array<string,mixed> $grant */
    private function doComplete(array $grant): string
    {
        $websiteCode = (string)$grant['website_code'];
        $deployId = \trim((string)$this->request->getPost('deploy_id', ''));
        (new FpcWarmPoolGate())->pause($websiteCode, $deployId !== '' ? $deployId : ('http-' . \date('YmdHis')));

        return $this->fetchJson(['ok' => true, 'paused' => true, 'website_code' => $websiteCode]);
    }

    /** @param array<string,mixed> $grant */
    private function doActivate(array $grant): string
    {
        $deployId = \trim((string)$this->request->getPost('deploy_id', ''));
        if ($deployId !== '') {
            // 分片协助：按 deploy 激活（staging 已在多分片中累积）
            $result = $this->receiver->activateDeploy($deployId, [
                'code_commit' => (string)$this->request->getPost('code_commit', ''),
                'theme_build_id' => (string)$this->request->getPost('theme_build_id', ''),
                'website_code' => (string)$grant['website_code'],
                'origin' => (string)$grant['primary_origin'],
                'expected_count' => (int)$this->request->getPost('expected_count', 0),
                'force' => (int)$this->request->getPost('force', 0) === 1,
            ]);
            if (empty($result['ok'])) {
                return $this->jsonError((string)($result['reason'] ?? 'activate_failed'), 409);
            }

            return $this->fetchJson([
                'ok' => true,
                'generation' => (string)($result['generation'] ?? ''),
                'warmed' => (int)($result['warmed'] ?? 0),
                'theme_compile' => (array)($result['theme_compile'] ?? []),
                'cdn_purge' => (array)($result['cdn_purge'] ?? []),
            ]);
        }

        $packageDir = \trim((string)$this->request->getPost('package_dir', ''));
        if ($packageDir === '' || !\is_dir($packageDir)) {
            return $this->jsonError('package_dir_missing', 400);
        }
        $result = $this->receiver->activate($packageDir, [
            'code_commit' => (string)$this->request->getPost('code_commit', ''),
            'theme_build_id' => (string)$this->request->getPost('theme_build_id', ''),
            'website_code' => (string)$grant['website_code'],
            'origin' => (string)$grant['primary_origin'],
        ]);
        if (empty($result['ok'])) {
            return $this->jsonError((string)($result['reason'] ?? 'activate_failed'), 409);
        }

        return $this->fetchJson([
            'ok' => true,
            'generation' => (string)($result['generation'] ?? ''),
            'theme_compile' => (array)($result['theme_compile'] ?? []),
            'cdn_purge' => (array)($result['cdn_purge'] ?? []),
        ]);
    }

    /** @param array<string,mixed> $grant */
    private function doRollback(array $grant): string
    {
        $result = $this->receiver->rollback();
        (new FpcWarmPoolGate())->resume((string)$grant['website_code']);

        return $this->jsonError(
            (string)($result['reason'] ?? 'rollback_failed'),
            409,
            ['ok' => !empty($result['ok'])]
        );
    }

    /** @param array<string,mixed> $grant */
    private function doStatus(array $grant): string
    {
        $websiteCode = (string)$grant['website_code'];
        $gate = new FpcWarmPoolGate();

        return $this->fetchJson([
            'ok' => true,
            'website_code' => $websiteCode,
            'pool_paused' => $gate->isPaused($websiteCode),
            'code_commit' => $this->currentCommit(),
            'theme_build_id' => $this->currentThemeBuildId(),
            'theme_epochs' => FpcWarmThemeEpochSnapshot::current(),
            'static_flat_urls' => $this->originStaticFlatUrls(),
            'static_rand_version' => $this->originStaticRandVersion(),
            'system_env' => $this->originSystemEnv(),
            'system_deploy' => $this->originSystemDeploy(),
            'jobs' => $this->recentJobs(),
        ]);
    }

    /**
     * replication_status：协助方建主从前的只读上报。
     * 只报可从会话级读到的量（binlog/server_id/gtid/版本/库名），
     * 不做任何写操作；需要 root 的 binlog 开启与复制账号由协助方走 ssh 通道完成。
     *
     * @param array<string,mixed> $grant
     */
    private function doReplicationStatus(array $grant): string
    {
        $out = [
            'ok' => true,
            'website_code' => (string)($grant['website_code'] ?? ''),
            'log_bin' => 'unknown',
            'server_id' => 0,
            'gtid_domain_id' => 0,
            'binlog_format' => '',
            'version' => '',
            'db_name' => '',
            'db_prefix' => 'w_',
            'mysql_port' => 3306,
        ];
        try {
            $master = (array)\Weline\Framework\App\Env::get('db.master', []);
            $out['db_name'] = (string)($master['database'] ?? '');
            $out['db_prefix'] = (string)($master['prefix'] ?? 'w_');
            $port = (int)($master['hostport'] ?? 3306);
            $out['mysql_port'] = $port > 0 ? $port : 3306;
            if ($out['db_name'] === '') {
                return $this->fetchJson($out + ['ok' => false, 'error' => 'db_name_missing']);
            }
            mysqli_report(\MYSQLI_REPORT_OFF);
            $mysqli = @new \mysqli(
                (string)($master['hostname'] ?? '127.0.0.1'),
                (string)($master['username'] ?? ''),
                (string)($master['password'] ?? ''),
                $out['db_name'],
                $port
            );
            if ($mysqli->connect_errno !== 0) {
                return $this->fetchJson($out + ['ok' => false, 'error' => 'db_connect_failed:' . $mysqli->connect_error]);
            }
            $res = $mysqli->query(
                'SELECT @@global.log_bin AS log_bin, @@global.server_id AS server_id,'
                . ' @@global.gtid_domain_id AS gtid_domain_id, @@global.binlog_format AS binlog_format,'
                . ' VERSION() AS version'
            );
            $row = $res ? $res->fetch_assoc() : null;
            $mysqli->close();
            if (!\is_array($row)) {
                return $this->fetchJson($out + ['ok' => false, 'error' => 'vars_query_failed']);
            }
            $out['log_bin'] = (string)$row['log_bin'];
            $out['server_id'] = (int)$row['server_id'];
            $out['gtid_domain_id'] = (int)$row['gtid_domain_id'];
            $out['binlog_format'] = (string)$row['binlog_format'];
            $out['version'] = (string)$row['version'];
        } catch (\Throwable $e) {
            return $this->fetchJson($out + ['ok' => false, 'error' => 'exception:' . $e->getMessage()]);
        }

        return $this->fetchJson($out);
    }

    private function bearerToken(): string
    {
        $auth = \trim((string)$this->request->getHeader('Authorization'));
        if (\stripos($auth, 'Bearer ') === 0) {
            return \trim(\substr($auth, 7));
        }
        $direct = \trim((string)$this->request->getHeader('X-FpcWarm-Token'));
        if ($direct !== '') {
            return $direct;
        }

        return \trim((string)$this->request->getParam('token', ''));
    }

    private function currentCommit(): string
    {
        try {
            $svc = ObjectManager::getInstance(\Weline\Deploy\Service\DeployGitMetadataService::class);

            return (string)$svc->getShortCommit();
        } catch (\Throwable) {
            return '';
        }
    }

    private function currentThemeBuildId(): string
    {
        try {
            return (string)\Weline\Framework\Deploy\StaticBuildId::current();
        } catch (\Throwable) {
            return '';
        }
    }

    private function originStaticFlatUrls(): bool
    {
        try {
            return (bool)\Weline\Framework\App\Env::dev('static_flat_urls', false);
        } catch (\Throwable) {
            return false;
        }
    }

    private function originStaticRandVersion(): bool
    {
        try {
            return (bool)\Weline\Framework\App\Env::dev('static_rand_version', false);
        } catch (\Throwable) {
            return false;
        }
    }

    private function originSystemEnv(): string
    {
        try {
            return \trim((string)\Weline\Framework\App\Env::system('env', 'prod'));
        } catch (\Throwable) {
            return 'prod';
        }
    }

    private function originSystemDeploy(): string
    {
        try {
            $deploy = \trim((string)\Weline\Framework\App\Env::system('deploy', 'prod'));

            return $deploy !== '' ? $deploy : 'prod';
        } catch (\Throwable) {
            return 'prod';
        }
    }

    /** @return list<array<string,mixed>> */
    private function recentJobs(): array
    {
        try {
            /** @var FpcWarmJob $job */
            $job = ObjectManager::getInstance(FpcWarmJob::class);
            $rows = $job->reset()->order(FpcWarmJob::schema_fields_ID, 'DESC')->limit(5)->select()->fetchArray();
            $out = [];
            foreach ((array)$rows as $r) {
                $out[] = [
                    'deploy_id' => (string)($r[FpcWarmJob::schema_fields_DEPLOY_ID] ?? ''),
                    'status' => (string)($r[FpcWarmJob::schema_fields_STATUS] ?? ''),
                    'total' => (int)($r[FpcWarmJob::schema_fields_TOTAL] ?? 0),
                    'rendered' => (int)($r[FpcWarmJob::schema_fields_RENDERED] ?? 0),
                    'pushed' => (int)($r[FpcWarmJob::schema_fields_PUSHED] ?? 0),
                    'failed' => (int)($r[FpcWarmJob::schema_fields_FAILED] ?? 0),
                ];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** 带状态码的 JSON 响应（fetchJson 只接受 payload，状态码在此处落）。 */
    private function jsonError(string $error, int $status, array $extra = []): string
    {
        return $this->fetchJsonStatus(['ok' => false, 'error' => $error] + $extra, $status);
    }

    /**
     * WLS 下原生 http_response_code 不会进入框架 Response，必须把状态写进 Response::json。
     *
     * @param array<string,mixed> $data
     */
    private function fetchJsonStatus(array $data, int $status): string
    {
        $response = \Weline\Framework\Http\Response::json($data, $status);
        $context = \Weline\Framework\Context::getCurrent();
        if ($context !== null && $context->get('meta.type') === 'request') {
            if (\Weline\Framework\Runtime\Runtime::isPersistent()) {
                if (\Weline\Framework\Runtime\FiberOutputBuffer::hasActiveCapture()) {
                    \Weline\Framework\Runtime\FiberOutputBuffer::resetCurrent();
                }
            } elseif (\ob_get_level() > 0 && \ob_get_length() > 0) {
                \ob_clean();
            }
            throw new \Weline\Framework\Http\ResponseTerminateException($response);
        }

        return $response->getBody();
    }
}
