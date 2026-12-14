<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Theme\Observer;

use Weline\Framework\Cache\RuntimeCachePolicy;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Cookie;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\StateManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\TemplateRenderRouteTrace;
use Weline\Framework\View\Template;
use Weline\Theme\Api\DefaultThemeInterface;
use Weline\Theme\Helper\LayoutPathResolver;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Helper\ThemeModeResolver;
use Weline\Theme\Model\ThemeVirtualLayout;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\Storefront\StorefrontRenderContextBag;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemeMetaIdentityService;
use Weline\Theme\Service\ThemePageTypeResolver;
use Weline\Theme\Service\ThemeTargetTypeRegistry;
use Weline\Theme\Service\ThemeVirtualLayoutService;

final class ControllerFetchFileBeforeRequestCacheState
{
    public array $themeByAreaCache = [];
    public array $layoutConfigCache = [];
    public array $colorsCache = [];
    public array $resolvedLayoutPathCache = [];
    public array $layoutParamsRequestCache = [];
}

/**
 * 控制器模板获取前观察者
 * 根据控制器的 layoutType 自动加载对应的主题布局
 */
class ControllerFetchFileBefore implements ObserverInterface
{
    private const RUNTIME_CACHE_TTL = 86400;
    private const MAX_RUNTIME_CACHE_ENTRIES = 2048;

    private static ?ControllerFetchFileBeforeRequestCacheState $mainRequestCache = null;
    /** @var \WeakMap<\Fiber, ControllerFetchFileBeforeRequestCacheState>|null */
    private static ?\WeakMap $fiberRequestCaches = null;
    private static bool $stateManagerRegistered = false;
    /** @var array<string, array{expires_at: float, value: mixed}> */
    private static array $runtimeCache = [];

    private WelineTheme $welineTheme;

    private ThemeContextService $themeContext;

    private ThemePageTypeResolver $pageTypeResolver;

    private ThemeModeResolver $themeModeResolver;

    public function __construct(
        WelineTheme $welineTheme,
        ThemeContextService $themeContext,
        ThemePageTypeResolver $pageTypeResolver,
        ThemeModeResolver $themeModeResolver,
    )
    {
        $this->welineTheme = $welineTheme;
        $this->themeContext = $themeContext;
        $this->pageTypeResolver = $pageTypeResolver;
        $this->themeModeResolver = $themeModeResolver;
    }

    private static function registerStateManager(): void
    {
        if (self::$stateManagerRegistered) {
            return;
        }
        if (class_exists(StateManager::class)) {
            StateManager::registerResetCallback('Theme_ControllerFetchFileBefore', [self::class, 'resetRequestCache']);
            self::$stateManagerRegistered = true;
        }
    }

    /** WLS 请求结束后清空请求级缓存 */
    public static function resetRequestCache(): void
    {
        self::resetCurrentRequestCacheState();
    }

    public static function clearRuntimeCache(): void
    {
        self::$runtimeCache = [];
        self::resetCurrentRequestCacheState();
    }

    public static function processCacheItemCount(): int
    {
        return count(self::$runtimeCache);
    }

    /**
     * Path-aligned account layouts: customer/account/{action} → layoutType account/{action} + option default.
     * Legacy account.auth still resolves to layouts/account/auth.phtml (Multipass / 旧入口).
     *
     * @return array<string, array{type:string,option:string}>
     */
    private function accountPathAlignedLayouts(): array
    {
        return [
            'account.auth' => ['type' => 'account', 'option' => 'auth'],
            'account/login' => ['type' => 'account/login', 'option' => 'default'],
            'account/register' => ['type' => 'account/register', 'option' => 'default'],
            'account/forgot-password' => ['type' => 'account/forgot-password', 'option' => 'default'],
            'account/set-password' => ['type' => 'account/set-password', 'option' => 'default'],
            'account/social-login' => ['type' => 'account/social-login', 'option' => 'default'],
        ];
    }

    private function resolveFastAccountAuthLayout(
        DataObject $eventData,
        Template $template,
        string $contentTemplateFileName,
        string $layoutTypePath = 'account',
        string $layoutOption = 'auth'
    ): void {
        $layoutTypePath = trim(str_replace('\\', '/', $layoutTypePath), '/');
        $layoutOption = trim($layoutOption);
        if ($layoutTypePath === '') {
            $layoutTypePath = 'account';
        }
        if ($layoutOption === '') {
            $layoutOption = 'default';
        }
        // Nested path layouts live under Customer; legacy auth option too.
        $layoutTemplate = 'Weline_Customer::theme/frontend/layouts/'
            . $layoutTypePath . '/' . $layoutOption . '.phtml';
        $eventData->setData('contentTemplate', $contentTemplateFileName);
        $eventData->setData('layoutTemplate', $layoutTemplate);
        $eventData->setData('fileName', $contentTemplateFileName);
        $eventData->setData('layoutType', $layoutTypePath);
        $eventData->setData('layoutOption', $layoutOption);

        $template->setData('contentTemplate', $contentTemplateFileName);
        $template->setData('layoutTemplate', $layoutTemplate);
        $template->setData('fileName', $contentTemplateFileName);
        $template->setData('layoutType', $layoutTypePath);
        $template->setData('layoutOption', $layoutOption);
        $meta = $template->getData('meta');
        if (!\is_array($meta)) {
            $meta = [];
        }
        $meta['layoutType'] = $layoutTypePath;
        $meta['layoutOption'] = $layoutOption;
        if ($layoutTypePath === 'account/login') {
            $meta['__force_login_stage'] = true;
        }
        if ($layoutTypePath === 'account/register') {
            $meta['__force_register_stage'] = true;
        }
        // Default storefront chrome on; preserve explicit controller meta.
        $template->setData('meta', $this->ensureStorefrontChromeVisibilityDefaults($meta));

        // Match the regular layout context so nested Partials retain the selected theme.
        $template->setData('theme', [
            'area' => 'frontend',
            'colorMode' => $this->themeModeResolver->resolve('frontend'),
            'layoutType' => $layoutTypePath,
            'layoutOption' => $layoutOption,
            'theme' => $this->resolveThemeForLayout('frontend'),
        ]);
    }

    private function resolveFastAccountChallengeLayout(DataObject $eventData, Template $template, string $contentTemplateFileName): void
    {
        $layoutTemplate = 'Weline_Customer::theme/frontend/layouts/account/challenge.phtml';
        $eventData->setData('contentTemplate', $contentTemplateFileName);
        $eventData->setData('layoutTemplate', $layoutTemplate);
        $eventData->setData('fileName', $contentTemplateFileName);
        $eventData->setData('layoutType', 'account');
        $eventData->setData('layoutOption', 'challenge');

        $template->setData('contentTemplate', $contentTemplateFileName);
        $template->setData('layoutTemplate', $layoutTemplate);
        $template->setData('fileName', $contentTemplateFileName);
        $template->setData('layoutType', 'account');
        $template->setData('layoutOption', 'challenge');
        $meta = $template->getData('meta');
        if (!\is_array($meta)) {
            $meta = [];
        }
        $meta['layoutType'] = 'account';
        $meta['layoutOption'] = 'challenge';
        $template->setData('meta', $this->ensureStorefrontChromeVisibilityDefaults($meta));
    }

    public function execute(Event &$event): void
    {
        /** @var DataObject $eventData */
        $eventData = $event->getData('data');
        
        if (!$eventData instanceof DataObject) {
            return;
        }

        $layoutType = $eventData->getData('layoutType');
        if (empty($layoutType)) {
            try {
                /** @var \Weline\Theme\Service\LayoutResolveService $layoutResolve */
                $layoutResolve = ObjectManager::getInstance(\Weline\Theme\Service\LayoutResolveService::class);
                $resolved = $layoutResolve->resolveFromRequest(
                    ObjectManager::getInstance(Request::class)
                );
                if (($resolved['claimed'] ?? false) && ($resolved['layout_path'] ?? '') !== '') {
                    $option = (string)($resolved['layout_option'] ?? 'default');
                    if ($option === '') {
                        $option = 'default';
                    }
                    $layoutType = (string)$resolved['layout_path'] . '.' . $option;
                    $eventData->setData('layoutType', $layoutType);
                    if (($resolved['entity_slug'] ?? '') !== '') {
                        $eventData->setData('layout_entity_slug', (string)$resolved['entity_slug']);
                    }
                }
            } catch (\Throwable) {
                return;
            }
            if (empty($layoutType)) {
                return;
            }
        }

        $request = ObjectManager::getInstance(Request::class);
        $controller = $eventData->getData('controller');
        $isBackendRequest = $this->isBackendRequest($request, $controller);
        $fileName = $eventData->getData('fileName');
        $contentTemplateFileName = $fileName;
        $accountPathLayouts = $this->accountPathAlignedLayouts();
        if (isset($accountPathLayouts[(string)$layoutType])) {
            $spec = $accountPathLayouts[(string)$layoutType];
            // Nested public routes have a default option, but an explicit
            // selected option must survive the original-template fallback too.
            $accountOption = str_contains((string)$layoutType, '.')
                ? $spec['option']
                : ($this->resolveExplicitLayoutOption($eventData, $request) ?: $spec['option']);
            $this->resolveFastAccountAuthLayout(
                $eventData,
                Template::getInstance(),
                (string)$contentTemplateFileName,
                $spec['type'],
                $accountOption
            );
            // Keep auth controller data, then select the normal published page/partials snapshot.
        }
        if ((string)$layoutType === 'account.challenge') {
            $this->resolveFastAccountChallengeLayout($eventData, Template::getInstance(), (string)$contentTemplateFileName);
            return;
        }
        $contentTemplateFileName = $fileName; // 统一用初始控制器模板路径作为内容模板

        // 判断区域（frontend/backend）
        $area = 'frontend';
        $editorArea = '';
        if ($request && $isBackendRequest) {
            $editorArea = (string)$request->getParam('editor_area', '');
            if ($editorArea === '') {
                $editorArea = (string)$request->getParam('preview_area', '');
            }
            $editorArea = strtolower(trim($editorArea));
            // Backend requests stay on the backend layout. The visual canvas is the
            // real storefront (or real admin) URL, not a theme-editor preview shell.
            $area = 'backend';
        }
        
        // 设置主题相关数据到 theme 对象中（由Helper处理业务逻辑，不在模板中处理）
        $template = Template::getInstance();
        $welineThemeColorMode = $this->themeModeResolver->resolve($area);
        $requestCache = self::requestCacheState();
        
        // 获取当前主题：预览 / 激活由 ThemeContextService 统一解析
        // 主题编辑器预览链路（含 backend 预览）也必须允许读取 preview 主题上下文，
        // 否则会错误回退到当前激活主题，导致 backend 预览显示成 frontend 主题结果。
        $requestPath = strtolower(trim((string)($request?->getUrlPath() ?? '')));
        $isThemeEditorPreviewRoute = $requestPath !== ''
            && (
                str_contains(rtrim($requestPath, '/') . '/', '/theme/backend/theme-editor/')
                || str_contains($requestPath, '/theme/backend/config/layout/preview')
                || str_contains($requestPath, '/theme/backend/index/preview')
            );
        $allowPreviewTheme = !$isBackendRequest
            || $editorArea === 'frontend'
            || ($editorArea === 'backend' && $isThemeEditorPreviewRoute);
        $theme = \Weline\Framework\Runtime\TraceGate::measurePhase(
            \Weline\Theme\Service\ThemeLayoutBudgetPhases::L0_CONTEXT,
            function () use ($area, $allowPreviewTheme) {
                \Weline\Theme\Service\ThemePdpBudgetPhases::reserveTraceBuckets();

                return \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'theme.layout.context',
                    fn() => $this->resolveThemeForLayout($area, $allowPreviewTheme),
                );
            },
        );

