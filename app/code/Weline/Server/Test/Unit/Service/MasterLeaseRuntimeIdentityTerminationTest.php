<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Server\Service\MasterLeaseRuntimeIdentity;

final class MasterLeaseRuntimeIdentityTerminationTest extends TestCase
{
    public function testStableTerminatorRunsOnlyAfterExactBirthMatch(): void
    {
        $calls = [];
        $runtime = new MasterLeaseRuntimeIdentity(
            processInfoResolver: static fn (int $pid): array => [
                'exists' => true,
                'name' => 'php',
                'command' => 'php server:start',
                'start_time' => 'stable-start',
            ],
            pidNamespaceResolver: static fn (int $pid): ?string => '',
            stableProcessTerminator: static function (
                int $pid,
                string $birth,
                string $pidNamespaceId,
                float $graceSeconds,
            ) use (&$calls): array {
                $calls[] = [$pid, $birth, $pidNamespaceId, $graceSeconds];

                return [
                    'released' => true,
                    'terminated' => true,
                    'reason' => 'injected_stable_handle_released',
                ];
            },
        );
        $identity = $runtime->captureProcessIdentity(43210);

        $result = $runtime->terminateExactProcessIdentity(
            43210,
            $identity['birth'],
            $identity['pid_namespace_id'],
            0.25,
        );

        self::assertTrue($result['released']);
        self::assertTrue($result['terminated']);
        self::assertSame('injected_stable_handle_released', $result['reason']);
        self::assertSame(MasterLeaseRuntimeIdentity::OWNER_MATCH, $result['owner_state']);
        self::assertCount(1, $calls);
        self::assertSame(43210, $calls[0][0]);
        self::assertSame($identity['birth'], $calls[0][1]);
    }

    public function testIdentityMismatchReleasesLeaseWithoutCallingTerminator(): void
    {
        $called = false;
        $runtime = new MasterLeaseRuntimeIdentity(
            processInfoResolver: static fn (int $pid): array => [
                'exists' => true,
                'name' => 'php',
                'command' => 'php unrelated.php',
                'start_time' => 'reused-start',
            ],
            pidNamespaceResolver: static fn (int $pid): ?string => '',
            stableProcessTerminator: static function () use (&$called): array {
                $called = true;

                return [];
            },
        );

        $result = $runtime->terminateExactProcessIdentity(
            43211,
            \str_repeat('a', 64),
            '',
        );

        self::assertTrue($result['released']);
        self::assertFalse($result['terminated']);
        self::assertSame(MasterLeaseRuntimeIdentity::OWNER_MISMATCH, $result['owner_state']);
        self::assertSame('process_identity_released_without_signal', $result['reason']);
        self::assertFalse($called);
    }

    public function testUnknownIdentityFailsClosedWithoutCallingTerminator(): void
    {
        $called = false;
        $runtime = new MasterLeaseRuntimeIdentity(
            processInfoResolver: static fn (int $pid): array => [],
            pidNamespaceResolver: static fn (int $pid): ?string => '',
            stableProcessTerminator: static function () use (&$called): array {
                $called = true;

                return [];
            },
        );

        $result = $runtime->terminateExactProcessIdentity(
            43212,
            \str_repeat('b', 64),
            '',
        );

        self::assertFalse($result['released']);
        self::assertFalse($result['terminated']);
        self::assertSame(MasterLeaseRuntimeIdentity::OWNER_UNKNOWN, $result['owner_state']);
        self::assertSame('process_identity_unknown', $result['reason']);
        self::assertFalse($called);
    }

