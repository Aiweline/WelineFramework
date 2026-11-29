<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Model\WelineTheme;

class ThemeDirectoryResolver
{
    private const THEME_DEFAULT_MODULE = 'Weline_Theme';

    /** Theme-chain hydrate assist only (WelineTheme objects; never shared Policy payload). */
    private array $themeChainCache = [];

    public function __construct(
        private readonly WelineTheme $welineTheme,
        private readonly ?ThemeContextService $themeContextService = null,
        private readonly ?StorefrontScopeHotCache $hotCache = null,
    ) {
    }

    /**
     * @return WelineTheme[]
     */
    public function getThemeChain(?WelineTheme $theme = null, ?string $area = null): array
    {
        $theme = $this->getResolvedTheme($theme, $area);
        if (!$theme || !$theme->getId()) {
            return [];
        }

        $normalizedArea = strtolower(trim((string)$area)) === 'backend' ? 'backend' : 'frontend';
        $cacheKey = (string)$theme->getId() . ':' . $normalizedArea;
        if (isset($this->themeChainCache[$cacheKey])) {
            return $this->themeChainCache[$cacheKey];
        }

        $chain = $theme->getThemeChain();
        if (empty($chain)) {
            $chain = [$theme];
        }

        // D-FW-03+ 空心治愈（2026-11-27）：链成员可能是有 id 无 path 的空壳对象——
        // 模型层写侧守卫挡得住落盘，但挡不住「输入对象本身空壳」这条内存内通道：
        // 共享单例被同进程其他消费者 reset()->load() 改写、或调用方手工 new 后只
        // setId。空壳成员会让 themeHasAreaDirectory 恒 false 被过滤掉、
        // buildAreaDirectories 静默跳过该层，产出缺 theme 层的目录载荷并被
        // durable 池 latch 1h+。必须在过滤之前按 id 强制重载治愈；治不好的
        // 留在原地由 getAreaDirectories 的载荷不变量拒绝缓存。
        foreach ($chain as $i => $chainTheme) {
            $chain[$i] = $this->healHollowTheme($chainTheme);
        }

        $chain = array_values(array_filter(
            array_reverse($chain),
            fn(WelineTheme $chainTheme): bool => $this->themeHasAreaDirectory($chainTheme, $normalizedArea)
        ));
        if (empty($chain)) {
            $chain = [$this->healHollowTheme($theme)];
        }
        $this->themeChainCache[$cacheKey] = $chain;
        if (self::probeArmed()) {
            self::probeLog('chain_resolved', [
                'cache_key' => $cacheKey,
                'theme_id' => (int)$theme->getId(),
                'layers' => \array_map(static fn(WelineTheme $t): array => [
                    'id' => (int)$t->getId(),
                    'path' => (string)$t->getPath(),
                ], $chain),
            ]);
        }

        return $chain;
    }

