<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

use Weline\Framework\App\Env;
use Weline\Framework\Compilation\AtomicCompiledFilePublisher;
use Weline\Framework\Deploy\StaticBuildId;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ThemeApplicationContext;
use Weline\Framework\View\Data\DataInterface;
use Weline\Framework\View\Template;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Helper\ThemePathResolver;
use Weline\Theme\Minify\StaticAssetMinifier;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\Disk\ThemeDiskCompileService;
use Weline\Theme\Service\Disk\ThemeDiskHeadService;
use Weline\Theme\Service\Disk\ThemeDiskKeys;
use Weline\Theme\Service\LayoutEntity\WidgetAssetArtifactPublisher;

/**
 * Compile-time / runtime head chrome CSS packs for storefront/backend.
 *
 * Prefer PACK_STOREFRONT / PACK_BACKEND (one link each). Legacy fragment packs remain
 * for collectSources composition and merge=off fallbacks in templates.
 * Gated by resource_files/theme_css_merge (auto/on = always on). Source leaves stay editable;
 * runtime join may include theme.css bytes — never write back into source theme.css.
 * Head CSS order (Amazon-aligned three guns):
 * layout-critical → tokens (① vars/colors) → storefront base (② foundation/theme) →
 * disk → overlay (③ theme private page leaves, layout-scoped) → widget packs.
 * Overlay list stays theme-owned; flat lists remain compatible (all pages get full list).
 * Artifacts publish under the **active theme** static namespace and are keyed by
 * **application scope** (+ layout_type for overlay) so themes/scopes/layouts never cross-pollute.
 *
 * FOUC policy (layout-first, zero shift): layout-bearing CSS is render-blocking.
 * Blocking policy: PACK_TOKENS + PACK_STOREFRONT + PACK_OVERLAY block. They are
 * layout/skin CSS: painting before they arrive guarantees a large layout shift
 * (measured CLS ~1 on MRO storefront). Non-layout bulk (widget source CSS) stays
 * on preload/onload; media=print defer remains reserved for widget late source only
 * (WidgetAssetOptimizer) — never for chrome packs.
 * Contract: Theme/doc/设计系统/CSS关键路径契约.md（布局 CSS 必须首屏阻塞）。
 *
 * work_mode=theme_module_runtime
 */
final class ThemeHeadChromeCssPack
{
    /** ① Theme variables / light color tokens (blocking first link). */
    public const PACK_TOKENS = 'tokens';
    /** ② Global base elements + theme.css + dark tokens (layout-bearing; blocking). */
    public const PACK_STOREFRONT = 'storefront';
    public const PACK_BACKEND = 'backend';
    public const PACK_TOKENS_PRE = 'tokens-pre';
    public const PACK_TOKENS_POST = 'tokens-post';
    public const PACK_TOKENS_MINIMAL = 'tokens-minimal';
    public const PACK_TOKENS_BACKEND = 'tokens-backend';
    public const PACK_UI = 'ui';
    /** ③ Design theme private leaves — after theme + disk; layout-scoped when manifest has layouts{}. */
    public const PACK_OVERLAY = 'overlay';

    /** Design/theme-owned overlay list relative to theme view root. */
    public const OVERLAY_LIST_RELATIVE = 'partials/head/theme-head-css-overlay.php';

    /**
     * Request-scoped: pack keys that successfully returned a &lt;link&gt; from tryLinkHtml.
     * area\0pack → true. Used so themeOverlayAbsorbed cannot lie on manifest alone.
     *
     * @var array<string, true>
     */
    private array $emittedPacks = [];

    /**
     * 本进程已发布的 pack 索引（packCacheKey → {url,path}），供启动预热产物固化。
     *
     * @var array<string, array{url:string,path:string}>
     */
    private array $publishedPackIndex = [];

    /** 取走并清空已发布索引（启动预热产物用）。 @return array<string,array{url:string,path:string}> */
    public function drainPublishedPackIndex(): array
    {
        $index = $this->publishedPackIndex;
        $this->publishedPackIndex = [];

        return $index;
    }

    /** @var array<string, string> inline pack CSS keyed by raw-source sha (worker-safe) */
    private static array $inlineCssCache = [];

    public function __construct(
        private readonly ThemeResourceConfig $resourceConfig,
        private readonly ThemeContextService $themeContext,
        private readonly ThemePathResolver $pathResolver,
        private readonly ThemeResourceGateway $gateway,
        private readonly ThemeDiskHeadService $diskHead,
        private readonly ThemeDiskCompileService $diskCompile,
        private readonly WidgetAssetArtifactPublisher $publisher,
        private readonly StaticAssetMinifier $minifier,
        private readonly AtomicCompiledFilePublisher $atomicPublisher,
    ) {
    }

