<?php

declare(strict_types=1);

namespace Weline\Server\Console\Runtime\Task;

use Weline\Framework\Console\CommandAbstract;
use Weline\Framework\Console\CommandHelper;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Service\Runtime\ResumableTaskWatchdogHeartbeat;
use Weline\Server\IPC\ChildControl\ChildMasterGuard;
use Weline\Server\IPC\ChildControl\ChildProcessIdentity;
use Weline\Server\IPC\ChildControl\RoleControlHandlerInterface;
use Weline\Server\IPC\ChildControl\SubprocessControlKernel;
use Weline\Server\IPC\ControlMessage;
use Weline\Server\Log\WlsLogger;
use Weline\Server\Runtime\Resumable\RuntimeTaskWatchdog;
use Weline\Server\Service\MasterLeaseManager;
use Weline\Server\Service\Runtime\WorkerProcessLease;

/** Dedicated supervisor process for resumable task Runners. */
final class Watch extends CommandAbstract
{
    private const TICK_MILLISECONDS = 1_000;
    /** Empty-candidate idle backoff upper bound (lease safety; R3 stretch). */
    private const IDLE_TICK_MAX_MILLISECONDS = 60_000;
    private const SHUTDOWN_DRAIN_SECONDS = 30;
    /** 心跳间隔：必须显著小于 ResumableTaskWatchdogHeartbeat::MAX_AGE_SECONDS(5s)。 */
    private const HEARTBEAT_INTERVAL_SECONDS = 2.0;
    /** IPC 服务切片上限：断开检测/重连/SHUTDOWN 响应的最坏延迟。 */
    private const IPC_SERVICE_SLICE_MILLISECONDS = 500;

    public function __construct(
        private readonly RuntimeTaskWatchdog $watchdog,
        private readonly ResumableTaskWatchdogHeartbeat $heartbeat,
    ) {
    }

