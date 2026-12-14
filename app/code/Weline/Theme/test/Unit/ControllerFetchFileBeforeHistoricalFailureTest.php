<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit;

use PHPUnit\Framework\TestCase;
use Weline\Framework\DataObject\DataObject;
use Weline\Framework\Event\Event;
use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Theme\Helper\ThemeModeResolver;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Observer\ControllerFetchFileBefore;
use Weline\Theme\Service\LayoutEntity\SolidifiedControllerTemplateResolver;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemePageTypeResolver;
use Weline\Theme\Service\ThemeVirtualLayoutService;

final class ControllerFetchFileBeforeHistoricalFailureTest extends TestCase
{
    private array $previousInstances = [];
    private object $sourceResolver;
    private object $virtualResolver;
    private ThemeContextService $context;
    private array $requestParams = [];

    protected function setUp(): void
    {
        ControllerFetchFileBefore::clearRuntimeCache();
        $request = $this->createMock(Request::class);
        $request->method('getParam')->willReturnCallback(fn($key, $default = null) => $this->requestParams[$key] ?? $default);
        $request->method('getGet')->willReturnCallback(fn($key = '', $default = '') => $this->requestParams[$key] ?? $default);
        $request->method('getServer')->willReturn('');
        $request->method('getRouterData')->willReturn('');
        $request->method('getUrlPath')->willReturn('/');
        $request->method('isBackend')->willReturn(false);
        $this->replaceInstance(Request::class, $request);
        $preview = new class {
            public function isEditorThemeRequest(): bool { return false; }
            public function hasAuthoritativePreviewContext(): bool { return false; }
        };
        $this->replaceInstance(PreviewContextService::class, $preview);

        $this->sourceResolver = new class {
            public ?\Throwable $failure = null;
            public int $calls = 0;
            public array $arguments = [];
            public function resolveExecutableLayoutPath(...$args): ?string
            {
                ++$this->calls;
                $this->arguments = $args;
                if ($this->failure !== null) { throw $this->failure; }
                return null;
            }
        };
        $this->replaceInstance(SolidifiedControllerTemplateResolver::class, $this->sourceResolver);
        $this->virtualResolver = new class {
            public int $calls = 0;
            public function resolvePublishedRuntimeLayout(...$args): ?array
            {
                ++$this->calls;
                return null;
            }
        };
        $this->replaceInstance(ThemeVirtualLayoutService::class, $this->virtualResolver);
        $this->context = $this->createMock(ThemeContextService::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousInstances as $class => $previous) {
            if ($previous === null) { ObjectManager::removeInstance($class); }
            else { ObjectManager::setInstance($class, $previous); }
        }
        ControllerFetchFileBefore::clearRuntimeCache();
        // Sample hygiene: history.test.default / theme 391 must not leave solidify jobs in shared generated/.
        $this->purgeHistoryTestSolidifyJobs();
    }

    /** Debt #2 sample: UT scopes that touch history.test must cancel residual durable jobs. */
    private function purgeHistoryTestSolidifyJobs(): void
    {
        $root = (defined('BP') ? rtrim((string)BP, '/\\') : dirname(__DIR__, 5))
            . '/generated/theme-layout-entities/391/.solidify-jobs';
        if (!is_dir($root)) {
            return;
        }
        foreach (@scandir($root) ?: [] as $file) {
            if ($file === '.' || $file === '..' || !str_ends_with($file, '.json')) {
                continue;
            }
            $path = $root . DIRECTORY_SEPARATOR . $file;
            $raw = @file_get_contents($path);
            if (!is_string($raw) || !str_contains($raw, 'history.test.default')) {
                continue;
            }
            @unlink($path);
        }
    }

    public function testHistoricalSourceFailureCrossesBothFallbackBoundariesUnchanged(): void
    {
        $failure = new \RuntimeException('historical_resource_snapshot_missing');
        $this->sourceResolver->failure = $failure;
        $this->context->method('resolveCurrentScope')->willReturn('history.test.default');
        $observer = $this->observer();
        $event = $this->event();

        $actual = null;
        try {
            $observer->execute($event);
        } catch (\RuntimeException $error) {
            $actual = $error;
        }
        self::assertSame($failure, $actual, 'A missing historical reference must not become a successful original page.');
        self::assertSame(1, $this->sourceResolver->calls);
        self::assertSame(0, $this->virtualResolver->calls);
        self::assertNull($event->getData('data')->getData('layoutTemplate'));
    }

