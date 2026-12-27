<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Runtime\SchedulerSystem;

/**
 * WLS 请求 Fiber 禁止 SchedulerSystem 回落原生 sleep/usleep。
 */
final class SchedulerSystemPersistentFiberNoNativeWaitTest extends TestCase
{
    public function testFallbackNativeWaitForbidsPersistentRequestFiber(): void
    {
        $src = (string)\file_get_contents((string)(new \ReflectionClass(SchedulerSystem::class))->getFileName());
        self::assertNotSame('', $src);
        self::assertStringContainsString('private static function fallbackNativeWait', $src);
        self::assertStringContainsString('Runtime::isPersistent()', $src);
        self::assertStringContainsString('WLS request Fiber cannot fall back to native', $src);
        self::assertStringContainsString("self::fallbackNativeWait('sleep'", $src);
        self::assertStringContainsString("self::fallbackNativeWait('usleep'", $src);
    }
}
