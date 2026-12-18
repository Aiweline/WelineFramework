<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmTokenCipher;

/**
 * token 密钥流加解密：seal/unseal 严格对称，密钥缺失 unseal 返回空串。
 */
final class FpcWarmTokenCipherTest extends TestCase
{
    private string $bp;

    protected function setUp(): void
    {
        $this->bp = \sys_get_temp_dir() . '/fpcwarm-cipher-' . \bin2hex(\random_bytes(6));
        @\mkdir($this->bp . '/var/fpc-warm', 0700, true);
    }

    protected function tearDown(): void
    {
        $key = $this->bp . '/var/fpc-warm/.key';
        if (\is_file($key)) {
            @\unlink($key);
        }
        @\rmdir($this->bp . '/var/fpc-warm');
        @\rmdir($this->bp . '/var');
        @\rmdir($this->bp);
    }

    public function testSealUnsealRoundTrip(): void
    {
        $token = 'wlt_' . \bin2hex(\random_bytes(24));
        $sealed = FpcWarmTokenCipher::seal($this->bp, $token);
        self::assertStringStartsWith('sealed:', $sealed);
        self::assertSame($token, FpcWarmTokenCipher::unseal($this->bp, $sealed));
    }

    public function testUnsealWithoutKeyReturnsEmpty(): void
    {
        $token = 'wlt_testtoken_' . \bin2hex(\random_bytes(12));
        $sealed = FpcWarmTokenCipher::seal($this->bp, $token);
        // 换一个没有 .key 的目录解封 → 空串（不回退明文）。
        $other = \sys_get_temp_dir() . '/fpcwarm-cipher-none-' . \bin2hex(\random_bytes(6));
        @\mkdir($other . '/var/fpc-warm', 0700, true);
        try {
            self::assertSame('', FpcWarmTokenCipher::unseal($other, $sealed));
        } finally {
            @\rmdir($other . '/var/fpc-warm');
            @\rmdir($other . '/var');
            @\rmdir($other);
        }
    }

    public function testUnsealRejectsNonSealedAndGarbage(): void
    {
        self::assertSame('', FpcWarmTokenCipher::unseal($this->bp, 'plain-token'));
        self::assertSame('', FpcWarmTokenCipher::unseal($this->bp, 'sealed:!!!not-base64!!!'));
        self::assertSame('', FpcWarmTokenCipher::unseal($this->bp, ''));
    }

    public function testKeyFileIs0600(): void
    {
        FpcWarmTokenCipher::seal($this->bp, 'x');
        $key = $this->bp . '/var/fpc-warm/.key';
        self::assertFileExists($key);
        self::assertSame('600', \substr(\sprintf('%o', \fileperms($key)), -3));
    }
}
