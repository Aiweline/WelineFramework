<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\System\Process;

use PHPUnit\Framework\TestCase;
use Weline\Framework\System\Process\ProcHandle;

/**
 * D-FW-28 批一：proc 收割语义实证转正（复现脚本 /tmp/dfw28-repro 三件套）。
 *
 * 覆盖定罪链的四个承重事实：
 *   1. 丢柄（GC proc 资源、子进程仍活）→ 子进程退出后成僵尸（缺陷A 本体）；
 *   2. proc_close 对已退出子进程瞬间返回（收割路径不占时间）；
 *   3. proc_close 对仍活子进程阻塞等死（所以长存直子绝不能直接 close）；
 *   4. nohup-detach 形态：close 秒回 + 孙进程 ppid=1 由 init 收养（spawn 期脱离正解）。
 *
 * 事实1 是缺陷定罪的实证锚；事实2/3/4 是批一修复方案的设计依据。
 * 仅 POSIX（Windows 无 waitpid/僵尸语义）。
 */
final class ProcReapSemanticsTest extends TestCase
{
    private const DESCRIPTORS = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    protected function setUp(): void
    {
        if (\defined('IS_WIN') ? IS_WIN : \str_starts_with(\PHP_OS_FAMILY, 'Windows')) {
            self::markTestSkipped('POSIX-only reap semantics (no zombies on Windows).');
        }
        foreach (['proc_open', 'proc_close', 'proc_get_status', 'posix_kill'] as $function) {
            if (!\function_exists($function)) {
                self::markTestSkipped('Required function unavailable: ' . $function);
            }
        }
    }

