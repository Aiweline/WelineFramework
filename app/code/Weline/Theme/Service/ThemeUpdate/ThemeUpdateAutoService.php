<?php

declare(strict_types=1);

namespace Weline\Theme\Service\ThemeUpdate;

use Weline\Framework\Manager\ObjectManager;

/**
 * 自动收敛入口：`theme:update auto` 与发布后 cron 共用。
 *
 * 单一模式（不区分 dev/prod，所有部署环境同一条路径）：有发布脏标记时
 * 构建新代次 → 校验 → 翻指针；无脏标记跳过。
 */
final class ThemeUpdateAutoService
{
    public function __construct(
        private readonly ThemeUpdateBuildService $builder,
        private readonly ThemeUpdateBatchService $batches,
        private readonly ThemeSourceDigest $sourceDigest,
        private readonly ThemeUpdateFlightRunner $flights = new ThemeUpdateFlightRunner(),
    ) {
    }

    /**
     * 按构建输入摘要收敛（跨机器可比，不依赖本机运行态脏标记）：
     *
     * - 摘要 = 当前代次清单记录的摘要、无脏标记、本机有产物 → unchanged，零构建、世代不变；
     * - 旧代次清单没有摘要（空串）只表示元数据缺失，不当成源码变化；无脏标记时保持当前世代；
     * - 摘要相同或旧代次无摘要、但本机缺产物（库从别处复制来）→ materialized：本机补齐当前代次，不换代、世代不变；
     * - 其余（无代次 / 摘要不同 / 有脏标记）→ compiled：增量构建新代次并切换。
     *
     * @return array{ok:bool,outcome:string,reason:string,batch_id:string,epoch:int,source_digest:string}
     */
    public function converge(int $themeId): array
    {
        $digest = $this->sourceDigest->forTheme($themeId);
        $state = $this->batches->pointerState($themeId);
        $current = $state['current'];
        $storedDigest = $current !== '' ? $this->batches->batchSourceDigest($current) : '';
        $unchanged = $current !== ''
            && !ThemeUpdateRuntime::isDirty($themeId)
            && ($storedDigest === $digest || $storedDigest === '');

        if (!$unchanged) {
            // 有标记交给 run（只有源文件标记时按摘要沿用，有发布内容按受影响布局增量）；
            // 无标记而摘要不同（如库从别处复制来）→ 直接增量构建。
            $result = ThemeUpdateRuntime::isDirty($themeId)
                ? $this->run($themeId)
                : $this->buildAndPromote($themeId, []);
            $after = $this->batches->pointerState($themeId);
            if (($result['skipped'] ?? '') === 'unchanged') {
                return $this->convergeResult(true, 'unchanged', '', $after, $digest);
            }
            if (self::fleetOutcome($result) !== 'success') {
                return $this->convergeResult(false, 'failed', 'compile:' . (string)($result['skipped'] ?? 'unknown'), $after, $digest);
            }

            return $this->convergeResult(true, 'compiled', '', $after, $this->batches->batchSourceDigest($after['current']));
        }

        if (ThemeUpdateBatchService::hasLocalArtifacts($current)) {
            $check = $this->builder->checkHeadPackLeaves($themeId);
            if (($check['ok'] ?? false) !== true) {
                return $this->convergeResult(false, 'failed', 'verify_failed_current', $state, $digest);
            }

            return $this->convergeResult(true, 'unchanged', '', $state, $digest);
        }

        $held = $this->flights->hold(
            ThemeUpdateFlight::scopeForTheme($themeId),
            function () use ($themeId, $current, $digest): array {
                $built = $this->builder->build($themeId, [
                    'batch_id' => $current,
                    'materialize' => true,
                    'source_digest' => $digest,
                ]);
                if (($built['manifest']['verify']['ok'] ?? false) !== true) {
                    return ['reason' => 'materialize_verify_failed'];
                }
                $this->batches->realizeCurrentLocally($current);

                return ['reason' => ''];
            }
        );
        $reason = isset($held['skipped']) ? 'materialize_' . $held['skipped'] : (string)$held['reason'];

        return $this->convergeResult($reason === '', $reason === '' ? 'materialized' : 'failed', $reason, $state, $digest);
    }

