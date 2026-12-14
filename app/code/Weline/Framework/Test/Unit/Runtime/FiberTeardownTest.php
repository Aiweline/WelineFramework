<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Context;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Runtime\FiberOutputBuffer;
use Weline\Framework\Runtime\FiberTeardown;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\WlsConcurrency;
use Weline\Framework\Session\SessionFactory;

/**
 * Destroy must mean destroy: once a request Fiber is terminated, teardown has
 * to drop every Fiber-keyed store instead of leaving the dead Fiber pinned.
 */
final class FiberTeardownTest extends TestCase
{
    private int $obBaseline = 0;

    protected function setUp(): void
    {
        Runtime::setMode('wls');
        SessionFactory::resetAll();
        $this->obBaseline = \ob_get_level();
    }

    protected function tearDown(): void
    {
        WlsConcurrency::setOtherSuspendedFiberCountProvider(null);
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

    public function testReleaseRejectsSuspendedFiber(): void
    {
        $fiber = new \Fiber(static function (): void {
            \Fiber::suspend();
        });
        self::assertNull($fiber->start());
        self::assertFalse($fiber->isTerminated());

        $this->expectException(\LogicException::class);
        FiberTeardown::release($fiber);
    }

    public function testReleaseClearsFiberScopedFrameworkState(): void
    {
        $factory = SessionFactory::getInstance();
        $fiber = new \Fiber(static function () use ($factory): void {
            Context::enter(new Context(['meta' => ['id' => 'request']]));
            HeaderCollector::getInstance()->setHeader('X-Fiber', 'yes');
            $factory->createSession();
        });
        $fiber->start();
        self::assertTrue($fiber->isTerminated());
        self::assertNotNull(Context::getForFiber($fiber));
        self::assertSame(1, $factory->getFiberRequestScopeCount());
        self::assertTrue(FiberTeardown::hasRetainedKey($fiber));

        FiberTeardown::release($fiber);

        self::assertNull(Context::getForFiber($fiber));
        self::assertSame(0, $factory->getFiberRequestScopeCount());
        self::assertFalse(
            FiberTeardown::hasRetainedKey($fiber),
            'No Fiber-keyed WeakMap may keep the terminated Fiber as a key after teardown.'
        );
    }

    public function testRegisteredFiberKeyedStoreIsClearedOnRelease(): void
    {
        $store = FiberTeardown::registerStore(new \WeakMap());
        $fiber = new \Fiber(static function () use ($store): void {
            $store[\Fiber::getCurrent()] = 'request-state';
        });
        $fiber->start();
        self::assertTrue($fiber->isTerminated());
        self::assertTrue(FiberTeardown::hasRetainedKey($fiber));

        FiberTeardown::release($fiber);

        self::assertFalse(FiberTeardown::hasRetainedKey($fiber));
    }

    public function testNativeBaselineOfTerminatedFiberIsReclaimedWhenNoPeer(): void
    {
        FiberOutputBuffer::install();
        $baseline = \ob_get_level();
        $fiber = $this->createFiberLeakingNativeCaptureLayers();
        $fiber->start();
        self::assertTrue($fiber->isTerminated());
        self::assertGreaterThan($baseline, \ob_get_level());

        FiberTeardown::release($fiber);

        self::assertSame($baseline, \ob_get_level());
        self::assertSame(0, FiberOutputBuffer::deferredNativeBaselineCount());
    }

    public function testPeerSuspendedFiberDefersNativeBaselineReclaimUntilSafe(): void
    {
        FiberOutputBuffer::install();
        $baseline = \ob_get_level();
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 1);
        $fiber = $this->createFiberLeakingNativeCaptureLayers();
        $fiber->start();
        $leakedLevel = \ob_get_level();
        self::assertGreaterThan($baseline, $leakedLevel);

        FiberTeardown::release($fiber);

        self::assertSame(
            $leakedLevel,
            \ob_get_level(),
            'A peer Fiber may own layers above the leaked baseline; reclaim must not pop them.'
        );
        self::assertSame(1, FiberOutputBuffer::deferredNativeBaselineCount());

        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 0);
        self::assertSame(1, FiberOutputBuffer::drainDeferredNativeBaselines());
        self::assertSame($baseline, \ob_get_level());
        self::assertSame(0, FiberOutputBuffer::deferredNativeBaselineCount());
    }

    public function testNextFiberTeardownDrainsBaselineDeferredWhilePeerWasSuspended(): void
    {
        FiberOutputBuffer::install();
        $baseline = \ob_get_level();
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 1);
        $leaking = $this->createFiberLeakingNativeCaptureLayers();
        $leaking->start();
        self::assertTrue($leaking->isTerminated());

        FiberTeardown::release($leaking);

        self::assertSame(1, FiberOutputBuffer::deferredNativeBaselineCount());
        self::assertGreaterThan($baseline, \ob_get_level());

        // Peer ended. The next terminated Fiber's teardown is the safe point
        // that reclaims what was deferred while the peer could observe it.
        WlsConcurrency::setOtherSuspendedFiberCountProvider(static fn (): int => 0);
        $next = new \Fiber(static function (): void {
        });
        $next->start();
        self::assertTrue($next->isTerminated());

        FiberTeardown::release($next);

        self::assertSame(0, FiberOutputBuffer::deferredNativeBaselineCount());
        self::assertSame($baseline, \ob_get_level());
    }

    /**
     * Legacy native layer above the Fiber handler forces native-nested capture;
     * the Fiber then dies between beginCapture() and endCapture().
     */
    private function createFiberLeakingNativeCaptureLayers(): \Fiber
    {
        return new \Fiber(static function (): void {
            \ob_start();
            FiberOutputBuffer::beginCapture();
            \ob_start();
        });
    }
}
