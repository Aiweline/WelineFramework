<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\Scoped;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\Theme\Api\Scoped\ThemeScopedWorkspaceInterface;
use Weline\Theme\Api\TargetTypeProviderInterface;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\Scoped\ThemeEditorContextFactory;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemeTargetTypeRegistry;

final class ThemeEditorContextFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (Context::hasCurrent()) { RequestContext::cleanup(); Context::leave(); }
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('theme-editor-context-factory-test');
    }

    protected function tearDown(): void
    {
        if (Context::hasCurrent()) { RequestContext::cleanup(); Context::leave(); }
        parent::tearDown();
    }

    public function testEditorContextUsesInstalledApplicationThemeForLayout(): void
    {
        $this->installApplication(10);
        $factory = $this->factory();

        $context = $factory->fromInput([
            'editor_context' => [
                'scope' => ['storage_scope' => 'shop.default.default'],
                'area' => 'frontend',
                'resource_type' => 'layout',
                'theme_id' => 10,
                'layout_type' => 'homepage',
                'layout_option' => 'default',
                'locale' => 'default',
                'target_type' => 'global',
                'target_id' => 0,
            ],
        ]);

        self::assertSame(10, $context->themeId);
        self::assertSame('layout', $context->resourceType);
    }

    public function testStorageScopeOnlyResolvesAgainstInstalledApplicationWithoutMissingFieldError(): void
    {
        $this->installApplication(10);
        $factory = $this->factory();

        $context = $factory->fromInput([
            'editor_context' => [
                'scope' => ['storage_scope' => 'shop.default.default'],
                'area' => 'frontend',
                'resource_type' => 'layout',
                'theme_id' => 10,
                'layout_type' => 'homepage',
                'layout_option' => 'default',
                'locale' => 'default',
                'target_type' => 'global',
                'target_id' => 0,
            ],
        ], 'layout');

        self::assertSame('shop.default.default', $context->scope->storageScope);
        self::assertSame('websites', $context->scope->provider);
        self::assertSame('normal', $context->scope->storeMode);
    }

    public function testIncompleteClientIdentityFallsBackToTheInstalledScope(): void
    {
        $this->installApplication(10);
        $factory = $this->factory();

        $context = $factory->fromInput([
            'editor_context' => [
                'scope' => [
                    'identity' => ['website_code' => 'default'],
                    'storage_scope' => 'shop.default.default',
                ],
                'area' => 'frontend',
                'resource_type' => 'layout',
                'theme_id' => 10,
                'layout_type' => 'homepage',
                'layout_option' => 'default',
                'locale' => 'default',
                'target_type' => 'global',
                'target_id' => 0,
            ],
        ], 'layout');

        self::assertSame('shop.default.default', $context->scope->storageScope);
    }

    public function testClientScopeThatDoesNotMatchTheInstalledApplicationIsRejected(): void
    {
        $this->installApplication(10);
        $factory = $this->factory();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('theme_editor_consumer_scope_mismatch');
        $factory->fromInput([
            'editor_context' => [
                'scope' => ['storage_scope' => 'other.default.default'],
                'area' => 'frontend',
                'resource_type' => 'layout',
                'theme_id' => 10,
                'layout_type' => 'homepage',
                'layout_option' => 'default',
                'locale' => 'default',
                'target_type' => 'global',
                'target_id' => 0,
            ],
        ], 'layout');
    }

    private function installApplication(int $themeId): void
    {
        (new ThemeApplicationContext(
            provider: 'websites',
            scopeKey: 'shop.default.default',
            storeMode: 'normal',
            area: 'frontend',
            themeId: $themeId,
            versionOwnerScope: 'shop.default.default',
            versionOwnerStoreMode: 'normal',
            themeVersionId: 1,
            contentRevision: 1,
            defaultLocale: 'en_US',
            contentScopes: [['provider' => 'websites', 'store_mode' => 'normal', 'scope_key' => 'shop.default.default']],
            purpose: 'editor',
        ))->install();
    }

    private function factory(): ThemeEditorContextFactory
    {
        $themes = $this->getMockBuilder(WelineTheme::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['clearData', 'load', 'getId'])
            ->addMethods(['clearQuery'])
            ->getMock();
        $themes->method('clearData')->willReturnSelf();
        $themes->method('clearQuery')->willReturnSelf();
        $themes->method('load')->willReturnSelf();
        $themes->method('getId')->willReturn(10);

        $themeContext = $this->getMockBuilder(ThemeContextService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['themeSupportsArea'])
            ->getMock();
        $themeContext->method('themeSupportsArea')->willReturn(true);

        $targetTypes = $this->getMockBuilder(ThemeTargetTypeRegistry::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get', 'isValidTarget'])
            ->getMock();
        $provider = $this->createMock(TargetTypeProviderInterface::class);
        $provider->method('canUseLayoutType')->willReturn(true);
        $targetTypes->method('get')->willReturn($provider);
        $targetTypes->method('isValidTarget')->willReturn(true);

        return new ThemeEditorContextFactory(
            $themes,
            $themeContext,
            $targetTypes,
            $this->createMock(ThemeScopedWorkspaceInterface::class),
        );
    }
}
