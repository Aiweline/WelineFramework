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
    var knownCategories = [];
    var panel = root.querySelector('[data-consent-panel]');
    var customizeBtn = root.querySelector('[data-consent-customize]');
    var categoriesHost = root.querySelector('[data-consent-categories]');

    function syncCategories(result) {
        if (!categoriesHost || !result || !Array.isArray(result.categories) || result.categories.length === 0) {
            return;
        }
        knownCategories = result.categories.slice();
        var granted = result.granted || {};
        result.categories.forEach(function (cat) {
            if (!cat || !cat.code) {
                return;
            }
            var code = String(cat.code);
            var existing = categoriesHost.querySelector('input[data-consent-category="' + code + '"]');
            if (existing) {
                if (cat.required) {
                    existing.checked = true;
                    existing.disabled = true;
                } else if (granted[code] === true) {
                    existing.checked = true;
                }
                return;
            }
            var label = document.createElement('label');
            label.className = 'w-consent-banner__option';
            var input = document.createElement('input');
            input.type = 'checkbox';
            input.value = code;
            input.setAttribute('data-consent-category', code);
            input.checked = Boolean(cat.required || granted[code] === true);
            if (cat.required) {
                input.disabled = true;
            }
            var text = document.createElement('span');
            text.textContent = String(cat.name || code);
            label.appendChild(input);
            label.appendChild(text);
            categoriesHost.appendChild(label);
        });
    }

    function submitConsent(categories, savePreferences) {
        // 先收起：accept 是异步回源，等响应再隐藏会让用户以为没生效而去刷新页面。
        hide();
        runWithApi(function (consent) {
            var payload = { categories: categories };
            if (savePreferences) {
                payload.save_preferences = true;
            }
            return consent.accept(payload);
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
    }

    function collectSelectedCategories() {
        var selected = [];
        root.querySelectorAll('input[data-consent-category]').forEach(function (input) {
            if (input.checked && !input.disabled) {
                selected.push(String(input.value || input.getAttribute('data-consent-category') || ''));
            }
        });
        return selected.filter(Boolean);
    }

    function allOptionalCategories() {
        if (knownCategories.length > 0) {
            return knownCategories
                .filter(function (cat) { return cat && cat.code && !cat.required; })
                .map(function (cat) { return String(cat.code); });
        }
        return ['analytics', 'marketing'];
    }

    root.querySelector('[data-consent-dismiss]')?.addEventListener('click', hide);
    customizeBtn?.addEventListener('click', function () {
        if (!panel) {
            return;
        }
        var nextHidden = !panel.hidden;
        panel.hidden = nextHidden;
        customizeBtn.setAttribute('aria-expanded', nextHidden ? 'false' : 'true');
    });
    root.querySelector('[data-consent-accept]')?.addEventListener('click', function () {
        submitConsent(allOptionalCategories(), true);
    });
    root.querySelector('[data-consent-save]')?.addEventListener('click', function () {
        submitConsent(collectSelectedCategories(), true);
    });
    root.querySelector('[data-consent-essential]')?.addEventListener('click', function () {
        submitConsent([], true);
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
            syncCategories(result);
        }
        if (result && result.recording_enabled !== false && result.show_banner === true) {
            show();
            return;
        }
        hide();
    });
    window.WelineConsentBanner = window.WelineConsentBanner || { ready: true };
}());