        // 如果没有指定 layoutType，使用默认值（确保布局信息始终存在）
        $originalLayoutType = $layoutType;

        // // 如果文件名包含 '::'，说明是模块路径，不处理（保持原有逻辑）
        // if (strpos($fileName, '::') !== false) {
        //     return;
        // }
        try {

            // 解析布局类型和选项
            // - 点号：'account.auth' → layoutType=account, option=auth（扁平 option）
            // - 斜杠嵌套：'account/login' → layoutType=account/login，option 另取（默认 default）
            //   对应文件 layouts/account/login/default.phtml
            // - 仅类型：'homepage' → layoutType=homepage
            $layoutOption = null;
            $explicitLayoutOption = $this->resolveExplicitLayoutOption($eventData, $request);
            
            // 检查是否包含点号（嵌套 layoutType 用 /，不在此拆分）
            $dotPos = strpos($layoutType, '.');
            if ($dotPos !== false) {
                // 包含点号，分割为布局类型和布局选项
                $parts = explode('.', $layoutType, 2);
                
                $layoutType = trim($parts[0]);  // 布局类型：account
                $layoutOption = isset($parts[1]) && !empty(trim($parts[1])) ? trim($parts[1]) : null; // 布局选项：auth（代码中明确指定，优先级最高）
            } elseif ($explicitLayoutOption !== '') {
                $layoutOption = $explicitLayoutOption;
            }

            // 先解析 scope 和 configCacheKey，再按需 performanceLoad（有 layoutConfig 缓存则跳过）
            $scope = $this->resolveRequestLayoutScope(
                $area,
                $this->resolveExplicitScopeParam($request, $area),
                $isBackendRequest,
                $isThemeEditorPreviewRoute,
            );

            self::registerStateManager();
            // Pin ThemeData on every request before layoutConfig cache branches.
            // Cache hits used to skip setCurrentTheme, leaving Env module Default
            // in ThemeData while design templates still render via $theme — head
            // CSS packs then published under /static/Weline/Theme/... and 404'd
            // design-only leaves (header/footer unstyled; page widgets still OK).
            if ($theme instanceof \Weline\Theme\Model\WelineTheme && (int)$theme->getId() > 0) {
                ThemeData::setCurrentTheme($theme);
                ThemeData::setCurrentArea($area);
            }
            $themeId = $theme instanceof \Weline\Theme\Model\WelineTheme ? ((int)$theme->getId() ?: 0) : 0;
            $configCacheKey = "{$themeId}_{$area}_{$scope}";
            $runtimeCacheAllowed = $this->isRuntimeCacheAllowed($request, $isBackendRequest);
            $didPerformanceLoad = false;
            if (isset($requestCache->layoutConfigCache[$configCacheKey])) {
                $layoutConfig = $requestCache->layoutConfigCache[$configCacheKey];
            } elseif ($runtimeCacheAllowed && ($runtimeLayoutConfig = self::runtimeCacheGet('layout_config|' . $configCacheKey))[0]) {
                $layoutConfig = is_array($runtimeLayoutConfig[1]) ? $runtimeLayoutConfig[1] : [];
                $requestCache->layoutConfigCache[$configCacheKey] = $layoutConfig;
            } else {
                \Weline\Framework\Runtime\TraceGate::measurePhase('theme.layout.performance_load', fn() => ThemeData::performanceLoad(scope: $scope));
                $didPerformanceLoad = true;
                $layoutConfig = ThemeData::getLayoutConfig($area, $scope);
                $requestCache->layoutConfigCache[$configCacheKey] = $layoutConfig;
                if ($runtimeCacheAllowed) {
                    self::runtimeCacheSet('layout_config|' . $configCacheKey, $layoutConfig);
                }
            }

            // W3：primeStorefront 延后到「固化控制器模板未命中」分支；命中则禁 prime（防双渲）。

            // 配置来自元数据配置的布局：仅当控制器未显式传入「类型.选项」时才用 theme 的 layoutConfig 同步 option。
            // 否则会把 default.blank 强行改回 layoutConfig['default']（多为 default），导致 iframe/offcanvas 仍套 default.default。
            $hadExplicitLayoutSpec = str_contains((string)$originalLayoutType, '.') || $explicitLayoutOption !== '';
            if (!$hadExplicitLayoutSpec && isset($layoutConfig[$layoutType]) && $layoutOption !== $layoutConfig[$layoutType]) {
                $layoutOption = $layoutConfig[$layoutType];
            }

            // 如果代码中没有指定布局选项，则从配置中获取；
            // 当配置缺少该布局键时，保留请求的 layoutType，仅回退 option=default。
            if ($layoutOption === null || $layoutOption === '') {
                if (isset($layoutConfig[$layoutType])) {
                    // 从配置中获取布局选项
                    $layoutOption = $layoutConfig[$layoutType] ?? 'default';
                } else {
                    // 配置里没有当前布局键时，不应篡改 layoutType（避免 homepage 被错误降级为 default）
                    $layoutOption = 'default';
                }
            }
            
            // 无论是否找到布局模板，都要设置布局信息到 theme 对象中（供 head partial 使用）
            // 将所有主题相关数据统一放到 theme 对象中（包括主题对象本身）
            $themeData = [
                'area' => $area,
                'colorMode' => $welineThemeColorMode,
                'layoutType' => $layoutType,
                'layoutOption' => $layoutOption,
                'theme' => $theme, // 主题对象本身，供模板直接使用
            ];
            $template->setData('theme', $themeData);
            $template->setData('layoutType', $layoutType);
            $template->setData('layoutOption', $layoutOption);

            if (isset($requestCache->colorsCache[$configCacheKey])) {
                $colors = $requestCache->colorsCache[$configCacheKey];
            } elseif ($runtimeCacheAllowed && ($runtimeColors = self::runtimeCacheGet('colors|' . $configCacheKey))[0]) {
                $colors = is_array($runtimeColors[1]) ? $runtimeColors[1] : [];
                $requestCache->colorsCache[$configCacheKey] = $colors;
            } else {
                $colors = \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'theme.layout.colors',
                    static fn(): array => self::loadThemeColors($area, $scope, $theme),
                );
                $requestCache->colorsCache[$configCacheKey] = $colors;
                if ($runtimeCacheAllowed) {
                    self::runtimeCacheSet('colors|' . $configCacheKey, $colors);
                }
            }
            $template->setData('colors', $colors);

