<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\Context;
use Weline\Framework\Phrase\DictionaryCacheNamespace;
use Weline\Framework\Phrase\LocaleFallbackChain;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Phrase\ParserRequestState;
use Weline\Framework\Runtime\RequestContext;

/**
 * BUG-204 契约：regionWords 区词典必须有界、可逐出、闩锁一致。
 *
 * 逐出三不变量：
 * 1. 字节/数量超预算时最冷区被逐出（词典+闩锁+LRU+账同步清）；
 * 2. 逐出后再次访问必须重新加载（闩锁不得短路返回空词典——翻译全灭缺陷）；
 * 3. evictRegionsForLocale 清掉该 lang 的所有 area 区。
 */
final class ParserRegionResidencyTest extends TestCase
{
    protected function setUp(): void
    {
        Parser::clearWorkerCaches();
    }

    protected function tearDown(): void
    {
        Parser::clearWorkerCaches();
    }

    public function testEvictRegionClearsLatchLruAndBytes(): void
    {
        $this->seedRegion('en_US|frontend', 100);
        $this->seedRegion('de_DE|frontend', 100);

        self::assertCount(2, $this->regionWords());
        self::assertCount(2, $this->regionLatched());

        Parser::evictRegionsForLocale('en_US');

        self::assertCount(1, $this->regionWords());
        self::assertArrayHasKey('de_DE|frontend', $this->regionWords());
        // 闩锁同步清：en_US 的任何区都不得残留闩锁
        foreach (\array_keys($this->regionLatched()) as $region) {
            self::assertStringStartsNotWith('en_US|', (string)$region);
        }
    }

    public function testEvictRegionsForLocaleCoversAllAreas(): void
    {
        $this->seedRegion('fr_FR|frontend', 50);
        $this->seedRegion('fr_FR|backend', 50);
        $this->seedRegion('en_US|frontend', 50);

        $evicted = Parser::evictRegionsForLocale('fr_FR');

        \sort($evicted);
        self::assertSame(['fr_FR|backend', 'fr_FR|frontend'], $evicted);
        self::assertCount(1, $this->regionWords());
        self::assertArrayHasKey('en_US|frontend', $this->regionWords());
    }

    public function testLatchOrphanIsCleanedWhenBagPurgedExternally(): void
    {
        // 模拟 purgeBoundBagsForLocale 直接 unset 袋键（绕过 evictRegion）后闩锁孤儿：
        // evictRegionsForLocale 必须连闩锁孤儿一起清。
        $this->seedRegion('ar_SA|frontend', 50);
        $words = $this->prop('regionWords');
        $words->setValue(null, []);
        // 闩锁还在、袋已空
        self::assertCount(1, $this->regionLatched());
        self::assertCount(0, $this->regionWords());

        Parser::evictRegionsForLocale('ar_SA');
        self::assertCount(0, $this->regionLatched());
    }

    public function testLruBudgetEvictsColdestRegionAndKeepsNewest(): void
    {
        // 塞 7 个区（超过 REGION_RESIDENT_MAX_COUNT=6），最冷的必须被逐、最新的驻留。
        $locales = ['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF', 'gg_GG'];
        foreach ($locales as $i => $locale) {
            $this->loadRegionDirect($locale . '|frontend', 10);
        }

        $resident = \array_keys($this->regionWords());
        self::assertLessThanOrEqual(6, \count($resident));
        self::assertContains('gg_GG|frontend', $resident, '最新加载的区必须驻留（零自残窗口）');
        self::assertNotContains('aa_AA|frontend', $resident, '最冷区必须被逐出');
        // 被逐区的闩锁必须同步清（允许重载）
        self::assertArrayNotHasKey('aa_AA|frontend', $this->regionLatched());
    }

    public function testByteBudgetEvictsWhenOversized(): void
    {
        // 每区 ~200B/词（估算器均值系数）；5 区 × 60k 词必然超 48MB 预算。
        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE'] as $locale) {
            $this->loadRegionDirect($locale . '|frontend', 60000);
        }

