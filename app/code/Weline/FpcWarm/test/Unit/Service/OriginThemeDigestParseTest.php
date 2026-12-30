<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmOriginThemeSourceSync;

final class OriginThemeDigestParseTest extends TestCase
{
    public function testParsePureDigest(): void
    {
        $d = \str_repeat('a', 64);
        self::assertSame($d, FpcWarmOriginThemeSourceSync::parseSha256DigestFromSshOutput($d));
    }

    public function testParseDigestBeforeSshNoise(): void
    {
        $d = '1e97925cf71a3db6c20baf4fba82e8c4017ebd1acef5c828f1c2bd9a8bc1c600';
        $noise = $d . 'Read from remote host 199.102.218.203: Connection reset by peer';
        self::assertSame($d, FpcWarmOriginThemeSourceSync::parseSha256DigestFromSshOutput($noise));
    }

    public function testParseEmptyOnGarbage(): void
    {
        self::assertSame('', FpcWarmOriginThemeSourceSync::parseSha256DigestFromSshOutput('not a digest'));
    }
}