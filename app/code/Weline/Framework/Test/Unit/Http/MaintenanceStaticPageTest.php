<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\MaintenanceStaticPage;

final class MaintenanceStaticPageTest extends TestCase
{
    public function testResolveLangFromQueryAndPathOnly(): void
    {
        self::assertSame('en_US', MaintenanceStaticPage::resolveLang('/', 'lang=en_US'));
        self::assertSame('en_US', MaintenanceStaticPage::resolveLang('/en_US/products'));
        // Path beats query when both are present.
        self::assertSame(
            'en_US',
            MaintenanceStaticPage::resolveLang('/en_US/products', 'lang=ja_JP')
        );
        // Language cookies are ignored (path/query only).
        self::assertSame(
            'zh_Hans_CN',
            MaintenanceStaticPage::resolveLang('/', '', 'foo=bar; WELINE_USER_LANG=ja_JP')
        );
        self::assertSame('zh_Hans_CN', MaintenanceStaticPage::resolveLang('/products'));
        self::assertSame(
            'en_US',
            MaintenanceStaticPage::resolveLang('/pub/errors/maintenance/en_US.html')
        );
        self::assertSame(
            'en_US',
            MaintenanceStaticPage::resolveLang('/pub/errors/maintenance/shop/en_US.html')
        );
        self::assertSame(
            '/pub/errors/maintenance/en_US.html',
            MaintenanceStaticPage::publicHtmlUrl('en_US')
        );
        self::assertSame(
            '/pub/errors/maintenance/shop/en_US.html',
            MaintenanceStaticPage::publicHtmlUrl('en_US', 'shop')
        );
    }

    public function testLoadHtmlReturnsFpcLeafWhenPresent(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $marker = 'System Upgrade in Progress';
        $path = \Weline\Framework\Http\Fpc\MaintenanceFpcStore::filePath('default', 'en_US', false);
        $dir = \dirname($path);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents($path, '<!doctype html><html><body>' . $marker . '</body></html>');

        try {
            $html = MaintenanceStaticPage::loadHtml(null, '/en_US/', 'lang=en_US');
            self::assertIsString($html);
            self::assertStringContainsString($marker, (string)$html);
        } finally {
            @\unlink($path);
            @\unlink($path . '.ok');
        }
    }

    /**
     * D-FW-15 同族（2026-11-28）：维护页与 404 同规则——整页文档不得跨语言回落。
     * zh 邻叶命中 fr 请求 = 直接呈递错语言正文，且阻断正确 locale 的按需构建。
     */
    public function testReadNeverFallsBackAcrossLocales(): void
    {
        if (!\defined('BP')) {
            self::markTestSkipped('BP not defined');
        }

        $zhPath = \Weline\Framework\Http\Fpc\MaintenanceFpcStore::filePath('default', 'zh_CN', false);
        $dir = \dirname($zhPath);
        if (!\is_dir($dir)) {
            @\mkdir($dir, 0775, true);
        }
        @\file_put_contents($zhPath, '<!doctype html><html><body>系统正在升级维护中</body></html>');

        try {
            // fr_FR 请求只存在 zh_CN 叶：必须 miss（触发按需构建），不得借邻叶。
            $hit = \Weline\Framework\Http\Fpc\MaintenanceFpcStore::read('default', 'fr_FR', false);
            self::assertNull($hit, 'zh leaf must never serve an fr_FR request');

            // 精确 locale 命中不受影响。
            $exact = \Weline\Framework\Http\Fpc\MaintenanceFpcStore::read('default', 'zh_CN', false);
            self::assertNotNull($exact);
            self::assertSame('zh_CN', (string)$exact['lang']);
        } finally {
            @\unlink($zhPath);
            @\unlink($zhPath . '.ok');
        }
    }

    /**
     * read() 源码契约：不得再引用跨语言回落链（与 StorefrontNotFoundFpcStore 同形状）。
     */
    public function testReadSourceHasNoFallbackChainContract(): void
    {
        $src = (string)\file_get_contents(
            \dirname(__DIR__, 3) . '/Http/Fpc/MaintenanceFpcStore.php'
        );
        $readPos = \strpos($src, 'function read(');
        self::assertNotFalse($readPos);
        $readBody = \substr($src, (int)$readPos, (int)(\strpos($src, 'function publish') - $readPos));
        self::assertStringNotContainsString('langFallbackChain', $readBody);
    }
}
