<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env\CacheStatus;
use Weline\Framework\Cache\Contract\CacheStatusProviderInterface;
use Weline\Framework\Compilation\ServiceProviderRegistry;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RuntimeProviderResolver;

/**
 * P11 第五批：CacheStatus 只合并 env 与 DB 缓存开关，reset() 是唯一失效点。
 */
final class CacheStatusTest extends TestCase
{
    protected function setUp(): void
    {
        CacheStatus::reset();
    }

    protected function tearDown(): void
    {
        CacheStatus::reset();
        ObjectManager::removeInstance(RuntimeProviderResolver::class);
    }

    public function testMergedIsComputedOnceUntilReset(): void
    {
        $provider = $this->installProvider(['page' => 0, 'layout' => 1]);
        $env = ['status' => ['page' => 1, 'fpc' => 1]];

        self::assertSame(['status' => ['page' => 0, 'fpc' => 1, 'layout' => 1]], CacheStatus::merged($env));
        CacheStatus::merged($env);
        self::assertSame(1, $provider->allCalls);

        CacheStatus::reset();
        CacheStatus::merged($env);
        self::assertSame(2, $provider->allCalls);
    }

    public function testMergedStatusExposesOnlyTheComputedResult(): void
    {
        $this->installProvider(['page' => 0]);
        self::assertNull(CacheStatus::mergedStatus());
        CacheStatus::merged(['status' => ['page' => 1]]);
        self::assertSame(['status' => ['page' => 0]], CacheStatus::mergedStatus());
    }

    public function testStatusByIdentityReadsThroughTheProvider(): void
    {
        $this->installProvider(['page' => 0]);
        self::assertSame(0, CacheStatus::statusByIdentity('page'));
        self::assertNull(CacheStatus::statusByIdentity('missing'));
    }

    public function testProviderFailureKeepsEnvConfig(): void
    {
        $this->installProvider(null);
        self::assertSame(['status' => ['page' => 1]], CacheStatus::merged(['status' => ['page' => 1]]));
    }

    private function installProvider(?array $databaseStatus): CacheStatusProviderInterface
    {
        $provider = new class($databaseStatus) implements CacheStatusProviderInterface {
            public int $allCalls = 0;

            public function __construct(private readonly ?array $databaseStatus)
            {
            }

            public function all(): array
            {
                $this->allCalls++;
                if ($this->databaseStatus === null) {
                    throw new \RuntimeException('fixture_table_missing');
                }

                return $this->databaseStatus;
            }

            public function get(string $identity): ?int
            {
                if ($this->databaseStatus === null) {
                    throw new \RuntimeException('fixture_table_missing');
                }

                return $this->databaseStatus[$identity] ?? null;
            }
        };
        $resolver = new RuntimeProviderResolver(new ServiceProviderRegistry());
        (new \ReflectionProperty($resolver, 'resolved'))->setValue($resolver, [
            CacheStatusProviderInterface::class => $provider,
        ]);
        ObjectManager::setInstance(RuntimeProviderResolver::class, $resolver);

        return $provider;
    }
}
