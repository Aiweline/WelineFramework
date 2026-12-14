<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Weline\Framework\Event\Event;
use Weline\Framework\Http\Request;
use Weline\Framework\Http\Url;
use Weline\Theme\Observer\UrlGenerateParamsCarryEditorThemeId;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\PreviewTokenService;

\defined('BP') || \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);

final class UrlGenerateParamsCarryEditorThemeIdTest extends TestCase
{
    /** @var array{has_context: bool, had_uri: bool, uri: mixed} */
    private array $ambientUri = ['has_context' => false, 'had_uri' => false, 'uri' => null];

    protected function setUp(): void
    {
        parent::setUp();
        // PreviewContextService reads the raw URI through WelineEnv (Context first).
        // An ambient Context leaked by another test must not shadow $_SERVER, so
        // remember it and let each test publish its URI into both carriers.
        if (\Weline\Framework\Context::hasCurrent()) {
            $context = \Weline\Framework\Context::getCurrent();
            $this->ambientUri = [
                'has_context' => true,
                'had_uri' => $context->has('input.server.REQUEST_URI'),
                'uri' => $context->server('REQUEST_URI'),
            ];
        }
    }

    protected function tearDown(): void
    {
        if ($this->ambientUri['has_context'] && \Weline\Framework\Context::hasCurrent()) {
            if ($this->ambientUri['had_uri']) {
                \Weline\Framework\Env\WelineEnv::setServer('REQUEST_URI', $this->ambientUri['uri'], 'UrlGenerateParamsCarryEditorThemeIdTest restore');
            } else {
                \Weline\Framework\Env\WelineEnv::removeServer('REQUEST_URI');
            }
        }
        parent::tearDown();
    }

    private function publishRequestUri(string $uri): void
    {
        $_SERVER['REQUEST_URI'] = $uri;
        if (\Weline\Framework\Context::hasCurrent()) {
            \Weline\Framework\Env\WelineEnv::setServer('REQUEST_URI', $uri, 'UrlGenerateParamsCarryEditorThemeIdTest');
        }
    }

