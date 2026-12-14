<?php

declare(strict_types=1);
namespace Weline\Theme\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\{CacheManager,CachePolicy};
use Weline\Framework\Cache\Contract\{CacheAdapterInterface,NamespaceGenerationInterface};
use Weline\Framework\Cache\Pool\CachePool;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Context;
use Weline\Framework\Database\Connection\Api\Sql\QueryInterface;
use Weline\Framework\Database\Transaction\TransactionState;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\{RequestContext,ThemeApplicationContext};
use Weline\Framework\Session\Auth\AuthenticatedSessionInterface;
use Weline\Framework\Session\Session;
use Weline\Theme\Api\DefaultThemeInterface;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\PreviewRequestInspector;
use Weline\Theme\Service\PreviewTokenService;
use Weline\Theme\Service\ThemeContextService;

final class ThemeContextReuseTest extends TestCase
{
    private string $generation = 'v1';
    private array $entries = [];

    protected function tearDown(): void
    {
        StorefrontScopeHotCache::resetProcessCache();
        ThemeContextService::clearProcessCache();
        ObjectManager::removeInstance(StorefrontScopeHotCache::class);
        ObjectManager::removeInstance(PreviewTokenService::class);
        ObjectManager::removeInstance(DefaultThemeInterface::class);
        if (Context::hasCurrent()) { RequestContext::cleanup(); Context::leave(); }
    }

    public function testPublicBindingReusesThroughProcessAndSharedLayersButModelsStayRequestCopies(): void
    {
        $service = $this->service();
        $this->request('one');
        $this->installApplication(7);
        $first = $service->resolveTheme('frontend');
        self::assertSame(7, $first?->getId());
        $first->setData('name', 'caller mutation');
        for ($i = 0; $i < 24; $i++) {
            self::assertSame('published', $service->resolveTheme('frontend')->getData('name'));
        }
        self::assertSame(1, ThemeContextReuseModel::$loads);

        $this->request('two');
        $this->installApplication(7);
        self::assertSame(7, $service->resolveTheme('frontend')->getId());
        self::assertSame(1, ThemeContextReuseModel::$loads, 'A new request reuses the process memo.');

        ThemeContextService::clearProcessCache();
        StorefrontScopeHotCache::resetProcessCache();
        $this->request('shared');
        $this->installApplication(7);
        self::assertSame(7, $service->resolveTheme('frontend')->getId());
        self::assertSame(1, ThemeContextReuseModel::$loads, 'The shared pool survives a process L1 reset.');
        self::assertNotSame([], $this->entries);
    }

    public function testExplicitScopesAndAreasCannotBorrowTheCurrentRequestBinding(): void
    {
        $service = $this->service();
        $this->request('scope');
        $this->installApplication(7, 'frontend');
        $this->installApplication(8, 'backend');
        self::assertSame(7, $service->resolveTheme('frontend')->getId());
        self::assertSame(8, $service->resolveTheme('backend')->getId());
        self::assertSame(9, $service->resolveThemeForScope('frontend', $this->application(9))->getId());
        self::assertSame(3, ThemeContextReuseModel::$loads);
    }

    public function testTransactionReadsNeverPublishOrReuseThemeSnapshots(): void
    {
        $service = $this->service();
        $this->request('transaction');
        $this->installApplication(7);
        $query = $this->createMock(QueryInterface::class);
        RequestContext::set('framework.database.transaction_states', [
            'unit' => new TransactionState($query, 1, true),
        ]);
        $service->resolveTheme('frontend');
        $service->resolveTheme('frontend');
        self::assertSame(2, ThemeContextReuseModel::$loads);
        self::assertSame([], $this->entries);
        $this->request('committed');
        $this->installApplication(7);
        $service->resolveTheme('frontend');
        self::assertSame(3, ThemeContextReuseModel::$loads);
    }

    public function testExplicitThemeRetainsCallerIdentityAndBypassesPublicResolution(): void
    {
        $service = $this->service();
        $this->request('explicit');
        $theme = (new ThemeContextReuseModel())->setData(['id'=>42]);
        self::assertSame($theme, $service->resolveTheme('frontend', $theme));
        self::assertSame(0, ThemeContextReuseModel::$loads);
        self::assertSame([], $this->entries);
    }

