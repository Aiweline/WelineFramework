<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\State;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Test\Support\ProcessBagRestoreTrait;

/**
 * P2+P8：请求事实唯一权威是 Context 里冻结的 ScopeIdentity；State 只读。
 */
final class StateScopeIdentityTest extends TestCase
{
    use ProcessBagRestoreTrait;

    private ?Context $previousContext = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContext = Context::getCurrent();
        Context::enter(new Context());
        // 自存自还：进程袋原样还原，不把顺序依赖留给下一个用例。
        $this->snapshotProcessBags([
            State::class => [
                'websiteDefaultCurrencyByScope',
                'websiteDefaultLanguageByScope',
                'allowedCurrencyCodeMapsByScope',
                'allowedLanguageCodeMapsByScope',
            ],
        ]);
        $this->writeProcessBag('websiteDefaultCurrencyByScope', []);
        $this->writeProcessBag('websiteDefaultLanguageByScope', []);
        $this->writeProcessBag('allowedCurrencyCodeMapsByScope', []);
        $this->writeProcessBag('allowedLanguageCodeMapsByScope', []);
    }

    protected function tearDown(): void
    {
        $this->restoreProcessBags();
        if ($this->previousContext !== null) {
            Context::enter($this->previousContext);
        }
        parent::tearDown();
    }

    public function testFrozenScopeIdentityIsAuthoritativeOverEnvProjection(): void
    {
        RequestContext::installScopeIdentity(ScopeIdentity::website(7, 'bench'));
        $this->writeProcessBag('websiteDefaultCurrencyByScope', ['id:7' => 'JPY']);

        // 兼容投影被改写也不得改变进程袋的 scope 身份：请求事实只认 Context。
        WelineEnv::set('website_id', '999', 'scope identity authority test');

        self::assertSame('JPY', State::resolveWebsiteDefaultCurrency());
    }

    public function testWithoutRequestIdentityStateFallsBackToEnvDerivation(): void
    {
        WelineEnv::set('website_id', '7', 'no identity fallback test');
        $this->writeProcessBag('websiteDefaultCurrencyByScope', ['id:7' => 'JPY', 'id:999' => 'USD']);

        self::assertSame('JPY', State::resolveWebsiteDefaultCurrency());
    }

    public function testGlobalIdentityKeepsLegacyEnvDerivation(): void
    {
        RequestContext::installScopeIdentity(ScopeIdentity::global());
        WelineEnv::set('website_id', '7', 'global identity fallback test');
        $this->writeProcessBag('websiteDefaultCurrencyByScope', ['id:7' => 'JPY']);

        self::assertSame('JPY', State::resolveWebsiteDefaultCurrency());
    }

    private function writeProcessBag(string $property, array $value): void
    {
        (new \ReflectionProperty(State::class, $property))->setValue(null, $value);
    }
}
