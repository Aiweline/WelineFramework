<?php
declare(strict_types=1);
namespace Weline\Theme\Service\LayoutEntity;

use Weline\Framework\Output\Cli\Printing;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\ThemeApplicationUsageService;
use Weline\Theme\Service\ThemeRuntimeCacheCleaner;


/**
 * System/theme upgrade: solidify + publish (Taglib com_*) for website-bound themes.
 * Default versions: currently published + selected draft. --all expands to every version row.
 */
final class ThemeLayoutEntityUpgradeSolidifyService
{
    private static bool $hasRun = false;

    /** @var array{migrated:int,skipped:int,unmapped:list<array<string,mixed>>,chrome_bootstrapped:int} */
    private array $lastSolidifyReport = [
        'migrated' => 0,
        'skipped' => 0,
        'unmapped' => [],
        'chrome_bootstrapped' => 0,
    ];

    public function __construct(
        private readonly ThemeLayoutEntityPaths $paths,
        private readonly ThemeLayoutEntityBakeCoordinator $bakeCoordinator,
        private readonly ThemeRuntimeCacheCleaner $cacheCleaner,
        private readonly Printing $printing,
        private readonly ThemeApplicationUsageService $themeApplicationUsage,
    ) {
    }

    /**
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string} $options
     */
    public function runOnce(string $invalidationReason, array $options = []): array
    {
        $mode = (string) \Weline\Framework\App\Env::getInstance()->getConfig('setup.layout_solidify', 'auto');
        if ($mode === 'never') {
            $this->printing->note((string)__('布局固化已关闭（setup.layout_solidify=never）'));
            return ['purged' => 0, 'solidified' => 0, 'purged_legacy' => 0, 'cache_failures' => []];
        }
        $fp = null;
        $hash = '';
        if ($mode === 'auto') {
            $fp = new \Weline\Theme\Service\StaticPublishFingerprint(
                \VAR_DIR . 'state' . \DIRECTORY_SEPARATOR . 'static_publish'
            );
            $hash = $fp->compute($this->layoutSolidifyInputs());
            if ($fp->matches('layout_solidify', $hash)) {
                $this->printing->note((string)__('布局版本与模板源未变化，跳过布局固化'));
                return ['purged' => 0, 'solidified' => 0, 'purged_legacy' => 0, 'cache_failures' => []];
            }
        }
        if (self::$hasRun) {
            return ['purged' => 0, 'solidified' => 0, 'purged_legacy' => 0];
        }
        $result = $this->cutover(null, $invalidationReason, $options);
        $cacheFailures = $result['cache_failures'] ?? [];
        if ($cacheFailures !== []) {
            $this->printing->warning('theme_layout_upgrade_cache_partial_failure:' . json_encode($cacheFailures, JSON_UNESCAPED_UNICODE));
        }
        if ($mode === 'auto' && $fp !== null) {
            $fp->remember('layout_solidify', $fp->compute($this->layoutSolidifyInputs()));
        }
        self::$hasRun = true;
        return $result;
    }

