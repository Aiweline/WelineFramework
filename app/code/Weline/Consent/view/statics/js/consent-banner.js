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
    // 与 pixel.js 共用的串行协调器：所有 consent.status / accept 请求串行执行，并发 status 单飞去重。
    // 这样同一时刻只有一个 consent 请求携带 Set-Cookie 落地，杜绝双冷启动 status 互抢 Cookie 或旧 status 晚于 accept 到达。
    function sharedQueue() {
        if (!window.__WelineConsentQueue) {
            var tail = Promise.resolve();
            var statusInflight = null;
            window.__WelineConsentQueue = {
                run: function (task) {
                    var next = tail.then(task, task);
                    tail = next.then(function () {}, function () {});
                    return next;
                },
                status: function (task) {
                    if (statusInflight) { return statusInflight; }
                    var p = this.run(task);
                    statusInflight = p;
                    var clear = function () { if (statusInflight === p) { statusInflight = null; } };
                    p.then(clear, clear);
                    return p;
                },
                write: function (task) {
                    statusInflight = null;
                    return this.run(task);
                }
            };
        }
        return window.__WelineConsentQueue;
    }

    // 本地已确认镜像：仅记录服务端确认过的同意结果，用于 status 网络失败时不再对已同意访客误弹。
    var MIRROR_KEY = 'weline:consent:confirmed:v1';
    function writeMirror(granted) {
        try {
            window.localStorage.setItem(MIRROR_KEY, JSON.stringify({ ts: Date.now(), granted: granted || {} }));
        } catch (eW) { /* ignore */ }
    }
    function clearMirror() {
        try { window.localStorage.removeItem(MIRROR_KEY); } catch (eC) { /* ignore */ }
    }
    function hasMirror() {
        try {
            var raw = window.localStorage.getItem(MIRROR_KEY);
            if (!raw) { return false; }
            var parsed = JSON.parse(raw);
            return !!(parsed && Number(parsed.ts) > 0);
        } catch (eR) { return false; }
    }

    var API_OPTS = { requestTimeoutMs: 31000, timeoutMs: 31000, bypassCache: true, noCache: true };

    /**
     * @param {Function} run 接收 consent resource 的函数（必须带 options 发起请求）
     * @param {Function} done 成功回调
     * @param {Object} opts { mode: 'status'|'accept', onFailure: Function }
     */
    function runWithApi(run, done, opts) {
        var options = opts || {};
        var failed = function () {
            root.setAttribute('data-consent-error', '1');
            if (typeof options.onFailure === 'function') {
                options.onFailure();
                return;
            }
            if (options.mode === 'status' && (accepted || hasMirror())) {
                // 已有确认记录但本次 status 网络失败：保持收起（像素门闩维持默认拒绝，不损隐私）。
                hide();
                return;
            }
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
        var execute = function () {
            return resolveApi().then(function (api) {
                return Promise.resolve(api.resource('consent')).then(run);
            });
        };
        var promise = options.mode === 'accept'
            ? sharedQueue().write(execute)
            : sharedQueue().status(execute);
        promise.then(function (result) {
            if (typeof done === 'function') { done(result); }
        }).catch(failed);
    }
    var accepted = false;
    var actionEpoch = 0;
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
        root.removeAttribute('data-consent-error');
        var myEpoch = ++actionEpoch;
        var payload = { categories: categories };
        if (savePreferences) {
            payload.save_preferences = true;
        }
        var attempt = function (round) {
            runWithApi(function (consent) {
                return consent.accept(payload, API_OPTS);
            }, function (result) {
                if (myEpoch !== actionEpoch) { return; }
                if (result && result.success === true) {
                    writeback(result);
                    if (result.show_banner === false) {
                        accepted = true;
                        writeMirror(result.granted);
                        hide();
                        return;
                    }
                    // 服务端明确返回仍需展示（存在未决策类别）才重新展示。
                    show();
                    return;
                }
                // result 非 success：服务端未确认，不盲目隐藏也不死循环重弹。
                if (round < 1) {
                    window.setTimeout(function () { if (myEpoch === actionEpoch && !accepted) { attempt(round + 1); } }, 1200);
                    return;
                }
                root.setAttribute('data-consent-error', '1');
            }, {
                mode: 'accept',
                onFailure: function () {
                    if (myEpoch !== actionEpoch || accepted) { return; }
                    if (round < 1) {
                        // 超时/网关抖动可能服务端已提交：延迟 1.2s 自动重试一次（服务端幂等 upsert）。
                        window.setTimeout(function () { if (myEpoch === actionEpoch && !accepted) { attempt(round + 1); } }, 1200);
                        return;
                    }
                    // 重试仍失败：保持像素门闩 fail-closed（追踪不启用），不再把弹窗反复怼回用户脸上。
                    root.setAttribute('data-consent-error', '1');
                }
            });
        };
        attempt(0);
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
    var statusEpoch = actionEpoch;
    runWithApi(function (consent) {
        return consent.status({}, API_OPTS);
    }, function (result) {
        if (accepted || statusEpoch !== actionEpoch) {
            // 迟到的 status 或 accept 后的旧 status 不得把刚同意的横幅再弹回来。
            hide();
            return;
        }
        if (result && typeof result === 'object') {
            // 横幅自身也回写服务端真值：与像素侧水合互为补充（时间戳守卫防旧响应覆盖新操作）。
            writeback(result);
            syncCategories(result);
        }
        if (result && result.recording_enabled !== false && result.show_banner === true) {
            clearMirror();
            show();
            return;
        }
        writeMirror(result && result.granted);
        hide();
    }, { mode: 'status' });
    window.WelineConsentBanner = window.WelineConsentBanner || { ready: true };
}());
