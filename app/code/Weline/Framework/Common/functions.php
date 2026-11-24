<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

/**
 *  * 文件信息
 * 作者：邹万才
 * 网名：秋枫雁飞(可以百度看看)
 * 网站：www.aiweline.com/bbs.aiweline.com
 * 工具：PhpStorm
 * 日期：2020/11/30
 * 时间：20:47
 * 描述：此文件源码由Aiweline（秋枫雁飞）开发，请勿随意修改源码！
 * @DESC         |获取字符串之间的内容
 *
 * 参数区：
 *
 * @param string $str
 * @param        $startDelimiter
 * @param        $endDelimiter
 *
 * @return array
 */

use Weline\Framework\App\Debug;
use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\Contract\NamespaceScopedCachePoolInterface;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Service\Query\FrameworkQueryService;
use Weline\Framework\View\Cache\ViewCache;

# 数组点号语法取值（支持嵌套数组）
if (!function_exists('w_array_get')) {
    function w_array_get(array $array, string $key, mixed $default = null): mixed
    {
        if (!str_contains($key, '.')) {
            return $array[$key] ?? $default;
        }
        foreach (explode('.', $key) as $segment) {
            if (!is_array($array) || !array_key_exists($segment, $array)) {
                return $default;
            }
            $array = $array[$segment];
        }
        return $array;
    }
}

# obj 模型实例化方法
if (!function_exists('w_obj')) {
    function w_obj(string $class)
    {
        return ObjectManager::getInstance($class);
    }
}
# url url生成实例化方法
if (!function_exists('w_url')) {
    function w_url(string $path, array $params=[], string $area='auto', bool $merge_url_params = false)
    {
        /**@var Weline\Framework\Http\Url $urlObj */
        $urlObj = w_obj('Weline\Framework\Http\Url');
        if('auto'===$area or 0 === $area){
           return $urlObj->getUrl($path, $params, $merge_url_params);
        }elseif('backend'===$area or 1 === $area){
            return $urlObj->getBackendUrl($path, $params, $merge_url_params);
        }elseif('backend_api'===$area or 2 === $area){
            return $urlObj->getBackendApiUrl($path, $params, $merge_url_params);
        }elseif('frontend'===$area or 3 === $area){
            return $urlObj->getFrontendUrl($path, $params, $merge_url_params);
        }elseif('frontend_api'===$area or 4 === $area){
            return $urlObj->getFrontendApiUrl($path, $params, $merge_url_params);
        }else{
            return $urlObj->getUrl($path, $params, $merge_url_params);
        }
    }
}

/**
 * 唯一判断：根据 path 是否为静态文件（仅看 path，不看 query，避免参数中的扩展名误判）。
 * 结果应在请求入口写入 $_SERVER['WELINE_IS_STATIC_FILE']，其他处只读该标志。
 *
 * @param string $pathOrUri 路径或完整 URI（会自动去掉 ? 及之后部分）
 * @return bool
 */
if (!function_exists('weline_is_static_file_path')) {
    function weline_is_static_file_path(string $pathOrUri): bool
    {
        $path = \str_contains($pathOrUri, '?')
            ? ((\parse_url($pathOrUri, PHP_URL_PATH) ?? '') ?: $pathOrUri)
            : $pathOrUri;
        $path = \trim($path, '/');
        if ($path === '') {
            return false;
        }
        $rootProtocolFiles = [
            'robots.txt',
            'robots.xml',
            'sitemap.xml',
            'llms.txt',
            'llms-full.txt',
            'ai.txt',
            'license.xml',
            'trust.txt',
            'geo-feed.json',
            'geo-feed.xml',
        ];
        $nestedProtocolFiles = [
            '.well-known/tdmrep.json',
            '.well-known/trust.txt',
            '.well-known/ai-catalog.json',
            '.well-known/ard.json',
        ];
        $protocolPath = \strtolower($path);
        if (
            (!\str_contains($protocolPath, '/') && \in_array($protocolPath, $rootProtocolFiles, true))
            || \in_array($protocolPath, $nestedProtocolFiles, true)
        ) {
            return false;
        }
        // Generated sitemap indexes/shards must go through SEO protocol rewrite so
        // default-website localhost placeholders become the live project origin.
        if (\preg_match('#^sitemaps/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/[A-Za-z0-9._-]+\.xml$#iD', \strtolower($path)) === 1) {
            return false;
        }
        // Reader RSS endpoints owned by Blog / Product (not on-disk static files).
        $lowerPath = \strtolower($path);
        if (
            $lowerPath === 'blog/rss.xml'
            || \preg_match('#^blog/category/[a-z][a-z0-9]*(?:-[a-z0-9]+)*/rss\.xml$#D', $lowerPath) === 1
            || \in_array($lowerPath, [
                'new-arrivals/rss.xml',
                'newarrivals/rss.xml',
                'new_arrivals/rss.xml',
            ], true)
        ) {
            return false;
        }
        $arr = \explode('/', $path);
        $last = \end($arr);
        return \str_contains($last, '.')
            && \preg_match('/\.(jpg|jpeg|png|webp|gif|svg|css|js|ico|woff|woff2|eot|ttf|otf|ttf2|woff3|txt|pdf|doc|docx|xls|xlsx|ppt|pptx|mp4|mp3|m3u8|json|xml|map)$/i', $last) === 1;
    }
}

