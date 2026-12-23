<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Router;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContext;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Env\WelineEnv;
use Weline\Framework\Http\Response;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Router\FullPageCacheCoordinator;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RequestContext;

/**
 * D-FW-39 契约：写池/读池完整性闸——结构性残缺文档（碎尸）不得入池、不得服务。
 *
 * 缺陷原貌（dfw39-ru-blog-incident-20261207）：ru /blog 某次渲染输出缓冲跨 fiber
 * 漏块，产出无 doctype/html/head/body 开标签、首行 CSP meta、尾死 chrome 注入段的
 * 结构性碎尸。process/shared 池发布闸只有 HtmlCacheAdmission::admit()（title/CSS
 * 检查，无结构校验）——碎尸入池永生 33 分钟；html-disk 的 admitDocument 闸管不到
 * 池路径，且 externalizeSharedPayload 在 disk publish 被拒时 fail-open 回退内联
 * 存储（闸形同虚设）。读侧 admit() 同款无结构校验，碎尸跨 worker 服务。
 *
 * 修复契约：①写池闸——HTML 文档结构残缺（无 <html> 开标签/无 <body> 开标签/无
 * </html> 闭标签）拒绝发布，整池（shared+process L1+formatted+stale）零写入；
 * ②读池闸——读侧命中结构残缺 payload 拒绝服务+就worker删除自医（后续请求 MISS
 * 重渲健康内容）；③完整小文档（既有夹具形态 <html><body>…</body></html>）照常
 * 发布——池闸不加长度地板（长度地板是 html-disk admitDocument 的既有专属语义，
 * 碎尸是 96KB 大体积切片，长度闸对本族缺陷无用）。
 */
final class FpcDocumentIntegrityGateTest extends TestCase
{
    private array $originalIsolatedServices = [];
    private array $originalServer;
    private mixed $originalAllowedCurrencyCodeMap;

