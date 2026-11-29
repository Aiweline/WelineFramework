<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityPaths;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityRequestSolidifyGate;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyJobStore;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyLeaseStore;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyQueue;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifySerialKey;
use Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyStampStore;

/**
 * D-FW-25 死信复学契约：熔断必须按 cooldown 半开重试，永久开闸子句不得复活。
 *
 * 生产实证（2026-11-30 team-lead W28 部署后评估委托）：
 * gate line 185 的 || $circuitFailCount >= 3 硬编码（2026-11 rollup 混入，非设计意图）
 * 使 fc≥3 死信槽位永久开闸。死信记录是槽位级（V/R 无关，见
 * testDeadLetterCountsConsecutiveFailuresAndClears 既有钉），连内容推进也无从复学——
 * 15 个死信槽位（cart/checkout/product/products/homepage）永久失去固化层收益。
 * 且 cron drain 只消费 pending job——moveToFailed 即移出 pending，死信槽位的
 * 唯一复学通道就是请求闸门的半开重入队。
 *
 * 复学链本就完整（成功→clearFailure→invalidateScopeAfterRecovery 代际推进），
 * 缺的只是放行。防烧由冷却退避承担：永久性损坏槽位的稳态成本衰减到 ≈4 bake/天，
 * 瞬时性故障（常见情形）仍在一个 base 窗口内复学。
 */
final class SolidifyCircuitRehabilitationContractTest extends TestCase
{
    private static string $gateSource = '';
    private static string $queueSource = '';

    /** @var list<string> */
    private array $cleanupPaths = [];

