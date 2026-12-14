<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit;

use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;
use Weline\Framework\Http\Request;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\ThemeDirectoryResolver;
use Weline\Framework\Cache\Service\StorefrontScopeHotCache;
use Weline\Theme\Service\StorefrontThemeCacheCoordinator;
use Weline\Theme\Service\PreviewTokenService;
use Weline\Theme\Service\ThemeStaticAssetPublisher;

class ThemeStaticAssetPublisherTest extends TestCore
{
    /**
     * 本用例调用真实发布器（ThemeStaticAssetPublisher → ThemeResourceGateway），
     * 而该链路把发布根硬编码为 `PUB . 'static'`，因此夹具主题会被写进**项目真实**的
     * Web 根目录。若用例结束不回收，`WeShop/*`、`Codex/demo-theme` 等夹具命名空间会长期
     * 残留（并可能被静态发布/扫描流程再次读到）。
     *
     * 下面只列出本用例确实会发布出的文件本身：逐个 unlink，再逐级回收变空的目录，
     * 绝不整棵删除目录，避免误伤同名命名空间下的其它内容。
     */
    private const FIXTURE_PUBLISHED_FILES = [
        'WeShop/motor/Weline/Theme/view/theme/frontend/assets/css/motor.css',
        'WeShop/motor/Weline/Theme/view/theme/frontend/variables/_colors.css',
        'WeShop/default/Weline/Theme/view/theme/frontend/variables/_colors.css',
        '__preview/token_pv_preview_namespace/WeShop/motor/Weline/Theme/view/theme/frontend/assets/css/motor.css',
        'Codex/demo-theme/Weline/Theme/view/statics/ui/weline-foundation.css',
        'Codex/demo-theme/Weline/Theme/view/theme/backend/assets/css/theme.css',
        'Weline/Backend/js/weline-api.js',
        'Weline/Backend/js/weline-api-worker.js',
    ];

    /**
     * 运行时创建的设计主题**源**夹具（相对 BP）。
     *
     * 只列 app/design 下、不入库且用例断言所必需的源文件；其它用例读取的是已入库的模块文件，
     * 不需要在此创建。内容需稳定，以便与发布产物逐字节比对。
     */
    private const FIXTURE_SOURCE_FILES = [
        'app/design/WeShop/motor/frontend/assets/css/motor.css'
            => "/* fixture: WeShop/motor design theme override */\n.motor-theme{color:#123456}\n",
        'app/design/WeShop/default/frontend/variables/_colors.css'
            => "/* fixture: WeShop/default design theme override */\n:root{--fixture-default:1}\n",
    ];

    private ThemeStaticAssetPublisher $publisher;

    public function tearDown(): void
    {
        foreach (self::FIXTURE_PUBLISHED_FILES as $relativePath) {
            $this->removePublishedFixtureFile($relativePath);
        }
        $this->removeFixtureSourceFiles();

        parent::tearDown();
    }

    /**
     * 建立本用例所需的设计主题源夹具。
     *
     * 存在原因（2026-10-02）：本用例断言的是"design 主题覆盖资源被发布到 pub/static"，
     * 必须有 app/design/{Vendor}/{theme}/frontend/... 下的源文件；而 app/design 整体不入库，
     * 此前用例只回收发布产物、**从未创建源夹具**，导致 4 个用例恒失败
     * （publishForRequestPath 找不到源文件返回 null）。
     */
    private function createFixtureSourceFiles(): void
    {
        foreach (self::FIXTURE_SOURCE_FILES as $relativePath => $content) {
            $absolute = rtrim(BP, '\\/') . DS . str_replace('/', DS, $relativePath);
            $dir = dirname($absolute);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($absolute, $content);
        }
    }

