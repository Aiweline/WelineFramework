<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Framework\App\Env;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Output\Cli\Printing;
use Weline\Theme\Font\FontWarmupService;
use Weline\Theme\Model\ThemeUpdateBatch;
use Weline\Theme\Model\ThemeUpdatePointer;

/**
 * 主题更新代次的构建/切换/回滚/GC。
 *
 * 设计要点（见 doc/主题更新代次与原子切换.md）：
 * - 构建期只写代次自己的目录（`pub/static/<batch>` 与 `generated/theme-layout-entities/<batch>`），不碰线上字节；
 * - 切换 = 指针行的 CAS 更新（`WHERE epoch = 期望值`），成功即生效，不需要 purge，也不需要维护模式；
 * - 回滚 = 用同一机制把 previous 换回 current；
 * - 每次切换 `epoch + 1`，写入 Env 供 Worker 感知（≤10s）。
 */
final class ThemeUpdateBatchService
{
    public const CONFIG_CURRENT_MAP = 'theme_update_current';
    public const CONFIG_EPOCH = 'theme_update_epoch';
    /** 指针文件（Worker ≤10s 生效，不依赖进程内 Env 缓存重载）。 */
    public const POINTER_FILE_RELATIVE = 'var/theme-update/current.json';
    /** 自动 GC 额外保留的历史代次数（不含 current/previous），可用 Env 配置 theme_update_keep_batches 覆盖；0 = 只留上一个版本与本次版本。 */
    public const DEFAULT_KEEP_BATCHES = 0;
    public const AREA_FRONTEND = 'frontend';

    /**
     * 字体子集预热在单进程内只跑一次（promote/rollback/gc 共用同一收敛点）。
     * 跨进程仍会再跑，但 FontWarmupService::warmup() 是 skip-existing 幂等的，成本≈目录扫描。
     */
    private static bool $fontWarmupDone = false;

    public function __construct(
        private readonly ThemeUpdateBatch $batch,
        private readonly ThemeUpdatePointer $pointer,
    ) {
    }

    // ---------------------------------------------------------------- 路径/键

    public static function staticRoot(string $batchId, ?string $pubStaticRoot = null): string
    {
        $root = $pubStaticRoot !== null && $pubStaticRoot !== ''
            ? \rtrim($pubStaticRoot, '/\\')
            : \rtrim((string)BP, '/\\') . \DIRECTORY_SEPARATOR . 'pub' . \DIRECTORY_SEPARATOR . 'static';

        return $root . \DIRECTORY_SEPARATOR . $batchId;
    }

    public static function entityRoot(string $batchId, ?string $entitiesRoot = null): string
    {
        if ($entitiesRoot !== null && $entitiesRoot !== '') {
            return \rtrim($entitiesRoot, '/\\') . \DIRECTORY_SEPARATOR . $batchId;
        }
        $generated = \defined('\Weline\Framework\App\Env::GENERATED_DIR')
            ? (string)\Weline\Framework\App\Env::GENERATED_DIR
            : \rtrim((string)BP, '/\\') . \DIRECTORY_SEPARATOR . 'generated';

        return \rtrim($generated, '/\\') . \DIRECTORY_SEPARATOR
            . \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths::ROOT_SEGMENT
            . \DIRECTORY_SEPARATOR . $batchId;
    }

    public static function pointerFile(): string
    {
        return \Weline\Framework\App\Env::scopedVarPath(\substr(self::POINTER_FILE_RELATIVE, \strlen('var/')));
    }