    public function testModuleDefaultApplicationNeverReadsOrFreezesThemeRows(): void
    {
        $defaults = $this->createMock(DefaultThemeInterface::class);
        $defaults->method('getRegisteredDefault')->willReturn(['id'=>9, 'name'=>'legacy']);
        ObjectManager::setInstance(DefaultThemeInterface::class, $defaults);
        $service = $this->service();
        $this->request('legacy-one');
        $this->installApplication(0);
        self::assertSame(9, $service->resolveTheme('frontend')->getId());

        $changed = $this->createMock(DefaultThemeInterface::class);
        $changed->method('getRegisteredDefault')->willReturn(['id'=>10, 'name'=>'legacy']);
        ObjectManager::setInstance(DefaultThemeInterface::class, $changed);
        $this->request('legacy-two');
        self::assertSame(10, $service->resolveTheme('frontend')->getId());
        self::assertSame(0, ThemeContextReuseModel::$loads);
    }

    public function testEditorThemeRowsAreReusedOnlyWithinRequestAndModelsStayIndependent(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => match ($key) {
            'editor_mode' => '1',
            'theme_id' => 7,
            default => $default,
        });
        $preview = $this->preview($request, $this->createMock(PreviewTokenService::class));
        $previousRequest = ObjectManager::getInstance(Request::class);
        ObjectManager::setInstance(Request::class, $request);

