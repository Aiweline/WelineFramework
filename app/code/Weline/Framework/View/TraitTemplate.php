<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\View;

use Weline\Framework\App\Debug;
use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Exception\Core;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\View\Data\DataInterface;
use Weline\Framework\View\Data\HtmlInterface;

trait TraitTemplate
{
    // 路径映射和物理编译目录必须同时迁移格式，避免映射仍指向旧编译产物。
    // v10：模块 STATICS 主 URL/磁盘根改 Upgrade flat（PublicStaticUrl）；主题 ns 仅服务 theme assets。
    // v11：编译维去掉 currency（货币只影响运行期价格，不进编译产物），避免同模板按币种重复编译。
    // hooks 变更靠编译文件头 compile_id 原地失效覆盖，不再新开目录堆产物。
    private const TEMPLATE_COMPILE_SCOPE_SCHEMA = 'context-env-v12-lang-free-scope';

    /**
     * @DESC          # 读取页头代码
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/14 23:24
     * 参数区：
     * @return HtmlInterface|string
     */
    public function getHeader(): HtmlInterface|string
    {
        return $this->fetchClassObject('header');
    }

    /**
     * @DESC          # 读取页脚代码
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/14 23:26
     * 参数区：
     * @return HtmlInterface|string
     */
    public function getFooter(): HtmlInterface|string
    {
        return $this->fetchClassObject('footer');
    }

    private function fetchClassObject(string $position): HtmlInterface|string
    {
        $is_backend = $this->request->isBackend();
        $cache_key = ($is_backend ? 'backend' : 'frontend') . "_{$position}_object";
        if (PROD && $object = $this->viewCache->get($cache_key)) {
            return $object;
        }
        $eventData = ['position' => $position, 'is_backend' => $is_backend, 'class' => ''];
        $this->eventsManager->dispatch("Framework_View::{$position}", $eventData);
        // Caller bag is SoT after array-payload ref envelope; do not re-read Event stickiness.
        $class = (string)($eventData['class'] ?? '');
        if ($class === '' || !class_exists($class)) {
            return '';
        }
        $object = ObjectManager::getInstance($class);
        if (PROD) {
            $this->viewCache->set($cache_key, $object);
        }
        return $object;
    }

    /**--------------------------资源处理------------------------------*/

    /**
     * 根据模板路径（含 Module:: 或相对路径）解析出模板文件的真实绝对路径。
     * 用于部件扫描等场景，不依赖当前请求的 module，仅根据路径中的模块前缀解析。
     *
     * @param string $templatePath 如 Weline_Theme::theme/frontend/widgets/header/logo/default.phtml
     * @return string 绝对路径，不存在时也返回拼接路径；无法解析时返回空字符串
     */
    public function getTemplateRealPath(string $templatePath): string
    {
        $templatePath = trim($templatePath);
        if ($templatePath === '') {
            return '';
        }
        $fileDir = '';
        try {
            list($fileName, , $view_dir, , ) = $this->processFileSource($templatePath, $fileDir);
        } catch (\Throwable $e) {
            return '';
        }
        $fileName = str_replace('/', DS, $fileName);
        $ext = substr(strrchr($fileName, '.'), 1);
        $tplFile = $view_dir . $fileName;
        if ($ext === '' || $ext === false) {
            $tplFile .= $this->getFileExt();
        }
        return str_replace(['/', '\\'], DS, $tplFile);
    }

    public function processFileSource(string $fileName, string $file_dir): array
    {
        if (is_int(strpos($fileName, '::'))) {
            $pre_module_name = substr($fileName, 0, strpos($fileName, '::'));
            # 到模块配置中获取模块的模板文件路径
            $module_lists = Env::getInstance()->getModuleList();
            if (!isset($module_lists[$pre_module_name])) {
                throw new Exception(__('异常：你指定的模板文件所在的模块不存在！模块：%{1}，所使用的模板：%{2}', [$pre_module_name, $fileName]));
            }
            $fileName = str_replace($pre_module_name . '::', '', $fileName);
            # 替换掉当前模块的视图目录
            $module_base_path = $module_lists[$pre_module_name]['base_path'];
            $view_dir = $module_base_path . Data\DataInterface::dir . DS;
            $template_dir = $module_base_path . Data\DataInterface::dir . DS . Data\DataInterface::dir_type_TEMPLATE . DS;
            if (PROD || \Weline\Framework\Deploy\DeployStagingSession::isActive()) {
                $compile_dir = \Weline\Framework\Deploy\DeployStagingSession::complicateRoot()
                    . \rtrim((string)$module_lists[$pre_module_name]['path'], '/\\') . DS
                    . Data\DataInterface::dir . DS;
            } else {
                $compile_dir = $module_base_path . Data\DataInterface::dir . DS . Data\DataInterface::dir_type_TEMPLATE_COMPILE . DS;
            }
            # 文件目录
            $file_dir = str_replace($pre_module_name . '::', '', $file_dir);
        } else {
            // Empty module_path must never become CWD-relative "view/tpl" (lands under BP).
            $modulePath = rtrim((string)$this->templateSourceModule()[1], '/\\');
            if ($modulePath === '' || !\is_dir($modulePath)) {
                $unscopedBase = \Weline\Framework\Deploy\DeployStagingSession::complicateRoot()
                    . '_unscoped' . DS . Data\DataInterface::dir . DS;
                $view_dir = $unscopedBase;
                $template_dir = $unscopedBase . Data\DataInterface::dir_type_TEMPLATE . DS;
                $compile_dir = $unscopedBase . Data\DataInterface::dir_type_TEMPLATE_COMPILE . DS;
            } else {
                $view_dir = $modulePath . DS . Data\DataInterface::dir . DS;
                $template_dir = $view_dir . Data\DataInterface::view_TEMPLATE_DIR . DS;
                if (PROD || \Weline\Framework\Deploy\DeployStagingSession::isActive()) {
                    $module_path_arr = explode(DS, trim($modulePath, DS));
                    $module = array_pop($module_path_arr);
                    $vendor = array_pop($module_path_arr);
                    $module_path = (($vendor !== null && $vendor !== '') ? $vendor . DS : '')
                        . (($module !== null && $module !== '') ? $module . DS : '');
                    $compile_dir = \Weline\Framework\Deploy\DeployStagingSession::complicateRoot()
                        . ($module_path !== '' ? $module_path : '_unscoped' . DS)
                        . Data\DataInterface::dir . DS;
                } else {
                    $compile_dir = $view_dir . Data\DataInterface::view_TEMPLATE_COMPILE_DIR . DS;
                }
            }
        }
        return [$fileName, $file_dir, $view_dir, $template_dir, $compile_dir];
    }

