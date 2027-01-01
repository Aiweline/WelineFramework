<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Router;

use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\App\State;
use Weline\Framework\Cache\CacheManager as FrameworkCacheManager;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Http\Cookie;
use Weline\Framework\Http\Fpc\SharedFpcSetCookieSuppress;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\Sse\SseContext;
use Weline\Framework\Compilation\CompiledPhpRegistry;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\Runtime;

class Core
{
    public const dir_static = 'static';

    public const url_path_split = '/';

    private Request $request;

    private string $request_area;

    private string $area_router;

    private bool $is_backend;
    private bool $is_match = false;

    private ?CachePoolInterface $cache = null;
    
    /**
     * 框架缓存管理器
     */
    private ?FrameworkCacheManager $frameworkCacheManager = null;
    
    /**
     * URL 处理器 - URL 规范化和解析
     */
    private ?UrlProcessor $urlProcessor = null;

    private ?FullPageCacheCoordinator $fullPageCacheCoordinator = null;

    protected array $router;
    protected string $url;
    /**缓存建*/
    protected string $_router_cache_key;
    protected string $url_cache_key;
    protected string $rule_cache_key;
    protected string $unified_cache_key;

    /**缓存结果*/
    protected mixed $rule_cache_data = null;
    protected mixed $url_cache_data = null;

    private array $routerGeneratedGetParams = [];

    private const RULE_CACHE_RULE_KEY = 'rule';
    private const RULE_CACHE_PARAMS_KEY = 'generated_get_params';
    
    // 性能优化：缓存统一缓存数据，避免重复读取
    // 注意：cache->get() 可能返回 false，所以使用 mixed 类型
    private mixed $unifiedCacheData = null;
    
    // 统一缓存结构键名（已移至 KeyBuilder 类，请使用 KeyBuilder::UNIFIED_CACHE_*_KEY）

    /**
     * 上次初始化的请求标识
     * 用于检测是否是新请求，避免重复初始化
     */
    private string $lastRequestId = '';

    /** @var array<string, array> */
    private static array $generatedRouterFileCache = [];

    /** @var array<string, int> */
    private static array $generatedRouterFileMtimes = [];

    /** @var array<string, bool> */
    private static array $generatedRouterFileFrozen = [];

    private const GENERATED_ROUTER_SNAPSHOT_DIR = 'generated_router_snapshots';

    /** @var array<string, array<string, array<string, array>>> */
    private static array $generatedRouterLookupCache = [];

    /** @var array<class-string, list<array{name:string, arguments:array}>> */
    private static array $controllerAttributeMetadataCache = [];
    
    /**
     * @DESC         |任何时候都会初始化
     *
     * 参数区：
     *
     */
    public function __init(): void
    {
        // 检测是否是新请求（通过请求 ID 判断，避免使用 WLS_MODE）
        // 在常驻内存模式下，Router 是进程级单例，需要每次请求刷新状态
        // 在 FPM 模式下，每次请求都是新进程，请求 ID 总是不同的
        $currentRequestId = $this->getCurrentRequestId();
        $isNewRequest = ($currentRequestId !== $this->lastRequestId);
        
        // 【关键】新请求到来时，必须重置所有请求级缓存属性
        // 这些属性在上一个请求中被填充，如果不清理会导致跨请求状态污染：
        // - unifiedCacheData：上个请求的统一缓存数据（包含路由、FPC、规则等），不清理会导致新请求使用旧路由
        // - rule_cache_data / url_cache_data：上个请求的路由规则缓存
        // - is_match：上个请求的路由匹配标志
        if ($isNewRequest) {
            $this->unifiedCacheData = null;
            $this->rule_cache_data = null;
            $this->url_cache_data = null;
            $this->is_match = false;
            $this->router = [];
            $this->url = '';
        }
        
        // 优先使用已注册的 Request（支持 WlsRequest 等替代实现）
        // 检查 ObjectManager 中是否已经有注册的 Request
        $resolvedClass = ObjectManager::parserClass(Request::class);
        $resolvedInstance = ObjectManager::_getInstance($resolvedClass);
        $requestInstance = ObjectManager::_getInstance(Request::class);
        if ($resolvedInstance !== null) {
            $this->request = $resolvedInstance;
        } elseif ($requestInstance !== null) {
            $this->request = $requestInstance;
        } else {
            // 如果没有注册的 Request，从 ObjectManager 获取
            $this->request = ObjectManager::getInstance(Request::class);
        }
        
        // 初始化框架缓存管理器
        if ($this->frameworkCacheManager === null) {
            $this->frameworkCacheManager = ObjectManager::getInstance(FrameworkCacheManager::class);
        }
        
        // 获取 router 缓存池
        if ($this->cache === null) {
            $this->cache = $this->frameworkCacheManager->pool('router');
        }

        // 每次 __init 都必须与当前请求的 $_SERVER / Request 对齐（WLS 下单例 Router 跨请求复用）。
        // 禁止用 empty(is_backend) 等短路：上一请求 is_backend=true 时若误判为同请求会沿用旧值，
        // 导致未带后台区域 key 的 URL 仍走后台 processUrl / 路由逻辑。
        $this->request_area = $this->request->getRequestArea();
        $this->area_router = (string) $this->request->getAreaRouter();
        $backendFlag = \w_env('is_backend', null);
        if ($backendFlag !== null) {
            $this->is_backend = (bool) $backendFlag;
        } else {
            $this->is_backend = is_int(strpos(strtolower($this->request_area), \Weline\Framework\Router\DataInterface::area_BACKEND));
        }
        
        $this->routerGeneratedGetParams = [];
        
        // 读取url
        $uri = (string) (\w_env('request.uri', $this->request->getUri()) ?? $this->request->getUri());
        $method = $this->request->getMethod() ?: 'GET';
        
        // 规范化 URI（去除查询参数），确保缓存键的一致性
        $uri = KeyBuilder::normalizeUri($uri);
        
        $this->url_cache_key = KeyBuilder::buildUrlCacheKey($uri, $method);
        $this->rule_cache_key = KeyBuilder::buildRuleCacheKey($uri, $method);
        $this->_router_cache_key = KeyBuilder::buildRouterStartCacheKey($uri, $method);
        $this->unified_cache_key = KeyBuilder::buildUnifiedRequestCacheKey('', $method);
        
        // 初始化 UrlProcessor
        if ($this->urlProcessor === null) {
            $this->urlProcessor = new UrlProcessor();
        }
        
        // 更新请求标识
        $this->lastRequestId = $currentRequestId;
    }
    
    /**
     * 获取当前请求的唯一标识
     * 
     * 使用请求 URI + 请求方法 + 微秒时间戳生成
     * 足以区分不同的请求
     */
    private function getCurrentRequestId(): string
    {
        // 使用 RequestContext 的请求 ID（如果可用）
        if (\class_exists(\Weline\Framework\Runtime\RequestContext::class, false)) {
            $contextId = \Weline\Framework\Runtime\RequestContext::getRequestId();
            if ($contextId !== null && $contextId !== '') {
                return $contextId;
            }
        }
        
        // 回退：使用请求 URI 生成标识
        $uri = (string) (\w_env('request.uri', '/') ?? '/');
        $method = (string) (\w_env('request.method', 'GET') ?? 'GET');
        $time = (float) (\w_env('request.time_float', \microtime(true)) ?? \microtime(true));
        
        return \md5($uri . $method . $time);
    }

    public function getRequest(): Request
    {
        return $this->request;
    }
    
    /**
     * 获取框架缓存管理器
     * 
     * @return FrameworkCacheManager
     */
    public function getCacheManager(): FrameworkCacheManager
    {
        if ($this->frameworkCacheManager === null) {
            $this->frameworkCacheManager = ObjectManager::getInstance(FrameworkCacheManager::class);
        }
        return $this->frameworkCacheManager;
    }
    
    /**
     * 获取路由缓存池
     * 
     * @return CachePoolInterface
     */
    public function getRouterCache(): CachePoolInterface
    {
        if ($this->cache === null) {
            $this->cache = $this->getCacheManager()->pool('router');
        }
        return $this->cache;
    }
    
    /**
     * 获取 URL 处理器
     * 
     * @return UrlProcessor
     */
    public function getUrlProcessor(): UrlProcessor
    {
        if ($this->urlProcessor === null) {
            $this->urlProcessor = new UrlProcessor();
        }
        return $this->urlProcessor;
    }

    private function getFullPageCacheCoordinator(): FullPageCacheCoordinator
    {
        if ($this->fullPageCacheCoordinator === null) {
            $this->fullPageCacheCoordinator = ObjectManager::getInstance(FullPageCacheCoordinator::class);
        }

        return $this->fullPageCacheCoordinator;
    }

    private function clearCurrentRequestRouteCaches(): void
    {
        $this->getRouterCache()->deleteMultiple([
            $this->url_cache_key,
            $this->rule_cache_key,
            $this->_router_cache_key,
            $this->unified_cache_key,
        ]);
        $this->unifiedCacheData = null;
        $this->router = [];
    }

    private function isFrontendRootRequest(): bool
    {
        if ($this->request_area !== \Weline\Framework\Controller\Data\DataInterface::type_pc_FRONTEND) {
            return false;
        }

        $uri = (string)(\w_env('request.uri', $this->request->getUri()) ?? '');
        $path = (string)(\parse_url($uri, \PHP_URL_PATH) ?: $uri);
        $path = \trim($path, '/');
        if ($path === '') {
            return true;
        }

        // /en_US、/USD/en_US 等「仅本地化前缀」与 / 同属前台首页根，须走 start-page / 默认 index 路径。
        $segments = \array_values(\array_filter(
            \explode('/', $path),
            static fn(string $segment): bool => $segment !== ''
        ));
        $localization = State::resolveLocalizationFromPathSegments($segments);

        return (int)($localization['area_offset'] ?? 0) === 0
            && ($localization['remaining'] ?? null) === [];
    }

    private function shouldUseDirectGeneratedRouteFastPath(bool $hasPreviewTheme, bool $isFrontendRootRequest): bool
    {
        if ($this->is_backend || $hasPreviewTheme || $isFrontendRootRequest) {
            return false;
        }

        if ($this->request_area !== \Weline\Framework\Controller\Data\DataInterface::type_pc_FRONTEND) {
            return false;
        }

        if ($this->isStaticFile()) {
            return false;
        }

        return true;
    }

    private function resolveDirectGeneratedRouteUrl(): ?string
    {
        $url = $this->normalizeUrlTail($this->getStrippedUrlPath());
        if ($url === '') {
            return null;
        }

        if (!$this->hasGeneratedPcRoute($url, false)) {
            return null;
        }

        return $url;
    }

    private function hasGeneratedPcRoute(string $url, bool $isPcAdmin): bool
    {
        $url = $this->normalizeRouterUrlPathSegments($url);
        $routerFilepath = $isPcAdmin ? Env::path_BACKEND_PC_ROUTER_FILE : Env::path_FRONTEND_PC_ROUTER_FILE;
        $routers = self::loadGeneratedRouterFile($routerFilepath);
        if ($routers === []) {
            return false;
        }

        $requestMethod = strtoupper($this->request->getMethod() ?: 'GET');
        $method = '::' . $requestMethod;
        $getFallback = $requestMethod === 'HEAD' ? '::GET' : '';
        $defaultRoute = $isPcAdmin ? 'admin' : 'index/index';

        return self::resolveGeneratedRouterRule($routers, $url, $method, $getFallback, $defaultRoute) !== null;
    }

    private static function resolveGeneratedRouterRule(
        array $routers,
        string $url,
        string $method,
        string $getFallback,
        string $defaultRoute
    ): ?array {
        $candidates = [$url, $url . $method];
        if ($getFallback !== '') {
            $candidates[] = $url . $getFallback;
        }

        if (\in_array(\trim($url, '/'), ['', 'index', 'index/index'], true)) {
            $candidates[] = $defaultRoute;
            $candidates[] = $defaultRoute . $method;
            if ($getFallback !== '') {
                $candidates[] = $defaultRoute . $getFallback;
            }
            $candidates[] = '';
            $candidates[] = $method;
            if ($getFallback !== '') {
                $candidates[] = $getFallback;
            }
        }

        foreach (\array_unique($candidates) as $candidate) {
            if (isset($routers[$candidate]) && \is_array($routers[$candidate])) {
                return $routers[$candidate];
            }
        }

        return null;
    }

