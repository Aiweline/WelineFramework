<?php

declare(strict_types=1);

namespace Weline\Widget\Cache;

use Weline\Framework\Cache\KeyBuilder;
use Weline\Framework\View\Cache\TemplateFragmentOutputCache;

/**
 * 部件 HTML 输出缓存（guest-safe；进程 SWR 袋用 Framework TemplateFragmentOutputCache）。
 *
 * TTL：正整数秒；缺省 / 0 / off → 不缓存。
 * share=true → 框架全局公共段（layout=`*`、theme=`*`）；share=false → 仅主题内
 * （layout 名 + theme_id）。两档均经 KeyBuilder 带 website/lang/currency。
 * 禁止键含 Session；调用方须带 node_uid / 参数指纹。
 */
final class WidgetOutputCache
{
    public const CACHE_VERSION = '20261017-widget-output-share-tier-v5';

    /** Layout-key sentinel when {@see normalizeShare} is true. */
    public const SHARED_LAYOUT_TOKEN = '*';

    /** Theme-key sentinel for framework-global share bags. */
    public const SHARED_THEME_TOKEN = '*';

    public const SHARE_TIER_FRAMEWORK = 'framework';

    public const SHARE_TIER_THEME = 'theme';

    /** RequestContext key: current page layout name (`{layout_type}.{layout_option}`). */
    public const REQUEST_LAYOUT_NAME_KEY = 'theme.current_layout_name';

    /**
     * Normalize cache attribute / @widget.cache value to TTL seconds.
     * Rejects legacy static/on/true — only positive int (or numeric string).
     */
    public static function normalizeTtl(mixed $raw): int
    {
        if ($raw === null || $raw === false || $raw === '') {
            return 0;
        }
        if (\is_string($raw)) {
            $token = \strtolower(\trim($raw));
            if ($token === '' || $token === 'off' || $token === 'false' || $token === 'no'
                || $token === 'static' || $token === 'on' || $token === 'true') {
                return 0;
            }
        }
        $ttl = (int)$raw;

        return $ttl < 1 ? 0 : min(86400, $ttl);
    }

    /**
     * Normalize @widget.share / share="…" — default false (theme-local keys).
     */
    public static function normalizeShare(mixed $raw): bool
    {
        if ($raw === true || $raw === 1) {
            return true;
        }
        if (\is_string($raw)) {
            $token = \strtolower(\trim($raw));

            return \in_array($token, ['1', 'true', 'yes', 'on', 'share', 'shared'], true);
        }

        return false;
    }

    /**
     * Resolve share flag from explicit parts, then config bag / meta.
     *
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $bag
     */
    public static function resolveShare(array $parts = [], array $bag = []): bool
    {
        if (\array_key_exists('share', $parts) && $parts['share'] !== null) {
            return self::normalizeShare($parts['share']);
        }

        return self::normalizeShare(
            $bag['_cache_share'] ?? $bag['cache_share'] ?? $bag['_share'] ?? $bag['share'] ?? false,
        );
    }

    /**
     * Theme id for theme-local bags; 0 when unknown.
     *
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $bag
     */
    public static function resolveThemeId(array $parts = [], array $bag = []): int
    {
        if (\array_key_exists('theme_id', $parts) && $parts['theme_id'] !== null && $parts['theme_id'] !== '') {
            return max(0, (int)$parts['theme_id']);
        }
        foreach (['theme_id', '_theme_id'] as $key) {
            if (isset($bag[$key]) && $bag[$key] !== '' && $bag[$key] !== null) {
                return max(0, (int)$bag[$key]);
            }
        }
        if (\class_exists(\Weline\Theme\Helper\ThemeData::class)) {
            try {
                $theme = \Weline\Theme\Helper\ThemeData::getCurrentTheme();
                if ($theme && $theme->getId()) {
                    return max(0, (int)$theme->getId());
                }
            } catch (\Throwable) {
            }
        }

        return 0;
    }

