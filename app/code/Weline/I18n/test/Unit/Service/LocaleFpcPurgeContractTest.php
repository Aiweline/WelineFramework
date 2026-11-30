<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Event\Changed\InvalidationEffect;
use Weline\Framework\Event\ResourceChange\ResourceChange;
use Weline\I18n\Extends\Module\Weline_Framework\Changed\Capability\LocaleFpcPurgeCapability;
use Weline\I18n\Extends\Module\Weline_Framework\Changed\Type\I18nPackChangedType;
use Weline\I18n\Service\LocaleFpcPurgeStateStore;

/**
 * D-FW-C：I18nPackChangedType recipe + LocaleFpcPurgeCapability 联动契约。
 *
 * 钉死的行为面：
 * 1. recipe 只在「可见译文变化」的 action 发 purge_fpc_locale（publish/import/
 *    clear-locale），collect/clear-all/ai-export-modules 永不发（防误伤回归）；
 * 2. 每个 recipe 必含 sync bump_namespaces——注册 ChangedType 后 orphan 路径的
 *    命名空间失效语义必须逐字节保留（否则 PHP 缓存层失效率倒退）；
 * 3. capability 冷却窗外立即 purge、窗内 defer 不 purge、尾随冲刷只冲静默期满者；
 * 4. 非法 locale（default/空/路径穿越）绝不触发任何 purge。
 */
final class LocaleFpcPurgeContractTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'dfwc-cap-') . '.json';
        @unlink($this->file);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    public function testRecipeEmitsLocalePurgeOnlyForVisibleTranslationActions(): void
    {
        $type = new I18nPackChangedType();
        foreach (['dictionary-file-publish', 'dictionary-import', 'dictionary-clear-locale'] as $action) {
            $effects = $type->recipe($this->change($action, 'de_DE'));
            $purge = $this->localeEffects($effects);
            self::assertCount(1, $purge, $action . ' 必须发 purge_fpc_locale');
            self::assertSame('de_DE', $purge[0]->payload['locale']);
            self::assertSame(InvalidationEffect::PHASE_AFTER_COMMIT, $purge[0]->phase,
                'purge 必须在 after_commit 相——事务内执行会在回滚时误清');
        }
    }

    public function testRecipeNeverPurgesForNonVisibleActions(): void
    {
        $type = new I18nPackChangedType();
        foreach (['dictionary-collect', 'dictionary-clear-all', 'ai-export-modules', ''] as $action) {
            $effects = $type->recipe($this->change($action, 'de_DE'));
            self::assertSame([], $this->localeEffects($effects), $action . ' 不得发 purge_fpc_locale');
        }
    }

    public function testEveryRecipeKeepsSyncNamespaceBump(): void
    {
        $type = new I18nPackChangedType();
        foreach (['dictionary-file-publish', 'dictionary-collect', 'dictionary-clear-all'] as $action) {
            $effects = $type->recipe($this->change($action, 'de_DE'));
            $bumps = array_values(array_filter(
                $effects,
                static fn(InvalidationEffect $e): bool => $e->code === InvalidationEffect::CODE_BUMP_NAMESPACES,
            ));
            self::assertCount(1, $bumps, $action . ' 必须保留 sync bump_namespaces');
            self::assertSame(InvalidationEffect::PHASE_SYNC, $bumps[0]->phase);
        }
    }

    public function testRecipeSkipsPurgeForDefaultOrEmptyLocale(): void
    {
        $type = new I18nPackChangedType();
        self::assertSame([], $this->localeEffects($type->recipe($this->change('dictionary-file-publish', 'default'))));
        // 空 locale 在合法信封里不可达（resource.id 非空是 schema 硬约束），
        // 但 recipe 的防御分支仍静态钉住：capability 端 normalizeLocale('') = '' 双重兜底。
        self::assertSame('', LocaleFpcPurgeStateStore::normalizeLocale(''));
    }

    public function testEnrichIsEmptySoPublisherNamespacesPassThrough(): void
    {
        $type = new I18nPackChangedType();
        self::assertSame([], $type->enrich($this->change('dictionary-file-publish', 'de_DE')),
            'enrich 不得推导覆盖——发布方显式 impact.namespaces 是权威（or orphan 等价语义）');
    }

    public function testCapabilityPurgesImmediatelyOutsideCooldown(): void
    {
        $now = 1000;
        $purged = [];
        $capability = $this->capability($now, $purged);
        $result = $capability->executePurging('de_DE');
        self::assertSame('purged_now', $result['action']);
        self::assertSame(['de_DE'], $purged);
    }

    public function testCapabilityDefersInsideCooldownWithoutPurging(): void
    {
        $now = 1000;
        $purged = [];
        $capability = $this->capability($now, $purged);
        $capability->executePurging('de_DE');
        $purged = [];
        // 冷却窗内第二次发布（同一时钟序列推进不足 cooldown）。
        $now = 1100;
        $capability = $this->capability($now, $purged);
        $result = $capability->executePurging('de_DE');
        self::assertSame('deferred', $result['action']);
        self::assertSame([], $purged, '冷却窗内绝不执行 purge——战役批量场景的核心保护');
    }

    public function testFlushPendingOnlyFiresAfterSilence(): void
    {
        $now = 1000;
        $purged = [];
        $this->capability($now, $purged)->executePurging('de_DE');
        // 战役突发：cooldown 内又一批。
        $now = 1100;
        $this->capability($now, $purged)->executePurging('de_DE');
        // 静默未满（1100+300=1400 才满）。
        $purged = [];
        $now = 1399;
        self::assertSame([], $this->capability($now, $purged)->flushPending());
        self::assertSame([], $purged);
        // 静默期满 → 冲刷恰好一次。
        $now = 1400;
        $flushed = $this->capability($now, $purged)->flushPending();
        self::assertCount(1, $flushed);
        self::assertSame(['de_DE'], $purged);
        // 再次 flush：pending 已清，不重复。
        $purged = [];
        self::assertSame([], $this->capability($now, $purged)->flushPending());
        self::assertSame([], $purged);
    }

    public function testExecuteIgnoresInvalidLocaleAndWrongEffect(): void
    {
        $now = 1000;
        $purged = [];
        $capability = $this->capability($now, $purged);
        $change = $this->change('dictionary-file-publish', 'de_DE');
        foreach (['default', '', '../etc', 'de'] as $bad) {
            $capability->execute(new InvalidationEffect(
                InvalidationEffect::CODE_PURGE_FPC_LOCALE,
                InvalidationEffect::PHASE_AFTER_COMMIT,
                ['locale' => $bad],
            ), $change);
        }
        $capability->execute(new InvalidationEffect(
            InvalidationEffect::CODE_PURGE_FPC_ALL,
            InvalidationEffect::PHASE_AFTER_COMMIT,
            ['locale' => 'de_DE'],
        ), $change);
        self::assertSame([], $purged);
    }

    public function testPurgeFailureIsSwallowedWithPendingLeftForCron(): void
    {
        $now = 1000;
        $capability = new LocaleFpcPurgeCapability(
            new LocaleFpcPurgeStateStore($this->file),
            static fn(): int => $now,
            static function (): array {
                throw new \RuntimeException('disk explosion');
            },
        );
        $change = $this->change('dictionary-file-publish', 'de_DE');
        // execute 不抛（best-effort 语义）。
        $capability->execute(new InvalidationEffect(
            InvalidationEffect::CODE_PURGE_FPC_LOCALE,
            InvalidationEffect::PHASE_AFTER_COMMIT,
            ['locale' => 'de_DE'],
        ), $change);
        // 失败不留 last_purge——pending 残留等 cron 兜底。
        $state = (new LocaleFpcPurgeStateStore($this->file))->snapshot();
        self::assertGreaterThan(0, (int)($state['locales']['de_DE']['pending_since'] ?? 0));
        self::assertSame(0, (int)($state['locales']['de_DE']['last_purge_at'] ?? 0));
    }

    /**
     * @param list<string> $purged
     */
    private function capability(int &$now, array &$purged): LocaleFpcPurgeCapability
    {
        return new LocaleFpcPurgeCapability(
            new LocaleFpcPurgeStateStore($this->file),
            static function () use (&$now): int {
                return $now;
            },
            static function (string $locale) use (&$purged): array {
                $purged[] = $locale;
                return ['hosts' => 1, 'slots' => 1, 'trees' => 1, 'files' => 3, 'skipped_symlink_slots' => 1];
            },
        );
    }

    /** @return list<InvalidationEffect> */
    private function localeEffects(array $effects): array
    {
        return array_values(array_filter(
            $effects,
            static fn(InvalidationEffect $e): bool => $e->code === InvalidationEffect::CODE_PURGE_FPC_LOCALE,
        ));
    }

    private function change(string $action, string $locale): ResourceChange
    {
        return ResourceChange::fromArray([
            'schema_version' => 1,
            'event_id' => md5($action . '|' . $locale . '|test'),
            'event_name' => 'Weline_Framework::resource_changed',
            'occurred_at' => '2026-11-29T00:00:00.000000Z',
            'resource' => [
                'type' => 'i18n_pack',
                'id' => $locale,
                'revision' => 1,
                'action' => 'upsert',
            ],
            'website' => ['id' => 0, 'code' => 'default', 'previous_code' => null, 'site_id' => 0],
            'impact' => [
                'namespaces' => ['i18n'],
                'previous_namespaces' => [],
                'urls' => [],
                'previous_urls' => [],
            ],
            'changed_fields' => [],
            'before' => [],
            'after' => ['action' => $action, 'locale' => $locale],
            'origin' => [
                'area' => 'backend',
                'entry' => 'test',
                'request_id' => '',
                'instance' => '',
                'trigger_by' => ['type' => 'system', 'id' => null],
            ],
            'context' => [
                'website_id' => 0,
                'website_code' => 'default',
                'lang' => 'zh_Hans_CN',
                'currency' => 'CNY',
                'area' => 'backend',
                'timezone' => 'UTC',
                'user' => ['type' => 'system', 'id' => null],
            ],
        ]);
    }
}
