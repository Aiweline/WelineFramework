<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\ProcessIdentity;

/**
 * P11 第七批：ProcessIdentity 只回答当前进程身份。
 */
final class ProcessIdentityTest extends TestCase
{
    public function testUserMatchesEffectivePosixUser(): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('posix_getpwuid')) {
            self::markTestSkipped('posix identity APIs unavailable');
        }
        $expected = (string)(\posix_getpwuid((int)\posix_geteuid())['name'] ?? '');
        self::assertNotSame('', $expected);
        self::assertSame($expected, ProcessIdentity::user());
    }

    public function testIsElevatedMatchesRootEffectiveUidOnUnix(): void
    {
        if (!\function_exists('posix_geteuid') || \DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('unix effective uid required');
        }
        self::assertSame(\posix_geteuid() === 0, ProcessIdentity::isElevated());
    }

    public function testCheckAcceptsMatchingConfiguredUser(): void
    {
        (new ProcessIdentity('/tmp/env.php', ProcessIdentity::user()))->check();
        self::assertTrue(true, 'Matching identity must not abort the process.');
    }
}
