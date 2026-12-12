<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\App\Env\LogWriter;

/**
 * P11 第三批：LogWriter 只写日志；Env::log 门面签名不变。
 */
final class LogWriterTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'weline-log-writer-' . \bin2hex(\random_bytes(6)) . \DIRECTORY_SEPARATOR;
        \mkdir($this->varDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (!\is_dir($this->varDir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->varDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? \rmdir($entry->getPathname()) : \unlink($entry->getPathname());
        }
        \rmdir($this->varDir);
    }

    public function testCompactEntryIsWrittenUnderInjectedVarDir(): void
    {
        $writer = new LogWriter(fn(): string => $this->varDir);

        self::assertTrue($writer->log('probe', "line-1\nline-2", 'INFO', true, false, 0));
        $file = $this->varDir . 'log' . \DIRECTORY_SEPARATOR . 'probe.log';
        self::assertFileExists($file);
        $content = (string)\file_get_contents($file);
        self::assertStringContainsString('[INFO]', $content);
        self::assertStringContainsString('line-1 line-2', $content);
    }

    public function testVerboseEntryKeepsMultilineContent(): void
    {
        $writer = new LogWriter(fn(): string => $this->varDir);

        self::assertTrue($writer->log('verbose', "first\nsecond", 'ERROR', false, false, 0));
        $content = (string)\file_get_contents($this->varDir . 'log' . \DIRECTORY_SEPARATOR . 'verbose.log');
        self::assertStringContainsString('first', $content);
        self::assertStringContainsString('second', $content);
        self::assertGreaterThanOrEqual(4, \preg_match_all('/-{10,}/', $content), 'Verbose format keeps header/end separator blocks.');
    }

    public function testLogPathResolvesConfiguredDataPath(): void
    {
        $writer = new LogWriter(fn(): string => $this->varDir);

        $resolved = $writer->logPath('error', 'var/log/error.log');
        self::assertStringStartsWith(\rtrim((string)\constant('VAR_DIR'), '/\\'), $resolved);
        self::assertStringEndsWith('error.log', $resolved);
    }

    public function testEnvFacadeStillWritesThroughLogWriter(): void
    {
        $file = Env::varDir() . 'log' . \DIRECTORY_SEPARATOR . 'log_writer_facade_probe.log';
        try {
            self::assertTrue(Env::log('log_writer_facade_probe', 'facade', 'INFO', true, false, 0));
            self::assertFileExists($file);
            self::assertStringContainsString('facade', (string)\file_get_contents($file));
        } finally {
            @\unlink($file);
        }
    }
}
