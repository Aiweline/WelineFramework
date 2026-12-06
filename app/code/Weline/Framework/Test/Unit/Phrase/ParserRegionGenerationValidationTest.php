<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Phrase;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Weline\Framework\App\State;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Phrase\DictionaryLoaderInterface;
use Weline\Framework\Phrase\Parser;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\RuntimeInterface;

/**
 * D-FW-32 验收：区域词典代次验证——republish bump 代次后，persistent worker
 * 内已驻留的区域袋必须在下一请求被逐出重载（生产实证修复前：老 worker 终身
 * 化石，server:reload 是唯一收敛手段）。
 *
 * 模拟 persistent worker：全程同一进程，跨 nextRequest() 不清 Parser static 袋
 * （setUp/tearDown 之外的 clearWorkerCaches 不存在——静态驻留即 worker 驻留）。
 */
final class ParserRegionGenerationValidationTest extends TestCase
{
    private array $instances;
    private mixed $manager;
    private RegionGenerationAuthorityFixture $authority;
    private RegionDictionaryLoaderFixture $loader;

    protected function setUp(): void
    {
        $this->instances = ObjectManager::getInstances();
        $property = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->manager = $property->getValue();
        $property->setValue(null, (new \ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        Parser::clearWorkerCaches();
        $this->authority = new RegionGenerationAuthorityFixture();
        ObjectManager::setInstance(NamespaceGenerationInterface::class, $this->authority);
        $this->loader = new RegionDictionaryLoaderFixture();
        ObjectManager::setInstance(DictionaryLoaderInterface::class, $this->loader);
        $this->nextRequest();
    }

    protected function tearDown(): void
    {
        Parser::clearWorkerCaches();
        RequestContext::cleanup();
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->instances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->manager);
        State::resetRequestPathLocalizationCache();
        Runtime::resetModeCache();
    }

    /**
     * 核心验收（team-lead 口径）：模拟 persistent worker——先译（区域袋驻留+
     * 验证戳冻结）→ bump 代次（republish 等价物）→ 同进程新请求上下文再译，
     * 必须命中新译文。
     */
    public function testRepublishBumpEvictsFossilRegionAndReloadsNewTranslation(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        // 注意：parse() 按引用收参会改写传入变量——源词键必须用 translate() 隔离，
        // 否则第一次调用后变量变译文，后续查找的键已非原文。
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads);

        // republish：袋文件内容换代 + 代次 bump（publisher 先写文件后 bump，此处同序）。
        $this->loader->words = ['Hello' => 'Xin chào v2'];
        $this->authority->version = 2;

        $this->nextRequest();
        self::assertSame(
            'Xin chào v2',
            self::translate('Hello'),
            'bump 后下一请求必须命中新译文——化石语义（返回 v1）即 D-FW-32 复发'
        );
        self::assertSame(2, $this->loader->loads, '化石区必须被逐出并重载恰好一次');
    }

    /** 指纹未变不重载：验证不得引入无 republish 时的多余驱逐。 */
    public function testUnchangedGenerationDoesNotReload(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);