    /**
     * 被协助方沿用协助方定下的代次：同一批次号、同一世代、同一构建输入。
     *
     * 已是该批次且世代相同 → aligned（零构建）；否则要求本机世代恰好落后一代、
     * 本机输入摘要与协助方一致，才用该批次号增量构建并切换。任何一条不成立都拒绝，
     * 不能把协助方按另一份源码/内容烘的页面装到这里。
     *
     * @return array{ok:bool,outcome:string,reason:string,batch_id:string,epoch:int,source_digest:string}
     */
    public function adopt(int $themeId, string $batchId, int $expectedEpoch, string $expectedDigest): array
    {
        $state = $this->batches->pointerState($themeId);
        if ($state['current'] === $batchId) {
            return $state['epoch'] === $expectedEpoch
                ? $this->convergeResult(true, 'aligned', '', $state, $expectedDigest)
                : $this->convergeResult(false, 'failed', 'epoch_mismatch:' . $state['epoch'] . '!=' . $expectedEpoch, $state, $expectedDigest);
        }
        if ($state['epoch'] + 1 !== $expectedEpoch) {
            return $this->convergeResult(false, 'failed', 'epoch_gap:' . $state['epoch'] . '->' . $expectedEpoch, $state, $expectedDigest);
        }
        $digest = $this->sourceDigest->forTheme($themeId);
        if ($expectedDigest === '' || $digest !== $expectedDigest) {
            return $this->convergeResult(false, 'failed', 'source_mismatch', $state, $digest);
        }

        $held = $this->flights->hold(
            ThemeUpdateFlight::scopeForTheme($themeId),
            function () use ($themeId, $batchId, $digest): array {
                $token = ThemeUpdateRuntime::dirtyToken($themeId);
                $built = $this->builder->build($themeId, ['batch_id' => $batchId, 'source_digest' => $digest]);
                if (($built['manifest']['verify']['ok'] ?? false) !== true) {
                    return ['reason' => 'adopt_verify_failed'];
                }
                $this->batches->promote($batchId);
                if (ThemeUpdateRuntime::dirtyToken($themeId) === $token) {
                    ThemeUpdateRuntime::clearDirty($themeId);
                }

                return ['reason' => ''];
            }
        );
        $after = $this->batches->pointerState($themeId);
        $reason = isset($held['skipped']) ? 'adopt_' . $held['skipped'] : (string)$held['reason'];
        if ($reason === '' && ($after['current'] !== $batchId || $after['epoch'] !== $expectedEpoch)) {
            $reason = 'epoch_mismatch:' . $after['epoch'] . '!=' . $expectedEpoch;
        }

        return $this->convergeResult($reason === '', $reason === '' ? 'adopted' : 'failed', $reason, $after, $digest);
    }

    /**
     * @param array{current:string,previous:string,epoch:int} $state
     * @return array{ok:bool,outcome:string,reason:string,batch_id:string,epoch:int,source_digest:string}
     */
    private function convergeResult(bool $ok, string $outcome, string $reason, array $state, string $digest): array
    {
        return [
            'ok' => $ok,
            'outcome' => $outcome,
            'reason' => $reason,
            'batch_id' => $state['current'],
            'epoch' => $state['epoch'],
            'source_digest' => $digest,
        ];
    }

