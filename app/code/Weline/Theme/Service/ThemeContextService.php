<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Cache\CachePolicy;
use Weline\Framework\Cache\Service\ScopeSharedMemo;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Database\TransactionContext;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\Theme\Api\Scoped\ThemeContentScope;
use Weline\Framework\Runtime\ThemeContextProviderInterface;
use Weline\Theme\Api\DefaultThemeInterface;
use Weline\Theme\Model\WelineTheme;

class ThemeContextService implements ThemeContextProviderInterface
{
    public const DEFAULT_SCOPE = 'default';
    public const AREA_FRONTEND = 'frontend';
    public const AREA_BACKEND = 'backend';
    public const AREA_GLOBAL = 'global';

    private const PROCESS_BAG_MAX = 64;

    /** @var array<string, array<string, mixed>> Worker process memo for runtime theme rows (no preview). */
    private static array $processThemeRows = [];

    public function __construct(
        private readonly WelineTheme $welineTheme,
        private readonly ?PreviewContextService $previewContextService = null,
        private readonly ?StorefrontScopeHotCache $hotCache = null,
    ) {
    }

    public static function clearProcessCache(): void
    {
        self::$processThemeRows = [];
        ScopeSharedMemo::purgeProcessPrefix('theme.runtime.');
    }

    /** Drop L1 + L2 theme runtime rows after activation / application writes. */
    public static function invalidateSharedCache(): void
    {
        self::clearProcessCache();
        try {
            ObjectManager::getInstance(\Weline\Framework\Cache\CacheManager::class)
                ->pool('theme')
                ->clear();
        } catch (\Throwable) {
        }
    }

    public function normalizeArea(?string $area, string $default = self::AREA_FRONTEND): string
    {
        $area = \strtolower(\trim((string)$area));

        return $area === self::AREA_BACKEND ? self::AREA_BACKEND
            : ($area === self::AREA_FRONTEND ? self::AREA_FRONTEND : $default);
    }

    public function isSupportedActivationArea(?string $area): bool
    {
        $area = \strtolower(\trim((string)$area));

        return $area === ''
            || $area === self::AREA_GLOBAL
            || $area === self::AREA_FRONTEND
            || $area === self::AREA_BACKEND;
    }

    public function normalizeActivationArea(?string $area): ?string
    {
        $area = \strtolower(\trim((string)$area));

        return match ($area) {
            self::AREA_FRONTEND => self::AREA_FRONTEND,
            self::AREA_BACKEND => self::AREA_BACKEND,
            self::AREA_GLOBAL, '' => null,
            default => null,
        };
    }

    public function getActivationField(?string $area = null): string
    {
        return match ($this->normalizeActivationArea($area)) {
            self::AREA_FRONTEND => $this->getFrontendActiveField(),
            self::AREA_BACKEND => $this->getBackendActiveField(),
            default => $this->getLegacyActiveField(),
        };
    }

    public function resolveAreaAndScope(string $defaultArea, ?string $scopeParam): array
    {
        $area = $this->normalizeArea($defaultArea);
        $scope = self::DEFAULT_SCOPE;

        if ($scopeParam !== null) {
            $scopeParam = \trim($scopeParam);
            if ($scopeParam !== '') {
                if (\str_contains($scopeParam, '/')) {
                    [$maybeArea, $rest] = \explode('/', $scopeParam, 2);
                    if ($maybeArea !== '') {
                        $area = $this->normalizeArea($maybeArea, $area);
                    }
                    $scopeParam = $rest;
                }

                $scopeParam = \trim($scopeParam);
                if ($scopeParam !== '') {
                    $scope = $scopeParam;
                }
            }
        }

        return [$area, $scope];
    }

    public function extractScopeForArea(string $area, ?string $scopeParam): ?string
    {
        if ($scopeParam === null) {
            return null;
        }

        $area = $this->normalizeArea($area);
        $scopeParam = \trim($scopeParam);
        if ($scopeParam === '') {
            return self::DEFAULT_SCOPE;
        }

        if (\str_contains($scopeParam, '/')) {
            [$maybeArea, $rest] = \explode('/', $scopeParam, 2);
            if ($maybeArea !== '' && $this->normalizeArea($maybeArea, $area) !== $area) {
                return null;
            }
            $scopeParam = $rest;
        }

        $scopeParam = \trim($scopeParam);

        return $scopeParam !== '' ? $scopeParam : self::DEFAULT_SCOPE;
    }

