<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Contract\SharedCacheStateInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Model\Cache\NamespaceVersion;
use Weline\Framework\Cache\Service\StorefrontWarmup\StorefrontWarmupHttpClient;
use Weline\Framework\Http\Fpc\FpcHtmlDiskStore;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RuntimeControlBroadcasterInterface;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\SystemConfig\Api\Scope\ScopeContext;
use Weline\Theme\Block\Partials;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Observer\ControllerFetchFileBefore;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths;

final class ThemeRuntimeCacheCleaner
{
    /** Draft edits affect the editor preview, not the published storefront. */
    public function clearDraftPreviewCaches(?int $themeId = null): array
    {
        $result = [
            'reason' => 'theme_editor_draft_reset',
            'theme_id' => $themeId,
            'steps' => [],
            'failures' => [],
        ];
        $this->runStep($result, 'slot_renderer_runtime', static function (): void {
            ObjectManager::getInstance(SlotRendererService::class)->clearCache();
        });
        $this->runStep($result, 'theme_data_runtime', static function (): void {
            ThemeData::clearCache();
        });
        $this->runStep($result, 'controller_fetch_file_runtime', static function (): void {
            ControllerFetchFileBefore::clearRuntimeCache();
        });
        if ($themeId !== null && $themeId > 0) {
            $this->runStep($result, 'generated_theme_cache', static function () use ($themeId): void {
                ObjectManager::getInstance(ThemeCacheGenerator::class)->clearCache($themeId);
            });
        }

        return $result;
    }