    /**
     * @DESC         |路由处理
     *
     * 参数区：
     *
     * @throws Exception
     * @throws \ReflectionException
     */
    public function start()
    {
        # ----------事件：路由开始前（控制器链路二层）------------
        static $eventManager = null;
        if ($eventManager === null) {
            $eventManager = ObjectManager::getInstance(EventsManager::class);
        }
        $eventData = ['router' => $this];
        // 成对计时：起点捕获武装态，终点复用同一布尔值。若只在终点判 isArmed()，
        // 「起点未武装(0.0) → 中途被模板 perf 覆盖层武装」会算出 epoch 级时长（约 56 年）。
        $traceArmed = TraceGate::isArmed();
        $t0 = $traceArmed ? microtime(true) : 0.0;
        if ($traceArmed) {
            TraceGate::pushCurrentParent('controller_chain::router_before_start');
        }
        $eventManager->dispatch('Weline_Framework_Router::before_start', $eventData);
        if ($traceArmed) {
            TraceGate::popCurrentParent();
            TraceGate::recordSpan('controller_chain::router_before_start', (microtime(true) - $t0) * 1000, 'controller');
        }

        # 获取URL
        $this->url = $url = $this->processUrl();

        $hasPreviewTheme = \w_env_get('preview_theme') !== null && (int)\w_env_get('preview_theme') > 0;
        $isFrontendRootRequest = $this->isFrontendRootRequest();
        // 首页永不使用路由缓存：首页路由是最常被 setup:upgrade 重写的条目，
        // 一旦缓存了旧规则（含「未命中」的空结果）就会长期 404，直到缓存过期。
        $canUseRouteCache = !$this->is_backend && !$hasPreviewTheme && !$isFrontendRootRequest;
        
        
        // 性能优化：复用已读取的统一缓存数据
        if ($this->unifiedCacheData === null && $canUseRouteCache) {
            $cached = $this->cache->get($this->unified_cache_key);
            // 将 false 转换为 null，保持类型一致性
            $this->unifiedCacheData = ($cached === false) ? null : $cached;
        }
        
        // 优先从统一缓存中读取 router
        if (
            $canUseRouteCache
            && is_array($this->unifiedCacheData)
            && isset($this->unifiedCacheData[KeyBuilder::UNIFIED_CACHE_ROUTER_KEY])
            && !empty($this->unifiedCacheData[KeyBuilder::UNIFIED_CACHE_ROUTER_KEY])
        ) {
            $cachedRouter = $this->unifiedCacheData[KeyBuilder::UNIFIED_CACHE_ROUTER_KEY];
            $this->router = $cachedRouter;
            return $this->route();
        }
        
        // 回退到旧的缓存方式（兼容性）
        $router = $canUseRouteCache ? $this->cache->get($this->_router_cache_key) : null;
        if ($router) {
            $this->router = $router;
            return $this->route();
        }
        # 后台接口请求
        
        switch ($this->request_area) {
            case \Weline\Framework\Controller\Data\DataInterface::type_api_BACKEND:
            case \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND:
                // API
                if (($api_result = $this->Api($url)) || $this->is_match) {
                    return $api_result;
                }
                $this->request->getResponse()->noRouter();
                break;
            case \Weline\Framework\Controller\Data\DataInterface::type_pc_FRONTEND:
            case \Weline\Framework\Controller\Data\DataInterface::type_pc_BACKEND:
                if (($pc_result = $this->Pc($url)) || $this->is_match) {
                    return $pc_result;
                }
                break;
            default:
                try {
                    // StaticFile 会抛出 StaticFileException，由 Runtime 层统一处理
                    $this->StaticFile($url, true);
                } catch (\Weline\Framework\Http\StaticFileException $e) {
                    // 静态文件响应异常，直接向上抛出由 Runtime 层处理
                    throw $e;
                } catch (\ReflectionException|Exception $e) {
                    $this->request->getResponse()->noRouter();
                }
        }
        // 非开发模式（匹配不到任何路由将报错）
        if (PROD) {
            // 诊断日志：记录 PROD 模式路由 404
            w_log_warning('[Router 404] No route matched in PROD mode | URL: ' . ($this->url ?? '(empty)')
                . ' | REQUEST_URI: ' . (\w_env('request.uri', '(empty)'))
                . ' | WELINE_AREA: ' . (\w_env('area', '(empty)'))
                . ' | request_area: ' . ($this->request_area ?? '(empty)')
                . ' | is_backend: ' . ($this->is_backend ? 'true' : 'false')
            );
            if (!$this->is_backend) {
                // 店面 404 结论点即权威攻击信号（2026-12-14 用户架构裁决）：
                // 判定 100% 复用路由器自己的结论（路由表 + rewrite + 动态匹配全套），
                // WLS 监听后计数 → 临时 ban → 多次重犯永久封禁，正规爬虫按 rDNS 豁免。
                try {
                    $notFoundPayload = [
                        'kind' => 'unknown_route',
                        'uri' => (string)($_SERVER['REQUEST_URI'] ?? '/'),
                        'host' => (string)($_SERVER['HTTP_HOST'] ?? ''),
                        'client_ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                        'ts' => \time(),
                    ];
                    ObjectManager::getInstance(EventsManager::class)
                        ->dispatch('Weline_Framework::storefront_route_not_found', $notFoundPayload);
                } catch (\Throwable) {
                    // 观测事件不得影响 404 响应本身。
                }
            }
            $this->request->getResponse()->noRouter();
        } else {
            // 开发模式(静态资源可访问app本地静态资源)
            // StaticFile 会抛出 StaticFileException，由 Runtime 层统一处理
            $this->StaticFile($url);
            // 如果没有抛出异常，说明文件不存在
            throw new \Weline\Framework\Http\NoRouterException(404, '未知的路由！');
        }
        return '';
    }

    /**
     * 获取去除区域路由前缀后的 URL 路径
     *
     * 后台 URL 结构为 /backendKey/[currency]/[language]/module/controller/action，
     * 货币和语言可单独出现，组合时顺序不固定。解析后 getUrlPath() 为
     * /[currency]/[language]/admin/...（已去 backendKey），路由匹配前剥离开头最多两段本地化前缀。
     */
    private function getStrippedUrlPath(): string
    {
        return $this->stripLeadingLocaleCurrencySegments($this->request->getUrlPath());
    }

    private function stripLeadingLocaleCurrencySegments(string $url): string
    {
        $url = trim(str_replace('//', '/', $url), '/');
        if ($url === '') {
            return '';
        }

        $segments = array_values(array_filter(
            explode('/', $url),
            static fn(string $segment): bool => $segment !== ''
        ));
        // Url::parser already consumed the area key for the current request.
        // Remaining "api" is the Weline_Api module router (same string as
        // rest_frontend prefix) — do not strip it again on PC backend/frontend
        // or REST areas, or those module routes 404. Only re-detect when the
        // first segment is still this request's area_router (backend key left
        // in getUrlPath()).
        $detectAreaPrefix = $this->shouldDetectAreaPrefixForStrippedPath($segments);
        $localization = State::resolveLocalizationFromPathSegments($segments, $detectAreaPrefix);
        $remaining = \is_array($localization['remaining'] ?? null)
            ? $localization['remaining']
            : $segments;

        return implode('/', $remaining);
    }

