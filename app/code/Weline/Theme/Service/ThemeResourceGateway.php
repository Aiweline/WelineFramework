<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\Deploy\StaticBuildId;
use Weline\Framework\Deploy\StaticPublishExclusion;
use Weline\Framework\Http\Fpc\StaticAssetBrotliSidecar;
use Weline\Framework\Http\Request;
use Weline\Framework\View\PublicThemeNamespace;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Model\WelineTheme;

final class ThemeResourceGateway
{
    public function __construct(
        private readonly ThemeDirectoryResolver $directoryResolver,
        private readonly ThemeContextService $themeContext,
        private readonly ThemeStaticNamespaceService $themeStaticNamespaceService,
        private readonly Request $request,
    ) {
    }

    /**
     * Immutable widget-asset packs under the active theme public namespace.
     * Pass the bake/request theme explicitly so multi-theme upgrade never lands
     * packs under Default (or another scope) because module leaves are shared.
     *
     * @return array{path:string,url:string}|null
     */
    public function buildWidgetAssetArtifact(
        string $hash,
        string $extension,
        string $area = 'frontend',
        ?WelineTheme $theme = null,
    ): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/', $hash) || !in_array($extension, ['css', 'js'], true)) {
            return null;
        }
        $area = $this->themeContext->normalizeArea($area);
        $theme = $this->resolveTheme($area, $theme);
        if (!$theme || !$theme->getId()) {
            // Fail-closed: never write a bare /Weline/Theme/widget-assets pack.
            return null;
        }
        $namespace = $this->themeStaticNamespaceService->resolvePublicThemePath($theme);
        if ($namespace === '') {
            return null;
        }
        $relative = trim($namespace, '/') . '/Weline/Theme/widget-assets/' . $hash . '.' . $extension;

        return [
            'path' => $this->absolutePublishedPath('/pub/static/' . $relative),
            'url' => $this->buildStaticUrl($relative, false),
        ];
    }

    /**
     * Head chrome CSS/JS packs (token / UI / classic scripts). Same public namespace as widget-assets.
     * Pass the theme used for source collection so artifacts never land under another theme/scope.
     *
     * @return array{path:string,url:string}|null
     */
    public function buildHeadChromeArtifact(
        string $hash,
        string $area = 'frontend',
        string $extension = 'css',
        ?WelineTheme $theme = null,
    ): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/', $hash) || !in_array($extension, ['css', 'js'], true)) {
            return null;
        }
        $area = $this->themeContext->normalizeArea($area);
        $theme = $this->resolveTheme($area, $theme);
        if (!$theme || !$theme->getId()) {
            return null;
        }
        $namespace = $this->themeStaticNamespaceService->resolvePublicThemePath($theme);
        if ($namespace === '') {
            return null;
        }
        $relative = trim($namespace, '/') . '/Weline/Theme/theme-head/' . $hash . '.' . $extension;

        return [
            'path' => $this->absolutePublishedPath('/pub/static/' . $relative),
            'url' => $this->buildStaticUrl($relative, false),
        ];
    }

    public function publishForRequestPath(string $requestPath, ?WelineTheme $theme = null): ?string
    {
        $requestPath = $this->normalizeRequestPath($requestPath);
        if ($requestPath === '') {
            return null;
        }

        // 世代化 URL（`/static/{12hex}/…`、`/static/tu-*/…`、`/static/{code}/v{n}/{12hex}/…`）
        // 的命名空间段不是主题公开路径：按稳定路径解析并发布同一资源，再把同字节落到请求的世代路径。
        $stablePath = StaticBuildId::stablePath($requestPath);
        if ($stablePath !== $requestPath) {
            return $this->publishGenerationAlias($requestPath, $stablePath, $theme);
        }

        $resource = $this->parseThemeRequestPath($requestPath);
        if ($resource === null) {
            return null;
        }

        $relativePath = $resource['relative_path'];
        if ($relativePath === '' || $this->containsParentTraversal($relativePath)) {
            return null;
        }
        // W20/D-FW-17（2026-11-29 生产实证）：theme asset URL 自本修复起带
        // 文件名级内容指纹（name.v-<hash16>.js）。源文件按无指纹路径解析，
        // 但发布目标保留指纹名——新指纹文件盘上不存在 → nginx 418 → 本通道
        // 按需发布新字节到指纹路径，此后 nginx 直serve，浏览器/CF/源站三层
        // 凝滞同时自愈。
        $sourceRelativePath = self::stripContentFingerprint($relativePath);

        // 按请求补发也必须服从静态发布排除规则，否则一次针对
        // `/static/{Vendor}/{Module}/php/connector.minimal.php` 的请求就能把
        // `view/statics/php/**` 重新铺回 Web 根（把清理结果一键还原）。
        if (StaticPublishExclusion::isExcluded(str_replace(DIRECTORY_SEPARATOR, '/', $relativePath))) {
            return null;
        }

        $moduleBasePath = $this->resolveModuleBasePath($resource['vendor'], $resource['module']);
        if ($moduleBasePath === '') {
            // 设计主题 area 资产形态：`/static/{Vendor}/{theme}/{frontend|backend}/assets/...`
            // （如 /static/Weline/playinginchina/frontend/assets/fonts/…）——{theme} 不是
            // 注册模块，模块解析必空。生产靠升级 cutover 铺盘活着，但 DEV 跳过静态发布、
            // cutover 增量亦不覆盖新增文件，按需补发是此类 URL 在本环境的唯一活路。
            if (($resource['kind'] ?? '') === 'flat_statics') {
                return $this->publishDesignAreaStaticResource($resource, $relativePath);
            }

            return null;
        }

        if (($resource['kind'] ?? '') === 'statics') {
            return $this->publishModuleStaticResource($resource, $relativePath, $moduleBasePath, $theme);
        }
        if (($resource['kind'] ?? '') === 'flat_statics') {
            return $this->publishFlatModuleStaticResource($resource, $relativePath, $moduleBasePath);
        }

        $moduleThemeFile = rtrim($moduleBasePath, '\\/') . DIRECTORY_SEPARATOR
            . 'view' . DIRECTORY_SEPARATOR
            . 'theme' . DIRECTORY_SEPARATOR
            . $resource['area'] . DIRECTORY_SEPARATOR
            . $sourceRelativePath;

        // Prefer theme identity from namespaced /static/{theme}/... URLs so multi-site
        // CSS/JS requests do not fall back to a global active/default theme (e.g. a design theme)
        // when the page was rendered under a Website-scoped websites_theme_application (daocharms).
        // If the URL carries an explicit namespace, never fail-open onto another theme
        // (that would publish the wrong site's bytes under the requested namespace).
        $resolvedTheme = $theme;
        $namespacedPath = trim((string)($resource['public_theme_path'] ?? ''));
        if ((!$resolvedTheme || !$resolvedTheme->getId()) && $namespacedPath !== '') {
            $resolvedTheme = $this->resolveThemeFromPublicPath($namespacedPath);
            if (!$resolvedTheme || !$resolvedTheme->getId()) {
                return null;
            }
        } elseif (!$resolvedTheme || !$resolvedTheme->getId()) {
            $resolvedTheme = $this->resolveTheme($resource['area'], $theme);
        }
        if (!$resolvedTheme || !$resolvedTheme->getId()) {
            return null;
        }

        $resolvedFile = $this->directoryResolver->resolveThemeTemplatePath($moduleThemeFile, $resolvedTheme);
        if (!is_file($resolvedFile)) {
            return null;
        }

        $publicThemePath = $resource['public_theme_path']
            ?: $this->themeStaticNamespaceService->resolvePublicThemePath($resolvedTheme);
        if ($publicThemePath === '') {
            return null;
        }

        $publicRelativePath = '/pub/static/'
            . $this->buildThemeModulePublicPath(
                $publicThemePath,
                $resource['vendor'],
                $resource['module']
            )
            . '/'
            . $resource['area']
            . '/'
            . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);

        $publishedFile = $this->absolutePublishedPath($publicRelativePath);
        if (!$this->publishResolvedFile($resolvedFile, $publishedFile)) {
            return null;
        }

        return str_replace('\\', '/', $publicRelativePath);
    }

    private function publishGenerationAlias(string $requestPath, string $stablePath, ?WelineTheme $theme): ?string
    {
        $published = $this->publishForRequestPath($stablePath, $theme);
        if ($published === null) {
            return null;
        }

        $aliasRelativePath = '/pub' . $requestPath;
        if (!$this->publishResolvedFile(
            $this->absolutePublishedPath($published),
            $this->absolutePublishedPath($aliasRelativePath)
        )) {
            return null;
        }

        return $aliasRelativePath;
    }

    private function publishFlatModuleStaticResource(array $resource, string $relativePath, string $moduleBasePath): ?string
    {
        $sourceFile = $this->resolveModuleStaticsSourceFile($moduleBasePath, $relativePath);
        if ($sourceFile === null) {
            return null;
        }

        $publicRelativePath = '/pub/static/'
            . $resource['vendor']
            . '/'
            . $resource['module']
            . '/'
            . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);

        $publishedFile = $this->absolutePublishedPath($publicRelativePath);
        if (!$this->publishResolvedFile($sourceFile, $publishedFile)) {
            return null;
        }

        return str_replace('\\', '/', $publicRelativePath);
    }

    /**
     * 设计主题 area 资产按需补发：`/static/{Vendor}/{theme}/{area}/<rest>`。
     *
     * 源解析走与模板同一继承链（当前主题 → 父主题 → Default 模块树），与升级
     * cutover 的设计 overlay 铺盘语义一致；发布目标就是 URL 原路径，此后 nginx 直serve。
     * fail-closed：URL 命名空间必须能反查出登记主题、rest 必须落在 frontend/backend
     * area 段下、继承链必须命中真实文件——任一不满足返回 null（绝不把别站字节
     * 写进本命名空间）。
     */
    private function publishDesignAreaStaticResource(array $resource, string $relativePath): ?string
    {
        $publicNs = trim($resource['vendor'] . '/' . $resource['module'], '/');
        $theme = $this->resolveThemeFromPublicPath($publicNs);
        if (!$theme || !$theme->getId()) {
            return null;
        }

        $segments = explode(DIRECTORY_SEPARATOR, str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
        $area = strtolower((string)($segments[0] ?? ''));
        if ($area !== 'frontend' && $area !== 'backend') {
            return null;
        }
        $rest = implode(DIRECTORY_SEPARATOR, array_slice($segments, 1));
        if ($rest === '' || str_contains($rest, '..')) {
            return null;
        }

        $sourceFile = null;
        $sourceRelative = self::stripContentFingerprint($rest);
        foreach ($this->directoryResolver->getAreaDirectories($area, $theme) as $directory) {
            $candidate = rtrim((string)$directory['path'], '\\/') . DIRECTORY_SEPARATOR . $sourceRelative;
            if (is_file($candidate)) {
                $sourceFile = $candidate;
                break;
            }
        }
        if ($sourceFile === null) {
            return null;
        }

        $publicRelativePath = '/pub/static/'
            . $publicNs
            . '/'
            . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);

        $publishedFile = $this->absolutePublishedPath($publicRelativePath);
        if (!$this->publishResolvedFile($sourceFile, $publishedFile)) {
            return null;
        }

        return str_replace('\\', '/', $publicRelativePath);
    }

    private function publishModuleStaticResource(array $resource, string $relativePath, string $moduleBasePath, ?WelineTheme $theme = null): ?string
    {
        $sourceFile = $this->resolveModuleStaticsSourceFile($moduleBasePath, $relativePath);
        if ($sourceFile === null) {
            return null;
        }

        $publicThemePath = $resource['public_theme_path'] ?: $this->resolvePublicThemePathForStaticRequest($theme);
        if ($publicThemePath === '') {
            return null;
        }

        $publicRelativePath = '/pub/static/'
            . trim(str_replace('\\', '/', $publicThemePath), '/')
            . '/'
            . $resource['vendor']
            . '/'
            . $resource['module']
            . '/view/statics/'
            . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);

        $publishedFile = $this->absolutePublishedPath($publicRelativePath);
        if (!$this->publishResolvedFile($sourceFile, $publishedFile)) {
            return null;
        }

        return str_replace('\\', '/', $publicRelativePath);
    }

    /**
     * Module statics live under `view/statics` by convention. Framework ships
     * them under PSR-4 `View/statics` in git; on case-sensitive Linux those are
     * different directories, so fall back to `View` when lowercase is empty/missing.
     */
    private function resolveModuleStaticsSourceFile(string $moduleBasePath, string $relativePath): ?string
    {
        $relativePath = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $relativePath), DIRECTORY_SEPARATOR);
        $base = rtrim($moduleBasePath, '\\/');
        foreach (['view', 'View'] as $viewDir) {
            $candidate = $base . DIRECTORY_SEPARATOR
                . $viewDir . DIRECTORY_SEPARATOR
                . 'statics' . DIRECTORY_SEPARATOR
                . $relativePath;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function buildThemeAssetUrl(
        string $moduleName,
        string $area,
        string $relativePath,
        ?WelineTheme $theme = null,
        bool $absolute = false,
    ): string {
        $module = $this->splitModuleName($moduleName);
        if ($module === null) {
            return '';
        }

        $area = $this->themeContext->normalizeArea($area);
        $relativePath = ltrim(str_replace(['\\', '/'], '/', $relativePath), '/');
        if ($relativePath === '') {
            return '';
        }

        // Always emit theme-namespaced /static/{theme}/... URLs (DEV and PROD).
        // Un-namespaced /Vendor/Module/view/theme/... loses Website-scoped
        // websites_theme_application identity on the subsequent static request and
        // resolves against Theme Default / another site theme, so design-theme-only assets 404.
        $resolvedTheme = $this->resolveTheme($area, $theme);
        if (!$resolvedTheme || !$resolvedTheme->getId()) {
            return '';
        }

        $publicThemePath = $this->themeStaticNamespaceService->resolvePublicThemePath($resolvedTheme);
        if ($publicThemePath === '') {
            return '';
        }

        // W20/D-FW-17（2026-11-29 生产实证）：无指纹 immutable URL 三层凝滞——
        // 浏览器一年缓存不重取、CF 边缘缓存旧字节、源站 pub/static 镜像
        // mtime 门控永无刷新机会（nginx 直serve 磁盘文件使 PHP 按需发布旁路）。
        // 修复后 URL 指纹随内容旋转；旧指纹文件物理保留永久可服务，无破窗。
        $fingerprintedPath = $this->fingerprintThemeAssetPath($moduleName, $area, $relativePath, $resolvedTheme);

        return $this->buildStaticUrl(
            $this->buildThemeModulePublicPath(
                $publicThemePath,
                $module['vendor'],
                $module['module']
            )
            . '/'
            . $area
            . '/'
            . $fingerprintedPath,
            $absolute
        );
    }

    /** 进程内指纹记忆：sha256(path|mtime|size)，mtime 变即指纹变。 */
    private static array $themeAssetFingerprintMemo = [];

    /**
     * 为 js/css 主题资产计算文件名级指纹路径（name.v-<hash16>.ext）。
     * 源不可解析时返回原路径（保持与修复前一致的 fail-open 行为）。
     */
    private function fingerprintThemeAssetPath(
        string $moduleName,
        string $area,
        string $relativePath,
        ?WelineTheme $resolvedTheme,
    ): string {
        if (!preg_match('/\.(js|css)$/i', $relativePath)) {
            return $relativePath;
        }
        // 已带指纹（如上游重复调用）不重复注入。
        if (self::stripContentFingerprint($relativePath) !== $relativePath) {
            return $relativePath;
        }
        $moduleBasePath = '';
        if (preg_match('/^([^_]+)_(.+)$/', $moduleName, $m) === 1) {
            $moduleBasePath = $this->resolveModuleBasePath($m[1], $m[2]);
        }
        if ($moduleBasePath === '') {
            return $relativePath;
        }
        $moduleThemeFile = rtrim($moduleBasePath, '\\/') . DIRECTORY_SEPARATOR
            . 'view' . DIRECTORY_SEPARATOR
            . 'theme' . DIRECTORY_SEPARATOR
            . $area . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        // 先解析真实源文件（模块 tree 或设计主题 overlay），
        // 记忆键 = 解析后路径 + 其 mtime：部署后 mtime 变 → 键变 → 重算指纹，
        // 常驻 worker 不会在换代后吐出换代前指纹。
        $resolvedFile = '';
        if ($resolvedTheme && $resolvedTheme->getId()) {
            $resolved = $this->directoryResolver->resolveThemeTemplatePath($moduleThemeFile, $resolvedTheme);
            if (is_string($resolved) && is_file($resolved)) {
                $resolvedFile = $resolved;
            }
        }
        if ($resolvedFile === '') {
            return $relativePath;
        }
        $memoKey = $resolvedFile . '|' . (filemtime($resolvedFile) ?: 0);
        if (array_key_exists($memoKey, self::$themeAssetFingerprintMemo)) {
            $fp = self::$themeAssetFingerprintMemo[$memoKey];
        } else {
            $fp = substr(hash('sha256', $resolvedFile . '|' . filemtime($resolvedFile) . '|' . filesize($resolvedFile)), 0, 16);
            // 防膨胀：换代/部署累积的过期键有界回收。
            if (count(self::$themeAssetFingerprintMemo) > 512) {
                self::$themeAssetFingerprintMemo = array_slice(self::$themeAssetFingerprintMemo, -256, null, true);
            }
            self::$themeAssetFingerprintMemo[$memoKey] = $fp;
        }
        if ($fp === '') {
            return $relativePath;
        }

        return preg_replace('/\.(js|css)$/i', '.v-' . $fp . '.$1', $relativePath) ?? $relativePath;
    }

    /**
     * 剥离文件名级内容指纹段：`name.v-<hex8-64>.ext` → `name.ext`。
     * 非指纹形态原样返回。
     */
    private static function stripContentFingerprint(string $path): string
    {
        return preg_replace('/\.v-[a-f0-9]{8,64}(\.(?:js|css))$/i', '$1', $path) ?? $path;
    }

    public function buildLayoutAssetDiskPath(
        string $area,
        string $layoutType,
        string $layoutOption,
        string $extension,
        ?WelineTheme $theme = null,
    ): string {
        $relative = $this->buildLayoutAssetPublicRelativePath($area, $layoutType, $layoutOption, $extension, $theme);
        if ($relative === '') {
            return '';
        }

        return rtrim(BP, '\\/')
            . DIRECTORY_SEPARATOR
            . 'pub'
            . DIRECTORY_SEPARATOR
            . 'static'
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    public function buildLayoutAssetUrl(
        string $area,
        string $layoutType,
        string $layoutOption,
        string $extension,
        ?WelineTheme $theme = null,
        bool $absolute = false,
    ): string {
        $relative = $this->buildLayoutAssetPublicRelativePath($area, $layoutType, $layoutOption, $extension, $theme);
        if ($relative === '') {
            return '';
        }

        return $this->buildStaticUrl($relative, $absolute);
    }

    public function buildLayoutAssetPublicRelativePath(
        string $area,
        string $layoutType,
        string $layoutOption,
        string $extension,
        ?WelineTheme $theme = null,
    ): string {
        $area = $this->themeContext->normalizeArea($area);
        $layoutType = $this->normalizeLayoutType($layoutType);
        $layoutOption = $this->normalizeLayoutOption($layoutOption);
        $extension = ltrim(trim($extension), '.');
        if ($layoutType === '' || $layoutOption === '' || $extension === '') {
            return '';
        }

        $resolvedTheme = $this->resolveTheme($area, $theme);
        if (!$resolvedTheme || !$resolvedTheme->getId()) {
            return '';
        }

        $publicThemePath = $this->themeStaticNamespaceService->resolvePublicThemePath($resolvedTheme);
        if ($publicThemePath === '') {
            return '';
        }

        return $this->buildThemeModulePublicPath($publicThemePath, 'Weline', 'Theme')
            . '/'
            . $area
            . '/layouts/'
            . str_replace(['\\', '/'], '/', $layoutType)
            . '/'
            . $layoutOption
            . '.'
            . $extension;
    }

    private function normalizeLayoutType(string $layoutType): string
    {
        $normalized = str_replace('\\', '/', trim($layoutType));
        if ($normalized === '') {
            return '';
        }

        $layoutsNeedle = '/layouts/';
        $layoutsPos = strripos($normalized, $layoutsNeedle);
        if ($layoutsPos !== false) {
            $normalized = substr($normalized, $layoutsPos + strlen($layoutsNeedle));
        }

        $segments = array_values(array_filter(
            explode('/', trim($normalized, '/')),
            static fn(string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..'
        ));

        if ($segments === []) {
            return '';
        }

        // 布局选项应位于最后一级，布局类型只保留前置目录。
        if (count($segments) > 1) {
            array_pop($segments);
        }

        return implode('/', $segments);
    }

    private function normalizeLayoutOption(string $layoutOption): string
    {
        $normalized = str_replace('\\', '/', trim($layoutOption));
        if ($normalized === '') {
            return '';
        }

        $basename = basename($normalized);
        $dotPos = strrpos($basename, '.');
        if ($dotPos !== false) {
            $basename = substr($basename, 0, $dotPos);
        }

        $basename = trim($basename);
        if ($basename === '' || $basename === '.' || $basename === '..') {
            return '';
        }

        return $basename;
    }

    private function buildStaticUrl(string $publicRelativePath, bool $absolute): string
    {
        $url = StaticBuildId::versionedPath('/static/' . ltrim(str_replace('\\', '/', $publicRelativePath), '/'));
        if ($absolute) {
            $url = $this->buildAbsoluteUrl($url);
        }

        return $this->themeStaticNamespaceService->appendPreviewContextQuery($url);
    }

    private function buildThemeModulePublicPath(string $publicThemePath, string $vendor, string $module): string
    {
        $basePath = trim(str_replace('\\', '/', $publicThemePath), '/');
        $moduleThemePath = $vendor . '/' . $module . '/view/theme';
        if ($basePath === '' || $basePath === $moduleThemePath || str_ends_with($basePath, '/' . $moduleThemePath)) {
            return $basePath !== '' ? $basePath : $moduleThemePath;
        }

        return $basePath . '/' . $moduleThemePath;
    }

    private function buildAbsoluteUrl(string $path): string
    {
        $scheme = $this->request->getServer('REQUEST_SCHEME')
            ?: (($this->request->getServer('HTTPS') ?? '') === 'on' ? 'https' : 'http');
        $host = (string)($this->request->getServer('HTTP_HOST') ?: 'localhost');
        $scriptName = (string)($this->request->getServer('SCRIPT_NAME') ?: '/');
        $scriptDir = dirname($scriptName);
        if ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.') {
            $scriptDir = '';
        }

        return rtrim($scheme . '://' . $host . $scriptDir, '/') . '/' . ltrim($path, '/');
    }

    private function parseThemeRequestPath(string $requestPath): ?array
    {
        // Module-default themes already end in Vendor/Module/view/theme;
        // their public URL does not repeat that suffix after the namespace.
        if (preg_match('#^/(?:pub/)?static/(__preview/[^/]+/)?([^/]+)/([^/]+)/view/theme/(frontend|backend)/(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'theme',
                'public_theme_path' => (string)$matches[1] . $matches[2] . '/' . $matches[3] . '/view/theme',
                'vendor' => (string)$matches[2],
                'module' => (string)$matches[3],
                'area' => strtolower((string)$matches[4]) === 'backend' ? 'backend' : 'frontend',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[5]), DIRECTORY_SEPARATOR),
            ];
        }

        if (preg_match('#^/([^/]+)/([^/]+)/view/theme/(frontend|backend)/(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'theme',
                'public_theme_path' => '',
                'vendor' => (string)$matches[1],
                'module' => (string)$matches[2],
                'area' => strtolower((string)$matches[3]) === 'backend' ? 'backend' : 'frontend',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[4]), DIRECTORY_SEPARATOR),
            ];
        }

        if (preg_match('#^/(?:pub/)?static/(.+)/([^/]+)/([^/]+)/view/theme/(frontend|backend)/(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'theme',
                'public_theme_path' => trim(str_replace('\\', '/', (string)$matches[1]), '/'),
                'vendor' => (string)$matches[2],
                'module' => (string)$matches[3],
                'area' => strtolower((string)$matches[4]) === 'backend' ? 'backend' : 'frontend',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[5]), DIRECTORY_SEPARATOR),
            ];
        }

        if (preg_match('#^/([^/]+)/([^/]+)/view/statics/(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'statics',
                'public_theme_path' => '',
                'vendor' => (string)$matches[1],
                'module' => (string)$matches[2],
                'area' => '',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[3]), DIRECTORY_SEPARATOR),
            ];
        }

        if (preg_match('#^/(?:pub/)?static/(.+)/([^/]+)/([^/]+)/view/statics/(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'statics',
                'public_theme_path' => trim(str_replace('\\', '/', (string)$matches[1]), '/'),
                'vendor' => (string)$matches[2],
                'module' => (string)$matches[3],
                'area' => '',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[4]), DIRECTORY_SEPARATOR),
            ];
        }

        if (preg_match('#^/(?:pub/)?static/([^/]+)/([^/]+)/(?!view/)(.+)$#i', $requestPath, $matches)) {
            return [
                'kind' => 'flat_statics',
                'public_theme_path' => '',
                'vendor' => (string)$matches[1],
                'module' => (string)$matches[2],
                'area' => '',
                'relative_path' => ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$matches[3]), DIRECTORY_SEPARATOR),
            ];
        }

        return null;
    }

    /**
     * Disk root follows the open deploy staging tree so a later rename-swap
     * does not drop files written to the live pub/static.
     */
    private function absolutePublishedPath(string $publicRelativePath): string
    {
        $relative = ltrim(str_replace('\\', '/', $publicRelativePath), '/');
        if (str_starts_with($relative, 'pub/static/')) {
            $relative = substr($relative, strlen('pub/static/'));
        }

        return rtrim(\Weline\Framework\Deploy\DeployStagingSession::staticRoot(), '/\\')
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function normalizeRequestPath(string $requestPath): string
    {
        $path = parse_url($requestPath, PHP_URL_PATH);
        if (!is_string($path)) {
            return '';
        }

        return '/' . ltrim(str_replace('\\', '/', $path), '/');
    }

    private function containsParentTraversal(string $relativePath): bool
    {
        return (bool)preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $relativePath);
    }

    private function resolveModuleBasePath(string $vendor, string $module): string
    {
        $moduleName = $vendor . '_' . $module;
        $modules = \Weline\Framework\App\Env::getInstance()->getModuleList();
        $moduleInfo = $modules[$moduleName] ?? null;
        if (is_array($moduleInfo) && !empty($moduleInfo['base_path'])) {
            return (string)$moduleInfo['base_path'];
        }

        foreach ($modules as $registeredName => $registeredInfo) {
            if (strcasecmp((string)$registeredName, $moduleName) === 0 && !empty($registeredInfo['base_path'])) {
                return (string)$registeredInfo['base_path'];
            }
        }

        return '';
    }

    private function publishResolvedFile(string $sourceFile, string $targetFile): bool
    {
        if (is_file($targetFile) && filemtime($targetFile) >= filemtime($sourceFile)) {
            // D-FW-14：mtime 未变的早退也要治 .br 缺/陈旧——nginx brotli_static 对 br 客户端
            // 优先服务 .br，明文健康但 sidecar 缺席时此处是唯一自愈机会。
            if (!is_file($targetFile . '.br')) {
                StaticAssetBrotliSidecar::publish($targetFile);
            }

            return true;
        }

        $targetDir = dirname($targetFile);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return false;
        }

        if (!copy($sourceFile, $targetFile)) {
            return false;
        }
        StaticAssetBrotliSidecar::publish($targetFile);

        return true;
    }

    private function resolvePublicThemePathForStaticRequest(?WelineTheme $theme = null): string
    {
        $resolvedTheme = $theme ?: $this->resolveTheme('frontend');
        if ($resolvedTheme && $resolvedTheme->getId()) {
            return $this->themeStaticNamespaceService->resolvePublicThemePath($resolvedTheme);
        }

        return '';
    }

    private function resolveTheme(string $area, ?WelineTheme $theme = null): ?WelineTheme
    {
        if ($theme && $theme->getId()) {
            return $theme;
        }
        // Prefer request/compile-pinned ThemeData so head-chrome artifacts land in the
        // same public namespace as ThemeHeadChromeCssPack source collection (design theme).
        $current = ThemeData::getCurrentTheme();
        if ($current instanceof WelineTheme && (int)$current->getId() > 0) {
            return $current;
        }

        return $this->themeContext->resolveTheme($area);
    }

    /**
     * Resolve a Theme from a public static namespace (e.g. Weline/daocharms),
     * including preview namespaces (__preview/token_…/Weline/daocharms).
     */
    private function resolveThemeFromPublicPath(string $publicThemePath): ?WelineTheme
    {
        $path = trim(str_replace('\\', '/', $publicThemePath), '/');
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, '__preview/')) {
            $segments = explode('/', $path);
            // __preview / {key} / {vendor} / {theme} [/ …]
            if (count($segments) < 4) {
                return null;
            }
            $path = implode('/', array_slice($segments, 2));
        }

        $path = trim($path, '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        /** @var WelineTheme $theme */
        $theme = \Weline\Framework\Manager\ObjectManager::getInstance(WelineTheme::class);
        // 主题目录已在进程袋：按 path 反查不回库（写入路径代次 bump 失效）。
        $catalogRow = WelineTheme::catalogRowByPath($path);
        if ($catalogRow !== []) {
            $loaded = (clone $theme)->clearData()->clearQuery()->setData($catalogRow);
            if ($loaded->getId()) {
                return $loaded;
            }
        } else {
            $loaded = clone $theme;
            $loaded->clear()->load(WelineTheme::schema_fields_PATH, $path);
            if ($loaded->getId()) {
                return $loaded;
            }
        }

        // Registered module-default themes store an absolute source directory.
        // Compare their canonical public namespace, never the active site's theme.
        if (preg_match('#^([^/]+)/([^/]+)/view/theme$#D', $path, $modulePath)) {
            $rows = (clone $theme)->clearData()->clearQuery()
                ->where(WelineTheme::schema_fields_MODULE_NAME, $modulePath[1] . '_' . $modulePath[2])
                ->select()->fetchArray();
            $matching = [];
            foreach ($rows as $row) {
                $candidate = (clone $theme)->clearData()->clearQuery()->setData($row);
                if (PublicThemeNamespace::tryResolve($candidate->getOriginPath()) === $path) { $matching[] = $candidate; }
            }
            if (count($matching) === 1) { return $matching[0]; }
        }

        return null;
    }

    private function splitModuleName(string $moduleName): ?array
    {
        $moduleName = trim($moduleName);
        if ($moduleName === '' || !str_contains($moduleName, '_')) {
            return null;
        }

        [$vendor, $module] = explode('_', $moduleName, 2);
        if ($vendor === '' || $module === '') {
            return null;
        }

        return [
            'vendor' => $vendor,
            'module' => $module,
        ];
    }
}