            // Select a normal source snapshot; original layout is the fallback when no derived source is needed.
            $solidifiedExecutablePath = null;
            $usedSolidifiedControllerTemplate = false;
            $layoutEntityThemeId = 0;
            $forceOriginalSolidifyGate = false;
            if ($area === 'frontend') {
                try {
                    $layoutEntityThemeId = ObjectManager::getInstance(DefaultThemeInterface::class)
                        ->resolveLayoutEntityCatalogThemeId($theme);
                } catch (\Throwable) {
                    $layoutEntityThemeId = (int)$themeId > 0 ? (int)$themeId : 0;
                }
            }
            // Async solidify gate: stale/pending → enqueue + original template (do not read old derived).
            if ($area === 'frontend' && $layoutEntityThemeId > 0 && \trim((string)$layoutType) !== '') {
                try {
                    $editorMode = \trim((string)$request->getParam('editor_mode', ''));
                    $isEditorOrPreview = ($editorMode === '1' || \strtolower($editorMode) === 'true');
                    if (!$isEditorOrPreview) {
                        try {
                            $isEditorOrPreview = ObjectManager::getInstance(
                                \Weline\Theme\Service\PreviewTokenService::class,
                            )->isPreviewMode();
                        } catch (\Throwable) {
                            $isEditorOrPreview = false;
                        }
                    }
                    if (!$isEditorOrPreview) {
                        /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate $solidifyGate */
                        $solidifyGate = ObjectManager::getInstance(
                            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate::class,
                        );
                        $storeMode = 'normal';
                        try {
                            $identity = RequestContext::scopeIdentity();
                            if ($identity !== null) {
                                $mode = \trim((string)($identity->storeMode ?? ''));
                                if ($mode !== '') {
                                    $storeMode = $mode;
                                }
                            }
                        } catch (\Throwable) {
                            // keep normal
                        }
                        $decision = \Weline\Framework\Runtime\TraceGate::measurePhase(
                            'theme.layout.solidify_gate',
                            fn() => $solidifyGate->evaluate(
                                $layoutEntityThemeId,
                                (string)$area,
                                (string)$scope,
                                $storeMode,
                                (string)$layoutType,
                                (string)($layoutOption ?: 'default'),
                            ),
                        );
                        $forceOriginalSolidifyGate = (bool)($decision['use_original_template'] ?? false);
                    }
                } catch (\Throwable $gateError) {
                    Env::log_error('theme/request_solidify_gate', $gateError->getMessage());
                }
            }
            if ($area === 'frontend' && $layoutEntityThemeId > 0 && \trim((string)$layoutType) !== '' && !$forceOriginalSolidifyGate) {
                try {
                    if (!$didPerformanceLoad) {
                        ThemeData::setCurrentTheme($theme);
                        ThemeData::setCurrentArea($area);
                    }
                    /** @var \Weline\Theme\Service\LayoutEntity\SolidifiedControllerTemplateResolver $solidifiedResolver */
                    $solidifiedResolver = ObjectManager::getInstance(
                        \Weline\Theme\Service\LayoutEntity\SolidifiedControllerTemplateResolver::class,
                    );
                    $sourceTargets = \Weline\Framework\Runtime\TraceGate::measurePhase(
                        'theme.layout.targets',
                        fn() => $this->resolveVirtualLayoutTargets($request),
                    );
                    $sourceTarget = $sourceTargets[0] ?? ['target_type' => 'global', 'target_id' => 0];
                    $solidifiedExecutablePath = \Weline\Framework\Runtime\TraceGate::measurePhase(
                        'theme.layout.solidified_resolve',
                        fn() => $solidifiedResolver->resolveExecutableLayoutPath(
                            $layoutEntityThemeId,
                            (string)$layoutType,
                            (string)$layoutOption,
                            (string)$area,
                            (string)$sourceTarget['target_type'],
                            (int)$sourceTarget['target_id'],
                        ),
                    );
                    // 无固化物：不在热路径强造 bake（msg-3：双无用原布局）；升级/编辑/注入收集才 bake。
                    // 指纹过期由 RequestSolidifyGate 入队异步重固，本请求已强制原模板。
                    if (\is_string($solidifiedExecutablePath) && $solidifiedExecutablePath !== '' ) {
                        $usedSolidifiedControllerTemplate = true;
                        \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPublishedSlotHost
                            ::markSolidifiedControllerTemplateSelected(true);
                        try {
                            /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRuntime $entityRuntime */
                            $entityRuntime = ObjectManager::getInstance(
                                \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRuntime::class,
                            );
                            $entityRuntime->markEntityTemplateActive($solidifiedExecutablePath);
                            $entityRuntime->markSkipSlotProcessing(true);
                        } catch (\Throwable) {
                            // best-effort
                        }
                    }
                } catch (\Throwable $e) {
                    // Missing V/R inputs cannot be represented by the current source fallback.
                    if (str_starts_with($e->getMessage(), 'historical_')) {
                        throw $e;
                    }
                    // fail-open 本意是不 500 店面，但全静默会让「发布成功却回退源模板」
                    // 成为零证据幽灵故障（fcdcmotor 实测：产物 identity 失配被丢弃后
                    // 内存重建异常在此被吞，店面持续渲染模板 fallback 而无任何日志）。
                    // 代价可控：该路径本身只在产物缺失/异常时命中，正常渲染不会刷屏。
                    try {
                        Env::log_error(
                            'theme/solidified_resolve_fallback',
                            'layout=' . $layoutType . '/' . $layoutOption . ' theme=' . $layoutEntityThemeId
                            . ' target=' . ($sourceTarget['target_type'] ?? 'global') . ':' . (int)($sourceTarget['target_id'] ?? 0)
                            . ' error=' . get_class($e) . ': ' . $e->getMessage(),
                        );
                    } catch (\Throwable) {
                        // logging must never break the request path
                    }
                    $solidifiedExecutablePath = null;
                    $usedSolidifiedControllerTemplate = false;
                }
            }
            \Weline\Framework\Runtime\TraceGate::measurePhase(
                'theme.layout.record_selection',
                fn() => $this->recordSolidifiedLayoutSelection(
                    $usedSolidifiedControllerTemplate,
                    $solidifiedExecutablePath,
                    $layoutEntityThemeId,
                    (int)$themeId,
                    (string)$layoutType,
                ),
            );
            $virtualLayout = null;
            $virtualLayoutFilePath = null;
            $resolvedLayoutPath = null;
            if ($usedSolidifiedControllerTemplate && \is_string($solidifiedExecutablePath)) {
                $resolvedLayoutPath = $solidifiedExecutablePath;
            } else {
                $virtualLayout = \Weline\Framework\Runtime\TraceGate::measurePhase('theme.layout.virtual', fn() => $this->resolveVirtualLayoutForRequest($request, $themeId, $area, $scope, (string)$layoutType, (string)$layoutOption));
                if (is_array($virtualLayout)) {
                    $resolvedLayoutPath = (string)$virtualLayout['module_path'];
                    $virtualLayoutFilePath = (string)$virtualLayout['file_path'];
                    $template->setData('themeVirtualLayout', $virtualLayout);
                } else {
                    $layoutPath = LayoutPathResolver::buildLayoutPath($fileName, $area, $layoutType, $layoutOption);
                    $pathCacheKey = "{$layoutPath}|{$themeId}|{$area}";
                    if (array_key_exists($pathCacheKey, $requestCache->resolvedLayoutPathCache)) {
                        $resolvedLayoutPath = $requestCache->resolvedLayoutPathCache[$pathCacheKey];
                    } elseif ($runtimeCacheAllowed && ($runtimeResolvedPath = self::runtimeCacheGet('layout_path|' . $pathCacheKey))[0]) {
                        $resolvedLayoutPath = $runtimeResolvedPath[1];
                        $requestCache->resolvedLayoutPathCache[$pathCacheKey] = $resolvedLayoutPath;
                    } else {
                        $resolvedLayoutPath = LayoutPathResolver::resolveLayoutTemplate($layoutPath, $theme, $area);
                        $requestCache->resolvedLayoutPathCache[$pathCacheKey] = $resolvedLayoutPath;
                        if ($runtimeCacheAllowed) {
                            self::runtimeCacheSet('layout_path|' . $pathCacheKey, $resolvedLayoutPath);
                        }
                    }
                }
            }
            if ($resolvedLayoutPath) {
                $layoutTargets = $this->resolveVirtualLayoutTargets($request);
                // L1 request + process layout_params keys must include lang so
                // localized widget labels do not bleed across locales.
                // Prefer path-aware storefront locale (same as WidgetI18n) — WelineEnv::getLang()
                // can lag behind REQUEST_URI under concurrent WLS Fibers.
                $lang = \Weline\Theme\Helper\WidgetI18n::storefrontLocale();
                if ($lang === '') {
                    $lang = class_exists(Cookie::class) ? WelineEnv::getLang() : 'zh_Hans_CN';
                }
                $paramsCacheKey = "{$configCacheKey}|{$layoutType}|{$layoutOption}|lang:{$lang}";
                if (!empty($layoutTargets)) {
                    $paramsCacheKey .= '|targets:' . $this->buildTargetCacheSuffix($layoutTargets);
                }
                if (is_array($virtualLayout)) {
                    $paramsCacheKey .= '|virtual:' . (int)($virtualLayout['asset_id'] ?? 0) . ':' . (int)($virtualLayout['version_id'] ?? 0);
                }
                $capturedSource = \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'theme.layout.source_snapshot',
                    static function () use ($usedSolidifiedControllerTemplate, $solidifiedExecutablePath): ?array {
                        $sourceSnapshot = \Weline\Theme\Service\LayoutEntity\ThemeLayoutSourceSnapshot::current();

                        return $usedSolidifiedControllerTemplate && $sourceSnapshot !== null
                            ? $sourceSnapshot->source((string)$solidifiedExecutablePath) : null;
                    },
                );
                $sourcePath = is_array($capturedSource)
                    ? $capturedSource['origin']
                    : ($virtualLayoutFilePath ?: LayoutPathResolver::getLayoutFilePath($resolvedLayoutPath, $theme, $area));
                $compiledPath = null;
                // Mutable file timestamps cannot identify the captured revision.
                $compiledLayoutFresh = false;
                $runtimeParamsCacheKey = null;
                $cachedLayoutParams = null;
                if ($compiledLayoutFresh && isset($requestCache->layoutParamsRequestCache[$paramsCacheKey])) {
                    $cachedLayoutParams = $this->sanitizeRuntimeLayoutParams($requestCache->layoutParamsRequestCache[$paramsCacheKey]);
                } elseif ($compiledLayoutFresh && $runtimeCacheAllowed) {
                    $runtimeParamsCacheKey = 'layout_params|' . $paramsCacheKey
                        . '|' . filemtime((string)$sourcePath)
                        . '|' . filemtime((string)$compiledPath);
                    $runtimeParams = self::runtimeCacheGet($runtimeParamsCacheKey);
                    if ($runtimeParams[0] && is_array($runtimeParams[1])) {
                        $cachedLayoutParams = $this->sanitizeRuntimeLayoutParams($runtimeParams[1]);
                        $requestCache->layoutParamsRequestCache[$paramsCacheKey] = $cachedLayoutParams;
                    }
                }
                if (is_array($cachedLayoutParams)) {
                    ThemeData::setCurrentTheme($theme);
                    ThemeData::setCurrentArea($area);
                    $themeData = [
                        'area' => $area,
                        'colorMode' => $welineThemeColorMode,
                        'layoutType' => $layoutType,
                        'layoutOption' => $layoutOption,
                        'theme' => $theme,
                    ];
                    $template->setData('theme', $themeData);
                    $template->setData('layoutType', $layoutType);
                    $template->setData('layoutOption', $layoutOption);
                    $template->setData('colors', $requestCache->colorsCache[$configCacheKey] ?? []);
                    $existingMeta = $template->getData('meta');
                    if (!is_array($existingMeta)) {
                        $existingMeta = [];
                    }
                    $existingMeta = $this->preserveAssignedTitleInMeta($existingMeta, $template, $request);
                    $existingMeta = $this->sanitizeRuntimeLayoutParams($existingMeta);
                    // wave9-9s4: drop leaked showHeader/showFooter=false from Template bag on
                    // chrome-on storefront layouts (anonymous `/` + `/products` 丢壳).
                    $existingMeta = $this->stripLeakedStorefrontChromeFlags(
                        $existingMeta,
                        (string)$layoutType,
                    );
                    // wave9-9s3: DB/cache layout params may omit showHeader — Taglib
                    // `if(($meta['showHeader'] ?? null))` treats missing as false → 丢顶栏.
                    $template->setData('meta', $this->ensureStorefrontChromeOnForLayout(
                        $this->ensureStorefrontChromeVisibilityDefaults(array_merge(
                            $cachedLayoutParams,
                            $existingMeta
                        )),
                        (string)$layoutType,
                    ));
                    $eventData->setData('contentTemplate', $fileName);
                    $eventData->setData('layoutTemplate', $resolvedLayoutPath);
                    $eventData->setData('fileName', $fileName);
                    $eventData->setData('layoutType', $layoutType);
                    $eventData->setData('layoutOption', $layoutOption);
                    $template->setData('contentTemplate', $fileName);
                    $template->setData('layoutTemplate', $resolvedLayoutPath);
                    $template->setData('fileName', $fileName);
                    if ($this->shouldUseMetaTitle($template, $request) && !empty($cachedLayoutParams['title'])) {
                        $template->assign('title', $cachedLayoutParams['title']);
                    }
                    $this->publishLayoutSeoFallback($template->getData('meta') ?: $cachedLayoutParams);
                    $this->publishPageTitleToSeoBag($template, is_array($template->getData('meta')) ? (array)$template->getData('meta') : $cachedLayoutParams, $request);
                    $this->applyHomepageLayoutSkipContentFetch(
                        $eventData,
                        (string)$layoutType,
                        (string)$resolvedLayoutPath
                    );
                    $this->logThemeLayoutResolved($eventData, (string)$fileName, (string)$resolvedLayoutPath, (string)$fileName, $controller);
                    return;
                }

