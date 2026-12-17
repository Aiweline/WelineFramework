<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Framework\Cron;

use Weline\Framework\Cache\Console\Cache\ComplicateGc as ComplicateGcCommand;
use Weline\Framework\Manager\ObjectManager;
use Weline\Cron\CronTaskHostLoadExemptInterface;

/**
 * 模板编译产物（generated/complicate）磁盘回收定时任务。
 *
 * 与 cache:complicategc 共用同一套扫描/删除/去重/孤儿字节码逻辑；
 * 之前该命令只能手动执行，产物树只增不减（实测 prod 1.5G）。
 * 每 6 小时执行：保留 6 小时窗口 + 按内容硬链接去重 + 清理孤儿 opcache 字节码。
 */
class ComplicateGc implements CronTaskInterface, CronTaskHostLoadExemptInterface
{
    public function name(): string
    {
        return __('模板编译产物回收');
    }

    public function execute_name(): string
    {
        return 'complicate_gc';
    }

    public function tip(): string
    {
        return __('对 generated/complicate 执行 cache:complicateGc 同等回收：保留最近 6 小时产物、按内容硬链接去重、清理孤儿 opcache_file_cache 字节码。执行频率：每 6 小时。');
    }

    public function cron_time(): string
    {
        return '23 */6 * * *';
    }

    public function execute(): string
    {
        /** @var ComplicateGcCommand $command */
        $command = ObjectManager::getInstance(ComplicateGcCommand::class);
        $command->execute(['--purge', '--dedupe', '--bin-gc'], []);

        return __('模板编译产物回收完成（keep=6h + dedupe + bin-gc）。');
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 10;
    }

    /**
     * 主机高负载 shed 豁免：模板编译产物 GC 属轻量清理任务，必须跑。
     */
    public function isHostLoadExempt(): bool
    {
        return true;
    }
}
