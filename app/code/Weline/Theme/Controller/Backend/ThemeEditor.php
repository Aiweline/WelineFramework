<?php

declare(strict_types=1);

namespace Weline\Theme\Controller\Backend;


use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Cookie;
use Weline\Framework\Http\ResponseTerminateException;
use Weline\Framework\Http\Sse\SseWriter;
use Weline\Framework\Http\Url;
use Weline\Theme\Model\ThemeLayout;
use Weline\Theme\Model\ThemeLayoutVersion;
use Weline\Theme\Model\ThemeVirtualLayout;
use Weline\Theme\Model\WelineTheme;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\RuntimeProviderResolver;
use Weline\I18n\Api\Localization\LocaleCatalogInterface;
use Weline\I18n\Service\LocaleCatalogScopeResolver;
use Weline\I18n\Taglib\LanguageSwitcher;
use Weline\Theme\Service\EditorLockService;
use Weline\Theme\Service\LayoutValueHydrationRegistry;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\PreviewNavigationResolver;
use Weline\Theme\Service\PreviewTokenService;
use Weline\Theme\Service\ThemeApplicationUsageService;
use Weline\Theme\Service\ThemePreviewEntryApplication;
use Weline\Theme\Service\ThemePreviewTypedEditorContextBinder;
use Weline\Theme\Service\SharedChromeService;
use Weline\Theme\Service\SlotRendererService;
use Weline\Theme\Service\ThemeCacheGenerator;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemeLayoutService;
use Weline\Theme\Service\ThemeLayoutScopeNormalizer;
use Weline\Theme\Service\ThemeLayoutVersionService;
use Weline\Theme\Service\ThemeMetaIdentityService;
use Weline\Theme\Service\ThemePageTypeResolver;
use Weline\Theme\Service\ThemePlaceableRegistry;
use Weline\Theme\Service\ThemeResourceCatalog;
use Weline\Theme\Service\ThemeEditorDraftResetService;
use Weline\Theme\Service\ThemeFactoryResetService;
use Weline\Theme\Service\ThemeRuntimeCacheCleaner;
use Weline\Theme\Service\ThemeRuntimeLayoutResolver;
use Weline\Theme\Service\ThemeSlotContractService;
use Weline\Theme\Service\TemplateInlineWidgetMerger;
use Weline\Theme\Service\DefaultLayoutSeeder;
use Weline\Theme\Service\WidgetDefaultInjectionService;
use Weline\Theme\Service\WidgetLibraryTabResolver;
use Weline\Theme\Service\WidgetPositionResolver;
use Weline\Widget\Api\Param\ParamFormRendererInterface;
use Weline\Widget\Api\WidgetRegistryInterface;
use Weline\Meta\Api\Data\MetaConfigIdentity;
use Weline\Meta\Api\MetaConfigRepositoryInterface;
use Weline\Meta\Api\ParamDefinitionNormalizerInterface;
use Weline\Theme\Helper\ComponentMetaParser;
use Weline\Theme\Helper\PreviewManager;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Helper\ThemePathResolver;
use Weline\Theme\Observer\ControllerFetchFileBefore;
use Weline\Theme\Service\PreviewThemeScopeService;
use Weline\Theme\Service\ThemeTargetIdentityResolver;
use Weline\Theme\Service\ThemeTargetTypeRegistry;
use Weline\Theme\Service\Ui\ThemeEditorMarkupRenderer;
use Weline\SystemConfig\Api\Scope\ScopeContext;
use Weline\SystemConfig\Api\Scope\ScopeSelectorCatalogInterface;
use Weline\Theme\Service\Scoped\ThemeScopedLayoutWriteService;
use Weline\Theme\Service\Scoped\ThemeScopedWorkspaceRequestService;
use Weline\Theme\Service\Scoped\ThemeEditorContextFactory;
use Weline\Theme\Service\Scoped\ThemeLayoutSnapshotNormalizer;
use Weline\Theme\Service\Scoped\ThemeScopedPreviewResolver;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface;
use Weline\SystemConfig\Api\Scope\ScopeIdentityCatalogInterface;
use Weline\Theme\Api\Scoped\ThemeEditorContext;
use Weline\Theme\Api\Scoped\ThemePatchCommand;
use Weline\Theme\Api\Scoped\ThemeScopedWorkspaceInterface;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Api\Version\ThemeVersionPublicationInterface;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Model\ThemeScopeVersionResourceSnapshot;
use Weline\Theme\Model\ThemeScopeVersionSelection;
use Weline\Theme\Model\ThemeScopeVersionWidgetDecision;
use Weline\Theme\Service\ThemeScopeVersionService;
use Weline\Theme\Service\Version\ThemeVersionPublicationService;
use Weline\Theme\Service\Version\ThemeVersionScopePropagator;
use Weline\Theme\Service\Version\ThemeVersionSelectionResolver;
use Weline\Theme\Service\Version\ThemeVersionSnapshotBuilder;

/**
 * 主题编辑器控制器
 */
#[Acl('Weline_Theme::theme_visual_editor', '可视化编辑', 'palette', '编辑网站、店铺与渠道主题')]
class ThemeEditor extends BackendController
{
    private const EVENT_THEME_EDITOR_RESULT_AFTER = 'Weline_Theme::theme_editor::result_after';

    private WelineTheme $welineTheme;
    private ThemeLayoutService $layoutService;
    private ThemeLayoutVersionService $versionService;
    private ThemeCacheGenerator $cacheGenerator;
    private WidgetPositionResolver $positionResolver;
    private WidgetRegistryInterface $widgetRegistry;
    private ThemeLayout $themeLayout;
    private PreviewTokenService $previewTokenService;
    private EditorLockService $editorLockService;
    private ParamFormRendererInterface $paramFormRenderer;
    private ThemeEditorMarkupRenderer $editorMarkupRenderer;

    private function useThemeEditorShellLayout(): void
    {
        $this->layoutType = 'theme-editor.default';

        $meta = $this->getTemplate()->getData('meta');
        $meta = is_array($meta) ? $meta : [];
        $meta['showHeader'] = false;
        $meta['showSidebar'] = false;
        $meta['showFooter'] = false;
        $meta['showRightSidebar'] = false;
        $meta['showPageHeader'] = false;

        $this->assign('meta', $meta);
        $this->assign('layoutShowPageHeader', false);
    }

    public function __construct(
        WelineTheme $welineTheme,
        ThemeLayoutService $layoutService,
        ThemeLayoutVersionService $versionService,
        ThemeCacheGenerator $cacheGenerator,
        WidgetPositionResolver $positionResolver,
        WidgetRegistryInterface $widgetRegistry,
        ThemeLayout $themeLayout,
        mixed $meta = null,
        ?PreviewTokenService $previewTokenService = null,
        ?EditorLockService $editorLockService = null,
        ?ParamFormRendererInterface $paramFormRenderer = null,
        ?ThemeEditorMarkupRenderer $editorMarkupRenderer = null,
    ) {
        $this->welineTheme = $welineTheme;
        $this->layoutService = $layoutService;
        $this->versionService = $versionService;
        $this->cacheGenerator = $cacheGenerator;
        $this->positionResolver = $positionResolver;
        $this->widgetRegistry = $widgetRegistry;
        $this->themeLayout = $themeLayout;
        $this->previewTokenService = $previewTokenService
            ?? ObjectManager::getInstance(PreviewTokenService::class);
        $this->editorLockService = $editorLockService
            ?? ObjectManager::getInstance(EditorLockService::class);
        $this->paramFormRenderer = $paramFormRenderer
            ?? ObjectManager::getInstance(ParamFormRendererInterface::class);
        $this->editorMarkupRenderer = $editorMarkupRenderer
            ?? ObjectManager::getInstance(ThemeEditorMarkupRenderer::class);
    }

    private function dispatchThemeEditorResultAfter(string $result, string $action): string
    {
        $eventData = new \Weline\Framework\DataObject\DataObject([
            'action' => $action,
            'result' => $result,
            'controller' => $this,
            'request' => $this->request,
        ]);

        $this->getEventManager()->dispatch(self::EVENT_THEME_EDITOR_RESULT_AFTER, $eventData);

        return (string)$eventData->getData('result');
    }

    /**
     * 判断主题目录是否包含后端（backend）区域
     * 无 backend 目录时可视化编辑仅用前端
     */
    private function themeHasBackendDir(WelineTheme $theme): bool
    {
        $themePath = $theme->getPath();
        if ($themePath === '' || !is_dir($themePath)) {
            return false;
        }
        $base = rtrim($themePath, \DIRECTORY_SEPARATOR);
        $ds = \DIRECTORY_SEPARATOR;
        return is_dir($base . $ds . 'view' . $ds . 'theme' . $ds . 'backend')
            || is_dir($base . $ds . 'theme' . $ds . 'backend')
            || is_dir($base . $ds . 'backend');
    }

    /**
     * 可视化编辑发布后：只失效当前范围/主题版本相关缓存。
     * 禁止 clearAllThemeRelatedCaches（会清空全部网站 FPC）。
     */
    private function flushFullPageCache(?ThemeEditorContext $context = null, ?int $themeId = null): void
    {
        try {
            $cleaner = ObjectManager::getInstance(ThemeRuntimeCacheCleaner::class);
            $resolvedThemeId = ($themeId !== null && $themeId > 0)
                ? $themeId
                : (($context instanceof ThemeEditorContext && $context->themeId > 0) ? $context->themeId : null);
            if ($context instanceof ThemeEditorContext) {
                $app = $context->application;
                $ownerScope = trim((string)($app?->versionOwnerScope ?? ''));
                if ($ownerScope === '') {
                    $ownerScope = trim((string)$context->scope->storageScope);
                }
                $versionId = max(0, (int)($app?->themeVersionId ?? 0));
                $tid = ($resolvedThemeId !== null && $resolvedThemeId > 0)
                    ? $resolvedThemeId
                    : max(0, (int)($app?->themeId ?? 0));
                if ($tid >= 1 && $ownerScope !== '') {
                    $identity = new \Weline\Theme\Api\Version\ThemeVersionIdentity(
                        themeId: $tid,
                        canonicalScope: $ownerScope,
                        storeMode: trim((string)($app?->versionOwnerStoreMode ?? $context->scope->storeMode)),
                        area: $context->area === 'backend'
                            ? \Weline\Theme\Api\Version\ThemeVersionIdentity::AREA_BACKEND
                            : \Weline\Theme\Api\Version\ThemeVersionIdentity::AREA_FRONTEND,
                        themeVersionId: $versionId,
                        mode: \Weline\Theme\Api\Version\ThemeVersionIdentity::MODE_FORMAL,
                        contentRevision: max(0, (int)($app?->contentRevision ?? 0)),
                    );
                    $cleaner->invalidateAfterVersionPublish($identity, 'theme_editor_publish');

                    return;
                }
            }
            if ($context instanceof ThemeEditorContext) {
                // BUG-169：fromStorageScope 返回 ?ScopeIdentity 非 ScopeContext——
                // 直喂 clearScopedCaches(ScopeContext) 必 TypeError；须 contextFromIdentity 包装。
                $scopeHierarchy = ObjectManager::getInstance(
                    \Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface::class
                );
                $scopeIdentity = $scopeHierarchy->fromStorageScope($context->scope->storageScope, true);
                if ($scopeIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity) {
                    $cleaner->clearScopedCaches(
                        $scopeHierarchy->contextFromIdentity($scopeIdentity),
                        $resolvedThemeId,
                        'theme_editor_publish'
                    );
                }
            }
        } catch (\Throwable $e) {
            // A successful publish must not be rolled back only because a
            // best-effort runtime cache invalidation step failed.
        }
    }

    /**
     * 编辑器主页
     */
    public function index()
    {
        $this->useThemeEditorShellLayout();

        $previewContextService = $this->getPreviewContextService();
        $editingThemeId = (int)$this->request->getParam('theme_id', 0);
        $pageType = (string)$this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME);
        $editorArea = $this->resolveRequestedEditorArea();
        $scopeCatalog = ObjectManager::getInstance(ScopeSelectorCatalogInterface::class)->build(
            (string)$this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE),
            null,
            $this->themeScopeClaimsForEditorShell($editingThemeId),
        );
        $scopeLegacyReadonly = !empty($scopeCatalog['legacy_readonly']);
        $selectedScope = $scopeLegacyReadonly
            ? (string)($scopeCatalog['legacy_scope'] ?? '')
            : (string)$scopeCatalog['selected_scope'];
        $scopeContext = null;
        if (!$scopeLegacyReadonly) {
            try {
                $selectedIdentity = ScopeIdentity::fromArray((array)$scopeCatalog['selected_identity']);
                $scopeContext = ObjectManager::getInstance(ScopeHierarchyInterface::class)
                    ->contextFromIdentity($selectedIdentity);
            } catch (\Throwable) {
            }
        }
        $themeListUrl = $this->_url->getBackendUrl('theme/backend');
        // switchScope clears theme_id so websites_theme_application (+ Theme Default) becomes authority.
        // Resolve application theme (then registered Default) before bouncing to the list.
        if ($editingThemeId <= 0) {
            $editingThemeId = $this->resolveThemeIdFromScopeBinding($scopeContext, $editorArea);
        }
        if ($editingThemeId <= 0) {
            $this->getMessageManager()->addError(
                $scopeContext !== null
                    ? __('当前作用范围未配置店面主题应用，且无法解析注册默认主题。请先在网站信息中配置店面主题。')
                    : __('Missing theme ID')
            );
            return $this->redirect($themeListUrl);
        }
        $editingTheme = $this->loadThemeModel($editingThemeId);
        if (!$editingTheme?->getId()) {
            $this->getMessageManager()->addError(__('Theme does not exist.'));
            return $this->redirect($themeListUrl);
        }

        // Gate on real backend skin dir only — never treat backend_theme_id>0 as
        // "has backend". Design themes (hanfu/grocery/…) often lack backend/;
        // showing 后端 would load a fake area or storefront and confuse editors.
        // Coerce BEFORE prepareAssetEditorInput so a stale ?editor_area=backend
        // cannot throw theme_asset_editor_theme_unavailable.
        $frontendHasBackend = $this->themeHasBackendDir($editingTheme);
        if (!$frontendHasBackend) {
            $editorArea = PreviewContextService::AREA_FRONTEND;
        }
        // Backend shell must not keep a storefront leftover page_type (homepage).
        // Stale ?page_type=homepage + backend area confuses the toolbar and, with
        // outdated static JS that always painted storefront canvas, showed 店面
        // while 编辑区域 still read 后端.
        if ($editorArea === PreviewContextService::AREA_BACKEND) {
            $normalizedPageType = strtolower(trim($pageType));
            if ($normalizedPageType === ''
                || $normalizedPageType === 'homepage'
                || $normalizedPageType === 'home'
                || $normalizedPageType === ThemeLayout::PAGE_TYPE_HOME
                || $normalizedPageType === 'default'
            ) {
                $pageType = ThemeLayout::PAGE_TYPE_DASHBOARD;
            }
        }

        if ($scopeContext instanceof ScopeContext) {
            $assetInput = $this->prepareAssetEditorInput(['editor_context' => [
                'theme_id' => $editingThemeId, 'area' => $editorArea, 'scope' => $scopeContext->toArray(),
            ]]);
            $scopeContext = \Weline\Theme\Api\Scoped\ThemeContentScope::fromArray($assetInput['editor_context']['scope']);
        }

        $frontendTheme = $editingTheme;
        $backendTheme = $editingTheme;
        $context = $previewContextService->buildContext([
            'frontend_theme_id' => $editingThemeId,
            'backend_theme_id' => $editingThemeId,
            'editor_area' => $editorArea,
            'shell' => PreviewContextService::SHELL_THEME_EDITOR,
            'preview_token' => '',
            'preview_mode' => (string)$this->request->getParam('preview_mode', PreviewContextService::DEFAULT_PREVIEW_MODE),
            'status' => (string)$this->request->getParam('status', PreviewContextService::DEFAULT_STATUS),
            'version_id' => (int)$this->request->getParam('version_id', 0) ?: null,
            'scope' => $selectedScope !== '' ? $selectedScope : PreviewContextService::DEFAULT_SCOPE,
            'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
            'target_value' => $pageType,
        ], false);
        $context['frontend_theme_id'] = $editingThemeId;
        $context['backend_theme_id'] = $editingThemeId;
        if (!$this->hasExplicitThemeLayoutRuntimeTargetRequest()) {
            $context = $this->clearThemeLayoutRuntimeTarget($context);
        }
        $editorArea = (string)$context['editor_area'];
        $frontendThemeId = $previewContextService->getThemeIdForArea(PreviewContextService::AREA_FRONTEND, $context, false);
        $backendThemeId = $previewContextService->getThemeIdForArea(PreviewContextService::AREA_BACKEND, $context, false);
        $currentThemeId = $previewContextService->getThemeIdForArea($editorArea, $context, false);
        $currentTheme = $editorArea === PreviewContextService::AREA_BACKEND
            ? ($backendTheme ?: $this->loadThemeModel($currentThemeId))
            : ($frontendTheme ?: $this->loadThemeModel($currentThemeId));
        $layoutOptionsByType = $currentTheme?->getId()
            ? $this->getEditorLayoutOptionsByType($currentTheme, $editorArea)
            : [];
        // Backend catalog is dashboard/login/… — drop any remaining frontend page_type.
        if ($editorArea === PreviewContextService::AREA_BACKEND
            && $layoutOptionsByType !== []
            && !isset($layoutOptionsByType[$pageType])
        ) {
            $pageType = isset($layoutOptionsByType[ThemeLayout::PAGE_TYPE_DASHBOARD])
                ? ThemeLayout::PAGE_TYPE_DASHBOARD
                : (string)array_key_first($layoutOptionsByType);
            $context['target_value'] = $pageType;
        }
        $requestedLayoutOption = (string)$this->request->getParam('layout_option', '');
        $layoutOption = $currentTheme?->getId()
            ? $this->resolveSelectedLayoutOption(
                $currentTheme,
                $editorArea,
                $pageType,
                $layoutOptionsByType,
                $requestedLayoutOption,
                (string)($context['scope'] ?? PreviewContextService::DEFAULT_SCOPE)
            )
            : ($requestedLayoutOption !== '' ? $requestedLayoutOption : 'default');
        $pageTypes = $this->mergeLayoutTypesWithEditorOptions(ThemeLayout::getPageTypes(), $layoutOptionsByType, $pageType);
        $layoutEditorLock = $this->buildLayoutEditorLock($currentThemeId, $editorArea, $pageType, $layoutOption, $requestedLayoutOption);
        if (!empty($layoutEditorLock['enabled'])) {
            $lockedLayoutOption = $this->normalizeLayoutOption((string)($layoutEditorLock['layout_option'] ?? ''));
            if ($lockedLayoutOption !== '') {
                $layoutOption = $lockedLayoutOption;
                $hasLockedOption = false;
                foreach (($layoutOptionsByType[$pageType] ?? []) as $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    if ($this->normalizeLayoutOption((string)($option['value'] ?? '')) === $lockedLayoutOption) {
                        $hasLockedOption = true;
                        break;
                    }
                }
                if (!$hasLockedOption) {
                    $layoutOptionsByType[$pageType] ??= [];
                    $layoutOptionsByType[$pageType][] = [
                        'value' => $lockedLayoutOption,
                        'label' => $lockedLayoutOption,
                        'description' => 'Virtual layout locked option',
                        'file' => '',
                    ];
                }
            }
        }

        // Resolve the explicit option before syncing context back into Request:
        // the default context would otherwise replace the incoming option.
        $context['layout_option'] = $layoutOption;
        $context = $previewContextService->persistContext($context);

        $themesCollection = $this->welineTheme->reset()->select()->fetchArray();
        $themesById = [];
        foreach ($themesCollection as $themeItem) {
            $data = is_object($themeItem) ? $themeItem->getData() : (is_array($themeItem) ? $themeItem : []);
            $tid = (int)($data['id'] ?? 0);
            if ($tid && !isset($themesById[$tid])) {
                $themesById[$tid] = $data + [
                    'has_backend_area' => $this->themeRecordHasBackendArea($data),
                ];
            }
        }
        $themes = array_values($themesById);

        $layout = [];
        $hasDraft = false;
        $scopedLayoutState = null;
        $layoutIdentity = $this->resolveVersionLayoutIdentity([
            'layout_option' => $layoutOption,
        ]);
        if (!empty($layoutEditorLock['enabled'])) {
            $layoutIdentity = [
                'layout_option' => (string)($layoutEditorLock['layout_option'] ?? 'default'),
                'scope' => (string)($layoutEditorLock['scope'] ?? PreviewContextService::DEFAULT_SCOPE),
                'locale_code' => (string)($layoutEditorLock['locale_code'] ?? $this->request->getParam('locale', '')),
                'target_type' => (string)($layoutEditorLock['target_type'] ?? ThemeVirtualLayout::TARGET_GLOBAL),
                'target_id' => (int)($layoutEditorLock['target_id'] ?? 0),
            ];
        }
        if ($currentThemeId) {
            if ($scopeContext !== null) {
                try {
                    $typedLayoutContext = new ThemeEditorContext(
                        scope: $scopeContext,
                        area: $editorArea,
                        resourceType: ThemeEditorContext::RESOURCE_LAYOUT,
                        themeId: $currentThemeId,
                        layoutType: $pageType,
                        layoutOption: $layoutOption,
                        locale: (string)($layoutIdentity['locale_code'] ?? '') !== ''
                            ? (string)$layoutIdentity['locale_code']
                            : 'default',
                        targetType: (string)($layoutIdentity['target_type'] ?? ThemeVirtualLayout::TARGET_GLOBAL),
                        targetId: (int)($layoutIdentity['target_id'] ?? 0),
                        application: \Weline\Framework\Runtime\ThemeApplicationContext::current($editorArea, 'asset'),
                    );
                    /** @var ThemeScopedWorkspaceInterface $scopedWorkspace */
                    $scopedWorkspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                    // Draft authority is theme_scope_workspace only (parent release merge on load).
                    $scopedLayoutState = \Weline\Framework\Runtime\TraceGate::measurePhase(
                        'theme.editor.workspace_load', fn() => $scopedWorkspace->load($typedLayoutContext, true),
                    );
                    $layoutIdentity = $this->layoutIdentityFromEditorContext($typedLayoutContext);
                } catch (\Throwable) {
                    // Fall through to scoped getFullDraftLayout.
                }
            }
            if (\is_array($scopedLayoutState)) {
                $hasDraft = (int)($scopedLayoutState['revision'] ?? 0) > 0;
            } else {
                $hasDraft = $this->layoutService->hasDraft($currentThemeId, $pageType, $layoutIdentity);
            }
            $layout = \Weline\Framework\Runtime\TraceGate::measurePhase(
                'theme.editor.draft_layout', fn() => $this->layoutService->getFullDraftLayout($currentThemeId, $pageType, $layoutIdentity),
            );
            // 打开/刷新编辑器不得按 default_injections 自动回填空 slot。
            // 默认部件仅在主题初始化、草稿重置、「应用」tab / 显式 slot 初始化、部件首次入库或 Dashboard view ready 时写入。
        }

        // 部件库改为前端异步加载（页面与主预览就绪后再拉取），首屏不再同步渲染全部部件预览，
        // 避免阻塞编辑器首屏与主预览加载。前端通过 theme-editor/widgets 接口按当前主题获取。
        $availableWidgets = [];
        $structureWidgetsHtml = [
            'header' => '',
            'content' => '',
            'footer' => '',
        ];
        $productLayoutChromeLocked = $this->isProductLayoutEditorMode($pageType);
        foreach (array_keys($structureWidgetsHtml) as $areaCode) {
            // Product layout editor hides chrome editing — avoid SSR of header/footer
            // structure widgets on the shell (placeholders only).
            if ($productLayoutChromeLocked && ($areaCode === 'header' || $areaCode === 'footer')) {
                $structureWidgetsHtml[$areaCode] = $this->editorMarkupRenderer->renderStructurePlaceholder($areaCode);
                continue;
            }
            $areaWidgets = $layout[$areaCode]['widgets'] ?? [];
            if (!is_array($areaWidgets)) {
                $areaWidgets = [];
            }
            foreach ($areaWidgets as $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                $structureWidgetsHtml[$areaCode] .= (string)$this->getTemplate()->fetchTagHtml(
                    'templates',
                    'Weline_Theme::backend/ThemeEditor/widget-item.phtml',
                    ['widget' => $widget]
                );
            }
            if ($structureWidgetsHtml[$areaCode] === '') {
                $structureWidgetsHtml[$areaCode] = $this->editorMarkupRenderer->renderStructurePlaceholder($areaCode);
            }
        }
        $compactLayoutOptions = $this->compactEditorLayoutOptions($layoutOptionsByType);
        $currentLayoutOptions = $compactLayoutOptions[$pageType] ?? [];
        if ($currentLayoutOptions === []) {
            $currentLayoutOptions = [[
                'value' => $layoutOption,
                'label' => $layoutOption === 'default' ? (string)__('Default') : $layoutOption,
                'description' => '',
                'file' => '',
            ]];
        }
        $scopeIdentityForLocales = is_array($scopeCatalog['selected_identity'] ?? null)
            ? (array)$scopeCatalog['selected_identity']
            : null;
        $installedLocales = \Weline\Framework\Runtime\TraceGate::measurePhase(
            'theme.editor.locales', fn() => $this->getInstalledLocalesPayload($scopeIdentityForLocales),
        );
        $websiteDefaultLocale = $this->resolveEditorWebsiteDefaultLocale($scopeIdentityForLocales);
        $themeOptionsHtml = $this->editorMarkupRenderer->renderThemeOptions($themes, $currentThemeId);
        $pageTypeOptionsHtml = $this->editorMarkupRenderer->renderPageTypeOptions($pageTypes, $pageType);
        $layoutOptionsHtml = $this->editorMarkupRenderer->renderLayoutOptions($currentLayoutOptions, $layoutOption);
        $editorAreaOptionsHtml = $this->editorMarkupRenderer->renderEditorAreaOptions(
            $frontendHasBackend,
            $editorArea
        );
        $localeOptionsHtml = $this->editorMarkupRenderer->renderLocaleOptions($installedLocales);
        $widgetLibraryHtml = $this->editorMarkupRenderer->renderWidgetLibrary($availableWidgets, $editorArea);
        $this->assign('theme_id', $currentThemeId);
        $this->assign('theme', $currentTheme);
        $this->assign('current_theme', $currentTheme);
        $this->assign('frontend_theme', $frontendTheme);
        $this->assign('backend_theme', $backendTheme);
        $this->assign('frontend_theme_id', $frontendThemeId);
        $this->assign('backend_theme_id', $backendThemeId);
        $this->assign('themes', $themes);
        $this->assign('page_type', $pageType);
        $this->assign('layout_option', $layoutOption);
        $this->assign('layout_identity', $layoutIdentity);
        $this->assign('layout_options_by_type', $compactLayoutOptions);
        $this->assign('page_types', $pageTypes);
        $this->assign('storefront_paths_by_layout', $this->getThemePageTypeResolver()->getPreviewPathsByLayoutTypes(array_keys($pageTypes), $layoutOptionsByType));
        $this->assign('areas', ThemeLayout::getAreas());
        $this->assign('editor_area', $editorArea);
        $this->assign('theme_has_backend', $frontendHasBackend);
        $this->assign('preview_context', $context);
        $this->assign('layout_editor_lock', $layoutEditorLock);
        $this->assign('layout', $layout);
        $this->assign('structure_widgets_html', $structureWidgetsHtml);
        $this->assign('available_widgets', $availableWidgets);
        $this->assign('installed_locales', $installedLocales);
        $this->assign('website_default_locale', $websiteDefaultLocale);
        $this->assign('editor_user_id', (int)($this->session->getLoginUserID() ?: 0));
        $this->assign('theme_options_html', $themeOptionsHtml);
        $this->assign('scope_identity', $scopeLegacyReadonly ? [] : $scopeCatalog['selected_identity']);
        $this->assign('selected_scope', $selectedScope);
        $this->assign('scope_legacy_readonly', $scopeLegacyReadonly);
        $editorStorefrontScope = $scopeLegacyReadonly ? null : (is_array($scopeCatalog['selected_identity'] ?? null)
            ? (array)$scopeCatalog['selected_identity']
            : null);
        $this->assign(
            'storefront_mount_path',
            $this->resolveStorefrontMountPathForEditorScope($editorStorefrontScope)
        );
        $this->assign(
            'storefront_origin',
            $this->resolveStorefrontOriginForEditorScope($editorStorefrontScope)
        );
        // Backend visual-editor canvas = real admin dashboard (not storefront path).
        $this->assign(
            'backend_dashboard_url',
            (string)$this->_url->getBackendUrl('weline_dashboard/backend/dashboard')
        );
        $this->assign('page_type_options_html', $pageTypeOptionsHtml);
        $this->assign('layout_options_html', $layoutOptionsHtml);
        $this->assign('editor_area_options_html', $editorAreaOptionsHtml);
        $this->assign('locale_options_html', $localeOptionsHtml);
        $this->assign('widget_library_html', $widgetLibraryHtml);
        $this->assign('has_draft', $hasDraft);

        // Editor iframe / #btnPreview use the real storefront path + editor markers
        // (editor_mode / shell / editor_context). Do NOT mint weline_preview_token here —
        // that token is reserved for #btnFrontendPreview / postStartPreview (live
        // storefront preview with Cookie + exit float). Never open theme-preview/content
        // as a fake canvas shell.
        $this->assign('initial_preview_token', '');

        // 画布/预览 URL 必须携带安装级 FPC 穿章：editor_mode 等画布 query 的 FPC
        // bypass 规则要求 pierce stamp（ThemeEditorFpcBypassProvider），缺章时画布
        // iframe 会被全页缓存命中，编辑草稿看不到效果。
        $this->assign('fpc_pierce_query_suffix', $this->fpcPierceQuerySuffixForEditor());

        return \Weline\Framework\Runtime\TraceGate::measurePhase(
            'theme.editor.shell_template', fn() => $this->fetch('Weline_Theme::templates/backend/ThemeEditor/index.phtml'),
        );
    }

    /**
     * 安装级 FPC 穿章 query（w_fpc_pierce=<secret>）；章不可读时返回空串，
     * 画布退回无穿章行为（与现状一致），不阻塞编辑器。
     */
    private function fpcPierceQuerySuffixForEditor(): string
    {
        try {
            return \Weline\Framework\Http\Fpc\FpcPierceStamp::buildQuerySuffix();
        } catch (\Throwable) {
            return '';
        }
    }

    /** Load the canonical draft/effective state for one typed Theme resource. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_read',
        '查看主题 Scope 工作区',
        'eye',
        '读取主题 Scope 草稿、继承来源与冲突',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_READ,
    )]
    public function getScopedWorkspace()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('load'));
    }

    /** Apply incremental per-path changes; legacy scope strings are never accepted here. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_edit',
        '编辑主题 Scope 草稿',
        'edit',
        '写入主题 Scope 逐路径覆盖或恢复继承',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postScopedWorkspace()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('apply'));
    }

    /** Publish one scoped resource and rebase existing descendant workspaces. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_publish',
        '发布主题 Scope',
        'upload',
        '发布主题 Scope 并重算后代有效版本',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postPublishScopedWorkspace()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('publish'));
    }

    /** Publish the complete five-resource scoped Theme snapshot atomically. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_publish',
        '批量发布主题 Scope',
        'upload-cloud',
        '以一个事务发布主题 Scope 的完整资源快照',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postPublishScopedReleaseBatch()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('publish_batch'));
    }

    /** Read back one immutable scoped release-batch receipt. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_read',
        '读取主题发布批次',
        'receipt',
        '读取当前 Scope 的主题发布批次回执',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_READ,
    )]
    public function getScopedReleaseBatch()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('read_batch'));
    }

    /** Retry only post-commit cache invalidation for a committed batch. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_publish',
        '重试主题发布缓存',
        'refresh-cw',
        '重试已提交主题批次的缓存刷新，不重复发布资源',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postRetryScopedReleaseBatchCache()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('retry_batch_cache'));
    }

    /** Atomically restore all five resources from one historical batch. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_publish',
        '回滚主题发布批次',
        'history',
        '以新批次原子恢复历史主题资源全集',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postRollbackScopedReleaseBatch()
    {
        return $this->fetchJson($this->scopedWorkspacePayload('rollback_batch'));
    }

    /** Load Website/Store/Channel identity fields for「基础信息」slot. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_read',
        '读取主题基础信息身份',
        'eye',
        '读取当前 Scope 的网站/店铺/渠道真实身份字段',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_READ,
    )]
    public function getBrandBasicsIdentity()
    {
        return $this->fetchJson($this->brandBasicsIdentityPayload('load'));
    }

    /** Persist Website/Store/Channel identity fields from「基础信息」slot. */
    #[Acl(
        'Weline_Theme::theme_visual_editor_scope_edit',
        '保存主题基础信息身份',
        'edit',
        '写回当前 Scope 的网站/店铺/渠道真实身份字段',
        'Weline_Theme::theme_visual_editor',
        accessMode: Acl::ACCESS_MODE_EDIT,
    )]
    public function postBrandBasicsIdentity()
    {
        return $this->fetchJson($this->brandBasicsIdentityPayload('save'));
    }

    /** @return array<string,mixed> */
    private function brandBasicsIdentityPayload(string $operation): array
    {
        try {
            $input = $this->getEditorJsonPayload();
            /** @var \Weline\Theme\Service\BrandBasicsIdentityService $service */
            $service = ObjectManager::getInstance(\Weline\Theme\Service\BrandBasicsIdentityService::class);
            $data = match ($operation) {
                'load' => $service->loadFromInput($input),
                'save' => $service->saveFromInput($input),
                default => throw new \InvalidArgumentException('theme_brand_basics_identity_operation_invalid'),
            };

            return ['success' => true, 'data' => $data];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null];
        }
    }

    /** @return array<string,mixed> */
    private function scopedWorkspacePayload(string $operation): array
    {
        try {
            $input = $this->getEditorJsonPayload();
            if (\in_array($operation, ['publish', 'publish_batch'], true)) {
                /** @var ThemeEditorContextFactory $factory */
                $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
                $gateContext = $this->editorContextFromInput($input, ThemeEditorContext::RESOURCE_LAYOUT);
                if ($this->hasPendingScopedChanges($gateContext)) {
                    return [
                        'success' => false,
                        'code' => 'theme_publish_requires_new_version',
                        'message' => (string)__('有未发布改动，请新建版本后发布'),
                        'data' => $this->nextLayoutVersionSuggestion($gateContext),
                    ];
                }
            }
            /** @var ThemeScopedWorkspaceRequestService $service */
            $service = ObjectManager::getInstance(ThemeScopedWorkspaceRequestService::class);
            $data = match ($operation) {
                'load' => $service->load($input),
                'apply' => $service->apply(
                    $input,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                ),
                'publish' => $service->publish(
                    $input,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                ),
                'publish_batch' => $service->publishBatch(
                    $input,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                ),
                'read_batch' => $service->readBatch($input),
                'retry_batch_cache' => $service->retryBatchCache($input),
                'rollback_batch' => $service->rollbackBatch(
                    $input,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                ),
                default => throw new \InvalidArgumentException('theme_scope_operation_invalid'),
            };

            if ($operation === 'publish' && !empty($data['blocked'])) {
                return [
                    'success' => false,
                    'message' => 'theme_scope_structural_conflict',
                    'data' => $data,
                ];
            }

            return ['success' => true, 'data' => $data];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null];
        }
    }

    /**
     * Publish every dirty resource represented by the current typed preview context.
     *
     * @return array<string,mixed>
     */
    private function publishPendingScopedResources(ThemeEditorContext $baseContext, string $reason): array
    {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        /** @var ThemeScopedWorkspaceRequestService $requests */
        $requests = ObjectManager::getInstance(ThemeScopedWorkspaceRequestService::class);
        $resources = [];
        $hasPendingChanges = false;
        foreach (ThemeEditorContext::RESOURCES as $resourceType) {
            $context = $baseContext->withResource($resourceType);
            $state = $workspace->load($context, true);
            $draftRevisionId = (int)($state['draft_revision_id'] ?? 0);
            $publishedRevisionId = (int)($state['published_revision_id'] ?? 0);
            $resources[$resourceType] = [
                'expected_revision' => (int)$state['revision'],
                'expected_parent_release_id' => $state['expected_parent_release_id'] ?? null,
            ];
            if ((int)($state['revision'] ?? 0) > 0
                && $draftRevisionId > 0
                && $draftRevisionId !== $publishedRevisionId
            ) {
                $hasPendingChanges = true;
            }
        }
        if (!$hasPendingChanges) {
            return [];
        }

        return $requests->publishBatch([
            'editor_context' => $baseContext
                ->withResource(ThemeEditorContext::RESOURCE_LAYOUT)
                ->toArray(),
            'resources' => $resources,
            'reason' => $reason,
        ], 'backend-user:' . (string)($this->session->getUserId() ?? 0), (string)($this->session->getUsername() ?? ''));
    }

    /**
     * Whether any scoped resource has an unpublished draft revision.
     */
    private function hasPendingScopedChanges(ThemeEditorContext $baseContext): bool
    {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        foreach (ThemeEditorContext::RESOURCES as $resourceType) {
            $state = $workspace->load($baseContext->withResource($resourceType), true);
            $draftRevisionId = (int)($state['draft_revision_id'] ?? 0);
            $publishedRevisionId = (int)($state['published_revision_id'] ?? 0);
            if ((int)($state['revision'] ?? 0) > 0
                && $draftRevisionId > 0
                && $draftRevisionId !== $publishedRevisionId
            ) {
                return true;
            }
        }

        return false;
    }

    private function peekNextLayoutVersionNumber(ThemeEditorContext $context): int
    {
        return $this->versionService->peekNextVersionNumber(
            $context->themeId,
            $context->layoutType,
            $this->layoutIdentityFromEditorContext($context),
        );
    }

    /**
     * Backend-owned next version label for save/publish dialogs.
     *
     * 必须与 {@see allocateScopeVersionDraftRow()} 同源（scope 版本号 = max+1），
     * 否则对话框预填 v356 而实际分配 v355（实测 2026-11-02）。
     *
     * @return array{next_version_number:int,suggested_version_name:string}
     */
    private function nextLayoutVersionSuggestion(ThemeEditorContext $context): array
    {
        $next = $this->peekNextScopeVersionNumber($context);

        return [
            'next_version_number' => $next,
            'suggested_version_name' => 'v' . $next . '-new',
        ];
    }

    /** 该范围下一个可用版本号（与 allocateScopeVersionDraftRow 的分配口径一致）。 */
    private function peekNextScopeVersionNumber(ThemeEditorContext $context): int
    {
        try {
            $row = ObjectManager::getInstance(ThemeScopeVersion::class)
                ->reset()->clearData()->clearQuery()
                ->where(ThemeScopeVersion::schema_fields_THEME_ID, $context->themeId)
                ->where(ThemeScopeVersion::schema_fields_SCOPE, $context->scope->storageScope)
                ->where(ThemeScopeVersion::schema_fields_STORE_MODE, $context->scope->storeMode)
                ->where(ThemeScopeVersion::schema_fields_AREA, $context->area)
                ->order(ThemeScopeVersion::schema_fields_VERSION_NUMBER, 'DESC')
                ->limit(1)
                ->select()->fetchArray();
            $row = \is_array($row) && $row !== [] ? (\array_is_list($row) ? ($row[0] ?? []) : $row) : [];

            return \max(1, (int)($row[ThemeScopeVersion::schema_fields_VERSION_NUMBER] ?? 0) + 1);
        } catch (\Throwable) {
            return 1;
        }
    }

    private function isTruthyPublishFlag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * Standard layout publish: dirty drafts require create_version in the same request.
     *
     * @param array<string,mixed> $opts create_version, version_name, version_id, reason, on_progress
     * @return array{success:bool,code?:string,message:string,data?:array<string,mixed>}
     */
    private function runStandardLayoutPublish(ThemeEditorContext $context, array $opts = []): array
    {
        $createVersion = $this->isTruthyPublishFlag($opts['create_version'] ?? false);
        $versionName = \trim((string)($opts['version_name'] ?? ''));
        $versionId = isset($opts['version_id']) ? (int)$opts['version_id'] : 0;
        $reason = (string)($opts['reason'] ?? 'theme_standard_publish');
        $onProgress = isset($opts['on_progress']) && \is_callable($opts['on_progress'])
            ? $opts['on_progress']
            : null;
        $emit = static function (string $step, string $message, int $percent) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($step, $message, $percent);
            }
        };
        $identity = $this->layoutIdentityFromEditorContext($context);
        $pending = $this->hasPendingScopedChanges($context);

        $emit('gate', (string)__('检查发布条件'), 5);

        if ($pending && !$createVersion) {
            return [
                'success' => false,
                'code' => 'theme_publish_requires_new_version',
                'message' => (string)__('有未发布改动，请新建版本后发布'),
                'data' => $this->nextLayoutVersionSuggestion($context),
            ];
        }

        try {
            $publishedVersionId = 0;

            if ($pending && $createVersion) {
                $emit('create_version', (string)__('创建发布版本'), 15);
                $version = $this->saveScopedLayoutVersion(
                    $context,
                    $versionName !== '' ? $versionName : null,
                    (string)__('发布时自动创建'),
                    ThemeLayoutVersion::TYPE_PUBLISH,
                );
                $publishedVersionId = (int)$version->getVersionId();
                $emit('scoped_publish', (string)__('发布 Scoped 草稿'), 35);
                $this->publishPendingScopedResources($context, $reason);
                $this->assertCurrentScopedLayoutPublished($context);
                $emit('mark_version', (string)__('标记版本已发布'), 50);
                if (!$this->versionService->markVersionPublished(
                    $context->themeId,
                    $context->layoutType,
                    $publishedVersionId,
                    $identity,
                )) {
                    return [
                        'success' => false,
                        'code' => 'theme_publish_version_mark_failed',
                        'message' => (string)__('布局已发布但版本标记失败，请再试一次发布'),
                        'data' => ['version_id' => $publishedVersionId],
                    ];
                }
            } elseif (!$pending && $versionId > 0) {
                $emit('restore_version', (string)__('恢复历史版本'), 15);
                $target = $this->versionService->getVersion(
                    $context->themeId,
                    $context->layoutType,
                    $versionId,
                    $identity,
                );
                if (!$target instanceof ThemeLayoutVersion || $target->getVersionId() <= 0) {
                    return [
                        'success' => false,
                        'code' => 'theme_layout_version_not_found',
                        'message' => (string)__('Version not found'),
                    ];
                }
                $snapshot = $this->normalizeLegacyLayoutSnapshot($context, $target->getSnapshotData());
                $this->replaceScopedLayoutDraftFromSnapshot(
                    $context,
                    $snapshot,
                    'theme_publish_restore_version',
                );
                $emit('scoped_publish', (string)__('发布 Scoped 草稿'), 35);
                $this->publishPendingScopedResources($context, $reason);
                $this->assertCurrentScopedLayoutPublished($context);
                $publishedVersionId = $versionId;
                $emit('mark_version', (string)__('标记版本已发布'), 50);
                if (!$this->versionService->markVersionPublished(
                    $context->themeId,
                    $context->layoutType,
                    $publishedVersionId,
                    $identity,
                )) {
                    return [
                        'success' => false,
                        'code' => 'theme_publish_version_mark_failed',
                        'message' => (string)__('布局已发布但版本标记失败，请再试一次发布'),
                        'data' => ['version_id' => $publishedVersionId],
                    ];
                }
            } else {
                // Clean workspace: ignore create_version; mark current (or bootstrap once).
                $emit('scoped_publish', (string)__('确认当前已发布布局'), 35);
                $this->publishPendingScopedResources($context, $reason);
                $this->assertCurrentScopedLayoutPublished($context);
                $current = $this->versionService->getCurrentVersion(
                    $context->themeId,
                    $context->layoutType,
                    $identity,
                );
                if (!$current instanceof ThemeLayoutVersion || $current->getVersionId() <= 0) {
                    $emit('create_version', (string)__('创建发布版本'), 45);
                    $version = $this->saveScopedLayoutVersion(
                        $context,
                        null,
                        (string)__('发布时自动创建'),
                        ThemeLayoutVersion::TYPE_PUBLISH,
                    );
                    $publishedVersionId = (int)$version->getVersionId();
                } else {
                    $publishedVersionId = (int)$current->getVersionId();
                }
                $emit('mark_version', (string)__('标记版本已发布'), 50);
                if (!$this->versionService->markVersionPublished(
                    $context->themeId,
                    $context->layoutType,
                    $publishedVersionId,
                    $identity,
                )) {
                    return [
                        'success' => false,
                        'code' => 'theme_publish_version_mark_failed',
                        'message' => (string)__('布局已发布但版本标记失败，请再试一次发布'),
                        'data' => ['version_id' => $publishedVersionId],
                    ];
                }
            }

            return [
                'success' => true,
                'message' => (string)__('Version published'),
                'data' => [
                    'version_id' => $publishedVersionId,
                ],
            ];
        } catch (\Throwable $e) {
            $code = \trim($e->getMessage());

            return [
                'success' => false,
                'code' => $code !== '' ? $code : 'theme_standard_publish_failed',
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('Publish failed'),
            ];
        }
    }

    /**
     * Finish bake + cache + preview-scope side effects after a successful standard publish.
     *
     * @param array<string,mixed>|null $previewContext
     * @param callable(string,string,int):void|null $onProgress step, message, percent
     * @return array<string,mixed>
     */
    private function finalizeStandardLayoutPublish(
        ThemeEditorContext $context,
        ?array $previewContext = null,
        ?callable $onProgress = null,
    ): array {
        $emit = static function (string $step, string $message, int $percent) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($step, $message, $percent);
            }
        };

        $themeId = $context->themeId;
        $identity = $this->layoutIdentityFromEditorContext($context);
        $emit('preview_scope', (string)__('同步预览 Scope'), 55);
        $this->publishEditorPreviewScope(
            $themeId,
            (string)($identity['scope'] ?? PreviewContextService::DEFAULT_SCOPE),
            \is_array($previewContext) ? $previewContext : [],
        );

        $emit('bake', (string)__('布局实体化'), 65);
        $this->ensureCurrentPublishedLayoutBaked($context);

        $emit('static_version', (string)__('更新静态资源版本'), 75);
        $app = $context->application;
        $ownerScope = trim((string)($app?->versionOwnerScope ?? ''));
        if ($ownerScope === '') {
            $ownerScope = trim((string)$context->scope->storageScope);
        }
        $this->versionService->bumpStaticVersion(
            $themeId,
            $ownerScope,
            max(0, (int)($app?->themeVersionId ?? 0)),
        );

        $emit('generate_cache', (string)__('重建主题生成缓存'), 85);
        $this->cacheGenerator->clearCache($themeId);
        $generated = $this->cacheGenerator->generate($themeId);

        $emit('clear_cache', (string)__('清理运行时与 FPC 缓存'), 95);
        $this->flushFullPageCache($context, $themeId);
        try {
            ObjectManager::getInstance(\Weline\Theme\Service\SlotRendererService::class)->clearCache();
            \Weline\Theme\Helper\ThemeData::clearCache();
        } catch (\Throwable) {
            // best-effort
        }

        // Keep UI moving past cache clear: buildDonePayload (token/cookie/redirect) can take
        // noticeable time after the old "done@100%" progress, which looked like a hang.
        $emit('finalize_ok', (string)__('发布收尾完成'), 98);
        $emit('exit_preview', (string)__('正在清理预览会话并准备跳转'), 100);

        return [
            'generated' => (bool)$generated,
            'theme_id' => $themeId,
        ];
    }

    /**
     * Regenerate the published PHTML using the published layout payload.
     */
    private function ensureCurrentPublishedLayoutBaked(ThemeEditorContext $context): void
    {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $state = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);
        $releaseId = (int)($state['published_release_id'] ?? 0);
        if ($releaseId <= 0) {
            return;
        }
        $payload = \is_array($state['published_payload'] ?? null)
            ? $state['published_payload']
            : null;
        if (!\is_array($payload)) {
            return;
        }
        $nodes = \is_array($payload['nodes'] ?? null) ? $payload['nodes'] : $payload;
        /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator $coordinator */
        $coordinator = ObjectManager::getInstance(
            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class,
        );
        $coordinator->afterLayoutWrite(
            $context->themeId,
            (string)$context->scope->storageScope,
            $context->layoutType,
            $context->identityHash(),
            $nodes,
            [],
            true,
            $releaseId,
            (int)($state['published_revision_id'] ?? 0),
            layoutOption: $context->layoutOption,
            area: $context->area,
            targetType: $context->targetType,
            targetId: $context->targetId,
            storeMode: $context->scope->storeMode,
        );
    }

    /**
     * Whether the client asked for SSE publish progress (Accept or stream=1).
     *
     * @param array<string,mixed>|null $data
     */
    private function wantsStandardPublishStream(?array $data = null): bool
    {
        $accept = \strtolower(\trim((string)($this->request->getHeader('Accept') ?? '')));
        if ($accept !== '' && (\str_starts_with($accept, 'text/event-stream') || \str_contains($accept, 'text/event-stream'))) {
            return true;
        }

        $streamFlag = \is_array($data) ? ($data['stream'] ?? null) : null;
        if ($streamFlag === null) {
            $streamFlag = $this->request->getParam('stream', null);
        }
        if (\is_bool($streamFlag)) {
            return $streamFlag;
        }
        if (\is_int($streamFlag) || \is_float($streamFlag)) {
            return ((int)$streamFlag) === 1;
        }

        $normalized = \strtolower(\trim((string)$streamFlag));

        return \in_array($normalized, ['1', 'true', 'yes', 'on', 'stream'], true);
    }

    /**
     * Resolve storefront/preview language for publish progress copy.
     * Prefer explicit request locale, then preview context, then typed editor locale.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $previewContext
     */
    private function resolvePublishProgressLocale(
        array $data,
        array $previewContext,
        ThemeEditorContext $context,
    ): string {
        $candidates = [
            (string)($data['locale'] ?? ''),
            (string)($data['lang'] ?? ''),
            (string)$this->request->getParam('locale', ''),
            (string)($previewContext['locale'] ?? ''),
            (string)($previewContext['locale_code'] ?? ''),
            (string)($context->locale ?? ''),
        ];
        foreach ($candidates as $candidate) {
            $locale = \trim($candidate);
            if ($locale === '' || \strcasecmp($locale, 'default') === 0) {
                continue;
            }
            if (\preg_match('/^[a-z]{2,3}_[A-Za-z0-9]+(?:_[A-Za-z0-9]+)?$/', $locale) === 1) {
                return $locale;
            }
        }

        return '';
    }

    /**
     * Force Phrase/__() progress messages onto the preview storefront language.
     * Backend admin locale must not leak Chinese into an English (etc.) preview publish lock.
     */
    private function applyPublishProgressLocale(string $locale): void
    {
        $locale = \trim($locale);
        if ($locale === '' || \strcasecmp($locale, 'default') === 0) {
            return;
        }
        if (\preg_match('/^[a-z]{2,3}_[A-Za-z0-9]+(?:_[A-Za-z0-9]+)?$/', $locale) !== 1) {
            return;
        }
        State::setRequestLanguageOverride($locale);
        State::resetRequestPathLocalizationCache();
        State::resetLangLocalCache();
        try {
            RequestContext::locale($locale);
        } catch (\Throwable) {
            // RequestContext may be unavailable in some CLI/test paths.
        }
    }

    private function clearPublishProgressLocale(): void
    {
        State::setRequestLanguageOverride('');
        State::resetRequestPathLocalizationCache();
        State::resetLangLocalCache();
    }

    /**
     * Run standard publish + finalize while streaming progress over SSE.
     *
     * @param array<string,mixed> $opts
     * @param array<string,mixed>|null $previewContext
     * @param callable(array,array):array $buildDonePayload ($publishResult, $finalizeMeta) => done event data
     */
    private function streamStandardLayoutPublish(
        ThemeEditorContext $context,
        array $opts,
        ?array $previewContext,
        callable $buildDonePayload,
    ): void {
        @\set_time_limit(0);
        @\ignore_user_abort(true);

        $sse = new SseWriter();
        $sse->setHeartbeatInterval(15)->start();

        try {
            $sse->sendEvent('start', [
                'message' => (string)__('开始发布主题'),
                'progress' => 0,
                'theme_id' => $context->themeId,
            ]);

            $onProgress = static function (string $step, string $message, int $percent) use ($sse): void {
                if (!$sse->isAlive()) {
                    return;
                }
                $sse->sendEvent('progress', [
                    'step' => $step,
                    'message' => $message,
                    'progress' => \max(0, \min(100, $percent)),
                ]);
            };

            $opts['on_progress'] = $onProgress;
            $result = $this->runStandardLayoutPublish($context, $opts);
            if (empty($result['success'])) {
                $sse->sendEvent('error', [
                    'success' => false,
                    'code' => (string)($result['code'] ?? 'theme_standard_publish_failed'),
                    'message' => (string)($result['message'] ?? __('Publish failed')),
                    'data' => $result['data'] ?? null,
                ]);
                $sse->close();

                return;
            }

            $finalizeMeta = $this->finalizeStandardLayoutPublish(
                $context,
                $previewContext,
                $onProgress,
            );
            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'compose_redirect',
                    'message' => (string)__('正在生成跳转地址'),
                    'progress' => 100,
                ]);
            }
            $done = $buildDonePayload($result, $finalizeMeta);
            if (!\is_array($done)) {
                $done = [];
            }
            $done['success'] = true;
            $done['progress'] = 100;
            if (!isset($done['message'])) {
                $done['message'] = (string)($result['message'] ?? __('Version published'));
            }
            if (!isset($done['data']) && isset($result['data'])) {
                $done['data'] = $result['data'];
            }
            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'redirect',
                    'message' => (string)__('发布成功，正在打开已发布页面'),
                    'progress' => 100,
                ]);
            }
            $sse->sendEvent('done', $done);
            $sse->close();
        } catch (\Throwable $e) {
            if ($sse->isAlive()) {
                $sse->sendError(
                    $e->getMessage() !== '' ? $e->getMessage() : (string)__('Publish failed'),
                    500,
                );
                $sse->close();
            }
        }
    }

    /** @return array<string,mixed> */
    private function replaceScopedLayoutDraftFromSnapshot(
        ThemeEditorContext $context,
        array $snapshot,
        string $summary,
    ): array {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        /** @var ThemeLayoutSnapshotNormalizer $normalizer */
        $normalizer = ObjectManager::getInstance(ThemeLayoutSnapshotNormalizer::class);
        $scopedContext = $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
        $state = $workspace->load($scopedContext, true);

        return $workspace->replaceEffectivePayload(
            context: $scopedContext,
            expectedRevision: (int)($state['revision'] ?? 0),
            expectedParentReleaseId: isset($state['expected_parent_release_id'])
                ? (int)$state['expected_parent_release_id']
                : null,
            effectivePayload: $normalizer->normalize($context, $snapshot),
            actorId: 'backend-user:' . (string)($this->session->getUserId() ?? 0),
            actorName: (string)($this->session->getUsername() ?? ''),
            summary: $summary,
        );
    }

    private function saveScopedLayoutVersion(
        ThemeEditorContext $context,
        ?string $name,
        ?string $description,
        string $type = ThemeLayoutVersion::TYPE_MANUAL,
    ): ThemeLayoutVersion {
        $snapshot = $this->scopedLayoutSnapshot($context);

        return $this->versionService->saveSnapshotVersion(
            themeId: $context->themeId,
            pageType: $context->layoutType,
            snapshotData: $snapshot,
            name: $name,
            description: $description,
            userId: (int)($this->session->getUserId() ?? 0) ?: null,
            identity: $this->layoutIdentityFromEditorContext($context),
            type: $type,
        );
    }

    /** @return array<string,mixed> */
    private function scopedLayoutSnapshot(ThemeEditorContext $context): array
    {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        /** @var ThemeLayoutSnapshotNormalizer $normalizer */
        $normalizer = ObjectManager::getInstance(ThemeLayoutSnapshotNormalizer::class);
        $state = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);
        $payload = is_array($state['draft_payload'] ?? null) ? $state['draft_payload'] : [];
        $hasLocalWorkspace = (int)($state['draft_revision_id'] ?? 0) > 0
            || (int)($state['published_release_id'] ?? 0) > 0;
        // Child scopes may inherit an effective parent Release without a local
        // draft/publish revision. Saving a version still needs that payload.
        $hasInheritedEffective = (int)($state['effective_release_id'] ?? 0) > 0
            || $payload !== [];
        if (!$hasLocalWorkspace && !$hasInheritedEffective) {
            throw new \RuntimeException('theme_scoped_layout_workspace_missing');
        }

        return $normalizer->denormalize($context, $payload);
    }

    /** @return array<string,mixed> */
    private function normalizeLegacyLayoutSnapshot(ThemeEditorContext $context, array $snapshot): array
    {
        /** @var ThemeLayoutSnapshotNormalizer $normalizer */
        $normalizer = ObjectManager::getInstance(ThemeLayoutSnapshotNormalizer::class);

        return $normalizer->denormalize($context, $normalizer->normalize($context, $snapshot));
    }

    /** @return array<string,mixed> */
    private function themeScopeClaimsFromRequest(): array
    {
        $scopeKind = \trim((string)$this->request->getParam('scope_kind', ''));
        $websiteId = $this->nullableRequestInt('website_id');
        $websiteCode = $this->nullableRequestString('website_code');
        $storeCode = $this->nullableRequestString('store_code');
        $channelCode = $this->nullableRequestString('channel_code');
        $storeMode = $this->nullableRequestString('store_mode');
        // Theme list「编辑」只带 website_id/code，不带 scope_kind；仍须建成 website claims，
        // 否则 Scope 回落 default，画布/预览会打在默认站 Host（汉服）上。
        // CMS / 博客正文编辑器同时带 store_code。店铺主键可以是 0（默认站默认店），
        // 不能因为 website_id 存在就把带店铺的请求收成 Website Scope。
        if ($scopeKind === '') {
            if ($channelCode !== null) {
                $scopeKind = ScopeIdentity::KIND_CHANNEL;
            } elseif ($storeCode !== null) {
                $scopeKind = ScopeIdentity::KIND_STORE;
            } elseif ($websiteId === null && ($websiteCode === null || $websiteCode === '')) {
                return [];
            } else {
                $scopeKind = ScopeIdentity::KIND_WEBSITE;
            }
        }
        if ($scopeKind === ScopeIdentity::KIND_WEBSITE || $scopeKind === 'website') {
            $storeCode = null;
            $channelCode = null;
            $storeMode = null;
        }

        return [
            'scope_kind' => $scopeKind,
            'website_id' => $websiteId,
            'website_code' => $websiteCode,
            'store_code' => $storeCode,
            'channel_code' => $channelCode,
            'store_mode' => $storeMode,
            'context_version' => (string)$this->request->getParam('context_version', 'v1'),
        ];
    }

    /**
     * Editor shell claims: URL-explicit website_* first; when the request only
     * carries theme_id (sticky preview bags often inject website_id=0), fall back
     * to websites_theme_application so storefront_origin / SSR iframe bind the
     * theme's website Host instead of the default-site admin Host.
     *
     * @return array<string,mixed>
     */
    private function themeScopeClaimsForEditorShell(int $editingThemeId): array
    {
        $claims = $this->themeScopeClaimsFromRequest();
        if ($claims !== [] && $this->requestQueryExplicitlyAssertsWebsiteScope()) {
            return $claims;
        }
        if ($editingThemeId <= 0) {
            return $claims;
        }

        try {
            /** @var ThemeApplicationUsageService $usage */
            $usage = ObjectManager::getInstance(ThemeApplicationUsageService::class);
            $edit = $usage->resolveEditWebsiteForTheme($editingThemeId);
        } catch (\Throwable) {
            return $claims;
        }

        $websiteId = (int)($edit['website_id'] ?? -1);
        $websiteCode = \strtolower(\trim((string)($edit['website_code'] ?? '')));
        if ($websiteId < 0 || $websiteCode === '') {
            return $claims;
        }
        // Default site stays Host-bound on the admin project Host — no cross-Host origin.
        if ($websiteId === 0 && $websiteCode === 'default') {
            return $claims;
        }

        // URL named a different non-default website via scope= — keep that choice.
        $queryScope = $this->requestQueryScopeWebsiteCode();
        if ($queryScope !== ''
            && $queryScope !== 'default'
            && $queryScope !== $websiteCode
        ) {
            return $claims;
        }

        return [
            'scope_kind' => ScopeIdentity::KIND_WEBSITE,
            'website_id' => $websiteId,
            'website_code' => $websiteCode,
            'store_code' => null,
            'channel_code' => null,
            'store_mode' => null,
            'context_version' => 'v1',
        ];
    }

    /** True when this HTTP query/body explicitly asserts website / scope_kind. */
    private function requestQueryExplicitlyAssertsWebsiteScope(): bool
    {
        $query = $this->currentEditorRequestQueryParams();
        if (\array_key_exists('website_id', $query)
            || \array_key_exists('website_code', $query)
            || \array_key_exists('scope_kind', $query)
        ) {
            return true;
        }

        return $this->requestQueryScopeWebsiteCode() !== '';
    }

    private function requestQueryScopeWebsiteCode(): string
    {
        $query = $this->currentEditorRequestQueryParams();
        $scope = \strtolower(\trim((string)($query['scope'] ?? '')));
        if ($scope === '') {
            return '';
        }

        return \strtolower(\trim((string)(\explode('.', $scope, 2)[0] ?? '')));
    }

    /** @return array<string,mixed> */
    private function currentEditorRequestQueryParams(): array
    {
        $queryString = '';
        try {
            $uri = (string)($this->request->getServer('REQUEST_URI') ?? '');
            $queryString = (string)(\parse_url($uri, PHP_URL_QUERY) ?? '');
        } catch (\Throwable) {
            $queryString = '';
        }
        if ($queryString === '') {
            return [];
        }
        $parsed = [];
        \parse_str($queryString, $parsed);

        return \is_array($parsed) ? $parsed : [];
    }

    private function nullableRequestInt(string $key): ?int
    {
        $value = $this->request->getParam($key, null);

        return $value === null || $value === '' ? null : (int)$value;
    }

    private function nullableRequestString(string $key): ?string
    {
        $value = trim((string)$this->request->getParam($key, ''));

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string,mixed>
     */
    private function buildLayoutEditorLock(
        int $themeId,
        string $area,
        string $pageType,
        string $layoutOption,
        string $requestedLayoutOption = ''
    ): array
    {
        $enabled = $this->isTruthyParam('lock_layout')
            || $this->isTruthyParam('layout_locked')
            || $this->isTruthyParam('lock_layout_context');
        if (!$enabled) {
            return ['enabled' => false];
        }

        $lockLayoutOption = $this->normalizeLayoutOption($requestedLayoutOption);
        if ($lockLayoutOption === '') {
            $lockLayoutOption = $this->normalizeLayoutOption($layoutOption);
        }
        $lockTargetType = (string)$this->request->getParam(
            'virtual_target_type',
            (string)$this->request->getParam(
                'layout_lock_target_type',
                (string)$this->request->getParam(
                    'theme_layout_target_type',
                    (string)$this->request->getParam('theme_layout_source_target_type', ThemeVirtualLayout::TARGET_GLOBAL)
                )
            )
        );
        $lockTargetId = (int)$this->request->getParam(
            'virtual_target_id',
            (int)$this->request->getParam(
                'layout_lock_target_id',
                (int)$this->request->getParam(
                    'theme_layout_target_id',
                    (int)$this->request->getParam(
                        'theme_layout_source_target_id',
                        (int)$this->request->getParam('target_id', 0)
                    )
                )
            )
        );

        return [
            'enabled' => true,
            'theme_id' => $themeId,
            'area' => $area === PreviewContextService::AREA_BACKEND ? PreviewContextService::AREA_BACKEND : PreviewContextService::AREA_FRONTEND,
            'page_type' => $pageType,
            'layout_type' => $pageType,
            'layout_option' => $lockLayoutOption !== '' ? $lockLayoutOption : 'default',
            'scope' => (string)$this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE),
            'locale_code' => (string)$this->request->getParam('locale_code', $this->request->getParam('locale', '')),
            'store_mode' => (string)$this->request->getParam('store_mode', \Weline\Framework\Runtime\ScopeIdentity::MODE_NORMAL),
            'website_id' => max(0, (int)$this->request->getParam('website_id', 0)),
            'website_code' => (string)$this->request->getParam('website_code', ''),
            'store_id' => max(0, (int)$this->request->getParam('store_id', 0)),
            'store_code' => (string)$this->request->getParam('store_code', ''),
            'target_type' => $this->normalizeVirtualLayoutTargetType($lockTargetType),
            'target_id' => max(0, $lockTargetId),
            'source' => (string)$this->request->getParam('lock_source', 'external'),
            'lock_source' => (string)$this->request->getParam('lock_source', 'external'),
            'product_layout_mode' => $this->isProductLayoutEditorMode($pageType),
            'hide_chrome_editing' => $this->isProductLayoutEditorMode($pageType),
        ];
    }

    private function isProductLayoutEditorMode(string $pageType = ''): bool
    {
        if ($this->isTruthyParam('product_layout_mode') || $this->isTruthyParam('hide_chrome_editing')) {
            return true;
        }
        $lockSource = strtolower(trim((string)$this->request->getParam('lock_source', '')));
        $pageType = strtolower(trim($pageType !== '' ? $pageType : (string)$this->request->getParam('page_type', '')));

        return $pageType === 'product' && ($lockSource === 'product' || $this->isTruthyParam('lock_layout'));
    }

    private function isTruthyParam(string $key): bool
    {
        $value = $this->request->getParam($key, '');
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function normalizeVirtualLayoutTargetType(string $targetType): string
    {
        $targetType = strtolower(trim($targetType));
        if ($targetType === '') {
            return ThemeVirtualLayout::TARGET_GLOBAL;
        }

        /** @var ThemeTargetTypeRegistry $targetTypeRegistry */
        $targetTypeRegistry = ObjectManager::getInstance(ThemeTargetTypeRegistry::class);
        if (!$targetTypeRegistry->has($targetType)) {
            throw new \InvalidArgumentException((string)__('未注册的主题目标类型：%{1}', [$targetType]));
        }

        return $targetType;
    }

    /**
     * Theme layout runtime targets are more specific than preview context target_type.
     * A plain layout editor URL must not inherit an older cms_page/product/category target.
     */
    private function hasExplicitThemeLayoutRuntimeTargetRequest(): bool
    {
        foreach ([
            'theme_layout_target_type',
            'theme_layout_target_id',
            'theme_layout_source_target_type',
            'theme_layout_source_target_id',
            'virtual_target_type',
            'virtual_target_id',
            'layout_lock_target_type',
            'layout_lock_target_id',
        ] as $key) {
            if (trim((string)$this->request->getParam($key, '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function clearThemeLayoutRuntimeTarget(array $context): array
    {
        foreach ([
            'theme_layout_target_type',
            'theme_layout_target_id',
            'theme_layout_source_target_type',
            'theme_layout_source_target_id',
            'layout_lock_target_type',
            'layout_lock_target_id',
            'virtual_target_type',
            'virtual_target_id',
            'target_id',
        ] as $key) {
            unset($context[$key]);
        }

        return $context;
    }

    /**
     * 获取布局数据 (Query) - 读取草稿数据
     */
    public function getLayout()
    {
        $themeId = (int)$this->request->getParam('theme_id');
        $pageType = $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME);

        if (!$themeId) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('请选择主题'),
            ]);
        }
        
        // 验证主题是否存在
        $this->welineTheme->reset()->load($themeId);
        if (!$this->welineTheme->getId()) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('主题 ID %{1} 不存在', $themeId),
            ]);
        }

        // GET 仅读取现有兼容投影；草稿初始化由 typed Scope 工作区负责。
        $identity = $this->resolveVersionLayoutIdentity();

        // 读取草稿布局（必须带 Dashboard view identity，否则会落到 default.default.default 空布局）
        $layout = $this->layoutService->getFullDraftLayout($themeId, $pageType, $identity);

        return $this->fetchJson([
            'success' => true,
            'data' => $layout,
            'has_draft' => $this->layoutService->hasDraft($themeId, $pageType, $identity),
            'identity' => $identity,
        ]);
    }

    /**
     * 获取部件列表 (Query)
     * 
     * 参数：
     * - page_type: 页面类型（可选），用于过滤部件
     */
    public function getWidgets()
    {
        $pageType = $this->request->getParam('page_type', null);
        $editorArea = (string)$this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND);
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $theme = $this->resolveEditorThemeFromRequest();
        $filterOptions = $editorArea === PreviewContextService::AREA_BACKEND
            ? ['editor_area' => PreviewContextService::AREA_BACKEND]
            : [];
        $filterOptions = array_merge($filterOptions, $this->getWidgetLibraryFilterOptionsFromRequest());

        $limit = (int)$this->request->getParam('limit', 0);
        $offset = max(0, (int)$this->request->getParam('offset', 0));
        $slotId = trim((string)$this->request->getParam('slot_id', ''));
        $keyword = trim((string)$this->request->getParam('keyword', ''));

        // 获取分组元数据（不渲染预览，开销低）。带 slot_id 时按插槽过滤。
        if ($slotId !== '') {
            $slotArea = $this->request->getParam('area', null);
            $acceptCodes = $this->normalizeSlotCodeParam($this->request->getParam('accept', []));
            $rejectCodes = $this->normalizeSlotCodeParam($this->request->getParam('reject', []));
            $slotResult = $this->layoutService->getWidgetsForSlot(
                $slotId,
                $slotArea,
                $pageType,
                $acceptCodes,
                $rejectCodes,
                $theme,
                $editorArea,
                $filterOptions
            );
            $groups = $this->buildSlotWidgetGroups($slotResult);
        } else {
            $groups = $this->layoutService->getAvailableWidgets($pageType, $filterOptions, $editorArea, $theme);
        }

        // 未指定 limit：返回完整分组元数据（用于配置查找等，不渲染预览，保持轻量）
        if ($limit <= 0) {
            return $this->fetchJson([
                'success' => true,
                'data' => $groups,
                'page_type' => $pageType,
                'theme_id' => $theme?->getId() ?: 0,
                'editor_area' => $editorArea,
            ]);
        }

        // 分页模式：拍平 -> 关键词过滤 -> 切片 -> 仅对切片渲染预览
        $flat = [];
        foreach ($groups as $type => $group) {
            if (!is_array($group)) {
                continue;
            }
            $groupLabel = (string)($group['label'] ?? $type);
            foreach (($group['widgets'] ?? []) as $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                $widget['group_type'] = (string)$type;
                $widget['group_label'] = $groupLabel;
                $flat[] = $widget;
            }
        }

        if ($keyword !== '') {
            $kw = mb_strtolower($keyword);
            $flat = array_values(array_filter($flat, static function (array $w) use ($kw): bool {
                $haystack = mb_strtolower(
                    (string)($w['name'] ?? '') . ' '
                    . (string)($w['code'] ?? '') . ' '
                    . (string)($w['description'] ?? '')
                );
                return mb_strpos($haystack, $kw) !== false;
            }));
        }

        $libraryTabs = $this->normalizeLibraryTabsParam($this->request->getParam('library_tabs', ''));
        $aiGeneratedOnly = $this->isTruthyParam('ai_generated');
        if ($libraryTabs !== [] || $aiGeneratedOnly) {
            $flat = array_values(array_filter($flat, static function (array $w) use ($libraryTabs, $aiGeneratedOnly): bool {
                $tab = WidgetLibraryTabResolver::resolve($w);
                $w['widget_library_tab'] = $tab;
                if ($libraryTabs !== [] && !in_array($tab, $libraryTabs, true)) {
                    return false;
                }
                if ($aiGeneratedOnly && !WidgetLibraryTabResolver::isAiGenerated($w)) {
                    return false;
                }
                return true;
            }));
        }

        foreach ($flat as &$flatWidget) {
            $flatWidget['widget_library_tab'] = WidgetLibraryTabResolver::resolve($flatWidget);
            $flatWidget['is_ai_generated'] = WidgetLibraryTabResolver::isAiGenerated($flatWidget);
        }
        unset($flatWidget);

        $total = count($flat);
        // Slot 模式：一次返回该槽全部兼容部件（供推荐/搜索）；默认逛库仍分页。
        // 列表响应一律不批量渲染 preview_html（贵且易打满连接池 / 拖慢部件库）；
        // 前端先本地占位，可视区再懒加载；眼睛按钮仍按需预览。
        $slotFull = $slotId !== '';
        if ($slotFull) {
            $offset = 0;
            $slice = $flat;
            $responseLimit = $total > 0 ? $total : $limit;
            $hasMore = false;
        } else {
            $slice = array_slice($flat, $offset, $limit);
            $responseLimit = $limit;
            $hasMore = ($offset + $limit) < $total;
        }

        return $this->fetchJson([
            'success' => true,
            'items' => $slice,
            'total' => $total,
            'offset' => $offset,
            'limit' => $responseLimit,
            'has_more' => $hasMore,
            'slot_full' => $slotFull ? 1 : 0,
            'slot_id' => $slotId,
            'keyword' => $keyword,
            'library_tabs' => $libraryTabs,
            'ai_generated' => $aiGeneratedOnly ? 1 : 0,
            'page_type' => $pageType,
            'theme_id' => $theme?->getId() ?: 0,
            'editor_area' => $editorArea,
        ]);
    }

    /**
     * 获取当前布局缺失的默认注入部件 (Query)
     */
    public function getDefaultInjections()
    {
        $themeId = (int)$this->request->getParam('theme_id', 0);
        $pageType = (string)$this->request->getParam(
            'page_type',
            $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME)
        );
        $editorArea = (string)$this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND);
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $keyword = trim((string)$this->request->getParam('keyword', ''));
        $installMode = strtolower(trim((string)$this->request->getParam('install_mode', '')));
        $aiGeneratedOnly = $this->isTruthyParam('ai_generated');
        $identity = $this->resolveVersionLayoutIdentity();

        if ($themeId <= 0) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('请选择主题'),
                'items' => [],
                'total' => 0,
            ]);
        }

        try {
            /** @var WidgetDefaultInjectionService $service */
            $service = ObjectManager::getInstance(WidgetDefaultInjectionService::class);
            $theme = $this->loadThemeModel($themeId);
            // 「应用」Tab 需要看到全部声明（含已应用的万能评论等），不能只返回缺失项。
            $items = $service->getDeclaredForLayout($themeId, $pageType, $identity, $editorArea, $keyword);
            if ($installMode === 'default' || $installMode === 'recommend') {
                $items = array_values(array_filter($items, static function (array $item) use ($installMode): bool {
                    $mode = !empty($item['required']) || (($item['install_mode'] ?? '') === 'default')
                        ? 'default'
                        : 'recommend';
                    return $mode === $installMode;
                }));
            }
            if ($aiGeneratedOnly) {
                $items = array_values(array_filter($items, static function (array $item): bool {
                    return WidgetLibraryTabResolver::isAiGenerated($item);
                }));
            }
            $pendingTotal = 0;
            foreach ($items as &$item) {
                if (($item['injection_status'] ?? '') === 'missing') {
                    $pendingTotal++;
                }
                $item['is_ai_generated'] = WidgetLibraryTabResolver::isAiGenerated($item);
                // 列表不批量渲染 preview_html（与 getWidgets 一致）；前端本地占位 + 可视区懒加载。
                unset($item['preview_html']);
            }
            unset($item);

            return $this->fetchJson([
                'success' => true,
                'items' => $items,
                'total' => count($items),
                'pending_total' => $pendingTotal,
                'theme_id' => $themeId,
                'page_type' => $pageType,
                'layout_option' => $identity['layout_option'],
                'editor_area' => $editorArea,
                'install_mode' => $installMode,
                'ai_generated' => $aiGeneratedOnly ? 1 : 0,
            ]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
                'items' => [],
                'total' => 0,
            ]);
        }
    }

    /**
     * 按 default_injections 声明位置重新应用部件 (Query)
     */
    public function postApplyDefaultInjection()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            $data = is_array($decoded) ? $decoded : [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)(
            $data['page_type']
            ?? $data['layout_type']
            ?? $this->request->getParam('page_type', $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME))
        );
        $injectionKey = trim((string)($data['injection_key'] ?? $this->request->getParam('injection_key', '')));
        $editorArea = (string)($data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND));
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $applyScope = strtolower(trim((string)($data['apply_scope'] ?? $this->request->getParam('apply_scope', 'current'))));
        $applyScope = in_array($applyScope, ['all', 'all_identities', 'layout'], true) ? 'all' : 'current';

        if ($themeId <= 0 || $pageType === '' || $injectionKey === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $themeId = $context->themeId;
            $pageType = $context->layoutType;
            $editorArea = $context->area;
            $identity = $this->layoutIdentityFromEditorContext($context);
            if ($applyScope === 'all') {
                throw new \InvalidArgumentException('theme_editor_bulk_identity_write_forbidden');
            }
            /** @var WidgetDefaultInjectionService $service */
            $service = ObjectManager::getInstance(WidgetDefaultInjectionService::class);
            $applyResult = $service->applyInjectionByKeyResult(
                $themeId,
                $pageType,
                $injectionKey,
                $identity,
                ThemeLayout::STATUS_DRAFT,
                $editorArea
            );
            $item = is_array($applyResult['item'] ?? null) ? $applyResult['item'] : null;
            $nodeUid = \strtolower(\trim((string)($item['node_uid'] ?? '')));
            $hasNodeUid = \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) === 1;
            $appliedCount = (!empty($applyResult['success']) && $item && $hasNodeUid) ? 1 : 0;
            $skippedCount = $appliedCount > 0 ? 0 : 1;
            $totalIdentities = 1;

            if ($appliedCount <= 0 || !$item) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => !empty($applyResult['blocker']['message'])
                        ? (string)$applyResult['blocker']['message']
                        : ($applyScope === 'all'
                            ? __('该推荐部件已在所有布局身份中')
                            : __('该推荐部件已在当前布局中')),
                    'blocker' => $applyResult['blocker'] ?? null,
                    'injection_key' => $injectionKey,
                ]);
            }

            ObjectManager::getInstance(SlotRendererService::class)->clearCache();
            $previewHtml = null;
            if ($hasNodeUid) {
                $item['node_uid'] = $nodeUid;
                $previewHtml = $this->tryBuildPreviewHtmlForWidget(
                    [
                        'node_uid' => $nodeUid,
                        'widget_module' => (string)($item['module'] ?? $item['widget_module'] ?? ''),
                        'widget_code' => (string)($item['code'] ?? $item['widget_code'] ?? ''),
                        'widget_type' => (string)($item['type'] ?? $item['widget_type'] ?? ''),
                        'area' => (string)($item['area'] ?? ThemeLayout::AREA_CONTENT),
                        'slot_id' => $item['slot_id'] ?? null,
                        'scope' => (string)($identity['scope'] ?? 'default'),
                        'locale_code' => (string)($identity['locale_code'] ?? ''),
                        'config' => \is_array($item['config'] ?? null) ? $item['config'] : [],
                    ],
                    $item['config'] ?? [],
                );
                // addWidget already mutated scoped draft — load workspace for response only.
                /** @var ThemeScopedWorkspaceInterface $workspace */
                $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                $scopedDraft = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);
            } else {
                // Greenfield: addWidget must return node_uid; numeric layout_id path is dead after DROP.
                return $this->fetchJson([
                    'success' => false,
                    'message' => __('缺少布局节点 UID'),
                ]);
            }

            $item['apply_scope'] = $applyScope;
            $item['applied_count'] = $appliedCount;
            $item['skipped_count'] = $skippedCount;
            $item['total_identities'] = $totalIdentities;
            $item['scoped_workspace'] = $scopedDraft;
            $response = [
                'success' => true,
                'message' => $applyScope === 'all' ? __('已应用到所有布局身份') : __('已应用推荐部件'),
                'data' => $item,
                'apply_scope' => $applyScope,
                'applied_count' => $appliedCount,
                'skipped_count' => $skippedCount,
                'total_identities' => $totalIdentities,
                'scoped_workspace' => $scopedDraft,
            ];
            if ($previewHtml !== null) {
                $response['preview_html'] = $previewHtml;
            }

            return $this->fetchJson($response);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /** Legacy automatic reconciliation now only returns the existing workspace. */
    public function postReconcileRequiredDefaults()
    {
        $result = $this->scopedWorkspacePayload('load');
        $result['scoped_workspace'] = $result['data'] ?? null;
        return $this->fetchJson($result + ['applied' => 0, 'skipped' => 0, 'blockers' => [], 'items' => []]);
    }

    /**
     * 一键安装当前身份缺失的默认安装项 (Query)
     */
    public function postApplyRequiredDefaults()
    {
        return $this->fetchJson($this->runRequiredDefaultsMutation());
    }

    /**
     * @return array<string,mixed>
     */
    private function runRequiredDefaultsMutation(): array
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            $data = is_array($decoded) ? $decoded : [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)(
            $data['page_type']
            ?? $data['layout_type']
            ?? $this->request->getParam('page_type', $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME))
        );
        $editorArea = (string)($data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND));
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;

        if ($themeId <= 0 || $pageType === '') {
            return [
                'success' => false,
                'message' => __('参数不完整'),
                'applied' => 0,
                'skipped' => 0,
                'blockers' => [],
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $themeId = $context->themeId;
            $pageType = $context->layoutType;
            $editorArea = $context->area;
            $identity = $this->layoutIdentityFromEditorContext($context);
            /** @var WidgetDefaultInjectionService $service */
            $service = ObjectManager::getInstance(WidgetDefaultInjectionService::class);
            $result = $service->applyRequiredMissingForIdentity(
                $themeId,
                $pageType,
                $identity,
                $editorArea,
                ThemeLayout::STATUS_DRAFT
            );

            if ((int)($result['applied'] ?? 0) > 0) {
                ObjectManager::getInstance(SlotRendererService::class)->clearCache();
            }
            /** @var ThemeScopedWorkspaceInterface $workspace */
            $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            $scopedDraft = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);

            return [
                'success' => true,
                'message' => __('已安装默认部件'),
                'applied' => (int)($result['applied'] ?? 0),
                'skipped' => (int)($result['skipped'] ?? 0),
                'blockers' => $result['blockers'] ?? [],
                'items' => $result['items'] ?? [],
                'scoped_workspace' => $scopedDraft,
            ];
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
                'applied' => 0,
                'skipped' => 0,
                'blockers' => [],
            ];
        }
    }

    /**
     * 插槽工具条「初始化」：按 default_injections 显式回填指定 slot (Query)
     */
    public function postInitSlotDefaults()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            $data = is_array($decoded) ? $decoded : [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)(
            $data['page_type']
            ?? $data['layout_type']
            ?? $this->request->getParam('page_type', $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME))
        );
        $slotId = trim((string)($data['slot_id'] ?? $this->request->getParam('slot_id', '')));
        $editorArea = (string)($data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND));
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;

        if ($themeId <= 0 || $pageType === '' || $slotId === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $themeId = $context->themeId;
            $pageType = $context->layoutType;
            $editorArea = $context->area;
            $identity = $this->layoutIdentityFromEditorContext($context);

            /** @var WidgetDefaultInjectionService $service */
            $service = ObjectManager::getInstance(WidgetDefaultInjectionService::class);
            $result = $service->initSlotDefaultInjections(
                $themeId,
                $pageType,
                $identity,
                $slotId,
                $editorArea,
                ThemeLayout::STATUS_DRAFT
            );

            ObjectManager::getInstance(SlotRendererService::class)->clearCache();
            $snapshot = $this->layoutService->getLayout(
                $themeId,
                $pageType,
                ThemeLayout::STATUS_DRAFT,
                $identity,
            );
            $scopedDraft = $this->replaceScopedLayoutDraftFromSnapshot(
                $context,
                $snapshot,
                'Init slot default widget injections',
            );

            return $this->fetchJson([
                'success' => true,
                'message' => ($result['applied_defaults'] ?? 0) > 0
                    ? __('已初始化插槽默认部件')
                    : ((($result['cleared_template_deleted'] ?? 0) > 0)
                        ? __('已恢复插槽模板默认内容')
                        : __('该插槽暂无缺失的默认部件')),
                'data' => [
                    'slot_id' => $slotId,
                    'cleared_user_deleted' => (int)($result['cleared_user_deleted'] ?? 0),
                    'cleared_template_deleted' => (int)($result['cleared_template_deleted'] ?? 0),
                    'applied_defaults' => (int)($result['applied_defaults'] ?? 0),
                    'items' => $result['items'] ?? [],
                    'scoped_workspace' => $scopedDraft,
                ],
            ]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 将 getWidgetsForSlot 的结果（独占/普通/精确匹配）合并去重为「按部件类型分组」结构，
     * 供分页拍平复用。去重以 module + code 为准。
     *
     * @param array $slotResult
     * @return array<string, array{label:string, widgets:array}>
     */
    private function buildSlotWidgetGroups(array $slotResult): array
    {
        $merged = array_merge(
            $slotResult['exclusive_widgets'] ?? [],
            $slotResult['matched_widgets'] ?? [],
            $slotResult['regular_widgets'] ?? []
        );

        $groups = [];
        $seen = [];
        foreach ($merged as $widget) {
            if (!is_array($widget)) {
                continue;
            }
            $dedupeKey = (string)($widget['module'] ?? '') . '::' . (string)($widget['code'] ?? '');
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $type = (string)($widget['type'] ?? 'other');
            if (!isset($groups[$type])) {
                $groups[$type] = [
                    'label' => $type,
                    'widgets' => [],
                ];
            }
            $groups[$type]['widgets'][] = $widget;
        }

        return $groups;
    }
    
    /**
     * 获取指定 slot 的推荐部件 (Query)
     * 
     * 精细筛选逻辑：
     * - 顶层独占区域（header/footer）：返回独占大部件
     * - 子 slot（logo/search 等）：返回匹配该 slot 的小部件
     * - content 区域：返回所有适用的部件（非独占）
     * 
     * 参数：
     * - slot_id: slot ID（必填）
     * - area: 区域代码（可选，如 header/content/footer）
     * - page_type: 页面类型（可选）
     */
    public function getWidgetsForSlot()
    {
        $slotId = $this->request->getParam('slot_id', '');
        $area = $this->request->getParam('area', null);
        $pageType = $this->request->getParam('page_type', null);
        $acceptCodes = $this->normalizeSlotCodeParam($this->request->getParam('accept', []));
        $rejectCodes = $this->normalizeSlotCodeParam($this->request->getParam('reject', []));
        
        if (empty($slotId)) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少 slot_id 参数'),
            ]);
        }
        
        $editorArea = (string)$this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND);
        $editorArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $theme = $this->resolveEditorThemeFromRequest();
        $filterOptions = $editorArea === PreviewContextService::AREA_BACKEND
            ? ['editor_area' => PreviewContextService::AREA_BACKEND]
            : [];
        $filterOptions = array_merge($filterOptions, $this->getWidgetLibraryFilterOptionsFromRequest());

        // 获取精细筛选的部件
        $result = $this->layoutService->getWidgetsForSlot(
            $slotId,
            $area,
            $pageType,
            $acceptCodes,
            $rejectCodes,
            $theme,
            $editorArea,
            $filterOptions
        );
        
        // 不批量渲染 preview_html（贵且易打满 Worker）；前端占位 + 可视区懒加载。
        return $this->fetchJson([
            'success' => true,
            'data' => $result,
        ]);
    }

    /**
     * 保存部件 (Query)
     */
    public function postSaveWidget()
    {
        // 优先从请求体获取 JSON 数据
        $bodyParams = $this->request->getBodyParams();
        
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            $data = ($decoded !== null && is_array($decoded)) ? $decoded : $this->request->getParams();
        } elseif (is_array($bodyParams) && !empty($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        // 缺失时从 getParam 补全
        $keys = [
            'theme_id',
            'area',
            'widget_code',
            'widget_module',
            'widget_type',
            'page_type',
            'slot_id',
            'config',
            'layout_option',
            'scope',
            'target_type',
            'target_id',
            'status',
        ];
        foreach ($keys as $key) {
            $empty = !isset($data[$key]) || $data[$key] === '' || $data[$key] === null;
            if ($key === 'theme_id') {
                $empty = $empty || (int)($data[$key] ?? 0) === 0;
            }
            if ($empty) {
                $v = $this->request->getParam($key);
                if ($v !== '' && $v !== null && ($key !== 'theme_id' || (int)$v > 0)) {
                    $data[$key] = $key === 'theme_id' ? (int)$v : $v;
                }
            }
        }

        if (empty($data['theme_id']) || empty($data['area']) || empty($data['widget_code'])) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        // 如果 area 不是标准区域，则视为自定义插槽，根据插槽名推断实际所属区域
        $area = $data['area'];
        if (!array_key_exists($area, ThemeLayout::getAreas())) {
            $data['slot_id'] = $data['slot_id'] ?? $area;
            // 根据插槽名或部件类型推断实际区域
            $data['area'] = $this->inferAreaFromSlot($area, $data['widget_type'] ?? '', $data['widget_code']);
        }

        // 检查位置是否允许（对于已通过前端插槽验证的部件，跳过后端区域限制检查）
        // 前端已根据 slot accept/reject 规则验证过，后端只做基本校验
        $slotId = $data['slot_id'] ?? null;
        $skipAreaCheck = !empty($slotId); // 有明确插槽时跳过区域检查
        if (!$skipAreaCheck && !$this->positionResolver->canPlaceInArea($data['widget_module'] ?? '', $data['widget_code'], $data['area'])) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('该部件不能放置在此区域'),
            ]);
        }

        // 处理独占插槽参数
        // slot_id: 插槽ID（如 logo, search, user-area 等）
        // exclusive: 是否独占（true 表示替换现有部件）
        $data['slot_id'] = $data['slot_id'] ?? null;
        
        // 后端兜底：如果 exclusive 未传或为 null，根据 slot_id 自动判断是否独占
        // 与模板 exclusive="true" / data-wslot-exclusive="true" 保持一致
        // 注意：user-area（多个图标）和 footer-links（多个链接组）是 multiple，不是 exclusive
        $exclusiveSlots = [
            // Header 区域
            'header', 'logo', 'search', 'navigation', 'category-menu',
            // Footer 区域
            'footer', 'footer-social', 'footer-copyright',
            // Content 容器
            'widget-hero',
            // 产品列表页
            'list-grid', 'list-pagination',
        ];
        $slotId = $data['slot_id'];
        $passedExclusive = $data['exclusive'] ?? null;
        if ($passedExclusive === null || $passedExclusive === '') {
            // 未传递 exclusive，根据 slot_id 自动判断
            $data['exclusive'] = $slotId && in_array($slotId, $exclusiveSlots, true);
        } else {
            $data['exclusive'] = (bool)$passedExclusive;
        }

        // 继承态 chrome 写入全局载体，避免业务布局误占页头/页脚。
        $data = $this->redirectChromeWritePayload($data);

        try {
            $context = $this->requireLayoutWriteContext(
                $data,
                (int)$data['theme_id'],
                (string)($data['page_type'] ?? $data['layout_type'] ?? ''),
            );
            $identity = $this->layoutIdentityFromEditorContext($context);
            $data['theme_id'] = $context->themeId;
            $data['page_type'] = $context->layoutType;
            $data['layout_option'] = $identity['layout_option'];
            $data['scope'] = $identity['scope'];
            $data['locale_code'] = $identity['locale_code'];
            $data['target_type'] = $identity['target_type'];
            $data['target_id'] = $identity['target_id'];
            $data['editor_area'] = $context->area;
            /** @var ThemeScopedLayoutWriteService $layoutWriter */
            $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
            $saved = $layoutWriter->addWidget(
                $context,
                $data,
                'backend-user:' . (string)($this->session->getUserId() ?? 0),
                (string)($this->session->getUsername() ?? ''),
            );
            $nodeUid = (string)$saved['node_uid'];

            $response = [
                'success' => true,
                'message' => __('保存成功'),
                'data' => [
                    'node_uid' => $nodeUid,
                    'workspace' => $saved['workspace'] ?? null,
                ],
                'scoped_workspace' => $saved['workspace'] ?? null,
            ];

            $previewHtml = $this->tryBuildPreviewHtmlForWidget(
                array_merge($data, ['node_uid' => $nodeUid]),
                $data['config'] ?? [],
            );
            if ($previewHtml !== null) {
                $response['preview_html'] = $previewHtml;
            }

            return $this->fetchJson($response);
        } catch (\Throwable $e) {
            // Catch Error too: uncaught errors inside query-bin become HTML pages and
            // surface as "Invalid Weline binary magic" on the worker.
            if ($e instanceof ResponseTerminateException) {
                throw $e;
            }
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 更新部件配置 (Query)
     */
    public function postUpdateConfig()
    {
        // 优先从请求体获取 JSON 数据
        $bodyParams = $this->request->getBodyParams();
        
        // 如果 bodyParams 是字符串，尝试解析为 JSON
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            if ($decoded !== null && is_array($decoded)) {
                $data = $decoded;
            } else {
                $data = $this->request->getParams();
            }
        } elseif (is_array($bodyParams) && !empty($bodyParams)) {
            // 如果 bodyParams 是数组且不为空，使用它
            $data = $bodyParams;
        } else {
            // 回退到 getParams
            $data = $this->request->getParams();
        }

        $nodeUid = \strtolower(\trim((string)($data['node_uid'] ?? $this->request->getParam('node_uid', ''))));
        $layoutId = (int)($data['layout_id'] ?? $this->request->getParam('layout_id', 0));
        $config = $data['config'] ?? $this->request->getParam('config', []);

        if ($nodeUid === '' || \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) {
            $nodeUid = $this->resolveNodeUidFromEditorRequest($data);
        }

        if ($nodeUid === '' || \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少布局节点 UID'),
            ]);
        }

        if (!is_array($config)) {
            $config = is_string($config) ? (json_decode($config, true) ?: []) : [];
        }

        try {
            // 继承态 chrome 配置写到全局载体。
            $data = $this->redirectChromeWritePayload($data);
            $context = $this->requireLayoutWriteContext($data);
            /** @var ThemeScopedLayoutWriteService $layoutWriter */
            $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
            try {
                $saved = $layoutWriter->updateWidgetConfig(
                    $context,
                    $nodeUid,
                    $config,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                );
            } catch (\RuntimeException $e) {
                // 预览合并的全局 chrome 节点：当前布局找不到时回退到 homepage 载体。
                if ($e->getMessage() !== 'theme_layout_node_not_found'
                    || $context->layoutType === ThemeLayout::PAGE_TYPE_HOME
                ) {
                    throw $e;
                }
                $carrierContext = $context->withLayoutType(ThemeLayout::PAGE_TYPE_HOME);
                $saved = $layoutWriter->updateWidgetConfig(
                    $carrierContext,
                    $nodeUid,
                    $config,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''),
                );
                $data['page_type'] = ThemeLayout::PAGE_TYPE_HOME;
                $data['layout_type'] = ThemeLayout::PAGE_TYPE_HOME;
            }

            $response = [
                'success' => true,
                'message' => __('配置已保存'),
                'config' => $config,
                'node_uid' => $saved['node_uid'],
                'scoped_workspace' => $saved['workspace'] ?? null,
            ];

            $previewHtml = $this->tryBuildPreviewHtmlForWidget(['node_uid' => $nodeUid] + $data, $config);
            if ($previewHtml !== null) {
                $response['preview_html'] = $previewHtml;
            }

            return $this->fetchJson($response);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 删除部件 (Query)
     * 路由: /backend/theme-editor/remove-widget (POST)
     */
    public function postRemoveWidget()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true) ?: [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = [];
        }
        
        $rawLayoutId = $data['layout_id'] ?? $this->request->getParam('layout_id', 0);
        $layoutId = is_numeric($rawLayoutId) ? (int)$rawLayoutId : 0;
        $templateRef = trim((string)($data['template_ref'] ?? ''));
        if ($templateRef === '' && is_string($rawLayoutId) && str_starts_with(trim($rawLayoutId), 'tpl:')) {
            $templateRef = trim($rawLayoutId);
        }
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $nodeUidParam = \strtolower(\trim((string)($data['node_uid'] ?? $this->request->getParam('node_uid', ''))));

        if (!$layoutId && $templateRef !== '') {
            try {
                return $this->fetchJson($this->removeTemplateInlineWidget($data, $themeId, $templateRef));
            } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
                throw $e;
            } catch (\Throwable $e) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
                ]);
            }
        }

        if (!$layoutId && \preg_match('/^[a-f0-9]{32}$/D', $nodeUidParam) === 1) {
            try {
                $context = $this->requireLayoutWriteContext(
                    $data,
                    $themeId > 0 ? $themeId : null,
                    (string)($data['layout_type'] ?? $data['page_type'] ?? ''),
                );
                $removed = $this->removeScopedLayoutNodeFromWorkspace($context, $nodeUidParam);
                if (!$removed && $context->layoutType !== ThemeLayout::PAGE_TYPE_HOME) {
                    // 继承态预览中的全局 chrome 节点：回退删除 homepage 载体。
                    $removed = $this->removeScopedLayoutNodeFromWorkspace(
                        $context->withLayoutType(ThemeLayout::PAGE_TYPE_HOME),
                        $nodeUidParam,
                    );
                    if ($removed) {
                        $context = $context->withLayoutType(ThemeLayout::PAGE_TYPE_HOME);
                    }
                }
                if (!$removed) {
                    return $this->fetchJson([
                        'success' => false,
                        'message' => $this->themeEditorPhrase('删除失败'),
                        'node_uid' => $nodeUidParam,
                    ]);
                }
                ObjectManager::getInstance(SlotRendererService::class)->clearCache();

                /** @var ThemeScopedWorkspaceInterface $workspace */
                $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                $scopedDraft = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);

                return $this->fetchJson([
                    'success' => true,
                    'message' => $this->themeEditorPhrase('删除成功'),
                    'node_uid' => $nodeUidParam,
                    'scoped_workspace' => $scopedDraft,
                ]);
            } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
                throw $e;
            } catch (\Throwable $e) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => $e->getMessage() !== '' ? $e->getMessage() : $this->themeEditorPhrase('删除失败'),
                ]);
            }
        }

        if (!$layoutId) {
            return $this->fetchJson([
                'success' => false,
                'message' => $this->themeEditorPhrase('缺少布局ID'),
            ]);
        }

        try {
            // 获取要删除的部件信息（在删除前）。不对 clearQuery() 链式调用 load()，避免 clearQuery() 返回 Query 时在 Query 上调用 load() 导致致命错误。
            $widget = clone $this->themeLayout;
            $widget->clearQuery()->clearData()->load($layoutId);
            $slotId = $widget->getData('slot_id');
            $pageType = $widget->getData('page_type');
            $area = $widget->getData('area');
            $widgetModule = (string)$widget->getData('widget_module');
            $widgetType = (string)$widget->getData('widget_type');
            $widgetCode = (string)$widget->getData('widget_code');
            $widgetSortOrder = (int)$widget->getData('sort_order');
            $nodeUid = $widget->getNodeUid();
            $layoutIdentity = [
                'layout_option' => (string)($widget->getData('layout_option') ?: 'default'),
                'scope' => (string)($widget->getData('scope') ?: 'default'),
                'locale_code' => (string)$widget->getData(ThemeLayout::schema_fields_LOCALE_CODE),
                'target_type' => (string)($widget->getData('target_type') ?: ThemeVirtualLayout::TARGET_GLOBAL),
                'target_id' => (int)$widget->getData('target_id'),
            ];
            
            // 如果 DB 记录不存在，使用前端提供的 fallback 数据
            $recordExists = !empty($widget->getLayoutId());
            if ($recordExists && $nodeUid === '') {
                $widget->save();
                $nodeUid = $widget->getNodeUid();
            }
            $context = $this->requireLayoutWriteContext(
                $data,
                $themeId > 0 ? $themeId : null,
                $recordExists ? (string)$widget->getData(ThemeLayout::schema_fields_PAGE_TYPE) : null,
            );
            $themeId = $context->themeId;
            if (!$recordExists) {
                $slotId = $data['slot_id'] ?? null;
                $area = $data['area'] ?? 'content';
                $pageType = $data['layout_type'] ?? 'homepage';
                $widgetModule = (string)($data['widget_module'] ?? $widgetModule);
                $widgetType = (string)($data['widget_type'] ?? $widgetType);
                $widgetCode = (string)($data['widget_code'] ?? $widgetCode);
                $layoutIdentity = $this->resolveVersionLayoutIdentity($data);
            } else {
                $this->assertLayoutBelongsToEditorContext($widget, $context);
                $this->assertDraftLayout($widget);
                $layoutIdentity = $this->layoutIdentityFromEditorContext($context);
            }
            
            // Scoped workspace 为唯一权威；legacy theme_layout 行不再参与删除。
            $result = false;
            $resolvedNodeUid = $this->resolveScopedNodeUidForRemoval($context, $layoutId, $nodeUid);
            if ($resolvedNodeUid !== '') {
                $result = $this->removeScopedLayoutNodeFromWorkspace($context, $resolvedNodeUid);
                if (!$result && $context->layoutType !== ThemeLayout::PAGE_TYPE_HOME) {
                    $carrierContext = $context->withLayoutType(ThemeLayout::PAGE_TYPE_HOME);
                    $result = $this->removeScopedLayoutNodeFromWorkspace($carrierContext, $resolvedNodeUid);
                    if ($result) {
                        $context = $carrierContext;
                    }
                }
                $nodeUid = $resolvedNodeUid;
            }
            if (!$result) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => __('删除失败'),
                    'slot_id' => $slotId,
                    'node_uid' => $nodeUid,
                ]);
            }

            // 删除后清除插槽渲染缓存，否则 getOriginalSlotContent 会读到旧 layout 缓存，返回仍含已删部件的内容
            if ($result) {
                ObjectManager::getInstance(SlotRendererService::class)->clearCache();
                if ($themeId > 0 && $widgetModule !== '' && $widgetType !== '' && $widgetCode !== '') {
                    $editorArea = ObjectManager::getInstance(PreviewContextService::class)->normalizeArea(
                        (string)($data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND)),
                        PreviewContextService::AREA_FRONTEND
                    );
                    /** @var WidgetDefaultInjectionService $injectionService */
                    $injectionService = ObjectManager::getInstance(WidgetDefaultInjectionService::class);
                    $injectionService->markUserDeleted(
                        $themeId,
                        (string)($pageType ?: ($data['layout_type'] ?? $data['page_type'] ?? '')),
                        $layoutIdentity,
                        [
                            'module' => $widgetModule,
                            'type' => $widgetType,
                            'code' => $widgetCode,
                            'slot_id' => $slotId,
                            'area' => $area,
                            'sort_order' => $widgetSortOrder,
                        ],
                        $editorArea
                    );
                }
            }
            
            $response = [
                'success' => $result,
                'message' => $result ? __('删除成功') : __('删除失败'),
                'slot_id' => $slotId,
                'node_uid' => $nodeUid,
            ];

            if ($result) {
                /** @var ThemeScopedWorkspaceInterface $workspace */
                $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                $response['scoped_workspace'] = $workspace->load(
                    $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT),
                    true
                );
            }
            
            // 获取插槽的原始内容（无论记录是否存在，只要有足够信息就尝试恢复）
            if ($result && $themeId && $slotId) {
                $layoutType = $data['layout_type'] ?? $this->request->getParam('layout_type', 'homepage');
                $layoutOption = $data['layout_option'] ?? $this->request->getParam('layout_option', 'default');
                $identity = $this->resolveVersionLayoutIdentity($data);
                $originalHtml = $this->getOriginalSlotContent($themeId, $pageType, $slotId, $area, $layoutType, $layoutOption, $identity);
                $response['original_html'] = $originalHtml;
                $response['has_original'] = !empty($originalHtml);
            }
            
            return $this->fetchJson($response);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 删除模板内嵌部件（无 layout_id）：写入 template_deleted 墓碑行。
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function removeTemplateInlineWidget(array $data, int $themeId, string $templateRef): array
    {
        $widgetModule = trim((string)($data['widget_module'] ?? ''));
        $widgetType = trim((string)($data['widget_type'] ?? ''));
        $widgetCode = trim((string)($data['widget_code'] ?? ''));
        $slotId = trim((string)($data['slot_id'] ?? ''));
        $area = trim((string)($data['area'] ?? ThemeLayout::AREA_CONTENT));
        if ($area === '') {
            $area = ThemeLayout::AREA_CONTENT;
        }

        if ($widgetModule === '' || $widgetType === '' || $widgetCode === '' || $slotId === '') {
            throw new \InvalidArgumentException((string)__('缺少部件身份信息'));
        }

        $pageType = (string)($data['layout_type'] ?? $data['page_type'] ?? 'homepage');
        $context = $this->requireLayoutWriteContext($data, $themeId > 0 ? $themeId : null, $pageType !== '' ? $pageType : null);
        $themeId = $context->themeId;
        $layoutIdentity = $this->resolveVersionLayoutIdentity($data);

        $newLayoutId = 0;
        /** @var ThemeScopedLayoutWriteService $layoutWriter */
        $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
        $saved = $layoutWriter->addWidget(
            $context,
            [
                'theme_id' => $themeId,
                'page_type' => $pageType,
                'area' => $area,
                'slot_id' => $slotId,
                'widget_module' => $widgetModule,
                'widget_type' => $widgetType,
                'widget_code' => $widgetCode,
                'config' => [
                    TemplateInlineWidgetMerger::CONFIG_TEMPLATE_REF => $templateRef,
                    TemplateInlineWidgetMerger::CONFIG_TEMPLATE_DELETED => true,
                ],
                'sort_order' => max(0, (int)($data['sort_order'] ?? 0)),
                'exclusive' => false,
                'is_active' => true,
            ],
            'backend-user:' . (string)($this->session->getUserId() ?? 0),
            (string)($this->session->getUsername() ?? ''),
        );
        $nodeUid = (string)$saved['node_uid'];

        ObjectManager::getInstance(SlotRendererService::class)->clearCache();

        $editorArea = ObjectManager::getInstance(PreviewContextService::class)->normalizeArea(
            (string)($data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND)),
            PreviewContextService::AREA_FRONTEND
        );
        ObjectManager::getInstance(WidgetDefaultInjectionService::class)->markUserDeleted(
            $themeId,
            $pageType,
            $layoutIdentity,
            [
                'module' => $widgetModule,
                'type' => $widgetType,
                'code' => $widgetCode,
                'slot_id' => $slotId,
                'area' => $area,
                'sort_order' => max(0, (int)($data['sort_order'] ?? 0)),
            ],
            $editorArea
        );

        $response = [
            'success' => true,
            'message' => __('删除成功'),
            'layout_id' => $newLayoutId,
            'slot_id' => $slotId,
            'node_uid' => $nodeUid,
        ];

        if ($themeId > 0 && $slotId !== '') {
            $layoutType = (string)($data['layout_type'] ?? $this->request->getParam('layout_type', 'homepage'));
            $layoutOption = (string)($data['layout_option'] ?? $this->request->getParam('layout_option', 'default'));
            $originalHtml = $this->getOriginalSlotContent(
                $themeId,
                $pageType,
                $slotId,
                $area,
                $layoutType,
                $layoutOption,
                $layoutIdentity
            );
            $response['original_html'] = $originalHtml;
            $response['has_original'] = $originalHtml !== '';
        }

        return $response;
    }

    /**
     * 批量删除孤儿部件（找不到插槽的部件）
     * 路由: /backend/theme-editor/remove-orphan-widgets (POST)
     */
    public function postRemoveOrphanWidgets()
    {
        // 获取 JSON 请求体
        $bodyParams = $this->request->getBodyParams();
        
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            $data = ($decoded !== null && is_array($decoded)) ? $decoded : $this->request->getParams();
        } elseif (is_array($bodyParams) && !empty($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }
        
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $slotIds = \array_values(\array_filter(
            \array_map('strval', (array)($data['slot_ids'] ?? $this->request->getParam('slot_ids', []))),
            static fn(string $slotId): bool => $slotId !== '',
        ));
        $layoutIds = \array_values(\array_unique(\array_filter(
            \array_map(static fn(mixed $id): int => (int)$id, (array)($data['layout_ids'] ?? [])),
            static fn(int $id): bool => $id > 0,
        )));
        $pageType = (string)($data['page_type']
            ?? $this->request->getParam('page_type', $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME)));
        // 删除孤儿也是编辑操作，不允许客户端指定 published。
        $status = ThemeLayout::STATUS_DRAFT;
        
        if (!$themeId || ($slotIds === [] && $layoutIds === [])) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }
        
        try {
            $preferredContext = null;
            try {
                $preferredContext = $this->requireLayoutWriteContext(
                    $data,
                    $themeId > 0 ? $themeId : null,
                    $pageType,
                );
                $themeId = $preferredContext->themeId;
                $pageType = $preferredContext->layoutType;
            } catch (\Throwable) {
                $preferredContext = null;
            }

            $deletedCount = 0;
            if ($layoutIds !== []) {
                foreach ($layoutIds as $layoutId) {
                    if ($this->deleteOrphanWidgetByLayoutId(
                        $layoutId,
                        $themeId,
                        $pageType,
                        $slotIds,
                        $preferredContext,
                    )) {
                        $deletedCount++;
                    }
                }
            }

            // Legacy theme_layout slot-scan is not an authority after greenfield.
            if ($deletedCount <= 0 && $slotIds !== [] && $this->legacyThemeLayoutTableExists()) {
                $identity = $preferredContext !== null
                    ? $this->layoutIdentityFromEditorContext($preferredContext)
                    : $this->resolveVersionLayoutIdentity($data);
                foreach ($slotIds as $slotId) {
                    $existsBefore = $this->themeLayout->clearQuery()
                        ->where(ThemeLayout::schema_fields_THEME_ID, $themeId)
                        ->where(ThemeLayout::schema_fields_PAGE_TYPE, $pageType)
                        ->where(ThemeLayout::schema_fields_STATUS, $status)
                        ->where(ThemeLayout::schema_fields_SLOT_ID, $slotId)
                        ->where(ThemeLayout::schema_fields_LAYOUT_OPTION, $identity['layout_option'])
                        ->where(ThemeLayout::schema_fields_SCOPE, $identity['scope'])
                        ->where(ThemeLayout::schema_fields_LOCALE_CODE, $identity['locale_code'])
                        ->where(ThemeLayout::schema_fields_TARGET_TYPE, $identity['target_type'])
                        ->where(ThemeLayout::schema_fields_TARGET_ID, $identity['target_id'])
                        ->select()
                        ->fetchArray();

                    $this->themeLayout->clearQuery()
                        ->where(ThemeLayout::schema_fields_THEME_ID, $themeId)
                        ->where(ThemeLayout::schema_fields_PAGE_TYPE, $pageType)
                        ->where(ThemeLayout::schema_fields_STATUS, $status)
                        ->where(ThemeLayout::schema_fields_SLOT_ID, $slotId)
                        ->where(ThemeLayout::schema_fields_LAYOUT_OPTION, $identity['layout_option'])
                        ->where(ThemeLayout::schema_fields_SCOPE, $identity['scope'])
                        ->where(ThemeLayout::schema_fields_LOCALE_CODE, $identity['locale_code'])
                        ->where(ThemeLayout::schema_fields_TARGET_TYPE, $identity['target_type'])
                        ->where(ThemeLayout::schema_fields_TARGET_ID, $identity['target_id'])
                        ->delete()
                        ->fetch();

                    $deletedCount += \count($existsBefore);
                }
            }
            
            if ($deletedCount > 0) {
                $this->clearVersionPreviewCaches($themeId);
                return $this->fetchJson([
                    'success' => true,
                    'message' => __('已删除 %{count} 个孤儿部件', ['count' => $deletedCount]),
                    'deleted_count' => $deletedCount,
                ]);
            }

            return $this->fetchJson([
                'success' => false,
                'message' => __('未找到需要删除的孤儿部件（可能已被删除）'),
                'deleted_count' => 0,
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    private function deleteOrphanWidgetByLayoutId(
        int $layoutId,
        int $expectedThemeId,
        string $expectedPageType,
        array $allowedSlotIds,
        ?ThemeEditorContext $preferredContext,
    ): bool {
        if ($layoutId <= 0 || !$this->legacyThemeLayoutTableExists()) {
            return false;
        }
        $widget = clone $this->themeLayout;
        $widget->clearQuery()->clearData()->load($layoutId);
        if (!$widget->getLayoutId()) {
            return false;
        }
        if ((int)$widget->getData(ThemeLayout::schema_fields_THEME_ID) !== $expectedThemeId) {
            return false;
        }
        if ((string)$widget->getData(ThemeLayout::schema_fields_PAGE_TYPE) !== $expectedPageType) {
            return false;
        }
        $slotId = (string)$widget->getData(ThemeLayout::schema_fields_SLOT_ID);
        if ($allowedSlotIds !== [] && !\in_array($slotId, $allowedSlotIds, true)) {
            return false;
        }
        $this->assertDraftLayout($widget);

        $context = $preferredContext;
        if ($context !== null) {
            try {
                $this->assertLayoutBelongsToEditorContext($widget, $context);
            } catch (\Throwable) {
                $context = $this->editorContextFromLayoutRow($widget);
            }
        } else {
            $context = $this->editorContextFromLayoutRow($widget);
        }

        $nodeUid = $widget->getNodeUid();
        $deleted = false;
        $resolvedNodeUid = $this->resolveScopedNodeUidForRemoval($context, $layoutId, $nodeUid);
        if ($resolvedNodeUid !== '') {
            $deleted = $this->removeScopedLayoutNodeFromWorkspace($context, $resolvedNodeUid);
        }

        return $deleted;
    }

    private function editorContextFromLayoutRow(ThemeLayout $layout): ThemeEditorContext
    {
        $themeId = (int)$layout->getData(ThemeLayout::schema_fields_THEME_ID);
        /** @var ThemeLayoutScopeNormalizer $normalizer */
        $normalizer = ObjectManager::getInstance(ThemeLayoutScopeNormalizer::class);
        /** @var ScopeHierarchyInterface $scopes */
        $scopes = ObjectManager::getInstance(ScopeHierarchyInterface::class);
        /** @var ScopeIdentityCatalogInterface $catalog */
        $catalog = ObjectManager::getInstance(ScopeIdentityCatalogInterface::class);

        $decoded = $normalizer->decodeStorageScope((string)$layout->getData(ThemeLayout::schema_fields_SCOPE));
        $identity = $scopes->fromStorageScope($decoded['storage_scope'], true) ?? ScopeIdentity::global();
        $authoritative = $catalog->authoritativeIdentity($identity);
        $scopeContext = $scopes->contextFromClaims($authoritative->toArray(), $authoritative);
        $locale = \trim((string)$layout->getData(ThemeLayout::schema_fields_LOCALE_CODE));

        return new ThemeEditorContext(
            scope: $scopeContext,
            area: PreviewContextService::AREA_FRONTEND,
            resourceType: ThemeEditorContext::RESOURCE_LAYOUT,
            themeId: $themeId,
            layoutType: (string)$layout->getData(ThemeLayout::schema_fields_PAGE_TYPE),
            layoutOption: (string)($layout->getData(ThemeLayout::schema_fields_LAYOUT_OPTION) ?: 'default'),
            locale: $locale !== '' ? $locale : 'default',
            targetType: (string)($layout->getData(ThemeLayout::schema_fields_TARGET_TYPE) ?: ThemeVirtualLayout::TARGET_GLOBAL),
            targetId: (int)$layout->getData(ThemeLayout::schema_fields_TARGET_ID),
        );
    }

    /**
     * 移动部件 (Query)
     */
    public function postMoveWidget()
    {
        $data = $this->getEditorJsonPayload();
        $nodeUid = \strtolower(\trim((string)($data['node_uid'] ?? '')));
        $layoutId = (int)($data['layout_id'] ?? 0);
        $newArea = $data['area'] ?? null;
        $sortOrder = (int)($data['sort_order'] ?? 0);

        if ($nodeUid === '' && $layoutId > 0) {
            $layout = clone $this->themeLayout;
            $layout->clearData()->clearQuery()->load($layoutId);
            $nodeUid = \strtolower(\trim($layout->getNodeUid()));
        }

        if (($nodeUid === '' || \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) || !$newArea) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        try {
            $context = $this->requireLayoutWriteContext($data);
            /** @var ThemeScopedLayoutWriteService $layoutWriter */
            $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
            $saved = $layoutWriter->moveWidget(
                $context,
                $nodeUid,
                (string)$newArea,
                $sortOrder,
                'backend-user:' . (string)($this->session->getUserId() ?? 0),
                (string)($this->session->getUsername() ?? ''),
            );

            return $this->fetchJson([
                'success' => true,
                'message' => __('移动成功'),
                'data' => [
                    'nodes' => [[
                        'node_uid' => $saved['node_uid'],
                        'area' => (string)$newArea,
                        'sort_order' => $sortOrder,
                    ]],
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 更新排序 (Query)
     */
    public function postUpdateSort()
    {
        // 尝试从 JSON body 获取参数
        $bodyParams = $this->request->getBodyParams();
        $body = is_array($bodyParams) ? $bodyParams : (is_string($bodyParams) ? json_decode($bodyParams, true) : null);
        $body = is_array($body) ? $body : $this->getEditorJsonPayload();
        $sortData = $this->normalizeEditorSortDataPayload($body['sort_data'] ?? $this->request->getParam('sort_data', []));

        if ($sortData === []) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('排序数据为空'),
            ]);
        }

        try {
            $context = $this->requireLayoutWriteContext($body);
            /** @var ThemeScopedLayoutWriteService $layoutWriter */
            $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
            /** @var ThemeScopedWorkspaceInterface $workspace */
            $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            $layoutContext = $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
            $state = $workspace->load($layoutContext, true);
            $draftNodes = \is_array($state['draft_payload']['nodes'] ?? null) ? $state['draft_payload']['nodes'] : [];
            $sortByNodeUid = $layoutWriter->resolveSortDataToNodeUids($sortData, $draftNodes);
            if ($sortByNodeUid === []) {
                throw new \RuntimeException((string)__('部件不存在'));
            }
            $saved = $layoutWriter->updateSortOrders(
                $context,
                $sortByNodeUid,
                'backend-user:' . (string)($this->session->getUserId() ?? 0),
                (string)($this->session->getUsername() ?? ''),
            );
            $nodes = $saved['nodes'];

            return $this->fetchJson([
                'success' => true,
                'message' => __('排序已更新'),
                'data' => ['nodes' => $nodes],
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 交换两个部件的排序 (Query)
     */
    public function postSwapWidgetOrder()
    {
        // 尝试从 JSON body 获取参数
        $bodyParams = $this->request->getBodyParams();
        $body = is_array($bodyParams) ? $bodyParams : (is_string($bodyParams) ? json_decode($bodyParams, true) : null);
        $body = is_array($body) ? $body : $this->getEditorJsonPayload();
        $themeId = (int)($body['theme_id'] ?? $this->request->getParam('theme_id'));
        $rawKey1 = (string)($body['node_uid_1'] ?? $body['layout_id_1'] ?? $this->request->getParam('node_uid_1', $this->request->getParam('layout_id_1', '')));
        $rawKey2 = (string)($body['node_uid_2'] ?? $body['layout_id_2'] ?? $this->request->getParam('node_uid_2', $this->request->getParam('layout_id_2', '')));

        if (\trim($rawKey1) === '' || \trim($rawKey2) === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        try {
            $context = $this->requireLayoutWriteContext($body, $themeId > 0 ? $themeId : null);
            /** @var ThemeScopedLayoutWriteService $layoutWriter */
            $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
            /** @var ThemeScopedWorkspaceInterface $workspace */
            $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            $layoutContext = $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
            $state = $workspace->load($layoutContext, true);
            $draftNodes = \is_array($state['draft_payload']['nodes'] ?? null) ? $state['draft_payload']['nodes'] : [];
            $nodeUid1 = $this->resolveSortKeyToNodeUid($rawKey1, $draftNodes, $layoutWriter);
            $nodeUid2 = $this->resolveSortKeyToNodeUid($rawKey2, $draftNodes, $layoutWriter);
            if ($nodeUid1 === '' || $nodeUid2 === '') {
                throw new \RuntimeException((string)__('部件不存在'));
            }
            $saved = $layoutWriter->swapWidgetOrder(
                $context,
                $nodeUid1,
                $nodeUid2,
                'backend-user:' . (string)($this->session->getUserId() ?? 0),
                (string)($this->session->getUsername() ?? ''),
            );

            return $this->fetchJson([
                'success' => true,
                'message' => __('位置已交换'),
                'data' => [
                    'nodes' => $saved['nodes'],
                    'node_uid_1' => $nodeUid1,
                    'node_uid_2' => $nodeUid2,
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 保存完整布局 (Query)
     */
    public function postSaveLayout()
    {
        $data = $this->getEditorJsonPayload();
        $themeId = (int)($data['theme_id'] ?? 0);
        $pageType = (string)($data['page_type'] ?? ThemeLayout::PAGE_TYPE_HOME);
        $layoutData = $data['layout_data'] ?? [];

        if (!$themeId) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => __('请选择主题'),
            ]), 'save_layout');
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $saved = ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeScopedEditorSaveService::class)
                ->saveLayout($context, $layoutData, $data,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''));

            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => true,
                'message' => __('布局已保存'),
                'data' => ['scoped_workspace' => $saved, 'workspace' => $saved,
                    'content_revision' => $saved['content_revision'] ?? null,
                    'theme_version_id' => $saved['theme_version_id'] ?? null],
            ]), 'save_layout');
        } catch (\Exception $e) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]), 'save_layout');
        }
    }

    /**
     * 获取部件位置信息 (Query)
     */
    public function getPlacementInfo()
    {
        $widgetModule = $this->request->getParam('widget_module');
        $widgetCode = $this->request->getParam('widget_code');

        if (!$widgetModule || !$widgetCode) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('参数不完整'),
            ]);
        }

        $info = $this->positionResolver->getPlacementInfo($widgetModule, $widgetCode);

        return $this->fetchJson([
            'success' => true,
            'data' => $info,
        ]);
    }

    /**
     * 页头/页脚全局 chrome 继承态。
     * 路由: GET/POST theme/backend/theme-editor/chrome-mode
     */
    public function getChromeMode()
    {
        return $this->respondChromeMode();
    }

    public function postChromeMode()
    {
        return $this->respondChromeMode();
    }

    private function respondChromeMode()
    {
        try {
            $data = $this->getEditorJsonPayload();
            if ($data === []) {
                $data = $this->request->getParams();
            }
            $context = $this->requireLayoutWriteContext($data);
            /** @var SharedChromeService $chrome */
            $chrome = ObjectManager::getInstance(SharedChromeService::class);
            $modes = $chrome->resolveModes($context);

            $scopeVersion = null;
            try {
                /** @var \Weline\Theme\Service\ThemeScopeVersionService $scopeVersions */
                $scopeVersions = ObjectManager::getInstance(
                    \Weline\Theme\Service\ThemeScopeVersionService::class,
                );
                $themeId = (int)$context->themeId;
                $scope = (string)$context->scope->storageScope;
                $current = $scopeVersions->getCurrent($themeId, $scope);
                $published = $scopeVersions->getPublished($themeId, $scope);
                $scopeVersion = [
                    'theme_id' => $themeId,
                    'scope' => $scope,
                    'current_theme_version_id' => $current instanceof \Weline\Theme\Model\ThemeScopeVersion
                        ? $current->getVersionId()
                        : null,
                    'published_theme_version_id' => $published instanceof \Weline\Theme\Model\ThemeScopeVersion
                        ? $published->getVersionId()
                        : null,
                    'detach_removed' => true,
                    'chrome_authority' => 'theme_scope_version',
                ];
            } catch (\Throwable) {
                $scopeVersion = [
                    'detach_removed' => true,
                    'chrome_authority' => 'theme_scope_version',
                ];
            }

            $themeVersionId = $scopeVersion['current_theme_version_id'] ?? null;

            return $this->fetchJson([
                'success' => true,
                'data' => $modes + [
                    'theme_scope_version' => $scopeVersion,
                    'theme_version_id' => $themeVersionId,
                    'published_theme_version_id' => $scopeVersion['published_theme_version_id'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 本布局独立页头/页脚（已移除）。
     * 路由: POST theme/backend/theme-editor/detach-chrome
     * Fail-closed via SharedChromeService::detach → shared_chrome_detach_removed.
     */
    public function postDetachChrome()
    {
        try {
            $data = $this->getEditorJsonPayload();
            if ($this->isProductLayoutEditorMode((string)($data['page_type'] ?? $data['layout_type'] ?? ''))) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => (string)__('产品布局模式不可编辑页头/页脚'),
                    'status' => 'product_layout_chrome_editing_forbidden',
                ]);
            }
            $context = $this->requireLayoutWriteContext($data);
            $areas = isset($data['areas']) && \is_array($data['areas']) ? $data['areas'] : null;
            /** @var SharedChromeService $chrome */
            $chrome = ObjectManager::getInstance(SharedChromeService::class);
            $chrome->detach(
                $context,
                $areas,
                'backend-user:' . (string)($this->session->getUserId() ?? 0),
                (string)($this->session->getUsername() ?? ''),
            );

            // Unreachable: detach always throws shared_chrome_detach_removed.
            return $this->fetchJson([
                'success' => false,
                'message' => (string)__('本布局独立页头/页脚已移除；头尾仅跟随主题范围版本'),
                'status' => 'shared_chrome_detach_removed',
            ]);
        } catch (\Throwable $e) {
            $code = \trim($e->getMessage());
            $status = $code === 'shared_chrome_detach_removed'
                ? 'shared_chrome_detach_removed'
                : ($code !== '' ? $code : 'shared_chrome_detach_failed');

            return $this->fetchJson([
                'success' => false,
                'message' => $status === 'shared_chrome_detach_removed'
                    ? (string)__('本布局独立页头/页脚已移除；头尾仅跟随主题范围版本')
                    : $e->getMessage(),
                'status' => $status,
            ]);
        }
    }

    /**
     * 恢复跟随全局页头/页脚。
     * 路由: POST theme/backend/theme-editor/restore-chrome
     * 可选：all_non_carrier=1 清空同 identity 下全部非载体布局的本地 chrome。
     */
    public function postRestoreChrome()
    {
        try {
            $data = $this->getEditorJsonPayload();
            $context = $this->requireLayoutWriteContext($data);
            $areas = isset($data['areas']) && \is_array($data['areas']) ? $data['areas'] : null;
            /** @var SharedChromeService $chrome */
            $chrome = ObjectManager::getInstance(SharedChromeService::class);
            $actorId = 'backend-user:' . (string)($this->session->getUserId() ?? 0);
            $actorName = (string)($this->session->getUsername() ?? '');
            $allNonCarrier = !empty($data['all_non_carrier'])
                || !empty($data['restore_all'])
                || (string)($data['scope'] ?? '') === 'all_non_carrier';
            $result = $allNonCarrier
                ? $chrome->restoreNonCarrierLayouts($context, null, $areas, $actorId, $actorName)
                : $chrome->restore($context, $areas, $actorId, $actorName);

            return $this->fetchJson([
                'success' => true,
                'message' => $allNonCarrier
                    ? __('已恢复全部布局跟随全局页头/页脚')
                    : __('已恢复跟随全局页头/页脚'),
                'data' => $result,
                'scoped_workspace' => $result['workspace'] ?? null,
            ]);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    public function postPublish()
    {
        $data = $this->getEditorJsonPayload();
        $themeId = (int)($data['theme_id'] ?? 0);
        $pageType = isset($data['page_type']) ? (string)$data['page_type'] : null;

        if (!$themeId) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => __('请选择主题'),
            ]), 'publish_layout');
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $opts = [
                'create_version' => $data['create_version'] ?? false,
                'version_name' => $data['version_name'] ?? '',
                'version_id' => isset($data['version_id']) ? (int)$data['version_id'] : 0,
                'reason' => 'theme_editor_compat_publish',
            ];
            // 发布只有 SSE 一种形态（用户口径 2026-11-02）。
            $this->streamStandardLayoutPublish(
                $context,
                $opts,
                null,
                static function (array $result, array $finalizeMeta): array {
                    return [
                        'message' => (string)__('主题已发布'),
                        'code' => 'theme_standard_publish_ok',
                        'data' => \array_merge(
                            \is_array($result['data'] ?? null) ? $result['data'] : [],
                            ['finalize' => $finalizeMeta],
                        ),
                    ];
                },
            );

            return;
        } catch (\Exception $e) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]), 'publish_layout');
        }
    }

    /**
     * 撤销草稿 (Query) - 放弃所有未发布的修改
     */
    /**
     * 渲染单个部件 (Query) - 用于实时预览
     * 
     * 支持两种调用方式：
     * 1. 通过 widget_module + widget_code 查找部件定义并渲染
     * 2. 通过 node_uid 从 scoped 草稿取已保存配置并渲染（绿field；不再按数字 layout_id 查表）
     */
    public function postRenderWidget()
    {
        // 获取请求参数
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $data = $this->request->getParams();
            }
        } elseif (is_array($bodyParams) && !empty($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $widgetModule = $data['widget_module'] ?? '';
        $widgetCode = $data['widget_code'] ?? '';
        $config = $data['config'] ?? [];
        $area = (string)($data['area'] ?? $data['editor_area'] ?? $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND));
        $area = $area === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;

        // Greenfield: resolve from scoped draft by node_uid; module/code params remain as fallback for library preview.
        $nodeUid = $this->resolveNodeUidFromEditorRequest($data);
        if ($nodeUid !== '') {
            try {
                $resolved = $this->resolveScopedDraftNode($data, $nodeUid);
                $node = $resolved['node'];
                $widgetModule = (string)($node['widget_module'] ?? $widgetModule);
                $widgetCode = (string)($node['widget_code'] ?? $widgetCode);
                $layoutArea = (string)($node['area'] ?? '');
                if ($layoutArea === PreviewContextService::AREA_BACKEND) {
                    $area = PreviewContextService::AREA_BACKEND;
                }
                $savedConfig = \is_array($node['config'] ?? null) ? $node['config'] : [];
                $config = array_merge($savedConfig, \is_array($config) ? $config : []);
            } catch (\Throwable) {
                // Fall through to module/code params (library/preview without a draft node).
            }
        }

        if (!$widgetModule || !$widgetCode) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少部件模块或代码'),
            ]);
        }

        $eventData = [
            'data' => [
                'operation' => 'preview',
                'params' => [
                    'widget_module' => $widgetModule,
                    'widget_code' => $widgetCode,
                    'config' => $config,
                    'area' => $area,
                ],
            ],
        ];
        $this->getEventManager()->dispatch('Weline_Widget::query', $eventData);
        $html = $eventData['data']['result'] ?? '';
        $err = $eventData['data']['error'] ?? null;
        if ($err !== null && $err !== '') {
            return $this->fetchJson([
                'success' => false,
                'message' => $err,
            ]);
        }
        $widgetMeta = $this->findWidgetMetaByModuleAndCode($widgetModule, $widgetCode, $area);
        return $this->fetchJson([
            'success' => true,
            'html' => is_string($html) ? $html : '',
            'widget' => [
                'code' => $widgetCode,
                'module' => $widgetModule,
                'name' => $widgetMeta['name'] ?? $widgetCode,
                'slot' => $widgetMeta['slot'] ?? null,
                'is_container' => $widgetMeta['is_container'] ?? false,
            ],
        ]);
    }

    /**
     * 获取部件默认预览 (GET) - 用于拖拽时的预览
     */
    public function getWidgetPreview()
    {
        $widgetModule = $this->request->getParam('widget_module', '');
        $widgetCode = $this->request->getParam('widget_code', '');
        $area = (string)$this->request->getParam('area', $this->request->getParam('editor_area', PreviewContextService::AREA_FRONTEND));
        $area = $area === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;

        if (!$widgetModule || !$widgetCode) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少部件参数'),
            ]);
        }

        $widgetMeta = $this->findWidgetMetaByModuleAndCode($widgetModule, $widgetCode, $area);
        if (!$widgetMeta) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('部件不存在'),
            ]);
        }

        $eventData = [
            'data' => [
                'operation' => 'preview',
                'params' => [
                    'widget_module' => $widgetModule,
                    'widget_code' => $widgetCode,
                    'config' => [],
                    'area' => $area,
                ],
            ],
        ];
        $this->getEventManager()->dispatch('Weline_Widget::query', $eventData);
        $html = $eventData['data']['result'] ?? '';
        $err = $eventData['data']['error'] ?? null;
        $html = is_string($html) ? trim($html) : '';
        if ($html === ''
            || str_contains($html, 'widget-preview-placeholder')
            || str_contains($html, 'widget-preview-error')
            || ($err !== null && $err !== '')
        ) {
            $theme = $this->resolveEditorThemeFromRequest();
            $html = $this->buildWidgetPreviewHtml($widgetMeta, $theme, $area);
        }

        return $this->fetchJson([
            'success' => true,
            'html' => $html !== '' ? $html : '<div class="widget-preview-placeholder">' . htmlspecialchars((string)($widgetMeta['name'] ?? $widgetCode ?? '')) . '</div>',
            'widget' => $widgetMeta,
        ]);
    }

    /**
     * 获取已安装语言列表（含 SVG 国旗）
     *
     * 通过 Weline_I18n 公共 LocaleCatalog 契约获取。
     *
     * @return array JSON 响应 { success, locales: [ { code, name, flag }, ... ] }
     */
    public function getInstalledLocales()
    {
        try {
            $locales = $this->getInstalledLocalesPayload();
        } catch (\Throwable $throwable) {
            return $this->fetchJson([
                'success' => false,
                'message' => $throwable->getMessage(),
                'locales' => [],
            ]);
        }

        return $this->fetchJson([
            'success' => true,
            'locales' => $locales,
            'website_id' => $this->resolveEditorWebsiteId(),
        ]);
    }

    /**
     * 批量读取部件某一字段在各已安装语言下的译文（草稿优先，已发布回退）。
     */
    public function getWidgetFieldI18n()
    {
        return $this->fetchJson($this->getWidgetFieldI18nPayload());
    }

    /** @return array<string,mixed> */
    public function getWidgetFieldI18nPayload(): array
    {
        $requestData = $this->getEditorJsonPayload();
        $fieldKey = trim((string)($requestData['field'] ?? $this->request->getParam('field', '')));
        $nodeUid = $this->resolveNodeUidFromEditorRequest($requestData);
        if ($nodeUid === '' || $fieldKey === '') {
            return [
                'success' => false,
                'message' => __('缺少布局节点 UID 或字段'),
            ];
        }

        try {
            $resolved = $this->resolveScopedDraftNode($requestData, $nodeUid);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('部件不存在'),
            ];
        }

        $node = $resolved['node'];
        $widgetModule = (string)($node['widget_module'] ?? '');
        $widgetCode = (string)($node['widget_code'] ?? '');
        $widgetType = (string)($node['widget_type'] ?? '');
        $slotArea = (string)($node['area'] ?? ThemeLayout::AREA_CONTENT);
        $area = $this->normalizeThemeConfigArea($slotArea);
        $params = $this->getWidgetParamDefinitions($widgetModule, $widgetCode, $area, $widgetType);
        if ($params === []) {
            return [
                'success' => false,
                'message' => __('该部件没有配置项'),
            ];
        }

        $baseConfig = $this->ensureScopedNodeI18nInstance($node, $nodeUid);
        $identify = $this->resolveThemeConfigIdentifyForScopedNode(
            $widgetModule,
            $widgetType,
            $widgetCode,
            $area,
            $baseConfig,
        );

        $sourceConfig = $this->composeScopedNodeConfigForLocale(
            $resolved,
            $params,
            $identify,
            $slotArea,
            $area,
            $baseConfig,
            null,
        );
        $sourceValue = $this->readConfigPathValue($sourceConfig, $fieldKey);

        $translations = [];
        foreach ($this->getInstalledLocalesPayload() as $localeRow) {
            if (!is_array($localeRow)) {
                continue;
            }
            $locale = trim((string)($localeRow['code'] ?? ''));
            if ($locale === '') {
                continue;
            }
            $localeConfig = $this->composeScopedNodeConfigForLocale(
                $resolved,
                $params,
                $identify,
                $slotArea,
                $area,
                $baseConfig,
                $locale,
            );
            $translations[$locale] = $this->readConfigPathValue($localeConfig, $fieldKey);
        }

        return [
            'success' => true,
            'data' => [
                'layout_id' => 0,
                'node_uid' => $nodeUid,
                'field' => $fieldKey,
                'source_value' => $sourceValue,
                'translations' => $translations,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $baseConfig
     * @return array<string,mixed>
     */
    private function composeWidgetConfigForLocale(
        ThemeLayout $widgetLayout,
        array $params,
        string $identify,
        string $slotArea,
        string $area,
        array $baseConfig,
        ?string $locale,
    ): array {
        $config = $baseConfig;
        if ($locale !== null && $locale !== '') {
            $config = $this->mergeTranslatedPathsForLayout($config, $params, $identify, $locale, $slotArea, $area);
        }

        $editorPayload = $this->overlayEditorContextTranslationLocale(
            $this->getEditorJsonPayload(),
            $locale,
        );
        if (!array_key_exists('editor_context', $editorPayload)) {
            return $this->materializeWidgetConfigPaths($config, []);
        }

        try {
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $typedContext = $this->editorContextFromInput(
                $editorPayload,
                $locale === null || $locale === ''
                    ? ThemeEditorContext::RESOURCE_LAYOUT
                    : ThemeEditorContext::RESOURCE_I18N,
            );
            $this->assertRawLayoutContextMatches($editorPayload, $typedContext);
            $this->assertLayoutBelongsToEditorContext($widgetLayout, $typedContext);
            /** @var ThemeScopedWorkspaceInterface $scopedWorkspace */
            $scopedWorkspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            $scopedState = $scopedWorkspace->load($typedContext, true);
            $draftPayload = is_array($scopedState['draft_payload'] ?? null)
                ? $scopedState['draft_payload']
                : [];
            $nodeUid = strtolower((string)$widgetLayout->getNodeUid());
            $draftConfig = ($locale === null || $locale === '')
                ? ($draftPayload['nodes'][$nodeUid]['config'] ?? null)
                : ($draftPayload['translations'][$nodeUid] ?? null);
            if (is_array($draftConfig)) {
                $config = ($locale === null || $locale === '')
                    ? $draftConfig
                    : $this->materializeWidgetConfigPaths($draftConfig, $config);
            }
        } catch (\Throwable) {
            // Keep published/base merge when draft workspace is unavailable.
        }

        return $this->materializeWidgetConfigPaths($config, []);
    }

    /** @param array<string,mixed> $config */
    private function readConfigPathScalar(array $config, string $path): string
    {
        $value = $this->readConfigPathValue($config, $path);
        if (is_string($value) || is_numeric($value) || is_bool($value)) {
            return (string)$value;
        }

        return '';
    }

    /**
     * Read a config path for i18n fill-back. Keeps typed file-image arrays intact
     * (scalar-only readers used to drop media overlays to empty string).
     *
     * @param array<string,mixed> $config
     */
    private function readConfigPathValue(array $config, string $path): mixed
    {
        if ($path !== '' && array_key_exists($path, $config)) {
            return $config[$path];
        }

        $cursor = $config;
        foreach (explode('.', $path) as $segment) {
            if ($segment === '' || !is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return '';
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function overlayEditorContextTranslationLocale(array $payload, ?string $locale): array
    {
        $locale = is_string($locale) ? trim($locale) : '';
        if ($locale === '' || !array_key_exists('editor_context', $payload)) {
            return $payload;
        }

        $raw = $payload['editor_context'];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($raw)) {
            return $payload;
        }

        $raw['locale'] = $locale;
        $raw['resource_type'] = ThemeEditorContext::RESOURCE_I18N;
        $payload['editor_context'] = $raw;

        return $payload;
    }

    private function widgetConfigWantsPreviewHtml(): bool
    {
        $requestData = $this->getEditorJsonPayload();
        $raw = $requestData['with_preview'] ?? $this->request->getParam('with_preview', null);
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            return ((int)$raw) === 1;
        }
        $normalized = strtolower(trim((string)$raw));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * 获取部件配置信息 (GET)
     * 
     * 支持多语言：传递 locale 参数获取特定语言的配置值
     * 
     * @return array JSON响应
     */
    public function getWidgetConfig()
    {
        $requestData = $this->getEditorJsonPayload();
        $locale = $requestData['locale'] ?? $this->request->getParam('locale', null);
        $locale = is_string($locale) ? trim($locale) : $locale;
        if ($locale === '') {
            $locale = null;
        }

        $nodeUid = $this->resolveNodeUidFromEditorRequest($requestData);
        if ($nodeUid === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少布局节点 UID'),
            ]);
        }

        try {
            $resolved = $this->resolveScopedDraftNode($requestData, $nodeUid);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('部件不存在'),
            ]);
        }

        $node = $resolved['node'];
        $widgetModule = (string)($node['widget_module'] ?? '');
        $widgetCode = (string)($node['widget_code'] ?? '');
        $widgetType = (string)($node['widget_type'] ?? '');
        $slotArea = (string)($node['area'] ?? ThemeLayout::AREA_CONTENT);
        $area = $this->normalizeThemeConfigArea($slotArea);

        $params = $this->getWidgetParamDefinitions($widgetModule, $widgetCode, $area, $widgetType);
        $config = $this->ensureScopedNodeI18nInstance($node, $nodeUid);
        // 无 @param 是合法空态（如 category-filters），不得 success=false：
        // BinQuery / editorRequest 会当业务失败抛错，手风琴误显「加载配置失败」。
        if ($params === []) {
            return $this->fetchJson([
                'success' => true,
                'data' => [
                    'layout_id' => 0,
                    'node_uid' => $nodeUid,
                    'widget_module' => $widgetModule,
                    'widget_type' => $widgetType,
                    'widget_code' => $widgetCode,
                    'params' => [],
                    'config' => is_array($config) ? $config : [],
                    'locale' => $locale,
                    'preview_html' => null,
                    'has_params' => false,
                ],
                'preview_html' => null,
                'message' => __('该部件没有配置项'),
            ]);
        }

        $identify = $this->resolveThemeConfigIdentifyForScopedNode(
            $widgetModule,
            $widgetType,
            $widgetCode,
            $area,
            $config,
        );

        if ($locale !== null) {
            $config = $this->mergeTranslatedPathsForLayout($config, $params, $identify, $locale, $slotArea, $area);
        }

        $config = $this->composeScopedNodeConfigForLocale(
            $resolved,
            $params,
            $identify,
            $slotArea,
            $area,
            $config,
            $locale,
        );
        $config = $this->materializeWidgetConfigPaths($config, []);
        if ($widgetCode === 'policy-document' && \is_array($config)) {
            $config = \Weline\Theme\Helper\PolicyDocumentDefaults::hydrateParams($config);
        }
        $mediaPreviewUrls = $this->resolveTransientMediaPreviewUrls(
            is_array($config) ? $config : [],
        );

        // 打开配置不渲预览（单部件预览可达数十秒，会堵住「点部件」）。
        // 自动保存后的画布回填显式带 with_preview=1，只在这一次渲染 preview_html。
        $previewHtml = $this->widgetConfigWantsPreviewHtml()
            ? $this->tryBuildPreviewHtmlForWidget(
                [
                    'node_uid' => $nodeUid,
                    'widget_module' => $widgetModule,
                    'widget_code' => $widgetCode,
                    'widget_type' => $widgetType,
                    'area' => $slotArea,
                    'slot_id' => $node['slot_id'] ?? null,
                    'config' => is_array($config) ? $config : [],
                ],
                is_array($config) ? $config : [],
                is_string($locale) ? $locale : null,
            )
            : null;

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'layout_id' => 0,
                'node_uid' => $nodeUid,
                'widget_module' => $widgetModule,
                'widget_type' => $widgetType,
                'widget_code' => $widgetCode,
                'params' => $params,
                'config' => $config,
                'media_preview_urls' => $mediaPreviewUrls,
                'locale' => $locale,
                'preview_html' => $previewHtml,
                'has_params' => true,
            ],
            'preview_html' => $previewHtml,
        ]);
    }

    /**
     * Transient editor thumbnails for typed file-image nodes (never persist into config).
     *
     * @param array<string,mixed> $config
     * @return array<string,string> asset_id => preview URL
     */
    private function resolveTransientMediaPreviewUrls(array $config): array
    {
        $resolver = null;
        try {
            if (interface_exists(\Weline\Widget\Api\Param\FileImagePreviewResolverInterface::class)) {
                $resolver = ObjectManager::getInstance(
                    \Weline\Widget\Api\Param\FileImagePreviewResolverInterface::class,
                );
            }
        } catch (\Throwable) {
            $resolver = null;
        }
        if (!$resolver instanceof \Weline\Widget\Api\Param\FileImagePreviewResolverInterface) {
            return [];
        }

        $urls = [];
        $walk = static function (mixed $value) use (&$walk, &$urls, $resolver): void {
            if (!is_array($value)) {
                return;
            }
            if (($value['type'] ?? null) === 'file-image' && is_array($value['usage'] ?? null)) {
                $assetId = trim((string)($value['usage']['asset_id'] ?? ''));
                if ($assetId === '' || array_key_exists($assetId, $urls)) {
                    return;
                }
                try {
                    $url = trim((string)$resolver->resolvePreviewUrl($value));
                } catch (\Throwable) {
                    $url = '';
                }
                if ($url !== '') {
                    $urls[$assetId] = $url;
                }

                return;
            }
            foreach ($value as $child) {
                $walk($child);
            }
        };
        $walk($config);

        return $urls;
    }

    /**
     * Resolve transient editor preview URLs for typed file-image nodes (i18n fill-back).
     * Preview URLs must never be persisted into widget config.
     */
    public function postResolveFileImagePreviews()
    {
        $payload = $this->getEditorJsonPayload();
        $nodes = $payload['nodes'] ?? [];
        if (!is_array($nodes)) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('无效的图片节点'),
            ]);
        }

        $resolver = null;
        try {
            if (interface_exists(\Weline\Widget\Api\Param\FileImagePreviewResolverInterface::class)) {
                $resolver = ObjectManager::getInstance(
                    \Weline\Widget\Api\Param\FileImagePreviewResolverInterface::class,
                );
            }
        } catch (\Throwable) {
            $resolver = null;
        }

        $urls = [];
        foreach ($nodes as $index => $raw) {
            $node = $raw;
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                $node = is_array($decoded) ? $decoded : null;
            }
            if (!is_array($node) || ($node['type'] ?? null) !== 'file-image' || !is_array($node['usage'] ?? null)) {
                continue;
            }
            $assetId = trim((string)($node['usage']['asset_id'] ?? ''));
            $key = $assetId !== '' ? $assetId : (string)$index;
            if ($assetId !== '' && array_key_exists($assetId, $urls)) {
                continue;
            }
            $url = '';
            if ($resolver instanceof \Weline\Widget\Api\Param\FileImagePreviewResolverInterface) {
                try {
                    $url = trim((string)$resolver->resolvePreviewUrl($node));
                } catch (\Throwable) {
                    $url = '';
                }
            }
            if ($url !== '') {
                // Keep resolver paths as-is (usually same-origin `/pub/media/...`).
                // Do not prefix BinQuery origin — that would bake `/api/framework/query-bin`
                // into browser thumbnail URLs.
                $urls[$key] = $url;
            }
        }

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'urls' => $urls,
            ],
        ]);
    }
    
    /**
     * 保存部件配置 (POST)
     * 
     * 支持多语言：传递 locale 参数保存特定语言的配置值
     * 
     * @return array JSON响应
     */
    public function getLayoutOptions()
    {
        return $this->fetchJson($this->getLayoutOptionsPayload());
    }

    public function getLayoutOptionsPayload(): array
    {
        try {
            $requestData = $this->getEditorJsonPayload();
            $typedContext = null;
            if (array_key_exists('editor_context', $requestData)) {
                /** @var ThemeEditorContextFactory $factory */
                $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
                $typedContext = $this->editorContextFromInput($requestData, ThemeEditorContext::RESOURCE_LAYOUT);
            }
            $editorArea = $this->resolveRequestedEditorArea(PreviewContextService::AREA_FRONTEND);
            $layoutType = $this->normalizeLayoutType((string)$this->request->getParam(
                'layout_type',
                $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME)
            ));
            $requestedLayoutOption = (string)$this->request->getParam('layout_option', '');
            $scope = (string)$this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE);
            if ($typedContext instanceof ThemeEditorContext) {
                $editorArea = $typedContext->area;
                $layoutType = $typedContext->layoutType;
                $requestedLayoutOption = $typedContext->layoutOption;
                $scope = $this->legacyScopeForEditorContext($typedContext);
            }
            $theme = $this->resolveEditorRequestTheme(
                $editorArea,
                $typedContext instanceof ThemeEditorContext ? $typedContext->themeId : 0,
            );
            $layoutOptionsByType = $this->getEditorLayoutOptionsByType($theme, $editorArea);
            $layoutOption = $this->resolveSelectedLayoutOption(
                $theme,
                $editorArea,
                $layoutType,
                $layoutOptionsByType,
                $requestedLayoutOption,
                $scope
            );

            return [
                'success' => true,
                'data' => [
                    'theme_id' => (int)$theme->getId(),
                    'area' => $editorArea,
                    'scope' => $scope,
                    'layout_type' => $layoutType,
                    'layout_option' => $layoutOption,
                    'layout_options_by_type' => $this->compactEditorLayoutOptions($layoutOptionsByType),
                ],
            ];
        } catch (ResponseTerminateException $e) {
            // query-bin / fetchJson 终止不可吞成「Response terminate with status 200」业务失败
            throw $e;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    public function saveLayoutSelectionPayload(): array
    {
        try {
            $payload = $this->getEditorJsonPayload();
            $typedContext = $this->requireLayoutWriteContext($payload);
            $editorArea = $this->getPreviewContextService()->normalizeArea(
                (string)($payload['editor_area'] ?? $payload['preview_area'] ?? PreviewContextService::AREA_FRONTEND),
                PreviewContextService::AREA_FRONTEND
            );
            $layoutType = $this->normalizeLayoutType((string)(
                $payload['layout_type']
                ?? $payload['page_type']
                ?? $this->request->getParam('layout_type', ThemeLayout::PAGE_TYPE_HOME)
            ));
            $layoutOption = $this->normalizeLayoutOption((string)($payload['layout_option'] ?? 'default'));
            $scope = (string)($payload['scope'] ?? $this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE));
            $editorArea = $typedContext->area;
            $layoutType = $typedContext->layoutType;
            $layoutOption = $typedContext->layoutOption;
            $scope = $this->legacyScopeForEditorContext($typedContext);
            $theme = $this->resolveEditorRequestTheme(
                $editorArea,
                $typedContext instanceof ThemeEditorContext
                    ? $typedContext->themeId
                    : (int)($payload['theme_id'] ?? 0),
            );
            $layoutOptionsByType = $this->getEditorLayoutOptionsByType($theme, $editorArea);

            if (!$this->editorLayoutOptionExists($layoutOptionsByType, $layoutType, $layoutOption)) {
                throw new \RuntimeException((string)__('Selected layout option is unavailable.'));
            }

            $saved = ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeScopedEditorSaveService::class)
                ->saveSelection($typedContext, $layoutOption, $payload,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''));
            $effectiveScope = $scope;

            return [
                'success' => true,
                'message' => __('Layout option draft saved.'),
                'data' => [
                    'theme_id' => (int)$theme->getId(),
                    'area' => $editorArea,
                    'scope' => $scope,
                    'effective_scope' => $effectiveScope,
                    'workspace' => $saved,
                    'content_revision' => $saved['content_revision'] ?? null,
                    'theme_version_id' => $saved['theme_version_id'] ?? null,
                    'layout_type' => $layoutType,
                    'layout_option' => $layoutOption,
                    'layout_options_by_type' => $this->compactEditorLayoutOptions($layoutOptionsByType),
                ],
            ];
        } catch (ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    public function getLayoutConfig()
    {
        return $this->fetchJson($this->getLayoutConfigPayload());
    }

    public function getLayoutConfigPayload(): array
    {
        try {
            $writeInput = $this->getEditorJsonPayload();
            $this->requireLayoutWriteContext($writeInput);
            [$theme, $editorArea, $layoutType, $layoutOption, $scope, $locale] = $this->resolveLayoutConfigContext();
            $layoutIdentify = $this->buildLayoutConfigIdentify($layoutType, $layoutOption);
            $targetIdentify = $this->buildTargetLayoutConfigIdentify($editorArea, $layoutType, $layoutOption);
            $identify = $targetIdentify !== '' ? $targetIdentify : $layoutIdentify;
            $definitions = $this->loadLayoutParamDefinitions($theme, $editorArea, $layoutType, $layoutOption, $layoutIdentify);
            $config = $this->getLayoutConfigValues($theme, $layoutIdentify, $scope, $locale, $definitions, $targetIdentify);
            if (array_key_exists('editor_context', $writeInput)) {
                /** @var ThemeEditorContextFactory $factory */
                $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
                $typedContext = $this->editorContextFromInput(
                    $writeInput,
                    $locale === null ? ThemeEditorContext::RESOURCE_META : ThemeEditorContext::RESOURCE_I18N,
                );
                /** @var ThemeScopedWorkspaceInterface $scopedWorkspace */
                $scopedWorkspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                $scopedState = $scopedWorkspace->load($typedContext, true);
                $draftPayload = is_array($scopedState['draft_payload'] ?? null)
                    ? $scopedState['draft_payload']
                    : [];
                $draftConfig = $locale === null
                    ? ($draftPayload['values'] ?? null)
                    : ($draftPayload['translations']['layout'] ?? null);
                if (is_array($draftConfig)) {
                    $config = $draftConfig;
                }
            }

            $formHtml = $this->paramFormRenderer->renderForm($identify, $definitions, $config, [
                'class' => 'w-param-form layout-config-form',
                'auto_save' => false,
                'save_button' => false,
                'delete_button' => false,
                'empty_message' => (string)__('No configurable layout fields.'),
                'actions_html' => '<button type="submit" class="w-button btn-save-layout-config" data-tone="primary">' . __('Save layout config') . '</button>',
            ]);

            return [
                'success' => true,
                'data' => [
                    'theme_id' => (int)$theme->getId(),
                    'area' => $editorArea,
                    'scope' => $scope,
                    'locale' => $locale,
                    'layout_type' => $layoutType,
                    'layout_option' => $layoutOption,
                    'identify' => $identify,
                    'layout_identify' => $layoutIdentify,
                    'target_identify' => $targetIdentify,
                    'params' => $definitions,
                    'config' => $config,
                    'locales' => $this->getInstalledLocalesPayload(),
                    'form_html' => $formHtml,
                ],
            ];
        } catch (ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    public function saveLayoutConfigPayload(): array
    {
        try {
            $writeInput = $this->getEditorJsonPayload();
            if (!array_key_exists('editor_context', $writeInput)) {
                throw new \InvalidArgumentException('theme_editor_typed_context_required');
            }
            [$theme, $editorArea, $layoutType, $layoutOption, $scope, $locale] = $this->resolveLayoutConfigContext();
            $layoutIdentify = $this->buildLayoutConfigIdentify($layoutType, $layoutOption);
            $targetIdentify = $this->buildTargetLayoutConfigIdentify($editorArea, $layoutType, $layoutOption);
            $identify = $targetIdentify !== '' ? $targetIdentify : $layoutIdentify;
            $definitions = $this->loadLayoutParamDefinitions($theme, $editorArea, $layoutType, $layoutOption, $layoutIdentify);
            $configData = $writeInput['config'] ?? $this->request->getParam('config', []);
            if (!is_array($configData)) {
                $configData = [];
            }
            if (empty($configData)) {
                $rawBody = file_get_contents('php://input');
                $payload = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
                if (is_array($payload) && isset($payload['config']) && is_array($payload['config'])) {
                    $configData = $payload['config'];
                }
            }

            $validatedConfig = [];
            foreach ($configData as $paramName => $value) {
                $paramName = trim((string)$paramName);
                if ($paramName === '' || !isset($definitions[$paramName])) {
                    continue;
                }
                $validatedConfig[$paramName] = $value;
            }

            $context = $this->editorContextFromInput(
                $writeInput, $locale === null ? ThemeEditorContext::RESOURCE_META : ThemeEditorContext::RESOURCE_I18N);
            if ($locale !== null) { $context = $context->withLocale($locale); }
            $saved = ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeScopedEditorSaveService::class)
                ->saveConfig($context, $validatedConfig, $writeInput,
                    'backend-user:' . (string)($this->session->getUserId() ?? 0),
                    (string)($this->session->getUsername() ?? ''));

            return [
                'success' => true,
                'message' => __('Layout config draft saved.'),
                'data' => [
                    'theme_id' => (int)$theme->getId(),
                    'area' => $editorArea,
                    'scope' => $scope,
                    'locale' => $locale,
                    'layout_type' => $layoutType,
                    'layout_option' => $layoutOption,
                    'identify' => $identify,
                    'layout_identify' => $layoutIdentify,
                    'target_identify' => $targetIdentify,
                    'config' => $validatedConfig,
                    'workspace' => $saved,
                    'content_revision' => $saved['content_revision'] ?? null,
                    'theme_version_id' => $saved['theme_version_id'] ?? null,
                ],
            ];
        } catch (ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    public function postAiTranslateConfig()
    {
        if ($this->wantsAiTranslateConfigStream()) {
            $this->streamAiTranslateConfig();

            return;
        }

        return $this->fetchJson($this->aiTranslateConfigPayload());
    }

    private function wantsAiTranslateConfigStream(): bool
    {
        $accept = strtolower(trim((string)($this->request->getHeader('Accept') ?? '')));
        if ($accept !== '' && (str_starts_with($accept, 'text/event-stream') || str_contains($accept, 'text/event-stream'))) {
            return true;
        }

        $payload = $this->getThemeAiRequestPayload();
        $streamFlag = $payload['stream'] ?? $this->request->getParam('stream', null);
        if (is_bool($streamFlag)) {
            return $streamFlag;
        }
        if (is_int($streamFlag) || is_float($streamFlag)) {
            return ((int)$streamFlag) === 1;
        }

        $normalized = strtolower(trim((string)$streamFlag));

        return in_array($normalized, ['1', 'true', 'yes', 'on', 'stream'], true);
    }

    private function streamAiTranslateConfig(): void
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        $sse = new SseWriter();
        $sse->setHeartbeatInterval(15)->start();

        try {
            $payload = $this->getThemeAiRequestPayload();
            $sourceText = trim((string)($payload['source_text'] ?? ''));
            if ($sourceText === '') {
                $sse->sendError((string)__('缺少源文案。'), 400);
                $sse->close();

                return;
            }

            $sourceLocale = trim((string)($payload['source_locale'] ?? 'zh_Hans_CN')) ?: 'zh_Hans_CN';
            $targetLocales = $this->normalizeThemeAiLocaleList($payload['target_locales'] ?? []);
            $targetLocales = array_values(array_filter(
                $targetLocales,
                static fn(string $locale): bool => $locale !== '' && $locale !== $sourceLocale
            ));
            if ($targetLocales === []) {
                $sse->sendError((string)__('缺少目标语言。'), 400);
                $sse->close();

                return;
            }

            $fieldKey = trim((string)($payload['field_key'] ?? ''));
            $total = count($targetLocales);
            $translations = [];
            $failed = [];

            $sse->sendEvent('start', [
                'message' => (string)__('开始 AI 翻译'),
                'source_locale' => $sourceLocale,
                'target_locales' => $targetLocales,
                'total' => $total,
                'current' => 0,
                'progress' => 0,
                'field_key' => $fieldKey,
            ]);

            foreach ($targetLocales as $index => $locale) {
                if (!$sse->isAlive()) {
                    return;
                }

                $current = $index + 1;
                $sse->sendEvent('progress', [
                    'message' => (string)__('正在翻译 %{1}…', [$locale]),
                    'locale' => $locale,
                    'current' => $current,
                    'total' => $total,
                    'progress' => (int)floor((($current - 1) / max(1, $total)) * 100),
                    'status' => 'translating',
                ]);

                try {
                    $text = $this->translateThemeConfigTextViaAdapter($sourceText, $locale, $sourceLocale);
                    if ($text === '') {
                        throw new \RuntimeException((string)__('AI 翻译未返回目标语言结果。'));
                    }
                    $translations[$locale] = $text;
                    $sse->sendEvent('locale', [
                        'message' => (string)__('已完成 %{1}', [$locale]),
                        'locale' => $locale,
                        'text' => $text,
                        'current' => $current,
                        'total' => $total,
                        'progress' => (int)floor(($current / max(1, $total)) * 100),
                        'status' => 'done',
                    ]);
                } catch (\Throwable $localeError) {
                    $errorMessage = trim(strip_tags($localeError->getMessage()));
                    $failed[] = [
                        'locale' => $locale,
                        'message' => $errorMessage,
                    ];
                    $sse->sendEvent('locale_error', [
                        'message' => (string)__('翻译 %{1} 失败：%{2}', [$locale, $errorMessage]),
                        'locale' => $locale,
                        'current' => $current,
                        'total' => $total,
                        'progress' => (int)floor(($current / max(1, $total)) * 100),
                        'status' => 'error',
                    ]);
                }
            }

            $sse->complete([
                'success' => $translations !== [],
                'message' => $translations === []
                    ? (string)__('AI翻译未返回目标语言结果')
                    : (string)__('AI翻译已回填'),
                'data' => [
                    'source_locale' => $sourceLocale,
                    'target_locales' => $targetLocales,
                    'translations' => $translations,
                    'failed' => $failed,
                    'translated_count' => count($translations),
                    'failed_count' => count($failed),
                ],
            ]);
        } catch (\Throwable $e) {
            try {
                if (!$sse->isStarted()) {
                    $sse->start();
                }
                $sse->sendError((string)__('主题配置 AI 翻译失败：%{1}', [trim(strip_tags($e->getMessage()))]), 500);
                $sse->close();
            } catch (\Throwable) {
                // ignore secondary stream failures
            }
        }
    }

    public function aiTranslateConfigPayload(): array
    {
        try {
            $payload = $this->getThemeAiRequestPayload();
            $sourceText = trim((string)($payload['source_text'] ?? ''));
            if ($sourceText === '') {
                return [
                    'success' => false,
                    'message' => __('缺少源文案。'),
                ];
            }

            $sourceLocale = trim((string)($payload['source_locale'] ?? 'zh_Hans_CN')) ?: 'zh_Hans_CN';
            $targetLocales = $this->normalizeThemeAiLocaleList($payload['target_locales'] ?? []);
            $targetLocales = array_values(array_filter(
                $targetLocales,
                static fn(string $locale): bool => $locale !== '' && $locale !== $sourceLocale
            ));
            if ($targetLocales === []) {
                return [
                    'success' => false,
                    'message' => __('缺少目标语言。'),
                ];
            }

            $translations = [];
            foreach ($targetLocales as $locale) {
                $text = $this->translateThemeConfigTextViaAdapter($sourceText, $locale, $sourceLocale);
                if ($text === '') {
                    throw new \RuntimeException((string)__('AI 翻译未返回目标语言结果。'));
                }
                $translations[$locale] = $text;
            }

            return [
                'success' => true,
                'message' => __('AI翻译已回填'),
                'data' => [
                    'source_locale' => $sourceLocale,
                    'target_locales' => $targetLocales,
                    'translations' => $translations,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => __('主题配置 AI 翻译失败：%{1}', [trim(strip_tags($e->getMessage()))]),
            ];
        }
    }

    private function translateThemeConfigTextViaAdapter(string $sourceText, string $targetLocale, string $sourceLocale): string
    {
        if (!class_exists(\Weline\Ai\Api\TranslationService::class)) {
            throw new \RuntimeException((string)__('AI翻译服务未找到，请确保AI模块已安装'));
        }

        /** @var \Weline\Ai\Api\TranslationService $translationService */
        $translationService = ObjectManager::getInstance(\Weline\Ai\Api\TranslationService::class);
        $text = trim((string)$translationService->translate(
            $sourceText,
            $targetLocale,
            $sourceLocale !== '' ? $sourceLocale : 'auto',
            \Weline\Ai\Api\TranslationService::STRATEGY_LIGHT
        ));

        return $text;
    }

    public function postSaveWidgetConfig()
    {
        $data = $this->getEditorJsonPayload();
        $configData = $data['config'] ?? [];
        $locale = $data['locale'] ?? null;
        $locale = is_string($locale) ? trim($locale) : $locale;
        if ($locale === '') {
            $locale = null;
        }

        $nodeUid = $this->resolveNodeUidFromEditorRequest($data);
        if ($nodeUid === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少布局节点 UID'),
            ]);
        }

        if (!is_array($configData)) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('配置数据格式错误'),
            ]);
        }

        try {
            $resolved = $this->resolveScopedDraftNode($data, $nodeUid);
            $node = $resolved['node'];
            $widgetModule = (string)($node['widget_module'] ?? '');
            $widgetCode = (string)($node['widget_code'] ?? '');
            $widgetType = (string)($node['widget_type'] ?? '');
            $slotArea = (string)($node['area'] ?? ThemeLayout::AREA_CONTENT);
            $area = $this->normalizeThemeConfigArea($slotArea);
            $paramDefs = $this->getWidgetParamDefinitions($widgetModule, $widgetCode, $area, $widgetType);

            $configData = $this->normalizeWidgetConfigValues($configData, $paramDefs);
            $existingConfig = $this->ensureScopedNodeI18nInstance($node, $nodeUid);
            $normalConfig = $locale === null
                ? $this->materializeWidgetConfigPaths($configData, $existingConfig)
                : $configData;
            $scopedWorkspace = null;
            $actorId = 'backend-user:' . (string)($this->session->getUserId() ?? 0);
            $actorName = (string)($this->session->getUsername() ?? '');
            if ($locale === null) {
                $normalConfig = $this->preserveWidgetI18nInstance($normalConfig, $existingConfig);
                /** @var ThemeScopedLayoutWriteService $layoutWriter */
                $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
                $saved = $layoutWriter->updateWidgetConfig(
                    $resolved['context'],
                    $nodeUid,
                    $normalConfig,
                    $actorId,
                    $actorName,
                );
                $scopedWorkspace = $saved['workspace'] ?? null;
            } else {
                $scopedWorkspace = $this->persistScopedNodeI18nOverlay(
                    $resolved['context'],
                    $nodeUid,
                    (string)$locale,
                    $normalConfig,
                    $actorId,
                    $actorName,
                );
            }

            $previewHtml = $this->tryBuildPreviewHtmlForWidget(
                [
                    'widget_module' => $widgetModule,
                    'widget_type' => $widgetType,
                    'widget_code' => $widgetCode,
                    'area' => $slotArea,
                    'slot_id' => $node['slot_id'] ?? null,
                    'node_uid' => $nodeUid,
                    'config' => $normalConfig,
                ],
                $normalConfig,
                null,
            );

            return $this->fetchJson([
                'success' => true,
                'message' => $locale
                    ? __('已校验 %{locale} 语言的 Scope 草稿', ['locale' => $locale])
                    : __('Scope 草稿已保存'),
                'config' => $normalConfig,
                'locale' => $locale,
                'node_uid' => $nodeUid,
                'preview_html' => $previewHtml,
                'scoped_workspace' => $scopedWorkspace,
                'data' => [
                    'node_uid' => $nodeUid,
                    'workspace' => $scopedWorkspace,
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('保存失败：%{error}', ['error' => $e->getMessage()]),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * 编译布局模板 (GET) - 返回编译后的带插槽标记的 HTML
     * 
     * 用于可视化编辑器加载编译后的页面
     */
    public function getCompileLayout()
    {
        if ((string)$this->request->getParam('render', '') === 'html') {
            // Only this registered layout lacks a public storefront route. Keep
            // its canvas under the existing authenticated backend controller.
            if ((string)$this->request->getParam('editor_area', '') !== 'frontend'
                || (string)$this->request->getParam('layout_type', '') !== 'blank'
                || (string)$this->request->getParam('layout_option', '') !== 'full') {
                return \Weline\Framework\Http\Response::json(['success' => false, 'message' => 'theme_editor_html_layout_unsupported'], 404);
            }
            $previousLayoutType = $this->layoutType;
            $this->layoutType = null;
            try {
                // The selected frontend template is already a complete document.
                // Preserve fetch events for slots/assets without the backend shell.
                $payload = $this->getCompileLayoutPayload();
            } finally {
                $this->layoutType = $previousLayoutType;
            }
            if (empty($payload['success']) || trim((string)($payload['html'] ?? '')) === '') {
                $payload['success'] = false;
                return \Weline\Framework\Http\Response::json($payload + ['message' => 'theme_editor_html_layout_empty'], (int)($payload['status_code'] ?? 500));
            }
            return \Weline\Framework\Http\Response::html((string)$payload['html']);
        }
        return $this->fetchJson($this->getCompileLayoutPayload());
    }

    public function getCompileLayoutPayload(): array
    {
        $previewContextService = $this->getPreviewContextService();
        $editorArea = $this->resolveRequestedEditorArea(PreviewContextService::AREA_BACKEND);
        $layoutType = (string)$this->request->getParam('layout_type', 'homepage');
        $layoutOption = (string)$this->request->getParam('layout_option', 'default');
        $includeHtml = (string)$this->request->getParam('render', '') === 'html' || !in_array(
            strtolower((string)$this->request->getParam('include_html', '1')),
            ['0', 'false', 'no'],
            true
        );
        $context = $this->persistEditorContext([
            'frontend_theme_id' => (int)$this->request->getParam('frontend_theme_id', 0),
            'backend_theme_id' => (int)$this->request->getParam('backend_theme_id', 0),
            'editor_area' => $editorArea,
            'shell' => PreviewContextService::SHELL_THEME_EDITOR,
            'preview_mode' => (string)$this->request->getParam('preview_mode', PreviewContextService::DEFAULT_PREVIEW_MODE),
            'status' => (string)$this->request->getParam('status', PreviewContextService::DEFAULT_STATUS),
            'version_id' => (int)$this->request->getParam('version_id', 0) ?: null,
            'scope' => (string)$this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE),
            'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
            'target_value' => $layoutType,
        ]);
        $themeId = $previewContextService->getThemeIdForArea($editorArea, $context, true);

        if (!$themeId) {
            return [
                'success' => false,
                'message' => __('Missing theme ID'),
            ];
        }

        $session = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Session\Session::class);
        $session->setData('preview_theme_id', $themeId);
        $session->setData('preview_theme_area', $editorArea);
        $this->assign('preview_exit_url', $this->getUrl('theme/frontend/theme-preview/gateway', ['exit' => '1']));

        try {
            $this->welineTheme->load($themeId);
            if (!$this->welineTheme->getId()) {
                return [
                    'success' => false,
                    'message' => __('Theme not found'),
                ];
            }

            $resourceMaterialization = null;
            if ((string)$this->request->getParam('resource_refresh', '') === '1'
                || (string)$this->request->getParam('render', '') === 'html') {
                $typed = $this->editorContextFromInput(
                    ['editor_context' => $this->request->getParam('editor_context', '')], ThemeEditorContext::RESOURCE_LAYOUT,
                );
                if ($typed->themeId !== $themeId || $typed->area !== $editorArea
                    || $typed->layoutType !== $layoutType || $typed->layoutOption !== $layoutOption
                    || $typed->scope->storageScope !== (string)$context['scope']) {
                    throw new \InvalidArgumentException('theme_editor_context_mismatch');
                }
                if ((string)$this->request->getParam('resource_refresh', '') === '1') {
                    $resourceMaterialization = ObjectManager::getInstance(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class)
                        ->refreshResourceArtifacts($typed, (string)($context['status'] ?? 'draft'), (int)($context['version_id'] ?? 0));
                }
            }

            // Frontend: compile against the real layout template (storefront parity).
            // Backend: real backend layout template (not a content.phtml rewrite stub).
            $html = $editorArea === PreviewContextService::AREA_FRONTEND
                ? $this->renderFrontendLayoutTemplateHtml($themeId, $layoutType, $layoutOption, $context)
                : $this->renderUnifiedLayoutPreview($themeId, $layoutType, $layoutOption, $editorArea, $context);
            if ($editorArea === PreviewContextService::AREA_BACKEND && !$this->isDashboardPreviewLayout($layoutType)) {
                $html = $this->injectBackendStructuralSlots($html);
            }
            $slots = $this->extractSlots($html);
            $missingSlotWarnings = $this->collectMissingSlotWarningsForEditor($editorArea, $layoutType, $layoutOption);
            $layoutIdentify = $this->buildLayoutConfigIdentify($layoutType, $layoutOption);
            $targetIdentify = $this->buildTargetLayoutConfigIdentify($editorArea, $layoutType, $layoutOption);
            $meta = $this->getLayoutConfigValues(
                $this->welineTheme,
                $layoutIdentify,
                (string)($context['scope'] ?? 'default'),
                (string)$this->request->getParam('locale', ''),
                [],
                $targetIdentify
            );

            return [
                'success' => true,
                'resource_materialization' => $resourceMaterialization,
                'html' => $includeHtml ? $html : '',
                'slots' => $slots,
                'meta' => $meta,
                'missing_slot_warnings' => $missingSlotWarnings,
                'missing' => $missingSlotWarnings,
                'warnings' => $missingSlotWarnings,
                'layout' => [
                    'type' => $layoutType,
                    'option' => $layoutOption,
                    'identify' => $layoutIdentify,
                    'target_identify' => $targetIdentify,
                ],
                'context' => $context,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'status_code' => $e instanceof \InvalidArgumentException ? 400 : 500,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
                'html' => '',
                'slots' => [],
                'meta' => [],
                'missing' => [],
                'warnings' => [$e->getMessage()],
            ];
        }
    }

    /** 从 HTML 中提取 Weline 插槽信息。 */
    private function extractSlots(string $html): array
    {
        $slots = [];

        if (strpos($html, 'data-wslot') !== false) {
            $doc = new \DOMDocument();
            libxml_use_internal_errors(true);
            $htmlForDom = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');
            @$doc->loadHTML($htmlForDom, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();
            $xpath = new \DOMXPath($doc);
            foreach ($xpath->query("//*[@data-wslot]") ?: [] as $element) {
                if (!$element instanceof \DOMElement) {
                    continue;
                }
                $slotId = $element->getAttribute('data-wslot');
                if ($slotId === '') {
                    continue;
                }
                $acceptAttr = $element->getAttribute('data-wslot-accept');
                $slots[$slotId] = [
                    'id' => $slotId,
                    'name' => $element->getAttribute('data-wslot-name') ?: $slotId,
                    'accept' => array_values(array_filter(array_map('trim', explode(',', $acceptAttr)))),
                    'exclusive' => $element->getAttribute('data-wslot-exclusive') === 'true',
                    'multiple' => $element->getAttribute('data-wslot-multiple') !== 'false',
                    'position' => $element->getAttribute('data-wslot-position'),
                ];
            }
        }

        return $slots;
    }

    /**
     * 解析编辑器当前选中的主题（优先请求参数 theme_id）
     */
    private function resolveEditorThemeFromRequest(): ?WelineTheme
    {
        $themeId = (int)$this->request->getParam('theme_id', 0);
        if ($themeId <= 0) {
            return null;
        }

        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme->reset()->load($themeId);

        return $theme->getId() ? $theme : null;
    }

    /**
     * 为部件库预编译预览 HTML
     */
    private function attachWidgetPreviewHtml(
        array $availableWidgets,
        ?WelineTheme $theme = null,
        string $editorArea = PreviewContextService::AREA_FRONTEND
    ): array
    {
        foreach ($availableWidgets as $type => &$group) {
            if (empty($group['widgets']) || !is_array($group['widgets'])) {
                continue;
            }
            foreach ($group['widgets'] as &$widget) {
                if (!is_array($widget)) {
                    continue;
                }
                $widget['preview_html'] = $this->buildWidgetPreviewHtml($widget, $theme, $editorArea);
            }
        }

        return $availableWidgets;
    }

    /**
     * 使用默认参数渲染部件预览 HTML
     */
    private function buildWidgetPreviewHtml(
        array $widget,
        ?WelineTheme $theme = null,
        string $editorArea = PreviewContextService::AREA_FRONTEND
    ): string
    {
        $previewArea = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $widgetModule = (string)($widget['module'] ?? $widget['widget_module'] ?? '');
        $widgetType = (string)($widget['type'] ?? $widget['widget_type'] ?? '');
        $widgetCode = (string)($widget['code'] ?? $widget['widget_code'] ?? '');

        // 在所选主题上下文中渲染，确保部件库预览反映当前编辑主题的模板覆盖，
        // 而不是回退到全局激活主题。
        $previousThemeData = ThemeData::getCurrentTheme();
        $previousArea = ThemeData::getCurrentArea();
        $shouldSwitchThemeData = $theme?->getId()
            && (int)($previousThemeData?->getId() ?? 0) !== (int)$theme->getId();
        if ($shouldSwitchThemeData) {
            ThemeData::setCurrentTheme($theme);
            ThemeData::setCurrentArea($previewArea);
        }

        try {
            if ($widgetModule === 'Weline_Theme' && $widgetCode !== '') {
                /** @var \Weline\Theme\Service\ThemePlaceableRegistry $placeableRegistry */
                $placeableRegistry = ObjectManager::getInstance(\Weline\Theme\Service\ThemePlaceableRegistry::class);
                $registryType = $widgetType === 'theme_component' || str_contains($widgetCode, '/')
                    ? 'theme_component'
                    : ($widgetType !== '' ? $widgetType : 'theme_component');
                $html = $placeableRegistry->renderPreview(
                    $widgetModule,
                    $registryType,
                    $widgetCode,
                    array_merge($this->buildWidgetPreviewDefaultConfig($widgetCode), ['preview_mode' => true]),
                    $theme,
                    $previewArea
                );
                $html = $this->sanitizeWidgetPreviewHtml($html);
                if (!$this->isWidgetPreviewFallbackHtml($html)) {
                    return $html;
                }
                $fallbackHtml = $this->buildWidgetPreviewFallbackHtml($widgetCode, (string)($widget['name'] ?? $widgetCode));
                if ($fallbackHtml !== '') {
                    return $fallbackHtml;
                }
            }

            $template = $widget['template'] ?? '';
            if (!$template) {
                $fallbackHtml = $this->buildWidgetPreviewFallbackHtml($widgetCode, (string)($widget['name'] ?? $widgetCode));
                if ($fallbackHtml !== '') {
                    return $fallbackHtml;
                }
                return '<div class="widget-preview-placeholder">' . htmlspecialchars((string)($widget['name'] ?? $widgetCode)) . '</div>';
            }

            $defaultConfig = $this->buildWidgetPreviewDefaultConfig($widgetCode);
            foreach ($widget['params'] ?? [] as $key => $param) {
                if (!is_array($param)) {
                    continue;
                }
                if (array_key_exists((string)$key, $defaultConfig)) {
                    continue;
                }
                $defaultValue = $param['default'] ?? '';
                if (($key === 'end_date' || $key === 'countdown_end') && empty($defaultValue)) {
                    $defaultValue = date('Y-m-d H:i:s', time() + 86400);
                }
                $defaultConfig[$key] = $defaultValue;
            }
            $defaultConfig['preview_mode'] = true;

            try {
                $templateObj = $this->getTemplate();
                // WLS 下 Template 单例 _data 会跨请求残留，渲染前清空，避免上一部件数据污染当前预览
                $templateObj->unsetData();
                $html = $templateObj->fetchHtml($template, $defaultConfig);
                $html = $this->sanitizeWidgetPreviewHtml(is_string($html) ? $html : '');
                if (!$this->isWidgetPreviewFallbackHtml($html)) {
                    return $html;
                }
                $fallbackHtml = $this->buildWidgetPreviewFallbackHtml($widgetCode, (string)($widget['name'] ?? $widgetCode));
                if ($fallbackHtml !== '') {
                    return $fallbackHtml;
                }
                return $html;
            } catch (\Throwable $e) {
                return '<div class="widget-preview-error">' . htmlspecialchars((string)$e->getMessage()) . '</div>';
            }
        } catch (\Throwable $e) {
            return '<div class="widget-preview-error">' . htmlspecialchars((string)$e->getMessage()) . '</div>';
        } finally {
            if ($shouldSwitchThemeData) {
                ThemeData::setCurrentTheme($previousThemeData);
                ThemeData::setCurrentArea($previousArea);
            }
        }
    }

    /**
     * 根据插槽名或部件类型推断实际所属区域
     * 
     * @param string $slotOrArea 插槽名或区域名
     * @param string $widgetType 部件类型
     * @param string $widgetCode 部件代码
     * @return string 推断的区域代码
     */
    private function inferAreaFromSlot(string $slotOrArea, string $widgetType = '', string $widgetCode = ''): string
    {
        // Header 相关的插槽名
        $headerSlots = [
            'logo', 'delivery', 'search', 'main-nav', 'category-menu', 'user-area', 'cart', 'language', 'currency',
            'header-left', 'header-center', 'header-right', 'header-container',
            'top-bar', 'top-bar-left', 'top-bar-right', 'navigation',
        ];
        
        // Footer 相关的插槽名
        $footerSlots = [
            'footer-left', 'footer-center', 'footer-right', 'footer-container',
            'footer-links', 'footer-social', 'copyright', 'footer-newsletter',
        ];
        
        // 检查插槽名是否匹配 header 区域
        $slotLower = strtolower($slotOrArea);
        foreach ($headerSlots as $hs) {
            if ($slotLower === $hs || str_contains($slotLower, 'header') || str_starts_with($slotLower, 'top-')) {
                return ThemeLayout::AREA_HEADER;
            }
        }
        if (in_array($slotLower, $headerSlots, true)) {
            return ThemeLayout::AREA_HEADER;
        }
        
        // 检查插槽名是否匹配 footer 区域
        foreach ($footerSlots as $fs) {
            if ($slotLower === $fs || str_contains($slotLower, 'footer') || $slotLower === 'copyright') {
                return ThemeLayout::AREA_FOOTER;
            }
        }
        if (in_array($slotLower, $footerSlots, true)) {
            return ThemeLayout::AREA_FOOTER;
        }
        
        // 根据部件类型推断
        $headerTypes = ['header', 'navigation', 'search', 'logo', 'cart', 'language', 'currency'];
        $footerTypes = ['footer', 'social', 'newsletter', 'copyright'];
        
        $typeLower = strtolower($widgetType);
        $codeLower = strtolower($widgetCode);
        
        foreach ($headerTypes as $ht) {
            if (str_contains($typeLower, $ht) || str_contains($codeLower, $ht)) {
                return ThemeLayout::AREA_HEADER;
            }
        }
        
        foreach ($footerTypes as $ft) {
            if (str_contains($typeLower, $ft) || str_contains($codeLower, $ft)) {
                return ThemeLayout::AREA_FOOTER;
            }
        }
        
        // 默认归到 content 区域
        return ThemeLayout::AREA_CONTENT;
    }

    /**
     * @param array<string,mixed> $widgetData
     * @param array<string,mixed> $config
     */
    private function tryBuildPreviewHtmlForWidget(array $widgetData, array $config = [], ?string $locale = null): ?string
    {
        try {
            $html = $this->buildPreviewHtmlForWidget($widgetData, $config, $locale);
            return ($html !== null && $html !== '') ? $html : null;
        } catch (ResponseTerminateException) {
            // Nested widget/preview render must never terminate the outer query-bin WQB1
            // envelope (non-2xx Terminate becomes text/html via WlsRuntime).
            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $widgetData
     * @param array<string,mixed> $config
     */
    private function buildPreviewHtmlForWidget(array $widgetData, array $config = [], ?string $locale = null): ?string
    {
        $widgetModule = (string)($widgetData['widget_module'] ?? '');
        $widgetType = (string)($widgetData['widget_type'] ?? '');
        $widgetCode = (string)($widgetData['widget_code'] ?? '');
        if ($widgetModule === '' || $widgetCode === '') {
            return null;
        }

        $layoutData = [
            'widget_module' => $widgetModule,
            'widget_type' => $widgetType,
            'widget_code' => $widgetCode,
            'area' => (string)($widgetData['area'] ?? ThemeLayout::AREA_CONTENT),
            'slot_id' => $widgetData['slot_id'] ?? null,
            'scope' => (string)($widgetData['scope'] ?? 'default'),
            'locale_code' => (string)($widgetData['locale_code'] ?? ''),
            'node_uid' => (string)($widgetData['node_uid'] ?? ''),
            'config' => \is_array($widgetData['config'] ?? null) ? $widgetData['config'] : [],
        ];

        $previewConfig = \array_merge($layoutData['config'], $config);
        $nodeUid = \trim((string)($widgetData['node_uid'] ?? ''));
        if ($nodeUid !== '') {
            $previewConfig['node_uid'] = $nodeUid;
            $previewConfig['_node_uid'] = $nodeUid;
        }
        $previewConfig['slot_id'] = (string)($layoutData['slot_id'] ?? '');
        $previewConfig['_slot_id'] = (string)($layoutData['slot_id'] ?? '');
        $previewConfig['editor_mode'] = true;
        $slotArea = (string)($layoutData['area'] ?? ThemeLayout::AREA_CONTENT) ?: ThemeLayout::AREA_CONTENT;
        $area = $this->normalizeThemeConfigArea($slotArea);
        $locale = \trim((string)($locale ?? ''));
        if ($locale !== '') {
            $params = $this->getWidgetParamDefinitions($widgetModule, $widgetCode, $area, $widgetType);
            if (!empty($params)) {
                $instanceId = \trim((string)($previewConfig[ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY] ?? ''));
                $identify = $instanceId !== ''
                    ? ThemeData::getWidgetInstanceIdentify($instanceId, $area)
                    : $this->resolveThemeConfigIdentify($widgetModule, $widgetType, $widgetCode, $area);
                $previewConfig = $this->mergeTranslatedPathsForLayout($previewConfig, $params, $identify, $locale, $slotArea, $area);
            }
        }

        $resolvedLocale = $this->resolvePreviewHydrationLocale($locale, $layoutData);
        $scopeIdentity = null;
        try {
            $scopeIdentity = ObjectManager::getInstance(ThemeLayoutScopeNormalizer::class)
                ->identityFromEncodedScope((string)($layoutData['scope'] ?? 'default'));
        } catch (\Throwable) {
            $scopeIdentity = RequestContext::scopeIdentity();
        }
        if (!$scopeIdentity instanceof ScopeIdentity) {
            throw new \RuntimeException((string)__('主题预览缺少冻结的 ScopeIdentity。'));
        }
        $previewConfig = ObjectManager::getInstance(LayoutValueHydrationRegistry::class)->hydrate(
            $previewConfig,
            [
                'scope_identity' => $scopeIdentity,
                'locale_code' => $resolvedLocale,
                'purpose' => 'preview',
            ],
        );

        if ($widgetModule === 'Weline_Theme' && ($widgetType === 'theme_component' || str_contains($widgetCode, '/'))) {
            /** @var \Weline\Theme\Service\ThemePlaceableRegistry $placeableRegistry */
            $placeableRegistry = ObjectManager::getInstance(\Weline\Theme\Service\ThemePlaceableRegistry::class);
            $html = $placeableRegistry->renderPreview('Weline_Theme', 'theme_component', (string)$widgetCode, $previewConfig, null, $area);
            if ($html !== '') {
                return $this->sanitizeWidgetPreviewHtml($html);
            }

            return '<div class="widget-preview-placeholder">' . htmlspecialchars((string)$widgetCode) . '</div>';
        }

        $eventData = [
            'data' => [
                'operation' => 'preview',
                'params' => [
                    'widget_module' => $widgetModule,
                    'widget_code' => $widgetCode,
                    'config' => $previewConfig,
                    'area' => $area,
                ],
            ],
        ];
        $this->getEventManager()->dispatch('Weline_Widget::query', $eventData);
        $html = $eventData['data']['result'] ?? null;
        $err = $eventData['data']['error'] ?? null;
        if ($err !== null && $err !== '') {
            return '<div class="widget-preview-error">' . htmlspecialchars((string)$err) . '</div>';
        }

        return \is_string($html) ? $html : '<div class="widget-preview-placeholder">' . htmlspecialchars((string)$widgetCode) . '</div>';
    }

    /**
     * @deprecated Greenfield: theme_layout dropped. Use buildPreviewHtmlForWidget / node_uid.
     *
     * @param int $layoutId 布局ID
     * @param array $config 部件配置（可选，未提供则从数据库获取）
     * @param string|null $locale 预览语言，null 表示默认语言
     * @return string|null 预览 HTML，失败返回 null
     */
    private function buildPreviewHtmlForLayoutId(int $layoutId, array $config = [], ?string $locale = null): ?string
    {
        unset($layoutId, $config, $locale);

        return null;
    }

    /**
     * Resolve the concrete locale for typed layout hydration during editor preview.
     *
     * Default/all-language layouts and the media picker both stamp file-image usage
     * with the site default locale (see ThemeEditor shell data-default-locale).
     */
    private function resolvePreviewHydrationLocale(string $explicitLocale, array $layoutData): string
    {
        $resolvedLocale = trim($explicitLocale);
        if ($resolvedLocale === '') {
            $resolvedLocale = trim((string)($layoutData['locale_code'] ?? ''));
        }
        if ($resolvedLocale === '' || strcasecmp($resolvedLocale, 'default') === 0) {
            // Match the picker stamp: website default, not framework Env alone.
            $resolvedLocale = trim($this->resolveEditorWebsiteDefaultLocale());
        }
        if ($resolvedLocale === '' || strcasecmp($resolvedLocale, 'default') === 0) {
            $resolvedLocale = trim((string)RequestContext::getWelineUserLang());
        }
        if ($resolvedLocale === '' || strcasecmp($resolvedLocale, 'default') === 0) {
            throw new \RuntimeException((string)__('主题预览缺少可用的布局语言。'));
        }

        return $resolvedLocale;
    }

    /**
     * 按 module + code 从注册表查找部件元数据
     */
    private function findWidgetMetaByModuleAndCode(
        string $widgetModule,
        string $widgetCode,
        string $area = PreviewContextService::AREA_FRONTEND
    ): ?array
    {
        $area = $area === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $registry = $this->widgetRegistry->getRegistry();
        foreach ($registry as $type => $typeWidgets) {
            if (!is_array($typeWidgets)) {
                continue;
            }
            foreach ($typeWidgets as $code => $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                if (($widget['module'] ?? '') === $widgetModule && ($widget['code'] ?? '') === $widgetCode) {
                    $widgetArea = (string)($widget['area'] ?? PreviewContextService::AREA_FRONTEND);
                    if ($widgetArea !== '' && $widgetArea !== $area) {
                        continue;
                    }
                    return $widget;
                }
            }
        }

        if ($widgetModule === 'Weline_Theme' && str_contains($widgetCode, '/')) {
            /** @var \Weline\Theme\Service\ThemePlaceableRegistry $placeableRegistry */
            $placeableRegistry = ObjectManager::getInstance(\Weline\Theme\Service\ThemePlaceableRegistry::class);
            $definition = $placeableRegistry->find($widgetModule, 'theme_component', $widgetCode, null, $area);
            if ($definition) {
                return $definition->toWidgetArray();
            }
        }

        return null;
    }

    private function getWidgetParamDefinitions(string $widgetModule, string $widgetCode, string $area, string $widgetType = ''): array
    {
        $paramDefs = $this->queryWidgetParamDefinitions($widgetModule, $widgetCode, $area);
        if (!empty($paramDefs)) {
            return $paramDefs;
        }

        $definition = $this->findThemePlaceableDefinition($widgetModule, $widgetType, $widgetCode, $area);
        if ($definition) {
            return $definition->params ?: $definition->configSchema;
        }

        if ($area !== 'frontend') {
            $paramDefs = $this->queryWidgetParamDefinitions($widgetModule, $widgetCode, 'frontend');
            if (!empty($paramDefs)) {
                return $paramDefs;
            }
        }

        return [];
    }

    private function queryWidgetParamDefinitions(string $widgetModule, string $widgetCode, string $area): array
    {
        $eventData = [
            'data' => [
                'operation' => 'getParamDefinitions',
                'params' => [
                    'widget_module' => $widgetModule,
                    'widget_code' => $widgetCode,
                    'area' => $area,
                ],
            ],
        ];
        $this->getEventManager()->dispatch('Weline_Widget::query', $eventData);
        $paramDefs = $eventData['data']['result'] ?? [];
        return is_array($paramDefs) ? $paramDefs : [];
    }

    private function findThemePlaceableDefinition(string $widgetModule, string $widgetType, string $widgetCode, string $area): ?\Weline\Theme\Dto\ThemeComponentDefinition
    {
        if ($widgetModule !== 'Weline_Theme') {
            return null;
        }

        /** @var ThemePlaceableRegistry $placeableRegistry */
        $placeableRegistry = ObjectManager::getInstance(ThemePlaceableRegistry::class);
        $candidateTypes = [];
        $widgetType = trim($widgetType);
        if ($widgetType !== '') {
            $candidateTypes[] = $widgetType;
        }
        if (str_contains($widgetCode, '/')) {
            $candidateTypes[] = 'theme_component';
        }
        $candidateTypes = array_values(array_unique($candidateTypes));
        if ($candidateTypes === []) {
            return null;
        }

        $candidateAreas = array_values(array_unique(array_filter([$area, 'frontend'])));
        foreach ($candidateAreas as $candidateArea) {
            foreach ($candidateTypes as $candidateType) {
                $definition = $placeableRegistry->find($widgetModule, $candidateType, $widgetCode, null, $candidateArea);
                if ($definition) {
                    return $definition;
                }
            }
        }

        return null;
    }

    private function normalizeWidgetConfigValues(array $configData, array $paramDefs): array
    {
        if (empty($configData) || empty($paramDefs)) {
            return $configData;
        }

        $pathConfig = [];
        $normalConfig = [];
        foreach ($configData as $key => $value) {
            if (is_string($key) && str_contains($key, '.')) {
                $pathConfig[$key] = $value;
            } else {
                $normalConfig[$key] = $value;
            }
        }

        if (empty($normalConfig)) {
            return $configData;
        }

        $eventData = [
            'data' => [
                'operation' => 'processConfig',
                'params' => [
                    'params' => $paramDefs,
                    'values' => $normalConfig,
                ],
            ],
        ];
        $this->getEventManager()->dispatch('Weline_Widget::query', $eventData);
        $processed = $eventData['data']['result'] ?? null;
        if (!is_array($processed)) {
            return $configData;
        }

        return array_merge($processed, $pathConfig);
    }

    private function normalizeWidgetConfigForLayout(ThemeLayout $widgetLayout, array $configData): array
    {
        $widgetModule = (string)$widgetLayout->getData('widget_module');
        $widgetCode = (string)$widgetLayout->getData('widget_code');
        $area = $this->normalizeThemeConfigArea((string)($widgetLayout->getData('area') ?: ThemeLayout::AREA_CONTENT));
        if ($widgetModule === '' || $widgetCode === '') {
            return $configData;
        }

        $widgetType = (string)($widgetLayout->getData('widget_type') ?: '');
        $paramDefs = $this->getWidgetParamDefinitions($widgetModule, $widgetCode, $area, $widgetType);
        return $this->normalizeWidgetConfigValues($configData, $paramDefs);
    }

    private function resolveThemeConfigIdentify(string $widgetModule, string $widgetType, string $widgetCode, string $area): string
    {
        $area = $this->normalizeThemeConfigArea($area);
        if ($widgetModule === 'Weline_Theme' && ($widgetType === 'theme_component' || str_contains($widgetCode, '/'))) {
            /** @var ThemePlaceableRegistry $placeableRegistry */
            $placeableRegistry = ObjectManager::getInstance(ThemePlaceableRegistry::class);
            foreach (array_values(array_unique(array_filter([$area, 'frontend']))) as $candidateArea) {
                $definition = $placeableRegistry->find($widgetModule, 'theme_component', $widgetCode, null, $candidateArea);
                if ($definition) {
                    return $definition->getMetaIdentify();
                }
            }
        }

        return ThemeData::getWidgetIdentify($widgetModule, $widgetCode, $area);
    }

    private function normalizeThemeConfigArea(string $area): string
    {
        $area = strtolower(trim($area));
        if ($area === PreviewContextService::AREA_BACKEND) {
            return PreviewContextService::AREA_BACKEND;
        }
        if ($area === PreviewContextService::AREA_FRONTEND) {
            return PreviewContextService::AREA_FRONTEND;
        }

        $requestedArea = strtolower(trim((string)$this->request->getParam(
            'editor_area',
            $this->request->getParam('preview_area', PreviewContextService::AREA_FRONTEND)
        )));

        return $requestedArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
    }

    private function mergeTranslatedPathsForLayout(
        array $config,
        array $params,
        string $identify,
        ?string $locale,
        string $slotArea,
        string $themeArea
    ): array {
        $locale = is_string($locale) ? trim($locale) : $locale;
        if ($locale === null || $locale === '' || empty($params)) {
            return $config;
        }

        // Backend theme.editorRequest has no storefront ScopeIdentity. Seed the
        // authoritative editor storage scope so ThemeData translation dual-read
        // does not call ThemeContextService::resolveCurrentScope(frontend).
        $translationScope = $this->resolveEditorTranslationStorageScope($themeArea);
        if ($translationScope !== '') {
            ThemeData::seedRequestedScope($themeArea, $translationScope);
        }

        return ThemeData::mergeTranslatedPaths($config, $params, $identify, $locale);
    }

    private function resolveEditorTranslationStorageScope(string $themeArea): string
    {
        try {
            $payload = $this->getEditorJsonPayload();
            if (array_key_exists('editor_context', $payload)) {
                /** @var ThemeEditorContextFactory $factory */
                $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
                $typedContext = $this->editorContextFromInput($payload, ThemeEditorContext::RESOURCE_I18N);

                return $this->legacyScopeForEditorContext($typedContext);
            }
        } catch (\Throwable) {
        }

        try {
            if (RequestContext::scopeIdentity() instanceof ScopeIdentity) {
                return ObjectManager::getInstance(ThemeContextService::class)
                    ->resolveCurrentScope($themeArea);
            }
        } catch (\Throwable) {
        }

        // Editor-only fallback: keep translation reads on the default website
        // scope without installing a synthetic RequestContext ScopeIdentity.
        return ThemeContextService::DEFAULT_SCOPE;
    }

    private function buildWidgetPreviewDefaultConfig(string $widgetCode): array
    {
        return match ($this->normalizeWidgetPreviewCode($widgetCode)) {
            'alert' => [
                'type' => 'info',
                'title' => __('系统提示'),
                'message' => __('这是一条状态提示信息。'),
                'icon' => 'info',
                'dismissible' => false,
            ],
            'badge' => [
                'text' => __('已启用'),
                'type' => 'success',
            ],
            'button' => [
                'text' => __('主要操作'),
                'type' => 'primary',
                'size' => 'md',
                'icon' => 'bolt',
            ],
            'card' => [
                'title' => __('数据卡片'),
                'subtitle' => __('用于组织内容'),
                'content' => __('这里展示核心信息、摘要或操作入口。'),
                'footer' => __('更新于刚刚'),
            ],
            'dropdown' => [
                'id' => 'component-preview-dropdown',
                'trigger' => __('选择操作'),
                'items' => [
                    ['text' => __('查看详情'), 'icon' => 'eye', 'url' => '#'],
                    ['text' => __('复制视图'), 'icon' => 'copy', 'url' => '#'],
                    ['divider' => true],
                    ['text' => __('归档'), 'icon' => 'archive', 'url' => '#'],
                ],
            ],
            'form-group' => [
                'label' => __('字段名称'),
                'value' => __('管理员'),
                'placeholder' => __('请输入内容'),
                'required' => true,
            ],
            'loading' => [
                'text' => __('正在同步数据'),
                'type' => 'spinner',
            ],
            'message' => [
                'type' => 'success',
                'title' => __('操作完成'),
                'message' => __('数据已保存，可以继续编辑。'),
            ],
            'modal' => [
                'title' => __('确认发布'),
                'content' => __('公开后同站点后台用户可见。'),
                'confirm_text' => __('确认'),
                'cancel_text' => __('取消'),
            ],
            'pagination' => [
                'current' => 2,
                'total' => 5,
                'prev_text' => __('上一页'),
                'next_text' => __('下一页'),
            ],
            'table' => [
                'headers' => [__('指标'), __('状态'), __('趋势')],
                'rows' => [
                    [__('订单'), __('正常'), '+12%'],
                    [__('支付'), __('稳定'), '+4%'],
                    [__('库存'), __('关注'), '-2%'],
                ],
                'striped' => true,
                'hover' => true,
            ],
            'tabs' => [
                'tabs' => [
                    ['label' => __('概览'), 'content' => __('这里展示核心信息、摘要或操作入口。'), 'active' => true],
                    ['label' => __('设置'), 'content' => __('用于组织内容'), 'active' => false],
                ],
            ],
            default => [],
        };
    }

    private function buildWidgetPreviewFallbackHtml(string $widgetCode, string $widgetName = ''): string
    {
        $code = $this->normalizeWidgetPreviewCode($widgetCode);
        $name = htmlspecialchars($widgetName !== '' ? $widgetName : $widgetCode, ENT_QUOTES, 'UTF-8');
        $icons = ObjectManager::getInstance(\Weline\Theme\Service\Ui\IconRegistry::class);

        return match ($code) {
            'alert' => '<div class="te-component-preview te-component-preview-alert">'
                . '<div class="w-alert" data-tone="info" role="alert">'
                . $icons->render('info', 'sm')
                . '<strong>' . htmlspecialchars((string)__('系统提示'), ENT_QUOTES, 'UTF-8') . '</strong>'
                . '<span>' . htmlspecialchars((string)__('这是一条状态提示信息。'), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div></div>',
            'badge' => '<div class="te-component-preview te-component-preview-badge">'
                . '<span class="w-badge" data-tone="success">' . htmlspecialchars((string)__('已启用'), ENT_QUOTES, 'UTF-8') . '</span>'
                . '<span class="w-badge" data-tone="info">' . htmlspecialchars((string)__('后台'), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>',
            'button' => '<div class="te-component-preview te-component-preview-button">'
                . '<button type="button" class="w-button">' . $icons->render('bolt', 'sm') . ' '
                . htmlspecialchars((string)__('主要操作'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '<button type="button" class="w-button" data-tone="neutral" data-size="sm">' . htmlspecialchars((string)__('次要'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '</div>',
            'card' => '<div class="te-component-preview te-component-preview-card">'
                . '<article class="w-card"><header class="w-card__header"><h3 class="w-card__title">' . htmlspecialchars((string)__('数据卡片'), ENT_QUOTES, 'UTF-8') . '</h3>'
                . '<small>' . htmlspecialchars((string)__('用于组织内容'), ENT_QUOTES, 'UTF-8') . '</small></header>'
                . '<div class="w-card__body">' . htmlspecialchars((string)__('这里展示核心信息、摘要或操作入口。'), ENT_QUOTES, 'UTF-8') . '</div></article>'
                . '</div>',
            'dropdown' => '<div class="te-component-preview te-component-preview-dropdown">'
                . '<div class="w-menu-root" data-w-component="menu"><button type="button" class="w-button" data-tone="neutral" data-w-menu-trigger aria-haspopup="menu" aria-expanded="true">'
                . htmlspecialchars((string)__('选择操作'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '<div class="w-menu" data-w-menu-panel role="menu">'
                . '<a class="w-menu__item" role="menuitem" href="#">' . htmlspecialchars((string)__('查看详情'), ENT_QUOTES, 'UTF-8') . '</a>'
                . '<a class="w-menu__item" role="menuitem" href="#">' . htmlspecialchars((string)__('复制视图'), ENT_QUOTES, 'UTF-8') . '</a>'
                . '</div></div></div>',
            'form-group' => '<div class="te-component-preview te-component-preview-form-group">'
                . '<label class="w-field__label">' . htmlspecialchars((string)__('字段名称'), ENT_QUOTES, 'UTF-8') . '</label>'
                . '<input class="w-input" type="text" value="' . htmlspecialchars((string)__('管理员'), ENT_QUOTES, 'UTF-8') . '" placeholder="' . htmlspecialchars((string)__('请输入内容'), ENT_QUOTES, 'UTF-8') . '">'
                . '</div>',
            'loading' => '<div class="te-component-preview te-component-preview-loading">'
                . '<span class="w-spinner" aria-hidden="true"></span><span>' . htmlspecialchars((string)__('正在同步数据'), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>',
            'message' => '<div class="te-component-preview te-component-preview-message">'
                . '<div class="w-alert" data-tone="success">' . $icons->render('check', 'sm') . '<div><strong>' . htmlspecialchars((string)__('操作完成'), ENT_QUOTES, 'UTF-8') . '</strong>'
                . '<span>' . htmlspecialchars((string)__('数据已保存，可以继续编辑。'), ENT_QUOTES, 'UTF-8') . '</span></div></div>'
                . '</div>',
            'modal' => '<div class="te-component-preview te-component-preview-modal">'
                . '<div class="w-card"><header class="w-card__header"><strong>' . htmlspecialchars((string)__('确认发布'), ENT_QUOTES, 'UTF-8') . '</strong></header>'
                . '<div class="w-card__body">' . htmlspecialchars((string)__('公开后同站点后台用户可见。'), ENT_QUOTES, 'UTF-8') . '</div>'
                . '<footer class="w-card__footer"><button type="button" class="w-button" data-tone="neutral" data-size="sm">' . htmlspecialchars((string)__('取消'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '<button type="button" class="w-button" data-size="sm">' . htmlspecialchars((string)__('确认'), ENT_QUOTES, 'UTF-8') . '</button></footer></div>'
                . '</div>',
            'pagination' => '<div class="te-component-preview te-component-preview-pagination">'
                . '<nav aria-label="' . htmlspecialchars((string)__('分页'), ENT_QUOTES, 'UTF-8') . '"><ul class="w-pagination"><li class="w-pagination__item"><a class="w-pagination__link" href="#">' . htmlspecialchars((string)__('上一页'), ENT_QUOTES, 'UTF-8') . '</a></li><li class="w-pagination__item"><a class="w-pagination__link" href="#">1</a></li><li class="w-pagination__item"><a class="w-pagination__link" aria-current="page" href="#">2</a></li><li class="w-pagination__item"><a class="w-pagination__link" href="#">3</a></li><li class="w-pagination__item"><a class="w-pagination__link" href="#">' . htmlspecialchars((string)__('下一页'), ENT_QUOTES, 'UTF-8') . '</a></li></ul></nav>'
                . '</div>',
            'table' => '<div class="te-component-preview te-component-preview-table">'
                . '<table class="w-table"><thead><tr><th>' . htmlspecialchars((string)__('指标'), ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars((string)__('状态'), ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars((string)__('趋势'), ENT_QUOTES, 'UTF-8') . '</th></tr></thead>'
                . '<tbody><tr><td>' . htmlspecialchars((string)__('订单'), ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars((string)__('正常'), ENT_QUOTES, 'UTF-8') . '</td><td>+12%</td></tr>'
                . '<tr><td>' . htmlspecialchars((string)__('支付'), ENT_QUOTES, 'UTF-8') . '</td><td>' . htmlspecialchars((string)__('稳定'), ENT_QUOTES, 'UTF-8') . '</td><td>+4%</td></tr></tbody></table></div>',
            'tabs' => '<div class="te-component-preview te-component-preview-tabs">'
                . '<div class="w-tabs__list" role="tablist"><button type="button" class="w-tabs__tab" role="tab" aria-selected="true">' . htmlspecialchars((string)__('概览'), ENT_QUOTES, 'UTF-8') . '</button><button type="button" class="w-tabs__tab" role="tab" aria-selected="false">' . htmlspecialchars((string)__('设置'), ENT_QUOTES, 'UTF-8') . '</button></div>'
                . '<div class="w-tabs__panel" role="tabpanel">' . htmlspecialchars((string)__('这里展示核心信息、摘要或操作入口。'), ENT_QUOTES, 'UTF-8') . '</div>'
                . '</div>',
            default => '<div class="te-component-preview te-component-preview-generic"><strong>' . $name . '</strong><span>' . htmlspecialchars($widgetCode, ENT_QUOTES, 'UTF-8') . '</span></div>',
        };
    }

    private function normalizeWidgetPreviewCode(string $widgetCode): string
    {
        $normalized = strtolower(trim(str_replace('\\', '/', $widgetCode)));
        if ($normalized === '') {
            return '';
        }
        $parts = array_values(array_filter(explode('/', $normalized), static fn(string $part): bool => $part !== ''));
        return (string)end($parts);
    }

    private function isWidgetPreviewFallbackHtml(string $html): bool
    {
        $trimmed = trim($html);
        if ($trimmed === '') {
            return true;
        }
        if (str_contains($trimmed, 'widget-preview-placeholder') || str_contains($trimmed, 'widget-preview-error')) {
            return true;
        }

        $text = trim(html_entity_decode(strip_tags($trimmed), ENT_QUOTES, 'UTF-8'));
        return $text === '';
    }

    private function resolveThemeConfigIdentifyForLayout(
        ThemeLayout $widgetLayout,
        string $widgetModule,
        string $widgetType,
        string $widgetCode,
        string $area,
        array $config = []
    ): string {
        $config = $config ?: $widgetLayout->getWidgetConfig();
        $instanceId = trim((string)($config[ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY] ?? ''));
        if ($instanceId !== '') {
            return ThemeData::getWidgetInstanceIdentify($instanceId, $area);
        }

        return $this->resolveThemeConfigIdentify($widgetModule, $widgetType, $widgetCode, $area);
    }

    private function ensureWidgetI18nInstance(ThemeLayout $widgetLayout): array
    {
        $config = $widgetLayout->getWidgetConfig();
        $key = ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY;
        $instanceId = trim((string)($config[$key] ?? ''));
        if ($instanceId !== '') {
            return $config;
        }

        $nodeUid = strtolower(trim((string)$widgetLayout->getNodeUid()));
        if (preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) {
            $nodeUid = substr(hash('sha256', 'legacy-layout:' . (string)$widgetLayout->getLayoutId()), 0, 32);
        }
        $config[$key] = 'wi_' . $nodeUid;

        return $config;
    }

    /**
     * Materialize legacy dotted field names (for example slides.0.title)
     * into the visual schema without writing translation or layout storage.
     */
    private function materializeWidgetConfigPaths(array $configData, array $base = []): array
    {
        foreach ($configData as $key => $value) {
            $key = (string)$key;
            if ($key === '' || !str_contains($key, '.')) {
                if ($key !== '') {
                    $base[$key] = $value;
                }
                continue;
            }
            $segments = explode('.', $key);
            if (in_array('', $segments, true)) {
                continue;
            }
            $cursor =& $base;
            $last = array_pop($segments);
            foreach ($segments as $segment) {
                $segment = preg_match('/^(?:0|[1-9][0-9]*)$/D', $segment) === 1
                    ? (int)$segment
                    : $segment;
                if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                    $cursor[$segment] = [];
                }
                $cursor =& $cursor[$segment];
            }
            $last = preg_match('/^(?:0|[1-9][0-9]*)$/D', (string)$last) === 1
                ? (int)$last
                : (string)$last;
            $cursor[$last] = $value;
            unset($cursor);
        }

        return $base;
    }

    private function preserveWidgetI18nInstance(array $config, array $existingConfig): array
    {
        $key = ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY;
        if (!isset($config[$key]) && isset($existingConfig[$key])) {
            $config[$key] = $existingConfig[$key];
        }

        return $config;
    }

    /**
     * 预览用 HTML 清理：移除脚本与内联事件，防止弹窗等副作用
     */
    private function sanitizeWidgetPreviewHtml(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);

        $wrappedHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        if (function_exists('mb_encode_numericentity')) {
            $wrappedHtml = mb_encode_numericentity(
                $wrappedHtml,
                [0x80, 0x10FFFF, 0, 0xFFFF],
                'UTF-8'
            );
        }
        $doc->loadHTML($wrappedHtml, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $xpath = new \DOMXPath($doc);

        // 移除脚本与可提交表单控件；YouTube/Vimeo 等受信 iframe 保留，其余 iframe/embed 去掉。
        $blockedNodes = [];
        $blockedQuery = '//script | //link | //meta | //object | //embed | //frame | //frameset | //base | //form | //input | //textarea | //select | //option';
        foreach ($xpath->query($blockedQuery) as $node) {
            $blockedNodes[] = $node;
        }
        foreach ($xpath->query('//iframe') as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $src = (string)$node->getAttribute('src');
            if (!\Weline\Theme\Helper\VideoEmbedResolver::isTrustedEmbedSrc($src)) {
                $blockedNodes[] = $node;
                continue;
            }
            $node->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
            $node->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        }
        foreach ($blockedNodes as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach ($xpath->query('//style') as $node) {
            if (!$this->isSafeWidgetPreviewCss((string)$node->textContent)) {
                $node->parentNode?->removeChild($node);
            }
        }

        // 移除内联事件、危险 URL 和危险 CSS。
        $uriAttributes = ['href', 'src', 'xlink:href', 'action', 'formaction', 'poster'];
        foreach ($xpath->query('//*') as $node) {
            if (!$node->hasAttributes()) {
                continue;
            }
            $toRemove = [];
            foreach ($node->attributes as $attr) {
                $name = strtolower($attr->name);
                $value = trim((string)$attr->value);
                $compactValue = strtolower((string)preg_replace('/[\x00-\x1F\x7F\s]+/', '', $value));

                if (str_starts_with($name, 'on') || $name === 'srcdoc' || $name === 'form') {
                    $toRemove[] = $attr->name;
                    continue;
                }

                if (in_array($name, $uriAttributes, true)) {
                    $hasScheme = preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) === 1;
                    $allowedScheme = preg_match('/^(https?:|mailto:|tel:|ftp:)/i', $value) === 1;
                    $allowedDataImage = $this->isAllowedWidgetPreviewDataImageUri($value);
                    $blockedScheme = str_starts_with($compactValue, 'javascript:')
                        || str_starts_with($compactValue, 'vbscript:')
                        || (str_starts_with($compactValue, 'data:') && !$allowedDataImage);

                    if ($blockedScheme || ($hasScheme && !$allowedScheme && !$allowedDataImage)) {
                        $toRemove[] = $attr->name;
                    }

                    continue;
                }

                if ($name === 'style' && !$this->isSafeWidgetPreviewCss($value)) {
                    $toRemove[] = $attr->name;
                }
            }
            foreach ($toRemove as $attrName) {
                $node->removeAttribute($attrName);
            }
        }

        $body = $doc->getElementsByTagName('body')->item(0);
        $cleanHtml = '';
        if ($body) {
            foreach ($body->childNodes as $child) {
                $cleanHtml .= $doc->saveHTML($child);
            }
        }

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $cleanHtml;
    }

    private function isAllowedWidgetPreviewDataImageUri(string $value): bool
    {
        if (preg_match('/^data:image\/(?:png|gif|jpe?g|webp|bmp);base64,/i', $value) === 1) {
            return true;
        }

        // ThemeDemoCatalog demo placeholders use percent-encoded SVG data URIs.
        return preg_match('/^data:image\/svg\+xml(?:;charset=[^,]+)?,/i', $value) === 1;
    }

    private function isSafeWidgetPreviewCss(string $css): bool
    {
        $css = trim($css);
        if ($css === '') {
            return true;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css) === 1) {
            return false;
        }

        return preg_match('/@import\b|expression\s*\(|behavior\s*:|-moz-binding\s*:|url\s*\(\s*[\'"]?\s*(?:javascript|vbscript):|url\s*\(\s*[\'"]?\s*data:(?!image\/(?:png|gif|jpe?g|webp|bmp|svg\+xml);base64,)/i', $css) !== 1;
    }

    /**
     * 保存编译后的布局 (POST) - 将部件内容填充到插槽生成最终页面
     */
    public function postSaveCompiledLayout()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $data = $this->request->getParams();
            }
        } elseif (is_array($bodyParams) && !empty($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }
        $data = is_array($data) ? $data : [];

        $themeId = (int)($data['theme_id'] ?? 0);
        $layoutType = $data['layout_type'] ?? 'homepage';
        $layoutOption = $data['layout_option'] ?? 'default';
        $slotContents = $data['slot_contents'] ?? []; // 各插槽的部件内容
        $editorArea = PreviewContextService::AREA_FRONTEND;

        if (!$themeId) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => __('缺少主题ID'),
            ]), 'save_compiled_layout');
        }

        try {
            $typedContext = $this->requireLayoutWriteContext($data, $themeId, (string)$layoutType);
            $themeId = $typedContext->themeId;
            $layoutType = $typedContext->layoutType;
            $layoutOption = $typedContext->layoutOption;
            $editorArea = $typedContext->area;

            // Session 只用于受控预览渲染，不作为发布目标或运行时选择。
            $session = ObjectManager::getInstance(\Weline\Framework\Session\Session::class);
            $session->setData('preview_theme_id', $themeId);
            $session->setData('preview_theme_area', $editorArea);

            $this->assign('editor_mode', false);
            $this->assign('theme_id', $themeId);
            $this->assign('layout_type', $layoutType);
            
            // 设置 meta 数据，包含插槽内容
            $meta = [
                'showHeader' => true,
                'showFooter' => true,
            ];
            
            // 将插槽内容注入 meta
            foreach ($slotContents as $slotId => $content) {
                $meta[$slotId] = $content;
            }
            
            $this->assign('meta', $meta);
            
            $this->welineTheme->load($themeId);
            $html = $editorArea === PreviewContextService::AREA_FRONTEND
                ? $this->renderFrontendLayoutTemplateHtml($themeId, (string)$layoutType, (string)$layoutOption)
                : $this->renderUnifiedLayoutPreview($themeId, (string)$layoutType, (string)$layoutOption, $editorArea);

            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => true,
                'message' => __('Scope 草稿已编译预览，发布产物由 Release 生成'),
                'preview_html' => $html,
            ]), 'save_compiled_layout');
        } catch (\Exception $e) {
            return $this->dispatchThemeEditorResultAfter($this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]), 'save_compiled_layout');
        }
    }

    private function injectBackendStructuralSlots(string $html): string
    {
        if ($html === ''
            || (stripos($html, 'data-w-area="backend"') === false
                && stripos($html, "data-w-area='backend'") === false)
        ) {
            return $html;
        }
        if ($this->isDashboardPreviewLayout((string)$this->request->getParam('layout_type', ''))
            || stripos($html, 'data-dashboard-layout=') !== false
            || stripos($html, 'data-dashboard-layout-slots') !== false
        ) {
            return $html;
        }

        $definitions = [
            [
                'pattern' => '/<header\b(?=[^>]*\bid=(["\'])page-topbar\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-topbar', 'Backend Topbar', 'header'],
            ],
            [
                'pattern' => '/<div\b(?=[^>]*\bclass=(["\'])[^"\']*\btopnav\b[^"\']*\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-topnav', 'Backend Topnav', 'header'],
            ],
            [
                'pattern' => '/<div\b(?=[^>]*\bclass=(["\'])[^"\']*\bvertical-menu\b[^"\']*\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-sidebar', 'Backend Sidebar', 'sidebar'],
            ],
            [
                'pattern' => '/<main\b(?=[^>]*\bid=(["\'])main-content\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-content', 'Backend Content', 'content'],
            ],
            [
                'pattern' => '/<footer\b(?=[^>]*\bclass=(["\'])[^"\']*\bfooter\b[^"\']*\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-footer', 'Backend Footer', 'footer'],
            ],
            [
                'pattern' => '/<div\b(?=[^>]*\bclass=(["\'])[^"\']*\bright-bar\b[^"\']*\1)(?![^>]*\bdata-wslot=)[^>]*>/i',
                'attrs' => ['backend-right-sidebar', 'Backend Right Sidebar', 'right-sidebar'],
            ],
        ];

        foreach ($definitions as $definition) {
            $html = $this->injectSlotAttributesIntoFirstTag(
                $html,
                $definition['pattern'],
                $definition['attrs'][0],
                $definition['attrs'][1],
                $definition['attrs'][2]
            );
        }

        return $html;
    }

    private function isDashboardPreviewLayout(string $layoutType): bool
    {
        $layoutType = strtolower(trim($layoutType));
        $pageType = strtolower(trim((string)$this->request->getParam('page_type', '')));

        return $layoutType === ThemeLayout::PAGE_TYPE_DASHBOARD
            || $pageType === ThemeLayout::PAGE_TYPE_DASHBOARD;
    }

    private function renderDashboardEditorPreviewShell(string $content): string
    {
        if (trim($content) === '') {
            return '';
        }

        $themePreference = $this->resolveBackendPreviewThemePreference();
        $resolvedThemeMode = $themePreference === 'dark' ? 'dark' : 'light';
        $foundationUrl = $this->resolveUiAssetUrl('weline-foundation.css');
        $backendUrl = $this->resolveUiAssetUrl('weline-backend.css');
        $previewCssUrl = $this->resolveUiAssetUrl('pages/weline-theme-preview.css');
        $uiUrl = $this->resolveUiAssetUrl('weline-ui.js');
        $previewJsUrl = $this->resolveUiAssetUrl('pages/weline-theme-preview.js');
        $title = htmlspecialchars((string)__('后台仪表盘预览'), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN" data-w-area="backend" data-theme-preference="{$themePreference}" data-theme="{$resolvedThemeMode}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>
    <link rel="stylesheet" href="{$foundationUrl}">
    <link rel="stylesheet" href="{$backendUrl}">
    <link rel="stylesheet" href="{$previewCssUrl}" data-w-editor-preview-asset="style">
    <script type="module" src="{$uiUrl}"></script>
    <script type="module" src="{$previewJsUrl}" data-w-editor-preview-asset="script"></script>
</head>
<body>
    <main class="w-dashboard-preview">{$content}</main>
</body>
</html>
HTML;
    }

    /** Resolve the same persisted three-state preference used by backend shells. */
    private function resolveBackendPreviewThemePreference(): string
    {
        try {
            $themeConfig = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Backend\Api\View\BackendThemeConfigInterface::class);
            $preference = $themeConfig->getOriginThemeConfig('theme-mode-switch');
            if (is_string($preference) && in_array($preference, ['system', 'light', 'dark'], true)) {
                return $preference;
            }
        } catch (\Throwable) {
            // The editor shell retains the safe system fallback during bootstrap failures.
        }

        return 'system';
    }

    private function injectSlotAttributesIntoFirstTag(
        string $html,
        string $pattern,
        string $slotId,
        string $slotName,
        string $position
    ): string {
        $attrs = sprintf(
            ' data-wslot="%s" data-wslot-name="%s" data-wslot-accept="*" data-wslot-multiple="true" data-wslot-position="%s"',
            htmlspecialchars($slotId, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($slotName, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($position, ENT_QUOTES, 'UTF-8')
        );

        $updated = preg_replace_callback(
            $pattern,
            static function (array $matches) use ($attrs): string {
                return rtrim($matches[0], '>') . $attrs . '>';
            },
            $html,
            1
        );

        return is_string($updated) ? $updated : $html;
    }

    /**
     * 判断当前预览主题下是否存在指定布局文件（用于两阶段渲染时是否套 base）
     */
    private function getEditorJsonPayload(): array
    {
        // ThemeQueryProvider dispatches an inner HTTP request inside the outer
        // QueryBin request. For an inner GET, Request::getBodyParams() would
        // otherwise fall back to the outer QueryBin JSON body and mix transport
        // context (for example backend editor_area) into the typed editor input.
        $syntheticParams = $this->request->getData('__theme_editor_request_params');
        if (is_array($syntheticParams)) {
            return $this->prepareAssetEditorInput($syntheticParams);
        }

        $payload = [];
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams) && trim($bodyParams) !== '') {
            $decoded = json_decode($bodyParams, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        } elseif (is_array($bodyParams)) {
            $payload = $bodyParams;
        }

        $requestParams = $this->request->getParams();
        foreach ($requestParams as $key => $value) {
            if (!array_key_exists((string)$key, $payload)) {
                $payload[(string)$key] = $value;
            }
        }

        return $this->prepareAssetEditorInput($payload);
    }

    /** 后台消费入口在既有 ACL 后解析范围；原始请求声明不直接安装上下文。 */
    private function prepareAssetEditorInput(array $input): array
    {
        $raw = $input['editor_context'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            $raw = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }
        if (!is_array($raw) || !is_array($raw['scope'] ?? null)) { return $input; }
        return ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeAssetEditorRequestContext::class)->prepare(
            $input, fn(array $identity): string => $this->resolveEditorWebsiteDefaultLocale($identity),
        );
    }

    private function editorContextFromInput(array $input, ?string $resourceType = null): ThemeEditorContext
    {
        $resolved = ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeAssetEditorRequestContext::class)->resolve(
            $input, fn(array $identity): string => $this->resolveEditorWebsiteDefaultLocale($identity),
        );
        $application = $resolved['application'];
        if (\Weline\Framework\Runtime\ThemeApplicationContext::current($application->area, 'asset') === null) {
            $application->install();
        }
        return ObjectManager::getInstance(ThemeEditorContextFactory::class)->fromInput(
            $resolved['input'], $resourceType, $application,
        );
    }

    private function resolveEditorRequestTheme(string $editorArea, int $explicitThemeId = 0): WelineTheme
    {
        $context = $this->persistEditorContext([
            'frontend_theme_id' => (int)$this->request->getParam('frontend_theme_id', 0),
            'backend_theme_id' => (int)$this->request->getParam('backend_theme_id', 0),
            'editor_area' => $editorArea,
            'shell' => PreviewContextService::SHELL_THEME_EDITOR,
        ]);
        $themeId = $explicitThemeId > 0 ? $explicitThemeId : (int)$this->request->getParam('theme_id', 0);
        if (!$themeId) {
            $themeId = $this->getPreviewContextService()->getThemeIdForArea($editorArea, $context, true);
        }
        if (!$themeId) {
            throw new \RuntimeException((string)__('Missing theme ID'));
        }

        $theme = $this->loadThemeModel($themeId);
        if (!$theme?->getId()) {
            throw new \RuntimeException((string)__('Theme not found'));
        }

        return $theme;
    }

    private function getEditorLayoutOptionsByType(WelineTheme $theme, string $editorArea): array
    {
        /** @var ThemeResourceCatalog $catalog */
        $catalog = ObjectManager::getInstance(ThemeResourceCatalog::class);
        return $catalog->getLayouts($editorArea, $theme);
    }

    private function compactEditorLayoutOptions(array $layoutOptionsByType): array
    {
        $payload = [];
        foreach ($layoutOptionsByType as $layoutType => $options) {
            $layoutType = $this->normalizeLayoutType((string)$layoutType);
            foreach ((array)$options as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $value = $this->normalizeLayoutOption((string)($option['value'] ?? ''));
                if ($value === '') {
                    continue;
                }
                $meta = is_array($option['meta'] ?? null) ? $option['meta'] : [];
                $label = trim((string)($meta['name'] ?? $meta['title'] ?? ''));
                if ($label === '') {
                    $label = $this->humanizeLayoutOption($value);
                }
                $description = trim((string)($meta['description'] ?? ''));
                $payload[$layoutType][] = [
                    'value' => $value,
                    'label' => $label,
                    'description' => $description,
                    'file' => (string)($option['file'] ?? ''),
                ];
            }

            if (!empty($payload[$layoutType])) {
                usort($payload[$layoutType], static fn(array $left, array $right): int => strcmp(
                    (string)($left['label'] ?? $left['value'] ?? ''),
                    (string)($right['label'] ?? $right['value'] ?? '')
                ));
            }
        }

        return $payload;
    }

    private function mergeLayoutTypesWithEditorOptions(array $pageTypes, array $layoutOptionsByType, string $currentPageType): array
    {
        foreach ($layoutOptionsByType as $layoutType => $options) {
            $layoutType = $this->normalizeLayoutType((string)$layoutType);
            if ($layoutType === '' || isset($pageTypes[$layoutType])) {
                continue;
            }

            $pageTypes[$layoutType] = $this->humanizeLayoutType($layoutType);
        }

        if (!isset($pageTypes[$currentPageType])) {
            $pageTypes[$currentPageType] = $this->humanizeLayoutType($currentPageType);
        }

        return $pageTypes;
    }

    private function resolveSelectedLayoutOption(
        WelineTheme $theme,
        string $editorArea,
        string $layoutType,
        array $layoutOptionsByType,
        string $requestedLayoutOption = '',
        string $scope = PreviewContextService::DEFAULT_SCOPE
    ): string {
        $layoutType = $this->normalizeLayoutType($layoutType);
        $requestedLayoutOption = $this->normalizeLayoutOption($requestedLayoutOption);
        if ($requestedLayoutOption !== '' && $this->editorLayoutOptionExists($layoutOptionsByType, $layoutType, $requestedLayoutOption)) {
            return $requestedLayoutOption;
        }

        $savedLayoutOption = $this->getSavedLayoutOption($theme, $editorArea, $layoutType, $scope);
        if ($savedLayoutOption !== '' && $this->editorLayoutOptionExists($layoutOptionsByType, $layoutType, $savedLayoutOption)) {
            return $savedLayoutOption;
        }

        if ($this->editorLayoutOptionExists($layoutOptionsByType, $layoutType, 'default')) {
            return 'default';
        }

        $options = $layoutOptionsByType[$layoutType] ?? [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $value = $this->normalizeLayoutOption((string)($option['value'] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return $requestedLayoutOption !== '' ? $requestedLayoutOption : 'default';
    }

    private function editorLayoutOptionExists(array $layoutOptionsByType, string $layoutType, string $layoutOption): bool
    {
        $layoutType = $this->normalizeLayoutType($layoutType);
        $layoutOption = $this->normalizeLayoutOption($layoutOption);
        if ($layoutType === '' || $layoutOption === '') {
            return false;
        }

        foreach (($layoutOptionsByType[$layoutType] ?? []) as $option) {
            if (!is_array($option)) {
                continue;
            }
            if ($this->normalizeLayoutOption((string)($option['value'] ?? '')) === $layoutOption) {
                return true;
            }
        }

        return false;
    }

    private function getSavedLayoutOption(WelineTheme $theme, string $editorArea, string $layoutType, string $scope): string
    {
        $value = $this->readEditorLayoutOption($theme, $editorArea, $layoutType, $scope);
        return is_scalar($value) ? $this->normalizeLayoutOption((string)$value) : '';
    }

    private function readEditorLayoutOption(
        WelineTheme $theme,
        string $editorArea,
        string $layoutType,
        string $scope
    ): ?string {
        $editorArea = $this->getPreviewContextService()->normalizeArea($editorArea, PreviewContextService::AREA_FRONTEND);
        $layoutType = $this->normalizeLayoutType($layoutType);
        $effectiveScope = $this->resolveEditorEffectiveScope($theme, $editorArea, $scope);

        return $this->metaConfigRepository()->resolve(new MetaConfigIdentity(
            namespace: 'theme.' . $editorArea,
            configKey: 'layouts.' . $layoutType . '.value',
            scope: $effectiveScope,
            locale: WelineEnv::getLang() ?? 'zh_Hans_CN',
            identifyId: (string)$theme->getId(),
        ))?->value;
    }

    private function metaConfigRepository(): MetaConfigRepositoryInterface
    {
        $repository = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(MetaConfigRepositoryInterface::class);
        if (!$repository instanceof MetaConfigRepositoryInterface) {
            throw new \RuntimeException('Weline_Meta config repository provider is unavailable.');
        }

        return $repository;
    }

    private function resolveEditorEffectiveScope(WelineTheme $theme, string $editorArea, string $scope): string
    {
        $scope = trim($scope) !== '' ? trim($scope) : PreviewContextService::DEFAULT_SCOPE;

        try {
            /** @var PreviewThemeScopeService $previewThemeScopeService */
            $previewThemeScopeService = ObjectManager::getInstance(PreviewThemeScopeService::class);
            return $previewThemeScopeService->resolveEffectiveScope((int)$theme->getId(), $editorArea, $scope);
        } catch (\Throwable) {
            return $scope;
        }
    }

    private function normalizeLayoutType(string $layoutType): string
    {
        $layoutType = trim(str_replace('\\', '/', $layoutType), '/ ');
        return $layoutType !== '' ? $layoutType : ThemeLayout::PAGE_TYPE_HOME;
    }

    private function normalizeLayoutOption(string $layoutOption): string
    {
        return trim(str_replace('\\', '/', $layoutOption), '/ ');
    }

    private function humanizeLayoutType(string $layoutType): string
    {
        return ucwords(str_replace(['_', '-', '/'], ' ', $layoutType));
    }

    private function humanizeLayoutOption(string $layoutOption): string
    {
        if ($layoutOption === 'default') {
            return (string)__('Default');
        }

        return ucwords(str_replace(['_', '-', '/'], ' ', $layoutOption));
    }

    private function resolveLayoutConfigContext(): array
    {
        $previewContextService = $this->getPreviewContextService();
        $editorArea = $this->resolveRequestedEditorArea(PreviewContextService::AREA_FRONTEND);
        $layoutType = (string)$this->request->getParam('layout_type', $this->request->getParam('page_type', 'homepage'));
        $layoutOption = (string)$this->request->getParam('layout_option', 'default');
        $scope = (string)$this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE);
        $localeParam = $this->request->getParam('locale', null);
        $locale = $localeParam === null || $localeParam === '' ? null : (string)$localeParam;
        $typedPayload = $this->getEditorJsonPayload();
        $typedContext = null;
        if (array_key_exists('editor_context', $typedPayload)) {
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $typedContext = $this->editorContextFromInput(
                $typedPayload,
                $locale === null ? ThemeEditorContext::RESOURCE_META : ThemeEditorContext::RESOURCE_I18N,
            );
            $editorArea = $typedContext->area;
            $layoutType = $typedContext->layoutType;
            $layoutOption = $typedContext->layoutOption;
            $scope = $this->legacyScopeForEditorContext($typedContext);
            $locale = $typedContext->locale === 'default' ? null : $typedContext->locale;
        }

        $context = $this->persistEditorContext([
            'frontend_theme_id' => (int)$this->request->getParam('frontend_theme_id', 0),
            'backend_theme_id' => (int)$this->request->getParam('backend_theme_id', 0),
            'editor_area' => $editorArea,
            'scope' => $scope,
            'shell' => PreviewContextService::SHELL_THEME_EDITOR,
        ]);
        $themeId = $typedContext instanceof ThemeEditorContext
            ? $typedContext->themeId
            : (int)$this->request->getParam('theme_id', 0);
        if (!$themeId) {
            $themeId = $previewContextService->getThemeIdForArea($editorArea, $context, true);
        }
        if (!$themeId) {
            throw new \RuntimeException((string)__('Missing theme ID'));
        }

        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme->load($themeId);
        if (!$theme->getId()) {
            throw new \RuntimeException((string)__('Theme not found'));
        }

        return [$theme, $editorArea, $layoutType, $layoutOption, $scope, $locale];
    }

    private function buildLayoutConfigIdentify(string $layoutType, string $layoutOption): string
    {
        $layoutType = trim($layoutType) ?: 'homepage';
        $layoutOption = trim($layoutOption) ?: 'default';
        return 'layouts.' . $layoutType . '.' . str_replace(['/', '\\'], '.', $layoutOption);
    }

    private function buildTargetLayoutConfigIdentify(string $editorArea, string $layoutType, string $layoutOption): string
    {
        $payload = $this->getEditorJsonPayload();
        if (array_key_exists('editor_context', $payload)) {
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $context = $this->editorContextFromInput($payload, ThemeEditorContext::RESOURCE_META);
            /** @var ThemeMetaIdentityService $metaIdentityService */
            $metaIdentityService = ObjectManager::getInstance(ThemeMetaIdentityService::class);

            return $metaIdentityService->targetIdentify(
                $context->area,
                $context->targetType,
                $context->targetId,
                $context->layoutType,
                $context->layoutOption,
            );
        }
        $candidates = [
            ['target_type' => $payload['theme_layout_target_type'] ?? null, 'target_id' => $payload['theme_layout_target_id'] ?? null],
            ['target_type' => $payload['theme_layout_source_target_type'] ?? null, 'target_id' => $payload['theme_layout_source_target_id'] ?? null],
            ['target_type' => $payload['target_type'] ?? null, 'target_id' => $payload['target_id'] ?? null],
            ['target_type' => $payload['layout_lock_target_type'] ?? null, 'target_id' => $payload['layout_lock_target_id'] ?? null],
            ['target_type' => $payload['virtual_target_type'] ?? null, 'target_id' => $payload['virtual_target_id'] ?? null],
        ];
        /** @var ThemeTargetIdentityResolver $identityResolver */
        $identityResolver = ObjectManager::getInstance(ThemeTargetIdentityResolver::class);
        [$targetType, $targetId] = $identityResolver->resolveFirst($candidates);
        if ($targetType === '') {
            foreach ($candidates as $candidate) {
                $providedType = strtolower(trim((string)($candidate['target_type'] ?? '')));
                if ($providedType === '') {
                    continue;
                }
                if ($providedType === ThemeVirtualLayout::TARGET_GLOBAL) {
                    return '';
                }
                throw new \InvalidArgumentException((string)__('主题目标类型或 ID 无效。'));
            }
            return '';
        }

        /** @var ThemeMetaIdentityService $metaIdentityService */
        $metaIdentityService = ObjectManager::getInstance(ThemeMetaIdentityService::class);
        return $metaIdentityService->targetIdentify($editorArea, $targetType, $targetId, $layoutType, $layoutOption);
    }

    private function loadLayoutParamDefinitions(
        WelineTheme $theme,
        string $editorArea,
        string $layoutType,
        string $layoutOption,
        string $identify
    ): array {
        ThemeData::setCurrentTheme($theme);
        ThemeData::setCurrentArea($editorArea);

        $definitions = ThemeData::getParamDefinitions($identify);
        if (!empty($definitions)) {
            return $definitions;
        }

        $filePath = $this->resolveThemeLayoutFilePath((int)$theme->getId(), $editorArea, $layoutType, $layoutOption);
        if ($filePath === '') {
            return [];
        }

        $parsed = ComponentMetaParser::parse($filePath);
        if (empty($parsed['params']) || !is_array($parsed['params'])) {
            return [];
        }

        /** @var ParamDefinitionNormalizerInterface $normalizer */
        $normalizer = ObjectManager::getInstance(RuntimeProviderResolver::class)
            ->resolve(ParamDefinitionNormalizerInterface::class);
        if (!$normalizer instanceof ParamDefinitionNormalizerInterface) {
            throw new \RuntimeException('Weline_Meta param normalizer provider is unavailable.');
        }
        return $normalizer->normalizeParsedParamList($parsed['params']);
    }

    private function getLayoutConfigValues(
        WelineTheme $theme,
        string $identify,
        string $scope = 'default',
        ?string $locale = null,
        array $definitions = [],
        string $targetIdentify = ''
    ): array {
        ThemeData::setCurrentTheme($theme);
        $editorArea = $this->resolveRequestedEditorArea(PreviewContextService::AREA_FRONTEND);
        ThemeData::setCurrentArea($editorArea);

        if (empty($definitions)) {
            $definitions = ThemeData::getParamDefinitions($identify);
        }

        $stored = ThemeData::getFileParams($identify, $scope, $locale);
        $values = [];
        foreach ($definitions as $name => $definition) {
            $default = $definition['default'] ?? null;
            if (array_key_exists($name, $stored)) {
                $values[$name] = $stored[$name];
                continue;
            }

            $isTranslatable = \Weline\Widget\Api\Param\ParamDefinition::isTranslatable(
                is_array($definition) ? $definition : []
            );
            if ($isTranslatable && $locale !== null && $locale !== '') {
                $values[$name] = ThemeData::getParamTranslation($identify, (string)$name, $scope, $locale, is_scalar($default) ? (string)$default : null);
                continue;
            }

            $values[$name] = ThemeData::get($identify . '.param.' . $name . '.value', $default);
        }

        if ($targetIdentify !== '') {
            /** @var ThemeMetaIdentityService $metaIdentityService */
            $metaIdentityService = ObjectManager::getInstance(ThemeMetaIdentityService::class);
            $values = $metaIdentityService->mergeTargetOverrides($theme, $editorArea, $values, $targetIdentify, $definitions, $scope, $locale);
        }

        return $values;
    }

    /**
     * 主题编辑器语言列表：强制按当前 Scope 所属网站边界过滤，禁止泄露全局已安装语言全集。
     *
     * @param array<string,mixed>|null $scopeIdentity
     * @return list<array{code:string,name:string,flag:string}>
     */
    private function getInstalledLocalesPayload(?array $scopeIdentity = null): array
    {
        $displayLocale = \Weline\Framework\Env\WelineEnv::getLangLocal() ?? 'zh_Hans_CN';
        $websiteId = $this->resolveEditorWebsiteId($scopeIdentity);
        $websiteDefaultLocale = $this->resolveEditorWebsiteDefaultLocale($scopeIdentity);

        try {
            /** @var LocaleCatalogScopeResolver $scopeResolver */
            $scopeResolver = ObjectManager::getInstance(LocaleCatalogScopeResolver::class);
            $scope = $scopeResolver->resolve(
                isBackendArea: true,
                websiteId: $websiteId,
                injectedCodes: [],
                currentOverride: null,
                showRequestOverride: false,
                websiteIdAttr: $websiteId,
            );
            $languages = LanguageSwitcher::buildLanguagesFromCodes($scope->codes, $displayLocale);
        } catch (\Throwable) {
            return [];
        }

        $result = [];
        foreach ($scope->codes as $code) {
            $code = trim(str_replace('-', '_', (string)$code));
            if ($code === '') {
                continue;
            }
            $row = $languages[$code] ?? null;
            $result[] = [
                'code' => $code,
                'name' => is_array($row) ? (string)($row['name'] ?? $code) : $code,
                'flag' => is_array($row) ? (string)($row['flag'] ?? '') : '',
                'is_default' => $websiteDefaultLocale !== ''
                    && strcasecmp($code, $websiteDefaultLocale) === 0,
            ];
        }

        return $result;
    }

    /**
     * Website storefront default language for path-first canvas URLs.
     *
     * @param array<string,mixed>|null $scopeIdentity
     */
    private function resolveEditorWebsiteDefaultLocale(?array $scopeIdentity = null): string
    {
        if ($scopeIdentity === null) {
            $scopeIdentity = $this->resolveEditorScopeIdentityPayload();
        }
        $kind = is_array($scopeIdentity)
            ? strtolower(trim((string)($scopeIdentity['scope_kind'] ?? '')))
            : '';
        // website_id=0 is the system default site (valid), not "unset".
        $hasWebsiteScope = $kind !== '' && $kind !== ScopeIdentity::KIND_GLOBAL;
        $websiteId = $this->resolveEditorWebsiteId($scopeIdentity);
        try {
            if ($hasWebsiteScope && class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                $fromSnapshot = trim(str_replace(
                    '-',
                    '_',
                    (string)(\Weline\Websites\Data\WebsiteData::defaultLanguageForWebsite($websiteId) ?? '')
                ));
                if ($fromSnapshot !== '') {
                    return $fromSnapshot;
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                $fromCurrent = trim(str_replace(
                    '-',
                    '_',
                    (string)(\Weline\Websites\Data\WebsiteData::getDefaultLanguage() ?? '')
                ));
                if ($fromCurrent !== '') {
                    return $fromCurrent;
                }
            }
        } catch (\Throwable) {
        }

        try {
            $fromState = trim(str_replace('-', '_', (string)State::resolveWebsiteDefaultLanguage()));
            if ($fromState !== '') {
                return $fromState;
            }
        } catch (\Throwable) {
        }

        return \Weline\Framework\App\Env::default_LANGUAGE_CODE;
    }

    /**
     * @param array<string,mixed>|null $scopeIdentity
     */
    private function resolveEditorWebsiteId(?array $scopeIdentity = null): int
    {
        if ($scopeIdentity === null) {
            $scopeIdentity = $this->resolveEditorScopeIdentityPayload();
        }
        if (!is_array($scopeIdentity) || $scopeIdentity === []) {
            return 0;
        }

        $kind = strtolower(trim((string)($scopeIdentity['scope_kind'] ?? '')));
        if ($kind === ScopeIdentity::KIND_GLOBAL) {
            return 0;
        }
        if ($kind !== '') {
            return max(0, (int)($scopeIdentity['website_id'] ?? 0));
        }

        return 0;
    }

    /** @return array<string,mixed>|null */
    private function resolveEditorScopeIdentityPayload(): ?array
    {
        $websiteIdParam = $this->request->getParam('website_id');
        if ($websiteIdParam !== null && $websiteIdParam !== '') {
            $websiteCodeParam = \strtolower(\trim((string)$this->request->getParam('website_code', '')));

            return [
                'scope_kind' => ScopeIdentity::KIND_WEBSITE,
                'website_id' => max(0, (int)$websiteIdParam),
                'website_code' => $websiteCodeParam !== '' ? $websiteCodeParam : null,
                'store_code' => null,
                'channel_code' => null,
                'store_mode' => null,
                'context_version' => ScopeIdentity::CONTEXT_VERSION,
            ];
        }

        $payload = $this->getEditorJsonPayload();
        $identity = $payload['editor_context']['scope']['identity']
            ?? $payload['scope']['identity']
            ?? $payload['scope_identity']
            ?? null;
        if (is_array($identity) && $identity !== []) {
            return $identity;
        }

        try {
            $contextIdentity = RequestContext::scopeIdentity();
            if ($contextIdentity instanceof ScopeIdentity) {
                return $contextIdentity->toArray();
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function localeCatalog(): LocaleCatalogInterface
    {
        /** @var LocaleCatalogInterface $catalog */
        $catalog = ObjectManager::getInstance(LocaleCatalogInterface::class);
        return $catalog;
    }

    private function getThemeAiRequestPayload(): array
    {
        $keys = [
            'source_text',
            'source_locale',
            'target_locales',
            'field_key',
            'layout_id',
            'layout_type',
            'layout_option',
            'context',
            'stream',
        ];
        $payload = [];
        foreach ($keys as $key) {
            $payload[$key] = $this->request->getParam($key, null);
        }

        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (!array_key_exists((string)$key, $payload) || $payload[(string)$key] === null) {
                        $payload[(string)$key] = $value;
                    }
                }
            }
        }

        return $payload;
    }

    private function normalizeThemeAiLocaleList(mixed $value): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = preg_split('/\s*,\s*/', $trimmed) ?: [];
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $locales = [];
        foreach ($value as $locale) {
            if (!is_scalar($locale)) {
                continue;
            }
            $locale = trim((string)$locale);
            if ($locale !== '') {
                $locales[$locale] = $locale;
            }
        }

        return array_values($locales);
    }

    private function buildThemeConfigTranslationPrompt(
        string $sourceText,
        string $sourceLocale,
        array $targetLocales,
        string $fieldKey,
        string $layoutType,
        string $layoutOption,
        string $context
    ): string {
        $targetJson = json_encode(array_values($targetLocales), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $fieldLine = $fieldKey !== '' ? "字段路径：{$fieldKey}\n" : '';
        $layoutLine = $layoutType !== '' ? "布局类型：{$layoutType}\n" : '';
        $optionLine = $layoutOption !== '' ? "布局选项：{$layoutOption}\n" : '';
        $contextLine = $context !== '' ? "业务上下文：{$context}\n" : '';

        return "你是 Weline 主题可视化编辑器的配置翻译助手。\n"
            . "请把源文案翻译成目标语言，并且只返回一个 JSON 对象。\n"
            . "源语言：{$sourceLocale}\n"
            . "目标语言：{$targetJson}\n"
            . $fieldLine
            . $layoutLine
            . $optionLine
            . $contextLine
            . "规则：\n"
            . "1. JSON key 必须严格等于每个目标语言 code。\n"
            . "2. JSON value 必须是翻译后的字符串。\n"
            . "3. 保留 HTML 标签、属性、URL、id、class、数字、变量占位符、模板表达式和配置 token。\n"
            . "4. 只翻译用户可读文本，不输出解释、Markdown 或代码块。\n"
            . "源文案：\n<<<SOURCE\n{$sourceText}\nSOURCE\n";
    }

    private function parseThemeConfigTranslationResponse(string $response, array $targetLocales): array
    {
        $json = $this->extractThemeConfigTranslationJson($response);
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException((string)__('AI 翻译未返回有效 JSON。'));
        }

        $translations = [];
        foreach ($targetLocales as $locale) {
            if (!array_key_exists($locale, $decoded) || !is_scalar($decoded[$locale])) {
                continue;
            }
            $translations[$locale] = (string)$decoded[$locale];
        }

        if ($translations === []) {
            throw new \RuntimeException((string)__('AI 翻译未返回目标语言结果。'));
        }

        return $translations;
    }

    private function extractThemeConfigTranslationJson(string $response): string
    {
        $text = trim($response);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```[a-zA-Z0-9_-]*\s*/', '', $text) ?? $text;
            $text = preg_replace('/\s*```$/', '', $text) ?? $text;
            $text = trim($text);
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end >= $start) {
            return substr($text, $start, $end - $start + 1);
        }

        return $text;
    }

    private function resolveThemeLayoutFilePath(int $themeId, string $editorArea, string $layoutType, string $layoutOption = 'default'): string
    {
        if ($themeId <= 0) {
            return '';
        }

        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme->load($themeId);
        if (!$theme->getId()) {
            return '';
        }

        $modules = \Weline\Framework\App\Env::getInstance()->getModuleList();
        if (!isset($modules['Weline_Theme'])) {
            return '';
        }
        $ds = DS;
        $modulePath = rtrim($modules['Weline_Theme']['base_path'], $ds) . $ds . 'view' . $ds . 'theme' . $ds
            . $editorArea . $ds . 'layouts' . $ds . $layoutType . $ds . $layoutOption . '.phtml';
        /** @var ThemePathResolver $resolver */
        $resolver = ObjectManager::getInstance(ThemePathResolver::class);
        $resolved = $resolver->resolveThemeFile($modulePath, $theme);

        return $resolved !== '' && is_file($resolved) ? $resolved : '';
    }

    /**
     * 更新当前：只清当前布局 storefront slug 的 FPC，不发新版本。
     * 路由: /theme/backend/theme-editor/purge-current-storefront (POST)
     *
     * @return array{success:bool,message?:string,data?:array<string,mixed>}
     */
    public function purgeCurrentStorefrontPayload(): array
    {
        $data = $this->getVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => (string)__('请先选择主题'),
            ];
        }
        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            /** @var \Weline\Theme\Service\ThemeStorefrontSlugFpcPublisher $publisher */
            $publisher = ObjectManager::getInstance(\Weline\Theme\Service\ThemeStorefrontSlugFpcPublisher::class);
            $result = $publisher->purgeCurrentLayout($context, 'theme_editor_update_current');
            if (!$result['ok']) {
                return [
                    'success' => false,
                    'message' => (string)__('当前布局没有可清理的店面路径'),
                    'data' => $result,
                ];
            }

            return [
                'success' => true,
                'message' => (string)__('已更新当前页缓存'),
                'data' => $result,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function clearThemeCachePayload(): array
    {
        $data = $this->getVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));

        try {
            /** @var ThemeRuntimeCacheCleaner $cleaner */
            $cleaner = ObjectManager::getInstance(ThemeRuntimeCacheCleaner::class);
            $context = null;
            if ($themeId > 0) {
                try {
                    $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
                    if ($context->themeId > 0) {
                        $themeId = $context->themeId;
                    }
                } catch (\Throwable) {
                    $context = null;
                }
            }

            // BUG-181（2026-12-01）：原判据 $context->scope instanceof ScopeContext 恒假——
            // ThemeEditorContext::scope 是 final readonly ThemeContentScope（语义体系不同，
            // 永不可能是 SystemConfig ScopeContext），scoped 精确清除分支自类型换代以来
            // 从未执行过一次，手动清缓存永远落入 clearNonGlobalCaches 全站屠杀
            // （framework_non_global_pools CacheManager::clearAll 全场失效放大器）。
            // 修复与 publish 路径（上文 BUG-169 判例）同构：ThemeContentScope.storageScope
            // → ScopeIdentity → ScopeContext 转换链，转不出来才回退全站清。
            $scopedCleared = false;
            if ($context instanceof ThemeEditorContext) {
                try {
                    $scopeHierarchy = ObjectManager::getInstance(
                        \Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface::class
                    );
                    $scopeIdentity = $scopeHierarchy->fromStorageScope($context->scope->storageScope, true);
                    if ($scopeIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity) {
                        $result = $cleaner->clearScopedCaches(
                            $scopeHierarchy->contextFromIdentity($scopeIdentity),
                            $themeId > 0 ? $themeId : null,
                            'theme_editor_manual_clear',
                        );
                        $scopedCleared = true;
                    }
                } catch (\Throwable) {
                    $scopedCleared = false;
                }
            }
            if (!$scopedCleared) {
                $result = $cleaner->clearNonGlobalCaches(
                    $themeId > 0 ? $themeId : null,
                    'theme_editor_manual_clear',
                );
            }

            $this->clearVersionPreviewCaches($themeId > 0 ? $themeId : 0, false);

            return [
                'success' => true,
                'message' => (string)__('Theme cache cleared'),
                'data' => $result,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    public function postResetDraftResources()
    {
        $data = $this->getVersionRequestData();
        if ($this->wantsStandardPublishStream($data)) {
            $this->streamDraftResetResources($data);

            return;
        }

        return $this->fetchJson($this->resetDraftResourcesPayload($data));
    }

    /**
     * Stream draft-reset + solidify progress over SSE (SSH-style log lines included).
     *
     * @param array<string,mixed> $data
     */
    private function streamDraftResetResources(array $data): void
    {
        @\set_time_limit(0);
        @\ignore_user_abort(true);

        $sse = new SseWriter();
        $sse->setHeartbeatInterval(15)->start();
        // Emit immediately so the editor SSH terminal is not stuck on heartbeats
        // while requireLayoutWriteContext / solidify waits on locks.
        if ($sse->isAlive()) {
            $sse->sendEvent('start', [
                'step' => 'start',
                'message' => (string)__('开始重置当前编辑草稿'),
                'progress' => 1,
                'ssh' => '$ theme-editor reset-draft --stream=1',
            ]);
        }

        try {
            $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
            $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
            $resources = $data['resources'] ?? [];
            if (!\is_array($resources)) {
                $resources = [];
            }
            $layoutScope = (string)($data['layout_scope'] ?? ThemeEditorDraftResetService::LAYOUT_SCOPE_CURRENT);

            if ($themeId < 1) {
                $sse->sendEvent('error', [
                    'success' => false,
                    'message' => (string)__('Missing theme ID'),
                ]);
                $sse->close();

                return;
            }

            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'context',
                    'message' => (string)__('正在解析编辑上下文'),
                    'progress' => 3,
                    'ssh' => \sprintf('$ resolve-editor-context --theme=%d --layout=%s', $themeId, $pageType),
                ]);
            }
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $onProgress = static function (string $step, string $message, int $percent, array $extra = []) use ($sse): void {
                if (!$sse->isAlive()) {
                    return;
                }
                $sse->sendEvent('progress', [
                    'step' => $step,
                    'message' => $message,
                    'progress' => \max(0, \min(100, $percent)),
                    'ssh' => (string)($extra['ssh'] ?? ''),
                    'ssh_log' => \is_array($extra['ssh_log'] ?? null) ? \array_values($extra['ssh_log']) : [],
                ]);
            };

            /** @var ThemeEditorDraftResetService $resetService */
            $resetService = ObjectManager::getInstance(ThemeEditorDraftResetService::class);
            $result = $resetService->reset($context, $resources, $layoutScope, $onProgress);
            $this->clearVersionPreviewCaches($themeId);

            if ($sse->isAlive()) {
                $sse->sendEvent('done', [
                    'success' => true,
                    'message' => (string)__('Current draft resources reset'),
                    'progress' => 100,
                    'data' => $result,
                    'ssh_log' => $result['ssh_log'] ?? [],
                ]);
            }
            $sse->close();
        } catch (\Throwable $e) {
            if ($sse->isAlive()) {
                $sse->sendError(
                    $e->getMessage() !== '' ? $e->getMessage() : (string)__('重置失败'),
                    500,
                );
                $sse->close();
            }
        }
    }

    public function postFactoryReset()
    {
        return $this->fetchJson($this->factoryResetPayload());
    }

    /** @return array<string,mixed> */
    public function factoryResetPayload(): array
    {
        $data = $this->getEditorJsonPayload();
        $confirmation = (string)($data['confirmation'] ?? $this->request->getParam('confirmation', ''));

        try {
            /** @var ThemeFactoryResetService $reset */
            $reset = ObjectManager::getInstance(ThemeFactoryResetService::class);
            $result = $reset->resetAll($confirmation);
            \exec('php ' . BP . 'bin/w setup:upgrade -m Weline_Theme 2>&1', $output, $code);

            $reseed = [
                'seeded_page_types' => [],
                'published' => [],
            ];
            try {
                /** @var WelineTheme $themeModel */
                $themeModel = ObjectManager::getInstance(WelineTheme::class);
                $themes = $themeModel->clearQuery()->clearData()->select()->fetchArray();
                $themeId = 0;
                foreach (\is_array($themes) ? $themes : [] as $row) {
                    if (\is_array($row) && (int)($row[WelineTheme::schema_fields_ID] ?? 0) > 0) {
                        $themeId = (int)$row[WelineTheme::schema_fields_ID];
                        break;
                    }
                }
                if ($themeId > 0) {
                    /** @var DefaultLayoutSeeder $seeder */
                    $seeder = ObjectManager::getInstance(DefaultLayoutSeeder::class);
                    $seeded = $seeder->seedAllDefaultLayouts($themeId, true);
                    $reseed['seeded_page_types'] = $seeded;
                    /** @var ThemeRuntimeLayoutResolver $resolver */
                    $resolver = ObjectManager::getInstance(ThemeRuntimeLayoutResolver::class);
                    /** @var ThemeScopedWorkspaceInterface $workspace */
                    $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
                    foreach ($seeded as $pageType) {
                        $context = $resolver->buildContext($themeId, (string)$pageType, 'frontend', [
                            'layout_option' => 'default',
                            'scope' => 'default.default.default',
                            'target_type' => 'global',
                            'target_id' => 0,
                            'locale_code' => '',
                        ])->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
                        $state = $workspace->load($context, true);
                        $published = $workspace->publish(
                            $context,
                            (int)($state['revision'] ?? 0),
                            isset($state['expected_parent_release_id'])
                                ? (int)$state['expected_parent_release_id']
                                : null,
                            'system:factory-reset-reseed',
                            '',
                            'factory_reset_default_publish',
                        );
                        $reseed['published'][(string)$pageType] = [
                            'release_id' => $published['release_id'] ?? null,
                        ];
                    }
                }
            } catch (\Throwable $reseedError) {
                $reseed['error'] = $reseedError->getMessage();
            }

            return [
                'success' => true,
                'message' => __('Theme 已完全初始化'),
                'data' => $result + [
                    'setup_upgrade_exit_code' => $code,
                    'setup_upgrade_output' => \implode("\n", $output),
                    'reseed' => $reseed,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * Reset current editing draft materialization for selected resources.
     * Does not delete version history or call restoreOriginal().
     * BinQuery / editorRequest always uses this JSON path (includes ssh_log).
     * Live SSE progress is only available via postResetDraftResources + Accept stream.
     *
     * @param array<string,mixed>|null $data
     */
    public function resetDraftResourcesPayload(?array $data = null): array
    {
        $data = \is_array($data) ? $data : $this->getVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        $resources = $data['resources'] ?? [];
        if (!\is_array($resources)) {
            $resources = [];
        }
        $layoutScope = (string)($data['layout_scope'] ?? ThemeEditorDraftResetService::LAYOUT_SCOPE_CURRENT);

        if (!$themeId) {
            return [
                'success' => false,
                'message' => __('Missing theme ID'),
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            /** @var ThemeEditorDraftResetService $resetService */
            $resetService = ObjectManager::getInstance(ThemeEditorDraftResetService::class);
            $result = $resetService->reset($context, $resources, $layoutScope);
            $this->clearVersionPreviewCaches($themeId);

            return [
                'success' => true,
                'message' => __('Current draft resources reset'),
                'data' => $result,
                'ssh_log' => $result['ssh_log'] ?? [],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * Theme-switch / inherit gate: solidify current scope version without clearing drafts.
     * Prefer Accept: text/event-stream for live progress; JSON returns ssh_log for replay.
     */
    public function postSolidifyScopeVersion()
    {
        $data = $this->getVersionRequestData();
        if ($this->wantsStandardPublishStream($data)) {
            $this->streamSolidifyScopeVersion($data);

            return;
        }

        return $this->fetchJson($this->solidifyScopeVersionPayload($data));
    }

    /**
     * @param array<string,mixed>|null $data
     * @return array<string,mixed>
     */
    public function solidifyScopeVersionPayload(?array $data = null): array
    {
        $data = \is_array($data) ? $data : $this->getVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => (string)__('Missing theme ID'),
            ];
        }

        $sshLog = [];
        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType)
                ->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
            $sshLog[] = \sprintf(
                '$ theme-layout solidify --theme=%d --scope=%s --store-mode=%s --layout=%s',
                $context->themeId,
                $context->scope->storageScope,
                $context->scope->storeMode,
                $context->layoutType,
            );
            /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator $bake */
            $bake = ObjectManager::getInstance(
                \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class
            );
            $solidify = $bake->solidifyCurrentScopeVersion($context);
            $this->clearVersionPreviewCaches($context->themeId);
            $ok = !empty($solidify['ok']);
            $fingerprintCount = \is_array($solidify['fingerprints'] ?? null)
                ? \count($solidify['fingerprints'])
                : 0;
            $sshLog[] = $ok
                ? \sprintf(
                    'ok solidify theme_version_id=%d content_revision=%d fingerprints=%d',
                    (int)($solidify['theme_version_id'] ?? 0),
                    (int)($solidify['content_revision'] ?? 0),
                    $fingerprintCount,
                )
                : \sprintf('fail solidify reason=%s', (string)($solidify['reason'] ?? 'unknown'));

            return [
                'success' => $ok,
                'message' => $ok
                    ? (string)__('固化物重固完成')
                    : (string)__('固化物重固未完成：%{reason}', [
                        'reason' => (string)($solidify['reason'] ?? 'unknown'),
                    ]),
                'data' => [
                    'solidify' => $solidify,
                    'ssh_log' => $sshLog,
                ],
                'ssh_log' => $sshLog,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('固化失败'),
                'ssh_log' => $sshLog,
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException
                    ? $e->receipt()
                    : null,
            ];
        }
    }

    /**
     * Stream theme-switch solidify progress (no draft wipe).
     *
     * @param array<string,mixed> $data
     */
    private function streamSolidifyScopeVersion(array $data): void
    {
        @\set_time_limit(0);
        @\ignore_user_abort(true);

        $sse = new SseWriter();
        $sse->setHeartbeatInterval(15)->start();
        if ($sse->isAlive()) {
            $sse->sendEvent('start', [
                'step' => 'start',
                'message' => (string)__('开始固化当前作用域布局'),
                'progress' => 1,
                'ssh' => '$ theme-editor solidify-scope-version --stream=1',
            ]);
        }

        try {
            $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
            $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
            if ($themeId < 1) {
                $sse->sendEvent('error', [
                    'success' => false,
                    'message' => (string)__('Missing theme ID'),
                ]);
                $sse->close();

                return;
            }

            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'context',
                    'message' => (string)__('正在解析编辑上下文'),
                    'progress' => 8,
                    'ssh' => \sprintf('$ resolve-editor-context --theme=%d --layout=%s', $themeId, $pageType),
                ]);
            }
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType)
                ->withResource(ThemeEditorContext::RESOURCE_LAYOUT);

            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'solidify',
                    'message' => (string)__('正在重固当前作用域布局固化物（含 Filters 等默认注入）'),
                    'progress' => 35,
                    'ssh' => \sprintf(
                        '$ theme-layout solidify --theme=%d --scope=%s --store-mode=%s --layout=%s',
                        $context->themeId,
                        $context->scope->storageScope,
                        $context->scope->storeMode,
                        $context->layoutType,
                    ),
                ]);
            }

            /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator $bake */
            $bake = ObjectManager::getInstance(
                \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class
            );
            $solidify = $bake->solidifyCurrentScopeVersion($context);
            $this->clearVersionPreviewCaches($context->themeId);
            $ok = !empty($solidify['ok']);
            $fingerprintCount = \is_array($solidify['fingerprints'] ?? null)
                ? \count($solidify['fingerprints'])
                : 0;

            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => $ok ? 'solidify_done' : 'solidify_failed',
                    'message' => $ok
                        ? (string)__('固化物重固完成：version=%{version} fingerprints=%{count}', [
                            'version' => (int)($solidify['theme_version_id'] ?? 0),
                            'count' => $fingerprintCount,
                        ])
                        : (string)__('固化物重固未完成：%{reason}', [
                            'reason' => (string)($solidify['reason'] ?? 'unknown'),
                        ]),
                    'progress' => $ok ? 92 : 88,
                    'ssh' => $ok
                        ? \sprintf(
                            'ok solidify theme_version_id=%d content_revision=%d fingerprints=%d',
                            (int)($solidify['theme_version_id'] ?? 0),
                            (int)($solidify['content_revision'] ?? 0),
                            $fingerprintCount,
                        )
                        : \sprintf('fail solidify reason=%s', (string)($solidify['reason'] ?? 'unknown')),
                    'solidify' => $solidify,
                ]);
            }

            if (!$ok) {
                if ($sse->isAlive()) {
                    $sse->sendEvent('error', [
                        'success' => false,
                        'message' => (string)__('固化物重固未完成：%{reason}', [
                            'reason' => (string)($solidify['reason'] ?? 'unknown'),
                        ]),
                        'data' => ['solidify' => $solidify],
                    ]);
                    $sse->close();
                }

                return;
            }

            if ($sse->isAlive()) {
                $sse->sendEvent('done', [
                    'success' => true,
                    'message' => (string)__('固化物重固完成'),
                    'progress' => 100,
                    'data' => ['solidify' => $solidify],
                    'ssh' => 'done solidify-scope-version',
                ]);
            }
            $sse->close();
        } catch (\Throwable $e) {
            if ($sse->isAlive()) {
                $sse->sendError(
                    $e->getMessage() !== '' ? $e->getMessage() : (string)__('固化失败'),
                    500,
                );
                $sse->close();
            }
        }
    }

    private function hasEmptyCurrentRestoreVersion(int $themeId, string $pageType, array $identity = []): bool
    {
        $currentVersion = $this->versionService->getCurrentVersion($themeId, $pageType, $identity);
        if (!$currentVersion?->isRestoreType()) {
            return false;
        }

        return !$this->layoutSnapshotHasWidgets($currentVersion->getSnapshotData());
    }

    private function layoutSnapshotHasWidgets(array $layout): bool
    {
        foreach ($layout as $areaData) {
            if (is_array($areaData) && !empty($areaData['widgets'])) {
                return true;
            }
        }

        return false;
    }

    public function deleteVersionPayload(): array
    {
        $data = $this->getVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        $versionId = (int)($data['version_id'] ?? $this->request->getParam('version_id', 0));
        if (!$versionId || !$themeId) {
            return [
                'success' => false,
                'message' => __('Missing version ID'),
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $identity = $this->layoutIdentityFromEditorContext($context);
            $result = $this->versionService->deleteVersion(
                $versionId,
                $themeId > 0 ? $themeId : null,
                $themeId > 0 ? $pageType : null,
                $identity
            );

            return [
                'success' => $result,
                'message' => $result ? __('Version deleted') : __('Cannot delete current or published version'),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    private function getVersionRequestData(): array
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            return is_array($decoded) ? $decoded : [];
        }

        if (is_array($bodyParams) && $bodyParams !== []) {
            return $bodyParams;
        }

        $params = $this->request->getParams();
        return is_array($params) ? $params : [];
    }

    /**
     * @param array<string,mixed> $data
     * @return array{layout_option:string,scope:string,target_type:string,target_id:int,locale_code:string}
     */
    private function resolveVersionLayoutIdentity(array $data = []): array
    {
        $typedInput = $data;
        if (!array_key_exists('editor_context', $typedInput)) {
            $requestContext = $this->request->getParam('editor_context', null);
            if ($requestContext !== null && $requestContext !== '') {
                $typedInput['editor_context'] = $requestContext;
            }
        }
        if (array_key_exists('editor_context', $typedInput)) {
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $context = $this->editorContextFromInput($typedInput, ThemeEditorContext::RESOURCE_LAYOUT);
            $this->assertRawLayoutContextMatches($typedInput, $context);

            return $this->layoutIdentityFromEditorContext($context);
        }

        $layoutOption = trim((string)($data['layout_option'] ?? $this->request->getParam('layout_option', 'default')));
        $scope = trim((string)($data['scope'] ?? $this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE)));
        $localeCode = trim((string)(
            $data['locale_code']
            ?? $data['locale']
            ?? $this->request->getParam('locale_code', $this->request->getParam('locale', ''))
        ));
        $targetType = trim((string)(
            $data['theme_layout_target_type']
            ?? $data['theme_layout_source_target_type']
            ?? $data['virtual_target_type']
            ?? $data['layout_lock_target_type']
            ?? $this->request->getParam(
                'theme_layout_target_type',
                $this->request->getParam(
                    'theme_layout_source_target_type',
                    $this->request->getParam(
                        'virtual_target_type',
                        $this->request->getParam(
                            'layout_lock_target_type',
                            ThemeVirtualLayout::TARGET_GLOBAL
                        )
                    )
                )
            )
        ));
        $targetId = (int)(
            $data['theme_layout_target_id']
            ?? $data['theme_layout_source_target_id']
            ?? $data['virtual_target_id']
            ?? $this->request->getParam(
                'theme_layout_target_id',
                $this->request->getParam(
                    'theme_layout_source_target_id',
                    $this->request->getParam(
                        'virtual_target_id',
                        $this->request->getParam('layout_lock_target_id', 0)
                    )
                )
            )
        );

        return [
            'layout_option' => $layoutOption !== '' ? $layoutOption : 'default',
            'scope' => $scope !== '' ? $scope : PreviewContextService::DEFAULT_SCOPE,
            'target_type' => $targetType !== '' ? $this->normalizeVirtualLayoutTargetType($targetType) : ThemeVirtualLayout::TARGET_GLOBAL,
            'target_id' => max(0, $targetId),
            'locale_code' => $localeCode,
        ];
    }

    /**
     * @param array{layout_option:string,scope:string,target_type:string,target_id:int} $identity
     * @return array<string,mixed>
     */
    private function buildThemeLayoutRuntimeParams(array $identity): array
    {
        $scope = trim((string)($identity['scope'] ?? PreviewContextService::DEFAULT_SCOPE));
        $targetType = trim((string)($identity['target_type'] ?? ThemeVirtualLayout::TARGET_GLOBAL));
        $targetId = max(0, (int)($identity['target_id'] ?? 0));
        $params = [
            'scope' => $scope !== '' ? $scope : PreviewContextService::DEFAULT_SCOPE,
            'locale' => trim((string)($identity['locale_code'] ?? '')),
            'locale_code' => trim((string)($identity['locale_code'] ?? '')),
        ];

        if (!$this->hasConcreteThemeLayoutTarget($targetType, $targetId)) {
            return $params;
        }

        return $params + [
            'theme_layout_target_type' => $targetType,
            'theme_layout_target_id' => $targetId,
            'theme_layout_source_target_type' => $targetType,
            'theme_layout_source_target_id' => $targetId,
        ];
    }

    /**
     * @param array{layout_option:string,scope:string,target_type:string,target_id:int} $identity
     * @return array<string,mixed>
     */
    private function buildThemeLayoutEditorLockParams(array $identity): array
    {
        $params = $this->buildThemeLayoutRuntimeParams($identity);
        $targetType = trim((string)($identity['target_type'] ?? ThemeVirtualLayout::TARGET_GLOBAL));
        $targetId = max(0, (int)($identity['target_id'] ?? 0));
        if (!$this->hasConcreteThemeLayoutTarget($targetType, $targetId)) {
            return $params;
        }

        return $params + [
            'lock_layout' => 1,
            'lock_layout_context' => 1,
            'layout_lock_target_type' => $targetType,
            'target_id' => $targetId,
            'virtual_target_type' => $targetType,
            'virtual_target_id' => $targetId,
            'lock_source' => 'theme_preview',
        ];
    }

    private function clearVersionPreviewCaches(int $themeId = 0, bool $regenerateThemeCache = false): void
    {
        try {
            ObjectManager::getInstance(SlotRendererService::class)->clearCache();
        } catch (\Throwable) {
        }

        try {
            ControllerFetchFileBefore::clearRuntimeCache();
        } catch (\Throwable) {
        }

        ThemeData::clearCache();

        if ($themeId > 0) {
            try {
                $this->cacheGenerator->clearCache($themeId);
                if ($regenerateThemeCache) {
                    $this->cacheGenerator->generate($themeId);
                }
            } catch (\Throwable) {
            }
        }
    }

    private function hasConcreteThemeLayoutTarget(string $targetType, int $targetId): bool
    {
        $targetType = strtolower(trim($targetType));
        if ($targetType === '' || $targetType === ThemeVirtualLayout::TARGET_GLOBAL) {
            return false;
        }

        try {
            /** @var ThemeTargetTypeRegistry $targetTypeRegistry */
            $targetTypeRegistry = ObjectManager::getInstance(ThemeTargetTypeRegistry::class);
            $provider = $targetTypeRegistry->get($targetType);
            return $provider !== null && $provider->validate($targetId);
        } catch (\Throwable) {
            return $targetId > 0;
        }
    }

    /**
     * Publish editor-only theme config buckets alongside layout publication.
     *
     * Layout rows live in theme_layout, while translatable widget config is stored
     * in preview-scoped meta/i18n buckets. Both need to be promoted together.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function publishEditorPreviewScope(
        int $themeId,
        string $baseScope = PreviewContextService::DEFAULT_SCOPE,
        array $context = []
    ): array {
        $baseScope = trim($baseScope) !== '' ? trim($baseScope) : PreviewContextService::DEFAULT_SCOPE;
        $editorArea = $this->resolvePreviewScopeEditorArea($context);

        try {
            /** @var PreviewThemeScopeService $previewThemeScopeService */
            $previewThemeScopeService = ObjectManager::getInstance(PreviewThemeScopeService::class);
            $results = [];
            foreach ([
                $previewThemeScopeService->publishPreviewScope($themeId, $editorArea, $baseScope),
                $previewThemeScopeService->publishSessionPreviewScope($themeId, $editorArea, $baseScope),
            ] as $result) {
                $previewScope = (string)($result['preview_scope'] ?? '');
                if ($previewScope !== '') {
                    $results[$previewScope] = $result;
                }
            }

            return $this->mergePreviewScopePublishResults($results);
        } catch (\Throwable $throwable) {
            w_log_error('Theme editor preview scope publish failed: ' . $throwable->getMessage(), [], 'theme');
            return [
                'published_configs' => 0,
                'published_translations' => 0,
                'discarded_preview_configs' => 0,
                'discarded_preview_translations' => 0,
                'preview_scopes' => [],
                'error' => $throwable->getMessage(),
            ];
        }
    }

    /**
     * @param array<string,mixed> $context
     */
    private function resolvePreviewScopeEditorArea(array $context = []): string
    {
        $area = $this->request->getParam(
            'editor_area',
            $this->request->getParam(
                'preview_area',
                $context['editor_area'] ?? PreviewContextService::AREA_FRONTEND
            )
        );

        return $this->getPreviewContextService()->normalizeArea((string)$area, PreviewContextService::AREA_FRONTEND);
    }

    /**
     * @param array<string,array<string,mixed>> $results
     * @return array<string,mixed>
     */
    private function mergePreviewScopePublishResults(array $results): array
    {
        $merged = [
            'published_configs' => 0,
            'published_translations' => 0,
            'discarded_preview_configs' => 0,
            'discarded_preview_translations' => 0,
            'preview_scopes' => [],
        ];

        foreach ($results as $previewScope => $result) {
            $merged['preview_scopes'][] = $previewScope;
            foreach ([
                'published_configs',
                'published_translations',
                'discarded_preview_configs',
                'discarded_preview_translations',
            ] as $key) {
                $merged[$key] += (int)($result[$key] ?? 0);
            }
        }

        return $merged;
    }

    /**
     * Backend layout preview from the real backend layout template.
     * Frontend visual canvas must use the real storefront path
     * ({@see renderFrontendLayoutTemplateHtml}).
     */
    private function renderUnifiedLayoutPreview(
        int $themeId,
        string $layoutType,
        string $layoutOption,
        string $editorArea,
        array $context = []
    ): string {
        if ($editorArea === PreviewContextService::AREA_FRONTEND) {
            throw new \RuntimeException(
                (string)__('Frontend layout HTML must use the real layout template path.')
            );
        }

        $previousLayoutType = $this->layoutType;

        try {
            $this->layoutType = $layoutType;
            $this->request->setGet('layout_type', $layoutType);
            $this->request->setGet('layout_option', $layoutOption);
            $this->request->setGet('editor_area', $editorArea);
            $this->request->setGet('theme_id', (string)$themeId);
            $this->applyThemeLayoutRuntimeContextToRequest($context);
            if ((string)$this->request->getParam('status', '') === '') {
                $this->request->setGet('status', (string)($context['status'] ?? ThemeLayout::STATUS_DRAFT));
            }
            $versionId = (int)($context['version_id'] ?? $this->request->getParam('version_id', 0));
            if ($versionId > 0) {
                $this->request->setGet('version_id', (string)$versionId);
            }
            $this->request->setData('skip_view_file_cache', true);
            $typedEditorContext = $this->resolveControlledPreviewEditorContext(
                $context,
                $themeId,
                $layoutType,
                $layoutOption,
                $editorArea,
            );

            $this->assign('editor_mode', true);
            $this->assign('preview_mode', false); // 部件布尔：整页预览与店面保真，禁止 is-preview
            $this->assign('theme_id', $themeId);
            $this->assign('preview_context', $context);
            $this->assign('layout_type', $layoutType);
            $this->assign('layout_option', $layoutOption);
            if ($editorArea === PreviewContextService::AREA_BACKEND && $this->isDashboardPreviewLayout($layoutType)) {
                $this->assign('meta', [
                    'showHeader' => true,
                    'showSidebar' => true,
                    'showFooter' => true,
                    'showRightSidebar' => true,
                ]);

                // fetchModuleThemeHtml 不走 Controller::fetch_file_after，LayoutSlotRenderer 不会自动填槽。
                // 这里显式保留 Dashboard 布局 identity，并手动 processSlots，否则编辑器预览会变成空槽占位。
                $layoutIdentity = $this->resolveVersionLayoutIdentity($context);
                $this->applyThemeLayoutRuntimeContextToRequest(array_merge(
                    $context,
                    $this->buildThemeLayoutRuntimeParams($layoutIdentity)
                ));
                $this->request->setGet('page_type', ThemeLayout::PAGE_TYPE_DASHBOARD);
                $this->request->setGet('layout_type', ThemeLayout::PAGE_TYPE_DASHBOARD);
                $this->request->setGet('layout_option', $layoutOption !== '' ? $layoutOption : 'default');
                $status = (string)$this->request->getParam('status', ThemeLayout::STATUS_DRAFT);
                if ($status !== ThemeLayout::STATUS_DRAFT && $status !== ThemeLayout::STATUS_PUBLISHED) {
                    $status = ThemeLayout::STATUS_DRAFT;
                }
                $this->request->setGet('status', $status);

                // 直接编译框架提供的完整后台 Dashboard 外壳；当前预览主题仍通过 session
                // 提供颜色、静态资源与局部部件，避免依赖主题 6 自身复制布局文件。
                $this->layoutType = null;
                $html = (string)$this->getTemplate()->fetchModuleThemeHtml(
                    'Weline_Theme::theme/backend/layouts/dashboard/default.phtml'
                );

                /** @var SlotRendererService $slotRenderer */
                $slotRenderer = ObjectManager::getInstance(SlotRendererService::class);
                $slotRenderer->clearCache();

                if ($typedEditorContext instanceof ThemeEditorContext) {
                    /** @var ThemeScopedPreviewResolver $scopedPreview */
                    $scopedPreview = ObjectManager::getInstance(ThemeScopedPreviewResolver::class);
                    $rendered = $slotRenderer->processSlotsWithLayout(
                        $html,
                        $scopedPreview->resolveLayout($typedEditorContext, $status),
                        $status === ThemeLayout::STATUS_PUBLISHED,
                        $themeId,
                        PreviewContextService::AREA_BACKEND,
                    );
                    return $this->injectScopedPreviewAppearance(
                        $rendered,
                        $typedEditorContext,
                        $status,
                    );
                }

                return $slotRenderer->processSlots(
                    $html,
                    $themeId,
                    ThemeLayout::PAGE_TYPE_DASHBOARD,
                    $status,
                    PreviewContextService::AREA_BACKEND
                );
            }
            $this->applyThemeLayoutRuntimeContextToRequest(array_merge(
                $context,
                $this->buildThemeLayoutRuntimeParams($this->resolveVersionLayoutIdentity($context))
            ));
            $html = (string)$this->fetch(
                'Weline_Theme::theme/backend/layouts/' . $layoutType . '/' . $layoutOption . '.phtml'
            );

            return $typedEditorContext instanceof ThemeEditorContext
                ? $this->injectScopedPreviewAppearance(
                    $html,
                    $typedEditorContext,
                    (string)$this->request->getParam('status', ThemeLayout::STATUS_DRAFT),
                )
                : $html;
        } catch (\Throwable $throwable) {
            \Weline\Framework\App\Env::getInstance()->getLogger()?->error('[Theme Editor Layout Preview Failed]', [
                'theme_id' => $themeId,
                'editor_area' => $editorArea,
                'layout_type' => $layoutType,
                'layout_option' => $layoutOption,
                'exception' => $throwable,
            ]);
            return '';
        } finally {
            $this->layoutType = $previousLayoutType;
        }
    }

    /**
     * Resolve a server-validated typed context for controlled editor rendering.
     * Legacy preview requests return null and keep their compatibility path.
     */
    private function resolveControlledPreviewEditorContext(
        array $previewContext,
        int $themeId,
        string $layoutType,
        string $layoutOption,
        string $editorArea,
    ): ?ThemeEditorContext {
        $raw = $previewContext['editor_context'] ?? $this->request->getParam('editor_context', null);
        if ($raw === null || $raw === '') {
            return null;
        }
        /** @var ThemeEditorContextFactory $factory */
        $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
        $context = $this->editorContextFromInput(
            ['editor_context' => $raw],
            ThemeEditorContext::RESOURCE_LAYOUT,
        );
        if ($context->themeId !== $themeId
            || $context->layoutType !== $layoutType
            || $context->layoutOption !== $layoutOption
            || $context->area !== $editorArea
        ) {
            throw new \InvalidArgumentException('theme_scoped_preview_context_mismatch');
        }

        return $context;
    }

    private function injectScopedPreviewAppearance(
        string $html,
        ThemeEditorContext $context,
        string $status,
    ): string {
        $theme = clone $this->welineTheme;
        $theme->clearData()->clearQuery()->load($context->themeId);
        if ((int)$theme->getId() !== $context->themeId) {
            return $html;
        }
        /** @var ThemeScopedPreviewResolver $resolver */
        $resolver = ObjectManager::getInstance(ThemeScopedPreviewResolver::class);
        $style = $resolver->renderAppearanceStyle($context, $theme, $status);
        if ($style === '') {
            return $html;
        }
        $headEnd = \stripos($html, '</head>');
        if ($headEnd === false) {
            return $style . $html;
        }

        return \substr($html, 0, $headEnd) . $style . \substr($html, $headEnd);
    }

    private function applyThemeLayoutRuntimeContextToRequest(array $context): void
    {
        foreach ([
            'scope',
            'locale',
            'locale_code',
            'theme_layout_target_type',
            'theme_layout_target_id',
            'theme_layout_source_target_type',
            'theme_layout_source_target_id',
        ] as $key) {
            if (array_key_exists($key, $context) && $context[$key] !== '' && $context[$key] !== null) {
                $this->request->setGet($key, (string)$context[$key]);
            }
        }
    }

    private function resolveThemeLayoutExists(int $themeId, string $editorArea, string $layoutType, string $layoutOption = 'default'): bool
    {
        return $this->resolveThemeLayoutFilePath($themeId, $editorArea, $layoutType, $layoutOption) !== '';
    }

    /**
     * 渲染布局文件不存在的错误页面
     */
    private function renderLayoutNotFoundError(string $layoutType, string $layoutOption): string
    {
        $themePreference = $this->resolveBackendPreviewThemePreference();
        $resolvedThemeMode = $themePreference === 'dark' ? 'dark' : 'light';
        $safeLayoutType = htmlspecialchars($layoutType, ENT_QUOTES, 'UTF-8');
        $safeLayoutOption = htmlspecialchars($layoutOption, ENT_QUOTES, 'UTF-8');
        $foundationUrl = $this->resolveUiAssetUrl('weline-foundation.css');
        $backendUrl = $this->resolveUiAssetUrl('weline-backend.css');
        $previewCssUrl = $this->resolveUiAssetUrl('pages/weline-theme-preview.css');
        $uiUrl = $this->resolveUiAssetUrl('weline-ui.js');
        $icons = ObjectManager::getInstance(\Weline\Theme\Service\Ui\IconRegistry::class);
        $warningIcon = $icons->render('warning', 'xl', (string)__('警告'));
        $title = htmlspecialchars((string)__('布局不存在'), ENT_QUOTES, 'UTF-8');
        $description = htmlspecialchars((string)__('请求的布局模板文件未找到，请选择其他布局类型。'), ENT_QUOTES, 'UTF-8');
        $typeLabel = htmlspecialchars((string)__('布局类型'), ENT_QUOTES, 'UTF-8');
        $optionLabel = htmlspecialchars((string)__('布局选项'), ENT_QUOTES, 'UTF-8');
        $hint = htmlspecialchars((string)__('请在主题编辑器中选择有效的布局。'), ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<!DOCTYPE html>
<html lang="zh-CN" data-w-area="backend" data-theme-preference="{$themePreference}" data-theme="{$resolvedThemeMode}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>
    <link rel="stylesheet" href="{$foundationUrl}">
    <link rel="stylesheet" href="{$backendUrl}">
    <link rel="stylesheet" href="{$previewCssUrl}">
    <script type="module" src="{$uiUrl}"></script>
</head>
<body>
    <main class="w-theme-preview-error-shell">
        <article class="w-card w-theme-preview-error" role="alert">
            <div class="w-card__body">
                <span class="w-theme-preview-error__icon">{$warningIcon}</span>
                <h1 class="w-card__title">{$title}</h1>
                <p>{$description}</p>
                <div class="w-theme-preview-error__identity">
                    <strong>{$typeLabel}:</strong> {$safeLayoutType}<br>
                    <strong>{$optionLabel}:</strong> {$safeLayoutOption}
                </div>
                <p>{$hint}</p>
            </div>
        </article>
    </main>
</body>
</html>
HTML;
        return $html;
    }

    private function resolveUiAssetUrl(string $relative): string
    {
        if (preg_match('#^[a-z0-9][a-z0-9/.-]+$#', $relative) !== 1 || str_contains($relative, '..')) {
            throw new \InvalidArgumentException(__('Weline UI 资源路径无效'));
        }

        return htmlspecialchars(
            $this->getTemplate()->fetchTagSource('statics', 'Weline_Theme::ui/' . $relative),
            ENT_QUOTES,
            'UTF-8',
        );
    }

    /**
     * 获取插槽的原始内容（从published版本）
     * 
     * @param int $themeId 主题ID
     * @param string $pageType 页面类型
     * @param string $slotId 插槽ID
     * @param string $area 区域
     * @return string 原始HTML内容
     */
    private function getOriginalSlotContent(
        int $themeId,
        string $pageType,
        string $slotId,
        string $area,
        string $layoutType = 'homepage',
        string $layoutOption = 'default',
        array $identity = []
    ): string
    {
        try {
            $context = $this->buildThemeLayoutRuntimeParams($identity);
            // 根据 area 决定渲染哪个模板
            $fullHtml = '';
            if ($area === 'header') {
                $fullHtml = $this->renderPartialPreviewHtml($themeId, $pageType, 'header', $layoutOption, $context);
            } elseif ($area === 'footer') {
                $fullHtml = $this->renderPartialPreviewHtml($themeId, $pageType, 'footer', $layoutOption, $context);
            } else {
                $fullHtml = $this->renderLayoutPreviewHtml($themeId, $pageType, $layoutType, $layoutOption, $context);
            }
            
            if (empty($fullHtml)) {
                return '';
            }
            
            // 从渲染的HTML中提取指定插槽的内容
            return $this->extractSlotContentFromHtml($fullHtml, $slotId);
        } catch (\Exception $e) {
            return '';
        }
    }
    
    /**
     * Frontend layout HTML from the real layout template (storefront parity).
     * Replaces the deleted theme-preview/content shell used by getOriginalSlotContent /
     * compile-layout for frontend area.
     *
     * @param array<string, mixed> $context
     */
    private function renderFrontendLayoutTemplateHtml(
        int $themeId,
        string $layoutType,
        string $layoutOption,
        array $context = []
    ): string {
        try {
            $session = ObjectManager::getInstance(\Weline\Framework\Session\Session::class);
            $session->setData('preview_theme_id', $themeId);
            $session->setData('preview_theme_area', PreviewContextService::AREA_FRONTEND);
            $this->request->setGet('status', (string)($context['status'] ?? ThemeLayout::STATUS_DRAFT));
            $this->request->setGet('editor_area', PreviewContextService::AREA_FRONTEND);
            $this->request->setGet('layout_type', $layoutType);
            $this->request->setGet('layout_option', $layoutOption);
            $this->request->setGet('theme_id', (string)$themeId);
            $this->applyThemeLayoutRuntimeContextToRequest($context);

            $templatePath = "Weline_Theme::theme/frontend/layouts/{$layoutType}/{$layoutOption}.phtml";
            $this->assign('editor_mode', true);
            $this->assign('preview_mode', false);
            $this->assign('theme_id', $themeId);
            $this->assign('page_type', $layoutType);
            $this->assign('layout_type', $layoutType);
            $this->assign('layout_option', $layoutOption);
            if ($this->getTemplate()->getData('meta') === null) {
                $this->assign('meta', [
                    'showHeader' => true,
                    'showFooter' => true,
                ]);
            }

            $html = (string)$this->fetch($templatePath);

            return $html !== '' ? $html : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 渲染布局预览HTML（用于提取插槽内容）— 真实 frontend layout，非 content 壳。
     */
    private function renderLayoutPreviewHtml(int $themeId, string $pageType, string $layoutType, string $layoutOption, array $context = []): string
    {
        return $this->renderFrontendLayoutTemplateHtml($themeId, $layoutType, $layoutOption, $context);
    }
    
    /**
     * 渲染 partial 预览 HTML（header/footer 等独立区域）
     */
    private function renderPartialPreviewHtml(int $themeId, string $pageType, string $partialType, string $layoutOption, array $context = []): string
    {
        try {
            $templatePath = "Weline_Theme::theme/frontend/partials/{$partialType}/{$layoutOption}.phtml";
            $this->applyThemeLayoutRuntimeContextToRequest($context);
            
            $this->assign('editor_mode', true);
            $this->assign('preview_mode', false);
            $this->assign('theme_id', $themeId);
            $this->assign('page_type', $pageType);
            
            $html = $this->fetch($templatePath);
            
            return $html ?: '';
        } catch (\Exception $e) {
            return '';
        }
    }
    
    /**
     * 从HTML中提取指定插槽的内容
     */
    private function extractSlotContentFromHtml(string $html, string $slotId): string
    {
        try {
            // 使用DOMDocument解析HTML
            libxml_use_internal_errors(true);
            $dom = new \DOMDocument();
            
            // 添加UTF-8声明并加载HTML
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();
            
            // 查找插槽元素
            $xpath = new \DOMXPath($dom);
            $slotNodes = $xpath->query("//*[@data-wslot='{$slotId}']");
            
            if ($slotNodes->length === 0) {
                return '';
            }
            
            // 获取插槽的innerHTML
            $slotNode = $slotNodes->item(0);
            $innerHTML = '';
            foreach ($slotNode->childNodes as $child) {
                $innerHTML .= $dom->saveHTML($child);
            }
            
            // 去除UTF-8声明
            $innerHTML = str_replace('<?xml encoding="UTF-8">', '', $innerHTML);
            
            return $innerHTML;
        } catch (\Exception $e) {
            return '';
        }
    }

    // ==================== Scope 版本身份 API（Task 4；旧 versions/* 保留至 Task 6）====================

    /**
     * 列出 owner 的 sealed 历史、当前 P、当前 D/R。
     * 路由: /theme/backend/theme-editor/scope-versions (GET)
     */
    public function getScopeVersions()
    {
        return $this->fetchJson($this->getScopeVersionsPayload());
    }

    /**
     * @return array{success:bool,message?:string,data?:array<string,mixed>}
     */
    public function getScopeVersionsPayload(): array
    {
        $data = $this->getScopeVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        $limit = (int)($data['limit'] ?? $this->request->getParam('limit', 20));
        if ($limit < 1) {
            $limit = 20;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => __('缺少主题ID'),
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $owner = $this->themeVersionOwnerFromContext($context);
            $selection = $this->loadScopeVersionSelectionArray($owner);
            $resolver = ObjectManager::getInstance(ThemeVersionSelectionResolver::class);
            $publishedIdentity = null;
            $draftIdentity = null;
            if ($selection !== null && (int)($selection['published_version_id'] ?? 0) > 0) {
                $publishedIdentity = $resolver->resolvePublished($owner, $selection);
                $draftIdentity = $resolver->resolveDraft($owner, $selection);
            }

            $rows = $this->listScopeVersionRowsForOwner($owner, $limit);
            $sealed = [];
            $archivedOnly = [];
            $draftRow = null;
            foreach ($rows as $row) {
                $versionId = (int)($row['version_id'] ?? 0);
                $lifecycle = (string)($row['lifecycle'] ?? '');
                $entry = $this->normalizeScopeVersionListEntry($row, $selection);
                if ($lifecycle === ThemeScopeVersion::LIFECYCLE_DRAFT) {
                    $draftRow = $entry;
                    continue;
                }
                if ($lifecycle === ThemeScopeVersion::LIFECYCLE_SEALED) {
                    $sealed[] = $entry;
                    if ((string)($row['version_type'] ?? '') === ThemeScopeVersion::TYPE_AUTO_BACKUP
                        && $versionId !== (int)($selection['published_version_id'] ?? 0)
                    ) {
                        $archivedOnly[] = $entry;
                    }
                }
            }

            $publishedId = $publishedIdentity?->themeVersionId
                ?? (int)($selection['published_version_id'] ?? 0);
            $draftId = $draftIdentity?->themeVersionId
                ?? (int)($selection['draft_version_id'] ?? 0);
            $draftRevision = $draftIdentity?->contentRevision
                ?? (int)($draftRow['content_revision'] ?? 0);
            $nextNumber = 1;
            foreach ($rows as $row) {
                $nextNumber = \max($nextNumber, (int)($row['version_number'] ?? 0) + 1);
            }

            return [
                'success' => true,
                'message' => __('Scope 版本列表已加载'),
                'data' => [
                    'owner' => $owner->toArray(),
                    'selection' => $selection,
                    'selection_revision' => (int)($selection['selection_revision'] ?? 0),
                    'published_version_id' => $publishedId > 0 ? $publishedId : null,
                    'draft_version_id' => $draftId > 0 ? $draftId : null,
                    'draft_content_revision' => $draftRevision > 0 ? $draftRevision : null,
                    'current_version_id' => $draftId > 0 ? $draftId : ($publishedId > 0 ? $publishedId : null),
                    'versions' => $sealed,
                    'sealed_history' => $sealed,
                    'draft' => $draftRow,
                    'archived_only' => $archivedOnly,
                    'next_version_number' => $nextNumber,
                    'suggested_version_name' => 'v' . $nextNumber . '-new',
                    'theme_version_id' => isset($data['theme_version_id'])
                        ? (int)$data['theme_version_id']
                        : null,
                    'mode' => $this->normalizeScopeVersionMode($data['mode'] ?? null),
                    'content_revision' => isset($data['content_revision'])
                        ? (int)$data['content_revision']
                        : null,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * 按三种来源创建草稿。
     * 路由: /theme/backend/theme-editor/create-scope-draft (POST)
     */
    public function postCreateScopeDraft()
    {
        return $this->fetchJson($this->createScopeDraftPayload());
    }

    /**
     * @return array{success:bool,message?:string,data?:array<string,mixed>,conflict?:bool}
     */
    public function createScopeDraftPayload(): array
    {
        $data = $this->getScopeVersionRequestData();
        try {
            $context = $this->requireLayoutWriteContext($data, (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0)),
                (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME)));
            return \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityOwnerLock::write($this->themeVersionOwnerFromContext($context),
                fn(): array => $this->createScopeDraftPayloadLocked());
        } catch (\Throwable $error) {
            return ['success' => false, 'message' => $error->getMessage()];
        }
    }

    private function createScopeDraftPayloadLocked(): array
    {
        $data = $this->getScopeVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        $creationSourceKind = \trim((string)($data['creation_source_kind']
            ?? ThemeVersionPublicationInterface::CREATION_CONTINUE_CURRENT));

        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => __('缺少主题ID'),
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $owner = $this->themeVersionOwnerFromContext($context);
            // 写路径要求祖先基准：本级没有已发布版本时，用祖先 owner 的已发布版本做基准，
            // 否则新 scope 首次续编会直接报 create_draft_base_required（UC-08 缺口）。
            $selection = $this->loadScopeVersionSelectionArray($owner, true) ?? [
                'published_version_id' => 0,
                'draft_version_id' => null,
                'selection_revision' => 0,
            ];
            $publication = ObjectManager::getInstance(ThemeVersionPublicationService::class);

            $existingDraftId = (int)($selection['draft_version_id'] ?? 0);
            $existingRevision = 0;
            if ($existingDraftId > 0) {
                $existing = $this->loadScopeVersionRow($existingDraftId, $owner);
                $existingRevision = (int)($existing['content_revision'] ?? 0);
            }

            $baseVersionId = (int)($selection['base_version_id'] ?? $selection['published_version_id'] ?? 0);
            $options = [
                'existing_draft_version_id' => $existingDraftId,
                'existing_content_revision' => $existingRevision > 0 ? $existingRevision : 1,
                'published_version_id' => (int)($selection['published_version_id'] ?? 0),
                'base_version_id' => $baseVersionId,
                'source_theme_version_id' => (int)($data['source_theme_version_id'] ?? 0),
                'force_new' => !empty($data['force_new']),
            ];

            // Freeze a provable live source while it is still selected. Once
            // selection moves to the new draft, that source is history and a
            // missing old R must not be reconstructed from current data.
            $sourceId = $publication->draftSourceVersionId($creationSourceKind, $options);
            if ($sourceId > 0 && $creationSourceKind === ThemeVersionPublicationInterface::CREATION_CONTINUE_CURRENT) {
                $source = (clone ObjectManager::getInstance(ThemeScopeVersion::class))->clearData()->clearQuery()->load($sourceId);
                if ($source->getVersionId() < 1) { throw new \RuntimeException('theme_scope_version_source_missing'); }
                $sourceContext = ObjectManager::getInstance(\Weline\Theme\Service\ThemeRuntimeLayoutResolver::class)
                    ->buildContext($source->getThemeId(), $context->layoutType, $source->getArea(),
                        ['scope' => $source->getScope(), 'store_mode' => $source->getStoreMode(),
                            'layout_option' => $context->layoutOption, 'target_type' => $context->targetType, 'target_id' => $context->targetId]);
                \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityOwnerLock::write($source->toVersionIdentity(),
                    fn() => ObjectManager::getInstance(\Weline\Theme\Service\Version\ThemeVersionResourceSnapshotService::class)
                        ->captureCurrent($source, $sourceContext));
                $options['source_theme_version_id'] = $sourceId;
                if ($sourceId === $existingDraftId) { $options['existing_content_revision'] = $source->getContentRevision(); }
            }

            $allocatedCarry = ['chrome_nodes' => 0, 'decisions' => 0];
            if (
                $creationSourceKind !== ThemeVersionPublicationInterface::CREATION_CONTINUE_CURRENT
                || $existingDraftId < 1
                || !empty($options['force_new'])
            ) {
                $allocated = $this->allocateScopeVersionDraftRow(
                    $owner,
                    $creationSourceKind,
                    $options,
                    isset($data['version_name']) ? (string)$data['version_name'] : null,
                    isset($data['description']) ? (string)$data['description'] : null,
                );
                $options['allocated_version_id'] = $allocated['version_id'];
                $allocatedCarry = [
                    'chrome_nodes' => (int)($allocated['carried_chrome_nodes'] ?? 0),
                    'decisions' => (int)($allocated['carried_decisions'] ?? 0),
                ];
                if ($creationSourceKind === ThemeVersionPublicationInterface::CREATION_EXPLICIT_HISTORICAL) {
                    $options['source_theme_version_id'] = (int)($data['source_theme_version_id'] ?? 0);
                }
            }

            $result = $publication->createDraft($owner, $creationSourceKind, $options);
            if (empty($result['reused_existing_draft'])) {
                $this->persistScopeDraftSelection(
                    $owner,
                    $selection,
                    (int)$result['theme_version_id'],
                    (int)($result['content_revision'] ?? 1),
                );
            }

            $draft = (clone ObjectManager::getInstance(ThemeScopeVersion::class))->clearData()->clearQuery()->load((int)$result['theme_version_id']);
            ObjectManager::getInstance(\Weline\Theme\Service\Version\ThemeVersionResourceSnapshotService::class)
                ->captureCurrent($draft, $context, empty($result['reused_existing_draft']));
            $result['content_revision'] = $draft->getContentRevision();
            $solidify = ObjectManager::getInstance(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class)
                ->solidifyScopeVersion($context, (int)$result['theme_version_id']);
            if (empty($solidify['ok'])) {
                return [
                    'success' => false,
                    'code' => 'theme_scope_draft_solidify_failed',
                    'message' => (string)($solidify['reason'] ?? __('Scope 草稿固化失败')),
                    'data' => $result + [
                        'solidify' => $solidify,
                        'selection' => $this->loadScopeVersionSelectionArray($owner, true),
                    ],
                ];
            }

            $this->clearVersionPreviewCaches($context->themeId);

            return [
                'success' => true,
                'message' => __('Scope 草稿已创建'),
                'data' => $result + [
                    'selection' => $this->loadScopeVersionSelectionArray($owner, true),
                    'solidify' => $solidify,
                    // 基准来源单独暴露，便于验收「无本级覆盖者用祖先 owner」。
                    'base_version_id' => $baseVersionId,
                    'base_source_scope' => (string)($selection['base_source_scope'] ?? ''),
                    'base_inherited_from_ancestor' => !empty($selection['base_inherited']),
                    // 新版本行从基准版本承接到的内容量：0 表示空壳行（缺陷 B 的观测点）。
                    'carried_chrome_nodes' => $allocatedCarry['chrome_nodes'],
                    'carried_decisions' => $allocatedCarry['decisions'],
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * 封存当前 D 为命名 N=D，默认不上线（published=false）。
     * 路由: /theme/backend/theme-editor/save-scope-version (POST)
     */
    public function postSaveScopeVersion()
    {
        return $this->fetchJson($this->saveScopeVersionPayload());
    }

    /**
     * @return array{success:bool,message?:string,data?:array<string,mixed>,conflict?:bool}
     */
    public function saveScopeVersionPayload(): array
    {
        $data = $this->getScopeVersionRequestData();
        try {
            $context = $this->requireLayoutWriteContext($data, (int)($data['theme_id'] ?? 0), (string)($data['page_type'] ?? 'homepage'));
            $owner = $this->themeVersionOwnerFromContext($context);
            return \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityOwnerLock::write($owner, function () use ($data, $context, $owner): array {
                $selection = $this->loadScopeVersionSelectionArray($owner);
                $draftId = (int)($data['theme_version_id'] ?? $selection['draft_version_id'] ?? 0);
                $row = $this->loadScopeVersionRow($draftId, $owner);
                if ($row === null) { throw new \RuntimeException('theme_scope_version_not_found'); }
                $actual = (int)($row['content_revision'] ?? 0);
                $expected = (int)($data['expected_content_revision'] ?? $data['content_revision'] ?? $actual);
                if ($actual !== $expected) {
                    return ['success' => false, 'conflict' => true, 'message' => 'content_revision_cas_failed',
                        'data' => ['content_revision' => $actual, 'theme_version_id' => $draftId]];
                }
                $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
                if ($changes !== []) {
                    $saved = ObjectManager::getInstance(\Weline\Theme\Service\Scoped\ThemeScopedEditorSaveService::class)
                        ->save($context, $changes, $data + ['expected_content_revision' => $actual],
                            'backend-user:' . (string)($this->session->getUserId() ?? 0), (string)($this->session->getUsername() ?? ''));
                    $draftId = (int)$saved['theme_version_id'];
                    $actual = (int)$saved['content_revision'];
                }
                $version = (clone ObjectManager::getInstance(ThemeScopeVersion::class))->clearData()->clearQuery()->load($draftId);
                $initial = $version->getContentRevision() < 1;
                if ($initial) { $version->setContentRevision(1)->save(); }
                $snapshots = ObjectManager::getInstance(\Weline\Theme\Service\Version\ThemeVersionResourceSnapshotService::class);
                $snapshots->captureCurrent($version, $context, $initial);
                $actual = $version->getContentRevision();
                $this->clearVersionPreviewCaches($context->themeId);
                // 草稿只是编辑容器：保存不封存、不建版本、不烘焙产物。
                // 版本由「发布」生成（默认名 v{版本号}-new，用户可改）。
                return ['success' => true, 'message' => __('草稿已保存'),
                    'data' => [
                        'theme_version_id' => $draftId,
                        'content_revision' => $actual,
                        'lifecycle' => ThemeScopeVersion::LIFECYCLE_DRAFT,
                        'published' => false,
                        'selection' => $this->loadScopeVersionSelectionArray($owner),
                    ]];
            });
        } catch (\Throwable $error) {
            return ['success' => false, 'message' => $error->getMessage(),
                'saved_revision' => $error instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $error->receipt() : null];
        }
    }

    /**
     * 发布当前 D 或已有 sealed H。
     * 路由: /theme/backend/theme-editor/publish-scope-version (POST)
     * Prefer Accept: text/event-stream（或 stream=1）监视固化/编译进度；未就绪不得宣称发布成功。
     */
    public function postPublishScopeVersion()
    {
        $data = $this->getScopeVersionRequestData();
        // 发布只有 SSE 一种形态（用户口径 2026-11-02）：固化+多语编译耗时长，
        // 一次性 JSON 会撞代理读超时；进度必须持续外发。
        $this->streamPublishScopeVersion($data);

        return;
    }

    /**
     * Stream scope-version publish progress (seal → solidify/bake+locale compile → pointer flip).
     *
     * @param array<string,mixed> $data
     */
    private function streamPublishScopeVersion(array $data): void
    {
        @\set_time_limit(0);
        @\ignore_user_abort(true);

        $sse = new SseWriter();
        $sse->setHeartbeatInterval(15)->start();
        if ($sse->isAlive()) {
            $sse->sendEvent('start', [
                'step' => 'start',
                'message' => (string)__('开始发布主题版本'),
                'progress' => 1,
                'ssh' => '$ theme-editor publish-scope-version --stream=1',
            ]);
        }

        try {
            $onProgress = static function (
                string $step,
                string $message,
                int $percent,
                array $extra = [],
            ) use ($sse): void {
                if (!$sse->isAlive()) {
                    return;
                }
                $payload = [
                    'step' => $step,
                    'message' => $message,
                    'progress' => \max(0, \min(100, $percent)),
                ];
                if (isset($extra['ssh'])) {
                    $payload['ssh'] = (string)$extra['ssh'];
                }
                if (isset($extra['ssh_log']) && \is_array($extra['ssh_log'])) {
                    $payload['ssh_log'] = $extra['ssh_log'];
                }
                $sse->sendEvent('progress', $payload);
            };

            $result = $this->publishScopeVersionPayload($onProgress);
            if (empty($result['success'])) {
                if ($sse->isAlive()) {
                    $sse->sendEvent('error', [
                        'success' => false,
                        'code' => (string)($result['code'] ?? 'theme_scope_publish_failed'),
                        'message' => (string)($result['message'] ?? __('Publish failed')),
                        'data' => $result['data'] ?? null,
                        'conflict' => !empty($result['conflict']),
                    ]);
                    $sse->close();
                }

                return;
            }

            if ($sse->isAlive()) {
                $sse->sendEvent('progress', [
                    'step' => 'done',
                    'message' => (string)($result['message'] ?? __('Scope 版本已发布')),
                    'progress' => 100,
                    'ssh' => 'done publish-scope-version',
                ]);
                $sse->sendEvent('done', [
                    'success' => true,
                    'message' => (string)($result['message'] ?? __('Scope 版本已发布')),
                    'code' => (string)($result['code'] ?? 'theme_scope_publish_ok'),
                    'progress' => 100,
                    'data' => $result['data'] ?? null,
                ]);
                $sse->close();
            }
        } catch (\Throwable $e) {
            if ($sse->isAlive()) {
                $sse->sendError(
                    $e->getMessage() !== '' ? $e->getMessage() : (string)__('Publish failed'),
                    500,
                );
                $sse->close();
            }
        }
    }

    /**
     * @param callable(string,string,int,array):void|null $onProgress step, message, percent, extra
     * @return array{success:bool,message?:string,data?:array<string,mixed>,conflict?:bool,code?:string}
     */
    public function publishScopeVersionPayload(?callable $onProgress = null): array
    {
        $response = null;
        $owner = null;
        $versionId = 0;
        try {
            $data = $this->getScopeVersionRequestData();
            $context = $this->requireLayoutWriteContext($data, (int)($data['theme_id'] ?? 0), (string)($data['page_type'] ?? 'homepage'));
            $owner = $this->themeVersionOwnerFromContext($context);
            $published = \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityOwnerLock::write(
                $owner, function () use (&$response, &$versionId, $onProgress): array {
                    $connection = ObjectManager::getInstance(ThemeScopeVersion::class)->getConnection();
                    return ObjectManager::getInstance(\Weline\Framework\Database\Transaction\WriteIntentTransactionCoordinatorInterface::class)
                        ->runWrite($connection, function () use (&$response, &$versionId, $onProgress): array {
                            $response = $this->publishScopeVersionPayloadLocked($onProgress);
                            $versionId = (int)($response['data']['theme_version_id'] ?? 0);
                            if (empty($response['success'])) { throw new \RuntimeException((string)($response['message'] ?? 'theme_scope_publish_failed')); }
                            return $response;
                        });
                });
            // 事务提交后复核：版本确实已发布 + selection 指向它。事务被回滚时不得冒充成功。
            if (!empty($published['success']) && !$this->isScopeVersionReallyPublished($owner, $versionId)) {
                return [
                    'success' => false,
                    'code' => 'theme_scope_publish_not_committed',
                    'message' => __('发布未落库（事务回滚）：版本 %{1} 未标记为已发布', [(string)$versionId]),
                    'data' => ['theme_version_id' => $versionId],
                ];
            }
            return $published;
        } catch (\Throwable $error) {
            if (isset($context)) { ObjectManager::getInstance(ThemeScopeVersionService::class)->invalidateOwner($context->themeId,$context->scope->storageScope,$context->scope->storeMode,$context->area); }
            // 异常逃出事务（尤其 commit 阶段失败）时事务已整体回滚，闭包内赋值的
            // $response 是提交前的陈旧快照——原样返回会把失败发布冒充成成功
            // （实测：SSE 报 100%「已发布」但 selection 指针未翻动、版本行被回滚删除）。
            // 事务路径上任何异常都必须报失败；只有 success=false 的 $response 才可原样透传。
            if (is_array($response) && empty($response['success'])) {
                return $response;
            }
            // 展开异常链：RollbackOnlyException 的 previous 就是当初把事务标记为
            // 仅回滚的真因（ObserverExecutionPolicy::markCriticalFailure / 保存点守卫等），
            // 不展开永远只能看到「事务已标记为仅回滚」这句转述。
            $chain = [];
            $cursor = $error;
            $depth = 0;
            while ($cursor instanceof \Throwable && $depth < 8) {
                $chain[] = get_class($cursor) . ': ' . substr($cursor->getMessage(), 0, 300)
                    . ' @' . basename((string)$cursor->getFile()) . ':' . $cursor->getLine();
                $cursor = $cursor->getPrevious();
                $depth++;
            }
            return [
                'success' => false,
                'code' => 'theme_scope_publish_commit_failed',
                'message' => __('发布事务提交失败（已回滚）：%{1}', [implode(' <= ', $chain)]),
                'data' => [
                    'theme_version_id' => $versionId,
                    'exception' => get_class($error),
                    'chain' => $chain,
                ],
            ];
        }
    }

    /**
     * 发布是否真的落库。
     *
     * 权威是 `w_theme_scope_version_selection.published_version_id`（is_current/is_published
     * 是 legacy 兼容字段，不作判据——按它判会把成功发布误报成回滚）。
     */
    private function isScopeVersionReallyPublished(?ThemeVersionIdentity $owner, int $versionId): bool
    {
        if ($owner === null || $versionId < 1) {
            return false;
        }
        try {
            $version = (clone ObjectManager::getInstance(ThemeScopeVersion::class))
                ->clearData()->clearQuery()->load($versionId);
            if ((int)$version->getId() !== $versionId) {
                return false;
            }
            $selection = $this->loadScopeVersionSelectionArray($owner);

            return (int)($selection['published_version_id'] ?? 0) === $versionId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param callable(string,string,int,array):void|null $onProgress
     */
    private function publishScopeVersionPayloadLocked(?callable $onProgress = null): array
    {
        $emit = static function (string $step, string $message, int $percent, array $extra = []) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($step, $message, $percent, $extra);
            }
        };
        $data = $this->getScopeVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));

        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => __('缺少主题ID'),
            ];
        }

        try {
            $emit('gate', (string)__('检查发布条件'), 5, [
                'ssh' => \sprintf('$ publish-scope-version --theme=%d --layout=%s', $themeId, $pageType),
            ]);
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $owner = $this->themeVersionOwnerFromContext($context);
            $selection = $this->loadScopeVersionSelectionArray($owner) ?? [
                'published_version_id' => 0,
                'draft_version_id' => null,
                'selection_revision' => 0,
            ];
            $themeVersionId = (int)($data['theme_version_id']
                ?? $selection['draft_version_id']
                ?? $selection['published_version_id']
                ?? 0);
            if ($themeVersionId < 1) {
                return [
                    'success' => false,
                    'message' => __('缺少主题版本'),
                ];
            }

            $row = $this->loadScopeVersionRow($themeVersionId, $owner);
            if ($row === null) {
                throw new \RuntimeException('theme_scope_version_not_found');
            }
            $version = (clone ObjectManager::getInstance(ThemeScopeVersion::class))->clearData()->clearQuery()->load($themeVersionId);
            $snapshots = ObjectManager::getInstance(\Weline\Theme\Service\Version\ThemeVersionResourceSnapshotService::class);
            // Client content_revision=0 / absent means "unknown" (editor state not yet synced).
            // Only enforce CAS when the client asserts a positive revision.
            $clientContentRevision = isset($data['content_revision']) ? (int)$data['content_revision'] : 0;
            if ($clientContentRevision > 0 && $clientContentRevision !== (int)$row['content_revision']) {
                return ['success' => false, 'conflict' => true, 'message' => 'content_revision_cas_failed',
                    'data' => ['content_revision' => (int)$row['content_revision']]];
            }
            if ($snapshots->head($version->toVersionIdentity()) === null
                && (int)($selection['draft_version_id'] ?? 0) === $themeVersionId) {
                $snapshots->captureCurrent($version, $context);
                $row = $version->getData();
                $data['content_revision'] = $version->getContentRevision();
            }

            $mode = $this->normalizeScopeVersionMode($data['mode'] ?? null)
                ?? ((string)($row['lifecycle'] ?? '') === ThemeScopeVersion::LIFECYCLE_DRAFT
                    ? ThemeVersionIdentity::MODE_DRAFT
                    : ThemeVersionIdentity::MODE_FORMAL);
            $contentRevision = (int)($data['content_revision']
                ?? $row['content_revision']
                ?? 0);
            if ($contentRevision < 1) {
                $contentRevision = 1;
            }
            $identity = $owner->withVersion($themeVersionId, $mode, $contentRevision);

            // 发布前把 workspace 的最新草稿同步进版本快照。
            // 草稿保存可能只推进 workspace revision（4216），而版本快照仍指向旧 revision（4215），
            // 结果「发布成功但产物/前端不含新编辑」（2026-11-02 实测）。
            try {
                $wsState = ObjectManager::getInstance(\Weline\Theme\Api\Scoped\ThemeScopedWorkspaceInterface::class)
                    ->load($context, true);
                $wsRevision = (int)($wsState['draft_revision_id'] ?? 0);
                $wsPayload = $wsState['draft_payload'] ?? null;
                if ($wsRevision > 0 && \is_array($wsPayload) && $wsPayload !== []) {
                    $snap = $snapshots->read($version->toVersionIdentity(), $context);
                    if ($wsRevision > (int)($snap['draft_revision_id'] ?? 0)) {
                        $snapshots->advance($version->toVersionIdentity(), $context, [
                            'revision_id' => $wsRevision,
                            'draft_payload' => $wsPayload,
                            'changes' => ['layout:' . $context->layoutType => true],
                        ], 'publish_sync');
                        $version = (clone ObjectManager::getInstance(ThemeScopeVersion::class))
                            ->clearData()->clearQuery()->load($themeVersionId);
                        $contentRevision = \max(1, $version->getContentRevision());
                        $identity = $owner->withVersion($themeVersionId, $mode, $contentRevision);
                        $row = $version->getData();
                    }
                }
            } catch (\Throwable) {
                // 同步失败不阻断：仍按版本快照发布（结果由事务后复核判定是否真落库）。
            }

            $expectedSelectionRevision = \array_key_exists('expected_selection_revision', $data)
                ? (int)$data['expected_selection_revision']
                : (int)($selection['selection_revision'] ?? 0);
            $actualSelectionRevision = (int)($selection['selection_revision'] ?? 0);
            $publishSet = $data['publish_set'] ?? 'all';
            $publication = ObjectManager::getInstance(ThemeVersionPublicationService::class);
            // 「重选历史」只针对：目标版本已封存，且它**不是**当前正在编辑的那份草稿。
            // 正常流程是「保存版本(把 D 封存) → 发布」，此时 selection.draft_version_id 仍指向它，
            // 必须走 publish()：只有 publish() 会消费草稿、按 publish_set 生成 D'，并把
            // descendant_updates/descendant_conflicts 计入失效范围。若这里误判成「重选历史」，
            // 父发布既不生成后代 C' 也不做冲突判定（UC-08 写入端传播整体失效）。
            $isSelectHistory = $mode === ThemeVersionIdentity::MODE_FORMAL
                && (string)($row['lifecycle'] ?? '') === ThemeScopeVersion::LIFECYCLE_SEALED
                && (int)($selection['draft_version_id'] ?? 0) !== $themeVersionId;

            // CAS 预检：与 publish()/selectHistory() 同一判定，但放在封存与烘焙之前。
            // 冲突时不产生新版本、不落任何产物 —— 否则会为注定失败的发布留下孤儿文件。
            if ($expectedSelectionRevision >= 0 && $expectedSelectionRevision !== $actualSelectionRevision) {
                return [
                    'success' => false,
                    'conflict' => true,
                    'message' => 'selection_revision_cas_failed',
                    'data' => [
                        'ok' => false,
                        'conflict' => true,
                        'reason' => 'selection_revision_cas_failed',
                        'published_version_id' => (int)($selection['published_version_id'] ?? 0),
                        'draft_version_id' => (int)($selection['draft_version_id'] ?? 0),
                    ],
                ];
            }

            $draftResources = \is_array($data['draft_resources'] ?? null)
                ? $data['draft_resources']
                : ['layout:' . $context->layoutType, 'chrome', 'appearance', 'theme_binding'];
            $preparedPublished = \is_array($data['prepared_published_resources'] ?? null)
                ? $data['prepared_published_resources']
                : $draftResources;
            // 先算出「父这次发布了哪些资源」：后代传播要在 publish() 之前就知道变更集合。
            $publishResourcePlan = $publication->planPublishedResources([
                'publish_set' => $publishSet,
                'draft_resources' => $draftResources,
                'prepared_published_resources' => $preparedPublished,
            ]);

            $allocatedDraftPrimeId = 0;
            $draftPrime = null;
            if (!$isSelectHistory && is_array($publishSet)) {
                $prepared = $snapshots->preparePublication($version, $context, $publishSet,
                    $publishResourcePlan['remaining_draft_resources'] !== []);
                $version = $prepared['version'];
                $draftPrime = $prepared['draft_prime'];
                $allocatedDraftPrimeId = $draftPrime?->getVersionId() ?? 0;
                $contentRevision = $version->getContentRevision();
                $identity = $owner->withVersion($themeVersionId,$mode,$contentRevision);
            }

            // 顺序很重要：先封存 → 再烘焙产物 → 再分配 D' → 再算后代传播 → 再写资源快照 → 最后才翻转发布指针。
            // 指针可见即代表该版本的 formal 产物已存在于磁盘，读者不会读到「指向空目录」的版本。
            // 封存必须先做：chrome 目录由 lifecycle 推导，未封存会落到 draft 目录。
            $emit('seal', (string)__('封存发布版本'), 20, [
                'ssh' => \sprintf('$ seal-scope-version --version=%d --revision=%d', $themeVersionId, $contentRevision),
            ]);
            // 发布才生成版本：没给名字就用 `v{该草稿版本号}-new`，等用户改名。
            $publishVersionName = \trim((string)($data['version_name'] ?? ''));
            if ($publishVersionName === '') {
                $publishVersionName = 'v' . (int)($row['version_number'] ?? 0) . '-new';
            }
            $this->persistScopeVersionSealed(
                $themeVersionId,
                $owner,
                $contentRevision,
                $publishVersionName,
                isset($data['description']) ? (string)$data['description'] : null,
            );

            // 版本发布必须同时落 effective release：运行时按 release 读载荷，
            // 只翻 selection 会出现「发布成功、前端仍是旧内容」（2026-11-02 实测 2974）。
            try {
                $workspaceService = ObjectManager::getInstance(\Weline\Theme\Api\Scoped\ThemeScopedWorkspaceInterface::class);
                $wsState = $workspaceService->load($context, true);
                $wsRevisionNo = (int)($wsState['revision'] ?? 0);
                if ($wsRevisionNo > 0) {
                    $workspaceService->publish(
                        $context,
                        $wsRevisionNo,
                        ($wsState['expected_parent_release_id'] ?? null) === '' ? null : ($wsState['expected_parent_release_id'] ?? null),
                        'backend-user:' . (string)($this->session->getUserId() ?? 0),
                        (string)($this->session->getUsername() ?? ''),
                        'theme_scope_version_publish',
                    );
                }
            } catch (\Throwable) {
                // 已经封存；release 失败由后续 selection/前端验收判定，不在此吞掉成功结论。
            }

            // Gate: formal solidify + locale com_* compile must succeed before pointer flip.
            $emit('solidify', (string)__('正在固化并编译正式布局产物（含默认注入与多语编译）'), 40, [
                'ssh' => \sprintf(
                    '$ theme-layout bake-publish --theme=%d --version=%d --scope=%s --store-mode=%s',
                    $context->themeId,
                    $themeVersionId,
                    $context->scope->storageScope,
                    $context->scope->storeMode,
                ),
            ]);
            $bake = $this->bakePublishedScopeArtifacts($context, $themeVersionId, ['draft_prime_identity'=>$draftPrime?->toVersionIdentity()->toArray()]);
            if (empty($bake['ok'])) {
                // 补偿回滚：封存必须早于烘焙（chrome 目录由 lifecycle 推导），所以烘焙失败时
                // D 已经被封存。不回滚就等于「失败也把草稿消费掉了」，违反 UC-05 的
                // 「失败不消费草稿」。回滚后 selection 仍指向 D，用户可原样重试。
                $emit('solidify_failed', (string)__('固化物初始化未完成，已回滚封存，禁止发布'), 55, [
                    'ssh' => \sprintf('fail bake reason=%s', (string)($bake['reason'] ?? $bake['message'] ?? 'unknown')),
                ]);
                $this->restoreScopeVersionToDraft($themeVersionId, $owner, $contentRevision);
                return [
                    'success' => false,
                    'code' => 'theme_scope_publish_bake_failed',
                    'message' => (string)($bake['message'] ?? __('发布产物烘焙失败')),
                    'data' => ['bake' => $bake],
                ];
            }
            $fingerprintCount = \is_array($bake['fingerprints'] ?? null) ? \count($bake['fingerprints']) : 0;
            $emit('solidify_done', (string)__('固化物与编译已就绪：version=%{version} fingerprints=%{count}', [
                'version' => $themeVersionId,
                'count' => $fingerprintCount,
            ]), 70, [
                'ssh' => \sprintf(
                    'ok bake theme_version_id=%d fingerprints=%d',
                    $themeVersionId,
                    $fingerprintCount,
                ),
            ]);

            // 后代传播：重选历史（selectHistory）不改父版本内容，因此不做传播。
            $descendants = ['plan' => [], 'updates' => [], 'conflicts' => [], 'fallback' => [], 'prepared' => []];
            if (!$isSelectHistory) {
                $emit('descendants', (string)__('传播后代作用域版本'), 78, [
                    'ssh' => '$ propagate-scope-version-descendants',
                ]);
                $descendants = $this->propagateScopeVersionDescendants(
                    $context,
                    $owner,
                    $themeVersionId,
                    (int)($selection['published_version_id'] ?? 0),
                    $publishResourcePlan['published_resources'],
                    $bake,
                );
            }

            $emit('publish_pointer', (string)__('翻转已发布版本指针'), 88, [
                'ssh' => $isSelectHistory
                    ? \sprintf('$ select-history --version=%d', $themeVersionId)
                    : \sprintf('$ publish-pointer --version=%d', $themeVersionId),
            ]);
            if ($isSelectHistory) {
                $result = $publication->selectHistory($identity, [
                    'expected_selection_revision' => $expectedSelectionRevision,
                    'actual_selection_revision' => $actualSelectionRevision,
                    'current_draft_version_id' => $selection['draft_version_id'] ?? null,
                ]);
            } else {
                $result = $publication->publish($identity, [
                    'expected_selection_revision' => $expectedSelectionRevision,
                    'actual_selection_revision' => $actualSelectionRevision,
                    'publish_set' => $publishSet,
                    'draft_resources' => $draftResources,
                    'prepared_published_resources' => $preparedPublished,
                    'allocated_draft_prime_id' => $allocatedDraftPrimeId,
                    'current_published_version_id' => (int)($selection['published_version_id'] ?? 0),
                    'current_draft_version_id' => (int)($selection['draft_version_id'] ?? 0),
                    'sealed_content_revision' => $contentRevision,
                    // 后代分类结果交给规划器统一计算失效范围（父 + 实际更新的后代）。
                    'descendant_updates' => $descendants['updates'],
                    'descendant_conflicts' => $descendants['conflicts'],
                ]);
            }

            if (!empty($result['conflict']) || (isset($result['ok']) && $result['ok'] === false)) {
                return [
                    'success' => false,
                    'conflict' => !empty($result['conflict']),
                    'message' => (string)($result['reason'] ?? __('发布冲突')),
                    'data' => $result,
                ];
            }

            $emit('snapshots', (string)__('落库发布资源快照'), 94, [
                'ssh' => '$ persist-version-resource-snapshots',
            ]);
            $snapshots = $this->persistVersionResourceSnapshots(
                $context,
                $owner,
                $themeVersionId,
                (int)($result['content_revision'] ?? $contentRevision),
                $result,
                \is_array($bake['fingerprints'] ?? null) ? $bake['fingerprints'] : [],
            );
            if (empty($snapshots['ok'])) {
                return [
                    'success' => false,
                    'code' => 'theme_scope_publish_snapshot_failed',
                    'message' => (string)($snapshots['message'] ?? __('发布资源快照落库失败')),
                    'data' => $result + ['bake' => $bake, 'snapshots' => $snapshots],
                ];
            }

            $this->persistScopePublishSelection($owner, $selection, $result);
            // 后代指针最后翻转：此时父与全部 C' 候选都已就绪（先备齐再切）。
            $this->persistDescendantSelections($descendants, $selection);

            $emit('clear_cache', (string)__('清理版本预览缓存'), 97, [
                'ssh' => \sprintf('$ clear-version-preview-caches --theme=%d', $context->themeId),
            ]);
            $this->clearVersionPreviewCaches($context->themeId, true);

            $emit('finalize_ok', (string)__('发布固化与编译已完成'), 99, [
                'ssh' => 'ok publish-scope-version',
            ]);

            return [
                'success' => true,
                'message' => __('Scope 版本已发布'),
                'code' => 'theme_scope_publish_ok',
                'data' => $result + [
                    'selection' => $this->loadScopeVersionSelectionArray($owner),
                    'artifacts' => $bake,
                    'snapshots' => $snapshots,
                    'descendants' => $descendants,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * 备份当前编辑状态后，在新草稿恢复包默认值。
     * 路由: /theme/backend/theme-editor/restore-scope-defaults (POST)
     */
    public function postRestoreScopeDefaults()
    {
        return $this->fetchJson($this->restoreScopeDefaultsPayload());
    }

    /**
     * @return array{success:bool,message?:string,data?:array<string,mixed>}
     */
    public function restoreScopeDefaultsPayload(): array
    {
        $data = $this->getScopeVersionRequestData();
        $themeId = (int)($data['theme_id'] ?? $this->request->getParam('theme_id', 0));
        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));

        if ($themeId < 1) {
            return [
                'success' => false,
                'message' => __('缺少主题ID'),
            ];
        }

        try {
            $context = $this->requireLayoutWriteContext($data, $themeId, $pageType);
            $owner = $this->themeVersionOwnerFromContext($context);
            $selection = $this->loadScopeVersionSelectionArray($owner) ?? [
                'published_version_id' => 0,
                'draft_version_id' => null,
                'selection_revision' => 0,
            ];
            $publishedId = (int)($selection['published_version_id'] ?? 0);
            $existingDraftId = (int)($selection['draft_version_id'] ?? 0);
            $publication = ObjectManager::getInstance(ThemeVersionPublicationService::class);

            $autoBackup = null;
            if ($existingDraftId > 0) {
                $draftRow = $this->loadScopeVersionRow($existingDraftId, $owner);
                $revision = (int)($draftRow['content_revision'] ?? 1);
                if ($revision < 1) {
                    $revision = 1;
                }
                $autoBackup = $publication->seal(
                    $owner->withVersion($existingDraftId, ThemeVersionIdentity::MODE_DRAFT, $revision),
                    ['published_version_id' => $publishedId],
                );
                $this->persistScopeVersionSealed(
                    $existingDraftId,
                    $owner,
                    $revision,
                    (string)__('自动备份'),
                    (string)__('恢复默认前自动备份'),
                );
                // Mark as auto_backup for archive listing.
                try {
                    /** @var ThemeScopeVersion $model */
                    $model = ObjectManager::getInstance(ThemeScopeVersion::class);
                    $model->clearQuery()->clearData()->load($existingDraftId);
                    if ($model->getVersionId() === $existingDraftId) {
                        $model->setVersionType(ThemeScopeVersion::TYPE_AUTO_BACKUP)->save();
                    }
                } catch (\Throwable) {
                }
            }

            $allocated = $this->allocateScopeVersionDraftRow(
                $owner,
                ThemeVersionPublicationInterface::CREATION_PACKAGE_DEFAULTS,
                [
                    'published_version_id' => $publishedId,
                    'existing_draft_version_id' => $existingDraftId,
                ],
                (string)__('原始布局'),
                (string)__('已恢复到包默认'),
            );
            $created = $publication->createDraft(
                $owner,
                ThemeVersionPublicationInterface::CREATION_PACKAGE_DEFAULTS,
                [
                    'allocated_version_id' => $allocated['version_id'],
                    'existing_draft_version_id' => $existingDraftId,
                    'published_version_id' => $publishedId,
                    'base_version_id' => $publishedId,
                ],
            );
            $this->persistScopeDraftSelection(
                $owner,
                $selection,
                (int)$created['theme_version_id'],
                (int)($created['content_revision'] ?? 1),
            );

            $this->clearVersionPreviewCaches($context->themeId);
            ObjectManager::getInstance(SlotRendererService::class)->clearCache();

            return [
                'success' => true,
                'message' => __('已恢复 Scope 默认值'),
                'data' => [
                    'auto_backup' => $autoBackup,
                    'draft' => $created,
                    'published_version_id' => $publishedId > 0 ? $publishedId : null,
                    'selection' => $this->loadScopeVersionSelectionArray($owner),
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /** @param array<string,mixed> $data */
    private function getScopeVersionRequestData(): array
    {
        $payload = $this->getEditorJsonPayload();
        if ($payload !== []) {
            return $payload;
        }

        return $this->getVersionRequestData();
    }

    private function themeVersionOwnerFromContext(ThemeEditorContext $context): ThemeVersionIdentity
    {
        $storeMode = \trim((string)$context->scope->storeMode);

        return new ThemeVersionIdentity(
            themeId: $context->themeId,
            canonicalScope: (string)$context->scope->storageScope,
            storeMode: $storeMode !== '' ? $storeMode : 'normal',
            area: $context->area,
        );
    }

    private function normalizeScopeVersionMode(mixed $mode): ?string
    {
        $mode = \is_string($mode) ? \trim($mode) : '';
        if ($mode === '') {
            return null;
        }
        if (!\in_array($mode, ThemeVersionIdentity::MODES, true)) {
            throw new \InvalidArgumentException('theme_scope_version_mode_invalid');
        }

        return $mode;
    }

    /**
     * 读取 owner 的 selection。
     *
     * `$withAncestorBase=true` 时（写路径专用）额外解析「祖先基准」：本级没有已发布版本时，
     * 沿祖先链取最近的已发布版本作为建草稿的基准 —— 对应 UC-08「无本级覆盖者用祖先 owner」。
     *
     * 注意 `published_version_id` 始终是**本级**的值（0 表示本级无正式覆盖），
     * 祖先基准单独放在 `base_version_id`/`base_source_scope`：否则会把祖先版本写成本级
     * 已发布指针，后代传播时就会被误判成「本级有覆盖」，落回继承语义。
     *
     * @return array<string,mixed>|null
     */
    private function loadScopeVersionSelectionArray(ThemeVersionIdentity $owner, bool $withAncestorBase = false): ?array
    {
        try {
            /** @var ThemeScopeVersionSelection $model */
            $model = ObjectManager::getInstance(ThemeScopeVersionSelection::class);
            $rows = $model->clearQuery()->clearData()
                ->where(ThemeScopeVersionSelection::schema_fields_THEME_ID, $owner->themeId)
                ->where(ThemeScopeVersionSelection::schema_fields_SCOPE, $owner->canonicalScope)
                ->where(ThemeScopeVersionSelection::schema_fields_STORE_MODE, $owner->storeMode)
                ->where(ThemeScopeVersionSelection::schema_fields_AREA, $owner->area)
                ->limit(1)
                ->select()
                ->fetchArray();
            if (!\is_array($rows) || $rows === []) {
                return $withAncestorBase ? $this->scopeVersionSelectionWithAncestorBase($owner, null) : null;
            }
            $row = \array_is_list($rows) ? ($rows[0] ?? null) : $rows;
            if (!\is_array($row)) {
                return $withAncestorBase ? $this->scopeVersionSelectionWithAncestorBase($owner, null) : null;
            }
            $publishedId = (int)($row[ThemeScopeVersionSelection::schema_fields_PUBLISHED_VERSION_ID] ?? 0);
            $draftId = $row[ThemeScopeVersionSelection::schema_fields_DRAFT_VERSION_ID] ?? null;
            $publishedRevision = 0;
            $draftRevision = 0;
            if ($publishedId > 0) {
                $publishedRow = $this->loadScopeVersionRow($publishedId, $owner);
                if (($publishedRow['lifecycle'] ?? '') !== ThemeScopeVersion::LIFECYCLE_SEALED) { $publishedId = 0; }
                else { $publishedRevision = (int)($publishedRow['content_revision'] ?? 0); }
            }
            if ($draftId !== null && $draftId !== '' && (int)$draftId > 0) {
                $draftRow = $this->loadScopeVersionRow((int)$draftId, $owner);
                $draftRevision = (int)($draftRow['content_revision'] ?? 0);
            }

            $result = [
                'selection_id' => (int)($row[ThemeScopeVersionSelection::schema_fields_ID] ?? 0),
                'published_version_id' => $publishedId,
                'draft_version_id' => ($draftId === null || $draftId === '') ? null : (int)$draftId,
                'selection_revision' => (int)($row[ThemeScopeVersionSelection::schema_fields_SELECTION_REVISION] ?? 0),
                'published_content_revision' => $publishedRevision,
                'draft_content_revision' => $draftRevision,
            ];

            return $withAncestorBase
                ? $this->scopeVersionSelectionWithAncestorBase($owner, $result)
                : $result;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 给本级 selection 补上「祖先基准」三个键（写路径用）。
     *
     * @param array<string,mixed>|null $selection 本级 selection；null 表示本级尚无行
     * @return array<string,mixed>
     */
    private function scopeVersionSelectionWithAncestorBase(ThemeVersionIdentity $owner, ?array $selection): array
    {
        $selection ??= [
            'selection_id' => 0,
            'published_version_id' => 0,
            'draft_version_id' => null,
            'selection_revision' => 0,
            'published_content_revision' => 0,
            'draft_content_revision' => 0,
        ];
        $localPublished = (int)($selection['published_version_id'] ?? 0);
        $baseVersionId = $localPublished;
        $baseSourceScope = $localPublished > 0 ? $owner->canonicalScope : '';
        $baseInherited = false;
        if ($localPublished < 1) {
            try {
                /** @var ThemeVersionScopePropagator $propagator */
                $propagator = ObjectManager::getInstance(ThemeVersionScopePropagator::class);
                $ancestorBase = $propagator->resolveAncestorBaseVersion($owner);
                $baseVersionId = (int)($ancestorBase['version_id'] ?? 0);
                $baseSourceScope = (string)($ancestorBase['source_scope'] ?? '');
                $baseInherited = !empty($ancestorBase['inherited']);
            } catch (\Throwable) {
                $baseVersionId = 0;
                $baseSourceScope = '';
                $baseInherited = false;
            }
        }
        $selection['base_version_id'] = $baseVersionId;
        $selection['base_source_scope'] = $baseSourceScope;
        $selection['base_inherited'] = $baseInherited;

        return $selection;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function listScopeVersionRowsForOwner(ThemeVersionIdentity $owner, int $limit): array
    {
        try {
            /** @var ThemeScopeVersion $model */
            $model = ObjectManager::getInstance(ThemeScopeVersion::class);
            $rows = $model->clearQuery()->clearData()
                ->where(ThemeScopeVersion::schema_fields_THEME_ID, $owner->themeId)
                ->where(ThemeScopeVersion::schema_fields_SCOPE, $owner->canonicalScope)
                ->where(ThemeScopeVersion::schema_fields_STORE_MODE, $owner->storeMode)
                ->where(ThemeScopeVersion::schema_fields_AREA, $owner->area)
                ->order(ThemeScopeVersion::schema_fields_VERSION_NUMBER, 'DESC')
                ->limit($limit)
                ->select()
                ->fetchArray();
            if (!\is_array($rows) || $rows === []) {
                return [];
            }

            return \array_is_list($rows) ? $rows : [$rows];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadScopeVersionRow(int $versionId, ThemeVersionIdentity $owner): ?array
    {
        if ($versionId < 1) {
            return null;
        }
        try {
            /** @var ThemeScopeVersion $model */
            $model = ObjectManager::getInstance(ThemeScopeVersion::class);
            $model->clearQuery()->clearData()->load($versionId);
            if ($model->getVersionId() !== $versionId) {
                return null;
            }
            if (
                $model->getThemeId() !== $owner->themeId
                || $model->getScope() !== $owner->canonicalScope
                || $model->getStoreMode() !== $owner->storeMode
                || $model->getArea() !== $owner->area
            ) {
                throw new \RuntimeException('theme_scope_version_owner_mismatch');
            }

            return $model->getData();
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $selection
     * @return array<string,mixed>
     */
    private function normalizeScopeVersionListEntry(array $row, ?array $selection): array
    {
        $versionId = (int)($row['version_id'] ?? 0);
        $versionNumber = (int)($row['version_number'] ?? 0);
        $versionName = $row['version_name'] ?? null;
        $displayName = \is_string($versionName) && $versionName !== ''
            ? $versionName
            : ('v' . \max(1, $versionNumber));

        return [
            'version_id' => $versionId,
            'theme_version_id' => $versionId,
            'version_number' => $versionNumber,
            'version_name' => $versionName,
            'display_name' => $displayName,
            'version_type' => (string)($row['version_type'] ?? ThemeScopeVersion::TYPE_MANUAL),
            'lifecycle' => (string)($row['lifecycle'] ?? ThemeScopeVersion::LIFECYCLE_DRAFT),
            'content_revision' => (int)($row['content_revision'] ?? 0),
            'creation_source_kind' => (string)($row['creation_source_kind']
                ?? ThemeVersionPublicationInterface::CREATION_CONTINUE_CURRENT),
            'is_auto_backup' => (string)($row['version_type'] ?? '') === ThemeScopeVersion::TYPE_AUTO_BACKUP,
            'is_current' => $versionId > 0 && $versionId === (int)($selection['draft_version_id'] ?? 0),
            'is_published' => $versionId > 0 && $versionId === (int)($selection['published_version_id'] ?? 0),
            'create_time' => $row['create_time'] ?? null,
            'description' => $row['description'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $options
     * @return array{version_id:int,version_number:int}
     */
    private function allocateScopeVersionDraftRow(
        ThemeVersionIdentity $owner,
        string $creationSourceKind,
        array $options,
        ?string $versionName,
        ?string $description,
    ): array {
        /** @var ThemeScopeVersion $model */
        $model = ObjectManager::getInstance(ThemeScopeVersion::class);
        $existing = $this->listScopeVersionRowsForOwner($owner, 1);
        $nextNumber = 1;
        if ($existing !== []) {
            $nextNumber = (int)($existing[0]['version_number'] ?? 0) + 1;
        } else {
            // Fallback when list returns empty but denser numbers exist.
            try {
                $all = $model->clearQuery()->clearData()
                    ->where(ThemeScopeVersion::schema_fields_THEME_ID, $owner->themeId)
                    ->where(ThemeScopeVersion::schema_fields_SCOPE, $owner->canonicalScope)
                    ->where(ThemeScopeVersion::schema_fields_STORE_MODE, $owner->storeMode)
                    ->where(ThemeScopeVersion::schema_fields_AREA, $owner->area)
                    ->order(ThemeScopeVersion::schema_fields_VERSION_NUMBER, 'DESC')
                    ->limit(1)
                    ->select()
                    ->fetchArray();
                if (\is_array($all) && $all !== []) {
                    $row = \array_is_list($all) ? ($all[0] ?? []) : $all;
                    $nextNumber = (int)($row['version_number'] ?? 0) + 1;
                }
            } catch (\Throwable) {
            }
        }
        if ($nextNumber < 1) {
            $nextNumber = 1;
        }
        // 发布草稿生成新版本时的默认名：`v{新版本号}-new`，等用户改名。
        $resolvedVersionName = \trim((string)$versionName);
        if ($resolvedVersionName === '') {
            $resolvedVersionName = 'v' . $nextNumber . '-new';
        }

        // 「承接源」按「取第一个正值」解析，不能用 ?? 链：调用方（createScopeDraftPayload）
        // 恒会把 source_theme_version_id 写成 int（缺省即 0），而 ?? 只在键不存在/null 时回退，
        // 于是 0 会短路掉 base_version_id ⇒ 承接源被误判成「无源」⇒ 仍然只建空壳行（缺陷 B）。
        $sourceId = ObjectManager::getInstance(ThemeVersionPublicationService::class)
            ->draftSourceVersionId($creationSourceKind, $options);
        $model->clearQuery()->clearData();
        $model->setThemeId($owner->themeId)
            ->setScope($owner->canonicalScope)
            ->setStoreMode($owner->storeMode)
            ->setArea($owner->area)
            ->setVersionNumber($nextNumber)
            ->setVersionName($resolvedVersionName)
            ->setVersionType(ThemeScopeVersion::TYPE_MANUAL)
            ->setLifecycle(ThemeScopeVersion::LIFECYCLE_DRAFT)
            ->setContentRevision(1)
            ->setCreationSourceKind($creationSourceKind)
            ->setCreationSourceVersionId($sourceId > 0 ? $sourceId : null)
            ->setDescription($description)
            ->setCreatedBy((int)($this->session->getUserId() ?? 0) ?: null)
            ->save();

        $versionId = $model->getVersionId();
        if ($versionId < 1) {
            throw new \RuntimeException('theme_scope_version_allocate_failed');
        }

        // 空壳行有两个后果：纯内容发布后 structure_key 退化成空集摘要（后代被误判结构冲突），
        // 以及单页发布剩下的 D' 丢掉 chrome 与卸载决定。基准版本存在时把内容态一并搬过去。
        // 决定行只在 `carry_decisions` 显式打开时搬（见 carryOverVersionContent 的说明）。
        $carried = $this->carryOverVersionContent(
            $owner,
            $sourceId,
            $versionId,
            !empty($options['carry_decisions']),
        );

        return [
            'version_id' => $versionId,
            'version_number' => $nextNumber,
            'carried_chrome_nodes' => $carried['chrome_nodes'],
            'carried_decisions' => $carried['decisions'],
        ];
    }

    /**
     * 把源版本的「内容态」复制到刚分配的版本行。
     *
     * allocateScopeVersionDraftRow() 只建空壳行：不复制 chrome 载荷 / 结构摘要 / 卸载决定。
     * 后果有二：
     *   ① 纯内容发布时版本行的 chrome_payload 为空，而 bakePublishArtifactsForVersion()
     *      用「版本行自己的载荷」重算 structure_key ⇒ 退化成空集摘要 ⇒ structureKeyChanged()
     *      恒真 ⇒ 凡本地覆盖 chrome 的后代每次父发布都被误判结构冲突（fail-safe 保留 C）。
     *   ② 单页发布剩下的 D' 丢掉 chrome 与卸载决定，「D' 保留商品页/chrome 及决定」不成立。
     *
     * ThemeScopeVersionService::createRevisionFrom() 会复制载荷，但它顺带 unsetCurrent +
     * persistSelectionDraft（把 selection 提前翻到新版本），在发布路径里不能用，故此处单独实现。
     * 本方法**不碰 selection**：指针只由 persistScopeDraftSelection / persistScopePublishSelection 翻。
     *
     * 搬运失败一律不抛：退回空壳行是旧行为，发布仍可继续（只是结构判定退化为 fail-safe）。
     *
     * **卸载决定是 opt-in**（$carryDecisions）：chrome 载荷恒搬（缺陷 B 的结构摘要需要它），
     * 但决定行只在调用方明确要求时搬。理由是「决定按版本记录并隔离」是既有语义（UC-09-partial
     * 实测断言 `decision_isolated_per_version`）：常规续编只需载荷里的 user_deleted 标记防复活，
     * 决定行应留在它被做出的那个版本上；只有单页发布派生出的 D' 例外 —— 它是**同一个编辑会话的
     * 延续**，不带上决定就会把用户刚删掉的部件「复活」回去（缺陷 A 的「D' 保留…决定」）。
     * 这也与框架既有设计一致：发布规划器本来就把决定搬运放在显式入参 `source_decisions` 后面。
     *
     * @return array{chrome_nodes:int,decisions:int}
     */
    private function carryOverVersionContent(
        ThemeVersionIdentity $owner,
        int $sourceVersionId,
        int $targetVersionId,
        bool $carryDecisions = false,
    ): array {
        $result = ['chrome_nodes' => 0, 'decisions' => 0];
        if ($sourceVersionId < 1 || $targetVersionId < 1 || $sourceVersionId === $targetVersionId) {
            return $result;
        }

        $payload = [];
        $structureKey = '';
        try {
            /** @var ThemeScopeVersion $source */
            $source = ObjectManager::getInstance(ThemeScopeVersion::class);
            $source->clearQuery()->clearData()->load($sourceVersionId);
            if ($source->getVersionId() !== $sourceVersionId
                || $source->getThemeId() !== $owner->themeId
                || $source->getScope() !== $owner->canonicalScope
                || $source->getStoreMode() !== $owner->storeMode
                || $source->getArea() !== $owner->area
            ) {
                return $result;
            }
            $payload = $source->getChromePayload();
            $structureKey = $source->getStructureKey();
        } catch (\Throwable) {
            return $result;
        }

        if ($payload !== []) {
            try {
                /** @var ThemeScopeVersion $target */
                $target = ObjectManager::getInstance(ThemeScopeVersion::class);
                $target->clearQuery()->clearData()->load($targetVersionId);
                if ($target->getVersionId() === $targetVersionId) {
                    if ($structureKey === '') {
                        /** @var ThemeScopeVersionService $scopeVersions */
                        $scopeVersions = ObjectManager::getInstance(ThemeScopeVersionService::class);
                        $structureKey = $scopeVersions->hashStructure($payload);
                    }
                    $target->setChromePayload($payload)->setStructureKey($structureKey)->save();
                    $result['chrome_nodes'] = \count($payload);
                }
            } catch (\Throwable) {
            }
        }

        if (!$carryDecisions) {
            // 决定按版本隔离：常规续编不搬决定行（载荷里的 user_deleted 标记已足够防复活）。
            return $result;
        }

        try {
            /** @var ThemeScopeVersionWidgetDecision $decisionModel */
            $decisionModel = ObjectManager::getInstance(ThemeScopeVersionWidgetDecision::class);
            $rows = $decisionModel->clearQuery()->clearData()
                ->where(ThemeScopeVersionWidgetDecision::schema_fields_THEME_VERSION_ID, $sourceVersionId)
                ->select()
                ->fetchArray();
            $rows = \is_array($rows) ? $rows : [];
            if ($rows !== [] && !isset($rows[0])) {
                $rows = [$rows];
            }
            $sourceDecisions = [];
            foreach ($rows as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $injectionKey = \trim((string)($row[ThemeScopeVersionWidgetDecision::schema_fields_INJECTION_KEY] ?? ''));
                $resourceHash = \trim((string)($row[ThemeScopeVersionWidgetDecision::schema_fields_RESOURCE_IDENTITY_HASH] ?? ''));
                if ($injectionKey === '' || $resourceHash === '') {
                    continue;
                }
                $sourceDecisions[] = [
                    'resource_identity_hash' => $resourceHash,
                    'injection_key' => $injectionKey,
                    'decision' => (string)($row[ThemeScopeVersionWidgetDecision::schema_fields_DECISION]
                        ?? ThemeScopeVersionWidgetDecision::DECISION_UNINSTALL),
                    'slot_identity' => (string)($row[ThemeScopeVersionWidgetDecision::schema_fields_SLOT_IDENTITY] ?? ''),
                    'widget_identity' => (string)($row[ThemeScopeVersionWidgetDecision::schema_fields_WIDGET_IDENTITY] ?? ''),
                    'actor_id' => (string)($row[ThemeScopeVersionWidgetDecision::schema_fields_ACTOR_ID] ?? ''),
                ];
            }
            if ($sourceDecisions === []) {
                return $result;
            }
            /** @var ThemeVersionSnapshotBuilder $snapshots */
            $snapshots = ObjectManager::getInstance(ThemeVersionSnapshotBuilder::class);
            // 决定恒指向目标版本；source_version_id 仅作审计，运行时不把它当权威。
            $copied = $snapshots->copyDecisionsToTargetVersion($sourceDecisions, $targetVersionId, 1, $sourceVersionId);
            foreach ($copied as $row) {
                $model = clone $decisionModel;
                $model->reset()->clearData();
                foreach ($row as $field => $value) {
                    $model->setData((string)$field, $value);
                }
                $model->save();
                $result['decisions']++;
            }
        } catch (\Throwable) {
            // 决定搬运失败不阻断分配：chrome 载荷里的 user_deleted 标记仍能防复活。
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $selection
     */
    private function persistScopeDraftSelection(
        ThemeVersionIdentity $owner,
        array $selection,
        int $draftVersionId,
        int $contentRevision,
    ): void {
        if ($draftVersionId < 1) {
            return;
        }
        try {
            /** @var ThemeScopeVersionSelection $model */
            $model = ObjectManager::getInstance(ThemeScopeVersionSelection::class);
            $selectionId = (int)($selection['selection_id'] ?? 0);
            if ($selectionId > 0) {
                $model->clearQuery()->clearData()->load($selectionId);
            } else {
                $model->clearQuery()->clearData();
                $model->setData(ThemeScopeVersionSelection::schema_fields_THEME_ID, $owner->themeId);
                $model->setData(ThemeScopeVersionSelection::schema_fields_SCOPE, $owner->canonicalScope);
                $model->setData(ThemeScopeVersionSelection::schema_fields_STORE_MODE, $owner->storeMode);
                $model->setData(ThemeScopeVersionSelection::schema_fields_AREA, $owner->area);
                $published = max(0, (int)($selection['published_version_id'] ?? 0));
                $model->setData(ThemeScopeVersionSelection::schema_fields_PUBLISHED_VERSION_ID, $published);
                $model->setData(ThemeScopeVersionSelection::schema_fields_SELECTION_REVISION, 0);
            }
            $model->setData(ThemeScopeVersionSelection::schema_fields_PUBLISHED_VERSION_ID, max(0, (int)($selection['published_version_id'] ?? 0)));
            $model->setData(ThemeScopeVersionSelection::schema_fields_DRAFT_VERSION_ID, $draftVersionId);
            $model->save();
            ObjectManager::getInstance(ThemeScopeVersionService::class)->invalidateOwner($owner->themeId, $owner->canonicalScope, $owner->storeMode, $owner->area);

            /** @var ThemeScopeVersion $version */
            $version = ObjectManager::getInstance(ThemeScopeVersion::class);
            $version->clearQuery()->clearData()->load($draftVersionId);
            if ($version->getVersionId() === $draftVersionId) {
                $version->setContentRevision(\max(1, $contentRevision))->setLifecycle(ThemeScopeVersion::LIFECYCLE_DRAFT)->save();
            }
        } catch (\Throwable) {
            // Partial Task 4: planner result still returned even if selection row cannot persist yet.
        }
    }

    private function persistScopeVersionSealed(
        int $versionId,
        ThemeVersionIdentity $owner,
        int $contentRevision,
        ?string $versionName,
        ?string $description,
    ): void {
        try {
            /** @var ThemeScopeVersion $model */
            $model = ObjectManager::getInstance(ThemeScopeVersion::class);
            $model->clearQuery()->clearData()->load($versionId);
            if ($model->getVersionId() !== $versionId) {
                return;
            }
            if (
                $model->getThemeId() !== $owner->themeId
                || $model->getScope() !== $owner->canonicalScope
            ) {
                return;
            }
            $model->setLifecycle(ThemeScopeVersion::LIFECYCLE_SEALED)
                ->setContentRevision(\max(1, $contentRevision));
            if ($versionName !== null && $versionName !== '') {
                $model->setVersionName($versionName);
            }
            if ($description !== null) {
                $model->setDescription($description);
            }
            $model->save();
        } catch (\Throwable $error) {
            throw $error;
        }
    }

    /**
     * 烘焙失败时把已封存的版本补偿回滚为草稿。
     *
     * 封存必须早于烘焙（chrome 目录由 lifecycle 推导），所以烘焙失败时 D 已经被封存。
     * 不回滚就等于「发布失败也把草稿消费掉了」。回滚后 selection 仍指向 D，
     * 用户可原样重试，满足 UC-05 的「失败不消费草稿」。
     */
    private function restoreScopeVersionToDraft(
        int $versionId,
        ThemeVersionIdentity $owner,
        int $contentRevision,
    ): void {
        try {
            /** @var ThemeScopeVersion $model */
            $model = ObjectManager::getInstance(ThemeScopeVersion::class);
            $model->clearQuery()->clearData()->load($versionId);
            if ($model->getVersionId() !== $versionId
                || $model->getThemeId() !== $owner->themeId
                || $model->getScope() !== $owner->canonicalScope
            ) {
                return;
            }
            $model->setLifecycle(ThemeScopeVersion::LIFECYCLE_DRAFT)
                ->setContentRevision(\max(1, $contentRevision))
                ->setIsPublished(false)
                ->save();
        } catch (\Throwable) {
            // 尽力而为：回滚失败也不改变返回值（发布本就失败）。
        }
    }

    /**
     * @param array<string,mixed> $selection
     * @param array<string,mixed> $result
     */
    private function persistScopePublishSelection(
        ThemeVersionIdentity $owner,
        array $selection,
        array $result,
    ): void {
        $publishedId = (int)($result['published_version_id'] ?? 0);
        if ($publishedId < 1) {
            return;
        }
        try {
            /** @var ThemeScopeVersionSelection $model */
            $model = ObjectManager::getInstance(ThemeScopeVersionSelection::class);
            $selectionId = (int)($selection['selection_id'] ?? 0);
            if ($selectionId > 0) {
                $model->clearQuery()->clearData()->load($selectionId);
            } else {
                $model->clearQuery()->clearData();
                $model->setData(ThemeScopeVersionSelection::schema_fields_THEME_ID, $owner->themeId);
                $model->setData(ThemeScopeVersionSelection::schema_fields_SCOPE, $owner->canonicalScope);
                $model->setData(ThemeScopeVersionSelection::schema_fields_STORE_MODE, $owner->storeMode);
                $model->setData(ThemeScopeVersionSelection::schema_fields_AREA, $owner->area);
            }
            $model->setData(ThemeScopeVersionSelection::schema_fields_PUBLISHED_VERSION_ID, $publishedId);
            $draftPrime = $result['draft_version_id'] ?? null;
            $model->setData(
                ThemeScopeVersionSelection::schema_fields_DRAFT_VERSION_ID,
                ($draftPrime === null || $draftPrime === '' || (int)$draftPrime < 1) ? null : (int)$draftPrime,
            );
            $nextRevision = (int)($result['selection_revision']
                ?? ((int)($selection['selection_revision'] ?? 0) + 1));
            $model->setData(ThemeScopeVersionSelection::schema_fields_SELECTION_REVISION, \max(0, $nextRevision));
            $model->save();
            // 同步 is_published 旗标：selection 是 v3 权威，但 resolvePublishedUncached
            // 在「selection 指向 sealed+未旗标、同 owner 另有旗标行」时会判 selection 漂移、
            // 弃新取旧——若发布不翻旗标，任何存在历史旗标版本的 owner 此后发布全部失效
            // （读者永远回落到首个 markPublished 的旗标版本）。与 markPublished() 同语义：
            // 清同 owner 全部旗标，再置新版本为唯一旗标。
            try {
                /** @var ThemeScopeVersion $flagModel */
                $flagModel = ObjectManager::getInstance(ThemeScopeVersion::class);
                $flagModel->clearQuery()->clearData()
                    ->where(ThemeScopeVersion::schema_fields_THEME_ID, $owner->themeId)
                    ->where(ThemeScopeVersion::schema_fields_SCOPE, $owner->canonicalScope)
                    ->where(ThemeScopeVersion::schema_fields_STORE_MODE, $owner->storeMode)
                    ->where(ThemeScopeVersion::schema_fields_AREA, $owner->area)
                    ->where(ThemeScopeVersion::schema_fields_IS_PUBLISHED, 1)
                    ->update([ThemeScopeVersion::schema_fields_IS_PUBLISHED => 0])
                    ->fetch();
                $flagModel->clearQuery()->clearData()
                    ->where(ThemeScopeVersion::schema_fields_ID, $publishedId)
                    ->update([ThemeScopeVersion::schema_fields_IS_PUBLISHED => 1])
                    ->fetch();
            } catch (\Throwable) {
                // 旗标同步失败不阻断发布：selection 已翻转，无历史旗标的 owner 不受影响。
            }
            if ($draftPrime === null || $draftPrime === '' || (int)$draftPrime < 1) {
                $selectionId = $model->getSelectionId();
                $model->clearData()->clearQuery()->where(ThemeScopeVersionSelection::schema_fields_ID, $selectionId)
                    ->update([ThemeScopeVersionSelection::schema_fields_DRAFT_VERSION_ID => null])->fetch();
            }
            ObjectManager::getInstance(ThemeScopeVersionService::class)->invalidateOwner($owner->themeId, $owner->canonicalScope, $owner->storeMode, $owner->area);
        } catch (\Throwable $error) {
            throw $error;
        }
    }

    /**
     * 发布时按「逐值继承」把结果推给后代 owner（UC-08 写入端传播）。
     *
     * 只做分类与候选准备，不翻任何指针：候选全部就绪后才由
     * persistDescendantSelections() 统一翻转，满足「先备齐再切」。
     *
     * @param list<string> $publishedResources
     * @param array<string,mixed> $bake
     * @return array<string,mixed>
     */
    private function propagateScopeVersionDescendants(
        ThemeEditorContext $context,
        ThemeVersionIdentity $owner,
        int $parentVersionId,
        int $previousPublishedVersionId,
        array $publishedResources,
        array $bake,
    ): array {
        unset($context);
        $empty = [
            'plan' => ['updates' => [], 'conflicts' => [], 'fallback' => []],
            'updates' => [],
            'conflicts' => [],
            'fallback' => [],
            'prepared' => [],
            'changed_resources' => [],
        ];
        try {
            /** @var ThemeVersionScopePropagator $propagator */
            $propagator = ObjectManager::getInstance(ThemeVersionScopePropagator::class);

            return $propagator->planAndPrepareCandidates(
                $owner,
                $parentVersionId,
                $previousPublishedVersionId,
                $publishedResources,
                $previousPublishedVersionId > 0
                    ? $this->resourceFingerprintsOfVersion($previousPublishedVersionId)
                    : [],
                \is_array($bake['fingerprints'] ?? null) ? $bake['fingerprints'] : [],
            );
        } catch (\Throwable $e) {
            // 后代传播失败不能让父发布失败：父版本本身已经封存并烘焙完成，
            // 后代保持原状（回落或保留 C）是安全状态。
            return $empty + ['error' => $e->getMessage()];
        }
    }

    /**
     * 读取版本占有的资源指纹（资源键 => 产物指纹），供后代「本地是否覆盖」判定使用。
     *
     * @return array<string,string>
     */
    private function resourceFingerprintsOfVersion(int $versionId): array
    {
        if ($versionId < 1) {
            return [];
        }
        $out = [];
        try {
            /** @var ThemeScopeVersionResourceSnapshot $model */
            $model = ObjectManager::getInstance(ThemeScopeVersionResourceSnapshot::class);
            $rows = $model->reset()->clearData()
                ->where(ThemeScopeVersionResourceSnapshot::schema_fields_THEME_VERSION_ID, $versionId)
                ->select()
                ->fetchArray();
        } catch (\Throwable) {
            return [];
        }
        if (!\is_array($rows) || $rows === []) {
            return [];
        }
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $keyJson = $row[ThemeScopeVersionResourceSnapshot::schema_fields_RESOURCE_KEY_JSON] ?? '';
            $decoded = \is_string($keyJson) ? \json_decode($keyJson, true) : $keyJson;
            $resourceKey = \is_array($decoded) ? \trim((string)($decoded['resource'] ?? '')) : '';
            if ($resourceKey === '') {
                continue;
            }
            $out[$resourceKey] = (string)($row[ThemeScopeVersionResourceSnapshot::schema_fields_SOURCE_FINGERPRINT] ?? '');
        }

        return $out;
    }

    /**
     * 把后代 C' 的发布指针落到 selection（父指针已翻好之后调用）。
     *
     * 冲突桶不写：它按计划保留完整 C，页面与 chrome 都不迁移。
     *
     * @param array<string,mixed> $descendants
     * @param array<string,mixed> $parentSelection
     */
    private function persistDescendantSelections(array $descendants, array $parentSelection): void
    {
        $updates = \is_array($descendants['updates'] ?? null) ? $descendants['updates'] : [];
        if ($updates === []) {
            return;
        }
        unset($parentSelection);
        foreach ($updates as $update) {
            if (!\is_array($update)) {
                continue;
            }
            $identityArray = \is_array($update['identity'] ?? null) ? $update['identity'] : null;
            $publishedId = (int)($update['theme_version_id'] ?? 0);
            if ($identityArray === null || $publishedId < 1) {
                continue;
            }
            try {
                $owner = ThemeVersionIdentity::fromArray($identityArray);
                $owner = $owner->withVersion(0, ThemeVersionIdentity::MODE_FORMAL, 0);
                $selection = $this->loadScopeVersionSelectionArray($owner) ?? [
                    'selection_id' => 0,
                    'published_version_id' => 0,
                    'draft_version_id' => null,
                    'selection_revision' => 0,
                ];
                $this->persistScopePublishSelection($owner, $selection, [
                    'published_version_id' => $publishedId,
                    // 保留后代自己的草稿指针：本步只推正式版，绝不能顺手清掉别人的在编内容。
                    // （草稿重基线到 C' 属计划后续项，未实现；未重基线是安全状态，不丢数据。）
                    'draft_version_id' => $selection['draft_version_id'] ?? null,
                ]);
            } catch (\Throwable) {
                // 单个后代指针失败不影响其余后代与父版本。
            }
        }
    }

    /**
     * 发布前烘焙该版本的 formal 产物；失败即中止发布，绝不翻转发布指针。
     *
     * @return array<string,mixed>
     */
    private function bakePublishedScopeArtifacts(ThemeEditorContext $context, int $themeVersionId, array $options = []): array
    {
        try {
            /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator $coordinator */
            $coordinator = ObjectManager::getInstance(
                \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class,
            );

            return $coordinator->bakePublishArtifactsForVersion($context, $themeVersionId, $options);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ];
        }
    }

    /**
     * 发布时把该版本占有的每个资源写成不可变资源快照行。
     *
     * theme_binding 不写：它按设计留在版本之外（identityThemeId() 恒为 0），
     * 无法满足快照表 theme_version_id >= 1 的身份约束，写了反而是错的。
     * 快照按 (theme_version_id, content_revision, resource_identity_hash) 幂等，
     * 已存在即跳过，重复发布同一版本不会因唯一键冲突而失败。
     *
     * @param array<string,mixed> $result
     * @param array<string,string> $fingerprints
     * @return array<string,mixed>
     */
    private function persistVersionResourceSnapshots(
        ThemeEditorContext $context,
        ThemeVersionIdentity $owner,
        int $themeVersionId,
        int $contentRevision,
        array $result,
        array $fingerprints = [],
    ): array {
        $identity = $owner->withVersion($themeVersionId, ThemeVersionIdentity::MODE_FORMAL, max(1, $contentRevision));
        $snapshots = ObjectManager::getInstance(\Weline\Theme\Service\Version\ThemeVersionResourceSnapshotService::class);
        if ($snapshots->head($identity) === null) {
            return ['ok' => false, 'message' => 'historical_revision_head_missing', 'written' => [], 'skipped' => []];
        }
        return ['ok' => true, 'written' => $snapshots->resources($identity), 'skipped' => []];
    }

    private function snapshotResourceTypeFor(string $resourceKey): ?string
    {
        if (\str_starts_with($resourceKey, 'layout:') || $resourceKey === 'chrome') {
            return ThemeEditorContext::RESOURCE_LAYOUT;
        }
        if ($resourceKey === ThemeEditorContext::RESOURCE_APPEARANCE) {
            return ThemeEditorContext::RESOURCE_APPEARANCE;
        }

        return null;
    }

    // ==================== 版本控制 API ====================
    public function postInheritVersion()
    {
        $data = $this->readJsonBody();
        $sourceInput = $data['source'] ?? null;
        if (!\is_array($sourceInput)) {
            return $this->fetchJson([
                'success' => false,
                'message' => 'theme_inherit_source_required',
            ]);
        }
        if ((string)($sourceInput['resource_type'] ?? '') !== ThemeEditorContext::RESOURCE_LAYOUT) {
            return $this->fetchJson([
                'success' => false,
                'message' => 'theme_inherit_source_resource_invalid',
            ]);
        }
        if (!\array_key_exists('target_expected_revision', $sourceInput)) {
            return $this->fetchJson([
                'success' => false,
                'message' => 'theme_inherit_target_revision_required',
            ]);
        }

        try {
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $target = $this->editorContextFromInput($data, ThemeEditorContext::RESOURCE_LAYOUT);
            $sourceContext = $this->editorContextFromInput($sourceInput, ThemeEditorContext::RESOURCE_LAYOUT);
            $sourceIdentity = $this->layoutIdentityFromEditorContext($sourceContext);
            $versionId = (int)($sourceInput['version_id'] ?? 0);
            $sourceVersion = $this->versionService->getVersion(
                $sourceContext->themeId,
                $sourceContext->layoutType,
                $versionId,
                $sourceIdentity,
            );
            if (!$sourceVersion instanceof ThemeLayoutVersion) {
                throw new \RuntimeException('theme_layout_version_not_found');
            }
            $sourceIsCurrent = $sourceVersion->isCurrent();
            $sourceIsPublished = $sourceVersion->isPublished();
            $snapshot = $sourceVersion->getSnapshotData();
            /** @var ThemeScopedWorkspaceInterface $workspace */
            $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            /** @var ThemeLayoutSnapshotNormalizer $normalizer */
            $normalizer = ObjectManager::getInstance(ThemeLayoutSnapshotNormalizer::class);
            $scopedContext = $target->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
            $state = $workspace->load($scopedContext, true);
            $written = $workspace->replaceEffectivePayload(
                context: $scopedContext,
                expectedRevision: (int)$sourceInput['target_expected_revision'],
                expectedParentReleaseId: \array_key_exists('expected_parent_release_id', $state)
                    ? ($state['expected_parent_release_id'] === null
                        ? null
                        : (int)$state['expected_parent_release_id'])
                    : null,
                effectivePayload: $normalizer->normalize($target, \is_array($snapshot) ? $snapshot : []),
                actorId: 'backend-user:' . (string)($this->session->getUserId() ?? 0),
                actorName: (string)($this->session->getUsername() ?? ''),
                summary: 'Inherit layout snapshot into the theme being edited',
            );
            $sourceAfter = $this->versionService->getVersion(
                $sourceContext->themeId,
                $sourceContext->layoutType,
                $versionId,
                $sourceIdentity,
            );
            if (!$sourceAfter instanceof ThemeLayoutVersion
                || $sourceAfter->isCurrent() !== $sourceIsCurrent
                || $sourceAfter->isPublished() !== $sourceIsPublished
            ) {
                throw new \RuntimeException('theme_inherit_source_version_mutated');
            }
            if ((int)($written['context']['theme_id'] ?? $target->themeId) !== $target->themeId
                && isset($written['context'])
            ) {
                throw new \RuntimeException('theme_inherit_target_theme_mismatch');
            }

            return $this->fetchJson([
                'success' => true,
                'theme_id' => $target->themeId,
                'message' => __('已继承到当前主题草稿'),
                'data' => [
                    'theme_id' => $target->themeId,
                    'scoped_workspace' => $written,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

/**
     * 清理 Theme 缓存 (POST)
     * 路由: /theme/backend/theme-editor/clear-theme-cache
     */
    public function postClearThemeCache()
    {
        return $this->fetchJson($this->clearThemeCachePayload());
    }

/**
     * 删除版本 (Query)
     * 路由: /backend/theme-editor/delete-version (POST)
     */

    // ==================== 前端预览 API ====================

    /**
     * 真实前端预览可选基址（本机壳默认 + WebsiteDomain）。
     * 路由: /backend/theme-editor/preview-bases (POST|GET)
     */
    public function postPreviewBases()
    {
        return $this->respondPreviewBases($this->requestBodyOrParams());
    }

    public function getPreviewBases()
    {
        return $this->respondPreviewBases($this->request->getParams());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function respondPreviewBases(array $data): mixed
    {
        [$websiteId, $websiteCode] = $this->resolvePreviewWebsiteFromRequestData($data);
        if ($websiteId < 0) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少网站作用域，无法列出预览地址'),
            ]);
        }

        /** @var \Weline\Theme\Service\ThemeFrontendPreviewBaseCatalog $catalog */
        $catalog = ObjectManager::getInstance(\Weline\Theme\Service\ThemeFrontendPreviewBaseCatalog::class);
        $items = $catalog->listForWebsite($websiteId, $websiteCode);

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'website_id' => $websiteId,
                'website_code' => $websiteCode,
                'items' => $items,
                'notice' => (string)__(
                    '画布与默认预览跟当前后台 Host：本站本机域上开编辑器则用当前域；项目 Host 上开则用 /~site/{站点}。真实预览靠 Token，跨 Host 一般不掉后台登录；正式/外部域名可选，线上可能看不到本机草稿。'
                ),
            ],
        ]);
    }

    /**
     * 启动真实前端店面预览 (Query)
     * 路由: /backend/theme-editor/start-preview (POST)
     *
     * 仅供 #btnFrontendPreview / openFrontendPreview 使用。
     * 生成预览 Token、种 Cookie、persist shell=preview，并返回真实店面 preview_url。
     * 编辑器 iframe 与 #btnPreview 不得调用本接口。
     * 可选 preview_base_url：须属于 preview-bases 白名单（本机壳或该站域名）。
     */
    public function postStartPreview()
    {
        $data = $this->requestBodyOrParams();

        $pageType = (string)($data['page_type'] ?? $this->request->getParam('page_type', ThemeLayout::PAGE_TYPE_HOME));
        $layoutOption = (string)($data['layout_option'] ?? $this->request->getParam('layout_option', 'default'));
        $frontendThemeId = (int)($data['frontend_theme_id'] ?? $data['theme_id'] ?? $this->request->getParam('frontend_theme_id', $this->request->getParam('theme_id', 0)));
        $identity = $this->resolveVersionLayoutIdentity($data);
        if (!$frontendThemeId) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('缺少前端主题ID'),
            ]);
        }

        try {
            $typedEditorContext = null;
            if (array_key_exists('editor_context', $data)) {
                $typedEditorContext = $this->requireLayoutWriteContext($data, $frontendThemeId, $pageType);
                $frontendThemeId = $typedEditorContext->themeId;
                $pageType = $typedEditorContext->layoutType;
                $layoutOption = $typedEditorContext->layoutOption;
            }
            $context = $this->getPreviewContextService()->buildContext(array_replace([
                'frontend_theme_id' => $frontendThemeId,
                'backend_theme_id' => (int)($data['backend_theme_id'] ?? $this->request->getParam('backend_theme_id', 0)),
                'editor_area' => PreviewContextService::AREA_FRONTEND,
                'shell' => PreviewContextService::SHELL_PREVIEW,
                'preview_mode' => (string)($data['preview_mode'] ?? $this->request->getParam('preview_mode', PreviewContextService::DEFAULT_PREVIEW_MODE)),
                'status' => (string)($data['status'] ?? $this->request->getParam('status', PreviewContextService::DEFAULT_STATUS)),
                'version_id' => isset($data['version_id']) ? (int)$data['version_id'] : ((int)$this->request->getParam('version_id', 0) ?: null),
                'theme_version_id' => isset($data['theme_version_id'])
                    ? (int)$data['theme_version_id']
                    : (isset($data['version_id']) ? (int)$data['version_id'] : null),
                'mode' => isset($data['mode']) ? (string)$data['mode'] : null,
                'content_revision' => isset($data['content_revision']) ? (int)$data['content_revision'] : null,
                'canonical_scope' => $typedEditorContext?->scope->storageScope
                    ?? (string)($data['canonical_scope'] ?? $data['scope'] ?? $this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE)),
                'store_mode' => $typedEditorContext?->scope->storeMode
                    ?? (string)($data['store_mode'] ?? $identity['store_mode'] ?? 'normal'),
                'area' => PreviewContextService::AREA_FRONTEND,
                'scope' => $typedEditorContext?->scope->storageScope
                    ?? (string)($data['scope'] ?? $this->request->getParam('scope', PreviewContextService::DEFAULT_SCOPE)),
                'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
                'target_value' => $pageType,
                'layout_option' => $layoutOption,
                'editor_context' => $typedEditorContext?->toArray(),
            ], $this->buildThemeLayoutRuntimeParams($identity)));
            $context = $this->getPreviewContextService()->ensureThemeIds($context, true, true);
            // Bind typed editor_context before mint so the JSON response matches Token
            // authority (generateToken also binds; this avoids returning editor_context:null).
            $context = ObjectManager::getInstance(ThemePreviewTypedEditorContextBinder::class)
                ->bindIntoPreviewContext($frontendThemeId, $pageType, $context);
            $token = $this->previewTokenService->generateToken(
                $frontendThemeId,
                $pageType,
                $context['version_id'] ?? null,
                $context
            );
            $context = $this->getPreviewContextService()->withPreviewToken($context, $token);
            $this->getPreviewContextService()->persistContext($context);

            $previewBaseUrl = \trim((string)($data['preview_base_url'] ?? ''));
            // Raw $data identity — NOT getEditorJsonPayload(): prepare() rewrites
            // editor_context.scope and drops ScopeIdentity claims needed for shell join.
            [$previewWebsiteId, $previewWebsiteCode] = $this->resolvePreviewWebsiteFromRequestData($data);

            return $this->fetchJson([
                'success' => true,
                'message' => __('Preview started'),
                'data' => [
                    'token' => $token,
                    'preview_url' => $this->buildFrontendPreviewUrl(
                        $context,
                        $pageType,
                        $layoutOption,
                        $previewBaseUrl !== '' ? $previewBaseUrl : null,
                        $previewWebsiteId >= 0 ? $previewWebsiteId : null,
                        $previewWebsiteCode !== '' ? $previewWebsiteCode : null,
                    ),
                    'context' => $context,
                    'expires_in' => 3600,
                ],
            ]);
        } catch (\Exception $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requestBodyOrParams(): array
    {
        $bodyParams = $this->request->getBodyParams();
        if (\is_string($bodyParams)) {
            $decoded = \json_decode($bodyParams, true);

            return \is_array($decoded) ? $decoded : [];
        }
        if (\is_array($bodyParams) && $bodyParams !== []) {
            return $bodyParams;
        }
        $params = $this->request->getParams();

        return \is_array($params) ? $params : [];
    }

    /**
     * Resolve website for start-preview / shell join from the raw request body.
     *
     * Prefer explicit website_* and raw editor_context.scope.identity — after
     * ThemeAssetEditorRequestContext::prepare(), scope is ThemeContentScope and
     * no longer carries scope_kind/website_id for resolveEditorScopeIdentityPayload().
     *
     * @param array<string, mixed> $data
     * @return array{0: int, 1: string} website_id (-1 unknown) and website_code
     */
    private function resolvePreviewWebsiteFromRequestData(array $data): array
    {
        if (\array_key_exists('website_id', $data) && $data['website_id'] !== null && $data['website_id'] !== '') {
            return [
                \max(0, (int)$data['website_id']),
                \strtolower(\trim((string)($data['website_code'] ?? ''))),
            ];
        }

        $rawIdentity = $data['editor_context']['scope']['identity'] ?? null;
        if (\is_array($rawIdentity) && $rawIdentity !== []) {
            $kind = \strtolower(\trim((string)($rawIdentity['scope_kind'] ?? '')));
            if ($kind === ScopeIdentity::KIND_WEBSITE || $kind === 'website'
                || $kind === ScopeIdentity::KIND_STORE || $kind === 'store'
                || $kind === ScopeIdentity::KIND_CHANNEL || $kind === 'channel'
            ) {
                return [
                    \max(0, (int)($rawIdentity['website_id'] ?? 0)),
                    \strtolower(\trim((string)($rawIdentity['website_code'] ?? ''))),
                ];
            }
        }

        $scopePayload = $this->resolveEditorScopeIdentityPayload();
        if (\is_array($scopePayload) && $scopePayload !== []) {
            $kind = \strtolower(\trim((string)($scopePayload['scope_kind'] ?? '')));
            if ($kind === ScopeIdentity::KIND_WEBSITE || $kind === 'website'
                || $kind === ScopeIdentity::KIND_STORE || $kind === 'store'
                || $kind === ScopeIdentity::KIND_CHANNEL || $kind === 'channel'
            ) {
                return [
                    \max(0, (int)($scopePayload['website_id'] ?? 0)),
                    \strtolower(\trim((string)($scopePayload['website_code'] ?? ''))),
                ];
            }
        }

        $websiteCode = \strtolower(\trim((string)($data['website_code'] ?? '')));
        if ($websiteCode !== '') {
            return [0, $websiteCode];
        }

        return [-1, ''];
    }

    public function postResolveNavigation()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true) ?: [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $href = \trim((string)($data['href'] ?? ''));
        if ($href === '') {
            return $this->fetchJson([
                'success' => false,
                'message' => __('Missing navigation target'),
            ]);
        }

        $context = isset($data['context']) && \is_array($data['context']) ? $data['context'] : [];
        $context = $this->getPreviewContextService()->buildContext($context);
        $result = $this->getPreviewNavigationResolver()->resolve($context, $href);

        if (($result['kind'] ?? '') !== 'external') {
            $resolvedContext = $this->getPreviewContextService()->persistContext((array)($result['context'] ?? []));
            $result['context'] = $resolvedContext;
        }

        return $this->fetchJson([
            'success' => true,
            'data' => $result,
        ]);
    }

    /**
     * 退出前端预览 (Query)
     * 路由: /backend/theme-editor/exit-preview (POST)
     * 
     * 删除预览 Token
     */
    public function postExitPreview()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true) ?: [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $token = $data['token'] ?? $this->request->getParam('token', '');
        if (empty($token)) {
            $token = $this->previewTokenService->getTokenFromRequest();
        }
        $token = is_scalar($token) ? trim((string)$token) : '';

        try {
            $tokenData = $token !== '' ? $this->previewTokenService->validateToken($token) : null;
            $tokenData = is_array($tokenData) ? $tokenData : [];
            $context = is_array($tokenData['context'] ?? null) ? $tokenData['context'] : [];
            $pageType = (string)($tokenData['page_type'] ?? ($context['target_value'] ?? ThemeLayout::PAGE_TYPE_HOME));
            if ($pageType === '') {
                $pageType = ThemeLayout::PAGE_TYPE_HOME;
            }

            ObjectManager::getInstance(\Weline\Theme\Service\PreviewExitService::class)->exit($token !== '' ? $token : null);
            $requestedEditorArea = $this->getPreviewContextService()->normalizeArea(
                (string)$this->request->getParam(
                    'editor_area',
                    (string)($this->request->getParam('preview_area', (string)($context['editor_area'] ?? PreviewContextService::AREA_BACKEND)))
                ),
                PreviewContextService::AREA_BACKEND
            );

            $editorContext = $this->getPreviewContextService()->buildContext(\array_replace($context, [
                'editor_area' => $requestedEditorArea,
                'shell' => PreviewContextService::SHELL_THEME_EDITOR,
                'preview_token' => '',
                'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
                'target_value' => $pageType,
            ]), false);
            try {
                $editorContext = $this->getPreviewContextService()->ensureThemeIds($editorContext, true, true);
            } catch (\Throwable) {
                // theme_id 缺失时仍返回可跳转的编辑器壳 URL
            }

            return $this->fetchJson([
                'success' => true,
                'message' => __('Preview exited'),
                'data' => [
                    'editor_url' => $this->buildEditorShellUrl($editorContext, $pageType),
                    'context' => $editorContext,
                ],
            ]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            // fetchJson 通过 Error 终止响应；不可被下方 Throwable 当成失败吞掉
            throw $e;
        } catch (\Throwable $e) {
            // 即便服务端清理失败，也尽量清 Cookie，让前端能离开预览态
            try {
                ObjectManager::getInstance(\Weline\Theme\Service\PreviewExitService::class)->exit(null);
            } catch (\Throwable) {
            }

            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('Failed to exit preview'),
            ]);
        }
    }

    /**
     * 发布并退出预览 (Query)
     * 路由: /backend/theme-editor/publish-and-exit (POST)
     * 
     * 发布当前预览内容并退出预览模式
     */
    public function postPublishAndExit()
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $data = json_decode($bodyParams, true) ?: [];
        } elseif (is_array($bodyParams)) {
            $data = $bodyParams;
        } else {
            $data = $this->request->getParams();
        }

        $token = $data['token'] ?? $this->request->getParam('token', '');
        if (empty($token)) {
            $token = $this->previewTokenService->getTokenFromRequest();
        }

        if (empty($token)) {
            return $this->fetchJson([
                'success' => false,
                'message' => __('Missing preview token'),
            ]);
        }

        try {
            $tokenData = $this->previewTokenService->validateToken($token);
            if (!$tokenData) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => __('Preview token is invalid or expired'),
                ]);
            }

            $themeId = (int)($tokenData['theme_id'] ?? 0);
            $pageType = (string)($tokenData['page_type'] ?? ThemeLayout::PAGE_TYPE_HOME);
            $previewContext = \is_array($tokenData['context'] ?? null) ? $tokenData['context'] : [];
            if (!$themeId) {
                return $this->fetchJson([
                    'success' => false,
                    'message' => __('Preview token is missing theme information'),
                ]);
            }

            // Prefer request body, then Token context, then reconstruct from Token shell.
            // Legacy Tokens minted without editor_context must still publish.
            $typedClaims = $this->resolvePreviewPublishTypedClaims(
                $data,
                $previewContext,
                $themeId,
                $pageType,
            );
            // Only typed editor_context is authoritative. Full previewContext also carries
            // PreviewContextService shell target_type=layout|path|page — never feed that
            // blob into resolveVersionLayoutIdentity / assertRawLayoutContextMatches.
            $typedContext = $this->editorContextFromInput(
                ['editor_context' => $typedClaims],
                ThemeEditorContext::RESOURCE_LAYOUT,
            );
            if ($typedContext->themeId !== $themeId || $typedContext->layoutType !== $pageType) {
                throw new \InvalidArgumentException('theme_preview_typed_context_mismatch');
            }
            $opts = [
                'create_version' => $data['create_version'] ?? false,
                'version_name' => $data['version_name'] ?? '',
                'version_id' => isset($data['version_id']) ? (int)$data['version_id'] : 0,
                'reason' => 'theme_preview_publish_and_exit',
            ];
            $progressLocale = $this->resolvePublishProgressLocale($data, $previewContext, $typedContext);
            $this->applyPublishProgressLocale($progressLocale);

            $buildExitPayload = function (array $publishResult, array $finalizeMeta) use (
                $token,
                $previewContext,
                $pageType,
            ): array {
                $this->previewTokenService->deleteToken($token);
                $this->previewTokenService->clearPreviewCookie();
                $this->getPreviewContextService()->clearContext();
                PreviewManager::clearPreviewConfig();
                $requestedEditorArea = $this->getPreviewContextService()->normalizeArea(
                    (string)$this->request->getParam(
                        'editor_area',
                        (string)($this->request->getParam('preview_area', (string)($previewContext['editor_area'] ?? PreviewContextService::AREA_BACKEND)))
                    ),
                    PreviewContextService::AREA_BACKEND
                );

                $editorContext = $this->getPreviewContextService()->buildContext(\array_replace($previewContext, [
                    'editor_area' => $requestedEditorArea,
                    'shell' => PreviewContextService::SHELL_THEME_EDITOR,
                    'preview_token' => '',
                    'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
                    'target_value' => $pageType,
                ]), false);
                $editorContext = $this->getPreviewContextService()->ensureThemeIds($editorContext, true, true);

                return [
                    'message' => (string)__('Theme published'),
                    'code' => 'theme_standard_publish_ok',
                    'data' => [
                        'version_id' => $publishResult['data']['version_id'] ?? null,
                        'finalize' => $finalizeMeta,
                        'redirect_url' => $this->_url->getFrontendUrl(
                            $this->getThemePageTypeResolver()->getFrontendUrlPathForPreview($pageType),
                            [
                                'page_type' => $pageType,
                                'layout_type' => $pageType,
                                'layout_option' => 'default',
                                'status' => 'published',
                                'editor_area' => PreviewContextService::AREA_FRONTEND,
                                'preview_area' => PreviewContextService::AREA_FRONTEND,
                            ]
                        ),
                        'editor_url' => $this->buildEditorShellUrl($editorContext, $pageType),
                        'context' => $editorContext,
                    ],
                ];
            };

            try {
                if ($this->wantsStandardPublishStream($data)) {
                    $this->streamStandardLayoutPublish(
                        $typedContext,
                        $opts,
                        $previewContext,
                        $buildExitPayload,
                    );

                    return;
                }

                $publishResult = $this->runStandardLayoutPublish($typedContext, $opts);
                if (empty($publishResult['success'])) {
                    // Do not clear preview token on version-gate / mark failure.
                    return $this->fetchJson($publishResult);
                }
                $finalizeMeta = $this->finalizeStandardLayoutPublish($typedContext, $previewContext);
                $done = $buildExitPayload($publishResult, $finalizeMeta);

                return $this->fetchJson([
                    'success' => true,
                    'message' => $done['message'] ?? __('Theme published'),
                    'code' => $done['code'] ?? 'theme_standard_publish_ok',
                    'data' => $done['data'] ?? [],
                ]);
            } finally {
                $this->clearPublishProgressLocale();
            }
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : (string)__('发布失败'),
            ]);
        }
    }

    /**
     * Resolve typed editor_context for publish-and-exit.
     *
     * Priority: request body → Token context → reconstruct from Token shell fields.
     * Never feed PreviewContext shell target_type into layout identity.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $previewContext
     * @return array<string, mixed>
     */
    private function resolvePreviewPublishTypedClaims(
        array $data,
        array $previewContext,
        int $themeId,
        string $pageType,
    ): array {
        /** @var ThemePreviewTypedEditorContextBinder $binder */
        $binder = ObjectManager::getInstance(ThemePreviewTypedEditorContextBinder::class);
        foreach ([
            $data['editor_context'] ?? null,
            $previewContext['editor_context'] ?? null,
        ] as $candidate) {
            $decoded = $binder->decodeClaims($candidate);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return $binder->materializeClaims($themeId, $pageType, $previewContext);
    }

    /**
     * 根据页面类型获取预览路径
     * 
     * @param string $pageType 页面类型
     * @return string 预览路径
     */
    private function getPreviewContextService(): PreviewContextService
    {
        /** @var PreviewContextService $service */
        $service = ObjectManager::getInstance(PreviewContextService::class);
        return $service;
    }

    private function getThemeSlotContractService(): ThemeSlotContractService
    {
        /** @var ThemeSlotContractService $service */
        $service = ObjectManager::getInstance(ThemeSlotContractService::class);
        return $service;
    }

    private function collectMissingSlotWarningsForEditor(string $editorArea, string $layoutType = '', string $layoutOption = ''): array
    {
        try {
            $warnings = $this->getThemeSlotContractService()->collectMissingDefaultSlots($editorArea, $this->welineTheme);
            $logicalKey = $this->normalizeCurrentLayoutLogicalKey($layoutType, $layoutOption);
            if ($logicalKey !== '') {
                $warnings = array_values(array_filter(
                    $warnings,
                    static fn(array $warning): bool => (string)($warning['logical_key'] ?? '') === $logicalKey
                ));
            }
            $this->getThemeSlotContractService()->notifyMissingDefaultSlots($warnings, $editorArea);
            return $warnings;
        } catch (\Throwable $e) {
            if (defined('DEV') && DEV && function_exists('w_log_warning')) {
                \w_log_warning('[Theme Slot Missing] editor scan failed: ' . $e->getMessage());
            }
            return [];
        }
    }

    private function normalizeCurrentLayoutLogicalKey(string $layoutType, string $layoutOption): string
    {
        $layoutType = trim(str_replace('\\', '/', $layoutType), '/ ');
        $layoutOption = trim(str_replace('\\', '/', $layoutOption), '/ ');
        if ($layoutType === '') {
            return '';
        }
        if ($layoutOption === '') {
            $layoutOption = 'default';
        }

        return 'layouts/' . $layoutType . '/' . $layoutOption;
    }

    private function getThemeContextService(): ThemeContextService
    {
        /** @var ThemeContextService $service */
        $service = ObjectManager::getInstance(ThemeContextService::class);
        return $service;
    }

    private function getPreviewNavigationResolver(): PreviewNavigationResolver
    {
        /** @var PreviewNavigationResolver $resolver */
        $resolver = ObjectManager::getInstance(PreviewNavigationResolver::class);
        return $resolver;
    }

    private function getThemePageTypeResolver(): ThemePageTypeResolver
    {
        /** @var ThemePageTypeResolver $resolver */
        $resolver = ObjectManager::getInstance(ThemePageTypeResolver::class);
        return $resolver;
    }

    private function loadThemeModel(int $themeId): ?WelineTheme
    {
        if ($themeId <= 0) {
            return null;
        }

        $theme = clone $this->welineTheme;
        $theme->clearData()->clearQuery()->load($themeId);
        return $theme->getId() ? $theme : null;
    }

    /**
     * Scope switch navigates without theme_id; recover storefront theme from
     * websites_theme_application, then Theme registered Default（不再读 theme_binding / is_active*）。
     */
    private function resolveThemeIdFromScopeBinding(?ScopeContext $scopeContext, string $editorArea): int
    {
        if (!$scopeContext instanceof ScopeContext) {
            return 0;
        }

        $area = $editorArea === PreviewContextService::AREA_BACKEND
            ? PreviewContextService::AREA_BACKEND
            : PreviewContextService::AREA_FRONTEND;
        $applicationArea = $area === PreviewContextService::AREA_BACKEND ? 'backend' : 'frontend';

        try {
            $identity = $scopeContext->identity;
            if ($identity instanceof ScopeIdentity
                && interface_exists(\Weline\Websites\Api\Theme\ThemeApplicationInterface::class)
            ) {
                /** @var ScopeIdentityCatalogInterface $catalog */
                $catalog = ObjectManager::getInstance(ScopeIdentityCatalogInterface::class);
                /** @var ScopeHierarchyInterface $hierarchy */
                $hierarchy = ObjectManager::getInstance(ScopeHierarchyInterface::class);
                /** @var \Weline\Websites\Api\Theme\ThemeApplicationInterface $applications */
                $applications = ObjectManager::getInstance(
                    \Weline\Websites\Api\Theme\ThemeApplicationInterface::class,
                );
                $authoritative = $catalog->authoritativeIdentity($identity);
                $keys = [];
                $cursor = $authoritative;
                do {
                    $keys[] = $cursor->canonicalKey();
                    $cursor = $hierarchy->parentIdentity($cursor);
                } while ($cursor !== null);
                $storeMode = $authoritative->storeMode ?? ScopeIdentity::MODE_NORMAL;
                $resolution = $applications->resolve($keys, $storeMode, $applicationArea);
                if ($resolution->reference !== null && $resolution->reference->themeId > 0) {
                    return $resolution->reference->themeId;
                }
            }
        } catch (\Throwable) {
            // Fall through to Theme registered Default.
        }

        try {
            $theme = ObjectManager::getInstance(ThemeContextService::class)
                ->resolveRegisteredDefaultTheme($applicationArea);
            if ($theme?->getId()) {
                return (int)$theme->getId();
            }
        } catch (\Throwable) {
        }

        return 0;
    }

    /**
     * Canvas preview must hit the selected website's mount on the current Host
     * (e.g. /~site/daocharms on p{hash}.test.weline.com). Bare / loads the default site.
     *
     * @param array<string,mixed>|null $scopeIdentity
     */
    private function resolveStorefrontMountPathForEditorScope(?array $scopeIdentity): string
    {
        if (!\is_array($scopeIdentity) || $scopeIdentity === []) {
            return '';
        }

        $kind = \strtolower(\trim((string)($scopeIdentity['scope_kind'] ?? '')));
        if ($kind === '' || $kind === ScopeIdentity::KIND_GLOBAL || $kind === 'global') {
            return '';
        }

        $websiteId = (int)($scopeIdentity['website_id'] ?? -1);
        $websiteCode = \strtolower(\trim((string)($scopeIdentity['website_code'] ?? '')));
        if ($websiteId < 0 || $websiteCode === '') {
            return '';
        }
        // Default website on the project Host is mount-less.
        if ($websiteId === 0 && $websiteCode === 'default') {
            return '';
        }

        $host = \strtolower(\trim((string)($this->request->getServer('HTTP_HOST') ?? '')));
        if ($host !== '' && \str_contains($host, ':')) {
            $host = \explode(':', $host, 2)[0];
        }
        if ($host === '') {
            return '';
        }

        // Standard project Host: synthetic /~site/{code} (no WebsiteDomain shell row).
        try {
            if (\class_exists(\Weline\Server\Api\Domain\LocalDomainPolicy::class)
                && \Weline\Server\Api\Domain\LocalDomainPolicy::isStandardProjectHost($host)
                && \class_exists(\Weline\Websites\Service\ProjectHostSiteMount::class)
            ) {
                $synthetic = \Weline\Websites\Service\ProjectHostSiteMount::editorMountPath(
                    $websiteId,
                    $websiteCode
                );
                if ($synthetic !== '') {
                    return $synthetic;
                }
            }
        } catch (\Throwable) {
        }

        // Host-only website domain (grocery.test.weline.com): site is selected by Host —
        // never prefix /~site/{code} (that path 404s on the dedicated Host).
        if ($this->requestHostIsWebsiteLocalDomain($websiteId, $host)) {
            return '';
        }

        try {
            if (!\class_exists(\Weline\Websites\Model\WebsiteDomain::class)) {
                return '';
            }
            /** @var \Weline\Websites\Model\WebsiteDomain $domains */
            $domains = ObjectManager::getInstance(\Weline\Websites\Model\WebsiteDomain::class);
            $rows = $domains->reset()
                ->where(\Weline\Websites\Model\WebsiteDomain::schema_fields_WEBSITE_ID, $websiteId)
                ->where(\Weline\Websites\Model\WebsiteDomain::schema_fields_DOMAIN, $host)
                ->select()
                ->fetchArray();
            $best = '';
            foreach ($rows as $row) {
                $data = \is_object($row) ? $row->getData() : (\is_array($row) ? $row : []);
                $sub = '/' . \trim(\str_replace('\\', '/', (string)($data[\Weline\Websites\Model\WebsiteDomain::schema_fields_SUB_PATH] ?? '')), '/');
                if ($sub === '/') {
                    continue;
                }
                $sub = \rtrim($sub, '/');
                if (\class_exists(\Weline\Websites\Service\ProjectHostSiteMount::class)
                    && \Weline\Websites\Service\ProjectHostSiteMount::conflictsWithDomainSubPath($sub)
                ) {
                    continue;
                }
                if (\strlen($sub) > \strlen($best)) {
                    $best = $sub;
                }
            }
            if ($best !== '') {
                return $best;
            }
        } catch (\Throwable) {
        }

        return '';
    }

    /**
     * Canvas Host policy (local edit):
     * - Standard project Host → same Host + /~site/{code} (never embed grocery.test).
     * - Already on this website's Host-only local domain (grocery.test…) → same Host
     *   (never embed p{hash}.test and strip /~site — that drops admin Session across Hosts).
     * - Absolute storefront_origin only when admin Host is neither of the above.
     *
     * @param array<string,mixed>|null $scopeIdentity
     */
    private function resolveStorefrontOriginForEditorScope(?array $scopeIdentity): string
    {
        if (!\is_array($scopeIdentity) || $scopeIdentity === []) {
            return '';
        }

        $kind = \strtolower(\trim((string)($scopeIdentity['scope_kind'] ?? '')));
        if ($kind === '' || $kind === ScopeIdentity::KIND_GLOBAL || $kind === 'global') {
            return '';
        }

        $websiteId = (int)($scopeIdentity['website_id'] ?? -1);
        $websiteCode = \strtolower(\trim((string)($scopeIdentity['website_code'] ?? '')));
        if ($websiteId < 0 || $websiteCode === '') {
            return '';
        }
        if ($websiteId === 0 && $websiteCode === 'default') {
            return '';
        }

        $requestHost = \strtolower(\trim((string)($this->request->getServer('HTTP_HOST') ?? '')));
        if ($requestHost !== '' && \str_contains($requestHost, ':')) {
            $requestHost = \explode(':', $requestHost, 2)[0];
        }
        // 本地编辑：项目 Host 上只走 /~site/{code}，禁止拼 grocery.test / ai-test-*.weline.test。
        try {
            if ($requestHost !== ''
                && \class_exists(\Weline\Server\Api\Domain\LocalDomainPolicy::class)
                && \Weline\Server\Api\Domain\LocalDomainPolicy::isStandardProjectHost($requestHost)
            ) {
                return '';
            }
        } catch (\Throwable) {
        }

        // Already on this website's bound Host-only domain → stay same-origin.
        // Otherwise resolveForWebsite prefers project-Host /~site and SSR embeds
        // p{hash}.test with empty mount (cross-Host), and refresh looks like logout.
        if ($requestHost !== '' && $this->requestHostIsWebsiteLocalDomain($websiteId, $requestHost)) {
            return '';
        }

        try {
            /** @var \Weline\Theme\Service\InstallLocalStorefrontBaseResolver $resolver */
            $resolver = ObjectManager::getInstance(
                \Weline\Theme\Service\InstallLocalStorefrontBaseResolver::class
            );
            $origin = \trim((string)($resolver->resolveForWebsite($websiteId, $websiteCode) ?? ''));
        } catch (\Throwable) {
            return '';
        }
        if ($origin === '') {
            return '';
        }

        $parts = \parse_url($origin);
        if (!\is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $originHost = \strtolower((string)$parts['host']);
        // Same Host → keep relative origin; mount_path (if any) is enough.
        if ($requestHost !== '' && $originHost === $requestHost) {
            return '';
        }

        $scheme = \strtolower((string)$parts['scheme']);
        if (!\in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';

        return $scheme . '://' . $originHost . $port;
    }

    /**
     * True when HTTP_HOST is a WebsiteDomain (or Website.URL) host for $websiteId.
     */
    private function requestHostIsWebsiteLocalDomain(int $websiteId, string $requestHost): bool
    {
        $requestHost = \strtolower(\trim($requestHost));
        if ($requestHost === '' || $websiteId < 0) {
            return false;
        }

        try {
            if (\class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                foreach (\Weline\Websites\Data\WebsiteData::domainsForWebsite($websiteId) as $domainRow) {
                    if (!\is_array($domainRow)) {
                        continue;
                    }
                    $domain = \strtolower(\trim((string)($domainRow['domain'] ?? '')));
                    if ($domain !== '' && $domain === $requestHost) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (\class_exists(\Weline\Websites\Model\Website::class)) {
                $raw = \Weline\Websites\Model\Website::resolveStorefrontBaseUrl($websiteId);
                if (\is_string($raw) && $raw !== '') {
                    $host = \strtolower((string)(\parse_url($raw, \PHP_URL_HOST) ?: ''));
                    if ($host !== '' && $host === $requestHost) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    private function persistEditorContext(array $overrides = []): array
    {
        // Don't let explicit "0" IDs wipe out request-derived theme selection (e.g. theme_id).
        foreach (['frontend_theme_id', 'backend_theme_id'] as $themeIdKey) {
            if (\array_key_exists($themeIdKey, $overrides) && (int)$overrides[$themeIdKey] <= 0) {
                unset($overrides[$themeIdKey]);
            }
        }

        $themeId = (int)$this->request->getParam('theme_id', 0);
        $editorArea = $this->resolveRequestedEditorArea(
            (string)($overrides['editor_area'] ?? PreviewContextService::AREA_BACKEND)
        );
        $previewArea = $this->resolveRequestedPreviewArea($editorArea);
        $overrides['editor_area'] = $previewArea;

        // If caller only passed theme_id (common in editor iframe refresh), map it to selected area.
        if ($themeId > 0
            && !isset($overrides['frontend_theme_id'])
            && !isset($overrides['backend_theme_id'])
        ) {
            if ($previewArea === PreviewContextService::AREA_BACKEND) {
                $overrides['backend_theme_id'] = $themeId;
            } else {
                $overrides['frontend_theme_id'] = $themeId;
            }
        }

        $context = $this->getPreviewContextService()->buildContext($overrides);
        $context = $this->getPreviewContextService()->ensureThemeIds($context, true, true);
        return $this->getPreviewContextService()->persistContext($context);
    }

    private function resolveRequestedEditorArea(string $default = PreviewContextService::AREA_FRONTEND): string
    {
        $rawEditorArea = (string)$this->request->getParam('editor_area', '');
        if ($rawEditorArea === '') {
            $rawEditorArea = (string)$this->request->getParam('preview_area', $default);
        }

        return $this->normalizeRequestedArea($rawEditorArea, $default);
    }

    private function resolveRequestedPreviewArea(string $default = PreviewContextService::AREA_FRONTEND): string
    {
        $rawPreviewArea = (string)$this->request->getParam('preview_area', '');
        if ($rawPreviewArea === '') {
            $rawPreviewArea = (string)$this->request->getParam('editor_area', $default);
        }

        return $this->normalizeRequestedArea($rawPreviewArea, $default);
    }

    private function normalizeRequestedArea(string $rawArea, string $default): string
    {
        $area = \strtolower(\trim($rawArea));
        if (\in_array($area, [PreviewContextService::AREA_FRONTEND, PreviewContextService::AREA_BACKEND], true)) {
            return $area;
        }

        return $this->getPreviewContextService()->normalizeArea($default);
    }

    private function buildFrontendPreviewUrl(
        array $context,
        string $pageType,
        string $layoutOption = 'default',
        ?string $previewBaseUrl = null,
        ?int $websiteId = null,
        ?string $websiteCode = null,
    ): string {
        $token = \trim((string)($context['preview_token'] ?? ''));
        if ($token === '') {
            throw new \InvalidArgumentException((string)__('Preview token is required'));
        }

        // Homepage must be "/" — getFrontendUrl('') reuses REQUEST_URI (query-bin under BinQuery).
        $baseUrl = $this->_url->getFrontendUrl(
            $this->getThemePageTypeResolver()->getFrontendUrlPathForPreview($pageType, $layoutOption)
        );
        if ($websiteId === null) {
            $scopePayload = $this->resolveEditorScopeIdentityPayload();
            if (\is_array($scopePayload) && $scopePayload !== []) {
                $kind = \strtolower(\trim((string)($scopePayload['scope_kind'] ?? '')));
                if ($kind === ScopeIdentity::KIND_WEBSITE || $kind === 'website'
                    || $kind === ScopeIdentity::KIND_STORE || $kind === 'store'
                    || $kind === ScopeIdentity::KIND_CHANNEL || $kind === 'channel'
                ) {
                    $websiteId = \max(0, (int)($scopePayload['website_id'] ?? 0));
                    $websiteCode = \strtolower(\trim((string)($scopePayload['website_code'] ?? '')));
                }
            }
        }
        $websiteCode = $websiteCode !== null ? \strtolower(\trim($websiteCode)) : null;
        if ($websiteCode === '') {
            $websiteCode = null;
        }

        /** @var \Weline\Theme\Service\ThemeFrontendPreviewBaseCatalog $catalog */
        $catalog = ObjectManager::getInstance(\Weline\Theme\Service\ThemeFrontendPreviewBaseCatalog::class);
        $chosenBase = \trim((string)$previewBaseUrl);
        // Default follows catalog is_default: project-Host → /~site/{code};
        // already on this site's Host-only domain → that domain (same entry Host).
        if ($chosenBase === '' && $websiteId !== null) {
            foreach ($catalog->listForWebsite($websiteId, (string)$websiteCode) as $item) {
                if (!empty($item['is_default']) && !empty($item['url'])) {
                    $chosenBase = (string)$item['url'];
                    break;
                }
            }
            if ($chosenBase === '') {
                foreach ($catalog->listForWebsite($websiteId, (string)$websiteCode) as $item) {
                    if (!empty($item['url'])) {
                        $chosenBase = (string)$item['url'];
                        break;
                    }
                }
            }
        }

        if ($chosenBase !== '' && $websiteId !== null) {
            $normalizedChosen = $catalog->normalizeBaseUrl($chosenBase);
            if ($normalizedChosen === ''
                || !$catalog->isAllowedBaseUrl($normalizedChosen, $websiteId, (string)$websiteCode)
            ) {
                throw new \InvalidArgumentException((string)__('预览地址不在允许列表中'));
            }
            /** @var ThemePreviewEntryApplication $previewEntry */
            $previewEntry = ObjectManager::getInstance(ThemePreviewEntryApplication::class);
            $routeOnly = $previewEntry->normalizeStorefrontPreviewBaseUrl($baseUrl, null, null);
            $baseUrl = $this->joinPreviewBaseWithRoute($normalizedChosen, $routeOnly);
        } else {
            /** @var ThemePreviewEntryApplication $previewEntry */
            $previewEntry = ObjectManager::getInstance(ThemePreviewEntryApplication::class);
            $baseUrl = $previewEntry->normalizeStorefrontPreviewBaseUrl($baseUrl, $websiteId, $websiteCode);
        }

        // Live preview URL must stay storefront-clean: never inherit canvas identity
        // that Url::getFrontendUrl may have picked up from the editor admin request.
        $baseUrl = PreviewContextService::stripEditorCanvasQueryFromStorefrontUrl($baseUrl);

        return $this->previewTokenService->getPreviewUrl($baseUrl, $token);
    }

    /**
     * Glue allowlisted origin[/mount] with storefront route path from admin getFrontendUrl.
     */
    private function joinPreviewBaseWithRoute(string $previewBase, string $routeUrl): string
    {
        $routeParts = \parse_url($routeUrl);
        $path = \is_array($routeParts) && isset($routeParts['path']) ? (string)$routeParts['path'] : '/';
        if ($path === '') {
            $path = '/';
        }
        $baseParts = \parse_url($previewBase);
        $mount = \is_array($baseParts) && isset($baseParts['path'])
            ? \rtrim((string)$baseParts['path'], '/')
            : '';
        if ($mount !== '' && $mount !== '/') {
            $mountLower = \strtolower($mount);
            $pathLower = \strtolower($path);
            if ($pathLower === $mountLower || \str_starts_with($pathLower, $mountLower . '/')) {
                $path = \substr($path, \strlen($mount));
                if ($path === false || $path === '') {
                    $path = '/';
                }
                if ($path[0] !== '/') {
                    $path = '/' . $path;
                }
            }
        }
        $query = \is_array($routeParts) && !empty($routeParts['query']) ? '?' . (string)$routeParts['query'] : '';
        $fragment = \is_array($routeParts) && !empty($routeParts['fragment']) ? '#' . (string)$routeParts['fragment'] : '';

        return \rtrim($previewBase, '/') . ($path === '/' ? '/' : $path) . $query . $fragment;
    }

    private function buildEditorShellUrl(array $context, string $pageType): string
    {
        $context = $this->getPreviewContextService()->buildContext(\array_replace($context, [
            'shell' => PreviewContextService::SHELL_THEME_EDITOR,
            'preview_token' => '',
            'target_type' => PreviewContextService::TARGET_TYPE_LAYOUT,
            'target_value' => $pageType,
        ]), false);
        $context = $this->getPreviewContextService()->ensureThemeIds($context, true, true);

        $editorArea = $this->getPreviewContextService()->normalizeArea(
            (string)($context['editor_area'] ?? PreviewContextService::AREA_FRONTEND)
        );
        $themeId = $this->getPreviewContextService()->getThemeIdForArea($editorArea, $context, true);
        $params = $this->getPreviewContextService()->toQueryParams($context);
        $params['theme_id'] = $themeId;
        $params['page_type'] = $pageType;
        $params['layout_type'] = $pageType;
        $params = array_replace($params, $this->buildThemeLayoutEditorLockParams($this->resolveVersionLayoutIdentity(
            $this->layoutIdentityInputForNavigationContext($context)
        )));
        $params['editor_area'] = $editorArea;
        $params['_t'] = \time();

        return $this->_url->getBackendUrl('theme/backend/theme-editor', $params);
    }

    /** @return array{editor_context:mixed}|array{} */
    private function layoutIdentityInputForNavigationContext(array $context): array
    {
        $editorContext = $context['editor_context'] ?? null;
        if ($editorContext === null || $editorContext === '') {
            return [];
        }

        return ['editor_context' => $editorContext];
    }

    private function themeRecordHasBackendArea(array $themeData): bool
    {
        $themeId = (int)($themeData['id'] ?? 0);
        $theme = $this->loadThemeModel($themeId);
        if (!$theme) {
            return false;
        }

        return $this->themeHasBackendDir($theme);
    }

    private function getPreviewPathByPageType(string $pageType): string
    {
        return $this->getThemePageTypeResolver()->getPreviewPathByPageType($pageType);
    }

    // ==================== 编辑锁定 API ====================

    /**
     * 检查编辑锁定状态 (Query)
     * 路由: /backend/theme-editor/check-lock (GET)
     * 
     * 返回当前锁定状态，如果被其他用户锁定，返回锁定信息
     */
    public function getCheckLock()
    {
        return $this->respondEditorLockAcquire($this->getEditorJsonPayload());
    }

    /**
     * Acquire/check editor lock via JSON body (preferred; avoids GET query truncation).
     * Route: /backend/theme-editor/check-lock (POST)
     */
    public function postCheckLock()
    {
        return $this->respondEditorLockAcquire($this->getEditorJsonPayload());
    }

    /** @param array<string,mixed> $payload */
    private function respondEditorLockAcquire(array $payload)
    {
        try {
            $lock = $this->editorLockIdentity($payload);
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }

        $userId = $this->session->getLoginUserID() ?: 0;
        $userName = $this->session->getLoginUsername() ?: '';
        $result = $this->editorLockService->acquireLock(
            $lock['theme_id'],
            $lock['page_type'],
            $userId,
            $userName,
            $lock['hash'],
        );
        $lockMeta = $this->editorLockService->describeAcquireResult($result, $userId);

        return $this->fetchJson([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $lockMeta,
        ]);
    }

    /**
     * 释放编辑锁定 (Query)
     * 路由: /backend/theme-editor/release-lock (POST)
     *
     * Must use getEditorJsonPayload() like check-lock: QueryBin outer body is the
     * WQB packet; only __theme_editor_request_params carries the inner editor claim.
     */
    public function postReleaseLock()
    {
        try {
            $lock = $this->editorLockIdentity($this->getEditorJsonPayload());
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }

        $userId = $this->session->getLoginUserID() ?: 0;
        $result = $this->editorLockService->releaseLock($lock['theme_id'], $lock['page_type'], $userId, $lock['hash']);

        return $this->fetchJson([
            'success' => $result,
            'message' => $result ? __('已释放编辑锁定') : __('释放锁定失败'),
        ]);
    }

    /**
     * 更新编辑活动时间 (Query)
     * 路由: /backend/theme-editor/update-activity (POST)
     * 
     * 用于保持锁定活跃，防止自动过期
     */
    public function postUpdateActivity()
    {
        try {
            $lock = $this->editorLockIdentity($this->getEditorJsonPayload());
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }

        $userId = $this->session->getLoginUserID() ?: 0;
        $result = $this->editorLockService->updateActivity($lock['theme_id'], $lock['page_type'], $userId, $lock['hash']);

        return $this->fetchJson([
            'success' => $result,
        ]);
    }

    /**
     * 请求接管编辑 (Query)
     * 路由: /backend/theme-editor/request-takeover (POST)
     */
    public function postRequestTakeover()
    {
        try {
            $lock = $this->editorLockIdentity($this->getEditorJsonPayload());
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }

        $userId = $this->session->getLoginUserID() ?: 0;
        $userName = $this->session->getLoginUsername() ?: '';
        $result = $this->editorLockService->requestTakeover(
            $lock['theme_id'],
            $lock['page_type'],
            $userId,
            $userName,
            $lock['hash'],
        );

        return $this->fetchJson($result);
    }

    /**
     * 检查是否有接管请求 (Query)
     * 路由: /backend/theme-editor/check-takeover-request (GET)
     * 
     * 当前锁定者调用此接口检查是否有人请求接管
     */
    public function getCheckTakeoverRequest()
    {
        try {
            $lock = $this->editorLockIdentity($this->getEditorJsonPayload());
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }
        $takeoverRequest = $this->editorLockService->getTakeoverRequest(
            $lock['theme_id'],
            $lock['page_type'],
            $lock['hash'],
        );

        return $this->fetchJson([
            'success' => true,
            'data' => [
                'has_takeover_request' => $takeoverRequest !== null,
                'takeover_request' => $takeoverRequest,
            ],
        ]);
    }

    /**
     * 强制接管编辑 (Query)
     * 路由: /backend/theme-editor/force-takeover (POST)
     */
    public function postForceTakeover()
    {
        try {
            $lock = $this->editorLockIdentity($this->getEditorJsonPayload());
        } catch (\Throwable $e) {
            return $this->fetchJson([
                'success' => false,
                'message' => $e->getMessage(),
                'saved_revision' => $e instanceof \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySaveException ? $e->receipt() : null,
            ]);
        }

        $userId = $this->session->getLoginUserID() ?: 0;
        $userName = $this->session->getLoginUsername() ?: '';
        $result = $this->editorLockService->forceTakeover(
            $lock['theme_id'],
            $lock['page_type'],
            $userId,
            $userName,
            $lock['hash'],
        );

        return $this->fetchJson($result);
    }

    private function normalizeSlotCodeParam(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = explode(',', $value);
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $codes = [];
        foreach ($value as $item) {
            $code = strtolower(trim((string)$item));
            if ($code === '') {
                continue;
            }
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    /**
     * URL-level widget library filters. These are intentionally separate from
     * slot accept/reject so a visual editor URL can shape the whole right panel.
     */
    private function getWidgetLibraryFilterOptionsFromRequest(): array
    {
        $keys = [
            'widget_allow_groups',
            'widget_reject_groups',
            'widget_allow_codes',
            'widget_reject_codes',
            'widget_allow_widgets',
            'widget_reject_widgets',
            'widget_allow_supports',
            'widget_reject_supports',
            'widget_allow_protocols',
            'widget_reject_protocols',
        ];

        $options = [];
        foreach ($keys as $key) {
            $codes = $this->normalizeSlotCodeParam($this->request->getParam($key, []));
            if ($codes !== []) {
                $options[$key] = $codes;
            }
        }

        return $options;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function normalizeLibraryTabsParam(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[,\s]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $tabs = [];
        foreach ($raw as $item) {
            $tab = strtolower(trim((string)$item));
            if ($tab === 'general' || $tab === 'basic') {
                $tabs[] = $tab;
            }
        }

        return array_values(array_unique($tabs));
    }

    /**
     * Theme-level disk catalog + active state (整盘).
     */
    public function getThemeTokens()
    {
        try {
            $theme = $this->resolveEditorThemeFromRequest();
            if (!$theme || !(int)$theme->getId()) {
                return $this->fetchJson(['success' => false, 'message' => __('请选择主题')]);
            }
            $input = $this->getEditorJsonPayload();
            $area = $this->resolveRequestedEditorArea((string)($input['editor_area'] ?? 'frontend'));
            $context = $this->validateLegacyEditorContext(
                $input,
                ThemeEditorContext::RESOURCE_APPEARANCE,
                (int)$theme->getId(),
                $area,
            );
            $scope = $this->legacyScopeForEditorContext($context);
            /** @var \Weline\Theme\Service\Disk\ThemeDiskEditorService $editor */
            $editor = ObjectManager::getInstance(\Weline\Theme\Service\Disk\ThemeDiskEditorService::class);
            $payload = $editor->getTokensPayload($theme, $area, $scope);

            return $this->fetchJson(['success' => true, 'data' => $payload]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function getThemeDiskTokens()
    {
        try {
            $theme = $this->resolveEditorThemeFromRequest();
            if (!$theme || !(int)$theme->getId()) {
                return $this->fetchJson(['success' => false, 'message' => __('请选择主题')]);
            }
            $input = $this->getEditorJsonPayload();
            $area = $this->resolveRequestedEditorArea((string)($input['editor_area'] ?? 'frontend'));
            $context = $this->validateLegacyEditorContext(
                $input,
                ThemeEditorContext::RESOURCE_APPEARANCE,
                (int)$theme->getId(),
                $area,
            );
            $panel = (string)($input['panel'] ?? '');
            $ref = (string)($input['ref'] ?? '');
            /** @var \Weline\Theme\Service\Disk\ThemeTokenCatalogService $catalog */
            $catalog = ObjectManager::getInstance(\Weline\Theme\Service\Disk\ThemeTokenCatalogService::class);
            $tokens = $catalog->getDiskTokensForRef($area, $theme, $panel, $ref);

            return $this->fetchJson([
                'success' => true,
                'data' => [
                    'panel' => $panel,
                    'ref' => $ref,
                    'tokens_json' => \json_encode($tokens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
                ],
            ]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function postDiskSave()
    {
        return $this->handleDiskSave(false);
    }

    public function postDiskSaveAs()
    {
        return $this->handleDiskSave(true);
    }

    public function postDiskSelect()
    {
        try {
            $theme = $this->resolveEditorThemeFromRequest();
            if (!$theme || !(int)$theme->getId()) {
                return $this->fetchJson(['success' => false, 'message' => __('请选择主题')]);
            }
            $data = $this->readJsonBody();
            $area = $this->resolveRequestedEditorArea((string)($data['editor_area'] ?? $this->request->getParam('editor_area', 'frontend')));
            $context = $this->validateLegacyEditorContext(
                $data,
                ThemeEditorContext::RESOURCE_APPEARANCE,
                (int)$theme->getId(),
                $area,
            );
            $panel = (string)($data['panel'] ?? 'color');
            $ref = (string)($data['ref'] ?? '');
            /** @var \Weline\Theme\Service\Disk\ThemeDiskEditorService $editor */
            $editor = ObjectManager::getInstance(\Weline\Theme\Service\Disk\ThemeDiskEditorService::class);
            $result = $editor->validateSelection($theme, $area, $panel, $ref);

            return $this->fetchJson(['success' => true, 'data' => $result, 'message' => __('色盘 Scope 草稿已校验')]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function postDiskDelete()
    {
        try {
            $theme = $this->resolveEditorThemeFromRequest();
            if (!$theme || !(int)$theme->getId()) {
                return $this->fetchJson(['success' => false, 'message' => __('请选择主题')]);
            }
            $data = $this->readJsonBody();
            $area = $this->resolveRequestedEditorArea((string)($data['editor_area'] ?? $this->request->getParam('editor_area', 'frontend')));
            $context = $this->validateLegacyEditorContext(
                $data,
                ThemeEditorContext::RESOURCE_APPEARANCE,
                (int)$theme->getId(),
                $area,
            );
            $panel = (string)($data['panel'] ?? 'color');
            $diskKey = (string)($data['disk_key'] ?? '');
            /** @var \Weline\Theme\Service\Disk\ThemeDiskEditorService $editor */
            $editor = ObjectManager::getInstance(\Weline\Theme\Service\Disk\ThemeDiskEditorService::class);
            $result = $editor->validateDelete($area, $panel, $diskKey);

            return $this->fetchJson(['success' => true, 'data' => $result, 'message' => __('删除 Scope 草稿已校验')]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    private function handleDiskSave(bool $forceNewKey)
    {
        try {
            $theme = $this->resolveEditorThemeFromRequest();
            if (!$theme || !(int)$theme->getId()) {
                return $this->fetchJson(['success' => false, 'message' => __('请选择主题')]);
            }
            $data = $this->readJsonBody();
            $area = $this->resolveRequestedEditorArea((string)($data['editor_area'] ?? $this->request->getParam('editor_area', 'frontend')));
            $context = $this->validateLegacyEditorContext(
                $data,
                ThemeEditorContext::RESOURCE_APPEARANCE,
                (int)$theme->getId(),
                $area,
            );
            $panel = (string)($data['panel'] ?? 'color');
            $name = trim((string)($data['name'] ?? ''));
            $baseFile = (string)($data['base_file'] ?? '');
            $tokens = is_array($data['tokens'] ?? null) ? $data['tokens'] : [];
            $diskKey = trim((string)($data['disk_key'] ?? ''));
            if ($forceNewKey || $diskKey === '') {
                $diskKey = 'disk-' . substr(bin2hex(random_bytes(4)), 0, 8);
            }
            if ($name === '') {
                $name = $diskKey;
            }
            /** @var \Weline\Theme\Service\Disk\ThemeDiskEditorService $editor */
            $editor = ObjectManager::getInstance(\Weline\Theme\Service\Disk\ThemeDiskEditorService::class);
            $result = $editor->prepareCustom($theme, $area, $panel, $diskKey, $name, $baseFile, $tokens);

            return $this->fetchJson([
                'success' => true,
                'data' => $result,
                'message' => $forceNewKey ? __('另存 Scope 草稿已校验') : __('主题盘 Scope 草稿已校验'),
            ]);
        } catch (\Weline\Framework\Http\ResponseTerminateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->fetchJson(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /** @param array<string,mixed> $input */
    private function validateLegacyEditorContext(
        array $input,
        string $resourceType,
        int $themeId,
        string $area,
    ): ThemeEditorContext {
        /** @var ThemeEditorContextFactory $factory */
        $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
        $context = $this->editorContextFromInput($input, $resourceType);
        if ($context->themeId !== $themeId || $context->area !== $area) {
            throw new \InvalidArgumentException('theme_editor_legacy_context_mismatch');
        }

        return $context;
    }

    /**
     * @param array<string,mixed> $input
     */
    private function resolveNodeUidFromEditorRequest(array $input): string
    {
        $nodeUid = \strtolower(\trim((string)($input['node_uid'] ?? $this->request->getParam('node_uid', ''))));
        if (\preg_match('/^[a-f0-9]{32}$/D', $nodeUid) === 1) {
            return $nodeUid;
        }

        $rawLayout = $input['layout_id'] ?? $this->request->getParam('layout_id', '');
        if (\is_string($rawLayout)) {
            $asUid = \strtolower(\trim($rawLayout));
            if (\preg_match('/^[a-f0-9]{32}$/D', $asUid) === 1) {
                return $asUid;
            }
        }

        $layoutId = (int)$rawLayout;
        if ($layoutId <= 0) {
            return '';
        }

        try {
            if (!$this->legacyThemeLayoutTableExists()) {
                return '';
            }
            $this->themeLayout->clearQuery()->clearData()->load($layoutId);
            $uid = \strtolower(\trim((string)$this->themeLayout->getNodeUid()));

            return \preg_match('/^[a-f0-9]{32}$/D', $uid) === 1 ? $uid : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function legacyThemeLayoutTableExists(): bool
    {
        try {
            return (bool)$this->themeLayout->getConnection()->getConnector()->tableExist(ThemeLayout::schema_table);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string,mixed> $input
     * @return array{node_uid:string,node:array<string,mixed>,context:ThemeEditorContext,state:array<string,mixed>}
     */
    private function resolveScopedDraftNode(array $input, string $nodeUid): array
    {
        $nodeUid = \strtolower(\trim($nodeUid));
        if (\preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) {
            throw new \InvalidArgumentException('theme_layout_node_uid_invalid');
        }

        $input = $this->redirectChromeWritePayload($input);
        $context = $this->requireLayoutWriteContext($input);
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $state = $workspace->load($context, true);
        $nodes = \is_array($state['draft_payload']['nodes'] ?? null) ? $state['draft_payload']['nodes'] : [];
        if (!isset($nodes[$nodeUid]) || !\is_array($nodes[$nodeUid])) {
            // 继承态预览中的全局 chrome 节点：回退到 homepage 载体查找。
            if ($context->layoutType !== ThemeLayout::PAGE_TYPE_HOME) {
                $carrierContext = $context->withLayoutType(ThemeLayout::PAGE_TYPE_HOME);
                $carrierState = $workspace->load($carrierContext, true);
                $carrierNodes = \is_array($carrierState['draft_payload']['nodes'] ?? null)
                    ? $carrierState['draft_payload']['nodes']
                    : [];
                if (isset($carrierNodes[$nodeUid]) && \is_array($carrierNodes[$nodeUid])) {
                    return [
                        'node_uid' => $nodeUid,
                        'node' => $carrierNodes[$nodeUid],
                        'context' => $carrierContext,
                        'state' => $carrierState,
                    ];
                }
            }
            throw new \RuntimeException((string)__('部件不存在'));
        }

        return [
            'node_uid' => $nodeUid,
            'node' => $nodes[$nodeUid],
            'context' => $context,
            'state' => $state,
        ];
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private function ensureScopedNodeI18nInstance(array $node, string $nodeUid): array
    {
        $config = \is_array($node['config'] ?? null) ? $node['config'] : [];
        $key = ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY;
        if (\trim((string)($config[$key] ?? '')) === '') {
            $config[$key] = 'wi_' . $nodeUid;
        }

        return $config;
    }

    /**
     * @param array<string,mixed> $config
     */
    private function resolveThemeConfigIdentifyForScopedNode(
        string $widgetModule,
        string $widgetType,
        string $widgetCode,
        string $area,
        array $config,
    ): string {
        $instanceId = \trim((string)($config[ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY] ?? ''));
        if ($instanceId !== '') {
            return ThemeData::getWidgetInstanceIdentify($instanceId, $area);
        }

        return $this->resolveThemeConfigIdentify($widgetModule, $widgetType, $widgetCode, $area);
    }

    /**
     * @param array{node_uid:string,node:array<string,mixed>,context:ThemeEditorContext,state:array<string,mixed>} $resolved
     * @param array<string,mixed> $params
     * @param array<string,mixed> $baseConfig
     * @return array<string,mixed>
     */
    private function composeScopedNodeConfigForLocale(
        array $resolved,
        array $params,
        string $identify,
        string $slotArea,
        string $area,
        array $baseConfig,
        ?string $locale,
    ): array {
        $config = $baseConfig;
        $nodeUid = $resolved['node_uid'];
        if ($locale !== null && $locale !== '') {
            $config = $this->mergeTranslatedPathsForLayout($config, $params, $identify, $locale, $slotArea, $area);
        }

        $draftPayload = \is_array($resolved['state']['draft_payload'] ?? null)
            ? $resolved['state']['draft_payload']
            : [];
        if ($locale === null || $locale === '') {
            $draftConfig = $draftPayload['nodes'][$nodeUid]['config'] ?? null;
            if (\is_array($draftConfig)) {
                $config = $draftConfig;
            }
        } else {
            // Locale overlays live in RESOURCE_I18N drafts, not layout.nodes.
            // Reading layout draft_payload.translations here always misses media/text i18n.
            $draftConfig = $this->loadScopedNodeI18nDraftOverlay(
                $resolved['context'],
                $nodeUid,
                (string)$locale,
            );
            if (\is_array($draftConfig)) {
                $config = $this->materializeWidgetConfigPaths($draftConfig, $config);
            }
        }

        return $this->materializeWidgetConfigPaths($config, []);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadScopedNodeI18nDraftOverlay(
        ThemeEditorContext $layoutContext,
        string $nodeUid,
        string $locale,
    ): ?array {
        $locale = \trim($locale);
        $nodeUid = \strtolower(\trim($nodeUid));
        if ($locale === '' || \strcasecmp($locale, 'default') === 0
            || \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1
        ) {
            return null;
        }

        try {
            $i18nContext = $layoutContext
                ->withResource(ThemeEditorContext::RESOURCE_I18N)
                ->withLocale($locale);
            /** @var ThemeScopedWorkspaceInterface $workspace */
            $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
            $state = $workspace->load($i18nContext, true);
            $translations = \is_array($state['draft_payload']['translations'] ?? null)
                ? $state['draft_payload']['translations']
                : [];
            $overlay = $translations[$nodeUid] ?? null;

            return \is_array($overlay) ? $overlay : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Persist locale widget overlays into RESOURCE_I18N (server-authoritative).
     * Client ownership remains as a revision sync path; this closes the gap where
     * media i18n only “validated” on save-widget-config and never wrote drafts.
     *
     * @param array<string,mixed> $configOverlay
     * @return array<string,mixed>|null
     */
    private function persistScopedNodeI18nOverlay(
        ThemeEditorContext $layoutContext,
        string $nodeUid,
        string $locale,
        array $configOverlay,
        string $actorId,
        string $actorName,
    ): ?array {
        $locale = \trim($locale);
        $nodeUid = \strtolower(\trim($nodeUid));
        if ($locale === '' || \strcasecmp($locale, 'default') === 0
            || \preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1
        ) {
            throw new \InvalidArgumentException('theme_widget_i18n_locale_invalid');
        }

        $changes = [];
        foreach ($configOverlay as $key => $value) {
            $key = \trim((string)$key);
            if ($key === '' || \str_contains($key, '/')
                || $key === ThemeData::WIDGET_I18N_INSTANCE_CONFIG_KEY
            ) {
                continue;
            }
            if (\is_string($value) && ThemeData::isBlankTranslationValue($value)) {
                continue;
            }
            if (\is_array($value) && ThemeData::isBlankTranslationValue($value)) {
                continue;
            }
            if (!\preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,254}$/D', $key)) {
                throw new \InvalidArgumentException('theme_widget_i18n_param_invalid');
            }
            $changes[] = [
                'op' => 'set',
                'path' => '/translations/' . $nodeUid . '/' . $key,
                'value' => $value,
            ];
        }
        if ($changes === []) {
            return null;
        }

        $i18nContext = $layoutContext
            ->withResource(ThemeEditorContext::RESOURCE_I18N)
            ->withLocale($locale);
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $state = $workspace->load($i18nContext, true);
        $expectedParent = $state['expected_parent_release_id'] ?? null;
        $expectedParent = $expectedParent === null || $expectedParent === ''
            ? null
            : (int)$expectedParent;

        return $workspace->applyChanges(
            $i18nContext,
            (int)($state['revision'] ?? 0),
            $expectedParent,
            $changes,
            $actorId,
            $actorName,
            'widget_i18n_changed',
        );
    }

    /** @param array<string,mixed> $input */
    private function requireLayoutWriteContext(
        array $input,
        ?int $expectedThemeId = null,
        ?string $expectedPageType = null,
    ): ThemeEditorContext {
        if (!array_key_exists('editor_context', $input)) {
            $requestContext = $this->request->getParam('editor_context', null);
            if ($requestContext !== null && $requestContext !== '') {
                $input['editor_context'] = $requestContext;
            }
        }
        /** @var ThemeEditorContextFactory $factory */
        $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
        $context = $this->editorContextFromInput($input, ThemeEditorContext::RESOURCE_LAYOUT);
        $this->assertRawLayoutContextMatches($input, $context);
        if (($expectedThemeId !== null && $expectedThemeId > 0 && $context->themeId !== $expectedThemeId)
            || ($expectedPageType !== null && $expectedPageType !== '' && $context->layoutType !== $expectedPageType)
        ) {
            throw new \InvalidArgumentException('theme_editor_write_context_mismatch');
        }

        return $context;
    }

    /**
     * 继承态 chrome 写改写到全局载体 homepage，并同步 editor_context.layout_type。
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function redirectChromeWritePayload(array $data): array
    {
        $area = (string)($data['area'] ?? '');
        $slotId = isset($data['slot_id']) ? (string)$data['slot_id'] : null;
        /** @var SharedChromeService $chrome */
        $chrome = ObjectManager::getInstance(SharedChromeService::class);
        if (!$chrome->isChromeTarget($area, $slotId)) {
            return $data;
        }

        if ($this->isProductLayoutEditorMode((string)($data['page_type'] ?? $data['layout_type'] ?? ''))) {
            throw new \InvalidArgumentException('product_layout_chrome_editing_forbidden');
        }

        try {
            if (!array_key_exists('editor_context', $data)) {
                $requestContext = $this->request->getParam('editor_context', null);
                if ($requestContext !== null && $requestContext !== '') {
                    $data['editor_context'] = $requestContext;
                }
            }
            /** @var ThemeEditorContextFactory $factory */
            $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
            $context = $this->editorContextFromInput($data, ThemeEditorContext::RESOURCE_LAYOUT);
        } catch (\Throwable) {
            return $data;
        }

        $writeType = $chrome->resolveWriteLayoutType($context, $area, $slotId);
        if ($writeType === $context->layoutType) {
            return $data;
        }

        $data['page_type'] = $writeType;
        $data['layout_type'] = $writeType;
        if (isset($data['editor_context']) && \is_array($data['editor_context'])) {
            $data['editor_context']['layout_type'] = $writeType;
        } elseif (isset($data['editor_context']) && \is_string($data['editor_context']) && $data['editor_context'] !== '') {
            $decoded = \json_decode($data['editor_context'], true);
            if (\is_array($decoded)) {
                $decoded['layout_type'] = $writeType;
                $data['editor_context'] = $decoded;
            }
        }

        return $data;
    }

    /** @param array<string,mixed> $input */
    private function assertRawLayoutContextMatches(array $input, ThemeEditorContext $context): void
    {
        $targetTypeFields = [
            'target_type',
            'theme_layout_target_type',
            'theme_layout_source_target_type',
            'virtual_target_type',
            'layout_lock_target_type',
        ];
        $checks = [
            'theme_id' => $context->themeId,
            'page_type' => $context->layoutType,
            'layout_type' => $context->layoutType,
            'layout_option' => $context->layoutOption,
            'editor_area' => $context->area,
            'preview_area' => $context->area,
            'target_type' => $context->targetType,
            'target_id' => $context->targetId,
            'theme_layout_target_type' => $context->targetType,
            'theme_layout_target_id' => $context->targetId,
            'theme_layout_source_target_type' => $context->targetType,
            'theme_layout_source_target_id' => $context->targetId,
            'virtual_target_type' => $context->targetType,
            'virtual_target_id' => $context->targetId,
            'layout_lock_target_type' => $context->targetType,
            'layout_lock_target_id' => $context->targetId,
        ];
        foreach ($checks as $field => $expected) {
            if (!array_key_exists($field, $input) || $input[$field] === '' || $input[$field] === null) {
                continue;
            }
            if (is_int($expected)) {
                $actual = (int)$input[$field];
            } else {
                $actual = trim((string)$input[$field]);
                $expected = trim((string)$expected);
                if (\in_array($field, $targetTypeFields, true)) {
                    $actual = \strtolower($actual);
                    $expected = \strtolower($expected);
                    // Preview shell target_type (layout|path|page) is not layout-identity
                    // target_type (global|website|…). Skip shell values so publish-and-exit
                    // / mixed previewContext blobs do not false-fail.
                    if (\in_array($actual, [
                        PreviewContextService::TARGET_TYPE_LAYOUT,
                        PreviewContextService::TARGET_TYPE_PATH,
                        PreviewContextService::TARGET_TYPE_PAGE,
                    ], true)) {
                        continue;
                    }
                }
            }
            if ($actual !== $expected) {
                throw new \InvalidArgumentException('theme_editor_raw_context_mismatch:' . $field);
            }
        }
        // Top-level locale/locale_code on widget-config / layout-config is the
        // translation target, not the editor identity. Identity locale lives in
        // editor_context only, so do not compare these fields here.
        // Structured scope ({identity: ScopeIdentity}|ScopeIdentity array) is also
        // owned by editor_context — never cast arrays to string ("Array") or it
        // false-fails every drag/save with theme_editor_raw_context_mismatch:scope.
        if (array_key_exists('scope', $input)) {
            $scopeValue = $input['scope'];
            if (!is_array($scopeValue)) {
                $scopeString = trim((string)$scopeValue);
                if ($scopeString !== '' && !$this->rawScopeClaimMatchesEditorContext($context, $scopeString)) {
                    throw new \InvalidArgumentException('theme_editor_raw_context_mismatch:scope');
                }
            }
        }
    }

    /**
     * Accept storageScope, legacy encoded scope, or bare website_code shorthand
     * (URL selector for Host-only sites: scope=grocery → grocery.default.default).
     * Website segment = first dotted part of websites storageScope.
     */
    private function rawScopeClaimMatchesEditorContext(ThemeEditorContext $context, string $scopeString): bool
    {
        if ($scopeString === $this->legacyScopeForEditorContext($context)
            || $scopeString === $context->scope->storageScope
        ) {
            return true;
        }
        if ($context->scope->provider !== 'websites') {
            return false;
        }
        $parts = \explode('.', $context->scope->storageScope);
        $websiteSegment = \strtolower(\trim((string)($parts[0] ?? '')));

        return $websiteSegment !== '' && \strtolower($scopeString) === $websiteSegment;
    }

    /** @return array{layout_option:string,scope:string,store_mode:string,target_type:string,target_id:int,locale_code:string} */
    private function layoutIdentityFromEditorContext(ThemeEditorContext $context): array
    {
        return [
            'layout_option' => $context->layoutOption,
            'scope' => $this->legacyScopeForEditorContext($context),
            'store_mode' => $context->scope->storeMode,
            'target_type' => $context->targetType,
            'target_id' => $context->targetId,
            'locale_code' => $context->locale === 'default' ? '' : $context->locale,
        ];
    }

    private function assertLayoutBelongsToEditorContext(
        ThemeLayout $layout,
        ThemeEditorContext $context,
    ): void {
        $identity = $this->layoutIdentityFromEditorContext($context);
        // Layout rows are stored under default locale identity; i18n overlays
        // live in scoped workspaces keyed by translation locale.
        if ($context->resourceType === ThemeEditorContext::RESOURCE_I18N) {
            $identity['locale_code'] = '';
        }
        $matches = (int)$layout->getData(ThemeLayout::schema_fields_THEME_ID) === $context->themeId
            && (string)$layout->getData(ThemeLayout::schema_fields_PAGE_TYPE) === $context->layoutType
            && (string)$layout->getData(ThemeLayout::schema_fields_LAYOUT_OPTION) === $identity['layout_option']
            && (string)$layout->getData(ThemeLayout::schema_fields_SCOPE) === $identity['scope']
            && (string)$layout->getData(ThemeLayout::schema_fields_LOCALE_CODE) === $identity['locale_code']
            && (string)$layout->getData(ThemeLayout::schema_fields_TARGET_TYPE) === $identity['target_type']
            && (int)$layout->getData(ThemeLayout::schema_fields_TARGET_ID) === $identity['target_id'];
        if (!$matches) {
            throw new \InvalidArgumentException('theme_editor_layout_context_mismatch');
        }
    }

    private function assertDraftLayout(ThemeLayout $layout): void
    {
        if ($layout->getStatus() !== ThemeLayout::STATUS_DRAFT) {
            throw new \InvalidArgumentException('theme_editor_published_layout_write_forbidden');
        }
    }

    /**
     * Accept either {node_uid|layout_id: sort_order} maps or list rows
     * [{node_uid|layout_id, sort_order}, ...].
     *
     * @return array<string,int>
     */
    private function normalizeEditorSortDataPayload(mixed $sortData): array
    {
        if (!\is_array($sortData) || $sortData === []) {
            return [];
        }

        if (!\array_is_list($sortData)) {
            $normalized = [];
            foreach ($sortData as $key => $sortOrder) {
                $key = \trim((string)$key);
                if ($key === '') {
                    continue;
                }
                $normalized[$key] = (int)$sortOrder;
            }

            return $normalized;
        }

        $normalized = [];
        foreach ($sortData as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $key = \trim((string)($row['node_uid'] ?? $row['layout_id'] ?? ''));
            if ($key === '') {
                continue;
            }
            $normalized[$key] = (int)($row['sort_order'] ?? 0);
        }

        return $normalized;
    }

    private function resolveSortKeyToNodeUid(
        string $key,
        array $draftNodes,
        ThemeScopedLayoutWriteService $layoutWriter,
    ): string {
        $resolved = $layoutWriter->resolveSortDataToNodeUids([$key => 0], $draftNodes);

        return (string)(array_key_first($resolved) ?? '');
    }

    private function resolveScopedNodeUidForRemoval(
        ThemeEditorContext $context,
        int $layoutId,
        string $preferredNodeUid = '',
    ): string {
        $preferredNodeUid = \strtolower(\trim($preferredNodeUid));
        if (\preg_match('/^[a-f0-9]{32}$/D', $preferredNodeUid) === 1) {
            return $preferredNodeUid;
        }
        if ($layoutId <= 0) {
            return '';
        }

        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $layoutContext = $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
        $state = $workspace->load($layoutContext, true);
        $nodes = \is_array($state['draft_payload']['nodes'] ?? null) ? $state['draft_payload']['nodes'] : [];
        foreach ($nodes as $uid => $node) {
            if (!\is_array($node)) {
                continue;
            }
            if ((int)($node['layout_id'] ?? 0) === $layoutId) {
                $resolved = \strtolower(\trim((string)($node['node_uid'] ?? $uid)));
                if (\preg_match('/^[a-f0-9]{32}$/D', $resolved) === 1) {
                    return $resolved;
                }
            }
        }

        return '';
    }

    private function removeScopedLayoutNodeFromWorkspace(ThemeEditorContext $context, string $nodeUid): bool
    {
        $nodeUid = \strtolower(\trim($nodeUid));
        if (\preg_match('/^[a-f0-9]{32}$/D', $nodeUid) !== 1) {
            return false;
        }

        // ChromePayload is the canonical owner for shared header/footer nodes,
        // including those shown while editing a product layout.
        $chromeRemoval = ObjectManager::getInstance(\Weline\Theme\Service\ThemeChromeWidgetRemovalService::class)
            ->remove($context, $nodeUid, 'backend-user:' . (string)($this->session->getUserId() ?? 0));
        if ($chromeRemoval !== null) {
            return true;
        }

        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $layoutContext = $context->withResource(ThemeEditorContext::RESOURCE_LAYOUT);
        $state = $workspace->load($layoutContext, true);
        $nodes = \is_array($state['draft_payload']['nodes'] ?? null) ? $state['draft_payload']['nodes'] : [];
        // Absence in this workspace is not proof of removal: the caller must
        // still try the shared homepage carrier before reporting an outcome.
        if (!\array_key_exists($nodeUid, $nodes)) {
            return false;
        }

        /** @var ThemeScopedLayoutWriteService $layoutWriter */
        $layoutWriter = ObjectManager::getInstance(ThemeScopedLayoutWriteService::class);
        $layoutWriter->removeWidget(
            $layoutContext,
            $nodeUid,
            'backend-user:' . (string)($this->session->getUserId() ?? 0),
            (string)($this->session->getUsername() ?? ''),
        );

        return true;
    }

    /**
     * remove-widget 等写路径：翻译层异常时不得阻断 JSON 成功/失败回包。
     */
    private function themeEditorPhrase(string $words): string
    {
        try {
            $translated = (string)__($words);
            return $translated !== '' ? $translated : $words;
        } catch (\Throwable) {
            return $words;
        }
    }

    /** @param array<string,mixed> $input */
    private function hasScopedReleasePublishedClaim(array $input): bool
    {
        $value = $input['scoped_release_published'] ?? null;

        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function assertCurrentScopedLayoutPublished(ThemeEditorContext $context): void
    {
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        // Drop any pre-publish request memo left by publishPending / chrome side-effects.
        $workspace->invalidateRequestLoadCache();
        $state = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);
        $publishedReleaseId = (int)($state['published_release_id'] ?? 0);
        $draftRevisionId = (int)($state['draft_revision_id'] ?? 0);
        $publishedRevisionId = (int)($state['published_revision_id'] ?? 0);
        if ($draftRevisionId <= 0) {
            return;
        }
        if ($publishedReleaseId <= 0
            || $draftRevisionId !== $publishedRevisionId
            || (string)($state['status'] ?? '') !== 'active'
        ) {
            throw new \RuntimeException(
                (string)__('布局发布回执无效，请再试一次发布。若仍失败请刷新编辑器后重试')
                ?: 'theme_scoped_layout_publish_receipt_invalid',
            );
        }
    }

    /** @param array<string,mixed> $input
     * @return array{theme_id:int,page_type:string,hash:string}
     */
    private function editorLockIdentity(array $input): array
    {
        if (!\array_key_exists('editor_context', $input)) {
            $requestContext = $this->request->getParam('editor_context', null);
            if ($requestContext !== null && $requestContext !== '') {
                $input['editor_context'] = $requestContext;
            }
        }
        /** @var ThemeEditorContextFactory $factory */
        $factory = ObjectManager::getInstance(ThemeEditorContextFactory::class);
        $context = $this->editorContextFromInput($input, ThemeEditorContext::RESOURCE_LAYOUT);
        $identity = $this->layoutIdentityFromEditorContext($context);
        $current = $this->versionService->getCurrentVersion($context->themeId, $context->layoutType, $identity);
        $versionId = $current instanceof ThemeLayoutVersion ? (int)$current->getVersionId() : 0;
        /** @var ThemeScopedWorkspaceInterface $workspace */
        $workspace = ObjectManager::getInstance(ThemeScopedWorkspaceInterface::class);
        $state = $workspace->load($context->withResource(ThemeEditorContext::RESOURCE_LAYOUT), true);
        $draftRevisionId = (int)($state['draft_revision_id'] ?? 0);

        return [
            'theme_id' => $context->themeId,
            'page_type' => $context->layoutType,
            'hash' => EditorLockService::hashLockIdentity($context, $versionId, $draftRevisionId),
        ];
    }

    private function legacyScopeForEditorContext(ThemeEditorContext $context): string
    {
        /** @var ThemeLayoutScopeNormalizer $normalizer */
        $normalizer = ObjectManager::getInstance(ThemeLayoutScopeNormalizer::class);

        return $normalizer->encodeStorageScope(
            $context->scope->storageScope,
            $context->scope->storeMode,
        );
    }

    private function readJsonBody(): array
    {
        $bodyParams = $this->request->getBodyParams();
        if (is_string($bodyParams)) {
            $decoded = json_decode($bodyParams, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        if (is_array($bodyParams) && $bodyParams !== []) {
            return $bodyParams;
        }
        $params = $this->request->getParams();

        return is_array($params) ? $params : [];
    }
}
