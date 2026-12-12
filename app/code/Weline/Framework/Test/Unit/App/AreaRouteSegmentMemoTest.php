<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Weline\Framework\App\Env;
use Weline\Framework\App\Env\ConfigStore;

/**
 * 区域路由前缀判定是 URL 解析的热路径（每个候选段都要判一次）。
 * 这里先钉住行为契约，再钉住「同一份配置只建一次索引」的驻留契约。
 */
final class AreaRouteSegmentMemoTest extends TestCase
{
    private array $runtimeConfigBackup = [];
    private string $backendPrefix = '';
    private ConfigStore $configStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configStore = (new ReflectionClass(Env::class))->getProperty('configStore')->getValue();
        $this->runtimeConfigBackup = (array)(new ReflectionClass(ConfigStore::class))
            ->getProperty('runtime')
            ->getValue($this->configStore);
        $this->backendPrefix = (string)(Env::getAreaRoutePrefix('backend') ?? '');
    }

    protected function tearDown(): void
    {
        (new ReflectionClass(ConfigStore::class))->getProperty('runtime')->setValue($this->configStore, $this->runtimeConfigBackup);
        (new ReflectionClass(Env::class))->getMethod('rebuildEffectiveConfig')->invoke(Env::getInstance());
        parent::tearDown();
    }

    public function testConfiguredPrefixesAreRecognizedCaseInsensitively(): void
    {
        self::assertNotSame('', $this->backendPrefix);
        self::assertTrue(Env::isAreaRoutePathSegment($this->backendPrefix));
        self::assertTrue(Env::isAreaRoutePathSegment(strtoupper($this->backendPrefix)));
        self::assertTrue(Env::isAreaRoutePathSegment('  ' . $this->backendPrefix . '  '));
        self::assertFalse(Env::isAreaRoutePathSegment('USD'));
        self::assertFalse(Env::isAreaRoutePathSegment(''));
    }

    public function testApiAliasFollowsRestFrontendConfiguration(): void
    {
        self::assertSame(
            Env::getAreaRoutePrefix('rest_frontend') !== null,
            Env::isAreaRoutePathSegment('api')
        );
    }

    public function testIndexIsReusedAcrossCallsAndRebuiltOnConfigChange(): void
    {
        Env::isAreaRoutePathSegment($this->backendPrefix);
        $before = Env::areaRouteSegmentMemoStats();

        for ($i = 0; $i < 50; $i++) {
            Env::isAreaRoutePathSegment($this->backendPrefix);
        }

        $after = Env::areaRouteSegmentMemoStats();
        self::assertSame($before['builds'], $after['builds'], '同一份配置不得重复建索引');

        Env::getInstance()->applyRuntimeConfig([
            'router' => ['area_routes' => ['backend' => ['prefix' => 'zzz_backend']]],
        ]);

        self::assertTrue(Env::isAreaRoutePathSegment('zzz_backend'));
        self::assertFalse(Env::isAreaRoutePathSegment($this->backendPrefix));
        self::assertGreaterThan($after['builds'], Env::areaRouteSegmentMemoStats()['builds'], '配置变化必须重建索引');
    }
}
