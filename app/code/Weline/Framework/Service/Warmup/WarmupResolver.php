<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 启动产物三层解析：内存服务 → 本地文件 → 单飞自补。
 *
 * - 内存/文件命中即用，绝不重复组装；
 * - 都没有时单飞构建（flock），其余等待者等产物出现，超时兜底各自构建；
 * - flush：预热入口（系统更新/启动前）总是构建并写两层。
 */
final class WarmupResolver
{
    public function __construct(
        private readonly WarmupArtifactStore $store,
        private readonly ?WarmupMemoryTier $memory = null,
    ) {
    }

    public static function createDefault(): self
    {
        return new self(WarmupArtifactStore::createDefault(), new WarmupMemoryTier());
    }

    /**
     * @return array<string,mixed>
     */
    public function resolve(WarmupTaskInterface $task, int $waitSeconds = 30): array
    {
        $taskName = $task->name();
        $key = $task->key();

        $fromMemory = $this->memory?->get($taskName, $key);
        if ($fromMemory !== null) {
            return $fromMemory;
        }
        $fromFile = $this->store->get($taskName, $key);
        if ($fromFile !== null) {
            $this->memory?->put($taskName, $key, $fromFile);

            return $fromFile;
        }

        return $this->singleFlight($task, $taskName, $key, $waitSeconds);
    }

    /**
     * 预热入口：构建并写入两层（系统更新收尾 / server:start 前置）。
     *
     * @return array<string,mixed>
     */
    public function prime(WarmupTaskInterface $task): array
    {
        $artifact = $task->build();
        $this->store->put($task->name(), $task->key(), $artifact);
        $this->memory?->put($task->name(), $task->key(), $artifact);
        $this->store->gc($task->name());

        return $artifact;
    }

    /**
     * @return array<string,mixed>
     */
    private function singleFlight(WarmupTaskInterface $task, string $taskName, string $key, int $waitSeconds): array
    {
        $dir = $this->store->taskDir($taskName);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        $lockPath = $dir . \DIRECTORY_SEPARATOR . $key . '.lock';
        $lock = @\fopen($lockPath, 'c');
        if ($lock === false) {
            return $task->build();
        }

        if (\flock($lock, \LOCK_EX | \LOCK_NB)) {
            try {
                // 双查：拿锁前可能别人刚好写完
                $artifact = $this->store->get($taskName, $key);
                if ($artifact === null) {
                    $artifact = $task->build();
                    $this->store->put($taskName, $key, $artifact);
                    $this->memory?->put($taskName, $key, $artifact);
                    $this->store->gc($taskName);
                }

                return $artifact;
            } finally {
                \flock($lock, \LOCK_UN);
                \fclose($lock);
            }
        }

        // 别人在构建：等产物出现，超时兜底自建（不写，避免并发写坏）
        $deadline = \microtime(true) + \max(1, $waitSeconds);
        while (\microtime(true) < $deadline) {
            \usleep(200_000);
            $artifact = $this->store->get($taskName, $key);
            if ($artifact !== null) {
                \fclose($lock);

                return $artifact;
            }
        }
        \fclose($lock);

        return $task->build();
    }
}
