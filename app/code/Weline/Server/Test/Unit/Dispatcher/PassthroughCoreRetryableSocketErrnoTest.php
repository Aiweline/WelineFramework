<?php
declare(strict_types=1);

namespace Weline\Server\Test\Unit\Dispatcher;

use PHPUnit\Framework\TestCase;
use Weline\Server\Dispatcher\PassthroughCore;

final class PassthroughCoreRetryableSocketErrnoTest extends TestCase
{
    public function testDarwinAndLinuxWouldBlockErrnosAreRetryable(): void
    {
        $core = new PassthroughCore('127.0.0.1', 1, 1, false);
        $method = new \ReflectionMethod(PassthroughCore::class, 'isRetryableSocketError');
        $method->setAccessible(true);

        self::assertTrue($method->invoke($core, 11), 'Linux EAGAIN must stay retryable');
        if (\PHP_OS_FAMILY === 'Darwin') {
            self::assertTrue($method->invoke($core, 35), 'Darwin EAGAIN must be retryable');
        }
        if (\defined('SOCKET_EAGAIN')) {
            self::assertTrue($method->invoke($core, (int) \SOCKET_EAGAIN));
        }
        if (\defined('SOCKET_EWOULDBLOCK')) {
            self::assertTrue($method->invoke($core, (int) \SOCKET_EWOULDBLOCK));
        }
        self::assertFalse($method->invoke($core, 32), 'EPIPE must stay fatal');
        self::assertFalse($method->invoke($core, 54), 'ECONNRESET must stay fatal');
    }
}
