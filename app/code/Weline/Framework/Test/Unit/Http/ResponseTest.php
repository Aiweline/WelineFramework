<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\EventRegistryInterface;
use Weline\Framework\Event\EventsManager;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Event\Config\XmlReader;
use Weline\Framework\Http\FpmResponseEmitter;
use Weline\Framework\Http\HeaderCollector;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Response;
use Weline\Framework\Http\ResponseTerminateException;
use Weline\Framework\Http\WlsResponseEmitter;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\GlobalRegionInjectorInterface;

final class ResponseTestMutationObserver implements ObserverInterface
{
    public function execute(Event &$event): void
    {
        $payload = $event->getData('data');
        if (!\is_array($payload)) {
            return;
        }

        $result = (string)($payload['result'] ?? '');
        $event->setData('result', $result . '<!--telemetry-mutation-->');
    }
}

final class ResponseTest extends TestCase
{
    private ?object $originalRegionInjector = null;

    protected function setUp(): void
    {
        HeaderCollector::reset();
        // Response::setBody() decorates full documents with theme global regions
        // when the Theme runtime is available. This file asserts Response's own
        // body/emission semantics, so pin a pass-through injector.
        $this->originalRegionInjector = ObjectManager::_getInstance(GlobalRegionInjectorInterface::class);
        ObjectManager::setInstance(GlobalRegionInjectorInterface::class, new ResponseTestPassThroughRegionInjector());
    }

    protected function tearDown(): void
    {
        ObjectManager::removeInstance(GlobalRegionInjectorInterface::class);
        if ($this->originalRegionInjector !== null) {
            $injector = $this->originalRegionInjector;
            ObjectManager::setInstance(GlobalRegionInjectorInterface::class, $injector);
        }
        HeaderCollector::reset();
    }

