<?php

declare(strict_types=1);

namespace Weline\Theme\Console\Theme;

use Weline\Framework\Console\ConsoleException;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Model\ThemeUpdateBatch;
use Weline\Theme\Model\ThemeUpdatePointer;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateAutoService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBatchService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateBuildService;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateFlight;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateFlightRunner;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdatePointerPlanner;
use Weline\Theme\Service\Warmup\StorefrontFpcPrewarmer;

/**
 * theme:update —— 主题更新代次的查看 / 切换 / 回滚 / 回收。
 *
 * 用法：
 *   php bin/w theme:update          -t hanfu            # 增量：无脏标记直接跳过；有脏标记只重建受影响布局
 *   php bin/w theme:update auto                         # fleet-wide：遍历全部脏标记主题逐主题增量收敛（部署播种硬步骤）
 *   php bin/w theme:update -f       -t hanfu            # 强制全量重建代次
 *   php bin/w theme:update status   -t hanfu [--website 0] [--area frontend]
 *   php bin/w theme:update list     -t hanfu
 *   php bin/w theme:update promote  <batch_id> [--dry-run]
 *   php bin/w theme:update rollback -t hanfu [--dry-run]
 *   php bin/w theme:update gc       -t hanfu [--keep 2] [--dry-run]
 *   php bin/w theme:update site     --site amayum [-f]  # 按站点解析其前台主题逐个收敛（-f 全量；输出 THEME_SITE_COMPILE 机读行）
 *
 * 不带子命令 = 增量收敛（ThemeUpdateAutoService）：无发布变更也要跑消费侧校验（头部皮肤包），绝不无条件重固。
 * `-f/--force` = 删除**本次目标范围/版本**的固化产物后全量重建。默认只处理当前激活版本；
 * `--scope` 限定范围层级；`--all` 才按库内配置重建该主题全部范围的各自版本。不动其它范围与历史代次。
 * 需要只构建不切换用 `build` 子命令。
 * status/list 只查看。切换/回滚只改指针行（CAS by epoch）并写 Env，不 purge、不需要维护模式。
 *
 * 2026-10-28：老命令 `theme:upgrade`（无条件 purge 全部布局固化物 + 全量 FPC/CDN 清，实测 3.5~17 分钟）
 * 及其命令体已退役，本命令不再转发 `theme:upgrade`。
 */
class Update extends AbstractConsole
{
    /** `site` 子命令的机读结果行前缀（调用方按此行解析 JSON）。 */
    public const SITE_RESULT_PREFIX = 'THEME_SITE_COMPILE ';

