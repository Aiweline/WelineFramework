<?php

declare(strict_types=1);

namespace Weline\Framework\Cache;

use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Runtime\ProcessSharedInterface;


/** Resolves and freezes the authoritative storefront generation vector. */
final class StorefrontCacheKeyContextResolver implements ProcessSharedInterface
{
    /**
     * Process-level freeze cache, keyed by the resolved scope triple.
     *
     * The frozen context is a pure function of (ScopeIdentity, lang, currency):
     * the namespace fingerprint derives from the identity plus the translation
     * locale chain, which in turn derives from lang and the website default
     * locale. Every request in a Worker re-froze the same triple, paying the
     * namespace-path expansion and the generation fingerprint each time. Sharing
     * the frozen result across requests keeps it as process memory, which is what
     * it is conceptually — a global cache-key coordinate, not request state.
     *
     * Only contexts that are cacheable are stored: the provisional/failed shapes
     * describe transient namespace trouble and must be recomputed per request.
     *
     * D-FW-22：条目必须携带冻结时刻的命名空间权威时钟。代际推进（本地 bump 的
     * afterCommit advance、WLS worker 的 IPC applyAuthorityChanges）即推进
     * processSnapshot 时钟——命中时比对时钟，推进即弃 entry 重冻。此前 entry
     * 无任何失效通道（生产 grep 实证 clearProcessCache 零调用方），worker 以
     * 冻结时刻代际终身拼凑全部 FPC/锁键（cache_version 维度）：跨 worker 冻结
     * 于不同代际时点 → 同一 (URI×locale×currency) 三元组键分叉 → build lock
     * flock 同叶并发多 holder（team-lead 6 并发探针 3×build_lock 实锤）+
     * publish/读键 split-brain 重复重建。worker 回收周期（百秒级）错相叠加
     * 翻译批代际搅动 = 慢性分叉常态。
     *
     * @var array<string, array{ctx: StorefrontCacheKeyContext, clock: int}>
     */
    private static array $processFreezeCache = [];

    private const PROCESS_FREEZE_MAX = 64;

    public function __construct(
        private readonly NamespaceGenerationInterface $generations,
        private readonly NamespacePath $namespacePath,
    ) {
    }

    /**
     * Drop the process-level freeze cache (namespace generations changed).
     */
    public static function clearProcessCache(): void
    {
        self::$processFreezeCache = [];
    }

