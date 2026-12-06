<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * BUG-260 契约：交互式 web 会话终态自动确认——
 * markSessionActivity 对 CHANNEL_WEB 会话在 failed/cancelled/done 终态
 * 同步写 confirmed_at，agent 渠道不自动确认（后台执行需上级审阅消点）。
 */
final class ChatSessionActivityContractTest extends TestCase
{
    public function testWebChannelTerminalActivityAutoConfirms(): void
    {
        $src = (string)file_get_contents(
            (string)(new \ReflectionClass(\Weline\Agent\Service\ChatSessionManager::class))->getFileName()
        );
        $start = strpos($src, 'public function markSessionActivity(');
        $end = strpos($src, 'touchSessionActivity(', (int)$start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $body = substr($src, (int)$start, (int)$end - (int)$start);

        // ①终态三态自动确认闸：failed/cancelled/done 均在场目睹（内联气泡呈现）
        self::assertStringContainsString("['failed', 'cancelled', 'done']", $body);
        // ②渠道门禁：仅 web——agent/实例渠道后台执行用户不在场，保持待确认
        self::assertStringContainsString('CHANNEL_WEB', $body);
        // ③写键：confirmed_at 与 activity_at 同窗（等值比较 >= 判 confirmed）
        self::assertStringContainsString("confirmed_at", $body);
        // ④running 不得自动确认：僵尸 running（300s 未续约）的黄点警示不丢
        self::assertStringNotContainsString("'running', 'failed'", $body);
    }

    public function testDotDecisionReadsConfirmedBeforeError(): void
    {
        $src = (string)file_get_contents(
            (string)(new \ReflectionClass(\Weline\Agent\Service\SessionOpsService::class))->getFileName()
        );
        $confirmedPos = strpos($src, "\$dot = 'confirmed'");
        $errorPos = strpos($src, "\$dot = 'error'");
        self::assertNotFalse($confirmedPos);
        self::assertNotFalse($errorPos);
        // 决策顺序契约：confirmed 判定必须先于 error——已确认的失败不得再亮黄点
        self::assertLessThan($errorPos, $confirmedPos);
    }
}
