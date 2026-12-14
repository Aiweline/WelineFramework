<?php

declare(strict_types=1);

/**
 * 缓存池
 * 
 * 在 Adapter 基础上提供业务层功能。
 * 使用组合而非继承（LSP）。
 * 
 * @author Aiweline
 * @email aiweline@qq.com
 */

namespace Weline\Framework\Cache\Pool;

use Weline\Framework\Cache\Contract\BatchCacheAdapterInterface;
use Weline\Framework\Cache\Contract\CacheAdapterInterface;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Contract\HotKeyAwareInterface;
use Weline\Framework\Cache\Contract\RemembererInterface;
use Weline\Framework\Cache\Contract\RememberOptions;
use Weline\Framework\Cache\Contract\SingleFlightInterface;
use Weline\Framework\Cache\Contract\StatsInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Service\HotKeyTracker;
use Weline\Framework\Cache\Service\SingleFlightCoordinator;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;

class CachePool implements CachePoolInterface, RemembererInterface
{
    /**
     * 默认 TTL 抖动比例（避免缓存雪崩）。permanent 池强制 0；
     * 短 TTL 池（< 60s）也会被自动忽略以保证语义。
     */
    public const DEFAULT_JITTER_RATIO = 0.10;

    private string $identity;
    private string $tip;
    private bool $permanent;
    private int $defaultTtl;
    private bool $enabled;
    private bool $environmentScoped;
    private CacheAdapterInterface $adapter;
    private float $jitterRatio;
    private ?SingleFlightInterface $singleFlight = null;
    private ?HotKeyAwareInterface $hotKeyTracker = null;

    private int $hits = 0;
    private int $misses = 0;

    public function __construct(
        string $identity,
        CacheAdapterInterface $adapter,
        string $tip = '',
        bool $permanent = false,
        int $defaultTtl = 1800,
        bool $enabled = true,
        float $jitterRatio = 0.0,
        bool $environmentScoped = false
    ) {
        $this->identity = $identity;
        $this->adapter = $adapter;
        $this->tip = $tip;
        $this->permanent = $permanent;
        $this->defaultTtl = $defaultTtl;
        $this->enabled = $enabled;
        $this->environmentScoped = $environmentScoped;
        $this->jitterRatio = $this->normalizeJitterRatio($jitterRatio);
    }

    public function getIdentity(): string
    {
        return $this->identity;
    }

    public function getTip(): string
    {
        return $this->tip;
    }

    public function isPermanent(): bool
    {
        return $this->permanent;
    }

    public function get(string $key): mixed
    {
        if (!$this->enabled) {
            $this->misses++;
            return null;
        }

        $value = $this->adapter->get($this->buildKey($key));
        
        if ($value === null) {
            $this->misses++;
            return null;
        }
        
        $this->hits++;
        return $value;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        if (!$this->enabled) {
            return true;
        }

        // ttl < 0 → adapter forever (0). ttl === 0 → pool defaultTtl (BC).
        if ($ttl < 0) {
            return $this->adapter->set($this->buildKey($key), $value, 0);
        }

        $ttl = $ttl > 0 ? $ttl : $this->defaultTtl;
        $ttl = $this->applyJitter($ttl);
        return $this->adapter->set($this->buildKey($key), $value, $ttl);
    }

