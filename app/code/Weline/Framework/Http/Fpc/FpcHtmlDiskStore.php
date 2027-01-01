<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Fpc;

use Weline\Framework\App\Env;
use Weline\Framework\Http\ContentEncodingNegotiator;

/**
 * Generation-pointer FPC cold disk.
 *
 * Layout:
 *   generated/html/live → generations/{gen}/          （当前世代，读口只认它）
 *   generated/html/previous → generations/{prev}/   (rollback)
 *   过期世代最多再留 3 个目录；超过 7 天的由 FpcGenerationGc 删除
 *   generated/html/generations/{gen}/{host}/pg/{pageGen}/…/index.html[.br]
 *   …/{host}/pg/{token}/…  请求带 w_pg={16hex} 时只读这一代；没带才跟 pg/current
 *   其它 pageGen 目录留着，世代不符不删、也不拿来冒充这一代
 *   …/{path}/~q/{sha1(canonical_query)}/index.html[.br]  — Extra query_keys HTML
 *   …/{path}/~q/{sha1}/index.bq.br                         — same-identity BinQuery wire
 *
 * When brotli bytes are supplied (or plaintext is published and brotli_compress
 * is available), `.br` is the on-disk authority (Nginx edge serves
 * `index.html.br` / `index.bq.br`); plaintext `index.html` is not written.
 * Without the brotli extension, publish fail-closes (returns false) — never
 * silently leave plaintext-only leaves as long-term html-disk authority.
 *
 * Path-only leaf = host+path (query empty). Allowlisted canonical query URIs
 * (Coordinator-normalized) get a sibling `~q/{sha1}` directory — never overwrite the
 * path-only leaf. Edge njs + try_files may serve HTML/BQ leaves by sha; publishBq
 * must recompute identity server-side (never trust client sha). Whole-tree
 * invalidate rotates to a new empty generation; URL purge unlinks leaves in the
 * write target (including index.bq.br).
 */
final class FpcHtmlDiskStore
{
    public const LIVE_NAME = 'live';
    public const PREVIOUS_NAME = 'previous';
    public const PREVIOUS2_NAME = 'previous2';
    public const GENERATIONS_DIR = 'generations';
    public const STAGING_ID_FILE = '.staging-gen';

    /** Directory segment under a path leaf for Extra query_keys variants. */
    public const QUERY_VARIANT_SEGMENT = '~q';

    /** BinQuery wire leaf basename (brotli authority: index.bq.br). */
    public const BQ_BASENAME = 'index.bq';

    /** Live + previous + previous2 symlink chain. Expired dirs beyond this are not the current generation. */
    public const RETAIN_GENERATIONS = 3;

    /** Expired generation directories kept after rotate (previous/previous2 count as two). */
    public const RETAIN_EXPIRED_GENERATIONS = 3;

    /** Cron deletes FPC generation dirs and cache files older than this many days. */
    public const GENERATION_MAX_AGE_DAYS = 7;

    /**
     * Per-host page-generation slot under the disk generation.
     * A request with `w_pg={16hex}` reads only `pg/{token}`. No `w_pg` follows
     * `pg/current`. A named generation with no leaf is a miss (process builds
     * the server's current generation). Other token dirs stay for that request.
     */
    public const PAGE_GEN_DIR = 'pg';

    public const PAGE_GEN_CURRENT = 'current';

    /** Query the browser adds so Nginx and WLS select this generation's FPC. */
    public const PAGE_GEN_QUERY = 'w_pg';

    /**
     * 客户端携带 Cookie（JS/Nginx/PHP 三方同名）：点击「更新到最新版本」落盘后，
     * 后续无 w_pg 的请求按此 Cookie 选页桶，直到服务端刷新为当前 token。
     */
    public const PAGE_GEN_COOKIE = 'weline_page_gen';

    /**
     * 粗判是否为错误文档（404 / not_found 布局 / 维护页）。
     * 只看文档头尾片段，避免整页扫描。
     */
    private static function looksLikeErrorDocument(string $html): bool
    {
        $head = \substr($html, 0, 4096);
        if (\str_contains($head, 'data-layout="not_found"')
            || \str_contains($head, 'data-page-type="not_found"')
            || \str_contains($head, 'X-Weline-Error-Page')
        ) {
            return true;
        }
        // 维护页是另一条权威（pub/errors/maintenance），同样不进 FPC。
        return \str_contains($head, 'data-weline-maintenance="1"');
    }

    public static function root(): string
    {
        return \rtrim((string)Env::GENERATED_DIR, '\\/') . \DIRECTORY_SEPARATOR . 'html';
    }

    /**
     * Nginx / readers follow this directory (symlink into generations/{gen}).
     */
    public static function liveRoot(): string
    {
        self::ensureLiveGeneration();

        return self::root() . \DIRECTORY_SEPARATOR . self::LIVE_NAME;
    }

    public static function generationsRoot(): string
    {
        return self::root() . \DIRECTORY_SEPARATOR . self::GENERATIONS_DIR;
    }

    public static function currentGenerationId(): string
    {
        self::ensureLiveGeneration();

        return self::readSymlinkGenerationId(self::LIVE_NAME) ?? '';
    }

    public static function previousGenerationId(): ?string
    {
        self::ensureLiveGeneration();

        return self::readSymlinkGenerationId(self::PREVIOUS_NAME);
    }

    public static function previous2GenerationId(): ?string
    {
        self::ensureLiveGeneration();

        return self::readSymlinkGenerationId(self::PREVIOUS2_NAME);
    }

    /**
     * @return array{host:string,path:string}|null
     */
    public static function resolveHostPath(string $urlOrPath): ?array
    {
        $raw = \trim($urlOrPath);
        if ($raw === '') {
            return null;
        }
        $host = '';
        $path = '/';
        if (\preg_match('#^https?://#i', $raw) === 1) {
            $parts = \parse_url($raw);
            if (!\is_array($parts)) {
                return null;
            }
            $scheme = \strtolower((string)($parts['scheme'] ?? ''));
            $host = \strtolower((string)($parts['host'] ?? ''));
            if ($host === '') {
                return null;
            }
            $port = isset($parts['port']) ? (int)$parts['port'] : 0;
            if ($port > 0) {
                $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0);
                if ($defaultPort === 0 || $port !== $defaultPort) {
                    $host .= ':' . $port;
                }
            }
            $path = self::normalizePath((string)($parts['path'] ?? '/'));
            // Empty query → path-only leaf. Non-empty query (caller must pass
            // Coordinator-canonical allowlisted query) → …/~q/{sha1}/ leaf.
            $query = (string)($parts['query'] ?? '');
            if ($query !== '') {
                $path = ($path === '/' ? '' : $path)
                    . '/' . self::QUERY_VARIANT_SEGMENT
                    . '/' . \sha1($query);
            }
        } else {
            return null;
        }

