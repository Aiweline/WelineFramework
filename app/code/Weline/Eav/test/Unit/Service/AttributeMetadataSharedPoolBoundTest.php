<?php
declare(strict_types=1);

namespace Weline\Eav\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Weline\Eav\Api\Entity\EntityDefinitionInterface;
use Weline\Eav\Model\EavAttribute\LocalDescription as AttributeLocal;
use Weline\Eav\Model\EavAttribute\Option\LocalDescription as OptionLocal;
use Weline\Eav\Service\AttributeMetadataCatalog;
use Weline\Framework\App\State;
use Weline\Framework\Cache\CacheManager;
use Weline\Framework\Cache\Contract\CachePoolInterface;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Framework\Context;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;

// 物理目录是小写 test/，见 AttributeOptionProjectionReuseTest 的同名说明。
require_once BP . 'app/code/Weline/Eav/test/Unit/Service/AttributeMetadataCatalogCacheTest.php';

/**
 * The shared `eav` pool is a file pool on production. Per-product metadata
 * (each entry embeds the whole shared catalog) must stay in the process and
 * request tiers, otherwise the pool grows with the product count until the
 * disk is full.
 */
final class AttributeMetadataSharedPoolBoundTest extends TestCase
{
    private EavSqliteFixture $db;
    private AttributeMetadataCatalog $catalog;
    private EntityDefinitionInterface $entity;
    private EavRecordingCachePool $pool;
    private array $originalInstances;
    private mixed $originalManager;

    protected function setUp(): void
    {
        require_once dirname((new ReflectionClass(Context::class))->getFileName()) . '/Common/functions.php';
        AttributeMetadataCatalog::clearProcessCache();
        $this->originalInstances = ObjectManager::getInstances();
        $manager = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->originalManager = $manager->getValue();
        $manager->setValue(null, (new ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());
        $this->newRequest('en_US');
        $this->db = new EavSqliteFixture();
        $this->pool = new EavRecordingCachePool();
        $cacheManager = (new ReflectionClass(EavRecordingCacheManager::class))->newInstanceWithoutConstructor();
        $cacheManager->recordingPool = $this->pool;
        ObjectManager::setInstance(EventsManager::class, new EavMetadataEventsFixture());
        ObjectManager::setInstance(OptionLocal::class, new EavOptionLocalFixture($this->db, 'option_local'));
        ObjectManager::setInstance(AttributeLocal::class, new EavAttributeLocalFixture($this->db, 'attribute_local'));
        ObjectManager::setInstance(CacheManager::class, $cacheManager);
        ObjectManager::setInstance(StorefrontScopeHotCache::class, new StorefrontScopeHotCache($cacheManager));
        $this->catalog = new AttributeMetadataCatalog(
            new EavEntityFixture($this->db, 'entity'),
            new EavSetFixture($this->db, 'attribute_set'),
            new EavGroupFixture($this->db, 'attribute_group'),
            new EavAttributeFixture($this->db, 'attribute'),
            new EavTypeFixture($this->db, 'attribute_type'),
            new EavOptionFixture($this->db, 'attribute_option'),
            new EavPlacementFixture($this->db, 'placement'),
        );
        $this->entity = new class implements EntityDefinitionInterface {
            public function getEntityCode(): string { return 'product'; }
            public function getEntityName(): string { return 'Product'; }
            public function getEntityFieldIdType(): string { return 'int'; }
            public function getEntityFieldIdLength(): int { return 11; }
        };
    }

    protected function tearDown(): void
    {
        AttributeMetadataCatalog::clearProcessCache();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->originalInstances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->originalManager);
        State::resetRequestPathLocalizationCache();
    }

    public function testSharedPoolKeysDoNotGrowWithProductCount(): void
    {
        $this->catalog->catalogForProduct($this->entity, 101);
        $this->catalog->catalogForProduct($this->entity, 202);
        $bounded = $this->pool->writtenKeys();
        self::assertNotSame([], $bounded, 'Shared metadata must still reach the shared pool.');

        $this->newRequest('en_US');
        AttributeMetadataCatalog::clearProcessCache();
        $this->catalog->prefetchForProducts($this->entity, range(1000, 1049));
        foreach (range(1000, 1049) as $productId) {
            $this->catalog->catalogForProduct($this->entity, $productId);
            $this->catalog->productOptionIdentity($this->entity, $productId, 'common');
        }

        self::assertSame($bounded, $this->pool->writtenKeys(), 'Per-product metadata must not be persisted to the shared pool.');
    }

    private function newRequest(string $locale): void
    {
        if (Context::hasCurrent()) {
            Context::leave();
        }
        Context::enter(new Context());
        RequestContext::setId(uniqid('eav-pool-bound-', true));
        State::resetRequestPathLocalizationCache();
        State::setRequestLanguageOverride($locale);
    }
}

final class EavRecordingCacheManager extends CacheManager
{
    public CachePoolInterface $recordingPool;

    public function pool(string $identity): CachePoolInterface
    {
        return $this->recordingPool;
    }
}

final class EavRecordingCachePool implements CachePoolInterface
{
    private array $values = [];

    /** @return list<string> */
    public function writtenKeys(): array
    {
        $keys = array_keys($this->values);
        sort($keys);
        return $keys;
    }

    public function get(string $key): mixed { return $this->values[$key] ?? false; }
    public function set(string $key, mixed $value, int $ttl = 0): bool { $this->values[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->values[$key]); return true; }
    public function clear(): bool { $this->values = []; return true; }
    public function has(string $key): bool { return array_key_exists($key, $this->values); }
    public function getIdentity(): string { return 'eav'; }
    public function getTip(): string { return 'recording'; }
    public function isPermanent(): bool { return false; }
    public function getMultiple(array $keys): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key);
        }
        return $values;
    }
    public function setMultiple(array $values, int $ttl = 0): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string)$key, $value, $ttl);
        }
        return true;
    }
    public function deleteMultiple(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }
    public function getStats(): array { return ['identity' => 'eav', 'hits' => 0, 'misses' => 0, 'hit_ratio' => 0.0, 'permanent' => false]; }
    public function getCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): mixed { return $this->get($key); }
    public function setCustom(string $key, mixed $value, int $ttl = 0, bool $website = false, bool $lang = false, bool $currency = false): bool { return $this->set($key, $value, $ttl); }
    public function deleteCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): bool { return $this->delete($key); }
    public function hasCustom(string $key, bool $website = false, bool $lang = false, bool $currency = false): bool { return $this->has($key); }
}
