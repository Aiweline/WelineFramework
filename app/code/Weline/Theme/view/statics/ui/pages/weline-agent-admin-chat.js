/* Weline UI source: js/agent-admin-chat.js */
/**
 * Agent backend chat console — BinQuery sendMessage / getChatHistory only.
 */
(function (global) {
    'use strict';

    function $(sel, root) {
        return (root || document).querySelector(sel);
    }

    function $all(sel, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(sel));
    }

    function toast(type, message) {
        var admin = global.WelineAgentAdmin;
        if (admin && typeof admin.toast === 'function') {
            admin.toast(type, message);
            return;
        }
        console.log('[agent-chat][' + type + ']', message);
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function roleLabel(role) {
        if (role === 'user') return '用户';
        if (role === 'assistant') return '智能体';
        if (role === 'system') return '系统';
        if (role === 'tool') return '工具';
        return role || '未知';
    }

    // created_at 是 unix int（DB 列 integer）——裸渲染用户看到的是 1795969537。
    // 今日显示 H:i，跨日 m-d H:i，与后台列表页（BUG-45）同口径。
    function fmtTs(raw) {
        var ts = parseInt(raw, 10);
        if (!ts) return '';
        var d = new Date(ts * 1000);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        var hm = pad(d.getHours()) + ':' + pad(d.getMinutes());
        var now = new Date();
        if (d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate()) {
            return hm;
        }
        return pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + hm;
    }

    function roleTone(role) {
        if (role === 'user') return 'info';
        if (role === 'assistant') return 'success';
        if (role === 'system') return 'warning';
        return '';
    }

    function boot() {
        var root = $('#agentChatConsole');
        if (!root) return;
        var admin = global.WelineAgentAdmin;
        if (!admin || typeof admin.call !== 'function') {
            toast('error', 'Weline.Api 不可用，无法聊天');
            return;
        }

        var state = {
            roleCode: '',
            roleName: '',
            roleId: 0,
            sessionId: 0,
            contextId: 'backend-console-' + String(Date.now()),
            sending: false
        };

        var timeline = $('#agentChatTimeline', root);
        var empty = $('#agentChatEmpty', root);
        var chip = $('#agentChatRoleChip', root);
        var input = $('#agentChatInput', root);
        var sendBtn = $('#agentChatSend', root);
        var newBtn = $('#agentChatNewSession', root);
        var statusEl = $('#agentChatStatus', root);
        var openSession = $('#agentChatOpenSession', root);
        var form = $('#agentChatForm', root);
        var sessionViewBase = root.getAttribute('data-session-view-base') || '';

        function setStatus(text) {
            if (statusEl) statusEl.textContent = text || '';
        }

        function setComposerEnabled(enabled) {
            if (input) input.disabled = !enabled || state.sending;
            if (sendBtn) sendBtn.disabled = !enabled || state.sending;
            if (newBtn) newBtn.disabled = !enabled;
        }

        function updateSessionLink() {
            if (!openSession) return;
            if (state.sessionId > 0 && sessionViewBase) {
                var sep = sessionViewBase.indexOf('?') >= 0 ? '&' : '?';
                openSession.href = sessionViewBase + sep + 'id=' + encodeURIComponent(String(state.sessionId));
                openSession.hidden = false;
            } else {
                openSession.hidden = true;
            }
        }

        function renderMessages(messages) {
            if (!timeline) return;
            var list = Array.isArray(messages) ? messages : [];
            timeline.innerHTML = '';
            if (list.length === 0) {
                if (empty) {
                    timeline.appendChild(empty);
                    empty.hidden = false;
                }
                return;
            }
            if (empty) empty.hidden = true;
            list.forEach(function (msg) {
                var role = String((msg && msg.role) || 'assistant');
                var content = String((msg && msg.content) || '');
                var created = fmtTs((msg && msg.created_at) || '');
                var article = document.createElement('article');
                article.className = 'w-agent-msg';
                article.setAttribute('data-role', role);
                var tone = roleTone(role);
                article.innerHTML =
                    '<div class="w-agent-msg__meta">' +
                    '<span class="w-agent-chip"' + (tone ? ' data-tone="' + tone + '"' : '') + '>' +
                    escapeHtml(roleLabel(role)) +
                    '</span>' +
                    '<span class="w-text" data-tone="muted">' + escapeHtml(created) + '</span>' +
                    '</div>' +
                    '<div class="w-agent-msg__body"></div>';
                article.querySelector('.w-agent-msg__body').textContent = content;
                timeline.appendChild(article);
            });
            timeline.scrollTop = timeline.scrollHeight;
        }

        function appendLocal(role, content) {
            if (empty) empty.hidden = true;
            var article = document.createElement('article');
            article.className = 'w-agent-msg';
            article.setAttribute('data-role', role);
            var tone = roleTone(role);
            article.innerHTML =
                '<div class="w-agent-msg__meta">' +
                '<span class="w-agent-chip"' + (tone ? ' data-tone="' + tone + '"' : '') + '>' +
                escapeHtml(roleLabel(role)) +
                '</span>' +
                '<span class="w-text" data-tone="muted">' + escapeHtml(fmtTs(Math.floor(Date.now() / 1000))) + '</span>' +
                '</div>' +
                '<div class="w-agent-msg__body"></div>';
            article.querySelector('.w-agent-msg__body').textContent = content;
            timeline.appendChild(article);
            timeline.scrollTop = timeline.scrollHeight;
            return article;
        }

        function selectRole(btn) {
            $all('[data-agent-role-code]', root).forEach(function (el) {
                el.classList.remove('is-selected');
                el.setAttribute('aria-pressed', 'false');
            });
            btn.classList.add('is-selected');
            btn.setAttribute('aria-pressed', 'true');
            state.roleCode = btn.getAttribute('data-agent-role-code') || '';
            state.roleName = btn.getAttribute('data-agent-role-name') || state.roleCode;
            state.roleId = parseInt(btn.getAttribute('data-agent-role-id') || '0', 10) || 0;
            state.sessionId = 0;
            state.contextId = 'backend-console-' + String(state.roleId || state.roleCode) + '-' + String(Date.now());
            if (chip) chip.textContent = state.roleName || state.roleCode;
            setComposerEnabled(!!state.roleCode);
            updateSessionLink();
            renderMessages([]);
            setStatus('');
            if (input) input.focus();
        }

        function loadHistory() {
            if (state.sessionId <= 0) return Promise.resolve();
            return admin.call('getChatHistory', { session_id: state.sessionId, limit: 100 }).then(function (raw) {
                var data = admin.unwrap ? admin.unwrap(raw) : raw;
                if (!data || !data.success) {
                    throw new Error((data && data.msg) || '加载历史失败');
                }
                var payload = data.data || {};
                renderMessages(payload.messages || []);
            });
        }

        function sendMessage(event) {
            if (event) event.preventDefault();
            if (state.sending) return false;
            if (!state.roleCode) {
                toast('error', '请先选择角色');
                return false;
            }
            var text = (input && input.value ? input.value : '').trim();
            if (!text) {
                toast('error', '消息不能为空');
                return false;
            }

            state.sending = true;
            setComposerEnabled(true);
            appendLocal('user', text);
            if (input) input.value = '';
            // 秒级计时反馈：真实 LLM 往返实测 180s 级，静态「正在思考…」必被用户读成卡死。
            var thinkingStart = Date.now();
            setStatus('正在思考…');
            var thinkingTimer = global.setInterval(function () {
                setStatus('正在思考… ' + Math.round((Date.now() - thinkingStart) / 1000) + 's');
            }, 1000);

            // SSE 流式（为什么是流式而非 BinQuery 同步调用）：
            // /api/framework/query-bin 的 nginx proxy_read_timeout 是 90s，真实同步 LLM
            // 往返 180s 级——超 90s 的回合客户端必死（回复落库但用户永远看不见，重发制造
            // 并发交错回合）。SSE 首帧秒级到达+增量文本持续续约，读取超时永不触发，
            // 且用户实时看到逐字输出而不是死等三分钟。
            sendStream(text).catch(function (error) {
                toast('error', error && error.message ? error.message : '发送失败');
                appendLocal('system', error && error.message ? error.message : '发送失败');
            }).finally(function () {
                global.clearInterval(thinkingTimer);
                state.sending = false;
                setComposerEnabled(!!state.roleCode);
                setStatus('');
            });
            return false;
        }

        // 事件帧渲染（BUG-58）：控制台的存在意义是「验证技能是否可用」——工具调用、
        // 审批、llm_failover/retry 必须可见，否则管理员无从验证。噪声帧（chunk/agent_status/
        // thinking/writing 等进度与内部状态）不渲染避免刷屏；tool_result 截断防爆版。
        // 载荷形状以 AgentEngine emitEvent 实际为准：tool_call/tool_result 用 skill_code
        // （arguments 是 JSON 字符串）；tool_request 是 tool_call 的批量回声=噪声；
        // llm_failover {from,to,hop,outcome,error}；llm_retry {attempt,category,sleep,model}；
        // approval_request {req_id,skill_code,arguments,timeout}。
        var EVENT_RENDERERS = {
            agent_info: function (d) {
                var name = (d && (d.role_name || d.role_code)) || '';
                var code = (d && d.role_code) || '';
                return '🤖 角色「' + name + '」' + (code && code !== name ? '（' + code + '）' : '') + ' 已就位';
            },
            tool_call: function (d) {
                var name = (d && d.skill_code) || 'tool';
                var args = (d && d.arguments) ? String(d.arguments) : '';
                if (args.length > 80) args = args.slice(0, 80) + '…';
                return '🔧 调用工具 ' + name + (args ? ' ' + args : '');
            },
            tool_result: function (d) {
                var name = (d && d.skill_code) || 'tool';
                var out = (d && (d.result !== undefined && d.result !== null ? d.result : d.error)) || '';
                if (typeof out !== 'string') {
                    try { out = JSON.stringify(out); } catch (e) { out = String(out); }
                }
                if (out.length > 160) out = out.slice(0, 160) + '…';
                var ok = !(d && d.success === false);
                return (ok ? '📥 工具返回 ' : '⚠ 工具失败 ') + name + (out ? '：' + out : '');
            },
            llm_failover: function (d) {
                var from = (d && d.from) || '?';
                var to = (d && d.to) || '?';
                var failed = d && d.outcome === 'failed';
                var err = (d && d.error) ? '（' + String(d.error).slice(0, 60) + '）' : '';
                return '⚡ 模型降级 ' + from + ' → ' + to + (failed ? ' 失败' : '') + err;
            },
            llm_retry: function (d) {
                var n = (d && d.attempt) || '';
                var cat = (d && d.category) || '';
                var sleep = (d && d.sleep) ? '，' + d.sleep + 's 后重试' : '';
                return '🔁 模型重试' + (n !== '' ? ' 第 ' + n + ' 次' : '') + (cat ? '（' + cat + '）' : '') + sleep;
            },
            approval_request: function (d) {
                var skill = (d && d.skill_code) || '';
                return '🛡 工具等待审批：' + skill + '（请到对应会话或审批入口处理）';
            },
            approval_result: function (d) {
                var decision = (d && d.decision) || '';
                return '🛡 审批结果：' + decision;
            }
        };
        var EVENT_NOISE = {
            chunk: 1, content: 1, content_replace: 1, agent_status: 1, thinking: 1,
            writing: 1, status: 1, message: 1, stream_events: 1, streaming: 1,
            req_id: 1, decision: 1, timeout: 1, tool_request: 1
        };
        // 审批卡（BUG-59）：审批类技能无审批通道时回合必 120s 超时死亡——验证台核心
        // 职责（验证技能）对最需要验证的技能失效。卡片即时内嵌时间线：同意/拒绝/
        // 始终允许三键，点击后 POST approve 端点并就地结算（防重复点击）。
        function renderApprovalCard(data) {
            var reqId = String((data && data.req_id) || '');
            var skill = String((data && data.skill_code) || '');
            if (reqId === '') return;
            // 权限审批卡（2026-12-01 立法）：kind=permission 时展示授权范围
            // （missing_grants 建议授权串）——批准前必须看得见「放行的是什么」
            var isPermission = (data && data.kind) === 'permission';
            var grants = Array.isArray(data && data.missing_grants) ? data.missing_grants : [];
            var article = appendLocal('system', '');
            var body = article.querySelector('.w-agent-msg__body');
            var args = '';
            try {
                args = typeof (data && data.arguments) === 'string' ? data.arguments : JSON.stringify((data && data.arguments) || {});
            } catch (e) { args = ''; }
            if (args.length > 120) args = args.slice(0, 120) + '…';
            var grantsHtml = '';
            if (isPermission && grants.length) {
                grantsHtml = '<div style="margin-top:0.35rem">授权范围（本会话级）：' +
                    grants.map(function (g) { return '<code>' + escapeHtml(String(g)) + '</code>'; }).join(' ') + '</div>';
            }
            body.innerHTML =
                '<div>🛡 ' + (isPermission ? '权限不足，需要授权' : '工具') + ' <strong>' + escapeHtml(skill) + '</strong>' +
                (isPermission ? '' : ' 等待审批') +
                (args ? '：<code>' + escapeHtml(args) + '</code>' : '') + '</div>' +
                grantsHtml +
                '<div class="w-agent-actions" style="margin-top:0.5rem;display:flex;gap:0.5rem">' +
                '<button type="button" class="w-button" data-size="sm" data-approve="approved">' + (isPermission ? '授权一次' : '同意') + '</button>' +
                '<button type="button" class="w-button" data-size="sm" data-variant="outline" data-tone="neutral" data-approve="always">' + (isPermission ? '本会话授权' : '始终允许') + '</button>' +
                '<button type="button" class="w-button" data-size="sm" data-variant="outline" data-tone="danger" data-approve="denied">拒绝</button>' +
                '</div>';
            var approveUrl = root.getAttribute('data-approve-url') || '';
            var decided = false;
            $all('[data-approve]', body).forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (decided) return;
                    decided = true;
                    $all('[data-approve]', body).forEach(function (b) { b.disabled = true; });
                    var decision = btn.getAttribute('data-approve');
                    var label = decision === 'approved' ? '已同意' : (decision === 'always' ? '已始终允许' : '已拒绝');
                    fetch(approveUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ req_id: reqId, decision: decision })
                    }).then(function (res) {
                        return res.json();
                    }).then(function (json) {
                        if (json && json.success) {
                            body.innerHTML = '<div>🛡 ' + escapeHtml(skill) + '：' + label + '，工具继续执行…</div>';
                        } else {
                            body.innerHTML = '<div>🛡 审批提交失败：' + escapeHtml((json && json.msg) || '未知错误') + '</div>';
                        }
                    }).catch(function () {
                        body.innerHTML = '<div>🛡 审批提交失败：网络错误</div>';
                    });
                });
            });
        }

        function renderEventRow(eventType, data) {
            if (EVENT_NOISE[eventType]) return;
            if (eventType === 'approval_request') {
                renderApprovalCard(data || {});
                return;
            }
            var renderer = EVENT_RENDERERS[eventType];
            var text;
            if (renderer) {
                text = renderer(data || {});
            } else {
                // 未知事件：类型+截断 JSON，宁可显示技术行也不静默吞掉（验证台的职责）
                var raw = '';
                try { raw = JSON.stringify(data || {}); } catch (e) { raw = ''; }
                if (raw.length > 120) raw = raw.slice(0, 120) + '…';
                text = '· ' + eventType + (raw ? ' ' + raw : '');
            }
            if (!text) return;
            appendLocal('system', text);
        }

        function sendStream(text) {
            var streamUrl = root.getAttribute('data-stream-url') || '';
            if (!streamUrl) {
                return Promise.reject(new Error('流式端点未配置'));
            }
            var assistantBox = appendLocal('assistant', '');
            var assistantBody = assistantBox ? assistantBox.querySelector('.w-agent-msg__body') : null;
            var acc = '';
            var failed = null;

            return fetch(streamUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'text/event-stream' },
                body: JSON.stringify({
                    role_code: state.roleCode,
                    message: text,
                    session_id: state.sessionId,
                    context_id: state.contextId,
                    channel: 'web'
                })
            }).then(function (response) {
                var contentType = response.headers && response.headers.get ? (response.headers.get('content-type') || '') : '';
                if (!response.ok || contentType.indexOf('text/event-stream') === -1) {
                    return response.text().then(function (body) {
                        var msg = '流式端点异常（HTTP ' + response.status + '）';
                        try {
                            var parsed = JSON.parse(body);
                            if (parsed && parsed.msg) msg = parsed.msg;
                        } catch (e) { /* HTML 错误页 */ }
                        throw new Error(msg);
                    });
                }
                var reader = response.body.getReader();
                var decoder = new TextDecoder('utf-8');
                var buffer = '';
                function pump() {
                    return reader.read().then(function (chunk) {
                        if (chunk.done) return;
                        buffer += decoder.decode(chunk.value, { stream: true });
                        var sep;
                        while ((sep = buffer.indexOf('\n\n')) !== -1) {
                            var frame = buffer.slice(0, sep);
                            buffer = buffer.slice(sep + 2);
                            handleFrame(frame);
                        }
                        return pump();
                    });
                }
                function handleFrame(frame) {
                    var dataLines = frame.split('\n').filter(function (line) { return line.indexOf('data:') === 0; });
                    if (!dataLines.length) return;
                    var payload;
                    try {
                        payload = JSON.parse(dataLines.map(function (l) { return l.slice(5).trim(); }).join('\n'));
                    } catch (e) {
                        return;
                    }
                    if (!payload || typeof payload !== 'object') return;
                    if (payload.type === 'session' && payload.session_id) {
                        state.sessionId = parseInt(payload.session_id, 10) || state.sessionId;
                        updateSessionLink();
                        return;
                    }
                    if (payload.type === 'content' && typeof payload.content === 'string') {
                        acc += payload.content;
                        if (assistantBody) {
                            assistantBody.textContent = acc;
                            if (timeline) timeline.scrollTop = timeline.scrollHeight;
                        }
                        return;
                    }
                    if (payload.type === 'error') {
                        failed = payload.message || '对话失败';
                        return;
                    }
                    if (payload.type === 'event' && typeof payload.event === 'string') {
                        renderEventRow(payload.event, payload.data);
                        return;
                    }
                    if (payload.type === 'done') {
                        return;
                    }
                }
                return pump();
            }).then(function () {
                if (failed) {
                    if (assistantBox && assistantBox.parentNode && acc === '') {
                        assistantBox.parentNode.removeChild(assistantBox);
                    }
                    appendLocal('system', failed);
                    toast('error', failed);
                    return;
                }
                if (acc === '' && assistantBox && assistantBox.parentNode) {
                    assistantBox.parentNode.removeChild(assistantBox);
                }
                toast('success', '回复已生成');
                return loadHistory();
            });
        }

        $all('[data-agent-role-code]', root).forEach(function (btn) {
            btn.addEventListener('click', function () { selectRole(btn); });
        });

        // 角色过滤器（BUG-57）：启用角色随生产膨胀（实测 45 个），无搜索的整屏翻找
        // 是不可接受的。客户端实时过滤 name/code/description，无结果给诚实空态。
        var roleFilter = $('#agentChatRoleFilter', root);
        if (roleFilter) {
            roleFilter.addEventListener('input', function () {
                var needle = (roleFilter.value || '').trim().toLowerCase();
                var visibleCount = 0;
                $all('[data-agent-role-code]', root).forEach(function (tile) {
                    if (needle === '') {
                        tile.hidden = false;
                        visibleCount++;
                        return;
                    }
                    var hay = (tile.textContent || '').toLowerCase();
                    var hit = hay.indexOf(needle) !== -1;
                    tile.hidden = !hit;
                    if (hit) visibleCount++;
                });
                var emptyHint = $('#agentChatRoleFilterEmpty', root);
                if (emptyHint) emptyHint.hidden = visibleCount !== 0;
            });
        }

        if (form) form.addEventListener('submit', sendMessage);
        if (newBtn) {
            newBtn.addEventListener('click', function () {
                state.sessionId = 0;
                state.contextId = 'backend-console-' + String(state.roleId || state.roleCode) + '-' + String(Date.now());
                updateSessionLink();
                renderMessages([]);
                setStatus('已开始新会话');
                if (input) input.focus();
            });
        }

        // Enter 不发送消息：textarea 内 Enter 换行，发送只走提交按钮

        var defaultCode = root.getAttribute('data-default-role') || '';
        var defaultBtn = defaultCode
            ? $('[data-agent-role-code="' + defaultCode.replace(/"/g, '\\"') + '"]', root)
            : $('[data-agent-role-code]', root);
        if (defaultBtn) selectRole(defaultBtn);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window);
