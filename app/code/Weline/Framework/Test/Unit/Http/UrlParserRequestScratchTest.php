<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Http\Url;
use Weline\Framework\Runtime\Runtime;

final class UrlParserRequestScratchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // UrlParserRequestState lives in Url.php (same compile unit).
        \class_exists(Url::class);
        Url::resetParserRequestCaches();
    }

    private function newParserState(): object
    {
        $class = \Weline\Framework\Http\UrlParserRequestState::class;

        return new $class();
    }

    protected function tearDown(): void
    {
        Url::resetParserRequestCaches();
        Runtime::resetModeCache();
        parent::tearDown();
    }

    public function testHardResetClearsUrlSplitAndSiteMatchBags(): void
    {
        Url::$parserUrlCache = ['u' => ['path' => '/x']];
        Url::$splitUrlCache = ['s' => ['path' => '/y']];
        Url::$parserSiteMatchs = ['site' => ['website_id' => 1]];
        Url::$parserCache = ['c' => ['ok' => true]];
        Url::$parserMatchs = ['m' => ['ok' => true]];
        Url::$parserServer = ['HTTP_HOST' => 'keep-or-clear.test'];

        $mainProp = new \ReflectionProperty(Url::class, 'mainParserState');
        $mainProp->setAccessible(true);
        $state = $this->newParserState();
        $state->parserUrlCache = ['state-u' => []];
        $state->splitUrlCache = ['state-s' => []];
        $mainProp->setValue(null, $state);

        Url::resetParserRequestCaches();

        self::assertSame([], Url::$parserUrlCache);
        self::assertSame([], Url::$splitUrlCache);
        self::assertSame([], Url::$parserSiteMatchs);
        self::assertSame([], Url::$parserCache);
        self::assertSame([], Url::$parserMatchs);
        self::assertSame([], Url::$parserServer);
        self::assertSame([], $state->parserUrlCache);
        self::assertSame([], $state->splitUrlCache);
    }

    public function testStoreCappedArrayItemDropsOldestOnOverflow(): void
    {
        $method = new \ReflectionMethod(Url::class, 'storeCappedArrayItem');
        $method->setAccessible(true);
        $bag = [];
        $method->invokeArgs(null, [&$bag, 'a', 1, 2]);
        $method->invokeArgs(null, [&$bag, 'b', 2, 2]);
        $method->invokeArgs(null, [&$bag, 'c', 3, 2]);

        self::assertSame(['b' => 2, 'c' => 3], $bag);
    }

    public function testHardResetOnOneFiberDoesNotClearPeerFiberState(): void
    {
        Runtime::setMode('wls');
        $parserState = new \ReflectionMethod(Url::class, 'parserState');
        $parserState->setAccessible(true);

        $peerCache = null;
        $fiberA = new \Fiber(static function () use ($parserState, &$peerCache): array {
            $state = $parserState->invoke(null);
            $state->parserUrlCache = ['fiber-a' => ['ok' => true]];
            \Fiber::suspend();
            $peerCache = $state->parserUrlCache;

            return $state->parserUrlCache;
        });
        $fiberA->start();

        $fiberB = new \Fiber(static function () use ($parserState): array {
            $state = $parserState->invoke(null);
            $state->parserUrlCache = ['fiber-b' => ['ok' => true]];
            Url::resetParserRequestCaches();

            return $state->parserUrlCache;
        });
        $fiberB->start();
        self::assertTrue($fiberB->isTerminated());
        self::assertSame([], $fiberB->getReturn());

        $fiberA->resume();
        self::assertTrue($fiberA->isTerminated());
        self::assertSame(['fiber-a' => ['ok' => true]], $fiberA->getReturn());
        self::assertSame(['fiber-a' => ['ok' => true]], $peerCache);
    }

    public function testNewRequestHardResetClearsCachesThatSoftRestoreWouldKeep(): void
    {
        \class_exists(Url::class);
        $stateClass = \Weline\Framework\Http\UrlParserRequestState::class;
        $state = new $stateClass();
        $state->parserCache = ['prev-req' => ['server' => ['HTTP_HOST' => 'old.test']]];
        $state->parserUrlCache = ['prev-url' => []];

        $mainProp = new \ReflectionProperty(Url::class, 'mainParserState');
        $mainProp->setAccessible(true);
        $mainProp->setValue(null, $state);

        // Soft restore (same-request resume) would keep these:
        Url::projectWlsFiberParserScratchAfterRestore();
        self::assertSame(['prev-req' => ['server' => ['HTTP_HOST' => 'old.test']]], Url::$parserCache);

        // New-request enter MUST hard-clear (worker enter / Event enter contract).
        Url::resetParserRequestCaches();
        self::assertSame([], Url::$parserCache);
        self::assertSame([], Url::$parserUrlCache);
        self::assertSame([], $state->parserCache);
        self::assertSame([], $state->parserUrlCache);
    }

    public function testResetWebsiteParserSitesClearsAllFiberRequestScratch(): void
    {
        Runtime::setMode('wls');
        $parserState = new \ReflectionMethod(Url::class, 'parserState');
        $parserState->setAccessible(true);

        $fiber = new \Fiber(static function () use ($parserState): void {
            $state = $parserState->invoke(null);
            $state->parserCache = ['stale' => ['x' => 1]];
            $state->parserUrlCache = ['stale-url' => []];
            \Fiber::suspend();
        });
        $fiber->start();

        Url::resetWebsiteParserSites();

        $fiberProp = new \ReflectionProperty(Url::class, 'fiberParserStates');
        $fiberProp->setAccessible(true);
        $fiberStates = $fiberProp->getValue(null);
        self::assertInstanceOf(\WeakMap::class, $fiberStates);
        $found = false;
        foreach ($fiberStates as $state) {
            self::assertInstanceOf(\Weline\Framework\Http\UrlParserRequestState::class, $state);
            self::assertSame([], $state->parserCache);
            self::assertSame([], $state->parserUrlCache);
            $found = true;
        }
        self::assertTrue($found, 'expected fiber parser state to remain addressable in WeakMap');
        $fiber->resume();
    }

    public function testClearRequestScratchResetsCurrentnessFlag(): void
    {
        $state = $this->newParserState();
        $state->isCurrentRequestParse = true;
        $state->parserServer = ['WELINE_USER_LANG' => 'fr_FR'];

        $state->clearRequestScratch(true);

        self::assertNull($state->isCurrentRequestParse);
        self::assertSame([], $state->parserServer);
    }

    public function testInCurrentRequestParseIsFalseOutsideParserWindow(): void
    {
        Runtime::setMode('wls');
        $inCurrentRequestParse = new \ReflectionMethod(Url::class, 'inCurrentRequestParse');
        $inCurrentRequestParse->setAccessible(true);

        // main 线程、不在 parser 窗口内：null 一律 false（请求事实最终写入归
        // syncParserServerToCurrentContext / App::synchronizeParsedLocalization）。
        self::assertFalse($inCurrentRequestParse->invoke(null));

        $insideFiber = null;
        $fiber = new \Fiber(static function () use ($inCurrentRequestParse, &$insideFiber): void {
            $insideFiber = $inCurrentRequestParse->invoke(null);
        });
        $fiber->start();
        self::assertFalse($insideFiber, 'fiber 内但无 parser 窗口也必须视为非当前请求解析');
    }

    public function testInCurrentRequestParseReflectsFiberScopedFlag(): void
    {
        Runtime::setMode('wls');
        $inCurrentRequestParse = new \ReflectionMethod(Url::class, 'inCurrentRequestParse');
        $inCurrentRequestParse->setAccessible(true);
        $parserState = new \ReflectionMethod(Url::class, 'parserState');
        $parserState->setAccessible(true);

        $observed = [];
        $fiber = new \Fiber(static function () use ($inCurrentRequestParse, $parserState, &$observed): void {
            $state = $parserState->invoke(null);
            $state->isCurrentRequestParse = true;
            $observed['flagged_true'] = $inCurrentRequestParse->invoke(null);
            $state->isCurrentRequestParse = false;
            $observed['flagged_false'] = $inCurrentRequestParse->invoke(null);
        });
        $fiber->start();

        self::assertTrue($observed['flagged_true']);
        self::assertFalse($observed['flagged_false']);
        // fiber 态旗标不得泄漏到 main 态。
        self::assertFalse($inCurrentRequestParse->invoke(null));
    }

    public function testScopedParserServerPrefersFiberStateOverLiveStaticsOutsideWindow(): void
    {
        Runtime::setMode('wls');
        $scoped = new \ReflectionMethod(Url::class, 'scopedParserServer');
        $scoped->setAccessible(true);
        $parserState = new \ReflectionMethod(Url::class, 'parserState');
        $parserState->setAccessible(true);

        // live statics 模拟邻居 fiber 的工作副本（交错执行污染现场）。
        Url::$parserServer = ['WELINE_USER_LANG' => 'ar_SA', 'WELINE_WEBSITE_ID' => '9'];

        $fiberWebsite = null;
        $fiber = new \Fiber(static function () use ($scoped, $parserState, &$fiberWebsite): void {
            $state = $parserState->invoke(null);
            $state->parserServer = ['WELINE_WEBSITE_ID' => '3'];
            // 窗口外（fiberScratchWindowDepth=0）：必须读本 fiber 持久 state，
            // 而不是 live statics 上邻居 fiber 的工作副本。
            $fiberWebsite = $scoped->invoke(null)['WELINE_WEBSITE_ID'] ?? null;
        });
        $fiber->start();

        self::assertSame('3', $fiberWebsite);
        // main 线程非 fiber：live statics 归本执行者所有，照读。
        self::assertSame('9', $scoped->invoke(null)['WELINE_WEBSITE_ID'] ?? null);
    }
}
