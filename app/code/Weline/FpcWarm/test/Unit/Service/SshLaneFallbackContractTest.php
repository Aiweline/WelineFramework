<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * SSH 降级接线契约（2026-12-13 用户批准）：
 *
 *  - mode=ssh：跳过 HTTP 分片通道，直接走 SSH 直传；
 *  - mode=online + 配置了 ssh_target：HTTP 通道传输失败后自动降级 SSH；
 *  - 未配置 ssh_target：行为与降级功能加入前完全一致（零回归）；
 *  - 降级只发生在「传输失败」（chunk 推送失败/激活失败），不拦截 nothing_to_push 等正常语义。
 */
final class SshLaneFallbackContractTest extends TestCase
{
    private static function source(): string
    {
        $ref = new \ReflectionClass(FpcWarmSenderService::class);

        return (string)\file_get_contents((string)$ref->getFileName());
    }

    public function testSshModeShortCircuitsBeforeHttpLane(): void
    {
        $src = self::source();
        // mode=ssh 判定必须在 HTTP 循环变量初始化之前出现
        $posMode = \strpos($src, "schema_fields_MODE) === 'ssh'");
        self::assertNotFalse($posMode, 'drainOutboxAndActivate 必须有 mode=ssh 短路');
        $posLoopVars = \strpos($src, '$pushRetries = 0;');
        self::assertNotFalse($posLoopVars);
        self::assertLessThan($posLoopVars, $posMode, 'mode=ssh 短路必须先于 HTTP 循环');
        self::assertStringNotContainsString(
            'falling back to HTTP lane',
            $src,
            'mode=ssh 失败不得回退 HTTP 分片（2 页/请求会把剩余页拖成滴灌）'
        );
        self::assertMatchesRegularExpression(
            '/schema_fields_MODE\) === \'ssh\'\) \{\s*return \$this->pushViaSshLane/s',
            $src,
            'mode=ssh 必须直接返回 SSH 通道结果'
        );
    }

    public function testFallbackClosureRequiresSshTarget(): void
    {
        $src = self::source();
        self::assertStringContainsString('schema_fields_SSH_TARGET', $src, '降级必须以 ssh_target 配置为前提');
        self::assertStringContainsString('http_to_ssh', $src, '降级成功必须在结果里留痕（验收可审计）');
    }

    public function testFallbackHookedAtChunkAndActivateFailures(): void
    {
        $src = self::source();
        // chunk 推送最终失败处 + activate 失败处都必须经 $trySshFallback 收口
        self::assertMatchesRegularExpression(
            '/return \$trySshFallback\(\[\'ok\' => false, \'reason\' => \(string\)\(\$sent\[\'error\'\]/',
            $src,
            'chunk 推送失败必须走降级闭包'
        );
        self::assertMatchesRegularExpression(
            '/return \$trySshFallback\(\[\'ok\' => false, \'reason\' => \'activate_failed:/',
            $src,
            'activate 失败必须走降级闭包'
        );
        // nothing_to_push 不得走降级（无队列行时 SSH 也无事可做）
        self::assertStringNotContainsString(
            'trySshFallback([\'ok\' => false, \'reason\' => \'nothing_to_push',
            \str_replace('"', "'", $src)
        );
    }

    public function testSshLaneMethodExists(): void
    {
        $src = self::source();
        self::assertStringContainsString('function pushViaSshLane', $src);
        self::assertStringContainsString('FpcWarmSshLaneService', $src);
        // 成功后必须清 outbox 行（与 HTTP 通道同一收口语义）
        self::assertMatchesRegularExpression('/pushViaSshLane[\s\S]{0,7000}->delete\(\)/', $src);
    }
}
