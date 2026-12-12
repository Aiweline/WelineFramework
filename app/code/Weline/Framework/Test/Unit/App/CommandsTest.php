<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\Commands;

/**
 * P11 第四批：Commands 只读取已编译命令表。
 */
final class CommandsTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @\unlink($file);
        }
    }

    public function testMissingFileYieldsNoCommands(): void
    {
        self::assertSame([], (new Commands($this->tempFile()))->all());
    }

    public function testCompiledTableIsReturned(): void
    {
        $file = $this->tempFile("<?php return ['demo' => 'DemoCommand'];\n");
        self::assertSame(['demo' => 'DemoCommand'], (new Commands($file))->all());
    }

    public function testSentinelTableIsTreatedAsEmpty(): void
    {
        $file = $this->tempFile("<?php return [1];\n");
        self::assertSame([], (new Commands($file))->all());
    }

    private function tempFile(string $content = ''): string
    {
        $file = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'weline-commands-' . \bin2hex(\random_bytes(6)) . '.php';
        if ($content !== '') {
            \file_put_contents($file, $content);
        }
        $this->files[] = $file;

        return $file;
    }
}
