<?php

declare(strict_types=1);

namespace Weline\Theme\Test\Unit\Observer;

use PHPUnit\Framework\TestCase;
use Weline\Framework\Event\Event;
use Weline\Theme\Observer\RebaseOverlayPackLink;

/**
 * D-FW-06b 重钉器单元行为：烘焙态 overlay 链接对/占位符/缺失三形态的原位重写。
 *
 * 新鲜链接解析依赖 ObjectManager+缓存栈，这里用反射把 fresh 解析替换为固定值，
 * 只测 HTML 重写语义（这正是路由不变袋错配的攻击面）。
 */
final class RebaseOverlayPackLinkTest extends TestCase
{
    private function makeObserver(string $fresh): RebaseOverlayPackLink
    {
        $observer = new RebaseOverlayPackLink();
        $observer->testFreshLink = $fresh;
        return $observer;
    }

    private function fire(RebaseOverlayPackLink $observer, string $html): string
    {
        $realEvent = new Event();
        $realEvent->setData('content', $html);
        $observer->execute($realEvent);

        return (string)$realEvent->getData('content');
    }

    public function testBakedPairReplacedInSituWithFreshLink(): void
    {
        $baked = '<link rel="preload" as="style" href="/static/x/staleAAA.css" data-weline-theme-head-pack="overlay" data-weline-theme-overlay="1" onload="x">'
            . '<noscript><link rel="stylesheet" href="/static/x/staleAAA.css" data-weline-theme-head-pack="overlay" data-weline-theme-overlay="1"></noscript>';
        $fresh = '<link rel="preload" as="style" href="/static/x/freshBBB.css" data-weline-theme-head-pack="overlay" data-weline-theme-overlay="1" onload="x">'
            . '<noscript><link rel="stylesheet" href="/static/x/freshBBB.css" data-weline-theme-head-pack="overlay" data-weline-theme-overlay="1"></noscript>';
        $html = '<html><head><meta charset="utf-8">' . $baked . '<script src="/a.js"></script></head><body>body</body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertStringContainsString('freshBBB.css', $out);
        self::assertStringNotContainsString('staleAAA.css', $out);
        // 原位：链接必须在 meta 之后、script 之前。
        self::assertLessThan(\strpos($out, '<script src="/a.js"'), \strpos($out, 'freshBBB.css'));
        self::assertGreaterThan(\strpos($out, '<meta charset="utf-8">'), \strpos($out, 'freshBBB.css'));
        // 恰好一对。
        self::assertSame(1, \substr_count($out, 'data-weline-theme-overlay="1" onload'));
    }

    public function testPlaceholderIsAnchorWhenPresent(): void
    {
        $fresh = '<link rel="preload" as="style" href="/static/x/freshBBB.css" data-weline-theme-overlay="1" onload="x">';
        $html = '<html><head><meta charset="utf-8"><!--weline:head-overlay-pack--><!--weline:head-layout-assets--></head><body></body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertStringContainsString('freshBBB.css', $out);
        self::assertStringNotContainsString('weline:head-overlay-pack', $out);
        self::assertLessThan(\strpos($out, 'weline:head-layout-assets'), \strpos($out, 'freshBBB.css'));
    }

    public function testMissingLinkIsInsertedBeforeLayoutAssetsMarker(): void
    {
        $fresh = '<link rel="preload" as="style" href="/static/x/freshBBB.css" data-weline-theme-overlay="1" onload="x">';
        $html = '<html><head><meta charset="utf-8"><!--weline:head-layout-assets--></head><body></body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertStringContainsString('freshBBB.css', $out);
        self::assertLessThan(\strpos($out, 'weline:head-layout-assets'), \strpos($out, 'freshBBB.css'));
    }

    public function testBodyOutsideHeadNeverTouched(): void
    {
        $fresh = '<link rel="preload" as="style" href="/static/x/freshBBB.css" data-weline-theme-overlay="1" onload="x">';
        // body 里出现 overlay 标记（文档示例/注释）不得被重写。
        $html = '<html><head><meta charset="utf-8"></head><body><link data-weline-theme-overlay="1" href="/static/x/staleAAA.css"></body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        // head 段无 overlay/无占位符 → 整体不动。
        self::assertSame($html, $out);
    }

    public function testNoHeadTagSkips(): void
    {
        $fresh = '<link data-weline-theme-overlay="1" href="/x.css">';
        $html = '<div>fragment without head</div>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertSame($html, $out);
    }

    public function testNullFreshKeepsBakedStateUntouched(): void
    {
        // fresh 为 null（publish 失败）时烘焙态原文保留——错叶好过裸奔。
        $baked = '<link rel="preload" as="style" href="/static/x/staleAAA.css" data-weline-theme-overlay="1" onload="x">';
        $html = '<html><head><meta charset="utf-8">' . $baked . '</head><body></body></html>';

        $observer = new RebaseOverlayPackLink();
        // 不注入 testFreshLink：resolveFreshOverlayLink 走真实 ObjectManager，
        // CLI 测试上下文里 publish 必失败返回 null —— 这正是要测的形态。
        $out = $this->fire($observer, $html);

        self::assertSame($html, $out);
    }

