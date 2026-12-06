<?php

declare(strict_types=1);

namespace Weline\Theme\Service\LayoutEntity;

use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\Manager\ObjectManager;
use Weline\Theme\Api\Version\ThemeVersionIdentity;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Service\ThemeContextService;
use Weline\Widget\Cache\WidgetOutputCache;

/**
 * Storefront safety net when solidify falls back to the source layout template.
 *
 * Pure-PHTML bake is the steady path. While RequestSolidifyGate forces the original
 * template (async rebake / missing derived), declaration placeholders must not remain
 * customer-visible, and required Filters inventory must still render.
 *
 * Owning: Theme mechanism. Does not replace bake; never runs as the steady path when
 * a solidified controller template was selected and Filters are already present.
 */
final class RequiredFilterSlotFallbackInjector
{
    private const FILTER_SLOTS = ['list-filters', 'category-filters'];
    private const FALLBACK_WIDGET_TTL = 300;

    /** @var array<string, string> */
    private static array $widgetKeyMemo = [];

    public function ensure(string $html): string
    {
        if ($html === '') {
            return $html;
        }
        // Editor canvas may still render Product source layouts (declaration
        // placeholders) when draft bake is not selected; after theme-switch
        // solidify the canvas must not keep 「由 Filters 部件默认注入」.

        $needs = false;
        foreach (self::FILTER_SLOTS as $slotId) {
            if ($this->slotNeedsFilters($html, $slotId)) {
                $needs = true;
                break;
            }
        }
        if (!$needs) {
            // Still drop orphan declaration placeholders when Filters already rendered.
            return $this->stripDeclarationPlaceholdersWhenFiltersPresent($html);
        }

        foreach (self::FILTER_SLOTS as $slotId) {
            if (!$this->slotNeedsFilters($html, $slotId)) {
                continue;
            }
            $widgetHtml = $this->renderFiltersWidget($slotId);
            if ($widgetHtml === '') {
                // Last resort: never show "由 Filters 部件默认注入" to customers.
                $html = $this->stripDeclarationPlaceholder($html, $slotId);
                continue;
            }
            $html = $this->replaceOrAppendInSlot($html, $slotId, $widgetHtml);
        }

        return $this->stripDeclarationPlaceholdersWhenFiltersPresent($html);
    }

    private function slotNeedsFilters(string $html, string $slotId): bool
    {
        if (!$this->htmlMentionsSlot($html, $slotId)) {
            return false;
        }
        if ($this->slotHasFiltersWidget($html, $slotId)) {
            return false;
        }

        return $this->slotHasDeclarationPlaceholder($html, $slotId)
            || $this->slotInnerLooksEmpty($html, $slotId);
    }

    private function htmlMentionsSlot(string $html, string $slotId): bool
    {
        return str_contains($html, 'data-slot-id="' . $slotId . '"')
            || str_contains($html, "data-slot-id='" . $slotId . "'")
            || str_contains($html, 'data-wslot="' . $slotId . '"')
            || str_contains($html, "data-wslot='" . $slotId . "'")
            || str_contains($html, 'id="' . $slotId . '"')
            || str_contains($html, 'data-placeholder="' . $slotId . '"')
            || preg_match('/<w:slot\b[^>]*\bid\s*=\s*["\']' . preg_quote($slotId, '/') . '["\']/i', $html) === 1;
    }

    private function slotHasFiltersWidget(string $html, string $slotId): bool
    {
        // Prefer scoped check: widget wrapper bound to this slot.
        if (preg_match(
            '/data-slot-id\s*=\s*["\']' . preg_quote($slotId, '/') . '["\'][^>]*>[\s\S]{0,12000}?data-widget-code\s*=\s*["\']category-filters["\']/i',
            $html
        ) === 1) {
            return true;
        }
        if (str_contains($html, 'data-testid="storefront-filters-panel"')
            && str_contains($html, 'data-widget-code="category-filters"')
        ) {
            // Page already has Filters somewhere — treat as satisfied for XOR strip.
            return true;
        }

        return false;
    }

    private function slotHasDeclarationPlaceholder(string $html, string $slotId): bool
    {
        return str_contains($html, 'data-placeholder="' . $slotId . '"')
            || str_contains($html, "data-placeholder='" . $slotId . "'")
            || (str_contains($html, '由 Filters 部件默认注入') && $this->htmlMentionsSlot($html, $slotId));
    }

