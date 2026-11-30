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
use Weline\Theme\Service\ThemeScopeVersionService;
use Weline\Widget\Service\DefaultInjectionPlanRepository;

/**
 * D-FW-25-D2 僵尸死信请求面惰性清理契约（2026-12-01，pm W32 硬约束=非 cron 形态）。
 *
 * 缺陷（诊断件 dev/team/hanfu-redesign/evidence/dfw25-stamp-shield-diagnosis-20261130.md §七）：
 * 复学通道只在 needsJob=true 时被咨询——健康槽位 needsJob=false 天经地义，drainOne 的
 * clearFailure 永不进场，死信随槽位健康而永生。害处不是阻塞而是 fail_count 单调税：
 * 历史失败按 base×2^min(fc-threshold,4) 退避加倍未来无关故障的首轮冷却，复学响应
 * 人为拖慢，死信报表永远像警报。生产 15 死信中 13 个属此类（产出健康在役）。
 *
 * 形态钉（pm 实证 2026-12-01）：cron theme_layout_solidify_drain 生产 skip:non_dev
 * 是死通道（drain-in-production env 未设）——清理必须走请求面：闸门 needsJob=false
 * 时惰性触发，capture=None post-response 执行（测试/非持久运行时退化同步）。
 *
 * 修复钉：
 *  1. 只有健康槽位（needsJob=false）才清理——needsJob=true 时死信是熔断器证据；
 *  2. compare-and-clear：落在「评估后又有新失败」交错上绝不清除；
 *  3. 不触发 invalidateScopeAfterRecovery——无复学 bake，代际推进只吹热缓存；
 *  4. worker 内一次性 memo 先于死信读取落键——热路径至多一次文件 stat。
 */