    public function testInjectsMinimalEditorIdentityOnSameHostAbsoluteUrl(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $url->method('isLink')->willReturn(true);

        $_SERVER['HTTP_HOST'] = 'shop.test';
        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => 'https://shop.test/products?page=2']);
        $observer->execute($event);

        $out = (string)$event->getData('data');
        self::assertStringContainsString('theme_id=3', $out);
        self::assertStringContainsString('frontend_theme_id=3', $out);
        self::assertStringContainsString('editor_mode=1', $out);
        self::assertStringContainsString('shell=theme-editor', $out);
        self::assertStringContainsString('page=2', $out);
    }

    public function testSkipsBackendThemeListUrl(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $url->method('isLink')->willReturn(true);

        $_SERVER['HTTP_HOST'] = 'shop.test';
        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => 'https://shop.test/weline_admin/theme/backend/index']);
        $observer->execute($event);

        self::assertSame(
            'https://shop.test/weline_admin/theme/backend/index',
            (string)$event->getData('data'),
            'Editor chrome back link must stay free of canvas identity query'
        );
    }

    public function testSkipsRelativeBackendPathWithoutHost(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $url->method('isLink')->willReturn(false);

        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => '/theme/backend/index']);
        $observer->execute($event);

        self::assertSame('/theme/backend/index', (string)$event->getData('data'));
    }

    public function testEarlyReturnsWhenNotCanvas(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => 'https://shop.test/products']);
        $observer->execute($event);

        self::assertSame('https://shop.test/products', (string)$event->getData('data'));
    }

    public function testSkipsExternalHosts(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $url->method('isLink')->willReturn(true);

        $_SERVER['HTTP_HOST'] = 'shop.test';
        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => 'https://external.test/path']);
        $observer->execute($event);

        self::assertSame('https://external.test/path', (string)$event->getData('data'));
    }

    public function testDoesNotOverwriteExistingThemeId(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: null,
        );
        $url = $this->createMock(Url::class);
        $url->method('isLink')->willReturn(false);

        $observer = new UrlGenerateParamsCarryEditorThemeId($preview, $url);
        $event = new Event(['data' => '/products?theme_id=9']);
        $observer->execute($event);

        $out = (string)$event->getData('data');
        $query = [];
        \parse_str((string)(\parse_url($out, \PHP_URL_QUERY) ?: ''), $query);
        self::assertSame('9', (string)($query['theme_id'] ?? ''));
        self::assertSame('3', (string)($query['frontend_theme_id'] ?? ''));
        self::assertSame('1', (string)($query['editor_mode'] ?? ''));
    }

    public function testGateRejectsWhenTokenPresent(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 3,
            token: 'tok-abc',
        );
        self::assertFalse($preview->shouldCarryEditorIdentityOnGeneratedUrls());
    }

    public function testGateRejectsWithoutThemeId(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 0,
            token: null,
        );
        self::assertFalse($preview->shouldCarryEditorIdentityOnGeneratedUrls());
    }

    public function testGateAcceptsFrontendThemeIdFallback(): void
    {
        $preview = $this->makePreviewContext(
            editorMode: '1',
            themeId: 0,
            token: null,
            frontendThemeId: 7,
        );
        self::assertTrue($preview->shouldCarryEditorIdentityOnGeneratedUrls());
        $params = $preview->getEditorIdentityCarryQueryParams();
        self::assertSame(7, $params['theme_id']);
        self::assertSame(7, $params['frontend_theme_id']);
    }

    private function makePreviewContext(
        string $editorMode,
        int $themeId,
        ?string $token,
        int $frontendThemeId = 0,
    ): PreviewContextService {
        $query = [];
        if ($editorMode !== '') {
            $query['editor_mode'] = $editorMode;
        }
        if ($themeId > 0) {
            $query['theme_id'] = (string)$themeId;
        }
        if ($frontendThemeId > 0) {
            $query['frontend_theme_id'] = (string)$frontendThemeId;
        }
        // Carry gate reads RAW query — syncRequest-injected GET alone must not enable it.
        $this->publishRequestUri('/products' . ($query !== [] ? '?' . \http_build_query($query) : ''));

        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($editorMode, $themeId, $frontendThemeId) {
                return match ($key) {
                    'editor_mode' => $editorMode,
                    'shell' => '',
                    'theme_id' => $themeId,
                    'frontend_theme_id' => $frontendThemeId,
                    'editor_context' => null,
                    default => $default,
                };
            }
        );

        $tokenService = $this->createMock(PreviewTokenService::class);
        $tokenService->method('getTokenFromRequest')->willReturn($token);

        $ref = new ReflectionClass(PreviewContextService::class);
        /** @var PreviewContextService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('request')->setValue($service, $request);
        $ref->getProperty('previewTokenService')->setValue($service, $tokenService);

        return $service;
    }

    public function testGateRejectsSyncRequestInjectedShellWithoutRawCanvasMarkers(): void
    {
        $this->publishRequestUri('/~site/grocery/about');
        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null) {
                return match ($key) {
                    'editor_mode' => '',
                    'shell' => 'theme-editor',
                    'theme_id' => 7,
                    'frontend_theme_id' => 7,
                    'editor_context' => '{"scope":{}}',
                    default => $default,
                };
            }
        );
        $tokenService = $this->createMock(PreviewTokenService::class);
        $tokenService->method('getTokenFromRequest')->willReturn(null);

        $ref = new ReflectionClass(PreviewContextService::class);
        /** @var PreviewContextService $preview */
        $preview = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('request')->setValue($preview, $request);
        $ref->getProperty('previewTokenService')->setValue($preview, $tokenService);

        self::assertFalse(
            $preview->shouldCarryEditorIdentityOnGeneratedUrls(),
            'Live preview must not carry canvas identity when shell=theme-editor is only syncRequest-injected'
        );
    }

    public function testStripEditorCanvasQueryFromStorefrontUrl(): void
    {
        $dirty = 'https://p05113ef3.test.weline.com/~site/grocery/about'
            . '?theme_id=7&frontend_theme_id=7&editor_mode=1&shell=theme-editor'
            . '&editor_context=%7B%22scope%22%3A%7B%7D%7D&keep=1';
        $clean = PreviewContextService::stripEditorCanvasQueryFromStorefrontUrl($dirty);
        self::assertStringContainsString('keep=1', $clean);
        self::assertStringNotContainsString('editor_mode=', $clean);
        self::assertStringNotContainsString('shell=', $clean);
        self::assertStringNotContainsString('editor_context=', $clean);
        self::assertStringNotContainsString('theme_id=', $clean);
    }
}
