/**
 * weline 面板「访问事件」Tab 静态 bundle（WelinePanelRegistry 懒水合）。
 *
 * 数据统一通过 ctx.query(op, params) 调用 visitor_panel QueryProvider；
 * 样式由 visitor.css 提供；unmount 显式移除全部全局事件监听。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'visitor';
    var CONTRACT_VERSION = 'weline-panel-visitor/v1';
    var ASSISTANT_STORAGE_KEY = 'weline_event_sandbox_monitor_v1';
    var LEGACY_ASSISTANT_STORAGE_KEY = 'weline_lifecycle_assistant_v1';
    var activeState = null;

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatNumber(value) {
        var number = Number(value || 0);
        return Number.isFinite(number) ? number.toLocaleString() : '0';
    }

    function formatMoney(value) {
        var number = Number(value || 0);
        if (!Number.isFinite(number)) {
            number = 0;
        }
        return number.toLocaleString(undefined, { maximumFractionDigits: 2 });
    }

    function boolLabel(value) {
        return value ? '开启' : '关闭';
    }

    function nowIso() {
        try {
            return new Date().toISOString();
        } catch (error) {
            return '';
        }
    }

    function isLocalHost() {
        var host = String(window.location.hostname || '').toLowerCase();
        return host === 'localhost' ||
            host === '127.0.0.1' ||
            host === '::1' ||
            host === '[::1]' ||
            host.slice(-6) === '.local' ||
            /^10\./.test(host) ||
            /^192\.168\./.test(host) ||
            /^172\.(1[6-9]|2\d|3[0-1])\./.test(host);
    }

    function browserLanguages() {
        if (Array.isArray(navigator.languages) && navigator.languages.length) {
            return navigator.languages.slice();
        }
        return navigator.language ? [navigator.language] : [];
    }

    function isChineseBrowser() {
        return browserLanguages().some(function (language) {
            return String(language || '').toLowerCase().indexOf('zh') === 0;
        });
    }

    function configList(section, key) {
        var value = section && section[key];
        if (Array.isArray(value)) {
            return value.map(function (item) {
                return String(item || '').trim();
            }).filter(Boolean);
        }
        return String(value || '').split(/[\n\r,]+/).map(function (item) {
            return item.trim();
        }).filter(Boolean);
    }

    function hostMatches(host, patterns) {
        host = String(host || '').toLowerCase();
        return (patterns || []).some(function (pattern) {
            pattern = String(pattern || '').trim().toLowerCase();
            if (!pattern) {
                return false;
            }
            if (pattern.indexOf('*.') === 0) {
                return host.slice(-pattern.length + 1) === pattern.slice(1);
            }
            return host === pattern;
        });
    }

    function pathMatches(path, prefixes) {
        return (prefixes || []).some(function (prefix) {
            prefix = String(prefix || '').trim();
            return prefix && String(path || '/').indexOf(prefix) === 0;
        });
    }

    function queryMatches(keys) {
        var lower = (keys || []).map(function (key) {
            return String(key || '').trim().toLowerCase();
        }).filter(Boolean);
        var matched = [];
        if (!lower.length) {
            return matched;
        }
        try {
            var params = new URLSearchParams(window.location.search || '');
            params.forEach(function (_value, key) {
                if (lower.indexOf(String(key || '').toLowerCase()) > -1) {
                    matched.push(key);
                }
            });
        } catch (error) {
        }
        return matched;
    }

    function referrerHost() {
        if (!document.referrer) {
            return '';
        }
        try {
            return new URL(document.referrer).hostname || '';
        } catch (error) {
            return '';
        }
    }

    function collectTrafficDecision(rules) {
        rules = rules || {};
        var host = String(window.location.hostname || '').toLowerCase();
        var path = window.location.pathname || '/';
        var userAgent = String(navigator.userAgent || '').toLowerCase();
        var reasons = [];
        var matchedRules = [];

        function add(reason, label, value) {
            reasons.push(reason);
            matchedRules.push({ reason: reason, label: label, value: value || '' });
        }

        if (rules.excludeLocalForwarding !== false && isLocalHost()) {
            add('local_access', '本地/私网访问', host);
        }
        if (hostMatches(host, configList(rules, 'excludedHosts'))) {
            add('excluded_host', '站点排除 Host', host);
        }
        if (pathMatches(path, configList(rules, 'excludedPathPrefixes'))) {
            add('excluded_path', '站点排除路径', path);
        }
        var matchedQuery = queryMatches(configList(rules, 'excludedQueryKeys'));
        if (matchedQuery.length) {
            add('excluded_query', '站点排除 Query', matchedQuery.join(','));
        }
        var refHost = referrerHost();
        if (refHost && hostMatches(refHost, configList(rules, 'excludedReferrerHosts'))) {
            add('excluded_referrer', '站点排除来源', refHost);
        }
        configList(rules, 'excludedUserAgentKeywords').some(function (keyword) {
            keyword = String(keyword || '').toLowerCase();
            if (keyword && userAgent.indexOf(keyword) > -1) {
                add('excluded_user_agent', '站点排除 User-Agent', keyword);
                return true;
            }
            return false;
        });

        return {
            source: rules.source || 'Weline_Visitor SystemConfig',
            filtered: reasons.length > 0,
            forwardable: reasons.length === 0,
            localAccess: isLocalHost(),
            reasons: reasons,
            matchedRules: matchedRules
        };
    }

    function collectConsentState(config) {
        config = config || {};
        var enabled = config.enabled === true;
        var state = window.__WelineConsentState || window.WelineConsent || {};
        var analytics = state.analytics;
        if (analytics === undefined) {
            analytics = state.analytics_storage;
        }
        return {
            enabled: enabled,
            analytics: !enabled || analytics === true || analytics === 'granted' || analytics === 'yes' || analytics === 1
        };
    }

    function normalizeEventName(value) {
        value = String(value || '').trim().toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '');
        return value || 'cta_click';
    }

    function elementSelectorHint(element) {
        if (!element) {
            return '';
        }
        if (element.id) {
            return '#' + element.id;
        }
        var attrHint = '';
        ['data-pixel-event', 'data-visitor-event', 'data-cta-event', 'data-ga-event', 'data-track'].some(function (name) {
            if (element.getAttribute(name)) {
                attrHint = '[' + name + '="' + element.getAttribute(name) + '"]';
                return true;
            }
            return false;
        });
        if (attrHint) {
            return attrHint;
        }
        var classes = Array.prototype.slice.call(element.classList || []).slice(0, 2).join('.');
        return String(element.tagName || '').toLowerCase() + (classes ? '.' + classes : '');
    }

    function findPixelClassEvent(element) {
        var current = element;
        while (current && current !== document) {
            var classList = Array.prototype.slice.call(current.classList || []);
            for (var i = 0; i < classList.length; i += 1) {
                if (classList[i].indexOf('weline-pixel::') === 0 && classList[i].indexOf(':value') === -1) {
                    return {
                        element: current,
                        eventName: classList[i].replace('weline-pixel::', ''),
                        source: 'weline-pixel-class'
                    };
                }
            }
            current = current.parentElement;
        }
        return null;
    }

    function findEventAttribute(element) {
        var attrs = [
            'data-pixel-event',
            'data-visitor-event',
            'data-cta-event',
            'data-cta-action',
            'data-track-event',
            'data-track',
            'data-event-name',
            'data-event',
            'data-action',
            'data-ga-event'
        ];
        var current = element;
        while (current && current !== document) {
            for (var i = 0; i < attrs.length; i += 1) {
                var value = current.getAttribute && current.getAttribute(attrs[i]);
                if (value) {
                    return {
                        element: current,
                        eventName: value,
                        source: attrs[i]
                    };
                }
            }
            if (current.hasAttribute && current.hasAttribute('data-cta')) {
                return {
                    element: current,
                    eventName: current.getAttribute('data-cta') || 'cta_click',
                    source: 'data-cta'
                };
            }
            current = current.parentElement;
        }
        return null;
    }

    function resolveSectionCode(element) {
        if (!element || !element.closest) {
            return '';
        }
        var section = element.closest('section[weline-code]');
        if (!section) {
            return '';
        }
        return String(section.getAttribute('weline-code') || '').trim();
    }

    function resolveElementEvent(element) {
        var found = findEventAttribute(element) || findPixelClassEvent(element);
        var source = found ? found.source : '';
        var eventName = found ? found.eventName : '';
        var eventElement = found ? found.element : element;
        var link = element && element.closest ? element.closest('a[href]') : null;

        if (!eventName && link) {
            source = 'route-click';
            eventName = 'route_click';
            eventElement = link;
        }
        if (!eventName && element && element.matches && element.matches('button, a[role="button"], .cta, .wf-btn, .btn-primary, .button--primary')) {
            source = 'inferred-cta';
            eventName = 'cta_click';
        }
        return {
            eventName: normalizeEventName(eventName),
            element: eventElement,
            source: source || 'inferred',
            legacy: source === 'data-ga-event',
            explicit: source && source !== 'inferred-cta' && source !== 'inferred'
        };
    }

    function isDiagnosticPanelElement(element) {
        return Boolean(element && element.closest && element.closest([
            '#weline-panel-visitor',
            '#dev-tool-panel',
            '#dev-tool-trigger',
            '.dev-tool-container',
            '.dev-tool-trigger',
            '[data-dev-tool-action]',
            '[data-wvp-subtab]'
        ].join(',')));
    }

    function hasMeaningfulInferredCta(element, text, href) {
        if (!element) {
            return false;
        }
        var normalizedText = String(text || '').replace(/\s+/g, ' ').trim().toLowerCase();
        if (element.hasAttribute('data-cta')) {
            return true;
        }
        if (href) {
            return true;
        }
        if (!normalizedText || normalizedText === 'button' || normalizedText === 'close' || normalizedText === 'menu') {
            return false;
        }
        return normalizedText.length >= 2;
    }

    function collectEventInventory(forwarding) {
        var selector = [
            '[data-pixel-event]',
            '[data-visitor-event]',
            '[data-cta-event]',
            '[data-cta]',
            '[data-cta-action]',
            '[data-track]',
            '[data-track-event]',
            '[data-event-name]',
            '[data-event]',
            '[data-action]',
            '[data-ga-event]',
            '[class*="weline-pixel::"]',
            'a[role="button"]',
            'a[href]',
            'button',
            '.wf-btn',
            '.btn-primary',
            '.button--primary'
        ].join(',');
        var seen = {};
        return Array.prototype.slice.call(document.querySelectorAll(selector)).filter(function (element) {
            return !isDiagnosticPanelElement(element);
        }).map(function (element, index) {
            var eventInfo = resolveElementEvent(element);
            var eventElement = eventInfo.element || element;
            if (isDiagnosticPanelElement(eventElement)) {
                return null;
            }
            var text = (eventElement.innerText || eventElement.textContent || element.innerText || element.textContent || '').replace(/\s+/g, ' ').trim();
            var href = eventElement.href || eventElement.getAttribute('href') || element.href || element.getAttribute('href') || '';
            if (!eventInfo.explicit && !hasMeaningfulInferredCta(element, text, href)) {
                return null;
            }
            var key = [eventElement.tagName, eventElement.id || '', text, href, eventInfo.eventName, eventInfo.source].join('|');
            if (seen[key]) {
                return null;
            }
            seen[key] = true;
            return {
                tag: String(eventElement.tagName || element.tagName || '').toLowerCase(),
                text: text.slice(0, 120),
                href: href,
                eventName: eventInfo.eventName,
                source: eventInfo.source,
                section_code: resolveSectionCode(eventElement),
                selector: elementSelectorHint(eventElement),
                explicit: eventInfo.explicit,
                legacy: eventInfo.legacy,
                order: index,
                forwardable: forwarding.allowed === true,
                filtered: forwarding.filtered === true,
                filterReasons: forwarding.reasons || []
            };
        }).filter(Boolean).sort(function (left, right) {
            var leftPriority = left.explicit ? 0 : (left.source === 'route-click' ? 2 : 1);
            var rightPriority = right.explicit ? 0 : (right.source === 'route-click' ? 2 : 1);
            if (leftPriority !== rightPriority) {
                return leftPriority - rightPriority;
            }
            return left.order - right.order;
        }).slice(0, 80);
    }

    function collectCtaElements(forwarding) {
        return collectEventInventory(forwarding || { allowed: true, filtered: false, reasons: [] });
    }

    function readRecentTriggers() {
        var runtime = window.__SITE_GA4__ || {};
        return Array.isArray(runtime.recentTriggers) ? runtime.recentTriggers.slice(0, 50) : [];
    }

    function readRecentVisitorEvents() {
        var runtime = window.__WelineVisitorRuntime || {};
        return Array.isArray(runtime.recentEvents) ? runtime.recentEvents.slice(0, 80) : [];
    }

    function collectForwarderChannels(status, config) {
        config = config || window.__WelineVisitorTrackingConfig || {};
        var forwarders = config.forwarders || {};
        var gtmCfg = Object.assign({}, config.gtm || {}, forwarders.gtm || {});
        var ga4 = status.ga4 || {};
        var registered = {};
        (status.forwarders && status.forwarders.handlers || []).forEach(function (name) {
            registered[String(name)] = true;
        });
        var metaMap = (window.WelineVisitorForwarders && typeof window.WelineVisitorForwarders.getMeta === 'function')
            ? (window.WelineVisitorForwarders.getMeta() || {})
            : {};
        var trafficOk = !!(status.forwarding && status.forwarding.allowed);
        var channels = [];
        var seen = {};

        function pushChannel(channel) {
            if (!channel || !channel.id || seen[channel.id]) {
                return;
            }
            seen[channel.id] = true;
            channels.push(channel);
        }

        var pixelEnabled = !!(status.pixel && status.pixel.enabled);
        var pixelReady = pixelEnabled && !!(status.pixel.loaded || status.pixel.scheduled || window.WelinePixel);
        pushChannel({
            id: 'pixel',
            title: 'Pixel',
            kind: 'system',
            integrated: true,
            enabled: pixelEnabled,
            working: pixelReady,
            detail: pixelReady ? ((status.pixel && status.pixel.name) || '已注入，事件入库') : (pixelEnabled ? '已开启，等待加载' : '配置关闭')
        });

        var gtmContainer = String(gtmCfg.containerId || '').trim().toUpperCase();
        var gtmConfigured = gtmCfg.configured === true || /^GTM-[A-Z0-9]{4,12}$/.test(gtmContainer);
        var gtmEnabled = gtmConfigured && gtmCfg.enabled === true;
        pushChannel({
            id: 'gtm',
            title: 'GTM',
            kind: 'system',
            integrated: !!registered.gtm,
            enabled: gtmEnabled,
            working: !!registered.gtm && gtmEnabled && trafficOk,
            detail: gtmConfigured
                ? ((gtmEnabled ? '容器 ' : '已配置未开启 ') + gtmContainer)
                : '未配置 GTM 容器'
        });

        pushChannel({
            id: 'ga4',
            title: 'GA4',
            kind: 'system',
            integrated: !!registered.ga4,
            enabled: !!ga4.enabled && !!ga4.configured,
            working: !!registered.ga4 && !!ga4.eventsWillFire,
            detail: ga4.configured
                ? ((ga4.enabled ? 'Measurement ' : '已配置未开启 ') + (ga4.measurementId || ''))
                : (gtmEnabled ? '因 GTM 互斥通常关闭直连' : '未配置 Measurement ID')
        });

        pushChannel({
            id: 'eventBus',
            title: '事件总线',
            kind: 'system',
            integrated: true,
            enabled: !!(status.forwarders && status.forwarders.eventBus),
            working: !!(status.forwarders && status.forwarders.eventBus) && trafficOk,
            detail: 'Weline 标准事件信封分发'
        });

        if (status.forwarders && status.forwarders.customEnabled) {
            pushChannel({
                id: 'custom',
                title: '自定义转化 JS',
                kind: 'system',
                integrated: true,
                enabled: true,
                working: trafficOk,
                detail: '站点配置的自定义转发脚本'
            });
        }

        Object.keys(registered).forEach(function (id) {
            if (seen[id]) {
                return;
            }
            var meta = metaMap[id] || {};
            var enabled = meta.enabled !== false;
            pushChannel({
                id: id,
                title: meta.title || id,
                kind: meta.kind || 'module',
                integrated: true,
                enabled: enabled,
                working: enabled && trafficOk,
                detail: meta.description || '模块已 register 转发器'
            });
        });

        return channels;
    }

    function collectTrackingStatus() {
        var config = window.__WelineVisitorTrackingConfig || {};
        var pixel = config.pixel || {};
        var forwarders = config.forwarders || {};
        var customForwarder = forwarders.custom || {};
        var ga4 = Object.assign({}, config.ga4 || {}, window.__SITE_GA4__ || {});
        var measurementId = String(ga4.measurementId || '').trim().toUpperCase();
        var configured = typeof ga4.configured === 'boolean' ? ga4.configured : /^G-[A-Z0-9]{4,20}$/.test(measurementId);
        var traffic = collectTrafficDecision(config.trafficRules || {});
        var consentState = collectConsentState(config.consent || {});
        var forwardingReasons = traffic.reasons.slice();
        var forwardingRules = traffic.matchedRules.slice();
        if (!consentState.analytics) {
            forwardingReasons.push('consent_denied');
            forwardingRules.push({ reason: 'consent_denied', label: '同意模式拒绝 analytics', value: '' });
        }
        var forwarding = {
            allowed: traffic.forwardable && consentState.analytics,
            filtered: traffic.filtered || !consentState.analytics,
            reasons: forwardingReasons,
            matchedRules: forwardingRules
        };
        var localHost = typeof ga4.localHost === 'boolean' ? ga4.localHost : isLocalHost();
        var chineseBrowser = typeof ga4.chineseBrowser === 'boolean' ? ga4.chineseBrowser : isChineseBrowser();
        var enableInDev = ga4.enableInDev === true;
        var eventsAllowed = forwarding.allowed && (typeof ga4.eventsAllowed === 'boolean' ? ga4.eventsAllowed : true);
        var gtagRuntime = typeof ga4.gtagRuntime === 'boolean' ? ga4.gtagRuntime : typeof window.gtag === 'function';
        var gtagScript = typeof ga4.gtagScript === 'boolean'
            ? ga4.gtagScript
            : Boolean(document.querySelector('script[src*="googletagmanager.com/gtag/js"]'));
        var eventInventory = collectCtaElements(forwarding);

        var status = {
            module: 'Weline_Visitor',
            source: ga4.source || 'Weline_Visitor SystemConfig',
            page: {
                title: document.title || '',
                url: window.location.href,
                path: window.location.pathname,
                referrer: document.referrer || ''
            },
            pixel: {
                enabled: pixel.enabled !== false,
                loaded: window.__WelinePixelLoaded === true || window.__WelinePixelLazyLoaded === true,
                scheduled: window.__WelinePixelLazyScheduled === true,
                name: window.__WelinePixelName || ''
            },
            hotBuffer: Object.assign({
                enabled: false,
                flushInterval: 15,
                batchSize: 500,
                source: 'Weline_Visitor SystemConfig'
            }, config.hotBuffer || {}),
            consent: Object.assign({
                enabled: false
            }, config.consent || {}, consentState),
            traffic: traffic,
            forwarding: forwarding,
            forwarders: {
                handlers: window.WelineVisitorForwarders && window.WelineVisitorForwarders.getHandlers ? window.WelineVisitorForwarders.getHandlers() : [],
                eventBus: !(forwarders.eventBus && forwarders.eventBus.enabled === false),
                customEnabled: customForwarder.enabled === true,
                channels: []
            },
            ga4: {
                enabled: ga4.enabled === true,
                configured: configured,
                measurementId: configured ? measurementId : '',
                enableInDev: enableInDev,
                autoTrackVisitorEvents: ga4.autoTrackVisitorEvents !== false,
                ctaEventName: ga4.ctaEventName || 'cta_click',
                debugMode: ga4.debugMode === true,
                localHost: localHost,
                chineseBrowser: chineseBrowser,
                browserLanguages: browserLanguages(),
                eventsAllowed: eventsAllowed,
                eventsWillFire: configured && gtagRuntime && forwarding.allowed,
                previewOnly: !configured && eventsAllowed,
                gtagRuntime: gtagRuntime,
                gtagScript: gtagScript,
                recentTriggers: readRecentTriggers()
            },
            cta: {
                total: eventInventory.length,
                items: eventInventory
            },
            eventInventory: {
                total: eventInventory.length,
                items: eventInventory,
                explicit: eventInventory.filter(function (item) { return item.explicit; }).length,
                legacy: eventInventory.filter(function (item) { return item.legacy; }).length
            },
            recentEvents: readRecentVisitorEvents()
        };
        status.forwarders.channels = collectForwarderChannels(status, config);
        return status;
    }

    function channelStateLabel(channel) {
        if (!channel) {
            return '未知';
        }
        if (!channel.integrated) {
            return '未对接';
        }
        if (!channel.enabled) {
            return '已对接·不可用';
        }
        if (channel.working) {
            return '工作中';
        }
        return '已对接·待命';
    }

    function channelStateTone(channel) {
        if (!channel || !channel.integrated) {
            return 'warn';
        }
        if (channel.working) {
            return 'pass';
        }
        if (channel.enabled) {
            return '';
        }
        return 'warn';
    }

    function statusChip(label, tone) {
        return '<span class="wvp-chip ' + escapeHtml(tone || '') + '">' + escapeHtml(label) + '</span>';
    }

    function renderForwarderChannels(channels) {
        if (!channels || !channels.length) {
            return '<div class="wvp-empty">暂无转发渠道。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr>',
            '<th>渠道</th><th>类型</th><th>对接</th><th>可用</th><th>状态</th><th>说明</th>',
            '</tr></thead><tbody>',
            channels.map(function (channel) {
                return '<tr><td><strong>' + escapeHtml(channel.title || channel.id) + '</strong>' +
                    '<div class="wvp-muted">' + escapeHtml(channel.id) + '</div></td><td>' +
                    escapeHtml(channel.kind === 'system' ? '系统' : '模块') + '</td><td>' +
                    escapeHtml(channel.integrated ? '是' : '否') + '</td><td>' +
                    escapeHtml(channel.enabled ? '是' : '否') + '</td><td>' +
                    statusChip(channelStateLabel(channel), channelStateTone(channel)) + '</td><td>' +
                    escapeHtml(channel.detail || '--') + '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    /**
     * 面板数据统一走本模块 BinQuery QueryProvider（visitor_panel），不直接发 HTTP 请求。
     * 返回解包后的业务数据，或在 success=false / code!=200 时抛出带 message 的 Error。
     */
    function requestVisitor(operation, params, ctx) {
        if (!ctx || typeof ctx.query !== 'function') {
            return Promise.reject(new Error('Panel ctx.query is unavailable for visitor.' + operation));
        }
        return Promise.resolve(ctx.query(operation, params || {})).then(function (result) {
            if (result == null) {
                return {};
            }
            var numericCode = Number(result.code);
            var hasErrorCode = result.code !== undefined && result.code !== '' && Number.isFinite(numericCode) && numericCode !== 200;
            if (result.success === false || result.error === true || result.code === 'panel_pierce_invalid' || hasErrorCode) {
                throw new Error(result.msg || result.message || ('visitor.' + operation + ' failed'));
            }
            if (result.data !== undefined && result.data !== null
                && (result.code !== undefined || result.success !== undefined || result.msg !== undefined)) {
                return result.data;
            }
            return result;
        });
    }

    function defaultRange() {
        var end = new Date();
        var start = new Date();
        start.setDate(end.getDate() - 30);
        function dateOnly(date) {
            return date.toISOString().slice(0, 10);
        }
        return {
            startDate: dateOnly(start),
            endDate: dateOnly(end)
        };
    }

    function currentPagePath() {
        try {
            var path = String(window.location.pathname || '/');
            if (!path) {
                return '/';
            }
            return path.length > 512 ? path.slice(0, 512) : path;
        } catch (error) {
            return '/';
        }
    }

    function loadAnalytics(state) {
        var ctx = state.ctx || {};
        var range = defaultRange();
        var websiteId = currentWebsiteId();
        var pagePath = currentPagePath();
        var eventDataScope = state.eventDataScope || 'page';
        var reportParams = {
            websiteId: websiteId,
            startDate: range.startDate,
            endDate: range.endDate
        };
        if (eventDataScope === 'page' && pagePath) {
            reportParams.pagePath = pagePath;
        }
        var dashboardParams = {
            websiteId: websiteId,
            interval: 30,
            hours: 24
        };
        return Promise.allSettled([
            requestVisitor('analyticsReport', reportParams, ctx),
            requestVisitor('analyticsDashboard', dashboardParams, ctx),
            requestVisitor('pixelBufferStats', { websiteId: websiteId }, ctx),
            requestVisitor('getPixelAuditReport', { websiteId: websiteId }, ctx),
            requestVisitor('getPixelChannelStatus', { websiteId: websiteId }, ctx)
        ]).then(function (results) {
            var analytics = {
                range: range,
                websiteId: websiteId,
                pagePath: eventDataScope === 'page' ? pagePath : null,
                eventDataScope: eventDataScope,
                report: null,
                dashboard: null,
                buffer: null,
                errors: []
            };
            if (results[0].status === 'fulfilled') {
                analytics.report = results[0].value;
            } else {
                analytics.errors.push(results[0].reason && results[0].reason.message || 'analyticsReport failed');
            }
            if (results[1].status === 'fulfilled') {
                analytics.dashboard = results[1].value;
            } else {
                analytics.errors.push(results[1].reason && results[1].reason.message || 'analyticsDashboard failed');
            }
            if (results[2].status === 'fulfilled') {
                analytics.buffer = results[2].value;
            } else {
                analytics.errors.push(results[2].reason && results[2].reason.message || 'pixelBufferStats failed');
            }
            if (results[3].status === 'fulfilled') {
                var cachedAudit = results[3].value;
                if (cachedAudit && typeof cachedAudit === 'object' && (cachedAudit.summary || cachedAudit.pages || cachedAudit.generated_at)) {
                    state.lastAuditReport = cachedAudit;
                }
            }
            if (results[4].status === 'fulfilled') {
                state.lastChannelStatus = results[4].value || null;
            }
            analytics.errors = analytics.errors.filter(function (message, index, list) {
                return message && list.indexOf(message) === index;
            });
            state.lastAnalytics = analytics;
            return analytics;
        });
    }

    function isLifecycleAssistantEnabled() {
        try {
            var sb = window.WelineEventSandbox;
            if (sb && sb.monitor && typeof sb.monitor.isEnabled === 'function') {
                return !!sb.monitor.isEnabled();
            }
            if (window.WelineEventSandboxMonitor && typeof window.WelineEventSandboxMonitor.isEnabled === 'function') {
                return !!window.WelineEventSandboxMonitor.isEnabled();
            }
            if (window.WelineLifecycleAssistant && typeof window.WelineLifecycleAssistant.isEnabled === 'function') {
                return !!window.WelineLifecycleAssistant.isEnabled();
            }
            return sessionStorage.getItem(ASSISTANT_STORAGE_KEY) === '1'
                || sessionStorage.getItem(LEGACY_ASSISTANT_STORAGE_KEY) === '1';
        } catch (error) {
            return false;
        }
    }

    function sandboxMonitorScriptUrl(ctx) {
        var fromLabels = ctx && ctx.labels && ctx.labels.sandbox_monitor_js;
        if (typeof fromLabels === 'string' && fromLabels !== '') {
            return fromLabels;
        }
        var path = '/Weline/Visitor/view/statics/js/event-sandbox-monitor.js';
        try {
            var cfgNode = document.getElementById('weline-frontend-runtime-config')
                || document.getElementById('weline-backend-runtime-config');
            var cfg = cfgNode ? JSON.parse(cfgNode.textContent || '{}') : {};
            if (cfg && cfg.env && cfg.env.useProductionPublicUrls) {
                var m = path.match(/^\/([^/]+)\/([^/]+)\/view\/statics\/(.*)$/);
                if (m) {
                    path = '/static/' + m[1] + '/' + m[2] + '/' + m[3];
                }
            }
        } catch (error) {
        }
        return path + '?v=20260922-ga4-debug1';
    }

    function loadScriptElement(url) {
        return new Promise(function (resolve, reject) {
            var existing = document.querySelector('script[data-weline-event-sandbox-monitor-bundle="true"],script[data-wesm-src]');
            if (existing) {
                if (window.WelineEventSandboxMonitor || window.WelineLifecycleAssistant) {
                    resolve();
                    return;
                }
                existing.addEventListener('load', function () { resolve(); });
                existing.addEventListener('error', function () {
                    reject(new Error('event sandbox monitor script failed'));
                });
                return;
            }
            var script = document.createElement('script');
            script.async = true;
            script.src = url;
            script.setAttribute('data-weline-event-sandbox-monitor-bundle', 'true');
            script.onload = function () { resolve(); };
            script.onerror = function () {
                script.remove();
                reject(new Error('event sandbox monitor script failed'));
            };
            (document.head || document.documentElement).appendChild(script);
        });
    }

    function loadLifecycleAssistant(state) {
        if (window.WelineEventSandboxMonitor && typeof window.WelineEventSandboxMonitor.enable === 'function') {
            return Promise.resolve(window.WelineEventSandboxMonitor);
        }
        if (state.assistantLoadPromise) {
            return state.assistantLoadPromise;
        }
        var url = sandboxMonitorScriptUrl(state.ctx);
        var loader = (state.ctx && typeof state.ctx.loadAsset === 'function')
            ? Promise.resolve(state.ctx.loadAsset({ js: url }))
            : loadScriptElement(url);
        state.assistantLoadPromise = loader.then(function () {
            var api = window.WelineEventSandboxMonitor || window.WelineLifecycleAssistant;
            if (!api) {
                throw new Error('event sandbox monitor API missing');
            }
            return api;
        }).catch(function (error) {
            state.assistantLoadPromise = null;
            throw error;
        });
        return state.assistantLoadPromise;
    }

    function syncAssistantToggleButton(state) {
        if (!state || !state.root) {
            return;
        }
        var btn = state.root.querySelector('[data-wvp-action="lifecycle-assistant"]');
        if (!btn) {
            return;
        }
        var on = isLifecycleAssistantEnabled();
        btn.classList.toggle('is-on', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.textContent = on ? '关闭事件监视' : '开启事件监视';
    }

    function setToolbarStatus(state, message, tone) {
        if (!state || !state.root) {
            return;
        }
        var node = state.root.querySelector('[data-wvp-publish-status]');
        if (!node) {
            return;
        }
        node.textContent = message || '';
        node.className = 'wvp-toolbar__status' + (tone === 'error' ? ' is-error' : (tone === 'ok' ? ' is-ok' : ''));
    }

    function toggleLifecycleAssistant(state, trigger) {
        var wantOn = !isLifecycleAssistantEnabled();
        if (!wantOn) {
            if (window.WelineEventSandbox && window.WelineEventSandbox.monitor
                && typeof window.WelineEventSandbox.monitor.disable === 'function') {
                window.WelineEventSandbox.monitor.disable();
            } else if (window.WelineEventSandboxMonitor && typeof window.WelineEventSandboxMonitor.disable === 'function') {
                window.WelineEventSandboxMonitor.disable();
            } else if (window.WelineLifecycleAssistant && typeof window.WelineLifecycleAssistant.disable === 'function') {
                window.WelineLifecycleAssistant.disable();
            } else {
                try {
                    sessionStorage.removeItem(ASSISTANT_STORAGE_KEY);
                    sessionStorage.removeItem(LEGACY_ASSISTANT_STORAGE_KEY);
                } catch (e) {}
                var monitorRoot = document.getElementById('weline-event-sandbox-monitor')
                    || document.getElementById('weline-lifecycle-assistant');
                if (monitorRoot && monitorRoot.parentNode) {
                    monitorRoot.parentNode.removeChild(monitorRoot);
                }
            }
            setToolbarStatus(state, '已关闭事件监视', 'ok');
            syncAssistantToggleButton(state);
            return Promise.resolve(false);
        }
        if (trigger) {
            trigger.disabled = true;
        }
        setToolbarStatus(state, '正在异步加载事件监视…');
        return loadLifecycleAssistant(state).then(function (api) {
            if (state.destroyed) {
                return false;
            }
            if (window.WelineEventSandbox && window.WelineEventSandbox.monitor
                && typeof window.WelineEventSandbox.monitor.enable === 'function') {
                window.WelineEventSandbox.monitor.enable();
            } else if (api && typeof api.enable === 'function') {
                api.enable();
            }
            setToolbarStatus(state, '事件监视已开启', 'ok');
            syncAssistantToggleButton(state);
            return true;
        }).catch(function (error) {
            setToolbarStatus(state, (error && error.message) || '事件监视加载失败', 'error');
            return false;
        }).then(function (result) {
            if (trigger) {
                trigger.disabled = false;
            }
            return result;
        }, function (error) {
            if (trigger) {
                trigger.disabled = false;
            }
            throw error;
        });
    }

    function renderToolbar() {
        return [
            '<div class="wvp-toolbar-wrap"><div class="wvp-toolbar">',
            '<div><span class="wvp-toolbar__title">访问者模块</span>',
            '<span class="wvp-toolbar__meta">Weline_Visitor Pixel 注入，外部平台仅做事件转发</span>',
            '<span class="wvp-toolbar__status" data-wvp-publish-status></span></div>',
            '<div class="wvp-toolbar__actions">',
            '<button type="button" class="wvp-btn" data-wvp-action="lifecycle-assistant" aria-pressed="false">开启事件监视</button>',
            '<button type="button" class="wvp-btn" data-wvp-action="refresh">刷新</button>',
            '<button type="button" class="wvp-btn wvp-btn--primary" data-wvp-action="publish">发布 AI 报告</button>',
            '</div>',
            '</div></div>'
        ].join('');
    }

    function renderShell(status) {
        return [
            '<div id="weline-panel-visitor" class="weline-visitor-panel">',
            renderToolbar(),
            renderPageHeader(status),
            '<div data-wvp-error></div>',
            '<div data-wvp-metrics>' + renderMetrics(status, null) + '</div>',
            '<div class="wvp-tabs" role="tablist" aria-label="访问面板">',
            '<button type="button" class="wvp-subtab is-active" data-wvp-subtab="overview">概览</button>',
            '<button type="button" class="wvp-subtab" data-wvp-subtab="pixel-gtm">Pixel / GTM</button>',
            '<button type="button" class="wvp-subtab" data-wvp-subtab="forwarding">事件转发</button>',
            '<button type="button" class="wvp-subtab" data-wvp-subtab="events">事件数据</button>',
            '</div>',
            '<section class="wvp-pane is-active" data-wvp-pane="overview">' + renderOverview(status, null) + '</section>',
            '<section class="wvp-pane" data-wvp-pane="pixel-gtm">' + renderPixelGtm(status, null, null) + '</section>',
            '<section class="wvp-pane" data-wvp-pane="forwarding">' + renderForwarding(status) + '</section>',
            '<section class="wvp-pane" data-wvp-pane="events">' + renderEvents(status, null) + '</section>',
            '</div>'
        ].join('');
    }

    function renderPageHeader(status) {
        var forwardingTone = status.forwarding.allowed ? 'pass' : 'warn';
        var ga4Tone = status.ga4.eventsWillFire ? 'pass' : (status.ga4.configured ? 'warn' : '');
        return [
            '<div class="wvp-page">',
            '<div>',
            '<h3>' + escapeHtml(status.page.title || '当前页面') + '</h3>',
            '<p>' + escapeHtml(status.page.url) + '</p>',
            '</div>',
            '<div class="wvp-chip-row">',
            statusChip('Pixel ' + boolLabel(status.pixel.enabled), status.pixel.enabled ? 'pass' : 'warn'),
            statusChip(status.forwarding.allowed ? '转发可提交' : '转发已过滤', forwardingTone),
            statusChip('事件 ' + status.eventInventory.total, status.eventInventory.total ? 'pass' : 'warn'),
            status.ga4.configured ? statusChip('GA4 ' + status.ga4.measurementId, ga4Tone) : '',
            '</div>',
            '</div>'
        ].join('');
    }

    function renderMetrics(status, analytics) {
        var report = analytics && analytics.report ? analytics.report : {};
        var dashboard = analytics && analytics.dashboard ? analytics.dashboard : {};
        var totalCount = (report.time_range_stats && report.time_range_stats.total_count != null)
            ? Number(report.time_range_stats.total_count)
            : Number(report.summary && report.summary.total_count || 0);
        var totalValue = report.daily_stats && report.daily_stats.total_value || 0;
        var current = dashboard.current_period || {};
        var buffer = analytics && analytics.buffer ? analytics.buffer : {};
        return [
            '<div class="wvp-metrics">',
            metric('采集状态', status.pixel.loaded ? '已加载' : (status.pixel.enabled ? '待加载' : '已关闭'), status.pixel.name || status.module),
            metric('30天访问记录', formatNumber(totalCount), 'Visitor analytics'),
            metric('30天价值', formatMoney(totalValue), '按 Visitor Pixel value 汇总'),
            metric('最近实时事件', formatNumber(current.events || 0), current.timestamp || '最近 24 小时'),
            metric('热缓冲', buffer.enabled ? formatNumber(buffer.pending || 0) + ' 待刷' : '未启用', buffer.available ? 'WLS 内存可用' : (buffer.runtime || '当前运行时')),
            '</div>'
        ].join('');
    }

    function metric(label, value, note) {
        return [
            '<div class="wvp-metric">',
            '<div class="wvp-metric__label">' + escapeHtml(label) + '</div>',
            '<div class="wvp-metric__value">' + escapeHtml(value) + '</div>',
            '<div class="wvp-metric__note">' + escapeHtml(note || '') + '</div>',
            '</div>'
        ].join('');
    }

    function renderOverview(status, analytics, state) {
        var report = analytics && analytics.report ? analytics.report : {};
        var topEvents = report.top_events || {};
        var errors = analytics && analytics.errors ? analytics.errors : [];
        var buffer = analytics && analytics.buffer ? analytics.buffer : {};
        var scopeLabel = eventScopeLabel(analytics, state);
        return [
            errors.length ? '<div class="wvp-error">' + escapeHtml(errors.join('；')) + '</div>' : '',
            renderScopeToolbar(state),
            '<div class="wvp-grid">',
            '<div class="wvp-section"><h4>采集运行状态</h4><div class="wvp-list">',
            row('配置来源', status.source),
            row('统计范围', scopeLabel),
            row('Pixel 开关', boolLabel(status.pixel.enabled)),
            row('Pixel 脚本', status.pixel.loaded ? '已加载' : (status.pixel.scheduled ? '已排队' : '未加载')),
            row('WLS 热缓冲', buffer.enabled ? (buffer.available ? '已启用，可用' : '已启用，内存不可用') : '未启用'),
            row('待持久化事件', formatNumber(buffer.pending || 0) + ' / ' + formatNumber(buffer.bucketCount || 0) + ' 桶'),
            row('最近 Flush', buffer.lastFlushAt ? formatTimestamp(buffer.lastFlushAt) : '暂无'),
            buffer.lastError ? row('缓冲错误', buffer.lastError) : '',
            row('当前转发状态', status.forwarding.allowed ? '可提交到外部平台' : '仅记录 Pixel，不转发'),
            row('过滤原因', status.forwarding.reasons.length ? status.forwarding.reasons.join('、') : '无'),
            row('同意模式', status.consent.enabled ? (status.consent.analytics ? '已同意 analytics' : '拒绝 analytics') : '关闭'),
            row('事件转发器', status.forwarders.handlers.length ? status.forwarders.handlers.join('、') : '暂无'),
            row('自定义转化 JS', boolLabel(status.forwarders.customEnabled)),
            row('GA4 转发器', status.ga4.configured ? (status.ga4.autoTrackVisitorEvents ? '已配置，跟随 Pixel 事件' : '已配置，自动同步关闭') : '未配置'),
            row('当前环境', status.traffic.localAccess ? '本地/私网' : '公网域名'),
            '</div></div>',
            '<div class="wvp-section"><h4>热门事件 Top 10（' + escapeHtml(scopeLabel) + '）</h4>',
            renderTopEvents(topEvents),
            '</div>',
            '</div>'
        ].join('');
    }

    function renderTopEvents(topEvents) {
        var keys = Object.keys(topEvents || {});
        if (!keys.length) {
            return '<div class="wvp-empty">暂无事件统计数据，刷新后仍为空则说明当前站点还没有 Visitor 采集记录。</div>';
        }
        return '<div class="wvp-list">' + keys.slice(0, 10).map(function (eventName) {
            return row(eventName, formatNumber(topEvents[eventName]));
        }).join('') + '</div>';
    }

    function formatTimestamp(value) {
        var number = Number(value || 0);
        if (!number) {
            return '';
        }
        var ms = number < 100000000000 ? number * 1000 : number;
        try {
            return new Date(ms).toLocaleString();
        } catch (error) {
            return String(value);
        }
    }

    function renderRuleMatches(items) {
        if (!items || !items.length) {
            return '<div class="wvp-empty">未命中本地访问或站点排除规则，当前事件允许转发。</div>';
        }
        return '<div class="wvp-list">' + items.map(function (item) {
            return row(item.label || item.reason, item.value || item.reason);
        }).join('') + '</div>';
    }

    function renderForwarding(status) {
        var channels = (status.forwarders && status.forwarders.channels) || [];
        var workingCount = channels.filter(function (c) { return c.working; }).length;
        return [
            '<div class="wvp-section" style="margin-bottom:14px;"><h4>转发渠道</h4>',
            '<p class="wvp-muted" style="margin:0 0 10px;">看哪些渠道已对接、配置是否可用。系统渠道：Pixel / GTM；模块调用 <code>WelineVisitorForwarders.register(id, handler, meta)</code> 后自动出现。</p>',
            '<div class="wvp-chip-row" style="margin-bottom:10px;">',
            statusChip('渠道 ' + channels.length, ''),
            statusChip('工作中 ' + workingCount, workingCount ? 'pass' : 'warn'),
            statusChip(status.forwarding.allowed ? '全局可转发' : '全局已过滤', status.forwarding.allowed ? 'pass' : 'warn'),
            '</div>',
            renderForwarderChannels(channels),
            '</div>',
            '<div class="wvp-grid">',
            '<div class="wvp-section"><h4>当前转发决策</h4><div class="wvp-list">',
            row('提交状态', status.forwarding.allowed ? '可提交到已启用渠道' : '仅记录 Pixel，外部渠道跳过'),
            row('Pixel 记录', status.pixel.enabled ? '会记录' : 'Pixel 已关闭'),
            row('同意模式', status.consent.enabled ? (status.consent.analytics ? 'analytics 已同意' : 'analytics 已拒绝') : '未启用'),
            row('本地访问', status.traffic.localAccess ? '是' : '否'),
            '</div></div>',
            '<div class="wvp-section"><h4>命中规则</h4>',
            renderRuleMatches(status.forwarding.matchedRules),
            '</div>',
            '</div>',
            '<div class="wvp-section" style="margin-top:14px;"><h4>当前页面事件清单</h4>',
            renderCtaTable(status.eventInventory.items),
            '</div>',
            '<div class="wvp-section" style="margin-top:14px;"><h4>最近 Pixel 事件</h4>',
            renderRecentVisitorEvents(status.recentEvents),
            '</div>'
        ].join('');
    }

    function currentWebsiteId() {
        var env = window.__WelinePixelEnv || {};
        var site = window.site || {};
        var raw = env.website_id
            || env.websiteId
            || window.WELINE_WEBSITE_ID
            || site.website_id
            || site.websiteId
            || 0;
        var id = Number(raw);
        return Number.isFinite(id) && id >= 0 ? id : 0;
    }

    function currentWebsiteScopeLabel() {
        var env = window.__WelinePixelEnv || {};
        var site = window.site || {};
        var id = currentWebsiteId();
        var code = String(env.website_code || env.websiteCode || site.website_code || site.code || '').trim();
        if (code) {
            return '当前站点 ' + code + ' (#' + id + ')';
        }
        return '当前站点 #' + id;
    }

    function eventScopeLabel(analytics, state) {
        var siteLabel = currentWebsiteScopeLabel();
        var scope = (analytics && analytics.eventDataScope) || (state && state.eventDataScope) || 'page';
        var path = (analytics && analytics.pagePath) || currentPagePath();
        if (scope === 'page') {
            return '当前页面 ' + path + ' · ' + siteLabel;
        }
        return siteLabel + ' · 整站（不含其它站点）';
    }

    function renderScopeToolbar(state) {
        var scope = (state && state.eventDataScope) || 'page';
        var pageActive = scope === 'page';
        return [
            '<div style="margin-bottom:12px;" data-wvp-scope-toolbar="1">',
            '<div class="wvp-chip-row" style="justify-content:flex-start;margin-bottom:8px;">',
            statusChip(currentWebsiteScopeLabel(), 'pass'),
            statusChip(pageActive ? '范围：当前页面' : '范围：当前站点整站', pageActive ? 'pass' : 'warn'),
            '</div>',
            '<div class="wvp-toolbar__actions">',
            '<button type="button" class="wvp-btn' + (pageActive ? ' wvp-btn--primary' : '') + '" data-wvp-action="scope-page">当前页面</button>',
            '<button type="button" class="wvp-btn' + (!pageActive ? ' wvp-btn--primary' : '') + '" data-wvp-action="scope-website">当前站点</button>',
            '</div>',
            '<p class="wvp-muted" style="margin:8px 0 0;">事件数据与热门事件只统计所选范围；默认当前页面，也可切到当前站点整站（不含其它站点）。</p>',
            '</div>'
        ].join('');
    }

    function hasAuditReport(report) {
        return !!(report && (report.summary || report.pages || report.generated_at));
    }

    function renderPixelGtm(status, lastAuditReport, lastChannelStatus) {
        var cfg = window.__WelineVisitorTrackingConfig || {};
        var gtm = cfg.gtm || {};
        var channel = lastChannelStatus || {};
        var forwarding = channel.forwarding || {};
        var audited = hasAuditReport(lastAuditReport);
        var summary = (audited && lastAuditReport.summary) || {};
        var dict = (cfg.eventDictionary && cfg.eventDictionary.events) || (audited && lastAuditReport.dictionary && lastAuditReport.dictionary.events) || [];
        var gtmTriggers = (window.WelineGtmBridge && window.WelineGtmBridge.getTriggers) ? window.WelineGtmBridge.getTriggers() : [];
        var pages = (audited && lastAuditReport.pages) || [];
        var byEvent = (audited && lastAuditReport.by_event) || [];
        var fetchFailures = (audited && lastAuditReport.fetch_failures) || [];
        var auditBlock = audited
            ? [
                '<div class="wvp-toolbar" style="margin-bottom:12px;"><div class="wvp-toolbar__actions">',
                '<button type="button" class="wvp-btn wvp-btn--primary" data-wvp-action="audit-markers">重新检查</button>',
                '<button type="button" class="wvp-btn" data-wvp-action="fire-test">试发 CTA 事件</button>',
                '</div></div>',
                '<div class="wvp-list">',
                row('页数', formatNumber(summary.pages || 0)),
                row('齐全(绿)', formatNumber(summary.complete || 0)),
                row('缺标记(红)', formatNumber(summary.missing_marker || 0)),
                row('fetch_failed', formatNumber(summary.fetch_failed || 0)),
                row('上次检查', lastAuditReport.generated_at ? formatTimestamp(lastAuditReport.generated_at) : '--'),
                row('报告是否过期', lastAuditReport.stale ? '是（建议重检）' : '否'),
                '</div>'
            ].join('')
            : [
                '<div class="wvp-audit-idle">',
                '<p class="wvp-muted">用途：对照事件字典，扫描已发布页 HTML 上是否缺 <code>data-pixel-event</code> / CTA 等静态标记，指出该补哪一页。</p>',
                '<p class="wvp-muted">限制：只看服务端 HTML；不代表已进 dataLayer/GTM；JS 后插 DOM 可能漏检。</p>',
                '<div class="wvp-toolbar"><div class="wvp-toolbar__actions">',
                '<button type="button" class="wvp-btn wvp-btn--primary" data-wvp-action="audit-markers">一键检查标记</button>',
                '<button type="button" class="wvp-btn" data-wvp-action="fire-test">试发 CTA 事件</button>',
                '</div></div>',
                '</div>'
            ].join('');
        var detailBlocks = audited
            ? [
                '<div class="wvp-grid">',
                '<div class="wvp-section"><h4>按事件（字典）</h4>',
                renderAuditByEvent(byEvent, dict),
                '</div>',
                '<div class="wvp-section"><h4>按页面</h4>',
                renderAuditPages(pages),
                '</div>',
                '</div>',
                fetchFailures.length
                    ? ('<div class="wvp-section" style="margin-top:14px;"><h4>fetch_failed 分列</h4>' + renderFetchFailures(fetchFailures) + '</div>')
                    : ''
            ].join('')
            : '';
        return [
            '<div class="wvp-section" style="margin-bottom:14px;"><h4>通道条</h4><div class="wvp-list">',
            row('dict_version', String(cfg.dictVersion || channel.dict_version || '--')),
            row('GTM', gtm.enabled ? ('开启 ' + (gtm.containerId || '')) : '关闭'),
            row('GA4 直连', status.ga4.enabled ? ('开启 ' + (status.ga4.measurementId || '')) : (gtm.enabled ? '已因 GTM 互斥关闭' : '关闭')),
            row('forwarding', status.forwarding.allowed ? 'allowed' : 'filtered'),
            row('consent', status.consent.enabled ? (status.consent.analytics ? 'analytics=true' : 'analytics=false') : 'off'),
            row('exclude_local', forwarding.exclude_local != null ? boolLabel(forwarding.exclude_local) : boolLabel(!!(cfg.trafficRules && cfg.trafficRules.excludeLocalForwarding))),
            '</div></div>',
            '<div class="wvp-section" style="margin-bottom:14px;"><h4>齐全度（标记巡检）</h4>',
            auditBlock,
            '</div>',
            detailBlocks,
            '<div class="wvp-section" style="margin-top:14px;"><h4>实时流 / dataLayer 快测预览</h4>',
            '<p class="wvp-muted" style="margin:0 0 10px;">点「试发 CTA 事件」会走 <code>WelinePixel.track(\'cta_click\')</code>，用来确认本页 Pixel/GTM 管道通不通；与齐全度巡检无关。</p>',
            renderRecentTriggers(gtmTriggers),
            '</div>'
        ].join('');
    }

    function renderAuditByEvent(byEvent, dict) {
        if (!byEvent || !byEvent.length) {
            if (dict && dict.length) {
                return '<div class="wvp-list">' + dict.slice(0, 40).map(function (entry) {
                    return row((entry.weline_event || '') + ' → ' + (entry.ga4_event || ''), (entry.page_scopes || []).join(',') || '*');
                }).join('') + '</div>';
            }
            return '<div class="wvp-empty">尚未一键检查；点上方「一键检查标记」后，这里会列出缺页与字典对照。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr><th>Weline</th><th>GA4</th><th>缺页</th><th>跳转</th></tr></thead><tbody>',
            byEvent.map(function (entry) {
                var status = String(entry.status || '');
                var missing = entry.missing_pages || [];
                var applicable = Number(entry.applicable_pages || 0);
                if (status === 'not_applicable' || (!status && applicable <= 0 && !missing.length)) {
                    return '<tr><td>' + escapeHtml(entry.weline_event || '') + '</td><td>' +
                        escapeHtml(entry.ga4_event || '') + '</td><td>--</td><td><span class="wvp-na">不适用</span></td></tr>';
                }
                var first = missing[0];
                var jump = first && first.jump ? first.jump : {};
                var jumpHtml = jump.frontend
                    ? '<a href="' + escapeHtml(jump.frontend) + '" target="_blank" rel="noopener">前台</a> '
                    : '';
                if (jump.backend_edit) {
                    jumpHtml += '<a href="' + escapeHtml(jump.backend_edit) + '" target="_blank" rel="noopener">后台</a>';
                } else if (missing.length) {
                    jumpHtml += '--';
                } else {
                    jumpHtml += '齐全';
                }
                return '<tr><td>' + escapeHtml(entry.weline_event || '') + '</td><td>' +
                    escapeHtml(entry.ga4_event || '') + '</td><td>' +
                    formatNumber(missing.length) + '</td><td>' + jumpHtml + '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    function renderAuditPages(pages) {
        if (!pages || !pages.length) {
            return '<div class="wvp-empty">暂无页面报告。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr><th>状态</th><th>类型</th><th>URL</th><th>缺失</th><th>跳转</th></tr></thead><tbody>',
            pages.slice(0, 80).map(function (page) {
                var jump = page.jump || {};
                return '<tr><td>' + escapeHtml(page.status || '') + '</td><td>' +
                    escapeHtml(page.page_type || '') + '</td><td>' +
                    escapeHtml(page.url || '') + '</td><td>' +
                    escapeHtml((page.missing_events || []).join(', ') || (page.fetch_error || '--')) + '</td><td>' +
                    (jump.frontend ? '<a href="' + escapeHtml(jump.frontend) + '" target="_blank" rel="noopener">前台</a> ' : '') +
                    (jump.backend_edit ? '<a href="' + escapeHtml(jump.backend_edit) + '" target="_blank" rel="noopener">后台</a>' : '') +
                    '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    function renderFetchFailures(items) {
        if (!items || !items.length) {
            return '<div class="wvp-empty">无采集失败（不算缺标记）。</div>';
        }
        return '<div class="wvp-list">' + items.map(function (item) {
            return row((item.error || 'fetch_failed') + ' ' + (item.url || ''), item.message || '');
        }).join('') + '</div>';
    }

    function runAuditMarkers(state) {
        var websiteId = currentWebsiteId();
        var ctx = state.ctx || {};
        return requestVisitor('auditPixelMarkers', { websiteId: websiteId, force: true }, ctx).then(function (report) {
            state.lastAuditReport = report || null;
            return requestVisitor('getPixelChannelStatus', { websiteId: websiteId }, ctx).then(function (channel) {
                state.lastChannelStatus = channel || null;
                return report;
            }).catch(function () {
                return report;
            });
        }).then(function (report) {
            if (!state.destroyed && state.root) {
                var pane = state.root.querySelector('[data-wvp-pane="pixel-gtm"]');
                if (pane) {
                    pane.innerHTML = renderPixelGtm(collectTrackingStatus(), state.lastAuditReport, state.lastChannelStatus);
                }
            }
            return report;
        });
    }

    function fireTestCta() {
        if (!window.WelinePixel || typeof window.WelinePixel.track !== 'function') {
            throw new Error('WelinePixel.track 不可用');
        }
        var host = document.querySelector('section[weline-code] a[href], section[weline-code] button, section[weline-code] [data-pixel-event], section[weline-code] [data-cta-event], section[weline-code] [class*="weline-pixel::"]');
        if (!host) {
            host = document.querySelector('section[weline-code]');
        }
        window.WelinePixel.track('cta_click', {
            trigger: 'panel_fire_test',
            link_url: window.location.href,
            link_text: 'panel_fire_test',
            domElement: host || null
        }, { element: host || null });
        return (window.WelineGtmBridge && window.WelineGtmBridge.getTriggers) ? window.WelineGtmBridge.getTriggers()[0] : null;
    }

    function renderEvents(status, analytics, state) {
        var report = analytics && analytics.report ? analytics.report : {};
        var dashboard = analytics && analytics.dashboard ? analytics.dashboard : {};
        var scopeLabel = eventScopeLabel(analytics, state);
        var reportWebsiteId = report.website_id != null
            ? Number(report.website_id)
            : (report.summary && report.summary.website_id != null
                ? Number(report.summary.website_id)
                : (analytics && analytics.websiteId != null ? Number(analytics.websiteId) : currentWebsiteId()));
        return [
            renderScopeToolbar(state),
            '<div class="wvp-chip-row" style="margin-bottom:12px;">',
            statusChip('website_id=' + formatNumber(reportWebsiteId), ''),
            report.page_path ? statusChip('pagePath=' + report.page_path, 'pass') : statusChip('无 pagePath（整站）', 'warn'),
            '</div>',
            '<div class="wvp-grid">',
            '<div class="wvp-section"><h4>30天汇总</h4><div class="wvp-list">',
            row('统计范围', scopeLabel),
            row('记录数', formatNumber(
                (report.time_range_stats && report.time_range_stats.total_count != null)
                    ? report.time_range_stats.total_count
                    : (report.summary && report.summary.total_count || 0)
            )),
            row('事件类型数', formatNumber(report.summary && report.summary.event_count || Object.keys(report.event_stats || {}).length)),
            row('未处理记录', formatNumber(report.summary && report.summary.un_deal_count || 0)),
            row('价值合计', formatMoney(report.daily_stats && report.daily_stats.total_value || 0)),
            '</div></div>',
            '<div class="wvp-section"><h4>实时窗口</h4><div class="wvp-list">',
            row('事件数', formatNumber(dashboard.current_period && dashboard.current_period.events || 0)),
            row('价值', formatMoney(dashboard.current_period && dashboard.current_period.value || 0)),
            row('变化', (Number(dashboard.change_percentage || 0)).toFixed(2) + '%'),
            row('时间', dashboard.current_period && dashboard.current_period.timestamp || '--'),
            '</div></div>',
            '</div>',
            '<div class="wvp-section" style="margin-top:14px;"><h4>事件分布（' + escapeHtml(scopeLabel) + '）</h4>',
            renderTopEvents(report.top_events || {}),
            '</div>'
        ].join('');
    }

    function row(label, value) {
        if (label === '') {
            return '';
        }
        return '<div class="wvp-row"><span>' + escapeHtml(label) + '</span><strong>' + escapeHtml(value) + '</strong></div>';
    }

    function renderCtaTable(items) {
        if (!items || !items.length) {
            return '<div class="wvp-empty">未发现 Pixel/CTA 事件点。主要按钮建议补 data-pixel-event、data-visitor-event 或 data-cta-event。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr>',
            '<th>#</th><th>事件</th><th>Section</th><th>来源</th><th>文案</th><th>链接</th><th>转发</th>',
            '</tr></thead><tbody>',
            items.slice(0, 30).map(function (item, index) {
                var delivery = item.forwardable ? '可提交' : '过滤: ' + (item.filterReasons || []).join('、');
                if (item.legacy) {
                    delivery += '；建议改为 Pixel 属性';
                }
                return '<tr><td>' + (index + 1) + '</td><td>' + escapeHtml(item.eventName) + '</td><td>' +
                    escapeHtml(item.section_code || '--') + '</td><td>' +
                    escapeHtml(item.source || (item.explicit ? '显式' : '推断')) + '</td><td>' +
                    escapeHtml(item.text || item.tag || item.selector) + '</td><td>' + escapeHtml(item.href || '--') +
                    '</td><td>' + escapeHtml(delivery) + '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    function renderRecentVisitorEvents(items) {
        if (!items || !items.length) {
            return '<div class="wvp-empty">暂无当前页面运行时 Pixel 事件。刷新后触发点击或搜索事件，这里会显示是否被过滤。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr>',
            '<th>时间</th><th>事件</th><th>Section</th><th>元素</th><th>状态</th><th>原因</th>',
            '</tr></thead><tbody>',
            items.slice(0, 30).map(function (entry) {
                var forwarding = entry.forwarding || {};
                var element = entry.element || {};
                var sectionLabel = entry.section_code
                    || (entry.section_source_status && entry.section_source_status !== 'ok' ? entry.section_source_status : '--');
                return '<tr><td>' + escapeHtml(entry.timeLabel || entry.timestampMs || '') + '</td><td>' +
                    escapeHtml(entry.eventName || '') + '</td><td>' +
                    escapeHtml(sectionLabel) + '</td><td>' +
                    escapeHtml(element.text || element.href || element.tagName || '--') + '</td><td>' +
                    escapeHtml(forwarding.allowed ? '已转发/可转发' : '已过滤，仅记录') + '</td><td>' +
                    escapeHtml((forwarding.reasons || []).join('、') || '--') + '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    function renderRecentTriggers(items) {
        if (!items || !items.length) {
            return '<div class="wvp-empty">尚未记录 GA4 转发结果。GA4 作为 Pixel 转发器，仅在规则允许且已配置时提交。</div>';
        }
        return [
            '<div class="wvp-table-wrap"><table class="wvp-table"><thead><tr>',
            '<th>时间</th><th>事件</th><th>Section</th><th>位置/文案</th><th>投递</th>',
            '</tr></thead><tbody>',
            items.slice(0, 20).map(function (entry) {
                var params = entry.params || {};
                return '<tr><td>' + escapeHtml(entry.timeLabel || entry.timestamp || '') + '</td><td>' +
                    escapeHtml(entry.eventName || '') + '</td><td>' +
                    escapeHtml(params.section_code || params.section_source_status || '--') + '</td><td>' +
                    escapeHtml(params.cta_position || params.link_text || params.link_url || '--') + '</td><td>' +
                    escapeHtml(entry.delivery && entry.delivery.label || entry.mode || 'recorded') + '</td></tr>';
            }).join(''),
            '</tbody></table></div>'
        ].join('');
    }

    function syncSubtabs(state) {
        if (!state || !state.root) {
            return;
        }
        var activeSubtab = state.activeSubtab || 'overview';
        state.root.querySelectorAll('[data-wvp-subtab]').forEach(function (button) {
            var selected = button.getAttribute('data-wvp-subtab') === activeSubtab;
            button.classList.toggle('is-active', selected);
            button.setAttribute('aria-selected', selected ? 'true' : 'false');
        });
        state.root.querySelectorAll('[data-wvp-pane]').forEach(function (pane) {
            pane.classList.toggle('is-active', pane.getAttribute('data-wvp-pane') === activeSubtab);
        });
    }

    function repaint(state) {
        if (!state || state.destroyed || !state.root) {
            return;
        }
        var status = collectTrackingStatus();
        var metrics = state.root.querySelector('[data-wvp-metrics]');
        var overview = state.root.querySelector('[data-wvp-pane="overview"]');
        var pixelGtm = state.root.querySelector('[data-wvp-pane="pixel-gtm"]');
        var forwarding = state.root.querySelector('[data-wvp-pane="forwarding"]');
        var events = state.root.querySelector('[data-wvp-pane="events"]');
        if (metrics) {
            metrics.innerHTML = renderMetrics(status, state.lastAnalytics);
        }
        if (overview) {
            overview.innerHTML = renderOverview(status, state.lastAnalytics, state);
        }
        if (pixelGtm) {
            pixelGtm.innerHTML = renderPixelGtm(status, state.lastAuditReport, state.lastChannelStatus);
        }
        if (forwarding) {
            forwarding.innerHTML = renderForwarding(status);
        }
        if (events) {
            events.innerHTML = renderEvents(status, state.lastAnalytics, state);
        }
        syncSubtabs(state);
        state.lastReport = buildReport(state);
    }

    function handleRootClick(state, event) {
        if (!state || state.destroyed || !state.root) {
            return;
        }
        var target = event.target && event.target.closest ? event.target : null;
        if (!target) {
            return;
        }
        var subtab = target.closest('[data-wvp-subtab]');
        if (subtab && state.root.contains(subtab)) {
            state.activeSubtab = subtab.getAttribute('data-wvp-subtab') || 'overview';
            syncSubtabs(state);
            return;
        }
        var action = target.closest('[data-wvp-action]');
        if (!action || !state.root.contains(action)) {
            return;
        }
        var name = action.getAttribute('data-wvp-action');
        if (name === 'publish') {
            event.preventDefault();
            publishReport(state, action);
            return;
        }
        if (name === 'lifecycle-assistant') {
            event.preventDefault();
            toggleLifecycleAssistant(state, action);
            return;
        }
        if (name === 'refresh') {
            event.preventDefault();
            action.disabled = true;
            setToolbarStatus(state, '正在刷新…');
            refresh(state).then(function () {
                setToolbarStatus(state, '已刷新', 'ok');
            }).catch(function (error) {
                setToolbarStatus(state, (error && error.message) || '刷新失败', 'error');
            }).then(function () {
                action.disabled = false;
            });
            return;
        }
        if (name === 'scope-page' || name === 'scope-website') {
            event.preventDefault();
            var nextScope = name === 'scope-page' ? 'page' : 'website';
            if (state.eventDataScope === nextScope) {
                return;
            }
            state.eventDataScope = nextScope;
            action.disabled = true;
            refresh(state).then(function () {
                action.disabled = false;
            }, function () {
                action.disabled = false;
            });
            return;
        }
        if (name === 'audit-markers') {
            event.preventDefault();
            action.disabled = true;
            runAuditMarkers(state).catch(function (error) {
                if (!state.destroyed && state.root) {
                    var errorNode = state.root.querySelector('[data-wvp-error]');
                    if (errorNode) {
                        errorNode.innerHTML = '<div class="wvp-error">' + escapeHtml(error && error.message || '一键检查失败') + '</div>';
                    }
                }
            }).then(function () {
                action.disabled = false;
            }, function () {
                action.disabled = false;
            });
            return;
        }
        if (name === 'fire-test') {
            event.preventDefault();
            try {
                fireTestCta();
                var pane = state.root.querySelector('[data-wvp-pane="pixel-gtm"]');
                if (pane) {
                    pane.innerHTML = renderPixelGtm(collectTrackingStatus(), state.lastAuditReport, state.lastChannelStatus);
                }
            } catch (error) {
                var errorNode2 = state.root.querySelector('[data-wvp-error]');
                if (errorNode2) {
                    errorNode2.innerHTML = '<div class="wvp-error">' + escapeHtml(error && error.message || '快测失败') + '</div>';
                }
            }
        }
    }

    function refresh(state) {
        if (!state || state.destroyed || !state.root) {
            return Promise.resolve(state ? state.lastReport : buildReport(null));
        }
        var errorNode = state.root.querySelector('[data-wvp-error]');
        if (errorNode) {
            errorNode.innerHTML = '';
        }
        return loadAnalytics(state).then(function () {
            if (!state.destroyed) {
                repaint(state);
            }
            return state.lastReport || buildReport(state);
        }).catch(function (error) {
            if (!state.destroyed && errorNode) {
                errorNode.innerHTML = '<div class="wvp-error">' + escapeHtml(error && error.message || '访问数据加载失败') + '</div>';
            }
            if (!state.destroyed) {
                repaint(state);
            }
            return state.lastReport || buildReport(state);
        });
    }

    function buildReport(state) {
        var status = collectTrackingStatus();
        var report = {
            contractVersion: CONTRACT_VERSION,
            contract_version: CONTRACT_VERSION,
            command: 'weline-panel:visitor',
            generatedAt: nowIso(),
            page: status.page,
            tracking: {
                source: status.source,
                pixel: status.pixel,
                hotBuffer: status.hotBuffer,
                traffic: status.traffic,
                forwarding: status.forwarding,
                consent: status.consent,
                forwarders: status.forwarders,
                ga4: status.ga4,
                cta: status.cta,
                eventInventory: status.eventInventory,
                recentEvents: status.recentEvents
            },
            analytics: state && state.lastAnalytics ? state.lastAnalytics : null,
            actions: buildActions(status)
        };
        if (state) {
            state.lastReport = report;
        }
        return report;
    }

    function buildActions(status) {
        var actions = [];
        if (status.pixel.enabled && !status.pixel.loaded) {
            actions.push({
                type: 'check',
                label: '确认 Weline Pixel 是否被延迟加载或被页面策略阻止。',
                tab: 'visitor'
            });
        }
        if (status.forwarding.filtered) {
            actions.push({
                type: 'review_filter',
                label: '当前流量命中过滤规则：Pixel 会记录，但不会转发到 GA4 或自定义平台。',
                tab: 'visitor'
            });
        }
        if (!status.eventInventory.total) {
            actions.push({
                type: 'instrument',
                label: '为主要转化按钮补 data-pixel-event、data-visitor-event 或 data-cta-event。',
                tab: 'visitor'
            });
        }
        if (!status.ga4.configured) {
            actions.push({
                type: 'configure_forwarder',
                label: '如需 GA4， 在 Weline_Visitor 站点统计配置中设置 GA4 Measurement ID；SEO 面板不负责该配置。',
                tab: 'visitor'
            });
        }
        return actions;
    }

    function writeVisitorReportNode(report) {
        var node = document.getElementById('weline-panel-visitor-report');
        if (!node) {
            node = document.createElement('script');
            node.type = 'application/json';
            node.id = 'weline-panel-visitor-report';
            (document.head || document.documentElement).appendChild(node);
        }
        node.textContent = JSON.stringify(report || {});
        return node;
    }

    function snapshotVisitorReport(state) {
        var report = buildReport(state);
        window.__WELINE_VISITOR_PANEL_REPORT__ = report;
        window.__WELINE_PANEL_VISITOR_REPORT__ = report;
        writeVisitorReportNode(report);
        try {
            window.dispatchEvent(new CustomEvent('weline-panel:visitor-report', { detail: report }));
        } catch (error) {
        }
        return report;
    }

    function publishReport(state, trigger) {
        if (trigger) {
            trigger.disabled = true;
        }
        setToolbarStatus(state, '正在发布 AI 报告…');
        return refresh(state).then(function () {
            var report = snapshotVisitorReport(state);
            if (window.WelinePanel && typeof window.WelinePanel.publish === 'function') {
                return Promise.resolve(window.WelinePanel.publish({ tabs: ['visitor'], refresh: false })).then(function () {
                    return report;
                });
            }
            return report;
        }).then(function (report) {
            setToolbarStatus(state, 'AI 报告已生成', 'ok');
            if (state && state.ctx && typeof state.ctx.notify === 'function') {
                state.ctx.notify('访问事件 AI 报告已生成', 'success');
            }
            return report;
        }).catch(function (error) {
            setToolbarStatus(state, (error && error.message) || 'AI 报告发布失败', 'error');
            return state.lastReport || buildReport(state);
        }).then(function (report) {
            if (trigger) {
                trigger.disabled = false;
            }
            return report;
        });
    }

    function normalizeTrigger(entry) {
        entry = entry || {};
        var runtime = window.__SITE_GA4__ = window.__SITE_GA4__ || {};
        runtime.recentTriggers = Array.isArray(runtime.recentTriggers) ? runtime.recentTriggers : [];
        runtime.recentTriggers.unshift(Object.assign({
            timestamp: Date.now(),
            timeLabel: new Date().toLocaleTimeString(),
            delivery: { label: 'Recorded' }
        }, entry));
        runtime.recentTriggers = runtime.recentTriggers.slice(0, 50);
    }

    function mount(root, ctx) {
        unmount('remount');
        ctx = ctx || {};
        var host = ctx.root || root;
        if (!host) {
            return Promise.resolve(buildReport(null));
        }
        var state = {
            ctx: ctx,
            host: host,
            root: null,
            activeSubtab: 'overview',
            eventDataScope: 'page',
            lastAnalytics: null,
            lastAuditReport: null,
            lastChannelStatus: null,
            lastReport: null,
            assistantLoadPromise: null,
            destroyed: false,
            onRootClick: null,
            onGa4Trigger: null,
            onVisitorRuntimeEvent: null
        };

        host.innerHTML = renderShell(collectTrackingStatus());
        state.root = host.querySelector('#weline-panel-visitor') || host;

        state.onRootClick = function (event) {
            handleRootClick(state, event);
        };
        state.onGa4Trigger = function (event) {
            normalizeTrigger(event.detail || {});
            if (!state.destroyed && state.root && state.root.querySelector('[data-wvp-pane="pixel-gtm"]')) {
                repaint(state);
            }
        };
        state.onVisitorRuntimeEvent = function () {
            if (!state.destroyed) {
                repaint(state);
            }
        };

        state.root.addEventListener('click', state.onRootClick);
        window.addEventListener('site:ga4-trigger', state.onGa4Trigger);
        window.addEventListener('weline:visitor-runtime-event', state.onVisitorRuntimeEvent);

        activeState = state;
        syncAssistantToggleButton(state);
        syncSubtabs(state);
        state.lastReport = buildReport(state);
        return refresh(state);
    }

    function unmount(reason) {
        var state = activeState;
        activeState = null;
        if (!state) {
            return;
        }
        state.destroyed = true;
        if (state.root) {
            state.root.removeEventListener('click', state.onRootClick);
        }
        window.removeEventListener('site:ga4-trigger', state.onGa4Trigger);
        window.removeEventListener('weline:visitor-runtime-event', state.onVisitorRuntimeEvent);
        if (state.host && state.root && state.host.contains(state.root)) {
            state.host.innerHTML = '';
        }
    }

    function report(ctx) {
        return buildReport(activeState);
    }

    if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === 'function') {
        window.WelinePanelRegistry.define(TAB_ID, {
            mount: mount,
            unmount: unmount,
            report: report
        });
    }
})(window, document);
