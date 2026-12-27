(function (window, document) {
    'use strict';

    var SECTION_TAB_KEY = 'weline-devtool-wls-section-tab-v1';
    var DEFAULT_PERF_BASE = '/server/test/wls-performance-panel';
    var previousServerAdminRequest = null;
    var bridgeCtx = null;
    var wlsRequestHistory = [];
    var mountedInstances = {};

    function defineTab(tabId, definition) {
        if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === 'function') {
            window.WelinePanelRegistry.define(tabId, definition);
        } else if (typeof window.__WELINE_PANEL_DEFINE__ === 'function') {
            window.__WELINE_PANEL_DEFINE__(tabId, definition);
        }
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function isAborted(state) {
        return !!(state.disposed || (state.ctx && state.ctx.signal && state.ctx.signal.aborted));
    }

    function label(ctx, key, fallback) {
        var labels = (ctx && ctx.labels) || {};
        return labels[key] != null && labels[key] !== '' ? String(labels[key]) : fallback;
    }

    function notify(ctx, message, tone) {
        var text = String(message == null ? '' : message);
        if (!text) {
            return;
        }
        var mappedTone = tone === 'warning' ? 'warn' : (tone || 'info');
        if (ctx && typeof ctx.notify === 'function') {
            try {
                ctx.notify(text, mappedTone);
                return;
            } catch (error) {
                // Fallback to inline status or Weline toast below.
            }
        }
        var ui = window.Weline && window.Weline.UI;
        if (ui && ui.toast) {
            try {
                if (typeof ui.toast.show === 'function') {
                    ui.toast.show(text, { tone: tone || 'info', duration: 4000 });
                    return;
                }
                var fn = ui.toast[mappedTone === 'warn' ? 'warning' : mappedTone];
                if (typeof fn === 'function') {
                    fn(text);
                }
            } catch (ignore) {
            }
        }
    }

    function formatUptime(seconds) {
        var total = parseInt(seconds || '0', 10) || 0;
        if (total < 60) {
            return total + ' 秒';
        }
        if (total < 3600) {
            var m = Math.floor(total / 60);
            var s = total % 60;
            return m + ' 分 ' + s + ' 秒';
        }
        var h = Math.floor(total / 3600);
        var m2 = Math.floor((total % 3600) / 60);
        return h + ' 小时 ' + m2 + ' 分';
    }

    function parseExpect(raw) {
        var source = Array.isArray(raw) ? raw : String(raw || '').split('/');
        var out = [];
        for (var i = 0; i < source.length; i++) {
            var n = parseInt(source[i], 10);
            if (Number.isFinite(n) && n > 0 && out.indexOf(n) === -1) {
                out.push(n);
            }
        }
        return out;
    }

    function resolveDocsLinks(ctx, links) {
        var docs = (links && links.docs) || 'dev/tool/docs';
        return '<div class="wls-doc-links wls-doc-links-centered">' +
            '<a href="' + escapeHtml(docs) + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-circle" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'docsGuide', 'WLS 使用指南')) + '</a>' +
            '<a href="' + escapeHtml(docs) + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-folder" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'docsServer', 'Server 模块文档')) + '</a>' +
            '</div>';
    }

    function getSectionTabs(ctx) {
        return [
            { key: 'runtime', label: label(ctx, 'sectionRuntime', '请求处理'), icon: 'fa-cog' },
            { key: 'workers', label: label(ctx, 'sectionWorkers', 'Worker 分配'), icon: 'fa-circle' },
            { key: 'security', label: label(ctx, 'sectionSecurity', '安全监控'), icon: 'fa-shield' },
            { key: 'links', label: label(ctx, 'sectionLinks', '快速链接'), icon: 'fa-link' },
            { key: 'performance', label: label(ctx, 'sectionPerformance', '性能诊断'), icon: 'fa-line-chart' }
        ];
    }

    function isValidSectionTab(key) {
        return ['runtime', 'workers', 'security', 'links', 'performance'].indexOf(key) !== -1;
    }

    function readSectionTab() {
        try {
            var value = window.localStorage ? window.localStorage.getItem(SECTION_TAB_KEY) : '';
            return isValidSectionTab(value) ? value : 'runtime';
        } catch (error) {
            return 'runtime';
        }
    }

    function saveSectionTab(key) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem(SECTION_TAB_KEY, key);
            }
        } catch (ignore) {
        }
    }

    function renderSectionTabs(ctx, activeTab) {
        var tabs = getSectionTabs(ctx);
        var html = '<div class="wls-subtabs" role="tablist" aria-label="WLS 服务内容">';
        tabs.forEach(function (item) {
            html += '<button type="button" class="wls-subtab" role="tab" data-wls-action="switch-wls-section-tab" data-wls-section-tab="' +
                item.key + '" aria-selected="' + (item.key === activeTab ? 'true' : 'false') + '">' +
                '<i class="fa ' + item.icon + '" aria-hidden="true"></i> ' + escapeHtml(item.label) + '</button>';
        });
        return html + '</div>';
    }

    function paneAttrs(tab, activeTab) {
        return ' data-wls-section-panel="' + tab + '"' + (tab === activeTab ? '' : ' hidden');
    }

    function renderPerformanceSection(ctx, activeTab, tabbed) {
        var cls = 'wls-section wls-section--performance' + (tabbed ? ' wls-tab-pane' : '');
        var attrs = tabbed ? paneAttrs('performance', activeTab) : '';
        return '<div class="' + cls + '" data-wls-section-block="performance"' + attrs + '>' +
            '<div class="wls-section-title"><i class="fa fa-line-chart" aria-hidden="true"></i> ' +
            escapeHtml(label(ctx, 'perfTitle', 'WLS 性能诊断')) + '</div>' +
            '<div data-wls-performance-summary class="wls-summary-bar">' +
            escapeHtml(label(ctx, 'perfWaiting', '等待加载性能快照...')) + '</div>' +
            '<div class="wls-doc-links">' +
            '<button type="button" data-wls-action="load-performance-summary" class="wls-doc-link"><i class="fa fa-refresh" aria-hidden="true"></i> ' +
            escapeHtml(label(ctx, 'refreshSummary', '刷新快照')) + '</button>' +
            '<button type="button" data-wls-action="publish-performance-report" class="wls-doc-link"><i class="fa fa-code" aria-hidden="true"></i> ' +
            escapeHtml(label(ctx, 'publishReport', '发布 AI 报告')) + '</button>' +
            '<button type="button" data-wls-action="mount-performance-diagnostics" class="wls-doc-link"><i class="fa fa-line-chart" aria-hidden="true"></i> ' +
            escapeHtml(label(ctx, 'refreshDetail', '刷新明细')) + '</button>' +
            '</div>' +
            '<div id="weline-panel-wls-diagnostics" data-wls-diagnostics class="wls-panel">' +
            '<div class="wls-loading">' + escapeHtml(label(ctx, 'perfDetailWaiting', '等待加载 WLS 性能明细...')) + '</div>' +
            '</div></div>';
    }

    function buildWlsBodyHtml(state, info) {
        var ctx = state.ctx;
        var isWls = info.isWls === true;
        var isRestricted = info.isWls === 'restricted';
        var activeTab = state.activeSectionTab;
        var links = state.links || {};
        var html = '';

        if (isRestricted) {
            html += '<div class="wls-no-data"><i class="fa fa-server" aria-hidden="true"></i><p><strong>' +
                escapeHtml(label(ctx, 'restrictedTitle', 'WLS 可能正在运行')) + '</strong></p>' +
                '<p class="wls-muted">' + escapeHtml(label(ctx, 'restrictedDesc', '健康检查接口仅允许本机访问。您通过外网或 Nginx 反向代理访问时，此处无法获取详情。')) + '</p>' +
                resolveDocsLinks(ctx, links) + '</div>';
        } else if (!isWls) {
            html += '<div class="wls-no-data"><i class="fa fa-server" aria-hidden="true"></i><p><strong>' +
                escapeHtml(label(ctx, 'notWlsTitle', '未检测到 WLS 服务')) + '</strong></p>' +
                '<p class="wls-muted">' + escapeHtml(label(ctx, 'notWlsDesc', '当前页面可能由 Apache/Nginx 或 PHP 内置服务器提供')) + '</p>' +
                resolveDocsLinks(ctx, links) + '</div>';
        } else {
            var workerLabel = info.workerId ? ('Worker #' + escapeHtml(info.workerId)) : escapeHtml(label(ctx, 'currentRequest', '当前请求'));
            html += renderSectionTabs(ctx, activeTab);

            html += '<div class="wls-section wls-section--runtime wls-tab-pane"' + paneAttrs('runtime', activeTab) + '>' +
                '<div class="wls-section-title"><i class="fa fa-cog" aria-hidden="true"></i> ' +
                escapeHtml(label(ctx, 'runtimeTitle', '当前请求处理信息')) + '</div>' +
                '<div class="wls-worker-card current"><div class="wls-worker-header"><div class="wls-worker-id">' + workerLabel +
                '</div><span class="wls-running-tag">' + escapeHtml(label(ctx, 'running', '● 运行中')) + '</span></div>' +
                '<div class="wls-worker-stats">' +
                statItem(label(ctx, 'port', '端口'), info.workerPort || '-', true) +
                statItem('PID', info.workerPid || '-', false) +
                statItem(label(ctx, 'instance', '实例'), info.instance || 'default', false) +
                statItem(label(ctx, 'requestCount', '已处理请求'), info.requestCount || '0', false) +
                statItem(label(ctx, 'connections', '当前连接'), info.connections != null && info.connections !== '' ? info.connections : '0', false) +
                statItem(label(ctx, 'activeRequests', '活跃请求'), info.activeRequests != null && info.activeRequests !== '' ? info.activeRequests : '0', false) +
                statItem(label(ctx, 'memory', '内存使用'), (info.memory != null ? info.memory : '-') + ' MB', false) +
                statItem(label(ctx, 'uptime', '运行时间'), formatUptime(info.uptime || 0), false) +
                '</div></div></div>';

            html += '<div class="wls-section wls-section--workers wls-tab-pane"' + paneAttrs('workers', activeTab) + '>' +
                '<div class="wls-section-title"><i class="fa fa-circle" aria-hidden="true"></i> ' +
                escapeHtml(label(ctx, 'workersTitle', '各 Worker 分配次数')) + '</div>';
            if (wlsRequestHistory.length > 0) {
                var workerStats = {};
                wlsRequestHistory.forEach(function (r) {
                    var k = String(r.workerId);
                    workerStats[k] = (workerStats[k] || 0) + 1;
                });
                var workerIds = Object.keys(workerStats).sort(function (a, b) { return Number(a) - Number(b); });
                html += '<div class="wls-worker-blocks">';
                workerIds.forEach(function (wid) {
                    var count = workerStats[wid];
                    var isCurrent = String(wid) === String(info.workerId);
                    html += '<div class="wls-worker-block' + (isCurrent ? ' current' : '') + '" title="Worker #' + escapeHtml(wid) + '">' +
                        '<div class="wls-block-id">#' + escapeHtml(wid) + '</div>' +
                        '<div class="wls-block-count">' + count + '</div>' +
                        '<div class="wls-block-label">次</div></div>';
                });
                html += '</div>';
                html += '<div class="wls-summary-bar">请求已分发到 ' + workerIds.length + ' 个 Worker，共 ' + wlsRequestHistory.length + ' 次</div>';
                html += '<div class="wls-section-title"><i class="fa fa-clock-o" aria-hidden="true"></i> ' +
                    escapeHtml(label(ctx, 'recentRequests', '最近请求')) + '</div><div class="wls-request-history">';
                wlsRequestHistory.slice(-5).reverse().forEach(function (r) {
                    html += '<div class="wls-request-item"><span class="worker-info">Worker #' + escapeHtml(r.workerId) +
                        ' (端口: ' + escapeHtml(r.workerPort || '-') + ')</span><span class="time-info">' +
                        escapeHtml(new Date(r.timestamp).toLocaleTimeString()) + '</span></div>';
                });
                html += '</div>';
            } else {
                html += '<p class="wls-muted">' + escapeHtml(label(ctx, 'workerHint', '刷新页面或点击「刷新」多次，即可看到各 Worker 被分配的次数。')) + '</p>';
            }
            html += '</div>';

            html += '<div class="wls-section wls-section--security wls-tab-pane"' + paneAttrs('security', activeTab) + '>' +
                '<div class="wls-section-title"><span class="wls-section-title__label">' +
                '<i class="fa fa-shield" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'sectionSecurity', '安全监控')) +
                '</span><span class="wls-section-title__actions">' +
                '<button type="button" data-wls-action="refresh-attack-stats" class="wls-section-refresh" title="' +
                escapeHtml(label(ctx, 'refreshAttack', '刷新攻击统计')) + '" aria-label="' +
                escapeHtml(label(ctx, 'refreshAttack', '刷新攻击统计')) + '">' +
                '<i class="fa fa-refresh" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'refresh', '刷新')) + '</button>' +
                '</span></div><div data-wls-attack-stats class="wls-attack-stats"><p class="wls-muted">加载中...</p></div></div>';

            var origin = window.location.origin || '';
            html += '<div class="wls-section wls-section--links wls-tab-pane"' + paneAttrs('links', activeTab) + '>' +
                '<div class="wls-section-title"><i class="fa fa-link" aria-hidden="true"></i> ' +
                escapeHtml(label(ctx, 'sectionLinks', '快速链接')) + '</div><div class="wls-doc-links">' +
                '<a href="' + escapeHtml(links.docs || 'dev/tool/docs') + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-circle" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'docsGuide', 'WLS 使用指南')) + '</a>' +
                '<a href="' + escapeHtml(links.docs || 'dev/tool/docs') + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-folder" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'docsServer', 'Server 模块文档')) + '</a>' +
                '<a href="' + escapeHtml(origin + '/_wls/health') + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-heartbeat" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'healthUrlLabel', '健康检查')) + '</a>' +
                '<button type="button" class="wls-doc-link" data-wls-action="set-health-allow-cookie"><i class="fa fa-unlock" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'healthAllowCookie', '放行健康检查（开发模式）')) + '</button>' +
                '<a href="' + escapeHtml(links.monitor || 'server/backend/server-monitor') + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-th" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'monitorPanel', '监控面板')) + '</a>' +
                '<a href="' + escapeHtml(links.attackLog || 'server/backend/server-monitor/attack-log') + '" target="_blank" rel="noopener" class="wls-doc-link"><i class="fa fa-shield" aria-hidden="true"></i> ' + escapeHtml(label(ctx, 'attackLog', '攻击日志')) + '</a>' +
                '</div></div>';
        }

        html += renderPerformanceSection(ctx, activeTab, isWls);
        return html;
    }

    function statItem(labelText, value, highlight) {
        return '<div class="wls-stat-item"><span class="wls-stat-label">' + escapeHtml(labelText) +
            '</span><span class="wls-stat-value' + (highlight ? ' highlight' : '') + '">' + escapeHtml(value) + '</span></div>';
    }

    function resolvePerfUrls(state) {
        var assets = state.assets || {};
        return {
            js: String(assets.performanceJs || '/Weline/Server/view/statics/wls-performance-panel/panel.js'),
            css: String(assets.performanceCss || '/Weline/Server/view/statics/wls-performance-panel/panel.css')
        };
    }

    function syncWlsGlobalConfig(state) {
        var base = window.__WELINE_PANEL_WLS_CONFIG__ && typeof window.__WELINE_PANEL_WLS_CONFIG__ === 'object'
            ? window.__WELINE_PANEL_WLS_CONFIG__ : {};
        var next = {};
        Object.keys(base).forEach(function (k) { next[k] = base[k]; });
        next.requestId = state.requestId || window.__WELINE_REQUEST_ID__ || base.requestId || '';
        next.mountSelector = '#weline-panel-wls-diagnostics';
        next.endpointUrl = DEFAULT_PERF_BASE;
        next.performanceEndpointUrl = DEFAULT_PERF_BASE;
        window.__WELINE_PANEL_WLS_CONFIG__ = next;
    }

    function jsonLikeResponse(payload) {
        var failed = !!(payload && payload.success === false);
        return {
            ok: !failed,
            status: failed ? 400 : 200,
            json: function () { return Promise.resolve(payload); },
            text: function () { return Promise.resolve(JSON.stringify(payload || {})); }
        };
    }

    function activeBridgeContext() {
        if (bridgeCtx && !(bridgeCtx.signal && bridgeCtx.signal.aborted)) {
            return bridgeCtx;
        }
        var mounted = mountedInstances.wls;
        if (mounted && !mounted.disposed && mounted.ctx && !(mounted.ctx.signal && mounted.ctx.signal.aborted)) {
            return mounted.ctx;
        }
        return null;
    }

    function handleBridgedPerfCall(url) {
        var ctx = activeBridgeContext();
        if (!ctx) {
            return Promise.reject(new Error('WLS 面板当前未激活'));
        }
        var op = '';
        var params = {};
        try {
            var u = new URL(String(url || ''), window.location.origin);
            if (/\/_wls\//i.test(u.pathname)) {
                return ctx.query('runtime', { window_sec: 300 }).then(function (res) {
                    var healthData = (res && res.health && res.health.data) || { status: 'unknown' };
                    return jsonLikeResponse(healthData);
                });
            }
            var marker = 'wls-performance-panel';
            var idx = u.pathname.indexOf(marker);
            var rest = idx !== -1 ? u.pathname.slice(idx + marker.length).replace(/^\/+|\/+$/g, '') : '';
            var map = {
                'summary': 'summary',
                'requests': 'requests',
                'request-detail': 'requestDetail',
                'services': 'services',
                'clear': 'clear'
            };
            op = map[rest] || (rest === '' ? 'summary' : rest);
            u.searchParams.forEach(function (value, key) {
                if (key !== '_' && key !== 'w_fpc_pierce') {
                    params[key] = value;
                }
            });
        } catch (error) {
            return Promise.reject(error);
        }
        if (params.op) {
            delete params.op;
        }
        return ctx.query(op, params).then(function (result) {
            return jsonLikeResponse(result);
        });
    }

    function installPerfRequestBridge(ctx) {
        bridgeCtx = ctx;
        var W = window.Weline = window.Weline || {};
        if (W.serverAdminRequest !== handleBridgedPerfCall) {
            previousServerAdminRequest = typeof W.serverAdminRequest === 'function' ? W.serverAdminRequest : previousServerAdminRequest;
            W.serverAdminRequest = handleBridgedPerfCall;
        }
    }

    function restorePerfRequestBridge(ctx) {
        if (bridgeCtx === ctx) {
            bridgeCtx = null;
        }
        var mounted = mountedInstances.wls;
        if (mounted && mounted.ctx !== ctx && !mounted.disposed) {
            return;
        }
        var W = window.Weline || {};
        if (W.serverAdminRequest === handleBridgedPerfCall) {
            if (previousServerAdminRequest) {
                W.serverAdminRequest = previousServerAdminRequest;
            } else {
                try { delete W.serverAdminRequest; } catch (ignore) { W.serverAdminRequest = undefined; }
            }
        }
        previousServerAdminRequest = null;
    }

    function ensureWlsPerformanceAgent(ctx, assets, requestId) {
        var jsUrl = (assets && assets.performanceJs) || '/Weline/Server/view/statics/wls-performance-panel/panel.js';
        var cssUrl = (assets && assets.performanceCss) || '/Weline/Server/view/statics/wls-performance-panel/panel.css';
        if (typeof ctx.loadAsset !== 'function') {
            return Promise.reject(new Error('ctx.loadAsset 不可用'));
        }
        return ctx.loadAsset({ js: jsUrl, css: cssUrl }).then(function () {
            installPerfRequestBridge(ctx);
            window.__WELINE_PANEL_WLS_CONFIG__ = Object.assign({}, window.__WELINE_PANEL_WLS_CONFIG__ || {}, {
                requestId: requestId || window.__WELINE_REQUEST_ID__ || '',
                mountSelector: '#weline-panel-wls-diagnostics',
                endpointUrl: DEFAULT_PERF_BASE,
                performanceEndpointUrl: DEFAULT_PERF_BASE
            });
            var agent = window.__WELINE_PANEL_WLS_AGENT__;
            if (!agent) {
                throw new Error('WLS 性能面板 API 未注册');
            }
            return agent;
        });
    }

    function getWlsPanelReport(ctx, state, options) {
        var opts = Object.assign({ refresh: true, limit: 80, updateState: false }, options || {});
        var assets = state ? state.assets : null;
        var requestId = (state && state.requestId) || window.__WELINE_REQUEST_ID__ || '';
        return ensureWlsPerformanceAgent(ctx, assets, requestId).then(function (agent) {
            if (!agent || typeof agent.report !== 'function') {
                throw new Error('WLS 性能报告接口不可用');
            }
            return agent.report(opts);
        }).then(function (report) {
            var output = Object.assign({}, report || {});
            output.contractVersion = 'weline-panel-wls/v1';
            output.command = 'weline-panel:wls';
            return output;
        });
    }

    function setPerformanceStatus(state, message) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var node = state.root.querySelector('[data-wls-performance-summary]');
        if (node) {
            node.textContent = String(message || '');
        }
    }

    function loadWlsPerformanceSummary(state, force) {
        if (isAborted(state) || !state.root) {
            return Promise.resolve(null);
        }
        var node = state.root.querySelector('[data-wls-performance-summary]');
        if (!node) {
            return Promise.resolve(null);
        }
        if (!force && node.getAttribute('data-loaded') === '1') {
            return Promise.resolve(null);
        }
        setPerformanceStatus(state, label(state.ctx, 'perfLoading', '正在加载 WLS 性能快照...'));
        return getWlsPanelReport(state.ctx, state, { refresh: true, limit: 20 }).then(function (report) {
            if (isAborted(state) || !node) {
                return report;
            }
            var summary = report.summary || {};
            var requests = report.requests || {};
            var bottlenecks = report.bottlenecks || {};
            var slow = Array.isArray(bottlenecks.slowRequests) ? bottlenecks.slowRequests[0] : null;
            var text = '请求 ' + (summary.request_count || requests.total || 0)
                + '，平均 ' + Number(summary.avg_ms || 0).toFixed(2) + ' ms'
                + '，P95 ' + Number(summary.p95_ms || 0).toFixed(2) + ' ms';
            if (slow && slow.uri) {
                text += '，最慢 ' + slow.uri + ' ' + Number(slow.total_ms || 0).toFixed(2) + ' ms';
            }
            node.textContent = text;
            node.setAttribute('data-loaded', '1');
            return report;
        }).catch(function (error) {
            setPerformanceStatus(state, (error && error.message) || 'WLS 性能快照加载失败');
            return null;
        });
    }

    function mountWlsPerformanceDiagnostics(state) {
        if (isAborted(state) || !state.root) {
            return Promise.resolve(null);
        }
        var target = state.root.querySelector('[data-wls-diagnostics]');
        if (!target) {
            return Promise.resolve(null);
        }
        target.innerHTML = '<div class="wls-loading">' + escapeHtml(label(state.ctx, 'perfDetailLoading', '正在加载 WLS 性能明细...')) + '</div>';
        return ensureWlsPerformanceAgent(state.ctx, state.assets, state.requestId).then(function (agent) {
            if (isAborted(state)) {
                return null;
            }
            if (typeof agent.mount !== 'function') {
                throw new Error('WLS 性能诊断内嵌接口不可用');
            }
            return agent.mount(target, { requestId: state.requestId || window.__WELINE_REQUEST_ID__ || '' });
        }).catch(function (error) {
            if (!isAborted(state)) {
                target.innerHTML = '<div class="wls-error">' + escapeHtml((error && error.message) || label(state.ctx, 'perfDetailFail', 'WLS 性能诊断加载失败')) + '</div>';
            }
            return null;
        });
    }

    function publishWlsPanelReport(state, trigger) {
        if (isAborted(state)) {
            return;
        }
        var ctx = state.ctx;
        if (trigger) {
            trigger.disabled = true;
        }
        var promise;
        if (window.WelinePanel && typeof window.WelinePanel.publish === 'function') {
            promise = window.WelinePanel.publish({ tabs: ['wls'], refresh: true, limit: 80 });
        } else {
            promise = getWlsPanelReport(ctx, state, { refresh: true, limit: 80 }).then(function (report) {
                window.__WELINE_PANEL_WLS_REPORT__ = report;
                window.__WELINE_PANEL_REPORT__ = Object.assign({}, window.__WELINE_PANEL_REPORT__ || {}, { wls: report });
                var node = document.querySelector('script#weline-panel-report');
                if (!node) {
                    node = document.createElement('script');
                    node.type = 'application/json';
                    node.id = 'weline-panel-report';
                    document.head.appendChild(node);
                }
                node.textContent = JSON.stringify(window.__WELINE_PANEL_REPORT__);
                return report;
            });
        }
        Promise.resolve(promise).then(function () {
            if (isAborted(state)) {
                return;
            }
            var msg = label(ctx, 'reportPublished', 'AI 报告已写入 window.__WELINE_PANEL_REPORT__ 和 script#weline-panel-report');
            setPerformanceStatus(state, msg);
            notify(ctx, msg, 'success');
        }).catch(function (error) {
            if (!isAborted(state)) {
                var msg = (error && error.message) || 'AI 报告发布失败';
                setPerformanceStatus(state, msg);
                notify(ctx, msg, 'error');
            }
        }).then(function () {
            if (trigger) {
                trigger.disabled = false;
            }
        });
    }

    function activateSectionTab(state, tab) {
        var active = isValidSectionTab(tab) ? tab : 'runtime';
        state.activeSectionTab = active;
        saveSectionTab(active);
        if (!state.root) {
            return;
        }
        var buttons = state.root.querySelectorAll('[data-wls-section-tab]');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-selected', buttons[i].getAttribute('data-wls-section-tab') === active ? 'true' : 'false');
        }
        var panels = state.root.querySelectorAll('[data-wls-section-panel]');
        for (var j = 0; j < panels.length; j++) {
            if (panels[j].getAttribute('data-wls-section-panel') === active) {
                panels[j].removeAttribute('hidden');
            } else {
                panels[j].setAttribute('hidden', 'hidden');
            }
        }
        if (active === 'security') {
            loadAttackStats(state);
        }
    }

    function loadAttackStats(state) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var container = state.root.querySelector('[data-wls-attack-stats]');
        if (!container) {
            return;
        }
        var ctx = state.ctx;
        var seq = ++state.attackSeq;
        container.innerHTML = '<p class="wls-muted">加载中...</p>';
        ctx.query('attackStats', { days: 7 }).then(function (result) {
            if (isAborted(state) || seq !== state.attackSeq) {
                return;
            }
            if (!result || result.success === false) {
                container.innerHTML = '<div class="wls-error">' + escapeHtml((result && (result.message || result.msg)) || label(ctx, 'loadFail', '加载失败')) + '</div>';
                return;
            }
            var data = result.data || {};
            var html = '<div class="wls-attack-summary">' +
                '<div class="wls-stat-item"><span class="wls-stat-label">' + escapeHtml(label(ctx, 'totalAttacks', '总攻击')) + '</span><span class="wls-stat-value wls-attack-total">' + escapeHtml(data.total_attacks || 0) + '</span></div>' +
                '<div class="wls-stat-item"><span class="wls-stat-label">' + escapeHtml(label(ctx, 'blockedAttacks', '已拦截')) + '</span><span class="wls-stat-value wls-attack-blocked">' + escapeHtml(data.blocked_attacks || 0) + '</span></div>' +
                '<div class="wls-stat-item"><span class="wls-stat-label">' + escapeHtml(label(ctx, 'cdnNotifications', 'CDN通知')) + '</span><span class="wls-stat-value">' + escapeHtml(data.cdn_notifications || 0) + '</span></div></div>';

            if (data.by_type && typeof data.by_type === 'object') {
                var typeKeys = Object.keys(data.by_type);
                if (typeKeys.length > 0) {
                    var types = typeKeys.map(function (t) { return t + '(' + data.by_type[t] + ')'; });
                    html += '<div class="wls-attack-meta">' + escapeHtml(label(ctx, 'byType', '按类型')) + ': ' + escapeHtml(types.join(', ')) + '</div>';
                }
            }
            if (data.top_ips && typeof data.top_ips === 'object') {
                var ipKeys = Object.keys(data.top_ips).slice(0, 3);
                if (ipKeys.length > 0) {
                    var ips = ipKeys.map(function (ip) { return ip + '(' + data.top_ips[ip] + ')'; });
                    html += '<div class="wls-attack-meta">Top IP: ' + escapeHtml(ips.join(', ')) + '</div>';
                }
            }
            var warnings = Array.isArray(data.scan_warnings) ? data.scan_warnings : [];
            if (warnings.length > 0) {
                html += '<div class="wls-scan-warnings"><div class="wls-scan-warnings-title">' +
                    escapeHtml(label(ctx, 'scanWarnings', '扫描特征警告')) + '</div>';
                warnings.forEach(function (w) {
                    if (!w || typeof w !== 'object') {
                        return;
                    }
                    var sev = String(w.severity || 'warning');
                    var sevClass = sev === 'danger' ? 'is-danger' : (sev === 'info' ? 'is-info' : 'is-warning');
                    html += '<div class="wls-scan-warning ' + sevClass + '"><strong>' + escapeHtml(w.title || '') + '</strong>' +
                        (w.count ? ' <span>(' + escapeHtml(w.count) + ')</span>' : '') +
                        '<div class="wls-scan-warning-message">' + escapeHtml(w.message || '') + '</div></div>';
                });
                html += '</div>';
            }
            container.innerHTML = html;
        }).catch(function (error) {
            if (isAborted(state) || seq !== state.attackSeq) {
                return;
            }
            container.innerHTML = '<div class="wls-error">' + escapeHtml((error && error.message) || label(ctx, 'loadFail', '加载失败')) + '</div>';
        });
    }

    function loadWlsContent(state) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var ctx = state.ctx;
        var bodyEl = state.root.querySelector('[data-wls-body]');
        if (!bodyEl) {
            return;
        }
        var seq = ++state.loadSeq;
        bodyEl.innerHTML = '<div class="dev-tool-loading">' + escapeHtml(label(ctx, 'loading', '检测 WLS 服务...')) + '</div>';

        ctx.query('runtime', { window_sec: 300 }).then(function (res) {
            if (isAborted(state) || seq !== state.loadSeq) {
                return;
            }
            if (!res || res.success === false) {
                bodyEl.innerHTML = '<div class="wls-error">' + escapeHtml((res && res.message) || label(ctx, 'detectError', '检测 WLS 服务时发生错误')) + '</div>';
                return;
            }
            var info = res.info || { isWls: false };
            state.links = res.links || {};
            state.assets = res.assets || {};
            state.requestId = res.requestId || '';
            syncWlsGlobalConfig(state);

            if (info.isWls === true && info.workerId) {
                wlsRequestHistory.push({ workerId: info.workerId, workerPort: info.workerPort, timestamp: Date.now() });
                if (wlsRequestHistory.length > 20) {
                    wlsRequestHistory.shift();
                }
            }

            bodyEl.innerHTML = '<div class="wls-stats">' + buildWlsBodyHtml(state, info) + '</div>';
            loadWlsPerformanceSummary(state, false);
            mountWlsPerformanceDiagnostics(state);
            if (state.activeSectionTab === 'security') {
                loadAttackStats(state);
            }
        }).catch(function (error) {
            if (isAborted(state) || seq !== state.loadSeq) {
                return;
            }
            bodyEl.innerHTML = '<div class="wls-error">' + escapeHtml((error && error.message) || label(ctx, 'detectError', '检测 WLS 服务时发生错误')) + '</div>';
        });
    }

    function mountWls(root, ctx) {
        cleanupInstance('wls', 'remount');
        var state = {
            id: 'wls',
            root: root,
            ctx: ctx,
            disposed: false,
            loadSeq: 0,
            attackSeq: 0,
            activeSectionTab: readSectionTab(),
            links: {},
            assets: {},
            requestId: ''
        };
        root.innerHTML = '<div class="wls-root">' +
            '<div class="wls-toolbar"><i class="fa fa-server" aria-hidden="true"></i>' +
            '<span class="wls-toolbar-title">' + escapeHtml(label(ctx, 'heading', 'WLS (Weline Server) 服务与性能诊断')) + '</span>' +
            '<button type="button" data-wls-action="refresh-wls" class="wls-btn"><i class="fa fa-refresh" aria-hidden="true"></i> ' +
            escapeHtml(label(ctx, 'refresh', '刷新')) + '</button></div>' +
            '<div data-wls-body></div></div>';

        var onClick = function (event) {
            var target = event.target && event.target.closest ? event.target.closest('[data-wls-action]') : null;
            if (!target || !root.contains(target)) {
                return;
            }
            var action = target.getAttribute('data-wls-action');
            if (action === 'refresh-wls') {
                loadWlsContent(state);
            } else if (action === 'switch-wls-section-tab') {
                activateSectionTab(state, target.getAttribute('data-wls-section-tab') || 'runtime');
            } else if (action === 'refresh-attack-stats' || action === 'load-attack-stats') {
                loadAttackStats(state);
            } else if (action === 'load-performance-summary') {
                loadWlsPerformanceSummary(state, true);
            } else if (action === 'publish-performance-report') {
                publishWlsPanelReport(state, target);
            } else if (action === 'mount-performance-diagnostics') {
                target.disabled = true;
                mountWlsPerformanceDiagnostics(state).then(function () { target.disabled = false; });
            } else if (action === 'set-health-allow-cookie') {
                target.disabled = true;
                ctx.query('healthAllowCookie', {}).then(function (res) {
                    if (isAborted(state)) {
                        return;
                    }
                    var msg = (res && res.message) || (res && res.success ? '' : label(ctx, 'loadFail', '加载失败'));
                    if (msg) {
                        notify(ctx, msg, res && res.success ? 'success' : 'error');
                    }
                    if (res && res.success) {
                        setPerformanceStatus(state, msg);
                    }
                }).catch(function (error) {
                    if (!isAborted(state)) {
                        notify(ctx, (error && error.message) || label(ctx, 'loadFail', '加载失败'), 'error');
                    }
                }).then(function () {
                    target.disabled = false;
                });
            }
        };
        root.addEventListener('click', onClick);

        state.cleanup = function () {
            if (state.disposed) {
                return;
            }
            state.disposed = true;
            root.removeEventListener('click', onClick);
            if (window.__WELINE_PANEL_WLS_AGENT__ && typeof window.__WELINE_PANEL_WLS_AGENT__.close === 'function') {
                try { window.__WELINE_PANEL_WLS_AGENT__.close(); } catch (ignore) {}
            }
            restorePerfRequestBridge(ctx);
        };
        mountedInstances.wls = state;
        if (ctx.signal && typeof ctx.signal.addEventListener === 'function') {
            ctx.signal.addEventListener('abort', function () { cleanupInstance('wls', 'abort'); }, { once: true });
        }

        loadWlsContent(state);
    }

    function reportWls(ctx, options) {
        if (!ctx || typeof ctx.query !== 'function') {
            return Promise.resolve({ contractVersion: 'weline-panel-wls/v1', command: 'weline-panel:wls' });
        }
        var activeState = mountedInstances.wls;
        return getWlsPanelReport(ctx, activeState || null, options || {}).catch(function () {
            return ctx.query('summary', { window_sec: 300 }).then(function (summary) {
                return {
                    contractVersion: 'weline-panel-wls/v1',
                    command: 'weline-panel:wls',
                    summary: summary || {}
                };
            });
        });
    }

    /* ---------------- 安全探针 Tab ---------------- */

    function formatExpires(ts) {
        var n = Number(ts || 0);
        if (!Number.isFinite(n) || n <= 0) {
            return '-';
        }
        try {
            var d = new Date(n * 1000);
            var pad = function (v) { return String(v).padStart(2, '0'); };
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' +
                pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
        } catch (error) {
            return String(n);
        }
    }

    function mountProbes(root, ctx) {
        cleanupInstance('wls-probes', 'remount');
        var state = {
            id: 'wls-probes',
            root: root,
            ctx: ctx,
            disposed: false,
            cards: [],
            groups: [],
            controllers: [],
            session: null,
            liveBanEnabled: false
        };

        root.addEventListener('click', state.onClick = function (event) {
            var actionTarget = event.target && event.target.closest ? event.target.closest('[data-wsp-action]') : null;
            if (!actionTarget || !root.contains(actionTarget)) {
                return;
            }
            var action = actionTarget.getAttribute('data-wsp-action');
            if (action === 'run-all') {
                runAllProbes(state, false);
            } else if (action === 'run-failed') {
                runAllProbes(state, true);
            } else if (action === 'refresh-session') {
                loadProbeSession(state);
            } else if (action === 'unlock') {
                unlockProbeSelf(state, actionTarget);
            } else if (action === 'run-one') {
                var idx = parseInt(actionTarget.getAttribute('data-card-index') || '-1', 10);
                var cs = state.cards[idx];
                if (cs) {
                    runProbeCard(state, cs);
                }
            }
        });

        root.addEventListener('change', state.onChange = function (event) {
            var target = event.target;
            if (!target || !target.hasAttribute('data-wsp-live-ban')) {
                return;
            }
            state.liveBanEnabled = !!target.checked;
            var liveToken = state.session && state.session.live_ban_token;
            if (state.liveBanEnabled && !liveToken) {
                notify(ctx, label(ctx, 'missingLiveToken', '缺少实战封禁凭证，请先点「刷新会话」。'), 'warning');
                target.checked = false;
                state.liveBanEnabled = false;
            }
        });

        state.cleanup = function () {
            if (state.disposed) {
                return;
            }
            state.disposed = true;
            root.removeEventListener('click', state.onClick);
            root.removeEventListener('change', state.onChange);
            state.controllers.slice().forEach(function (controller) {
                try { controller.abort(); } catch (ignore) {}
            });
            state.controllers = [];
        };
        mountedInstances['wls-probes'] = state;
        if (ctx.signal && typeof ctx.signal.addEventListener === 'function') {
            ctx.signal.addEventListener('abort', function () { cleanupInstance('wls-probes', 'abort'); }, { once: true });
        }

        loadProbeSession(state);
    }

    function loadProbeSession(state) {
        if (isAborted(state)) {
            return;
        }
        var root = state.root;
        var ctx = state.ctx;
        root.innerHTML = '<div class="wsp-root" data-wsp-root><div class="dev-tool-loading">' +
            escapeHtml(label(ctx, 'sessionLoading', '加载安全探针会话…')) + '</div></div>';
        ctx.query('probeSession', {}).then(function (res) {
            if (isAborted(state)) {
                return;
            }
            if (!res || res.success === false) {
                root.innerHTML = '<div class="wsp-root" data-wsp-root><div class="wsp-error">' +
                    escapeHtml((res && res.message) || label(ctx, 'loadFail', '加载失败')) +
                    '</div><div class="wsp-actions"><button type="button" class="wsp-btn" data-wsp-action="refresh-session">' +
                    escapeHtml(label(ctx, 'refreshSession', '刷新会话')) + '</button></div></div>';
                return;
            }
            renderProbesSession(state, res);
        }).catch(function (error) {
            if (isAborted(state)) {
                return;
            }
            root.innerHTML = '<div class="wsp-root" data-wsp-root><div class="wsp-error">' +
                escapeHtml((error && error.message) || label(ctx, 'loadFail', '加载失败')) + '</div></div>';
        });
    }

    function renderProbesSession(state, session) {
        var ctx = state.ctx;
        var root = state.root;
        state.session = session;
        state.liveBanEnabled = false;
        state.cards = [];

        var headerName = String(session.header || 'X-Weline-Security-Probe-Token');
        var token = String(session.token || '');
        var clientIp = String(session.client_ip || '-');
        var origin = String(session.origin || window.location.origin || '').replace(/\/+$/, '');
        var cases = Array.isArray(session.cases) ? session.cases : [];
        var groups = [];
        var groupMap = {};

        cases.forEach(function (item) {
            var key = String(item.group || 'other');
            if (!groupMap[key]) {
                groupMap[key] = { key: key, label: String(item.group_label || item.group || key), items: [] };
                groups.push(groupMap[key]);
            }
            groupMap[key].items.push(item);
        });
        state.groups = groups;
        state.origin = origin;
        state.headerName = headerName;
        state.token = token;
        state.liveBanHeader = String(session.live_ban_header || 'X-Weline-Security-Live-Ban-Test');
        state.liveBanToken = String(session.live_ban_token || '');
        state.clientIp = clientIp;

        var cardIndex = 0;
        var groupsHtml = groups.map(function (group, index) {
            var openAttr = index === 0 ? ' open' : '';
            var cardsHtml = group.items.map(function (item) {
                var myIndex = cardIndex++;
                var expect = parseExpect(item.expect_status);
                var expectLabel = expect.length ? expect.join('/') : '-';
                var method = String(item.method || 'GET').toUpperCase();
                var path = String(item.path || '/');
                state.cards.push({
                    item: item,
                    method: method,
                    path: path,
                    expect: expect,
                    headersObj: item.headers && typeof item.headers === 'object' ? item.headers : {},
                    body: item.body == null ? '' : String(item.body),
                    pass: null,
                    done: false,
                    running: false
                });
                return '<article class="wsp-card" data-card-index="' + myIndex + '">' +
                    '<div class="wsp-card-top"><div><h4>' + escapeHtml(item.title || item.id || '') + '</h4>' +
                    '<span class="wsp-desc">' + escapeHtml(item.description || '') + '</span></div>' +
                    '<div class="wsp-pills"><span class="wsp-pill">' + escapeHtml(item.severity_label || item.severity || '') + '</span>' +
                    '<button type="button" class="wsp-btn" data-wsp-action="run-one" data-card-index="' + myIndex + '">' +
                    escapeHtml(label(ctx, 'runOne', '运行')) + '</button></div></div>' +
                    '<code>' + escapeHtml(method + ' ' + path) + '</code>' +
                    '<small>' + escapeHtml(label(ctx, 'expectLabel', '期望状态码：')) + escapeHtml(expectLabel) + '</small>' +
                    '<small data-wsp-result>' + escapeHtml(label(ctx, 'notRun', '尚未运行')) + '</small></article>';
            }).join('');
            return '<details class="wsp-acc" data-wsp-group="' + escapeHtml(group.key) + '"' + openAttr + '>' +
                '<summary><span>' + escapeHtml(group.label) + '</span><span class="wsp-acc-meta" data-wsp-group-meta>' +
                group.items.length + ' 条</span></summary>' +
                '<div class="wsp-acc-body" data-wsp-group-body>' + cardsHtml + '</div></details>';
        }).join('');

        var banned = !!session.banned;
        root.innerHTML = '<div class="wsp-root" data-wsp-root>' +
            '<div class="wsp-head"><div><h3>' + escapeHtml(label(ctx, 'title', '攻击用例快速测试')) + '</h3>' +
            '<span class="wsp-help">' + escapeHtml(label(ctx, 'help', '')) + '</span></div>' +
            '<div class="wsp-actions">' +
            '<button type="button" class="wsp-btn wsp-btn-primary" data-wsp-action="run-all">' + escapeHtml(label(ctx, 'runAll', '全部运行')) + '</button>' +
            '<button type="button" class="wsp-btn" data-wsp-action="run-failed">' + escapeHtml(label(ctx, 'runFailed', '重跑失败')) + '</button>' +
            '<button type="button" class="wsp-btn" data-wsp-action="refresh-session">' + escapeHtml(label(ctx, 'refreshSession', '刷新会话')) + '</button>' +
            '</div></div>' +
            '<div class="wsp-live" data-wsp-live-zone>' +
            '<p class="wsp-live-title">' + escapeHtml(label(ctx, 'liveTitle', '实战封禁（危险）')) + '</p>' +
            '<p class="wsp-live-help">' + escapeHtml(label(ctx, 'liveHelp', '')) + '</p>' +
            '<div class="wsp-live-row"><label class="wsp-switch"><input type="checkbox" data-wsp-live-ban /> ' +
            escapeHtml(label(ctx, 'liveToggle', '不带豁免 token（真实封禁）')) + '</label>' +
            '<div class="wsp-live-side"><span class="wsp-ban-state' + (banned ? ' is-banned' : '') + '" data-wsp-ban-state>' +
            escapeHtml((banned ? label(ctx, 'banned', '本机已锁定') : label(ctx, 'notBanned', '本机未锁定')) + ' · ' + clientIp) + '</span>' +
            '<button type="button" class="wsp-btn wsp-btn-danger" data-wsp-action="unlock">' + escapeHtml(label(ctx, 'unlockSelf', '解封本机 IP')) + '</button>' +
            '</div></div></div>' +
            '<div class="wsp-metrics">' +
            '<article class="wsp-metric"><span>' + escapeHtml(label(ctx, 'tokenHeader', 'Token 头')) + '</span><strong>' + escapeHtml(headerName) + '</strong></article>' +
            '<article class="wsp-metric"><span>' + escapeHtml(label(ctx, 'expiresAt', '过期时间')) + '</span><strong>' + escapeHtml(formatExpires(session.expires_at)) + '</strong></article>' +
            '<article class="wsp-metric"><span>' + escapeHtml(label(ctx, 'caseCount', '用例数')) + '</span><strong>' + escapeHtml(String(cases.length)) + '</strong></article>' +
            '<article class="wsp-metric"><span>' + escapeHtml(label(ctx, 'roundResult', '本轮结果')) + '</span><strong data-wsp-summary>0 / 0</strong></article>' +
            '</div>' +
            (token ? '' : '<div class="wsp-error">' + escapeHtml(label(ctx, 'tokenMissing', '未能签发探针 token，请点「刷新会话」重试。')) + '</div>') +
            '<div class="wsp-list" data-wsp-list>' + groupsHtml + '</div></div>';

        state.cardEls = Array.prototype.slice.call(root.querySelectorAll('.wsp-card'));
    }

    function setBanState(state, isBanned, ip) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var ctx = state.ctx;
        var el = state.root.querySelector('[data-wsp-ban-state]');
        if (!el) {
            return;
        }
        el.classList.toggle('is-banned', !!isBanned);
        el.textContent = (isBanned ? label(ctx, 'banned', '本机已锁定') : label(ctx, 'notBanned', '本机未锁定')) + ' · ' + String(ip || state.clientIp || '-');
    }

    function setProbeCardResult(state, cs, text, ok) {
        if (isAborted(state)) {
            return;
        }
        var root = state.root;
        var cardEl = root.querySelector('.wsp-card[data-card-index="' + state.cards.indexOf(cs) + '"]');
        if (cardEl) {
            var el = cardEl.querySelector('[data-wsp-result]');
            if (el) {
                el.textContent = text;
            }
            cardEl.classList.toggle('is-pass', ok === true);
            cardEl.classList.toggle('is-fail', ok === false);
        }
        cs.pass = ok;
        cs.done = ok === true || ok === false;
        if (cs.done) {
            sortProbeCards(state);
        }
        refreshProbeSummary(state);
    }

    function sortProbeCards(state) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var listEl = state.root.querySelector('[data-wsp-list]');
        if (!listEl) {
            return;
        }
        var rank = function (el) {
            return el.classList.contains('is-fail') ? 0 : (el.classList.contains('is-pass') ? 2 : 1);
        };
        var sections = Array.prototype.slice.call(listEl.querySelectorAll('.wsp-acc'));
        sections.forEach(function (section) {
            var body = section.querySelector('[data-wsp-group-body]');
            if (!body) {
                return;
            }
            var items = Array.prototype.slice.call(body.querySelectorAll('.wsp-card'));
            items.sort(function (a, b) { return rank(a) - rank(b); });
            items.forEach(function (el) { body.appendChild(el); });
            var failCount = items.filter(function (c) { return c.classList.contains('is-fail'); }).length;
            var passCount = items.filter(function (c) { return c.classList.contains('is-pass'); }).length;
            var meta = section.querySelector('[data-wsp-group-meta]');
            if (meta) {
                meta.textContent = items.length + ' 条 · 通过 ' + passCount + ' · 失败 ' + failCount;
            }
            section.classList.toggle('is-fail', failCount > 0);
            if (failCount > 0) {
                section.open = true;
            }
        });
        sections.sort(function (a, b) {
            return (a.classList.contains('is-fail') ? 0 : 1) - (b.classList.contains('is-fail') ? 0 : 1);
        });
        sections.forEach(function (section) { listEl.appendChild(section); });
    }

    function refreshProbeSummary(state) {
        if (isAborted(state) || !state.root) {
            return;
        }
        var summaryEl = state.root.querySelector('[data-wsp-summary]');
        if (!summaryEl) {
            return;
        }
        var done = 0;
        var passed = 0;
        state.cards.forEach(function (cs) {
            if (cs.pass === true) { done++; passed++; } else if (cs.pass === false) { done++; }
        });
        summaryEl.textContent = passed + ' / ' + done;
    }

    function runProbeCard(state, cs) {
        if (isAborted(state) || cs.running) {
            return Promise.resolve();
        }
        var ctx = state.ctx;
        cs.running = true;
        var url = state.origin + cs.path;
        var method = cs.method;
        setProbeCardResult(state, cs, label(ctx, 'running', '运行中…'), null);

        var headers = {};
        if (state.liveBanEnabled) {
            if (state.liveBanToken) {
                headers[state.liveBanHeader] = state.liveBanToken;
            }
        } else if (state.token) {
            headers[state.headerName] = state.token;
        }
        Object.keys(cs.headersObj || {}).forEach(function (key) {
            if (String(key).toLowerCase() === 'user-agent') {
                headers['X-Weline-Security-Probe-UA'] = cs.headersObj[key];
            }
            headers[key] = cs.headersObj[key];
        });

        var init = {
            method: method,
            headers: headers,
            credentials: 'omit',
            cache: 'no-store',
            redirect: 'manual'
        };
        if (cs.body !== '' && method !== 'GET' && method !== 'HEAD') {
            init.body = cs.body;
        }

        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var timer = null;
        if (controller) {
            init.signal = controller.signal;
            state.controllers.push(controller);
            timer = window.setTimeout(function () { controller.abort(); }, 8000);
        }

        // 探针攻击流量必须从浏览器出口发出（测试真实 WAF 拦截状态码；若改由 PHP 回环代发，实战封禁会锁到 127.0.0.1 且丢真实客户端 IP）。
        // 仅探针测试流量使用浏览器底层网络句柄；面板业务数据与会话/解封均通过 ctx.query 走 BinQuery。
        var sendProbe = window['fetch'];

        function cleanupIo() {
            if (timer) {
                window.clearTimeout(timer);
                timer = null;
            }
            if (controller) {
                var pos = state.controllers.indexOf(controller);
                if (pos !== -1) {
                    state.controllers.splice(pos, 1);
                }
            }
        }

        if (typeof sendProbe !== 'function') {
            cleanupIo();
            cs.running = false;
            setProbeCardResult(state, cs, '当前浏览器不支持探针网络接口', false);
            return Promise.resolve();
        }

        return Promise.resolve(sendProbe.call(window, url, init)).then(function (resp) {
            cleanupIo();
            cs.running = false;
            if (isAborted(state)) {
                return;
            }
            var status = resp.status;
            var ok = cs.expect.length === 0 ? status >= 400 : cs.expect.indexOf(status) !== -1;
            setProbeCardResult(
                state,
                cs,
                label(ctx, 'statusLabel', '状态') + ' ' + String(status) + ' · ' + (ok ? label(ctx, 'passed', '通过') : label(ctx, 'failed', '未通过')),
                ok
            );
            if (state.liveBanEnabled && status === 403) {
                setBanState(state, true, state.clientIp);
            }
        }).catch(function (error) {
            cleanupIo();
            cs.running = false;
            if (isAborted(state)) {
                return;
            }
            setProbeCardResult(state, cs, label(ctx, 'requestFail', '请求失败：') + ((error && error.message) || String(error)), false);
        });
    }

    function runAllProbes(state, onlyFailed) {
        var chain = Promise.resolve();
        state.cards.forEach(function (cs) {
            chain = chain.then(function () {
                if (isAborted(state)) {
                    return undefined;
                }
                if (onlyFailed && cs.pass !== false) {
                    return undefined;
                }
                return runProbeCard(state, cs);
            });
        });
        return chain;
    }

    function unlockProbeSelf(state, btn) {
        if (isAborted(state)) {
            return;
        }
        var ctx = state.ctx;
        if (btn) {
            btn.disabled = true;
        }
        ctx.query('probeUnlock', {}).then(function (res) {
            if (isAborted(state)) {
                return;
            }
            res = res || {};
            var ip = res.client_ip || state.clientIp;
            if (res.client_ip) {
                state.clientIp = String(res.client_ip);
            }
            setBanState(state, !!res.banned, ip);
            notify(ctx, res.message || label(ctx, res.success ? 'unlockSelf' : 'unlockFail', res.success ? '已请求解封本机 IP。' : '解封失败，请刷新会话后重试。'), res.success ? 'success' : 'error');
        }).catch(function (error) {
            if (!isAborted(state)) {
                notify(ctx, (error && error.message) || label(ctx, 'unlockFail', '解封失败'), 'error');
            }
        }).then(function () {
            if (btn) {
                btn.disabled = false;
            }
        });
    }

    function cleanupInstance(id, reason) {
        var inst = mountedInstances[id];
        if (inst) {
            delete mountedInstances[id];
            if (typeof inst.cleanup === 'function') {
                inst.cleanup(reason);
            }
        }
    }

    defineTab('wls', {
        mount: mountWls,
        unmount: function (reason) { cleanupInstance('wls', reason || 'unmount'); },
        report: reportWls
    });

    defineTab('wls-probes', {
        mount: mountProbes,
        unmount: function (reason) { cleanupInstance('wls-probes', reason || 'unmount'); }
    });
})(window, document);
