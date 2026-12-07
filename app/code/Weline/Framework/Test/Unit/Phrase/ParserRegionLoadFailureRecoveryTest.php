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
 * D-FW-36 契约：区域词典重载死态两形态根治。
 *
 * 生产定罪（b3w11-closure-20261207 定罪二+补录实证）：
 * 形态①「空驻留+戳匹配」——loadMerged 异常被吞返回空数组，$regionWords[$region]=[]
 * 照样驻留盖戳（D-FW-32 的代次戳把失败伪装成合法空区），验证再不逐出，
 * 该语种终身英文（连旧译文全灭=死态指纹）；二次 bump 可愈仅因指纹再变。
 * 形态②「regionLoading 闩锁卡死」——Fiber 中毁 finally 不跑，$regionLoading[region]
 * 永真，processWords 短路先于验证，bump 无限次也无效，唯一收敛是 worker 换代；
 * 死亡 worker 持续烘焙毒叶。
 *
 * 修复契约：①失败（异常/非数组返回）不驻留不盖戳，有界退避后可重试，loader 痊愈
 * 即自愈——无需二次 bump；②闩锁带时戳超时自愈，卡死形态不再终身；③合法空区
 * 成功装载照旧驻留盖戳（负缓存语义不破），bump 后重载通道（D-FW-32 已实证）不动。
 */
final class ParserRegionLoadFailureRecoveryTest extends TestCase
{
    private array $instances;
    private mixed $manager;
    private FailureRecoveryAuthorityFixture $authority;
    private FailureRecoveryLoaderFixture $loader;

    protected function setUp(): void
    {
        $this->instances = ObjectManager::getInstances();
        $property = new ReflectionProperty(ObjectManager::class, 'instance');
        $this->manager = $property->getValue();
        $property->setValue(null, (new \ReflectionClass(ObjectManager::class))->newInstanceWithoutConstructor());
        Runtime::setMode(RuntimeInterface::MODE_WLS);
        Parser::clearWorkerCaches();
        $this->authority = new FailureRecoveryAuthorityFixture();
        ObjectManager::setInstance(NamespaceGenerationInterface::class, $this->authority);
        $this->loader = new FailureRecoveryLoaderFixture();
        ObjectManager::setInstance(DictionaryLoaderInterface::class, $this->loader);
        $this->nextRequest('vi_VN');
    }

    protected function tearDown(): void
    {
        Parser::clearWorkerCaches();
        RequestContext::cleanup();
        (new ReflectionProperty(ObjectManager::class, 'instances'))->setValue(null, $this->instances);
        (new ReflectionProperty(ObjectManager::class, 'instance'))->setValue(null, $this->manager);
        State::setRequestLanguageOverride('');
        State::resetRequestPathLocalizationCache();
        Runtime::resetModeCache();
    }

    /**
     * 核心验收①（形态一根治）：加载失败不得驻留空袋、不得盖戳——
     * 修复前此处驻留 []+盖戳=终身死态；修复后失败不驻留。
     */
    public function testLoadFailureDoesNotResideEmptyBag(): void
    {
        $this->loader->failWith = new \RuntimeException('IO storm');
        self::assertSame('Hello', self::translate('Hello'), '失败期 fail-open 返原文');

        $property = new ReflectionProperty(Parser::class, 'regionWords');
        $resident = $property->getValue();
        self::assertArrayNotHasKey(
            'vi_VN|frontend',
            $resident,
            '加载失败不得驻留空袋——驻留即「空驻留+戳匹配」死态复根'
        );
        $stamps = (new ReflectionProperty(Parser::class, 'regionGenerationStamps'))->getValue();
        self::assertArrayNotHasKey(
            'vi_VN|frontend',
            $stamps,
            '加载失败不得盖戳——盖戳会把失败伪装成合法空区'
        );
    }

    /**
     * 核心验收②（可愈性）：失败后 loader 痊愈，有界退避过期即重试成功自愈——
     * 不需要二次 bump、不需要 reload、不需要 worker 换代。
     */
    public function testFailureRecoveryHealsAfterBackoffExpiry(): void
    {
        $this->loader->failWith = new \RuntimeException('IO storm');
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);

        // loader 痊愈（风暴平息）。
        $this->loader->failWith = null;
        $this->loader->words = ['Hello' => 'Xin chào'];

