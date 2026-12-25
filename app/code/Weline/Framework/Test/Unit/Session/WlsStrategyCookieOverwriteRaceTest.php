<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Session;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Http\CookieScope;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Session\Strategy\WlsStrategy;
use Weline\Framework\Session\Storage\SessionStorageInterface;

final class WlsStrategyCookieOverwriteRaceTest extends TestCase
{
    protected function setUp(): void
    {
        HeaderCollector::reset();
    }

    protected function tearDown(): void
    {
        CookieScope::setPolicyResolverOverride(null);
        HeaderCollector::reset();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
    }

    public function testExistingActiveWireCookieIsNotReemittedOnSessionRead(): void
    {
        $this->bootScopeWithWireCookie('sess-old-anon-id');
        $storage = $this->createMock(SessionStorageInterface::class);
        $storage->method('read')->with('sess-old-anon-id')->willReturn(['foo' => 'bar']);
        $strategy = $this->strategy($storage);

        $data = [];
        $id = $strategy->initialize('sess-old-anon-id', $data);

        self::assertSame('sess-old-anon-id', $id);
        self::assertSame(['foo' => 'bar'], $data);
        // A parallel stale response must not emit Set-Cookie that could overwrite
        // a newer session cookie already rotated by login/register/logout.
        foreach (HeaderCollector::getInstance()->formatSetCookieHeaderLines() as $line) {
            self::assertStringNotContainsString('WELINE_CUSTOMER_SESSID_w0=', $line);
        }
    }

    public function testUnscopedAliasCookieStillNormalizesToActiveWireName(): void
    {
        $this->bootScopeWithWireCookie(null, ['WELINE_CUSTOMER_SESSID' => 'sess-legacy-alias']);
        $storage = $this->createMock(SessionStorageInterface::class);
        $storage->method('read')->willReturn([]);
        $strategy = $this->strategy($storage);

        $data = [];
        $id = $strategy->initialize(null, $data);

        self::assertNotSame('', $id);
        $lines = HeaderCollector::getInstance()->formatSetCookieHeaderLines();
        $matched = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, 'WELINE_CUSTOMER_SESSID_w0=' . $id . ';')) {
                $matched = true;
            }
        }
        self::assertTrue($matched, 'New minted session must still Set-Cookie on active wire name');
    }

    public function testRegenerateAlwaysAssertsRotatedCookie(): void
    {
        $this->bootScopeWithWireCookie('sess-before-login');
        $storage = $this->createMock(SessionStorageInterface::class);
        $storage->method('read')->willReturn([]);
        $strategy = $this->strategy($storage);

        $newId = $strategy->regenerate('sess-before-login', [], true, 3600);

        self::assertNotSame('sess-before-login', $newId);
        $matched = false;
        foreach (HeaderCollector::getInstance()->formatSetCookieHeaderLines() as $line) {
            if (str_starts_with($line, 'WELINE_CUSTOMER_SESSID_w0=' . $newId . ';')) {
                $matched = true;
            }
        }
        self::assertTrue($matched, 'Session rotation must always emit Set-Cookie for the new id');
    }

    private function bootScopeWithWireCookie(?string $wireValue, array $extra = []): void
    {
        CookieScope::setPolicyResolverOverride(static fn(): array => [
            'active' => true,
            'name_suffix' => '_w0',
            'name_suffix_pattern' => '/_w\d+$/',
            'mount_path' => '/',
            'expire_unscoped_aliases' => true,
            'revision' => 'test',
        ]);
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('wls-cookie-race-test');
        $cookies = $extra;
        if ($wireValue !== null) {
            $cookies['WELINE_CUSTOMER_SESSID_w0'] = $wireValue;
        }
        Context::current()->set('input.server.HTTP_HOST', 'shop.test');
        Context::current()->set('input.host', 'shop.test');
        Context::current()->set('input.cookie', $cookies);
    }

    private function strategy(SessionStorageInterface $storage): WlsStrategy
    {
        return new WlsStrategy($storage, [
            'lifetime' => 3600,
            'cookie_legacy_name' => 'WELINE_CUSTOMER_SESSID',
            'session_area' => 'frontend',
        ]);
    }
}
