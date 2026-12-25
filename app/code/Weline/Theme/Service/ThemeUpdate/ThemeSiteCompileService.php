<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Theme\Api\DefaultThemeInterface;
use Weline\Theme\Service\ThemeApplicationUsageService;

/**
 * 按网站编译主题：解析该站 frontend 应用的主题，逐个收敛到「已编译且头部皮肤包可产出」。
 *
 * 供站点级重活（FPC 协助预热的本地渲染前、被协助方导入前）在渲染/导入之前对齐主题产物；
 * 与 `theme:update -t <theme>` 同一条机制：有脏标记或首次无代次 → 构建 + 校验 + 切换；
 * 无变更 → 只做头部皮肤包消费侧校验。任何不能证明「已编译可用」的结果都返回 ok=false。
 * `$fullBuild`：库里的代次记录不对应本机产物时（如从别处复制来的库）必须全量构建，不能按「无脏标记」放行。
 */
final class ThemeSiteCompileService
{
    public function __construct(
        private readonly ThemeApplicationUsageService $usage,
        private readonly ThemeUpdateAutoService $auto,
        private readonly ThemeUpdateBatchService $batches,
        private readonly DefaultThemeInterface $defaultTheme,
    ) {
    }

    /**
     * @return array{
     *   ok:bool,
     *   reason?:string,
     *   website_code:string,
     *   themes:list<array{theme_id:int,outcome:string,skipped:string,batch_id:string,epoch:int}>
     * }
     */
    public function compileForWebsite(string $websiteCode, bool $fullBuild = false): array
    {
        $websiteCode = \strtolower(\trim($websiteCode));
        $out = ['ok' => false, 'website_code' => $websiteCode, 'themes' => []];
        if ($websiteCode === '') {
            return ['reason' => 'website_code_empty'] + $out;
        }

        $themeIds = $this->themeIdsForWebsite($websiteCode);
        if ($themeIds === []) {
            return ['reason' => 'website_theme_unresolved'] + $out;
        }

        $failed = [];
        foreach ($themeIds as $themeId) {
            $firstBuild = $fullBuild || $this->batches->listBatches($themeId, 0, ThemeUpdateBatchService::AREA_FRONTEND, 1) === [];
            $result = $this->auto->run($themeId, $firstBuild, false);
            $skipped = (string)($result['skipped'] ?? '');
            $outcome = ThemeUpdateAutoService::fleetOutcome($result);
            $compiled = $outcome === 'success' || $skipped === 'no_dirty';
            $out['themes'][] = [
                'theme_id' => $themeId,
                'outcome' => $compiled ? 'compiled' : 'failed',
                'skipped' => $skipped,
                'batch_id' => (string)($result['batch_id'] ?? ($result['state']['current'] ?? '')),
                'epoch' => $this->batches->pointerEpoch($themeId),
            ];
            if (!$compiled) {
                $failed[] = $themeId . ':' . ($skipped !== '' ? $skipped : $outcome);
            }
        }
        if ($failed !== []) {
            return ['reason' => 'theme_compile_failed:' . \implode(',', $failed)] + $out;
        }
        $out['ok'] = true;

        return $out;
    }

    /** @return list<int> */
    private function themeIdsForWebsite(string $websiteCode): array
    {
        $ids = [];
        foreach ($this->usage->frontendWebsiteBindingsByThemeId() as $themeId => $bindings) {
            foreach ($bindings as $binding) {
                if (\strtolower((string)$binding['website_code']) === $websiteCode) {
                    $ids[(int)$themeId] = (int)$themeId;
                }
            }
        }
        if ($ids === []) {
            $defaultId = (int)($this->defaultTheme->getRegisteredDefault('frontend')['id'] ?? 0);
            if ($defaultId > 0) {
                $ids[$defaultId] = $defaultId;
            }
        }
        \ksort($ids);

        return \array_values($ids);
    }
}
