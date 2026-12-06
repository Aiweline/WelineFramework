<?php

declare(strict_types=1);

namespace Weline\Cdn\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-E（2026-11-28 生产实证 queue 51522 僵尸循环）修复契约。
 *
 * 事故机理：1s 锁超时 + 零退避重派 + host 粒度失效每次都全量 reload
 * + debounce 跳过时虚假 completed=true —— 四者叠加让一次 CF 故障窗内的
 * 失败永远循环，叠加的全量 nginx reload 正是 API 饱和的收敛杀手。
 */
final class FpcPolicySyncDefectFixTest extends TestCase
{
    private static function syncSource(): string
    {
        return (string)\file_get_contents(BP . 'app/code/Weline/Cdn/Service/FpcPolicySyncService.php');
    }

    private static function nginxSource(): string
    {
        return (string)\file_get_contents(BP . 'app/code/Weline/Server/Service/Edge/Nginx/ManagedNginxService.php');
    }

    public function testLockTimeoutCoalescesAsTypedExceptionNotGenericFailure(): void
    {
        $source = self::syncSource();
        // 类型判定的锁超时（不是 message 串匹配）必须先于通用 catch 捕获。
        self::assertStringContainsString('CompileLockTimeoutException', $source);
        self::assertStringContainsString('catch (\Weline\Framework\Compilation\CompileLockTimeoutException $lockTimeout)', $source);
        // 合并语义：锁被活着的对等实例持有 = 工作正在被执行，不是失败。
        self::assertStringContainsString("'coalesced'=>true", $source);
        self::assertStringContainsString("'reason'=>'peer_instance_active'", $source);
        self::assertStringContainsString("\$row['coalesced_at']", $source);
    }

    public function testLockTimeoutExceptionCarriesStructuredAccessors(): void
    {
        $source = (string)\file_get_contents(
            BP . 'app/code/Weline/Framework/Compilation/CompileLockTimeoutException.php'
        );
        self::assertStringContainsString('extends \RuntimeException', $source);
        self::assertStringContainsString('function lockFile()', $source);
        self::assertStringContainsString('function timeoutMilliseconds()', $source);
        self::assertStringContainsString('function holderDescription()', $source);

        $publisher = (string)\file_get_contents(
            BP . 'app/code/Weline/Framework/Compilation/AtomicCompiledFilePublisher.php'
        );
        self::assertStringContainsString('throw new CompileLockTimeoutException(', $publisher);
    }

    public function testAdmitRetriesAreBackedOffAfterRealExecutionFailure(): void
    {
        $source = self::syncSource();
        self::assertStringContainsString('RETRY_BACKOFF_SECONDS = 120', $source);
        self::assertStringContainsString('function shouldBackoffRetry(', $source);
        // 退避判定只读真实执行失败轨迹 attempt_errors[].at，不误伤手动重试。
        self::assertStringContainsString("\$job['attempt_errors']", $source);
        self::assertStringContainsString('time() - $timestamp) < self::RETRY_BACKOFF_SECONDS', $source);
        self::assertStringContainsString('if ($this->shouldBackoffRetry($job))', $source);
    }

    public function testInvalidateReuseIsPerHostVersionedNotBatchKeyed(): void
    {
        $source = self::syncSource();
        // 旧实现把 pending target keys 与上一批 keys 比较——目标一变永远 mismatch，
        // 每次重试都全量 invalidateHosts。新实现必须按 host 维度记录版本覆盖。
        self::assertStringContainsString('$hostVersions', $source);
        self::assertStringContainsString("\$previous['host_versions']", $source);
        self::assertStringContainsString("\$receipt['host_versions']=\$hostVersions", $source);
    }

    public function testDeferredReloadReportsHonestFailureNotFakeCompletion(): void
    {
        $source = self::nginxSource();
        // F5 致命项：debounce 跳过时 advance() 只动内存账本、什么都不落盘，
        // 若回执仍 completed=true，失效动作永久蒸发（没有任何调度器会补做）。
        self::assertStringContainsString('debounce_skipped', $source);
        self::assertStringContainsString("'error_code'=>'reload_deferred'", $source);
        // 必须出现在 success=false 回执路径上。
        self::assertMatchesRegularExpression(
            '/debounce_skipped[^;]*?=\s*true[\s\S]{0,400}reload_deferred/',
            $source,
        );
    }
}
