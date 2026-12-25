<?php

declare(strict_types=1);

namespace Weline\Theme\Observer;

use Weline\Framework\App\Env;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Model\ThemeScopeVersion;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityUpgradeSolidifyService;
use Weline\Theme\Service\ThemeApplicationUsageService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateRuntime;

/**
 * 只服务 setup:upgrade：首次安装时就地固化布局模板（§0 R5/R6）。
 *
 * setup:upgrade 后按**逐主题**语义处理（D-FW-28 批二修正，原为 all-or-nothing）：
 * - 主题有代次指针 → 只写脏标记，交给 `php bin/w theme:update` 代次重建，不动线上字节；
 * - 主题无指针但有已发布版本（产物在服务）→ 生产模式同样降级为脏标记+懒编译兜底
 *   （s:up 维护窗内只做过 schema/路由/配置这类必须一致性的工作，重编译类全部异步）；
 * - 主题无指针且无任何已发布版本（**首次安装/空站**）→ 就地固化，
 *   保「空站首次 s:up 后有产物可用」语义不可退化；
 * - 仅注册默认而未绑定店面的主题（框架内置 Default）→ 不固化不标脏：
 *   它不进代次机制（永远无指针），原 all-or-nothing 判定下它一票否决使 defer
 *   通道结构性永不生效——逐主题语义的核心修复点。
 *
 * setup.layout_solidify=never 不固化；dev 环境始终就地固化（全量，开发期要即时反馈）。
 * core:update 与 deploy:upgrade 不再触发主题布局固化（本观察者不挂这两个事件）。
 * 主题产物由 `php bin/w theme:update` 负责（ThemeUpgradeCutoverService →
 * ThemeLayoutEntityUpgradeSolidifyService::cutover），外加上面说的首次安装就地固化。
 * （原每分钟轮询的 theme_update_auto_publish cron 已删除：发布由 SSE 同步收敛，不需要轮询兜底。）
 *
 * @see app/code/Weline/Theme/doc/布局固化与默认注入.md §0 · §3.4
 */
final class SetupUpgradeAfterPurgeLayoutEntities implements ObserverInterface
{
    /** 本观察者只挂 setup:upgrade，reason 固定（原 deploy/core 分支已随事件解绑删除）。 */
    private const REASON = 'setup_upgrade_layout_entities_solidified';

    public function __construct(
        private readonly ThemeLayoutEntityUpgradeSolidifyService $solidifyService,
        private readonly ThemeApplicationUsageService $themeApplicationUsage,
    ) {
    }

    public function execute(Event &$event): void
    {
        if ($this->shouldDeferToThemeUpdate()) {
            $this->deferToThemeUpdate(self::REASON);

            return;
        }
        $this->solidifyService->runOnce(self::REASON);
    }

    /** @internal */
    public static function resetHasRunFlag(): void
    {
        ThemeLayoutEntityUpgradeSolidifyService::resetHasRunFlag();
    }

