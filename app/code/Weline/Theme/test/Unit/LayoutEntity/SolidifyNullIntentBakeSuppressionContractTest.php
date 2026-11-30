<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Manager\ObjectManager;
use Weline\SystemConfig\Api\Scope\ScopeHierarchyInterface;
use Weline\Theme\Api\Layout\LayoutIdentity;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Service\LayoutEntity\SolidifiedControllerTemplateResolver;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifySerialKey;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyStampStore;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemeScopeVersionService;

/**
 * P1-B null-intent inline bake 抑制契约（2026-12-01，pm 终裁 GO 四枚硬要求）。
 *
 * 缺陷（证据件 dev/team/hanfu-redesign/evidence/p1b-bake-readjudication-20261201.md）：
 * D1-A 的 null-intent outcome 抑制只在闸门 queue 侧生效（needsJob 正确排除），
 * resolver 的 11-04 fail-open inline bake 无 stamp 感知——null-intent 槽位产物
 * 数学上永远缺失（bake 恒零产出），每次冷渲染全额重付 bake（生产实测 21-42s/次，
 * 组合键变体永动机循环）。修复：resolver bake 进场前读 stamp，fresh null-intent
 * （outcome 合法 + fp 匹配 + V/R 未推进）即 skip-bake 直接 fail-open。
 *
 * pm 四枚契约钉：
 *  a) fresh null-intent stamp → skip-bake 且 fail-open 行为不变；
 *  b) fp 失配 / V/R 推进 → bake 正常执行（意图演进逃逸通道不被误抑制）；
 *  c) legacy 无 outcome stamp → 保守路径不变（不抑制）；
 *  d) intent-bearing 槽位 artifact missing → inline bake 摊销通道原样保留。
 */
final class SolidifyNullIntentBakeSuppressionContractTest extends TestCase
{
    private const FP = 'p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0p1b0';
    private const LAYOUT_TYPE = 'category';
    private const STAMP_LAYOUT_TYPE = 'p1bstampslot';
    private const THEME_ID = 392;
    private const VERSION_ID = 77;
    private const REVISION = 4;

    private static string $resolverSource = '';

    /** @var array<string, mixed> */
    private array $previousInstances = [];

    /** @var object&\stdClass coordinator double with call counter */
    private object $coordinator;

    public static function setUpBeforeClass(): void
    {
        self::$resolverSource = (string)\file_get_contents(
            (new \ReflectionClass(SolidifiedControllerTemplateResolver::class))->getFileName() ?: ''
        );
    }