    /**
     * 视图目录大小写兼容：规范目录是 `view/`，但个别模块的源文件在大写 `View/` 下。
     * macOS 大小写不敏感看不出差异，Linux 上 `view/` 可能是空目录 → 模板不存在。
     * 目标不存在时尝试另一侧大小写，仍不存在则原样返回（保持原错误信息）。
     */
    public function preferExistingViewDirCase(string $path): string
    {
        if ($path === '' || is_file($path)) {
            return $path;
        }
        $variant = str_replace(DS . 'view' . DS, DS . 'View' . DS, $path);
        if ($variant === $path) {
            $variant = str_replace(DS . 'View' . DS, DS . 'view' . DS, $path);
        }

        return ($variant !== $path && is_file($variant)) ? $variant : $path;
    }

    public function processModuleSourceFilePath(string $type, string $source): array
    {
        $t_f = $type . DS . $source;
        $t_f_arr = [];
        if ('/' !== DS) {
            $source = str_replace('/', DS, $source);
        }
        # 如果存在向别的模块调用模板的情况
        if (is_int(strpos($source, "::"))) {
            $t_f_arr = explode("::", $source);
            if (count($t_f_arr) > 1) {
                $t_f_arr[1] = trim($t_f_arr[1], DS);
                if (is_int(strpos($t_f_arr[1], $type))) {
                    $t_f_arr[2] = $t_f_arr[1];
                    $t_f_arr[1] = "::";
                } else {
                    $t_f_arr[2] = $t_f_arr[1];
                    $t_f_arr[1] = "::" . $type . DS;
                }
                $t_f = implode("", $t_f_arr);
            }
        };
        if (empty($t_f_arr)) {
            $mod = $this->templateSourceModule()[0];
            return [$t_f, $mod];
        }
        $mod = array_shift($t_f_arr);
        return [$t_f, $mod];
    }

    public function fetchTagSourceFile(string $type, string $source)
    {
        $source = trim($source);
        $cache_key = $type . '_' . $source . '|' . $this->viewEnvironmentCacheSuffix('tag-source-file', [
            'area_route' => false,
        ]);
        $data = '';
        switch ($type) {
            case DataInterface::dir_type_TEMPLATE:
            case DataInterface::dir_type_THEME:
                if ($t_f = $this->viewCache->get($cache_key)) {
                    $data = $this->fetchHtml($t_f);
                    break;
                }
                list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                $data = $this->fetchHtml($t_f);
                $this->viewCache->set($cache_key, $t_f);
                break;
            case DataInterface::dir_type_STATICS:
                // 静态 URL 不读写缓存；主路径权威 = PublicStaticUrl（Upgrade flat）。
                list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                if ($module_name) {
                    $t_f = str_replace($module_name . '::', '', $t_f);
                } else {
                    $module_name = $this->templateSourceModule()[0] ?? '';
                }
                $t_f = preg_replace('#^statics[/\\\\]+#', '', str_replace('\\', '/', (string)$t_f));
                $t_f = ltrim((string)$t_f, '/');
                $data = $module_name !== ''
                    ? $this->buildModuleStaticPublicUrl($module_name, $t_f)
                    : '';
                break;
            default:
        }
        if ($data) {
            $data = str_replace('\\', '/', $data);
            $data = str_replace('//', '/', $data);
        }
        return $data;
    }