    public function isEnabled(string $area = 'frontend'): bool
    {
        $area = $this->themeContext->normalizeArea($area);
        try {
            return !empty($this->resourceConfig->resolve(null, $area)['theme_css_merge']);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Publish area packs so Formal/com warm path does not cold-miss on first request.
     */
    public function warmAreaPacks(string $area = 'frontend'): void
    {
        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return;
        }
        try {
            if ($area === 'backend') {
                $this->publishPack($area, self::PACK_BACKEND, ['include_disk' => true, 'include_theme_overlay' => false]);
            } else {
                $this->publishPack($area, self::PACK_TOKENS, ['include_disk' => false, 'include_theme_overlay' => false]);
                $this->publishPack($area, self::PACK_STOREFRONT, ['include_disk' => true, 'include_theme_overlay' => false]);
                foreach ($this->warmOverlayLayoutTypes($area) as $layoutType) {
                    $this->publishPack($area, self::PACK_OVERLAY, [
                        'include_disk' => false,
                        'include_theme_overlay' => true,
                        'layout_type' => $layoutType,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS warm failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Layout types to pre-warm for overlay packs (common-only + known storefront layouts).
     *
     * @return list<string>
     */
    private function warmOverlayLayoutTypes(string $area): array
    {
        $theme = $this->resolveTheme($area);
        $manifest = $theme instanceof WelineTheme
            ? $this->loadThemeOverlayManifest($area, $theme)
            : ['common' => [], 'layouts' => []];
        $types = array_keys($manifest['layouts']);
        if ($types === []) {
            return [''];
        }
        // Always warm empty layout (common-only) plus each declared layout key (incl. *).
        return array_values(array_unique(array_merge([''], $types)));
    }

    /**
     * Emit a packed &lt;link&gt;, or null when packing is off / publish failed (caller keeps fragments).
     */
    public function tryLinkHtml(string $area, string $pack, array $options = []): ?string
    {
        // Layout-first (CSS关键路径契约): tokens/storefront/overlay are layout-bearing
        // and must block first paint. Painting before them arrives is not a faster
        // page, it is an unstyled page that reflows (MRO CLS ~1 measured 2026-12-17).
        // Callers keep one API (tryLinkHtml); only non-layout bulk uses tryPreloadLinkHtml.

        // PACK_TOKENS：改用内联「已发布产物字节」（2026-10-29 起；2026-10-30 复测确认内联优于 preload：
        // 内联 74 分 / preload 72 分、FCP 3.3s vs 3.6s —— FCP 由 TTFB 主导，省一轮 RTT 更划算）。
        // 注意不是 tryInlineCssHtml()（那会每请求 composeSources+minify，2026-10-29 15:40 曾因此 503）；
        // 这里命中已有产物只读一次文件。读不到产物/超预算时回退阻塞外链。
        // 2026-10-30 A/B 开关（marker: css-inline-toggles-v1）：`wls.performance.inline_tokens_css`
        // 置 false 时把 tokens 退回外链，用于「HTML 体积 vs 请求数」的实测对比（默认 true = 内联）。
        if ($pack === self::PACK_TOKENS && !isset($options['force_link']) && $this->inlineTokensEnabled()) {
            $inline = $this->tryInlinePublishedCssHtml($area, $pack, $options);
            if ($inline !== null) {
                return $inline;
            }
        }

        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return null;
        }
        try {
            $url = $this->publishPack($area, $pack, $options);
        } catch (\Throwable $e) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS pack failed: ' . $e->getMessage());
            }

            return null;
        }
        if ($url === '') {
            return null;
        }
        $safe = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Layout-first: tokens/storefront/overlay/backend are blocking by design.
        // media=print onload is reserved for widget late source (WidgetAssetOptimizer).
        $attrs = ' rel="stylesheet" type="text/css" data-weline-theme-head-pack="'
            . htmlspecialchars($pack, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        // FOUC gate waits only on layout-critical (inline). Theme/disk/overlay must NOT
        // carry data-weline-layout-css (big layout pack uses data-weline-layout-pack).
        if ($pack === self::PACK_OVERLAY) {
            $attrs .= ' data-weline-theme-overlay="1"';
        }
        if ($pack === self::PACK_TOKENS) {
            $attrs .= ' data-weline-theme-tokens="1"';
        }

        $html = '<link' . $attrs . ' href="' . $safe . '"/>';
        // Fail-closed absorb: only mark after a real link string is produced.
        // Callers must echo this return value; thin design prefixes that skip
        // PACK_OVERLAY must not silence skin theme:css via manifest alone.
        $this->markPackEmitted($area, $pack);

        return $html;
    }

    /**
     * Whether the pack already absorbed the disk override (skip separate link).
     * When theme_css_merge is on, STOREFRONT/BACKEND fold meaningful disk after foundation.
     */
    public function diskIncludedInPack(string $area, string $pack): bool
    {
        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return false;
        }
        if (!in_array($pack, [self::PACK_STOREFRONT, self::PACK_BACKEND], true)) {
            return false;
        }
        $theme = $this->resolveTheme($area);
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return false;
        }

        return $this->diskHead->overrideBundleHasMeaningfulCss($area, $theme);
    }

    /**
     * Whether PACK_OVERLAY was actually linked this request (skip skin fallback duplicates).
     *
     * Manifest presence alone is NOT enough: design thin assets-prefix that defer
     * packs to suffix but forget to emit PACK_OVERLAY must leave absorb=false so
     * skin theme:css still ships brand/responsive leaves (fail-closed).
     */
    public function themeOverlayAbsorbed(string $area, string $pack): bool
    {
        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return false;
        }
        if ($pack !== self::PACK_STOREFRONT && $pack !== self::PACK_OVERLAY) {
            return false;
        }
        // Emit gate first — never claim absorb before tryLinkHtml returned a link.
        if (!$this->wasPackEmitted($area, self::PACK_OVERLAY)) {
            return false;
        }
        $theme = $this->resolveTheme($area);
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return false;
        }
        $manifest = $this->loadThemeOverlayManifest($area, $theme);

        return $manifest['common'] !== [] || $manifest['layouts'] !== [];
    }

    /**
     * 主题 overlay manifest 的全部叶（common + 每个 layouts{} 桶），供源码级重复检查使用。
     * 只读 manifest，不看请求内发包状态，因此不受 head chrome 缓存影响。
     *
     * @return list<string>
     */
    public function overlayManifestLeaves(string $area = 'frontend', ?WelineTheme $theme = null): array
    {
        $area = $this->themeContext->normalizeArea($area);
        $resolved = $theme instanceof WelineTheme ? $theme : $this->resolveTheme($area);
        if (!$resolved instanceof WelineTheme || (int)$resolved->getId() < 1) {
            return [];
        }
        $manifest = $this->loadThemeOverlayManifest($area, $resolved);
        $leaves = $manifest['common'];
        foreach ($manifest['layouts'] as $bucket) {
            foreach ($bucket as $leaf) {
                $leaves[] = $leaf;
            }
        }

        return \array_values(\array_unique($leaves));
    }

    /**
     * 本次请求 layout_type 下 PACK_OVERLAY 实际会带的叶。
     * page/layout 的回退守卫必须用它，而不是 {@see themeOverlayAbsorbed()}：
     * head chrome 走缓存时本请求根本没有 tryLinkHtml 调用，emittedPacks 为空。
     *
     * @return list<string>
     */
    public function overlayLeavesForCurrentRequest(string $area = 'frontend', ?WelineTheme $theme = null): array
    {
        $area = $this->themeContext->normalizeArea($area);
        $resolved = $theme instanceof WelineTheme ? $theme : $this->resolveTheme($area);
        if (!$resolved instanceof WelineTheme || (int)$resolved->getId() < 1) {
            return [];
        }
        try {
            return self::selectOverlayLeaves(
                $this->loadThemeOverlayManifest($area, $resolved),
                $this->resolveLayoutType([])
            );
        } catch (\Throwable) {
            return [];
        }
    }

    private function markPackEmitted(string $area, string $pack): void
    {
        $this->emittedPacks[$area . "\0" . $pack] = true;
    }

    private function wasPackEmitted(string $area, string $pack): bool
    {
        return isset($this->emittedPacks[$area . "\0" . $pack]);
    }

    private function publishPack(string $area, string $pack, array $options): string
    {
        return (string)($this->publishPackWithTarget($area, $pack, $options)['url'] ?? '');
    }

    /**
     * 发布包并同时给出产物磁盘路径（内联复用已发布字节，避免每请求 compose+minify）。
     *
     * @return array{url:string,path:string}|array{}
     */
    private function publishPackWithTarget(string $area, string $pack, array $options): array
    {
        $theme = $this->resolveTheme($area);
        $layoutType = $pack === self::PACK_OVERLAY ? $this->resolveLayoutType($options) : '';

        // 冷请求实测：资源包解析 66ms（scan+hash），整页 head 前缀可达 192ms。
        // 这里把「已发布产物」按 主题代次 短缓存，让重启后第一批请求直接复用；
        // key 含代次，theme:update 换代即失效；命中前校验产物文件仍在盘上。
        $packCacheKey = '';
        try {
            $packCacheKey = 'theme.head_css_pack.' . \substr(\sha1((string)\json_encode([
                'v1',
                $area,
                $pack,
                $layoutType,
                (int)($theme?->getId() ?? 0),
                \Weline\Framework\Cache\StorefrontCacheKeyContext::pageGenerationValue(),
            ])), 0, 24);
            $cached = \w_cache('theme')->get($packCacheKey);
            if (\is_array($cached) && !empty($cached['url']) && !empty($cached['path']) && \is_file((string)$cached['path'])) {
                $this->publishedPackIndex[$packCacheKey] = ['url' => (string)$cached['url'], 'path' => (string)$cached['path']];

                return ['url' => (string)$cached['url'], 'path' => (string)$cached['path']];
            }
        } catch (\Throwable) {
            $packCacheKey = '';
        }

        $sources = $this->collectSources($area, $pack, $theme, $options + ['layout_type' => $layoutType]);
        if ($sources === []) {
            return [];
        }
        // Base Theme shell must never absorb leaves resolved from app/design/* (scope/theme pollution).
        if (in_array($pack, [self::PACK_STOREFRONT, self::PACK_TOKENS], true) && $this->isBaseThemeShell($theme)) {
            $filtered = [];
            foreach ($sources as $source) {
                $sourcePath = str_replace('\\', '/', (string)($source['path'] ?? ''));
                if ($sourcePath !== '' && str_contains($sourcePath, '/app/design/')) {
                    continue;
                }
                $filtered[] = $source;
            }
            $sources = $filtered;
            if ($sources === []) {
                return [];
            }
        }
        $minify = !empty($this->resourceConfig->resolve($theme, $area)['css_minify']);
        $themeIdentity = '';
        if ($theme instanceof WelineTheme) {
            try {
                $themeIdentity = (string)$theme->getPath();
            } catch (\Throwable) {
                $themeIdentity = '';
            }
            if ($themeIdentity === '') {
                try {
                    $themeIdentity = (string)$theme->getName();
                } catch (\Throwable) {
                    $themeIdentity = '';
                }
            }
        }
        $scopeFp = $this->resolvePackScopeFingerprint($area);
        $key = hash('sha256', json_encode([
            // v9: palette merge order = default → brand/ink → light → dark（未覆盖继承 default）
            // v10: design-theme leaf URLs must use active theme static namespace (not bare Weline/Theme).
            'theme-head-chrome-v14', // v14: PACK_TOKENS 再补 variables/_borders.css + _shadows.css（边框/圆角/阴影叶子）
            $area,
            $pack,
            $layoutType,
            $minify,
            (int)($theme?->getId() ?? 0),
            $themeIdentity,
            $scopeFp,
            array_column($sources, 'hash'),
            \Weline\Framework\Cache\StorefrontCacheKeyContext::pageGenerationValue(),
        ], JSON_THROW_ON_ERROR));
        // Force the same theme object used for sources — never re-resolve to another namespace.
        $target = $this->gateway->buildHeadChromeArtifact($key, $area, 'css', $theme);
        if ($target === null) {
            return [];
        }
        if (!$this->artifactPathBelongsToTheme($target['path'], $theme)) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS refused: artifact namespace mismatch theme='
                    . $themeIdentity . ' path=' . $target['path']);
            }

