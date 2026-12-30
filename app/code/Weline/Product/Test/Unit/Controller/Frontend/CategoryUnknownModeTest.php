<?php

declare(strict_types=1);

namespace Weline\Product\Test\Unit\Controller\Frontend;

use PHPUnit\Framework\TestCase;
use Weline\Product\Controller\Frontend\Category;

final class CategoryUnknownModeTest extends TestCase
{
    public function testDefaultUnknownCategoryModePreservesSynthesize(): void
    {
        self::assertSame('synthesize', Category::normalizeUnknownCategoryMode(null));
        self::assertSame('synthesize', Category::normalizeUnknownCategoryMode(''));
        self::assertSame('synthesize', Category::normalizeUnknownCategoryMode('unknown-value'));
        self::assertSame('synthesize', Category::normalizeUnknownCategoryMode('synthesize'));
    }

    public function testSupportedModesAreNormalizedCaseInsensitively(): void
    {
        self::assertSame('not_found', Category::normalizeUnknownCategoryMode('not_found'));
        self::assertSame('not_found', Category::normalizeUnknownCategoryMode('  NOT_FOUND '));
        self::assertSame('redirect', Category::normalizeUnknownCategoryMode('Redirect'));
    }

    public function testCategoryControllerReadsGenericConfigWithoutSiteSpecificBranch(): void
    {
        $source = (string)file_get_contents(
            dirname(__DIR__, 4) . '/Controller/Frontend/Category.php'
        );
        self::assertStringContainsString("'unknown_category_mode'", $source);
        self::assertStringContainsString("'Weline_Product'", $source);
        self::assertStringNotContainsString('mro-demo', $source);
        self::assertStringNotContainsString('mro_part', $source);
    }
}
