<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Localization\LocalizationProviderInterface;
use Weline\Framework\App\Localization\LocalizationProviderRegistry;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Context;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;

\defined('BP') || \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);
\defined('DS') || \define('DS', \DIRECTORY_SEPARATOR);

final class LocalizationProviderRegistryTest extends TestCase
{
    private string $registryFile;

    protected function setUp(): void
    {
        $this->registryFile = sys_get_temp_dir() . '/weline-localization-providers-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->registryFile)) {
            unlink($this->registryFile);
        }
    }

    public function testNarrowProviderWinsAndGlobalProviderAnswersExistence(): void
    {
        $registry = $this->registry([
            'localization_provider.global' => GlobalLocalizationProvider::class,
            'localization_provider.website' => WebsiteLocalizationProvider::class,
        ]);

        self::assertSame(['zh_Hans_CN'], $registry->preferredLanguageCodes());
        self::assertSame(['CNY'], $registry->preferredCurrencyCodes());
        self::assertSame('zh_Hans_CN', $registry->preferredDefaultLanguage());
        self::assertSame('CNY', $registry->preferredDefaultCurrency());
        self::assertTrue($registry->supportsLanguage('en_US'));
        self::assertTrue($registry->supportsCurrency('USD'));
        self::assertFalse($registry->supportsCurrency('EUR'));
    }

    public function testWorksWhenOptionalNarrowProviderIsAbsent(): void
    {
        $registry = $this->registry([
            'localization_provider.global' => GlobalLocalizationProvider::class,
        ]);

        self::assertSame(['en_US'], $registry->preferredLanguageCodes());
        self::assertSame(['USD'], $registry->preferredCurrencyCodes());
        self::assertNull($registry->preferredDefaultLanguage());
        self::assertNull($registry->preferredDefaultCurrency());
        self::assertSame(['en_US', 'fr_FR'], $registry->preferredInstalledLanguageCodes());
    }

    public function testPreferredDefaultLanguageRespectsMinPriority(): void
    {
        $registry = $this->registry([
            'localization_provider.global' => GlobalLocalizationProvider::class,
            'localization_provider.website' => WebsiteLocalizationProvider::class,
            'localization_provider.backend' => BackendTierLocalizationProvider::class,
        ]);

        self::assertSame('zh_Hans_CN', $registry->preferredDefaultLanguage());
        self::assertSame('ja_JP', $registry->preferredDefaultLanguageWithMinPriority(200));
        self::assertNull($registry->preferredDefaultLanguageWithMinPriority(300));
    }

    public function testProcessMemoIsIsolatedPerWebsiteScope(): void
    {
        $registry = $this->registry([
            'localization_provider.scoped' => ScopedWebsiteLocalizationProvider::class,
        ]);

        $context0 = new Context();
        $context0->set(
            'runtime.request_context.scope_identity',
            ScopeIdentity::website(0, 'default'),
        );
        Context::enter($context0);
        try {
            self::assertSame(['CNY'], $registry->preferredCurrencyCodes());
            self::assertSame(['zh_Hans_CN'], $registry->preferredLanguageCodes());
        } finally {
            Context::leave();
        }

        $context1 = new Context();
        $context1->set(
            'runtime.request_context.scope_identity',
            ScopeIdentity::website(1, 'mro-demo'),
        );
        Context::enter($context1);
        try {
            // A prior website-0 warmup/compute must not poison website 1's catalogue memo.
            self::assertSame(['CNY', 'USD'], $registry->preferredCurrencyCodes());
            self::assertSame(['zh_Hans_CN', 'en_US'], $registry->preferredLanguageCodes());
        } finally {
            Context::leave();
        }
    }

    /** @param array<string, class-string> $provides */
    private function registry(array $provides): LocalizationProviderRegistry
    {
        $compiled = [
            'format' => 1,
            'order' => ['Module_Localization'],
            'modules' => ['Module_Localization' => ['provides' => $provides]],
        ];
        file_put_contents($this->registryFile, '<?php return ' . var_export($compiled, true) . ';');

        return new LocalizationProviderRegistry(new ServiceProviderRegistry($this->registryFile));
    }
}

final class WebsiteLocalizationProvider implements LocalizationProviderInterface
{
    public function priority(): int { return 100; }
    public function languageCodes(): array { return ['zh-Hans-CN']; }
    public function currencyCodes(): array { return ['cny']; }
    public function defaultLanguage(): ?string { return 'zh-Hans-CN'; }
    public function defaultCurrency(): ?string { return 'cny'; }
    public function supportsLanguage(string $code): ?bool { return null; }
    public function supportsCurrency(string $code): ?bool { return null; }
    public function installedLanguageCodes(): ?array { return null; }
}

final class GlobalLocalizationProvider implements LocalizationProviderInterface
{
    public function priority(): int { return 10; }
    public function languageCodes(): array { return ['en_US']; }
    public function currencyCodes(): array { return ['USD']; }
    public function defaultLanguage(): ?string { return null; }
    public function defaultCurrency(): ?string { return null; }
    public function supportsLanguage(string $code): ?bool { return $code === 'en_US'; }
    public function supportsCurrency(string $code): ?bool { return $code === 'USD'; }
    public function installedLanguageCodes(): ?array { return ['en_US', 'fr_FR']; }
}

final class ScopedWebsiteLocalizationProvider implements LocalizationProviderInterface
{
    public function priority(): int { return 100; }
    public function languageCodes(): array
    {
        return ((RequestContext::scopeIdentity()?->websiteId) === 0)
            ? ['zh_Hans_CN']
            : ['zh_Hans_CN', 'en_US'];
    }
    public function currencyCodes(): array
    {
        return ((RequestContext::scopeIdentity()?->websiteId) === 0)
            ? ['CNY']
            : ['CNY', 'USD'];
    }
    public function defaultLanguage(): ?string { return 'zh_Hans_CN'; }
    public function defaultCurrency(): ?string { return 'CNY'; }
    public function supportsLanguage(string $code): ?bool { return null; }
    public function supportsCurrency(string $code): ?bool { return null; }
    public function installedLanguageCodes(): ?array { return null; }
}

final class BackendTierLocalizationProvider implements LocalizationProviderInterface
{
    public function priority(): int { return 200; }
    public function languageCodes(): array { return []; }
    public function currencyCodes(): array { return []; }
    public function defaultLanguage(): ?string { return 'ja_JP'; }
    public function defaultCurrency(): ?string { return null; }
    public function supportsLanguage(string $code): ?bool { return null; }
    public function supportsCurrency(string $code): ?bool { return null; }
    public function installedLanguageCodes(): ?array { return null; }
}
