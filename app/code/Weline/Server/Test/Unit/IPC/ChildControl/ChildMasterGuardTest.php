<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\IPC\ChildControl;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ChildControl\ChildMasterGuard;
use Weline\Server\Service\MasterLeaseManager;

/**
 * A healthy child must not die on a single transient "credential record
 * missing" observation while the Master rewrites the credential ledger;
 * persistent loss and real orphan signals still retire it immediately.
 */
final class ChildMasterGuardTest extends TestCase
{
    private function makeGuard(string $reason, bool $authorized = false, float $interval = 0.0): ChildMasterGuard
    {
        $leaseManager = new class($reason, $authorized) extends MasterLeaseManager {
            public function __construct(private string $reason, private bool $authorized)
            {
            }

            public function validateProtectedChildCredential(
                string $leaseFile,
                string $instance,
                int $masterPid,
                int $masterEpoch,
                string $masterToken,
                bool $requireFreshness = true,
            ): array {
                return [
                    'authorized' => $this->authorized,
                    'reason' => $this->reason,
                    'transient_owner_unknown' => false,
                ];
            }
        };

        return new ChildMasterGuard(
            masterPid: 4242,
            leaseFile: '/tmp/child-master-guard-test.json',
            masterToken: \str_repeat('a', 64),
            selfTag: 'Dispatcher:8088',
            instance: 'default',
            masterEpoch: 1,
            checkIntervalSec: $interval,
            leaseManager: $leaseManager,
        );
    }

    public function testCredentialRecordMissingIsRetriedBeforeExit(): void
    {
        $guard = $this->makeGuard('Managed-child credential record missing for this PID.');

        self::assertFalse($guard->shouldExit(true), '1st transient miss must not exit');
        self::assertFalse($guard->shouldExit(true), '2nd transient miss must not exit');
        self::assertTrue($guard->shouldExit(true), '3rd consecutive miss must exit (fail closed)');
        self::assertStringContainsString('credential record missing', $guard->getLastExitReason());
    }

    public function testHardOrphanReasonStillExitsImmediately(): void
    {
        $guard = $this->makeGuard('Master lease is not running.');

        self::assertTrue($guard->shouldExit(true));
    }

    public function testAuthorizedObservationResetsRetryStreak(): void
    {
        $leaseManager = new class extends MasterLeaseManager {
            public bool $authorized = false;

            public function validateProtectedChildCredential(
                string $leaseFile,
                string $instance,
                int $masterPid,
                int $masterEpoch,
                string $masterToken,
                bool $requireFreshness = true,
            ): array {
                return [
                    'authorized' => $this->authorized,
                    'reason' => $this->authorized
                        ? ''
                        : 'Managed-child credential record missing for this PID.',
                    'transient_owner_unknown' => false,
                ];
            }
        };
        $guard = new ChildMasterGuard(
            masterPid: 4242,
            leaseFile: '/tmp/child-master-guard-test.json',
            masterToken: \str_repeat('a', 64),
            selfTag: 'Dispatcher:8088',
            instance: 'default',
            masterEpoch: 1,
            checkIntervalSec: 0.0,
            leaseManager: $leaseManager,
        );

        self::assertFalse($guard->shouldExit(true));
        self::assertFalse($guard->shouldExit(true));
        $leaseManager->authorized = true;
        self::assertFalse($guard->shouldExit(true), 'authorized check must clear the streak');
        $leaseManager->authorized = false;
        self::assertFalse($guard->shouldExit(true), 'streak restarts from 1 after an authorized check');
        self::assertFalse($guard->shouldExit(true));
        self::assertTrue($guard->shouldExit(true));
    }
}