    public function getAreaDirectories(string $area, ?WelineTheme $theme = null): array
    {
        $area = strtolower(trim($area)) === 'backend' ? 'backend' : 'frontend';
        $theme = $this->getResolvedTheme($theme, $area);
        // D-FW-03+：输入对象先治愈再进入缓存键/不变量——否则可治愈的空壳输入每次
        // 请求都触发「违规→清除→重建」活锁（载荷其实健康，只是输入对象空壳）。
        // 治不好的空壳留给载荷不变量按污染处理。
        if ($theme instanceof WelineTheme) {
            $theme = $this->healHollowTheme($theme);
        }
        $themeId = $theme?->getId() ?: 0;
        $logicalKey = $themeId . '|' . $area;

        $hotCache = $this->resolveHotCache();
        if ($hotCache instanceof StorefrontScopeHotCache) {
            $built = false;
            $cached = $hotCache->rememberPolicy(
                StorefrontThemeCacheCoordinator::themeAreaDirectoriesPolicy(),
                $logicalKey,
                function () use ($area, $theme, &$built): array {
                    $built = true;
                    return $this->buildAreaDirectories($area, $theme);
                },
            );
            if (self::probeArmed()) {
                self::probeLog('area_directories_served', [
                    'key' => $logicalKey,
                    'rebuilt' => $built,
                    'layers' => \is_array($cached) ? \array_map(static fn(array $d): string => (string)($d['layer_key'] ?? '?'), $cached) : 'non-array',
                ]);
            }

            // D-FW-03+ 读侧载荷不变量（2026-11-27）：输入主题在盘上确有该区域目录时，
            // 载荷必须含其 theme:<id> 层；输入对象空壳（有 id 无 path）同样按污染处理。
            // 此池无内容守卫、TTL 1h durable——D-FW-02 链守卫 2026-11-27 落地后
            // theme_layout_source_override_violation 仍复发 3 次（#3/#4/#5），
            // 证明存活 writer 写的是本池载荷而非链池：空心输入经 buildAreaDirectories
            // 静默丢层固化。命中即跨代次清除 + 捕获 writer backtrace + 同步重建
            // （重建走 heal 后链；本请求不回写，下个请求正常入池，宁 miss 一次
            // 不在清除竞态里再造一份可疑写）。
            if (\is_array($cached) && !$this->payloadSatisfiesThemeInvariant($cached, $theme, $area)) {
                self::probeLog('area_directories_invariant_violation', [
                    'key' => $logicalKey,
                    'theme_id' => $themeId,
                    'theme_path' => $theme ? (string)$theme->getPath() : '',
                    'layers' => \array_map(static fn(array $d): string => (string)($d['layer_key'] ?? '?'), $cached),
                    'was_rebuilt' => $built,
                ]);
                try {
                    $hotCache->forgetPolicyAcrossGenerations(
                        StorefrontThemeCacheCoordinator::themeAreaDirectoriesPolicy(),
                        $logicalKey,
                    );
                } catch (\Throwable) {
                }

                return $this->buildAreaDirectories($area, $theme);
            }

            return is_array($cached) ? $cached : $this->buildAreaDirectories($area, $theme);
        }

        return $this->buildAreaDirectories($area, $theme);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildAreaDirectories(string $area, ?WelineTheme $theme): array
    {
        $directories = [];
        $seen = [];
        foreach ($this->getThemeChain($theme, $area) as $layerTheme) {
            // D-FW-03+（2026-11-27）：unhealable 空壳成员必须整条丢弃，绝不允许进载荷。
            // getPath() 末行 App::Env('theme')['path'] 兜底会把空壳的 path 解析成
            // Default 模块树（boot 时种入的完整主题行）——空壳因此伪装成
            // 「theme:<id> 层指向模块树」的幽灵层：layer_key 看似正确、实体路径全是
            // 模块源，solidify 扫描不到 design 树，theme_layout_source_override_
            // violation 连环触发。这是 D-FW-02/03 复发 #3/#4/#5 的写入通道实证。
            if ($this->themeIsHollow($layerTheme)) {
                self::probeLog('hollow_layer_dropped', [
                    'theme_id' => (int)$layerTheme->getId(),
                    'area' => $area,
                ]);
                continue;
            }
            $basePath = rtrim($layerTheme->getPath(), '\\/');
            if ($basePath === '') {
                continue;
            }

            $layerKey = 'theme:' . $layerTheme->getId();
            $candidates = [
                ['path' => $basePath . DS . $area, 'structure' => 'modern'],
                ['path' => $basePath . DS . 'theme' . DS . $area, 'structure' => 'compat_theme'],
                ['path' => $basePath . DS . 'view' . DS . 'theme' . DS . $area, 'structure' => 'compat_view_theme'],
            ];

            foreach ($candidates as $candidate) {
                $path = $this->normalizePath($candidate['path']);
                if (isset($seen[$path]) || !is_dir($path)) {
                    continue;
                }
                $seen[$path] = true;
                $directories[] = [
                    'path' => $path,
                    'area' => $area,
                    'layer_key' => $layerKey,
                    'layer_type' => 'theme',
                    'theme_id' => (int)$layerTheme->getId(),
                    'theme_name' => (string)$layerTheme->getName(),
                    'theme_path' => $layerTheme->getOriginPath(),
                    'structure' => $candidate['structure'],
                ];
            }
        }

        $modules = Env::getInstance()->getModuleList();
        $defaultPath = $modules[self::THEME_DEFAULT_MODULE]['base_path'] ?? '';
        if (is_string($defaultPath) && $defaultPath !== '') {
            $defaultAreaPath = $this->normalizePath(rtrim($defaultPath, '\\/') . DS . 'view' . DS . 'theme' . DS . $area);
            if (!isset($seen[$defaultAreaPath]) && is_dir($defaultAreaPath)) {
                $seen[$defaultAreaPath] = true;
                $directories[] = [
                    'path' => $defaultAreaPath,
                    'area' => $area,
                    'layer_key' => 'default:' . self::THEME_DEFAULT_MODULE,
                    'layer_type' => 'default',
                    'theme_id' => 0,
                    'theme_name' => self::THEME_DEFAULT_MODULE,
                    'theme_path' => self::THEME_DEFAULT_MODULE,
                    'module_name' => self::THEME_DEFAULT_MODULE,
                    'module_path' => (string)($modules[self::THEME_DEFAULT_MODULE]['path'] ?? ''),
                    'module_base_path' => $this->normalizePath($defaultPath),
                    'structure' => 'module_default',
                ];
            }
        }

        foreach ($this->getModuleThemeAreaDirectories($modules, $area, $seen) as $moduleDirectory) {
            $directories[] = $moduleDirectory;
        }

        if (self::probeArmed()) {
            self::probeLog('area_directories_built', [
                'area' => $area,
                'theme_id' => (int)($theme?->getId() ?: 0),
                'layers' => \array_map(static fn(array $d): string => (string)($d['layer_key'] ?? '?'), $directories),
            ]);
        }

        return $directories;
    }

    private function resolveHotCache(): ?StorefrontScopeHotCache
    {
        if ($this->hotCache instanceof StorefrontScopeHotCache) {
            return $this->hotCache;
        }
        try {
            $resolved = ObjectManager::getInstance(StorefrontScopeHotCache::class);

            return $resolved instanceof StorefrontScopeHotCache ? $resolved : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * D-FW-03+ 空心对象强制治愈（2026-11-27）：
     * 有 id 但 path 为空的主题对象绝不能参与目录构建——它们是共享单例被
     * 同进程 reset()->load() 改写、手工 new+setId、或 LOAD_MEMO_MISS 记忆
     * （worker 进程内一次 DB 抖动即把 pk 负载成永久 hollow，2026-11-27 实测
     * 复现）的产物。按 id 以干净实例 forceReload 直击数据库（治愈必须绕过
     * memo——被治愈的正是 memo 投毒）；重载失败/仍空则原样返回，由下游载荷
     * 不变量拒绝缓存。治愈动作本身就是 writer 存在的证据，必须留痕。
     */
    private function healHollowTheme(WelineTheme $theme): WelineTheme
    {
        $id = (int)$theme->getId();
        if ($id < 1 || !$this->themeIsHollow($theme)) {
            return $theme;
        }
        self::probeLog('hollow_theme_heal_attempt', [
            'theme_id' => $id,
            'name' => (string)$theme->getName(),
        ]);
        try {
            /** @var WelineTheme $fresh */
            $fresh = ObjectManager::make(WelineTheme::class);
            $fresh->load($id, null, true);
            if ((int)$fresh->getId() === $id && !$this->themeIsHollow($fresh)) {
                self::probeLog('hollow_theme_healed', ['theme_id' => $id]);

                return $fresh;
            }
        } catch (\Throwable) {
        }
        self::probeLog('hollow_theme_unhealable', ['theme_id' => $id]);

        return $theme;
    }

    /**
     * 空心判定必须读 raw data，禁用 getPath()——其末行 App::Env('theme')['path']
     * 兜底会把 load-miss 空壳伪装成「有 path」（2026-11-27 实测：memo MISS 的
     * 对象 getPath() 返回 Env 注入值非空）。真正的 path 事实只有两个来源：
     * raw path 字段非空，或 module_name=Weline_Theme 的模块默认路径分支。
     */
    private function themeIsHollow(WelineTheme $theme): bool
    {
        if (\trim((string)$theme->getData('path')) !== '') {
            return false;
        }
        if ((string)$theme->getData('module_name') === 'Weline_Theme') {
            // 模块默认主题行：path 由 resolveModuleDefaultThemePath 供给，不靠字段。
            return false;
        }

        return true;
    }

    /**
     * D-FW-03+ 载荷不变量（2026-11-27，双形态）：
     * 形态1「缺层」：输入主题在盘上确有该区域目录时，载荷必须含其 theme:<id> 层；
     * 形态2「幽灵层」：载荷里 theme:<id> 层的路径必须落在该主题真实基树下——
     * 空壳成员经 getPath() 的 Env 兜底会产出指向 Default 模块树的 theme:<id> 层，
     * layer_key 形式正确但内容是模块源，同样是 solidify violation 的实证载体。
     * 输入对象本身空壳（有 id 无 path）一律视为污染：空壳产出的任何载荷都不可信。
     * 主题无该区域目录（骨架主题）时载荷缺 theme 层是合法回退，不算违规。
     */
    private function payloadSatisfiesThemeInvariant(array $payload, ?WelineTheme $theme, string $area): bool
    {
        if (!$theme instanceof WelineTheme) {
            return true;
        }
        $themeId = (int)$theme->getId();
        if ($themeId < 1) {
            return true;
        }
        if ($this->themeIsHollow($theme)) {
            return false;
        }
        if (!$this->themeHasAreaDirectory($theme, $area)) {
            return true;
        }
        $expected = 'theme:' . $themeId;
        $expectedBase = rtrim(str_replace(['/', '\\'], DS, (string)$theme->getPath()), DS);
        $found = false;
        foreach ($payload as $layer) {
            if (!\is_array($layer) || (string)($layer['layer_key'] ?? '') !== $expected) {
                continue;
            }
            $found = true;
            // 形态2：层路径必须落在本主题基树下。同一主题层可挂多个候选目录
            // （modern/compat_theme/compat_view_theme），全在基树内即合法。
            $layerPath = rtrim(str_replace(['/', '\\'], DS, (string)($layer['path'] ?? '')), DS);
            // 以 base+DS 做前缀判：兄弟主题目录（han/hanfu）不得互相前缀命中。
            if ($expectedBase === '' || !str_starts_with($layerPath . DS, $expectedBase . DS)) {
                return false;
            }
        }

        return $found;
    }

    private function getModuleThemeAreaDirectories(array $modules, string $area, array &$seen): array
    {
        $directories = [];
        foreach ($modules as $moduleName => $moduleInfo) {
            $moduleName = (string)$moduleName;
            if ($moduleName === self::THEME_DEFAULT_MODULE) {
                continue;
            }

            $basePath = $moduleInfo['base_path'] ?? '';
            if (!is_string($basePath) || $basePath === '') {
                continue;
            }

            $themeAreaPath = $this->normalizePath(rtrim($basePath, '\\/') . DS . 'view' . DS . 'theme' . DS . $area);
            if (isset($seen[$themeAreaPath]) || !is_dir($themeAreaPath)) {
                continue;
            }

            $seen[$themeAreaPath] = true;
            $directories[] = [
                'path' => $themeAreaPath,
                'area' => $area,
                'layer_key' => 'module:' . $moduleName,
                'layer_type' => 'module',
                'theme_id' => 0,
                'theme_name' => $moduleName,
                'theme_path' => $moduleName,
                'module_name' => $moduleName,
                'module_path' => (string)($moduleInfo['path'] ?? ''),
                'module_base_path' => $this->normalizePath($basePath),
                'structure' => 'module_view_theme',
            ];
        }

        return $directories;
    }

    public function extractAreaRelativePath(string $path): ?array
    {
        $normalized = str_replace(['/', '\\'], DS, $path);

        // 处理模块路径格式：Weline_Customer::templates/frontend/account/login.phtml
        if (preg_match('/^(.+?)::(.+)$/', $normalized, $moduleMatches)) {
            $relativePath = $moduleMatches[2];
            // 提取 area 和相对路径：templates/frontend/account/login.phtml -> frontend/account/login.phtml
            if (preg_match('/templates[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $relativePath, $matches)) {
                return [
                    'area' => strtolower((string)$matches[1]),
                    'relative_path' => str_replace(['/', '\\'], DS, (string)$matches[2]),
                ];
            }
        }

        // 优先处理相对路径格式：theme/frontend/... 或 view/theme/frontend/...
        // 这种格式没有前导分隔符，直接匹配
        if (preg_match('/^theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $normalized, $matches)) {
            return [
                'area' => strtolower((string)$matches[1]),
                'relative_path' => str_replace(['/', '\\'], DS, (string)$matches[2]),
            ];
        }
        if (preg_match('/^view[\\\\\/]theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $normalized, $matches)) {
            return [
                'area' => strtolower((string)$matches[1]),
                'relative_path' => str_replace(['/', '\\'], DS, (string)$matches[2]),
            ];
        }

        // 处理 app/design/... 格式（无前导分隔符）
        if (preg_match('/^app[\\\\\/]design[\\\\\/](.+?)[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $normalized, $matches)) {
            return [
                'area' => strtolower((string)$matches[2]),
                'relative_path' => str_replace(['/', '\\'], DS, (string)$matches[3]),
            ];
        }

        $patterns = [
            '/[\\\\\/]view[\\\\\/]theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i',
            '/[\\\\\/]theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i',
            '/[\\\\\/]app[\\\\\/]design[\\\\\/].+?[\\\\\/](frontend|backend)[\\\\\/](.+)$/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalized, $matches)) {
                return [
                    'area' => strtolower((string)$matches[1]),
                    'relative_path' => str_replace(['/', '\\'], DS, (string)$matches[2]),
                ];
            }
        }

        return null;
    }

    public function resolveThemeTemplatePath(string $modulePath, WelineTheme $theme): string
    {
        // 标准化路径分隔符
        $normalizedModulePath = str_replace(['/', '\\'], DS, $modulePath);

        // 尝试从绝对路径提取模块路径格式
        // 例如：E:\...\app\code\Weline\Customer\view\templates\frontend\account\login.phtml
        // 转换为：Weline_Customer::templates/frontend/account/login.phtml
        $modulePathForMatch = $this->convertAbsolutePathToModulePath($normalizedModulePath);

        // 检查是否是模块路径格式（如 Weline_Customer::templates/frontend/account/login.phtml）
        if (preg_match('/^(.+?)::(.+)$/', $modulePathForMatch, $matches)) {
            $moduleName = $matches[1];
            $relativePath = $matches[2];
            $relativeNormalized = str_replace('\\', '/', $relativePath);

            // Weline_Theme::theme/{area}/... → design 主题 {area}/...（layouts/partials/widgets）
            if ($moduleName === self::THEME_DEFAULT_MODULE
                && preg_match('#^theme/(frontend|backend)/(.+)$#', $relativeNormalized, $themeMatch) === 1
            ) {
                $area = $themeMatch[1];
                $areaRelative = str_replace('/', DS, $themeMatch[2]);
                foreach ($this->getAreaDirectories($area, $theme) as $directory) {
                    $candidate = $this->normalizePath($directory['path'] . DS . $areaRelative);
                    if (is_file($candidate)) {
                        return $candidate;
                    }
                    if (str_ends_with($candidate, DS . 'default.phtml')) {
                        $fallback = dirname($candidate, 2) . DS . basename(dirname($candidate)) . '.phtml';
                        if (is_file($fallback)) {
                            return $fallback;
                        }
                    }
                }
            }

            // 构建主题模块覆盖路径（与 area 资源同一继承链：当前主题 → 父主题 → …）
            // app/design/WeShop/motor/Weline_Customer/templates/frontend/account/login.phtml
            // app/design/{Vendor}/{theme}/Weline_Smtp/email/shell.phtml
            $modulePath1 = str_replace('_', DS, $moduleName);
            $modulePath2 = str_replace('_', '/', $moduleName);
            $relativeDs = str_replace('/', DS, $relativePath);
            // email 等非 area 资源也走 frontend 继承链（店面发信）
            $overrideArea = 'frontend';
            if (preg_match('#^(?:view/)?templates/(frontend|backend)/#i', $relativeNormalized, $areaMatch) === 1) {
                $overrideArea = strtolower($areaMatch[1]);
            }

            foreach ($this->getThemeChain($theme, $overrideArea) as $layerTheme) {
                $themePath = rtrim($layerTheme->getPath(), '\\/');
                if ($themePath === '') {
                    continue;
                }

                // 格式1: .../Weline_Customer/templates/... （模块名下划线）
                // 格式2-3: Vendor/Module 或 Vendor\Module
                // 格式4-6: 带 view 前缀
                $candidates = [
                    $themePath . DS . $moduleName . DS . $relativeDs,
                    $themePath . DS . $modulePath1 . DS . $relativeDs,
                    $themePath . DS . $modulePath2 . DS . $relativeDs,
                    $themePath . DS . $moduleName . DS . 'view' . DS . $relativeDs,
                    $themePath . DS . $modulePath1 . DS . 'view' . DS . $relativeDs,
                    $themePath . DS . $modulePath2 . DS . 'view' . DS . $relativeDs,
                ];
                foreach ($candidates as $overridePath) {
                    if (is_file($overridePath)) {
                        return $overridePath;
                    }
                }
            }
        }

        // 如果是 app/design 路径（主题布局/partials 等），直接使用 area directories 解析
        $pathInfo = $this->extractAreaRelativePath($normalizedModulePath);
        if ($pathInfo === null) {
            return $modulePath;
        }

        foreach ($this->getAreaDirectories($pathInfo['area'], $theme) as $directory) {
            $candidate = $this->normalizePath($directory['path'] . DS . $pathInfo['relative_path']);
            if (is_file($candidate)) {
                return $candidate;
            }

            if (str_ends_with($candidate, DS . 'default.phtml')) {
                $fallback = dirname($candidate, 2) . DS . basename(dirname($candidate)) . '.phtml';
                if (is_file($fallback)) {
                    return $fallback;
                }
            }
        }

        return $modulePath;
    }

    /**
     * 将绝对路径转换为模块路径格式
     *
     * 例如：
     * E:\...\app\code\Weline\Customer\view\templates\frontend\account\login.phtml
     * -> Weline_Customer::templates/frontend/account/login.phtml
     *
     * @param string $absolutePath 绝对路径
     * @return string 模块路径格式
     */
    private function convertAbsolutePathToModulePath(string $absolutePath): string
    {
        // 处理 app\code\Vendor\Module\view\templates\... 格式
        // 提取 Vendor_Module::templates/... 部分
        if (preg_match('/app[\\\\\/]code[\\\\\/]([A-Za-z0-9_]+[\\\\\/][A-Za-z0-9_]+)[\\\\\/]view[\\\\\/](templates[\\\\\/].+)$/i', $absolutePath, $matches)) {
            $moduleName = str_replace(DS, '_', $matches[1]);
            $templatePath = str_replace(DS, '/', $matches[2]);
            return $moduleName . '::' . $templatePath;
        }

        // 处理 app\code\Vendor\Module\view\{frontend|backend}\... → Vendor_Module::{frontend|backend}/...
        // Template::convertFetchFileName 先把 Module::frontend/... 解析成绝对 view 路径再走
        // fetch_file；若不回写成 Module:: 记号，design/{theme}/Weline_Checkout/frontend/... 覆写永远命不中。
        if (preg_match('/app[\\\\\/]code[\\\\\/]([A-Za-z0-9_]+[\\\\\/][A-Za-z0-9_]+)[\\\\\/]view[\\\\\/]((?:frontend|backend)[\\\\\/].+)$/i', $absolutePath, $matches)) {
            $moduleName = str_replace(DS, '_', $matches[1]);
            $templatePath = str_replace(DS, '/', $matches[2]);
            return $moduleName . '::' . $templatePath;
        }

        // 处理 app\code\Vendor\Module\view\email\... → Vendor_Module::email/...
        // 与 templates 同继承：design/{theme}/Weline_Smtp/email/shell.phtml
        if (preg_match('/app[\\\\\/]code[\\\\\/]([A-Za-z0-9_]+[\\\\\/][A-Za-z0-9_]+)[\\\\\/]view[\\\\\/](email[\\\\\/].+)$/i', $absolutePath, $matches)) {
            $moduleName = str_replace(DS, '_', $matches[1]);
            $templatePath = str_replace(DS, '/', $matches[2]);
            return $moduleName . '::' . $templatePath;
        }

        // 处理 app\code\Vendor\Module\templates\... 格式（无 view 目录）
        if (preg_match('/app[\\\\\/]code[\\\\\/]([A-Za-z0-9_]+[\\\\\/][A-Za-z0-9_]+)[\\\\\/](templates[\\\\\/].+)$/i', $absolutePath, $matches)) {
            $moduleName = str_replace(DS, '_', $matches[1]);
            $templatePath = str_replace(DS, '/', $matches[2]);
            return $moduleName . '::' . $templatePath;
        }

        return $absolutePath;
    }

    public function clearCache(): void
    {
        $this->themeChainCache = [];
        // Directory facts live in CachePolicy pools; drop process L1 so tests / publish
        // see fresh is_dir without inventing a parallel static bag.
        if (\class_exists(StorefrontScopeHotCache::class)) {
            StorefrontScopeHotCache::resetProcessCache();
        }
    }

    /**
     * D-FW-02/03 取证探针（常驻基础设施）。由 /tmp/dfw02-probe-armed 文件门控：
     * 未布控时进程内一次性判定后零成本早退（is_file 每进程只跑一次）。
     * 写 JSONL 到 /tmp/dfw02-probe.jsonl，含 microtime/pid/backtrace——
     * hollow_theme 系列 / invariant_violation / VIOLATION 事件是
     * writer 活动的直接证据，热路径事件（served/built/chain）供复跑比对。
     *
     * @internal
     */
    public static function probeLog(string $event, array $data = []): void
    {
        if (!self::probeArmed()) {
            return;
        }
        try {
            $bt = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 14);
            $frames = [];
            foreach ($bt as $i => $frame) {
                if ($i === 0) {
                    continue;
                }
                $frames[] = \basename((string)($frame['file'] ?? '?')) . ':' . (int)($frame['line'] ?? 0)
                    . ' ' . (string)($frame['class'] ?? '') . (string)($frame['type'] ?? '') . (string)($frame['function'] ?? '');
            }
            $row = [
                't' => \microtime(true),
                'pid' => \getmypid(),
                'event' => $event,
                'data' => $data,
                'bt' => \implode(' <- ', \array_slice($frames, 0, 10)),
            ];
            \file_put_contents('/tmp/dfw02-probe.jsonl', \json_encode($row, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n", \FILE_APPEND | \LOCK_EX);
        } catch (\Throwable) {
        }
    }

    /**
     * 调用方热路径布控判据：在 array_map 等载荷构造前置位，
     * 未布控时连构造都不做。进程内缓存一次性判定。
     */
    public static function probeArmed(): bool
    {
        static $armed = null;
        if ($armed === null) {
            $armed = \is_file('/tmp/dfw02-probe-armed');
        }

        return $armed;
    }

    private function getResolvedTheme(?WelineTheme $theme = null, ?string $area = null): ?WelineTheme
    {
        if ($theme && $theme->getId()) {
            return $theme;
        }

        $area = strtolower(trim((string)$area)) === 'backend' ? 'backend' : 'frontend';

        if ($this->themeContextService) {
            try {
                $resolvedTheme = $this->themeContextService->resolveTheme($area)
                    ?? $this->themeContextService->resolveRegisteredDefaultTheme($area);
                if ($resolvedTheme && $resolvedTheme->getId()) {
                    return $resolvedTheme;
                }
            } catch (\Throwable) {
                // Ignore; no storefront theme available.
            }
        }

        return null;
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace(['/', '\\'], DS, $path);
        return rtrim($path, DS);
    }

    private function themeHasAreaDirectory(WelineTheme $theme, string $area): bool
    {
        $basePath = rtrim((string)$theme->getPath(), '\\/');
        if ($basePath === '') {
            return false;
        }

        $candidates = [
            $basePath . DS . $area,
            $basePath . DS . 'theme' . DS . $area,
            $basePath . DS . 'view' . DS . 'theme' . DS . $area,
        ];

        foreach ($candidates as $candidate) {
            if (is_dir($this->normalizePath($candidate))) {
                return true;
            }
        }

        return false;
    }
}