    public function execute(array $args = [], array $data = [])
    {
        // Cli 传入的 $args 形如 {"0":"theme:update","1":"status","2":"-t","3":"hanfu","t":"hanfu"}
        // 数字键 = 原始位置参数（含命令名），其余键 = 已解析的短选项。
        $raw = [];
        foreach ($args as $key => $value) {
            if (\is_int($key)) {
                $raw[] = (string)$value;
            }
        }
        // CLI 支持前缀匹配（`theme:up` 也会命中本命令），首段可能是别名而非规范名，
        // 因此按「实际输入的命令名」判断，不能只认字面量 theme:update。
        if ($raw !== [] && !\str_starts_with((string)$raw[0], '-')) {
            $invoked = \is_string($args['command'] ?? null) ? (string)$args['command'] : '';
            if ($raw[0] === 'theme:update' || ($invoked !== '' && \strcasecmp((string)$raw[0], $invoked) === 0)) {
                \array_shift($raw);
            }
        }
        $action = self::resolveAction($raw);
        if ($raw !== [] && !\str_starts_with((string)$raw[0], '-')) {
            \array_shift($raw);
        }
        $options = $this->parseOptions($raw);
        foreach ($args as $key => $value) {
            if (!\is_int($key) && (\is_string($value) || \is_numeric($value))) {
                $options[$key] = $value;
            }
        }
        $argv = $raw;
        $dryRun = !empty($options['dry-run']);
        $area = (string)($options['area'] ?? ThemeUpdateBatchService::AREA_FRONTEND);
        $websiteId = (int)($options['website'] ?? 0);
        $themeName = (string)($options['theme'] ?? '');
        $keep = (int)($options['keep'] ?? ThemeUpdatePointerPlanner::DEFAULT_KEEP);

        /** @var ThemeUpdateBatchService $service */
        $service = ObjectManager::getInstance(ThemeUpdateBatchService::class);

        switch ($action) {
            case 'apply':
                $this->applyUpdate($themeName, $options, $dryRun);
                return;

            case 'status':
            case 'list':
                $this->renderStatus($service, $this->requireThemeId($themeName), $themeName, $websiteId, $area);
                return;

            case 'promote':
                $batchId = (string)($argv[0] ?? '');
                if ($batchId === '') {
                    throw new ConsoleException(__('用法：theme:update promote <batch_id> [--dry-run]'));
                }
                if ($dryRun) {
                    $this->printing->note(__('dry-run：将把指针切换到 %{1}（未执行）', [$batchId]));
                    return;
                }
                $state = $service->promote($batchId);
                $this->printing->success(__(
                    '已切换：current=%{1} previous=%{2} epoch=%{3}',
                    [$state['current'], $state['previous'] === '' ? '-' : $state['previous'], (string)$state['epoch']]
                ));
                $this->failOnPostSwitchErrors($state);
                return;

            case 'rollback':
                $themeId = $this->requireThemeId($themeName);
                if ($dryRun) {
                    $this->printing->note(__('dry-run：将把主题 %{1} 回滚到上一个代次（未执行）', [(string)$themeId]));
                    return;
                }
                $state = $service->rollback($themeId, $websiteId, $area);
                $this->printing->success(__(
                    '已回滚：current=%{1} previous=%{2} epoch=%{3}',
                    [$state['current'], $state['previous'] === '' ? '-' : $state['previous'], (string)$state['epoch']]
                ));
                $this->failOnPostSwitchErrors($state);
                return;

            case 'gc':
                $purgeArtifacts = !isset($options['no-purge-artifacts']);
                if ($themeName === '') {
                    // fleet-wide：不指定主题 = 代次表里全部范围（可用 --website/--area 收窄）同一口径回收。
                    $results = $service->gcAllScopes(
                        $keep,
                        $purgeArtifacts,
                        true,
                        $dryRun,
                        null,
                        isset($options['website']) ? $websiteId : null,
                        isset($options['area']) ? $area : null
                    );
                    $this->renderFleetGc($results, $keep, $dryRun);
                    return;
                }
                $themeId = $this->requireThemeId($themeName);
                $batches = $service->listBatches($themeId, $websiteId, $area, 200);
                $pointer = $this->currentPointer($themeId, $websiteId, $area);
                $plan = ThemeUpdatePointerPlanner::planGc(
                    $batches,
                    (string)($pointer['current'] ?? ''),
                    (string)($pointer['previous'] ?? ''),
                    $keep
                );
                if ($plan === []) {
                    $this->printing->note(__('没有可回收的历史代次（keep=%{1}）', [(string)$keep]));
                    return;
                }
                if ($dryRun) {
                    $this->printing->note(__('dry-run：将删除 %{1}', [\implode(', ', $plan)]));
                    return;
                }
                $deleted = $service->gc($themeId, $websiteId, $area, $keep, $purgeArtifacts);
                $this->printing->success(__('已回收 %{1} 个代次：%{2}', [
                    (string)\count($deleted),
                    \implode(', ', $deleted),
                ]));
                return;

            case 'auto':
                $force = !empty($options['force']);
                /** @var \Weline\Theme\Service\ThemeUpdate\ThemeUpdateAutoService $auto */
                $auto = ObjectManager::getInstance(\Weline\Theme\Service\ThemeUpdate\ThemeUpdateAutoService::class);
                if ($themeName === '') {
                    // fleet-wide：defer 闸生效后每次 s:up 脏标多主题是常态，
                    // 部署卡「theme:update auto」播种硬步骤必须机械可执行（D-FW-28 部署批裁决）。
                    $this->runFleetAuto($auto, $force, $dryRun);

                    return;
                }
                $themeId = $this->requireThemeId($themeName);
                $result = $auto->run($themeId, $force, $dryRun);
                $this->renderAutoResult($result, $themeId, $force);
                return;

            case 'build':
                $this->buildBatch($this->requireThemeId($themeName), $this->buildOptionsFrom($options));

                return;

            case 'site':
                $siteCode = \trim((string)($options['site'] ?? ''));
                if ($siteCode === '') {
                    throw new ConsoleException(__('用法：theme:update site --site <website_code>'));
                }
                /** @var \Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService $siteCompiler */
                $siteCompiler = ObjectManager::getInstance(\Weline\Theme\Service\ThemeUpdate\ThemeSiteCompileService::class);
                $compiled = $siteCompiler->compileForWebsite($siteCode, !empty($options['force']));
                echo self::SITE_RESULT_PREFIX, \json_encode($compiled, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), \PHP_EOL;
                if (empty($compiled['ok'])) {
                    throw new ConsoleException(__('站点 %{1} 主题编译未通过：%{2}', [$siteCode, (string)($compiled['reason'] ?? 'unknown')]));
                }

                return;

            default:
                throw new ConsoleException(__('未知子命令：') . $action);
        }
    }