    private function shouldDeferToThemeUpdate(): bool
    {
        try {
            $env = Env::getInstance();
            if ((string)$env->getConfig('setup.layout_solidify', 'auto') === 'never') {
                return false;
            }
            if ((string)(Env::system('deploy') ?? '') === 'dev') {
                return false;
            }

            return (bool)$env->getConfig('theme_defer_solidify_on_setup_upgrade', true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * D-FW-28 批二：逐主题 defer 语义（替代原 all-or-nothing——任一主题无指针
     * 全体回落就地固化，而注册默认 Default 永不进代次机制，defer 通道结构性永假）。
     *
     * 分治规则：
     * - 有指针主题 → 写脏标记（theme:update 代次重建，不碰维护窗内线上字节）；
     * - 无指针 + 无已发布版本（首次安装）→ 就地固化（空站产物可用语义不可退化）；
     * - 无指针 + 有已发布版本 → 生产重编译一律异步：写脏标记，既有产物继续服务至
     *   theme:update 收敛，懒编译兜底空洞期（慢但不断）；
     * - 仅注册默认未绑定的主题 → 跳过（不参与任何动作）。
     */
    private function deferToThemeUpdate(string $reason): void
    {
        $themes = $this->themeApplicationUsage->themesForDefaultUpgrade();
        if ($themes === []) {
            $this->solidifyService->runOnce($reason);

            return;
        }

        $boundIds = [];
        foreach ($this->themeApplicationUsage->frontendBoundThemeIds() as $id) {
            $boundIds[(int)$id] = true;
        }
        $backendId = $this->themeApplicationUsage->backendApplicationThemeId();
        if ($backendId >= 1) {
            $boundIds[$backendId] = true;
        }

        // 注册默认主题 id：店面未配置绑定时的运行时回落就是它——
        // 空站「未绑定」不等于「未服务」，判定必须按回落语义折算。
        $registeredDefaultId = 0;
        foreach ($themes as $theme) {
            $themeId = (int)$theme->getId();
            if ($themeId >= 1 && !isset($boundIds[$themeId])) {
                // 候选集 = 绑定 ∪ 后台 ∪ 注册默认；未进绑定集的那个即注册默认。
                $registeredDefaultId = $themeId;
                break;
            }
        }

        $candidates = [];
        foreach ($themes as $theme) {
            $themeId = (int)$theme->getId();
            if ($themeId < 1) {
                continue;
            }
            $candidates[$themeId] = [
                'bound' => isset($boundIds[$themeId]),
                'registered_default' => $themeId === $registeredDefaultId,
                'has_pointer' => ThemeUpdateBatchService::hasPointerForTheme($themeId),
                'has_published' => $this->themeHasPublishedVersions($themeId),
            ];
        }
        $plan = self::decideDeferPlan($candidates);

        foreach ($plan['dirty'] as $themeId) {
            ThemeUpdateRuntime::markSourceDirty($themeId, $reason);
        }

        if ($plan['in_place'] !== []) {
            $this->solidifyService->runOnce($reason, ['theme_ids' => $plan['in_place']]);
        }
    }

    /**
     * 逐主题 defer 判定（纯函数——三态测试的直接断言面）。
     *
     * 「是否服务中」按运行时回落语义折算：显式绑定 = 服务中；注册默认主题在
     * 无任何绑定主题时同样是店面回落服务面（空站形态）——只有「注册默认且
     * 已有其他主题绑定」（成熟站形态）才是真·未服务，skip。余下：
     * - 有指针 → dirty；
     * - 无指针 + 有已发布版本 → dirty（生产重编译异步化，既有产物服务至 theme:update）；
     * - 无指针 + 无已发布版本（首次安装/空站）→ in_place（就地固化语义不可退化）。
     *
     * @param array<int, array{bound:bool,registered_default?:bool,has_pointer:bool,has_published:bool}> $candidates
     * @return array{dirty:list<int>,in_place:list<int>,skipped:list<int>}
     */
    public static function decideDeferPlan(array $candidates): array
    {
        $plan = ['dirty' => [], 'in_place' => [], 'skipped' => []];
        $anyBound = false;
        foreach ($candidates as $facts) {
            if ((bool)($facts['bound'] ?? false)) {
                $anyBound = true;
                break;
            }
        }
        foreach ($candidates as $themeId => $facts) {
            $themeId = (int)$themeId;
            if ($themeId < 1) {
                continue;
            }
            $bound = (bool)($facts['bound'] ?? false);
            $isRegisteredDefault = (bool)($facts['registered_default'] ?? false);
            if (!$bound) {
                // 注册默认在其他主题已绑定时不服务任何店面——skip（毒化修复核心）；
                // 空站无绑定时它是回落服务面，不能 skip（否则首次安装无产物）。
                if (!$isRegisteredDefault || $anyBound) {
                    $plan['skipped'][] = $themeId;
                    continue;
                }
            }
            if ((bool)($facts['has_pointer'] ?? false)) {
                $plan['dirty'][] = $themeId;
                continue;
            }
            if ((bool)($facts['has_published'] ?? false)) {
                $plan['dirty'][] = $themeId;
                continue;
            }
            $plan['in_place'][] = $themeId;
        }

        return $plan;
    }

    /**
     * 「首次安装」判定：库内无任何已发布版本行即视同空站——此时无任何可服务产物，
     * 必须就地固化。有已发布版本则说明产物链已经存在（固化物是版本行的派生物）。
     */
    private function themeHasPublishedVersions(int $themeId): bool
    {
        try {
            $query = (clone ObjectManager::getInstance(ThemeScopeVersion::class))->clearData()->clearQuery();
            $query->where('theme_id', $themeId);
            $rows = $query->select()->fetchArray();
            if (!\is_array($rows) || $rows === []) {
                return false;
            }

            return true;
        } catch (\Throwable) {
            // 判不准时按「有产物」处理——宁可 defer 不可在维护窗内烧全量。
            return true;
        }
    }
}