    public static function setUpBeforeClass(): void
    {
        self::$gateSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntityRequestSolidifyGate::class))->getFileName() ?: ''
        );
        self::$queueSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntitySolidifyQueue::class))->getFileName() ?: ''
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanupPaths as $path) {
            if (\is_file($path)) {
                @\unlink($path);
            }
        }
        $this->cleanupPaths = [];
    }

    public function testPermanentOpenClauseNeverResurrects(): void
    {
        // 永久开闸子句回归 = 死信槽位复学通道再次死亡，且无任何报警。
        // fc 阈值语义完全由 circuitState 的 open 承载，gate 不得再自行叠加 fc 判据。
        self::assertStringNotContainsString(
            '$circuitFailCount >= 3',
            self::$gateSource,
            '硬编码永久开闸子句回归 = 死信槽位永久失去固化层（生产 15 槽位实证形态）'
        );
        self::assertMatchesRegularExpression(
            '/\$circuitOpen\s*=\s*\$circuitOpen\s*\|\|\s*\$pendingBounded\s*;/',
            self::$gateSource,
            '熔断合成必须恰好是 文档化open∪pending期限——更多即死复学，更少即死防烧'
        );
    }

    public function testGateDocumentsDrainCannotResurrectDeadLetter(): void
    {
        // 「cron drain 会重试死信」是对系统的错误心智模型（team-lead 曾按此模型
        // 评估死信复学），注释必须钉住真相：moveToFailed 移出 pending 后 drain 永不触及。
        self::assertStringContainsString(
            '唯一复学通道',
            self::$gateSource,
            '闸门注释必须钉住「死信唯一复学通道=半开重入队」防止心智模型回退'
        );
    }

    public function testQueueCooldownBacksOffWithFailCount(): void
    {
        // 退避是复学放行的安全阀：没有它，永久性损坏的热布局槽位每个冷却窗烧一次完整 bake。
        self::assertStringContainsString('CIRCUIT_BACKOFF_MAX_SHIFT', self::$queueSource);
        self::assertMatchesRegularExpression(
            '/\$shift\s*=\s*min\(\s*self::CIRCUIT_BACKOFF_MAX_SHIFT/',
            self::$queueSource,
            '退避必须随 fail_count 增长且有封顶'
        );
        self::assertMatchesRegularExpression(
            '/\$effectiveCooldown\s*=\s*\$cooldown\s*\*\s*\(1\s*<<\s*\$shift\)/',
            self::$queueSource,
            '有效冷却必须按退避放大——删除退避=永久损坏槽位每 900s 烧一次 bake 直到人工干预'
        );
    }

    public function testCircuitStateHalfOpensAfterCooldown(): void
    {
        // 行为钉：fc≥3 死信槽位冷却窗内 open、窗外半开（open=false）——
        // 这正是被永久开闸子句杀死的文档化语义，必须用真行为钉死而非只钉形态。
        $queue = $this->makeQueue();
        $jobs = new ThemeLayoutEntitySolidifyJobStore($this->makePaths());
        $key = $this->makeKey('homepage');
        $this->writeDeadLetter($jobs, $key, 3, \time() - 100);
        try {
            $state = $queue->circuitState($key);
            self::assertTrue($state['open'], '冷却窗内（100s < 900s）熔断必须开');
            self::assertSame(3, $state['fail_count']);

            // 冷却窗外：同一 fc=3 槽位必须半开（open=false）——复学通道放行。
            $this->writeDeadLetter($jobs, $key, 3, \time() - 901);
            $state = $queue->circuitState($key);
            self::assertFalse(
                $state['open'],
                '冷却窗外熔断必须半开——open=true 即复学死亡（永久开闸等价形态）'
            );
        } finally {
            $jobs->clearFailure($key);
        }
    }

    public function testCircuitStateBackoffExtendsCooldownWithFailCount(): void
    {
        // 行为钉：fc=3 → 900s 冷却；fc=4 → 1800s；fc=7+ → 封顶 14400s（16×）。
        $queue = $this->makeQueue();
        $jobs = new ThemeLayoutEntitySolidifyJobStore($this->makePaths());
        $key = $this->makeKey('category');
        try {
            $this->writeDeadLetter($jobs, $key, 3, \time() - 100);
            self::assertSame(900, $queue->circuitState($key)['cooldown_seconds'], 'fc=3 无退避');

            $this->writeDeadLetter($jobs, $key, 4, \time() - 100);
            self::assertSame(1800, $queue->circuitState($key)['cooldown_seconds'], 'fc=4 退避 2×');

            $this->writeDeadLetter($jobs, $key, 7, \time() - 100);
            self::assertSame(14400, $queue->circuitState($key)['cooldown_seconds'], 'fc=7 退避封顶 16×');

            // 退避窗内仍 open（fc=7, 100s < 14400s），窗过半开。
            self::assertTrue($queue->circuitState($key)['open']);
            $this->writeDeadLetter($jobs, $key, 7, \time() - 14401);
            self::assertFalse($queue->circuitState($key)['open'], '退避窗外必须半开');
        } finally {
            $jobs->clearFailure($key);
        }
    }

    public function testSubThresholdFailuresNeverOpenCircuit(): void
    {
        // fc<threshold 时任何时刻都不开闸——退避不得影响正常失败计数语义。
        $queue = $this->makeQueue();
        $jobs = new ThemeLayoutEntitySolidifyJobStore($this->makePaths());
        $key = $this->makeKey('product');
        try {
            $this->writeDeadLetter($jobs, $key, 2, \time() - 10);
            $state = $queue->circuitState($key);
            self::assertFalse($state['open'], 'fc=2 < threshold=3 不得开闸');
        } finally {
            $jobs->clearFailure($key);
        }
    }

    /**
     * 直接写死信文件（控制 fail_count 与 failed_at，避免逐次 moveToFailed 的
     * 时间与计数耦合——moveToFailed 的 failed_at 恒为当前时刻，无法构造冷却窗外场景）。
     */
    private function writeDeadLetter(
        ThemeLayoutEntitySolidifyJobStore $jobs,
        ThemeLayoutEntitySolidifySerialKey $key,
        int $failCount,
        int $failedAt,
    ): void {
        // 先经正规通道落一条死信拿到路径，再覆写控制字段。
        $jobs->put($key, \str_repeat('f', 64));
        $jobs->moveToFailed($key, 'test_seed');
        $ref = new \ReflectionMethod($jobs, 'failedPathFor');
        $ref->setAccessible(true);
        $path = (string)$ref->invoke($jobs, $key);
        self::assertFileExists($path);
        $payload = [
            'serial' => $key->toString(),
            'slot' => $key->slotString(),
            'theme_id' => $key->themeId,
            'area' => $key->area,
            'scope' => $key->canonicalScope,
            'store_mode' => $key->storeMode,
            'layout_type' => $key->layoutType,
            'layout_option' => $key->layoutOption,
            'theme_version_id' => $key->themeVersionId,
            'content_revision' => $key->contentRevision,
            'expected_fp' => \str_repeat('f', 64),
            'queued_at' => \gmdate('c', $failedAt),
            'fail_count' => $failCount,
            'first_failed_at' => \gmdate('c', $failedAt),
            'failed_at' => \gmdate('c', $failedAt),
            'fail_reason' => 'test_controlled',
        ];
        \file_put_contents($path, \json_encode($payload, JSON_UNESCAPED_SLASHES), LOCK_EX);
        // failureState 的 failed_at 解析优先 strtotime(json)，mtime 仅兜底——
        // 但防御性地同步 mtime，防止未来实现改动引入时钟错乱。
        @\touch($path, $failedAt);
    }

    private function makeQueue(): ThemeLayoutEntitySolidifyQueue
    {
        $paths = $this->makePaths();
        // bakeCoordinator/scopeVersions 在 circuitState 路径上不被触达——
        // 用无构造实例满足类型（两者均 final，行为面与本测试无关）。
        $bakeCoordinator = (new \ReflectionClass(
            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class
        ))->newInstanceWithoutConstructor();
        $scopeVersions = (new \ReflectionClass(
            \Weline\Theme\Service\ThemeScopeVersionService::class
        ))->newInstanceWithoutConstructor();

        return new ThemeLayoutEntitySolidifyQueue(
            new ThemeLayoutEntitySolidifyLeaseStore($paths),
            new ThemeLayoutEntitySolidifyStampStore($paths),
            new ThemeLayoutEntitySolidifyJobStore($paths),
            $bakeCoordinator,
            $scopeVersions,
        );
    }

    private function makePaths(): ThemeLayoutEntityPaths
    {
        // 与既有 dead-letter 行为测试同法：JobStore 走 stateRoot() 全局路径，
        // 注入 root 仅满足构造。测试键用独立 layout_type 隔离，tearDown 经 clearFailure 清场。
        return new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-dfw25-test/');
    }

    private function makeKey(string $layoutType): ThemeLayoutEntitySolidifySerialKey
    {
        return ThemeLayoutEntitySolidifySerialKey::fromParts(
            7,
            'frontend',
            'dfw25test.default.default',
            'normal',
            $layoutType,
            'dfw25probe',
            3,
            2,
        );
    }
}
