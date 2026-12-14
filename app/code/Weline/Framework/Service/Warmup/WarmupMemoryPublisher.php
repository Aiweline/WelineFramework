<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 把文件层产物发布到内存服务（WLS 启动前置；不构建、不阻塞）。
 */
final class WarmupMemoryPublisher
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
     * 发布已注册任务在文件层中已有的最新产物。
     *
     * @return array{published:int,skipped:int}
     */
    public function publishExisting(): array
    {
        $published = 0;
        $skipped = 0;
        foreach (WarmupTaskRegistry::all() as $task) {
            $artifact = $this->store->get($task->name(), $task->key());
            if ($artifact === null) {
                $skipped++;
                continue;
            }
            if ($this->memory !== null && $this->memory->put($task->name(), $task->key(), $artifact)) {
                $published++;
            } else {
                $skipped++;
            }
        }

        return ['published' => $published, 'skipped' => $skipped];
    }
}
