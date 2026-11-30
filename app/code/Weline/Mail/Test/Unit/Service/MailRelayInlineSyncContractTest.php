<?php
declare(strict_types=1);

namespace Weline\Mail\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * 77-a/77-b 契约钉：邮件 relay sync inline 化 + admin 凭据活端口自愈。
 *
 * 背景（evidence/77-mail-relay-async-misuse-liveness-20261130.md）：
 * 管理配置操作走有损 post-response 队列是错位——异步入队 + catch 静默吞会把
 * 「下发失败」包装成「已保存…（路由异步下发）」假成功话术；且 stalwart 重启改
 * 管理端口后 admin 凭据 base_url 从不自愈，任何 sync 必败于死亡端口且静默。
 */
final class MailRelayInlineSyncContractTest extends TestCase
{
    private static function mailRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testRelayServiceHasNoAsyncEnqueueForRelaySync(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Service/MailAccountOutboundRelayService.php');
        // 77-a 核心：setRelay 内不得再有 mail-outbound-relay-sync 的异步入队。
        self::assertStringNotContainsString(
            "PostResponseTaskQueue::enqueue(\n                'mail-outbound-relay-sync'",
            $src,
            'setRelay 不得再异步入队 relay sync'
        );
        self::assertStringNotContainsString('mail-outbound-relay-sync', $src);
        self::assertStringNotContainsString('PostResponseTaskQueue', $src);
    }

    public function testRelayServiceInlineSyncShape(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Service/MailAccountOutboundRelayService.php');
        // inline 执行 + 失败话术并入 + 公开摘要。
        self::assertStringContainsString('function runInlineSync', $src);
        self::assertStringContainsString('function publicSyncSummary', $src);
        self::assertStringContainsString('$syncResult = $this->runInlineSync();', $src);
        self::assertStringContainsString('（路由已下发）', $src);
        self::assertStringContainsString('但路由下发失败', $src);
        // 假成功话术必须灭绝。
        self::assertStringNotContainsString('路由异步下发', $src);
        // 回传携带 sync 摘要（publicSyncSummary 函数体内不得出现 authSecret——只摘 name/count/message）。
        self::assertStringContainsString("'sync' => \$this->publicSyncSummary(\$syncResult)", $src);
        $summaryStart = strpos($src, 'private function publicSyncSummary');
        self::assertNotFalse($summaryStart);
        $summaryBody = substr($src, (int)$summaryStart);
        self::assertStringNotContainsString('authSecret', $summaryBody);
    }

    public function testControllerHasNoRelaySyncEnqueue(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Controller/Backend/Index.php');
        self::assertStringNotContainsString(
            'mail-outbound-relay-sync',
            $src,
            'Index.php 不得再有 mail-outbound-relay-sync 入队（无害 no-op 键 mail-one-click-*-done 不在此列）'
        );
        self::assertStringContainsString('function runInlineRelaySync', $src);
    }

    public function testControllerInlineSyncFailureSurfaces(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Controller/Backend/Index.php');
        // 两处表单端点 + SSE 端点都必须把 sync 结果并入话术。
        self::assertSame(
            3,
            substr_count($src, '但路由下发失败'),
            'postUpdateSmtpServiceExternal/postDeleteSmtpService/SSE 三处都必须有失败话术并入'
        );
        self::assertSame(3, substr_count($src, '（路由已下发）'));
    }

    public function testSseSyncBeforeCompleteAndMergedIntoResultEvent(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Controller/Backend/Index.php');
        // SSE 删除流：inline sync 必须先于 complete 执行（结果并入 done 事件）。
        $syncPos = strpos($src, '$syncResult = $this->runInlineRelaySync();');
        self::assertNotFalse($syncPos);
        // 找 SSE 流内的 complete——sync 调用必须在 complete 之前。
        $completePos = strpos($src, '$sse->complete([', $syncPos);
        self::assertNotFalse($completePos);
        self::assertLessThan(
            $completePos,
            strpos($src, '// 77-a：inline sync 移至 complete 前执行并并入结果事件'),
            'SSE 流内 inline sync 必须先于 complete 执行'
        );
        self::assertStringContainsString("'sync' => [", $src);
    }

    public function testAdminCredentialLivePortSelfHealShape(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Service/StalwartManagementAdapter.php');
        // 77-b 核心：managementCredential 走活端口自愈通道。
        self::assertStringContainsString('function resolveLiveManagementBaseUrl', $src);
        self::assertStringContainsString('resolveLiveManagementBaseUrl((string)($credential[\'base_url\']', $src);
        // 探活双候选与官方 bootstrap 顺序一致（8080 优先 18080）。
        self::assertStringContainsString('foreach ([8080, 18080] as $candidate)', $src);
        self::assertStringContainsString('function probeLoopbackPort', $src);
        // 进程内 memo（admin 操作量级下零成本顾虑——静态数组钉）。
        self::assertStringContainsString('static $memo = [];', $src);
        // 非 http scheme 不猜端口（https 反代场景原样使用）。
        self::assertStringContainsString("if (\$scheme !== 'http')", $src);
    }

    public function testAdminCredentialProbeIsFailSafeNotFailClosed(): void
    {
        $src = (string)file_get_contents(self::mailRoot() . '/Service/StalwartManagementAdapter.php');
        // 双端口皆死时保留凭据原值（管理 API 响亮失败=fail-loud 方向），
        // 契约：自愈通道末尾必须回落 $normalized 原值。
        $methodStart = strpos($src, 'function resolveLiveManagementBaseUrl');
        self::assertNotFalse($methodStart);
        $methodBody = substr($src, (int)$methodStart, 2400);
        self::assertStringContainsString('return $normalized;', $methodBody);
    }
}
