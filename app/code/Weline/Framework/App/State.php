<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\App;

use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\Context;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ProcessBagMetrics;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;

class State extends DataObject
{
    public const area_backend = 'backend';

    public const area_frontend = 'frontend';

    public const area_base = 'base';

    /**
     * 进程级：按网站 scope 缓存允许语言表（同 Worker 多 Fiber 共享）。
     *
     * @var array<string, array<string, true>>
     */
    private static array $allowedLanguageCodeMapsByScope = [];

    /**
     * 进程级：按网站 scope 缓存允许货币表。
     *
     * @var array<string, array<string, true>>
     */
    private static array $allowedCurrencyCodeMapsByScope = [];

    /**
     * 进程级：按网站 scope 缓存站点默认语言。
     *
     * @var array<string, string>
     */
    private static array $websiteDefaultLanguageByScope = [];

    /**
     * 进程级：按网站 scope 缓存站点默认货币。
     *
     * @var array<string, string>
     */
    private static array $websiteDefaultCurrencyByScope = [];

    private const PROCESS_LOCALIZATION_MAP_MAX = 64;

    /**
     * 本地化代次：语言/币种被覆盖、切换、请求重新初始化或进程袋清空时递增。
     * 派生缓存（如 Url::getPrefix() 请求级 memo）只以此代次 + 输入值作失效键。
     */
    private static int $localizationGeneration = 0;

    public static bool $is_backend = false;

    private const LANG_LOCAL_CONTEXT_CACHE = 'state.lang_local_cache';
    private const LANG_CONTEXT_CACHE = 'state.lang_cache';
    private const CURRENCY_CONTEXT_CACHE = 'state.currency_cache';

    /**
     * State 自有请求级本地化缓存的唯一袋（Context 内单键）。
     * 字段一律经 {@see self::requestMemoGet()} / {@see self::requestMemoSet()} 读写，
     * 禁止再散落 `Context::get/set('state.*')`。
     */
    private const REQUEST_LOCALIZATION_MEMO = 'state.localization_memo';
    private const MEMO_AREA_DEFAULT_LANGUAGE = 'area_default_language';
    private const MEMO_BACKEND_DEFAULT_LANGUAGE = 'backend_default_language';
    private const MEMO_LANG_ALLOWED_PROBE = 'lang_allowed_probe';

    /**
     * 本地化事实变化时必须失效的请求级键（唯一失效表）。
     * State 自有缓存只有 {@see self::REQUEST_LOCALIZATION_MEMO} 一个袋；
     * 其余键的读写归 WelineEnv，但失效点归 State，故在此统一登记。
     *
     * @var list<string>
     */
    private const REQUEST_LOCALIZATION_INVALIDATION_KEYS = [
        self::REQUEST_LOCALIZATION_MEMO,
        self::LANG_LOCAL_CONTEXT_CACHE,
        self::LANG_CONTEXT_CACHE,
        self::CURRENCY_CONTEXT_CACHE,
    ];

    /**
     * Request-scoped language override (e.g. theme editor preview locale).
     * Takes priority over Cookie for this request only; never writes cookies.
     * 是请求事实而非派生缓存，故意不随 resetLangLocalCache() 失效。
     */
    private const REQUEST_LANGUAGE_OVERRIDE = 'state.request_language_override';

    /**
     * State 初始函数...
     *
     * @param Request $request
     */
    public function __construct(
        Request $request
    )
    {
        parent::__construct();
        self::$is_backend = $request->isBackend();
    }

    /**
     * 获取当前请求对象（始终从 ObjectManager 获取最新实例，兼容 WLS 单例场景）
     */
    protected function getRequest(): Request
    {
        return ObjectManager::getInstance(Request::class);
    }

    public function getStateCode()
    {
        return $this->getRequest()->getAreaRouter();
    }

    static function isBackend(): bool
    {
        return self::$is_backend;
    }

    static function setIsBackend()
    {
        self::$is_backend = true;
    }

    /**
     * 当前区域的默认语言。后台不读网站默认语言。
     * CLI（非 WLS Worker）使用独立 cli_language，不回落到网站语种列表首项。
     */
    public static function resolveAreaDefaultLanguage(): string
    {
        if (\Weline\Framework\Phrase\CliLanguage::isCliContext()) {
            return \Weline\Framework\Phrase\CliLanguage::resolveConfigured();
        }

        // 请求初始化已把有效语言写进上下文；同一请求内直接取，不再重走
        // 区域判定 + 网站/后台默认语言的完整链路。
        $context = Context::getCurrent();
        if ($context !== null) {
            $cached = self::requestMemoGet(self::MEMO_AREA_DEFAULT_LANGUAGE);
            if (\is_string($cached) && $cached !== '') {
                return $cached;
            }
            $routeLang = (string)$context->get('route.language', '');
            if ($routeLang !== '' && self::isLanguageSegmentCandidate(self::normalizeLanguageSegment($routeLang))) {
                self::requestMemoSet(self::MEMO_AREA_DEFAULT_LANGUAGE, $routeLang);

                return $routeLang;
            }
        }

        if (self::currentAreaIsBackend()) {
            return self::resolveBackendEffectiveDefaultLanguage();
        }

        return self::resolveWebsiteDefaultLanguage();
    }

