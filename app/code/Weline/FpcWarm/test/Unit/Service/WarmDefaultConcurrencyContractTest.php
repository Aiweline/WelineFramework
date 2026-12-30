<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * CLI/巡检省略 --concurrency/--batch 时传入 0，必须落到模块默认，
 * 不得 max(1, 0) 压成单 worker、单页一批（playinginchina 1.4 万页会烤十小时）。
 */
final class WarmDefaultConcurrencyContractTest extends TestCase
{
    public function testZeroConcurrencyAndBatchUseModuleDefaults(): void
    {
        $src = (string)\file_get_contents((new \ReflectionClass(FpcWarmSenderService::class))->getFileName());
        self::assertStringContainsString('FpcWarmProcessPool::DEFAULT_CONCURRENCY', $src);
        self::assertStringContainsString('if ($concurrency <= 0)', $src);
        self::assertStringContainsString('if ($batchSize <= 0)', $src);
        self::assertStringContainsString('self::BATCH_SIZE', $src);
        self::assertStringNotContainsString(
            "max(1, (int)(\$target['concurrency'] ?? FpcWarmProcessPool::DEFAULT_CONCURRENCY))",
            $src
        );
        self::assertStringNotContainsString(
            "max(1, (int)(\$target['batch'] ?? self::BATCH_SIZE))",
            $src
        );
    }
}
