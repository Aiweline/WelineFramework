<?php

declare(strict_types=1);

namespace Weline\Framework\Database\Connection\Pool;

use PDO;

/**
 * A single, strictly bounded checkout from ConnectionPool.
 *
 * The lease is the ownership token; keeping a bare PDO reference does not
 * extend the checkout. release()/discard() and destruction are idempotent.
 */
final class ConnectionLease
{
    private const STATE_ACTIVE = 0;
    private const STATE_RELEASED = 1;
    private const STATE_DISCARDED = 2;

    private int $state = self::STATE_ACTIVE;

    /** @var \WeakReference|null WeakReference<\Fiber> */
    private readonly ?\WeakReference $ownerFiberRef;

    /** @internal Construct leases through ConnectionPool::acquire(). */
    public function __construct(
        private readonly PDO $connection,
        private readonly string $poolKey,
        private readonly string $ownerKey,
        private readonly int $leaseToken,
        ?\Fiber $ownerFiber = null,
    ) {
        // 必须弱引用：ConnectionFactory 以 Fiber 为键把 connector 存进静态
        // WeakMap，而 connector 持有本 lease——若 lease 强引用回 Fiber，
        // 静态 WeakMap 根到 Fiber 形成强可达链，Fiber 终止后永不 GC，
        // connector/PDO 随之永生，连接池 reapAbandonedOwners 兜底整体失效
        // （WLS master MySQL 连接泄漏根因，2026-12-14 fcdcmotor 实测击穿
        // max_connections=160）。弱引用后 Fiber 终止即被 GC，connector 释放、
        // lease 析构自然归还连接，形成自愈闭环。
        $this->ownerFiberRef = $ownerFiber instanceof \Fiber ? \WeakReference::create($ownerFiber) : null;
    }

    /**
     * True when the owning fiber has terminated without releasing the lease.
     * A suspended-but-live fiber still owns the connection; only a dead one
     * may be taken over.
     */
    public function isOwnerFiberDead(): bool
    {
        if ($this->ownerFiberRef === null) {
            return false;
        }

        $fiber = $this->ownerFiberRef->get();
        // Fiber 已被 GC 等同已死：它不可能再被调度，名下连接必须允许接管。
        if (!$fiber instanceof \Fiber) {
            return true;
        }

        return $fiber->isTerminated();
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }

    public function isActive(): bool
    {
        return $this->state === self::STATE_ACTIVE;
    }

    public function release(): void
    {
        if (!$this->transitionTo(self::STATE_RELEASED)) {
            return;
        }

        ConnectionPool::releaseLease($this);
    }

    public function discard(): void
    {
        if (!$this->transitionTo(self::STATE_DISCARDED)) {
            return;
        }

        ConnectionPool::discardLease($this);
    }

    /** @internal Pool lifecycle cleanup invalidates a retained owner token. */
    public function finalizeFromPool(bool $discarded): void
    {
        $this->transitionTo($discarded ? self::STATE_DISCARDED : self::STATE_RELEASED);
    }

    /** @internal Immutable pool identity captured at checkout time. */
    public function getPoolKey(): string
    {
        return $this->poolKey;
    }

    /** @internal Request/Fiber owner identity captured at checkout time. */
    public function getOwnerKey(): string
    {
        return $this->ownerKey;
    }

    public function isOwnedByCurrentOwner(): bool
    {
        $current = ConnectionPool::currentOwnerKey();
        if ($this->ownerKey === $current) {
            return true;
        }
        // 主进程上下文只有在「持有租约的 Fiber 已终止」时才允许接管：
        // WLS 下请求 Fiber 会在 FPC/共享缓存等让出点挂起，此时它仍活着并持有连接，
        // 若按 owner 前缀直接下放，主上下文会与挂起请求共用同一条 PDO。
        if (str_starts_with($this->ownerKey, 'fiber:')
            && str_starts_with($current, 'process:')
            && $this->isOwnerFiberDead()) {
            return true;
        }

        return false;
    }

    /** @internal Process-local logical checkout identity. */
    public function getLeaseToken(): int
    {
        return $this->leaseToken;
    }

    private function transitionTo(int $state): bool
    {
        if ($this->state !== self::STATE_ACTIVE) {
            return false;
        }

        $this->state = $state;
        return true;
    }

    private function __clone(): void
    {
    }

    public function __serialize(): array
    {
        throw new \LogicException('ConnectionLease cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        unset($data);
        throw new \LogicException('ConnectionLease cannot be unserialized.');
    }

    public function __destruct()
    {
        $this->release();
    }
}