    protected function setUp(): void
    {
        $isolatedServices = [
            \Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class
                => $this->createStub(\Weline\Framework\Http\Security\SecurityHeaderPolicyOverrideProviderInterface::class),
            \Weline\Framework\Event\EventsManager::class
                => $this->createStub(\Weline\Framework\Event\EventsManager::class),
        ];
        foreach ($isolatedServices as $class => $service) {
            $this->originalIsolatedServices[$class] = \Weline\Framework\Manager\ObjectManager::_getInstance($class);
            \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
        }

        $this->originalServer = $_SERVER;
        $_SERVER = [];
        if (Context::hasCurrent()) {
            Context::leave();
        }
        // HeaderCollector 是进程级单例：上游套件（如 FpcDiagLocalVerificationTest）
        // 残留的 Cache-Control: no-store 会让 canPublishResponse 的
        // sharedHeaderCollectorHasNoStore 闸门拒发——全目录联跑时静默污染本测试。
        \Weline\Framework\Http\HeaderCollector::reset();
        WelineEnv::getInstance()->reset();
        Runtime::setMode(Runtime::WLS);
        FullPageCacheCoordinator::clearProcessCache();
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('fpc-integrity-gate-test');
        Context::current()->set('input.server.HTTP_HOST', 'example.test');
        Context::current()->set('input.server.SERVER_PORT', 443);
        Context::current()->set('input.host', 'example.test');
        RequestContext::installScopeIdentity(ScopeIdentity::channel(
            0,
            'default',
            'default',
            'default',
            ScopeIdentity::MODE_NORMAL,
        ));
        RequestContext::setWelineUserLang('zh_Hans_CN');
        RequestContext::setWelineUserCurrency('CNY');
        StorefrontCacheKeyContext::install(new StorefrontCacheKeyContext(
            RequestContext::scopeIdentity(),
            'zh_Hans_CN',
            'CNY',
            str_repeat('b', 64),
            str_repeat('b', 64),
            true,
        ));
        WelineEnv::set('full_request_uri', 'https://example.test/', 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', 'https://example.test/', 'unit-test');
        WelineEnv::set('request.uri', '/', 'unit-test');
        WelineEnv::set('request.method', 'GET', 'unit-test');
        WelineEnv::set('is_backend', false, 'unit-test');
        WelineEnv::set('is_static_file', false, 'unit-test');
        WelineEnv::set('response.from_cache', false, 'unit-test');
        $currencyMap = new \ReflectionProperty(\Weline\Framework\App\State::class, 'allowedCurrencyCodeMapsByScope');
        $this->originalAllowedCurrencyCodeMap = $currencyMap->getValue();
        $scope = (new \ReflectionMethod(\Weline\Framework\App\State::class, 'currentWebsiteScopeKey'))->invoke(null);
        $currencyMap->setValue(null, [$scope => ['CNY' => true, 'USD' => true]]);
    }

    protected function tearDown(): void
    {
        \Weline\Framework\Http\CookieScope::setPolicyResolverOverride(null);
        foreach ($this->originalIsolatedServices as $class => $service) {
            if ($service !== null) {
                \Weline\Framework\Manager\ObjectManager::setInstance($class, $service);
            } else {
                \Weline\Framework\Manager\ObjectManager::removeInstance($class);
            }
        }

        (new \ReflectionProperty(\Weline\Framework\App\State::class, 'allowedCurrencyCodeMapsByScope'))
            ->setValue(null, $this->originalAllowedCurrencyCodeMap);
        WelineEnv::getInstance()->reset();
        FullPageCacheCoordinator::clearProcessCache();
        \Weline\Framework\Runtime\FiberOutputBuffer::uninstall();
        Runtime::resetModeCache();
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        $_SERVER = $this->originalServer;
    }

    /**
     * 核心验收①（写池闸）：ru /blog 碎尸原貌——首行 CSP meta、无 <html>/<body> 开标签、
     * 尾死 chrome 注入段无 </html>——必须拒绝发布，shared+process L1 双池零写入。
     */
    public function testPublishRefusesHeadlessCorpseDocument(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $this->setCurrentFpcUri('https://example.test/ru_RU/blog', '/ru_RU/blog');

        $corpse = '<meta http-equiv="Content-Security-Policy" content="default-src \'self\'" data-weline-csp="1">' . "\n"
            . str_repeat('<div class="article-card">corpse slice</div>', 200)
            . '<script data-weline-inject="fpc-dev-auto-pierce">var x=1;</script>';
        // 碎尸指纹：无开标签无闭标签，大体积中段切片。
        self::assertStringNotContainsString('<html', $corpse);
        self::assertStringNotContainsString('</html>', $corpse);

        $response = Response::html($corpse, 200)->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, 'https://example.test/ru_RU/blog', ['id' => 'blog'], ['module' => 'Test_Module'], [], 'GET');

        self::assertNull(
            $coordinator->getCachedResponse('GET'),
            '碎尸必须不入池——任何层命中即写池闸失效'
        );
        self::assertSame([], $this->poolStore($pool), 'shared 池必须零写入');
    }

    /**
     * 核心验收②（头盗形态）：fiber 缓冲漏块盗走文档头——尾部幸存含 </body></html>
     * 闭标签但无 <html>/<body> 开标签。只查闭标签的闸会漏放此形态，开标签是
     * 必备判别维度。
     */
    public function testPublishRefusesTailOnlyDocumentWithClosers(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $this->setCurrentFpcUri('https://example.test/ru_RU/blog', '/ru_RU/blog');

        $tailOnly = str_repeat('<div class="article-card">tail slice</div>', 100)
            . '<footer>footer</footer></body></html>';

        $response = Response::html($tailOnly, 200)->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, 'https://example.test/ru_RU/blog', ['id' => 'blog'], ['module' => 'Test_Module'], [], 'GET');

