<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\StorefrontHomepageLayoutHtmlBag;

/**
 * 诊断 query（_wb_nc / 穿章）不得把首页 layout bag 拆成一次性 key。
 */
final class HomepageLayoutHtmlBagDiagQueryContractTest extends TestCase
{
    public function testDiagQueryKeysAreIgnoredByHomepageLayoutBag(): void
    {
        $src = (string)\file_get_contents((string)(new \ReflectionClass(StorefrontHomepageLayoutHtmlBag::class))->getFileName());
        self::assertNotSame('', $src);
        self::assertStringContainsString('BAG_IGNORED_QUERY_KEYS', $src);
        self::assertStringContainsString("'_wb_nc'", $src);
        self::assertStringContainsString("'wls_tpl_perf'", $src);
        self::assertStringContainsString("'w_fpc_pierce'", $src);
        self::assertStringContainsString('self::BAG_IGNORED_QUERY_KEYS', $src);
        self::assertStringNotContainsString("\$ignored = [", $src);
    }
}
