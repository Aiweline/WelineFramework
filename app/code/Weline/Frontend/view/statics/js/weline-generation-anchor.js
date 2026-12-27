/**
 * 世代锚点对齐（Task 4 · 2026-11-01）——前端**唯一**判定"页面是否落后"的地方。
 *
 * 背景：FPC 叶里原本内嵌 `themePublishedVersionId` / `assetVersion`，签章 Cookie 里也有
 * `page_generation`，两边都有值却**没有任何代码比对**，且 `ensureScopeStamp()` 被
 * `isScopeStampAlreadyEnsured()` 短路 → 永远发现不了不一致。
 *
 * 新锚点：`generation_uid = {deploy_build}~{theme_generation}`，由服务端
 * `GenerationRegistry` 统一提供（页面侧写 `Weline.config.generationUid`）。
 * `themePublishedVersionId` / `assetVersion` **不再参与任何判定**，只进日志。
 *
 * 三条防循环硬规则：
 *  - R1 单调：只认"新一代"，任何"把新签章降级成旧值"的方向一律禁止；
 *  - R2 单锚点：**比较用 generation_uid，导航用 page_generation_token**；
 *  - R3 终态：锚点一致即写 sessionStorage，后续加载零请求。
 */
(function (global) {
    'use strict';

    const LAST_ALIGNED_KEY = 'weline.storefront_last_aligned_anchor';
    const MIN_INTERVAL_MS = 30000;
    const STATE_KEY = 'weline.storefront_anchor_align_at';

    const config = () => (global.Weline && global.Weline.config) || {};

    /** 页面锚点：只读 generationUid / data-weline-generation；缺失返回 ''。 */
    const readPageAnchor = () => {
        try {
            const fromConfig = String(config().generationUid || '').trim();
            if (fromConfig !== '') {
                return fromConfig;
            }
            const el = global.document && global.document.documentElement;
            const fromAttr = el && el.getAttribute ? String(el.getAttribute('data-weline-generation') || '').trim() : '';
            return fromAttr;
        } catch (_e) {
            return '';
        }
    };

    const readUrlToken = () => {
        try {
            const url = new URL(global.location.href);
            const token = String(url.searchParams.get('w_pg') || '').trim().toLowerCase();
            return /^[a-f0-9]{16}$/.test(token) ? token : '';
        } catch (_e) {
            return '';
        }
    };

    /** R1：只认"新一代"。a 比 b 新返回 true；无法比较返回 false（不比就前进）。 */
    const anchorNewer = (a, b) => {
        a = String(a || '').trim();
        b = String(b || '').trim();
        if (a === '' || b === '' || a === b) {
            return false;
        }
        const build = (v) => {
            const i = v.indexOf('~');
            return i < 0 ? v : v.slice(0, i);
        };
        // 部署号不同：以部署号字典序作为单调方向（部署号是内容指纹，不做大小假设时只认"不同"）
        const buildA = build(a);
        const buildB = build(b);
        if (buildA !== buildB) {
            return true; // 版本不同即视为需要跟进，由服务端 token 决定方向
        }
        return false;
    };

    const readLastAligned = () => {
        try {
            return String(global.sessionStorage.getItem(LAST_ALIGNED_KEY) || '');
        } catch (_e) {
            return '';
        }
    };

    const writeLastAligned = (anchor) => {
        try {
            global.sessionStorage.setItem(LAST_ALIGNED_KEY, String(anchor || ''));
        } catch (_e) {
            /* ignore */
        }
    };

    /** 落盘携带 Cookie：后续无 w_pg 请求（含刷新/回退）按此版本选桶并绕过 CDN。 */
    const persistPageGenCookie = (token) => {
        const normalized = String(token || '').trim().toLowerCase();
        if (!/^[a-f0-9]{16}$/.test(normalized)) {
            return;
        }
        try {
            const secure = global.location && global.location.protocol === 'https:' ? '; Secure' : '';
            global.document.cookie = 'weline_page_gen=' + normalized
                + '; Path=/; Max-Age=31536000; SameSite=Lax' + secure;
        } catch (_e) {
            /* ignore */
        }
    };

    const throttled = () => {
        try {
            const last = Number(global.sessionStorage.getItem(STATE_KEY) || 0) || 0;
            const now = Date.now();
            if (last > 0 && (now - last) < MIN_INTERVAL_MS) {
                return true;
            }
            global.sessionStorage.setItem(STATE_KEY, String(now));
        } catch (_e) {
            /* ignore */
        }
        return false;
    };

    /**
     * 页面加载后调用一次。返回 true 表示"已对齐/无需动作"，false 表示"需要跟进"。
     * 不直接导航：导航交给 `navigateToPageToken`，由调用方决定（R2）。
     */
    const ensureScopeAnchorAligned = async () => {
        const pageAnchor = readPageAnchor();
        const lastAligned = readLastAligned();
        // R3 终态：本 tab 已对齐过同一锚点 → 零请求
        if (pageAnchor !== '' && pageAnchor === lastAligned) {
            return { aligned: true, reason: 'terminal' };
        }
        if (typeof global.fetch !== 'function') {
            return { aligned: false, reason: 'no_fetch' };
        }
        if (throttled()) {
            return { aligned: false, reason: 'throttled' };
        }

        let payload = null;
        try {
            // 自动检查必须取源站最新世代：POST 本不进 CDN 缓存，再显式 no-store 防边缘/浏览器旧副本。
            // 8s JS 主动超时（AbortController abort 不触发浏览器 net::ERR_TIMED_OUT 控制台错误），由下方 catch 静默兜底。
            const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
            const timer = ctrl ? global.setTimeout(() => ctrl.abort(), 8000) : null;
            let resp;
            try {
                resp = await global.fetch('/api/frontend/scope-bootstrap', {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({}),
                    ...(ctrl ? { signal: ctrl.signal } : {}),
                });
            } finally {
                if (timer !== null) global.clearTimeout(timer);
            }
            if (resp.status === 204) {
                // rollout-off 无签证模式：没有世代回包可学，交给 QueryBin 409 车道纠正。
                return { aligned: true, reason: 'rollout_off' };
            }
            payload = await resp.json();
        } catch (_e) {
            return { aligned: false, reason: 'request_failed' };
        }
        if (!payload || payload.ok === false) {
            return { aligned: false, reason: 'denied' };
        }

        const serverAnchor = String(payload.generation_uid || '').trim();
        const acceptable = Array.isArray(payload.acceptable_generation_uids)
            ? payload.acceptable_generation_uids.map((v) => String(v || '').trim()).filter(Boolean)
            : [];
        const serverToken = String(payload.page_generation_token || '').trim().toLowerCase();

        // 一致 → 终态
        if (serverAnchor !== '' && serverAnchor === pageAnchor) {
            writeLastAligned(pageAnchor);
            persistPageGenCookie(serverToken);
            return { aligned: true, reason: 'match', anchor: pageAnchor };
        }
        // 页面锚点仍在 3 版窗口内 → 正常服务，不跟进（携带 Cookie 已指向最新，后续页直接最新桶）
        if (pageAnchor !== '' && acceptable.indexOf(pageAnchor) >= 0) {
            writeLastAligned(pageAnchor);
            persistPageGenCookie(serverToken);
            return { aligned: true, reason: 'in_window', anchor: pageAnchor };
        }
        // 老缓存叶没有新锚点 → 只标记，不导航（避免旧页面反复跳）
        if (pageAnchor === '') {
            writeLastAligned(serverAnchor);
            return { aligned: true, reason: 'legacy_page', anchor: serverAnchor };
        }
        // R2：已完成在同一个桶里（URL token 相同）→ 只重签，不导航
        const urlToken = readUrlToken();
        if (serverToken !== '' && serverToken === urlToken) {
            writeLastAligned(serverAnchor);
            persistPageGenCookie(serverToken);
            return { aligned: true, reason: 'same_bucket', anchor: serverAnchor };
        }

        // R2.5 锚点结构不可比时禁止导航：页面锚点带 `~theme` 而服务端只回裸部署号
        // （或服务端根本给不出 uid），说明 scope-bootstrap 没解析到与页面渲染同一条
        // 主题链（API 路由无 ThemeApplicationContext、站点 hosts 未登记等），"谁新"
        // 无从判定。此时 location.replace 只是把每次冷启动变成一次无效重载，
        // 还会打断正在进行的交互（面板点击、表单输入）。不写终态：服务端日后
        // 恢复链解析后仍能正常跟进。
        const pageHasThemeSegment = pageAnchor.indexOf('~') >= 0;
        const serverHasThemeSegment = serverAnchor.indexOf('~') >= 0;
        if (serverAnchor === '' || (pageHasThemeSegment && !serverHasThemeSegment)) {
            return { aligned: true, reason: 'incomparable_anchor', anchor: pageAnchor };
        }

        return {
            aligned: false,
            reason: anchorNewer(serverAnchor, pageAnchor) ? 'server_newer' : 'unknown',
            anchor: serverAnchor,
            token: serverToken,
        };
    };

    /** R2：导航只认服务端下发的 page_generation_token。 */
    const navigateToPageToken = (token) => {
        const normalized = String(token || '').trim().toLowerCase();
        if (!/^[a-f0-9]{16}$/.test(normalized)) {
            return false;
        }
        persistPageGenCookie(normalized);
        try {
            const url = new URL(global.location.href);
            url.searchParams.set('w_pg', normalized);
            global.location.replace(url.toString());
            return true;
        } catch (_e) {
            return false;
        }
    };

    // ?w_pg= 落地（Nginx 盘命中、PHP 无机会下发）时由 JS 先把版本带进浏览器。
    persistPageGenCookie(readUrlToken());
    // 畸形携带值永远选不中桶：清掉，回到 current 正常服务。
    try {
        const match = String(global.document.cookie || '').match(/(?:^|;\s*)weline_page_gen=([^;]*)/);
        if (match && !/^[a-f0-9]{16}$/.test(String(match[1] || '').trim().toLowerCase())) {
            global.document.cookie = 'weline_page_gen=; Path=/; Max-Age=0; SameSite=Lax';
        }
    } catch (_e) {
        /* ignore */
    }

    global.WelineGenerationAnchor = {
        readPageAnchor,
        anchorNewer,
        ensureScopeAnchorAligned,
        navigateToPageToken,
        LAST_ALIGNED_KEY,
        MIN_INTERVAL_MS,
    };
})(typeof window !== 'undefined' ? window : globalThis);
