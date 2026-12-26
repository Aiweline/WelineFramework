<?php
declare(strict_types=1);

namespace Weline\I18n\Taglib;


use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\App\Env;
use Weline\Framework\App\State;
use Weline\Framework\Cache\CachePolicy;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Phrase\DictionaryCacheNamespace;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\I18n\Api\Seo\LocalizedUrlBuilderInterface;
use Weline\I18n\Helper\CountryFlagMarkup;
use Weline\I18n\Helper\InlineSvgIdUniquifier;
use Weline\I18n\Helper\SwitcherInstanceId;
use Weline\I18n\Model\I18n;
use Weline\I18n\Service\ActiveLocaleCodeProvider;
use Weline\I18n\Service\LocaleCatalogScope;
use Weline\I18n\Service\LocaleCatalogScopeResolver;
use Weline\I18n\Service\LocaleDisplayRankService;
use Weline\Framework\Taglib\TaglibInterface;
use Weline\SystemConfig\Api\ConfigReader;

class LanguageSwitcher implements TaglibInterface
{
    private const SWITCHER_HTML_CACHE_TTL = 60.0;
    /** Stable language-directory HotCache resource (no path / DOM id). */
    public const CATALOG_CACHE_RESOURCE = 'i18n.language_switcher.catalog';
    /** Bumped when storefront switcher DOM contract changes (chrome partial cache key). */
    /** Storefront: trigger SSR + lazy panel catalog (click / menu:open). */
    public const SWITCHER_MARKUP_VERSION = 'component-29-meta-panel-flags';
    public const TAG_NAME = 'i18n:switcher';

    /** 进程袋身份（显式命名，禁止匿名登记）。 */
    private const BAG_HTML = 'i18n.taglib.language_switcher.html';
    private const BAG_CHROME_DICTIONARY = 'i18n.taglib.language_switcher.chrome_words';

    /**
     * @var array<string, array{expires: float, html: string}>
     */
    private static array $htmlCache = [];

    /**
     * @var array<string, array<string, string>>
     */
    private static array $chromeDictionaryCache = [];

    /**
     * Drop process-local language/html memo so lifecycle changes take effect immediately.
     */
    public static function clearProcessCaches(): void
    {
        self::$htmlCache = [];
        self::$chromeDictionaryCache = [];
        InlineSvgIdUniquifier::resetSequence();
        LocaleDisplayRankService::clearProcessCaches();
    }

    /** Shared HotCache policy for the stable switcher language directory. */
    public static function catalogCachePolicy(): CachePolicy
    {
        return new CachePolicy(
            resource: self::CATALOG_CACHE_RESOURCE,
            pool: 'i18n',
            scope: 'website',
            dependencies: ['global/i18n'],
            freshTtlSeconds: 300,
            staleTtlSeconds: 1800,
        );
    }

    public static function name(): string
    {
        return self::TAG_NAME;
    }

    public static function tag(): bool
    {
        return false;
    }

    public static function tag_start(): bool
    {
        return false;
    }

    public static function tag_end(): bool
    {
        return false;
    }

    public static function attr(): array
    {
        return [
            'for' => false,
            'allowed-values' => false,
            'option-values' => false,
            'options-values' => false,
            'locales' => false,
            'current' => false,
            'value' => false,
            'navigation' => false,
            'website-id' => false,
            'show-request' => false,
            'label-mode' => false,
            'show-flag' => false,
            'show-search' => false,
            'search-placeholder' => false,
            'surface' => false,
        ];
    }

    public static function callback(): callable
    {
        // 编译期只输出运行时调用：语言列表会随 Locale 安装态变化，不能把 HTML 烘焙进模板。
        return static function ($tag_key, $config, $tag_data, $attributes): string {
            $attrs = \is_array($attributes) ? $attributes : [];
            $code = \Weline\Framework\Taglib\AttributeCodeCompiler::attributes($attrs);

            return '<?php ' . $code
                . ' echo \\Weline\\I18n\\Taglib\\LanguageSwitcher::render(['
                . '\'for\' => (string)($Taglib__for ?? \'\'),'
                . '\'allowed_values\' => $Taglib__allowed_values ?? ($Taglib__option_values ?? ($Taglib__options_values ?? ($Taglib__locales ?? null))),'
                . '\'current\' => (string)($Taglib__current ?? ($Taglib__value ?? \'\')),'
                . '\'navigation\' => (string)($Taglib__navigation ?? \'path\'),'
                . '\'website_id\' => $Taglib__website_id ?? null,'
                . '\'show_request\' => $Taglib__show_request ?? null,'
                . '\'label_mode\' => (string)($Taglib__label_mode ?? \'short\'),'
                . '\'show_flag\' => $Taglib__show_flag ?? null,'
                . '\'show_search\' => $Taglib__show_search ?? null,'
                . '\'search_placeholder\' => (string)($Taglib__search_placeholder ?? \'\'),'
                . '\'surface\' => (string)($Taglib__surface ?? \'\'),'
                . ']); ?>';
        };
    }