    /**
     * @DESC          # 读取模板标签资源
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/9/13 20:45
     * 参数区：
     *
     * @param string $type
     * @param string $source
     * @param bool $rand_version
     *
     * @return bool|string|void
     * @throws Exception
     */
    public function fetchTagSource(
        string $type,
        string $source,
        bool $rand_version_with_system = true,
        bool $allowPreviewVersion = true,
    ) {
        $source = trim($source);
        $source = trim($source, DS);
        // Do not shard compile/fetch mappings by product area_route. Same-locale
        // PDP crawls otherwise multiply processViewFileCache entries for identical
        // chrome/templates; request-varying HTML must resolve at render time.
        $cache_key = $type . '_' . $source . '|' . $this->viewEnvironmentCacheSuffix('tag-source', [
            'area_route' => false,
        ]);
        $dataIsUrl = false;
        $cachedTemplatePath = null;
        switch ($type) {
            case DataInterface::dir_type_STATICS:
                $dataIsUrl = true;
                list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                if ($module_name) {
                    $modules = Env::getInstance()->getModuleList();
                    if (!isset($modules[$module_name])) {
                        throw new Exception(__('资源不存在：%{1}，模组：%{2}', [$source, $module_name]));
                    }
                    $t_f = str_replace($module_name . '::', '', $t_f);
                } else {
                    $module_name = $this->templateSourceModule()[0] ?? '';
                }
                $t_f = preg_replace('#^statics[/\\\\]+#', '', str_replace('\\', '/', (string)$t_f));
                $t_f = ltrim((string)$t_f, '/');
                if ($module_name === '') {
                    throw new Exception(__('资源不存在：%{1}', [$source]));
                }
                // 主路径 = Upgrade flat（PublicStaticUrl）；禁止主题 ns + view/statics 段。
                $data = $this->buildModuleStaticPublicUrl($module_name, $t_f);
                break;
            case DataInterface::dir_type_THEME:
                // 检查是否是静态资源文件（js/css等），如果是则返回URL，否则返回文件路径
                $isStaticResource = preg_match('/\.(js|css|jpg|jpeg|png|gif|svg|ico|woff|woff2|ttf|eot|otf|pdf|zip)$/i', $source);
                if ($isStaticResource) {
                    $dataIsUrl = true;
                    list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                    $module_name = $module_name !== '' ? $module_name : $this->templateSourceModule()[0];
                    if ($module_name === '') {
                        throw new Exception(__('资源不存在：%{1}', [$source]));
                    }

                    $t_f = str_replace($module_name . '::', '', $t_f);
                    $t_f = preg_replace('#^theme[\\\\/]#', '', str_replace('\\', '/', $t_f));
                    $t_f = ltrim((string)$t_f, '/');
                    [$themeArea, $themeRelativePath] = array_pad(explode('/', $t_f, 2), 2, '');
                    $themeArea = strtolower(trim((string)$themeArea)) === 'backend' ? 'backend' : 'frontend';

                    $data = $this->resolveThemeAssetUrlByEvent($module_name, $themeArea, $themeRelativePath);
                    if ($data === '') {
                        // 回退：无 Theme 模块监听时，使用模块默认静态目录 URL。
                        $data = $this->fetchTagSourceFile(DataInterface::dir_type_STATICS, $module_name . '::' . $themeRelativePath);
                    }
                } else {
                    // 模板文件：返回文件路径
                    $data = $cachedTemplatePath = $this->viewCache->get($cache_key);
                    if (PROD && $data && is_file($data)) {
                        return $data;
                    }
                    list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                    $data = $this->getFetchFile($t_f, $module_name);
                }
                break;
            case DataInterface::dir_type_BASE:
            case DataInterface::dir_type_TEMPLATE:
            case DataInterface::dir_type_BLOCKS:
            default:
                $data = $cachedTemplatePath = $this->viewCache->get($cache_key);
                if (PROD && $data && is_file($data)) {
                    return $data;
                }
                list($t_f, $module_name) = $this->processModuleSourceFilePath($type, $source);
                $data = $this->getFetchFile($t_f, $module_name);
                break;
        }
        if ($dataIsUrl) {
            $data = str_replace('\\', '/', $data);
            $data = (string)preg_replace('#(?<!:)//+#', '/', $data);
        }
        
        # 静态资源版本号处理：只作用于 URL，不能污染 Windows/UNC 模板文件路径。
        # 2026-11-01 用户指定：静态 URL 不再追加 ?v=（预览 Token 除外），
        # 失效交给「按构建号隔离的静态段 + theme:update 重建 + FPC/CDN 清理」。
        if ($dataIsUrl && $rand_version_with_system && ($version = $allowPreviewVersion ? $this->getPreviewStaticResourceVersion() : null)) {
            // 先移除已存在的版本号参数（防止重复添加）
            $data = preg_replace('/[?&]v=[^&]*/', '', (string)$data);
            $data = rtrim((string)$data, '?&');
            $data .= (str_contains($data, '?') ? '&' : '?') . 'v=' . $version;
        }
        
        // 静态资源不缓存带版本号的 URL（版本号需要动态计算）
        // 只缓存基础 URL 可能导致问题，这里选择不缓存静态资源 URL
        // DEV still resolves the source above to detect edits; an unchanged
        // compiled path does not need another shared-cache write for each hook.
        if (!$dataIsUrl && $data !== $cachedTemplatePath) {
            $this->viewCache->set($cache_key, $data);
        }
        return $data;
    }
    
    /**
     * 预览模式下的静态资源版本号（可视化编辑必须看到实时资源）。
     *
     * @return string|null
     */
    private function getPreviewStaticResourceVersion(): ?string
    {
        $previewToken = $this->resolvePreviewTokenByEvent();
        if ($previewToken === '') {
            return null;
        }

        return 'preview_' . substr($previewToken, 0, 8);
    }

    /**
     * 当前请求主题版本的静态戳（scope|themeId|themeVersionId map）。
     * 无 ThemeApplicationContext 时回退只读旧全局键（兼容 CLI/中性编译）。
     *
     * @return string|null
     */
    private function getConfiguredStaticResourceVersion(): ?string
    {
        try {
            $ctx = \Weline\Framework\Runtime\ThemeApplicationContext::current('frontend', 'runtime')
                ?? \Weline\Framework\Runtime\ThemeApplicationContext::current('frontend', 'editor')
                ?? \Weline\Framework\Runtime\ThemeApplicationContext::current('frontend', 'preview')
                ?? \Weline\Framework\Runtime\ThemeApplicationContext::current('backend', 'runtime')
                ?? \Weline\Framework\Runtime\ThemeApplicationContext::current('backend', 'editor');
            if ($ctx instanceof \Weline\Framework\Runtime\ThemeApplicationContext) {
                $scope = trim((string)$ctx->versionOwnerScope);
                if ($scope === '') {
                    $scope = trim((string)$ctx->scopeKey);
                }
                $mapKey = $scope . '|' . max(0, (int)$ctx->themeId) . '|' . max(0, (int)$ctx->themeVersionId);
                $map = Env::getInstance()->getConfig('theme_static_versions', []);
                if (is_array($map)) {
                    $scoped = trim((string)($map[$mapKey] ?? ''));
                    if ($scoped !== '') {
                        return $scoped;
                    }
                }
            }
        } catch (\Throwable) {
            // fall through to legacy
        }

        $staticVersion = Env::getInstance()->getConfig('theme_static_version');
        if (!$staticVersion) {
            $staticVersion = Env::getInstance()->getConfig('theme.static_version');
        }

        return $staticVersion ?: null;
    }

