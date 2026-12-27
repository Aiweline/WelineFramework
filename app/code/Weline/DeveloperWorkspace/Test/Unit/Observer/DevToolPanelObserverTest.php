<?php

declare(strict_types=1);

namespace Weline\DeveloperWorkspace\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Weline\DeveloperWorkspace\Observer\DevToolPanelObserver;
use Weline\DeveloperWorkspace\Service\DevToolPayloadStore;
use Weline\Framework\Event\Event;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Runtime\RequestLifecycleTrace;

final class DevToolPanelObserverTest extends TestCase
{
    protected function tearDown(): void
    {
        RequestLifecycleTrace::reset();
    }

    public function testWriteBackPayloadMutatesStructuredTelemetryData(): void
    {
        $observer = new DevToolPanelObserver($this->createMock(Request::class));
        $event = new Event(['data' => ['result' => '<html><body>before</body></html>', 'trace' => ['spans' => []]]]);
        $method = new ReflectionMethod(DevToolPanelObserver::class, 'writeBackPayload');
        $method->setAccessible(true);
        $method->invoke($observer, $event, ['result' => '<html><body>after</body></html>']);

        $inner = $event->getEvenData();
        self::assertIsArray($inner);
        self::assertSame('<html><body>after</body></html>', $inner['result']);
        self::assertArrayNotHasKey('data', $inner);
    }

    public function testTraceStoreWritesCompactPayloadByCurrentRequestId(): void
    {
        $stateMethod = new ReflectionMethod(RequestLifecycleTrace::class, 'state');
        $stateMethod->setAccessible(true);
        $state = $stateMethod->invoke(null);
        $state->spans = [['name' => 'router_start', 'duration_ms' => 1.5, 'category' => 'framework']];

        $store = $this->createMock(DevToolPayloadStore::class);
        $store->expects(self::once())->method('set')->willReturn(true);
        $observer = new DevToolPanelObserver($this->createMock(Request::class), $store);
        $method = new ReflectionMethod(DevToolPanelObserver::class, 'storeTracePayload');
        $method->setAccessible(true);
        $method->invoke($observer, 'req-12345678');
    }

    public function testUnarmedVisitorRequestNeverWritesTraceStorage(): void
    {
        RequestLifecycleTrace::reset();
        $source = (string)\file_get_contents(dirname(__DIR__, 3) . '/Observer/DevToolPanelObserver.php');
        self::assertStringNotContainsString('if (!Runtime::isPersistent())', $source);
        self::assertStringContainsString('shouldStoreTracePayload($requestId)', $source);

        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturn('');
        $request->method('getGet')->willReturn('');
        $observer = new DevToolPanelObserver($request, $this->createMock(DevToolPayloadStore::class));
        $method = new ReflectionMethod(DevToolPanelObserver::class, 'shouldStoreTracePayload');
        $method->setAccessible(true);
        self::assertFalse((bool)$method->invoke($observer, 'visitor-req-0001'));
    }

    public function testBootstrapIsTinyInlineStubWithoutExternalScriptPreloadOrTokenAttrs(): void
    {
        $observer = new DevToolPanelObserver($this->createMock(Request::class));
        $html = $observer->renderLazyPanelLoader('req-12345678');

        self::assertStringContainsString('data-weline-panel-bootstrap="1"', $html);
        self::assertStringContainsString('weline-panel:open', $html);
        self::assertStringNotContainsString('dev-tool-panel-loader.js', $html);
        self::assertStringNotContainsString('window.__WELINE_REQUEST_ID__=', $html);
        self::assertStringNotContainsString('data-token-required', $html);
        self::assertLessThan(9000, strlen($html), '内联引子必须保持轻量');
    }

    public function testFullHtmlEligibleWhileFragmentsJsonAndCompressedAreExcluded(): void
    {
        $request = $this->createMock(Request::class);
        $response = Response::fromContent('ok', 200, 'text/html');
        $request->method('getResponse')->willReturn($response);
        $observer = new DevToolPanelObserver($request);
        $method = new ReflectionMethod(DevToolPanelObserver::class, 'isHtmlResponse');
        $method->setAccessible(true);

        self::assertTrue((bool)$method->invoke($observer, '<!DOCTYPE html><html><body><div>page</div></body></html>'));
        self::assertFalse((bool)$method->invoke($observer, '<div class="grid"><style>.grid{}</style></div>'));
        self::assertFalse((bool)$method->invoke($observer, '{"success":true}'));

        $response->setHeader('Content-Encoding', 'br');
        self::assertFalse((bool)$method->invoke($observer, '<html><body>x</body></html>'));
    }

    public function testPanelShellRendersWithoutHookInjectionOrCrossRequestCache(): void
    {
        $observerSrc = (string)\file_get_contents(dirname(__DIR__, 3) . '/Observer/DevToolPanelObserver.php');
        $template = (string)\file_get_contents(dirname(__DIR__, 3) . '/view/hooks/dev-tool-panel.phtml');

        self::assertStringContainsString('function renderPanelShell', $observerSrc);
        self::assertStringNotContainsString('panelHtmlCache', $observerSrc);
        self::assertStringNotContainsString('DEVTOOL_PANEL_TABS_AFTER', $observerSrc);
        self::assertStringContainsString('data-panel-provider-tabs="1"', $template);
        self::assertStringContainsString('id="weline-panel-tab-panes"', $template);
        self::assertStringNotContainsString('extraTabsHtml', $template);
        self::assertStringNotContainsString('window.DevToolPanelRegisterExtensionTab =', $template);
        self::assertStringContainsString('window.__WELINE_PANEL_BUILTIN_FETCH__', $template);
        self::assertStringContainsString('showBuiltin', $template);
        self::assertStringContainsString('showExternal', $template);
    }

    public function testPanelHeaderBadgesDocLinksAndNoRawFetchPreserved(): void
    {
        $template = (string)\file_get_contents(dirname(__DIR__, 3) . '/view/hooks/dev-tool-panel.phtml');
        self::assertStringContainsString('dev-tool-version-badges', $template);
        self::assertStringContainsString('<strong>SYS</strong>', $template);
        self::assertStringContainsString('<strong>Deploy</strong>', $template);
        self::assertStringContainsString('<strong>Theme</strong>', $template);
        self::assertStringNotContainsString("@url{'dev/tool/docs'}", $template);
        self::assertStringContainsString("performance.getEntriesByType('navigation')[0]", $template);
        self::assertStringNotContainsString('return fetch(', $template);
    }
}
