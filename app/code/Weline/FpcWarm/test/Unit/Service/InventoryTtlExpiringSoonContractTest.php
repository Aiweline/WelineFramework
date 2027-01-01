<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmAssistWatchService;
use Weline\FpcWarm\Service\FpcWarmSenderService;
use Weline\FpcWarm\Service\FpcWarmTtlInventory;

/**
 * 盘点 TTL 即将过期契约（到期前立刻重烤）：
 * 即将过期与已过期互斥；无 TTL / 缺 warmed_at 不按时间分类；
 * 窗宽 max(60, floor(ttl*10%))；清单最多 200 条且完整计数保留；
 * 巡检 warm_pending = missing + expired + expiring_soon，missing_expired 范围包含即将过期页。
 */
final class InventoryTtlExpiringSoonContractTest extends TestCase
{
    public function testSoonAndExpiredAreMutex(): void
    {
        $now = 1_700_000_000;
        $ttl = 600;

        $expiredAt = $now - $ttl;
        self::assertTrue(FpcWarmTtlInventory::isExpired(true, $ttl, $expiredAt, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, $ttl, $expiredAt, $now));
        self::assertSame(0, FpcWarmTtlInventory::remainingSeconds($ttl, $expiredAt, $now));

        $soonAt = $now - ($ttl - 60);
        self::assertFalse(FpcWarmTtlInventory::isExpired(true, $ttl, $soonAt, $now));
        self::assertTrue(FpcWarmTtlInventory::isExpiringSoon(true, $ttl, $soonAt, $now));
        self::assertSame(60, FpcWarmTtlInventory::remainingSeconds($ttl, $soonAt, $now));
    }

