<?php
declare(strict_types=1);

namespace Weline\Server\Cron;

use Weline\Framework\Cron\CronTaskInterface;
use Weline\Server\Console\Server\WlsErrorScanner as WlsErrorScannerCommand;

/**
 * WLS 错误扫描定时任务
 *
 * 每分钟扫描 var/log/wls 下的关键错误日志，检测 Fatal/ParseError/TypeError 等，
 * 去重后写入 var/log/wls/wls_monitor.log 并触发 CursorSupervisor 自动修复任务。
 */
class WlsErrorScanner implements CronTaskInterface
{
    public function name(): string
    {
        return 'wls_error_scanner';
    }

    public function execute_name(): string
    {
        // 进程/日志身份键：禁止 __()，否则语种切换会导致 collect 撞 UNIQUE_TASK_NAME
        return 'wls_error_scanner';
    }

    public function tip(): string
    {
        return __('扫描 WLS 日志中的 Fatal/ParseError/TypeError 等关键错误，生成修复任务');
    }

    public function cron_time(): string
    {
        // 日志扫描无实时性要求：降为 5 分钟，避免每分钟付一次框架冷启动。
        return '*/5 * * * *';
    }

    public function locked(): bool
    {
        return false;
    }

    public function unlock_timeout(int $minute = 30): int
    {
        return 5;
    }

    public function execute(): string
    {
        $scanner = new WlsErrorScannerCommand();
        $scanner->execute(['v' => false], []);
        return '';
    }
}