    public function freezeCurrent(): StorefrontCacheKeyContext
    {
        $identity = RequestContext::scopeIdentity();
        if (!$this->isCompleteChannelIdentity($identity)) {
            if ($identity === null
                && RequestContext::getWelineWebsiteId() <= 0
                && trim(RequestContext::getWelineWebsiteCode()) === ''
            ) {
                $existing = StorefrontCacheKeyContext::current();
                if ($existing instanceof StorefrontCacheKeyContext && $existing->isGlobalScopeFallback()) {
                    return $existing;
                }
                $global = StorefrontCacheKeyContext::globalScopeFallback(
                    (string)RequestContext::getWelineUserLang(),
                    (string)RequestContext::getWelineUserCurrency(),
                );
                StorefrontCacheKeyContext::install($global);

                return $global;
            }

            return StorefrontCacheKeyContext::currentOrRequestFence('storefront_scope_incomplete');
        }

        $lang = trim(RequestContext::getWelineUserLang());
        $currency = trim(RequestContext::getWelineUserCurrency());
        $defaultLocale = \Weline\Framework\Phrase\LocaleFallbackChain::websiteDefaultLocale();
        $translationLocales = \Weline\Framework\Phrase\LocaleFallbackChain::candidates($lang, $defaultLocale);
        $existing = StorefrontCacheKeyContext::current();
        if ($existing instanceof StorefrontCacheKeyContext
            && $existing->cacheable
            && $existing->scopeIdentity?->equals($identity)
            && $existing->lang === ($lang !== '' ? $lang : 'zh_Hans_CN')
            && $existing->currency === ($currency !== '' ? $currency : 'CNY')
            && $existing->defaultLocale === $defaultLocale
            && $existing->translationLocales === $translationLocales
        ) {
            return $existing;
        }
        if ($existing instanceof StorefrontCacheKeyContext
            && !$existing->cacheable
            && $existing->failureCode === 'storefront_namespace_unavailable'
            && $existing->scopeIdentity?->equals($identity)
            && $existing->lang === ($lang !== '' ? $lang : 'zh_Hans_CN')
            && $existing->currency === ($currency !== '' ? $currency : 'CNY')
            && $existing->defaultLocale === $defaultLocale
            && $existing->translationLocales === $translationLocales
        ) {
            return $existing;
        }

        // Process-level freeze: the resolved context only depends on the scope
        // triple, so a peer request in this Worker already computed it.
        $freezeKey = \implode("\n", [
            $identity->canonicalKey(),
            $lang !== '' ? $lang : 'zh_Hans_CN',
            $currency !== '' ? $currency : 'CNY',
            $defaultLocale,
        ]);
        if (isset(self::$processFreezeCache[$freezeKey])) {
            $shared = self::$processFreezeCache[$freezeKey];
            $sharedCtx = \is_array($shared) ? ($shared['ctx'] ?? null) : null;
            $sharedClock = \is_array($shared) ? (int)($shared['clock'] ?? 0) : 0;
            $liveClock = $this->authorityClockProbe();
            if ($sharedCtx instanceof StorefrontCacheKeyContext
                && $sharedClock > 0
                && $liveClock !== null
                && $liveClock === $sharedClock
            ) {
                StorefrontCacheKeyContext::install($sharedCtx);

                return $sharedCtx;
            }
            // 时钟漂移（本地 afterCommit advance / WLS IPC applyAuthorityChanges 推进了
            // processSnapshot，哪怕推进的命名空间不在本向量内也保守重冻）或时钟不可证：
            // entry 的命名空间指纹可能已陈旧，弃之按本请求重冻。命中比对的是进程内存
            // 时钟读取，零 DB 成本；重冻每代际推进每键至多发生一次。
            unset(self::$processFreezeCache[$freezeKey]);
        }

        $provisional = $this->requestFence(
            $identity,
            $lang,
            $currency,
            'storefront_namespace_pending',
        );
        StorefrontCacheKeyContext::install($provisional);

        try {
            // 时钟必须在指纹读库之前取证：进程时钟只被 advance/IPC 单调推进，
            // 先取证宁可小一点（命中时因漂移重冻）也不能大（大=陈旧 entry 被接受，
            // D-FW-22 跨代际键分叉复发）。指纹解析本身可能向 processSnapshot 播种
            // 时钟，故本读取不能移到指纹之后。
            $clockAtFreeze = $this->authorityClockProbe() ?? 0;
            $fingerprint = $this->fingerprintForIdentity($identity, $provisional->translationLocales);
            $resolved = new StorefrontCacheKeyContext(
                $identity,
                $provisional->lang,
                $provisional->currency,
                $fingerprint,
                $this->translationKeyFingerprint($fingerprint, $provisional),
                true,
                '',
                $provisional->defaultLocale,
                $provisional->translationLocales,
            );
            StorefrontCacheKeyContext::install($resolved);
            // 时钟不可证（gen 实现无 processSnapshot，或新 worker 首请求时钟行
            // 尚未播种）的 entry 不进程共享：0 时钟 entry 第一次命中即漂移重冻
            // 是纯损耗，且 null 时钟语义上无从验证。仅安装请求态即可，下一请求
            // 时钟已播种，重冻路径自然补上共享。
            if ($clockAtFreeze > 0) {
                if (\count(self::$processFreezeCache) >= self::PROCESS_FREEZE_MAX
                    && !isset(self::$processFreezeCache[$freezeKey])
                ) {
                    unset(self::$processFreezeCache[\array_key_first(self::$processFreezeCache)]);
                }
                self::$processFreezeCache[$freezeKey] = ['ctx' => $resolved, 'clock' => $clockAtFreeze];
            }

            return $resolved;
        } catch (\Throwable) {
            $failed = new StorefrontCacheKeyContext(
                $identity,
                $provisional->lang,
                $provisional->currency,
                null,
                $provisional->cacheKeyFingerprint,
                false,
                'storefront_namespace_unavailable',
                $provisional->defaultLocale,
                $provisional->translationLocales,
            );
            StorefrontCacheKeyContext::install($failed);
            return $failed;
        }
    }