    public function execute(array $args = [], array $data = []): void
    {
        $daemon = $this->enabled($args['daemon'] ?? false) && !$this->enabled($args['once'] ?? false);
        if (!$daemon) {
            $report = $this->watchdog->tick();
            $this->printer->note(json_encode(get_object_vars($report), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
            return;
        }

        $instanceName = trim($this->stringArgument($args, 'instance-name'));
        if ($instanceName === '') {
            throw new \RuntimeException('Runtime Watchdog requires a WLS instance name.');
        }

        $ownerId = 'runtime-watchdog-' . (getmypid() ?: 0) . '-' . bin2hex(random_bytes(8));
        $shutdown = false;
        $drainStartedAt = null;
        $idleDelayMs = self::TICK_MILLISECONDS;
        $this->registerSignalHandlers($shutdown);
        [$kernel, $masterGuard] = $this->connectToWlsMaster($args, $shutdown);

        // BUG-80 三件死症同源于「整个循环按 tick 退避节奏睡眠」：
        // 1) IPC 最长 60s 不服务——断开检测/重连/SHUTDOWN 命令全部被睡眠吞掉，
        //    flap 被放大成复活记账（master 侧隔离的养料）；
        // 2) 心跳文件新鲜度契约是 5s（ResumableTaskWatchdogHeartbeat::MAX_AGE_SECONDS），
        //    而退避到 60s 时心跳 55/60 时间过期——空闲期 detached 任务 start
        //    大概率被判「Watchdog is not active」拒绝；
        // 3) 重载期 SHUTDOWN 响应最长延迟 60s，drain 窗口与 Master 等待错位。
        // 修复：三类节奏解耦——IPC 每个小切片都服务、心跳固定 2s、
        // 仅 watchdog tick（昂贵的 DB 扫描）保留指数退避。
        $nowMono = self::monotonicSeconds();
        $nextTickAt = $nowMono;
        $nextBeatAt = $nowMono;

        try {
            while (true) {
                if ($kernel !== null) {
                    $kernel->tick();
                    $kernel->flushWrites();
                    if (!$kernel->isConnected() && !$shutdown) {
                        $kernel->reconnect();
                    }
                }
                if ($masterGuard !== null && $masterGuard->shouldExit()) {
                    return;
                }
                if ($shutdown && $drainStartedAt === null) {
                    $this->watchdog->beginShutdownDrain();
                    $drainStartedAt = self::monotonicSeconds();
                }

                $nowMono = self::monotonicSeconds();
                if ($nowMono >= $nextBeatAt) {
                    $this->heartbeat->beat($ownerId, $instanceName);
                    $nextBeatAt = $nowMono + self::HEARTBEAT_INTERVAL_SECONDS;
                }

                if ($nowMono >= $nextTickAt) {
                    try {
                        $report = $this->watchdog->tick();
                        if ($report->inspected > 0) {
                            $idleDelayMs = self::TICK_MILLISECONDS;
                        } else {
                            $idleDelayMs = min(
                                self::IDLE_TICK_MAX_MILLISECONDS,
                                max(self::TICK_MILLISECONDS, $idleDelayMs * 2),
                            );
                        }
                    } catch (\Throwable $throwable) {
                        WlsLogger::error_(
                            'Runtime Watchdog tick failed: '
                            . mb_substr($throwable->getMessage(), 0, 512)
                        );
                        $idleDelayMs = self::TICK_MILLISECONDS;
                    }
                    $nextTickAt = self::monotonicSeconds() + ($idleDelayMs / 1000);
                }

                if ($drainStartedAt !== null
                    && self::monotonicSeconds() >= $drainStartedAt + self::SHUTDOWN_DRAIN_SECONDS) {
                    return;
                }

                // 小切片睡眠：下一次心跳/tick 到期即醒，且不超过 IPC 服务间隔上限。
                $nowMono = self::monotonicSeconds();
                $sleepMs = min(
                    self::IPC_SERVICE_SLICE_MILLISECONDS,
                    max(1, (int)\ceil(($nextBeatAt - $nowMono) * 1000)),
                    max(1, (int)\ceil(($nextTickAt - $nowMono) * 1000)),
                );
                SchedulerSystem::yieldDelay($sleepMs);
            }
        } finally {
            // Avoid a close-triggered reconnect while this command is exiting.
            $shutdown = true;
            $kernel?->sendExited();
            $kernel?->close();
            $this->heartbeat->clearIfOwner($ownerId, $instanceName);
        }
    }

    public function tip(): string
    {
        return __('监督可恢复后台任务 Runner、租约与崩溃恢复');
    }

    public function help(): array|string
    {
        return CommandHelper::formatHelp(
            'runtime:task:watch --daemon|--once',
            $this->tip(),
            ['--daemon' => __('作为持久 Watchdog 进程运行'), '--once' => __('仅执行一次检查')],
            [],
            [],
        );
    }

    private function registerSignalHandlers(bool &$shutdown): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('pcntl_signal')) {
            return;
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        $stop = static function () use (&$shutdown): void {
            $shutdown = true;
        };
        if (defined('SIGINT')) {
            pcntl_signal(SIGINT, $stop);
        }
        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, $stop);
        }
    }

    /**
     * Attach the daemon to the WLS control plane when WLS launched it.
     *
     * Standalone `runtime:task:watch --daemon` remains valid: no control-port
     * means no IPC handshake is attempted. WLS passes the identity arguments
     * below, which lets the generic CLI command participate in register/READY
     * and receive a cooperative SHUTDOWN instead of becoming an invisible
     * child process.
     *
     * @return array{0:?SubprocessControlKernel,1:?ChildMasterGuard}
     */
    private function connectToWlsMaster(array $args, bool &$shutdown): array
    {
        $controlPort = $this->integerArgument($args, 'control-port');
        if ($controlPort <= 0) {
            return [null, null];
        }

        $instanceName = $this->stringArgument($args, 'instance-name', 'default');
        $epoch = $this->integerArgument($args, 'epoch');
        $launchId = $this->stringArgument($args, 'launch-id');
        $processName = $this->stringArgument($args, 'name');
        $workerId = max(1, $this->integerArgument($args, 'worker-id', 1));
        $masterPid = $this->integerArgument($args, 'master-pid');
        $masterLeaseFile = $this->stringArgument($args, 'master-lease-file');
        if ($this->stringArgument($args, 'master-token') !== '') {
            throw new \RuntimeException(
                'Runtime Watchdog --master-token is forbidden; use the protected child ledger.'
            );
        }
        // Processer marks every framework service as child-owned on Windows.
        // Publish getmypid() before the parent opens the credential gate so an
        // ARM64 x64-emulation PID transition cannot leave the launcher PID as
        // the service authority.
        WorkerProcessLease::register($processName, $launchId, $epoch);
        $arguments = $GLOBALS['argv'] ?? \Weline\Framework\Env\WelineEnv::serverOrGlobal('argv', []);
        $masterToken = (new MasterLeaseManager())->resolveProtectedCredentialFromArguments(
            \is_array($arguments) ? $arguments : [],
            $instanceName,
            $masterPid,
            $epoch,
        );
        $controlPort = SubprocessControlKernel::resolveControlPort($instanceName, $controlPort);
        if ($controlPort <= 0) {
            throw new \RuntimeException('Runtime Watchdog cannot resolve the WLS control endpoint.');
        }

        $identity = new ChildProcessIdentity(
            role: 'runtime_watchdog',
            pid: getmypid() ?: 0,
            port: 0,
            workerId: $workerId,
            epoch: $epoch,
            launchId: $launchId,
        );
        // DRAIN 语义（BUG-80）：监督状态全在共享存储（DB/事件账本），排水即
        // 立即交棒——直接回报 DRAINING_COMPLETE，新代 watchdog 接管后监督无缝。
        // 此前沿用 RedirectControlHandler 不认识 DRAIN，Master 排水等待必然超时，
        // watchdog 永远无法纳入 reload 角色清单（代码更新只能整组重启）。
        $drainingReplied = false;
        $handler = new class($shutdown, $drainingReplied) implements RoleControlHandlerInterface {
            public function __construct(
                private bool &$shutdown,
                private bool &$drainingReplied,
            ) {
            }

            public function onMessage(array $message, SubprocessControlKernel $kernel): void
            {
                $type = (string)($message['type'] ?? '');
                if ($type === ControlMessage::TYPE_SHUTDOWN) {
                    $this->shutdown = true;
                    return;
                }
                if ($type === ControlMessage::TYPE_DRAIN && !$this->drainingReplied) {
                    $this->drainingReplied = true;
                    $kernel->sendDrainingComplete('watchdog_supervision_handoff');
                }
            }

            public function onDisconnect(bool $receivedShutdown, SubprocessControlKernel $kernel): void
            {
                if ($receivedShutdown) {
                    WlsLogger::info_('Master 连接断开（已收到 shutdown，不复活）');
                    return;
                }
                WlsLogger::warning_('Master 连接意外断开，控制面已收口，不执行子进程复活。');
                $kernel->reconnect();
            }
        };
        $kernel = new SubprocessControlKernel(
            identity: $identity,
            handler: $handler,
            selfTag: 'RuntimeTaskWatchdog',
            instanceCode: $instanceName,
            helloAuthSecret: $masterToken,
        );
        // Register first, then drain the READY frame with a bounded writable
        // wait. `ControlClient::sendReady()` is intentionally non-blocking;
        // treating one initial non-writable poll as a failed launch made this
        // small daemon exit after REGISTER but before READY under WLS startup
        // concurrency.
        if (!$kernel->connectAndRegister($controlPort, false)) {
            throw new \RuntimeException('Runtime Watchdog cannot register with the WLS Master.');
        }
        if (!$this->sendWlsReady($kernel)) {
            throw new \RuntimeException('Runtime Watchdog cannot publish READY to the WLS Master.');
        }
        WlsLogger::info_("Runtime Watchdog connected to Master IPC on port {$controlPort}");

        return [
            $kernel,
            new ChildMasterGuard(
                masterPid: $masterPid,
                leaseFile: $masterLeaseFile,
                masterToken: $masterToken,
                selfTag: 'RuntimeTaskWatchdog',
                instance: $instanceName,
                masterEpoch: $epoch,
            ),
        ];
    }

    private function sendWlsReady(SubprocessControlKernel $kernel): bool
    {
        $deadline = self::monotonicSeconds() + 3.0;
        while (self::monotonicSeconds() < $deadline) {
            if ($kernel->sendReady()) {
                return true;
            }
            if (!$kernel->isConnected()) {
                return false;
            }
            $kernel->flushWrites();
            $kernel->tick();
            if ($kernel->isConnected() && !$kernel->hasPendingWrites()) {
                // sendReady() already queued and drained within this window.
                return true;
            }
            SchedulerSystem::usleep(10_000);
        }
        return false;
    }

    private static function monotonicSeconds(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }

    private function integerArgument(array $args, string $name, int $default = 0): int
    {
        return (int)$this->stringArgument($args, $name, (string)$default);
    }

    private function stringArgument(array $args, string $name, string $default = ''): string
    {
        foreach ([$name, str_replace('-', '_', $name)] as $key) {
            $value = $args[$key] ?? null;
            if (is_array($value)) {
                $value = end($value);
            }
            if (is_scalar($value)) {
                $value = trim((string)$value);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return $default;
    }

    private function enabled(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }
}