    /**
     * 单主题 auto 结果渲染（原 case 'auto' 逻辑原样抽取，单主题路径语义不变）。
     *
     * @param array<string,mixed> $result
     */
    private function renderAutoResult(array $result, int $themeId, bool $force): void
    {
        if (($result['skipped'] ?? '') === 'coalesced') {
            $this->printing->note(__('已有更新在进行，本次已并入最后一次，不会并行再做一份。'));
            return;
        }
        if (!empty($result['dry_run'])) {
            $this->printing->note(__('dry-run：将重建并切换主题 #%{1} 的更新代次（dirty=%{2} force=%{3}）', [
                (string)$themeId,
                ($result['skipped'] ?? '') === 'no_dirty' ? '0' : '1',
                $force ? '1' : '0',
            ]));
            return;
        }
        if (($result['skipped'] ?? '') === 'backoff') {
            $this->printing->warning(__('主题 #%{1} 上次构建失败，退避中（重试时间 %{2}），本次跳过。', [
                (string)$themeId,
                (string)($result['retry_at'] ?? ''),
            ]));
            return;
        }
        if (($result['skipped'] ?? '') === 'setup_upgrade_running') {
            $this->printing->note(__('系统更新（setup:upgrade）正在运行，本次跳过；脏标记保留，升级结束后再跑 theme:update。'));
            return;
        }
        if (($result['skipped'] ?? '') === 'no_dirty') {
            $this->printHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);
            return;
        }
        if (($result['skipped'] ?? '') === 'unchanged') {
            $this->printing->note(__('主题 #%{1} 构建输入无变化，沿用当前代次 %{2}（不编译、不换世代）。', [
                (string)$themeId,
                (string)($result['batch_id'] ?? ''),
            ]));
            $this->printHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);
            return;
        }
        if (($result['skipped'] ?? '') === 'verify_failed_current') {
            $this->failOnHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);
        }
        if (($result['skipped'] ?? '') === 'verify_failed') {
            throw new ConsoleException(__('构建校验未通过，未切换：') . (string)($result['batch_id'] ?? ''));
        }
        $state = (array)($result['state'] ?? []);
        $this->printing->success(__('已切到代次 %{1}（epoch=%{2}）', [
            (string)($state['current'] ?? ''),
            (string)($state['epoch'] ?? 0),
        ]));
        $this->failOnPostSwitchErrors($state);
    }

    /**
     * fleet-wide 收敛：遍历 var/theme-update/dirty/*.json 逐主题跑增量收敛。
     *
     * 语义（D-FW-28 部署批裁决「部署卡机械可执行」）：
     * - 逐主题隔离：一个主题失败/异常不阻断其余主题收敛；
     * - 主题名解析失败（脏文件残留但主题已删）：warning 记 benign，不算失败；
     * - 任一主题 failure（verify_failed/异常/未知返回）→ 聚合退出非零：
     *   部署卡「播种落袋」硬门依赖该退出码，绝不可全绿假报。
     * - dry-run：只打印计划，不调 run() 真路径。
     */
    private function runFleetAuto(ThemeUpdateAutoService $auto, bool $force, bool $dryRun): void
    {
        $ids = ThemeUpdateAutoService::dirtyThemeIds();
        if ($ids === []) {
            $this->printing->note(__('无脏标记主题：fleet-wide 收敛无需动作。'));

            return;
        }

        // 主题名一次性解析（ObjectManager 共享单例：每次循环前必须 reset 清场，
        // 否则上一次 fetch 的数据串行污染——R274 教训）。
        $names = [];
        $missing = [];
        foreach ($ids as $id) {
            /** @var WelineTheme $theme */
            $theme = ObjectManager::getInstance(WelineTheme::class);
            $theme->reset()->clearData()->clearQuery()
                ->where(WelineTheme::schema_fields_ID, $id)
                ->find()->fetch();
            $name = \trim((string)$theme->getData(WelineTheme::schema_fields_NAME));
            if ((int)$theme->getId() === $id && $name !== '') {
                $names[$id] = $name;
            } else {
                $missing[] = $id;
            }
        }
        foreach ($missing as $id) {
            $this->printing->warning(__('主题 #%{1} 在库中不存在（脏标记残留），跳过；可人工清理 var/theme-update/dirty/%{1}.json。', [(string)$id]));
        }

        $succeeded = 0;
        $benign = 0;
        $failed = [];
        $total = \count($ids);
        $index = 0;
        foreach ($ids as $id) {
            $index++;
            $name = $names[$id] ?? ('#' . $id);
            if (!isset($names[$id])) {
                $benign++;
                continue;
            }
            if ($dryRun) {
                $this->printing->note(\sprintf('[%d/%d] #%d %s — dry-run：将跑增量收敛（force=%s）', $index, $total, $id, $name, $force ? '1' : '0'));
                continue;
            }
            try {
                $result = $auto->run($id, $force, false);
            } catch (\Throwable $e) {
                $failed[$id] = $name . ': exception ' . $e->getMessage();
                $this->printing->error(\sprintf('[%d/%d] #%d %s — 异常：%s', $index, $total, $id, $name, $e->getMessage()));
                continue;
            }
            $outcome = ThemeUpdateAutoService::fleetOutcome($result);
            $state = (array)($result['state'] ?? []);
            $detail = $outcome === 'success'
                ? 'epoch=' . (string)($state['epoch'] ?? 0) . ' batch=' . (string)($result['batch_id'] ?? ($state['current'] ?? ''))
                : 'skipped=' . (string)($result['skipped'] ?? 'unknown')
                    . (($result['skipped'] ?? '') === 'backoff' ? ' retry_at=' . (string)($result['retry_at'] ?? '') : '');
            $mark = match ($outcome) {
                'success' => 'ok',
                'benign' => 'skip',
                default => 'FAIL',
            };
            $this->printing->note(\sprintf('[%d/%d] [%s] #%d %s — %s', $index, $total, $mark, $id, $name, $detail));
            if ($outcome === 'success') {
                $succeeded++;
                $this->failOnPostSwitchErrors($state);
            } elseif ($outcome === 'benign') {
                $benign++;
            } else {
                $failed[$id] = $name . ': ' . (string)($result['skipped'] ?? 'unknown');
            }
        }

        if ($dryRun) {
            $this->printing->note(__('dry-run：共 %{1} 个脏标记主题待收敛（未执行）。', [(string)$total]));

            return;
        }

        $this->printing->success(__('fleet-wide 收敛完成：%{1}/%{2} 个主题切换新代次，%{3} 个跳过。', [
            (string)$succeeded,
            (string)$total,
            (string)$benign,
        ]));
        if ($failed !== []) {
            throw new ConsoleException(__(
                'fleet-wide 收敛存在失败主题（%{1}）：%{2}——部署播种硬步骤未落袋，逐主题修复后重跑 theme:update auto。',
                [
                    (string)\count($failed),
                    \implode('; ', $failed),
                ]
            ));
        }
    }

    public function tip(): string
    {
        return __('构建并切换主题更新代次；status 只查看（不 purge、不需要维护模式）');
    }

    public function help(): array|string
    {
        return \Weline\Framework\Console\CommandHelper::formatHelp(
            'theme:update',
            $this->tip(),
            [
                '-h, --help' => '显示帮助信息',
                '-t, --theme <name>' => '主题名（如 hanfu）；默认构建、status/list/rollback 要带；gc 省略 -t 时对全部主题/范围生效',
                '--website <id>' => '站点ID，默认 0（全站默认）；gc 全量时可用来收窄',
                '--site <code>' => 'site 子命令：按网站编码编译该站前台主题（库连接取当前 env；协助预热用 WELINE_ENV_FILE 指向站点从库）',
                '--area <area>' => '区域：frontend（默认）/ backend；gc 全量时可用来收窄',
                '--keep <n>' => 'GC 时额外保留的历史代次数量，默认 ' . ThemeUpdatePointerPlanner::DEFAULT_KEEP . '（只保留上一个版本与本次版本）',
                '--no-purge-artifacts' => '手动 gc 时跳过「清理引用已删代次的编译产物/缓存」（快，但可能残留）',
                '--dry-run' => '只打印将要做什么，不落库',
                '-f, --force' => '删除本次目标范围/版本的固化产物后全量重建（默认只当前激活版本；配 --all 才按库内配置重建该主题所有版本），不影响其它范围与历史代次',
                '-l, --layout <type>' => 'build 时只固化指定布局（如 homepage）',
                '--scope <canonical>' => '只处理该范围层级的主题更新（如 default.default.default）；默认=各范围当前激活版本，配合 --all 处理该范围全部版本',
                '--skip-static' => 'build 时跳过静态批次目录',
                '--skip-entities' => 'build 时跳过模板产物固化',
            ],
            [
                '增量收敛（默认）' => 'php bin/w theme:update -t hanfu',
                '强制完整重建' => 'php bin/w theme:update -f -t hanfu',
                '查看当前代次' => 'php bin/w theme:update status -t hanfu',
                '列代次' => 'php bin/w theme:update list -t hanfu',
                '切到指定代次' => 'php bin/w theme:update promote tu-20261022-015300-ab12cd',
                '回滚' => 'php bin/w theme:update rollback -t hanfu',
                '发布后自动更新（脏标记）' => 'php bin/w theme:update auto -t hanfu',
                '发布后自动更新（fleet-wide，遍历全部脏标记主题）' => 'php bin/w theme:update auto',
                '回收旧代次' => 'php bin/w theme:update gc -t hanfu --keep 2',
                '回收全部主题旧代次（只留上一个版本与本次版本）' => 'php bin/w theme:update gc --dry-run',
            ]
        );
    }

    /**
     * 不带子命令（只有 -t/--theme 等选项）时执行构建并切换。
     * 显式 status/list/promote/rollback/gc/auto/build 保持原意。
     *
     * @param list<string> $raw 已去掉命令名的位置参数
     */
    public static function resolveAction(array $raw): string
    {
        if ($raw !== [] && !\str_starts_with((string)$raw[0], '-')) {
            $action = \strtolower((string)$raw[0]);

            return $action === '' ? 'apply' : $action;
        }

        return 'apply';
    }

    /**
     * 默认入口 = 增量收敛（不再无条件 purge 重固）。
     *
     * - 无 `-f`/`-l`/`-o`/`--all` 且该主题已产出过代次：走 ThemeUpdateAutoService，
     *   无脏标记直接跳过；有脏标记只重建受影响布局（layout_targets）。
     * - 首次产出代次（无任何历史代次）或显式强制/定向：走完整 build + promote，仅这一次。
     *
     * @param array<string,mixed> $options
     */
    private function applyUpdate(string $themeName, array $options, bool $dryRun): void
    {
        $themeId = $this->requireThemeId($themeName);
        // -f 与 --force 在 parseOptions 里已归一成 force，且值为 true。
        $force = !empty($options['force']);
        $websiteId = (int)($options['website'] ?? 0);
        $area = (string)($options['area'] ?? ThemeUpdateBatchService::AREA_FRONTEND);
        $buildOptions = $this->buildOptionsFrom($options);
        if (($buildOptions['scope'] ?? '') !== '') {
            $this->assertScopeExists($themeId, (string)$buildOptions['scope'], $area);
        }
        if ($force) {
            // -f = 完全删除存量并全部重建：不播种旧静态/旧实体，不限布局，不跳过任何一步。
            $buildOptions['fresh'] = true;
            $buildOptions['layouts'] = [];
            $buildOptions['skip_static'] = false;
            $buildOptions['skip_entities'] = false;
        }
        $explicitTargets = $buildOptions['layouts'] !== [] || !empty($buildOptions['all_versions']);
        // 所有部署环境同一条路径：强制/定向/首次 → 完整 build + promote；否则走增量收敛。
        $fullBuild = $force || $explicitTargets || !$this->hasAnyBatch($themeId);

        if ($dryRun) {
            $this->printing->note(match (true) {
                $force => __('dry-run：-f 将删除主题 %{1} 的全部存量代次并完整重建、切换', [$themeName]),
                $fullBuild => __('dry-run：将完整构建并切换主题 %{1}', [$themeName]),
                default => __('dry-run：主题 %{1} 走增量收敛（无脏标记则跳过；强制重建用 -f）', [$themeName]),
            });

            return;
        }

        if ($fullBuild) {
            $batchId = $this->buildBatch($themeId, $buildOptions);
            if ($batchId === '') {
                return;
            }
            /** @var ThemeUpdateBatchService $service */
            $service = ObjectManager::getInstance(ThemeUpdateBatchService::class);
            $state = $service->promote($batchId);
            // 本代次已进入下一步：清掉 flight 的 active 号，否则下次运行会重复 promote 同一代次
            // （theme_update_batch_already_current）。
            ObjectManager::getInstance(ThemeUpdateFlightRunner::class)
                ->finishProcessing(ThemeUpdateFlight::scopeForTheme($themeId));
            $this->printing->success(__('已切到代次 %{1}（epoch=%{2}）', [
                (string)($state['current'] ?? $batchId),
                (string)($state['epoch'] ?? 0),
            ]));
            $this->failOnPostSwitchErrors($state);
            $this->prewarmStorefrontAfterUpdate($options);

            return;
        }

        /** @var ThemeUpdateAutoService $auto */
        $auto = ObjectManager::getInstance(ThemeUpdateAutoService::class);
        $result = $auto->run($themeId, false, false);
        $mode = (string)($result['mode'] ?? '');
        $skipped = (string)($result['skipped'] ?? '');
        if ($skipped === 'no_dirty') {
            $this->printHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);

            return;
        }
        if ($skipped === 'unchanged') {
            $this->printing->note(__('主题 #%{1} 构建输入无变化，沿用当前代次 %{2}（不编译、不换世代）。', [
                $themeId,
                (string)($result['batch_id'] ?? ''),
            ]));
            $this->printHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);

            return;
        }
        if ($skipped === 'coalesced') {
            $this->printing->note(__('已有更新在进行，本次已并入最后一次，不会并行再做一份。'));

            return;
        }
        if ($skipped === 'backoff') {
            $this->printing->warning(__('主题 #%{1} 上次构建失败，退避中（重试时间 %{2}），本次跳过。', [
                $themeId,
                (string)($result['retry_at'] ?? ''),
            ]));

            return;
        }
        if ($skipped === 'verify_failed_current') {
            $this->failOnHeadPackCheck((array)($result['check'] ?? []), (string)$themeId);
        }
        if ($skipped === 'verify_failed') {
            throw new ConsoleException(__('构建校验未通过，未切换：') . (string)($result['batch_id'] ?? ''));
        }
        $state = (array)($result['state'] ?? []);
        $batchId = (string)($result['batch_id'] ?? '');
        if ($state === [] && $batchId === '') {
            // 未知返回：不谎报成功，按「无变更」收口并给出可复现命令。
            $this->printing->warning(__('主题 #%{1} 本次没有产出新代次（返回 mode=%{2}）；如需强制重建：php bin/w theme:update -f -t %{3}', [
                $themeId,
                $mode !== '' ? $mode : 'unknown',
                $themeName,
            ]));

            return;
        }
        $this->printing->success(__('已切到代次 %{1}（epoch=%{2}）', [
            (string)($state['current'] ?? $batchId),
            (string)($state['epoch'] ?? 0),
        ]));
        $this->prewarmStorefrontAfterUpdate($options);
        $this->failOnPostSwitchErrors($state);
    }

    /**
     * 从命令行选项收出 build 选项（apply 与 build 子命令共用）。
     *
     * @param array<string,mixed> $options
     * @return array{layouts:list<string>,skip_static:bool,skip_entities:bool,all_versions:bool}
     */
    private function buildOptionsFrom(array $options): array
    {
        $layouts = $options['layout'] ?? ($options['l'] ?? '');
        $layoutList = \is_array($layouts)
            ? \array_values($layouts)
            : \array_values(\array_filter(\explode(',', (string)$layouts)));
        // 范围层级（canonical scope，如 default.default.default）：只处理该范围当前激活版本。
        $scope = \trim((string)($options['scope'] ?? ''));
        if ($scope !== '' && \preg_match('/^[A-Za-z0-9_.|:-]+$/D', $scope) !== 1) {
            throw new ConsoleException(__('--scope 格式不合法：%{1}（示例 default.default.default）', [$scope]));
        }

        return [
            'layouts' => \array_values(\array_filter(\array_map('strval', $layoutList), static fn(string $v): bool => $v !== '')),
            'scope' => $scope,
            'skip_static' => !empty($options['skip-static']),
            'skip_entities' => !empty($options['skip-entities']),
            'all_versions' => !empty($options['all']),
        ];
    }

    /**
     * 范围层级校验：`--scope` 必须是该主题已存在的 canonical scope
     * （如 default.default.default），否则明确报错并列出可用范围。
     */
    private function assertScopeExists(int $themeId, string $scope, string $area): void
    {
        /** @var \Weline\Theme\Model\ThemeScopeVersion $model */
        $model = ObjectManager::getInstance(\Weline\Theme\Model\ThemeScopeVersion::class);
        $found = $model->reset()->clearData()->clearQuery()
            ->where('theme_id', $themeId)
            ->where('scope', $scope)
            ->where('area', $area)
            ->select()->fetchArray();
        if ((array)$found !== []) {
            return;
        }
        $all = $model->reset()->clearData()->clearQuery()
            ->where('theme_id', $themeId)
            ->where('area', $area)
            ->select()->fetchArray();
        $scopes = [];
        foreach ((array)$all as $row) {
            $value = \trim((string)(\is_array($row) ? ($row['scope'] ?? '') : ''));
            if ($value !== '') {
                $scopes[$value] = $value;
            }
        }
        throw new ConsoleException(__('主题 #%{1} 没有范围 %{2} 的版本；可用范围：%{3}', [
            (string)$themeId,
            $scope,
            $scopes === [] ? '-' : \implode(', ', \array_slice(\array_values($scopes), 0, 10)),
        ]));
    }

    /** 该主题是否已有任何更新代次（首次产出才允许走完整构建）。 */
    private function hasAnyBatch(int $themeId): bool
    {
        /** @var ThemeUpdateBatchService $service */
        $service = ObjectManager::getInstance(ThemeUpdateBatchService::class);

        return $service->listBatches($themeId, 0, ThemeUpdateBatchService::AREA_FRONTEND, 1) !== [];
    }

    /**
     * 构建新代次（不切换）。
     *
     * @param array{layouts?:list<string>,skip_static?:bool,skip_entities?:bool,all_versions?:bool} $buildOptions
     * @return string batch_id；被合并/放弃时返回 ''
     */
    private function buildBatch(int $themeId, array $buildOptions): string
    {
        $this->printing->note(__('开始构建新代次（不会影响线上）…'));
        /** @var ThemeUpdateBuildService $builder */
        $builder = ObjectManager::getInstance(ThemeUpdateBuildService::class);
        /** @var ThemeUpdateFlightRunner $flights */
        $flights = ObjectManager::getInstance(ThemeUpdateFlightRunner::class);
        $scope = ThemeUpdateFlight::scopeForTheme($themeId);
        // 强制重建必须拿到新的代次号：上一轮 promote 过的 active 号（以及崩溃/GC 残留的
        // tail 号）留着会被复用，于是 promote 报 already_current 或构建校验失败。
        // 有活着的持有者时不动（随后 execute 会合并）。
        $flights->resetIfIdle($scope);
        $result = $flights->execute(
            $scope,
            function (string $batchId) use ($builder, $themeId, $buildOptions): array {
                $buildOptions['batch_id'] = $batchId;

                return $builder->build($themeId, $buildOptions);
            }
        );
        if (($result['skipped'] ?? '') === 'coalesced') {
            $this->printing->note(__('已有更新在进行，本次已并入最后一次，不会并行再做一份。'));

            return '';
        }
        $manifest = (array)($result['manifest'] ?? []);
        $ok = (bool)($manifest['verify']['ok'] ?? false);
        $batchId = (string)($result['batch_id'] ?? '');
        $this->printing->note(__('代次：%{1}', [$batchId]));
        foreach ((array)($manifest['checks'] ?? []) as $check) {
            $this->printing->note(\sprintf(
                '  [%s] %s %s',
                ($check['ok'] ?? false) ? 'ok' : 'FAIL',
                (string)($check['name'] ?? ''),
                \json_encode(\array_diff_key((array)$check, ['name' => 1, 'ok' => 1]), JSON_UNESCAPED_UNICODE)
            ));
        }
        if (!$ok) {
            throw new ConsoleException(__('构建校验未通过，代次不会上线：') . $batchId);
        }

        return $batchId;
    }

    /**
     * 解析 --long / -s 两种写法（help() 里声明的短选项都必须真的生效）。
     *
     * @return array<string,mixed>
     */
    private function parseOptions(array $argv): array
    {
        // 短选项 → 规范名（与 help() 声明一致）
        $aliases = ['h' => 'help', 't' => 'theme', 'f' => 'force', 'l' => 'layout'];
        // 布尔开关：不得把后面的位置参数当成值吞掉
        $booleans = ['help', 'force', 'dry-run', 'all', 'skip-static', 'skip-entities', 'no-purge-artifacts'];
        $options = [];
        $count = \count($argv);
        for ($i = 0; $i < $count; $i++) {
            $arg = (string)$argv[$i];
            if (\str_starts_with($arg, '--')) {
                $key = \substr($arg, 2);
            } elseif (\preg_match('/^-([A-Za-z])$/', $arg, $m) === 1) {
                $key = $aliases[$m[1]] ?? $m[1];
            } else {
                continue;
            }
            $value = true;
            if (\str_contains($key, '=')) {
                [$key, $value] = \explode('=', $key, 2);
            } elseif (!\in_array($key, $booleans, true)
                && isset($argv[$i + 1])
                && !\str_starts_with((string)$argv[$i + 1], '-')) {
                $value = (string)$argv[$i + 1];
                $i++;
            }
            $options[$key] = $value;
        }

        return $options;
    }

    /** @param array<string,mixed> $state promote/rollback 结果 */
    /**
     * 换代后立刻预热店面 FPC：新产物第一次渲染最贵（实测 /products 230–380ms），
     * 让第一批真实访客直接吃 HIT；失败只提示，不影响换代结果。
     *
     * @param array<string,mixed> $options
     */
    private function prewarmStorefrontAfterUpdate(array $options): void
    {
        $this->primeWorkerWarmupArtifacts();
        if (!empty($options['no-prewarm'])) {
            return;
        }
        try {
            /** @var StorefrontFpcPrewarmer $prewarmer */
            $prewarmer = ObjectManager::getInstance(StorefrontFpcPrewarmer::class);
            // 显式指定站点：--prewarm=<host>；--prewarm=1 走自动解析（CLI 常解析不到）。
            $explicit = $options['prewarm'] ?? null;
            $host = \is_string($explicit) && $explicit !== '' && $explicit !== '1'
                ? \trim($explicit)
                : $prewarmer->resolveHost();
            if ($host === '') {
                $this->printing->note(__('跳过 FPC 预热：未解析到站点 Host（可用 --prewarm=<域名>）'));

                return;
            }
            // 换代后布局固化通常是 pending：此时页面会走「原始源回退」且被禁止进共享缓存
            // （实测 x-weline-shared-cache-forbidden: theme_layout_solidify_fallback_origin，
            // 首屏 233–1350ms）。先把队列跑完，再预热，部署完第一批访客才是 HIT。
            try {
                /** @var \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyQueue $queue */
                $queue = ObjectManager::getInstance(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyQueue::class);
                if ($queue->hasPendingJobs()) {
                    $drained = $queue->drainPendingJobs(16);
                    $this->printing->note(__('布局固化：') . \json_encode($drained, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            } catch (\Throwable $e) {
                $this->printing->warning(__('布局固化未完成：') . $e->getMessage());
            }

            // 命令结束后 CliCommandExecutedObserver 会触发 WLS 代码重载并清缓存，
            // 因此预热必须排在重载之后：默认派生一个延迟进程（--prewarm-delay=0 可改为内联）。
            // 店面预热默认按站点全部语言铺：编译产物与 chrome 缓存都按语言分区，
            // 只预热默认语言时其余语言的首访仍要现场构建（实测第二语言首访 15.3s）。
            // 收窄：--prewarm-languages=default 只预热默认语言；也可给逗号分隔的
            // 语种清单（如 zh_Hans_CN,en_US）只预热业务实际需要的语言，避免
            // 48 语种全铺把 Worker 内存推到准入线。
            $prewarmLanguagesOption = \strtolower(\trim((string)($options['prewarm-languages'] ?? 'all')));
            $explicitPrewarmLocales = [];
            foreach (\explode(',', $prewarmLanguagesOption) as $prewarmLocale) {
                $prewarmLocale = \trim($prewarmLocale);
                if ($prewarmLocale !== '' && $prewarmLocale !== 'all' && $prewarmLocale !== 'default') {
                    $explicitPrewarmLocales[$prewarmLocale] = true;
                }
            }
            $allLocales = $prewarmLanguagesOption !== 'default' && $explicitPrewarmLocales === [];
            $delay = isset($options['prewarm-delay']) ? (int)$options['prewarm-delay'] : 15;
            if ($delay > 0) {
                $cmd = 'sleep ' . $delay . ' && ' . \escapeshellarg(PHP_BINARY)
                    . ' ' . \escapeshellarg(BP . 'bin/w') . ' theme:fpc-prewarm'
                    . ' --site=' . \escapeshellarg($host)
                    . ' --website=' . (string)(int)($options['website'] ?? 0)
                    . ' --limit=' . (string)(int)($options['prewarm-limit'] ?? 6)
                    . ' --all-locales=' . ($allLocales ? '1' : '0')
                    . ($explicitPrewarmLocales === []
                        ? ''
                        : ' --locales=' . \escapeshellarg(\implode(',', \array_keys($explicitPrewarmLocales))))
                    // 只靠 sleep 会与重载赛跑：再等 Worker 真就绪（x-wls-warmup-status: ready）才开跑。
                    . ' --wait-ready=' . (string)(int)($options['prewarm-wait-ready'] ?? 90);
                // FD 清场后台派生：theme:update 可能被 worker 内流程/事件链
                // 间接触发——孤儿 prewarm 继承监听 socket 即 9981 端口事故同型。
                \Weline\Theme\Service\Warmup\StorefrontFpcPrewarmer::execBackgroundFdClean($cmd);
                $this->printing->note(__('已排队预热店面 FPC（%{1}s 后执行，避开代码重载）：', [(string)$delay]) . $host);

                return;
            }

            $this->printing->note(__('预热店面 FPC：') . $host);
            $paths = $prewarmer->discoverPaths(
                (int)($options['website'] ?? 0),
                (int)($options['prewarm-limit'] ?? 6),
                [],
                $allLocales,
            );
            $result = $prewarmer->run($host, $paths);
            foreach ($result['details'] as $row) {
                $this->printing->printing(\sprintf('  %-4s %-6d %7.1fms %s', $row['status'] === 200 ? 'OK' : 'FAIL', $row['status'], $row['ms'], $row['path']));
            }
            $this->printing->note(__('预热完成：') . $result['ok'] . '/' . $result['total']);
            if ($result['failed'] !== []) {
                $this->printing->warning(__('预热失败：') . \implode(', ', $result['failed']));
            }
        } catch (\Throwable $e) {
            $this->printing->warning(__('预热跳过：') . $e->getMessage());
        }
    }

    /**
     * Worker 启动产物在编译阶段算好：主题更新收尾统一 prime 并落盘/入内存，
     * worker 启动只读产物，不再各自组装（见 WarmupResolver 三层）。
     */
    private function primeWorkerWarmupArtifacts(): void
    {
        try {
            \Weline\Framework\Service\Warmup\WarmupTaskRegistry::discover();
            $tasks = \Weline\Framework\Service\Warmup\WarmupTaskRegistry::all();
            if ($tasks === []) {
                return;
            }
            $resolver = \Weline\Framework\Service\Warmup\WarmupResolver::createDefault();
            foreach ($tasks as $task) {
                try {
                    $resolver->prime($task);
                    $this->printing->note(__('预热产物已生成：') . $task->name());
                } catch (\Throwable) {
                    // 单个任务失败不影响主题更新
                }
            }
        } catch (\Throwable) {
        }
    }

    private function failOnPostSwitchErrors(array $state): void
    {
        $errors = (array)($state['post_switch_errors'] ?? []);
        if ($errors === []) {
            return;
        }
        foreach ($errors as $error) {
            $this->printing->error(__('切换后清理失败：%{1}', [(string)$error]));
        }
        throw new ConsoleException(__('代次已切换，但缓存/边缘清理失败；旧页面可能仍在缓存中，请按上方原因修复后重跑。'));
    }

    /**
     * 无脏标记时的收口：不重建，但必须当场证明现网头部皮肤包还能产出。
     *
     * @param array<string,mixed> $check
     */
    private function printHeadPackCheck(array $check, string $themeId): void
    {
        if (($check['skipped'] ?? '') !== '') {
            $this->printing->warning(__('头部皮肤包检查跳过（%{1}），不能算通过。', [(string)$check['skipped']]));
        } else {
            $this->printing->note(__('头部皮肤包校验通过：leaves=%{1}', [(string)($check['leaves'] ?? 0)]));
        }
        $this->printing->note(__('主题 #%{1} 无发布变更（无脏标记），未重固；需要强制重建请加 -f/--force。', [$themeId]));
        // 无变更也要保证 worker 启动产物在位（编译阶段负责，不留给 worker）。
        $this->primeWorkerWarmupArtifacts();
    }

    /**
     * 头部皮肤包（消费侧）校验未过：不是“没变”，是现网会缺皮肤 CSS，必须非零退出。
     *
     * @param array<string,mixed> $check
     */
    private function failOnHeadPackCheck(array $check, string $themeId): void    {
        foreach ((array)($check['missing'] ?? []) as $missing) {
            $this->printing->error(__('头部皮肤包缺叶：%{1}', [(string)$missing]));
        }
        if (($check['reason'] ?? '') === 'overlay_manifest_empty') {
            $this->printing->error(__('头部皮肤包清单为空（theme_path=%{1}）', [(string)($check['theme_path'] ?? '')]));
        }
        if (($check['error'] ?? '') !== '') {
            $this->printing->error(__('头部皮肤包检查异常：%{1}', [(string)$check['error']]));
        }
        throw new ConsoleException(__(
            '主题 #%{1} 头部皮肤包校验未通过：页面会只拿到 tokens+storefront，没有皮肤 CSS。修好清单/叶文件后重跑。',
            [$themeId]
        ));
    }

    private function requireThemeId(string $themeName): int
    {        if ($themeName === '') {
            throw new ConsoleException(__('请用 -t/--theme 指定主题名，例如 -t hanfu'));
        }
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme->reset()->clearQuery()->where('name', $themeName)->find()->fetch();
        $themeId = (int)$theme->getId();
        if ($themeId < 1) {
            throw new ConsoleException(__('未找到主题：') . $themeName);
        }

        return $themeId;
    }

    /**
     * 全量 GC 渲染：逐范围列出计划/已删，末尾汇总。
     *
     * @param array<string, array{theme_id:int, website_id:int, area:string, planned:list<string>, deleted:list<string>, skipped:string}> $results
     */
    private function renderFleetGc(array $results, int $keep, bool $dryRun): void
    {
        if ($results === []) {
            $this->printing->note(__('没有可回收的主题代次（keep=%{1}）', [(string)$keep]));

            return;
        }
        $scopeCount = 0;
        $planned = 0;
        $deleted = 0;
        foreach ($results as $result) {
            $label = \sprintf(
                'theme #%d website=%d area=%s',
                (int)$result['theme_id'],
                (int)$result['website_id'],
                (string)$result['area']
            );
            if ((string)($result['skipped'] ?? '') !== '') {
                $this->printing->note($label . ' — ' . __('跳过：%{1}', [(string)$result['skipped']]));
                continue;
            }
            $scopeCount++;
            $planned += \count($result['planned']);
            $deleted += \count($result['deleted']);
            $ids = $dryRun ? $result['planned'] : $result['deleted'];
            if ($ids === []) {
                continue;
            }
            $this->printing->note($label . ' → ' . \implode(', ', $ids));
        }
        if ($dryRun) {
            $this->printing->note(__('dry-run：%{1} 个范围，共 %{2} 个代次待删除（keep=%{3}）', [
                (string)$scopeCount,
                (string)$planned,
                (string)$keep,
            ]));

            return;
        }
        $this->printing->success(__('已回收 %{1} 个范围，共 %{2} 个代次（keep=%{3}）', [
            (string)$scopeCount,
            (string)$deleted,
            (string)$keep,
        ]));
    }

    private function renderStatus(ThemeUpdateBatchService $service, int $themeId, string $themeName, int $websiteId, string $area): void
    {
        $pointer = $this->currentPointer($themeId, $websiteId, $area);
        if ($pointer === null) {
            $this->printing->warning(__('该主题尚无更新代次。构建并切换请执行：theme:update -t %{1}', [$themeName]));
            return;
        }
        $this->printing->note(__('当前代次：%{1}', [(string)($pointer['current'] ?? '-')]));
        $this->printing->note(__('回滚目标：%{1}', [(string)(($pointer['previous'] ?? '') !== '' ? $pointer['previous'] : '-')]));
        $this->printing->note(__('epoch：%{1}', [(string)($pointer['epoch'] ?? 0)]));

        $batches = $service->listBatches($themeId, $websiteId, $area, 50);
        if ($batches === []) {
            return;
        }
        $this->printing->note(__('代次列表：'));
        foreach ($batches as $batch) {
            $batchId = (string)($batch[ThemeUpdateBatch::schema_fields_BATCH_ID] ?? '');
            $status = (string)($batch[ThemeUpdateBatch::schema_fields_STATUS] ?? '');
            $created = (string)($batch[ThemeUpdateBatch::schema_fields_CREATE_TIME] ?? '');
            $files = (int)($batch[ThemeUpdateBatch::schema_fields_FILE_COUNT] ?? 0);
            $mark = $batchId !== '' && $batchId === (string)($pointer['current'] ?? '') ? ' *' : '';
            $this->printing->note(\sprintf('  %s  %-10s files=%-6d %s%s', $batchId, $status, $files, $created, $mark));
        }
    }

    /** @return array{current:string,previous:string,epoch:int}|null */
    private function currentPointer(int $themeId, int $websiteId, string $area): ?array
    {
        /** @var ThemeUpdatePointer $pointer */
        $pointer = ObjectManager::getInstance(ThemeUpdatePointer::class);
        $pointer->reset()->clearQuery()
            ->where(ThemeUpdatePointer::schema_fields_WEBSITE_ID, $websiteId)
            ->where(ThemeUpdatePointer::schema_fields_THEME_ID, $themeId)
            ->where(ThemeUpdatePointer::schema_fields_AREA, $area)
            ->find()->fetch();

        return $pointer->getCurrentBatchId() === '' ? null : $pointer->toState();
    }
}