    private function slotInnerLooksEmpty(string $html, string $slotId): bool
    {
        if (preg_match(
            '/data-slot-id\s*=\s*["\']' . preg_quote($slotId, '/') . '["\'][^>]*>([\s\S]*?)<\/div>/i',
            $html,
            $m
        ) !== 1) {
            return false;
        }
        $inner = trim(strip_tags((string)$m[1]));
        $inner = preg_replace('/\s+/u', '', $inner) ?? $inner;

        return $inner === '' || str_contains((string)$m[1], '由 Filters 部件默认注入');
    }

    private function renderFiltersWidget(string $slotId): string
    {
        // D-FW-B（2026-11-28）：目录页无缓存整目录 SSR 是 fetch_file_after 主成本之一。
        // 与隔壁 RequiredDefaultInjectionRuntimeSafetyNet 同构——WidgetOutputCache::remember
        // 300s，key memo 按 slot+theme+路径+环境哈希（lang/currency/website 隔离）。
        //
        // 路径维度是硬正确性（同族修复 2026-11-28 二轮）：category-filters.phtml 的
        // 输出按请求路径分化——`#(?:^|/)category/(.+)$#` 提取类目 → resolveListingOffers
        // 按类目拉 offers → buildPanel 部门高亮/属性面/价格桶全类目相关。没有路径段，
        // /category/tang 先填的叶会在 300s 内串给 /category/song 的 fallback。
        $pathSeg = $this->requestPathSegment();
        $themeId = 0;
        try {
            $themeId = (int)(ThemeData::getCurrentTheme()?->getId() ?? 0);
        } catch (\Throwable) {
            $themeId = 0;
        }
        if ($themeId < 1) {
            try {
                $themeId = (int)ObjectManager::getInstance(ThemeContextService::class)
                    ->resolveTheme('frontend', null, true)?->getId();
            } catch (\Throwable) {
                $themeId = 0;
            }
        }

        $render = function () use ($slotId, $themeId): string {
            return $this->renderFiltersWidgetUncached($slotId, $themeId);
        };

        $cacheKey = '';
        try {
            $memoKey = $slotId . '|' . $themeId . '|' . $pathSeg . '|' . KeyBuilder::environmentHash();
            if (!isset(self::$widgetKeyMemo[$memoKey])) {
                if (\count(self::$widgetKeyMemo) >= 256) {
                    self::$widgetKeyMemo = [];
                }
                self::$widgetKeyMemo[$memoKey] = WidgetOutputCache::buildKey([
                    'identity' => 'category-filters|' . $slotId . '|' . $pathSeg . '|fallback-injection',
                    'node_uid' => 'fallback-filters-' . $slotId,
                    'theme_id' => $themeId,
                    'layout' => 'fallback-injection',
                ], []);
            }
            $cacheKey = self::$widgetKeyMemo[$memoKey];
        } catch (\Throwable) {
            $cacheKey = '';
        }

        if ($cacheKey === '') {
            return $render();
        }

        try {
            $html = WidgetOutputCache::remember(self::FALLBACK_WIDGET_TTL, $cacheKey, $render);
        } catch (\Throwable) {
            return $render();
        }

        return $this->restampWidgetUid($html);
    }