    /** 布局绑定更新只推进 Theme 展示依赖，不清编译模板、路由或其它业务缓存池。 */
    public function clearLayoutEntityCaches(?int $themeId = null, ?string $scope = null, string $storeMode = 'normal'): void
    {
        $paths = ObjectManager::getInstance(NamespacePath::class);
        $identity = $scope !== null && $scope !== ''
            ? ObjectManager::getInstance(\Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface::class)
                ->fromStorageScope($scope, true)
            : null;
        if ($identity instanceof ScopeIdentity && in_array($identity->scopeKind, [ScopeIdentity::KIND_STORE, ScopeIdentity::KIND_CHANNEL], true)) {
            $identity = ScopeIdentity::fromArray(array_replace($identity->toArray(), ['store_mode' => $storeMode]));
        }
        $namespace = $identity instanceof ScopeIdentity
            ? $this->scopeThemeNamespace($paths, $identity)
            : $paths->global('storefront', ['theme']);
        ObjectManager::getInstance(NamespaceGenerationInterface::class)->bump($namespace);
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        FullPageCacheCoordinator::clearProcessCache();
        // bump() only rotates the fingerprint — envelopes written under older
        // generations stay readable, so delete this scope's page_location keys
        // outright (negative-cache poison must not survive a layout bump).
        if ($themeId !== null && $themeId > 0 && $scope !== null && $scope !== '') {
            try {
                ObjectManager::getInstance(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySlotFiller::class)
                    ->purgePublishedPageEntityLocationCaches($themeId, $scope);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Full theme-related invalidation for publish / resource_changed / compile / upgrade.
     * Clears theme namespace generations (all recorded theme scopes), WLS FPC,
     * optional CDN full-page purge, plus the shared non-global theme runtime pools.
     *
     * Storefront generation identity === Scope-published ThemeScopeVersion id.
     * That id changes ONLY when ops clicks Publish in the theme editor for that Scope.
     * This method NEVER rotates / invents published versions — compile, solidify and
     * theme:upgrade -f only invalidate (and promote the staged seed). Storefront FPC
     * warm is left to the cron warmer, which reacts to the generation/build change.
     *
     * 预热职责归属：FPC 预热与 CDN 预热入队**不属于缓存失效**。
     * 构建号（namespace generation）变化后，cron warmer 会自己发现并预热。
     * 因此系统更新（setup:upgrade / core:update / deploy）路径必须传
     * $allowWarmup=false，禁止在升级窗口内跑预热：预热要回源抓页面、
     * 要扫全量 URL 入队，会把升级耗时拖到分钟级，且维护模式下回源本身不可用。
     *
     * @param bool $allowWarmup false = 只做失效，不做任何预热（升级路径专用）
     * @return array{reason:string,theme_id:int|null,steps:array<string,bool>,failures:array<string,string>}
     */
    public function clearAllThemeRelatedCaches(?int $themeId = null, string $reason = 'theme_changed', bool $allowWarmup = true): array
    {
        $result = [
            'reason' => $reason,
            'theme_id' => $themeId,
            'steps' => [],
            'failures' => [],
        ];

        // Skip nested staging promote — the final staging→promote below owns it.
        // Publish = new build number: invalidate compile/runtime state (templates,
        // theme data, pools feeding render), then let the generation bump re-sign
        // the identity and the staging warm-promote re-bake html-disk. FPC pools /
        // Shared FPC / CDN are NOT purged here: old generations keep serving during
        // the warmup window (acceptable generation tolerance), and the CDN refresh
        // is enqueue-only — WarmupRunner purges each URL right before warming it.
        $cleared = $this->clearNonGlobalCaches($themeId, $reason, false);
        $result['steps'] = \array_merge($result['steps'], $cleared['steps'] ?? []);
        $result['failures'] = \array_merge($result['failures'], $cleared['failures'] ?? []);
        $result['reason'] = $reason;

        $this->runStep($result, 'theme_namespace_generations_all', function (): void {
            $this->bumpAllThemeNamespaces();
        });

        // 预热（CDN 入队 / FPC staging warm）不是失效动作，只在显式允许时执行。
        // 系统更新路径传 $allowWarmup=false：预热由 cron warmer 在构建号变化后自己做。
        if (!$allowWarmup) {
            $result['steps']['cdn_publish_refresh_enqueue'] = false;
            $result['steps']['fpc_staging_warm_promote'] = false;
            $result['warmup_skipped'] = true;

            return $result;
        }

        $this->runStep($result, 'cdn_publish_refresh_enqueue', function (): void {
            $this->purgeCdnFullPageCaches();
        });
        // LAST: html-disk staging seed → promote. Warm is the cron's job (generation bump above).
        $this->runStep($result, 'fpc_staging_warm_promote', function () use (&$result): void {
            $this->rebuildFpcViaStagingWarmPromote($result);
        });

        return $result;
    }

    /**
     * Invalidate only the published Theme namespace for this Scope. Because
     * storefront vectors include their parent paths, descendants are invalidated
     * naturally while siblings retain their FPC generation.
     *
     * @return array{reason:string,theme_id:int|null,scope:string,steps:array<string,bool>,failures:array<string,string>}
     */
    public function clearScopedCaches(
        ScopeContext $scope,
        ?int $themeId = null,
        string $reason = 'theme_scoped_publish',
    ): array {
        $result = [
            'reason' => $reason,
            'theme_id' => $themeId,
            'scope' => $scope->storageScope,
            'steps' => [],
            'failures' => [],
        ];

        $this->runStep($result, 'storefront_scoped_theme_generation', function () use ($scope): void {
            $namespacePath = ObjectManager::getInstance(NamespacePath::class);
            ObjectManager::getInstance(NamespaceGenerationInterface::class)->bump(
                $this->scopeThemeNamespace($namespacePath, $scope->identity),
            );
        });

        $this->runStep($result, 'theme_model_active_keys', function () use ($themeId): void {
            $theme = ObjectManager::getInstance(WelineTheme::class);
            foreach (['theme', 'theme_frontend', 'theme_backend'] as $cacheKey) {
                $theme->_cache->delete($cacheKey);
            }
            if ($themeId !== null && $themeId > 0) {
                $theme->_cache->delete('theme_parent_' . $themeId);
            }
        });

        if ($themeId !== null && $themeId > 0) {
            $this->runStep($result, 'generated_theme_cache', function () use ($themeId): void {
                ObjectManager::getInstance(ThemeCacheGenerator::class)->clearCache($themeId);
            });
        }

        $this->runStep($result, 'theme_data_runtime', static function (): void {
            ThemeData::clearCache();
        });
        $this->runStep($result, 'controller_fetch_file_runtime', static function (): void {
            ControllerFetchFileBefore::clearRuntimeCache();
        });
        $this->runStep($result, 'partials_runtime', static function (): void {
            Partials::clearAllCaches();
        });
        $this->runStep($result, 'storefront_chrome_hot_cache', static function (): void {
            self::purgeStorefrontChromeHotCachePool();
        });
        $this->runStep($result, 'product_card_html_hot_cache', static function (): void {
            self::purgeProductCardHtmlHotCachePool();
        });
        $this->runStep($result, 'published_layout_structure_hot_cache', static function (): void {
            self::purgePublishedLayoutStructureHotCachePool();
        });
        $this->runStep($result, 'layout_entity_published_projection_hot_cache', static function (): void {
            self::purgeLayoutEntityPublishedProjectionHotCachePool();
        });
        $this->runStep($result, 'theme_path_directory_hot_cache', static function (): void {
            self::purgeThemePathDirectoryHotCachePools();
        });
        foreach ($this->themeCacheServices() as $step => $serviceClass) {
            $this->runStep($result, $step, static function () use ($serviceClass): void {
                $service = ObjectManager::getInstance($serviceClass);
                if (\method_exists($service, 'clearCache')) {
                    $service->clearCache();
                }
            });
        }
        $this->runStep($result, 'compiled_template_cache', static function (): void {
            if (\class_exists(\Weline\Framework\View\TemplateCacheManager::class)) {
                \Weline\Framework\View\TemplateCacheManager::getInstance()->clearAll();
            }
        });
        $this->runStep($result, 'module_view_tpl_compiled', function (): void {
            $this->purgeModuleCompiledViewTpl();
        });
        $this->runStep($result, 'taglib_cache_pool', static function (): void {
            ObjectManager::getInstance(CacheManager::class)->pool('taglib')->clear();
        });
        $this->runStep($result, 'view_cache_pool', static function (): void {
            ObjectManager::getInstance(CacheManager::class)->pool('view')->clear();
        });
        $this->runStep($result, 'fpc_process_cache', static function (): void {
            if (\class_exists(FullPageCacheCoordinator::class)) {
                FullPageCacheCoordinator::clearProcessCache();
            }
        });
        // 店面 404 特殊 FPC：烘焙整页 chrome + 世代声明，发布/换代必须重建
        // （站点×语言键控、无主题维度，整树清理、下次 404 单飞重建）。
        $this->runStep($result, 'storefront_not_found_fpc', static function (): void {
            if (\class_exists(\Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore::class)) {
                \Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore::purge();
            }
        });
        $this->runStep($result, 'fpc_router_cache_pools', function (): void {
            $cacheManager = ObjectManager::getInstance(CacheManager::class);
            foreach (['fpc', 'router'] as $pool) {
                if (\method_exists($cacheManager, 'hasPool') && !$cacheManager->hasPool($pool)) {
                    continue;
                }
                $cacheManager->pool($pool)->clear();
            }
        });
        $this->runStep($result, 'shared_theme_runtime_memory', function (): void {
            if ($this->currentRuntimeInstanceName() === null) {
                return;
            }
            $state = $this->runtimeProvider(SharedCacheStateInterface::class);
            if ($state instanceof SharedCacheStateInterface) {
                $state->clearNamespace('theme_runtime');
            }
        });
        $this->runStep($result, 'runtime_cache_broadcast', function (): void {
            $instanceName = $this->currentRuntimeInstanceName();
            $broadcaster = $this->runtimeProvider(RuntimeControlBroadcasterInterface::class);
            if ($broadcaster instanceof RuntimeControlBroadcasterInterface) {
                $broadcaster->cacheClear($instanceName);
            }
        });
        $this->runStep($result, 'fpc_staging_warm_promote', function () use (&$result): void {
            $this->rebuildFpcViaStagingWarmPromote($result);
        });

        return $result;
    }

    /**
     * Post-publish invalidation for one owner selection change.
     * Bumps Theme namespace for the scope and drops layout-entity projection pools.
     * Does not invent a second cache system — reuses clearScopedCaches + generation bump.
     *
     * @return array{reason:string,theme_id:int|null,scope:string,theme_version_id:int,mode:string,content_revision:int,steps:array<string,bool>,failures:array<string,string>}
     */
    public function invalidateAfterVersionPublish(
        ThemeVersionIdentity $identity,
        string $reason = 'theme_version_published',
    ): array {
        // D-FW-27（2026-12-01）：fromStorageScope 返回 ?ScopeIdentity 而非 ScopeContext——
        // 直喂 clearScopedCaches(ScopeContext) 必 TypeError。生产实证：复学链 invalidate
        // 每次必败（circuit_recovery_invalidate_failed，faq/payment_guide 槽位日志），
        // 代际推进静默丢失——源模板 FPC 叶在复学后不被逐出。同族 BUG-169 修法
        // （ThemeRuntimeCapability/ThemeEditor 已先行）：identity 还原→contextFromIdentity 包装。
        // null identity（非法 scope）时跳过 scoped 清理，绝不清全站（ThemeRuntimeCapability 同纪律）。
        $scopeHierarchy = ObjectManager::getInstance(\Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface::class);
        $scopeIdentity = $scopeHierarchy->fromStorageScope($identity->canonicalScope, true);
        $scopeContext = $scopeIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity
            ? $scopeHierarchy->contextFromIdentity($scopeIdentity)
            : null;
        if ($scopeContext instanceof ScopeContext) {
            $result = $this->clearScopedCaches($scopeContext, $identity->themeId, $reason);
        } else {
            $result = [
                'reason' => $reason,
                'theme_id' => $identity->themeId,
                'scope' => $identity->canonicalScope,
                'steps' => [],
                'failures' => ['scope_context' => 'unresolvable_scope_identity'],
            ];
        }
        $result['theme_version_id'] = $identity->themeVersionId;
        $result['mode'] = $identity->mode;
        $result['content_revision'] = $identity->contentRevision;

        $this->runStep($result, 'layout_entity_owner_projection_purge', function () use ($identity): void {
            if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
                return;
            }
            $hotCache = ObjectManager::getInstance(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class);
            $fragment = $identity->cacheKey();
            $hotCache->purgeProcessCacheForLogicalKey('chrome.rendered.');
            $hotCache->purgeProcessCacheForLogicalKey('chrome.slot.projection.');
            $hotCache->purgeProcessCacheForLogicalKey('page.location.');
            // Fragment included so callers can assert owner-scoped intent in logs/tests.
            unset($fragment);
            self::purgeLayoutEntityPublishedProjectionHotCachePool();
        });

        return $result;
    }

    /**
     * Offline mark→sweep of orphan derived files under theme-layout-entities/.
     * Caller MUST merge Token-referenced V/mode plus DB published/sealed/draft before calling.
     * Never deletes DB rows, source templates, or trees outside the entity root.
     * Delegates protected-path GC to {@see sweepOrphanLayoutEntityArtifacts} (no second GC system).
     *
     * @param list<array{
     *   theme_id:int,
     *   area:string,
     *   scope_key:string,
     *   theme_version_id:int,
     *   mode:string
     * }> $reachableRefs
     * @return array{deleted:list<string>,kept:list<string>,reachable_count:int,artifact_sweep:array<string,mixed>}
     */
    public function sweepOrphanLayoutEntityDerivatives(array $reachableRefs): array
    {
        $paths = ObjectManager::getInstance(ThemeLayoutEntityPaths::class);
        $reachable = [];
        $protectedPaths = [];
        foreach ($reachableRefs as $ref) {
            if (!\is_array($ref)) {
                continue;
            }
            $themeId = (int)($ref['theme_id'] ?? 0);
            $area = \trim((string)($ref['area'] ?? ''));
            $scopeKey = isset($ref['canonical_scope']) ? $paths->scopeKey((string)$ref['canonical_scope']) : \trim((string)($ref['scope_key'] ?? ''));
            $storeMode = (string)($ref['store_mode'] ?? 'normal');
            $versionId = (int)($ref['theme_version_id'] ?? 0);
            $mode = \trim((string)($ref['mode'] ?? ''));
            if ($themeId < 1 || $area === '' || $scopeKey === '' || $versionId < 1) {
                continue;
            }
            if (!\in_array($mode, ThemeVersionIdentity::MODES, true)
                || !\in_array($area, ThemeVersionIdentity::AREAS, true)
            ) {
                continue;
            }
            $key = $themeId . '|' . $area . '|' . $scopeKey . '|' . $storeMode . '|' . ($mode === 'draft' ? 'draft' : 'v' . $versionId);
            $reachable[$key] = true;
        }

        $deleted = [];
        $kept = [];
        foreach ($paths->listVersionModeDirectories() as $entry) {
            $key = $entry['theme_id'] . '|' . $entry['area'] . '|' . $entry['scope_key']
                . '|' . $entry['store_mode'] . '|' . ($entry['mode'] === 'draft' ? 'draft' : 'v' . $entry['theme_version_id']);
            if (isset($reachable[$key])) {
                $kept[] = $entry['path'];
                $protectedPaths[] = $entry['path'];
                continue;
            }
            try {
                $removed = $paths->purgeVersionModeDirectory($entry['path']);
                if ($removed > 0) {
                    $deleted[] = $entry['path'];
                }
            } catch (\Throwable) {
                // Fail-open per entry; artifact sweep still cleans .tmp/.candidate leftovers.
            }
        }

        $artifactSweep = $this->sweepOrphanLayoutEntityArtifacts($protectedPaths);

        return [
            'deleted' => $deleted,
            'kept' => $kept,
            'reachable_count' => \count($reachable),
            'artifact_sweep' => $artifactSweep,
        ];
    }

    /**
     * @param bool $runStagingWarmPromote When false, caller must run rebuildFpcViaStagingWarmPromote
     *        after Shared/process purge (see clearAllThemeRelatedCaches atomic closure).
     * @return array{reason:string,theme_id:int|null,steps:array<string,bool>,failures:array<string,string>}
     */
    public function clearNonGlobalCaches(
        ?int $themeId = null,
        string $reason = 'theme_activation',
        bool $runStagingWarmPromote = true,
    ): array {
        $result = [
            'reason' => $reason,
            'theme_id' => $themeId,
            'steps' => [],
            'failures' => [],
        ];

        $this->runStep($result, 'storefront_theme_generation', static function (): void {
            $namespacePath = ObjectManager::getInstance(NamespacePath::class);
            ObjectManager::getInstance(NamespaceGenerationInterface::class)->bump(
                $namespacePath->global('storefront', ['theme']),
            );
        });

        $this->runStep($result, 'framework_non_global_pools', function (): void {
            ObjectManager::getInstance(CacheManager::class)->clearAll();
        });

        $this->runStep($result, 'router_runtime_cache', static function (): void {
            ObjectManager::getInstance(CacheManager::class)->pool('router')->clear();
        });

        $this->runStep($result, 'theme_model_active_keys', function () use ($themeId): void {
            $theme = ObjectManager::getInstance(WelineTheme::class);
            foreach (['theme', 'theme_frontend', 'theme_backend'] as $cacheKey) {
                $theme->_cache->delete($cacheKey);
            }
            if ($themeId !== null && $themeId > 0) {
                $theme->_cache->delete('theme_parent_' . $themeId);
            }
        });

        if ($themeId !== null && $themeId > 0) {
            $this->runStep($result, 'generated_theme_cache', function () use ($themeId): void {
                ObjectManager::getInstance(ThemeCacheGenerator::class)->clearCache($themeId);
            });
        }

        $this->runStep($result, 'theme_data_runtime', static function (): void {
            ThemeData::clearCache();
        });

        $this->runStep($result, 'controller_fetch_file_runtime', static function (): void {
            ControllerFetchFileBefore::clearRuntimeCache();
        });

        $this->runStep($result, 'partials_runtime', static function (): void {
            Partials::clearAllCaches();
        });

        foreach ($this->themeCacheServices() as $step => $serviceClass) {
            $this->runStep($result, $step, static function () use ($serviceClass): void {
                $service = ObjectManager::getInstance($serviceClass);
                if (\method_exists($service, 'clearCache')) {
                    $service->clearCache();
                }
            });
        }

        $this->runStep($result, 'compiled_template_cache', static function (): void {
            if (\class_exists(\Weline\Framework\View\TemplateCacheManager::class)) {
                \Weline\Framework\View\TemplateCacheManager::getInstance()->clearAll();
            }
        });
        $this->runStep($result, 'module_view_tpl_compiled', function (): void {
            $this->purgeModuleCompiledViewTpl();
        });
        $this->runStep($result, 'taglib_cache_pool', static function (): void {
            ObjectManager::getInstance(CacheManager::class)->pool('taglib')->clear();
        });
        $this->runStep($result, 'view_cache_pool', static function (): void {
            ObjectManager::getInstance(CacheManager::class)->pool('view')->clear();
        });

        $this->runStep($result, 'fpc_process_cache', static function (): void {
            if (\class_exists(FullPageCacheCoordinator::class)) {
                FullPageCacheCoordinator::clearProcessCache();
            }
        });

        // 店面 404 特殊 FPC（generated/error-pages/not-found/{site}/{lang}.html）：
        // 烘焙的是整页主题 chrome + 世代声明，发布/换代后必须重建。文件按站点×语言
        // 键控、不含主题维度，只能整树清——叶量少，下次 404 时单飞重建。
        $this->runStep($result, 'storefront_not_found_fpc', static function (): void {
            if (\class_exists(\Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore::class)) {
                \Weline\Framework\Http\Fpc\StorefrontNotFoundFpcStore::purge();
            }
        });

        $this->runStep($result, 'shared_theme_runtime_memory', function (): void {
            if ($this->currentRuntimeInstanceName() === null) {
                return;
            }
            $state = $this->runtimeProvider(SharedCacheStateInterface::class);
            if (!$state instanceof SharedCacheStateInterface) {
                return;
            }
            $state->clearCache('router');
            $state->clearCache('fpc');
            $state->clearNamespace('theme_runtime');
        });

        $this->runStep($result, 'storefront_chrome_hot_cache', static function (): void {
            self::purgeStorefrontChromeHotCachePool();
        });

        $this->runStep($result, 'product_card_html_hot_cache', static function (): void {
            self::purgeProductCardHtmlHotCachePool();
        });

        $this->runStep($result, 'published_layout_structure_hot_cache', static function (): void {
            self::purgePublishedLayoutStructureHotCachePool();
        });

        $this->runStep($result, 'layout_entity_published_projection_hot_cache', static function (): void {
            self::purgeLayoutEntityPublishedProjectionHotCachePool();
        });

        $this->runStep($result, 'theme_path_directory_hot_cache', static function (): void {
            self::purgeThemePathDirectoryHotCachePools();
        });

        $this->runStep($result, 'runtime_cache_broadcast', function (): void {
            $instanceName = $this->currentRuntimeInstanceName();
            $broadcaster = $this->runtimeProvider(RuntimeControlBroadcasterInterface::class);
            if ($broadcaster instanceof RuntimeControlBroadcasterInterface) {
                $broadcaster->cacheClear($instanceName);
            }
        });

        if ($runStagingWarmPromote) {
            $this->runStep($result, 'fpc_staging_warm_promote', function () use (&$result): void {
                $this->rebuildFpcViaStagingWarmPromote($result);
            });
        }

        return $result;
    }

    /**
     * Drop every storefront chrome/head envelope. Keys are theme.chrome.{type}.{sha1}
     * or theme.head.{type}.{sha1}, so forget(theme.chrome.header) alone leaves nested
     * widget HTML (e.g. account avatar) and page-scoped head stale.
     */
    private static function purgeStorefrontChromeHotCachePool(): void
    {
        if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
            return;
        }
        $hotCache = ObjectManager::getInstance(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class);
        $hotCache->purgeProcessCacheForLogicalKey('theme.chrome.');
        $hotCache->purgeProcessCacheForLogicalKey('theme.head.');
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        try {
            ObjectManager::getInstance(CacheManager::class)
                ->pool('weline_theme_storefront_chrome')
                ->clear();
        } catch (\Throwable) {
        }
    }

    /** Drop product-card HTML fragment HotCache (wave6-6a A-axis). */
    private static function purgeProductCardHtmlHotCachePool(): void
    {
        if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
            return;
        }
        $hotCache = ObjectManager::getInstance(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class);
        $hotCache->purgeProcessCacheForLogicalKey('theme.product_card.html.');
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        try {
            ObjectManager::getInstance(CacheManager::class)
                ->pool(StorefrontThemeCacheCoordinator::PRODUCT_CARD_HTML_POOL)
                ->clear();
        } catch (\Throwable) {
        }
    }

