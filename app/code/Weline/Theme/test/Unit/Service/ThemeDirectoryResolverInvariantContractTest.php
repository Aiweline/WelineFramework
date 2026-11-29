<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * D-FW-03+ 收口契约（2026-11-27）：weline_theme_area_directories durable 池必须
 * 携带读侧载荷不变量 + 空心链成员写前治愈。
 *
 * 背景：D-FW-02 链守卫（读侧自包含不变量 + 写侧 id/path 守卫）落地后，
 * theme_layout_source_override_violation 仍在 theme:update -f 复发 3 次（#3/#4/#5）。
 * 链池读侧自愈 ⇒ 存活 writer 写的必是本池载荷：空心输入对象（有 id 无 path，
 * 共享单例被同进程 reset()->load() 改写或手工 new+setId）经 buildAreaDirectories
 * 静默丢层固化为「无 theme 层」载荷，TTL 1h durable，cache:flush 不碰。
 *
 * 本契锁定死三层防线不得回退：
 *   1. 链成员进 area 过滤器之前必须经 healHollowTheme 强制重载治愈；
 *   2. getAreaDirectories 必须在 serve 路径执行载荷不变量校验；
 *   3. 命中污染必须跨代次清除 + 捕获 writer 证据，且回灌路径不回写缓存。
 */
final class ThemeDirectoryResolverInvariantContractTest extends TestCase
{
    private function source(): string
    {
        return (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Service/ThemeDirectoryResolver.php'
        );
    }

    public function testHealRunsBeforeAreaDirectoryFilter(): void
    {
        $src = $this->source();
        $healLoopPos = \strpos($src, '$chain[$i] = $this->healHollowTheme($chainTheme);');
        $filterPos = \strpos($src, 'fn(WelineTheme $chainTheme): bool => $this->themeHasAreaDirectory($chainTheme, $normalizedArea)');
        self::assertNotFalse($healLoopPos, 'chain heal loop missing');
        self::assertNotFalse($filterPos, 'area directory filter missing');
        // 治愈必须先于过滤：空壳成员过不了 themeHasAreaDirectory，
        // 先过滤后治愈等于治愈永远轮不到真正需要它的成员。
        self::assertLessThan($filterPos, $healLoopPos);
    }

    public function testEmptyChainFallbackHealsInputTheme(): void
    {
        $src = $this->source();
        // 过滤后空链回退 [$theme] 的分支必须同样治愈输入对象——
        // 输入空壳正是这条分支把空壳喂给 buildAreaDirectories 的通道。
        self::assertStringContainsString('$chain = [$this->healHollowTheme($theme)];', $src);
    }

    public function testServePathValidatesPayloadInvariant(): void
    {
        $src = $this->source();
        $servePos = \strpos($src, "self::probeLog('area_directories_served'");
        self::assertNotFalse($servePos);
        // 不变量校验必须紧跟 serve 之后、return 之前。
        $window = \substr($src, $servePos, 2400);
        self::assertStringContainsString('payloadSatisfiesThemeInvariant', $window);
        self::assertStringContainsString('area_directories_invariant_violation', $window);
        // 命中必须跨代次清除：bump 代次救不了已落盘的污染件（同代次键依旧可读）。
        self::assertStringContainsString('forgetPolicyAcrossGenerations', $window);
    }

    public function testViolationRebuildDoesNotWriteBackWithinSameRequest(): void
    {
        $src = $this->source();
        $servePos = \strpos($src, "self::probeLog('area_directories_served'");
        self::assertNotFalse($servePos);
        $window = \substr($src, $servePos, 2400);
        // 违规分支的重建必须是裸 buildAreaDirectories 直返（不回写池）——
        // 清除与回写同请求竞态会把可疑载荷再固化一次。只允许 miss 一次。
        self::assertStringContainsString('return $this->buildAreaDirectories($area, $theme);', $window);
        $violationBranch = \substr($window, (int)\strpos($window, 'payloadSatisfiesThemeInvariant'));
        self::assertStringNotContainsString('rememberPolicy(', \substr($violationBranch, 0, 900));
    }

