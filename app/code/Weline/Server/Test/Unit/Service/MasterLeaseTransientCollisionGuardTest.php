<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\IPC\ChildControl\ChildMasterGuard;
use Weline\Server\Service\MasterLeaseManager;
use Weline\Server\Service\MasterLeaseRuntimeIdentity;

final class MasterLeaseTransientCollisionGuardTest extends TestCase
{
    /** @var list<string> */
    private array $instances = [];

    protected function tearDown(): void
    {
        foreach ($this->instances as $instance) {
            $path = MasterLeaseManager::pathForInstance($instance);
            @\unlink($path);
            @\unlink(MasterLeaseManager::lockPathForInstance($instance));
            @\rmdir(\dirname($path));
        }
        $this->instances = [];
    }

    public function testRegularNonLinkedFileCollisionIsRetriedWithBackoffAndRecovers(): void
    {
        $now = 9000.0;
        $instance = $this->instance('lease-collision-retry');
        $pid = (int)\getmypid();
        $token = \str_repeat('d', 64);
        $publisher = $this->manager($now);
        $path = $publisher->writeRunning($instance, $pid, 19210, 5, $token);

        $reads = 0;
        $reader = $this->manager($now, static function () use (&$reads, $publisher, $instance, $pid, $token): void {
            ++$reads;
            if ($reads === 1) {
                throw new \RuntimeException('WLS Master lease must be one regular non-linked file.');
            }
        });
        // 通过反射注入 snapshot hook 保持简洁
        $readerWithHook = $this->managerWithHook($now, static function () use (&$reads, $publisher, $instance, $pid, $token): void {
            ++$reads;
            if ($reads === 1) {
                throw new \RuntimeException('WLS Master lease must be one regular non-linked file.');
            }
        });
        unset($reader);

        $t0 = microtime(true);
        $result = $readerWithHook->validateRunningLease($path, $instance, $pid, 5, $token, 19210, true);
        $elapsedMs = (microtime(true) - $t0) * 1000;

        self::assertTrue($result['authorized'], (string)$result['reason']);
        self::assertSame(2, $reads);
        self::assertGreaterThanOrEqual(15.0, $elapsedMs, '重试之间必须实际休眠，跨过原子替换窗口而非空转重试');
    }

    public function testPersistentCollisionStillRejectedWithinThreeReads(): void
    {
        $now = 9010.0;
        $instance = $this->instance('lease-collision-bound');
        $pid = (int)\getmypid();
        $publisher = $this->manager($now);
        $path = $publisher->writeRunning($instance, $pid, 19211, 5, \str_repeat('e', 64));

        $reads = 0;
        $reader = $this->managerWithHook($now, static function () use (&$reads): void {
            ++$reads;
            throw new \RuntimeException('WLS Master lease must be one regular non-linked file.');
        });
        $result = $reader->validateRunningLease($path);

        self::assertFalse($result['authorized']);
        self::assertSame(3, $reads, '持续非普通文件状态最多读 3 次即拒绝，绝不无限重试');
        self::assertSame('WLS Master lease must be one regular non-linked file.', $result['reason']);
    }

    public function testMissingAndMalformedLeaseStillNeverRetried(): void
    {
        $now = 9020.0;
        $instance = $this->instance('lease-no-retry-safe');
        $pid = (int)\getmypid();
        $publisher = $this->manager($now);
        $path = $publisher->writeRunning($instance, $pid, 19212, 5, \str_repeat('f', 64));

        foreach (['WLS Master lease is missing or unsafe.', 'WLS Master lease JSON is malformed.'] as $msg) {
            $reads = 0;
            $reader = $this->managerWithHook($now, static function () use (&$reads, $msg): void {
                ++$reads;
                throw new \RuntimeException($msg);
            });
            $result = $reader->validateRunningLease($path);
            self::assertFalse($result['authorized']);
            self::assertSame(1, $reads, '安全/缺失/格式错误不得重试，须一次拒绝');
        }
    }