        self::assertNull(
            $coordinator->getCachedResponse('GET'),
            '头盗形态（有闭标签无开标签）必须同规拒绝——只查闭标签的闸对此形态失明'
        );
    }

    /**
     * 契约保护：完整小文档（既有夹具形态）照常发布——池闸不设长度地板，
     * 既有 FullPageCacheCoordinatorTest 的发布夹具行为零变化。
     */
    public function testCompleteSmallDocumentPublishesNormally(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $this->setCurrentFpcUri('https://example.test/', '/');

        $response = Response::html('<html><body>fresh</body></html>', 200)
            ->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, 'https://example.test/', ['id' => 'home'], ['module' => 'Test_Module'], [], 'GET');

        $hit = $coordinator->getCachedResponse('GET');
        self::assertInstanceOf(Response::class, $hit, '完整小文档必须照常入池——长度地板不属于池闸');
        self::assertStringContainsString('<html><body>fresh<!--data-weline-global-region:body_end-->', $hit->getBody());
    }

    /**
     * 核心验收③（读池闸+自医）：shared 池既有碎尸 payload（修复前入池的存量毒）——
     * 读侧命中必须拒绝服务+就worker删除，后续 publish 健康内容后正常命中。
     * 这是免 CLI/免 worker 换代的自愈链：首个读者触发清除+重渲。
     */
    public function testHitServingRejectsCorruptPayloadAndSelfHeals(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $this->setCurrentFpcUri('https://example.test/ru_RU/blog', '/ru_RU/blog');

        $corpse = '<meta http-equiv="Content-Security-Policy" content="x" data-weline-csp="1">'
            . str_repeat('<div>corpse</div>', 200)
            . '<script>var x=1;</script>';
        $cacheKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
        $variantMethod->setAccessible(true);
        $pool->set($cacheKey, [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => $corpse,
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [],
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            'variant' => $variantMethod->invoke($coordinator),
        ], 0);

        self::assertNull(
            $coordinator->getCachedResponse('GET'),
            '读侧命中碎尸必须拒绝服务——服务即碎尸跨 worker 续命'
        );
        self::assertNull(
            $pool->get($cacheKey),
            '拒绝必须连带删除 shared 毒payload——不删则下个 worker 继续中招'
        );

        // 自医闭环：健康重渲发布后正常命中。
        $response = Response::html('<html><body>healed</body></html>', 200)
            ->setHeader('Cache-Control', 'public, max-age=30');
        $coordinator->publishResponse($response, 'https://example.test/ru_RU/blog', ['id' => 'blog'], ['module' => 'Test_Module'], [], 'GET');
        $hit = $coordinator->getCachedResponse('GET');
        self::assertInstanceOf(Response::class, $hit);
        self::assertStringContainsString('healed', $hit->getBody());
    }

    /**
     * process L1 驻留碎尸（ worker 内存层）同规拒绝+删除——L1 先于 shared 命中，
     * 是 33 分钟碎尸续命的直接服务层。
     */
    public function testProcessL1ResidentCorpseRejectedAndDeleted(): void
    {
        $pool = new InMemoryCachePool();
        $coordinator = $this->coordinator($pool);
        $this->setCurrentFpcUri('https://example.test/ru_RU/blog', '/ru_RU/blog');

        $corpse = '<meta http-equiv="Content-Security-Policy" content="x" data-weline-csp="1">'
            . str_repeat('<div>corpse</div>', 200);
        $cacheKey = $this->buildCurrentUnifiedFpcCacheKey($coordinator, 'GET');
        $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
        $variantMethod->setAccessible(true);
        $setProcess = new \ReflectionMethod($coordinator, 'setProcessCachedPayload');
        $setProcess->setAccessible(true);
        $setProcess->invoke($coordinator, $cacheKey, [
            KeyBuilder::UNIFIED_CACHE_FPC_KEY => $corpse,
            KeyBuilder::UNIFIED_CACHE_HEADERS_KEY => [],
            KeyBuilder::UNIFIED_CACHE_STATUS_KEY => 200,
            'variant' => $variantMethod->invoke($coordinator),
        ]);

        self::assertNull(
            $coordinator->getCachedResponse('GET'),
            'L1 驻留碎尸必须拒绝服务'
        );
        $getProcess = new \ReflectionMethod($coordinator, 'getProcessCachedPayload');
        $getProcess->setAccessible(true);
        self::assertNull(
            $getProcess->invoke($coordinator, $cacheKey),
            'L1 毒 payload 必须连带删除——不删则本 worker 每请求续服'
        );
    }

    /** @return array<string,mixed> */
    private function poolStore(InMemoryCachePool $pool): array
    {
        $property = new \ReflectionProperty($pool, 'store');
        $property->setAccessible(true);
        return (array)$property->getValue($pool);
    }

    private function coordinator(\Weline\Framework\Cache\Contract\CachePoolInterface $pool): FullPageCacheCoordinator
    {
        $authority = new class implements NamespaceGenerationInterface {
            public function fingerprint(array $namespaces): string
            {
                return str_repeat('b', 64);
            }

            public function bump(string $namespace): array
            {
                return [];
            }

            public function bumpMany(array $namespaces): array
            {
                return [];
            }
        };
        return new FullPageCacheCoordinator(
            cachePool: $pool,
            storefrontCacheKeyContextResolver: new StorefrontCacheKeyContextResolver($authority, new NamespacePath()),
        );
    }

    private function buildCurrentUnifiedFpcCacheKey(FullPageCacheCoordinator $coordinator, string $method): string
    {
        $variantMethod = new \ReflectionMethod($coordinator, 'buildCurrentFpcVariant');
        $variantMethod->setAccessible(true);
        $variant = $variantMethod->invoke($coordinator);
        self::assertIsArray($variant);

        $keyMethod = new \ReflectionMethod($coordinator, 'buildUnifiedFpcCacheKey');
        $keyMethod->setAccessible(true);

        return (string)$keyMethod->invoke($coordinator, 'https://example.test/ru_RU/blog', $method, $variant);
    }

    private function setCurrentFpcUri(string $fullUri, string $requestUri): void
    {
        WelineEnv::set('full_request_uri', $fullUri, 'unit-test');
        WelineEnv::setServer('WELINE_FULL_REQUEST_URI', $fullUri, 'unit-test');
        WelineEnv::set('request.uri', $requestUri, 'unit-test');
        Context::current()?->set('input.server.REQUEST_URI', $requestUri);
    }
}

