<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Http;

use Weline\Framework\App\Env;
use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\App\State;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Context;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Fpc\FpcMode;
use Weline\Framework\Http\Fpc\FpcPierceStamp;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\ProcessBagMetrics;

final class UrlParserRequestState
{
    public array $parserServer = [];
    public array $parserMatchs = [];
    public array $parserCache = [];
    public array $decodeUrls = [];
    public array $parserUrlCache = [];
    public array $splitUrlCache = [];
    public array $parserSiteMatchs = [];
    public bool $parsingInProgress = false;
    /**
     * parser() 本次解析是否针对当前请求 URI（fiber 态，随窗口进出备份/恢复）。
     * null = 不在 parser 窗口内（如 decode_url 独立调用）。非当前请求的解析
     * （渲染期生成 hreflang/canonical/站内链接）严禁写 RequestContext/$_SERVER/
     * WelineEnv 的请求事实——外文 URL 的 locale 只能进解析返回值，不得覆写
     * 本 fiber 的 route.language，否则渲染中途 locale 突变（locale 篡位事故根因）。
     */
    public ?bool $isCurrentRequestParse = null;
    /** 当前请求 ID —— 用于检测 WLS 多请求复用 Fiber 时的状态泄漏 */
    public ?string $requestId = null;

    public function clearRequestScratch(bool $includingCaches = true): void
    {
        $this->parserServer = [];
        $this->decodeUrls = [];
        $this->parsingInProgress = false;
        $this->isCurrentRequestParse = null;
        if (!$includingCaches) {
            return;
        }
        $this->parserMatchs = [];
        $this->parserCache = [];
        $this->parserUrlCache = [];
        $this->splitUrlCache = [];
        $this->parserSiteMatchs = [];
    }
}

class Url extends UrlProcessParserBags implements UrlInterface, \Weline\Framework\Runtime\ProcessSharedInterface
{
    private const PARSER_SITES_VERSION_CACHE_KEY = 'websites.url.parser_sites_version.v1';
    // Website/Store writes update a shared version file after commit. WLS workers
    // must observe it promptly; a five-minute process-local interval leaves newly
    // published hosts returning 404 even though PostgreSQL is already committed.
    private const PARSER_SITES_VERSION_CHECK_INTERVAL_SECONDS = 1.0;
    private const PARSER_SITES_REMOTE_VERSION_CHECK_INTERVAL_SECONDS = 300.0;
    // Runtime coherence metadata must survive ordinary cache-pool clears.
    private const PARSER_SITES_VERSION_FILE = 'var/runtime/website_detect/parser_sites.version';
    private const PROCESS_DECODE_CACHE_TTL = 300;
    private const PROCESS_DECODE_CACHE_MAX_ITEMS = 4096;
    /** Per-request/Fiber fat parse result bag — caps WLS concurrent RSS peaks. */
    private const REQUEST_PARSER_CACHE_MAX_ITEMS = 512;
    private const REQUEST_PARSER_MATCHS_MAX_ITEMS = 256;
    private const REQUEST_PARSER_URL_CACHE_MAX_ITEMS = 512;
    private const REQUEST_PARSER_SPLIT_CACHE_MAX_ITEMS = 512;

    /**
     * @deprecated WLS 模式下此属性会过期。始终使用 $this->getRequest() 获取当前请求。
     */
    protected Request $request;

    public function __construct(
        Request $request
    )
    {
        $this->request = $request;
    }

    private static ?UrlParserRequestState $mainParserState = null;
    /** @var \WeakMap<\Fiber, UrlParserRequestState>|null */
    private static ?\WeakMap $fiberParserStates = null;
    /** Nested Fiber scratch window depth ({@see parser()} / parse_url / split_url). */
    private static int $fiberScratchWindowDepth = 0;
    private static string $parserSitesVersion = '';
    private static float $parserSitesVersionCheckedAt = 0.0;
    /**
     * 本地化前缀 memo：键 = 站点 scope + 当前请求语/币 + 站点默认语/币。
     * WLS 常驻 worker 内多个请求 Fiber 交错执行；State::localizationGeneration()
     * 是进程级递增计数器，不能代表「当前 Fiber 的输入未变」——只按代次缓存输入
     * 会让后写 WelineEnv 的 Fiber 污染同进程所有并发请求的 getUrl() 前缀
     * （例如 hi_IN 页面生成 es_ES canonical/hreflang）。
     *
     * @var array<string, string>
     */
    private static array $localePrefixMemo = [];
    private static int $localePrefixMemoGeneration = -1;
    private const LOCALE_PREFIX_MEMO_MAX = 64;
    
    /**
     * 获取当前请求对象
     * 
     * WLS 模式下 Url 是单例，构造函数注入的 $this->request 指向首次创建时的 Request，
     * 后续请求的新 WlsRequest 被注册到 ObjectManager 后，单例仍持有旧引用。
     * 此方法始终从 ObjectManager 获取最新的 Request 实例，避免跨请求状态泄漏。
     * 
     * @return Request
     */
    protected function getRequest(): Request
    {
        return ObjectManager::getInstance(Request::class);
    }
    
    /**
     * 判断当前请求是否为后端区域
     * 
     * WLS 模式下必须使用 $_SERVER['WELINE_AREA'] 判断，
     * 而不是依赖 Request 对象的 isBackend() 方法，
     * 因为 Url 是单例，其内部的 Request 引用可能指向旧的请求对象。
     * 
     * @return bool
     */
    protected function isCurrentAreaBackend(): bool
    {
        // 优先使用 $_SERVER['WELINE_AREA']，这是每个请求都会更新的
        $area = w_env('area', '');
        if ($area !== '') {
            return ($area === 'backend' || $area === 'rest_backend');
        }
        
        // 回退到 Request 对象判断（非 WLS 模式）
        return $this->getRequest()->isBackend();
    }

    /**
     * 展开路径中的模块星号：优先 Request router；为空则回退模块 etc/env.php / 模块名末段。
     * 避免星号路径变成 /admin/...（缺 frontName）导致后台 404。
     */
    private function expandModuleStarPath(string $path): string
    {
        if (!str_contains($path, '*')) {
            return $path;
        }

        $router = trim((string)($this->getRequest()->getRouterData('router') ?? ''));
        if ($router === '') {
            $modulePath = trim((string)($this->getRequest()->getRouterData('module_path') ?? ''));
            if ($modulePath !== '') {
                $envFile = rtrim($modulePath, '/\\') . DIRECTORY_SEPARATOR . 'etc' . DIRECTORY_SEPARATOR . 'env.php';
                if (is_file($envFile)) {
                    $env = require $envFile;
                    if (is_array($env) && isset($env['router']) && is_scalar($env['router'])) {
                        $router = trim((string)$env['router']);
                    }
                }
            }
            if ($router === '') {
                $module = trim((string)($this->getRequest()->getRouterData('module') ?? ''));
                if ($module !== '' && str_contains($module, '_')) {
                    $router = strtolower((string)substr($module, (int)strrpos($module, '_') + 1));
                }
            }
        }

        return str_replace('//', '/', str_replace('*', $router, $path));
    }

    /**
     * @param mixed $uri
     * @param string $code
     * @return bool
     */
    public static function detectLanguage(string &$uri, string $code): bool
    {
        $parserCacheKey = self::parserValidationStaticKey('language', $code);
        if (isset(self::$parserLanguages[$parserCacheKey])) {
            if (str_starts_with($uri, '/' . $code)) {
                $uri = substr($uri, strlen('/' . $code));
            }
            self::$parserServer['WELINE_USER_LANG'] = $code;
            // RequestContext locale must survive SEO rewrite: after detectLanguage
            // strips /en_US from the URI, RouterRewrite only sees /about and cannot
            // re-derive the visitor-facing locale. PageBuilder LIVE reads RC.
            self::rememberPathLanguage($code);
            self::rememberParserLanguage($code);
            self::traceLanguageValidation('static_hit', $code, $uri, ['parser_key' => $parserCacheKey]);
            return true;
        }

        // 优化：使用语言缓存，避免重复数据库查询
        self::ensureParserValidationMetadataLoaded();
        if (self::hasAuthoritativeParserValidationMetadata() && !isset(self::$knownParserLanguageCodes[\strtolower($code)])) {
            self::traceLanguageValidation('static_deny', $code, $uri, ['parser_key' => $parserCacheKey]);
            return false;
        }

        $cache = w_cache('i18n');
        $checkCacheKey = self::validationCacheKey('lang_check', $code);
        $checkResult = $cache->get($checkCacheKey);
        
        if ($checkResult !== null && $checkResult !== false) {
            if ((bool)$checkResult) {
                // 找到语言，更新URI并设置
                if (str_starts_with($uri, '/' . $code)) {
                    $uri = substr($uri, strlen('/' . $code));
                }
                self::$parserServer['WELINE_USER_LANG'] = $code;
                self::rememberPathLanguage($code);
                self::rememberParserLanguage($code);
                self::traceLanguageValidation('remote_hit_allow', $code, $uri, ['cache_key' => $checkCacheKey]);
                return true;
            }
            // 明确知道语言不存在，直接返回
            self::traceLanguageValidation('remote_hit_deny', $code, $uri, ['cache_key' => $checkCacheKey]);
            return false;
        }
        self::traceLanguageValidation('remote_miss', $code, $uri, ['cache_key' => $checkCacheKey]);
        
        // 缓存未命中，分发事件查询数据库
        # 必须有前两个字符是否都是小写字母,且第三个字符必须是_
        $data = new DataObject([
            'result' => false,
            'uri' => $uri,
            'code' => $code
        ]);
        /** @var EventsManager $eventManager */
        $eventManager = w_obj(EventsManager::class);
        $eventManager->dispatch('Weline_Framework_Url::detect_language', $data);
        
        $result = $data->getData('result');
        self::traceLanguageValidation('event_result', $code, $uri, [
            'cache_key' => $checkCacheKey,
            'result' => (bool)$result,
            'error' => (string)$data->getData('error'),
        ]);
        
        // 保存检查结果到缓存
        $cache->set($checkCacheKey, $result ? 1 : 0, $result ? 86400 : 300);
        
        if ($result) {
            if (str_starts_with($uri, '/' . $code)) {
                $uri = substr($uri, strlen('/' . $code));
            }
            self::$parserServer['WELINE_USER_LANG'] = $code;
            self::rememberPathLanguage($code);
            self::rememberParserLanguage($code);
            self::traceLanguageValidation('event_allow', $code, $uri, ['cache_key' => $checkCacheKey]);
            return true;
        }
        self::traceLanguageValidation('event_deny', $code, $uri, ['cache_key' => $checkCacheKey]);
        return false;
    }

