<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Helper;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Theme\Helper\ThemeData;

/**
 * 主题元数据进程快照的失效维度：global/storefront/theme 发布代次。
 *
 * 发布/回滚/主题切换沿既有代次推进，快照键并入代次后，任何 Worker 的下一
 * 个请求自然 miss 旧快照，不依赖跨进程广播清缓存。
 */
final class ThemeDataGenerationSnapshotTest extends TestCase
{
    private array $originalInstances;
    private mixed $originalManager;
    private object $authority;

    protected function setUp(): void
    {
        RequestContext::init();
        $this->originalInstances = ObjectManager::getInstances();
        $manager = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->originalManager = $manager->getValue();
        $manager->setValue(null, (new ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());
        $this->authority = new class implements NamespaceGenerationInterface {
            public string $fingerprint = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
            /** @var list<list<string>> */
            public array $requested = [];

            public function fingerprint(array $namespaces): string
            {
                $this->requested[] = $namespaces;

                return $this->fingerprint;
            }

            public function bumpMany(array $namespaces): array
            {
                return ['authority_clock' => 0, 'changes' => []];
            }

            public function bump(string $namespace): array
            {
                return ['authority_clock' => 0, 'changes' => []];
            }
        };
        ObjectManager::setInstance(NamespaceGenerationInterface::class, $this->authority);
        ThemeData::clearProcessMemoryCache();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->originalInstances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->originalManager);
        ThemeData::clearProcessMemoryCache();
        RequestContext::cleanup();
    }

    public function testRuntimeGenerationStampMemoizesPerRequestAndFollowsPublishBump(): void
    {
        $first = ThemeData::runtimeGenerationStamp();
        self::assertSame(str_repeat('a', 64), $first);
        self::assertSame(['global/storefront/theme'], $this->authority->requested[0]);

        $calls = \count($this->authority->requested);
        self::assertSame($first, ThemeData::runtimeGenerationStamp());
        self::assertCount($calls, $this->authority->requested, '同请求内代次只解析一次');

        // 发布 bump 后：进程快照被清理，下一个请求读到新代次。
        $this->authority->fingerprint = str_repeat('b', 64);
        ThemeData::clearProcessMemoryCache();
        self::assertSame(str_repeat('b', 64), ThemeData::runtimeGenerationStamp());
    }

    public function testPerformanceSnapshotKeyRotatesWithThemeGeneration(): void
    {
        $snapshotKey = new ReflectionMethod(ThemeData::class, 'performanceSnapshotKey');
        $before = $snapshotKey->invoke(null, 'theme.frontend', 'default', 'en_US', '7');

        $this->authority->fingerprint = str_repeat('c', 64);
        ThemeData::clearProcessMemoryCache();
        $after = $snapshotKey->invoke(null, 'theme.frontend', 'default', 'en_US', '7');

        self::assertNotSame($before, $after, '发布代次推进后旧元数据快照必须不可达');
    }
}