    protected function setUp(): void
    {
        $this->purgeStamp(self::STAMP_LAYOUT_TYPE);
        $this->coordinator = new class {
            public int $calls = 0;

            public function solidifyPublishedScopeVersion(mixed $context): array
            {
                ++$this->calls;

                return ['ok' => false, 'reason' => 'test_bake_channel_probe'];
            }
        };
        $this->replaceInstance(ThemeLayoutEntityBakeCoordinator::class, $this->coordinator);
        // bakeContext 依赖面 doubles—— bake 尝试的证明需要 bakeContext 构建成功，
        // 否则「未达 coordinator」与「被抑制」不可区分。
        $this->replaceInstance(ThemeContextService::class, new class {
            public function resolveTheme(string $area, mixed $v = null, bool $b = false): object
            {
                return new class {
                    public function getId(): int
                    {
                        return 392;
                    }
                };
            }
        });
        $scopes = $this->createMock(ScopeHierarchyInterface::class);
        $scopes->method('contextFromIdentity')->willReturnCallback(
            static fn(\Weline\Framework\Runtime\ScopeIdentity $identity): \Weline\SystemConfig\Api\Scope\ScopeContext => new \Weline\SystemConfig\Api\Scope\ScopeContext($identity, 'default.default.default', 'normal', ['default.default.default'])
        );
        $this->replaceInstance(ScopeHierarchyInterface::class, $scopes);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousInstances as $class => $previous) {
            if ($previous === null) {
                ObjectManager::removeInstance($class);
            } else {
                ObjectManager::setInstance($class, $previous);
            }
        }
        $this->previousInstances = [];
        $this->purgeStamp(self::STAMP_LAYOUT_TYPE);
    }

    // ---------- pm 契约 a：fresh null-intent → skip-bake + fail-open ----------

    public function testFreshNullIntentStampSkipsBakeAndFailsOpen(): void
    {
        $this->writeStamp(self::STAMP_LAYOUT_TYPE, ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT, self::FP, self::VERSION_ID, self::REVISION);
        $this->installGateFp(self::FP);

        $result = $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertFalse($result, 'skip-bake 必须 fail-open 返回 false——调用方落源模板路径，行为与 bake 零产出时数学等价');
        self::assertSame(0, $this->coordinator->calls, 'fresh null-intent stamp 在案时 coordinator 不得被触达——这是税的根除点');
    }

    // ---------- pm 契约 b：fp 失配 / V/R 推进 → bake 正常执行 ----------

    public function testFingerprintMismatchDoesNotSuppress(): void
    {
        // fp 失配=注入声明演进——null-intent 证词过期，必须重烘重分类。
        $this->writeStamp(self::STAMP_LAYOUT_TYPE, ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT, \str_repeat('e', 64), self::VERSION_ID, self::REVISION);
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, 'fp 失配不得抑制——注入声明变化的槽位必须重烘');
    }

    public function testVersionAdvanceDoesNotSuppress(): void
    {
        // V 推进：stamp 证词按旧版本作出，逃逸通道必须放行（pm 契约 b 的 V 分支）。
        $this->writeStamp(self::STAMP_LAYOUT_TYPE, ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT, self::FP, self::VERSION_ID - 1, self::REVISION);
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, 'V 推进不得抑制——baked_version_id 过期即证词失效');
    }

    public function testRevisionAdvanceDoesNotSuppress(): void
    {
        // R 推进同理（pm 契约 b 的 R 分支）。
        $this->writeStamp(self::STAMP_LAYOUT_TYPE, ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT, self::FP, self::VERSION_ID, self::REVISION - 1);
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, 'R 推进不得抑制——内容编辑后必须重烘重分类');
    }

    // ---------- pm 契约 c：legacy 无 outcome stamp → 保守不抑制 ----------

    public function testLegacyStampWithoutOutcomeDoesNotSuppress(): void
    {
        // 与 D1-A 闸门同规：无 outcome 字段的存量 stamp 按 baked 保守解读。
        // 此处若误抑制，intent-bearing 槽位产出丢失后将永远失去自愈重烘。
        $this->writeLegacyStamp(self::STAMP_LAYOUT_TYPE, self::FP);
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, 'legacy stamp 不得获得抑制资格——与闸门 D1-A 同规');
    }

    public function testOutcomeBakedStampDoesNotSuppress(): void
    {
        // baked+缺失=产出丢失（purge/rotation/未写出）——摊销通道必须重烘恢复。
        $this->writeStamp(self::STAMP_LAYOUT_TYPE, ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED, self::FP, self::VERSION_ID, self::REVISION);
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, 'baked outcome 是产出丢失证词而非缺失合法性——抑制即固化层静默死亡');
    }

    // ---------- pm 契约 d：无 stamp（intent-bearing 常态）→ bake 通道原样 ----------

    public function testMissingStampDoesNotSuppress(): void
    {
        // 无 stamp=从未 bake 过的 intent-bearing 槽位——11-04 摊销型 fail-open
        // 设计原样保留，这是本修复绝不允许触碰的通道。
        $this->installGateFp(self::FP);

        $this->invokeSolidifyMissingArtifact(self::STAMP_LAYOUT_TYPE, self::VERSION_ID, self::REVISION);

        self::assertSame(1, $this->coordinator->calls, '无 stamp 必须走 bake——11-04 摊销通道原样保留');
    }

    // ---------- 纯函数面：verdict 矩阵直接锚定 ----------

    public function testVerdictMatrix(): void
    {
        $fp = self::FP;
        $nullIntentPayload = [
            'injection_fingerprint' => $fp,
            'bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT,
            'output_path' => '',
            'baked_version_id' => 77,
            'baked_content_revision' => 4,
        ];
        self::assertTrue(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict($nullIntentPayload, $fp, 77, 4),
            '三要件齐全=抑制'
        );
        self::assertFalse(SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict(null, $fp, 77, 4), '无 stamp 不抑制');
        self::assertFalse(SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict([], $fp, 77, 4), '空 payload 不抑制');
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict($nullIntentPayload, \str_repeat('e', 64), 77, 4),
            'fp 失配不抑制'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict($nullIntentPayload, '', 77, 4),
            'expected fp 读取失败（空串）不抑制——证据缺席恒保守'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict($nullIntentPayload, $fp, 78, 4),
            'V 推进不抑制'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict($nullIntentPayload, $fp, 77, 5),
            'R 推进不抑制'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict(
                ['injection_fingerprint' => $fp, 'serial_key' => 'x', 'written_at' => '2026-01-01'],
                $fp,
                77,
                4
            ),
            'legacy 无 outcome 不抑制'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict(
                \array_merge($nullIntentPayload, ['bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_BAKED]),
                $fp,
                77,
                4
            ),
            'baked outcome 不抑制'
        );
        self::assertFalse(
            SolidifiedControllerTemplateResolver::nullIntentSuppressionVerdict(
                \array_merge($nullIntentPayload, ['bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_SKIPPED_IDENTICAL]),
                $fp,
                77,
                4
            ),
            'skipped_identical 不抑制'
        );
    }

    // ---------- 形态钉：抑制位置与通道保留 ----------

    public function testSuppressionCheckPrecedesBakeAttempt(): void
    {
        // 抑制必须在 bake 调用之前——否则「skip」仍付 bake 成本，时序回归
        // （先 bake 后判）等于没修。锚点用统一入口调用本身（preview 分支的
        // candidateForIdentity 在文件更前，不能锚 getInstance 字样）。
        $suppressPos = \strpos(self::$resolverSource, 'nullIntentStampSuppressesBake($layoutType, $layoutIdentity, $identity)');
        $bakePos = \strpos(self::$resolverSource, 'solidifyPublishedScopeVersion($this->bakeContext');
        self::assertNotFalse($suppressPos, '抑制检查必须存在于 solidifyMissingArtifact 链上');
        self::assertNotFalse($bakePos, '11-04 bake 通道必须保留（pm 契约 d）');
        self::assertLessThan($bakePos, $suppressPos, '抑制必须先于 bake 尝试——顺序颠倒=税照缴');
    }

    public function testBakeChannelPreservedUnmodified(): void
    {
        // pm 契约 d 形态钉：solidifyPublishedScopeVersion 统一入口不得被拆除
        // 或旁路——intent-bearing 槽位的摊销型 fail-open 是 11-04 设计内行为。
        self::assertStringContainsString(
            'solidifyPublishedScopeVersion($this->bakeContext($layoutType, $layoutIdentity))',
            self::$resolverSource,
            'inline bake 统一入口必须原样保留——本修复只加抑制早退，不动 bake 本体'
        );
        self::assertStringContainsString(
            'payloadIsNullIntent',
            self::$resolverSource,
            '抑制判定必须经 outcome 语义层——回到 fp 裸匹配=D1 缺陷在 resolver 层换皮复活'
        );
        self::assertStringContainsString(
            'baked_version_id',
            self::$resolverSource,
            '抑制必须钉 V/R  freshness——无 V/R 比对的抑制=内容演进逃逸通道封闭'
        );
    }

    // ---------- 线束 ----------

    /**
     * 经反射调用私有 solidifyMissingArtifact——行为钉必须锚真实代码路径，
     * 不是 verdict 纯函数的复述。
     */
    private function invokeSolidifyMissingArtifact(string $layoutType, int $versionId, int $revision): bool
    {
        $scopes = $this->createMock(ScopeHierarchyInterface::class);
        $resolver = new SolidifiedControllerTemplateResolver(
            new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-p1b-test/'),
            (new \ReflectionClass(ThemeScopeVersionService::class))->newInstanceWithoutConstructor(),
            $scopes,
        );
        $identity = new ThemeVersionIdentity(
            self::THEME_ID,
            'default.default.default',
            'normal',
            'frontend',
            $versionId,
            'formal',
            $revision,
        );
        $layoutIdentity = new LayoutIdentity('default', 'default.default.default', 'global', 0);
        $method = new \ReflectionMethod($resolver, 'solidifyMissingArtifact');
        $method->setAccessible(true);

        return (bool)$method->invoke($resolver, $layoutType, $layoutIdentity, $identity);
    }

    private function writeStamp(string $layoutType, string $outcome, string $fp, int $versionId, int $revision): void
    {
        $paths = new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-p1b-test/');
        $stamps = new ThemeLayoutEntitySolidifyStampStore($paths);
        // resolver 侧的 stamp store 同实例接线——读写物理路径一致性与测试路径根无关。
        $this->replaceInstance(ThemeLayoutEntitySolidifyStampStore::class, $stamps);
        $stamps->write($this->makeKey($layoutType), $fp, [
            'bake_outcome' => $outcome,
            'output_path' => '',
            'baked_version_id' => $versionId,
            'baked_content_revision' => $revision,
        ]);
    }

    private function writeLegacyStamp(string $layoutType, string $fp): void
    {
        // legacy 形态：裸 fp+serial，无 outcome/V/R 字段（绕过 write() 的默认补全）。
        $paths = new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-p1b-test/');
        $stamps = new ThemeLayoutEntitySolidifyStampStore($paths);
        $this->replaceInstance(ThemeLayoutEntitySolidifyStampStore::class, $stamps);
        $key = $this->makeKey($layoutType);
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
    }

    private function installGateFp(string $fp): void
    {
        $this->replaceInstance(ThemeLayoutEntityRequestSolidifyGate::class, new class($fp) {
            public function __construct(private readonly string $fp)
            {
            }

            public function expectedInjectionFingerprint(): string
            {
                return $this->fp;
            }
        });
    }

    private function makeKey(string $layoutType): ThemeLayoutEntitySolidifySerialKey
    {
        return ThemeLayoutEntitySolidifySerialKey::fromParts(
            self::THEME_ID,
            'frontend',
            'default.default.default',
            'normal',
            $layoutType,
            'default',
            self::VERSION_ID,
            self::REVISION,
        );
    }

    private function purgeStamp(string $layoutType): void
    {
        $paths = new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-p1b-test/');
        $key = $this->makeKey($layoutType);
        $file = \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-stamps/' . $key->slotHash() . '.json';
        if (\is_file($file)) {
            @\unlink($file);
        }
    }

    /**
     * @param class-string $class
     */
    private function replaceInstance(string $class, object $instance): void
    {
        if (!\array_key_exists($class, $this->previousInstances)) {
            $this->previousInstances[$class] = ObjectManager::_getInstance($class);
        }
        ObjectManager::setInstance($class, $instance);
    }
}
