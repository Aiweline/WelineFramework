<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http\Fpc;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Fpc\FpcPierceStamp;

/**
 * env 与 generated/framework/fpc_pierce_secret 分叉时，ensureSecret 必须把文件追平
 * 真源，禁止验收继续读过期兜底章。
 */
final class FpcPierceStampEnsureSecretFileSyncContractTest extends TestCase
{
    public function testEnsureSecretHealsStaleSecretFileToAuthoritativeSource(): void
    {
        $source = (string)\file_get_contents(
            (string)(new \ReflectionClass(FpcPierceStamp::class))->getFileName()
        );
        $this->assertNotSame('', $source);
        $this->assertStringContainsString(
            'if (self::readSecretFile() !== $existing)',
            $source,
            'ensureSecret must rewrite the fallback file when it diverges from readSecret()'
        );
        $this->assertStringContainsString(
            'self::persistSecret($existing);',
            $source
        );
        $this->assertStringNotContainsString(
            'File is authoritative for Workers; env mirror is best-effort.',
            $source,
            'persistSecret must not swallow env write failure'
        );
        $this->assertStringContainsString(
            'Cannot persist FPC pierce secret into env.',
            $source
        );
        $this->assertStringContainsString(
            'if ($envWritten !== true)',
            $source
        );
    }

    public function testReadSecretPrefersEnvOverFileWhenBothPresent(): void
    {
        $source = (string)\file_get_contents(
            (string)(new \ReflectionClass(FpcPierceStamp::class))->getFileName()
        );
        $envPos = \strpos($source, 'Env::get(self::ENV_KEY');
        $filePos = \strpos($source, '$fromFile = self::readSecretFile();');
        $this->assertNotFalse($envPos);
        $this->assertNotFalse($filePos);
        $this->assertLessThan($filePos, $envPos);
    }
}
