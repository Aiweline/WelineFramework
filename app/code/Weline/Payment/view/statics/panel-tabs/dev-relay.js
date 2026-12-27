/**
 * weline 面板「高级维护 → DevRelay 中继」二级子 Tab bundle。
 * 实时日志通过 ctx.query('logs', {cursor, limit}) 定时增量轮询获取，不使用原生流式长连接。
 */
(function (window, document) {
    'use strict';

    var TAB_ID = 'payment-dev-relay';
    var CONTRACT_VERSION = 'weline-panel-dev-relay/v1';
    var COMMAND = 'weline-panel:dev-relay';
    var WEBHOOK_STORAGE_KEY = 'weline.devrelay.webhook.endpoint_code';
    var POLL_MS = 1800;
    var LOG_LIMIT = 80;
    var MAX_LOG_LINES = 300;

    var active = null;

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function label(ctx, key, fallback) {
        return (ctx && ctx.labels && ctx.labels[key]) ? String(ctx.labels[key]) : fallback;
    }

    function nowLabel() {
        try {
            return new Date().toLocaleTimeString();
        } catch (e) {
            return String(Date.now());
        }
    }

    function isDisposed(st) {
        return !st || st.disposed || (st.ctx.signal && st.ctx.signal.aborted);
    }

    function q(st, selector) {
        return st && st.root ? st.root.querySelector(selector) : null;
    }

    function isTabVisible(st) {
        if (typeof st.ctx.isVisible === 'function') {
            try {
                if (!st.ctx.isVisible()) {
                    return false;
                }
            } catch (e) {}
        }
        if (st.root && 'isConnected' in st.root && !st.root.isConnected) {
            return false;
        }
        return true;
    }

    function readStoredEndpointCode() {
        try {
            return String(window.localStorage.getItem(WEBHOOK_STORAGE_KEY) || '');
        } catch (e) {
            return '';
        }
    }

    function writeStoredEndpointCode(code) {
        try {
            if (code) {
                window.localStorage.setItem(WEBHOOK_STORAGE_KEY, code);
            }
        } catch (e) {}
    }

    function findEndpoint(st, code) {
        for (var i = 0; i < st.webhookEndpoints.length; i++) {
            if (String(st.webhookEndpoints[i].endpoint_code || '') === String(code || '')) {
                return st.webhookEndpoints[i];
            }
        }
        return null;
    }

    function filteredEndpoints(st, query) {
        var keyword = String(query || '').trim().toLowerCase();
        if (!keyword) {
            return st.webhookEndpoints.slice();
        }
        return st.webhookEndpoints.filter(function (ep) {
            return String(ep.search_text || ep.label || ep.endpoint_code || '').toLowerCase().indexOf(keyword) !== -1;
        });
    }

    function applySelectedEndpoint(st, code, options) {
        options = options || {};
        var ep = findEndpoint(st, code) || st.webhookEndpoints[0] || null;
        st.selectedEndpointCode = ep ? String(ep.endpoint_code || '') : '';
        if (st.selectedEndpointCode) {
            writeStoredEndpointCode(st.selectedEndpointCode);
        }
        var select = q(st, '#weline-devrelay-webhook-select');
        var meta = q(st, '#weline-devrelay-webhook-meta');
        var urlInput = q(st, '#weline-devrelay-webhook-url');
        if (select && st.selectedEndpointCode && select.value !== st.selectedEndpointCode) {
            var exists = false;
            Array.prototype.forEach.call(select.options, function (opt) {
                if (opt.value === st.selectedEndpointCode) exists = true;
            });
            if (exists) {
                select.value = st.selectedEndpointCode;
            }
        }
        if (meta) {
            meta.textContent = ep
                ? ((ep.label || ep.endpoint_code || '') + (options.emptyFiltered ? ' · 无匹配项时回退当前选择' : ''))
                : '暂无可用端点';
        }
        if (urlInput) {
            urlInput.value = ep && ep.url ? String(ep.url) : '';
        }
    }

    function renderWebhookOptions(st, query) {
        var select = q(st, '#weline-devrelay-webhook-select');
        if (!select) return;
        var list = filteredEndpoints(st, query);
        var html = list.map(function (ep) {
            var code = String(ep.endpoint_code || '');
            var text = String(ep.label || code);
            return '<option value="' + esc(code) + '">' + esc(text) + '</option>';
        }).join('');
        if (!html) {
            html = '<option value="">无匹配端点</option>';
        }
        select.innerHTML = html;
        var preferred = st.selectedEndpointCode || readStoredEndpointCode();
        if (preferred && findEndpoint(st, preferred) && list.some(function (ep) { return ep.endpoint_code === preferred; })) {
            applySelectedEndpoint(st, preferred);
        } else if (list.length) {
            applySelectedEndpoint(st, list[0].endpoint_code);
        } else if (preferred && findEndpoint(st, preferred)) {
            select.innerHTML = '<option value="' + esc(preferred) + '">' +
                esc((findEndpoint(st, preferred) || {}).label || preferred) + '</option>';
            applySelectedEndpoint(st, preferred, { emptyFiltered: true });
        } else {
            applySelectedEndpoint(st, '');
        }
    }

    function patchWebhooks(st, webhooks) {
        if (isDisposed(st) || !webhooks) return;
        var hintEl = q(st, '#weline-devrelay-webhook-hint');
        var endpoints = Array.isArray(webhooks.endpoints) ? webhooks.endpoints : [];
        var fp = JSON.stringify(endpoints);
        if (hintEl && webhooks.hint) {
            hintEl.textContent = String(webhooks.hint);
        }
        st.webhookEndpoints = endpoints.slice();
        if (fp !== st.lastWebhooksFp) {
            st.lastWebhooksFp = fp;
            st.selectedEndpointCode = readStoredEndpointCode();
            if (!findEndpoint(st, st.selectedEndpointCode) && st.webhookEndpoints.length) {
                st.selectedEndpointCode = String(st.webhookEndpoints[0].endpoint_code || '');
            }
            var search = q(st, '#weline-devrelay-webhook-search');
            renderWebhookOptions(st, search ? search.value : '');
        }
    }

    function eventsHtml(recent) {
        return recent.slice(0, 12).map(function (row) {
            var ok = !!row.ok;
            return '<div style="margin:4px 0;color:' + (ok ? '#047857' : '#b91c1c') + ';">' +
                (ok ? '✓' : '✕') + ' ' + esc(row.event_code || '') +
                (row.error ? (' · ' + esc(row.error)) : '') +
                (row.at ? (' <span style="color:#64748b;">' + esc(row.at) + '</span>') : '') +
                '</div>';
        }).join('') || '<div style="color:#64748b;">暂无本机重放事件 · 等待中继推送…</div>';
    }

    function renderLogLines(st) {
        var liveEl = q(st, '#weline-devrelay-live');
        if (!liveEl) return;
        var nearBottom = (liveEl.scrollTop + liveEl.clientHeight) >= (liveEl.scrollHeight - 24);
        if (st.logLines.length) {
            liveEl.textContent = st.logLines.join('\n');
        } else {
            liveEl.textContent = st.lastStatus && Object.keys(st.lastStatus).length
                ? JSON.stringify(st.lastStatus, null, 2)
                : '等待本机 worker 日志…';
        }
        if (nearBottom || st.scrollLogToEnd) {
            liveEl.scrollTop = liveEl.scrollHeight;
        }
        st.scrollLogToEnd = false;
    }

    function setMsg(st, text, ok) {
        if (isDisposed(st)) return;
        var el = q(st, '#weline-devrelay-msg');
        var raw = String(text || '');
        if (raw.length > 120) {
            st.logLines = st.logLines.concat(['[' + nowLabel() + '] ' + raw]).slice(-MAX_LOG_LINES);
            st.scrollLogToEnd = true;
            renderLogLines(st);
            raw = raw.slice(0, 100).replace(/\s+/g, ' ') + '…（详见左侧日志）';
        }
        if (el) {
            el.textContent = raw;
            el.style.color = ok === true ? '#047857' : (ok === false ? '#b91c1c' : '#475569');
        }
    }

    function updateLiveBadge(st) {
        var badge = q(st, '[data-role="live-badge"]');
        if (!badge) return;
        var on = !!st.liveEnabled;
        badge.className = 'payment-dev-relay-panel__live' + (on ? '' : ' is-paused');
        badge.textContent = on ? 'LIVE' : 'PAUSED';
    }

    function patchStatus(st, status) {
        if (isDisposed(st) || !status) return;
        st.lastStatus = status;
        var running = !!status.running;
        var credOk = !!status.credentials_ready;
        var recent = Array.isArray(status.recent_events) ? status.recent_events : [];
        var fingerprint = JSON.stringify({
            running: running,
            pid: status.pid || 0,
            ok: status.relayed_ok || 0,
            fail: status.relayed_fail || 0,
            cred: credOk,
            err: status.last_error || '',
            events: recent
        });

        var statusEl = q(st, '#weline-devrelay-status');
        if (statusEl) {
            statusEl.className = 'payment-dev-relay-panel__status' + (running ? ' is-running' : '');
            statusEl.textContent =
                (running ? '中继运行中' : '中继未运行') +
                (status.pid ? (' · pid=' + String(status.pid)) : '') +
                ' · 成功 ' + String(status.relayed_ok || 0) +
                ' / 失败 ' + String(status.relayed_fail || 0) +
                ' · 凭证 ' + (credOk ? '已记住' : '未记住');
        }

        var updated = q(st, '#weline-devrelay-updated');
        if (updated) {
            updated.textContent = '更新于 ' + nowLabel();
        }

        var eventsEl = q(st, '#weline-devrelay-events');
        if (eventsEl && fingerprint !== st.lastFingerprint) {
            var nearBottom = (eventsEl.scrollTop + eventsEl.clientHeight) >= (eventsEl.scrollHeight - 24);
            eventsEl.innerHTML = eventsHtml(recent);
            if (nearBottom) {
                eventsEl.scrollTop = eventsEl.scrollHeight;
            }
        }
        st.lastFingerprint = fingerprint;

        var msg = q(st, '#weline-devrelay-msg');
        if (!msg || !String(msg.textContent || '').trim()) {
            if (!credOk) {
                setMsg(st, '尚未记住 Token：先到支付后台开启一次中继。', false);
            } else if (!running) {
                setMsg(st, '凭证已记住。点「发送探测」拉起中继；失败则后台开一次。', true);
            } else {
                setMsg(st, st.liveEnabled ? '中继在跑，左侧日志自动增量刷新。' : '实时刷新已暂停，可手动点「刷新」。', true);
            }
        }
    }

    function refreshStatus(st) {
        if (isDisposed(st) || st.statusInFlight) return Promise.resolve();
        st.statusInFlight = true;
        return Promise.resolve(st.ctx.query('status', {})).then(function (data) {
            if (isDisposed(st)) return;
            data = data || {};
            if (data.status) {
                patchStatus(st, data.status);
            }
            if (data.provider_webhooks) {
                patchWebhooks(st, data.provider_webhooks);
            }
            if (data.success === false && data.message) {
                setMsg(st, data.message, false);
            }
        }).catch(function (err) {
            if (isDisposed(st)) return;
            setMsg(st, String((err && err.message) || err), false);
        }).finally(function () {
            st.statusInFlight = false;
        });
    }

    function pollLogs(st, forceReset) {
        if (isDisposed(st) || st.logsInFlight) return Promise.resolve();
        st.logsInFlight = true;
        var cursor = forceReset ? '' : String(st.cursor || '');
        return Promise.resolve(st.ctx.query('logs', { cursor: cursor, since: '', limit: LOG_LIMIT })).then(function (res) {
            if (isDisposed(st)) return;
            res = res || {};
            if (res.success === false) {
                if (res.message) setMsg(st, res.message, false);
                return;
            }
            if (typeof res.cursor !== 'undefined') {
                st.cursor = String(res.cursor);
            }
            var rows = Array.isArray(res.lines) ? res.lines : [];
            var formatted = rows.map(function (row) {
                return (row && row.at ? ('[' + row.at + '] ') : '') + String((row && row.text) || '');
            });
            if (res.reset || forceReset) {
                st.logLines = formatted.slice(-MAX_LOG_LINES);
                st.scrollLogToEnd = true;
            } else if (formatted.length) {
                st.logLines = st.logLines.concat(formatted).slice(-MAX_LOG_LINES);
            }
            if (res.status) {
                patchStatus(st, res.status);
            }
            renderLogLines(st);
        }).catch(function (err) {
            if (isDisposed(st)) return;
            setMsg(st, String((err && err.message) || err), false);
        }).finally(function () {
            st.logsInFlight = false;
        });
    }

    function shouldPoll(st) {
        return !isDisposed(st)
            && st.liveEnabled
            && isTabVisible(st)
            && !(document.hidden === true);
    }

    function clearTimer(st) {
        if (st && st.timer) {
            window.clearTimeout(st.timer);
            st.timer = null;
        }
    }

    function scheduleNext(st) {
        clearTimer(st);
        if (isDisposed(st)) return;
        st.timer = window.setTimeout(function () {
            st.timer = null;
            if (isDisposed(st)) return;
            var work = shouldPoll(st) ? pollLogs(st, false) : Promise.resolve();
            Promise.resolve(work).finally(function () {
                scheduleNext(st);
            });
        }, POLL_MS);
    }

    function bindActions(st) {
        var search = q(st, '#weline-devrelay-webhook-search');
        var select = q(st, '#weline-devrelay-webhook-select');
        var copyBtn = q(st, '#weline-devrelay-webhook-copy');
        var send = q(st, '#weline-devrelay-send');
        var refresh = q(st, '#weline-devrelay-refresh');
        var stop = q(st, '#weline-devrelay-stop');
        var liveToggle = q(st, '#weline-devrelay-live-toggle');

        if (search) search.addEventListener('input', function () {
            if (isDisposed(st)) return;
            renderWebhookOptions(st, search.value);
        });
        if (select) select.addEventListener('change', function () {
            if (isDisposed(st)) return;
            applySelectedEndpoint(st, select.value);
        });
        if (copyBtn) copyBtn.addEventListener('click', function () {
            if (isDisposed(st)) return;
            var urlInput = q(st, '#weline-devrelay-webhook-url');
            var text = urlInput && urlInput.value ? String(urlInput.value) : '';
            if (!text) return;
            Promise.resolve(st.ctx.copy(text)).then(function (ok) {
                if (isDisposed(st)) return;
                if (ok === false) {
                    setMsg(st, '复制失败，请手动复制输入框内容', false);
                    return;
                }
                var old = label(st.ctx, 'copy', '复制');
                copyBtn.textContent = label(st.ctx, 'copied', '已复制');
                if (st.copyTimer) window.clearTimeout(st.copyTimer);
                st.copyTimer = window.setTimeout(function () {
                    st.copyTimer = null;
                    if (!isDisposed(st) && copyBtn) copyBtn.textContent = old;
                }, 1200);
            }).catch(function (err) {
                setMsg(st, String((err && err.message) || err), false);
            });
        });
        if (send) send.addEventListener('click', function () {
            if (isDisposed(st) || send.disabled) return;
            send.disabled = true;
            setMsg(st, '探测中…', null);
            st.ctx.query('probe', {
                marker: 'panel_' + Date.now().toString(36),
                online_base_url: '',
                user_token: ''
            }).then(function (r) {
                if (isDisposed(st)) return;
                r = r || {};
                if (r.status) {
                    patchStatus(st, r.status);
                } else {
                    refreshStatus(st);
                }
                if (!r.success) {
                    setMsg(st, r.message || '探测失败', false);
                    return;
                }
                var code = (((r.data || {}).event || {}).event_code) || '';
                var okCount = Number(((r.status || {}).relayed_ok) || 0);
                setMsg(st, '已探测 ' + code + ' · 成功=' + okCount, true);
                return pollLogs(st, false);
            }).catch(function (err) {
                if (!isDisposed(st)) setMsg(st, String((err && err.message) || err), false);
            }).finally(function () {
                send.disabled = false;
            });
        });
        if (refresh) refresh.addEventListener('click', function () {
            if (isDisposed(st)) return;
            refreshStatus(st).then(function () { return pollLogs(st, true); });
        });
        if (stop) stop.addEventListener('click', function () {
            if (isDisposed(st) || stop.disabled) return;
            stop.disabled = true;
            st.ctx.query('stop', {}).then(function (r) {
                if (isDisposed(st)) return;
                r = r || {};
                if (r.status) patchStatus(st, r.status);
                setMsg(st, r.success ? '已关闭中继（凭证保留）' : (r.message || '关闭失败'), !!r.success);
                return pollLogs(st, false);
            }).catch(function (err) {
                if (!isDisposed(st)) setMsg(st, String((err && err.message) || err), false);
            }).finally(function () {
                stop.disabled = false;
            });
        });
        if (liveToggle) liveToggle.addEventListener('change', function () {
            if (isDisposed(st)) return;
            st.liveEnabled = !!liveToggle.checked;
            updateLiveBadge(st);
            if (st.liveEnabled && !isDisposed(st)) {
                pollLogs(st, false);
            }
        });
    }

    function mount(root, ctx) {
        unmount('remount');
        root.innerHTML =
            '<div class="payment-dev-relay-panel">' +
                '<div id="weline-devrelay-status" class="payment-dev-relay-panel__status">加载中…</div>' +
                '<div class="payment-dev-relay-panel__webhooks">' +
                    '<div class="payment-dev-relay-panel__webhooks-title">' + esc(label(ctx, 'webhookTitle', 'Provider Webhook（复制到支付后台）')) + '</div>' +
                    '<p id="weline-devrelay-webhook-hint" class="payment-dev-relay-panel__webhooks-hint"></p>' +
                    '<div class="payment-dev-relay-panel__webhook-picker">' +
                        '<input type="search" id="weline-devrelay-webhook-search" class="payment-dev-relay-panel__webhook-search" placeholder="' + esc(label(ctx, 'searchPlaceholder', '搜索支付方式 / Provider / 端点编码')) + '" autocomplete="off" />' +
                        '<select id="weline-devrelay-webhook-select" class="payment-dev-relay-panel__webhook-select"></select>' +
                        '<button type="button" id="weline-devrelay-webhook-copy" class="payment-dev-relay-panel__webhook-copy">' + esc(label(ctx, 'copy', '复制')) + '</button>' +
                    '</div>' +
                    '<div id="weline-devrelay-webhook-meta" class="payment-dev-relay-panel__webhook-meta"></div>' +
                    '<div class="payment-dev-relay-panel__webhook-row">' +
                        '<input id="weline-devrelay-webhook-url" class="payment-dev-relay-panel__webhook-input" readonly value="" />' +
                    '</div>' +
                '</div>' +
                '<div class="payment-dev-relay-panel__split">' +
                    '<div class="payment-dev-relay-panel__left">' +
                        '<div class="payment-dev-relay-panel__section">' +
                            '<span>' + esc(label(ctx, 'replayTitle', '本机 SSE 重放')) + '</span>' +
                            '<label class="payment-dev-relay-panel__toggle">' +
                                '<input type="checkbox" id="weline-devrelay-live-toggle" checked="checked" />' +
                                '<span>' + esc(label(ctx, 'realtime', '实时刷新')) + '</span>' +
                            '</label>' +
                            '<span id="weline-devrelay-updated" class="payment-dev-relay-panel__meta"></span>' +
                        '</div>' +
                        '<div id="weline-devrelay-events" class="payment-dev-relay-panel__events"></div>' +
                        '<div class="payment-dev-relay-panel__stream">' +
                            '<div class="payment-dev-relay-panel__stream-head">' +
                                '<span>' + esc(label(ctx, 'liveTitle', 'worker 实时日志')) + '</span>' +
                                '<span data-role="live-badge" class="payment-dev-relay-panel__live">LIVE</span>' +
                            '</div>' +
                            '<pre id="weline-devrelay-live">正在加载本机状态…</pre>' +
                        '</div>' +
                    '</div>' +
                    '<div class="payment-dev-relay-panel__right">' +
                        '<button type="button" id="weline-devrelay-send" class="payment-dev-relay-panel__probe">' + esc(label(ctx, 'send', '发送探测')) + '</button>' +
                        '<p class="payment-dev-relay-panel__hint">' + esc(label(ctx, 'hint', '左：实时日志 · 右：发送')) + '</p>' +
                        '<div id="weline-devrelay-msg" class="payment-dev-relay-panel__msg"></div>' +
                        '<div class="payment-dev-relay-panel__row">' +
                            '<button type="button" id="weline-devrelay-refresh" class="payment-dev-relay-panel__btn">' + esc(label(ctx, 'refresh', '刷新')) + '</button>' +
                            '<button type="button" id="weline-devrelay-stop" class="payment-dev-relay-panel__btn payment-dev-relay-panel__btn--danger">' + esc(label(ctx, 'stop', '关闭')) + '</button>' +
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>';

        var st = {
            root: root,
            ctx: ctx,
            disposed: false,
            timer: null,
            copyTimer: null,
            logsInFlight: false,
            statusInFlight: false,
            cursor: '',
            logLines: [],
            scrollLogToEnd: true,
            lastStatus: {},
            lastFingerprint: '',
            lastWebhooksFp: '',
            webhookEndpoints: [],
            selectedEndpointCode: '',
            liveEnabled: true
        };
        active = st;

        bindActions(st);
        refreshStatus(st).then(function () { return pollLogs(st, true); }).finally(function () {
            scheduleNext(st);
        });
        return Promise.resolve();
    }

    function unmount(reason) {
        var st = active;
        if (!st) return;
        st.disposed = true;
        clearTimer(st);
        if (st.copyTimer) {
            window.clearTimeout(st.copyTimer);
            st.copyTimer = null;
        }
        active = null;
    }

    function report(ctx) {
        var st = active;
        var status = (st && st.lastStatus) || {};
        var recent = Array.isArray(status.recent_events) ? status.recent_events : [];
        return {
            contractVersion: CONTRACT_VERSION,
            command: COMMAND,
            tabId: TAB_ID,
            running: !!status.running,
            pid: status.pid || 0,
            relayedOk: Number(status.relayed_ok || 0),
            relayedFail: Number(status.relayed_fail || 0),
            credentialsReady: !!status.credentials_ready,
            lastError: String(status.last_error || ''),
            recentEventsCount: recent.length,
            recentEvents: recent.slice(0, 10),
            selectedEndpointCode: (st && st.selectedEndpointCode) || '',
            webhookEndpointCount: st ? st.webhookEndpoints.length : 0,
            realtimeEnabled: st ? !!st.liveEnabled : false,
            logCursor: (st && st.cursor) || '',
            bufferedLogLines: st ? st.logLines.length : 0
        };
    }

    if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === 'function') {
        window.WelinePanelRegistry.define(TAB_ID, {
            mount: mount,
            unmount: unmount,
            report: report
        });
    }
})(window, document);
