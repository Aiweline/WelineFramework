<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Router\FullPageCacheCoordinator;

/**
 * 硬门精确豁免表：只放行「公开只读」的整条路径，不做段级放宽。
 */
final class HardGateExemptPathTest extends TestCase
{
    public function testSwitcherCatalogIsExemptWhileItsFamilyStaysHardExcluded(): void
    {
        $previousWebsite = WelineEnv::get('website_url', '');
        $reflection = new \ReflectionClass(FullPageCacheCoordinator::class);
        $coordinator = $reflection->newInstanceWithoutConstructor();
        $excluded = $reflection->getMethod('isExcludedFrontendPath');
        WelineEnv::set('website_url', '', 'hard gate exempt path test');
        try {
            // 精确豁免：公开只读的 i18n 语言切换目录
            self::assertFalse(
                $excluded->invoke($coordinator, 'https://example.test/i18n/frontend/switcher/catalog'),
                'switcher catalog must be exempt'
            );
            self::assertFalse(
                $excluded->invoke($coordinator, 'https://example.test/zh_Hans_CN/i18n/frontend/switcher/catalog?display_locale_code=zh_Hans_CN'),
                'locale prefix and query string must not defeat the exemption'
            );

            // 同族其余 i18n 私有面仍硬排除
            self::assertTrue(
                $excluded->invoke($coordinator, 'https://example.test/i18n/frontend/inline-edit/collect'),
                'inline-edit stays hard excluded'
            );

            // 豁免是整路径精确匹配，不是前缀放宽
            self::assertTrue(
                $excluded->invoke($coordinator, 'https://example.test/i18n/frontend/switcher/catalog/extra'),
                'exemption must not widen to descendants'
            );

            // 精确豁免：前台登录页 GET 匿名壳（含 locale 前缀与 referer 查询）
            self::assertFalse(
                $excluded->invoke($coordinator, 'https://example.test/customer/account/login'),
                'login shell must be exempt for FPC'
            );
            self::assertFalse(
                $excluded->invoke($coordinator, 'https://example.test/zh_Hans_CN/customer/account/login?referer=https%3A%2F%2Fexample.test%2F'),
                'locale prefix and referer query must not defeat login exemption'
            );
            // 匿名页壳精确豁免：购物车、结算、账户中心（含 /index 别名与 locale 前缀）
            foreach (['/cart', '/cart/index', '/checkout', '/checkout/index', '/customer/account', '/customer/account/index'] as $shellPath) {
                self::assertFalse(
                    $excluded->invoke($coordinator, 'https://example.test/zh_Hans_CN' . $shellPath . '?referer=%2F'),
                    $shellPath . ' anonymous shell must be exempt for FPC'
                );
            }

            // 精确匹配不泛化到退出、侧栏接口、支付结果、订单等副作用或私密面
            foreach ([
                '/customer/account/logout',
                '/customer/account/index/sidebar-content',
                '/customer/account/order/list',
                '/customer/order/list',
                '/checkout/success',
                '/checkout/cart',
                '/checkout/payment',
            ] as $sensitivePath) {
                self::assertTrue(
                    $excluded->invoke($coordinator, 'https://example.test' . $sensitivePath),
                    $sensitivePath . ' must stay hard excluded from FPC'
                );
            }
            self::assertTrue(
                $excluded->invoke($coordinator, 'https://example.test/customer/account/login/logout'),
                'login path descendants stay excluded'
            );

            // 段级黑名单本身未被削弱
            self::assertTrue(
                $excluded->invoke($coordinator, 'https://example.test/customer/order/list'),
                'customer segment stays excluded'
            );

            // 静态资源判定不受豁免影响
            self::assertTrue(
                $excluded->invoke($coordinator, 'https://example.test/static/app.js'),
                'static assets stay excluded'
            );
        } finally {
            WelineEnv::set('website_url', $previousWebsite, 'restore hard gate exempt path test');
        }
    }
}
