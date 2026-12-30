<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Model\FpcWarmGrant;
use Weline\FpcWarm\Service\FpcWarmGrantService;

/**
 * 授权列表复制完整 token：签发/轮换密封保存，列表还原后给复制按钮；旧行无密文不得再复制末位。
 */
final class GrantCopyFullTokenContractTest extends TestCase
{
    public function testGrantModelDeclaresRecoverableSecretColumn(): void
    {
        self::assertSame('token_secret', FpcWarmGrant::schema_fields_TOKEN_SECRET);
        $src = (string)\file_get_contents((new \ReflectionClass(FpcWarmGrant::class))->getFileName());
        self::assertStringContainsString("schema_fields_TOKEN_SECRET = 'token_secret'", $src);
        self::assertStringContainsString('供后台再次复制', $src);
    }

    public function testCreateAndRotateSealTokenAndListRevealsCopyToken(): void
    {
        $create = $this->methodSource(FpcWarmGrantService::class, 'create');
        $rotate = $this->methodSource(FpcWarmGrantService::class, 'rotate');
        $list = $this->methodSource(FpcWarmGrantService::class, 'listAll');
        $seal = $this->methodSource(FpcWarmGrantService::class, 'sealToken');
        $reveal = $this->methodSource(FpcWarmGrantService::class, 'revealToken');

        self::assertStringContainsString('$this->sealToken($token)', $create);
        self::assertStringContainsString('token_seal_failed', $create);
        self::assertStringContainsString('schema_fields_TOKEN_SECRET', $create);
        self::assertStringContainsString('find()->fetch()', $rotate);
        self::assertStringContainsString('$this->sealToken($token)', $rotate);
        self::assertStringContainsString('$this->revealToken($r)', $list);
        self::assertStringContainsString("'copy_token'", $list);
        self::assertStringContainsString('FpcWarmTokenCipher::seal', $seal);
        self::assertStringContainsString('FpcWarmTokenCipher::unseal', $reveal);
        self::assertStringContainsString('hash_equals', $reveal);
    }

    public function testGrantTableCopiesFullTokenAndDropsLastFourCopy(): void
    {
        $tpl = (string)\file_get_contents(\dirname(__DIR__, 3) . '/view/templates/backend/FpcWarm/index.phtml');
        self::assertStringContainsString("copy_token", $tpl);
        self::assertStringContainsString("data-fw-copy=\"<?= \$attr(\$copyToken) ?>\"", $tpl);
        self::assertStringContainsString("<?= __('复制 token') ?>", $tpl);
        self::assertStringNotContainsString('复制末位', $tpl);
        self::assertStringNotContainsString("\$attr('****' . \$hint)", $tpl);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string)$ref->getFileName());
        self::assertIsArray($lines);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
