<?php

declare(strict_types=1);

namespace Weline\Theme\Observer;

use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Service\ThemeDirectoryResolver;
use Weline\Theme\Service\ThemeHeadChromeCssPack;

/**
 * D-FW-06b（2026-11-28）overlay 链接服务时重钉。
 *
 * 缺陷链实证：overlay 包是 layout 作用域（layouts.<type> 叶分桶），但它在
 * assets-prefix.phtml 里发射——该片段被缓存进 **路由不变** 的
 * theme.head.assets.prefix.* 共享袋（resolveStorefrontHeadAssetsCacheKey 只按
 * 主题/语言/源指纹分键，无 layout/path 维）。于是「袋过期后第一个渲染者的
 * layoutType」被固化进共享袋，随后整站所有页面共用这份 overlay 链接，直到
 * 下一次过期重掷——实测 checkout/account/cart/products/PDP 共享同一 artifact
 * hash，且跨时间窗漂移（06:27 含 homepage 叶 vs 07:06 不含）。pin 写入与读取
 * 在请求内均正确（探针实证同 rid/ctx/fiber），错的是 **缓存层级**：layout 作用
 * 域内容进了路由不变容器。
 *
 * 修复形状：不重排缓存键（共享袋的存在意义就是跨路由摊销），改为在最终文档
 * 落地前（fetch_file_after，先于 FPC 写盘）按 **当前请求** 的 layoutType 重算
 * overlay 链接并原位重写。成本：pin 读取 + packCacheKey 命中 ≈ 亚毫秒；
 * artifact 内容寻址幂等，正确 layoutType 的产物第一次渲染后恒定命中文件。
 *
 * 锚点优先级：
 *   1. <!--weline:head-overlay-pack--> 占位注释（assets-prefix 新发射形状）；
 *   2. 退化兼容：已固化袋里的旧 overlay link 对（无占位符时代）——替换第一对、
 *      删除重复对；
 *   3. 两者皆无且本次解析有链接：插在 <!--weline:head-layout-assets--> 前，
 *      退化 </head> 前。
 *
 * 安全阀：本次解析返回 null（publish 失败/合并关闭/无叶）时 **保留烘焙态原文**
 * ——错 layout 的 CSS 仍含 common 叶，裸奔比错叶更伤转化；publish 恢复后自动
 * 自愈（下次解析非 null 即原位重写）。
 */
final class RebaseOverlayPackLink implements ObserverInterface
{
    /**
     * 测试专用：tri-state 覆盖新鲜链接解析。
     * false = 走真实 ObjectManager（生产路径）；null = 模拟解析失败；string = 固定链接。
     * @internal
     */
    public string|null|false $testFreshLink = false;

    private const PLACEHOLDER_PATTERN = '/<!--\s*weline:head-overlay-pack\s*-->/i';

    /**
     * 一对 overlay 链接：preload/blocking <link> 加紧邻的 <noscript> 回退（若有）。
     * data-weline-theme-overlay="1" 是两种发射形状（tryLinkHtml/tryPreloadLinkHtml）
     * 共有的稳定标记。
     */
    private const OVERLAY_PAIR_PATTERN
        = '/<link\b[^>]*\bdata-weline-theme-overlay=["\']1["\'][^>]*>'
        . '(?:\s*<noscript\b[^>]*>\s*<link\b[^>]*\bdata-weline-theme-overlay=["\']1["\'][^>]*>\s*<\/noscript\s*>)?/is';

