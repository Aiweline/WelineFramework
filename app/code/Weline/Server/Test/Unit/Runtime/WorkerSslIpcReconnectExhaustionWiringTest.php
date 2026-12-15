<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * worker_ssl.php IPC 重连耗尽退出接线测试。
 *
 * 生产事故证据（2026-12-15 pb4a2ecba）：
 *   WorkerExitTrace ipc_unexpected_disconnect pid=550022
 *   last_startup_stage=ipc_connect_failed, ipc_connected=false,
 *   should_exit=false, ipc_draining=false —— 进程 4h+ 不退出也不监听。
 *
 * 对照组 worker.php（2687/2707 行）在重连计数耗尽后关闭监听并退出；
 * worker_ssl.php 缺失 WorkerIpcReconnectPolicy 两处接线，导致 SSL worker
 * 初始 IPC 连接失败 30 次后既不重连也不退出，成为永久僵尸（CPU 空转
 * 加剧 8 核 4 站超卖）。本测试锁死该接线不得再次丢失。
 */
final class WorkerSslIpcReconnectExhaustionWiringTest extends TestCase
{
    private static string $source = '';

    public static function setUpBeforeClass(): void
    {
        self::$source = (string)\file_get_contents(BP . 'app/code/Weline/Server/bin/worker_ssl.php');
        self::assertNotSame('', self::$source, 'worker_ssl.php 必须可读');
    }

    public function testScheduledReconnectExhaustionIsWired(): void
    {
        self::assertStringContainsString(
            'WorkerIpcReconnectPolicy::scheduledReconnectExhausted',
            self::$source,
            'worker_ssl.php 必须接线 WorkerIpcReconnectPolicy::scheduledReconnectExhausted，'
            . '否则重连计数耗尽后 worker 空转不退出（生产僵尸 pid=550022 同款缺陷）。'
        );
    }

    public function testReconnectRearmIsWired(): void
    {
        self::assertStringContainsString(
            'WorkerIpcReconnectPolicy::shouldScheduleReconnect',
            self::$source,
            'worker_ssl.php 必须接线 WorkerIpcReconnectPolicy::shouldScheduleReconnect，'
            . '否则运行期 IPC 断连不会再武装重连计划。'
        );
    }

    public function testExhaustionPathClosesListenerAndDrainsOut(): void
    {
        // 耗尽退出块必须出现在重连循环之后：定位 scheduledReconnectExhausted
        // 之后 2000 字符内必须出现关闭监听与强制排水标记。
        $pos = \strpos(self::$source, 'WorkerIpcReconnectPolicy::scheduledReconnectExhausted');
        self::assertNotFalse($pos, '前置：耗尽判定点必须存在');
        $block = \substr(self::$source, (int)$pos, 2000);
        self::assertStringContainsString(
            'markListenerClosed',
            $block,
            '耗尽退出路径必须关闭监听 socket 并标记 markListenerClosed，'
            . '保证 Master 能补拉新 worker 且本进程不再占端口。'
        );
        self::assertMatchesRegularExpression(
            '/\$shouldExit\s*=\s*true/',
            $block,
            '耗尽退出路径必须置 shouldExit=true 进入排水退出。'
        );
    }

    public function testExhaustionCheckUsesScheduledFlag(): void
    {
        // 与 worker.php 同构：判定点必须先判定 isset($ipcReconnectDueTime)，
        // 否则未武装重连的健康 worker 会被误判耗尽。
        $pos = \strpos(self::$source, 'WorkerIpcReconnectPolicy::scheduledReconnectExhausted');
        self::assertNotFalse($pos);
        $block = \substr(self::$source, (int)$pos, 260);
        self::assertStringContainsString(
            'isset($ipcReconnectDueTime)',
            $block,
            '耗尽判定必须传 isset($ipcReconnectDueTime) 作为 scheduled 标志，与 WorkerIpcReconnectPolicy 契约一致。'
        );
    }
}