                ThemeData::setCurrentTheme($theme);
                ThemeData::setCurrentArea($area);
                if (!$didPerformanceLoad) {
                    \Weline\Framework\Runtime\TraceGate::measurePhase('theme.layout.performance_load', fn() => ThemeData::performanceLoad(scope: $scope));
                }

                // 将原模板路径保存为变量，供布局模板使用
                // 布局模板可以通过 $this->getData('contentTemplate') 获取原模板路径
                // 然后使用 $this->fetch($contentTemplate) 渲染原模板内容
                $eventData->setData('contentTemplate', $contentTemplateFileName);
                $eventData->setData('layoutTemplate', $resolvedLayoutPath);
                $eventData->setData('fileName', $fileName);
                $eventData->setData('layoutType', $layoutType);
                $eventData->setData('layoutOption', $layoutOption);
                
                // 同时将 contentTemplate 传递给模板数据，方便布局模板直接使用
                $template->setData('contentTemplate', $contentTemplateFileName);
                $template->setData('layoutTemplate', $resolvedLayoutPath);
                $template->setData('fileName', $fileName);
                $template->setData('layoutType', $layoutType);
                $template->setData('layoutOption', $layoutOption);

                // 加载布局文件的参数配置（自动读取 @param 定义的参数）
                // 构建 meta_identify：layouts.{layoutType} 或 layouts.{layoutType}.{layoutOption}
                // 注意：meta_identify 格式应该是 theme.{area}.layouts.{layoutType} 或 theme.{area}.layouts.{layoutType}.{layoutOption}
                $metaIdentify = "layouts.{$layoutType}";
                if ($layoutOption && $layoutOption !== 'default') {
                    $metaIdentify .= ".{$layoutOption}";
                }else{
                    $metaIdentify = "layouts.{$layoutType}.default";
                }
                
                // 读取布局文件的参数配置值
                // 注意：getFileParams 内部会处理 identify 格式，但需要确保 ThemeData 已正确初始化
                $layoutFilePath = $virtualLayoutFilePath ?: LayoutPathResolver::getLayoutFilePath($resolvedLayoutPath, $theme, $area);
                $layoutMetaIdentity = $this->extractLayoutMetaIdentity($layoutFilePath, $resolvedLayoutPath, $area);
                $layoutDefinitions = \Weline\Framework\Runtime\TraceGate::measurePhase('theme.layout.definitions', fn() => ThemeData::getParamDefinitions($metaIdentify));
                $layoutParams = \Weline\Framework\Runtime\TraceGate::measurePhase('theme.layout.params', fn() => ThemeData::getFileParams($metaIdentify, $scope));

                // 模板头 @param.showHeader {default=true} 等：DB/缓存可能只有部分键。
                // 缺键必须用布局文件 meta 区 default 补齐（不仅 empty($layoutParams) 时才解析）。
                if ($layoutFilePath && is_file($layoutFilePath)) {
                    $parsedMeta = \Weline\Framework\Runtime\TraceGate::measurePhase(
                        'theme.layout.meta_parse',
                        static fn(): array => \Weline\Theme\Helper\ComponentMetaParser::parse($layoutFilePath),
                    );
                    if (!empty($parsedMeta['params']) && is_array($parsedMeta['params'])) {
                        $formattedParams = LayoutPathResolver::formatParsedParams($parsedMeta['params']);
                        if (empty($layoutDefinitions)) {
                            $layoutDefinitions = $formattedParams;
                        } else {
                            foreach ($formattedParams as $paramName => $paramDef) {
                                if (!isset($layoutDefinitions[$paramName])) {
                                    $layoutDefinitions[$paramName] = $paramDef;
                                }
                            }
                        }
                        foreach ($formattedParams as $paramName => $paramDef) {
                            if (\array_key_exists($paramName, $layoutParams)) {
                                continue;
                            }
                            $defaultValue = $paramDef['default'] ?? null;
                            if ($defaultValue === 'true' || $defaultValue === true) {
                                $defaultValue = true;
                            } elseif ($defaultValue === 'false' || $defaultValue === false) {
                                $defaultValue = false;
                            }
                            $layoutParams[$paramName] = $defaultValue;
                        }
                    }
                }

                // 定义表有 default、但文件解析未覆盖到的键（仅 Meta 定义）同样补齐
                foreach ($layoutDefinitions as $paramName => $paramDef) {
                    if (!\is_string($paramName) || \array_key_exists($paramName, $layoutParams)) {
                        continue;
                    }
                    if (!\is_array($paramDef) || !\array_key_exists('default', $paramDef)) {
                        continue;
                    }
                    $defaultValue = $paramDef['default'];
                    if ($defaultValue === 'true' || $defaultValue === true) {
                        $defaultValue = true;
                    } elseif ($defaultValue === 'false' || $defaultValue === false) {
                        $defaultValue = false;
                    }
                    $layoutParams[$paramName] = $defaultValue;
                }
                
