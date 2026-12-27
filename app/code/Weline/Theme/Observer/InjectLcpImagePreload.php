<?php

declare(strict_types=1);

namespace Weline\Theme\Observer;

use Weline\Framework\App\Env;
use Weline\Framework\Event\Event;
use Weline\Framework\Event\ObserverInterface;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\RequestContext;
use Weline\Framework\View\Template;
use Weline\Theme\Helper\ThemeData;
use Weline\Theme\Helper\ThemePathResolver;
use Weline\Theme\Model\WelineTheme;
use Weline\Theme\Service\Head\LcpImagePreloadRegistry;
use Weline\Theme\Service\ThemeContextService;
use Weline\Theme\Service\ThemeHeadChromeCssPack;

/**
 * Injects the current request's LCP image preload into <head> on fetch_file_after
 * (before FPC writes per-URL HTML).
 *
 * Source order:
 *   1. Explicit request bag LcpImagePreloadRegistry (controllers/services);
 *   2. Current design theme manifest partials/head/theme-lcp-preload.php,
 *      looked up by current request layoutType (same pin key and lookup keys as
 *      ThemeHeadChromeCssPack overlay leaves — never frozen by chrome/layout bags).
 *
 * Placement: ahead of the first <link rel="preload"> in <head> so the preload
 * scanner fetches the LCP image before bulk CSS pack preloads.
 */
final class InjectLcpImagePreload implements ObserverInterface
{
    public const MANIFEST_RELATIVE = 'partials/head/theme-lcp-preload.php';

    public function execute(Event &$event): void
    {
        $html = (string)$event->getData('content');
        if ($html === '' || stripos($html, '</head>') === false) {
            return;
        }

        try {
            $request = ObjectManager::getInstance(\Weline\Framework\Http\Request::class);
            if ($request->isBackend() || $request->isApiBackend()) {
                return;
            }
        } catch (\Throwable) {
            // CLI / unit context without Request: continue.
        }

        $url = LcpImagePreloadRegistry::pull();
        if ($url === '') {
            $url = $this->resolveManifestImageUrl('frontend');
        }
        if ($url === '') {
            return;
        }

        $headEnd = (int)stripos($html, '</head>');
        $head = substr($html, 0, $headEnd);
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        // Idempotent: same image already preloaded in head (e.g. stale partial bag).
        if (str_contains($head, 'as="image"') && str_contains($head, $escapedUrl)) {
            return;
        }

        $tag = "\n<link rel=\"preload\" as=\"image\" href=\"" . $escapedUrl . '" fetchpriority="high" data-weline-lcp-preload="1">' . "\n";
        $anchorPos = null;
        // Insert at the very start of <head> so the preload scanner discovers the LCP image
        // in the first HTML stream chunk, ahead of ~65KB inline critical/tokens CSS blocks.
        if (preg_match('/<head\b[^>]*>/i', $head, $m, PREG_OFFSET_CAPTURE) === 1) {
            $anchorPos = (int)$m[0][1] + strlen($m[0][0]);
        } elseif (preg_match('/<link\b[^>]*\brel=["\']preload["\']/i', $head, $m, PREG_OFFSET_CAPTURE) === 1) {
            $anchorPos = (int)$m[0][1];
        }
        if ($anchorPos === null) {
            return;
        }

        $newHead = substr($head, 0, $anchorPos) . $tag . substr($head, $anchorPos);
        $event->setData('content', $newHead . substr($html, $headEnd));
    }

    public function resolveManifestImageUrl(string $area): string
    {
        try {
            $layoutType = $this->resolveLayoutType();
            if ($layoutType === '') {
                return '';
            }
            $theme = $this->resolveTheme($area);
            if (!$theme instanceof WelineTheme) {
                return '';
            }
            $loaded = $this->loadManifest($area, $theme);
            $manifest = $loaded['list'];
            if ($manifest === [] || $loaded['abs'] === '') {
                return '';
            }
            $entry = null;
            foreach (ThemeHeadChromeCssPack::overlayLayoutLookupKeys($layoutType) as $key) {
                if (isset($manifest[$key]) && is_string($manifest[$key])) {
                    $entry = trim($manifest[$key]);
                    break;
                }
            }
            if ($entry === null || $entry === '') {
                return '';
            }
            return $this->toPublicStaticUrl($entry, $area, $loaded['abs']);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array{list: array<string, mixed>, abs: string}
     */
    private function loadManifest(string $area, WelineTheme $theme): array
    {
        $empty = ['list' => [], 'abs' => ''];
        $moduleInfo = Env::getInstance()->getModuleList()['Weline_Theme'] ?? null;
        if (!is_array($moduleInfo) || !isset($moduleInfo['base_path'])) {
            return $empty;
        }
        $modulePath = rtrim((string)$moduleInfo['base_path'], '/\\')
            . '/view/theme/' . $area . '/' . self::MANIFEST_RELATIVE;
        $pathResolver = ObjectManager::getInstance(ThemePathResolver::class);
        $absolute = $pathResolver->resolveThemeFile($modulePath, $theme);
        if (!is_string($absolute) || $absolute === '' || !is_file($absolute)) {
            return $empty;
        }
        if (str_replace('\\', '/', $absolute) === str_replace('\\', '/', $modulePath)) {
            return $empty;
        }
        $list = include $absolute;
        return ['list' => is_array($list) ? $list : [], 'abs' => $absolute];
    }

    /**
     * Entry is either '/static/...' absolute path or theme-area-relative asset path
     * ('assets/images/...'). Verified against published pub/static before returning.
     */
    private function toPublicStaticUrl(string $entry, string $area, string $manifestAbs): string
    {
        if (str_starts_with($entry, '/static/')) {
            $rel = substr($entry, strlen('/static/'));
            return is_file(rtrim(BP, '/\\') . '/pub/static/' . $rel) ? $entry : '';
        }
        if (str_starts_with($entry, '/')) {
            return '';
        }
        $normAbs = str_replace('\\', '/', $manifestAbs);
        if (preg_match('#/app/design/([^/]+/[^/]+)/#', $normAbs, $m) !== 1) {
            return '';
        }
        $rel = $m[1] . '/' . $area . '/' . ltrim($entry, '/');
        if (is_file(rtrim(BP, '/\\') . '/pub/static/' . $rel)) {
            return '/static/' . $rel;
        }
        return '';
    }

    private function resolveTheme(string $area): ?WelineTheme
    {
        try {
            $themeContext = ObjectManager::getInstance(ThemeContextService::class);
            $resolved = $themeContext->resolveTheme($area);
            if ($resolved instanceof WelineTheme && (int)$resolved->getId() > 0) {
                return $resolved;
            }
        } catch (\Throwable) {
        }
        try {
            $current = ThemeData::getCurrentTheme();
            if ($current instanceof WelineTheme && (int)$current->getId() > 0) {
                return $current;
            }
        } catch (\Throwable) {
        }
        return null;
    }

    private function resolveLayoutType(): string
    {
        try {
            $pinned = trim((string)RequestContext::get('theme.current_layout_name', ''));
            if ($pinned !== '') {
                return $pinned;
            }
        } catch (\Throwable) {
        }
        try {
            $tpl = ObjectManager::getInstance(Template::class);
            if ($tpl instanceof Template) {
                foreach (['layoutType', 'theme.current_layout_name', 'layout_type'] as $key) {
                    $value = trim((string)$tpl->getData($key));
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return '';
    }
}
