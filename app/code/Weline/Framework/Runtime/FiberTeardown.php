<?php

declare(strict_types=1);

namespace Weline\Framework\Runtime;

use Weline\Framework\Context;
use Weline\Framework\Database\ConnectionFactory;
use Weline\Framework\Database\Connection\Pool\ConnectionPool;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\Url;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Session\SessionFactory;
use Weline\Framework\Session\SessionRequestState;

/**
 * Deterministic teardown for a terminated request Fiber.
 *
 * WeakMaps alone are not enough in a persistent Worker: the Worker keeps the
 * Fiber object reachable (activeFibers, locals, retry ledgers), so every
 * Fiber-keyed store keeps the whole request graph alive until the Worker
 * drops the Fiber. This class releases the request graph explicitly, in a
 * fixed order, and only for a Fiber that can no longer run.
 *
 * Classes that keep Fiber-keyed WeakMaps register them through
 * {@see registerStore()} so teardown (and its regression test) can audit that
 * no store retains the dead Fiber. Registration keeps only a WeakReference to
 * the store, never the store or its owner.
 */
final class FiberTeardown
{
    /** @var array<int, \WeakReference<\WeakMap>> */
    private static array $stores = [];

    /** @var list<callable(\Fiber): void> */
    private static array $releasers = [];

    /**
     * Register a Fiber-keyed WeakMap for generic teardown.
     *
     * @param \WeakMap<object, mixed> $store
     * @return \WeakMap<object, mixed> the same store, for inline `??=` use
     */
    public static function registerStore(\WeakMap $store): \WeakMap
    {
        self::$stores[\spl_object_id($store)] = \WeakReference::create($store);

        return $store;
    }

    /**
     * Run before Fiber-keyed stores are dropped, so owners can release
     * process-external leases (FPC build locks) that WeakMap forget would leak.
     *
     * @param callable(\Fiber): void $releaser
     */
    public static function registerReleaser(callable $releaser): void
    {
        self::$releasers[] = $releaser;
    }

    /**
     * Release every request-scoped resource owned by a terminated Fiber.
     *
     * Fail-closed: a suspended or running Fiber still owns live state and must
     * be retired through the Worker's cancellation path first.
     */
    public static function release(\Fiber $fiber): void
    {
        if (!$fiber->isTerminated()) {
            throw new \LogicException(
                'FiberTeardown::release() requires a terminated Fiber; retire it first.'
            );
        }

        // 1. Settle database ownership first: connectors close their leases,
        //    then any remaining owner-scoped PDO/raw checkout is returned.
        try {
            if (\class_exists(ConnectionFactory::class, false)) {
                ConnectionFactory::releaseFiberConnectors($fiber);
            }
        } catch (\Throwable) {
            // Teardown must never abort the remaining releases.
        }
        try {
            if (\class_exists(ConnectionPool::class, false)) {
                ConnectionPool::releaseOwnerConnectionsForFiber($fiber);
            }
        } catch (\Throwable) {
        }

        // 2. Framework request state keyed by the Fiber.
        try {
            ObjectManager::clearRequestScopeForFiber($fiber);
        } catch (\Throwable) {
        }
        if (\class_exists(Context::class, false)) {
            try {
                Context::clearForFiber($fiber);
            } catch (\Throwable) {
            }
        }
        if (\class_exists(HeaderCollector::class, false)) {
            try {
                HeaderCollector::clearForFiber($fiber);
            } catch (\Throwable) {
            }
        }
        if (\class_exists(SessionFactory::class, false)) {
            try {
                SessionFactory::getExistingInstance()?->clearRequestInstancesForFiber($fiber);
            } catch (\Throwable) {
            }
        }
        if (\class_exists(SessionRequestState::class, false)) {
            try {
                SessionRequestState::resetForFiber($fiber);
            } catch (\Throwable) {
            }
        }
        if (\class_exists(Url::class, false)) {
            try {
                Url::clearForFiber($fiber);
            } catch (\Throwable) {
            }
        }

        // 2b. External leases keyed by this Fiber (FPC build lock, ...).
        foreach (self::$releasers as $releaser) {
            try {
                $releaser($fiber);
            } catch (\Throwable $throwable) {
                \error_log('[FiberTeardown] releaser failed: ' . $throwable->getMessage());
            }
        }

        // 3. Every other store that registered itself (Events, Taglib, WLS
        //    pending response state, cookie scope, ...).
        foreach (self::$stores as $id => $reference) {
            $store = $reference->get();
            if (!$store instanceof \WeakMap) {
                unset(self::$stores[$id]);
                continue;
            }
            if (isset($store[$fiber])) {
                try {
                    unset($store[$fiber]);
                } catch (\Throwable) {
                }
            }
        }

        // 4. Native output-buffer layers owned by the dead Fiber: reclaim now
        //    if no peer can observe them, otherwise keep them accounted.
        if (\class_exists(FiberOutputBuffer::class, false)) {
            FiberOutputBuffer::drainDeferredNativeBaselines();
        }

        // 5. No reference to $fiber is retained by this class: the caller owns
        //    the last reference and drops it after this method returns.
    }

    /**
     * True while any registered Fiber-keyed store still retains the Fiber.
     *
     * @internal Leak regression tests and runtime diagnostics.
     */
    public static function hasRetainedKey(\Fiber $fiber): bool
    {
        foreach (self::$stores as $reference) {
            $store = $reference->get();
            if ($store instanceof \WeakMap && isset($store[$fiber])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal Leak regression tests and runtime diagnostics.
     */
    public static function registeredStoreCount(): int
    {
        $live = 0;
        foreach (self::$stores as $reference) {
            if ($reference->get() instanceof \WeakMap) {
                $live++;
            }
        }

        return $live;
    }
}