    /**
     * @return array{
     *   mode:string,
     *   skipped?:string,
     *   batch_id?:string,
     *   state?:array{current:string,previous:string,epoch:int},
     *   report?:array<string,mixed>,
     *   dry_run?:bool
     * }
     */
    public function run(int $themeId, bool $force = false, bool $dryRun = false): array
    {
        if ($themeId < 1) {
            return ['mode' => 'unknown', 'skipped' => 'theme_id_invalid'];
        }

        $scope = ThemeUpdateFlight::scopeForTheme($themeId);
        if (!$dryRun) {
            // 崩溃/GC 残留的旧代次号不能复用（目录已回收 → 构建不完整 → 校验失败）。
            $this->flights->resetIfIdle($scope);
        }
        $dirty = ThemeUpdateRuntime::isDirty($themeId);
        $waiting = $this->flights->activeBatchId($scope) !== '' || $this->flights->tailBatchId($scope) !== '';
        if (!$force && !$dirty && !$waiting) {
            if ($dryRun) {
                return ['mode' => 'batch', 'skipped' => 'no_dirty'];
            }
            // 无变更也要跑消费侧校验：否则「什么都没重建」同样会报成功，
            // 而现网可能正在发一份没有皮肤 CSS 的 head（2026-11-02 事故）。
            $check = $this->builder->checkHeadPackLeaves($themeId);
            if (($check['ok'] ?? false) !== true) {
                return [
                    'mode' => 'batch',
                    'skipped' => 'verify_failed_current',
                    'check' => $check,
                ];
            }

            return ['mode' => 'batch', 'skipped' => 'no_dirty', 'check' => $check];
        }
        if ($dryRun) {
            return [
                'mode' => 'batch',
                'dry_run' => true,
                'skipped' => $dirty ? '' : 'no_dirty',
            ];
        }

        // 失败退避：最近一次构建失败后 N 分钟内不重试，避免每分钟重复失败
        $backoff = $this->backoffState($themeId);
        if ($backoff !== null) {
            return ['mode' => 'batch', 'skipped' => 'backoff', 'retry_at' => $backoff];
        }

        // setup:upgrade 正在写静态树/实体根：本轮跳过（保留脏标记），等它结束后再构建，
        // 否则批次会硬链一份升级中途的半成品快照。
        if (ThemeUpdateBuildService::setupUpgradeInProgress()) {
            return ['mode' => 'batch', 'skipped' => 'setup_upgrade_running'];
        }

        // 只有「源文件可能变了」（setup:upgrade/部署）而无待发布内容：输入摘要没变就沿用当前代次。
        if (!$force && $dirty && !$waiting && ThemeUpdateRuntime::isSourceOnlyDirty($themeId)) {
            $carried = $this->carryOverIfUnchanged($themeId);
            if ($carried !== null) {
                return $carried;
            }
        }

        $buildOptions = [];
        if ($force) {
            // 只有强制才全量：按源码重固化全部页面、主题静态全部覆盖。
            $buildOptions['fresh'] = true;
        } else {
            $dirtyLayouts = ThemeUpdateRuntime::dirtyLayouts($themeId);
            if (empty($dirtyLayouts['all']) && $dirtyLayouts['layouts'] !== []) {
                $buildOptions['layout_targets'] = $dirtyLayouts['layouts'];
            }
        }

        return $this->buildAndPromote($themeId, $buildOptions);
    }

    /**
     * 当前代次的构建输入摘要与现在一致、本机产物在 → 沿用，不建代次、不换世代，只清标记。
     * 摘要不同/无代次/本机缺产物 → null，交给构建。
     *
     * @return array<string,mixed>|null
     */
    private function carryOverIfUnchanged(int $themeId): ?array
    {
        $current = $this->batches->pointerState($themeId)['current'];
        if ($current === '' || !ThemeUpdateBatchService::hasLocalArtifacts($current)) {
            return null;
        }
        $token = ThemeUpdateRuntime::dirtyToken($themeId);
        $digest = $this->sourceDigest->forTheme($themeId);
        if ($this->batches->batchSourceDigest($current) !== $digest) {
            return null;
        }
        $check = $this->builder->checkHeadPackLeaves($themeId);
        if (($check['ok'] ?? false) !== true) {
            return ['mode' => 'batch', 'skipped' => 'verify_failed_current', 'check' => $check];
        }
        if (ThemeUpdateRuntime::dirtyToken($themeId) === $token) {
            ThemeUpdateRuntime::clearDirty($themeId);
        }

        return [
            'mode' => 'batch',
            'skipped' => 'unchanged',
            'batch_id' => $current,
            'source_digest' => $digest,
            'check' => $check,
        ];
    }

