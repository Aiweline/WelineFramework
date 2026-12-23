<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Cron;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cron\CronTaskInterface;
use Weline\Theme\Cron\ThemeGenerationGc;

/**
 * 主题代次 GC 定时任务的契约：全量回收（全部主题/范围），不再写死单个主题。
 */
final class ThemeGenerationGcContractTest extends TestCase
{
    public function testCronDelegatesToFleetGcWithoutHardcodedTheme(): void
    {
        $source = (string)\file_get_contents(
            (new \ReflectionClass(ThemeGenerationGc::class))->getFileName() ?: ''
        );

        self::assertStringContainsString('gcAllScopes', $source, '定时任务必须走全量 GC');
        self::assertStringNotContainsString("'motor'", $source, '不得再写死 motor 主题');
        self::assertTrue(\is_a(ThemeGenerationGc::class, CronTaskInterface::class, true));
        self::assertSame('0 4 * * *', (new ThemeGenerationGc())->cron_time());
    }
}
