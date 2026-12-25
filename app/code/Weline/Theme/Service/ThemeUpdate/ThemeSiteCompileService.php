<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Theme\Api\DefaultThemeInterface;
use Weline\Theme\Service\ThemeApplicationUsageService;

/**
 * 按网站收敛主题：解析该站 frontend 应用的主题，逐个对齐到「当前代次产物可用」。
 *
 * 供站点级重活（FPC 协助预热的本地渲染前、被协助方导入前）在渲染/导入之前对齐主题产物。
 * 默认按构建输入摘要收敛（{@see ThemeUpdateAutoService::converge()}）：输入没变就不建代次、不换世代；
 * `$fullBuild` 才无条件构建新代次。被协助方用 {@see adoptForWebsite()} 沿用协助方的代次。
 * 任何不能证明「产物可用」的结果都返回 ok=false。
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
     *   themes:list<array{theme_id:int,outcome:string,reason:string,batch_id:string,epoch:int,source_digest:string}>
     * }
     */
    public function compileForWebsite(string $websiteCode, bool $fullBuild = false): array
    {
        return $this->eachTheme($websiteCode, function (int $themeId) use ($fullBuild): array {
            if (!$fullBuild) {
                return $this->auto->converge($themeId);
            }
            $result = $this->auto->run($themeId, true, false);
            $ok = ThemeUpdateAutoService::fleetOutcome($result) === 'success';
            $state = $this->batches->pointerState($themeId);

            return [
                'ok' => $ok,
                'outcome' => $ok ? 'compiled' : 'failed',
                'reason' => $ok ? '' : 'compile:' . (string)($result['skipped'] ?? 'unknown'),
                'batch_id' => $state['current'],
                'epoch' => $state['epoch'],
                'source_digest' => $ok && $state['current'] !== '' ? $this->batches->batchSourceDigest($state['current']) : '',
            ];
        });
    }

    /**
     * 沿用协助方定下的代次。协助方的主题集合必须与本站解析出的主题集合完全一致。
     *
     * @param array<int|string,array{batch_id:string,epoch:int,source_digest:string}> $expected theme_id => 协助方代次
     * @return array{ok:bool,reason?:string,website_code:string,themes:list<array<string,mixed>>}
     */
    public function adoptForWebsite(string $websiteCode, array $expected): array
    {
        $normalized = [];
        foreach ($expected as $themeId => $batch) {
            $normalized[(int)$themeId] = (array)$batch;
        }
        $result = $this->eachTheme($websiteCode, function (int $themeId) use ($normalized): array {
            $batch = $normalized[$themeId] ?? null;
            if ($batch === null) {
                return [
                    'ok' => false,
                    'outcome' => 'failed',
                    'reason' => 'theme_not_in_package',
                    'batch_id' => '',
                    'epoch' => 0,
                    'source_digest' => '',
                ];
            }

            return $this->auto->adopt(
                $themeId,
                (string)($batch['batch_id'] ?? ''),
                (int)($batch['epoch'] ?? 0),
                (string)($batch['source_digest'] ?? '')
            );
        });
        $resolved = [];
        foreach ($result['themes'] as $theme) {
            $resolved[(int)$theme['theme_id']] = true;
        }
        $missing = \array_diff(\array_keys($normalized), \array_keys($resolved));
        if ($missing !== [] && $result['ok']) {
            $result['ok'] = false;
            $result['reason'] = 'theme_not_resolved:' . \implode(',', $missing);
        }

        return $result;
    }

    /**
     * @param callable(int):array{ok:bool,outcome:string,reason:string,batch_id:string,epoch:int,source_digest:string} $one
     * @return array{ok:bool,reason?:string,website_code:string,themes:list<array<string,mixed>>}
     */
    private function eachTheme(string $websiteCode, callable $one): array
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
            $result = $one($themeId);
            $out['themes'][] = ['theme_id' => $themeId] + $result;
            if (($result['ok'] ?? false) !== true) {
                $failed[] = $themeId . ':' . (string)($result['reason'] ?? 'unknown');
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