    public function testNoTtlIsNeitherExpiredNorSoon(): void
    {
        $now = 1_700_000_000;
        $warmedAt = $now - 10_000;
        self::assertFalse(FpcWarmTtlInventory::isExpired(true, 0, $warmedAt, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, 0, $warmedAt, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpired(true, -1, $warmedAt, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, -1, $warmedAt, $now));
    }

    public function testMissingWarmedAtIsNeitherExpiredNorSoon(): void
    {
        $now = 1_700_000_000;
        $ttl = 600;
        self::assertFalse(FpcWarmTtlInventory::isExpired(true, $ttl, 0, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, $ttl, 0, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpired(true, $ttl, -5, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, $ttl, -5, $now));
    }

    public function testSoonWindowIsMaxOfSixtyAndTenPercent(): void
    {
        $now = 1_700_000_000;

        self::assertSame(60, FpcWarmTtlInventory::soonWindowSeconds(600));
        self::assertTrue(FpcWarmTtlInventory::isExpiringSoon(true, 600, $now - (600 - 60), $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, 600, $now - (600 - 61), $now));

        self::assertSame(60, FpcWarmTtlInventory::soonWindowSeconds(100));
        self::assertTrue(FpcWarmTtlInventory::isExpiringSoon(true, 100, $now - (100 - 60), $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, 100, $now - (100 - 61), $now));

        self::assertSame(100, FpcWarmTtlInventory::soonWindowSeconds(1000));
        self::assertTrue(FpcWarmTtlInventory::isExpiringSoon(true, 1000, $now - (1000 - 100), $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(true, 1000, $now - (1000 - 101), $now));
        self::assertTrue(FpcWarmTtlInventory::isExpiringSoon(true, 1000, $now - (1000 - 1), $now));
    }

    public function testUnwarmedPageIsNeitherExpiredNorSoon(): void
    {
        $now = 1_700_000_000;
        self::assertFalse(FpcWarmTtlInventory::isExpired(false, 600, $now - 600, $now));
        self::assertFalse(FpcWarmTtlInventory::isExpiringSoon(false, 600, $now - 540, $now));
    }

    public function testSortAndCapKeepsFullCountSeparateFromPageList(): void
    {
        $pages = [];
        for ($i = 0; $i < 250; $i++) {
            $pages[] = [
                'path' => '/p/' . \str_pad((string)(249 - $i), 3, '0', \STR_PAD_LEFT),
                'category' => 'product',
                'ttl' => 600,
                'remaining_seconds' => ($i % 50) + 1,
                'warmed_at' => 1_700_000_000,
                'need_requeue' => 'soon',
            ];
        }
        $fullCount = \count($pages);
        $listed = FpcWarmTtlInventory::sortAndLimitPages($pages);

        self::assertSame(250, $fullCount);
        self::assertCount(FpcWarmTtlInventory::EXPIRING_SOON_PAGE_LIMIT, $listed);
        self::assertSame(200, \count($listed));
        self::assertLessThan($fullCount, \count($listed));

        $prevRemaining = 0;
        $prevPath = '';
        foreach ($listed as $idx => $page) {
            self::assertSame('soon', $page['need_requeue']);
            $remaining = (int)$page['remaining_seconds'];
            $path = (string)$page['path'];
            if ($idx > 0) {
                self::assertTrue(
                    $remaining > $prevRemaining
                    || ($remaining === $prevRemaining && \strcmp($path, $prevPath) >= 0)
                );
            }
            $prevRemaining = $remaining;
            $prevPath = $path;
        }
        self::assertSame(1, (int)$listed[0]['remaining_seconds']);
    }

    public function testInventorySuccessPayloadAddsDisplayFields(): void
    {
        $src = $this->methodSource(FpcWarmSenderService::class, 'inventory');
        self::assertStringContainsString("'expiring_soon'", $src);
        self::assertStringContainsString("'requeue_now'", $src);
        self::assertStringContainsString("'requeue_soon'", $src);
        self::assertStringContainsString("'expiring_soon_pages'", $src);
        self::assertStringContainsString("'need_requeue' => 'soon'", $src);
        self::assertStringContainsString('FpcWarmTtlInventory::isExpired', $src);
        self::assertStringContainsString('FpcWarmTtlInventory::isExpiringSoon', $src);
        self::assertStringContainsString('FpcWarmTtlInventory::sortAndLimitPages', $src);
        self::assertStringContainsString("['ok' => false, 'reason' => 'warmed_list_unavailable']", $src);
        self::assertDoesNotMatchRegularExpression(
            "/'ok'\\s*=>\\s*false[\\s\\S]{0,80}'expiring_soon'\\s*=>\\s*0/",
            $src
        );
    }

    public function testWatchWarmPendingIncludesExpiringSoon(): void
    {
        $src = $this->methodSource(FpcWarmAssistWatchService::class, 'tickAssist');
        self::assertNotSame('', $src);
        self::assertStringContainsString("\$inventory['missing']", $src);
        self::assertStringContainsString("\$inventory['expired']", $src);
        self::assertStringContainsString("\$inventory['expiring_soon']", $src);
        self::assertMatchesRegularExpression(
            '/\$warmPending\s*=\s*[^;]*\$inventory\[\'missing\'\][^;]*\$inventory\[\'expired\'\][^;]*\$inventory\[\'expiring_soon\'\]/',
            $src
        );
    }

    public function testScopeLocsMissingExpiredIncludesSoon(): void
    {
        $src = $this->methodSource(FpcWarmSenderService::class, 'scopeLocs');
        self::assertStringContainsString(
            '$expired = $isWarmed && $ttl > 0 && $at > 0 && ($now - $at) >= $ttl;',
            $src
        );
        self::assertStringContainsString('FpcWarmTtlInventory::isExpiringSoon', $src);
        self::assertStringContainsString('return !$isWarmed || $expired || $expiringSoon;', $src);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionClass($class);
        if (!$ref->hasMethod($method)) {
            return '';
        }
        $m = $ref->getMethod($method);
        $file = (string)$m->getFileName();
        $lines = \file($file);
        if ($lines === false) {
            return '';
        }

        return \implode('', \array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }
}