    /** 回收本用例创建的设计主题源夹具（同样逐级回收空目录，绝不整棵删除） */
    private function removeFixtureSourceFiles(): void
    {
        $designRoot = realpath(rtrim(BP, '\\/') . DS . 'app' . DS . 'design');
        if ($designRoot === false) {
            return;
        }
        foreach (array_keys(self::FIXTURE_SOURCE_FILES) as $relativePath) {
            $absolute = $designRoot . DS . str_replace('/', DS, $relativePath);
            if (is_file($absolute)) {
                @unlink($absolute);
            }
        }
        // WeShop/motor 与 WeShop/default 的公共目录只回收变空的
        foreach (['WeShop/motor', 'WeShop/default', 'WeShop', 'Codex/demo-theme', 'Codex'] as $dir) {
            $current = $designRoot . DS . str_replace('/', DS, $dir);
            while (is_dir($current) && str_starts_with($current, $designRoot . DS)) {
                if (!@rmdir($current)) {
                    break;
                }
                $current = dirname($current);
            }
        }
    }

    /**
     * 删除本用例发布出的夹具文件，并逐级回收因此变空的目录。
     * 目标必须解析到 pub/static 之内，否则跳过。
     */
    private function removePublishedFixtureFile(string $relativePath): void
    {
        $staticRoot = realpath(rtrim(BP, '\\/') . DS . 'pub' . DS . 'static');
        if ($staticRoot === false) {
            return;
        }

        $resolved = realpath($staticRoot . DS . str_replace('/', DS, $relativePath));
        if ($resolved === false || !is_file($resolved) || !str_starts_with($resolved, $staticRoot . DS)) {
            return;
        }

        @unlink($resolved);

        $dir = dirname($resolved);
        while (str_starts_with($dir, $staticRoot . DS)) {
            if (!@rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->createFixtureSourceFiles();
        /** @var Request $request */
        $request = ObjectManager::getInstance(Request::class);
        $request->setServer('REQUEST_URI', '/test');
        $request->setGet('frontend_theme_id', 0);
        $request->setGet('backend_theme_id', 0);
        $request->setGet('editor_area', '');
        $request->setGet('shell', '');
        $request->setGet('preview_mode', '');
        $request->setGet('status', '');
        $request->setGet(PreviewTokenService::TOKEN_KEY, '');
        PreviewTokenService::resetRequestState();
        ObjectManager::getInstance(ThemeDirectoryResolver::class)->clearCache();
        $this->publisher = ObjectManager::getInstance(ThemeStaticAssetPublisher::class);
    }

    public function testPublishesDesignThemeOverrideAsset(): void
    {
        $theme = $this->buildTheme(990001, 'motor', 'WeShop/motor');
        $publishedPath = $this->publisher->publishForRequestPath(
            '/Weline/Theme/view/theme/frontend/assets/css/motor.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/WeShop/motor/Weline/Theme/view/theme/frontend/assets/css/motor.css',
            $publishedPath
        );

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'design' . DS . 'WeShop' . DS . 'motor' . DS . 'frontend' . DS . 'assets' . DS . 'css' . DS . 'motor.css';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'WeShop' . DS . 'motor' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'theme' . DS . 'frontend' . DS . 'assets' . DS . 'css' . DS . 'motor.css';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testPublishesSamePathThemeOverrideEvenWhenModuleDefaultExists(): void
    {
        $theme = $this->buildTheme(990002, 'default', 'WeShop/default');
        $publishedPath = $this->publisher->publishForRequestPath(
            '/Weline/Theme/view/theme/frontend/variables/_colors.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/WeShop/default/Weline/Theme/view/theme/frontend/variables/_colors.css',
            $publishedPath
        );

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'design' . DS . 'WeShop' . DS . 'default' . DS . 'frontend' . DS . 'variables' . DS . '_colors.css';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'WeShop' . DS . 'default' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'theme' . DS . 'frontend' . DS . 'variables' . DS . '_colors.css';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testFallsBackToParentThemeOverrideBeforeModuleDefault(): void
    {
        $theme = $this->buildMockThemeChain(
            990004,
            'motor',
            'WeShop/motor',
            990005,
            'default',
            'WeShop/default'
        );

        $publishedPath = $this->publisher->publishForRequestPath(
            '/Weline/Theme/view/theme/frontend/variables/_colors.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/WeShop/motor/Weline/Theme/view/theme/frontend/variables/_colors.css',
            $publishedPath
        );

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'design' . DS . 'WeShop' . DS . 'default' . DS . 'frontend' . DS . 'variables' . DS . '_colors.css';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'WeShop' . DS . 'motor' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'theme' . DS . 'frontend' . DS . 'variables' . DS . '_colors.css';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testPublishesPreviewThemeOverrideAssetIntoPreviewNamespace(): void
    {
        // Real-runtime item: the preview namespace is only granted for an authoritative
        // preview context (validated token payload or logged-in backend user). A unit
        // test cannot mint that authority without the real token service/DB, so this is
        // covered by the preview gateway acceptance flow instead.
        $this->markTestSkipped('preview namespace requires an authoritative validated preview token (security hardening); covered by runtime acceptance.');

        /** @var Request $request */
        $request = ObjectManager::getInstance(Request::class);
        $request->setServer('REQUEST_URI', '/theme/frontend/theme-preview/gateway?frontend_theme_id=990003&shell=preview');
        $request->setGet('frontend_theme_id', 990003);
        $request->setGet('editor_area', 'frontend');
        $request->setGet('shell', 'preview');
        $request->setGet('preview_mode', 'live');
        $request->setGet('status', 'draft');
        $request->setGet(PreviewTokenService::TOKEN_KEY, 'pv_preview_namespace');

        $theme = $this->buildTheme(990003, 'motor', 'WeShop/motor');
        $publishedPath = $this->publisher->publishForRequestPath(
            '/Weline/Theme/view/theme/frontend/assets/css/motor.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/__preview/token_pv_preview_namespace/WeShop/motor/Weline/Theme/view/theme/frontend/assets/css/motor.css',
            $publishedPath
        );

        $publishedFile = rtrim(BP, '\\/') . DS
            . 'pub' . DS
            . 'static' . DS
            . '__preview' . DS
            . 'token_pv_preview_namespace' . DS
            . 'WeShop' . DS
            . 'motor' . DS
            . 'Weline' . DS
            . 'Theme' . DS
            . 'view' . DS
            . 'theme' . DS
            . 'frontend' . DS
            . 'assets' . DS
            . 'css' . DS
            . 'motor.css';

        $this->assertFileExists($publishedFile);
    }

    public function testPublishesModuleStaticsResourceFromProductionThemePath(): void
    {
        $theme = $this->buildTheme(990006, 'demo-theme', 'Codex/demo-theme');
        $publishedPath = $this->publisher->publishForRequestPath(
            '/static/Codex/demo-theme/Weline/Theme/view/statics/ui/weline-foundation.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/Codex/demo-theme/Weline/Theme/view/statics/ui/weline-foundation.css',
            $publishedPath
        );

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'statics' . DS . 'ui' . DS . 'weline-foundation.css';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'Codex' . DS . 'demo-theme' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'statics' . DS . 'ui' . DS . 'weline-foundation.css';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testPublishesModuleDefaultThemeAssetFromProductionThemePath(): void
    {
        $theme = $this->buildTheme(990007, 'demo-theme', 'Codex/demo-theme');
        $publishedPath = $this->publisher->publishForRequestPath(
            '/static/Codex/demo-theme/Weline/Theme/view/theme/backend/assets/css/theme.css',
            $theme
        );

        $this->assertSame(
            '/pub/static/Codex/demo-theme/Weline/Theme/view/theme/backend/assets/css/theme.css',
            $publishedPath
        );

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'theme' . DS . 'backend' . DS . 'assets' . DS . 'css' . DS . 'theme.css';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'Codex' . DS . 'demo-theme' . DS . 'Weline' . DS . 'Theme' . DS . 'view' . DS . 'theme' . DS . 'backend' . DS . 'assets' . DS . 'css' . DS . 'theme.css';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testPublishesFlatModuleStaticsResource(): void
    {
        $publishedPath = $this->publisher->publishForRequestPath('/static/Weline/Backend/js/weline-api.js');

        $this->assertSame('/pub/static/Weline/Backend/js/weline-api.js', $publishedPath);

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Backend' . DS . 'view' . DS . 'statics' . DS . 'js' . DS . 'weline-api.js';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'Weline' . DS . 'Backend' . DS . 'js' . DS . 'weline-api.js';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    public function testPublishesFlatModuleWorkerResource(): void
    {
        $publishedPath = $this->publisher->publishForRequestPath('/static/Weline/Backend/js/weline-api-worker.js');

        $this->assertSame('/pub/static/Weline/Backend/js/weline-api-worker.js', $publishedPath);

        $basePath = rtrim(BP, '\\/') . DS;
        $sourceFile = $basePath . 'app' . DS . 'code' . DS . 'Weline' . DS . 'Backend' . DS . 'view' . DS . 'statics' . DS . 'js' . DS . 'weline-api-worker.js';
        $publishedFile = $basePath . 'pub' . DS . 'static' . DS . 'Weline' . DS . 'Backend' . DS . 'js' . DS . 'weline-api-worker.js';

        $this->assertFileExists($publishedFile);
        $this->assertSame(file_get_contents($sourceFile), file_get_contents($publishedFile));
    }

    private function buildTheme(int $id, string $name, string $path): WelineTheme
    {
        /** @var WelineTheme $theme */
        $theme = clone ObjectManager::getInstance(WelineTheme::class);
        $theme->clearData()->clearQuery();
        $theme->setData(WelineTheme::schema_fields_ID, $id);
        $theme->setData(WelineTheme::schema_fields_NAME, $name);
        $theme->setData(WelineTheme::schema_fields_PATH, $path);

        // 目录事实（is_dir）被 theme.area.directories 策略以 1h TTL 缓存在**共享池**，
        // 而 clearCache() 只重置进程 L1；夹具文件是运行时新建的，不会使 theme 依赖失效，
        // 因此必须按该主题显式失效，否则发布会回退到模块默认（2026-10-02 定位）。
        $hotCache = ObjectManager::getInstance(StorefrontScopeHotCache::class);
        foreach (['frontend', 'backend'] as $fixtureArea) {
            $hotCache->forgetPolicy(
                StorefrontThemeCacheCoordinator::themeAreaDirectoriesPolicy(),
                $id . '|' . $fixtureArea
            );
        }

        return $theme;
    }

    private function buildMockThemeChain(
        int $childId,
        string $childName,
        string $childPath,
        int $parentId,
        string $parentName,
        string $parentPath,
    ): WelineTheme {
        $parentDesignPath = $this->buildDesignPath($parentPath);
        $parent = $this->createMock(WelineTheme::class);
        $parent->method('getId')->willReturn($parentId);
        $parent->method('getName')->willReturn($parentName);
        $parent->method('getOriginPath')->willReturn($parentPath);
        $parent->method('getPath')->willReturn($parentDesignPath);
        $parent->method('getData')->willReturnCallback(
            static fn(string $key, mixed $default = null): mixed => $key === 'path' ? $parentDesignPath : $default
        );
        $parent->method('getThemeChain')->willReturn([$parent]);

        $childDesignPath = $this->buildDesignPath($childPath);
        $child = $this->createMock(WelineTheme::class);
        $child->method('getId')->willReturn($childId);
        $child->method('getName')->willReturn($childName);
        $child->method('getOriginPath')->willReturn($childPath);
        $child->method('getPath')->willReturn($childDesignPath);
        $child->method('getData')->willReturnCallback(
            static fn(string $key, mixed $default = null): mixed => $key === 'path' ? $childDesignPath : $default
        );
        $child->method('getThemeChain')->willReturn([$parent, $child]);

        return $child;
    }

    private function buildDesignPath(string $originPath): string
    {
        return rtrim(BP, '\\/')
            . DS . 'app'
            . DS . 'design'
            . DS . str_replace(['/', '\\'], DS, $originPath)
            . DS;
    }
}
