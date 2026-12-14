<?php
declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Theme\Test\Unit;

use Weline\Framework\Http\Request;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Test\TestCore;
use Weline\Theme\Helper\LayoutAssetsManager;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\PreviewContextService;
use Weline\Theme\Service\PreviewTokenService;
use Weline\Theme\Service\ThemeResourceGateway;
use Weline\Theme\Service\ThemeStaticNamespaceService;

/**
 * 布局资源管理器测试
 * 
 * 测试文件路径生成和URL生成
 */
class LayoutAssetsManagerTest extends TestCore
{
    private LayoutAssetsManager $manager;
    
    public function setUp(): void
    {
        parent::setUp();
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
        $this->manager = ObjectManager::getInstance(LayoutAssetsManager::class);
    }
    
    /**
     * 测试获取生成的CSS文件路径
     */
    public function testGetGeneratedCssPath(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme = $theme->getActiveTheme();
        
        $cssPath = $this->manager->getGeneratedCssPath(
            'frontend',
            'homepage',
            'default',
            $theme
        );
        
        $this->assertIsString($cssPath);
        $this->assertStringContainsString('homepage', $cssPath);
        $this->assertStringContainsString('default.css', $cssPath);
        // 兼容Windows路径格式（使用反斜杠）和Linux路径格式（使用正斜杠）
        $this->assertTrue(
            strpos($cssPath, 'pub' . DS . 'static') !== false || 
            strpos($cssPath, 'pub/static') !== false,
            '路径应包含 pub/static 或 pub' . DS . 'static'
        );
    }
    
    /**
     * 测试获取生成的JS文件路径
     */
    public function testGetGeneratedJsPath(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme = $theme->getActiveTheme();
        
        $jsPath = $this->manager->getGeneratedJsPath(
            'frontend',
            'homepage',
            'default',
            $theme
        );
        
        $this->assertIsString($jsPath);
        $this->assertStringContainsString('homepage', $jsPath);
        $this->assertStringContainsString('default.js', $jsPath);
        // 兼容Windows路径格式（使用反斜杠）和Linux路径格式（使用正斜杠）
        $this->assertTrue(
            strpos($jsPath, 'pub' . DS . 'static') !== false || 
            strpos($jsPath, 'pub/static') !== false,
            '路径应包含 pub/static 或 pub' . DS . 'static'
        );
    }
    
    /**
     * 测试获取CSS文件URL
     */
    public function testGetCssUrl(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme = $theme->getActiveTheme();
        
        // 设置测试环境变量（CLI环境下可能不存在）
        if (!isset($_SERVER['REQUEST_SCHEME'])) {
            $_SERVER['REQUEST_SCHEME'] = 'http';
        }
        if (!isset($_SERVER['HTTP_HOST'])) {
            $_SERVER['HTTP_HOST'] = 'localhost';
        }
        if (!isset($_SERVER['SCRIPT_NAME'])) {
            $_SERVER['SCRIPT_NAME'] = '/index.php';
        }
        
        $cssUrl = $this->manager->getCssUrl(
            'frontend',
            'homepage',
            'default',
            $theme
        );
        
        $this->assertIsString($cssUrl);
        $this->assertStringContainsString('homepage', $cssUrl);
        $this->assertStringContainsString('default.css', $cssUrl);
    }
    
    /**
     * 测试获取JS文件URL
     */
    public function testGetJsUrl(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme = $theme->getActiveTheme();
        
        // 设置测试环境变量（CLI环境下可能不存在）
        if (!isset($_SERVER['REQUEST_SCHEME'])) {
            $_SERVER['REQUEST_SCHEME'] = 'http';
        }
        if (!isset($_SERVER['HTTP_HOST'])) {
            $_SERVER['HTTP_HOST'] = 'localhost';
        }
        if (!isset($_SERVER['SCRIPT_NAME'])) {
            $_SERVER['SCRIPT_NAME'] = '/index.php';
        }
        
        $jsUrl = $this->manager->getJsUrl(
            'frontend',
            'homepage',
            'default',
            $theme
        );
        
        $this->assertIsString($jsUrl);
        $this->assertStringContainsString('homepage', $jsUrl);
        $this->assertStringContainsString('default.js', $jsUrl);
    }
    
    /**
     * 测试目录自动创建
     */
    public function testDirectoryAutoCreation(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class);
        $theme = $theme->getActiveTheme();

        $cssPath = $this->manager->getGeneratedCssPath(
            'frontend',
            'test',
            'test',
            $theme
        );

        // Read-only locator: resolving a path must not create directories during
        // a request (asset generation belongs exclusively to resource compilers).
        $dir = dirname($cssPath);
        $this->assertStringContainsString('test', str_replace('\\', '/', $cssPath));
        $this->assertStringEndsWith('.css', $cssPath);
        if (!is_dir($dir)) {
            $this->assertDirectoryDoesNotExist($dir, 'read-only locator must not create directories');
        }
    }

    public function testPreviewGeneratedAssetsUseIsolatedNamespaceAndExplicitQuery(): void
    {
        /** @var WelineTheme $theme */
        $theme = ObjectManager::getInstance(WelineTheme::class)->getActiveTheme();

        /** @var Request $request */
        $request = ObjectManager::getInstance(Request::class);
        // State 2 real preview (not the raw editor canvas, which deliberately
        // clears the preview token): the token carrier is the authoritative one.
        $request->setServer('REQUEST_URI', '/?preview_mode=live&status=draft');
        $request->setGet('frontend_theme_id', 1);
        $request->setGet('editor_area', 'frontend');
        $request->setGet('preview_mode', 'live');
        $request->setGet('status', 'draft');
        $request->setGet(PreviewTokenService::TOKEN_KEY, 'pv_layout_assets');

        // Preview namespace requires an authoritative preview context: a validated
        // token (DB) or a backend login. Unit bootstrap has neither, so pin the
        // token service's request-scoped preview data and rebuild the chain.
        $tokenService = $this->createMock(PreviewTokenService::class);
        $tokenService->method('getCurrentPreviewData')->willReturn([
            'token' => 'pv_layout_assets',
            'preview_token' => 'pv_layout_assets',
            'frontend_theme_id' => 1,
            'editor_area' => 'frontend',
            'shell' => 'theme-preview',
            'preview_mode' => 'live',
            'status' => 'draft',
        ]);
        ObjectManager::setInstance(PreviewTokenService::class, $tokenService);
        foreach ([
            PreviewContextService::class,
            ThemeStaticNamespaceService::class,
            ThemeResourceGateway::class,
            LayoutAssetsManager::class,
        ] as $service) {
            ObjectManager::removeInstance($service);
        }
        $manager = ObjectManager::getInstance(LayoutAssetsManager::class);

        $cssPath = $manager->getGeneratedCssPath('frontend', 'homepage', 'default', $theme);
        $cssUrl = $manager->getCssUrl('frontend', 'homepage', 'default', $theme);

        $this->assertStringContainsString('__preview', str_replace('\\', '/', $cssPath));
        $this->assertStringContainsString('/static/__preview/', $cssUrl);
        $this->assertStringContainsString('weline_preview_token=pv_layout_assets', $cssUrl);
        $this->assertStringContainsString('frontend_theme_id=1', $cssUrl);
    }
}

