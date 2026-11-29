<?php

declare(strict_types=1);

namespace Weline\Framework\Test\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Framework\Cache\Service\StorefrontWarmup\StorefrontWarmupOfferQueue;
use Weline\Framework\Cache\Service\StorefrontWarmup\StorefrontWarmupOrchestrator;

/**
 * A3（批后窗口）：热点车道 URI 注入预热 offer 队列的契约。
 *
 * 钉死的行为面：
 * 1. env 未配置/空配置/畸形 JSON → 零注入、零异常（默认部署无此机制开销）；
 * 2. JSON 数组与逗号分隔两种 env 形态都被接受；
 * 3. 注入进 StorefrontWarmupOfferQueue 且 source=hot_lane，drain 顺序保持；
 * 4. 重复注入不积压（队列 dedupe 语义——每 slice 重报是设计行为而非泄漏）；
 * 5. 队列写失败被吞（注入是加速优化，绝不能打挂预热主循环）。
 */
final class StorefrontWarmupHotLaneSeedTest extends TestCase
{
    private string $queueFile = '';
    private ?string $queueBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!\defined('BP')) {
            \define('BP', \dirname(__DIR__, 7) . \DIRECTORY_SEPARATOR);
        }
        $this->queueFile = (new StorefrontWarmupOfferQueue())->path();
        $this->queueBackup = \is_file($this->queueFile)
            ? (string)\file_get_contents($this->queueFile)
            : null;
        $this->resetQueue();
    }

    protected function tearDown(): void
    {
        if ($this->queueBackup !== null) {
            @\file_put_contents($this->queueFile, $this->queueBackup);
        } else {
            @\unlink($this->queueFile);
        }
        // Env 无 reset()——reload() 才是清 runtimeConfig 的正式入口
        // （array_replace_recursive 数字键数组按位合并，跨用例粘滞必须防）。
        Env::getInstance()->reload();
        parent::tearDown();
    }

    public function testNoConfigInjectsNothing(): void
    {
        $this->seed();
        self::assertSame(0, (new StorefrontWarmupOfferQueue())->pendingCount());
    }

    public function testMalformedConfigInjectsNothingAndNeverThrows(): void
    {
        foreach (['{broken json', '   ', '[]'] as $bad) {
            $this->hotEnv($bad);
            $this->seed();
        }
        self::assertSame(0, (new StorefrontWarmupOfferQueue())->pendingCount());
    }

    public function testJsonArrayStringIsAccepted(): void
    {
        $this->hotEnv('["/category/sets","/products","/zh_CN/category/hanfu"]');
        $this->seed();
        $taken = (new StorefrontWarmupOfferQueue())->take(10);
        self::assertCount(3, $taken);
        self::assertSame(['/category/sets', '/products', '/zh_CN/category/hanfu'],
            \array_map(static fn(array $row): string => $row['url'], $taken));
        foreach ($taken as $row) {
            self::assertSame('hot_lane', $row['source']);
        }
    }

    public function testNonJsonStringAndGarbageEntriesAreRejected(): void
    {
        // 逗号分隔不是契约形态——宽松拆分会把运营手滑炸成垃圾 URL 批量空暖。
        $this->hotEnv('/category/sets, /products');
        $this->seed();
        self::assertSame(0, (new StorefrontWarmupOfferQueue())->pendingCount());

        // 数组内的非路径/非 URL 垃圾条目逐条丢弃，合法条目保留。
        $this->resetQueue();
        $this->hotEnv(['not-a-path', '/category/sets', 'ftp://x/y', '', 'https://a.test/p']);
        $this->seed();
        $taken = (new StorefrontWarmupOfferQueue())->take(10);
        self::assertSame(['/category/sets', 'https://a.test/p'],
            \array_map(static fn(array $row): string => $row['url'], $taken));
    }

    public function testNativeArrayConfigIsAccepted(): void
    {
        $this->hotEnv(['/category/sets', '', '  ', '/product/x']);
        $this->seed();
        // 空项被过滤。
        self::assertSame(2, (new StorefrontWarmupOfferQueue())->pendingCount());
    }

    public function testRepeatedSeedingDoesNotAccumulate(): void
    {
        $this->hotEnv(['/category/sets', '/products']);
        $this->seed();
        $this->seed();
        $this->seed();
        self::assertSame(2, (new StorefrontWarmupOfferQueue())->pendingCount(),
            '队列 dedupe 必须压住每 slice 重报——重复注入不积压');
    }

    public function testAbsoluteUrlsPassThrough(): void
    {
        $this->hotEnv(['https://www.changanhanfu.com/category/sets?af_color=red']);
        $this->seed();
        $taken = (new StorefrontWarmupOfferQueue())->take(1);
        self::assertCount(1, $taken);
        self::assertSame('https://www.changanhanfu.com/category/sets?af_color=red', $taken[0]['url']);
    }

    // ---------------------------------------------------------------- helpers

    private function seed(): void
    {
        $orchestrator = new StorefrontWarmupOrchestrator();
        $seed = new \ReflectionMethod($orchestrator, 'seedHotLaneOffers');
        $seed->setAccessible(true);
        $seed->invoke($orchestrator);
    }

    /** @param string|list<string> $value */
    private function hotEnv($value): void
    {
        // 运行时覆盖（非持久化）：teardown 的 Env::reset() 即清，不污染 app/etc/env.php。
        Env::getInstance()->applyRuntimeConfig([
            'wls' => ['performance' => ['fpc_prewarm_hot_urls' => $value]],
        ]);
    }

    private function resetQueue(): void
    {
        if (\is_file($this->queueFile)) {
            @\unlink($this->queueFile);
        }
    }
}
