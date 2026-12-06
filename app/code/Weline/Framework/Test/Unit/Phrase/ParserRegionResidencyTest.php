<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\Phrase\Parser;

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

    /** 模拟 lazyLoadRegion 的完整登记路径（不经过 DictionaryLoaderInterface）。 */
    private function loadRegionDirect(string $region, int $entries): void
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
        $this->invoke('enforceRegionResidency');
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
