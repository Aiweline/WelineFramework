<?php

declare(strict_types=1);

namespace Weline\Theme\Service;

/**
 * Pure post-render HTML footprint optimizer for storefront full documents.
 *
 * Two provably behavior-preserving transforms (idempotent):
 *  1. Keep exactly one canonical pixel bootstrap script (the header block with
 *     data-weline-pixel-bootstrap) and place it right before </body>. All <script defer>
 *     scripts execute after document parsing, so a synchronous inline script just before
 *     </body> still runs before every defer script and before first user interaction, while
 *     <body> markup parsing in <head> is no longer blocked by ~50KB inline JS.
 *     The body-end fallback IIFE (~45KB) already returns immediately on
 *     window.__WelinePixelLazyScheduled when the canonical script is present; removing it
 *     when the canonical script exists is byte-reducing with zero runtime effect.
 *  2. Collapse identical consecutive-group inline <style> tags (same attrs + body, no
 *     other <style> between them and within a small byte window). Never touches layout-critical.
 */
final class StorefrontHtmlFootprintOptimizer
{
    public static function apply(string $html): string
    {
        $headEnd = stripos($html, '</head>');
        $bodyClose = strripos($html, '</body>');
        if ($headEnd === false || $bodyClose === false) {
            return $html;
        }

        $html = self::dedupeAndRelocatePixelBootstrap($html, $bodyClose);
        $html = self::collapseDuplicateStyles($html);

        return $html;
    }

    private static function dedupeAndRelocatePixelBootstrap(string $html, int $bodyClose): string
    {
        if (!str_contains($html, 'data-weline-pixel-bootstrap')) {
            return $html;
        }

        preg_match_all('~<script\b([^>]*)>(.*?)</script\s*>~is', $html, $m, PREG_OFFSET_CAPTURE);
        $canonical = null;
        $redundantRanges = [];
        foreach ($m[0] as $i => $full) {
            $attrs = (string)$m[1][$i][0];
            $body = (string)$m[2][$i][0];
            $pos = (int)$full[1];
            $len = strlen((string)$full[0]);
            if (stripos($attrs, 'src=') !== false) {
                continue;
            }
            $isCanonical = stripos($attrs, 'data-weline-pixel-bootstrap=') !== false
                && str_contains($body, '__WelinePixelLazyScheduled');
            if ($isCanonical && $canonical === null) {
                $canonical = ['text' => (string)$full[0], 'start' => $pos, 'len' => $len];
                continue;
            }
            // Redundant fallback: inline IIFE that duplicates visitorTrackingConfig and
            // guards on __WelinePixelLazyScheduled, but carries no src and no canonical marker.
            if (!$isCanonical
                && str_contains($body, 'window.__WelinePixelLazyScheduled')
                && str_contains($body, 'visitorTrackingConfig')
                && stripos($attrs, 'data-weline-pixel-bootstrap=') === false
            ) {
                $redundantRanges[] = [$pos, $len];
            }
        }

        if ($canonical === null) {
            return $html;
        }

        // Collect all removal ranges and apply from end to start.
        $ranges = array_merge($redundantRanges, [[$canonical['start'], $canonical['len']]]);
        usort($ranges, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($ranges as [$start, $len]) {
            // Only strip trailing newline(s) left behind so we don't collapse unrelated markup.
            $cutEnd = $start + $len;
            while ($cutEnd < strlen($html) && ($html[$cutEnd] === "\n" || $html[$cutEnd] === "\r")) {
                $cutEnd++;
            }
            $html = substr($html, 0, $start) . substr($html, $cutEnd);
        }

        // Insert canonical script right before </body> (recompute after removals).
        $bodyClose = strripos($html, '</body>');
        if ($bodyClose === false) {
            return $html;
        }
        $prefix = rtrim(substr($html, 0, $bodyClose), "\r\n") . "\n";
        return $prefix . $canonical['text'] . "\n" . substr($html, $bodyClose);
    }

    private static function collapseDuplicateStyles(string $html): string
    {
        preg_match_all('~<style\b([^>]*)>(.*?)</style\s*>~is', $html, $m, PREG_OFFSET_CAPTURE);
        if (count($m[0]) < 2) {
            return $html;
        }
        $seen = [];
        $remove = [];
        foreach ($m[0] as $i => $full) {
            $attrs = (string)$m[1][$i][0];
            $body = (string)$m[2][$i][0];
            if (trim($body) === '' || stripos($attrs, 'layout-critical') !== false) {
                continue;
            }
            $key = $attrs . "\n" . $body;
            $pos = (int)$full[1];
            $end = $pos + strlen((string)$full[0]);
            if (isset($seen[$key])) {
                $prevEnd = $seen[$key];
                $gapLen = $pos - $prevEnd;
                if ($gapLen >= 0 && $gapLen <= 15000) {
                    $between = substr($html, $prevEnd, $gapLen);
                    if (stripos($between, '<style') === false) {
                        $remove[] = [$pos, strlen((string)$full[0])];
                        $seen[$key] = $end;
                        continue;
                    }
                }
            }
            $seen[$key] = $end;
        }
        if ($remove === []) {
            return $html;
        }
        usort($remove, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($remove as [$start, $len]) {
            $html = substr($html, 0, $start) . substr($html, $start + $len);
        }
        return $html;
    }
}