if (!function_exists('getStringBetweenContents')) {
    function getStringBetweenContents(string $str, string $startDelimiter, string $endDelimiter): array
    {
        $contents = [];
        $startDelimiterLength = strlen($startDelimiter);
        $endDelimiterLength = strlen($endDelimiter);
        $startFrom = $contentStart = $contentEnd = 0;
        while (false !== ($contentStart = strpos($str, $startDelimiter, $startFrom))) {
            $contentStart += $startDelimiterLength;
            $contentEnd = strpos($str, $endDelimiter, $contentStart);
            if (false === $contentEnd) {
                break;
            }
            $contents[] = substr($str, $contentStart, $contentEnd - $contentStart);
            $startFrom = $contentEnd + $endDelimiterLength;
        }

        return $contents;
    }
}
if (!function_exists('__')) {
    /**
     * @DESC          # 翻译
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/16 22:48
     * 参数区：
     *
     * @param string $words
     * @param array|string|null $args
     *
     * @return string
     */
    function __(string $words, array|string|int $args = ''): string
    {
        return \Weline\Framework\Phrase\Parser::parse($words, $args);
    }
}
if (!function_exists('w_split_by_capital')) {
    /**
     * @DESC          | 以大写字母分割字符串
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/16 21:13
     * 参数区：
     *
     * @param string $str
     *
     * @return array|bool
     */
    function w_split_by_capital(string $str): array|bool
    {
        $arrs = preg_split('/(?=[A-Z])/', $str);
        foreach ($arrs as $ik => $item) {
            if ('' === $item) {
                unset($arrs[$ik]);
            }
        }
        return array_values($arrs);
    }
}

if (!function_exists('w_snake_to_pascal')) {
    /**
     * snake_case / kebab-case 转 PascalCase
     *
     * 用于动态事件 {Module}::query 场景下，model 参数简写解析：
     * - product -> Product
     * - product_category -> ProductCategory
     *
     * @param string $str 输入字符串，支持 snake_case、kebab-case、小写
     * @return string PascalCase 字符串
     */
    function w_snake_to_pascal(string $str): string
    {
        $str = str_replace(['_', '-'], ' ', $str);
        return str_replace(' ', '', ucwords($str, ' '));
    }
}

if (!function_exists('w_resolve_model_class')) {
    /**
     * 在已知模块下解析短 model 名为完整类名
     *
     * 当 dispatch(WeShop_Product::query) 时，model 可省去模块前缀，直接写 Product、product、product_category 等。
     *
     * @param string $module 模块名，如 WeShop_Product
     * @param string $model 短 model 名：Product、product、product_category
     * @return string 完整类名，如 WeShop\Product\Model\ProductCategory
     */
    function w_resolve_model_class(string $module, string $model): string
    {
        if (str_contains($model, '\\')) {
            return $model;
        }
        $pascal = w_snake_to_pascal($model);
        $namespace = str_replace('_', '\\', $module);
        return $namespace . '\\Model\\' . $pascal;
    }
}