    /**
     * 部署换版后只保留当前主题世代。
     *
     * 新部署号目录从刚发布的平铺树生成（不从旧世代目录拷）。
     * 当前 `{code}/v{n}/{部署号}` 落地后，删掉该主题其余世代目录，并一次性丢掉旧 FPC。
     * 指针上没有 pair_segment 的主题不动。
     */
    public static function backfillThemePairForNewDeploy(string $pubStatic, string $newDeployId): int
    {
        $root = \rtrim($pubStatic, '/\\');
        if ($root === '' || $newDeployId === '' || !\is_dir($root)) {
            return 0;
        }
        // flat 契约：URL 不依赖世代目录，平铺树由发布管道原地覆盖；
        // 既不补代次目录，也绝不删除旧世代（边缘旧 HTML 引用必须继续 200）。
        if (\Weline\Framework\Deploy\StaticBuildId::isFlatMode()) {
            return 0;
        }
        $ready = 0;
        $map = self::pointerFileMap();
        foreach ($map as $row) {
            $pair = self::pairFromPointerRow(\is_array($row) ? $row : []);
            if ($pair === []) {
                continue;
            }
            [$themeCode, $versionNumber] = $pair;
            if (!self::seedThemePairFromNewDeploy($root, $themeCode, $versionNumber, $newDeployId)) {
                continue;
            }
            self::retireStaleThemePairDirs(
                $root,
                $themeCode,
                $versionNumber,
                $newDeployId,
                self::pinnedBuildsForPair($themeCode)
            );
            $ready++;
        }
        if ($ready > 0) {
            self::discardRetiredFpc();
        }

        return $ready;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{0:string,1:int}|[]
     */
    public static function pairFromPointerRow(array $row): array
    {
        $segment = \trim((string)($row['pair_segment'] ?? ''));
        if (\preg_match('#^([A-Za-z0-9_.-]+)/v([0-9]+)$#', $segment, $match) === 1) {
            $version = (int)$match[2];
            if ($version > 0) {
                return [$match[1], $version];
            }
        }

        return [];
    }

    /**
     * 当前世代目录不存在时，从本次部署平铺树生成。已有内容不覆盖。
     */
    public static function seedThemePairFromNewDeploy(
        string $pubStatic,
        string $themeCode,
        int $versionNumber,
        string $deployId,
    ): bool {
        if (!self::isSafePairIdentity($themeCode, $versionNumber, $deployId)) {
            return false;
        }
        $root = \rtrim($pubStatic, '/\\');
        $target = self::themePairDir($root, $themeCode, $versionNumber, $deployId);
        if (self::directoryHasFile($target)) {
            return true;
        }
        $flatWeline = $root . \DIRECTORY_SEPARATOR . $deployId . \DIRECTORY_SEPARATOR . 'Weline';
        if (!\is_dir($flatWeline)) {
            return false;
        }
        if (!\is_dir($target) && !@\mkdir($target, 0775, true) && !\is_dir($target)) {
            return false;
        }
        $themeSrc = $flatWeline . \DIRECTORY_SEPARATOR . 'Theme';
        if (\is_dir($themeSrc)) {
            self::hardLinkTree($themeSrc, $target . \DIRECTORY_SEPARATOR . 'Weline' . \DIRECTORY_SEPARATOR . 'Theme');
        }
        if ($themeCode !== 'Theme') {
            $designSrc = $flatWeline . \DIRECTORY_SEPARATOR . $themeCode;
            if (\is_dir($designSrc)) {
                self::hardLinkTree($designSrc, $target . \DIRECTORY_SEPARATOR . 'Weline' . \DIRECTORY_SEPARATOR . $themeCode);
            }
        }

        return self::directoryHasFile($target);
    }

    /**
     * 新世代目录已经有文件时，删除该主题 code 下其余版本和其余部署号。
     *
     * @param list<string> $keepBuildIds 额外保留的主题静态段（如指针上的 pinned 段），不得在部署换版时删掉
     */
    public static function retireStaleThemePairDirs(
        string $pubStatic,
        string $themeCode,
        int $versionNumber,
        string $deployId,
        array $keepBuildIds = [],
    ): int {
        if (!self::isSafePairIdentity($themeCode, $versionNumber, $deployId)) {
            return 0;
        }
        $keepBuildIds = \array_values(\array_filter(\array_map(
            static fn ($id): string => \strtolower(\trim((string)$id)),
            $keepBuildIds
        ), static fn (string $id): bool => \preg_match('/^[0-9a-f]{12}$/', $id) === 1));
        $root = \rtrim($pubStatic, '/\\');
        $keep = self::themePairDir($root, $themeCode, $versionNumber, $deployId);
        if (!self::directoryHasFile($keep)) {
            return 0;
        }
        $codeDir = $root . \DIRECTORY_SEPARATOR . $themeCode;
        $keepVersion = 'v' . $versionNumber;
        $removed = 0;
        foreach ((array)@\scandir($codeDir) as $versionDir) {
            if ($versionDir === '.' || $versionDir === '..' || \preg_match('/^v[0-9]+$/', (string)$versionDir) !== 1) {
                continue;
            }
            $versionPath = $codeDir . \DIRECTORY_SEPARATOR . $versionDir;
            if (!\is_dir($versionPath)) {
                continue;
            }
            if ($versionDir !== $keepVersion) {
                self::removeTreeStatic($versionPath);
                $removed++;
                continue;
            }
            foreach ((array)@\scandir($versionPath) as $deployDir) {
                if ($deployDir === '.' || $deployDir === '..' || $deployDir === $deployId) {
                    continue;
                }
                if (\in_array(\strtolower((string)$deployDir), $keepBuildIds, true)) {
                    continue;
                }
                $candidate = $versionPath . \DIRECTORY_SEPARATOR . $deployDir;
                if (!\is_dir($candidate)) {
                    continue;
                }
                self::removeTreeStatic($candidate);
                $removed++;
            }
        }

        return $removed;
    }

    /** @return array<string,mixed> 指针 map（batch_id → row） */
    private static function pointerFileMap(): array
    {
        $raw = @\file_get_contents(self::pointerFile());
        if (!\is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = \json_decode($raw, true);
        $map = \is_array($decoded) && \is_array($decoded['map'] ?? null) ? $decoded['map'] : [];
        $rows = [];
        foreach ($map as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $batchId = \trim((string)($row['batch_id'] ?? ''));
            if ($batchId !== '') {
                $rows[$batchId] = $row;
            }
        }

        return $rows;
    }

    /** @return list<string> 指针里属于该主题 code 的 pinned 静态段（部署换版时须保留） */
    private static function pinnedBuildsForPair(string $themeCode): array
    {
        $themeCode = \trim($themeCode);
        if ($themeCode === '') {
            return [];
        }
        $out = [];
        foreach (self::pointerFileMap() as $row) {
            $pair = \trim((string)($row['pair_segment'] ?? ''));
            if ($pair === '' || !\str_starts_with($pair, $themeCode . '/v')) {
                continue;
            }
            $build = \strtolower(\trim((string)($row['static_build'] ?? '')));
            if (\preg_match('/^[0-9a-f]{12}$/', $build) === 1) {
                $out[$build] = true;
            }
        }

        return \array_keys($out);
    }

    /**
     * 该主题是否已经有生效的代次指针。
     *
     * 首次安装 / 从未走过 theme:update 的站点没有指针，主题产物必须就地固化；
     * 已进入代次机制的站点可以延后到 theme:update 构建，避免系统更新窗内改线上主题字节。
     */
    public static function hasPointerForTheme(int $themeId): bool
    {
        if ($themeId < 1) {
            return false;
        }
        foreach (self::pointerFileMap() as $row) {
            if ((int)($row['theme_id'] ?? 0) === $themeId) {
                return true;
            }
        }
        try {
            $env = \Weline\Framework\App\Env::getInstance();
            $map = $env->getConfig(self::CONFIG_CURRENT_MAP, []);
            if (!\is_array($map)) {
                return false;
            }
            foreach ($map as $row) {
                if (\is_array($row) && (int)($row['theme_id'] ?? 0) === $themeId) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    private static function themePairDir(string $root, string $themeCode, int $versionNumber, string $deployId): string
    {
        return $root . \DIRECTORY_SEPARATOR . $themeCode . \DIRECTORY_SEPARATOR
            . 'v' . $versionNumber . \DIRECTORY_SEPARATOR . $deployId;
    }

    private static function isSafePairIdentity(string $themeCode, int $versionNumber, string $deployId): bool
    {
        return \preg_match('/^[A-Za-z0-9_.-]+$/', $themeCode) === 1
            && $themeCode !== '.'
            && $themeCode !== '..'
            && $versionNumber > 0
            && \preg_match('/^[0-9a-f]{12}$/', $deployId) === 1;
    }

    private static function directoryHasFile(string $dir): bool
    {
        if (!\is_dir($dir)) {
            return false;
        }
        $stack = [$dir];
        while ($stack !== []) {
            $current = (string)\array_pop($stack);
            foreach ((array)@\scandir($current) as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $current . \DIRECTORY_SEPARATOR . $item;
                if (\is_file($path) || \is_link($path)) {
                    return true;
                }
                if (\is_dir($path)) {
                    $stack[] = $path;
                }
            }
        }

        return false;
    }

    /**
     * 新世代已生效后翻转 live 到空世代。
     *
     * 2026-12-01（P1-A，pm 裁决）：**不再调 discardAllButLive()**——旧世代留存
     * 是 previous-generation soft-serve 风暴吸收器的供给侧（A1 评估：rotate+discard
     * 配对令每次主题发布后旧世代叶全灭，发布窗口 cold rebuild 风暴无叶可吸）。
     * 留存上限由 rotation GC（RETAIN_EXPIRED_GENERATIONS）+ 7 天 FpcGenerationGc
     * cron 双重兜底；毒叶风险由跨代定向 purge（语义单一裁决③）覆盖，不靠灭绝。
     * 磁盘水位由 assertDiskHeadroomForExtraGeneration 按生产实测（468MB/代）守卫。
     */
    private static function discardRetiredFpc(): void
    {
        try {
            \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::rotateToEmptyGeneration();
        } catch (\Throwable) {
            // 磁盘世代翻不动时，下面的缓存池清理仍然要做。
        }
        try {
            $cleaner = ObjectManager::getInstance(\Weline\Theme\Service\ThemeRuntimeCacheCleaner::class);
            $cleaner->clearAllThemeRelatedCaches(null, 'theme_pair_only_current');
        } catch (\Throwable) {
            // 池清理失败不回滚已经落地的新世代目录。
        }
    }

    /** 递归硬链接树（目标存在则先删）。 */
    private static function hardLinkTree(string $src, string $dst): void
    {
        foreach ((array)@scandir($src) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $from = $src . DIRECTORY_SEPARATOR . $item;
            $to = $dst . DIRECTORY_SEPARATOR . $item;
            if (\is_dir($from) && !\is_link($from)) {
                if (!\is_dir($to) && !@mkdir($to, 0775, true) && !\is_dir($to)) {
                    continue;
                }
                self::hardLinkTree($from, $to);
                continue;
            }
            if (\is_link($to) || \is_file($to)) {
                @\unlink($to);
            }
            if (!@link($from, $to)) {
                @\copy($from, $to);
            }
        }
    }

    public static function pointerConfigKey(int $websiteId, int $themeId, string $area = self::AREA_FRONTEND): string
    {
        return \max(0, $websiteId) . '|' . \max(0, $themeId) . '|' . \trim($area);
    }

    /**
     * 主题静态构建号：已有 12 位部署号则沿用；否则由批次 ID 稳定派生 12 位 hex。
     * 不写全局 `pub/static/.build.json`。
     */
    public static function themeStaticBuildId(string $batchId, string $deployId = ''): string
    {
        $deployId = \strtolower(\trim($deployId));
        if (\preg_match('/^[0-9a-f]{12}$/', $deployId) === 1) {
            return $deployId;
        }
        $batchId = \trim($batchId);
        if ($batchId === '') {
            return '';
        }

        return \substr(\hash('sha256', $batchId), 0, 12);
    }

    /**
     * 本次 promote 要把主题静态落到哪个 12 位段。
     *
     * 默认由批次 ID 派生（每次换代换目录，旧目录留到 GC，避免原地覆盖正在服务的字节）。
     * Env `theme_update_pinned_static_build=false` 回到旧行为：沿用部署构建号、原地镜像。
     */
    public static function pinnedStaticBuildForBatch(string $batchId): string
    {
        if (!self::pinnedStaticBuildEnabled()) {
            return '';
        }
        // flat 单权威树没有主题静态段：沿用部署构建号，避免指针指向不存在的段
        try {
            if (\Weline\Framework\Deploy\StaticBuildId::isFlatMode()) {
                return '';
            }
        } catch (\Throwable) {
            // StaticBuildId 不可用：按非 flat 处理
        }

        return self::themeStaticBuildId($batchId, '');
    }

    /** 是否启用「每次换代换主题静态段」；关掉即回到沿用部署构建号的旧行为。 */
    public static function pinnedStaticBuildEnabled(): bool
    {
        try {
            return (bool)\Weline\Framework\App\Env::getInstance()
                ->getConfig('theme_update_pinned_static_build', true);
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return array{batch_id:string,static_ns:string,entity_root:string,theme_prefix:string,epoch:int} */
    public static function pointerConfigValue(ThemeUpdateBatch $batch, int $epoch): array
    {
        $manifest = $batch->getManifest();

        return [
            'batch_id' => $batch->getBatchId(),
            'static_ns' => (string)$batch->getData(ThemeUpdateBatch::schema_fields_STATIC_NS),
            'entity_root' => (string)$batch->getData(ThemeUpdateBatch::schema_fields_ENTITY_ROOT),
            'theme_prefix' => \trim((string)($manifest['theme_prefix'] ?? '')),
            'epoch' => \max(1, $epoch),
            'theme_id' => \max(0, (int)$batch->getData(ThemeUpdateBatch::schema_fields_THEME_ID)),
        ];
    }

    // ---------------------------------------------------- 就地发布的静态代次

    /**
     * 就地发布（dev 增量）后推进主题静态发布代次 `static_build`。
     *
     * 只改指针里这一行的 `static_build`：`batch_id` / `epoch` / `static_ns` / `entity_root` /
     * `pair_segment` 原样保留，所以主题"业务版本"不变，但 `pageGeneration()` 与资源
     * `?v=` 会跟着换 → FPC 页桶与浏览器缓存一起失效。
     *
     * @return array{changed:bool,static_build:string,reason:string}
     */
    public function refreshInPlaceStaticBuild(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND): array
    {
        $key = self::pointerConfigKey($websiteId, $themeId, $area);
        $doc = self::rawPointerDocument();
        $map = (array)($doc['map'] ?? []);
        $row = $map[$key] ?? null;

        $prefix = \is_array($row) ? \trim((string)($row['theme_prefix'] ?? '')) : '';
        $fingerprint = '';
        if ($prefix !== '') {
            $root = \rtrim((string)BP, '/\\') . \DIRECTORY_SEPARATOR . 'pub' . \DIRECTORY_SEPARATOR
                . 'static' . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, \trim($prefix, '/'));
            $fingerprint = ThemeStaticTreeFingerprint::compute($root);
        }

        $plan = self::planInPlaceStaticBuild($row, $fingerprint);
        if ($plan['changed'] !== true) {
            return $plan;
        }

        $row['static_build'] = $plan['static_build'];
        $map[$key] = $row;
        $epoch = \max(0, (int)($doc['epoch'] ?? 0));
        $this->writePointerFile($map, $epoch);
        try {
            $env = Env::getInstance();
            $env->setConfig(self::CONFIG_CURRENT_MAP, $map);
            $env->setConfig(self::CONFIG_EPOCH, $epoch);
        } catch (\Throwable) {
            // Env 写失败不影响指针文件（渲染期会回读指针）
        }
        ThemeUpdateRuntime::reset();
        // 2026-11-01（定论 14 入口划分）：**就地固化不属于"主题发版"**，不得推进 theme_generation。
        // 这里指针的 pair_segment 没变（dev 模式就地固化不改版本号），拿它去 stage/promote
        // 会把 active 拉回旧代次（实测把 active 从 v281 拉回 v276）。
        // 代次由真正的主题发版（commitPointer/promote）或系统更新（upgrade_after）推进；
        // 本路径只负责换静态指针 + 清缓存。
        // 2026-11-01：发布后把 FPC 页桶指到新代次，nginx 直接读 pg/current 就能拿到新 HTML；
        // 同时清主题相关缓存。静态资源不再依赖版本号，失效靠这条链路。
        try {
            \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::alignWriteBaseToCurrentPageGeneration();
        } catch (\Throwable) {
            // 页桶重指失败不影响指针写入，下次请求仍会按新 token 落盘
        }
        $this->invalidateThemeCaches($themeId, 'static_build_refresh');
        // 静态被就地覆盖（不再换文件名/版本号）：必须清掉 WLS worker 里的静态字节缓存，
        // 否则旧字节会按「1 年有效期」继续返回。Marker: tu-clear-wls-static-cache-v1
        $this->clearWlsStaticCaches($themeId);
        $this->purgeCdnStaticCache($themeId);

        return $plan;
    }

    /**
     * 通知 WLS 各实例清静态/内存缓存（`cache_clear` 控制命令 → worker `__CLEAR_CACHE__`）。
     * WLS 未运行或控制面不可用时静默跳过：命名路由静态本就按 mtime 校验，不会一直回旧字节。
     */
    private function clearWlsStaticCaches(int $themeId): void
    {
        try {
            $names = [];
            $instancesRoot = \rtrim((string)BP, '/\\') . '/var/server/instances';
            foreach ((array)@\scandir($instancesRoot) as $file) {
                if (!\is_string($file) || !\str_ends_with($file, '.json')) {
                    continue;
                }
                $names[] = \substr($file, 0, -\strlen('.json'));
            }
            if ($names === []) {
                return;
            }
            $gateway = ObjectManager::getInstance(\Weline\Server\Service\Control\IpcControlGateway::class);
            foreach ($names as $name) {
                try {
                    $gateway->cacheClear($name, 3.0);
                } catch (\Throwable) {
                    // 该实例不可达时跳过
                }
            }
        } catch (\Throwable) {
            // 控制面不可用（纯 CLI/离线）：静态按 mtime 校验兜底
        }
    }

    /**
     * 清理该主题静态资源的 CDN 边缘缓存（2026-11-01 用户指定：主题更新要清静态 CDN）。
     *
     * 按站点已绑定的公网入口，把 `/static/{themeCode}` 前缀交给 CDN 适配器；无 CDN/未绑定域名时静默跳过。
     */
    private function purgeCdnStaticCache(int $themeId): void
    {
        $themeCode = self::themeCodeForId($themeId);
        if ($themeCode === '') {
            return;
        }
        try {
            $theme = ObjectManager::getInstance(\Weline\Theme\Model\Theme::class)->load($themeId);
            $websiteId = \max(0, (int)$theme->getData('website_id'));
            $urls = [];
            foreach (['https://' . $themeCode . '.test.weline.com'] as $base) {
                $urls[] = $base . '/static/' . $themeCode;
            }
            ObjectManager::getInstance(\Weline\Cdn\Service\CachePurger::class)
                ->purgeWebsiteScope($websiteId, $urls);
        } catch (\Throwable) {
            // CDN 未配置或不可用：不清也不阻塞发布
        }
    }

    /** 主题 ID → 静态命名空间里的主题 code（如 hanfu）。 */
    private static function themeCodeForId(int $themeId): string
    {
        try {
            $theme = ObjectManager::getInstance(\Weline\Theme\Model\Theme::class)->load($themeId);
            $name = \trim((string)$theme->getData('code'));
            if ($name === '') {
                $name = \trim((string)$theme->getData('name'));
            }

            return $name;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 纯决策：是否需要用新指纹替换 `static_build`。不碰文件与 DB，便于单测。
     *
     * @param array<string,mixed>|null $row 指针里该主题那一行
     * @return array{changed:bool,static_build:string,reason:string}
     */
    public static function planInPlaceStaticBuild(?array $row, string $fingerprint): array
    {
        if (!\is_array($row) || \trim((string)($row['batch_id'] ?? '')) === '') {
            return ['changed' => false, 'static_build' => '', 'reason' => 'no_pointer'];
        }
        if (\trim((string)($row['theme_prefix'] ?? '')) === '') {
            return ['changed' => false, 'static_build' => '', 'reason' => 'no_theme_prefix'];
        }
        $fingerprint = \strtolower(\trim($fingerprint));
        if (\preg_match('/^[0-9a-f]{12}$/', $fingerprint) !== 1) {
            return ['changed' => false, 'static_build' => '', 'reason' => 'empty_tree'];
        }
        $current = \strtolower(\trim((string)($row['static_build'] ?? '')));
        if ($current === $fingerprint) {
            return ['changed' => false, 'static_build' => $fingerprint, 'reason' => 'unchanged'];
        }

        return ['changed' => true, 'static_build' => $fingerprint, 'reason' => 'updated'];
    }

    /** 原样读指针文件（保留 `{site}|{theme}|{area}` 键，不用 batch_id 重建）。 */
    private static function rawPointerDocument(): array
    {
        $raw = @\file_get_contents(self::pointerFile());
        if (!\is_string($raw) || $raw === '') {
            return ['epoch' => 0, 'map' => []];
        }
        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded)) {
            return ['epoch' => 0, 'map' => []];
        }

        return [
            'epoch' => \max(0, (int)($decoded['epoch'] ?? 0)),
            'map' => \is_array($decoded['map'] ?? null) ? $decoded['map'] : [],
        ];
    }

    // ---------------------------------------------------------------- 构建

    public function createBatch(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND): ThemeUpdateBatch
    {
        if ($themeId < 1) {
            throw new \InvalidArgumentException('theme_update_theme_id_invalid');
        }
        $batchId = ThemeUpdatePointerPlanner::newBatchId(new \DateTimeImmutable(), \bin2hex(\random_bytes(3)));

        foreach ([self::staticRoot($batchId), self::entityRoot($batchId)] as $dir) {
            if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
                throw new \RuntimeException('theme_update_batch_dir_failed: ' . $dir);
            }
        }

        $this->batch->reset()->clearData()->setData([
            ThemeUpdateBatch::schema_fields_BATCH_ID => $batchId,
            ThemeUpdateBatch::schema_fields_WEBSITE_ID => \max(0, $websiteId),
            ThemeUpdateBatch::schema_fields_THEME_ID => $themeId,
            ThemeUpdateBatch::schema_fields_AREA => $area,
            ThemeUpdateBatch::schema_fields_STATIC_NS => $batchId,
            ThemeUpdateBatch::schema_fields_ENTITY_ROOT => $batchId,
            ThemeUpdateBatch::schema_fields_STATUS => ThemeUpdateBatch::STATUS_BUILDING,
            ThemeUpdateBatch::schema_fields_FILE_COUNT => 0,
        ])->save();

        return $this->batch;
    }

    /**
     * 使用已经定下的版本号。号已存在则不另开一版。
     */
    public function ensureBuilding(int $themeId, string $batchId, int $websiteId = 0, string $area = self::AREA_FRONTEND): void
    {
        if ($themeId < 1) {
            throw new \InvalidArgumentException('theme_update_theme_id_invalid');
        }
        if (!ThemeUpdatePointerPlanner::isBatchIdValid($batchId)) {
            throw new \InvalidArgumentException('theme_update_batch_id_invalid');
        }
        foreach ([self::staticRoot($batchId), self::entityRoot($batchId)] as $dir) {
            if (!\is_dir($dir) && !\mkdir($dir, 0775, true) && !\is_dir($dir)) {
                throw new \RuntimeException('theme_update_batch_dir_failed: ' . $dir);
            }
        }
        $found = $this->batch->reset()->clearQuery()
            ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $batchId)
            ->find()
            ->fetch();
        if ($found instanceof ThemeUpdateBatch && $found->getBatchId() !== '') {
            return;
        }
        $this->batch->reset()->clearData()->setData([
            ThemeUpdateBatch::schema_fields_BATCH_ID => $batchId,
            ThemeUpdateBatch::schema_fields_WEBSITE_ID => \max(0, $websiteId),
            ThemeUpdateBatch::schema_fields_THEME_ID => $themeId,
            ThemeUpdateBatch::schema_fields_AREA => $area,
            ThemeUpdateBatch::schema_fields_STATIC_NS => $batchId,
            ThemeUpdateBatch::schema_fields_ENTITY_ROOT => $batchId,
            ThemeUpdateBatch::schema_fields_STATUS => ThemeUpdateBatch::STATUS_BUILDING,
            ThemeUpdateBatch::schema_fields_FILE_COUNT => 0,
        ])->save();
    }

    /**
     * 写入清单并落状态：verify.ok === true → verified，否则 failed（指针不会指向 failed）。
     *
     * @param array<string,mixed> $manifest
     */
    public function finishBuild(string $batchId, array $manifest): ThemeUpdateBatch
    {
        $batch = $this->loadBatch($batchId);
        $ok = ($manifest['verify']['ok'] ?? false) === true;
        $fileCount = (int)($manifest['entity_files'] ?? 0) + (int)($manifest['static_files'] ?? 0);

        $batch->setData([
            ThemeUpdateBatch::schema_fields_MANIFEST_JSON => \json_encode(
                $manifest,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            ThemeUpdateBatch::schema_fields_FILE_COUNT => $fileCount,
            ThemeUpdateBatch::schema_fields_STATUS => $ok
                ? ThemeUpdateBatch::STATUS_VERIFIED
                : ThemeUpdateBatch::STATUS_FAILED,
            ThemeUpdateBatch::schema_fields_VERIFIED_TIME => $ok ? \date('Y-m-d H:i:s') : null,
        ])->save();

        return $batch;
    }

    // ---------------------------------------------------------------- 切换

    /**
     * 指针切换成功后，缓存失效/边缘清理/自动回收的失败不回滚指针，而是放进 post_switch_errors 交给调用方报错。
     *
     * @return array{current:string,previous:string,epoch:int,post_switch_errors:list<string>}
     */
    public function promote(string $batchId): array
    {
        $batch = $this->loadBatch($batchId);
        if (!$batch->isServable() || !$batch->isManifestVerified()) {
            throw new \RuntimeException('theme_update_batch_not_servable: ' . $batchId);
        }

        $themeId = (int)$batch->getData(ThemeUpdateBatch::schema_fields_THEME_ID);
        $websiteId = (int)$batch->getData(ThemeUpdateBatch::schema_fields_WEBSITE_ID);
        $area = (string)$batch->getData(ThemeUpdateBatch::schema_fields_AREA);
        $row = $this->findPointerRow($websiteId, $themeId, $area);
        $state = $row === null
            ? ['current' => '', 'previous' => '', 'epoch' => 0]
            : $row->toState();

        $next = ThemeUpdatePointerPlanner::planPromote($state, $batchId);
        $timings = [];
        $lapAt = \microtime(true);
        $lap = static function (string $phase) use (&$timings, &$lapAt): void {
            $now = \microtime(true);
            $timings[$phase] = \round($now - $lapAt, 3);
            $lapAt = $now;
        };
        $pinnedBuild = self::pinnedStaticBuildForBatch($batchId);
        $this->commitPointer($row, $websiteId, $themeId, $area, $next, (int)$state['epoch'], $batchId);
        $this->persistPointerConfig($websiteId, $themeId, $area, $batch, $next['epoch'], $pinnedBuild);
        $lap('pointer');
        $this->promotePageGenerationForThemeRelease($themeId, $websiteId, $area, $batchId);
        $lap('page_generation');
        $this->mirrorThemeStaticToDeploy($batchId, $pinnedBuild);
        $lap('mirror_static');
        // Batch promote writes theme statics into the live tree, but `theme:update` never
        // ran the framework-side static compile (`deploy:upgrade` does): weline-core.js
        // merge, the static build id, and the incomplete-generation heal. Without it the
        // promoted generation kept the previous core bundle, so `data-weline-load`
        // widget scripts (store music, currency, cart …) silently stopped loading.
        // Must run AFTER the mirror so the build id covers the freshly mirrored files.
        $this->compileStaticRuntime();
        $lap('static_runtime');
        $this->rotateStorefrontHtmlGeneration();
        $lap('rotate_html');
        // rotate 把 live 翻到空世代，pg/current 由第一个请求按 worker 的
        // pageGenerationToken() 重新初始化（请求期唯一写入权，见 FpcHtmlDiskStore::pageDirectory）。
        $errors = $this->invalidateThemeCaches($themeId, 'theme_update_promote');
        $lap('invalidate_caches');
        // 自动回收历史代次，避免批次目录无界增长（失败不影响切换，但必须上报）
        try {
            // 自动 GC 只删目录，不再重复清缓存（promote 本身已清过）
            $this->gc($themeId, $websiteId, $area, $this->keepBatches(), false, false);
        } catch (\Throwable $e) {
            $errors[] = 'gc: ' . \get_class($e) . ': ' . $e->getMessage();
        }
        $lap('gc');

        return $next + ['post_switch_errors' => $errors, 'timings' => $timings];
    }

    /**
     * 主题发版推进 publish_state 的主题代次（`theme_generation`，即 w_pg 页代次车道）。
     *
     * 注意：这不是 `themePublishedVersionId`（Scope 已发布版本轴，仅编辑器发布换代）。
     * 店面 HTML 世代身份是前者，而客户端「更新到最新版本」的恢复车道用
     * `w_pg` = hash(GenerationRegistry::generationUid())。若 `theme_generation`
     * 一直为空，主题发版后 generationUid 不变 → w_pg 不变 → 按钮只会反复取回同一份
     * 旧世代 HTML（409 死循环，2026-12-17 specpartssupply 实测）。
     *
     * 与 rollback 口径一致：stage 只写 target，promote 校验页桶存在后切 active。
     * 失败不影响主题切换本身（旧 active 继续服务），由下一次发版/系统更新补齐。
     */
    private function promotePageGenerationForThemeRelease(int $themeId, int $websiteId, string $area, string $batchId): void
    {
        try {
            if (!\class_exists(ThemeReleaseManager::class)) {
                return;
            }
            $pair = $this->themePairSegment($batchId);
            if ($pair === []) {
                return;
            }
            $generation = self::releaseGenerationSegment($pair[0] . '/v' . $pair[1], $batchId);
            if ($generation === '') {
                return;
            }
            // 页桶必须真实存在：复用当前正在服务的 token（新桶由渲染按新 token 产出）。
            $token = \Weline\Framework\Deploy\PublishStateStore::existingPageToken();
            if ($token === '') {
                $token = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::pageGenerationToken();
            }
            ThemeReleaseManager::stage($themeId, $websiteId, $area, $generation, 'theme', $token);
            ThemeReleaseManager::promote($themeId, $websiteId, $area);
            ThemeUpdateRuntime::reset();
        } catch (\Throwable) {
            // 代次推进失败不影响主题切换；active 保持旧值，下次发版再试。
        }
    }

    /**
     * publish_state 的主题代次段：`{theme}/v{n}~{batch_id}`。
     *
     * 必须带批次：同一已发布版本号下的第二次 theme:update 若只写回 `{theme}/v{n}`，
     * generationUid 与 w_pg 都不变，「更新到最新版本」会再次落回旧页桶。
     */
    public static function releaseGenerationSegment(string $pairSegment, string $batchId): string
    {
        $pair = \trim($pairSegment);
        $batch = \trim($batchId);
        if ($pair === '') {
            return '';
        }

        return $batch === '' ? $pair : $pair . '~' . $batch;
    }

    /**
     * @return array{current:string,previous:string,epoch:int,post_switch_errors:list<string>}
     */
    public function rollback(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND): array
    {
        $row = $this->loadPointerRow($websiteId, $themeId, $area);
        if ($row === null) {
            throw new \RuntimeException('theme_update_pointer_missing');
        }
        $state = $row->toState();
        $next = ThemeUpdatePointerPlanner::planRollback($state);
        $batch = $this->loadBatch($next['current']);
        if (!$batch->isRollbackEligible() || !$batch->isManifestVerified()) {
            throw new \RuntimeException('theme_update_rollback_batch_not_servable: ' . $next['current']);
        }

        $this->commitPointer($row, $websiteId, $themeId, $area, $next, (int)$state['epoch'], $next['current']);
        $pinnedBuild = self::pinnedStaticBuildForBatch($next['current']);
        $this->persistPointerConfig($websiteId, $themeId, $area, $batch, $next['epoch'], $pinnedBuild);
        $this->mirrorThemeStaticToDeploy($next['current'], $pinnedBuild);
        $this->compileStaticRuntime();
        $this->rotateStorefrontHtmlGeneration();
        // 2026-11-01（Task 0.2）：回滚也必须经权威号，且用 rollback kind 显式允许倒退；
        // 单调保护只挡"普通发版误退代"，不放行真正的回滚。
        try {
            $pairSegment = \trim((string)($batch->getData('pair_segment') ?? ''));
            if ($pairSegment === '') {
                $pairSegment = \trim((string)$next['current']);
            }
            // 与 promote 同口径带上批次：回滚到旧批次也必须让 w_pg 换代。
            $pairSegment = self::releaseGenerationSegment($pairSegment, $next['current']);
            if ($pairSegment !== '' && \class_exists(ThemeReleaseManager::class)) {
                $liveToken = \Weline\Framework\Deploy\PublishStateStore::existingPageToken();
                if ($liveToken === '') {
                    $liveToken = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::pageGenerationToken();
                }
                \Weline\Framework\Deploy\PublishStateStore::stageTarget(
                    $websiteId,
                    $themeId,
                    $area,
                    \Weline\Framework\Deploy\StaticBuildId::current(),
                    $pairSegment,
                    $liveToken,
                    ThemeReleaseManager::ROLLBACK_KIND
                );
                \Weline\Framework\Deploy\PublishStateStore::promoteTarget($websiteId, $themeId, $area);
            }
        } catch (\Throwable) {
            // 权威号推进失败不影响回滚结果（active 保持旧值）
        }

        return $next + ['post_switch_errors' => $this->invalidateThemeCaches($themeId, 'theme_update_rollback')];
    }

    // ---------------------------------------------------------------- 查询/GC

    /** @return list<ThemeUpdateBatch> */
    public function listBatches(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND, int $limit = 50): array
    {
        $rows = $this->batch->reset()->clearQuery()
            ->where(ThemeUpdateBatch::schema_fields_THEME_ID, $themeId)
            ->where(ThemeUpdateBatch::schema_fields_WEBSITE_ID, \max(0, $websiteId))
            ->where(ThemeUpdateBatch::schema_fields_AREA, $area)
            ->order(ThemeUpdateBatch::schema_fields_CREATE_TIME, 'DESC')
            ->limit(\max(1, $limit))
            ->select()
            ->fetchArray();

        return \is_array($rows) ? \array_values($rows) : [];
    }

    /** 当前库里该主题指针的切换世代（店面世代编码的 `.e{epoch}` 段）；无指针为 0。 */
    public function pointerEpoch(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND): int
    {
        $row = $this->findPointerRow(\max(0, $websiteId), $themeId, $area);

        return $row === null ? 0 : (int)($row->toState()['epoch'] ?? 0);
    }

    /** @return array{current:string,previous:string,epoch:int} */
    public function pointerState(int $themeId, int $websiteId = 0, string $area = self::AREA_FRONTEND): array
    {
        $row = $this->findPointerRow(\max(0, $websiteId), $themeId, $area);
        $state = $row?->toState() ?? [];

        return [
            'current' => (string)($state['current'] ?? ''),
            'previous' => (string)($state['previous'] ?? ''),
            'epoch' => (int)($state['epoch'] ?? 0),
        ];
    }

    /** 批次清单记录的构建输入摘要；旧批次（摘要口径之前建的）为空串。 */
    public function batchSourceDigest(string $batchId): string
    {
        return (string)($this->loadBatch($batchId)->getManifest()['source_digest'] ?? '');
    }

    /** 本机磁盘上该批次的静态根与实体根是否都有产物（库里有行不代表本机有文件）。 */
    public static function hasLocalArtifacts(string $batchId): bool
    {
        foreach ([self::staticRoot($batchId), self::entityRoot($batchId)] as $dir) {
            if (!\is_dir($dir)) {
                return false;
            }
            $entries = \scandir($dir);
            if ($entries === false || \count($entries) <= 2) {
                return false;
            }
        }

        return true;
    }

    /**
     * 本机补齐「已是当前指针」的批次后，做 promote 的本机部署侧动作（镜像主题静态 + 静态运行时编译），
     * 不动指针、不换世代、不轮转 HTML 世代。
     */
    public function realizeCurrentLocally(string $batchId): void
    {
        $batch = $this->loadBatch($batchId);
        $themeId = (int)$batch->getData(ThemeUpdateBatch::schema_fields_THEME_ID);
        $websiteId = (int)$batch->getData(ThemeUpdateBatch::schema_fields_WEBSITE_ID);
        $area = (string)$batch->getData(ThemeUpdateBatch::schema_fields_AREA);
        if ($this->pointerState($themeId, $websiteId, $area)['current'] !== $batchId) {
            throw new \RuntimeException('theme_update_realize_not_current: ' . $batchId);
        }
        $this->mirrorThemeStaticToDeploy($batchId, self::pinnedStaticBuildForBatch($batchId));
        $this->compileStaticRuntime();
    }

    /**
     * 删除历史代次（永不删当前与回滚目标）。
     *
     * @return list<string> 已删除的代次ID
     */
    public function gc(
        int $themeId,
        int $websiteId = 0,
        string $area = self::AREA_FRONTEND,
        int $keep = ThemeUpdatePointerPlanner::DEFAULT_KEEP,
        bool $purgeArtifacts = true,
        bool $invalidateCaches = true
    ): array
    {
        $row = $this->loadPointerRow($websiteId, $themeId, $area);
        $state = $row?->toState() ?? ['current' => '', 'previous' => '', 'epoch' => 0];

        $deleted = [];
        // 代次表可能远超一页（listBatches 单次上限 200）：删完一页再取下一页，直到没有可删。
        // 轮数上限只用于防止「删了却还在」的异常空转。
        for ($round = 0; $round < 100; $round++) {
            $rows = $this->listBatches($themeId, $websiteId, $area, 200);
            $drop = ThemeUpdatePointerPlanner::planGc($rows, $state['current'], $state['previous'], $keep);
            if ($drop === []) {
                break;
            }
            foreach ($drop as $batchId) {
                $this->purgeBatchDirs($batchId);
                // delete() 内部已执行 fetch()：不能再串 ->fetch()（删除不落地）；
                // 并且必须先 clearData()，否则共享 Model 上残留的已加载主键会让删除走 PK 而不是 batch_id。
                $this->batch->reset()->clearData()->clearQuery()
                    ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $batchId)
                    ->delete();
                $deleted[] = $batchId;
            }
        }

        // 被删代次的静态前缀可能仍被店面缓存/编译产物引用 → 定向失效 + 清理，避免出现 404 资源
        if ($deleted !== []) {
            // 产物扫描很重（遍历 generated/complicate + var/cache）；自动 GC 不做，
            // 需要时用 `theme:update gc --purge-artifacts` 手动清理。
            if ($purgeArtifacts) {
                $this->purgeArtifactReferences($deleted);
            }
            if ($invalidateCaches) {
                $errors = $this->invalidateThemeCaches($themeId, 'theme_update_gc');
                if ($errors !== []) {
                    throw new \RuntimeException(
                        'theme_update_gc_cache_invalidation_failed (deleted: ' . \implode(', ', $deleted) . '): '
                        . \implode(' | ', $errors)
                    );
                }
            }
        }
        // pinned 模式：每代一个主题静态段，旧段由 GC 回收（promote 不再立即删）
        $this->retireStalePairBuildDirs($state['current'], $keep);

        return $deleted;
    }

    /**
     * 全量 GC：代次表里存在的每个 (theme_id, website_id, area) 范围按同一口径回收。
     *
     * 不指定主题时的唯一入口（CLI `theme:update gc` 与定时任务共用）：
     * - 有在飞构建/切换的范围整段跳过，不删它正在用的代次；
     * - dry-run 只算删除计划，不落盘不落库。
     *
     * @param int|null $themeId 只处理该主题；null = 全部主题
     * @param int|null $websiteId 只处理该站点；null = 全部站点
     * @param string|null $area 只处理该区域；null = 全部区域
     * @return array<string, array{theme_id:int, website_id:int, area:string, planned:list<string>, deleted:list<string>, skipped:string}>
     */
    public function gcAllScopes(
        int $keep = ThemeUpdatePointerPlanner::DEFAULT_KEEP,
        bool $purgeArtifacts = true,
        bool $invalidateCaches = true,
        bool $dryRun = false,
        ?int $themeId = null,
        ?int $websiteId = null,
        ?string $area = null
    ): array {
        $rows = $this->batch->reset()->clearQuery()
            ->select(\implode(',', [
                ThemeUpdateBatch::schema_fields_THEME_ID,
                ThemeUpdateBatch::schema_fields_WEBSITE_ID,
                ThemeUpdateBatch::schema_fields_AREA,
            ]))
            ->fetchArray();
        $scopes = [];
        foreach ((array)$rows as $row) {
            $ownerTheme = (int)($row[ThemeUpdateBatch::schema_fields_THEME_ID] ?? 0);
            $ownerWebsite = (int)($row[ThemeUpdateBatch::schema_fields_WEBSITE_ID] ?? 0);
            $ownerArea = (string)($row[ThemeUpdateBatch::schema_fields_AREA] ?? '');
            if ($ownerTheme < 1 || $ownerArea === '') {
                continue;
            }
            if (($themeId !== null && $ownerTheme !== $themeId)
                || ($websiteId !== null && $ownerWebsite !== $websiteId)
                || ($area !== null && $ownerArea !== $area)) {
                continue;
            }
            $scopes[$ownerTheme . '|' . $ownerWebsite . '|' . $ownerArea] = [
                'theme_id' => $ownerTheme,
                'website_id' => $ownerWebsite,
                'area' => $ownerArea,
            ];
        }
        \ksort($scopes);

        $flights = ObjectManager::getInstance(ThemeUpdateFlightRunner::class);
        $results = [];
        foreach ($scopes as $key => $scope) {
            $flightScope = ThemeUpdateFlight::scopeForTheme($scope['theme_id']);
            if ($flights->isHeld($flightScope)) {
                $results[$key] = $scope + ['planned' => [], 'deleted' => [], 'skipped' => 'in_flight'];
                continue;
            }
            if (!$dryRun) {
                // 未被持有的陈旧 active/tail 号先清掉：它们可能正指向马上要删的代次，
                // 留着会让下一次构建复用已回收的 batch。
                $flights->resetIfIdle($flightScope);
            }
            if ($dryRun) {
                $pointer = $this->loadPointerRow($scope['website_id'], $scope['theme_id'], $scope['area']);
                $state = $pointer?->toState() ?? ['current' => '', 'previous' => '', 'epoch' => 0];
                $planned = ThemeUpdatePointerPlanner::planGc(
                    $this->listBatches($scope['theme_id'], $scope['website_id'], $scope['area'], 200),
                    $state['current'],
                    $state['previous'],
                    $keep
                );
                $results[$key] = $scope + ['planned' => $planned, 'deleted' => [], 'skipped' => ''];
                continue;
            }
            $deleted = $this->gc(
                $scope['theme_id'],
                $scope['website_id'],
                $scope['area'],
                $keep,
                $purgeArtifacts,
                $invalidateCaches
            );
            $results[$key] = $scope + ['planned' => $deleted, 'deleted' => $deleted, 'skipped' => ''];
        }

        return $results;
    }

    /**
     * 回收主题静态段：删掉已不是当前版本的其他 `v*`，当前版本内保留当前段 + 最近 `$keep` 段。
     * 只删 `pub/static/{code}/v{版本}/` 下的目录，不碰部署构建树与其它命名空间。
     */
    private function retireStalePairBuildDirs(string $currentBatchId, int $keep): int
    {
        if (!self::pinnedStaticBuildEnabled() || $currentBatchId === '') {
            return 0;
        }
        // flat 单权威树没有主题静态段，不参与段回收
        if (\Weline\Framework\Deploy\StaticBuildId::isFlatMode()) {
            return 0;
        }
        $pair = $this->themePairSegment($currentBatchId);
        if ($pair === []) {
            return 0;
        }
        [$themeCode, $versionNumber] = $pair;
        $pubStatic = rtrim((string)PUB, '/\\') . \DIRECTORY_SEPARATOR . 'static';
        $codeDir = $pubStatic . \DIRECTORY_SEPARATOR . $themeCode;
        if (!\is_dir($codeDir)) {
            return 0;
        }
        $keepVersion = 'v' . $versionNumber;
        $keepBuild = '';
        $map = self::pointerFileMap();
        if (\is_array($map[$currentBatchId] ?? null)) {
            $keepBuild = \strtolower(\trim((string)($map[$currentBatchId]['static_build'] ?? '')));
        }
        $removed = 0;
        $versions = [];
        foreach ((array)@\scandir($codeDir) as $versionDir) {
            if ($versionDir === '.' || $versionDir === '..' || \preg_match('/^v[0-9]+$/', (string)$versionDir) !== 1) {
                continue;
            }
            $path = $codeDir . \DIRECTORY_SEPARATOR . $versionDir;
            if (!\is_dir($path) || \is_link($path)) {
                continue;
            }
            $versions[] = ['id' => (string)$versionDir, 'mtime' => (int)@\filemtime($path)];
        }
        \usort($versions, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        $keptOtherVersions = 0;
        foreach ($versions as $version) {
            if ($version['id'] === $keepVersion) {
                continue;
            }
            // 留一个最近的历史版本给回滚/边缘旧 HTML 兜底，其余按 GC 收掉
            if ($keptOtherVersions < 1) {
                $keptOtherVersions++;
                continue;
            }
            self::removeTreeStatic($codeDir . \DIRECTORY_SEPARATOR . $version['id']);
            $removed++;
        }
        $versionPath = $codeDir . \DIRECTORY_SEPARATOR . $keepVersion;
        if (!\is_dir($versionPath)) {
            return $removed;
        }
        $builds = [];
        foreach ((array)@\scandir($versionPath) as $buildDir) {
            if (\preg_match('/^[0-9a-f]{12}$/', (string)$buildDir) !== 1) {
                continue;
            }
            $path = $versionPath . \DIRECTORY_SEPARATOR . $buildDir;
            if (!\is_dir($path) || \is_link($path)) {
                continue;
            }
            $builds[] = ['id' => (string)$buildDir, 'mtime' => (int)@\filemtime($path)];
        }
        \usort($builds, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        $keptOthers = 0;
        foreach ($builds as $build) {
            if ($keepBuild !== '' && $build['id'] === $keepBuild) {
                continue;
            }
            if ($keptOthers < \max(0, $keep)) {
                $keptOthers++;
                continue;
            }
            self::removeTreeStatic($versionPath . \DIRECTORY_SEPARATOR . $build['id']);
            $removed++;
        }

        return $removed;
    }

    // ---------------------------------------------------------------- internals

    private function loadBatch(string $batchId): ThemeUpdateBatch
    {
        $batch = $this->batch->reset()->clearQuery()
            ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $batchId)
            ->find()->fetch();

        if (!$batch instanceof ThemeUpdateBatch || $batch->getBatchId() === '') {
            throw new \RuntimeException('theme_update_batch_missing: ' . $batchId);
        }

        return $batch;
    }

    /**
     * 指针行（不论 current 是否为空）。
     *
     * promote 必须用它：`current` 已被清空的指针行仍然占用唯一键
     * (`uk_theme_update_pointer_owner`)，按「无行」去插入会撞唯一约束
     * （2026-11-02 实测：purge 后重建 promote 报 duplicate key）。
     */
    private function findPointerRow(int $websiteId, int $themeId, string $area): ?ThemeUpdatePointer
    {
        $row = $this->pointer->reset()->clearQuery()
            ->where(ThemeUpdatePointer::schema_fields_WEBSITE_ID, $websiteId)
            ->where(ThemeUpdatePointer::schema_fields_THEME_ID, $themeId)
            ->where(ThemeUpdatePointer::schema_fields_AREA, $area)
            ->find()->fetch();
        if ($row instanceof ThemeUpdatePointer && (int)$row->getData(ThemeUpdatePointer::schema_fields_ID) > 0) {
            return $row;
        }

        return null;
    }

    private function loadPointerRow(int $websiteId, int $themeId, string $area): ?ThemeUpdatePointer
    {
        $row = $this->pointer->reset()->clearQuery()
            ->where(ThemeUpdatePointer::schema_fields_WEBSITE_ID, $websiteId)
            ->where(ThemeUpdatePointer::schema_fields_THEME_ID, $themeId)
            ->where(ThemeUpdatePointer::schema_fields_AREA, $area)
            ->find()->fetch();

        if ($row instanceof ThemeUpdatePointer && $row->getCurrentBatchId() !== '') {
            return $row;
        }

        return null;
    }

    /**
     * 指针切换：插入或 CAS 更新（`WHERE epoch = 期望值`），失败说明并发切换，重读后重试一次。
     *
     * @param array{current:string,previous:string,epoch:int} $next
     */
    private function commitPointer(
        ?ThemeUpdatePointer $row,
        int $websiteId,
        int $themeId,
        string $area,
        array $next,
        int $expectedEpoch,
        string $currentBatchId
    ): void {
        if ($row === null) {
            $this->pointer->reset()->clearData()->setData([
                ThemeUpdatePointer::schema_fields_WEBSITE_ID => $websiteId,
                ThemeUpdatePointer::schema_fields_THEME_ID => $themeId,
                ThemeUpdatePointer::schema_fields_AREA => $area,
                ThemeUpdatePointer::schema_fields_CURRENT_BATCH_ID => $next['current'],
                ThemeUpdatePointer::schema_fields_PREVIOUS_BATCH_ID => $next['previous'],
                ThemeUpdatePointer::schema_fields_EPOCH => $next['epoch'],
                ThemeUpdatePointer::schema_fields_UPDATE_TIME => \date('Y-m-d H:i:s'),
            ])->save();

            return;
        }

        $this->pointer->reset()->clearQuery()
            ->where(ThemeUpdatePointer::schema_fields_ID, (int)$row->getData(ThemeUpdatePointer::schema_fields_ID))
            ->where(ThemeUpdatePointer::schema_fields_EPOCH, $expectedEpoch)
            ->update([
                ThemeUpdatePointer::schema_fields_CURRENT_BATCH_ID => $next['current'],
                ThemeUpdatePointer::schema_fields_PREVIOUS_BATCH_ID => $next['previous'],
                ThemeUpdatePointer::schema_fields_EPOCH => $next['epoch'],
                ThemeUpdatePointer::schema_fields_UPDATE_TIME => \date('Y-m-d H:i:s'),
            ])->fetch();

        // 状态行：新代次 current，其余 superseded（best-effort，失败不影响指针）
        try {
            $this->batch->reset()->clearQuery()
                ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $currentBatchId)
                ->update([
                    ThemeUpdateBatch::schema_fields_STATUS => ThemeUpdateBatch::STATUS_CURRENT,
                    ThemeUpdateBatch::schema_fields_PROMOTED_TIME => \date('Y-m-d H:i:s'),
                ])->fetch();
            $this->batch->reset()->clearQuery()
                ->where(ThemeUpdateBatch::schema_fields_THEME_ID, $themeId)
                ->where(ThemeUpdateBatch::schema_fields_AREA, $area)
                ->where(ThemeUpdateBatch::schema_fields_STATUS, ThemeUpdateBatch::STATUS_CURRENT)
                ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $currentBatchId, '<>')
                ->update([ThemeUpdateBatch::schema_fields_STATUS => ThemeUpdateBatch::STATUS_SUPERSEDED])
                ->fetch();
        } catch (\Throwable) {
            // 状态仅用于展示与 GC，指针已生效
        }
    }

    /**
     * 写 Env 供渲染期与 Worker 感知；失败不影响指针（指针是权威）。
     *
     * @param array{current:string,previous:string,epoch:int} $state
     */
    private function persistPointerConfig(int $websiteId, int $themeId, string $area, ThemeUpdateBatch $batch, int $epoch, string $staticBuild = ''): void
    {
        try {
            $env = Env::getInstance();
            $map = $env->getConfig(self::CONFIG_CURRENT_MAP, []);
            if (!\is_array($map)) {
                $map = [];
            }
            $value = self::pointerConfigValue($batch, $epoch);
            $pair = $this->themePairSegment($batch->getBatchId());
            if ($pair !== []) {
                $value['pair_segment'] = $pair[0] . '/v' . $pair[1];
            }
            $deployId = \strtolower(\trim($staticBuild));
            if ($deployId === '') {
                try {
                    $deployId = \Weline\Framework\Deploy\StaticBuildId::current();
                } catch (\Throwable) {
                    $deployId = '';
                }
                $deployId = self::themeStaticBuildId($batch->getBatchId(), $deployId);
            }
            $value['static_build'] = $deployId;
            $map[self::pointerConfigKey($websiteId, $themeId, $area)] = $value;
            $env->setConfig(self::CONFIG_CURRENT_MAP, $map);
            $env->setConfig(self::CONFIG_EPOCH, $epoch);
            $this->writePointerFile($map, $epoch);
        } catch (\Throwable) {
            // 指针已落库，渲染期可回读 DB
        }
        // Drop the request-scoped pointer memo so the same-process FPC warm/rebuild
        // bakes the new epoch token immediately instead of the pre-switch one.
        try {
            ThemeUpdateRuntime::reset();
        } catch (\Throwable) {
            // Runtime unavailable (Theme module torn down) — next request resolves fresh.
        }
    }

    private function purgeBatchDirs(string $batchId): void
    {
        $staticRoot = \rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . 'pub' . \DIRECTORY_SEPARATOR . 'static';
        foreach ([self::staticRoot($batchId, $staticRoot), self::entityRoot($batchId)] as $dir) {
            $real = \realpath($dir);
            if ($real === false || !\is_dir($real)) {
                continue;
            }
            // 安全阀：只允许删代次目录（父目录必须是 pub/static 或 theme-layout-entities 根）
            $parent = \realpath(\dirname($real));
            $expectedParents = [
                \realpath($staticRoot),
                \realpath(\dirname(self::entityRoot($batchId))),
            ];
            if (!\in_array($parent, \array_filter($expectedParents), true)) {
                continue;
            }
            $this->removeTree($real);
        }
    }

    private function removeTree(string $dir): void
    {
        self::removeTreeStatic($dir);
    }

    private static function removeTreeStatic(string $dir): void
    {
        $items = @\scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $item;
            if (\is_dir($path) && !\is_link($path)) {
                self::removeTreeStatic($path);
            } else {
                @\unlink($path);
            }
        }
        @\rmdir($dir);
    }

    /**
     * 写指针文件（原子 rename）。渲染期以 ≤10s TTL 读取，切换后无需重载 Worker。
     *
     * @param array<string,mixed> $map
     */
    private function writePointerFile(array $map, int $epoch): void
    {
        $file = self::pointerFile();
        $dir = \dirname($file);
        if (!\is_dir($dir) && !@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
            return;
        }
        $payload = \json_encode([
            'epoch' => $epoch,
            'updated_at' => \date('c'),
            'map' => $map,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return;
        }
        $tmp = $file . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $payload) === false) {
            return;
        }
        @\rename($tmp, $file);
    }

    /**
     * 指针切换后失效主题相关缓存（FPC/chrome/卡片等），使新代次立即对外可见。
     * 只做「主题相关」定向清理，不做全站 purge，也不需要维护模式。
     * 两步各自执行，失败原因逐条返回（不回滚已切换的指针）。
     *
     * @return list<string>
     */
    private function invalidateThemeCaches(int $themeId, string $reason): array
    {
        $errors = [];
        // 0) 字体子集预热：必须早于第 1 步——clearAllThemeRelatedCaches 内部会顺带预热页面，
        //    子集缺失时首屏渲染会走 resolveOrBuild 现建（把字体生成成本压到用户请求上）。
        //    原挂在 Weline_Framework_Setup::upgrade_after 的 SetupUpgradeAfterFontWarmup 已按
        //    「系统更新阶段禁止跑缓存预热」删除，迁到主题更新阶段这一个收敛点。
        $this->warmupFontSubsetsOnce();
        // 1) 主题相关运行时缓存（chrome/卡片/投影等）
        try {
            $cleaner = ObjectManager::getInstance(\Weline\Theme\Service\ThemeRuntimeCacheCleaner::class);
            $cleaner->clearAllThemeRelatedCaches($themeId > 0 ? $themeId : null, $reason);
        } catch (\Throwable $e) {
            $errors[] = 'theme_runtime_cache: ' . \get_class($e) . ': ' . $e->getMessage();
        }

        // 2) 店面 FPC/CDN：按「主题绑定站点 + 该主题全部布局」定向清理
        if ($themeId < 1) {
            return $errors;
        }
        try {
            /** @var \Weline\Theme\Model\WelineTheme $theme */
            $theme = ObjectManager::getInstance(\Weline\Theme\Model\WelineTheme::class);
            $theme->reset()->clearQuery()->where('id', $themeId)->find()->fetch();
            if ((int)$theme->getId() < 1) {
                return $errors;
            }
            $layouts = [];
            $catalog = ObjectManager::getInstance(\Weline\Theme\Service\ThemeResourceCatalog::class);
            foreach ($catalog->getLayouts('frontend', $theme) as $type => $options) {
                foreach ((array)$options as $option) {
                    $optionName = \is_array($option) ? (string)($option['value'] ?? 'default') : (string)$option;
                    $layouts[] = ['type' => (string)$type, 'option' => $optionName === '' ? 'default' : $optionName];
                }
            }
            $targets = ObjectManager::getInstance(\Weline\Theme\Service\ThemeApplicationUsageService::class)
                ->ownSolidifyTargetsForTheme($themeId);
            if ($layouts === [] || $targets === []) {
                return $errors;
            }
            $result = ObjectManager::getInstance(\Weline\Theme\Service\ThemeStorefrontSlugFpcPublisher::class)
                ->purgeLayoutsForThemeTargets($themeId, $layouts, $targets, $reason);
            foreach ((array)($result['errors'] ?? []) as $error) {
                $errors[] = 'storefront_purge: ' . (string)$error;
            }
        } catch (\Throwable $e) {
            $errors[] = 'storefront_purge: ' . \get_class($e) . ': ' . $e->getMessage();
        }

        return $errors;
    }

    /**
     * 字体子集预热（主题更新阶段）。迁移自 `Weline_Framework_Setup::upgrade_after` 的
     * SetupUpgradeAfterFontWarmup——系统更新阶段禁止跑任何缓存预热。
     *
     * 只产字体子集文件（`pub/media/font-subset/`），不抓页面、不碰 FPC，与
     * 「页面预热归 cron warmer」的分工不冲突；放在 invalidateThemeCaches 头部是因为
     * 第 1 步 clearAllThemeRelatedCaches 内部会顺带预热页面，子集必须先就位。
     * 预热失败只记 warning，绝不中断指针切换后的收敛流程。
     *
     * @internal 允许单测复位 once 守卫
     */
    public static function resetFontWarmupOnce(): void
    {
        self::$fontWarmupDone = false;
    }

    private function warmupFontSubsetsOnce(): void
    {
        if (self::$fontWarmupDone) {
            return;
        }
        self::$fontWarmupDone = true;
        try {
            /** @var Printing $printing */
            $printing = ObjectManager::getInstance(Printing::class);
            $printing->note('字体子集预热开始…');
            $result = ObjectManager::getInstance(FontWarmupService::class)->warmup();
            $printing->success(sprintf(
                '字体子集预热完成：新建 %d，跳过 %d，失败 %d',
                (int)($result['built'] ?? 0),
                (int)($result['skipped'] ?? 0),
                (int)($result['failed'] ?? 0)
            ));
            foreach ((array)($result['items'] ?? []) as $item) {
                if (!\is_array($item) || (string)($item['status'] ?? '') !== 'failed') {
                    continue;
                }
                $printing->warning(sprintf(
                    '字体子集失败：%s [%s] — %s',
                    (string)($item['font'] ?? ''),
                    (string)($item['lang'] ?? ''),
                    (string)($item['error'] ?? '')
                ));
            }
        } catch (\Throwable $e) {
            // 预热异常不能影响主题切换结果：子集缺失只影响字体观感，不影响功能。
            try {
                /** @var Printing $printing */
                $printing = ObjectManager::getInstance(Printing::class);
                $printing->warning('字体子集预热异常：' . $e->getMessage());
            } catch (\Throwable) {
                // 连打印都拿不到时静默降级（如纯单测环境）。
            }
        }
    }

    /**
     * 清理引用了已删除代次的编译产物与页面缓存文件（否则会出现 `/static/<dead-batch>/…` 404）。
     *
     * 扫描范围：`generated/complicate/**`（taglib 编译产物）与 `var/cache/**`（不含 fpc 大目录）。
     *
     * @param list<string> $batchIds 已删除的代次ID
     * @return int 清理的文件数
     */
    private function purgeArtifactReferences(array $batchIds): int
    {
        $batchIds = array_values(array_filter(array_map('strval', $batchIds)));
        if ($batchIds === []) {
            return 0;
        }
        $needles = array_map(static fn(string $id): string => '/static/' . $id . '/', $batchIds);
        $roots = [
            rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'complicate',
            rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'cache',
        ];

        $removed = 0;
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $stack = [$root];
            while ($stack !== []) {
                $current = (string)array_pop($stack);
                // 不进入 pub/static 或代次产物目录（它们由代次目录自身管理）
                if (str_contains(str_replace('\\', '/', $current), '/theme-layout-entities/')) {
                    continue;
                }
                $items = @scandir($current) ?: [];
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    $path = $current . DIRECTORY_SEPARATOR . $item;
                    if (is_dir($path) && !is_link($path)) {
                        $stack[] = $path;
                        continue;
                    }
                    $content = @file_get_contents($path, false, null, 0, 262144);
                    if (!is_string($content) || $content === '') {
                        continue;
                    }
                    foreach ($needles as $needle) {
                        if (str_contains($content, $needle)) {
                            if (@unlink($path)) {
                                $removed++;
                            }
                            break;
                        }
                    }
                }
            }
        }