    public function testProductionImplementationUsesStableKernelHandles(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 7)
            . '/app/code/Weline/Server/Service/MasterLeaseRuntimeIdentity.php',
        );

        self::assertStringContainsString('pidfd_open', $source);
        self::assertStringContainsString('pidfd_send_signal', $source);
        self::assertStringContainsString("\$ffi->cast('void *', 0)", $source);
        self::assertStringContainsString('windowsWideCharacterBufferToUtf8(', $source);
        self::assertStringNotContainsString("\$ffi->cast('char *', \$buffer)", $source);
        self::assertStringContainsString('TerminateProcess', $source);
        self::assertStringContainsString('darwin_posix_term_released', $source);
        self::assertStringContainsString('darwin_posix_kill_released', $source);
    }

    public function testLinuxWithoutPidfdFallsBackToVerifiedPosixSignal(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 7)
            . '/app/code/Weline/Server/Service/MasterLeaseRuntimeIdentity.php',
        );

        $start = \strpos($source, 'private function terminateLinuxProcessIdentity(');
        $end = \strpos($source, 'private function terminateLinuxWithoutPidfd(', (int)$start);
        self::assertIsInt($start);
        self::assertIsInt($end);
        $method = \substr($source, $start, $end - $start);

        // 未编译 ext-ffi 时必须降级到已验证出生元组的 posix 兜底。
        // 直接返回「未知」会让复活 fence 永远无法满足，进而触发整组重启风暴。
        self::assertStringNotContainsString(
            "'linux_pidfd_ffi_unavailable'",
            $method,
            'Linux 缺少 FFI 时必须降级到 posix 兜底，而不是用「未知」搪塞',
        );
        self::assertStringContainsString('terminateLinuxWithoutPidfd(', $method);

        // 兜底原因码必须可 grep，便于线上取证。
        self::assertStringContainsString('linux_posix_term_released', $source);
        self::assertStringContainsString('linux_posix_kill_released', $source);
        self::assertStringContainsString('linux_posix_termination_unverified', $source);

        // Darwin 与 Linux 必须复用同一个 posix 终止助手，避免只修一侧。
        self::assertGreaterThanOrEqual(
            3,
            \substr_count($source, 'terminateViaPosixSignal('),
            'Darwin 与 Linux 兜底必须复用同一个 posix 终止助手',
        );
    }

    public function testPlatformHandleDispatchRunsOnlyAfterReleasedOwnerPreflight(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 7)
            . '/app/code/Weline/Server/Service/MasterLeaseRuntimeIdentity.php',
        );
        $start = \strpos($source, 'public function terminateExactProcessIdentity(');
        $end = \strpos($source, 'private function releasedOwnerOutcome(', (int)$start);

        self::assertIsInt($start);
        self::assertIsInt($end);
        $method = \substr($source, $start, $end - $start);
        $observation = \strpos($method, '$this->observeProcessIdentity(');
        $releasedOwner = \strpos($method, '$this->releasedOwnerOutcome(');
        $platformDispatch = \strpos($method, 'return match (PHP_OS_FAMILY)');

        self::assertIsInt($observation);
        self::assertIsInt($releasedOwner);
        self::assertIsInt($platformDispatch);
        self::assertLessThan($platformDispatch, $observation);
        self::assertLessThan($platformDispatch, $releasedOwner);
        self::assertStringContainsString(
            'Windows ARM64/x64 isolation can safely retire an already-exited',
            $method,
        );
    }

    public function testManagedNginxFallbackNeverSignalsARevalidatedNumericPid(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 7)
            . '/app/code/Weline/Server/Service/Edge/Nginx/ManagedNginxProcessManager.php',
        );
        $start = (int)\strpos($source, 'private function killPid(');
        $end = (int)\strpos($source, "\n    }\n}", $start);
        self::assertGreaterThan(0, $start);
        self::assertGreaterThan($start, $end);
        $method = \substr($source, $start, $end - $start);

        self::assertStringContainsString('captureProcessIdentity(', $method);
        self::assertStringContainsString('terminateExactProcessIdentity(', $method);
        self::assertStringNotContainsString('Processer::killByPid(', $method);
        self::assertStringNotContainsString('posix_kill(', $method);
    }

    /**
     * poll(2) on a pidfd can return -1/EINTR when an unrelated signal
     * interrupts the wait. Treating that as "still running" reports an
     * unverified termination for a process that already exited. The bounded
     * wait must retry inside the same budget and only a readable descriptor
     * may prove exit.
     */
    public function testPidfdPollRetriesInterruptedWaitsWithinTheSameBudget(): void
    {
        $runtime = new MasterLeaseRuntimeIdentity();
        $waitPidfdExit = new \ReflectionMethod($runtime, 'waitPidfdExit');

        $sequence = [-1, 0, 1];
        $timeouts = [];
        $result = $waitPidfdExit->invoke(
            $runtime,
            static function (int $timeoutMs) use (&$sequence, &$timeouts): int {
                $timeouts[] = $timeoutMs;
                return (int)\array_shift($sequence);
            },
            50,
        );
        self::assertTrue($result, 'An interrupted poll must be retried, not treated as a live process');
        self::assertCount(3, $timeouts);
        foreach ($timeouts as $timeoutMs) {
            self::assertGreaterThanOrEqual(0, $timeoutMs);
            self::assertLessThanOrEqual(50, $timeoutMs);
        }

        $alwaysInterrupted = $waitPidfdExit->invoke($runtime, static fn (int $timeoutMs): int => -1, 5);
        self::assertFalse($alwaysInterrupted, 'Retries must stay bounded by the timeout budget');
    }

    /**
     * After a pidfd wait times out the identity must be observed once more:
     * the exit notification can race the last timeout tick. A missing or
     * reused owner releases the stale lease; a still-matching owner stays
     * unverified (fail closed).
     */
    public function testPidfdTimeoutReobservesIdentityBeforeDeclaringUnverified(): void
    {
        $source = (string)\file_get_contents(
            \dirname(__DIR__, 7) . '/app/code/Weline/Server/Service/MasterLeaseRuntimeIdentity.php',
        );

        self::assertStringContainsString('linux_pidfd_exit_observed_after_poll_timeout', $source);
        $start = (int)\strpos($source, 'private function terminateLinuxProcessIdentity(');
        $end = (int)\strpos($source, 'private function terminateLinuxWithoutPidfd(', $start);
        self::assertGreaterThan(0, $start);
        self::assertGreaterThan($start, $end);
        $method = \substr($source, $start, $end - $start);

        $observePos = \strrpos($method, '$this->observeProcessIdentity(');
        $unverifiedPos = \strpos($method, "'linux_pidfd_termination_unverified'");
        self::assertIsInt($observePos);
        self::assertIsInt($unverifiedPos);
        self::assertLessThan(
            $unverifiedPos,
            $observePos,
            'The unverified verdict must be preceded by a final identity observation.',
        );
    }

    /**
     * Real pidfd path: Linux with FFI only. Proves the stable handle can
     * terminate a managed child and observe its exit instead of returning the
     * unverified verdict. Skipped on Darwin/Windows and when FFI is disabled.
     */
    public function testLinuxPidfdTerminatesRealChildWithExitProof(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('pidfd is Linux-only.');
        }
        if (!\extension_loaded('FFI') || !\class_exists(\FFI::class)) {
            self::markTestSkipped('ext-ffi is unavailable.');
        }
        if (\in_array(
            \strtolower(\trim((string)\ini_get('ffi.enable'))),
            ['', '0', 'off', 'false', 'no'],
            true,
        )) {
            self::markTestSkipped('ffi.enable is off.');
        }

        $process = \proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
        self::assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        self::assertGreaterThan(0, $pid);
        try {
            $runtime = new MasterLeaseRuntimeIdentity();
            $identity = $runtime->captureProcessIdentity($pid);
            $result = $runtime->terminateExactProcessIdentity(
                $pid,
                $identity['birth'],
                $identity['pid_namespace_id'],
                0.5,
            );

            self::assertTrue(
                $result['released'],
                'pidfd termination must prove exit, got: ' . $result['reason'],
            );
            self::assertContains($result['reason'], [
                'linux_pidfd_term_released',
                'linux_pidfd_kill_released',
                'linux_pidfd_exit_observed_after_poll_timeout',
                'linux_pidfd_already_exited',
            ]);
        } finally {
            \proc_terminate($process, 9);
            \proc_close($process);
        }
    }
}
