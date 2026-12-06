<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Observer\SetupUpgradeAfterPurgeLayoutEntities;

/**
 * D-FW-28 批二三态硬门：defer 闸逐主题语义。
 *
 * 裁决约束（evidence/dfw28-adjudication-20261206.md）：
 * 「全新安装/有指针站/混合站三态测试必须覆盖——尤其『空站首次 s:up 后有产物可用』
 * 语义不可退化」。
 *
 * 被测面：decideDeferPlan 纯函数（判定矩阵）+ 接线契约（source assertion：
 * 候选集构造必须过滤未绑定主题、in-place 必须走 theme_ids 过滤、
 * purge 必须随过滤子集收口——防 defer 主题产物在维护窗内被清）。
 */
final class SetupUpgradeDeferGateThreeStateTest extends TestCase
{
    /**
     * 态一：全新安装/空站——主题已绑定但无指针无已发布版本 → 就地固化。
     * 「空站首次 s:up 后有产物可用」语义不可退化。
     */
    public function testFreshInstallSolidifiesInPlace(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            1 => ['bound' => true, 'has_pointer' => false, 'has_published' => false],
        ]);

        self::assertSame([1], $plan['in_place'], 'fresh-install bound theme must solidify in place');
        self::assertSame([], $plan['dirty']);
        self::assertSame([], $plan['skipped']);
    }

    /**
     * 态一变体（回落语义锚）：空站无任何绑定时，注册默认主题就是店面回落
     * 服务面——绝不能被 skip，否则首次安装无产物可用。
     */
    public function testFreshInstallUnboundRegisteredDefaultStillSolidifies(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            // 空站：无绑定行，唯一候选是注册默认（回落服务面）
            1 => ['bound' => false, 'registered_default' => true, 'has_pointer' => false, 'has_published' => false],
        ]);

        self::assertSame([1], $plan['in_place'], 'registered default IS the serving surface on a fresh install');
        self::assertSame([], $plan['skipped']);
    }

    /**
     * 态二：有指针站——写脏标记交 theme:update，绝不在维护窗内烧字节。
     */
    public function testPointeredSiteDefersToDirtyMark(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            2 => ['bound' => true, 'has_pointer' => true, 'has_published' => true],
        ]);

        self::assertSame([2], $plan['dirty']);
        self::assertSame([], $plan['in_place']);
    }

    /**
     * 态三（定罪核心）：混合站——绑定有指针主题 + 仅注册默认未绑定主题。
     * 原 all-or-nothing 下 Default 一票否决使 defer 结构性永假；
     * 逐主题语义下默认主题 skip、绑定主题 dirty，任何组合都不回落全量就地。
     */
    public function testMixedSiteDefersBoundAndSkipsUnboundDefault(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            // hanfu：绑定+有指针（生产实证 w_theme_update_pointer 唯一行）
            2 => ['bound' => true, 'registered_default' => false, 'has_pointer' => true, 'has_published' => true],
            // Default：成熟站中仅注册默认未绑定（永无指针——原毒化源）
            1 => ['bound' => false, 'registered_default' => true, 'has_pointer' => false, 'has_published' => false],
        ]);

        self::assertSame([2], $plan['dirty'], 'bound pointered theme must defer');
        self::assertSame([], $plan['in_place'], 'unbound default must never force in-place solidify');
        self::assertSame([1], $plan['skipped'], 'unbound registered default must be skipped entirely');
    }

    /**
     * 无指针但有已发布版本：生产重编译异步化——脏标记不烧窗。
     * （裁决「生产模式 s:up 重编译一律异步化」+懒编译兜底语义。）
     */
    public function testPointerlessWithPublishedVersionsDefers(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            3 => ['bound' => true, 'has_pointer' => false, 'has_published' => true],
        ]);

        self::assertSame([3], $plan['dirty']);
        self::assertSame([], $plan['in_place']);
    }

    /**
     * 混合态全谱：三种命运同集互不干扰（原 all-or-nothing 的反例锚）。
     */
    public function testMixedFatesArePerThemeNotAllOrNothing(): void
    {
        $plan = SetupUpgradeAfterPurgeLayoutEntities::decideDeferPlan([
            1 => ['bound' => false, 'registered_default' => true, 'has_pointer' => false, 'has_published' => false], // 成熟站注册默认→skip
            2 => ['bound' => true, 'has_pointer' => true, 'has_published' => true],   // 指针→dirty
            3 => ['bound' => true, 'has_pointer' => false, 'has_published' => true],  // 有产物→dirty
            4 => ['bound' => true, 'has_pointer' => false, 'has_published' => false], // 新装→in_place
        ]);

        self::assertSame([2, 3], $plan['dirty']);
        self::assertSame([4], $plan['in_place'], 'only the truly-fresh theme solidifies in place');
        self::assertSame([1], $plan['skipped']);
    }

    /**
     * 接线契约一：候选集构造必须区分绑定/未绑定（boundIds 过滤），
     * 未绑定主题不得进入 dirty/in-place 任何通道。
     */
    public function testObserverWiringFiltersUnboundCandidates(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Observer/SetupUpgradeAfterPurgeLayoutEntities.php'
        );

        self::assertStringContainsString('frontendBoundThemeIds', $src);
        self::assertStringContainsString('backendApplicationThemeId', $src);
        self::assertStringContainsString('decideDeferPlan', $src);
        // all-or-nothing 反模式不得回潮：任一主题无指针即全体就地固化的早退分支。
        self::assertStringNotContainsString('!ThemeUpdateBatchService::hasPointerForTheme($themeId)) {
                $this->solidifyService->runOnce($reason);', $src);
    }

    /**
     * 接线契约二：就地固化必须走 theme_ids 过滤（只烧首次安装子集），
     * 且 purge 必须随过滤子集收口——defer 主题的 legacy 产物树是
     * theme:update 收敛前的在线服务面，绝不可在维护窗内清掉。
     */
    public function testInPlaceSolidifyIsFilteredAndPurgeIsScoped(): void
    {
        $observer = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Observer/SetupUpgradeAfterPurgeLayoutEntities.php'
        );
        $service = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Service/LayoutEntity/ThemeLayoutEntityUpgradeSolidifyService.php'
        );

        self::assertStringContainsString("['theme_ids' => \$plan['in_place']]", $observer);
        self::assertStringContainsString('onlyThemeIds', $service);
        self::assertStringContainsString('filterThemeIds', $service);
        // purge 在过滤场景下必须逐主题循环而非全量（null = 全主题是反模式）。
        self::assertMatchesRegularExpression(
            '/foreach \(\$filterThemeIds as \$filterThemeId\)[\s\S]*?purgeLegacyDerivedTrees\(\$filterThemeId\)/',
            $service,
            'filtered purge must scope per-theme'
        );
    }

    /**
     * 接线契约三：dev 环境永不走 defer（开发期要即时反馈），
     * setup.layout_solidify=never 永不固化。
     */
    public function testDevAndNeverModesBypassDefer(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Observer/SetupUpgradeAfterPurgeLayoutEntities.php'
        );

        self::assertStringContainsString("getConfig('setup.layout_solidify', 'auto') === 'never'", $src);
        self::assertStringContainsString("Env::system('deploy') ?? '') === 'dev'", $src);
    }

    /**
     * ctx TTL 清扫契约：预览产物根排除出构建哈希 + TTL 清扫者存在。
     * （缺陷B 复核发现：__preview 曾随预览用量漂移 build id——内容寻址的腐蚀面。）
     */
    public function testPreviewContextsExcludedFromBuildAndSwept(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 4) . '/Framework/Deploy/StaticBuildPublisher.php'
        );

        self::assertStringContainsString("if (\$name === '__preview'", $src, 'preview root must be excluded from build hash/copy');
        self::assertStringContainsString('sweepStalePreviewContexts', $src);
        self::assertStringContainsString("glob(\$previewRoot . '/ctx_*'", $src);
    }
}
