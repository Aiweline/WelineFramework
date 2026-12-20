<?php

declare(strict_types=1);

namespace Weline\FpcWarm\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\FpcWarm\Service\FpcWarmSenderService;

/**
 * 只烤站点已启用语言（2026-12-20 用户指正）：
 *
 * sitemap/hreflang 会列出全部语言变体，但站点只启用其中几种；未启用的前缀线上只会
 * 404/301。强制全量预热实测产生 31,895 条 404 失败，白烧 CPU。
 *
 * 契约：
 *  - 启用池来自目标库 weline_websites_website_language（按 env profile 的库连接查），
 *    不是本机框架库；
 *  - 有语言段的路径只在启用集合内保留；无语言段（默认语言）永远保留；
 *  - 取不到启用池时不过滤（不误删）。
 */
final class EnabledLocaleFilterTest extends TestCase
{
    private function invokeFilter(array $locs, array $enabled): array
    {
        $svc = new FpcWarmSenderService(\sys_get_temp_dir() . '/fpcwarm-locale-filter');
        $method = new \ReflectionMethod($svc, 'filterEnabledLocales');

        return (array)$method->invoke($svc, $locs, $enabled);
    }

    public function testDropsDisabledLocaleVariantsAndKeepsDefaultLanguage(): void
    {
        $locs = [
            '/',
            '/about',
            '/zh_Hans_CN/about',
            '/en_US/about',
            '/fr_CA/about',
            '/cs_CZ/blog/post',
            '/products',
            '/category/women',
        ];
        self::assertSame(
            ['/', '/about', '/zh_Hans_CN/about', '/en_US/about', '/products', '/category/women'],
            $this->invokeFilter($locs, ['en_us', 'zh_hans_cn'])
        );
    }

    public function testNonLocaleLookingPrefixesAreNeverDropped(): void
    {
        $locs = ['/faq', '/blog', '/men', '/products', '/promotion/deals'];
        self::assertSame($locs, $this->invokeFilter($locs, ['en_us']));
    }

    public function testEmptyEnabledPoolLeavesListUntouched(): void
    {
        $locs = ['/', '/fr_CA/about', '/zh_Hans_CN/about'];
        self::assertSame($locs, $this->invokeFilter($locs, []));
    }

    public function testEnabledPoolIsReadFromTargetProfileDatabase(): void
    {
        $src = (string)\file_get_contents((string)(new \ReflectionClass(FpcWarmSenderService::class))->getFileName());
        self::assertStringContainsString('private function enabledLocaleCodes(', $src);
        self::assertStringContainsString('$this->envProfile->read($websiteCode)', $src);
        self::assertStringContainsString('weline_websites_website_language', $src);
    }
}