    /**
     * 缺陷A 定罪实证：GC 丢柄时子进程仍活 → 子进程退出后成僵尸。
     * （PHP 8.4 proc_open_rsrc_dtor 仅单次 WNOHANG，活的收不掉即永久丢柄。）
     */
    public function testDroppedHandleOnRunningChildProducesZombie(): void
    {
        $proc = \proc_open(
            [PHP_BINARY, '-r', 'usleep(1200000);'],
            self::DESCRIPTORS,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        $status = \proc_get_status($proc);
        $childPid = (int)$status['pid'];
        self::assertGreaterThan(0, $childPid);

        // 丢柄：不等子进程退出，直接断开一切引用并强制 GC。
        @\fclose($pipes[0]);
        unset($pipes);
        unset($proc);
        \gc_collect_cycles();

        // 等子进程自然退出（1.2s 寿命，给到 3s 余量）。
        $zombieSeen = false;
        $deadline = \hrtime(true) + 3_000_000_000;
        while (\hrtime(true) < $deadline) {
            \usleep(100_000);
            if ($this->probeZombie($childPid)) {
                $zombieSeen = true;
                break;
            }
            if (!$this->pidExists($childPid)) {
                break; // 已被收割或不存在——丢柄假说不成立
            }
        }

        // 清场：我们是父进程，waitpid 收割自己造成的僵尸。
        $this->reapChildIfZombie($childPid);

        self::assertTrue(
            $zombieSeen,
            'GC-dropped handle on a running child must leave a zombie once it exits (defect A anchor).',
        );
    }

    /**
     * proc_close 对已退出（含僵尸态）子进程瞬间返回——卫士收割路径不占时间。
     */
    public function testProcCloseOnExitedChildIsInstant(): void
    {
        $proc = \proc_open(
            [PHP_BINARY, '-r', 'exit(0);'],
            self::DESCRIPTORS,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        @\fclose($pipes[0]);
        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd]) && \is_resource($pipes[$fd])) {
                @\fclose($pipes[$fd]);
            }
        }
        \usleep(400_000); // 保证已退出

        $startedAt = \hrtime(true);
        \proc_close($proc);
        $elapsedMs = (\hrtime(true) - $startedAt) / 1_000_000;

        self::assertLessThan(
            200.0,
            $elapsedMs,
            'proc_close on an exited child must return near-instantly.',
        );
    }

    /**
     * proc_close 对仍活子进程**阻塞等死**——长存直子绝不能直接 close
     * （这就是「弃置句柄」误解的来源，也是 nohup-detach 必须 spawn 期做的原因）。
     */
    public function testProcCloseOnRunningChildBlocksUntilExit(): void
    {
        $proc = \proc_open(
            [PHP_BINARY, '-r', 'usleep(1500000);'],
            self::DESCRIPTORS,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        @\fclose($pipes[0]);
        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd]) && \is_resource($pipes[$fd])) {
                @\fclose($pipes[$fd]);
            }
        }

        $startedAt = \hrtime(true);
        \proc_close($proc);
        $elapsedMs = (\hrtime(true) - $startedAt) / 1_000_000;

        self::assertGreaterThan(
            1000.0,
            $elapsedMs,
            'proc_close on a running child must block until the child exits.',
        );
    }

    /**
     * nohup-detach 正解：shell 秒退 close 瞬时返回 + 孙进程 ppid=1（init 收养）。
     * spawn 期脱离后僵尸从构造上不可能——批一对 MultiStart 的重写依据。
     */
    public function testNohupDetachClosesInstantlyAndReparentsToInit(): void
    {
        $sentinel = \sys_get_temp_dir() . '/weline-nohup-detach-' . \bin2hex(\random_bytes(6));
        $command = 'nohup ' . \escapeshellarg(PHP_BINARY)
            . ' -r ' . \escapeshellarg('usleep(1500000); file_put_contents(' . \var_export($sentinel, true) . ', "1");')
            . ' > /dev/null 2>&1 & echo $!';
        $proc = \proc_open($command, self::DESCRIPTORS, $pipes);
        self::assertIsResource($proc);
        @\fclose($pipes[0]);
        $pidOutput = '';
        if (isset($pipes[1]) && \is_resource($pipes[1])) {
            $pidOutput = \trim((string)\stream_get_contents($pipes[1]));
            @\fclose($pipes[1]);
        }
        if (isset($pipes[2]) && \is_resource($pipes[2])) {
            @\fclose($pipes[2]);
        }

        $startedAt = \hrtime(true);
        \proc_close($proc);
        $elapsedMs = (\hrtime(true) - $startedAt) / 1_000_000;

        $workerPid = \is_numeric($pidOutput) ? (int)$pidOutput : 0;
        try {
            self::assertLessThan(300.0, $elapsedMs, 'close on nohup wrapper shell must be instant.');
            self::assertGreaterThan(0, $workerPid, 'echo $! must yield the worker pid.');

            // worker 存活期间 ppid 必须为 1（shell 已退、init 收养）。
            $ppid = $this->probePpid($workerPid);
            self::assertSame(1, $ppid, 'detached worker must be reparented to init.');

            // 孙进程确实独立存活并完成工作。
            self::assertTrue($this->waitForPath($sentinel, 3.0), 'detached worker must finish its job.');
        } finally {
            if (\is_file($sentinel)) {
                @\unlink($sentinel);
            }
        }
    }

    /**
     * ProcHandle 卫士：析构路径必须收割已退出子进程，不产僵尸。
     */
    public function testProcHandleDestructorReapsExitedChild(): void
    {
        $proc = \proc_open(
            [PHP_BINARY, '-r', 'exit(0);'],
            self::DESCRIPTORS,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        $status = \proc_get_status($proc);
        $childPid = (int)$status['pid'];
        self::assertGreaterThan(0, $childPid);

        $handle = new ProcHandle($proc, $pipes);
        $handle->closeAllPipes();
        \usleep(400_000); // 子进程退出

        // 卫士析构：已退出 → proc_close 秒收。
        unset($handle);
        \gc_collect_cycles();
        \usleep(100_000);

        self::assertFalse(
            $this->probeZombie($childPid),
            'ProcHandle destructor must reap an exited child — no zombie.',
        );
    }

    /**
     * ProcHandle 卫士：detached 标记的仍活子进程析构绝不阻塞、绝不 terminate。
     */
    public function testProcHandleDetachedDestructorNeitherBlocksNorTerminates(): void
    {
        $sentinel = \sys_get_temp_dir() . '/weline-prochandle-detach-' . \bin2hex(\random_bytes(6));
        $proc = \proc_open(
            [PHP_BINARY, '-r', 'usleep(1500000); file_put_contents(' . \var_export($sentinel, true) . ', "1");'],
            self::DESCRIPTORS,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc);
        $status = \proc_get_status($proc);
        $childPid = (int)$status['pid'];

        $handle = (new ProcHandle($proc, $pipes))->markDetached();

        $startedAt = \hrtime(true);
        unset($handle);
        \gc_collect_cycles();
        $elapsedMs = (\hrtime(true) - $startedAt) / 1_000_000;

        try {
            self::assertLessThan(300.0, $elapsedMs, 'detached destructor must never block on a live child.');
            // 子进程未被 terminate：它应当活着完成工作。
            self::assertTrue(
                $this->waitForPath($sentinel, 3.0),
                'detached child must not be terminated by the guard.',
            );
            // 收割（它退出后我们是父进程，负责 wait——用僵尸探测确认或反证）。
            $this->reapChildIfZombie($childPid);
        } finally {
            if (\is_file($sentinel)) {
                @\unlink($sentinel);
            }
        }
    }

    private function pidExists(int $pid): bool
    {
        return @\posix_kill($pid, 0);
    }

    /**
     * 探测僵尸态：macOS/Linux ps 的 stat 含 Z。
     */
    private function probeZombie(int $pid): bool
    {
        $stat = \trim((string)@\shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));

        return $stat !== '' && \str_contains($stat, 'Z');
    }

    private function probePpid(int $pid): int
    {
        $ppid = \trim((string)@\shell_exec('ps -o ppid= -p ' . $pid . ' 2>/dev/null'));

        return \is_numeric($ppid) ? (int)$ppid : -1;
    }

    /**
     * 收割自己造成的僵尸子进程（测试清场）：
     * pcntl_waitpid 仅在父进程上下文有效；无 pcntl 时僵尸随测试进程退出被 init 收。
     */
    private function reapChildIfZombie(int $pid): void
    {
        if (!\function_exists('pcntl_waitpid')) {
            return;
        }
        if ($this->probeZombie($pid)) {
            @\pcntl_waitpid($pid, $status);
        }
    }

    private function waitForPath(string $path, float $timeoutSeconds): bool
    {
        $deadline = \hrtime(true) + (int)\round($timeoutSeconds * 1_000_000_000);
        do {
            if (\is_file($path)) {
                return true;
            }
            \usleep(20_000);
        } while (\hrtime(true) < $deadline);

        return \is_file($path);
    }
}
