<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Service;

/**
 * assist token 的本地加解密（var/fpc-warm/.key 密钥流）。
 *
 * seal/unseal 严格对称：HKDF 派生密钥流异或 + base64，无需 IV/补位。
 * .key 0600 且不随包外传；密钥缺失时 unseal 返回空串（调用方按失败处理，
 * 绝不回退明文）。AssistService 与 FpcWarmSenderService/FpcWarmReplicationService 共用。
 */
final class FpcWarmTokenCipher
{
    private const HKDF_INFO = 'fpcwarm-token-v1';

    public static function seal(string $bp, string $token): string
    {
        $key = self::ensureKey($bp);
        $stream = \hash_hkdf('sha256', $key, \strlen($token), self::HKDF_INFO);
        $xored = $token ^ \substr($stream, 0, \strlen($token));

        return 'sealed:' . \base64_encode($xored);
    }

    public static function unseal(string $bp, string $sealed): string
    {
        if (!\str_starts_with($sealed, 'sealed:')) {
            return '';
        }
        $raw = \base64_decode(\substr($sealed, 7), true);
        if (!\is_string($raw) || $raw === '') {
            return '';
        }
        $key = self::localKey($bp);
        if ($key === '') {
            return '';
        }
        $stream = \hash_hkdf('sha256', $key, \strlen($raw), self::HKDF_INFO);

        return $raw ^ \substr($stream, 0, \strlen($raw));
    }

    /** 本地密钥：不存在则生成 32 字节 hex 落盘（0600）。读失败返回空串。 */
    public static function localKey(string $bp): string
    {
        $path = \rtrim($bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . '.key';
        if (\is_file($path)) {
            $raw = (string)@\file_get_contents($path);
            if (\strlen($raw) >= 32) {
                return \substr($raw, 0, 32);
            }
        }
        return '';
    }

    /** 写路径专用：确保密钥存在（seal 时调用）。 */
    public static function ensureKey(string $bp): string
    {
        $key = self::localKey($bp);
        if ($key !== '') {
            return $key;
        }
        $path = \rtrim($bp, '\\/') . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fpc-warm'
            . \DIRECTORY_SEPARATOR . '.key';
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0700, true);
        }
        $key = \bin2hex(\random_bytes(32));
        @\file_put_contents($path, $key, \LOCK_EX);
        @\chmod($path, 0600);

        return \substr($key, 0, 32);
    }
}