    private function renderFiltersWidgetUncached(string $slotId, int $themeId): string
    {
        try {
            /** @var ThemeLayoutEntityWidgetRenderer $renderer */
            $renderer = ObjectManager::getInstance(ThemeLayoutEntityWidgetRenderer::class);
            $entry = [
                'node_uid' => 'fallback-filters-' . $slotId,
                'widget_module' => 'Weline_Filters',
                'widget_code' => 'category-filters',
                'widget_type' => 'sidebar',
                'is_active' => true,
                'slot_id' => $slotId,
                'config' => [],
                'source' => 'default_injection_fallback',
            ];
            $identity = $themeId > 0
                ? ThemeVersionIdentity::fromArray([
                    'theme_id' => $themeId,
                    'canonical_scope' => 'default.default.default',
                    'store_mode' => 'normal',
                    'area' => 'frontend',
                    'theme_version_id' => 0,
                    'mode' => 'formal',
                    'content_revision' => 0,
                ])
                : null;

            return trim($renderer->renderResolved($entry, [], [], $identity));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 缓存 key 的路径维度：与 category-filters.phtml 的请求路径解析链逐字节对齐
     * （WELINE_ORIGIN_REQUEST_URI → REQUEST_URI → getUri → parse path → 小写 trim）。
     * 模板消费什么路径，key 就按什么路径分叶——离线/CLI 取不到路径时退化为 'nouri'
     * 常量段（无请求上下文的渲染共享一叶，与无路径可分的渲染语义一致）。
     */
    private function requestPathSegment(): string
    {
        try {
            /** @var \Weline\Framework\Http\Request $request */
            $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            $uri = (string)(
                $request->getServer('WELINE_ORIGIN_REQUEST_URI')
                ?: $request->getServer('REQUEST_URI')
                ?: $request->getUri()
                ?: ''
            );
        } catch (\Throwable) {
            $uri = '';
        }
        $path = \strtolower(\trim(\str_replace('\\', '/', (string)(\parse_url($uri, \PHP_URL_PATH) ?: '')), '/'));
        if ($path === '') {
            return 'nouri';
        }

        return 'p' . \substr(\sha1($path), 0, 12);
    }

    /**
     * 缓存复用的部件体必须重 stamping data-uid——同一 uid 跨实例复用会让 JS
     * querySelector 绑错节点（SafetyNet 同 idiom）。
     */
    private function restampWidgetUid(string $html): string
    {
        if ($html === '' || !str_contains($html, 'data-uid=')) {
            return $html;
        }
        $nonce = \bin2hex(\random_bytes(4));
        $replaced = \preg_replace_callback(
            '/data-uid="([^"]*?)-[0-9a-f]{8}"/',
            static fn(array $m): string => 'data-uid="' . $m[1] . '-' . $nonce . '"',
            $html,
        );

        return \is_string($replaced) ? $replaced : $html;
    }

    private function replaceOrAppendInSlot(string $html, string $slotId, string $widgetHtml): string
    {
        $quoted = preg_quote($slotId, '/');
        // Replace declaration placeholder block first.
        $html = preg_replace(
            '/<(div|span|aside|section)\b[^>]*\bdata-placeholder\s*=\s*(["\'])' . $quoted . '\2[^>]*>.*?<\/\1\s*>/is',
            $widgetHtml,
            $html,
            1
        ) ?? $html;

        if (str_contains($html, $widgetHtml)) {
            return $html;
        }

        // Append before closing published slot / wrapper when placeholder missing.
        $html2 = preg_replace(
            '/(<div\b[^>]*\bdata-slot-id\s*=\s*(["\'])' . $quoted . '\2[^>]*>)/i',
            '$1' . $widgetHtml,
            $html,
            1
        );
        if (is_string($html2) && $html2 !== $html) {
            return $html2;
        }

        return $html;
    }

    private function stripDeclarationPlaceholder(string $html, string $slotId): string
    {
        $quoted = preg_quote($slotId, '/');

        return preg_replace(
            '/<(div|span|aside|section)\b[^>]*\bdata-placeholder\s*=\s*(["\'])' . $quoted . '\2[^>]*>.*?<\/\1\s*>/is',
            '',
            $html
        ) ?? $html;
    }

    private function stripDeclarationPlaceholdersWhenFiltersPresent(string $html): string
    {
        if (!str_contains($html, 'data-widget-code="category-filters"')
            && !str_contains($html, "data-widget-code='category-filters'")
            && !str_contains($html, 'data-testid="storefront-filters-panel"')
        ) {
            return $html;
        }
        foreach (self::FILTER_SLOTS as $slotId) {
            $html = $this->stripDeclarationPlaceholder($html, $slotId);
        }
        // Drop bare customer-facing declaration copy if still floating.
        if (str_contains($html, '由 Filters 部件默认注入')) {
            $html = preg_replace(
                '/<(span|div)\b[^>]*class="[^"]*(?:placeholder-text|slot-placeholder)[^"]*"[^>]*>\s*[^<]*由 Filters 部件默认注入[^<]*<\/\1\s*>/iu',
                '',
                $html
            ) ?? $html;
        }

        return $html;
    }
}
