<?php

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Phrase;


use Weline\Framework\Env\WelineEnv;
use Weline\Framework\App\Env;
use Weline\Framework\App\Exception;
use Weline\Framework\App\State;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\RememberOptions;
use Weline\Framework\Context;
use Weline\Framework\Exception\Core;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\TraceGate;
use Weline\Framework\Runtime\MemDiag;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Runtime\StateManager;

class Parser
{

    private const TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY = 'phrase.translation_resolution_depth';
    private const REQUEST_PREFETCHED_GLOBAL_WORDS_CONTEXT_KEY = 'phrase.prefetched_global_words';
    private const REQUEST_STATE_CONTEXT_KEY = 'phrase.parser.request_state';

    public static bool $loaded = false;
    public const PARSER_WORDS_CACHE_KEY = 'PARSER_WORDS_CACHE_KEY';
    private const GLOBAL_DICTIONARY_SINGLE_FLIGHT_TIMEOUT_MS = 40;
    /** @deprecated Prefer GlobalDictionaryModuleBagCache::SHARED_TTL_SECONDS for module bags. */
    private const GLOBAL_DICTIONARY_WORD_SHARED_TTL_SECONDS = GlobalDictionaryModuleBagCache::SHARED_TTL_SECONDS;
    private const MODULE_DICTIONARY_SHARED_TTL_SECONDS = 86400;
    /** Tiny process working set; authoritative module/word snapshots live in phrase Shared Memory. */
    private const WORKER_TRANSLATED_WORD_CACHE_MAX_ITEMS = 1024;
    private const WORKER_MODULE_WORDS_CACHE_MAX_ITEMS = 16;
    private const WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS = 1024;
    /** Process bag: full module/locale maps — 容量防线是 locale 桶 LRU 压力回收
     * （evictLocaleBucket/shedColdLocalesForHeadroom），不是条目计数。
     * 2026-10-01 内存收紧把此处压到 2：单请求 2 locale × 2 module 就要 4 条原子，
     * trimBag FIFO 互逐致 prefetch 暖袋原地蒸发、模块词典层永远 peek 为空——
     * 模块词典单词静默不译的持久 worker 回归。与逐词袋同量级计数上限仅作防撞挡板。 */
    private const WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS = 1024;
    private const WORKER_LAYERED_WORDS_CACHE_MAX_ITEMS = 8;
    private const WORKER_WORDS_CACHE_MAX_ITEMS = 4;
    /** 进程袋身份：与 bindDictionaryProcessBags() 共用，禁止匿名登记。 */
    private const BAG_WORKER_WORDS = 'workerWords';
    private const BAG_WORKER_LOCALE_WORDS = 'workerLocaleWords';
    private const BAG_WORKER_MODULE_WORDS = 'workerModuleWords';
    private const BAG_WORKER_GLOBAL_DICTIONARY_WORDS = 'workerGlobalDictionaryWords';
    private const BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS = 'workerGlobalDictionaryLocaleWords';
    private const BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES = 'workerGlobalDictionaryLoadedModules';
    private const BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES = 'workerGlobalDictionaryAllLocales';
    private const BAG_WORKER_GLOBAL_DICTIONARY_WORD = 'workerGlobalDictionaryWord';
    /**
     * One bag, many regions. The dictionary is a process-global fact (files on
     * disk + the worker's resident layers); regions inside
     * {@see BAG_WORKER_LAYERED_WORDS} are addressed by cache_key, and the only
     * two boundaries are the locale chain and the frontend/backend area
     * (shared∪area bags). There is deliberately NO request-level dictionary.
     */
    private const BAG_WORKER_LAYERED_WORDS = 'workerLayeredWords';
    private const BAG_WORKER_TRANSLATED_WORDS = 'workerTranslatedWords';
    /** Skip heavy locale dictionary load when used headroom is below this (was 96MiB — too late on 256M). */
    private const WLS_HEAVY_LOCALE_HEADROOM_BYTES = 128 * 1024 * 1024;
    private const WLS_HEAVY_LOCALE_PRESSURE_THRESHOLD = 0.55;
    protected static array $words = [];
    protected static array $workerWordsCache = [];
    protected static array $workerLocaleWordsCache = [];
    protected static array $workerModuleWordsCache = [];
    protected static array $workerGlobalDictionaryWordsCache = [];
    /** @var array<string, list<array<string, string>>> Immutable incremental dictionaries per generation/locale. */
    protected static array $workerGlobalDictionaryLocaleWords = [];
    /** @var array<string, list<string>> */
    protected static array $workerGlobalDictionaryLoadedModules = [];
    /** @var array<string, bool> */
    protected static array $workerGlobalDictionaryAllLocales = [];
    protected static array $workerGlobalDictionaryWordCache = [];
    protected static array $workerLayeredWordsCache = [];
    protected static array $workerTranslatedWordsCache = [];
    private static ?GlobalDictionaryProviderInterface $globalDictionaryProviderInstance = null;
    /** CLI / no-RequestContext fallback only; live HTTP uses RequestContext bag. */
    private static ?ParserRequestState $cliRequestState = null;
    private static int $translationResolutionDepth = 0;
    /** When true, skip storefront inline-edit HTML/attr marking (attribute helpers). */
    private static int $suppressInlinePhraseMarkDepth = 0;

    /**
     * setup:upgrade CLI 轻词典模式：额外跳过重型 locale 文件驻留等路径。
     * 翻译读路径本身已禁止 DB 全局词典 hydrate；本开关仅由 Setup\Upgrade 进程入口开启。
     * clearWorkerCaches() 不得清除本标志。
     */
    private static bool $setupUpgradeLightDictionary = false;
    
    /**
     * WLS 状态管理注册（请求级数据，需跨请求重置）
     */
    private static bool $stateRegistered = false;
    
    private static function ensureStateRegistered(): void
    {
        if (self::$stateRegistered) {
            return;
        }
        self::$stateRegistered = true;
        
        StateManager::registerResetCallback('Parser::reset', static function () {
            self::$translationResolutionDepth = 0;
            // BUG-291：先 unpin 本请求渲染期 pin 住的 locale 桶，再清请求态——
            // 顺序反了 pinnedRegions 随状态一起丢，pin 永远无法归零，冷 locale 驱逐机制全灭。
            self::unpinRequestRegions();
            self::resetRequestStateBag();
        });
    }

    /**
     * Fiber-safe request bag for layered words / used phrases / loading flags.
     * Process-static copies of these fields race under concurrent WLS Fibers.
     */
    private static function requestState(): ParserRequestState
    {
        if (RequestContext::isInitialized()) {
            $state = RequestContext::get(self::REQUEST_STATE_CONTEXT_KEY);
            if (!$state instanceof ParserRequestState) {
                $state = new ParserRequestState();
                RequestContext::set(self::REQUEST_STATE_CONTEXT_KEY, $state);
            }

            return $state;
        }

        return self::$cliRequestState ??= new ParserRequestState();
    }

    private static function resetRequestStateBag(): void
    {
        if (RequestContext::isInitialized()) {
            $state = RequestContext::get(self::REQUEST_STATE_CONTEXT_KEY);
            if ($state instanceof ParserRequestState) {
                $state->reset();
            }
            RequestContext::remove(self::REQUEST_STATE_CONTEXT_KEY);
        }
        self::$cliRequestState = null;
    }

    /**
     * BUG-291：pin 本请求渲染用区的 locale 桶（每请求每区一次，热路径成本 = 一次 isset）。
     *
     * 词袋/区词典是纯值数组：pin 只影响驱逐决策，不影响读路径语义。
     * 未初始化 RequestContext 的 CLI/进程级路径不 pin——那种路径没有请求边界，
     * pin 了就没有 unpin 时机，会把桶焊死成永久驻留。
     */
    private static function pinRequestRegion(ParserRequestState $requestState, string $region): void
    {
        if (isset($requestState->pinnedRegions[$region]) || !RequestContext::isInitialized()) {
            return;
        }
        $requestState->pinnedRegions[$region] = true;
        // 合成请求（如 process-l1-hydrate）不走 StateManager::reset，只走
        // RequestContext::cleanup：把归还动作挂到 Context 清理上，pin 才不会随
        // 请求态被整体丢弃而永久驻留（同 locale 重复注册按名覆盖，不随区数增长）。
        RequestContext::onCleanup(static function (): void {
            self::unpinRequestRegions();
        }, 'Parser::unpinRequestRegions');
        [$lang] = \explode('|', $region, 2);
        try {
            DictionaryCacheNamespace::pinLocaleBucket($lang);
        } catch (\Throwable) {
        }
    }

    /** 请求收尾：归还本请求 pin 住的全部 locale 桶引用计数。 */
    private static function unpinRequestRegions(): void
    {
        if (!RequestContext::isInitialized()) {
            return;
        }
        $state = RequestContext::get(self::REQUEST_STATE_CONTEXT_KEY);
        if (!$state instanceof ParserRequestState || $state->pinnedRegions === []) {
            return;
        }
        foreach (\array_keys($state->pinnedRegions) as $region) {
            [$lang] = \explode('|', (string)$region, 2);
            try {
                DictionaryCacheNamespace::unpinLocaleBucket($lang);
            } catch (\Throwable) {
            }
        }
        $state->pinnedRegions = [];
    }

