<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmLocalOriginSource;

/**
 * 自协助本地直读：warmed 清单从本站 var/fpc-warm/warmed-*.jsonl 取并集。
 *
 * 这条口径必须与 SyncActions::doWarmed 的 HTTP 端点一致——巡检在自协助形态下
 * 改走本地直读，若两边口径不同，TTL 到期/缺失页就会算错（多烤或漏烤）。
 */
final class LocalOriginSourceWarmedTest extends TestCase
{
    private string $bp = '';

    protected function setUp(): void
    {
        $this->bp = \sys_get_temp_dir() . '/fpcwarm-local-' . \bin2hex(\random_bytes(4));
        \mkdir($this->bp . '/var/fpc-warm', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ((array)\glob($this->bp . '/var/fpc-warm/warmed-*.jsonl') as $file) {
            @\unlink((string)$file);
        }
        @\rmdir($this->bp . '/var/fpc-warm');
        @\rmdir($this->bp . '/var');
        @\rmdir($this->bp);
    }

    public function testWarmedUnionsAllJsonlFilesAndSkipsBlankLines(): void
    {
        \file_put_contents($this->bp . '/var/fpc-warm/warmed-default.jsonl', "/a\n/b\n");
        \file_put_contents($this->bp . '/var/fpc-warm/warmed-other.jsonl', "/b\n/c\n");

        $warmed = (new FpcWarmLocalOriginSource($this->bp))->warmed();

        self::assertSame(['/a', '/b', '/c'], $warmed['urls']);
        self::assertSame([], $warmed['times']);
    }

    public function testWarmedIsEmptyWithoutJsonlFiles(): void
    {
        $warmed = (new FpcWarmLocalOriginSource($this->bp))->warmed();

        self::assertSame([], $warmed['urls']);
        self::assertSame([], $warmed['times']);
    }
}