if (!function_exists('w_model')) {
    /**
     * 兼容旧版全局 model helper。
     *
     * 支持：
     * - w_model('Vendor\\Module\\Model\\Entity')
     * - w_model('Module_Name', 'entity_name')
     * - w_model('Module_Name', 'entity_name', ['data' => [...]])
     *
     * @param string $moduleOrClass 完整类名，或模块名（如 WeShop_Product）
     * @param string|array|null $model model 简名，或直接传入构造参数
     * @param array $arguments ObjectManager 构造参数
     * @return mixed
     */
    function w_model(string $moduleOrClass, string|array|null $model = null, array $arguments = []): mixed
    {
        $class = $moduleOrClass;

        if (is_array($model)) {
            $arguments = $model;
            $model = null;
        }

        if ($model !== null && $model !== '') {
            $class = w_resolve_model_class($moduleOrClass, $model);
        }

        if (empty($arguments)) {
            return ObjectManager::getInstance($class);
        }

        return ObjectManager::make($class, $arguments);
    }
}

if (!function_exists('w_query')) {
    /**
     * 统一查询器全局函数
     *
     * 对应前端 JS 的 window.w_query()，用于模块间数据查询。
     * 内部调用 FrameworkQueryService::execute()，由 QueryProviderRegistry 中已注册的查询器处理。
     *
     * @param string|null $provider  提供者标识、模块名（WeShop_Product）或 framework；为空时列出全部 provider
     * @param string|null $operation 操作名；为空时返回 provider/模块帮助
     * @param array       $params    操作参数
     * @param string      $area      frontend|backend，默认 backend
     * @return mixed 查询结果或帮助 descriptor
     * @throws \InvalidArgumentException 参数错误
     * @throws \RuntimeException 查询被拒绝或执行失败
     *
     * @example
     * // 帮助：列出全部 provider
     * $all = w_query();
     *
     * // 帮助：查看 widget provider 的全部 operations
     * $help = w_query('widget');
     *
     * // 帮助：按模块名查看
     * $help = w_query('WeShop_Product');
     *
     * // 查询 Widget 列表
     * $widgets = w_query('widget', 'getAvailableList', ['page_type' => 'homepage']);
     *
     * // 高级 introspect
     * $providers = w_query('framework', 'introspect', ['what' => 'providers']);
     */
    function w_query(?string $provider = null, ?string $operation = null, array $params = [], string $area = 'backend'): mixed
    {
        /** @var FrameworkQueryService $queryService */
        $queryService = ObjectManager::getInstance(FrameworkQueryService::class);
        return $queryService->execute($provider, $operation, $params, $area);
    }
}
if (!function_exists('w_var_export')) {
    /**
     * @DESC          # 打印变量
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/5/13 19:57
     * 参数区：
     *
     * @param      $expression
     * @param bool $return
     *
     * @return string|void
     */
    function w_var_export($expression, bool $return = false)
    {
        $export = var_export($expression, true);
        $export = preg_replace('/^([ ]*)(.*)/m', '$1$1$2', $export);
        $array = preg_split("/\r\n|\n|\r/", $export);
        $array = preg_replace(['/\s*array\s\($/', '/\)(,)?$/', '/\s=>\s$/'], [null, ']$1', ' => ['], $array);
        $export = join(PHP_EOL, array_filter(['['] + $array));
        if ($return) {
            return $export;
        }
        echo $export;
    }
}
if (!function_exists('core_var_export')) {
    /**
     * @DESC          # 打印变量
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/5/13 19:57
     * 参数区：
     *
     * @param      $var
     * @param bool $is_str
     *
     * @return string|void
     */
    function core_var_export($var, bool $is_str = false)
    {
        $rtn = preg_replace(array('/Array\s+\(/', '/\[(\d+)\] => (.*)\n/', '/\[([^\d].*)\] => (.*)\n/'), array('array (', '\1 => \'\2\'' . "\n", '\'\1\' => \'\2\'' . "\n"), substr(print_r($var, true), 0, -1));
        $rtn = strtr($rtn, array("=> 'array ('" => '=> array ('));
        $rtn = strtr($rtn, array(")\n\n" => ")\n"));
        $rtn = strtr($rtn, array("'\n" => "',\n", ")\n" => "),\n"));
        $rtn = preg_replace(array('/\n +/e'), array('strtr(\'\0\', array(\'    \'=>\'  \'))'), $rtn);
        $rtn = strtr($rtn, array(" Object'," => " Object'<-"));
        if ($is_str) {
            return $rtn;
        } else {
            echo $rtn;
        }
    }
}