        $bytesProp = $this->prop('regionBytes')->getValue();
        $total = \array_sum(\is_array($bytesProp) ? $bytesProp : []);
        self::assertLessThanOrEqual(48 * 1024 * 1024, $total, '总字节必须回到预算内');
        self::assertArrayHasKey('ee_EE|frontend', $this->regionWords(), '最新区驻留');
    }

    public function testEvictedRegionReloadIsNotLatchedEmpty(): void
    {
        // 核心回归：驱逐后闩锁若残留，lazyLoadRegion 短路返回 [] ⇒ 翻译全灭。
        // 这里验证驱逐路径之后 regionLoadAttempted 无该区记录（重载通道打开）。
        $this->seedRegion('ja_JP|frontend', 100);
        self::assertArrayHasKey('ja_JP|frontend', $this->regionLatched());

        Parser::evictRegionsForLocale('ja_JP');

        self::assertArrayNotHasKey('ja_JP|frontend', $this->regionLatched(), '闩锁必须随驱逐清除');
        self::assertArrayNotHasKey('ja_JP|frontend', $this->regionWords());
    }

    public function testClearWorkerCachesResetsRegionResidencyState(): void
    {
        $this->seedRegion('en_US|frontend', 100);
        Parser::clearWorkerCaches();

        self::assertSame([], $this->regionWords());
        self::assertSame([], $this->regionLatched());
        $lru = $this->prop('regionLru')->getValue();
        $bytes = $this->prop('regionBytes')->getValue();
        self::assertSame([], \is_array($lru) ? $lru : ['nonempty']);
        self::assertSame([], \is_array($bytes) ? $bytes : ['nonempty']);
    }

    public function testProtectedRegionSurvivesEvictionWhenAllOthersPinned(): void
    {
        // BUG-350 回归：并发 fiber 场景下其余区全部 pin 住时，执法循环唯一能选中的
        // 未 pin 区就是「刚加载完尚未 return 的本区」——修复前本区被逐出，
        // lazyLoadRegion return self::$regionWords[$region] 读到 null 违反 array
        // 返回类型，__() 热路径 TypeError 全灭。执法必须跳过 protectedRegion。
        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF'] as $locale) {
            $this->seedRegion($locale . '|frontend', 50);
        }
        // 全部 6 区 pin 死（模拟其他请求 fiber 正在渲染它们）。
        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF'] as $locale) {
            \Weline\Framework\Phrase\DictionaryCacheNamespace::pinLocaleBucket($locale);
        }

        // 第 7 区入袋（超 REGION_RESIDENT_MAX_COUNT=6），以保护者身份执法。
        $this->seedRegion('gg_GG|frontend', 50);
        $this->invoke('enforceRegionResidency', 'gg_GG|frontend');

        self::assertArrayHasKey(
            'gg_GG|frontend',
            $this->regionWords(),
            '刚加载的保护区绝不许被自己的加载执法逐出（TypeError 根因）',
        );

        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF'] as $locale) {
            \Weline\Framework\Phrase\DictionaryCacheNamespace::unpinLocaleBucket($locale);
        }
    }

    public function testRequestContextCleanupReleasesPinsHeldByRequestState(): void
    {
        // 合成请求（process-l1-hydrate）不经过 StateManager::reset，只走
        // RequestContext::cleanup。pin 若不挂在清理回调上，会随请求态整体丢弃而永久驻留：
        // 实测 worker 驻留 49 个 locale 袋（上限 4）≈ 690MB，admission 持续拒绝。
        Context::enter(new Context());
        RequestContext::init();
        RequestContext::setId('pin-cleanup-' . \uniqid('', true));
        $state = $this->invoke('requestState');
        self::assertInstanceOf(ParserRequestState::class, $state);
        $this->invoke('pinRequestRegion', $state, 'en_US|frontend');
        self::assertTrue(DictionaryCacheNamespace::isLocaleBucketPinned('en_US'));

        RequestContext::cleanup();

        self::assertFalse(
            DictionaryCacheNamespace::isLocaleBucketPinned('en_US'),
            '请求上下文清理时必须归还本请求 pin 的 locale 桶',
        );
        Context::leave();
    }

    public function testWarmupPreloadReleasesPinsSoRegionBudgetApplies(): void
    {
        // 冷启动预热 preloadResidentDictionaryRegions 只加载不渲染，不得长期持有 pin：
        // pin 会让 enforceRegionResidency 跳过全部区，48MB/6 区预算失效
        // （实测 96 区全驻留 634.6MB、进程峰值 ~669-704MB）。
        Context::enter(new Context());
        RequestContext::init();
        RequestContext::setId('preload-budget-' . \uniqid('', true));
        try {
            $state = $this->invoke('requestState');
            foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE'] as $locale) {
                $region = $locale . '|frontend';
                $this->invoke('pinRequestRegion', $state, $region);
                self::assertTrue(
                    DictionaryCacheNamespace::isLocaleBucketPinned($locale),
                    '前置：加载期该区应处于 pin 保护',
                );
                $this->loadRegionDirect($region, 60000);
                $this->invoke('releaseWarmupRegionPin', $region);
                self::assertFalse(
                    DictionaryCacheNamespace::isLocaleBucketPinned($locale),
                    '预热加载完必须归还 pin，否则预算执法永远跳过该区',
                );
            }

            $bytes = $this->prop('regionBytes')->getValue();
            self::assertLessThanOrEqual(
                48 * 1024 * 1024,
                \array_sum(\is_array($bytes) ? $bytes : []),
                '归还 pin 后总字节必须回到驻留预算内',
            );
            self::assertLessThanOrEqual(6, \count($this->regionWords()), '区数必须回到预算内');
        } finally {
            RequestContext::cleanup();
            Context::leave();
        }
    }

    // ── 交叉并发访问：多 Fiber 同时 pin/unpin，引用计数与预算执法 ──────────────

    public function testSameLocalePinnedByTwoFibersReleasesPerHolder(): void
    {
        $this->seedRegion('en_US|frontend', 50);

        $fiberA = $this->startRequestFiber(['en_US|frontend']);
        $fiberB = $this->startRequestFiber(['en_US|frontend']);
        $fiberA->start();
        $fiberB->start();

        self::assertSame(2, $this->pinRefcount('en_US'), '同一 locale 被两个 Fiber pin 必须是两条独立引用');
        $stateA = $this->fiberRequestState($fiberA);
        $stateB = $this->fiberRequestState($fiberB);
        self::assertNotSame($stateA, $stateB, '请求态必须 Fiber 隔离，否则 pin 账互相覆盖');
        self::assertSame(['en_US|frontend' => true], $stateA->pinnedRegions);
        self::assertSame(['en_US|frontend' => true], $stateB->pinnedRegions);

        $fiberA->resume();
        self::assertTrue($fiberA->isTerminated());
        self::assertSame(1, $this->pinRefcount('en_US'), 'A 归还只减自己那一份，不得把 B 的 pin 一起放掉');
        self::assertTrue(DictionaryCacheNamespace::isLocaleBucketPinned('en_US'));

        DictionaryCacheNamespace::evictLocaleBucket('en_US');
        self::assertArrayHasKey('en_US|frontend', $this->regionWords(), 'B 仍持 pin 时驱逐必须被拒绝');

        $fiberB->resume();
        self::assertTrue($fiberB->isTerminated());
        self::assertSame(0, $this->pinRefcount('en_US'));
        self::assertFalse(DictionaryCacheNamespace::isLocaleBucketPinned('en_US'));

        DictionaryCacheNamespace::evictLocaleBucket('en_US');
        self::assertArrayNotHasKey('en_US|frontend', $this->regionWords(), '最后一个持有者归还后才允许驱逐');
    }

    public function testEvictionSkipsPinnedButStillEnforcesDuringConcurrency(): void
    {
        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF'] as $locale) {
            $this->seedRegion($locale . '|frontend', 50);
        }
        $fiber = $this->startRequestFiber(['aa_AA|frontend', 'bb_BB|frontend']);
        $fiber->start();

        $this->loadRegionDirect('gg_GG|frontend', 50, 'gg_GG|frontend');

        self::assertSame(6, \count($this->regionWords()), '并发期间未饱和的 pin 不破坏预算上限');
        self::assertArrayHasKey('aa_AA|frontend', $this->regionWords(), 'pin 区必须存活');
        self::assertArrayHasKey('bb_BB|frontend', $this->regionWords(), 'pin 区必须存活');
        self::assertArrayHasKey('gg_GG|frontend', $this->regionWords(), '刚加载区必须存活');
        self::assertArrayNotHasKey('cc_CC|frontend', $this->regionWords(), '最冷未 pin 区承担驱逐');

        $fiber->resume();
        $this->invoke('enforceRegionResidency');
        self::assertLessThanOrEqual(6, \count($this->regionWords()));
        self::assertSame(0, $this->pinRefcount('aa_AA'));
        self::assertSame(0, $this->pinRefcount('bb_BB'));
    }

    public function testPinnedFibersDeferRegionEvictionUntilAllRequestsEnd(): void
    {
        $locales = ['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE', 'ff_FF'];
        foreach ($locales as $locale) {
            $this->seedRegion($locale . '|frontend', 50);
        }
        $fibers = [
            $this->startRequestFiber(['aa_AA|frontend', 'bb_BB|frontend']),
            $this->startRequestFiber(['cc_CC|frontend', 'dd_DD|frontend']),
            $this->startRequestFiber(['ee_EE|frontend', 'ff_FF|frontend']),
        ];
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        foreach ($locales as $locale) {
            self::assertTrue(DictionaryCacheNamespace::isLocaleBucketPinned($locale));
        }

        // 第 7 区入袋：6 区全被 pin，执法无区可逐（本区受保护）→ 瞬时峰值实测 7 区。
        $this->loadRegionDirect('gg_GG|frontend', 50, 'gg_GG|frontend');
        self::assertSame(7, \count($this->regionWords()), '并发全 pin 期间实测瞬时峰值 = 7 区（预算 6）');

        // 逐个请求收尾：只归还自己的 pin，已归还的最冷区立即被逐。
        $fibers[0]->resume();
        $this->invoke('enforceRegionResidency');
        self::assertSame(6, \count($this->regionWords()));
        self::assertArrayNotHasKey('aa_AA|frontend', $this->regionWords(), '最冷且已归还的区被逐出');
        self::assertArrayHasKey('bb_BB|frontend', $this->regionWords());

        $fibers[1]->resume();
        $fibers[2]->resume();
        $this->invoke('enforceRegionResidency');

        self::assertLessThanOrEqual(6, \count($this->regionWords()), '全部 Fiber 结束后预算恢复执法');
        self::assertArrayHasKey('gg_GG|frontend', $this->regionWords(), '最新区驻留');
        foreach ($locales as $locale) {
            self::assertSame(0, $this->pinRefcount($locale), '全部 Fiber 结束后 pin 计数必须归零');
        }
    }

    public function testPinnedFibersDeferByteBudgetUntilAllRequestsEnd(): void
    {
        foreach (['aa_AA', 'bb_BB', 'cc_CC', 'dd_DD', 'ee_EE'] as $locale) {
            $this->seedRegion($locale . '|frontend', 60000);
        }
        $fibers = [
            $this->startRequestFiber(['aa_AA|frontend', 'bb_BB|frontend']),
            $this->startRequestFiber(['cc_CC|frontend', 'dd_DD|frontend']),
            $this->startRequestFiber(['ee_EE|frontend']),
        ];
        foreach ($fibers as $fiber) {
            $fiber->start();
        }

        $this->loadRegionDirect('ff_FF|frontend', 60000, 'ff_FF|frontend');
        $peakBytes = \array_sum((array)$this->prop('regionBytes')->getValue());
        self::assertGreaterThan(48 * 1024 * 1024, $peakBytes, 'pin 期间字节预算被暂时压住（实测峰值超预算）');
        self::assertSame(6, \count($this->regionWords()));

        foreach ($fibers as $fiber) {
            $fiber->resume();
        }
        $this->invoke('enforceRegionResidency');

        $bytes = (array)$this->prop('regionBytes')->getValue();
        self::assertLessThanOrEqual(48 * 1024 * 1024, \array_sum($bytes), '全部请求结束后字节预算恢复执法');
        self::assertArrayHasKey('ff_FF|frontend', $this->regionWords(), '最新区驻留');
        self::assertLessThanOrEqual(4, \count($this->regionWords()));
    }

    /** 模拟 lazyLoadRegion 的完整登记路径（不经过 DictionaryLoaderInterface）。 */
    private function loadRegionDirect(string $region, int $entries, ?string $protectedRegion = null): void
    {
        $words = [];
        for ($i = 0; $i < $entries; $i++) {
            $words['source_key_' . $i] = 'translated_value_' . $i;
        }
        $this->prop('regionWords')->setValue(null, \array_merge($this->regionWords(), [$region => $words]));
        $latched = $this->regionLatched();
        $latched[$region] = true;
        $this->prop('regionLoadAttempted')->setValue(null, $latched);
        $bytes = $this->prop('regionBytes')->getValue();
        $bytes[$region] = $entries * 192; // 估算器均值系数的近似
        $this->prop('regionBytes')->setValue(null, \is_array($bytes) ? $bytes : [$region => 0]);
        $this->invoke('touchRegionLru', $region);
        $this->invoke('enforceRegionResidency', $protectedRegion);
    }

    /** 轻量登记（不触发预算执法）。 */
    private function seedRegion(string $region, int $entries): void
    {
        $words = [];
        for ($i = 0; $i < $entries; $i++) {
            $words['k' . $i] = 'v' . $i;
        }
        $this->prop('regionWords')->setValue(null, \array_merge($this->regionWords(), [$region => $words]));
        $latched = $this->regionLatched();
        $latched[$region] = true;
        $this->prop('regionLoadAttempted')->setValue(null, $latched);
        $bytes = $this->prop('regionBytes')->getValue();
        $bytes[$region] = $entries * 192;
        $this->prop('regionBytes')->setValue(null, \is_array($bytes) ? $bytes : [$region => 0]);
        $this->invoke('touchRegionLru', $region);
    }

    /**
     * 启动一个持有独立请求上下文的 Fiber：pin 给定区后挂起。
     * resume 时走真实请求收尾路径 RequestContext::cleanup()（归还 pin）并结束。
     *
     * @param list<string> $regions
     */
    private function startRequestFiber(array $regions): \Fiber
    {
        return new \Fiber(function () use ($regions): void {
            Context::enter(new Context());
            try {
                RequestContext::init();
                RequestContext::setId('pin-fiber-' . \uniqid('', true));
                $state = $this->invoke('requestState');
                foreach ($regions as $region) {
                    $this->invoke('pinRequestRegion', $state, $region);
                }
                \Fiber::suspend();
                RequestContext::cleanup();
            } finally {
                Context::leave();
            }
        });
    }

    private function pinRefcount(string $locale): int
    {
        $pins = (new ReflectionProperty(DictionaryCacheNamespace::class, 'localeBucketPins'))->getValue();

        return \is_array($pins) ? (int)($pins[LocaleFallbackChain::normalize($locale)] ?? 0) : 0;
    }

    private function fiberRequestState(\Fiber $fiber): ParserRequestState
    {
        $context = Context::getForFiber($fiber);
        self::assertInstanceOf(Context::class, $context);
        $storage = (array)$context->get('runtime.request_context.storage', []);
        $state = $storage['phrase.parser.request_state'] ?? null;
        self::assertInstanceOf(ParserRequestState::class, $state);

        return $state;
    }

    /** @return array<string, array> */
    private function regionWords(): array
    {
        $val = $this->prop('regionWords')->getValue();
        return \is_array($val) ? $val : [];
    }

    /** @return array<string, true> */
    private function regionLatched(): array
    {
        $val = $this->prop('regionLoadAttempted')->getValue();
        return \is_array($val) ? $val : [];
    }

    private function prop(string $name): ReflectionProperty
    {
        $prop = new ReflectionProperty(Parser::class, $name);
        return $prop;
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionMethod(Parser::class, $method);
        return $reflection->invoke(null, ...$args);
    }
}