    /**
     * setup:upgrade / theme:upgrade（无 -t）：仅站点 frontend 绑定主题
     * + 后台应用主题 + 注册 Default；默认每范围正式版+草稿。
     *
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string} $options
     */
    public function layoutSolidifyInputs(): array
    {
        $versions = 0;
        try {
            $versions = (int)\Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Theme\Model\ThemeLayoutVersion::class
            )->clear()->total();
        } catch (\Throwable) {
        }
        $sources = [];
        $dir = BP . 'app' . DIRECTORY_SEPARATOR . 'design';
        if (is_dir($dir)) {
            $stamps = [];
            $count = 0;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if ($count >= 20000) { break; }
                if (!$file->isFile()) { continue; }
                $stamps[] = [$file->getPathname(), (int)$file->getMTime(), (int)$file->getSize()];
                $count++;
            }
            sort($stamps);
            $sources['app/design'] = $stamps;
        }
        $themeVersion = '';
        try {
            $themeVersion = (string)(\Weline\Framework\App\Env::getInstance()->getModuleInfo('Weline_Theme')['version'] ?? '');
        } catch (\Throwable) {
        }
        return ['version' => 1, 'layout_versions' => $versions, 'theme_module' => $themeVersion, 'sources' => $sources];
    }

    public function solidifyAllThemes(?string $area = null, array $options = []): int
    {
        $themes = $this->themeApplicationUsage->themesForDefaultUpgrade();
        if ($themes === []) {
            $this->printing->warning((string)__('无站点绑定主题可预固化（websites_theme_application 为空）。'));
            $this->lastSolidifyReport = [
                'migrated' => 0,
                'skipped' => 0,
                'unmapped' => [],
                'chrome_bootstrapped' => 0,
            ];
            return 0;
        }

        // D-FW-28 批二：逐主题 defer 语义下，首次安装的就地固化只覆盖「无指针
        // 且无已发布版本」的主题子集——theme_ids 过滤避免误烧已 defer 主题。
        $onlyThemeIds = [];
        foreach ((array)($options['theme_ids'] ?? []) as $filterId) {
            if ((int)$filterId >= 1) {
                $onlyThemeIds[(int)$filterId] = true;
            }
        }

        $themeIds = [];
        foreach ($themes as $theme) {
            $themeId = (int)$theme->getId();
            if ($themeId >= 1 && ($onlyThemeIds === [] || isset($onlyThemeIds[$themeId]))) {
                $themeIds[] = $themeId;
            }
        }
        if ($themeIds === []) {
            $this->lastSolidifyReport = [
                'migrated' => 0,
                'skipped' => 0,
                'unmapped' => [],
                'chrome_bootstrapped' => 0,
            ];
            return 0;
        }
        $layoutNote = '';
        $layoutType = trim((string)($options['layout_type'] ?? ''));
        if ($layoutType !== '') {
            $layoutOption = trim((string)($options['layout_option'] ?? ''));
            $layoutNote = $layoutOption !== ''
                ? ' layout=' . $layoutType . '/' . $layoutOption
                : ' layout=' . $layoutType . '/*';
        }
        $this->printing->note(sprintf(
            '%s bound_themes=%d pipeline=global_flat%s%s%s',
            (string)__('主题布局预固化仅处理站点已绑定主题'),
            count($themeIds),
            !empty($options['all_versions']) ? ' versions=all' : ' versions=current+draft',
            ($options['scope'] ?? '') !== '' ? ' scope=' . (string)$options['scope'] : '',
            $layoutNote,
        ));
        // One solidify/compile pipeline across all bound themes (not per-theme serial).
        // Different themeId ⇒ different ownerHash ⇒ pools fill across themes; same scope draft/formal still mutex.
        // Progress bar is owned by the pipeline (shows live s=/c=/themes=); do not pass a single-theme bar.
        $this->bakeCoordinator->rebakeThemesAfterInjectionCollect(
            $themeIds,
            [],
            null,
            true,
            $this->bakeOptions($options),
        );
        $this->lastSolidifyReport = $this->bakeCoordinator->getLastRebakeReport();

        return (int)($this->lastSolidifyReport['migrated'] ?? 0);
    }

    /**
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string} $options
     */
    public function solidifyTheme(int $themeId, ?string $area = null, array $options = []): int
    {
        if ($themeId <= 0) {
            $this->lastSolidifyReport = [
                'migrated' => 0,
                'skipped' => 0,
                'unmapped' => [],
                'chrome_bootstrapped' => 0,
            ];
            return 0;
        }
        $migrated = $this->bakeCoordinator->rebakeAfterInjectionCollect(
            $themeId,
            [],
            null,
            true,
            $this->bakeOptions($options),
        );
        $this->lastSolidifyReport = $this->bakeCoordinator->getLastRebakeReport();

        return (int)($this->lastSolidifyReport['migrated'] ?? $migrated);
    }

    /**
     * Publish completeness gate: verify every getPublished-resolvable version
     * row owns its page artifacts; backfill misses through the same bake entry.
     *
     * @return array{ok:bool,versions:int,baked:int,missing:list<string>,errors:list<string>}
     */
    public function ensureServingArtifacts(int $themeId): array
    {
        return $this->bakeCoordinator->ensureServingArtifacts($themeId);
    }

    /**
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string} $options
     */
    public function solidifyFromThemeCommand(?WelineTheme $theme, array $options = []): int
    {
        return $theme !== null && (int)$theme->getId() > 0
            ? $this->solidifyTheme((int)$theme->getId(), null, $options)
            : $this->solidifyAllThemes(null, $options);
    }

    /**
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string,cache_invalidation?:string} $options
     */
    public function cutoverFromThemeCommand(?WelineTheme $theme = null, array $options = []): array
    {
        return $this->cutover($theme, 'theme_upgrade_layout_entities_cutover', $options);
    }

    /**
     * @param array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string,cache_invalidation?:string} $options
     */
    private function cutover(?WelineTheme $theme, string $reason, array $options = []): array
    {
        $this->printing->note((string)__('正在从已记录的版本意图生成 PHTML…'));
        try {
            $solidified = $this->solidifyFromThemeCommand($theme, $options);
        } catch (\Throwable $error) {
            $this->printing->finishProgressLine();
            throw $error;
        }
        $this->printing->finishProgressLine();
        $report = $this->lastSolidifyReport;
        if (!empty($report['unmapped'])) {
            $failures = array_map(static fn(array $item): string => 'V' . (int)($item['version_id'] ?? 0)
                . '/R' . (int)($item['content_revision'] ?? 0) . ':' . (string)($item['reason'] ?? 'unresolved'), $report['unmapped']);
            $this->printing->warning('theme_layout_upgrade_historical_sources_missing:' . implode(';', $failures));
        }
        // Named-theme commands cannot remove derivatives belonging to other themes.
        // D-FW-28 批二：theme_ids 过滤场景（首次安装子集就地固化）purge 同样按
        // 子集逐主题收口——defer 主题的 legacy 产物树绝不可在维护窗内清掉，
        // 它们是 theme:update 收敛前的在线服务面。
        $filterThemeIds = [];
        foreach ((array)($options['theme_ids'] ?? []) as $filterId) {
            if ((int)$filterId >= 1) {
                $filterThemeIds[] = (int)$filterId;
            }
        }
        if ($filterThemeIds !== []) {
            $purged = 0;
            $legacy = 0;
            foreach ($filterThemeIds as $filterThemeId) {
                $purged += $this->removeSidecars($filterThemeId);
                $legacy += $this->paths->purgeLegacyDerivedTrees($filterThemeId);
            }
        } else {
            $purged = $this->removeSidecars($theme === null ? null : (int)$theme->getId());
            $legacy = $this->paths->purgeLegacyDerivedTrees($theme === null ? null : (int)$theme->getId());
            if ($theme === null) {
                $legacy += $this->paths->purgeLegacyVarEntities();
            }
        }
        // `theme:upgrade` must not clear every website's FPC/CDN for a layout
        // release. It passes cache_invalidation=none and performs layout-scoped
        // URL invalidation in the command. setup:upgrade keeps the historical
        // full clear (cache_invalidation defaults to all).
        $invalidation = \strtolower(\trim((string)($options['cache_invalidation'] ?? 'all')));
        if ($invalidation === 'all') {
            // allowWarmup=false：升级窗口只做缓存失效，不做任何预热。
            // 预热（回源抓首页 / 全量 URL 入队）由 cron warmer 在构建号变化后自己完成；
            // 在维护窗内回源本身也不可用，且会把升级拖到分钟级。
            $result = $this->cacheCleaner->clearAllThemeRelatedCaches(
                $theme?->getId(),
                trim($reason) ?: 'theme_layout_phtml_rebuilt',
                false,
            );
            $cacheFailures = [];
            foreach ((array)($result['failures'] ?? []) as $step => $message) {
                if (str_starts_with((string)$step, 'cdn_') || str_contains((string)$message, 'cdn_')) {
                    continue;
                }
                $cacheFailures[(string)$step] = (string)$message;
            }
            if ($cacheFailures !== []) {
                $this->printing->warning('theme_layout_upgrade_cache_partial_failure:' . json_encode($cacheFailures, JSON_UNESCAPED_UNICODE));
            }
        }
        $this->printing->success(sprintf(
            '%s migrated=%d skipped=%d',
            (string)__('可解析版本的主题布局 PHTML 已生成。'),
            (int)($report['migrated'] ?? $solidified),
            (int)($report['skipped'] ?? 0),
        ));
        return [
            'purged' => $purged,
            'solidified' => $solidified,
            'purged_legacy' => $legacy,
            'unmapped' => $report['unmapped'] ?? [],
            'cache_failures' => $cacheFailures ?? [],
        ];
    }

    /**
     * @param array{scope?:string,all_versions?:bool,version_ids?:list<int>,layout_type?:string,layout_option?:string,force_pages?:bool} $options
     * @return array{scope?:string,all_versions?:bool,layout_type?:string,layout_option?:string,force_pages?:bool}
     */
    private function bakeOptions(array $options): array
    {
        $out = [];
        $scope = trim((string)($options['scope'] ?? ''));
        if ($scope !== '') {
            $out['scope'] = $scope;
        }
        if (!empty($options['all_versions'])) {
            $out['all_versions'] = true;
        }
        if (!empty($options['version_ids']) && \is_array($options['version_ids'])) {
            $out['version_ids'] = \array_values(\array_map('intval', $options['version_ids']));
        }
        $layoutType = trim((string)($options['layout_type'] ?? ''));
        if ($layoutType !== '') {
            $out['layout_type'] = $layoutType;
        }
        $layoutOption = trim((string)($options['layout_option'] ?? ''));
        if ($layoutOption !== '') {
            $out['layout_option'] = $layoutOption;
        }
        // Origin-watch widget/template cascade: PageInputDigest only pins layout origin,
        // so theme-tree widget deps must force pages past skip_unchanged.
        if (!empty($options['force_pages'])) {
            $out['force_pages'] = true;
        }

        return $out;
    }

    private function removeSidecars(?int $themeId): int
    {
        $root = rtrim($this->paths->root(), '/\\') . ($themeId !== null ? '/' . $themeId : '');
        if (!is_dir($root)) {
            return 0;
        }
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || $file->isLink() || $file->getExtension() === 'phtml') {
                continue;
            }
            if (!unlink($file->getPathname())) {
                throw new \RuntimeException('theme_layout_legacy_cleanup_failed');
            }
            $count++;
        }
        return $count;
    }

    public static function resetHasRunFlag(): void
    {
        self::$hasRun = false;
    }
}
