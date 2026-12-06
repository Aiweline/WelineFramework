<?php

declare(strict_types=1);

namespace Weline\Framework\System\Process;

/**
 * proc_open 资源的防僵尸卫士（D-FW-28 批一）。
 *
 * ## 背景定罪（PHP 8.4.27 源码级）
 *
 * PHP 的 `proc_open_rsrc_dtor` 在 GC 释放 proc 资源时只做**单次 WNOHANG**
 * 非阻塞 waitpid：若子进程此刻仍活着，waitpid 返回 0，进程句柄被永久
 * 丢弃——子进程之后退出即成为**永远不可收割的僵尸**（本地复现
 * YES-ZOMBIE 实证）。而 `proc_close` 语义相反：
 *   - 子进程已死（含僵尸态）：瞬间收割返回退出码（实测 ~0ms）；
 *   - 子进程仍活：**阻塞等待子进程退出**（实测 1.5s 寿命子进程阻塞 1.55s）。
 *
 * 因此「拿到 pid 就弃置资源」的写法（Cron/Helper/Process.php 曾有的
 * 「不要 proc_close，让进程继续运行」误解）会量产僵尸：proc_close 从不
 * 杀死进程——它只 wait/reap。
 *
 * ## 本卫士契约
 *
 * 包装 proc_open 资源与其 pipes，保证析构时**必然收割**：
 *   1. 子进程已退出/已是僵尸 → proc_close 瞬间收割（PHP 8.3+ waitpid_cached
 *      保证不重复消耗退出码语义）；
 *   2. 子进程仍活 → 先给可配置的优雅退出窗口（terminateGraceMs，默认 200ms），
 *      到期仍活则 proc_terminate(SIGTERM) 后收割；
 *   3. 显式 `markDetached()` 的句柄——子进程被设计为脱离父子关系长存
 *      （如 posix_detached_spawn / nohup 拉起的常驻进程）：析构**不**
 *      terminate、不阻塞，只做一次非阻塞检查收割已退出的，活的放弃收割
 *      并由调用方的 detached 机制负责（fork+setsid 脱离后本就由 init 收）。
 *
 * 调用方也可以选择 `close()` 主动收尾（阻塞等子进程退出，返回退出码），
 * 此时析构不再重复动作。
 *
 * 注意：本卫士不是「替你管理进程生命周期」的全家桶——它只消灭
 * 「丢柄=永久僵尸」这个缺陷类别。主动 kill/terminate 仍是调用方责任。
 */
final class ProcHandle
{
    /** @var resource|null */
    private $proc;

    /** @var array<int, resource> */
    private array $pipes;

    /** 优雅退出窗口（毫秒）：到期仍活的子进程将被 SIGTERM。可用 env 覆盖。 */
    private int $terminateGraceMs;

    /** 显式 detached 标记：析构不 terminate、不阻塞等待。 */
    private bool $detached = false;

    /** 是否已通过 close()/detach() 收尾，析构幂等。 */
    private bool $finished = false;

