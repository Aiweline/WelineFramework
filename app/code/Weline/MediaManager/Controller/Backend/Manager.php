<?php

declare(strict_types=1);

namespace Weline\MediaManager\Controller\Backend;


use Weline\Backend\Api\View\BackendThemeConfigInterface;
use Weline\FileManager\Api\FileAssetLibraryInterface;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendController;
use Weline\Framework\App\State;
use Weline\Framework\Ui\FormKey;
use Weline\MediaManager\Service\MediaAssetUploadService;

#[Acl('Weline_MediaManager::file_manager', '媒体管理器', 'image', '选择、上传并管理文件资源', 'Weline_Backend::media_group')]
class Manager extends BackendController
{
    public function __construct(
        private readonly BackendThemeConfigInterface $backendThemeConfig,
        private readonly FileAssetLibraryInterface $fileAssets,
        private readonly FormKey $formKey,
    ) {
    }

    /**
     * 独立媒体管理器页面
     */
    public function index()
    {
        // 独立页必须套 blank 布局，才能注入后台 Worker / Weline.Api；否则 loadStorages 报「尚未就绪」。
        $this->layoutType = 'default.blank';
        $startPath = $this->request->getParam('startPath') ?? $this->request->getParam('path') ?? '';
        $connectorUrl = $this->_url->getBackendUrl('media/backend/connector');
        $this->assign('connector_url', $connectorUrl);
        $this->assign('ai_draw_stream_url', $this->_url->getBackendUrl('media/backend/ai-draw/stream'));
        $this->assign('ai_draw_save_url', $this->_url->getBackendUrl('media/backend/ai-draw/save'));
        $this->assign('ai_draw_config_url', $this->_url->getBackendUrl('media/backend/ai-draw/config'));
        $this->assign('ai_draw_preview_url', $this->_url->getBackendUrl('media/backend/ai-draw/preview'));
        $this->assign('start_path', $startPath);
        $this->assign('is_iframe', '0');
        $this->assign('title', __('媒体管理器'));
        $themeState = $this->resolveIframeThemeState();
        $this->assign('theme_preference', $themeState['preference']);
        $this->assign('theme_mode', $themeState['resolved']);
        $this->assign('locale_code', $this->resolvePickerLocale());
        $this->assign('require_image_usage', '0');
        $this->assignConnectorSecurity();
        $this->assign('media_reference_base', $this->_url->getBackendUrl('weline_filemanager/backend/media-reference'));
        $this->assign('size', (string)MediaAssetUploadService::MAX_ASSET_UPLOAD_BYTES);
        return $this->fetch('manager.phtml');
    }