    /**
     * 后台有效默认语言：当前管理员个人语言 > 全局 backend_default_language > zh_Hans_CN。
     */
    public static function resolveBackendEffectiveDefaultLanguage(): string
    {
        $context = Context::getCurrent();
        if ($context !== null) {
            $cached = self::requestMemoGet(self::MEMO_BACKEND_DEFAULT_LANGUAGE);
            if (\is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        // Backend LocalizationProvider (priority >= 200) supplies personal language.
        // Do not soft-pull BackendPersonalLanguage FQCN from Framework.
        try {
            $personal = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\App\Localization\LocalizationProviderRegistry::class
            )->preferredDefaultLanguageWithMinPriority(
                \Weline\Framework\App\Localization\LocalizationProviderRegistry::BACKEND_TIER_MIN_PRIORITY
            );
            if (\is_string($personal) && $personal !== '') {
                if ($context !== null) {
                    self::requestMemoSet(self::MEMO_BACKEND_DEFAULT_LANGUAGE, $personal);
                }

                return $personal;
            }
        } catch (\Throwable) {
        }

        $resolved = self::resolveBackendDefaultLanguage();
        if ($context !== null) {
            self::requestMemoSet(self::MEMO_BACKEND_DEFAULT_LANGUAGE, $resolved);
        }

        return $resolved;
    }

    private static function currentAreaIsBackend(): bool
    {
        $area = '';
        try {
            $area = (string)\w_env('area', '');
        } catch (\Throwable) {
        }

        return $area === 'backend' || $area === 'rest_backend' || self::isBackend();
    }

    /**
     * 后台默认语言：运行时覆盖 > env.php backend_default_language > 框架 zh_Hans_CN。
     * 不读取网站 default_language。
     */
    public static function resolveBackendDefaultLanguage(): string
    {
        $candidates = [];
        try {
            $fromRuntime = \trim((string)\Weline\Framework\Env\WelineEnv::get('backend_default_language', ''));
            if ($fromRuntime !== '') {
                $candidates[] = $fromRuntime;
            }
        } catch (\Throwable) {
        }
        try {
            $fromConfig = \trim((string)Env::get('backend_default_language', ''));
            if ($fromConfig !== '') {
                $candidates[] = $fromConfig;
            }
        } catch (\Throwable) {
        }
        $candidates[] = Env::default_LANGUAGE_CODE;

        foreach ($candidates as $candidate) {
            $code = self::normalizeLanguageSegment((string)$candidate);
            if (self::isLanguageSegmentCandidate($code) && !Env::isAreaRoutePathSegment($code)) {
                return $code;
            }
        }

        return Env::default_LANGUAGE_CODE;
    }

    public static function isLanguageCodeShape(string $code): bool
    {
        $code = self::normalizeLanguageSegment($code);

        return self::isLanguageSegmentCandidate($code) && !Env::isAreaRoutePathSegment($code);
    }

    /**
     * Public normalize for Env / RequestContext readers (hyphen → underscore, trim).
     */
    public static function normalizeLanguageCode(string $code): string
    {
        return self::normalizeLanguageSegment($code);
    }

    /**
     * Force language for the current request only (no cookie write).
     * Pass empty string to clear the override.
     * Locale shape is validated; allow-list is not required so theme preview can
     * force an installed editor locale even when Cookie preference differs.
     */
    public static function setRequestLanguageOverride(string $locale): void
    {
        $locale = self::normalizeLanguageSegment(\trim($locale));
        // CLI / static-404 publish may have no request Context yet. Silent no-op
        // here previously left override empty → WidgetI18n fell back to zh/default
        // and baked Chinese footers into every locale snapshot.
        $context = Context::current();
        if ($locale === '' || !self::isLanguageSegmentCandidate($locale)) {
            $context->set(self::REQUEST_LANGUAGE_OVERRIDE, null);
        } else {
            $context->set(self::REQUEST_LANGUAGE_OVERRIDE, $locale);
        }
        self::resetLangLocalCache();
    }

    public static function getRequestLanguageOverride(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return '';
        }
        return \trim((string)$context->get(self::REQUEST_LANGUAGE_OVERRIDE, ''));
    }

