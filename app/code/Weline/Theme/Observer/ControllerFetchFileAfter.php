<?php

declare(strict_types=1);

namespace Weline\Theme\Observer;

use Weline\Framework\App\Env;
use Weline\Framework\Controller\PcController;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\RenderProfileThreshold;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\StorefrontWidgetRuntimeSchedule;
use Weline\Framework\Runtime\TemplateRenderRouteTrace;
use Weline\Framework\View\PreparedContentStore;
use Weline\Framework\View\Template;
use Weline\Theme\Service\StorefrontBlogLayoutHtmlBag;
use Weline\Theme\Service\StorefrontHomepageLayoutHtmlBag;
use Weline\Theme\Service\StorefrontLayoutHtmlFinalizer;

/**
 * Keep layout rendering lifecycle unified for controller template fetch.
 *
 * Flow:
 * 1) render original content template
 * 2) inject backend content by request-scoped key, frontend content by direct HTML
 * 3) render layout template
 * 4) if layout requested wrapper via `$this->setLayout(...)`, continue wrapping
 */
class ControllerFetchFileAfter implements ObserverInterface
{
    private const MAX_LAYOUT_WRAP_DEPTH = 4;

    protected function getTemplateInstance(): Template
    {
        return Template::getInstance();
    }

    public function execute(Event &$event): void
    {
        /** @var DataObject|mixed $eventData */
        $eventData = $event->getData('data');
        if (!$eventData instanceof DataObject) {
            return;
        }

        $layoutType = (string)$eventData->getData('layoutType');
        $contentTemplate = (string)$eventData->getData('contentTemplate');
        $layoutTemplate = (string)($eventData->getData('layoutTemplate') ?: $eventData->getData('fileName'));
        $fileName = (string)$eventData->getData('fileName');
        $layoutOption = (string)($eventData->getData('layoutOption') ?? '');
        if ($layoutType === '' || $contentTemplate === '' || $layoutTemplate === '') {
            return;
        }

        TemplateRenderRouteTrace::armIfRequested();
        TemplateRenderRouteTrace::mark('controller_fetch', 'enter', [
            'layout_type' => $layoutType,
            'content' => $contentTemplate,
            'layout' => $layoutTemplate,
        ]);

        $template = $this->getTemplateInstance();
        $fallbackContent = (string)$eventData->getData('content');

        $memoryProbe = static function (string $phase, mixed $content = null): void {
            if ((string)\getenv('WELINE_DIAG_MEMORY') !== '1') {
                return;
            }
            \error_log('[MemoryProbe] ' . \json_encode([
                'component' => 'ControllerFetchFileAfter',
                'phase' => $phase,
                'content_bytes' => \is_string($content) ? \strlen($content) : null,
                'usage' => \memory_get_usage(true),
                'peak' => \memory_get_peak_usage(true),
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        };
        $memoryProbe('start', $fallbackContent);

        // Policy/terms/guide 等壳控制器直接 fetch 全页 layouts/*.phtml。
        // FetchBefore 仍会把同一路径写成 contentTemplate+layoutTemplate；
        // 若再 wrap，meta.content 会嵌进第二份 <html>/<head>/header。
        if ($this->isSameFrontendLayoutDocument($contentTemplate, $layoutTemplate)) {
            TemplateRenderRouteTrace::mark('controller_fetch', 'layout_document_skip_wrap', [
                'content' => $contentTemplate,
                'layout' => $layoutTemplate,
            ]);
            $this->primeWidgetRuntimeSchedule($template, $layoutTemplate, $contentTemplate);
            $html = $fallbackContent !== ''
                ? $fallbackContent
                : $this->renderContentTemplate($template, $contentTemplate, '');
            if ($html !== '') {
                $eventData->setData('content', $html);
                $eventData->setData('fileName', $layoutTemplate);
                $memoryProbe('layout_document_skip_wrap', $html);
                TemplateRenderRouteTrace::mark('controller_fetch', 'return_skip_wrap');

                return;
            }
        }

        try {
            $this->primeWidgetRuntimeSchedule($template, $layoutTemplate, $contentTemplate);
            // Homepage content is layouts/homepage slots; controller template is unused.
            $skipLayoutOwnedContent = (bool)$eventData->getData('homepage_content_skip')
                || (bool)$eventData->getData('product_content_skip')
                || (bool)$eventData->getData('skipTemplateFetch')
                || $this->isHomepageLayoutContentSkipped($layoutType, $layoutTemplate)
                || $this->isProductDefaultLayoutContentSkipped($layoutType, $layoutTemplate);
            if ($skipLayoutOwnedContent) {
                TemplateRenderRouteTrace::mark('controller_fetch', 'layout_owned_content_skipped', [
                    'content' => $contentTemplate,
                    'layout' => $layoutTemplate,
                    'layout_type' => $layoutType,
                ]);
                $contentHtml = '';
                $memoryProbe('layout_owned_content_skipped', $contentHtml);
            } else {
                TemplateRenderRouteTrace::mark('controller_fetch', 'content_render', ['content' => $contentTemplate]);
                $contentHtml = $this->renderContentTemplate($template, $contentTemplate, $fallbackContent);
                $memoryProbe('after_content_template', $contentHtml);
            }
            $fastAuthHtml = $this->renderFastAccountAuthLayout($template, $layoutTemplate, $contentHtml);
            if ($fastAuthHtml !== null) {
                $eventData->setData('content', $fastAuthHtml);
                $eventData->setData('fileName', $layoutTemplate);
                return;
            }

            /** @var StorefrontHomepageLayoutHtmlBag $homepageLayoutBag */
            $homepageLayoutBag = ObjectManager::getInstance(StorefrontHomepageLayoutHtmlBag::class);
            $homepageBagEligible = $homepageLayoutBag->isEligible($contentTemplate, $layoutTemplate);
            /** @var StorefrontBlogLayoutHtmlBag $blogLayoutBag */
            $blogLayoutBag = ObjectManager::getInstance(StorefrontBlogLayoutHtmlBag::class);
            $blogBagEligible = !$homepageBagEligible
                && $blogLayoutBag->isEligible($contentTemplate, $layoutTemplate);
            if ($homepageBagEligible) {
                $bagHit = $homepageLayoutBag->peekHtml($contentTemplate, $layoutTemplate);
                if (\is_string($bagHit) && $bagHit !== '') {
                    TemplateRenderRouteTrace::mark('controller_fetch', 'homepage_bag_hit', [
                        'content' => $contentTemplate,
                        'layout' => $layoutTemplate,
                    ]);
                    $eventData->setData('content', $bagHit);
                    $eventData->setData('fileName', $layoutTemplate);
                    $this->markStorefrontHtmlPreFinalized();
                    $memoryProbe('homepage_layout_html_bag_hit', $bagHit);
                    try {
                        ObjectManager::getInstance(Request::class)->getResponse()
                            ->setHeader('X-Weline-Homepage-Layout-Bag', 'HIT');
                    } catch (\Throwable) {
                    }

                    return;
                }
                try {
                    ObjectManager::getInstance(Request::class)->getResponse()
                        ->setHeader('X-Weline-Homepage-Layout-Bag', 'MISS');
                } catch (\Throwable) {
                }
            } elseif ($blogBagEligible) {
                $bagHit = $blogLayoutBag->peekHtml($contentTemplate, $layoutTemplate);
                if (\is_string($bagHit) && $bagHit !== '') {
                    TemplateRenderRouteTrace::mark('controller_fetch', 'blog_bag_hit', [
                        'content' => $contentTemplate,
                        'layout' => $layoutTemplate,
                    ]);
                    $eventData->setData('content', $bagHit);
                    $eventData->setData('fileName', $layoutTemplate);
                    $this->markStorefrontHtmlPreFinalized();
                    $memoryProbe('blog_layout_html_bag_hit', $bagHit);
                    try {
                        ObjectManager::getInstance(Request::class)->getResponse()
                            ->setHeader('X-Weline-Blog-Layout-Bag', 'HIT');
                    } catch (\Throwable) {
                    }

                    return;
                }
                try {
                    ObjectManager::getInstance(Request::class)->getResponse()
                        ->setHeader('X-Weline-Blog-Layout-Bag', 'MISS');
                } catch (\Throwable) {
                }
            }

            $this->restoreAccountRenderSnapshot($template, $eventData, $layoutTemplate, $contentTemplate);
            $finalLayoutTemplate = $layoutTemplate;
            if ($homepageBagEligible) {
                $renderedHtml = $homepageLayoutBag->rememberHtml(
                    $contentTemplate,
                    $layoutTemplate,
                    function () use (
                        $template,
                        $layoutTemplate,
                        $contentTemplate,
                        $contentHtml,
                        &$finalLayoutTemplate
                    ): string {
                        [$html, $final] = $this->renderLayoutChain(
                            $template,
                            $layoutTemplate,
                            $contentTemplate,
                            $contentHtml
                        );
                        $finalLayoutTemplate = $final;
                        $html = \is_string($html) ? $html : '';
                        if ($html === '') {
                            return '';
                        }
                        /** @var StorefrontLayoutHtmlFinalizer $finalizer */
                        $finalizer = ObjectManager::getInstance(StorefrontLayoutHtmlFinalizer::class);

                        // Bag payload must be post hard-cut (safety_net complete).
                        return $finalizer->finalizeHardCut($html, 'frontend', [
                            'skip_dev_diagnostics' => true,
                        ]);
                    }
                );
                $this->markStorefrontHtmlPreFinalized();
                try {
                    ObjectManager::getInstance(Request::class)->getResponse()
                        ->setHeader(
                            'X-Weline-Homepage-Layout-Bag',
                            'MISS-FILL;' . \strlen(\is_string($renderedHtml) ? $renderedHtml : '')
                        );
                } catch (\Throwable) {
                }
            } elseif ($blogBagEligible) {
                $renderedHtml = $blogLayoutBag->rememberHtml(
                    $contentTemplate,
                    $layoutTemplate,
                    function () use (
                        $template,
                        $layoutTemplate,
                        $contentTemplate,
                        $contentHtml,
                        &$finalLayoutTemplate
                    ): string {
                        [$html, $final] = $this->renderLayoutChain(
                            $template,
                            $layoutTemplate,
                            $contentTemplate,
                            $contentHtml
                        );
                        $finalLayoutTemplate = $final;
                        $html = \is_string($html) ? $html : '';
                        if ($html === '') {
                            return '';
                        }
                        /** @var StorefrontLayoutHtmlFinalizer $finalizer */
                        $finalizer = ObjectManager::getInstance(StorefrontLayoutHtmlFinalizer::class);

                        // Bag payload must be post hard-cut (safety_net complete).
                        return $finalizer->finalizeHardCut($html, 'frontend', [
                            'skip_dev_diagnostics' => true,
                        ]);
                    }
                );
                $this->markStorefrontHtmlPreFinalized();
                try {
                    ObjectManager::getInstance(Request::class)->getResponse()
                        ->setHeader(
                            'X-Weline-Blog-Layout-Bag',
                            'MISS-FILL;' . \strlen(\is_string($renderedHtml) ? $renderedHtml : '')
                        );
                } catch (\Throwable) {
                }
            } else {
                [$renderedHtml, $finalLayoutTemplate] = $this->renderLayoutChain(
                    $template,
                    $layoutTemplate,
                    $contentTemplate,
                    $contentHtml
                );
            }
            TemplateRenderRouteTrace::mark('controller_fetch', 'layout_chain', [
                'layout' => $finalLayoutTemplate,
                'content' => $contentTemplate,
            ]);
            $memoryProbe('after_layout_chain', $renderedHtml);
            if ($this->isAccountLayoutTemplate($finalLayoutTemplate, $contentTemplate)
                && !$this->htmlHasAccountSidebar($renderedHtml)
                && $this->snapshotHasAccountSidebar($eventData)
            ) {
                $this->restoreAccountRenderSnapshot($template, $eventData, $finalLayoutTemplate, $contentTemplate);
                [$renderedHtml, $finalLayoutTemplate] = $this->renderLayoutChain(
                    $template,
                    $finalLayoutTemplate,
                    $contentTemplate,
                    $contentHtml
                );
                try {
                    ObjectManager::getInstance(Request::class)->getResponse()->setHeader('X-Weline-Account-Sidebar-Restored', '1');
                } catch (\Throwable) {
                }
            }

            $this->logAccountSidebarDebug('controller_fetch_after_final', [
                'layout_template' => $finalLayoutTemplate,
                'content_template' => $contentTemplate,
                'content_len' => \strlen($renderedHtml),
                'has_account_sidebar' => $this->htmlHasAccountSidebar($renderedHtml),
            ]);
            // Single handoff for both the bag path and the direct layout-chain path, so the
            // global regions land even when the storefront HTML never reaches the finalizer.
            $renderedHtml = ObjectManager::getInstance(\Weline\Theme\Region\GlobalRegionHtmlInjector::class)
                ->ensure((string)$renderedHtml, 'frontend');
            $eventData->setData('content', $renderedHtml);
            $eventData->setData('fileName', $finalLayoutTemplate);
            TemplateRenderRouteTrace::mark('controller_fetch', 'return', [
                'layout' => $finalLayoutTemplate,
            ]);
            $memoryProbe('before_return', $renderedHtml);
        } catch (\Throwable $e) {
            $this->reportLayoutWrapFailure(
                $layoutType,
                $layoutOption,
                $contentTemplate,
                $layoutTemplate,
                $fileName,
                $e
            );
            // deploy≠dev 时保留原始 event content；deploy=dev 时由 reportLayoutWrapFailure 重新抛出
        }
    }

    private function reportLayoutWrapFailure(
        string $layoutType,
        string $layoutOption,
        string $contentTemplate,
        string $layoutTemplate,
        string $fileName,
        \Throwable $e
    ): void {
        $uri = '';
        try {
            $request = ObjectManager::getInstance(Request::class);
            $uri = (string)($request->getServer('REQUEST_URI') ?? $request->getUri() ?? '');
            if ($this->shouldEmitLayoutWrapResponseHeaders()) {
                $response = $request->getResponse();
                $response->setHeader('X-Weline-Layout-Wrap-Failed', '1');
                $response->setHeader('X-Weline-Layout-Type', $layoutType);
                if ($layoutOption !== '') {
                    $response->setHeader('X-Weline-Layout-Option', $layoutOption);
                }
                $response->setHeader('X-Weline-Layout-Template', $layoutTemplate);
                $response->setHeader('X-Weline-Content-Template', $contentTemplate);
                $response->setHeader('X-Weline-File-Name', $fileName);
            }
        } catch (\Throwable) {
        }

        try {
            Env::getInstance()->getLogger()?->error('[Theme Layout Wrap Failed]', [
                'uri' => $uri,
                'layoutType' => $layoutType,
                'layoutOption' => $layoutOption,
                'contentTemplate' => $contentTemplate,
                'layoutTemplate' => $layoutTemplate,
                'fileName' => $fileName,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        } catch (\Throwable) {
        }

        if ($this->shouldRethrowLayoutWrapFailure()) {
            throw $e;
        }
    }

    private function shouldRethrowLayoutWrapFailure(): bool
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

    /** deploy=dev 或 dev.theme_layout_wrap_response_headers=true（PHPUnit 永不输出） */
    private function shouldEmitLayoutWrapResponseHeaders(): bool
    {
        if (defined('ENV_TEST') && constant('ENV_TEST')) {
            return false;
        }
        try {
            if (Env::getInstance()->getConfig('dev.theme_layout_wrap_response_headers', false)) {
                return true;
            }
            return (Env::system('deploy') ?? '') === 'dev';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 将控制器 assign 到 Template 根上的变量并入 meta，便于布局层 {{meta.xxx}} 与根变量同源。
     * Only scalars (bool/int/float/string): never copy product/offers/variant bags into meta —
     * WLS Template singleton + layout wrap already hold those on the root; duplicating arrays
     * doubles peak RSS on cold PDP without helping {{meta.showHeader}} chrome contracts.
     */
    private function mergeTemplateRootAssignsIntoMeta(Template $template, array $metaData): array
    {
        $skip = [
            'meta',
            'theme',
            'colors',
            'layout',
            'child_html',
            'content',
            'contentTemplate',
            'layoutTemplate',
            'fileName',
            'contentRenderKey',
            'controller',
            'request',
            'req',
            'session',
            'scope',
            'workspace_state',
            'domain_purchase_state',
            'registrar_accounts',
            'recommended_domain_list',
            'eventsManager',
            'viewCache',
            'taglib',
            'compile_dir',
            'template_dir',
            'statics_dir',
            'view_dir',
            'product',
            'offers',
            'variant_catalog',
            'seo',
            'cart',
            'customer',
        ];
        try {
            $all = $template->getData('');
            if (!is_array($all)) {
                return $metaData;
            }
            foreach ($all as $key => $value) {
                if (!is_string($key) || str_starts_with($key, '__')) {
                    continue;
                }
                if (in_array($key, $skip, true)) {
                    continue;
                }
                if ($value instanceof Request || $value instanceof PcController) {
                    continue;
                }
                if (!\is_bool($value) && !\is_int($value) && !\is_float($value) && !\is_string($value)) {
                    continue;
                }
                $metaData[$key] = $value;
            }
        } catch (\Throwable) {
        }

        return $metaData;
    }

    private function renderContentTemplate(Template $template, string $contentTemplate, string $fallbackContent): string
    {
        return (string)TraceGate::measurePhase(
            \Weline\Theme\Service\ThemeLayoutBudgetPhases::L4_PAGE_BODY,
            function () use ($template, $contentTemplate, $fallbackContent): string {
                if ($fallbackContent !== '') {
                    return $fallbackContent;
                }

                try {
                    $rendered = (string)$template->fetchHtml($contentTemplate);
                    if ($rendered !== '') {
                        return $rendered;
                    }
                } catch (\Throwable) {
                }

                return $fallbackContent;
            },
            ['content_template' => $contentTemplate],
        );
    }

    /**
     * Homepage slot tree owns content; controller content template is never echoed.
     */
    private function isHomepageLayoutContentSkipped(string $layoutType, string $layoutTemplate): bool
    {
        $layoutType = \strtolower(\trim($layoutType));
        if ($layoutType !== 'homepage'
            && !\str_starts_with($layoutType, 'homepage/')
            && !\str_starts_with($layoutType, 'homepage.')
        ) {
            return false;
        }
        $layout = \str_replace('\\', '/', $layoutTemplate);

        return \str_contains($layout, '/layouts/homepage/')
            || \str_ends_with($layout, '/layouts/homepage.phtml')
            || \str_contains($layout, '::theme/frontend/layouts/homepage');
    }

    /**
     * Product default layout embeds product-info; controller content is unused.
     */
    private function isProductDefaultLayoutContentSkipped(string $layoutType, string $layoutTemplate): bool
    {
        $layoutType = \strtolower(\trim($layoutType));
        if ($layoutType !== 'product' && $layoutType !== 'product.default') {
            return false;
        }
        $layout = \str_replace('\\', '/', $layoutTemplate);

        return \str_contains($layout, '/layouts/product/default')
            || \str_ends_with($layout, '/layouts/product.phtml')
            || \str_contains($layout, '::theme/frontend/layouts/product/default');
    }

    private function markStorefrontHtmlPreFinalized(): void
    {
        try {
            if (RequestContext::isInitialized()) {
                RequestContext::set('theme.storefront_html_pre_finalized', true);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 控制器已直接取全页布局文档时（content 与 layout 指向同一 layouts/… 路径），禁止再包一层。
     */
    private function isSameFrontendLayoutDocument(string $contentTemplate, string $layoutTemplate): bool
    {
        $contentKey = $this->normalizeFrontendLayoutDocumentKey($contentTemplate);
        $layoutKey = $this->normalizeFrontendLayoutDocumentKey($layoutTemplate);
        if ($contentKey === '' || $layoutKey === '') {
            return false;
        }

        return $contentKey === $layoutKey;
    }

    /**
     * 仅识别 frontend layouts 文档路径；内容 partial 返回空串以免误跳过包装。
     */
    private function normalizeFrontendLayoutDocumentKey(string $templatePath): string
    {
        $source = \Weline\Theme\Service\LayoutEntity\ThemeLayoutSourceSnapshot::current()?->source($templatePath);
        $templatePath = is_array($source) ? $source['origin'] : $templatePath;
        $path = \str_replace('\\', '/', \trim($templatePath));
        if ($path === '') {
            return '';
        }
        if (\str_contains($path, '::')) {
            $path = (string)\explode('::', $path, 2)[1];
        }
        $path = \ltrim($path, '/');
        $path = \strtolower($path);
        // theme/frontend/layouts/... 或 frontend/layouts/...
        if (\preg_match('#(?:^|/)(?:theme/)?frontend/layouts/.+\.phtml$#', $path) !== 1) {
            return '';
        }

        return (string)preg_replace('#^.*?frontend/layouts/#', '', $path);
    }

    private function renderFastAccountAuthLayout(Template $template, string $layoutTemplate, string $contentHtml): ?string
    {
        $normalizedLayout = \str_replace('\\', '/', $layoutTemplate);
        $isAccountAuthFamily = \str_contains($normalizedLayout, '/layouts/account/auth.phtml')
            || \str_contains($normalizedLayout, '/layouts/account/login/')
            || \str_contains($normalizedLayout, '/layouts/account/register/')
            || \str_contains($normalizedLayout, '/layouts/account/forgot-password/')
            || \str_contains($normalizedLayout, '/layouts/account/set-password/')
            || \str_contains($normalizedLayout, '/layouts/account/social-login/')
            || \str_contains($normalizedLayout, '/layouts/account_auth/default.phtml');
        if (!$isAccountAuthFamily) {
            return null;
        }

        $traceEnabled = TraceGate::isArmed();
        $traceStart = $traceEnabled ? \microtime(true) : 0.0;

        try {
            $meta = $template->getData('meta');
            if (!\is_array($meta)) {
                $meta = [];
            }
            $showHeader = ($meta['showHeader'] ?? true) !== false;
            $showFooter = ($meta['showFooter'] ?? true) !== false;
            // With storefront chrome, fall through to the real auth.phtml layout (Partials).
            if ($showHeader || $showFooter) {
                return null;
            }
            $locale = (string)($template->getData('locale') ?: \Weline\Framework\Env\WelineEnv::getLangLocal() ?: 'zh_Hans_CN');
            $lang = \str_replace('_', '-', $locale);
            $title = (string)($template->getData('title') ?: ($meta['title'] ?? ''));
            if ($title === '') {
                try {
                    if (class_exists(\Weline\Theme\Helper\SiteBrand::class)) {
                        /** @var \Weline\Theme\Helper\SiteBrand $siteBrand */
                        $siteBrand = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Theme\Helper\SiteBrand::class);
                        $title = trim($siteBrand->resolveFrontendSiteName());
                    }
                } catch (\Throwable) {
                }
            }
            if ($title === '') {
                $title = 'Store';
            }
            $description = (string)($meta['description'] ?? '');

            $langEsc = \htmlspecialchars($lang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $localeEsc = \htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $titleEsc = \htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $descriptionHtml = $description !== ''
                ? '    <meta name="description" content="' . \htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . "\n"
                : '';
            $runtimeHeadHtml = $this->buildFastAccountAuthRuntimeHeadHtml($template);

            return <<<HTML
<!DOCTYPE html>
<html lang="{$langEsc}" data-local="{$localeEsc}" data-lang="{$localeEsc}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{$titleEsc}</title>
{$descriptionHtml}    <style data-auth-theme-vars>
        :root {
            --color-primary: #5b4cf5;
            --color-primary-dark: #4436d9;
            --color-primary-border: #493ee0;
            --color-text-primary: #111827;
            --color-text-secondary: #64748b;
            --color-text-tertiary: #94a3b8;
            --color-text-light: #fff;
            --color-bg-primary: #fff;
            --color-bg-secondary: #f8fafc;
            --color-border-default: #d1d5db;
            --color-border-focus: #5b4cf5;
            --color-border-light: #e5e7eb;
            --color-link: #0f62ba;
            --color-link-hover: #4436d9;
            --color-success: #22c55e;
            --color-accent-light: rgba(59, 130, 246, .12);
            --spacing-xs: .25rem;
            --spacing-sm: .5rem;
            --spacing-md: 1rem;
            --spacing-lg: 1.5rem;
            --spacing-xl: 2rem;
            --radius-sm: 6px;
            --radius-md: 8px;
            --radius-lg: 12px;
            --shadow-md: 0 12px 32px rgba(15, 23, 42, .12);
            --font-size-sm: .875rem;
            --font-size-base: 1rem;
            --font-size-xl: 1.5rem;
            --font-size-xxl: 1.875rem;
            --font-weight-semibold: 600;
            --font-weight-bold: 700;
            --auth-input-height: 44px;
            --auth-input-padding-y: .75rem;
            --auth-input-radius: 8px;
            --auth-input-border-width: 2px;
        }
        body.account-auth-layout {
            margin: 0;
            min-height: 100vh;
            background: linear-gradient(135deg, #f8fafc 0%, #eef2f7 100%);
            font-family: "Segoe UI", sans-serif;
            color: var(--color-text-primary);
        }
        .weline-page-wrapper {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
            box-sizing: border-box;
        }
        .weline-main-content,
        .auth-container {
            width: 100%;
        }
    </style>
{$runtimeHeadHtml}
</head>
<body class="account-auth-layout">
    <div class="weline-page-wrapper">
        <div class="weline-main-content">
            <main class="account-auth-content" id="account-auth-content" data-layout="account_auth_content">
                <div class="auth-container">
                    {$contentHtml}
                </div>
            </main>
        </div>
    </div>
</body>
</html>
HTML;
        } finally {
            if ($traceEnabled) {
                TraceGate::recordSpan(
                    'theme::ControllerFetchFileAfter::fastAccountAuthLayout',
                    (\microtime(true) - $traceStart) * 1000,
                    'theme'
                );
            }
        }
    }

    private function buildFastAccountAuthRuntimeHeadHtml(Template $template): string
    {
        $themeAssetVersion = '20260609-auth-api-runtime';
        $modulesConfigUrl = \Weline\Framework\View\PublicStaticUrl::fromDevWebPath(
            '/Weline/Frontend/view/statics/base/weline.modules.js'
        );
        $modulesBaseUrl = \Weline\Framework\View\PublicStaticUrl::fromDevWebPath(
            '/Weline/Frontend/view/statics/js/weline-api'
        );
        $apiWorkerUrl = \Weline\Framework\View\PublicStaticUrl::fromDevWebPath(
            '/Weline/Frontend/view/statics/js/weline-api-worker.js'
        );
        $template = $this->getTemplateInstance();
        $runtimeScriptUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Frontend::js/runtime.js'
        );
        $businessScriptUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Frontend::js/weline-api-business.js'
        );
        $welineScriptUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Frontend::js/weline.js'
        );
        $uiScriptUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Theme::ui/weline-ui.js'
        );
        $foundationCssUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Theme::ui/weline-foundation.css'
        );
        $frontendCssUrl = (string)$template->fetchTagSource(
            \Weline\Framework\View\Data\DataInterface::dir_type_STATICS,
            'Weline_Theme::ui/weline-frontend.css'
        );
        $foundationCssVersion = $this->uiStaticAssetVersion('weline-foundation.css');
        $frontendCssVersion = $this->uiStaticAssetVersion('weline-frontend.css');
        $uiScriptVersion = $this->uiStaticAssetVersion('weline-ui.js');
        // 2026-10-30 载荷优化（marker: ui-min-bundle-v1）：存在预压缩产物时优先引用它。
        // weline-ui.js 原始 181,456B（gzip 约 46KB），esbuild --minify 后 77,716B（−57%），
        // 语义不变；缺失时完全回退原文件，行为与旧版一致。
        // 2026-10-30 回退（marker: ui-min-bundle-v1 已回退）：压缩产物不会随静态发布复制进
        // pub/static（实测 0 份、URL 404），引用它会让 UI kit 完全不加载。此处直接停用压缩分支。
        $uiMinBundle = '';
        if ($uiMinBundle !== '' && \is_file($uiMinBundle) && $uiScriptUrl !== '') {
            $minUrl = \preg_replace('/\.js$/i', '.min.js', $uiScriptUrl);
            if (\is_string($minUrl) && $minUrl !== '') {
                $uiScriptUrl = $minUrl;
                $uiScriptVersion = (string)\filemtime($uiMinBundle);
            }
        }
        $foundationCssHref = $this->appendStaticAssetVersion($foundationCssUrl, $foundationCssVersion);
        $frontendCssHref = $this->appendStaticAssetVersion($frontendCssUrl, $frontendCssVersion);
        $uiScriptHref = $this->appendStaticAssetVersion($uiScriptUrl, $uiScriptVersion);
        $queryBinUrl = $this->resolveFrontendQueryBinUrl();

        $currentLang = $this->envString('user.lang', 'zh_Hans_CN');
        $currentCurrency = $this->envString('user.currency', 'CNY');
        // 默认 locale/currency 必须取“站点真实默认”（站点供数 State），切换器据此
        // 决定省略哪些路径段。禁止回退到框架兜底值（Env locale/currency →
        // zh_Hans_CN/CNY）：站点真实默认非框架默认时，切换器会把 CNY/zh 误判为默认
        // 而省略段，服务端再用真实默认补回，造成“切货币带偏语言 / 切语言带偏货币”。
        $defaultLang = '';
        try {
            $defaultLang = \trim((string)\Weline\Framework\App\State::resolveWebsiteDefaultLanguage());
        } catch (\Throwable) {
            $defaultLang = '';
        }
        if ($defaultLang === '') {
            $defaultLang = $this->envString('website.language', '');
        }
        if ($defaultLang === '') {
            try {
                $defaultLang = (string)(Env::get('locale', Env::get('lang', 'zh_Hans_CN')) ?: 'zh_Hans_CN');
            } catch (\Throwable) {
                $defaultLang = 'zh_Hans_CN';
            }
        }
        $defaultCurrency = '';
        try {
            $defaultCurrency = \strtoupper(\trim((string)\Weline\Framework\App\State::resolveWebsiteDefaultCurrency()));
        } catch (\Throwable) {
            $defaultCurrency = '';
        }
        if ($defaultCurrency === '') {
            $defaultCurrency = $this->envString('website.currency', '');
        }
        if ($defaultCurrency === '') {
            try {
                $defaultCurrency = (string)(Env::get('currency', 'CNY') ?: 'CNY');
            } catch (\Throwable) {
                $defaultCurrency = 'CNY';
            }
        }

        $themeConfigPayload = [
            'env' => [
                'WELINE_ENV' => $isDev ? 'DEV' : 'PROD',
                'DEV' => $isDev,
                'PROD' => !$isDev,
            ],
            'baseUrl' => $this->resolveTemplateBaseUrl($template),
            'modulesConfigUrl' => $modulesConfigUrl,
            'modulesBaseUrl' => $modulesBaseUrl,
            'assetVersion' => $themeAssetVersion,
            'deployVersion' => $this->resolveDeployVersion(),
            'workerBuildId' => $this->resolveWorkerBuildId(),
            'themePublishedVersionId' => $this->resolveThemePublishedVersion()['themePublishedVersionId'],
            'themePublishedVersion' => $this->resolveThemePublishedVersion()['themePublishedVersion'],
            'api' => [
                'workerUrl' => $apiWorkerUrl,
                'endpoint' => $queryBinUrl,
                'queryBinUrl' => $queryBinUrl,
                'locale' => $currentLang,
                'currency' => $currentCurrency,
            ],
            'currentLang' => $currentLang,
            'currentCurrency' => $currentCurrency,
            'defaultLang' => $defaultLang,
            'defaultCurrency' => $defaultCurrency,
            'debug' => $isDev,
            'theme' => [
                'area' => 'frontend',
                'layoutType' => (string)($meta['layoutType'] ?? 'account/login'),
                'layoutOption' => $meta['layoutOption'] ?? 'default',
            ],
        ];

        $configJson = $this->jsonEncodeForScript($themeConfigPayload);
        $runtimeScriptUrlEsc = \htmlspecialchars($runtimeScriptUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $businessScriptUrlEsc = \htmlspecialchars($businessScriptUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $welineScriptUrlEsc = \htmlspecialchars($welineScriptUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $uiScriptUrlEsc = \htmlspecialchars($uiScriptHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $foundationCssUrlEsc = \htmlspecialchars($foundationCssHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $frontendCssUrlEsc = \htmlspecialchars($frontendCssHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
    <script type="application/json" data-weline-runtime-config data-auth-runtime-config>{$configJson}</script>
    <link rel="stylesheet" href="{$foundationCssUrlEsc}">
    <link rel="stylesheet" href="{$frontendCssUrlEsc}">
    <script src="{$runtimeScriptUrlEsc}"></script>
    <script src="{$businessScriptUrlEsc}"></script>
    <script src="{$welineScriptUrlEsc}"></script>
    <!-- 2026-10-29 性能（marker: theme-ui-kit-after-load-v1）：UI kit（weline-ui.js，实测 181KB
         未压缩）延后到 window.load 之后再加载。它是交互组件库（弹窗/菜单/购物车抽屉），首屏渲染
         不需要；模块自身对 document.readyState 有兜底（已就绪会立即 start），延后不会丢失初始化。
         收益：首屏主线程少解析执行 ~181KB，PSI TBT / 主线程工作显著下降。 -->
    <script>
    (function () {
        var u = "{$uiScriptUrlEsc}";
        function loadUiKit() {
            var s = document.createElement('script');
            s.type = 'module';
            s.src = u;
            s.async = true;
            (document.head || document.documentElement).appendChild(s);
        }
        if (document.readyState === 'complete') { loadUiKit(); }
        else { window.addEventListener('load', loadUiKit, { once: true }); }
    })();
    </script>
HTML;
    }

    /**
     * 2026-11-01 用户指定：静态 URL 不再追加 ?v= 版本后缀。
     * 失效改为「静态按构建号隔离 + theme:update 重建 + FPC/CDN 清理」，
     * 版本后缀会让同一份文件每次发布都换 URL，反而把 CDN 命中率打碎。
     */
    private function appendStaticAssetVersion(string $url, string $version): string
    {
        unset($version);

        return $url;
    }

    private function uiStaticAssetVersion(string $relative): string
    {
        $path = BP . 'app/code/Weline/Theme/view/statics/ui/' . \ltrim($relative, '/');

        return \is_file($path) ? (string)\filemtime($path) : '0';
    }

    private function resolveFrontendQueryBinUrl(): string
    {
        return Env::getFrontendQueryBinPath();
    }

    private function resolveTemplateBaseUrl(Template $template): string
    {
        try {
            return (string)$template->getRequest()->getBaseUrl();
        } catch (\Throwable) {
        }

        try {
            return (string)ObjectManager::getInstance(Request::class)->getBaseUrl();
        } catch (\Throwable) {
            return '';
        }
    }

    private function resolveDeployVersion(): string
    {
        $file = VAR_DIR . 'deploy' . DS . 'current.json';
        if (!is_file($file)) {
            return 'dev';
        }
        try {
            $data = json_decode((string)file_get_contents($file), true);
            return is_array($data) && !empty($data['deploy_version']) ? (string)$data['deploy_version'] : 'dev';
        } catch (\Throwable) {
            return 'dev';
        }
    }

    private function resolveWorkerBuildId(): string
    {
        $file = VAR_DIR . 'deploy' . DS . 'current.json';
        if (!is_file($file)) {
            return 'dev';
        }
        try {
            $data = json_decode((string)file_get_contents($file), true);
            return is_array($data) && !empty($data['worker_build_id']) ? (string)$data['worker_build_id'] : 'dev';
        } catch (\Throwable) {
            return 'dev';
        }
    }

    /**
     * @return array{themePublishedVersionId: string, themePublishedVersion: string}
     */
    private function resolveThemePublishedVersion(): array
    {
        // 不能进程级 static 缓存：WLS 下首个请求可能早于 Scope/主题上下文，
        // 会把默认主题 t1 永久粘到后续所有请求（前端 t1 / API t2 世代分裂）。
        try {
            /** @var \Weline\Theme\Service\ThemePublishedVersionRuntimeResolver $resolver */
            $resolver = ObjectManager::getInstance(\Weline\Theme\Service\ThemePublishedVersionRuntimeResolver::class);

            return $resolver->resolve();
        } catch (\Throwable) {
            return [
                'themePublishedVersionId' => '',
                'themePublishedVersion' => '',
            ];
        }
    }

    private function envString(string $key, string $default = ''): string
    {
        try {
            if (\function_exists('w_env')) {
                return (string)(\w_env($key, $default) ?: $default);
            }
        } catch (\Throwable) {
        }

        return $default;
    }

    /**
     * @param mixed $value
     */
    private function jsonEncodeForScript($value): string
    {
        $encoded = \json_encode(
            $value,
            \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_HEX_AMP
                | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_INVALID_UTF8_SUBSTITUTE
        );

        return \is_string($encoded) ? $encoded : 'null';
    }

    /**
     * @return array{0:string,1:string}
     */
    private function renderLayoutChain(
        Template $template,
        string $layoutTemplate,
        string $contentTemplate,
        string $contentHtml
    ): array {
        $traceEnabled = TraceGate::isArmed();
        $traceName = 'theme::ControllerFetchFileAfter::renderLayoutChain';
        $traceStart = $traceEnabled ? microtime(true) : 0.0;
        if ($traceEnabled) {
            TraceGate::pushCurrentParent($traceName);
        }

        $currentLayoutTemplate = $layoutTemplate;
        $currentContentTemplate = $contentTemplate;
        $currentContentHtml = $contentHtml;
        $renderedHtml = $contentHtml;
        $layoutProfiles = [];

        try {
            for ($depth = 0; $depth < self::MAX_LAYOUT_WRAP_DEPTH; $depth++) {
                $layoutDepthStart = \microtime(true);
                $contentRenderKey = $this->primeTemplateData(
                    $template,
                    $currentLayoutTemplate,
                    $currentContentTemplate,
                    $currentContentHtml
                );

                // Clear previous layout directive before rendering.
                $template->setData('layout', null);
                // N3 / F2：布局 fetch 前页级 WidgetRuntimeSchedule（asset prefetchPolicy 一次 MGET）。
                $this->primeWidgetRuntimeSchedule(
                    $template,
                    $currentLayoutTemplate,
                    $currentContentTemplate
                );
                $layoutFetchSpan = 'theme::ControllerFetchFileAfter::layoutFetch::'
                    . $this->traceTemplateLabel($currentLayoutTemplate)
                    . "::depth_{$depth}";
                $layoutFetchStart = $traceEnabled ? microtime(true) : 0.0;
                if ($traceEnabled) {
                    TraceGate::pushCurrentParent($layoutFetchSpan);
                }
                $layoutFetchWallStart = \microtime(true);
                try {
                    $renderedHtml = (string)$template->fetchHtml(
                        $currentLayoutTemplate,
                        $this->buildLayoutFetchData($currentLayoutTemplate, $currentContentHtml, $contentRenderKey)
                    );
                    $layoutProfiles[] = [
                        'depth' => $depth,
                        'layout' => $currentLayoutTemplate,
                        'content' => $currentContentTemplate,
                        'fetch_ms' => \round((\microtime(true) - $layoutFetchWallStart) * 1000, 2),
                        'total_ms' => \round((\microtime(true) - $layoutDepthStart) * 1000, 2),
                        'bytes' => \strlen($renderedHtml),
                    ];
                    if ($this->isAccountLayoutTemplate($currentLayoutTemplate, $currentContentTemplate)) {
                        $meta = $template->getData('meta');
                        $metaSidebar = \is_array($meta) ? ($meta['sidebar'] ?? null) : null;
                        $rootSidebar = $template->getData('sidebar');
                        $hasAccountSidebar = $this->htmlHasAccountSidebar($renderedHtml);
                        TraceGate::recordSpan(
                            'theme::accountLayout::afterFetch',
                            0.0,
                            'theme',
                            $layoutFetchSpan,
                            [
                                'rendered_len' => \strlen($renderedHtml),
                                'has_account_sidebar' => $hasAccountSidebar,
                                'meta_sidebar_len' => \is_string($metaSidebar) ? \strlen(\trim($metaSidebar)) : 0,
                                'root_sidebar_len' => \is_string($rootSidebar) ? \strlen(\trim($rootSidebar)) : 0,
                                'template_id' => \spl_object_id($template),
                            ]
                        );
                        if (!$hasAccountSidebar && \function_exists('w_log_warning')) {
                            \w_log_warning('[AccountSidebar] account layout rendered without sidebar', [
                                'uri' => $this->currentUri(),
                                'layout_template' => $currentLayoutTemplate,
                                'content_template' => $currentContentTemplate,
                                'rendered_len' => \strlen($renderedHtml),
                                'meta_sidebar_len' => \is_string($metaSidebar) ? \strlen(\trim($metaSidebar)) : 0,
                                'root_sidebar_len' => \is_string($rootSidebar) ? \strlen(\trim($rootSidebar)) : 0,
                                'meta_keys' => \is_array($meta) ? \array_keys($meta) : [],
                                'template_id' => \spl_object_id($template),
                            ], 'account_sidebar');
                        }
                        $this->logAccountSidebarDebug('layout_after_fetch', [
                            'layout_template' => $currentLayoutTemplate,
                            'content_template' => $currentContentTemplate,
                            'rendered_len' => \strlen($renderedHtml),
                            'has_account_sidebar' => $hasAccountSidebar,
                            'meta_sidebar_len' => \is_string($metaSidebar) ? \strlen(\trim($metaSidebar)) : 0,
                            'root_sidebar_len' => \is_string($rootSidebar) ? \strlen(\trim($rootSidebar)) : 0,
                            'template_id' => \spl_object_id($template),
                        ]);
                    }
                } finally {
                    if ($traceEnabled) {
                        TraceGate::popCurrentParent();
                        TraceGate::recordSpan(
                            $layoutFetchSpan,
                            (microtime(true) - $layoutFetchStart) * 1000,
                            'theme'
                        );
                    }
                }

                $nextLayout = trim((string)$template->getData('layout'));
                if ($nextLayout === '') {
                    $this->logLayoutProfiles($layoutProfiles, $contentTemplate, $renderedHtml);
                    return [$renderedHtml, $currentLayoutTemplate];
                }

                $nextLayoutTemplate = $this->resolveNextLayoutTemplate($currentLayoutTemplate, $nextLayout);
                if ($nextLayoutTemplate === '' || $nextLayoutTemplate === $currentLayoutTemplate) {
                    $this->logLayoutProfiles($layoutProfiles, $contentTemplate, $renderedHtml);
                    return [$renderedHtml, $currentLayoutTemplate];
                }

                // Next wrapper uses current layout output as its content.
                $currentContentTemplate = $currentLayoutTemplate;
                $currentContentHtml = $renderedHtml;
                $currentLayoutTemplate = $nextLayoutTemplate;
            }

            $this->logLayoutProfiles($layoutProfiles, $contentTemplate, $renderedHtml);
            return [$renderedHtml, $currentLayoutTemplate];
        } finally {
            if ($traceEnabled) {
                TraceGate::popCurrentParent();
                TraceGate::recordSpan(
                    $traceName,
                    (microtime(true) - $traceStart) * 1000,
                    'theme'
                );
            }
        }
    }

    /**
     * N3 / F2：布局渲染前页级 StorefrontWidgetRuntimeSchedule（asset prefetchPolicy）。
     * Fail-open：编排失败不阻断布局。
     */
    private function primeWidgetRuntimeSchedule(Template $template, string ...$templateRefs): void
    {
        try {
            $schedule = ObjectManager::getInstance(StorefrontWidgetRuntimeSchedule::class);
            if ($schedule instanceof StorefrontWidgetRuntimeSchedule) {
                $schedule->primeBeforeLayoutFetch($template, ...$templateRefs);
            }
        } catch (\Throwable) {
            // Fail-open: inline render still works without page-level prime.
        }
    }

    /**
     * @param array<int, array<string, mixed>> $layoutProfiles
     */
    private function logLayoutProfiles(array $layoutProfiles, string $contentTemplate, string $renderedHtml): void
    {
        if ($layoutProfiles === []) {
            return;
        }

        $totalMs = 0.0;
        foreach ($layoutProfiles as $profile) {
            $totalMs += (float)($profile['total_ms'] ?? 0);
        }

        $uri = $this->currentUri();
        if (
            !RenderProfileThreshold::isSlowEnough($totalMs)
            && !\str_contains($uri, 'customer/account')
            && !\str_contains($contentTemplate, 'account')
        ) {
            return;
        }

        \error_log('[LayoutPerf] chain ' . \json_encode([
            'uri' => $uri,
            'content_template' => $contentTemplate,
            'total_ms' => \round($totalMs, 2),
            'bytes' => \strlen($renderedHtml),
            'layouts' => $layoutProfiles,
        ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    private function primeTemplateData(
        Template $template,
        string $layoutTemplate,
        string $contentTemplate,
        string $contentHtml
    ): string
    {
        $isBackendLayout = $this->isBackendLayoutTemplate($layoutTemplate);
        $contentRenderKey = $isBackendLayout ? PreparedContentStore::put($contentHtml) : '';

        $metaData = $template->getData('meta');
        if (!is_array($metaData)) {
            $metaData = [];
        }
        $metaData['contentTemplate'] = $contentTemplate;
        $isEditorPreviewTemplate = (bool)$template->getData('editor_mode');
        $layoutType = strtolower(trim((string)($template->getData('layoutType') ?? '')));
        // Homepage (and any layout with nested homepage-* slots) must not echo meta.content
        // in place of the slot tree. WLS workers can leak prior-request content into meta;
        // unused controller content must not suppress hero/featured/videos.
        $forbidMetaContentDump = $isEditorPreviewTemplate
            || $layoutType === 'homepage'
            || str_starts_with($layoutType, 'homepage/')
            || str_starts_with($layoutType, 'homepage.');
        // Editor must keep nested w:slot shells; never preserve prebuilt meta.content dumps.
        $preserveAssignedContentMeta = !$forbidMetaContentDump && array_key_exists('content', $metaData);
        if ($contentRenderKey !== '' || $forbidMetaContentDump) {
            unset($metaData['content']);
            if ($contentRenderKey !== '') {
                $metaData['contentRenderKey'] = $contentRenderKey;
            } else {
                unset($metaData['contentRenderKey']);
            }
        } else {
            unset($metaData['contentRenderKey']);
            if (!$preserveAssignedContentMeta) {
                $metaData['content'] = $contentHtml;
            }
        }
        $metaData = $this->mergeTemplateRootAssignsIntoMeta($template, $metaData);
        $metaData = $this->ensureAccountSidebarMeta($template, $layoutTemplate, $contentTemplate, $metaData, $contentHtml);
        $template->setData('meta', $metaData);

        $childHtml = $template->getData('child_html');
        if (!is_array($childHtml)) {
            $childHtml = [];
        }
        if ($contentRenderKey !== '') {
            unset($childHtml['content']);
            $childHtml['contentRenderKey'] = $contentRenderKey;
        } else {
            unset($childHtml['contentRenderKey']);
            $childHtml['content'] = $contentHtml;
        }
        $template->setData('child_html', $childHtml);

        if ($contentRenderKey !== '') {
            $template->setData('content', null);
            $template->setData('contentRenderKey', $contentRenderKey);
        } else {
            $template->setData('content', $contentHtml);
            $template->setData('contentRenderKey', null);
        }
        $effectiveContentTemplate = trim((string)($metaData['contentTemplate'] ?? $contentTemplate));
        $template->setData(
            'contentTemplate',
            $effectiveContentTemplate !== '' ? $effectiveContentTemplate : $contentTemplate
        );

        return $contentRenderKey;
    }

    private function ensureAccountSidebarMeta(
        Template $template,
        string $layoutTemplate,
        string $contentTemplate,
        array $metaData,
        string $contentHtml
    ): array {
        if (!$this->isAccountLayoutTemplate($layoutTemplate, $contentTemplate)) {
            return $metaData;
        }

        $metaSidebar = $metaData['sidebar'] ?? null;
        $metaSidebarLength = \is_string($metaSidebar) ? \strlen(\trim($metaSidebar)) : 0;
        $rootSidebar = $template->getData('sidebar');
        $rootSidebarLength = \is_string($rootSidebar) ? \strlen(\trim($rootSidebar)) : 0;
        if ($metaSidebarLength === 0 && $rootSidebarLength > 0) {
            $metaData['sidebar'] = $rootSidebar;
            $metaSidebarLength = $rootSidebarLength;
        }

        TraceGate::recordSpan('theme::accountLayout::primeSidebar', 0.0, 'theme', null, [
            'meta_sidebar_len' => $metaSidebarLength,
            'root_sidebar_len' => $rootSidebarLength,
            'content_len' => \strlen($contentHtml),
            'template_id' => \spl_object_id($template),
        ]);
        $this->logAccountSidebarDebug('prime_sidebar', [
            'layout_template' => $layoutTemplate,
            'content_template' => $contentTemplate,
            'meta_sidebar_len' => $metaSidebarLength,
            'root_sidebar_len' => $rootSidebarLength,
            'content_len' => \strlen($contentHtml),
            'template_id' => \spl_object_id($template),
            'meta_keys' => \array_keys($metaData),
        ]);

        if ($metaSidebarLength === 0 && \function_exists('w_log_warning')) {
            try {
                $request = ObjectManager::getInstance(Request::class);
                \w_log_warning('[AccountSidebar] layout meta sidebar missing before render', [
                    'uri' => (string)($request->getServer('REQUEST_URI') ?? $request->getUri() ?? ''),
                    'lang' => \Weline\Framework\Env\WelineEnv::getLang(),
                    'layout_template' => $layoutTemplate,
                    'content_template' => $contentTemplate,
                    'template_id' => \spl_object_id($template),
                    'root_sidebar_len' => $rootSidebarLength,
                    'meta_keys' => \array_keys($metaData),
                ], 'account_sidebar');
            } catch (\Throwable) {
            }
        }

        return $metaData;
    }

    private function restoreAccountRenderSnapshot(
        Template $template,
        DataObject $eventData,
        string $layoutTemplate,
        string $contentTemplate
    ): void {
        if (!$this->isAccountLayoutTemplate($layoutTemplate, $contentTemplate)) {
            return;
        }

        $snapshot = $eventData->getData('templateSnapshot');
        if (!\is_array($snapshot) || $snapshot === []) {
            return;
        }

        $meta = $template->getData('meta');
        if (!\is_array($meta)) {
            $meta = [];
        }

        $rootSidebar = $template->getData('sidebar');
        $rootSidebarLength = \is_string($rootSidebar) ? \strlen(\trim($rootSidebar)) : 0;
        $metaSidebar = $meta['sidebar'] ?? null;
        $metaSidebarLength = \is_string($metaSidebar) ? \strlen(\trim($metaSidebar)) : 0;
        $snapshotSidebar = $snapshot['sidebar'] ?? ($snapshot['meta_sidebar'] ?? null);
        if (\is_string($snapshotSidebar) && \trim($snapshotSidebar) !== '' && ($rootSidebarLength === 0 || $metaSidebarLength === 0)) {
            if ($rootSidebarLength === 0) {
                $template->setData('sidebar', $snapshotSidebar);
            }
            if ($metaSidebarLength === 0) {
                $meta['sidebar'] = $snapshotSidebar;
            }
        }

        if (isset($snapshot['meta']) && \is_array($snapshot['meta'])) {
            foreach (['showHeader', 'showFooter', 'sidebarCollapsed'] as $key) {
                if (!\array_key_exists($key, $meta) && \array_key_exists($key, $snapshot['meta'])) {
                    $meta[$key] = $snapshot['meta'][$key];
                }
            }
        }

        $title = \trim((string)($meta['title'] ?? ''));
        $snapshotTitle = (string)($snapshot['meta_title'] ?? ($snapshot['title'] ?? ''));
        if ($title === '' && \trim($snapshotTitle) !== '') {
            $meta['title'] = $snapshotTitle;
        }

        $template->setData('meta', $meta);
    }

    private function snapshotHasAccountSidebar(DataObject $eventData): bool
    {
        $snapshot = $eventData->getData('templateSnapshot');
        if (!\is_array($snapshot)) {
            return false;
        }

        foreach (['sidebar', 'meta_sidebar'] as $key) {
            $value = $snapshot[$key] ?? null;
            if (\is_string($value) && \trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function isAccountLayoutTemplate(string $layoutTemplate, string $contentTemplate = ''): bool
    {
        $normalized = \str_replace('\\', '/', $layoutTemplate);
        $normalizedContent = \str_replace('\\', '/', $contentTemplate);
        return \str_contains($normalized, 'Weline_Theme::theme/frontend/layouts/account/')
            || \str_contains($normalized, '/Weline/Theme/view/theme/frontend/layouts/account/')
            || \str_contains($normalizedContent, '::templates/frontend/account/')
            || \str_contains($normalizedContent, '/view/templates/frontend/account/');
    }

    private function htmlHasAccountSidebar(string $html): bool
    {
        return \str_contains($html, 'class="account-sidebar')
            || \str_contains($html, "class='account-sidebar");
    }

    private function currentUri(): string
    {
        try {
            $request = ObjectManager::getInstance(Request::class);
            return (string)($request->getServer('REQUEST_URI') ?? $request->getUri() ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    private function shouldDebugAccountSidebar(): bool
    {
        try {
            $request = ObjectManager::getInstance(Request::class);
            return (string)$request->getGet('debug_sidebar', '') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Debug-only trace for WLS account sidebar disappearance. Enabled with
     * `debug_sidebar=1` so normal requests do not get noisy logs.
     */
    private function logAccountSidebarDebug(string $stage, array $context = []): void
    {
        if (!$this->shouldDebugAccountSidebar()) {
            return;
        }

        try {
            $request = ObjectManager::getInstance(Request::class);
            $context += [
                'request_id' => (string)(\Weline\Framework\Runtime\RequestContext::getId() ?? ''),
                'uri' => (string)($request->getServer('REQUEST_URI') ?? $request->getUri() ?? ''),
                'lang' => (string)\Weline\Framework\Env\WelineEnv::getLang(),
                'lang_local' => (string)\Weline\Framework\Env\WelineEnv::getLangLocal(),
                'currency' => (string)\Weline\Framework\Env\WelineEnv::getCurrency(),
            ];
        } catch (\Throwable) {
        }

        \error_log('[AccountSidebarTrace] ' . $stage . ' ' . (\json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'));
    }

    private function buildLayoutFetchData(string $layoutTemplate, string $contentHtml, string $contentRenderKey): array
    {
        $template = $this->getTemplateInstance();
        $editorFlags = [
            'editor_mode' => $template->getData('editor_mode'),
        ];

        if ($this->isBackendLayoutTemplate($layoutTemplate)) {
            return \array_merge($editorFlags, [
                'contentRenderKey' => $contentRenderKey,
                // Keep rendered body as resolveLayoutContent fallback when the
                // PreparedContentStore key is missing mid-layout (blank main).
                'content' => $contentHtml,
            ]);
        }

        return \array_merge($editorFlags, [
            'content' => $contentHtml,
        ]);
    }

    private function isBackendLayoutTemplate(string $layoutTemplate): bool
    {
        return $this->detectAreaFromTemplatePath($layoutTemplate) === 'backend';
    }

    /**
     * 布局链内下一层必须使用 Weline_Theme::theme/{area}/... 模块路径。
     * 裸路径 theme/... 会被 Template::convertFetchFileName 解析到「当前请求模块/view/」，导致 Customer 等控制器下错解析、外层 base 等与主题不一致。
     */
    private function toWelineThemeLayoutModulePath(string $area, string $pathUnderArea): string
    {
        $pathUnderArea = str_replace('\\', '/', trim($pathUnderArea, '/'));

        return 'Weline_Theme::theme/' . $area . '/' . $pathUnderArea;
    }

    private function resolveNextLayoutTemplate(string $currentLayoutTemplate, string $layoutSpec): string
    {
        $layoutSpec = trim($layoutSpec);
        if ($layoutSpec === '') {
            return '';
        }

        if (str_contains($layoutSpec, '::')) {
            return $layoutSpec;
        }

        $layoutSpec = str_replace('\\', '/', $layoutSpec);
        if (str_starts_with($layoutSpec, 'theme/')) {
            $relative = str_ends_with($layoutSpec, '.phtml') ? $layoutSpec : ($layoutSpec . '.phtml');

            return 'Weline_Theme::' . $relative;
        }

        $area = $this->detectAreaFromTemplatePath($currentLayoutTemplate);
        $layoutSpec = trim($layoutSpec, '/');

        if (str_ends_with($layoutSpec, '.phtml')) {
            if (str_starts_with($layoutSpec, 'layouts/')) {
                return $this->toWelineThemeLayoutModulePath($area, $layoutSpec);
            }

            return $this->toWelineThemeLayoutModulePath($area, 'layouts/' . $layoutSpec);
        }

        if (!str_contains($layoutSpec, '.')) {
            if ($layoutSpec === 'base') {
                return $this->toWelineThemeLayoutModulePath($area, 'layouts/base.phtml');
            }

            return $this->toWelineThemeLayoutModulePath($area, 'layouts/' . $layoutSpec . '/default.phtml');
        }

        return $this->toWelineThemeLayoutModulePath($area, 'layouts/' . str_replace('.', '/', $layoutSpec) . '.phtml');
    }

    private function detectAreaFromTemplatePath(string $templatePath): string
    {
        $normalizedPath = str_replace('\\', '/', strtolower($templatePath));
        if (str_contains($normalizedPath, '/theme/backend/layouts/')
            || str_contains($normalizedPath, 'theme/backend/layouts/')) {
            return 'backend';
        }

        return 'frontend';
    }


    private function traceTemplateLabel(string $templatePath): string
    {
        $normalizedPath = str_replace('\\', '/', $templatePath);
        if (str_contains($normalizedPath, '::')) {
            [$module, $path] = explode('::', $normalizedPath, 2);
            return $module . '::' . basename($path);
        }

        return basename($normalizedPath);
    }
}