    /**
     * Runtime render entry used by compiled templates.
     *
     * @param array<string, mixed> $attributes
     */
    public static function render(array $attributes = []): string
    {
        return \Weline\Framework\Runtime\TraceGate::measurePhase('i18n.language_switcher.render', static function () use ($attributes): string {
            $websiteId = 0;
            $request = null;
            try {
                /** @var Request $request */
                $request = ObjectManager::getInstance(Request::class);
                $websiteId = (int)($request->getData('website_id') ?? 0);
            } catch (\Throwable) {
                $websiteId = 0;
            }
            try {
                $contextWebsiteId = \Weline\Framework\Runtime\RequestContext::getWelineWebsiteId();
                if ($contextWebsiteId !== null) {
                    $websiteId = (int)$contextWebsiteId;
                }
            } catch (\Throwable) {
            }
            // Worker chrome 预热时可能尚无 HTTP Request 后台态，但 ThemeData area 已是 backend。
            $isBackendArea = self::resolveIsBackendArea($request);
            $allowedValues = self::normalizeAllowedValues($attributes['allowed_values'] ?? null);
            $navigation = \strtolower(\trim((string)($attributes['navigation'] ?? 'path')));
            if (!\in_array($navigation, ['path', 'emit'], true)) {
                $navigation = 'path';
            }
            $currentOverride = \trim((string)($attributes['current'] ?? ''));
            $websiteIdAttr = self::normalizeOptionalInt($attributes['website_id'] ?? null);
            $showRequestOverride = self::normalizeOptionalBool($attributes['show_request'] ?? null);
            $labelMode = \strtolower(\trim((string)($attributes['label_mode'] ?? 'short')));
            if (!\in_array($labelMode, ['short', 'display'], true)) {
                $labelMode = 'short';
            }
            $showFlag = self::normalizeOptionalBool($attributes['show_flag'] ?? null);
            if ($showFlag === null) {
                $showFlag = true;
            }
            $showSearch = self::normalizeOptionalBool($attributes['show_search'] ?? null);
            if ($showSearch === null) {
                $showSearch = true;
            }
            $surface = \strtolower(\trim((string)($attributes['surface'] ?? 'menu')));
            if (!\in_array($surface, ['menu', 'dialog', 'column'], true)) {
                $surface = 'menu';
            }
            $searchPlaceholderAttr = \trim((string)($attributes['search_placeholder'] ?? ''));

            /** @var LocaleCatalogScopeResolver $scopeResolver */
            $scopeResolver = ObjectManager::getInstance(LocaleCatalogScopeResolver::class);
            $scope = $scopeResolver->resolve(
                $isBackendArea,
                $websiteId,
                $allowedValues,
                $currentOverride !== '' ? $currentOverride : null,
                $showRequestOverride,
                $websiteIdAttr,
            );
            $websiteId = $scope->websiteId;
            $showLanguageRequest = $scope->allowRequest;
            if ($surface === 'dialog' || $surface === 'column') {
                $showLanguageRequest = false;
            }
            $currentCode = $scope->currentCode;
            $displayLocale = $scope->displayLocale;
            // WLS only loads the current request module CSV into Phrase layers.
            // Login/header pages are often Weline_Admin / Theme, so chrome copy
            // must come from Weline_I18n's own dictionary for displayLocale.
            $chromeSources = [
                '搜索国家、语言或代码...',
                '切换语言',
                '没有匹配的语言',
                '申请支持其他语言',
                '正在加载语言…',
                '正在加载语言目录与人机验证...',
                '申请表加载失败',
                '重新加载',
                '加载失败，请稍后重试',
                '关闭',
                '未分组国家',
                '这个语种没有开通。当前页面用本站默认语显示。请选一个已开通的语种。',
                '语种未开通',
            ];
            try {
                Parser::prefetchWords($chromeSources, $displayLocale);
            } catch (\Throwable) {
            }
            $searchPlaceholder = $searchPlaceholderAttr !== ''
                ? $searchPlaceholderAttr
                : self::translateChrome('搜索国家、语言或代码...', $displayLocale);
            $labelSwitchLanguage = self::translateChrome('切换语言', $displayLocale);
            $labelNoMatch = self::translateChrome('没有匹配的语言', $displayLocale);
            $labelRequest = self::translateChrome('申请支持其他语言', $displayLocale);
            $labelPanelLoading = self::translateChrome('正在加载语言…', $displayLocale);
            $labelLoading = self::translateChrome('正在加载语言目录与人机验证...', $displayLocale);
            $labelLoadFail = self::translateChrome('申请表加载失败', $displayLocale);
            $labelRetry = self::translateChrome('重新加载', $displayLocale);
            $labelError = self::translateChrome('加载失败，请稍后重试', $displayLocale);
            $labelClose = self::translateChrome('关闭', $displayLocale);
            $labelUngrouped = self::translateChrome('未分组国家', $displayLocale);
            // Storefront chrome: do not SSR the full panel (cold lang tax).
            // Backend keeps full SSR. The unsupported-language dialog SSRs the
            // website catalog already resolved here, so opening it does not fetch.
            $lazyPanel = !$isBackendArea && $surface !== 'dialog' && $surface !== 'column';
            if ($lazyPanel) {
                $triggerCodes = [];
                if ($currentCode !== '') {
                    $triggerCodes[] = $currentCode;
                }
                if ($currentOverride !== '' && !\in_array($currentOverride, $triggerCodes, true)) {
                    $triggerCodes[] = $currentOverride;
                }
                if ($triggerCodes === [] && $scope->defaultCode !== '') {
                    $triggerCodes[] = $scope->defaultCode;
                }
                $welineLanguages = self::buildLanguagesFromCodes($triggerCodes, $displayLocale);
                $languageGroups = [];
            } else {
                $welineLanguages = \Weline\Framework\Runtime\TraceGate::measurePhase(
                    'i18n.language_switcher.catalog',
                    static fn() => self::buildLanguagesFromScope($scope, $displayLocale),
                );
                $languageGroups = self::groupLanguagesByCountry($welineLanguages, $displayLocale, $currentCode);
            }

            $firstCode = (string)(array_key_first($welineLanguages) ?? $scope->defaultCode);
            $firstData = (array)($welineLanguages[$firstCode] ?? []);
            $welineCurrentLanguage = [
                'code' => $firstCode,
                'name' => (string)($firstData['name'] ?? '中文'),
                'tag_label' => (string)($firstData['tag_label'] ?? ($firstData['name'] ?? '中文')),
                'display_name' => (string)($firstData['display_name'] ?? ($firstData['name'] ?? '中文')),
                'flag' => (string)($firstData['flag'] ?? ''),
            ];
            if (isset($welineLanguages[$currentCode])) {
                $welineCurrentLanguage = $welineLanguages[$currentCode];
                $welineCurrentLanguage['code'] = $currentCode;
            } elseif ($currentOverride !== '' && $scope->mode === LocaleCatalogScope::MODE_INJECTED) {
                $injected = self::buildLanguagesFromCodes([$currentOverride], $displayLocale);
                if (isset($injected[$currentOverride])) {
                    $welineCurrentLanguage = $injected[$currentOverride];
                    $welineCurrentLanguage['code'] = $currentOverride;
                }
            }

            $currentCode = (string)($welineCurrentLanguage['code'] ?? '');
            $currentLabelRaw = $labelMode === 'display'
                ? (string)($welineCurrentLanguage['display_name'] ?? ($welineCurrentLanguage['name'] ?? ''))
                : (string)($welineCurrentLanguage['tag_label'] ?? ($welineCurrentLanguage['name'] ?? ''));
            $currentName = htmlspecialchars($currentLabelRaw, ENT_QUOTES, 'UTF-8');
            $currentCountryCode = self::resolveLanguageCountryCode($welineCurrentLanguage);
            // Trigger only: compact data-URI first paint. Panel options stay empty placeholders.
            $currentFlag = $showFlag ? CountryFlagMarkup::triggerHtml($currentCountryCode) : '';
            $renderFor = strtolower(trim((string)($attributes['for'] ?? '')));
            $switcherId = SwitcherInstanceId::create('weline-i18n-switcher');
            $parts = explode('_', $currentCode);
            $shortCode = strtoupper(substr($currentCode, 0, 2));
            if (count($parts) >= 2) {
                $lang = strtoupper($parts[0]);
                $region = strtoupper($parts[1]);
                if ($lang === 'ZH') {
                    $shortCode = $region === 'HANT' ? 'TW' : 'ZH';
                } else {
                    $shortCode = substr($lang, 0, 2);
                }
            }
            $currentDisplay = htmlspecialchars($shortCode, ENT_QUOTES, 'UTF-8');

            $toggleId = $switcherId . '-toggle';
            $panelId = $switcherId . '-panel';
            $currentPath = '/';
            $currentSearch = '';
            $backendRoute = '';
            if ($request instanceof Request) {
                // After URL rewrite, getUrlPath() is the internal controller path
                // (e.g. /pagebuilder/frontend/page/view). Language hrefs must keep
                // the visitor-facing rewrite path (/about), or locale switches land
                // on internal routes and break ScopeIdentity / look blank.
                //
                // Path resolution must NOT trust ThemeData area: worker chrome
                // warmup can leave area=backend on live frontend requests, which
                // would incorrectly keep the internal controller path.
                $requestIsBackend = false;
                try {
                    $requestIsBackend = (bool)$request->isBackend()
                        || (\method_exists($request, 'isApiBackend') && (bool)$request->isApiBackend());
                } catch (\Throwable) {
                    $requestIsBackend = false;
                }
                if ($requestIsBackend) {
                    $currentPath = (string)($request->getUrlPath() ?: '/');
                    $currentSearch = self::resolveCurrentSearch($request);
                } else {
                    $publicRoute = self::resolvePublicFrontendRoute($request);
                    $currentPath = $publicRoute['path'];
                    $currentSearch = $publicRoute['search'];
                }
                $backendRoute = trim((string)($request->getServer('WELINE_AREA_ROUTE') ?? ''), '/');
            }
            if ($isBackendArea) {
                $backendRoute = trim((string)(Env::getAreaRoutePrefix('backend') ?? $backendRoute), '/');
            }
            $currentCurrency = WelineEnv::getCurrency();
            // Keep path/State currency for hrefs even if the allow-list is still empty
            // for this Fiber; demoting to site default drops /USD from language links.
            if ($currentCurrency === '' || !preg_match('/^[A-Z]{3}$/', strtoupper(trim($currentCurrency)))) {
                $currentCurrency = self::defaultCurrency();
            } else {
                $currentCurrency = strtoupper(trim($currentCurrency));
            }
            $websiteMount = self::resolveWebsiteMountPath($request instanceof Request ? $request : null);
            $catalogFingerprintCodes = $lazyPanel
                ? \array_values(\array_filter(\array_map('strval', $scope->codes)))
                : \array_keys($welineLanguages);
            $htmlCacheKey = self::buildHtmlCacheKey(
                $isBackendArea,
                $websiteId,
                $renderFor,
                $currentCode,
                $displayLocale,
                $currentCurrency,
                $currentPath,
                $currentSearch,
                $backendRoute,
                $catalogFingerprintCodes,
                [
                    'language_request' => $showLanguageRequest ? '1' : '0',
                    'navigation' => $navigation,
                    'show_search' => $showSearch ? '1' : '0',
                    'label_mode' => $labelMode,
                    'show_flag' => $showFlag ? '1' : '0',
                    'lazy_panel' => $lazyPanel ? '1' : '0',
                    'surface' => $surface,
                    'markup' => 'weline-ui-2-language-switcher-' . self::SWITCHER_MARKUP_VERSION,
                    'mount' => $websiteMount,
                    'inst' => $switcherId,
                ],
            );
            $now = \microtime(true);
            // Frontend switcher HTML embeds currentPath language links; process L1
            // keyed by path copies one blob per PDP URL. Keep process cache for
            // backend only; storefront rebuilds per request.
            $useProcessHtmlCache = $isBackendArea;
            if (
                $useProcessHtmlCache
                && isset(DictionaryCacheNamespace::processBag(self::BAG_HTML, self::$htmlCache, 512)[$htmlCacheKey])
                && DictionaryCacheNamespace::processBag(self::BAG_HTML, self::$htmlCache, 512)[$htmlCacheKey]['expires'] >= $now
            ) {
                return DictionaryCacheNamespace::processBag(self::BAG_HTML, self::$htmlCache, 512)[$htmlCacheKey]['html'];
            }
            if ($useProcessHtmlCache) {
                unset(DictionaryCacheNamespace::processBag(self::BAG_HTML, self::$htmlCache, 512)[$htmlCacheKey]);
            }

            $safeSwitcherId = htmlspecialchars($switcherId, ENT_QUOTES, 'UTF-8');
            $safeToggleId = htmlspecialchars($toggleId, ENT_QUOTES, 'UTF-8');
            $safePanelId = htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8');
            $safeNavigation = htmlspecialchars($navigation, ENT_QUOTES, 'UTF-8');
            $safeWebsiteMount = htmlspecialchars($websiteMount, ENT_QUOTES, 'UTF-8');
            $supportedScope = $lazyPanel
                ? self::buildSupportedScopeAttributesFromCodes($scope->codes)
                : self::buildSupportedScopeAttributes($welineLanguages);
            $safeSupportedLocales = htmlspecialchars($supportedScope['locales'], ENT_QUOTES, 'UTF-8');
            $safeSupportedCountries = htmlspecialchars($supportedScope['countries'], ENT_QUOTES, 'UTF-8');
            // Trigger label must equal the client-side compaction (Framework
            // i18n.js getLangDisplay / I18n language-switcher.js shortLocale).
            // Rendering the full endonym here made the same URL flip
            // EN↔English / ZH↔中文 once the client rewrote the label.
            $currentLabel = ($renderFor === 'js' || $labelMode !== 'display') && $currentDisplay !== ''
                ? $currentDisplay
                : $currentName;
            if ($surface === 'dialog' || $surface === 'column') {
                return self::buildUnsupportedLanguageDialogHtml(
                    $switcherId,
                    $panelId,
                    $displayLocale,
                    $currentCode,
                    $searchPlaceholder,
                    $labelNoMatch,
                    self::translateChrome('关闭', $displayLocale),
                    $labelUngrouped,
                    self::translateChrome('这个语种没有开通。当前页面用本站默认语显示。请选一个已开通的语种。', $displayLocale),
                    self::translateChrome('语种未开通', $displayLocale),
                    $languageGroups,
                    $currentPath,
                    $currentSearch,
                    $currentCurrency,
                    $backendRoute,
                    $websiteId,
                    $navigation,
                    $supportedScope['locales'],
                    $supportedScope['countries'],
                    $websiteMount,
                    $surface === 'column',
                    $showFlag,
                );
            }
            $html = [];
            $html[] = '<div class="w-language-switcher w-menu-root"'
                . ' data-w-component="menu language-switcher" data-w-placement="bottom-end" data-w-anchor-mode="element"'
                . ' data-i18n-switcher data-i18n-switcher-id="' . $safeSwitcherId . '"'
                . ' data-i18n-navigation="' . $safeNavigation . '"'
                . ' data-i18n-supported-locales="' . $safeSupportedLocales . '"'
                . ' data-i18n-supported-countries="' . $safeSupportedCountries . '"'
                . ' data-i18n-display-locale="' . htmlspecialchars($displayLocale, ENT_QUOTES, 'UTF-8') . '"'
                . ' data-i18n-current-locale="' . htmlspecialchars($currentCode, ENT_QUOTES, 'UTF-8') . '"'
                . ' data-i18n-show-flag="' . ($showFlag ? '1' : '0') . '"'
                . ($lazyPanel ? ' data-i18n-panel-lazy="1"' : '')
                . ($lazyPanel
                    ? ' data-i18n-panel-loading-text="' . htmlspecialchars($labelPanelLoading, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-i18n-panel-error-text="' . htmlspecialchars($labelError, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-i18n-panel-retry-text="' . htmlspecialchars($labelRetry, ENT_QUOTES, 'UTF-8') . '"'
                    : '')
                . ' data-website-id="' . (int)$websiteId . '"'
                . ($lazyPanel ? ' data-i18n-catalog-url="/i18n/frontend/switcher/catalog"' : '')
                . ($showLanguageRequest ? ' data-language-request="1"' : '')
                . ' data-website-mount="' . $safeWebsiteMount . '">';
            $html[] = '    <button type="button" id="' . $safeToggleId . '"'
                . ' class="w-button w-language-switcher__trigger" data-tone="quiet" data-size="sm"'
                . ' data-w-menu-trigger aria-expanded="false" aria-haspopup="menu"'
                . ' aria-controls="' . $safePanelId . '"'
                . ' aria-label="' . htmlspecialchars($labelSwitchLanguage . ' · ' . $currentLabel, ENT_QUOTES, 'UTF-8') . '">';
            $html[] = '        ' . $currentFlag
                . '<span class="w-language-switcher__current current-language">' . $currentLabel . '</span>'
                . '<w-icon name="chevron-down" size="xs"></w-icon>';
            $html[] = '    </button>';
            $html[] = '    <div id="' . $safePanelId . '" class="w-menu w-language-switcher__menu"'
                . ' data-w-menu-panel role="menu" aria-labelledby="' . $safeToggleId . '" hidden>';
            if ($showSearch) {
                $html[] = '        <div class="w-language-switcher__search-wrap">'
                    . '<input class="w-input w-language-switcher__search" type="search"'
                    . ' placeholder="' . htmlspecialchars($searchPlaceholder, ENT_QUOTES, 'UTF-8') . '"'
                    . ' autocomplete="off" data-w-language-search'
                    . ' aria-label="' . htmlspecialchars($searchPlaceholder, ENT_QUOTES, 'UTF-8') . '"></div>';
            }
            $html[] = '        <div class="w-language-switcher__list" data-w-language-list'
                . ($lazyPanel ? ' data-i18n-panel-pending="1"' : '')
                . '>';
            if ($showSearch) {
                $html[] = '            <p class="w-language-switcher__empty" data-w-language-empty hidden>'
                    . htmlspecialchars($labelNoMatch, ENT_QUOTES, 'UTF-8')
                    . '</p>';
            }
            if ($lazyPanel) {
                $html[] = '            <p class="w-text w-language-switcher__panel-status" data-tone="muted"'
                    . ' data-i18n-panel-status role="status">'
                    . htmlspecialchars($labelPanelLoading, ENT_QUOTES, 'UTF-8')
                    . '</p>';
            } else {
                $html[] = self::buildPanelListGroupsHtml(
                    $languageGroups,
                    $switcherId,
                    $currentCode,
                    $currentPath,
                    $currentSearch,
                    $currentCurrency,
                    $backendRoute,
                    $labelUngrouped,
                    $showFlag,
                );
            }
            $html[] = '        </div>';

            if ($showLanguageRequest) {
                $requestDialogId = $switcherId . '-request-dialog';
                $requestTitleId = $switcherId . '-request-title';
                $html[] = '        <div class="w-language-switcher__footer">';
                $html[] = '            <div class="w-menu__divider"></div>';
                $html[] = '            <button type="button" class="w-menu__item w-language-switcher__request"'
                    . ' role="menuitem" data-language-request-open'
                    . ' aria-haspopup="dialog"'
                    . ' aria-controls="' . htmlspecialchars($requestDialogId, ENT_QUOTES, 'UTF-8') . '">'
                    . '<w-icon name="language" size="sm"></w-icon><span>'
                    . htmlspecialchars($labelRequest, ENT_QUOTES, 'UTF-8')
                    . '</span></button>';
                $html[] = '        </div>';
            }

            $html[] = '    </div>';
            if ($showLanguageRequest) {
                $requestDialogId = $switcherId . '-request-dialog';
                $requestTitleId = $switcherId . '-request-title';
                // Native <dialog> uses the browser top layer so the Theme overlay
                // cannot bury the panel under .wf-nav's low stacking context.
                $html[] = '    <dialog id="' . htmlspecialchars($requestDialogId, ENT_QUOTES, 'UTF-8') . '"'
                    . ' class="w-dialog" data-w-component="dialog" data-size="lg"'
                    . ' data-language-request-modal'
                    . ' data-loading-text="' . htmlspecialchars($labelLoading, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-load-fail-text="' . htmlspecialchars($labelLoadFail, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-retry-text="' . htmlspecialchars($labelRetry, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-error-text="' . htmlspecialchars($labelError, ENT_QUOTES, 'UTF-8') . '"'
                    . ' aria-labelledby="' . htmlspecialchars($requestTitleId, ENT_QUOTES, 'UTF-8') . '">';
                $html[] = '        <header class="w-dialog__header">'
                    . '<h2 id="' . htmlspecialchars($requestTitleId, ENT_QUOTES, 'UTF-8') . '" class="w-dialog__title">'
                    . htmlspecialchars($labelRequest, ENT_QUOTES, 'UTF-8')
                    . '</h2>'
                    . '<button type="button" class="w-button" data-tone="quiet" data-size="sm"'
                    . ' data-w-action="dialog.close" data-w-close'
                    . ' data-language-request-close'
                    . ' aria-label="' . htmlspecialchars($labelClose, ENT_QUOTES, 'UTF-8') . '">'
                    . '<w-icon name="close" size="sm"></w-icon></button>'
                    . '</header>';
                // Shell only — form HTML arrives on first open via QueryProvider.
                $html[] = '        <div class="w-dialog__body" data-language-request-body>'
                    . '<p class="w-text" data-tone="muted" role="status">'
                    . htmlspecialchars($labelLoading, ENT_QUOTES, 'UTF-8')
                    . '</p></div>';
                $html[] = '    </dialog>';
            }
            $html[] = '</div>';
            $output = \implode("\n", $html);
            if ($useProcessHtmlCache) {
                DictionaryCacheNamespace::processBag(self::BAG_HTML, self::$htmlCache, 512)[$htmlCacheKey] = [
                    'expires' => $now + self::SWITCHER_HTML_CACHE_TTL,
                    'html' => $output,
                ];
            }

            return $output;
        });
    }

    /**
     * Seed catalog HotCache for display locales (backend/admin warm).
     * Catalog logicalKey includes displayLocale; never folds current URL / DOM ids.
     *
     * @param string[] $displayLocales
     */
    public static function warmBackendCaches(array $displayLocales = []): void
    {
        self::warmStorefrontCatalogCaches($displayLocales);
    }

    /**
     * Cold-locale P2: storefront-symmetric catalog prime for enabled display locales.
     * Only `i18n.language_switcher.catalog` bags — never path-bound `$htmlCache`.
     *
     * @param string[] $displayLocales
     */
    public static function warmStorefrontCatalogCaches(array $displayLocales = []): void
    {
        if ($displayLocales === []) {
            try {
                $displayLocales = [WelineEnv::getLangLocal(), 'zh_Hans_CN', 'en_US'];
            } catch (\Throwable) {
                $displayLocales = ['zh_Hans_CN', 'en_US'];
            }
        }

        $websiteId = 0;
        try {
            if (\class_exists(\Weline\Websites\Model\Website::class)) {
                $websiteId = (int)\Weline\Websites\Model\Website::ID_DEFAULT;
            }
        } catch (\Throwable) {
            $websiteId = 0;
        }

        $seen = [];
        foreach ($displayLocales as $displayLocale) {
            $displayLocale = \trim((string)$displayLocale);
            if ($displayLocale === '') {
                continue;
            }
            $cacheKey = \strtolower(\str_replace('-', '_', $displayLocale));
            if (isset($seen[$cacheKey])) {
                continue;
            }
            $seen[$cacheKey] = true;
            try {
                /** @var LocaleCatalogScopeResolver $resolver */
                $resolver = ObjectManager::getInstance(LocaleCatalogScopeResolver::class);
                $scope = $resolver->resolve(
                    false,
                    $websiteId,
                    [],
                    $displayLocale,
                    null,
                    $websiteId,
                );
                self::buildLanguagesFromScope($scope, $displayLocale);
                $chromeSources = [
                    '搜索国家、语言或代码...',
                    '切换语言',
                    '没有匹配的语言',
                    '申请支持其他语言',
                    '正在加载语言目录与人机验证...',
                    '申请表加载失败',
                    '重新加载',
                    '加载失败，请稍后重试',
                    '关闭',
                    '未分组国家',
                ];
                try {
                    Parser::prefetchWords($chromeSources, $displayLocale);
                } catch (\Throwable) {
                }
            } catch (\Throwable) {
                // Fail-open: cold switcher still builds on demand.
            }
        }
    }

    private static function resolveIsBackendArea(?Request $request): bool
    {
        try {
            if ($request instanceof Request) {
                if ((bool)$request->isBackend()
                    || (\method_exists($request, 'isApiBackend') && (bool)$request->isApiBackend())
                ) {
                    return true;
                }
                // Live HTTP request is authoritative. ThemeData area can remain
                // "backend" after worker chrome warmup and must not force backend
                // language hrefs on frontend pages.
                return false;
            }
        } catch (\Throwable) {
        }

        try {
            if (\class_exists(\Weline\Theme\Helper\ThemeData::class)) {
                $area = \strtolower((string)(\Weline\Theme\Helper\ThemeData::getCurrentArea() ?? ''));
                if ($area === 'backend') {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    private static function isLanguageRequestEnabled(): bool
    {
        try {
            $value = ObjectManager::getInstance(ConfigReader::class)->get(
                'i18n/language_request/enabled',
                'Weline_I18n',
                ConfigReader::area_FRONTEND,
                true,
            );
            return \is_bool($value)
                ? $value
                : \in_array(\strtolower(\trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Stable language directory only — never includes current URL / DOM instance ids.
     * Request memo + shared HotCache; path-bound HTML stays on the request shell ($htmlCache).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function buildLanguagesFromScope(LocaleCatalogScope $scope, string $displayLocale): array
    {
        $displayLocale = \trim($displayLocale) !== '' ? $displayLocale : $scope->displayLocale;
        $storeKey = $scope->storeId === null ? 's-' : ('s' . $scope->storeId);
        $channelKey = $scope->channelId === null ? 'c-' : ('c' . $scope->channelId);
        // Explicit scope order is authoritative; platform rank version only for fallback re-rank.
        $orderKey = $scope->preserveExplicitOrder
            ? ('explicit:' . \implode(',', $scope->codes))
            : ('rank:' . LocaleDisplayRankService::version());
        $logicalKey = $scope->mode . ':' . $scope->websiteId
            . '|' . $storeKey . '|' . $channelKey
            . '|' . $displayLocale
            . '|' . $orderKey;
        $hotCache = ObjectManager::getInstance(StorefrontScopeHotCache::class);
        // Process/HotCache catalog only — path-bound HTML stays on $htmlCache (request shell).
        $languages = $hotCache->rememberPolicy(
            self::catalogCachePolicy(),
            $logicalKey,
            static fn (): array => self::buildLanguagesFromCodes(
                $scope->codes,
                $displayLocale,
                $scope->preserveExplicitOrder,
            ),
        );

        return \is_array($languages) ? $languages : [];
    }

    /**
     * Build switcher language map from canonical LanguageSelect catalog rows.
     *
     * @param list<string> $codes
     * @return array<string, array<string, mixed>>
     */
    public static function buildLanguagesFromCodes(
        array $codes,
        string $displayLocale,
        bool $preserveExplicitOrder = false,
    ): array {
        $displayLocale = \trim($displayLocale) !== '' ? $displayLocale : 'zh_Hans_CN';
        $wantedOrder = [];
        $wantedKeys = [];
        foreach ($codes as $code) {
            $code = \trim(\str_replace('-', '_', (string)$code));
            if ($code === '') {
                continue;
            }
            $key = \strtolower($code);
            if (isset($wantedKeys[$key])) {
                continue;
            }
            $wantedKeys[$key] = true;
            $wantedOrder[] = $code;
        }
        if ($wantedOrder === []) {
            return [];
        }

        // $wantedOrder is the scope membership allowlist (LocaleCatalogScope.codes).
        // When preserveExplicitOrder: keep DB/injected order. Otherwise platform rank.
        // resolveLanguageItems(installed, allowlist) loads ONLY those codes from Locals —
        // never full installed catalog / Symfony global Locales files.
        try {
            $items = LanguageSelect::resolveLanguageItems($displayLocale, 'installed', $wantedOrder);
        } catch (\Throwable) {
            $items = [];
        }

        $byCode = [];
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $code = \trim((string)($item['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $displayName = (string)($item['display_name'] ?? ($item['name'] ?? $code));
            $tagLabel = (string)($item['tag_label'] ?? $displayName);
            $byCode[$code] = [
                'code' => $code,
                'name' => $displayName,
                'display_name' => $displayName,
                'tag_label' => $tagLabel,
                'self_name' => (string)($item['self_name'] ?? ''),
                'reference_name' => (string)($item['reference_name'] ?? ''),
                'flag' => (string)($item['flag'] ?? ''),
                'country_code' => (string)($item['country_code'] ?? ''),
                'country_name' => (string)($item['country_name'] ?? ''),
                'search_terms' => (string)($item['search_terms'] ?? ($item['search'] ?? '')),
            ];
        }

        if ($preserveExplicitOrder) {
            $ordered = [];
            foreach ($wantedOrder as $code) {
                if (isset($byCode[$code])) {
                    $ordered[$code] = $byCode[$code];
                }
            }
            foreach ($byCode as $code => $row) {
                if (!isset($ordered[$code])) {
                    $ordered[$code] = $row;
                }
            }

            return $ordered;
        }

        // Platform / curated heat only when no explicit website/store/channel order.
        return LocaleDisplayRankService::sortLanguageMap($byCode);
    }

    private static function normalizeOptionalInt(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (\is_bool($raw)) {
            return null;
        }
        if (\is_int($raw)) {
            return $raw;
        }
        if (\is_float($raw)) {
            return (int)$raw;
        }
        if (\is_string($raw) && \is_numeric(\trim($raw))) {
            return (int)\trim($raw);
        }

        return null;
    }

    private static function normalizeOptionalBool(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (\is_bool($raw)) {
            return $raw;
        }
        $value = \strtolower(\trim((string)$raw));
        if (\in_array($value, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (\in_array($value, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $languages
     * @return list<array{country_code: string, country_name: string, languages: array<string, array<string, mixed>>}>
     */
    private static function groupLanguagesByCountry(
        array $languages,
        string $displayLocale,
        string $currentCode = '',
    ): array {
        if ($languages === []) {
            return [];
        }

        // Caller order is LocaleDisplayRankService order (membership still website/inject allowlist).
        // Items already carry country_* from buildLanguagesFromCodes (Locals + countries DB).
        // NEVER reload LanguageSelect::getLanguageItems() here — that materializes the full
        // installed (or worse, global Locales) catalog and re-loads Intl resource files.
        $ordered = [];
        foreach ($languages as $code => $language) {
            $code = \trim((string)$code);
            if ($code === '') {
                continue;
            }
            $language = \is_array($language) ? $language : [];
            $language['code'] = $code;
            if (empty($language['country_code'])) {
                $parts = \preg_split('/[-_]/', $code, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $last = \end($parts);
                if (\is_string($last) && \strlen($last) === 2) {
                    $language['country_code'] = \strtoupper($last);
                }
            }
            $ordered[$code] = $language;
        }

        $groups = [];
        $groupIndexes = [];
        foreach ($ordered as $code => $language) {
            $countryCode = \strtoupper(\trim((string)($language['country_code'] ?? '')));
            $countryName = \trim((string)($language['country_name'] ?? ''));
            if ($countryName === '') {
                $countryName = $countryCode !== '' ? $countryCode : self::translateChrome('未分组国家', $displayLocale);
            }
            $groupKey = \strtolower($countryCode . '|' . $countryName);
            if (!isset($groupIndexes[$groupKey])) {
                $groupIndexes[$groupKey] = \count($groups);
                $groups[] = [
                    'country_code' => $countryCode,
                    'country_name' => $countryName,
                    'languages' => [],
                ];
            }
            $groups[$groupIndexes[$groupKey]]['languages'][(string)$code] = $language;
        }

        return self::prioritizeCurrentLanguageGroup($groups, $currentCode);
    }

    /**
     * Pin the current locale's country group (and the locale itself) to the top.
     *
     * Catalog order alone sorts by localized country names; under zh_Hans_CN that
     * puts 中国 before 印度 even when the visitor is already on bn_IN / as_IN.
     *
     * @param list<array{country_code: string, country_name: string, languages: array<string, array<string, mixed>>}> $groups
     * @return list<array{country_code: string, country_name: string, languages: array<string, array<string, mixed>>}>
     */
    private static function prioritizeCurrentLanguageGroup(array $groups, string $currentCode): array
    {
        $currentCode = \strtolower(\str_replace('-', '_', \trim($currentCode)));
        if ($currentCode === '' || $groups === []) {
            return $groups;
        }

        $currentGroupIndex = null;
        $currentLanguageCode = '';
        foreach ($groups as $index => $group) {
            foreach ((array)($group['languages'] ?? []) as $code => $_language) {
                $normalized = \strtolower(\str_replace('-', '_', \trim((string)$code)));
                if ($normalized === $currentCode) {
                    $currentGroupIndex = $index;
                    $currentLanguageCode = (string)$code;
                    break 2;
                }
            }
        }
        if ($currentGroupIndex === null) {
            return $groups;
        }

        $currentGroup = $groups[$currentGroupIndex];
        $languages = (array)($currentGroup['languages'] ?? []);
        if ($currentLanguageCode !== '' && isset($languages[$currentLanguageCode]) && \count($languages) > 1) {
            $pinned = [$currentLanguageCode => $languages[$currentLanguageCode]];
            unset($languages[$currentLanguageCode]);
            $currentGroup['languages'] = $pinned + $languages;
        }

        if ($currentGroupIndex === 0) {
            $groups[0] = $currentGroup;
            return $groups;
        }

        unset($groups[$currentGroupIndex]);
        return \array_values(\array_merge([$currentGroup], $groups));
    }

    /**
     * Fingerprint of backend switcher locale catalog for chrome/output cache keys.
     */
    public static function backendLocaleCatalogFingerprint(): string
    {
        try {
            /** @var ActiveLocaleCodeProvider $activeLocaleCodeProvider */
            $activeLocaleCodeProvider = ObjectManager::getInstance(ActiveLocaleCodeProvider::class);
            $codes = $activeLocaleCodeProvider->getInstalledActiveCodes();
        } catch (\Throwable) {
            $codes = [];
        }
        $normalized = [];
        foreach ($codes as $code) {
            $code = \strtolower(\trim((string)$code));
            if ($code !== '') {
                $normalized[$code] = true;
            }
        }
        $keys = \array_keys($normalized);
        \sort($keys);

        return \sha1(DictionaryCacheNamespace::cacheKey(\implode('|', $keys)));
    }

    /**
     * @deprecated Prefer LocaleCatalogScopeResolver + buildLanguagesFromCodes.
     * Empty website language sets must not fall back to the global catalog.
     *
     * @param array<string, mixed> $welineLanguages
     * @return array<string, mixed>
     */
    private static function filterFrontendLanguages(array $welineLanguages, int $websiteId): array
    {
        $websiteLanguageCodes = [];
        try {
            if (\class_exists(\Weline\Framework\Runtime\StorefrontRenderContextReader::class)) {
                $ctx = \Weline\Framework\Runtime\StorefrontRenderContextReader::get();
                if ($ctx instanceof \Weline\Framework\Runtime\StorefrontRenderContext
                    && $ctx->websiteId === $websiteId
                ) {
                    $active = $ctx->localeCatalog['active'] ?? [];
                    if (\is_array($active) && $active !== []) {
                        $websiteLanguageCodes = \array_values(\array_map('strval', $active));
                    }
                }
            }
        } catch (\Throwable) {
        }
        if ($websiteLanguageCodes === []) {
            $websiteLanguageCodes = w_query('websites', 'getWebsiteLanguageCodes', ['website_id' => $websiteId]);
        }
        if (!is_array($websiteLanguageCodes) || $websiteLanguageCodes === []) {
            return [];
        }

        $allowedMap = [];
        foreach ($websiteLanguageCodes as $websiteLanguageCode) {
            $websiteLanguageCode = (string)$websiteLanguageCode;
            if ($websiteLanguageCode !== '') {
                $allowedMap[strtolower(str_replace('-', '_', $websiteLanguageCode))] = true;
            }
        }
        if ($allowedMap === []) {
            return [];
        }

        $filteredLanguages = [];
        foreach ($welineLanguages as $languageCode => $languageData) {
            $key = strtolower(str_replace('-', '_', (string)$languageCode));
            if (isset($allowedMap[$key])) {
                $filteredLanguages[$languageCode] = $languageData;
            }
        }

        return $filteredLanguages;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private static function normalizeAllowedValues(mixed $raw): array
    {
        if (\is_array($raw)) {
            $values = $raw;
        } elseif ($raw === null || $raw === '') {
            return [];
        } else {
            $raw = \trim((string)$raw);
            if ($raw !== '' && ($raw[0] === '[' || $raw[0] === '{')) {
                $decoded = \json_decode($raw, true);
                $values = (\json_last_error() === \JSON_ERROR_NONE && \is_array($decoded))
                    ? $decoded
                    : (\preg_split('/[\s,]+/', $raw, -1, \PREG_SPLIT_NO_EMPTY) ?: []);
            } else {
                $values = \preg_split('/[\s,]+/', $raw, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            }
        }
        $result = [];
        foreach ($values as $value) {
            if (\is_array($value) && isset($value['code'])) {
                $value = $value['code'];
            }
            if (!\is_scalar($value)) {
                continue;
            }
            $value = \trim((string)$value);
            if ($value === '') {
                continue;
            }
            $key = \strtolower(\str_replace('-', '_', $value));
            if (isset($result[$key])) {
                continue;
            }
            $result[$key] = $value;
        }

        return \array_values($result);
    }

    /**
     * @param array<string, mixed> $languages
     * @param list<string> $allowedValues
     * @return array<string, mixed>
     */
    private static function filterLanguagesByAllowedValues(array $languages, array $allowedValues): array
    {
        if ($allowedValues === []) {
            return $languages;
        }
        $allowedMap = [];
        foreach ($allowedValues as $code) {
            $allowedMap[\strtolower(\str_replace('-', '_', $code))] = true;
        }
        $filtered = [];
        foreach ($languages as $languageCode => $languageData) {
            $key = \strtolower(\str_replace('-', '_', (string)$languageCode));
            if (isset($allowedMap[$key])) {
                $filtered[$languageCode] = $languageData;
            }
        }

        return $filtered !== [] ? $filtered : $languages;
    }

    /**
     * Authoritative locale inject for pre-website / plan-owned language lists.
     * Preserves caller order and resolves labels/flags from the i18n catalog.
     *
     * @param list<string> $codes
     * @return array<string, array{code: string, name: string, flag: string, display_name?: string, reference_name?: string, english_name?: string, self_name?: string, search?: string}>
     */
    public static function buildInjectedLanguages(array $codes, string $displayLocale): array
    {
        return self::buildLanguagesFromCodes($codes, $displayLocale);
    }

    /**
     * Backend process HTML bag for the language switcher.
     * System KeyBuilder env-scopes lang/currency/website; logical holds path/UI dims.
     *
     * @param string[] $languageCodes
     * @param array<string, scalar|null> $ui
     */
    private static function buildHtmlCacheKey(
        bool $isBackendArea,
        int $websiteId,
        string $renderFor,
        string $currentCode,
        string $displayLocale,
        string $currentCurrency,
        string $currentPath,
        string $currentSearch,
        string $backendRoute,
        array $languageCodes,
        array $ui = [],
    ): string {
        $logical = \implode('|', [
            $isBackendArea ? 'backend' : ('frontend:' . $websiteId),
            $renderFor,
            $currentPath,
            self::sanitizeLanguageSearch($currentSearch),
            $backendRoute,
            \implode(',', $languageCodes),
            (string)($ui['language_request'] ?? '0'),
            (string)($ui['navigation'] ?? ''),
            (string)($ui['show_search'] ?? '0'),
            (string)($ui['label_mode'] ?? ''),
            (string)($ui['show_flag'] ?? '1'),
            (string)($ui['lazy_panel'] ?? '0'),
            (string)($ui['markup'] ?? ''),
            (string)($ui['mount'] ?? ''),
            (string)($ui['inst'] ?? ''),
        ]);

        return KeyBuilder::buildEnvironmentScoped(
            'i18n.language_switcher.html',
            $logical,
            [
                'cache_version' => '20261013-lang-switcher-env-scoped-v2',
                'dictionary_version' => DictionaryCacheNamespace::fingerprint(\array_values(\array_unique([
                    $currentCode,
                    $displayLocale,
                    ...\Weline\Framework\Cache\StorefrontCacheKeyContext::currentOrRequestFence()->translationLocales,
                ]))),
                'translation_locales' => \Weline\Framework\Cache\StorefrontCacheKeyContext::currentOrRequestFence()->translationLocales,
                'display' => $displayLocale,
                // Pin rendered lang/currency so bag matches hrefs if State drifts.
                'lang' => $currentCode,
                'currency' => $currentCurrency,
            ],
            [
                'area_route' => false,
            ],
        );
    }

    /**
     * Translate switcher chrome copy from Weline_I18n module CSV for a locale.
     *
     * WLS Phrase layers only load the current request module CSV; Admin/Theme
     * pages therefore miss I18n-owned strings when using __() alone.
     */
    private static function translateChrome(string $source, string $locale): string
    {
        $source = \trim($source);
        if ($source === '') {
            return '';
        }
        $locale = \trim($locale) !== '' ? \trim($locale) : 'zh_Hans_CN';
        $dictionary = self::loadChromeDictionary($locale);
        if (isset($dictionary[$source]) && $dictionary[$source] !== '') {
            return $dictionary[$source];
        }
        // 官方框架模块 CSV Git 瘦身仅 zh/en；非中英语种 chrome 走全局词典预取（WLS 热路径不读整本 language 包）。
        // 调用方须先 Parser::prefetchWords($chromeSources) 批量预取；禁止此处单词语 prefetch（N× exact_dictionary_batch）。
        try {
            $prefetched = \trim((string)(Parser::getPrefetchedGlobalWord($locale, $source) ?? ''));
            if ($prefetched !== '') {
                return $prefetched;
            }
            // locale chain：批量预取可能只命中 en_US 层。
            foreach (['en_US', 'zh_Hans_CN'] as $fallbackLocale) {
                if ($fallbackLocale === $locale) {
                    continue;
                }
                $prefetched = \trim((string)(Parser::getPrefetchedGlobalWord($fallbackLocale, $source) ?? ''));
                if ($prefetched !== '') {
                    return $prefetched;
                }
            }
        } catch (\Throwable) {
        }
        try {
            $fallback = (string)__($source);
            if ($fallback !== '') {
                return $fallback;
            }
        } catch (\Throwable) {
        }

        return $source;
    }

    /**
     * @return array<string, string>
     */
    private static function loadChromeDictionary(string $locale): array
    {
        $cacheKey = DictionaryCacheNamespace::cacheKey($locale, [$locale]);
        if (isset(DictionaryCacheNamespace::processBag(self::BAG_CHROME_DICTIONARY, self::$chromeDictionaryCache, 256, [$locale])[$cacheKey])) {
            return DictionaryCacheNamespace::processBag(self::BAG_CHROME_DICTIONARY, self::$chromeDictionaryCache, 256, [$locale])[$cacheKey];
        }

        $path = \dirname(__DIR__) . '/i18n/' . $locale . '.csv';
        if (!\is_file($path)) {
            return DictionaryCacheNamespace::processBag(self::BAG_CHROME_DICTIONARY, self::$chromeDictionaryCache, 256, [$locale])[$cacheKey] = [];
        }

        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            return DictionaryCacheNamespace::processBag(self::BAG_CHROME_DICTIONARY, self::$chromeDictionaryCache, 256, [$locale])[$cacheKey] = [];
        }

        $words = [];
        try {
            while (($row = \fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if (!isset($row[0], $row[1])) {
                    continue;
                }
                $key = \trim((string)$row[0]);
                $value = \trim((string)$row[1]);
                if ($key === '' || $value === '') {
                    continue;
                }
                $words[$key] = $value;
            }
        } finally {
            \fclose($handle);
        }

        return DictionaryCacheNamespace::processBag(self::BAG_CHROME_DICTIONARY, self::$chromeDictionaryCache, 256, [$locale])[$cacheKey] = $words;
    }

    /**
     * @param array<string, array<string, mixed>> $languages
     * @return array{locales: string, countries: string}
     */
    private static function buildSupportedScopeAttributes(array $languages): array
    {
        $locales = [];
        $countries = [];
        foreach ($languages as $code => $language) {
            $locale = \trim(\str_replace('-', '_', (string)$code));
            if ($locale !== '') {
                $locales[$locale] = true;
            }
            if (!\is_array($language)) {
                $language = [];
            }
            $country = self::resolveLanguageCountryCode($language, (string)($language['country_code'] ?? ''));
            if ($country !== '') {
                $countries[$country] = true;
            }
        }
        $localeList = \array_keys($locales);
        \sort($localeList, \SORT_STRING);
        $countryList = \array_keys($countries);
        \sort($countryList, \SORT_STRING);

        return [
            'locales' => \implode(',', $localeList),
            'countries' => \implode(',', $countryList),
        ];
    }

    /**
     * Lazy panel: supported-locale attrs from scope codes without building full language rows.
     *
     * @param list<string> $codes
     * @return array{locales: string, countries: string}
     */
    private static function buildSupportedScopeAttributesFromCodes(array $codes): array
    {
        $locales = [];
        foreach ($codes as $code) {
            $locale = \trim(\str_replace('-', '_', (string)$code));
            if ($locale !== '') {
                $locales[$locale] = true;
            }
        }
        $localeList = \array_keys($locales);
        \sort($localeList, \SORT_STRING);

        return [
            'locales' => \implode(',', $localeList),
            'countries' => '',
        ];
    }

    /**
     * Storefront lazy panel: HotCache-backed catalog → option group HTML (no chrome shell).
     *
     * @param array<string, mixed> $params
     * @return array{html: string, current_code: string, display_locale: string, group_count: int, option_count: int}
     */
    public static function renderLazyPanelCatalog(array $params = []): array
    {
        return \Weline\Framework\Runtime\TraceGate::measurePhase(
            'i18n.language_switcher.lazy_panel',
            static function () use ($params): array {
                $websiteId = self::normalizeOptionalInt($params['website_id'] ?? null);
                $currentOverride = \trim((string)($params['current'] ?? $params['current_locale'] ?? ''));
                $displayOverride = \trim((string)($params['display_locale_code'] ?? $params['display_locale'] ?? ''));
                $isBackendArea = false;
                try {
                    $request = ObjectManager::getInstance(Request::class);
                    $isBackendArea = self::resolveIsBackendArea($request instanceof Request ? $request : null);
                    if ($websiteId === null) {
                        $websiteId = (int)($request->getData('website_id') ?? 0);
                    }
                } catch (\Throwable) {
                    $websiteId = $websiteId ?? 0;
                }
                try {
                    $contextWebsiteId = \Weline\Framework\Runtime\RequestContext::getWelineWebsiteId();
                    if ($contextWebsiteId !== null && ($websiteId === null || (int)$websiteId === 0)) {
                        $websiteId = (int)$contextWebsiteId;
                    }
                } catch (\Throwable) {
                }

                /** @var LocaleCatalogScopeResolver $scopeResolver */
                $scopeResolver = ObjectManager::getInstance(LocaleCatalogScopeResolver::class);
                $scope = $scopeResolver->resolve(
                    $isBackendArea,
                    (int)($websiteId ?? 0),
                    [],
                    $currentOverride !== '' ? $currentOverride : null,
                    null,
                    $websiteId,
                );
                $displayLocale = $displayOverride !== '' ? $displayOverride : $scope->displayLocale;
                $currentCode = $scope->currentCode;
                $showFlag = self::normalizeOptionalBool($params['show_flag'] ?? null) ?? true;
                $languages = self::buildLanguagesFromScope($scope, $displayLocale);
                $groups = self::groupLanguagesByCountry($languages, $displayLocale, $currentCode);
                $labelUngrouped = self::translateChrome('未分组国家', $displayLocale);
                $switcherId = 'weline-i18n-lazy-' . \substr(\sha1($displayLocale . '|' . $currentCode), 0, 12);
                $html = self::buildPanelListGroupsHtml(
                    $groups,
                    $switcherId,
                    $currentCode,
                    '/',
                    '',
                    // 惰性目录以 '/' 为种子路径、由前端按真实 location 重建链接；
                    // 这里的 fallback 应取“当前货币”（用于保留），省略判据仍走
                    // defaultCurrency()（站点真实默认）——二者不得混用。
                    WelineEnv::getCurrency() ?: self::defaultCurrency(),
                    '',
                    $labelUngrouped,
                    $showFlag,
                );
                $optionCount = 0;
                foreach ($groups as $group) {
                    $optionCount += \count((array)($group['languages'] ?? []));
                }

                return [
                    'html' => $html,
                    'current_code' => $currentCode,
                    'display_locale' => $displayLocale,
                    'group_count' => \count($groups),
                    'option_count' => $optionCount,
                ];
            },
        );
    }

    /**
     * Unsupported path language: the same searchable switcher, as a dialog.
     * Options are the website catalog already resolved for this request.
     *
     * @param list<array{country_code?: string, country_name?: string, languages?: array<string, array<string, mixed>>}> $languageGroups
     */
    private static function buildUnsupportedLanguageDialogHtml(
        string $switcherId,
        string $panelId,
        string $displayLocale,
        string $currentCode,
        string $searchPlaceholder,
        string $labelNoMatch,
        string $labelClose,
        string $labelUngrouped,
        string $title,
        string $dialogLabel,
        array $languageGroups,
        string $currentPath,
        string $currentSearch,
        string $currentCurrency,
        string $backendRoute,
        int $websiteId,
        string $navigation,
        string $supportedLocales,
        string $supportedCountries,
        string $websiteMount,
        bool $columnOnly = false,
        bool $showFlag = true,
    ): string {
        $dialogId = $switcherId . '-dialog';
        $titleId = $switcherId . '-title';
        $safe = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $list = self::buildPanelListGroupsHtml(
            $languageGroups,
            $switcherId,
            $currentCode,
            $currentPath,
            $currentSearch,
            $currentCurrency,
            $backendRoute,
            $labelUngrouped,
            $showFlag,
        );
        $menu = '<div class="w-language-switcher"'
            . ' data-w-component="language-switcher"'
            . ' data-i18n-switcher data-i18n-switcher-id="' . $safe($switcherId) . '"'
            . ' data-i18n-surface="dialog"'
            . ' data-i18n-navigation="' . $safe($navigation) . '"'
            . ' data-i18n-supported-locales="' . $safe($supportedLocales) . '"'
            . ' data-i18n-supported-countries="' . $safe($supportedCountries) . '"'
            . ' data-i18n-display-locale="' . $safe($displayLocale) . '"'
            . ' data-i18n-current-locale="' . $safe($currentCode) . '"'
            . ' data-i18n-show-flag="' . ($showFlag ? '1' : '0') . '"'
            . ' data-website-id="' . $websiteId . '"'
            . ' data-website-mount="' . $safe($websiteMount) . '">'
            . '<div id="' . $safe($panelId) . '" class="w-language-switcher__menu" data-w-menu-panel'
            . ' role="menu" aria-label="' . $safe($dialogLabel) . '">';
        if ($searchPlaceholder !== '') {
            $menu .= '<div class="w-language-switcher__search-wrap">'
                . '<input class="w-input w-language-switcher__search" type="search"'
                . ' placeholder="' . $safe($searchPlaceholder) . '"'
                . ' autocomplete="off" data-w-language-search'
                . ' aria-label="' . $safe($searchPlaceholder) . '"></div>';
        }
        $menu .= '<div class="w-language-switcher__list" data-w-language-list>'
            . '<p class="w-language-switcher__empty" data-w-language-empty hidden>'
            . $safe($labelNoMatch)
            . '</p>'
            . $list
            . '</div></div></div>';
        if ($columnOnly) {
            return $menu;
        }

        return '<dialog id="' . $safe($dialogId) . '"'
            . ' class="w-dialog" data-w-component="dialog" data-size="md"'
            . ' data-i18n-unsupported-lang'
            . ' aria-labelledby="' . $safe($titleId) . '">'
            . '<header class="w-dialog__header">'
            . '<h2 id="' . $safe($titleId) . '" class="w-dialog__title">' . $safe($title) . '</h2>'
            . '<button type="button" class="w-button" data-tone="quiet" data-size="sm"'
            . ' data-w-action="dialog.close" data-w-close'
            . ' aria-label="' . $safe($labelClose) . '">'
            . '<w-icon name="close" size="sm"></w-icon></button>'
            . '</header>'
            . '<div class="w-dialog__body">'
            . $menu
            . '</div></dialog>';
    }

    /**
     * @param list<array{country_code?: string, country_name?: string, languages?: array<string, array<string, mixed>>}> $languageGroups
     */
    private static function buildPanelListGroupsHtml(
        array $languageGroups,
        string $switcherId,
        string $currentCode,
        string $currentPath,
        string $currentSearch,
        string $currentCurrency,
        string $backendRoute,
        string $labelUngrouped,
        bool $showFlag = true,
    ): string {
        $chunks = [];
        foreach ($languageGroups as $groupIndex => $languageGroup) {
            $countryNameRaw = (string)($languageGroup['country_name'] ?? $labelUngrouped);
            $countryCodeRaw = (string)($languageGroup['country_code'] ?? '');
            $groupId = $switcherId . '-group-' . (int)$groupIndex;
            $chunks[] = '            <div class="w-language-switcher__group" role="group" aria-labelledby="'
                . htmlspecialchars($groupId, ENT_QUOTES, 'UTF-8') . '">';
            $chunks[] = '                <div id="' . htmlspecialchars($groupId, ENT_QUOTES, 'UTF-8')
                . '" class="w-menu__header w-language-switcher__group-label"><span>'
                . htmlspecialchars($countryNameRaw, ENT_QUOTES, 'UTF-8') . '</span><small>'
                . htmlspecialchars($countryCodeRaw, ENT_QUOTES, 'UTF-8') . '</small></div>';

            foreach ((array)($languageGroup['languages'] ?? []) as $code => $language) {
                $code = (string)$code;
                if (!\is_array($language)) {
                    $language = [];
                }
                $nameRaw = (string)($language['display_name'] ?? ($language['name'] ?? $code));
                $selfName = \trim((string)($language['self_name'] ?? ''));
                $referenceName = \trim((string)($language['reference_name'] ?? ($language['english_name'] ?? '')));
                $metaParts = [$code];
                $metaSecondary = $selfName !== '' ? $selfName : $referenceName;
                if ($metaSecondary !== '' && $metaSecondary !== $nameRaw && !\in_array($metaSecondary, $metaParts, true)) {
                    $metaParts[] = $metaSecondary;
                }
                if ($countryNameRaw !== '' && $countryNameRaw !== $nameRaw && !\in_array($countryNameRaw, $metaParts, true)) {
                    $metaParts[] = $countryNameRaw;
                }
                $active = $currentCode === $code;
                $href = self::buildLanguageHref(
                    $currentPath,
                    $currentSearch,
                    $code,
                    $currentCurrency,
                    $backendRoute,
                );
                $searchBlob = \trim(\implode(' ', \array_filter([
                    (string)($language['search_terms'] ?? ''),
                    $nameRaw,
                    $selfName,
                    $referenceName,
                    $code,
                    $countryNameRaw,
                    $countryCodeRaw,
                ], static fn(string $part): bool => $part !== '')));
                $chunks[] = '                <a class="w-menu__item w-language-switcher__option"'
                    . ' role="menuitemradio" aria-checked="' . ($active ? 'true' : 'false') . '"'
                    . ' data-state="' . ($active ? 'active' : 'idle') . '"'
                    . ' data-i18n-authoritative-href="1" data-language-option="1"'
                    . ' data-w-search="' . htmlspecialchars(\mb_strtolower($searchBlob), ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-lang="' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '"'
                    . ' href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">'
                    . ($showFlag
                        ? CountryFlagMarkup::placeholderHtml(self::resolveLanguageCountryCode($language, $countryCodeRaw))
                        : '')
                    . '<span class="w-language-switcher__copy"><strong>'
                    . htmlspecialchars($nameRaw, ENT_QUOTES, 'UTF-8') . '</strong><small>'
                    . htmlspecialchars(\implode(' | ', $metaParts), ENT_QUOTES, 'UTF-8')
                    . '</small></span></a>';
            }
            $chunks[] = '            </div>';
        }

        return \implode("\n", $chunks);
    }

    /**
     * @param array<string, mixed> $language
     */
    private static function resolveLanguageCountryCode(array $language, string $fallback = ''): string
    {
        $candidates = [
            (string)($language['country_code'] ?? ''),
            $fallback,
        ];
        $locale = (string)($language['code'] ?? '');
        if ($locale !== '') {
            $parts = \explode('_', \str_replace('-', '_', $locale));
            $last = (string)\end($parts);
            if (\preg_match('/^[A-Za-z]{2}$/', $last) === 1) {
                $candidates[] = $last;
            }
        }
        foreach ($candidates as $candidate) {
            $normalized = CountryFlagMarkup::normalizeCountryCode($candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    /**
     * @deprecated Storefront chrome uses CountryFlagMarkup::placeholderHtml + binquery.
     */
    private static function sanitizeInlineFlagMarkup(string $markup): string
    {
        return \Weline\Framework\Runtime\TraceGate::measurePhase('i18n.language_switcher.flag', static function () use ($markup): string {
            if ($markup === '') {
                return '';
            }

            $markup = (string)preg_replace('/<\\?xml[^?]*\\?>/i', '', $markup);
            $code = CountryFlagMarkup::detectCountryCodeFromMarkup($markup);

            return CountryFlagMarkup::placeholderHtml($code ?? '');
        });
    }

    private static function resolveCurrentSearch(Request $request): string
    {
        $queryString = trim((string)($request->getServer('QUERY_STRING') ?? ''), '?');
        if ($queryString === '') {
            $query = $request->getQuery();
            if (is_array($query) && $query !== []) {
                $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
        }

        return $queryString !== '' ? '?' . $queryString : '';
    }

    /**
     * Visitor-facing path for language hrefs after URL rewrite.
     *
     * Prefer PageBuilder handle / origin URI over the internal controller path.
     *
     * @return array{path: string, search: string}
     */
    private static function resolvePublicFrontendRoute(Request $request): array
    {
        $path = self::resolvePublicFrontendPath($request);
        // Friendly rewrites never need internal page_id on language switches.
        return [
            'path' => $path !== '' ? $path : '/',
            'search' => '',
        ];
    }

    private static function resolvePublicFrontendPath(Request $request): string
    {
        $handle = trim((string)$request->getGet('handle', ''));
        $pageId = (int)$request->getGet('page_id', 0);
        if ($handle === '') {
            try {
                $handle = trim((string)WelineEnv::getGet('handle', ''));
            } catch (\Throwable) {
                $handle = '';
            }
        }
        if ($pageId <= 0) {
            try {
                $pageId = (int)WelineEnv::getGet('page_id', 0);
            } catch (\Throwable) {
                $pageId = 0;
            }
        }

        if ($handle === '' && $pageId > 0 && class_exists(\GuoLaiRen\PageBuilder\Model\Page::class)) {
            try {
                /** @var \GuoLaiRen\PageBuilder\Model\Page $pageModel */
                $pageModel = ObjectManager::getInstance(\GuoLaiRen\PageBuilder\Model\Page::class);
                $page = clone $pageModel;
                $page->load($pageId);
                if ($page->getId()) {
                    $handle = trim((string)$page->getData(\GuoLaiRen\PageBuilder\Model\Page::schema_fields_HANDLE));
                    if ((string)$page->getData(\GuoLaiRen\PageBuilder\Model\Page::schema_fields_TYPE)
                        === \GuoLaiRen\PageBuilder\Model\Page::TYPE_HOME
                    ) {
                        return '/';
                    }
                }
            } catch (\Throwable) {
            }
        }

        if ($handle !== '') {
            $normalizedHandle = strtolower($handle);
            if (in_array($normalizedHandle, ['index', 'home', 'ai-site'], true)) {
                return '/';
            }
            try {
                $websiteId = (int)(RequestContext::getWelineWebsiteId()
                    ?: $request->getServer('WELINE_WEBSITE_ID')
                    ?: 0);
                if ($websiteId > 0 && class_exists(\GuoLaiRen\PageBuilder\Model\Page::class)) {
                    /** @var \GuoLaiRen\PageBuilder\Model\Page $pageModel */
                    $pageModel = ObjectManager::getInstance(\GuoLaiRen\PageBuilder\Model\Page::class);
                    $page = clone $pageModel;
                    $page->clear()
                        ->where(\GuoLaiRen\PageBuilder\Model\Page::schema_fields_WEBSITE_ID, $websiteId)
                        ->where(\GuoLaiRen\PageBuilder\Model\Page::schema_fields_HANDLE, $handle)
                        ->find()
                        ->fetch();
                    if ($page->getId()
                        && (string)$page->getData(\GuoLaiRen\PageBuilder\Model\Page::schema_fields_TYPE)
                            === \GuoLaiRen\PageBuilder\Model\Page::TYPE_HOME
                    ) {
                        return '/';
                    }
                }
            } catch (\Throwable) {
            }

            return '/' . ltrim($handle, '/');
        }

        $candidates = [
            (string)($request->getServer('WELINE_ORIGIN_REQUEST_URI') ?? ''),
            (string)($request->getServer('ORIGIN_REQUEST_URI') ?? ''),
            (string)WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', ''),
            (string)WelineEnv::server('ORIGIN_REQUEST_URI', ''),
            (string)WelineEnv::get('origin_request_uri', ''),
            (string)($request->getServer('REQUEST_URI') ?? ''),
            (string)WelineEnv::server('REQUEST_URI', ''),
            (string)WelineEnv::get('request.uri', ''),
        ];

        $toPath = static function (string $candidate): string {
            $uri = trim($candidate);
            if ($uri === '') {
                return '';
            }
            if (str_contains($uri, '://')) {
                $parsed = parse_url($uri, PHP_URL_PATH);
                $uri = is_string($parsed) ? $parsed : '';
            } else {
                $parsed = parse_url($uri, PHP_URL_PATH);
                if (is_string($parsed) && $parsed !== '') {
                    $uri = $parsed;
                } else {
                    $uri = strtok($uri, '?') ?: $uri;
                }
            }

            return trim(str_replace('\\', '/', (string)$uri), '/');
        };

        $isInternalPageBuilderPath = static function (string $path): bool {
            $normalized = strtolower(trim($path, '/'));

            return $normalized === 'pagebuilder/frontend/page'
                || str_starts_with($normalized, 'pagebuilder/frontend/page/');
        };

        foreach ($candidates as $candidate) {
            $path = $toPath($candidate);
            if ($path === '') {
                if (trim($candidate) !== '') {
                    return '/';
                }
                continue;
            }
            if ($isInternalPageBuilderPath($path)) {
                continue;
            }

            $segments = array_values(array_filter(
                explode('/', $path),
                static fn(string $segment): bool => $segment !== ''
            ));
            try {
                $localization = State::resolveLocalizationFromPathSegments($segments);
                $remaining = is_array($localization['remaining'] ?? null)
                    ? $localization['remaining']
                    : $segments;
            } catch (\Throwable) {
                $remaining = $segments;
            }

            $remainingPath = implode('/', array_map('strval', $remaining));
            if ($isInternalPageBuilderPath($remainingPath)) {
                return '/';
            }

            $storefrontPath = $remaining === [] ? '/' : '/' . $remainingPath;
            // Live-preview origin keeps /~preview/{token}/… — peel before mount strip so
            // language hrefs never treat the token as a storefront route segment.
            $storefrontPath = self::peelLivePreviewMountFromPath($storefrontPath)['path'];

            return self::stripWebsiteMountFromStorefrontPath($storefrontPath, $request);
        }

        $fallback = (string)($request->getUrlPath() ?: '/');
        if ($isInternalPageBuilderPath(trim($fallback, '/'))) {
            return '/';
        }

        $fallback = self::peelLivePreviewMountFromPath($fallback !== '' ? $fallback : '/')['path'];

        return self::stripWebsiteMountFromStorefrontPath(
            $fallback !== '' ? $fallback : '/',
            $request
        );
    }

    /**
     * Website mount sub_path (e.g. aisite_accept_ok) must not appear in the
     * storefront-relative path used for language hrefs — otherwise locale
     * builders emit /hi_IN/aisite_accept_ok and mount prefixers double it.
     *
     * Request-bound WELINE_WEBSITE_URL / website_url is authoritative, including
     * an empty mount on the default (bare-host) site. Never let a sticky
     * WELINE_WEBSITE_URL cookie from a prior /~site/{code} visit win.
     */
    private static function resolveWebsiteMountPath(?Request $request = null): string
    {
        $requestBound = [
            $request instanceof Request ? (string)($request->getServer('WELINE_WEBSITE_URL') ?? '') : '',
            (string)WelineEnv::server('WELINE_WEBSITE_URL', ''),
            (string)WelineEnv::get('website_url', ''),
            (string)WelineEnv::serverOrGlobal('WELINE_WEBSITE_URL', ''),
        ];
        $hasRequestWebsiteUrl = false;
        foreach ($requestBound as $boundUrl) {
            if (trim((string)$boundUrl) !== '') {
                $hasRequestWebsiteUrl = true;
                break;
            }
        }

        if ($hasRequestWebsiteUrl) {
            try {
                $fromUrl = \Weline\Framework\Http\Url::resolveCurrentWebsiteMountPath();
                if ($fromUrl !== '') {
                    return trim($fromUrl, '/');
                }
            } catch (\Throwable) {
            }
            // First non-empty request-bound URL wins — empty path => empty mount.
            foreach ($requestBound as $websiteUrl) {
                $websiteUrl = trim((string)$websiteUrl);
                if ($websiteUrl === '') {
                    continue;
                }

                return self::extractMountFromWebsiteUrlCandidate($websiteUrl);
            }

            return '';
        }

        // No request-bound website URL: cookie then URI recovery (blog edge).
        $candidates = [];
        try {
            $cookie = (string)(\Weline\Framework\Http\Cookie::get('WELINE_WEBSITE_URL') ?? '');
            if ($cookie !== '') {
                $candidates[] = $cookie;
            }
        } catch (\Throwable) {
        }
        foreach ($candidates as $websiteUrl) {
            $websiteUrl = trim((string)$websiteUrl);
            if ($websiteUrl === '') {
                continue;
            }
            $mount = self::extractMountFromWebsiteUrlCandidate($websiteUrl);
            if ($mount !== '') {
                return $mount;
            }
        }

        // Blog / reserved routes sometimes lose WELINE_WEBSITE_URL path; recover from
        // the origin URI when the first segment is a mount followed by storefront tail.
        $uri = $request instanceof Request
            ? (string)($request->getServer('WELINE_ORIGIN_REQUEST_URI')
                ?: $request->getServer('REQUEST_URI')
                ?: '')
            : (string)(WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', '')
                ?: WelineEnv::serverOrGlobal('REQUEST_URI', ''));
        $uriPath = (string)(parse_url($uri, PHP_URL_PATH) ?: '');
        $segments = array_values(array_filter(
            explode('/', trim(str_replace('\\', '/', $uriPath), '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        if ($segments === []) {
            return '';
        }
        $first = (string)$segments[0];
        $langPattern = '/^[a-z]{2}_[A-Za-z]{2,}(?:_[A-Z]{2})?$/i';
        if (preg_match($langPattern, $first) === 1 || preg_match('/^[A-Z]{3}$/', $first) === 1) {
            return '';
        }
        if (preg_match('/^[a-zA-Z0-9_-]{2,64}$/', $first) !== 1) {
            return '';
        }
        $rest = array_slice($segments, 1);
        foreach ($rest as $segment) {
            $seg = (string)$segment;
            if (preg_match($langPattern, $seg) === 1
                || preg_match('/^[A-Z]{3}$/', $seg) === 1
                || in_array(strtolower($seg), ['blog', 'about', 'contact', 'privacy', 'terms'], true)
            ) {
                return $first;
            }
        }

        return '';
    }

    /**
     * Extract mount path from a website URL / path / bare code candidate.
     * Bare host (empty path) returns '' — that is the default-site mount.
     */
    private static function extractMountFromWebsiteUrlCandidate(string $websiteUrl): string
    {
        $websiteUrl = trim($websiteUrl);
        if ($websiteUrl === '') {
            return '';
        }
        $path = '';
        if (str_contains($websiteUrl, '://')) {
            $parsed = parse_url($websiteUrl, PHP_URL_PATH);
            $path = is_string($parsed) ? $parsed : '';
        } elseif (str_starts_with($websiteUrl, '/')) {
            $path = $websiteUrl;
        } elseif (preg_match('/^[a-zA-Z0-9_-]{2,64}$/', $websiteUrl) === 1) {
            return $websiteUrl;
        }

        return trim(str_replace('\\', '/', $path), '/');
    }

    private static function stripWebsiteMountFromStorefrontPath(string $path, ?Request $request = null): string
    {
        $mount = self::resolveWebsiteMountPath($request);
        if ($mount === '') {
            return $path !== '' ? $path : '/';
        }

        $segments = array_values(array_filter(
            explode('/', trim(str_replace('\\', '/', $path), '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        $mountSegments = array_values(array_filter(
            explode('/', trim(str_replace('\\', '/', $mount), '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        // Multi-segment project-Host mounts (/~site/{code}) must peel as a prefix, not
        // only when segments[0] equals the whole "~site/grocery" string.
        while ($mountSegments !== [] && \count($segments) >= \count($mountSegments)) {
            $matches = true;
            foreach ($mountSegments as $index => $mountSegment) {
                if (\strcasecmp((string)$segments[$index], (string)$mountSegment) !== 0) {
                    $matches = false;
                    break;
                }
            }
            if (!$matches) {
                break;
            }
            $segments = \array_slice($segments, \count($mountSegments));
        }
        while ($segments !== [] && \strcasecmp((string)$segments[0], $mount) === 0) {
            \array_shift($segments);
        }

        return $segments === [] ? '/' : '/' . \implode('/', $segments);
    }

    /**
     * @return array{path: string, token: ?string}
     */
    private static function peelLivePreviewMountFromPath(string $path): array
    {
        $path = \trim(\str_replace('\\', '/', $path));
        if ($path === '') {
            return ['path' => '/', 'token' => null];
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        if (!\class_exists(\Weline\Theme\Service\ThemeLivePreviewPathMount::class)) {
            return ['path' => $path, 'token' => null];
        }
        try {
            $parsed = \Weline\Theme\Service\ThemeLivePreviewPathMount::parseFromUri($path);
        } catch (\Throwable) {
            return ['path' => $path, 'token' => null];
        }
        if ($parsed === null) {
            return ['path' => $path, 'token' => null];
        }
        $remainder = (string)($parsed['remainder'] ?? '/');
        $remainderPath = (string)(\parse_url($remainder, \PHP_URL_PATH) ?: '/');
        if ($remainderPath === '') {
            $remainderPath = '/';
        }

        return [
            'path' => $remainderPath,
            'token' => (string)($parsed['token'] ?? ''),
        ];
    }

    private static function resolveActiveLivePreviewToken(): ?string
    {
        if (!\class_exists(\Weline\Theme\Service\ThemeLivePreviewPathMount::class)) {
            return null;
        }
        $mountClass = \Weline\Theme\Service\ThemeLivePreviewPathMount::class;
        try {
            $fromContext = RequestContext::get($mountClass::REQUEST_CONTEXT_TOKEN_KEY);
            if (\is_string($fromContext) && $mountClass::isPreviewToken($fromContext)) {
                return \trim($fromContext);
            }
        } catch (\Throwable) {
        }
        try {
            $fromEnv = (string)WelineEnv::get($mountClass::ENV_TOKEN_KEY, '');
            if ($mountClass::isPreviewToken($fromEnv)) {
                return \trim($fromEnv);
            }
        } catch (\Throwable) {
        }
        try {
            $origin = (string)(WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
                ?: WelineEnv::server('REQUEST_URI', '')
                ?: WelineEnv::serverOrGlobal('WELINE_ORIGIN_REQUEST_URI', '')
                ?: WelineEnv::serverOrGlobal('REQUEST_URI', ''));
            $parsed = $mountClass::parseFromUri($origin);
            if ($parsed !== null && $mountClass::isPreviewToken((string)$parsed['token'])) {
                return (string)$parsed['token'];
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private static function carryLivePreviewPathOnHref(string $href): string
    {
        $token = self::resolveActiveLivePreviewToken();
        if ($token === null || $token === ''
            || !\class_exists(\Weline\Theme\Service\ThemeLivePreviewPathMount::class)
        ) {
            return $href;
        }
        try {
            return \Weline\Theme\Service\ThemeLivePreviewPathMount::prefixStorefrontUrl($href, $token);
        } catch (\Throwable) {
            return $href;
        }
    }

    /**
     * Visitor-facing language href.
     *
     * Frontend: delegates to LocalizedUrlBuilder (default currency/locale omitted).
     * Backend: always keeps locale segment; still omits default currency.
     * Non-default currency is preserved until the currency switcher changes it.
     *
     * Website mount sub_path is a fixed base ([website]/[currency?]/[lang?]/[path])
     * and must never be mixed into locale/page segment splitting.
     */
    private static function buildLanguageHref(
        string $path,
        string $search,
        string $targetLang,
        string $fallbackCurrency = 'CNY',
        string $preferredPrefix = ''
    ): string {
        $preferredPrefix = trim($preferredPrefix, '/');
        $websiteMount = self::resolveWebsiteMountPath(null);
        // Peel live-preview mount before website base — otherwise remain keeps
        // ~preview/{token} and joinWebsiteMount emits /~site/{code}/~preview/….
        $path = (string)(parse_url($path, PHP_URL_PATH) ?: $path ?: '/');
        $path = self::peelLivePreviewMountFromPath($path)['path'];
        // Peel fixed website base before any locale/currency/page splitting.
        $path = self::stripWebsiteMountFromStorefrontPath($path, null);
        $pathParts = array_values(array_filter(explode('/', $path), static fn($part) => $part !== ''));
        $langPattern = '/^[a-z]{2}_[A-Za-z]{2,}(?:_[A-Z]{2})?$/i';
        $prefixIndex = -1;
        $fallbackCurrency = strtoupper(trim($fallbackCurrency ?: 'CNY'));
        $defaultCurrency = self::defaultCurrency();
        $isCurrency = static function (string $part) use ($fallbackCurrency, $defaultCurrency): bool {
            $raw = trim($part);
            $code = strtoupper($raw);
            if (strlen($code) !== 3 || !ctype_upper($code)) {
                return false;
            }

            // Currency path segments are uppercase (CNY/USD). Lowercase route
            // tokens like "cms" must not be treated as currency.
            if ($raw !== $code
                && !State::isAllowedCurrencyCode($code)
                && $code !== $fallbackCurrency
                && $code !== $defaultCurrency
            ) {
                return false;
            }

            return State::isAllowedCurrencyCode($code)
                || $code === $fallbackCurrency
                || $code === $defaultCurrency
                || $raw === $code;
        };

        if ($preferredPrefix !== '') {
            foreach ($pathParts as $index => $part) {
                if (!$isCurrency((string)$part)
                    && !preg_match($langPattern, $part)
                    && strcasecmp($part, $preferredPrefix) === 0) {
                    $prefixIndex = $index;
                    break;
                }
            }
        }

        $prefix = $prefixIndex >= 0 ? $pathParts[$prefixIndex] : $preferredPrefix;
        $detectedCurrency = '';
        foreach ($pathParts as $part) {
            if ($isCurrency((string)$part)) {
                $detectedCurrency = strtoupper($part);
                break;
            }
        }

        $remain = [];
        foreach ($pathParts as $index => $part) {
            if ($isCurrency((string)$part) || preg_match($langPattern, $part)) {
                continue;
            }
            if ($index === $prefixIndex) {
                continue;
            }
            // Mount must never re-enter relative remain after base peel.
            if ($websiteMount !== '' && strcasecmp((string)$part, $websiteMount) === 0) {
                continue;
            }
            // Defense: never keep live-preview namespace segments in storefront remain.
            if ((string)$part === '~preview'
                || (string)$part === '~site'
                || (\class_exists(\Weline\Theme\Service\ThemeLivePreviewPathMount::class)
                    && \Weline\Theme\Service\ThemeLivePreviewPathMount::isPreviewToken((string)$part))
            ) {
                continue;
            }
            $remain[] = $part;
        }

        $currency = strtoupper($detectedCurrency ?: $fallbackCurrency ?: 'CNY');
        if ($currency !== '' && !$isCurrency($currency)) {
            $currency = '';
        }
        // Framework contract: default currency is omitted from language URLs.
        // Non-default currency stays until the currency switcher changes it.
        if ($currency === $defaultCurrency) {
            $currency = '';
        }

        $routePath = $remain === [] ? '/' : '/' . implode('/', $remain);
        $normalizedSearch = self::sanitizeLanguageSearch($search);

        $relativeHref = '';
        // Frontend: system LocalizedUrlBuilder (omits default currency + default locale).
        if ($prefix === '') {
            try {
                /** @var LocalizedUrlBuilderInterface $builder */
                $builder = ObjectManager::getInstance(LocalizedUrlBuilderInterface::class);
                $absolute = $builder->build(
                    'https://weline.local',
                    $routePath,
                    $targetLang,
                    self::defaultLanguage(),
                    $currency !== '' ? $currency : null,
                    $defaultCurrency
                );
                $builtPath = parse_url($absolute, PHP_URL_PATH);
                if (is_string($builtPath) && $builtPath !== '') {
                    $relativeHref = $builtPath;
                }
            } catch (\Throwable) {
            }
        }

        if ($relativeHref === '') {
            // Backend (or LocalizedUrlBuilder unavailable): keep locale always; omit default currency.
            $out = [];
            if ($prefix !== '') {
                $out[] = $prefix;
            }
            if ($currency !== '') {
                $out[] = $currency;
            }
            if ($targetLang !== '') {
                $out[] = $targetLang;
            }
            if ($remain !== []) {
                array_push($out, ...$remain);
            }
            $relativeHref = '/' . implode('/', $out);
        }

        // Re-attach fixed website base outside segment splitting.
        if ($prefix === '' && $websiteMount !== '') {
            $relativeHref = self::joinWebsiteMountAndRelativePath($websiteMount, $relativeHref);
        }

        // Live preview: visible href = /~preview/{token}/… (strip /~site via Theme mount).
        $relativeHref = self::carryLivePreviewPathOnHref($relativeHref);

        return $relativeHref . ($normalizedSearch !== '' ? '?' . $normalizedSearch : '');
    }

    private static function joinWebsiteMountAndRelativePath(string $mount, string $relativePath): string
    {
        $mount = trim(str_replace('\\', '/', $mount), '/');
        if ($mount === '') {
            return $relativePath !== '' ? $relativePath : '/';
        }

        $relativePath = (string)(parse_url($relativePath, PHP_URL_PATH) ?: $relativePath ?: '/');
        $segments = array_values(array_filter(
            explode('/', trim(str_replace('\\', '/', $relativePath), '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        // Fixed base must not appear inside the relative route at any position.
        $segments = array_values(array_filter(
            $segments,
            static fn(string $segment): bool => strcasecmp($segment, $mount) !== 0
        ));
        if ($segments === []) {
            return '/' . $mount . '/';
        }

        return '/' . $mount . '/' . implode('/', $segments);
    }

    private static function defaultLanguage(): string
    {
        // 与 defaultCurrency() 对称：这里回答“站点默认语言”，不是“当前请求语言”。
        // 旧实现在行快照缺失时回退到 $ctx->locale（当前请求语言），把用户选定/路径里
        // 的非默认语言误当成默认 → 语言切换器省略语言段 → 服务端再用真实默认补回，
        // 吞掉用户选择。必须先取站点真实默认行，缺行则交给 State，当前语言不进判据。
        try {
            if (\class_exists(\Weline\Framework\Runtime\StorefrontRenderContextReader::class)) {
                $ctx = \Weline\Framework\Runtime\StorefrontRenderContextReader::get();
                if ($ctx instanceof \Weline\Framework\Runtime\StorefrontRenderContext) {
                    $row = \is_array($ctx->websiteTableSnapshot['row'] ?? null)
                        ? $ctx->websiteTableSnapshot['row']
                        : null;
                    if (\is_array($row)) {
                        $fromRow = \trim((string)($row['default_language'] ?? ''));
                        if ($fromRow !== '') {
                            return \str_replace('-', '_', $fromRow);
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        try {
            $fromState = \trim((string)\Weline\Framework\App\State::resolveWebsiteDefaultLanguage());
            if ($fromState !== '') {
                return \str_replace('-', '_', $fromState);
            }
        } catch (\Throwable) {
        }

        $language = trim((string)(
            w_env('website.language', '')
            ?: Env::get('locale', Env::get('lang', 'zh_Hans_CN'))
            ?: 'zh_Hans_CN'
        ));
        return $language !== '' ? str_replace('-', '_', $language) : 'zh_Hans_CN';
    }

    private static function defaultCurrency(): string
    {
        // 货币与语言切换必须独立：这里回答的是“站点默认货币”，不是“当前请求货币”。
        // 旧实现先读 $ctx->currency（当前请求货币），把用户选定/路径里的非默认货币
        // 误当成默认 → 语言链省略货币段 → 服务端再用真实默认补回，吞掉用户选择。
        // 必须先取站点真实默认（website 行 default_currency），再退 State，最后才是
        // 框架兜底；当前请求货币永远不能进入“默认”判据。
        try {
            if (\class_exists(\Weline\Framework\Runtime\StorefrontRenderContextReader::class)) {
                $ctx = \Weline\Framework\Runtime\StorefrontRenderContextReader::get();
                if ($ctx instanceof \Weline\Framework\Runtime\StorefrontRenderContext) {
                    $row = \is_array($ctx->websiteTableSnapshot['row'] ?? null)
                        ? $ctx->websiteTableSnapshot['row']
                        : null;
                    if (\is_array($row)) {
                        $fromRow = \strtoupper(\trim((string)($row['default_currency'] ?? '')));
                        if ($fromRow !== '') {
                            return $fromRow;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        try {
            $fromState = \strtoupper(\trim((string)\Weline\Framework\App\State::resolveWebsiteDefaultCurrency()));
            if ($fromState !== '') {
                return $fromState;
            }
        } catch (\Throwable) {
        }

        $currency = strtoupper(trim((string)(
            w_env('website.currency', '')
            ?: Env::get('currency', 'CNY')
            ?: 'CNY'
        )));
        return $currency !== '' ? $currency : 'CNY';
    }

    private static function sameLanguage(string $left, string $right): bool
    {
        $left = strtolower(str_replace('-', '_', trim($left)));
        $right = strtolower(str_replace('-', '_', trim($right)));
        return $left !== '' && $right !== '' && $left === $right;
    }

    private static function sanitizeLanguageSearch(string $search): string
    {
        $search = trim($search, '?');
        if ($search === '') {
            return '';
        }

        parse_str($search, $params);
        foreach (array_keys($params) as $key) {
            if (self::isIgnorableLanguageQueryParam((string)$key)) {
                unset($params[$key]);
            }
        }

        return $params === [] ? '' : http_build_query($params);
    }

    private static function isIgnorableLanguageQueryParam(string $key): bool
    {
        $key = strtolower(trim($key));
        if ($key === '') {
            return false;
        }

        if (in_array($key, ['_', 'ai_perf', 'fbclid', 'gbraid', 'gclid', 'igshid', 'mc_cid', 'mc_eid', 'msclkid', 'wbraid', 'yclid'], true)) {
            return true;
        }

        return str_starts_with($key, 'utm_')
            || str_starts_with($key, 'mtm_')
            || str_starts_with($key, 'pk_');
    }

    public static function tag_self_close(): bool
    {
        return true;
    }

    public static function tag_self_close_with_attrs(): bool
    {
        return true;
    }

    public static function parent(): ?string
    {
        return null;
    }

    public static function document(): string
    {
        return '<p><code>&lt;w:i18n:switcher /&gt;</code> 按国家分组、支持搜索的标准语言切换标签。前台优先读取页面 <code>&lt;head&gt;</code> 中的 <code>hreflang</code> 语言链接渲染面板，目录 API 仅兜底；<code>show-flag="false"</code> 可关闭国旗（默认 true，开启时仅对浏览器缓存中缺失的国旗请求接口）。</p>';
    }
}