    public function testNestedAccountRouteKeepsExplicitOptionBeforeSelectingOrFallingBackToSource(): void
    {
        $this->requestParams['layout_option'] = 'isolated-original';
        $this->context->method('resolveCurrentScope')->willReturn('history.test.default');
        $failure = new \RuntimeException('historical_resource_snapshot_missing');
        $this->sourceResolver->failure = $failure;
        $event = new Event(['data' => new DataObject([
            'layoutType' => 'account/login',
            'fileName' => 'Weline_Customer::templates/frontend/account/login.phtml',
        ])]);
        $observer = $this->observer();
        $this->seedSolidifyGateDecision('account/login', 'isolated-original');
        try { $observer->execute($event); }
        catch (\RuntimeException $error) { self::assertSame($failure, $error); }
        self::assertSame(1, $this->sourceResolver->calls);
        self::assertSame('isolated-original', $event->getData('data')->getData('layoutOption'));
        self::assertSame('isolated-original', $this->sourceResolver->arguments[2]);
    }

    public function testOuterLayoutFallbackDoesNotHideHistoricalInputFailure(): void
    {
        $failure = new \RuntimeException('historical_intent_reference_missing');
        $scopeCalls = 0;
        $this->context->method('resolveCurrentScope')->willReturnCallback(
            static function () use (&$scopeCalls, $failure): string {
                if (++$scopeCalls === 1) { throw $failure; }
                return 'history.test.default';
            },
        );
        $observer = $this->observer();
        $event = $this->event();

        $actual = null;
        try {
            $observer->execute($event);
        } catch (\RuntimeException $error) {
            $actual = $error;
        }
        self::assertSame($failure, $actual, 'The outer compatibility fallback must rethrow missing historical input.');
        self::assertSame(1, $scopeCalls);
        self::assertSame(0, $this->sourceResolver->calls);
    }

    public function testAbsentSolidifiedSourcePreservesNormalControllerFallback(): void
    {
        $this->context->method('resolveCurrentScope')->willReturn('history.test.default');
        $observer = $this->observer();
        $event = $this->event();
        $observer->execute($event);

        self::assertSame(1, $this->sourceResolver->calls);
        self::assertSame(1, $this->virtualResolver->calls);
        self::assertSame('Weline_Theme::original-content.phtml', $event->getData('data')->getData('fileName'));
    }

    private function observer(): ControllerFetchFileBefore
    {
        $this->seedSolidifyGateDecision('history-test');
        $theme = $this->createMock(WelineTheme::class);
        $theme->method('getId')->willReturn(391);
        $mode = $this->createMock(ThemeModeResolver::class);
        $mode->method('resolve')->willReturn('default');
        $observer = new ControllerFetchFileBefore($theme, $this->context, new ThemePageTypeResolver(), $mode);
        $state = (new \ReflectionMethod($observer, 'requestCacheState'))->invoke(null);
        $state->themeByAreaCache['frontend|published'] = $theme;
        $state->layoutConfigCache['391_frontend_history.test.default'] = [];
        $state->colorsCache['391_frontend_history.test.default'] = [];
        $state->resolvedLayoutPathCache['theme/frontend/layouts/history-test/default.phtml|391|frontend'] = null;
        return $observer;
    }

    private function event(): Event
    {
        return new Event(['data' => new DataObject([
            'layoutType' => 'history-test.default',
            'fileName' => 'Weline_Theme::original-content.phtml',
        ])]);
    }

    /**
     * Pin the async solidify gate to its non-forcing branch through the gate's
     * own documented per-request decision memo. The gate class is final, so a
     * PHPUnit double is impossible; these checks cover the source/virtual
     * fallback chain below the gate.
     */
    private function seedSolidifyGateDecision(string $layoutType, string $layoutOption = 'default'): void
    {
        RequestContext::set(
            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION,
            [
                'serial_key' => 'unit',
                'use_original_template' => false,
                'reason' => 'fresh',
                '_eval_key' => \implode('|', ['391', 'frontend', 'history.test.default', 'normal', $layoutType, $layoutOption]),
            ],
        );
    }

    private function replaceInstance(string $class, object $instance): void
    {
        $this->previousInstances[$class] = ObjectManager::_getInstance($class);
        ObjectManager::setInstance($class, $instance);
    }
}