/** 与 FullPageCacheCoordinatorTest 同源的内存池（该夹具在对方文件内不可 autoload，本文件自带）。 */
final class InMemoryCachePool implements \Weline\Framework\Cache\Contract\CachePoolInterface
{
    public int $getCalls = 0;
    /** @var array<string, mixed> */
    private array $store = [];

    public function __construct(private readonly ?object $adapter = null)
    {
    }

    public function get(string $key): mixed
    {
        ++$this->getCalls;
        return $this->store[$key] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->store[$key] = $value;
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->store = [];
        return true;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->store);
    }

    public function getIdentity(): string
    {
        return 'router';
    }

    public function getTip(): string
    {
        return 'unit-test';
    }

    public function isPermanent(): bool
    {
        return false;
    }

    public function getMultiple(array $keys): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    public function setMultiple(array $values, int $ttl = 0): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string)$key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function getStats(): array
    {
        return [
            'identity' => 'router',
            'hits' => 0,
            'misses' => 0,
            'hit_ratio' => 0.0,
            'permanent' => false,
        ];
    }

    public function getAdapter(): ?object
    {
        return $this->adapter;
    }

    public function getCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): mixed {
        return $this->get($key);
    }

    public function setCustom(
        string $key,
        mixed $value,
        int $ttl = 0,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->set($key, $value, $ttl);
    }

    public function deleteCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->delete($key);
    }

    public function hasCustom(
        string $key,
        bool $website = false,
        bool $lang = false,
        bool $currency = false
    ): bool {
        return $this->has($key);
    }
}