if (!function_exists('framework_view_process_block')) {
    /**
     * @DESC          # 处理框架视图中的block
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2022/6/11 12:40
     * 参数区：
     *
     * @param array $data
     *
     * @return string
     * @throws ReflectionException
     * @throws \Weline\Framework\App\Exception
     */
    function framework_view_process_block(array $data, $vars = []): string
    {
        if (!isset($data['class'])) {
            $data['class'] = $data[0] ?? '';
            if (!$data['class']) {
                throw new \Weline\Framework\App\Exception(__('framework.view.block.class_not_found %{1}', $data['class']));
            }
        }

        $block_class = str_replace(' ', '', trim($data['class']));
        # 处理参数
        $params = [];
        foreach ($data as $key => $param) {
            if (is_string($key)) {
                $params[$key] = $param;
            } else {
                $param = explode('=', $param);
                if (isset($param[1])) {
                    $params[$param[0]] = $param[1];
                }
            }
        }
        $params['vars'] = $vars;
        $traceEnabled = \Weline\Framework\Runtime\TraceGate::isArmed();
        $traceName = 'view::block::' . substr($block_class, 0, 180);
        $traceStart = 0.0;
        $cacheStatus = 'none';
        if ($traceEnabled) {
            $traceStart = microtime(true);
            \Weline\Framework\Runtime\TraceGate::pushCurrentParent($traceName);
        }
        if (isset($params['cache']) && $cache_time = intval($params['cache'])) {
            /**@var CacheInterface $cache */
            $cache = ObjectManager::getInstance(ViewCache::class)->create();
            /**@var Request $request */
            $request = ObjectManager::getInstance(Request::class);
            $cache_key = $block_class . '_' . json_encode(array_merge($request->getParams(), $params));
            $result = $cache->get($cache_key) ?: '';
            $cacheStatus = $result === '' ? 'miss' : 'hit';
            // form_key 不能做缓存，否则 key 不对（每个 session 不同）
            $hasFormKey = str_contains($result, 'name="form_key"');
            if (empty($result) || $hasFormKey) {
                $cacheStatus = $hasFormKey ? 'dynamic' : 'miss';
                $result = ObjectManager::make($block_class, ['data' => $params])->render();
                if (!str_contains($result, 'name="form_key"')) {
                    $cache->set($cache_key, $result, $cache_time);
                    $cacheStatus = 'store';
                }
            }
        } else {
            $result = ObjectManager::make($block_class, ['data' => $params])->render();
        }
        if ($traceEnabled) {
            \Weline\Framework\Runtime\TraceGate::popCurrentParent();
            \Weline\Framework\Runtime\TraceGate::recordSpan($traceName, (microtime(true) - $traceStart) * 1000, 'view', null, [
                'class' => $block_class,
                'cache' => $cacheStatus,
            ]);
        }
        return $result;
    }
}
if (!function_exists('w_msg')) {
    /**
     * 发送系统通知
     *
     * @param string $topic 消息主题（如 domain_expiring, system_info）
     * @param string $type 消息类型：info/success/warning/error/urgent
     * @param string $title 消息标题
     * @param string $content 消息内容
     * @param array $options 可选参数：
     *   - priority: int 优先级 1-10，默认根据 type 自动设定
     *   - metadata: array 扩展数据（scoped / require_authorized_recipients / scope_identity）
     *   - icon: string Weline 语义图标名，默认 bell
     *   - notify_users: array 指定用户 ID；普通通知空=全员；scoped urgent 空=仅审计零广播
     *   - scope_hash: string Scope 去重哈希（global 或 ScopeIdentity canonical 摘要）
     *   - scope: string 归属 Scope 三段串（空=全局）
     *   - dedupe_key: string 会话展示去重键（与 topic+scope_hash 唯一）
     *   - source_module: string 来源模块，自动检测
     */
    function w_msg(
        string $topic,
        string $type,
        string $title,
        string $content,
        array $options = []
    ): void {
        /** @var \Weline\Framework\Event\EventsManager $eventsManager */
        $eventsManager = ObjectManager::getInstance(
            \Weline\Framework\Event\EventsManager::class
        );

        $eventData = [
            'data' => [
                'topic'         => $topic,
                'type'          => $type,
                'title'         => $title,
                'content'       => $content,
                'priority'      => $options['priority'] ?? null,
                'metadata'      => $options['metadata'] ?? [],
                'is_icon'       => 1,
                'avatar'        => $options['icon'] ?? 'bell',
                'notify_users'  => $options['notify_users'] ?? [],
                'scope_hash'    => $options['scope_hash'] ?? null,
                'scope'         => $options['scope'] ?? null,
                'dedupe_key'    => $options['dedupe_key'] ?? null,
                'source_module' => $options['source_module'] ?? '',
            ]
        ];

        $eventsManager->dispatch('Weline_Framework_Message::system_notification', $eventData);
    }
}

