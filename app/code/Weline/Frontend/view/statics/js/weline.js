/**
 * Weline Framework — core ModuleLoader only.
 *
 * Allowed: load/preLoad/declare, attribute scan (data-weline-load|declare),
 * declarative UI mount orchestration (data-weline-mount + Weline.mount),
 * concurrency/defer policy, and lazy-trigger of Maintenance module on 503.
 * Forbidden: path-heuristic URL preloads; business UI/logic / business mount surfaces.
 * Core i18n is Framework module `i18n` (Weline_Framework::js/i18n.js); Theme declares load.
 * Weline_I18n is enhancement only.
 *
 * Usage:
 *   await Weline.load('api')
 *   await Weline.preLoad(['api'])
 *   // modules: data-weline-load / Weline.declare + owning weline.modules.js
 */
(function (window, document) {
    'use strict';

    /**
     * TEMP 诊断开关：true 时本文件后续逻辑全部不执行（ModuleLoader / declare / 属性扫描等）。
     * 用于排查「页面异常是否由 weline.js 引起」。验完务必改回 false。
     */
    const WELINE_JS_KILL_SWITCH = false;
    if (WELINE_JS_KILL_SWITCH) {
        window.Weline = Object.assign({}, window.Weline || {}, {
            __initialized: true,
            __killSwitch: true,
            config: (window.Weline && window.Weline.config) || {},
        });
        try {
            console.warn('[Weline] TEMP kill-switch ON：weline.js 后续代码已短路，仅用于前端诊断。');
        } catch (_) { /* ignore */ }
        return;
    }

    // 防止重复初始化
    if (window.Weline && window.Weline.__initialized) {
        return;
    }

    /**
     * 默认配置
     */
    const defaultConfig = {
        baseUrl: window.location.origin,
        modulesBaseUrl: '/static/Weline_Frontend/js/weline-api',
        assetVersion: 'dev',
        // 模块配置
        api: {
            workerUrl: null,
            useCredentials: 'same-origin',
            autoRequests: [],
            // Set only as lazy bridge; UI lives in Maintenance module.
            maintenanceHandler: null,
        },
        /**
         * Attribute / declare module load policy (framework only).
         * NEVER put business module names (cart/compare/wishlist/…) in defaults here.
         * Business modules declare via data-weline-load / declare + weline.modules.js.
         * deferByDefault=true → attribute modules defer unless listed in eagerModules.
         * Default defer mode is viewport (IntersectionObserver on host); opt idle via
         * data-weline-load-when="idle". NEVER put business module names in defaults.
         */
        modulesLoad: {
            deferByDefault: true,
            /** Opt-in immediate modules (runtime/site config). Defaults empty. */
            eagerModules: [],
            /** Opt-in forced idle-defer when deferByDefault is false. Defaults empty. */
            deferredModules: [],
            /** data-weline-declare also schedules idle load. */
            loadDeclaredDeferred: true,
            idleTimeoutMs: 2000,
            /** rootMargin for viewport-gated data-weline-load (default visible). */
            visibleRootMargin: '300px 0px',
        },
    };

    // 合并用户配置
    const userConfig = (window.Weline && window.Weline.config) || {};
    const runtimeConfig = Object.assign(
        {},
        defaultConfig,
        userConfig
    );
    runtimeConfig.modulesLoad = Object.assign(
        {},
        defaultConfig.modulesLoad || {},
        userConfig.modulesLoad && typeof userConfig.modulesLoad === 'object'
            ? userConfig.modulesLoad
            : {}
    );

    /**
     * DEV-only：检测 MutationObserver「回调改 DOM → 再次投递」反馈环（曾导致迷你购物车卡死整页）。
     * 生产不包装。触发后 disconnect 并 console.error，避免浏览器假死。
     */
    function isWelineDevRuntime() {
        return !!(
            runtimeConfig.debug
            || window.DEV
            || window.WELINE_ENV === 'DEV'
            || (typeof DEV !== 'undefined' && DEV)
            || (window.location && String(window.location.search || '').indexOf('debug=1') !== -1)
        );
    }

    function installDevMutationObserverGuard() {
        if (!isWelineDevRuntime() || typeof window.MutationObserver !== 'function') {
            return;
        }
        if (window.__WelineDevMutationObserverGuardInstalled) {
            return;
        }
        window.__WelineDevMutationObserverGuardInstalled = true;

        /** 同一观察者：同步重入深度 */
        const MAX_SYNC_DEPTH = 1;
        /** 同一观察者：短窗内投递次数（含微任务连发） */
        const MAX_DELIVERIES_PER_WINDOW = 40;
        const WINDOW_MS = 250;

        function captureStack(skip) {
            try {
                const err = new Error('[Weline:DEV] MutationObserver site');
                const lines = String(err.stack || '').split('\n');
                return lines.slice(Math.max(1, skip || 2), 12).join('\n');
            } catch (_e) {
                return '';
            }
        }

        function subscriberNamesFor(observer) {
            try {
                const key = observer && observer.__welineChannelKey;
                if (key && typeof window.__WelineListDomMutationSubscribers === 'function') {
                    return window.__WelineListDomMutationSubscribers(key) || [];
                }
            } catch (_e) { /* ignore */ }
            return [];
        }

        function reportAndStop(state, reason, observer) {
            if (state.tripped) {
                return;
            }
            state.tripped = true;
            try {
                observer.disconnect();
            } catch (_d) { /* ignore */ }
            const detail = {
                reason: reason,
                deliveries: state.deliveries,
                syncDepth: state.depth,
                label: (observer && observer.__welineMoLabel) || state.label || '',
                channelKey: (observer && observer.__welineChannelKey) || '',
                subscribers: subscriberNamesFor(observer),
                observeStack: state.observeStack || '',
                createStack: state.createStack || '',
            };
            try {
                console.error(
                    '[Weline:DEV] MutationObserver 反馈环已截断（开发环境防护）。'
                    + ' 回调内改 childList/subtree 又触发同一观察者会导致页面卡死。'
                    + ' document 根须走 Weline.dom.observe（Document Observe Gate 强制入线）。',
                    detail
                );
            } catch (_c) { /* ignore */ }
            try {
                window.dispatchEvent(new CustomEvent('weline:dev:mutation-loop', { detail: detail }));
            } catch (_e) { /* ignore */ }
            try {
                window.__WelineDevMutationLoopLast = detail;
            } catch (_w) { /* ignore */ }
        }

        function wrapNativeForStorm(NativeMO) {
            function StormNativeMutationObserver(callback) {
                if (typeof callback !== 'function') {
                    return new NativeMO(callback);
                }
                const state = {
                    depth: 0,
                    deliveries: 0,
                    windowStart: 0,
                    tripped: false,
                    createStack: captureStack(3),
                    observeStack: '',
                    label: '',
                };
                const wrapped = function (records, observer) {
                    if (state.tripped) {
                        return;
                    }
                    const now = Date.now();
                    if (!state.windowStart || (now - state.windowStart) > WINDOW_MS) {
                        state.windowStart = now;
                        state.deliveries = 0;
                    }
                    state.deliveries += 1;
                    state.depth += 1;
                    if (state.depth > MAX_SYNC_DEPTH) {
                        reportAndStop(state, 'sync_reentry', observer);
                        state.depth -= 1;
                        return;
                    }
                    if (state.deliveries > MAX_DELIVERIES_PER_WINDOW) {
                        reportAndStop(state, 'delivery_storm', observer);
                        state.depth -= 1;
                        return;
                    }
                    try {
                        return callback.call(this, records, observer);
                    } finally {
                        state.depth -= 1;
                    }
                };
                const observer = new NativeMO(wrapped);
                const nativeObserve = observer.observe.bind(observer);
                observer.observe = function (target, options) {
                    if (!state.observeStack) {
                        state.observeStack = captureStack(2);
                    }
                    if (!state.label && observer.__welineMoLabel) {
                        state.label = observer.__welineMoLabel;
                    }
                    return nativeObserve(target, options);
                };
                return observer;
            }
            StormNativeMutationObserver.prototype = NativeMO.prototype;
            try {
                Object.defineProperty(StormNativeMutationObserver, 'name', { value: 'MutationObserver' });
            } catch (_n) { /* ignore */ }
            return StormNativeMutationObserver;
        }

        // Document Observe Gate 已包装 window.MutationObserver：只包底层 Native，禁止拆掉 Gate。
        if (window.__WelineDomObserveGateInstalled) {
            const realNative = window.__WelineNativeMutationObserver
                || (window.MutationObserver && window.MutationObserver.__welineNative)
                || null;
            if (typeof realNative === 'function') {
                window.__WelineNativeMutationObserver = wrapNativeForStorm(realNative);
            }
            return;
        }

        const NativeMO = window.MutationObserver;
        window.MutationObserver = wrapNativeForStorm(NativeMO);
    }

    installDevMutationObserverGuard();

    /**
     * Document-wide MutationObserver 正确合并原语（防 DEV delivery_storm）。
     * 首次投递即 disconnect → 安静窗 setTimeout(idleTimeoutMs) → 可选 requestIdleCallback → flush → observe。
     * 禁止仅用 requestIdleCallback({timeout})（timeout 会在主线程空档几乎立刻跑，密级 hydrate 仍会打爆投递）。
     * 禁止双 rAF / queueMicrotask 立刻 re-observe。
     *
     * @param {{
     *   target: Node,
     *   options?: MutationObserverInit,
     *   onRecords?: (records: MutationRecord[]) => void,
     *   onFlush: () => void,
     *   idleTimeoutMs?: number,
     *   autoStart?: boolean,
     * }} spec
     * @returns {{
     *   kick: () => void,
     *   pause: () => void,
     *   resume: () => void,
     *   withPaused: (fn: Function) => *,
     *   disconnect: () => void,
     *   start: () => void,
     *   observer: MutationObserver|null,
     * }}
     */
    const observeMutationsCoalesced = window.Weline.observeMutationsCoalesced;
    const observeDomMutations = window.Weline.dom.observe;

    /**
     * 模块加载器
     */
    class ModuleLoader {
        constructor() {
            this.loadedModules = new Map();
            this.loadingModules = new Map();
            /** Cap parallel <script> inserts so one page cannot flood H2 streams. */
            this.maxConcurrentScripts = 4;
            this.scriptInflight = 0;
            /** @type {Array<() => void>} */
            this.scriptWaitQueue = [];
            /** @type {Map<string, Promise<void>>} absolute script URL → settled load promise (dedupe) */
            this.scriptUrlLoads = new Map();
        }

        /**
         * 模块基础 URL（由 Frontend head 注入 runtimeConfig.modulesBaseUrl）
         */
        getModulesBaseUrl() {
            if (runtimeConfig.modulesBaseUrl) {
                return runtimeConfig.modulesBaseUrl;
            }
            throw new Error('[Weline.ModuleLoader] modulesBaseUrl 未配置，请在 Frontend 模块的 head 模板中配置 modulesBaseUrl');
        }

        getScriptUrl(url) {
            if (url.indexOf('_weline_dev=') !== -1 || url.indexOf('weline_asset=') !== -1) {
                return url;
            }
            const assetVersion = encodeURIComponent(String(
                runtimeConfig.assetVersion ||
                runtimeConfig.deployVersion ||
                runtimeConfig.deploy_version ||
                ''
            ).trim());
            if (!assetVersion) {
                return url;
            }
            const isDev = runtimeConfig.debug ||
                window.DEV ||
                window.location.hostname === 'localhost' ||
                window.location.hostname === '127.0.0.1';
            const separator = url.indexOf('?') === -1 ? '?' : '&';
            // 生产静态 immutable 长缓存：版本查询是唯一能换掉老客户端 JS 的手段。
            if (!isDev) {
                return `${url}${separator}weline_asset=${assetVersion}`;
            }
            return `${url}${separator}_weline_dev=${assetVersion}`;
        }

        /**
         * Resolve Weline_Module::path or absolute/http paths (Theme StaticResourceResolver 对齐).
         */
        resolveStaticPath(modulePath) {
            if (!modulePath || typeof modulePath !== 'string') {
                return modulePath;
            }
            if (modulePath.indexOf('http://') === 0 || modulePath.indexOf('https://') === 0) {
                return modulePath;
            }
            // 纠偏：历史 compile 在 DEV 烤死的 /Vendor/Module/view/statics/... 绝对路径。
            // 生产主机上若原样请求会 404，导致 currency/i18n/wishlist 等模块装不上。
            if (modulePath.charAt(0) === '/') {
                const bakedDev = modulePath.match(/^\/([^\/]+)\/([^\/]+)\/view\/statics\/(.+)$/);
                if (bakedDev) {
                    const vendorName = bakedDev[1];
                    const moduleNamePart = bakedDev[2];
                    let filePath = bakedDev[3];
                    let querySuffix = '';
                    const queryPos = filePath.indexOf('?');
                    if (queryPos !== -1) {
                        querySuffix = filePath.slice(queryPos);
                        filePath = filePath.slice(0, queryPos);
                    }
                    const isDevHost = runtimeConfig.debug ||
                        window.DEV ||
                        window.location.hostname === 'localhost' ||
                        window.location.hostname === '127.0.0.1';
                    if (isDevHost) {
                        return modulePath;
                    }
                    const staticRoot = String(runtimeConfig.staticBaseUrl || '/static').replace(/\/+$/, '');
                    const prodFilePath = this.preferMinJsPath(filePath);
                    return `${staticRoot}/${vendorName}/${moduleNamePart}/${prodFilePath}${querySuffix}`;
                }
                return modulePath;
            }
            if (modulePath.indexOf('::') === -1) {
                return modulePath;
            }
            const parts = modulePath.split('::');
            if (parts.length !== 2) {
                return modulePath;
            }
            const moduleName = parts[0].trim();
            let filePath = parts[1].trim().replace(/^\/+/, '');
            // Keep ?query out of the filesystem path (e.g. Module::js/foo.js?v=mtime).
            let querySuffix = '';
            const queryPos = filePath.indexOf('?');
            if (queryPos !== -1) {
                querySuffix = filePath.slice(queryPos);
                filePath = filePath.slice(0, queryPos);
            }
            const modulePathParts = moduleName.split('_');
            const vendorName = modulePathParts[0];
            const moduleNamePart = modulePathParts.slice(1).join('_');
            const normalizedModuleName = `${vendorName}/${moduleNamePart}`;
            const isDev = runtimeConfig.debug ||
                window.DEV ||
                window.location.hostname === 'localhost' ||
                window.location.hostname === '127.0.0.1';
            if (isDev) {
                return `/${normalizedModuleName}/view/statics/${filePath}${querySuffix}`;
            }
            const staticRoot = String(runtimeConfig.staticBaseUrl || '/static').replace(/\/+$/, '');
            // PROD: prefer companion *.min.js when the registry still points at pretty sources.
            // appendScript falls back to the non-min URL on 404 so modules without a min stay safe.
            const prodFilePath = this.preferMinJsPath(filePath);
            return `${staticRoot}/${normalizedModuleName}/${prodFilePath}${querySuffix}`;
        }

        /**
         * Map foo.js → foo.min.js (leave .min.js / non-js alone).
         */
        preferMinJsPath(filePath) {
            const path = String(filePath || '');
            if (!/\.js$/i.test(path) || /\.min\.js$/i.test(path)) {
                return path;
            }
            return path.replace(/\.js$/i, '.min.js');
        }

        /**
         * Pretty counterpart of a .min.js URL/path (for 404 fallback).
         */
        prettyJsPath(filePath) {
            const path = String(filePath || '');
            if (!/\.min\.js$/i.test(path)) {
                return path;
            }
            return path.replace(/\.min\.js$/i, '.js');
        }

        ensureModulesConfig() {
            if (this._modulesConfigPromise) {
                return this._modulesConfigPromise;
            }
            const url = runtimeConfig.modulesConfigUrl;
            if (!url) {
                this._modulesConfigPromise = Promise.resolve();
                return this._modulesConfigPromise;
            }
            if (window.WelineModulesConfig && window.WelineModulesConfig.__welineMerged === true) {
                this._modulesConfigPromise = Promise.resolve();
                return this._modulesConfigPromise;
            }
            this._modulesConfigPromise = new Promise((resolve) => {
                const script = document.createElement('script');
                script.src = this.getScriptUrl(url);
                script.async = true;
                script.onload = () => {
                    if (window.WelineModulesConfig) {
                        window.WelineModulesConfig.__welineMerged = true;
                    }
                    resolve();
                };
                script.onerror = () => resolve();
                document.head.appendChild(script);
            });
            return this._modulesConfigPromise;
        }

        lookupModuleConfig(moduleName) {
            const cfg = window.WelineModulesConfig || {};
            const aliases = cfg.moduleAliases || {};
            const modules = cfg.modules || {};
            const resolvedName = aliases[moduleName] || moduleName;
            return {
                resolvedName: resolvedName,
                moduleConfig: modules[resolvedName] || modules[moduleName] || null,
            };
        }

        resolveGlobalModule(globalVarName) {
            if (!globalVarName || typeof globalVarName !== 'string') {
                return undefined;
            }
            return globalVarName.split('.').reduce((owner, key) => owner == null ? undefined : owner[key], window);
        }

        isGlobalModuleReady(globalVarName, requireFullGlobal = false) {
            const module = this.resolveGlobalModule(globalVarName);
            if (!module) {
                return false;
            }
            if (!requireFullGlobal) {
                return true;
            }
            if (module.__full !== true) {
                return false;
            }
            if (globalVarName === 'WelineApiModule') {
                const requiredMethods = ['request', 'get', 'post', 'call', 'graph', 'stream', 'resource'];
                return requiredMethods.every(method => typeof module[method] === 'function');
            }
            return true;
        }

        /**
         * 加载模块
         * @param {string} moduleName 模块名称
         * @param {string} modulePath 模块路径（可选，默认从 modules 配置或 modulesBaseUrl）
         * @returns {Promise<any>}
         */
        async loadModule(moduleName, modulePath = null) {
            if (this.loadedModules.has(moduleName)) {
                return this.loadedModules.get(moduleName);
            }
            if (this.loadingModules.has(moduleName)) {
                return this.loadingModules.get(moduleName);
            }

            // 先同步登记 loading，再 await 配置，避免 declare 与属性扫描并发双插 script
            const loadPromise = (async () => {
                await this.ensureModulesConfig();

                if (this.loadedModules.has(moduleName)) {
                    return this.loadedModules.get(moduleName);
                }

                const lookup = this.lookupModuleConfig(moduleName);
                const moduleConfig = lookup.moduleConfig;
                let path = modulePath;
                let globalVarName = this.getGlobalVarName(moduleName);

                if (moduleConfig) {
                    // 显式 null = 无全局变量校验（Worker / 纯 IIFE 部件脚本）
                    if (Object.prototype.hasOwnProperty.call(moduleConfig, 'globalVar')) {
                        globalVarName = moduleConfig.globalVar;
                    }
                }

                let paths = [];
                if (path) {
                    paths = [this.resolveStaticPath(path)];
                } else if (moduleConfig && Array.isArray(moduleConfig.paths) && moduleConfig.paths.length > 0) {
                    paths = moduleConfig.paths.map((entry) => this.resolveStaticPath(entry));
                } else if (moduleConfig && typeof moduleConfig.paths === 'string') {
                    paths = [this.resolveStaticPath(moduleConfig.paths)];
                } else {
                    const modulesBaseUrl = this.getModulesBaseUrl();
                    // 回退路径按调用名（api/account）拼，不按别名后的注册名
                    if (moduleName === 'api') {
                        paths = [modulesBaseUrl + '.js'];
                    } else if (moduleName === 'account') {
                        paths = [modulesBaseUrl + '-account.js'];
                    } else {
                        paths = [modulesBaseUrl + '-' + moduleName + '.js'];
                    }
                }

                const requiresFullGlobal = globalVarName === 'WelineApiModule'
                    || globalVarName === 'WelineTokenStorage';
                if (this.isGlobalModuleReady(globalVarName, requiresFullGlobal)) {
                    const module = this.resolveGlobalModule(globalVarName);
                    this.loadedModules.set(moduleName, module);
                    return module;
                }

                const appendScript = (scriptPath, validateGlobal) => {
                    const primarySrc = this.getScriptUrl(scriptPath);
                    if (this.scriptUrlLoads.has(primarySrc)) {
                        return this.scriptUrlLoads.get(primarySrc).then(() => {
                            if (validateGlobal && globalVarName && !this.isGlobalModuleReady(globalVarName, requiresFullGlobal)) {
                                throw new Error('[Weline] ' + __('模块 %{1} 加载失败：未找到 %{2}', { 1: moduleName, 2: globalVarName }));
                            }
                        });
                    }

                    const loadOne = (src, allowPrettyFallback) => new Promise((resolve, reject) => {
                        const run = () => {
                            this.scriptInflight += 1;
                            const script = document.createElement('script');
                            script.src = src;
                            script.async = true;
                            // ESM 登记（type:"module"）必须带 script.type，否则 import.meta / export 会 SyntaxError
                            const scriptType = moduleConfig && (moduleConfig.type || moduleConfig.scriptType);
                            if (scriptType === 'module') {
                                script.type = 'module';
                            }
                            // 同源不强制 CORS；跨域再设 anonymous（module 脚本跨域同样需要）
                            try {
                                const resolved = new URL(script.src, window.location.href);
                                if (resolved.origin !== window.location.origin) {
                                    script.crossOrigin = 'anonymous';
                                }
                            } catch (_error) {
                            }

                            const loadTimeoutMs = 10000;
                            let settled = false;
                            const releaseSlot = () => {
                                this.scriptInflight = Math.max(0, this.scriptInflight - 1);
                                const next = this.scriptWaitQueue.shift();
                                if (typeof next === 'function') {
                                    next();
                                }
                            };
                            const settle = (fn) => {
                                if (settled) {
                                    return;
                                }
                                settled = true;
                                window.clearTimeout(timeoutId);
                                releaseSlot();
                                fn();
                            };
                            const timeoutId = window.setTimeout(() => {
                                try {
                                    script.onload = null;
                                    script.onerror = null;
                                    if (script.parentNode) {
                                        script.parentNode.removeChild(script);
                                    }
                                } catch (_cleanupError) {
                                }
                                settle(() => reject(new Error(
                                    '[Weline] ' + __('模块 %{1} 加载超时：%{2}', { 1: moduleName, 2: scriptPath })
                                )));
                            }, loadTimeoutMs);

                            script.onload = () => {
                                settle(() => {
                                    if (validateGlobal && globalVarName && !this.isGlobalModuleReady(globalVarName, requiresFullGlobal)) {
                                        reject(new Error('[Weline] ' + __('模块 %{1} 加载失败：未找到 %{2}', { 1: moduleName, 2: globalVarName })));
                                        return;
                                    }
                                    resolve();
                                });
                            };
                            script.onerror = () => {
                                settle(() => {
                                    // PROD .min.js miss → one retry on the pretty sibling, then fail.
                                    if (allowPrettyFallback && /\.min\.js(\?|$)/i.test(src)) {
                                        const pretty = this.getScriptUrl(this.prettyJsPath(scriptPath));
                                        if (pretty && pretty !== src) {
                                            loadOne(pretty, false).then(resolve, reject);
                                            return;
                                        }
                                    }
                                    reject(new Error(
                                        '[Weline] ' + __('模块 %{1} 加载失败：无法加载 %{2}', { 1: moduleName, 2: scriptPath })
                                    ));
                                });
                            };
                            document.head.appendChild(script);
                        };

                        if (this.scriptInflight >= this.maxConcurrentScripts) {
                            this.scriptWaitQueue.push(run);
                            return;
                        }
                        run();
                    });

                    const promise = loadOne(primarySrc, true);
                    // Cache the raw promise so concurrent callers share one fetch;
                    // on failure drop the entry so a later module can retry.
                    this.scriptUrlLoads.set(primarySrc, promise);
                    promise.catch(() => {
                        this.scriptUrlLoads.delete(primarySrc);
                    });
                    return promise;
                };

                for (let index = 0; index < paths.length; index += 1) {
                    await appendScript(paths[index], index === paths.length - 1);
                }

                const module = globalVarName ? this.resolveGlobalModule(globalVarName) : true;
                this.loadedModules.set(moduleName, module);
                return module;
            })().finally(() => {
                this.loadingModules.delete(moduleName);
            });

            this.loadingModules.set(moduleName, loadPromise);
            return loadPromise;
        }

        /**
         * 获取模块的全局变量名
         * @param {string} moduleName 模块名称
         * @returns {string}
         */
        getGlobalVarName(moduleName) {
            // Transport/microkernel aliases only. Business modules MUST set globalVar in weline.modules.js.
            const nameMap = {
                'api': 'WelineApiModule',
                'welineApi': 'WelineApiModule',
                'welineApiTokenStorage': 'WelineTokenStorage',
                'dom': 'WelineDomModule',
                'welineDom': 'WelineDomModule',
            };
            return nameMap[moduleName] || `Weline${moduleName.charAt(0).toUpperCase() + moduleName.slice(1)}Module`;
        }

        /**
         * 检查模块是否已加载
         * @param {string} moduleName 模块名称
         * @returns {boolean}
         */
        isModuleLoaded(moduleName) {
            return this.loadedModules.has(moduleName);
        }

        /**
         * 模块是否正在加载
         * @param {string} moduleName
         * @returns {boolean}
         */
        isModuleLoading(moduleName) {
            return this.loadingModules.has(moduleName);
        }

        /**
         * 属性 / declare 加载是否应跳过（已加载 / 加载中）
         * @param {string} moduleName
         * @returns {boolean}
         */
        shouldSkipAttributeLoad(moduleName) {
            return this.isModuleLoaded(moduleName)
                || this.isModuleLoading(moduleName);
        }
    }

    const moduleLoader = new ModuleLoader();

    /**
     * 翻译函数辅助方法（简化调用）
     * @param {string} key 翻译键
     * @param {Object} params 参数对象
     * @returns {string} 翻译后的文本
     */
    const __ = (key, params = {}) => {
        // 核心 i18n：Framework 模组；Theme declare / data-weline-load 加载。
        if (window.WelineI18n && typeof window.WelineI18n.translate === 'function') {
            return window.WelineI18n.translate(key, params);
        }
        if (window.Weline && window.Weline.i18n && typeof window.Weline.i18n.translate === 'function') {
            return window.Weline.i18n.translate(key, params);
        }
        return key;
    };

    /**
     * Maintenance / 503 UI lives in Weline_Maintenance (maintenanceAsyncWait).
     * Framework only wires a lazy loader — forbid business/HTML here.
     */
    (function installMaintenanceHandlerLazyBridge() {
        const MODULE_NAME = 'maintenanceAsyncWait';
        const WAIT_STORAGE_KEY = 'weline_mw_wait_gift';

        function loadMaintenanceModule() {
            if (window.WelineMaintenanceAsyncWait
                && typeof window.WelineMaintenanceAsyncWait.handle === 'function') {
                return Promise.resolve(window.WelineMaintenanceAsyncWait);
            }
            // Prefer ModuleLoader directly so this works before window.Weline is assigned.
            return moduleLoader.loadModule(MODULE_NAME).then(() => window.WelineMaintenanceAsyncWait || null);
        }

        runtimeConfig.api = runtimeConfig.api || {};
        if (typeof runtimeConfig.api.maintenanceHandler !== 'function') {
            runtimeConfig.api.maintenanceHandler = function maintenanceHandler(ctx) {
                loadMaintenanceModule().then((mod) => {
                    if (mod && typeof mod.handle === 'function') {
                        mod.handle(ctx && typeof ctx === 'object' ? ctx : {});
                    }
                }).catch((error) => {
                    console.warn('[Weline] maintenanceAsyncWait load failed:', error && error.message ? error.message : error);
                });
            };
        }

        function maybeRedeemWaitGiftAfterReload() {
            let hasToken = false;
            try {
                hasToken = !!sessionStorage.getItem(WAIT_STORAGE_KEY);
            } catch (e) {
                hasToken = false;
            }
            if (!hasToken) {
                return;
            }
            loadMaintenanceModule().then((mod) => {
                if (mod && typeof mod.tryRedeemSameUrlToken === 'function') {
                    mod.tryRedeemSameUrlToken();
                }
            }).catch(() => undefined);
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', maybeRedeemWaitGiftAfterReload);
        } else {
            maybeRedeemWaitGiftAfterReload();
        }
    })();

    /**
     * Weline 主对象
     */
    const Weline = {
        __initialized: true,
        __version: '1.0.0',
        config: runtimeConfig,
        loader: moduleLoader,

        /**
         * 预加载模块
         * @param {string|string[]} modules 模块名称或模块名称数组
         * @returns {Promise<void|void[]>} 返回Promise，如果传入数组则返回Promise数组
         * 
         * @example
         * // 预加载单个模块
         * await Weline.preLoad('account');
         * 
         * @example
         * // 预加载多个模块
         * await Weline.preLoad(['api', 'account']);
         * 
         * @example
         * // 预加载多个模块（不等待）
         * Weline.preLoad(['api', 'account']).catch(() => {});
         */
        preLoad: async (modules) => {
            if (!modules) {
                return Promise.resolve();
            }

            // 如果是字符串，转换为数组
            const moduleList = Array.isArray(modules) ? modules : [modules];

            // 加载所有模块
            const loadPromises = moduleList.map(moduleName => {
                return moduleLoader.loadModule(moduleName).catch((error) => {
                    console.warn(`[Weline] ${__('预加载模块 %{1} 失败', { 1: moduleName })}:`, error.message);
                    // 不抛出错误，允许其他模块继续加载
                    return null;
                });
            });

            // 如果只有一个模块，返回单个Promise结果
            if (moduleList.length === 1) {
                return loadPromises[0];
            }

            // 多个模块，返回Promise.all
            return Promise.all(loadPromises);
        },

        /**
         * Api 模块代理（stub；weline-api.js 加载后会替换为同步 ApiModule）。
         * 若完整模块已先于本文件执行，保留 __full Api，禁止 stub 盖写。
         */
        Api: (window.Weline && window.Weline.Api && window.Weline.Api.__full === true)
            ? window.Weline.Api
            : (window.WelineApiModule && window.WelineApiModule.__full === true)
                ? window.WelineApiModule
            : {
            __fallback: true,
            _promoteFullApi(ApiModule) {
                if (ApiModule && ApiModule.__full === true && window.Weline) {
                    window.Weline.Api = ApiModule;
                }
                return ApiModule;
            },
            async call(provider, operation, params, options) {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.call(provider, operation, params, options);
            },
            async graph(graph, options) {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.graph(graph, options);
            },
            async stream(channel, params, options) {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.stream(channel, params, options);
            },
            async resource(provider, optionalMap) {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.resource(provider, optionalMap);
            },
            /**
             * 发送请求
             */
            async request(url, options) {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.request(url, options);
            },
            async enableAutoRequests() {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.enableAutoRequests();
            },
            async disableAutoRequests() {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.disableAutoRequests();
            },
            async bootstrapScope() {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                if (ApiModule && typeof ApiModule.bootstrapScope === 'function') {
                    return ApiModule.bootstrapScope();
                }
                return null;
            },
            async getClient() {
                const ApiModule = this._promoteFullApi(await moduleLoader.loadModule('api'));
                return ApiModule.getClient();
            },
        },

        /**
         * 按需加载模块（返回真实模块，如 WelineApiModule）。
         * 用法：Weline.load('api').then(api => api.resource('consent').status({}))
         */
        load: (moduleName, modulePath = null) => moduleLoader.loadModule(moduleName, modulePath),

        /**
         * 声明模块（主题规范：部件/布局必须 declare 或 data-weline-load，禁止直引 script）。
         * @param {string|string[]} moduleNames
         * @param {boolean|string|string[]|{load?: 'eager'|'defer'|'none', path?: string|string[]}} loadImmediatelyOrCustomPath
         * @param {string|string[]|null} customPath
         */
        declare: async (moduleNames, loadImmediatelyOrCustomPath = false, customPath = null) => {
            if (!moduleNames) {
                return;
            }
            let mode = 'none';
            let path = customPath;
            if (loadImmediatelyOrCustomPath && typeof loadImmediatelyOrCustomPath === 'object'
                && !Array.isArray(loadImmediatelyOrCustomPath)
            ) {
                const opts = loadImmediatelyOrCustomPath;
                if (opts.path !== undefined) {
                    path = opts.path;
                }
                if (opts.load === 'eager' || opts.load === 'defer' || opts.load === 'none') {
                    mode = opts.load;
                } else if (opts.loadImmediately === true) {
                    mode = 'eager';
                } else if (opts.loadImmediately === false) {
                    mode = (runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.loadDeclaredDeferred)
                        ? 'defer'
                        : 'none';
                }
            } else if (typeof loadImmediatelyOrCustomPath === 'boolean') {
                if (loadImmediatelyOrCustomPath) {
                    mode = 'eager';
                } else if (runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.loadDeclaredDeferred) {
                    // 默认：声明即延后加载（不再是“只登记不加载”）
                    mode = 'defer';
                } else {
                    mode = 'none';
                }
            } else if (
                typeof loadImmediatelyOrCustomPath === 'string'
                || Array.isArray(loadImmediatelyOrCustomPath)
            ) {
                path = loadImmediatelyOrCustomPath;
                mode = (runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.loadDeclaredDeferred)
                    ? 'defer'
                    : 'none';
            }

            if (mode === 'none') {
                return;
            }
            const list = Array.isArray(moduleNames) ? moduleNames : [moduleNames];
            const runLoad = () => Promise.all(
                list.map((name) => moduleLoader.loadModule(name, path).catch(() => null))
            );
            if (mode === 'eager') {
                await runLoad();
                return;
            }
            const idleTimeout = Math.max(
                0,
                Number((runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.idleTimeoutMs) || 2000) || 2000
            );
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(() => { runLoad(); }, { timeout: idleTimeout });
            } else {
                window.setTimeout(() => { runLoad(); }, 0);
            }
        },

        /**
         * Declarative UI mount (framework). Business modules only provide(surface, handler).
         * Hosts declare data-weline-mount / -load / -after; never hard-code surfaces here.
         */
        mount: null,

    };

    /**
     * Framework UI mount orchestrator (lazy).
     * - Hosts declare data-weline-mount="{providerKey}/{surface}"
     * - Optional data-weline-mount-load / data-weline-mount-after
     * - Providers call Weline.mount.provide(surface, handler)
     * - Performance: no core boot / auto-scan unless page declares [data-weline-mount]
     */
    Weline.mount = (function createLazyMountFacade() {
        function pageDeclaresMount(root) {
            try {
                const scope = root && root.querySelector ? root : document;
                return !!scope.querySelector('[data-weline-mount]');
            } catch (_e) {
                return false;
            }
        }

        let core = null;

        function buildMountCore() {
            /** @type {Map<string, Function>} */
            const providers = new Map();
            /** @type {Map<string, Array<{resolve: Function, reject: Function, timeoutId: *}> >} */
            const waiters = new Map();
            let scanTimer = null;
            let scanChain = Promise.resolve();

            function splitCsv(raw) {
                return String(raw || '')
                    .split(',')
                    .map((part) => part.trim())
                    .filter((part) => part);
            }

            function normalizeSurface(raw) {
                return String(raw || '').trim();
            }

            function hostSurface(host) {
                if (!host || typeof host.getAttribute !== 'function') {
                    return '';
                }
                return normalizeSurface(host.getAttribute('data-weline-mount'));
            }

            function hostState(host) {
                return String((host && host.getAttribute && host.getAttribute('data-weline-mount-state')) || '')
                    .trim()
                    .toLowerCase();
            }

            function isSettledState(state) {
                return state === 'ready' || state === 'empty' || state === 'error';
            }

            function surfaceSettled(surface, root) {
                const scope = root && root.querySelectorAll ? root : document;
                const nodes = scope.querySelectorAll('[data-weline-mount="' + surface + '"]');
                if (!nodes.length) {
                    return false;
                }
                let settled = false;
                nodes.forEach((node) => {
                    if (isSettledState(hostState(node))) {
                        settled = true;
                    }
                });
                return settled;
            }

            function depsReady(host, root) {
                const deps = splitCsv(host.getAttribute('data-weline-mount-after'));
                if (!deps.length) {
                    return true;
                }
                for (let i = 0; i < deps.length; i += 1) {
                    if (!surfaceSettled(deps[i], root || document)) {
                        return false;
                    }
                }
                return true;
            }

            function flushWaiters(surface) {
                const key = normalizeSurface(surface);
                const list = waiters.get(key);
                if (!list || !list.length) {
                    return;
                }
                waiters.delete(key);
                list.forEach((entry) => {
                    try {
                        if (entry.timeoutId) {
                            clearTimeout(entry.timeoutId);
                        }
                    } catch (_t) { /* ignore */ }
                    try {
                        entry.resolve({ surface: key, state: 'ready' });
                    } catch (_r) { /* ignore */ }
                });
            }

            function emitReady(host, surface, result) {
                try {
                    host.dispatchEvent(new CustomEvent('weline:mount:ready', {
                        bubbles: true,
                        detail: { surface: surface, host: host, result: result || null },
                    }));
                } catch (_e) { /* ignore */ }
                try {
                    document.dispatchEvent(new CustomEvent('weline:mount:ready', {
                        detail: { surface: surface, host: host, result: result || null },
                    }));
                } catch (_d) { /* ignore */ }
                if (isSettledState(hostState(host))) {
                    flushWaiters(surface);
                }
            }

            function loadHostModules(host) {
                const names = splitCsv(host.getAttribute('data-weline-mount-load'));
                if (!names.length) {
                    return Promise.resolve([]);
                }
                return Promise.all(names.map((name) => Weline.load(name).catch(() => null)));
            }

            function processHost(host, options) {
                const opts = options || {};
                const force = !!opts.force;
                const root = opts.root || document;
                const surface = hostSurface(host);
                if (!surface) {
                    return Promise.resolve({ skipped: true, reason: 'no_surface' });
                }
                if (!force && isSettledState(hostState(host))) {
                    return Promise.resolve({ skipped: true, reason: 'already_settled', surface: surface });
                }
                if (!depsReady(host, root)) {
                    try {
                        host.setAttribute('data-weline-mount-state', 'waiting');
                    } catch (_w) { /* ignore */ }
                    return Promise.resolve({ skipped: true, reason: 'waiting_deps', surface: surface });
                }
                return loadHostModules(host).then(() => {
                    const runHandler = (handler) => Promise.resolve()
                        .then(() => handler(host, { force: force, surface: surface, root: root }))
                        .then((result) => {
                            emitReady(host, surface, result);
                            scheduleScan({ force: false, delayMs: 0 });
                            return { ok: true, surface: surface, result: result };
                        })
                        .catch((error) => {
                            try {
                                host.setAttribute('data-weline-mount-state', 'error');
                            } catch (_e) { /* ignore */ }
                            emitReady(host, surface, { error: error });
                            scheduleScan({ force: false, delayMs: 0 });
                            return { ok: false, surface: surface, error: error };
                        });
                    let handler = providers.get(surface);
                    if (typeof handler === 'function') {
                        return runHandler(handler);
                    }
                    // mount-load scripts may defer provide via setTimeout(0); one macrotask retry.
                    return new Promise((resolve) => {
                        setTimeout(() => {
                            handler = providers.get(surface);
                            if (typeof handler !== 'function') {
                                try {
                                    if (hostState(host) !== 'waiting') {
                                        host.setAttribute('data-weline-mount-state', 'pending');
                                    }
                                } catch (_p) { /* ignore */ }
                                resolve({ skipped: true, reason: 'no_provider', surface: surface });
                                return;
                            }
                            resolve(runHandler(handler));
                        }, 0);
                    });
                });
            }

            function collectHosts(root) {
                const scope = root && root.querySelectorAll ? root : document;
                return Array.from(scope.querySelectorAll('[data-weline-mount]'));
            }

            function scan(options) {
                const opts = options || {};
                const root = opts.root || document;
                if (!pageDeclaresMount(root)) {
                    return Promise.resolve({ skipped: true, reason: 'no_hosts' });
                }
                const force = !!opts.force;
                const hosts = collectHosts(root);
                // Second pass must not force-remount settled hosts — that wiped nested
                // social-quick slots created during the first pass (login-panel).
                const runPass = (passForce) => Promise.all(
                    hosts.map((host) => processHost(host, { force: !!passForce, root: root }))
                );
                scanChain = scanChain
                    .catch(() => null)
                    .then(() => runPass(force))
                    .then((first) => runPass(false).then((second) => ({ first: first, second: second })));
                return scanChain;
            }

            function scheduleScan(options) {
                const opts = options || {};
                if (!pageDeclaresMount(opts.root || document)) {
                    return;
                }
                if (scanTimer) {
                    clearTimeout(scanTimer);
                }
                scanTimer = setTimeout(() => {
                    scanTimer = null;
                    scan(opts);
                }, opts.delayMs != null ? Number(opts.delayMs) || 0 : 0);
            }

            function provide(surface, handler) {
                const key = normalizeSurface(surface);
                if (!key || typeof handler !== 'function') {
                    return false;
                }
                providers.set(key, handler);
                // Only wake scan when this surface is declared on the page.
                if (document.querySelector('[data-weline-mount="' + key + '"]')) {
                    scheduleScan({ force: false, reason: 'provide' });
                }
                return true;
            }

            function waitFor(surface, options) {
                const key = normalizeSurface(surface);
                const opts = options || {};
                const root = opts.root || document;
                const timeoutMs = Math.max(0, Number(opts.timeoutMs) || 15000);
                if (!key) {
                    return Promise.reject(new Error('mount_surface_required'));
                }
                if (surfaceSettled(key, root)) {
                    return Promise.resolve({ surface: key, state: 'ready' });
                }
                return new Promise((resolve, reject) => {
                    const entry = { resolve: resolve, reject: reject, timeoutId: null };
                    if (!waiters.has(key)) {
                        waiters.set(key, []);
                    }
                    waiters.get(key).push(entry);
                    if (timeoutMs > 0) {
                        entry.timeoutId = setTimeout(() => {
                            const list = waiters.get(key) || [];
                            const next = list.filter((item) => item !== entry);
                            if (next.length) {
                                waiters.set(key, next);
                            } else {
                                waiters.delete(key);
                            }
                            reject(new Error('mount_wait_timeout:' + key));
                        }, timeoutMs);
                    }
                    scheduleScan({ force: !!opts.force, root: root });
                });
            }

            function hasProvider(surface) {
                return providers.has(normalizeSurface(surface));
            }

            return {
                provide: provide,
                scan: scan,
                waitFor: waitFor,
                hasProvider: hasProvider,
                scheduleScan: scheduleScan,
            };
        }

        function ensureMountCore() {
            if (!core) {
                core = buildMountCore();
            }
            return core;
        }

        whenDomReady(() => {
            if (!pageDeclaresMount(document)) {
                return;
            }
            ensureMountCore().scheduleScan({ force: false, delayMs: 0 });
        });

        document.addEventListener('weline:mount:scan', (event) => {
            const detail = (event && event.detail) || {};
            const root = detail.root || document;
            if (!pageDeclaresMount(root) && !pageDeclaresMount(document)) {
                return;
            }
            ensureMountCore().scan({
                force: !!detail.force,
                root: root,
            });
        });

        return {
            provide: function provide(surface, handler) {
                return ensureMountCore().provide(surface, handler);
            },
            scan: function scan(options) {
                const opts = options || {};
                const root = opts.root || document;
                if (!pageDeclaresMount(root) && !pageDeclaresMount(document)) {
                    return Promise.resolve({ skipped: true, reason: 'no_hosts' });
                }
                return ensureMountCore().scan(opts);
            },
            waitFor: function waitFor(surface, options) {
                return ensureMountCore().waitFor(surface, options);
            },
            hasProvider: function hasProvider(surface) {
                return !!(core && core.hasProvider(surface));
            },
            scheduleScan: function scheduleScan(options) {
                const opts = options || {};
                if (!pageDeclaresMount(opts.root || document) && !pageDeclaresMount(document)) {
                    return;
                }
                return ensureMountCore().scheduleScan(opts);
            },
        };
    })();

    /**
     * Run after DOM is interactive (DOMContentLoaded), or immediately if already past that.
     * @param {() => void} fn
     */
    function whenDomReady(fn) {
        if (typeof fn !== 'function') {
            return;
        }
        const run = () => {
            try {
                fn();
            } catch (error) {
                console.warn('[Weline] whenDomReady callback failed:', error);
            }
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', run, { once: true });
            return;
        }
        run();
    }

    /**
     * @deprecated Use whenDomReady. Kept as alias so older callers keep DOM timing.
     * @param {() => void} fn
     */
    function whenHtmlDocumentLoaded(fn) {
        whenDomReady(fn);
    }

    /**
     * Whether attribute/declare module should idle-defer.
     * @param {string} name
     * @returns {boolean}
     */
    function shouldDeferAttributeModule(name) {
        const cfg = runtimeConfig.modulesLoad || {};
        const eager = Array.isArray(cfg.eagerModules) ? cfg.eagerModules : [];
        const deferred = Array.isArray(cfg.deferredModules) ? cfg.deferredModules : [];
        if (eager.indexOf(name) !== -1) {
            return false;
        }
        if (deferred.indexOf(name) !== -1) {
            return true;
        }
        // Per-module policy from owning module's weline.modules.js (load: 'defer'|'eager').
        try {
            const lookup = moduleLoader.lookupModuleConfig(name);
            const modLoad = lookup && lookup.moduleConfig
                ? String(lookup.moduleConfig.load || '').toLowerCase()
                : '';
            if (modLoad === 'eager') {
                return false;
            }
            if (modLoad === 'defer') {
                return true;
            }
        } catch (e) {
            // ignore lookup errors; fall through to deferByDefault
        }
        return cfg.deferByDefault !== false;
    }

    /**
     * @returns {number}
     */
    function modulesLoadIdleTimeoutMs() {
        const n = Number((runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.idleTimeoutMs) || 2000);
        return Number.isFinite(n) && n >= 0 ? n : 2000;
    }

    /**
     * Storefront generation identity (themePublishedVersionId) via Cookie.
     * Cookie is server Set-Cookie (not HttpOnly); JS only compares and prompts.
     */
    const STOREFRONT_GEN_COOKIE = 'weline_storefront_gen';
    const STOREFRONT_GEN_PROMPT_GUARD_KEY = 'weline.storefront_gen_prompt_at';

    function readStorefrontGenerationCookie() {
        try {
            const raw = String(document.cookie || '');
            if (!raw) {
                return '';
            }
            const parts = raw.split(';');
            const prefix = STOREFRONT_GEN_COOKIE + '=';
            for (let i = 0; i < parts.length; i += 1) {
                const part = String(parts[i] || '').trim();
                if (part.indexOf(prefix) === 0) {
                    return decodeURIComponent(part.slice(prefix.length).trim());
                }
            }
        } catch (_e) {
            // Cookie access may be blocked.
        }
        return '';
    }

    function readPageStorefrontGenerationId() {
        try {
            const cfg = (window.Weline && window.Weline.config) || runtimeConfig || {};
            return String(
                cfg.themePublishedVersionId
                || cfg.theme_published_version_id
                || (cfg.api && (cfg.api.themePublishedVersionId || cfg.api.theme_published_version_id))
                || ''
            ).trim();
        } catch (_e) {
            return '';
        }
    }

    /**
     * Align readable generation cookie to the document bake stamp (host + apex Domain).
     * html-disk / shared FPC HIT cannot Set-Cookie; a wrong-scope sticky cookie must
     * not force reload loops against a correct page stamp.
     * @param {string} pageId
     * @returns {boolean} true when write attempted
     */
    function syncStorefrontGenerationCookieToPage(pageId) {
        const id = String(pageId || '').trim();
        if (id === '') {
            return false;
        }
        try {
            const name = STOREFRONT_GEN_COOKIE;
            const enc = encodeURIComponent(id);
            const host = String((location && location.hostname) || '').replace(/^\./, '');
            document.cookie = name + '=; Path=/; Max-Age=0';
            if (host) {
                document.cookie = name + '=; Path=/; Domain=.' + host + '; Max-Age=0; Secure';
                document.cookie = name + '=; Path=/; Domain=' + host + '; Max-Age=0; Secure';
                // Apex sibling (.example.com) when on www.example.com
                const parts = host.split('.');
                if (parts.length >= 2) {
                    const apex = parts.slice(-2).join('.');
                    if (apex && apex !== host) {
                        document.cookie = name + '=; Path=/; Domain=.' + apex + '; Max-Age=0; Secure';
                    }
                }
            }
            document.cookie = name + '=' + enc + '; Path=/; Max-Age=31536000; Secure; SameSite=Lax';
            if (host) {
                const parts = host.split('.');
                if (parts.length >= 2) {
                    const apex = parts.slice(-2).join('.');
                    document.cookie = name + '=' + enc
                        + '; Path=/; Domain=.' + apex + '; Max-Age=31536000; Secure; SameSite=Lax';
                }
            }
            return true;
        } catch (_e) {
            return false;
        }
    }

    /**
     * Theme/UI tip + auto-reload when *server* generation left the page behind
     * (ScopeBootstrap / QueryBin). Never uses native window.confirm/alert.
     * @param {string} [message]
     * @param {string} [pageGenerationToken] 16-hex slot; requests NG/WLS for that FPC
     * @returns {boolean} true when reload started (or tip shown with reload attempted)
     */
    function promptStorefrontGenerationRefresh(message, pageGenerationToken) {
        try {
            const now = Date.now();
            const last = Number(sessionStorage.getItem(STOREFRONT_GEN_PROMPT_GUARD_KEY) || 0) || 0;
            if (last > 0 && (now - last) < 8000) {
                return false;
            }
            sessionStorage.setItem(STOREFRONT_GEN_PROMPT_GUARD_KEY, String(now));
        } catch (_storageError) {
            // sessionStorage may be blocked; still attempt one reload.
        }

        const tip = String(message || '').trim()
            || (typeof __ === 'function'
                ? __('主题已发布新版本。请重新加载页面以继续。')
                : '主题已发布新版本。请重新加载页面以继续。');

        try {
            const toast = window.Weline && window.Weline.UI && window.Weline.UI.toast;
            if (toast && typeof toast.warning === 'function') {
                toast.warning(tip);
            } else if (toast && typeof toast.show === 'function') {
                toast.show(tip, { tone: 'warning' });
            }
        } catch (_toastError) {
            // Toast is optional; reload still proceeds.
        }

        return navigateToRequestedPageGeneration(pageGenerationToken);
    }

    /**
     * Ask Nginx and WLS for this generation's FPC. `w_pg` changes the URL so a
     * stale CDN copy is not reused. Without a token there is no different document to
     * fetch — reloading the same URL only re-requests the HTML that just failed.
     * @param {string} [pageGenerationToken]
     * @returns {boolean} true when a navigation actually started
     */
    function navigateToRequestedPageGeneration(pageGenerationToken) {
        const gen = String(pageGenerationToken || '').trim().toLowerCase();
        try {
            if (!/^[a-f0-9]{16}$/.test(gen)) {
                return false;
            }
            const url = new URL(window.location.href);
            if (url.searchParams.get('w_pg') === gen) {
                // Already on this generation's slot: reloading it cannot change the answer.
                return false;
            }
            url.searchParams.set('w_pg', gen);
            try {
                document.cookie = 'weline_page_gen=' + gen + '; Path=/; Max-Age=31536000; SameSite=Lax'
                    + (window.location.protocol === 'https:' ? '; Secure' : '');
            } catch (_cookieError) {
                // Carry is best-effort; the w_pg navigation itself still proceeds.
            }
            window.location.assign(url.toString());
            return true;
        } catch (_navError) {
            return false;
        }
    }

    /**
     * Cookie vs page bake stamp：页面戳只代表本 HTML 文档，**不是**前进方向。
     *
     * 2026-11-01（Task 4 · R1 单调）：此前这里在 cookie 比页面**新**时也会
     * `syncStorefrontGenerationCookieToPage(pageId)`，把新签章**降级成旧值** —— 多 tab
     * 或多代次交替出现时互相拉扯，永远追不上新版本。现在只保留"补空"方向：
     * 仅当 cookie **缺失**时才写页面值；cookie 已存在一律不动，进度由
     * `WelineGenerationAnchor.ensureScopeAnchorAligned()` 统一判定。
     *
     * @returns {boolean} true when a mismatch was healed by cookie fill
     */
    function checkStorefrontGenerationIdentity() {
        const cookieId = readStorefrontGenerationCookie();
        const pageId = readPageStorefrontGenerationId();
        if (pageId === '') {
            return false;
        }
        if (cookieId === '') {
            // 仅补空，不覆盖已有签章（防降级）
            syncStorefrontGenerationCookieToPage(pageId);
            return true;
        }

        // cookie 已存在：不再回写页面值（R1）。差异交给世代锚点对齐处理。
        return false;
    }

    // 挂载到全局
    // 承接启动桩（head 最早执行的 inline 桩）的待办队列：桩把 declare/load/preLoad/
    // mount/dom.observe 的早期调用排进 __bootQueue，此处统一回放，使这些脚本可以 defer。
    const __bootQueue = (window.Weline && window.Weline.__bootQueue) || [];
    // weline-api.js may have finished between object literal build and this assign —
    // never leave a stub on top of an already-full WelineApiModule.
    if (window.WelineApiModule && window.WelineApiModule.__full === true) {
        Weline.Api = window.WelineApiModule;
    }
    // Preserve framework properties attached to the global object before weline.js runs
    // (e.g. Weline.ui from ui-kernel.js inside weline-core bundle), so window.Weline keeps
    // both the module runtime and framework UI microkernel on one object.
    if (window.Weline && typeof window.Weline === 'object') {
        Object.keys(window.Weline).forEach(function (key) {
            if (Weline[key] === undefined && window.Weline[key] !== undefined) {
                Weline[key] = window.Weline[key];
            }
        });
    }
    window.Weline = Weline;

    /**
     * 开发者领域外观：Weline.customer 与 Weline.checkout。
     * - 直接挂在 weline.js 导出的 window.Weline 上，任意页面无需额外 script 标签即可调用；
     * - 纯数据/会话门面：加载时零网络请求、零 UI 副作用，首次调用时才懒加载 BinQuery / account 模块；
     * - 自动对齐匿名购物车 guest_token、白名单过滤 QueryBin 参数（防多余字段触发严格校验报错）；
     * - 登录走页面主线程 fetch POST（确保 Set-Cookie 落进页面 Cookie jar），读/改资料走 BinQuery。
     */
    (function installWelineDomainFacades() {
        const SESSION_KEY = 'weline_frontend_session_user';
        const GUEST_TOKEN_STORAGE_KEY = 'weline.cart.guest_token';
        let guestTokenInflight = null;

        function safeStorageGet(storage, key) {
            try { return storage.getItem(key) || ''; } catch (_e) { return ''; }
        }
        function safeStorageSet(storage, key, value) {
            try { storage.setItem(key, value); } catch (_e) {}
        }
        function safeStorageRemove(storage, key) {
            try { storage.removeItem(key); } catch (_e) {}
        }
        function dispatchEvent(name, detail) {
            try {
                window.dispatchEvent(new CustomEvent(name, { detail: detail || {} }));
            } catch (_e) {}
        }
        function isPlainObject(v) {
            return !!v && typeof v === 'object' && !Array.isArray(v);
        }
        function flattenResult(res) {
            if (isPlainObject(res) && isPlainObject(res.data)) {
                return Object.assign({}, res.data, res);
            }
            return res;
        }
        function ensureSuccess(res, fallbackMessage) {
            if (!res || typeof res !== 'object') {
                throw new Error(fallbackMessage || 'Invalid response from server');
            }
            if (res.success === false) {
                const err = new Error(String(res.message || res.msg || fallbackMessage || 'Request failed'));
                err.code = res.code || 'business_error';
                err.response = res;
                throw err;
            }
            return flattenResult(res);
        }
        function pickParams(obj, allowedKeys) {
            const out = {};
            const src = isPlainObject(obj) ? obj : {};
            for (let i = 0; i < allowedKeys.length; i += 1) {
                const k = allowedKeys[i];
                if (src[k] !== undefined) {
                    out[k] = src[k];
                }
            }
            return out;
        }
        function apiResource(name) {
            if (window.Weline && window.Weline.Api && typeof window.Weline.Api.resource === 'function') {
                return Promise.resolve(window.Weline.Api.resource(name));
            }
            if (Weline && typeof Weline.load === 'function') {
                return Weline.load('api').then(function (apiModule) {
                    const api = (window.Weline && window.Weline.Api) || apiModule;
                    return Promise.resolve(api.resource(name));
                });
            }
            return Promise.reject(new Error('Weline.Api is unavailable'));
        }
        function resourceCall(resourceName, method, params, options) {
            return apiResource(resourceName).then(function (api) {
                if (!api || typeof api[method] !== 'function') {
                    throw new Error('API method unavailable: ' + resourceName + '.' + method);
                }
                return Promise.resolve(api[method](params || {}, Object.assign({ silent: true, requestTimeoutMs: 90000, timeoutMs: 90000 }, options || {})));
            });
        }

        // ---- 会话快照辅助（与 account-session.js localStorage 结构一致）----
        function readSessionCache() {
            try {
                const raw = safeStorageGet(window.localStorage, SESSION_KEY);
                if (!raw) return null;
                const parsed = JSON.parse(raw);
                return isPlainObject(parsed) ? parsed : null;
            } catch (_e) {
                return null;
            }
        }
        function hasIdentity(user) {
            return !!(isPlainObject(user) && (user.user_id || user.id || user.customer_id || user.email || user.username));
        }
        function writeSessionCache(isLogin, user) {
            const now = Date.now();
            const payload = {
                v: 1,
                isLogin: !!isLogin,
                user: isLogin && isPlainObject(user) ? user : null,
                verifiedAt: isLogin ? now : 0,
                renewAt: isLogin ? now + 86400000 : 0,
            };
            safeStorageSet(window.localStorage, SESSION_KEY, JSON.stringify(payload));
            try {
                const mod = window.WelineAccountModule;
                if (mod && typeof mod.applyFrontendSessionSnapshot === 'function') {
                    mod.applyFrontendSessionSnapshot(payload);
                }
            } catch (_e) {}
            return payload;
        }
        function applyCustomerProfileUpdate(user) {
            if (!isPlainObject(user)) return;
            try {
                const mod = window.WelineAccountModule;
                if (mod && typeof mod.applyFrontendProfileUpdate === 'function') {
                    mod.applyFrontendProfileUpdate(user);
                    return;
                }
            } catch (_e) {}
            const prev = readSessionCache();
            const base = (prev && prev.isLogin && isPlainObject(prev.user)) ? prev.user : {};
            writeSessionCache(true, Object.assign({}, base, user));
        }

        function localeAwarePath(path) {
            const fallback = String(path || '/');
            try {
                const segments = String(window.location.pathname || '').split('/').filter(Boolean);
                const markerIndex = segments.findIndex(function (seg) {
                    return seg.toLowerCase() === 'customer' || seg.toLowerCase() === 'cart' || seg.toLowerCase() === 'checkout';
                });
                const prefix = markerIndex > 0 ? '/' + segments.slice(0, markerIndex).join('/') : '';
                if (!prefix) return fallback;
                if (fallback === prefix || fallback.indexOf(prefix + '/') === 0 || fallback.indexOf(prefix + '?') === 0) {
                    return fallback;
                }
                return prefix + fallback;
            } catch (_e) {
                return fallback;
            }
        }

        // ---- guest_token / quote_token 辅助（与 cart.js、checkout 模板同一存储槽）----
        function readLocalGuestToken() {
            try {
                const cart = window.WelineCart;
                if (cart && typeof cart.getGuestSession === 'function') {
                    const s = cart.getGuestSession();
                    if (s && s.token) return String(s.token).trim();
                }
            } catch (_e) {}
            return safeStorageGet(window.sessionStorage, GUEST_TOKEN_STORAGE_KEY).trim();
        }
        function rememberGuestToken(token, expiresAt) {
            if (!token) return;
            try {
                if (window.WelineCart && typeof window.WelineCart.rememberGuestSession === 'function') {
                    window.WelineCart.rememberGuestSession(token, expiresAt || undefined);
                }
            } catch (_e) {}
            safeStorageSet(window.sessionStorage, GUEST_TOKEN_STORAGE_KEY, token);
        }
        function ensureGuestToken() {
            if (guestTokenInflight) return guestTokenInflight;
            const fallbackToken = readLocalGuestToken();
            guestTokenInflight = apiResource('cart').then(function (cartApi) {
                return Promise.resolve(cartApi.issueGuestToken({}, { silent: true, requestTimeoutMs: 60000, timeoutMs: 60000 }));
            }).then(function (result) {
                const payload = flattenResult(result) || {};
                const issued = String(payload.guest_token || '').trim();
                const expiresAt = Number(payload.expires_at_ms || 0) || undefined;
                if (issued) {
                    rememberGuestToken(issued, expiresAt);
                    return issued;
                }
                if (fallbackToken) return fallbackToken;
                throw new Error('guest_token_unavailable');
            }).catch(function () {
                return fallbackToken || '';
            }).finally(function () {
                guestTokenInflight = null;
            });
            return guestTokenInflight;
        }
        function quoteTokenStorageKey() {
            const site = window.site || {};
            const websiteId = String(site.website_id || site.websiteId || '0');
            return 'weline_checkout_quote_token_w' + websiteId;
        }
        function readStoredQuoteToken() {
            return safeStorageGet(window.sessionStorage, quoteTokenStorageKey()).trim();
        }
        function persistQuoteToken(token) {
            if (token) safeStorageSet(window.sessionStorage, quoteTokenStorageKey(), String(token).trim());
        }
        function sellingModeDefaults() {
            let mode = 'toc';
            try {
                if (window.WelineCart && typeof window.WelineCart.requestCartType === 'function') {
                    const m = String(window.WelineCart.requestCartType() || '').toLowerCase();
                    if (m === 'toc' || m === 'tob') mode = m;
                } else {
                    const m2 = String(safeStorageGet(window.localStorage, 'weline_selling_mode') || '').toLowerCase();
                    if (m2 === 'toc' || m2 === 'tob') mode = m2;
                }
            } catch (_e) {}
            return { cart_type: mode, selling_mode: mode };
        }
        function notifyCartChanged(detail) {
            const d = Object.assign({ source: 'Weline.checkout' }, detail || {});
            try {
                const cart = window.WelineCart;
                if (cart) {
                    if (typeof cart.clearCachedSummary === 'function') cart.clearCachedSummary();
                    if (typeof cart.markNeedsOriginRefresh === 'function') cart.markNeedsOriginRefresh();
                }
            } catch (_e) {}
            dispatchEvent('weline:cart-updated', d);
            dispatchEvent('weshop:cart:updated', d);
            dispatchEvent('weline:checkout:change', Object.assign({ type: 'cart' }, d));
        }

        const CART_SCOPE_PARAMS = ['cart_type', 'selling_mode', 'scope', 'website_id', 'website_code', 'store_code', 'channel_code', 'store_mode'];
        const CART_MUTATION_PARAMS = CART_SCOPE_PARAMS.concat(['item_id', 'coupon_code']);

        // ==================== Weline.customer ====================
        const customerFacade = {
            version: '1.0.0',

            /** 当前浏览器是否持有已登录会话快照（同步、零网络请求）。 */
            isLoggedIn: function () {
                const snap = readSessionCache();
                return !!(snap && snap.isLogin && hasIdentity(snap.user));
            },

            /** 同步读取本地已登录用户快照（未登录返回 null）。 */
            getUser: function () {
                const snap = readSessionCache();
                return (snap && snap.isLogin && hasIdentity(snap.user)) ? snap.user : null;
            },

            /**
             * 获取当前登录态（默认优先返回新鲜本地快照；{ force: true } 强制走 account.current 核对服务端会话）。
             * @returns Promise<{isLogin:boolean, logged_in:boolean, user:object|null}>
             */
            current: function (options) {
                const opts = isPlainObject(options) ? options : {};
                if (!opts.force) {
                    const snap = readSessionCache();
                    if (snap && snap.isLogin && hasIdentity(snap.user)) {
                        return Promise.resolve({ isLogin: true, logged_in: true, user: snap.user, fromCache: true });
                    }
                }
                return resourceCall('account', 'current', {}, { silent: true }).then(function (res) {
                    const flat = ensureSuccess(res, 'account.current failed');
                    const isLogin = !!(flat && (flat.isLogin || flat.logged_in)) && hasIdentity(flat && flat.user);
                    const user = isLogin ? flat.user : null;
                    if (isLogin) {
                        applyCustomerProfileUpdate(user);
                    } else {
                        writeSessionCache(false, null);
                    }
                    const result = { isLogin: isLogin, logged_in: isLogin, user: user, fromCache: false };
                    dispatchEvent('weline:customer:change', result);
                    return result;
                });
            },

            /**
             * 主线程 fetch POST 登录（Cookie 直接落页面 Cookie jar，不走 Worker）。
             * @param {{username?:string, email?:string, password:string, remember_duration?:number, redirect_url?:string, url?:string, redirect?:string|boolean}} credentials
             */
            login: function (credentials) {
                const creds = isPlainObject(credentials) ? credentials : {};
                const username = String(creds.username || creds.email || '').trim();
                const password = String(creds.password || '');
                if (!username || !password) {
                    return Promise.reject(new Error('username_and_password_required'));
                }

                let action = String(creds.url || '').trim();
                if (!action && typeof document !== 'undefined') {
                    const loginForm = document.querySelector('[data-w-component="account-login"] [data-w-login-form]')
                        || document.querySelector('form[action*="/customer/account/login"]');
                    if (loginForm && loginForm.getAttribute('action')) {
                        action = loginForm.getAttribute('action');
                    }
                    if (!action) {
                        const headerRoot = document.querySelector('[data-w-header-account="1"]');
                        const widgetLogin = headerRoot && headerRoot.getAttribute('data-login-url');
                        if (widgetLogin) action = widgetLogin;
                    }
                }
                if (!action) action = localeAwarePath('/customer/account/login');

                const formData = new FormData();
                formData.set('username', username);
                formData.set('password', password);
                if (creds.redirect_url || creds.redirect) {
                    formData.set('redirect_url', String(creds.redirect_url || creds.redirect));
                }
                if (creds.remember_duration !== undefined) {
                    formData.set('remember_duration', String(Number(creds.remember_duration) || 0));
                }
                if (creds.remember === true) {
                    formData.set('remember', '1');
                }
                ['captcha_provider', 'captcha_token', 'captcha_response'].forEach(function (ck) {
                    if (creds[ck] !== undefined && creds[ck] !== null && String(creds[ck]) !== '') {
                        formData.set(ck, String(creds[ck]));
                    }
                });

                return fetch(action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: formData,
                }).then(function (response) {
                    return response.json().catch(function () { return null; }).then(function (raw) {
                        return { status: response.status, raw: raw };
                    });
                }).then(function (r) {
                    const raw = r.raw;
                    const payload = isPlainObject(raw)
                        ? (isPlainObject(raw.data) && raw.success === undefined ? raw.data : raw)
                        : null;
                    if (!payload) {
                        throw new Error('login_http_' + String(r.status));
                    }
                    if (payload.success && payload.status === 'challenge_required') {
                        return {
                            success: true,
                            status: 'challenge_required',
                            challengeRequired: true,
                            isLogin: false,
                            redirect: payload.redirect || '',
                            raw: raw,
                        };
                    }
                    if (!payload.success || (payload.status && payload.status !== 'authenticated' && payload.status !== 'success')) {
                        if (!payload.success) {
                            const err = new Error(String(payload.message || payload.msg || 'login_failed'));
                            err.response = payload;
                            throw err;
                        }
                    }
                    const user = isPlainObject(payload.user) ? payload.user : { username: username, email: creds.email || (username.indexOf('@') > 0 ? username : '') };
                    writeSessionCache(true, user);
                    applyCustomerProfileUpdate(user);
                    const detail = { isLogin: true, user: user, redirect: payload.redirect || '' };
                    dispatchEvent('weline:account:frontend:login', { user: user });
                    dispatchEvent('weline:customer:change', detail);

                    if (typeof creds.redirect === 'string' && creds.redirect !== '') {
                        window.location.assign(creds.redirect);
                    } else if (creds.redirect === true && payload.redirect) {
                        window.location.assign(payload.redirect);
                    }
                    return {
                        success: true,
                        isLogin: true,
                        user: user,
                        redirect: payload.redirect || '',
                        message: payload.message || '',
                        raw: raw,
                    };
                });
            },

            /** 退出登录：BinQuery 清理服务端会话 + 清本地快照 + 广播顶栏切换。 */
            logout: function (options) {
                const opts = isPlainObject(options) ? options : {};
                return resourceCall('account', 'logout', {}, { silent: true }).catch(function (err) {
                    if (!opts.silentErrors) return { error: err };
                    return {};
                }).then(function (res) {
                    writeSessionCache(false, null);
                    try {
                        const mod = window.WelineAccountModule;
                        if (mod && typeof mod.beginAuthBoundary === 'function') mod.beginAuthBoundary('logout');
                    } catch (_e) {}
                    dispatchEvent('weline:account:frontend:logout', {});
                    const redirect = (res && res.redirect) || (res && res.data && res.data.redirect) || '';
                    const detail = { isLogin: false, user: null, redirect: redirect };
                    dispatchEvent('weline:customer:change', detail);
                    if (typeof opts.redirect === 'string' && opts.redirect !== '') {
                        window.location.assign(opts.redirect);
                    }
                    return { success: true, isLogin: false, redirect: redirect, raw: res || null };
                });
            },

            updateProfile: function (data, options) {
                const params = pickParams(data, ['username', 'avatar']);
                return resourceCall('account', 'updateProfile', params, options).then(function (res) {
                    const flat = ensureSuccess(res, 'updateProfile failed');
                    const user = isPlainObject(flat.user) ? flat.user : (isPlainObject(flat.data && flat.data.user) ? flat.data.user : params);
                    applyCustomerProfileUpdate(user);
                    dispatchEvent('weline:account:frontend:profile', { user: user });
                    dispatchEvent('weline:customer:change', { isLogin: true, user: customerFacade.getUser() || user });
                    return flat;
                });
            },

            updatePassword: function (data, options) {
                const params = pickParams(data, ['old_password', 'new_password', 'confirm_password']);
                return resourceCall('account', 'updatePassword', params, options).then(function (res) {
                    return ensureSuccess(res, 'updatePassword failed');
                });
            },

            menuSignals: function () {
                return resourceCall('account', 'menuSignals', {}, { silent: true }).then(function (res) {
                    return ensureSuccess(res, 'menuSignals failed');
                });
            },

            getSidebarSection: function (section, extraParams) {
                const params = Object.assign({ section: String(section || '') }, isPlainObject(extraParams) ? extraParams : {});
                return resourceCall('account', 'getSidebarSection', params, { silent: true }).then(function (res) {
                    return ensureSuccess(res, 'getSidebarSection failed');
                });
            },

            /** 逃生舱：直接调用任意 account BinQuery 操作（不抛业务错由调用方 self 处理）。 */
            call: function (operation, params, options) {
                return resourceCall('account', operation, params, options);
            },

            ready: function () {
                if (window.WelineAccountModule && typeof window.Weline.load === 'function') {
                    return window.Weline.load('account').then(function () { return customerFacade; }, function () { return customerFacade; });
                }
                return Promise.resolve(customerFacade);
            },

            onChange: function (listener) {
                if (typeof listener !== 'function') return function () {};
                const handler = function (event) { listener(event && event.detail ? event.detail : {}); };
                window.addEventListener('weline:customer:change', handler);
                return function () { window.removeEventListener('weline:customer:change', handler); };
            },
        };

        // 现有 account-session.js 广播 → 统一 customer:change 事件（桥接旧代码触发的登录/登出）
        ['weline:account:frontend:login', 'weline:account:frontend:logout', 'weline:account:frontend:profile'].forEach(function (name) {
            window.addEventListener(name, function (ev) {
                const user = ev && ev.detail && isPlainObject(ev.detail.user) ? ev.detail.user : customerFacade.getUser();
                dispatchEvent('weline:customer:change', {
                    isLogin: !!(user && name !== 'weline:account:frontend:logout'),
                    user: name === 'weline:account:frontend:logout' ? null : user,
                    sourceEvent: name,
                });
            });
        });

        // ==================== Weline.checkout ====================
        const checkoutFacade = {
            version: '1.0.0',

            /** 获取或签发对齐后的匿名购物车 guest_token（并发去重）。 */
            ensureGuestToken: ensureGuestToken,
            getGuestToken: readLocalGuestToken,

            /** 获取底层 BinQuery resource 代理（逃生舱）。 */
            api: apiResource,

            /**
             * 读取结算数据（自动带 guest_token、cart_type、selling_mode、已存 quote_token 或指定 quote_token）。
             * 返回合并展开后的数据对象（items / cart / shipping_methods / payment_methods / identity / quote_token ...）。
             */
            getData: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                return ensureGuestToken().then(function (guestToken) {
                    const modeDefaults = sellingModeDefaults();
                    const base = {
                        shipping_address: isPlainObject(src.shipping_address) ? src.shipping_address : {},
                        guest_token: guestToken,
                        quote_token: src.quote_token !== undefined ? src.quote_token : readStoredQuoteToken(),
                        cart_type: src.cart_type || src.selling_mode || modeDefaults.cart_type,
                        selling_mode: src.selling_mode || src.cart_type || modeDefaults.selling_mode,
                    };
                    const clean = Object.assign(base, pickParams(src, ['coupon_code', 'payment_method', 'shipping_method', 'continue_pay', 'payment_mode']));
                    if (!clean.guest_token) delete clean.guest_token;
                    if (!clean.quote_token) delete clean.quote_token;
                    if (clean.continue_pay !== undefined) {
                        clean.continue_pay = clean.continue_pay === true || clean.continue_pay === 'true';
                    }
                    return resourceCall('checkout', 'getData', clean, Object.assign({ requestTimeoutMs: 90000, timeoutMs: 90000 }, isPlainObject(options) ? options : {}));
                }).then(function (res) {
                    return ensureSuccess(res, 'checkout.getData failed');
                });
            },

            /** 读取当前购物车完整载荷（cart.getCart）。 */
            getCart: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                return ensureGuestToken().then(function (guestToken) {
                    const clean = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_SCOPE_PARAMS.concat(['coupon_code'])));
                    clean.guest_token = guestToken;
                    return resourceCall('cart', 'getCart', clean, options);
                }).then(function (res) {
                    return ensureSuccess(res, 'cart.getCart failed');
                });
            },

            /** 读取购物车摘要（cart.summary）。 */
            summary: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                return ensureGuestToken().then(function (guestToken) {
                    const clean = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_SCOPE_PARAMS.concat(['coupon_code'])));
                    clean.guest_token = guestToken;
                    return resourceCall('cart', 'summary', clean, options);
                }).then(function (res) {
                    return ensureSuccess(res, 'cart.summary failed');
                });
            },

            /** 读取购物车件数。 */
            count: function (params) {
                const src = isPlainObject(params) ? params : {};
                return ensureGuestToken().then(function (guestToken) {
                    const clean = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_SCOPE_PARAMS));
                    clean.guest_token = guestToken;
                    return resourceCall('cart', 'count', clean, { silent: true });
                }).then(function (res) {
                    return ensureSuccess(res, 'cart.count failed');
                });
            },

            /**
             * 加购（cart.add）。支持：
             *   { offerUuid | global_offer_uuid | globalOfferUuid, productId | legacy_product_id, qty, selection, provider_code, ... }
             */
            addItem: function (item, options) {
                const src = isPlainObject(item) ? item : {};
                const offerUuid = src.global_offer_uuid || src.offerUuid || src.offer_uuid || '';
                const productId = Number(src.legacy_product_id || src.product_id || src.productId || 0) || 0;
                return ensureGuestToken().then(function (guestToken) {
                    const params = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_SCOPE_PARAMS));
                    params.qty = Math.max(1, Math.min(999, Math.floor(Number(src.qty || 1) || 1)));
                    params.provider_code = src.provider_code || 'product';
                    params.guest_token = guestToken;
                    if (offerUuid) params.global_offer_uuid = String(offerUuid);
                    if (productId > 0) params.legacy_product_id = productId;
                    if (src.selection !== undefined) params.selection = src.selection;
                    if (src.selection_hash !== undefined) params.selection_hash = src.selection_hash;
                    return resourceCall('cart', 'add', params, options);
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'cart.add failed');
                    notifyCartChanged({ action: 'add', result: flat });
                    return flat;
                });
            },
            add: function (item, options) { return checkoutFacade.addItem(item, options); },

            /** 修改购物车行数量（itemId 或含 item_id/id 的对象，qty 为正整数）。 */
            updateItem: function (itemIdOrObj, qty, options) {
                const src = isPlainObject(itemIdOrObj)
                    ? Object.assign({}, itemIdOrObj)
                    : { item_id: String(itemIdOrObj || '') };
                if (qty !== undefined && qty !== null) src.qty = qty;
                src.item_id = String(src.item_id || src.id || '');
                return ensureGuestToken().then(function (guestToken) {
                    const params = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_MUTATION_PARAMS));
                    params.item_id = src.item_id;
                    params.qty = Math.max(1, Math.min(999, Math.floor(Number(src.qty || 1) || 1)));
                    params.guest_token = guestToken;
                    return resourceCall('cart', 'update', params, options);
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'cart.update failed');
                    notifyCartChanged({ action: 'update', item_id: paramsItemId(flat, src), result: flat });
                    return flat;
                });
            },

            /** 移除购物车行（itemId 或含 item_id/id 的对象）。 */
            removeItem: function (itemIdOrObj, options) {
                const src = isPlainObject(itemIdOrObj)
                    ? Object.assign({}, itemIdOrObj)
                    : { item_id: String(itemIdOrObj || '') };
                src.item_id = String(src.item_id || src.id || '');
                return ensureGuestToken().then(function (guestToken) {
                    const params = Object.assign({}, sellingModeDefaults(), pickParams(src, CART_MUTATION_PARAMS));
                    params.item_id = src.item_id;
                    params.guest_token = guestToken;
                    return resourceCall('cart', 'remove', params, options);
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'cart.remove failed');
                    notifyCartChanged({ action: 'remove', item_id: src.item_id, result: flat });
                    return flat;
                });
            },

            /** 清空当前购物车（cart.clear）。 */
            clearCart: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                return resourceCall('cart', 'clear', pickParams(src, CART_SCOPE_PARAMS), options).then(function (res) {
                    const flat = ensureSuccess(res, 'cart.clear failed');
                    notifyCartChanged({ action: 'clear', result: flat });
                    return flat;
                });
            },

            /** 地址选择/保存（BinQuery checkout.selectDeliveryAddress / saveDeliveryAddress）。 */
            selectDeliveryAddress: function (params, options) {
                const clean = pickParams(params, ['id', 'address_purpose', 'purpose']);
                return resourceCall('checkout', 'selectDeliveryAddress', clean, options).then(function (res) {
                    return ensureSuccess(res, 'selectDeliveryAddress failed');
                });
            },
            saveDeliveryAddress: function (params, options) {
                const clean = pickParams(params, [
                    'address', 'purpose_source', 'also_use_receiving', 'also_use_checkout',
                    'captcha_provider', 'captcha_token', 'captcha_response', 'captcha_action',
                ]);
                return resourceCall('checkout', 'saveDeliveryAddress', clean, options).then(function (res) {
                    return ensureSuccess(res, 'saveDeliveryAddress failed');
                });
            },

            /**
             * 冻结报价（Checkout V2 freezeQuote）：自动填 guest_token、已存 quote_token、cart_type，并持久化新 quote_token。
             */
            freezeQuote: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                return ensureGuestToken().then(function (guestToken) {
                    const modeDefaults = sellingModeDefaults();
                    const clean = pickParams(src, [
                        'address', 'billing_address', 'billing_same_as_shipping', 'service_code',
                        'payment_method', 'client_hints', 'checkout_entry', 'tax_identity', 'buyer_tax_identity',
                    ]);
                    clean.guest_token = guestToken;
                    clean.quote_token = src.quote_token !== undefined ? src.quote_token : readStoredQuoteToken();
                    if (!clean.quote_token) delete clean.quote_token;
                    clean.cart_type = src.cart_type || src.selling_mode || modeDefaults.cart_type;
                    clean.selling_mode = src.selling_mode || src.cart_type || modeDefaults.selling_mode;
                    return resourceCall('checkout', 'freezeQuote', clean, Object.assign({ requestTimeoutMs: 90000, timeoutMs: 90000 }, isPlainObject(options) ? options : {}));
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'checkout.freezeQuote failed');
                    const qt = String(flat.quote_token || (flat.quote && flat.quote.quote_token) || '').trim();
                    if (qt) persistQuoteToken(qt);
                    dispatchEvent('weline:checkout:change', { type: 'quote', quote_token: qt, result: flat });
                    return flat;
                });
            },

            /** 提交已冻结报价（Checkout V2 submitV2）：自动补 quote_token、guest_token 与幂等键。 */
            submitV2: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                const clean = pickParams(src, [
                    'quote_token', 'payment_method', 'idempotency_key', 'country_code',
                    'expected_config_version', 'expected_tax_rule_set_hash', 'client_hints',
                    'express_checkout', 'client_action', 'locale', 'b2b_credit_apply_minor', 'points_discount_apply_minor',
                ]);
                clean.quote_token = clean.quote_token || readStoredQuoteToken();
                if (!clean.idempotency_key) {
                    try {
                        clean.idempotency_key = window.crypto.randomUUID();
                    } catch (_e) {
                        clean.idempotency_key = 'ck_' + Date.now().toString(36) + Math.random().toString(36).slice(2);
                    }
                }
                return ensureGuestToken().then(function (guestToken) {
                    clean.guest_token = guestToken;
                    return resourceCall('checkout', 'submitV2', clean, Object.assign({ requestTimeoutMs: 90000, timeoutMs: 90000 }, isPlainObject(options) ? options : {}));
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'checkout.submitV2 failed');
                    dispatchEvent('weline:checkout:change', { type: 'order', result: flat });
                    return flat;
                });
            },

            /** 兼容经典下单接口（placeOrder / createOrder 别名）。 */
            placeOrder: function (params, options) {
                const src = isPlainObject(params) ? params : {};
                const clean = pickParams(src, ['shipping_address', 'shipping_method', 'payment_method', 'guest_email', 'checkout_mode']);
                if (!clean.guest_email && src.email) clean.guest_email = String(src.email);
                return ensureGuestToken().then(function (guestToken) {
                    clean.guest_token = guestToken;
                    return resourceCall('checkout', 'placeOrder', clean, options);
                }).then(function (res) {
                    const flat = ensureSuccess(res, 'checkout.placeOrder failed');
                    notifyCartChanged({ action: 'order', result: flat });
                    return flat;
                });
            },
            createOrder: function (params, options) { return checkoutFacade.placeOrder(params, options); },

            /** 逃生舱：调用任意 checkout BinQuery 操作（不自动改参数）。 */
            call: function (operation, params, options) {
                return resourceCall('checkout', operation, params, options);
            },

            onChange: function (listener) {
                if (typeof listener !== 'function') return function () {};
                const handler = function (event) { listener(event && event.detail ? event.detail : {}); };
                window.addEventListener('weline:checkout:change', handler);
                return function () { window.removeEventListener('weline:checkout:change', handler); };
            },
        };

        function paramsItemId(flat, src) {
            return src.item_id || (flat && flat.item_id) || '';
        }

        Weline.customer = customerFacade;
        Weline.checkout = checkoutFacade;
        window.Weline.customer = customerFacade;
        window.Weline.checkout = checkoutFacade;
    })();
    Weline.__bootQueue = __bootQueue;
    Weline.whenDomReady = whenDomReady;
    Weline.whenHtmlDocumentLoaded = whenHtmlDocumentLoaded;
    Weline.shouldDeferAttributeModule = shouldDeferAttributeModule;
    Weline.observeMutationsCoalesced = observeMutationsCoalesced;
    Weline.readStorefrontGenerationCookie = readStorefrontGenerationCookie;
    Weline.syncStorefrontGenerationCookieToPage = syncStorefrontGenerationCookieToPage;
    Weline.promptStorefrontGenerationRefresh = promptStorefrontGenerationRefresh;
    Weline.navigateToRequestedPageGeneration = navigateToRequestedPageGeneration;
    Weline.checkStorefrontGenerationIdentity = checkStorefrontGenerationIdentity;
    Weline.dom = Object.assign({}, Weline.dom || {}, {
        /**
         * 架构入口：document/body/html 级 Mutation 观察必须走此 API（共享总线）。
         * 元素级默认私有通道；share:false 可强制私有。
         */
        observe: observeDomMutations,
        observeMutations: observeDomMutations,
    });

    /**
     * 回放启动桩队列。API 已被真实实现取代后调用，语义与直接调用一致。
     * 若某 API 仍是桩（真实实现缺失），跳过而非二次入队，避免队列自增。
     */
    function drainBootQueue() {
        const pending = Weline.__bootQueue;
        if (!Array.isArray(pending) || pending.length === 0) {
            Weline.__bootQueueDrained = true;
            return;
        }
        const batch = pending.splice(0, pending.length);
        Weline.__bootQueueDrained = true;
        batch.forEach((item) => {
            try {
                const parts = String((item && item.api) || '').split('.');
                let host = Weline;
                for (let i = 0; i < parts.length - 1 && host; i += 1) {
                    host = host[parts[i]];
                }
                const fn = host ? host[parts[parts.length - 1]] : null;
                if (typeof fn !== 'function' || fn.__welineBootStub) {
                    if (item && item.resolve) {
                        item.resolve(undefined);
                    }
                    return;
                }
                const result = fn.apply(host, (item && item.args) || []);
                if (item && item.resolve) {
                    Promise.resolve(result).then(item.resolve, item.resolve);
                }
            } catch (error) {
                if (item && item.reject) {
                    item.reject(error);
                }
            }
        });
    }
    drainBootQueue();

    // 将翻译函数也挂载到 Weline 对象上，方便后续更新
    Weline.__ = __;

    /**
     * Dom 微核按需探测：仅当出现动态标记属性时 load('dom')。
     * 标记：data-weline-when / data-weline-on；显式 data-weline-load="dom" 仍走属性加载通道。
     * 探测层只负责加载，不实现 Observer 业务逻辑。
     */
    (function autoLoadDomCore() {
        const MARKER_SELECTOR = '[data-weline-when],[data-weline-on]';
        let ensurePromise = null;
        let discoveryObserver = null;
        let discoveryHandle = null;

        function elementDeclaresDomLoad(el) {
            if (!el || el.nodeType !== 1 || typeof el.getAttribute !== 'function') {
                return false;
            }
            const raw = el.getAttribute('data-weline-load') || '';
            return /(^|,)\s*dom\s*(,|$)/i.test(raw);
        }

        function subtreeNeedsDom(root) {
            if (!root) {
                return false;
            }
            if (root.nodeType === 1) {
                if (root.matches && root.matches(MARKER_SELECTOR)) {
                    return true;
                }
                if (elementDeclaresDomLoad(root)) {
                    return true;
                }
            }
            if (typeof root.querySelector === 'function' && root.querySelector(MARKER_SELECTOR)) {
                return true;
            }
            if (typeof root.querySelectorAll === 'function') {
                const loads = root.querySelectorAll('[data-weline-load]');
                for (let i = 0; i < loads.length; i++) {
                    if (elementDeclaresDomLoad(loads[i])) {
                        return true;
                    }
                }
            }
            return false;
        }

        function stopDiscovery() {
            if (discoveryHandle && typeof discoveryHandle.disconnect === 'function') {
                discoveryHandle.disconnect();
                discoveryHandle = null;
            }
            discoveryObserver = null;
        }

        function ensureDom() {
            if (window.Weline && window.Weline.Dom && window.Weline.Dom.__full) {
                stopDiscovery();
                return Promise.resolve(window.Weline.Dom);
            }
            if (ensurePromise) {
                return ensurePromise;
            }
            ensurePromise = Promise.resolve()
                .then(() => (Weline.load ? Weline.load('dom') : moduleLoader.loadModule('dom')))
                .then((mod) => {
                    stopDiscovery();
                    return mod;
                })
                .catch((error) => {
                    ensurePromise = null;
                    console.warn(`[Weline] ${__('按需加载 Dom 微核失败')}:`, error && error.message ? error.message : error);
                    return null;
                });
            return ensurePromise;
        }

        document.addEventListener('weline:dom:ready', () => {
            stopDiscovery();
        }, { once: true });

        function scan(root) {
            if (subtreeNeedsDom(root || document)) {
                ensureDom();
                return true;
            }
            return false;
        }

        function startMarkerDiscovery() {
            if (typeof MutationObserver !== 'function') {
                return;
            }
            const observeOptions = {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['data-weline-when', 'data-weline-on', 'data-weline-load'],
            };
            const rootEl = document.documentElement || document.body;
            if (!rootEl) {
                return;
            }
            // Dense widget childList: disconnect + trailing idle (not double-rAF reobserve).
            discoveryHandle = observeDomMutations({
                target: rootEl,
                options: observeOptions,
                idleTimeoutMs: 100,
                label: 'startMarkerDiscovery',
                onFlush() {
                    if (ensurePromise || (window.Weline && window.Weline.Dom && window.Weline.Dom.__full)) {
                        stopDiscovery();
                        return;
                    }
                    scan(document);
                },
            });
            discoveryObserver = discoveryHandle.observer;
        }

        const boot = () => {
            if (window.Weline && window.Weline.Dom && window.Weline.Dom.__full) {
                return;
            }
            if (scan(document)) {
                return;
            }
            startMarkerDiscovery();
        };

        whenDomReady(boot);
    })();

    /**
     * 部件/布局 data-weline-load / data-weline-declare（主题前端 JS 模块硬约束）
     */
    (function autoLoadDataAttributes() {
        const isDev = runtimeConfig.debug ||
            (typeof DEV !== 'undefined' && DEV) ||
            window.location.hostname === 'localhost' ||
            window.location.hostname === '127.0.0.1' ||
            window.location.search.includes('debug=1');

        function splitModules(raw) {
            return String(raw || '')
                .split(',')
                .map((name) => name.trim())
                .filter((name) => name);
        }

        function loadModuleNames(names) {
            const unique = [];
            const seen = new Set();
            names.forEach((name) => {
                if (!name || seen.has(name) || moduleLoader.shouldSkipAttributeLoad(name)) {
                    return;
                }
                seen.add(name);
                unique.push(name);
            });
            return Promise.all(unique.map((name) => Weline.load(name).catch((error) => {
                if (isDev) {
                    console.warn('[Weline] attribute module failed:', name, error && error.message);
                }
                return null;
            })));
        }

        /**
         * data-w-component islands (menu / dialog / choice-filter / …) are mounted by
         * the Weline UI runtime. The shell is heavy, so it must not go back to eager or
         * idle loading: schedule it on first user intent, with the same bounded fallback
         * as interaction-deferred modules so controls still work for passive visitors.
         */
        let welineUiIntentScheduled = false;
        function scheduleWelineUiRuntimeForComponents() {
            if (welineUiIntentScheduled) {
                return;
            }
            const uiReady = window.Weline && window.Weline.UI
                && window.Weline.UI.__runtimeId === 'weline-ui-2';
            if (uiReady || !document.querySelector('[data-w-component]')) {
                return;
            }
            welineUiIntentScheduled = true;
            // phase: idle → loading → done. The click that schedules the runtime
            // finishes before components mount, so the activating click would be
            // lost; capture-phase click interception records the target inside a
            // [data-w-component] island and replays it once components report ready.
            let phase = 'idle';
            let pendingComponentActivation = null;
            const replayPendingComponentActivation = () => {
                const activation = pendingComponentActivation;
                pendingComponentActivation = null;
                phase = 'done';
                window.removeEventListener('click', onComponentActivationClick, { capture: true });
                if (!(activation instanceof Element) || !activation.isConnected) {
                    return;
                }
                const island = activation.closest('[data-w-component]');
                if (!island) {
                    return;
                }
                const ui = window.Weline && window.Weline.UI;
                const dispatch = () => {
                    if (activation.isConnected) {
                        activation.dispatchEvent(new MouseEvent('click', {
                            bubbles: true,
                            cancelable: true,
                            view: window,
                        }));
                    }
                };
                if (!ui || typeof ui.whenReady !== 'function') {
                    dispatch();
                    return;
                }
                const names = String(island.getAttribute('data-w-component') || '')
                    .split(/\s+/)
                    .filter(Boolean);
                const ready = names.length
                    ? Promise.allSettled(names.map((name) => ui.whenReady(island, name, 8000)))
                    : Promise.resolve();
                ready.then(dispatch, dispatch);
            };
            const events = ['pointerdown', 'touchstart', 'keydown', 'focusin'];
            const start = () => {
                if (phase !== 'idle') {
                    return;
                }
                phase = 'loading';
                events.forEach((name) => window.removeEventListener(name, onIntent, { capture: true }));
                loadModuleNames(['welineUi']).then(replayPendingComponentActivation, replayPendingComponentActivation);
            };
            const onIntent = () => start();
            const onComponentActivationClick = (event) => {
                if (phase === 'done') {
                    return;
                }
                const target = event.target;
                if (!(target instanceof Element)) {
                    return;
                }
                if (!target.closest('[data-w-component]')) {
                    // A later click outside any island supersedes a pending activation.
                    pendingComponentActivation = null;
                    return;
                }
                pendingComponentActivation = target;
                start();
            };
            events.forEach((name) => {
                window.addEventListener(name, onIntent, { capture: true, passive: true });
            });
            window.addEventListener('click', onComponentActivationClick, { capture: true, passive: true });
            const configured = Number(
                runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.interactionTimeoutMs
            );
            const timeoutMs = Number.isFinite(configured) && configured >= 0 ? configured : 30000;
            window.setTimeout(start, timeoutMs);
        }

        function process() {
            const declareNames = new Set();
            const immediateNames = [];
            /** Modules that opt into idle (data-weline-load-when=idle) instead of viewport. */
            const idleDeferredNames = [];
            const skippedNames = new Set();
            /** @type {Array<{el: Element, modules: string[]}>} */
            const elementLoads = [];
            /** @type {Array<{el: Element, modules: string[]}>} */
            const visibleDeferredLoads = [];
            /**
             * Non-critical chrome (float widgets) opts into interaction: load on the
             * first user intent, or after a bounded fallback so the control still works
             * for visitors who never touch the page before that. Themes opt in by putting
             * data-weline-load-when="interaction" on the container (e.g. the float layer).
             * @type {Array<{el: Element, modules: string[]}>}
             */
            const interactionDeferredLoads = [];

            document.querySelectorAll('[data-weline-declare]').forEach((el) => {
                const modules = splitModules(el.getAttribute('data-weline-declare'));
                modules.forEach((name) => declareNames.add(name));
                if (modules.length === 0) {
                    return;
                }
                // declare 默认延后加载（modulesLoad.loadDeclaredDeferred）
                Weline.declare(modules, false);
            });

            document.querySelectorAll('[data-weline-load]').forEach((el) => {
                const modules = splitModules(el.getAttribute('data-weline-load'));
                if (modules.length === 0) {
                    return;
                }
                // Load policy can be declared on the host itself or inherited from a
                // container (the theme's float layer). A container-level interaction
                // policy also wins over a host's generic "idle": the whole chrome block
                // is non-critical, and loading one of its modules early re-creates the
                // long tail this policy exists to remove.
                const inheritedPolicyHost = el.parentElement && el.parentElement.closest
                    ? el.parentElement.closest('[data-weline-load-when]')
                    : null;
                const inheritedWhen = inheritedPolicyHost
                    ? String(inheritedPolicyHost.getAttribute('data-weline-load-when') || '').toLowerCase()
                    : '';
                let when = inheritedWhen === 'interaction'
                    ? 'interaction'
                    : String(el.getAttribute('data-weline-load-when') || 'visible').toLowerCase();
                // Hidden hosts never intersect → visible IO never fires (headerSearch loader).
                // Force idle when host is hidden / explicit search loader, even if when-attr was stripped.
                if (when !== 'idle' && when !== 'interaction'
                    && (el.hasAttribute('hidden')
                        || el.getAttribute('aria-hidden') === 'true'
                        || el.hasAttribute('data-w-header-search-loader'))
                ) {
                    when = 'idle';
                }
                const requested = [];
                const deferredForEl = [];
                modules.forEach((name) => {
                    if (moduleLoader.shouldSkipAttributeLoad(name)) {
                        skippedNames.add(name);
                        return;
                    }
                    requested.push(name);
                    if (shouldDeferAttributeModule(name)) {
                        deferredForEl.push(name);
                        return;
                    }
                    immediateNames.push(name);
                });
                if (requested.length) {
                    elementLoads.push({ el: el, modules: requested });
                }
                if (deferredForEl.length === 0) {
                    return;
                }
                // idle = legacy requestIdleCallback (still storms Finish within ~2s).
                // visible (default) = IntersectionObserver near host element — no scroll, no fetch.
                if (when === 'interaction') {
                    interactionDeferredLoads.push({ el: el, modules: deferredForEl });
                    return;
                }
                if (when === 'idle') {
                    deferredForEl.forEach((name) => idleDeferredNames.push(name));
                    return;
                }
                visibleDeferredLoads.push({ el: el, modules: deferredForEl });
            });

            scheduleWelineUiRuntimeForComponents();

            const notifyElements = (loadedNames) => {
                const loaded = new Set(loadedNames);
                elementLoads.forEach((entry) => {
                    if (!entry.modules.some((name) => loaded.has(name))) {
                        return;
                    }
                    entry.el.dispatchEvent(new CustomEvent('weline-modules-loaded', {
                        detail: { modules: entry.modules, element: entry.el },
                    }));
                });
            };

            const runIdleDeferred = () => {
                const deferredUnique = Array.from(new Set(idleDeferredNames));
                if (deferredUnique.length === 0) {
                    return;
                }
                loadModuleNames(deferredUnique).then(() => {
                    notifyElements(deferredUnique);
                    if (!isDev) {
                        return;
                    }
                    console.log(
                        `%c[Weline] ${__('延迟部件模块加载完成')}`,
                        'color: #2196F3; font-weight: bold; font-size: 12px;',
                        `\n${__('模块')}: ${deferredUnique.join(', ')}`
                    );
                });
            };

            const scheduleVisibleDeferred = () => {
                if (visibleDeferredLoads.length === 0) {
                    return;
                }
                const fallbackIdleAll = () => {
                    const all = [];
                    visibleDeferredLoads.forEach((entry) => {
                        entry.modules.forEach((name) => all.push(name));
                    });
                    const unique = Array.from(new Set(all));
                    loadModuleNames(unique).then(() => notifyElements(unique));
                };
                if (typeof IntersectionObserver !== 'function') {
                    fallbackIdleAll();
                    return;
                }
                const rootMargin = String(
                    (runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.visibleRootMargin) || '300px 0px'
                );
                visibleDeferredLoads.forEach((entry) => {
                    if (!entry.el || entry.el.nodeType !== 1) {
                        return;
                    }
                    let done = false;
                    const run = () => {
                        if (done) {
                            return;
                        }
                        done = true;
                        const unique = Array.from(new Set(entry.modules));
                        loadModuleNames(unique).then(() => {
                            notifyElements(unique);
                            if (!isDev || unique.length === 0) {
                                return;
                            }
                            console.log(
                                `%c[Weline] ${__('近屏部件模块加载')}`,
                                'color: #2196F3; font-weight: bold; font-size: 12px;',
                                `\n${__('模块')}: ${unique.join(', ')}`
                            );
                        });
                    };
                    const io = new IntersectionObserver((entries) => {
                        for (let i = 0; i < entries.length; i += 1) {
                            if (!entries[i].isIntersecting) {
                                continue;
                            }
                            io.disconnect();
                            run();
                            break;
                        }
                    }, { root: null, rootMargin: rootMargin, threshold: 0 });
                    io.observe(entry.el);
                });
            };

            const runInteractionEntries = (entries) => {
                if (entries.length === 0) {
                    return;
                }
                const all = [];
                entries.forEach((entry) => {
                    entry.modules.forEach((name) => all.push(name));
                });
                const unique = Array.from(new Set(all));
                loadModuleNames(unique).then(() => notifyElements(unique));
            };

            const runInteractionDeferred = () => {
                if (interactionDeferredLoads.length === 0) {
                    return;
                }
                runInteractionEntries(interactionDeferredLoads.splice(0, interactionDeferredLoads.length));
            };

            const scheduleInteractionDeferred = () => {
                if (interactionDeferredLoads.length === 0) {
                    return;
                }
                const configured = Number(
                    runtimeConfig.modulesLoad && runtimeConfig.modulesLoad.interactionTimeoutMs
                );
                const defaultMs = Number.isFinite(configured) && configured >= 0 ? configured : 30000;
                // 每个宿主可声明自己的兜底时间：头部账户这类 SSR 已有可用态的增强模块
                // 不该在首屏末尾改 UI（会把 SI 拖到它改完的那一刻）。
                const groups = new Map();
                interactionDeferredLoads.forEach((entry) => {
                    const raw = Number(entry.el.getAttribute('data-weline-load-timeout'));
                    const timeoutMs = Number.isFinite(raw) && raw >= 0 ? raw : defaultMs;
                    if (!groups.has(timeoutMs)) {
                        groups.set(timeoutMs, []);
                    }
                    groups.get(timeoutMs).push(entry);
                });
                let fired = false;
                let remaining = groups.size;
                const events = ['pointerdown', 'touchstart', 'keydown', 'focusin'];
                const cleanup = () => {
                    events.forEach((name) => window.removeEventListener(name, onIntent, { capture: true }));
                };
                const onIntent = () => {
                    if (fired) {
                        return;
                    }
                    fired = true;
                    cleanup();
                    runInteractionDeferred();
                };
                events.forEach((name) => {
                    window.addEventListener(name, onIntent, { capture: true, passive: true });
                });
                groups.forEach((entries, timeoutMs) => {
                    window.setTimeout(() => {
                        if (fired) {
                            return;
                        }
                        const pending = new Set(entries);
                        for (let i = interactionDeferredLoads.length - 1; i >= 0; i -= 1) {
                            if (pending.has(interactionDeferredLoads[i])) {
                                interactionDeferredLoads.splice(i, 1);
                            }
                        }
                        runInteractionEntries(entries);
                        remaining -= 1;
                        if (remaining <= 0) {
                            fired = true;
                            cleanup();
                        }
                    }, timeoutMs);
                });
            };

            const immediateUnique = Array.from(new Set(immediateNames));
            const scheduleDeferred = () => {
                scheduleVisibleDeferred();
                scheduleInteractionDeferred();
                if (idleDeferredNames.length === 0) {
                    return;
                }
                if (typeof window.requestIdleCallback === 'function') {
                    window.requestIdleCallback(runIdleDeferred, { timeout: modulesLoadIdleTimeoutMs() });
                    return;
                }
                window.setTimeout(runIdleDeferred, 0);
            };

            if (immediateUnique.length === 0) {
                scheduleDeferred();
            } else {
                loadModuleNames(immediateUnique).then(() => {
                    notifyElements(immediateUnique);
                }).finally(scheduleDeferred);
            }

            if (isDev) {
                const loadList = immediateUnique;
                const visibleList = Array.from(new Set(
                    visibleDeferredLoads.reduce((acc, entry) => acc.concat(entry.modules), [])
                ));
                const deferredList = Array.from(new Set(idleDeferredNames));
                const declareList = Array.from(declareNames);
                const skippedList = Array.from(skippedNames);
                if (loadList.length || visibleList.length || deferredList.length || declareList.length || skippedList.length) {
                    console.log(
                        `%c[Weline] ${__('部件属性模块加载')}`,
                        'color: #4CAF50; font-weight: bold; font-size: 12px;',
                        '\n',
                        `${__('页面')}: ${window.location.pathname}`,
                        loadList.length ? `\n${__('立即加载')}: ${loadList.join(', ')}` : '',
                        visibleList.length ? `\n${__('近屏延迟')}: ${visibleList.join(', ')}` : '',
                        deferredList.length ? `\n${__('空闲延迟')}: ${deferredList.join(', ')}` : '',
                        skippedList.length ? `\n${__('已跳过（已加载/加载中）')}: ${skippedList.join(', ')}` : '',
                        declareList.length ? `\n${__('声明延后')}: ${declareList.join(', ')}` : '',
                        `\n${__('时间')}: ${new Date().toLocaleTimeString()}`
                    );
                } else {
                    console.log(
                        `%c[Weline] ${__('本页 DOM 无 data-weline-load / data-weline-declare')}`,
                        'color: #9E9E9E; font-size: 11px;',
                        `\n${__('页面')}: ${window.location.pathname}`
                    );
                }
            }
        }

        const run = () => {
            moduleLoader.ensureModulesConfig().then(process);
        };

        // data-weline-load 在 DOMContentLoaded 后扫描（默认延后插 script）
        whenDomReady(run);
    })();

    /**
     * 声明加载：<theme:js load> 输出 data-weline-theme-js 标记，
     * DOM ready 后按 data-order 顺序插入真实脚本（不占 head、不阻塞解析）。
     */
    (function autoLoadDeclaredThemeJs() {
        const run = () => {
            const nodes = Array.from(document.querySelectorAll('script[data-weline-theme-js]'));
            if (nodes.length === 0) {
                return;
            }
            nodes.sort((a, b) => (parseInt(a.getAttribute('data-order') || '0', 10) || 0)
                - (parseInt(b.getAttribute('data-order') || '0', 10) || 0));
            nodes.forEach((node) => {
                const url = String(node.getAttribute('data-weline-theme-js') || '').trim();
                node.removeAttribute('data-weline-theme-js');
                if (url === '') {
                    return;
                }
                const script = document.createElement('script');
                script.src = url;
                script.async = false;
                const nonce = node.getAttribute('nonce');
                if (nonce) {
                    script.setAttribute('nonce', nonce);
                }
                (node.parentNode || document.head).appendChild(script);
            });
        };
        const schedule = () => {
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(run, { timeout: 2000 });
            } else {
                window.setTimeout(run, 400);
            }
        };
        // Declared widget scripts (drawers, app download, marketing widgets) are not needed
        // for first paint. Loading them after load + idle keeps their network fetches off
        // LCP bandwidth contention and out of LCP critical-path dependency graphs.
        if (document.readyState !== 'complete') {
            globalThis.addEventListener('load', schedule, { once: true });
        } else {
            schedule();
        }
    })();

    /**
     * Prefetch the official API module after DOM ready. Do NOT call bootstrapScope /
     * hole-punch here — Worker session demand owns when a new Scope visa is required.
     */
    (function preLoadApiModule() {
        const preload = () => {
            const warm = () => {
                Weline.preLoad('api').catch(() => {
                    /* lazy load on first QueryBin still works */
                });
            };
            // Schedule on idle after DOMContentLoaded (never blocks FCP parse/main-thread work).
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(warm, { timeout: 2500 });
            } else {
                window.setTimeout(warm, 800);
            }
        };

        whenDomReady(preload);
    })();

    // Cookie ↔ page bake stamp: prompt refresh when identity diverges.
    whenDomReady(() => {
        try {
            checkStorefrontGenerationIdentity();
        } catch (_identityError) {
            // Identity check must never break ModuleLoader boot.
        }
        // Task 4（2026-11-01）：统一锚点对齐。页面锚点 = generation_uid，
        // 与服务端窗口不符时重签；需要换桶才导航（R2），一致即写终态（R3）。
        // anchor 脚本是本文件之后的 defer：defer 执行时 readyState 已非 loading，
        // whenDomReady 会同步回调，此刻 window.WelineGenerationAnchor 还没定义。
        // 所以先试一次，拿不到就等 load 再对齐（否则整块被静默跳过、自动跟随永不生效）。
        const alignGenerationAnchor = () => {
            try {
                const anchor = window.WelineGenerationAnchor;
                if (!anchor || typeof anchor.ensureScopeAnchorAligned !== 'function') {
                    return false;
                }
                anchor.ensureScopeAnchorAligned().then((result) => {
                    if (result && result.aligned === false && result.token) {
                        anchor.navigateToPageToken(result.token);
                    }
                }).catch(() => {
                    // 对齐失败不影响页面可用性
                });
                return true;
            } catch (_anchorError) {
                // 锚点对齐必须 never break boot
                return false;
            }
        };
        if (!alignGenerationAnchor()) {
            if (document.readyState === 'complete') {
                window.setTimeout(alignGenerationAnchor, 0);
            } else {
                window.addEventListener('load', alignGenerationAnchor, { once: true });
            }
        }
    });

})(window, document);
