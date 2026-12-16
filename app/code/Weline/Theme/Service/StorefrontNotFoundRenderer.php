<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\State;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Context;
use Weline\Framework\Http\ErrorPageRenderer;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\StaticErrorPagePublisher;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\Framework\View\Template;
use Weline\Theme\Model\ThemeLayout;
use Weline\Theme\Model\ThemeVirtualLayout;
use Weline\Theme\Service\LayoutEntity\StorefrontFloatLayerHost;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\SlotBoundaryMarkers;
use Weline\Websites\Model\Website;
use Weline\Websites\Service\ScopeResolver;
use Weline\Websites\Service\ThemeApplicationContextProducer;

/**
 * Renders the storefront 404 page from the theme `not_found` layout.
 *
 * This is the render half of the retired StorefrontNotFoundStaticGenerator:
 * it keeps the proven theme-aware render pipeline (ThemeApplicationContext +
 * Template::fetchHtml design inheritance + slot rendering + float-layer host)
 * but no longer writes pub/errors snapshots. Callers cache the HTML into the
 * per-language special FPC store (Framework\Http\Fpc\StorefrontNotFoundFpcStore).
 *
 * Rendering is isolated in a cloned Context and renders the anonymous shell
 * (header auth state is client-side), so a per-language cached page is safe to
 * serve to every visitor.
 */
final class StorefrontNotFoundRenderer
{
    private const LAYOUT_TYPE = 'not_found';
    private const LAYOUT_OPTION = 'default';
    private const PAGE_TYPE = 'not_found';
    private const RECOMMENDATION_SLOT = 'not-found-recommendations';

    /** @var array<int, true> */
    private static array $injectionSeeded = [];

    public function __construct(
        private readonly ThemeContextService $themeContext,
        private readonly SlotRendererService $slotRenderer,
        private readonly Template $template,
        private readonly Request $request,
        private readonly WidgetDefaultInjectionService $defaultInjectionService,
    ) {
    }

    public function render(int $websiteId, string $websiteCode, string $lang, string $websiteUrl = ''): string
    {
        // Render in an isolated Context so the per-locale language override and
        // scope identity never land in the shared main context.
        $previousContext = Context::getCurrent();
        Context::enter(new Context($previousContext !== null ? $previousContext->toArray() : []));

        try {
            return $this->renderInIsolatedContext($lang, $websiteId, $websiteCode, $websiteUrl);
        } finally {
            try {
                Context::leave();
                if ($previousContext !== null) {
                    Context::enter($previousContext);
                }
            } catch (\Throwable) {
            }
        }
    }