        // 退避窗口内不重试（暴风暴护）。
        self::forceFailureBackoffExpiry();
        $this->nextRequest('vi_VN');
        self::assertSame(
            'Xin chào',
            self::translate('Hello'),
            '痊愈+退避过期必须重试命中译文——仍英文即死态残留'
        );
    }

    /** 退避窗口内不得风暴重试：连续 miss 只计一次加载尝试。 */
    public function testFailureBackoffSuppressesRetryStorm(): void
    {
        $this->loader->failWith = new \RuntimeException('IO storm');
        self::translate('Hello');
        self::translate('World');
        self::translate('Again');
        self::assertSame(1, $this->loader->loads, '退避窗口内的 miss 不得逐词触发重载风暴');

        // 新请求（仍在退避窗口内）同样不重试。
        $this->nextRequest('vi_VN');
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads, '退避窗口跨请求同规生效');
    }

    /**
     * 失败不驻留重试语义不毒化合法空区：成功装载的空袋照旧驻留（负缓存），
     * 同代次跨请求零重载。
     */
    public function testLegitimateEmptyRegionStaysNegativeCached(): void
    {
        $this->loader->words = [];
        self::assertSame('Hello', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads);

        $this->nextRequest('vi_VN');
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads, '合法空区负缓存语义不破——成功空载不得被当失败重试');
    }

    /** 空区 bump 后重载通道（D-FW-32 实证链）不因失败语义引入而断裂。 */
    public function testEmptyRegionStillReloadsAfterGenerationBump(): void
    {
        $this->loader->words = [];
        self::translate('Hello');
        self::assertSame(1, $this->loader->loads);

        $this->loader->words = ['Hello' => 'Xin chào'];
        $this->authority->version = 2;
        $this->nextRequest('vi_VN');
        self::assertSame('Xin chào', self::translate('Hello'), '空区 bump 后必须重载新袋（代次驱逐链不动）');
    }

    /**
     * 核心验收③（形态二根治）：regionLoading 闩锁超时自愈——
     * 模拟 Fiber 中毁（finally 未跑）的卡死闩锁，超时后加载通道必须重新开放，
     * 终身英文不再、bump 不可愈不再。
     */
    public function testStaleRegionLoadingLatchSelfHealsAfterTimeout(): void
    {
        // 模拟卡死闩锁：fiber 中毁，finally 未跑，闩锁永真——但时戳已陈旧。
        $property = new ReflectionProperty(Parser::class, 'regionLoading');
        $loading = $property->getValue();
        $loading['vi_VN|frontend'] = \microtime(true) - 3600; // 一小时前的尸体闩锁
        $property->setValue(null, $loading);

        $this->loader->words = ['Hello' => 'Xin chào'];
        self::assertSame(
            'Xin chào',
            self::translate('Hello'),
            '陈旧闩锁必须超时失效——返原文即「regionLoading 卡死终身死态」复发'
        );
        self::assertSame(1, $this->loader->loads, '闩锁超时后加载通道必须重新开放');
    }

    /** 新鲜闩锁（并发加载进行中）短路语义保留——递归护栏不撤。 */
    public function testFreshRegionLoadingLatchStillShortCircuits(): void
    {
        $property = new ReflectionProperty(Parser::class, 'regionLoading');
        $loading = $property->getValue();
        $loading['vi_VN|frontend'] = \microtime(true); // 正在进行中的加载
        $property->setValue(null, $loading);

        $this->loader->words = ['Hello' => 'Xin chào'];
        self::assertSame('Hello', self::translate('Hello'), '新鲜闩锁必须照旧短路（递归护栏）');
        self::assertSame(0, $this->loader->loads, '新鲜闩锁下不得并发重载');
    }

    /** 失败后退避期命中路径的代次验证不得误逐出（未驻留跳过语义）。 */
    public function testValidationSkipsNonResidentFailedRegion(): void
    {
        $this->loader->failWith = new \RuntimeException('IO storm');
        self::translate('Hello');

        // 代次 bump——失败区未驻留，验证必须跳过（无逐出对象），不得炸。
        $this->authority->version = 2;
        $this->nextRequest('vi_VN');
        self::assertSame('Hello', self::translate('Hello'));
        self::assertSame(1, $this->loader->loads, '退避窗口内即使 bump 也不得风暴重试');
    }

    /** 非数组返回（loader 契约破坏）视同失败：不驻留、可重试。 */
    public function testNonArrayLoaderReturnTreatedAsFailure(): void
    {
        $this->loader->returnNull = true;
        self::assertSame('Hello', self::translate('Hello'));

        $resident = (new ReflectionProperty(Parser::class, 'regionWords'))->getValue();
        self::assertArrayNotHasKey('vi_VN|frontend', $resident, '非数组返回不得驻留');
    }

    private function nextRequest(string $locale): void
    {
        RequestContext::init();
        State::setRequestLanguageOverride($locale);
    }

    /** parse() 按引用收参——字面量必须经变量中转。 */
    private function translate(string $words): mixed
    {
        return Parser::parse($words);
    }

    /**
     * 把失败退避时戳拨到窗口之外（模拟时间流逝）——测试不等真实 10s。
     * 依赖实现细节：失败退避以 microtime 时戳记账在 Parser static 袋。
     */
    private static function forceFailureBackoffExpiry(): void
    {
        try {
            $property = new ReflectionProperty(Parser::class, 'regionLoadFailures');
        } catch (\ReflectionException) {
            // 修复前无此袋——TDD 红态下静默即可，后续断言自然失败。
            return;
        }
        $failures = $property->getValue();
        if (!\is_array($failures)) {
            return;
        }
        foreach ($failures as $region => $timestamp) {
            $failures[$region] = \microtime(true) - 3600;
        }
        $property->setValue(null, $failures);
    }
}

final class FailureRecoveryAuthorityFixture implements NamespaceGenerationInterface
{
    public int $version = 1;

    public function fingerprint(array $namespaces): string
    {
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

final class FailureRecoveryLoaderFixture implements DictionaryLoaderInterface
{
    /** @var array<string, string> */
    public array $words = [];
    public int $loads = 0;
    public ?\Throwable $failWith = null;
    public bool $returnNull = false;

    public function loadMerged(string $lang, ?string $area = null): array
    {
        ++$this->loads;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        if ($this->returnNull) {
            /** @phpstan-ignore-next-line 契约破坏模拟：故意返回非数组 */
            return null;
        }

        return $this->words;
    }
}