    public function testDuplicatePairsCollapsed(): void
    {
        // 路由不变袋 + 页面袋叠印导致同一 head 出现两对 overlay 链接时的自愈。
        $pair = static fn(string $hash): string => '<link rel="preload" as="style" href="/static/x/' . $hash . '.css" data-weline-theme-overlay="1" onload="x">'
            . '<noscript><link rel="stylesheet" href="/static/x/' . $hash . '.css" data-weline-theme-overlay="1"></noscript>';
        $fresh = $pair('freshBBB');
        $html = '<html><head><meta charset="utf-8">' . $pair('staleAAA') . $pair('staleCCC') . '</head><body></body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertStringNotContainsString('staleAAA', $out);
        self::assertStringNotContainsString('staleCCC', $out);
        self::assertSame(1, \substr_count($out, 'onload="x">'));
    }

    /**
     * D-FW-06b 部署快照漂移加固契约（2026-11-28 生产实证 e554 全站 500）：
     * 快照上的 ThemeDirectoryResolver 没有 probeArmed/probeLog（取证方法后加、
     * resolver 本体不在补丁清单里）。裸调用 = Error fatal × fetch_file_after 每请求
     * = 全站 500。契约：探针调用必须全部经过 method_exists 守卫的 probeEmit 通道，
     * 且守卫判定本身也包 try——探针在结构上绝不允许弄坏请求。
     */
    public function testProbeCallsAreGuardedByMethodExistsContract(): void
    {
        $source = (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Observer/RebaseOverlayPackLink.php'
        );

        // 守卫存在且以 method_exists 双判定 probeArmed+probeLog。
        self::assertStringContainsString('function probesAvailable(', $source);
        self::assertStringContainsString(
            "\\method_exists(ThemeDirectoryResolver::class, 'probeArmed')",
            $source,
        );
        self::assertStringContainsString(
            "\\method_exists(ThemeDirectoryResolver::class, 'probeLog')",
            $source,
        );
        // 发射通道单一化：全部经 probeEmit，probeEmit 自身整体 try/catch。
        self::assertStringContainsString('function probeEmit(', $source);
        self::assertMatchesRegularExpression(
            '/function probeEmit\([^)]*\)[^{]*\{[\s\S]{0,200}?try \{/s',
            $source,
        );
        // 禁止出现绕过守卫的裸静态调用（execute 体内直接 ::probeArmed/::probeLog）。
        $executeBody = \substr($source, (int)\strpos($source, 'public function execute'));
        $executeBody = \substr($executeBody, 0, (int)\strpos($executeBody, 'private function resolveFreshOverlayLink'));
        self::assertDoesNotMatchRegularExpression(
            '/(?<!probesAvailable\(\)\s*\|\|\s*)!ThemeDirectoryResolver::probeArmed\(\)/',
            $executeBody,
        );
        self::assertStringNotContainsString(
            'ThemeDirectoryResolver::probeLog(',
            \str_replace('self::probeEmit(', '', $executeBody),
        );
    }

    /**
     * pack 侧降级契约：快照上的 ThemeHeadChromeCssPack 缺类/缺方法/缺常量时
     * 返回 null = 保留烘焙态（安全阀语义与 publish 失败同通道）。
     */
    public function testPackAbsenceDegradesToNullContract(): void
    {
        $source = (string)\file_get_contents(
            BP . 'app/code/Weline/Theme/Observer/RebaseOverlayPackLink.php'
        );

        self::assertStringContainsString('\\class_exists(ThemeHeadChromeCssPack::class)', $source);
        self::assertStringContainsString(
            "\\method_exists(ThemeHeadChromeCssPack::class, 'tryPreloadLinkHtml')",
            $source,
        );
        self::assertStringContainsString(
            "\\defined(ThemeHeadChromeCssPack::class . '::PACK_OVERLAY')",
            $source,
        );
        // 守卫不满足时 return null（而非继续触碰常量/实例化）。
        self::assertMatchesRegularExpression(
            '/!\s*\\\\defined\(ThemeHeadChromeCssPack::class \. \'::PACK_OVERLAY\'\)\s*\)\s*\{\s*return null;/s',
            $source,
        );
    }

    public function testProbesUnarmedOrAbsentNeverBlockRebase(): void
    {
        // 行为层验证：探针未布控（/tmp/dfw02-probe-armed 不存在=测试默认环境）
        // 或方法缺失时，重钉本体照常执行——这正是 e554 快照上必须成立的形态。
        $fresh = '<link rel="preload" as="style" href="/static/x/freshBBB.css" data-weline-theme-overlay="1" onload="x">';
        $html = '<html><head><meta charset="utf-8"><link rel="preload" as="style" href="/static/x/staleAAA.css" data-weline-theme-overlay="1" onload="x"></head><body></body></html>';

        $observer = $this->makeObserver($fresh);
        $out = $this->fire($observer, $html);

        self::assertStringContainsString('freshBBB.css', $out);
        self::assertStringNotContainsString('staleAAA.css', $out);
    }
}
