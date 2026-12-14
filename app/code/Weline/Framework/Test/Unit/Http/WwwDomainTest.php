<?php

declare(strict_types=1);

namespace Weline\Framework\Http\Test;

use Weline\Framework\Context;
use Weline\Framework\Http\Url;
use Weline\Framework\Test\TestCore;

/**
 * WWW 和非 WWW 域名测试
 * 测试生产环境中 www 和非 www 域名的访问情况
 */
class WwwDomainTest extends TestCore
{
    /**
     * 保存原始 $_SERVER 状态
     */
    private array $originalServer = [];

    /** True when simulateServer() entered the request Context this test owns. */
    private bool $ownsParserContext = false;

    /**
     * 测试前准备
     */
    protected function setUp(): void
    {
        parent::setUp();
        // 保存原始 $_SERVER
        $this->originalServer = $_SERVER;
        // 清空静态缓存
        Url::$parserSites = [];
        Url::$parserMatchs = [];
        Url::$parserCache = [];
        Url::$parserUrlCache = [];
        Url::$splitUrlCache = [];
        Url::$parserServer = [];
    }

    /**
     * 测试后清理
     */
    protected function tearDown(): void
    {
        // 恢复原始 $_SERVER
        if ($this->ownsParserContext) {
            Context::leave();
            $this->ownsParserContext = false;
        }
        $_SERVER = $this->originalServer;
        // 清空静态缓存
        Url::$parserSites = [];
        Url::$parserMatchs = [];
        Url::$parserCache = [];
        Url::$parserUrlCache = [];
        Url::$splitUrlCache = [];
        Url::$parserServer = [];
        parent::tearDown();
    }

    /**
     * 模拟服务器环境
     */
    private function simulateServer(string $host, string $requestUri, string $scheme = 'http', int $port = 80): void
    {
        $_SERVER['HTTP_HOST'] = $host . ($port != 80 && $port != 443 ? ':' . $port : '');
        $_SERVER['REQUEST_URI'] = $requestUri;
        $_SERVER['REQUEST_SCHEME'] = $scheme;
        $_SERVER['SERVER_PORT'] = (string)$port;
        $_SERVER['HTTPS'] = ($scheme === 'https') ? 'on' : '';
        $_SERVER['SERVER_NAME'] = $host;
        // The wire snapshot is owned by this fixture: CLI bootstrap injects
        // /test origin facts that resealVisitorUriFromWire() would prefer.
        $_SERVER['WELINE_ORIGIN_REQUEST_URI'] = $requestUri;
        unset($_SERVER['ORIGIN_REQUEST_URI'], $_SERVER['WELINE_FULL_REQUEST_URI'], $_SERVER['WELINE_VISITOR_REQUEST_URI']);
        // 清空可能影响测试的变量
        unset($_SERVER['WELINE_WEBSITE_URL']);
        unset($_SERVER['WELINE_WEBSITE_ID']);
        unset($_SERVER['WELINE_WEBSITE_CODE']);

        // Parser facts are Context authority. Re-enter with the simulated wire
        // snapshot on every call so repeated simulateServer() stays consistent.
        Context::enter(Context::fromGlobals());
        $this->ownsParserContext = true;
        Url::resetParserRequestCaches();
    }

    /**
     * 模拟网站配置（通过事件）
     */
    private function setupWebsiteConfig(string $siteUrl): void
    {
        // 模拟网站配置
        Url::$parserSites = [
            $siteUrl => [
                'website_id' => 1,
                'name' => '测试网站',
                'code' => 'test',
                'url' => $siteUrl,
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ]
        ];
    }

    /**
     * 一次性模拟多个网站配置
     *
     * @param array<string, array<string, mixed>> $sites
     */
    private function setupWebsiteConfigs(array $sites): void
    {
        Url::$parserSites = $sites;
    }

    private function enterParserRequestContext(): void
    {
        Context::enter(Context::fromGlobals());
        Url::resetParserRequestCaches();
    }

    private function leaveParserRequestContext(): void
    {
        Context::leave();
        Url::resetParserRequestCaches();
    }

