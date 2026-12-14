<?php

declare(strict_types=1);

namespace Weline\Framework\Warmup\Console\Warmup;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandInterface;
use Weline\Framework\Service\Warmup\WarmupMemoryPublisher;
use Weline\Framework\Service\Warmup\WarmupResolver;
use Weline\Framework\Service\Warmup\WarmupTaskRegistry;

/**
 * Worker 启动预热产物：系统更新收尾构建落盘；server:start 前只发布到内存服务。
 *
 *   php bin/w warmup:prime                 # 构建全部已注册任务并写 文件+内存
 *   php bin/w warmup:prime --publish-only  # 只把已有文件产物发布进内存服务（启动前置，不构建）
 */
final class Prime extends CommandAbstract implements CommandInterface
{
    public function tip(): string
    {
        return (string)__('Prime worker startup warmup artifacts (file tier; --publish-only pushes them into the WLS memory service).');
    }

    public function help(): array|string
    {
        return [
            'php bin/w warmup:prime' => (string)__('Build artifacts for all registered warmup tasks and store them (file + memory).'),
            'php bin/w warmup:prime --publish-only' => (string)__('Only publish existing file artifacts into the memory service (used before server:start).'),
        ];
    }

    public function execute(array $args = [], array $data = [])
    {
        WarmupTaskRegistry::discover();
        $tasks = WarmupTaskRegistry::all();
        if ($tasks === []) {
            $this->printer->note((string)__('No warmup tasks registered.'));

            return 0;
        }
        $publishOnly = isset($data['publish-only']) || isset($data['publish_only'])
            || \in_array('--publish-only', $args, true);
        if ($publishOnly) {
            $result = WarmupMemoryPublisher::createDefault()->publishExisting();
            $this->printer->success((string)__('Published %{1}, skipped %{2}', [
                (string)$result['published'],
                (string)$result['skipped'],
            ]));

            return 0;
        }

        $resolver = WarmupResolver::createDefault();
        foreach ($tasks as $task) {
            $startedAt = \microtime(true);
            $artifact = $resolver->prime($task);
            $this->printer->printing(\sprintf(
                '  %s entries=%d ms=%d',
                $task->name(),
                \count($artifact),
                (int)\round((\microtime(true) - $startedAt) * 1000)
            ));
        }
        $this->printer->success((string)__('Warmup artifacts primed: %{1}', [(string)\count($tasks)]));

        return 0;
    }
}
