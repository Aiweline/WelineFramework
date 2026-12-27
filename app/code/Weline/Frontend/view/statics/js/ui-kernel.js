/**
 * Weline.ui — 框架级前端 UI 微内核（非业务，所有前台主题默认继承，自定义主题可同名覆盖）。
 *
 * 目标：
 * 1. 防死循环与重复初始化：同一元素 + 同一组件名幂等挂载（WeakMap 记录实例），监听器/观察器由
 *    AbortController 统一释放；重挂载带单帧上限保险丝。
 * 2. 异步优先、绝不阻塞首屏：when 策略支持 idle（默认）/ visible / interaction / load / eager
 *    （eager 也走 queueMicrotask 异步执行）。
 * 3. 消除强制回流：Weline.ui.batch.read / write 把一帧内的读与写分批执行，杜绝边写样式边读 rect。
 * 4. 友好异步 CSS 水合：Weline.ui.loadCss 复用已有 link、Promise 去重、media=print 非阻塞加载、
 *    onload 原子切 media=all（失败回退普通 stylesheet），自定义主题无需手写 onload 兼容代码。
 * 5. 自定义主题省心覆盖：Weline.ui.define(name, factory) 同名后定义覆盖先定义；
 *    传 { override: true } 时对已挂载宿主自动先卸载再重挂。模板声明 data-w-ui="name" 即可挂载。
 */
