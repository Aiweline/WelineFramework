<?php

declare(strict_types=1);

namespace Weline\Framework\Service\Warmup;

/**
 * 启动预热任务注册表（进程内）。
 *
 * 各模块通过事件 `Weline_Framework_Warmup::register_tasks` 观察者注册自己的任务，
 * `warmup:prime` / `server:start` 前置统一调度，框架不硬编码业务模块。
 */
final class WarmupTaskRegistry
{
    /** @var array<string, WarmupTaskInterface> */
    private static array $tasks = [];

    public static function add(WarmupTaskInterface $task): void
    {
        self::$tasks[$task->name()] = $task;
    }

    /** @return array<string, WarmupTaskInterface> */
    public static function all(): array
    {
        return self::$tasks;
    }

    public static function clear(): void
    {
        self::$tasks = [];
    }

    /** 触发模块注册（幂等；同一进程内多次调用不会重复注册同名任务）。 */
    public static function discover(): void
    {
        try {
            $events = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Event\EventsManager::class);
            $events->dispatch('Weline_Framework_Warmup::register_tasks');
        } catch (\Throwable) {
            // 注册失败不阻塞；调用方拿到空表即不做预热
        }
    }
}
