<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Router\Core;
use Weline\Framework\Router\FullPageCacheCoordinator;

/**
 * A1/A2/A4（批后窗口）接线契约：路由层争用路径的关键接线点钉死。
 *
 * 全链行为已由盘级/状态机契约测试与生产 A4 观测覆盖；本文件钉的是
 * 「接线不被人无意改回去」——这类回归单测行为面极难构造（需要真实
 * 锁池+发布竞态），而一旦改回，503 风暴静默复发且无任何测试报警。
 */
final class FpcContentionWiringContractTest extends TestCase
{
    private static string $coreSource = '';
    private static string $coordinatorSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$coreSource = (string)\file_get_contents(
            (new \ReflectionClass(Core::class))->getFileName() ?: ''
        );
        self::$coordinatorSource = (string)\file_get_contents(
            (new \ReflectionClass(FullPageCacheCoordinator::class))->getFileName() ?: ''
        );
    }

    public function testHoldCheckCoversAllPreviousGenerationSources(): void
    {
        // A1：持有判定必须是前缀族（previous-generation-receipt + previous-generation-slot），
        // 不得退化为只认首页收据的等值比较——否则全页面 slot soft-serve 被当成
        // same-generation stale 短路返回，重建被饿死、争用永不愈合。
        self::assertStringContainsString("'previous-generation'", self::$coreSource);
        self::assertStringContainsString('str_starts_with', self::$coreSource);
        self::assertStringNotContainsString(
            "=== 'previous-generation-receipt'",
            self::$coreSource,
            '等值比较是 A1 之前的旧形态——回退即全页面 soft-serve 失声'
        );
    }

    public function testGraceUsesBoundedPollNotNoPeerWaitSingleRead(): void
    {
        // A2：宽限必须走有界轮询 pollForPublishedResponse；waitForPublishedResponse
        // 是 no-peer-wait 单次读，用它接宽限等于 grace 形同虚设（默认 10s 配置空转）。
        self::assertStringContainsString('pollForPublishedResponse', self::$coreSource);
        $gracePos = \strpos(self::$coreSource, 'fpc_publish_grace_wait_ms');
        self::assertNotFalse($gracePos);
        // 两个 fast-fail 站点都必须有 grace 覆盖（主分支 + 锁易手竞态次路径）。
        self::assertGreaterThanOrEqual(
            2,
            \substr_count(self::$coreSource, 'pollForPublishedResponse'),
            '主分支与次路径两个 fast-fail 站点都必须接有界宽限'
        );
        // 默认 10000（team-lead 部署可覆盖）——回退到 0 等于静默恢复纯 fast-fail。
        self::assertStringContainsString("fpc_publish_grace_wait_ms', 10000", self::$coreSource);
    }

    public function testNoPeerWaitSingleReadUnchanged(): void
    {
        // no-peer-wait 大原则不得借 A2 复活：waitForPublishedResponse 仍是单次读。
        $methodPos = \strpos(self::$coordinatorSource, 'public function waitForPublishedResponse(');
        self::assertNotFalse($methodPos);
        $body = \substr(self::$coordinatorSource, $methodPos, 1200);
        self::assertStringNotContainsString('usleep', $body);
        self::assertStringNotContainsString('while (', $body);
    }

    public function testContentionOutcomesBypassPerfLogThreshold(): void
    {
        // A4：wait_timeout/wait_hit/previous_generation_soft_serve 必须豁免 100ms 阈值，
        // 否则 fast-fail/lock-wait 在 php_error.log 数学不可见（亚秒完成达不到阈值）。
        self::assertStringContainsString('wls.performance.fpc_contention_perf_log', self::$coreSource);
        self::assertStringContainsString("'wait_timeout'", self::$coreSource);
        self::assertStringContainsString('previous_generation_soft_serve', self::$coreSource);
    }

    public function testSoftServeSlotScanIsLastStaleChainResort(): void
    {
        // A1 链路位置：slot soft-serve 只在冷盘 durable 之后——同代 stale 优先于跨代。
        self::assertStringContainsString('tryColdDiskOrPreviousGenerationSoftServe', self::$coordinatorSource);
        self::assertStringContainsString('readPreviousGenerationLeaf', self::$coordinatorSource);
        self::assertStringContainsString('previous-generation-slot', self::$coordinatorSource);
        // 环境开关存在（应急切除用）。
        self::assertStringContainsString('fpc_previous_slot_soft_serve', self::$coordinatorSource);
    }

    public function testPublishInFlightMarkerWiringComplete(): void
    {
        // D-FW-21 核心接线：标记原语 + busy 合并 + acquire 同义拒绝。
        // 回退任何一环 = grace 结构性死亡复发（wait_hit 归零）且无任何报警。
        self::assertStringContainsString('function markPublishInFlight', self::$coordinatorSource);
        self::assertStringContainsString('function clearPublishInFlight', self::$coordinatorSource);
        self::assertStringContainsString('function isPublishInFlight', self::$coordinatorSource);
        self::assertStringContainsString('PUBLISH_IN_FLIGHT_TTL_SECONDS', self::$coordinatorSource);
        // busy 合并判定：isBuildLockHeld 必须读取标记而非只看锁键。
        self::assertStringContainsString("'publish_in_flight'", self::$coordinatorSource,
            'acquireBuildLock 的 publish_in_flight 拒绝闸被移除 = Path D 重复重建复发');
    }

    public function testPublishResponseMarkerLifecycleInWrapper(): void
    {
        // D-FW-21：publishResponse 必须是「标记 wrapper + executePublishResponse 主体」
        // 形态——主体直接改名/标记挪进主体内都会在某个早退路径残留或缺失标记。
        self::assertStringContainsString('function executePublishResponse', self::$coordinatorSource);
        $wrapperPos = \strpos(self::$coordinatorSource, 'public function publishResponse(');
        self::assertNotFalse($wrapperPos);
        $wrapper = \substr(self::$coordinatorSource, $wrapperPos, 3000);
        self::assertStringContainsString('markPublishInFlight($method, $fence)', $wrapper,
            'drain 启动的标记写入（TTL 刷新点 + fencing token）必须在 wrapper 内');
        self::assertStringContainsString('finally', $wrapper);
        self::assertStringContainsString('clearPublishInFlight($method, $fence)', $wrapper,
            'finally 清除缺失 = 失败发布毒害 follower 宽限；带 fence 清除不得误删接管者标记');
    }

    public function testCoreEnqueueSiteWritesMarkerBeforeLockRelease(): void
    {
        // D-FW-21：入队点标记必须在锁释放（finally）之前——覆盖「入队 → drain 启动」
        // 间隔；hasPending 入队确认必须存在（enqueue 静默丢弃时解除标记防泄漏）。
        self::assertStringContainsString('markPublishInFlight($publishMethod, $publishFence)', self::$coreSource);
        self::assertStringContainsString('PostResponseTaskQueue::hasPending($publishKey)', self::$coreSource);
        self::assertStringContainsString('clearPublishInFlight($publishMethod, $publishFence)', self::$coreSource);
    }

    public function testBuildLockTtlCoversHeavySsr(): void
    {
        // D-FW-21 伴随修复：60s 锁 TTL 在重型 SSR（生产实测 55-90s）中途过期——
        // 过期窗口 follower 直接获锁重复渲染。120s 是观测档覆盖；回退到 60s
        // = 单飞在最重页面形同虚设复发。
        self::assertStringContainsString('LOCK_TTL_SECONDS = 120', self::$coordinatorSource);
        self::assertStringNotContainsString('LOCK_TTL_SECONDS = 60;', self::$coordinatorSource,
            '回退 60s TTL = 重型 SSR 锁中途过期重复渲染复发');
    }

    public function testFileLockDeploymentBusyProbeUsesFlockNotPoolKey(): void
    {
        // D-FW-21b 核心接线（生产实证缺陷）：无原子适配器时锁是 flock 文件锁，
        // busy 探测必须同源试锁该文件。回退到「读 single_flight 池锁键副本」
        // 形态（池里从无此键）= busy 恒 false = grace 永不进入 = follower
        // 全部 wait_miss 私建复发，且无任何测试报警。
        self::assertStringContainsString('isBuildFileLockHeld', self::$coordinatorSource);
        $probePos = \strpos(self::$coordinatorSource, 'private function isBuildFileLockHeld');
        self::assertNotFalse($probePos, 'isBuildFileLockHeld 必须存在');
        $probeBody = \substr(self::$coordinatorSource, $probePos, 1200);
        self::assertStringContainsString('flock', $probeBody);
        self::assertStringContainsString('LOCK_EX | \LOCK_NB', $probeBody,
            '非阻塞排他试锁是 busy 探测的唯一正确语义');
        self::assertStringContainsString('router-fpc-locks', $probeBody,
            '探测必须与 acquireFileLock 同目录同文件名派生');
    }
}
