<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyJobStore;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyLeaseStore;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyQueue;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifySerialKey;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyStampStore;
use Weline\Theme\Service\ThemeScopeVersionService;
use Weline\Widget\Service\DefaultInjectionPlanRepository;

/**
 * D-FW-25-D1/D3 stamp outcome 语义契约（2026-12-01，pm W32 批准）。
 *
 * 缺陷（诊断件 dev/team/hanfu-redesign/evidence/dfw25-stamp-shield-diagnosis-20261130.md §五）：
 * 闸门 derived_missing 抑制旧语义把「以当前 fp 完成过 bake」当成「缺失合法」——
 * null-intent 缺失（合法）与产出丢失/从未写出/purge 抹除（不合法）在 stamp 上
 * 不可区分。受害链：intent-bearing 槽位 bake 成功 → 产出后缺失 → derivedMissing
 * 被 stampFresh 永久抑制 → 固化层静默丢失零告警，且半开复学永不进场（needsJob=false
 * 时熔断器不被咨询）。
 *
 * 修复钉：
 *  1. 抑制只能依据 stamp outcome=null_intent；
 *  2. 存量无 outcome 字段 stamp 按 baked 保守解读=不抑制（自愈迁移路径）；
 *  3. executeBake 单写 stamp（双写互覆在 outcome 进入 payload 后是实际 bug）；
 *  4. outcome 三态由 bake 前后字节比对+rematerialize 返回值确定。
 */
