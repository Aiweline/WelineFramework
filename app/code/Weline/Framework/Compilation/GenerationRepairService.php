<?php

declare(strict_types=1);

namespace Weline\Framework\Compilation;

use Weline\Framework\Manager\ObjectManager;

/**
 * 编译产物自愈（单飞合并 + 冷却限频 + 失败指数退避）：
 *
 * 只允许在控制面（显式 CLI）调用；Web 请求与 Worker 进程内/启动钩子一律不得调用。
 * 架构铁律（2026-12-25 编译风暴根治）：
 * - 非阻塞单飞：拿不到编译目录锁立即返回 reason=in_progress（exit 0 合并跳过），
 *   绝不进入 180s 阻塞锁队列——消除 N 个进程排队串行重编 N 次的「车队效应」。
 * - 冷却窗口：每次编译完成后 MIN_COMPILE_INTERVAL_SECONDS 内的后续 ensure 请求直接合并返回 cooldown。
 * - 失败退避：编译异常或编译后校验失败按 60/120/240/480/900s 指数退避，防止坏源码循环重编打爆 CPU。
 */
final class GenerationRepairService
{
    public const MIN_COMPILE_INTERVAL_SECONDS = 60;
    public const MAX_FAILURE_BACKOFF_SECONDS = 900;

    /** @var callable(string, string): bool */
    private $isValid;

    /** @var callable(string, string): mixed */
    private $compile;

    /** @var callable(string): bool */
    private $tryLock;

    /** @var callable(string): void */
    private $releaseLock;

    private ?string $stateFile;

    /** @var callable(): int */
    private $clock;

    public function __construct(
        ?callable $isValid = null,
        ?callable $compile = null,
        ?callable $tryLock = null,
        ?callable $releaseLock = null,
        ?string $stateFile = null,
        ?callable $clock = null,
    ) {
        $this->isValid = $isValid ?? static function (string $modulesRoot, string $outputDirectory): bool {
            return (new FrameworkCompileManifest())->isPublishedGenerationValid(
                $modulesRoot,
                $outputDirectory,
                \dirname($outputDirectory) . \DIRECTORY_SEPARATOR . 'hooks.php',
            );
        };
        $this->compile = $compile ?? static function (string $modulesRoot, string $outputDirectory): mixed {
            // FrameworkCompiler 有必需依赖，必须走容器解析（无参 new 会 TypeError）。
            return ObjectManager::getInstance(FrameworkCompiler::class)->compile($modulesRoot, $outputDirectory);
        };
        $publisher = new AtomicCompiledFilePublisher();
        $this->tryLock = $tryLock ?? static fn (string $outputDirectory): bool =>
            $publisher->tryAcquireDirectoryLockNowait($outputDirectory, \LOCK_EX);
        $this->releaseLock = $releaseLock ?? static function (string $outputDirectory): void {
            AtomicCompiledFilePublisher::releaseDirectoryLock($outputDirectory);
        };
        $this->stateFile = $stateFile;
        $this->clock = $clock ?? static fn (): int => \time();
    }

    /**
     * @return array{repaired:bool, reason:string, error:?string}
     *   reason ∈ valid | repaired | in_progress | cooldown | compile_failed | post_check_failed
     */
    public function ensure(string $modulesRoot, string $outputDirectory): array
    {
        if (($this->isValid)($modulesRoot, $outputDirectory)) {
            return ['repaired' => false, 'reason' => 'valid', 'error' => null];
        }

        if (!($this->tryLock)($outputDirectory)) {
            return ['repaired' => false, 'reason' => 'in_progress', 'error' => null];
        }

        try {
            // 双检：持锁后再确认一次，前一个持有者刚编译完则直接视为 valid。
            if (($this->isValid)($modulesRoot, $outputDirectory)) {
                return ['repaired' => false, 'reason' => 'valid', 'error' => null];
            }

            $now = (int)($this->clock)();
            $state = $this->readState($outputDirectory);
            if ((int)($state['next_allowed_at'] ?? 0) > $now) {
                return ['repaired' => false, 'reason' => 'cooldown', 'error' => null];
            }

            try {
                ($this->compile)($modulesRoot, $outputDirectory);
            } catch (\Throwable $e) {
                $this->recordFailure($outputDirectory, $now, $state);
                return [
                    'repaired' => false,
                    'reason' => 'compile_failed',
                    'error' => $e->getMessage(),
                ];
            }

            if (($this->isValid)($modulesRoot, $outputDirectory)) {
                $this->writeState($outputDirectory, [
                    'last_completed_at' => $now,
                    'next_allowed_at' => $now + self::MIN_COMPILE_INTERVAL_SECONDS,
                    'consecutive_failures' => 0,
                ]);
                return ['repaired' => true, 'reason' => 'repaired', 'error' => null];
            }

            $this->recordFailure($outputDirectory, $now, $state);
            return ['repaired' => false, 'reason' => 'post_check_failed', 'error' => null];
        } finally {
            ($this->releaseLock)($outputDirectory);
        }
    }

    private function recordFailure(string $outputDirectory, int $now, array $previousState): void
    {
        $failures = (int)($previousState['consecutive_failures'] ?? 0) + 1;
        $shift = \min(4, \max(0, $failures - 1));
        $backoff = \min(self::MAX_FAILURE_BACKOFF_SECONDS, 60 * (2 ** $shift));
        $this->writeState($outputDirectory, [
            'last_completed_at' => (int)($previousState['last_completed_at'] ?? 0),
            'next_allowed_at' => $now + $backoff,
            'consecutive_failures' => $failures,
        ]);
    }

    private function statePath(string $outputDirectory): string
    {
        return $this->stateFile
            ?? (\dirname(rtrim($outputDirectory, '/\\')) . \DIRECTORY_SEPARATOR . '.generation-ensure-state.json');
    }

    /** @return array<string, mixed> */
    private function readState(string $outputDirectory): array
    {
        $path = $this->statePath($outputDirectory);
        if (!\is_file($path)) {
            return [];
        }
        $raw = @\file_get_contents($path);
        if (!\is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = \json_decode($raw, true);
        return \is_array($decoded) ? $decoded : [];
    }

    private function writeState(string $outputDirectory, array $state): void
    {
        $path = $this->statePath($outputDirectory);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $json = \json_encode($state, \JSON_UNESCAPED_SLASHES);
        if (!\is_string($json)) {
            return;
        }
        $tmp = $path . '.tmp.' . \getmypid();
        if (@\file_put_contents($tmp, $json, \LOCK_EX) !== false) {
            @\rename($tmp, $path);
        } else {
            @\unlink($tmp);
        }
    }
}