    /**
     * @param array<string,mixed> $buildOptions
     * @return array<string,mixed>
     */
    private function buildAndPromote(int $themeId, array $buildOptions): array
    {
        $scope = ThemeUpdateFlight::scopeForTheme($themeId);

        return $this->flights->execute(
            $scope,
            function (string $batchId) use ($themeId, $buildOptions, $scope): array {
                $token = ThemeUpdateRuntime::dirtyToken($themeId);
                $buildOptions['batch_id'] = $batchId;
                $result = $this->builder->build($themeId, $buildOptions);
                $manifest = $result['manifest'] ?? [];
                if (($manifest['verify']['ok'] ?? false) !== true) {
                    // 不清脏标记、不换版本号：这次还没进入下一步。
                    $this->writeBackoff($themeId, 'verify_failed');
                    return [
                        'mode' => 'batch',
                        'batch_id' => $batchId,
                        'skipped' => 'verify_failed',
                    ];
                }
                $moved = ThemeUpdateRuntime::dirtyToken($themeId) !== $token;
                if ($moved) {
                    $this->flights->ensureTail($scope);
                }

                $state = $this->batches->promote($batchId);
                $this->flights->finishProcessing($scope);
                if (ThemeUpdateRuntime::dirtyToken($themeId) === $token) {
                    ThemeUpdateRuntime::clearDirty($themeId);
                    $this->clearBackoff($themeId);
                }

                return [
                    'mode' => 'batch',
                    'batch_id' => $batchId,
                    'state' => $state,
                    'tail_batch_id' => $this->flights->tailBatchId($scope),
                    'layout_targets' => $buildOptions['layout_targets'] ?? [],
                ];
            }
        );
    }

    /**
     * @return list<int> 有待收敛发布的主题ID（升序去重；theme_id 0 非法过滤）
     *
     * `$dir` 仅测试注入用；生产调用不传（默认 var/theme-update/dirty）。
     */
    public static function dirtyThemeIds(?string $dir = null): array
    {
        $dir ??= \dirname(ThemeUpdateRuntime::dirtyFile(1));
        if (!\is_dir($dir)) {
            return [];
        }
        $ids = [];
        foreach ((array)@\scandir($dir) as $file) {
            if (!\is_string($file) || !\preg_match('/^(\d+)\.json$/', $file, $m)) {
                continue;
            }
            $id = (int)$m[1];
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = \array_values($ids);
        \sort($ids);

        return $ids;
    }

    /**
     * fleet-wide 收敛的单主题结果分类（聚合与退出码语义的唯一事实源）：
     *
     * - success：产出并切换了新代次（state 非空是唯一成功判据）；
     * - benign：合理跳过（无脏标/被合并/失败退避中/setup:upgrade 进行中）——不算失败；
     * - failure：其余一切（verify_failed/verify_failed_current/theme_id_invalid/未知返回），
     *   fleet 退出码必须非零——部署卡「播种落袋」硬门依赖此语义。
     *
     * @param array<string,mixed> $result run() 的返回
     * @return 'success'|'benign'|'failure'
     */
    public static function fleetOutcome(array $result): string
    {
        if ((array)($result['state'] ?? []) !== []) {
            return 'success';
        }

        return match ((string)($result['skipped'] ?? '')) {
            'no_dirty', 'unchanged', 'coalesced', 'backoff', 'setup_upgrade_running' => 'benign',
            default => 'failure',
        };
    }

    /** 退避默认分钟数。 */
    private const BACKOFF_MINUTES = 5;

    private static function backoffFile(int $themeId): string
    {
        return \Weline\Framework\App\Env::scopedVarPath('theme-update/backoff/' . max(0, $themeId) . '.json');
    }

    /** 退避未过期时返回重试时间，否则 null。 */
    private function backoffState(int $themeId): ?string
    {
        $file = self::backoffFile($themeId);
        if (!is_file($file)) {
            return null;
        }
        $decoded = json_decode((string)@file_get_contents($file), true);
        $retryAt = is_array($decoded) ? (string)($decoded['retry_at'] ?? '') : '';
        $ts = $retryAt !== '' ? strtotime($retryAt) : false;
        if ($ts === false || $ts <= time()) {
            @unlink($file);
            return null;
        }

        return $retryAt;
    }

    private function writeBackoff(int $themeId, string $reason): void
    {
        $file = self::backoffFile($themeId);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($file, (string)json_encode([
            'reason' => $reason,
            'retry_at' => date('c', time() + self::BACKOFF_MINUTES * 60),
        ], JSON_UNESCAPED_UNICODE));
    }

    private function clearBackoff(int $themeId): void
    {
        $file = self::backoffFile($themeId);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