    /**
     * @param resource $proc proc_open 返回的进程资源
     * @param array<int, resource> $pipes proc_open 的 pipes 数组（可按引用传入后自行管理）
     * @param int|null $terminateGraceMs null=读 env wls.prochandle.terminate_grace_ms（默认 200，0=立即 terminate）
     */
    public function __construct($proc, array $pipes = [], ?int $terminateGraceMs = null)
    {
        if (!\is_resource($proc)) {
            throw new \InvalidArgumentException('ProcHandle requires a proc_open resource');
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        if ($terminateGraceMs !== null) {
            $this->terminateGraceMs = \max(0, $terminateGraceMs);
        } else {
            $env = \getenv('WELINE_PROCHANDLE_TERMINATE_GRACE_MS');
            $this->terminateGraceMs = \is_numeric($env) ? \max(0, (int)$env) : 200;
        }
    }

    /**
     * 工厂：直接包装一次 proc_open 调用，spawn 失败返回 null。
     *
     * @param array<int, array{0:string,1:string}|array{0:string,1:string,2:string}> $descriptors
     * @param array<int, resource>|null $pipes
     * @param array<string, mixed> $options
     */
    public static function open(array|string $command, array $descriptors, ?array &$pipes = null, ?string $cwd = null, ?array $env = null, array $options = [], ?int $terminateGraceMs = null): ?self
    {
        $pipes = [];
        $lastError = null;
        \set_error_handler(static function (int $type, string $msg) use (&$lastError): bool {
            $lastError = $msg;
            return true;
        });
        try {
            $proc = \proc_open($command, $descriptors, $pipes, $cwd, $env, $options);
        } finally {
            \restore_error_handler();
        }
        if (!\is_resource($proc)) {
            return null;
        }
        return new self($proc, $pipes, $terminateGraceMs);
    }

    /** 原始 proc 资源（供 proc_get_status/proc_terminate/proc_close 使用）。@return resource|null */
    public function proc()
    {
        return $this->finished ? null : $this->proc;
    }

    /** @return array<int, resource> */
    public function pipes(): array
    {
        return $this->pipes;
    }

    /** proc_get_status 直通。 */
    public function status(): array
    {
        if ($this->finished || !\is_resource($this->proc)) {
            return ['running' => false, 'exitcode' => -1, 'cached' => true];
        }
        return (array)\proc_get_status($this->proc);
    }

    public function isRunning(): bool
    {
        return !empty($this->status()['running']);
    }

    public function pid(): int
    {
        return (int)($this->status()['pid'] ?? 0);
    }

    /**
     * 标记为 detached 语义：子进程设计为脱离父子关系长存。
     * 析构时只非阻塞收割已退出的，绝不 terminate、绝不阻塞等待。
     */
    public function markDetached(): self
    {
        $this->detached = true;
        return $this;
    }

    /** 关闭单个 pipe（按 fd 号），幂等。 */
    public function closePipe(int $fd): void
    {
        if (isset($this->pipes[$fd]) && \is_resource($this->pipes[$fd])) {
            @\fclose($this->pipes[$fd]);
        }
        unset($this->pipes[$fd]);
    }

    /** 关闭全部仍开着的 pipes，幂等。 */
    public function closeAllPipes(): void
    {
        foreach ($this->pipes as $fd => $pipe) {
            if (\is_resource($pipe)) {
                @\fclose($pipe);
            }
        }
        $this->pipes = [];
    }

    /**
     * 主动收尾：关闭 pipes + proc_close（**阻塞**直到子进程退出）。
     * 返回退出码（PHP 8.3+ 语义，signal 终止时可能为 -1）。
     */
    public function close(): int
    {
        if ($this->finished) {
            return -1;
        }
        $this->finished = true;
        $this->closeAllPipes();
        if (!\is_resource($this->proc)) {
            return -1;
        }
        $rc = @\proc_close($this->proc);
        $this->proc = null;
        return \is_int($rc) ? $rc : -1;
    }

    /**
     * 析构兜底：消灭「丢柄=永久僵尸」。
     *
     * 路径决策：
     *  - 已 finished → 无操作；
     *  - detached → 非阻塞看一眼，死了就收割，活着放弃（不 terminate）；
     *  - 普通：若子进程已死 → proc_close 秒收（不占时间）；
     *    仍活 → terminateGraceMs 窗口内等待自然退出 → 超时 SIGTERM → 收割。
     */
    public function __destruct()
    {
        if ($this->finished || !\is_resource($this->proc)) {
            return;
        }
        $this->finished = true;
        $this->closeAllPipes();

        try {
            $status = \proc_get_status($this->proc);
            if ($this->detached) {
                // 已退出则 proc_close 秒收（不占时间）；仍活则放弃收割，
                // detached 子进程的收割责任在 setsid/init 链。
                if (empty($status['running'])) {
                    @\proc_close($this->proc);
                }
                $this->proc = null;
                return;
            }

            if (!empty($status['running'])) {
                // 给自然退出的优雅窗口（默认 200ms，可配）。
                if ($this->terminateGraceMs > 0) {
                    $deadline = \microtime(true) + ($this->terminateGraceMs / 1000);
                    while (\microtime(true) < $deadline) {
                        \usleep(10_000);
                        $status = \proc_get_status($this->proc);
                        if (empty($status['running'])) {
                            break;
                        }
                    }
                }
                if (!empty($status['running'])) {
                    @\proc_terminate($this->proc);
                }
            }
            // proc_close 对僵尸/已退出子进程瞬间返回；
            // SIGTERM 后的子进程通常毫秒级退出，最坏情况短暂阻塞是收割的正确代价。
            @\proc_close($this->proc);
        } catch (\Throwable) {
            // 析构路径绝不抛出——僵尸防护不能引入新的故障面。
        }
        $this->proc = null;
    }
}