if (!function_exists('w_changed')) {
    /**
     * 发布显式构造的不可变资源变更。
     *
     * 本入口故意不接受 Model/DataObject/任意数组，避免通用事件尝试
     * 猜测或序列化可变对象图。
     */
    function w_changed(
        \Weline\Framework\Event\ResourceChange\ResourceChange $change
    ): \Weline\Framework\Event\ResourceChange\ResourceChange {
        // Extends Capability 管线（Enricher→Recipe→Effect）；再 dispatch 给 Seo 等暂留听众
        try {
            $pipeline = ObjectManager::getInstance(\Weline\Framework\Event\Changed\ChangedPipeline::class);
            if ($pipeline instanceof \Weline\Framework\Event\Changed\ChangedPipeline) {
                $change = $pipeline->process($change);
            }
        } catch (\LogicException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \LogicException(__('Changed 管线执行失败：%{msg}', ['msg' => $e->getMessage()]), 0, $e);
        }

        $payload = $change;
        ObjectManager::getInstance(\Weline\Framework\Event\EventsManager::class)
            ->dispatch(\Weline\Framework\Event\ResourceChange\ResourceChange::EVENT_NAME, $payload);
        if (!$payload instanceof \Weline\Framework\Event\ResourceChange\ResourceChange) {
            throw new \LogicException(__('资源变更 Observer 不得替换不可变 ResourceChange DTO'));
        }
        return $payload;
    }
}

if (!function_exists('w_scope')) {
    /**
     * 构建媒体引用身份（MediaReferenceIdentity.v1）。
     * 与 w_changed 同级心智：禁止手拼 identity path。
     *
     * @param string|null $scope storage_scope；Web/Ambient 可省略（null/''），CLI 必须显式传入
     * @param array<string, mixed> $other slot（kind/field/instance/code_key…）
     */
    function w_scope(
        ?string $scope,
        string $type,
        string $code,
        array $other = [],
    ): \Weline\Framework\Media\MediaReferenceIdentityInterface {
        $builder = ObjectManager::getInstance(
            \Weline\Framework\Media\MediaReferenceIdentityBuilderInterface::class
        );
        if (!$builder instanceof \Weline\Framework\Media\MediaReferenceIdentityBuilderInterface) {
            throw new \RuntimeException('MediaReferenceIdentityBuilderInterface provider is not available.');
        }

        return $builder->build($scope, $type, $code, $other);
    }
}

if (!function_exists('w_scope_key')) {
    /**
     * 范围缓存 logical key（框架权威）：{@code {resource}|{ScopeIdentity::canonicalKey()}}。
     * 模块禁止手拼 website/store/channel；全局事实传 {@see ScopeIdentity::global()}。
     * 与 {@see w_scope()}（媒体引用身份）分工不同，勿混用。
     *
     * @param \Weline\Framework\Runtime\ScopeIdentity|null $scope null → 当前请求身份，否则 global
     */
    function w_scope_key(
        string $resource,
        ?\Weline\Framework\Runtime\ScopeIdentity $scope = null,
    ): string {
        return \Weline\Framework\Cache\Service\ScopeSharedMemo::logicalKey($resource, $scope);
    }
}

if (!function_exists('w_cache')) {
    /**
     * 获取缓存池
     *
     * @param string $identity 池标识（如 router, config, database）
     * @return NamespaceScopedCachePoolInterface
     */
    function w_cache(string $identity = 'default'): NamespaceScopedCachePoolInterface
    {
        static $manager = null;
        if ($manager === null) {
            $manager = ObjectManager::getInstance(CacheManager::class);
        }
        $pool = $manager->pool($identity);
        if (!$pool instanceof NamespaceScopedCachePoolInterface) {
            throw new \UnexpectedValueException('cache_namespace_capability_missing');
        }
        return $pool;
    }
}