    /**
     * 嵌入式管理器（iframe 调用）
     * 使用与 index 相同的模板，通过 is_iframe 参数区分模式
     * iframe 模式使用 blank 布局（无侧栏/顶栏，仅内容区）
     */
    public function getIframe()
    {
        $this->layoutType = 'default.blank';
        $this->suppressPageChromeForPicker();
        $params = $this->request->getParams();
        $connectorUrl = $this->_url->getBackendUrl('media/backend/connector');
        $startPath = trim(str_replace('\\', '/', (string)($params['startPath'] ?? $params['path'] ?? '')), '/');
        $pathParam = trim(str_replace('\\', '/', (string)($params['path'] ?? '')), '/');
        $lockRoot = trim(str_replace('\\', '/', (string)($params['lockRoot'] ?? $params['lock_root'] ?? '')), '/');
        $lockEnabled = filter_var($params['lockPath'] ?? $params['lock_path'] ?? false, FILTER_VALIDATE_BOOL);
        // Prefer path when startPath is stale/relative and would sit outside lockRoot
        // (theme file-picker used to set path=websites/… while leaving startPath=banner).
        if ($lockEnabled && $lockRoot !== '' && $pathParam !== '') {
            $pathUnderLock = $pathParam === $lockRoot || str_starts_with($pathParam, $lockRoot . '/');
            $startUnderLock = $startPath === ''
                || $startPath === $lockRoot
                || str_starts_with($startPath, $lockRoot . '/');
            if ($pathUnderLock && !$startUnderLock) {
                $startPath = $pathParam;
            }
        }
        $initialValue = trim((string) ($params['initialValue'] ?? ''));
        if ($initialValue !== '') {
            $firstPath = explode(',', $initialValue)[0];
            $firstPath = trim(str_replace('\\', '/', $firstPath));
            $firstPath = preg_replace('#^/pub/media/#', '', $firstPath);
            if ($firstPath !== '' && $startPath === '') {
                $dir = dirname($firstPath);
                if ($dir !== '.') {
                    $startPath = $dir . '/';
                }
            }
        }
        $this->assign('connector_url', $connectorUrl);
        $this->assign('ai_draw_stream_url', $this->_url->getBackendUrl('media/backend/ai-draw/stream'));
        $this->assign('ai_draw_save_url', $this->_url->getBackendUrl('media/backend/ai-draw/save'));
        $this->assign('ai_draw_config_url', $this->_url->getBackendUrl('media/backend/ai-draw/config'));
        $this->assign('ai_draw_preview_url', $this->_url->getBackendUrl('media/backend/ai-draw/preview'));
        $this->assign('start_path', $startPath);
        $this->assign('initial_value', $initialValue);
        $this->assign('is_iframe', '1');
        $this->assign('target', $params['target'] ?? '');
        $this->assign('multi', $params['multi'] ?? '0');
        // Normalize picker ext through MimeTypes so UI/JS/upload share one allow-list
        // (e.g. StoreMusic audio: m4a must survive into CONFIG.ext, not get silently dropped).
        $rawExt = trim((string)($params['ext'] ?? '*'));
        $normalizedExt = $rawExt === '' || $rawExt === '*'
            ? '*'
            : implode(',', \Weline\MediaManager\Helper\MimeTypes::collectExtensions($rawExt));
        $this->assign('ext', $normalizedExt !== '' ? $normalizedExt : '*');
        $this->assign('size', $params['size'] ?? (string)MediaAssetUploadService::MAX_ASSET_UPLOAD_BYTES);
        $this->assign('lock_path', $params['lockPath'] ?? '0');
        $this->assign('lock_root', $lockRoot);
        $themeState = $this->resolveIframeThemeState();
        $this->assign('theme_preference', $themeState['preference']);
        $this->assign('theme_mode', $themeState['resolved']);
        $this->assign('locale_code', $this->resolvePickerLocale());
        $this->assign('require_image_usage', filter_var(
            $params['usage'] ?? $params['requireImageUsage'] ?? false,
            FILTER_VALIDATE_BOOL,
        ) ? '1' : '0');
        $this->assign('aspect_ratio', trim((string)($params['aspect_ratio'] ?? $params['aspectRatio'] ?? '')));
        $this->assign(
            'aspect_ratio_tolerance',
            trim((string)($params['aspect_ratio_tolerance'] ?? $params['aspectRatioTolerance'] ?? '')),
        );
        $this->assign('recommend_width', trim((string)($params['recommend_width'] ?? $params['recommendWidth'] ?? '')));
        $this->assign('recommend_height', trim((string)($params['recommend_height'] ?? $params['recommendHeight'] ?? '')));
        $this->assign('media_reference_base', $this->_url->getBackendUrl('weline_filemanager/backend/media-reference'));
        $this->assignConnectorSecurity();
        return $this->fetch('manager.phtml');
    }

    private function assignConnectorSecurity(): void
    {
        $this->assign('connector_form_key', $this->formKey->getKey(
            $this->_url->getBackendUrl('media/backend/connector'),
        ));
    }

