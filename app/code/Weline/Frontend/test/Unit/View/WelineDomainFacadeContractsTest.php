<?php

declare(strict_types=1);

namespace Weline\Frontend\Test\Unit\View;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Minify\Js\JsMin;

final class WelineDomainFacadeContractsTest extends TestCase
{
    public function testCustomerAndCheckoutFacadesAreExportedFromWelineJs(): void
    {
        $root = dirname(__DIR__, 7);
        $src = (string)file_get_contents($root . '/app/code/Weline/Frontend/view/statics/js/weline.js');
        $min = (string)file_get_contents($root . '/app/code/Weline/Frontend/view/statics/js/weline.min.js');

        self::assertStringContainsString('Weline.customer = customerFacade;', $src);
        self::assertStringContainsString('Weline.checkout = checkoutFacade;', $src);
        self::assertStringContainsString('window.Weline.customer = customerFacade;', $src);
        self::assertStringContainsString('window.Weline.checkout = checkoutFacade;', $src);

        // 登录必须主线程 fetch POST（Cookie 落页面 jar），禁止走 BinQuery Worker 登录
        self::assertStringContainsString("return fetch(action, {\n                    method: 'POST',", $src);
        self::assertStringNotContainsString("resourceCall('account', 'login'", $src);

        // 常用开发者入口齐全
        foreach (['isLoggedIn', 'getUser', 'current', 'login', 'logout', 'updateProfile', 'updatePassword', 'onChange'] as $m) {
            self::assertStringContainsString($m . ': function', $src);
        }
        foreach (['getData', 'getCart', 'summary', 'count', 'addItem', 'updateItem', 'removeItem', 'clearCart', 'freezeQuote', 'submitV2', 'placeOrder', 'onChange'] as $m) {
            self::assertStringContainsString($m . ': function', $src);
        }

        self::assertStringContainsString('ensureGuestToken: ensureGuestToken', $src);

        // min 构建包含门面核心导出
        self::assertStringContainsString('Weline.customer=customerFacade', $min);
        self::assertStringContainsString('Weline.checkout=checkoutFacade', $min);
    }

    public function testAccountShellHydrationUsesCustomerFacadeWithFallback(): void
    {
        $root = dirname(__DIR__, 7);
        $js = (string)file_get_contents($root . '/app/code/Weline/Customer/view/statics/js/account-index.js');
        self::assertStringContainsString('window.Weline.customer.current({ force: true })', $js);
        self::assertStringContainsString('function runAccountShellHydration()', $js);
        self::assertStringContainsString("document.documentElement.setAttribute('data-account-shell-state', 'ready');", $js);
    }
}