    /**
     * @DESC         # 翻译解析函数
     * 运行时词典来自 generated/language/{locale}.{shared|frontend|backend}.php 区袋；无 words.php/union 回退。
     * @AUTH    秋枫雁飞
     * @EMAIL aiweline@qq.com
     * @DateTime: 2021/8/16 22:50
     * 参数区：
     *
     * @param string|array $words
     * @param int|array|string|null $args
     *
     * @return mixed|string|string[]
     * @throws Exception
     * @throws Core
     */
    public static function parse(string|array &$words, int|array|string|null $args = null): mixed
    {
        $words = self::processWords($words);

        if ($args === null) {
            return $words;
        }

        // 如果是字符串 或者 数字
        if (is_string($args) || is_numeric($args)) {
            // 占位符%{} 这种占位符
            if (str_contains($words, '%{1}')) {
                $words = str_replace('%{1}', '%{}', $words);
            }
            $words = str_replace('%{}', $args, $words);
            return $words;
        }
        // 如果是数组
        if (is_array($args)) {
            foreach ($args as $key => $arg) {
                if (is_numeric($key)) {
                    $key += 1;
                }
                $replacement = $arg ?? '';
                // str_replace 的替换参数必须是字符串；兼容占位参数传入数字/数组/对象等情况
                if (is_array($replacement) || is_object($replacement)) {
                    $replacement = json_encode($replacement, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if (!is_string($replacement)) {
                    $replacement = (string)$replacement;
                }
                $words = str_replace('%{' . $key . '}', $replacement, $words);
            }
        }

        return $words;
    }

    /**
     * @DESC         |处理词组
     *
     * 参数区：
     *
     * @param string $words
     *
     * @return string
     * @throws Exception
     */
    protected static function processWords(string $words): string
    {
        // 热路径：读当前请求语言 → 直接从类上按 (语言, 区域) 常驻的词典取值。
        // 有译文就返回；没有就返回原文；词典不在才尝试加载一次。
        $requestState = self::requestState();
        if ($requestState->isLoadingWords) {
            // Dictionary load itself calls __(); never re-enter it.
            return $words;
        }

        self::ensureStateRegistered();
        $requestState->usedWords[$words] = $words;

        $region = self::hotRegionKey();
        $loadingSince = self::$regionLoading[$region] ?? null;
        if ($loadingSince !== null && (\microtime(true) - $loadingSince) < self::REGION_LOADING_LATCH_TIMEOUT_SEC) {
            // 区词典加载/代次指纹解析内部触发 __()（异常消息组装等）时不得重入
            // 本区加载——重入按闩锁-未驻留路径会无限递归。返回原文；该区域本次
            // 加载完成后后续 __() 正常取词。
            // D-FW-36：闩锁带时戳——超过 REGION_LOADING_LATCH_TIMEOUT_SEC 的尸体
            // 闩锁（Fiber 中毁 finally 未跑）不再短路，加载通道自行恢复，
            // 「regionLoading 卡死终身死态」断根。
            return $words;
        }
        // D-FW-32：代次失效渗透——republish bump 代次后化石区必须在下一请求内
        // 被逐出重载。每请求每区验证一次（memo 在请求态袋内），成本摊销后
        // ≈一次数组 isset；指纹解析自身走 NamespaceGenerationSnapshot 快路径。
        self::validateRegionGeneration($requestState, $region);

        $dictionary = self::$regionWords[$region] ?? null;
        if ($dictionary === null) {
            // Only the first miss for this region loads; the attempt is latched so a
            // failed/ empty region is never retried for the life of the worker.
            $dictionary = self::lazyLoadRegion($region);
        }
        // BUG-291：区在使用即 pin——不只加载时。袋早已驻留而本次请求首个 __() 命中
        // 热路径时 lazyLoadRegion 根本不会跑，pin 必须在这条每请求必经路径上。
        self::pinRequestRegion($requestState, $region);

        $translated = $dictionary[$words] ?? null;
        if (\is_string($translated) && $translated !== '') {
            return $translated;
        }

        // Untranslated: the source string is the answer. No second lookup chain.
        return $words;
    }

    /**
     * Resident dictionary per dictionary region, keyed `<lang>|<area>`.
     *
     * The dictionary is a process-global fact and the region is (request locale,
     * frontend/backend area) — nothing else. This is the only dictionary store the
     * __() hot path touches: one static read, then one array lookup.
     *
     * BUG-204：这个袋必须可逐出。每个 (lang,area) 区的 immutable 副本实测 ~6-12MB
     * （en_US.shared 5.7MB + frontend 0.4MB + 拷贝放大），43 locale × 2 area 全驻留
     * 即 ~500MB 必爆。历史上它不在 DictionaryCacheNamespace 绑定袋里，shed/compact
     * 全链扫不到，是 worker 基线棘轮冲顶、准入 50MB 线拒绝一切请求（间歇 503）的主根。
     *
     * @var array<string, array<string, string>>
     */
    private static array $regionWords = [];

    /**
     * 驻留区 LRU（插入序，队首最冷）。逐出只发生在新区加载之后，
     * 因此当前正在渲染的区永远在队尾、不会被自己的加载逐出。
     *
     * @var list<string>
     */
    private static array $regionLru = [];

    /** @var array<string, int> 每区加载时估算字节（entries × 均值系数） */
    private static array $regionBytes = [];

    /** 驻留区总字节预算：超过则逐出最冷区（env `phrase_region_resident_max_bytes` 可调）。 */
    private const REGION_RESIDENT_MAX_BYTES = 48 * 1024 * 1024;
    /** 驻留区数量上限：预算之外的独立护栏（防小字典多区堆积）。 */
    private const REGION_RESIDENT_MAX_COUNT = 6;

    /**
     * Regions whose dictionary was already loaded (or failed to load). Latched so a
     * region is attempted exactly once per process, and so a missing region returns
     * the source string immediately instead of re-running the loader.
     *
     * D-FW-36：闩锁语义只对「成功装载」（含合法空区）有效——加载失败必须移除闩锁
     * 转入退避重试（$regionLoadFailures），否则失败被伪装成合法空区终身锁死。
     *
     * @var array<string, true>
     */
    private static array $regionLoadAttempted = [];

    /**
     * D-FW-36：区域加载失败退避账（region => microtime(true) 失败时刻）。
     *
     * 死态根因（b3w11 定罪二形态①）：loadMerged 异常被吞返回空数组照样驻留盖戳，
     * 「空驻留+戳匹配」终身死态——该语种全键英文，二次 bump 才偶然可愈。
     * 修复后失败不驻留不盖戳，按本账退避重试：窗口内 miss 直达原文零 I/O
     * （防逐词重载风暴），窗口过期下一次 miss 重试——loader 痊愈即自愈，
     * 不需要二次 bump、不需要 reload、不需要 worker 换代。
     *
     * @var array<string, float>
     */
    private static array $regionLoadFailures = [];

    /** D-FW-36：加载失败重试退避窗口（秒）。 */
    private const REGION_LOAD_FAILURE_BACKOFF_SEC = 10.0;

    /** D-FW-36：regionLoading 闩锁超时（秒）——尸体闩锁自愈窗口，见 $regionLoading。 */
    private const REGION_LOADING_LATCH_TIMEOUT_SEC = 10.0;

    /**
     * D-FW-32：驻留区加载时的词典代次指纹（region => fingerprint|null）。
     *
     * 区域袋按 (lang|area) 键控、本身无代次维度；这份戳就是代次维度——
     * 加载时记录 localeChain 的命名空间代次指纹，此后每请求首用比对，
     * 不一致即逐出重载。`null` 表示加载发生在活跃事务内（无法验证），
     * 其后验证会把该区视为陈旧并刷新一次。
     *
     * @var array<string, ?string>
     */
    private static array $regionGenerationStamps = [];

    /**
     * 区加载进行中标记（region => microtime(true) 置位时刻）：processWords 据此拒绝重入，
     * 防 loadMerged/代次指纹解析内部触发 __() 时无限递归。
     *
     * D-FW-36：时戳化+超时自愈（b3w11 定罪二形态②）——Fiber 中毁 finally 不跑时
     * 闩锁永真，而 processWords 的闩锁短路先于代次验证，bump 无限次也无效，
     * 唯一收敛曾是 worker 换代（死亡 worker 持续烘焙毒叶）。时戳化后超过
     * REGION_LOADING_LATCH_TIMEOUT_SEC 的尸体闩锁视为不存在，加载通道自行恢复。
     * 新鲜闩锁的递归护栏语义不变。
     *
     * @var array<string, float>
     */
    private static array $regionLoading = [];

    private static function hotRegionKey(): string
    {
        return WelineEnv::getLangLocal() . '|' . self::dictionaryArea();
    }

    /**
     * Load one region's dictionary straight from its own files — this worker,
     * this locale, this area, nothing else.
     *
     * Files are the source of truth: no shared-memory hop, no cache pool, no bag
     * and no module walk. Measured on this machine for a 3.15MB region:
     * `include` (cold, in-worker) 13.6ms once, then the resident static array
     * answers every later __() in 0.007µs — while a shared-memory-service read
     * of the same data costs 13.6ms *every time*, i.e. no saving at all.
     *
     * The attempt is latched before the I/O so a missing/empty region is never
     * retried for the life of the worker.
     *
     * D-FW-36：闩锁只锁「成功装载」（含合法空区）。加载失败不驻留不盖戳不上闩，
     * 转入 $regionLoadFailures 退避账——窗口内零 I/O，窗口过期重试自愈；
     * 「空驻留+戳匹配」终身死态（b3w11 定罪二形态①）在此断根。
     *
     * @return array<string, string>
     */
    private static function lazyLoadRegion(string $region): array
    {
        if (isset(self::$regionLoadAttempted[$region])) {
            // BUG-204：袋可能被 locale 驱逐/压扫清空而闩锁仍在——驱逐后若按闩锁短路
            // 返回空数组，该 lang+area 的翻译终身全灭（worker 生命周期内永不重载）。
            // 闩锁语义只对「驻留中的失败/空区」有效；袋不在了必须重载。
            if (isset(self::$regionWords[$region])) {
                self::touchRegionLru($region);
                return self::$regionWords[$region];
            }
            unset(self::$regionLoadAttempted[$region]);
        }
        // D-FW-36：失败退避闸——窗口内直达空数组零 I/O（防逐词重载风暴）；
        // 窗口过期放行重试（loader 痊愈即自愈）。失败不驻留后这是唯一风暴防线。
        $failedAt = self::$regionLoadFailures[$region] ?? null;
        if ($failedAt !== null && (\microtime(true) - $failedAt) < self::REGION_LOAD_FAILURE_BACKOFF_SEC) {
            return [];
        }

        [$lang, $area] = \explode('|', $region, 2);
        $words = [];
        // D-FW-32：先取代次戳再加载——发布序是「先写袋文件、后 bump 代次」，
        // 先读戳保证戳永不比内容新；戳在 I/O 期间变旧无害（验证会再刷一次）。
        $generationStamp = self::currentRegionGenerationStamp($lang);
        self::$regionLoading[$region] = \microtime(true);
        try {
            // BUG-208：字节账改用 memory_get_usage() 真实增量记账——采样估算器把
            // en_US 31k 词区算成 ~5.7MB 而实测驻留 ~10MB（哈希桶/zval 开销被腰斩），
            // 48MB 预算名义下真实驻留可翻近一倍，直接喂大 worker 棘轮。测量窗覆盖
            // 整个 loadMerged：瞬时合并副本在返回前释放、不计入净差值，留下的就是
            // 该区词典的净驻留成本；采样估算降级为地板兜底（GC 负噪声时取大者）。
            $usageBeforeLoad = \memory_get_usage();
            $loadFailed = false;
            try {
                $words = \Weline\Framework\Manager\ObjectManager::getInstance(
                    \Weline\Framework\Phrase\DictionaryLoaderInterface::class
                )->loadMerged($lang, $area);
            } catch (\Throwable) {
                $words = [];
                $loadFailed = true;
            }
            if (!\is_array($words)) {
                // loader 契约破坏（非数组返回）视同失败——绝不驻留畸形内容。
                $words = [];
                $loadFailed = true;
            }

            if ($loadFailed) {
                // D-FW-36 形态①根治：失败不驻留、不盖戳、不上闩——「空驻留+戳匹配」
                // 终身死态断根。记入退避账（窗口内零 I/O），fail-open 返空数组
                // （翻译输出原文，页面不炸），窗口过期自然重试。
                unset(self::$regionLoadAttempted[$region]);
                self::$regionLoadFailures[$region] = \microtime(true);
                return [];
            }

            // 成功装载（含合法空区）才上闩、驻留、盖戳。
            self::$regionLoadAttempted[$region] = true;
            unset(self::$regionLoadFailures[$region]);
            self::$regionWords[$region] = $words;
            self::$regionGenerationStamps[$region] = $generationStamp;
            $measured = \memory_get_usage() - $usageBeforeLoad;
            self::$regionBytes[$region] = \max($measured, self::estimateRegionBytes($words), 4096);
            self::touchRegionLru($region);
            // BUG-350：先 pin 再执法。并发 fiber 场景下，其余区可能全部被其他请求 pin 住，
            // 执法循环跳过 pin 区后唯一能选中的「未 pin 最冷区」就是刚加载的本区——
            // 逐出后 return self::$regionWords[$region] 读到 null，lazyLoadRegion() 违反
            // array 返回类型直接 TypeError，整个 __() 热路径全灭（用户发消息即崩）。
            // pin 必须在执法之前建立，本区才有资格被跳过；pin 不了（CLI/无 RequestContext）
            // 也不执法——宁超预算等自然归还，不可自残。
            try {
                self::pinRequestRegion(self::requestState(), $region);
            } catch (\Throwable) {
            }
            $canSelfEvictProtect = DictionaryCacheNamespace::isLocaleBucketPinned($lang);
            // 驻留预算执法：插入后再逐出，当前区必在队尾受保护。
            // 同步触碰 locale 桶，让 DictionaryCacheNamespace 的 LRU/重袋驱逐知道此语种活跃。
            self::enforceRegionResidency($canSelfEvictProtect ? $region : null);
            try {
                DictionaryCacheNamespace::touchLocaleBucket($lang);
            } catch (\Throwable) {
            }
        } finally {
            unset(self::$regionLoading[$region]);
        }

        // 双保险：极端路径（pin 失败/CLI 无 pin 能力）下区仍可能被逐出，
        // 返回前校验——缺失时直接返回本地副本，宁可让 GC 回收也不返回 null。
        $resident = self::$regionWords[$region] ?? null;
        if (!\is_array($resident)) {
            return $words;
        }

        return $resident;
    }

    /**
     * 冷启动钉洪分离：READY 前顺序驻留 warm locale 的区词典（frontend+backend）。
     *
     * 背景（2026-12-08 生产实证）：Worker 冷启动后首批请求并发触发 lazyLoadRegion，
     * 每区 ~6-10MB 的 immutable 大数组与请求洪流在 arena 内交错落位，每页被零星
     * 活钉扎住退不回 OS——real 斜率冷启动 11.4MB/req（暖态 0.3-1.0），2.5 分钟一代。
     * 本方法把这些大数组的加载挪到 READY 前的单线程 warmup 窗口：彼此相邻分配、
     * 无并发交错，碎片钉扎最小化；LRU/字节账语义不变（超预算照样逐最冷区）。
     *
     * fail-open：单区失败/异常不阻断 boot；加载经 lazyLoadRegion 正常闩锁/盖戳/记账。
     *
     * @param list<string> $locales
     */
    private static function preloadResidentDictionaryRegions(array $locales): void
    {
        $areas = ['frontend', 'backend'];
        $loaded = 0;
        foreach ($locales as $lang) {
            $lang = \trim((string)$lang);
            if ($lang === '') {
                continue;
            }
            foreach ($areas as $area) {
                try {
                    $region = $lang . '|' . $area;
                    self::lazyLoadRegion($region);
                    // 预热只加载不渲染，不享有请求级 pin 保护：不归还 pin 时
                    // enforceRegionResidency 会跳过全部区，48MB/6 区预算失效
                    // （实测 48 locale × 2 area = 96 区全驻留 634.6MB，进程峰值 ~669MB）。
                    self::releaseWarmupRegionPin($region);
                    ++$loaded;
                } catch (\Throwable) {
                    // 单区失败不阻断 boot——运行时 miss 路径会按退避账自然重试。
                }
                // 每区之间让出 fiber，避免长串同步加载饿死 IPC/调度。
                try {
                    SchedulerSystem::yield();
                } catch (\Throwable) {
                }
            }
        }
        if (\function_exists('w_log_info')) {
            \w_log_info('[PhraseParser] resident dictionary region preload done locales='
                . \count($locales) . ' regions_loaded=' . $loaded);
        }
    }

    /**
     * 预热加载后归还本区 pin，让 LRU/字节预算照常执法。
     *
     * pin 是请求级保护（活跃 Fiber 正在渲染该区）；预热是单线程顺序加载、
     * 不渲染，持有 pin 只会让 {@see enforceRegionResidency()} 跳过全部区，
     * 使 48MB/6 区预算形同虚设。只归还本区那一次 pin，其它 Fiber 的 pin 不受影响；
     * 后续真实使用会在 {@see pinRequestRegion()} 重新建立保护。
     */
    private static function releaseWarmupRegionPin(string $region): void
    {
        $state = self::requestState();
        if (!isset($state->pinnedRegions[$region])) {
            return;
        }
        unset($state->pinnedRegions[$region]);
        [$lang] = \explode('|', $region, 2);
        try {
            DictionaryCacheNamespace::unpinLocaleBucket($lang);
        } catch (\Throwable) {
        }
        // 以本区为保护者执法：刚加载的区不被自己这一轮逐出，更冷的先走。
        self::enforceRegionResidency($region);
    }

    /**
     * D-FW-32：区域词典代次验证（每请求每区至多一次，memo 在请求态袋）。
     *
     * republish 提交后 bump 命名空间代次（叶 global/i18n/{locale} 或根），
     * 但区域袋按 (lang|area) 键控、无代次维度——bump 前已驻留的区终身是化石
     * （生产实证：republish 后老 worker 永不收敛，server:reload 是唯一收敛手段）。
     * 本验证是拉侧权威兜底：比对驻留戳与当前指纹，不一致即逐出（下次 __()
     * miss 即时重载新袋）。IPC 推送（advance/reconcile）只加速进程快照刷新，
     * 不作为正确性前提——与代次架构「best-effort 推送 + 懒验证权威」哲学一致。
     *
     * 验证失败（事务中指纹 null、权威不可用等）一律 fail-open：宁可慢一代，
     * 不可因验证自身故障把翻译炸掉。
     */
    private static function validateRegionGeneration(ParserRequestState $requestState, string $region): void
    {
        if (isset($requestState->regionGenerationChecked[$region])) {
            return;
        }
        // memo 先置位再验证：指纹解析内部若触发 __()（异常消息组装），
        // 重入的验证看到 memo 已置位即返回，不构成递归。
        $requestState->regionGenerationChecked[$region] = true;
        try {
            if (!isset(self::$regionWords[$region])) {
                // 未驻留的区无需验证——miss 时自然走加载。
                return;
            }
            [$lang] = \explode('|', $region, 2);
            $current = self::currentRegionGenerationStamp($lang);
            if ($current === null) {
                // 活跃事务中/指纹解析故障：本次不验证，下请求再说。
                return;
            }
            $stamped = \array_key_exists($region, self::$regionGenerationStamps)
                ? self::$regionGenerationStamps[$region]
                : null;
            if ($stamped === $current) {
                return;
            }
            self::evictRegion($region, 'generation_change');
        } catch (\Throwable) {
            // 验证簿记绝不许炸热路径。
        }
    }

    /**
     * 当前语言回退链的词典代次指纹（已归一化）。
     *
     * 指纹按 localeChain（含 en_US/网站默认语回退）取叶命名空间——
     * republish bump 叶或根都改变它。`process|` 前缀只标记「请求外进程级解析」
     * 的来源，与代次内容无关：剥离后预热/boot 期与请求内对同一代次的读取
     * 比较相等，不产生假失配。返回 null = 本次不可验证（活跃事务/解析异常）。
     */
    private static function currentRegionGenerationStamp(string $lang): ?string
    {
        try {
            $fingerprint = DictionaryCacheNamespace::fingerprint(self::localeChain($lang));
            if (!\is_string($fingerprint)) {
                return null;
            }
            if (\str_starts_with($fingerprint, 'process|')) {
                return \substr($fingerprint, 8);
            }

            return $fingerprint;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 估算一个区词典的进程内字节。实测 en_US.shared(29k 词) 5.7MB ⇒ ~200B/词含键；
     * 键长在 PHP 数组里是驻留成本的大头，这里按键值串长 + zval/桶固定开销计。
     *
     * @param array<string, string> $words
     */
    private static function estimateRegionBytes(array $words): int
    {
        // 采样最多 256 个键值对估算均值，全量遍历 29k 词每次加载要花 ~3ms，不值得。
        $sum = 0;
        $n = 0;
        foreach ($words as $k => $v) {
            $sum += \strlen((string)$k) + \strlen((string)$v) + 96;
            $n++;
            if ($n >= 256) {
                break;
            }
        }
        if ($n === 0) {
            return 4096;
        }
        $avg = $sum / $n;

        return (int)($avg * \count($words)) + 4096;
    }

    private static function touchRegionLru(string $region): void
    {
        self::$regionLru = \array_values(\array_filter(
            self::$regionLru,
            static fn(string $r): bool => $r !== $region,
        ));
        self::$regionLru[] = $region;
    }

    /**
     * 驻留预算执法：总字节/区数超限时逐出最冷区（队首）。
     * 只在加载后调用——最后一个入队的（刚加载的）区不被逐出，零自残窗口。
     *
     * BUG-291：跳过 locale 被 pin 的区——活跃 Fiber 正在渲染它，逐出后下次 __() miss
     * 必然重载一个全新驻留副本，而旧副本在 Fiber 存活期内 GC 不可达，等于把
     * 「超预算」直接兑现成「双倍驻留」。pin 区让位给未 pin 区承担驱逐。
     */
    private static function enforceRegionResidency(?string $protectedRegion = null): void
    {
        $maxBytes = self::regionResidentMaxBytes();
        $total = \array_sum(self::$regionBytes);
        while (\count(self::$regionLru) > 1
            && ($total > $maxBytes || \count(self::$regionLru) > self::REGION_RESIDENT_MAX_COUNT)
        ) {
            $coldest = null;
            foreach (self::$regionLru as $candidate) {
                // BUG-350：刚加载完尚未返回的区永不自残——它是调用方即将 return 的对象。
                if ($protectedRegion !== null && $candidate === $protectedRegion) {
                    continue;
                }
                [$candidateLang] = \explode('|', (string)$candidate, 2);
                try {
                    if (DictionaryCacheNamespace::isLocaleBucketPinned($candidateLang)) {
                        continue;
                    }
                } catch (\Throwable) {
                }
                $coldest = $candidate;
                break;
            }
            if ($coldest === null) {
                // 全是 pin 区：驱逐只会让驻留更糟，超预算也认——pin 随请求结束自然归还。
                break;
            }
            self::evictRegion($coldest, 'lru_budget');
            $total = \array_sum(self::$regionBytes);
        }
    }

    private static function regionResidentMaxBytes(): int
    {
        try {
            $configured = Env::get('phrase_region_resident_max_bytes', self::REGION_RESIDENT_MAX_BYTES);
            if (\is_numeric($configured) && (int)$configured > 0) {
                return (int)$configured;
            }
        } catch (\Throwable) {
        }

        return self::REGION_RESIDENT_MAX_BYTES;
    }

    /**
     * 逐出一个区：词典 + 闩锁 + LRU + 字节账。
     * 重载成本 = 下次 __() miss 时一次 include（opcache SHM 内 ~13ms 冷 / ~1ms 热），
     * 这是「慢一次」换「不 OOM」的设计交易。
     */
    private static function evictRegion(string $region, string $reason): void
    {
        $freed = self::$regionBytes[$region] ?? 0;
        unset(
            self::$regionWords[$region],
            self::$regionLoadAttempted[$region],
            self::$regionGenerationStamps[$region],
            self::$regionBytes[$region],
            self::$regionLoadFailures[$region]
        );
        self::$regionLru = \array_values(\array_filter(
            self::$regionLru,
            static fn(string $r): bool => $r !== $region,
        ));
        if (\class_exists(MemDiag::class, false) || \class_exists(MemDiag::class)) {
            MemDiag::event('phrase_region_evict', [
                'region' => $region,
                'reason' => $reason,
                'freed_bytes' => $freed,
                'resident_regions' => \count(self::$regionLru),
                'resident_bytes' => \array_sum(self::$regionBytes),
            ]);
        }
    }

    /**
     * 供 DictionaryCacheNamespace 的 locale 桶驱逐调用：该 lang 的所有 area 区全部逐出。
     * 袋被 purge 但闩锁留存的「翻译全灭」缺陷由本函数闭环——驱逐必连闩锁一起清。
     *
     * @return list<string> 被逐出的区
     */
    public static function evictRegionsForLocale(string $locale): array
    {
        $locale = \trim($locale);
        if ($locale === '') {
            return [];
        }
        $evicted = [];
        foreach (\array_keys(self::$regionWords) as $region) {
            [$lang] = \explode('|', (string)$region, 2);
            if ($lang === $locale) {
                self::evictRegion((string)$region, 'locale_bucket_evict');
                $evicted[] = (string)$region;
            }
        }
        // 闩锁孤儿同理：袋已空（可能先被 purgeBoundBagsForLocale 扫掉）但闩锁还在的区也清闩。
        // D-FW-32：代次戳与闩锁同生命周期，孤儿戳一并清。
        foreach (\array_keys(self::$regionLoadAttempted) as $region) {
            [$lang] = \explode('|', (string)$region, 2);
            if ($lang === $locale && !isset(self::$regionWords[$region])) {
                unset(self::$regionLoadAttempted[$region]);
            }
        }
        foreach (\array_keys(self::$regionGenerationStamps) as $region) {
            [$lang] = \explode('|', (string)$region, 2);
            if ($lang === $locale && !isset(self::$regionWords[$region])) {
                unset(self::$regionGenerationStamps[$region]);
            }
        }

        return $evicted;
    }

    /**
     * Run $fn with inline phrase marking suppressed (attribute [[W18N]] helpers).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function withoutInlinePhraseMark(callable $fn): mixed
    {
        self::$suppressInlinePhraseMarkDepth++;
        try {
            return $fn();
        } finally {
            self::$suppressInlinePhraseMarkDepth = \max(0, self::$suppressInlinePhraseMarkDepth - 1);
        }
    }

    private static function maybeMarkInlinePhrase(string $source, string $translated): string
    {
        if (self::$suppressInlinePhraseMarkDepth > 0 || self::translationResolutionDepth() > 1) {
            return $translated;
        }
        try {
            // __() may render inside HTML attributes (aria-label / title / alt).
            // Use session-gated attribute() → [[W18N:…]] (never call wrapAttribute
            // directly — that skips the session gate). Body <w-i18n-phrase> stays
            // for Taglib @lang emit(false) / explicit InlinePhraseMarker::body().
            return \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\View\InlineEditRenderingInterface::class
            )->markAttribute($source, $translated);
        } catch (\Throwable) {
            return $translated;
        }
    }
    
    /**
     * 获取请求生命周期内使用的翻译词
     * @return array
     */
    public static function getUsedWords(): array
    {
        return self::requestState()->usedWords;
    }
    
    /**
     * 获取请求生命周期内使用的翻译词及其翻译
     * @return array
     */
    public static function getUsedWordsWithTranslations(): array
    {
        $result = [];
        $requestState = self::requestState();
        $layers = self::getCurrentLayeredWords();
        $layerCacheKey = (string)($layers['cache_key'] ?? '');
        foreach ($requestState->usedWords as $word) {
            $translationCacheKey = $layerCacheKey . '|' . $word;
            $requestWords = &DictionaryCacheNamespace::requestBag(
                $requestState->translatedWords,
                self::workerTranslatedWordCacheMax(),
                self::layerLocales($layers),
            );
            if (!\array_key_exists($translationCacheKey, $requestWords)) {
                $requestWords[$translationCacheKey] = self::translateWordFromLayers($word, $layers);
            }
            $result[$word] = $requestWords[$translationCacheKey];
        }
        return $result;
    }

    /**
     * Materialized dictionary for one dictionary region.
     *
     * A region is (locale, area): `$lang` defaults to the request locale and
     * `$area` to the request area (frontend/backend). Callers that already know
     * which dictionary they need pass it explicitly instead of relying on the
     * ambient request — that is what keeps frontend and backend dictionaries
     * from being confused inside one worker.
     *
     * @param string|null $lang Explicit locale; null = current request locale.
     * @param string|null $area Explicit area (frontend|backend); null = request area.
     */
    public static function getWords(?string $lang = null, ?string $area = null)
    {
        if (self::translationResolutionDepth() > 0 || self::requestState()->isLoadingWords) {
            return self::$words;
        }

        self::enterTranslationResolution();
        try {
            return self::loadWords($lang, $area);
        } finally {
            self::leaveTranslationResolution();
        }
    }

    private static function loadWords(?string $lang = null, ?string $area = null): array
    {
        $locales = self::localeChain($lang ?? WelineEnv::getLangLocal());
        // An exclusive request must neither load public dictionaries nor publish
        // its empty public layer into the worker-wide materialized cache.
        if (EventDictionary::isExclusive(WelineEnv::getLangLocal())) {
            return self::$words = [];
        }

        if (Runtime::isPersistent()) {
            self::ensureStateRegistered();
            // 词典只有一份：区域记录（layer）就是权威来源，按区域拍平成一份词表返回。
            // 不再复制进第二个袋（旧 BAG_WORKER_MATERIALIZED_WORDS 已删除），
            // 区域失效由 getCurrentLayeredWords() 的 cache_key 代际负责。
            return self::$words = self::materializeLayeredWords(
                self::getCurrentLayeredWords($lang, $area)
            );
        }
        // 确保 WLS 状态管理已注册
        self::ensureStateRegistered();
        
        // 防止循环调用：如果正在加载翻译文件，直接返回空数组或已加载的词
        $requestId = Runtime::isPersistent() ? RequestContext::getId() : null;
        $currentLang = $lang ?? WelineEnv::getLangLocal();
        $requestModules = self::resolveRequestModules();
        $requestCacheKey = self::buildWordsCacheKey($currentLang, $requestModules);
        $requestState = self::requestState();
        if ($requestId !== null
            && $requestState->wordsId === $requestId
            && $requestState->wordsKey === $requestCacheKey
            && isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey])
        ) {
            self::$words = DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey];
            return self::$words;
        }

        if (isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey])) {
            self::$words = DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey];
            self::$loaded = true;
            $requestState->loadedLang = $currentLang;
            $requestState->wordsId = $requestId;
            $requestState->wordsKey = $requestCacheKey;
            return self::$words;
        }
        
        // WLS 模式下：检查语言是否变化，如果变化需要重新加载词典
        if (self::$loaded && $requestState->loadedLang !== null && $requestState->loadedLang !== $currentLang) {
            self::$loaded = false;
            self::$words = [];
        }
        
        // 仅加载一次翻译到对象self::$words
        if (!isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey])) {
            // 设置加载标志，防止循环调用
            $requestState->isLoadingWords = true;
            
            try {
                // 先访问缓存
                if (Runtime::isPersistent()) {
                    self::$words = self::buildWordsFromWorkerCache($currentLang, $requestModules);
                    DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey] = self::$words;
                    self::$loaded = true;
                    $requestState->loadedLang = $currentLang;
                    $requestState->wordsId = $requestId;
                    $requestState->wordsKey = $requestCacheKey;
                    return self::$words;
                }

                // 获取当前请求关联的所有模块（支持多模块）
                $modules = [];
                try {
                    /**@var Request $request */
                    $request = ObjectManager::getInstance(Request::class);
                    $modules = $request->getModules() ?: [];
                    $moduleName = $request->getModuleName();
                    if (!empty($moduleName)) {
                        $modules[] = $moduleName;
                    }
                    // 过滤空值
                    $modules = array_filter($modules, fn($m) => !empty($m));
                } catch (\Exception $e) {
                    // 如果无法获取模块名，继续使用总词典
                }
                $lang = $currentLang;
                // 词典袋只进 Worker 进程：模块 CSV + 语种文件按需加载；禁止 phrase Shared Memory 整袋。
                $module_words = [];
                foreach ($modules as $module_name) {
                    $words = self::loadModuleWordsForLocaleChain($module_name, $lang);
                    // 后加载的模块词典会覆盖先加载的（优先级：后添加的模块 > 先添加的模块）
                    $module_words = \array_replace($module_words, $words);
                }
                $all_words = self::loadLocaleWordsForLocaleChain($lang, $modules);

                // 合并：模块词典优先，总词典作为补充（模块词典覆盖总词典）。
                // 用 array_replace 而不是 array_merge：词典是「词 => 译文」，同词只能有一条，
                // 累积合并必须去重，否则重复词条会一路复制进更大的袋。
                self::$words = \array_replace($all_words, $module_words);
                DictionaryCacheNamespace::processBag(self::BAG_WORKER_WORDS, self::$workerWordsCache, self::WORKER_WORDS_CACHE_MAX_ITEMS, $locales)[$requestCacheKey] = self::$words;
                $requestState->wordsId = $requestId;
                $requestState->wordsKey = $requestCacheKey;
            } finally {
                // 清除加载标志
                $requestState->isLoadingWords = false;
            }
            self::$loaded = true;
            $requestState->loadedLang = $currentLang;
        }
        return self::$words ?? [];
    }

    private static function translationResolutionDepth(): int
    {
        if (Context::hasCurrent()) {
            return (int)Context::current()->get(self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY, 0);
        }

        return self::$translationResolutionDepth;
    }

    private static function enterTranslationResolution(): void
    {
        if (Context::hasCurrent()) {
            $context = Context::current();
            $context->set(
                self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY,
                (int)$context->get(self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY, 0) + 1,
            );
            return;
        }

        ++self::$translationResolutionDepth;
    }

    private static function leaveTranslationResolution(): void
    {
        if (Context::hasCurrent()) {
            $context = Context::current();
            $depth = (int)$context->get(self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY, 0);
            if ($depth <= 1) {
                $context->remove(self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY);
                return;
            }
            $context->set(self::TRANSLATION_RESOLUTION_DEPTH_CONTEXT_KEY, $depth - 1);
            return;
        }

        self::$translationResolutionDepth = max(0, self::$translationResolutionDepth - 1);
    }

    public static function preloadWorkerDictionaries(): void
    {
        self::ensureStateRegistered();

        // Persistent Workers stay route-scoped for *module* dictionaries: the
        // first request discovers its controller, layout and query modules, and
        // preloading every active module here multiplies startup RSS by the
        // Worker count. The global file layer is a different thing — bounded by
        // one locale chain, read by every storefront request — so exactly that
        // layer is warmed, for the locales an operator declared.
        //
        // Scope is deliberately NOT discoverPreloadLanguages(): on a persistent
        // runtime that list merges every generated locale, which is the RSS
        // blow-up the route-scoped rule above exists to prevent.
        if (Runtime::isPersistent()) {
            $warmLocales = self::discoverWorkerGlobalDictionaryLocales();
            // BUG-252：词袋 SHM 优先权抢占必须在任何运行时袋编译之前——SHM 先入
            // 终身占（opcache 无驱逐），boot 期段全空，热袋先编译者永久享受
            // 「include 零堆成本」；冷 locale 后到受余量地板拦截。预热只编译不驻留，
            // 区词典运行时驻留仍由 lazyLoadRegion LRU/字节账治理，语义不重叠。
            try {
                \Weline\I18n\Service\LocaleAreaDictionaryLoader::prewarmHotLocaleBags($warmLocales);
            } catch (\Throwable) {
                // 预热失败不阻断 boot——shmCanAdmit 运行时防线仍在兜底。
            }
            foreach ($warmLocales as $lang) {
                self::getLayeredWords($lang, [], null);
            }
            // 冷启动钉洪分离：READY 前顺序驻留 warm locale 的区词典（frontend+backend），
            // 大数组彼此相邻落位，消灭首批请求并发懒加载造成的 arena 交错碎片洪峰。
            self::preloadResidentDictionaryRegions($warmLocales);

            return;
        }

        $languages = self::discoverPreloadLanguages();
        $modules = [];
        foreach (Env::getInstance()->getActiveModules() as $module) {
            if (!empty($module['name'])) {
                $modules[] = (string)$module['name'];
            }
        }
        $modules = \array_values(\array_unique(\array_filter($modules)));

        // 预热只读文件层；禁止整表 DB 词典 hydrate（__() 读路径同样禁止）。
        foreach ($languages as $lang) {
            self::getLayeredWords($lang, [], null);
            foreach ($modules as $moduleName) {
                self::loadModuleWords($moduleName, $lang);
                self::getLayeredWords($lang, [$moduleName], null);
            }
        }
    }

    public static function setSetupUpgradeLightDictionary(bool $enabled): void
    {
        self::$setupUpgradeLightDictionary = $enabled;
    }

    public static function isSetupUpgradeLightDictionary(): bool
    {
        return self::$setupUpgradeLightDictionary;
    }

    public static function clearWorkerCaches(): void
    {
        DictionaryCacheNamespace::clearProcessMemoryStore();
        self::$words = [];
        self::$workerWordsCache = [];
        self::$workerLocaleWordsCache = [];
        self::$workerModuleWordsCache = [];
        self::$workerGlobalDictionaryWordsCache = [];
        self::$workerGlobalDictionaryLocaleWords = [];
        self::$workerGlobalDictionaryLoadedModules = [];
        self::$workerGlobalDictionaryAllLocales = [];
        self::$workerGlobalDictionaryWordCache = [];
        self::$workerLayeredWordsCache = [];
        self::$regionWords = [];
        self::$regionLoadAttempted = [];
        self::$regionGenerationStamps = [];
        self::$regionLru = [];
        self::$regionBytes = [];
        self::$regionLoadFailures = [];
        self::$regionLoading = [];
        self::$workerTranslatedWordsCache = [];
        GlobalDictionaryModuleBagCache::resetProcessPoolHandle();
        self::$globalDictionaryProviderInstance = null;
        self::resetRequestStateBag();
        self::$loaded = false;
        self::$translationResolutionDepth = 0;
        // 保留 setupUpgradeLightDictionary：升级进程内清缓存不得重新打开 DB 词典 hydrate。
        self::bindDictionaryProcessBags();
    }

    /** 将 Phrase 进程袋绑定到 DictionaryCacheNamespace，供 locale 桶清理回扫。 */
    private static function bindDictionaryProcessBags(): void
    {
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_WORDS, self::$workerWordsCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_LAYERED_WORDS, self::$workerLayeredWordsCache);
        DictionaryCacheNamespace::bindProcessBag(self::BAG_WORKER_TRANSLATED_WORDS, self::$workerTranslatedWordsCache);
        // Whole-locale/module dictionary bags (file-backed) — soft pressure drops cold locales.
        GlobalDictionaryModuleBagCache::bindProcessBag();
    }

    /**
     * Clear the request-scoped "used phrases" bag without dropping dictionary caches.
     *
     * Long CLI flows (setup:upgrade) accumulate every __() into $usedWords. Embedding that
     * bag into storefront runtime JSON (Frontend head) can explode memory and stall for minutes.
     */
    public static function clearUsedWords(): void
    {
        $state = self::requestState();
        $state->usedWords = [];
        $state->translatedWords = [];
    }

    private static function buildWordsFromWorkerCache(string $lang, array $modules): array
    {
        $module_words = [];
        foreach ($modules as $module_name) {
            $module_words = \array_merge($module_words, self::loadModuleWordsForLocaleChain($module_name, $lang));
        }

        // Persistent Workers：只合并区袋 shared∪requestArea，禁止整袋 {locale}.php。
        if (Runtime::isPersistent()) {
            return \array_merge(self::loadLocaleAreaBagsForWorker($lang), $module_words);
        }

        return \array_merge(self::loadLocaleWordsForLocaleChain($lang, $modules), $module_words);
    }

    /**
     * Layered dictionary record for one dictionary region.
     *
     * Region = (locale, area). Both are explicit parameters so a caller that
     * already knows its region (e.g. an admin page, or a prefetch for another
     * locale) never inherits the wrong dictionary from the ambient request.
     *
     * @param string|null $lang null = current request locale
     * @param string|null $area frontend|backend; null = current request area
     */
    private static function getCurrentLayeredWords(?string $lang = null, ?string $area = null): array
    {
        $lang ??= WelineEnv::getLangLocal();
        $area ??= self::dictionaryArea();
        $modules = self::resolveRequestModules();
        $locales = self::localeChain($lang);
        // Modules can be appended by widget hooks during the same request, and
        // the locale can be switched by a nested template context. Compare
        // those small request-local inputs before rebuilding the persistent
        // cache key (which may stat() every locale/module dictionary file).
        $normalizedModules = \array_values(\array_unique(\array_map(
            [self::class, 'getFullModuleName'],
            \array_filter($modules),
        )));
        \sort($normalizedModules);
        $scopeSignature = $lang . '|' . $area . '|' . \implode(',', $normalizedModules)
            . '|chain:' . \implode(',', $locales);

        // 事务中不装词典、不把空层写进本请求。已驻留的层只读；没有就先用原文。
        if (\Weline\Framework\Database\TransactionContext::activeTransactionConnectionCount() > 0) {
            return self::publishedLayeredWords($lang, $normalizedModules)
                ?? self::emptyLayeredWords($lang, $normalizedModules, $locales, $scopeSignature);
        }

        // One bag, many regions: getLayeredWords() keys the resident record by the
        // generation-carrying cache_key (locale chain + area), so a dictionary bump
        // naturally misses here. There is no per-request dictionary and no second
        // cache layer — a signature-only fast path would answer stale layers.
        $layers = self::getLayeredWords($lang, $modules, $locales, $area);

        // The repeat-lookup record lives in RequestContext (Fiber-local), never in
        // a process static: peer Fibers must not overwrite each other's layers.
        $requestState = self::requestState();
        if ($requestState->layeredWordsSignature !== $scopeSignature
            || !\is_array($requestState->layeredWords)
        ) {
            $requestState->layeredWordsSignature = $scopeSignature;
            $requestState->layeredWords = $layers;
            $requestState->layeredWordsKey = (string)($layers['cache_key'] ?? '');
            $requestState->layeredWordsId = RequestContext::isInitialized() ? RequestContext::getId() : null;
        }

        return $layers;
    }

    /**
     * Region address for the dictionary bag: locale chain + area + module set.
     * `$area` is explicit so a caller resolving another region (prefetch, admin)
     * does not fall back to whatever area the current request happens to be in.
     */
    private static function buildLayeredWordsCacheKey(string $lang, array $modules, ?array $locales = null, ?string $area = null): string
    {
        $locales ??= self::localeChain($lang);
        $modules = \array_values(\array_unique(\array_map([self::class, 'getFullModuleName'], \array_filter($modules))));
        \sort($modules);
        // Frontend and backend load DIFFERENT area bags ({locale}.shared.php plus
        // {locale}.{area}.php), so the area must be part of the scope address.
        // Without it a worker that served a storefront page would hand the
        // storefront bag to the next admin request for the same locale.
        $area ??= self::dictionaryArea();

        // 词典作用域地址必须携带命名空间代次指纹：指纹即失效判据，进程级 memo
        // 化会把旧代次永久烘焙进键（memoKey 无代次维度），词典发布后持久 worker
        // 永不失效。旧 memo 省下的开销正是失效检测本身，逻辑上不可救，已删除。
        if (Runtime::isPersistent()) {
            return DictionaryCacheNamespace::cacheKey('phrase_worker_scope|' . $lang . '|' . $area . '|' . \implode(',', $modules)
                . '|chain:' . \implode(',', $locales) . '|file', $locales);
        }

        return self::buildWordsCacheKey($lang, $modules) . '|area:' . $area . '|chain:' . \implode(',', $locales) . '|file';
    }

    /**
     * Dictionary area (frontend / backend). The dictionary is isolated by locale
     * and area only; area bags are `{locale}.shared.php` + `{locale}.{area}.php`.
     *
     * Reads the area from Context directly instead of
     * {@see \Weline\I18n\Service\LocaleAreaDictionaryLoader::detectRequestArea()}:
     * that helper requires RequestContext to be initialised and otherwise answers
     * "frontend" even when `route.area` is already `backend`, which would let an
     * admin request load (and cache) the storefront bag.
     */
    private static function dictionaryArea(): string
    {
        $toArea = static function (string $area): string {
            $area = \strtolower(\trim($area));

            return ($area === '' || $area === 'shared') ? 'frontend' : $area;
        };

        try {
            if (RequestContext::isBackendArea()) {
                return 'backend';
            }
            $contextArea = (string)(Context::getCurrent()?->get('route.area', '') ?? '');
            if ($contextArea !== '') {
                return $toArea($contextArea);
            }
        } catch (\Throwable) {
        }

        try {
            $request = ObjectManager::getInstance(Request::class);
            if (\method_exists($request, 'isBackend') && $request->isBackend()) {
                return 'backend';
            }
        } catch (\Throwable) {
        }

        return 'frontend';
    }

    private static function getLayeredWords(string $lang, array $modules, ?array $locales = null, ?string $area = null): array
    {
        $locales ??= self::localeChain($lang);
        $modules = \array_values(\array_unique(\array_map([self::class, 'getFullModuleName'], \array_filter($modules))));
        \sort($modules);

        $cacheKey = self::buildLayeredWordsCacheKey($lang, $modules, $locales, $area);
        if (EventDictionary::isExclusive($lang)) {
            // This request-only empty layer must not replace the global one.
            return [
                'cache_key' => $cacheKey,
                'lang' => $lang,
                'locales' => $locales,
                'modules' => $modules,
                'module_words' => [],
                'locale_words' => [],
                'global_words' => [],
            ];
        }

        if (isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_LAYERED_WORDS, self::$workerLayeredWordsCache, self::WORKER_LAYERED_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey])) {
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LAYERED_WORDS, self::$workerLayeredWordsCache, self::WORKER_LAYERED_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey];
        }

        $sharedModuleWords = self::prefetchSharedModuleWords($lang, $modules, $locales);
        $moduleLayers = [];
        foreach ($modules as $moduleName) {
            $moduleLayers[$moduleName] = self::loadModuleWordsForLocaleChain($moduleName, $lang, $sharedModuleWords);
        }

        // 仅挂接已驻留的全局模块词表（显式 prefetch）；此处绝不 hydrate DB。
        $localeWordLayers = Runtime::isPersistent()
            ? self::peekResidentModuleDictionaryLayers($lang, $modules, $locales)
            : [];

        $layers = [
            'cache_key' => $cacheKey,
            'lang' => $lang,
            'locales' => $locales,
            'modules' => $modules,
            'module_words' => $moduleLayers,
            'locale_word_layers' => $localeWordLayers,
            'locale_words' => Runtime::isPersistent() ? [] : self::loadLocaleWordsForLocaleChain($lang, $modules),
            'global_words' => [],
        ];
        return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LAYERED_WORDS, self::$workerLayeredWordsCache, self::WORKER_LAYERED_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey] = $layers;
    }

    /**
     * 只读 Worker 内已 prefetch 的模块全局词典原子表；未驻留则跳过，不触发 DB。
     *
     * @param list<string> $modules
     * @param list<string> $locales
     * @return list<array<string, string>>
     */
    private static function peekResidentModuleDictionaryLayers(string $lang, array $modules, array $locales): array
    {
        if ($modules === [] || $locales === []) {
            return [];
        }

        $layers = [];
        foreach (\array_reverse($locales) as $candidateLocale) {
            $candidateLocale = (string)$candidateLocale;
            if ($candidateLocale === '') {
                continue;
            }
            $workerPrefix = DictionaryCacheNamespace::cacheKey('module|' . $candidateLocale . '|', [$candidateLocale]);
            $local = &DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$candidateLocale]);
            $merged = [];
            $any = false;
            foreach ($modules as $module) {
                $cached = $local[$workerPrefix . \sha1((string)$module)] ?? null;
                if (\is_array($cached)) {
                    $merged = self::mergePreferTranslatedWords($merged, $cached);
                    $any = true;
                }
            }
            if ($any) {
                $layers[] = $merged;
            }
        }

        return $layers;
    }

    private static function translateWordFromLayers(string $word, array $layers): string
    {
        try {
            return self::doTranslateWordFromLayers($word, $layers);
        } catch (\Throwable) {
            return $word;
        }
    }

    private static function doTranslateWordFromLayers(string $word, array $layers): string
    {
        $lang = (string)($layers['lang'] ?? '');
        $locales = self::layerLocales($layers);
        if ($lang !== '') {
            $eventTranslation = self::translateFromEventDictionary($word, $lang);
            if (\is_string($eventTranslation) && $eventTranslation !== '') {
                return $eventTranslation;
            }
            if (EventDictionary::isExclusive($lang)) {
                return $word;
            }
        }

        // Only public dictionary results may be shared across request scopes.
        $workerCacheKey = (string)($layers['cache_key'] ?? '') . '|' . $word;
        // Must read via processBag: when fingerprint() is null it returns an
        // ephemeral empty array. Checking the raw process cache then indexing processBag
        // yields null and violates :string (seen on theme-editor remove-widget JSON).
        $workerWords = &DictionaryCacheNamespace::processBag(self::BAG_WORKER_TRANSLATED_WORDS, self::$workerTranslatedWordsCache, self::workerTranslatedWordCacheMax(), $locales);
        if (\array_key_exists($workerCacheKey, $workerWords)) {
            $cached = $workerWords[$workerCacheKey];
            if (\is_string($cached)) {
                return $cached;
            }
            unset($workerWords[$workerCacheKey]);
        }

        $loadedTranslation = self::translationFromLoadedLayers($word, $layers);
        if ($loadedTranslation !== null) {
            return self::rememberWorkerTranslatedWord($workerCacheKey, $loadedTranslation, $locales);
        }

        // 只读已装入的文件层 + 显式 prefetchWords 写入的缓存；缺词原样返回，不打 DB。
        foreach ($locales !== [] ? $locales : ($lang !== '' ? [$lang] : []) as $candidateLocale) {
            $prefetched = self::getPrefetchedGlobalWord((string)$candidateLocale, $word);
            if (\is_string($prefetched) && $prefetched !== '' && $prefetched !== $word) {
                return self::rememberWorkerTranslatedWord($workerCacheKey, $prefetched, $locales);
            }
        }

        // Do not remember CJK→CJK identity misses on non-zh locales in the Worker
        // cache. Early __() before prefetch would otherwise permanently shadow
        // later dictionary hits until the Worker restarts.
        if (self::sourceContainsCjk($word) && !self::isChineseLocaleCode($lang)) {
            return $word;
        }

        return self::rememberWorkerTranslatedWord($workerCacheKey, $word, $locales);
    }

    /** Read only already materialized translation layers; never query a provider. */
    private static function translationFromLoadedLayers(string $word, array $layers): ?string
    {
        // zh 恒等防线（契约哨兵）：中文区域下模块 CSV 的 untranslated placeholder
        // （identity 译文 == 原文）必须就地收口返回原文，绝不穿透到 en_US 兜底层
        // 捡回英文翻译——zh 读者看到英文比看到原文（通常本就是中文源词）更糟。
        $lang = (string)($layers['lang'] ?? '');
        $modules = (array)($layers['modules'] ?? []);
        $moduleWords = (array)($layers['module_words'] ?? []);
        $moduleIdentityHit = false;
        for ($i = \count($modules) - 1; $i >= 0; $i--) {
            $translation = $moduleWords[$modules[$i]][$word] ?? null;
            if (!\is_string($translation) || $translation === '') {
                continue;
            }
            if ($translation !== $word) {
                return $translation;
            }
            // Module CSV identity: defer — system area bags may hold operator override
            // (店面点译 → publishLocale → generated/language/{locale}.frontend.php).
            $moduleIdentityHit = true;
        }
        // System/locale area bag (shared∪area) beats module CSV identity.
        $areaOverride = self::nonIdentityFromLocaleAreaBag($lang, $word);
        if ($areaOverride !== null) {
            return $areaOverride;
        }
        $translation = $layers['locale_words'][$word] ?? null;
        if (\is_string($translation) && $translation !== '' && $translation !== $word) {
            return $translation;
        }
        if (
            \is_string($translation)
            && $translation === $word
            && $translation !== ''
            && (self::isChineseLocaleCode($lang) || !self::sourceContainsCjk($word))
        ) {
            return $word;
        }
        $localeLayers = (array)($layers['locale_word_layers'] ?? []);
        for ($i = \count($localeLayers) - 1; $i >= 0; $i--) {
            $translation = $localeLayers[$i][$word] ?? null;
            if (!\is_string($translation) || $translation === '') {
                continue;
            }
            if ($translation !== $word) {
                return $translation;
            }
            if (self::isChineseLocaleCode($lang) || !self::sourceContainsCjk($word)) {
                return $word;
            }
        }
        if ($moduleIdentityHit && (self::isChineseLocaleCode($lang) || !self::sourceContainsCjk($word))) {
            return $word;
        }

        return null;
    }

    /**
     * Peek cached system area bags for a non-identity override (operator dictionary edit).
     */
    private static function nonIdentityFromLocaleAreaBag(string $lang, string $word): ?string
    {
        if ($lang === '' || $word === '') {
            return null;
        }
        try {
            $bag = self::loadLocaleWords($lang, []);
        } catch (\Throwable) {
            return null;
        }
        $translation = $bag[$word] ?? null;
        if (\is_string($translation) && $translation !== '' && $translation !== $word) {
            return $translation;
        }

        return null;
    }

    private static function isChineseLocaleCode(string $localeCode): bool
    {
        return \str_starts_with(\strtolower(\str_replace('-', '_', \trim($localeCode))), 'zh');
    }

    private static function sourceContainsCjk(string $text): bool
    {
        return \preg_match('/[\x{4e00}-\x{9fff}]/u', $text) === 1;
    }

    /** Shared template entry: use the same request layers and exact-word L1/L2 as parse(). */
    public static function prefetchTemplateWords(array $words): void
    {
        // The non-persistent parser already materializes its complete file dictionary.
        if (!Runtime::isPersistent() || $words === [] || self::translationResolutionDepth() > 0 || self::requestState()->isLoadingWords) {
            return;
        }
        $locale = WelineEnv::getLangLocal();
        if ($locale === '' || EventDictionary::isExclusive($locale)) {
            return;
        }
        self::enterTranslationResolution();
        try {
            $publicWords = [];
            foreach ($words as $word) {
                if (\is_string($word) && \trim($word) !== ''
                    && self::translateFromEventDictionary($word, $locale) === null
                ) {
                    $publicWords[] = $word;
                }
            }
            // Match parse(): an overlay-only template never needs public module layers.
            if ($publicWords === []) {
                return;
            }
            $layers = self::getCurrentLayeredWords();
            $unresolved = [];
            foreach ($publicWords as $word) {
                if (self::translationFromLoadedLayers($word, $layers) === null) {
                    $unresolved[] = $word;
                }
            }
            self::prefetchWords($unresolved, $locale);
        } finally {
            self::leaveTranslationResolution();
        }
    }

    private static function translateFromEventDictionary(string $word, string $lang): ?string
    {
        if (!EventDictionary::isActive($lang)) {
            return null;
        }

        $translated = EventDictionary::translate($word, $lang);
        if (\is_string($translated) && $translated !== '' && $translated !== $word) {
            return $translated;
        }

        return null;
    }

    private static function rememberWorkerTranslatedWord(string $cacheKey, string $translation, array $locales): string
    {
        if (DictionaryCacheNamespace::fingerprint($locales) === null) {
            return $translation;
        }
        $maxItems = self::workerTranslatedWordCacheMax();
        DictionaryCacheNamespace::processBag(self::BAG_WORKER_TRANSLATED_WORDS, self::$workerTranslatedWordsCache, $maxItems, $locales)[$cacheKey] = $translation;

        return $translation;
    }

    /**
     * Bounded process L1 for resolved translations. Bulk module/word snapshots belong in
     * phrase Shared Memory (Memory Service); env may tune within a tight band only.
     */
    private static function workerTranslatedWordCacheMax(): int
    {
        try {
            $configured = Env::get(
                'phrase_worker_translated_word_cache_max',
                self::WORKER_TRANSLATED_WORD_CACHE_MAX_ITEMS
            );
            if (\is_numeric($configured)) {
                return \max(64, \min(2048, (int)$configured));
            }
        } catch (\Throwable) {
        }

        return self::WORKER_TRANSLATED_WORD_CACHE_MAX_ITEMS;
    }

    /** Materialize stacked word layers for explicit prefetch / legacy dictionary consumers. */
    private static function materializeLocaleWordLayers(array $layers): array
    {
        $words = [];
        foreach ($layers as $layer) {
            $words = self::mergePreferTranslatedWords($words, $layer);
        }
        return $words;
    }

    private static function materializeLayeredWords(array $layers): array
    {
        $words = self::materializeLocaleWordLayers((array)($layers['locale_word_layers'] ?? []));
        $words = self::mergePreferTranslatedWords($words, (array)($layers['locale_words'] ?? []));
        foreach ((array)($layers['modules'] ?? []) as $moduleName) {
            $words = \array_merge($words, (array)($layers['module_words'][$moduleName] ?? []));
        }

        return $words;
    }

    public static function resolveRequestModules(): array
    {
        $modules = [];
        try {
            /**@var Request $request */
            $request = ObjectManager::getInstance(Request::class);
            $modules = $request->getModules() ?: [];
            $moduleName = $request->getModuleName();
            if (!empty($moduleName)) {
                $modules[] = $moduleName;
            }
        } catch (\Exception) {
        }

        return \array_values(\array_unique(\array_filter($modules, fn($m) => !empty($m))));
    }

    private static function buildWordsCacheKey(string $lang, array $modules): string
    {
        $locales = self::localeChain($lang);
        $modules = \array_values(\array_unique(\array_map([self::class, 'getFullModuleName'], $modules)));
        \sort($modules);

        return DictionaryCacheNamespace::cacheKey('phrase_locale_words_' . $lang . '_' . self::getWordsCacheVersion($lang, $modules)
            . (!empty($modules) ? '_' . \implode('_', $modules) : '') . '|chain:' . \implode(',', $locales), $locales);
    }

    private static function getWordsCacheVersion(string $lang, array $modules): string
    {
        $parts = [];
        foreach (LocaleFallbackChain::candidates($lang, self::websiteDefaultLocale()) as $candidateLocale) {
            // BUG-253：union 袋退役后版本指纹锚定 shared 袋——原子发布下同次写出、
            // mtime 秒级一致，指纹语义不变；shared 是运行时必载袋，锚它反而更贴近真相。
            $languageFile = Env::path_TRANSLATE_FILES_PATH . $candidateLocale . '.shared.php';
            $parts[] = $languageFile . ':' . self::getFileVersion($languageFile);

            foreach ($modules as $moduleName) {
                try {
                    $module = Env::getInstance()->getModuleInfo($moduleName);
                    $csvFile = ($module['base_path'] ?? '') . '/i18n/' . $candidateLocale . '.csv';
                    $parts[] = $csvFile . ':' . self::getFileVersion($csvFile);
                } catch (\Throwable) {
                }
            }
        }

        return \substr(\md5(\implode('|', $parts)), 0, 12);
    }

    private static function getFileVersion(string $file): string
    {
        if ($file === '' || !is_file($file)) {
            return 'missing';
        }

        clearstatcache(true, $file);

        return (string)@filemtime($file) . ':' . (string)@filesize($file);
    }

    private static function discoverGeneratedLanguages(): array
    {
        $languages = [];
        foreach (\glob(Env::path_TRANSLATE_FILES_PATH . '*.php') ?: [] as $file) {
            $lang = \pathinfo($file, PATHINFO_FILENAME);
            if ($lang === 'words') {
                continue;
            }
            // BUG-253：union 退役后袋面只有 {locale}.{shared|frontend|backend}.php——
            // 剥区后缀归一到 locale（此前这些文件产生 en_US.shared 等伪 locale 噪声）。
            $lang = (string)\preg_replace('/\.(shared|frontend|backend)$/', '', $lang);
            $languages[] = $lang;
        }
        $languages[] = Env::default_LANGUAGE_CODE;

        return \array_values(\array_unique(\array_filter($languages)));
    }

    private static function discoverPreloadLanguages(): array
    {
        $configured = self::normalizeLanguageList(Env::get('wls.i18n.preload_locales', ''));
        if ($configured === []) {
            $configured = self::normalizeLanguageList(Env::get('i18n.preload_locales', ''));
        }
        if ($configured === []) {
            $configured = self::normalizeLanguageList(Env::get('i18n.locales', ''));
        }
        if (\in_array('all', $configured, true)) {
            return self::discoverGeneratedLanguages();
        }

        $languages = \array_merge(
            $configured,
            Runtime::isPersistent() ? self::discoverGeneratedLanguages() : [],
            self::normalizeLanguageList(\Weline\Framework\Env\WelineEnv::getLang()),
            self::normalizeLanguageList(Env::get('locale', '')),
            self::normalizeLanguageList(Env::get('language', '')),
            [Env::default_LANGUAGE_CODE]
        );

        return \array_values(\array_unique(\array_filter($languages)));
    }

    /**
     * Locales a persistent Worker may warm without breaking the route-scoped
     * boundary: an explicit operator list, otherwise the single framework
     * default language.
     *
     * Kept separate from {@see self::discoverPreloadLanguages()} on purpose:
     * that one intentionally widens to every generated locale on a persistent
     * runtime, which is correct for the FPM-style full warm but wrong for a
     * per-Worker global-layer warm.
     *
     * BUG-252：热度序扩展为「显式配置 → 框架默认 → en_US 最终回退 → 启用 locale」。
     * 容量安全由 SHM 准入防线承担（预热走 shmCanAdmit，热集超容量时尾部自动跳过），
     * 这里的职责只是按热度排出优先权顺序——en_US 是一切 locale chain 的最终回退，
     * 缺席热集等于默认+启用locale全warm而回退链全冷，是本扩展的核心动因。
     *
     * @return list<string>
     */
    private static function discoverWorkerGlobalDictionaryLocales(): array
    {
        $configured = self::normalizeLanguageList(Env::get('wls.i18n.preload_locales', ''));
        if ($configured === []) {
            $configured = self::normalizeLanguageList(Env::get('i18n.preload_locales', ''));
        }
        if ($configured === []) {
            $configured = self::normalizeLanguageList(Env::get('locale', ''));
        }
        if (\in_array('all', $configured, true)) {
            return self::discoverGeneratedLanguages();
        }

        // 站点配置语言（Websites provider）必须进热集——否则只有 default+en_US 两区
        // 被预热，其余站点语言仍在首批请求里并发懒加载，钉洪分离失效。
        // availableLanguageCodes 是全 provider 并集（含长尾生成袋），封顶防御。
        $siteLocales = [];
        $tailLocales = [];
        try {
            $registry = ObjectManager::getInstance(\Weline\Framework\App\Localization\LocalizationProviderRegistry::class);
            $siteLocales = self::normalizeLanguageList($registry->preferredLanguageCodes());
            $tailLocales = self::normalizeLanguageList($registry->availableLanguageCodes());
        } catch (\Throwable) {
        }
        // 冷 locale（长尾）先、热 locale（站点配置）后——LRU 队尾驻留最热集合。
        $ordered = \array_values(\array_unique(\array_filter(\array_merge(
            $tailLocales,
            $siteLocales,
            $configured,
            [Env::default_LANGUAGE_CODE],
            ['en_US'],
            self::normalizeLanguageList(Env::get('i18n.locales', '')),
            self::normalizeLanguageList(\Weline\Framework\Env\WelineEnv::getLang()),
        ))));

        // 防御上限：每 locale × 2 area ≈ 12-20MB arena，48 locale ≈ 600-900MB 瞬时
        // （LRU 驻留仍受 48MB/6 区预算约束，超出部分 warmup 期逐出、运行时按需重载）。
        // 截断时保尾部（热 locale 排在最后）。
        if (\count($ordered) > 48) {
            $ordered = \array_slice($ordered, -48);
        }

        return $ordered;
    }

    private static function normalizeLanguageList(mixed $value): array
    {
        if (\is_string($value)) {
            $decoded = \json_decode($value, true);
            if (\is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = \preg_split('/[,\s]+/', $value) ?: [];
            }
        }
        if (!\is_array($value)) {
            return [];
        }

        $languages = [];
        foreach ($value as $key => $row) {
            if (\is_array($row)) {
                if (!empty($row['enabled']) && \is_string($key)) {
                    $languages[] = $key;
                }
                if (!empty($row['code'])) {
                    $languages[] = (string)$row['code'];
                }
                if (!empty($row['locale'])) {
                    $languages[] = (string)$row['locale'];
                }
                continue;
            }
            if (\is_string($key) && $key !== '' && \filter_var($row, FILTER_VALIDATE_BOOLEAN)) {
                $languages[] = $key;
            }
            if (\is_scalar($row)) {
                $languages[] = (string)$row;
            }
        }

        return \array_values(\array_unique(\array_filter(\array_map('trim', $languages))));
    }
    
    /**
     * Load and merge translated module words from the deterministic locale chain.
     *
     * @return array<string, string>
     */
    private static function loadModuleWordsForLocaleChain(string $moduleName, string $lang, array $sharedModuleWords = []): array
    {
        $locales = self::localeChain($lang);
        $cacheKey = DictionaryCacheNamespace::cacheKey('locale_chain|' . \implode(',', $locales) . '|' . $moduleName, $locales);
        if (Runtime::isPersistent() && isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey])) {
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey];
        }
        // 热路径只加载「目标语言」模块 CSV。
        // 禁止把 en_US 等回退 locale 的模块 CSV 提前合并进 module_words：
        // 否则 translationFromLoadedLayers 会在查目标语文件层前就命中英文，
        // 导致 locale 文件译文被英文盖住（店面印地语/阿语漏译）。
        // __() 缺译原样返回；显式 prefetchWords() 写入的缓存可由 getPrefetchedGlobalWord 只读消费。
        $targetLocale = (string)($locales[0] ?? LocaleFallbackChain::normalize($lang));
        $words = $targetLocale === ''
            ? []
            : self::loadModuleWordsWithSharedCache($moduleName, $targetLocale, $sharedModuleWords);

        return Runtime::isPersistent()
            ? DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, $locales)[$cacheKey] = $words
            : $words;
    }

    /**
     * @return array<string, string>
     */
    private static function loadLocaleWordsForLocaleChain(
        string $lang,
        array $modules,
    ): array {
        $words = [];
        $locales = LocaleFallbackChain::candidates($lang, self::websiteDefaultLocale());
        foreach (\array_reverse($locales) as $candidateLocale) {
            // Higher-priority locales merge last and MUST overwrite — including zh identity.
            // Preferring "already-translated" values would let en_US beat zh identity rows.
            $words = \array_merge(
                $words,
                self::loadLocaleWords((string)$candidateLocale, $modules),
            );
        }

        return $words;
    }

    private static function websiteDefaultLocale(): string
    {
        return LocaleFallbackChain::websiteDefaultLocale();
    }

    /** @return list<string> */
    private static function localeChain(string $locale): array
    {
        return LocaleFallbackChain::candidates($locale, self::websiteDefaultLocale());
    }

    /** 已发布层携带自己的有序回退链；不能被后续网站默认语言覆盖。 */
    private static function layerLocales(array $layers): array
    {
        return (array)($layers['locales'] ?? self::localeChain((string)($layers['lang'] ?? WelineEnv::getLangLocal())));
    }

    /** 模块词典只走进程 L1 + 本地 CSV；不再预取 Shared Memory 整袋。 */
    private static function prefetchSharedModuleWords(string $lang, array $modules, ?array $locales = null): array
    {
        return [];
    }

    /** @return array<string, string> */
    protected static function loadModuleWords(string $module_name, string $lang): array
    {
        return self::loadModuleWordsWithSharedCache($module_name, $lang);
    }

    /** @return array<string, string> */
    private static function loadModuleWordsWithSharedCache(string $module_name, string $lang, array $sharedModuleWords = []): array
    {
        $module_name = self::getFullModuleName($module_name);
        if (\Weline\Framework\Database\TransactionContext::activeTransactionConnectionCount() > 0) {
            return self::publishedModuleWords($lang, $module_name) ?? [];
        }
        $worker_scope_key = DictionaryCacheNamespace::cacheKey('worker|' . $lang . '|' . $module_name, [$lang]);
        if (Runtime::isPersistent() && isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_scope_key])) {
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_scope_key];
        }

        $cache_key = $lang . '|' . $module_name . '|unresolved';
        $worker_cache_key = Runtime::isPersistent() ? $worker_scope_key : DictionaryCacheNamespace::cacheKey($cache_key, [$lang]);
        try {
            // 获取模块信息
            $module_info = Env::getInstance()->getModuleInfo($module_name);
            $module_i18n_file = ($module_info['base_path'] ?? '') . '/i18n/' . $lang . '.csv';
            $cache_key = $lang . '|' . $module_name . '|' . self::getFileVersion($module_i18n_file);
            $worker_cache_key = Runtime::isPersistent() ? $worker_scope_key : DictionaryCacheNamespace::cacheKey($cache_key, [$lang]);
            if (isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key])) {
                return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key];
            }

            if (!$module_info || !isset($module_info['base_path'])) {
                return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key] = [];
            }

            if (!is_file($module_i18n_file)) {
                return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key] = [];
            }

            // 权威：模块 i18n/{locale}.csv → Worker 进程袋。禁止 Shared Memory 整袋。
            $words = [];
            $handle = @fopen($module_i18n_file, 'rb');
            if ($handle === false) {
                return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key] = [];
            }

            try {
                // Match I18nCsvCodec: skip one file-level UTF-8 BOM so it never becomes part of the first key.
                $bom = fread($handle, 3);
                if ($bom !== "\xEF\xBB\xBF") {
                    rewind($handle);
                }

                while (($data = fgetcsv($handle, 100000, ',', '"', '\\')) !== false) {
                    if (!isset($data[0]) || empty(trim($data[0]))) {
                        continue;
                    }
                    if (!isset($data[1])) {
                        continue;
                    }

                    $word = trim($data[0]);
                    $translate = trim($data[1]);
                    // Drop BOM-polluted cells (same policy as I18nCsvCodec::isGarbledText).
                    if ($word === '' || str_contains($word, "\xEF\xBB\xBF") || str_contains($translate, "\xEF\xBB\xBF")
                        || str_contains($word, "\u{FEFF}") || str_contains($translate, "\u{FEFF}")) {
                        continue;
                    }
                    // 第三列是模块名（可选），如果存在且与当前模块不匹配，跳过
                    if (isset($data[2]) && !empty(trim($data[2]))) {
                        $word_module = trim($data[2]);
                        if ($word_module !== $module_name) {
                            continue;
                        }
                    }

                    if ($translate !== '' && $translate !== $word) {
                        $words[$word] = $translate;
                    }
                }
            } finally {
                fclose($handle);
            }

            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key] = $words;
        } catch (\Throwable) {
            // 静默处理错误
        }

        return DictionaryCacheNamespace::processBag(self::BAG_WORKER_MODULE_WORDS, self::$workerModuleWordsCache, self::WORKER_MODULE_WORDS_CACHE_MAX_ITEMS, [$lang])[$worker_cache_key] = [];
    }
    
    /**
     * 获取完整的模块名（如 Weline_I18n）
     * 
     * @param string $module_name 模块名（如 I18n）
     * @return string 完整模块名（如 Weline_I18n）
     */
    private static function getFullModuleName(string $module_name): string
    {
        $module_name = \trim($module_name);
        if ($module_name === '') {
            return '';
        }

        // Module identity is Vendor_Module, not necessarily Weline_Module.
        // Preserve every already-qualified vendor name even when that module is
        // optional or absent from the current installation; otherwise a valid
        // WeShop_Affiliate request scope becomes Weline_WeShop_Affiliate.
        if (\str_contains($module_name, '_')) {
            return $module_name;
        }
        
        // 尝试从模块信息获取完整名称
        try {
            $module_info = Env::getInstance()->getModuleInfo($module_name);
            if ($module_info && isset($module_info['name'])) {
                return $module_info['name'];
            }
        } catch (\Exception $e) {
            // 忽略错误
        }
        
        // 默认格式：Weline_模块名
        return 'Weline_' . $module_name;
    }

    /**
     * Persistent Worker：只 include `{locale}.shared.php` + `{locale}.{area}.php`。
     * 禁止回退整袋 `{locale}.php`（OOM / request-must-not-die）。
     *
     * @return array<string, string>
     */
    private static function loadLocaleAreaBagsForWorker(string $lang): array
    {
        // 重语种驻留默认只留 1 个。先踢冷袋，水位仍越过 55% 再丢掉未钉住的冷语种。
        // 还不够就不 include 区袋：本请求少译文，进程不能在语言包上 fatal。
        self::touchHeavyLocaleResident($lang);
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            DictionaryCacheNamespace::shedColdLocalesForHeadroom(\PHP_INT_MAX);
        }
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            return [];
        }
        try {
            return \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\Phrase\DictionaryLoaderInterface::class
            )->loadMerged($lang);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param list<string> $modules
     * @param list<string> $locales
     * @return array<string, mixed>
     */
    private static function emptyLayeredWords(string $lang, array $modules, array $locales, string $signature): array
    {
        return [
            'cache_key' => 'txn|' . $signature,
            'lang' => $lang,
            'locales' => $locales,
            'modules' => $modules,
            'module_words' => [],
            'locale_word_layers' => [],
            'locale_words' => [],
            'global_words' => [],
        ];
    }

    /**
     * @param list<string> $modules
     * @return array<string, mixed>|null
     */
    private static function publishedLayeredWords(string $lang, array $modules): ?array
    {
        foreach (self::$workerLayeredWordsCache as $layers) {
            if (!\is_array($layers) || (string)($layers['lang'] ?? '') !== $lang) {
                continue;
            }
            $cachedModules = $layers['modules'] ?? [];
            if (\is_array($cachedModules) && array_values($cachedModules) === $modules) {
                return $layers;
            }
        }

        return null;
    }

    /**
     * @param list<string> $modules
     * @return array<string, string>|null
     */
    private static function publishedLocaleWords(string $lang, array $modules): ?array
    {
        $suffix = '|' . \implode(',', $modules) . '|file';
        $langNeedle = '|' . $lang . '|';
        foreach (self::$workerLocaleWordsCache as $key => $words) {
            if (!\is_string($key) || !\is_array($words)) {
                continue;
            }
            if (\str_contains($key, $langNeedle) && \str_ends_with($key, $suffix)) {
                return $words;
            }
        }

        return null;
    }

    /** @return array<string, string>|null */
    private static function publishedModuleWords(string $lang, string $moduleName): ?array
    {
        $needle = '|' . $lang . '|' . $moduleName;
        $needleLength = \strlen($needle);
        foreach (self::$workerModuleWordsCache as $key => $words) {
            if (!\is_string($key) || !\is_array($words)) {
                continue;
            }
            $position = \strpos($key, $needle);
            if ($position === false) {
                continue;
            }
            $after = $position + $needleLength;
            if ($after === \strlen($key) || $key[$after] === '|') {
                return $words;
            }
        }

        return null;
    }

    /**
     * Non-persistent: load area bags (or legacy union) into a process bag.
     * Persistent Workers MUST NOT include whole-locale `{locale}.php` (request-must-not-die);
     * they load area bags via loadLocaleAreaBagsForWorker + module CSV.
     */
    private static function loadLocaleWords(string $lang, array $modules): array
    {
        $modules = \array_values(\array_unique(\array_map([self::class, 'getFullModuleName'], $modules)));
        \sort($modules);

        if (\Weline\Framework\Database\TransactionContext::activeTransactionConnectionCount() > 0) {
            return self::publishedLocaleWords($lang, $modules) ?? [];
        }

        $cache_key = DictionaryCacheNamespace::cacheKey($lang . '|' . self::getWordsCacheVersion($lang, $modules) . '|' . \implode(',', $modules) . '|file', [$lang]);
        if (isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key])) {
            self::touchHeavyLocaleResident($lang);
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key];
        }

        // Hard gate: never include whole {locale}.php into a persistent Worker；只吃区袋。
        if (Runtime::isPersistent()) {
            if (\class_exists(MemDiag::class, false) || \class_exists(MemDiag::class)) {
                MemDiag::event('phrase_include_locale_php_skipped', [
                    'locale' => $lang,
                    'reason' => 'persistent_worker_no_whole_locale_include',
                ]);
            }
            $areaMerged = self::loadLocaleAreaBagsForWorker($lang);
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key] = $areaMerged;
        }

        // setup:upgrade 轻词典：跳过巨型 generated/language 文件 include。
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key] = [];
        }

        // BUG-253：legacy union 整袋全退役——{locale}.php 不再生成，
        // 唯一的词典来源是 DictionaryLoaderInterface 区袋装载（shared∪requestArea）。
        if (class_exists(\Weline\Framework\Phrase\DictionaryLoaderInterface::class)
            || is_file(Env::path_TRANSLATE_FILES_PATH . $lang . '.shared.php')
        ) {
            try {
                $beforeUsed = \memory_get_usage(false);
                $lang_words = [];
                try {
                    $lang_words = (array)\Weline\Framework\Manager\ObjectManager::getInstance(
                        \Weline\Framework\Phrase\DictionaryLoaderInterface::class
                    )->loadMerged($lang);
                } catch (\Throwable) {
                    // 无 I18n 模块提供词典时返回空词典。
                    $lang_words = [];
                }
                if (\class_exists(MemDiag::class, false) || \class_exists(MemDiag::class)) {
                    MemDiag::event('phrase_include_locale_php', [
                        'locale' => $lang,
                        'file' => 'area_bags',
                        'entries' => \count($lang_words),
                        'delta_used' => \memory_get_usage(false) - $beforeUsed,
                        'persistent' => Runtime::isPersistent(),
                    ]);
                }
                $merged = self::extractModuleWords($lang_words, $modules);
                DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key] = $merged;
                self::touchHeavyLocaleResident($lang);
                return $merged;
            } catch (\Throwable) {
                // 区袋/整袋失败：不回退 words.php（已废除），返回空词典。
            }
        }

        return DictionaryCacheNamespace::processBag(self::BAG_WORKER_LOCALE_WORDS, self::$workerLocaleWordsCache, 1024, [$lang])[$cache_key] = [];
    }

    /**
     * Mark a locale's heavy dictionary as recently used; evict oldest beyond resident max.
     * Delegates to DictionaryCacheNamespace ProcessMemoryStore locale buckets.
     *
     * @return list<string> Current resident locales (oldest → newest)
     */
    protected static function touchHeavyLocaleResident(string $lang): array
    {
        self::bindDictionaryProcessBags();
        $before = DictionaryCacheNamespace::localeBucketResidents();
        $residents = DictionaryCacheNamespace::touchLocaleBucket($lang);

        if (\class_exists(MemDiag::class, false) || \class_exists(MemDiag::class)) {
            MemDiag::event('phrase_locale_resident', [
                'locale' => \trim($lang),
                'resident_n' => \count($residents),
                'residents' => $residents,
            ]);
            foreach (\array_values(\array_diff($before, $residents)) as $evicted) {
                MemDiag::event('phrase_locale_evict', [
                    'locale' => $evicted,
                    'resident_n' => \count($residents),
                    'residents' => $residents,
                ]);
            }
        }

        return $residents;
    }

    /** @return list<string> */
    protected static function heavyLocaleResidents(): array
    {
        return DictionaryCacheNamespace::localeBucketResidents();
    }

    protected static function heavyLocaleResidentMax(): int
    {
        return DictionaryCacheNamespace::heavyLocaleResidentMax();
    }

    /** Drop worker L1 buckets belonging to one locale after LRU eviction. */
    protected static function evictHeavyLocaleCaches(string $lang): void
    {
        self::bindDictionaryProcessBags();
        DictionaryCacheNamespace::evictLocaleBucket($lang);
    }

    /**
     * Nested Taglib compile: drop one locale's dictionary bags before the next locale hydrates.
     */
    public static function releaseLocaleWorkerCaches(string $locale): void
    {
        $locale = \trim($locale);
        if ($locale === '') {
            return;
        }
        self::evictHeavyLocaleCaches($locale);
        self::clearUsedWords();
    }

    /**
     * 从按模块组织的语言数组中提取当前请求所需词条。
     */
    private static function extractModuleWords(array $lang_words, array $modules): array
    {
        $all_words = [];

        if (empty($modules)) {
            foreach ($lang_words as $word => $module_words_data) {
                if (is_string($word) && is_string($module_words_data)) {
                    // Keep the merge preference without copying the growing dictionary per flat word.
                    if (!isset($all_words[$word]) || $all_words[$word] === $word || $module_words_data !== $word) {
                        $all_words[$word] = $module_words_data;
                    }
                    continue;
                }
                if (is_array($module_words_data)) {
                    $all_words = self::mergePreferTranslatedWords($all_words, $module_words_data);
                }
            }
            return $all_words;
        }

        foreach ($lang_words as $word => $translate) {
            if (is_string($word) && is_string($translate)) {
                // Flat keys are unique; selected module layers are merged below in their original order.
                $all_words[$word] = $translate;
            }
        }

        foreach ($modules as $module_name) {
            $full_module_name = self::getFullModuleName($module_name);
            if (isset($lang_words[$full_module_name]) && is_array($lang_words[$full_module_name])) {
                $all_words = self::mergePreferTranslatedWords($all_words, $lang_words[$full_module_name]);
            } elseif (isset($lang_words[$module_name]) && is_array($lang_words[$module_name])) {
                $all_words = self::mergePreferTranslatedWords($all_words, $lang_words[$module_name]);
            }
        }

        return $all_words;
    }

    private static function shouldSkipHeavyLocaleDictionaryLoad(): bool
    {
        if (self::$setupUpgradeLightDictionary) {
            return true;
        }

        if (!Runtime::isPersistent()) {
            return false;
        }

        $limitBytes = self::getMemoryLimitBytes();
        if ($limitBytes <= 0) {
            return false;
        }

        $usedBytes = \memory_get_usage(false);
        $headroomBytes = $limitBytes - $usedBytes;
        if ($headroomBytes < self::WLS_HEAVY_LOCALE_HEADROOM_BYTES) {
            return true;
        }

        return ($usedBytes / $limitBytes) >= self::WLS_HEAVY_LOCALE_PRESSURE_THRESHOLD;
    }

    private static function getMemoryLimitBytes(): int
    {
        $limit = \trim((string)\ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return 0;
        }

        $unit = \strtolower(\substr($limit, -1));
        $value = (float)$limit;
        if ($value <= 0) {
            return 0;
        }

        return match ($unit) {
            'g' => (int)($value * 1024 * 1024 * 1024),
            'm' => (int)($value * 1024 * 1024),
            'k' => (int)($value * 1024),
            default => (int)$value,
        };
    }

    /**
     * Load translations from the global locale dictionary as a fallback.
     *
     * AI translations are written here first, so they must be effective without
     * requiring `translation.mode=online` or leaking unrelated module CSV groups.
     */
    private static function loadGlobalDictionaryWords(string $lang, array $modules = []): array
    {
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            return [];
        }

        $modules = \array_values(\array_unique(\array_map(
            [self::class, 'getFullModuleName'],
            \array_filter($modules, static fn(mixed $module): bool => \is_string($module) && \trim($module) !== ''),
        )));
        \sort($modules);

        // Persistent requests use loadGlobalDictionaryWord() after their
        // module-local layers miss. They never materialize a DB dictionary.
        if (Runtime::isPersistent()) {
            return [];
        }

        // Keep one immutable snapshot per actual route/module combination. A
        // shared miss performs one provider query with source_module IN (...),
        // rather than one query per module, then every Worker reuses the result.
        return self::loadGlobalDictionaryScopeWords($lang, $modules);
    }

    /**
     * @param list<string> $modules Empty means the explicit non-persistent full-dictionary flow.
     * @return array<string, string>
     */
    private static function loadGlobalDictionaryScopeWords(string $lang, array $modules, bool $asLayers = false): array
    {
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            return [];
        }

        // 路由尚未确定模块时只允许逐词回退；空列表的全库语义仅保留给非持久维护入口。
        // 不发布空的模块快照，后续模块加入后仍按原来的语言/模块缓存加载。
        if (Runtime::isPersistent() && $modules === []) {
            return [];
        }

        $scope = $modules === [] ? 'all' : \implode(',', $modules);
        $localeKey = DictionaryCacheNamespace::cacheKey($lang, [$lang]);
        if (DictionaryCacheNamespace::fingerprint([$lang]) === null) {
            $words = self::loadGlobalDictionaryWordsFromDatabase($lang, $modules) ?? [];
            return $asLayers ? ($words === [] ? [] : [$words]) : $words;
        }

        // Request module membership grows while a persistent Worker renders
        // hooks and slots. Keep the global dictionary language-scoped, but only
        // extend it with modules that were not loaded by this Worker yet. This
        // avoids both repeated superset queries and a full-locale array in a
        // long-lived process. An empty module list remains the explicit
        // maintenance/CLI "load all" path.
        if (Runtime::isPersistent()) {
            $hasSnapshot = \array_key_exists($localeKey, DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords, 128, [$lang]));
            if (!$hasSnapshot) {
                unset(
                    DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey],
                    DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales, 128, [$lang])[$localeKey],
                );
            }
            $snapshot = DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords, 128, [$lang])[$localeKey] ?? [];
            $loadedModules = $hasSnapshot ? (DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey] ?? []) : [];
            $allLoaded = $hasSnapshot && (DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales, 128, [$lang])[$localeKey] ?? false);

            if ($allLoaded) {
                return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
            }

            $missingModules = $modules === []
                ? []
                : \array_values(\array_diff($modules, $loadedModules));
            if ($modules !== [] && $missingModules === []) {
                return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
            }

            $queryModules = $modules === [] ? [] : $missingModules;
            $queryScope = $queryModules === [] ? 'all' : \implode(',', $queryModules);
        } else {
            $snapshot = [];
            $queryModules = $modules;
            $queryScope = $scope;
        }

        $workerCacheKey = DictionaryCacheNamespace::cacheKey($lang . '|' . $scope, [$lang]);
        if (!Runtime::isPersistent() && isset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey])) {
            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey];
        }

        if (self::globalDictionaryProvider() === null) {
            return Runtime::isPersistent()
                ? ($asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot))
                : DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey] = [];
        }

        // 词典袋：进程 + 文件/DB；不依赖 phrase Shared Memory。
        try {
            $provider = self::globalDictionaryProvider();
            $moduleMaps = null;
            if ($queryModules !== [] && $provider instanceof ModuleGlobalDictionaryProviderInterface) {
                $fetchModules = self::withNullSourceGlobalModule($queryModules);
                if (Runtime::isPersistent()) {
                    $moduleMaps = self::loadGlobalDictionaryModuleMaps($provider, $lang, $fetchModules);
                    $words = $moduleMaps === null ? null : [];
                } else {
                    $words = self::loadGlobalDictionaryModuleWords($provider, $lang, $queryModules);
                }
            } else {
                // 旧 Provider：直接 DB → 进程，不 remember 到 Shared Memory。
                $words = self::loadGlobalDictionaryWordsFromDatabase($lang, $queryModules);
            }

            if (Runtime::isPersistent()) {
                if (!\is_array($words)) {
                    return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
                }

                $latestSnapshot = DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords, 128, [$lang])[$localeKey] ?? null;
                $loadedModules = \is_array($latestSnapshot)
                    ? (DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey] ?? [])
                    : [];
                if (!\is_array($latestSnapshot)) {
                    unset(DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales, 128, [$lang])[$localeKey]);
                }
                $snapshot = $latestSnapshot ?? [];
                if ($moduleMaps !== null) {
                    $globalLayer = $moduleMaps[ModuleGlobalDictionaryProviderInterface::NULL_SOURCE_MODULE_KEY] ?? [];
                    if ($globalLayer !== []) {
                        $snapshot[] = $globalLayer;
                    }
                    foreach ($queryModules as $module) {
                        if (($moduleMaps[$module] ?? []) !== []) {
                            $snapshot[] = $moduleMaps[$module];
                        }
                    }
                } elseif ($words !== []) {
                    $snapshot[] = $words;
                }
                DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords, 128, [$lang])[$localeKey] = $snapshot;
                if ($queryModules === []) {
                    DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales, 128, [$lang])[$localeKey] = true;
                } else {
                    DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey] = \array_values(
                        \array_unique(\array_merge($loadedModules, $queryModules)),
                    );
                    \sort(DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey]);
                }

                return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
            }

            return DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey] =
                \is_array($words) ? $words : [];
        } catch (\Throwable) {
            if (Runtime::isPersistent()) {
                return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
            }
            // CLI / non-persistent fallback can still read DB directly.
        }

        if (Runtime::isPersistent()) {
            return $asLayers ? $snapshot : self::materializeLocaleWordLayers($snapshot);
        }

        return DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey] =
            self::loadGlobalDictionaryWordsFromDatabase($lang, $queryModules) ?? [];
    }

    /** 已加载标记同时区分确认空模块与读取失败，不再增加失败状态袋。 */
    private static function globalDictionaryModulesLoaded(string $lang, array $modules): bool
    {
        if (DictionaryCacheNamespace::fingerprint([$lang]) === null) {
            return true;
        }
        $localeKey = DictionaryCacheNamespace::cacheKey($lang, [$lang]);
        if (!\array_key_exists($localeKey, DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOCALE_WORDS, self::$workerGlobalDictionaryLocaleWords, 128, [$lang]))) {
            return false;
        }
        return (DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_ALL_LOCALES, self::$workerGlobalDictionaryAllLocales, 128, [$lang])[$localeKey] ?? false)
            || ($modules !== [] && \array_diff($modules, DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_LOADED_MODULES, self::$workerGlobalDictionaryLoadedModules, 128, [$lang])[$localeKey] ?? []) === []);
    }

    private static function globalDictionaryLayersLoaded(string $lang, array $modules, ?array $locales = null): bool
    {
        if (!Runtime::isPersistent() || self::shouldSkipHeavyLocaleDictionaryLoad()
            || self::globalDictionaryProvider() === null
        ) {
            return true;
        }
        foreach (($locales ?? self::localeChain($lang)) as $candidateLocale) {
            if (!self::globalDictionaryModulesLoaded($candidateLocale, $modules)) {
                return false;
            }
        }
        return true;
    }

    /** 批量预取已知依赖的原子词表，不启用模块或改变当前翻译层。 */
    public static function prefetchGlobalDictionaryModules(array $modules): void
    {
        if (!Runtime::isPersistent() || $modules === [] || self::translationResolutionDepth() > 0 || self::requestState()->isLoadingWords) {
            return;
        }
        $locale = LocaleFallbackChain::normalize(WelineEnv::getLangLocal());
        if ($locale === '' || EventDictionary::isExclusive($locale)) {
            return;
        }
        // 只读已冻结对象；没有对象或局部语言不同，继续使用 Parser 原来的回退链。
        $context = \Weline\Framework\Cache\StorefrontCacheKeyContext::current();
        $locales = $context !== null && LocaleFallbackChain::normalize($context->lang) === $locale
            ? $context->translationLocales
            : self::localeChain($locale);
        self::prefetchGlobalDictionaryModulesForLocales($modules, $locales);
    }

    /**
     * Cold-locale P1: seed Worker process module/global maps for explicit locales
     * (chrome union). File/DB → process bags only; never Shared Memory whole bags.
     * Does not open N× hook phases; fail-open; no layer activate.
     *
     * @param list<string> $modules
     * @param list<string> $locales
     */
    public static function prefetchGlobalDictionaryModulesForLocales(array $modules, array $locales): void
    {
        if (!Runtime::isPersistent() || $modules === [] || $locales === []
            || self::translationResolutionDepth() > 0
        ) {
            return;
        }
        // Outside a request latch, skip isLoadingWords guard so deferred prime can run.
        if (RequestContext::isInitialized() && RequestContext::getId() !== null
            && self::requestState()->isLoadingWords
        ) {
            return;
        }
        $modules = \array_values(\array_unique(\array_map(
            static fn(string $module): string => self::getFullModuleName(\trim($module)),
            \array_values(\array_filter($modules, static fn(mixed $module): bool => \is_string($module) && \trim($module) !== '')),
        )));
        if ($modules === []) {
            return;
        }
        \sort($modules);
        $normalizedLocales = [];
        foreach ($locales as $locale) {
            $locale = LocaleFallbackChain::normalize((string)$locale);
            if ($locale === '' || EventDictionary::isExclusive($locale)) {
                continue;
            }
            $normalizedLocales[$locale] = $locale;
        }
        $normalizedLocales = \array_values($normalizedLocales);
        if ($normalizedLocales === [] || DictionaryCacheNamespace::fingerprint($normalizedLocales) === null) {
            return;
        }

        self::enterTranslationResolution();
        try {
            $provider = self::globalDictionaryProvider();
            if (!$provider instanceof ModuleGlobalDictionaryProviderInterface) {
                return;
            }
            $state = RequestContext::isInitialized() && RequestContext::getId() !== null
                ? self::requestState()
                : null;
            $requested = self::withNullSourceGlobalModule($modules);
            foreach ($normalizedLocales as $candidateLocale) {
                $alreadyPrefetched = $state?->prefetchedGlobalModules[$candidateLocale] ?? [];
                $needed = \array_values(\array_filter(
                    $requested,
                    static fn(string $module): bool => !isset($alreadyPrefetched[$module]),
                ));
                if ($needed === []) {
                    continue;
                }
                try {
                    $maps = self::loadGlobalDictionaryModuleMaps(
                        $provider,
                        $candidateLocale,
                        $needed,
                    );
                    if ($maps !== null && $state !== null) {
                        foreach ($needed as $module) {
                            $state->prefetchedGlobalModules[$candidateLocale][$module] = true;
                        }
                    }
                } catch (\Throwable) {
                    // 预取失败不标记模块已加载，正常解析仍能沿原路径重试。
                }
            }
        } finally {
            self::leaveTranslationResolution();
        }
    }

    /**
     * 共享键固定到语言/模块，Worker 的模块发现顺序不会产生新的组合键。
     * @param list<string> $modules
     * @return array<string, string>|null 协调等待超时且尚未发布完整结果时返回 null。
     */
    private static function loadGlobalDictionaryModuleWords(
        ModuleGlobalDictionaryProviderInterface $provider,
        string $lang,
        array $modules,
    ): ?array {
        $fetchModules = self::withNullSourceGlobalModule($modules);
        $maps = self::loadGlobalDictionaryModuleMaps($provider, $lang, $fetchModules);
        if ($maps === null) {
            return null;
        }
        $words = [];
        $globalLayer = $maps[ModuleGlobalDictionaryProviderInterface::NULL_SOURCE_MODULE_KEY] ?? [];
        if ($globalLayer !== []) {
            $words = self::mergePreferTranslatedWords($words, $globalLayer);
        }
        foreach ($modules as $module) {
            $words = self::mergePreferTranslatedWords($words, $maps[$module] ?? []);
        }
        return $words;
    }

    /**
     * Always fetch NULL/empty source_module globals once alongside request modules.
     *
     * @param list<string> $modules
     * @return list<string>
     */
    private static function withNullSourceGlobalModule(array $modules): array
    {
        // Persistent Workers must not request NULL-source whole bags (I18n would
        // otherwise include generated/language/{locale}.{shared|frontend|backend}.php
        // area bags). Word-level exactWords + com prefetchTemplateWords cover storefront globals.
        if (!Runtime::isPersistent()) {
            $modules[] = ModuleGlobalDictionaryProviderInterface::NULL_SOURCE_MODULE_KEY;
        }

        return \array_values(\array_unique($modules));
    }

    /**
     * 原子词表：Worker 进程袋（代次指纹键，唯一权威）→ Provider（文件/DB）→ 写回进程袋。
     * 整袋不再读写 Shared Memory。
     *
     * BUG-257：GlobalDictionaryModuleBagCache 进程袋键不带命名空间代次——词典发布 bump 后
     * L1 指纹键失配落回该袋命中陈旧数据，并以新指纹重存回 L1，持久 Worker 永久返回旧译文。
     * UC-W3-01 后两层同为进程内存，该袋与 L1 纯重复（同数据双份驻留），已从加载链摘除；
     * 类本体仅保留 null-source 词袋（非持久模式）与 word 级共享池入口角色。
     */
    private static function loadGlobalDictionaryModuleMaps(
        ModuleGlobalDictionaryProviderInterface $provider,
        string $lang,
        array $modules,
    ): ?array {
        $workerPrefix = DictionaryCacheNamespace::cacheKey('module|' . $lang . '|', [$lang]);
        $maps = [];
        $missing = [];
        foreach ($modules as $module) {
            $workerHit = DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerPrefix . \sha1($module)] ?? null;
            if (\is_array($workerHit)) {
                $maps[$module] = $workerHit;
                continue;
            }
            $missing[] = $module;
        }
        if ($missing !== []) {
            try {
                $loaded = $provider->wordsByModule($lang, $missing);
            } catch (\Throwable) {
                return null;
            }
            foreach ($missing as $module) {
                $maps[$module] = $loaded[$module] ?? [];
            }
        }
        foreach ($maps as $module => $words) {
            DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORDS, self::$workerGlobalDictionaryWordsCache, self::WORKER_GLOBAL_DICTIONARY_WORDS_CACHE_MAX_ITEMS, [$lang])[$workerPrefix . \sha1($module)] = $words;
        }

        return $maps;
    }

    private static function getSharedPhraseCachePool(array $locales): ?\Weline\Framework\Cache\Contract\CachePoolInterface
    {
        // 与 GlobalDictionaryProvider 共用键/池入口，避免 NULL_SOURCE 袋键漂移。
        return GlobalDictionaryModuleBagCache::pool($locales);
    }

    /**
     * 为已知词列表预取公共词典回退项，不解析或覆盖请求/模块词典。
     * 命中和确认不存在的词复用普通逐词路径的 Worker 缓存及失效周期。
     *
     * @param list<string> $words
     */
    public static function prefetchWords(array $words, ?string $locale = null): void
    {
        $words = \array_values(\array_unique(\array_filter($words,
            static fn(mixed $word): bool => \is_string($word) && \trim($word) !== '',
        )));
        $locale = $locale ?? WelineEnv::getLangLocal();
        if ($words === [] || $locale === '') {
            return;
        }
        // 与普通解析一致：独占词典请求不加载任何公共词典。
        if (EventDictionary::isExclusive($locale)) {
            return;
        }
        $provider = self::globalDictionaryProvider();
        if (!$provider instanceof BatchGlobalDictionaryProviderInterface) {
            return;
        }
        \sort($words, SORT_STRING);

        self::enterTranslationResolution();
        try {
            $locales = self::localeChain($locale);
            // 先固定完整回退依赖，再分别复用每个语言的原子词条。
            DictionaryCacheNamespace::fingerprint($locales);
            foreach ($locales as $candidateLocale) {
                $cachePool = self::getSharedPhraseCachePool([$candidateLocale]);
                $versionPrefix = DictionaryCacheNamespace::cacheKey('', [$candidateLocale]);
                $missing = [];
                $workerWords = &DictionaryCacheNamespace::processBag(
                    self::BAG_WORKER_GLOBAL_DICTIONARY_WORD,
                    self::$workerGlobalDictionaryWordCache,
                    self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS,
                    [$candidateLocale],
                );
                foreach ($words as $word) {
                    $workerKey = $versionPrefix . $candidateLocale . '|' . $word;
                    $requestTranslation = null;
                    if (!\array_key_exists($workerKey, $workerWords)
                        && !self::readRequestPrefetchedWord($candidateLocale, $word, $requestTranslation)
                    ) {
                        $missing[] = $word;
                    }
                }
                foreach (\array_chunk($missing, MsWriteBudget::WORD_BATCH_MAX_ITEMS) as $chunk) {
                    $keys = [];
                    foreach ($chunk as $word) {
                        $keys[$word] = self::globalDictionaryWordCacheKey($candidateLocale, $word);
                    }
                    $records = [];
                    if ($cachePool !== null) {
                        try {
                            $records = $cachePool->getMultiple(\array_values($keys));
                        } catch (\Throwable) {
                            // 共享缓存失败时仍可执行有限批量数据库查询。
                        }
                    }
                    $unresolved = [];
                    foreach ($chunk as $word) {
                        $record = $records[$keys[$word]] ?? null;
                        if (\is_array($record) && \array_key_exists('found', $record)) {
                            $translation = (bool)$record['found']
                                ? (string)($record['translation'] ?? '') : null;
                            // Known misses stay out of worker L1 (shared layer keeps short nullTtl).
                            if (\is_string($translation) && $translation !== '') {
                                DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$candidateLocale])[$versionPrefix . $candidateLocale . '|' . $word] = $translation;
                            }
                            self::rememberRequestPrefetchedWord($candidateLocale, $word, $translation);
                        } else {
                            $unresolved[] = $word;
                        }
                    }
                    if ($unresolved === []) {
                        continue;
                    }
                    try {
                        // 与普通解析复用同一词条键，由统一缓存池执行 WLS 批量传输。
                        $translations = TraceGate::measurePhase(
                            'i18n.phrase.exact_dictionary_batch',
                            static fn(): array => $provider->exactWords($candidateLocale, $unresolved),
                            ['locale' => $candidateLocale, 'words' => \count($unresolved)],
                        );
                    } catch (\Throwable) {
                        // 查询未完成不能记为缺词，普通逐词回退仍可重试。
                        continue;
                    }
                    if (!\is_array($translations)) {
                        continue;
                    }
                    $writeRecords = [];
                    foreach ($unresolved as $word) {
                        $translation = $translations[$word] ?? null;
                        $translation = \is_string($translation) && $translation !== '' && $translation !== $word
                            ? $translation : null;
                        if (\is_string($translation)) {
                            DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$candidateLocale])[$versionPrefix . $candidateLocale . '|' . $word] = $translation;
                        }
                        self::rememberRequestPrefetchedWord($candidateLocale, $word, $translation);
                        $writeRecords[$keys[$word]] = ['found' => $translation !== null, 'translation' => $translation ?? ''];
                    }
                    if ($cachePool !== null) {
                        // UC-W3-01: word-level / bounded chunks only; never whole-locale bags.
                        foreach (MsWriteBudget::partitionWordRecords($writeRecords) as $batch) {
                            try {
                                $cachePool->setMultiple($batch, self::GLOBAL_DICTIONARY_WORD_SHARED_TTL_SECONDS);
                            } catch (\Throwable) {
                                // 已查明的数据库结果仍保留在本 Worker 的既有 L1 中。
                            }
                        }
                    }
                }
            }
        } finally {
            self::leaveTranslationResolution();
        }
    }

    /**
     * 读取 prefetchWords() / 全局词典路径已写入的 Worker/请求级词条缓存。
     * 仅查缓存，不触发 DB；未预取或已知缺词时返回 null（调用方回退 source）。
     */
    public static function getPrefetchedGlobalWord(string $locale, string $word): ?string
    {
        $locale = \trim($locale);
        $word = \trim($word);
        if ($locale === '' || $word === '') {
            return null;
        }

        $localWords = &DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$locale]);
        $prefetchKey = DictionaryCacheNamespace::cacheKey('', [$locale]) . $locale . '|' . $word;
        if (\array_key_exists($prefetchKey, $localWords)) {
            $cached = $localWords[$prefetchKey];

            return \is_string($cached) && $cached !== '' && $cached !== $word ? $cached : null;
        }

        $loadKey = DictionaryCacheNamespace::cacheKey($locale . '|' . $word, [$locale]);
        if (\array_key_exists($loadKey, $localWords)) {
            $cached = $localWords[$loadKey];

            return \is_string($cached) && $cached !== '' && $cached !== $word ? $cached : null;
        }

        $requestWord = null;
        if (self::readRequestPrefetchedWord($locale, $word, $requestWord)) {
            return \is_string($requestWord) && $requestWord !== '' && $requestWord !== $word
                ? $requestWord
                : null;
        }

        return null;
    }

    /**
     * Resolve a single legacy/global dictionary entry.
     *
     * @return string|null|false Translation, known miss, or transient failure.
     */
    private static function loadGlobalDictionaryWord(string $lang, string $word): string|null|false
    {
        $workerCacheKey = DictionaryCacheNamespace::cacheKey($lang . '|' . $word, [$lang]);
        $localWords = &DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$lang]);
        if (\array_key_exists($workerCacheKey, $localWords)) {
            $cached = $localWords[$workerCacheKey];
            // Known miss is stored as null; transient miss must not leak via raw-cache vs processBag mismatch.
            return \is_string($cached) || $cached === null ? $cached : null;
        }
        $requestWord = null;
        if (self::readRequestPrefetchedWord($lang, $word, $requestWord)) {
            return $requestWord;
        }

        if (self::globalDictionaryProvider() === null) {
            return null;
        }

        $cachePool = self::getSharedPhraseCachePool([$lang]);
        $cacheKey = self::globalDictionaryWordCacheKey($lang, $word);
        if ($cachePool !== null) {
            try {
                // CachePool::remember() performs the initial read itself. Do
                // not preflight with get(), which doubles every miss's WLS
                // round-trip before single-flight/DB resolution begins.
                $record = $cachePool->remember(
                    $cacheKey,
                    self::GLOBAL_DICTIONARY_WORD_SHARED_TTL_SECONDS,
                    static fn(): ?array => self::loadGlobalDictionaryWordRecordFromDatabase($lang, $word),
                    new RememberOptions(
                        nullTtl: 5,
                        jitter: true,
                        jitterRatio: 0.10,
                        singleFlight: true,
                        singleFlightTimeoutMs: self::globalDictionarySingleFlightTimeoutMs(),
                        computeOnSingleFlightTimeout: true,
                    )
                );

                if (\is_array($record) && \array_key_exists('found', $record)) {
                    $translation = (bool)$record['found']
                        ? (string)($record['translation'] ?? '')
                        : null;
                    if (\is_string($translation) && $translation !== '') {
                        DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey] = $translation;
                    }
                    return $translation;
                }

                return false;
            } catch (\Throwable) {
                // Exact indexed DB fallback remains bounded and preserves
                // translations when shared memory is temporarily unavailable.
            }
        }

        $record = self::loadGlobalDictionaryWordRecordFromDatabase($lang, $word);
        if (!\is_array($record)) {
            return false;
        }

        $translation = (bool)($record['found'] ?? false)
            ? (string)($record['translation'] ?? '')
            : null;
        if (\is_string($translation) && $translation !== '') {
            DictionaryCacheNamespace::processBag(self::BAG_WORKER_GLOBAL_DICTIONARY_WORD, self::$workerGlobalDictionaryWordCache, self::WORKER_GLOBAL_DICTIONARY_WORD_CACHE_MAX_ITEMS, [$lang])[$workerCacheKey] = $translation;
        }

        return $translation;
    }

    private static function rememberRequestPrefetchedWord(string $locale, string $word, ?string $translation): void
    {
        if (!Context::hasCurrent()) {
            return;
        }
        $cache = RequestContext::get(self::REQUEST_PREFETCHED_GLOBAL_WORDS_CONTEXT_KEY, []);
        if (!is_array($cache)) {
            $cache = [];
        }
        $cache[$locale . '|' . $word] = $translation;
        RequestContext::set(self::REQUEST_PREFETCHED_GLOBAL_WORDS_CONTEXT_KEY, $cache);
    }

    private static function readRequestPrefetchedWord(string $locale, string $word, mixed &$translation): bool
    {
        if (!Context::hasCurrent()) {
            return false;
        }
        $cache = RequestContext::get(self::REQUEST_PREFETCHED_GLOBAL_WORDS_CONTEXT_KEY, []);
        $key = $locale . '|' . $word;
        if (!is_array($cache) || !array_key_exists($key, $cache)) {
            return false;
        }
        $translation = $cache[$key];

        return true;
    }

    private static function globalDictionarySingleFlightTimeoutMs(): int
    {
        // A persistent storefront request must not queue behind a peer's
        // remote dictionary lock. The exact-word fallback is idempotent and
        // the shared recheck inside CachePool::remember still reuses a result
        // that was published before this call.
        return Runtime::isPersistent() ? 0 : self::GLOBAL_DICTIONARY_SINGLE_FLIGHT_TIMEOUT_MS;
    }

    private static function globalDictionaryWordCacheKey(string $locale, string $word): string
    {
        return 'global_dictionary_word|v1|' . \sha1($locale . '|' . $word);
    }

    /**
     * @return array{found:bool,translation:string}|null
     */
    private static function loadGlobalDictionaryWordRecordFromDatabase(string $lang, string $word): ?array
    {
        try {
            $translation = self::globalDictionaryProvider()?->word($lang, $word);
            return [
                'found' => \is_string($translation) && $translation !== '' && $translation !== $word,
                'translation' => \is_string($translation) ? $translation : '',
            ];
        } catch (\Throwable $throwable) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[Phrase] exact global dictionary DB load failed: ' . $throwable->getMessage(), [
                    'lang' => $lang,
                    'word_hash' => \sha1($word),
                ], 'phrase');
            }
            return null;
        }
    }

    /**
     * @return array<string,string>|null null means the DB read failed and should only be cached briefly.
     */
    private static function loadGlobalDictionaryWordsFromDatabase(string $lang, array $modules = []): ?array
    {
        if (self::shouldSkipHeavyLocaleDictionaryLoad()) {
            return [];
        }

        try {
            return self::globalDictionaryProvider()?->words($lang, $modules) ?? [];
        } catch (\Throwable $throwable) {
            if (\function_exists('w_log_warning')) {
                \w_log_warning('[Phrase] global dictionary DB load failed: ' . $throwable->getMessage(), [
                    'lang' => $lang,
                ], 'phrase');
            }
            return null;
        }

    }

    private static function globalDictionaryProvider(): ?GlobalDictionaryProviderInterface
    {
        if (self::$globalDictionaryProviderInstance instanceof GlobalDictionaryProviderInterface) {
            return self::$globalDictionaryProviderInstance;
        }

        try {
            $provider = ObjectManager::getInstance(\Weline\Framework\Runtime\RuntimeProviderResolver::class)
                ->resolve(GlobalDictionaryProviderInterface::class);
            if ($provider instanceof GlobalDictionaryProviderInterface) {
                self::$globalDictionaryProviderInstance = $provider;
                return $provider;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * Merge dictionaries without letting untranslated source=same-value rows hide real translations
     * from another module. This matters when generic labels such as "AI翻译" exist in multiple modules.
     */
    private static function mergePreferTranslatedWords(array $base_words, array $candidate_words): array
    {
        foreach ($candidate_words as $word => $translate) {
            if (!is_string($word) || !is_string($translate)) {
                continue;
            }

            if (
                !isset($base_words[$word])
                || $base_words[$word] === $word
                || $translate !== $word
            ) {
                $base_words[$word] = $translate;
            }
        }

        return $base_words;
    }
}