final class SolidifyZombieDeadLetterCleanupContractTest extends TestCase
{
    private static string $gateSource = '';
    private static string $queueSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$gateSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntityRequestSolidifyGate::class))->getFileName() ?: ''
        );
        self::$queueSource = (string)\file_get_contents(
            (new \ReflectionClass(ThemeLayoutEntitySolidifyQueue::class))->getFileName() ?: ''
        );
    }

    protected function setUp(): void
    {
        // worker 内一次性 memo 是进程级静态——每条用例必须按「新 worker 代际」起步。
        ThemeLayoutEntitySolidifyQueue::resetRequestEnqueued();
        $this->purgeSlot('dfw25d1probe');
        \Weline\Framework\Runtime\RequestContext::remove(ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION);
    }

    protected function tearDown(): void
    {
        $this->purgeSlot('dfw25d1probe');
        ThemeLayoutEntitySolidifyQueue::resetRequestEnqueued();
    }

    private function purgeSlot(string $layoutType): void
    {
        $paths = $this->makePaths();
        $key = $this->makeKey($layoutType);
        $hash = $key->slotHash();
        foreach ([
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-stamps/' . $hash . '.json',
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-jobs/' . $hash . '.json',
            \rtrim($paths->stateRoot(), '/\\') . '/' . $key->themeId . '/.solidify-jobs/failed/' . $hash . '.json',
        ] as $file) {
            if (\is_file($file)) {
                @\unlink($file);
            }
        }
    }

    // ---------- 行为钉：健康槽位死信被惰性清理 ----------

    public function testHealthyNullIntentSlotDeadLetterIsClearedOnEvaluation(): void
    {
        // D2 核心修复钉：needsJob=false（null-intent 抑制）+ 死信在案 →
        // evaluate 后死信必须消失。生产 13/15 僵尸死信即此形态。
        [$gate, $queue, $jobs, $stamps, $key] = $this->harness();
        $fp = $gate->expectedInjectionFingerprint();
        $stamps->write($key, $fp, [
            'bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT,
        ]);
        $this->writeDeadLetter($jobs, $key, $fp, 3);
        self::assertNotNull($jobs->failureState($key), '前置：死信必须在案');
        self::assertSame(3, (int)$jobs->failureState($key)['fail_count']);

        $decision = $this->evaluate($gate, $key);

        self::assertFalse($decision['use_original_template'], 'null-intent 健康槽位不 fallback');
        self::assertSame('stamp_fresh_source_template', $decision['reason']);
        self::assertNull(
            $jobs->failureState($key),
            '健康槽位的僵尸死信必须在 evaluate 内被惰性清除——fc 单调税的消除点'
        );
    }

    public function testNeedsJobSlotNeverClearsDeadLetter(): void
    {
        // 反向安全钉：needsJob=true（无 stamp=stale）时死信是熔断器证据，
        // 评估绝不清除——否则熔断器对「正在失败的槽位」失忆。
        [$gate, $queue, $jobs, $stamps, $key] = $this->harness();
        $fp = $gate->expectedInjectionFingerprint();
        $this->writeDeadLetter($jobs, $key, $fp, 2);
        // 不写 stamp：actualFp=null → stale=true → needsJob=true。

        $decision = $this->evaluate($gate, $key);

        self::assertTrue($decision['use_original_template']);
        self::assertNotNull(
            $jobs->failureState($key),
            'needsJob=true 时死信必须留存——它是熔断器证据，留待复学或继续开闸'
        );
        self::assertSame(2, (int)$jobs->failureState($key)['fail_count']);
    }

    public function testMemoizedGenerationDoesNotClearNewerDeadLetter(): void
    {
        // memo-before-read 语义钉：memo 先于死信读取落键，同代际内「清理完成后
        // 新出现的死信」不被本代际触碰——正确性让位于热路径成本，留待下一代际。
        // （若 memo 后于读取落键，本用例的死信 B 会被误清——钉的就是这个顺序。）
        [$gate, $queue, $jobs, $stamps, $key] = $this->harness();
        $fp = $gate->expectedInjectionFingerprint();
        $stamps->write($key, $fp, [
            'bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT,
        ]);
        $this->writeDeadLetter($jobs, $key, $fp, 1);
        $this->evaluate($gate, $key);
        self::assertNull($jobs->failureState($key), '前置：死信 A 已被本代际清理');

        // 同一代际出现死信 B（新的失败证据）。
        $this->writeDeadLetter($jobs, $key, $fp, 2);
        \Weline\Framework\Runtime\RequestContext::remove(ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION);
        $decision = $this->evaluate($gate, $key);

        self::assertFalse($decision['use_original_template']);
        self::assertNotNull(
            $jobs->failureState($key),
            'memo 化后同代际新死信必须留存——memo-before-read 的热路径成本交换'
        );
        self::assertSame(2, (int)$jobs->failureState($key)['fail_count']);
    }

    public function testNoDeadLetterIsSilentNoOp(): void
    {
        // 纯热路径钉：健康槽位+无死信 → 评估正常返回、无死信产生、决策不受扰。
        [$gate, $queue, $jobs, $stamps, $key] = $this->harness();
        $fp = $gate->expectedInjectionFingerprint();
        $stamps->write($key, $fp, [
            'bake_outcome' => ThemeLayoutEntitySolidifyStampStore::OUTCOME_NULL_INTENT,
        ]);

        $decision = $this->evaluate($gate, $key);

        self::assertFalse($decision['use_original_template']);
        self::assertSame('stamp_fresh_source_template', $decision['reason']);
        self::assertNull($jobs->failureState($key));
    }

    // ---------- 形态钉：compare-and-clear / capture=None / 无代际推进 / 请求面入口 ----------

    public function testCleanupMethodBodyCarriesSafetyRails(): void
    {
        $pos = \strpos(self::$queueSource, 'public function cleanupDeadLetterIfHealthy(');
        self::assertNotFalse($pos);
        $body = \substr(self::$queueSource, $pos, 3600);

        // compare-and-clear：闭包内必须复核 failed_at 与 fail_count 双字段——
        // 只比 failed_at 会在「同秒重失败」交错上误清（fc 变化漏检）。
        self::assertMatchesRegularExpression(
            '/failureState\(\$key\)/',
            $body,
            '闭包内必须重读 failureState——盲清=新失败证据灭失'
        );
        self::assertStringContainsString('failed_at', $body);
        self::assertStringContainsString('fail_count', $body);
        // capture=None post-response：请求热路径不得为卫生动作买单；
        // None=不捕获响应体上下文的纯后台任务（pm W32 形态钉）。
        self::assertStringContainsString('PostResponseCaptureMode::None', $body);
        self::assertStringContainsString('PostResponseTaskQueue::enqueue', $body);
        // 非持久运行时同步退化（测试/CLI 可行为验证的支点）。
        self::assertMatchesRegularExpression('/Runtime::isPersistent\(\)/', $body);
        // 无复学 bake 发生——代际推进只会无谓吹掉热缓存，绝不许出现在清理路径。
        self::assertStringNotContainsString(
            'invalidateScopeAfterRecovery',
            $body,
            '僵尸清理不得触发代际推进——无复学 bake，产出本就健康在役'
        );
    }

    public function testGateInvokesCleanupOnlyWhenNeedsJobFalse(): void
    {
        // 请求面入口钉（pm W32 禁 cron 形态）：清理的唯一生产调用方必须是闸门
        // evaluate，且必须钉在 needsJob=false 支路。
        self::assertMatchesRegularExpression(
            '/if\s*\(\s*!\$needsJob\s*\)\s*\{\s*\$this->queue->cleanupDeadLetterIfHealthy\(\$key\)/s',
            self::$gateSource,
            '闸门必须在 needsJob=false 支路调用惰性清理——needsJob=true 时死信是熔断器证据'
        );
        // 排水通道认知钉：cron 死通道注释必须在场（防「顺手加个 cron 兜底」回潮）。
        self::assertStringContainsString('drain-in-production', self::$queueSource);
        // memo-before-read 顺序钉：memo 落键必须先于 failureState 读取。
        $pos = \strpos(self::$queueSource, 'public function cleanupDeadLetterIfHealthy(');
        self::assertNotFalse($pos);
        $body = \substr(self::$queueSource, $pos, 1200);
        $memoPos = \strpos($body, 'self::$deadLetterCleanupMemo[$id] = true');
        $readPos = \strpos($body, '$this->jobs->failureState($key)');
        self::assertNotFalse($memoPos);
        self::assertNotFalse($readPos);
        self::assertLessThan(
            $readPos,
            $memoPos,
            'memo 必须先于死信读取落键——热路径至多一次文件 stat 的成本契约'
        );
    }

    // ---------- 线束 ----------

    /**
     * versionId=0 线束（与 SolidifyStampOutcomeContractTest 同构）：
     * getPublished 不可用 → derivedMissing 恒 true、criticalEmpty/originStale/
     * filterBake 全部惰性 false——null-intent stamp 下 needsJob 恒 false，
     * 无 stamp 下 stale 恒 true（needsJob 恒 true），两象限纯净可判。
     *
     * @return array{0:ThemeLayoutEntityRequestSolidifyGate,1:ThemeLayoutEntitySolidifyQueue,2:ThemeLayoutEntitySolidifyJobStore,3:ThemeLayoutEntitySolidifyStampStore,4:ThemeLayoutEntitySolidifySerialKey}
     */
    private function harness(): array
    {
        $paths = $this->makePaths();
        $stamps = new ThemeLayoutEntitySolidifyStampStore($paths);
        $jobs = new ThemeLayoutEntitySolidifyJobStore($paths);
        $bakeCoordinator = (new \ReflectionClass(
            \Weline\Theme\Service\LayoutEntity\ThemeLayoutEntityBakeCoordinator::class
        ))->newInstanceWithoutConstructor();
        $scopeVersions = (new \ReflectionClass(ThemeScopeVersionService::class))->newInstanceWithoutConstructor();
        $queue = new ThemeLayoutEntitySolidifyQueue(
            new ThemeLayoutEntitySolidifyLeaseStore($paths),
            $stamps,
            $jobs,
            $bakeCoordinator,
            $scopeVersions,
        );
        $injectionPlans = (new \ReflectionClass(DefaultInjectionPlanRepository::class))->newInstanceWithoutConstructor();
        $gate = new ThemeLayoutEntityRequestSolidifyGate(
            $stamps,
            $queue,
            $paths,
            $scopeVersions,
            $injectionPlans,
        );
        $key = $this->makeKey('dfw25d1probe');

        return [$gate, $queue, $jobs, $stamps, $key];
    }

    /**
     * 以 put+moveToFailed 循环写 fc=$times 的死信（moveToFailed 要求 pending 在案，
     * 每轮先补 job——与生产 drainOne 失败路径同构）。
     */
    private function writeDeadLetter(
        ThemeLayoutEntitySolidifyJobStore $jobs,
        ThemeLayoutEntitySolidifySerialKey $key,
        string $fp,
        int $times,
    ): void {
        for ($i = 0; $i < $times; $i++) {
            $jobs->put($key, $fp);
            self::assertTrue($jobs->moveToFailed($key, 'test_harness'), '死信写入失败');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(ThemeLayoutEntityRequestSolidifyGate $gate, ThemeLayoutEntitySolidifySerialKey $key): array
    {
        \Weline\Framework\Runtime\RequestContext::remove(ThemeLayoutEntityRequestSolidifyGate::CTX_DECISION);

        return $gate->evaluate(
            $key->themeId,
            $key->area,
            $key->canonicalScope,
            $key->storeMode,
            $key->layoutType,
            $key->layoutOption,
        );
    }

    private function makePaths(): ThemeLayoutEntityPaths
    {
        return new ThemeLayoutEntityPaths(\sys_get_temp_dir() . '/weline-dfw25d2-test/');
    }

    private function makeKey(string $layoutType): ThemeLayoutEntitySolidifySerialKey
    {
        return ThemeLayoutEntitySolidifySerialKey::fromParts(
            7,
            'frontend',
            'dfw25d2.default.default',
            'normal',
            $layoutType,
            'dfw25d2opt',
            3,
            2,
        );
    }
}