    private function isAlreadyInRestApiArea(): bool
    {
        if (isset($this->request_area)) {
            $area = $this->request_area;
            if (
                $area === \Weline\Framework\Controller\Data\DataInterface::type_api_BACKEND
                || $area === \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND
            ) {
                return true;
            }
        }
        if (!isset($this->request)) {
            return false;
        }
        try {
            if (\method_exists($this->request, 'isApiBackend') && $this->request->isApiBackend()) {
                return true;
            }
            if (\method_exists($this->request, 'isApiFrontend') && $this->request->isApiFrontend()) {
                return true;
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Whether resolveLocalization should treat the first segment as an area key.
     *
     * @param list<string> $segments
     */
    private function shouldDetectAreaPrefixForStrippedPath(array $segments): bool
    {
        if ($this->isAlreadyInRestApiArea()) {
            return false;
        }

        $first = (string)($segments[0] ?? '');
        if ($first === '') {
            return false;
        }

        $area = isset($this->request_area) ? (string)$this->request_area : '';
        $isPcArea = $area === \Weline\Framework\Controller\Data\DataInterface::type_pc_BACKEND
            || $area === \Weline\Framework\Controller\Data\DataInterface::type_pc_FRONTEND;
        if (!$isPcArea && isset($this->request)) {
            try {
                if (\method_exists($this->request, 'isBackend') && $this->request->isBackend()) {
                    $isPcArea = true;
                }
            } catch (\Throwable) {
                // ignore — fall through to default detect
            }
        }

        if ($isPcArea) {
            $areaRouter = isset($this->area_router) ? (string)$this->area_router : '';
            // Backend key still present as first segment → strip it; otherwise keep
            // module routers that collide with rest_frontend ("api").
            return $areaRouter !== '' && $first === $areaRouter;
        }

        return true;
    }
    
    /**
     * 规范化 URL 尾部：去除 trailing 'index' 段，修复双斜杠
     * 
     * 性能优化：提取重复逻辑，避免在 processUrl() 中多处重复
     * 
     * @param string $url 原始 URL
     * @return string 规范化后的 URL
     */
    private function normalizeUrlTail(string $url): string
    {
        $url = trim($url, self::url_path_split);
        $url_arr = explode('/', $url);
        $last_rule_value = $url_arr[array_key_last($url_arr)] ?? '';
        while ('index' === array_pop($url_arr)) {
            $last_rule_value = $url_arr[array_key_last($url_arr)] ?? '';
        }
        $url = implode('/', $url_arr) . (('index' !== $last_rule_value) ? '/' . $last_rule_value : '');
        $url = trim($url, '/');
        $normalized = str_replace('//', '/', $url);
        return $normalized;
    }

    public function processUrl()
    {
        $hasPreviewTheme = \w_env_get('preview_theme') !== null && (int)\w_env_get('preview_theme') > 0;
        $isFrontendRootRequest = $this->isFrontendRootRequest();
        // 后端请求不缓存，直接跳过缓存读取
        if ($this->is_backend) {
            $this->routerGeneratedGetParams = [];
            $url = $this->getStrippedUrlPath();
            # ----------事件：处理url之前 开始------------
            /**@var EventsManager $eventManager */
            $eventManager = ObjectManager::getInstance(EventsManager::class);
            /** @var DataObject $routerData */
            $routerData = new DataObject(['path' => $url, 'rule' => new DataObject()]);
            $originalGet = \w_env_get();
            $eventManager->dispatch('Weline_Framework_Router::process_uri_before', $routerData);
            $pathData = $routerData->getData('path');
            $url = is_string($pathData) ? $pathData : (string)($pathData ?? '');
            $ruleData = $routerData->getData('rule');
            if (!($ruleData instanceof DataObject)) {
                $ruleDataArray = is_array($ruleData) ? $ruleData : [];
                $ruleData = new DataObject($ruleDataArray);
                $routerData->setData('rule', $ruleData);
            }
            /** @var DataObject $ruleData */
            $rule = $ruleData->getData();
            $this->routerGeneratedGetParams = $this->collectRouterGeneratedGetParams($originalGet);
            if (!empty($this->routerGeneratedGetParams)) {
                $this->applyRouterGeneratedGetParams();
            }

            # 将规则设置到请求类
            $this->request->setRule($rule);
            $this->request->setData($rule);
            # ----------事件：处理url之前 结束------------

            return $this->normalizeUrlTail($url);
        }

        if ($this->shouldUseDirectGeneratedRouteFastPath($hasPreviewTheme, $isFrontendRootRequest)) {
            $fastPathStart = TraceGate::isArmed() ? \microtime(true) : 0.0;
            $directRouteUrl = $this->resolveDirectGeneratedRouteUrl();
            if ($directRouteUrl !== null) {
                $this->routerGeneratedGetParams = [];
                $this->request->setRule([]);
                $this->request->setData([]);
                if ($fastPathStart > 0) {
                    TraceGate::recordSpan(
                        'router::direct_generated_route_fast_path',
                        (\microtime(true) - $fastPathStart) * 1000,
                        'framework',
                        null,
                        ['url' => $directRouteUrl]
                    );
                }
                return $directRouteUrl;
            }
            if ($fastPathStart > 0) {
                TraceGate::recordSpan(
                    'router::direct_generated_route_fast_path_miss',
                    (\microtime(true) - $fastPathStart) * 1000,
                    'framework'
                );
            }
        }
        
        // 性能优化：复用已读取的统一缓存数据
        if ($this->unifiedCacheData === null && !$hasPreviewTheme && !$isFrontendRootRequest) {
            $cached = $this->cache->get($this->unified_cache_key);
            // 将 false 转换为 null，保持类型一致性
            $this->unifiedCacheData = ($cached === false) ? null : $cached;
        }
        
        // 优先尝试读取统一缓存（减少 IO 操作）
        if (!$hasPreviewTheme && !$isFrontendRootRequest && is_array($this->unifiedCacheData) && !empty($this->unifiedCacheData)) {
            $unifiedCache = $this->unifiedCacheData;
            // 从统一缓存中提取数据
            $url = $unifiedCache[KeyBuilder::UNIFIED_CACHE_URL_KEY] ?? null;
            $ruleFromCache = $unifiedCache[KeyBuilder::UNIFIED_CACHE_RULE_KEY] ?? [];
            $cachedGeneratedGetParams = $unifiedCache[KeyBuilder::UNIFIED_CACHE_PARAMS_KEY] ?? [];
            
            // 如果统一缓存中有路由信息，也设置到 router 属性
            if (isset($unifiedCache[KeyBuilder::UNIFIED_CACHE_ROUTER_KEY])) {
                $this->router = $unifiedCache[KeyBuilder::UNIFIED_CACHE_ROUTER_KEY];
            }
            
            // 验证缓存的有效性
            if (PROD && $url && !empty($ruleFromCache)) {
                $this->url_cache_data = $url;
                $this->rule_cache_data = $ruleFromCache;
                $this->routerGeneratedGetParams = $cachedGeneratedGetParams;
                if (!empty($this->routerGeneratedGetParams)) {
                    $this->applyRouterGeneratedGetParams();
                }
                # 将规则设置到请求类
                $this->request->setRule($ruleFromCache);
                $this->request->setData($ruleFromCache);
                return $url;
            }
        }
        
        // 从缓存池读取 URL 缓存
        $url = ($hasPreviewTheme || $isFrontendRootRequest) ? null : $this->cache->get($this->url_cache_key);
        {
            # 如果后缀是静态文件后缀 .css,.js,.jpg,.png,.jpeg,.gif,.svg,.ico,.woff,.woff2,.eot,.ttf,.otf,.ttf2,.woff3,.mp4,.mp3,.m3u8,.webp
            $isStaticFile = $this->isStaticFile();
            if ($isStaticFile) {
                // 缓存未命中时取请求路径；`parser_url` 是「是否解析 URL」的布尔开关，不是路径。
                if (!\is_string($url) || $url === '') {
                    $url = $this->getStrippedUrlPath();
                }
                // 只接管模块代码静态（含 view 段）；其它带扩展名的路径继续走路由（RSS、动态 feed 等）。
                $isCodeStatic = \in_array(
                    \Weline\Framework\View\Data\DataInterface::dir,
                    \explode('/', \trim($url, '/')),
                    true
                );
                if ($isCodeStatic) {
                    try {
                        // StaticFile 会抛出 StaticFileException，由 Runtime 层统一处理
                        $this->StaticFile($url);
                    } catch (\Weline\Framework\Http\StaticFileException $e) {
                        // 静态文件响应异常，直接向上抛出由 Runtime 层处理
                        throw $e;
                    } catch (\ReflectionException|Exception $e) {
                        $this->request->getResponse()->noRouter();
                    }
                }
            }
            $ruleCache = $this->cache->get($this->rule_cache_key);
            [$ruleFromCache, $cachedGeneratedGetParams] = $this->normalizeRuleCache($ruleCache);
            // 修复：验证缓存的有效性，确保 rule 不为空且包含必要信息
            if (!$isFrontendRootRequest && PROD && $url && !empty($ruleFromCache)) {
                $this->url_cache_data = $url;
                $this->rule_cache_data = $ruleFromCache;
                $this->routerGeneratedGetParams = $cachedGeneratedGetParams;
                if (!empty($this->routerGeneratedGetParams)) {
                    $this->applyRouterGeneratedGetParams();
                }
                # 将规则设置到请求类
                $this->request->setRule($ruleFromCache);
                $this->request->setData($ruleFromCache);
            } else {
                $this->routerGeneratedGetParams = [];
                $url = $this->getStrippedUrlPath();
                # ----------事件：处理url之前 开始------------
                /**@var EventsManager $eventManager */
                $eventManager = ObjectManager::getInstance(EventsManager::class);
                /** @var DataObject $routerData */
                $routerData = new DataObject(['path' => $url, 'rule' => new DataObject()]);
                $originalGet = \w_env_get();
                $eventManager->dispatch('Weline_Framework_Router::process_uri_before', $routerData);
                $pathData = $routerData->getData('path');
                $url = is_string($pathData) ? $pathData : (string)($pathData ?? '');
                $ruleData = $routerData->getData('rule');
                if (!($ruleData instanceof DataObject)) {
                    $ruleDataArray = is_array($ruleData) ? $ruleData : [];
                    $ruleData = new DataObject($ruleDataArray);
                    $routerData->setData('rule', $ruleData);
                }
                /** @var DataObject $ruleData */
                $rule = $ruleData->getData();
                $this->routerGeneratedGetParams = $this->collectRouterGeneratedGetParams($originalGet);
                if (!empty($this->routerGeneratedGetParams)) {
                    $this->applyRouterGeneratedGetParams();
                }

                # 将规则设置到请求类
                $this->request->setRule($rule);
                $this->request->setData($rule);
                # ----------事件：处理url之前 结束------------

                $url = $this->normalizeUrlTail($url);
                
            }
        }
        return $url;
    }

    /**
     * @DESC         |api路由
     *
     * 参数区：
     *
     * @param string $url
     *
     * @return false|void
     * @throws Exception
     * @throws \ReflectionException
     */
    public function Api(string $url)
    {
        $url = $this->normalizeRouterUrlPathSegments($url);
        $is_api_admin = $this->request_area === \Weline\Framework\Controller\Data\DataInterface::type_api_BACKEND;

        if (!$is_api_admin && $this->isExternalBinQueryApiUrl($url)) {
            return $this->routeExternalBinQueryApi();
        }

        if (!$is_api_admin && $this->isFrontendQueryBinFpcLeafUrl($url)) {
            return $this->serveFrontendQueryBinFpcLeaf($url);
        }

        if (!$is_api_admin && $this->isFrontendQueryBinApiUrl($url)) {
            return $this->routeFrontendQueryBinApi();
        }

        if (!$is_api_admin && $this->isFrontendStreamApiUrl($url)) {
            return $this->routeFrontendStreamApi();
        }

        if (!$is_api_admin && $this->isFrontendCspPolicyApiUrl($url)) {
            return $this->routeFrontendCspPolicyApi();
        }

        if (!$is_api_admin && $this->isFrontendScopeBootstrapApiUrl($url)) {
            return $this->routeFrontendScopeBootstrapApi();
        }

        if ($is_api_admin && $this->isBackendFrameworkQueryApiUrl($url)) {
            return $this->routeBackendFrameworkQueryApi();
        }

        if ($is_api_admin) {
            $router_filepath = Env::path_BACKEND_REST_API_ROUTER_FILE;
        } else {
            // 检测api路由
            $router_filepath = Env::path_FRONTEND_REST_API_ROUTER_FILE;
        }
        if (file_exists($router_filepath)) {
            $routers = self::loadGeneratedRouterFile($router_filepath);
            $requestMethod = strtoupper((string)($this->request->getMethod() ?: 'GET'));
            $matchedRouter = self::matchGeneratedRouterEntry($router_filepath, $routers, $url, $requestMethod, 'index/index');
            // HEAD 请求应该回退到 GET 路由（HTTP 规范：HEAD 返回与 GET 相同的响应头）
            if ($matchedRouter !== null) {
                // 优先处理没有请求方法后缀的路由（如 save 而不是 save::POST），这样可以避免需要强制使用 postSave 这样的命名
                // 对于 HEAD 请求，如果没有专门的 HEAD 路由，则回退到 GET 路由
                $this->router = $matchedRouter;
                # 缓存路由结果
                $this->router['type'] = 'api';
                if (!$is_api_admin) {
                    $this->cache->set($this->_router_cache_key, $this->router);
                }
                return $this->route();
            }
        }
        // 如果是API后端请求，找不到路由就直接404
        if ($is_api_admin) {
            $this->request->getResponse()->noRouter();
        }
        return false;
    }

    private function isFrontendQueryBinApiUrl(string $url): bool
    {
        return \Weline\Framework\Http\Fpc\QueryBinFpcPath::isPlainQueryBinPath($url);
    }

    private function isFrontendQueryBinFpcLeafUrl(string $url): bool
    {
        return \Weline\Framework\Http\Fpc\QueryBinFpcPath::isFpcLeafPath($url);
    }

    /**
     * Cold-disk short path for …/query-bin/~fpc/{rel}/~q/{sha} — no postIndex/handshake.
     */
    private function serveFrontendQueryBinFpcLeaf(string $url)
    {
        $parsed = \Weline\Framework\Http\Fpc\QueryBinFpcPath::parseFpcLeaf($url);
        $response = $this->request->getResponse();
        if ($parsed === null) {
            $response->noRouter();

            return false;
        }
        $host = \strtolower((string)$this->request->getServer('HTTP_HOST'));
        if ($host === '') {
            $host = \strtolower((string)$this->request->getServer('SERVER_NAME'));
        }
        $hit = \Weline\Framework\Http\Fpc\FpcHtmlDiskStore::readBqByStorefrontRel(
            $host,
            $parsed['storefront_rel'],
            $parsed['sha'],
        );
        if ($hit === null) {
            $response->setHttpResponseCode(404);
            $response->setHeader('Content-Type', 'application/x-weline-query-bin');
            $response->setHeader('X-Weline-Fpc-Source', 'bq-disk-miss');
            $response->setBody('')->send();

            return true;
        }
        $response->setHttpResponseCode(200);
        $response->setHeader('Content-Type', 'application/x-weline-query-bin');
        $response->setHeader('X-Weline-FPC', 'HIT');
        $response->setHeader('X-Weline-Fpc-Source', 'bq-disk');
        $response->setHeader('Cache-Control', 'public, max-age=60');
        if (($hit['encoding'] ?? null) === 'br') {
            $response->setHeader('Content-Encoding', 'br');
        }
        $response->setBody((string)$hit['body'])->send();

        return true;
    }

    private function isFrontendStreamApiUrl(string $url): bool
    {
        $normalized = \strtolower(\trim($url, '/'));
        $restFrontendPrefix = \strtolower(\trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/'));
        $prefixedStream = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/framework/stream' : '';

        return $normalized === 'framework/stream'
            || $normalized === 'api/framework/stream'
            || ($prefixedStream !== '' && $normalized === $prefixedStream);
    }

    private function isFrontendCspPolicyApiUrl(string $url): bool
    {
        $normalized = \strtolower(\trim($url, '/'));
        $restFrontendPrefix = \strtolower(\trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/'));
        $prefixed = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/framework/csp-policy' : '';
        $prefixedCompact = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/framework/csppolicy' : '';

        return $normalized === 'framework/csp-policy'
            || $normalized === 'framework/csppolicy'
            || $normalized === 'api/framework/csp-policy'
            || $normalized === 'api/framework/csppolicy'
            || ($prefixed !== '' && $normalized === $prefixed)
            || ($prefixedCompact !== '' && $normalized === $prefixedCompact);
    }

    private function isFrontendScopeBootstrapApiUrl(string $url): bool
    {
        $normalized = \strtolower(\trim($url, '/'));
        $restFrontendPrefix = \strtolower(\trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/'));
        $prefixed = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/frontend/scope-bootstrap' : '';
        $prefixedCompact = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/frontend/scopebootstrap' : '';

        return $normalized === 'frontend/scope-bootstrap'
            || $normalized === 'frontend/scopebootstrap'
            || $normalized === 'api/frontend/scope-bootstrap'
            || $normalized === 'api/frontend/scopebootstrap'
            || ($prefixed !== '' && $normalized === $prefixed)
            || ($prefixedCompact !== '' && $normalized === $prefixedCompact);
    }

    private function isExternalBinQueryApiUrl(string $url): bool
    {
        $normalized = \strtolower(\trim($url, '/'));
        $restFrontendPrefix = \strtolower(\trim((string)(Env::getAreaRoutePrefix('rest_frontend') ?: 'api'), '/'));
        $prefixedBinQuery = $restFrontendPrefix !== '' ? $restFrontendPrefix . '/bin/query' : '';

        return $normalized === 'bin/query'
            || ($prefixedBinQuery !== '' && $normalized === $prefixedBinQuery);
    }

    private function isBackendFrameworkQueryApiUrl(string $url): bool
    {
        $normalized = \strtolower(\trim($url, '/'));
        $restBackendPrefix = \strtolower(\trim((string)(Env::getAreaRoutePrefix('rest_backend') ?: 'api_admin'), '/'));

        if ($restBackendPrefix !== '' && \str_starts_with($normalized, $restBackendPrefix . '/')) {
            $normalized = \substr($normalized, \strlen($restBackendPrefix) + 1);
        }

        return $normalized === 'framework/query'
            || $normalized === 'rest/v1/framework/query'
            || $normalized === 'framework/rest/v1/query';
    }

    private function routeBackendFrameworkQueryApi()
    {
        $this->router = [
            'module' => 'Weline_Backend',
            'module_path' => APP_CODE_PATH . 'Weline' . DS . 'Backend' . DS,
            'router' => 'framework',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_BACKEND,
                'name' => \Weline\Backend\Controller\Api\Query::class,
                'controller_name' => 'Query',
                'method' => 'postIndex',
                'request_method' => 'POST',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    private function routeExternalBinQueryApi()
    {
        $this->router = [
            'module' => 'Weline_Frontend',
            'module_path' => APP_CODE_PATH . 'Weline' . DS . 'Frontend' . DS,
            'router' => 'framework',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                'name' => \Weline\Frontend\Controller\Api\BinQuery::class,
                'controller_name' => 'BinQuery',
                'method' => 'postIndex',
                'request_method' => 'POST',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    private function routeFrontendQueryBinApi()
    {
        $this->router = [
            'module' => 'Weline_Frontend',
            'module_path' => APP_CODE_PATH . 'Weline' . DS . 'Frontend' . DS,
            'router' => 'framework',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                'name' => \Weline\Frontend\Controller\Api\QueryBin::class,
                'controller_name' => 'QueryBin',
                'method' => 'postIndex',
                'request_method' => 'POST',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    private function routeFrontendStreamApi()
    {
        $this->router = [
            'module' => 'Weline_Frontend',
            'module_path' => APP_CODE_PATH . 'Weline' . DS . 'Frontend' . DS,
            'router' => 'framework',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                'name' => \Weline\Frontend\Controller\Api\Stream::class,
                'controller_name' => 'Stream',
                'method' => 'getIndex',
                'request_method' => 'GET',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    private function routeFrontendCspPolicyApi()
    {
        $this->router = [
            'module' => Env::MODULE_FRAMEWORK,
            'module_path' => Env::framework_code_path,
            'router' => 'framework',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                'name' => \Weline\Framework\Controller\Api\CspPolicy::class,
                'controller_name' => 'CspPolicy',
                'method' => 'getIndex',
                'request_method' => 'GET',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    private function routeFrontendScopeBootstrapApi()
    {
        $this->router = [
            'module' => 'Weline_Frontend',
            'module_path' => APP_CODE_PATH . 'Weline' . DS . 'Frontend' . DS,
            'router' => 'frontend',
            'class' => [
                'area' => \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                'name' => \Weline\Frontend\Controller\Api\ScopeBootstrap::class,
                'controller_name' => 'ScopeBootstrap',
                'method' => 'postIndex',
                'request_method' => 'POST',
            ],
            'type' => 'api',
        ];

        return $this->route();
    }

    public static function resetGeneratedRouterFileCache(): void
    {
        self::$generatedRouterFileCache = [];
        self::$generatedRouterFileMtimes = [];
        self::$generatedRouterFileFrozen = [];
        self::$generatedRouterLookupCache = [];
    }

    public static function preloadGeneratedRouterFiles(): void
    {
        foreach (Env::router_files_PATH as $routerFilepath) {
            self::loadGeneratedRouterFile($routerFilepath);
        }
    }

    public static function snapshotGeneratedRouterFiles(): void
    {
        $paths = Env::router_files_PATH;
        $total = \count($paths);
        $printing = null;
        if (\PHP_SAPI === 'cli' && $total > 0) {
            try {
                $printing = \Weline\Framework\Manager\ObjectManager::getInstance(
                    \Weline\Framework\Output\Cli\Printing::class
                );
            } catch (\Throwable) {
                $printing = null;
            }
        }

        $index = 0;
        foreach ($paths as $routerFilepath) {
            $index++;
            if ($printing !== null) {
                $printing->note(__(
                    '   - 路由快照 [%{i}/%{total}]：%{file}…',
                    ['i' => $index, 'total' => $total, 'file' => \basename((string)$routerFilepath)]
                ));
                if (\defined('STDOUT') && \is_resource(\STDOUT)) {
                    \fflush(\STDOUT);
                }
            }
            if (!is_file($routerFilepath)) {
                continue;
            }

            try {
                $routers = CompiledPhpRegistry::load($routerFilepath) ?? [];
            } catch (\Throwable) {
                continue;
            }

            if (!is_array($routers)) {
                $routers = [];
            }

            if ($routers === []) {
                self::deleteGeneratedRouterSnapshot($routerFilepath);
                continue;
            }

            self::writeGeneratedRouterSnapshot($routerFilepath, $routers);
        }
    }

    private static function loadGeneratedRouterFile(string $routerFilepath): array
    {
        $persistentRuntime = Runtime::isPersistent();
        $cachedRouters = self::$generatedRouterFileCache[$routerFilepath] ?? [];
        $hasCacheEntry = \array_key_exists($routerFilepath, self::$generatedRouterFileCache);
        $hasCachedRouters = $persistentRuntime && $cachedRouters !== [];

        if ($persistentRuntime && $hasCachedRouters) {
            // 常驻 Worker 也必须跟随路由文件更新：setup:upgrade 重写
            // generated/routers/*.php 后，旧实现在此直接返回进程缓存，
            // 导致整实例继续提供上一版路由（实测首页键缺失 → 全站 404，
            // 必须整实例重启才恢复）。stat 一次即可，代价可忽略。
            \clearstatcache(true, $routerFilepath);
            $persistentMtime = (int)(@\filemtime($routerFilepath) ?: 0);
            if ($persistentMtime > 0
                && $persistentMtime !== (self::$generatedRouterFileMtimes[$routerFilepath] ?? -1)
            ) {
                self::$generatedRouterFileFrozen[$routerFilepath] = false;
            } else {
                return $cachedRouters;
            }
        }

        if (!empty(self::$generatedRouterFileFrozen[$routerFilepath]) && $hasCachedRouters) {
            return $cachedRouters;
        }

        if (!is_file($routerFilepath)) {
            if ($hasCachedRouters) {
                self::$generatedRouterFileFrozen[$routerFilepath] = true;
                return $cachedRouters;
            }

            if ($persistentRuntime && self::shouldUseGeneratedRouterSnapshotFallback()) {
                $snapshotRouters = self::loadGeneratedRouterSnapshot($routerFilepath);
                if ($snapshotRouters !== []) {
                    self::$generatedRouterFileCache[$routerFilepath] = $snapshotRouters;
                    self::$generatedRouterFileMtimes[$routerFilepath] = 0;
                    self::$generatedRouterFileFrozen[$routerFilepath] = true;
                    return $snapshotRouters;
                }
            }

            if (!$persistentRuntime) {
                self::$generatedRouterFileCache[$routerFilepath] = [];
                self::$generatedRouterFileMtimes[$routerFilepath] = 0;
                unset(self::$generatedRouterLookupCache[$routerFilepath]);
            }
            return [];
        }

        $mtime = (int)(@\filemtime($routerFilepath) ?: 0);
        if (!$hasCacheEntry
            || (self::$generatedRouterFileMtimes[$routerFilepath] ?? -1) !== $mtime
            || ($persistentRuntime && $cachedRouters === [])
        ) {
            try {
                if (!$persistentRuntime
                    && $hasCacheEntry
                    && (self::$generatedRouterFileMtimes[$routerFilepath] ?? -1) !== $mtime
                ) {
                    CompiledPhpRegistry::forgetForTests($routerFilepath);
                }
                $routers = CompiledPhpRegistry::load($routerFilepath) ?? [];
            } catch (\Throwable $throwable) {
                if ($hasCachedRouters) {
                    self::$generatedRouterFileFrozen[$routerFilepath] = true;
                    return $cachedRouters;
                }

                if ($persistentRuntime && self::shouldUseGeneratedRouterSnapshotFallback()) {
                    $snapshotRouters = self::loadGeneratedRouterSnapshot($routerFilepath);
                    if ($snapshotRouters !== []) {
                        self::$generatedRouterFileCache[$routerFilepath] = $snapshotRouters;
                        self::$generatedRouterFileMtimes[$routerFilepath] = $mtime;
                        self::$generatedRouterFileFrozen[$routerFilepath] = true;
                        return $snapshotRouters;
                    }
                }

                throw $throwable;
            }

            $routers = \is_array($routers) ? $routers : [];
            if ($routers === [] && $hasCachedRouters) {
                self::$generatedRouterFileFrozen[$routerFilepath] = true;
                return $cachedRouters;
            }
            if ($routers === [] && $persistentRuntime) {
                if (self::shouldUseGeneratedRouterSnapshotFallback()) {
                    $snapshotRouters = self::loadGeneratedRouterSnapshot($routerFilepath);
                    if ($snapshotRouters !== []) {
                        self::$generatedRouterFileCache[$routerFilepath] = $snapshotRouters;
                        self::$generatedRouterFileMtimes[$routerFilepath] = $mtime;
                        self::$generatedRouterFileFrozen[$routerFilepath] = true;
                        return $snapshotRouters;
                    }
                }

                unset(
                    self::$generatedRouterFileCache[$routerFilepath],
                    self::$generatedRouterFileMtimes[$routerFilepath],
                    self::$generatedRouterFileFrozen[$routerFilepath],
                    self::$generatedRouterLookupCache[$routerFilepath]
                );
                return [];
            }

            self::$generatedRouterFileCache[$routerFilepath] = $routers;
            self::$generatedRouterFileMtimes[$routerFilepath] = $mtime;
            if ($persistentRuntime) {
                self::$generatedRouterFileFrozen[$routerFilepath] = true;
                self::writeGeneratedRouterSnapshot($routerFilepath, $routers);
            }
            unset(self::$generatedRouterLookupCache[$routerFilepath]);
        }

        return self::$generatedRouterFileCache[$routerFilepath];
    }

    private static function shouldUseGeneratedRouterSnapshotFallback(): bool
    {
        if (Runtime::isPersistent()) {
            return true;
        }

        $processDir = VAR_DIR . 'process' . DS;

        return is_file($processDir . 'setup_upgrade.lock')
            || is_file($processDir . 'setup_upgrade_recollect.flag');
    }

    private static function loadGeneratedRouterSnapshot(string $routerFilepath): array
    {
        $snapshotFile = self::getGeneratedRouterSnapshotFile($routerFilepath);
        if (!is_file($snapshotFile)) {
            return [];
        }

        try {
            $routers = CompiledPhpRegistry::load($snapshotFile);
        } catch (\Throwable) {
            return [];
        }

        return is_array($routers) ? $routers : [];
    }

    private static function writeGeneratedRouterSnapshot(string $routerFilepath, array $routers): void
    {
        if ($routers === []) {
            self::deleteGeneratedRouterSnapshot($routerFilepath);
            return;
        }

        $snapshotFile = self::getGeneratedRouterSnapshotFile($routerFilepath);
        $snapshotDir = dirname($snapshotFile);
        if (!is_dir($snapshotDir) && !@mkdir($snapshotDir, 0755, true) && !is_dir($snapshotDir)) {
            return;
        }

        $tmpFile = $snapshotFile . '.' . getmypid() . '.tmp';
        $fh = @fopen($tmpFile, 'wb');
        if ($fh === false) {
            return;
        }

        fwrite($fh, "<?php return [\n");
        $first = true;
        foreach ($routers as $key => $value) {
            if (!$first) {
                fwrite($fh, ",\n");
            }
            $first = false;
            fwrite($fh, var_export($key, true) . ' => ' . var_export($value, true));
        }
        fwrite($fh, "\n];\n");
        fclose($fh);

        @unlink($snapshotFile);
        @rename($tmpFile, $snapshotFile);
        if (is_file($tmpFile)) {
            @unlink($tmpFile);
        }
    }

    private static function deleteGeneratedRouterSnapshot(string $routerFilepath): void
    {
        $snapshotFile = self::getGeneratedRouterSnapshotFile($routerFilepath);
        if (is_file($snapshotFile)) {
            @unlink($snapshotFile);
        }
    }

    private static function getGeneratedRouterSnapshotFile(string $routerFilepath): string
    {
        return VAR_DIR . 'cache' . DS . self::GENERATED_ROUTER_SNAPSHOT_DIR
            . DS . sha1($routerFilepath) . '-' . basename($routerFilepath);
    }

    private static function matchGeneratedRouterEntry(
        string $routerFilepath,
        array $routers,
        string $url,
        string $requestMethod,
        string $defaultRoute
    ): ?array {
        $index = self::getGeneratedRouterLookupIndex($routerFilepath, $routers);
        $requestMethod = \strtoupper($requestMethod ?: 'GET');
        $fallbackMethod = $requestMethod === 'HEAD' ? 'GET' : null;
        $paths = [$url];
        if ($url === '' && $defaultRoute !== '') {
            $paths[] = $defaultRoute;
        }

        foreach ($paths as $path) {
            $routesForPath = $index[$path] ?? null;
            if ($routesForPath === null) {
                continue;
            }
            if (isset($routesForPath['*'])) {
                return $routesForPath['*'];
            }
            if (isset($routesForPath[$requestMethod])) {
                return $routesForPath[$requestMethod];
            }
            if ($fallbackMethod !== null && isset($routesForPath[$fallbackMethod])) {
                return $routesForPath[$fallbackMethod];
            }
        }

        return null;
    }

    private static function getGeneratedRouterLookupIndex(string $routerFilepath, array $routers): array
    {
        if (isset(self::$generatedRouterLookupCache[$routerFilepath])) {
            return self::$generatedRouterLookupCache[$routerFilepath];
        }

        $index = [];
        foreach ($routers as $routeKey => $router) {
            if (!\is_string($routeKey) || !\is_array($router)) {
                continue;
            }

            $path = $routeKey;
            $method = '*';
            $methodSeparator = \strrpos($routeKey, '::');
            if ($methodSeparator !== false) {
                $path = \substr($routeKey, 0, $methodSeparator);
                $method = \strtoupper(\substr($routeKey, $methodSeparator + 2));
            }

            $index[$path][$method] = $router;

            // 首页/控制器默认动作的等价键：注册侧允许把末尾 index 折叠成空串或
            // 单段（'' / 'index'），请求侧也可能按 'index/index' 处理。三者在
            // 语义上是同一条路由，索引必须全部可命中，否则首页 404。
            if ($path === '' || $path === 'index') {
                foreach (['' => true, 'index' => true, 'index/index' => true] as $alias => $_) {
                    if ($alias === $path) {
                        continue;
                    }
                    $index[$alias][$method] = $router;
                }
            }
        }

        return self::$generatedRouterLookupCache[$routerFilepath] = $index;
    }

    /**
     * 将 path 各段规范为与路由表一致的「小写 + 连字符」形式（PC 与 REST API 路由表均如此注册）。
     *
     * 路由注册（Module\Helper\Data）把控制器/动作从 PascalCase、camelCase 转为连字符；
     * 若对整段 URL 先 strtolower，会抹掉 aiSiteAgent 中的大写边界，无法匹配 ai-site-agent。
     */
    private function normalizeRouterUrlPathSegments(string $url): string
    {
        $url = trim($url, '/');
        if ($url === '') {
            return '';
        }
        $segments = explode('/', $url);
        foreach ($segments as $i => $segment) {
            if ($segment === '') {
                continue;
            }
            $s = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $segment) ?? $segment;
            $s = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1-$2', $s) ?? $s;
            $segments[$i] = strtolower($s);
        }

        return implode('/', $segments);
    }

    /**
     * @DESC         |方法描述
     *
     * 参数区：
     *
     * @param string $url
     *
     * @return false|void
     * @throws Exception
     * @throws \ReflectionException
     */
    public function Pc(string $url)
    {
        $url = $this->normalizeRouterUrlPathSegments($url);
        $is_pc_admin = $this->request_area === \Weline\Framework\Controller\Data\DataInterface::type_pc_BACKEND;
        if (!$is_pc_admin && $this->isExternalBinQueryApiUrl($url)) {
            return $this->routeExternalBinQueryApi();
        }
        // 检测api路由区域
        if ($is_pc_admin) {
            $router_filepath = Env::path_BACKEND_PC_ROUTER_FILE;
        } else {
            $router_filepath = Env::path_FRONTEND_PC_ROUTER_FILE;
        }
        try {
            $routers = self::loadGeneratedRouterFile($router_filepath);
        } catch (\Throwable $includeE) {
            throw $includeE;
        }
        $requestMethod = strtoupper((string)($this->request->getMethod() ?: 'GET'));
        // HEAD 请求应该回退到 GET 路由（HTTP 规范：HEAD 返回与 GET 相同的响应头）
        // 处理空路径：后台请求使用 'admin' 作为默认路由，前端请求使用 'index/index'
        $defaultRoute = $is_pc_admin ? 'admin' : 'index/index';

        // URL 已经正确保留了 admin/ 前缀（如 admin/login），不再需要 adminPrefixedUrl 补丁
        $matchedRouter = self::matchGeneratedRouterEntry($router_filepath, $routers, $url, $requestMethod, $defaultRoute);
        if ($matchedRouter !== null) {
            // 优先处理没有请求方法后缀的路由（如 save 而不是 save::POST），这样可以避免需要强制使用 postSave 这样的命名
            // 对于 HEAD 请求，如果没有专门的 HEAD 路由，则回退到 GET 路由
            $this->router = $matchedRouter;
            
            # 缓存路由结果
            $this->router['type'] = 'pc';
            if (!$is_pc_admin) {
                $this->cache->set($this->_router_cache_key, $this->router);
            }

            return $this->route();
        }
        // 如果是PC后端请求，找不到路由就直接404
        if ($is_pc_admin) {
            // 诊断日志：记录后台路由 404 的关键信息，便于排查间歇性 404 问题
            w_log_warning('[Router 404] Backend route not found | URL: ' . $url 
                . ' | Method: ' . ($requestMethod ?? 'GET')
                . ' | REQUEST_URI: ' . (\w_env('request.uri', '(empty)'))
                . ' | WELINE_AREA: ' . (\w_env('area', '(empty)'))
                . ' | is_backend: ' . ($this->is_backend ? 'true' : 'false')
                . ' | area_router: ' . ($this->area_router ?? '(empty)')
                . ' | router_file: ' . ($router_filepath ?? '(empty)')
                . ' | file_exists: ' . (isset($router_filepath) && is_file($router_filepath) ? 'true' : 'false')
            );
            $this->request->getResponse()->noRouter();
        }

        return false;
    }

    /**
     * 输出调用方已解析并限定在自身根目录内的磁盘文件（模块 statics、pub/static、媒体等）。
     *
     * `StaticFile()` 的 `$is_media` 只解析媒体根；其它根的预路由处理器须先把请求路径
     * 解析成真实文件再交给本方法，禁止把 BP 相对路径借媒体模式拼接。
     *
     * @throws \Weline\Framework\Http\ResponseTerminateException 200/304 文件响应
     */
    public function serveStaticFile(string $filename, string $url): never
    {
        Cookie::static_file();
        if (!\is_file($filename)) {
            $this->request->getResponse()->noRouter();
        }
        // 静态公共面统一口径（唯一权威：Framework\Deploy\StaticPublicSurface）。
        //
        // 传输层 `worker(_ssl).php::handleStaticFile()` 的扩展名白名单只是
        // 「快路径」——不匹配时它 `return null`，请求会落到这里。若此处不设防，
        // 「传输层不接管」就会被当成「允许」，而原本唯一的守卫是
        // 「路径含 view」，随后 `file_get_contents()` 原样回吐。
        // 实测（纯 WLS、不经 nginx）：`/static/.../view/statics/x.php`
        // → 200 `text/x-php`，PHP 源码泄露。故此处必须执行完整口径。
        if (!\Weline\Framework\Deploy\StaticPublicSurface::isServableFile($filename)) {
            $this->request->getResponse()->noRouter();
        }

        $fileModificationTime = gmdate('D, d M Y H:i:s', filemtime($filename)) . ' GMT';
        $ifModifiedSince = $this->getRequestHeaderValue($this->getRequestHeaders(), 'If-Modified-Since');
        if ($ifModifiedSince === $fileModificationTime) {
            $response304 = (new Response(true))
                ->setHeaders($this->buildCacheHeaders($fileModificationTime, $filename, $url))
                ->setHttpResponseCode(304)
                ->setBody('');
            throw new \Weline\Framework\Http\ResponseTerminateException($response304);
        }

        $cacheHeaders = $this->buildCacheHeaders($fileModificationTime, $filename, $url);

        $filename_arr = explode('.', $filename);
        $file_ext = end($filename_arr);
        if ($file_ext === 'css') {
            $mime_type = 'text/css';
        } elseif ($file_ext === 'js') {
            $mime_type = 'text/javascript';
        } elseif (\strtolower((string)$file_ext) === 'm4a') {
            // finfo 常把 m4a 报成 video/mp4；音频直出统一 audio/mp4 便于 <audio> 播放
            $mime_type = 'audio/mp4';
        } elseif (\strtolower((string)$file_ext) === 'aac') {
            $mime_type = 'audio/aac';
        } else {
            try {
                $fi = new \finfo(FILEINFO_MIME_TYPE);
                $mime_type = $fi->file($filename);
            } catch (\Throwable) {
                // fileinfo 非必需扩展：缺失时退到魔数嗅探，避免静态直出 500
                $mime_type = \Weline\Framework\System\File\MimeSniffer::sniffFile($filename);
            }
        }

        $responseHeaders = array_merge($cacheHeaders, [
            'Content-Type' => $mime_type,
            'Content-Length' => (string)\filesize($filename),
        ]);

        $fileResponse = (new Response(true))
            ->setHeaders($responseHeaders)
            ->setHttpResponseCode(200)
            ->setBody((string)\file_get_contents($filename));
        throw new \Weline\Framework\Http\ResponseTerminateException($fileResponse);
    }

    /**
     * @DESC         |返回开发静态文件
     *
     * 参数区：
     *
     * @param string $url 模块静态 URL（相对 app/code），`$is_media` 时为媒体 URL（只解析媒体根）
     * @param bool $is_media
     * @return mixed
     * @throws Exception
     * @throws \ReflectionException
     * @throws \Weline\Framework\Http\StaticFileException 静态文件响应
     */
    public function StaticFile(string &$url, bool $is_media = false): mixed
    {
        # 卸载Cookie
        Cookie::static_file();
        $urlPath = (string)\parse_url(\str_replace('\\', '/', $url), PHP_URL_PATH);
        if (\in_array('..', \explode('/', $urlPath), true) || \str_contains($urlPath, "\0")) {
            $this->request->getResponse()->noRouter();
        }
        if ($is_media) {
            $filename = \Weline\Framework\App\DirectoryList::mediaAbsoluteFromUrlPath($url);
            $filename = str_replace('/', DS, $filename);
            $filename = str_replace(DS . DS, DS, $filename);
        } else {
            $filename = APP_CODE_PATH . trim($url, DS);
            $filename = str_replace('/', DS, $filename);
            # 修复静态资源路径\\ 或者 // 等错误路径修复
            $filename = str_replace(DS . DS, DS, $filename);
        }

        // 阻止读取其他文件
        if (!$is_media && !str_contains($filename, \Weline\Framework\View\Data\DataInterface::dir)) {
            $this->request->getResponse()->noRouter();
        }
        if (!is_file($filename)) {
            # PSR-4 模块目录可能大写（Framework/View），静态 URL 约定小写 view：补一次大小写变体
            $viewVariant = \str_replace(DS . 'view' . DS, DS . 'View' . DS, $filename);
            if ($viewVariant !== $filename && is_file($viewVariant)) {
                $filename = $viewVariant;
            }
        }
        if (!is_file($filename)) {
            # 检测vendor目录的组件文件 
            $filename = VENDOR_PATH . trim($url, DS);
            if (!is_file($filename)) {
                # 检测vendor目录的组件文件
                $split_array = explode('/', trim($url, '/'));
                $module = array_shift($split_array) . '_' . array_shift($split_array);
                $base_path = (string)(Env::getInstance()->getModuleInfo($module)['base_path'] ?? '');
                if ($base_path !== '') {
                    $filename = $base_path . trim(implode('/', $split_array), DS);
                    $filename = str_replace('/', DS, $filename);
                }
            }
        }
        if (is_file($filename)) {
            $this->serveStaticFile($filename, $url);
        }
        // 文件不存在：后缀为 .css/.js 时返回 404 + 对应 MIME，避免浏览器 MIME 严格检查报错
        $url_path = preg_replace('/\?.*/', '', str_replace('\\', '/', trim($url, '/')));
        $seg = explode('.', $url_path);
        $ext = strtolower($seg[count($seg) - 1] ?? '');
        if ($ext === 'css') {
            $response404Css = (new Response(true))
                ->setHeader('Content-Type', 'text/css; charset=utf-8')
                ->setHttpResponseCode(404)
                ->setBody('');
            throw new \Weline\Framework\Http\ResponseTerminateException($response404Css);
        }
        if ($ext === 'js' || $ext === 'mjs') {
            $response404Js = (new Response(true))
                ->setHeader('Content-Type', 'text/javascript; charset=utf-8')
                ->setHttpResponseCode(404)
                ->setBody('');
            throw new \Weline\Framework\Http\ResponseTerminateException($response404Js);
        }
        return false;
    }

    private function getRequestHeaders(): array
    {
        if (\function_exists('getallheaders')) {
            $headers = \getallheaders();
            if (\is_array($headers)) {
                return $headers;
            }
        }

        if (\method_exists($this->request, 'getHeaders')) {
            $headers = $this->request->getHeaders();
            if (\is_array($headers)) {
                return $headers;
            }
        }

        $server = $this->request->getServer();
        if (!\is_array($server)) {
            return [];
        }

        $headers = [];
        foreach ($server as $key => $value) {
            if (!\is_string($key) || !\is_scalar($value)) {
                continue;
            }

            if (\str_starts_with($key, 'HTTP_')) {
                $headerName = \str_replace(' ', '-', \ucwords(\strtolower(\str_replace('_', ' ', \substr($key, 5)))));
                $headers[$headerName] = (string)$value;
                continue;
            }

            if ($key === 'CONTENT_TYPE') {
                $headers['Content-Type'] = (string)$value;
                continue;
            }

            if ($key === 'CONTENT_LENGTH') {
                $headers['Content-Length'] = (string)$value;
            }
        }

        return $headers;
    }

    private function getRequestHeaderValue(array $headers, string $name): string
    {
        foreach ($headers as $headerName => $value) {
            if (\strcasecmp((string)$headerName, $name) !== 0) {
                continue;
            }

            if (\is_array($value)) {
                return \implode(', ', \array_map('strval', $value));
            }

            return \is_scalar($value) ? (string)$value : '';
        }

        return '';
    }
    
    /**
     * 构建缓存响应头（不直接发送 header）
     * 
     * @param string $fileModificationTime 文件修改时间
     * @param string $filename 文件名
     * @return array 响应头数组
     */
    private function buildCacheHeaders(string $fileModificationTime, string $filename, string $requestPath = ''): array
    {
        $headers = [];
        $filename_arr = explode('.', $filename);
        $file_ext = end($filename_arr);
        
        // 根据环境设置缓存策略
        if (PROD) {
            $queryString = (string)($_SERVER['QUERY_STRING'] ?? '');
            $isStaticTree = \str_starts_with($requestPath, '/static/');
            $versioned = \Weline\Framework\Deploy\StaticPublicSurface::isVersionedStaticUrl($requestPath, $queryString);
            if ($isStaticTree && !$versioned) {
                // legacy /static/**：协商缓存，避免旧 FPC 引用被永久钉死
                $headers['Cache-Control'] = 'public, max-age=0, must-revalidate';
            } else {
                $headers['Cache-Control'] = 'public, max-age=31536000';
                $headers['Expires'] = gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT';
            }
        } else {
            // 开发环境：短缓存，方便调试
            $headers['Cache-Control'] = 'public, max-age=60';
            $headers['Expires'] = gmdate('D, d M Y H:i:s', time() + 60) . ' GMT';
        }
        
        $headers['Last-Modified'] = $fileModificationTime;
        
        return $headers;
    }


    public function getController(array $router): array
    {
        if ($this->is_backend) {
            return [
                $router['class']['name'] ?? '',
                $router['class']['method'] ?: 'index',
            ];
        }

        $controller_cache_controller_key = 'controller_cache_key_' . implode('_', $router['class']) . '_controller';
        $controller_cache_method_key = 'controller_cache_key_' . implode('_', $router['class']) . '_method';
        $dispatch = $this->cache->get($controller_cache_controller_key);
        $dispatch_method = $this->cache->get($controller_cache_method_key);
        if ($dispatch && $dispatch_method) {
            return [$dispatch, $dispatch_method];
        } else {
            $class_name = $router['class']['name'] ?? '';
            $method = $router['class']['method'] ?: 'index';
            $this->cache->set($controller_cache_method_key, $method);
            $this->cache->set($controller_cache_controller_key, $class_name);
            return [$class_name, $method];
        }
    }

    /**
     * @throws \ReflectionException
     * @throws Exception
     * @throws \Exception
     */
    public function route()
    {
        $routeProfileStart = \microtime(true);
        $routeProfileLast = $routeProfileStart;
        $profileUri = (string) (\w_env('full_request_uri', \w_env('request.uri', '')) ?? '');
        $routeProfile = [
            'uri' => $profileUri,
            'method' => (string)($this->request->getMethod() ?: ''),
            'area' => $this->request_area,
            'area_router' => $this->area_router,
            'backend' => $this->is_backend ? 1 : 0,
        ];
        $routeProfileMark = static function (string $name) use (&$routeProfile, &$routeProfileLast, $routeProfileStart): void {
            $now = \microtime(true);
            $deltaMs = \round(($now - $routeProfileLast) * 1000, 2);
            $routeProfile[$name . '_ms'] = $deltaMs;
            $routeProfileLast = $now;
            $routeProfile['elapsed_ms'] = \round(($now - $routeProfileStart) * 1000, 2);
            // Panel / lifecycle 细粒度：挂在 router_start 下，锁定 action/fpc/模板前各切片。
            if ($deltaMs > 0.0 && TraceGate::isArmed()) {
                TraceGate::recordSpan(
                    'router.route::' . $name,
                    $deltaMs,
                    'router',
                    'router_start',
                    [
                        'operation' => $name,
                        'stage' => (string)($routeProfile['stage'] ?? ''),
                        'module' => (string)($routeProfile['module'] ?? ''),
                        'controller' => (string)($routeProfile['controller'] ?? ''),
                        'action' => (string)($routeProfile['action'] ?? ''),
                    ]
                );
            }
        };
        // P0 观测切片（2026-12-01，pm W 裁决 GO）：把 TraceGate 相位表里的
        // theme.solidified.bake 聚合汇进 routeProfile——build_lock 结局的 SSR
        // 成本拆分（bake 占比 vs 纯渲染）是 P1-B null-intent inline bake 拆除与
        // P2-B SSR 治本两个立案裁决的直接输入。相位表与面板开关无关恒记录
        // （TraceGate::PHASE_TOTALS_KEY 契约），此处零新增测量成本。
        $routeProfileMergeBakePhase = static function () use (&$routeProfile): void {
            try {
                if (!\class_exists(RequestContext::class, false) || !RequestContext::isInitialized()) {
                    return;
                }
                $totals = RequestContext::get(TraceGate::PHASE_TOTALS_KEY, []);
                if (!\is_array($totals)) {
                    return;
                }
                $bake = $totals['theme.solidified.bake'] ?? null;
                if (\is_array($bake)) {
                    $routeProfile['solidify_bake_ms'] = (float)($bake['total_ms'] ?? 0.0);
                    $routeProfile['solidify_bake_count'] = (int)($bake['count'] ?? 0);
                }
            } catch (\Throwable) {
                // 观测字段绝不影响路由主链。
            }
        };
        $routeProfilePublish = static function (string $stage = 'return') use (&$routeProfile, $routeProfileStart, $routeProfileMergeBakePhase): void {
            $now = \microtime(true);
            $routeProfile['stage'] = $stage;
            $routeProfile['total_ms'] = \round(($now - $routeProfileStart) * 1000, 2);
            $routeProfileMergeBakePhase();
            if (\class_exists(RequestContext::class, false) && RequestContext::isInitialized()) {
                RequestContext::set('router.start.profile', $routeProfile);
            }
            // A4（批后窗口）：fast-fail/wait/soft-serve 结局豁免 100ms 慢日志阈值。
            // 争用路径全是亚毫秒/亚秒完成——阈值之下 wait_timeout(503壳)、wait_hit、
            // soft-serve 在 php_error.log 数学不可见，503 量化只能靠锁占用率推算。
            // 这三类结局正是容量与争用观测的核心信号，逐条记录代价极小（单行 json）。
            // 设 wls.performance.fpc_contention_perf_log=0 可回到纯阈值行为。
            $fpcOutcome = (string)($routeProfile['fpc'] ?? '');
            $alwaysLog = $fpcOutcome === 'wait_timeout'
                || $fpcOutcome === 'wait_hit'
                || $fpcOutcome === 'previous_generation_soft_serve'
                || \str_starts_with($fpcOutcome, 'render_fallback')
                || $fpcOutcome === 'stale_after_wait';
            if ($alwaysLog) {
                $alwaysLog = (bool)Env::get('wls.performance.fpc_contention_perf_log', true);
            }
            if (($routeProfile['total_ms'] ?? 0) >= 100.0 || $alwaysLog) {
                \error_log('[RouterPerf] route ' . \json_encode($routeProfile, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
            }
        };
        // 宽限等待耗尽后的统一接线：stale 软服务 / 租约接管 / 许可内回退渲染 /
        // 熔断（最后一道，仅真正饱和时返回等待壳）。返回非 null 即停止路由。
        $applyFpcFallbackDecision = function (array $decision, string $method) use (
            &$fpcBuildLock,
            &$fpcRenderPermit,
            &$fpcPermitMethod,
            &$fpcWaitTimeoutFallback,
            &$fpcWaitMs,
            &$routeProfile,
            $routeProfilePublish
        ): ?Response {
            $fpcWaitMs = (float)($decision['waited_ms'] ?? $fpcWaitMs);
            if (($decision['response'] ?? null) !== null) {
                $this->is_match = true;
                $routeProfile['fpc'] = (string)($decision['outcome'] ?? 'wait_hit');
                $routeProfile['fpc_wait_ms'] = $fpcWaitMs;
                $routeProfilePublish('fpc_' . $routeProfile['fpc']);

                return $decision['response'];
            }
            if (($decision['lock'] ?? null) !== null) {
                $fpcBuildLock = $decision['lock'];
            }
            if (($decision['permit'] ?? null) !== null) {
                $fpcRenderPermit = $decision['permit'];
                $fpcPermitMethod = $method;
                $fpcWaitTimeoutFallback = true;
            }
            if (!empty($decision['circuit_open'])) {
                // 熔断：许可长时间不可得且构建者仍占锁 = 真正饱和/卡死。
                $routeProfile['fpc'] = 'wait_timeout';
                $routeProfile['fpc_wait_ms'] = $fpcWaitMs;
                $routeProfilePublish('fpc_wait_timeout');

                return $this->buildFpcWaitTimeoutResponse();
            }

            return null;
        };
        $routeProfileLogThrowable = static function (string $stage, \Throwable $e) use (&$routeProfile, $routeProfileMergeBakePhase): void {
            $routeProfileMergeBakePhase();
            $payload = $routeProfile;
            $payload['stage'] = $stage;
            $payload['exception_class'] = \get_class($e);
            $payload['exception_message'] = $e->getMessage();
            $payload['exception_file'] = $e->getFile();
            $payload['exception_line'] = $e->getLine();
            \error_log('[RouterError] route ' . \json_encode(
                $payload,
                \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR
            ));
        };
        // 安全检查：确保 router 存在且格式正确
        if (empty($this->router) || !\is_array($this->router)) {
            $this->request->getResponse()->noRouter();
            return '';
        }
        
        # 检测模块状态
        $module = $this->router['module'] ?? null;
        if (empty($module)) {
            $this->request->getResponse()->noRouter();
            return '';
        }
        
        if (!Env::getInstance()->getModuleStatus($module)) {
            $this->request->getResponse()->noRouter();
        }
        
        # 检查headers already sent 是否已发送
        # 页头阻止XSS
        $this->header_xss();

        $routerCacheEnabled = Env::get('cache.status.router_cache', 1);
        $frontendCacheEnabled = Env::get('cache.status.frontend_cache', 1);
        $fpcCoordinator = null;
        $fpcBuildLock = null;
        // 无副本/无 stale 时的私有渲染许可（并发上限，防 FPC 击穿）及其归属方法。
        $fpcRenderPermit = null;
        $fpcPermitMethod = 'GET';
        $fpcWaitTimeoutFallback = false;
        $fpcWaitMs = 0.0;

        try {
            if (!$this->is_backend && $routerCacheEnabled && $frontendCacheEnabled) {
                $fpcCoordinator = $this->getFullPageCacheCoordinator();
                if (!$fpcCoordinator->canServeCachedResponse($this->request->getMethod() ?: 'GET')) {
                    $fpcCoordinator = null;
                }
            }

            if ($fpcCoordinator !== null) {
                // 诊断：记录「查找」时刻的店面缓存上下文状态。若查找用的是「请求栅栏」
                // 的随机指纹，而「发布」用的是后来解析出的真实上下文，则两者键不同，
                // 命中率必然为 0——这正是延迟居高不下的直接原因。
                $probeContext = \Weline\Framework\Cache\StorefrontCacheKeyContext::current();
                $probeIdentity = RequestContext::scopeIdentity();
                FpcDiag::event('fpc_probe_context', [
                    'context_present' => $probeContext instanceof \Weline\Framework\Cache\StorefrontCacheKeyContext,
                    'context_cacheable' => $probeContext?->cacheable,
                    'context_failure_code' => $probeContext?->failureCode,
                    'context_fingerprint' => $probeContext instanceof \Weline\Framework\Cache\StorefrontCacheKeyContext
                        ? \substr($probeContext->cacheKeyFingerprint, 0, 16)
                        : null,
                    'request_scope_identity' => $probeIdentity instanceof \Weline\Framework\Runtime\ScopeIdentity,
                    'scope_kind' => $probeIdentity?->scopeKind,
                ]);

                $cachedResponse = $fpcCoordinator->getCachedResponse($this->request->getMethod() ?: 'GET');
                if ($cachedResponse !== null) {
                    $this->is_match = true;
                    $routeProfile['fpc'] = 'hit';
                    $routeProfilePublish('fpc_hit');
                    return $cachedResponse;
                }

                $previousGenerationSoftServe = null;
                if (Runtime::isPersistent()
                    && (bool)Env::get('wls.performance.fpc_serve_stale_before_build', true)
                ) {
                    $cachedResponse = $fpcCoordinator->getStaleCachedResponseForRebuild($this->request->getMethod() ?: 'GET');
                    if ($cachedResponse !== null) {
                        // Same-generation stale may short-circuit rebuild. Cross-generation
                        // soft-serve (homepage receipt 与 A1 全页面 slot 叶同族) must only
                        // cover readers while a new generation single-flight rebuild continues.
                        // 内容 TTL 已过的 STALE 同属「必须重建」族：Core 拿到重建锁就自己渲，
                        // 只有锁被 peer 占着才把旧页交给读者——否则 TTL 一到就永久 STALE。
                        if (\str_starts_with(
                            (string)$cachedResponse->getHeader('X-Weline-FPC-Source'),
                            'previous-generation'
                        ) || (string)$cachedResponse->getHeader('X-Weline-FPC-Expired') === '1') {
                            $previousGenerationSoftServe = $cachedResponse;
                        } else {
                            $this->is_match = true;
                            $routeProfile['fpc'] = 'stale_before_build';
                            $routeProfilePublish('fpc_stale_before_build');
                            return $cachedResponse;
                        }
                    }
                }

                $method = $this->request->getMethod() ?: 'GET';
                $fpcBuildLock = $fpcCoordinator->acquireBuildLock($method);
                if ($fpcBuildLock === null) {
                    // Readers must soft-serve previous-generation immediately while the
                    // single-flight peer rebuilds. Deferring that soft-serve until after
                    // fpc_build_wait_timeout_ms (often 60s) races Nginx/client upstream
                    // timeouts → browser 504, then refresh HIT/STALE (wait_miss stampede).
                    if ($previousGenerationSoftServe !== null) {
                        $this->is_match = true;
                        $routeProfile['fpc'] = 'previous_generation_soft_serve';
                        $routeProfilePublish('fpc_previous_generation_soft_serve');
                        return $previousGenerationSoftServe;
                    }

                    $canBuild = $fpcCoordinator->canBuildCachedResponse($method);
                    $lockBusy = $fpcCoordinator->isBuildLockBusy($method);

                    // Casual browsing must not park on a 15s peer-wait when nobody is
                    // publishing. Long waits / "准备中" pages are only for real
                    // single-flight contention (another Worker holds the build lock).
                    if ($lockBusy) {
                        if ($canBuild) {
                            $buildDecision = $fpcCoordinator->waitForPublishedResponseOrBuildLock($method);
                            $cachedResponse = $buildDecision['response'];
                            $fpcBuildLock = $buildDecision['lock'];
                        } else {
                            $cachedResponse = $fpcCoordinator->waitForPublishedResponse($method);
                        }
                        if ($cachedResponse !== null) {
                            $this->is_match = true;
                            $routeProfile['fpc'] = 'wait_hit';
                            $routeProfilePublish('fpc_wait_hit');
                            return $cachedResponse;
                        }
                        if ($fpcBuildLock === null) {
                            // A2 分层（批后窗口）：跨代 soft-serve 已在上方兜底——能走到这里的
                            // follower 没有任何陈旧副本可服务，此时有界等待 peer 发布优于
                            // 直接 503（一次 503 经 meta-refresh 放大 ~8 次全量重试）。
                            // 等待有界（默认 10s、硬上限 15s、fiber 让出不阻塞 worker），
                            // 且不恢复一般 peer-wait：仅锁被 peer 占有时进入，宽限服从
                            // no-peer-wait 大原则。设 0 可恢复纯 fast-fail 行为。
                            $graceMs = (int)Env::get('wls.performance.fpc_publish_grace_wait_ms', 10000);
                            if ($graceMs > 0 && $fpcCoordinator->isBuildLockBusy($method)) {
                                $graceDecision = $fpcCoordinator->pollForPublishedResponseOrBuildLock(
                                    $method,
                                    \max(500, \min(15000, $graceMs)),
                                    $canBuild
                                );
                                $fpcWaitMs = (float)($graceDecision['waited_ms'] ?? 0.0);
                                if ($graceDecision['response'] !== null) {
                                    $this->is_match = true;
                                    $routeProfile['fpc'] = 'wait_hit';
                                    $routeProfile['fpc_wait_ms'] = $fpcWaitMs;
                                    $routeProfilePublish('fpc_wait_hit_grace');
                                    return $graceDecision['response'];
                                }
                                if ($graceDecision['lock'] !== null) {
                                    $fpcBuildLock = $graceDecision['lock'];
                                }
                            }
                            if ($fpcBuildLock === null && $fpcCoordinator->isBuildLockBusy($method)) {
                                // 有界等待耗尽：stale 软服务 → 租约接管 → 许可内渲染。
                                // 只有熔断（真正饱和/卡死）才保留等待壳，绝不无条件 503。
                                $stopResponse = $applyFpcFallbackDecision(
                                    $this->resolveFpcFollowerFallback($fpcCoordinator, $method, $canBuild, $fpcWaitMs),
                                    $method
                                );
                                if ($stopResponse !== null) {
                                    return $stopResponse;
                                }
                            }
                            // Lock free again: fall through to SSR (with lock if acquired,
                            // otherwise private wait_miss render) instead of a wait page.
                        }
                    } elseif ($canBuild) {
                        // No publisher: retry acquire once (lost the initial race), then
                        // only enter a peer-wait if that peer now holds the lock.
                        $fpcBuildLock = $fpcCoordinator->acquireBuildLock($method);
                        if ($fpcBuildLock === null && $fpcCoordinator->isBuildLockBusy($method)) {
                            $buildDecision = $fpcCoordinator->waitForPublishedResponseOrBuildLock($method);
                            $cachedResponse = $buildDecision['response'];
                            $fpcBuildLock = $buildDecision['lock'];
                            if ($cachedResponse !== null) {
                                $this->is_match = true;
                                $routeProfile['fpc'] = 'wait_hit';
                                $routeProfilePublish('fpc_wait_hit');
                                return $cachedResponse;
                            }
                            if ($fpcBuildLock === null && $fpcCoordinator->isBuildLockBusy($method)) {
                                // A2 对称覆盖：初始 acquire 落败 + 锁易手竞态同样走有界宽限，
                                // 不给这条次路径留 fast-fail 缺口（语义与主分支完全一致）。
                                $graceMs = (int)Env::get('wls.performance.fpc_publish_grace_wait_ms', 10000);
                                if ($graceMs > 0) {
                                    $graceDecision = $fpcCoordinator->pollForPublishedResponseOrBuildLock(
                                        $method,
                                        \max(500, \min(15000, $graceMs)),
                                        true
                                    );
                                    $fpcWaitMs = (float)($graceDecision['waited_ms'] ?? 0.0);
                                    if ($graceDecision['response'] !== null) {
                                        $this->is_match = true;
                                        $routeProfile['fpc'] = 'wait_hit';
                                        $routeProfile['fpc_wait_ms'] = $fpcWaitMs;
                                        $routeProfilePublish('fpc_wait_hit_grace');
                                        return $graceDecision['response'];
                                    }
                                    if ($graceDecision['lock'] !== null) {
                                        $fpcBuildLock = $graceDecision['lock'];
                                    }
                                }
                                if ($fpcBuildLock === null) {
                                    $fpcBuildLock = $fpcCoordinator->acquireBuildLock($method);
                                }
                                if ($fpcBuildLock === null && $fpcCoordinator->isBuildLockBusy($method)) {
                                    $stopResponse = $applyFpcFallbackDecision(
                                        $this->resolveFpcFollowerFallback($fpcCoordinator, $method, true, $fpcWaitMs),
                                        $method
                                    );
                                    if ($stopResponse !== null) {
                                        return $stopResponse;
                                    }
                                }
                            }
                            if ($fpcBuildLock === null && $canBuild) {
                                $fpcBuildLock = $fpcCoordinator->acquireBuildLock($method);
                            }
                        }
                    }
                    // !lockBusy && !canBuild → private SSR fall-through (no empty peer-wait).
                }
            }
        
        # 方法体方法和请求方法不匹配时 禁止访问
        # HEAD 请求应该被允许访问 GET 方法的路由（HTTP 规范：HEAD 返回与 GET 相同的响应头）
        if ($fpcWaitTimeoutFallback) {
            // 保留回退渲染结局（含等待时长）供 A4 观测与压测统计；不能被下面的
            // wait_miss/build_lock 默认值覆盖，否则回退次数在日志里不可见。
            $routeProfile['fpc'] = 'render_fallback';
            $routeProfile['fpc_wait_ms'] = $fpcWaitMs;
        } else {
            $routeProfile['fpc'] = $fpcCoordinator === null ? 'disabled' : ($fpcBuildLock === null ? 'wait_miss' : 'build_lock');
        }
        $routeProfileMark('fpc_probe');
        // Shareable FPC SSR is the anonymous shell (login does not opt out): never Set-Cookie.
        // Non-shareable wait_miss still keeps normal Session/route cookies.
        if ($fpcCoordinator !== null) {
            $fpcMethodForCookie = $this->request->getMethod() ?: 'GET';
            if ($fpcBuildLock !== null) {
                SharedFpcSetCookieSuppress::arm('build_lock');
            } elseif ($fpcCoordinator->canBuildCachedResponse($fpcMethodForCookie)) {
                SharedFpcSetCookieSuppress::arm('anonymous_shareable_ssr');
            }
        }
        $routeMethod = $this->router['class']['request_method'] ?? '';
        $currentRequestMethod = $this->request->getMethod();
        if ('' !== $routeMethod) {
            // HEAD 请求可以访问 GET 路由
            $isHeadToGet = ($currentRequestMethod === 'HEAD' && $routeMethod === 'GET');
            if ($routeMethod !== $currentRequestMethod && !$isHeadToGet) {
                $this->request->getResponse()->noRouter();
            }
        }
        
        $this->request->setRouter($this->router);
        
        list($dispatch, $method) = $this->getController($this->router);
        $routeProfile['module'] = (string)($this->router['module'] ?? '');
        $routeProfile['controller'] = (string)$dispatch;
        $routeProfile['action'] = (string)$method;
        $routeProfileMark('controller_resolve');
        // 解析注解
        foreach (self::getControllerAttributeMetadata((string)$dispatch) as $attribute) {
            $dispatchAttribute = ObjectManager::getInstance($attribute['name'], $attribute['arguments']);
            if (method_exists($dispatchAttribute, 'execute')) {
                $result = $dispatchAttribute->execute();
                if ($result) {
                    $routeProfileMark('attribute_execute');
                    $routeProfilePublish('attribute_return');
                    return $this->resolveRequestScopedResponse($result, '');
                }
            }
        }
        $routeProfileMark('reflection_attrs');
        
        /**@var \Weline\Framework\Controller\Core $dispatch */
        $eventManager = ObjectManager::getInstance(EventsManager::class);
        $eventData = ['route' => $this];

        $traceArmed = TraceGate::isArmed();
        $t0 = $traceArmed ? microtime(true) : 0.0;
        if ($traceArmed) {
            TraceGate::pushCurrentParent('controller_chain::route_before');
        }
        $eventManager->dispatch('Weline_Framework_Router::route_before', $eventData);
        $routeProfileMark('route_before');
        if ($traceArmed) {
            TraceGate::popCurrentParent();
            TraceGate::recordSpan('controller_chain::route_before', (microtime(true) - $t0) * 1000, 'controller');
        }

        $traceArmed = TraceGate::isArmed();
        $t0 = $traceArmed ? microtime(true) : 0.0;
        $dispatch = ObjectManager::getInstance((string)$dispatch);
        $dispatch->__setModuleInfo($this->router);
        $routeProfileMark('controller_init');
        if ($traceArmed) {
            TraceGate::recordSpan('controller_chain::controller_init', (microtime(true) - $t0) * 1000, 'controller');
        }
        # 检测控制器方法
        if (!method_exists($dispatch, $method)) {
            $dispatch_class = $dispatch::class;
            throw new Exception(__('%{1}: 控制器方法 %{2} 不存在!', [$dispatch_class, $method]));
        }
        FiberOutputBuffer::beginCapture();

        // 将 action_execute 设为当前父节点，控制器内通过 TraceGate::recordSpan() 打的子 span 会挂到本节点下，便于拆分 1.x s 耗时
        $actionTraceArmed = TraceGate::isArmed();
        $actionSpanStart = $actionTraceArmed ? microtime(true) : 0.0;
        if ($actionTraceArmed) {
            TraceGate::pushCurrentParent('controller_chain::action_execute');
        }
        try {
            $result = call_user_func([$dispatch, $method], /*...$this->request->getParams()*/);
            $routeProfileMark('action_execute');
            // 检测是否是流式响应（SSE）- 如果是，直接返回，不进行后续处理
            // 仅依赖 headers_list 在部分 FPM 场景会失效，因此优先检查 SseContext 开关。
            if (SseContext::isSseEnabled()) {
                FiberOutputBuffer::discardCapture();
                $this->is_match = true;
                $routeProfilePublish('sse_context_return');
                return;
            }
            $currentHeaders = headers_list();
            $acceptHeader = strtolower((string)($this->request->getHeader('Accept') ?? ''));
            $isSseAcceptRequest = str_contains($acceptHeader, 'text/event-stream');
            foreach ($currentHeaders as $header) {
                if ($isSseAcceptRequest && stripos($header, 'Content-Type: text/event-stream') !== false) {
                    // 清理输出缓冲区并直接返回（流式响应已经发送）
                    FiberOutputBuffer::discardCapture();
                    $this->is_match = true;
                    $routeProfilePublish('sse_accept_return');
                    return;
                }
            }
            
            # ----------事件：route_after（控制器链路二层）------------
            $traceArmed = TraceGate::isArmed();
            $t0 = $traceArmed ? microtime(true) : 0.0;
            if ($traceArmed) {
                TraceGate::pushCurrentParent('controller_chain::route_after');
            }
            $resultData = new DataObject(['result' => $result, 'route' => $this]);
            $eventData = ['data' => $resultData];
            $eventManager->dispatch('Weline_Framework_Router::route_after', $eventData);
            $routeProfileMark('route_after');
            if ($traceArmed) {
                TraceGate::popCurrentParent();
                TraceGate::recordSpan('controller_chain::route_after', (microtime(true) - $t0) * 1000, 'controller');
            }
            // 获取输出缓冲区内容（控制器可能直接输出而不是返回）
            $output = FiberOutputBuffer::endCapture();
            $routeProfileMark('end_capture');
            // 如果控制器返回了结果，优先使用返回值；否则使用输出缓冲区内容
            $fpcHtml = !empty($result) ? (is_string($result) ? $result : $output) : $output;
            
            $response = $this->resolveRequestScopedResponse($result, $output);
            $fpcHtml = $response->getBody();
            $routeProfileMark('response_resolve');
        } catch (\Weline\Framework\Http\RedirectException $redirectEx) {
            // 重定向异常：直接重新抛出，让 WlsRuntime 处理
            // 异常情况下清理输出缓冲区
            FiberOutputBuffer::discardCapture();
            $routeProfilePublish('redirect_exception');
            throw $redirectEx;
        } catch (\Weline\Framework\Http\ResponseTerminateException $terminateEx) {
            // BUG-179（2026-11-30）：终止异常与重定向同族——是控制器主动结束响应的
            // 控制流（API JSON/文件下载/304），上游 worker 有专门豁免通道
            // （worker.php:7282）。此前落入通用 Throwable 分支被当错误记
            // [RouterError]+DebugLogger，生产实证 php_error.log 近 2MB 2297 条
            // RouterError 100% 是此类误报（status 200 的正常 API 响应），
            // 真错误被完全淹没。按 RedirectException 同型处理：不落错误账，直接上抛。
            FiberOutputBuffer::discardCapture();
            $routeProfilePublish('response_terminate');
            throw $terminateEx;
        } catch (\Exception $e) {
            // 异常情况下清理输出缓冲区
            FiberOutputBuffer::discardCapture();
            DebugLogger::logException($e);
            $routeProfileLogThrowable('exception', $e);
            $routeProfilePublish('exception');
            throw $e;
        } catch (\Throwable $e) {
            // 异常情况下清理输出缓冲区
            FiberOutputBuffer::discardCapture();
            DebugLogger::logThrowable($e);
            $routeProfileLogThrowable('throwable', $e);
            $routeProfilePublish('throwable');
            throw $e;
        } finally {
            // 用起点捕获的武装态配对：起点未武装时 $actionSpanStart=0.0，若此处改用
            // 当前 isArmed()（模板 perf 覆盖层可能在控制器内把 trace 武装），
            // 会记录 (microtime(true)-0.0)*1000 = epoch 级毫秒 ≈ 1.79e12 ms（56 年）。
            if ($actionTraceArmed) {
                TraceGate::popCurrentParent();
                TraceGate::recordSpan('controller_chain::action_execute', (microtime(true) - $actionSpanStart) * 1000, 'controller');
            }
        }

        $this->is_match = true;
        # 最后输出前 保证真实可靠的URL才进行缓存
        if (is_null($this->request->uri_cache_url_path_data)) {
            $this->request->cache->set($this->request->uri_cache_key, $this->request->getUri());
        }
        $routeProfileMark('uri_cache');
        
        // 后端请求不缓存，只缓存前端请求
        // 检查全页缓存是否启用（检查 router_cache 和 frontend_cache 配置）
        // 使用静态方法 Env::get()，使用点号分隔符访问嵌套配置
        $routerCacheEnabled = Env::get('cache.status.router_cache', 1);
        $frontendCacheEnabled = Env::get('cache.status.frontend_cache', 1);
        // 编辑器预览模式不写入全页缓存
        $isEditorMode = \w_env_get('editor_mode') !== null && (\w_env_get('editor_mode') === '1' || \w_env_get('editor_mode') === 'true');
        $skipCacheDerivedResponseWrites = isset($response)
            && $response instanceof Response
            && $this->shouldSkipFpcPublishForCachedControllerResponse($response);
        // 发布门槛：任一条件不满足都不会写入 FPC，且不产生任何告警。
        // 其中 $fpcBuildLock === null（锁被他人持有或 canBuildCachedResponse 未通过）
        // 会让本请求只做纯 SSR 而不发布——这正是「永远没有可命中的条目」的成因之一。
        FpcDiag::event('fpc_publish_gate', [
            'is_backend' => (bool)$this->is_backend,
            'editor_mode' => (bool)$isEditorMode,
            'router_cache_enabled' => (bool)$routerCacheEnabled,
            'frontend_cache_enabled' => (bool)$frontendCacheEnabled,
            'fpc_html_bytes' => \strlen((string)$fpcHtml),
            'coordinator_present' => $fpcCoordinator !== null,
            'build_lock_held' => $fpcBuildLock !== null,
            'skip_derived_writes' => (bool)$skipCacheDerivedResponseWrites,
        ]);
        if (
            !$this->is_backend
            && !$isEditorMode
            && $routerCacheEnabled
            && $frontendCacheEnabled
            && !empty($fpcHtml)
            && $fpcCoordinator !== null
            && $fpcBuildLock !== null
            && !$skipCacheDerivedResponseWrites
            && $fpcCoordinator->canPublishResponse($response, $this->request->getMethod() ?: 'GET')
        ) {
            // Publish after the response is on the wire (2026-11-04, user decision).
            //
            // publishResponse() writes the html-disk body, the shared FPC envelope,
            // the gzip/br variants and the derived URL index — measured multi-second
            // work on a 180KB storefront page, previously paid *inside* the request
            // while the client waited. The user's call: fire the build and return,
            // never let the response block on whether FPC succeeded.
            //
            // D-FW-21：锁在外层 finally 释放，drain 在 fiber 完成响应之后才执行——
            // 「锁释放 → 发布完成」全程由 publish-in-flight 标记覆盖（发布在途与
            // 锁占用同义，follower 进宽限/软服务而非重复重建）。publishResponse()
            // 自身 re-check canPublishResponse()，entry 已演进则降级为普通 miss。
            // A dropped task costs exactly one cache miss; a blocked Worker costs the site.
            if (\class_exists(\Weline\Framework\Runtime\PostResponseTaskQueue::class)
                && Runtime::isPersistent()
            ) {
                $publishCoordinator = $fpcCoordinator;
                $publishResponse = $response;
                // 发布身份必须是完整 cache-key URI（scheme://host/path）：$this->url 是路由路径
                // （如 blog/frontend），drain 里无法回推出完整 URI → 发布键落到 '/'（T5.0b 实测）。
                // engine_identity_url 是请求期冻结的完整身份，与读侧 fpc_lookup 同键。
                $publishUrl = (string)(RequestContext::get('fpc.engine_identity_url', '') ?: $this->url);
                $publishRule = $this->request->getRule();
                $publishRouter = $this->router;
                $publishParams = $this->routerGeneratedGetParams;
                $publishMethod = $this->request->getMethod() ?: 'GET';
                // Fencing token：构建租约的 token 随发布任务传递；租约过期被接管后，
                // 迟到发布者在写缓存前会被拒绝，绝不覆盖新代内容。
                $publishFence = (string)($fpcBuildLock['token'] ?? '');
                $publishFence = $publishFence !== '' ? $publishFence : null;
                $publishKey = 'fpc_publish|'
                    . \substr(\sha1($publishUrl . '|' . $publishMethod), 0, 24);
                // D-FW-21：必须在锁释放（外层 finally）之前写入发布在途标记——
                // 覆盖「入队 → drain 启动」的间隔；publishResponse 入口的写覆盖
                // drain 启动后的整个发布执行。两点合起来发布全程无标记真空。
                $fpcCoordinator->markPublishInFlight($publishMethod, $publishFence);
                try {
                    FpcDiag::event('fpc_publish_enqueue', [
                        'key' => \substr($publishKey, 0, 40),
                        'url' => \substr($publishUrl, 0, 120),
                    ]);
                    \Weline\Framework\Runtime\PostResponseTaskQueue::enqueue(
                        $publishKey,
                        static function () use (
                            $publishCoordinator,
                            $publishResponse,
                            $publishUrl,
                            $publishRule,
                            $publishRouter,
                            $publishParams,
                            $publishMethod,
                            $publishFence
                        ): void {
                            try {
                                FpcDiag::event('fpc_publish_task_run', [
                                    'url' => \substr($publishUrl, 0, 120),
                                    'method' => $publishMethod,
                                ]);
                                $publishCoordinator->publishResponse(
                                    $publishResponse,
                                    $publishUrl,
                                    $publishRule,
                                    $publishRouter,
                                    $publishParams,
                                    $publishMethod,
                                    $publishFence
                                );
                            } catch (\Throwable $publishError) {
                                // A failed publish is a cache miss, never a request error.
                                FpcDiag::event('fpc_publish_task_error', [
                                    'url' => \substr($publishUrl, 0, 120),
                                    'error' => \substr($publishError->getMessage(), 0, 200),
                                    'prev' => $publishError->getPrevious() ? \substr($publishError->getPrevious()->getMessage(), 0, 200) : '',
                                    'at' => $publishError->getFile() . ':' . $publishError->getLine(),
                                ]);
                                \Weline\Framework\App\Env::log_warning(
                                    'router/fpc_publish_async',
                                    $publishError->getMessage()
                                );
                            }
                        },
                        0.0,
                        // SCOPE 而非 None：发布复检（canPublishResponse→fpcNamespaceFingerprint）需要
                        // 完整 Channel ScopeIdentity 与语言/币种/来源 pin；None 模式在请求上下文清理后
                        // 执行，identity 退化为 global → 指纹合成抛「缺少完整 Channel Scope」→
                        // 发布任务被 drain 却永不落盘（T5.0b 实测根因）。
                        \Weline\Framework\Runtime\PostResponseCaptureMode::Scope,
                    );
                    // D-FW-21：enqueue 对队列满/同键重复静默丢弃（不抛异常）——
                    // 任务被丢弃则无人执行发布、无人清除标记，标记会泄漏到 TTL
                    // 期满（期间该 URI 不可重建）。入队确认失败立即解除刚写的
                    // 标记：队列满 → 发布丢失，follower 应能接管重建；同键重复
                    // → 已有同键任务在队且其标记在位，解除多余写无害（同键幂等）。
                    if (!\Weline\Framework\Runtime\PostResponseTaskQueue::hasPending($publishKey)) {
                        // 带 fence：只清自己的标记，接管者的标记不得误删。
                        $fpcCoordinator->clearPublishInFlight($publishMethod, $publishFence);
                    }
                } catch (\Throwable) {
                    // Queue refused the task: fall back to an inline publish so the
                    // entry is still produced, just at the old (blocking) cost.
                    $fpcCoordinator->publishResponse(
                        $response,
                        $this->url,
                        $this->request->getRule(),
                        $this->router,
                        $this->routerGeneratedGetParams,
                        $this->request->getMethod() ?: 'GET',
                        $publishFence
                    );
                }
            } else {
                $fpcCoordinator->publishResponse(
                    $response,
                    $this->url,
                    $this->request->getRule(),
                    $this->router,
                    $this->routerGeneratedGetParams,
                    $this->request->getMethod() ?: 'GET',
                    (string)($fpcBuildLock['token'] ?? '') !== '' ? (string)$fpcBuildLock['token'] : null
                );
            }
        }
        // 兼容性：如果 url_cache_data 为空，也保存到旧的缓存键
        $routeProfileMark('fpc_publish');
        $routeCacheMethod = \strtoupper((string)($this->request->getMethod() ?: 'GET'));
        $canWriteRouteCache = $routeCacheMethod === 'GET' || $routeCacheMethod === 'HEAD';
        if (!$this->is_backend && !$this->url_cache_data && $canWriteRouteCache && !$skipCacheDerivedResponseWrites) {
            $ruleCachePayload = [
                self::RULE_CACHE_RULE_KEY => $this->request->getRule(),
                self::RULE_CACHE_PARAMS_KEY => $this->routerGeneratedGetParams,
            ];
            $this->cache->set($this->rule_cache_key, $ruleCachePayload);
            $this->cache->set($this->url_cache_key, $this->url);
        }
        // 返回结果（如果控制器返回了值）或输出缓冲区内容
        $routeProfileMark('rule_cache');
        $routeProfilePublish('return');
        return $response ?? $this->resolveRequestScopedResponse(!empty($result) ? $result : $fpcHtml, '');
        } finally {
            if ($fpcCoordinator !== null) {
                $fpcCoordinator->releaseRenderPermit($fpcPermitMethod, $fpcRenderPermit);
                $fpcCoordinator->releaseBuildLock($fpcBuildLock);
            }
        }
    }

    /**
     * 宽限等待耗尽且构建锁仍被占用后的跟随者出路（全程有界，绝不无界等待）：
     * 1) 已发布的新鲜副本 → 直接命中；
     * 2) stale-while-revalidate → 先服务陈旧副本，刷新仍由持锁者单飞完成；
     * 3) 尝试接管已过期租约（single-flight 锁交接）；
     * 4) 无副本时在渲染许可（并发上限）内私有渲染；
     * 5) 许可长时间不可得 → 熔断，交回等待壳（仅真正饱和/卡死）。
     *
     * @return array{response:?Response,lock:?array,permit:?int,outcome:string,waited_ms:float,circuit_open:bool}
     */
    private function resolveFpcFollowerFallback(
        FullPageCacheCoordinator $fpcCoordinator,
        string $method,
        bool $canBuild,
        float $waitMs
    ): array {
        $startedAt = \microtime(true);
        $elapsed = static function () use ($startedAt, $waitMs): float {
            return \round($waitMs + ((\microtime(true) - $startedAt) * 1000), 2);
        };

        $fresh = $fpcCoordinator->getCachedResponse($method);
        if ($fresh !== null) {
            $fpcCoordinator->noteContention('wait_hit', $waitMs);

            return ['response' => $fresh, 'lock' => null, 'permit' => null, 'outcome' => 'wait_hit', 'waited_ms' => $waitMs, 'circuit_open' => false];
        }

        // stale-while-revalidate：陈旧副本立即可服务；刷新仍由持锁者单飞完成，
        // 这里绝不生成新的构建者（不抢锁、不发布）。
        $stale = $fpcCoordinator->getStaleCachedResponseForRebuild($method);
        if ($stale !== null) {
            $fpcCoordinator->noteContention('stale_hit', $waitMs);

            return ['response' => $stale, 'lock' => null, 'permit' => null, 'outcome' => 'stale_after_wait', 'waited_ms' => $waitMs, 'circuit_open' => false];
        }

        if ($canBuild) {
            $lock = $fpcCoordinator->acquireBuildLock($method);
            if ($lock !== null) {
                $fpcCoordinator->noteContention('takeover', $waitMs);

                return ['response' => null, 'lock' => $lock, 'permit' => null, 'outcome' => 'takeover', 'waited_ms' => $waitMs, 'circuit_open' => false];
            }
        }

        if ($fpcCoordinator->isBuildLockBusy($method)) {
            // 构建者仍存活：只等待（租约可在等待中被接管），绝不再起第二个
            // 重渲染——重复 SSR 会占满 Worker，把可恢复的慢构建放大成 503。
            $maxWaitMs = \max(0, (int)Env::get('wls.performance.fpc_follower_max_wait_ms', 45000));
            $deadline = \microtime(true) + (\max(0, $maxWaitMs - (int)$waitMs) / 1000);
            $attempt = 0;
            while (\microtime(true) < $deadline) {
                \Weline\Framework\Runtime\SchedulerSystem::usleep(FullPageCacheCoordinator::nextPollDelayMs($attempt++) * 1000);
                $fresh = $fpcCoordinator->getCachedResponse($method);
                if ($fresh !== null) {
                    $fpcCoordinator->noteContention('wait_hit', $elapsed());

                    return ['response' => $fresh, 'lock' => null, 'permit' => null, 'outcome' => 'wait_hit', 'waited_ms' => $elapsed(), 'circuit_open' => false];
                }
                if ($canBuild) {
                    $lock = $fpcCoordinator->acquireBuildLock($method);
                    if ($lock !== null) {
                        $fpcCoordinator->noteContention('takeover', $elapsed());

                        return ['response' => null, 'lock' => $lock, 'permit' => null, 'outcome' => 'takeover', 'waited_ms' => $elapsed(), 'circuit_open' => false];
                    }
                }
                if (!$fpcCoordinator->isBuildLockBusy($method)) {
                    break;
                }
                $stale = $fpcCoordinator->getStaleCachedResponseForRebuild($method);
                if ($stale !== null) {
                    $fpcCoordinator->noteContention('stale_hit', $elapsed());

                    return ['response' => $stale, 'lock' => null, 'permit' => null, 'outcome' => 'stale_after_wait', 'waited_ms' => $elapsed(), 'circuit_open' => false];
                }
            }
            if ($fpcCoordinator->isBuildLockBusy($method)) {
                // 有界等待耗尽且构建者仍存活：熔断是最后一道，不是默认结局。
                $fpcCoordinator->noteContention('render_fallback_circuit_open', $elapsed());

                return ['response' => null, 'lock' => null, 'permit' => null, 'outcome' => 'render_fallback_circuit_open', 'waited_ms' => $elapsed(), 'circuit_open' => true];
            }
        }

        // 构建者死亡（或锁已释放）：允许私有渲染，但必须受并发许可约束。
        $permitDeadline = \microtime(true)
            + (\max(0, \min((int)Env::get('wls.performance.fpc_render_permit_wait_ms', 15000), 15000)) / 1000);
        $attempt = 0;
        while (true) {
            $permit = $fpcCoordinator->tryAcquireRenderPermit($method);
            if ($permit !== null) {
                $fpcCoordinator->noteContention('render_fallback', $elapsed());

                return ['response' => null, 'lock' => null, 'permit' => $permit, 'outcome' => 'render_fallback', 'waited_ms' => $elapsed(), 'circuit_open' => false];
            }
            $fresh = $fpcCoordinator->getCachedResponse($method);
            if ($fresh !== null) {
                $fpcCoordinator->noteContention('wait_hit', $elapsed());

                return ['response' => $fresh, 'lock' => null, 'permit' => null, 'outcome' => 'wait_hit', 'waited_ms' => $elapsed(), 'circuit_open' => false];
            }
            if (\microtime(true) >= $permitDeadline) {
                break;
            }
            \Weline\Framework\Runtime\SchedulerSystem::usleep(FullPageCacheCoordinator::nextPollDelayMs($attempt++) * 1000);
        }

        $permit = $fpcCoordinator->tryAcquireRenderPermit($method);
        $outcome = $permit !== null ? 'render_fallback' : 'render_fallback_circuit_open';
        $fpcCoordinator->noteContention($outcome, $elapsed());

        return ['response' => null, 'lock' => null, 'permit' => $permit, 'outcome' => $outcome, 'waited_ms' => $elapsed(), 'circuit_open' => $permit === null];
    }

    /**
     * Followers that miss single-flight publish must not strand the browser on a
     * plain-text 503. Prefer a tiny HTML document that auto-retries once FPC lands.
     * 只在渲染许可熔断（真正饱和/卡死）时使用，不再是等待超时的默认结局。
     */
    private function buildFpcWaitTimeoutResponse(): Response
    {
        $acceptHeader = $this->request->getHeader('Accept');
        if (\is_array($acceptHeader)) {
            $acceptHeader = \implode(',', $acceptHeader);
        }
        $accept = \strtolower(\trim((string)$acceptHeader));
        $wantsHtml = $accept === ''
            || \str_contains($accept, 'text/html')
            || \str_contains($accept, 'application/xhtml+xml')
            || \str_contains($accept, '*/*');

        if (!$wantsHtml) {
            return Response::fromContent('Service Unavailable', 503, 'text/plain; charset=utf-8')
                ->setHeader('Retry-After', '3')
                ->setHeader('Cache-Control', 'no-store');
        }

        // Only reached under real build-lock contention. Back off harder than 1s so
        // auto-retry tabs do not re-fill every Worker with empty peer-waits.
        $html = '<!DOCTYPE html><html lang="zh-Hans"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="refresh" content="3">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>页面加载中</title>'
            . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;'
            . 'font:16px/1.5 system-ui,sans-serif;color:#1f2937;background:#f8fafc}'
            . 'p{margin:0;padding:1.5rem;text-align:center}</style></head><body>'
            . '<p>页面正在准备，即将自动重试…</p>'
            . '<script>setTimeout(function(){location.reload()},3000)</script>'
            . '</body></html>';

        return Response::html($html, 503)
            ->setHeader('Retry-After', '3')
            ->setHeader('Cache-Control', 'no-store');
    }

    private function shouldSkipFpcPublishForCachedControllerResponse(Response $response): bool
    {
        $fpcHit = $response->getHeader('X-Wls-Performance-Fpc-Hit');
        if (\is_array($fpcHit)) {
            $fpcHit = \implode(',', $fpcHit);
        }

        return \trim((string)$fpcHit) === '1';
    }

    /**
     * @return list<array{name:string, arguments:array}>
     * @throws \ReflectionException
     */
    private static function getControllerAttributeMetadata(string $dispatch): array
    {
        if (isset(self::$controllerAttributeMetadataCache[$dispatch])) {
            return self::$controllerAttributeMetadataCache[$dispatch];
        }

        $dispatchReflection = ObjectManager::getReflectionInstance($dispatch);
        $metadata = [];

        foreach ($dispatchReflection->getAttributes() as $attribute) {
            $metadata[] = [
                'name' => $attribute->getName(),
                'arguments' => $attribute->getArguments(),
            ];
        }

        return self::$controllerAttributeMetadataCache[$dispatch] = $metadata;
    }

    private function resolveRequestScopedResponse(mixed $result, string $output): Response
    {
        $requestResponse = $this->request->getResponse();

        if ($result instanceof Response) {
            return $this->absorbDetachedResponse($requestResponse, $result, $output);
        }

        $normalizedPayload = $result;
        if ($normalizedPayload === null || $normalizedPayload === '') {
            if ($output !== '') {
                $normalizedPayload = $output;
            } else {
                return $requestResponse;
            }
        }

        $normalized = Response::normalize($normalizedPayload, $requestResponse);
        if ($normalized === $requestResponse) {
            return $requestResponse;
        }

        return $this->absorbDetachedResponse($requestResponse, $normalized, '');
    }

    private function absorbDetachedResponse(Response $target, Response $source, string $outputFallback): Response
    {
        if ($target === $source) {
            if ($outputFallback !== '' && $target->getBody() === '') {
                $target->setBody($outputFallback);
            }

            return $target;
        }

        $target->setHttpResponseCode($source->getStatusCode());

        foreach ($source->getHeaders() as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $headerValue) {
                    $target->setHeader($name, (string) $headerValue);
                }
            } else {
                $target->setHeader($name, (string) $value);
            }
        }

        foreach ($source->getCookies() as $cookie) {
            $target->setCookie(
                (string) ($cookie['name'] ?? ''),
                (string) ($cookie['value'] ?? ''),
                (int) ($cookie['expire'] ?? 0),
                (string) ($cookie['path'] ?? '/'),
                (string) ($cookie['domain'] ?? ''),
                (bool) ($cookie['secure'] ?? false),
                (bool) ($cookie['httpOnly'] ?? true),
                (string) ($cookie['sameSite'] ?? 'Lax'),
            );
        }

        $body = $source->getBody();
        if ($body === '' && $outputFallback !== '') {
            $body = $outputFallback;
        }
        if ($body !== '') {
            $target->setBody($body);
        }

        return $target;
    }

    /**
     * @return void
     */
    public function header_xss(): void
    {
        // 检查 headers 是否已发送
        if (headers_sent($file, $line)) {
            return;
        }

        $policyService = new \Weline\Framework\Http\Security\SecurityHeaderPolicyService();
        $collector = HeaderCollector::getInstance();
        $includeDocumentCsp = true;
        // isset：未初始化的 typed 属性不抛错，单测直接 new Core() 时安全。
        if (isset($this->request_area)) {
            $includeDocumentCsp = !\in_array(
                (string)$this->request_area,
                [
                    \Weline\Framework\Controller\Data\DataInterface::type_api_REST_FRONTEND,
                    \Weline\Framework\Controller\Data\DataInterface::type_api_BACKEND,
                ],
                true
            );
        }
        foreach ($policyService->resolveCurrentResponseHeaders(null, null, $includeDocumentCsp) as $name => $value) {
            $collector->setHeader($name, $value);
        }
    }

    /**
     * @param string|null $mime_type
     * @return void
     */
    public function header_response(?string $mime_type): void
    {
        header('Cache-Control: max-age=3600');
        header("Content-Type:$mime_type;charset=UTF-8");
    }

    /**
     * @param string $fileModificationTime
     * @param array|string $filename
     * @return void
     */
    public function header_cache(string $fileModificationTime, array|string $filename): void
    {
        header('Last-Modified: ' . $fileModificationTime);
        header("X-XSS-Protection: 1; mode=block");
        header('Expires: ' . (PROD ? '10' : '0'));
        header('Cache-Control: must-revalidate');
        header('X-Content-Type-Options: nosniff');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filename));
    }

    /** 只读请求入口写入的 WELINE_IS_STATIC_FILE，不再在此处判断 */
    private function isStaticFile(): bool
    {
        if (!(bool) \w_env('parser_url', false)) {
            return false;
        }
        return (bool) \w_env('is_static_file', false);
    }

    private function collectRouterGeneratedGetParams(array $originalGet): array
    {
        $generated = [];
        foreach (\w_env_get() as $key => $value) {
            if (!array_key_exists($key, $originalGet) || $originalGet[$key] !== $value) {
                $generated[$key] = $value;
            }
        }
        return $generated;
    }

    private function applyRouterGeneratedGetParams(): void
    {
        foreach ($this->routerGeneratedGetParams as $paramKey => $paramValue) {
            $this->request->setGet($paramKey, $paramValue);
        }
    }

    /**
     * @param mixed $cached
     * @return array{0: array, 1: array}
     */
    private function normalizeRuleCache(mixed $cached): array
    {
        if (is_array($cached) && array_key_exists(self::RULE_CACHE_RULE_KEY, $cached)) {
            $rule = $cached[self::RULE_CACHE_RULE_KEY] ?? [];
            $params = $cached[self::RULE_CACHE_PARAMS_KEY] ?? [];
            return [is_array($rule) ? $rule : [], is_array($params) ? $params : []];
        }
        return [is_array($cached) ? $cached : [], []];
    }
}