    /**
     * 开发环境使用资源内容指纹，避免固定 URL 在浏览器短缓存期内继续执行旧 UI。
     *
     * 生产环境仍由 theme_static_version / theme.static_version 或发布清单统一控制，不在请求期计算文件哈希。
     *
     * 2026-11-01 用户指定：静态 URL 不再追加 ?v= 后缀，本方法保留但不再参与 URL 拼装
     * （失效交给「按构建号隔离的静态段 + theme:update 重建 + FPC/CDN 清理」）。
     */
    private function getDevelopmentStaticResourceVersion(string $source, string $url): ?string
    {
        $moduleName = '';
        $sourceRelative = '';
        if (str_contains($source, '::')) {
            [$moduleName, $sourceRelative] = array_pad(explode('::', $source, 2), 2, '');
            $moduleName = trim((string)$moduleName);
            $sourceRelative = trim(str_replace('\\', '/', (string)$sourceRelative), '/');
            $sourceRelative = (string)preg_replace('#^theme/#', '', $sourceRelative);
        }
        if ($moduleName === '') {
            $moduleName = $this->templateSourceModule()[0];
        }
        if ($moduleName === '') {
            return null;
        }

        $module = Env::getInstance()->getModuleList()[$moduleName] ?? null;
        $basePath = is_array($module) ? rtrim((string)($module['base_path'] ?? ''), '/\\') : '';
        if ($basePath === '') {
            return null;
        }

        $candidates = [];
        // Prefer Module:: relative source (theme assets live under view/theme/, not /Vendor/Module/ URL).
        if ($sourceRelative !== '' && !str_contains($sourceRelative, '..')) {
            $candidates[] = $basePath . DS . 'view' . DS . 'theme' . DS . str_replace('/', DS, $sourceRelative);
            $candidates[] = $basePath . DS . 'view' . DS . 'statics' . DS . str_replace('/', DS, $sourceRelative);
        }

        $urlPath = (string)(parse_url($url, PHP_URL_PATH) ?: '');
        $moduleUrlPrefix = '/' . str_replace('_', '/', $moduleName) . '/';
        if (str_starts_with($urlPath, $moduleUrlPrefix)) {
            $relativePath = ltrim(substr($urlPath, strlen($moduleUrlPrefix)), '/');
            if ($relativePath !== '' && !str_contains($relativePath, '..')) {
                $candidates[] = $basePath . DS . str_replace('/', DS, $relativePath);
            }
        }

        // Theme gateway always emits /static/{ns}/... (DEV+PROD). Hash published bytes too.
        if (str_starts_with($urlPath, '/static/')) {
            $rest = ltrim(substr($urlPath, strlen('/static/')), '/');
            if ($rest !== '' && !str_contains($rest, '..')) {
                $candidates[] = rtrim((string)BP, '/\\') . DS . 'pub' . DS . 'static' . DS . str_replace('/', DS, $rest);
            }
        }

        $algorithm = in_array('xxh3', hash_algos(), true) ? 'xxh3' : 'sha256';
        foreach ($candidates as $filename) {
            if (!is_file($filename)) {
                continue;
            }
            $fingerprint = hash_file($algorithm, $filename);
            if (!is_string($fingerprint) || $fingerprint === '') {
                continue;
            }

            return 'dev_' . substr($fingerprint, 0, 12);
        }

        return null;
    }

    private function resolveThemeAssetUrlByEvent(string $moduleName, string $area, string $relativePath): string
    {
        $eventData = new DataObject([
            'module_name' => $moduleName,
            'area' => $area,
            'relative_path' => $relativePath,
            'url' => '',
        ]);
        $this->eventsManager->dispatch('Weline_Framework_View::resolve_theme_asset_url', $eventData);
        $url = trim((string)$eventData->getData('url'));
        return $url;
    }

    private function resolvePreviewTokenByEvent(): string
    {
        $eventData = new DataObject([
            'is_preview' => false,
            'preview_token' => '',
        ]);
        $this->eventsManager->dispatch('Weline_Framework_View::resolve_preview_token', $eventData);
        if (!$eventData->getData('is_preview')) {
            return '';
        }
        return trim((string)$eventData->getData('preview_token'));
    }

