<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\I18n\Service\LocaleFpcPurgeStateStore;

/**
 * D-FW-C：locale FPC purge 去抖状态机契约。
 *
 * 核心语义（防回归）：
 * - 冷却窗外发布 → purged_now（立即冲刷语义），冷却窗内 → deferred；
 * - 两种裁决 pending 都置位——purged_now 的 purge 失败/进程死亡时 pending 残留，
 *   cron 静默期尾随冲刷兜底，失败永不丢；
 * - markPurged 只清「purge 启动时点之前」的 pending：purge 进行中到达的新发布
 *   保留 pending 下轮再冲（trailing edge 不丢）；
 * - 尾随冲刷需要「静默期满」且「冷却期满」双条件——战役突发全程最多一次 purge。
 */
final class LocaleFpcPurgeStateStoreTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'dfwc-state-') . '.json';
        @unlink($this->file);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    public function testFirstPublishOutsideCooldownDecidesPurgedNow(): void
    {
        $store = $this->store();
        $decision = $store->recordPublishAndDecide('de_DE', 1000, 300);
        self::assertSame('purged_now', $decision['action']);
        self::assertSame(0, $decision['cooldown_remaining']);
        // pending 置位：purge 失败时 cron 兜底。
        self::assertGreaterThan(0, $decision['pending_since']);
    }

    public function testSecondPublishInsideCooldownDefers(): void
    {
        $store = $this->store();
        $first = $store->recordPublishAndDecide('de_DE', 1000, 300);
        self::assertSame('purged_now', $first['action']);
        $store->markPurged('de_DE', 1000, 1005);

        $second = $store->recordPublishAndDecide('de_DE', 1100, 300);
        self::assertSame('deferred', $second['action']);
        self::assertSame(200, $second['cooldown_remaining']);
    }

    public function testCampaignBurstNeverExceedsOnePurgePerCooldown(): void
    {
        $store = $this->store();
        // 战役形状：冷却窗外首批立即冲刷，之后 20 批连续发布全部 defer。
        $first = $store->recordPublishAndDecide('ko_KR', 1000, 300);
        self::assertSame('purged_now', $first['action']);
        $store->markPurged('ko_KR', 1000, 1002);
        for ($i = 1; $i <= 20; $i++) {
            $decision = $store->recordPublishAndDecide('ko_KR', 1000 + $i * 10, 300);
            self::assertSame('deferred', $decision['action'], '战役第 ' . $i . ' 批必须 defer');
        }
        // 静默未满：不可冲刷。
        self::assertSame([], $store->claimFlushable(1100 + 299, 300));
        // 静默期满（末次 publish 1200，1300 起冷却过半但未满）：1501 仍静默不足。
        self::assertSame([], $store->claimFlushable(1499, 300));
        // 1500 = 1200 + 300：静默恰好期满，且距末次 purge(1000) ≥ 300 → 可冲刷。
        $flushable = $store->claimFlushable(1500, 300);
        self::assertCount(1, $flushable);
        self::assertSame('ko_KR', $flushable[0]['locale']);
    }

    public function testFlushRespectsCooldownSinceLastPurge(): void
    {
        $store = $this->store();
        $store->recordPublishAndDecide('ru_RU', 1000, 300);
        $store->markPurged('ru_RU', 1000, 1001);
        $store->recordPublishAndDecide('ru_RU', 1050, 300);
        // 静默期已过（1050+300=1350）但距末次 purge 不足 300（1000+300=1300）：
        // 1350 时两条件都满足（1350-1050=300 ✓，1350-1000=350 ✓）——用 1299 证冷却未满。
        self::assertSame([], $store->claimFlushable(1299, 300));
        self::assertCount(1, $store->claimFlushable(1350, 300));
    }

    public function testPendingSurvivesWhenPurgeNeverCompletes(): void
    {
        $store = $this->store();
        // purged_now 但调用方 purge 失败/死亡：markPurged 永不调用。
        $store->recordPublishAndDecide('th_TH', 1000, 300);
        $state = $store->snapshot();
        self::assertGreaterThan(0, (int)($state['locales']['th_TH']['pending_since'] ?? 0));
        // 静默期满后 cron 仍能兜底（末次 publish 1000，last_purge 0 → 双条件过）。
        $flushable = $store->claimFlushable(1301, 300);
        self::assertCount(1, $flushable);
        self::assertSame('th_TH', $flushable[0]['locale']);
    }

    public function testMarkPurgedKeepsPendingForPublishesArrivingMidPurge(): void
    {
        $store = $this->store();
        $store->recordPublishAndDecide('vi_VN', 1000, 300);
        // purge 启动于 1001，期间 1002 到达新发布，收尾于 1005：
        // pending 必须保留（1002 的内容未被这次 purge 覆盖）。
        $store->recordPublishAndDecide('vi_VN', 1002, 300);
        $store->markPurged('vi_VN', 1001, 1005);
        $state = $store->snapshot();
        self::assertGreaterThan(0, (int)($state['locales']['vi_VN']['pending_since'] ?? 0),
            'purge 进行中到达的发布必须保留 pending 下轮再冲');
        // 静默期满后仍冲出。
        self::assertCount(1, $store->claimFlushable(1302, 300));
    }

    public function testMarkPurgedClearsPendingWhenNoMidPurgePublish(): void
    {
        $store = $this->store();
        $store->recordPublishAndDecide('ja_JP', 1000, 300);
        $store->markPurged('ja_JP', 1001, 1005);
        $state = $store->snapshot();
        self::assertSame(0, (int)($state['locales']['ja_JP']['pending_since'] ?? 0));
        self::assertSame(1001, (int)$state['locales']['ja_JP']['last_purge_at']);
    }

    public function testLocalesAreIndependent(): void
    {
        $store = $this->store();
        $store->recordPublishAndDecide('de_DE', 1000, 300);
        $store->markPurged('de_DE', 1000, 1001);
        $fr = $store->recordPublishAndDecide('fr_FR', 1010, 300);
        // fr_FR 首次发布不受 de_DE 冷却影响。
        self::assertSame('purged_now', $fr['action']);
    }

    public function testNormalizeLocaleRejectsNonLocaleShapes(): void
    {
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale(''));
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale('default'));
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale('de'));
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale('../etc'));
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale('de_DE/../../x'));
        self::assertSame('de_DE', LocaleFpcPurgeStateStore::normalizeLocale('de-DE'));
        self::assertSame('zh_Hans_CN', LocaleFpcPurgeStateStore::normalizeLocale('zh_Hans_CN'));
    }

    public function testCorruptedStateFileRecoversEmpty(): void
    {
        file_put_contents($this->file, '{broken json');
        $store = $this->store();
        self::assertSame([], $store->snapshot()['locales']);
        // 写入仍可用。
        $decision = $store->recordPublishAndDecide('de_DE', 1000, 300);
        self::assertSame('purged_now', $decision['action']);
    }

    private function store(): LocaleFpcPurgeStateStore
    {
        return new LocaleFpcPurgeStateStore($this->file);
    }
}
