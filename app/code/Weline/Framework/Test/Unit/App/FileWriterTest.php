<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\FileWriter;

/**
 * P11 第四批：FileWriter 只负责打开并写入文件。
 */
final class FileWriterTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'weline-file-writer-' . \bin2hex(\random_bytes(6)) . '.txt';
    }

    protected function tearDown(): void
    {
        @\unlink($this->file);
    }

    public function testWriteCreatesFileWithContent(): void
    {
        self::assertTrue((new FileWriter())->write($this->file, 'first'));
        self::assertSame('first', (string)\file_get_contents($this->file));
    }

    public function testOpenOverwritesExistingContent(): void
    {
        \file_put_contents($this->file, 'old');
        self::assertTrue((new FileWriter())->open($this->file, 'second'));
        self::assertSame('second', (string)\file_get_contents($this->file));
    }
}