    public function resolveCurrentScope(string $area, ?string $scopeParam = null): string
    {
        $area = $this->normalizeArea($area);
        $explicit = $this->extractScopeForArea($area, $scopeParam);
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }
        $application = ThemeApplicationContext::current($area);
        if ($application !== null) {
            return ThemeContentScope::fromApplication($application)->storageScope;
        }
        // 无使用方应用上下文时回落 Default 包默认存储范围（禁止再抛 theme_consumer_context_required）。
        return self::DEFAULT_SCOPE;
    }

    public function resolveCurrentScopeChain(string $area, ?string $scopeParam = null): array
    {
        $area = $this->normalizeArea($area);
        $application = ThemeApplicationContext::current($area);
        if ($application !== null) {
            return ThemeContentScope::fromApplication($application)->fallbackStorageScopes;
        }
        return [$this->resolveCurrentScope($area, $scopeParam)];
    }

    public function resolveStorageScopeChain(string $scope): array
    {
        $scope = \trim($scope);
        if ($scope === '') {
            $scope = self::DEFAULT_SCOPE;
        }
        foreach (['frontend', 'backend'] as $area) {
            $application = ThemeApplicationContext::current($area);
            if ($application === null) { continue; }
            $chain = ThemeContentScope::fromApplication($application)->fallbackStorageScopes;
            $position = array_search($scope, $chain, true);
            if ($position !== false) { return array_slice($chain, $position); }
        }
        // 无应用上下文时，单节点链即可（与 Default 回落同权威）。
        return [$scope];
    }

    public function formatScopePath(string $area, string $scope): string
    {
        $area = $this->normalizeArea($area);
        $scope = \trim($scope) !== '' ? \trim($scope) : self::DEFAULT_SCOPE;

        return $area . '/' . $scope;
    }

    public function formatScopeList(string $area, array $scopes): array
    {
        $formatted = [];
        foreach ($scopes as $scope) {
            $formatted[] = $this->formatScopePath($area, (string)$scope);
        }

        if (empty($formatted)) {
            $formatted[] = $this->formatScopePath($area, self::DEFAULT_SCOPE);
        }

        return \array_values(\array_unique($formatted));
    }

    public function getDirectActiveTheme(?string $area = null): ?WelineTheme
    {
        $area = $this->normalizeActivationArea($area);
        try {
            $data = $this->rememberThemeForRequest('active:' . ($area ?? 'global'), function () use ($area): array {
                $theme = $this->newThemeModel();
                $theme->getActiveTheme($area);
                return $theme->getId() ? $theme->getData() : [];
            });
            return $data !== [] ? $this->newThemeModel()->setData($data) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function resolveTheme(?string $area = null, ?object $theme = null, bool $allowPreview = true): ?WelineTheme
    {
        $area = $this->normalizeArea($area);
        if ($theme !== null && !$theme instanceof WelineTheme) {
            throw new \TypeError('Theme context resolution requires a WelineTheme instance.');
        }
        if ($theme !== null && $theme->getId()) {
            return $this->themeSupportsArea($theme, $area) ? $theme : null;
        }

        // 态 1 画布：URL/request 上的 theme_id 优先于 ThemeApplication（防粘滞 Token/默认站壳）。
        if ($allowPreview && $this->getPreviewContextService()->isEditorThemeRequest()) {
            $previewTheme = $this->resolvePreviewTheme($area);
            if ($previewTheme !== null && $previewTheme->getId() && $this->themeSupportsArea($previewTheme, $area)) {
                return $previewTheme;
            }
        }

        // 态 2 真实预览：Token 反解析出的 theme_id 是权威（店面 URL 通常不带 theme_id）。
        if ($allowPreview) {
            $tokenTheme = $this->loadTokenPreviewTheme($area);
            if ($tokenTheme !== null && $tokenTheme->getId() && $this->themeSupportsArea($tokenTheme, $area)) {
                return $tokenTheme;
            }
        }

        $scopedTheme = $this->resolvePublishedScopedTheme($area, $allowPreview);
        if ($scopedTheme !== null && $scopedTheme->getId()) {
            return $scopedTheme;
        }

        return $this->resolveRegisteredDefaultTheme($area);
    }

    public function resolveThemeForScope(string $area, ThemeApplicationContext $application): ?WelineTheme
    {
        $area = $this->normalizeArea($area);
        if ($application->area !== $area) { throw new \InvalidArgumentException('theme_consumer_area_mismatch'); }
        // theme_id=0：模块包默认，不读库。
        if ($application->themeId < 1) {
            return $this->resolveRegisteredDefaultTheme($area);
        }
        $data = $this->rememberThemeForRequest('application:' . hash('sha256', json_encode($application->toArray(), JSON_THROW_ON_ERROR)),
            function () use ($application): array {
                $theme = $this->newThemeModel();
                $theme->load($application->themeId);
                return $theme->getId() ? $theme->getData() : [];
            });
        $resolved = $this->newThemeModel()->setData($data);
        return $resolved->getId() && $this->themeSupportsArea($resolved, $area) ? $resolved : null;
    }

    /**
     * Theme 模块全局默认（view/theme），始终可用；目录有 Default 行时优先用其模型，
     * 否则用模块磁盘虚拟主题。绝不假定 id=1。
     */
    public function resolveRegisteredDefaultTheme(?string $area = null): ?WelineTheme
    {
        $area = $this->normalizeArea($area);
        try {
            /** @var DefaultThemeInterface $defaults */
            $defaults = ObjectManager::getInstance(DefaultThemeInterface::class);
            $data = $defaults->getRegisteredDefault($area);
            $catalogId = (int)($data[WelineTheme::schema_fields_ID] ?? $data['id'] ?? 0);
            if ($catalogId >= 1) {
                $theme = $this->newThemeModel()->setData($data);
                if ((int)$theme->getId() === $catalogId && $this->themeSupportsArea($theme, $area)) {
                    return $theme;
                }
                // 目录行已在进程袋中：换库读为快照读取（写入路径代次失效）。
                $row = WelineTheme::catalogRow($catalogId);
                if ($row !== []) {
                    $loaded = $this->newThemeModel()->setData($row);
                    if ((int)$loaded->getId() === $catalogId && $this->themeSupportsArea($loaded, $area)) {
                        return $loaded;
                    }
                }
            }
            $module = $this->buildModuleDefaultTheme($area);

            return $module->getPath() !== '' && $this->themeSupportsArea($module, $area) ? $module : null;
        } catch (\Throwable) {
            try {
                $module = $this->buildModuleDefaultTheme($area);

                return $module->getPath() !== '' && $this->themeSupportsArea($module, $area) ? $module : null;
            } catch (\Throwable) {
                return null;
            }
        }
    }

    public function themeSupportsArea(WelineTheme $theme, string $area): bool
    {
        $area = $this->normalizeArea($area);
        $basePath = \rtrim($theme->getPath(), '/\\');
        if ($basePath === '') {
            return false;
        }

        return \is_dir($basePath . \DIRECTORY_SEPARATOR . $area)
            || \is_dir($basePath . \DIRECTORY_SEPARATOR . 'view' . \DIRECTORY_SEPARATOR . 'theme' . \DIRECTORY_SEPARATOR . $area)
            || \is_dir($basePath . \DIRECTORY_SEPARATOR . 'theme' . \DIRECTORY_SEPARATOR . $area);
    }

    private function resolvePreviewTheme(string $area): ?WelineTheme
    {
        $previewContextService = $this->getPreviewContextService();
        if ($previewContextService->isEditorThemeRequest()) {
            return $this->loadEditingRequestTheme();
        }

        return null;
    }

    private function loadEditingRequestTheme(): ?WelineTheme
    {
        try {
            $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            // RAW query 优先：避免 syncRequest / 粘滞 Token 把 bag 里的 frontend_theme_id 改成错主题。
            $themeId = $this->readRawQueryThemeId();
            if ($themeId <= 0) {
                $themeId = (int)$request->getParam('theme_id', 0);
            }
            if ($themeId <= 0) {
                $themeId = (int)$request->getParam('frontend_theme_id', 0);
            }
        } catch (\Throwable) {
            return null;
        }
        if ($themeId <= 0) {
            return null;
        }

        $data = $this->rememberThemeForRequest(
            'editor|' . $themeId,
            function () use ($themeId): array {
                $theme = $this->newThemeModel();
                $theme->load($themeId);
                return $theme->getId() ? $theme->getData() : [];
            },
        );
        $theme = $this->newThemeModel()->setData($data);

        return $theme->getId() ? $theme : null;
    }

    /**
     * 真实预览（start-preview Token）的店面地址不带 theme_id。
     * 主题必须取 Token 里的 frontend_theme_id，不能回落到当前上线皮肤。
     */
    private function loadTokenPreviewTheme(string $area): ?WelineTheme
    {
        try {
            $preview = $this->getPreviewContextService();
            // 仅合法 Bearer Token 可驱动主题；后台登录 alone 不得冒充 Token 预览。
            if ($preview->isEditorThemeRequest()) {
                return null;
            }
            $tokenData = ObjectManager::getInstance(PreviewTokenService::class)->getCurrentPreviewData();
            if (!\is_array($tokenData)) {
                return null;
            }
            $themeId = (int)($tokenData['theme_id'] ?? 0);
            if ($themeId <= 0) {
                $themeId = $preview->getThemeIdForArea($area);
            }
            if ($themeId <= 0) {
                return null;
            }
            $data = $this->rememberThemeForRequest(
                'token|' . $area . '|' . $themeId,
                function () use ($themeId): array {
                    $theme = $this->newThemeModel();
                    $theme->load($themeId);
                    return $theme->getId() ? $theme->getData() : [];
                },
            );
            $theme = $this->newThemeModel()->setData($data);

            return $theme->getId() ? $theme : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 正式店面：ThemeApplicationContext 中的已发布绑定（网站级应用选择）。
     * 编辑器 Session / URL 参数不得介入此路径。
     */
    private function resolvePublishedScopedTheme(string $area, bool $allowPreview = true): ?WelineTheme
    {
        $application = ThemeApplicationContext::current($area);
        if ($application === null) {
            return null;
        }
        if (!$allowPreview && $application->purpose !== 'runtime') {
            return null;
        }

        return $this->resolveThemeForScope($area, $application);
    }

    private function readRawQueryThemeId(): int
    {
        $uri = (string)(\Weline\Framework\Env\WelineEnv::server('REQUEST_URI', '') ?: '');
        if ($uri === '') {
            return 0;
        }
        $query = \parse_url($uri, \PHP_URL_QUERY);
        if (!\is_string($query) || $query === '') {
            return 0;
        }
        $params = [];
        \parse_str($query, $params);
        foreach (['theme_id', 'frontend_theme_id', 'preview_theme', 'weline_theme_id'] as $key) {
            $value = (int)($params[$key] ?? 0);
            if ($value > 0) {
                return $value;
            }
        }

        return 0;
    }

    /**
     * 获取预览区域的标识符
     * 用于当无法从模板路径确定区域时使用
     */
    public function getPreviewArea(): ?string
    {
        try {
            $context = $this->getPreviewContextService()->getCurrentContext();
            $editorArea = $context['editor_area'] ?? null;
            if ($editorArea === PreviewContextService::AREA_BACKEND) {
                return 'backend';
            }
            // 默认返回 frontend
            return $editorArea ?: 'frontend';
        } catch (\Throwable) {
            return null;
        }
    }

    private function canReuseTheme(): bool
    {
        return RequestContext::isInitialized()
            && TransactionContext::activeTransactionConnectionCount() === 0;
    }

    private function themeHotCache(): StorefrontScopeHotCache
    {
        return $this->hotCache ?? ObjectManager::getInstance(StorefrontScopeHotCache::class);
    }

    private function rememberThemeForRequest(string $key, callable $builder): array
    {
        if (!$this->canReuseTheme()) {
            // 事务内读取不得发布或复用快照：进程袋/L1/L2 全部旁路。
            $data = $builder();

            return \is_array($data) ? $data : [];
        }
        $requestOnly = \str_starts_with($key, 'editor|') || \str_starts_with($key, 'token|');
        if (!$requestOnly && \array_key_exists($key, self::$processThemeRows)) {
            return self::$processThemeRows[$key];
        }

        if ($requestOnly) {
            $data = $this->themeHotCache()->rememberForRequest('theme.runtime_model', $key, $builder);

            return \is_array($data) ? $data : [];
        }

        $data = ScopeSharedMemo::rememberScoped(
            'theme',
            'theme.runtime.' . $key,
            function () use ($key, $builder): array {
                $built = $this->themeHotCache()->rememberForRequest('theme.runtime_model', $key, $builder);

                return \is_array($built) ? $built : [];
            },
            ScopeIdentity::global(),
            600,
        );
        if (!\is_array($data)) {
            $data = [];
        }

        if (!\array_key_exists($key, self::$processThemeRows)
            && \count(self::$processThemeRows) >= self::PROCESS_BAG_MAX
        ) {
            $first = \array_key_first(self::$processThemeRows);
            if ($first !== null) {
                unset(self::$processThemeRows[$first]);
            }
        }
        self::$processThemeRows[$key] = $data;

        return $data;
    }

    private function newThemeModel(): WelineTheme
    {
        /** @var WelineTheme $theme */
        $theme = clone $this->welineTheme;
        $theme->clearData()->clearQuery();

        return $theme;
    }

    private function getPreviewContextService(): PreviewContextService
    {
        if ($this->previewContextService) {
            return $this->previewContextService;
        }

        /** @var PreviewContextService $service */
        $service = ObjectManager::getInstance(PreviewContextService::class);
        return $service;
    }

    private function loadActiveTheme(WelineTheme $theme, ?string $area = null): void
    {
        try {
            $method = new \ReflectionMethod($theme, 'getActiveTheme');
            if ($method->getNumberOfParameters() > 0) {
                $theme->getActiveTheme($area);
            } else {
                $theme->getActiveTheme();
            }
        } catch (\ArgumentCountError) {
            $theme->getActiveTheme();
        }
    }

    private function buildModuleDefaultTheme(?string $area = null): WelineTheme
    {
        $module = Env::getInstance()->getModuleInfo('Weline_Theme');
        $basePath = (string)($module['base_path'] ?? '');
        $themePath = $basePath !== '' ? rtrim($basePath, '/\\') . \DIRECTORY_SEPARATOR . 'view' . \DIRECTORY_SEPARATOR . 'theme' : '';
        $normalizedArea = $area === null ? null : $this->normalizeArea($area);

        if ($themePath === '' || !is_dir($themePath)) {
            return $this->newThemeModel();
        }

        if ($normalizedArea !== null && !is_dir($themePath . \DIRECTORY_SEPARATOR . $normalizedArea)) {
            return $this->newThemeModel();
        }

        $theme = new class extends WelineTheme {
            public string $runtimePath = '';
            public string $runtimeOriginPath = '';

            public function getPath(): string
            {
                return rtrim($this->runtimePath, '/\\') . \DIRECTORY_SEPARATOR;
            }

            public function getOriginPath(): string
            {
                return $this->runtimeOriginPath !== '' ? $this->runtimeOriginPath : $this->getPath();
            }

            public function getThemeChain(): array
            {
                return [$this];
            }

            public function getParentTheme(): ?WelineTheme
            {
                return null;
            }
        };

        $theme->runtimePath = $themePath;
        $theme->runtimeOriginPath = 'Weline_Theme::view/theme';
        $theme->setData($this->getIdField(), $normalizedArea === self::AREA_BACKEND ? -2 : -1);
        $theme->setData($this->getNameField(), 'Weline_Theme');
        $theme->setData($this->getModuleNameField(), 'Weline_Theme');
        $theme->setData($this->getPathField(), $themePath);
        $theme->setData($this->getLegacyActiveField(), 1);
        if ($normalizedArea === self::AREA_FRONTEND) {
            $theme->setData($this->getFrontendActiveField(), 1);
        }
        if ($normalizedArea === self::AREA_BACKEND) {
            $theme->setData($this->getBackendActiveField(), 1);
        }

        return $theme;
    }

    private function getIdField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_ID')
            ? WelineTheme::schema_fields_ID
            : (\defined(WelineTheme::class . '::fields_ID') ? WelineTheme::fields_ID : 'id');
    }

    private function getNameField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_NAME')
            ? WelineTheme::schema_fields_NAME
            : (\defined(WelineTheme::class . '::fields_NAME') ? WelineTheme::fields_NAME : 'name');
    }

    private function getModuleNameField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_MODULE_NAME')
            ? WelineTheme::schema_fields_MODULE_NAME
            : (\defined(WelineTheme::class . '::fields_MODULE_NAME') ? WelineTheme::fields_MODULE_NAME : 'module_name');
    }

    private function getPathField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_PATH')
            ? WelineTheme::schema_fields_PATH
            : (\defined(WelineTheme::class . '::fields_PATH') ? WelineTheme::fields_PATH : 'path');
    }

    private function getLegacyActiveField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_IS_ACTIVE')
            ? WelineTheme::schema_fields_IS_ACTIVE
            : (\defined(WelineTheme::class . '::fields_IS_ACTIVE') ? WelineTheme::fields_IS_ACTIVE : 'is_active');
    }

    private function getFrontendActiveField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_IS_ACTIVE_FRONTEND')
            ? WelineTheme::schema_fields_IS_ACTIVE_FRONTEND
            : 'is_active_frontend';
    }

    private function getBackendActiveField(): string
    {
        return \defined(WelineTheme::class . '::schema_fields_IS_ACTIVE_BACKEND')
            ? WelineTheme::schema_fields_IS_ACTIVE_BACKEND
            : 'is_active_backend';
    }
}
