<?php

declare(strict_types=1);

namespace Weline\Agent\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Agent 请求路径等待必须走 SchedulerSystem，禁止原生 sleep/usleep。
 */
final class RequestPathCooperativeWaitContractTest extends TestCase
{
    public function testRequestPathWaitsUseSchedulerSystem(): void
    {
        $root = \dirname(__DIR__, 3);
        $files = [
            $root . '/Service/AgentEngine.php' => 'SchedulerSystem::usleep(400_000)',
            $root . '/Service/FlowRunner.php' => 'SchedulerSystem::usleep(',
            $root . '/Service/TeamDispatchService.php' => 'SchedulerSystem::sleep(10)',
            $root . '/Service/FileLockService.php' => 'SchedulerSystem::usleep(self::POLL_USEC)',
            $root . '/Service/TurnResilienceService.php' => 'SchedulerSystem::usleep(',
            $root . '/Service/EgoBrowserService.php' => 'SchedulerSystem::usleep(50000)',
            $root . '/Service/Detached/DetachedNodeExecutor.php' => 'SchedulerSystem::sleep(self::POLL_INTERVAL)',
        ];
        foreach ($files as $file => $needle) {
            $src = (string)\file_get_contents($file);
            self::assertNotSame('', $src, $file);
            self::assertStringContainsString($needle, $src, $file);
            self::assertDoesNotMatchRegularExpression('/(?<!SchedulerSystem::)(?<!\\\\)(?<![\w:])usleep\s*\(/', $src, $file);
            self::assertDoesNotMatchRegularExpression('/(?<!SchedulerSystem::)(?<!\\\\)(?<![\w:])sleep\s*\(/', $src, $file);
        }
    }

    public function testApiChatStreamUsesSseWriter(): void
    {
        $file = \dirname(__DIR__, 3) . '/Controller/Api/V1/Chat.php';
        $src = (string)\file_get_contents($file);
        self::assertNotSame('', $src);
        self::assertStringContainsString('new SseWriter()', $src);
        self::assertStringNotContainsString("header('Content-Type: text/event-stream')", $src);
    }
}
