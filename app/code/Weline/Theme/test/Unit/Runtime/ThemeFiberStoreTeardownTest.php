<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Weline\Framework\Context;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\SchedulerSystem;
use Weline\Framework\Session\SessionFactory;
use Weline\Theme\Block\Partials;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Observer\ControllerFetchFileBefore;
use Weline\Theme\Service\SlotRendererService;

/**
 * Destroy must mean destroy for Theme Fiber-keyed stores too: after a request
 * Fiber is terminated and torn down, no Theme WeakMap may keep it as a key.
 */
final class ThemeFiberStoreTeardownTest extends TestCase
{
    private int $obBaseline = 0;

    protected function setUp(): void
    {
        Runtime::setMode('wls');
        SchedulerSystem::enableScheduler();
        $this->obBaseline = \ob_get_level();
    }

    protected function tearDown(): void
    {
        SchedulerSystem::disableScheduler();
        FiberOutputBuffer::uninstall();
        while (\ob_get_level() > $this->obBaseline) {
            if (!@\ob_end_clean()) {
                break;
            }
        }
        SessionFactory::resetAll();
        HeaderCollector::reset();
        Context::leave();
        Runtime::resetModeCache();
        parent::tearDown();
    }

    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function fiberStoreProvider(): array
    {
        return [
            'ThemeData request state' => [ThemeData::class, 'fiberStates', 'state'],
            'ControllerFetchFileBefore request cache' => [
                ControllerFetchFileBefore::class,
                'fiberRequestCaches',
                'requestCacheState',
            ],
            'Partials render yield clock' => [Partials::class, 'fiberRenderYieldAt', 'cooperativeRenderYield'],
            'SlotRendererService render yield clock' => [
                SlotRendererService::class,
                'fiberRenderYieldAt',
                'cooperativeRenderYield',
            ],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('fiberStoreProvider')]
    public function testTerminatedFiberKeyIsClearedOnTeardown(string $class, string $property, string $seedMethod): void
    {
        $fiber = new \Fiber(static function () use ($class, $seedMethod): void {
            $method = new ReflectionMethod($class, $seedMethod);
            $method->setAccessible(true);
            $method->invoke(null);
        });
        $fiber->start();
        self::assertTrue($fiber->isTerminated());

        $propertyReflection = new ReflectionProperty($class, $property);
        $propertyReflection->setAccessible(true);
        $store = $propertyReflection->getValue();
        self::assertInstanceOf(\WeakMap::class, $store, $class . '::$' . $property . ' was not seeded');
        self::assertTrue(
            isset($store[$fiber]),
            $class . '::$' . $property . ' must hold the request Fiber before teardown'
        );

        FiberTeardown::release($fiber);

        self::assertFalse(
            isset($store[$fiber]),
            $class . '::$' . $property . ' still retains the terminated Fiber after teardown'
        );
    }
}
