<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Integration\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\ScopeIdentity;

final class StorefrontCacheKeyContextIntegrationTest extends TestCase
{
    protected function tearDown(): void
    {
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
    }

    public function testObjectManagerResolvesDatabaseBackedFrozenVector(): void
    {
        if (Context::hasCurrent()) {
            Context::leave();
        }
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'fpm']]));
        RequestContext::setId('storefront-cache-integration-' . bin2hex(random_bytes(4)));
        RequestContext::installScopeIdentity(ScopeIdentity::channel(
            0,
            'default',
            'default',
            'default',
            ScopeIdentity::MODE_NORMAL,
        ));
        RequestContext::setWelineUserLang('zh_Hans_CN');
        RequestContext::setWelineUserCurrency('CNY');

        $resolver = ObjectManager::getInstance(StorefrontCacheKeyContextResolver::class);
        $context = $resolver->freezeCurrent();

        self::assertTrue($context->cacheable, $context->failureCode);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string)$context->namespaceFingerprint);
        // cacheKeyFingerprint 是 namespace 指纹叠加 lang/default_locale/translation_locales
        // 的合成 sha256（translationKeyFingerprint），按设计必不等于裸 namespace 指纹；
        // 历史上 assertSame 恒失败（干净 HEAD 同败），是 translationKeyFingerprint 引入时
        // 漏改的陈腐断言。
        self::assertNotSame($context->namespaceFingerprint, $context->cacheKeyFingerprint);
        self::assertSame('default', $context->keyDimensions()['website']);
        // 组成：global/i18n(1) + 词典回退 global/i18n/content(1) + global storefront
        // config/price/theme/auth/deploy(5) + website 裸+config/catalog/price/theme/auth(6)。
        // 历史上 assertCount(11) 属词典命名空间引入前的陈腐期望，干净 HEAD 同败。
        self::assertCount(13, $resolver->namespacePaths('default'));
        self::assertContains(
            'global/storefront/auth',
            $resolver->namespacePaths('default'),
        );
        self::assertContains(
            'global/storefront/deploy',
            $resolver->namespacePaths('default'),
        );
    }
}
