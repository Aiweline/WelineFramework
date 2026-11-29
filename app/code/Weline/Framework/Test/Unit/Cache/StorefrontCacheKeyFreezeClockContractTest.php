<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Cache\Contract\NamespaceGenerationInterface;
use Weline\Framework\Cache\Namespace\NamespacePath;
use Weline\Framework\Cache\StorefrontCacheKeyContextResolver;
use Weline\Framework\Context;
use Weline\Framework\Deploy\ThemeRuntimeState;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\Runtime\Runtime;
use Weline\Framework\Runtime\ScopeIdentity;

/**
 * D-FW-22 冻结代际时钟契约：进程级 freeze entry 必须随权威时钟推进失效。
 *
 * 生产实证（2026-11-29 team-lead 6 并发探针 3×build_lock 同叶）：
 * processFreezeCache 此前无任何失效通道（生产 grep clearProcessCache 零调用方），
 * worker 终身以冻结时刻代际拼凑全部 FPC/锁键。跨 worker 冻结于不同代际时点 →
 * 同一 (URI×locale×currency) 键分叉 → flock 同叶并发多 holder + publish/读键
 * split-brain 重复重建。worker 回收周期错相叠加翻译批代际搅动 = 慢性分叉常态。
 *
 * 本测试钉死时钟验证行为本身——命中重算（代际推进必重冻）、稳定共享（时钟不动
 * 零重算）、不可证不共享（时钟读不到/未播种的 entry 永不进进程缓存）。
 * 一旦有人把时钟比对删回「进程终身信任」形态，慢性分叉复发且无任何测试报警。
 */
final class StorefrontCacheKeyFreezeClockContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ThemeRuntimeState::set(new \Weline\Theme\Service\ThemeUpdate\ThemeRuntimeState());
        StorefrontCacheKeyContextResolver::clearProcessCache();
    }

    protected function tearDown(): void
    {
        StorefrontCacheKeyContextResolver::clearProcessCache();
        ThemeRuntimeState::set(null);
        RequestContext::cleanup();
        if (Context::hasCurrent()) {
            Context::leave();
        }
        Runtime::resetModeCache();
    }

    public function testEntrySharedAcrossRequestsWhileClockStable(): void
    {
        $authority = new FreezeClockTestAuthority();
        $authority->clock = 100;
        $resolver = new StorefrontCacheKeyContextResolver($authority, new NamespacePath());

        $this->enterScope('shop_a', 'retail', 'web');
        $first = $resolver->freezeCurrent();
        self::assertSame(1, $authority->fingerprintCalls);

        $this->enterScope('shop_a', 'retail', 'web');
        $second = $resolver->freezeCurrent();

        self::assertSame($first, $second, '时钟不动时 entry 必须进程共享');
        self::assertSame(1, $authority->fingerprintCalls, '命中不得重新解析命名空间指纹');
    }

    public function testClockAdvanceDiscardsEntryAndRefreezes(): void
    {
        $authority = new FreezeClockTestAuthority();
        $authority->clock = 100;
        $resolver = new StorefrontCacheKeyContextResolver($authority, new NamespacePath());

        $this->enterScope('shop_a', 'retail', 'web');
        $first = $resolver->freezeCurrent();

        // 无关命名空间的代际推进也必须触发重冻——时钟是全局权威，命中侧无从
        // 判定推进是否落在本向量内，保守失效是唯一安全方向（慢性分叉的反面）。
        $authority->clock = 101;
        $this->enterScope('shop_a', 'retail', 'web');
        $second = $resolver->freezeCurrent();

        self::assertNotSame($first, $second, '时钟推进后必须重冻，不得沿用冻结时刻 entry');
        self::assertSame(2, $authority->fingerprintCalls, '重冻必须重新解析指纹');

        // 重冻后的 entry 携带新时钟：时钟不再推进则恢复共享。
        $this->enterScope('shop_a', 'retail', 'web');
        $third = $resolver->freezeCurrent();
        self::assertSame($second, $third);
        self::assertSame(2, $authority->fingerprintCalls);
    }

    public function testUnprovenClockEntriesAreNeverShared(): void
    {
        // 时钟未播种（新 worker 首请求，process authority_clock=0）的 entry
        // 不得进程共享——0 时钟 entry 第一次命中即漂移重冻是纯损耗，
        // 且无从区分「时钟真为 0」与「时钟不可证」。
        $authority = new FreezeClockTestAuthority();
        $authority->clock = 0;
        $resolver = new StorefrontCacheKeyContextResolver($authority, new NamespacePath());

        $this->enterScope('shop_a', 'retail', 'web');
        $first = $resolver->freezeCurrent();
        self::assertTrue($first->cacheable);

        $this->enterScope('shop_a', 'retail', 'web');
        $second = $resolver->freezeCurrent();
        self::assertNotSame($first, $second, '0 时钟 entry 不得进程共享');
        self::assertSame(2, $authority->fingerprintCalls);

        // 时钟播种后（模拟指纹解析或其他代际活动把时钟带进 processSnapshot）：
        // 第三次冻结播种时钟即可共享，第四次命中零重算。
        $authority->clock = 7;
        $this->enterScope('shop_a', 'retail', 'web');
        $third = $resolver->freezeCurrent();
        self::assertSame(3, $authority->fingerprintCalls);
        $this->enterScope('shop_a', 'retail', 'web');
        $fourth = $resolver->freezeCurrent();
        self::assertSame($third, $fourth);
        self::assertSame(3, $authority->fingerprintCalls);
    }

    public function testNullClockProbeEntriesAreNeverShared(): void
    {
        // generations 实现不暴露 processSnapshot（非数据库仓库）时：
        // 时钟不可证的 entry 永远不进进程缓存，请求态行为完全不受影响。
        $authority = new FreezeClockBareAuthority();
        $resolver = new StorefrontCacheKeyContextResolver($authority, new NamespacePath());

        $this->enterScope('shop_a', 'retail', 'web');
        $first = $resolver->freezeCurrent();
        self::assertTrue($first->cacheable);

        $this->enterScope('shop_a', 'retail', 'web');
        $second = $resolver->freezeCurrent();
        self::assertNotSame($first, $second, 'null 时钟 entry 不得进程共享');
        self::assertSame(2, $authority->fingerprintCalls);
        self::assertSame(
            $first->namespaceFingerprint,
            $second->namespaceFingerprint,
            '不共享只影响复用，不改变指纹语义'
        );
    }

    public function testStoreShapeCarriesFreezeClock(): void
    {
        // 钉死 entry 形态：进程缓存 value 必须携带冻结时刻时钟。回归成裸 ctx
        // 存储 = 命中侧 clock 读取恒为 0 → 全部 entry 判不可证 → 进程缓存静默
        // 死亡（行为等价于修复前「无共享」，但更糟：仍占内存且无任何报警）。
        $source = (string)\file_get_contents(
            (new \ReflectionClass(StorefrontCacheKeyContextResolver::class))->getFileName() ?: ''
        );
        self::assertStringContainsString(
            "'ctx' => \$resolved, 'clock' => \$clockAtFreeze",
            $source,
            'entry 必须携带冻结时刻权威时钟（D-FW-22 失效通道的唯一依据）'
        );
        // 命中侧必须真的比对进程活时钟而非无条件信任。
        self::assertStringContainsString('authorityClockProbe', $source);
        self::assertStringContainsString('$liveClock !== null', $source);
        self::assertStringContainsString('$liveClock === $sharedClock', $source, '命中必须时钟比对——删除比对即回到 worker 终身信任（慢性分叉复发）');
    }

    private function enterScope(string $website, string $store, string $channel): void
    {
        if (Context::hasCurrent()) {
            RequestContext::cleanup();
            Context::leave();
        }
        Context::enter(new Context(['meta' => ['type' => 'request', 'mode' => 'wls']]));
        RequestContext::setId('freeze-clock-' . bin2hex(random_bytes(4)));
        Context::current()->set('input.server.WELINE_AREA', 'frontend');
        Context::current()->set('input.server.WELINE_FULL_REQUEST_URI', 'https://example.test/catalog');
        RequestContext::installScopeIdentity(ScopeIdentity::channel(
            7,
            $website,
            $store,
            $channel,
            ScopeIdentity::MODE_NORMAL,
        ));
        RequestContext::setWelineUserLang('en_US');
        RequestContext::setWelineUserCurrency('USD');
    }
}