            return [];
        }
        if (!is_file($target['path'])) {
            $body = $this->composeSources($sources, $minify);
            if ($body === '') {
                return [];
            }
            $this->atomicPublisher->publish($target['path'], $body);
        }

        $published = ['url' => (string)$target['url'], 'path' => (string)$target['path']];
        if ($packCacheKey !== '') {
            $this->publishedPackIndex[$packCacheKey] = $published;
            try {
                \w_cache('theme')->set($packCacheKey, $published, 120);
            } catch (\Throwable) {
                // 写缓存失败不影响本次输出。
            }
        }

        return $published;
    }

    /**
     * 首屏内联：与 PACK_* 同一份 sources，内联到 head（关键 CSS，不产生阻塞请求）。
     */
    public function tryInlineCssHtml(string $area, string $pack, array $options = []): ?string
    {
        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return null;
        }
        try {
            $theme = $this->resolveTheme($area);
            $layoutType = $pack === self::PACK_OVERLAY ? $this->resolveLayoutType($options) : '';
            $sources = $this->collectSources($area, $pack, $theme, $options + ['layout_type' => $layoutType]);
            if ($sources === []) {
                return null;
            }
            $minify = !empty($this->resourceConfig->resolve($theme, $area)['css_minify']);
            $raw = $this->composeSources($sources, false);
            $rawKey = $minify ? hash('sha256', $raw) : '';
            if ($rawKey !== '' && isset(self::$inlineCssCache[$rawKey])) {
                $css = self::$inlineCssCache[$rawKey];
            } else {
                $css = $this->composeSources($sources, $minify);
                if ($rawKey !== '') {
                    self::$inlineCssCache[$rawKey] = $css;
                }
            }
            if ($css === '') {
                return null;
            }
            $this->markPackEmitted($area, $pack);
            return '<style data-weline-theme-head-pack="' . htmlspecialchars($pack, ENT_QUOTES) . '" data-weline-inline-pack="1">'
                . str_replace('</style', '<\\/style', $css) . '</style>';
        } catch (\Throwable $e) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS inline failed: ' . $e->getMessage());
            }
            return null;
        }
    }

    /**
     * tokens 是否内联（env `wls.performance.inline_tokens_css`，默认 true）。
     * 用来实测「HTML 体积 vs 多一个请求」的权衡，不用改代码即可切换。
     */
    private function inlineTokensEnabled(): bool
    {
        if (!\defined('BP')) {
            return true;
        }
        try {
            $value = \Weline\Framework\App\Env::get('wls.performance.inline_tokens_css', true);
        } catch (\Throwable $e) {
            return true;
        }
        if (\is_bool($value)) {
            return $value;
        }
        $normalized = \strtolower(\trim((string)$value));

        return !\in_array($normalized, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * 内联「已发布产物」字节：publishPackWithTarget 命中磁盘产物后只读一次文件，
     * 不做 composeSources/minify（那是 2026-10-29 渲染超时 503 的成因）。
     * 产物缺失/不可读/超过内联预算时返回 null，由调用方回退阻塞外链。
     */
    private function tryInlinePublishedCssHtml(string $area, string $pack, array $options = []): ?string
    {
        $normalized = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($normalized)) {
            return null;
        }
        try {
            $target = $this->publishPackWithTarget($normalized, $pack, $options);
        } catch (\Throwable $e) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS inline(published) failed: ' . $e->getMessage());
            }

            return null;
        }
        $path = (string)($target['path'] ?? '');
        if ($path === '' || !is_readable($path)) {
            return null;
        }
        // 内联预算：生产实测 tokens 包 29.2KB（v13 起含 colors 叶子），dev 45KB；
        // 超过 48KB 说明包结构变了，交回外链更稳妥（避免 HTML 膨胀超过省下的一轮 RTT）。
        if ((int)@filesize($path) > 49152) {
            return null;
        }
        $css = @file_get_contents($path);
        if (!is_string($css) || $css === '') {
            return null;
        }
        $this->markPackEmitted($normalized, $pack);

        return '<style data-weline-theme-head-pack="' . htmlspecialchars($pack, ENT_QUOTES) . '" data-weline-inline-pack="1" data-weline-inline-from="published">'
            . str_replace('</style', '<\\/style', $css) . '</style>';
    }

    public function tryPreloadLinkHtml(string $area, string $pack, array $options = []): ?string
    {
        $area = $this->themeContext->normalizeArea($area);
        if (!$this->isEnabled($area)) {
            return null;
        }
        try {
            $url = $this->publishPack($area, $pack, $options);
        } catch (\Throwable $e) {
            if (function_exists('w_log_warning')) {
                w_log_warning('Theme head chrome CSS pack failed: ' . $e->getMessage());
            }
            return null;
        }
        if ($url === '') {
            return null;
        }
        $safe = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $attrs = ' data-weline-theme-head-pack="' . htmlspecialchars($pack, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        // Same markers as the blocking variant: WidgetAssetHtmlPlacement,
        // ThemeHeadCssDuplicateInspector and StaticAssetResponseRewriter key off these.
        if ($pack === self::PACK_OVERLAY) {
            $attrs .= ' data-weline-theme-overlay="1"';
        }
        if ($pack === self::PACK_TOKENS) {
            $attrs .= ' data-weline-theme-tokens="1"';
        }
        $this->markPackEmitted($area, $pack);
        // fetchpriority=low（2026-10-29 LCP 优化）：storefront/overlay 是非阻塞装饰性主包（几十~267KB），
        // 默认 preload 优先级与首屏 LCP 图同为 High，在 4G 下会把带宽从图上抢走（实测 LCP 2.7s）。
        // 首屏骨架由 layout-critical + 内联 tokens 兜住；'low' 会把批量 CSS 推后 ~几百 ms，
        // 高负载/慢网下反而造成「先裸后变」的 CLS（实测 CLS 0.22 vs 0.02）。
        // 2026-10-29 A/B：默认回 'auto'（与 LCP 图同为 High，但 CF 已缓存这些包，RTT 很低）。
        // 可用 $options['preload_priority'] 覆盖（'low' 可显式降级）。
        $priority = (string)($options['preload_priority'] ?? 'auto');
        $priorityAttr = ($priority !== '' && $priority !== 'auto')
            ? ' fetchpriority="' . htmlspecialchars($priority, ENT_QUOTES) . '"'
            : '';
        return '<link rel="preload" as="style" href="' . $safe . '"' . $attrs . $priorityAttr
            . ' onload="this.onload=null;this.rel=\'stylesheet\'">'
            . '<noscript><link rel="stylesheet" href="' . $safe . '"' . $attrs . '></noscript>';
    }

    /**
     * @param list<array{label:string,content:string,url:string}> $sources
     */
    private function composeSources(array $sources, bool $minify): string
    {
        $chunks = [];
        foreach ($sources as $source) {
            $content = $source['content'];
            try {
                $content = $this->publisher->rewriteCssUrls($content, $source['url']);
            } catch (\Throwable) {
                // Keep original relative URLs when rewrite cannot prove safety.
            }
            if ($minify) {
                $content = $this->minifier->minifyFileContent($content, 'css');
            }
            $chunks[] = '/* ' . $source['label'] . ' */' . "\n" . $content;
        }

        return implode("\n", $chunks);
    }

    /**
     * Application scope fingerprint so packs never cross website/store/channel pollution.
     *
     * @return array<string, scalar>
     */
    private function resolvePackScopeFingerprint(string $area): array
    {
        try {
            $app = ThemeApplicationContext::current($area);
            if ($app instanceof ThemeApplicationContext) {
                return [
                    'scope_key' => $app->scopeKey,
                    'store_mode' => $app->storeMode,
                    'theme_id' => $app->themeId,
                    'provider' => $app->provider,
                    'version_owner_scope' => $app->versionOwnerScope,
                    'theme_version_id' => $app->themeVersionId,
                    'content_revision' => $app->contentRevision,
                ];
            }
        } catch (\Throwable) {
        }

        return [
            'scope_key' => 'unbound',
            'store_mode' => '',
            'theme_id' => 0,
            'provider' => '',
            'version_owner_scope' => '',
            'theme_version_id' => 0,
            'content_revision' => 0,
        ];
    }

    private function isBaseThemeShell(?WelineTheme $theme): bool
    {
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return true;
        }
        try {
            $path = str_replace('\\', '/', (string)$theme->getPath());
        } catch (\Throwable) {
            $path = '';
        }
        if ($path === '') {
            return true;
        }
        // Design themes live under app/design/{Vendor}/{name}/ — base module shell under Theme/view/theme.
        if (str_contains($path, '/app/design/')) {
            return false;
        }

        return str_contains($path, '/Weline/Theme/view/theme')
            || str_ends_with(rtrim($path, '/'), '/Theme/view/theme');
    }

    private function artifactPathBelongsToTheme(string $absolutePath, ?WelineTheme $theme): bool
    {
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return false;
        }
        try {
            $ns = trim(str_replace('\\', '/', (string)ObjectManager::getInstance(
                ThemeStaticNamespaceService::class
            )->resolvePublicThemePath($theme)), '/');
        } catch (\Throwable) {
            return false;
        }
        if ($ns === '') {
            return false;
        }
        $norm = str_replace('\\', '/', $absolutePath);

        return str_contains($norm, '/pub/static/' . $ns . '/');
    }

    /**
     * @return list<array{label:string,path:string,url:string,content:string,hash:string}>
     */
    private function collectSources(string $area, string $pack, ?WelineTheme $theme, array $options): array
    {
        $leaves = match ($pack) {
            // ① Variables + palette base/mode (blocking first gun). COM 合并序：default→ink→light；dark 在 STOREFRONT/POST。
            self::PACK_TOKENS => [
                // variables/_colors.css 必须在最前：它是 variables 层的颜色兜底盘，
                // 声明 --color-literal-* / --color-brand-* 等叶子。历史清单漏了它，
                // 导致店面上这些 var() 解析为空值 → 整条 shorthand（如
                // widget-content-policy-document-default.css 的 .doc-policy__hero
                // 双层 background）连兜底都失效，反色面 hero 直接空白。
                // weline-foundation 样式表 :113 的注释也写着 "overridden by theme
                // variables/_colors.css when loaded"，即框架假定它会被投递。
                'theme/' . $area . '/variables/_colors.css',
                'theme/' . $area . '/variables/_spacing.css',
                'theme/' . $area . '/variables/_auto-literals.css',
                'theme/' . $area . '/variables/_typography.css',
                // variables/_borders.css + _shadows.css 同属 variables 层的叶子盘，历史清单也漏了：
                // 店面 CSS 消费 --border-width-thin 134 处、--border-width-medium 46 处、
                // --border-radius-md/sm/full 共 51 处、--shadow-card 等，一旦这些叶子解析为空，
                // 形如 `border: var(--border-width-thin) solid <色>` 的整条声明会被浏览器整条丢弃
                // → 边框/圆角/卡片阴影直接消失（不是「样式略偏」而是「元素没有边框」）。
                // 实测：补投前 --border-width-thin / --border-radius-md / --border-input / --shadow-card 全为 EMPTY；
                // --radius-md / --shadow-sm 有值只是因为 foundation 与 colors 盘另有同名声明兜住。
                // _auth.css 不在此列：它只声明 --auth-*（登录/后台面），店面 CSS 引用数为 0。
                'theme/' . $area . '/variables/_borders.css',
                'theme/' . $area . '/variables/_shadows.css',
                'theme/' . $area . '/colors/_default.css',
                'theme/' . $area . '/colors/_ink.css',
                'theme/' . $area . '/colors/_light.css',
            ],
            // ② Global base elements + theme shell (+ dark mode overlay; not first gun).
            self::PACK_STOREFRONT => [
                'statics:ui/weline-foundation.css',
                'statics:ui/weline-frontend.css',
                'theme/' . $area . '/assets/css/theme.css',
                'theme/' . $area . '/colors/_dark.css',
                // Style leaves (e.g. *-amazon.css) stay OUT: backend style selection generates CSS;
                // theme head must never hard-@static them into layout pack.
            ],
            // Backend single pack：default → light → dark（COM 合并同序；未覆盖继承 default）
            self::PACK_BACKEND => [
                'statics:ui/weline-foundation.css',
                'statics:ui/weline-backend.css',
                'theme/' . $area . '/assets/css/theme.css',
                'theme/' . $area . '/variables/_auto-literals.css',
                'theme/' . $area . '/colors/_default.css',
                'theme/' . $area . '/colors/_light.css',
                'theme/' . $area . '/colors/_dark.css',
            ],
            self::PACK_OVERLAY => [],
            self::PACK_TOKENS_PRE => [
                'theme/' . $area . '/colors/_default.css',
                'theme/' . $area . '/colors/_ink.css',
                'theme/' . $area . '/colors/_light.css',
            ],
            self::PACK_TOKENS_POST => [
                'theme/' . $area . '/colors/_dark.css',
                'theme/' . $area . '/variables/_spacing.css',
                'theme/' . $area . '/variables/_auto-literals.css',
                'theme/' . $area . '/variables/_typography.css',
            ],
            self::PACK_TOKENS_MINIMAL => [
                'theme/' . $area . '/colors/_default.css',
                'theme/' . $area . '/colors/_ink.css',
                'theme/' . $area . '/colors/_light.css',
                'theme/' . $area . '/colors/_dark.css',
                'theme/' . $area . '/variables/_auto-literals.css',
                'theme/' . $area . '/variables/_typography.css',
            ],
            self::PACK_TOKENS_BACKEND => [
                'theme/' . $area . '/colors/_default.css',
                'theme/' . $area . '/colors/_light.css',
                'theme/' . $area . '/colors/_dark.css',
                'theme/' . $area . '/variables/_auto-literals.css',
            ],
            self::PACK_UI => $area === 'backend'
                ? ['statics:ui/weline-foundation.css', 'statics:ui/weline-backend.css']
                : ['statics:ui/weline-foundation.css', 'statics:ui/weline-frontend.css'],
            default => [],
        };
        $sources = [];
        foreach ($leaves as $leaf) {
            $resolved = str_starts_with($leaf, 'statics:')
                ? $this->resolveStaticsLeaf(substr($leaf, strlen('statics:')))
                : $this->resolveThemeLeaf($leaf, $theme);
            if ($resolved !== null) {
                $sources[] = $resolved;
            }
        }
        // Disk folds into STOREFRONT/BACKEND when merge on (include_disk); legacy token packs keep opt-in.
        $includeDisk = ($options['include_disk'] ?? false)
            && in_array($pack, [
                self::PACK_STOREFRONT,
                self::PACK_BACKEND,
                self::PACK_TOKENS_POST,
                self::PACK_TOKENS_MINIMAL,
                self::PACK_TOKENS_BACKEND,
            ], true);
        if ($includeDisk) {
            $disk = $this->resolveDiskOverrideSource($area, $theme);
            if ($disk !== null && ThemeDiskHeadService::cssContentIsMeaningful($disk['content'])) {
                $at = $this->diskInsertIndex($pack, $sources);
                array_splice($sources, $at, 0, [$disk]);
            }
        }
        // Overlay is its own pack (or explicit opt-in); never folded into STOREFRONT by default.
        $includeOverlay = $pack === self::PACK_OVERLAY
            || (($options['include_theme_overlay'] ?? false) && $pack === self::PACK_STOREFRONT);
        if ($includeOverlay) {
            $overlaySources = $this->collectThemeOverlaySources($area, $theme, (string)($options['layout_type'] ?? ''));
            if ($overlaySources === []) {
                // 静默返回会让 head 一条皮肤 CSS 都不发，页面全裸但所有已发请求都是 200。
                // 这里保留原行为（不阻断渲染），但必须留下可被日志/巡检抓到的证据。
                if (\function_exists('w_log_warning')) {
                    $themeLabel = $theme instanceof WelineTheme
                        ? ((int)$theme->getId() . '|' . (string)$theme->getPath())
                        : 'null';
                    w_log_warning('Theme head overlay pack has no sources: area=' . $area
                        . ' pack=' . $pack . ' theme=' . $themeLabel
                        . ' layout=' . (string)($options['layout_type'] ?? ''));
                }
            }
            foreach ($overlaySources as $overlay) {
                $sources[] = $overlay;
            }
        }

        return $sources;
    }

    /**
     * @return list<array{label:string,path:string,url:string,content:string,hash:string}>
     */
    private function collectThemeOverlaySources(string $area, ?WelineTheme $theme, string $layoutType = ''): array
    {
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return [];
        }
        $leaves = $this->resolveOverlayLeavesForLayout(
            $this->loadThemeOverlayManifest($area, $theme),
            $layoutType
        );
        if ($leaves === []) {
            return [];
        }
        $sources = [];
        foreach ($leaves as $leaf) {
            $resolved = $this->resolveThemeLeaf($leaf, $theme);
            if ($resolved !== null) {
                $sources[] = $resolved;
            }
        }

        return $sources;
    }

    /**
     * @return array{common:list<string>,layouts:array<string,list<string>>}
     */
    private function loadThemeOverlayManifest(string $area, WelineTheme $theme): array
    {
        $empty = ['common' => [], 'layouts' => []];
        $module = Env::getInstance()->getModuleList()['Weline_Theme'] ?? null;
        if (!is_array($module)) {
            return $empty;
        }
        $modulePath = rtrim((string)$module['base_path'], '/\\')
            . '/view/theme/' . $area . '/' . self::OVERLAY_LIST_RELATIVE;
        $absolute = $this->pathResolver->resolveThemeFile($modulePath, $theme);
        if (!is_string($absolute) || $absolute === '' || !is_file($absolute)) {
            return $empty;
        }
        // Only accept design/theme override — never the missing base stub as brand list.
        $normalizedAbs = str_replace('\\', '/', $absolute);
        $normalizedMod = str_replace('\\', '/', $modulePath);
        if ($normalizedAbs === $normalizedMod) {
            return $empty;
        }
        try {
            /** @var mixed $list */
            $list = include $absolute;
        } catch (\Throwable) {
            return $empty;
        }
        if (!is_array($list)) {
            return $empty;
        }

        return $this->normalizeOverlayManifest($list);
    }

    /**
     * Flat list ⇒ all leaves in common (legacy). Structured ⇒ common + layouts[type].
     *
     * @param array<mixed> $list
     * @return array{common:list<string>,layouts:array<string,list<string>>}
     */
    private function normalizeOverlayManifest(array $list): array
    {
        $normalizeLeaf = static function (string $item): string {
            $item = ltrim(str_replace('\\', '/', trim($item)), '/');
            if ($item === '' || str_contains($item, '..')) {
                return '';
            }
            if (!str_starts_with($item, 'theme/')) {
                $item = 'theme/' . $item;
            }

            return $item;
        };
        $hasStructure = array_key_exists('common', $list) || array_key_exists('layouts', $list);
        if (!$hasStructure) {
            $common = [];
            foreach ($list as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $leaf = $normalizeLeaf($item);
                if ($leaf !== '') {
                    $common[] = $leaf;
                }
            }

            return ['common' => array_values(array_unique($common)), 'layouts' => []];
        }
        $common = [];
        foreach ((array)($list['common'] ?? []) as $item) {
            if (!is_string($item)) {
                continue;
            }
            $leaf = $normalizeLeaf($item);
            if ($leaf !== '') {
                $common[] = $leaf;
            }
        }
        $layouts = [];
        foreach ((array)($list['layouts'] ?? []) as $type => $items) {
            if (!is_string($type) || !is_array($items)) {
                continue;
            }
            $type = trim($type);
            if ($type === '') {
                continue;
            }
            $bucket = [];
            foreach ($items as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $leaf = $normalizeLeaf($item);
                if ($leaf !== '') {
                    $bucket[] = $leaf;
                }
            }
            if ($bucket !== []) {
                $layouts[$type] = array_values(array_unique($bucket));
            }
        }

        $exclude = [];
        foreach ((array)($list['exclude'] ?? []) as $type => $items) {
            if (!is_string($type) || !is_array($items)) {
                continue;
            }
            $type = trim($type);
            if ($type === '') {
                continue;
            }
            $bucket = [];
            foreach ($items as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $leaf = $normalizeLeaf($item);
                if ($leaf !== '') {
                    $bucket[] = $leaf;
                }
            }
            if ($bucket !== []) {
                $exclude[$type] = array_values(array_unique($bucket));
            }
        }

        return [
            'common' => array_values(array_unique($common)),
            'layouts' => $layouts,
            'exclude' => $exclude,
        ];
    }

    /**
     * Pick common + the most-specific layouts{} bucket for a layout type.
     * Exact key first, then dotted base, then path prefixes (account/login → account).
     *
     * @param array{common:list<string>,layouts:array<string,list<string>>} $manifest
     * @return list<string>
     */
    public static function selectOverlayLeaves(array $manifest, string $layoutType): array
    {
        $common = array_values(array_unique(array_map('strval', $manifest['common'] ?? [])));
        $layouts = is_array($manifest['layouts'] ?? null) ? $manifest['layouts'] : [];
        $out = $common;
        $layoutType = trim(str_replace('\\', '/', $layoutType));
        foreach (self::overlayLayoutLookupKeys($layoutType) as $key) {
            if ($key !== '' && isset($layouts[$key]) && is_array($layouts[$key])) {
                foreach ($layouts[$key] as $leaf) {
                    if (is_string($leaf) && $leaf !== '') {
                        $out[] = $leaf;
                    }
                }
                break;
            }
        }
        if (isset($layouts['*']) && is_array($layouts['*'])) {
            foreach ($layouts['*'] as $leaf) {
                if (is_string($leaf) && $leaf !== '') {
                    $out[] = $leaf;
                }
            }
        }

        // Optional per-layout exclusions from common leaves (layout-scoped dead CSS).
        $excluded = [];
        $excludeMap = is_array($manifest['exclude'] ?? null) ? $manifest['exclude'] : [];
        if ($excludeMap !== [] && $layoutType !== '') {
            foreach (self::overlayLayoutLookupKeys($layoutType) as $key) {
                foreach ((array)($excludeMap[$key] ?? []) as $leaf) {
                    if (is_string($leaf) && $leaf !== '') {
                        $excluded[$leaf] = true;
                    }
                }
            }
        }
        if ($excluded !== []) {
            $out = array_values(array_filter($out, static fn(string $leaf): bool => !isset($excluded[$leaf])));
        }

        return array_values(array_unique($out));
    }

    /**
     * Most-specific → least-specific lookup keys for overlay layouts{}.
     *
     * @return list<string>
     */
    public static function overlayLayoutLookupKeys(string $layoutType): array
    {
        $layoutType = trim(str_replace('\\', '/', $layoutType));
        if ($layoutType === '') {
            return [];
        }
        $keys = [$layoutType];
        if (str_contains($layoutType, '.')) {
            $keys[] = trim(explode('.', $layoutType, 2)[0]);
        }
        $norm = str_replace('.', '/', $layoutType);
        $parts = array_values(array_filter(explode('/', $norm), static fn(string $p): bool => $p !== ''));
        for ($i = count($parts); $i >= 1; --$i) {
            $keys[] = implode('/', array_slice($parts, 0, $i));
        }

        return array_values(array_unique(array_filter($keys, static fn(string $k): bool => $k !== '')));
    }

    /**
     * @param array{common:list<string>,layouts:array<string,list<string>>} $manifest
     * @return list<string>
     */
    private function resolveOverlayLeavesForLayout(array $manifest, string $layoutType): array
    {
        return self::selectOverlayLeaves($manifest, $layoutType);
    }

    /**
     * Current page layout_type for overlay scoping.
     * Prefer explicit option / Template bake, then ThemePageTypeResolver (request/controller/URI).
     * Empty ⇒ common-only overlay (no guessed "default" bucket).
     *
     * @param array<string,mixed> $options
     */
    private function resolveLayoutType(array $options): string
    {
        // D-FW-06b 取证（2026-11-28）：布控时记录各档命中值与 fiber/context/rid 身份，
        // 用于判定钉粘连 / 跨 fiber 不可见 / 错值写入到底是哪条通道。
        // 警钟规则：probeArmed/probeLog 必须经 method_exists 守卫通道——部署快照
        // 上的 resolver 可能没有探针方法，裸调用是 Error 级 fatal（e554 实证）。
        // 布控判定也在 probeEmit 内（未布控 = 一次静态缓存读 + is_file，零成本早退）。
        $probe = [];
        $emit = function (string $final, string $stage) use (&$probe): void {
            self::probeEmit('layout_type_resolve', $probe + [
                'final' => $final,
                'stage' => $stage,
                'rid' => (string)(\Weline\Framework\Runtime\RequestContext::getId() ?? ''),
                'ctx' => \Weline\Framework\Context::getCurrent() ? \spl_object_id(\Weline\Framework\Context::getCurrent()) : 0,
                'fiber' => \Fiber::getCurrent() ? \spl_object_id(\Fiber::getCurrent()) : 'main',
                'meta' => (string)(\Weline\Framework\Context::getCurrent()?->get('meta.type', '') ?? ''),
                'uri' => (string)(\w_env('request.uri', '') ?? ''),
            ]);
        };
        $fromOpt = trim((string)($options['layout_type'] ?? ''));
        if ($fromOpt !== '') {
            $emit($fromOpt, 'option');
            return $fromOpt;
        }
        // D-FW-06（2026-11-27）：RequestContext 固化身份优先于 Template 数据。
        // 固化管线（SolidifiedControllerTemplateResolver）在页面服务入口就把
        // layoutType.layoutOption 钉进 theme.current_layout_name——这是 widget/
        // 局部渲染链里唯一可靠的 layoutType 事实源：Template 数据三键由
        // ControllerFetchFileBefore 在整页 controller 管线写入，局部链绕开该
        // 管线恒为空，URI 推断在 SSR/fragment 上下文不稳（实测 PDP/checkout/
        // account layouts.* 叶子恒不命中只发 common，homepage 侥幸命中）。
        try {
            $pinned = trim((string)\Weline\Framework\Runtime\RequestContext::get(
                \Weline\Widget\Cache\WidgetOutputCache::REQUEST_LAYOUT_NAME_KEY,
                '',
            ));
            $probe['pin'] = $pinned;
            if ($pinned !== '') {
                // 钉入形状为 {type}.{option}（SolidifiedControllerTemplateResolver）——
                // 与 ControllerFetchFileBefore 写入 Template 的 layoutType 同构
                // （其 232 行同样是 type+option 点串）。不拆 option：selectOverlayLeaves
                // 的 overlayLayoutLookupKeys 本就按 精确→点基→路径前缀 分解查找，
                // 整串喂入才能命中 layouts 里的 type.option 精确键，退回 type 基键
                // 也天然覆盖——拆串反而丢掉精确档。
                $emit($pinned, 'pin');
                return $pinned;
            }
        } catch (\Throwable) {
        }
        $fromTpl = '';
        try {
            $tpl = ObjectManager::getInstance(Template::class);
            if ($tpl instanceof Template) {
                foreach (['layoutType', 'theme.current_layout_name', 'layout_type'] as $key) {
                    $value = trim((string)$tpl->getData($key));
                    if ($value !== '') {
                        $fromTpl = $value;
                        break;
                    }
                }
            }
        } catch (\Throwable) {
        }
        $probe['tpl'] = $fromTpl;
        if ($fromTpl !== '') {
            $emit($fromTpl, 'template');
            return $fromTpl;
        }
        try {
            /** @var ThemePageTypeResolver $resolver */
            $resolver = ObjectManager::getInstance(ThemePageTypeResolver::class);
            // Empty default: undetected pages stay common-only (do not force PAGE_TYPE_DEFAULT).
            // Pass current Request so URI path↔layout (article/journal/…) can scope overlay.
            $request = null;
            try {
                $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            } catch (\Throwable) {
                $request = null;
            }
            $resolved = trim($resolver->resolveLayoutType(null, null, $request, ''));
            $probe['resolver'] = $resolved;
            if ($resolved !== '') {
                $emit($resolved, 'resolver');
                return $resolved;
            }
            $uri = (string)(\w_env('request.uri', '') ?? '');
            if ($uri !== '') {
                $fromUri = trim($resolver->resolveLayoutTypeFromUri($uri, ''));
                $probe['uri_inference'] = $fromUri;
                if ($fromUri !== '') {
                    $emit($fromUri, 'uri');
                    return $fromUri;
                }
            }
        } catch (\Throwable) {
        }

        $emit('', 'empty');
        return '';
    }

    /**
     * @param list<array{label:string,path:string,url:string,content:string,hash:string}> $sources
     */
    private function diskInsertIndex(string $pack, array $sources): int
    {
        if (!in_array($pack, [self::PACK_STOREFRONT, self::PACK_BACKEND], true)) {
            return count($sources);
        }
        foreach ($sources as $i => $source) {
            if (str_contains($source['label'], 'weline-foundation.css')) {
                return $i;
            }
        }

        return count($sources);
    }

    /**
     * @return array{label:string,path:string,url:string,content:string,hash:string}|null
     */
    private function resolveThemeLeaf(string $relativeUnderTheme, ?WelineTheme $theme): ?array
    {
        $relativeUnderTheme = ltrim(str_replace('\\', '/', $relativeUnderTheme), '/');
        if (str_starts_with($relativeUnderTheme, 'theme/')) {
            $relativeUnderTheme = substr($relativeUnderTheme, strlen('theme/'));
        }
        $module = Env::getInstance()->getModuleList()['Weline_Theme'] ?? null;
        if (!is_array($module)) {
            return null;
        }
        $modulePath = rtrim((string)$module['base_path'], '/\\') . '/view/theme/' . $relativeUnderTheme;
        $absolute = $modulePath;
        if ($theme instanceof WelineTheme && (int)$theme->getId() > 0) {
            $absolute = $this->pathResolver->resolveThemeFile($modulePath, $theme);
        }
        if (!is_file($absolute)) {
            return null;
        }
        $content = file_get_contents($absolute);
        if (!is_string($content) || $content === '') {
            return null;
        }
        // Prefer gateway + pinned theme so design themes publish under
        // /static/{Vendor}/{theme}/Weline/Theme/view/theme/... — never bare
        // /static/Weline/Theme/view/theme/... (that 404s design-only leaves).
        $url = $this->resolveThemeLeafPublicUrl($relativeUnderTheme, $theme);
        if ($url === '') {
            $url = $this->fetchThemeUrl('Weline_Theme::theme/' . $relativeUnderTheme);
        }
        if ($url === '') {
            $url = StaticBuildId::versionedPath('/static/Weline/Theme/view/theme/' . $relativeUnderTheme);
        }

        return [
            'label' => $relativeUnderTheme,
            'path' => $absolute,
            'url' => $url,
            'content' => $content,
            'hash' => hash('sha256', $absolute . '|' . filemtime($absolute) . '|' . $content),
        ];
    }

    /**
     * Build the public static URL for a theme leaf under the active theme namespace.
     */
    private function resolveThemeLeafPublicUrl(string $relativeUnderTheme, ?WelineTheme $theme): string
    {
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return '';
        }
        $relativeUnderTheme = ltrim(str_replace('\\', '/', $relativeUnderTheme), '/');
        [$areaHint, $rest] = array_pad(explode('/', $relativeUnderTheme, 2), 2, '');
        $area = strtolower(trim((string)$areaHint)) === 'backend' ? 'backend' : 'frontend';
        $relativePath = ltrim((string)$rest, '/');
        if ($relativePath === '') {
            return '';
        }
        try {
            return trim($this->gateway->buildThemeAssetUrl(
                'Weline_Theme',
                $area,
                $relativePath,
                $theme,
                false,
            ));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array{label:string,path:string,url:string,content:string,hash:string}|null
     */
    private function resolveStaticsLeaf(string $relativeUnderStatics): ?array
    {
        $relativeUnderStatics = ltrim(str_replace('\\', '/', $relativeUnderStatics), '/');
        $module = Env::getInstance()->getModuleList()['Weline_Theme'] ?? null;
        if (!is_array($module)) {
            return null;
        }
        $absolute = rtrim((string)$module['base_path'], '/\\') . '/view/statics/' . $relativeUnderStatics;
        if (!is_file($absolute)) {
            return null;
        }
        $content = file_get_contents($absolute);
        if (!is_string($content) || $content === '') {
            return null;
        }
        $url = $this->fetchStaticsUrl('Weline_Theme::' . $relativeUnderStatics);
        if ($url === '') {
            $url = StaticBuildId::versionedPath('/static/Weline/Theme/' . $relativeUnderStatics);
        }

        return [
            'label' => $relativeUnderStatics,
            'path' => $absolute,
            'url' => $url,
            'content' => $content,
            'hash' => hash('sha256', $absolute . '|' . filemtime($absolute) . '|' . $content),
        ];
    }

    /**
     * @return array{label:string,path:string,url:string,content:string,hash:string}|null
     */
    private function resolveDiskOverrideSource(string $area, ?WelineTheme $theme): ?array
    {
        if (!$theme instanceof WelineTheme || (int)$theme->getId() < 1) {
            return null;
        }
        $area = ThemeDiskKeys::normalizeArea($area);
        // Disk bundle is scope-bound — never hardcode default when application scope is known.
        $scope = 'default';
        try {
            $app = ThemeApplicationContext::current($area);
            if ($app instanceof ThemeApplicationContext && $app->scopeKey !== '') {
                $scope = ThemeDiskKeys::normalizeScope($app->scopeKey);
            }
        } catch (\Throwable) {
            $scope = 'default';
        }
        ThemeData::setCurrentTheme($theme);
        ThemeData::setCurrentArea($area);
        $bundleMap = ThemeData::getConfigList($area, 'disk_bundle', $scope);
        $hash = (string)($bundleMap[$scope] ?? $bundleMap['default'] ?? '');
        if ($hash === '') {
            return null;
        }
        $path = $this->diskCompile->resolveBundlePath((int)$theme->getId(), $area, $scope, $hash);
        if ($path === '' || !is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if (!is_string($content) || $content === '') {
            return null;
        }
        $href = $this->diskHead->getOverrideHref($area, $theme, $scope);
        if ($href === '') {
            $href = '/theme/' . $area . '/disk/override';
        }

        return [
            'label' => 'disk-override.' . $hash,
            'path' => $path,
            'url' => $href,
            'content' => $content,
            'hash' => hash('sha256', $path . '|' . filemtime($path) . '|' . $content),
        ];
    }

    private function fetchThemeUrl(string $moduleSource): string
    {
        try {
            /** @var Template $template */
            $template = ObjectManager::getInstance(Template::class);

            return (string)$template->fetchTagSource(DataInterface::dir_type_THEME, $moduleSource);
        } catch (\Throwable) {
            return '';
        }
    }

    private function fetchStaticsUrl(string $moduleSource): string
    {
        try {
            /** @var Template $template */
            $template = ObjectManager::getInstance(Template::class);

            return (string)$template->fetchTagSource(DataInterface::dir_type_STATICS, $moduleSource);
        } catch (\Throwable) {
            return '';
        }
    }

    private function resolveTheme(string $area): ?WelineTheme
    {
        // Prefer ThemeApplicationContext / preview via ThemeContextService before
        // process ThemeData. ThemeData may still hold module Default while the
        // website application pins a design theme — trusting ThemeData first
        // publishes packs under /static/Weline/Theme/... and 404s design CSS.
        try {
            $resolved = $this->themeContext->resolveTheme($area);
            if ($resolved instanceof WelineTheme && (int)$resolved->getId() > 0) {
                return $resolved;
            }
        } catch (\Throwable) {
        }
        $current = ThemeData::getCurrentTheme();
        if ($current instanceof WelineTheme && (int)$current->getId() > 0) {
            return $current;
        }
        try {
            $resolved = $this->themeContext->resolveRegisteredDefaultTheme($area);

            return $resolved instanceof WelineTheme && (int)$resolved->getId() > 0 ? $resolved : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 部署快照漂移守卫（2026-11-28 生产实证 e554 全站 500，D-FW-06b 警钟规则）：
     * probeArmed/probeLog 是 ThemeDirectoryResolver 的后加取证方法，部署快照上
     * 的 resolver 可能没有它们——裸调用是 Error 级 fatal，且本类在每请求 head
     * 资产链执行。方法缺失/判定异常即静默跳过；判定结果进程内缓存一次。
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
     * 取证探针发射通道：方法缺失或未布控即静默，发射本体整体 try/catch——
     * 探针是纯取证设施，在结构上绝不允许弄坏请求。
     * （probeArmed 本体是 method_exists 守卫后的 is_file 静态缓存读，零成本。）
     */
    private static function probeEmit(string $event, array $data): void
    {
        try {
            if (!self::probesAvailable() || !ThemeDirectoryResolver::probeArmed()) {
                return;
            }
            ThemeDirectoryResolver::probeLog($event, $data);
        } catch (\Throwable) {
        }
    }
}
