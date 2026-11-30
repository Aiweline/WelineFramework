<?php

declare(strict_types=1);

namespace Weline\Framework\Router\Test;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Router\Core;
use Weline\Framework\Runtime\TraceGate;

/**
 * P0 观测切片契约（2026-12-01，pm 裁决 GO）：RouterPerf 结局行必须携带
 * solidify_bake_ms 相位拆分——build_lock SSR 成本里 bake 占比是 P1-B
 * null-intent inline bake 拆除与 P2-B SSR 治本两个立案裁决的直接输入。
 *
 * 行为面无法单测构造（需真实请求生命周期），本测试钉接线形态：
 * 字段来源必须是 TraceGate 相位表（与面板开关无关恒记录），且两个发布
 * 通道（正常 publish + throwable 日志）都必须先合并后输出——否则
 * 「SSR 超 10s 恰因 bake 而 throw」的样本恰恰丢字段，观测目标落空。
 */
final class RouterPerfSolidifyBakePhaseContractTest extends TestCase
{
    private static string $coreSource = '';
    private static string $traceGateSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$coreSource = (string)\file_get_contents(
            (new \ReflectionClass(Core::class))->getFileName() ?: ''
        );
        self::$traceGateSource = (string)\file_get_contents(
            (new \ReflectionClass(TraceGate::class))->getFileName() ?: ''
        );
    }

    public function testPhaseTotalsAreRecordedRegardlessOfPanel(): void
    {
        // 字段可靠性的根：measurePhase 在面板关闭时也必须累计相位表——
        // 若退化为「面板开才记录」，生产观测（面板关）将永远零字段。
        self::assertStringContainsString('PHASE_TOTALS_KEY', self::$traceGateSource);
        $isArmedPos = \strpos(self::$traceGateSource, 'if (!self::isArmed())');
        self::assertNotFalse($isArmedPos);
        $disarmedBranch = \substr(self::$traceGateSource, $isArmedPos, 900);
        self::assertStringContainsString(
            'PHASE_TOTALS_KEY',
            $disarmedBranch,
            '面板关闭分支必须累计相位表——这是生产观测成立的支点'
        );
    }

    public function testMergeClosureReadsBakePhaseFromTotals(): void
    {
        self::assertStringContainsString('solidify_bake_ms', self::$coreSource);
        $pos = \strpos(self::$coreSource, 'routeProfileMergeBakePhase');
        self::assertNotFalse($pos, '合并闭包必须存在');
        $body = \substr(self::$coreSource, $pos, 1200);
        self::assertStringContainsString(
            'theme.solidified.bake',
            $body,
            '字段必须来自 TraceGate 相位表的 theme.solidified.bake 聚合'
        );
        self::assertStringContainsString('PHASE_TOTALS_KEY', $body);
        self::assertStringContainsString(
            'catch (\Throwable)',
            $body,
            '观测字段必须吞一切异常——绝不允许遥测弄坏路由主链'
        );
    }

    public function testBothPublishChannelsMergeBeforeEmit(): void
    {
        // 正常发布通道。
        $publishPos = \strpos(self::$coreSource, '$routeProfilePublish = static function');
        self::assertNotFalse($publishPos);
        $publishBody = \substr(self::$coreSource, $publishPos, 600);
        self::assertStringContainsString(
            'routeProfileMergeBakePhase();',
            $publishBody,
            '正常发布通道必须先合并 bake 相位再输出'
        );
        // throwable 通道——SSR 超 10s 恰因 bake throw 的样本绝不能丢字段。
        $throwablePos = \strpos(self::$coreSource, '$routeProfileLogThrowable = static function');
        self::assertNotFalse($throwablePos);
        $throwableBody = \substr(self::$coreSource, $throwablePos, 400);
        self::assertStringContainsString(
            'routeProfileMergeBakePhase();',
            $throwableBody,
            'throwable 通道必须同样合并——慢 bake 致死样本正是观测目标'
        );
    }

    public function testMergeHappensBeforeJsonEncodeInPublish(): void
    {
        // 顺序钉：merge 必须先于 error_log——位置颠倒则输出恒无字段。
        $publishPos = \strpos(self::$coreSource, '$routeProfilePublish = static function');
        self::assertNotFalse($publishPos);
        $body = \substr(self::$coreSource, $publishPos, 2600);
        $mergePos = \strpos($body, 'routeProfileMergeBakePhase();');
        $emitPos = \strpos($body, "error_log('[RouterPerf]");
        self::assertNotFalse($mergePos);
        self::assertNotFalse($emitPos);
        self::assertLessThan(
            $emitPos,
            $mergePos,
            'merge 必须先于 RouterPerf 发射——颠倒则字段永不上线'
        );
    }
}