    /**
     * 测试场景1：网站配置为 example.com，访问 www.example.com
     * 这是生产环境常见的问题场景
     */
    public function testWwwAccessWhenSiteConfiguredAsNonWww(): void
    {
        $siteUrl = 'http://example.com';
        $this->setupWebsiteConfig($siteUrl);
        
        // www 是不同域名：未显式配置时不得自动合并（用户裁决 2026-12-10）。
        $this->simulateServer('www.example.com', '/test');
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'www 未配置时不得匹配 example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 测试场景2：网站配置为 www.example.com，访问 example.com
     */
    public function testNonWwwAccessWhenSiteConfiguredAsWww(): void
    {
        $siteUrl = 'http://www.example.com';
        $this->setupWebsiteConfig($siteUrl);
        
        // 非 www 是不同域名：未显式配置时不得自动合并。
        $this->simulateServer('example.com', '/test');
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'example.com 未配置时不得匹配 www.example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 测试场景3：网站配置为 example.com，访问 example.com（正常情况）
     */
    public function testExactMatch(): void
    {
        $siteUrl = 'http://example.com';
        $this->setupWebsiteConfig($siteUrl);
        
        // 模拟访问 example.com
        $this->simulateServer('example.com', '/test');
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $websiteUrl = $result['website_url'] ?? '';
        $this->assertNotEmpty($websiteUrl, '应该能够匹配到网站');
    }

    /**
     * 测试场景4：HTTPS 协议下的 www 和非 www 匹配
     */
    public function testHttpsWwwMatching(): void
    {
        $siteUrl = 'https://example.com';
        $this->setupWebsiteConfig($siteUrl);
        
        // www 未显式配置 → 不匹配（即使是 HTTPS）。
        $this->simulateServer('www.example.com', '/test', 'https', 443);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'HTTPS 下 www 未配置也不得自动合并');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 测试场景5：带端口的域名匹配
     */
    public function testDomainWithPortMatching(): void
    {
        $siteUrl = 'http://example.com:8080';
        $this->setupWebsiteConfig($siteUrl);
        
        // www 未显式配置 → 不匹配（端口一致也不行）。
        $this->simulateServer('www.example.com', '/test', 'http', 8080);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'www 未配置时不得匹配带端口的 example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 测试场景6：子域名不应该被误匹配
     */
    public function testSubdomainShouldNotMatch(): void
    {
        $siteUrl = 'http://example.com';
        $this->setupWebsiteConfig($siteUrl);
        
        // 模拟访问 api.example.com（子域名，不应该匹配）
        $this->simulateServer('api.example.com', '/test');
        
        $result = Url::parser();
        
        // 子域名不应该匹配到主域名配置
        // 这个测试验证我们的规范化逻辑不会过度匹配
        $this->assertIsArray($result);
        
        // 子域名不应该匹配到主域名配置
        // 如果匹配失败，result 中可能没有 'website' 键，或者 website_url 不匹配
        if (isset($result['website'])) {
            // 如果匹配了，验证不是误匹配
            $matchedUrl = $result['website_url'] ?? '';
            $this->assertNotEquals($siteUrl, $matchedUrl, '子域名不应该匹配到主域名配置');
        }
    }
    
    /**
     * 测试场景8：测试域名规范化函数 normalizeHost
     */
    public function testNormalizeHostFunction(): void
    {
        if (!method_exists(Url::class, 'normalizeHost')) {
            $this->markTestSkipped('normalizeHost 方法已移除，跳过测试。');
        }

        $normalizeHost = [Url::class, 'normalizeHost'];

        // 测试移除 www
        $this->assertEquals('example.com', call_user_func($normalizeHost, 'www.example.com', true));
        $this->assertEquals('example.com', call_user_func($normalizeHost, 'example.com', true));
        
        // 测试添加 www
        $this->assertEquals('www.example.com', call_user_func($normalizeHost, 'example.com', false));
        $this->assertEquals('www.example.com', call_user_func($normalizeHost, 'www.example.com', false));
        
        // 测试带端口的情况
        $this->assertEquals('example.com', call_user_func($normalizeHost, 'www.example.com:8080', true));
    }
    
    /**
     * 测试场景9：测试 isHostMatch 函数
     */
    public function testIsHostMatchFunction(): void
    {
        if (!method_exists(Url::class, 'isHostMatch')) {
            $this->markTestSkipped('isHostMatch 方法已移除，跳过测试。');
        }

        $isHostMatch = [Url::class, 'isHostMatch'];

        // www 和非 www 应该匹配
        $this->assertTrue(call_user_func($isHostMatch, 'http://www.example.com/test', 'http://example.com'));
        $this->assertTrue(call_user_func($isHostMatch, 'http://example.com/test', 'http://www.example.com'));
        
        // 相同域名应该匹配
        $this->assertTrue(call_user_func($isHostMatch, 'http://example.com/test', 'http://example.com'));
        
        // 不同协议不应该匹配
        $this->assertFalse(call_user_func($isHostMatch, 'http://example.com/test', 'https://example.com'));
        
        // 不同端口不应该匹配
        $this->assertFalse(call_user_func($isHostMatch, 'http://example.com:8080/test', 'http://example.com:9981'));
        
        // 子域名不应该匹配
        $this->assertFalse(call_user_func($isHostMatch, 'http://api.example.com/test', 'http://example.com'));
    }
    
    /**
     * 测试场景10：实际生产环境场景 - 端口 9981
     */
    public function testProductionPort9981(): void
    {
        $siteUrl = 'http://example.com:9981';
        $this->setupWebsiteConfig($siteUrl);
        
        // www 未显式配置 → 不匹配。
        $this->simulateServer('www.example.com', '/test', 'http', 9981);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'www 未配置时不得匹配 example.com:9981');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 显式配置两个域名 → 归并到同一站点（用户裁决 2026-12-10）。
     */
    public function testCacheKeyGeneration(): void
    {
        $site = [
            'website_id' => 1,
            'name' => '测试网站',
            'code' => 'test',
            'default_currency' => 'CNY',
            'default_language' => 'zh_Hans_CN',
            'default_timezone' => 'Asia/Shanghai',
        ];
        $this->setupWebsiteConfigs([
            'http://example.com' => $site + ['url' => 'http://example.com'],
            'http://www.example.com' => $site + ['url' => 'http://www.example.com'],
        ]);

        $this->simulateServer('www.example.com', '/test');
        $www = Url::parser();

        Url::$parserCache = [];
        Url::$parserUrlCache = [];
        Url::$splitUrlCache = [];
        Url::$parserServer = [];

        $this->simulateServer('example.com', '/test');
        $plain = Url::parser();

        $this->assertArrayHasKey('website', $www, '显式配置的 www 域名应匹配');
        $this->assertArrayHasKey('website', $plain, '显式配置的非 www 域名应匹配');
        $this->assertSame('test', $www['server']['WELINE_WEBSITE_CODE'] ?? '');
        $this->assertSame(
            $plain['server']['WELINE_WEBSITE_CODE'] ?? '',
            $www['server']['WELINE_WEBSITE_CODE'] ?? '',
            '两个显式配置的域名应该归并到同一站点'
        );
    }
    
    /**
     * 测试场景11：真实域名测试 - example.com
     * 测试 hosts 文件中配置的 example.com 域名
     */
    public function testRealDomainExampleCom(): void
    {
        // 9981 属 9xxx Worker 监听口段，不能当公开站点口；用普通公开口验域名匹配。
        $siteUrl = 'http://example.com:8080';
        $this->setupWebsiteConfig($siteUrl);
        
        // 声明 Worker 监听口与站点公开口不同，端口才不会被当监听口剥掉。
        $_SERVER['WLS_PORT'] = '9555';
        // 模拟访问 example.com:8080
        $this->simulateServer('example.com', '/test', 'http', 8080);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayHasKey('website', $result, '应该能够匹配到网站配置');
        
        // 验证网站 URL 匹配
        $websiteUrl = $result['website_url'] ?? '';
        $this->assertEquals($siteUrl, $websiteUrl, '网站 URL 应该匹配配置的 URL');
        
        // 验证 REQUEST_URI 不包含域名
        $requestUri = $result['server']['REQUEST_URI'] ?? '';
        $this->assertStringNotContainsString('example.com', $requestUri, 'REQUEST_URI 不应该包含域名');
    }
    
    /**
     * 测试场景12：真实域名测试 - test.example.com
     * 测试 hosts 文件中配置的 test.example.com 域名
     */
    public function testRealDomainTestExampleCom(): void
    {
        // 9981 属 9xxx Worker 监听口段，不能当公开站点口。
        $siteUrl = 'http://test.example.com:8080';
        $this->setupWebsiteConfig($siteUrl);
        
        $_SERVER['WLS_PORT'] = '9555';
        // 模拟访问 test.example.com:8080
        $this->simulateServer('test.example.com', '/test', 'http', 8080);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayHasKey('website', $result, '应该能够匹配到网站配置');
        
        // 验证网站 URL 匹配
        $websiteUrl = $result['website_url'] ?? '';
        $this->assertEquals($siteUrl, $websiteUrl, '网站 URL 应该匹配配置的 URL');
        
        // 验证 REQUEST_URI 不包含域名
        $requestUri = $result['server']['REQUEST_URI'] ?? '';
        $this->assertStringNotContainsString('test.example.com', $requestUri, 'REQUEST_URI 不应该包含域名');
    }
    
    /**
     * 测试场景13：真实域名测试 - www.test.example.com
     * 测试 hosts 文件中配置的 www.test.example.com 域名
     */
    public function testRealDomainWwwTestExampleCom(): void
    {
        $siteUrl = 'http://test.example.com:9981';
        $this->setupWebsiteConfig($siteUrl);
        
        // www.test.example.com 未显式配置 → 不匹配 test.example.com。
        $this->simulateServer('www.test.example.com', '/test', 'http', 9981);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'www.test.example.com 未配置时不得匹配 test.example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }
    
    /**
     * 测试场景14：真实域名测试 - test.example.com 配置，访问 www.test.example.com
     * 这是生产环境常见的问题场景
     */
    public function testRealDomainWwwAccessWhenSiteConfiguredAsNonWww(): void
    {
        $siteUrl = 'http://test.example.com:9981';
        $this->setupWebsiteConfig($siteUrl);
        
        // www.test.example.com 未显式配置 → 不匹配。
        $this->simulateServer('www.test.example.com', '/test', 'http', 9981);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'www.test.example.com 未配置时不得匹配 test.example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }
    
    /**
     * 测试场景15：真实域名测试 - www.test.example.com 配置，访问 test.example.com
     */
    public function testRealDomainNonWwwAccessWhenSiteConfiguredAsWww(): void
    {
        $siteUrl = 'http://www.test.example.com:9981';
        $this->setupWebsiteConfig($siteUrl);
        
        // test.example.com 未显式配置 → 不匹配 www.test.example.com。
        $this->simulateServer('test.example.com', '/test', 'http', 9981);
        
        $result = Url::parser();
        
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('website', $result, 'test.example.com 未配置时不得匹配 www.test.example.com');
        $this->assertSame('', $result['server']['WELINE_WEBSITE_CODE'] ?? '', '未匹配不得绑定站点');
    }

    /**
     * 测试场景16：模板测试页面在多个域名下的访问
     */
    public function testTemplateTestPagePreviewRoutes(): void
    {
        // 9981 属 9xxx Worker 监听口段：公开站点口用普通端口，并显式声明 Worker 监听口。
        $port = 8080;
        $_SERVER['WLS_PORT'] = '9555';
        $this->setupWebsiteConfigs([
            'http://127.0.0.1:' . $port => [
                'website_id' => 1,
                'name' => '本地站点',
                'code' => 'local',
                'url' => 'http://127.0.0.1:' . $port,
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://example.com:' . $port => [
                'website_id' => 2,
                'name' => '示例站点',
                'code' => 'example',
                'url' => 'http://example.com:' . $port,
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://test.example.com:' . $port => [
                'website_id' => 3,
                'name' => '测试站点',
                'code' => 'test',
                'url' => 'http://test.example.com:' . $port,
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://www.test.example.com:' . $port => [
                'website_id' => 4,
                'name' => '测试站点 WWW',
                'code' => 'test_www',
                'url' => 'http://www.test.example.com:' . $port,
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
        ]);

        $testCases = [
            [
                'host' => '127.0.0.1',
                'expectedUrl' => 'http://127.0.0.1:' . $port,
                'expectedCode' => 'local',
            ],
            [
                'host' => 'example.com',
                'expectedUrl' => 'http://example.com:' . $port,
                'expectedCode' => 'example',
            ],
            [
                'host' => 'test.example.com',
                'expectedUrl' => 'http://test.example.com:' . $port,
                'expectedCode' => 'test',
            ],
            [
                'host' => 'www.test.example.com',
                'expectedUrl' => 'http://www.test.example.com:' . $port,
                'expectedCode' => 'test_www',
            ],
        ];

        foreach ($testCases as $case) {
            Url::$parserMatchs = [];
            Url::$parserCache = [];
            Url::$parserUrlCache = [];
            Url::$splitUrlCache = [];
            Url::$parserServer = [];

            $this->simulateServer($case['host'], '/template-test-page?preview=1', 'http', $port);
            $result = Url::parser();

            $this->assertIsArray($result, sprintf('域名 %s 的解析结果应该是数组', $case['host']));
            $this->assertArrayHasKey('website', $result, sprintf('域名 %s 应该能够匹配到网站配置', $case['host']));
            $this->assertEquals(
                $case['expectedUrl'],
                $result['website_url'] ?? '',
                sprintf('域名 %s 的 website_url 应该匹配到配置值', $case['host'])
            );
            $this->assertEquals(
                $case['expectedCode'],
                $result['server']['WELINE_WEBSITE_CODE'] ?? '',
                sprintf('域名 %s 的站点代码应该正确设置', $case['host'])
            );
            $this->assertEquals(
                '/template-test-page',
                $result['server']['REQUEST_URI'] ?? '',
                sprintf('域名 %s 的 REQUEST_URI 应该收敛为纯路由 path', $case['host'])
            );
            $this->assertEquals(
                '/template-test-page?preview=1',
                $result['server']['ORIGIN_REQUEST_URI'] ?? '',
                sprintf('域名 %s 的 ORIGIN_REQUEST_URI 保留访客原始 path+query', $case['host'])
            );
            $this->assertEquals(
                'template-test-page',
                $result['uri'] ?? '',
                sprintf('域名 %s 的 URI 应该是去掉查询串后的纯路由', $case['host'])
            );
        }
    }

    /**
     * 同 host 下 path 挂载站优先于整域站：先剥挂载路径，再走站内路由。
     */
    public function testPathMountedSiteWinsOverBareHostAndStripsMountPath(): void
    {
        Url::resetWebsiteParserSites();
        $this->setupWebsiteConfigs([
            'http://example.com' => [
                'website_id' => 10,
                'name' => '整域站',
                'code' => 'root_site',
                'url' => 'http://example.com',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://example.com/aisite_accept_ok' => [
                'website_id' => 20,
                'name' => '挂载站',
                'code' => 'mount_site',
                'url' => 'http://example.com/aisite_accept_ok',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
        ]);

        $this->simulateServer('example.com', '/aisite_accept_ok/about');
        $this->enterParserRequestContext();
        try {
            $result = Url::parser();

            $this->assertIsArray($result);
            $this->assertEquals(20, (int)($result['server']['WELINE_WEBSITE_ID'] ?? 0));
            $this->assertEquals('mount_site', $result['server']['WELINE_WEBSITE_CODE'] ?? '');
            $this->assertEquals('http://example.com/aisite_accept_ok', $result['website_url'] ?? '');
            $this->assertStringContainsString('about', (string)($result['server']['REQUEST_URI'] ?? ''));
            $this->assertStringNotContainsString('aisite_accept_ok', (string)($result['server']['REQUEST_URI'] ?? ''));
        } finally {
            $this->leaveParserRequestContext();
        }
    }

    /**
     * 即使 parserSites 以短 URL（整域）先插入，深层挂载路径也必须选最长 mount。
     * 覆盖 WLS Fiber 并发下“增量表只含整域站”时的错误首个命中。
     */
    public function testLongestMountWinsEvenWhenRootSiteInsertedFirst(): void
    {
        Url::resetWebsiteParserSites();
        // Intentionally publish root before mount (insertion order ≠ path length).
        Url::resetWebsiteParserSites();
        $ref = new \ReflectionProperty(Url::class, 'parserSites');
        $ref->setAccessible(true);
        $ref->setValue(null, [
            'http://example.com' => [
                'website_id' => 10,
                'name' => '整域站',
                'code' => 'root_site',
                'url' => 'http://example.com',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://example.com/aisite_accept_ok' => [
                'website_id' => 20,
                'name' => '挂载站',
                'code' => 'mount_site',
                'url' => 'http://example.com/aisite_accept_ok',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
        ]);

        foreach (['/aisite_accept_ok/about', '/aisite_accept_ok/contact', '/aisite_accept_ok/'] as $path) {
            $this->simulateServer('example.com', $path);
            $this->enterParserRequestContext();
            try {
                $result = Url::parser();
                $this->assertIsArray($result, $path);
                $this->assertEquals(20, (int)($result['server']['WELINE_WEBSITE_ID'] ?? 0), $path);
                $this->assertEquals('mount_site', $result['server']['WELINE_WEBSITE_CODE'] ?? '', $path);
                $this->assertEquals('http://example.com/aisite_accept_ok', $result['website_url'] ?? '', $path);
            } finally {
                $this->leaveParserRequestContext();
            }
        }
    }

    /**
     * 同 host 下 path 挂载站：先剥挂载，再解析站内 locale/页面段。
     * 正确：/aisite_accept_ok/en_US/about → mount 站 + lang=en_US + uri=about
     * 错误顺序 /en_US/aisite_accept_ok/about 不得命中挂载站。
     */
    public function testPathMountedSiteParsesLocaleOnlyAfterMount(): void
    {
        Url::resetWebsiteParserSites();
        $this->setupWebsiteConfigs([
            'http://example.com' => [
                'website_id' => 10,
                'name' => '整域站',
                'code' => 'root_site',
                'url' => 'http://example.com',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://example.com/aisite_accept_ok' => [
                'website_id' => 20,
                'name' => '挂载站',
                'code' => 'mount_site',
                'url' => 'http://example.com/aisite_accept_ok',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
        ]);

        $this->simulateServer('example.com', '/aisite_accept_ok/en_US/about');
        // Real site data declares its languages; preload uses the injected site
        // catalogue + known i18n codes, so /en_US/ is detectable after mount.
        Url::preloadWorkerRoutingMetadata();
        $this->enterParserRequestContext();
        try {
            $result = Url::parser();

            $this->assertIsArray($result);
            $this->assertEquals(20, (int)($result['server']['WELINE_WEBSITE_ID'] ?? 0));
            $this->assertEquals('http://example.com/aisite_accept_ok', $result['website_url'] ?? '');
            $this->assertSame('en_US', (string)($result['server']['WELINE_USER_LANG'] ?? $result['language'] ?? ''));
            $this->assertStringContainsString('about', (string)($result['server']['REQUEST_URI'] ?? ''));
            $this->assertStringNotContainsString('aisite_accept_ok', (string)($result['server']['REQUEST_URI'] ?? ''));
            $this->assertStringNotContainsString('en_US', (string)($result['server']['REQUEST_URI'] ?? ''));
        } finally {
            $this->leaveParserRequestContext();
        }

        $this->simulateServer('example.com', '/en_US/aisite_accept_ok/about');
        $this->enterParserRequestContext();
        try {
            $result = Url::parser();
            $this->assertIsArray($result);
            // locale 在 mount 前：不能当成挂载站命中
            $this->assertNotEquals(20, (int)($result['server']['WELINE_WEBSITE_ID'] ?? 0));
        } finally {
            $this->leaveParserRequestContext();
        }
    }

    /**
     * /shop 不匹配 /shopper（路径段边界）。
     */
    public function testWebsiteBaseUrlRequiresPathSegmentBoundary(): void
    {
        Url::resetWebsiteParserSites();
        $this->setupWebsiteConfigs([
            'http://example.com/shop' => [
                'website_id' => 30,
                'name' => 'Shop',
                'code' => 'shop',
                'url' => 'http://example.com/shop',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
            'http://example.com' => [
                'website_id' => 31,
                'name' => 'Root',
                'code' => 'root',
                'url' => 'http://example.com',
                'default_currency' => 'CNY',
                'default_language' => 'zh_Hans_CN',
                'default_timezone' => 'Asia/Shanghai',
            ],
        ]);

        $this->simulateServer('example.com', '/shopper');
        $this->enterParserRequestContext();
        try {
            $result = Url::parser();

            $this->assertIsArray($result);
            $this->assertEquals(31, (int)($result['server']['WELINE_WEBSITE_ID'] ?? 0));
            $this->assertEquals('root', $result['server']['WELINE_WEBSITE_CODE'] ?? '');
            $this->assertStringContainsString('shopper', (string)($result['server']['REQUEST_URI'] ?? ''));
        } finally {
            $this->leaveParserRequestContext();
        }
    }
}

