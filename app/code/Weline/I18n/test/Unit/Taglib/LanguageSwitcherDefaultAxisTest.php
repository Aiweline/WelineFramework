<?php

declare(strict_types=1);

namespace Weline\I18n\Test\Unit\Taglib;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\StorefrontRenderContext;
use Weline\I18n\Taglib\LanguageSwitcher;

/**
 * 货币与语言切换必须相互独立：语言目录链接的“省略默认”判据只能取
 * 站点真实的默认货币/语言（Website.default_*），绝不能取当前请求正在
 * 使用的货币/语言，也绝不能把框架兜底值（CNY / zh_Hans_CN）当作站点默认。
 *
 * 回归背景：切换货币会把已选语言“带偏”——根因是默认货币判据读到的是
 * 当前请求货币（ctx->currency）或框架兜底 CNY，于是把非默认的当前货币
 * 误判成默认而省略路径段，服务端再用真实默认补回，用户选择被静默改回。
 */
final class LanguageSwitcherDefaultAxisTest extends TestCase
{
    protected function tearDown(): void
    {
        if (Context::hasCurrent()) {
            RequestContext::cleanup();
            Context::leave();
        }
    }

    private function enterRequestWithContext(string $locale, string $currency, array $row): void
    {
        if (Context::hasCurrent()) {
            RequestContext::cleanup();
            Context::leave();
        }
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('ls-default-axis-' . bin2hex(random_bytes(4)));
        StorefrontRenderContext::install(new StorefrontRenderContext(
            0,
            'default',
            'https://hanfu.example.test',
            null,
            $locale,
            $currency,
            'Asia/Shanghai',
            ['active' => [], 'installed' => []],
            null,
            null,
            ['row' => $row],
            true,
        ));
    }

    private function invoke(string $method): string
    {
        $ref = new ReflectionMethod(LanguageSwitcher::class, $method);
        $ref->setAccessible(true);

        return (string)$ref->invoke(null);
    }

    public function testDefaultCurrencyIsWebsiteDefaultNotCurrentRequestCurrency(): void
    {
        // 请求当前货币 EUR，但站点真实默认货币是 USD。
        $this->enterRequestWithContext('en_US', 'EUR', [
            'default_currency' => 'USD',
            'default_language' => 'en_US',
        ]);

        self::assertSame(
            'USD',
            $this->invoke('defaultCurrency'),
            '默认货币必须取站点真实默认（USD），不得取当前请求货币（EUR）'
        );
    }

    public function testDefaultLanguageIsWebsiteDefaultNotCurrentRequestLocale(): void
    {
        // 请求当前语言 de_DE，但站点真实默认语言是 en_US。
        $this->enterRequestWithContext('de_DE', 'USD', [
            'default_currency' => 'USD',
            'default_language' => 'en_US',
        ]);

        self::assertSame(
            'en_US',
            $this->invoke('defaultLanguage'),
            '默认语言必须取站点真实默认（en_US），不得取当前请求语言（de_DE）'
        );
    }

    public function testDefaultCurrencyFallsBackToStateWhenRowMissing(): void
    {
        // 行快照缺失 currency 时，应走 State（站点供数）而非当前请求货币。
        $this->enterRequestWithContext('zh_Hans_CN', 'EUR', [
            'default_language' => 'zh_Hans_CN',
        ]);

        $resolved = $this->invoke('defaultCurrency');
        self::assertNotSame(
            'EUR',
            $resolved,
            '行缺失 default_currency 时不得把当前请求货币（EUR）当作默认'
        );
    }

    /**
     * 耦合点契约：不同 (当前语言, 当前货币) 的请求，只要站点真实默认固定，
     * defaultCurrency()/defaultLanguage() 必须稳定返回站点默认，绝不随当前请求漂移。
     * 这正是“切货币带偏语言 / 切语言带偏货币”的判据来源。
     */
    public function testDefaultAxisIsStableRegardlessOfCurrentRequest(): void
    {
        $row = ['default_currency' => 'USD', 'default_language' => 'en_US'];
        $cases = [
            ['zh_Hans_CN', 'CNY'],
            ['en_US', 'USD'],
            ['de_DE', 'EUR'],
            ['fr_FR', 'CAD'],
        ];
        foreach ($cases as [$locale, $currency]) {
            $this->enterRequestWithContext($locale, $currency, $row);
            self::assertSame('USD', $this->invoke('defaultCurrency'), "默认货币不随当前货币 {$currency} 漂移");
            self::assertSame('en_US', $this->invoke('defaultLanguage'), "默认语言不随当前语言 {$locale} 漂移");
        }
    }
}
