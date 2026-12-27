/**
 * Weline 面板静态壳与异步水合引擎（由页面瘦引子在用户敲 weline 后才加载）。
 *
 * 职责：
 * - 提供 window.WelinePanelRegistry / window.WelinePanelAuditRegistry 全局注册表
 * - 穿章鉴权门（DEV 直通；PROD 校验 URL 穿章或弹窗手填穿章，验证通过才挂载壳 DOM）
 * - 经 BinQuery（Weline.Api）拉取 manifest / 壳 HTML，不做裸 fetch
 * - Tab JS/CSS 按需懒加载、独立容器、LRU keep-alive、二级 Tab parent 渲染
 * - ctx 上下文（query / loadAsset / collapse / expand / switchTab / locate / copy / notify / isVisible）
 */
(function (window, document) {
    'use strict';

    if (window.WelinePanelBoot && window.WelinePanelBoot.__version === '20261225-v1') {
        if (window.__WELINE_PANEL_PENDING_OPEN__ || window.__WELINE_PANEL_RESUME_COLD__) {
            window.__WELINE_PANEL_PENDING_OPEN__ = 0;
            window.WelinePanelBoot.open({ resumeCold: !!window.__WELINE_PANEL_RESUME_COLD__ });
            window.__WELINE_PANEL_RESUME_COLD__ = 0;
        }
        return;
    }

    var PIERCE_STORAGE_KEY = 'weline_panel_pierce';
    var CHILD_STORAGE_PREFIX = 'weline_panel_child_';
    var MAX_KEEP_ALIVE = 3;
    var loadedScripts = {};
    var loadedStyles = {};

    // ---------- 全局注册表 ----------
    var tabDefinitions = {};
    window.WelinePanelRegistry = {
        define: function (id, definition) {
            if (id && definition && typeof definition.mount === 'function') {
                tabDefinitions[String(id)] = definition;
            }
        },
        get: function (id) { return tabDefinitions[String(id)] || null; },
        has: function (id) { return !!tabDefinitions[String(id)]; }
    };

    var auditRuleFns = {};
    window.WelinePanelAuditRegistry = {
        defineRule: function (ruleId, fn) {
            if (ruleId && typeof fn === 'function') {
                auditRuleFns[String(ruleId)] = fn;
            }
        },
        getRule: function (ruleId) { return auditRuleFns[String(ruleId)] || null; }
    };

    // ---------- 存储与穿章 ----------
    function sessionGet(key) {
        try { return window.sessionStorage ? sessionStorage.getItem(key) || '' : ''; } catch (e) { return ''; }
    }
    function sessionSet(key, value) {
        try { if (window.sessionStorage) sessionStorage.setItem(key, value); } catch (e) {}
    }
    function sessionRemove(key) {
        try { if (window.sessionStorage) sessionStorage.removeItem(key); } catch (e) {}
    }

    var memoryPierce = '';
    function urlPierce() {
        try {
            return new URLSearchParams(window.location.search || '').get('w_fpc_pierce') || '';
        } catch (e) { return ''; }
    }
    function getPierce() {
        return memoryPierce || sessionGet(PIERCE_STORAGE_KEY) || urlPierce() || '';
    }
    function setPierce(value) {
        memoryPierce = String(value || '').trim().toLowerCase();
        if (memoryPierce) sessionSet(PIERCE_STORAGE_KEY, memoryPierce);
    }
    function clearPierce() {
        memoryPierce = '';
        sessionRemove(PIERCE_STORAGE_KEY);
    }

    function extractPierceInput(raw) {
        var s = String(raw || '').trim();
        if (!s) return '';
        try {
            var u = new URL(s, window.location.origin);
            var q = u.searchParams.get('w_fpc_pierce');
            if (q) return q.trim().toLowerCase();
        } catch (e) {}
        var m = s.match(/[?&]w_fpc_pierce=([^&\s]+)/i);
        if (m) {
            try { return decodeURIComponent(m[1]).trim().toLowerCase(); } catch (e2) { return m[1].trim().toLowerCase(); }
        }
        return s.toLowerCase();
    }

    // ---------- 静态资源懒加载 ----------
    function loadScriptOnce(url) {
        url = String(url || '').trim();
        if (!url) return Promise.resolve();
        if (loadedScripts[url]) return loadedScripts[url];
        loadedScripts[url] = new Promise(function (resolve, reject) {
            var el = document.createElement('script');
            el.src = url;
            el.async = true;
            el.setAttribute('data-weline-panel-asset', '1');
            el.onload = function () { resolve(url); };
            el.onerror = function () {
                delete loadedScripts[url];
                if (el.parentNode) el.parentNode.removeChild(el);
                reject(new Error('加载脚本失败: ' + url));
            };
            (document.body || document.documentElement).appendChild(el);
        });
        return loadedScripts[url];
    }

    function loadCssOnce(url) {
        url = String(url || '').trim();
        if (!url) return Promise.resolve();
        if (loadedStyles[url]) return loadedStyles[url];
        if (document.querySelector('link[data-weline-panel-css="' + cssEscapeAttr(url) + '"]')) {
            return Promise.resolve(url);
        }
        loadedStyles[url] = new Promise(function (resolve, reject) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = url;
            link.setAttribute('data-weline-panel-css', url);
            link.onload = function () { resolve(url); };
            link.onerror = function () {
                delete loadedStyles[url];
                reject(new Error('加载样式失败: ' + url));
            };
            (document.head || document.documentElement).appendChild(link);
        });
        return loadedStyles[url];
    }

    function cssEscapeAttr(value) {
        return String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    }
    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // ---------- BinQuery 统一通道（不裸 fetch） ----------
    function loadApi() {
        if (window.Weline && typeof window.Weline.load === 'function') {
            return window.Weline.load('api');
        }
        return Promise.reject(new Error('Weline API runtime is unavailable.'));
    }

    function callProviderQuery(provider, operation, params, timeoutMs) {
        var merged = Object.assign({ w_fpc_pierce: getPierce() || '' }, params || {});
        if (!merged.w_fpc_pierce) delete merged.w_fpc_pierce;
        var budget = timeoutMs || 30000;
        return loadApi().then(function (api) {
            var resource = api.resource(provider);
            if (!resource || typeof resource[operation] !== 'function') {
                throw new Error('QueryProvider operation missing: ' + provider + '.' + operation);
            }
            return resource[operation](merged, {
                keepBusinessResult: true,
                silent: true,
                requestTimeoutMs: budget,
                timeoutMs: budget
            });
        }).then(function (result) {
            if (result && result.__weline_panel_response === true && typeof result.body === 'string') {
                try { result = JSON.parse(result.body || '{}'); } catch (e) {}
            }
            if (result && result.code === 'panel_pierce_invalid') {
                if (!isDevMode()) {
                    clearPierce();
                }
            }
            return result;
        });
    }
    window.WelinePanelProviderCall = function (provider, operation, params) {
        return callProviderQuery(provider, operation, params || {});
    };

    function isDevMode() {
        var script = document.querySelector('script[data-weline-panel-bootstrap]');
        return script ? script.getAttribute('data-dev-mode') === '1' : false;
    }

    // ---------- 穿章输入模态框（非原生 prompt） ----------
    function resolvePierceOutcome(candidate) {
        return callProviderQuery('panel_core', 'verifyPierce', {
            candidate: candidate,
            w_fpc_pierce: candidate
        }).then(function (res) {
            if (res && res.success === true && res.valid !== false) {
                return { ok: true, message: '' };
            }
            return { ok: false, message: (res && res.message) || '穿章无效，请核对后重试。' };
        }).catch(function (err) {
            return { ok: false, message: (err && err.message) || '穿章验证请求失败' };
        });
    }

    function promptAndVerify(initialError) {
        var prefillError = initialError || '';
        function loop(errMsg) {
            return new Promise(function (resolve, reject) {
                var wrap = document.createElement('div');
                wrap.id = 'weline-panel-pierce-modal';
                wrap.className = 'weline-pierce-modal';
                wrap.style.cssText = 'position:fixed;inset:0;z-index:2147483646;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.45);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;margin:0;padding:16px;box-sizing:border-box;';
                wrap.setAttribute('role', 'dialog');
                wrap.setAttribute('aria-modal', 'true');
                wrap.innerHTML =
                    '<div class="weline-pierce-dialog" style="box-sizing:border-box;width:min(420px,calc(100vw - 32px));max-width:420px;padding:20px;border-radius:12px;background:#ffffff;color:#0f172a;box-shadow:0 24px 60px rgba(15,23,42,.32);font-size:14px;line-height:1.5;display:block;border:1px solid rgba(15,23,42,.08)">' +
                        '<h3 style="margin:0 0 8px;font-size:16px;font-weight:700;color:#0f172a;line-height:1.4">开发人员穿章验证</h3>' +
                        '<p style="margin:0 0 12px;font-size:12px;color:#475569;line-height:1.6">生产环境需验证开发人员穿章后才能打开面板。可粘贴穿章密钥或带 <code style="font-size:11px">w_fpc_pierce</code> 参数的链接（后台「FPC 穿透签章」可查看复制）。</p>' +
                        '<input type="password" autocomplete="off" aria-label="穿章" placeholder="输入穿章或粘贴带 w_fpc_pierce 的 URL" data-role="input" style="box-sizing:border-box;display:block;width:100%;height:38px;margin:0 0 4px;padding:0 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px;color:#0f172a;background:#fff">' +
                        '<div class="weline-pierce-error" aria-live="polite" data-role="error" style="min-height:20px;margin:6px 0;font-size:12px;color:#b91c1c;line-height:1.4"></div>' +
                        '<div class="weline-pierce-actions" style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px">' +
                            '<button type="button" data-role="cancel" style="height:32px;padding:0 14px;border-radius:6px;border:1px solid #cbd5e1;background:#ffffff;color:#334155;cursor:pointer;font-size:12px">取消</button>' +
                            '<button type="button" data-role="submit" style="height:32px;padding:0 14px;border-radius:6px;border:1px solid #0f172a;background:#0f172a;color:#ffffff;cursor:pointer;font-size:12px;font-weight:600">验证并打开</button>' +
                        '</div>' +
                    '</div>';
                (document.body || document.documentElement).appendChild(wrap);
                var input = wrap.querySelector('[data-role="input"]');
                var errorEl = wrap.querySelector('[data-role="error"]');
                var btn = wrap.querySelector('[data-role="submit"]');
                var closed = false;
                function destroy() {
                    document.removeEventListener('keydown', onKey, true);
                    if (wrap.parentNode) wrap.parentNode.removeChild(wrap);
                }
                function onKey(e) {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        e.stopPropagation();
                        closed = true;
                        destroy();
                        reject(new Error('cancelled'));
                    } else if (e.key === 'Enter' && e.target === input) {
                        e.preventDefault();
                        submit();
                    }
                }
                function submit() {
                    var value = extractPierceInput(input.value);
                    if (!value) { errorEl.textContent = '请输入穿章。'; return; }
                    btn.disabled = true;
                    errorEl.textContent = '正在验证穿章…';
                    resolvePierceOutcome(value).then(function (outcome) {
                        if (closed) return;
                        if (outcome.ok) {
                            closed = true;
                            destroy();
                            resolve(value);
                        } else {
                            btn.disabled = false;
                            errorEl.textContent = outcome.message;
                            input.focus();
                        }
                    });
                }
                wrap.querySelector('[data-role="cancel"]').addEventListener('click', function () {
                    closed = true;
                    destroy();
                    reject(new Error('cancelled'));
                });
                btn.addEventListener('click', submit);
                document.addEventListener('keydown', onKey, true);
                errorEl.textContent = errMsg || '';
                setTimeout(function () { input.focus(); }, 0);
            });
        }
        return loop(prefillError);
    }

    // ---------- 定位与高亮工具 ----------
    var locatorBox = null;
    var locatorLabel = null;
    var locatorTargetEl = null;
    var locatorTimer = 0;

    function ensureLocatorNodes() {
        if (locatorBox && document.body && locatorBox.isConnected) return;
        locatorBox = document.createElement('div');
        locatorBox.setAttribute('data-weline-audit-overlay', 'box');
        locatorBox.style.cssText = 'position:fixed;z-index:1190;pointer-events:none;display:none;box-sizing:border-box;border:3px solid #ef4444;background:rgba(239,68,68,.08);border-radius:3px;box-shadow:0 0 0 2px rgba(255,255,255,.85)';
        locatorLabel = document.createElement('div');
        locatorLabel.setAttribute('data-weline-audit-overlay', 'label');
        locatorLabel.style.cssText = 'position:fixed;z-index:1191;pointer-events:none;display:none;max-width:min(680px,calc(100vw - 24px));padding:6px 10px;border-radius:5px;background:#0f172a;color:#fff;font:12px/1.5 ui-monospace,Menlo,Consolas,monospace;overflow-wrap:anywhere;box-shadow:0 4px 14px rgba(15,23,42,.25)';
        (document.body || document.documentElement).appendChild(locatorBox);
        (document.body || document.documentElement).appendChild(locatorLabel);
    }

    function clearOverlay() {
        locatorTargetEl = null;
        if (locatorTimer) { clearTimeout(locatorTimer); locatorTimer = 0; }
        if (locatorBox) locatorBox.style.display = 'none';
        if (locatorLabel) locatorLabel.style.display = 'none';
    }

    function paintOverlay() {
        if (!locatorTargetEl || !locatorTargetEl.isConnected) { clearOverlay(); return; }
        var rect = locatorTargetEl.getBoundingClientRect();
        if (!rect || (rect.width === 0 && rect.height === 0)) return;
        locatorBox.style.display = 'block';
        locatorBox.style.left = rect.left + 'px';
        locatorBox.style.top = rect.top + 'px';
        locatorBox.style.width = rect.width + 'px';
        locatorBox.style.height = rect.height + 'px';
        var text = locatorLabel.getAttribute('data-text') || '';
        locatorLabel.textContent = text;
        locatorLabel.style.display = 'block';
        var top = rect.top - locatorLabel.offsetHeight - 8;
        if (top < 8) top = Math.min(rect.bottom + 8, window.innerHeight - locatorLabel.offsetHeight - 8);
        locatorLabel.style.top = Math.max(4, top) + 'px';
        locatorLabel.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - locatorLabel.offsetWidth - 8)) + 'px';
    }

    function locateElement(target, meta) {
        meta = meta || {};
        var el = null;
        if (target && target.nodeType === 1) el = target;
        else if (target && target.el && target.el.nodeType === 1) el = target.el;
        else if (typeof target === 'string' && target) {
            try { el = document.querySelector(target); } catch (e) { el = null; }
        } else if (target && target.selector) {
            try { el = document.querySelector(target.selector); } catch (e) { el = null; }
        }
        if (!el || !el.isConnected) return false;

        collapsePanel();
        locatorTargetEl = el;
        ensureLocatorNodes();
        locatorLabel.setAttribute('data-text', String(meta.label || meta.note || el.tagName.toLowerCase()));
        try {
            el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
        } catch (e) {
            el.scrollIntoView();
        }
        window.requestAnimationFrame(function () {
            paintOverlay();
            locatorTimer = window.setTimeout(function () {
                // 定位 pin 12 秒后自动收起（小浮卡仍在）
                clearOverlay();
            }, 12000);
        });
        return true;
    }

    window.addEventListener('scroll', function () { if (locatorTargetEl) paintOverlay(); }, { passive: true, capture: true });
    window.addEventListener('resize', function () { if (locatorTargetEl) paintOverlay(); }, { passive: true });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && locatorTargetEl) clearOverlay();
    }, true);

    function copyText(text) {
        text = String(text == null ? '' : text);
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return fallbackCopy(text); });
        }
        return Promise.resolve(fallbackCopy(text));
    }
    function fallbackCopy(text) {
        try {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            var ok = document.execCommand('copy');
            document.body.removeChild(ta);
            return ok;
        } catch (e) { return false; }
    }

    // ---------- 壳控制器状态 ----------
    var ctrl = {
        mounted: false,
        openingPromise: null,
        manifests: [],
        manifestById: {},
        childrenByParent: {},
        activeMainId: '',
        activeDisplayId: '',
        mountInstances: {}, // displayId -> {root, ctx, definition, controller, mountedAt}
        lru: [],
        templateContent: null,
        templateScripts: null
    };

    function panelEl() { return document.getElementById('dev-tool-panel'); }

    function collapsePanel() {
        if (window.DevToolPanel && typeof window.DevToolPanel.collapseSilent === 'function') {
            window.DevToolPanel.collapseSilent();
        } else {
            var p = panelEl();
            if (p) p.classList.add('collapsed');
        }
    }

    function expandPanel() {
        var p = panelEl();
        if (!p) return;
        p.classList.remove('collapsed');
        if (ctrl.activeDisplayId && window.DevToolPanel && typeof window.DevToolPanel.showExternal === 'function') {
            var m = ctrl.manifestById[ctrl.activeDisplayId];
            if (m && !m.builtin_pane) window.DevToolPanel.showExternal(ctrl.activeDisplayId);
        }
    }

    function notify(message, tone) {
        var p = panelEl();
        if (!p) return;
        var box = p.querySelector('.weline-panel-toast-wrap');
        if (!box) {
            box = document.createElement('div');
            box.className = 'weline-panel-toast-wrap';
            p.appendChild(box);
        }
        var item = document.createElement('div');
        item.className = 'weline-panel-toast' + (tone ? ' is-' + tone : '');
        item.textContent = String(message || '');
        box.appendChild(item);
        setTimeout(function () { if (item.parentNode) item.parentNode.removeChild(item); }, 3500);
    }

    function createContext(manifest, rootEl, abortController) {
        var ctx = {
            id: manifest.id,
            module: manifest.module,
            root: rootEl,
            signal: abortController.signal,
            labels: manifest.labels || {},
            manifest: manifest,
            isVisible: function () { return ctrl.activeDisplayId === manifest.id; },
            query: function (operation, params, options) {
                options = options || {};
                if (manifest.allowed_operations && manifest.allowed_operations.indexOf(operation) === -1) {
                    return Promise.reject(new Error('Tab ' + manifest.id + ' 未声明允许的操作: ' + operation));
                }
                if (!manifest.query_provider) {
                    return Promise.reject(new Error('Tab ' + manifest.id + ' 未绑定 query_provider'));
                }
                return callProviderQuery(manifest.query_provider, operation, params || {}, options.timeoutMs);
            },
            loadAsset: function (assets) {
                assets = assets || {};
                var jsList = Array.isArray(assets.js) ? assets.js : (assets.js ? [assets.js] : []);
                var cssList = Array.isArray(assets.css) ? assets.css : (assets.css ? [assets.css] : []);
                var ps = cssList.map(loadCssOnce).concat(jsList.map(loadScriptOnce));
                return Promise.all(ps);
            },
            collapse: collapsePanel,
            expand: expandPanel,
            switchTab: function (id) {
                return activateTabById(id).then(function () { expandPanel(); });
            },
            locate: function (target, meta) {
                return locateElement(target, meta);
            },
            clearHighlight: clearOverlay,
            copy: copyText,
            notify: notify
        };
        return ctx;
    }

    function renderTabBar() {
        var bar = document.querySelector('#dev-tool-panel .dev-tool-tabs');
        if (!bar) return;
        bar.innerHTML = '';
        ctrl.childrenByParent = {};
        ctrl.manifests.forEach(function (m) {
            if (m.parent) {
                if (!ctrl.childrenByParent[m.parent]) ctrl.childrenByParent[m.parent] = [];
                ctrl.childrenByParent[m.parent].push(m);
            }
        });
        Object.keys(ctrl.childrenByParent).forEach(function (k) {
            ctrl.childrenByParent[k].sort(function (a, b) { return (a.order - b.order) || a.id.localeCompare(b.id); });
        });

        ctrl.manifests.filter(function (m) { return !m.parent; }).forEach(function (m) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'dev-tool-tab';
            btn.setAttribute('data-tab', m.id);
            btn.setAttribute('data-order', String(m.order));
            btn.setAttribute('data-dev-tool-action', 'switch-main-tab');
            btn.textContent = m.title || m.id;
            bar.appendChild(btn);
        });

        if (!bar.__welineDelegated) {
            bar.__welineDelegated = true;
            // 捕获阶段拦截按钮点击，避免模板内旧 click 委托再调旧 switchMainTab
            bar.addEventListener('click', function (e) {
                var btn = e.target && e.target.closest ? e.target.closest('.dev-tool-tab[data-tab]') : null;
                if (!btn) return;
                e.preventDefault();
                e.stopImmediatePropagation();
                activateTabById(btn.getAttribute('data-tab')).catch(function (err) {
                    notify((err && err.message) || '标签加载失败', 'error');
                });
            }, true);
        }

        // 二级 Tab 容器插在内容区之前
        var container = document.querySelector('#dev-tool-panel .dev-tool-container');
        var subBar = document.getElementById('weline-panel-subtabs');
        if (!subBar && container) {
            subBar = document.createElement('div');
            subBar.id = 'weline-panel-subtabs';
            subBar.className = 'weline-panel-subtabs';
            subBar.hidden = true;
            container.insertBefore(subBar, container.querySelector('#dev-tool-content'));
        }

        // 头部加「退出授权」按钮
        var actions = document.querySelector('#dev-tool-panel .dev-tool-window-actions');
        if (actions && !actions.querySelector('.weline-auth-logout')) {
            var logoutBtn = document.createElement('button');
            logoutBtn.type = 'button';
            logoutBtn.className = 'weline-auth-logout';
            logoutBtn.textContent = '退出授权';
            logoutBtn.title = '清除本标签页穿章并关闭面板';
            logoutBtn.addEventListener('click', function () {
                logoutAuth();
            });
            actions.insertBefore(logoutBtn, actions.firstChild);
        }
    }

    function renderSubTabBar(mainId, activeChildId) {
        var subBar = document.getElementById('weline-panel-subtabs');
        if (!subBar) return;
        var children = ctrl.childrenByParent[mainId] || [];
        if (!children.length) {
            subBar.hidden = true;
            subBar.innerHTML = '';
            return;
        }
        subBar.hidden = false;
        subBar.innerHTML = '';
        children.forEach(function (child) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'weline-panel-subtab-btn' + (child.id === activeChildId ? ' is-active' : '');
            b.textContent = child.title || child.id;
            b.setAttribute('data-subtab', child.id);
            b.addEventListener('click', function () {
                sessionSet(CHILD_STORAGE_PREFIX + mainId, child.id);
                activateTabById(child.id).catch(function (e) { notify(e.message || '子标签加载失败', 'error'); });
            });
            subBar.appendChild(b);
        });
    }

    function ensureMountInstance(manifest, displayId) {
        var existing = ctrl.mountInstances[displayId];
        if (existing) return Promise.resolve(existing);

        var definition = window.WelinePanelRegistry.get(manifest.id);
        if (!definition) {
            return Promise.reject(new Error('标签 bundle 未注册 mount: ' + manifest.id));
        }

        var rootEl;
        if (manifest.builtin_pane) {
            rootEl = document.getElementById('dev-tool-content');
        } else {
            var wrap = document.getElementById('weline-panel-tab-panes');
            rootEl = wrap.querySelector(':scope > [data-weline-panel-tab="' + cssEscapeAttr(displayId) + '"]');
            if (!rootEl) {
                rootEl = document.createElement('section');
                rootEl.setAttribute('data-weline-panel-tab', displayId);
                rootEl.className = 'weline-panel-provider-pane';
                wrap.appendChild(rootEl);
            }
        }

        var abortController = new AbortController();
        var ctx = createContext(manifest, rootEl, abortController);
        var instance = { definition: definition, root: rootEl, ctx: ctx, controller: abortController };

        // 若非内建，保持其他扩展 pane 隐藏
        if (!manifest.builtin_pane) {
            window.DevToolPanel.showExternal(displayId);
        }

        return Promise.resolve(definition.mount(rootEl, ctx)).then(function () {
            ctrl.mountInstances[displayId] = instance;
            ctrl.lru = ctrl.lru.filter(function (id) { return id !== displayId; });
            if (!manifest.builtin_pane) ctrl.lru.push(displayId);
            evictLru(displayId);
            return instance;
        }).catch(function (err) {
            if (rootEl && !manifest.builtin_pane) {
                rootEl.innerHTML = '<div class="weline-panel-tab-error">标签渲染失败：' + escapeHtml((err && err.message) || String(err)) + '</div>';
            }
            throw err;
        });
    }

    function evictLru(keepId) {
        while (ctrl.lru.length > MAX_KEEP_ALIVE) {
            var victim = ctrl.lru.shift();
            if (victim === keepId) { ctrl.lru.push(victim); continue; }
            unmountInstance(victim, 'lru');
        }
    }

    function unmountInstance(id, reason) {
        var inst = ctrl.mountInstances[id];
        if (!inst) return;
        try { if (typeof inst.definition.unmount === 'function') inst.definition.unmount(reason || 'unmount'); } catch (e) {}
        try { inst.controller.abort(); } catch (e) {}
        if (inst.root && inst.root.id !== 'dev-tool-content') {
            if (inst.root.parentNode) inst.root.parentNode.removeChild(inst.root);
            else inst.root.innerHTML = '';
        }
        delete ctrl.mountInstances[id];
    }

    function activateTabById(tabId) {
        var manifest = ctrl.manifestById[tabId];
        if (!manifest) return Promise.reject(new Error('未找到标签: ' + tabId));

        var mainId = manifest.parent || manifest.id;
        var mainManifest = ctrl.manifestById[mainId] || manifest;
        var children = ctrl.childrenByParent[mainId] || [];

        var displayId = manifest.id;
        if (!manifest.parent && children.length) {
            var remembered = sessionGet(CHILD_STORAGE_PREFIX + mainId);
            var chosen = children.find(function (c) { return c.id === remembered; }) || children[0];
            displayId = chosen.id;
        }
        var displayManifest = ctrl.manifestById[displayId] || manifest;
        var effectiveDisplayId = displayManifest.id;

        ctrl.activeMainId = mainId;
        ctrl.activeDisplayId = effectiveDisplayId;
        renderSubTabBar(mainId, manifest.parent ? displayId : (children.length ? displayId : ''));

        var loadTasks = [loadScriptOnce(displayManifest.entry.js)];
        if (displayManifest.entry.css) loadTasks.push(loadCssOnce(displayManifest.entry.css));

        return Promise.all(loadTasks).then(function () {
            if (ctrl.activeDisplayId !== effectiveDisplayId) return null; // 用户已切到别的 Tab
            return ensureMountInstance(displayManifest, effectiveDisplayId);
        }).then(function () {
            if (ctrl.activeDisplayId !== effectiveDisplayId) return;
            if (displayManifest.builtin_pane) {
                window.DevToolPanel.showBuiltin(displayManifest.builtin_pane);
            } else {
                window.DevToolPanel.showExternal(effectiveDisplayId);
            }
            try { localStorage.setItem('weline_panel_active_tab', mainId); } catch (e) {}
        });
    }

    function logoutAuth() {
        clearPierce();
        collapsePanel();
        sessionRemove('weline_panel_active_tab');
        notify('已清除本标签页的面板穿章授权，下次打开需重新验证。', 'info');
    }

    function mountShellFragment(html, meta) {
        if (panelEl()) {
            ctrl.mounted = true;
            return;
        }
        var tpl = document.createElement('template');
        tpl.innerHTML = html;
        var scripts = Array.prototype.slice.call(tpl.content.querySelectorAll('script'));
        scripts.forEach(function (s) { if (s.parentNode) s.parentNode.removeChild(s); });

        document.body.appendChild(tpl.content);
        // 执行纯壳自带的内联脚本一次（仅执行我们自己的壳逻辑）
        scripts.forEach(function (oldScript) {
            if (window.__WELINE_PANEL_SHELL_CORE_EXECUTED__) return;
            var s = document.createElement('script');
            s.text = oldScript.textContent || '';
            s.setAttribute('data-weline-shell-core', '1');
            document.body.appendChild(s);
            document.body.removeChild(s);
        });
        window.__WELINE_PANEL_SHELL_CORE_EXECUTED__ = true;

        if (meta && meta.request_id) {
            window.__WELINE_PANEL_CONFIG__ = Object.assign({}, window.__WELINE_PANEL_CONFIG__ || {}, {
                apiBase: 'dev/tool/rest/v1',
                requestId: meta.request_id,
                panelType: meta.panel_type || 'frontend'
            });
            window.__WELINE_DEV_TOOL__ = Object.assign({}, window.__WELINE_DEV_TOOL__ || {}, {
                apiBase: 'dev/tool/rest/v1',
                requestId: meta.request_id
            });
        }
        if (window.DevToolPanel && typeof window.DevToolPanel.collapseSilent === 'function') {
            window.DevToolPanel.collapseSilent();
        }
        ctrl.mounted = true;
    }

    // 内建三件套旧 devToolFetchJson 的适配桥：把固定已知路径映射到 panel_core 显式命名操作，绝不通用转发。
    window.__WELINE_PANEL_BUILTIN_FETCH__ = function (url, options) {
        options = options || {};
        var path = '';
        var query = {};
        try {
            var u = new URL(String(url || ''), window.location.origin);
            var marker = '/dev/tool/rest/v1/';
            var idx = u.pathname.indexOf(marker);
            path = idx !== -1 ? u.pathname.slice(idx + marker.length).replace(/^\/+|\/+$/g, '') : '';
            u.searchParams.forEach(function (v, k) { query[k] = v; });
        } catch (e) {
            return Promise.reject(new Error('无效的请求 URL'));
        }
        var method = String(options.method || 'GET').toUpperCase();
        var body = {};
        if (options.body) {
            try { body = typeof options.body === 'string' ? JSON.parse(options.body) : options.body; } catch (e2) { body = {}; }
        }
        switch (path) {
            case 'routes': return callProviderQuery('panel_core', 'panelRoutes', { type: query.type || 'frontend' });
            case 'routes/search': return callProviderQuery('panel_core', 'panelRoutesSearch', { keyword: query.keyword || '', type: query.type || 'frontend' });
            case 'document/modules': return callProviderQuery('panel_core', 'panelDocModules', {});
            case 'document/search': return callProviderQuery('panel_core', 'panelDocSearch', {
                keyword: query.keyword || '', module: query.module || '',
                page: parseInt(query.page || '1', 10) || 1, size: parseInt(query.size || '20', 10) || 20
            });
            case 'document/detail': return callProviderQuery('panel_core', 'panelDocDetail', { id: parseInt(query.id || '0', 10) || 0 });
            case 'document/catalogs': return callProviderQuery('panel_core', 'panelDocCatalogs', {});
            case 'trace': return callProviderQuery('panel_core', 'panelTrace', { id: String(query.id || '') });
            case 'trace/recent': return callProviderQuery('panel_core', 'panelTraceRecent', {
                limit: parseInt(query.limit || '30', 10) || 30, document_id: query.document_id || ''
            });
            case 'trace/panel': return callProviderQuery('panel_core', 'panelTraceToggle', { enabled: method !== 'GET' ? body.enabled !== false : query.enabled !== '0' });
            case 'trace/tpl-perf': return callProviderQuery('panel_core', 'panelTplPerfToggle', { enabled: body.enabled !== false });
            case 'db/explain': return callProviderQuery('panel_core', 'panelDbExplain', { sql: String(body.sql || '') });
            default:
                return Promise.reject(new Error('Unsupported panel core route: ' + path));
        }
    };

    function openMountedShell(options) {
        options = options || {};
        var bootTag = document.querySelector('script[data-weline-panel-bootstrap]');
        var shellCssUrl = bootTag ? (bootTag.getAttribute('data-shell-css') || '') : '';
        return (shellCssUrl ? loadCssOnce(shellCssUrl) : Promise.resolve())
            .then(function () {
                return null;
            })
            .then(function () {
                if (ctrl.mounted && panelEl()) return callProviderQuery('panel_core', 'manifests', {});
                return callProviderQuery('panel_core', 'panelShell', {}).then(function (res) {
                    if (!res || res.success !== true || !res.html) {
                        throw new Error((res && res.message) || '面板壳渲染失败');
                    }
                    mountShellFragment(res.html, res);
                    return callProviderQuery('panel_core', 'manifests', {});
                });
            })
            .then(function (mres) {
                if (!mres || mres.success !== true || !Array.isArray(mres.manifests)) {
                    throw new Error((mres && mres.message) || '获取 Tab 清单失败');
                }
                ctrl.manifests = mres.manifests;
                ctrl.manifestById = {};
                ctrl.manifests.forEach(function (m) { ctrl.manifestById[m.id] = m; });
                renderTabBar();
                collapsePanel();

                var initialTab = options.initialTab || '';
                if (!initialTab && options.resumeCold) initialTab = 'speed-audit';
                if (!initialTab) {
                    try { initialTab = localStorage.getItem('weline_panel_active_tab') || ''; } catch (e) {}
                    if (!initialTab || !ctrl.manifestById[initialTab]) initialTab = ctrl.manifestById['speed-audit'] ? 'speed-audit' : (ctrl.manifests[0] && ctrl.manifests[0].id) || 'performance';
                }
                return activateTabById(initialTab).then(function () {
                    if (options.expanded !== false && !options.coldResumeKeepCollapsed) {
                        expandPanel();
                    }
                });
            });
    }

    function open(options) {
        options = options || {};
        if (ctrl.openingPromise) {
            return ctrl.openingPromise.then(function (val) {
                if (ctrl.mounted && options.expanded !== false) expandPanel();
                return val;
            });
        }

        var promise;
        if (isDevMode()) {
            promise = openMountedShell(options);
        } else {
            var candidate = options.pierce || getPierce();
            if (candidate) {
                promise = resolvePierceOutcome(candidate).then(function (outcome) {
                    if (outcome.ok) {
                        setPierce(candidate);
                        return openMountedShell(options);
                    }
                    clearPierce();
                    return promptAndVerify(outcome.message).then(function (entered) {
                        setPierce(entered);
                        return openMountedShell(options);
                    });
                });
            } else {
                promise = promptAndVerify().then(function (entered) {
                    setPierce(entered);
                    return openMountedShell(options);
                });
            }
        }
        var tracked = promise.then(function (val) {
            if (ctrl.openingPromise === tracked) ctrl.openingPromise = null;
            return val;
        }, function (err) {
            if (ctrl.openingPromise === tracked) ctrl.openingPromise = null;
            if (err && err.message === 'cancelled') return null;
            notify((err && err.message) || '面板打开失败', 'error');
            throw err;
        });
        ctrl.openingPromise = tracked;
        return tracked;
    }

    // 允许面板关闭后再次敲 weline 重新打开（若面板 DOM 还在则直接展开）
    window.WelinePanelBoot = {
        __version: '20261225-v1',
        open: open,
        close: function () { collapsePanel(); },
        collapse: collapsePanel,
        expand: expandPanel,
        activateTab: activateTabById,
        getPierce: getPierce,
        callProviderQuery: callProviderQuery,
        loadScriptOnce: loadScriptOnce,
        loadCssOnce: loadCssOnce,
        clearOverlay: clearOverlay
    };
    window.WelinePanel = {
        open: open,
        collapse: collapsePanel,
        activateTab: activateTabById,
        setTraceRecording: function (enabled) {
            return callProviderQuery('panel_core', 'panelTraceToggle', { enabled: !!enabled }).then(function (res) {
                if (res && res.success === false) throw new Error(res.message || res.msg || 'Trace 开关切换失败');
                return { enabled: !!enabled, success: true };
            });
        },
        setTplPerfOverlay: function (enabled) {
            return callProviderQuery('panel_core', 'panelTplPerfToggle', { enabled: !!enabled }).then(function (res) {
                if (res && res.success === false) throw new Error(res.message || res.msg || '模板耗时徽标开关切换失败');
                return { enabled: !!enabled, success: true };
            });
        },
        report: function () { return Promise.resolve({}); }
    };

    // boot.js 加载完成后：若是一次性 open 请求或冷加载复测恢复标记，自动打开。
    if (window.__WELINE_PANEL_PENDING_OPEN__) {
        var resumeCold = window.__WELINE_PANEL_PENDING_OPEN__ === 'cold-resume';
        window.__WELINE_PANEL_PENDING_OPEN__ = 0;
        open({ resumeCold: resumeCold, expanded: !resumeCold }).catch(function (err) {
            if (window.console && console.warn) console.warn('[WelinePanelBoot] auto-open failed:', err);
        });
    }
})(window, document);
