<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Worker;

use PHPUnit\Framework\TestCase;

final class WorkerRequestQuarantineSourceTest extends TestCase
{
    public function testActiveHttpWorkerConsumesRuntimeDrainAndClosesCurrentKeepAliveResponse(): void
    {
        $source = (string)file_get_contents(BP . 'app/code/Weline/Server/bin/worker.php');

        self::assertStringContainsString('consumeDrainAfterResponseReason()', $source);
        self::assertStringContainsString('hasDrainAfterResponseRequest()', $source);
        self::assertStringContainsString("'request_quarantine:worker='", $source);
        // D-FW-27b 阶段二：内存类退役族 reason 动态保前缀（{$safeReason}:worker= 形态——
        // zend_mm_ratchet/fiber_output_buffer_overflow/memory_pressure_* 族语义），
        // 不再是 zend_mm_ratchet 单点字面量；族归属走 Guard::isMemoryClassRetirementReason。
        self::assertStringContainsString('"{$safeReason}:worker={$workerId},used={$usedMb}MB,real={$realMb}MB"', $source);
        self::assertStringContainsString('isMemoryClassRetirementReason($safeReason)', $source);
        self::assertStringContainsString('will retire after in-flight drain', $source);
        self::assertStringContainsString('WorkerResponseMemoryGuard::forceConnectionCloseHeader($response, $oomDiagRequestLine)', $source);
        self::assertStringContainsString('WorkerResponseMemoryGuard::shouldAwaitPeerCloseAfterDrainResponse(', $source);
    }

    public function testSslWorkerDrainsOnlyAfterCompactAndWriteFlush(): void
    {
        $source = (string)file_get_contents(BP . 'app/code/Weline/Server/bin/worker_ssl.php');

        // D-FW-27b 阶段二：内存族 reason 动态保前缀（同 worker.php 口径）。
        self::assertStringContainsString('"{$safeReason}:worker={$workerId},used={$usedMb}MB,real={$realMb}MB"', $source);
        self::assertStringContainsString('isMemoryClassRetirementReason($safeReason)', $source);
        self::assertStringContainsString('will retire after in-flight drain', $source);
        self::assertStringContainsString(
            'Keep-warm: zend_mm_ratchet drain only after body finalized + compact measured shell.',
            $source,
        );
        self::assertStringContainsString(
            'Write-path compact may request zend_mm_ratchet after the last buffered byte leaves.',
            $source,
        );
        self::assertMatchesRegularExpression(
            '/compactAfterRequestFiberReleased\(\s*\\\\strlen\(\$afResponse\),\s*\);\s*'
            . '\/\/ Keep-warm: zend_mm_ratchet drain only after body finalized \+ compact measured shell\.\s*'
            . 'wlsDrainAfterResponseIfRequested\(/s',
            $source,
        );
    }

    public function testWorkersUseExplicitTargetFiberSnapshotsAndUnwindCancellation(): void
    {
        foreach (['worker.php', 'worker_ssl.php'] as $script) {
            $source = (string)file_get_contents(BP . 'app/code/Weline/Server/bin/' . $script);

            self::assertStringContainsString('captureForFiber(', $source, $script);
            self::assertStringNotContainsString('WlsFiberContext::capture()', $source, $script);
            self::assertStringNotContainsString("['context']->restore(false)", $source, $script);
            // Retirement (cancel timers + unwind + retain-on-incomplete) is the
            // single destruction entry point; direct unwind calls bypass its
            // "never force-close a still-suspended Fiber" contract.
            self::assertStringContainsString('wlsRetireRequestFiber(', $source, $script);
            self::assertStringNotContainsString('wlsUnwindRequestFiberForCancellation(', $source, $script);
        }
    }

    public function testHttpAcceptSchedulesNewConnectionForImmediateNonBlockingRead(): void
    {
        $source = (string)file_get_contents(BP . 'app/code/Weline/Server/bin/worker.php');

        self::assertStringContainsString(
            'shared-listener reload cannot strand the',
            $source,
        );
        self::assertStringContainsString('$read[] = $conn;', $source);
    }
}
