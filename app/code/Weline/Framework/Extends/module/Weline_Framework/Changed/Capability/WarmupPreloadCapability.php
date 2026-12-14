<?php

declare(strict_types=1);

namespace Weline\Framework\Extends\Module\Weline_Framework\Changed\Capability;

use Weline\Framework\Event\Changed\ChangedCapabilityInterface;
use Weline\Framework\Event\Changed\InvalidationEffect;
use Weline\Framework\Event\ResourceChange\ResourceChange;

/**
 * Changed 监听：主题运行时代次被清除等场景 → 异步重建 worker 启动产物（preload）。
 *
 * 只负责「触发」，构建在独立进程里跑（warmup:prime），不阻塞当前请求。
 */
final class WarmupPreloadCapability implements ChangedCapabilityInterface
{
    public function code(): string
    {
        return 'warmup_preload';
    }

    public function description(): string
    {
        return 'Worker 启动产物（preload）变更后异步重建';
    }

    public function supportedEffects(): array
    {
        return [
            InvalidationEffect::CODE_THEME_RUNTIME_CLEAR,
        ];
    }

    public function execute(InvalidationEffect $effect, ResourceChange $change): void
    {
        $this->spawnPrime();
    }

    /** 异步拉起 warmup:prime（脱离当前进程，不等待结果）。 */
    private function spawnPrime(): void
    {
        try {
            $cmd = \escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(\BP . 'bin/w') . ' warmup:prime';
            if (\PHP_OS_FAMILY === 'Windows') {
                $handle = \popen('start /B ' . $cmd, 'r');
                if (\is_resource($handle)) {
                    \pclose($handle);
                }

                return;
            }
            // 后台派生：shell 立即返回，子进程由 init 接管。
            \exec($cmd . ' >> ' . \escapeshellarg(\BP . 'var/log/warmup-preload.log') . ' 2>&1 &');
        } catch (\Throwable) {
            // 触发失败不影响 Changed 主流程
        }
    }
}
