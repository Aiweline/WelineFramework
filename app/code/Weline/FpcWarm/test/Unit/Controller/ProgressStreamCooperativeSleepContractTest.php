<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Controller;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Controller\Backend\FpcWarm;

/**
 * 进度 SSE 轮询必须走协作 sleep，避免原生 sleep 卡住 WLS Worker 事件循环。
 */
final class ProgressStreamCooperativeSleepContractTest extends TestCase
{
    public function testProgressStreamYieldsWithSchedulerSleep(): void
    {
        $src = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarm::class))->getFileName());
        self::assertNotSame('', $src);
        self::assertStringContainsString('function getProgressStream()', $src);
        self::assertStringContainsString('SchedulerSystem::sleep(2);', $src);
        self::assertStringNotContainsString('\\sleep(2);', $src);
    }
}
