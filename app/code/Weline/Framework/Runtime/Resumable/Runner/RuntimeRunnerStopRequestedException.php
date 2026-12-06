<?php

declare(strict_types=1);

namespace Weline\Framework\Runtime\Resumable\Runner;

use RuntimeException;

/**
 * Cooperative stop delivered to a Runner.
 *
 * `kind` distinguishes a user-initiated cancel (terminal business semantics:
 * the work product must be settled as cancelled) from a watchdog/WLS recovery
 * eviction (non-terminal infrastructure semantics: a fresh generation resumes
 * the same work, so the work product must NOT be settled as cancelled).
 */
final class RuntimeRunnerStopRequestedException extends RuntimeException
{
    public function __construct(
        string $message = 'The Runtime Runner received a cooperative stop request.',
        public readonly string $kind = 'cancel',
    ) {
        parent::__construct($message);
    }
}