    /**
     * D-FW-06b 部署快照漂移守卫（2026-11-28 生产实证 e554 全站 500）：
     * probeArmed/probeLog 是 ThemeDirectoryResolver 的后加取证方法，部署快照
     * 上的 resolver 可能没有它们——裸调用是 Error 级 fatal，且在 fetch_file_after
     * 上每请求必死 = 全站 500。探针是纯取证设施：方法缺失时静默跳过，
     * 重钉本体必须照常执行。进程内缓存一次判定；连判定本身也包 try——
     * 探针在结构上绝不允许弄坏请求。
     */
    private static function probesAvailable(): bool
    {
        static $available = null;
        if ($available === null) {
            try {
                $available = \method_exists(ThemeDirectoryResolver::class, 'probeArmed')
                    && \method_exists(ThemeDirectoryResolver::class, 'probeLog');
            } catch (\Throwable) {
                $available = false;
            }
        }

        return $available;
    }

    /**
     * 取证探针发射（取证后随探针体系一并评估保留）。三重保险：方法存在 →
     * 已布控 → 发射本体 try/catch。任一环节不满足即静默跳过。
     */
    private static function probeEmit(string $event, array $data): void
    {
        try {
            if (!self::probesAvailable() || !ThemeDirectoryResolver::probeArmed()) {
                return;
            }
            ThemeDirectoryResolver::probeLog($event, \array_merge([
                'rid' => (string)(\Weline\Framework\Runtime\RequestContext::getId() ?? ''),
                'uri' => (string)(\w_env('request.uri', '') ?? ''),
                'pid' => \getmypid(),
            ], $data));
        } catch (\Throwable) {
        }
    }

    public function execute(Event &$event): void
    {
        $probe = static function (string $stage, array $extra = []): void {
            self::probeEmit('rebase_gate', \array_merge(['stage' => $stage], $extra));
        };
        $probe('entry');
        $html = (string)$event->getData('content');
        if ($html === '' || \stripos($html, '</head>') === false) {
            $probe('exit_no_head', ['bytes' => \strlen($html)]);
            return;
        }
        try {
            $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            if ($request->isBackend() || $request->isApiBackend()) {
                $probe('exit_backend');
                return;
            }
        } catch (\Throwable) {
            // Request 缺失（CLI 测试/非常规传输层）时放行：后台文档不含 overlay
            // 标记与占位符，会被下面的 head 段标记门拦下，放行不会污染后台输出。
        }

        $headEnd = \stripos($html, '</head>');
        $head = \substr($html, 0, (int)$headEnd);
        $rest = \substr($html, (int)$headEnd);
        // head 之外不动：overlay 链接只可能活在 head 段，body 误匹配（如文档示例
        // 代码）绝不许重写。
        // 「无 overlay 标记但有布局资产锚点」= 烘焙时 publish 失败留下的残缺头，
        // 属于自愈插补的合法目标（合并关闭时 fresh 解析为 null，不会误入）。
        if (!\str_contains($head, 'data-weline-theme-overlay')
            && \preg_match(self::PLACEHOLDER_PATTERN, $head) !== 1
            && \preg_match('/<!--\s*weline:head-layout-assets\s*-->/i', $head) !== 1) {
            $probe('exit_no_markers', ['head_bytes' => \strlen($head)]);
            return;
        }

        $preferPreload = $this->headUsesPreloadOverlay($head);
        $fresh = $this->resolveFreshOverlayLink($preferPreload);
        if ($fresh === null) {
            $probe('exit_null_fresh');
            return;
        }

        $rebased = $this->rebase($head, $fresh);
        if ($rebased === $head) {
            $probe('exit_unchanged', ['fresh_sha' => \substr(\sha1($fresh), 0, 12)]);
            return;
        }
        $probe('rebased_write', ['fresh_sha' => \substr(\sha1($fresh), 0, 12)]);
        self::probeEmit('overlay_link_rebased', [
            'fresh_hash' => \substr(\sha1($fresh), 0, 12),
            'had_placeholder' => \preg_match(self::PLACEHOLDER_PATTERN, $head) === 1,
        ]);
        $event->setData('content', $rebased . $rest);
    }