        try {
            $service = $this->service($preview);
            $this->request('editor-one');
            $first = $service->resolveTheme('frontend');
            self::assertSame(7, $first?->getId());
            $first->setData('name', 'caller mutation');
            self::assertSame('published', $service->resolveTheme('frontend')?->getData('name'));
            self::assertSame(1, ThemeContextReuseModel::$loads);

            $this->request('editor-two');
            self::assertSame(7, $service->resolveTheme('frontend')?->getId());
            self::assertSame(2, ThemeContextReuseModel::$loads);
        } finally {
            ObjectManager::setInstance(Request::class, $previousRequest);
        }
    }

    public function testTokenPreviewKeepsTokenThemeAuthorityAndReusesOnlyItsRequestRow(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => match ($key) {
            PreviewTokenService::TOKEN_KEY => 'signed-preview-token',
            'theme_id' => 99,
            default => $default,
        });
        $request->method('getUrlPath')->willReturn('/products');
        $request->method('getServer')->willReturn('');
        $request->method('getHeader')->willReturn(null);
        $tokenService = $this->createMock(PreviewTokenService::class);
        $tokenService->method('getCurrentPreviewData')->willReturn([
            'context' => ['frontend_theme_id' => 7, 'scope' => 'default.default.default'],
            'token' => 'signed-preview-token',
        ]);
        ObjectManager::setInstance(PreviewTokenService::class, $tokenService);
        $service = $this->service($this->preview($request, $tokenService));

        $this->request('token-one');
        $first = $service->resolveTheme('frontend');
        self::assertSame(7, $first?->getId());
        $first->setData('name', 'caller mutation');
        self::assertSame('published', $service->resolveTheme('frontend')?->getData('name'));
        self::assertSame(1, ThemeContextReuseModel::$loads);

        $this->request('token-two');
        self::assertSame(7, $service->resolveTheme('frontend')?->getId());
        self::assertSame(2, ThemeContextReuseModel::$loads);
    }

    public function testMissingEditorThemeRowIsRecheckedOnNextRequest(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => match ($key) {
            'editor_mode' => '1',
            'theme_id' => 404,
            default => $default,
        });
        $preview = $this->preview($request, $this->createMock(PreviewTokenService::class));
        $previousRequest = ObjectManager::getInstance(Request::class);
        ObjectManager::setInstance(Request::class, $request);

        try {
            $service = $this->service($preview);
            ThemeContextReuseModel::$missingId = 404;
            $this->request('missing-one');
            $this->installApplication(7);
            self::assertSame(7, $service->resolveTheme('frontend')?->getId(), 'A missing editor row falls through to the published binding.');
            self::assertSame(7, $service->resolveTheme('frontend')?->getId());
            self::assertSame(2, ThemeContextReuseModel::$loads, 'One editor miss + one published load; the miss is memoized for this request.');

            $this->request('missing-two');
            $this->installApplication(7);
            self::assertSame(7, $service->resolveTheme('frontend')?->getId());
            self::assertSame(3, ThemeContextReuseModel::$loads, 'The missing editor row is rechecked on the next request.');
        } finally {
            ObjectManager::setInstance(Request::class, $previousRequest);
        }
    }

    private function request(string $id): void
    {
        if (Context::hasCurrent()) { RequestContext::cleanup(); Context::leave(); }
        Context::enter(new Context(['meta'=>['type'=>'request','mode'=>'wls']]));
        RequestContext::setId($id);
    }

    private function application(int $themeId, string $area = 'frontend'): ThemeApplicationContext
    {
        return new ThemeApplicationContext(
            provider: 'websites',
            scopeKey: 'site.default.default',
            storeMode: 'normal',
            area: $area,
            themeId: $themeId,
            versionOwnerScope: 'site.default.default',
            versionOwnerStoreMode: 'normal',
            themeVersionId: 101,
            contentRevision: 1,
            defaultLocale: 'en_US',
            contentScopes: [['provider'=>'websites','store_mode'=>'normal','scope_key'=>'site.default.default']],
        );
    }

    private function installApplication(int $themeId, string $area = 'frontend'): void
    {
        $this->application($themeId, $area)->install();
    }

    private function preview(Request $request, PreviewTokenService $tokenService): PreviewContextService
    {
        $session = $this->createMock(Session::class);
        $session->method('getData')->willReturn(null);
        $backendAuth = $this->createMock(AuthenticatedSessionInterface::class);
        $backendAuth->method('isLoggedIn')->willReturn(false);

        return new PreviewContextService(
            $request,
            $session,
            $tokenService,
            new ThemeContextReuseModel(),
            new PreviewRequestInspector($request),
            $backendAuth,
        );
    }

    private function service(?PreviewContextService $preview = null): ThemeContextService
    {
        ThemeContextReuseModel::$loads = 0;
        ThemeContextReuseModel::$activeId = 9;
        ThemeContextReuseModel::$missingId = 0;
        $adapter = $this->createMock(CacheAdapterInterface::class);
        $adapter->method('get')->willReturnCallback(fn(string $key): mixed => $this->entries[$key] ?? null);
        $adapter->method('set')->willReturnCallback(function(string $key, mixed $value): bool { $this->entries[$key] = $value; return true; });
        $pool = new CachePool('theme_context_unit', $adapter, jitterRatio: 0.0);
        $manager = $this->createMock(CacheManager::class);
        $manager->method('pool')->willReturn($pool);
        $manager->method('registerPolicy')->willReturnCallback(static fn(CachePolicy $policy): CachePolicy => $policy);
        $generations = $this->createMock(NamespaceGenerationInterface::class);
        $generations->method('fingerprint')->willReturnCallback(fn(): string => $this->generation);
        $hotCache = new StorefrontScopeHotCache($manager, $generations);
        ObjectManager::setInstance(StorefrontScopeHotCache::class, $hotCache);

        return new class(new ThemeContextReuseModel(), $preview, $hotCache) extends ThemeContextService {
            public function themeSupportsArea(WelineTheme $theme, string $area): bool { return true; }
        };
    }
}

final class ThemeContextReuseModel extends WelineTheme
{
    public static int $loads = 0;
    public static int $activeId = 9;
    public static int $missingId = 0;
    public function clearData(bool $with_query = true): static { $this->setData([]); return $this; }
    public function clearQuery(): static { return $this; }
    public function load(string|int $field_or_pk_value, $value = null, bool $forceReload = false): static
    {
        self::$loads++;
        if ((int)$field_or_pk_value === self::$missingId) { return $this->setData([]); }
        return $this->setData(['id'=>(int)$field_or_pk_value, 'name'=>'published']);
    }
    public function getActiveTheme(?string $area = null): static { return $this->setData(['id'=>self::$activeId, 'name'=>'legacy']); }
}
