<?php

declare(strict_types=1);

/*
 * This file was authored by Qiuyefei and belongs to Aiweline.
 * Email: aiweline@qq.com
 * Website: aiweline.com
 * Forum: https://bbs.aiweline.com
 */

namespace Weline\Server\Service\Edge\Nginx;

use Weline\Framework\App\Env;

/**
 * html-disk 边缘 TTL 分组带编译器。
 *
 * 背景（2026-12-10 架构修正）：html-disk HIT 的边缘寿命过去由 nginx 静态块写死
 * （默认 300s），与控制器 @Extra type=fpc ttl=… 完全脱节——源站 policy 一年的页面
 * 边缘 5 分钟就回源，「本地一年、线上 300s」两层皮。修正为按 policy 分组同步：
 *
 * - short 带（policy ≤ 3600，搜索/促销/RSS）：边缘 TTL = policy 自身（精确同步）
 * - stable 带（policy > 3600，PDP/PLP/博客/CMS）：边缘 TTL = stableCap（默认 86400，可配）
 * - 未覆盖路径（含首页兜底）：fallback 带 3600
 *
 * 实现形态：从 generated/framework/controller_extra.php 编译出若干 nginx 正则 location
 * （先匹配先生效），每个 location 复制 try_files 并携带本带的边缘 TTL 字面量；
 * 不命中任何正则的请求落到既有 location /（fallback 带）。
 *
 * 新鲜度主力仍是 namespace 事件失效链（purge 双向）；边缘 TTL 只是 purge 失败时的
 * 兜底预算。本编译器只决定「purge 彻底失灵时边缘最坏活多久」，不改变命中路径。
 */
final class FpcHtmlDiskTtlBandCompiler
{
    /** short/stable 分界（与 FullPageCacheCoordinator::FPC_EDGE_SHORT_BAND_MAX_POLICY_SECONDS 同值）。 */
    private const SHORT_BAND_MAX_POLICY_SECONDS = 3600;

    /** stable 带默认边缘上限（与 Coordinator::DEFAULT_FPC_EDGE_STABLE_CAP_SECONDS 同值）。 */
    private const DEFAULT_STABLE_CAP_SECONDS = 86400;

    /** 未覆盖路径的保守带：比旧 300s 宽、比 stable 窄。 */
    private const FALLBACK_BAND_TTL_SECONDS = 3600;

    /** 单带最多合并的正则条数：防止巨型 location 正则超出 nginx 单行可读性/PCRE 限制。 */
    private const MAX_PATTERNS_PER_LOCATION = 12;

    /**
     * @return list<array{ttl:int, regex:string, comment:string}> 有序 location 组（先匹配先生效），可能为空
     */
    public function compileBands(): array
    {
        $declarations = $this->loadEnabledFpcDeclarations();
        if ($declarations === []) {
            return [];
        }
        $stableCap = $this->stableCapSeconds();

        $shortGroups = [];
        $stablePatterns = [];
        foreach ($declarations as $declaration) {
            $ttl = (int)($declaration['ttl'] ?? 0);
            if ($ttl <= 0) {
                continue;
            }
            foreach ((array)($declaration['patterns'] ?? []) as $pattern) {
                $regex = $this->patternToRegex((string)$pattern);
                if ($regex === null) {
                    continue;
                }
                if ($ttl <= self::SHORT_BAND_MAX_POLICY_SECONDS) {
                    $shortGroups[$ttl][] = $regex;
                } else {
                    $stablePatterns[] = $regex;
                }
            }
        }

        $bands = [];
        // short 带按 TTL 升序、先于 stable：/blog/rss.xml 必须先于 /blog/* 命中（CF/nginx 均先匹配先生效）。
        ksort($shortGroups, SORT_NUMERIC);
        foreach ($shortGroups as $ttl => $regexes) {
            foreach ($this->chunkRegexes($regexes) as $chunk) {
                $bands[] = [
                    'ttl' => (int)$ttl,
                    'regex' => $this->unionRegex($chunk),
                    'comment' => 'short band (policy<=' . self::SHORT_BAND_MAX_POLICY_SECONDS . 's, exact sync)',
                ];
            }
        }
        foreach ($this->chunkRegexes($stablePatterns) as $chunk) {
            $bands[] = [
                'ttl' => $stableCap,
                'regex' => $this->unionRegex($chunk),
                'comment' => 'stable band (policy>3600s, cap=' . $stableCap . ')',
            ];
        }

        return $bands;
    }

    public function fallbackTtlSeconds(): int
    {
        return self::FALLBACK_BAND_TTL_SECONDS;
    }