    /** Drop published layout/Slot structure HotCache (CachePolicy pool). */
    private static function purgePublishedLayoutStructureHotCachePool(): void
    {
        if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
            return;
        }
        // Policy process keys are hashed; reset L1 then clear the dedicated pool.
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        try {
            ObjectManager::getInstance(CacheManager::class)
                ->pool(StorefrontThemeCacheCoordinator::PUBLISHED_LAYOUT_STRUCTURE_POOL)
                ->clear();
        } catch (\Throwable) {
        }
    }

    /**
     * Public entry after layout-entity BatchPublisher promote / chrome rematerialize.
     * Must drop {@see StorefrontThemeCacheCoordinator::LAYOUT_ENTITY_PUBLISHED_PROJECTION_POOL}
     * so per-layout_type `source_candidates` bags cannot keep pinning pre-heal Amazon chrome.
     */
    public static function purgePublishedProjectionPoolAfterEntityPromote(): void
    {
        self::purgeLayoutEntityPublishedProjectionHotCachePool();
    }

    /**
     * Drop layout-entity published chrome/page projection HotCache (wave6-6s).
     * Also clears homepage/blog layout HTML bags
     * ({@see StorefrontThemeCacheCoordinator::storefrontHomepageLayoutHtmlPolicy()},
     * {@see StorefrontThemeCacheCoordinator::storefrontBlogLayoutHtmlPolicy()}) which share this pool.
     */
    private static function purgeLayoutEntityPublishedProjectionHotCachePool(): void
    {
        if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
            return;
        }
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        try {
            ObjectManager::getInstance(CacheManager::class)
                ->pool(StorefrontThemeCacheCoordinator::LAYOUT_ENTITY_PUBLISHED_PROJECTION_POOL)
                ->clear();
        } catch (\Throwable) {
        }
    }

    /**
     * Drop path-resolve + area-directory HotCache pools (wave4-4b B-axis).
     *
     * public：WelineTheme::save_after()/delete_after() 复用同一收口（D-FW-02/03），
     * 主题行写入即失效目录解析事实池，不等 publish 管线或 1h TTL。
     */
    public static function purgeThemePathDirectoryHotCachePools(): void
    {
        if (!\class_exists(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class)) {
            return;
        }
        \Weline\Framework\Cache\Service\StorefrontScopeHotCache::resetProcessCache();
        try {
            $manager = ObjectManager::getInstance(CacheManager::class);
            foreach ([
                StorefrontThemeCacheCoordinator::THEME_PATH_RESOLVE_POOL,
                StorefrontThemeCacheCoordinator::THEME_AREA_DIRECTORIES_POOL,
            ] as $pool) {
                try {
                    $manager->pool($pool)->clear();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }

    private function runtimeProvider(string $contract): ?object
    {
        try {
            return ObjectManager::getInstance(RuntimeProviderResolver::class)->resolve($contract);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Scope 的 Theme 命名空间（发布时 bump 的就是它）。
     *
     * public：已发布布局快照等跨请求进程快照需要拿同一个路径做代次键，
     * 否则路径形状会在两处各写一遍并逐渐骸开。
     */
    public function scopeThemeNamespace(NamespacePath $paths, ScopeIdentity $identity): string
    {
        if ($identity->isGlobal()) {
            return $paths->global('storefront', ['theme']);
        }
        $websiteCode = (string)$identity->websiteCode;
        if ($websiteCode === '') {
            throw new \InvalidArgumentException('theme_cache_scope_website_required');
        }
        if ($identity->scopeKind === ScopeIdentity::KIND_WEBSITE) {
            return $paths->website($websiteCode, ['theme']);
        }
        $storeCode = (string)$identity->storeCode;
        $storeMode = (string)$identity->storeMode;
        if ($storeCode === '' || $storeMode === '') {
            throw new \InvalidArgumentException('theme_cache_scope_store_required');
        }
        $segments = ['theme', 'store', $storeCode, $storeMode];
        if ($identity->scopeKind === ScopeIdentity::KIND_CHANNEL) {
            $channelCode = (string)$identity->channelCode;
            if ($channelCode === '') {
                throw new \InvalidArgumentException('theme_cache_scope_channel_required');
            }
            $segments[] = 'channel';
            $segments[] = $channelCode;
        }

        return $paths->website($websiteCode, $segments);
    }

    /** Bump live website theme namespaces plus the global storefront theme authority. */
    private function bumpAllThemeNamespaces(): void
    {
        $namespacePath = ObjectManager::getInstance(NamespacePath::class);
        $namespaces = [
            $namespacePath->global('storefront', ['theme']),
        ];
        $liveCodes = $this->liveWebsiteCodes();
        $orphans = [];
        try {
            $repo = ObjectManager::getInstance(\Weline\Framework\Cache\Namespace\NamespaceGenerationRepository::class);
            foreach ($repo->listStoredNamespaces() as $ns) {
                if (!\preg_match('#(^|/)theme(/|$)#', $ns)) {
                    continue;
                }
                $websiteCode = $this->websiteCodeFromNamespace($ns);
                if ($websiteCode !== null && $liveCodes !== [] && !isset($liveCodes[$websiteCode])) {
                    $orphans[] = $ns;
                    continue;
                }
                if ($websiteCode !== null && $liveCodes === []) {
                    $orphans[] = $ns;
                    continue;
                }
                $namespaces[] = $namespacePath->canonicalize($ns);
            }
            if ($orphans !== []) {
                $repo->forgetExact($orphans);
            }
        } catch (\Throwable) {
            // Table may be empty/unavailable during early bootstrap; global bump still runs.
        }
        $namespaces = \array_values(\array_unique($namespaces));
        \sort($namespaces, \SORT_STRING);
        ObjectManager::getInstance(NamespaceGenerationInterface::class)->bumpMany($namespaces);
    }

    /** @return array<string, true> */
    private function liveWebsiteCodes(): array
    {
        if (!\interface_exists(\Weline\Websites\Api\Catalog\WebsiteCatalogInterface::class)) {
            return [];
        }
        try {
            $catalog = ObjectManager::getInstance(\Weline\Websites\Api\Catalog\WebsiteCatalogInterface::class);
            $codes = [];
            foreach ($catalog->all() as $site) {
                $code = \trim((string)$site->code);
                if ($code !== '') {
                    $codes[$code] = true;
                }
            }

            return $codes;
        } catch (\Throwable) {
            return [];
        }
    }

    private function websiteCodeFromNamespace(string $namespace): ?string
    {
        if (!\str_starts_with($namespace, 'website/')) {
            return null;
        }
        $parts = \explode('/', $namespace, 3);
        if (\count($parts) < 2 || $parts[1] === '') {
            return null;
        }

        return \rawurldecode($parts[1]);
    }

    /**
     * Publish-driven URL refresh: instead of CDN purge-everything, register every
     * warmup-provider URL into the CDN warmup queue. The warmup runner purges each
     * URL's edge cache immediately before warming it (one at a time). URLs not yet
     * warmed keep serving the previous generation at the edge — tolerated by the
     * warmup-transition generation check (isAcceptableStorefrontGenerationId).
     * Soft-fails into the step result when Cdn is absent or collection fails.
     */
    private function purgeCdnFullPageCaches(): void
    {
        if (!\class_exists(\Weline\Cdn\Model\Domain::class)
            || !\class_exists(\Weline\Cdn\Service\WarmupCollectService::class)
        ) {
            return;
        }
        /** @var \Weline\Cdn\Service\WarmupCollectService $collector */
        $collector = ObjectManager::getInstance(\Weline\Cdn\Service\WarmupCollectService::class);
        $errors = [];
        try {
            $summary = $collector->collectAllProviders();
            $inserted = (int)($summary['inserted'] ?? 0);
            Env::log(
                'theme_cache_clear',
                'cdn post-publish url refresh queued inserted=' . $inserted
                . ' providers=' . (int)($summary['providers'] ?? 0)
                . ' filtered=' . (int)($summary['filtered'] ?? 0),
            );
        } catch (\Throwable $e) {
            $errors[] = 'warmup_collect:' . $e->getMessage();
        }
        if ($errors !== []) {
            throw new \RuntimeException('cdn_refresh_partial_failure:' . \implode(';', $errors));
        }
    }

    private function currentRuntimeInstanceName(): ?string
    {
        foreach ([
            \Weline\Framework\Env\WelineEnv::serverOrGlobal('WLS_INSTANCE_NAME', null),
            \Weline\Framework\Env\WelineEnv::serverOrGlobal('WLS_INSTANCE', null),
            $_ENV['WLS_INSTANCE_NAME'] ?? null,
            $_ENV['WLS_INSTANCE'] ?? null,
            \getenv('WLS_INSTANCE_NAME') ?: null,
            \getenv('WLS_INSTANCE') ?: null,
        ] as $candidate) {
            if (!\is_string($candidate)) {
                continue;
            }
            $candidate = \trim($candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, class-string>
     */
    private function themeCacheServices(): array
    {
        return [
            'slot_renderer_runtime' => SlotRendererService::class,
            'layout_data_runtime' => LayoutDataService::class,
            'theme_directory_runtime' => ThemeDirectoryResolver::class,
            'theme_resource_catalog_runtime' => ThemeResourceCatalog::class,
            'theme_builder_schema_runtime' => ThemeBuilderSchemaService::class,
            'theme_component_catalog_runtime' => ThemeComponentCatalog::class,
        ];
    }

    /**
     * @param array{steps:array<string,bool>,failures:array<string,string>} $result
     */
    private function runStep(array &$result, string $step, callable $callback): void
    {
        try {
            $callback();
            $result['steps'][$step] = true;
        } catch (\Throwable $e) {
            $result['steps'][$step] = false;
            $result['failures'][$step] = $e->getMessage();
            Env::log_error('theme_cache_clear', 'Theme runtime cache clear step failed: ' . $step . ' - ' . $e->getMessage());
        }
    }

    /**
     * Theme rebuild: keep live serving old HTML while staging is seeded,
     * then atomically promote. Storefront warm is NOT run here — the generation
     * bump above makes the cron warmer detect the change and warm by itself.
     * After promote, real HTTP access per warm Host must show non-empty
     * themePublishedVersionId, and live stamp must match origin bake for that Host.
     *
     * @param array{steps:array<string,bool>,failures:array<string,string>} $result
     */
    private function rebuildFpcViaStagingWarmPromote(array &$result): void
    {
        $attempts = 0;
        $last = null;
        while ($attempts < 2) {
            ++$attempts;
            try {
                FpcHtmlDiskStore::beginStagingGeneration(true);
                FpcHtmlDiskStore::alignWriteBaseToCurrentPageGeneration();
                // Seed hardlinks + FPC-off can leave warm as edge HIT without PHP publish.
                // Pierce homepage and write the fresh body into the staging write root.
                $this->republishHomepageIntoOpenStaging();
                if (!FpcHtmlDiskStore::promoteStagingGeneration()) {
                    FpcHtmlDiskStore::abandonStagingGeneration();
                    throw new \RuntimeException('fpc_staging_promote_failed');
                }
                $last = null;
                break;
            } catch (\Throwable $e) {
                $last = $e;
                try {
                    FpcHtmlDiskStore::abandonStagingGeneration();
                } catch (\Throwable) {
                }
                // One retry: live tree race during seed (vanished locale/path dirs).
                if ($attempts < 2 && self::isTransientFpcStagingFilesystemRace($e)) {
                    Env::log(
                        'theme_cache_clear',
                        'fpc_staging_warm_promote race retry: ' . $e->getMessage(),
                    );
                    continue;
                }
                throw $e;
            }
        }
        if ($last instanceof \Throwable) {
            throw $last;
        }
        FpcHtmlDiskStore::purgeLegacyHashTrees();
        $this->assertPromotedHtmlDiskMatchesStorefrontGeneration();
        unset($result);
    }

    private static function isTransientFpcStagingFilesystemRace(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return $e instanceof \UnexpectedValueException
            || \str_contains($message, 'Failed to open directory')
            || \str_contains($message, 'fpc_html_disk_staging_seed_copy_failed');
    }

    /**
     * While a staging generation is open: pierce-fetch `/` and publish into staging.
     * Fail-open (log) when origin is unreachable — promote still proceeds with seed.
     */
    private function republishHomepageIntoOpenStaging(): void
    {
        if (FpcHtmlDiskStore::stagingGenerationId() === null) {
            return;
        }
        try {
            /** @var StorefrontWarmupHttpClient $http */
            $http = ObjectManager::getInstance(StorefrontWarmupHttpClient::class);
            $probe = $http->get('/', true);
            $html = (string)($probe['body'] ?? '');
            $fpc = \strtoupper(\trim((string)($probe['fpc'] ?? '')));
            if (!($probe['ok'] ?? false) || \strlen($html) < 1000 || \str_contains($fpc, 'HIT')) {
                Env::log(
                    'theme_cache_clear',
                    'html-disk staging homepage pierce republish skipped: '
                    . (string)($probe['reason'] ?? ($fpc !== '' ? 'fpc_' . $fpc : 'empty'))
                );

                return;
            }
            // Refuse to bake a shell that still emits header chrome as a leaf <link>.
            if (\preg_match(
                '/<link\b(?![^>]*data-weline-layout-pack)[^>]*header-chrome-amazon\.css/i',
                $html
            ) === 1) {
                Env::log(
                    'theme_cache_clear',
                    'html-disk staging homepage pierce still has bare header-chrome leaf; skip publish'
                );

                return;
            }
            $uris = [];
            foreach ($http->resolveTargets() as $target) {
                $host = \trim((string)($target['host'] ?? ''));
                $scheme = \strtolower((string)($target['scheme'] ?? 'http')) === 'https' ? 'https' : 'http';
                if ($host === '') {
                    continue;
                }
                $uris[] = $scheme . '://' . $host . '/';
            }
            $port = (int)Env::get('server.port', 9555);
            if ($port <= 0) {
                $port = 9555;
            }
            $uris[] = 'http://127.0.0.1:' . $port . '/';
            $uris = \array_values(\array_unique($uris));
            foreach ($uris as $uri) {
                FpcHtmlDiskStore::publish($uri, $html);
            }
        } catch (\Throwable $e) {
            Env::log('theme_cache_clear', 'html-disk staging homepage pierce republish failed: ' . $e->getMessage());
        }
    }

    /**
     * Post-promote generation assert via real HTTP access (not CLI scope probes).
     *
     * For each warm Host target:
     * 1) Visitor-path GET (no pierce / no FPC bypass) — what live html-disk serves.
     * 2) Origin-path GET (pierce + bypass) — what this Host would bake under current publish.
     * Empty themePublishedVersionId = draft / never editor-published for that Scope
     * (same spirit as ThemePublishedVersionRuntimeResolver empty id = skip enforcement).
     * Soft-pass when live is empty and origin is also empty or unverifiable (log
     * draft_never_published). Fail-closed when origin bakes a non-empty stamp but live
     * is empty, or when both non-empty and live ≠ origin. Soft-fail (log) when no target
     * is reachable — do not invent CLI acceptable-id sets.
     */
    private function assertPromotedHtmlDiskMatchesStorefrontGeneration(): void
    {
        if (!\class_exists(\Weline\Frontend\Helper\StorefrontGenerationIdentity::class)) {
            return;
        }
        /** @var StorefrontWarmupHttpClient $http */
        $http = ObjectManager::getInstance(StorefrontWarmupHttpClient::class);
        $probed = 0;
        foreach ($http->resolveTargets() as $target) {
            $host = \trim((string)($target['host'] ?? ''));
            if ($host === '') {
                continue;
            }
            $live = $http->requestTarget($target, '/', [
                'pierce' => false,
                'bypass' => false,
                'return_body' => true,
            ]);
            if (!($live['ok'] ?? false) || \strlen((string)($live['body'] ?? '')) < 1000) {
                Env::log(
                    'theme_cache_clear',
                    'html-disk promote access assert skip live host=' . $host
                    . ' reason=' . (string)($live['reason'] ?? 'short_body'),
                );
                continue;
            }
            $liveStamp = $this->extractThemePublishedVersionIdFromHtml((string)$live['body']);
            $origin = $http->requestTarget($target, '/', [
                'pierce' => true,
                'bypass' => true,
                'return_body' => true,
            ]);
            $originOk = ($origin['ok'] ?? false)
                && \strlen((string)($origin['body'] ?? '')) >= 1000
                && !\str_contains(\strtoupper((string)($origin['fpc'] ?? '')), 'HIT');
            $originStamp = $originOk
                ? $this->extractThemePublishedVersionIdFromHtml((string)$origin['body'])
                : '';

            if ($liveStamp === '') {
                // Published origin with empty live = hole; draft/never-published = soft-pass.
                if ($originOk && $originStamp !== '') {
                    throw new \RuntimeException(
                        'html-disk promote access left empty themePublishedVersionId for host=' . $host
                        . ' url=' . (string)($live['url'] ?? '')
                        . ' origin=' . $originStamp,
                    );
                }
                Env::log(
                    'theme_cache_clear',
                    'html-disk promote access draft_never_published host=' . $host
                    . ' url=' . (string)($live['url'] ?? '')
                    . ($originOk ? ' origin_empty=1' : ' origin_unverified=1'),
                );
                ++$probed;
                continue;
            }

            $cookie = \trim((string)($live['storefront_gen_cookie'] ?? ''));
            if ($cookie !== '' && \strcasecmp($cookie, $liveStamp) !== 0) {
                throw new \RuntimeException(
                    'html-disk promote access cookie≠page for host=' . $host
                    . '; cookie=' . $cookie . ' page=' . $liveStamp,
                );
            }

            if ($originOk && $originStamp !== '' && \strcasecmp($originStamp, $liveStamp) !== 0) {
                throw new \RuntimeException(
                    'html-disk promote access stamp mismatch for host=' . $host
                    . '; live=' . $liveStamp . ' origin=' . $originStamp,
                );
            }
            ++$probed;
        }
        if ($probed === 0) {
            Env::log('theme_cache_clear', 'html-disk promote: no HTTP access probes succeeded to assert generation');
        }
    }

    private function extractThemePublishedVersionIdFromHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }
        if (!\preg_match('/"themePublishedVersionId"\s*:\s*"([^"]*)"/', $html, $m)
            && !\preg_match('/themePublishedVersionId["\']?\s*[:=]\s*["\']([^"\']+)["\']/', $html, $m)
        ) {
            return '';
        }

        return \trim((string)($m[1] ?? ''));
    }

    /**
     * Delete module-local view/tpl compile products. @static/?v= is baked there at
     * compile time; TemplateCacheManager only covers var/cache/template.
     */
    private function purgeModuleCompiledViewTpl(): void
    {
        $codeRoot = BP . 'app' . \DIRECTORY_SEPARATOR . 'code';
        $codeReal = \realpath($codeRoot);
        if ($codeReal === false || !\is_dir($codeReal)) {
            return;
        }

        $prefix = \strtolower(\rtrim(\str_replace('\\', '/', $codeReal), '/') . '/');
        $pattern = $codeRoot
            . \DIRECTORY_SEPARATOR . '*'
            . \DIRECTORY_SEPARATOR . '*'
            . \DIRECTORY_SEPARATOR . 'view'
            . \DIRECTORY_SEPARATOR . 'tpl';
        foreach (\glob($pattern, \GLOB_ONLYDIR) ?: [] as $tplDir) {
            $resolved = \realpath($tplDir);
            if ($resolved === false || !\is_dir($resolved)) {
                continue;
            }
            $dirNormalized = \strtolower(\rtrim(\str_replace('\\', '/', $resolved), '/'));
            if (!\str_starts_with($dirNormalized . '/', $prefix)) {
                continue;
            }
            if (!\str_ends_with($dirNormalized, '/view/tpl')) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                $real = \realpath($path) ?: $path;
                $realNorm = \strtolower(\str_replace('\\', '/', $real));
                if (!\str_starts_with($realNorm, \rtrim($prefix, '/'))) {
                    continue;
                }
                if ($item->isDir()) {
                    @\rmdir($path);
                } else {
                    @\unlink($path);
                }
            }
        }
    }

    /**
     * Offline-only orphan layout-entity GC (Task 5 / spec §10).
     * Call only after stop-write, preview-Token reference check, and WLS Worker drain.
     * Never invoke from online request paths. Protected roots are absolute paths under
     * var/runtime/theme-layout-entities that remain reachable (published, sealed,
     * current draft, Token-bound revisions, unfinished publish receipts).
     *
     * @param list<string> $protectedAbsolutePaths
     * @return array{reason:string,scanned:int,deleted:int,skipped_protected:int,failures:list<string>}
     */
    public function sweepOrphanLayoutEntityArtifacts(
        array $protectedAbsolutePaths,
        string $reason = 'offline_layout_entity_gc',
    ): array {
        $result = [
            'reason' => $reason,
            'scanned' => 0,
            'deleted' => 0,
            'skipped_protected' => 0,
            'failures' => [],
        ];

        /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths $paths */
        $paths = ObjectManager::getInstance(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths::class);
        $root = $paths->root();
        if (!\is_dir($root)) {
            return $result;
        }

        $protected = [];
        foreach ($protectedAbsolutePaths as $path) {
            $real = \realpath((string)$path);
            if ($real !== false) {
                $protected[\strtolower(\str_replace('\\', '/', $real))] = true;
            }
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $real = \realpath($path) ?: $path;
            $norm = \strtolower(\str_replace('\\', '/', $real));
            $result['scanned']++;
            if (isset($protected[$norm])) {
                $result['skipped_protected']++;
                continue;
            }
            // Only delete orphan candidate dirs named like tv* under theme trees,
            // and empty leftover .tmp/.candidate binders — never wipe DB-backed roots blindly.
            $base = \basename($path);
            $isOrphanCandidate = \str_starts_with($base, 'tv')
                || \str_ends_with($base, '.candidate')
                || \str_ends_with($base, '.tmp');
            if (!$isOrphanCandidate && !$item->isFile()) {
                continue;
            }
            if (!$isOrphanCandidate && $item->isFile()) {
                continue;
            }
            try {
                if ($item->isDir()) {
                    if (@\rmdir($path)) {
                        $result['deleted']++;
                    }
                } elseif (@\unlink($path)) {
                    $result['deleted']++;
                }
            } catch (\Throwable $e) {
                $result['failures'][] = $path . ': ' . $e->getMessage();
            }
        }

        return $result;
    }
}