    public function testNormalizeArrayCreatesJsonResponse(): void
    {
        $response = Response::normalize(['ok' => true, 'message' => 'done']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame(['ok' => true, 'message' => 'done'], \json_decode($response->getBody(), true));
    }

    public function testNormalizeStringCreatesHtmlResponse(): void
    {
        $response = Response::normalize('<h1>hello</h1>');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame('<h1>hello</h1>', $response->getBody());
    }

    public function testDevHtmlResponseForcesEdgeNoStoreAtEmission(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('system.deploy');
        $env->setConfig('system.deploy', 'dev');
        try {
            $response = Response::fromContent('<html><body>dev-preview</body></html>', 200, 'text/html; charset=utf-8');
            $response->setHeader('CDN-Cache-Control', 'public, max-age=31536000');
            $response->setHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=31536000');
            $response->setHeader('Cache-Control', 'public, max-age=3600');

            $response->toHttpString(false);

            self::assertSame('no-store', $response->getHeader('CDN-Cache-Control'));
            self::assertSame('no-store', $response->getHeader('Cloudflare-CDN-Cache-Control'));
            self::assertSame(
                'private, no-store, max-age=0, must-revalidate',
                $response->getHeader('Cache-Control'),
            );
        } finally {
            $env->setConfig('system.deploy', $previous);
        }
    }

    public function testDevFpcHitKeepsEdgeCacheHeaders(): void
    {
        $env = Env::getInstance();
        $previous = $env->getConfig('system.deploy');
        $env->setConfig('system.deploy', 'dev');
        try {
            $response = Response::fromContent('<html><body>fpc-hit</body></html>', 200, 'text/html; charset=utf-8');
            $response->setHeader('X-Weline-FPC', 'HIT');
            $response->setHeader('CDN-Cache-Control', 'public, max-age=300');
            $response->setHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=300');
            $response->setHeader('Cache-Control', 'public, max-age=60, must-revalidate');

            $response->toHttpString(false);

            self::assertSame('public, max-age=300', $response->getHeader('CDN-Cache-Control'));
            self::assertSame('public, max-age=300', $response->getHeader('Cloudflare-CDN-Cache-Control'));
            self::assertSame('public, max-age=60, must-revalidate', $response->getHeader('Cache-Control'));
            self::assertSame('HIT', $response->getHeader('X-Weline-FPC'));
        } finally {
            $env->setConfig('system.deploy', $previous);
        }
    }

    public function testWqb1BodyIsNotRewrittenByDocumentCspMeta(): void
    {
        // Simulate a query-bin packet that embeds HTML (preview_html) and lost Content-Type.
        $packet = 'WQB1' . "\x01" . '<html><head></head><body><section class="preview">x</section></body></html>';
        $response = Response::fromContent($packet, 200, null);
        // Force empty content-type path that previously mistook embedded HTML for a document.
        $response->setHeader('Content-Type', '');

        $http = $response->toHttpString(false);

        self::assertStringContainsString($packet, $http);
        self::assertStringNotContainsString('data-weline-csp="1"', $http);
        self::assertSame(0, \strncmp($response->getBody(), 'WQB1', 4));
    }

    public function testJsonBodyIsNotRewrittenByDocumentCspMetaEvenWithHtmlContentType(): void
    {
        $json = '{"success":true,"data":["AQ"]}';
        $response = Response::fromContent($json, 200, 'text/html; charset=utf-8');

        $http = $response->toHttpString(false);

        self::assertStringContainsString($json, $http);
        // Content-Type 误标为 html 时，仍不得把 CSP meta 插进 JSON 正文
        self::assertStringNotContainsString('data-weline-csp="1"', $response->getBody());
        self::assertSame($json, $response->getBody());
    }

    public function testMaintenanceHtmlBodySkipsDocumentCspMetaForWlsParity(): void
    {
        $html = '<!DOCTYPE html><html><head><title>网站维护</title></head><body>m</body></html>';
        $response = Response::fromContent($html, 503, 'text/html; charset=utf-8');
        $response->setHeader('X-Weline-Maintenance', '1');

        $response->toHttpString(false);

        self::assertSame($html, $response->getBody());
        self::assertStringNotContainsString('data-weline-csp="1"', $response->getBody());
        self::assertStringNotContainsString('data-weline-panel-bootstrap', $response->getBody());
    }

    public function testResponseTerminateExceptionCanCarryFrameworkResponse(): void
    {
        $response = Response::json(['ok' => true], 202);
        $exception = new ResponseTerminateException($response);

        self::assertSame(202, $exception->getStatusCode());
        self::assertSame($response->getBody(), $exception->getBody());
        self::assertSame($response->getHeader('Content-Type'), $exception->getHeaders()['Content-Type'] ?? null);
        self::assertStringContainsString('HTTP/1.1 202', $exception->toHttpString());
    }

    public function testResponseTerminateExceptionDoesNotDuplicateExplicitContentLength(): void
    {
        $response = Response::text('abc', 200, 'application/json; charset=utf-8');
        $response->setHeader('Content-Length', '3');

        $exception = new ResponseTerminateException($response);
        $http = $exception->toHttpString();

        self::assertSame(1, \substr_count($http, 'Content-Length:'));
        self::assertStringContainsString("Content-Length: 3\r\n", $http);
    }

    public function testExplicitContentLengthTracksBodyChangedAfterHeaderWasSet(): void
    {
        $response = Response::html('<html><body>old</body></html>');
        $response->setHeader('Content-Length', (string) \strlen($response->getBody()));
        $response->setBody('<html><body>new content</body></html>');
        $response->markTelemetryPrepared();

        $http = $response->toHttpString();
        [$headers, $body] = \explode("\r\n\r\n", $http, 2);

        self::assertStringStartsWith('<html><body>new content', $body);
        self::assertStringContainsString('Content-Length: ' . \strlen($body) . "\r\n", $headers . "\r\n");
    }

    public function testHtmlTerminateResponseIsMutatedBeforeEmission(): void
    {
        $this->installTelemetryMutationObserver();

        $response = Response::html('<html><body>hello</body></html>');

        $http = (new ResponseTerminateException($response))->toHttpString();
        [$headers, $body] = \explode("\r\n\r\n", $http, 2);

        // Emission may append dev-tooling scripts; the contract under test is
        // that the telemetry mutation happens before emission and Content-Length
        // describes the bytes actually emitted.
        $expectedBody = '<html><body>hello</body></html><!--telemetry-mutation-->';
        self::assertStringContainsString('<html><body>hello', $body);
        self::assertStringContainsString('<!--telemetry-mutation-->', $body);
        self::assertStringContainsString('Content-Length: ' . \strlen($body) . "\r\n", $headers . "\r\n");
    }

    public function testPreparedHtmlResponseSkipsRepeatedMutationDuringEmission(): void
    {
        $this->installTelemetryMutationObserver();

        $response = Response::html('<html><body>hello</body></html>')->markTelemetryPrepared();

        $http = $response->toHttpString(false);
        [$headers, $body] = \explode("\r\n\r\n", $http, 2);

        self::assertStringNotContainsString('<!--telemetry-mutation-->', $http);
        self::assertStringStartsWith('<html><body>hello', $body);
        self::assertStringContainsString('Content-Length: ' . \strlen($body) . "\r\n", $headers . "\r\n");
    }

    public function testStandaloneResponseDoesNotPolluteGlobalHeaderCollector(): void
    {
        $globalCollector = HeaderCollector::getInstance();
        $globalCollector->setHeader('X-Global', 'keep');

        $response = Response::json(['ok' => true], 200);
        $response->setHeader('X-Detached', 'yes');

        self::assertSame('keep', $globalCollector->getHeader('X-Global'));
        self::assertNull($globalCollector->getHeader('X-Detached'));
        self::assertSame('yes', $response->getHeader('X-Detached'));
    }

    public function testWlsEmitterDoesNotDuplicateExplicitContentLength(): void
    {
        $collector = HeaderCollector::createDetached();
        $collector->setHeader('Content-Type', 'application/json; charset=utf-8');
        $collector->setHeader('Content-Length', '3');

        $http = (new WlsResponseEmitter())->toHttpString($collector, 'abc');

        self::assertSame(1, \substr_count($http, 'Content-Length:'));
        self::assertStringContainsString("Content-Length: 3\r\n", $http);
    }

    public function testFpmEmitterDoesNotDuplicateExplicitContentLength(): void
    {
        $collector = HeaderCollector::createDetached();
        $collector->setHeader('Content-Type', 'application/json; charset=utf-8');
        $collector->setHeader('Content-Length', '3');

        $http = (new FpmResponseEmitter())->toHttpString($collector, 'abc');

        self::assertSame(1, \substr_count($http, 'Content-Length:'));
        self::assertStringContainsString("Content-Length: 3\r\n", $http);
    }

    private function installTelemetryMutationObserver(): void
    {
        $registry = $this->createMock(EventRegistryInterface::class);
        $registry->method('hasObservers')
            ->willReturnCallback(static fn(string $eventName): bool => $eventName === 'Weline_Framework::telemetry::request_collected');
        $registry->method('getRegistry')->willReturn([
            'events' => [
                'Weline_Framework::telemetry::request_collected' => [
                    'observers' => [[
                        'instance' => ResponseTestMutationObserver::class,
                        'disabled' => 'false',
                        'sort' => 0,
                    ]],
                ],
            ],
        ]);
        $registry->method('matchPattern')->willReturn(false);

        $reader = $this->createMock(XmlReader::class);
        $eventsManager = new EventsManager($reader, $registry);
        ObjectManager::setInstance(EventsManager::class, $eventsManager);

        $observer = new ResponseTestMutationObserver();
        ObjectManager::setInstance(ResponseTestMutationObserver::class, $observer);

        $request = $this->createMock(Request::class);
        $request->method('getUri')->willReturn('/unit/test');
        $request->method('getMethod')->willReturn('GET');
        $request->method('isBackend')->willReturn(false);
        $request->method('isApiBackend')->willReturn(false);
        $request->method('isApiFrontend')->willReturn(false);
        $request->method('isAjax')->willReturn(false);
        $request->method('isIframe')->willReturn(false);
        ObjectManager::setInstance(Request::class, $request);
    }
}

/** @internal Pass-through theme region injector for Response unit tests. */
final class ResponseTestPassThroughRegionInjector implements GlobalRegionInjectorInterface
{
    public function ensure(string $html, string $area = 'frontend'): string
    {
        return $html;
    }

    public function render(string $region): string
    {
        return '';
    }

    public function resetRegions(): void
    {
    }
}