    /** Framework compatibility when no storefront installer is configured. */
    public function freezeLegacyDefault(): StorefrontCacheKeyContext
    {
        $identity = ScopeIdentity::channel(
            0,
            'default',
            'default',
            'default',
            ScopeIdentity::MODE_NORMAL,
        );
        $lang = Context::hasCurrent() ? RequestContext::getWelineUserLang() : 'zh_Hans_CN';
        $currency = Context::hasCurrent() ? RequestContext::getWelineUserCurrency() : 'CNY';
        $provisional = $this->requestFence($identity, $lang, $currency, 'legacy_namespace_pending');
        StorefrontCacheKeyContext::install($provisional);
        try {
            $fingerprint = $this->fingerprintForIdentity($identity, $provisional->translationLocales);
            $resolved = new StorefrontCacheKeyContext(
                $identity,
                $provisional->lang,
                $provisional->currency,
                $fingerprint,
                $this->translationKeyFingerprint($fingerprint, $provisional),
                true,
                '',
                $provisional->defaultLocale,
                $provisional->translationLocales,
            );
            StorefrontCacheKeyContext::install($resolved);
            return $resolved;
        } catch (\Throwable) {
            return $provisional;
        }
    }

    private const FINGERPRINT_MEMO_KEY = 'storefront.cache.namespace_fingerprint';

    /** 复用权威请求快照核对已冻结回执；不信任广播更新的进程向量。 */
    public function fingerprintForIdentity(ScopeIdentity $identity, array $translationLocales = [], ?string $policyPath = null): string
    {
        if (!RequestContext::isInitialized()) {
            return $this->generations->fingerprint(
                $this->namespacePathsForIdentity($identity, $translationLocales, $policyPath),
            );
        }

        // 同一请求内 FPC 键会构建 8–14 次：路径展开 + 逐条 sha256 只做一次。
        $requestId = RequestContext::getId();
        $memoKey = $this->fingerprintMemoKey($identity, $translationLocales, $policyPath);
        $memo = RequestContext::get(self::FINGERPRINT_MEMO_KEY, []);
        if (!\is_array($memo) || ($memo['request_id'] ?? null) !== $requestId) {
            $memo = ['request_id' => $requestId, 'values' => []];
        }
        $cached = $memo['values'][$memoKey] ?? null;
        if (\is_string($cached) && $cached !== '') {
            return $cached;
        }

        $fingerprint = $this->generations->fingerprint(
            $this->namespacePathsForIdentity($identity, $translationLocales, $policyPath),
        );
        $memo['values'][$memoKey] = $fingerprint;
        RequestContext::set(self::FINGERPRINT_MEMO_KEY, $memo);

        return $fingerprint;
    }

    private function fingerprintMemoKey(ScopeIdentity $identity, array $translationLocales, ?string $policyPath): string
    {
        return \md5(\implode('|', [
            (string)$identity->scopeKind,
            (string)$identity->websiteCode,
            (string)$identity->storeCode,
            (string)$identity->channelCode,
            (string)$identity->storeMode,
            \implode(',', $translationLocales),
            (string)$policyPath,
        ]));
    }

