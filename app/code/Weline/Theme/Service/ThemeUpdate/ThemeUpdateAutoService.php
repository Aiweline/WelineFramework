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
        private readonly ThemeUpdateFlightRunner $flights = new ThemeUpdateFlightRunner(),
    ) {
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

        $dirtyLayouts = ThemeUpdateRuntime::dirtyLayouts($themeId);
        $buildOptions = [];
        if (empty($dirtyLayouts['all']) && $dirtyLayouts['layouts'] !== []) {
            $buildOptions['layout_targets'] = $dirtyLayouts['layouts'];
        }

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
            'no_dirty', 'coalesced', 'backoff', 'setup_upgrade_running' => 'benign',
            default => 'failure',
        };
    }

    /** 退避默认分钟数。 */
    private const BACKOFF_MINUTES = 5;

    private static function backoffFile(int $themeId): string
    {
        return rtrim((string)BP, '/\\') . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR
            . 'theme-update' . DIRECTORY_SEPARATOR . 'backoff' . DIRECTORY_SEPARATOR . max(0, $themeId) . '.json';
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
