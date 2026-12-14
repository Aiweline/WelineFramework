<?php
declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\WlsRequest;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;
use Weline\Server\Runtime\WlsRuntime;

final class WlsRuntimeProcessUrlParseFullUriTest extends TestCase
{
    private array $originalServer = [];
    private array $originalGet = [];
    private array $originalPost = [];

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        WelineEnv::getInstance()->reset();
        \Weline\Framework\Http\Request::clearStaticUrlPathCache();
        RequestContext::cleanup();
    }

    protected function tearDown(): void
    {
        Runtime::resetModeCache();
        WelineEnv::getInstance()->reset();
        \Weline\Framework\Http\Request::clearStaticUrlPathCache();
        $_SERVER = $this->originalServer;
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        RequestContext::cleanup();
    }

    public function testProcessUrlParseRebuildsFullRequestUriFromCurrentRequest(): void
    {
        $_GET = [];
        $_POST = [];
        $this->runInRequestFiber(function (): void {
            $parse = [
                'area' => 'backend',
                'uri' => '/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
                'server' => [
                    'REQUEST_SCHEME' => 'https',
                    'HTTP_HOST' => 'p11005ce4.test.weline.com',
                    'REQUEST_URI' => '/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
                    'QUERY_STRING' => 'page_id=152&visual_editor=1',
                    'WELINE_AREA' => 'backend',
                ],
            ];

            $runtime = new WlsRuntime();
            $method = new ReflectionMethod(WlsRuntime::class, 'processUrlParse');
            $method->setAccessible(true);
            $method->invoke($runtime, $parse);

            self::assertSame(
                'https://p11005ce4.test.weline.com/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
                WelineEnv::server('WELINE_FULL_REQUEST_URI')
            );
            self::assertSame(
                '/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
                WelineEnv::server('WELINE_ORIGIN_REQUEST_URI')
            );
        }, [
            'REQUEST_SCHEME' => 'https',
            'HTTP_HOST' => 'p11005ce4.test.weline.com',
            'REQUEST_URI' => '/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
            'WELINE_FULL_REQUEST_URI' => 'https://p11005ce4.test.weline.com/pagebuilder/backend/ai-site-agent/stream-sse?public_id=stale',
            // Visitor ORIGIN is authoritative once set (SEO rewrite keeps the
            // pretty path), so the stale value under test is the FULL URI.
            'WELINE_ORIGIN_REQUEST_URI' => '/pagebuilder/backend/preview/full?page_id=152&visual_editor=1',
        ]);
    }

    public function testProcessUrlParseSyncsParsedRequestUriForWlsRequest(): void
    {
        $_GET = [];
        $_POST = [];
        $this->runInRequestFiber(function (): void {
            $request = WlsRequest::fromRaw(
                "GET /U0Ma5pkoi8tl3wiDiIh6FV0XCo1Tg1E8/CNY/zh_Hans_CN/pagebuilder/backend/page/index HTTP/1.1\r\n"
                . "Host: p11005ce4.test.weline.com\r\n\r\n"
            );

            $parse = [
                'area' => 'backend',
                'uri' => '/pagebuilder/backend/page/index',
                'server' => [
                    'REQUEST_SCHEME' => 'https',
                    'HTTP_HOST' => 'p11005ce4.test.weline.com',
                    'REQUEST_URI' => '/pagebuilder/backend/page/index',
                    'QUERY_STRING' => '',
                    'WELINE_AREA' => 'backend',
                ],
            ];

            $runtime = new WlsRuntime();
            $method = new ReflectionMethod(WlsRuntime::class, 'processUrlParse');
            $method->setAccessible(true);
            $method->invoke($runtime, $parse);

            self::assertSame('/pagebuilder/backend/page/index', WelineEnv::get('request.uri'));
            self::assertTrue((bool) WelineEnv::get('url_parsed', false));
            self::assertSame('/pagebuilder/backend/page/index', $request->getUri());
            self::assertSame('/pagebuilder/backend/page/index', $request->getUrlPath());
        }, []);
    }

    /**
     * WLS requests run inside a request Fiber whose Context is the server
     * authority; on the main thread WelineEnv refuses Context reads and
     * putRequestServer() intentionally does not write superglobals.
     */
    private function runInRequestFiber(callable $callback, ?array $server = null): mixed
    {
        $previousServer = $_SERVER;
        if ($server !== null) {
            $_SERVER = $server;
        }
        try {
            $fiber = new \Fiber(function () use ($callback): mixed {
                Context::enter(Context::fromGlobals(['type' => 'request', 'mode' => 'wls']));
                try {
                    return $callback();
                } finally {
                    Context::leave();
                }
            });
            $fiber->start();
            while ($fiber->isSuspended()) {
                $fiber->resume();
            }

            return $fiber->getReturn();
        } finally {
            $_SERVER = $previousServer;
        }
    }
    public function testProcessUrlParsePreservesDispatcherPublicAuthorityAfterGlobalsEmulation(): void
    {
        $_GET = [];
        $_POST = [];

        $this->runInRequestFiber(function (): void {
            $request = WlsRequest::fromRaw(
                "GET /U0Ma5pkoi8tl3wiDiIh6FV0XCo1Tg1E8/CNY/zh_Hans_CN/weline_mail/backend HTTP/1.1\r\n"
                . "Host: app.example.com:23922\r\n"
                . "Weline-Via-Dispatcher: 1\r\n"
                . "Weline-Original-Host: app.example.com\r\n"
                . "Weline-Original-Scheme: https\r\n"
                . "Weline-Original-Port: 443\r\n"
                . "Weline-Original-Ssl: on\r\n\r\n",
                [
                    'WLS_PORT' => 23922,
                    'WLS_TRUST_FORWARDED_HEADERS' => '1',
                ],
            );

            $emulator = new \Weline\Framework\Runtime\GlobalsEmulator();
            try {
                $emulator->emulate($request);
                $parse = [
                    'area' => 'backend',
                    'uri' => '/weline_mail/backend',
                    'server' => [
                        'REQUEST_SCHEME' => $_SERVER['REQUEST_SCHEME'],
                        'HTTP_HOST' => $_SERVER['HTTP_HOST'],
                        'REQUEST_URI' => '/weline_mail/backend',
                        'QUERY_STRING' => '',
                        'WELINE_AREA' => 'backend',
                    ],
                ];

                $runtime = new WlsRuntime();
                $method = new ReflectionMethod(WlsRuntime::class, 'processUrlParse');
                $method->setAccessible(true);
                $method->invoke($runtime, $parse);

                self::assertSame('https', WelineEnv::get('request.scheme'));
                self::assertSame('app.example.com', WelineEnv::get('server.http_host'));
                self::assertSame(
                    'https://app.example.com/U0Ma5pkoi8tl3wiDiIh6FV0XCo1Tg1E8/CNY/zh_Hans_CN/weline_mail/backend',
                    WelineEnv::server('WELINE_FULL_REQUEST_URI'),
                );
                self::assertStringNotContainsString(
                    ':23922',
                    (string)WelineEnv::server('WELINE_FULL_REQUEST_URI'),
                );
            } finally {
                $emulator->reset();
            }
        }, []);
    }


    public function testProcessUrlParseBackendRequestUriDoesNotKeepPreviousFrontendValue(): void
    {
        $_GET = [];
        $_POST = [];

        $this->runInRequestFiber(function (): void {
            $parse = [
                'area' => 'backend',
                'uri' => '/pagebuilder/backend/ai-site-agent/index?legacy=1',
                'server' => [
                    'REQUEST_SCHEME' => 'https',
                    'HTTP_HOST' => 'p11005ce4.test.weline.com',
                    'WELINE_AREA' => 'backend',
                ],
            ];

            $runtime = new WlsRuntime();
            $method = new ReflectionMethod(WlsRuntime::class, 'processUrlParse');
            $method->setAccessible(true);
            $method->invoke($runtime, $parse);

            // WLS authority is the Context: putRequestServer() intentionally does
            // not write superglobals while Runtime::isPersistent().
            self::assertSame('/pagebuilder/backend/ai-site-agent/index?legacy=1', WelineEnv::server('REQUEST_URI'));
            self::assertSame('legacy=1', WelineEnv::server('QUERY_STRING'));
            self::assertSame('/pagebuilder/backend/ai-site-agent/index?legacy=1', WelineEnv::get('request.uri'));
            self::assertSame(
                'https://p11005ce4.test.weline.com/pagebuilder/backend/ai-site-agent/index?legacy=1',
                WelineEnv::server('WELINE_FULL_REQUEST_URI'),
            );
        }, [
            'REQUEST_SCHEME' => 'https',
            'HTTP_HOST' => 'p11005ce4.test.weline.com',
            'REQUEST_URI' => '/privacy',
            'QUERY_STRING' => '',
            'WELINE_AREA' => 'frontend',
        ]);
    }
}
