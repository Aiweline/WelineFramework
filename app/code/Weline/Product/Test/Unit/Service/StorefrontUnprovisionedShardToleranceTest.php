<?php

declare(strict_types=1);

namespace Weline\Product\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Url;
use Weline\Framework\Runtime\RequestContext;
use Weline\Product\Model\ProductShardRegistry;
use Weline\Product\Service\ProductShardProvisioner;
use Weline\Product\Service\StorefrontCategoryTreeIndex;
use Weline\Product\Service\StorefrontCategoryViewService;
use Weline\Product\Service\StorefrontProductWidgetCatalog;

final class StorefrontUnprovisionedShardToleranceTest extends TestCase
{
    protected function setUp(): void
    {
        RequestContext::setWelineWebsiteId(1);
    }

    private function notReadyProvisioner(): ProductShardProvisioner
    {
        $registry = $this->createMock(ProductShardRegistry::class);
        $registry->method('isReady')->willReturn(false);

        $rc = new \ReflectionClass(ProductShardProvisioner::class);
        /** @var ProductShardProvisioner $provisioner */
        $provisioner = $rc->newInstanceWithoutConstructor();
        $prop = $rc->getProperty('registry');
        $prop->setAccessible(true);
        $prop->setValue($provisioner, $registry);
        return $provisioner;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function untouched(string $class): object
    {
        // 不执行构造器：一旦被服务代码触达，未初始化的 readonly 属性会抛 Error，从而证明短路未触碰依赖。
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public function testCategoryViewLandingReturnsEmptyWithoutTouchingDependencies(): void
    {
        $svc = new StorefrontCategoryViewService(
            $this->untouched(\Weline\Product\Repository\CategoryLinkRepository::class),
            $this->untouched(StorefrontCategoryTreeIndex::class),
            $this->untouched(Url::class),
            $this->notReadyProvisioner(),
        );

        $landing = $svc->resolveRootLanding();
        self::assertSame([], $landing['children']);
        self::assertSame([], $landing['tree']);
        self::assertNull($svc->resolvePage('some-category'));
        self::assertNull($svc->synthesizePageFromPublicPath('some-category'));
    }

    public function testCategoryTreeIndexReturnsEmptyIndexWhenUnprovisioned(): void
    {
        $index = new StorefrontCategoryTreeIndex(
            $this->untouched(\Weline\Product\Repository\CategoryRepository::class),
            $this->untouched(\Weline\Framework\Cache\Service\StorefrontScopeHotCache::class),
            $this->untouched(\Weline\Product\Service\ProductCategoryAttributeService::class),
            $this->untouched(Url::class),
            $this->notReadyProvisioner(),
        );

        self::assertSame(['by_id' => [], 'by_parent' => [], 'by_path' => []], $index->forWebsite(1));
    }

    public function testWidgetCatalogNewArrivalReturnsEmptyWithoutQueryingRepository(): void
    {
        $widget = new StorefrontProductWidgetCatalog(
            $this->untouched(\Weline\Product\Service\StorefrontCatalogViewService::class),
            $this->untouched(\Weline\Product\Repository\ProductRepository::class),
            $this->notReadyProvisioner(),
        );

        self::assertSame([], $widget->newArrivalCards(24, 3650));
        self::assertSame([], $widget->cardsByIds([1, 2, 3]));
    }
}