    /**
     * 获取模板(view/templates)目录下资源的可访问URL（生产环境兼容）。
     * - 支持 module::path 写法；path 相对于 templates/ 目录（如 style/jion-landing/asset/img/banner.png）
     * - DEV：直接将真实路径转为URL（/app/code/...）。
     * - PROD：发布到模块静态目录下（/pub/static/...），并返回对应URL。
     */
    public function fetchTemplateStatic(string $source, bool $rand_version_with_system = true): string
    {
        $source = trim($source);
        if ('/' !== DS) {
            $source = str_replace('/', DS, $source);
        }
        
        // 手动解析 module::path，避免 processModuleSourceFilePath 自动添加 templates/ 前缀
        $module_name = null;
        $rel_path = $source;
        if (strpos($source, '::') !== false) {
            $parts = explode('::', $source, 2);
            $module_name = trim($parts[0]);
            $rel_path = trim($parts[1], DS);
        }
        
        // 移除 rel_path 中可能存在的 templates/ 前缀（避免重复）
        $rel_path = ltrim($rel_path, DS);
        if (strpos($rel_path, 'templates' . DS) === 0) {
            $rel_path = substr($rel_path, strlen('templates' . DS));
        }
        
        // 确保路径以 templates/ 开头
        $rel_path = 'templates' . DS . $rel_path;
        
        // 获取模块路径
        $modules = Env::getInstance()->getModuleList();
        if ($module_name && isset($modules[$module_name]) && $module = $modules[$module_name]) {
            $module_view_dir_path = $module['base_path'] . DataInterface::dir . DS;
        } else {
            $module_name = $this->templateSourceModule()[0];
            $module_view_dir_path = $this->templateSourceModule()[1] . 'view' . DS;
        }
        
        // 构建真实文件路径
        $real_path = rtrim($module_view_dir_path, DS) . DS . $rel_path;

        if (!$this->useProductionStaticPublicUrls()) {
            // 开发环境：直接转URL
            $dir = dirname($real_path);
            $url_base = $this->getUrlPath($dir);
            $url = rtrim($url_base, '/') . '/' . basename($real_path);
            return str_replace('//', '/', str_replace('\\', '/', $url));
        }

        // 生产 / staging：发布到静态目录（staging 时 staticRoot 指向 staging/static）
        $statics_base_dir = $this->getModuleViewDir($module_view_dir_path, DataInterface::view_STATICS_DIR, $module_name);
        $publish_target = rtrim($statics_base_dir, DS) . DS . $rel_path;
        $publish_dir = dirname($publish_target);
        if (!is_dir($publish_dir)) {
            mkdir($publish_dir, 0770, true);
        }
        if (is_file($real_path)) {
            if (!is_file($publish_target) || filemtime($real_path) > @filemtime($publish_target)) {
                @copy($real_path, $publish_target);
            }
        }
        $url = rtrim($this->getUrlPath($publish_dir), '/') . '/' . basename($publish_target);
        // 2026-11-01 用户指定：不再追加随机 ?v=，静态失效交给构建段隔离 + theme:update 重建 + FPC/CDN 清理。
        return str_replace('//', '/', str_replace('\\', '/', $url));
    }

    /**
     * @DESC         |按照类型获取view目录
     *
     * 参数区：
     *
     * @param string $type
     *
     * @return bool
     */
    public function templateStaticExists(string $source): bool
    {
        $source = trim($source);
        if ('/' !== DS) {
            $source = str_replace('/', DS, $source);
        }

        $module_name = null;
        $rel_path = $source;
        if (strpos($source, '::') !== false) {
            $parts = explode('::', $source, 2);
            $module_name = trim($parts[0]);
            $rel_path = trim($parts[1], DS);
        }

        $rel_path = ltrim($rel_path, DS);
        if (strpos($rel_path, 'templates' . DS) === 0) {
            $rel_path = substr($rel_path, strlen('templates' . DS));
        }
        $rel_path = 'templates' . DS . $rel_path;

        $modules = Env::getInstance()->getModuleList();
        if ($module_name && isset($modules[$module_name]) && $module = $modules[$module_name]) {
            $module_view_dir_path = $module['base_path'] . DataInterface::dir . DS;
        } else {
            $module_view_dir_path = $this->templateSourceModule()[1] . 'view' . DS;
        }

        return is_file(rtrim($module_view_dir_path, DS) . DS . $rel_path);
    }

    /**
     * @param string $type
     * @return string
     */
    private function getViewDir(string $type = ''): string
    {
        return $this->getModuleViewDir($this->view_dir, $type, $this->request->getModuleName());
    }

