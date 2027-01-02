<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\LayoutEntity;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-23b 排水接线契约：固化队列消费通道的双保险不得退化。
 *
 * 生产实证（2026-11-29 team-lead 取证+fixer 机制复核）：
 * eager-drain 接线代码自始存在于仓内且已部署，但三个叠加机制使「队列自上线
 * 从未被消费」成立：
 *   1. 只在 job 文件创建瞬间接线（`!empty($put['enqueued'])` 门槛）——首批
 *      bake 失败后文件留 pending，覆写不再接线，槽位永久失去消费通道；
 *   2. self::$requestEnqueued 是 worker 终身静态且生产无任何 reset 调用方——
 *      槽位每 worker 代际至多接线一次；
 *   3. cron backstop 默认不在生产跑（dev-only gate），且负载 shed 护栏杀
 *      非白名单 cron——固化风暴推高负载 → 排水被 shed → 风暴继续的死亡螺旋。
 *
 * 行为面极难在单测构造（需真实 WLS worker + PostResponseTaskQueue drain 时机），
 * 本文件钉死接线形态本身——一旦有人把接线条件改回创建门槛/恢复 latch/移出
 * 白名单，生产 SSR 风暴静默复发且无任何测试报警。
 */
final class SolidifyDrainWiringContractTest extends TestCase
{
    private static string $queueSource = '';
    private static string $cronGateSource = '';
    private static string $drainCronSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$queueSource = (string)\file_get_contents(
            (new \ReflectionClass(\Weline\Theme\Service\LayoutEntity\ThemeLayoutEntitySolidifyQueue::class))->getFileName() ?: ''
        );
        self::$cronGateSource = (string)\file_get_contents(
            (new \ReflectionClass(\Weline\Cron\Service\CronHostLoadGate::class))->getFileName() ?: ''
        );
        self::$drainCronSource = (string)\file_get_contents(
            (new \ReflectionClass(\Weline\Theme\Cron\LayoutSolidifyDrain::class))->getFileName() ?: ''
        );
    }

    public function testEagerDrainWiresForPendingSlotsNotJustFreshCreation(): void
    {
        // 接线不得再以「job 文件本次创建」为门槛——该门槛=首批失败后永久断供。
        $enqueuePos = \strpos(self::$queueSource, 'public function enqueue(');
        self::assertNotFalse($enqueuePos);
        $body = \substr(self::$queueSource, $enqueuePos, 2600);
        self::assertStringContainsString('PostResponseTaskQueue::enqueue', $body);
        self::assertStringNotContainsString(
            "!empty(\$put['enqueued'])",
            $body,
            '创建瞬间门槛回归 = 首批 bake 失败后槽位永久失去消费通道（生产实证死亡形态）'
        );
        // lease 在握跳过接线必须保留——正在执行的 bake 不得被并发重复。
        self::assertStringContainsString('$leaseHeld', $body);
        self::assertMatchesRegularExpression(
            '/if\s*\(\s*!\$leaseHeld\s*&&\s*Runtime::isPersistent\(\)\s*\)/',
            $body,
            '接线条件必须恰好是「无 lease 且持久运行时」——更宽会重复 bake，更窄即断供'
        );
    }

    public function testWorkerLifetimeLatchEliminated(): void
    {
        // self::$requestEnqueued 静态 latch（生产无 reset 通道 = 槽位每 worker
        // 代际至多接线一次）不得复活；同键去重由 PostResponseTaskQueue 自身承担。
        // 钉的是「状态+读写」形态：历史注释提及不算回归。
        self::assertStringNotContainsString(
            'self::$requestEnqueued[',
            self::$queueSource,
            'worker 终身 latch 回归 = 队列消费率塌缩回「每槽位每 worker 一次」'
        );
        self::assertStringNotContainsString(
            'static array $requestEnqueued',
            self::$queueSource,
            'latch 属性声明回归 = 同上'
        );
    }

    public function testResetHelperRetainedForDeferralPruning(): void
    {
        // resetRequestEnqueued 名称被既有测试引用（setUp/tearDown），保留但必须
        // 只管 deferral 剪枝——不得偷偷复活 latch 清空语义之外的状态。
        self::assertStringContainsString('function resetRequestEnqueued', self::$queueSource);
        self::assertStringContainsString('$enqueueDeferredUntil', self::$queueSource);
    }

    public function testDrainCronInLoadShedExemptList(): void
    {
        // 固化排水是降负载机制：bake 落盘 → 槽位 stamp 新鲜 → 闸门放行 FPC →
        // SSR 风暴从源头掐断。被 shed 即死亡螺旋（风暴→杀排水→更大风暴）。
        self::assertStringContainsString(
            "'theme_layout_solidify_drain'",
            self::$cronGateSource,
            '豁免白名单缺排水 = 高负载期唯一消费通道被护栏杀死'
        );
        // 哨兵原有意图不得被破坏：白名单仍是显式名单而非全放行。
        // （2027-01-02 硬天花板重构后拆成 ALWAYS_EXECUTE_NAMES + BOUNDED_EXECUTE_NAMES。）
        self::assertStringContainsString('ALWAYS_EXECUTE_NAMES', self::$cronGateSource);
        self::assertStringContainsString('BOUNDED_EXECUTE_NAMES', self::$cronGateSource);
        self::assertStringContainsString('server_certificate_auto_renew', self::$cronGateSource);
    }

    public function testDrainCronDocsReflectDualChannelReality(): void
    {
        // cron 文档不得再回到「生产 WLS 自行排水本任务只兜 dev」的虚假契约——
        // 该自述曾误导所有人相信 eager 通道完备（实际门槛+latch 使其近乎死码）。
        self::assertStringNotContainsString(
            '仅开发环境：',
            self::$drainCronSource,
            'dev-only 自述回归 = 契约谎言复活（eager 从来不是完备通道）'
        );
        self::assertStringContainsString('backstop', self::$drainCronSource);
    }
}
