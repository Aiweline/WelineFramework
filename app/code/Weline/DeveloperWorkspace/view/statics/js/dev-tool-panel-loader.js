
(function(g){
  // Install once. Panel shell and REST both use published developer_workspace ops.
  if(g.__welineDeveloperWorkspaceRequest){
    return;
  }
  var W = g.Weline = g.Weline || {};
  W.developerWorkspaceRequest = function(url, options){
    options=options||{};
    var urlStr=String(url||'');
    var body=options.body;
    if(body && typeof FormData!=='undefined' && body instanceof FormData){
      var p=new URLSearchParams(); body.forEach(function(v,k){ if(!(typeof File!=='undefined'&&v instanceof File)) p.append(k,String(v)); }); body=p.toString();
    } else if(body && typeof body!=='string'){ try{ body=JSON.stringify(body); }catch(e){ body=''; } }
    var run=function(api){
      var resource=api.resource('developer_workspace');
      var payload={url:url, method:options.method||'GET', headers:options.headers||{}, body:body||''};
      var callOptions={keepBusinessResult:true,silent:true};
      var timeoutMs=options.requestTimeoutMs||options.timeoutMs||options.timeout;
      if(timeoutMs!==undefined&&timeoutMs!==null&&timeoutMs!==''){
        callOptions.requestTimeoutMs=timeoutMs;
        callOptions.timeoutMs=timeoutMs;
      }
      return /\/dev\/tool\/rest\//i.test(urlStr)
        ?resource.panelRequest(payload,callOptions)
        :resource.adminRequest(payload,callOptions);
    };
    var toResp=function(data){
      if(data&&data.__weline_panel_response===true){
        var responseBody=String(data.body==null?'':data.body);
        var responseHeaders={'content-type':String(data.content_type||'')};
        return {
          ok:data.success!==false,
          status:Number(data.status||0),
          headers:{forEach:function(callback){Object.keys(responseHeaders).forEach(function(key){callback(responseHeaders[key],key);});}},
          json:function(){try{return Promise.resolve(JSON.parse(responseBody||'{}'));}catch(error){return Promise.reject(error);}},
          text:function(){return Promise.resolve(responseBody);}
        };
      }
      var _biz=g.WelineApiBusiness||(g.Weline&&g.Weline.ApiBusiness);
      if(_biz&&typeof _biz.wrapAdminBridgeResult==='function'){
        return _biz.wrapAdminBridgeResult(data);
      }
      var body=(data&&typeof data==='object'&&!Array.isArray(data))?data:{success:true,data:data};
      var ok=!(body&&body.success===false);
      var resp={ok:ok,status:ok?200:400,json:function(){return Promise.resolve(body);},text:function(){return Promise.resolve(typeof body==='string'?body:JSON.stringify(body==null?{}:body));}};
      Object.keys(body).forEach(function(k){ if(k==='ok'||k==='json'||k==='text'||k==='status') return; resp[k]=body[k]; });
      return resp;
    };
    if(g.Weline&&typeof g.Weline.load==='function'){
      return g.Weline.load('api').then(run).then(toResp);
    }
    if(g.Weline&&g.Weline.Api&&typeof g.Weline.Api.resource==='function'){
      return Promise.resolve(run(g.Weline.Api)).then(toResp);
    }
    return Promise.reject(new Error('Weline API runtime is unavailable.'));
  };
  g.__welineDeveloperWorkspaceRequest=true;
})(typeof window!=='undefined'?window:globalThis);
(function (window, document) {
    'use strict';

    if (window.__WELINE_PANEL_LOADER_READY__) {
        return;
    }
    window.__WELINE_PANEL_LOADER_READY__ = true;
    if (document.documentElement) {
        document.documentElement.setAttribute('data-weline-panel-loader-ready', '1');
    }

    var script = document.currentScript;
    var apiBase = script ? (script.getAttribute('data-api-base') || '') : '';
    var requestId = script ? (script.getAttribute('data-request-id') || '') : '';
    var tokenRequired = script ? script.getAttribute('data-token-required') === '1' : false;
    var sessionUrl = script ? (script.getAttribute('data-session-url') || '') : '';
    var command = 'weline';
    var keyBuffer = '';
    var loadingPromise = null;
    var authorized = !tokenRequired;
    var panelReadyCallbacks = [];
    var restoreAttempted = false;
    var panelStateKey = 'dev-panel-state';
    var settingTraceRecording = false;
    var settingTplPerfOverlay = false;
    var tplPerfQueryKey = 'wls_tpl_perf';
    var tplPerfStateKey = 'weline.dev.tpl_perf_overlay';
    var docTraceCaptureKey = 'weline.dev.doc_trace_capture';
    /**
     * True when the document currently on screen has no stored lifecycle (trace endpoint
     * answered without `data.trace`, or the query failed). The panel shows this instead of
     * reloading the page to capture it.
     */
    var traceCurrentDocumentMissing = false;

    window.__WELINE_PANEL_CONFIG__ = Object.assign({}, window.__WELINE_PANEL_CONFIG__ || {}, {
        apiBase: apiBase,
        requestId: requestId,
        tokenRequired: tokenRequired,
        sessionUrl: sessionUrl
    });
    window.__WELINE_PANEL_TAB_QUEUE__ = window.__WELINE_PANEL_TAB_QUEUE__ || [];
    window.__WELINE_PANEL_REPORT_PROVIDERS__ = window.__WELINE_PANEL_REPORT_PROVIDERS__ || {};
    window.__WELINE_PANEL_TABS__ = window.__WELINE_PANEL_TABS__ || {};

    function readPanelState() {
        try {
            if (!window.localStorage) {
                return {};
            }
            var raw = window.localStorage.getItem(panelStateKey);
            if (!raw) {
                return {};
            }
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (error) {
            return {};
        }
    }

    function restorePanelFromState() {
        if (restoreAttempted || tokenRequired) {
            return;
        }
        // Some backend/public shells publish the developer-panel loader without
        // the frontend Weline.Api runtime. A saved open state must not turn that
        // supported page shape into a pair of console warnings.
        if (!(window.Weline && typeof window.Weline.load === 'function')) {
            return;
        }
        var saved = readPanelState();
        if (!saved || saved.collapsed !== false) {
            return;
        }
        restoreAttempted = true;
        window.setTimeout(function () {
            var tabId = typeof saved.activeMainTab === 'string' ? saved.activeMainTab : '';
            var promise = tabId ? activateTab(tabId) : openPanel();
            Promise.resolve(promise).catch(function (error) {
                if (window.console && console.warn) {
                    console.warn('[WelinePanel] restore failed:', error);
                }
            });
        }, 0);
    }

    function resolveApiBase() {
        var base = apiBase || (window.__WELINE_PANEL_CONFIG__ && window.__WELINE_PANEL_CONFIG__.apiBase) || 'dev/tool/rest/v1';
        return String(base).replace(/^\/+|\/+$/g, '');
    }

    function panelUrl() {
        // 走 apiUrl 统一出口：穿章等授权参数才会随请求带上，手拼 URL 会绕过它。
        return apiUrl('panel', requestId ? { id: requestId } : {});
    }

    function resolvedSessionUrl() {
        if (sessionUrl) {
            return sessionUrl;
        }
        return '/' + resolveApiBase() + '/panel/session';
    }

    /**
     * 页面上的安装级穿章（query 优先，Cookie 兜底）：生产面板以穿章替代 token，
     * 面板 REST API 也必须携带同一章，否则 fetch 本身仍被 token 门禁 403。
     */
    function pagePierce() {
        try {
            var url = new URL(window.location.href);
            var fromQuery = String(url.searchParams.get('w_fpc_pierce') || '').trim();
            if (fromQuery) {
                return fromQuery;
            }
        } catch (eQuery) {
        }
        try {
            var match = String(document.cookie || '').match(/(?:^|;\s*)w_weline_fpc_pierce(?:_w\d+)?=([^;]*)/);
            if (match) {
                return decodeURIComponent(String(match[1] || '').trim());
            }
        } catch (eCookie) {
        }
        return '';
    }

    function apiUrl(path, params) {
        params = params || {};
        var pierce = pagePierce();
        if (pierce && !Object.prototype.hasOwnProperty.call(params, 'w_fpc_pierce')) {
            params = Object.assign({}, params, { w_fpc_pierce: pierce });
        }
        var value = String(path || '').trim();
        if (/^https?:\/\//i.test(value)) {
            return appendQuery(value, params || {});
        }
        value = value.replace(/^\/+/, '');
        var base = resolveApiBase();
        if (value.indexOf(base + '/') === 0) {
            return appendQuery('/' + value, params || {});
        }
        return appendQuery('/' + base + '/' + value, params || {});
    }

    function appendQuery(url, params) {
        params = params || {};
        var query = Object.keys(params).filter(function (key) {
            return params[key] !== undefined && params[key] !== null && params[key] !== '';
        }).map(function (key) {
            return encodeURIComponent(key) + '=' + encodeURIComponent(String(params[key]));
        }).join('&');
        if (!query) {
            return url;
        }
        return url + (url.indexOf('?') === -1 ? '?' : '&') + query;
    }

    function apiFetch(path, options) {
        options = options || {};
        return ensurePierceSession().then(function () {
            return requestAuthorization();
        }).then(function (allowed) {
            if (!allowed) {
                throw new Error('Weline Panel token required.');
            }
            var headers = Object.assign({
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Weline-Panel': '1'
            }, options.headers || {});
            var body = options.body;
            var isFormData = typeof window.FormData !== 'undefined' && body instanceof window.FormData;
            if (body !== undefined && body !== null && typeof body !== 'string' && !isFormData) {
                headers['Content-Type'] = headers['Content-Type'] || 'application/json';
                body = JSON.stringify(body);
            }
            var requestTimeoutMs = options.requestTimeoutMs || options.timeoutMs || options.timeout;
            return (window.Weline.developerWorkspaceRequest||function(u,o){return window.Weline.adminRequest('developer_workspace',u,o);})( apiUrl(path, options.params || {}), {
                method: options.method || (body !== undefined && body !== null ? 'POST' : 'GET'),
                credentials: 'same-origin',
                cache: options.cache || 'no-store',
                headers: headers,
                body: body,
                requestTimeoutMs: requestTimeoutMs,
                timeoutMs: requestTimeoutMs
            }).then(function (response) {
                return response.text().then(function (text) {
                    var payload = null;
                    if (text) {
                        try {
                            payload = JSON.parse(text);
                        } catch (error) {
                            payload = { raw: text };
                        }
                    }
                    if (!response.ok || (payload && payload.success === false)) {
                        var message = payload && (payload.message || payload.error || payload.msg);
                        throw new Error(message || ('HTTP ' + response.status));
                    }
                    return payload || {};
                });
            });
        });
    }

    function isIgnoredTarget(target) {
        if (!target) {
            return false;
        }
        var tag = String(target.tagName || '').toLowerCase();
        if (tag === 'textarea' || tag === 'select') {
            return true;
        }
        if (tag === 'input') {
            return true;
        }
        return target.isContentEditable === true;
    }

    function ensureStyle() {
        if (document.querySelector('style[data-weline-panel-loader-style]')) {
            return;
        }
        var style = document.createElement('style');
        style.setAttribute('data-weline-panel-loader-style', '1');
        style.textContent = [
            '.weline-panel-token{position:fixed;inset:0;z-index:2147483600;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.36);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}',
            '.weline-panel-token[hidden]{display:none}',
            '.weline-panel-token__dialog{width:min(360px,calc(100vw - 32px));background:#fff;border:1px solid rgba(15,23,42,.12);border-radius:8px;box-shadow:0 24px 60px rgba(15,23,42,.28);padding:18px}',
            '.weline-panel-token__title{font-size:15px;font-weight:700;color:#0f172a;margin:0 0 6px}',
            '.weline-panel-token__hint{font-size:12px;line-height:1.5;color:#64748b;margin:0 0 12px}',
            '.weline-panel-token__input{box-sizing:border-box;width:100%;height:38px;border:1px solid #cbd5e1;border-radius:6px;padding:0 10px;font-size:14px;outline:none}',
            '.weline-panel-token__input:focus{border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.14)}',
            '.weline-panel-token__error{min-height:18px;margin:8px 0 0;font-size:12px;color:#b91c1c}',
            '.weline-panel-token__actions{display:flex;justify-content:flex-end;gap:8px;margin-top:12px}',
            '.weline-panel-token__btn{height:34px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#334155;padding:0 12px;cursor:pointer;font-size:13px}',
            '.weline-panel-token__btn--primary{border-color:#0f172a;background:#0f172a;color:#fff}',
            '.weline-panel-token__btn[disabled]{opacity:.62;cursor:wait}'
        ].join('');
        (document.head || document.documentElement).appendChild(style);
    }

    function ensureTokenDialog() {
        ensureStyle();
        var root = document.getElementById('weline-panel-token-dialog');
        if (root) {
            return root;
        }
        root = document.createElement('div');
        root.id = 'weline-panel-token-dialog';
        root.className = 'weline-panel-token';
        root.hidden = true;
        root.innerHTML = [
            '<form class="weline-panel-token__dialog" data-weline-panel-token-form>',
            '<h2 class="weline-panel-token__title">Weline Panel Token</h2>',
            '<p class="weline-panel-token__hint">生产环境需要先验证 token，验证通过后才会加载面板。</p>',
            '<input class="weline-panel-token__input" type="password" autocomplete="off" name="token" aria-label="Weline panel token">',
            '<div class="weline-panel-token__error" data-weline-panel-token-error></div>',
            '<div class="weline-panel-token__actions">',
            '<button type="button" class="weline-panel-token__btn" data-weline-panel-token-cancel>取消</button>',
            '<button type="submit" class="weline-panel-token__btn weline-panel-token__btn--primary">打开</button>',
            '</div>',
            '</form>'
        ].join('');
        document.body.appendChild(root);
        root.querySelector('[data-weline-panel-token-cancel]').addEventListener('click', function () {
            root.hidden = true;
        });
        root.addEventListener('click', function (event) {
            if (event.target === root) {
                root.hidden = true;
            }
        });
        root.querySelector('form').addEventListener('submit', function (event) {
            event.preventDefault();
            submitToken(root);
        });
        return root;
    }

    function submitToken(root) {
        var input = root.querySelector('input[name="token"]');
        var errorNode = root.querySelector('[data-weline-panel-token-error]');
        var submit = root.querySelector('button[type="submit"]');
        var token = input ? String(input.value || '').trim() : '';
        if (!token) {
            if (errorNode) {
                errorNode.textContent = '请输入 token。';
            }
            return;
        }
        if (submit) {
            submit.disabled = true;
        }
        if (errorNode) {
            errorNode.textContent = '';
        }
        (window.Weline.developerWorkspaceRequest||function(u,o){return window.Weline.adminRequest('developer_workspace',u,o);})( resolvedSessionUrl(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Weline-Panel': '1'
            },
            body: JSON.stringify({ token: token })
        }).then(function (response) {
            return response.text().then(function (text) {
                var payload = {};
                if (text) {
                    try {
                        payload = JSON.parse(text);
                    } catch (error) {
                        payload = {};
                    }
                }
                if (!response.ok || payload.success === false) {
                    throw new Error(payload.message || ('HTTP ' + response.status));
                }
                return payload;
            });
        }).then(function () {
            authorized = true;
            window.dispatchEvent(new CustomEvent('weline-panel:authorized'));
            if (input) {
                input.value = '';
            }
            root.hidden = true;
            return loadPanelShell().then(openLoadedPanel);
        }).catch(function (error) {
            if (errorNode) {
                errorNode.textContent = (error && error.message) || 'token 验证失败。';
            }
        }).finally(function () {
            if (submit) {
                submit.disabled = false;
            }
        });
    }

    var pierceSessionPromise = null;

    /**
     * 穿章模式（tokenRequired=0 且页面带章）：先换一次面板会话 Cookie。
     * 面板 API 的部分授权点在 QueryBin/后台 ACL 里拿不到请求 query，只认会话
     * Cookie/Bearer，所以不能只靠每个 URL 带章。
     */
    function ensurePierceSession() {
        if (tokenRequired || !pagePierce()) {
            return Promise.resolve(true);
        }
        if (pierceSessionPromise) {
            return pierceSessionPromise;
        }
        pierceSessionPromise = fetch(apiUrl('panel/session'), {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Weline-Panel': '1',
                'Content-Type': 'application/json'
            },
            body: '{}'
        }).then(function (resp) {
            return resp.ok === true;
        }).catch(function () {
            return false;
        });
        return pierceSessionPromise;
    }

    function requestAuthorization() {
        if (!tokenRequired || authorized) {
            return Promise.resolve(true);
        }
        var root = ensureTokenDialog();
        root.hidden = false;
        setTimeout(function () {
            var input = root.querySelector('input[name="token"]');
            if (input && typeof input.focus === 'function') {
                input.focus();
            }
        }, 0);
        return Promise.resolve(false);
    }

    function executeScripts(scripts) {
        scripts.forEach(function (oldScript) {
            var nextScript = document.createElement('script');
            Array.prototype.slice.call(oldScript.attributes || []).forEach(function (attr) {
                if (attr.name !== 'src') {
                    nextScript.setAttribute(attr.name, attr.value);
                }
            });
            if (oldScript.src) {
                nextScript.async = false;
                nextScript.src = oldScript.src;
            } else {
                nextScript.text = oldScript.textContent || '';
            }
            document.body.appendChild(nextScript);
        });
    }

    function mountPanel(html) {
        if (!html || document.getElementById('dev-tool-panel')) {
            return;
        }
        var template = document.createElement('template');
        template.innerHTML = html;
        var scripts = Array.prototype.slice.call(template.content.querySelectorAll('script'));
        scripts.forEach(function (panelScript) {
            if (panelScript.parentNode) {
                panelScript.parentNode.removeChild(panelScript);
            }
        });
        document.body.appendChild(template.content);
        executeScripts(scripts);
        installBridge();
        flushPanelReady();
    }

    function loadPanelShell() {
        if (document.getElementById('dev-tool-panel')) {
            installBridge();
            return Promise.resolve(window.WelinePanel);
        }
        if (loadingPromise) {
            return loadingPromise;
        }
        // 穿章模式先换会话 Cookie：壳请求本身走 developerWorkspaceRequest，
        // 不经过 apiFetch，漏掉这一步会 HTTP 403。
        loadingPromise = ensurePierceSession().then(function () {
            return (window.Weline.developerWorkspaceRequest||function(u,o){return window.Weline.adminRequest('developer_workspace',u,o);})( panelUrl(), {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Weline-Panel': '1'
                }
            });
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.text();
        }).then(function (html) {
            mountPanel(html);
            return window.WelinePanel;
        }).catch(function (error) {
            loadingPromise = null;
            if (window.console && console.warn) {
                console.warn('[WelinePanel] load failed:', error);
            }
            throw error;
        });
        return loadingPromise;
    }

    function flushPanelReady() {
        var callbacks = panelReadyCallbacks.slice();
        panelReadyCallbacks = [];
        callbacks.forEach(function (callback) {
            try {
                callback();
            } catch (error) {
                if (window.console && console.warn) {
                    console.warn('[WelinePanel] ready callback failed:', error);
                }
            }
        });
    }

    /**
     * Arm/disarm request lifecycle tracing with the Weline panel open/close state.
     */
    /**
     * Cookie-arming endpoints must use browser fetch so Set-Cookie lands.
     * The developer_workspace query bridge returns JSON only and drops response cookies.
     */
    function cookieArmFetch(path, enabled) {
        return requestAuthorization().then(function (allowed) {
            if (!allowed) {
                throw new Error('Weline Panel token required.');
            }
            return fetch(apiUrl(path), {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Weline-Panel': '1'
                },
                body: JSON.stringify({ enabled: !!enabled })
            }).then(function (response) {
                return response.text().then(function (text) {
                    var payload = null;
                    if (text) {
                        try {
                            payload = JSON.parse(text);
                        } catch (error) {
                            payload = { raw: text };
                        }
                    }
                    if (!response.ok || (payload && payload.success === false)) {
                        var message = payload && (payload.message || payload.error || payload.msg);
                        throw new Error(message || ('HTTP ' + response.status));
                    }
                    return payload || {};
                });
            });
        });
    }

    function setTraceRecording(enabled) {
        if (settingTraceRecording) {
            return Promise.resolve(null);
        }
        settingTraceRecording = true;
        return cookieArmFetch('trace/panel', !!enabled).catch(function (error) {
            if (window.console && console.warn) {
                console.warn('[WelinePanel] request-trace panel switch failed:', error);
            }
            return null;
        }).finally(function () {
            settingTraceRecording = false;
        });
    }

    function readTplPerfPreference() {
        try {
            if (!window.localStorage) {
                return false;
            }
            return window.localStorage.getItem(tplPerfStateKey) === '1';
        } catch (error) {
            return false;
        }
    }

    function writeTplPerfPreference(enabled) {
        try {
            if (!window.localStorage) {
                return;
            }
            if (enabled) {
                window.localStorage.setItem(tplPerfStateKey, '1');
            } else {
                window.localStorage.removeItem(tplPerfStateKey);
            }
        } catch (error) {
            // Ignore storage failures; cookie + URL still drive the request.
        }
    }

    function currentUrlHasTplPerfQuery() {
        try {
            return new URL(window.location.href).searchParams.get(tplPerfQueryKey) === '1';
        } catch (error) {
            return /(?:^|[?&])wls_tpl_perf=(?:1|true)(?:&|$)/i.test(String(window.location.search || ''));
        }
    }

    /**
     * Server truth: HttpOnly `w_weline_tpl_perf` cookie (or env) arms overlays without
     * needing `wls_tpl_perf` in the URL — e.g. after PayPal return. Bootstrap / DOM badges.
     */
    function isTplPerfOverlayArmedOnPage() {
        try {
            var boot = document.querySelector('script[data-weline-panel-bootstrap], #weline-panel-loader-js');
            if (boot && String(boot.getAttribute('data-tpl-perf-armed') || '') === '1') {
                return true;
            }
        } catch (eBoot) {
        }
        try {
            if (document.querySelector('.wls-tpl-perf')) {
                return true;
            }
        } catch (eDom) {
        }
        return false;
    }

    function buildTplPerfNavigationUrl(enabled) {
        var url = new URL(window.location.href);
        if (enabled) {
            url.searchParams.set(tplPerfQueryKey, '1');
        } else {
            url.searchParams.delete(tplPerfQueryKey);
        }
        return url.toString();
    }

    /**
     * Panel-token-gated template timing overlay: issue signed cookie then sync `wls_tpl_perf` query.
     */
    function setTplPerfOverlay(enabled, options) {
        options = options || {};
        var nextEnabled = !!enabled;
        var reload = options.reload !== false;
        if (settingTplPerfOverlay) {
            return Promise.resolve(null);
        }
        settingTplPerfOverlay = true;
        return requestAuthorization().then(function (allowed) {
            if (!allowed) {
                return null;
            }
            return cookieArmFetch('trace/tpl-perf', nextEnabled).then(function (result) {
                writeTplPerfPreference(nextEnabled);
                var nextUrl = buildTplPerfNavigationUrl(nextEnabled);
                var urlChanged = nextUrl !== window.location.href;
                if (!reload) {
                    if (urlChanged && window.history && typeof window.history.replaceState === 'function') {
                        window.history.replaceState(window.history.state, '', nextUrl);
                    }
                    return result;
                }
                if (urlChanged || currentUrlHasTplPerfQuery() !== nextEnabled) {
                    window.location.assign(nextUrl);
                    return result;
                }
                window.location.reload();
                return result;
            });
        }).catch(function (error) {
            if (window.console && console.warn) {
                console.warn('[WelinePanel] template perf overlay switch failed:', error);
            }
            return null;
        }).finally(function () {
            settingTplPerfOverlay = false;
        });
    }

    function isTplPerfOverlayPreferred() {
        var preferred = readTplPerfPreference() || currentUrlHasTplPerfQuery() || isTplPerfOverlayArmedOnPage();
        // Cookie-armed redirects drop the query and may lose localStorage; heal preference to match page truth.
        if (preferred && !readTplPerfPreference() && isTplPerfOverlayArmedOnPage()) {
            writeTplPerfPreference(true);
        }
        return preferred;
    }

    function currentDocumentRequestId() {
        var fromConfig = window.__WELINE_PANEL_CONFIG__ && window.__WELINE_PANEL_CONFIG__.requestId;
        return String(fromConfig || requestId || '');
    }

    /**
     * Panel arm only affects future requests, so the *current* HTML document may have no
     * stored lifecycle yet. That is a normal state, not an error: reloading the page to
     * manufacture one costs a full document fetch and reads as "panel loaded itself, then
     * refreshed itself" (2026-11-01 report on a storefront page).
     *
     * Policy: mark the document as handled and surface the state to the panel — never
     * auto-reload. `captureDocumentTraceNow()` (explicit operator action) is the only
     * place that reloads, and it is allowed at most once per document.
     */
    function ensureDocumentTraceCapture() {
        var docId = currentDocumentRequestId();
        if (!docId) {
            return Promise.resolve(false);
        }
        var pending = '';
        try {
            pending = window.sessionStorage ? String(sessionStorage.getItem(docTraceCaptureKey) || '') : '';
        } catch (error) {
            pending = '';
        }
        if (pending === 'done:' + docId || pending === 'reload:' + docId) {
            return Promise.resolve(true);
        }
        // Mark first: a later run in this document must not re-query nor reload.
        try {
            if (window.sessionStorage) {
                sessionStorage.setItem(docTraceCaptureKey, 'done:' + docId);
            }
        } catch (error) {
            // ignore
        }
        return fetch(apiUrl('trace', { id: docId }), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Weline-Panel': '1'
            }
        }).then(function (response) {
            return response.text().then(function (text) {
                var payload = null;
                if (text) {
                    try {
                        payload = JSON.parse(text);
                    } catch (error) {
                        payload = null;
                    }
                }
                var hasTrace = !!(payload && Number(payload.code) === 200 && payload.data && payload.data.trace);
                traceCurrentDocumentMissing = !hasTrace;
                return hasTrace;
            });
        }).catch(function () {
            traceCurrentDocumentMissing = true;
            return false;
        });
    }

    function captureDocumentTraceNow() {
        try {
            if (window.sessionStorage) {
                sessionStorage.removeItem(docTraceCaptureKey);
            }
        } catch (error) {
            // ignore
        }
        return setTraceRecording(true).then(function () {
            var docId = currentDocumentRequestId();
            // One explicit reload per document: the arm only applies to later requests,
            // so the reload is what captures this document. Refuse a second one.
            var already = '';
            try {
                already = window.sessionStorage ? String(sessionStorage.getItem(docTraceCaptureKey) || '') : '';
            } catch (error) {
                already = '';
            }
            if (!docId || already === 'done:' + docId) {
                traceCurrentDocumentMissing = true;
                return false;
            }
            try {
                if (window.sessionStorage) {
                    sessionStorage.setItem(docTraceCaptureKey, 'reload:' + docId);
                }
            } catch (error) {
                // ignore
            }
            window.location.reload();
            return true;
        });
    }

    function openLoadedPanel() {
        var panel = document.getElementById('dev-tool-panel');
        if (!panel) {
            return window.WelinePanel;
        }
        if (window.DevToolPanel && typeof window.DevToolPanel.toggle === 'function' && panel.classList.contains('collapsed')) {
            window.DevToolPanel.toggle();
        }
        var afterArm = setTraceRecording(true).then(function () {
            if (readTplPerfPreference() && !currentUrlHasTplPerfQuery()) {
                return setTplPerfOverlay(true, { reload: true });
            }
            if (readTplPerfPreference()) {
                setTplPerfOverlay(true, { reload: false });
            }
            return ensureDocumentTraceCapture();
        });
        Promise.resolve(afterArm).catch(function (error) {
            if (window.console && console.warn) {
                console.warn('[WelinePanel] document trace capture failed:', error);
            }
        });
        return window.WelinePanel;
    }

    function openPanel() {
        return requestAuthorization().then(function (allowed) {
            if (!allowed) {
                return window.WelinePanel;
            }
            return loadPanelShell().then(openLoadedPanel);
        });
    }

    function activateTab(tabId) {
        tabId = String(tabId || '').trim();
        if (!tabId) {
            return openPanel();
        }
        return openPanel().then(function () {
            installBridge();
            var button = document.querySelector('.dev-tool-tab[data-tab="' + cssEscape(tabId) + '"]');
            if (window.DevToolPanel && typeof window.DevToolPanel.switchMainTab === 'function') {
                window.DevToolPanel.switchMainTab(button, tabId);
            }
            return window.WelinePanel;
        });
    }

    function cssEscape(value) {
        if (window.CSS && typeof window.CSS.escape === 'function') {
            return window.CSS.escape(value);
        }
        return String(value).replace(/"/g, '\\"');
    }

    function normalizeTabReport(tabId, report) {
        var copy = report && typeof report === 'object' ? Object.assign({}, report) : { value: report };
        if (tabId === 'wls') {
            copy.contractVersion = 'weline-panel-wls/v1';
            copy.command = 'weline-panel:wls';
        } else if (tabId === 'seo') {
            copy.contractVersion = 'weline-panel-seo/v1';
            copy.command = 'weline-panel:seo';
        } else if (tabId === 'visitor') {
            copy.contractVersion = 'weline-panel-visitor/v1';
            copy.command = 'weline-panel:visitor';
        }
        return copy;
    }

    function selectedTabs(options) {
        var tabs = options && Array.isArray(options.tabs) ? options.tabs : [];
        if (!tabs.length) {
            tabs = Object.keys(window.__WELINE_PANEL_REPORT_PROVIDERS__ || {});
        }
        return tabs.map(function (tab) { return String(tab || '').trim(); }).filter(Boolean);
    }

    function buildReport(options) {
        options = options || {};
        return requestAuthorization().then(function (allowed) {
            if (!allowed) {
                throw new Error('Weline Panel token required.');
            }
            return loadPanelShell();
        }).then(function () {
            var tabs = selectedTabs(options);
            var providers = window.__WELINE_PANEL_REPORT_PROVIDERS__ || {};
            var payload = {
                contractVersion: 'weline-panel-console/v1',
                command: 'weline-panel-report',
                generatedAt: new Date().toISOString(),
                page: {
                    title: document.title || '',
                    url: window.location.href,
                    path: window.location.pathname,
                    requestId: requestId || (window.__WELINE_REQUEST_ID__ || '')
                },
                tabs: {},
                actions: []
            };
            return Promise.all(tabs.map(function (tabId) {
                var provider = providers[tabId];
                if (typeof provider !== 'function') {
                    return null;
                }
                return Promise.resolve(provider(options)).then(function (report) {
                    var normalized = normalizeTabReport(tabId, report);
                    payload.tabs[tabId] = normalized;
                    if (Array.isArray(normalized.actions)) {
                        payload.actions = payload.actions.concat(normalized.actions);
                    }
                    return normalized;
                });
            })).then(function () {
                return payload;
            });
        });
    }

    function publishReport(options) {
        return buildReport(options || {}).then(function (report) {
            window.__WELINE_PANEL_REPORT__ = report;
            var node = document.getElementById('weline-panel-report');
            if (!node) {
                node = document.createElement('script');
                node.id = 'weline-panel-report';
                node.type = 'application/json';
                (document.head || document.documentElement).appendChild(node);
            }
            node.textContent = JSON.stringify(report);
            window.dispatchEvent(new CustomEvent('weline-panel:report', { detail: report }));
            return report;
        });
    }

    function registerReportProvider(tabId, provider) {
        tabId = String(tabId || '').trim();
        if (!tabId || typeof provider !== 'function') {
            return;
        }
        window.__WELINE_PANEL_REPORT_PROVIDERS__[tabId] = provider;
    }

    function registerTab(manifest) {
        if (!manifest || !manifest.id) {
            return;
        }
        var id = String(manifest.id);
        window.__WELINE_PANEL_TABS__[id] = manifest;
        if (typeof manifest.report === 'function') {
            registerReportProvider(id, function (options) {
                return manifest.report(createTabContext(id), options || {});
            });
        }
        if (!document.getElementById('dev-tool-panel')) {
            return;
        }
        ensureDynamicTab(manifest);
    }

    function createTabContext(id) {
        return {
            id: id,
            content: document.getElementById('dev-tool-content'),
            searchArea: document.getElementById('dev-tool-search-area-' + id),
            open: openPanel,
            activateTab: activateTab,
            publish: publishReport,
            apiUrl: apiUrl,
            apiFetch: apiFetch
        };
    }

    function tabOrderValue(manifest, button) {
        // insertOrderedTab 以 tabOrderValue(null, item) 读取已有按钮；
        // 切勿用 `manifest && manifest.order`（manifest=null 时得到 null，
        // Number(null)===0 且不会回退到 data-order，导致排序失效、后注册的 Tab 全追加到末尾）。
        var raw;
        if (manifest && manifest.order !== undefined && manifest.order !== null && manifest.order !== '') {
            raw = manifest.order;
        } else if (button) {
            raw = button.getAttribute('data-order');
        }
        if (raw === null || raw === undefined || raw === '') {
            var tabId = button ? button.getAttribute('data-tab') : (manifest && manifest.id);
            var builtInOrder = {
                performance: 10,
                framework: 20,
                docs: 30
            };
            return builtInOrder[tabId] || 1000;
        }
        var order = Number(raw);
        if (Number.isFinite(order)) {
            return order;
        }
        var fallbackId = button ? button.getAttribute('data-tab') : (manifest && manifest.id);
        var fallbackOrder = {
            performance: 10,
            framework: 20,
            docs: 30
        };
        return fallbackOrder[fallbackId] || 1000;
    }

    function insertOrderedTab(tabs, button, order) {
        button.setAttribute('data-order', String(order));
        var before = null;
        Array.prototype.slice.call(tabs.querySelectorAll('.dev-tool-tab')).some(function (item) {
            if (item === button) {
                return false;
            }
            if (tabOrderValue(null, item) > order) {
                before = item;
                return true;
            }
            return false;
        });
        tabs.insertBefore(button, before);
    }

    function ensureDynamicTab(manifest) {
        var id = String(manifest.id);
        var tabs = document.querySelector('.dev-tool-tabs');
        var order = tabOrderValue(manifest, null);
        if (tabs) {
            var button = tabs.querySelector('.dev-tool-tab[data-tab="' + cssEscape(id) + '"]');
            if (!button) {
                button = document.createElement('button');
            }
            button.type = 'button';
            button.className = 'dev-tool-tab';
            button.setAttribute('data-tab', id);
            button.setAttribute('data-dev-tool-action', 'switch-main-tab');
            button.textContent = manifest.title || id;
            insertOrderedTab(tabs, button, order);
        }
        var searchWrap = document.querySelector('.dev-tool-search-area');
        if (searchWrap && !document.getElementById('dev-tool-search-area-' + id)) {
            var searchArea = document.createElement('div');
            searchArea.id = 'dev-tool-search-area-' + id;
            searchArea.style.display = 'none';
            searchArea.innerHTML = '<div style="padding:8px;font-size:12px;color:#64748b;">' + escapeHtml(manifest.title || id) + '</div>';
            searchWrap.appendChild(searchArea);
        }
        var loader = function () {
            if (typeof manifest.activate === 'function') {
                return manifest.activate(createTabContext(id));
            }
            var content = document.getElementById('dev-tool-content');
            if (content) {
                content.innerHTML = '<div class="dev-tool-empty">' + escapeHtml(manifest.title || id) + '</div>';
            }
            return null;
        };
        if (typeof window.DevToolPanelRegisterExtensionTab === 'function') {
            window.DevToolPanelRegisterExtensionTab(id, loader);
        } else if (window.DevToolPanel && typeof window.DevToolPanel.registerExtensionTab === 'function') {
            window.DevToolPanel.registerExtensionTab(id, loader);
        }
        var saved = readPanelState();
        if (saved && saved.collapsed === false && saved.activeMainTab === id && window.DevToolPanel && typeof window.DevToolPanel.switchMainTab === 'function') {
            window.setTimeout(function () {
                var button = document.querySelector('.dev-tool-tab[data-tab="' + cssEscape(id) + '"]');
                window.DevToolPanel.switchMainTab(button, id, false);
            }, 0);
        }
    }

    function drainQueuedTabs() {
        var queue = window.__WELINE_PANEL_TAB_QUEUE__ || [];
        window.__WELINE_PANEL_TAB_QUEUE__ = [];
        queue.forEach(registerTab);
        Object.keys(window.__WELINE_PANEL_TABS__ || {}).forEach(function (id) {
            registerTab(window.__WELINE_PANEL_TABS__[id]);
        });
    }

    function installBridge() {
        var api = window.WelinePanel || {};
        api.__isWelinePanelBridge = true;
        api.open = openPanel;
        api.activateTab = activateTab;
        api.setTraceRecording = setTraceRecording;
        api.captureDocumentTrace = captureDocumentTraceNow;
        // Read-only state for the panel UI: true = the document on screen has no stored
        // lifecycle. No auto-reload happens; the operator decides via captureDocumentTrace.
        api.isCurrentDocumentTraceMissing = function () {
            return traceCurrentDocumentMissing === true;
        };
        api.setTplPerfOverlay = setTplPerfOverlay;
        api.isTplPerfOverlayPreferred = isTplPerfOverlayPreferred;
        api.report = buildReport;
        api.publish = publishReport;
        api.apiUrl = apiUrl;
        api.apiFetch = apiFetch;
        api.registerTab = registerTab;
        api.registerReportProvider = registerReportProvider;
        api.isAuthorized = function () {
            return authorized;
        };
        api.requiresToken = function () {
            return tokenRequired;
        };
        api.requestAuthorization = requestAuthorization;
        api.whenReady = function (callback) {
            if (document.getElementById('dev-tool-panel')) {
                callback();
                return;
            }
            panelReadyCallbacks.push(callback);
        };
        window.WelinePanel = api;
        if (window.DevToolPanel) {
            drainQueuedTabs();
        }
        return api;
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function onKeydown(event) {
        if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing || isIgnoredTarget(event.target)) {
            return;
        }
        if (!event.key || event.key.length !== 1) {
            return;
        }
        keyBuffer = (keyBuffer + event.key.toLowerCase()).slice(-command.length);
        if (keyBuffer !== command) {
            return;
        }
        keyBuffer = '';
        openPanel();
    }

    installBridge();
    document.addEventListener('keydown', onKeydown, true);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restorePanelFromState, { once: true });
    } else {
        restorePanelFromState();
    }
})(window, document);