        return $removed;
    }

    /** 自动 GC 保留数（Env 可配）。 */
    private function keepBatches(): int
    {
        try {
            $configured = Env::getInstance()->getConfig('theme_update_keep_batches');
            if (is_numeric($configured)) {
                return max(0, (int)$configured);
            }
        } catch (\Throwable) {
        }

        return self::DEFAULT_KEEP_BATCHES;
    }

    /**
     * 把 Nginx / WLS 共用的 HTML 盘 `live` 翻到空世代。
     * 新世代还没有 FPC 时，边缘 try_files 落空（418）并回到 Worker 现渲。
     *
     * 2026-12-01（P1-A，pm 裁决）：**不再调 discardAllButLive()**——previous /
     * previous2 世代叶是 cold-rebuild 期间 soft-serve 的唯一供给（风暴吸收器，
     * 非 wait_timeout 主修复）。毒叶不依赖灭绝控制：翻译清洗/冒犯内容下架等
     * 定向 purge 已跨全部存活世代语义统一扫除（pm 裁决③）。
     */
    private function rotateStorefrontHtmlGeneration(): void
    {
        \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::rotateToEmptyGeneration();
    }

    /**
     * 把代次的主题静态子树镜像到部署树（硬链接 copy，不覆盖当前服务目录）。
     *
     * flat 契约模式：原地覆盖权威平铺树 `pub/static/Weline/{code}/…` 与 `Weline/Theme/…`
     * （单权威树，无法换目录；此模式不支持零停机）。
     * 旧模式：目标 `/static/{主题 code}/v{版本号}/{构建号}/…`。
     * - `$staticBuild` 非空（默认）：每次换代一个新 12 位段，旧段留到 GC；
     * - 空串（`theme_update_pinned_static_build=false`）：沿用部署构建号、原地镜像并立即 retire 旧段。
     */
    /**
     * Run the framework-side static compile that only `deploy:upgrade` used to do.
     *
     * Promote/rollback both change the live static tree, so the merged frontend core
     * bundle and the build id must be refreshed afterwards — otherwise the page keeps
     * loading the previous generation's `weline-core.js` and every `data-weline-load`
     * widget script stops resolving. Fail-open: a compile problem must not undo an
     * otherwise successful switch, but it is reported.
     */
    private function compileStaticRuntime(): void
    {
        try {
            ObjectManager::getInstance(ThemeStaticRuntimeCompileService::class)->compile();
        } catch (\Throwable) {
            // Never block a promote/rollback on the static compile; the next
            // `deploy:upgrade` or theme update retries it.
        }
    }

    private function mirrorThemeStaticToDeploy(string $batchId, string $staticBuild = ''): void
    {
        if ($batchId === '') {
            return;
        }
        $pubStatic = rtrim((string)PUB, '/\\') . DIRECTORY_SEPARATOR . 'static';
        $pinned = \strtolower(\trim($staticBuild));
        if (\preg_match('/^[0-9a-f]{12}$/', $pinned) === 1) {
            $deployId = $pinned;
        } else {
            try {
                $deployId = (string)\Weline\Framework\Deploy\StaticBuildId::current($pubStatic);
            } catch (\Throwable) {
                $deployId = '';
            }
        }
        if ($deployId === '') {
            $deployId = self::themeStaticBuildId($batchId);
        }
        if ($deployId === '') {
            return;
        }
        $batchRoot = self::staticRoot($batchId, $pubStatic);
        $pair = $this->themePairSegment($batchId);
        if ($pair === []) {
            return;
        }
        [$themeCode, $versionNumber] = $pair;
        $flatMode = \Weline\Framework\Deploy\StaticBuildId::isFlatMode();
        $deployRoot = $flatMode
            ? $pubStatic
            : $pubStatic . DIRECTORY_SEPARATOR . $themeCode . DIRECTORY_SEPARATOR
                . 'v' . $versionNumber . DIRECTORY_SEPARATOR . $deployId;
        if (!is_dir($batchRoot)) {
            return;
        }
        if (!is_dir($deployRoot) && !@mkdir($deployRoot, 0775, true) && !is_dir($deployRoot)) {
            return;
        }

        // 增量镜像：只覆盖本批次内容真正变化的文件（避免每次遍历 1.4 万文件）；无变化则一个不搬
        $changed = $this->changedStaticFiles($batchId);
        if ($changed !== null) {
            foreach ($changed as $relative) {
                $from = $batchRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $to = $deployRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if ($flatMode) {
                    $to = $this->flatMirrorTarget($pubStatic, $relative, $themeCode);
                    if ($to === null) {
                        continue;
                    }
                }
                if (!is_file($from)) {
                    if (is_file($to)) {
                        @unlink($to);
                    }
                    continue;
                }
                $dir = dirname($to);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    continue;
                }
                if (is_link($to) || is_file($to)) {
                    @unlink($to);
                }
                if (!@link($from, $to)) {
                    @copy($from, $to);
                }
            }
            if (!$flatMode) {
                $this->overlayCompiledThemeUi($batchRoot, $deployRoot);
                // 增量镜像只搬「本批次真正变更过的文件」，于是新段是「上一代 + 本批次变更」的残卷：
                // 凡上一代没带、本批次又没变的文件永远进不来，旧 HTML 引用它们就 404。
                // 这里按规范树把缺口补链（优先取本批次根，退回规范平铺树），让新段成为完整快照。
                $filled = $this->backfillDeployRoot($deployRoot, $pubStatic, $batchRoot, $themeCode);
                if ($filled > 0) {
                    \Weline\Framework\App\Env::log('theme/theme_update_mirror', \sprintf(
                        'batch=%s pair=%s/v%d deploy=%s backfilled=%d',
                        $batchId,
                        $themeCode,
                        $versionNumber,
                        $deployId,
                        $filled
                    ));
                }
                if ($pinned === '') {
                    self::retireStaleThemePairDirs($pubStatic, $themeCode, $versionNumber, $deployId);
                }
            }

            return;
        }

        // 兼容：无清单（旧批次）→ 全量镜像主题子树
        $welineBatch = $batchRoot . DIRECTORY_SEPARATOR . 'Weline';
        if (!is_dir($welineBatch)) {
            return;
        }
        foreach ((array)@scandir($welineBatch) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $src = $welineBatch . DIRECTORY_SEPARATOR . $item;
            if (!is_dir($src)) {
                continue;
            }
            // 仅镜像主题相关子树：Weline/Theme 与设计命名空间 Weline/<theme>
            if ($item !== 'Theme' && !$this->isDesignNamespace($item)) {
                continue;
            }
            if ($flatMode) {
                // 平铺树原地覆盖：目标即 pub/static/Weline/{item}
                $this->overlayTreeTo($src, $pubStatic . DIRECTORY_SEPARATOR . 'Weline' . DIRECTORY_SEPARATOR . $item);
                continue;
            }
            $this->overlayTreeTo($src, $deployRoot . DIRECTORY_SEPARATOR . 'Weline' . DIRECTORY_SEPARATOR . $item);
        }
        if (!$flatMode) {
            $this->overlayCompiledThemeUi($batchRoot, $deployRoot);
            $filled = $this->backfillDeployRoot($deployRoot, $pubStatic, $batchRoot, $themeCode);
            if ($filled > 0) {
                \Weline\Framework\App\Env::log('theme/theme_update_mirror', \sprintf(
                    'batch=%s pair=%s/v%d deploy=%s backfilled=%d (no-manifest)',
                    $batchId,
                    $themeCode,
                    $versionNumber,
                    $deployId,
                    $filled
                ));
            }
            if ($pinned === '') {
                self::retireStaleThemePairDirs($pubStatic, $themeCode, $versionNumber, $deployId);
            }
        }
    }

    /**
     * flat 模式下变更清单相对路径 → 平铺树目标；非主题自有子树返回 null（不发）。
     * 清单相对路径形如 `Weline/Theme/...` 或 `Weline/{code}/...`。
     *
     * @return string|null
     */
    private function flatMirrorTarget(string $pubStatic, string $relative, string $themeCode): ?string
    {
        $normalized = ltrim(str_replace('\\', '/', $relative), '/');
        if (!str_starts_with($normalized, 'Weline/')
            || str_contains($normalized, '..')
            || str_contains($normalized, "//")) {
            return null;
        }
        $second = explode('/', $normalized)[1] ?? '';
        if ($second !== 'Theme' && $second !== $themeCode && !$this->isDesignNamespace($second)) {
            return null;
        }

        return $pubStatic . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
    }

    /**
     * 编译后的 Weline UI（weline-backend.css 等）在部署树里，不在设计主题变更清单里。
     * 页面把 /Weline/Theme/ 改写到主题世代目录，这里必须把 ui 子树镜像进去，否则登录页 404。
     */
    private function overlayCompiledThemeUi(string $batchRoot, string $deployRoot): void
    {
        $src = $batchRoot . DIRECTORY_SEPARATOR . 'Weline' . DIRECTORY_SEPARATOR . 'Theme' . DIRECTORY_SEPARATOR . 'ui';
        if (!is_dir($src)) {
            return;
        }
        $this->overlayTreeTo($src, $deployRoot . DIRECTORY_SEPARATOR . 'Weline' . DIRECTORY_SEPARATOR . 'Theme' . DIRECTORY_SEPARATOR . 'ui');
    }

    /**
     * 批次对应的主题世代段：[主题code, 版本号]。读不出时返回 []。
     *
     * @return array{0:string,1:int}|[]
     */
    private function themePairSegment(string $batchId): array
    {
        try {
            $row = $this->batch->reset()->clearQuery()
                ->where(ThemeUpdateBatch::schema_fields_BATCH_ID, $batchId)
                ->find()->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        $themeId = (int)($row[(string)ThemeUpdateBatch::schema_fields_THEME_ID] ?? 0);
        if ($themeId < 1 || !\class_exists(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class)) {
            return [];
        }
        try {
            /** @var \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver $resolver */
            $resolver = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class);
            $identity = $resolver->resolveGenerationIdentity($themeId);
            $code = \trim((string)($identity['themeCode'] ?? ''));
            $versionNumber = (int)($identity['versionNumber'] ?? 0);

            return ($code !== '' && $versionNumber > 0) ? [$code, $versionNumber] : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** 是否为设计命名空间（app/design 下的主题目录，如 {theme}）。 */
    private function isDesignNamespace(string $name): bool
    {        $designRoot = rtrim((string)\Weline\Framework\App\Env::path_THEME_DESIGN_DIR, '/\\');
        if ($designRoot === '' || !is_dir($designRoot)) {
            return false;
        }
        foreach ((array)@scandir($designRoot) as $vendor) {
            if ($vendor === '.' || $vendor === '..') {
                continue;
            }
            if (is_dir($designRoot . DIRECTORY_SEPARATOR . $vendor . DIRECTORY_SEPARATOR . $name)) {
                return true;
            }
        }

        return false;
    }

    /** 递归硬链接覆盖（目标存在则先删）。 */
    /**
     * 把发布段的主题子树补成完整快照：只补「段内缺失」的文件，不覆盖已有内容。
     *
     * 数据源优先级：本批次根（内容与本次构建一致）→ 规范平铺树（`pub/static/Weline`）。
     * 仅处理主题自有子树（`Weline/Theme` 与设计命名空间 `Weline/{themeCode}`），
     * 与 mirrorThemeStaticToDeploy 的镜像范围保持一致。
     *
     * @return int 补链文件数
     */
    private function backfillDeployRoot(string $deployRoot, string $pubStatic, string $batchRoot, string $themeCode): int
    {
        $filled = 0;
        // 来源按优先级排列：批次根最权威，平铺树是兜底。
        $sources = [
            $batchRoot . DIRECTORY_SEPARATOR . 'Weline',
            $pubStatic . DIRECTORY_SEPARATOR . 'Weline',
        ];
        $subtrees = ['Theme'];
        if ($themeCode !== '' && $themeCode !== 'Theme') {
            $subtrees[] = $themeCode;
        }
        foreach ($subtrees as $subtree) {
            $destRoot = $deployRoot . DIRECTORY_SEPARATOR . 'Weline' . DIRECTORY_SEPARATOR . $subtree;
            foreach ($sources as $sourceWeline) {
                $src = $sourceWeline . DIRECTORY_SEPARATOR . $subtree;
                if (!is_dir($src)) {
                    continue;
                }
                $filled += $this->backfillTree($src, $destRoot);
            }
        }

        return $filled;
    }

    /**
     * 递归补链：目标缺失才写，已存在的跳过（不覆盖发布段内已有内容）。
     */
    private function backfillTree(string $src, string $dst): int
    {
        $filled = 0;
        foreach ((array)@scandir($src) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $from = $src . DIRECTORY_SEPARATOR . $item;
            $to = $dst . DIRECTORY_SEPARATOR . $item;
            if (is_dir($from) && !is_link($from)) {
                $filled += $this->backfillTree($from, $to);
                continue;
            }
            if (!is_file($from) || is_link($from)) {
                continue;
            }
            if (is_link($to) || is_file($to)) {
                continue;
            }
            $dir = dirname($to);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                continue;
            }
            if (!@link($from, $to)) {
                @copy($from, $to);
            }
            if (is_file($to)) {
                $filled++;
            }
        }

        return $filled;
    }

    private function overlayTreeTo(string $src, string $dst): void
    {
        if (is_link($dst)) {
            @unlink($dst);
        }
        if (!is_dir($dst) && !@mkdir($dst, 0775, true) && !is_dir($dst)) {
            return;
        }
        foreach ((array)@scandir($src) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $from = $src . DIRECTORY_SEPARATOR . $item;
            $to = $dst . DIRECTORY_SEPARATOR . $item;
            if (is_link($to)) {
                @unlink($to);
            }
            if (is_dir($from)) {
                $this->overlayTreeTo($from, $to);
                continue;
            }
            if (is_file($to)) {
                @unlink($to);
            }
            if (!@link($from, $to)) {
                @copy($from, $to);
            }
        }
    }

    /**
     * 读取批次清单里「本批次实际发布的主题静态文件」。
     *
     * @return list<string> 相对 pub/static/<batch>/ 的路径
     */
    /**
     * 本批次真正变化的主题静态文件。null = 清单没记录（旧批次），调用方须全量镜像；
     * [] = 记录了且没有变化。
     *
     * @return list<string>|null
     */
    private function changedStaticFiles(string $batchId): ?array
    {
        $manifest = $this->loadBatch($batchId)->getManifest();
        if (!\array_key_exists('static_changed_files', $manifest)) {
            return null;
        }
        $files = $manifest['static_changed_files'];
        if (!is_array($files)) {
            return null;
        }

        return array_values(array_filter(array_map('strval', $files)));
    }
}