    public function getCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): mixed {
        if (!$this->enabled) {
            $this->misses++;
            return null;
        }

        $value = $this->adapter->get($this->buildCustomKey($key, $website, $lang, $currency));
        if ($value === null) {
            $this->misses++;
            return null;
        }

        $this->hits++;
        return $value;
    }

    public function setCustom(
        string $key,
        mixed $value,
        int $ttl = 0,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        if (!$this->enabled) {
            return true;
        }

        $ttl = $ttl > 0 ? $ttl : $this->defaultTtl;
        $ttl = $this->applyJitter($ttl);
        return $this->adapter->set($this->buildCustomKey($key, $website, $lang, $currency), $value, $ttl);
    }

    public function deleteCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->adapter->delete($this->buildCustomKey($key, $website, $lang, $currency));
    }

    public function hasCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        if (!$this->enabled) {
            return false;
        }

        return $this->adapter->has($this->buildCustomKey($key, $website, $lang, $currency));
    }

    /**
     * 防穿透 + 防击穿 + 防雪崩 一体化回源 API。
     *
     * - 缓存命中（包括 null 哨兵）→ 直接返回；
     * - 未命中 → 通过 single-flight 协调让一个 worker / 协程执行回调；
     * - 回调返回 null → 写入 null 哨兵 + 短 TTL（防穿透）；
     * - 回调返回真实值 → 写入正常 TTL（带抖动，防雪崩）。
     */
    public function remember(string $key, int $ttl, callable $callback, ?RememberOptions $options = null): mixed
    {
        $options ??= new RememberOptions();

        if (!$this->enabled) {
            return $callback();
        }

        $cached = $this->get($key);
        if ($cached === RememberOptions::NULL_SENTINEL) {
            $this->trackHotKey($key, $options);
            return null;
        }
        if ($cached !== null) {
            $this->trackHotKey($key, $options);
            return $cached;
        }

        $token = null;
        // 单飞锁必须跟着存储键：默认键已带店面维度，不能跨站点共享同一把锁。
        $flightKey = $this->buildKey($key);
        if ($options->singleFlight) {
            $token = $this->getSingleFlight()->acquire($flightKey, $options->singleFlightTimeoutMs);

            if ($token === null) {
                $retry = $this->get($key);
                if ($retry === RememberOptions::NULL_SENTINEL) {
                    return null;
                }
                if ($retry !== null) {
                    return $retry;
                }
                if (!$options->computeOnSingleFlightTimeout) {
                    return null;
                }
            }
        }

        try {
            $value = $callback();
        } catch (\Throwable $e) {
            if ($token !== null) {
                $this->getSingleFlight()->release($flightKey, $token);
            }
            throw $e;
        }

        $resolvedTtl = $ttl > 0 ? $ttl : $this->defaultTtl;
        if ($value === null) {
            $nullTtl = $options->nullTtl > 0 ? $options->nullTtl : $resolvedTtl;
            $this->setRaw($key, RememberOptions::NULL_SENTINEL, $nullTtl, false);
        } else {
            $jitterFlag = $options->jitter ?? null;
            $useJitter = $jitterFlag !== false;
            $this->setRaw($key, $value, $resolvedTtl, $useJitter, $options->jitterRatio);
            $this->trackHotKey($key, $options, $value, $resolvedTtl);
        }

        if ($token !== null) {
            $this->getSingleFlight()->release($flightKey, $token);
        }

        return $value;
    }

    public function rememberCustom(
        string $key,
        int $ttl,
        callable $callback,
        bool $website = false,
        bool $lang = false,
        bool $currency = false,
        ?RememberOptions $options = null
    ): mixed {
        // Dimension flags are applied to the logical key so single-flight and
        // storage stay aligned with getCustom/setCustom.
        $scopedKey = KeyBuilder::applyDimensionFlags($key, $website, $lang, $currency, false);

        return $this->remember($scopedKey, $ttl, $callback, $options);
    }

    /**
     * 注入自定义 single-flight 协调器（测试 / 高级场景使用）。
     */
    public function setSingleFlight(SingleFlightInterface $singleFlight): void
    {
        $this->singleFlight = $singleFlight;
    }

    /**
     * 注入自定义热点 key 跟踪器。
     */
    public function setHotKeyTracker(HotKeyAwareInterface $tracker): void
    {
        $this->hotKeyTracker = $tracker;
    }

    public function delete(string $key): bool
    {
        return $this->adapter->delete($this->buildKey($key));
    }

    public function clear(): bool
    {
        $this->hits = 0;
        $this->misses = 0;
        $result = $this->adapter->clear();

        if ($result) {
            $this->dispatchCacheFlushedEvent('clear');
        }

        return $result;
    }

    public function has(string $key): bool
    {
        if (!$this->enabled) {
            return false;
        }

        return $this->adapter->has($this->buildKey($key));
    }

    public function getMultiple(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        if (!$this->enabled) {
            $result = [];
            foreach ($keys as $key) {
                $this->misses++;
                $result[$key] = null;
            }

            return $result;
        }

        if ($this->adapter instanceof BatchCacheAdapterInterface) {
            $logicalKeys = [];
            $physicalKeys = [];
            foreach ($keys as $key) {
                $logical = (string) $key;
                $logicalKeys[] = $logical;
                $physicalKeys[] = $this->buildKey($logical);
            }

            $physicalValues = $this->adapter->getMultiple($physicalKeys);
            $result = [];
            foreach ($logicalKeys as $index => $logical) {
                $physical = $physicalKeys[$index];
                $value = \array_key_exists($physical, $physicalValues)
                    ? $physicalValues[$physical]
                    : null;
                if ($value === null) {
                    $this->misses++;
                } else {
                    $this->hits++;
                }
                $result[$logical] = $value;
            }

            return $result;
        }

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get((string) $key);
        }

        return $result;
    }

    /**
     * Batch read for HotCache policy envelopes (same physical keys as getCustom).
     *
     * @param list<string>|array<int|string, string> $keys
     * @return array<string, mixed>
     */
    public function getMultipleCustom(
        array $keys,
        bool $website = false,
        bool $lang = false,
        bool $currency = false,
    ): array {
        if ($keys === []) {
            return [];
        }

        if (!$this->enabled) {
            $result = [];
            foreach ($keys as $key) {
                $this->misses++;
                $result[(string)$key] = null;
            }

            return $result;
        }

        if ($this->adapter instanceof BatchCacheAdapterInterface) {
            $logicalKeys = [];
            $physicalKeys = [];
            foreach ($keys as $key) {
                $logical = (string)$key;
                $logicalKeys[] = $logical;
                $physicalKeys[] = $this->buildCustomKey($logical, $website, $lang, $currency);
            }

            $physicalValues = $this->adapter->getMultiple($physicalKeys);
            $result = [];
            foreach ($logicalKeys as $index => $logical) {
                $physical = $physicalKeys[$index];
                $value = \array_key_exists($physical, $physicalValues)
                    ? $physicalValues[$physical]
                    : null;
                if ($value === null) {
                    $this->misses++;
                } else {
                    $this->hits++;
                }
                $result[$logical] = $value;
            }

            return $result;
        }

        $result = [];
        foreach ($keys as $key) {
            $result[(string)$key] = $this->getCustom((string)$key, $website, $lang, $currency);
        }

        return $result;
    }

    public function setMultiple(array $values, int $ttl = 0): bool
    {
        if (!$this->enabled) {
            return true;
        }

        if ($values === []) {
            return true;
        }

        // One jitter for the whole batch — same semantics as historical batch path.
        $ttl = $ttl > 0 ? $ttl : $this->defaultTtl;
        $ttl = $this->applyJitter($ttl);

        if ($this->adapter instanceof BatchCacheAdapterInterface) {
            $payload = [];
            foreach ($values as $key => $value) {
                $payload[$this->buildKey((string) $key)] = $value;
            }

            return $this->adapter->setMultiple($payload, $ttl);
        }

        $success = true;
        foreach ($values as $key => $value) {
            // setRaw(..., useJitter=false): TTL already jittered once above.
            if (!$this->setRaw((string) $key, $value, $ttl, false)) {
                $success = false;
            }
        }

        return $success;
    }

    public function deleteMultiple(array $keys): bool
    {
        if ($keys === []) {
            return true;
        }

        if ($this->adapter instanceof BatchCacheAdapterInterface) {
            $physicalKeys = [];
            foreach ($keys as $key) {
                $physicalKeys[] = $this->buildKey((string) $key);
            }

            return $this->adapter->deleteMultiple($physicalKeys);
        }

        $success = true;
        foreach ($keys as $key) {
            if (!$this->delete((string) $key)) {
                $success = false;
            }
        }

        return $success;
    }

    public function getStats(): array
    {
        $adapterStats = [];
        
        if ($this->adapter instanceof StatsInterface) {
            $adapterStats = [
                'adapter_hits' => $this->adapter->getHits(),
                'adapter_misses' => $this->adapter->getMisses(),
                'adapter_hit_ratio' => $this->adapter->getHitRatio(),
            ];
            if (\method_exists($this->adapter, 'getDetailedStats')) {
                $adapterStats['adapter_details'] = $this->adapter->getDetailedStats();
            }
        }

        $total = $this->hits + $this->misses;
        
        return array_merge([
            'identity' => $this->identity,
            'tip' => $this->tip,
            'hits' => $this->hits,
            'misses' => $this->misses,
            'hit_ratio' => $total > 0 ? round($this->hits / $total * 100, 2) : 0,
            'permanent' => $this->permanent,
            'enabled' => $this->enabled,
            'environment_scoped' => $this->environmentScoped,
            'default_ttl' => $this->defaultTtl,
            'jitter_ratio' => $this->jitterRatio,
            'adapter' => get_class($this->adapter),
        ], $adapterStats);
    }

    /**
     * 构建缓存键
     *
     * 已安装 Storefront 上下文时默认带店面隔离维度（终裁 2026-12-11）；
     * 可进程共享的路径必须走显式无维度的 Custom API。
     */
    protected function buildKey(string $key): string
    {
        if (\Weline\Framework\Cache\StorefrontCacheKeyContext::current() !== null) {
            $key = KeyBuilder::applyDimensionFlags($key, true, true, true, true);
        }
        if ($this->environmentScoped) {
            $key = 'env:' . KeyBuilder::environmentHash(['pool' => $this->identity]) . ':' . $key;
        }

        return KeyBuilder::build($this->identity, $key);
    }

    /**
     * Custom path only injects dimensions explicitly enabled by the caller.
     */
    protected function buildCustomKey(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): string {
        $scoped = KeyBuilder::applyDimensionFlags($key, $website, $lang, $currency, false);

        return KeyBuilder::build($this->identity, $scoped);
    }

    /**
     * 不经常规 jitter 处理的内部写入（Remember 内部使用，可控制是否抖动）。
     */
    private function setRaw(string $key, mixed $value, int $ttl, bool $useJitter, ?float $jitterRatio = null): bool
    {
        $effectiveTtl = $ttl > 0 ? $ttl : $this->defaultTtl;
        if ($useJitter) {
            $ratio = $jitterRatio !== null ? $this->normalizeJitterRatio($jitterRatio) : $this->jitterRatio;
            $effectiveTtl = $this->applyJitterWithRatio($effectiveTtl, $ratio);
        }
        return $this->adapter->set($this->buildKey($key), $value, $effectiveTtl);
    }

    private function applyJitter(int $ttl): int
    {
        return $this->applyJitterWithRatio($ttl, $this->jitterRatio);
    }

    private function applyJitterWithRatio(int $ttl, float $ratio): int
    {
        if ($ttl <= 0 || $this->permanent || $ratio <= 0.0 || $ttl < 60) {
            return $ttl;
        }

        $delta = (int) \floor($ttl * $ratio);
        if ($delta <= 0) {
            return $ttl;
        }

        $jitter = \random_int(-$delta, $delta);
        $result = $ttl + $jitter;
        return $result > 0 ? $result : $ttl;
    }

    private function normalizeJitterRatio(float $ratio): float
    {
        if ($ratio <= 0.0) {
            return 0.0;
        }
        if ($ratio >= 0.5) {
            return 0.5;
        }
        return $ratio;
    }

    private function getSingleFlight(): SingleFlightInterface
    {
        if ($this->singleFlight === null) {
            $this->singleFlight = new SingleFlightCoordinator();
        }
        return $this->singleFlight;
    }

    private function getHotKeyTracker(): HotKeyAwareInterface
    {
        if ($this->hotKeyTracker === null) {
            $this->hotKeyTracker = new HotKeyTracker();
        }
        return $this->hotKeyTracker;
    }

    private function trackHotKey(string $key, RememberOptions $options, mixed $value = null, int $ttl = 0): void
    {
        if (!$options->hotKeyTrack) {
            return;
        }

        $tracker = $this->getHotKeyTracker();
        $tracker->touch($this->identity, $key);

        if (\is_callable($options->hotKeyHandler) && $tracker->isHot($this->identity, $key)) {
            try {
                ($options->hotKeyHandler)([
                    'identity' => $this->identity,
                    'key' => $key,
                    'value' => $value,
                    'ttl' => $ttl,
                    'hits' => $tracker->getHits($this->identity, $key),
                ]);
            } catch (\Throwable) {
                // 热点处理失败不应影响主流程
            }
        }
    }

    /**
     * 当前 jitter 比例（用于诊断）
     */
    public function getJitterRatio(): float
    {
        return $this->jitterRatio;
    }

    /**
     * 获取适配器
     */
    public function getAdapter(): CacheAdapterInterface
    {
        return $this->adapter;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * 重置统计
     */
    public function resetStats(): void
    {
        $this->hits = 0;
        $this->misses = 0;
        
        if ($this->adapter instanceof StatsInterface) {
            $this->adapter->resetStats();
        }
    }

    protected function dispatchCacheFlushedEvent(string $operation): void
    {
        try {
            ObjectManager::getInstance(EventsManager::class)->dispatch(
                'Weline_Framework_Cache::integration::cache_flushed',
                [
                    'identity' => $this->identity,
                    'operation' => $operation,
                    'tip' => $this->tip,
                ]
            );
        } catch (\Throwable) {
            // Cache clear should never fail just because runtime integration hooks are unavailable.
        }
    }
}