    /**
     * Writer helper: derive path localization from a visitor URI and write into RequestContext.
     * Call sites: App::primeRequestRouteHints (and tests). Readers must not re-parse URI.
     */
    public static function writeLocalizationHintsFromUri(string $uri): void
    {
        $uri = \trim($uri);
        if ($uri === '' || $uri === '/') {
            return;
        }

        $localizationUri = $uri;
        try {
            $normalized = \Weline\Framework\Http\Url::normalizeVisitorUri($uri);
            $routing = \trim((string)($normalized['routing_uri'] ?? ''));
            if ($routing !== '') {
                $localizationUri = $routing;
            }
        } catch (\Throwable) {
        }

        $path = (string)(\parse_url($localizationUri, \PHP_URL_PATH) ?: $localizationUri);
        $websiteUrl = '';
        try {
            $websiteUrl = \trim((string)\Weline\Framework\Env\WelineEnv::get('website_url', ''));
        } catch (\Throwable) {
        }
        if ($websiteUrl !== '') {
            $path = self::stripWebsitePathPrefix($path, $websiteUrl);
        }

        $segments = \array_values(\array_filter(
            \explode('/', \trim($path, '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        if ($segments === []) {
            return;
        }

        $localization = self::resolveLocalizationFromPathSegments(\array_slice($segments, 0, 4));
        $currency = \strtoupper(\trim((string)($localization['currency'] ?? '')));
        $language = self::normalizeLanguageSegment((string)($localization['language'] ?? ''));

        if ($currency !== '' && self::isCurrencySegmentCandidate($currency)) {
            \Weline\Framework\Runtime\RequestContext::setWelineUserCurrency($currency);
        }
        if ($language !== '' && self::isLanguageSegmentCandidate($language)) {
            \Weline\Framework\Runtime\RequestContext::setWelineUserLang($language);
        }
    }

    /**
     * 解析路径本地化前缀：可选 area 后，currency / language 可单独出现，也可任意顺序组合。
     *
     * 只按路径段形状识别，不读取 allowed language/currency 配置。
     * area 只允许作为第一段精确命中；remaining 不含 area/本地化段，
     * canonical 保留 area 原值并将本地化段固定为 currency -> language。
     *
     * @param list<string> $segments
     * @return array{
     *     currency: string,
     *     language: string,
     *     area_offset: int,
     *     consumed: int,
     *     remaining: list<string>,
     *     canonical: list<string>
     * }
     */
    /**
     * @param bool $detectAreaPrefix When false, never treat the first segment as an area
     *        route key. Use after Url::parser already consumed rest_frontend / rest_backend
     *        so a module router named "api" is not stripped again.
     */
    public static function resolveLocalizationFromPathSegments(array $segments, bool $detectAreaPrefix = true): array
    {
        $segments = \array_values(\array_map(
            static fn(mixed $segment): string => (string)$segment,
            $segments
        ));

        $index = 0;
        $areaOffset = 0;
        if (
            $detectAreaPrefix
            && isset($segments[$index])
            && Env::getAreaByRoutePrefix($segments[$index]) !== null
        ) {
            $index++;
            $areaOffset = 1;
        }

        $currency = '';
        $language = '';
        $consumed = 0;
        // ISO-639-1 短码（en/zh/ja）原样保留进 canonical，对外 URL 用短码（跨境标准）。
        // 内部 language 字段仍存映射后的完整 locale（en_US），供 i18n/RequestContext 使用。
        $languageUrlSegment = '';
        while (isset($segments[$index]) && $consumed < 2) {
            $segment = (string)$segments[$index];
            if ($currency === '' && self::isCurrencySegmentCandidate($segment)) {
                $currency = strtoupper($segment);
                $index++;
                $consumed++;
                continue;
            }

            if ($language === '') {
                // 优先：完整 locale 段（en_US / zh_CN / zh_Hans）
                if (self::isLanguageSegmentCandidate($segment)) {
                    $language = self::normalizeLanguageSegment($segment);
                    // 非安装的中文地区变体（zh_CN/zh_SG/zh_TW/zh_HK/zh_MO…）别名到站点已安装的
                    // 中文 script-locale（zh_Hans_CN / zh_Hant_TW）。此前 zh_CN 段被接受却
                    // 不别名，内容层查不到 zh_CN 行就 fallback 到 en_US——中文 URL 渲染英文内容
                    // 且 canonical 错乱（ENG-LOCALE-1，changanhanfu 2026-12-03 实证）。
                    $aliased = self::resolveChineseLocaleAlias($language);
                    if ($aliased !== '') {
                        $language = $aliased;
                    }
                    $languageUrlSegment = $segment;
                    $index++;
                    $consumed++;
                    continue;
                }
                // 回退：ISO-639-1 短码（en / zh / ja）映射到站点已激活完整 locale
                if (self::isIso6391ShortCode($segment)) {
                    $mapped = self::resolveLocaleForIso6391ShortCode($segment);
                    if ($mapped !== '') {
                        $language = $mapped;
                        $languageUrlSegment = strtolower($segment);
                        $index++;
                        $consumed++;
                        continue;
                    }
                }
            }

            break;
        }

        $remaining = \array_slice($segments, $areaOffset + $consumed);
        $canonical = $areaOffset === 1 ? [$segments[0]] : [];
        if ($currency !== '') {
            $canonical[] = $currency;
        }
        if ($languageUrlSegment !== '') {
            $canonical[] = $languageUrlSegment;
        }
        $canonical = \array_merge($canonical, $remaining);

        return [
            'currency' => $currency,
            'language' => $language,
            'language_url_segment' => $languageUrlSegment,
            'area_offset' => $areaOffset,
            'consumed' => $consumed,
            'remaining' => $remaining,
            'canonical' => $canonical,
        ];
    }

    /**
     * 中文地区变体别名：站点未直接安装 zh_CN/zh_SG/zh_TW/zh_HK/zh_MO 等地区码时，
     * 按简体/繁体脚本别名到已安装的中文 script-locale（zh_Hans_CN / zh_Hant_TW 等）。
     *
     * 规则：
     * - 输入 locale 已在激活语言集 → 不别名（返回 ''），尊重精确安装；
     * - 繁体地区（TW/HK/MO）或显式 Hant → 优先 zh_Hant* 系安装项；
     * - 其余（CN/SG 或显式 Hans）→ 优先 zh_Hans* 系安装项；
     * - 激活语言集无对应脚本的任何中文 locale → 返回 ''（不强行跨脚本）。
     *
     * @return string 别名目标 locale；无需/无法别名时返回空串
     */
    private static function resolveChineseLocaleAlias(string $locale): string
    {
        $normalized = self::normalizeLanguageSegment($locale);
        $parts = explode('_', $normalized);
        if (($parts[0] ?? '') !== 'zh' || \count($parts) < 2) {
            return '';
        }
        try {
            $codes = ObjectManager::getInstance(LocalizationProviderRegistry::class)->availableLanguageCodes();
        } catch (\Throwable) {
            return '';
        }
        if ($codes === []) {
            return '';
        }
        foreach ($codes as $code) {
            if (self::normalizeLanguageSegment((string)$code) === $normalized) {
                return '';
            }
        }
        $tail = strtolower((string)($parts[1] ?? ''));
        $region = strtolower((string)($parts[2] ?? ''));
        $wantTraditional = $tail === 'hant'
            || \in_array($tail, ['tw', 'hk', 'mo'], true)
            || \in_array($region, ['tw', 'hk', 'mo'], true);
        $fallback = '';
        foreach ($codes as $code) {
            $code = self::normalizeLanguageSegment((string)$code);
            if (!str_starts_with(strtolower($code), 'zh_')) {
                continue;
            }
            $isTraditional = str_contains(strtolower($code), 'hant');
            if ($wantTraditional === $isTraditional) {
                return $code;
            }
            if ($fallback === '') {
                $fallback = $code;
            }
        }
        // 跨脚本兜底仅在站点完全没有同脚本中文时启用（zh_Hans 站遇 zh_TW 访问仍给简体，
        // 好过回退英文）；全站无任何中文 locale 时 $fallback 保持空串。
        return $fallback;
    }

    /**
     * ISO-639-1 两位小写字母短码形态判断（en/zh/ja/ko/fr/de/es/...）。
     * 排除区域路由段（backend/api 等）。
     */
    private static function isIso6391ShortCode(string $segment): bool
    {
        if (\strlen($segment) !== 2) {
            return false;
        }
        if (!ctype_lower($segment) || !ctype_alpha($segment)) {
            return false;
        }
        // 区域路由段（backend/api/rest_frontend 等）按约定不是语言短码；
        // 现状它们的 route key 都 ≥3 字符，但防御性排除以防未来注册 2 字符路由。
        if (Env::isAreaRoutePathSegment($segment)) {
            return false;
        }
        return true;
    }

    /**
     * 把 ISO-639-1 短码（en / zh）映射到当前站点激活语言集中的完整 locale（en_US / zh_CN）。
     *
     * 匹配规则：站点激活语言集（LocalizationProviderRegistry::availableLanguageCodes）中，
     * 第一顺位的 `xx_YY`/`xx_Script`/`xx_Script_REGION` 其 xx 部分等于短码（lower 比较）。
     * 返回值保留 canonical 大小写形式（en_US / zh_CN / zh_Hans）。
     *
     * 多匹配歧义（如 zh 同时有 zh_CN 和 zh_TW）：取激活语言集中第一顺位，
     * 这是确定性行为；站点希望精确控制时应配置默认语言或停用多余 locale。
     */
    private static function resolveLocaleForIso6391ShortCode(string $shortCode): string
    {
        $shortCode = strtolower(trim($shortCode));
        if ($shortCode === '') {
            return '';
        }
        try {
            $codes = ObjectManager::getInstance(LocalizationProviderRegistry::class)->availableLanguageCodes();
        } catch (\Throwable) {
            return '';
        }
        foreach ($codes as $fullCode) {
            $fullCodeNormalized = self::normalizeLanguageSegment((string)$fullCode);
            if ($fullCodeNormalized === '' || \strlen($fullCodeNormalized) < 5) {
                continue;
            }
            if (($fullCodeNormalized[2] ?? '') !== '_') {
                continue;
            }
            if (strtolower(substr($fullCodeNormalized, 0, 2)) === $shortCode) {
                return $fullCodeNormalized;
            }
        }
        return '';
    }

    /**
     * Language and currency segments already on the visitor URL are the request.
     *
     * Do not rebuild a shorter path for them. Callers treat a non-null return as
     * a 301 target; this stays null so default currency, default language,
     * duplicates, and codes outside the allow-list are not redirected (including
     * not redirected onto an English URL).
     */
    public static function canonicalizeStorefrontLocalizationPath(
        string $path,
        string $defaultLanguage,
        string $defaultCurrency,
    ): ?string {
        unset($path, $defaultLanguage, $defaultCurrency);

        return null;
    }

    /**
     * Remove only the exact configured Website path prefix before the shared
     * localization parser runs. Keeping this boundary in State prevents App,
     * Router and FPC from deriving different language/currency dimensions for
     * `/site/USD/en_US/` and `/site/en_US/USD/`.
     */
    public static function stripWebsitePathPrefix(string $path, string $websiteUrl): string
    {
        $path = \trim($path);
        if ($path === '') {
            $path = '/';
        } elseif (!\str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $websiteUrl = \trim($websiteUrl);
        if ($websiteUrl === '') {
            return $path;
        }

        try {
            $websitePath = \trim((string)(\parse_url($websiteUrl, \PHP_URL_PATH) ?: ''), '/');
        } catch (\ValueError) {
            return $path;
        }
        if ($websitePath === '') {
            return $path;
        }

        $requestPath = \trim($path, '/');
        if ($requestPath === $websitePath) {
            return '/';
        }
        if (!\str_starts_with($requestPath, $websitePath . '/')) {
            return $path;
        }

        return '/' . \substr($requestPath, \strlen($websitePath) + 1);
    }

    /**
     * 单元测试 / WLS 请求切换后钩子（历史路径缓存已移除；读口只认 RequestContext）。
     * 语/币允许表与站点默认值是进程级共享，不在此清空。
     */
    public static function resetRequestPathLocalizationCache(): void
    {
        self::resetLangLocalCache();
    }

    /**
     * 网站关联语/币或默认值变更时清空进程级 localization 表。
     */
    public static function clearProcessLocalizationCaches(): void
    {
        self::$localizationGeneration++;
        self::$allowedLanguageCodeMapsByScope = [];
        self::$allowedCurrencyCodeMapsByScope = [];
        self::$websiteDefaultLanguageByScope = [];
        self::$websiteDefaultCurrencyByScope = [];
        ProcessBagMetrics::setSize('state.website_default_language', 0);
        ProcessBagMetrics::setSize('state.website_default_currency', 0);
        ProcessBagMetrics::setSize('state.allowed_language_codes', 0);
        ProcessBagMetrics::setSize('state.allowed_currency_codes', 0);
    }

    /**
     * 本地化代次（单调递增）。任何本地化事实变化都必须递增它。
     */
    public static function localizationGeneration(): int
    {
        return self::$localizationGeneration;
    }

    /**
     * 写入入口专用：标记本地化事实已变化（WelineEnv::set 等）。
     */
    public static function bumpLocalizationGeneration(): void
    {
        self::$localizationGeneration++;
    }

    /**
     * 网站默认语言：LocalizationProvider（站点供数）→ env → 允许列表首项。
     * Framework 不硬编码 WebsiteData；进程袋按 website scope 复用。
     */
    public static function resolveWebsiteDefaultLanguage(): string
    {
        $scope = self::currentWebsiteScopeKey();
        if (isset(self::$websiteDefaultLanguageByScope[$scope])) {
            ProcessBagMetrics::hit('state.website_default_language');

            return self::$websiteDefaultLanguageByScope[$scope];
        }
        ProcessBagMetrics::miss('state.website_default_language');

        $allowedMap = self::resolveAllowedLanguageCodeMap();
        try {
            $fromProvider = self::normalizeLanguageSegment(
                \trim((string)(ObjectManager::getInstance(LocalizationProviderRegistry::class)
                    ->preferredDefaultLanguage() ?? '')),
            );
            if ($fromProvider !== '' && self::isLanguageSegmentCandidate($fromProvider)) {
                if ($allowedMap === [] || isset($allowedMap[\strtolower($fromProvider)])) {
                    return self::rememberWebsiteDefaultLanguage($scope, $fromProvider);
                }
            }
        } catch (\Throwable) {
        }

        $candidates = [];
        try {
            $candidates[] = trim((string)\w_env('website.language', ''));
        } catch (\Throwable) {
        }
        try {
            $candidates[] = trim((string)\Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_LANGUAGE', ''));
        } catch (\Throwable) {
        }
        try {
            $candidates[] = trim((string)\Weline\Framework\Env\WelineEnv::server('WELINE-WEBSITE-LANG', ''));
        } catch (\Throwable) {
        }

        foreach ($candidates as $candidate) {
            $code = self::normalizeLanguageSegment((string)$candidate);
            if ($code === '' || !self::isLanguageSegmentCandidate($code)) {
                continue;
            }
            if ($allowedMap !== [] && !isset($allowedMap[strtolower($code)])) {
                continue;
            }

            return self::rememberWebsiteDefaultLanguage($scope, $code);
        }

        // 兜底禁止「取允许列表第一个当默认语言」：允许列表是排序后的全集，
        // 首项只是字母序（实测 sv_SE），不是站点默认。站点没配默认语言时，
        // 应回落到框架默认语言，而不是随机某个允许语言。
        return self::rememberWebsiteDefaultLanguage($scope, Env::default_LANGUAGE_CODE);
    }

    /**
     * 网站默认货币：LocalizationProvider（站点供数）→ env → 允许列表首项。
     * Framework 不硬编码 WebsiteData；进程袋按 website scope 复用。
     */
    public static function resolveWebsiteDefaultCurrency(): string
    {
        $scope = self::currentWebsiteScopeKey();
        if (isset(self::$websiteDefaultCurrencyByScope[$scope])) {
            ProcessBagMetrics::hit('state.website_default_currency');

            return self::$websiteDefaultCurrencyByScope[$scope];
        }
        ProcessBagMetrics::miss('state.website_default_currency');

        $allowedMap = self::resolveAllowedCurrencyCodeMap();
        try {
            $fromProvider = \strtoupper(\trim((string)(ObjectManager::getInstance(LocalizationProviderRegistry::class)
                ->preferredDefaultCurrency() ?? '')));
            if (self::isCurrencySegmentCandidate($fromProvider)) {
                if ($allowedMap === [] || isset($allowedMap[$fromProvider])) {
                    return self::rememberWebsiteDefaultCurrency($scope, $fromProvider);
                }
            }
        } catch (\Throwable) {
        }

        $candidates = [];
        try {
            $candidates[] = trim((string)\w_env('website.currency', ''));
        } catch (\Throwable) {
        }
        try {
            $candidates[] = trim((string)\Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_CURRENCY', ''));
        } catch (\Throwable) {
        }
        try {
            $candidates[] = trim((string)Env::system('currency', ''));
        } catch (\Throwable) {
        }

        foreach ($candidates as $candidate) {
            $code = strtoupper(trim((string)$candidate));
            if (!self::isCurrencySegmentCandidate($code)) {
                continue;
            }
            if ($allowedMap !== [] && !isset($allowedMap[$code])) {
                continue;
            }

            return self::rememberWebsiteDefaultCurrency($scope, $code);
        }

        try {
            $codes = ObjectManager::getInstance(LocalizationProviderRegistry::class)->preferredCurrencyCodes();
            foreach (self::normalizeCurrencyCodeList($codes) as $code) {
                if ($allowedMap === [] || isset($allowedMap[$code])) {
                    return self::rememberWebsiteDefaultCurrency($scope, $code);
                }
            }
        } catch (\Throwable) {
        }

        if ($allowedMap !== []) {
            return self::rememberWebsiteDefaultCurrency($scope, (string)array_key_first($allowedMap));
        }

        return self::rememberWebsiteDefaultCurrency($scope, Env::default_CURRENCY_CODE);
    }

    /**
     * WLS/CLI 同进程切换语言或货币后，重置本地化语言缓存。
     */
    public static function resetLangLocalCache(): void
    {
        // 唯一的「显示语言已变化」信号：语言/币种被覆盖、切换或请求重新初始化时调用。
        // WelineEnv::getLangLocal() 与 Phrase\Parser 的区域词典都挂在这个信号上；
        // 派生缓存（Url::getPrefix() memo）以代次为失效键。
        self::$localizationGeneration++;
        $context = Context::getCurrent();
        if ($context !== null) {
            foreach (self::REQUEST_LOCALIZATION_INVALIDATION_KEYS as $key) {
                $context->remove($key);
            }
        }
    }

    /**
     * 请求级本地化 memo 读口（唯一入口）。
     */
    private static function requestMemoGet(string $field, mixed $default = null): mixed
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return $default;
        }
        $memo = $context->get(self::REQUEST_LOCALIZATION_MEMO, []);
        if (!\is_array($memo) || !\array_key_exists($field, $memo)) {
            return $default;
        }

        return $memo[$field];
    }

    /**
     * 请求级本地化 memo 写口（唯一入口）。无请求 Context 时保持无缓存直算，
     * 与历史 raw Context 写入的守卫一致。
     */
    private static function requestMemoSet(string $field, mixed $value): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }
        $memo = $context->get(self::REQUEST_LOCALIZATION_MEMO, []);
        $memo = \is_array($memo) ? $memo : [];
        $memo[$field] = $value;
        $context->set(self::REQUEST_LOCALIZATION_MEMO, $memo);
    }

    /**
     * 判断路径段是否为当前请求允许的语言代码。
     *
     * 优先级：当前网站关联语言 > 全局已启用语言 > i18n 缓存/库探测。
     */
    public static function isAllowedLanguageCode(string $code): bool
    {
        $code = self::normalizeLanguageSegment($code);
        if (!self::isLanguageSegmentCandidate($code)) {
            return false;
        }
        if (Env::isAreaRoutePathSegment($code)) {
            return false;
        }

        $allowedMap = self::resolveAllowedLanguageCodeMap();
        if ($allowedMap !== []) {
            return isset($allowedMap[strtolower($code)]);
        }

        // 无允许表时按请求记忆一次：同一请求里同一个语言码的探测结果不变。
        $context = Context::getCurrent();
        if ($context !== null) {
            $known = self::requestMemoGet(self::MEMO_LANG_ALLOWED_PROBE, null);
            $known = \is_array($known) ? $known : [];
            $key = \strtolower($code);
            if (\array_key_exists($key, $known)) {
                return (bool)$known[$key];
            }
            $allowed = self::probeLanguageExistsInStore($code);
            $known[$key] = $allowed;
            self::requestMemoSet(self::MEMO_LANG_ALLOWED_PROBE, $known);

            return $allowed;
        }

        return self::probeLanguageExistsInStore($code);
    }

    /**
     * @return array<string, true>
     */
    private static function resolveAllowedLanguageCodeMap(): array
    {
        $scope = self::currentWebsiteScopeKey();
        if (isset(self::$allowedLanguageCodeMapsByScope[$scope])) {
            return self::$allowedLanguageCodeMapsByScope[$scope];
        }

        $map = [];
        try {
            $registry = ObjectManager::getInstance(LocalizationProviderRegistry::class);
            // 可用语言取所有 provider 的并集：早期解析时网站作用域可能尚未就绪，
            // 只取“首个非空 provider”会把已安装语言判成非法，导致 /ja_JP/ 等回落默认语。
            $codes = $registry->availableLanguageCodes();
            if ($codes === []) {
                $codes = $registry->preferredLanguageCodes();
            }
            foreach (self::normalizeLanguageCodeList($codes) as $code) {
                $map[strtolower($code)] = true;
            }
        } catch (\Throwable) {
        }

        return self::rememberProcessScopeMap(self::$allowedLanguageCodeMapsByScope, $scope, $map);
    }

    /**
     * @param array<int, string> $codes
     * @return list<string>
     */
    private static function normalizeLanguageCodeList(array $codes): array
    {
        $normalized = [];
        foreach ($codes as $code) {
            $code = self::normalizeLanguageSegment((string)$code);
            if (self::isLanguageLocaleShape($code)) {
                $normalized[] = $code;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function normalizeLanguageSegment(string $code): string
    {
        return str_replace('-', '_', trim($code));
    }

    private static function isLanguageLocaleShape(string $code): bool
    {
        return self::isLanguageSegmentCandidate($code);
    }

    /**
     * 语言路径段快速形态判断（无正则）：language_REGION / language_Script / language_Script_REGION。
     *
     * 必须与模块 backend_router（如 bt_center）区分：第二段全小写的 xx_name 不是 locale。
     */
    private static function isLanguageSegmentCandidate(string $segment): bool
    {
        $code = self::normalizeLanguageSegment($segment);
        if (\strlen($code) < 5 || $code[2] !== '_') {
            return false;
        }
        if (!ctype_lower($code[0]) || !ctype_lower($code[1]) || !ctype_alpha($code[0]) || !ctype_alpha($code[1])) {
            return false;
        }

        $parts = explode('_', $code);
        if (\count($parts) < 2 || \count($parts) > 3 || \strlen($parts[0]) !== 2) {
            return false;
        }

        $tail = $parts[1];
        if (\strlen($tail) < 2 || !ctype_alpha($tail)) {
            return false;
        }

        if (\count($parts) === 3) {
            $region = $parts[2];
            if (!(\strlen($region) === 2 && ctype_upper($region) && ctype_alpha($region))) {
                return false;
            }
            // Script：至少 4 字母且非全小写（Hans / Hant / Latn）
            return \strlen($tail) >= 4 && $tail !== strtolower($tail);
        }

        // language_REGION：第二段恰为 2 位大写区码（en_US / ja_JP）
        if (\strlen($tail) === 2 && ctype_upper($tail)) {
            return true;
        }

        // language_Script（无区码）：第二段 ≥4 且非全小写（zh_Hans）
        return \strlen($tail) >= 4 && $tail !== strtolower($tail);
    }

    private static function isCurrencySegmentCandidate(string $segment): bool
    {
        return \strlen($segment) === 3
            && $segment === strtoupper($segment)
            && ctype_alpha($segment)
            && !Env::isAreaRoutePathSegment($segment);
    }

    private static function probeLanguageExistsInStore(string $code): bool
    {
        $codeLower = strtolower(self::normalizeLanguageSegment($code));
        if ($codeLower === '') {
            return false;
        }

        try {
            $cache = w_cache('i18n');
            $checkCacheKey = 'lang_check_' . $codeLower;
            $checkResult = $cache->get($checkCacheKey);
            if ($checkResult !== null && $checkResult !== false) {
                return (bool)$checkResult;
            }
        } catch (\Throwable) {
        }

        try {
            return ObjectManager::getInstance(LocalizationProviderRegistry::class)->supportsLanguage($code);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 判断路径段是否为当前请求允许的 ISO 货币码。
     *
     * 优先级：当前网站关联货币 > 全局启用货币 > 货币表缓存探测。
     * 永远排除区域路由前缀（如 api），避免与 REST 路径混淆。
     */
    public static function isAllowedCurrencyCode(string $code): bool
    {
        $code = strtoupper(trim($code));
        if (!self::isCurrencySegmentCandidate($code)) {
            return false;
        }
        if (Env::isAreaRoutePathSegment($code)) {
            return false;
        }

        $allowedMap = self::resolveAllowedCurrencyCodeMap();
        if ($allowedMap !== []) {
            return isset($allowedMap[$code]);
        }

        return self::probeCurrencyExistsInStore($code);
    }

    /**
     * @return array<string, true>
     */
    private static function resolveAllowedCurrencyCodeMap(): array
    {
        $scope = self::currentWebsiteScopeKey();
        if (isset(self::$allowedCurrencyCodeMapsByScope[$scope])) {
            return self::$allowedCurrencyCodeMapsByScope[$scope];
        }

        $map = [];
        try {
            $codes = ObjectManager::getInstance(LocalizationProviderRegistry::class)->preferredCurrencyCodes();
            foreach (self::normalizeCurrencyCodeList($codes) as $code) {
                $map[$code] = true;
            }
        } catch (\Throwable) {
        }

        return self::rememberProcessScopeMap(self::$allowedCurrencyCodeMapsByScope, $scope, $map);
    }

    /**
     * @param array<int, string> $codes
     * @return list<string>
     */
    private static function normalizeCurrencyCodeList(array $codes): array
    {
        $normalized = [];
        foreach ($codes as $code) {
            $code = strtoupper(trim((string)$code));
            if (self::isCurrencySegmentCandidate($code)) {
                $normalized[] = $code;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function probeCurrencyExistsInStore(string $code): bool
    {
        try {
            $cache = w_cache('currency');
            $cacheKey = 'currency_code_' . $code;
            $cached = $cache->get($cacheKey);
            if (\is_array($cached) && isset($cached['code'])) {
                return true;
            }
            if ($cached === []) {
                return false;
            }
        } catch (\Throwable) {
        }

        try {
            return ObjectManager::getInstance(LocalizationProviderRegistry::class)->supportsCurrency($code);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 已冻结的站点 scope 键；无请求身份或 Global 身份时返回 null。
     *
     * Global 不携带站点三段，按历史口径继续回落 env 推导
     * （StateScopeIdentityTest 钉住该行为）。
     */
    private static function frozenWebsiteScopeKey(?ScopeIdentity $identity): ?string
    {
        if ($identity === null || $identity->isGlobal()) {
            return null;
        }
        if ($identity->websiteId !== null) {
            return 'id:' . $identity->websiteId;
        }
        $websiteCode = (string)$identity->websiteCode;

        return $websiteCode !== '' ? 'code:' . $websiteCode : null;
    }

    /**
     * 进程级本地化缓存作用域键（与 State 允许表同口径）。
     * LocalizationProviderRegistry 的目录 memo 必须按此隔离，否则站点 A 的
     * 语言/货币答案（如仅 CNY）会污染同进程中站点 B 的白名单。
     */
    public static function localizationScopeKey(): string
    {
        return self::currentWebsiteScopeKey();
    }

    /**
     * 进程级网站 scope：请求事实只认 Context 里冻结的 ScopeIdentity（请求初始化时写入），
     * 无请求身份（CLI / 单测）时才回落到 env 推导。State 只读，不持有自己的身份缓存。
     */
    private static function currentWebsiteScopeKey(): string
    {
        $identity = RequestContext::scopeIdentity();
        $frozenScope = self::frozenWebsiteScopeKey($identity);
        if ($frozenScope !== null) {
            return $frozenScope;
        }

        $websiteId = '';
        try {
            $websiteId = \trim((string)\w_env('website_id', ''));
        } catch (\Throwable) {
        }
        if ($websiteId === '') {
            try {
                $websiteId = \trim((string)\Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_ID', ''));
            } catch (\Throwable) {
            }
        }
        if ($websiteId !== '') {
            self::assertScopeIdentityConsistency($identity, 'id:' . $websiteId);

            return 'id:' . $websiteId;
        }

        $code = '';
        try {
            $code = \trim((string)\w_env('website.code', ''));
        } catch (\Throwable) {
        }
        if ($code === '') {
            try {
                $code = \trim((string)\Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_CODE', ''));
            } catch (\Throwable) {
            }
        }
        if ($code !== '') {
            self::assertScopeIdentityConsistency($identity, 'code:' . $code);

            return 'code:' . $code;
        }

        return 'none';
    }

    /**
     * DEBUG 一致性断言：Context 身份推导的 scope 与 env 兼容投影推导的 scope 必须一致。
     * 只记录日志、不改变行为（迁移期测量装置）。
     */
    private static function assertScopeIdentityConsistency(?ScopeIdentity $identity, string $legacyScope): void
    {
        if (!\defined('DEBUG') || !DEBUG || $identity === null || $identity->isGlobal()) {
            return;
        }
        $identityScope = $identity->websiteId !== null
            ? 'id:' . $identity->websiteId
            : 'code:' . (string)$identity->websiteCode;
        if ($identityScope === $legacyScope) {
            return;
        }
        Env::log(
            'weline_localization.log',
            'Localization scope identity mismatch: context=' . $identityScope . ' env=' . $legacyScope,
            'WARNING'
        );
    }

    private static function rememberWebsiteDefaultLanguage(string $scope, string $language): string
    {
        self::rememberProcessScopeScalar(self::$websiteDefaultLanguageByScope, $scope, $language);
        ProcessBagMetrics::setSize('state.website_default_language', \count(self::$websiteDefaultLanguageByScope));

        return $language;
    }

    private static function rememberWebsiteDefaultCurrency(string $scope, string $currency): string
    {
        self::rememberProcessScopeScalar(self::$websiteDefaultCurrencyByScope, $scope, $currency);
        ProcessBagMetrics::setSize('state.website_default_currency', \count(self::$websiteDefaultCurrencyByScope));

        return $currency;
    }

    /**
     * @param array<string, string> $bucket
     */
    private static function rememberProcessScopeScalar(array &$bucket, string $scope, string $value): void
    {
        if (\count($bucket) >= self::PROCESS_LOCALIZATION_MAP_MAX && !\array_key_exists($scope, $bucket)) {
            $bucket = \array_slice($bucket, -((int)(self::PROCESS_LOCALIZATION_MAP_MAX / 2)), null, true);
        }
        $bucket[$scope] = $value;
    }

    /**
     * @param array<string, array<string, true>> $bucket
     * @param array<string, true> $map
     * @return array<string, true>
     */
    private static function rememberProcessScopeMap(array &$bucket, string $scope, array $map): array
    {
        if (\count($bucket) >= self::PROCESS_LOCALIZATION_MAP_MAX && !\array_key_exists($scope, $bucket)) {
            $bucket = \array_slice($bucket, -((int)(self::PROCESS_LOCALIZATION_MAP_MAX / 2)), null, true);
        }
        $bucket[$scope] = $map;

        return $map;
    }
}