                // 确保即使没有参数，也至少设置一个空的 meta 数组，避免模板中访问 meta 时出错
                if (empty($layoutParams)) {
                    $layoutParams = [];
                }
                // 将所有参数统一设置到 meta 数组中（供模板使用 {{meta.参数}} 语法）
                $existingMeta = $template->getData('meta');
                if (!is_array($existingMeta)) {
                    $existingMeta = [];
                }
                $existingMeta = $this->preserveAssignedTitleInMeta($existingMeta, $template, $request);
                // WLS Template singleton can leak prior-request meta.content into the next
                // layout. That suppresses homepage nested w:slot trees (homepage-hero etc.).
                $existingMeta = $this->sanitizeRuntimeLayoutParams($existingMeta);
                // wave9-9s4: same leak can carry showHeader/showFooter=false onto homepage/products.
                $existingMeta = $this->stripLeakedStorefrontChromeFlags(
                    $existingMeta,
                    (string)$layoutType,
                );
                $layoutStaticMeta = array_merge($layoutMetaIdentity, $layoutParams);
                // 关于主题的元数据传递给模板数据（performanceLoad 已在前面统一调用）
                // 注意：必须使用 getMeta() 而不是 get()
                // get() 方法用于获取 .value 格式的配置值，对于非 .value 格式会调用 MetaData::get()
                // MetaData::get() 会返回 MetaData 对象，创建对象时会进行数据库查询，可能导致阻塞
                // getMeta() 方法从性能缓存中读取，不会触发额外的数据库查询
                // WS1: layout path consumes storefront.render_context.v1 —
                // theme_meta via ThemeData::getMeta; website_table_snapshot via Bag
                // (fill remains Installer/Websites; Theme never installs a parallel bag).
                $themeMetaDataObj = \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'theme.layout.theme_meta',
                    static function () use ($area, $layoutType) {
                        StorefrontRenderContextBag::websiteTableSnapshot();

                        return ThemeData::getMeta("theme.{$area}.layouts.{$layoutType}");
                    },
                );
                if ($themeMetaDataObj && !empty($themeMetaDataObj['meta_data'])) {
                    // 合并 meta_data 中的配置值到 metaData
                    $layoutStaticMeta = array_merge($layoutStaticMeta, $themeMetaDataObj['meta_data']);
                    $layoutStaticMeta = $this->mergeLayoutMetaIdentity($layoutStaticMeta, $themeMetaDataObj['meta_data']);
                }
                $targetIdentify = $this->buildTargetMetaIdentify($area, $layoutTargets, (string)$layoutType, (string)$layoutOption);
                if ($targetIdentify !== '' && !empty($layoutDefinitions)) {
                    /** @var ThemeMetaIdentityService $metaIdentityService */
                    $metaIdentityService = ObjectManager::getInstance(ThemeMetaIdentityService::class);
                    $layoutStaticMeta = \Weline\Framework\Runtime\TraceGate::measurePhase(
                        'theme.layout.target_overrides',
                        fn(): array => $metaIdentityService->mergeTargetOverrides(
                            $theme,
                            $area,
                            $layoutStaticMeta,
                            $targetIdentify,
                            $layoutDefinitions,
                            $scope,
                            null
                        ),
                    );
                }
                $layoutStaticMeta = $this->sanitizeRuntimeLayoutParams($layoutStaticMeta);
                $metaData = $this->ensureStorefrontChromeOnForLayout(
                    $this->ensureStorefrontChromeVisibilityDefaults(
                        array_merge($layoutStaticMeta, $existingMeta)
                    ),
                    (string)$layoutType,
                );
                
                // 将 meta 数据设置到模板中（转义处理由模板自行决定）
                $template->setData('meta', $metaData);
                $this->publishLayoutSeoFallback($metaData);
                $this->publishPageTitleToSeoBag($template, $metaData, $request);
                $requestCache->layoutParamsRequestCache[$paramsCacheKey] = $layoutStaticMeta;
                if ($runtimeCacheAllowed && $runtimeParamsCacheKey !== null) {
                    self::runtimeCacheSet($runtimeParamsCacheKey, $layoutStaticMeta);
                }

                // 如果控制器没有设置标题，则从 meta 中获取默认标题并设置
                if ($this->shouldUseMetaTitle($template, $request) && !empty($metaData['title'])) {
                    $template->assign('title', $metaData['title']);
                }
                $this->applyHomepageLayoutSkipContentFetch(
                    $eventData,
                    (string)$layoutType,
                    (string)$resolvedLayoutPath
                );
                \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'theme.layout.log_resolved',
                    fn() => $this->logThemeLayoutResolved(
                        $eventData,
                        (string)$contentTemplateFileName,
                        (string)$resolvedLayoutPath,
                        (string)$fileName,
                        $controller
                    ),
                );
            }
            // 如果布局模板不存在，保持原路径（回退机制），但布局信息已设置到 theme 对象中
        } catch (\Throwable $e) {
            $this->logThemeLayoutResolveException($e, $eventData, $fileName, $controller);
            if (str_starts_with($e->getMessage(), 'historical_')) {
                throw $e;
            }
            // 如果出现异常，至少设置基本的主题数据（包括主题对象和默认布局信息）
            // 确保模板可以正常使用主题数据
            if (empty($layoutType)) {
                $layoutType = 'default';
            }
            if (empty($layoutOption)) {
                $layoutOption = 'default';
            }
            $themeData = [
                'area' => $area,
                'colorMode' => $welineThemeColorMode,
                'layoutType' => $layoutType,
                'layoutOption' => $layoutOption,
                'theme' => $theme, // 主题对象本身，供模板直接使用
            ];
            $template->setData('theme', $themeData);
            $template->setData('layoutType', $layoutType);
            $template->setData('layoutOption', $layoutOption);

            if (!isset($scope)) {
                $scope = $this->resolveRequestLayoutScope(
                    $area,
                    null,
                    $isBackendRequest,
                    $isThemeEditorPreviewRoute,
                );
            }
            // 性能极客模式：在事件中统一读取所有CSS颜色变量，转换为colors数组，供所有模板直接使用
            $colors = self::loadThemeColors($area, $scope, $theme);
            $template->setData('colors', $colors);
            
            // 保持原路径，不影响原有功能
            return;
        }
    }

    private function resolveRequestLayoutScope(
        string $area,
        ?string $explicitScope,
        bool $isBackendRequest,
        bool $requiresFrozenScope,
    ): string {
        // Ordinary backend chrome is global and does not pass through storefront
        // website detection. Keep that layout lookup explicit without installing a
        // synthetic request identity that ACL or business code could mistake as real.
        // Scope-aware editor/preview routes still use the fail-closed resolver below.
        if ($area === ThemeContextService::AREA_BACKEND
            && $isBackendRequest
            && !$requiresFrozenScope
            && RequestContext::scopeIdentity() === null
        ) {
            return ThemeContextService::DEFAULT_SCOPE;
        }

        return $this->themeContext->resolveCurrentScope($area, $explicitScope);
    }

    private function resolveExplicitLayoutOption(DataObject $eventData, ?Request $request): string
    {
        foreach ([
            $eventData->getData('layoutOption'),
            $request ? $this->readRequestValue($request, 'layout_option') : null,
            $request ? $this->readRequestValue($request, 'layoutOption') : null,
        ] as $value) {
            if (!\is_scalar($value)) {
                continue;
            }
            $layoutOption = \trim(\str_replace('\\', '/', (string)$value), '/ ');
            if ($layoutOption !== '') {
                return $layoutOption;
            }
        }

        return '';
    }

    private function resolveExplicitScopeParam(?Request $request, string $area): ?string
    {
        if ($request === null) {
            return null;
        }

        foreach (['scope_' . $area, 'scope'] as $key) {
            $value = $this->readRequestValue($request, $key);
            if (!\is_scalar($value)) {
                continue;
            }
            $scope = \trim((string)$value);
            if ($scope !== '') {
                return $scope;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveVirtualLayoutForRequest(
        ?Request $request,
        int $themeId,
        string $area,
        string $scope,
        string $layoutType,
        string $layoutOption
    ): ?array {
        $layoutType = trim($layoutType);
        $layoutOption = trim($layoutOption);
        if ($layoutType === '' || $layoutOption === '') {
            return null;
        }

        try {
            /** @var ThemeVirtualLayoutService $virtualLayoutService */
            $virtualLayoutService = ObjectManager::getInstance(ThemeVirtualLayoutService::class);
            return $virtualLayoutService->resolvePublishedRuntimeLayout(
                $layoutType,
                $layoutOption,
                $themeId,
                $area,
                $scope,
                $this->resolveVirtualLayoutTargets($request),
                RequestContext::locale(),
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{target_type:string,target_id:int}>
     */
    private function resolveVirtualLayoutTargets(?Request $request): array
    {
        if ($request === null) {
            return [];
        }

        $targets = [];
        $rawChain = $this->readRequestValue($request, 'theme_layout_target_chain');
        if (is_string($rawChain) && trim($rawChain) !== '') {
            $decoded = json_decode($rawChain, true);
            $rawChain = json_last_error() === JSON_ERROR_NONE ? $decoded : [];
        }
        if (is_array($rawChain)) {
            foreach ($rawChain as $target) {
                if (!is_array($target)) {
                    continue;
                }
                $this->appendVirtualLayoutTarget(
                    $targets,
                    (string)($target['target_type'] ?? ''),
                    (int)($target['target_id'] ?? 0)
                );
            }
        }

        $this->appendVirtualLayoutTarget(
            $targets,
            (string)$this->readRequestValue($request, 'theme_layout_source_target_type'),
            (int)$this->readRequestValue($request, 'theme_layout_source_target_id')
        );
        $this->appendVirtualLayoutTarget(
            $targets,
            (string)$this->readRequestValue($request, 'theme_layout_target_type'),
            (int)$this->readRequestValue($request, 'theme_layout_target_id')
        );

        return array_values($targets);
    }

    private function readRequestValue(Request $request, string $key): mixed
    {
        $value = null;
        try {
            $value = $request->getData($key);
        } catch (\Throwable) {
        }
        if ($value !== null && $value !== '') {
            return $value;
        }

        try {
            $value = $request->getParam($key, null);
        } catch (\Throwable) {
        }
        if ($value !== null && $value !== '') {
            return $value;
        }

        try {
            return $request->getGet($key, '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, array{target_type:string,target_id:int}> $targets
     */
    private function appendVirtualLayoutTarget(array &$targets, string $targetType, int $targetId): void
    {
        $targetType = strtolower(trim($targetType));
        if ($targetType === '' || $targetType === ThemeVirtualLayout::TARGET_GLOBAL) {
            return;
        }

        $targetKey = $targetType . ':' . $targetId;
        if (isset($targets[$targetKey])) {
            return;
        }

        /** @var ThemeTargetTypeRegistry $targetTypeRegistry */
        $targetTypeRegistry = ObjectManager::getInstance(ThemeTargetTypeRegistry::class);
        if (!$targetTypeRegistry->isValidTarget($targetType, $targetId)) {
            return;
        }

        $targets[$targetKey] = [
            'target_type' => $targetType,
            'target_id' => $targetId,
        ];
    }

    /**
     * @param list<array{target_type:string,target_id:int}> $targets
     */
    private function buildTargetCacheSuffix(array $targets): string
    {
        $parts = [];
        foreach ($targets as $target) {
            $targetType = strtolower(trim((string)($target['target_type'] ?? '')));
            $targetId = (int)($target['target_id'] ?? 0);
            if ($targetType === '' || $targetType === ThemeVirtualLayout::TARGET_GLOBAL || $targetId < 0) {
                continue;
            }
            $parts[] = $targetType . ':' . $targetId;
        }

        return implode(',', $parts);
    }

    /**
     * @param list<array{target_type:string,target_id:int}> $targets
     */
    private function buildTargetMetaIdentify(string $area, array $targets, string $layoutType, string $layoutOption): string
    {
        if (empty($targets)) {
            return '';
        }

        $target = $targets[0];
        $targetType = (string)($target['target_type'] ?? '');
        $targetId = (int)($target['target_id'] ?? 0);
        if ($targetType === '' || $targetType === ThemeVirtualLayout::TARGET_GLOBAL || $targetId < 0) {
            return '';
        }

        /** @var ThemeMetaIdentityService $metaIdentityService */
        $metaIdentityService = ObjectManager::getInstance(ThemeMetaIdentityService::class);
        return $metaIdentityService->targetIdentify($area, $targetType, $targetId, $layoutType, $layoutOption);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractLayoutMetaIdentity(?string $layoutFilePath, string $resolvedLayoutPath = '', string $area = 'frontend'): array
    {
        $identity = $this->extractLayoutMetaIdentityFromFile($layoutFilePath);
        if (!empty($identity['layout_name'])) {
            return $identity;
        }

        if (strpos($resolvedLayoutPath, '::') !== false) {
            [, $relativePath] = explode('::', $resolvedLayoutPath, 2);
            $defaultPath = LayoutPathResolver::getDefaultLayoutPath($relativePath, $area);
            $defaultIdentity = $this->extractLayoutMetaIdentityFromFile($defaultPath);
            if (!empty($defaultIdentity['layout_name'])) {
                return array_merge($defaultIdentity, $identity);
            }
        }

        return $identity;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractLayoutMetaIdentityFromFile(?string $layoutFilePath): array
    {
        if (!$layoutFilePath || !is_file($layoutFilePath)) {
            return [];
        }

        try {
            $parsed = \Weline\Theme\Helper\ComponentMetaParser::parse($layoutFilePath);
        } catch (\Throwable) {
            return [];
        }

        return $this->mergeLayoutMetaIdentity([], $parsed['meta'] ?? []);
    }

    /**
     * @param array<string, mixed> $metaData
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function mergeLayoutMetaIdentity(array $metaData, array $source): array
    {
        $name = $this->normalizeMetaAttribute($source['name'] ?? null);
        if ($name !== '') {
            $metaData['layout_name'] = $name;
            $metaData['name'] = $name;
        }

        $description = $this->normalizeMetaAttribute($source['description'] ?? null);
        if ($description !== '') {
            $metaData['layout_description'] = $description;
            if (empty($metaData['description']) || is_array($metaData['description'])) {
                $metaData['description'] = $description;
            }
        }

        return $metaData;
    }

    private function normalizeMetaAttribute(mixed $value): string
    {
        if (is_array($value)) {
            foreach (['default', 'name', 'value', 'label'] as $key) {
                if (isset($value[$key]) && trim((string)$value[$key]) !== '') {
                    return trim((string)$value[$key]);
                }
            }
            return '';
        }

        return trim((string)$value);
    }

    /**
     * Layout parameter caches are process-level in WLS. Keep only layout/static
     * values there; controller/request data must be merged fresh per request.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function sanitizeRuntimeLayoutParams(array $params): array
    {
        foreach ([
            'sidebar',
            'user',
            'content',
            'contentTemplate',
            'contentRenderKey',
            'controller',
            'request',
            'req',
            'session',
            'child_html',
            // WLS Template singleton can leak prior-request commerce bags into next meta merge.
            'product',
            'offers',
            'variant_catalog',
            'seo',
            'cart',
            'customer',
        ] as $key) {
            unset($params[$key]);
        }

        $params = \Weline\Framework\View\Helper\EmbeddedPageTitle::sanitizePublicSlots($params);
        // Empty public slots must not overwrite layout @param defaults on merge.
        foreach (['title', 'meta_title', 'controller_title', 'name'] as $titleKey) {
            if (!\array_key_exists($titleKey, $params)) {
                continue;
            }
            if (\trim((string)$params[$titleKey]) === ''
                || \Weline\Framework\View\Helper\EmbeddedPageTitle::isInternalIdentifier((string)$params[$titleKey])
            ) {
                unset($params[$titleKey]);
            }
        }

        return $params;
    }

    /**
     * wave9-9s3: storefront layouts gate Partials via `<if condition="meta.showHeader">`.
     * Compiled Taglib is `if(($meta['showHeader'] ?? null))` — a missing key is falsy, so
     * header/footer never render even when @param default=true. DB/cache layout params that
     * omit the keys (or leave empty strings) must not strip chrome. Explicit false/0/"false"
     * still wins (auth blank / chrome-off layouts).
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function ensureStorefrontChromeVisibilityDefaults(array $meta): array
    {
        $meta['showHeader'] = $this->coerceStorefrontChromeFlag($meta['showHeader'] ?? null, true);
        $meta['showFooter'] = $this->coerceStorefrontChromeFlag(
            $meta['showFooter'] ?? null,
            $meta['showHeader'] !== false,
        );

        return $meta;
    }

    /**
     * wave9-9s4: Template bag / prior-request meta may keep showHeader=false (auth blank,
     * Multipass, embed). On chrome-on storefront layouts (homepage / products / category …)
     * that leak must not win over layout @param defaults — otherwise anonymous `/` and
     * `/products` render wrapper→main with zero chrome while panel probes look fine.
     * Auth / blank / embed layout types keep existingMeta chrome flags intact.
     *
     * @param array<string, mixed> $existingMeta
     * @return array<string, mixed>
     */
    private function stripLeakedStorefrontChromeFlags(array $existingMeta, string $layoutType): array
    {
        if ($this->isStorefrontChromeOffLayoutType($layoutType)) {
            return $existingMeta;
        }
        unset($existingMeta['showHeader'], $existingMeta['showFooter']);

        return $existingMeta;
    }

    /**
     * wave9-9s4: chrome-on storefront layouts must keep Partials header/footer even when
     * layoutStaticMeta / target overrides carry showHeader=false (products listing) or
     * Template bag leaks chrome-off. Auth/blank/embed layouts are spared.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function ensureStorefrontChromeOnForLayout(array $meta, string $layoutType): array
    {
        if ($this->isStorefrontChromeOffLayoutType($layoutType)) {
            return $meta;
        }
        $meta['showHeader'] = true;
        $meta['showFooter'] = true;

        return $meta;
    }

    /**
     * Layouts that intentionally gate chrome off via controller/meta (not storefront shell).
     */
    private function isStorefrontChromeOffLayoutType(string $layoutType): bool
    {
        $type = \strtolower(\trim($layoutType));
        if ($type === '') {
            return false;
        }
        if (\str_starts_with($type, 'account')) {
            return true;
        }
        foreach (['auth', 'challenge', 'blank', 'embed', 'fullscreen', 'identity'] as $needle) {
            if (\str_contains($type, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function coerceStorefrontChromeFlag(mixed $value, bool $defaultWhenAbsent): bool
    {
        if ($value === null) {
            return $defaultWhenAbsent;
        }
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value) || \is_float($value)) {
            return (int)$value !== 0;
        }
        if (\is_string($value)) {
            $normalized = \strtolower(\trim($value));
            if ($normalized === '') {
                return $defaultWhenAbsent;
            }
            if (\in_array($normalized, ['0', 'false', 'no', 'off', 'null'], true)) {
                return false;
            }
            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return (bool)$value;
    }

    /**
     * Keep a controller-assigned page title in meta before layout rendering
     * reinitializes Template::title to the module fallback.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function preserveAssignedTitleInMeta(array $meta, Template $template, ?Request $request): array
    {
        if ($this->hasMetaTitle($meta)) {
            return $meta;
        }

        $title = trim((string)$template->getData('title'));
        if ($title === '' || $this->isModuleDefaultTitle($title, $request)) {
            return $meta;
        }

        $meta['controller_title'] = $meta['controller_title'] ?? $title;
        $meta['title'] = $title;
        return $meta;
    }

    private function shouldUseMetaTitle(Template $template, ?Request $request): bool
    {
        $title = trim((string)$template->getData('title'));
        return $title === '' || $this->isModuleDefaultTitle($title, $request);
    }

    private function isModuleDefaultTitle(string $title, ?Request $request): bool
    {
        $title = trim($title);
        if ($title === '' || \Weline\Framework\View\Helper\EmbeddedPageTitle::isModulePlaceholder($title)) {
            return true;
        }
        $moduleTitle = trim((string)($request?->getModuleName() ?? ''));
        return $moduleTitle !== '' && $title === $moduleTitle;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function hasMetaTitle(array $meta): bool
    {
        foreach (['title', 'meta_title'] as $key) {
            if (!array_key_exists($key, $meta)) {
                continue;
            }
            $value = trim((string)$meta[$key]);
            if ($value !== '' && !\Weline\Framework\View\Helper\EmbeddedPageTitle::isModulePlaceholder($value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Publish Theme layout explicit SEO params into the independent layout-fallback bag
     * so Partials head can read them after layout unsetData(). Never replaces entity bag.
     *
     * @param array<string, mixed> $metaData
     */
    private function publishLayoutSeoFallback(array $metaData): void
    {
        if (!class_exists(\Weline\Seo\Service\Head\SeoPageProfileBag::class)) {
            return;
        }
        try {
            $fallback = \Weline\Seo\Service\Head\SeoPageProfileBag::extractLayoutFallbackFromMeta($metaData);
            // Layout @param defaults are Chinese sources; resolve like storefront chrome
            // (WidgetI18n / TranslationResolver) so non-en locales do not leak source text.
            foreach (['meta_title', 'meta_description', 'meta_keywords'] as $key) {
                $raw = trim((string)($fallback[$key] ?? ''));
                if ($raw === '') {
                    continue;
                }
                $fallback[$key] = \Weline\Theme\Helper\WidgetI18n::label($raw);
            }
            \Weline\Seo\Service\Head\SeoPageProfileBag::setLayoutFallback($fallback);
        } catch (\Throwable) {
            // SEO module optional at runtime; layout still renders without fallback bridge.
        }
    }

    /**
     * Publish the visible page title into SeoPageProfileBag so Partials head still
     * has it after Theme unsetData(). Without this, PageSeoContextResolver fell back
     * to humanized URL segments (contact→Contact) and caused title×locale bleed.
     *
     * @param array<string, mixed> $metaData
     */
    private function publishPageTitleToSeoBag(Template $template, array $metaData, ?Request $request): void
    {
        if (!class_exists(\Weline\Seo\Service\Head\SeoPageProfileBag::class)) {
            return;
        }
        try {
            // Entity/controller SEO titles (product name, category name) outrank layout default titles.
            $publishedTitle = trim((string)(\Weline\Seo\Service\Head\SeoPageProfileBag::pull()['title'] ?? ''));
            $templateSeo = $template->getData('seo');
            $templateSeoTitle = is_array($templateSeo) ? trim((string)($templateSeo['title'] ?? '')) : '';
            if ($publishedTitle !== '' || $templateSeoTitle !== '') {
                return;
            }
            $title = trim((string)$template->getData('title'));
            if ($title === '' || $this->isModuleDefaultTitle($title, $request)) {
                foreach (['controller_title', 'title', 'meta_title'] as $key) {
                    $candidate = trim((string)($metaData[$key] ?? ''));
                    if ($candidate !== ''
                        && !$this->isModuleDefaultTitle($candidate, $request)
                        && !\Weline\Framework\View\Helper\EmbeddedPageTitle::isInternalIdentifier($candidate)
                    ) {
                        $title = $candidate;
                        break;
                    }
                }
            }
            if ($title === ''
                || $this->isModuleDefaultTitle($title, $request)
                || \Weline\Framework\View\Helper\EmbeddedPageTitle::isInternalIdentifier($title)
            ) {
                return;
            }
            \Weline\Seo\Service\Head\SeoPageProfileBag::publish(['title' => $title]);
        } catch (\Throwable) {
        }
    }

    /**
     * deploy=dev 时记录本次请求解析到的布局，便于对照「实际命中的 layout」与 header/footer 链路。
     */
    private function recordSolidifiedLayoutSelection(
        bool $selected,
        ?string $executablePath,
        int $layoutEntityThemeId,
        int $displayThemeId,
        string $layoutType,
    ): void {
        if (!TraceGate::isArmed()) {
            return;
        }
        $fallbackReason = '';
        if (!$selected) {
            if ($layoutEntityThemeId < 1) {
                $fallbackReason = 'no_layout_entity_theme_id';
            } elseif ($executablePath === null || $executablePath === '') {
                $fallbackReason = 'no_sealed_page_source';
            } else {
                $fallbackReason = 'unknown';
            }
        }
        TraceGate::recordSpan(
            'theme.layout.solidified_selection',
            0.0,
            'theme',
            null,
            [
                'outcome' => $selected ? 'solidified_selected' : 'fallback_original',
                'layout_entity_theme_id' => $layoutEntityThemeId,
                'display_theme_id' => $displayThemeId,
                'layout_type' => $layoutType,
                'executable_path' => is_string($executablePath) ? $executablePath : '',
                'fallback_reason' => $fallbackReason,
            ],
        );
    }

    /**
     * Layout-owned pages: controller content template is unused — skip include.
     * - homepage → layouts/homepage slots
     * - product.default → layouts/product/default embeds product-info
     * (product.custom / festival may still echo meta.content — do not skip.)
     */
    private function applyHomepageLayoutSkipContentFetch(
        DataObject $eventData,
        string $layoutType,
        string $layoutTemplate
    ): void {
        $layoutType = \strtolower(\trim($layoutType));
        $layout = \str_replace('\\', '/', $layoutTemplate);

        $isHomepage = $layoutType === 'homepage'
            || \str_starts_with($layoutType, 'homepage/')
            || \str_starts_with($layoutType, 'homepage.');
        $homepageLayout = $layout !== ''
            && (\str_contains($layout, '/layouts/homepage/')
                || \str_ends_with($layout, '/layouts/homepage.phtml')
                || \str_contains($layout, '::theme/frontend/layouts/homepage'));

        $isProductDefault = $layoutType === 'product' || $layoutType === 'product.default';
        $productDefaultLayout = $layout !== ''
            && (\str_contains($layout, '/layouts/product/default')
                || \str_ends_with($layout, '/layouts/product.phtml')
                || \str_contains($layout, '::theme/frontend/layouts/product/default'));

        if ($isHomepage && $homepageLayout) {
            $eventData->setData('skipTemplateFetch', true);
            $eventData->setData('content', '');
            $eventData->setData('homepage_content_skip', true);
            TemplateRenderRouteTrace::mark('controller_fetch', 'homepage_content_skip_armed', [
                'layout' => $layoutTemplate,
                'layout_type' => $layoutType,
            ]);

            return;
        }

        if ($isProductDefault && $productDefaultLayout) {
            $eventData->setData('skipTemplateFetch', true);
            $eventData->setData('content', '');
            $eventData->setData('product_content_skip', true);
            TemplateRenderRouteTrace::mark('controller_fetch', 'product_content_skip_armed', [
                'layout' => $layoutTemplate,
                'layout_type' => $layoutType,
            ]);
        }
    }

    private function logThemeLayoutResolved(
        DataObject $eventData,
        string $contentTemplate,
        string $layoutTemplate,
        string $fileName,
        mixed $controller
    ): void {
        if (!$this->isThemeLayoutDebugEnabled()) {
            return;
        }
        $uri = '';
        try {
            $req = ObjectManager::getInstance(Request::class);
            $uri = (string)($req->getServer('REQUEST_URI') ?? $req->getUri() ?? '');
        } catch (\Throwable) {
        }
        $payload = [
            'uri' => $uri,
            'controller' => is_object($controller) ? $controller::class : (is_string($controller) ? $controller : ''),
            'layoutType' => (string)$eventData->getData('layoutType'),
            'layoutOption' => (string)($eventData->getData('layoutOption') ?? ''),
            'contentTemplate' => $contentTemplate,
            'layoutTemplate' => $layoutTemplate,
            'fileName' => $fileName,
        ];
        try {
            Env::getInstance()->getLogger()?->debug('[Theme Layout Resolve]', $payload);
        } catch (\Throwable) {
        }
    }

    private function logThemeLayoutResolveException(\Throwable $e, DataObject $eventData, mixed $fileName, mixed $controller): void
    {
        if (!$this->isThemeLayoutDebugEnabled()) {
            return;
        }
        $uri = '';
        try {
            $req = ObjectManager::getInstance(Request::class);
            $uri = (string)($req->getServer('REQUEST_URI') ?? $req->getUri() ?? '');
        } catch (\Throwable) {
        }
        try {
            Env::getInstance()->getLogger()?->warning('[Theme Layout Resolve Failed]', [
                'uri' => $uri,
                'controller' => is_object($controller) ? $controller::class : (is_string($controller) ? $controller : ''),
                'layoutType' => $eventData->getData('layoutType'),
                'fileName' => $fileName,
                'exception' => $e->getMessage(),
            ]);
        } catch (\Throwable) {
        }
    }

    private function isThemeLayoutDebugEnabled(): bool
    {
        if (defined('ENV_TEST') && constant('ENV_TEST')) {
            return false;
        }
        try {
            return (Env::system('deploy') ?? '') === 'dev';
        } catch (\Throwable) {
            return false;
        }
    }

    private function isBackendRequest(?Request $request, mixed $controller = null): bool
    {
        if ($this->isBackendController($controller, $request)) {
            return true;
        }

        $context = Context::getCurrent();
        if ($context !== null) {
            $area = (string)$context->get('route.area', '');
            if ($area !== '') {
                return $area === 'backend' || $area === 'rest_backend';
            }

            $isBackend = $context->get('route.is_backend', null);
            if ($isBackend !== null) {
                return (bool)$isBackend;
            }
        }

        if ($request === null) {
            return false;
        }

        $serverFlag = $request->getServer('WELINE_IS_BACKEND');
        if ($serverFlag !== null) {
            return (bool)$serverFlag;
        }

        $area = (string)($request->getServer('WELINE_AREA') ?? '');
        if ($area !== '') {
            return $area === 'backend' || $area === 'rest_backend';
        }

        $uri = (string)($context?->get('input.uri', $request->getServer('REQUEST_URI') ?? \Weline\Framework\Env\WelineEnv::server('REQUEST_URI', '')) ?? '');
        if ($uri !== '') {
            try {
                $backendPrefix = (string)\Weline\Framework\App\Env::getAreaRoutePrefix('backend');
            } catch (\Throwable) {
                $backendPrefix = '';
            }

            $backendPrefix = \trim($backendPrefix, '/');
            if ($backendPrefix !== '') {
                $normalizedUri = '/' . \ltrim($uri, '/');
                if (\preg_match('#^/' . \preg_quote($backendPrefix, '#') . '(?:/|$)#', $normalizedUri) === 1) {
                    return true;
                }
            }

            // 兜底：某些代理/前缀场景下 route 上下文尚未就绪，仍需识别典型后台路由。
            $normalizedUri = '/' . \ltrim($uri, '/');
            if (\str_contains($normalizedUri, '/theme/backend/')
                || \str_contains($normalizedUri, '/backend/theme/')
                || \str_contains($normalizedUri, '/backend/theme-editor')
            ) {
                return true;
            }
        }

        return $request->isBackend();
    }

    private function isBackendController(mixed $controller, ?Request $request): bool
    {
        if (\is_object($controller)) {
            $controllerClass = $controller::class;
            if (\str_contains($controllerClass, '\\Controller\\Backend\\')) {
                return true;
            }
        }

        if ($request === null) {
            return false;
        }

        $controllerName = (string)($request->getRouterData('class/controller_name') ?? '');
        if ($controllerName !== '' && \str_contains(\str_replace('\\', '/', $controllerName), 'Backend/')) {
            return true;
        }

        $controllerClass = (string)($request->getRouterData('class/name') ?? '');
        return $controllerClass !== '' && \str_contains($controllerClass, '\\Controller\\Backend\\');
    }

    /**
     * 解析布局用主题：优先预览主题（URL 参数或 Session），否则激活主题
     */
    private function resolveThemeForLayout(string $area, bool $allowPreview = true): WelineTheme
    {
        self::registerStateManager();
        $cacheKey = $this->buildThemeCacheKey($area);
        $requestCache = self::requestCacheState();
        if (isset($requestCache->themeByAreaCache[$cacheKey])) {
            return $requestCache->themeByAreaCache[$cacheKey];
        }
        if ($this->isEditorLayoutRequest()) {
            $theme = $this->loadEditorRequestTheme();
        } else {
            $theme = $this->themeContext->resolveTheme($area, null, $this->tokenPreviewSelectsTheme());
        }
        if (($theme === null || !$theme->getId()) && !$this->isEditorLayoutRequest()) {
            $theme = $this->themeContext->resolveRegisteredDefaultTheme($area);
        }
        if ($theme === null) {
            $theme = clone $this->welineTheme;
            $theme->clearData()->clearQuery();
        }
        $requestCache->themeByAreaCache[$cacheKey] = $theme;
        return $theme;
    }

    /**
     * 生成请求级主题缓存键，避免预览请求误复用普通请求（或其它主题）的缓存。
     */
    private function buildThemeCacheKey(string $area): string
    {
        $request = null;
        try {
            $request = ObjectManager::getInstance(Request::class);
        } catch (\Throwable) {
        }

        if (!$request) {
            return $area . '|published';
        }
        if ($this->isEditorLayoutRequest()) {
            return \implode('|', [
                $area,
                'editor',
                'theme_id:' . (int)$request->getParam('theme_id', 0),
            ]);
        }
        if ($this->tokenPreviewSelectsTheme()) {
            $preview = ObjectManager::getInstance(PreviewContextService::class);

            return \implode('|', [
                $area,
                'token',
                'frontend:' . $preview->getThemeIdForArea(PreviewContextService::AREA_FRONTEND),
                'backend:' . $preview->getThemeIdForArea(PreviewContextService::AREA_BACKEND),
            ]);
        }

        return $area . '|published';
    }

    private function isEditorLayoutRequest(): bool
    {
        try {
            return ObjectManager::getInstance(PreviewContextService::class)->isEditorThemeRequest();
        } catch (\Throwable) {
            return false;
        }
    }

    private function loadEditorRequestTheme(): ?WelineTheme
    {
        try {
            $request = ObjectManager::getInstance(Request::class);
            $themeId = (int)$request->getParam('theme_id', 0);
        } catch (\Throwable) {
            return null;
        }
        if ($themeId <= 0) {
            return null;
        }
        $theme = clone $this->welineTheme;
        $theme->clearData()->clearQuery()->load($themeId);

        return $theme->getId() ? $theme : null;
    }

    private function tokenPreviewSelectsTheme(): bool
    {
        try {
            $preview = ObjectManager::getInstance(PreviewContextService::class);
            if (!$preview->hasAuthoritativePreviewContext()) {
                return false;
            }

            return $preview->getThemeIdForArea(PreviewContextService::AREA_FRONTEND) > 0
                || $preview->getThemeIdForArea(PreviewContextService::AREA_BACKEND) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isRuntimeCacheAllowed(?Request $request, bool $isBackendRequest): bool
    {
        if ($isBackendRequest || $request === null) {
            return false;
        }

        foreach ([
            'visual_editor',
            'preview',
            'preview_theme',
            'frontend_theme_id',
            'backend_theme_id',
            'virtual_theme_id',
            'weline_preview_token',
            'scope',
            'scope_frontend',
        ] as $param) {
            $value = $request->getParam($param, null);
            if ($value !== null && trim((string)$value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private static function runtimeCacheGet(string $key): array
    {
        $key = self::runtimeCacheKey($key);
        $entry = self::$runtimeCache[$key] ?? null;
        if (!is_array($entry)) {
            return [false, null];
        }

        if (($entry['expires_at'] ?? 0.0) < microtime(true)) {
            unset(self::$runtimeCache[$key]);
            return [false, null];
        }

        // Refresh insertion order so bounded eviction approximates LRU.
        unset(self::$runtimeCache[$key]);
        self::$runtimeCache[$key] = $entry;
        return [true, $entry['value'] ?? null];
    }

    private static function runtimeCacheSet(string $key, mixed $value): void
    {
        $key = self::runtimeCacheKey($key);
        self::pruneRuntimeCache();
        unset(self::$runtimeCache[$key]);
        self::$runtimeCache[$key] = [
            'expires_at' => microtime(true) + self::runtimeCacheTtl(),
            'value' => $value,
        ];
    }

    /**
     * 进程快照键并入主题发布代次：发布/回滚后旧元数据自然不可达，
     * 不需要跨 Worker 广播清缓存。
     */
    private static function runtimeCacheKey(string $key): string
    {
        $stamp = ThemeData::runtimeGenerationStamp();

        return $stamp === '' ? $key : $stamp . '|' . $key;
    }

    private static function pruneRuntimeCache(): void
    {
        $now = microtime(true);
        foreach (self::$runtimeCache as $key => $entry) {
            if (!is_array($entry) || (float)($entry['expires_at'] ?? 0.0) < $now) {
                unset(self::$runtimeCache[$key]);
            }
        }
        while (count(self::$runtimeCache) >= self::MAX_RUNTIME_CACHE_ENTRIES) {
            $oldest = array_key_first(self::$runtimeCache);
            if ($oldest === null) {
                break;
            }
            unset(self::$runtimeCache[$oldest]);
        }
    }

    private static function runtimeCacheTtl(): int
    {
        try {
            /** @var RuntimeCachePolicy $policy */
            $policy = ObjectManager::getInstance(RuntimeCachePolicy::class);
            return $policy->ttl('theme.runtime_data_ttl', self::RUNTIME_CACHE_TTL);
        } catch (\Throwable) {
            return self::RUNTIME_CACHE_TTL;
        }
    }

    private static function currentFiber(): ?\Fiber
    {
        if (!class_exists(\Weline\Framework\Runtime\Runtime::class)) {
            return null;
        }

        if (!\Weline\Framework\Runtime\Runtime::isPersistent()) {
            return null;
        }

        return \Fiber::getCurrent();
    }

    private static function requestCacheState(): ControllerFetchFileBeforeRequestCacheState
    {
        $fiber = self::currentFiber();
        if ($fiber === null) {
            self::$mainRequestCache ??= new ControllerFetchFileBeforeRequestCacheState();
            return self::$mainRequestCache;
        }

        self::$fiberRequestCaches ??= FiberTeardown::registerStore(new \WeakMap());
        if (!isset(self::$fiberRequestCaches[$fiber])) {
            self::$fiberRequestCaches[$fiber] = new ControllerFetchFileBeforeRequestCacheState();
        }

        return self::$fiberRequestCaches[$fiber];
    }

    private static function resetCurrentRequestCacheState(): void
    {
        $fiber = self::currentFiber();
        if ($fiber === null) {
            self::$mainRequestCache = new ControllerFetchFileBeforeRequestCacheState();
            return;
        }

        self::$fiberRequestCaches ??= FiberTeardown::registerStore(new \WeakMap());
        self::$fiberRequestCaches[$fiber] = new ControllerFetchFileBeforeRequestCacheState();
    }

    /**
     * 加载主题颜色变量并转换为colors数组（性能极客模式）
     * 在事件中统一处理，避免每个模板都重复读取
     * 
     * @param string $area 区域（frontend/backend）
     * @param string $scope 作用域
     * @param WelineTheme|null $theme 主题对象
     * @return array colors数组，格式：['primary' => '#ff9900', 'bgTeriary' => '#e7e7e7', ...]
     */
    private static function loadThemeColors(string $area, string $scope, ?WelineTheme $theme): array
    {
        $colors = [];
        
        try {
            // 设置当前主题和区域（ThemeData会自动初始化）
            if ($theme && $theme->getId()) {
                ThemeData::setCurrentTheme($theme);
            }
            ThemeData::setCurrentArea($area);
            
            // 1. 从变量配置读取
            $configList = ThemeData::getConfigList($area, 'variables', $scope);
            foreach ($configList as $configKey => $configValue) {
                // configKey格式: {variableFile}.{variableName}.value（getConfigList已移除variables前缀）
                // 例如: colors.color-primary.value -> variableName = color-primary
                if (preg_match('/^([^.]+)\.([^.]+)\.value$/', $configKey, $matches)) {
                    $variableFile = $matches[1];
                    $variableName = $matches[2];
                    
                    // 只处理颜色相关的变量（以color-开头）
                    if (strpos($variableName, 'color-') === 0) {
                        // 移除color-前缀，转换为驼峰命名
                        // color-primary -> primary
                        // color-bg-tertiary -> bgTeriary
                        // color-text-primary -> textPrimary
                        $colorKey = self::cssVarToCamelCase($variableName);
                        
                        // 处理配置值（可能是字符串或数组）
                        $value = is_array($configValue) ? json_encode($configValue) : (string)$configValue;
                        $colors[$colorKey] = $value;
                    }
                }
            }
            
            // 2. 从色盘配置读取变量值（覆盖变量配置）
            $colorConfig = ThemeData::getColorConfig($area, $scope);
            if ($colorConfig) {
                $paletteMeta = ThemeData::getMeta("theme.{$area}.colors.{$colorConfig}");
                if ($paletteMeta && isset($paletteMeta['meta_data']['variables'])) {
                    $paletteVars = $paletteMeta['meta_data']['variables'];
                    foreach ($paletteVars as $varName => $varValue) {
                        // 处理CSS变量名格式（可能是--color-primary或color-primary）
                        $normalizedVarName = str_replace('--', '', $varName);
                        if (strpos($normalizedVarName, 'color-') === 0) {
                            $colorKey = self::cssVarToCamelCase($normalizedVarName);
                            $colors[$colorKey] = (string)$varValue;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // 如果获取失败，返回空数组（模板中使用默认值）
        }
        
        return $colors;
    }
    
    /**
     * 将CSS变量名转换为驼峰命名
     * --color-primary -> primary
     * --color-bg-tertiary -> bgTeriary
     * --color-text-primary -> textPrimary
     * 
     * @param string $cssVarName CSS变量名（如color-primary或--color-primary）
     * @return string 驼峰命名的键名
     */
    private static function cssVarToCamelCase(string $cssVarName): string
    {
        // 移除--前缀和color-前缀
        $name = str_replace('--', '', $cssVarName);
        if (strpos($name, 'color-') === 0) {
            $name = substr($name, 6); // 移除color-前缀
        }
        
        // 将连字符分隔的字符串转换为驼峰命名
        // bg-tertiary -> bgTeriary
        // text-primary -> textPrimary
        $parts = explode('-', $name);
        $camelCase = $parts[0]; // 第一部分保持小写
        for ($i = 1; $i < count($parts); $i++) {
            $camelCase .= ucfirst($parts[$i]);
        }
        
        return $camelCase;
    }

}
