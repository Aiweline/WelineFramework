/**
 * Cookie consent banner (Weline_Consent).
 * Registered as module `consentBanner` in view/statics/frontend/weline.modules.js;
 * host element declares data-weline-load="consentBanner".
 */
(function () {
    'use strict';
    var root = document.getElementById('weline-consent-banner');
    if (!root) {
        return;
    }
    function hide() { root.hidden = true; }
    function show() { root.hidden = false; }
    // 同意状态回源前保持收起：已同意访客不应先看到告条再消失（闪烁）。
    hide();
    /**
     * 服务端同意状态回写 window：FPC 烘焙页不含每访客状态，像素门闩（GA4/GTM）只读
     * window.__WelineConsentState。优先复用像素侧唯一写入器（含 marketing→ad_storage 映射、
     * 地区回填、weline:consent-changed 广播）；写入器未就位时兜底直写，避免断链。
     */
    function writeback(result) {
        if (!result || typeof result !== 'object') {
            return;
        }
        var granted = result.granted || {};
        var region = result.region || '';
        if (typeof window.__welineWriteConsentState === 'function') {
            window.__welineWriteConsentState(granted, region);
        } else {
            var state = {};
            Object.keys(granted).forEach(function (key) {
                state[key] = granted[key] === true || granted[key] === 'granted' || granted[key] === 'yes' || granted[key] === 1;
            });
            if (state.marketing !== undefined) {
                state.ad_storage = state.marketing;
            }
            state.__ts = Date.now();
            window.__WelineConsentState = state;
            try {
                window.dispatchEvent(new CustomEvent('weline:consent-changed', { detail: { region: String(region || '').toUpperCase() } }));
            } catch (eDispatch) {
            }
        }
        // 跨标签页同步：其它标签页的 storage 监听据此重新水合。
        try {
            window.localStorage.setItem('weline:consent-changed:ping', String(Date.now()));
        } catch (ePing) {
        }
    }
    function runWithApi(run, done) {
        var failed = function () {
            root.setAttribute('data-consent-error', '1');
            show();
        };
        var resolveApi = function () {
            if (window.Weline && typeof Weline.load === 'function') {
                return Weline.load('api');
            }
            if (window.Weline && Weline.Api && Weline.Api.__fallback !== true && typeof Weline.Api.resource === 'function') {
                return Promise.resolve(Weline.Api);
            }
            return Promise.reject(new Error('Weline.Api unavailable'));
        };
        resolveApi().then(function (api) {
            return Promise.resolve(api.resource('consent')).then(run);
        }).then(done).catch(failed);
    }
    var accepted = false;
    root.querySelector('[data-consent-dismiss]')?.addEventListener('click', hide);
    root.querySelector('[data-consent-accept]')?.addEventListener('click', function () {
        // 先收起：accept 是异步回源，等响应再隐藏会让用户以为没生效而去刷新页面。
        hide();
        runWithApi(function (consent) {
            return consent.accept({ categories: ['analytics', 'marketing'] });
        }, function (result) {
            if (result && result.success === true) {
                accepted = true;
                writeback(result);
            }
            if (result && result.success === true && result.show_banner === false) {
                hide();
                return;
            }
            show();
        });
    });
    runWithApi(function (consent) {
        return consent.status({});
    }, function (result) {
        if (accepted) {
            // 迟到的 status 可能是在 accept 之前算出的旧值，不能把刚同意的横幅再弹回来。
            hide();
            return;
        }
        if (result && typeof result === 'object') {
            // 横幅自身也回写服务端真值：与像素侧水合互为补充（时间戳守卫防旧响应覆盖新操作）。
            writeback(result);
        }
        if (result && result.recording_enabled !== false && result.show_banner === true) {
            show();
            return;
        }
        hide();
    });
    window.WelineConsentBanner = window.WelineConsentBanner || { ready: true };
}());