    private function stableCapSeconds(): int
    {
        $cap = self::DEFAULT_STABLE_CAP_SECONDS;
        try {
            $configured = Env::get('wls.performance.fpc_edge_stable_cap_seconds', self::DEFAULT_STABLE_CAP_SECONDS);
            if (\is_numeric($configured)) {
                $cap = (int)$configured;
            }
        } catch (\Throwable) {
        }

        return max(0, min($cap, self::DEFAULT_STABLE_CAP_SECONDS));
    }

    /**
     * @return list<array{ttl:int, patterns:list<string>}>
     */
    private function loadEnabledFpcDeclarations(): array
    {
        $file = BP . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'controller_extra.php';
        if (!\is_file($file)) {
            return [];
        }
        try {
            $sidecar = (array)(include $file);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ((array)($sidecar['declarations'] ?? []) as $declaration) {
            if (!\is_array($declaration) || (string)($declaration['type'] ?? '') !== 'fpc') {
                continue;
            }
            $attrs = (array)($declaration['attrs'] ?? []);
            if (!\filter_var($attrs['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $patterns = (array)($declaration['public_path_patterns'] ?? []);
            if ($patterns === []) {
                continue;
            }
            $out[] = [
                'ttl' => (int)($attrs['ttl'] ?? 0),
                'patterns' => array_values(array_filter(array_map('strval', $patterns))),
            ];
        }

        return $out;
    }

    /**
     * @Extra public_path_patterns 语法 → nginx 正则（PCRE）。
     * - `**` = 任意后缀（含多层）
     * - `*`  = 单段
     * - 无通配 = 精确匹配（可选 locale 前缀，如 /en_US/product/foo 也命中）
     *
     * 注意：nginx `$uri` 不含 query，locale 前缀形态 /{ll}_{CC}/（见
     * FullPageCacheCoordinator::stripLocaleAndCurrencyPrefixes 的本地化解析）。
     */
    private function patternToRegex(string $pattern): ?string
    {
        $pattern = trim($pattern);
        if ($pattern === '' || $pattern[0] !== '/') {
            return null;
        }
        // 带扩展名的 pattern（/blog/rss.xml、/new-arrivals/rss.xml）不得进入 HTML band：
        // ① 它们命中 isExcludedFrontendPath 的扩展名黑名单，本来就不产 html-disk 叶；
        // ② 更危险的是正则 location 若抢在静态扩展名 location 之前命中，
        //    RSS/XML 响应会被套上 text/html + br 的 HTML 头组，反噬既有行为。
        // 这类 feed 的边缘 TTL 不在本编译器职责内（静态/xml location 语义保持不变）。
        if (\preg_match('/\.[a-z0-9]{2,5}$/i', \str_replace(['**', '*'], '', $pattern)) === 1) {
            return null;
        }
        // locale 前缀可选（一段，形如 /en_US）： annotated patterns 一律写成裸路径。
        $localePrefix = '(?:/[a-z]{2}_[A-Za-z]{2,3})?';
        $tokens = preg_split('/(\*\*|\*)/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!\is_array($tokens)) {
            return null;
        }
        $body = '';
        $hasWildcard = false;
        foreach ($tokens as $token) {
            if ($token === '**') {
                $body .= '.*';
                $hasWildcard = true;
            } elseif ($token === '*') {
                $body .= '[^/]+';
                $hasWildcard = true;
            } else {
                $body .= preg_quote($token, '~');
            }
        }
        // 精确模式尾部不允许吞并兄弟路径（/blog 不得命中 /blogx）；
        // 通配模式自带开放后缀，无需额外边界。
        $tail = $hasWildcard ? '(?:/|$)' : '$';
        // 精确匹配要求整段吃完：/blog 命中 /en_US/blog 但不命中 /blog/x。
        if (!$hasWildcard) {
            return '~^' . $localePrefix . $body . '$~';
        }

        return '~^' . $localePrefix . $body . $tail . '~';
    }

    /**
     * @param list<string> $regexes
     * @return list<list<string>>
     */
    private function chunkRegexes(array $regexes): array
    {
        $regexes = array_values(array_unique($regexes));
        if ($regexes === []) {
            return [];
        }

        return array_chunk($regexes, self::MAX_PATTERNS_PER_LOCATION);
    }

    /**
     * 多条独立正则合并为单条分支联合：(r1)|(r2)。nginx location 正则是 PCRE，
     * 分支各自带 ^$ 锚是合法写法。
     *
     * @param list<string> $regexes 每条形如 ~^…$~（含前导 ~ 分隔符标记）
     */
    private function unionRegex(array $regexes): string
    {
        $bodies = [];
        foreach ($regexes as $regex) {
            // 剥掉前导 ~ 与末尾 ~（本编译器自产，格式固定）。
            $bodies[] = substr(substr($regex, 1), 0, -1);
        }

        return implode('|', array_map(static fn(string $body): string => '(?:' . $body . ')', $bodies));
    }
}
