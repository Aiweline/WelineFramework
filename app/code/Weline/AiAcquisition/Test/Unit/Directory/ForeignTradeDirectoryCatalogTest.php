<?php

declare(strict_types=1);

namespace Weline\AiAcquisition\Test\Unit\Directory;

use PHPUnit\Framework\TestCase;
use Weline\AiAcquisition\Service\Directory\ForeignTradeDirectoryCatalog;

final class ForeignTradeDirectoryCatalogTest extends TestCase
{
    public function testFourteenEntriesWithUrls(): void
    {
        $entries = ForeignTradeDirectoryCatalog::entries();
        self::assertCount(14, $entries);
        foreach ($entries as $e) {
            self::assertNotSame('', (string)($e['id'] ?? ''));
            self::assertNotSame('', (string)($e['url'] ?? ''));
            self::assertNotSame('', (string)($e['name'] ?? ''));
            self::assertNotSame('', (string)($e['how_to'] ?? ''));
            self::assertIsArray($e['markets'] ?? null);
        }
        $ids = array_column($entries, 'id');
        self::assertContains('turingsou', $ids);
        self::assertContains('thomasnet', $ids);
        self::assertContains('yellowpages', $ids);
    }

    public function testMarkdownContainsSourceAndCount(): void
    {
        $md = ForeignTradeDirectoryCatalog::toMarkdown();
        self::assertStringContainsString('zhuanlan.zhihu.com/p/1996991567228068889', $md);
        self::assertStringContainsString('图灵搜', $md);
        self::assertStringContainsString('ThomasNet', $md);
        self::assertGreaterThanOrEqual(14, preg_match_all('#https?://#', $md));
    }
}
