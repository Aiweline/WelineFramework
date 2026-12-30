<?php
declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Theme\Helper;

use Weline\Framework\App\Env;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Helper\Interface\ThemeChainResolverInterface;
use Weline\Theme\Helper\Interface\ThemePathResolverInterface;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\StorefrontThemeCacheCoordinator;
use Weline\Framework\Runtime\ProcessSharedInterface;

/**
 * 主题路径解析器
 * 
 * 职责：解析主题文件路径，支持多级继承链
 * 遵循：单一职责原则 (SRP)、依赖倒置原则 (DIP)
 */
class ThemePathResolver implements ThemePathResolverInterface, ProcessSharedInterface
{
    /** CachePolicy resource for path resolve facts (deps=theme). */
    public const PATH_RESOLVE_RESOURCE = 'theme.path.resolve';

    /**
     * @var ThemeChainResolverInterface
     */
    private ThemeChainResolverInterface $themeChainResolver;

    private ?StorefrontScopeHotCache $hotCache;

    /**
     * 依赖注入：遵循依赖倒置原则 (DIP)
     * 
     * @param ThemeChainResolverInterface $themeChainResolver
     */
    public function __construct(
        ThemeChainResolverInterface $themeChainResolver,
        ?StorefrontScopeHotCache $hotCache = null,
    ) {
        $this->themeChainResolver = $themeChainResolver;
        $this->hotCache = $hotCache;
    }

    /**
     * 解析主题文件路径（支持多级继承链）
     *
     * 有 themeId 时走 CachePolicy HotCache（global / deps=theme），跨 Worker 复用路径事实。
     * 无 themeId 或 HotCache 不可用：直接走原解析。禁止平行 static / 无 Policy 进程袋。
     * 
     * @param string $modulePath 模块文件路径
     * @param WelineTheme $theme 当前主题
     * @return string 解析后的文件路径
     */
    public function resolveThemeFile(string $modulePath, WelineTheme $theme): string
    {
        if ($this->isCoreRuntimeAsset($modulePath)) {
            return $modulePath;
        }

        $themeId = $theme->getId();
        if (!$themeId) {
            return $this->resolveThemeFileUncached($modulePath, $theme);
        }

        $hotCache = $this->resolveHotCache();
        if (!$hotCache instanceof StorefrontScopeHotCache) {
            return $this->resolveThemeFileUncached($modulePath, $theme);
        }

        $logicalKey = (string)$themeId . '|' . str_replace(['/', '\\'], DS, $modulePath);

        return (string)$hotCache->rememberPolicy(
            StorefrontThemeCacheCoordinator::themePathResolvePolicy(),
            $logicalKey,
            fn(): string => $this->resolveThemeFileUncached($modulePath, $theme),
        );
    }