    /**
     * Persist the visitor-facing path locale for the current request into
     * RequestContext (route.language + same-write WELINE_USER_LANG mirror).
     * detectLanguage strips /en_US from the working URI; without this write,
     * later SEO rewrite + PageBuilder only see /about and fall back to the
     * site default locale while the browser URL still shows /en_US/….
     */
    private static function rememberPathLanguage(string $code): void
    {
        $code = \trim($code);
        if ($code === '') {
            return;
        }
        // 解析器账本（scratch）始终记录被解析 URL 的语言事实——解析返回值需要它。
        self::$parserServer['WELINE_USER_LANG'] = $code;
        // 请求事实（RequestContext / $_SERVER）只在解析当前请求 URI 时写：
        // 渲染期为别的 locale 生成 hreflang/canonical/站内链接也会进 detectLanguage，
        // 若外文 locale 覆写本 fiber 的 route.language，之后所有 getLang() 读点
        // 与已钉住的 memo 分叉——生产 locale 篡位事故的写入侧根因。
        if (!self::inCurrentRequestParse()) {
            return;
        }
        if (!\class_exists(\Weline\Framework\Runtime\Runtime::class)
            || !\Weline\Framework\Runtime\Runtime::isPersistent()
        ) {
            $_SERVER['WELINE_USER_LANG'] = $code;
        }
        if (\class_exists(\Weline\Framework\Runtime\RequestContext::class, false)) {
            try {
                \Weline\Framework\Runtime\RequestContext::locale($code);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 当前是否处于「解析本请求 URI」的窗口内。不在 parser 窗口（null，如
     * decode_url 独立调用）一律视为非当前请求：请求事实的最终写入归
     * syncParserServerToCurrentContext / App::synchronizeParsedLocalization，
     * 旁路写入只会制造分叉。
     */
    private static function inCurrentRequestParse(): bool
    {
        try {
            return self::parserState()->isCurrentRequestParse === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Current request path locale from RequestContext (sole authority).
     */
    private static function currentRequestPathLanguage(): string
    {
        if (!\class_exists(\Weline\Framework\Runtime\RequestContext::class, false)) {
            return '';
        }
        try {
            return \trim((string)(\Weline\Framework\Runtime\RequestContext::locale() ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Freeze the browser-facing request path (and its locale segment) before
     * Url::detectLanguage / SEO rewrite mutate REQUEST_URI into a controller path.
     */
    private static function lockVisitorFacingRequestUri(string $uri): void
    {
        // 「访客面向 URI」只有当前请求才有意义：外文 URL 解析时锁它会污染
        // ORIGIN/VISITOR 键并顺带写 locale 进请求上下文。
        if (!self::inCurrentRequestParse()) {
            return;
        }
        $uri = \trim($uri);
        if ($uri === '') {
            return;
        }
        if ($uri[0] !== '/') {
            $uri = '/' . $uri;
        }
        $path = (string)(\parse_url($uri, \PHP_URL_PATH) ?: $uri);
        if ($path === '' || \str_contains(\strtolower($path), 'pagebuilder/frontend/page')) {
            return;
        }

        $existingOrigin = (string)(
            self::$parserServer['WELINE_ORIGIN_REQUEST_URI']
            ?? \Weline\Framework\Env\WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
            ?? ''
        );
        $existingIsPretty = $existingOrigin !== ''
            && !\str_contains(\strtolower($existingOrigin), 'pagebuilder/frontend/page');
        if (!$existingIsPretty) {
            self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] = $uri;
            self::$parserServer['ORIGIN_REQUEST_URI'] = $uri;
            if (!\class_exists(\Weline\Framework\Runtime\Runtime::class)
                || !\Weline\Framework\Runtime\Runtime::isPersistent()
            ) {
                $_SERVER['WELINE_ORIGIN_REQUEST_URI'] = $uri;
                $_SERVER['ORIGIN_REQUEST_URI'] = $uri;
            }
            if (\class_exists(\Weline\Framework\Env\WelineEnv::class, false)) {
                try {
                    \Weline\Framework\Env\WelineEnv::setServer(
                        'WELINE_ORIGIN_REQUEST_URI',
                        $uri,
                        'Url::lockVisitorFacingRequestUri'
                    );
                } catch (\Throwable) {
                }
            }
        }
        // Immutable visitor path for Shared FPC / engine live/{host}/{path}.
        // ORIGIN may later be polluted to /guide?view=|/guide?d=; this key must not.
        $existingVisitor = (string)(
            self::$parserServer['WELINE_VISITOR_REQUEST_URI']
            ?? \Weline\Framework\Env\WelineEnv::server('WELINE_VISITOR_REQUEST_URI', '')
            ?? ''
        );
        if ($existingVisitor === ''
            || \Weline\Framework\Http\Fpc\FpcEngineIdentity::isGuideControllerUri($existingVisitor)
        ) {
            if (!\Weline\Framework\Http\Fpc\FpcEngineIdentity::isGuideControllerUri($uri)) {
                self::$parserServer['WELINE_VISITOR_REQUEST_URI'] = $uri;
                if (!\class_exists(\Weline\Framework\Runtime\Runtime::class)
                    || !\Weline\Framework\Runtime\Runtime::isPersistent()
                ) {
                    $_SERVER['WELINE_VISITOR_REQUEST_URI'] = $uri;
                }
                if (\class_exists(\Weline\Framework\Env\WelineEnv::class, false)) {
                    try {
                        \Weline\Framework\Env\WelineEnv::setServer(
                            'WELINE_VISITOR_REQUEST_URI',
                            $uri,
                            'Url::lockVisitorFacingRequestUri'
                        );
                    } catch (\Throwable) {
                    }
                }
            }
        }

        $segments = \array_values(\array_filter(
            \explode('/', \trim($path, '/')),
            static fn(string $part): bool => $part !== ''
        ));
        if ($segments === []) {
            return;
        }
        $localization = State::resolveLocalizationFromPathSegments(\array_slice($segments, 0, 4));
        $language = \trim((string)($localization['language'] ?? ''));
        if ($language !== '') {
            self::rememberPathLanguage($language);
        }
    }

    /**
     * Cached parse results may predate visitor ORIGIN / RequestContext locale
     * writes. Re-apply the visitor-facing locale from the URI that started this
     * parser() call into RequestContext and $parse['language'].
     *
     * @param array<string, mixed> $parse
     * @return array<string, mixed>
     */
    private static function rehydrateVisitorLocaleOnParseResult(array $parse, string $visitorUri): array
    {
        self::lockVisitorFacingRequestUri($visitorUri);
        $origin = (string)(
            self::$parserServer['WELINE_ORIGIN_REQUEST_URI']
            ?? \Weline\Framework\Env\WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
            ?? $visitorUri
        );
        $pathLang = self::currentRequestPathLanguage();
        if ($pathLang === '') {
            $path = (string)(\parse_url($visitorUri, \PHP_URL_PATH) ?: $visitorUri);
            $segments = \array_values(\array_filter(
                \explode('/', \trim($path, '/')),
                static fn(string $part): bool => $part !== ''
            ));
            if ($segments !== []) {
                $localization = State::resolveLocalizationFromPathSegments(\array_slice($segments, 0, 4));
                $pathLang = \trim((string)($localization['language'] ?? ''));
                if ($pathLang !== '') {
                    self::rememberPathLanguage($pathLang);
                }
            }
        }
        if (!isset($parse['server']) || !\is_array($parse['server'])) {
            $parse['server'] = self::$parserServer;
        }
        if ($origin !== '' && !\str_contains(\strtolower($origin), 'pagebuilder/frontend/page')) {
            $parse['server']['WELINE_ORIGIN_REQUEST_URI'] = $origin;
            $parse['server']['ORIGIN_REQUEST_URI'] = $origin;
            self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] = $origin;
            self::$parserServer['ORIGIN_REQUEST_URI'] = $origin;
        }
        if ($pathLang !== '') {
            $parse['server']['WELINE_USER_LANG'] = $pathLang;
            self::$parserServer['WELINE_USER_LANG'] = $pathLang;
            // Prefer the path-derived locale when the cached entry only had a
            // Cookie/default language filled in.
            $parse['language'] = $pathLang;
        }

        return $parse;
    }

    private static function traceLanguageValidation(string $stage, string $code, string $uri, array $extra = []): void
    {
        $currentServer = self::currentServer();
        $requestUri = (string)(
            self::$parserServer['WELINE_FULL_REQUEST_URI']
            ?? self::$parserServer['REQUEST_URI']
            ?? ($currentServer['WELINE_FULL_REQUEST_URI'] ?? $currentServer['REQUEST_URI'] ?? '')
        );
        if ($requestUri === '' || (!str_contains($requestUri, 'debug_sidebar=1') && !str_contains($requestUri, 'ai_url_debug=1'))) {
            return;
        }

        $context = [
            'stage' => $stage,
            'code' => $code,
            'uri' => $uri,
            'request_uri' => $requestUri,
            'scope' => self::currentWebsiteValidationScope(),
            'parser_lang' => (string)(self::$parserServer['WELINE_USER_LANG'] ?? ''),
            'website_id' => (string)(self::$parserServer['WELINE_WEBSITE_ID'] ?? ''),
            'website_code' => (string)(self::$parserServer['WELINE_WEBSITE_CODE'] ?? ''),
        ] + $extra;

        \error_log('[UrlDetectLanguageTrace] ' . (\json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'));
    }

    /**
     * @param mixed $uri
     * @param string $code
     * @return bool
     */
    public static function detectCurrency(string &$uri, string $code): bool
    {
        // 优化：使用静态缓存，避免重复查询
        $codeUpper = strtoupper($code);
        if (Env::isAreaRoutePathSegment($codeUpper)) {
            return false;
        }

        $parserCacheKey = self::parserValidationStaticKey('currency', $codeUpper);
        if (isset(self::$parserCurrencies[$parserCacheKey])) {
            if (str_starts_with($uri, '/' . $code)) {
                $uri = substr($uri, strlen('/' . $code));
            }
            self::$parserServer['WELINE_USER_CURRENCY'] = $codeUpper;
            return true;
        }
        
        // 优化：使用货币缓存，避免重复数据库查询
        self::ensureParserValidationMetadataLoaded();
        if (self::hasAuthoritativeParserValidationMetadata() && !isset(self::$knownParserCurrencyCodes[$codeUpper])) {
            return false;
        }

        $cache = w_cache('currency');
        $currencyCacheKey = self::validationCacheKey('currency_code', $codeUpper);
        $currency = $cache->get($currencyCacheKey);
        
        if ($currency !== null && $currency !== false) {
            $isAllowed = $currency === 1
                || $currency === '1'
                || $currency === true
                || (\is_array($currency) && isset($currency['code']));
            if (!$isAllowed) {
                if ($currency === 0 || $currency === '0' || $currency === []) {
                    return false;
                }
            } else {
                if (str_starts_with($uri, '/' . $code)) {
                    $uri = substr($uri, strlen('/' . $code));
                }
                self::$parserServer['WELINE_USER_CURRENCY'] = $codeUpper;
                self::rememberParserCurrency($codeUpper);
                return true;
            }

            return false;
        }

        if (is_array($currency) && isset($currency['code'])) {
            // 找到货币，更新URI并设置
            if (str_starts_with($uri, '/' . $code)) {
                $uri = substr($uri, strlen('/' . $code));
            }
            self::$parserServer['WELINE_USER_CURRENCY'] = $codeUpper;
            // 缓存成功的货币代码到静态缓存
            self::rememberParserCurrency($codeUpper);
            return true;
        }
        
        // 缓存未命中，分发事件查询数据库
        $detect_currency_data = new DataObject([
            'result' => false,
            'uri' => $uri,
            'code' => $code,
        ]);
        /** @var EventsManager $eventManager */
        $eventManager = w_obj(EventsManager::class);
        $eventManager->dispatch('Weline_Framework_Url::detect_currency', $detect_currency_data);
        $uri_ = $detect_currency_data->getData('uri');
        $result = (bool)$detect_currency_data->getData('result');

        $cache->set($currencyCacheKey, $result ? 1 : 0, $result ? 86400 : 300);

        if ($result) {
            if (str_starts_with($uri_, '/' . $code)) {
                $uri = substr($uri_, strlen('/' . $code));
            }
            self::$parserServer['WELINE_USER_CURRENCY'] = $codeUpper;
            // 缓存成功的货币代码到静态缓存
            self::rememberParserCurrency($codeUpper);
        }
        return $result;
    }

    private static function ensureParserValidationMetadataLoaded(): void
    {
        if (self::$parserValidationMetadataLoaded) {
            return;
        }

        try {
            $currencyCodes = self::loadKnownCurrencyCodes();
            $languageCodes = self::loadKnownLanguageCodes();

            self::$knownParserCurrencyCodes = [];
            foreach ($currencyCodes as $currencyCode) {
                $currencyCode = \strtoupper((string)$currencyCode);
                if ($currencyCode !== '') {
                    self::$knownParserCurrencyCodes[$currencyCode] = true;
                }
            }

            self::$knownParserLanguageCodes = [];
            foreach ($languageCodes as $languageCode) {
                $languageCode = (string)$languageCode;
                if ($languageCode !== '') {
                    self::$knownParserLanguageCodes[\strtolower($languageCode)] = true;
                }
            }

            self::$parserValidationMetadataLoaded = true;
        } catch (\Throwable) {
        }
    }

    private static function hasAuthoritativeParserValidationMetadata(): bool
    {
        return self::$parserValidationMetadataLoaded
            && (self::$knownParserCurrencyCodes !== [] || self::$knownParserLanguageCodes !== []);
    }

    private static function validationCacheKey(string $prefix, string $code): string
    {
        return $prefix . ':v4:' . self::currentWebsiteValidationScope() . ':' . strtolower($code);
    }

    private static function parserValidationStaticKey(string $prefix, string $code): string
    {
        return $prefix . ':' . self::currentWebsiteValidationScope() . ':' . strtolower($code);
    }

    private static function rememberParserLanguage(string $code): void
    {
        self::$parserLanguages[self::parserValidationStaticKey('language', $code)] = $code;
    }

    private static function hasRememberedParserLanguage(string $code): bool
    {
        return isset(self::$parserLanguages[self::parserValidationStaticKey('language', $code)]);
    }

    private static function rememberParserCurrency(string $code): void
    {
        $codeUpper = strtoupper($code);
        self::$parserCurrencies[self::parserValidationStaticKey('currency', $codeUpper)] = $codeUpper;
    }

    public static function preloadWorkerRoutingMetadata(): void
    {
        $previousParserServer = self::$parserServer;

        try {
            self::ensureParserSitesLoaded();
            $scopes = self::knownWebsiteValidationScopes();
            $currencyCodes = self::loadKnownCurrencyCodes();
            $languageCodes = self::loadKnownLanguageCodes();
            self::$knownParserCurrencyCodes = [];
            foreach ($currencyCodes as $currencyCode) {
                $currencyCode = \strtoupper((string)$currencyCode);
                if ($currencyCode !== '') {
                    self::$knownParserCurrencyCodes[$currencyCode] = true;
                }
            }
            self::$knownParserLanguageCodes = [];
            foreach ($languageCodes as $languageCode) {
                $languageCode = (string)$languageCode;
                if ($languageCode !== '') {
                    self::$knownParserLanguageCodes[\strtolower($languageCode)] = true;
                }
            }
            self::$parserValidationMetadataLoaded = true;

            foreach ($scopes as $scope => $defaults) {
                $defaultCurrency = (string)($defaults['currency'] ?? '');
                if ($defaultCurrency !== '') {
                    $currencyCodes[\strtoupper($defaultCurrency)] = \strtoupper($defaultCurrency);
                }

                $defaultLanguage = (string)($defaults['language'] ?? '');
                if ($defaultLanguage !== '') {
                    $languageCodes[$defaultLanguage] = $defaultLanguage;
                }

                foreach ($currencyCodes as $currencyCode) {
                    $currencyCode = \strtoupper((string)$currencyCode);
                    if ($currencyCode !== '') {
                        self::$parserCurrencies[self::parserValidationStaticKeyForScope('currency', $scope, $currencyCode)] = $currencyCode;
                    }
                }

                foreach ($languageCodes as $languageCode) {
                    $languageCode = (string)$languageCode;
                    if ($languageCode !== '') {
                        self::$parserLanguages[self::parserValidationStaticKeyForScope('language', $scope, $languageCode)] = $languageCode;
                    }
                }
            }
        } catch (\Throwable $e) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[UrlParserWarmup] ' . $e->getMessage());
            }
        } finally {
            self::$parserServer = $previousParserServer;
        }
    }

    /**
     * @return array<string, array{currency?: string, language?: string}>
     */
    private static function knownWebsiteValidationScopes(): array
    {
        $scopes = ['global' => []];
        foreach (self::$parserSites as $site) {
            if (!\is_array($site)) {
                continue;
            }

            $defaults = [
                'currency' => (string)($site['default_currency'] ?? ''),
                'language' => (string)($site['default_language'] ?? ''),
            ];

            $websiteId = (int)($site['website_id'] ?? 0);
            if ($websiteId >= 0) {
                $scopes['website:' . $websiteId] = $defaults;
            }

            $websiteCode = (string)($site['code'] ?? '');
            if ($websiteCode !== '') {
                $scopes['website_code:' . \sha1(\strtolower($websiteCode))] = $defaults;
            }
        }

        return $scopes;
    }

    /**
     * @return array<string, string>
     */
    private static function loadKnownCurrencyCodes(): array
    {
        $codes = [];
        try {
            $knownCodes = ObjectManager::getInstance(LocalizationProviderRegistry::class)->preferredCurrencyCodes();
            foreach ($knownCodes as $knownCode) {
                $code = \strtoupper(\trim((string)$knownCode));
                if ($code !== '') {
                    $codes[$code] = $code;
                }
            }
        } catch (\Throwable) {
        }

        return $codes;
    }

    /**
     * @return array<string, string>
     */
    private static function loadKnownLanguageCodes(): array
    {
        $codes = [];
        try {
            $registry = ObjectManager::getInstance(LocalizationProviderRegistry::class);
            // 路由前缀校验用“可用语言并集”，避免早期作用域只暴露默认站语言时
            // 把已安装的其它语言前缀判成非法并回落默认语。
            $knownCodes = $registry->availableLanguageCodes();
            if ($knownCodes === []) {
                $knownCodes = $registry->preferredLanguageCodes();
            }
            foreach ($knownCodes as $knownCode) {
                $code = \trim((string)$knownCode);
                if ($code !== '') {
                    $codes[$code] = $code;
                }
            }
        } catch (\Throwable) {
        }

        return $codes;
    }

    private static function parserValidationStaticKeyForScope(string $prefix, string $scope, string $code): string
    {
        return $prefix . ':' . $scope . ':' . \strtolower($code);
    }

    private static function currentWebsiteValidationScope(): string
    {
        if (\array_key_exists('WELINE_WEBSITE_ID', self::$parserServer)) {
            $parserWebsiteId = (int)(self::$parserServer['WELINE_WEBSITE_ID'] ?? 0);
            return 'website:' . $parserWebsiteId;
        }

        $parserWebsiteCode = (string)(self::$parserServer['WELINE_WEBSITE_CODE'] ?? '');
        if ($parserWebsiteCode !== '') {
            return 'website_code:' . sha1(strtolower($parserWebsiteCode));
        }

        $context = Context::getCurrent();
        if ($context?->has('route.website_id')) {
            $websiteId = (int)($context->get('route.website_id', 0) ?? 0);
            return 'website:' . $websiteId;
        }

        $websiteCode = (string)($context?->get('route.website_code', '') ?? '');
        if ($websiteCode !== '') {
            return 'website_code:' . sha1(strtolower($websiteCode));
        }

        $currentServer = self::currentServer();
        $host = (string)(
            $context?->get('input.host', '')
            ?: ($context?->server('HTTP_HOST', '') ?? '')
            ?: ($currentServer['HTTP_HOST'] ?? $currentServer['SERVER_NAME'] ?? '')
        );

        return $host !== '' ? 'host:' . sha1(strtolower($host)) : 'global';
    }

    public function getApiUrl(string $path = '', array $params = [], bool $merge_url_params = true): string
    {
        # 判断前后端 - WLS 模式下使用 $_SERVER['WELINE_AREA'] 判断，避免对象状态污染
        if ($this->isCurrentAreaBackend()) {
            return $this->getBackendApiUrl($path, $params, $merge_url_params);
        } else {
            return $this->getFrontendApiUrl($path, $params, $merge_url_params);
        }
    }

    public function getBackendApiUrl(string $path = '', array $params = [], bool $merge_url_params = true): string
    {
        if ($path) {
            if (!$this->isLink($path)) {
                # URL自带星号处理
                $router = $this->getRequest()->getRouterData('router');
                if (str_contains($path, '*')) {
                    $path = str_replace('*', (string)($router ?? ''), $path);
                    $path = str_replace('//', '/', $path);
                }
                $url = $this->getRequest()->getBaseHost() . '/' . Env::getAreaRoutePrefix('rest_backend') . '/' . $path;
            } else {
                $url = $path;
            }
        } else {
            $url = $this->getRequest()->getBaseUrl();
        }
        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    public function getFrontendApiUrl(string $path = '', array $params = [], bool $merge_url_params = true): string
    {
        $prefix = self::getLocalePrefix();
        if ($path) {
            if (!$this->isLink($path)) {
                # URL自带星号处理
                $router = $this->getRequest()->getRouterData('router');
                if (str_contains($path, '*')) {
                    $path = str_replace('*', (string)($router ?? ''), $path);
                    $path = str_replace('//', '/', $path);
                }

                // 获取 REST 前端 API 前缀
                $restFrontendPrefix = Env::getAreaRoutePrefix('rest_frontend') ?: 'api';
                $apiAreaPrefix = '/' . strtolower($restFrontendPrefix) . '/';

                // 默认货币/语言不输出路径段，仅在显式非默认值时输出。
                $prefixPath = '' === $prefix ? '' : ltrim($prefix, '/') . '/';
                $url = $this->getRequest()->getBaseHost() . $apiAreaPrefix . $prefixPath . ltrim($path, '/');
            } else {
                $url = $path;
            }
        } else {
            // 获取 REST 前端 API 前缀
            $restFrontendPrefix = Env::getAreaRoutePrefix('rest_frontend') ?: 'api';
            $apiAreaPrefix = '/' . strtolower($restFrontendPrefix) . '/';

            // 构建URL: /{area_prefix}/{currency?}/{language?}
            $url = $this->getRequest()->getBaseHost() . $apiAreaPrefix . ltrim($prefix . '/', '/');
        }
        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    public function getFrontendUrl(string $path = '', array $params = [], bool $merge_url_params = false)
    {
        return $this->extractedUrl($params, $merge_url_params, $this->buildFrontendUrl($path));
    }

    /**
     * Batch preparation is optional; each URL still passes through the ordinary
     * rewrite event so extensions retain their per-link behavior.
     *
     * @param array<array-key, string> $paths
     * @return array<array-key, string>
     */
    public function getFrontendUrls(array $paths, array $params = [], bool $merge_url_params = false): array
    {
        $urls = [];
        foreach ($paths as $key => $path) {
            $urls[$key] = $this->buildFrontendUrl($path);
        }
        if ($urls !== [] && Env::get('seo')) {
            // Structured payload: array dispatch merges keys at the Event root
            // (EventsManager), so a flat URL list never reaches getData('data').
            // Observers (SeoUrlGenerateRewriteBatch) expect ['data' => list|map].
            $prefetchUrls = array_map(self::removeExtraDoubleSlashes(...), $urls);
            $prefetchEvent = ['data' => $prefetchUrls];
            $eventManager = ObjectManager::getInstance(EventsManager::class);
            $eventManager->dispatch('Weline_Framework_Url::url_generate_rewrite_prefetch', $prefetchEvent);
        }
        foreach ($urls as $key => $url) {
            $urls[$key] = $this->extractedUrl($params, $merge_url_params, $url);
        }
        return $urls;
    }

    private function buildFrontendUrl(string $path): string
    {
        if ($path) {
            if (!$this->isLink($path)) {
                # URL自带星号处理
                $router = $this->getRequest()->getRouterData('router');
                if (str_contains($path, '*')) {
                    $path = str_replace('*', (string)($router ?? ''), $path);
                    $path = str_replace('//', '/', $path);
                }
                // 挂载 path 已在 getBaseHost() 中；入参若仍带 mount，先剥掉再拼 currency/lang/站内路由
                $path = self::peelWebsiteMountPathFromRelativePath($path);
                // Auth return / PcController::redirect / ResponseRedirectBefore may hand a path
                // that already carries /{currency}/{locale}/ (e.g. /bg_BG/?w_auth=1). Strip once
                // before getPrefix() so storefront never emits /bg_BG/bg_BG/...
                if ($path !== '' && !$this->isLink($path)) {
                    $pathWithSlash = str_starts_with($path, '/') ? $path : '/' . ltrim($path, '/');
                    $path = self::withoutStorefrontLocalizationPrefix($pathWithSlash);
                }
                $relative = self::getPrefix() . '/' . ltrim($path, '/');
                $relative = self::removeExtraDoubleSlashes($relative);
                if ($relative === '' || !str_starts_with($relative, '/')) {
                    $relative = '/' . ltrim($relative, '/');
                }
                $baseHost = rtrim((string)$this->getRequest()->getBaseHost(), '/');
                $hostName = (string)(\parse_url($baseHost . '/', PHP_URL_HOST) ?? '');
                // CLI / static snapshot: empty host must not become http://product/...
                if ($baseHost === '' || $hostName === '') {
                    $url = $relative;
                } else {
                    $url = $baseHost . $relative;
                }
            } else {
                $url = $path;
            }
        } else {
            $url = $this->getRequest()->getBaseUrl();
        }
        return $url;
    }

    public function getUrl(string $path = '', array $params = [], bool $merge_url_params = false): string
    {
        // WLS 模式下使用 $_SERVER['WELINE_AREA'] 判断，避免对象状态污染
        if ($this->isCurrentAreaBackend()) {
            return $this->getBackendUrl($path, $params, $merge_url_params);
        } else {
            return $this->getFrontendUrl($path, $params, $merge_url_params);
        }
    }

    /**
     * 判断是否同站链接
     * @param string $url
     * @return bool
     */
    public static function is_same_site(string $url): bool
    {
        $parse = self::parser($url);
        $url_site = $parse['website_url'] ?? '';
        /** @var Request $req */
        $req = w_obj(Request::class);
        $req_parse = self::parser($req->getUrlBuilder()->getCurrentUrl());
        $req_host = $req_parse['website_url'] ?? '';
        return $url_site === $req_host;
    }

    public function getOriginUrl(string $path = '', array $params = [], bool $merge_url_params = false): string
    {
        if ($path) {
            if (!$this->isLink($path)) {
                # URL自带星号处理
                $router = $this->getRequest()->getRouterData('router');
                if (str_contains($path, '*')) {
                    $path = str_replace('*', (string)($router ?? ''), $path);
                    $path = str_replace('//', '/', $path);
                }
                $path = self::peelWebsiteMountPathFromRelativePath($path);
                $url = $this->getRequest()->getBaseHost() . '/' . ltrim($path, '/');
            } else {
                $url = $path;
            }
        } else {
            $url = $this->getRequest()->getBaseUrl();
        }
        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    static function getPrefix()
    {
        // 并发 Fiber 各自拥有 Context 里的语/币事实；每次读取当前上下文（命中
        // Context 缓存，开销 O(1)），再用完整输入作 memo 键，绝不复用其他 Fiber
        // 上次写入 WelineEnv 时留下的静态快照。
        $generation = State::localizationGeneration();
        if ($generation !== self::$localePrefixMemoGeneration) {
            self::$localePrefixMemoGeneration = $generation;
            self::$localePrefixMemo = [];
        }

        $scope = 'none';
        try {
            $scope = State::localizationScopeKey();
        } catch (\Throwable) {
        }
        $currency = WelineEnv::getCurrency();
        $language = WelineEnv::getLang();
        $websiteCurrency = (string)w_env('website.currency', '');
        $websiteLanguage = (string)w_env('website.language', '');
        $memoKey = $scope . '|' . $currency . '|' . $language . '|' . $websiteCurrency . '|' . $websiteLanguage;
        if (\array_key_exists($memoKey, self::$localePrefixMemo)) {
            return self::$localePrefixMemo[$memoKey];
        }

        $prefix = '';

        // Env / RequestContext authority so getUrl() keeps the same non-default
        // currency/lang the switchers and runtime already show.
        $currency = self::normalizeCurrency($currency);
        $language = self::normalizeLanguage($language);
        $websiteCurrency = self::normalizeCurrency($websiteCurrency);
        if ($websiteCurrency === '') {
            try {
                $websiteCurrency = self::normalizeCurrency(State::resolveWebsiteDefaultCurrency());
            } catch (\Throwable) {
                $websiteCurrency = '';
            }
        }
        if ($websiteCurrency === '') {
            $websiteCurrency = self::getFrameworkDefaultCurrency();
        }
        $websiteLanguage = self::normalizeLanguage($websiteLanguage);
        if ($websiteLanguage === '') {
            try {
                $websiteLanguage = self::normalizeLanguage(State::resolveWebsiteDefaultLanguage());
            } catch (\Throwable) {
                $websiteLanguage = '';
            }
        }
        if ($websiteLanguage === '') {
            $websiteLanguage = self::getFrameworkDefaultLanguage();
        }

        if (Env::isAreaRoutePathSegment($currency)) {
            $currency = '';
        }
        if (Env::isAreaRoutePathSegment($language)) {
            $language = '';
        }

        // Only the website defaults omit path segments (same contract as LocalizedUrlBuilder).
        // Do not also suppress the framework fallback currency/language — that hid CNY on
        // USD-default storefronts and reinjected USD when website.currency env was empty.
        if ('' !== $currency && $currency !== $websiteCurrency) {
            $prefix .= '/' . $currency;
        }

        if ('' !== $language && $language !== $websiteLanguage) {
            $prefix .= '/' . $language;
        }

        if (\count(self::$localePrefixMemo) >= self::LOCALE_PREFIX_MEMO_MAX) {
            self::$localePrefixMemo = [];
        }

        return self::$localePrefixMemo[$memoKey] = $prefix;
    }

    private static function getLocalePrefix(): string
    {
        return self::getPrefix();
    }

    /**
     * Backend links omit only the effective backend default language
     * (personal preference, else global backend_default_language).
     */
    private static function getBackendLocalePrefix(): string
    {
        $prefix = '';
        $currency = self::normalizeCurrency(WelineEnv::getCurrency());
        $language = self::normalizeLanguage(WelineEnv::getLang());
        $websiteCurrency = self::normalizeCurrency(w_env('website.currency'));
        if ($websiteCurrency === '') {
            try {
                $websiteCurrency = self::normalizeCurrency(State::resolveWebsiteDefaultCurrency());
            } catch (\Throwable) {
                $websiteCurrency = '';
            }
        }
        if ($websiteCurrency === '') {
            $websiteCurrency = self::getFrameworkDefaultCurrency();
        }
        $backendLanguage = self::normalizeLanguage(State::resolveBackendEffectiveDefaultLanguage());

        if (Env::isAreaRoutePathSegment($currency)) {
            $currency = '';
        }
        if (Env::isAreaRoutePathSegment($language)) {
            $language = '';
        }

        if ('' !== $currency && $currency !== $websiteCurrency) {
            $prefix .= '/' . $currency;
        }
        if ('' !== $language && $language !== $backendLanguage) {
            $prefix .= '/' . $language;
        }

        return $prefix;
    }

    private static function getFrameworkDefaultCurrency(): string
    {
        $currency = self::normalizeCurrency(Env::get('currency', 'CNY'));
        return '' !== $currency ? $currency : 'CNY';
    }

    private static function getFrameworkDefaultLanguage(): string
    {
        $language = self::normalizeLanguage(Env::get('locale', Env::get('lang', 'zh_Hans_CN')));
        return '' !== $language ? $language : 'zh_Hans_CN';
    }

    private static function normalizeCurrency(mixed $currency): string
    {
        $value = strtoupper(trim((string)$currency));
        return $value;
    }

    private static function normalizeLanguage(mixed $language): string
    {
        return trim((string)$language);
    }

    public static function removeExtraDoubleSlashes(null|string $url = ''): string
    {
        if ('' === $url || null === $url) {
            return '';
        }
        $parts = parse_url($url);
        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $rest = str_replace('//', '/', substr($url, strlen($scheme)));
        return $scheme . $rest;
    }

    /**
     * Strip storefront currency/language path segments (OAuth redirect_uri must stay canonical).
     */
    public static function withoutStorefrontLocalizationPrefix(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }
        $path = (string)($parts['path'] ?? '');
        if ($path === '' || $path === '/') {
            return $url;
        }
        $segments = array_values(array_filter(
            explode('/', trim($path, '/')),
            static fn(string $segment): bool => $segment !== ''
        ));
        $loc = State::resolveLocalizationFromPathSegments($segments);
        $consumed = (int)($loc['consumed'] ?? 0);
        $offset = (int)($loc['area_offset'] ?? 0);
        if ($consumed <= 0) {
            return $url;
        }
        $kept = array_merge(
            array_slice($segments, 0, $offset),
            array_slice($segments, $offset + $consumed)
        );
        $newPath = $kept === [] ? '/' : '/' . implode('/', $kept);
        $rebuilt = '';
        if (!empty($parts['scheme'])) {
            $rebuilt .= $parts['scheme'] . '://';
            if (!empty($parts['user'])) {
                $rebuilt .= $parts['user'];
                if (isset($parts['pass'])) {
                    $rebuilt .= ':' . $parts['pass'];
                }
                $rebuilt .= '@';
            }
            $rebuilt .= (string)($parts['host'] ?? '');
            if (isset($parts['port'])) {
                $rebuilt .= ':' . $parts['port'];
            }
        }
        $rebuilt .= $newPath;
        if (isset($parts['query']) && $parts['query'] !== '') {
            $rebuilt .= '?' . $parts['query'];
        }
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt;
    }

    public function getBackendUrl(string $path = '', array $params = [], bool $merge_url_params = false): string
    {
        if ($path) {
            if (!$this->isLink($path)) {
                $path = $this->expandModuleStarPath($path);
                $backendPrefix = trim((string)(Env::getAreaRoutePrefix('backend') ?? ''), '/');
                $areaPath = $backendPrefix !== '' ? '/' . $backendPrefix . '/' : '/';
                // 非后台默认语言写入路径段。省略的是后台默认语言，不是网站前台默认语言。
                $localePrefix = self::getBackendLocalePrefix();
                $localePath = $localePrefix === '' ? '' : ltrim($localePrefix, '/') . '/';
                if ($path === '/' || $path === '') {
                    $url = $this->getRequest()->getBaseHost()
                        . rtrim($areaPath, '/')
                        . ($localePrefix === '' ? '/' : $localePrefix . '/');
                } else {
                    $url = $this->getRequest()->getBaseHost()
                        . $areaPath
                        . $localePath
                        . ltrim($path, '/');
                }
                $url = self::removeExtraDoubleSlashes($url);
            } else {
                $url = $path;
            }
        } else {
            $url = $this->getRequest()->getOriginBaseUrl();
        }

        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    /**
     * 获取后端 URL 的路径部分（不含 scheme/host/port），用于前端 fetch 等，相对当前页 origin 请求，避免端口丢失
     *
     * @param string $path
     * @param array  $params
     * @param bool   $merge_url_params
     * @return string 以 / 开头的 path + query
     */
    public function getBackendUrlPath(string $path = '', array $params = [], bool $merge_url_params = false): string
    {
        $full = $this->getBackendUrl($path, $params, $merge_url_params);
        $pathPart = parse_url($full, PHP_URL_PATH);
        $query = parse_url($full, PHP_URL_QUERY);
        return ($pathPart ?? '') . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    /**
     * 获取后端 API URL 的路径部分（不含 scheme/host/port），用于前端 fetch 等，相对当前页 origin 请求，避免端口丢失
     *
     * @param string $path
     * @param array  $params
     * @param bool   $merge_url_params
     * @return string 以 / 开头的 path + query
     */
    public function getBackendApiUrlPath(string $path = '', array $params = [], bool $merge_url_params = true): string
    {
        $full = $this->getBackendApiUrl($path, $params, $merge_url_params);
        $pathPart = parse_url($full, PHP_URL_PATH);
        $query = parse_url($full, PHP_URL_QUERY);
        return ($pathPart ?? '') . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    public function getOriginBackendUrl(string $path = '', array $params = [], bool $merge_url_params = false): string
    {
        if ($path) {
            if (!$this->isLink($path)) {
                # URL自带星号处理
                $router = $this->getRequest()->getRouterData('backend_router');
                if (str_contains($path, '*')) {
                    $path = str_replace('*', (string)($router ?? ''), $path);
                    $path = str_replace('//', '/', $path);
                }
                $backendPrefix = trim((string)(Env::getAreaRoutePrefix('backend') ?? ''), '/');
                $areaPath = $backendPrefix !== '' ? '/' . $backendPrefix . '/' : '/';
                $localePrefix = self::getBackendLocalePrefix();
                $localePath = $localePrefix === '' ? '' : ltrim($localePrefix, '/') . '/';
                if ($path === '/' || $path === '') {
                    $url = $this->getRequest()->getBaseHost()
                        . rtrim($areaPath, '/')
                        . ($localePrefix === '' ? '/' : $localePrefix . '/');
                } else {
                    $url = $this->getRequest()->getBaseHost()
                        . $areaPath
                        . $localePath
                        . ltrim($path, '/');
                }
                $url = self::removeExtraDoubleSlashes($url);
            } else {
                $url = $path;
            }
        } else {
            $url = $this->getRequest()->getBaseUrl();
        }
        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    /**
     * @DESC          # 获取URL
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/9/22 22:33
     * 参数区：
     *
     * @param string $path
     *
     * @return string
     */
    public function getUri(string $path = ''): string
    {
        if (!$path) {
            return $this->getRequest()->getUri();
        }
        if ($position = strpos($path, '?')) {
            $path = substr($path, 0, $position);
        }
        return $path;
    }

    /**
     * @DESC          # 提取Url
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/2/8 23:27
     * 参数区：
     *
     * @param array $params
     * @param bool $merge_url_params
     * @param string $url
     *
     * @return string
     */
    public function extractedUrl(array $params, bool $merge_url_params = false, string $url = ''): string
    {
        if (empty($url)) {
            $url = $this->getRequest()->getBaseUrl();
        }
        $url_params = [];
        if (strpos($url, '?') !== false) {
            $url_arrs = explode('?', $url);
            $url_query = $url_arrs[1];
            // 确保 $url_query 是字符串
            if (is_string($url_query)) {
                $url_params = explode('&', $url_query);
                foreach ($url_params as $key => $url_param) {
                    unset($url_params[$key]);
                    // 确保 $url_param 是字符串
                    if (is_string($url_param)) {
                        $url_param_arr = explode('=', $url_param);
                        $url_params[$url_param_arr[0]] = $url_param_arr[1] ?? '';
                    }
                }
            }
            $url = $url_arrs[0];
            // 如果原url有参数，并且没有传入参数，则将原url的参数赋值给$params 避免参数丢失
            if ($url_params and empty($params)) {
                $params = $url_params;
            }
        }
        if ($url_params) {
            if ($merge_url_params) {
                if ($params) {
                    $params = array_merge($url_params, $params);
                } else {
                    $params = $url_params;
                }
            } elseif ($params) {
                $params = array_merge($url_params, $params);
            } else {
                $params = $url_params;
            }
        }
        if ($merge_url_params) {
            $getParams = $this->getRequest()->getGet();
            // 过滤掉数组值，只保留字符串值
            foreach ($getParams as $key => $value) {
                if (is_array($value)) {
                    unset($getParams[$key]);
                }
            }
            $params = array_merge($getParams, $params);
        }
        if ($params) {
            // 过滤掉数组值，避免在 http_build_query 时出现问题
            foreach ($params as $key => $param) {
                if (is_array($param) || $param === null || $param === '' || $param === false) {
                    unset($params[$key]);
                }
            }
            if (!empty($params)) {
                $url .= '?' . http_build_query($params);
            }
        }
        $url = self::removeExtraDoubleSlashes($url);
        /** @var EventsManager $eventManager */
        $eventManager = ObjectManager::getInstance(EventsManager::class);
        // Seo path 重写：仅 seo=on。禁止业务模块挂此事件做 query 注入（会漏覆盖、也易干扰重写）。
        if (Env::get('seo')) {
            $eventManager->dispatch('Weline_Framework_Url::url_generate_rewrite', $url);
        }
        // 通用 URL 生成后参数钩子：始终派发（seo on/off 都走）。Theme 画布身份等只挂这里。
        $eventManager->dispatch('Weline_Framework_Url::url_generate_params', $url);
        // Local-dev auto pierce: after rewrite hooks so SEO path changes cannot strip the stamp.
        if (\is_string($url)) {
            $url = FpcMode::appendPierceQueryIfEnabled($url);
        }

        return $url;
    }

    public function isLink($path): bool
    {
        if (str_starts_with($path, 'https://') || str_starts_with($path, 'http://') || str_starts_with($path, '//')) {
            return true;
        }
        return false;
    }

    /**
     * 获取当前请求的协议（静态方法，可在任何地方调用）
     * 
     * @return string 'http' 或 'https'
     */
    public static function getCurrentScheme(): string
    {
        // 按优先级检查各种协议来源
        $sources = [
            w_env('request.scheme'),
            w_env('server.https'),
            w_env('http_x_forwarded_proto'),
            w_env('http_weline_original_scheme'),
            w_env('server.server_port'),
        ];

        foreach ($sources as $value) {
            if ($value === 'https' || $value === 'on' || $value === '1' || $value === '443') {
                return 'https';
            }
        }

        return 'http';
    }
    
    /**
     * 确保 URL 使用当前请求的协议
     * 
     * @param string $url 原始 URL
     * @return string 修正协议后的 URL
     */
    public static function ensureCurrentScheme(string $url): string
    {
        $currentScheme = self::getCurrentScheme();
        
        if (\str_starts_with($url, 'http://')) {
            return $currentScheme . '://' . \substr($url, 7);
        } elseif (\str_starts_with($url, 'https://')) {
            return $currentScheme . '://' . \substr($url, 8);
        }
        
        return $url;
    }
    
    /**
     * 获取静态资源 URL（带版本号）
     * 
     * @param string $path 资源路径（相对于 statics 目录）
     * @param string|null $version 版本号（null 时自动生成）
     * @return string 完整的静态资源 URL
     */
    public function getStaticUrl(string $path, ?string $version = null): string
    {
        $baseHost = $this->getRequest()->getBaseHost();
        $path = \ltrim($path, '/');
        
        // 自动添加版本号
        if ($version === null) {
            $version = Env::get('static_version') ?: '1.0.0';
        }
        
        $url = $baseHost . '/statics/' . $path;
        
        // 添加版本参数
        if ($version && !\str_contains($url, '?')) {
            $url .= '?v=' . $version;
        }
        
        return self::removeExtraDoubleSlashes($url);
    }
    
    /**
     * 获取主题资源 URL
     * 
     * @param string $module 模块名
     * @param string $path 资源路径
     * @param string $area 区域（frontend/backend）
     * @return string 完整的主题资源 URL
     */
    public function getThemeUrl(string $module, string $path, string $area = 'frontend'): string
    {
        $baseHost = $this->getRequest()->getBaseHost();
        $path = \ltrim($path, '/');
        $module = \str_replace('_', '/', $module);
        
        $url = $baseHost . '/statics/' . $area . '/' . $module . '/' . $path;
        
        // 添加版本号
        $version = Env::get('static_version') ?: '1.0.0';
        if (!\str_contains($url, '?')) {
            $url .= '?v=' . $version;
        }
        
        return self::removeExtraDoubleSlashes($url);
    }

    public function getUrlOrigin($s, $use_forwarded_host = false): string
    {
        // 使用统一的协议检测方法
        $protocol = self::getCurrentScheme();
        
        $port = $s['SERVER_PORT'] ?? '80';
        $isDefaultPort = ($protocol === 'https' && $port === '443') || ($protocol === 'http' && $port === '80');
        $portSuffix = $isDefaultPort ? '' : ':' . $port;
        
        $host = ($use_forwarded_host && isset($s['HTTP_X_FORWARDED_HOST'])) 
            ? $s['HTTP_X_FORWARDED_HOST'] 
            : ($s['SERVER_NAME'] ?? $s['HTTP_HOST'] ?? 'localhost');
        
        // 如果 host 已经包含端口，不重复添加
        if (\str_contains($host, ':')) {
            return $protocol . '://' . $host;
        }
        
        return $protocol . '://' . $host . $portSuffix;
    }

    public function getFullUrl($s, $use_forwarded_host = false): string
    {
        return self::removeExtraDoubleSlashes($this->getUrlOrigin($s, $use_forwarded_host) . '/' . ($s['WELINE_ORIGIN_REQUEST_URI'] ?? $s['REQUEST_URI']));
    }

    public function getCurrentUrl(array $params = [], bool $merge_url_params = true): string
    {
        $server = self::currentServer();
        $url = self::removeExtraDoubleSlashes(
            $this->getUrlOrigin($server, false) . '/' . ((string)($server['WELINE_ORIGIN_REQUEST_URI'] ?? $server['REQUEST_URI'] ?? '/'))
        );
        return $this->extractedUrl($params, $merge_url_params, $url);
    }

    public static $parserServer = [];
    // P10：parserSites / parserCurrencies / parserLanguages / knownParser* /
    // parserValidationMetadataLoaded 已收敛到父类 {@see UrlProcessParserBags}，
    // 静态存储由本类共享，访问面不变。
    public static $parserMatchs = [];
    public static array $parserSiteMatchs = [];
    private static array $parserSiteMatchUrlCache = [];

    public static array $parserUrlCache = [];

    /**
     * @param array<string, mixed> $context
     */
    private static function buildUrlRequestCacheKey(string $scope, string $url, array $context = []): string
    {
        $currentServer = self::currentServer();
        $parserServer = self::$parserServer;
        $contextValue = static function (string $key, string $fallback = '') use ($currentServer, $parserServer): string {
            $value = (string)($parserServer[$key] ?? '');
            if ($value !== '') {
                return $value;
            }
            return (string)($currentServer[$key] ?? $fallback);
        };
        $scopeContext = [
            'scope' => $scope,
            'url' => $url,
            'area' => $contextValue('WELINE_AREA'),
            'area_route' => $contextValue('WELINE_AREA_ROUTE'),
            'website_id' => $contextValue('WELINE_WEBSITE_ID'),
            'website_code' => $contextValue('WELINE_WEBSITE_CODE'),
            'website_url' => $contextValue('WELINE_WEBSITE_URL'),
            'lang' => $contextValue('WELINE_USER_LANG'),
            'currency' => $contextValue('WELINE_USER_CURRENCY'),
            'host' => (string)($currentServer['HTTP_HOST'] ?? $currentServer['SERVER_NAME'] ?? $parserServer['HTTP_HOST'] ?? $parserServer['SERVER_NAME'] ?? ''),
            'request_uri' => (string)($currentServer['WELINE_ORIGIN_REQUEST_URI'] ?? $currentServer['REQUEST_URI'] ?? $parserServer['WELINE_ORIGIN_REQUEST_URI'] ?? $parserServer['REQUEST_URI'] ?? ''),
            'full_request_uri' => (string)($currentServer['WELINE_FULL_REQUEST_URI'] ?? $parserServer['WELINE_FULL_REQUEST_URI'] ?? ''),
        ];

        return KeyBuilder::requestScopeHash(
            \array_replace($scopeContext, $context),
            ['full_request_uri' => false]
        );
    }

    /**
     * Stable SEO-decode identity: website + locale-stripped lookup path.
     *
     * Must not embed lang/currency/request_uri/raw URL literals — parser writes
     * WELINE_USER_LANG after the first decode, and applyParsedUrl re-decodes
     * ORIGIN vs absolute forms; those must hit the same L1 entry.
     *
     * @return array{website_id:string,lookup_path:string,host:string,area:string}
     */
    /**
     * 按当前执行环境读取 parser 事实，三层口径：
     * 窗口内（fiberScratchWindowDepth>0）—— live statics 就是本 fiber scratch 的工作副本；
     * 窗口外但在 fiber 内 —— 必须读本 fiber 的持久 state，live statics 此时可能是
     *   邻居 fiber 的工作副本（交错执行下是稳定污染源）；
     * 非 fiber（FPM/CLI/main）—— live statics 本就归本执行者所有。
     */
    private static function scopedParserServer(): array
    {
        if (self::$fiberScratchWindowDepth > 0) {
            return self::$parserServer;
        }
        try {
            if (self::currentParserFiber() !== null) {
                return self::parserState()->parserServer;
            }
        } catch (\Throwable) {
        }
        return self::$parserServer;
    }

    private static function seoDecodeLookupIdentity(string $url, string $websiteId = ''): array
    {
        $currentServer = self::currentServer();
        $parserServer = self::scopedParserServer();
        $contextValue = static function (string $key, string $fallback = '') use ($currentServer, $parserServer): string {
            $value = (string)($parserServer[$key] ?? '');
            if ($value !== '') {
                return $value;
            }
            return (string)($currentServer[$key] ?? $fallback);
        };

        $pathOnly = (string)(\parse_url($url, \PHP_URL_PATH) ?: $url);
        $lookupPath = '';
        try {
            $lookupPath = (string)(self::stripStorefrontLocalizationFromPath($pathOnly)['path'] ?? '');
        } catch (\Throwable) {
            // Fail-open for early bootstrap / contract harness without Env BP:
            // keep path-only identity so absolute vs relative forms still unify.
            $lookupPath = \ltrim((string)(\strtok($pathOnly, '?') ?: $pathOnly), '/');
        }

        return [
            'website_id' => $websiteId !== '' ? $websiteId : $contextValue('WELINE_WEBSITE_ID'),
            'lookup_path' => $lookupPath,
            'host' => (string)($currentServer['HTTP_HOST'] ?? $currentServer['SERVER_NAME'] ?? $parserServer['HTTP_HOST'] ?? $parserServer['SERVER_NAME'] ?? ''),
            'area' => $contextValue('WELINE_AREA'),
        ];
    }

    /**
     * Process + request L1 identity for SEO decode results.
     *
     * Must not embed the current page request_uri / area_route / request_prefix /
     * lang / currency / raw URL: those shard one entry per PDP or false-cold after
     * parser mutates WELINE_USER_LANG (cap 4096 thrash).
     */
    private static function buildUrlProcessDecodeCacheKey(string $url, string $websiteId = ''): string
    {
        $identity = self::seoDecodeLookupIdentity($url, $websiteId);

        return KeyBuilder::requestScopeHash([
            'scope' => 'decode_url_process',
            'cache_version' => '20261016-lookup-path-identity',
            'website_id' => $identity['website_id'],
            'lookup_path' => $identity['lookup_path'],
            'host' => $identity['host'],
            'area' => $identity['area'],
        ], [
            'area' => false,
            'area_route' => false,
            'website' => false,
            'website_url' => false,
            'host' => false,
            'base_url' => false,
            'lang' => false,
            'lang_local' => false,
            'currency' => false,
            'request_prefix' => false,
            'full_request_uri' => false,
        ]);
    }

    public static function parse_url(string $url, string $key = '', string $default = ''): array|string
    {
        $scratchBackup = self::enterFiberScratchWindow();
        try {
            $cacheKey = self::buildUrlRequestCacheKey('parse_url', $url);
            if (isset(self::$parserUrlCache[$cacheKey])) {
                if ($key) {
                    return self::$parserUrlCache[$cacheKey][$key] ?? $default;
                }
                return self::$parserUrlCache[$cacheKey];
            }
            try {
                $parsed = parse_url($url);
            } catch (\ValueError $e) {
                $parsed = [];
                if (\function_exists('w_log_warning')) {
                    \w_log_warning('[Url] parse_url failed for malformed URL: ' . $e->getMessage());
                }
            }
            // PHP parse_url corrupts bare UTF-8 query bytes; overlay path/query from a
            // byte-safe splitter (same contract as WorkerPolicyKernel).
            if (\is_array($parsed)) {
                $split = self::splitRequestTargetPathQuery($url);
                if (!isset($split['error'])) {
                    $parsed['path'] = $split['path'];
                    if ($split['raw_query'] !== '') {
                        $parsed['query'] = $split['raw_query'];
                    } else {
                        unset($parsed['query']);
                    }
                }
            }
            self::storeCappedArrayItem(
                self::$parserUrlCache,
                $cacheKey,
                is_array($parsed) ? $parsed : [],
                self::REQUEST_PARSER_URL_CACHE_MAX_ITEMS
            );
            if ($key) {
                return self::$parserUrlCache[$cacheKey][$key] ?? $default;
            }
            return self::$parserUrlCache[$cacheKey];
        } finally {
            self::leaveFiberScratchWindow($scratchBackup);
        }
    }

    public static array $splitUrlCache = [];

    public static function split_url(string $url, string $key = '', string $default = ''): array|string
    {
        $scratchBackup = self::enterFiberScratchWindow();
        try {
            return self::splitUrlWithScratchBound($url, $key, $default);
        } finally {
            self::leaveFiberScratchWindow($scratchBackup);
        }
    }

    private static function splitUrlWithScratchBound(string $url, string $key = '', string $default = ''): array|string
    {
        $cacheKey = self::buildUrlRequestCacheKey('split_url', $url);
        if (isset(self::$splitUrlCache[$cacheKey])) {
            if ($key) {
                return self::$splitUrlCache[$cacheKey][$key] ?? $default;
            }
            return self::$splitUrlCache[$cacheKey];
        }
        $parse = self::parse_url($url);
        if (!is_array($parse)) {
            $parse = [];
        }
        $path = $parse['path'] ?? '';
        $paths = [];
        if ($path) {
            $paths = explode('/', trim($path, '/'));
        }
        self::storeCappedArrayItem(self::$splitUrlCache, $cacheKey, [
            'path' => $parse['path'] ?? '',
            'split' => $paths,
            'query' => $parse['query'] ?? '',
        ], self::REQUEST_PARSER_SPLIT_CACHE_MAX_ITEMS);
        if ($key) {
            return self::$splitUrlCache[$cacheKey][$key] ?? $default;
        }
        return self::$splitUrlCache[$cacheKey];
    }

    public static array $parserCache = [];
    
    /**
     * 防止重入标志，避免在获取网站列表时触发循环
     * @var bool
     */
    private static bool $parsingInProgress = false;

    public static function parser(string $parse_url = '', string $key = ''): array|string
    {
        $perfStart = \microtime(true);
        $perfMarks = [];
        $isCurrentRequestParse = $parse_url === '' || self::isCurrentRequestUrl($parse_url);
        $perfMark = static function (string $name) use (&$perfMarks, $perfStart): void {
            $perfMarks[$name] = \round((\microtime(true) - $perfStart) * 1000, 2);
        };
        // currentness 进 fiber 态而非进程 static：WLS fiber 交错下进程旗标会被
        // 另一 fiber 的并发解析覆写。嵌套解析（窗口 depth>1）先存外层旗标，
        // finally 里先恢复旗标再退窗——外层解析恢复自己的口径。
        $parserScratchBackup = self::enterFiberScratchWindow();
        $parserFlagState = self::parserState();
        $prevIsCurrentRequestParse = $parserFlagState->isCurrentRequestParse;
        $parserFlagState->isCurrentRequestParse = $isCurrentRequestParse;
        // 非当前请求的解析对 scratch 是事务性的：其产物只属于返回值（与命中缓存），
        // 退出时原样归还 parserServer。否则渲染期 hreflang/canonical/站内链接生成
        // 会把外文 URL 的 WELINE_USER_LANG/WEBSITE_ID 等事实留在本 fiber scratch，
        // 迟到的当前请求解析（或同 fiber 下一次解析）读到即整体篡位。
        $foreignParserServerBackup = $isCurrentRequestParse ? null : self::$parserServer;

        // 防止重入：如果正在解析中，直接返回URL，避免无限循环
        try {
        if (self::$parsingInProgress) {
            return $parse_url ?: (string)(self::currentServer()['REQUEST_URI'] ?? '/');
        }
        
        # 静态文件不用再分析店铺（只读 WELINE_IS_STATIC_FILE 或对给定 URL 用统一判断）
        if ($parse_url && weline_is_static_file_path($parse_url)) {
            return $parse_url;
        }
        if (!$parse_url && !empty(self::currentServer()['WELINE_IS_STATIC_FILE'])) {
            return (string)(self::currentServer()['REQUEST_URI'] ?? '/');
        }

        self::ensureParserSitesFresh();
        $perfMark('sites_fresh');

        $url = $parse_url;
        # 初始化server（直接使用 self::$parserServer，避免局部变量与静态属性不一致导致跨请求污染）
        if (empty(self::$parserServer)) {
            self::$parserServer = self::currentServer();
            self::$parserServer['WELINE_ORIGIN_TIMEZONE'] = date_default_timezone_get();

            // 使用新的 area_routes 分组配置获取区域前缀
            $restFrontendPrefix = Env::getAreaRoutePrefix('rest_frontend');
            if (empty($restFrontendPrefix)) {
                // 如果没有配置，使用默认值 'api'
                self::$parserServer['WELINE_REST_FRONTEND_PREFIX'] = 'api';
            } else {
                self::$parserServer['WELINE_REST_FRONTEND_PREFIX'] = strtolower($restFrontendPrefix);
            }
            self::$parserServer['WELINE_REST_BACKEND_PREFIX'] = Env::getAreaRoutePrefix('rest_backend') ?? '';
            self::$parserServer['WELINE_BACKEND_PREFIX'] = Env::getAreaRoutePrefix('backend') ?? '';

            // 保留旧的变量名以兼容，后续可逐步移除
            self::$parserServer['WELINE_API_AREA'] = self::$parserServer['WELINE_REST_FRONTEND_PREFIX'];
            self::$parserServer['WELINE_API_AREA_PREFIX'] = '/' . self::$parserServer['WELINE_REST_FRONTEND_PREFIX'] . '/';
            self::$parserServer['WELINE_API_ADMIN_AREA'] = self::$parserServer['WELINE_REST_BACKEND_PREFIX'];
            self::$parserServer['WELINE_BACKEND_AREA'] = self::$parserServer['WELINE_BACKEND_PREFIX'];

            self::$parserServer['WELINE_AREA_ROUTE'] = '';
            self::$parserServer['WELINE_AREA'] = 'frontend';
            // Do not seed USER_LANG/CURRENCY from State before website match.
            // Without WebsiteData, State falls back to preferredLanguageCodes()[0]
            // (often en_US) and then blocks overwriting with website.default_language.
            self::$parserServer['WELINE_USER_CURRENCY'] = '';
            self::$parserServer['WELINE_USER_LANG'] = '';
            self::$parserServer['WELINE_WEBSITE_ID'] = self::$parserServer['WELINE_WEBSITE_ID'] ?? '';
            self::$parserServer['WELINE_WEBSITE_CODE'] = self::$parserServer['WELINE_WEBSITE_CODE'] ?? '';
            self::$parserServer['WELINE_WEBSITE_URL'] = self::$parserServer['WELINE_WEBSITE_URL'] ?? '';
        }
        // Current-request parses must reseal visitor URI from the transport
        // snapshot ($_SERVER). Context/parserServer leftovers can carry a
        // duplicated currency segment (/mount/USD/USD) from an earlier Fiber
        // parse and would otherwise 301-loop.
        if ($isCurrentRequestParse) {
            self::resealVisitorUriFromWire();
        }
        $perfMark('server_init');
        
        if ($url) {
            $split = self::splitRequestTargetPathQuery($url);
            if (isset($split['error'])) {
                $path = '';
                $query = '';
            } else {
                $path = $split['path'];
                $query = $split['raw_query'];
            }
            $uri = $path . ($query !== '' ? '?' . $query : '');
        } else {
            // 1) 百分号解码：REQUEST_URI 先 rawurldecode（%2F→/ 等），便于后续网站匹配与重写查找
            $currentServer = self::currentServer();
            $request_uri = (string)(
                self::$parserServer['WELINE_ORIGIN_REQUEST_URI']
                ?? self::$parserServer['REQUEST_URI']
                ?? $currentServer['WELINE_ORIGIN_REQUEST_URI']
                ?? $currentServer['REQUEST_URI']
                ?? '/'
            );
            $request_uri = rawurldecode($request_uri);
            $uri = $request_uri;
            if (!str_starts_with($request_uri, '/')) {
                $request_uri = '/' . $request_uri;
            }
            $url = ((string)($currentServer['REQUEST_SCHEME'] ?? 'http')) . '://' . (string)($currentServer['HTTP_HOST'] ?? 'localhost') . $request_uri;
            // 后续必须执行：2) 网站信息解码（匹配 self::$parserSites，设置 WELINE_WEBSITE_ID 等）
            // 3) 重写路由解码（decode_url → seo_decode 事件，查找 UrlRewrite 并改写为真实 path）
            // 缺一会导致路由或网站上下文错误
        }
        // Fail closed before website match / seo_decode SQL: invalid UTF-8 must not reach PG.
        if (!self::isValidUtf8Text((string)$uri)) {
            throw new NoRouterException(400, 'Invalid request URI encoding');
        }
        // FPM / 非 WLS 入口也做保守注入探针拒绝（WLS 侧由 WorkerPolicyKernel 权威拦截）。
        // 通行章（FPC 打穿章）视为受信运维流量：带章即跳过本门，与 RequestFilter / WorkerPolicyKernel 一致。
        if (self::looksLikeInjectionProbe((string)$uri) && !self::hasPiercePass()) {
            throw new NoRouterException(403, 'Suspicious request URI rejected');
        }
        // Lock visitor-facing origin + path locale BEFORE strip/rewrite/cache.
        // detectLanguage and SEO rewrite both mutate the working URI; without an
        // early lock, PageBuilder intermittently sees only the controller path.
        if ($isCurrentRequestParse) {
            // Modules may rewrite routing URI while preserving a visitor-facing origin
            // (e.g. Theme live preview /~preview/{token}/… → remainder for site match).
            try {
                $normalized = self::normalizeVisitorUri((string)$uri);
                $originUri = $normalized['origin_uri'];
                $routingUri = $normalized['routing_uri'];
                if ($originUri !== '') {
                    self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] = $originUri;
                    self::$parserServer['ORIGIN_REQUEST_URI'] = $originUri;
                    try {
                        \Weline\Framework\Env\WelineEnv::setServer(
                            'WELINE_ORIGIN_REQUEST_URI',
                            $originUri,
                            'Url::normalize_visitor_uri'
                        );
                    } catch (\Throwable) {
                    }
                }
                if ($routingUri !== '' && $routingUri !== (string)$uri) {
                    $uri = $routingUri;
                    $pathOnly = (string)(\parse_url($routingUri, \PHP_URL_PATH) ?: $routingUri);
                    $queryOnly = (string)(\parse_url($routingUri, \PHP_URL_QUERY) ?: '');
                    $hostPart = (string)(self::currentServer()['HTTP_HOST'] ?? 'localhost');
                    $schemePart = (string)(self::currentServer()['REQUEST_SCHEME'] ?? 'http');
                    $url = $schemePart . '://' . $hostPart . $pathOnly . ($queryOnly !== '' ? '?' . $queryOnly : '');
                    self::$parserServer['REQUEST_URI'] = $routingUri;
                }
            } catch (\Throwable) {
            }
            self::lockVisitorFacingRequestUri(
                (string)(self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] ?? $uri)
            );
        }
        # 静态文件不用再分析店铺（只读请求入口写入的 WELINE_IS_STATIC_FILE）
        if (!empty(self::currentServer()['WELINE_IS_STATIC_FILE'])) {
            return $url;
        }
        $perfMark('request_url');
        $parserCacheKey = self::buildUrlRequestCacheKey('parser', $url, [
            'input_url' => $parse_url,
        ]);
        // 如果 self::$parserSites 已经初始化，直接使用，避免重复事件分发
        if (empty(self::$parserSites)) {
            self::$parsingInProgress = true;
            try {
                $detectWebsiteStart = \microtime(true);
                $detect_website_data = new DataObject([
                    'sites' => [],
                    'site_sample' => [
                        "website_id" => 0,
                        "name" => "默认网站",
                        "code" => "default",
                        "url" => "http://127.0.0.1:9981/default",
                        "default_currency" => "CNY",
                        "default_language" => "zh_Hans_CN",
                        "default_timezone" => "Asia/Shanghai",
                    ],
                    'get_sites' => true
                ]);
                $eventManager = w_obj(EventsManager::class);
                $eventManager->dispatch('Weline_Framework_Url::detect_website', $detect_website_data);
                $detectWebsiteEnd = \microtime(true);
                $detectWebsiteDuration = \round(($detectWebsiteEnd - $detectWebsiteStart) * 1000, 2);
                if ($detectWebsiteDuration > 100) {
                    w_log_warning('[WLS Performance] detect_website event took ' . $detectWebsiteDuration . 'ms');
                }
                $sites = $detect_website_data->getData('sites');
                self::publishParserSites(\is_array($sites) ? $sites : []);
            } finally {
                // 确保无论成功或异常都重置标志
                self::$parsingInProgress = false;
            }
        }
        # 匹配网站：在全部候选中选最长挂载 path（禁止增量表首个命中）
        $perfMark('sites_loaded');
        $parsers = self::parse_url($url);
        if (!is_array($parsers)) {
            $parsers = [];
        }
        // Absolute URLs carry the authoritative scheme. WLS TLS/proxy requests
        // can expose REQUEST_SCHEME=http while the parsed URL is https://...
        $currentScheme = self::getCurrentScheme();
        $requestScheme = \strtolower((string)($parsers['scheme'] ?? ''));
        if ($requestScheme !== 'http' && $requestScheme !== 'https') {
            $requestScheme = $currentScheme;
        }
        $hostPart = ($parsers['host'] ?? 'localhost');
        $portPart = ($parsers['port'] ?? '');
        // Never publish the Worker listen port as the storefront origin — it is an
        // internal H1 upstream address (Nginx → 127.0.0.1:WLS_PORT), not public.
        $listenPort = self::workerListenPortString();
        if ($listenPort !== '' && (string)$portPart === $listenPort) {
            $portPart = '';
        }
        // Host:9555 请求 URL 不得带着 Worker 口去最长站匹配，否则 https://host:9555/
        // 对不上注册的 https://host/，bestMatch 失败后会留下污染源。
        if ($listenPort !== '' && \str_contains($url, ':' . $listenPort)) {
            // Delimiter must not be `#`: lookahead includes literal `#` (fragment).
            $url = self::stripWorkerListenPortFromUrl($url, $listenPort);
        }
        $portSuffix = ($portPart === '' || $portPart === '80' || $portPart === '443') ? '' : ':' . $portPart;
        $data['website_url'] = $requestScheme . '://' . $hostPart . $portSuffix;
        self::$parserServer['WELINE_WEBSITE_URL'] = $data['website_url'];
        $bestMatch = self::selectLongestWebsiteBaseMatch($url, $requestScheme, (string)$portPart);
        if ($bestMatch !== null) {
            $site_url = $bestMatch['site_url'];
            $site = $bestMatch['site'];
            $url = $bestMatch['remainder'];
            $uri = self::parse_url($url, 'path') ?: '';
            if (isset(self::$parserSiteMatchs[$site_url])) {
                $data = array_merge((array)$data, self::$parserSiteMatchs[$site_url]);
            }
            $data['url'] = $url;
            $parsed_url = self::parse_url($url);
            $data['parse'] = is_array($parsed_url) ? $parsed_url : [];
            // Canonical registry URL (https://host) — NOT site_url_for_match
            // (http://host:9555). Match URL only peels the mount; baking <base>/@url
            // from the Worker listen origin causes HTTPS mixed-content and kills CSS.
            $matchedWebsiteUrl = (string)$bestMatch['site_url'];
            $data['website_url'] = $matchedWebsiteUrl;
            $data['website'] = $site;
            self::$parserServer['WELINE_WEBSITE_CODE'] = $site['code'];
            self::$parserServer['WELINE_WEBSITE_ID'] = $site['website_id'];
            self::$parserServer['WELINE_WEBSITE_URL'] = $matchedWebsiteUrl;
            self::$parserServer['WELINE_WEBSITE_CURRENCY'] = $site['default_currency'];
            self::$parserServer['WELINE_WEBSITE_LANGUAGE'] = $site['default_language'];
            // Prefer website defaults for bare-path; path locale detection overwrites later.
            $defaultLang = trim((string)($site['default_language'] ?? ''));
            if ($defaultLang !== '') {
                self::$parserServer['WELINE_USER_LANG'] = $defaultLang;
            }
            // No shared-state fallback: empty stays empty. App::synchronizeParsedLocalization
            // fills the website default; reading WelineEnv::getLang() here pulls another
            // Fiber's context (e.g. maintenance-publish language override) into shared statics.
            $defaultCurrency = trim((string)($site['default_currency'] ?? ''));
            if ($defaultCurrency !== '') {
                self::$parserServer['WELINE_USER_CURRENCY'] = $defaultCurrency;
            } elseif (empty(self::$parserServer['WELINE_USER_CURRENCY'])) {
                self::$parserServer['WELINE_USER_CURRENCY'] = WelineEnv::getCurrency();
            }
            # 如果URI是空的，后边就不用判断了，直接返回环境包含的参数
            if (empty($uri)) {
                $query_part = self::parse_url($url, 'query') ?: '';
                $query = $query_part ? '?' . $query_part : '';
                $data['url'] = $matchedWebsiteUrl . $query;
                $data['server'] = self::$parserServer;
                $data['language'] = self::$parserServer['WELINE_USER_LANG'];
                $data['currency'] = self::$parserServer['WELINE_USER_CURRENCY'];
                if ($key) {
                    return $data[$key] ?? '';
                }
                return $data;
            }
        }

        # 如果网站匹配失败，从完整URL中提取路径部分，并回退到默认网站
        $perfMark('site_match');
        if (!isset($data['website']) && str_contains($url, '://')) {
            // The site map is process state, already populated by the earlier
            // ensureParserSitesLoaded() call in this same parse. Resetting it
            // here forced a full detect_website dispatch (DB read) on every
            // absolute-URL parse — the common storefront path. Only reload when
            // the map really is empty.
            if (empty(self::$parserSites)) {
                self::ensureParserSitesLoaded();
            }
            $bestMatch = self::selectLongestWebsiteBaseMatch($url, $requestScheme, (string)$portPart);
            if ($bestMatch !== null) {
                $site_url = $bestMatch['site_url'];
                $site = $bestMatch['site'];
                $url = $bestMatch['remainder'];
                $uri = self::parse_url($url, 'path') ?: '';
                if (isset(self::$parserSiteMatchs[$site_url])) {
                    $data = array_merge((array)$data, self::$parserSiteMatchs[$site_url]);
                }
                $data['url'] = $url;
                $parsed_url = self::parse_url($url);
                $data['parse'] = is_array($parsed_url) ? $parsed_url : [];
                $matchedWebsiteUrl = (string)$bestMatch['site_url'];
                $data['website_url'] = $matchedWebsiteUrl;
                $data['website'] = $site;
                self::$parserServer['WELINE_WEBSITE_CODE'] = $site['code'];
                self::$parserServer['WELINE_WEBSITE_ID'] = $site['website_id'];
                self::$parserServer['WELINE_WEBSITE_URL'] = $matchedWebsiteUrl;
                self::$parserServer['WELINE_WEBSITE_CURRENCY'] = $site['default_currency'];
                self::$parserServer['WELINE_WEBSITE_LANGUAGE'] = $site['default_language'];
                // Prefer website defaults for bare-path; path locale detection overwrites later.
                $defaultLang = trim((string)($site['default_language'] ?? ''));
                if ($defaultLang !== '') {
                    self::$parserServer['WELINE_USER_LANG'] = $defaultLang;
                }
                // No shared-state fallback (see first site-match branch above).
                $defaultCurrency = trim((string)($site['default_currency'] ?? ''));
                if ($defaultCurrency !== '') {
                    self::$parserServer['WELINE_USER_CURRENCY'] = $defaultCurrency;
                } elseif (empty(self::$parserServer['WELINE_USER_CURRENCY'])) {
                    self::$parserServer['WELINE_USER_CURRENCY'] = WelineEnv::getCurrency();
                }
                if (empty($uri)) {
                    $query_part = self::parse_url($url, 'query') ?: '';
                    $query = $query_part ? '?' . $query_part : '';
                    $data['url'] = $matchedWebsiteUrl . $query;
                    $data['server'] = self::$parserServer;
                    $data['language'] = self::$parserServer['WELINE_USER_LANG'];
                    $data['currency'] = self::$parserServer['WELINE_USER_CURRENCY'];
                    if ($key) {
                        return $data[$key] ?? '';
                    }
                    return $data;
                }
            }
            if (!isset($data['website'])) {
                $directSite = self::detectWebsiteForAbsoluteUrl($url);
                if ($directSite !== null) {
                    $matchedWebsiteUrl = (string)($directSite['url'] ?? $data['website_url'] ?? '');
                    $consumed = self::tryConsumeWebsiteBaseUrl($url, $matchedWebsiteUrl);
                    if ($consumed['matched']) {
                        $url = $consumed['remainder'];
                    } else {
                        $fallbackPath = self::parse_url($url, 'path') ?: '/';
                        $fallbackQuery = self::parse_url($url, 'query') ?: '';
                        $url = $fallbackPath . ($fallbackQuery !== '' ? '?' . $fallbackQuery : '');
                    }
                    if ($url === '') {
                        $url = '/';
                    }
                    $uri = self::parse_url($url, 'path') ?: '/';
                    $parsed_url = self::parse_url($url);
                    $data['url'] = $url;
                    $data['parse'] = \is_array($parsed_url) ? $parsed_url : [];
                    $data['website_url'] = $matchedWebsiteUrl !== '' ? $matchedWebsiteUrl : (string)($data['website_url'] ?? '');
                    $data['website'] = $directSite;
                    // Copy-on-write publish so concurrent fibers never see a torn map.
                    $published = self::$parserSites;
                    $published[$data['website_url']] = $directSite;
                    self::$parserSites = $published;
                    self::$parserSiteMatchUrlCache = [];
                    self::$parserServer['WELINE_WEBSITE_CODE'] = $directSite['code'] ?? '';
                    self::$parserServer['WELINE_WEBSITE_ID'] = $directSite['website_id'] ?? '';
                    self::$parserServer['WELINE_WEBSITE_URL'] = $data['website_url'];
                    self::$parserServer['WELINE_WEBSITE_CURRENCY'] = $directSite['default_currency'] ?? '';
                    self::$parserServer['WELINE_WEBSITE_LANGUAGE'] = $directSite['default_language'] ?? '';
                    $defaultLang = trim((string)($directSite['default_language'] ?? ''));
                    if ($defaultLang !== '') {
                        self::$parserServer['WELINE_USER_LANG'] = $defaultLang;
                    }
                    // No shared-state fallback (see first site-match branch above).
                    $defaultCurrency = trim((string)($directSite['default_currency'] ?? ''));
                    if ($defaultCurrency !== '') {
                        self::$parserServer['WELINE_USER_CURRENCY'] = $defaultCurrency;
                    } elseif (empty(self::$parserServer['WELINE_USER_CURRENCY'])) {
                        self::$parserServer['WELINE_USER_CURRENCY'] = WelineEnv::getCurrency();
                    }
                }
            }
            $parsed = self::parse_url($url);
            if (isset($parsed['path'])) {
                # 规范化路径：去除多余斜杠，确保以 / 开头
                $path = $parsed['path'];
                $path = str_replace('//', '/', $path);
                if (!str_starts_with($path, '/')) {
                    $path = '/' . $path;
                }
                $url = $path . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
                $uri = $path . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
            }

            // Host misses must not inherit an arbitrary website context.
            // Website rewrites require an explicit Website.url or WebsiteDomain match.
            if (!isset($data['website'])) {
                unset($data['website']);
                self::$parserServer['WELINE_WEBSITE_CODE'] = '';
                self::$parserServer['WELINE_WEBSITE_ID'] = '';
                self::$parserServer['WELINE_WEBSITE_CURRENCY'] = '';
                self::$parserServer['WELINE_WEBSITE_LANGUAGE'] = '';
            }
        }

        # 前缀区域去除
        $perfMark('fallback_site');
        $splits = self::split_url($url, 'split');

        # 完全前缀匹配 最长匹配逻辑（[网站前缀]/[货币前缀]/[语言前缀]）三个参数都存在的情况
        foreach (self::$parserMatchs as $match_url => $match_data) {
            if (str_starts_with($url, $match_url)) {
                $url = str_replace($match_url, '', $url);
                // 关键修复：必须使用缓存的完整 $match_data（包含 server, area, currency 等）
                // 而不是返回当前局部变量 $data（缺少 server 等关键字段）
                // 否则 processUrlParse() 无法正确识别后台/前台/API 请求，导致间歇性 404
                $matchResult = $match_data;
                $matchResult['url'] = $url;
                // 更新 server 中的 REQUEST_URI 为当前请求的实际路由部分
                if (isset($matchResult['server'])) {
                    $matchResult['server']['ORIGIN_REQUEST_URI'] = $uri;
                    $matchResult['server']['REQUEST_URI'] = $url;
                } else {
                    // 兼容：如果缓存数据意外缺少 server，使用 self::$parserServer
                    self::$parserServer['ORIGIN_REQUEST_URI'] = $uri;
                    self::$parserServer['REQUEST_URI'] = $url;
                    $matchResult['server'] = self::$parserServer;
                }
                if ($isCurrentRequestParse) {
                    $matchResult = self::rehydrateVisitorLocaleOnParseResult($matchResult, (string)$uri);
                    $matchResult = self::alignParseResultWithLiveParserServer(
                        $matchResult,
                        (string)$uri,
                        (string)$url
                    );
                    self::syncParserServerToCurrentContext();
                }
                if ($key) {
                    return $matchResult[$key] ?? '';
                }
                return $matchResult;
            }
        }
        # 完全url匹配  比如只有语言，或者只有货币的情况
        if (isset(self::$parserCache[$parserCacheKey])) {
            $cached = self::$parserCache[$parserCacheKey];
            if (\is_array($cached) && $isCurrentRequestParse) {
                // rehydrate/align 的语义是把「本请求的访客面向事实」补回命中缓存的
                // 解析结果；非当前请求解析走这条链只会把本请求 URI/locale 涂改到
                // 外文 URL 的返回值里（locale 篡位事故读取侧通路）。
                $cached = self::rehydrateVisitorLocaleOnParseResult($cached, (string)$uri);
                $cached = self::alignParseResultWithLiveParserServer(
                    $cached,
                    (string)$uri,
                    (string)($cached['url'] ?? $url)
                );
                self::syncParserServerToCurrentContext();
            }
            if ($key) {
                return \is_array($cached) ? ($cached[$key] ?? '') : '';
            }
            return $cached;
        }
        $perfMark('prefix_cache');
        # 如果还有路由
        $area = $splits[0] ?? '';
        if (empty($area)) {
            // path 为空（如 "/"）时不能直接 return：须继续走 Cookie/默认值填充、decode_url 重写解码、
            // 并把 parserServer（含 WELINE_WEBSITE_ID）包装进 $data['server'] 返回，否则网站匹配不到站点 id/页面 id、查不到重写路由
            $uri = str_starts_with($url, '/') ? $url : '/' . $url;
            $has_area = false;
            self::$parserServer['WELINE_AREA'] = 'frontend';
            self::$parserServer['WELINE_AREA_ROUTE'] = '';
            self::$parserServer['REQUEST_URI'] = $uri;
        } else {
        $has_area = $data['has_area'] ?? false;
        
        // 使用 Env::getAreaByRoutePrefix() 动态识别区域
        // 支持通过 URL 首段匹配 area_routes 配置
        $matchedArea = Env::getAreaByRoutePrefix($area);

        if ($matchedArea !== null) {
            // 匹配到配置的区域前缀
            switch ($matchedArea) {
                case 'rest_frontend':
                    self::$parserServer['WELINE_AREA'] = 'rest_frontend';
                    self::$parserServer['WELINE_AREA_ROUTE'] = '/' . $area . '/';
                    array_shift($splits);
                    $uri = '/' . implode('/', $splits);
                    $has_area = true;
                    self::$parserServer['REQUEST_URI'] = $uri;
                    break;
                case 'rest_backend':
                    self::$parserServer['WELINE_AREA'] = 'rest_backend';
                    self::$parserServer['WELINE_AREA_ROUTE'] = $area;
                    array_shift($splits);
                    $uri = '/' . implode('/', $splits);
                    $has_area = true;
                    self::$parserServer['REQUEST_URI'] = $uri;
                    break;
                case 'backend':
                    // 后台 URL：/backendKey/USD/zh_Hans_CN/admin/login
                    // backendKey（如 U0Ma5pkoi8tl3wiDiIh6FV0XCo1Tg1E8）已能识别后台
                    // 去掉首段 backend key，直接使用剩余路径，不需要额外添加 /admin/ 前缀
                    // REQUEST_URI = /USD/zh_Hans_CN/admin/login（原始路径已包含 admin/）
                    // WELINE_AREA_ROUTE = ''，路由匹配时无需额外去除前缀
                    self::$parserServer['WELINE_AREA'] = 'backend';
                    self::$parserServer['WELINE_AREA_ROUTE'] = '';
                    array_shift($splits);  // 去掉 backend key
                    $uri = '/' . implode('/', $splits);
                    $has_area = true;
                    self::$parserServer['REQUEST_URI'] = $uri;

                    // 诊断日志：记录后台 URL 解析
                    if (Env::get('wls.debug.hot_path_logs', false) && str_contains($uri, 'ai-site-agent')) {
                        w_log_warning('[Url::parser] Backend URL detected | uri=' . $uri . ' | area=backend | backendKey=' . $area);
                    }
                    break;
            }
        } else {
            // 未匹配到配置的区域前缀
            // 后台请求必须通过配置的 backendKey 作为 URL 首段访问
            // 不再通过 URL 中的 "admin" 或 "backend" 段来判断区域，避免安全漏洞

            // 默认：前端区域
            self::$parserServer['WELINE_AREA'] = 'frontend';
            self::$parserServer['WELINE_AREA_ROUTE'] = '';
            $uri = '/' . implode('/', $splits);
        }
        }
        $data['has_area'] = $has_area;
        $data['area'] = self::$parserServer['WELINE_AREA'];
        $data['area_route'] = self::$parserServer['WELINE_AREA_ROUTE'];
        $perfMark('area');
        
        $url = $uri . (self::parse_url($url, 'query') ? '?' . self::parse_url($url, 'query') : '');
        # URL结构：[网站前缀]/[货币前缀]/[语言前缀]/[路由]

        $data['currency'] = '';
        $data['language'] = '';
        $data['timezone'] = ($data['website'] ?? [])['timezone'] ?? 'Asia/Shanghai';
        # 匹配货币 self::$parserCurrencies 最长倒序
        foreach (\array_unique(self::$parserCurrencies) as $currency) {
            if (str_starts_with($url, '/' . $currency)) {
                $candidateUrl = $url;
                if (self::detectCurrency($candidateUrl, (string)$currency)) {
                    $url = $candidateUrl;
                    $data['currency'] = $currency;
                    break;
                }
            }
        }

        # 匹配语言 self::$parserLanguages 最长倒序
        foreach (\array_unique(self::$parserLanguages) as $language) {
            if (!State::isAllowedLanguageCode((string)$language)) {
                continue;
            }
            if (str_starts_with($url, '/' . $language)) {
                $candidateUrl = $url;
                if (self::detectLanguage($candidateUrl, (string)$language)) {
                    $url = $candidateUrl;
                    $data['language'] = $language;
                    break;
                }
            }
        }

        $quickParts = explode('/', ltrim($uri, '/'), 3);
        $quickCurrency = $quickParts[0] ?? '';
        $quickLanguage = $quickParts[1] ?? '';
        if (
            $data['currency'] === ''
            && \strlen($quickCurrency) === 3
            && \ctype_upper($quickCurrency)
            && State::isAllowedCurrencyCode($quickCurrency)
        ) {
            $candidateUrl = $url;
            if (self::detectCurrency($candidateUrl, $quickCurrency)) {
                $url = $candidateUrl;
                $data['currency'] = $quickCurrency;
                self::rememberParserCurrency($quickCurrency);
            }
        }
        if ($data['language'] === '' && $quickLanguage !== '' && State::isAllowedLanguageCode($quickLanguage)) {
            $candidateUrl = $url;
            if (self::detectLanguage($candidateUrl, $quickLanguage)) {
                $url = $candidateUrl;
                $data['language'] = $quickLanguage;
                self::rememberParserLanguage($quickLanguage);
            }
        }

        $data['all_match'] = !empty($data['currency']) && !empty($data['language']);
        if ((!$data['all_match']) && $uri and '/' !== $uri) {
            # 获取路由前缀，可能是货币码或者语言码  剩余URL结构：[货币前缀]/[语言前缀]/[路由]，没有网站
            $uri_arr = explode('/', ltrim($uri, '/'));
            if ($uri_arr) {
                # 如果还有路由
                $pre_path_1 = $uri_arr[0] ?? '';
                $pre_path_2 = $uri_arr[1] ?? '';

                $has_currency = false;
                $has_language = false;
                if ($pre_path_1) {
                    # 检查头路径$pre_path_1是否是货币
                    if (strlen($pre_path_1) === 3 && ctype_upper($pre_path_1) && State::isAllowedCurrencyCode($pre_path_1)) {
                        $has_currency = self::detectCurrency($url, $pre_path_1);
                        if ($has_currency) {
                            $data['currency'] = $pre_path_1;
                            self::rememberParserCurrency($pre_path_1);
                        }
                    }
                    if (!$has_currency && State::isAllowedLanguageCode($pre_path_1)) {
                        # 检查头路径$pre_path_1是否是语言
                        $has_language = self::detectLanguage($url, $pre_path_1);
                        if ($has_language) {
                            $data['language'] = $pre_path_1;
                            self::rememberParserLanguage($pre_path_1);
                        }
                    }
                }
                if ($pre_path_2) {
                    # 检查第二个路径是否是语言
                    if (!$has_language && State::isAllowedLanguageCode($pre_path_2)) {
                        $has_language = self::detectLanguage($url, $pre_path_2);
                        if ($has_language) {
                            $data['language'] = $pre_path_2;
                            self::rememberParserLanguage($pre_path_2);
                        }
                    }

                    # 检查第二个路径是否是货币
                    if (!$has_currency && strlen($pre_path_2) === 3 && ctype_upper($pre_path_2) && State::isAllowedCurrencyCode($pre_path_2)) {
                        $has_currency = self::detectCurrency($url, $pre_path_2);
                        if ($has_currency) {
                            $data['currency'] = $pre_path_2;
                            self::rememberParserCurrency($pre_path_2);
                        }
                    }
                }

                # 最长完全匹配
                $data['all_match'] = $has_currency && $has_language;

                self::$parserServer['REQUEST_URI'] = $uri;
                if (!$pre_path_1) {
                    self::$parserServer['REQUEST_URI'] = implode('/', $uri_arr);
                }
            }
        }
        // 优先级：Path > Query > 网站默认 / 硬默认（不读偏好 Cookie）
        $data['all_match'] = !empty($data['currency']) && !empty($data['language']);
        $perfMark('currency_language');
        if (empty($data['currency']) || empty($data['language'])) {
            $parsed_url = self::parse_url($url);
            $query_params = [];
            if (isset($parsed_url['query'])) {
                parse_str($parsed_url['query'], $query_params);
            }

            if (empty($data['currency']) && isset($query_params['currency'])) {
                $currency = strtoupper(trim((string)($query_params['currency'] ?? '')));
                if ($currency !== '' && State::isAllowedCurrencyCode($currency)) {
                    $data['currency'] = $currency;
                }
            }

            if (empty($data['language'])) {
                foreach (['locale', 'locale_code', 'lang'] as $langKey) {
                    $locale = trim((string)($query_params[$langKey] ?? ''));
                    if ($locale === '' || strtolower($locale) === 'default') {
                        continue;
                    }
                    $locale = str_replace('-', '_', $locale);
                    if (preg_match('/^[a-z]{2}_[A-Za-z]{2,8}(?:_[A-Z]{2})?$/', $locale) === 1
                        && State::isAllowedLanguageCode($locale)
                    ) {
                        $data['language'] = $locale;
                        break;
                    }
                }
            }
        }

        if (empty($data['currency'])) {
            $websiteCurrency = trim((string)(($data['website'] ?? [])['default_currency'] ?? ''));
            $data['currency'] = $websiteCurrency !== '' && State::isAllowedCurrencyCode($websiteCurrency)
                ? strtoupper($websiteCurrency)
                : 'CNY';
        }
        if (empty($data['language'])) {
            $websiteLang = trim((string)(($data['website'] ?? [])['default_language'] ?? ''));
            $data['language'] = $websiteLang !== ''
                ? str_replace('-', '_', $websiteLang)
                : 'zh_Hans_CN';
        }
        // 重写路由解码前，把已解析的网站信息写入 $_SERVER，供 seo_decode 观察者（如 RouterRewrite）getCurrentWebsiteId() 使用
        if (isset(self::$parserServer['WELINE_WEBSITE_ID'])) {
            self::updateCurrentServerVar('WELINE_WEBSITE_ID', self::$parserServer['WELINE_WEBSITE_ID']);
        }
        if (isset(self::$parserServer['WELINE_WEBSITE_CODE'])) {
            self::updateCurrentServerVar('WELINE_WEBSITE_CODE', self::$parserServer['WELINE_WEBSITE_CODE']);
        }
        $perfMark('before_decode');
        // Capture visitor-facing origin/path-lang before SEO decode mutates the
        // working URL into /pagebuilder/frontend/page/view?page_id=…
        $lockedVisitorUri = (string)(
            self::$parserServer['WELINE_ORIGIN_REQUEST_URI']
            ?? \Weline\Framework\Env\WelineEnv::server('WELINE_ORIGIN_REQUEST_URI', '')
            ?? ''
        );
        $lockedPathLang = self::currentRequestPathLanguage();
        if ($lockedPathLang === '' && $lockedVisitorUri !== '') {
            $visitorPath = (string)(\parse_url($lockedVisitorUri, \PHP_URL_PATH) ?: $lockedVisitorUri);
            $visitorSegments = \array_values(\array_filter(
                \explode('/', \trim($visitorPath, '/')),
                static fn(string $part): bool => $part !== ''
            ));
            if ($visitorSegments !== []) {
                $visitorLocalization = State::resolveLocalizationFromPathSegments(
                    \array_slice($visitorSegments, 0, 4)
                );
                $lockedPathLang = \trim((string)($visitorLocalization['language'] ?? ''));
            }
        }
        $decode_url = self::decode_url($url);
        $perfMark('decode');
        if($url !== $decode_url){
            $uri = $decode_url;
        }
        # 新增逻辑：去除区域、货币、语言前缀，得到纯路由部分
        $pure_uri = $uri;
        # 去除区域、货币、语言前缀：解析器支持任意先后顺序，逐个类型剥离一次；
        # 单项按固定顺序只能剥一层，/zh_Hans_CN/CNY/... 会把货币留在纯路由里。
        $localizationPrefixes = \array_values(\array_filter([
            (string)($data['area_route'] ?? ''),
            (string)($data['currency'] ?? ''),
            (string)($data['language'] ?? ''),
        ], static fn(string $segment): bool => $segment !== ''));
        $pure_uri = \ltrim($pure_uri, '/');
        $prefixStripped = true;
        while ($prefixStripped && $localizationPrefixes !== []) {
            $prefixStripped = false;
            foreach ($localizationPrefixes as $index => $segment) {
                if ($pure_uri === $segment || \str_starts_with($pure_uri, $segment . '/')) {
                    $pure_uri = \ltrim(\substr($pure_uri, \strlen($segment)), '/');
                    unset($localizationPrefixes[$index]);
                    $prefixStripped = true;
                    break;
                }
            }
        }
        $data['uri'] = $pure_uri;
        # 新增逻辑结束

        // After decode, $uri is often the internal controller path. Never promote
        // that into ORIGIN — keep the pre-decode visitor path (/en_US/about).
        $originCandidate = $lockedVisitorUri !== '' ? $lockedVisitorUri : (string)$uri;
        if (\str_contains(\strtolower($originCandidate), 'pagebuilder/frontend/page')) {
            $originCandidate = $lockedVisitorUri !== '' ? $lockedVisitorUri : '/';
        }
        if ($originCandidate === '' || \str_contains(\strtolower($originCandidate), 'pagebuilder/frontend/page')) {
            // Last resort: keep non-internal pure pretty path if decode somehow
            // left a public handle (about) without the controller prefix.
            $prettyFallback = '/' . \ltrim((string)$pure_uri, '/');
            if ($prettyFallback !== '/'
                && !\str_contains(\strtolower($prettyFallback), 'pagebuilder/frontend/page')
            ) {
                $originCandidate = $prettyFallback;
            }
        }
        self::$parserServer['ORIGIN_REQUEST_URI'] = $originCandidate;
        self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] = $originCandidate;
        if ($lockedPathLang !== '') {
            self::rememberPathLanguage($lockedPathLang);
        } elseif ($originCandidate !== '') {
            self::lockVisitorFacingRequestUri($originCandidate);
        }
        // 统一使用 pure_uri（已移除区域、货币、语言前缀的纯路由）
        // 后台区域通过 WELINE_AREA=backend 识别，不需要在 REQUEST_URI 中保留 admin/ 前缀
        self::$parserServer['REQUEST_URI'] = '/' . ltrim($pure_uri, '/');
        // 关键修复：用 URL 解析出的语言/货币更新 $parserServer
        // 初始化时 $parserServer 从 Cookie 获取默认值，但 URL 路径中的语言/货币优先级更高
        // 如果不更新，WelineEnv::getLang() 读取 $_SERVER 时会得到 Cookie 值而非 URL 值
        if (!empty($data['language'])) {
            self::$parserServer['WELINE_USER_LANG'] = $data['language'];
            // Do NOT rememberPathLanguage here: $data['language'] may be a
            // Cookie/default fallback (see above), not a URL path segment.
            // Path locale is written only inside detectLanguage() /
            // lockVisitorFacingRequestUri() → RequestContext.
        }
        if (!empty($data['currency'])) {
            self::$parserServer['WELINE_USER_CURRENCY'] = $data['currency'];
        }
        if ($isCurrentRequestParse) {
            self::syncParserServerToCurrentContext();
        }
        $perfMark('sync_context');
        $data['server'] = self::$parserServer;
        
        # 解析缓存（必须在更新 $parserServer 后缓存，确保 server 字段包含正确的语言/货币）
        if ($data['all_match']) {
            $match_url = $data['website_url'] . ($has_area ? $area : '') . '/' . $data['currency'] . '/' . $data['language'];
            self::storeCappedArrayItem(self::$parserMatchs, $match_url, $data, self::REQUEST_PARSER_MATCHS_MAX_ITEMS);
        }
        $perfMark('done');
        $data['_perf'] = $perfMarks;
        self::storeCappedArrayItem(self::$parserCache, $parserCacheKey, $data, self::REQUEST_PARSER_CACHE_MAX_ITEMS);
        if ($key) {
            return $data[$key] ?? '';
        }

        return $data;
        } finally {
            if ($foreignParserServerBackup !== null) {
                self::$parserServer = $foreignParserServerBackup;
            }
            $parserFlagState->isCurrentRequestParse = $prevIsCurrentRequestParse;
            self::leaveFiberScratchWindow($parserScratchBackup);
        }
    }

    static private array $decode_urls = [];
    static private array $processDecodeUrls = [];
    static private array $processDecodeUrlExpiresAt = [];

    /**
     * 判定字符串是否为合法 UTF-8（空串视为合法）。
     * 用于请求 URI / 重写路径在落库查询前的 fail-closed 校验。
     */
    public static function isValidUtf8Text(string $value): bool
    {
        return $value === '' || \preg_match('//u', $value) === 1;
    }

    /**
     * Split request-target / absolute URL into path + raw query without PHP parse_url.
     *
     * PHP's parse_url() corrupts bare UTF-8 query bytes into invalid sequences
     * (e.g. `/search?q=四川` → invalid UTF-8), which then fail-closes as HTTP 400.
     *
     * @return array{path:string,raw_query:string}|array{error:string}
     */
    public static function splitRequestTargetPathQuery(string $target): array
    {
        if ($target === '' || $target === '*') {
            return ['error' => 'invalid_target'];
        }

        if (\str_starts_with($target, '/')) {
            $qPos = \strpos($target, '?');
            if ($qPos === false) {
                return ['path' => $target, 'raw_query' => ''];
            }

            return [
                'path' => \substr($target, 0, $qPos),
                'raw_query' => \substr($target, $qPos + 1),
            ];
        }

        // absolute-form: scheme://authority[/path][?query]
        if (\preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#D', $target) !== 1) {
            return ['error' => 'invalid_target'];
        }
        $schemeSep = \strpos($target, '://');
        if ($schemeSep === false) {
            return ['error' => 'invalid_target'];
        }
        $authStart = $schemeSep + 3;
        if ($authStart >= \strlen($target)) {
            return ['error' => 'invalid_target'];
        }
        $authEnd = \strlen($target);
        foreach (['/', '?', '#'] as $marker) {
            $pos = \strpos($target, $marker, $authStart);
            if ($pos !== false && $pos < $authEnd) {
                $authEnd = $pos;
            }
        }
        if ($authEnd <= $authStart) {
            return ['error' => 'invalid_target'];
        }
        $rest = \substr($target, $authEnd);
        if ($rest === '' || \str_starts_with($rest, '?') || \str_starts_with($rest, '#')) {
            $rawQuery = '';
            if (\str_starts_with($rest, '?')) {
                $hashPos = \strpos($rest, '#');
                $rawQuery = $hashPos === false
                    ? \substr($rest, 1)
                    : \substr($rest, 1, $hashPos - 1);
            }

            return ['path' => '/', 'raw_query' => $rawQuery];
        }
        $hashPos = \strpos($rest, '#');
        if ($hashPos !== false) {
            $rest = \substr($rest, 0, $hashPos);
        }
        $qPos = \strpos($rest, '?');
        if ($qPos === false) {
            return ['path' => $rest, 'raw_query' => ''];
        }

        return [
            'path' => \substr($rest, 0, $qPos),
            'raw_query' => \substr($rest, $qPos + 1),
        ];
    }

    /**
     * 保守注入探针检测（高置信模式）。
     * 与 Server AttackDetector 默认规则对齐的子集，供 FPM/Url::parser 使用；
     * 不包含单独匹配 `|`/`;` 等易误伤店面 query 的规则。
     */
    /**
     * Dispatch Weline_Framework_Url::normalize_visitor_uri so owning modules
     * (Theme /~preview/{token}/…) can peel routing mounts while keeping origin.
     *
     * Site probing / start-page root detection MUST use routing_uri; visitor
     * identity / cache keys keep origin_uri.
     *
     * @return array{routing_uri: string, origin_uri: string}
     */
    public static function normalizeVisitorUri(string $uri): array
    {
        $uri = \trim($uri);
        if ($uri === '') {
            $uri = '/';
        }
        if ($uri[0] !== '/') {
            $uri = '/' . $uri;
        }

        try {
            $payload = new DataObject([
                'uri' => $uri,
                'routing_uri' => $uri,
                'origin_uri' => $uri,
            ]);
            w_obj(EventsManager::class)
                ->dispatch('Weline_Framework_Url::normalize_visitor_uri', $payload);
            $routing = \trim((string)$payload->getData('routing_uri'));
            $origin = \trim((string)$payload->getData('origin_uri'));
            if ($routing === '') {
                $routing = $uri;
            }
            if ($routing[0] !== '/') {
                $routing = '/' . $routing;
            }
            if ($origin === '') {
                $origin = $uri;
            }
            if ($origin[0] !== '/') {
                $origin = '/' . $origin;
            }

            return [
                'routing_uri' => $routing,
                'origin_uri' => $origin,
            ];
        } catch (\Throwable) {
            return [
                'routing_uri' => $uri,
                'origin_uri' => $uri,
            ];
        }
    }

    /**
     * Rebuild an absolute storefront URL after normalizeVisitorUri peels mounts.
     * Scheme/host/port stay; path/query/fragment become the routing remainder.
     */
    public static function applyVisitorUriNormalizeToUrl(string $requestUrl): string
    {
        $requestUrl = \trim($requestUrl);
        if ($requestUrl === '') {
            return $requestUrl;
        }

        $parsed = \parse_url($requestUrl);
        if (!\is_array($parsed)) {
            $normalized = self::normalizeVisitorUri($requestUrl);

            return $normalized['routing_uri'];
        }

        $path = (string)($parsed['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';
        $fragment = isset($parsed['fragment']) && $parsed['fragment'] !== '' ? '#' . $parsed['fragment'] : '';
        $uri = $path . $query . $fragment;
        $normalized = self::normalizeVisitorUri($uri);
        $routing = $normalized['routing_uri'];
        if ($routing === $uri) {
            return $requestUrl;
        }

        $scheme = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
        $host = (string)($parsed['host'] ?? '');
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $user = (string)($parsed['user'] ?? '');
        $pass = isset($parsed['pass']) ? ':' . $parsed['pass'] : '';
        $auth = $user !== '' ? $user . $pass . '@' : '';
        if ($host === '') {
            return $routing;
        }

        return $scheme . $auth . $host . $port . $routing;
    }

    public static function looksLikeInjectionProbe(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        // 对 wire 与至多两次百分号解码后的文本都检查，堵住双重编码。
        $candidates = [$value];
        $once = \rawurldecode($value);
        if ($once !== $value) {
            $candidates[] = $once;
        }
        $twice = \rawurldecode($once);
        if ($twice !== $once) {
            $candidates[] = $twice;
        }

        $patterns = [
            '/(\bunion\b.*\bselect\b|\bor\b\s+\d+=\d+|\band\b\s+\d+=\d+|\'.*--)/i',
            '/(\'|%27)\s*or\s*(\'|%27)\d+(\'|%27)\s*=\s*(\'|%27)\d+/i',
            '/(\binformation_schema\b|\bsleep\s*\(|\bbenchmark\s*\(|\bload_file\s*\(|\binto\s+outfile\b|\binto\s+dumpfile\b)/i',
            '/<script[^>]*>|javascript:|\bon\w+\s*=/i',
            '/(<iframe\b|<svg\b[^>]*onload\b|vbscript:|expression\s*\()/i',
            '/\.\.\/|\.\.\\\\/',
            '/(?:;|\||`|\$\()\s*(?:cat|ls|id|whoami|wget|curl|bash|sh|cmd|powershell)\b/i',
            '/php:\/\/|data:\/\/|expect:\/\/|phar:\/\//i',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate === '' || !self::isValidUtf8Text($candidate)) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (@\preg_match($pattern, $candidate) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 当前请求是否携带有效通行章（FPC 打穿章）。
     * fail-closed：读密钥/解析异常一律视为未带章。
     */
    private static function hasPiercePass(): bool
    {
        try {
            return FpcPierceStamp::isValidCurrentRequest();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Strip leading currency/locale path segments for SEO rewrite lookup.
     *
     * Does not mutate visitor ORIGIN; returns remaining public pretty path
     * (no leading slash) plus any detected path locale/currency.
     *
     * @return array{path:string,currency:string,language:string}
     */
    public static function stripStorefrontLocalizationFromPath(string $path): array
    {
        $normalized = \ltrim((string)(\parse_url($path, \PHP_URL_PATH) ?: $path), '/');
        $normalized = \ltrim(\strtok($normalized, '?') ?: $normalized, '/');
        if ($normalized === '') {
            return ['path' => '', 'currency' => '', 'language' => ''];
        }

        $segments = \array_values(\array_filter(
            \explode('/', $normalized),
            static fn(string $segment): bool => $segment !== ''
        ));
        if ($segments === []) {
            return ['path' => '', 'currency' => '', 'language' => ''];
        }

        $localization = State::resolveLocalizationFromPathSegments(\array_slice($segments, 0, 4));
        $currency = \strtoupper(\trim((string)($localization['currency'] ?? '')));
        $language = \trim((string)($localization['language'] ?? ''));
        // 任意先后顺序都要归一：/USD/en_US 与 /en_US/USD 的 lookup path
        // 必须同为剩余路由，否则 SEO decode 缓存会跨 URL 串味。
        $pending = [
            'currency' => $currency !== '',
            'language' => $language !== '',
        ];
        $stripped = true;
        while ($stripped && ($pending['currency'] || $pending['language'])) {
            $stripped = false;
            if ($pending['currency'] && isset($segments[0])
                && \strtoupper((string)$segments[0]) === $currency
            ) {
                \array_shift($segments);
                $pending['currency'] = false;
                $stripped = true;
                continue;
            }
            if ($pending['language'] && isset($segments[0])
                && \strcasecmp((string)$segments[0], $language) === 0
            ) {
                \array_shift($segments);
                $pending['language'] = false;
                $stripped = true;
            }
        }

        return [
            'path' => \implode('/', $segments),
            'currency' => $currency,
            'language' => $language,
        ];
    }

    public static function decode_url(string $url): string
    {
        $scopedParserServer = self::scopedParserServer();
        $websiteId = (string)(self::currentServer()['WELINE_WEBSITE_ID'] ?? $scopedParserServer['WELINE_WEBSITE_ID'] ?? '');
        // Request + process L1 share lookup-path identity (not raw URL / lang).
        $decodeCacheKey = self::buildUrlProcessDecodeCacheKey($url, $websiteId);
        if (isset(self::$decode_urls[$decodeCacheKey])) {
            ProcessBagMetrics::hit('url.decode_request');
            return self::$decode_urls[$decodeCacheKey];
        }
        ProcessBagMetrics::miss('url.decode_request');
        # decode seo url
        if (Env::get('seo')) {
            $processCacheKey = $decodeCacheKey;
            $expiresAt = self::$processDecodeUrlExpiresAt[$processCacheKey] ?? 0;
            if ($expiresAt >= \time() && \array_key_exists($processCacheKey, self::$processDecodeUrls)) {
                ProcessBagMetrics::hit('url.decode_process');
                $cachedUrl = (string)self::$processDecodeUrls[$processCacheKey];
                self::$decode_urls[$decodeCacheKey] = $cachedUrl;
                // Alias decoded form → self so applyParsedUrl re-entry hits L1.
                $decodedIdentityKey = self::buildUrlProcessDecodeCacheKey($cachedUrl, $websiteId);
                if ($decodedIdentityKey !== $decodeCacheKey) {
                    self::$decode_urls[$decodedIdentityKey] = $cachedUrl;
                }
                return $cachedUrl;
            }
            unset(self::$processDecodeUrls[$processCacheKey], self::$processDecodeUrlExpiresAt[$processCacheKey]);
            ProcessBagMetrics::miss('url.decode_process');

            /**@var EventsManager $event */
            $event = ObjectManager::getInstance(EventsManager::class);
            $origin_url = $url;
            $identity = self::seoDecodeLookupIdentity($origin_url, $websiteId);
            $pathOnly = (string)(\parse_url($origin_url, \PHP_URL_PATH) ?: $origin_url);
            $stripped = self::stripStorefrontLocalizationFromPath($pathOnly);
            if ($stripped['language'] !== '') {
                self::rememberPathLanguage($stripped['language']);
            }
            // Structured payload: observers rewrite `url`; lookup_path is already
            // locale-stripped so RouterRewrite does not re-parse currency/language.
            $payload = [
                'url' => $url,
                'lookup_path' => $identity['lookup_path'] !== ''
                    ? $identity['lookup_path']
                    : $stripped['path'],
                'website_id' => (int)$websiteId,
            ];
            $event->dispatch('Weline_Framework_Url::seo_decode', $payload);
            $decoded = $payload['url'] ?? $origin_url;
            $url = \is_scalar($decoded) ? (string)$decoded : $origin_url;

            // Identity key for origin (pretty / absolute / locale-prefixed alike).
            self::$decode_urls[$decodeCacheKey] = $url;
            // Alias decoded controller path → self to avoid second seo_decode.
            if ($url !== $origin_url) {
                $decodedIdentityKey = self::buildUrlProcessDecodeCacheKey($url, $websiteId);
                self::$decode_urls[$decodedIdentityKey] = $url;
            }
            if (\count(self::$processDecodeUrls) >= self::PROCESS_DECODE_CACHE_MAX_ITEMS) {
                $oldest = \array_key_first(self::$processDecodeUrls);
                if ($oldest !== null) {
                    unset(self::$processDecodeUrls[$oldest], self::$processDecodeUrlExpiresAt[$oldest]);
                    ProcessBagMetrics::evict('url.decode_process');
                }
            }
            self::$processDecodeUrls[$processCacheKey] = $url;
            self::$processDecodeUrlExpiresAt[$processCacheKey] = \time() + self::PROCESS_DECODE_CACHE_TTL;
            ProcessBagMetrics::setSize('url.decode_process', \count(self::$processDecodeUrls));
            return $url;
        }
        return $url;
    }

    /**
     * Clear process-scoped SEO decode L1 (cross-request TTL bag).
     *
     * Used when url_rewrite rows change so WLS workers do not keep serving
     * stale decode_url results for up to PROCESS_DECODE_CACHE_TTL seconds.
     * Does not clear per-request {@see self::$decode_urls}; request bags stay
     * owned by {@see resetParserRequestCaches()} / Fiber scratch reset.
     */
    public static function clearProcessDecodeCache(): void
    {
        self::resetProcessDecodeBag();
    }

    /**
     * 进程级 SEO decode 袋的唯一重置点。
     */
    private static function resetProcessDecodeBag(): void
    {
        self::$processDecodeUrls = [];
        self::$processDecodeUrlExpiresAt = [];
        ProcessBagMetrics::setSize('url.decode_process', 0);
    }

    /**
     * P10：进程级解析袋的唯一重置点（存储见父类 UrlProcessParserBags，不改算法）。
     * 站点 / 语种 / 币种 / 已知码 / 元数据 / SEO decode 一次清空；
     * 新增进程袋必须加到这里，避免「清一个忘一个」。
     */
    private static function resetProcessParserBags(): void
    {
        self::$parserSites = [];
        self::$parserCurrencies = [];
        self::$parserLanguages = [];
        self::$knownParserCurrencyCodes = [];
        self::$knownParserLanguageCodes = [];
        self::$parserValidationMetadataLoaded = false;
        self::$parserSiteMatchUrlCache = [];
        self::$parserSitesVersion = '';
        self::resetProcessDecodeBag();
    }
    
    /**
     * Same-request Fiber resume soft projection (ONLY for {@see WlsFiberContext::restore}).
     *
     * Drops host-sensitive parserServer / decode / reentrancy flag, keeps this Fiber's
     * match/cache/url/split/siteMatchs, and projects them onto process statics so
     * post-restore readers do not see a peer Fiber's leftovers.
     *
     * NEVER call from new-request enter (`wlsFiberRequestContextEnter` / Event enter) —
     * those MUST use {@see resetParserRequestCaches()} or cross-request cache leaks.
     */
    public static function projectWlsFiberParserScratchAfterRestore(): void
    {
        $state = self::parserState();
        $state->clearRequestScratch(false);

        self::$parserServer = [];
        self::$decode_urls = [];
        self::$parsingInProgress = false;
        self::$parserMatchs = $state->parserMatchs;
        self::$parserCache = $state->parserCache;
        self::$parserUrlCache = $state->parserUrlCache;
        self::$splitUrlCache = $state->splitUrlCache;
        self::$parserSiteMatchs = $state->parserSiteMatchs;
    }

    /**
     * Drop the parser state owned by an explicit Fiber at request teardown.
     */
    public static function clearForFiber(\Fiber $fiber): void
    {
        if (self::$fiberParserStates !== null && isset(self::$fiberParserStates[$fiber])) {
            unset(self::$fiberParserStates[$fiber]);
        }
    }

    /**
     * @deprecated Use {@see projectWlsFiberParserScratchAfterRestore()} after Fiber restore,
     *             or {@see resetParserRequestCaches()} on new-request enter. Kept as soft
     *             alias so restore-oriented callers stay correct; enter sites must not use this.
     */
    public static function resetWlsFiberInterleavedParserScratch(): void
    {
        self::projectWlsFiberParserScratchAfterRestore();
    }

    /**
     * Hard-clear all request-scoped parser bags for the current Fiber/request.
     *
     * Call sites: WLS new-request enter (`wlsFiberRequestContextEnter` / Event enter),
     * and {@see \Weline\Server\Runtime\WlsRuntime} request pipeline entry.
     * Does not clear process warm bags (parserSites / Languages / Currencies / processDecode).
     */
    public static function resetParserRequestCaches(): void
    {
        $state = self::parserState();
        $state->clearRequestScratch(true);
        self::publishEmptyParserRequestStatics();
    }

    public static function resetWebsiteParserSites(): void
    {
        self::resetProcessParserBags();
        self::$parserSiteMatchs = [];
        self::$parserMatchs = [];
        self::$parserCache = [];
        self::$parserUrlCache = [];
        self::$splitUrlCache = [];
        self::clearAllFiberParserRequestScratch();
    }

    public static function bumpWebsiteParserSitesVersion(?string $version = null): string
    {
        $version = $version !== null && $version !== '' ? $version : (string)\microtime(true);

        try {
            $cache = w_cache('website_detect');
            // DetectWebsite publishes registry arrays in this explicit namespace.
            // Invalidate that owner namespace as well as the version-key pool.
            if ($cache instanceof \Weline\Framework\Cache\Contract\NamespaceScopedCachePoolInterface) {
                $cache->withNamespace('global/websites-registry')->clear();
            }
            $cache->clear();
            $cache->set(self::PARSER_SITES_VERSION_CACHE_KEY, $version, 86400);
        } catch (\Throwable) {
        }
        // The version file lives below the website_detect cache directory.
        // Persist it after clearing that pool, otherwise clear() removes the
        // cross-process signal before a WLS worker can observe the commit.
        self::writeParserSitesVersionFile($version);

        self::resetWebsiteParserSites();
        self::$parserSitesVersion = $version;

        return $version;
    }

    /**
     * Return the latest cross-process Website parser version.
     *
     * Website observers use this signal to invalidate their own WLS
     * process-local lookup caches in lockstep with the URL parser.
     */
    public static function websiteParserSitesVersion(): string
    {
        self::ensureParserSitesFresh();

        return self::$parserSitesVersion;
    }

    /**
     * @return array<string, string>
     */
    private static function parserSiteMatchUrls(string $currentScheme, string $requestPort): array
    {
        $siteKeys = \array_keys(self::$parserSites);
        $cacheKey = $currentScheme . '|' . $requestPort . '|' . self::$parserSitesVersion . '|' . \sha1(\implode("\n", $siteKeys));
        if (isset(self::$parserSiteMatchUrlCache[$cacheKey])) {
            return self::$parserSiteMatchUrlCache[$cacheKey];
        }

        $urls = [];
        foreach ($siteKeys as $siteUrl) {
            $siteUrlForMatch = self::replaceUrlScheme((string)$siteUrl, $currentScheme);
            $siteParsed = \parse_url($siteUrlForMatch);
            // 匹配口可叠公开非默认口；禁止把 Worker 监听口叠进 match URL。
            $listenPort = self::workerListenPortString();
            if (!isset($siteParsed['port']) && $requestPort !== ''
                && ($listenPort === '' || $requestPort !== $listenPort)
                && !((int)$requestPort >= 9000 && (int)$requestPort <= 9999)
            ) {
                $siteUrlForMatch = ($siteParsed['scheme'] ?? $currentScheme) . '://'
                    . ($siteParsed['host'] ?? 'localhost')
                    . ':' . $requestPort
                    . ($siteParsed['path'] ?? '');
            }
            $urls[(string)$siteUrl] = $siteUrlForMatch;
        }

        // 同 host 下 path 挂载站必须优先于整域站：否则 https://host/aisite/... 会被
        // https://host 的 str_starts_with 抢先命中，后续站内路由无法先剥挂载路径。
        \uasort($urls, static function (string $left, string $right): int {
            $leftPath = (string)(\parse_url($left, PHP_URL_PATH) ?: '');
            $rightPath = (string)(\parse_url($right, PHP_URL_PATH) ?: '');
            $byLen = \strlen(\rtrim($rightPath, '/')) <=> \strlen(\rtrim($leftPath, '/'));
            if ($byLen !== 0) {
                return $byLen;
            }

            return \strlen($right) <=> \strlen($left);
        });

        if (\count(self::$parserSiteMatchUrlCache) > 16) {
            self::$parserSiteMatchUrlCache = \array_slice(self::$parserSiteMatchUrlCache, -8, null, true);
        }
        self::$parserSiteMatchUrlCache[$cacheKey] = $urls;

        return $urls;
    }

    /**
     * 先排除网站挂载 base（含 sub_path），再交给后续站内路由处理。
     * 要求路径段边界：/shop 不匹配 /shopper。
     *
     * @return array{matched:bool, remainder:string}
     */
    private static function tryConsumeWebsiteBaseUrl(string $url, string $siteUrlForMatch): array
    {
        if ($siteUrlForMatch === '' || !\str_starts_with($url, $siteUrlForMatch)) {
            return ['matched' => false, 'remainder' => $url];
        }

        $remainder = (string)\substr($url, \strlen($siteUrlForMatch));
        if ($remainder !== '' && $remainder[0] !== '/' && $remainder[0] !== '?') {
            return ['matched' => false, 'remainder' => $url];
        }
        // Exact mount hit with directory slash (/~site/grocery/) ≡ empty remainder.
        // Leaving "/" forces the long parser path, peels REQUEST_URI to "/", and
        // DetectWebsite scope-install then rebinds the project Host to default.
        if ($remainder === '/') {
            $remainder = '';
        }

        return ['matched' => true, 'remainder' => $remainder];
    }

    /**
     * Document-root-relative form for com URL bake / &lt;base href&gt;.
     *
     * Keeps path + query + fragment; strips scheme/host/port so compiled templates
     * and document base follow the live request Host (FPC-safe, deploy-safe).
     *
     * Examples: https://a.test/x?y=1 → /x?y=1 ; /mount/a → /mount/a ; //h/p → /p
     */
    public static function toDocumentRootRelative(string $url): string
    {
        $url = \trim($url);
        if ($url === '') {
            return '/';
        }

        // Already root-relative (not protocol-relative //host/…).
        if ($url[0] === '/' && ($url[1] ?? '') !== '/') {
            return $url;
        }

        if (\str_starts_with($url, '//')) {
            $parsed = \parse_url('https:' . $url);
        } elseif (\preg_match('#^https?:#i', $url) === 1) {
            $parsed = \parse_url($url);
        } else {
            // Path-relative / opaque tokens — leave unchanged.
            return $url;
        }

        if (!\is_array($parsed)) {
            return $url;
        }

        $path = (string)($parsed['path'] ?? '');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parsed['query']) && $parsed['query'] !== '' ? ('?' . $parsed['query']) : '';
        $fragment = isset($parsed['fragment']) && $parsed['fragment'] !== '' ? ('#' . $parsed['fragment']) : '';

        return $path . $query . $fragment;
    }

    /**
     * 出站相对 path：剥掉当前站点挂载前缀，避免 getBaseHost()（已含 mount）再拼一次。
     * 例：website_url=…/aisite_accept_ok 且 path=/aisite_accept_ok/about → /about
     */
    public static function peelWebsiteMountPathFromRelativePath(string $path): string
    {
        $path = \trim($path);
        if ($path === '') {
            return '';
        }

        // 绝对链接不处理
        if (\preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1) {
            return $path;
        }

        $query = \str_contains($path, '?') ? ('?' . \explode('?', $path, 2)[1]) : '';
        $pathOnly = \explode('?', $path, 2)[0];
        if ($pathOnly === '' || $pathOnly[0] !== '/') {
            $pathOnly = '/' . \ltrim($pathOnly, '/');
        }

        $mount = self::resolveCurrentWebsiteMountPath();
        if ($mount === '') {
            return $pathOnly . $query;
        }

        $normalized = '/' . \trim(\str_replace('\\', '/', $pathOnly), '/');
        if ($normalized === '/') {
            return '/' . \ltrim($query, '/');
        }

        $mountLower = \strtolower($mount);
        $pathLower = \strtolower($normalized);
        if ($pathLower === $mountLower) {
            return '/' . \ltrim($query, '/');
        }
        if (\str_starts_with($pathLower, $mountLower . '/')) {
            $remainder = (string)\substr($normalized, \strlen($mount));
            if ($remainder === '') {
                $remainder = '/';
            }
            if ($remainder[0] !== '/') {
                $remainder = '/' . $remainder;
            }
            return $remainder . $query;
        }

        return $normalized . $query;
    }

    /**
     * 当前请求站点挂载 path（/aisite_accept_ok），整域站返回空。
     */
    public static function resolveCurrentWebsiteMountPath(): string
    {
        $websiteUrl = '';
        try {
            $websiteUrl = (string)(\w_env('website_url', '') ?: (\w_env('website.url', '') ?: ''));
        } catch (\Throwable) {
            $websiteUrl = '';
        }
        if ($websiteUrl === '') {
            try {
                $websiteUrl = (string)(\Weline\Framework\Env\WelineEnv::server('WELINE_WEBSITE_URL', '') ?? '');
            } catch (\Throwable) {
                $websiteUrl = '';
            }
        }
        if ($websiteUrl === '') {
            return '';
        }

        $path = (string)(\parse_url($websiteUrl, \PHP_URL_PATH) ?: '');
        $path = '/' . \trim(\str_replace('\\', '/', $path), '/');
        return $path === '/' ? '' : \rtrim($path, '/');
    }

    private static function replaceUrlScheme(string $url, string $scheme): string
    {
        if (\str_starts_with($url, 'http://')) {
            return $scheme . '://' . \substr($url, 7);
        }
        if (\str_starts_with($url, 'https://')) {
            return $scheme . '://' . \substr($url, 8);
        }

        return $url;
    }

    private static function ensureParserSitesFresh(): void
    {
        $now = \microtime(true);
        if (
            self::$parserSitesVersionCheckedAt > 0
            && ($now - self::$parserSitesVersionCheckedAt) < self::PARSER_SITES_VERSION_CHECK_INTERVAL_SECONDS
        ) {
            return;
        }
        self::$parserSitesVersionCheckedAt = $now;

        $version = self::readParserSitesVersionFile();
        if ($version === '' && empty(self::$parserSites)) {
            $version = self::readParserSitesVersionFromSharedCache($now);
        }

        if ($version === '') {
            return;
        }

        if (self::$parserSitesVersion !== '' && self::$parserSitesVersion !== $version) {
            self::resetWebsiteParserSites();
        }

        self::$parserSitesVersion = $version;
    }

    private static function readParserSitesVersionFile(): string
    {
        $path = self::parserSitesVersionFilePath();
        if ($path === '' || !\is_file($path)) {
            return '';
        }

        $version = @\file_get_contents($path);
        return \is_string($version) ? \trim($version) : '';
    }

    private static function writeParserSitesVersionFile(string $version): void
    {
        $path = self::parserSitesVersionFilePath();
        if ($path === '') {
            return;
        }

        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }

        @\file_put_contents($path, $version, \LOCK_EX);
    }

    private static function parserSitesVersionFilePath(): string
    {
        if (!\defined('BP')) {
            return '';
        }

        return \rtrim((string)BP, "\\/") . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, self::PARSER_SITES_VERSION_FILE);
    }

    private static function readParserSitesVersionFromSharedCache(float $now): string
    {
        static $lastRemoteCheckAt = 0.0;

        if (
            $lastRemoteCheckAt > 0
            && ($now - $lastRemoteCheckAt) < self::PARSER_SITES_REMOTE_VERSION_CHECK_INTERVAL_SECONDS
        ) {
            return '';
        }
        $lastRemoteCheckAt = $now;

        try {
            $cached = w_cache('website_detect')->get(self::PARSER_SITES_VERSION_CACHE_KEY);
            return \is_scalar($cached) ? (string)$cached : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Resolve the current absolute request against the domain table when the
     * process-level site list is stale. This keeps published local domains from
     * falling through to the default website until cache TTL/reload catches up.
     *
     * @return array<string, mixed>|null
     */
    private static function detectWebsiteForAbsoluteUrl(string $url): ?array
    {
        if ($url === '' || !\str_contains($url, '://')) {
            return null;
        }

        try {
            $detectWebsiteData = new DataObject(['url' => $url]);
            $eventManager = w_obj(EventsManager::class);
            $eventManager->dispatch('Weline_Framework_Url::detect_website', $detectWebsiteData);
            if (!$detectWebsiteData->hasData('website_id')) {
                return null;
            }
            $websiteId = (int)$detectWebsiteData->getData('website_id');
            if ($websiteId < 0) {
                return null;
            }

            $websiteUrl = (string)($detectWebsiteData->getData('website_url') ?? '');
            if ($websiteUrl === '') {
                $parsed = self::parse_url($url);
                if (!\is_array($parsed)) {
                    return null;
                }
                $scheme = (string)($parsed['scheme'] ?? self::getCurrentScheme());
                $host = (string)($parsed['host'] ?? '');
                if ($host === '') {
                    return null;
                }
                $port = isset($parsed['port']) && !\in_array((string)$parsed['port'], ['80', '443'], true)
                    ? ':' . (string)$parsed['port']
                    : '';
                $websiteUrl = $scheme . '://' . $host . $port;
            }

            return [
                'website_id' => $websiteId,
                'name' => (string)($detectWebsiteData->getData('name') ?? ''),
                'code' => (string)($detectWebsiteData->getData('code') ?? ''),
                'url' => $websiteUrl,
                'default_currency' => (string)($detectWebsiteData->getData('default_currency') ?: self::getFrameworkDefaultCurrency()),
                'default_language' => (string)($detectWebsiteData->getData('default_language') ?: self::getFrameworkDefaultLanguage()),
                'default_timezone' => (string)($detectWebsiteData->getData('default_timezone') ?: \date_default_timezone_get()),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Worker start-up warm-up for the parser site map.
     *
     * Url::parser() keeps the site catalogue in a process static and populates it
     * from the `Weline_Framework_Url::detect_website` event. Without this call the
     * first parse of each Worker pays that population inline (measured ~4.7 ms of
     * extra `fallback_site` work on the first request, ~0 afterwards). Called by
     * the Worker preload phase, never on the request path.
     */
    public static function warmParserSites(): void
    {
        self::ensureParserSitesLoaded();
    }

    private static function ensureParserSitesLoaded(): void
    {
        if (!empty(self::$parserSites)) {
            return;
        }

        self::$parsingInProgress = true;
        try {
            $detectWebsiteStart = \microtime(true);
            $detect_website_data = new DataObject([
                'sites' => [],
                'site_sample' => [
                    "website_id" => 0,
                    "name" => "榛樿缃戠珯",
                    "code" => "default",
                    "url" => "http://127.0.0.1:9981/default",
                    "default_currency" => "CNY",
                    "default_language" => "zh_Hans_CN",
                    "default_timezone" => "Asia/Shanghai",
                ],
                'get_sites' => true
            ]);
            $eventManager = w_obj(EventsManager::class);
            $eventManager->dispatch('Weline_Framework_Url::detect_website', $detect_website_data);
            $detectWebsiteEnd = \microtime(true);
            $detectWebsiteDuration = \round(($detectWebsiteEnd - $detectWebsiteStart) * 1000, 2);
            if ($detectWebsiteDuration > 100) {
                w_log_warning('[WLS Performance] detect_website event took ' . $detectWebsiteDuration . 'ms');
            }
            $sites = $detect_website_data->getData('sites');
            self::publishParserSites(\is_array($sites) ? $sites : []);
        } finally {
            self::$parsingInProgress = false;
        }
    }

    /**
     * Atomically replace parserSites. Concurrent WLS fibers must never observe a
     * partially filled map (that made bare-host sites win before path mounts
     * were published).
     *
     * @param array<int, array<string, mixed>> $sites
     */
    private static function publishParserSites(array $sites): void
    {
        $tmp = [];
        foreach ($sites as $site) {
            if (!\is_array($site)) {
                continue;
            }
            $siteUrl = (string)($site['url'] ?? '');
            if ($siteUrl === '') {
                continue;
            }
            $tmp[\strlen($siteUrl)][] = $site;
        }
        \krsort($tmp);
        $map = [];
        foreach ($tmp as $sitesAtLength) {
            foreach ((array)$sitesAtLength as $site) {
                $map[(string)$site['url']] = $site;
            }
        }
        self::$parserSites = $map;
        self::$parserSiteMatchUrlCache = [];
    }

    /**
     * Choose the longest matching website mount for $url among all published sites.
     *
     * @return array{site_url:string,site_url_for_match:string,site:array<string,mixed>,remainder:string}|null
     */
    private static function selectLongestWebsiteBaseMatch(
        string $url,
        string $requestScheme,
        string $requestPort,
    ): ?array {
        $best = null;
        $bestPathLen = -1;
        $bestUrlLen = -1;
        foreach (self::parserSiteMatchUrls($requestScheme, $requestPort) as $siteUrl => $siteUrlForMatch) {
            $site = self::$parserSites[$siteUrl] ?? null;
            if (!\is_array($site)) {
                continue;
            }
            $consumed = self::tryConsumeWebsiteBaseUrl($url, $siteUrlForMatch);
            if (!$consumed['matched']) {
                continue;
            }
            $path = (string)(\parse_url($siteUrlForMatch, \PHP_URL_PATH) ?: '');
            $pathLen = \strlen(\rtrim($path, '/'));
            $urlLen = \strlen($siteUrlForMatch);
            if ($pathLen < $bestPathLen) {
                continue;
            }
            if ($pathLen === $bestPathLen && $urlLen <= $bestUrlLen) {
                continue;
            }
            $bestPathLen = $pathLen;
            $bestUrlLen = $urlLen;
            $best = [
                'site_url' => (string)$siteUrl,
                'site_url_for_match' => $siteUrlForMatch,
                'site' => $site,
                'remainder' => $consumed['remainder'],
            ];
        }

        return $best;
    }

    private static function currentParserFiber(): ?\Fiber
    {
        if (!\class_exists(\Weline\Framework\Runtime\Runtime::class)) {
            return null;
        }

        if (!\Weline\Framework\Runtime\Runtime::isPersistent()) {
            return null;
        }

        return \Fiber::getCurrent();
    }

    /**
     * FIFO cap for per-request/Fiber associative bags (WLS resident peak control).
     *
     * @param array<string|int, mixed> $bag
     */
    private static function storeCappedArrayItem(array &$bag, string|int $key, mixed $value, int $maxItems): void
    {
        if ($maxItems > 0 && !\array_key_exists($key, $bag) && \count($bag) >= $maxItems) {
            $oldest = \array_key_first($bag);
            if ($oldest !== null) {
                unset($bag[$oldest]);
            }
        }
        $bag[$key] = $value;
    }

    /**
     * Bind process static scratch to the current Fiber {@see UrlParserRequestState}.
     *
     * Nested calls (parser → split_url → parse_url) share one window via depth.
     *
     * @return array<string, mixed>|null Owner backup to pass to {@see leaveFiberScratchWindow()}; null when nested/non-fiber.
     */
    private static function enterFiberScratchWindow(): ?array
    {
        if (self::currentParserFiber() === null) {
            return null;
        }
        if (self::$fiberScratchWindowDepth > 0) {
            self::$fiberScratchWindowDepth++;
            return null;
        }

        $backup = [
            'parserServer' => self::$parserServer,
            'parserMatchs' => self::$parserMatchs,
            'parserCache' => self::$parserCache,
            'decodeUrls' => self::$decode_urls,
            'parserUrlCache' => self::$parserUrlCache,
            'splitUrlCache' => self::$splitUrlCache,
            'parserSiteMatchs' => self::$parserSiteMatchs,
            'parsingInProgress' => self::$parsingInProgress,
        ];
        $state = self::parserState();
        self::$parserServer = $state->parserServer;
        self::$parserMatchs = $state->parserMatchs;
        self::$parserCache = $state->parserCache;
        self::$decode_urls = $state->decodeUrls;
        self::$parserUrlCache = $state->parserUrlCache;
        self::$splitUrlCache = $state->splitUrlCache;
        self::$parserSiteMatchs = $state->parserSiteMatchs;
        self::$parsingInProgress = $state->parsingInProgress;
        self::$fiberScratchWindowDepth = 1;

        return $backup;
    }

    /**
     * @param array<string, mixed>|null $backup From {@see enterFiberScratchWindow()}
     */
    private static function leaveFiberScratchWindow(?array $backup): void
    {
        if (self::$fiberScratchWindowDepth > 1) {
            self::$fiberScratchWindowDepth--;
            return;
        }
        if (self::$fiberScratchWindowDepth !== 1 || $backup === null) {
            self::$fiberScratchWindowDepth = 0;
            return;
        }

        $state = self::parserState();
        $state->parserServer = self::$parserServer;
        $state->parserMatchs = self::$parserMatchs;
        $state->parserCache = self::$parserCache;
        $state->decodeUrls = self::$decode_urls;
        $state->parserUrlCache = self::$parserUrlCache;
        $state->splitUrlCache = self::$splitUrlCache;
        $state->parserSiteMatchs = self::$parserSiteMatchs;
        $state->parsingInProgress = self::$parsingInProgress;

        self::$parserServer = $backup['parserServer'] ?? [];
        self::$parserMatchs = $backup['parserMatchs'] ?? [];
        self::$parserCache = $backup['parserCache'] ?? [];
        self::$decode_urls = $backup['decodeUrls'] ?? [];
        self::$parserUrlCache = $backup['parserUrlCache'] ?? [];
        self::$splitUrlCache = $backup['splitUrlCache'] ?? [];
        self::$parserSiteMatchs = $backup['parserSiteMatchs'] ?? [];
        self::$parsingInProgress = (bool)($backup['parsingInProgress'] ?? false);
        self::$fiberScratchWindowDepth = 0;
    }

    /**
     * After soft restore, live {@see $parserServer} is re-seeded from $_SERVER while match/cache
     * entries may still embed a prior server snapshot. Transport/host keys from live win;
     * empty live values do not wipe cached locale/area; routing URI overlays apply last.
     *
     * @param array<string, mixed> $parse
     * @return array<string, mixed>
     */
    private static function alignParseResultWithLiveParserServer(
        array $parse,
        string $visitorUri = '',
        string $routingUri = ''
    ): array {
        $cachedServer = \is_array($parse['server'] ?? null) ? $parse['server'] : [];
        $server = $cachedServer;
        foreach (self::$parserServer as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $server[$key] = $value;
        }
        if ($visitorUri !== '') {
            $server['ORIGIN_REQUEST_URI'] = $visitorUri;
            $server['WELINE_ORIGIN_REQUEST_URI'] = $visitorUri;
        }
        if ($routingUri !== '') {
            $server['REQUEST_URI'] = $routingUri;
        }
        $parse['server'] = $server;
        self::$parserServer = $server;

        return $parse;
    }

    private static function publishEmptyParserRequestStatics(): void
    {
        self::$parserServer = [];
        self::$parserMatchs = [];
        self::$parserCache = [];
        self::$decode_urls = [];
        self::$parserUrlCache = [];
        self::$splitUrlCache = [];
        self::$parserSiteMatchs = [];
        self::$parsingInProgress = false;
    }

    /**
     * Drop request-scoped parser bags on every live Fiber state (site registry bump).
     */
    private static function clearAllFiberParserRequestScratch(): void
    {
        if (self::$mainParserState !== null) {
            self::$mainParserState->clearRequestScratch(true);
        }
        if (self::$fiberParserStates === null) {
            return;
        }
        foreach (self::$fiberParserStates as $state) {
            if ($state instanceof UrlParserRequestState) {
                $state->clearRequestScratch(true);
            }
        }
    }

    /**
     * 获取当前请求的唯一标识（用于跨请求缓存隔离）。
     *
     * 优先级：
     * 1. RequestContext::getRequestId() —— 每个 WLS 请求由 bootstrapRequestCycle 生成
     * 2. Context::current()->get('runtime.request_count') —— WlsRuntime 在 parser 前设置
     * 3. $_SERVER['WLS_REQUEST_COUNT'] —— 兜底
     * 4. null —— FPM 模式无需隔离
     */
    private static function currentRequestId(): ?string
    {
        if (\class_exists(\Weline\Framework\Runtime\RequestContext::class, false)) {
            $requestId = \Weline\Framework\Runtime\RequestContext::getRequestId();
            if ($requestId !== null && $requestId !== '') {
                return $requestId;
            }
        }

        if (\class_exists(\Weline\Framework\Runtime\Runtime::class, false)
            && \Weline\Framework\Runtime\Runtime::isPersistent()
        ) {
            $context = Context::getCurrent();
            if ($context !== null) {
                $count = $context->get('runtime.request_count', null);
                if ($count !== null) {
                    return 'rc-' . $count;
                }
            }
            $count = \Weline\Framework\Env\WelineEnv::server('WLS_REQUEST_COUNT', null);
            if ($count !== null) {
                return 'rc-' . $count;
            }
        }

        return null;
    }

    private static function parserState(): UrlParserRequestState
    {
        $fiber = self::currentParserFiber();
        if ($fiber === null) {
            self::$mainParserState ??= new UrlParserRequestState();
            $requestId = self::currentRequestId();
            if ($requestId !== null && self::$mainParserState->requestId !== $requestId) {
                self::$mainParserState = new UrlParserRequestState();
                self::$mainParserState->requestId = $requestId;
            }
            return self::$mainParserState;
        }

        self::$fiberParserStates ??= FiberTeardown::registerStore(new \WeakMap());
        if (!isset(self::$fiberParserStates[$fiber])) {
            self::$fiberParserStates[$fiber] = new UrlParserRequestState();
        }

        $state = self::$fiberParserStates[$fiber];
        $requestId = self::currentRequestId();
        // WLS 中同一个 Fiber 可能被复用于处理多个请求（Fiber 结束后被重用），
        // 此时 state 里可能残留上一个请求的解析缓存。用 requestId 检测并重置。
        if ($requestId !== null && $state->requestId !== $requestId) {
            $state = new UrlParserRequestState();
            $state->requestId = $requestId;
            self::$fiberParserStates[$fiber] = $state;
        }

        return $state;
    }

    private static function &parserServerRef(): array
    {
        $state = self::parserState();
        return $state->parserServer;
    }

    private static function &parserMatchsRef(): array
    {
        $state = self::parserState();
        return $state->parserMatchs;
    }

    private static function &parserCacheRef(): array
    {
        $state = self::parserState();
        return $state->parserCache;
    }

    private static function &decodeUrlsRef(): array
    {
        $state = self::parserState();
        return $state->decodeUrls;
    }

    private static function &parsingInProgressRef(): bool
    {
        $state = self::parserState();
        return $state->parsingInProgress;
    }

    private static function currentServer(): array
    {
        $context = Context::getCurrent();
        $server = $context?->server();
        if (\is_array($server) && $server !== []) {
            return $server;
        }

        return \Weline\Framework\Env\WelineEnv::serverAll();
    }

    /**
     * Prefer the transport snapshot for the visitor-facing path. Context and
     * fiber-local parserServer can retain a previous parse that duplicated the
     * default currency segment under a website mount (/daocharms/USD/USD).
     */
    private static function resealVisitorUriFromWire(): void
    {
        $wireOrigin = \trim((string)($_SERVER['WELINE_ORIGIN_REQUEST_URI'] ?? ''));
        $wireRequest = \trim((string)($_SERVER['REQUEST_URI'] ?? ''));
        $wire = $wireOrigin !== '' ? $wireOrigin : $wireRequest;
        if ($wire === '') {
            return;
        }
        if ($wire[0] !== '/') {
            $wire = '/' . $wire;
        }
        $path = (string)(\parse_url($wire, \PHP_URL_PATH) ?: $wire);
        if ($path === '' || \str_contains(\strtolower($path), 'pagebuilder/frontend/page')) {
            return;
        }

        self::$parserServer['REQUEST_URI'] = $wire;
        self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] = $wire;
        self::$parserServer['ORIGIN_REQUEST_URI'] = $wire;
    }

    /**
     * Internal WLS Worker listen port (env WLS_PORT). Empty when unknown / FPM.
     */
    private static function workerListenPortString(): string
    {
        $raw = \getenv('WLS_PORT');
        if (!\is_string($raw) || $raw === '' || !\ctype_digit($raw)) {
            $server = self::currentServer();
            $raw = $server['WLS_PORT'] ?? $server['SERVER_PORT'] ?? '';
        }
        if (!\is_int($raw) && !(\is_string($raw) && $raw !== '' && \ctype_digit($raw))) {
            return '';
        }
        $port = (int)$raw;
        if ($port <= 0 || $port === 80 || $port === 443) {
            return '';
        }

        return (string)$port;
    }

    /**
     * Strip internal WLS listen port from origin so longest website match uses the public base.
     * Uses `~` delimiters so a fragment `#` in the lookahead is literal (not end-of-pattern).
     */
    private static function stripWorkerListenPortFromUrl(string $url, string $listenPort): string
    {
        if ($listenPort === '' || !\str_contains($url, ':' . $listenPort)) {
            return $url;
        }

        $stripped = \preg_replace(
            '~^(https?://[^/:]+):' . \preg_quote($listenPort, '~') . '(?=/|$|\?|#)~i',
            '$1',
            $url,
            1
        );

        return \is_string($stripped) ? $stripped : $url;
    }

    private static function updateCurrentServerVar(string $key, mixed $value): void
    {
        // 请求事实的旁路写入只属当前请求：渲染期为别的 locale/站点生成链接时，
        // 解析结果里也有自己的 website/lang 事实，但它们只能活在解析返回值中，
        // 写进 WelineEnv/Context 会让后续读点集体叛变。
        if (!self::inCurrentRequestParse()) {
            return;
        }
        \Weline\Framework\Env\WelineEnv::setServer($key, $value, 'Url::parser current request sync');

        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }

        $server = $context->server();
        if (!\is_array($server)) {
            $server = [];
        }
        $server[$key] = $value;
        $context->set('input.server', $server);

        // input.uri 由 WelineEnv::setServer() 的 syncContextFromServerValue() 负责；
        // 这里只补派生字段：REQUEST_URI 变了，route.path 必须同步刷新。
        if ($key === 'REQUEST_URI') {
            $context->set('route.path', (string)(\parse_url((string)$value, \PHP_URL_PATH) ?: '/'));
        }
    }

    private static function syncParserServerToCurrentContext(): void
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }

        $server = $context->server();
        if (!\is_array($server)) {
            $server = [];
        }
        $server = \array_merge($server, self::$parserServer);
        $context->set('input.server', $server);
        $context->set('input.uri', (string)(self::$parserServer['REQUEST_URI'] ?? $context->get('input.uri', '/')));
        // route.path 与 input.uri 同源派生：解析器剥掉区域/货币/语言前缀后路由路径变了，
        // 这里必须跟着刷新，否则消费方读上下文拿到的永远是入口时的旧路径。
        $context->set('route.path', (string)(\parse_url((string)$context->get('input.uri', '/'), \PHP_URL_PATH) ?: '/'));
        $context->set('input.host', (string)(self::$parserServer['HTTP_HOST'] ?? self::$parserServer['SERVER_NAME'] ?? $context->get('input.host', '')));
        $context->set('input.scheme', (string)(self::$parserServer['REQUEST_SCHEME'] ?? $context->get('input.scheme', 'http')));
        $context->set('input.origin_request_uri', (string)(self::$parserServer['WELINE_ORIGIN_REQUEST_URI'] ?? self::$parserServer['ORIGIN_REQUEST_URI'] ?? $context->get('input.origin_request_uri', '/')));
        $context->set('input.full_request_uri', (string)(self::$parserServer['WELINE_FULL_REQUEST_URI'] ?? $context->get('input.full_request_uri', '')));
        $context->set('route.area', (string)(self::$parserServer['WELINE_AREA'] ?? $context->get('route.area', 'frontend')));
        $context->set('route.area_route', (string)(self::$parserServer['WELINE_AREA_ROUTE'] ?? $context->get('route.area_route', '')));
        $context->set('route.website_id', (int)(self::$parserServer['WELINE_WEBSITE_ID'] ?? $context->get('route.website_id', 0)));
        $context->set('route.website_code', (string)(self::$parserServer['WELINE_WEBSITE_CODE'] ?? $context->get('route.website_code', '')));
        $context->set('route.website_url', (string)(self::$parserServer['WELINE_WEBSITE_URL'] ?? $context->get('route.website_url', '')));
        // Never fall back to the previous request's route.language / route.currency.
        // Unprefixed paths get Website default from App::synchronizeParsedLocalization;
        // empty here must stay empty (or website default) until that write runs.
        // 语/币落进上下文时必须走失效通道：getLang()/getLangLocal()/getCurrency()
        // 的上下文 memo 挂在 State::resetLangLocalCache() 信号上，裸写会让渲染中途
        // 重密封后 memo 与 route.language 分叉（locale 篡位事故读侧根因之一）。
        $prevLanguage = (string)$context->get('route.language', '');
        $prevCurrency = (string)$context->get('route.currency', '');
        $localizationChanged = false;
        $syncedLanguage = \trim((string)(self::$parserServer['WELINE_USER_LANG'] ?? ''));
        if ($syncedLanguage === '') {
            try {
                $syncedLanguage = \Weline\Framework\App\State::resolveWebsiteDefaultLanguage();
            } catch (\Throwable) {
                $syncedLanguage = '';
            }
        }
        if ($syncedLanguage !== '') {
            $context->set('route.language', $syncedLanguage);
            if ($prevLanguage !== '' && $prevLanguage !== $syncedLanguage) {
                $localizationChanged = true;
            }
        }
        $syncedCurrency = \trim((string)(self::$parserServer['WELINE_USER_CURRENCY'] ?? ''));
        if ($syncedCurrency === '') {
            try {
                $syncedCurrency = \Weline\Framework\App\State::resolveWebsiteDefaultCurrency();
            } catch (\Throwable) {
                $syncedCurrency = '';
            }
        }
        if ($syncedCurrency !== '') {
            $context->set('route.currency', $syncedCurrency);
            if ($prevCurrency !== '' && $prevCurrency !== $syncedCurrency) {
                $localizationChanged = true;
            }
        }
        if ($localizationChanged) {
            try {
                \Weline\Framework\App\State::resetLangLocalCache();
            } catch (\Throwable) {
            }
        }

        if (\class_exists(\Weline\Framework\Env\WelineEnv::class, false)) {
            foreach ([
                         'HTTP_HOST',
                         'SERVER_NAME',
                         'SERVER_PORT',
                         'REQUEST_SCHEME',
                         'HTTPS',
                         'REQUEST_URI',
                         'WELINE_ORIGIN_REQUEST_URI',
                         'WELINE_FULL_REQUEST_URI',
                         'WELINE_USER_LANG',
                         'WELINE_USER_CURRENCY',
                         'WELINE_WEBSITE_URL',
                         'WELINE_WEBSITE_ID',
                         'WELINE_WEBSITE_CODE',
                     ] as $serverKey) {
                if (\array_key_exists($serverKey, self::$parserServer)) {
                    \Weline\Framework\Env\WelineEnv::setServer(
                        $serverKey,
                        self::$parserServer[$serverKey],
                        'Url::parser current request sync'
                    );
                }
            }
        }
    }

    private static function isCurrentRequestUrl(string $parseUrl): bool
    {
        if ($parseUrl === '' || !\str_contains($parseUrl, '://')) {
            return false;
        }

        $server = self::currentServer();
        $requestUri = (string)($server['WELINE_ORIGIN_REQUEST_URI'] ?? $server['REQUEST_URI'] ?? '/');
        if ($requestUri === '') {
            $requestUri = '/';
        }
        if (!\str_starts_with($requestUri, '/')) {
            $requestUri = '/' . $requestUri;
        }

        $scheme = self::getCurrentScheme();
        $host = (string)($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? '');
        if ($host === '') {
            return false;
        }

        $port = (string)($server['SERVER_PORT'] ?? '');
        $hostWithoutPort = $host;
        if (\str_contains($host, ':')) {
            [$hostWithoutPort] = \explode(':', $host, 2);
        }

        $candidates = [
            $scheme . '://' . $host . $requestUri,
        ];
        if ($port !== ''
            && $hostWithoutPort !== ''
            && !\str_contains($host, ':')
            && !(($scheme === 'https' && $port === '443') || ($scheme !== 'https' && $port === '80'))
        ) {
            $candidates[] = $scheme . '://' . $hostWithoutPort . ':' . $port . $requestUri;
        }

        $normalize = static function (string $url): string {
            return \rtrim(self::removeExtraDoubleSlashes($url), '/');
        };
        $target = $normalize($parseUrl);
        foreach ($candidates as $candidate) {
            if ($target === $normalize($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 注册静态变量重置到 StateManager
     * 
     * 用于 WLS 模式下每个请求后自动清理静态缓存。
     * 由 StateManager::registerFrameworkResets() 调用。
     */
    public static function registerStateResets(): void
    {
        if (!\class_exists(\Weline\Framework\Runtime\StateManager::class, false)) {
            return;
        }
        
        \Weline\Framework\Runtime\StateManager::registerStaticResets(self::class, [
            'parserServer' => [],
            'parserUrlCache' => [],
            'splitUrlCache' => [],
            'parserCache' => [],
            'parsingInProgress' => false,
            'decode_urls' => [],
            'parserMatchs' => [],
            'parserSiteMatchs' => [],
        ]);
    }
}