    private function translationKeyFingerprint(string $fingerprint, StorefrontCacheKeyContext $context): string
    {
        return hash('sha256', json_encode([
            'namespace' => $fingerprint,
            'lang' => $context->lang,
            'default_locale' => $context->defaultLocale,
            'translation_locales' => $context->translationLocales,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    /** @return list<string> */
    public function namespacePaths(string $websiteCode, array $translationLocales = []): array
    {
        $websiteCode = trim($websiteCode);
        if ($websiteCode === '') {
            throw new \InvalidArgumentException(__('Storefront 缓存版本缺少 website_code'));
        }

        return [
            $this->namespacePath->global('i18n'),
            ...\Weline\Framework\Phrase\DictionaryCacheNamespace::namespacePaths($translationLocales),
            $this->namespacePath->global('storefront', ['config']),
            $this->namespacePath->global('storefront', ['price']),
            $this->namespacePath->global('storefront', ['theme']),
            $this->namespacePath->global('storefront', ['auth']),
            $this->namespacePath->global('storefront', ['deploy']),
            $this->namespacePath->website($websiteCode),
            $this->namespacePath->website($websiteCode, ['config']),
            $this->namespacePath->website($websiteCode, ['catalog']),
            $this->namespacePath->website($websiteCode, ['price']),
            $this->namespacePath->website($websiteCode, ['theme']),
            $this->namespacePath->website($websiteCode, ['auth']),
        ];
    }

    /**
     * Scope-aware storefront vector. Parent paths remain in the vector, so a
     * Website bump invalidates its Stores and Channels without enumerating them.
     *
     * @return list<string>
     */
    public function namespacePathsForIdentity(ScopeIdentity $identity, array $translationLocales = [], ?string $policyPath = null): array
    {
        if (!$this->isCompleteChannelIdentity($identity)) {
            throw new \InvalidArgumentException(__('Storefront 缓存版本缺少完整 Channel Scope'));
        }

        $websiteCode = (string)$identity->websiteCode;
        $storeCode = (string)$identity->storeCode;
        $channelCode = (string)$identity->channelCode;
        $storeMode = (string)$identity->storeMode;

        $paths = [
            ...$this->namespacePaths($websiteCode, $translationLocales),
            $this->namespacePath->website($websiteCode, ['theme', 'store', $storeCode, $storeMode]),
            $this->namespacePath->website(
                $websiteCode,
                ['theme', 'store', $storeCode, $storeMode, 'channel', $channelCode],
            ),
        ];

        // 读路径 Extra.namespaces ∪ 全局 Storefront 向量（写失效仍以 Enricher 为准）
        foreach ($this->extraNamespacesForCurrentRequest($policyPath) as $extraNs) {
            $paths[] = $extraNs;
        }

        return array_values(array_unique($paths));
    }

    /**
     * Path Extra namespaces join the FPC generation vector only.
     *
     * Scope freeze ({@see freezeCurrent}) must stay path-stable for Phrase/HotCache.
     * Never infer Extra from the current Request URI when $policyPath is null —
     * that contaminated StorefrontCacheKeyContext.namespaceFingerprint with FPC
     * path policy and cold-loaded fpcSnapshot on every freeze.
     *
     * @return list<string>
     */
    private function extraNamespacesForCurrentRequest(?string $policyPath = null): array
    {
        try {
            if ($policyPath === null || $policyPath === '') {
                return [];
            }
            if (!class_exists(\Weline\Framework\Controller\Extra\ExtraPolicyResolver::class)) {
                return [];
            }
            /** @var \Weline\Framework\Controller\Extra\ExtraPolicyResolver $resolver */
            $resolver = \Weline\Framework\Manager\ObjectManager::getInstance(
                \Weline\Framework\Controller\Extra\ExtraPolicyResolver::class
            );
            return $resolver->namespacesForPath((string)$policyPath, 'fpc');
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 进程命名空间权威时钟读取。返回 null 表示时钟不可证：
     * generations 实现不是数据库仓库（无 processSnapshot）或快照形状异常。
     *
     * 该读取是纯进程内存访问（零 DB 往返），因此命中路径每请求比对是免费的。
     * 时钟语义：本地 bump 的 afterCommit advance 与 WLS worker 的 IPC
     * applyAuthorityChanges 都会单调推进它；跨进程推进未被本进程观察到时不体现
     * （IPC 是唯一通道——这正是 entry 时钟语义正确的范围：IPC 断供已属更广故障，
     * 非本机制的责任面）。
     */
    private function authorityClockProbe(): ?int
    {
        if (!\method_exists($this->generations, 'processSnapshot')) {
            return null;
        }
        try {
            /** @var mixed $snapshot */
            $snapshot = $this->generations->processSnapshot();
            if (!\is_array($snapshot)) {
                return null;
            }
            $clock = $snapshot['authority_clock'] ?? null;

            return \is_int($clock) ? $clock : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function requestFence(
        ScopeIdentity $identity,
        string $lang,
        string $currency,
        string $failureCode,
    ): StorefrontCacheKeyContext {
        $lang = trim($lang) !== '' ? trim($lang) : 'zh_Hans_CN';
        $currency = trim($currency) !== '' ? trim($currency) : 'CNY';
        $requestId = RequestContext::getId()
            ?? (Context::hasCurrent() ? 'context-' . spl_object_id(Context::current()) : 'process-' . getmypid());
        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (\Throwable) {
            $nonce = str_replace('.', '', uniqid('', true));
        }

        return new StorefrontCacheKeyContext(
            $identity,
            $lang,
            $currency,
            null,
            hash('sha256', implode('|', [
                'request-fence-v1',
                $requestId,
                $identity->canonicalKey(),
                $lang,
                $currency,
                $nonce,
            ])),
            false,
            $failureCode,
        );
    }

    private function isCompleteChannelIdentity(?ScopeIdentity $identity): bool
    {
        return $identity instanceof ScopeIdentity
            && $identity->scopeKind === ScopeIdentity::KIND_CHANNEL
            && $identity->websiteId !== null
            && $identity->websiteCode !== null
            && $identity->storeCode !== null
            && $identity->channelCode !== null
            && $identity->storeMode !== null;
    }
}