if (!function_exists('w_cache_manager')) {
    /**
     * 获取缓存管理器
     *
     * @return CacheManager
     */
    function w_cache_manager(): CacheManager
    {
        return ObjectManager::getInstance(CacheManager::class);
    }
}

if (!function_exists('w_get_string_between_quotes')) {
    /**
     * @DESC          # 读取引号之间的内容
     *
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2023/4/24 0:20
     * 参数区：
     *
     * @param $string
     *
     * @return array
     */
    function w_get_string_between_quotes($string): array
    {
        $matches_double_quote = [];
        preg_match('/(?<=")[^"\\\\]*(?:\\\\.[^"\\\\]*)*(?=")/', $string, $matches_double_quote);
        foreach ($matches_double_quote as &$item) {
            $item = addslashes($item);
        }
        $matches_single_quote = [];
        preg_match("/(?<=')[^'\\\\]*(?:\\\\.[^'\\\\]*)*(?=')/", $string, $matches_single_quote);
        foreach ($matches_single_quote as &$item) {
            $item = addslashes($item);
        }
        return array_merge($matches_double_quote, $matches_single_quote);
    }
}

use Weline\Framework\Env\WelineEnv;

if (!function_exists('w_env')) {
    function w_env(string $key, mixed $default = null): mixed
    {
        return WelineEnv::get($key, $default);
    }
}

if (!function_exists('w_env_set')) {
    function w_env_set(string $key, mixed $value, string $reason = ''): void
    {
        WelineEnv::set($key, $value, $reason);
    }
}

if (!function_exists('w_env_get')) {
    function w_env_get(?string $key = null, mixed $default = null): mixed
    {
        return WelineEnv::getGet($key, $default);
    }
}

if (!function_exists('w_env_post')) {
    function w_env_post(?string $key = null, mixed $default = null): mixed
    {
        return WelineEnv::getPost($key, $default);
    }
}

if (!function_exists('w_env_cookie')) {
    function w_env_cookie(?string $key = null, mixed $default = null): mixed
    {
        return WelineEnv::getCookie($key, $default);
    }
}

if (!function_exists('w_env_files')) {
    function w_env_files(?string $key = null): mixed
    {
        return WelineEnv::getFiles($key);
    }
}

if (!function_exists('w_env_area')) {
    function w_env_area(): string
    {
        return WelineEnv::getArea();
    }
}

if (!function_exists('w_env_website_id')) {
    function w_env_website_id(): ?int
    {
        return WelineEnv::getWebsiteId();
    }
}

if (!function_exists('w_env_is_backend')) {
    function w_env_is_backend(): bool
    {
        return WelineEnv::isBackend();
    }
}

if (!function_exists('w_env_is_frontend')) {
    function w_env_is_frontend(): bool
    {
        return WelineEnv::isFrontend();
    }
}

if (!function_exists('w_env_request_uri')) {
    function w_env_request_uri(): string
    {
        return WelineEnv::getRequestUri();
    }
}

if (!function_exists('w_env_request_method')) {
    function w_env_request_method(): string
    {
        return WelineEnv::getRequestMethod();
    }
}

if (!function_exists('w_env_http_host')) {
    function w_env_http_host(): string
    {
        return WelineEnv::getHttpHost();
    }
}

if (!function_exists('w_env_client_ip')) {
    function w_env_client_ip(): string
    {
        return WelineEnv::getClientIp();
    }
}

if (!function_exists('w_env_user_id')) {
    function w_env_user_id(): ?int
    {
        return WelineEnv::getUserId();
    }
}

if (!function_exists('w_env_session_id')) {
    function w_env_session_id(): ?string
    {
        return WelineEnv::getSessionId();
    }
}

if (!function_exists('w_env_is_https')) {
    function w_env_is_https(): bool
    {
        return WelineEnv::isHttps();
    }
}

if (!function_exists('w_env_redirect_count')) {
    function w_env_redirect_count(): int
    {
        return WelineEnv::getRedirectCount();
    }
}

if (!function_exists('w_env_inc_redirect_count')) {
    function w_env_inc_redirect_count(): void
    {
        WelineEnv::incRedirectCount();
    }
}