    /**
     * 原路径解析（DirectoryResolver → 继承链 is_file），不做请求内 memo。
     */
    private function resolveThemeFileUncached(string $modulePath, WelineTheme $theme): string
    {
        try {
            /** @var \Weline\Theme\Service\ThemeDirectoryResolver $directoryResolver */
            $directoryResolver = ObjectManager::getInstance(\Weline\Theme\Service\ThemeDirectoryResolver::class);
            $resolved = $directoryResolver->resolveThemeTemplatePath($modulePath, $theme);
            // 仅当解析结果与输入不同且文件真实存在时才采用；否则回退到继承链 + buildThemePath
            // （避免 ThemeDirectoryResolver 在部分环境下 is_file 未命中时仍返回原始 Weline_Theme 路径，导致 design 主题布局不生效）
            if ($resolved !== $modulePath && is_file($resolved)) {
                return $resolved;
            }
        } catch (\Throwable $throwable) {
        }

        $visited = [];
        return $this->resolveThemeFileRecursive($modulePath, $theme, $visited);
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
     * 递归解析主题文件路径
     * 
     * @param string $modulePath 模块文件路径
     * @param WelineTheme $theme 当前主题
     * @param array $visited 已访问的主题ID（防止循环引用）
     * @return string 解析后的文件路径
     */
    private function resolveThemeFileRecursive(string $modulePath, WelineTheme $theme, array $visited = []): string
    {
        // 防止循环引用
        $themeId = $theme->getId();
        if ($themeId && in_array($themeId, $visited, true)) {
            return $modulePath;
        }
        if ($themeId) {
            $visited[] = $themeId;
        }

        // 1. 当前主题 design（design 为 themePath/frontend/ 或 themePath/backend/，不含 view/theme）
        $themePathBuilt = $this->buildThemePath($modulePath, $theme->getPath());
        if (is_file($themePathBuilt)) {
            return $themePathBuilt;
        }
        // 兼容：请求 .../homepage/default.phtml 时，若主题只有 .../layouts/homepage.phtml 则使用它
        if (str_ends_with($themePathBuilt, DS . 'default.phtml')) {
            $fallback = dirname($themePathBuilt, 2) . DS . basename(dirname($themePathBuilt)) . '.phtml';
            if (is_file($fallback)) {
                return $fallback;
            }
        }

        // 2. 递归查找父主题（design 继承链）
        $parentId = $theme->getParentId();
        if ($parentId) {
            try {
                /** @var WelineTheme $parentTheme */
                $parentTheme = ObjectManager::make(WelineTheme::class);
                $parentTheme->load($parentId);
                
                if ($parentTheme->getId()) {
                    return $this->resolveThemeFileRecursive($modulePath, $parentTheme, $visited);
                }
            } catch (\Exception $e) {
                // 如果父主题加载失败，继续查找基础模块文件
            }
        }

        // 3. 继承链耗尽后回退到“顶层”：当前文件所属模块的 view/theme
        if (!$parentId) {
            $topLayerPath = $this->getTopLayerPath($modulePath);
            if ($topLayerPath && is_file($topLayerPath)) {
                return $topLayerPath;
            }
        }

        // 4. 如果继承链与顶层都没有找到，返回基础模块文件
        if (\Weline\Theme\Service\ThemeDesignOverlay::overlayOwnsModuleTheme($modulePath)) {
            $overlay = \Weline\Theme\Service\ThemeDesignOverlay::mapAppCodePath($modulePath);

            return $overlay !== '' ? $overlay : $modulePath;
        }
        $overlay = \Weline\Theme\Service\ThemeDesignOverlay::overlayAppCodePath($modulePath);
        if ($overlay !== '' && is_file($overlay)) {
            return $overlay;
        }

        return $modulePath;
    }

    /** The shared component/runtime layer is never a design-theme override. */
    private function isCoreRuntimeAsset(string $modulePath): bool
    {
        $path = rtrim(str_replace(['/', '\\'], DS, $modulePath), DS);
        // A suffix-only check would accidentally reserve a theme.css/theme.js
        // owned by another module.  The canonical Weline_Theme base is the only
        // authority for these four shared runtime assets.
        $moduleBase = rtrim(str_replace(['/', '\\'], DS, dirname(__DIR__)), DS);
        foreach ([
            'frontend' . DS . 'assets' . DS . 'css' . DS . 'theme.css',
            'frontend' . DS . 'assets' . DS . 'js' . DS . 'theme.js',
            'backend' . DS . 'assets' . DS . 'css' . DS . 'theme.css',
            'backend' . DS . 'assets' . DS . 'js' . DS . 'theme.js',
        ] as $reservedPath) {
            if ($path === $moduleBase . DS . 'view' . DS . 'theme' . DS . $reservedPath) {
                return true;
            }
        }

        return false;
    }

    /**
     * 构建模块级主题文件路径（模块自己的 theme 目录）
     * 
     * @param string $modulePath 模块文件路径
     * @return string 模块主题文件路径
     */
    /**
     * 构建主题文件路径
     *
     * design 主题目录结构为 themePath/frontend/ 或 themePath/backend/，不包含 view/theme。
     * 从模块路径中提取 theme 之后的 frontend/... 或 backend/...，拼成 themePath + 该相对路径。
     *
     * @param string $modulePath 模块文件路径（如 .../view/theme/frontend/layouts/homepage/default.phtml）
     * @param string $themePath 主题根路径（如 .../app/design/WeShop/motor/）
     * @return string 主题文件路径（如 .../app/design/WeShop/motor/frontend/layouts/homepage/default.phtml）
     */
    public function buildThemePath(string $modulePath, string $themePath): string
    {
        $ds = DS;
        $normalized = str_replace(['/', '\\'], $ds, $modulePath);

        // Weline_Theme::theme/{area}/... → {design}/{area}/...
        if (preg_match('/^Weline_Theme::theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $modulePath, $matches) === 1
            || preg_match('/^Weline_Theme::theme[\\\\\/](frontend|backend)[\\\\\/](.+)$/i', $normalized, $matches) === 1
        ) {
            return rtrim(str_replace(['/', '\\'], $ds, $themePath), $ds)
                . $ds . $matches[1]
                . $ds . str_replace(['/', '\\'], $ds, $matches[2]);
        }

        $needle = $ds . 'theme' . $ds;
        $pos = strpos($normalized, $needle);
        if ($pos !== false) {
            $afterTheme = substr($normalized, $pos + strlen($needle));
            $themeFilePath = rtrim(str_replace(['/', '\\'], $ds, $themePath), $ds) . $ds . str_replace(['/', '\\'], $ds, $afterTheme);
            return $themeFilePath;
        }
        // 兼容：找不到 theme/ 时按原逻辑替换 app/code
        $themeFilePath = str_replace(APP_CODE_PATH, $themePath, $modulePath);
        if ($themeFilePath === $modulePath) {
            $themeFilePath = str_replace(VENDOR_PATH, $themePath, $modulePath);
        }
        return $themeFilePath;
    }

    /**
     * 判断是否是主题文件（布局或部分文件）
     * 
     * @param string $modulePath 模块文件路径
     * @return bool
     */
    private function isThemeViewPath(string $modulePath): bool
    {
        $path = str_replace(['/', '\\'], DS, $modulePath);
        return str_contains($path, DS . 'view' . DS . 'theme' . DS . 'frontend' . DS) ||
               str_contains($path, DS . 'view' . DS . 'theme' . DS . 'backend' . DS);
    }

    /**
     * 获取“顶层”回退路径：modulePath 所属模块的 view/theme 同相对路径
     * 
     * @param string $modulePath 模块文件路径
     * @return string|null 顶层路径，不可解析时返回 null
     */
    private function getTopLayerPath(string $modulePath): ?string
    {
        $path = str_replace(['/', '\\'], DS, $modulePath);
        if (!$this->isThemeViewPath($path)) {
            return null;
        }

        $themePos = strpos($path, DS . 'view' . DS . 'theme' . DS);
        if ($themePos === false) {
            return null;
        }

        $themeRelativePath = substr($path, $themePos + strlen(DS . 'view' . DS . 'theme' . DS));

        $modules = Env::getInstance()->getModuleList();
        $ownerBasePath = $this->resolveOwnerModuleBasePath($path, $modules);
        if (!$ownerBasePath) {
            return null;
        }

        $helperPath = rtrim($ownerBasePath, DS) . DS . 'view' . DS . 'theme' . DS . $themeRelativePath;
        if (\Weline\Theme\Service\ThemeDesignOverlay::overlayOwnsModuleTheme($helperPath)) {
            $overlay = \Weline\Theme\Service\ThemeDesignOverlay::mapAppCodePath($helperPath);

            return ($overlay !== '' && is_file($overlay)) ? $overlay : null;
        }
        $overlay = \Weline\Theme\Service\ThemeDesignOverlay::overlayAppCodePath($helperPath);
        if ($overlay !== '' && is_file($overlay)) {
            return $overlay;
        }

        return $helperPath;
    }

    /**
     * 解析 modulePath 所属模块 base_path（最长前缀匹配）
     *
     * @param string $modulePath 标准化后的绝对路径
     * @param array $modules Env::getModuleList() 返回结果
     * @return string|null
     */
    private function resolveOwnerModuleBasePath(string $modulePath, array $modules): ?string
    {
        $ownerBasePath = null;
        $ownerLen = 0;
        foreach ($modules as $moduleInfo) {
            $basePath = (string)($moduleInfo['base_path'] ?? '');
            if ($basePath === '') {
                continue;
            }
            $basePath = rtrim(str_replace(['/', '\\'], DS, $basePath), DS);
            $prefix = $basePath . DS;
            if (($modulePath === $basePath || str_starts_with($modulePath, $prefix)) && strlen($basePath) > $ownerLen) {
                $ownerBasePath = $basePath;
                $ownerLen = strlen($basePath);
            }
        }

        return $ownerBasePath;
    }
}