    /**
     * 当前请求的 overlay 链接；null = 不触碰烘焙态（publish 失败/合并关闭/无叶）。
     */
    private function headUsesPreloadOverlay(string $head): bool
    {
        if (\preg_match_all('/<link\b[^>]*data-weline-theme-overlay=["\']1["\'][^>]*>/i', $head, $m) < 1) {
            return false;
        }
        foreach ($m[0] as $tag) {
            if (\preg_match('/\brel=["\']preload["\']/i', $tag) === 1) {
                return true;
            }
        }

        return false;
    }

    private function resolveFreshOverlayLink(bool $preferPreload = false): ?string
    {
        if ($this->testFreshLink !== false) {
            return $this->testFreshLink;
        }
        if ($preferPreload
            && \class_exists(ThemeHeadChromeCssPack::class)
            && \method_exists(ThemeHeadChromeCssPack::class, 'tryPreloadLinkHtml')
            && \defined(ThemeHeadChromeCssPack::class . '::PACK_OVERLAY')) {
            try {
                /** @var ThemeHeadChromeCssPack $pack */
                $pack = ObjectManager::getInstance(ThemeHeadChromeCssPack::class);
                return $pack->tryPreloadLinkHtml('frontend', ThemeHeadChromeCssPack::PACK_OVERLAY, [
                    'include_disk' => false,
                    'include_theme_overlay' => true,
                ]);
            } catch (\Throwable) {
                return null;
            }
        }
        try {
            // 部署快照漂移守卫：pack 类/方法/常量在快照上缺失或不同形态时
            // 返回 null = 保留烘焙态原文（安全阀语义，与 publish 失败同通道）。
            // 类名引用经 use 是惰性的不会 fatal，但常量访问会——先显式探测。
            if (!\class_exists(ThemeHeadChromeCssPack::class)
                || !\method_exists(ThemeHeadChromeCssPack::class, 'tryLinkHtml')
                || !\defined(ThemeHeadChromeCssPack::class . '::PACK_OVERLAY')) {
                return null;
            }
            /** @var ThemeHeadChromeCssPack $pack */
            $pack = ObjectManager::getInstance(ThemeHeadChromeCssPack::class);
            return $pack->tryLinkHtml('frontend', ThemeHeadChromeCssPack::PACK_OVERLAY, [
                'include_disk' => false,
                'include_theme_overlay' => true,
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    private function rebase(string $head, string $fresh): string
    {
        $hasPlaceholder = \preg_match(self::PLACEHOLDER_PATTERN, $head) === 1;

        // 先摘除全部烘焙态 overlay 链接对（位置无关），随后一次性写回新鲜链接。
        \preg_match_all(self::OVERLAY_PAIR_PATTERN, $head, $matches, \PREG_OFFSET_CAPTURE);
        $stripped = \preg_replace(self::OVERLAY_PAIR_PATTERN, '', $head);
        if (!\is_string($stripped)) {
            return $head;
        }

        if ($hasPlaceholder) {
            // preg replacement 字符串会把 $ 解释成反向引用——链接 URL 安全起见走 callback。
            $out = \preg_replace_callback(
                self::PLACEHOLDER_PATTERN,
                static fn(): string => $fresh,
                $stripped,
                1,
            );
            return \is_string($out) ? $out : $head;
        }

        if ($matches[0] !== []) {
            // 无占位符的旧袋：原位重写——把新鲜链接放回第一对烘焙链接的位置。
            $firstOffset = (int)$matches[0][0][1];
            return \substr($stripped, 0, $firstOffset) . $fresh . \substr($stripped, $firstOffset);
        }

        // 链接与占位符都不存在（bag 烘焙时 publish 失败留下的无 overlay 头）：
        // 补插在布局资产锚点前，退化 </head> 前。
        if (\preg_match('/<!--\s*weline:head-layout-assets\s*-->/i', $stripped, $m, \PREG_OFFSET_CAPTURE) === 1) {
            $pos = (int)$m[0][1];
            return \substr($stripped, 0, $pos) . $fresh . "\n" . \substr($stripped, $pos);
        }

        return $stripped . $fresh;
    }
}