        $this->nextRequest();
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads, '代次未变时驻留区必须复用，不得重载');

        $this->nextRequest();
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);
    }

    /**
     * 请求内一致性契约：验证 memo 是请求级的——请求中途 bump 不在本请求内换词，
     * 下一请求才生效。这锁定「每请求每区验证一次」的设计边界。
     */
    public function testMidRequestBumpAppliesFromNextRequest(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        self::assertSame('Xin chào v1', self::translate('Hello'));

        $this->loader->words = ['Hello' => 'Xin chào v2'];
        $this->authority->version = 2;

        // 同请求内再译：memo 已置位，请求内词典视图保持一致。
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads);

        $this->nextRequest();
        self::assertSame('Xin chào v2', self::translate('Hello'));
    }

    /**
     * 权威不可用降级不炸：fingerprint 解析失败回退常量 'nogeneration'——
     * 允许一次刷新（戳失配）但不得颠簸：连续多请求重复解析不得反复重载。
     */
    public function testUnavailableAuthorityDegradesWithoutThrashAndRecovers(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);

        $this->authority->unavailable = true;
        $this->nextRequest();
        self::assertSame('Xin chào v1', self::translate('Hello'), '权威不可用不得炸翻译');
        $loadsAfterDegradation = $this->loader->loads;
        self::assertLessThanOrEqual(2, $loadsAfterDegradation, '至多一次戳失配刷新');

        // 连续两请求：戳已稳定在 nogeneration，不得每请求重载（颠簸即内存绞肉机）。
        $this->nextRequest();
        self::translate('Hello');
        $this->nextRequest();
        self::translate('Hello');
        self::assertSame(
            $loadsAfterDegradation,
            $this->loader->loads,
            '权威持续不可用期间不得反复驱逐重载'
        );

        // 权威恢复 + 新代次：必须恢复正常失效语义。
        $this->authority->unavailable = false;
        $this->authority->version = 2;
        $this->loader->words = ['Hello' => 'Xin chào v2'];
        $this->nextRequest();
        self::assertSame('Xin chào v2', self::translate('Hello'), '权威恢复后 bump 必须重新生效');
    }

    /**
     * process| 前缀归一化：请求外（boot/CLI 进程级）加载的区，进请求后不得因
     * 指纹来源前缀差异被假失配驱逐。回归守护——否则每个 worker boot 预热区
     * 都在首请求白白重载一次。
     */
    public function testProcessScopedStampDoesNotFalseMismatchInsideRequest(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];

        // 无 RequestContext 的进程级加载（模拟 boot/预热路径）。
        RequestContext::cleanup();
        State::setRequestLanguageOverride('vi_VN');
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads);

        // 进入请求上下文：同一代次，前缀不同——不得重载。
        $this->nextRequest();
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads, 'process| 前缀差异不得造成假失配重载');
    }

    /**
     * 指纹输入必须含叶命名空间 global/i18n/vi_VN——republish bump 在叶上，
     * 只取 content 路径的指纹（generationStamp() 缺陷形态）永远捕捉不到叶 bump。
     * 这是 D-FW-32 正确性的根基断言。
     */
    public function testValidationFingerprintIncludesLocaleLeafNamespaces(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        self::translate('Hello');
        self::assertNotEmpty($this->authority->capturedNamespaces);
        $flat = array_merge(...$this->authority->capturedNamespaces);
        self::assertContains(
            'global/i18n/vi_VN',
            $flat,
            '验证指纹必须覆盖叶命名空间——叶 bump 是 republish 的失效信号载体'
        );
    }

    /**
     * LRU/压扫驱逐后的重载路径回归：驱逐（非代次原因）清了戳，重载后戳重新建立，
     * 代次验证继续生效。
     */
    public function testValidationStillAppliesAfterLruEvictionAndReload(): void
    {
        $this->loader->words = ['Hello' => 'Xin chào v1'];
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);

        Parser::evictRegionsForLocale('vi_VN');

        // 驱逐后同请求重载（代次未变）：戳重建。
        self::assertSame('Xin chào v1', self::translate('Hello'));
        self::assertSame(2, $this->loader->loads);

        $this->loader->words = ['Hello' => 'Xin chào v2'];
        $this->authority->version = 2;
        $this->nextRequest();
        self::assertSame('Xin chào v2', self::translate('Hello'), '驱逐-重载循环后验证必须继续生效');
    }

    private function nextRequest(): void
    {
        RequestContext::init();
        State::setRequestLanguageOverride('vi_VN');
    }

    /** parse() 按引用收参——字面量必须经变量中转。 */
    private function translate(string $words): mixed
    {
        return Parser::parse($words);
    }
}

final class RegionGenerationAuthorityFixture implements NamespaceGenerationInterface
{
    public int $version = 1;
    public bool $unavailable = false;
    /** @var list<list<string>> */
    public array $capturedNamespaces = [];

    public function fingerprint(array $namespaces): string
    {
        $this->capturedNamespaces[] = $namespaces;
        if ($this->unavailable) {
            throw new \RuntimeException('Authority unavailable');
        }

        return 'generation-' . $this->version;
    }

    public function bumpMany(array $namespaces): array
    {
        throw new \LogicException('Read-only fixture');
    }

    public function bump(string $namespace): array
    {
        throw new \LogicException('Read-only fixture');
    }
}

final class RegionDictionaryLoaderFixture implements DictionaryLoaderInterface
{
    /** @var array<string, string> */
    public array $words = [];
    public int $loads = 0;

    public function loadMerged(string $lang, ?string $area = null): array
    {
        ++$this->loads;

        return $this->words;
    }
}
