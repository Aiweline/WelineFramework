<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Controller;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Controller\Backend\FpcWarm;
use Weline\FpcWarm\Service\FpcWarmAssistService;
use Weline\FpcWarm\Service\FpcWarmCooperativeHttp;
use Weline\FpcWarm\Service\FpcWarmReplicationService;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * 后台盘点/主从面板/握手不得在请求 Fiber 上同步 curl_exec / ssh。
 */
final class HttpInventoryReplicationOffRequestContractTest extends TestCase
{
    public function testHttpInventoryAndReplicationLeaveTheRequestFiber(): void
    {
        $controller = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarm::class))->getFileName());
        self::assertStringContainsString('inventoryForHttp(', $controller);
        self::assertStringContainsString('panelForHttp(', $controller);

        $assist = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmAssistService::class))->getFileName());
        self::assertStringContainsString('function inventoryForHttp', $assist);
        self::assertStringContainsString("spawnBackground(\$assistId, 'inventory'", $assist);
        self::assertStringContainsString('FpcWarmCooperativeHttp::get', $assist);
        self::assertStringNotContainsString('\\curl_exec(', $assist);

        $repl = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmReplicationService::class))->getFileName());
        self::assertStringContainsString('function panelForHttp', $repl);
        self::assertStringContainsString("spawnBackground(\$assistId, 'replication')", $repl);

        $sender = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmSenderService::class))->getFileName());
        self::assertStringContainsString('FpcWarmCooperativeHttp::get', $sender);

        $http = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmCooperativeHttp::class))->getFileName());
        self::assertStringContainsString('SchedulerSystem::usleep', $http);
        self::assertStringContainsString('curl_multi_exec', $http);
    }
}