        return ['host' => $host, 'path' => $path];
    }

    public static function pageDirectory(string $urlOrPath): ?string
    {
        $resolved = self::resolveHostPath($urlOrPath);
        if ($resolved === null) {
            return null;
        }
        $rel = self::relativePageDir($resolved['host'], $resolved['path']);
        if ($rel === null) {
            return null;
        }
        $base = self::writeBaseRoot();
        // 2026-11-01（D11 契约）：页桶指针 `pg/current` 的唯一写入权归发布流程。
        // 请求期只读：仅当 `pg/current` 缺失时初始化一次，已存在绝不覆盖。
        // 否则仍在渲染的旧 worker 会把指针拉回自己的 token（A-B-A 抖动），
        // 前端拿到的 token 与实际桶错配 → HTML 与静态资源不一致。
        //
        // 2027-01-01（流式预热）：预热导入期可把写路径**钉在 current 指向的页桶**上，
        // 这样每片叶落盘即被 Nginx 直出（不需要重指 `pg/current`，也不会造成
        // 「未推到的页全部 miss 打 PHP」）。指针本身不动，故上面的 D11 契约不变。
        $forcedSlot = self::$forcedWriteSlot;
        $token = $forcedSlot ?? self::pageGenerationToken();
        if ($forcedSlot === null && !self::currentPageGenExists($base, $resolved['host'])) {
            self::pointHostSlot($base, $resolved['host'], $token);
        }
        $slotted = self::withPageGenSlot($rel, $token);
        if ($slotted === null) {
            return null;
        }

        return $base . \DIRECTORY_SEPARATOR . $slotted;
    }

    /** `pg/current` 是否已存在（请求期写入前的唯一判据）。 */
    private static function currentPageGenExists(string $base, string $host): bool
    {
        $link = $base . \DIRECTORY_SEPARATOR . $host . \DIRECTORY_SEPARATOR
            . self::PAGE_GEN_DIR . \DIRECTORY_SEPARATOR . self::PAGE_GEN_CURRENT;

        return \is_link($link) || \file_exists($link);
    }

    public static function htmlPath(string $urlOrPath): ?string
    {
        $dir = self::pageDirectory($urlOrPath);
        if ($dir === null) {
            return null;
        }

        return $dir . \DIRECTORY_SEPARATOR . 'index.html';
    }

    public static function brotliPath(string $urlOrPath): ?string
    {
        $html = self::htmlPath($urlOrPath);
        if ($html === null) {
            return null;
        }

        return $html . '.br';
    }

    /**
     * Plaintext BinQuery wire path (rarely written; prefer .br via publishBq).
     */
    public static function bqPath(string $urlOrPath): ?string
    {
        $dir = self::pageDirectory($urlOrPath);
        if ($dir === null) {
            return null;
        }

        return $dir . \DIRECTORY_SEPARATOR . self::BQ_BASENAME;
    }

    public static function bqBrotliPath(string $urlOrPath): ?string
    {
        $bq = self::bqPath($urlOrPath);
        if ($bq === null) {
            return null;
        }

        return $bq . '.br';
    }

    /**
     * Publish BinQuery wire for the same identity as HTML ~q leaf.
     * $canonicalStorefrontUri MUST already carry Coordinator-canonical query
     * (server-recomputed). Does not accept a client-supplied sha segment.
     */
    public static function publishBq(string $canonicalStorefrontUri, string $wirePlain = '', string $brotli = ''): bool
    {
        $bqPath = self::bqPath($canonicalStorefrontUri);
        if ($bqPath === null) {
            return false;
        }
        if ($wirePlain === '' && $brotli === '') {
            return false;
        }
        $dir = \dirname($bqPath);
        if (!self::ensureDirectory($dir)) {
            return false;
        }
        $brPath = $bqPath . '.br';
        if ($brotli === '' && $wirePlain !== '' && ContentEncodingNegotiator::brotliAvailable()) {
            $compressed = ContentEncodingNegotiator::encode(
                $wirePlain,
                ContentEncodingNegotiator::ENCODING_BROTLI,
            );
            if (\is_string($compressed) && $compressed !== '') {
                $brotli = $compressed;
            }
        }
        if ($brotli !== '') {
            if (!self::writeAtomic($brPath, $brotli)) {
                return false;
            }
            @\unlink($bqPath);

            return true;
        }
        if (\function_exists('w_log_warning')) {
            \w_log_warning(
                '[FpcHtmlDiskStore] publishBq refused: brotli bytes unavailable; refusing plaintext-only BQ leaf'
            );
        }

        return false;
    }

    /**
     * @return array{body:string,encoding:?string,path:string}|null
     */
    public static function readBq(string $fullUri, string $acceptEncoding = ''): ?array
    {
        unset($acceptEncoding);
        $resolved = self::resolveHostPath($fullUri);
        if ($resolved === null) {
            return null;
        }
        $rel = self::relativePageDir($resolved['host'], $resolved['path']);
        if ($rel === null) {
            return null;
        }
        $slotted = self::withPageGenSlot($rel, self::PAGE_GEN_CURRENT);
        if ($slotted === null) {
            return null;
        }

        return self::readBqRelative($resolved['host'], $slotted);
    }

    /**
     * Read BinQuery leaf by host + page-relative path already including ~q/{sha}.
     * Used by query-bin/~fpc short path (WLS miss fallback; Nginx uses try_files).
     *
     * @return array{body:string,encoding:?string,path:string}|null
     */
    public static function readBqByStorefrontRel(string $host, string $storefrontRel, string $sha): ?array
    {
        $host = \strtolower(\trim($host));
        $storefrontRel = \trim($storefrontRel, '/');
        $sha = \strtolower(\trim($sha));
        if ($host === '' || $storefrontRel === '' || \preg_match('/^[a-f0-9]{40}$/D', $sha) !== 1) {
            return null;
        }
        if (\str_contains($storefrontRel, '..')) {
            return null;
        }
        $pageRel = $storefrontRel . '/' . self::QUERY_VARIANT_SEGMENT . '/' . $sha;
        $rel = self::relativePageDir($host, '/' . $pageRel);
        if ($rel === null) {
            return null;
        }
        $slotted = self::withPageGenSlot($rel, self::PAGE_GEN_CURRENT);
        if ($slotted === null) {
            return null;
        }

        return self::readBqRelative($host, $slotted);
    }

    /**
     * @return array{body:string,encoding:?string,path:string}|null
     */
    private static function readBqRelative(string $host, string $rel): ?array
    {
        unset($host);
        $bqPath = self::liveRoot() . \DIRECTORY_SEPARATOR . $rel . \DIRECTORY_SEPARATOR . self::BQ_BASENAME;
        $brPath = $bqPath . '.br';
        if (\is_file($brPath)) {
            $raw = @\file_get_contents($brPath);
            if (\is_string($raw) && $raw !== '') {
                return ['body' => $raw, 'encoding' => 'br', 'path' => $brPath];
            }
        }
        if (!\is_file($bqPath)) {
            return null;
        }
        $raw = @\file_get_contents($bqPath);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }

        return ['body' => $raw, 'encoding' => null, 'path' => $bqPath];
    }

    /**
     * Shared / hydrate pointer: always the live logical path (…/html/live/…).
     * Never realpath into generations/{id}; never staging write-base paths.
     */
    public static function logicalLiveBodyPath(string $urlOrPath, bool $brotli = false): ?string
    {
        $resolved = self::resolveHostPath($urlOrPath);
        if ($resolved === null) {
            return null;
        }
        $rel = self::relativePageDir($resolved['host'], $resolved['path']);
        if ($rel === null) {
            return null;
        }
        $slotted = self::withPageGenSlot($rel, self::PAGE_GEN_CURRENT);
        if ($slotted === null) {
            return null;
        }
        self::ensureLiveGeneration();
        $html = self::root()
            . \DIRECTORY_SEPARATOR . self::LIVE_NAME
            . \DIRECTORY_SEPARATOR . $slotted
            . \DIRECTORY_SEPARATOR . 'index.html';

        return $brotli ? ($html . '.br') : $html;
    }

    /**
     * live 当前页桶里是否存在该 URL 的叶（br 或 plaintext 任一即可）。
     * 只做两次 stat，不做目录创建/指针修正——可放在请求热路径。
     */
    public static function logicalLiveLeafExists(string $urlOrPath): bool
    {
        $br = self::logicalLiveBodyPath($urlOrPath, true);
        if ($br === null) {
            return false;
        }

        return \is_file($br) || \is_file(\substr($br, 0, -\strlen('.br')));
    }

    /**
     * @param int|null $ttlSeconds 该叶的内容有效期（秒）；null/0 = 不按 TTL 过期（persist-until-purge）。
     *        写入 `.ok` sidecar v3 第四段，供读侧 TTL 闸与 `fpc:leaf-ttl-gc` 驱逐使用。
     */
    public static function publish(string $fullUri, string $html, string $brotli = '', ?int $ttlSeconds = null): bool
    {
        $htmlPath = self::htmlPath($fullUri);
        if ($htmlPath === null) {
            return false;
        }
        if ($html === '' && $brotli === '') {
            return false;
        }
        // 404 / 错误页绝不能落 FPC：一旦落盘，边缘会把它当成正常叶长期命中，
        // 即使源站修复了也会一直 404（实测首页被缓存后只能手动清叶才恢复）。
        // 只有成功文档（200）允许发布；调用方传的是已渲染正文，这里做最后一道闸。
        if ($html !== '' && self::looksLikeErrorDocument($html)) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[FpcHtmlDiskStore] publish refused: error document (404/not_found layout) for ' . $fullUri);
            }

            return false;
        }
        // 集中修复：烘焙前把裸 /static/ 资产 URL 统一加构建代次（覆盖设计主题硬编码）。
        // 改写后原 brotli 不再对应正文，丢弃并交由下方按需重新压缩。
        if ($html === '' && $brotli !== '' && \function_exists('brotli_uncompress')) {
            $decodedBr = @\brotli_uncompress($brotli);
            if (\is_string($decodedBr) && $decodedBr !== '') {
                $rewrittenBr = \Weline\Framework\Deploy\StaticAssetHtmlRewriter::rewrite($decodedBr);
                if ($rewrittenBr !== $decodedBr) {
                    $html = $rewrittenBr;
                    $brotli = '';
                }
            }
        } elseif ($html !== '' && (\str_contains($html, '/static/') || \str_contains($html, \Weline\Framework\Deploy\StaticAssetHtmlRewriter::PAIR_PLACEHOLDER) || \str_contains($html, \Weline\Framework\Deploy\StaticAssetHtmlRewriter::DEPLOY_PLACEHOLDER))) {
            $rewrittenHtml = \Weline\Framework\Deploy\StaticAssetHtmlRewriter::rewrite($html);
            if ($rewrittenHtml !== $html) {
                $html = $rewrittenHtml;
                $brotli = '';
            }
        }
        $plainForLocale = $html;
        if ($plainForLocale === '' && $brotli !== '' && \function_exists('brotli_uncompress')) {
            $decoded = @\brotli_uncompress($brotli);
            if (\is_string($decoded) && $decoded !== '') {
                $plainForLocale = $decoded;
            }
        }
        if ($plainForLocale !== '' && !\Weline\Framework\View\Helper\HtmlCacheAdmission::admitDocument($plainForLocale)) {
            if (\function_exists('w_log_error')) {
                \w_log_error(
                    '[FpcHtmlDiskStore] publish refused: incomplete document ('
                    . \Weline\Framework\View\Helper\HtmlCacheAdmission::documentIntegrityIssue($plainForLocale)
                    . '), bytes=' . \strlen($plainForLocale) . ' for ' . $fullUri
                );
            }

            return false;
        }
        if ($plainForLocale !== ''
            && !\Weline\Framework\View\Helper\HtmlCacheAdmission::admitPathLocale($plainForLocale, $fullUri)
        ) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning(
                    '[FpcHtmlDiskStore] publish refused: path locale mismatches body language; '
                    . 'refusing poisoned html-disk leaf for ' . $fullUri
                );
            }

            return false;
        }
        if ($plainForLocale !== ''
            && !\Weline\Framework\View\Helper\HtmlCacheAdmission::admitHost($plainForLocale, $fullUri)
        ) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning(
                    '[FpcHtmlDiskStore] publish refused: canonical host mismatches URL host; '
                    . 'refusing cross-host html-disk leaf for ' . $fullUri
                );
            }

            return false;
        }
        $dir = \dirname($htmlPath);
        if (!self::ensureDirectory($dir)) {
            return false;
        }
        $brPath = $htmlPath . '.br';
        // Brotli authority: write only .br and drop plaintext so edge/disk stay single-leaf.
        // Nginx try_files only serves index.html.br — auto-compress plaintext when possible.
        if ($brotli === '' && $html !== '' && ContentEncodingNegotiator::brotliAvailable()) {
            $compressed = ContentEncodingNegotiator::encode(
                $html,
                ContentEncodingNegotiator::ENCODING_BROTLI,
            );
            if (\is_string($compressed) && $compressed !== '') {
                $brotli = $compressed;
            }
        }
        if ($brotli !== '') {
            if (!self::writeAtomic($brPath, $brotli)) {
                return false;
            }
            @\unlink($htmlPath);
            // Completeness marker: proves this leaf was published from a finished document
            // (see HtmlCacheAdmission::admitDocument). Leaves without it are self-healed
            // (purged) on next read instead of being served head-only forever.
            // D-FW-41-B：sidecar 升 v2 追加发布时间戳（purge 水位比对用）；
            // v1 旧叶解析出 0=无戳——水位判据下永不误判作废，自然淘汰。
            // 2027-01-01（按 URL 流式世代切换）：升 v3 追加内容 TTL（秒，0=不过期），
            // 让「TTL 到期即重新生成」不再依赖策略在请求期可解析——GC 与读侧
            // 都只靠 sidecar 就能判定该叶是否还新鲜。
            self::writeAtomic(
                $htmlPath . '.ok',
                'v3:' . \strlen($plainForLocale) . ':' . \crc32($plainForLocale) . ':' . \time()
                . ':' . \max(0, (int)$ttlSeconds)
            );
            // 新叶已完整落盘（.ok 已写）：同一 URL 在旧页桶/旧世代里的叶到此没有任何价值——
            // 留着只会让跨代新鲜读命中旧内容，或在页桶回退时复活。这就是
            // 「推了谁就用谁，旧的删掉」的落地点（渲染发布与预热导入共用此收口）。
            if ((bool)Env::get('wls.performance.fpc_supersede_purge', true)
                && self::stagingGenerationId() === null
            ) {
                // 只保刚落新叶的那个页桶（流式预热锁定页桶时以锁定值为准），其它页桶/世代的同 URL 叶全删。
                self::purgeSupersededLeaves(
                    $fullUri,
                    self::$forcedWriteSlot ?? self::pageGenerationToken()
                );
            }

            return true;
        }
        // Fail-closed: missing brotli (or compress failure) must not publish plaintext
        // as html-disk authority — Nginx only recognizes index.html.br.
        if (\function_exists('w_log_warning')) {
            \w_log_warning(
                '[FpcHtmlDiskStore] publish refused: brotli bytes unavailable (ext missing or compress failed); '
                . 'refusing plaintext-only html-disk leaf'
            );
        }

        return false;
    }

    /**
     * @return array{body:string,encoding:?string,path:string}|null
     */
    public static function read(string $fullUri, string $acceptEncoding = '', ?string $pageGenToken = null, ?int $ttlSeconds = null): ?array
    {
        // Readers always follow live (promoted) tree — not an in-flight staging gen.
        // $acceptEncoding is retained for call-site compatibility; .br is returned
        // whenever present so WLS can decode for identity/gzip clients.
        unset($acceptEncoding);
        $requested = self::requestedPageGeneration($fullUri);
        if ($pageGenToken === null && $requested['present']) {
            $pageGenToken = $requested['token'];
        }
        if ($pageGenToken !== null && !self::isPageGenerationSlotToken($pageGenToken)) {
            return null;
        }
        $fullUri = self::stripPageGenerationQuery($fullUri);
        $resolved = self::resolveHostPath($fullUri);
        if ($resolved === null) {
            return null;
        }
        $rel = self::relativePageDir($resolved['host'], $resolved['path']);
        if ($rel === null) {
            return null;
        }
        $slotted = self::withPageGenSlot($rel, $pageGenToken ?? self::PAGE_GEN_CURRENT);
        if ($slotted === null) {
            return null;
        }
        $htmlPath = self::liveRoot() . \DIRECTORY_SEPARATOR . $slotted . \DIRECTORY_SEPARATOR . 'index.html';
        $brPath = $htmlPath . '.br';
        // 内容 TTL 闸（按 URL 流式世代切换）：叶自身声明的有效期已过 → 自医删除并 miss，
        // 让源站按当前策略重新渲染并落新叶。过期叶不参与任何降级读取。
        // 放在 br/plain 分支之前：plaintext-only 叶同样受 TTL 约束。
        if ($ttlSeconds !== null && $ttlSeconds > 0
            && \is_file($htmlPath . '.ok')
            && !self::leafIsFresh($htmlPath . '.ok', $ttlSeconds)
        ) {
            @\unlink($brPath);
            @\unlink($htmlPath . '.ok');
            @\unlink($htmlPath);
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[FpcHtmlDiskStore] purged expired leaf (past content TTL) for ' . $fullUri);
            }

            return null;
        }
        if (\is_file($brPath)) {
            // Self-heal: a leaf without the completeness marker predates the document gate
            // (or came from a render that died mid-head). Drop it and miss so the page is
            // re-rendered instead of serving a 200 with no <body>.
            if (!\is_file($htmlPath . '.ok')) {
                @\unlink($brPath);
                if (\function_exists('w_log_warning')) {
                    \w_log_warning('[FpcHtmlDiskStore] purged unmarked leaf (no completeness marker) for ' . $fullUri);
                }

                return null;
            }
            // D-FW-41-B 水位闸：叶发布时间早于 purge 水位=已作废内容，自医删除并 miss。
            if (FpcPurgeWatermark::isInvalidated($fullUri, self::sidecarPublishedAt($htmlPath . '.ok'))) {
                @\unlink($brPath);
                @\unlink($htmlPath . '.ok');
                if (\function_exists('w_log_warning')) {
                    \w_log_warning('[FpcHtmlDiskStore] purged watermarked leaf (predates purge watermark) for ' . $fullUri);
                }

                return null;
            }
            // 内容 TTL 闸已在 br/plain 分支前统一执行（见上）。
            $raw = @\file_get_contents($brPath);
            if (\is_string($raw) && $raw !== '') {
                return ['body' => $raw, 'encoding' => 'br', 'path' => $brPath];
            }
        }
        if (!\is_file($htmlPath)) {
            return null;
        }
        $raw = @\file_get_contents($htmlPath);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitDocument($raw)) {
            @\unlink($htmlPath);
            @\unlink($htmlPath . '.ok');

            return null;
        }

        return ['body' => $raw, 'encoding' => null, 'path' => $htmlPath];
    }

    /**
     * 跨代陈旧叶读取（A1 全页面 soft-serve）：在 live 的非 current slot 与
     * previous/previous2 部署代中找该 URL 最近一次发布的完整叶。
     *
     * 用途：重建争用期给 follower 兜底（消灭用户可见 503），而非精确读取——
     * 与 read() 的差异：
     * 1. 绝不删除任何东西（非自愈路径），不完整叶（无 .ok 标记）一律跳过；
     * 2. live 树的 current slot 明确排除——它已由 read()/nginx 先行覆盖，
     *    扫到它只会重复一次必然 miss 的查找；
     * 3. 显式 w_pg 探针返回 null：代探针要的是精确真相，跨代服务是在说谎。
     *
     * 成本有界：每棵树最多扫 4 个 slot（mtime 新→旧），首个完整叶即返回。
     *
     * @return array{body:string,encoding:?string,path:string}|null
     */
    public static function readPreviousGenerationLeaf(string $fullUri): ?array
    {
        if (self::requestedPageGeneration($fullUri)['present']) {
            return null;
        }
        $stripped = self::stripPageGenerationQuery($fullUri);
        $resolved = self::resolveHostPath($stripped);
        if ($resolved === null) {
            return null;
        }
        $host = $resolved['host'];
        $rel = self::relativePageDir($host, $resolved['path']);
        if ($rel === null) {
            return null;
        }

        // live 树：非 current slot（页代 rotation 前的发布仍物理保留）。
        $hit = self::scanPreviousGenerationSlotLeaf(self::liveRoot(), $host, $rel, true, $stripped);
        if ($hit !== null) {
            return $hit;
        }
        // 部署代树：rotation 前的整代保留叶（fpc:clear --all 自我 DoS 场景的唯一兜底）。
        foreach ([self::PREVIOUS_NAME, self::PREVIOUS2_NAME] as $linkName) {
            $genId = self::readSymlinkGenerationId($linkName);
            if ($genId === null || !self::isSafeGenerationId($genId)) {
                continue;
            }
            $genBase = self::generationsRoot() . \DIRECTORY_SEPARATOR . $genId;
            if (!\is_dir($genBase)) {
                continue;
            }
            $hit = self::scanPreviousGenerationSlotLeaf($genBase, $host, $rel, false, $stripped);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * 在单个树基（live 或某部署代）内扫描该 host 的页代 slot，找完整叶。
     * `$skipCurrentSlot` 仅对 live 树为 true（current 已先行覆盖）。
     *
     * @return array{body:string,encoding:?string,path:string}|null
     */
    private static function scanPreviousGenerationSlotLeaf(
        string $generationBase,
        string $host,
        string $rel,
        bool $skipCurrentSlot,
        string $watermarkUrl = '',
        int $requireFreshTtl = 0,
        ?string &$slotOut = null,
    ): ?array {
        $pgDir = $generationBase . \DIRECTORY_SEPARATOR . $host . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR;
        if (!\is_dir($pgDir)) {
            return null;
        }
        $currentTarget = '';
        if ($skipCurrentSlot) {
            $currentLink = $pgDir . \DIRECTORY_SEPARATOR . self::PAGE_GEN_CURRENT;
            if (\is_link($currentLink)) {
                $currentTarget = \strtolower(\trim((string)@\readlink($currentLink)));
            }
        }
        $items = @\scandir($pgDir);
        if (!\is_array($items)) {
            return null;
        }
        $slots = [];
        foreach ($items as $name) {
            if (!self::isPageGenerationSlotToken($name)) {
                continue;
            }
            if ($currentTarget !== '' && $name === $currentTarget) {
                continue;
            }
            $dir = $pgDir . \DIRECTORY_SEPARATOR . $name;
            if (!\is_dir($dir) || \is_link($dir)) {
                continue;
            }
            $mtime = @\filemtime($dir);
            $slots[$name] = \is_int($mtime) ? $mtime : 0;
        }
        if ($slots === []) {
            return null;
        }
        \arsort($slots);
        // rel 首段是 host 本身；slot 插入 host 之后（与 withPageGenSlot 同构）。
        $rest = \explode(\DIRECTORY_SEPARATOR, $rel);
        \array_shift($rest);
        $restRel = \implode(\DIRECTORY_SEPARATOR, $rest);
        $checked = 0;
        foreach ($slots as $slot => $mtime) {
            if (++$checked > 4) {
                break;
            }
            unset($mtime);
            $leafDir = $pgDir . \DIRECTORY_SEPARATOR . $slot
                . ($restRel === '' ? '' : \DIRECTORY_SEPARATOR . $restRel);
            if ($requireFreshTtl > 0
                && !self::leafIsFresh($leafDir . \DIRECTORY_SEPARATOR . 'index.html.ok', $requireFreshTtl)
            ) {
                continue;
            }
            $hit = self::readCompletedLeafAt($leafDir, $watermarkUrl);
            if ($hit !== null) {
                $slotOut = $slot;

                return $hit;
            }
        }

        return null;
    }

    /**
     * 解析 .ok sidecar 发布时间戳：v2=len:crc:published_at 取第四段；
     * v1（或无戳/损坏）返回 0——水位判据下 0=永不误判作废，旧叶自然淘汰。
     */
    /**
     * 解析 .ok sidecar 发布时间戳：v2/v3=len:crc:published_at[:ttl] 取第四段；
     * v1（或无戳/损坏）返回 0——水位判据下 0=永不误判作废，旧叶自然淘汰。
     */
    private static function sidecarPublishedAt(string $okPath): int
    {
        $raw = @\file_get_contents($okPath);
        if (!\is_string($raw) || $raw === '') {
            return 0;
        }
        $parts = \explode(':', \trim($raw));
        if (($parts[0] ?? '') !== 'v2' && ($parts[0] ?? '') !== 'v3') {
            return 0;
        }

        return \is_numeric($parts[3] ?? null) ? (int)$parts[3] : 0;
    }

    /**
     * 非破坏性完整叶读取：只在 .ok 完整性标记存在时才返回内容，绝不删除。
     * （跨代扫描不得执行 read() 的自愈 unlink——旧代叶的去留归 rotation GC。）
     *
     * @return array{body:string,encoding:?string,path:string}|null
     */
    private static function readCompletedLeafAt(string $leafDir, string $watermarkUrl = ''): ?array
    {
        $htmlPath = $leafDir . \DIRECTORY_SEPARATOR . 'index.html';
        if (!\is_file($htmlPath . '.ok')) {
            return null;
        }
        // D-FW-41-B 水位闸（team-lead 裁准：soft-serve 不豁免）——「故意陈旧」
        // 不能让位「已知错误」。非破坏语义保持：只跳过不删（旧代叶去留归 rotation GC）。
        if ($watermarkUrl !== '' && FpcPurgeWatermark::isInvalidated($watermarkUrl, self::sidecarPublishedAt($htmlPath . '.ok'))) {
            return null;
        }
        $brPath = $htmlPath . '.br';
        if (\is_file($brPath)) {
            $raw = @\file_get_contents($brPath);
            if (\is_string($raw) && $raw !== '') {
                return ['body' => $raw, 'encoding' => 'br', 'path' => $brPath];
            }
        }
        if (!\is_file($htmlPath)) {
            return null;
        }
        $raw = @\file_get_contents($htmlPath);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }
        if (!\Weline\Framework\View\Helper\HtmlCacheAdmission::admitDocument($raw)) {
            return null;
        }

        return ['body' => $raw, 'encoding' => null, 'path' => $htmlPath];
    }

    /**
     * 跨世代「仍未过期」叶读取（按 URL 流式世代切换的主读口）。
     *
     * 与 {@see readPreviousGenerationLeaf()} 的差异：
     * 1. 只返回**内容 TTL 未过**的叶——过期叶一律不参与降级，交给源站重新渲染；
     * 2. 返回值带 generation/slot，调用方可据此打 DEGRADED 观测头；
     * 3. 语义是「优先最新、仍然有效」，不是「兜底陈旧」：拿到即可直接出给用户，
     *    不需要 Core 持有等重建（重建只发生在整条链都没有新鲜叶时）。
     *
     * 扫描序：live 的非 current 页桶（mtime 新→旧）→ previous → previous2。
     * 显式 `w_pg` 探针不算降级命中（探针要的是精确真相）。
     *
     * @return array{body:string,encoding:?string,path:string,generation:string,slot:string}|null
     */
    public static function readFreshGenerationLeaf(string $fullUri, int $ttlSeconds): ?array
    {
        if ($ttlSeconds <= 0) {
            return null;
        }
        if (self::requestedPageGeneration($fullUri)['present']) {
            return null;
        }
        $stripped = self::stripPageGenerationQuery($fullUri);
        $resolved = self::resolveHostPath($stripped);
        if ($resolved === null) {
            return null;
        }
        $host = $resolved['host'];
        $rel = self::relativePageDir($host, $resolved['path']);
        if ($rel === null) {
            return null;
        }

        $slot = null;
        $hit = self::scanPreviousGenerationSlotLeaf(
            self::liveRoot(),
            $host,
            $rel,
            true,
            $stripped,
            $ttlSeconds,
            $slot
        );
        if ($hit !== null) {
            return $hit + ['generation' => self::currentGenerationId(), 'slot' => (string)$slot];
        }
        foreach ([self::PREVIOUS_NAME, self::PREVIOUS2_NAME] as $linkName) {
            $genId = self::readSymlinkGenerationId($linkName);
            if ($genId === null || !self::isSafeGenerationId($genId)) {
                continue;
            }
            $genBase = self::generationsRoot() . \DIRECTORY_SEPARATOR . $genId;
            if (!\is_dir($genBase)) {
                continue;
            }
            $slot = null;
            $hit = self::scanPreviousGenerationSlotLeaf($genBase, $host, $rel, false, $stripped, $ttlSeconds, $slot);
            if ($hit !== null) {
                return $hit + ['generation' => $genId, 'slot' => (string)$slot];
            }
        }

        return null;
    }

    /**
     * 把一枚「跨代命中但仍然新鲜」的叶收养进 live 的 `pg/current` 页桶。
     *
     * 为什么需要：Nginx 只读 `pg/current`。跨代降级（DEGRADED）虽然能给用户正确内容，
     * 但每次都要绕到 PHP——那正是「尽可能都走 FPC」要消灭的成本。把叶硬链进当前桶后，
     * 下一次请求就由 Nginx 直出；叶自带 `.ok` 的 TTL，到期仍由 fpc:leaf-ttl-gc 驱逐。
     *
     * 语义边界：内容与刚刚 DEGRADED 出去的那一份完全相同，只是换了交付路径；
     * purge 水位/完整性的闸在读取侧已经过（这里再校验一次闭包），不会复活已作废内容。
     *
     * @param string $sourceLeafPath 已通过读侧闸的叶文件路径（.br 或 plaintext）
     * @return bool true=当前桶已有可用叶（本就存在或收养成功）
     */
    public static function adoptLeafIntoCurrentSlot(string $urlOrPath, string $sourceLeafPath): bool
    {
        $sourceLeafPath = \trim($sourceLeafPath);
        if ($sourceLeafPath === '' || !\is_file($sourceLeafPath)) {
            return false;
        }
        $target = self::logicalLiveBodyPath($urlOrPath, true);
        if ($target === null) {
            return false;
        }
        if (\is_file($target) || \is_file(\substr($target, 0, -\strlen('.br')))) {
            // 当前桶已有叶（可能是更早收养/更新的），不覆盖：写入权归发布流程。
            return true;
        }
        $sourceIsBrotli = \str_ends_with(\strtolower($sourceLeafPath), '.br');
        $targetBr = $target;
        $targetPlain = \substr($target, 0, -\strlen('.br'));
        $destination = $sourceIsBrotli ? $targetBr : $targetPlain;
        $dir = \dirname($destination);
        if (!self::ensureDirectory($dir)) {
            return false;
        }
        if (!@\link($sourceLeafPath, $destination)) {
            $bytes = @\file_get_contents($sourceLeafPath);
            if (!\is_string($bytes) || $bytes === '' || !self::writeAtomic($destination, $bytes)) {
                return false;
            }
        }
        // 完整性标记必须同时到位，否则下一次 read() 会把它当半成品自医删掉。
        $sourceOk = \dirname($sourceLeafPath) . \DIRECTORY_SEPARATOR . 'index.html.ok';
        $targetOk = ($sourceIsBrotli ? $targetPlain : $destination) . '.ok';
        if (\is_file($sourceOk) && !\is_file($targetOk)) {
            if (!@\link($sourceOk, $targetOk)) {
                $okBytes = @\file_get_contents($sourceOk);
                if (\is_string($okBytes) && $okBytes !== '') {
                    self::writeAtomic($targetOk, $okBytes);
                }
            }
        }

        return \is_file($destination);
    }

    /**
     * 新叶落地后，删除「同一 URL」在其它页桶与更早世代里的旧叶。
     *
     * 这是「推了谁就用谁，旧的删掉」的落地面：新叶一旦完整落盘（`.ok` 已写），
     * 旧叶就没有任何存在价值——留着只会让跨代新鲜读命中旧内容，或在页桶回退时复活。
     * 调用方必须先确认 `publish()` 返回 true，再调用本方法。
     *
     * 保留域：live 树 `pg/current` 指向的页桶（就是刚落新叶的那个桶）。
     * 其它一切（live 的旧页桶、previous/previous2、孤儿/staging 世代）里该 URL 的叶全删。
     *
     * @param string $keepLiveSlot 刚落新叶的 live 页桶 token（publish 传入自己的写入 token；
     *        不传则回落到 `pg/current` 指向的桶）
     * @return int 实际删除的叶数量（0 = 本来就没有旧叶）
     */
    public static function purgeSupersededLeaves(string $fullUri, string $keepLiveSlot = ''): int
    {
        $resolved = self::resolveHostPath($fullUri);
        if ($resolved === null) {
            return 0;
        }
        $rel = self::relativePageDir($resolved['host'], $resolved['path']);
        if ($rel === null) {
            return 0;
        }
        $cascade = !self::urlHasNonEmptyQuery($fullUri);
        $liveReal = \realpath(self::liveRoot());
        $stagingId = self::stagingGenerationId();
        $stagingReal = $stagingId !== null
            ? \realpath(self::generationsRoot() . \DIRECTORY_SEPARATOR . $stagingId)
            : false;
        $keepSlot = self::isPageGenerationSlotToken(\strtolower(\trim($keepLiveSlot)))
            ? \strtolower(\trim($keepLiveSlot))
            : self::liveCurrentSlotToken($resolved['host']);
        $removed = 0;
        foreach (self::purgeSweepRoots() as $genRoot) {
            $real = \realpath($genRoot);
            // 正在写入的 staging 世代不参与「旧叶回收」：那是下一位协助方/下一次发布的工作区。
            if (\is_string($stagingReal) && $real === $stagingReal) {
                continue;
            }
            $isLive = \is_string($liveReal) && $real === $liveReal;
            $removed += self::purgeUrlLeafInRoot(
                $genRoot,
                $resolved['host'],
                $rel,
                $cascade,
                $isLive ? $keepSlot : ''
            );
        }

        return $removed;
    }

    /**
     * 删除 live 树中内容 TTL 已过的叶（供 `fpc:leaf-ttl-gc` 定时任务调用）。
     *
     * 为什么必须由 GC 做：Nginx 直出 `live/{host}/pg/{token}/…/index.html.br` 只判
     * 文件存在，不看 TTL。叶不消失，用户就永远看到同一份 HTML——「TTL 到期重新生成」
     * 在边缘层根本无从触发。GC 删叶 → Nginx miss → 源站渲染 → 落新叶（带新 TTL）。
     *
     * 两条防同步雪崩措施：
     * 1. 抖动：过期点 = published_at + ttl + hash(url) % (ttl/jitterRatio)，
     *    同一批烘焙的叶不会在同一秒集体消失；
     * 2. 单轮上限 `$maxLeaves`：一次只放走有限个 URL 回源，剩下的下一轮再走。
     *
     * @param int $fallbackTtlSeconds sidecar 没写 TTL（v2 旧叶）时使用的兜底有效期；<=0 表示不动旧叶
     * @param string $host 只扫某个 host（空=全站）
     * @return array{scanned:int,evicted:int,kept:int}
     */
    public static function evictExpiredLeaves(
        int $fallbackTtlSeconds,
        int $maxLeaves = 500,
        int $jitterRatio = 10,
        string $host = '',
    ): array {
        $stats = ['scanned' => 0, 'evicted' => 0, 'kept' => 0];
        $now = \time();
        $root = self::liveRoot();
        $host = \strtolower(\trim($host));
        if ($host !== '') {
            if (\preg_match('/^[a-z0-9._:-]+$/D', $host) !== 1) {
                return $stats;
            }
            $root .= \DIRECTORY_SEPARATOR . $host;
        }
        self::walkTreeResilient($root, static function (string $path, bool $isDir) use (
            &$stats,
            $now,
            $fallbackTtlSeconds,
            $maxLeaves,
            $jitterRatio
        ): void {
            if ($isDir || !\str_ends_with($path, 'index.html.ok')) {
                return;
            }
            $stats['scanned']++;
            $expiresAt = self::leafExpiresAt($path, $fallbackTtlSeconds, $jitterRatio);
            if ($expiresAt <= 0 || $expiresAt >= $now) {
                $stats['kept']++;

                return;
            }
            if ($stats['evicted'] >= $maxLeaves) {
                $stats['kept']++;

                return;
            }
            $leafDir = \dirname($path);
            $html = $leafDir . \DIRECTORY_SEPARATOR . 'index.html';
            @\unlink($html . '.br');
            @\unlink($html);
            @\unlink($path);
            $stats['evicted']++;
        });

        return $stats;
    }

    /**
     * 叶的绝对过期时刻（含抖动）；<=0 表示「不按 TTL 过期」。
     */
    private static function leafExpiresAt(string $okPath, int $fallbackTtlSeconds, int $jitterRatio = 10): int
    {
        $publishedAt = self::sidecarPublishedAt($okPath);
        if ($publishedAt <= 0) {
            return 0;
        }
        $ttl = self::sidecarTtl($okPath);
        if ($ttl <= 0) {
            $ttl = $fallbackTtlSeconds;
        }
        if ($ttl <= 0) {
            return 0;
        }
        $jitter = 0;
        if ($jitterRatio > 1) {
            $span = \max(1, (int)\floor($ttl / $jitterRatio));
            $jitter = \crc32(\dirname($okPath)) % $span;
        }

        return $publishedAt + $ttl + $jitter;
    }

    /**
     * 叶是否仍在内容有效期内（读侧 TTL 闸）。
     *
     * `$fallbackTtlSeconds` 只在 sidecar 没写 TTL（v2 旧叶）时生效；
     * 无发布时间戳（v1 旧叶）一律按新鲜处理——不误伤历史叶，交给自然淘汰。
     */
    public static function leafIsFresh(string $okPath, int $fallbackTtlSeconds): bool
    {
        $expiresAt = self::leafExpiresAt($okPath, $fallbackTtlSeconds);

        return $expiresAt <= 0 || $expiresAt >= \time();
    }

    /** sidecar 声明的内容 TTL（秒）；0 = 未声明/旧格式。 */
    private static function sidecarTtl(string $okPath): int
    {
        $raw = @\file_get_contents($okPath);
        if (!\is_string($raw) || $raw === '') {
            return 0;
        }
        $parts = \explode(':', \trim($raw));
        if (($parts[0] ?? '') !== 'v3') {
            return 0;
        }

        return \is_numeric($parts[4] ?? null) ? \max(0, (int)$parts[4]) : 0;
    }

    /** live 树某个 host 的 `pg/current` 指向的页桶 token（无则空串）。 */
    private static function liveCurrentSlotToken(string $host): string
    {
        $link = self::liveRoot() . \DIRECTORY_SEPARATOR . $host . \DIRECTORY_SEPARATOR
            . self::PAGE_GEN_DIR . \DIRECTORY_SEPARATOR . self::PAGE_GEN_CURRENT;
        if (!\is_link($link)) {
            return '';
        }
        $target = \strtolower(\trim((string)@\readlink($link)));

        return self::isPageGenerationSlotToken($target) ? $target : '';
    }

    /**
     * URL-level soft invalidate: drop leaves in **every surviving generation**
     * (live + previous + previous2 + retained/orphan/staging alike), across all
     * page-generation slots. Path-only URLs also cascade-delete sibling `~q/*`
     * variant leaves.
     *
     * 2026-12-01（P1-A，pm 裁决③ purge 语义单一）：留存世代是 soft-serve 风暴
     * 吸收器，但**内容定向 purge 必须跨代扫除**——否则毒叶会留在 previous/previous2
     * 世代被 soft-serve 读侧无限复活，翻译清洗/冒犯内容下架形同虚设。世代树
     * 之间是硬链接，unlink 只断引用不误伤其它代；代价是数倍 inode stat（量级
     * 毫秒×代次），换取 purge 语义与「清掉=全站消失」一致。
     *
     * @param list<string> $urls
     */
    public static function purgeUrls(array $urls): void
    {
        $roots = self::purgeSweepRoots();
        foreach ($urls as $url) {
            $url = (string)$url;
            $resolved = self::resolveHostPath($url);
            if ($resolved === null) {
                continue;
            }
            // D-FW-41-B：purge 事实落水位——path 粒度（查询串不入），
            // 覆盖 shared/L1 毒叶与未来同 URL 盘叶的读侧作废判定。
            FpcPurgeWatermark::recordPurge($url);
            $rel = self::relativePageDir($resolved['host'], $resolved['path']);
            if ($rel === null) {
                continue;
            }
            $cascadeVariants = !self::urlHasNonEmptyQuery($url);
            foreach ($roots as $genRoot) {
                self::purgeUrlLeafInRoot($genRoot, $resolved['host'], $rel, $cascadeVariants);
            }
        }
    }

    /**
     * Purge one resolved leaf within a single generation root: every pg slot
     * plus the legacy direct host-root layout.
     *
     * @param string $skipSlot 该根下要保留的页桶 token（live 树传 `pg/current` 目标，
     *        用于「新叶落地后删旧叶」——刚落的新叶就在这个桶里，不能一起删）
     * @return int 实际删除的叶数
     */
    private static function purgeUrlLeafInRoot(
        string $genRoot,
        string $host,
        string $rel,
        bool $cascadeVariants,
        string $skipSlot = '',
    ): int {
        $removed = 0;
        $parts = \explode(\DIRECTORY_SEPARATOR, $rel);
        \array_shift($parts); // host itself — rel is withPageGenSlot-shaped input minus slot
        $restRel = \implode(\DIRECTORY_SEPARATOR, $parts);

        $pgRoot = $genRoot . \DIRECTORY_SEPARATOR . $host . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR;
        if (\is_dir($pgRoot)) {
            $slots = @\scandir($pgRoot);
            if (\is_array($slots)) {
                foreach ($slots as $slot) {
                    if (!self::isPageGenerationSlotToken($slot)) {
                        continue;
                    }
                    if ($skipSlot !== '' && $slot === $skipSlot) {
                        continue;
                    }
                    $slotDir = $pgRoot . \DIRECTORY_SEPARATOR . $slot;
                    if (!\is_dir($slotDir) || \is_link($slotDir)) {
                        continue;
                    }
                    $leafDir = $slotDir . ($restRel === '' ? '' : \DIRECTORY_SEPARATOR . $restRel);
                    if (!\is_dir($leafDir) || \is_link($leafDir)) {
                        continue;
                    }
                    $removed += self::countLeafFiles($leafDir);
                    self::unlinkPageFiles($leafDir);
                    if ($cascadeVariants) {
                        self::purgeQueryVariantChildren($leafDir);
                    }
                    self::removeEmptyParents($leafDir, $genRoot);
                }
            }
        }
        // 遗产直挂布局 {host}/{path}（无 pg 段，纯迁移兼容，现网几乎不存在）。
        $legacyDir = $genRoot . \DIRECTORY_SEPARATOR . $host
            . ($restRel === '' ? '' : \DIRECTORY_SEPARATOR . $restRel);
        if (\is_dir($legacyDir) && !\is_link($legacyDir)) {
            $removed += self::countLeafFiles($legacyDir);
            self::unlinkPageFiles($legacyDir);
            if ($cascadeVariants) {
                self::purgeQueryVariantChildren($legacyDir);
            }
            self::removeEmptyParents($legacyDir, $genRoot);
        }

        return $removed;
    }

    /** 该目录下是否存在叶文件（index.html / .br / .ok / index.bq*）。 */
    private static function countLeafFiles(string $leafDir): int
    {
        $count = 0;
        foreach (['index.html', 'index.html.br', 'index.html.ok', self::BQ_BASENAME, self::BQ_BASENAME . '.br'] as $name) {
            if (\is_file($leafDir . \DIRECTORY_SEPARATOR . $name)) {
                $count++;
            }
        }

        return $count > 0 ? 1 : 0;
    }

    /**
     * 全部存活世代目录（purge 扫射目标集）。
     *
     * P1-A 硬约束①的合同面：契约测试钉「purge 后全部存活代均无叶」——存活代的
     * 权威全集就是 generations/ 下的实体目录（live/previous/previous2 只是其中
     * 三个的符号链接别名，不重复扫）；孤儿代、staging 代（写中也在其列——被 purge
     * 的内容本就不该进新世代）一律覆盖。按 realpath 去重，保底防御 symlink 形态
     * 世代的重复扫描。
     *
     * @return list<string> 绝对路径列表
     */
    private static function purgeSweepRoots(): array
    {
        self::ensureLiveGeneration();
        $gensRoot = self::generationsRoot();
        $items = @\scandir($gensRoot);
        if (!\is_array($items)) {
            return [self::liveRoot()];
        }
        $roots = [];
        $seen = [];
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || !self::isSafeGenerationId($name)) {
                continue;
            }
            $path = $gensRoot . \DIRECTORY_SEPARATOR . $name;
            if (!\is_dir($path) || \is_link($path)) {
                continue;
            }
            $real = \realpath($path);
            $key = \is_string($real) ? $real : $path;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $roots[] = $path;
        }

        return $roots;
    }

    /**
     * Whether the URL carries a non-empty query string (variant leaf identity).
     */
    public static function urlHasNonEmptyQuery(string $urlOrPath): bool
    {
        $raw = \trim($urlOrPath);
        if ($raw === '' || \preg_match('#^https?://#i', $raw) !== 1) {
            return false;
        }
        $parts = \parse_url($raw);
        if (!\is_array($parts)) {
            return false;
        }

        return (string)($parts['query'] ?? '') !== '';
    }

    /**
     * Remove all `~q/{sha1}` variant leaves under a path-only page directory.
     */
    private static function purgeQueryVariantChildren(string $pageDir): void
    {
        $qRoot = $pageDir . \DIRECTORY_SEPARATOR . self::QUERY_VARIANT_SEGMENT;
        if (!\is_dir($qRoot) || !self::isUnderRoot($qRoot)) {
            return;
        }
        $items = @\scandir($qRoot);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            // sha1 hex only
            if (\preg_match('/^[a-f0-9]{40}$/D', $name) !== 1) {
                continue;
            }
            $variantDir = $qRoot . \DIRECTORY_SEPARATOR . $name;
            if (!\is_dir($variantDir) || \is_link($variantDir)) {
                continue;
            }
            self::unlinkPageFiles($variantDir);
            @\rmdir($variantDir);
        }
        $left = @\scandir($qRoot);
        if (\is_array($left)) {
            $children = \array_values(\array_filter(
                $left,
                static fn(string $n): bool => $n !== '.' && $n !== '..',
            ));
            if ($children === []) {
                @\rmdir($qRoot);
            }
        }
    }

    /**
     * Slug-level soft invalidate under host trees (locale/currency prefix variants).
     * Used when UrlMatrix is degraded or relative-only; does not rotate generations.
     *
     * 2026-12-01（P1-A）：跨全部存活世代扫除（pm 裁决③ purge 语义单一——与翻译
     * 清洗、冒犯内容下架同待遇），不再只扫写目标根。
     *
     * @param list<string> $hosts Host keys as stored under live/{host}/ (no scheme).
     * @param list<string> $slugs Storefront paths without locale/currency prefix (e.g. policy/privacy).
     */
    public static function purgeSlugs(array $hosts, array $slugs): void
    {
        $normalizedSlugs = [];
        foreach ($slugs as $slug) {
            $slug = \trim(\str_replace('\\', '/', (string)$slug), '/');
            if ($slug === '' || \str_contains($slug, '..')) {
                continue;
            }
            if (\preg_match('#^[a-z0-9][a-z0-9_./-]*$#Di', $slug) !== 1) {
                continue;
            }
            $normalizedSlugs[$slug] = $slug;
        }
        if ($normalizedSlugs === []) {
            return;
        }
        foreach (self::purgeSweepRoots() as $genRoot) {
            foreach ($hosts as $host) {
                $host = \strtolower(\trim((string)$host));
                if ($host === '' || \preg_match('/^[a-z0-9._:-]+$/Di', $host) !== 1) {
                    continue;
                }
                $hostRoot = $genRoot . \DIRECTORY_SEPARATOR . $host;
                if (!\is_dir($hostRoot)) {
                    continue;
                }
                foreach ($normalizedSlugs as $slug) {
                    self::purgeSlugUnderHostRoot($hostRoot, $slug, $genRoot);
                }
            }
        }
        // 2026-11-23：{host}/pg/{token} 页桶不在 purgeSlugUnderHostRoot 的候选里，
        // 补一次 any-slot 扫描，否则 CLI / 资源变更后旧叶仍在（实测清完仍命中旧页）。
        self::purgeSlugsAnySlot($hosts, \array_values($normalizedSlugs));
    }

    /**
     * 按 slug 清任意页桶：覆盖 {host}/{slug}、locale/currency 前缀，以及 {host}/pg/{token} 各代。
     *
     * CLI 侧无法得知请求期的页代 token（pageGenerationToken 依赖请求上下文），
     * purgeUrls() 在 CLI 里会算到别的 token 桶；精确清理必须用本方法扫全部页桶。
     *
     * 2026-12-01（P1-A）：跨全部存活世代扫除（pm 裁决③ purge 语义单一）——
     * 留存世代是 soft-serve 供给，定向 purge 不跨代等于毒叶无限复活。
     *
     * @param list<string> $hosts Host keys as stored under live/{host}/ (no scheme).
     * @param list<string> $slugPaths Storefront paths without locale/currency prefix (e.g. guide/returns).
     */
    public static function purgeSlugsAnySlot(array $hosts, array $slugPaths): void
    {
        $slugs = [];
        foreach ($slugPaths as $slug) {
            $slug = \trim(\str_replace('\\', '/', (string)$slug), '/');
            if ($slug === '' || \str_contains($slug, '..')) {
                continue;
            }
            if (\preg_match('#^[A-Za-z0-9][A-Za-z0-9_./~%-]*$#D', $slug) !== 1) {
                continue;
            }
            $slugs[$slug] = $slug;
        }
        if ($slugs === []) {
            return;
        }
        foreach (self::purgeSweepRoots() as $genRoot) {
            foreach ($hosts as $host) {
                $host = \strtolower(\trim((string)$host));
                if ($host === '' || \preg_match('/^[a-z0-9._:-]+$/Di', $host) !== 1) {
                    continue;
                }
                $hostRoot = $genRoot . \DIRECTORY_SEPARATOR . $host;
                if (!\is_dir($hostRoot)) {
                    continue;
                }
                foreach (self::slugParentDirs($hostRoot) as $parent) {
                    foreach ($slugs as $slug) {
                        $dir = $parent . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $slug);
                        if (!\is_dir($dir) || \is_link($dir)) {
                            continue;
                        }
                        self::unlinkPageFiles($dir);
                        self::removeEmptyParents($dir, $genRoot);
                    }
                }
            }
        }
    }

    /**
     * slug 的父级候选目录：host 根、host/pg/{current|token}，以及其下 locale/currency 前缀（两级）。
     *
     * @return list<string>
     */
    private static function slugParentDirs(string $hostRoot): array
    {
        $bases = [$hostRoot];
        $pgRoot = $hostRoot . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR;
        $slots = \is_dir($pgRoot) ? @\scandir($pgRoot) : [];
        if (\is_array($slots)) {
            foreach ($slots as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $slot = $pgRoot . \DIRECTORY_SEPARATOR . $name;
                if (\is_dir($slot)) {
                    $bases[] = $slot;
                }
            }
        }

        $parents = [];
        foreach ($bases as $base) {
            $parents[] = $base;
            $level1 = @\scandir($base);
            if (!\is_array($level1)) {
                continue;
            }
            foreach ($level1 as $a) {
                if ($a === '.' || $a === '..') {
                    continue;
                }
                $pathA = $base . \DIRECTORY_SEPARATOR . $a;
                if (!\is_dir($pathA) || \is_link($pathA) || !self::isLocaleOrCurrencyDirName($a)) {
                    continue;
                }
                $parents[] = $pathA;
                $level2 = @\scandir($pathA);
                if (!\is_array($level2)) {
                    continue;
                }
                foreach ($level2 as $b) {
                    if ($b === '.' || $b === '..') {
                        continue;
                    }
                    $pathB = $pathA . \DIRECTORY_SEPARATOR . $b;
                    if (!\is_dir($pathB) || \is_link($pathB) || !self::isLocaleOrCurrencyDirName($b)) {
                        continue;
                    }
                    $parents[] = $pathB;
                }
            }
        }

        return \array_values(\array_unique($parents));
    }

    /**
     * 按站点（host）定向清理 FPC html-disk：跨全部存活世代删该 host 的整棵树。
     *
     * 2026-12-01（P1-A）：pm 裁决③ purge 语义单一——host 下架/换绑若只清 live，
     * 旧世代 host 树仍被 soft-serve 读侧命中，等于下架不生效。
     *
     * @param list<string> $hosts Host keys as stored under live/{host}/ (no scheme).
     */
    public static function purgeHosts(array $hosts): void
    {
        foreach (self::purgeSweepRoots() as $genRoot) {
            foreach ($hosts as $host) {
                $host = \strtolower(\trim((string)$host));
                if ($host === '' || \preg_match('/^[a-z0-9._:-]+$/Di', $host) !== 1) {
                    continue;
                }
                $hostRoot = $genRoot . \DIRECTORY_SEPARATOR . $host;
                if (\is_dir($hostRoot) && !\is_link($hostRoot)) {
                    self::purgeTree($hostRoot);
                }
            }
        }
    }

    /**
     * D-FW-C：按 locale 子树扫删 html-disk 叶，覆盖**全部存活世代**（live +
     * previous/previous2 + 孤儿/staging 一律扫除，P1-A pm 裁决③ purge 语义单一）
     * 下全部 host、全部页桶：
     *   pg/{slot}/{locale}/            （locale 前缀 URL 空间）
     *   pg/{slot}/{CCY}/{locale}/      （currency→locale 双前缀空间）
     * {slot}/{locale}/{CCY}/ 已被 {slot}/{locale}/ 递归覆盖，无需单列。
     *
     * 安全性论证（为什么扫描本身天然不会误伤）：
     * - 只删**确切成段**的 locale 目录名（`xx_YY` 形状），任何页面路径段都不可能
     *   与 locale 段形状冲突——冲突段在 URL 解析期就会被当作 locale 消费掉，
     *   不可能作为页面路径落在盘上；
     * - 默认语言（无 locale 前缀）页面不落在任何 {locale}/ 子树里——本方法对其
     *   **结构性无效**，调用方必须文档化「默认 locale 发布仍需手工 host 级 purge」；
     * - pg/current 是符号链接：跳过避免与目标 token 目录双重扫描（若它是实体目录
     *   则照扫不误）。
     *
     * @return array{hosts:int,slots:int,trees:int,files:int,skipped_symlink_slots:int}
     */
    public static function purgeLocaleSubtrees(string $locale): array
    {
        $stats = ['hosts' => 0, 'slots' => 0, 'trees' => 0, 'files' => 0, 'skipped_symlink_slots' => 0];
        $locale = \str_replace('-', '_', \trim($locale));
        if (\preg_match('/^[a-z]{2}(_[A-Za-z0-9]+)+$/D', $locale) !== 1) {
            return $stats;
        }
        foreach (self::purgeSweepRoots() as $genRoot) {
            self::purgeLocaleSubtreesInRoot($genRoot, $locale, $stats);
        }

        return $stats;
    }

    /**
     * 单世代根内的 locale 子树扫描（P1-A 拆出，供跨代扫射复用）。
     *
     * @param array{hosts:int,slots:int,trees:int,files:int,skipped_symlink_slots:int} $stats
     */
    private static function purgeLocaleSubtreesInRoot(string $genRoot, string $locale, array &$stats): void
    {
        $entries = @\scandir($genRoot);
        if (!\is_array($entries)) {
            return;
        }
        foreach ($entries as $host) {
            if ($host === '.' || $host === '..') {
                continue;
            }
            $hostRoot = $genRoot . \DIRECTORY_SEPARATOR . $host;
            if (!\is_dir($hostRoot) || \is_link($hostRoot)) {
                continue;
            }
            $pgRoot = $hostRoot . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR;
            if (!\is_dir($pgRoot)) {
                continue;
            }
            $stats['hosts']++;
            $slots = @\scandir($pgRoot);
            if (!\is_array($slots)) {
                continue;
            }
            foreach ($slots as $slot) {
                if ($slot === '.' || $slot === '..') {
                    continue;
                }
                $slotPath = $pgRoot . \DIRECTORY_SEPARATOR . $slot;
                // is_link 必须先于 is_dir 判定：locale 树被清后空 slot 会被
                // removeEmptyParents 收敛，current 变成断链符号链接——is_dir
                // 对断链返回 false，先判 is_dir 会漏计跳过数（纯计数修正，
                // 扫描行为不变：断链本来也无内容可扫）。
                if (\is_link($slotPath)) {
                    // pg/current → 目标 token：目标本身是实体目录会被扫到，跳过避免重复。
                    $stats['skipped_symlink_slots']++;
                    continue;
                }
                if (!\is_dir($slotPath)) {
                    continue;
                }
                $stats['slots']++;
                self::purgeLocaleTreeAt($slotPath . \DIRECTORY_SEPARATOR . $locale, $genRoot, $stats);
                // currency→locale 双前缀空间（/EUR/de_DE/...）。
                $level1 = @\scandir($slotPath);
                if (!\is_array($level1)) {
                    continue;
                }
                foreach ($level1 as $ccy) {
                    if (\preg_match('/^[A-Z]{3}$/D', $ccy) !== 1) {
                        continue;
                    }
                    $ccyPath = $slotPath . \DIRECTORY_SEPARATOR . $ccy;
                    if (!\is_dir($ccyPath) || \is_link($ccyPath)) {
                        continue;
                    }
                    self::purgeLocaleTreeAt($ccyPath . \DIRECTORY_SEPARATOR . $locale, $genRoot, $stats);
                }
            }
        }
    }

    /**
     * @param array{hosts:int,slots:int,trees:int,files:int,skipped_symlink_slots:int} $stats
     */
    private static function purgeLocaleTreeAt(string $localeDir, string $stop, array &$stats): void
    {
        if (!\is_dir($localeDir) || \is_link($localeDir)) {
            return;
        }
        $files = 0;
        self::purgeTree($localeDir, $files);
        $stats['trees']++;
        $stats['files'] += $files;
        // 清掉因 subtree 删除而空掉的父链（如 {slot}/{CCY} 桶），不越过写目标根。
        self::removeEmptyParents(\dirname($localeDir), $stop);
    }

    /**
     * Whole-tree soft invalidate: flip live to a new empty generation.
     * Previous live becomes `previous` (rollback). Older gens are GC'd.
     */
    public static function purgeAll(): void
    {
        self::rotateToEmptyGeneration();
    }

    /**
     * Open a staging generation for rebuild-then-promote (theme publish warm).
     * Subsequent publish()/purgeUrls() write into staging until promote/abandon.
     * When $seedFromLive is true (default), copy current live tree into staging
     * so a partial warm + promote cannot flip visitors onto a near-empty gen.
     */
    public static function beginStagingGeneration(bool $seedFromLive = true): string
    {
        self::ensureLiveGeneration();
        self::assertDiskHeadroomForExtraGeneration();
        $genId = self::newGenerationId();
        $dir = self::generationsRoot() . \DIRECTORY_SEPARATOR . $genId;
        if (!self::ensureDirectory($dir)) {
            throw new \RuntimeException('fpc_html_disk_staging_mkdir_failed');
        }
        if ($seedFromLive) {
            self::seedGenerationFromLive($genId);
        }
        $marker = self::root() . \DIRECTORY_SEPARATOR . self::STAGING_ID_FILE;
        if (@\file_put_contents($marker, $genId . "\n", \LOCK_EX) === false) {
            throw new \RuntimeException('fpc_html_disk_staging_marker_failed');
        }

        return $genId;
    }

    public static function stagingGenerationId(): ?string
    {
        $marker = self::root() . \DIRECTORY_SEPARATOR . self::STAGING_ID_FILE;
        if (!\is_file($marker)) {
            return null;
        }
        $id = \trim((string)@\file_get_contents($marker));

        return self::isSafeGenerationId($id) ? $id : null;
    }

    /**
     * Atomically point live at the staging generation; prior live → previous.
     */
    public static function promoteStagingGeneration(): bool
    {
        $stagingId = self::stagingGenerationId();
        if ($stagingId === null) {
            return false;
        }
        $stagingDir = self::generationsRoot() . \DIRECTORY_SEPARATOR . $stagingId;
        if (!\is_dir($stagingDir)) {
            @\unlink(self::root() . \DIRECTORY_SEPARATOR . self::STAGING_ID_FILE);

            return false;
        }
        $ok = self::flipLiveToGeneration($stagingId);
        @\unlink(self::root() . \DIRECTORY_SEPARATOR . self::STAGING_ID_FILE);

        return $ok;
    }

    public static function abandonStagingGeneration(): void
    {
        $stagingId = self::stagingGenerationId();
        @\unlink(self::root() . \DIRECTORY_SEPARATOR . self::STAGING_ID_FILE);
        if ($stagingId === null) {
            return;
        }
        $liveId = self::readSymlinkGenerationId(self::LIVE_NAME);
        $prevId = self::readSymlinkGenerationId(self::PREVIOUS_NAME);
        if ($stagingId === $liveId || $stagingId === $prevId) {
            return;
        }
        self::purgeTree(self::generationsRoot() . \DIRECTORY_SEPARATOR . $stagingId);
    }

    /**
     * Point live back at previous generation (swap). Returns false when no previous.
     */
    public static function rollbackToPrevious(): bool
    {
        self::ensureLiveGeneration();
        $prevId = self::readSymlinkGenerationId(self::PREVIOUS_NAME);
        if ($prevId === null || $prevId === '') {
            return false;
        }
        $prevDir = self::generationsRoot() . \DIRECTORY_SEPARATOR . $prevId;
        if (!\is_dir($prevDir)) {
            return false;
        }
        $currentId = self::readSymlinkGenerationId(self::LIVE_NAME);

        return self::flipLiveToGeneration($prevId, $currentId);
    }

    /**
     * Legacy hash cold-disk trees (transition only — not generation HTML).
     */
    public static function purgeLegacyHashTrees(): void
    {
        $base = \rtrim((string)BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache';
        self::purgeTree($base . \DIRECTORY_SEPARATOR . 'router-fpc-payloads');
        self::purgeTree($base . \DIRECTORY_SEPARATOR . 'router-fpc-path-index');
    }

    public static function rotateToEmptyGeneration(): string
    {
        self::ensureLiveGeneration();
        self::assertDiskHeadroomForExtraGeneration();
        $genId = self::newGenerationId();
        $dir = self::generationsRoot() . \DIRECTORY_SEPARATOR . $genId;
        if (!self::ensureDirectory($dir)) {
            throw new \RuntimeException('fpc_html_disk_rotate_mkdir_failed');
        }
        if (!self::flipLiveToGeneration($genId)) {
            throw new \RuntimeException('fpc_html_disk_rotate_flip_failed');
        }

        return $genId;
    }

    /**
     * 只留当前 live。上一份和更早的 HTML 盘一次性删除，不再软服务旧世代。
     *
     * 2026-12-01（P1-A）：**发布链已摘除本方法的全部调用**——世代留存是
     * previous-generation soft-serve（风暴吸收器）的供给侧，跨代定向 purge 已
     * 语义统一扫除毒叶，留存不构成污染风险。本方法仅保留为手工/紧急回收磁盘的
     * 运维逃生门，严禁重新接回发布自动链（A1 评估 2026-12-01：theme 发布的
     * rotate+discard 配对是 soft-serve 供给灭绝的根因）。
     */
    public static function discardAllButLive(): void
    {
        self::ensureLiveGeneration();
        $liveId = self::readSymlinkGenerationId(self::LIVE_NAME);
        $prevPath = self::root() . \DIRECTORY_SEPARATOR . self::PREVIOUS_NAME;
        if (\is_link($prevPath) && !@\unlink($prevPath)) {
            throw new \RuntimeException('fpc_html_disk_previous_unlink_failed');
        }
        $stagingId = self::stagingGenerationId();
        $gensRoot = self::generationsRoot();
        $items = @\scandir($gensRoot);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || !self::isSafeGenerationId($name)) {
                continue;
            }
            if ($name === $liveId || $name === $stagingId) {
                continue;
            }
            $path = $gensRoot . \DIRECTORY_SEPARATOR . $name;
            if (\is_dir($path)) {
                self::purgeTree($path);
            }
        }
    }

    private static function writeBaseRoot(): string
    {
        self::ensureLiveGeneration();
        $stagingId = self::stagingGenerationId();
        if ($stagingId !== null) {
            return self::generationsRoot() . \DIRECTORY_SEPARATOR . $stagingId;
        }

        return self::liveRoot();
    }

    /**
     * Copy live generation contents into a new staging gen (files preferred as hardlinks).
     */
    private static function seedGenerationFromLive(string $genId): void
    {
        if (!self::isSafeGenerationId($genId)) {
            throw new \RuntimeException('fpc_html_disk_staging_seed_bad_id');
        }
        $liveId = self::readSymlinkGenerationId(self::LIVE_NAME);
        if ($liveId === null || $liveId === '' || $liveId === $genId) {
            return;
        }
        $src = self::generationsRoot() . \DIRECTORY_SEPARATOR . $liveId;
        $dest = self::generationsRoot() . \DIRECTORY_SEPARATOR . $genId;
        if (!\is_dir($src)) {
            return;
        }
        self::mirrorTree($src, $dest);
    }

    private static function mirrorTree(string $src, string $dest): void
    {
        if (!\is_dir($src)) {
            return;
        }
        if (!self::ensureDirectory($dest)) {
            throw new \RuntimeException('fpc_html_disk_staging_seed_mkdir_failed');
        }
        $srcPrefix = \rtrim(\str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $src), \DIRECTORY_SEPARATOR)
            . \DIRECTORY_SEPARATOR;
        // Never RecursiveDirectoryIterator here: concurrent purge can remove a child
        // between parent listing and open → "Failed to open directory" aborts seed.
        self::walkTreeResilient($src, static function (string $path, bool $isDir) use ($srcPrefix, $dest): void {
            $normalized = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $path);
            if (!\str_starts_with($normalized, $srcPrefix)) {
                return;
            }
            $rel = \substr($normalized, \strlen($srcPrefix));
            if ($rel === false || $rel === '') {
                return;
            }
            $target = $dest . \DIRECTORY_SEPARATOR . $rel;
            if ($isDir) {
                if (!self::ensureDirectory($target)) {
                    throw new \RuntimeException('fpc_html_disk_staging_seed_mkdir_failed');
                }

                return;
            }
            if (!\is_file($path) && !\is_link($path)) {
                return;
            }
            $parent = \dirname($target);
            if (!self::ensureDirectory($parent)) {
                throw new \RuntimeException('fpc_html_disk_staging_seed_mkdir_failed');
            }
            if (\is_file($target) || \is_link($target)) {
                @\unlink($target);
            }
            // pg/current 这类指针是符号链接：重建链接，别硬链/拷贝（对链接 copy 会跟随成目录而失败）。
            if (\is_link($path)) {
                $linkTarget = @\readlink($path);
                if (\is_string($linkTarget) && $linkTarget !== '' && @\symlink($linkTarget, $target)) {
                    return;
                }
            }
            // Prefer hardlink (COW-friendly); fall back to byte copy.
            if (!@\link($path, $target) && !@\copy($path, $target)) {
                // Source vanished mid-seed (race with purge) — skip leaf, keep seed going.
                if (!\is_file($path) && !\is_link($path)) {
                    return;
                }
                throw new \RuntimeException('fpc_html_disk_staging_seed_copy_failed');
            }
        });
    }

    /**
     * Pre-order directory walk that tolerates vanished children (purge races).
     * Missing dirs/files are skipped; does not throw UnexpectedValueException.
     *
     * @param callable(string $path, bool $isDir):void $onNode
     */
    private static function walkTreeResilient(string $root, callable $onNode): void
    {
        if (!\is_dir($root)) {
            return;
        }
        $stack = [$root];
        while ($stack !== []) {
            $dir = \array_pop($stack);
            if (!\is_dir($dir)) {
                continue;
            }
            $items = @\scandir($dir);
            if (!\is_array($items)) {
                continue;
            }
            foreach ($items as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $dir . \DIRECTORY_SEPARATOR . $name;
                // Re-check after scandir: sibling purge may remove the entry.
                if (\is_link($path)) {
                    $onNode($path, false);
                    continue;
                }
                if (\is_dir($path)) {
                    $onNode($path, true);
                    $stack[] = $path;
                    continue;
                }
                if (\is_file($path)) {
                    $onNode($path, false);
                }
            }
        }
    }

    private static function ensureLiveGeneration(): void
    {
        $root = self::root();
        if (!\is_dir($root) && !@\mkdir($root, 0775, true) && !\is_dir($root)) {
            throw new \RuntimeException('fpc_html_disk_root_mkdir_failed');
        }
        $gens = self::generationsRoot();
        if (!\is_dir($gens) && !@\mkdir($gens, 0775, true) && !\is_dir($gens)) {
            throw new \RuntimeException('fpc_html_disk_generations_mkdir_failed');
        }

        $livePath = $root . \DIRECTORY_SEPARATOR . self::LIVE_NAME;
        if (self::isValidLivePointer($livePath)) {
            return;
        }

        // Migrate legacy flat html/{host}/… into the first generation.
        $genId = self::newGenerationId();
        $genDir = $gens . \DIRECTORY_SEPARATOR . $genId;
        if (!@\mkdir($genDir, 0775, true) && !\is_dir($genDir)) {
            throw new \RuntimeException('fpc_html_disk_bootstrap_mkdir_failed');
        }
        self::migrateLegacyHostTreesInto($genDir);
        if (!self::replaceSymlink($livePath, self::GENERATIONS_DIR . '/' . $genId)) {
            throw new \RuntimeException('fpc_html_disk_bootstrap_live_link_failed');
        }
    }

    private static function isValidLivePointer(string $livePath): bool
    {
        if (\is_link($livePath)) {
            $target = @\readlink($livePath);
            if (!\is_string($target) || $target === '') {
                return false;
            }
            $resolved = \realpath($livePath);

            return $resolved !== false && \is_dir($resolved);
        }
        // Refuse treating a plain directory named live as pointer.
        return false;
    }

    private static function migrateLegacyHostTreesInto(string $genDir): void
    {
        $root = self::root();
        $items = @\scandir($root);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..'
                || $name === self::LIVE_NAME
                || $name === self::PREVIOUS_NAME
                || $name === self::PREVIOUS2_NAME
                || $name === self::GENERATIONS_DIR
                || $name === self::STAGING_ID_FILE
            ) {
                continue;
            }
            $src = $root . \DIRECTORY_SEPARATOR . $name;
            if (!\is_dir($src) || \is_link($src)) {
                continue;
            }
            // Host-looking dirs only (same safety as relativePageDir host).
            if (\preg_match('/^[a-z0-9._:-]+$/Di', $name) !== 1) {
                continue;
            }
            $dest = $genDir . \DIRECTORY_SEPARATOR . $name;
            if (\is_dir($dest)) {
                continue;
            }
            @\rename($src, $dest);
        }
    }

    private static function flipLiveToGeneration(string $newGenId, ?string $forcePreviousId = null): bool
    {
        if (!self::isSafeGenerationId($newGenId)) {
            return false;
        }
        $root = self::root();
        $livePath = $root . \DIRECTORY_SEPARATOR . self::LIVE_NAME;
        $prevPath = $root . \DIRECTORY_SEPARATOR . self::PREVIOUS_NAME;
        $prev2Path = $root . \DIRECTORY_SEPARATOR . self::PREVIOUS2_NAME;
        $currentId = self::readSymlinkGenerationId(self::LIVE_NAME);
        $previousId = $forcePreviousId !== null ? $forcePreviousId : $currentId;
        // Third link in the chain: the previous2 generation only advances when the
        // previous link actually moves, so repeated promotes keep 3 generations live.
        $previous2Id = self::readSymlinkGenerationId(self::PREVIOUS_NAME);

        if (!self::replaceSymlink($livePath, self::GENERATIONS_DIR . '/' . $newGenId)) {
            return false;
        }
        if ($previousId !== null && $previousId !== '' && $previousId !== $newGenId) {
            if ($previous2Id !== null && $previous2Id !== $previousId && $previous2Id !== $newGenId) {
                self::replaceSymlink($prev2Path, self::GENERATIONS_DIR . '/' . $previous2Id);
            }
            self::replaceSymlink($prevPath, self::GENERATIONS_DIR . '/' . $previousId);
        }
        self::gcOldGenerations([$newGenId, $previousId, $previous2Id]);

        return true;
    }

    /**
     * @param list<?string> $keepIds
     */
    /**
     * Disk guard: opening one more full generation must not push the volume to full
     * (disk-full = WLS full stop, nginx 111, 503 site-wide). Require free space ≥
     * the total size of all existing generation dirs × ratio (default 1.0, i.e. one
     * extra generation worth of headroom; seeded staging is mostly hardlinks so the
     * real cost is lower, this is the conservative bound).
     *
     * 2026-12-01（P1-A，pm 裁决②按生产实测重估）：
     * - 实测基线（changanhanfu.com 2026-12-01）：单代 468MB / 10252 叶
     *   （≈45KB/叶），50GB 卷 47% 已用 25GB 空闲。留存上界 = live + previous +
     *   previous2 + RETAIN_EXPIRED_GENERATIONS(3) 额外代 + staging ≈ 7 代 × 0.5GB
     *   ≈ 3.5GB，对 25GB 空闲为 14%——ratio 1.0 下余量 7 倍，无需上调；
     * - **2026-12-01 前本守卫形同虚设**：treeBytes 深度上限 3 在叶深 ~7 的树上
     *   只能数到符号链接字节，totalBytes 恒近零——free < total×ratio 永不成立。
     *   P1-A 修回全深度并按 inode 去重（世代间硬链接只计一次，逼近真实卷占用；
     *   inode 不可得的文件系统退化为逐文件求和，仍然保守安全）；
     * - 调用频率极低（publish/staging 开代），全树 stat 成本可接受。
     */
    public const DISK_MIN_FREE_RATIO_ENV = 'wls.performance.fpc_disk_min_free_ratio';

    public static function assertDiskHeadroomForExtraGeneration(): void
    {
        $ratio = (float)(Env::get(self::DISK_MIN_FREE_RATIO_ENV, 1.0) ?: 1.0);
        if ($ratio <= 0) {
            return; // Guard disabled explicitly.
        }
        $gensRoot = self::generationsRoot();
        $totalBytes = self::treeBytes($gensRoot, 24);
        if ($totalBytes <= 0) {
            return;
        }
        $free = @\disk_free_space($gensRoot);
        if (!\is_float($free) && !\is_int($free)) {
            return; // Unknown free space — don't block on stat failure.
        }
        if ((float)$free < $totalBytes * $ratio) {
            throw new \RuntimeException(
                'fpc_disk_headroom_insufficient'
                . ' free=' . (int)$free
                . ' generations_bytes=' . $totalBytes
                . ' ratio=' . $ratio,
            );
        }
    }

    /**
     * Recursive directory size with a depth cap; resilient to concurrent removals.
     * Hardlinked files (cross-generation seeds) are counted once per inode so the
     * total approximates real volume usage rather than du-multiplied overcount.
     *
     * @param array<string,bool> $seenInodes
     */
    private static function treeBytes(string $dir, int $depth, array &$seenInodes = []): int
    {
        if ($depth < 0 || !\is_dir($dir)) {
            return 0;
        }
        $total = 0;
        $items = @\scandir($dir);
        if (!\is_array($items)) {
            return 0;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $name;
            if (\is_link($path)) {
                $size = @\filesize($path);
                $total += \is_int($size) ? $size : 0;
                continue;
            }
            if (\is_dir($path)) {
                $total += self::treeBytes($path, $depth - 1, $seenInodes);
                continue;
            }
            if (\is_file($path)) {
                $inode = @\fileinode($path);
                if (\is_int($inode) && $inode > 0) {
                    $inodeKey = (string)$inode;
                    if (isset($seenInodes[$inodeKey])) {
                        continue;
                    }
                    $seenInodes[$inodeKey] = true;
                }
                $size = @\filesize($path);
                $total += \is_int($size) ? $size : 0;
            }
        }

        return $total;
    }

    private static function gcOldGenerations(array $keepIds): void
    {
        $keep = [];
        foreach ($keepIds as $id) {
            if (\is_string($id) && self::isSafeGenerationId($id)) {
                $keep[$id] = true;
            }
        }
        // Always keep whatever live/previous/previous2 currently resolve to.
        foreach ([self::LIVE_NAME, self::PREVIOUS_NAME, self::PREVIOUS2_NAME] as $link) {
            $id = self::readSymlinkGenerationId($link);
            if ($id !== null) {
                $keep[$id] = true;
            }
        }
        $staging = self::stagingGenerationId();
        if ($staging !== null) {
            $keep[$staging] = true;
        }

        $gensRoot = self::generationsRoot();
        $items = @\scandir($gensRoot);
        if (!\is_array($items)) {
            return;
        }
        $all = [];
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || !self::isSafeGenerationId($name)) {
                continue;
            }
            $path = $gensRoot . \DIRECTORY_SEPARATOR . $name;
            if (\is_dir($path)) {
                $all[] = $name;
            }
        }
        $liveId = self::readSymlinkGenerationId(self::LIVE_NAME);
        $previousId = self::readSymlinkGenerationId(self::PREVIOUS_NAME);
        $previous2Id = self::readSymlinkGenerationId(self::PREVIOUS2_NAME);
        foreach (self::expiredGenerationIdsToDelete($all, $liveId, $previousId, $staging, self::RETAIN_EXPIRED_GENERATIONS, $previous2Id) as $name) {
            if (isset($keep[$name])) {
                continue;
            }
            self::purgeTree($gensRoot . \DIRECTORY_SEPARATOR . $name);
        }
        unset($keep);
    }

    /**
     * Ids of expired generation dirs that should be deleted so at most
     * $keepExpired remain. Live and staging are never expired. Previous counts
     * toward the kept expired set. Newest ids sort last because they start
     * with YmdHis.
     *
     * @param list<string> $generationIds
     * @return list<string>
     */
    public static function expiredGenerationIdsToDelete(
        array $generationIds,
        ?string $liveId,
        ?string $previousId,
        ?string $stagingId,
        int $keepExpired = self::RETAIN_EXPIRED_GENERATIONS,
        ?string $previous2Id = null,
    ): array {
        $expired = [];
        foreach ($generationIds as $id) {
            $id = (string)$id;
            if (!self::isSafeGenerationId($id) || $id === $liveId || $id === $stagingId) {
                continue;
            }
            $expired[$id] = true;
        }
        $ids = \array_keys($expired);
        \rsort($ids, \SORT_STRING);
        $kept = 0;
        foreach ([$previousId, $previous2Id] as $anchorId) {
            if ($anchorId !== null && $anchorId !== '' && $anchorId !== $liveId && isset($expired[$anchorId])) {
                $kept++;
            }
        }
        $room = $keepExpired - $kept;
        if ($room < 0) {
            $room = 0;
        }
        $delete = [];
        $extraKept = 0;
        foreach ($ids as $id) {
            if ($id === $previousId || $id === $previous2Id) {
                continue;
            }
            if ($extraKept < $room) {
                $extraKept++;
                continue;
            }
            $delete[] = $id;
        }

        return $delete;
    }

    public static function generationIsOlderThanDays(string $generationId, int $days, ?int $now = null): bool
    {
        if ($days < 1) {
            $days = 1;
        }
        $created = self::generationCreatedAt($generationId);
        if ($created === null) {
            return false;
        }
        $now ??= \time();

        return $created <= ($now - ($days * 86400));
    }

    /**
     * Drop expired generation dirs and FPC cache files older than $days.
     * Never removes the live generation or an in-flight staging generation.
     *
     * @return array{generations:int,files:int}
     */
    public static function pruneOlderThanDays(int $days = self::GENERATION_MAX_AGE_DAYS): array
    {
        if ($days < 1) {
            $days = 1;
        }
        $removedGenerations = 0;
        $removedFiles = 0;
        self::ensureLiveGeneration();
        $liveId = self::readSymlinkGenerationId(self::LIVE_NAME);
        $stagingId = self::stagingGenerationId();
        $gensRoot = self::generationsRoot();
        $items = \scandir($gensRoot);
        if ($items === false) {
            $items = [];
        }
        if ($items !== []) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..' || !self::isSafeGenerationId($name)) {
                    continue;
                }
                if ($name === $liveId || $name === $stagingId) {
                    continue;
                }
                if (!self::generationIsOlderThanDays($name, $days)) {
                    continue;
                }
                $path = $gensRoot . \DIRECTORY_SEPARATOR . $name;
                if (!\is_dir($path)) {
                    continue;
                }
                self::purgeTree($path);
                $removedGenerations++;
            }
        }
        $previousId = self::readSymlinkGenerationId(self::PREVIOUS_NAME);
        if ($previousId !== null) {
            $previousDir = $gensRoot . \DIRECTORY_SEPARATOR . $previousId;
            if (!\is_dir($previousDir)) {
                $link = self::root() . \DIRECTORY_SEPARATOR . self::PREVIOUS_NAME;
                if (\is_link($link) && !\unlink($link)) {
                    throw new \RuntimeException('fpc_html_disk_previous_unlink_failed');
                }
            }
        }
        $previous2Id = self::readSymlinkGenerationId(self::PREVIOUS2_NAME);
        if ($previous2Id !== null) {
            $previous2Dir = $gensRoot . \DIRECTORY_SEPARATOR . $previous2Id;
            if (!\is_dir($previous2Dir)) {
                $link2 = self::root() . \DIRECTORY_SEPARATOR . self::PREVIOUS2_NAME;
                if (\is_link($link2) && !\unlink($link2)) {
                    throw new \RuntimeException('fpc_html_disk_previous2_unlink_failed');
                }
            }
        }
        $removedFiles = self::pruneOldFpcCacheFiles($days);

        return ['generations' => $removedGenerations, 'files' => $removedFiles];
    }

    private static function generationCreatedAt(string $generationId): ?int
    {
        if (\preg_match('/^(\d{14})/', $generationId, $match) === 1) {
            $created = \DateTimeImmutable::createFromFormat('YmdHis', $match[1]);
            if ($created instanceof \DateTimeImmutable) {
                return $created->getTimestamp();
            }
        }
        $path = self::generationsRoot() . \DIRECTORY_SEPARATOR . $generationId;
        if (!\is_dir($path)) {
            return null;
        }
        $mtime = \filemtime($path);

        return \is_int($mtime) ? $mtime : null;
    }

    private static function pruneOldFpcCacheFiles(int $days): int
    {
        $cutoff = \time() - ($days * 86400);
        $base = \rtrim((string)BP, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'cache';
        $removed = 0;
        foreach (['fpc', 'router-fpc-payloads', 'router-fpc-path-index', 'router-fpc-locks'] as $name) {
            $removed += self::unlinkFilesOlderThan($base . \DIRECTORY_SEPARATOR . $name, $cutoff, $base);
        }

        return $removed;
    }

    private static function unlinkFilesOlderThan(string $dir, int $cutoff, string $stop): int
    {
        if (!\is_dir($dir)) {
            return 0;
        }
        $rootReal = \realpath($stop);
        $dirReal = \realpath($dir);
        if (!\is_string($rootReal) || !\is_string($dirReal)) {
            return 0;
        }
        $rootReal = \rtrim($rootReal, \DIRECTORY_SEPARATOR);
        if ($dirReal !== $rootReal && !\str_starts_with($dirReal, $rootReal . \DIRECTORY_SEPARATOR)) {
            return 0;
        }
        $removed = 0;
        $stack = [$dirReal];
        while ($stack !== []) {
            $current = \array_pop($stack);
            if (!\is_string($current) || !\is_dir($current)) {
                continue;
            }
            $items = \scandir($current);
            if ($items === false) {
                continue;
            }
            foreach ($items as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $current . \DIRECTORY_SEPARATOR . $name;
                if (\is_link($path)) {
                    continue;
                }
                if (\is_dir($path)) {
                    $stack[] = $path;
                    continue;
                }
                if (!\is_file($path)) {
                    continue;
                }
                $mtime = \filemtime($path);
                if (!\is_int($mtime) || $mtime > $cutoff) {
                    continue;
                }
                if (!\unlink($path)) {
                    throw new \RuntimeException('fpc_cache_file_unlink_failed');
                }
                $removed++;
            }
        }

        return $removed;
    }

    private static function readSymlinkGenerationId(string $linkName): ?string
    {
        $path = self::root() . \DIRECTORY_SEPARATOR . $linkName;
        if (!\is_link($path)) {
            return null;
        }
        $target = @\readlink($path);
        if (!\is_string($target) || $target === '') {
            return null;
        }
        $target = \str_replace('\\', '/', $target);
        if (\preg_match('#(?:^|/)' . \preg_quote(self::GENERATIONS_DIR, '#') . '/([A-Za-z0-9._-]+)$#', $target, $m) === 1) {
            return self::isSafeGenerationId($m[1]) ? $m[1] : null;
        }
        $base = \basename($target);

        return self::isSafeGenerationId($base) ? $base : null;
    }

    private static function replaceSymlink(string $linkPath, string $relativeTarget): bool
    {
        $dir = \dirname($linkPath);
        $tmp = $dir . \DIRECTORY_SEPARATOR . '.link-' . \bin2hex(\random_bytes(6));
        if (\function_exists('symlink')) {
            if (!@\symlink($relativeTarget, $tmp)) {
                @\unlink($tmp);

                return false;
            }
        } else {
            return false;
        }
        if (\is_link($linkPath) || \file_exists($linkPath)) {
            // Atomic replace on same filesystem.
            if (!@\rename($tmp, $linkPath)) {
                @\unlink($tmp);
                // Fallback: unlink then rename.
                @\unlink($linkPath);
                if (\is_dir($linkPath) && !\is_link($linkPath)) {
                    return false;
                }
                if (!@\rename($tmp, $linkPath)) {
                    @\unlink($tmp);

                    return false;
                }
            }
        } else {
            if (!@\rename($tmp, $linkPath)) {
                @\unlink($tmp);

                return false;
            }
        }

        return \is_link($linkPath);
    }

    private static function newGenerationId(): string
    {
        try {
            return \date('YmdHis') . '-' . \bin2hex(\random_bytes(4));
        } catch (\Throwable) {
            return \date('YmdHis') . '-' . \str_replace('.', '', (string)\microtime(true));
        }
    }

    private static function isSafeGenerationId(string $id): bool
    {
        return $id !== '' && \preg_match('/^[A-Za-z0-9._-]+$/D', $id) === 1
            && !\str_contains($id, '..');
    }

    /**
     * 16-hex slot name. Same input always maps to the same directory.
     */
    public static function isPageGenerationSlotToken(string $token): bool
    {
        return \preg_match('/^[a-f0-9]{16}$/D', $token) === 1;
    }

    /**
     * `w_pg` on this URL. Absent → present=false. Present but not 16 hex → token=null
     * (do not serve another generation).
     *
     * Query absent 时回退客户端携带 Cookie（{@see PAGE_GEN_COOKIE}）：合法 16hex
     * 作为待选页桶返回（present=false，仍非显式探针）；畸形 Cookie 返回
     * source=cookie_invalid 且 token=null，调用方应 miss 到源站渲染并刷新 Cookie。
     * 显式 query 永远优先，坏 query 不得被 Cookie 掩盖。
     *
     * @return array{present:bool,token:?string,source:string}
     */
    public static function requestedPageGeneration(string $fullUri, ?string $cookieToken = null): array
    {
        $query = (string)(\parse_url($fullUri, \PHP_URL_QUERY) ?: '');
        if ($query !== '' && \preg_match('/(?:^|&)' . self::PAGE_GEN_QUERY . '=([^&]*)/', $query, $matched) === 1) {
            $raw = \strtolower(\rawurldecode((string)$matched[1]));
            if (!self::isPageGenerationSlotToken($raw)) {
                return ['present' => true, 'token' => null, 'source' => 'query'];
            }

            return ['present' => true, 'token' => $raw, 'source' => 'query'];
        }

        $cookie = \strtolower(\trim((string)$cookieToken));
        if ($cookie !== '') {
            if (self::isPageGenerationSlotToken($cookie)) {
                return ['present' => false, 'token' => $cookie, 'source' => 'cookie'];
            }

            return ['present' => false, 'token' => null, 'source' => 'cookie_invalid'];
        }

        return ['present' => false, 'token' => null, 'source' => 'none'];
    }

    /**
     * Drop only `w_pg` so the page path stays the path-only (or other-query) leaf.
     */
    public static function stripPageGenerationQuery(string $fullUri): string
    {
        $parts = \parse_url($fullUri);
        if (!\is_array($parts) || !isset($parts['query']) || (string)$parts['query'] === '') {
            return $fullUri;
        }
        $kept = [];
        foreach (\explode('&', (string)$parts['query']) as $pair) {
            if ($pair === '') {
                continue;
            }
            $name = \strtolower(\rawurldecode(\explode('=', $pair, 2)[0]));
            if ($name === self::PAGE_GEN_QUERY) {
                continue;
            }
            $kept[] = $pair;
        }
        $query = \implode('&', $kept);
        $rebuilt = '';
        if (isset($parts['scheme'])) {
            $rebuilt .= $parts['scheme'] . '://';
        }
        if (isset($parts['user'])) {
            $rebuilt .= $parts['user'];
            if (isset($parts['pass'])) {
                $rebuilt .= ':' . $parts['pass'];
            }
            $rebuilt .= '@';
        }
        $rebuilt .= (string)($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }
        $rebuilt .= (string)($parts['path'] ?? '');
        if ($query !== '') {
            $rebuilt .= '?' . $query;
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt !== '' ? $rebuilt : $fullUri;
    }

    /**
     * 流式预热写路径锁：非 null 时 `publish()` 写入该页桶，而不是
     * `pageGenerationToken()` 算出来的（新）页桶。
     *
     * 只由预热接收方在一次导入期间设置，导入结束必须复位（`forceWriteSlot(null)`）。
     * 目的：让每片叶落盘即被 Nginx 直出——既不重指 `pg/current`（不造成未推送页
     * 全量 miss），也不把新叶写进 Nginx 读不到的桶。
     */
    private static ?string $forcedWriteSlot = null;

    public static function forceWriteSlot(?string $slot): void
    {
        if ($slot === null || \trim($slot) === '') {
            self::$forcedWriteSlot = null;

            return;
        }
        $slot = \strtolower(\trim($slot));
        if (!self::isPageGenerationSlotToken($slot)) {
            throw new \RuntimeException('fpc_html_disk_forced_slot_token');
        }
        self::$forcedWriteSlot = $slot;
    }

    public static function forcedWriteSlot(): ?string
    {
        return self::$forcedWriteSlot;
    }

    /** live 树某 host 上 `pg/current` 指向的页桶 token（空=还没有指针）。 */
    public static function currentLiveSlotToken(string $host): string
    {
        return self::liveCurrentSlotToken(\strtolower(\trim($host)));
    }

    /**
     * Active page-generation token (16 hex). Same input always maps to the same slot.
     */
    public static function pageGenerationToken(): string
    {
        $raw = \trim(\Weline\Framework\Cache\StorefrontCacheKeyContext::pageGenerationValue());
        if ($raw === '') {
            $raw = '0';
        }

        return \substr(\hash('sha256', $raw), 0, 16);
    }

    /**
     * Point every host already present on the write base (staging or live) at the
     * current page generation. Does not remove other slot directories.
     */
    public static function alignWriteBaseToCurrentPageGeneration(): void
    {
        $base = self::writeBaseRoot();
        if (!\is_dir($base)) {
            return;
        }
        $token = self::pageGenerationToken();
        $items = @\scandir($base);
        if (!\is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (\preg_match('/^[a-z0-9._:-]+$/D', $name) !== 1) {
                continue;
            }
            $path = $base . \DIRECTORY_SEPARATOR . $name;
            if (!\is_dir($path) || \is_link($path)) {
                continue;
            }
            // 2026-11-01 修正：新 token 桶还没写任何叶时**绝不重指** `pg/current`。
            // 否则 current 被指向空桶，页面读不到、promote 也会被严格校验拒绝
            // （实测踩过：current→fb7e0453… 而该目录在所有 host 下 entries=0）。
            $newDir = $path . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR . \DIRECTORY_SEPARATOR . $token;
            if (!\is_dir($newDir) || \count((array)@\scandir($newDir)) <= 2) {
                continue;
            }
            self::pointHostSlot($base, $name, $token);
        }
    }

    /**
     * Insert `pg/{slot}` after the host segment. `$slot` is `current` or a token.
     */
    private static function withPageGenSlot(string $rel, string $slot): ?string
    {
        if ($slot !== self::PAGE_GEN_CURRENT && !self::isSafeGenerationId($slot)) {
            return null;
        }
        $rel = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $rel);
        $parts = \explode(\DIRECTORY_SEPARATOR, $rel);
        $host = $parts[0] ?? '';
        if ($host === '' || \preg_match('/^[a-z0-9._:-]+$/D', $host) !== 1) {
            return null;
        }
        $rest = \array_slice($parts, 1);
        $slotted = [$host, self::PAGE_GEN_DIR, $slot];
        foreach ($rest as $segment) {
            if ($segment === '') {
                continue;
            }
            $slotted[] = $segment;
        }

        return \implode(\DIRECTORY_SEPARATOR, $slotted);
    }

    /**
     * 发布流程专用：把某个 host 的 `pg/current` 指向 `$token`。
     *
     * 2026-11-01（D11）：这是**唯一允许请求之外的写指针入口**，仅供
     * `PublishStateStore::promoteTarget()` 调用；请求期请走 `pageDirectory()`（只读）。
     */
    public static function pointHostGeneration(string $host, string $token): void
    {
        $host = \strtolower(\trim($host));
        if ($host === '' || \preg_match('/^[a-z0-9._:-]+$/D', $host) !== 1) {
            return;
        }
        self::pointHostSlot(self::writeBaseRoot(), $host, \strtolower(\trim($token)));
    }

    /**
     * Retarget `{host}/pg/current` at `$token`. Unlinks only the symlink, never a token directory.
     */
    private static function pointHostSlot(string $base, string $host, string $token): void
    {
        if (!self::isSafeGenerationId($token)) {
            throw new \RuntimeException('fpc_html_disk_page_gen_token');
        }
        $pg = $base . \DIRECTORY_SEPARATOR . $host . \DIRECTORY_SEPARATOR . self::PAGE_GEN_DIR;
        if (!self::ensureDirectory($pg)) {
            throw new \RuntimeException('fpc_html_disk_page_gen_mkdir_failed');
        }
        $tokenDir = $pg . \DIRECTORY_SEPARATOR . $token;
        if (!self::ensureDirectory($tokenDir)) {
            throw new \RuntimeException('fpc_html_disk_page_gen_mkdir_failed');
        }
        $link = $pg . \DIRECTORY_SEPARATOR . self::PAGE_GEN_CURRENT;
        if (\is_link($link)) {
            if (\readlink($link) === $token) {
                return;
            }
        } elseif (\file_exists($link)) {
            throw new \RuntimeException('fpc_html_disk_page_gen_current_not_symlink');
        }
        // 原子换指针：先建同目录临时符号链接，再 rename 覆盖。
        // 旧写法 unlink+symlink 在两步之间指针不存在，该窗口内所有**无 w_pg** 的请求
        // 都会退化为回源渲染（发布期最贵、最容易撞准入拒绝的路径）。
        $tmpLink = $pg . \DIRECTORY_SEPARATOR . '.' . self::PAGE_GEN_CURRENT
            . '.' . \getmypid() . '.' . \bin2hex(\random_bytes(4));
        if (!@\symlink($token, $tmpLink)) {
            throw new \RuntimeException('fpc_html_disk_page_gen_symlink_failed');
        }
        if (!@\rename($tmpLink, $link)) {
            @\unlink($tmpLink);
            throw new \RuntimeException('fpc_html_disk_page_gen_symlink_replace_failed');
        }
    }

    private static function relativePageDir(string $host, string $path): ?string
    {
        $host = \strtolower(\trim($host));
        if ($host === '' || \str_contains($host, '..') || \str_contains($host, '/') || \str_contains($host, '\\')) {
            return null;
        }
        if (\preg_match('/^[a-z0-9._:-]+$/D', $host) !== 1) {
            return null;
        }
        $path = self::normalizePath($path);
        if ($path === '/') {
            return $host;
        }
        $segments = \explode('/', \trim($path, '/'));
        $safe = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            if (\preg_match('/^[A-Za-z0-9._~%-]+$/D', $segment) !== 1) {
                return null;
            }
            $safe[] = $segment;
        }

        return $host . \DIRECTORY_SEPARATOR . \implode(\DIRECTORY_SEPARATOR, $safe);
    }

    private static function normalizePath(string $raw): string
    {
        $raw = \trim($raw);
        if ($raw === '') {
            return '/';
        }
        if ($raw[0] !== '/') {
            $raw = '/' . \ltrim($raw, '/');
        }
        if ($raw !== '/') {
            $raw = \rtrim($raw, '/');
            if ($raw === '') {
                $raw = '/';
            }
        }

        return $raw;
    }

    private static function ensureDirectory(string $dir): bool
    {
        if (\is_dir($dir)) {
            return self::isUnderRoot($dir);
        }
        if (!@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            return false;
        }

        return self::isUnderRoot($dir);
    }

    private static function writeAtomic(string $path, string $bytes): bool
    {
        if (!self::isUnderRoot($path)) {
            return false;
        }
        $dir = \dirname($path);
        $tmp = $dir . \DIRECTORY_SEPARATOR . '.tmp-' . \bin2hex(\random_bytes(8));
        if (@\file_put_contents($tmp, $bytes, \LOCK_EX) === false) {
            @\unlink($tmp);

            return false;
        }
        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);

            return false;
        }

        return true;
    }

    private static function purgeSlugUnderHostRoot(string $hostRoot, string $slugRel, string $stopRoot): void
    {
        $slugFs = \str_replace('/', \DIRECTORY_SEPARATOR, $slugRel);
        $candidates = [
            $hostRoot . \DIRECTORY_SEPARATOR . $slugFs,
        ];
        $level1 = @\scandir($hostRoot);
        if (\is_array($level1)) {
            foreach ($level1 as $a) {
                if ($a === '.' || $a === '..') {
                    continue;
                }
                $pathA = $hostRoot . \DIRECTORY_SEPARATOR . $a;
                if (!\is_dir($pathA) || \is_link($pathA)) {
                    continue;
                }
                if (!self::isLocaleOrCurrencyDirName($a)) {
                    continue;
                }
                $candidates[] = $pathA . \DIRECTORY_SEPARATOR . $slugFs;
                $level2 = @\scandir($pathA);
                if (!\is_array($level2)) {
                    continue;
                }
                foreach ($level2 as $b) {
                    if ($b === '.' || $b === '..') {
                        continue;
                    }
                    $pathB = $pathA . \DIRECTORY_SEPARATOR . $b;
                    if (!\is_dir($pathB) || \is_link($pathB)) {
                        continue;
                    }
                    if (!self::isLocaleOrCurrencyDirName($b)) {
                        continue;
                    }
                    $candidates[] = $pathB . \DIRECTORY_SEPARATOR . $slugFs;
                }
            }
        }
        foreach ($candidates as $dir) {
            if (!\is_dir($dir)) {
                continue;
            }
            self::unlinkPageFiles($dir);
            self::removeEmptyParents($dir, $stopRoot);
        }
    }

    private static function isLocaleOrCurrencyDirName(string $name): bool
    {
        if (\preg_match('/^[A-Z]{3}$/', $name) === 1) {
            return true;
        }

        return \preg_match('/^[a-z]{2}(_[A-Za-z0-9]+)+$/', $name) === 1;
    }

    private static function unlinkPageFiles(string $dir): void
    {
        foreach (['index.html', 'index.html.br', 'index.html.ok', self::BQ_BASENAME, self::BQ_BASENAME . '.br'] as $name) {
            $file = $dir . \DIRECTORY_SEPARATOR . $name;
            if (\is_file($file)) {
                @\unlink($file);
            }
        }
    }

    private static function removeEmptyParents(string $dir, string $stopRoot): void
    {
        $stop = \rtrim(\str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $stopRoot), \DIRECTORY_SEPARATOR);
        $current = \rtrim(\str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $dir), \DIRECTORY_SEPARATOR);
        while ($current !== '' && $current !== $stop && \str_starts_with($current, $stop . \DIRECTORY_SEPARATOR)) {
            if (!\is_dir($current)) {
                break;
            }
            $items = @\scandir($current);
            if (!\is_array($items)) {
                break;
            }
            $children = \array_values(\array_filter($items, static fn(string $n): bool => $n !== '.' && $n !== '..'));
            if ($children !== []) {
                break;
            }
            if (!@\rmdir($current)) {
                break;
            }
            $parent = \dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
    }

    private static function purgeTree(string $dir, ?int &$fileCount = null): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        // Post-order: collect then delete children first (same race tolerance as seed).
        $dirs = [];
        $files = [];
        self::walkTreeResilient($dir, static function (string $path, bool $isDir) use (&$dirs, &$files): void {
            if ($isDir) {
                $dirs[] = $path;
            } else {
                $files[] = $path;
            }
        });
        if ($fileCount !== null) {
            $fileCount += count($files);
        }
        foreach ($files as $path) {
            if (\is_link($path) || \is_file($path)) {
                @\unlink($path);
            }
        }
        // Deepest dirs first.
        \usort($dirs, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));
        foreach ($dirs as $path) {
            if (\is_dir($path)) {
                @\rmdir($path);
            }
        }
        @\rmdir($dir);
    }

    private static function isUnderRoot(string $path): bool
    {
        $rootConfigured = \rtrim(\str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, self::root()), \DIRECTORY_SEPARATOR);
        $normalized = \str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $path);
        $prefix = $rootConfigured . \DIRECTORY_SEPARATOR;
        if (\str_starts_with($normalized, $prefix) || $normalized === $rootConfigured) {
            return true;
        }
        $rootReal = \realpath(self::root());
        if ($rootReal === false) {
            return false;
        }
        $real = \realpath($path);
        if ($real === false) {
            return \str_starts_with($normalized, $rootReal . \DIRECTORY_SEPARATOR);
        }

        return $real === $rootReal || \str_starts_with($real, $rootReal . \DIRECTORY_SEPARATOR);
    }
}