(function (window, document) {
    'use strict';

    var W = window.Weline = window.Weline || {};
    if (W.ui && W.ui.__isUiKernel) {
        return;
    }

    var defs = Object.create(null);
    var instances = new WeakMap(); // el -> Map<name, record>
    var mountedHosts = Object.create(null); // name -> Set<el>（轻量集合便于 override 重挂）
    var cssPromises = new Map(); // href -> Promise<link>
    var reentryBudget = { tick: 0, count: 0 };

    function scheduleIdle(fn, timeout) {
        if (typeof window.requestIdleCallback === 'function') {
            return window.requestIdleCallback(function (deadline) {
                fn();
            }, { timeout: typeof timeout === 'number' ? timeout : 2500 });
        }
        return window.setTimeout(function () { fn(); }, 32);
    }

    function scheduleFrame(fn) {
        if (typeof window.requestAnimationFrame === 'function') {
            return window.requestAnimationFrame(fn);
        }
        return window.setTimeout(fn, 16);
    }

    // 读写分批队列：一帧内先执行全部 read，再执行全部 write，避免样式/布局交错读写导致同步强制回流。
    var batchReads = [];
    var batchWrites = [];
    var batchScheduled = false;

    function flushBatch() {
        batchScheduled = false;
        var reads = batchReads.splice(0, batchReads.length);
        var writes = batchWrites.splice(0, batchWrites.length);
        for (var i = 0; i < reads.length; i++) {
            try { reads[i](); } catch (eRead) { if (window.console) console.error(eRead); }
        }
        for (var j = 0; j < writes.length; j++) {
            try { writes[j](); } catch (eWrite) { if (window.console) console.error(eWrite); }
        }
    }

    function scheduleBatchFlush() {
        if (!batchScheduled) {
            batchScheduled = true;
            scheduleFrame(flushBatch);
        }
    }

    var batch = {
        read: function (fn) {
            if (typeof fn !== 'function') return;
            batchReads.push(fn);
            scheduleBatchFlush();
        },
        write: function (fn) {
            if (typeof fn !== 'function') return;
            batchWrites.push(fn);
            scheduleBatchFlush();
        }
    };

    function loadCss(url, options) {
        var opts = options || {};
        if (!url) return Promise.reject(new Error('Weline.ui.loadCss requires a url'));
        var href;
        try {
            href = new URL(String(url), document.baseURI).href;
        } catch (e) {
            href = String(url);
        }
        if (cssPromises.has(href)) return cssPromises.get(href);

        // 复用页面已有 link（含 rel=preload 异步样式）：就绪即 resolve。
        var existing = null;
        var links = document.querySelectorAll('link[rel="stylesheet"], link[rel="preload"]');
        for (var i = 0; i < links.length; i++) {
            if (links[i].href === href) { existing = links[i]; break; }
        }

        var promise = new Promise(function (resolve, reject) {
            var link = existing || document.createElement('link');
            if (existing && existing.rel === 'stylesheet' && existing.sheet
                && (!existing.media || existing.media === 'all')) {
                resolve(existing);
                return;
            }
            if (!existing) {
                link.rel = 'stylesheet';
                link.href = href;
            }
            link.setAttribute('data-weline-ui-css', '1');
            // 非渲染阻塞加载：先 media="print"（仅打印样式，不阻塞屏幕首绘），加载完成原子切回目标 media。
            link.media = 'print';
            var done = false;
            var finish = function () {
                if (done) return;
                done = true;
                if (link.rel !== 'stylesheet') link.rel = 'stylesheet';
                link.media = opts.media || 'all';
                link.setAttribute('data-weline-css-hydrated', '1');
                resolve(link);
            };
            link.addEventListener('load', finish, { once: true });
            link.addEventListener('error', function () {
                if (done) return;
                done = true;
                // 回退一次普通 stylesheet，避免网络抖动导致永久无样式。
                link.media = opts.media || 'all';
                reject(new Error('CSS load failed: ' + href));
            }, { once: true });
            if (!existing) {
                (document.head || document.documentElement).appendChild(link);
            } else if (link.sheet) {
                finish();
            }
        });
        // 失败时不永久缓存 rejected promise，允许下次重试。
        promise.catch(function () { cssPromises.delete(href); });
        cssPromises.set(href, promise);
        return promise;
    }

    function createContext(el, name, controller, record) {
        var cleanups = record.cleanups;
        var ctx = {
            el: el,
            name: name,
            signal: controller.signal,
            on: function (target, event, handler, opts) {
                if (!target || !target.addEventListener) return;
                var merged = typeof opts === 'object' && opts !== null
                    ? Object.assign({}, opts, { signal: controller.signal })
                    : { signal: controller.signal };
                target.addEventListener(event, handler, merged);
                cleanups.push(function () {
                    target.removeEventListener(event, handler, opts);
                });
            },
            idle: function (fn, timeout) {
                var id = scheduleIdle(function () {
                    if (!controller.signal.aborted) fn();
                }, timeout);
                return id;
            },
            raf: function (fn) {
                var id = scheduleFrame(function () {
                    if (!controller.signal.aborted) fn();
                });
                return id;
            },
            read: function (fn) { batch.read(function () { if (!controller.signal.aborted) fn(); }); },
            write: function (fn) { batch.write(function () { if (!controller.signal.aborted) fn(); }); },
            observe: function (target, options, callback) {
                if (!target || typeof MutationObserver !== 'function') return null;
                var obs = new MutationObserver(function (records) {
                    if (!controller.signal.aborted) callback(records);
                });
                obs.observe(target, options || { childList: true, subtree: true });
                cleanups.push(function () { obs.disconnect(); });
                return obs;
            },
            loadCss: function (url, opts) { return loadCss(url, opts); },
            query: function (sel) { return el.querySelector(sel); },
            queryAll: function (sel) { return Array.prototype.slice.call(el.querySelectorAll(sel)); }
        };
        return ctx;
    }

    function destroyRecord(el, name, record) {
        if (!record || record.destroyed) return;
        record.destroyed = true;
        try { record.controller.abort(); } catch (e) {}
        var cleanups = record.cleanups.splice(0, record.cleanups.length);
        for (var i = cleanups.length - 1; i >= 0; i--) {
            try { cleanups[i](); } catch (e2) {}
        }
        var map = instances.get(el);
        if (map) {
            map.delete(name);
            if (map.size === 0) instances.delete(el);
        }
        if (mountedHosts[name]) mountedHosts[name].delete(el);
    }

    function doMount(el, name, def, ctxOpts) {
        if (!el || el.nodeType !== 1 || typeof def !== 'object') return null;
        var map = instances.get(el);
        var existing = map ? map.get(name) : null;
        if (existing && !existing.destroyed) return existing.api;

        // 单帧重挂载保险丝（防止工厂函数内部再次同步触发同名挂载导致死循环）。
        var nowTick = Date.now();
        if (reentryBudget.tick !== nowTick) {
            reentryBudget.tick = nowTick;
            reentryBudget.count = 0;
        }
        reentryBudget.count++;
        if (reentryBudget.count > 300) {
            if (window.console) console.warn('[Weline.ui] mount storm guard triggered for', name);
            return null;
        }

        var controller = new AbortController();
        var record = { controller: controller, cleanups: [], destroyed: false, api: null };
        if (!map) { map = new Map(); instances.set(el, map); }
        map.set(name, record);
        if (!mountedHosts[name]) mountedHosts[name] = new Set();
        mountedHosts[name].add(el);

        var ctx = createContext(el, name, controller, record);
        var result;
        try {
            result = typeof def.setup === 'function' ? def.setup(el, ctx, ctxOpts || {}) : null;
        } catch (err) {
            destroyRecord(el, name, record);
            if (window.console) console.error('[Weline.ui] setup failed: ' + name, err);
            return null;
        }
        if (typeof result === 'function') {
            record.cleanups.push(result);
        } else if (result && typeof result.destroy === 'function') {
            record.cleanups.push(function () { result.destroy(); });
            record.api = result;
        } else if (result && typeof result === 'object') {
            record.api = result;
        }
        return record.api || record;
    }

    function effectiveWhen(el, def) {
        var when = String((el.getAttribute('data-w-ui-when') || (def.when || 'idle'))).toLowerCase();
        var inherited = el.parentElement && el.parentElement.closest
            ? el.parentElement.closest('[data-w-ui-when]') : null;
        if (inherited && inherited.getAttribute('data-w-ui-when') === 'interaction') {
            when = 'interaction';
        }
        return when;
    }

    function scheduleMount(el, name, def, ctxOpts) {
        var map = instances.get(el);
        if (map && map.has(name)) return map.get(name).api;
        var when = effectiveWhen(el, def);
        if (when === 'eager') {
            var runMicro = typeof queueMicrotask === 'function' ? queueMicrotask : function (f) { Promise.resolve().then(f); };
            runMicro(function () { doMount(el, name, def, ctxOpts); });
            return null;
        }
        if (when === 'interaction') {
            var activated = false;
            var events = ['pointerenter', 'pointerdown', 'touchstart', 'focusin', 'keydown', 'click'];
            var cleanup = function () {
                events.forEach(function (ev) {
                    el.removeEventListener(ev, activate, true);
                    window.removeEventListener(ev, activate, true);
                });
            };
            var activate = function (ev) {
                // 仅响应指向本组件内部或全局首次交互的唤醒。
                if (ev && ev.target && el.contains(ev.target) === false && ev.type !== 'pointerdown' && ev.type !== 'keydown') return;
                if (activated) return;
                activated = true;
                cleanup();
                doMount(el, name, def, ctxOpts);
            };
            events.forEach(function (ev) {
                el.addEventListener(ev, activate, { capture: true, passive: true });
                window.addEventListener(ev, activate, { capture: true, passive: true });
            });
            var timeoutMs = parseInt(el.getAttribute('data-w-ui-timeout') || (def.timeout || 30000), 10);
            if (timeoutMs > 0) {
                window.setTimeout(function () {
                    if (!activated) { activated = true; cleanup(); doMount(el, name, def, ctxOpts); }
                }, timeoutMs);
            }
            return null;
        }
        if (when === 'visible' && typeof IntersectionObserver === 'function') {
            var io = new IntersectionObserver(function (entries) {
                for (var i = 0; i < entries.length; i++) {
                    if (entries[i].isIntersecting) {
                        io.disconnect();
                        doMount(el, name, def, ctxOpts);
                        break;
                    }
                }
            }, { rootMargin: (def.rootMargin || '200px 0px') });
            io.observe(el);
            return null;
        }
        if (when === 'load' && document.readyState !== 'complete') {
            window.addEventListener('load', function () { scheduleIdle(function () { doMount(el, name, def, ctxOpts); }); }, { once: true });
            return null;
        }
        scheduleIdle(function () { doMount(el, name, def, ctxOpts); }, (def && def.idleTimeout) || 2000);
        return null;
    }

    function normalizeDef(def, options) {
        if (typeof def === 'function') {
            return Object.assign({}, options || {}, { setup: def });
        }
        var copy = Object.assign({}, def || {});
        if (options && typeof options === 'object') copy = Object.assign(copy, options);
        return copy;
    }

    var ui = {
        __isUiKernel: true,
        version: '1.0.0',
        batch: batch,
        loadCss: loadCss,
        css: { load: loadCss },
        define: function (name, factory, options) {
            if (!name || (typeof factory !== 'function' && typeof factory !== 'object')) {
                throw new Error('Weline.ui.define requires (name, factory|definition)');
            }
            var opts = options || {};
            var def = normalizeDef(factory, opts);
            defs[name] = def;
            // 覆盖语义：默认同名覆盖后续挂载；显式 override:true 时同步重挂已挂载宿主。
            if (opts.override === true && mountedHosts[name]) {
                Array.from(mountedHosts[name]).forEach(function (el) {
                    var map = instances.get(el);
                    if (map && map.has(name)) destroyRecord(el, name, map.get(name));
                    scheduleMount(el, name, def, opts.params || {});
                });
            }
            return ui;
        },
        get: function (name) { return defs[name] || null; },
        mount: function (name, el, ctxOpts) {
            var def = defs[name];
            if (!def) {
                if (window.console) console.warn('[Weline.ui] component not defined:', name);
                return null;
            }
            if (!el) {
                el = document.querySelector('[data-w-ui="' + name + '"]');
            }
            return doMount(el, name, def, ctxOpts || {});
        },
        unmount: function (el, name) {
            var map = instances.get(el);
            if (!map) return;
            if (name) {
                destroyRecord(el, name, map.get(name));
                return;
            }
            Array.from(map.keys()).forEach(function (key) { destroyRecord(el, key, map.get(key)); });
        },
        unmountTree: function (root) {
            if (!root || root.nodeType !== 1) return;
            ui.unmount(root);
            var all = root.querySelectorAll('*');
            for (var i = 0; i < all.length; i++) ui.unmount(all[i]);
        },
        mountBySelector: function (name, selector) {
            var def = defs[name];
            if (!def) return [];
            var nodes = document.querySelectorAll(selector || ('[data-w-ui="' + name + '"]'));
            var out = [];
            for (var i = 0; i < nodes.length; i++) {
                out.push(scheduleMount(nodes[i], name, def, {}));
            }
            return out;
        },
        scan: function (root) {
            var scope = root && root.nodeType === 1 ? root : document;
            var names = Object.keys(defs);
            for (var i = 0; i < names.length; i++) {
                var name = names[i];
                var def = defs[name];
                var sel = '[data-w-ui~="' + name + '"]';
                var nodes = [];
                if (scope.nodeType === 1 && scope.matches && scope.matches(sel)) nodes.push(scope);
                var found = scope.querySelectorAll ? scope.querySelectorAll(sel) : [];
                for (var j = 0; j < found.length; j++) nodes.push(found[j]);
                for (var k = 0; k < nodes.length; k++) {
                    scheduleMount(nodes[k], name, def, {});
                }
            }
        }
    };

    W.ui = ui;

    function autoScan() {
        try { ui.scan(document); } catch (e) { if (window.console) console.error(e); }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', autoScan, { once: true });
    } else {
        scheduleIdle(autoScan, 1500);
    }
})(window, document);
