<?php

declare(strict_types=1);

namespace Weline\Framework\Compilation;

/**
 * 编译/发布目录锁在超时内不可用。
 *
 * D-FW-E（2026-11-28 生产实证）：CDN FPC 策略同步作业的网络调用远超 1s 锁等待，
 * 重叠重试互相在锁上自杀形成僵尸循环。锁超时对调用方的正确语义往往是
 * 「另一个实例正在做同一份工作」——需要可类型判定的异常（而不是 message 串匹配）
 * 才能可靠收敛为合并空操作，而不是被当作执行失败进入零退避重试。
 */
final class CompileLockTimeoutException extends \RuntimeException
{
    public function __construct(
        private readonly string $lockFile,
        private readonly int $timeoutMilliseconds,
        private readonly string $lockMode,
        private readonly string $holderDescription,
    ) {
        parent::__construct(
            "Timed out after {$timeoutMilliseconds}ms waiting for {$lockMode} framework compile lock: {$lockFile}. {$holderDescription}.",
        );
    }

    public function lockFile(): string
    {
        return $this->lockFile;
    }

    public function timeoutMilliseconds(): int
    {
        return $this->timeoutMilliseconds;
    }

    public function lockMode(): string
    {
        return $this->lockMode;
    }

    public function holderDescription(): string
    {
        return $this->holderDescription;
    }
}
