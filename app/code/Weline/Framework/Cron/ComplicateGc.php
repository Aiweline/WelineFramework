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
 * 与 cache:complicategc 共用同一套单遍按 mtime 删除与孤儿字节码回收逻辑。
 * 自动 cron 不做 --dedupe（逐文件 sha256 读几 GB 内容会卡死磁盘）；按内容去重仅保留手动执行。
 * 每 6 小时执行：单遍保留 6 小时窗口按 mtime 过期删除 + 清理孤儿 opcache 字节码。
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
        return __('单遍按 mtime 回收 generated/complicate：保留最近 6 小时产物，清理孤儿 opcache_file_cache 字节码（不读文件内容、不做哈希去重，防高负载卡死）。执行频率：每 6 小时。');
    }

    public function cron_time(): string
    {
        return '23 */6 * * *';
    }

    public function execute(): string
    {
        /** @var ComplicateGcCommand $command */
        $command = ObjectManager::getInstance(ComplicateGcCommand::class);
        $command->execute(['--purge', '--bin-gc'], []);

        return __('模板编译产物回收完成（单遍 keep=6h mtime 删除 + bin-gc，不读内容）。');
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
