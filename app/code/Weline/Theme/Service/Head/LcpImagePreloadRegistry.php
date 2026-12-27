<?php

declare(strict_types=1);

namespace Weline\Theme\Service\Head;

use Weline\Framework\Runtime\RequestContext;

/**
 * Request-scoped LCP image preload bag published by page layouts.
 *
 * Why outside Template / chrome partial bags: chrome head partials
 * (partials/head/assets-prefix.phtml) are cached route-invariantly, so any
 * $REQUEST_URI check inside them freezes the first renderer's verdict for the
 * whole site. Layouts publish the canonical LCP image URL here, and
 * InjectLcpImagePreload injects it into <head> on fetch_file_after — before FPC
 * writes the per-URL HTML cache.
 */
final class LcpImagePreloadRegistry
{
    public const REQUEST_KEY = 'theme.head.lcp_image_preload_url.v1';

    public static function publish(string $imageUrl): void
    {
        $url = trim($imageUrl);
        if (!self::isSafeUrl($url)) {
            return;
        }
        RequestContext::set(self::REQUEST_KEY, $url);
        RequestContext::sharedSet(self::REQUEST_KEY, $url);
    }

    public static function pull(): string
    {
        $shared = RequestContext::sharedGet(self::REQUEST_KEY, null);
        $url = is_string($shared) && $shared !== '' ? $shared : (string)RequestContext::get(self::REQUEST_KEY, '');
        return self::isSafeUrl($url) ? $url : '';
    }

    private static function isSafeUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 512) {
            return false;
        }
        if (!str_starts_with($url, '/') && !str_starts_with($url, 'https://')) {
            return false;
        }
        return preg_match('/[\x00-\x1F\x7F"\'<>`]/', $url) !== 1;
    }
}
