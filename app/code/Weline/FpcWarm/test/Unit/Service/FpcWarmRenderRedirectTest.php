<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmRenderRedirect;

final class FpcWarmRenderRedirectTest extends TestCase
{
    public function testFollowsSameSiteProductCanonicalRedirect(): void
    {
        $next = FpcWarmRenderRedirect::nextPath(
            301,
            ['Location' => 'https://changanhanfu.com/zh_Hans_CN/product/xinyao-fa140ed1-s62e1-t8a16/'],
            '/zh_Hans_CN/product/497',
            'www.changanhanfu.com'
        );
        self::assertSame('/zh_Hans_CN/product/xinyao-fa140ed1-s62e1-t8a16/', $next);
    }

    public function testRejectsOffsiteRedirect(): void
    {
        self::assertNull(FpcWarmRenderRedirect::nextPath(
            301,
            ['location' => 'https://evil.example/phish'],
            '/zh_Hans_CN/product/497',
            'www.changanhanfu.com'
        ));
    }

    public function testNonRedirectReturnsNull(): void
    {
        self::assertNull(FpcWarmRenderRedirect::nextPath(
            200,
            ['Location' => '/elsewhere'],
            '/zh_Hans_CN/product/497',
            'www.changanhanfu.com'
        ));
    }

    public function testRenderRequestAdvertisesFpcBypassHeader(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/Console/Fpc/Render.php');
        self::assertStringContainsString('X-Fpc-Warm-Render: 1', $src);
        self::assertStringContainsString("'HTTP_X_FPC_WARM_RENDER' => '1'", $src);
    }
}
