<?php

declare(strict_types=1);

namespace Weline\Theme\Service\Cdn;

/**
 * 把「哪些文件变了」翻译成「哪些页面/缓存前缀要失效」。
 *
 * 这是 CDN 渐进失效（P1–P7）的判定核心，不需要任何凭据即可测试：给它一组变更路径，
 * 它只回答「共享失效 / 精确页面 / 前缀」三类结果，真正去 purge 的适配器在外面。
 *
 * 规则（与全局区契约定下的影响面对齐）：
 *
 * - 全局区片段（`view/theme/base/**`、`frontend/widget/base/**`）→ **shared**：全站每页都有它。
 * - chrome / partials（`frontend/partials/**`、`view/theme/frontend/partials/**`）→ **shared**：外壳级。
 * - 布局（`frontend/layouts/{type}/**`）→ **exact**：只影响该布局对应的页面类型。
 * - 静态资源（`view/statics/**`、`/assets/**`）→ **static**：产出精确静态 URL purge 目标
 *   （D-FW-12：2026-11-01 起静态 URL 按用户指令**不再携带内容指纹**，却挂 immutable
 *   一年缓存——「走 ?v= 不需要失效」的前提已不成立，内容更新必须 purge 路径本身）。
 * - 其他路径 → 保守按 **shared** 处理（宁可多失效，不可漏失效）。
 */
final class GlobalRegionImpactResolver
{
    /** @return array{shared:bool,exact:list<string>,static:bool,prefixes:list<string>,static_urls:list<string>,reasons:array<string,string>} */
    public function resolve(array $changedPaths): array
    {
        $result = [
            'shared' => false,
            'exact' => [],
            'static' => false,
            'prefixes' => [],
            'static_urls' => [],
            'reasons' => [],
        ];

        foreach ($changedPaths as $path) {
            $normalized = \str_replace('\\', '/', \trim((string)$path));
            if ($normalized === '') {
                continue;
            }
            $this->classify($normalized, $result);
        }

        $result['exact'] = \array_values(\array_unique($result['exact']));
        $result['prefixes'] = \array_values(\array_unique($result['prefixes']));
        $result['static_urls'] = \array_values(\array_unique(\array_filter($result['static_urls'])));
        if ($result['shared']) {
            // 共享失效优先：全局内容变了，精确列表没有意义，避免上层再按 exact 小范围清理。
            // 静态 URL 目标不受 shared 抑制——「/」前缀 purge 在多数 CDN 不覆盖
            // 长缓存静态对象的精确条目（实测 CF 按 URL 独立键控）。
            $result['exact'] = [];
        }

        return $result;
    }

    /** @param array{shared:bool,exact:list<string>,static:bool,prefixes:list<string>,static_urls:list<string>,reasons:array<string,string>} $result */
    private function classify(string $path, array &$result): void
    {
        if ($this->isStatic($path)) {
            $result['static'] = true;
            foreach ($this->staticUrlCandidates($path) as $url) {
                $result['static_urls'][] = $url;
            }
            $result['reasons'][$path] = 'static:unversioned_url_purge';

            return;
        }

        if ($this->isGlobalRegionFragment($path)) {
            $result['shared'] = true;
            $result['reasons'][$path] = 'shared:global_region_fragment';

            return;
        }

        if ($this->isChromePartial($path)) {
            $result['shared'] = true;
            $result['reasons'][$path] = 'shared:chrome_partial';

            return;
        }

        $layoutType = $this->layoutType($path);
        if ($layoutType !== null) {
            $result['exact'][] = $layoutType;
            $result['reasons'][$path] = 'exact:layout:' . $layoutType;

            return;
        }

        $result['shared'] = true;
        $result['reasons'][$path] = 'shared:unknown_conservative';
    }

    private function isStatic(string $path): bool
    {
        return \str_contains($path, '/view/statics/')
            || \str_contains($path, '/frontend/assets/')
            || \str_contains($path, '/view/theme/frontend/assets/');
    }

    private function isGlobalRegionFragment(string $path): bool
    {
        return \str_contains($path, '/view/theme/base/')
            || \str_contains($path, '/frontend/widget/base/');
    }

    private function isChromePartial(string $path): bool
    {
        return \str_contains($path, '/frontend/partials/')
            || \str_contains($path, '/view/theme/frontend/partials/')
            || \str_contains($path, '/view/hooks/');
    }

    /** `…/frontend/layouts/{type}/{file}.phtml` → `{type}` */
    private function layoutType(string $path): ?string
    {
        if (\preg_match('#/frontend/layouts/([a-z0-9_-]+)/#i', $path, $m) === 1) {
            return \strtolower($m[1]);
        }

        return null;
    }

    /**
     * 变更文件 → 需 purge 的精确静态 URL 路径候选（D-FW-12）。
     *
     * 已证实的两种生产形态：
     * - 设计主题资产 `app/design/{Vendor}/{theme}/{area}/assets/{rest}`
     *   → `/static/{Vendor}/{theme}/{area}/assets/{rest}`（pub/static 扁平镜像，nginx 直出）；
     * - 模块静态 `app/code/{Vendor}/{Module}/view/statics/{rest}`
     *   → `/static/{Vendor}/{Module}/{rest}`（flat 树）。
     * purge 不存在的路径是无害幂等操作，候选宁多勿漏。`.js` 额外带 `.min.js` 同伴
     * （deploy pipeline 的双写契约）。
     *
     * @return list<string>
     */
    private function staticUrlCandidates(string $path): array
    {
        $normalized = \str_replace('\\', '/', \trim($path));
        $urls = [];

        // 模块静态：…/app/code/{Vendor}/{Module}/view/statics/{rest}（仓库相对路径无引导斜杠，(?:^|/) 双兼容）
        if (\preg_match('#(?:^|/)app/code/([A-Za-z0-9]+)/([A-Za-z0-9]+)/view/statics/(.+)$#', $normalized, $m) === 1) {
            $urls[] = '/static/' . $m[1] . '/' . $m[2] . '/' . $m[3];
        }
        // 设计主题资产：…/app/design/{Vendor}/{theme}/{area}/assets/{rest}
        if (\preg_match('#(?:^|/)app/design/([A-Za-z0-9]+)/([A-Za-z0-9_-]+)/((?:frontend|backend))/assets/(.+)$#', $normalized, $m) === 1) {
            $urls[] = '/static/' . $m[1] . '/' . $m[2] . '/' . $m[3] . '/assets/' . $m[4];
        }
        // 已发布 URL 形态直接传入（pub/static/...）：剥根即用。
        if (\preg_match('#(?:^|/)pub/static/(.+)$#', $normalized, $m) === 1) {
            $urls[] = '/static/' . $m[1];
        }

        foreach (\array_values($urls) as $url) {
            if (\preg_match('/\.(js|mjs)$/i', $url) === 1 && \preg_match('/\.min\.(js|mjs)$/i', $url) !== 1) {
                $urls[] = (string)\preg_replace('/\.(js|mjs)$/i', '.min.$1', $url);
            }
        }

        return \array_values(\array_unique(\array_filter($urls)));
    }
}