    private function getModuleViewDir(string $module_view_dir_path, string $type, string $module_name)
    {
        if (empty($module_view_dir_path)) {
            return '';
        }
        switch ($type) {
            case DataInterface::dir_type_TEMPLATE:
                $path = $module_view_dir_path . DataInterface::view_TEMPLATE_DIR;
                break;
            case DataInterface::dir_type_TEMPLATE_COMPILE:
                if (PROD || \Weline\Framework\Deploy\DeployStagingSession::isActive()) {
                    $path = str_replace(
                        APP_CODE_PATH,
                        \Weline\Framework\Deploy\DeployStagingSession::complicateRoot(),
                        $module_view_dir_path,
                    ) . DS . DataInterface::view_TEMPLATE_DIR . DS;
                } else {
                    $path = $module_view_dir_path . DataInterface::view_TEMPLATE_COMPILE_DIR;
                }
                break;
            case DataInterface::dir_type_STATICS:
                // prod/staging：磁盘主根 = Upgrade flat pub/static/{Vendor}/{Module}/（与 PublicStaticUrl 同源）。
                // overlay 主题树仍由 deploy:upgrade 发布，但不作模块 STATICS 主解析。
                $useProdStaticLayout = $this->useProductionStaticPublicUrls();
                $cache_key = 'getViewDir' . (defined('BP') ? BP : '') . $module_name . $module_view_dir_path . $type
                    . ($useProdStaticLayout
                        ? 'prod|flat' . (\Weline\Framework\Deploy\DeployStagingSession::isActive() ? '|staging' : '')
                        : 'dev');
                if ($cache_static_dir = $this->viewCache->get($cache_key)) {
                    return $cache_static_dir;
                }
                if ($useProdStaticLayout) {
                    $flatRoot = $this->resolveFlatStaticModuleDiskRoot($module_name);
                    if ($flatRoot !== null) {
                        $path = $flatRoot;
                        $this->viewCache->set($cache_key, $path);
                        break;
                    }
                }
                $path = $module_view_dir_path . DataInterface::view_STATICS_DIR . DS;
                $this->viewCache->set($cache_key, $path);
                break;
            case DataInterface::dir_type_THEME:
                $useProdStaticLayout = $this->useProductionStaticPublicUrls();
                $cache_key = 'getViewDir' . (defined('BP') ? BP : '') . $module_name . $module_view_dir_path . $type
                    . ($useProdStaticLayout
                        ? 'prod|theme:' . $this->resolvePublicThemeNamespace()
                            . (\Weline\Framework\Deploy\DeployStagingSession::isActive() ? '|staging' : '')
                        : 'dev');
                if ($cache_static_dir = $this->viewCache->get($cache_key)) {
                    return $cache_static_dir;
                }
                $path = $module_view_dir_path . 'theme' . DS;
                if ($useProdStaticLayout) {
                    $publicThemePath = str_replace('/', DS, $this->resolvePublicThemeNamespace());
                    $staticBase = rtrim(\Weline\Framework\Deploy\DeployStagingSession::staticRoot(), '/\\')
                        . DS . $publicThemePath . DS;
                    $path = str_replace(APP_CODE_PATH, $staticBase, $path);
                    $path = str_replace(VENDOR_PATH, $staticBase, $path);
                }
                $this->viewCache->set($cache_key, $path);
                break;
            default:
                $path = $module_view_dir_path;

                break;
        }
        $path = $path . DS;
        if (!empty($path) and !is_dir($path)) {
            $normalized = \str_replace(['/', '\\'], DS, $path);
            // 勿用 `/` 作 preg 定界符：字符类内未转义的 `/` 会提前结束模式并触发 Unknown modifier ]。
            $isAbsolute = \preg_match('#^[A-Za-z]:/#', $normalized) === 1
                || \str_starts_with($normalized, '/')
                || \str_starts_with($normalized, '\\');
            $repoViewRoot = \rtrim(\str_replace(['/', '\\'], DS, BP), DS) . DS . DataInterface::dir . DS;
            $underRepoView = \str_starts_with(\rtrim($normalized, DS) . DS, $repoViewRoot);
            // Refuse CWD-relative paths and accidental repository-root view/ mkdir.
            if (!$isAbsolute || $underRepoView) {
                throw new Exception(
                    __('拒绝在不安全路径创建模板目录：%{1}', [$path])
                );
            }
            mkdir($path, 0770, true);
        }

        return $path;
    }

    /**
     * 将主题配置中的源码路径归一化为 pub/static 使用的公开设计主题命名空间。
     *
     * 逻辑权威在 {@see PublicThemeNamespace}：主题设计资源发布目标与 `/static/` URL 前缀必须同源。
     * 模块 view/statics 主路径改走 {@see PublicStaticUrl} / Upgrade flat，不再用本命名空间。
     */
    private function resolvePublicThemeNamespace(): string
    {
        $configuredPath = $this->theme['path']
            ?? Env::get('theme')['path']
            ?? (Env::getInstance()->getTheme()['path'] ?? 'Weline/Theme/view/theme');

        return PublicThemeNamespace::resolve((string)$configuredPath);
    }

    /**
     * Module static public URL（DEV 模块前缀或 PROD Upgrade flat）。
     */
    private function buildModuleStaticPublicUrl(string $moduleName, string $relativeUnderStatics): string
    {
        $rel = ltrim(str_replace('\\', '/', $relativeUnderStatics), '/');
        $rel = (string)preg_replace('#^statics/+#', '', $rel);

        return PublicStaticUrl::fromModuleSource($moduleName . '::' . $rel);
    }

