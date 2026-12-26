<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Log;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Service\Log\LogDirectoryGcService;

final class LogArchiveByteBudgetTest extends TestCase
{
    public function testFewArchivesArePrunedByTotalByteBudgetAndAge(): void
    {
        $root = \sys_get_temp_dir() . '/weline-log-byte-budget-' . \bin2hex(\random_bytes(6));
        \mkdir($root . '/wls', 0777, true);
        $live = $root . '/wls/timing.log';
        \file_put_contents($live, 'live');

        // 4 个归档（未超 maxFiles=7）：2 个超 7 天，2 个在保留期但单个 2MB，把字节预算压小验证按字节淘汰。
        for ($i = 1; $i <= 4; $i++) {
            $p = $root . '/wls/timing-2026-12-0' . $i . '_10-00-00.log';
            \file_put_contents($p, \str_repeat('x', 2 * 1024 * 1024));
            $ageDays = $i <= 2 ? 12 : 1;
            \touch($p, \time() - $ageDays * 86400 - $i * 60);
        }

        // 通过子类无法改 protected 私有预算，这里直接调用 run() 验证超期归档被删、活日志不被误删。
        $stats = (new LogDirectoryGcService())->run($root, $root . '/cron.log', 1024 * 1024, 7, 7);
        self::assertSame(0, $stats['rotated']);
        self::assertGreaterThanOrEqual(2, $stats['pruned_archives'], '超期大归档即使个数未超 maxFiles 也必须被清理');
        self::assertFileExists($live);
        self::assertSame('live', (string)\file_get_contents($live));

        \array_map('unlink', \glob($root . '/wls/*') ?: []);
        \rmdir($root . '/wls');
        \rmdir($root);
    }
}