    /**
     * Canonical layout name for cache keys: prefer explicit name, else `{type}.{option}`.
     *
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $bag Dictionary / entry / request bag
     */
    public static function resolveLayoutName(array $parts = [], array $bag = []): string
    {
        $explicit = \trim((string)($parts['layout_name'] ?? $bag['_layout_name'] ?? $bag['layout_name'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $type = \trim((string)($parts['layout_type'] ?? $bag['_layout_type'] ?? $bag['layout_type'] ?? $bag['page_type'] ?? ''));
        $option = \trim((string)($parts['layout_option'] ?? $bag['_layout_option'] ?? $bag['layout_option'] ?? ''));
        if (($type === '' || $option === '') && \class_exists(\Weline\Framework\Runtime\RequestContext::class)) {
            try {
                $fromRequest = \trim((string)\Weline\Framework\Runtime\RequestContext::get(self::REQUEST_LAYOUT_NAME_KEY, ''));
                if ($fromRequest !== '' && \str_contains($fromRequest, '.')) {
                    [$reqType, $reqOption] = \explode('.', $fromRequest, 2);
                    if ($type === '') {
                        $type = \trim($reqType);
                    }
                    if ($option === '') {
                        $option = \trim($reqOption);
                    }
                } elseif ($fromRequest !== '' && $type === '') {
                    $type = $fromRequest;
                }
                if ($option === '' && \class_exists(\Weline\Theme\Api\Layout\LayoutIdentity::class)) {
                    $identity = \Weline\Framework\Runtime\RequestContext::get(
                        \Weline\Theme\Api\Layout\LayoutIdentity::REQUEST_CONTEXT_KEY,
                    );
                    if ($identity instanceof \Weline\Theme\Api\Layout\LayoutIdentity) {
                        $option = \trim((string)$identity->layoutOption);
                    }
                }
            } catch (\Throwable) {
            }
        }
        if ($type !== '' && $option !== '') {
            return $type . '.' . $option;
        }
        if ($type !== '') {
            return $type;
        }

        return $option;
    }

    /**
     * Normalize @widget.cache_vary — the extra key dimensions a widget opts into.
     *
     * Widget output is keyed by identity/template/node/product/offer/layout/theme/
     * env/config-digest. Some templates additionally vary by inputs outside that set:
     * `path` — output depends on the request path itself (category-filters extracts
     * the category from the URI and builds department/price/attribute panels per
     * category). Unknown tokens are dropped; absent/empty → no extra variance.
     *
     * @return list<string>
     */
    public static function normalizeCacheVary(mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = \preg_split('/[\s,]+/', \strtolower(\trim($raw))) ?: [];
        }
        if (!\is_array($raw)) {
            return [];
        }
        $allowed = ['path' => true];
        $vary = [];
        foreach ($raw as $token) {
            $token = \strtolower(\trim((string)$token));
            if ($token !== '' && isset($allowed[$token])) {
                $vary[$token] = true;
            }
        }

        return \array_keys($vary);
    }

    /**
     * Cache-key path dimension for `cache_vary=path` widgets. Mirrors the resolution
     * chain templates themselves use (WELINE_ORIGIN_REQUEST_URI → REQUEST_URI →
     * getUri → parse path → lowercase trim) so the key varies exactly by what the
     * template reads. Offline/CLI renders share the constant `nouri` leaf — correct,
     * since those renders have no path to vary by either.
     */
    public static function requestPathSegment(): string
    {
        try {
            /** @var \Weline\Framework\Http\Request $request */
            $request = \Weline\Framework\Manager\ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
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
     * Stable fingerprint of instance business params (excludes framework noise).
     *
     * @param array<string, mixed> $bag
     */
    public static function paramDigest(array $bag): string
    {
        $noise = [
            'theme_component',
            'theme_component_meta',
            'config',
            'children',
            'preview_mode',
            'editor_mode',
            'node_uid',
            '_node_uid',
            '_widget_instance_key',
            '_cache',
            'cache',
            '_cache_share',
            'cache_share',
            '_share',
            'share',
            '_layout_name',
            'layout_name',
            '_layout_type',
            'layout_type',
            '_layout_option',
            'layout_option',
            'page_type',
            'theme_id',
            '_theme_id',
        ];
        $clean = [];
        foreach ($bag as $key => $value) {
            $k = (string)$key;
            if ($k === '' || \in_array($k, $noise, true)) {
                continue;
            }
            if (\str_starts_with($k, '_')) {
                continue;
            }
            $clean[$k] = $value;
        }
        self::ksortRecursive($clean);

        return \hash(
            'sha256',
            (string)\json_encode($clean, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * @param array<string, mixed> $configForDigest Stable widget config bag (node params).
     * @param array{
     *   identity?: string,
     *   template_path?: string,
     *   node_uid?: string,
     *   product_id?: int,
     *   offer_id?: int,
     *   ttl?: int,
     *   share?: bool|string|int,
     *   theme_id?: int,
     *   layout_name?: string,
     *   layout_type?: string,
     *   layout_option?: string
     * } $parts
     */
    public static function buildKey(array $parts, array $configForDigest = []): string
    {
        $templatePath = (string)($parts['template_path'] ?? '');
        $mtime = 0;
        $size = 0;
        if ($templatePath !== '' && \is_file($templatePath)) {
            $stat = @\stat($templatePath);
            if (\is_array($stat)) {
                $mtime = (int)($stat['mtime'] ?? 0);
                $size = (int)($stat['size'] ?? 0);
            }
        }

        $configDigest = self::paramDigest($configForDigest);
        $share = self::resolveShare($parts, $configForDigest);
        $shareTier = $share ? self::SHARE_TIER_FRAMEWORK : self::SHARE_TIER_THEME;
        $layoutName = $share
            ? self::SHARED_LAYOUT_TOKEN
            : self::resolveLayoutName($parts, $configForDigest);
        $themeSeg = $share
            ? self::SHARED_THEME_TOKEN
            : (string)self::resolveThemeId($parts, $configForDigest);

        // Logical payload only — lang/currency/website enter via KeyBuilder system build.
        $logical = \implode('|', [
            (string)($parts['identity'] ?? ''),
            $templatePath,
            (string)$mtime,
            (string)$size,
            (string)($parts['node_uid'] ?? ''),
            (string)max(0, (int)($parts['product_id'] ?? 0)),
            (string)max(0, (int)($parts['offer_id'] ?? 0)),
            $shareTier,
            $layoutName,
            $themeSeg,
            $configDigest,
            (string)max(0, (int)($parts['ttl'] ?? 0)),
        ]);

        return KeyBuilder::buildEnvironmentScoped(
            'widget.output',
            $logical,
            [
                'cache_version' => self::CACHE_VERSION,
                'widget_context' => 'ttl',
            ],
            [
                // Same as hook chrome: reuse across routes; keep website/lang/currency.
                'area_route' => false,
            ],
        );
    }

    /**
     * @param callable():string $builder
     */
    public static function remember(int $ttl, string $cacheKey, callable $builder): string
    {
        $ttl = self::normalizeTtl($ttl);
        if ($ttl < 1 || $cacheKey === '') {
            $html = $builder();

            return \is_string($html) ? $html : '';
        }

        $cached = TemplateFragmentOutputCache::get($cacheKey, $ttl);
        if (($cached['status'] ?? '') !== 'miss' && \is_string($cached['html'] ?? null)) {
            return (string)$cached['html'];
        }

        $html = $builder();
        $html = \is_string($html) ? $html : '';
        if ($html !== '') {
            TemplateFragmentOutputCache::set($cacheKey, $html, $ttl);
        }

        return $html;
    }

    /** @param array<string, mixed> $data */
    private static function ksortRecursive(array &$data): void
    {
        \ksort($data);
        foreach ($data as &$value) {
            if (\is_array($value)) {
                self::ksortRecursive($value);
            }
        }
        unset($value);
    }
}