    /**
     * Upgrade flat 磁盘根：{staticRoot}/{Vendor}/{Module}/（statics 内容铺在模块根下）。
     */
    private function resolveFlatStaticModuleDiskRoot(string $moduleName): ?string
    {
        $parts = explode('_', $moduleName, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return rtrim(\Weline\Framework\Deploy\DeployStagingSession::staticRoot(), '/\\')
            . DS . $parts[0] . DS . $parts[1] . DS;
    }

    /**
     * Prod runtime OR Mode\Set staging bake: emit /static/{ns}/... public URLs.
     * Prefer Env deploy + staging over define-once PROD (stale workers / mode:set parent).
     */
    private function useProductionStaticPublicUrls(): bool
    {
        return \Weline\Framework\Deploy\DeployPublicUrlMode::useProduction();
    }

    /**
     * @DESC         |转化静态文件的URL路径（将磁盘路径转为可访问的 URL 路径）
     *
     * 参数区：
     *
     * @param string $real_path 磁盘上的真实路径（可为反斜杠或正斜杠）
     *
     * @return string 以 / 开头的 URL 路径，如 /Aiweline/PlayingInChina/view/statics/...；以下情况返回空字符串：
     *                 - 开发：real_path 不以 APP_CODE_PATH 或 VENDOR_PATH 开头（如 CLI 下常量未正确初始化、路径格式不一致）
     *                 - 生产/staging：real_path 不以 PUB 或 staging/static 开头
     */
    private function getUrlPath(string $real_path): string
    {
        $normalized = str_replace('\\', '/', $real_path);
        $url_path = '';
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $startsWithPath = static function (string $path, string $prefix) use ($isWindows): bool {
            if ($prefix === '') {
                return false;
            }
            return $isWindows
                ? str_starts_with(strtolower($path), strtolower($prefix))
                : str_starts_with($path, $prefix);
        };
        $stripPrefix = static function (string $path, string $prefix) use ($isWindows): string {
            if ($prefix === '') {
                return $path;
            }
            if ($isWindows) {
                return (string)preg_replace('/^' . preg_quote($prefix, '/') . '/i', '', $path, 1);
            }
            return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
        };
        if ($this->useProductionStaticPublicUrls()) {
            $pubPath = defined('PUB') ? str_replace('\\', '/', PUB) : '';
            if ($startsWithPath($normalized, $pubPath)) {
                $url_path = '/' . ltrim($stripPrefix($normalized, $pubPath), '/');
            } elseif (\Weline\Framework\Deploy\DeployStagingSession::isActive()) {
                $stagingStatic = str_replace('\\', '/', rtrim(
                    \Weline\Framework\Deploy\DeployStagingSession::staticRoot(),
                    '/\\',
                ));
                if ($startsWithPath($normalized, $stagingStatic)) {
                    $url_path = '/static/' . ltrim($stripPrefix($normalized, $stagingStatic), '/');
                }
            }
        } else {
            $appCode = str_replace('\\', '/', APP_CODE_PATH);
            $vendorPath = defined('VENDOR_PATH') ? str_replace('\\', '/', VENDOR_PATH) : '';
            if ($startsWithPath($normalized, $appCode)) {
                $url_path = '/' . ltrim($stripPrefix($normalized, $appCode), '/');
            } elseif ($startsWithPath($normalized, $vendorPath)) {
                $url_path = '/' . ltrim($stripPrefix($normalized, $vendorPath), '/');
            }
        }
        return $url_path === '' ? '' : rtrim($url_path, '/') . '/';
    }

    /**
     * @DESC         | 取得对应的文件
     *
     * 参数区：
     *
     * @param string $filename
     *
     * @return array|mixed|string|null
     * @throws Core
     */
    protected function fetchFile(string $filename): mixed
    {
        $forceModuleThemeSource = (bool)$this->getData('__weline_force_module_theme_source');
        $skipCache = $forceModuleThemeSource || (isset($this->request) && $this->request && $this->request->getData('skip_view_file_cache'));
        // 编译固化导航：命中即一次数组查表返回，跳过共享缓存磁盘读与事件派发。
        $manifestCtx = $skipCache ? null : $this->viewManifestScopeContext($filename);
        if ($manifestCtx !== null) {
            $manifestResolved = ViewPathManifest::resolve($filename, $manifestCtx[0], $manifestCtx[1]);
            if ($manifestResolved !== null) {
                return $manifestResolved;
            }
        }
        $cache_key = $filename . '|' . $this->viewEnvironmentCacheSuffix('fetch-file') . '|' . $this->resolveThemeCacheKeyForFetchFile($filename);
        // In a persistent development worker, Template owns a bounded process-local
        // path map. Avoid a shared-memory round trip on every first-time resolution;
        // production keeps the shared cache for cross-worker reuse.
        $useSharedViewFileCache = !$skipCache && (PROD || !(defined('DEV') && DEV && Runtime::isPersistent()));
        if ($useSharedViewFileCache) {
            $cache_filename = $this->viewCache->get($cache_key);
            if ($cache_filename && is_file($cache_filename)) {
                if ($manifestCtx !== null && \is_string($cache_filename)) {
                    ViewPathManifest::record($filename, $cache_filename, $manifestCtx[0], $manifestCtx[1]);
                }
                return $cache_filename;
            }
        }
        /*---------观察者模式 检测文件是否被继承-----------*/
        $fileData = new DataObject(['filename' => $filename, 'type' => 'compile', 'object' => $this]);
        $this->eventsManager->dispatch(
            'Weline_Framework_View::fetch_file',
            $fileData
        );
        $event_filename = $fileData->getData('filename');
        if ($useSharedViewFileCache) {
            $this->viewCache->set($cache_key, $event_filename);
        }
        if ($manifestCtx !== null && \is_string($event_filename)) {
            ViewPathManifest::record($filename, $event_filename, $manifestCtx[0], $manifestCtx[1]);
        }
        return $event_filename;
    }

    /**
     * 导航 manifest 的 scope 上下文：[scopeKey, env]，每请求每 area 只算一次。
     * scopeKey 来自 resolve_theme_cache_suffix 空 filename 派发（无 file: 段）；
     * 预览/显式主题上下文返回 null（不固化、不命中，仍走全链活解析）。
     *
     * @return array{0: string, 1: string}|null
     */
    private function viewManifestScopeContext(string $filename): ?array
    {
        if (!ViewPathManifest::enabled()) {
            return null;
        }
        $area = self::fetchFileArea($filename);
        $memoKey = 'view.nav_manifest.scope.v1|' . $area;
        if (\Weline\Framework\Runtime\RequestContext::isInitialized()
            && \Weline\Framework\Runtime\RequestContext::has($memoKey)
        ) {
            $cached = \Weline\Framework\Runtime\RequestContext::get($memoKey);
            return \is_array($cached) ? $cached : null;
        }
        $result = null;
        try {
            $eventData = new DataObject(['filename' => '', 'area' => $area, 'suffix' => '']);
            $this->eventsManager->dispatch('Weline_Framework_View::resolve_theme_cache_suffix', $eventData);
            $suffix = \trim((string)$eventData->getData('suffix'));
            if ($suffix !== ''
                && !\str_contains($suffix, 'request_theme:')
                && !\str_contains($suffix, 'preview_token:')) {
                $result = [
                    'area:' . $area . '|' . $suffix,
                    $this->viewEnvironmentCacheSuffix('nav-manifest'),
                ];
            }
        } catch (\Throwable) {
            $result = null;
        }
        if (\Weline\Framework\Runtime\RequestContext::isInitialized()) {
            \Weline\Framework\Runtime\RequestContext::set($memoKey, $result ?? '');
        }
        return $result;
    }

    private static function fetchFileArea(string $filename): string
    {
        $norm = \str_replace('\\', '/', \strtolower($filename));

        return (
            \str_contains($norm, '/templates/backend/')
            || \str_contains($norm, '/theme/backend/')
            || \str_contains($norm, '/backend/')
        ) ? 'backend' : 'frontend';
    }

    protected function resolveThemeCacheKeyForFetchFile(string $filename): string
    {
        $area = self::fetchFileArea($filename);
        $baseKey = 'area:' . $area;

        // Request-scoped memo.
        //
        // The dispatch below is the first-call cost driver: the Theme observer
        // resolves the active theme, the explicit request context and the preview
        // token. Measured on a cold worker, one first dispatch cost 45.04 ms while
        // the next cost 0.12 ms (375x) — and the storefront asks this question once
        // per template it fetches, dozens of times per request.
        //
        // The answer depends on (filename, area) plus request-stable theme state, so
        // memoizing per (filename, area) inside one request is safe: theme switches,
        // preview tokens and editor context are all fixed for the life of a request,
        // and RequestContext is reset at every request boundary.
        $memoKey = 'view.theme_cache_suffix.v1|' . $area . '|' . $filename;
        if (\Weline\Framework\Runtime\RequestContext::isInitialized()
            && \Weline\Framework\Runtime\RequestContext::has($memoKey)
        ) {
            return (string)\Weline\Framework\Runtime\RequestContext::get($memoKey, $baseKey);
        }

        // 交由外部模块（如 Theme）通过事件回填主题/预览相关后缀，Framework 自身不感知具体实现。
        $eventData = new DataObject([
            'filename' => $filename,
            'area' => $area,
            'suffix' => '',
        ]);
        $this->eventsManager->dispatch('Weline_Framework_View::resolve_theme_cache_suffix', $eventData);
        $suffix = trim((string)$eventData->getData('suffix'));

        $resolved = $suffix === '' ? $baseKey : ($baseKey . '|' . $suffix);
        if (\Weline\Framework\Runtime\RequestContext::isInitialized()) {
            \Weline\Framework\Runtime\RequestContext::set($memoKey, $resolved);
        }

        return $resolved;
    }

    private function viewEnvironmentCacheSuffix(string $scope, array $dimensions = []): string
    {
        $runtimeRoot = defined('BP') ? (string)BP : (string)(getcwd() ?: '');

        return KeyBuilder::environmentHash([
            'scope' => $scope,
            // 编译身份改读有效环境后，旧共享路径映射不得复用错误目录。
            'compile_scope_schema' => self::TEMPLATE_COMPILE_SCOPE_SCHEMA,
            'runtime_os' => PHP_OS_FAMILY,
            'runtime_root' => str_replace('\\', '/', rtrim($runtimeRoot, '/\\')),
            // w:widget bakes nested <w:hook> HTML at parent compile time; when
            // generated/hooks.php changes, fetch/tpl mappings must miss so chrome
            // (e.g. header account dropdown) re-bakes instead of serving stale menus.
            'hooks_registry' => self::hooksRegistryCompileDigest(),
            // Staging forces /static/ URL semantics while DEV constant is still true.
            'deploy_public_urls' => $this->useProductionStaticPublicUrls() ? 'prod' : 'dev',
        ], $dimensions);
    }

    /**
     * Stable digest of generated/hooks.php + contributor hook sources for
     * template-compile cache keys. Production com may bake include() of hook
     * contributor com paths; contributor mtime/size must invalidate parents.
     *
     * Memoized per process for a given hooks.php identity (mtime:size).
     */
    public static function hooksRegistryCompileDigest(): string
    {
        static $memoId = null;
        static $memoDigest = null;

        $file = BP . 'generated' . DIRECTORY_SEPARATOR . 'hooks.php';
        if (!\is_file($file)) {
            $memoId = null;
            $memoDigest = null;

            return 'missing';
        }

        $fileIdentity = (string)((int)@\filemtime($file)) . ':' . (string)((int)@\filesize($file));
        if ($memoId === $fileIdentity && \is_string($memoDigest)) {
            return $memoDigest;
        }

        $parts = [];
        try {
            $registry = \Weline\Framework\Hook\Config\HookReader::getRegistrySnapshot();
            $hooks = $registry['hooks'] ?? [];
            $modules = \Weline\Framework\App\Env::getInstance()->getModuleList();
            if (\is_array($hooks)) {
                foreach ($hooks as $hookInfo) {
                    if (!\is_array($hookInfo)) {
                        continue;
                    }
                    $implementations = $hookInfo['implementations'] ?? [];
                    if (!\is_array($implementations)) {
                        continue;
                    }
                    foreach ($implementations as $module => $impl) {
                        if (!\is_array($impl)) {
                            continue;
                        }
                        $rel = \ltrim(\str_replace('\\', '/', (string)($impl['file'] ?? '')), '/');
                        if ($rel === '') {
                            continue;
                        }
                        $base = \rtrim(\str_replace('\\', '/', (string)($modules[(string)$module]['base_path'] ?? '')), '/');
                        if ($base === '') {
                            $parts[] = $rel . ':nomodule';
                            continue;
                        }
                        $path = $base . '/view/hooks/' . $rel;
                        if (\is_file($path)) {
                            $parts[] = $rel . ':' . (string)((int)@\filemtime($path)) . ':' . (string)((int)@\filesize($path));
                        } else {
                            $parts[] = $rel . ':missing';
                        }
                    }
                }
            }
        } catch (\Throwable) {
            $parts = [];
        }

        \sort($parts);
        $contrib = $parts === []
            ? 'empty'
            : \substr(\hash('sha256', \implode('|', $parts)), 0, 16);
        $memoId = $fileIdentity;
        $memoDigest = $fileIdentity . '#' . $contrib;

        return $memoDigest;
    }
}