    public function testGuardToleratesTransientRaceMessagesForThreeConsecutiveChecks(): void
    {
        $reasons = [
            'Managed-child Master lease is not authorized: WLS Master lease must be one regular non-linked file.',
            'Managed-child Master lease is not authorized: WLS Master lease changed before reading.',
            'Managed-child Master lease is not authorized: WLS Master lease changed while being read.',
            'Managed-child Master lease is not authorized: WLS Master lease directory ownership is unsafe.',
            'WLS Master lease file must be private, regular and unlinked.',
        ];
        foreach ($reasons as $reason) {
            $guard = $this->makeGuard($reason);
            self::assertFalse($guard->shouldExit(true), '1st transient race must not exit: ' . $reason);
            self::assertFalse($guard->shouldExit(true), '2nd transient race must not exit: ' . $reason);
            self::assertTrue($guard->shouldExit(true), '3rd consecutive failure must exit fail-closed: ' . $reason);
        }
    }

    public function testGuardStillExitsImmediatelyOnHardFailureAndIdentityMismatch(): void
    {
        foreach ([
            'Master lease is not running.',
            'Master lease heartbeat is stale.',
            'Managed-child Master lease is not authorized: Master lease expected identity does not match.',
            'Managed-child credential record missing for identity: incomplete',
        ] as $reason) {
            $guard = $this->makeGuard($reason);
            self::assertTrue($guard->shouldExit(true), 'hard failure must exit immediately on 1st check: ' . $reason);
        }
    }

    private function makeGuard(string $reason): ChildMasterGuard
    {
        $leaseManager = new class($reason) extends MasterLeaseManager {
            public function __construct(private readonly string $reason)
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
                    'authorized' => false,
                    'reason' => $this->reason,
                    'transient_owner_unknown' => false,
                ];
            }
        };

        return new ChildMasterGuard(
            masterPid: 4242,
            leaseFile: '/tmp/child-master-guard-collision-test.json',
            masterToken: \str_repeat('a', 64),
            selfTag: 'Worker:test',
            instance: 'default',
            masterEpoch: 1,
            checkIntervalSec: 0.0,
            leaseManager: $leaseManager,
        );
    }

    private function instance(string $prefix): string
    {
        $instance = $prefix . '-' . \bin2hex(\random_bytes(5));
        $this->instances[] = $instance;
        return $instance;
    }

    private function manager(float &$now): MasterLeaseManager
    {
        return new MasterLeaseManager($this->makeRuntime($now));
    }

    private function managerWithHook(float &$now, \Closure $hook): MasterLeaseManager
    {
        $runtime = $this->makeRuntime($now);
        return new class($runtime, $hook) extends MasterLeaseManager {
            public function __construct(MasterLeaseRuntimeIdentity $runtime, private readonly \Closure $hook)
            {
                parent::__construct($runtime);
            }

            protected function readLeaseSnapshot(string $path): string
            {
                ($this->hook)($path);
                return parent::readLeaseSnapshot($path);
            }
        };
    }

    private function makeRuntime(float &$now): MasterLeaseRuntimeIdentity
    {
        $boot = \str_repeat('9', 64);
        $pid = (int)\getmypid();
        $namespace = PHP_OS_FAMILY === 'Linux' ? 'pid:[4026531999]' : '';
        return new MasterLeaseRuntimeIdentity(
            bootIdentityResolver: static fn (): string => $boot,
            monotonicClock: static fn (): float => $now,
            processInfoResolver: static fn (int $candidate): array => [
                'pid' => $candidate,
                'exists' => $candidate === $pid,
                'name' => $candidate === $pid ? 'php' : '',
                'command' => $candidate === $pid ? 'php bin/w server:start --name=unit-master' : '',
                'start_time' => $candidate === $pid ? 'fixed-process-birth' : '',
            ],
            managedProcessVerifier: static fn (int $candidate, string $instance): bool => $candidate === $pid,
            pidNamespaceResolver: static fn (int $candidate): ?string => $candidate === $pid ? $namespace : null,
        );
    }
}
