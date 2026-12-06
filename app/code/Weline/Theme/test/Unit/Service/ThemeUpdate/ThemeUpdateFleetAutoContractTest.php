<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service\ThemeUpdate;

use PHPUnit\Framework\TestCase;
use Weline\Theme\Service\ThemeUpdate\ThemeUpdateAutoService;

/**
 * fleet-wide `theme:update auto`（无 -t 遍历 dirty 队列）契约测试。
 *
 * 背景（D-FW-28 部署批裁决 2026-12-06）：defer 闸生效后每次 s:up 脏标多主题是常态，
 * 部署卡「播种硬步骤」必须机械可执行——裸 auto 不再报错退出，而是 fleet-wide 收敛；
 * 任一主题失败退出码必须非零（播种落袋硬门依赖），合理跳过不算失败。
 *
 * 三态同哲学：dirtyThemeIds 用临时目录断言纯函数面；fleetOutcome 矩阵断言聚合语义；
 * Update.php 接线走 source assertion 防回潮（Console 执行依赖框架引导，不做集成实例化）。
 */
final class ThemeUpdateFleetAutoContractTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = \sys_get_temp_dir() . '/weline-fleet-dirty-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        \mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ((array)\glob($this->tmpDir . '/*') as $file) {
            @\unlink($file);
        }
        @\rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ---------- dirtyThemeIds 纯函数面 ----------

    public function testEmptyDirectoryYieldsNoIds(): void
    {
        self::assertSame([], ThemeUpdateAutoService::dirtyThemeIds($this->tmpDir));
    }

    public function testMissingDirectoryYieldsNoIds(): void
    {
        self::assertSame([], ThemeUpdateAutoService::dirtyThemeIds($this->tmpDir . '/absent'));
    }

    public function testParsesOnlyNumericJsonFilesSortedUnique(): void
    {
        foreach (['16.json', '3.json', '11.json', '3.json.bak', 'abc.json', '16.json.tmp.123', '0.json', '.json', 'README'] as $file) {
            \file_put_contents($this->tmpDir . '/' . $file, '{}');
        }

        // 升序、去重、只认 ^\d+\.json$、0 非法过滤、.bak/.tmp/非数字名全部排除。
        self::assertSame([3, 11, 16], ThemeUpdateAutoService::dirtyThemeIds($this->tmpDir));
    }

    public function testDuplicateEntriesAreUnique(): void
    {
        // scandir 不会真重复同名文件；去重防御针对 \d+ 前导零形态（03.json 与 3.json 同属主题 3）。
        \file_put_contents($this->tmpDir . '/03.json', '{}');
        \file_put_contents($this->tmpDir . '/3.json', '{}');

        self::assertSame([3], ThemeUpdateAutoService::dirtyThemeIds($this->tmpDir));
    }

    // ---------- fleetOutcome 聚合语义矩阵 ----------

    public function testStatePresenceIsSuccess(): void
    {
        self::assertSame('success', ThemeUpdateAutoService::fleetOutcome([
            'mode' => 'batch',
            'batch_id' => 'tu-x',
            'state' => ['current' => 'tu-x', 'previous' => '', 'epoch' => 7],
        ]));
    }

    public function testBenignSkips(): void
    {
        foreach (['no_dirty', 'coalesced', 'backoff', 'setup_upgrade_running'] as $skipped) {
            self::assertSame(
                'benign',
                ThemeUpdateAutoService::fleetOutcome(['mode' => 'batch', 'skipped' => $skipped]),
                $skipped . ' must be benign'
            );
        }
    }

    public function testFailuresAreNotBenign(): void
    {
        foreach (['verify_failed', 'verify_failed_current', 'theme_id_invalid'] as $skipped) {
            self::assertSame(
                'failure',
                ThemeUpdateAutoService::fleetOutcome(['mode' => 'batch', 'skipped' => $skipped]),
                $skipped . ' must be failure'
            );
        }
        // 未知返回（无 state 且无 recognized skipped）：绝不假报成功。
        self::assertSame('failure', ThemeUpdateAutoService::fleetOutcome(['mode' => 'batch']));
        self::assertSame('failure', ThemeUpdateAutoService::fleetOutcome(['mode' => 'unknown']));
    }

    /**
     * 关键边界：verify_failed_current 携带 check 但无 state——现网缺皮肤 CSS 是失败不是跳过，
     * fleet 退出码必须非零（head-pack 事故防线）。
     */
    public function testVerifyFailedCurrentWithCheckIsFailure(): void
    {
        self::assertSame('failure', ThemeUpdateAutoService::fleetOutcome([
            'mode' => 'batch',
            'skipped' => 'verify_failed_current',
            'check' => ['ok' => false, 'missing' => ['skin/x.css']],
        ]));
    }

    // ---------- Update.php 接线契约（source assertion 防回潮） ----------

    private function consoleSource(): string
    {
        $file = \dirname(__DIR__, 4) . '/Console/Theme/Update.php';
        $source = @\file_get_contents($file);
        self::assertIsString($source, 'Update.php unreadable: ' . $file);

        return $source;
    }

    public function testBareAutoRoutesToFleetLoopBeforeThemeRequirement(): void
    {
        $source = $this->consoleSource();
        // fleet 分支必须存在且在 requireThemeId 之前判空主题名——
        // 回潮形态「裸 auto 直接报错退出」会让部署卡播种步骤再次卡壳。
        $casePos = \strpos($source, "case 'auto':");
        $fleetCondPos = $casePos === false ? false : \strpos($source, "\$themeName === ''", $casePos);
        $fleetCallPos = \strpos($source, 'runFleetAuto($auto, $force, $dryRun)');
        $requirePos = $casePos === false ? false : \strpos($source, 'requireThemeId($themeName)', $casePos);
        self::assertNotFalse($casePos, 'auto case missing');
        self::assertNotFalse($fleetCondPos, 'bare-theme fleet branch missing in auto case');
        self::assertNotFalse($fleetCallPos, 'runFleetAuto call missing');
        self::assertNotFalse($requirePos, 'requireThemeId missing in auto case');
        self::assertLessThan(
            (int)$requirePos,
            (int)$fleetCondPos,
            'fleet branch must be evaluated before requireThemeId (bare auto must not error out)'
        );
    }

    public function testFleetLoopIsolatesPerThemeThrowable(): void
    {
        $source = $this->consoleSource();
        $methodPos = \strpos($source, 'function runFleetAuto(');
        self::assertNotFalse($methodPos, 'runFleetAuto method missing');
        $body = \substr($source, (int)$methodPos, 6000);
        // 逐主题隔离：单主题异常 catch 后 continue 不阻断其余主题（裁决「机械可执行」语义）。
        self::assertStringContainsString('catch (\Throwable', $body, 'fleet loop must catch per-theme Throwable');
        $catchPos = \strpos($body, 'catch (\Throwable');
        self::assertStringContainsString('continue;', (string)\substr($body, (int)$catchPos, 400), 'per-theme catch must continue the loop');
        // 聚合退出非零：任一 failure 抛 ConsoleException（播种落袋硬门）。
        self::assertStringContainsString('fleet-wide 收敛存在失败主题', $body, 'fleet aggregation must throw on any failure');
    }

    public function testFleetOutcomeIsSingleSourceOfClassification(): void
    {
        $source = $this->consoleSource();
        self::assertStringContainsString(
            'ThemeUpdateAutoService::fleetOutcome(',
            $source,
            'console fleet loop must classify via ThemeUpdateAutoService::fleetOutcome'
        );
    }
}