    public function testHollowHealCapturesWriterEvidence(): void
    {
        $src = $this->source();
        // 治愈动作本身就是 writer 存在的证据：attempt/healed/unhealable 三态必须留痕，
        // writer 捕获依赖这些事件而非事后推断。
        self::assertStringContainsString("'hollow_theme_heal_attempt'", $src);
        self::assertStringContainsString("'hollow_theme_healed'", $src);
        self::assertStringContainsString("'hollow_theme_unhealable'", $src);
        // 治愈必须用干净实例（ObjectManager::make），禁止共享单例二次受害。
        self::assertStringContainsString('ObjectManager::make(WelineTheme::class)', $src);
    }

    public function testInvariantTreatsHollowInputAsViolation(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function payloadSatisfiesThemeInvariant');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 1600);
        // 空壳输入（有 id 无 path）必须判违规：空壳产出的任何载荷都不可信。
        // 空心判定必须走 themeIsHollow（raw data），禁用 getPath()——其末行
        // App::Env('theme')['path'] 兜底会把空壳伪装成指向 Default 模块树的非空 path。
        self::assertStringContainsString('$this->themeIsHollow($theme)', $body);
        // 骨架主题（盘上确无该区域目录）缺 theme 层是合法回退，不得误杀。
        self::assertStringContainsString('themeHasAreaDirectory($theme, $area)', $body);
    }

    public function testHollowDetectionUsesRawDataNotGetPath(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function themeIsHollow');
        self::assertNotFalse($mPos, 'themeIsHollow helper missing');
        // 截取到函数体结束（首个 4 空格缩进收尾大括号），避免扫到下一个方法的 docblock。
        $rest = \substr($src, $mPos);
        $endPos = \strpos($rest, "\n    }\n");
        $body = $endPos !== false ? \substr($rest, 0, $endPos) : \substr($rest, 0, 900);
        // 必须读 raw data 字段，禁止 getPath()——Env 兜底伪装通道（2026-11-27 实证：
        // Env::getInstance()->getConfig('theme') 是 boot 种入的完整 Default 行，
        // 空壳 getPath() 因此返回 Default 模块树路径，「看起来」一切正常）。
        self::assertStringContainsString("\$theme->getData('path')", $body);
        self::assertStringNotContainsString('getPath()', $body);
        // 模块默认主题行（module_name=Weline_Theme）不靠 path 字段，不得误判空壳。
        self::assertStringContainsString("'Weline_Theme'", $body);
    }

    public function testUnhealableHollowLayerDroppedFromPayload(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function buildAreaDirectories');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 2200);
        // 幽灵层实证通道：空壳成员若进载荷会变成「theme:<id> 层指向模块树」，
        // layer_key 形式正确但实体全是模块源——solidify violation 复发 #3/#4/#5 的
        // 写入通道。unhealable 空壳必须整条丢弃并留痕，绝不允许落进载荷。
        self::assertStringContainsString('$this->themeIsHollow($layerTheme)', $body);
        self::assertStringContainsString("'hollow_layer_dropped'", $body);
    }

    public function testInvariantValidatesLayerPathConsistency(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function payloadSatisfiesThemeInvariant');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 2400);
        // 形态2 校验：theme:<id> 层路径必须落在该主题真实基树下（base+DS 前缀判，
        // 兄弟主题 han/hanfu 不得互相前缀命中）。
        self::assertStringContainsString('$expectedBase . DS', $body);
    }

    public function testInputThemeHealedAtEntryToAvoidPurgeLivelock(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'public function getAreaDirectories');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 1200);
        // 输入对象必须在缓存键/不变量之前治愈：可治愈空壳若直进校验会每请求触发
        // 「违规→清除→重建」活锁（载荷健康，仅输入空壳）。
        self::assertStringContainsString('$theme = $this->healHollowTheme($theme);', $body);
    }

    public function testHealUsesForceReloadToBypassMemoMiss(): void
    {
        $src = $this->source();
        $mPos = \strpos($src, 'private function healHollowTheme');
        self::assertNotFalse($mPos);
        $body = \substr($src, $mPos, 1400);
        // 治愈必须 forceReload 直击数据库：被治愈的正是 memo/identity-map 投毒，
        // 走 memo 的 load 会把 LOAD_MEMO_MISS 原样再喂回来（永真 hollow）。
        self::assertStringContainsString('$fresh->load($id, null, true);', $body);
    }
}