/**
 * 暴露 processSnapshot 的测试权威：时钟由测试直接控制，模拟
 * afterCommit advance / IPC applyAuthorityChanges 的单调推进。
 */
final class FreezeClockTestAuthority implements NamespaceGenerationInterface
{
    /** @var array<string,int> */
    private array $generations = [];
    public int $clock = 0;
    public int $fingerprintCalls = 0;

    public function fingerprint(array $namespaces): string
    {
        $this->fingerprintCalls++;
        $vector = [];
        foreach ($namespaces as $namespace) {
            $vector[$namespace] = $this->generations[$namespace] ?? 0;
        }
        ksort($vector, SORT_STRING);

        return hash('sha256', json_encode($vector, JSON_UNESCAPED_SLASHES) ?: '');
    }

    public function bumpMany(array $namespaces): array
    {
        $changes = [];
        foreach (array_values(array_unique($namespaces)) as $namespace) {
            $changes[$namespace] = $this->generations[$namespace] = ($this->generations[$namespace] ?? 0) + 1;
        }
        $this->clock++;

        return ['authority_clock' => $this->clock, 'changes' => $changes];
    }

    public function bump(string $namespace): array
    {
        return $this->bumpMany([$namespace]);
    }

    /** @return array{authority_clock:int,generations:array<string,int>} */
    public function processSnapshot(): array
    {
        return ['authority_clock' => $this->clock, 'generations' => $this->generations];
    }
}

/**
 * 不暴露 processSnapshot 的测试权威：时钟恒不可证（null 探针路径）。
 * 形状与生产 NamespaceGenerationInterface 契约一致——method_exists 探针
 * 必须返回 null，entry 永不进程共享。
 */
final class FreezeClockBareAuthority implements NamespaceGenerationInterface
{
    /** @var array<string,int> */
    private array $generations = [];
    public int $fingerprintCalls = 0;

    public function fingerprint(array $namespaces): string
    {
        $this->fingerprintCalls++;
        $vector = [];
        foreach ($namespaces as $namespace) {
            $vector[$namespace] = $this->generations[$namespace] ?? 0;
        }
        ksort($vector, SORT_STRING);

        return hash('sha256', json_encode($vector, JSON_UNESCAPED_SLASHES) ?: '');
    }

    public function bumpMany(array $namespaces): array
    {
        $changes = [];
        foreach (array_values(array_unique($namespaces)) as $namespace) {
            $changes[$namespace] = $this->generations[$namespace] = ($this->generations[$namespace] ?? 0) + 1;
        }

        return ['authority_clock' => array_sum($this->generations), 'changes' => $changes];
    }

    public function bump(string $namespace): array
    {
        return $this->bumpMany([$namespace]);
    }
}