    /**
     * 选择器内容戳语言。戳写进 file-image usage，语义是「内容将被消费的语言」，
     * 与后台 UI 语言无关——绝不能用 WelineEnv::getLangLocal()（管理员个人语言）兜底：
     * 管理员中文 UI 操作 en_US 站点时会把中文 UI 语言码烙进英文内容。
     * 链：请求参数 → 路径里的 website code（websites/<code>/<store> 选择器锁根）
     * → 当前站点默认语言 → 框架默认语言。
     */
    private function resolvePickerLocale(): string
    {
        $requested = trim((string)$this->request->getParam('locale_code', $this->request->getParam('locale', '')));
        if ($requested !== '' && strcasecmp($requested, 'default') !== 0) {
            try {
                return $this->fileAssets->normalizeLocale($requested);
            } catch (\Throwable) {
            }
        }

        try {
            if (class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                $websiteCode = $this->pickerWebsiteCodeFromPaths();
                if ($websiteCode !== '') {
                    $snapshot = \Weline\Websites\Data\WebsiteData::readSharedSnapshotByCode($websiteCode);
                    $websiteRow = is_array($snapshot['website'] ?? null) ? $snapshot['website'] : [];
                    $websiteId = (int)($websiteRow['website_id'] ?? 0);
                    if ($websiteId > 0) {
                        $fromWebsite = trim(str_replace(
                            '-',
                            '_',
                            (string)(\Weline\Websites\Data\WebsiteData::defaultLanguageForWebsite($websiteId) ?? ''),
                        ));
                        if ($fromWebsite !== '') {
                            return $this->fileAssets->normalizeLocale($fromWebsite);
                        }
                    }
                }
                $fromCurrent = trim(str_replace(
                    '-',
                    '_',
                    (string)(\Weline\Websites\Data\WebsiteData::getDefaultLanguage() ?? ''),
                ));
                if ($fromCurrent !== '') {
                    return $this->fileAssets->normalizeLocale($fromCurrent);
                }
            }
        } catch (\Throwable) {
        }

        try {
            $fromState = trim(str_replace('-', '_', (string)State::resolveWebsiteDefaultLanguage()));
            if ($fromState !== '') {
                return $this->fileAssets->normalizeLocale($fromState);
            }
        } catch (\Throwable) {
        }

        return \Weline\Framework\App\Env::default_LANGUAGE_CODE;
    }

    /**
     * 主题编辑器/站级选择器把媒体锁根写成 websites/<website_code>/<store_code>/…。
     * 从 path/startPath/lockRoot 任一参数解出 website code；非站级路径（banner 等裸目录）返回空。
     */
    private function pickerWebsiteCodeFromPaths(): string
    {
        foreach (['path', 'startPath', 'lockRoot', 'start_path'] as $key) {
            $raw = trim(str_replace('\\', '/', (string)$this->request->getParam($key, '')), '/');
            if ($raw === '' || !str_starts_with($raw, 'websites/')) {
                continue;
            }
            $segments = array_values(array_filter(explode('/', $raw), static fn (string $seg): bool => $seg !== ''));
            $code = (string)($segments[1] ?? '');
            if ($code !== '' && !str_contains($code, '..') && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $code) === 1) {
                return $code;
            }
        }
        return '';
    }

    /**
     * 弹窗/iframe 选择器：隐藏 blank 布局的页面大标题（否则会露出模块名）。
     */
    private function suppressPageChromeForPicker(): void
    {
        $pickerTitle = (string)__('选择媒体');
        // 先写 title，避免后续 assign(meta) 时用模块名回填 controller_title。
        $this->assign('title', $pickerTitle);
        $meta = $this->getTemplate()->getData('meta');
        $meta = is_array($meta) ? $meta : [];
        $meta['showPageHeader'] = false;
        $meta['showMessages'] = false;
        $meta['title'] = $pickerTitle;
        $meta['controller_title'] = $pickerTitle;
        $this->assign('meta', $meta);
        $this->assign('layoutShowPageHeader', false);
        $this->assign('layoutShowMessages', false);
    }

    /** @return array{preference:string,resolved:string} */
    private function resolveIframeThemeState(): array
    {
        try {
            $preference = $this->backendThemeConfig->getOriginThemeConfig('theme-mode-switch');
            $preference = is_string($preference) && in_array($preference, ['system', 'light', 'dark'], true)
                ? $preference
                : 'system';

            return [
                'preference' => $preference,
                'resolved' => $preference === 'dark' ? 'dark' : 'light',
            ];
        } catch (\Throwable) {
            return ['preference' => 'system', 'resolved' => 'light'];
        }
    }
}
