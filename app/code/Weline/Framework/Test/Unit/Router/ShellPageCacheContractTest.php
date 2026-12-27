<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

use PHPUnit\Framework\TestCase;
use Weline\Checkout\Service\CheckoutStorefrontSsrService;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\RequestContext;

/**
 * 匿名页壳 FPC 白名单与「无 session Cookie 才允许构建共享壳」契约测试。
 */
final class ShellPageCacheContractTest extends TestCase
{
    private function newCoordinator(): FullPageCacheCoordinator
    {
        $ref = new \ReflectionClass(FullPageCacheCoordinator::class);
        return $ref->newInstanceWithoutConstructor();
    }

    private function callPriv(FullPageCacheCoordinator $c, string $method, array $args = []): mixed
    {
        $m = new \ReflectionMethod(FullPageCacheCoordinator::class, $method);
        return $m->invoke($c, ...$args);
    }

    public function testShellWhitelistIsExactAndNeverCoversActionOrTokenRoutes(): void
    {
        $ref = new \ReflectionClass(FullPageCacheCoordinator::class);
        $map = $ref->getReflectionConstant('SHELL_PAGE_CACHE_TTLS')->getValue();
        self::assertIsArray($map);
        self::assertSame([
            '/cart', '/cart/index', '/checkout', '/checkout/index',
            '/customer/account', '/customer/account/index', '/customer/account/login',
        ], array_keys($map));
        foreach ($map as $ttl) {
            self::assertGreaterThanOrEqual(60, $ttl);
        }

        $c = $this->newCoordinator();
        $prevWebsite = WelineEnv::get('website_url', '');
        WelineEnv::set('website_url', '', 'shell cache unit test');
        try {
            self::assertTrue($this->callPriv($c, 'isShellPageCachePath', ['https://example.test/zh_Hans_CN/cart?foo=1']));
            self::assertTrue($this->callPriv($c, 'isShellPageCachePath', ['/checkout?continue=1']));
            self::assertFalse($this->callPriv($c, 'isShellPageCachePath', ['https://example.test/customer/account/logout']));
            self::assertFalse($this->callPriv($c, 'isShellPageCachePath', ['https://example.test/checkout/success']));
            self::assertFalse($this->callPriv($c, 'isShellPageCachePath', ['https://example.test/customer/account/index/sidebar-content']));
        } finally {
            WelineEnv::set('website_url', $prevWebsite, 'restore website_url');
        }
    }

    public function testShellBuildRefusesSessionBearingRequests(): void
    {
        $c = $this->newCoordinator();
        $prevCookie = WelineEnv::server('HTTP_COOKIE', '');
        $prevReqCookie = $_COOKIE['WELINE_CUSTOMER_SESSID'] ?? null;
        unset($_COOKIE['WELINE_CUSTOMER_SESSID']);
        WelineEnv::set('server.http_cookie', '', 'shell cache unit test');
        RequestContext::set('fpc.engine_identity_url', 'https://example.test/cart');
        try {
            $sessionId = str_repeat('a', 32);
            // 纯公开 Cookie（无 session）可以构建壳缓存
            $_COOKIE = ['foo' => 'bar'];
            WelineEnv::set('server.http_cookie', 'foo=bar', 'shell cache unit test');
            self::assertFalse($this->callPriv($c, 'requestCarriesFrontendSessionCookie', ['https://example.test/cart']));
            self::assertTrue($this->callPriv($c, 'canBuildSharedShellForCurrentRequest'));

            // 带前台 session Cookie（哪怕只是匿名购物车会话）禁止写入共享缓存
            $_COOKIE = [];
            WelineEnv::set('server.http_cookie', 'foo=bar; WELINE_CUSTOMER_SESSID=' . $sessionId, 'shell cache unit test');
            self::assertTrue($this->callPriv($c, 'requestCarriesFrontendSessionCookie', ['https://example.test/cart']));
            self::assertFalse($this->callPriv($c, 'canBuildSharedShellForCurrentRequest'));

            // 非白名单普通公开页不受 session Cookie 构建门影响
            RequestContext::set('fpc.engine_identity_url', 'https://example.test/some-public-product');
            self::assertTrue($this->callPriv($c, 'canBuildSharedShellForCurrentRequest'));
        } finally {
            RequestContext::remove('fpc.engine_identity_url');
            WelineEnv::set('server.http_cookie', (string)$prevCookie, 'restore cookie header');
            if ($prevReqCookie !== null) {
                $_COOKIE['WELINE_CUSTOMER_SESSID'] = $prevReqCookie;
            }
            $_COOKIE = [];
        }
    }

    public function testCheckoutShellPayloadDoesNotShortCircuitHydrationOrCarryTokens(): void
    {
        $ref = new \ReflectionClass(CheckoutStorefrontSsrService::class);
        /** @var CheckoutStorefrontSsrService $ssr */
        $ssr = $ref->newInstanceWithoutConstructor();
        $payload = $ssr->buildShellOnly();

        self::assertTrue($payload['shell']);
        self::assertFalse($payload['ready']);
        self::assertSame('', $payload['quote_token']);
        self::assertSame([], $payload['items']);
        self::assertSame('', $payload['shipping_methods_html']);
        self::assertSame('', $payload['payment_methods_html']);
        self::assertIsArray($payload['cart']);
        self::assertArrayNotHasKey('is_empty', $payload['cart'], 'shell cart must not set is_empty=true (would skip getData hydrate)');
        self::assertSame([], $payload['cart']['items']);
    }

    public function testCoordinatorWiringUsesShellGatesInBuildAndPolicy(): void
    {
        $src = (string)file_get_contents((new \ReflectionClass(FullPageCacheCoordinator::class))->getFileName());
        self::assertStringContainsString('if (!$this->canBuildSharedShellForCurrentRequest())', $src);
        self::assertStringContainsString('self::SHELL_PAGE_CACHE_TTLS[$shellKey]', $src);
        self::assertStringContainsString('+shell-page-cache', $src);
        self::assertStringContainsString('if ($this->isShellPageCachePath($this->getRawFullUri()))', $src);
    }
}