    private function renderInIsolatedContext(string $lang, int $websiteId, string $websiteCode, string $websiteUrl): string
    {
        $this->isolatePhraseBagForStaticRender();
        RequestContext::set(StaticErrorPagePublisher::CTX_PUBLISHING, true);

        Context::current();
        State::setRequestLanguageOverride($lang);
        // D-FW-15c（2026-11-28 生产实证）：键移除前必须先捕获调用方已安装的
        // runtime application。installWebsiteThemeApplication 的 catch 本意是
        // 「回落到现存上下文」，但键在这里被移除后 current() 恒 null——回落形同虚设，
        // 重建失败即裸奔到 publishedLayoutStructureLogicalKey 抛
        // theme_runtime_consumer_context_required → 兜底壳。捕获原上下文后，
        // 重建失败时恢复它：按需构建场景（HTTP 路径）目标站就是当前站，恢复即正确。
        $originalApplication = null;
        try {
            $originalApplication = ThemeApplicationContext::current(PreviewContextService::AREA_FRONTEND);
        } catch (\Throwable) {
        }
        try {
            StorefrontScopeHotCache::resetProcessCache();
            \Weline\Theme\Block\Partials::clearOutputCache();
            RequestContext::resetWelineVars();
            RequestContext::remove(ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.runtime');
            RequestContext::remove(ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.editor');
            RequestContext::remove(ThemeApplicationContext::REQUEST_KEY_PREFIX . 'frontend.preview');
            RequestContext::set(StaticErrorPagePublisher::CTX_PUBLISHING, true);
            RequestContext::installScopeIdentity($this->authoritativeWebsiteIdentity($websiteId, $websiteCode));
        } catch (\Throwable $e) {
            // D-FW-15c：上下文重置失败本身是取证信号（scope 安装失败等）。
            self::logRenderWarning('isolated context reset partially failed', $e, [
                'website_id' => $websiteId,
                'website_code' => $websiteCode,
            ]);
            RequestContext::set(StaticErrorPagePublisher::CTX_PUBLISHING, true);
        }

        // D-FW-15d（2026-11-29 生产实证）：resetWelineVars 把 route.language 重置为
        // 框架默认 zh、route.currency 重置为 CNY——D-FW-15 只修了「显示管线」
        // （getLangLocal 认 language override），但 catalog overlay/价格数据管线读的是
        // RequestContext::getWelineUserLang()/getWelineUserCurrency()，二者均不认 override。
        // 后果：de_DE 404 推荐卡商品名中文（overlay exact zh 行命中）、价格 ￥2150
        // 而非 $320（PLP 同商品同 scope 正常）。peer warmer 族
        // （StorefrontChromeLocaleCacheWarmer）对同一陷阱的既定 idiom 就是 reset 后
        // 立即重钉——货币钉网站默认货币，与无前缀正常访客的 App 引导同口径。
        try {
            RequestContext::setWelineUserLang($lang);
            $defaultCurrency = \Weline\Framework\App\State::resolveWebsiteDefaultCurrency();
            if ($defaultCurrency !== '') {
                RequestContext::setWelineUserCurrency($defaultCurrency);
            }
        } catch (\Throwable $e) {
            self::logRenderWarning('lang/currency re-pin after reset failed', $e, [
                'website_id' => $websiteId,
                'lang' => $lang,
            ]);
        }

        try {
            if (\class_exists(Website::class) && \class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                /** @var Website $website */
                $website = ObjectManager::getInstance(Website::class);
                $website->clear()->where(Website::schema_fields_ID, $websiteId)->find()->fetch();
                if ($website->hasData(Website::schema_fields_ID) || $websiteId === Website::ID_DEFAULT) {
                    if (!$website->hasData(Website::schema_fields_CODE)) {
                        $website->setCode($websiteCode);
                        $website->setData(Website::schema_fields_ID, $websiteId);
                    }
                    \Weline\Websites\Data\WebsiteData::setWebsite($website);
                }
            }
        } catch (\Throwable) {
        }

        Context::current();
        State::setRequestLanguageOverride($lang);
        try {
            $html = $this->renderThemedNotFoundPage($websiteId, $websiteCode, $websiteUrl, $originalApplication);
            $html = SlotBoundaryMarkers::strip($html);

            return self::stripClientTranslationDictionaries($html);
        } catch (\Throwable $e) {
            // D-FW-15c（2026-11-28 生产实证）：吞掉即失明——生产数月产出兜底壳而
            // 日志零痕迹。且退化输出绝不能进 per-locale FPC：一次 DB 抖动 / 快照
            // 漂移把 4KB 兜底壳烘成永久叶，就是「翻译/主题正确却全站服务错壳」
            // 的生产形态。返回空串 → ErrorPageRenderer 服务通用兜底壳（同一
            // builtinHtml，视觉等价）且不写缓存，下个请求自动重试自愈。
            self::logRenderWarning('themed render failed, falling back to uncached generic shell', $e, [
                'website_id' => $websiteId,
                'website_code' => $websiteCode,
                'lang' => $lang,
            ]);

            return '';
        } finally {
            State::setRequestLanguageOverride('');
            RequestContext::set(StaticErrorPagePublisher::CTX_PUBLISHING, false);
        }
    }

    /**
     * 渲染链故障取证日志。w_log_warning 缺失/抛错时静默——404 兜底壳本身已可服务，
     * 日志绝不允许成为新的故障面。
     *
     * @param array<string, scalar> $extra
     */
    private static function logRenderWarning(string $message, ?\Throwable $e = null, array $extra = []): void
    {
        try {
            if (!\function_exists('w_log_warning')) {
                return;
            }
            $detail = '[storefront_not_found] ' . $message;
            if ($e !== null) {
                $detail .= ': ' . \get_class($e) . ': ' . $e->getMessage()
                    . ' @ ' . $e->getFile() . ':' . $e->getLine();
            }
            if ($extra !== []) {
                $detail .= ' | ' . \json_encode($extra, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            }
            \w_log_warning($detail, [], 'theme_not_found_render');
        } catch (\Throwable) {
        }
    }

    private function renderThemedNotFoundPage(
        int $websiteId,
        string $websiteCode,
        string $websiteUrl,
        ?ThemeApplicationContext $originalApplication = null,
    ): string
    {
        $identity = $this->authoritativeWebsiteIdentity($websiteId, $websiteCode);
        try {
            if (RequestContext::scopeIdentity() === null) {
                $url = $websiteUrl !== '' ? $websiteUrl : 'http://127.0.0.1/';
                ObjectManager::getInstance(ScopeResolver::class)->resolve(
                    $websiteId,
                    $websiteCode,
                    $url,
                    [],
                    '/',
                );
            }
        } catch (\Throwable) {
            try {
                RequestContext::installScopeIdentity($identity);
            } catch (\Throwable) {
            }
        }

        $application = $this->installWebsiteThemeApplication($identity, $websiteId, $originalApplication);
        $theme = $application !== null
            ? $this->themeContext->resolveThemeForScope(PreviewContextService::AREA_FRONTEND, $application)
            : null;
        if (!$theme || !$theme->getId()) {
            $theme = $this->themeContext->resolveTheme(PreviewContextService::AREA_FRONTEND, null, false);
        }
        if (!$theme || !$theme->getId()) {
            // D-FW-15c：不可缓存退化——抛给外层转「服务通用壳但不写 FPC」。
            throw new \RuntimeException('storefront_not_found_theme_unresolvable');
        }

        $themeId = (int)$theme->getId();
        $this->ensureRecommendationDefaultInjections($themeId);

        $catalog = ErrorPageRenderer::catalogEntry(404);
        $title = \Weline\Theme\Helper\WidgetI18n::label((string)$catalog['title']);
        $lead = \Weline\Theme\Helper\WidgetI18n::label((string)$catalog['lead']);
        $hint = \Weline\Theme\Helper\WidgetI18n::label((string)$catalog['hint']);

        // 404 布局路由键只属于这次隔离渲染：写进隔离 Context，而不写进程级
        // Request 袋（袋是长生命周期单例，会把 not_found 带到后续请求/用例）。
        $isolatedContext = \Weline\Framework\Context::current();
        $isolatedQuery = (array)$isolatedContext->query();
        $isolatedQuery['layout_type'] = self::LAYOUT_TYPE;
        $isolatedQuery['layout_option'] = self::LAYOUT_OPTION;
        $isolatedQuery['page_type'] = self::PAGE_TYPE;
        $isolatedContext->set('input.query', $isolatedQuery);

        // 404 布局路由键还必须钉进 REQUEST_LAYOUT_NAME_KEY：ThemeHeadChromeCssPack
        // 的 overlay 解析与 RebaseOverlayPackLink（fetch_file_after 重钉）都只读
        // 该 pin；input.query 不在其读取链上。不钉则 overlay 永远按 common 解析，
        // 主题 layouts['not_found'] 叶子（如 mro-notfound.css）缺席。
        // 隔离 Context 随 render() 结束整体丢弃，无需恢复。
        \Weline\Framework\Runtime\RequestContext::set(
            \Weline\Widget\Cache\WidgetOutputCache::REQUEST_LAYOUT_NAME_KEY,
            self::LAYOUT_TYPE . '.' . self::LAYOUT_OPTION,
        );

        $meta = [
            'title' => $title,
            'pageTitle' => $title,
            'pageLead' => $lead,
            'pageHint' => $hint,
            'homeHref' => '/',
            'statusCode' => 404,
        ];
        $this->template->assign('meta', $meta);

        // Theme-aware fetch (design overlay + inheritance). Do NOT use
        // fetchModuleThemeHtml — it forces module Theme and skips design skins.
        $html = (string)$this->template->fetchHtml(
            'Weline_Theme::theme/frontend/layouts/' . self::LAYOUT_TYPE . '/' . self::LAYOUT_OPTION . '.phtml'
        );
        if ($html === '') {
            // D-FW-15c：模板拉取为空同属不可缓存退化。
            throw new \RuntimeException('storefront_not_found_template_empty');
        }

        $html = $this->slotRenderer->processSlots(
            $html,
            $themeId,
            self::PAGE_TYPE,
            ThemeLayout::STATUS_PUBLISHED,
            PreviewContextService::AREA_FRONTEND,
        );

        return StorefrontFloatLayerHost::ensureInHtml($html);
    }

    /**
     * Build + install Website ThemeApplicationContext for the target site.
     * resolveThemeForScope requires ThemeApplicationContext — never pass ScopeIdentity.
     *
     * D-FW-15c（2026-11-28）：重建失败时恢复调用方捕获的原 runtime application
     * （键已被 renderInIsolatedContext 移除——这里的旧回落
     * `ThemeApplicationContext::current()` 恒 null，等于没有回落）。
     * 按需构建场景下原上下文就是目标站上下文，恢复即正确；真跨站场景里
     * 错站 chrome 仍优于兜底壳，且日志会留下完整取证链。
     */
    private function installWebsiteThemeApplication(
        ScopeIdentity $identity,
        int $websiteId,
        ?ThemeApplicationContext $originalApplication = null,
    ): ?ThemeApplicationContext {
        try {
            /** @var Website $website */
            $website = ObjectManager::getInstance(Website::class);
            $website = (clone $website)->load($websiteId, null, true);
            if (!$website->hasData(Website::schema_fields_ID) && $websiteId !== Website::ID_DEFAULT) {
                self::logRenderWarning('website row not found for theme application build', null, [
                    'website_id' => $websiteId,
                ]);
                return $this->restoreOriginalApplication($originalApplication);
            }
            $locale = \trim((string)$website->getDefaultLanguage());
            if ($locale === '') {
                $locale = \Weline\Framework\Http\StorefrontLocale::DEFAULT_LANG;
            }
            $storeMode = $identity->storeMode ?? ScopeIdentity::MODE_NORMAL;
            /** @var ThemeApplicationContextProducer $producer */
            $producer = ObjectManager::getInstance(ThemeApplicationContextProducer::class);
            $application = $producer->build(
                identity: $identity,
                storeMode: $storeMode,
                defaultLocale: $locale,
                displayName: (string)$website->getName(),
                purpose: 'runtime',
            );
            $application->install();

            return $application;
        } catch (\Throwable $e) {
            self::logRenderWarning('theme application rebuild failed, restoring original context', $e, [
                'website_id' => $websiteId,
            ]);

            return $this->restoreOriginalApplication($originalApplication);
        }
    }

    /**
     * 把调用方捕获的原 application 重新装回当前请求上下文。
     * 键已被移除（或从未安装过），直接 set——不走 install() 的
     * already_fixed 守卫与 GenerationRegistry 重预热，恢复必须幂等不抛。
     */
    private function restoreOriginalApplication(?ThemeApplicationContext $originalApplication): ?ThemeApplicationContext
    {
        if ($originalApplication === null) {
            return null;
        }
        try {
            if (ThemeApplicationContext::current(
                $originalApplication->area,
                $originalApplication->purpose,
            ) === null) {
                RequestContext::set(
                    ThemeApplicationContext::REQUEST_KEY_PREFIX
                    . $originalApplication->area . '.' . $originalApplication->purpose,
                    $originalApplication,
                );
            }
        } catch (\Throwable) {
        }

        return $originalApplication;
    }

    private function ensureRecommendationDefaultInjections(int $themeId): void
    {
        if ($themeId <= 0 || isset(self::$injectionSeeded[$themeId])) {
            return;
        }
        self::$injectionSeeded[$themeId] = true;
        try {
            $identity = [
                'layout_option' => self::LAYOUT_OPTION,
                'scope' => 'default.default.default',
                'locale_code' => '',
                'target_type' => ThemeVirtualLayout::TARGET_GLOBAL,
                'target_id' => 0,
            ];
            $this->defaultInjectionService->initSlotDefaultInjections(
                $themeId,
                self::PAGE_TYPE,
                $identity,
                self::RECOMMENDATION_SLOT,
                PreviewContextService::AREA_FRONTEND,
                ThemeLayout::STATUS_PUBLISHED,
            );
        } catch (\Throwable) {
            // Rendering can proceed with whatever layout rows already exist.
        }
    }

    private function authoritativeWebsiteIdentity(int $websiteId, string $websiteCode): ScopeIdentity
    {
        $identity = ScopeIdentity::website($websiteId, $websiteCode);
        try {
            $catalog = ObjectManager::getInstance(
                \Weline\SystemConfig\Api\Scope\ScopeIdentityCatalogInterface::class
            );
            $identity = $catalog->authoritativeIdentity($identity);
        } catch (\Throwable) {
        }

        return $identity;
    }

    private function isolatePhraseBagForStaticRender(): void
    {
        \Weline\Framework\Phrase\Parser::clearUsedWords();
        if (\class_exists(\Weline\I18n\Helper\JsWordsRegistry::class)) {
            \Weline\I18n\Helper\JsWordsRegistry::reset();
        }
    }

    /**
     * Remove client-side multi-locale translation bags from the per-locale HTML.
     * The page is already SSR'd for one locale; embedding widgetTranslations
     * (all locales) is redundant and bloats the cached page.
     */
    public static function stripClientTranslationDictionaries(string $html): string
    {
        if ($html === '' || !\str_contains($html, 'widgetTranslations')) {
            return $html;
        }

        $needle = 'widgetTranslations';
        $offset = 0;
        while (($pos = \strpos($html, $needle, $offset)) !== false) {
            $colon = \strpos($html, ':', $pos + \strlen($needle));
            if ($colon === false) {
                break;
            }
            $braceStart = \strpos($html, '{', $colon);
            if ($braceStart === false || $braceStart > $colon + 32) {
                $offset = $pos + \strlen($needle);
                continue;
            }
            $braceEnd = self::matchBalancedJsonObjectEnd($html, $braceStart);
            if ($braceEnd === null) {
                break;
            }
            $html = \substr($html, 0, $braceStart) . '{}' . \substr($html, $braceEnd);
            $offset = $braceStart + 2;
        }

        return $html;
    }

    private static function matchBalancedJsonObjectEnd(string $html, int $braceStart): ?int
    {
        $len = \strlen($html);
        $depth = 0;
        $inString = false;
        $escape = false;
        for ($i = $braceStart; $i < $len; $i++) {
            $ch = $html[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
                continue;
            }
            if ($ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return null;
    }
}