final class SolidifyStampOutcomeContractTest extends TestCase
{
    private static string $gateSource = '';
    private static string $queueSource = '';
    private static string $stampStoreSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$gateSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntityRequestSolidifyGate::class))->getFileName() ?: ''
        );
        self::$queueSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntitySolidifyQueue::class))->getFileName() ?: ''
        );
        self::$stampStoreSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntitySolidifyStampStore::class))->getFileName() ?: ''
        );
    }

    protected function setUp(): void
    {
        $this->purgeSlot('dfw25d1probe');
        \Weline\Framework\Runtime\RequestContext::remove(ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION);
    }

    protected function tearDown(): void
    {
        $this->purgeSlot('dfw25d1probe');
    }

    private function purgeSlot(string $layoutType): void
    {
        $paths = $this->makePaths();
        $key = $this->makeKey($layoutType);
        $hash = $key->slotHash();
        foreach ([
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-stamps/' . $hash . '.json',
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-jobs/' . $hash . '.json',
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-jobs/failed/' . $hash . '.json',
        ] as $file) {
            if (\is_file($file)) {
                @\unlink($file);
            }
        }
    }

    // ---------- 行为钉：payload 读写与 null-intent 判定 ----------

    public function testWriteReadPayloadRoundtripCarriesOutcomeAndMeta(): void
    {
        $stamps = new ThemeLayoutEntitySolidifyStampStore($this->makePaths());
        $key = $this->makeKey('dfw25d1probe');
        $fp = \str_repeat('b', 64);
        $stamps->write($key, $fp, [
            'bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT,
            'output_path' => '',
            'baked_version_id' => 16,
            'baked_content_revision' => 1,
        ]);
        $payload = $stamps->readPayload($key);
        self::assertIsArray($payload);
        self::assertSame($fp, (string)$payload['injection_fingerprint']);
        self::assertSame(ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT, (string)$payload['bake_outcome']);
        self::assertSame(16, (int)$payload['baked_version_id']);
        self::assertSame(1, (int)$payload['baked_content_revision']);
        // read() 热路径契约不变：只回 fp。
        self::assertSame($fp, $stamps->read($key));
    }

    public function testWriteWithoutMetaDefaultsOutcomeToBaked(): void
    {
        // 缺省 outcome 必须是 baked（保守）：任何「忘传 outcome」的写侧
        // 都不会意外获得抑制资格——抑制资格只能显式声明 null_intent。
        $stamps = new ThemeLayoutEntitySolidifyStampStore($this->makePaths());
        $key = $this->makeKey('dfw25d1probe');
        $stamps->write($key, \str_repeat('c', 64));
        $payload = $stamps->readPayload($key);
        self::assertIsArray($payload);
        self::assertSame(
            ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED,
            (string)$payload['bake_outcome'],
            '缺省 outcome 必须保守为 baked——沉默的 null_intent 默认=抑制资格后门'
        );
    }

    public function testPayloadIsNullIntentMatrix(): void
    {
        self::assertFalse(ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent(null), '无 stamp=不抑制');
        self::assertFalse(ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent([]), '空 payload=不抑制');
        self::assertFalse(
            ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent(['injection_fingerprint' => 'x']),
            '存量无 outcome 字段（legacy）必须按 baked 保守解读=不抑制——自愈迁移的支点'
        );
        self::assertFalse(ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent(
            ['bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED]
        ));
        self::assertFalse(ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent(
            ['bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_SKIPPED_IDENTICAL]
        ), 'skipped_identical=产出在场且新鲜，不是缺失合法的证据');
        self::assertTrue(ThemeLayoutEntitySolidifyStampStore::payloadIsNullIntent(
            ['bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT]
        ));
    }

    // ---------- 行为钉：闸门抑制矩阵（versionId=0 线束，derivedMissing 恒 true） ----------

    public function testGateSuppressesOnlyForNullIntentOutcome(): void
    {
        $decision = $this->evaluateWithStamp(ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT);
        self::assertFalse($decision['use_original_template'], 'null-intent 槽位不得 fallback original');
        self::assertSame('stamp_fresh_source_template', $decision['reason']);
        self::assertFalse($decision['enqueued'], 'null-intent 槽位不得重入队——否则每次成功 bake 后永远空转');
        self::assertTrue($decision['stamp_null_intent']);
    }

    public function testGateReenqueuesWhenOutcomeBakedButOutputMissing(): void
    {
        // D1 核心受害链修复钉：bake 产出过（baked）但产出缺失 → 必须重入队。
        $decision = $this->evaluateWithStamp(ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED);
        self::assertTrue($decision['use_original_template']);
        self::assertSame('derived_missing_fallback_original', $decision['reason']);
        self::assertTrue($decision['enqueued'], 'baked+缺失=产出丢失，抑制即固化层静默死亡');
        self::assertFalse($decision['stamp_null_intent']);
    }

    public function testGateReenqueuesWhenOutcomeSkippedIdenticalButOutputMissing(): void
    {
        // skipped_identical 语义是「产出在场且字节新鲜」——若产出随后丢失，
        // 该 stamp 同样不构成缺失合法性。
        $decision = $this->evaluateWithStamp(ThemeLayoutEntitySolidifyStampStore::OUTCOME_SKIPPED_IDENTICAL);
        self::assertTrue($decision['use_original_template']);
        self::assertSame('derived_missing_fallback_original', $decision['reason']);
        self::assertTrue($decision['enqueued']);
    }

    public function testGateReenqueuesForLegacyStampWithoutOutcome(): void
    {
        // 自愈迁移钉：存量 stamp 无 outcome 字段 → 保守不抑制 → 重入队一次
        // → bake 成功落真实 outcome → 系统收敛。这是 D1-A 部署后零运维动作
        // 迁移路径成立的根。
        $decision = $this->evaluateWithStamp(null);
        self::assertTrue($decision['use_original_template']);
        self::assertSame('derived_missing_fallback_original', $decision['reason']);
        self::assertTrue($decision['enqueued'], 'legacy stamp 不得获得抑制资格');
    }

    // ---------- 形态钉：写侧单写+outcome 判定逻辑 ----------

    public function testExecuteBakeWritesStampExactlyOnce(): void
    {
        // D3：双写互覆在 outcome 进入 payload 后是实际 bug（第二次写缺 outcome
        // 元数据会覆盖第一次的完整 payload——恰好把抑制语义打回 outcome-blind）。
        $executeBakePos = \strpos(self::$queueSource, 'private function executeBake(');
        self::assertNotFalse($executeBakePos);
        $body = \substr(self::$queueSource, $executeBakePos, 5200);
        \preg_match_all('/stamps->write\(/', $body, $matches);
        self::assertCount(
            1,
            $matches[0],
            'executeBake 内 stamp 必须单写——并列双写在 outcome 语义下互相覆盖即回归'
        );
        self::assertStringContainsString('bake_outcome', $body, 'stamp 写入必须携带 outcome');
        self::assertStringContainsString('output_path', $body);
    }

    public function testOutcomeDeterminationUsesRematerializeReturnAndByteComparison(): void
    {
        $executeBakePos = \strpos(self::$queueSource, 'private function executeBake(');
        self::assertNotFalse($executeBakePos);
        $body = \substr(self::$queueSource, $executeBakePos, 5200);
        // null-intent 判据必须是 rematerialize 返回 ''（设计性无产出），
        // 不是「文件不存在」——后者无法区分丢失与 null-intent，正是 D1 缺陷本体。
        self::assertMatchesRegularExpression(
            '/\$pagePath\s*=\s*\$this->bakeCoordinator->rematerializeVersionPageAt\(/',
            $body,
            'outcome 判定必须捕获 rematerialize 返回值'
        );
        self::assertMatchesRegularExpression(
            '/if\s*\(\s*\$pagePath\s*===\s*\'\'\s*\)/',
            $body,
            'null_intent 只能由返回空串判定——文件缺失推导=outcome-blind 换皮复活'
        );
        self::assertStringContainsString('OUTCOME_SKIPPED_IDENTICAL', $body);
        self::assertStringContainsString('OUTCOME_NULL_INTENT', $body);
        self::assertStringContainsString('OUTCOME_BAKED', $body);
    }

    public function testGateSuppressionPinsNullIntentNotStampFresh(): void
    {
        // 抑制支路形态钉：derivedMissing 的豁免条件必须引用 null-intent 判定，
        // 不得回到裸 stampFresh（fp 匹配）。
        self::assertMatchesRegularExpression(
            '/\(\$derivedMissing\s*&&\s*!\$stampNullIntent\)/',
            self::$gateSource,
            'needsJob 抑制支路必须钉 null-intent——回到 stampFresh=缺陷复活'
        );
        self::assertStringContainsString('payloadIsNullIntent', self::$gateSource);
        // 存量保守迁移语义必须在读侧注释层面钉住（防「顺手优化」把 legacy 当 null_intent）。
        self::assertStringContainsString('按 baked 保守解读', self::$gateSource);
    }

    // ---------- 线束 ----------

    /**
     * 以指定 outcome 写 stamp（fp 与闸门自算一致）后跑一次 gate evaluate。
     * versionId=0 线束：getPublished 不可用 → derivedMissing 恒 true、
     * criticalEmpty/originStale/filterBake 全部惰性 false——抑制矩阵纯净可判。
     *
     * @return array<string, mixed>
     */
    private function evaluateWithStamp(?string $outcome): array
    {
        $paths = $this->makePaths();
        $stamps = new ThemeLayoutEntitySolidifyStampStore($paths);
        $queue = $this->makeQueue($paths);
        $scopeVersions = (new \ReflectionClass(ThemeScopeVersionService::class))->newInstanceWithoutConstructor();
        $injectionPlans = (new \ReflectionClass(DefaultInjectionPlanRepository::class))->newInstanceWithoutConstructor();
        $gate = new ThemeLayoutEntityRequestSolidifyGate(
            $stamps,
            $queue,
            $paths,
            $scopeVersions,
            $injectionPlans,
        );
        $key = $this->makeKey('dfw25d1probe');
        $fp = $gate->expectedInjectionFingerprint();
        if ($outcome === null) {
            // legacy 形态：裸 fp+serial，无 outcome 字段（写文件绕过 write() 的默认补全）。
            $dir = \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-stamps';
            if (!\is_dir($dir)) {
                @\mkdir($dir, 0775, true);
            }
            \file_put_contents(
                $dir . '/' . $key->slotHash() . '.json',
                \json_encode([
                    'injection_fingerprint' => $fp,
                    'serial_key' => $key->toString(),
                    'written_at' => \gmdate('c'),
                ], JSON_UNESCAPED_SLASHES)
            );
        } else {
            $stamps->write($key, $fp, [
                'bake_outcome' => $outcome,
                'output_path' => '',
                'baked_version_id' => 3,
                'baked_content_revision' => 2,
            ]);
        }
        \Weline\Framework\Runtime\RequestContext::remove(ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION);

        return $gate->evaluate(
            $key->themeId,
            $key->area,
            $key->canonicalScope,
            $key->storeMode,
            $key->layoutType,
            $key->layoutOption,
        );
    }

    private function makeQueue(ThemeLayoutEntityPaths $paths): ThemeLayoutEntitySolidifyQueue
    {
        $bakeCoordinator = (new \ReflectionClass(
            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class
        ))->newInstanceWithoutConstructor();
        $scopeVersions = (new \ReflectionClass(ThemeScopeVersionService::class))->newInstanceWithoutConstructor();

        return new ThemeLayoutEntitySolidifyQueue(
            new ThemeLayoutEntitySolidifyLeaseStore($paths),
            new ThemeLayoutEntitySolidifyStampStore($paths),
            new ThemeLayoutEntitySolidifyJobStore($paths),
            $bakeCoordinator,
            $scopeVersions,
        );
    }

    private function makePaths(): ThemeLayoutEntityPaths
    {
        return new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-dfw25d1-test/');
    }

    private function makeKey(string $layoutType): ThemeLayoutEntitySolidifySerialKey
    {
        return ThemeLayoutEntitySolidifySerialKey::fromParts(
            7,
            'frontend',
            'dfw25d1.default.default',
            'normal',
            $layoutType,
            'dfw25d1opt',
            3,
            2,
        );
    }
}
