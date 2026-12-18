<?php

declare(strict_types=1);

namespace Weline\Server\Service;

/**
 * Decide when an accepted client connection should be force-closed for idle /
 * write-stall reasons. Extracted so HTTP/1.1 and HTTP/2 share one policy:
 * never wait forever on a half-open or stalled peer.
 *
 * Important: keep-alive "activity" (PINGs, empty SSL reads, control frames) must
 * NOT reset the write-stall clock. Callers pass $progressIdleSec based on real
 * response-byte progress (socket write or H2 pending-response drain).
 */
final class WorkerConnectionIdlePolicy
{
    public const ACTION_KEEP = 'keep';
    public const ACTION_CLOSE_IDLE = 'close_idle';
    public const ACTION_CLOSE_STALL = 'close_stall';

    /**
     * Ecommerce storefront defaults: prefer fast fail over long reuse.
     * Keep-Alive ~45s reuses pages; write-stall ~20s unblocks pending assets.
     */
    public const DEFAULT_KEEP_ALIVE_SEC = 45;
    public const DEFAULT_WRITE_STALL_SEC = 20;
    public const DEFAULT_TIMEOUT_CHECK_INTERVAL_SEC = 3;
    /**
     * In-flight requests legitimately spend tens of seconds rendering SSR
     * (upstream proxy_read_timeout is 90s). Keeping the stall ceiling above
     * that budget prevents the Worker from cutting valid cold renders and
     * leaving nginx with "upstream prematurely closed connection".
     */
    public const DEFAULT_ACTIVE_REQUEST_STALL_SEC = 120;

    public static function decide(
        float $idleSec,
        float $keepAliveTimeoutSec,
        float $writeStallTimeoutSec,
        bool $hasBufferedOrPendingResponse,
        bool $hasActiveRequestWork = false,
        ?float $progressIdleSec = null,
        bool $gracefulDrain = false,
        ?float $activeRequestStallTimeoutSec = null,
    ): string {
        $keepAliveTimeoutSec = \max(1.0, $keepAliveTimeoutSec);
        $writeStallTimeoutSec = \max(1.0, $writeStallTimeoutSec);
        $activeRequestStallTimeoutSec = \max(
            self::DEFAULT_ACTIVE_REQUEST_STALL_SEC,
            $activeRequestStallTimeoutSec ?? self::DEFAULT_ACTIVE_REQUEST_STALL_SEC
        );
        $progressIdleSec = $progressIdleSec ?? $idleSec;

        // A draining Worker already has a bounded hard deadline. Closing an
        // admitted H2 response on the shorter steady-state stall timer can
        // truncate streams that are still moving through TLS flow control.
        if ($gracefulDrain && ($hasBufferedOrPendingResponse || $hasActiveRequestWork)) {
            return self::ACTION_KEEP;
        }

        if ($hasBufferedOrPendingResponse) {
            return $progressIdleSec >= $writeStallTimeoutSec
                ? self::ACTION_CLOSE_STALL
                : self::ACTION_KEEP;
        }

        if ($hasActiveRequestWork) {
            // In-flight request with no response bytes yet: abort on a real
            // progress stall (not keep-alive/PING activity), but allow the full
            // SSR budget instead of truncating cold renders at the keep-alive
            // window. The nginx proxy_read_timeout (90s) still bounds clients.
            return $progressIdleSec >= \max(
                $keepAliveTimeoutSec,
                $writeStallTimeoutSec,
                $activeRequestStallTimeoutSec
            )
                ? self::ACTION_CLOSE_STALL
                : self::ACTION_KEEP;
        }

        return $idleSec >= $keepAliveTimeoutSec
            ? self::ACTION_CLOSE_IDLE
            : self::ACTION_KEEP;
    }
}
