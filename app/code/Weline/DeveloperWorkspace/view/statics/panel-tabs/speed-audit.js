/**
 * Weline 面板「速度体检」Tab（Provider bundle）。
 *
 * 支持：
 * - 即时体检（当前 DOM + buffered LCP/CLS/longtask，不刷新、零节流）
 * - 冷加载刷新复测（收起面板 → 清理 trace Cookie → 刷新采集指标并冻结后才恢复壳 → 弹右下角小浮卡）
 * - 各模块 PageAuditRuleProvider 规则包动态加载与并发安全调度
 * - 收起态小浮卡逐条定位高亮、复制元素/选择器/问题/AI 清单、report 契约 weline-panel-speed/v1
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'speed-audit';
    var EXCLUDE_SELECTOR = '#dev-tool-panel, [data-weline-audit-overlay], .wsa-float-card, .wsa-badge-marker, #dev-tool-audit-toolbar, #weline-panel-pierce-modal, [data-weline-template-overlay]';
    var COLD_RUN_KEY = 'weline_speed_cold_run';
    var COLD_METRICS_KEY = 'weline_speed_cold_metrics';

    var LEVEL_LABELS = { critical: '严重', warning: '警告', notice: '提示', pass: '通过' };

    var runtime = {
        ctx: null,
        root: null,
        rules: [],
        ruleResults: [],
        findings: [],
        elementsByFindingId: {},
        findingRefs: new WeakMap(),
        lastReport: null,
        metricsSnapshot: null,
        serverEvidence: null,
        mode: 'instant',
        fpcMode: 'hit',
        filter: 'all',
        running: false,
        cardEl: null,
        cardIndex: 0,
        cardItems: [],
        badgeNodes: [],
        badgesVisible: false,
        templateIndexBuilt: false,
        templateEntries: []
    };

    function sessionGet(key) {
        try { return sessionStorage.getItem(key) || ''; } catch (e) { return ''; }
    }
    function sessionSet(key, value) {
        try { sessionStorage.setItem(key, value); } catch (e) {}
    }
    function sessionRemove(key) {
        try { sessionStorage.removeItem(key); } catch (e) {}
    }

    function nextFrame() {
        return new Promise(function (resolve) {
            requestAnimationFrame(function () { setTimeout(resolve, 0); });
        });
    }

    function escapeHtml(v) {
        return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // ---------- 选择器、HTML 片段与模板链 ----------
    function selectorOf(el) {
        if (!el || el.nodeType !== 1) return '';
        try {
            if (el.id && /^[A-Za-z][\w:-]*$/.test(el.id) && el.id.indexOf('dev-tool') !== 0) {
                return '#' + (window.CSS && CSS.escape ? CSS.escape(el.id) : el.id);
            }
        } catch (e) {}
        var parts = [];
        var cur = el;
        var depth = 0;
        while (cur && cur.nodeType === 1 && depth < 5) {
            var tag = cur.tagName.toLowerCase();
            if (tag === 'body' || tag === 'html') { parts.unshift(tag); break; }
            var seg = tag;
            if (cur.classList && cur.classList.length) {
                var cls = Array.prototype.slice.call(cur.classList).filter(function (c) {
                    return /^[A-Za-z0-9_-]{1,40}$/.test(c);
                }).slice(0, 2);
                if (cls.length) seg += '.' + cls.join('.');
            }
            if (cur.parentElement) {
                var siblings = Array.prototype.filter.call(cur.parentElement.children, function (sib) {
                    return sib.tagName === cur.tagName;
                });
                if (siblings.length > 1) seg += ':nth-of-type(' + (siblings.indexOf(cur) + 1) + ')';
            }
            parts.unshift(seg);
            cur = cur.parentElement;
            depth++;
        }
        return parts.join(' > ');
    }

    function htmlSnippetOf(el) {
        if (!el || !el.outerHTML) return '';
        var raw = el.outerHTML;
        raw = raw.replace(/data:[a-z0-9.+-]+\/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]{80,}/gi, '[data-uri omitted]');
        raw = raw.replace(/\s+/g, ' ');
        return raw.length > 2000 ? raw.slice(0, 2000) + ' …' : raw;
    }

    function buildTemplateIndex() {
        runtime.templateEntries = [];
        runtime.templateIndexBuilt = true;
        if (window.WelineTemplateInspector) return; // 直接走查看器接口
        try {
            var walker = document.createTreeWalker(document.documentElement, NodeFilter.SHOW_COMMENT, null);
            var node, openRe = /^w-tpl:([0-9a-f]{8})\|(.*)$/, closeRe = /^\/w-tpl:([0-9a-f]{8})$/;
            var stack = [], entries = [];
            var foundAny = false;
            while ((node = walker.nextNode())) {
                var mo = openRe.exec(node.data);
                if (mo) {
                    foundAny = true;
                    var path = '';
                    try { path = decodeURIComponent(mo[2]); } catch (e) { path = mo[2]; }
                    var en = { id: mo[1], start: node, end: null, path: path, parent: stack.length ? stack[stack.length - 1] : null };
                    stack.push(en);
                    continue;
                }
                var mc = closeRe.exec(node.data);
                if (mc) {
                    for (var i = stack.length - 1; i >= 0; i--) {
                        if (stack[i].id === mc[1]) {
                            stack[i].end = node;
                            entries.push(stack[i]);
                            stack.length = i;
                            break;
                        }
                    }
                }
            }
            if (foundAny) runtime.templateEntries = entries;
        } catch (e) {
            runtime.templateEntries = [];
        }
    }

    function templateChainFor(el) {
        if (!el) return null;
        try {
            if (window.WelineTemplateInspector && typeof window.WelineTemplateInspector.find === 'function') {
                var found = window.WelineTemplateInspector.find(el);
                if (!found) return null;
                var chain = [];
                for (var cur = found; cur; cur = cur.parent) chain.unshift(cur.path);
                return { path: found.path || chain[chain.length - 1] || '', chain: chain };
            }
            if (!runtime.templateIndexBuilt) buildTemplateIndex();
            var best = null;
            runtime.templateEntries.forEach(function (en) {
                if (!en.end || !en.start.isConnected || !en.end.isConnected) return;
                var afterStart = (en.start.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
                var beforeEnd = (en.end.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_PRECEDING) !== 0;
                if (afterStart && beforeEnd) {
                    if (!best) best = en;
                    else {
                        // 更深嵌套区间（区间起点更靠后）
                        if ((best.start.compareDocumentPosition(en.start) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0) best = en;
                    }
                }
            });
            if (!best) return null;
            var chain2 = [];
            for (var c = best; c; c = c.parent) chain2.unshift(c.path);
            return { path: best.path, chain: chain2 };
        } catch (e) { return null; }
    }

    function buildFindingItem(ruleId, level, targetRef, evidence, advice, extra) {
        var el = null;
        var selector = '';
        if (targetRef && targetRef.nodeType === 1) {
            el = targetRef;
            selector = selectorOf(el);
        } else if (typeof targetRef === 'string' && targetRef) {
            selector = targetRef;
            try { el = document.querySelector(selector); } catch (e) { el = null; }
        } else if (targetRef && targetRef.selector) {
            selector = targetRef.selector;
        }
        var nonVisualTags = { script: 1, link: 1, style: 1, meta: 1, head: 1 };
        var locatable = !!(el && !nonVisualTags[el.tagName.toLowerCase()]);
        var item = {
            ruleId: ruleId,
            level: level || 'warning',
            levelLabel: LEVEL_LABELS[level] || '问题',
            title: '',
            evidence: String(evidence || ''),
            advice: String(advice || ''),
            target: {
                locatable: locatable,
                selector: selector || '',
                tag: el ? el.tagName.toLowerCase() : '',
                htmlSnippet: el ? htmlSnippetOf(el) : '',
                resourceUrl: extra && extra.resourceUrl ? extra.resourceUrl : '',
                rect: el && el.getBoundingClientRect ? (function () {
                    var r = el.getBoundingClientRect();
                    return { x: Math.round(r.left), y: Math.round(r.top), width: Math.round(r.width), height: Math.round(r.height) };
                })() : null,
                template: el ? templateChainFor(el) : null
            }
        };
        runtime.findingRefs.set(item, el);
        return item;
    }

    // ---------- 指标采集 ----------
    function computeSessionCls(entries) {
        var clean = (entries || []).filter(function (e) { return !e.hadRecentInput; })
            .slice().sort(function (a, b) { return a.startTime - b.startTime; });
        var best = 0, cur = 0, firstTs = 0, lastTs = 0;
        var bestWindow = [];
        var windowItems = [];
        clean.forEach(function (e) {
            if (!windowItems.length || (e.startTime - lastTs < 1000 && e.startTime - firstTs < 5000)) {
                if (!windowItems.length) firstTs = e.startTime;
                cur += e.value || 0;
                windowItems.push(e);
            } else {
                windowItems = [e];
                cur = e.value || 0;
                firstTs = e.startTime;
            }
            lastTs = e.startTime;
            if (cur > best) {
                best = cur;
                bestWindow = windowItems.slice();
            }
        });
        var sources = [];
        bestWindow.forEach(function (w) {
            (w.sources || []).forEach(function (s) {
                if (s && s.node) sources.push({ element: s.node, selector: selectorOf(s.node), value: w.value || 0 });
            });
        });
        return { value: Math.round(best * 10000) / 10000, sources: sources.slice(0, 20) };
    }

    function readBufferedMetrics() {
        return new Promise(function (resolve) {
            var lcpEntries = [], clsEntries = [], longtasks = [];
            var observers = [];
            ['largest-contentful-paint', 'layout-shift', 'longtask'].forEach(function (type) {
                if (typeof PerformanceObserver === 'undefined') return;
                try {
                    var ob = new PerformanceObserver(function (list) {
                        list.getEntries().forEach(function (entry) {
                            if (type === 'largest-contentful-paint') lcpEntries.push(entry);
                            else if (type === 'layout-shift') clsEntries.push(entry);
                            else longtasks.push(entry);
                        });
                    });
                    ob.observe({ type: type, buffered: true });
                    observers.push(ob);
                } catch (e) {}
            });
            setTimeout(function () {
                observers.forEach(function (ob) { try { ob.disconnect(); } catch (e) {} });
                var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || {};
                var fcp = 0;
                (performance.getEntriesByType ? performance.getEntriesByType('paint') : []).forEach(function (p) {
                    if (p.name === 'first-contentful-paint') fcp = p.startTime;
                });
                var lcpLast = lcpEntries.length ? lcpEntries[lcpEntries.length - 1] : null;
                var tbt = 0;
                longtasks.forEach(function (lt) { if (lt.duration > 50) tbt += lt.duration - 50; });
                resolve({
                    lcp: lcpLast ? {
                        time: lcpLast.startTime, url: lcpLast.url || '', size: lcpLast.size || 0,
                        element: lcpLast.element || null, selector: lcpLast.element ? selectorOf(lcpLast.element) : ''
                    } : null,
                    cls: computeSessionCls(clsEntries),
                    longtasks: { count: longtasks.length, tbt: Math.round(tbt) },
                    nav: {
                        ttfb: nav.responseStart || 0,
                        fcp: fcp,
                        domInteractive: nav.domInteractive || 0,
                        loadEnd: nav.loadEventEnd || nav.duration || 0,
                        dns: nav.domainLookupEnd && nav.domainLookupStart ? (nav.domainLookupEnd - nav.domainLookupStart) : 0,
                        tcp: nav.connectEnd && nav.connectStart ? (nav.connectEnd - nav.connectStart) : 0
                    }
                });
            }, 80);
        });
    }

    function normalizeColdFrozenMetrics(raw) {
        var lcpSel = raw.lcp && raw.lcp.selector ? raw.lcp.selector : '';
        var sources = (raw.cls && raw.cls.sources ? raw.cls.sources : []).map(function (s) {
            return { selector: s.selector, value: s.value };
        });
        return {
            lcp: raw.lcp && raw.lcp.time ? {
                time: raw.lcp.time, url: raw.lcp.url || '', size: raw.lcp.size || 0, selector: lcpSel, element: null
            } : null,
            cls: { value: (raw.cls && raw.cls.value) || 0, sources: sources },
            longtasks: raw.longtasks || { count: 0, tbt: 0 },
            nav: raw.nav || { ttfb: 0, fcp: 0, domInteractive: 0, loadEnd: 0 }
        };
    }

    // ---------- 主测试执行 ----------
    async function runAudit(mode, options) {
        options = options || {};
        if (runtime.running) return null;
        runtime.running = true;
        runtime.mode = mode;
        var ctx = runtime.ctx;
        var root = runtime.root;
        var statusEl = root ? root.querySelector('[data-wsa="status"]') : null;
        var buttons = root ? Array.prototype.slice.call(root.querySelectorAll('[data-wsa-btn]')) : [];
        buttons.forEach(function (b) { b.disabled = true; });

        try {
            clearBadges();
            if (ctx && ctx.clearHighlight) ctx.clearHighlight();

            if (statusEl) statusEl.textContent = '正在加载各模块体检规则…';
            if (!runtime.rules.length) {
                var lr = await ctx.query('listRules', {});
                runtime.rules = (lr && lr.rules) || [];
            }
            var applicable = runtime.rules.filter(function (r) {
                return (r.modes || ['instant', 'cold']).indexOf(mode) !== -1;
            });
            var scriptUrls = [];
            applicable.forEach(function (r) {
                if (r.entry && r.entry.js && scriptUrls.indexOf(r.entry.js) === -1) scriptUrls.push(r.entry.js);
            });
            await ctx.loadAsset({ js: scriptUrls });

            runtime.findingRefs = new WeakMap();
            if (statusEl) statusEl.textContent = '正在收集服务端口径证据…';
            runtime.serverEvidence = await ctx.query('serverEvidence', {}).catch(function () { return null; });

            if (mode === 'cold' && options.frozenMetrics) {
                runtime.metricsSnapshot = normalizeColdFrozenMetrics(options.frozenMetrics);
            } else {
                if (statusEl) statusEl.textContent = '正在采集页面性能指标…';
                runtime.metricsSnapshot = await readBufferedMetrics();
            }

            // 构建模板索引一次（有 w-tpl 注释时）
            if (!runtime.templateIndexBuilt) buildTemplateIndex();

            runtime.ruleResults = [];
            var allFindings = [];
            var seq = 0;

            for (var i = 0; i < applicable.length; i++) {
                var r = applicable[i];
                if (statusEl) statusEl.textContent = '正在执行规则 ' + (i + 1) + '/' + applicable.length + '：' + r.title;
                var fn = window.WelinePanelAuditRegistry.getRule(r.id);
                if (typeof fn !== 'function') {
                    runtime.ruleResults.push({ rule: r, result: { ruleId: r.id, status: 'na', summary: '规则脚本未注册对应检查函数（跳过，不判失败）。', items: [] } });
                    continue;
                }
                await nextFrame();
                var result;
                try {
                    result = await fn({
                        mode: mode,
                        fpcMode: runtime.fpcMode,
                        fpcExpectHit: runtime.fpcMode === 'hit',
                        document: document,
                        excludeSelector: EXCLUDE_SELECTOR,
                        perf: runtime.metricsSnapshot,
                        serverEvidence: runtime.serverEvidence || {},
                        labels: r.labels || {},
                        helpers: { buildItem: buildFindingItem, selectorOf: selectorOf, htmlSnippetOf: htmlSnippetOf }
                    });
                } catch (e) {
                    result = { ruleId: r.id, status: 'na', summary: '规则执行异常（已跳过，不计入通过率）：' + (e && e.message ? e.message : e), items: [] };
                }
                result = result || { ruleId: r.id, status: 'na', summary: '', items: [] };
                result.items = Array.isArray(result.items) ? result.items : [];
                result.metrics = Array.isArray(result.metrics) ? result.metrics : [];
                var enrichedItems = [];
                result.items.forEach(function (rawItem) {
                    if (!rawItem) return;
                    var el = runtime.findingRefs.get(rawItem) || null;
                    var copyItem = Object.assign({}, rawItem, {
                        ruleId: r.id,
                        title: r.title,
                        level: rawItem.level || r.level_when_hit || 'warning',
                        levelLabel: LEVEL_LABELS[rawItem.level || r.level_when_hit] || LEVEL_LABELS.warning,
                        findingId: 'f-' + (++seq)
                    });
                    runtime.elementsByFindingId[copyItem.findingId] = el;
                    allFindings.push(copyItem);
                    enrichedItems.push(copyItem);
                });
                result.items = enrichedItems;
                runtime.ruleResults.push({ rule: r, result: result });
            }

            var applicableCount = 0, passedCount = 0;
            runtime.ruleResults.forEach(function (rr) {
                if (rr.result.status === 'na') return;
                applicableCount++;
                if (rr.result.status === 'pass') passedCount++;
            });
            var passRate = applicableCount ? Math.round(passedCount / applicableCount * 100) : 0;
            runtime.metricsSnapshot.passRate = passRate;

            runtime.findings = sortFindings(allFindings);
            runtime.lastReport = buildSerializableReport(mode, passRate, passedCount, applicableCount);
            publishReport(runtime.lastReport);

            renderDashboard();
            showFloatingCard(runtime.findings);

            // 若浮卡可见，默认定位第一条严重问题（没有则第一条警告），达成「测完收起直接定位」
            if (runtime.cardItems.length && options.autoLocate !== false) {
                var firstIdx = findFirstIndexBySeverity(runtime.cardItems);
                runtime.cardIndex = firstIdx;
                updateFloatingCard();
                locateCardItem(runtime.cardIndex, false);
            }

            if (statusEl) {
                statusEl.textContent = '完成：用时 ' + (performance.now() - t0Audit).toFixed(0) + 'ms · 规则通过率 ' + passRate + '%（' + passedCount + '/' + applicableCount + '）· 问题条目 ' + runtime.findings.length + ' 个（已收起面板，可用右下角小浮卡逐条定位复制）';
            }
            return runtime.lastReport;
        } finally {
            runtime.running = false;
            buttons.forEach(function (b) { b.disabled = false; });
        }
    }
    var t0Audit = 0;

    function severityRank(level) {
        return level === 'critical' ? 0 : (level === 'warning' ? 1 : 2);
    }
    function sortFindings(list) {
        return list.slice().sort(function (a, b) {
            return severityRank(a.level) - severityRank(b.level) || a.ruleId.localeCompare(b.ruleId);
        });
    }
    function isItemLocatable(item) {
        if (!item) return false;
        return !!(item.target && item.target.locatable !== false && (item.target.selector || elementForFinding(item)));
    }
    function findFirstIndexBySeverity(items) {
        var i, j;
        for (i = 0; i < items.length; i++) if (items[i].level === 'critical' && isItemLocatable(items[i])) return i;
        for (j = 0; j < items.length; j++) if (items[j].level === 'warning' && isItemLocatable(items[j])) return j;
        for (i = 0; i < items.length; i++) if (isItemLocatable(items[i])) return i;
        return 0;
    }

    function buildSerializableReport(mode, passRate, passedCount, applicableCount) {
        var m = runtime.metricsSnapshot || {};
        return {
            contractVersion: 'weline-panel-speed/v1',
            command: 'weline-panel:speed-audit',
            generatedAt: new Date().toISOString(),
            url: cleanDisplayUrl(window.location.href),
            pageUrl: window.location.href,
            viewport: { width: window.innerWidth, height: window.innerHeight },
            mode: mode,
            fpcMode: runtime.fpcMode,
            metrics: {
                ttfbMs: m.nav ? Math.round(m.nav.ttfb) : null,
                fcpMs: m.nav ? Math.round(m.nav.fcp) : null,
                lcpMs: m.lcp ? Math.round(m.lcp.time) : null,
                cls: m.cls ? m.cls.value : null,
                tbtEstimateMs: m.longtasks ? m.longtasks.tbt : null,
                passRate: passRate
            },
            summary: {
                passRate: passRate,
                passedRules: passedCount,
                applicableRules: applicableCount,
                totalRules: runtime.ruleResults.length,
                issueCount: runtime.findings.length,
                criticalCount: runtime.findings.filter(function (f) { return f.level === 'critical'; }).length,
                warningCount: runtime.findings.filter(function (f) { return f.level === 'warning'; }).length
            },
            rules: runtime.ruleResults.map(function (rr) {
                return {
                    id: rr.rule.id,
                    group: rr.rule.group,
                    title: rr.rule.title,
                    status: rr.result.status,
                    summary: rr.result.summary || '',
                    metrics: rr.result.metrics || []
                };
            }),
            findings: runtime.findings.map(function (f) {
                return {
                    findingId: f.findingId,
                    ruleId: f.ruleId,
                    level: f.level,
                    title: f.title,
                    evidence: f.evidence,
                    advice: f.advice,
                    target: f.target
                };
            })
        };
    }

    function cleanDisplayUrl(url) {
        try {
            var u = new URL(url, window.location.origin);
            if (u.searchParams.has('w_fpc_pierce')) u.searchParams.set('w_fpc_pierce', '***');
            return u.toString();
        } catch (e) { return url; }
    }

    function publishReport(report) {
        try {
            window.__WELINE_PANEL_REPORT__ = window.__WELINE_PANEL_REPORT__ || {};
            var merged = Object.assign({}, window.__WELINE_PANEL_REPORT__, {
                tabs: Object.assign({}, (window.__WELINE_PANEL_REPORT__ || {}).tabs || {}, { 'speed-audit': report })
            });
            window.__WELINE_PANEL_REPORT__ = merged;
            var node = document.getElementById('weline-panel-report');
            if (!node) {
                node = document.createElement('script');
                node.id = 'weline-panel-report';
                node.type = 'application/json';
                (document.head || document.documentElement).appendChild(node);
            }
            node.textContent = JSON.stringify(merged);
            window.dispatchEvent(new CustomEvent('weline-panel:speed-audit-report', { detail: report }));
        } catch (e) {}
    }

    // ---------- 面板内 Dashboard 渲染 ----------
    function renderDashboard() {
        var root = runtime.root;
        if (!root || !runtime.lastReport) return;
        renderMetricsGrid();
        renderResultList();
    }

    function renderMetricsGrid() {
        var grid = runtime.root.querySelector('[data-wsa="metrics"]');
        if (!grid || !runtime.lastReport) return;
        var m = runtime.lastReport.metrics;
        var cards = [
            { label: 'TTFB', val: m.ttfbMs !== null ? m.ttfbMs + ' ms' : '—', tone: m.ttfbMs === null ? '' : (m.ttfbMs <= 800 ? 'is-pass' : (m.ttfbMs <= 1800 ? 'is-warn' : 'is-fail')) },
            { label: 'FCP', val: m.fcpMs !== null ? m.fcpMs + ' ms' : '—', tone: m.fcpMs === null ? '' : (m.fcpMs <= 1800 ? 'is-pass' : (m.fcpMs <= 3000 ? 'is-warn' : 'is-fail')) },
            { label: 'LCP', val: m.lcpMs !== null ? (m.lcpMs / 1000).toFixed(2) + ' s' : '—', tone: m.lcpMs === null ? '' : (m.lcpMs <= 2500 ? 'is-pass' : (m.lcpMs <= 4000 ? 'is-warn' : 'is-fail')) },
            { label: 'CLS', val: m.cls !== null && m.cls !== undefined ? Number(m.cls).toFixed(3) : '—', tone: m.cls === null || m.cls === undefined ? '' : (m.cls <= 0.1 ? 'is-pass' : (m.cls <= 0.25 ? 'is-warn' : 'is-fail')) },
            { label: 'TBT 估算', val: m.tbtEstimateMs !== null && m.tbtEstimateMs !== undefined ? m.tbtEstimateMs + ' ms' : '—', tone: m.tbtEstimateMs === undefined || m.tbtEstimateMs === null ? '' : (m.tbtEstimateMs <= 200 ? 'is-pass' : (m.tbtEstimateMs <= 600 ? 'is-warn' : 'is-fail')) },
            { label: '规则通过率', val: runtime.lastReport.summary.passRate + '%', tone: runtime.lastReport.summary.passRate >= 80 ? 'is-pass' : (runtime.lastReport.summary.passRate >= 60 ? 'is-warn' : 'is-fail') }
        ];
        grid.innerHTML = cards.map(function (c) {
            return '<div class="wsa-metric"><div class="wsa-metric-label">' + escapeHtml(c.label) + '</div><div class="wsa-metric-val ' + c.tone + '">' + escapeHtml(c.val) + '</div></div>';
        }).join('');
    }

    function currentFilteredFindings() {
        if (runtime.filter === 'all') return runtime.findings;
        if (runtime.filter === 'critical') return runtime.findings.filter(function (f) { return f.level === 'critical'; });
        if (runtime.filter === 'warning') return runtime.findings.filter(function (f) { return f.level === 'warning'; });
        return runtime.findings.filter(function (f) { return f.level === 'notice' || f.level === 'info'; });
    }

    function renderResultList() {
        var box = runtime.root.querySelector('[data-wsa="results"]');
        if (!box) return;
        if (!runtime.lastReport) {
            box.innerHTML = '<div class="wsa-empty">尚未运行体检。点击上方「开始测试」即可自动收起面板、扫描规范与速度问题。</div>';
            return;
        }
        var items = currentFilteredFindings();
        var html = '';
        html += '<div class="wsa-result-bar">';
        html += '<button type="button" class="wsa-filter-btn' + (runtime.filter === 'all' ? ' is-active' : '') + '" data-wsa-filter="all">全部 (' + runtime.findings.length + ')</button>';
        html += '<button type="button" class="wsa-filter-btn' + (runtime.filter === 'critical' ? ' is-active' : '') + '" data-wsa-filter="critical">严重 (' + runtime.findings.filter(function (f) { return f.level === 'critical'; }).length + ')</button>';
        html += '<button type="button" class="wsa-filter-btn' + (runtime.filter === 'warning' ? ' is-active' : '') + '" data-wsa-filter="warning">警告 (' + runtime.findings.filter(function (f) { return f.level === 'warning'; }).length + ')</button>';
        html += '<button type="button" class="wsa-btn" data-wsa-act="float-card" style="margin-left:auto">打开右下角小浮卡</button>';
        html += '</div>';

        // 按规则分组
        var byRule = {};
        items.forEach(function (f) {
            if (!byRule[f.ruleId]) byRule[f.ruleId] = [];
            byRule[f.ruleId].push(f);
        });
        var ruleIds = Object.keys(byRule);
        if (!ruleIds.length) {
            html += '<div class="wsa-empty">该筛选下没有发现问题（通过的规则已在上方面板标绿）。</div>';
        }
        // 同时展示规则结果状态（含 pass/na 的规则）
        runtime.ruleResults.forEach(function (rr) {
            var ruleItems = byRule[rr.rule.id] || [];
            if (!ruleItems.length && runtime.filter !== 'all') return;
            var stBadge = '<span class="wsa-rule-badge is-' + rr.result.status + '">' + escapeHtml(rr.result.status) + '</span>';
            html += '<div class="wsa-group">';
            html += '<div class="wsa-group-head" data-wsa-group="' + escapeHtml(rr.rule.id) + '"><span>' + (ruleItems.length ? '▾ ' : '• ') + '</span><span>' + escapeHtml(rr.rule.title) + '</span>' + stBadge + '<span style="margin-left:auto;font-weight:400;color:#64748b">' + ruleItems.length + ' 条问题</span></div>';
            html += '<div class="wsa-group-body" data-wsa-group-body="' + escapeHtml(rr.rule.id) + '">';
            html += '<div class="wsa-rule-desc">' + escapeHtml(rr.result.summary || rr.rule.description || '') + '</div>';
            ruleItems.forEach(function (f) {
                html += '<div class="wsa-issue" data-finding-id="' + escapeHtml(f.findingId) + '">';
                html += '<div class="wsa-issue-body">';
                html += '<div class="wsa-issue-title">' + escapeHtml(LEVEL_LABELS[f.level] || '') + ' · ' + escapeHtml(f.evidence.slice(0, 90)) + '</div>';
                if (f.target && f.target.selector) html += '<div class="wsa-issue-sel">' + escapeHtml(f.target.selector) + '</div>';
                if (f.target && f.target.template && f.target.template.path) html += '<div class="wsa-issue-tpl">来源: ' + escapeHtml(f.target.template.path) + '</div>';
                html += '<div class="wsa-issue-ev">建议：' + escapeHtml(f.advice) + '</div>';
                html += '</div>';
                html += '<div class="wsa-issue-actions">';
                if (isItemLocatable(f)) {
                    html += '<button type="button" class="wsa-mini-btn" data-wsa-locate="' + escapeHtml(f.findingId) + '">定位</button>';
                }
                html += '<button type="button" class="wsa-mini-btn" data-wsa-copy-el="' + escapeHtml(f.findingId) + '">复制元素</button>';
                html += '<button type="button" class="wsa-mini-btn" data-wsa-copy-issue="' + escapeHtml(f.findingId) + '">复制问题</button>';
                html += '</div></div>';
            });
            html += '</div></div>';
        });
        box.innerHTML = html;
    }

    // ---------- 右下角小浮卡 ----------
    function findItemById(id) {
        return runtime.findings.find(function (f) { return f.findingId === id; }) || null;
    }

    function elementForFinding(f) {
        if (!f) return null;
        var el = runtime.elementsByFindingId[f.findingId] || null;
        if (el && el.isConnected) return el;
        if (f.target && f.target.selector) {
            try { return document.querySelector(f.target.selector); } catch (e) { return null; }
        }
        return null;
    }

    function locateCardItem(index, updateIdx) {
        var item = runtime.cardItems[index];
        if (!item) return false;
        if (updateIdx !== false) {
            runtime.cardIndex = index;
            updateFloatingCard();
        }
        if (!isItemLocatable(item)) {
            if (window.WelinePanelBoot) window.WelinePanelBoot.clearOverlay();
            setCardMessage('该问题对应 head 内非可视资源（无法框选），可复制元素/URL 或问题详情排查');
            return false;
        }
        var el = elementForFinding(item);
        if (!el) {
            setCardMessage('该元素不在当前 DOM 中（可能已异步卸载），请重新测试');
            return false;
        }
        var label = (LEVEL_LABELS[item.level] || '') + ' · ' + item.title + '（' + (index + 1) + '/' + runtime.cardItems.length + '）';
        var ok = runtime.ctx.locate(el, { label: label });
        if (!ok) setCardMessage('未能定位到该元素');
        return ok;
    }

    function setCardMessage(msg) {
        if (!runtime.cardEl) return;
        var el = runtime.cardEl.querySelector('.wsa-float-msg');
        if (el) el.textContent = msg || '';
    }

    function showFloatingCard(items) {
        closeFloatingCard(false);
        runtime.cardItems = sortFindings(items && items.length ? items : currentFilteredFindings());
        if (!runtime.cardItems.length) {
            runtime.cardItems = runtime.findings;
        }
        runtime.cardIndex = runtime.cardItems.length ? findFirstIndexBySeverity(runtime.cardItems) : 0;

        var card = document.createElement('div');
        card.id = 'weline-audit-float-card';
        card.className = 'wsa-float-card';
        card.setAttribute('data-weline-audit-overlay', 'toolbar');
        card.setAttribute('role', 'region');
        card.setAttribute('aria-label', '速度体检小浮卡');
        document.body.appendChild(card);
        runtime.cardEl = card;

        card.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('button[data-card-act]') : null;
            if (!btn) return;
            var act = btn.getAttribute('data-card-act');
            if (act === 'prev') {
                if (!runtime.cardItems.length) return;
                runtime.cardIndex = (runtime.cardIndex - 1 + runtime.cardItems.length) % runtime.cardItems.length;
                updateFloatingCard();
                locateCardItem(runtime.cardIndex, false);
            } else if (act === 'next') {
                if (!runtime.cardItems.length) return;
                runtime.cardIndex = (runtime.cardIndex + 1) % runtime.cardItems.length;
                updateFloatingCard();
                locateCardItem(runtime.cardIndex, false);
            } else if (act === 'locate') {
                locateCardItem(runtime.cardIndex, true);
            } else if (act === 'expand') {
                runtime.ctx.switchTab(TAB_ID).then(function () { runtime.ctx.expand(); });
            } else if (act === 'close') {
                closeFloatingCard(true);
            } else if (act === 'copy-el') {
                copyCurrent('el');
            } else if (act === 'copy-selector') {
                copyCurrent('selector');
            } else if (act === 'copy-issue') {
                copyCurrent('issue');
            } else if (act === 'copy-ai') {
                copyAiList(runtime.cardItems.length ? runtime.cardItems : runtime.findings);
            }
        });

        document.addEventListener('keydown', cardEscHandler, true);
        makeDraggable(card);
        updateFloatingCard();
    }

    function cardEscHandler(e) {
        if (e.key === 'Escape' && runtime.cardEl) {
            // 若穿章弹窗开着不抢 Escape
            if (document.getElementById('weline-panel-pierce-modal')) return;
            closeFloatingCard(true);
        }
    }

    function closeFloatingCard(clearHighlights) {
        if (runtime.cardEl && runtime.cardEl.parentNode) runtime.cardEl.parentNode.removeChild(runtime.cardEl);
        runtime.cardEl = null;
        document.removeEventListener('keydown', cardEscHandler, true);
        clearBadges();
        if (clearHighlights && window.WelinePanelBoot && typeof window.WelinePanelBoot.clearOverlay === 'function') {
            window.WelinePanelBoot.clearOverlay();
        }
    }

    function makeDraggable(card) {
        var head = card.querySelector('.wsa-float-head');
        if (!head) return;
        head.addEventListener('pointerdown', function (e) {
            if (e.target && e.target.closest('button')) return;
            var rect = card.getBoundingClientRect();
            var startX = e.clientX, startY = e.clientY;
            var origLeft = rect.left, origTop = rect.top;
            card.style.right = 'auto';
            card.style.bottom = 'auto';
            card.style.left = origLeft + 'px';
            card.style.top = origTop + 'px';
            function move(ev) {
                var dx = ev.clientX - startX, dy = ev.clientY - startY;
                var nextLeft = Math.max(8, Math.min(window.innerWidth - rect.width - 8, origLeft + dx));
                var nextTop = Math.max(8, Math.min(window.innerHeight - 60, origTop + dy));
                card.style.left = nextLeft + 'px';
                card.style.top = nextTop + 'px';
            }
            function up() {
                document.removeEventListener('pointermove', move, true);
                document.removeEventListener('pointerup', up, true);
            }
            document.addEventListener('pointermove', move, true);
            document.addEventListener('pointerup', up, true);
        });
    }

    function updateFloatingCard() {
        var card = runtime.cardEl;
        if (!card) return;
        var items = runtime.cardItems;
        var total = items.length;
        var cur = total ? items[runtime.cardIndex] : null;
        var m = runtime.lastReport ? runtime.lastReport.metrics : {};
        var lcpText = m.lcpMs ? (m.lcpMs / 1000).toFixed(2) + 's' : '—';
        var clsText = m.cls !== null && m.cls !== undefined ? Number(m.cls).toFixed(3) : '—';
        var modeText = runtime.lastReport && runtime.lastReport.mode === 'cold'
            ? ('冷加载复测 · ' + (runtime.fpcMode === 'hit' ? '访客口径' : '穿透口径'))
            : '即时体检';

        var html = '<div class="wsa-float-head">' +
            '<span class="wsa-float-title">速度体检 · ' + modeText + (total ? '　第 ' + (runtime.cardIndex + 1) + '/' + total + ' 条' : '') + '</span>' +
            '<div class="wsa-float-head-btns"><button type="button" data-card-act="expand">展开面板</button><button type="button" data-card-act="close" title="关闭并清除标记">×</button></div>' +
        '</div>' +
        '<div class="wsa-float-metrics">TTFB ' + (m.ttfbMs != null ? m.ttfbMs + 'ms' : '—') + ' · LCP ' + lcpText + ' · CLS ' + clsText + ' · 通过率 ' + (m.passRate != null ? m.passRate + '%' : '—') + '</div>';

        if (cur) {
            var tplText = cur.target && cur.target.template && cur.target.template.path ? '<div class="wsa-float-tpl">来源: ' + escapeHtml(cur.target.template.path) + '</div>' : '';
            html += '<div class="wsa-float-body">' +
                '<div><span class="wsa-float-badge is-' + escapeHtml(cur.level) + '">' + escapeHtml(LEVEL_LABELS[cur.level] || cur.level) + '</span><strong>' + escapeHtml(cur.title) + '</strong></div>' +
                (cur.target && cur.target.selector ? '<div class="wsa-float-sel">' + escapeHtml(cur.target.selector) + '</div>' : '') +
                '<div class="wsa-float-ev">' + escapeHtml(cur.evidence) + '</div>' +
                (cur.advice ? '<div class="wsa-float-advice">建议：' + escapeHtml(cur.advice) + '</div>' : '') +
                tplText +
            '</div>' +
            '<div class="wsa-float-actions">' +
                '<button type="button" data-card-act="prev">上一处</button>' +
                '<button type="button" data-card-act="next">下一处</button>' +
                (isItemLocatable(cur) ? '<button type="button" data-card-act="locate">定位当前</button>' : '') +
                '<button type="button" data-card-act="copy-el">复制元素</button>' +
                '<button type="button" data-card-act="copy-selector">复制选择器</button>' +
                '<button type="button" data-card-act="copy-issue">复制问题</button>' +
                '<button type="button" data-card-act="copy-ai">复制给 AI</button>' +
            '</div>';
        } else {
            html += '<div class="wsa-float-body">未发现问题项。可点击「展开面板」查看通过的规则详情，或调整筛选条件。</div>' +
                '<div class="wsa-float-actions"><button type="button" data-card-act="expand">查看结果</button></div>';
        }
        html += '<div class="wsa-float-msg"></div>';
        card.innerHTML = html;
    }

    function formatFindingText(f) {
        var t = f.target || {};
        var lines = [
            '[' + (LEVEL_LABELS[f.level] || f.level) + '] ' + f.title,
            '规则ID: ' + f.ruleId,
            '页面: ' + cleanDisplayUrl(window.location.href) + '（口径: ' + (runtime.lastReport && runtime.lastReport.mode === 'cold' ? '冷加载' : '即时') + '/' + (runtime.fpcMode === 'hit' ? '访客' : '穿章') + '）',
            t.selector ? '选择器: ' + t.selector : '',
            t.template && t.template.path ? '来源模板: ' + t.template.path : '',
            '实测证据: ' + f.evidence
        ].filter(Boolean);
        if (t.htmlSnippet) lines.push('元素片段:\n```html\n' + t.htmlSnippet + '\n```');
        if (f.advice) lines.push('修复建议: ' + f.advice);
        return lines.join('\n');
    }

    function copyCurrent(kind) {
        var item = runtime.cardItems[runtime.cardIndex];
        if (!item) { setCardMessage('当前无可复制的问题项'); return; }
        var text = '';
        if (kind === 'el') {
            text = item.target && item.target.htmlSnippet ? item.target.htmlSnippet : (item.target && item.target.selector) || '';
        } else if (kind === 'selector') {
            text = (item.target && item.target.selector) || item.evidence;
        } else {
            text = formatFindingText(item);
        }
        runtime.ctx.copy(text).then(function (ok) {
            setCardMessage(ok ? '已复制到剪贴板' : '复制失败（剪贴板权限受限）');
        });
    }

    function copyAiList(items) {
        var list = items || runtime.findings;
        var s = runtime.lastReport ? runtime.lastReport.summary : {};
        var header = [
            '# 页面速度与规范体检问题清单（Weline 速度体检）',
            '- 页面: ' + cleanDisplayUrl(window.location.href),
            '- 口径: ' + (runtime.lastReport && runtime.lastReport.mode === 'cold' ? '冷加载复测' : '即时体检') + ' / ' + (runtime.fpcMode === 'hit' ? '访客 FPC 口径' : '穿章穿透口径') + '（未模拟手机 CPU/网络节流）',
            '- 规则通过率: ' + (s.passRate != null ? s.passRate + '%' : '—') + '，共 ' + list.length + ' 条待处理问题',
            '',
            '请根据每条问题的选择器、元素片段、模板来源和修复建议逐条修复源码模板或资源引用。'
        ].join('\n');
        var body = list.map(function (f, i) {
            return '\n---\n## ' + (i + 1) + '. ' + formatFindingText(f);
        }).join('\n');
        var payload = header + '\n' + body;
        runtime.ctx.copy(payload).then(function (ok) {
            setCardMessage(ok ? '已复制 ' + list.length + ' 条问题的 AI 修复清单' : '复制失败');
            runtime.ctx.notify(ok ? '已复制 AI 修复清单到剪贴板' : '剪贴板不可用', ok ? 'success' : 'warn');
        });
    }

    // 「显示全部问题编号角标」辅助（可选增强）
    function clearBadges() {
        runtime.badgeNodes.forEach(function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
        runtime.badgeNodes = [];
        runtime.badgesVisible = false;
    }

    // ---------- 冷加载刷新 ----------
    async function startColdReload() {
        var fpcSelect = runtime.root.querySelector('[data-wsa="cache-mode"]');
        var fpcMode = fpcSelect ? fpcSelect.value : 'hit';
        runtime.fpcMode = fpcMode;
        var ctx = runtime.ctx;

        var u = new URL(window.location.href);
        u.hash = '';
        if (fpcMode === 'hit') {
            u.searchParams.delete('w_fpc_pierce');
        } else {
            var pierce = window.WelinePanelBoot && window.WelinePanelBoot.getPierce ? window.WelinePanelBoot.getPierce() : '';
            if (pierce) u.searchParams.set('w_fpc_pierce', pierce);
        }

        // 服务端下发 Set-Cookie 关闭 HttpOnly trace/tpl-perf Cookie，并级联清理目标页 FPC 各编码变体缓存叶
        // （避免冷加载命中升级前不含引子的旧缓存 HTML 导致无法自动回收结果）
        await ctx.query('prepareColdRun', { targetUrl: u.toString() }).catch(function () { return null; });
        // 若模板来源标记开启（自身带穿章 Cookie 会穿透 FPC），访客口径下先关闭
        if (fpcMode === 'hit' && document.querySelector('script[data-weline-template-inspector]') && window.WelinePanelProviderCall) {
            try { await window.WelinePanelProviderCall('template_inspector', 'stop', {}); } catch (e) {}
        }

        sessionRemove(COLD_METRICS_KEY);
        sessionSet(COLD_RUN_KEY, JSON.stringify({
            nonce: String(Date.now()) + '-' + Math.random().toString(36).slice(2, 8),
            fpcMode: fpcMode,
            expectedPath: u.pathname,
            startedAt: Date.now()
        }));
        sessionSet('weline_panel_active_tab', 'speed-audit');

        ctx.collapse();
        window.setTimeout(function () {
            window.location.assign(u.toString());
        }, 120);
    }

    // ---------- Tab 生命周期 ----------
    function mount(root, ctx) {
        runtime.ctx = ctx;
        runtime.root = root;
        root.innerHTML =
            '<div class="wsa-wrap">' +
                '<div class="wsa-toolbar">' +
                    '<div class="wsa-page-info">' +
                        '<div class="wsa-page-url">' + escapeHtml(cleanDisplayUrl(window.location.href)) + '</div>' +
                        '<div class="wsa-sub-hint">视口 ' + window.innerWidth + '×' + window.innerHeight + ' · 实测指标（浏览器真实运行值，未模拟手机 CPU/网络节流） · 点击开始测试后自动收起面板，右下角出小浮卡逐条定位复制</div>' +
                    '</div>' +
                    '<select class="wsa-select" data-wsa="cache-mode" title="冷加载复测的缓存口径">' +
                        '<option value="hit">冷加载口径：访客缓存态 (URL 去穿章)</option>' +
                        '<option value="pierce">冷加载口径：穿章穿透源站态 (URL 带穿章)</option>' +
                    '</select>' +
                    '<button type="button" class="wsa-btn is-primary" data-wsa-btn="1" data-wsa-act="instant">开始测试（自动收起面板）</button>' +
                    '<button type="button" class="wsa-btn is-dark" data-wsa-btn="1" data-wsa-act="cold">冷加载刷新复测</button>' +
                '</div>' +
                '<div class="wsa-status" data-wsa="status" role="status" aria-live="polite">准备就绪。规则由各模块 Provider 提供（图片、JS/CSS 阻塞、Web Vitals、服务端口径）。</div>' +
                '<div class="wsa-metrics" data-wsa="metrics"></div>' +
                '<div data-wsa="results"></div>' +
            '</div>';

        if (!sessionGet(COLD_RUN_KEY)) {
            // 不在冷加载测速期间自动开始，保持安静
        }

        root.addEventListener('click', function (e) {
            var el = e.target && e.target.closest ? e.target.closest('button') : null;
            if (!el) return;
            var act = el.getAttribute('data-wsa-act');
            if (act === 'instant') {
                t0Audit = performance.now();
                ctx.collapse();
                ctx.clearHighlight && ctx.clearHighlight();
                window.setTimeout(function () { runAudit('instant').catch(function (err) { ctx.notify('测试失败: ' + (err && err.message || err), 'error'); }); }, 60);
            } else if (act === 'cold') {
                startColdReload().catch(function (err) {
                    root.querySelector('[data-wsa="status"]').textContent = '冷加载准备失败：' + (err && err.message || err);
                });
            } else if (act === 'float-card') {
                showFloatingCard(currentFilteredFindings());
            }
            if (el.getAttribute('data-wsa-filter')) {
                runtime.filter = el.getAttribute('data-wsa-filter');
                renderResultList();
            }
            var locateId = el.getAttribute('data-wsa-locate');
            if (locateId) {
                var f = findItemById(locateId);
                if (f) {
                    var elTarget = elementForFinding(f);
                    if (elTarget) ctx.locate(elTarget, { label: f.title + ' · ' + (f.target.selector || '') });
                    else ctx.notify('该元素已不在当前页面中', 'warn');
                }
            }
            var copyElId = el.getAttribute('data-wsa-copy-el');
            if (copyElId) {
                var fe = findItemById(copyElId);
                if (fe) ctx.copy(fe.target && fe.target.htmlSnippet || '').then(function (ok) { ctx.notify(ok ? '已复制元素 HTML' : '复制失败', ok ? 'success' : 'warn'); });
            }
            var copyIssueId = el.getAttribute('data-wsa-copy-issue');
            if (copyIssueId) {
                var fi = findItemById(copyIssueId);
                if (fi) ctx.copy(formatFindingText(fi)).then(function (ok) { ctx.notify(ok ? '已复制问题详情' : '复制失败', ok ? 'success' : 'warn'); });
            }
            var groupId = el.getAttribute('data-wsa-group');
            if (groupId && !el.closest('[data-wsa-group-body]')) {
                var body = root.querySelector('[data-wsa-group-body="' + groupId + '"]');
                if (body) body.hidden = !body.hidden;
            }
        }, { signal: ctx.signal });

        // 若刚完成冷加载刷新：自动合并冻结指标并出结果（不再二次刷新）
        var coldMetricsRaw = sessionGet(COLD_METRICS_KEY);
        if (coldMetricsRaw) {
            var parsed = null;
            try { parsed = JSON.parse(coldMetricsRaw); } catch (e) {}
            sessionRemove(COLD_METRICS_KEY);
            sessionRemove(COLD_RUN_KEY);
            if (parsed && parsed.mode === 'cold') {
                runtime.fpcMode = window.location.search.indexOf('w_fpc_pierce=') !== -1 ? 'pierce' : 'hit';
                var st = root.querySelector('[data-wsa="status"]');
                if (st) st.textContent = '冷加载页面采集完成，正在运行 DOM 规范规则并生成定位报告…';
                t0Audit = performance.now();
                runAudit('cold', { frozenMetrics: parsed, autoLocate: true }).catch(function (err) {
                    if (st) st.textContent = '冷加载结果整理失败：' + (err && err.message || err);
                });
            }
        }

        // 暴露给浏览器脚本/自动化验收的控制句柄
        window.WelineSpeedAudit = {
            startInstant: function (opts) {
                t0Audit = performance.now();
                return runAudit('instant', opts || {});
            },
            startCold: startColdReload,
            getReport: function () { return runtime.lastReport; },
            getCardInfo: function () {
                if (!runtime.cardEl) return null;
                return {
                    visible: true,
                    total: runtime.cardItems.length,
                    index: runtime.cardIndex,
                    text: runtime.cardEl.textContent,
                    rect: runtime.cardEl.getBoundingClientRect().toJSON ? runtime.cardEl.getBoundingClientRect().toJSON() : { top: runtime.cardEl.getBoundingClientRect().top, left: runtime.cardEl.getBoundingClientRect().left }
                };
            },
            next: function () { var b = runtime.cardEl && runtime.cardEl.querySelector('[data-card-act="next"]'); if (b) b.click(); },
            prev: function () { var b = runtime.cardEl && runtime.cardEl.querySelector('[data-card-act="prev"]'); if (b) b.click(); },
            locateCurrent: function () { locateCardItem(runtime.cardIndex, false); },
            copyCurrent: copyCurrent,
            closeCard: function () { closeFloatingCard(true); }
        };

        return Promise.resolve();
    }

    window.WelinePanelRegistry.define(TAB_ID, {
        mount: mount,
        unmount: function () {
            // 面板收起或切换不强制移除已弹出的右下角小浮卡（用户正在页面上逐条定位）；
            // 仅在显式调 closeCard 或 Esc 时关闭。
        },
        report: function () {
            return Promise.resolve(runtime.lastReport || { contractVersion: 'weline-panel-speed/v1', status: 'not-run' });
        }
    });
})(window, document);
